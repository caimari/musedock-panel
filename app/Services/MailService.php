<?php
namespace MuseDockPanel\Services;

use MuseDockPanel\Database;
use MuseDockPanel\Settings;

/**
 * MailService — manages mail domains, accounts, aliases, and DKIM.
 *
 * Two modes of operation:
 *
 * 1. MASTER (panel): CRUD operations on DB + enqueue actions to mail node via cluster_queue.
 *    Postfix/Dovecot are NOT installed on the master (unless mail_node is local).
 *
 * 2. MAIL NODE (slave): Receives actions via ClusterApiController and executes filesystem
 *    operations (Maildir creation, DKIM key generation, quota enforcement).
 *    Postfix/Dovecot on the mail node query PostgreSQL directly for virtual maps.
 *
 * Because Postfix/Dovecot use SQL lookups against the replicated DB, creating a mailbox
 * in the panel is instantly available on the mail node — no postmap or reload needed.
 * The MailService on the node only handles filesystem operations.
 */
class MailService
{
    private const DELIVERABILITY_SNAPSHOT_KEY = 'mail_deliverability_snapshot_v1';
    private const DELIVERABILITY_SNAPSHOT_MAX = 300;

    // ═══════════════════════════════════════════════════════════
    // ─── Mail Domains (Master - DB operations) ────────────────
    // ═══════════════════════════════════════════════════════════

    public static function getDomains(): array
    {
        return Database::fetchAll("
            SELECT md.*, cn.name AS node_name, c.name AS customer_name,
                   (SELECT COUNT(*) FROM mail_accounts WHERE mail_domain_id = md.id) AS account_count,
                   (SELECT COUNT(*) FROM mail_aliases WHERE mail_domain_id = md.id) AS alias_count,
                   -- ¿También es una web del panel? (correo y hosting se unen por el nombre)
                   (SELECT h.id FROM hosting_accounts h WHERE lower(h.domain) = lower(md.domain) AND h.status != 'deleted' LIMIT 1) AS hosting_id,
                   (SELECT h.domain FROM hosting_accounts h WHERE lower(h.domain) = lower(md.domain) AND h.status != 'deleted' LIMIT 1) AS hosting_domain
            FROM mail_domains md
            LEFT JOIN cluster_nodes cn ON cn.id = md.mail_node_id
            LEFT JOIN customers c ON c.id = md.customer_id
            ORDER BY md.domain
        ");
    }

    /**
     * Uso real de los buzones según Dovecot: correos y sin leer de todas las carpetas, con el
     * desglose por carpeta ('folders': nombre, correos, sin leer, si es papelera o spam) y el
     * tamaño total (MB). El used_mb de la base no se mantiene al día. Un buzón
     * del que Dovecot no responde no aparece. Solo cifras, nunca contenido.
     */
    public static function mailboxUsage(array $emails): array
    {
        if (!$emails || trim((string)shell_exec('command -v doveadm 2>/dev/null')) === '') {
            return [];
        }
        $out = [];
        foreach ($emails as $email) {
            // Por carpeta: la papelera y el spam van aparte (un correo movido a la papelera sin
            // abrir sigue «sin leer» y antes se contaba como pendiente).
            $u8 = escapeshellarg((string)$email);
            $folders = array_values(array_filter(array_map('trim', preg_split('/\R/', (string)shell_exec("doveadm mailbox list -u {$u8} 2>/dev/null")) ?: [])));
            if (!$folders) {
                continue;
            }
            $u = ['messages' => 0, 'unread' => 0, 'used_mb' => 0.0, 'trash' => 0, 'spam' => 0, 'folders' => []];
            $bytes = 0;
            foreach ($folders as $folder) {
                $st = trim((string)shell_exec("doveadm -f tab mailbox status -u {$u8} 'messages unseen vsize' " . escapeshellarg($folder) . ' 2>/dev/null'));
                $rows = preg_split('/\R/', $st) ?: [];
                if (count($rows) < 2) {
                    continue;
                }
                $keys = explode("\t", $rows[0]);
                $v = array_combine($keys, array_pad(explode("\t", $rows[1]), count($keys), '0'));
                $name = strtolower($folder);
                $leaf = substr($name, max(strrpos($name, '/') === false ? 0 : strrpos($name, '/') + 1, strrpos($name, '.') === false ? 0 : strrpos($name, '.') + 1));
                $bytes += (int)($v['vsize'] ?? 0);
                $kind = in_array($leaf, ['trash', 'papelera', 'deleted', 'deleted items', 'deleted messages', 'elementos eliminados'], true) ? 'trash'
                    : (in_array($leaf, ['junk', 'spam', 'correo no deseado', 'bulk'], true) ? 'spam' : '');
                $msgs = (int)($v['messages'] ?? 0);
                $unseen = (int)($v['unseen'] ?? 0);
                // Totales de TODAS las carpetas (también papelera y spam: puede haber correo
                // bueno en el spam); el desglose por carpeta lo enseña la ventana de "sin leer".
                $u['messages'] += $msgs;
                $u['unread'] += $unseen;
                if ($kind !== '') {
                    $u[$kind] += $msgs;
                }
                if ($msgs > 0) {
                    $u['folders'][] = ['name' => $folder, 'messages' => $msgs, 'unread' => $unseen, 'kind' => $kind];
                }
            }
            $u['used_mb'] = round($bytes / 1048576, 1);
            $out[(string)$email] = $u;
        }
        return $out;
    }

    private const USAGE_CACHE = 'mail_usage_cache';

    /**
     * Uso guardado (sin preguntar a Dovecot: las páginas no se ralentizan). Lo pone al día
     * el cluster-worker cada 30 min y el botón de actualizar. [email => [..., 'at' => ts]]
     */
    public static function cachedUsage(array $emails): array
    {
        $c = json_decode((string)Settings::get(self::USAGE_CACHE, '{}'), true) ?: [];
        return array_intersect_key($c, array_flip(array_map('strval', $emails)));
    }

    /**
     * Pregunta a Dovecot el uso de estos buzones (o de todos los activos de este servidor)
     * y lo guarda; también deja used_mb al día en la base. Devuelve cuántos se actualizaron.
     */
    public static function refreshUsage(?array $emails = null): int
    {
        if ($emails === null) {
            $emails = array_column(Database::fetchAll("SELECT email FROM mail_accounts WHERE status = 'active'"), 'email');
        }
        $usage = self::mailboxUsage($emails);
        if (!$usage) {
            return 0;
        }
        $c = json_decode((string)Settings::get(self::USAGE_CACHE, '{}'), true) ?: [];
        $now = time();
        foreach ($usage as $email => $u) {
            $c[$email] = $u + ['at' => $now];
            try {
                Database::update('mail_accounts', ['used_mb' => (int)ceil($u['used_mb'])], 'email = :e', ['e' => $email]);
            } catch (\Throwable) {
            }
        }
        // Buzones que ya no existen: fuera de la caché.
        $exist = array_flip(array_column(Database::fetchAll('SELECT email FROM mail_accounts'), 'email'));
        $c = array_intersect_key($c, $exist);
        Settings::set(self::USAGE_CACHE, json_encode($c, JSON_UNESCAPED_UNICODE));
        return count($usage);
    }

    public static function getDomain(int $id): ?array
    {
        return Database::fetchOne("
            SELECT md.*, cn.name AS node_name, c.name AS customer_name
            FROM mail_domains md
            LEFT JOIN cluster_nodes cn ON cn.id = md.mail_node_id
            LEFT JOIN customers c ON c.id = md.customer_id
            WHERE md.id = :id
        ", ['id' => $id]);
    }

    public static function getDomainByName(string $domain): ?array
    {
        return Database::fetchOne("SELECT * FROM mail_domains WHERE domain = :d", ['d' => $domain]);
    }

    /**
     * ¿Este dominio es también una web de este panel? Correo y hosting no van
     * enlazados por ningún campo, sino por el nombre del dominio: la ficha del
     * hosting muestra el correo de su mismo dominio. Sirve para avisarlo al crear
     * el dominio de correo y para heredar el cliente del hosting.
     * Devuelve id, domain, username, customer_id y kind (principal | dominio extra |
     * alias | redirección), o null.
     */
    public static function hostingForDomain(string $domain): ?array
    {
        $d = strtolower(trim($domain));
        if ($d === '') {
            return null;
        }
        $row = Database::fetchOne(
            "SELECT id, domain, username, customer_id FROM hosting_accounts WHERE lower(domain) = :d AND status != 'deleted'",
            ['d' => $d]
        );
        if ($row) {
            return $row + ['kind' => 'principal'];
        }
        $row = Database::fetchOne(
            "SELECT h.id, h.domain, h.username, h.customer_id FROM hosting_domains hd
             JOIN hosting_accounts h ON h.id = hd.account_id
             WHERE lower(hd.domain) = :d AND h.status != 'deleted'",
            ['d' => $d]
        );
        if ($row) {
            return $row + ['kind' => 'dominio extra'];
        }
        $row = Database::fetchOne(
            "SELECT h.id, h.domain, h.username, h.customer_id, da.type FROM hosting_domain_aliases da
             JOIN hosting_accounts h ON h.id = da.hosting_account_id
             WHERE lower(da.domain) = :d AND h.status != 'deleted'",
            ['d' => $d]
        );
        if ($row) {
            $kind = ($row['type'] ?? '') === 'redirect' ? 'redirección' : 'alias';
            unset($row['type']);
            return $row + ['kind' => $kind];
        }
        return null;
    }

    public static function createDomain(string $domain, ?int $customerId, ?int $mailNodeId, array $extra = []): int
    {
        $data = [
            'domain'       => strtolower(trim($domain)),
            'customer_id'  => $customerId,
            'mail_node_id' => $mailNodeId ?: (Settings::get('mail_default_node_id') ?: null),
            'max_accounts' => $extra['max_accounts'] ?? 0,
            'status'       => 'active',
            'created_at'   => date('Y-m-d H:i:s'),
            'updated_at'   => date('Y-m-d H:i:s'),
        ];

        $domainId = Database::insert('mail_domains', $data);

        // Generate DKIM key pair and enqueue filesystem creation on mail node
        if (Settings::get('mail_dkim_auto', '1') === '1') {
            self::generateDkim($domainId);
        }

        // Enqueue domain creation on the mail node (Maildir base dir, DKIM signing)
        $nodeId = $data['mail_node_id'];
        $domainPayload = [
            'domain'           => $data['domain'],
            'dkim_selector'    => 'default',
            'dkim_private_key' => self::getDkimPrivateKey($domainId),
        ];

        if ($nodeId) {
            ClusterService::enqueue((int)$nodeId, 'mail_create_domain', $domainPayload);
        } elseif (Settings::get('mail_local_configured', '') === '1') {
            // Local mail server — execute filesystem operations directly
            self::nodeCreateDomain($domainPayload);
        }
        // Backup-replica: also push to every mail replica node so each has a local copy.
        self::replicateMailOp('mail_create_domain', $domainPayload);

        return $domainId;
    }

    public static function updateDomain(int $id, array $data): void
    {
        $allowed = ['customer_id', 'mail_node_id', 'max_accounts', 'status', 'spf_record', 'dmarc_policy'];
        $update = array_intersect_key($data, array_flip($allowed));
        $update['updated_at'] = date('Y-m-d H:i:s');
        Database::update('mail_domains', $update, 'id = :id', ['id' => $id]);
    }

    public static function deleteDomain(int $id): void
    {
        $domain = self::getDomain($id);
        if (!$domain) return;

        // Enqueue cleanup on mail node or execute locally
        $deletePayload = ['domain' => $domain['domain']];
        if ($domain['mail_node_id']) {
            ClusterService::enqueue((int)$domain['mail_node_id'], 'mail_delete_domain', $deletePayload);
        } elseif (Settings::get('mail_local_configured', '') === '1') {
            self::nodeDeleteDomain($deletePayload);
        }
        self::replicateMailOp('mail_delete_domain', $deletePayload);

        // Cascade deletes accounts and aliases (FK ON DELETE CASCADE)
        Database::delete('mail_domains', 'id = :id', ['id' => $id]);
    }

    // ═══════════════════════════════════════════════════════════
    // ─── Mail Accounts / Mailboxes (Master - DB) ─────────────
    // ═══════════════════════════════════════════════════════════

    public static function getAccounts(?int $domainId = null): array
    {
        $where = $domainId ? 'WHERE ma.mail_domain_id = :did' : '';
        $params = $domainId ? ['did' => $domainId] : [];

        return Database::fetchAll("
            SELECT ma.*, md.domain AS domain_name, c.name AS customer_name
            FROM mail_accounts ma
            JOIN mail_domains md ON md.id = ma.mail_domain_id
            LEFT JOIN customers c ON c.id = ma.customer_id
            {$where}
            ORDER BY ma.email
        ", $params);
    }

    public static function getAccount(int $id): ?array
    {
        return Database::fetchOne("
            SELECT ma.*, md.domain AS domain_name, md.mail_node_id,
                   c.name AS customer_name
            FROM mail_accounts ma
            JOIN mail_domains md ON md.id = ma.mail_domain_id
            LEFT JOIN customers c ON c.id = ma.customer_id
            WHERE ma.id = :id
        ", ['id' => $id]);
    }

    public static function getAccountByEmail(string $email): ?array
    {
        return Database::fetchOne("
            SELECT ma.*, md.domain AS domain_name, md.mail_node_id
            FROM mail_accounts ma
            JOIN mail_domains md ON md.id = ma.mail_domain_id
            WHERE ma.email = :e
        ", ['e' => strtolower($email)]);
    }

    public static function createAccount(int $domainId, string $localPart, string $password, array $extra = []): int
    {
        $domain = self::getDomain($domainId);
        if (!$domain) {
            throw new \RuntimeException("Mail domain #{$domainId} not found");
        }

        // Check max accounts limit
        if ($domain['max_accounts'] > 0) {
            $count = Database::fetchOne(
                "SELECT COUNT(*) AS cnt FROM mail_accounts WHERE mail_domain_id = :did AND status != 'deleted'",
                ['did' => $domainId]
            );
            if (($count['cnt'] ?? 0) >= $domain['max_accounts']) {
                throw new \RuntimeException("Maximum accounts ({$domain['max_accounts']}) reached for {$domain['domain']}");
            }
        }

        $email = strtolower(trim($localPart)) . '@' . $domain['domain'];
        $homeDir = '/var/mail/vhosts/' . $domain['domain'] . '/' . strtolower(trim($localPart));
        $quotaMb = $extra['quota_mb'] ?? (int)Settings::get('mail_default_quota_mb', '1024');

        // Use Dovecot-compatible password hash: {BLF-CRYPT} (bcrypt)
        $passwordHash = '{BLF-CRYPT}' . password_hash($password, PASSWORD_BCRYPT);

        // Inherit the domain's default send policy so new mailboxes are governed
        // by the policy the operator set on the domain (falls back to 'normal').
        $data = [
            'mail_domain_id' => $domainId,
            'account_id'     => $extra['account_id'] ?? null,
            'customer_id'    => $extra['customer_id'] ?? $domain['customer_id'],
            'email'          => $email,
            'local_part'     => strtolower(trim($localPart)),
            'password_hash'  => $passwordHash,
            'display_name'   => $extra['display_name'] ?? '',
            'quota_mb'       => $quotaMb,
            'home_dir'       => $homeDir,
            'status'         => 'active',
            'send_mode'           => $domain['default_send_mode'] ?? 'normal',
            'rate_limit_per_hour' => (int)($domain['default_rate_limit_per_hour'] ?? 0),
            'can_send'            => true,
            'created_at'     => date('Y-m-d H:i:s'),
            'updated_at'     => date('Y-m-d H:i:s'),
        ];

        $accountId = Database::insert('mail_accounts', $data);

        // Enqueue Maildir creation on mail node or execute locally. The payload also
        // carries the DB fields so a replica node can upsert the account into its
        // OWN mail_accounts (needed for local auth + UI when the master is down).
        $nodeId = $domain['mail_node_id'];
        $mailboxPayload = [
            'email'         => $email,
            'home_dir'      => $homeDir,
            'quota_mb'      => $quotaMb,
            'domain'        => $domain['domain'],
            'local_part'    => strtolower(trim($localPart)),
            'password_hash' => $passwordHash,
            'display_name'  => $extra['display_name'] ?? '',
            'send_mode'     => $data['send_mode'],
            'rate_limit_per_hour' => $data['rate_limit_per_hour'],
        ];

        if ($nodeId) {
            ClusterService::enqueue((int)$nodeId, 'mail_create_mailbox', $mailboxPayload);
        } elseif (Settings::get('mail_local_configured', '') === '1') {
            self::nodeCreateMailbox($mailboxPayload);
        }
        self::replicateMailOp('mail_create_mailbox', $mailboxPayload);

        return $accountId;
    }

    public static function updateAccount(int $id, array $data): void
    {
        $account = self::getAccount($id);
        if (!$account) return;

        $allowed = ['display_name', 'quota_mb', 'status', 'account_id', 'customer_id',
                     'autoresponder_enabled', 'autoresponder_subject', 'autoresponder_body', 'copy_to'];
        if (array_key_exists('copy_to', $data)) {
            // «Enviar copia a…»: una dirección válida distinta del propio buzón, o vacío (sin copia)
            $data['copy_to'] = MailPolicyService::normalizeCopyTo((string)$data['copy_to'], (string)$account['email']);
        }
        $update = array_intersect_key($data, array_flip($allowed));

        // Password change
        if (!empty($data['password'])) {
            $update['password_hash'] = '{BLF-CRYPT}' . password_hash($data['password'], PASSWORD_BCRYPT);
        }

        $update['updated_at'] = date('Y-m-d H:i:s');
        Database::update('mail_accounts', $update, 'id = :id', ['id' => $id]);

        // La contraseña nueva también a las réplicas de correo (Filemon): cada una
        // autentica contra SU copia de mail_accounts; sin esto, tras un relevo el
        // buzón solo aceptaría la contraseña antigua. Upsert idempotente, sin secretos
        // en claro (solo el hash).
        if (isset($update['password_hash'])) {
            self::replicateMailOp('mail_create_mailbox', [
                'email'         => $account['email'],
                'home_dir'      => $account['home_dir'],
                'quota_mb'      => (int)($data['quota_mb'] ?? $account['quota_mb']),
                'domain'        => substr(strrchr((string)$account['email'], '@'), 1),
                'local_part'    => $account['local_part'] ?? strstr((string)$account['email'], '@', true),
                'password_hash' => $update['password_hash'],
                'display_name'  => $data['display_name'] ?? ($account['display_name'] ?? ''),
                'send_mode'     => $account['send_mode'] ?? 'normal',
                'rate_limit_per_hour' => (int)($account['rate_limit_per_hour'] ?? 0),
            ]);
        }

        // «Enviar copia a…»: se instala el mapa de Postfix de ESTE servidor (si falta) y el cambio viaja a las réplicas
        // de correo, que lo guardan en su copia de la cuenta y hacen lo mismo. Mismo mecanismo que la contraseña.
        if (array_key_exists('copy_to', $data) && ((string)$data['copy_to'] !== (string)($account['copy_to'] ?? '') || (string)$data['copy_to'] !== '')) {
            // (también al guardar SIN cambiar la copia: reintenta instalar el mapa y reenvía a las réplicas; todo idempotente)
            if ((string)$data['copy_to'] !== '') {
                try {
                    $cm = MailPolicyService::ensureCopyMap();
                    if (empty($cm['ok'])) {
                        LogService::log('mail.copy', 'map', 'No se pudo instalar el mapa de copias: ' . ($cm['error'] ?? '?'));
                    }
                } catch (\Throwable $e) {
                    LogService::log('mail.copy', 'map', 'Error instalando el mapa de copias: ' . $e->getMessage());
                }
            }
            self::replicateMailOp('mail_create_mailbox', [
                'email'         => $account['email'],
                'home_dir'      => $account['home_dir'],
                'quota_mb'      => (int)($data['quota_mb'] ?? $account['quota_mb']),
                'domain'        => substr(strrchr((string)$account['email'], '@'), 1),
                'local_part'    => $account['local_part'] ?? strstr((string)$account['email'], '@', true),
                'password_hash' => (string)($account['password_hash'] ?? ''),
                'display_name'  => $data['display_name'] ?? ($account['display_name'] ?? ''),
                'send_mode'     => $account['send_mode'] ?? 'normal',
                'rate_limit_per_hour' => (int)($account['rate_limit_per_hour'] ?? 0),
                'copy_to'       => (string)$data['copy_to'],
            ]);
        }

        // Enqueue quota update on mail node if quota changed
        if (isset($data['quota_mb'])) {
            $quotaPayload = [
                'email'    => $account['email'],
                'home_dir' => $account['home_dir'],
                'quota_mb' => (int)$data['quota_mb'],
            ];
            if ($account['mail_node_id']) {
                ClusterService::enqueue((int)$account['mail_node_id'], 'mail_update_quota', $quotaPayload);
            } elseif (Settings::get('mail_local_configured', '') === '1') {
                self::nodeUpdateQuota($quotaPayload);
            }
            // Y a las réplicas de correo (Filemon), para que tras un relevo valga la misma cuota.
            self::replicateMailOp('mail_update_quota', $quotaPayload);
        }

        // Enqueue suspend/activate on mail node
        if (isset($data['status']) && $data['status'] !== $account['status']) {
            $action = $data['status'] === 'suspended' ? 'mail_suspend_mailbox' : 'mail_activate_mailbox';
            $statusPayload = ['email' => $account['email']];
            if ($account['mail_node_id']) {
                ClusterService::enqueue((int)$account['mail_node_id'], $action, $statusPayload);
            }
            // Note: suspend/activate for local mode would need Dovecot passdb deny list — not yet implemented
        }

        if (array_key_exists('autoresponder_enabled', $data)
            || array_key_exists('autoresponder_subject', $data)
            || array_key_exists('autoresponder_body', $data)) {
            $autoPayload = [
                'email' => $account['email'],
                'home_dir' => $account['home_dir'],
                'enabled' => !empty($data['autoresponder_enabled']),
                'subject' => (string)($data['autoresponder_subject'] ?? ''),
                'body' => (string)($data['autoresponder_body'] ?? ''),
            ];
            if ($account['mail_node_id']) {
                ClusterService::enqueue((int)$account['mail_node_id'], 'mail_update_autoresponder', $autoPayload);
            } elseif (Settings::get('mail_local_configured', '') === '1') {
                self::nodeUpdateAutoresponder($autoPayload);
            }
            // Y a las réplicas de correo (Filemon): el contestador es un script Sieve en el
            // buzón de cada servidor; sin esto, tras un relevo dejaba de contestar.
            self::replicateMailOp('mail_update_autoresponder', $autoPayload);
        }
    }

    public static function deleteAccount(int $id): void
    {
        $account = self::getAccount($id);
        if (!$account) return;

        // Enqueue Maildir cleanup on mail node or execute locally
        $deletePayload = [
            'email'    => $account['email'],
            'home_dir' => $account['home_dir'],
            'domain'   => $account['domain_name'],
        ];
        if ($account['mail_node_id']) {
            ClusterService::enqueue((int)$account['mail_node_id'], 'mail_delete_mailbox', $deletePayload);
        } elseif (Settings::get('mail_local_configured', '') === '1') {
            self::nodeDeleteMailbox($deletePayload);
        }
        self::replicateMailOp('mail_delete_mailbox', $deletePayload);

        Database::delete('mail_accounts', 'id = :id', ['id' => $id]);
    }

    // ═══════════════════════════════════════════════════════════
    // ─── Mail Aliases (Master - DB) ──────────────────────────
    // ═══════════════════════════════════════════════════════════

    public static function getAliases(int $domainId): array
    {
        return Database::fetchAll("
            SELECT * FROM mail_aliases
            WHERE mail_domain_id = :did
            ORDER BY source
        ", ['did' => $domainId]);
    }

    public static function createAlias(int $domainId, string $source, string $destination, bool $isCatchall = false): int
    {
        // Only ONE catchall per domain makes sense (it captures everything not
        // matched by a real mailbox). If this alias is a catchall, clear the flag
        // on any existing catchall for the domain first.
        if ($isCatchall) {
            Database::query(
                "UPDATE mail_aliases SET is_catchall = false WHERE mail_domain_id = :d AND is_catchall = true",
                ['d' => $domainId]
            );
        }
        // PDO binds PHP false as '' (empty string), which PostgreSQL rejects for a
        // boolean column ("invalid input syntax for type boolean"). Pass explicit
        // 'true'/'false' string literals that PG accepts.
        $id = Database::insert('mail_aliases', [
            'mail_domain_id' => $domainId,
            'source'         => strtolower(trim($source)),
            'destination'    => strtolower(trim($destination)),
            'is_catchall'    => $isCatchall ? 'true' : 'false',
            'is_active'      => 'true',
            'created_at'     => date('Y-m-d H:i:s'),
        ]);

        // Backup-replica: replicate the alias to every mail node's local DB.
        $dom = Database::fetchOne("SELECT domain FROM mail_domains WHERE id = :id", ['id' => $domainId]);
        if ($dom) {
            self::replicateMailOp('mail_upsert_alias', [
                'domain'      => $dom['domain'],
                'source'      => strtolower(trim($source)),
                'destination' => strtolower(trim($destination)),
                'is_catchall' => $isCatchall,
            ]);
        }
        return $id;
    }

    /**
     * Cambia el destino de un alias (una o varias direcciones separadas por comas) y lo
     * replica a los nodos de correo igual que al crearlo. Devuelve el alias o lanza error.
     */
    public static function updateAlias(int $id, string $destination, ?bool $active = null): array
    {
        $al = Database::fetchOne(
            "SELECT a.*, d.domain FROM mail_aliases a JOIN mail_domains d ON d.id = a.mail_domain_id WHERE a.id = :id",
            ['id' => $id]
        );
        if (!$al) {
            throw new \RuntimeException('Alias no encontrado');
        }
        $list = array_values(array_unique(array_filter(array_map(static fn($x) => strtolower(trim($x)), preg_split('/[\s,;]+/', $destination) ?: []))));
        if (!$list) {
            throw new \InvalidArgumentException('El destino no puede estar vacío');
        }
        foreach ($list as $d) {
            if (!filter_var($d, FILTER_VALIDATE_EMAIL)) {
                throw new \InvalidArgumentException("Dirección no válida: {$d}");
            }
        }
        $dest = implode(',', $list);
        $wasActive = in_array($al['is_active'], [true, 't', 'true', 1, '1'], true);
        $isActive = $active ?? $wasActive;
        // El correo respeta is_active (no la marca de recoge-todo: el alias @dominio se busca
        // por su nombre). Pausar = dejar de reenviar sin borrarlo.
        Database::update('mail_aliases', ['destination' => $dest, 'is_active' => $isActive ? 'true' : 'false'], 'id = :id', ['id' => $id]);
        self::replicateMailOp('mail_upsert_alias', [
            'domain' => $al['domain'], 'source' => $al['source'], 'destination' => $dest,
            'is_catchall' => in_array($al['is_catchall'], [true, 't', 'true', 1, '1'], true),
            'is_active' => $isActive,
        ]);
        return ['source' => $al['source'], 'old' => $al['destination'], 'new' => $dest, 'was_active' => $wasActive, 'active' => $isActive];
    }

    public static function deleteAlias(int $id): void
    {
        // Capture the alias identity before deleting so we can replicate the delete.
        $al = Database::fetchOne(
            "SELECT a.source, d.domain FROM mail_aliases a JOIN mail_domains d ON d.id = a.mail_domain_id WHERE a.id = :id",
            ['id' => $id]
        );
        Database::delete('mail_aliases', 'id = :id', ['id' => $id]);
        if ($al) {
            self::replicateMailOp('mail_delete_alias', [
                'domain' => $al['domain'], 'source' => $al['source'],
            ]);
        }
    }

    // ─── «Enviar copia a…» con varias direcciones ─────────────
    // La copia es un alias con el nombre del propio buzón que lo incluye entre sus destinos:
    // «buzón → buzón, copia1, copia2». Postfix entrega en el buzón y en cada copia, y como los alias
    // se expanden en cadena vale también para lo que entra por otros alias y por el catch-all.
    // (recipient_bcc_maps, el sistema anterior en la columna copy_to, solo admite UNA dirección y no
    // copia lo que entra por el catch-all; esa columna queda como herencia y se vacía al guardar.)

    /** Lista de direcciones (coma, espacio, punto y coma o salto de línea) → ['valid' => [...], 'invalid' => [...]]. Pura. */
    public static function parseAddressList(string $raw): array
    {
        $valid = [];
        $invalid = [];
        foreach (preg_split('/[\s,;]+/', strtolower(trim($raw))) ?: [] as $a) {
            if ($a === '') {
                continue;
            }
            if (filter_var($a, FILTER_VALIDATE_EMAIL)) {
                $valid[$a] = true;
            } else {
                $invalid[$a] = true;
            }
        }
        return ['valid' => array_keys($valid), 'invalid' => array_keys($invalid)];
    }

    /** Si el destino de un alias con el nombre del buzón lo incluye a él mismo, devuelve las copias (el resto); si no, null. Pura. */
    public static function copiesFromDestination(string $mailbox, string $destination): ?array
    {
        $mailbox = strtolower(trim($mailbox));
        $list = self::parseAddressList($destination)['valid'];
        if (!in_array($mailbox, $list, true)) {
            return null;
        }
        return array_values(array_filter($list, static fn($a) => $a !== $mailbox));
    }

    /** Destino del alias de copia: el buzón primero y luego las copias, sin repetir ni incluirse dos veces. Pura. */
    public static function copyDestination(string $mailbox, array $copies): string
    {
        $mailbox = strtolower(trim($mailbox));
        $list = [$mailbox];
        foreach ($copies as $c) {
            $c = strtolower(trim((string)$c));
            if ($c !== '' && !in_array($c, $list, true)) {
                $list[] = $c;
            }
        }
        return implode(',', $list);
    }

    /**
     * Copias de un buzón para mostrarlas: las del alias de copia más la antigua copy_to si aún tiene.
     * ['copies' => [...], 'alias_id' => ?int, 'legacy' => string, 'conflict' => ?string]
     * conflict: hay algo con el nombre del buzón que no es un alias de copia (no se toca solo).
     */
    public static function getMailboxCopies(array $account): array
    {
        $email = strtolower((string)$account['email']);
        $rows = Database::fetchAll(
            "SELECT id, destination FROM mail_aliases WHERE mail_domain_id = :d AND lower(source) = :s AND is_catchall = false ORDER BY id",
            ['d' => (int)$account['mail_domain_id'], 's' => $email]
        );
        $legacy = strtolower(trim((string)($account['copy_to'] ?? '')));
        $out = ['copies' => [], 'alias_id' => null, 'legacy' => $legacy, 'conflict' => null];
        if (count($rows) > 1) {
            $out['conflict'] = 'Hay ' . count($rows) . " alias con el nombre {$email}: deja uno solo en Alias antes de cambiar las copias.";
        } elseif (count($rows) === 1) {
            $copies = self::copiesFromDestination($email, (string)$rows[0]['destination']);
            if ($copies === null) {
                $out['conflict'] = "El alias {$email} → {$rows[0]['destination']} desvía el correo de este buzón (no se queda aquí). Cámbialo en Alias.";
            } else {
                $out['copies'] = $copies;
                $out['alias_id'] = (int)$rows[0]['id'];
            }
        }
        if ($legacy !== '' && !in_array($legacy, $out['copies'], true)) {
            $out['copies'][] = $legacy;
        }
        return $out;
    }

    /**
     * Guarda las copias de un buzón (vacío = sin copia) como alias de copia y vacía la copy_to antigua.
     * Crea, cambia o borra el alias con las funciones de siempre, así que se replica a los nodos de correo.
     * Lanza error si hay un conflicto (ver getMailboxCopies) o una dirección no válida.
     */
    public static function setMailboxCopies(int $accountId, string $raw): array
    {
        $account = self::getAccount($accountId);
        if (!$account) {
            throw new \RuntimeException('Buzón no encontrado');
        }
        $email = strtolower((string)$account['email']);
        $parsed = self::parseAddressList($raw);
        if ($parsed['invalid']) {
            throw new \InvalidArgumentException('Dirección no válida: ' . implode(', ', $parsed['invalid']));
        }
        $copies = array_values(array_filter($parsed['valid'], static fn($a) => $a !== $email));
        $cur = self::getMailboxCopies($account);
        if ($cur['conflict'] !== null) {
            throw new \RuntimeException($cur['conflict']);
        }
        $before = $cur['copies'];
        if (!$copies) {
            if ($cur['alias_id']) {
                self::deleteAlias($cur['alias_id']);
            }
        } else {
            $dest = self::copyDestination($email, $copies);
            if ($cur['alias_id']) {
                self::updateAlias($cur['alias_id'], $dest, true);
            } else {
                self::createAlias((int)$account['mail_domain_id'], $email, $dest, false);
            }
        }
        if ($cur['legacy'] !== '') {
            self::updateAccount($accountId, ['copy_to' => '']);   // también en las réplicas
        }
        if ($before !== $copies) {
            LogService::log('mail.copy', $email, 'Copias: ' . ($before ? implode(', ', $before) : '(ninguna)') . ' → ' . ($copies ? implode(', ', $copies) : '(ninguna)'));
        }
        return ['before' => $before, 'after' => $copies];
    }

    /** NODE-side: upsert an alias into this node's LOCAL mail_aliases (idempotent). */
    public static function nodeUpsertAlias(array $payload): array
    {
        $source = strtolower(trim((string)($payload['source'] ?? '')));
        $domain = strtolower(trim((string)($payload['domain'] ?? '')));
        if ($source === '' || $domain === '') return ['ok' => false, 'error' => 'Falta source/domain'];
        try {
            $dom = Database::fetchOne("SELECT id FROM mail_domains WHERE domain = :d", ['d' => $domain]);
            if (!$dom) { self::upsertLocalMailDomain($payload); $dom = Database::fetchOne("SELECT id FROM mail_domains WHERE domain = :d", ['d' => $domain]); }
            if (!$dom) return ['ok' => false, 'error' => 'Dominio no encontrado localmente'];
            $isCatchall = !empty($payload['is_catchall']);
            if ($isCatchall) {
                Database::query("UPDATE mail_aliases SET is_catchall = false WHERE mail_domain_id = :d AND is_catchall = true", ['d' => (int)$dom['id']]);
            }
            $existing = Database::fetchOne("SELECT id FROM mail_aliases WHERE mail_domain_id = :d AND source = :s", ['d' => (int)$dom['id'], 's' => $source]);
            $fields = [
                'mail_domain_id' => (int)$dom['id'],
                'source'         => $source,
                'destination'    => strtolower(trim((string)($payload['destination'] ?? ''))),
                'is_catchall'    => $isCatchall ? 'true' : 'false',
                // Pausado en el master = pausado aquí (antes la réplica lo dejaba siempre activo).
                'is_active'      => array_key_exists('is_active', $payload) && empty($payload['is_active']) ? 'false' : 'true',
            ];
            if ($existing) {
                Database::update('mail_aliases', $fields, 'id = :id', ['id' => (int)$existing['id']]);
            } else {
                $fields['created_at'] = date('Y-m-d H:i:s');
                Database::insert('mail_aliases', $fields);
            }
            return ['ok' => true];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /** NODE-side: delete an alias from this node's LOCAL mail_aliases. */
    public static function nodeDeleteAlias(array $payload): array
    {
        $source = strtolower(trim((string)($payload['source'] ?? '')));
        $domain = strtolower(trim((string)($payload['domain'] ?? '')));
        if ($source === '' || $domain === '') return ['ok' => false, 'error' => 'Falta source/domain'];
        try {
            $dom = Database::fetchOne("SELECT id FROM mail_domains WHERE domain = :d", ['d' => $domain]);
            if ($dom) {
                Database::delete('mail_aliases', 'mail_domain_id = :d AND source = :s', ['d' => (int)$dom['id'], 's' => $source]);
            }
            return ['ok' => true];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    // ═══════════════════════════════════════════════════════════
    // ─── DKIM Management ─────────────────────────────────────
    // ═══════════════════════════════════════════════════════════

    public static function generateDkim(int $domainId): array
    {
        $domain = Database::fetchOne("SELECT * FROM mail_domains WHERE id = :id", ['id' => $domainId]);
        if (!$domain) {
            return ['ok' => false, 'error' => 'Domain not found'];
        }

        $selector = $domain['dkim_selector'] ?: 'default';

        // Generate 2048-bit RSA key pair
        $config = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $res = openssl_pkey_new($config);
        if (!$res) {
            return ['ok' => false, 'error' => 'Failed to generate key pair: ' . openssl_error_string()];
        }

        openssl_pkey_export($res, $privateKey);
        $details = openssl_pkey_get_details($res);
        $publicKey = $details['key'];

        // Extract just the base64 portion for DNS TXT record
        $pubKeyClean = str_replace(["\n", "\r", '-----BEGIN PUBLIC KEY-----', '-----END PUBLIC KEY-----'], '', $publicKey);

        Database::update('mail_domains', [
            'dkim_private_key' => $privateKey,
            'dkim_public_key'  => $pubKeyClean,
            'updated_at'       => date('Y-m-d H:i:s'),
        ], 'id = :id', ['id' => $domainId]);

        return [
            'ok'         => true,
            'selector'   => $selector,
            'public_key' => $pubKeyClean,
            'dns_record' => "{$selector}._domainkey.{$domain['domain']}",
            'dns_value'  => "v=DKIM1; k=rsa; p={$pubKeyClean}",
        ];
    }

    /**
     * Rehace en ESTE servidor los ficheros de un dominio de correo a partir de la BD,
     * sin tocar la BD: carpeta del dominio, clave DKIM + tablas de OpenDKIM y el
     * Maildir/fichero de cuota de cada buzón. Idempotente. Para cuando el alta quedó
     * en la BD pero los ficheros no se escribieron (p. ej. se ejecutó sin root).
     */
    public static function repairLocalFiles(string $domainName): array
    {
        $d = self::getDomainByName(strtolower(trim($domainName)));
        if (!$d) {
            return ['ok' => false, 'error' => "{$domainName}: no existe como dominio de correo"];
        }
        $done = [];
        $domainDir = '/var/mail/vhosts/' . $d['domain'];
        if (!is_dir($domainDir)) {
            mkdir($domainDir, 0700, true);
            $done[] = 'carpeta del dominio';
        }
        shell_exec(sprintf('chown vmail:vmail %s 2>&1', escapeshellarg($domainDir)));

        $key = (string)($d['dkim_private_key'] ?? '');
        $sel = (string)($d['dkim_selector'] ?? '') ?: 'default';
        if ($key !== '') {
            $dkimDir = '/etc/opendkim/keys/' . $d['domain'];
            if (!is_dir($dkimDir)) {
                mkdir($dkimDir, 0700, true);
            }
            $file = "{$dkimDir}/{$sel}.private";
            if (!is_file($file) || trim((string)file_get_contents($file)) !== trim($key)) {
                file_put_contents($file, $key);
                $done[] = 'clave DKIM';
            }
            chmod($file, 0600);
            shell_exec(sprintf('chown -R opendkim:opendkim %s 2>&1', escapeshellarg($dkimDir)));
            if (self::updateDkimSigningTable($d['domain'], $sel)) {
                $done[] = "tablas de OpenDKIM (selector {$sel})";
            }
            shell_exec('systemctl reload opendkim 2>&1');
        }

        foreach (Database::fetchAll("SELECT email, home_dir, quota_mb FROM mail_accounts WHERE mail_domain_id = :id", ['id' => $d['id']]) as $a) {
            $home = (string)$a['home_dir'];
            if ($home === '' || !str_starts_with($home, '/var/mail/vhosts/')) {
                continue;
            }
            foreach (['cur', 'new', 'tmp'] as $sub) {
                if (!is_dir("{$home}/Maildir/{$sub}")) {
                    mkdir("{$home}/Maildir/{$sub}", 0700, true);
                    $done[] = "Maildir de {$a['email']}";
                }
            }
            if (!is_file("{$home}/dovecot-quota")) {
                file_put_contents("{$home}/dovecot-quota", '* storage=' . ((int)$a['quota_mb'] * 1024 * 1024) . "\n");
            }
            shell_exec(sprintf('chown -R vmail:vmail %s 2>&1', escapeshellarg($home)));
        }
        return ['ok' => true, 'domain' => $d['domain'], 'repaired' => array_values(array_unique($done))];
    }

    /**
     * Cambia el selector DKIM de un dominio (p. ej. 'default' → 'musedock') con la
     * MISMA clave, para convivir con otro remitente que ya publica su clave en
     * default._domainkey (Sweego, la web…). Reinstala en OpenDKIM aquí y en las
     * réplicas de correo. El DNS se publica después (mail_dns_publish).
     */
    public static function setDkimSelector(string $domainName, string $selector): array
    {
        $selector = strtolower(trim($selector));
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,30}$/', $selector)) {
            return ['ok' => false, 'error' => 'Selector no válido (letras, números y guiones).'];
        }
        $d = self::getDomainByName(strtolower(trim($domainName)));
        if (!$d) {
            return ['ok' => false, 'error' => "{$domainName}: no existe como dominio de correo"];
        }
        if (empty($d['dkim_private_key'])) {
            return ['ok' => false, 'error' => "{$d['domain']}: no tiene clave DKIM generada"];
        }
        Database::update('mail_domains', ['dkim_selector' => $selector, 'updated_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => (int)$d['id']]);
        $payload = ['domain' => $d['domain'], 'dkim_selector' => $selector, 'dkim_private_key' => (string)$d['dkim_private_key']];
        if (!empty($d['mail_node_id'])) {
            ClusterService::enqueue((int)$d['mail_node_id'], 'mail_create_domain', $payload);
        } elseif (Settings::get('mail_local_configured', '') === '1') {
            self::repairLocalFiles($d['domain']);
        }
        $replicas = self::replicateMailOp('mail_create_domain', $payload);
        LogService::log('mail.dkim.selector', $d['domain'], "Selector DKIM: " . ($d['dkim_selector'] ?: 'default') . " → {$selector}");
        return ['ok' => true, 'domain' => $d['domain'], 'old' => $d['dkim_selector'] ?: 'default', 'new' => $selector, 'replicas' => $replicas];
    }

    public static function getDkimPrivateKey(int $domainId): string
    {
        $row = Database::fetchOne("SELECT dkim_private_key FROM mail_domains WHERE id = :id", ['id' => $domainId]);
        return $row['dkim_private_key'] ?? '';
    }

    /**
     * Get all DNS records needed for a mail domain.
     */
    public static function getDnsRecords(int $domainId): array
    {
        $domain = self::getDomain($domainId);
        if (!$domain) return [];

        $nodeIp = '';
        $mailHostname = '';
        if ($domain['mail_node_id']) {
            $node = ClusterService::getNode((int)$domain['mail_node_id']);
            $nodeIp = $node['metadata']['ip'] ?? parse_url($node['api_url'] ?? '', PHP_URL_HOST) ?? '';
            $mailHostname = $node['mail_hostname'] ?? '';
        } elseif (Settings::get('mail_local_configured', '') === '1') {
            // Local mail server — use this server's IP and hostname
            $nodeIp = trim(shell_exec('curl -s -4 --max-time 3 ifconfig.me 2>/dev/null') ?: '');
            $mailHostname = Settings::get('mail_local_hostname', '');
        }

        // Use mail hostname if set, otherwise fall back to mail.domain
        $mxValue = $mailHostname ?: ($nodeIp ? "mail.{$domain['domain']}" : 'localhost');

        $records = [];

        // MX record
        $records[] = [
            'type'     => 'MX',
            'name'     => $domain['domain'],
            'value'    => $mxValue,
            'priority' => 10,
        ];

        // A record for mail hostname
        if ($nodeIp && $mailHostname) {
            $records[] = [
                'type'  => 'A',
                'name'  => $mailHostname,
                'value' => $nodeIp,
            ];
        } elseif ($nodeIp) {
            $records[] = [
                'type'  => 'A',
                'name'  => "mail.{$domain['domain']}",
                'value' => $nodeIp,
            ];
        }

        // SPF
        $spf = $domain['spf_record'] ?: 'v=spf1 mx ~all';
        if ($nodeIp && !str_contains($spf, $nodeIp)) {
            $spf = str_replace('~all', "ip4:{$nodeIp} ~all", $spf);
        }
        $records[] = [
            'type'  => 'TXT',
            'name'  => $domain['domain'],
            'value' => $spf,
        ];

        // DKIM
        if ($domain['dkim_public_key']) {
            $selector = $domain['dkim_selector'] ?: 'default';
            $records[] = [
                'type'  => 'TXT',
                'name'  => "{$selector}._domainkey.{$domain['domain']}",
                'value' => "v=DKIM1; k=rsa; p={$domain['dkim_public_key']}",
            ];
        }

        // DMARC
        $dmarcPolicy = $domain['dmarc_policy'] ?: 'quarantine';
        $records[] = [
            'type'  => 'TXT',
            'name'  => "_dmarc.{$domain['domain']}",
            'value' => "v=DMARC1; p={$dmarcPolicy}; rua=mailto:postmaster@{$domain['domain']}",
        ];

        return $records;
    }

    public static function getCurrentMailMode(): string
    {
        $mode = Settings::get('mail_mode', 'full');
        return in_array($mode, ['satellite', 'relay', 'full', 'external'], true) ? $mode : 'full';
    }

    public static function getSmtpConfig(bool $includeSecret = false): array
    {
        $mode = self::getCurrentMailMode();
        $password = '';
        $enc = Settings::get('mail_smtp_password_enc', '');
        if ($includeSecret && $enc !== '') {
            try {
                $password = ReplicationService::decryptPassword($enc);
            } catch (\Throwable) {
                $password = '';
            }
        }

        if ($mode === 'external') {
            return [
                'mode' => 'external',
                'host' => Settings::get('mail_smtp_host', ''),
                'port' => (int)Settings::get('mail_smtp_port', '587'),
                'encryption' => Settings::get('mail_smtp_encryption', 'tls') ?: null,
                'username' => Settings::get('mail_smtp_user', ''),
                'password' => $includeSecret ? $password : ($enc !== '' ? '***' : ''),
                'from_address' => Settings::get('mail_from_address', ''),
                'from_name' => Settings::get('mail_from_name', ''),
            ];
        }

        $relayUserCountRow = $mode === 'relay' ? Database::fetchOne("SELECT COUNT(*) AS cnt FROM mail_relay_users") : ['cnt' => 0];

        return [
            'mode' => $mode,
            'host' => '127.0.0.1',
            'port' => 25,
            'encryption' => null,
            'username' => null,
            'password' => null,
            'from_address' => Settings::get('mail_from_address', '') ?: ('noreply@' . (Settings::get('mail_outbound_domain', '') ?: gethostname())),
            'from_name' => Settings::get('mail_from_name', ''),
            'dkim_configured' => $mode === 'relay' ? !empty(self::getRelayDomains()) : self::satelliteDkimConfigured(),
            'deliverability_score' => 'unknown',
        ];
    }

    public static function getInternalSmtpToken(bool $create = true): string
    {
        $token = Settings::get('internal_smtp_token', '');
        if ($token === '' && $create) {
            $token = bin2hex(random_bytes(32));
            Settings::set('internal_smtp_token', $token);
        }
        return $token;
    }

    public static function isAuthorizedSenderEmail(string $email): bool
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $parts = explode('@', $email);
        $domain = strtolower(trim((string)end($parts)));
        return self::isAuthorizedSenderDomain($domain);
    }

    public static function isAuthorizedSenderDomain(string $domain): bool
    {
        $domain = strtolower(trim($domain));
        if ($domain === '' || !preg_match('/^[a-z0-9.-]+$/', $domain)) {
            return false;
        }

        $allowed = [];
        foreach ([
            (string)Settings::get('mail_outbound_domain', ''),
            (string)Settings::get('mail_relay_domain', ''),
        ] as $candidate) {
            $candidate = strtolower(trim($candidate));
            if ($candidate !== '') {
                $allowed[$candidate] = true;
            }
        }

        $fromAddress = strtolower(trim((string)Settings::get('mail_from_address', '')));
        if ($fromAddress !== '' && str_contains($fromAddress, '@')) {
            $fromDomain = substr((string)strrchr($fromAddress, '@'), 1);
            $fromDomain = strtolower(trim($fromDomain));
            if ($fromDomain !== '') {
                $allowed[$fromDomain] = true;
            }
        }

        if (isset($allowed[$domain])) {
            return true;
        }

        try {
            $relay = Database::fetchOne(
                "SELECT id FROM mail_relay_domains WHERE lower(domain) = :d LIMIT 1",
                ['d' => $domain]
            );
            if ($relay) {
                return true;
            }
        } catch (\Throwable) {
        }

        try {
            $mailDomain = Database::fetchOne(
                "SELECT id FROM mail_domains WHERE lower(domain) = :d LIMIT 1",
                ['d' => $domain]
            );
            if ($mailDomain) {
                return true;
            }
        } catch (\Throwable) {
        }

        return false;
    }

    public static function resolveTestFromAddress(string $source, string $configuredFrom, string $adminEmail = ''): array
    {
        $source = trim(strtolower($source));
        if (!in_array($source, ['recommended', 'configured', 'admin'], true)) {
            $source = 'recommended';
        }

        $configured = strtolower(trim($configuredFrom));
        $admin = strtolower(trim($adminEmail));
        $warnings = [];
        $selected = '';

        if ($source === 'configured') {
            if ($configured !== '' && self::isAuthorizedSenderEmail($configured)) {
                $selected = $configured;
            } else {
                $warnings[] = 'El remitente configurado no es valido o no pertenece a un dominio autorizado. Se usara recomendado.';
            }
        } elseif ($source === 'admin') {
            if ($admin !== '' && self::isAuthorizedSenderEmail($admin)) {
                $selected = $admin;
            } else {
                $warnings[] = 'El email admin no es valido o no pertenece a un dominio autorizado. Se usara recomendado.';
            }
        }

        if ($selected === '') {
            if ($configured !== '' && self::isAuthorizedSenderEmail($configured)) {
                $selected = $configured;
                $source = 'configured';
            } elseif ($admin !== '' && self::isAuthorizedSenderEmail($admin)) {
                $selected = $admin;
                $source = 'admin';
            } else {
                $domain = strtolower(trim((string)Settings::get('mail_outbound_domain', '')));
                if ($domain === '') {
                    $domain = strtolower(trim((string)Settings::get('mail_relay_domain', '')));
                }
                if ($domain === '' && $configured !== '' && str_contains($configured, '@')) {
                    $domain = substr((string)strrchr($configured, '@'), 1);
                }
                if ($domain === '' && $admin !== '' && str_contains($admin, '@')) {
                    $domain = substr((string)strrchr($admin, '@'), 1);
                }
                if ($domain === '') {
                    $domain = strtolower((string)(gethostname() ?: 'localhost'));
                }
                $selected = 'noreply@' . $domain;
                $source = 'recommended';
            }
        }

        return [
            'from' => $selected,
            'source' => $source,
            'warnings' => $warnings,
            'configured' => $configured,
            'admin' => $admin,
        ];
    }

    private static function satelliteDkimConfigured(): bool
    {
        return Settings::get('mail_satellite_dkim_txt', '') !== ''
            || (bool)Database::fetchOne("SELECT id FROM mail_domains WHERE dkim_public_key IS NOT NULL AND dkim_public_key != '' LIMIT 1");
    }

    public static function getDeliverabilityRows(bool $runChecks = false): array
    {
        $mode = self::getCurrentMailMode();
        $ip = $mode === 'relay' && Settings::get('mail_relay_public_ip', '') !== ''
            ? Settings::get('mail_relay_public_ip', '')
            : self::detectPublicIp();
        $rows = [];
        $snapshotMap = self::loadDeliverabilitySnapshots();
        $snapshotDirty = false;

        $domains = self::getDomains();
        if ($mode === 'relay') {
            foreach (self::getRelayDomains() as $relayDomain) {
                $domains[] = [
                    'id' => 0,
                    'domain' => $relayDomain['domain'],
                    'mail_node_id' => null,
                    'dkim_selector' => $relayDomain['dkim_selector'] ?: 'default',
                    'dkim_public_key' => $relayDomain['dkim_public_key'] ?? '',
                    'spf_record' => '',
                    'dmarc_policy' => 'quarantine',
                    'mail_mode' => 'relay',
                    'relay_domain_id' => (int)($relayDomain['id'] ?? 0),
                    'relay_db_status' => (string)($relayDomain['status'] ?? 'pending'),
                    'relay_last_dns_check_at' => (string)($relayDomain['last_dns_check_at'] ?? ''),
                    'spf_verified' => $relayDomain['spf_verified'] ?? null,
                    'dkim_verified' => $relayDomain['dkim_verified'] ?? null,
                    'dmarc_verified' => $relayDomain['dmarc_verified'] ?? null,
                ];
            }
        }
        if (empty($domains) && in_array($mode, ['satellite', 'external'], true)) {
            $fallbackDomain = Settings::get('mail_outbound_domain', '');
            if ($fallbackDomain === '' && Settings::get('mail_from_address', '') && str_contains(Settings::get('mail_from_address', ''), '@')) {
                $fallbackDomain = substr(strrchr(Settings::get('mail_from_address', ''), '@'), 1);
            }
            if ($fallbackDomain !== '') {
                $domains[] = [
                    'id' => 0,
                    'domain' => $fallbackDomain,
                    'mail_node_id' => null,
                    'dkim_selector' => 'default',
                    'dkim_public_key' => '',
                    'spf_record' => '',
                    'dmarc_policy' => 'quarantine',
                    'mail_mode' => $mode,
                ];
            }
        }

        foreach ($domains as $domain) {
            $domainName = (string)$domain['domain'];
            $rowMode = $domain['mail_mode'] ?? $mode;
            $mailHostname = self::resolveMailHostnameForDomain($domain);
            $recommended = self::recommendedDeliverabilityRecords($domain, $ip, $mailHostname, $rowMode);
            $dkimSelector = trim((string)($domain['dkim_selector'] ?? 'default')) ?: 'default';
            $snapshotKey = self::deliverabilitySnapshotKey($domainName, $rowMode);
            $snapshot = is_array($snapshotMap[$snapshotKey] ?? null) ? $snapshotMap[$snapshotKey] : null;
            if ($runChecks) {
                $checks = self::runDeliverabilityChecks($domainName, $mailHostname, $ip, $recommended, $dkimSelector);
                $snapshotMap[$snapshotKey] = [
                    'checked_at' => date('Y-m-d H:i:s'),
                    'checks' => self::sanitizeDeliverabilityChecksForSnapshot($checks),
                    'mode' => $rowMode,
                    'domain' => strtolower(trim($domainName)),
                    'mail_hostname' => $mailHostname,
                    'ip' => $ip,
                ];
                $snapshot = $snapshotMap[$snapshotKey];
                $snapshotDirty = true;
            } else {
                $checks = self::buildDeferredDeliverabilityChecks($domain, $dkimSelector, $snapshot);
            }
            $score = self::deliverabilityScore($checks);
            $rows[] = [
                'domain' => $domainName,
                'mode' => $rowMode,
                'mail_hostname' => $mailHostname,
                'ip' => $ip,
                'checks' => $checks,
                'recommended' => $recommended,
                'score' => $score['ok'],
                'score_total' => $score['total'],
                'relay_domain_id' => isset($domain['relay_domain_id']) ? (int)$domain['relay_domain_id'] : null,
                'relay_db_status' => isset($domain['relay_db_status']) ? (string)$domain['relay_db_status'] : '',
                'relay_last_dns_check_at' => isset($domain['relay_last_dns_check_at']) && (string)$domain['relay_last_dns_check_at'] !== ''
                    ? (string)$domain['relay_last_dns_check_at']
                    : (string)($snapshot['checked_at'] ?? ''),
            ];
        }

        if ($snapshotDirty) {
            self::saveDeliverabilitySnapshots($snapshotMap);
        }

        return $rows;
    }

    private static function buildDeferredDeliverabilityChecks(array $domain, string $dkimSelector, ?array $snapshot = null): array
    {
        $snapshotCheckedAt = trim((string)($snapshot['checked_at'] ?? ''));
        $checkedAt = trim((string)($domain['relay_last_dns_check_at'] ?? ''));
        if ($checkedAt === '') {
            $checkedAt = $snapshotCheckedAt;
        }
        $suffix = $checkedAt !== '' ? (' (ultimo check BD: ' . $checkedAt . ')') : '';
        $notCheckedMsg = 'Sin comprobar todavia. Pulsa "Comprobar DNS ahora".';
        $selector = trim($dkimSelector) !== '' ? trim($dkimSelector) : 'default';

        $spf = self::toNullableBool($domain['spf_verified'] ?? null);
        $dkim = self::toNullableBool($domain['dkim_verified'] ?? null);
        $dmarc = self::toNullableBool($domain['dmarc_verified'] ?? null);

        $state = static function (?bool $ok, string $okMessage, string $pendingMessage) use ($suffix, $notCheckedMsg): array {
            if ($ok === true) {
                return ['ok' => true, 'value' => '', 'message' => $okMessage . $suffix];
            }
            if ($ok === false) {
                return ['ok' => false, 'value' => '', 'message' => $pendingMessage . $suffix];
            }
            return ['ok' => null, 'value' => '', 'message' => $notCheckedMsg];
        };

        $checks = [
            'spf' => $state($spf, 'SPF verificado', 'SPF pendiente'),
            'dkim' => $state($dkim, 'DKIM ' . $selector . ' verificado', 'DKIM ' . $selector . ' pendiente'),
            'dmarc' => $state($dmarc, 'DMARC verificado', 'DMARC pendiente'),
            'a' => ['ok' => null, 'value' => '', 'message' => $notCheckedMsg],
            'ptr' => ['ok' => null, 'value' => '', 'message' => $notCheckedMsg],
            'blacklists' => ['ok' => null, 'listed' => [], 'message' => $notCheckedMsg],
        ];

        $snapshotChecks = is_array($snapshot['checks'] ?? null) ? $snapshot['checks'] : [];
        if (!empty($snapshotChecks)) {
            foreach (['a', 'ptr', 'blacklists'] as $key) {
                if (is_array($snapshotChecks[$key] ?? null)) {
                    $checks[$key] = $snapshotChecks[$key];
                }
            }
            foreach (['spf', 'dkim', 'dmarc'] as $key) {
                if (($checks[$key]['ok'] ?? null) === null && is_array($snapshotChecks[$key] ?? null)) {
                    $checks[$key] = $snapshotChecks[$key];
                } elseif (is_array($snapshotChecks[$key] ?? null) && isset($snapshotChecks[$key]['value'])) {
                    $checks[$key]['value'] = (string)$snapshotChecks[$key]['value'];
                }
            }
        }

        return $checks;
    }

    private static function toNullableBool($value): ?bool
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_bool($value)) {
            return $value;
        }
        $v = strtolower(trim((string)$value));
        if (in_array($v, ['1', 't', 'true', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($v, ['0', 'f', 'false', 'no', 'off'], true)) {
            return false;
        }
        return null;
    }

    private static function resolveMailHostnameForDomain(array $domain): string
    {
        if (($domain['mail_mode'] ?? '') === 'relay') {
            return Settings::get('mail_outbound_hostname', '')
                ?: Settings::get('mail_relay_host', '')
                ?: ('relay.' . (string)$domain['domain']);
        }
        if (!empty($domain['mail_node_id'])) {
            $node = ClusterService::getNode((int)$domain['mail_node_id']);
            if (!empty($node['mail_hostname'])) return (string)$node['mail_hostname'];
        }
        return Settings::get('mail_outbound_hostname', '')
            ?: Settings::get('mail_local_hostname', '')
            ?: ('mail.' . (string)$domain['domain']);
    }

    private static function recommendedDeliverabilityRecords(array $domain, string $ip, string $mailHostname, string $mode): array
    {
        $domainName = (string)$domain['domain'];
        $selector = $domain['dkim_selector'] ?: 'default';
        $dkimValue = '';
        if (!empty($domain['dkim_public_key'])) {
            $dkimValue = "v=DKIM1; k=rsa; p={$domain['dkim_public_key']}";
        } elseif (Settings::get('mail_satellite_dkim_txt', '') !== '' && Settings::get('mail_satellite_dkim_domain', '') === $domainName) {
            $txt = Settings::get('mail_satellite_dkim_txt', '');
            if (preg_match('/\\((.*)\\)/s', $txt, $m)) {
                $dkimValue = trim(str_replace(['"', "\n", "\t"], '', $m[1]));
            } else {
                $dkimValue = trim($txt);
            }
        }

        $spf = $ip !== '' ? "v=spf1 ip4:{$ip} -all" : 'v=spf1 -all';
        if ($mode === 'full') {
            $spf = $ip !== '' ? "v=spf1 mx ip4:{$ip} ~all" : 'v=spf1 mx ~all';
        }

        $records = [
            ['type' => 'TXT', 'name' => $domainName, 'value' => $spf],
            ['type' => 'TXT', 'name' => "_dmarc.{$domainName}", 'value' => "v=DMARC1; p=quarantine; rua=mailto:dmarc@{$domainName}"],
        ];
        if ($dkimValue !== '') {
            $records[] = ['type' => 'TXT', 'name' => "{$selector}._domainkey.{$domainName}", 'value' => $dkimValue];
        }
        if ($mailHostname !== '' && $ip !== '') {
            $records[] = ['type' => 'A', 'name' => $mailHostname, 'value' => $ip];
            $records[] = ['type' => 'PTR', 'name' => $ip, 'value' => $mailHostname];
        }
        if ($mode === 'full') {
            $records[] = ['type' => 'MX', 'name' => $domainName, 'value' => $mailHostname, 'priority' => 10];
        }
        return $records;
    }

    private static function runDeliverabilityChecks(string $domain, string $mailHostname, string $ip, array $recommended, string $dkimSelector = 'default'): array
    {
        $txt = self::dnsTxtValues($domain);
        $spf = '';
        foreach ($txt as $value) {
            if (str_starts_with(strtolower($value), 'v=spf1')) {
                $spf = $value;
                break;
            }
        }

        $selector = trim($dkimSelector) !== '' ? trim($dkimSelector) : 'default';
        $dkimName = $selector . '._domainkey.' . $domain;
        $dkim = implode(' ', self::dnsTxtValues($dkimName));
        $dmarc = implode(' ', self::dnsTxtValues('_dmarc.' . $domain));
        $aIps = $mailHostname !== '' ? self::dnsAValues($mailHostname) : [];
        $ptrClean = $ip !== '' ? self::dnsPtrValue($ip) : '';
        $expectedHost = self::normalizeHostName($mailHostname);
        $ptrHost = self::normalizeHostName($ptrClean);
        $expectedPointsToIp = $expectedHost !== '' && $ip !== '' && in_array($ip, self::dnsAValues($expectedHost), true);
        $ptrPointsToIp = $ptrHost !== '' && $ip !== '' && in_array($ip, self::dnsAValues($ptrHost), true);
        $ptrOk = $ptrHost !== '' && (
            $expectedHost === ''
            || $ptrHost === $expectedHost
            || ($ptrPointsToIp && $expectedPointsToIp)
        );
        $ptrMessage = 'PTR no configurado';
        if ($ptrHost !== '') {
            if ($ptrOk && $expectedHost !== '' && $ptrHost !== $expectedHost) {
                $ptrMessage = 'PTR valido (alias del hostname configurado)';
            } elseif ($ptrOk) {
                $ptrMessage = 'PTR coincide con hostname';
            } else {
                $ptrMessage = 'PTR detectado pero no coincide con hostname';
            }
        }

        return [
            'spf' => [
                'ok' => $spf !== '' && ($ip === '' || str_contains($spf, $ip) || str_contains($spf, ' mx ') || str_contains($spf, 'mx')),
                'value' => $spf,
                'message' => $spf === '' ? 'Falta SPF' : 'SPF encontrado',
            ],
            'dkim' => [
                'ok' => str_contains(strtolower($dkim), 'v=dkim1'),
                'value' => $dkim,
                'message' => $dkim === '' ? ('Falta DKIM ' . $selector) : ('DKIM ' . $selector . ' encontrado'),
            ],
            'dmarc' => [
                'ok' => str_contains(strtolower($dmarc), 'v=dmarc1'),
                'value' => $dmarc,
                'message' => $dmarc === '' ? 'Falta DMARC' : 'DMARC encontrado',
            ],
            'a' => [
                'ok' => $ip !== '' && in_array($ip, $aIps, true),
                'value' => implode(', ', $aIps),
                'message' => $mailHostname === '' ? 'Sin hostname' : 'A record',
            ],
            'ptr' => [
                'ok' => $ptrOk,
                'value' => $ptrClean,
                'message' => $ptrMessage,
            ],
            'blacklists' => self::checkBlacklists($ip),
        ];
    }

    private static function normalizeHostName(string $host): string
    {
        $host = strtolower(trim($host));
        $host = preg_replace('#^[a-z]+://#', '', $host);
        $host = explode('/', $host, 2)[0];
        $host = explode(':', $host, 2)[0];
        return rtrim($host, '.');
    }

    private static function deliverabilitySnapshotKey(string $domain, string $mode): string
    {
        return strtolower(trim($mode)) . '|' . strtolower(trim($domain));
    }

    private static function loadDeliverabilitySnapshots(): array
    {
        $raw = Settings::get(self::DELIVERABILITY_SNAPSHOT_KEY, '');
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }
        return $decoded;
    }

    private static function saveDeliverabilitySnapshots(array $snapshotMap): void
    {
        if (empty($snapshotMap)) {
            Settings::set(self::DELIVERABILITY_SNAPSHOT_KEY, '');
            return;
        }

        uasort($snapshotMap, static function (array $a, array $b): int {
            return strcmp((string)($b['checked_at'] ?? ''), (string)($a['checked_at'] ?? ''));
        });

        if (count($snapshotMap) > self::DELIVERABILITY_SNAPSHOT_MAX) {
            $snapshotMap = array_slice($snapshotMap, 0, self::DELIVERABILITY_SNAPSHOT_MAX, true);
        }

        $encoded = json_encode($snapshotMap, JSON_UNESCAPED_SLASHES);
        Settings::set(self::DELIVERABILITY_SNAPSHOT_KEY, is_string($encoded) ? $encoded : '{}');
    }

    private static function sanitizeDeliverabilityChecksForSnapshot(array $checks): array
    {
        $result = [];
        foreach (['spf', 'dkim', 'dmarc', 'a', 'ptr', 'blacklists'] as $key) {
            if (!is_array($checks[$key] ?? null)) {
                continue;
            }
            $entry = $checks[$key];
            $result[$key] = [
                'ok' => array_key_exists('ok', $entry) ? $entry['ok'] : null,
                'value' => (string)($entry['value'] ?? ''),
                'message' => (string)($entry['message'] ?? ''),
            ];
            if ($key === 'blacklists') {
                $listed = $entry['listed'] ?? [];
                $result[$key]['listed'] = is_array($listed) ? array_values(array_map('strval', $listed)) : [];
            }
        }
        return $result;
    }

    private static function dnsTxtValues(string $name): array
    {
        $values = [];

        $records = @dns_get_record($name, DNS_TXT);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (!empty($record['txt'])) {
                    $values[] = (string)$record['txt'];
                } elseif (!empty($record['entries']) && is_array($record['entries'])) {
                    $values[] = implode('', $record['entries']);
                }
            }
        }

        foreach (self::dnsDigTxtValues($name) as $value) {
            $values[] = $value;
        }

        $values = array_values(array_unique(array_filter(array_map(
            static fn($v) => trim((string)$v),
            $values
        ), static fn($v) => $v !== '')));

        return $values;
    }

    private static function dnsDigTxtValues(string $name): array
    {
        $resolvers = ['', '@1.1.1.1', '@8.8.8.8'];
        $values = [];

        foreach ($resolvers as $resolver) {
            $cmd = 'dig +time=2 +tries=1 +short TXT '
                . escapeshellarg($name)
                . ($resolver !== '' ? (' ' . $resolver) : '')
                . ' 2>/dev/null';
            $output = trim((string)shell_exec($cmd));
            if ($output === '') {
                continue;
            }
            foreach (preg_split('/\r?\n/', $output) as $line) {
                $line = trim((string)$line);
                if ($line === '') {
                    continue;
                }
                if (preg_match_all('/"([^"]*)"/', $line, $m) && !empty($m[1])) {
                    $values[] = implode('', $m[1]);
                } else {
                    $values[] = trim($line, "\"' ");
                }
            }
        }

        return array_values(array_unique(array_filter(array_map(
            static fn($v) => trim((string)$v),
            $values
        ), static fn($v) => $v !== '')));
    }

    private static function dnsAValues(string $name): array
    {
        $ips = [];
        $records = @dns_get_record($name, DNS_A);
        if (is_array($records)) {
            foreach ($records as $record) {
                $ip = (string)($record['ip'] ?? '');
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    $ips[] = $ip;
                }
            }
        }

        foreach (['', '@1.1.1.1', '@8.8.8.8'] as $resolver) {
            $cmd = 'dig +time=2 +tries=1 +short A '
                . escapeshellarg($name)
                . ($resolver !== '' ? (' ' . $resolver) : '')
                . ' 2>/dev/null';
            $output = trim((string)shell_exec($cmd));
            if ($output === '') {
                continue;
            }
            foreach (preg_split('/\r?\n/', $output) as $line) {
                $line = trim((string)$line);
                if (filter_var($line, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    $ips[] = $line;
                }
            }
        }

        return array_values(array_unique($ips));
    }

    private static function dnsPtrValue(string $ip): string
    {
        $ptr = @gethostbyaddr($ip);
        if (is_string($ptr) && $ptr !== '' && $ptr !== $ip) {
            return rtrim(strtolower($ptr), '.');
        }

        foreach (['@1.1.1.1', '@8.8.8.8'] as $resolver) {
            $cmd = 'dig +time=2 +tries=1 +short -x '
                . escapeshellarg($ip)
                . ' ' . $resolver
                . ' 2>/dev/null';
            $output = trim((string)shell_exec($cmd));
            if ($output === '') {
                continue;
            }
            $line = trim((string)preg_split('/\r?\n/', $output)[0]);
            if ($line !== '') {
                return rtrim(strtolower($line), '.');
            }
        }

        return '';
    }

    private static function detectPublicIp(): string
    {
        $ctx = stream_context_create(['http' => ['timeout' => 2]]);
        $ip = trim((string)@file_get_contents('https://api.ipify.org', false, $ctx));
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? $ip : '';
    }

    private static function checkBlacklists(string $ip): array
    {
        if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return ['ok' => null, 'listed' => [], 'message' => 'IP no disponible'];
        }
        $reversed = implode('.', array_reverse(explode('.', $ip)));
        $lists = ['zen.spamhaus.org', 'bl.spamcop.net', 'b.barracudacentral.org', 'dnsbl.sorbs.net', 'psbl.surriel.com'];
        $listed = [];
        foreach ($lists as $list) {
            $records = @dns_get_record($reversed . '.' . $list, DNS_A);
            if (is_array($records) && !empty($records)) {
                $listed[] = $list;
            }
        }
        return ['ok' => empty($listed), 'listed' => $listed, 'message' => empty($listed) ? 'Limpio' : ('Listado en: ' . implode(', ', $listed))];
    }

    private static function deliverabilityScore(array $checks): array
    {
        $keys = ['spf', 'dkim', 'dmarc', 'ptr', 'blacklists'];
        $ok = 0;
        foreach ($keys as $key) {
            if (($checks[$key]['ok'] ?? false) === true) {
                $ok++;
            }
        }
        return ['ok' => $ok, 'total' => count($keys)];
    }

    // ═══════════════════════════════════════════════════════════
    // ─── Private Relay Domains / Users ───────────────────────
    // ═══════════════════════════════════════════════════════════

    public static function getRelayDomains(): array
    {
        try {
            return Database::fetchAll("SELECT * FROM mail_relay_domains ORDER BY domain");
        } catch (\Throwable) {
            return [];
        }
    }

    public static function getRelayUsers(): array
    {
        try {
            return Database::fetchAll("SELECT id, username, description, enabled, rate_limit_per_hour, allowed_from_domains,
                created_at, updated_at, (COALESCE(password_encrypted, '') <> '') AS has_recoverable_password
                FROM mail_relay_users ORDER BY username");
        } catch (\Throwable) {
            return [];
        }
    }

    public static function createRelayDomain(string $domain): array
    {
        try {
            $domain = self::normalizeDomain($domain);
            if ($domain === '') return ['ok' => false, 'error' => 'Dominio no valido'];
            if (Database::fetchOne("SELECT id FROM mail_relay_domains WHERE domain = :d", ['d' => $domain])) {
                return ['ok' => false, 'error' => 'El dominio ya existe en el relay'];
            }

            $nodeResult = self::runRelayNodeAction('mail_relay_create_domain', ['domain' => $domain]);
            if (!($nodeResult['ok'] ?? false)) return $nodeResult;

            $data = $nodeResult['data'] ?? $nodeResult;
            $publicKey = (string)($data['dkim_public_key'] ?? '');
            $privateKey = (string)($data['dkim_private_key'] ?? '');
            $selector = (string)($data['dkim_selector'] ?? 'default');
            if ($publicKey === '' || $privateKey === '') {
                return ['ok' => false, 'error' => 'OpenDKIM creo el dominio, pero no devolvio clave DKIM completa. Revisa permisos de /etc/opendkim/keys.'];
            }

            $checks = self::checkRelayDomainDns($domain, $publicKey, $selector);
            $active = ($checks['spf']['ok'] ?? false) && ($checks['dkim']['ok'] ?? false) && ($checks['dmarc']['ok'] ?? false);

            Database::insert('mail_relay_domains', [
                'domain' => $domain,
                'dkim_selector' => $selector,
                'dkim_private_key' => ReplicationService::encryptPassword($privateKey),
                'dkim_public_key' => $publicKey,
                'spf_verified' => self::pgBool($checks['spf']['ok'] ?? false),
                'dkim_verified' => self::pgBool($checks['dkim']['ok'] ?? false),
                'dmarc_verified' => self::pgBool($checks['dmarc']['ok'] ?? false),
                'status' => $active ? 'active' : 'pending',
                'last_dns_check_at' => date('Y-m-d H:i:s'),
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

            return ['ok' => true, 'domain' => $domain, 'dkim_public_key' => $publicKey, 'dkim_txt' => self::dkimTxtValue($publicKey)];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Error creando dominio relay: ' . $e->getMessage()];
        }
    }

    public static function refreshRelayDomain(int $id): array
    {
        $row = Database::fetchOne("SELECT * FROM mail_relay_domains WHERE id = :id", ['id' => $id]);
        if (!$row) return ['ok' => false, 'error' => 'Dominio no encontrado'];

        $checks = self::checkRelayDomainDns(
            (string)$row['domain'],
            (string)($row['dkim_public_key'] ?? ''),
            (string)($row['dkim_selector'] ?? 'default')
        );
        $active = ($checks['spf']['ok'] ?? false) && ($checks['dkim']['ok'] ?? false) && ($checks['dmarc']['ok'] ?? false);
        Database::update('mail_relay_domains', [
            'spf_verified' => self::pgBool($checks['spf']['ok'] ?? false),
            'dkim_verified' => self::pgBool($checks['dkim']['ok'] ?? false),
            'dmarc_verified' => self::pgBool($checks['dmarc']['ok'] ?? false),
            'status' => $active ? 'active' : 'pending',
            'last_dns_check_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ], 'id = :id', ['id' => $id]);

        return ['ok' => true, 'checks' => $checks, 'status' => $active ? 'active' : 'pending'];
    }

    public static function refreshAllRelayDomains(): array
    {
        $rows = self::getRelayDomains();
        if (empty($rows)) {
            return [
                'ok' => true,
                'total' => 0,
                'updated' => 0,
                'active' => 0,
                'pending' => 0,
                'errors' => [],
            ];
        }

        $updated = 0;
        $active = 0;
        $pending = 0;
        $errors = [];
        $pendingDomains = [];

        foreach ($rows as $row) {
            $id = (int)($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }

            $result = self::refreshRelayDomain($id);
            if (!($result['ok'] ?? false)) {
                $errors[] = [
                    'id' => $id,
                    'domain' => (string)($row['domain'] ?? ''),
                    'error' => (string)($result['error'] ?? 'Error desconocido'),
                ];
                continue;
            }

            $updated++;
            if (($result['status'] ?? '') === 'active') {
                $active++;
            } else {
                $pending++;
                $checks = is_array($result['checks'] ?? null) ? $result['checks'] : [];
                $missing = [];
                foreach (['spf', 'dkim', 'dmarc', 'a', 'ptr'] as $key) {
                    if (($checks[$key]['ok'] ?? false) !== true) {
                        $missing[] = $key;
                    }
                }
                $pendingDomains[] = [
                    'id' => $id,
                    'domain' => (string)($row['domain'] ?? ''),
                    'missing' => $missing,
                ];
            }
        }

        return [
            'ok' => empty($errors),
            'total' => count($rows),
            'updated' => $updated,
            'active' => $active,
            'pending' => $pending,
            'pending_domains' => $pendingDomains,
            'errors' => $errors,
        ];
    }

    public static function deleteRelayDomain(int $id): array
    {
        $row = Database::fetchOne("SELECT * FROM mail_relay_domains WHERE id = :id", ['id' => $id]);
        if (!$row) return ['ok' => false, 'error' => 'Dominio no encontrado'];

        $nodeResult = self::runRelayNodeAction('mail_relay_delete_domain', ['domain' => $row['domain']]);
        if (!($nodeResult['ok'] ?? false)) return $nodeResult;
        Database::delete('mail_relay_domains', 'id = :id', ['id' => $id]);
        return ['ok' => true];
    }

    public static function createRelayUser(string $username, string $description, int $limit, string $domains = ''): array
    {
        try {
            $username = strtolower(trim($username));
            if (!preg_match('/^[a-z0-9][a-z0-9_.-]{2,120}$/', $username)) {
                return ['ok' => false, 'error' => 'Usuario no valido. Usa letras, numeros, punto, guion o guion bajo.'];
            }
            if (Database::fetchOne("SELECT id FROM mail_relay_users WHERE username = :u", ['u' => $username])) {
                return ['ok' => false, 'error' => 'El usuario ya existe'];
            }

            $password = bin2hex(random_bytes(24));
            $nodeResult = self::runRelayNodeAction('mail_relay_create_user', ['username' => $username, 'password' => $password]);
            if (!($nodeResult['ok'] ?? false)) return $nodeResult;

            Database::insert('mail_relay_users', [
                'username' => $username,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'password_encrypted' => ReplicationService::encryptPassword($password),
                'description' => trim($description),
                'enabled' => true,
                'rate_limit_per_hour' => max(1, $limit),
                'allowed_from_domains' => trim($domains),
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

            return ['ok' => true, 'username' => $username, 'password' => $password];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Error creando usuario relay: ' . $e->getMessage()];
        }
    }

    public static function updateRelayUser(int $id, string $description, int $limit, string $domains = '', string $passwordMode = 'keep', string $customPassword = ''): array
    {
        try {
            $row = Database::fetchOne("SELECT * FROM mail_relay_users WHERE id = :id", ['id' => $id]);
            if (!$row) {
                return ['ok' => false, 'error' => 'Usuario no encontrado'];
            }

            $passwordMode = strtolower(trim($passwordMode));
            if (!in_array($passwordMode, ['keep', 'generate', 'custom'], true)) {
                $passwordMode = 'keep';
            }

            $newPassword = '';
            if ($passwordMode === 'generate') {
                $newPassword = bin2hex(random_bytes(24));
            } elseif ($passwordMode === 'custom') {
                $newPassword = trim($customPassword);
                if (strlen($newPassword) < 12) {
                    return ['ok' => false, 'error' => 'La nueva password debe tener al menos 12 caracteres.'];
                }
            }

            if ($newPassword !== '') {
                $nodeResult = self::runRelayNodeAction('mail_relay_update_user', [
                    'username' => (string)$row['username'],
                    'password' => $newPassword,
                ]);
                if (!($nodeResult['ok'] ?? false)) {
                    return $nodeResult;
                }
            }

            $data = [
                'description' => trim($description),
                'rate_limit_per_hour' => max(1, $limit),
                'allowed_from_domains' => trim($domains),
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            if ($newPassword !== '') {
                $data['password_hash'] = password_hash($newPassword, PASSWORD_DEFAULT);
                $data['password_encrypted'] = ReplicationService::encryptPassword($newPassword);
            }

            Database::update('mail_relay_users', $data, 'id = :id', ['id' => $id]);

            return [
                'ok' => true,
                'username' => (string)$row['username'],
                'password_changed' => $newPassword !== '',
                'password' => $newPassword,
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Error actualizando usuario relay: ' . $e->getMessage()];
        }
    }

    public static function getMailMigrations(int $limit = 10): array
    {
        try {
            $limit = max(1, min(50, $limit));
            return Database::fetchAll("SELECT mm.*, src.name AS source_node_name, dst.name AS target_node_name
                FROM mail_migrations mm
                LEFT JOIN cluster_nodes src ON src.id = mm.source_node_id
                LEFT JOIN cluster_nodes dst ON dst.id = mm.target_node_id
                ORDER BY mm.created_at DESC
                LIMIT {$limit}");
        } catch (\Throwable) {
            return [];
        }
    }

    public static function createMailMigrationPreflight(string $mode, int $targetNodeId, ?int $createdBy = null): array
    {
        $mode = self::normalizeMailMigrationMode($mode);
        if ($mode === '') return ['ok' => false, 'error' => 'Modo de migracion no valido'];

        $target = ClusterService::getNode($targetNodeId);
        if (!$target) return ['ok' => false, 'error' => 'Nodo destino no encontrado'];

        $progress = self::buildMailMigrationPreflight($mode, $target);
        $status = empty($progress['blocking']) ? 'preflight_ok' : 'blocked';
        $id = self::insertMailMigration([
            'mode' => $mode,
            'source_node_id' => self::currentMailSourceNodeId($mode),
            'target_node_id' => $targetNodeId,
            'status' => $status,
            'stage' => 'preflight',
            'dry_run' => true,
            'switch_routing' => false,
            'domains_json' => json_encode($progress['domains'] ?? []),
            'progress_json' => json_encode($progress),
            'error_message' => $progress['summary'] ?? null,
            'created_by' => $createdBy,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return ['ok' => true, 'id' => $id, 'status' => $status, 'progress' => $progress];
    }

    public static function migrateRelayToNode(int $targetNodeId, bool $switchRouting, ?int $createdBy = null): array
    {
        $target = ClusterService::getNode($targetNodeId);
        if (!$target) return ['ok' => false, 'error' => 'Nodo destino no encontrado'];

        $preflight = self::buildMailMigrationPreflight('relay', $target);
        if (!empty($preflight['blocking'])) {
            $id = self::insertMailMigration([
                'mode' => 'relay',
                'source_node_id' => self::currentMailSourceNodeId('relay'),
                'target_node_id' => $targetNodeId,
                'status' => 'blocked',
                'stage' => 'preflight',
                'dry_run' => false,
                'switch_routing' => $switchRouting,
                'domains_json' => json_encode($preflight['domains'] ?? []),
                'progress_json' => json_encode($preflight),
                'error_message' => $preflight['summary'] ?? 'Preflight bloqueado',
                'created_by' => $createdBy,
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            return ['ok' => false, 'id' => $id, 'error' => $preflight['summary'] ?? 'Preflight bloqueado', 'progress' => $preflight];
        }

        $id = self::insertMailMigration([
            'mode' => 'relay',
            'source_node_id' => self::currentMailSourceNodeId('relay'),
            'target_node_id' => $targetNodeId,
            'status' => 'running',
            'stage' => 'importing_relay',
            'dry_run' => false,
            'switch_routing' => $switchRouting,
            'domains_json' => json_encode($preflight['domains'] ?? []),
            'progress_json' => json_encode($preflight),
            'created_by' => $createdBy,
            'started_at' => date('Y-m-d H:i:s'),
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $progress = $preflight;
        $progress['imported_domains'] = [];
        $progress['imported_users'] = [];

        try {
            foreach (Database::fetchAll("SELECT * FROM mail_relay_domains ORDER BY domain") as $domain) {
                $privateKey = self::decryptOrPlainPem((string)($domain['dkim_private_key'] ?? ''));
                if ($privateKey === '') {
                    throw new \RuntimeException('No se puede migrar DKIM de ' . $domain['domain'] . ': clave privada no recuperable');
                }
                $result = self::callMailNodeAction($target, 'mail_relay_import_domain', [
                    'domain' => (string)$domain['domain'],
                    'selector' => (string)($domain['dkim_selector'] ?? 'default'),
                    'dkim_private_key' => $privateKey,
                    'dkim_public_key' => (string)($domain['dkim_public_key'] ?? ''),
                ], 120);
                if (!($result['ok'] ?? false)) {
                    throw new \RuntimeException('Error importando dominio relay ' . $domain['domain'] . ': ' . ($result['error'] ?? 'error remoto'));
                }
                $progress['imported_domains'][] = (string)$domain['domain'];
            }

            foreach (Database::fetchAll("SELECT * FROM mail_relay_users ORDER BY username") as $user) {
                $password = ReplicationService::decryptPassword((string)($user['password_encrypted'] ?? ''));
                if ($password === '') {
                    throw new \RuntimeException('Usuario relay legacy sin password recuperable: ' . $user['username'] . '. Regenera ese usuario antes de migrar.');
                }
                $result = self::callMailNodeAction($target, 'mail_relay_import_user', [
                    'username' => (string)$user['username'],
                    'password' => $password,
                ], 120);
                if (!($result['ok'] ?? false)) {
                    throw new \RuntimeException('Error importando usuario relay ' . $user['username'] . ': ' . ($result['error'] ?? 'error remoto'));
                }
                $progress['imported_users'][] = (string)$user['username'];
            }

            if ($switchRouting) {
                Settings::set('mail_setup_node_id', (string)$targetNodeId);
                $progress['routing_switched'] = true;
            }

            Database::update('mail_migrations', [
                'status' => 'completed',
                'stage' => 'completed',
                'progress_json' => json_encode($progress),
                'completed_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ], 'id = :id', ['id' => $id]);

            return ['ok' => true, 'id' => $id, 'progress' => $progress];
        } catch (\Throwable $e) {
            $progress['error'] = $e->getMessage();
            Database::update('mail_migrations', [
                'status' => 'failed',
                'stage' => 'failed',
                'progress_json' => json_encode($progress),
                'error_message' => $e->getMessage(),
                'completed_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ], 'id = :id', ['id' => $id]);
            return ['ok' => false, 'id' => $id, 'error' => $e->getMessage(), 'progress' => $progress];
        }
    }

    public static function deleteRelayUser(int $id): array
    {
        $row = Database::fetchOne("SELECT * FROM mail_relay_users WHERE id = :id", ['id' => $id]);
        if (!$row) return ['ok' => false, 'error' => 'Usuario no encontrado'];

        $nodeResult = self::runRelayNodeAction('mail_relay_delete_user', ['username' => $row['username']]);
        if (!($nodeResult['ok'] ?? false)) return $nodeResult;
        Database::delete('mail_relay_users', 'id = :id', ['id' => $id]);
        return ['ok' => true];
    }

    public static function getRelayLogEntries(int $limit = 30, int $offset = 0): array
    {
        $page = self::getRelayLogPage(max(1, intdiv(max(0, $offset), max(1, $limit)) + 1), $limit);
        return $page['entries'];
    }

    public static function getRelayLogPage(int $page = 1, int $perPage = 25, bool $all = false): array
    {
        $page = max(1, $page);
        $perPage = max(5, min(1000, $perPage));
        // La importación de mail.log la hace el cron bin/mail-log-ingest.php
        // (incremental, cada minuto); aquí solo se lee de BD para no bloquear la página.
        // "Vaciar" no borra el histórico: guarda la hora y aquí solo se ve lo posterior
        // (salvo $all). Antes vaciaba solo el fichero y la tabla seguía igual.
        $clearedAt = $all ? '' : (string)Settings::get('mail_relay_log_cleared_at', '');
        $where = $clearedAt !== '' ? 'WHERE event_at > :cut' : '';
        $params = $clearedAt !== '' ? ['cut' => $clearedAt] : [];

        try {
            self::ensureRelayEventsTable();
            $totalRow = Database::fetchOne("SELECT COUNT(*) AS cnt FROM mail_relay_events {$where}", $params);
            $total = (int)($totalRow['cnt'] ?? 0);
            $hidden = 0;
            if ($clearedAt !== '') {
                $allRow = Database::fetchOne("SELECT COUNT(*) AS cnt FROM mail_relay_events");
                $hidden = max(0, (int)($allRow['cnt'] ?? 0) - $total);
            }
            $pages = max(1, (int)ceil($total / $perPage));
            $page = min($page, $pages);
            $offset = ($page - 1) * $perPage;
            $rows = Database::fetchAll(
                "SELECT log_timestamp, domain, sender, recipient, status, relay, dsn, detail, raw_line
                 FROM mail_relay_events
                 {$where}
                 ORDER BY event_at DESC, id DESC
                 LIMIT {$perPage} OFFSET {$offset}",
                $params
            );

            return [
                'entries' => array_map(static fn(array $row): array => [
                    'timestamp' => (string)($row['log_timestamp'] ?? ''),
                    'domain' => (string)($row['domain'] ?? ''),
                    'from' => (string)($row['sender'] ?? ''),
                    'to' => (string)($row['recipient'] ?? ''),
                    'status' => (string)($row['status'] ?? ''),
                    'relay' => (string)($row['relay'] ?? ''),
                    'dsn' => (string)($row['dsn'] ?? ''),
                    'detail' => (string)($row['detail'] ?? ''),
                    'line' => (string)($row['raw_line'] ?? ''),
                ], $rows),
                'total' => $total,
                'hidden' => $hidden,
                'cleared_at' => $clearedAt,
                'page' => $page,
                'per_page' => $perPage,
                'pages' => $pages,
            ];
        } catch (\Throwable) {
            return ['entries' => [], 'total' => 0, 'hidden' => 0, 'cleared_at' => '', 'page' => 1, 'per_page' => $perPage, 'pages' => 1];
        }
    }

    public static function getDeliveryLogStats(int $scanLines = 20000): array
    {
        // Solo lectura de BD. La importación de mail.log la hace el cron
        // bin/mail-log-ingest.php (incremental, cada minuto): hacerla aquí costaba
        // ~3 s en CADA carga de Mail → general. $scanLines se mantiene por compat.
        $stats = [
            'available' => true,
            'sent' => 0,
            'deferred' => 0,
            'bounced' => 0,
            'total' => 0,
            'last_sent_at' => '',
        ];

        try {
            self::ensureRelayEventsTable();
            foreach (Database::fetchAll("SELECT status, COUNT(*) AS cnt FROM mail_relay_events GROUP BY status") as $row) {
                $status = (string)($row['status'] ?? '');
                if (array_key_exists($status, $stats)) {
                    $stats[$status] = (int)($row['cnt'] ?? 0);
                    $stats['total'] += (int)($row['cnt'] ?? 0);
                }
            }
            $last = Database::fetchOne("SELECT log_timestamp FROM mail_relay_events WHERE status = 'sent' ORDER BY event_at DESC, id DESC LIMIT 1");
            if ($last) {
                $stats['last_sent_at'] = (string)($last['log_timestamp'] ?? '');
            }
        } catch (\Throwable) {
            $stats['available'] = false;
        }

        return $stats;
    }

    public static function clearRelayLog(): array
    {
        $archived = self::ingestRelayLogFromFile(60000);
        $candidates = ['/var/log/mail.log', '/var/log/maillog'];
        $targets = [];
        foreach ($candidates as $candidate) {
            if (!is_file($candidate)) {
                continue;
            }
            $real = realpath($candidate) ?: $candidate;
            $targets[$real] = $real;
        }

        if (empty($targets)) {
            return ['ok' => false, 'error' => 'No se encontro mail.log/maillog en este nodo.'];
        }

        $errors = [];
        $cleared = [];
        foreach ($targets as $path) {
            $ok = @file_put_contents($path, '') !== false;
            if (!$ok) {
                $output = trim((string)shell_exec('truncate -s 0 ' . escapeshellarg($path) . ' 2>&1'));
                $ok = $output === '';
                if (!$ok) {
                    $errors[] = basename($path) . ': ' . $output;
                }
            }
            if ($ok) {
                $cleared[] = $path;
            }
        }

        if (!empty($errors)) {
            return ['ok' => false, 'error' => implode(' | ', $errors)];
        }
        // La tabla del panel empieza de cero desde ahora (el histórico sigue en la BD).
        Settings::set('mail_relay_log_cleared_at', date('Y-m-d H:i:s'));

        return ['ok' => true, 'files' => $cleared, 'archived' => $archived];
    }

    private static function ensureRelayEventsTable(): void
    {
        static $ensured = false;
        if ($ensured) {
            return;
        }

        Database::query("CREATE TABLE IF NOT EXISTS mail_relay_events (
            id BIGSERIAL PRIMARY KEY,
            line_hash CHAR(64) NOT NULL UNIQUE,
            event_at TIMESTAMP NOT NULL,
            log_timestamp VARCHAR(32) NOT NULL DEFAULT '',
            domain VARCHAR(255) NOT NULL DEFAULT '',
            sender VARCHAR(320) NOT NULL DEFAULT '',
            recipient VARCHAR(320) NOT NULL DEFAULT '',
            status VARCHAR(20) NOT NULL,
            relay VARCHAR(255) NOT NULL DEFAULT '',
            dsn VARCHAR(64) NOT NULL DEFAULT '',
            detail TEXT NOT NULL DEFAULT '',
            raw_line TEXT NOT NULL,
            source_file VARCHAR(255) NOT NULL DEFAULT '',
            created_at TIMESTAMP NOT NULL DEFAULT NOW()
        )");
        Database::query("CREATE INDEX IF NOT EXISTS idx_mail_relay_events_event_at ON mail_relay_events(event_at DESC)");
        Database::query("CREATE INDEX IF NOT EXISTS idx_mail_relay_events_status ON mail_relay_events(status)");
        Database::query("CREATE INDEX IF NOT EXISTS idx_mail_relay_events_domain ON mail_relay_events(domain)");
        $ensured = true;
    }

    private static function deliveryLogFile(): string
    {
        return is_readable('/var/log/mail.log') ? '/var/log/mail.log' : (is_readable('/var/log/maillog') ? '/var/log/maillog' : '');
    }

    /**
     * Importa mail.log a mail_relay_events de forma INCREMENTAL. Lo llama el cron
     * bin/mail-log-ingest.php (cada minuto), NUNCA la carga de una página.
     *
     * Antes cada visita a Mail → general releía las últimas 20.000 líneas de un
     * mail.log de decenas de MB: ~3 s de los 3,3 s que tardaba la página. Ahora el
     * cron recuerda hasta qué byte leyó (estado en storage/cache, local a este
     * nodo) y solo procesa lo nuevo. Si el log rotó (cambio de inodo o menor
     * tamaño), es la primera vez, o el hueco es enorme, vuelve a las últimas
     * 20.000 líneas como antes. Se lee con un solape de 256 KB para no perder el
     * remitente (from=) de colas que quedan a caballo del corte; las líneas
     * repetidas se descartan solas por ON CONFLICT (line_hash).
     */
    public static function ingestDeliveryLogIncremental(): int
    {
        $file = self::deliveryLogFile();
        if ($file === '') {
            return 0;
        }
        clearstatcache(true, $file);
        $st = @stat($file);
        if (!$st) {
            return 0;
        }
        $inode = (int)$st['ino'];
        $size  = (int)$st['size'];

        $stateFile = PANEL_ROOT . '/storage/cache/mail-log-ingest.json';
        $state = json_decode((string)@file_get_contents($stateFile), true) ?: [];
        $prevOffset = (int)($state['offset'] ?? 0);
        $sameFile   = (int)($state['inode'] ?? -1) === $inode && $prevOffset > 0 && $prevOffset <= $size;
        $maxChunk   = 20 * 1024 * 1024; // hueco > 20 MB → mejor la cola del fichero

        $newOffset = $size;
        if (!$sameFile || ($size - $prevOffset) > $maxChunk) {
            $count = self::ingestRelayLogFromFile(20000);
        } elseif ($size === $prevOffset) {
            $count = 0;
        } else {
            $start = max(0, $prevOffset - 262144);
            $fh = @fopen($file, 'rb');
            if (!$fh) {
                return 0;
            }
            fseek($fh, $start);
            $chunk = (string)stream_get_contents($fh, $size - $start);
            fclose($fh);
            // Descartar la primera línea (probablemente cortada) si no empezamos en 0,
            // y la última si aún se está escribiendo (sin salto de línea final).
            if ($start > 0 && ($nl = strpos($chunk, "\n")) !== false) {
                $chunk = substr($chunk, $nl + 1);
                $start += $nl + 1;
            }
            $lastNl = strrpos($chunk, "\n");
            if ($lastNl === false) {
                return 0; // aún no hay una línea completa nueva
            }
            $newOffset = $start + $lastNl + 1;
            $count = self::ingestRelayLogFromFile(0, explode("\n", substr($chunk, 0, $lastNl)));
        }

        @mkdir(dirname($stateFile), 0755, true);
        @file_put_contents($stateFile, json_encode([
            'file' => $file, 'inode' => $inode, 'offset' => $newOffset, 'at' => time(), 'ingested' => $count,
        ]));
        return $count;
    }

    private static function ingestRelayLogFromFile(int $scanLines = 20000, ?array $lines = null): int
    {
        $file = self::deliveryLogFile();
        if ($file === '') {
            return 0;
        }

        try {
            self::ensureRelayEventsTable();
            if ($lines === null) {
                $scanLines = max(1000, min(60000, $scanLines));
                $lines = explode("\n", trim((string)shell_exec('tail -n ' . $scanLines . ' ' . escapeshellarg($file) . ' 2>/dev/null')));
            }
            $pdo = Database::connect();
            $stmt = $pdo->prepare("
                INSERT INTO mail_relay_events
                    (line_hash, event_at, log_timestamp, domain, sender, recipient, status, relay, dsn, detail, raw_line, source_file)
                VALUES
                    (:line_hash, :event_at, :log_timestamp, :domain, :sender, :recipient, :status, :relay, :dsn, :detail, :raw_line, :source_file)
                ON CONFLICT (line_hash) DO UPDATE SET
                    domain = CASE WHEN mail_relay_events.domain = '' AND EXCLUDED.domain <> '' THEN EXCLUDED.domain ELSE mail_relay_events.domain END,
                    sender = CASE WHEN mail_relay_events.sender = '' AND EXCLUDED.sender <> '' THEN EXCLUDED.sender ELSE mail_relay_events.sender END,
                    recipient = CASE WHEN mail_relay_events.recipient = '' AND EXCLUDED.recipient <> '' THEN EXCLUDED.recipient ELSE mail_relay_events.recipient END,
                    relay = CASE WHEN mail_relay_events.relay = '' AND EXCLUDED.relay <> '' THEN EXCLUDED.relay ELSE mail_relay_events.relay END,
                    dsn = CASE WHEN mail_relay_events.dsn = '' AND EXCLUDED.dsn <> '' THEN EXCLUDED.dsn ELSE mail_relay_events.dsn END,
                    detail = CASE WHEN mail_relay_events.detail = '' AND EXCLUDED.detail <> '' THEN EXCLUDED.detail ELSE mail_relay_events.detail END
                WHERE
                    (mail_relay_events.domain = '' AND EXCLUDED.domain <> '')
                    OR (mail_relay_events.sender = '' AND EXCLUDED.sender <> '')
                    OR (mail_relay_events.recipient = '' AND EXCLUDED.recipient <> '')
                    OR (mail_relay_events.relay = '' AND EXCLUDED.relay <> '')
                    OR (mail_relay_events.dsn = '' AND EXCLUDED.dsn <> '')
                    OR (mail_relay_events.detail = '' AND EXCLUDED.detail <> '')
            ");

            $inserted = 0;
            $queueSenders = [];
            foreach ($lines as $line) {
                if (preg_match('/postfix\/[a-z0-9_-]+\[[0-9]+\]:\s+([A-Z0-9]{5,}):\s+.*from=<([^>]*)>/i', $line, $fromMatch)) {
                    $queueId = strtoupper((string)$fromMatch[1]);
                    $sender = trim((string)$fromMatch[2]);
                    if ($queueId !== '' && $sender !== '') {
                        $queueSenders[$queueId] = $sender;
                    }
                }
            }

            foreach ($lines as $line) {
                $event = self::parseRelayLogLine($line, $file, $queueSenders);
                if ($event === null) {
                    continue;
                }
                $stmt->execute($event);
                $inserted += $stmt->rowCount() > 0 ? 1 : 0;
            }
            return $inserted;
        } catch (\Throwable) {
            return 0;
        }
    }

    private static function parseRelayLogLine(string $line, string $sourceFile, array $queueSenders = []): ?array
    {
        $line = trim($line);
        if ($line === '' || !str_contains($line, 'postfix/') || !preg_match('/status=(sent|deferred|bounced)/', $line, $sm)) {
            return null;
        }

        preg_match('/postfix\/[a-z0-9_-]+\[[0-9]+\]:\s+([A-Z0-9]{5,}):/i', $line, $qm);
        preg_match('/from=<([^>]*)>/', $line, $fm);
        preg_match('/to=<([^>]*)>/', $line, $tm);
        preg_match('/relay=([^, ]+)/', $line, $rm);
        preg_match('/dsn=([^, ]+)/', $line, $dm);
        $from = $fm[1] ?? '';
        if ($from === '' && !empty($qm[1])) {
            $from = (string)($queueSenders[strtoupper((string)$qm[1])] ?? '');
        }
        $domain = str_contains($from, '@') ? strtolower(substr(strrchr($from, '@'), 1)) : '';
        $detail = '';
        if (preg_match('/status=(?:sent|deferred|bounced)\s+\((.*)\)\s*$/', $line, $detailMatch)) {
            $detail = $detailMatch[1];
        }

        $logTimestamp = substr($line, 0, 15);
        $eventAt = self::parseMailLogTimestamp($logTimestamp);

        return [
            'line_hash' => hash('sha256', $line),
            'event_at' => $eventAt,
            'log_timestamp' => $logTimestamp,
            'domain' => $domain,
            'sender' => $from,
            'recipient' => $tm[1] ?? '',
            'status' => $sm[1],
            'relay' => $rm[1] ?? '',
            'dsn' => $dm[1] ?? '',
            'detail' => $detail,
            'raw_line' => $line,
            'source_file' => $sourceFile,
        ];
    }

    private static function parseMailLogTimestamp(string $timestamp): string
    {
        $date = \DateTime::createFromFormat('Y M j H:i:s', date('Y') . ' ' . trim($timestamp));
        if (!$date) {
            return date('Y-m-d H:i:s');
        }
        if ($date->getTimestamp() > time() + 86400) {
            $date->modify('-1 year');
        }
        return $date->format('Y-m-d H:i:s');
    }

    public static function getMailQueueEntries(int $limit = 200): array
    {
        $limit = max(1, min(500, $limit));
        $out = [];
        $code = 0;
        exec('postqueue -j 2>/dev/null', $out, $code);
        if ($code !== 0 || empty($out)) {
            return [];
        }

        $entries = [];
        foreach ($out as $line) {
            $row = json_decode($line, true);
            if (!is_array($row)) {
                continue;
            }

            $recipients = [];
            foreach (($row['recipients'] ?? []) as $recipient) {
                if (is_array($recipient)) {
                    $recipients[] = (string)($recipient['address'] ?? $recipient['recipient'] ?? '');
                } else {
                    $recipients[] = (string)$recipient;
                }
            }
            $recipients = array_values(array_filter($recipients, static fn($v) => $v !== ''));
            $arrival = (int)($row['arrival_time'] ?? 0);

            $entries[] = [
                'queue_id' => (string)($row['queue_id'] ?? ''),
                'queue_name' => (string)($row['queue_name'] ?? ''),
                'arrival_time' => $arrival > 0 ? date('M d H:i:s', $arrival) : '-',
                'size' => (int)($row['message_size'] ?? 0),
                'sender' => (string)($row['sender'] ?? ''),
                'recipients' => $recipients,
                'reason' => (string)($row['reason'] ?? ''),
            ];

            if (count($entries) >= $limit) {
                break;
            }
        }

        return $entries;
    }

    public static function flushMailQueue(): array
    {
        return self::runPostfixQueueCommand('postqueue -f 2>&1');
    }

    public static function deleteMailQueue(string $scope): array
    {
        $target = $scope === 'deferred' ? 'ALL deferred' : 'ALL';
        return self::runPostfixQueueCommand('postsuper -d ' . $target . ' 2>&1');
    }

    public static function deleteMailQueueMessage(string $queueId): array
    {
        $queueId = strtoupper(trim($queueId));
        if (!preg_match('/^[A-F0-9]{5,32}[*!]?$/', $queueId)) {
            return ['ok' => false, 'error' => 'Queue ID no valido'];
        }

        return self::runPostfixQueueCommand('postsuper -d ' . escapeshellarg(rtrim($queueId, '*!')) . ' 2>&1');
    }

    private static function runPostfixQueueCommand(string $cmd): array
    {
        $out = [];
        $code = 0;
        exec($cmd, $out, $code);
        $output = trim(implode("\n", $out));
        return [
            'ok' => $code === 0,
            'output' => $output,
            'error' => $code === 0 ? null : ($output !== '' ? $output : "exit {$code}"),
        ];
    }

    private static function normalizeMailMigrationMode(string $mode): string
    {
        $mode = strtolower(trim($mode));
        return in_array($mode, ['satellite', 'relay', 'full'], true) ? $mode : '';
    }

    private static function decryptOrPlainPem(string $stored): string
    {
        $decrypted = ReplicationService::decryptPassword($stored);
        if ($decrypted !== '') return $decrypted;
        return str_contains($stored, 'BEGIN') ? $stored : '';
    }

    private static function pgBool(mixed $value): string
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 't' : 'f';
    }

    private static function currentMailSourceNodeId(string $mode): ?int
    {
        $setting = Settings::get('mail_setup_node_id', 'local');
        if ($mode === 'relay' && ctype_digit((string)$setting)) {
            return (int)$setting;
        }
        return null;
    }

    private static function insertMailMigration(array $data): int
    {
        $columns = array_keys($data);
        $quoted = implode(', ', $columns);
        $placeholders = implode(', ', array_map(static fn($k) => ':' . $k, $columns));
        $stmt = Database::query("INSERT INTO mail_migrations ({$quoted}) VALUES ({$placeholders}) RETURNING id", $data);
        return (int)$stmt->fetchColumn();
    }

    private static function callMailNodeAction(array $node, string $action, array $payload, int $timeout = 60): array
    {
        $token = ReplicationService::decryptPassword($node['auth_token'] ?? '');
        $result = ClusterService::callNodeDirect((string)$node['api_url'], $token, 'POST', 'api/cluster/action', [
            'action' => $action,
            'payload' => $payload,
        ], $timeout, [
            'metadata' => $node['metadata'] ?? null,
            'node_id' => (int)($node['id'] ?? 0),
        ]);
        return $result['data'] ?? ['ok' => false, 'error' => $result['error'] ?? 'Remote action failed'];
    }

    private static function buildMailMigrationPreflight(string $mode, array $target): array
    {
        $blocking = [];
        $warnings = [];
        $domains = [];
        $sourceNodeId = self::currentMailSourceNodeId($mode);

        if ($sourceNodeId !== null && $sourceNodeId === (int)$target['id']) {
            $blocking[] = 'El nodo destino ya es el nodo activo para este modo.';
        }

        if ($mode === 'relay') {
            $domains = array_map(static fn($r) => $r['domain'], Database::fetchAll("SELECT domain FROM mail_relay_domains ORDER BY domain"));
            $legacy = Database::fetchOne("SELECT COUNT(*) AS cnt FROM mail_relay_users WHERE COALESCE(password_encrypted, '') = ''");
            if ((int)($legacy['cnt'] ?? 0) > 0) {
                $blocking[] = (int)$legacy['cnt'] . ' usuario(s) relay legacy no tienen password recuperable. Regeneralos antes de migrar.';
            }
            $missingDkim = Database::fetchOne("SELECT COUNT(*) AS cnt FROM mail_relay_domains WHERE COALESCE(dkim_private_key, '') = ''");
            if ((int)($missingDkim['cnt'] ?? 0) > 0) {
                $blocking[] = (int)$missingDkim['cnt'] . ' dominio(s) relay no tienen clave DKIM privada recuperable.';
            }
        } elseif ($mode === 'full') {
            $domains = array_map(static fn($r) => $r['domain'], Database::fetchAll("SELECT domain FROM mail_domains ORDER BY domain"));
            $blocking[] = 'La migracion full mail requiere rsync de Maildirs, pausa de cola y corte controlado. En esta version solo se ejecuta preflight.';
        } elseif ($mode === 'satellite') {
            $warnings[] = 'Satellite no tiene buzones. La migracion copia/recrea Postfix + OpenDKIM; confirma DKIM antes de cambiar el emisor.';
        }

        $remote = self::callMailNodeAction($target, 'mail_migration_preflight', ['mode' => $mode], 30);
        if (!($remote['ok'] ?? false)) {
            $blocking[] = 'No se pudo consultar el nodo destino: ' . ($remote['error'] ?? 'error remoto');
        } else {
            $remoteData = $remote['data'] ?? $remote;
            foreach (($remoteData['blocking'] ?? []) as $issue) {
                $blocking[] = (string)$issue;
            }
            foreach (($remoteData['warnings'] ?? []) as $warning) {
                $warnings[] = (string)$warning;
            }
        }

        return [
            'summary' => empty($blocking) ? 'Preflight correcto' : implode(' ', $blocking),
            'mode' => $mode,
            'source_node_id' => $sourceNodeId,
            'target_node_id' => (int)$target['id'],
            'target_node' => $target['name'] ?? ('#' . (int)$target['id']),
            'domains' => $domains,
            'domain_count' => count($domains),
            'relay_user_count' => (int)($relayUserCountRow['cnt'] ?? 0),
            'blocking' => $blocking,
            'warnings' => $warnings,
            'remote' => $remote['data'] ?? $remote,
            'checked_at' => gmdate('c'),
        ];
    }

    private static function runRelayNodeAction(string $action, array $payload): array
    {
        $target = Settings::get('mail_setup_node_id', 'local');
        if ($target !== '' && $target !== 'local' && ctype_digit($target)) {
            $node = ClusterService::getNode((int)$target);
            if ($node) {
                $token = ReplicationService::decryptPassword($node['auth_token'] ?? '');
                $result = ClusterService::callNodeDirect($node['api_url'], $token, 'POST', 'api/cluster/action', [
                    'action' => $action,
                    'payload' => $payload,
                ], 60, ['metadata' => $node['metadata'] ?? null]);
                return $result['data'] ?? ['ok' => false, 'error' => $result['error'] ?? 'Remote action failed'];
            }
        }

        return match ($action) {
            'mail_relay_create_domain' => self::nodeRelayCreateDomain($payload),
            'mail_relay_delete_domain' => self::nodeRelayDeleteDomain($payload),
            'mail_relay_create_user' => self::nodeRelayCreateUser($payload),
            'mail_relay_update_user' => self::nodeRelayUpdateUser($payload),
            'mail_relay_delete_user' => self::nodeRelayDeleteUser($payload),
            'mail_relay_import_domain' => self::nodeRelayImportDomain($payload),
            'mail_relay_import_user' => self::nodeRelayImportUser($payload),
            'mail_migration_preflight' => self::nodeMailMigrationPreflight($payload),
            default => ['ok' => false, 'error' => 'Unknown relay action'],
        };
    }

    // ── Relay privado de reserva ─────────────────────────────────────────
    // El relay escucha en la IP flotante de la VPN (la que tiene el que manda). En el nodo
    // de relevo se instala igual pero PARADO; el panel lo arranca cuando ese nodo manda y
    // tiene la IP flotante, y lo para cuando deja de mandar. Dominios (con su clave DKIM) y
    // usuarios SMTP (con su contraseña) los envía el que manda por el canal del cluster.

    public static function isRelayStandby(): bool
    {
        return Settings::get('mail_relay_standby', '0') === '1';
    }

    /** ¿Deben estar en marcha Postfix/OpenDKIM del relay en ESTE nodo? */
    public static function relayServicesShouldRun(): bool
    {
        if (!self::isRelayStandby()) {
            return true; // relay normal (sin reserva): como siempre
        }
        if (Settings::get('cluster_role', 'standalone') === 'slave' || Settings::get('cluster_fenced', '0') === '1') {
            return false;
        }
        // Manda: en marcha si este nodo tiene todas las IPs en las que escucha Postfix
        // (con la IP propia del nodo, ensureRelayStandbyListen, no hace falta la flotante).
        $local = (string)shell_exec('ip -4 -o addr show 2>/dev/null');
        foreach (preg_split('/[\s,]+/', trim((string)shell_exec('/usr/sbin/postconf -h inet_interfaces 2>/dev/null'))) ?: [] as $ip) {
            if ($ip === '' || in_array($ip, ['all', 'loopback-only', 'localhost'], true) || str_starts_with($ip, '127.')) {
                continue;
            }
            if (!str_contains($local, ' ' . $ip . '/')) {
                return false;
            }
        }
        return true;
    }

    /** IP propia de este nodo en la red del relay (VPN), que no sea la flotante del master. */
    private static function ownRelayNetIp(): string
    {
        $float = trim((string)Settings::get('mail_relay_wireguard_ip', ''));
        $cidr = trim((string)Settings::get('mail_relay_wireguard_cidr', ''));
        if (!preg_match('#^([\d.]+)/(\d{1,2})$#', $cidr, $c)) {
            return '';
        }
        $mask = $c[2] === '0' ? 0 : (~0 << (32 - (int)$c[2])) & 0xFFFFFFFF;
        $net = ip2long($c[1]) & $mask;
        foreach (preg_split('/\R/', trim((string)shell_exec('ip -4 -o addr show 2>/dev/null'))) ?: [] as $l) {
            if (preg_match('#^\d+:\s+(\S+)\s+inet\s+([\d.]+)/\d+#', $l, $m) && $m[1] !== 'lo' && $m[2] !== $float
                && (ip2long($m[2]) & $mask) === $net) {
                return $m[2];
            }
        }
        return '';
    }

    /**
     * Cada minuto (cluster-worker), en un nodo con relay de reserva: que escuche en SU IP
     * de la VPN (y 127.0.0.1), no en la flotante del master. Así cada servidor conserva su
     * IP, no hace falta "prestarle" la del master al tomar el mando, y la reserva arranca
     * igual. Copia previa de main.cf y master.cf. Devuelve lo hecho ('' si nada).
     */
    public static function ensureRelayStandbyListen(): string
    {
        if (!self::isRelayStandby() || !is_file('/etc/postfix/main.cf') || !is_file('/etc/postfix/master.cf')) {
            return '';
        }
        $float = trim((string)Settings::get('mail_relay_wireguard_ip', ''));
        $own = self::ownRelayNetIp();
        $local = (string)shell_exec('ip -4 -o addr show 2>/dev/null');
        if ($float === '' || $own === '' || str_contains($local, ' ' . $float . '/')) {
            return ''; // sin datos, o la flotante es de este nodo: no se toca
        }
        $ifaces = array_values(array_filter(preg_split('/[\s,]+/', trim((string)shell_exec('/usr/sbin/postconf -h inet_interfaces 2>/dev/null'))) ?: []));
        $masterCf = (string)file_get_contents('/etc/postfix/master.cf');
        $needIf = in_array($float, $ifaces, true);
        $needSvc = (bool)preg_match('/^' . preg_quote($float, '/') . ':587\s+inet/m', $masterCf);
        if (!$needIf && !$needSvc) {
            return '';
        }
        $stamp = date('Ymd-His');
        @copy('/etc/postfix/main.cf', "/etc/postfix/main.cf.bak-{$stamp}");
        @copy('/etc/postfix/master.cf', "/etc/postfix/master.cf.bak-{$stamp}");
        if ($needIf) {
            $new = array_values(array_unique(array_map(static fn($i) => $i === $float ? $own : $i, $ifaces)));
            shell_exec('/usr/sbin/postconf -e ' . escapeshellarg('inet_interfaces = ' . implode(', ', $new)) . ' 2>&1');
        }
        if ($needSvc) {
            $masterCf = preg_replace('/^' . preg_quote($float, '/') . ':587(\s+inet)/m', $own . ':587$1', $masterCf);
            file_put_contents('/etc/postfix/master.cf', $masterCf);
        }
        if (trim((string)shell_exec('systemctl is-active postfix 2>/dev/null')) === 'active') {
            shell_exec('systemctl restart postfix 2>&1');
        }
        LogService::log('mail.relay', 'standby-listen', "Relay de reserva: escucha en {$own} (IP propia) en vez de {$float}");
        return "escucha en {$own} (IP propia) en vez de la flotante {$float}";
    }

    /**
     * Cada minuto (cluster-worker), en un nodo con relay de reserva: Postfix y OpenDKIM en
     * marcha solo si este nodo manda y tiene la IP flotante; parados (y sin arranque al
     * iniciar) si no. Devuelve lo hecho ('' si nada).
     */
    public static function ensureRelayStandbyState(): string
    {
        if (!self::isRelayStandby() || !is_file('/etc/postfix/main.cf')) {
            return '';
        }
        $want = self::relayServicesShouldRun();
        $active = trim((string)shell_exec('systemctl is-active postfix 2>/dev/null')) === 'active';
        if ($want && !$active) {
            shell_exec('systemctl enable --now opendkim 2>&1; systemctl enable --now postfix 2>&1');
            LogService::log('mail.relay', 'standby-start', 'Relay privado arrancado: este nodo manda y tiene la IP flotante');
            return 'relay arrancado (este nodo manda)';
        }
        if (!$want && $active) {
            shell_exec('systemctl disable --now postfix 2>&1; systemctl disable --now opendkim 2>&1');
            LogService::log('mail.relay', 'standby-stop', 'Relay privado parado: este nodo no manda o no tiene la IP flotante');
            return 'relay parado (este nodo no manda)';
        }
        return '';
    }

    /**
     * Ruta REAL del socket de OpenDKIM de este servidor: la ruta no es la misma en todos (asterisk: /etc/default/opendkim
     * lo pone en el chroot de Postfix, /var/spool/postfix/run/opendkim/; obelix: /run/opendkim/). Manda SOCKET de
     * /etc/default/opendkim; si no, la línea Socket de opendkim.conf. Solo sockets locales (local:/unix:). Pura.
     */
    public static function parseOpendkimSocket(string $defaultText, string $confText): ?string
    {
        $rundir = '';
        if (preg_match('/^\s*RUNDIR\s*=\s*"?([^"\s]+)"?/m', $defaultText, $m)) {
            $rundir = $m[1];
        }
        $val = null;
        if (preg_match('/^\s*SOCKET\s*=\s*"?([^"\n#]+?)"?\s*(?:#.*)?$/m', $defaultText, $m)) {
            $val = trim($m[1]);
        } elseif (preg_match('/^\s*Socket\s+(\S+)/mi', $confText, $m)) {
            $val = trim($m[1]);
        }
        if ($val === null || !preg_match('#^(?:local|unix):(.+)$#', $val, $m)) {
            return null;
        }
        $path = str_replace(['${RUNDIR}', '$RUNDIR'], $rundir !== '' ? $rundir : '/run/opendkim', $m[1]);
        return str_starts_with($path, '/') ? $path : null;
    }

    public static function opendkimSocketPath(): ?string
    {
        return self::parseOpendkimSocket(
            is_file('/etc/default/opendkim') ? (string)file_get_contents('/etc/default/opendkim') : '',
            is_file('/etc/opendkim.conf') ? (string)file_get_contents('/etc/opendkim.conf') : ''
        );
    }

    /** ¿Los bloques 587 necesitan su propio smtpd_milters? Solo si el de main.cf NO apunta al socket real. Pura. */
    public static function blocksNeedMilterOverride(string $mainSmtpdMilters, string $realSocket): bool
    {
        return !str_contains($mainSmtpdMilters, $realSocket);
    }

    /** Línea smtpd_milters para un bloque 587 NUEVO: solo si el socket real existe y main.cf no lo lleva ya. */
    private static function newBlockMilterLine(): string
    {
        $sock = self::opendkimSocketPath();
        if ($sock === null || !file_exists($sock)) {
            return '';
        }
        $main = trim((string)shell_exec('postconf -h smtpd_milters 2>/dev/null'));
        return self::blocksNeedMilterOverride($main, $sock) ? "  -o smtpd_milters=unix:{$sock}\n" : '';
    }

    /**
     * Añade `-o smtpd_milters=…` a los servicios de master.cf cuya dirección de escucha esté en $hosts con puerto 587
     * y no lo tengan. Pura (texto en, texto fuera). Devuelve [master nuevo, servicios cambiados].
     * Caso real: el bloque 127.0.0.1:587 se creaba sin milter y el correo de la app salía SIN firma DKIM (el milter
     * de main.cf apunta a un socket que no existe; con milter_default_action=accept el aviso pasaba inadvertido).
     */
    public static function withRelayMilter(string $master, array $hosts, string $milter): array
    {
        $lines = preg_split('/\R/', $master) ?: [];
        $out = [];
        $changed = [];
        $n = count($lines);
        for ($i = 0; $i < $n; $i++) {
            $line = $lines[$i];
            $block = [$line];
            $isSvc = false;
            foreach ($hosts as $h) {
                if ($h !== '' && preg_match('/^' . preg_quote($h, '/') . ':587\s+inet\s/', $line)) {
                    $isSvc = $h;
                    break;
                }
            }
            if ($isSvc === false) {
                $out[] = $line;
                continue;
            }
            // el bloque son las líneas siguientes que empiezan por espacio
            while ($i + 1 < $n && preg_match('/^[ \t]+\S/', $lines[$i + 1])) {
                $block[] = $lines[++$i];
            }
            $has = false;
            foreach ($block as $b) {
                if (preg_match('/-o\s+smtpd_milters\s*=/', $b)) {
                    $has = true;
                }
            }
            if (!$has) {
                $block[] = '  -o smtpd_milters=' . $milter;
                $changed[] = $isSvc . ':587';
            }
            foreach ($block as $b) {
                $out[] = $b;
            }
        }
        return [implode("\n", $out), $changed];
    }

    /**
     * Repara (idempotente) los bloques de envío 127.0.0.1:587 y <IP VPN>:587 de master.cf para que lleven el milter de
     * OpenDKIM. Solo si existe el socket de OpenDKIM en el chroot de Postfix. Copia de master.cf, `postfix check` antes
     * de recargar y marcha atrás si falla. Devuelve lo hecho ('' si nada).
     */
    public static function ensureRelayDkimMilter(string $wgIp = ''): string
    {
        $masterCf = '/etc/postfix/master.cf';
        $sock = self::opendkimSocketPath();
        if (!is_file($masterCf) || $sock === null || !file_exists($sock)) {
            return '';
        }
        // main.cf primero: si su milter ya apunta mal pero el socket real existe, se corrige (con copia y vuelta atrás)
        $fixedMain = self::ensureMainDkimMilter($sock);
        $mainMilters = trim((string)shell_exec('postconf -h smtpd_milters 2>/dev/null'));
        if (!self::blocksNeedMilterOverride($mainMilters, $sock)) {
            return $fixedMain;   // los bloques 587 heredan el de main.cf, que ya es el bueno (obelix)
        }
        $master = (string)file_get_contents($masterCf);
        [$new, $changed] = self::withRelayMilter($master, ['127.0.0.1', trim($wgIp)], 'unix:' . $sock);
        if (!$changed) {
            return $fixedMain;
        }
        $bak = $masterCf . '.bak-dkim-' . date('Ymd-His');
        @copy($masterCf, $bak);
        if (file_put_contents($masterCf, $new) === false) {
            return 'no se pudo escribir master.cf (milter DKIM)';
        }
        $chk = trim((string)shell_exec('postfix check 2>&1'));
        if ($chk !== '') {   // postfix check no dice nada si está bien
            @copy($bak, $masterCf);
            LogService::log('mail.relay', 'dkim-milter-failed', 'postfix check falló, master.cf restaurado: ' . mb_substr($chk, 0, 200));
            return 'milter DKIM NO añadido (postfix check falló; master.cf restaurado)';
        }
        if (trim((string)shell_exec('systemctl is-active postfix 2>/dev/null')) === 'active') {
            shell_exec('postfix reload 2>&1');
        }
        LogService::log('mail.relay', 'dkim-milter', 'Milter de OpenDKIM (' . $sock . ') añadido a: ' . implode(', ', $changed));
        return trim($fixedMain . ' milter DKIM añadido a ' . implode(', ', $changed));
    }

    /**
     * Si el smtpd_milters de main.cf apunta a un socket local que NO existe y el real de OpenDKIM sí, lo corrige (y
     * non_smtpd_milters si era el mismo). Con copia de main.cf, `postfix check` y marcha atrás. Devuelve lo hecho ('' si nada).
     */
    public static function ensureMainDkimMilter(string $realSocket): string
    {
        $cur = trim((string)shell_exec('postconf -h smtpd_milters 2>/dev/null'));
        if (!preg_match('#^unix:(/\S+)$#', $cur, $m) || $m[1] === $realSocket || file_exists($m[1])) {
            return '';   // vacío, ya bueno, o apunta a un socket que sí existe: no se toca
        }
        $old = $cur;
        $nonSmtp = trim((string)shell_exec('postconf -h non_smtpd_milters 2>/dev/null'));
        $bak = '/etc/postfix/main.cf.bak-dkim-' . date('Ymd-His');
        @copy('/etc/postfix/main.cf', $bak);
        shell_exec('postconf -e ' . escapeshellarg('smtpd_milters = unix:' . $realSocket) . ' 2>&1');
        if ($nonSmtp === $old) {
            shell_exec('postconf -e ' . escapeshellarg('non_smtpd_milters = unix:' . $realSocket) . ' 2>&1');
        }
        $chk = trim((string)shell_exec('postfix check 2>&1'));
        if ($chk !== '') {
            @copy($bak, '/etc/postfix/main.cf');
            LogService::log('mail.relay', 'dkim-main-failed', 'postfix check falló, main.cf restaurado: ' . mb_substr($chk, 0, 200));
            return 'milter DKIM de main.cf NO corregido (postfix check falló)';
        }
        if (trim((string)shell_exec('systemctl is-active postfix 2>/dev/null')) === 'active') {
            shell_exec('postfix reload 2>&1');
        }
        LogService::log('mail.relay', 'dkim-main', "smtpd_milters de main.cf: {$old} → unix:{$realSocket} (el anterior no existe)");
        return 'main.cf: smtpd_milters corregido al socket real de OpenDKIM';
    }

    /**
     * Relay privado: además de la IP de la VPN, envío autenticado (587, TLS obligatorio y
     * usuario SMTP) en 127.0.0.1. Así una aplicación que vive en el mismo servidor que el
     * relay envía a 127.0.0.1:587 y funciona igual en el nodo que manda y en su relevo, sin
     * depender de la IP flotante. Idempotente: solo añade el servicio a master.cf si falta
     * y recarga Postfix si está en marcha. Devuelve lo hecho ('' si nada).
     */
    public static function ensureRelayLocalSubmission(?string $wgIp = null): string
    {
        $wgIp = trim((string)($wgIp ?? Settings::get('mail_relay_wireguard_ip', '')));
        $masterCf = '/etc/postfix/master.cf';
        if ($wgIp === '' || !is_file($masterCf)) {
            return '';
        }
        // Los bloques de envío (127.0.0.1:587 y <IP VPN>:587) deben llevar el milter de OpenDKIM; se repara aunque ya existan.
        $dkim = self::ensureRelayDkimMilter($wgIp);
        $master = (string)file_get_contents($masterCf);
        $master = (string)file_get_contents($masterCf);   // (releído: la reparación del milter pudo cambiarlo)
        if (!str_contains($master, "{$wgIp}:587 inet") || preg_match('/^127\.0\.0\.1:587\s+inet/m', $master)) {
            return $dkim;
        }
        $block = "\n127.0.0.1:587 inet n - n - - smtpd\n" .
            "  -o syslog_name=postfix/submission-local\n" .
            "  -o smtpd_tls_security_level=encrypt\n" .
            "  -o smtpd_sasl_auth_enable=yes\n" .
            "  -o smtpd_recipient_restrictions=permit_sasl_authenticated,reject\n" .
            self::newBlockMilterLine();
        @copy($masterCf, $masterCf . '.bak-' . date('Ymd-His'));
        if (file_put_contents($masterCf, rtrim($master, "\n") . "\n" . $block) === false) {
            return 'no se pudo escribir master.cf';
        }
        if (trim((string)shell_exec('systemctl is-active postfix 2>/dev/null')) === 'active') {
            shell_exec('postfix reload 2>&1');
        }
        LogService::log('mail.relay', 'local-submission', 'Relay privado: envío autenticado también en 127.0.0.1:587');
        return trim('envío local en 127.0.0.1:587 añadido ' . $dkim);
    }

    /** Puerto de entrada SMTP para un proxy con PROXY protocol (entrada alternativa). */
    public const PROXIED_SMTP_PORT = 2525;

    /**
     * Entrada de correo por una línea alternativa (p. ej. un proxy TCP en la oficina que
     * reenvía el puerto 25 de otra IP pública, como hace con 80/443): Postfix escucha
     * además en <IP de la VPN de este nodo>:2525 con PROXY protocol, para conocer la IP
     * real del remitente (antispam, SPF) y que las respuestas vuelvan por el proxy.
     * Solo en la IP de la VPN (nunca en la pública) y solo en nodos que reciben correo
     * (escuchan en el 25). Es la misma recepción que el 25: mismas reglas y filtros.
     * Copia previa de master.cf, `postfix check` antes de recargar y marcha atrás si
     * falla. Idempotente. Devuelve lo hecho ('' si nada).
     */
    public static function ensureProxiedSmtpListener(): string
    {
        $masterCf = '/etc/postfix/master.cf';
        $vpnIp = WireGuardService::vpnIp();
        if ($vpnIp === '' || !is_file($masterCf)) {
            return '';
        }
        $master = (string)file_get_contents($masterCf);
        $port = self::PROXIED_SMTP_PORT;
        if (!preg_match('/^smtp\s+inet\s+\S+\s+\S+\s+\S+\s+\S+\s+\S+\s+smtpd\b/m', $master)) {
            return '';
        }
        if (preg_match('/^' . preg_quote("{$vpnIp}:{$port}", '/') . '\s+inet/m', $master)) {
            return '';
        }
        // Si cambió la IP de la VPN, quitar el bloque viejo (solo el nuestro, marcado).
        $master = (string)preg_replace('/\n# musedock: entrada SMTP por proxy[^\n]*\n[^\n]+\n?(?:[ \t]+[^\n]*\n?)*/', "\n", $master);
        $block = "\n# musedock: entrada SMTP por proxy (PROXY protocol), solo VPN\n" .
            "{$vpnIp}:{$port} inet n - y - - smtpd\n" .
            "  -o syslog_name=postfix/smtp-proxied\n" .
            "  -o smtpd_upstream_proxy_protocol=haproxy\n" .
            "  -o smtpd_sasl_auth_enable=no\n"; // entrada de correo: para enviar están 587/465
        $backup = $masterCf . '.bak-' . date('Ymd-His');
        if (!@copy($masterCf, $backup)) {
            return 'no se pudo copiar master.cf: no se toca';
        }
        if (file_put_contents($masterCf, rtrim($master, "\n") . "\n" . $block) === false) {
            return 'no se pudo escribir master.cf';
        }
        exec('postfix check 2>&1', $out, $rc);
        if ($rc !== 0) {
            @copy($backup, $masterCf);
            LogService::log('mail.proxied-smtp', 'rollback', 'postfix check falló, master.cf restaurado: ' . implode(' ', $out));
            return 'postfix check falló: master.cf restaurado';
        }
        if (trim((string)shell_exec('systemctl is-active postfix 2>/dev/null')) === 'active') {
            shell_exec('postfix reload 2>&1');
        }
        LogService::log('mail.proxied-smtp', 'added', "Entrada SMTP por proxy en {$vpnIp}:{$port}");
        return "entrada SMTP por proxy en {$vpnIp}:{$port} añadida";
    }

    /**
     * Consulta de alias de Postfix. El recoge-todo (@dominio) solo vale para direcciones
     * que no son un buzón: antes se quedaba también el correo de los buzones reales
     * (hello@, support@, notify@… acababan en el destino del recoge-todo). Postfix, si una
     * dirección no da resultado, pregunta después por «@dominio», así que cada buzón se
     * devuelve a sí mismo (así se para ahí). Orden: alias concreto, buzón, recoge-todo.
     */
    public const POSTFIX_ALIAS_QUERY = "SELECT destination FROM ("
        . "SELECT destination, 0 AS o FROM mail_aliases WHERE source = '%s' AND is_active = true AND is_catchall = false"
        . " UNION ALL SELECT email, 1 FROM mail_accounts WHERE email = '%s' AND status = 'active'"
        . " UNION ALL SELECT destination, 2 FROM mail_aliases WHERE source = '%s' AND is_active = true AND is_catchall = true"
        . ") t ORDER BY o LIMIT 1";

    /**
     * Pone POSTFIX_ALIAS_QUERY en el pgsql-virtual-aliases.cf de este servidor si tiene
     * otra (instalaciones anteriores). Copia de seguridad, `postfix check` y vuelta atrás
     * si falla. Devuelve '' si no hay nada que hacer.
     */
    public static function ensureAliasQuery(): string
    {
        $cf = '/etc/postfix/pgsql-virtual-aliases.cf';
        if (!is_file($cf)) {
            return '';
        }
        $txt = (string)file_get_contents($cf);
        $want = 'query = ' . self::POSTFIX_ALIAS_QUERY;
        if (!preg_match('/^query\s*=.*$/m', $txt, $m) || trim($m[0]) === $want
            || !str_contains($m[0], 'FROM mail_aliases')) {
            return '';
        }
        $backup = $cf . '.bak-' . date('Ymd-His');
        if (!@copy($cf, $backup)) {
            return 'no se pudo copiar pgsql-virtual-aliases.cf: no se toca';
        }
        @chmod($backup, 0600);
        $new = preg_replace('/^query\s*=.*$/m', str_replace(['\\', '$'], ['\\\\', '\\$'], $want), $txt, 1);
        if (file_put_contents($cf, $new) === false) {
            return 'no se pudo escribir pgsql-virtual-aliases.cf';
        }
        exec('postfix check 2>&1', $out, $rc);
        if ($rc !== 0) {
            @copy($backup, $cf);
            LogService::log('mail.alias-query', 'rollback', 'postfix check falló, consulta restaurada: ' . implode(' ', $out));
            return 'postfix check falló: consulta de alias restaurada';
        }
        if (trim((string)shell_exec('systemctl is-active postfix 2>/dev/null')) === 'active') {
            shell_exec('postfix reload 2>&1');
        }
        LogService::log('mail.alias-query', 'fixed', 'Recoge-todo ya no se queda el correo de los buzones reales');
        return 'consulta de alias corregida (el recoge-todo ya no se queda el correo de los buzones)';
    }

    /**
     * Sieve de Dovecot en servidores ya instalados:
     *  - `sieve_global_extensions = +vacation…` dejaba vacation SOLO para scripts globales,
     *    así que el contestador de cada buzón no compilaba y nunca contestaba → pasa a
     *    `sieve_extensions` (con copia, `doveconf` de prueba y vuelta atrás si falla);
     *  - el script por defecto se compila como root si su .svbin está atrasado (Dovecot no
     *    puede guardarlo en /etc y lo recompilaba en cada correo, con un error en el log).
     */
    public static function ensureSieveConfig(): string
    {
        $done = [];
        $changed = [];
        foreach (glob('/etc/dovecot/conf.d/*.conf') ?: [] as $f) {
            $txt = (string)@file_get_contents($f);
            if (!preg_match('/^\s*sieve_global_extensions\s*=\s*\+vacation\b[^\n]*$/m', $txt)) {
                continue;
            }
            $backup = $f . '.bak-' . date('Ymd-His');
            if (!@copy($f, $backup)) {
                return 'no se pudo copiar ' . basename($f) . ': no se toca';
            }
            $new = preg_replace('/^(\s*)sieve_global_extensions(\s*=\s*\+vacation\b)/m', '$1sieve_extensions$2', $txt);
            file_put_contents($f, $new);
            $changed[$f] = $backup;
        }
        if ($changed) {
            exec('doveconf -n >/dev/null 2>&1', $o, $rc);
            if ($rc !== 0) {
                foreach ($changed as $f => $backup) {
                    @copy($backup, $f);
                }
                LogService::log('mail.sieve', 'rollback', 'doveconf falló, configuración de Sieve restaurada');
                return 'doveconf falló: configuración de Sieve restaurada';
            }
            foreach ($changed as $backup) {
                @unlink($backup); // dovecot no lee *.bak-*, pero no dejar copias con la misma config
            }
            shell_exec('systemctl reload dovecot 2>&1');
            LogService::log('mail.sieve', 'fixed', 'vacation disponible para los scripts de los buzones (contestador)');
            $done[] = 'contestador automático habilitado en Sieve';
        }
        $def = '/etc/dovecot/sieve/default.sieve';
        $bin = '/etc/dovecot/sieve/default.svbin';
        if (is_file($def) && (!is_file($bin) || filemtime($bin) < filemtime($def))) {
            shell_exec('sievec ' . escapeshellarg($def) . ' 2>&1');
            clearstatcache();
            if (is_file($bin) && filemtime($bin) >= filemtime($def)) {
                $done[] = 'script Sieve por defecto compilado';
            }
        }
        return implode('; ', $done);
    }

    /** Puertos (solo VPN, con PROXY protocol) de los programas de correo detrás de un proxy. */
    public const PROXIED_CLIENT_PORTS = ['submission' => 10587, 'smtps' => 10465, 'imaps' => 10993];

    /**
     * Cortafuegos de las entradas por proxy: abiertas solo para la red de la VPN (el proxy
     * está en ella; desde fuera ni se ven, escuchan en la IP de la VPN). Se comprueba una
     * vez por red y puertos y se apunta, para no consultar el cortafuegos cada minuto.
     */
    private static function ensureProxiedFirewall(array $ports): string
    {
        $cidr = WireGuardService::vpnCidr();
        $ports = array_values(array_unique(array_map('intval', $ports)));
        sort($ports);
        $key = $cidr . '|' . implode(',', $ports);
        if ($cidr === '' || !$ports || Settings::get('mail_proxied_fw', '') === $key) {
            return '';
        }
        $type = FirewallService::getType();
        $rules = $type === 'ufw' ? FirewallService::ufwGetRules() : [];
        $failed = [];
        foreach ($ports as $port) {
            $done = false;
            if ($type === 'ufw') {
                foreach ($rules as $r) {
                    if (preg_match('#^' . $port . '(/tcp)?$#', trim((string)($r['to'] ?? ''))) && str_contains((string)($r['from'] ?? ''), $cidr)) {
                        $done = true;
                        break;
                    }
                }
                if (!$done) {
                    $add = FirewallService::ufwAddRule('allow', $cidr, (string)$port, 'tcp', 'musedock: correo por proxy (VPN)');
                    $done = !empty($add['ok']) || stripos((string)($add['output'] ?? ''), 'existing rule') !== false;
                }
            } elseif ($type === 'iptables') {
                $rule = '-s ' . escapeshellarg($cidr) . ' -p tcp --dport ' . $port . ' -j ACCEPT';
                exec("iptables -C INPUT {$rule} 2>/dev/null", $o, $rc);
                if ($rc !== 0) {
                    exec("iptables -I INPUT 1 {$rule} 2>&1", $o, $rc);
                    if ($rc === 0) {
                        FirewallService::iptablesSave();
                    }
                }
                $done = $rc === 0;
            } else {
                $done = true;   // sin cortafuegos gestionado: nada que abrir
            }
            if (!$done) {
                $failed[] = $port;
            }
        }
        if ($failed) {
            return 'no se pudo abrir en el cortafuegos: ' . implode(', ', $failed) . " a {$cidr}";
        }
        Settings::set('mail_proxied_fw', $key);
        LogService::log('mail.proxied', 'firewall', 'Puertos ' . implode(', ', $ports) . " abiertos a {$cidr}");
        return 'puertos ' . implode(', ', $ports) . " abiertos a la VPN ({$cidr})";
    }

    /**
     * Programas de correo (IMAP, envío) por una línea alternativa detrás de un proxy TCP con
     * PROXY protocol, como el 2525 para el correo entrante: Postfix escucha en
     * <IP VPN>:10587 y :10465 con las MISMAS opciones que su submission y smtps (usuario y
     * contraseña obligatorios, TLS…) y Dovecot en <IP VPN>:10993 (IMAP con TLS). Así ven
     * la IP real del programa: la protección contra contraseñas erróneas bloquea a quien
     * toca y no al proxy, y nadie envía sin contraseña por venir de la VPN.
     * Solo en la IP de la VPN; postfix check / doveconf antes de recargar, y marcha atrás
     * si falla. Idempotente. Devuelve lo hecho ('' si nada).
     */
    public static function ensureProxiedClientListeners(): string
    {
        $vpnIp = WireGuardService::vpnIp();
        $cidr = WireGuardService::vpnCidr();
        if ($vpnIp === '' || $cidr === '') {
            return '';
        }
        $done = [];
        $ports = [];

        // ── Postfix: copia de submission/smtps con la cabecera del proxy ──
        $masterCf = '/etc/postfix/master.cf';
        if (is_file($masterCf)) {
            $orig = (string)file_get_contents($masterCf);
            $master = $orig;
            foreach (['submission', 'smtps'] as $svc) {
                $port = self::PROXIED_CLIENT_PORTS[$svc];
                if (!preg_match('/^' . $svc . '\s+inet\s[^\n]*\n(?:[ \t]+[^\n]*\n?)*/m', $master, $m)) {
                    continue;   // este nodo no tiene ese servicio (p. ej. un relay)
                }
                $ports[] = $port;
                if (preg_match('/^' . preg_quote("{$vpnIp}:{$port}", '/') . '\s+inet/m', $master)) {
                    continue;
                }
                // IP de la VPN cambiada: quitar el bloque viejo (solo el nuestro, marcado).
                $master = (string)preg_replace('/\n# musedock: ' . $svc . ' por proxy[^\n]*\n[^\n]+\n?(?:[ \t]+[^\n]*\n?)*/', "\n", $master);
                $block = preg_replace('/^' . $svc . '(\s+inet)/', "{$vpnIp}:{$port}\$1", rtrim($m[0], "\n"));
                $block = preg_replace('/syslog_name=(\S+)/', 'syslog_name=$1-proxied', $block, 1, $hasName);
                if (!$hasName) {
                    $block .= "\n  -o syslog_name=postfix/{$svc}-proxied";
                }
                $block .= "\n  -o smtpd_upstream_proxy_protocol=haproxy";
                $master = rtrim($master, "\n") . "\n\n# musedock: {$svc} por proxy (PROXY protocol), solo VPN\n{$block}\n";
                $done[] = "{$svc} en {$vpnIp}:{$port}";
            }
            if ($master !== $orig) {
                $backup = $masterCf . '.bak-' . date('Ymd-His');
                if (!@copy($masterCf, $backup) || file_put_contents($masterCf, $master) === false) {
                    return 'no se pudo escribir master.cf: no se toca';
                }
                exec('postfix check 2>&1', $out, $rc);
                if ($rc !== 0) {
                    @copy($backup, $masterCf);
                    LogService::log('mail.proxied', 'rollback', 'postfix check falló, master.cf restaurado: ' . implode(' ', $out));
                    return 'postfix check falló: master.cf restaurado';
                }
                if (trim((string)shell_exec('systemctl is-active postfix 2>/dev/null')) === 'active') {
                    shell_exec('postfix reload 2>&1');
                }
            }
        }

        // ── Dovecot: IMAP con TLS y la cabecera del proxy ──
        $dovecotConf = '/etc/dovecot/conf.d/11-musedock-proxied.conf';
        if (is_dir('/etc/dovecot/conf.d') && str_contains((string)shell_exec('doveconf -h protocols 2>/dev/null'), 'imap')) {
            $port = self::PROXIED_CLIENT_PORTS['imaps'];
            $ports[] = $port;
            $want = "# musedock: IMAP por proxy (PROXY protocol), solo VPN. Lo gestiona el panel.\n"
                . "haproxy_trusted_networks = {$cidr}\n"
                . "service imap-login {\n  inet_listener imaps_proxied {\n    address = {$vpnIp}\n    port = {$port}\n    ssl = yes\n    haproxy = yes\n  }\n}\n";
            if ((string)@file_get_contents($dovecotConf) !== $want) {
                $prev = is_file($dovecotConf) ? (string)file_get_contents($dovecotConf) : null;
                if (file_put_contents($dovecotConf, $want) === false) {
                    return trim(implode('; ', $done) . '; no se pudo escribir la configuración de Dovecot', '; ');
                }
                exec('doveconf -n >/dev/null 2>&1', $o, $rc);
                if ($rc !== 0) {
                    $prev === null ? @unlink($dovecotConf) : file_put_contents($dovecotConf, $prev);
                    LogService::log('mail.proxied', 'rollback', 'doveconf falló con la escucha IMAP por proxy: deshecho');
                    return trim(implode('; ', $done) . '; Dovecot no aceptó la escucha IMAP por proxy: deshecho', '; ');
                }
                if (trim((string)shell_exec('systemctl is-active dovecot 2>/dev/null')) === 'active') {
                    shell_exec('doveadm reload 2>&1');
                }
                $done[] = "IMAP en {$vpnIp}:{$port}";
            }
        }

        if (self::isProxiedSmtpWanted()) {
            $ports[] = self::PROXIED_SMTP_PORT;
        }
        $fw = self::ensureProxiedFirewall($ports);
        if ($done) {
            LogService::log('mail.proxied', 'added', 'Programas de correo por proxy: ' . implode(', ', $done));
        }
        return trim(($done ? 'programas de correo por proxy: ' . implode(', ', $done) . '. ' : '') . $fw);
    }

    /** ¿Este nodo recibe correo (escucha en el 25)? Entonces lleva la entrada por proxy 2525. */
    private static function isProxiedSmtpWanted(): bool
    {
        $master = (string)@file_get_contents('/etc/postfix/master.cf');
        return (bool)preg_match('/^smtp\s+inet\s+\S+\s+\S+\s+\S+\s+\S+\s+\S+\s+smtpd\b/m', $master);
    }

    /**
     * En el nodo de relevo (acción del cluster mail_relay_standby_setup): instala el relay
     * con la configuración del que manda (nombre, IP flotante, red, dominio), parado.
     */
    public static function nodeRelayStandbySetup(array $payload): array
    {
        if (Settings::get('cluster_role', 'standalone') !== 'slave') {
            return ['ok' => false, 'error' => 'el relay de reserva se instala en un nodo de relevo (slave)'];
        }
        if (!in_array(Settings::get('mail_mode', ''), ['', 'relay'], true) && Settings::get('mail_node_configured', '0') === '1') {
            return ['ok' => false, 'error' => 'este nodo ya tiene correo en modo ' . Settings::get('mail_mode') . ': no se toca'];
        }
        $token = self::nodeGenerateSetupToken([])['setup_token'] ?? '';
        return self::nodeSetupMail([
            'mail_mode' => 'relay',
            'standby' => true,
            'mail_hostname' => (string)($payload['mail_hostname'] ?? ''),
            'wireguard_ip' => (string)($payload['wireguard_ip'] ?? ''),
            'wireguard_cidr' => (string)($payload['wireguard_cidr'] ?? '10.10.70.0/24'),
            'outbound_domain' => (string)($payload['outbound_domain'] ?? ''),
            'relay_public_ip' => '',
            'setup_token' => $token,
        ]);
    }

    /**
     * En el nodo de relevo (acción mail_relay_standby_import): aplica dominios y usuarios
     * que manda el que manda. Los usuarios que el sync puso antes y ya no vienen, se quitan.
     */
    public static function nodeRelayStandbyImport(array $payload): array
    {
        if (!self::isRelayStandby()) {
            return ['ok' => false, 'error' => 'este nodo no tiene relay de reserva'];
        }
        if (!is_file('/etc/postfix/main.cf') || !is_dir('/etc/opendkim')) {
            return ['ok' => false, 'error' => 'relay de reserva aún instalándose'];
        }
        $out = ['ok' => true, 'domains' => 0, 'users' => 0, 'removed' => 0, 'errors' => []];
        foreach ((array)($payload['domains'] ?? []) as $d) {
            $r = self::nodeRelayImportDomain($d);
            empty($r['ok']) ? $out['errors'][] = ($d['domain'] ?? '?') . ': ' . ($r['error'] ?? '?') : $out['domains']++;
        }
        $names = [];
        foreach ((array)($payload['users'] ?? []) as $u) {
            $r = self::nodeRelayCreateUser($u);
            $names[] = strtolower((string)($u['username'] ?? ''));
            empty($r['ok']) ? $out['errors'][] = ($u['username'] ?? '?') . ': ' . ($r['error'] ?? '?') : $out['users']++;
        }
        $prev = json_decode(Settings::get('mail_relay_standby_users', '[]'), true) ?: [];
        foreach (array_diff($prev, $names) as $gone) {
            if (!empty(self::nodeRelayDeleteUser(['username' => $gone])['ok'])) {
                $out['removed']++;
            }
        }
        Settings::set('mail_relay_standby_users', json_encode(array_values($names)));
        if (self::relayServicesShouldRun()) {
            shell_exec('systemctl reload opendkim 2>&1; systemctl reload postfix 2>&1');
        }
        $out['ok'] = !$out['errors'];
        return $out;
    }

    /**
     * En el que manda con relay (cada 5 min, cluster-worker): envía dominios y usuarios a los
     * nodos con relay de reserva, solo cuando cambian. Los usuarios sin contraseña
     * recuperable no se pueden enviar y se avisa.
     */
    public static function syncRelayStandbyNodes(bool $force = false): array
    {
        if (Settings::get('mail_mode', '') !== 'relay' || Settings::get('cluster_role', 'standalone') === 'slave' || !self::relayServicesShouldRun()) {
            return [];
        }
        $domains = [];
        foreach (self::getRelayDomains() as $d) {
            $priv = ReplicationService::decryptPassword((string)($d['dkim_private_key'] ?? ''));
            if ($priv !== '') {
                $domains[] = ['domain' => $d['domain'], 'selector' => $d['dkim_selector'] ?: 'default', 'dkim_private_key' => $priv, 'dkim_public_key' => (string)($d['dkim_public_key'] ?? '')];
            }
        }
        $users = [];
        $skipped = [];
        foreach (Database::fetchAll("SELECT username, password_encrypted FROM mail_relay_users WHERE enabled = true ORDER BY username") as $u) {
            $pw = ReplicationService::decryptPassword((string)($u['password_encrypted'] ?? ''));
            if ($pw === '') {
                $skipped[] = $u['username'];
                continue;
            }
            $users[] = ['username' => $u['username'], 'password' => $pw];
        }
        $hash = hash('sha256', json_encode([$domains, $users]));
        $sent = json_decode(Settings::get('mail_relay_standby_sent', '{}'), true) ?: [];
        $result = [];
        foreach (ClusterService::getNodes() as $n) {
            $nid = (string)$n['id'];
            if (!$force && ($sent[$nid] ?? '') === $hash) {
                continue;
            }
            $r = ClusterService::callNode((int)$n['id'], 'POST', 'api/cluster/action', ['action' => 'mail_relay_standby_import', 'payload' => ['domains' => $domains, 'users' => $users]]);
            $d = $r['data'] ?? [];
            if (!empty($r['ok']) && !empty($d['ok'])) {
                $sent[$nid] = $hash;
                $result[(string)$n['name']] = "dominios {$d['domains']}, usuarios {$d['users']}" . (!empty($d['removed']) ? ", quitados {$d['removed']}" : '');
            } elseif (($d['error'] ?? '') !== 'este nodo no tiene relay de reserva') {
                $result[(string)$n['name']] = 'ERROR ' . ($d['error'] ?? $r['error'] ?? implode('; ', (array)($d['errors'] ?? [])));
            }
        }
        Settings::set('mail_relay_standby_sent', json_encode($sent));
        if ($skipped) {
            $result['_sin_contraseña'] = 'usuarios sin contraseña recuperable (no se pueden copiar; regenérala en Correo → Relay): ' . implode(', ', $skipped);
        }
        return $result;
    }

    public static function nodeRelayCreateDomain(array $payload): array
    {
        $domain = self::normalizeDomain((string)($payload['domain'] ?? ''));
        if ($domain === '') return ['ok' => false, 'error' => 'Dominio no valido'];

        $selector = 'default';
        $dkimDir = "/etc/opendkim/keys/{$domain}";
        @mkdir($dkimDir, 0700, true);
        if (!is_file("{$dkimDir}/{$selector}.private")) {
            exec('opendkim-genkey -b 2048 -D ' . escapeshellarg($dkimDir) . ' -d ' . escapeshellarg($domain) . ' -s ' . escapeshellarg($selector) . ' 2>&1', $out, $code);
            if ($code !== 0) return ['ok' => false, 'error' => implode("\n", $out)];
        }
        shell_exec('chown -R opendkim:opendkim ' . escapeshellarg($dkimDir) . ' 2>&1');

        self::ensureRelayOpenDkimFiles(Settings::get('mail_relay_wireguard_cidr', WireGuardService::vpnCidr('10.10.70.0/24')));
        self::upsertLine('/etc/opendkim/signing.table', "*@{$domain} {$selector}._domainkey.{$domain}", "*@{$domain}");
        self::upsertLine('/etc/opendkim/key.table', "{$selector}._domainkey.{$domain} {$domain}:{$selector}:{$dkimDir}/{$selector}.private", "{$selector}._domainkey.{$domain}");
        shell_exec('systemctl reload opendkim 2>&1 || systemctl restart opendkim 2>&1');

        $private = is_file("{$dkimDir}/{$selector}.private") ? (string)file_get_contents("{$dkimDir}/{$selector}.private") : '';
        $public = self::parseDkimPublicKey(is_file("{$dkimDir}/{$selector}.txt") ? (string)file_get_contents("{$dkimDir}/{$selector}.txt") : '');
        return ['ok' => true, 'domain' => $domain, 'dkim_selector' => $selector, 'dkim_private_key' => $private, 'dkim_public_key' => $public];
    }

    public static function nodeRelayDeleteDomain(array $payload): array
    {
        $domain = self::normalizeDomain((string)($payload['domain'] ?? ''));
        if ($domain === '') return ['ok' => false, 'error' => 'Dominio no valido'];
        self::removeMatchingLines('/etc/opendkim/signing.table', $domain);
        self::removeMatchingLines('/etc/opendkim/key.table', $domain);
        shell_exec('systemctl reload opendkim 2>&1 || true');
        return ['ok' => true];
    }

    public static function nodeMailMigrationPreflight(array $payload): array
    {
        $mode = self::normalizeMailMigrationMode((string)($payload['mode'] ?? ''));
        if ($mode === '') return ['ok' => false, 'error' => 'Modo de migracion no valido'];

        $blocking = [];
        $warnings = [];
        $cmdOk = static fn(string $cmd): bool => trim((string)shell_exec('command -v ' . escapeshellarg($cmd) . ' 2>/dev/null')) !== '';
        $checks = [
            'postfix' => $cmdOk('postfix') || is_file('/usr/sbin/postfix'),
            'opendkim' => $cmdOk('opendkim') || is_file('/usr/sbin/opendkim'),
            'saslpasswd2' => $cmdOk('saslpasswd2'),
            'rsync' => $cmdOk('rsync'),
            'maildirs' => is_dir('/var/mail/vhosts'),
            'sasldb2' => is_file('/etc/sasldb2'),
        ];

        if (in_array($mode, ['relay', 'satellite', 'full'], true)) {
            if (!$checks['postfix']) $blocking[] = 'Postfix no esta instalado en el nodo destino.';
            if (!$checks['opendkim']) $blocking[] = 'OpenDKIM no esta instalado en el nodo destino.';
        }
        if ($mode === 'relay' && !$checks['saslpasswd2']) {
            $blocking[] = 'saslpasswd2 no esta disponible; no se pueden importar usuarios SMTP.';
        }
        if ($mode === 'full') {
            if (!$checks['rsync']) $blocking[] = 'rsync no esta instalado; no se pueden copiar Maildirs.';
            if (!$checks['maildirs']) $warnings[] = '/var/mail/vhosts no existe todavia; se creara al preparar el nodo.';
        }

        $df = trim((string)shell_exec("df -Pm /var/mail 2>/dev/null | awk 'NR==2{print $4}'"));
        $freeMb = is_numeric($df) ? (int)$df : null;

        return [
            'ok' => empty($blocking),
            'mode' => $mode,
            'hostname' => gethostname() ?: php_uname('n'),
            'mail_mode_setting' => Settings::get('mail_mode', ''),
            'mail_setup_node_id' => Settings::get('mail_setup_node_id', 'local'),
            'checks' => $checks,
            'free_mb' => $freeMb,
            'blocking' => $blocking,
            'warnings' => $warnings,
        ];
    }

    public static function nodeRelayImportDomain(array $payload): array
    {
        $domain = self::normalizeDomain((string)($payload['domain'] ?? ''));
        $selector = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($payload['selector'] ?? 'default')) ?: 'default';
        $private = (string)($payload['dkim_private_key'] ?? '');
        $public = preg_replace('/\s+/', '', (string)($payload['dkim_public_key'] ?? ''));
        if ($domain === '' || $private === '') {
            return ['ok' => false, 'error' => 'Dominio o clave DKIM no validos'];
        }

        $dkimDir = "/etc/opendkim/keys/{$domain}";
        @mkdir($dkimDir, 0700, true);
        file_put_contents("{$dkimDir}/{$selector}.private", $private);
        chmod("{$dkimDir}/{$selector}.private", 0600);
        if ($public !== '') {
            file_put_contents("{$dkimDir}/{$selector}.txt", "{$selector}._domainkey IN TXT \"v=DKIM1; k=rsa; p={$public}\"\n");
        }
        shell_exec('chown -R opendkim:opendkim ' . escapeshellarg($dkimDir) . ' 2>&1');

        self::ensureRelayOpenDkimFiles(Settings::get('mail_relay_wireguard_cidr', WireGuardService::vpnCidr('10.10.70.0/24')));
        // Respeta un selector distinto que ya firma este dominio en este nodo (arreglo manual): no se reescriben las tablas
        $existingSel = self::existingSigningSelector(is_file('/etc/opendkim/signing.table') ? (string)file_get_contents('/etc/opendkim/signing.table') : '', $domain);
        if (self::keepManualDkimSelector($existingSel, $selector, $existingSel !== null && is_file("{$dkimDir}/{$existingSel}.private"))) {
            LogService::log('mail.relay', 'dkim-selector-kept', "{$domain}: se conserva el selector «{$existingSel}» de este nodo (llegaba «{$selector}»); signing.table/key.table no se tocan");
            return ['ok' => true, 'domain' => $domain, 'selector' => $existingSel, 'kept_manual_selector' => true];
        }
        self::upsertLine('/etc/opendkim/signing.table', "*@{$domain} {$selector}._domainkey.{$domain}", "*@{$domain}");
        self::upsertLine('/etc/opendkim/key.table', "{$selector}._domainkey.{$domain} {$domain}:{$selector}:{$dkimDir}/{$selector}.private", "{$selector}._domainkey.{$domain}");
        if (self::relayServicesShouldRun()) {
            shell_exec('systemctl reload opendkim 2>&1 || systemctl restart opendkim 2>&1 || true');
        }

        return ['ok' => true, 'domain' => $domain, 'selector' => $selector];
    }

    public static function nodeRelayCreateUser(array $payload): array
    {
        $username = strtolower(trim((string)($payload['username'] ?? '')));
        $password = (string)($payload['password'] ?? '');
        if (!preg_match('/^[a-z0-9][a-z0-9_.-]{2,120}$/', $username) || $password === '') {
            return ['ok' => false, 'error' => 'Usuario/password no validos'];
        }
        $realm = self::relaySaslRealm();
        @mkdir('/etc/postfix/sasl', 0755, true);
        file_put_contents('/etc/postfix/sasl/smtpd.conf', "pwcheck_method: auxprop\nauxprop_plugin: sasldb\nmech_list: PLAIN LOGIN\n");
        $cmd = 'printf %s\\\\n ' . escapeshellarg($password) . ' | saslpasswd2 -p -c -u ' . escapeshellarg($realm) . ' ' . escapeshellarg($username) . ' 2>&1';
        exec($cmd, $out, $code);
        if ($code !== 0) return ['ok' => false, 'error' => implode("\n", $out)];
        shell_exec('usermod -aG sasl postfix 2>/dev/null || true');
        shell_exec('chown root:postfix /etc/sasldb2 2>/dev/null || chgrp postfix /etc/sasldb2 2>/dev/null || true; chmod 0640 /etc/sasldb2 2>/dev/null || true');
        if (self::relayServicesShouldRun()) {
            shell_exec('systemctl restart postfix 2>&1 || true');
        }
        return ['ok' => true, 'username' => $username, 'realm' => $realm];
    }

    public static function nodeRelayImportUser(array $payload): array
    {
        return self::nodeRelayCreateUser($payload);
    }

    public static function nodeRelayUpdateUser(array $payload): array
    {
        return self::nodeRelayCreateUser($payload);
    }

    public static function nodeRelayDeleteUser(array $payload): array
    {
        $username = strtolower(trim((string)($payload['username'] ?? '')));
        if ($username === '') return ['ok' => false, 'error' => 'Usuario no valido'];
        $realm = self::relaySaslRealm();
        exec('saslpasswd2 -d -u ' . escapeshellarg($realm) . ' ' . escapeshellarg($username) . ' 2>&1', $out, $code);
        return ['ok' => $code === 0, 'error' => $code === 0 ? '' : implode("\n", $out)];
    }

    private static function relaySaslRealm(): string
    {
        $realm = Settings::get('mail_outbound_domain', '') ?: Settings::get('mail_relay_domain', '');
        if ($realm === '') {
            $realm = trim((string)shell_exec('postconf -h mydomain 2>/dev/null'));
        }
        if ($realm === '') {
            $host = Settings::get('mail_outbound_hostname', '') ?: Settings::get('mail_relay_host', '') ?: (gethostname() ?: 'relay');
            $parts = explode('.', $host);
            $realm = count($parts) >= 2 ? implode('.', array_slice($parts, -2)) : $host;
        }
        return strtolower($realm);
    }

    private static function checkRelayDomainDns(string $domain, string $publicKey = '', string $dkimSelector = 'default'): array
    {
        $ip = Settings::get('mail_relay_public_ip', '') ?: self::detectPublicIp();
        $host = Settings::get('mail_outbound_hostname', '') ?: Settings::get('mail_relay_host', '');
        $selector = trim($dkimSelector) !== '' ? trim($dkimSelector) : 'default';
        $checks = self::runDeliverabilityChecks($domain, $host, $ip, [], $selector);
        if ($publicKey !== '') {
            $dkimTxt = strtolower(preg_replace('/\s+/', '', (string)($checks['dkim']['value'] ?? '')));
            $expected = strtolower(substr(preg_replace('/\s+/', '', $publicKey), 0, 32));
            $hasDkimVersion = str_contains($dkimTxt, 'v=dkim1');
            $matchesKey = $expected !== '' && str_contains($dkimTxt, $expected);
            $checks['dkim']['ok'] = $hasDkimVersion && $matchesKey;
            if ($checks['dkim']['ok']) {
                $checks['dkim']['message'] = 'DKIM ' . $selector . ' validado';
            } elseif ($hasDkimVersion) {
                $checks['dkim']['message'] = 'DKIM ' . $selector . ' encontrado pero no coincide con la clave esperada';
            } else {
                $checks['dkim']['message'] = 'Falta DKIM ' . $selector;
            }
        }
        return $checks;
    }

    private static function normalizeDomain(string $domain): string
    {
        $domain = strtolower(trim($domain));
        return preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $domain) ? $domain : '';
    }

    private static function parseDkimPublicKey(string $txt): string
    {
        $txt = trim($txt);
        if (preg_match('/\\((.*)\\)/s', $txt, $m)) $txt = $m[1];
        $txt = str_replace(['"', "\n", "\r", "\t", ' '], '', $txt);
        return preg_match('/p=([^;]+)/', $txt, $m) ? $m[1] : '';
    }

    private static function dkimTxtValue(string $publicKey): string
    {
        return $publicKey !== '' ? "v=DKIM1; k=rsa; p={$publicKey}" : '';
    }

    private static function ensureRelayOpenDkimFiles(string $wgCidr): void
    {
        @mkdir('/etc/opendkim/keys', 0700, true);
        foreach (['/etc/opendkim/key.table', '/etc/opendkim/signing.table'] as $file) {
            if (!is_file($file)) @touch($file);
        }
        file_put_contents('/etc/opendkim/trusted.hosts', "127.0.0.1\n::1\nlocalhost\n{$wgCidr}\n");
    }

    /** Selector con el que signing.table firma hoy un dominio (línea «*@dominio selector._domainkey.dominio»), o null. Pura. */
    public static function existingSigningSelector(string $signingTable, string $domain): ?string
    {
        foreach (preg_split('/\R/', $signingTable) ?: [] as $l) {
            if (preg_match('/^\s*\*@' . preg_quote($domain, '/') . '\s+([A-Za-z0-9_-]+)\._domainkey\.' . preg_quote($domain, '/') . '\s*$/', $l, $m)) {
                return $m[1];
            }
        }
        return null;
    }

    /**
     * ¿Hay que respetar el selector que ya firma este dominio en el nodo? Sí cuando es DISTINTO del que llega y su
     * clave existe: es un arreglo manual (obelix firmando con la clave «satelite» que sí está en el DNS) y la copia
     * del relay de reserva volvía a escribir key.table/signing.table con «default», deshaciéndolo sin avisar. Pura.
     */
    public static function keepManualDkimSelector(?string $existing, string $incoming, bool $existingKeyExists): bool
    {
        return $existing !== null && $existing !== '' && $existing !== $incoming && $existingKeyExists;
    }

    private static function upsertLine(string $file, string $line, string $needle): void
    {
        $content = is_file($file) ? (string)file_get_contents($file) : '';
        $lines = array_filter(explode("\n", $content), static fn($l) => trim($l) !== '' && !str_contains($l, $needle));
        $lines[] = $line;
        file_put_contents($file, implode("\n", $lines) . "\n");
    }

    private static function removeMatchingLines(string $file, string $needle): void
    {
        if (!is_file($file)) return;
        $lines = array_filter(explode("\n", (string)file_get_contents($file)), static fn($l) => trim($l) !== '' && !str_contains($l, $needle));
        file_put_contents($file, implode("\n", $lines) . "\n");
    }

    // ═══════════════════════════════════════════════════════════
    // ─── Mail Node Actions (executed ON the mail node) ───────
    // ═══════════════════════════════════════════════════════════
    // These methods are called by ClusterApiController when the
    // mail node receives an enqueued action from the master.

    /**
     * Create Maildir structure and set quota on the mail node.
     */
    public static function nodeCreateMailbox(array $payload): array
    {
        $homeDir = $payload['home_dir'] ?? '';
        $email = $payload['email'] ?? '';
        $quotaMb = $payload['quota_mb'] ?? 1024;

        if (!$homeDir || !$email) {
            return ['ok' => false, 'error' => 'Missing home_dir or email'];
        }

        // Backup-replica: upsert the account into THIS node's LOCAL mail_accounts so
        // its Dovecot can authenticate the user from its own DB (works with the
        // master down) and the panel UI shows it. Idempotent.
        self::upsertLocalMailAccount($payload);

        // Create Maildir structure
        $maildirPath = $homeDir . '/Maildir';
        foreach (['cur', 'new', 'tmp'] as $sub) {
            $dir = $maildirPath . '/' . $sub;
            if (!is_dir($dir)) {
                mkdir($dir, 0700, true);
            }
        }

        // Set ownership to vmail user (virtual mail delivery)
        shell_exec(sprintf('chown -R vmail:vmail %s 2>&1', escapeshellarg($homeDir)));

        // Write Dovecot quota file
        $quotaBytes = $quotaMb * 1024 * 1024;
        file_put_contents($homeDir . '/dovecot-quota', "* storage={$quotaBytes}\n");
        shell_exec(sprintf('chown vmail:vmail %s 2>&1', escapeshellarg($homeDir . '/dovecot-quota')));

        return ['ok' => true, 'message' => "Mailbox created: {$email}"];
    }

    /**
     * Create domain base directory and install DKIM signing key on the mail node.
     */
    public static function nodeCreateDomain(array $payload): array
    {
        $domain = $payload['domain'] ?? '';
        $dkimSelector = $payload['dkim_selector'] ?? 'default';
        $dkimPrivateKey = $payload['dkim_private_key'] ?? '';

        if (!$domain) {
            return ['ok' => false, 'error' => 'Missing domain'];
        }

        // Backup-replica: upsert the domain into THIS node's LOCAL mail_domains, so
        // the node's Postfix/Dovecot read accounts from their own DB (works when the
        // master is down) and the panel UI reflects it. Idempotent.
        self::upsertLocalMailDomain($payload);

        // Create domain base directory
        $domainDir = '/var/mail/vhosts/' . $domain;
        if (!is_dir($domainDir)) {
            mkdir($domainDir, 0700, true);
            shell_exec(sprintf('chown vmail:vmail %s 2>&1', escapeshellarg($domainDir)));
        }

        // Install DKIM key for OpenDKIM
        if ($dkimPrivateKey) {
            $dkimDir = '/etc/opendkim/keys/' . $domain;
            if (!is_dir($dkimDir)) {
                mkdir($dkimDir, 0700, true);
            }
            file_put_contents($dkimDir . '/' . $dkimSelector . '.private', $dkimPrivateKey);
            chmod($dkimDir . '/' . $dkimSelector . '.private', 0600);
            shell_exec(sprintf('chown -R opendkim:opendkim %s 2>&1', escapeshellarg($dkimDir)));

            // Update OpenDKIM signing table
            self::updateDkimSigningTable($domain, $dkimSelector);

            // Reload OpenDKIM
            shell_exec('systemctl reload opendkim 2>&1');
        }

        return ['ok' => true, 'message' => "Mail domain created: {$domain}"];
    }

    /**
     * Delete Maildir on the mail node.
     */
    public static function nodeDeleteMailbox(array $payload): array
    {
        $homeDir = $payload['home_dir'] ?? '';
        $email = $payload['email'] ?? '';

        if (!$homeDir || !$email) {
            return ['ok' => false, 'error' => 'Missing home_dir or email'];
        }

        // Safety: only allow paths under /var/mail/vhosts/
        if (!str_starts_with($homeDir, '/var/mail/vhosts/')) {
            return ['ok' => false, 'error' => 'Invalid home_dir path'];
        }

        // Backup-replica: remove from this node's LOCAL mail_accounts too.
        self::deleteLocalMailAccount($email);

        // Move to trash instead of hard delete (recoverable for 30 days)
        $trashDir = '/var/mail/trash/' . date('Ymd') . '/' . basename(dirname($homeDir)) . '/' . basename($homeDir);
        if (is_dir($homeDir)) {
            mkdir(dirname($trashDir), 0700, true);
            rename($homeDir, $trashDir);
        }

        return ['ok' => true, 'message' => "Mailbox deleted (moved to trash): {$email}"];
    }

    /**
     * Delete domain directory and DKIM keys on the mail node.
     */
    public static function nodeDeleteDomain(array $payload): array
    {
        $domain = $payload['domain'] ?? '';
        if (!$domain) {
            return ['ok' => false, 'error' => 'Missing domain'];
        }

        // Backup-replica: remove from this node's LOCAL mail_domains (+ accounts).
        self::deleteLocalMailDomain($domain);

        // Move domain Maildirs to trash
        $domainDir = '/var/mail/vhosts/' . $domain;
        if (is_dir($domainDir)) {
            $trashDir = '/var/mail/trash/' . date('Ymd') . '/' . $domain;
            mkdir(dirname($trashDir), 0700, true);
            rename($domainDir, $trashDir);
        }

        // Remove DKIM keys
        $dkimDir = '/etc/opendkim/keys/' . $domain;
        if (is_dir($dkimDir)) {
            shell_exec(sprintf('rm -rf %s 2>&1', escapeshellarg($dkimDir)));
        }

        // Remove from signing/key tables
        self::removeDkimSigningTable($domain);
        shell_exec('systemctl reload opendkim 2>&1');

        return ['ok' => true, 'message' => "Mail domain deleted: {$domain}"];
    }

    /**
     * Update Maildir quota on the mail node.
     */
    public static function nodeUpdateQuota(array $payload): array
    {
        $homeDir = $payload['home_dir'] ?? '';
        $quotaMb = $payload['quota_mb'] ?? 1024;

        if (!$homeDir) {
            return ['ok' => false, 'error' => 'Missing home_dir'];
        }

        $quotaBytes = $quotaMb * 1024 * 1024;   // 0 = sin límite para Dovecot
        file_put_contents($homeDir . '/dovecot-quota', "* storage={$quotaBytes}\n");
        shell_exec(sprintf('chown vmail:vmail %s 2>&1', escapeshellarg($homeDir . '/dovecot-quota')));
        // En una réplica, su copia local de mail_accounts también (la que ve su panel).
        if (!empty($payload['email'])) {
            try {
                Database::update('mail_accounts', ['quota_mb' => (int)$quotaMb], 'lower(email) = :e', ['e' => strtolower((string)$payload['email'])]);
            } catch (\Throwable) {
            }
        }

        return ['ok' => true, 'message' => "Quota updated to {$quotaMb}MB"];
    }

    /**
     * Suspend a mailbox — Dovecot will deny login via the DB status field,
     * but we also create a lock file as belt-and-suspenders.
     */
    public static function nodeSuspendMailbox(array $payload): array
    {
        $email = $payload['email'] ?? '';
        // The DB status='suspended' already blocks Dovecot auth via SQL query.
        // This is a no-op on the filesystem side; kept for future use.
        return ['ok' => true, 'message' => "Mailbox suspended: {$email}"];
    }

    public static function nodeActivateMailbox(array $payload): array
    {
        $email = $payload['email'] ?? '';
        return ['ok' => true, 'message' => "Mailbox activated: {$email}"];
    }

    public static function nodeEnableSieve(array $payload = []): array
    {
        $commands = [
            'apt-get update -qq',
            'DEBIAN_FRONTEND=noninteractive apt-get install -yqq dovecot-sieve dovecot-managesieved',
        ];
        $errors = [];
        foreach ($commands as $cmd) {
            exec($cmd . ' 2>&1', $out, $code);
            if ($code !== 0) {
                $errors[] = $cmd . ': ' . implode("\n", array_slice($out, -8));
            }
        }

        @mkdir('/etc/dovecot/sieve', 0755, true);
        file_put_contents('/etc/dovecot/sieve/default.sieve', "require [\"fileinto\"];\n");
        shell_exec('sievec /etc/dovecot/sieve/default.sieve 2>/dev/null || true');

        $conf = "# MuseDock Sieve/ManageSieve configuration\n"
            . "protocols = \$protocols sieve\n\n"
            . "mail_plugins = \$mail_plugins sieve\n\n"
            . "protocol lmtp {\n"
            . "  mail_plugins = \$mail_plugins sieve\n"
            . "}\n\n"
            . "plugin {\n"
            . "  sieve = file:~/sieve;active=~/.dovecot.sieve\n"
            . "  sieve_default = /etc/dovecot/sieve/default.sieve\n"
            . "  sieve_extensions = +vacation +copy +include\n"
            . "}\n\n"
            . "service managesieve-login {\n"
            . "  inet_listener sieve {\n"
            . "    port = 4190\n"
            . "  }\n"
            . "}\n";
        file_put_contents('/etc/dovecot/conf.d/90-musedock-sieve.conf', $conf);
        exec('systemctl restart dovecot 2>&1', $restartOut, $restartCode);
        if ($restartCode !== 0) {
            $errors[] = 'restart dovecot: ' . implode("\n", array_slice($restartOut, -8));
        }
        return empty($errors)
            ? ['ok' => true, 'message' => 'Sieve/ManageSieve enabled']
            : ['ok' => false, 'error' => implode('; ', $errors)];
    }

    public static function nodeUpdateAutoresponder(array $payload): array
    {
        $email = (string)($payload['email'] ?? '');
        $homeDir = (string)($payload['home_dir'] ?? '');
        $enabled = !empty($payload['enabled']);
        $subject = trim((string)($payload['subject'] ?? ''));
        $body = trim((string)($payload['body'] ?? ''));

        if ($email === '' || $homeDir === '') {
            return ['ok' => false, 'error' => 'Missing email or home_dir'];
        }
        if (!str_starts_with($homeDir, '/var/mail/vhosts/')) {
            return ['ok' => false, 'error' => 'Invalid home_dir path'];
        }

        $sieveDir = $homeDir . '/sieve';
        $scriptFile = $sieveDir . '/musedock-autoresponder.sieve';
        $activeFile = $homeDir . '/.dovecot.sieve';
        if (!$enabled) {
            @unlink($scriptFile);
            if (is_link($activeFile) && readlink($activeFile) === $scriptFile) {
                @unlink($activeFile);
            }
            shell_exec(sprintf('chown -R vmail:vmail %s 2>&1', escapeshellarg($homeDir)));
            return ['ok' => true, 'message' => "Autoresponder disabled: {$email}"];
        }

        if ($subject === '') $subject = 'Auto-reply';
        if ($body === '') $body = "I am currently unavailable and will reply as soon as possible.";
        if (!is_dir($sieveDir)) {
            mkdir($sieveDir, 0700, true);
        }
        $escapeSieve = static function (string $value): string {
            return str_replace(['\\', '"', "\r"], ['\\\\', '\"', ''], $value);
        };
        $script = "# MuseDock autoresponder - managed by panel\n"
            . "require [\"vacation\"];\n\n"
            . "vacation\n"
            . "  :days 1\n"
            . "  :subject \"" . $escapeSieve($subject) . "\"\n"
            . "  \"" . $escapeSieve($body) . "\";\n";
        file_put_contents($scriptFile, $script);
        @unlink($activeFile);
        symlink($scriptFile, $activeFile);
        shell_exec(sprintf('sievec %s 2>&1', escapeshellarg($scriptFile)));
        shell_exec(sprintf('chown -R vmail:vmail %s 2>&1', escapeshellarg($homeDir)));
        return ['ok' => true, 'message' => "Autoresponder enabled: {$email}"];
    }

    /**
     * Migrate a mailbox from one node to another via rsync over WireGuard.
     */
    public static function migrateMailbox(int $accountId, int $targetNodeId): array
    {
        $account = self::getAccount($accountId);
        if (!$account) {
            return ['ok' => false, 'error' => 'Account not found'];
        }

        $sourceDomain = Database::fetchOne("SELECT * FROM mail_domains WHERE id = :id", ['id' => $account['mail_domain_id']]);
        $sourceNodeId = $sourceDomain['mail_node_id'] ?? null;

        if (!$sourceNodeId) {
            return ['ok' => false, 'error' => 'Source node not configured'];
        }

        if ((int)$sourceNodeId === $targetNodeId) {
            return ['ok' => false, 'error' => 'Source and target are the same node'];
        }

        // Enqueue migration on source node (rsync to target)
        ClusterService::enqueue((int)$sourceNodeId, 'mail_migrate_mailbox', [
            'email'          => $account['email'],
            'home_dir'       => $account['home_dir'],
            'target_node_id' => $targetNodeId,
            'domain'         => $account['domain_name'],
        ], 2); // High priority

        return ['ok' => true, 'message' => "Migration queued: {$account['email']} → node #{$targetNodeId}"];
    }

    // ═══════════════════════════════════════════════════════════
    // ─── Healthcheck (called from cluster-worker) ────────────
    // ═══════════════════════════════════════════════════════════

    /**
     * Check mail services and the local PostgreSQL replica used by Postfix/Dovecot.
     * This runs from the master and asks the remote node to inspect its own DB.
     */
    public static function checkMailNodeHealth(int $nodeId): array
    {
        $node = ClusterService::getNode($nodeId);
        if (!$node) return ['ok' => false, 'error' => 'Node not found'];

        $host = parse_url($node['api_url'] ?? '', PHP_URL_HOST) ?? '';
        if (!$host) return ['ok' => false, 'error' => 'Cannot determine node IP'];

        $mailMode = in_array(($node['mail_mode'] ?? 'full'), ['satellite', 'relay', 'full', 'external'], true)
            ? (string)$node['mail_mode']
            : 'full';
        $services = [];
        $checks = $mailMode === 'full'
            ? [
                'smtp'       => 25,
                'submission' => 587,
                'imaps'      => 993,
            ]
            : [];

        $allOk = true;

        // Also check the panel API endpoint
        $apiResult = ClusterService::sendHeartbeat($nodeId);
        $services['panel_api'] = ['ok' => $apiResult['ok'], 'error' => $apiResult['error'] ?? ''];
        if (!$apiResult['ok']) $allOk = false;

        $dbHealth = [
            'mode' => $mailMode,
            'pg_alive' => $mailMode !== 'full',
            'pg_read_ok' => $mailMode !== 'full',
            'is_replica' => false,
            'replication_lag_seconds' => null,
            'maildir_ok' => true,
            'mail_domains_count' => 0,
            'ptr_ok' => null,
            'ptr_value' => '',
            'expected_hostname' => (string)($node['mail_hostname'] ?? ''),
            'timestamp' => gmdate('c'),
        ];

        if ($mailMode !== 'full') {
            $dbHealth['message'] = match ($mailMode) {
                'satellite' => 'Modo Solo Envio: no usa PostgreSQL/Dovecot para buzones y no abre puertos de entrada.',
                'relay' => 'Modo Relay Privado: no usa DB de buzones; debe escuchar 587 solo en WireGuard.',
                default => 'Modo SMTP Externo: no hay servidor de correo local que comprobar.',
            };
            $dbHealth = array_merge($dbHealth, self::checkPtr([
                'node_host' => $host,
                'expected_hostname' => (string)($node['mail_hostname'] ?? ''),
            ]));
        } elseif ($apiResult['ok']) {
            $dbResult = ClusterService::callNode($nodeId, 'POST', 'api/cluster/action', [
                'action' => 'mail_db_health',
                'payload' => [
                    'node_host' => $host,
                    'expected_hostname' => (string)($node['mail_hostname'] ?? ''),
                ],
            ]);
            if ($dbResult['ok'] && isset($dbResult['data']['mail_db_health']) && is_array($dbResult['data']['mail_db_health'])) {
                $dbHealth = array_merge($dbHealth, $dbResult['data']['mail_db_health']);
            } else {
                $dbHealth['error'] = $dbResult['error'] ?? 'mail_db_health failed';
            }
        } else {
            $dbHealth['error'] = 'panel API unreachable';
        }

        // Una réplica (esclavo del cluster, aislada por un relevo o con PostgreSQL en recuperación) tiene el
        // correo parado a propósito hasta ser principal: sus puertos cerrados no son un fallo (2026-10-18,
        // asterisk quedó en «error» en Obelix por Dovecot 993 rechazado).
        $standby = self::mailNodeIsStandby($dbHealth);
        $dbHealth['standby'] = $standby;

        foreach ($checks as $name => $port) {
            $fp = @fsockopen($host, $port, $errno, $errstr, 5);
            $ok = $fp !== false;
            if ($fp) fclose($fp);

            $services[$name] = ['port' => $port, 'ok' => $ok, 'error' => $ok ? '' : "{$errstr} ({$errno})"];
            if (!$ok && $standby) {
                $services[$name]['ok'] = true;
                $services[$name]['standby'] = true;
                $services[$name]['error'] = '';
            } elseif (!$ok) {
                $allOk = false;
            }
        }

        $decision = self::evaluateMailDbHealth($dbHealth);
        $dbHealth['status'] = $decision['status'];
        $dbHealth['message'] = $decision['message'];
        $dbHealth['pause_queue'] = $decision['pause_queue'];

        self::recordMailNodeHealth($nodeId, $dbHealth);

        if ($decision['pause_queue']) {
            ClusterService::pauseMailQueueForNode($nodeId, $decision['reason']);
        } elseif ($decision['status'] === 'active') {
            ClusterService::resumeMailQueueForNode($nodeId);
        }

        $metadata = json_decode((string)($node['metadata'] ?? '{}'), true);
        $metadata = is_array($metadata) ? $metadata : [];
        $metadata['mail_db_health'] = $dbHealth;
        ClusterService::updateNode($nodeId, [
            'status' => $decision['status'] === 'active' && $allOk ? 'online' : 'error',
            'metadata' => json_encode($metadata, JSON_UNESCAPED_SLASHES),
        ]);

        return [
            'ok' => $allOk && $decision['status'] === 'active',
            'services' => $services,
            'db_health' => $dbHealth,
            'node' => $node['name'],
        ];
    }

    /**
     * ¿El nodo es una réplica con el correo parado a propósito? (dato que informa el propio nodo)
     */
    public static function mailNodeIsStandby(array $health): bool
    {
        if (!empty($health['fenced'])) return true;
        if (($health['cluster_role'] ?? '') === 'slave') return true;
        return !empty($health['is_replica']) && !empty($health['pg_alive']);
    }

    private static function evaluateMailDbHealth(array $health): array
    {
        $mode = (string)($health['mode'] ?? 'full');
        if (in_array($mode, ['satellite', 'relay', 'external'], true)) {
            return [
                'status' => 'active',
                'pause_queue' => false,
                'reason' => '',
                'message' => match ($mode) {
                    'satellite' => 'Modo Solo Envio activo: no requiere DB de buzones ni puertos entrantes.',
                    'relay' => 'Modo Relay Privado activo: no requiere DB de buzones; se controla por WireGuard/SASL.',
                    default => 'Modo SMTP Externo activo: no hay servicios mail locales que pausar.',
                },
            ];
        }

        $warnLag = (float)Settings::get('mail_db_lag_warn_seconds', '30');
        $pauseLag = (float)Settings::get('mail_db_lag_pause_seconds', '120');
        $lag = isset($health['replication_lag_seconds']) && $health['replication_lag_seconds'] !== null
            ? (float)$health['replication_lag_seconds']
            : 0.0;

        // Réplica con el correo parado a propósito (esclavo/aislado): sin Postfix/Dovecot configurados o con
        // PostgreSQL en recuperación, la base de datos de correo local no es un fallo (asterisk, 2026-10-18:
        // «PostgreSQL local no responde» dejaba el nodo en error). La réplica de PostgreSQL se vigila aparte.
        if (!empty($health['standby']) && (empty($health['pg_alive']) || empty($health['pg_read_ok']))) {
            return [
                'status' => 'active',
                'pause_queue' => false,
                'reason' => '',
                'message' => 'Nodo en espera (réplica): el correo local está parado a propósito hasta que sea principal; la réplica de PostgreSQL se vigila aparte.',
            ];
        }

        if (empty($health['pg_alive'])) {
            return [
                'status' => 'down',
                'pause_queue' => true,
                'reason' => 'node_mail_db_down',
                'message' => 'PostgreSQL local no responde en el nodo de mail.',
            ];
        }

        if (empty($health['pg_read_ok'])) {
            return [
                'status' => 'degraded',
                'pause_queue' => true,
                'reason' => 'node_mail_db_read_failed',
                'message' => 'PostgreSQL responde pero el usuario musedock_mail no puede leer las tablas de mail.',
            ];
        }

        if (!empty($health['is_replica']) && $lag > $pauseLag) {
            return [
                'status' => 'degraded',
                'pause_queue' => true,
                'reason' => 'node_mail_db_lag_high',
                'message' => "Replica PostgreSQL con {$lag}s de retraso; cola mail pausada.",
            ];
        }

        if (!empty($health['is_replica']) && $lag > $warnLag) {
            return [
                'status' => 'degraded',
                'pause_queue' => false,
                'reason' => 'node_mail_db_lag_warning',
                'message' => "Replica PostgreSQL con {$lag}s de retraso.",
            ];
        }

        if (empty($health['maildir_ok'])) {
            return [
                'status' => 'degraded',
                'pause_queue' => false,
                'reason' => 'node_maildir_permissions',
                'message' => '/var/mail/vhosts no existe o no pertenece a vmail:vmail.',
            ];
        }

        return [
            'status' => 'active',
            'pause_queue' => false,
            'reason' => '',
            'message' => 'Mail DB healthy.',
        ];
    }

    private static function recordMailNodeHealth(int $nodeId, array $health): void
    {
        try {
            Database::insert('mail_node_health', [
                'node_id' => $nodeId,
                'pg_alive' => !empty($health['pg_alive']),
                'pg_read_ok' => !empty($health['pg_read_ok']),
                'is_replica' => !empty($health['is_replica']),
                'replication_lag_seconds' => $health['replication_lag_seconds'] ?? null,
                'maildir_ok' => !empty($health['maildir_ok']),
                'mail_domains_count' => (int)($health['mail_domains_count'] ?? 0),
                'ptr_ok' => array_key_exists('ptr_ok', $health) && $health['ptr_ok'] !== null ? (bool)$health['ptr_ok'] : null,
                'ptr_value' => (string)($health['ptr_value'] ?? ''),
                'expected_hostname' => (string)($health['expected_hostname'] ?? ''),
                'status' => (string)($health['status'] ?? 'unknown'),
                'pause_queue' => !empty($health['pause_queue']),
                'message' => (string)($health['message'] ?? ''),
                'checked_at' => date('Y-m-d H:i:s'),
                'created_at' => date('Y-m-d H:i:s'),
            ]);

            // Keep the table bounded without expensive window deletes.
            Database::query(
                "DELETE FROM mail_node_health
                 WHERE node_id = :nid
                   AND id NOT IN (
                       SELECT id FROM mail_node_health
                       WHERE node_id = :nid2
                       ORDER BY checked_at DESC
                       LIMIT 1000
                   )",
                ['nid' => $nodeId, 'nid2' => $nodeId]
            );
        } catch (\Throwable) {
            // Health persistence must never break the worker.
        }
    }

    public static function getLatestMailHealthByNode(): array
    {
        try {
            $rows = Database::fetchAll(
                "SELECT DISTINCT ON (node_id) *
                 FROM mail_node_health
                 ORDER BY node_id, checked_at DESC"
            );
        } catch (\Throwable) {
            return [];
        }

        $byNode = [];
        foreach ($rows as $row) {
            $byNode[(int)$row['node_id']] = $row;
        }
        return $byNode;
    }

    public static function getMailHealthAlerts(): array
    {
        $latest = self::getLatestMailHealthByNode();
        $alerts = [];
        foreach ($latest as $nodeId => $health) {
            $status = (string)($health['status'] ?? '');
            if (in_array($status, ['down', 'degraded'], true)) {
                $alerts[$nodeId] = $health;
            }
        }
        return $alerts;
    }

    /**
     * Runs on the mail node through ClusterApiController.
     */
    public static function nodeMailDbHealth(array $payload = []): array
    {
        $db = self::detectMailDbConfig();
        $result = [
            'pg_alive' => false,
            'pg_read_ok' => false,
            'mail_domains_count' => 0,
            'is_replica' => false,
            'replication_lag_seconds' => null,
            'maildir_ok' => self::maildirIsHealthy(),
            'cluster_role' => (string)Settings::get('cluster_role', ''),
            'fenced' => Settings::get('cluster_fenced', '0') === '1' || is_file(FailoverSafetyService::FENCE_FLAG),
            'ptr_ok' => null,
            'ptr_value' => '',
            'expected_hostname' => trim((string)($payload['expected_hostname'] ?? '')),
            'timestamp' => gmdate('c'),
        ];

        if (empty($db['password'])) {
            $result['error'] = 'mail DB password not found in Postfix/Dovecot config';
            return ['ok' => true, 'mail_db_health' => array_merge($result, self::checkPtr($payload))];
        }

        try {
            $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $db['host'], $db['port'], $db['dbname']);
            $pdo = new \PDO($dsn, $db['user'], $db['password'], [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                \PDO::ATTR_TIMEOUT => 5,
            ]);
            $result['pg_alive'] = true;

            $count = $pdo->query("SELECT COUNT(*) AS total FROM mail_domains WHERE status = 'active'")->fetch();
            $result['pg_read_ok'] = true;
            $result['mail_domains_count'] = (int)($count['total'] ?? 0);

            $replica = $pdo->query('SELECT pg_is_in_recovery() AS is_replica')->fetch();
            $isReplica = filter_var($replica['is_replica'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $result['is_replica'] = $isReplica;

            if ($isReplica) {
                $lag = $pdo->query("
                    SELECT CASE
                      WHEN pg_last_wal_receive_lsn() = pg_last_wal_replay_lsn() THEN 0
                      ELSE COALESCE(EXTRACT(EPOCH FROM now() - pg_last_xact_replay_timestamp()), 0)
                    END AS replication_lag_seconds
                ")->fetch();
                $result['replication_lag_seconds'] = round((float)($lag['replication_lag_seconds'] ?? 0), 2);
            } else {
                $result['replication_lag_seconds'] = 0.0;
            }
        } catch (\Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        $ptr = self::checkPtr($payload);
        return ['ok' => true, 'mail_db_health' => array_merge($result, $ptr)];
    }

    private static function detectMailDbConfig(): array
    {
        $cfg = [
            'host' => 'localhost',
            'port' => '5433',
            'dbname' => 'musedock_panel',
            'user' => 'musedock_mail',
            'password' => '',
        ];

        $postfix = '/etc/postfix/pgsql-virtual-domains.cf';
        if (is_file($postfix)) {
            foreach (file($postfix, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                if (!str_contains($line, '=')) {
                    continue;
                }
                [$key, $value] = array_map('trim', explode('=', $line, 2));
                if ($key === 'hosts') {
                    $first = preg_split('/\s+/', $value)[0] ?? $cfg['host'];
                    // Postfix pgsql 'hosts' can be "host:port" — split so the health
                    // check doesn't try to resolve "127.0.0.1:5433" as a hostname
                    // (SQLSTATE[08006] could not translate host name ... to address).
                    if (preg_match('/^(.+):(\d+)$/', $first, $m)) {
                        $cfg['host'] = $m[1];
                        $cfg['port'] = $m[2];
                    } else {
                        $cfg['host'] = $first;
                    }
                }
                if ($key === 'port') $cfg['port'] = $value;
                if ($key === 'dbname') $cfg['dbname'] = $value;
                if ($key === 'user') $cfg['user'] = $value;
                if ($key === 'password') $cfg['password'] = $value;
            }
        }

        $dovecot = '/etc/dovecot/dovecot-sql.conf';
        if ($cfg['password'] === '' && is_file($dovecot)) {
            $content = (string)file_get_contents($dovecot);
            if (preg_match('/connect\s*=\s*(.+)$/m', $content, $m)) {
                preg_match_all('/(host|port|dbname|user|password)=([^\\s]+)/', $m[1], $pairs, PREG_SET_ORDER);
                foreach ($pairs as $pair) {
                    $cfg[$pair[1]] = $pair[2];
                }
            }
        }

        return $cfg;
    }

    private static function maildirIsHealthy(): bool
    {
        $dir = '/var/mail/vhosts';
        if (!is_dir($dir)) {
            return false;
        }
        return (int)@fileowner($dir) === 5000 && (int)@filegroup($dir) === 5000;
    }

    private static function checkPtr(array $payload): array
    {
        $expected = self::normalizeHostName((string)($payload['expected_hostname'] ?? ''));
        $host = trim((string)($payload['node_host'] ?? ''));
        $ip = '';

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ip = $host;
        } elseif ($host !== '') {
            $records = @dns_get_record($host, DNS_A);
            if (is_array($records) && !empty($records[0]['ip'])) {
                $ip = (string)$records[0]['ip'];
            }
        }

        if ($ip === '') {
            return ['ptr_ok' => null, 'ptr_value' => '', 'ptr_ip' => ''];
        }

        $ptr = @gethostbyaddr($ip);
        $ptrClean = $ptr && $ptr !== $ip ? self::normalizeHostName((string)$ptr) : '';
        $expectedPointsToIp = $expected !== '' && in_array($ip, self::dnsAValues($expected), true);
        $ptrPointsToIp = $ptrClean !== '' && in_array($ip, self::dnsAValues($ptrClean), true);
        $ptrOk = $ptrClean !== '' && (
            $expected === ''
            || $ptrClean === $expected
            || ($ptrPointsToIp && $expectedPointsToIp)
        );

        return [
            'ptr_ok' => $ptrOk,
            'ptr_value' => $ptrClean,
            'ptr_ip' => $ip,
        ];
    }

    /**
     * NODE-side: upsert a domain into this node's LOCAL mail_domains. Idempotent —
     * keyed by domain name. Only touches DB rows, never the master's. Used so a
     * replica node has its own copy of the domain (local auth + UI + failover).
     */
    /** Extrae la parte p= de un TXT DKIM (o de la propia clave pelada) sin espacios ni comillas. Pura. */
    public static function dkimP(string $txt): string
    {
        $t = str_replace(['"', "\n", "\r", "\t", ' '], '', trim($txt));
        if (preg_match('/p=([A-Za-z0-9+\/=]+)/', $t, $m)) {
            return $m[1];
        }
        return preg_match('/^[A-Za-z0-9+\/=]{100,}$/', $t) ? $t : '';
    }

    /**
     * Estado de la clave DKIM de un dominio según el DNS: 'ok' (la del DNS es la del panel), 'mismatch' (el DNS publica
     * otra distinta), 'nodns' (el DNS no tiene clave), 'nokey' (el panel no tiene clave pública). Pura.
     */
    public static function dkimDnsState(string $panelPublic, string $dnsTxt): string
    {
        $panel = self::dkimP($panelPublic);
        if ($panel === '') {
            return 'nokey';
        }
        $dns = self::dkimP($dnsTxt);
        if ($dns === '') {
            return 'nodns';
        }
        return $dns === $panel ? 'ok' : 'mismatch';
    }

    /**
     * Veredicto de `opendkim-testkey -k <clave privada>`: 'ok' solo si termina en «key OK» y NO dice «keys do not match».
     * Sin -k, opendkim-testkey solo comprueba que el registro del DNS está bien escrito y da «key OK» aunque la clave
     * privada sea otra (screenart.es, 21-10: daba OK con el DNS desparejado). Pura.
     */
    public static function testkeyVerdict(string $output): string
    {
        if (preg_match('/keys do not match|key not found|no key|unable to|error/i', $output)) {
            return str_contains($output, 'do not match') ? 'mismatch' : 'error';
        }
        return str_contains($output, 'key OK') ? 'ok' : 'unknown';
    }

    /** Fichero de la clave privada de un dominio/selector según key.table de OpenDKIM, o la ruta habitual. Pura salvo is_file. */
    public static function dkimKeyFile(string $domain, string $selector, ?string $keyTable = null): string
    {
        $kt = $keyTable ?? (is_file('/etc/opendkim/key.table') ? (string)file_get_contents('/etc/opendkim/key.table') : '');
        foreach (preg_split('/\R/', $kt) ?: [] as $l) {
            if (preg_match('/^' . preg_quote("{$selector}._domainkey.{$domain}", '/') . '\s+\S+:\S+:(\/\S+)\s*$/', $l, $m)) {
                return $m[1];
            }
        }
        return "/etc/opendkim/keys/{$domain}/{$selector}.private";
    }

    /**
     * Refresca (como mucho cada $maxAge s) el estado DKIM-contra-DNS de cada dominio de correo y lo guarda para la lista
     * de dominios (mail_dkim_dns_status). Consultas a 1.1.1.1 con tiempo máximo corto. Devuelve cuántos dominios miró.
     */
    public static function refreshDkimDnsStatus(int $maxAge = 600): int
    {
        if (time() - (int)Settings::get('mail_dkim_dns_checked_at', '0') < $maxAge) {
            return 0;
        }
        Settings::set('mail_dkim_dns_checked_at', (string)time());
        $out = [];
        try {
            foreach (Database::fetchAll("SELECT domain, dkim_selector, dkim_public_key FROM mail_domains WHERE status <> 'deleted' ORDER BY domain") as $r) {
                $sel = (string)($r['dkim_selector'] ?: 'default');
                $raw = (string)shell_exec('timeout 4 dig +short +time=2 +tries=1 TXT ' . escapeshellarg("{$sel}._domainkey.{$r['domain']}") . ' @1.1.1.1 2>/dev/null');
                $out[$r['domain']] = self::dkimDnsState((string)($r['dkim_public_key'] ?? ''), $raw);
            }
        } catch (\Throwable) {
            return 0;
        }
        Settings::set('mail_dkim_dns_status', json_encode($out));
        return count($out);
    }

    /** Estado guardado de un dominio ('' si aún no se ha comprobado). */
    public static function dkimDnsStatusFor(string $domain): string
    {
        static $cache = null;
        if ($cache === null) {
            $cache = json_decode((string)Settings::get('mail_dkim_dns_status', '{}'), true) ?: [];
        }
        return (string)($cache[$domain] ?? '');
    }

    /**
     * Clave pública DKIM (la parte p= del TXT: base64 de SubjectPublicKeyInfo) calculada a partir de la privada PEM, o ''.
     * Tolera la privada guardada cifrada (si empieza por «-----BEGIN» se usa tal cual; si no, se intenta descifrar). Pura salvo el descifrado.
     */
    public static function dkimPublicFromPrivate(string $stored): string
    {
        $pem = trim($stored);
        if ($pem === '') {
            return '';
        }
        if (!str_starts_with($pem, '-----BEGIN')) {
            try {
                $pem = trim((string)ReplicationService::decryptPassword($pem));
            } catch (\Throwable) {
                return '';
            }
            if (!str_starts_with($pem, '-----BEGIN')) {
                return '';
            }
        }
        $key = @openssl_pkey_get_private($pem);
        if ($key === false) {
            return '';
        }
        $det = @openssl_pkey_get_details($key);
        if (!is_array($det) || empty($det['key'])) {
            return '';
        }
        return (string)preg_replace('/\s+|-----[A-Z ]+-----/', '', (string)$det['key']);
    }

    /**
     * Rellena la clave pública DKIM de los dominios que tienen privada y la pública vacía (caso de las réplicas: el master
     * mandaba solo selector + privada y los 26 dominios de filemon tenían la pública vacía, así que el panel no podía
     * compararla con el DNS). Idempotente; devuelve cuántos rellenó.
     */
    public static function repairMissingDkimPublic(): int
    {
        $n = 0;
        try {
            foreach (Database::fetchAll("SELECT id, dkim_private_key FROM mail_domains WHERE COALESCE(dkim_public_key, '') = '' AND COALESCE(dkim_private_key, '') <> '' AND status <> 'deleted'") as $r) {
                $pub = self::dkimPublicFromPrivate((string)$r['dkim_private_key']);
                if ($pub !== '') {
                    Database::update('mail_domains', ['dkim_public_key' => $pub, 'updated_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => (int)$r['id']]);
                    $n++;
                }
            }
        } catch (\Throwable) {
        }
        return $n;
    }

    public static function upsertLocalMailDomain(array $payload): void
    {
        $domain = strtolower(trim((string)($payload['domain'] ?? '')));
        if ($domain === '') return;
        try {
            $existing = Database::fetchOne("SELECT id FROM mail_domains WHERE domain = :d", ['d' => $domain]);
            $fields = [
                'domain'           => $domain,
                'status'           => 'active',
                'dkim_selector'    => $payload['dkim_selector'] ?? 'default',
                'dkim_private_key' => $payload['dkim_private_key'] ?? '',
                'updated_at'       => date('Y-m-d H:i:s'),
            ];
            // La pública: la que llegue o, si no llega (el master solo manda la privada), la calculada de la privada
            $pubKey = (string)($payload['dkim_public_key'] ?? '');
            if ($pubKey === '') {
                $pubKey = self::dkimPublicFromPrivate((string)($payload['dkim_private_key'] ?? ''));
            }
            if ($pubKey !== '') {
                $fields['dkim_public_key'] = $pubKey;
            }
            if ($existing) {
                Database::update('mail_domains', $fields, 'id = :id', ['id' => (int)$existing['id']]);
            } else {
                $fields['created_at'] = date('Y-m-d H:i:s');
                Database::insert('mail_domains', $fields);
            }
        } catch (\Throwable $e) {
            LogService::log('mail.replica', 'upsert_domain', "Fallo upsert dominio {$domain}: " . $e->getMessage());
        }
    }

    /**
     * NODE-side: upsert an account into this node's LOCAL mail_accounts. Idempotent —
     * keyed by email. Resolves the local mail_domain_id from the domain name.
     */
    public static function upsertLocalMailAccount(array $payload): void
    {
        $email  = strtolower(trim((string)($payload['email'] ?? '')));
        $domain = strtolower(trim((string)($payload['domain'] ?? '')));
        if ($email === '' || $domain === '') return;
        try {
            $dom = Database::fetchOne("SELECT id, customer_id FROM mail_domains WHERE domain = :d", ['d' => $domain]);
            if (!$dom) { self::upsertLocalMailDomain($payload); $dom = Database::fetchOne("SELECT id, customer_id FROM mail_domains WHERE domain = :d", ['d' => $domain]); }
            if (!$dom) return;
            $existing = Database::fetchOne("SELECT id FROM mail_accounts WHERE email = :e", ['e' => $email]);
            $fields = [
                'mail_domain_id' => (int)$dom['id'],
                'email'          => $email,
                'local_part'     => (string)($payload['local_part'] ?? explode('@', $email)[0]),
                'password_hash'  => (string)($payload['password_hash'] ?? ''),
                'display_name'   => (string)($payload['display_name'] ?? ''),
                'quota_mb'       => (int)($payload['quota_mb'] ?? 1024),
                'home_dir'       => (string)($payload['home_dir'] ?? ''),
                'status'         => 'active',
                'send_mode'      => (string)($payload['send_mode'] ?? 'normal'),
                'rate_limit_per_hour' => (int)($payload['rate_limit_per_hour'] ?? 0),
                'can_send'       => 'true',
                'updated_at'     => date('Y-m-d H:i:s'),
            ];
            // «Enviar copia a…»: solo si el payload lo trae (un master antiguo no lo manda y no se toca lo que haya)
            $copyTo = null;
            if (array_key_exists('copy_to', $payload)) {
                $copyTo = MailPolicyService::normalizeCopyTo((string)$payload['copy_to'], $email);
                $fields['copy_to'] = $copyTo;
            }
            if ($existing) {
                // Don't overwrite a locally-changed password with an empty one.
                if ($fields['password_hash'] === '') unset($fields['password_hash']);
                Database::update('mail_accounts', $fields, 'id = :id', ['id' => (int)$existing['id']]);
            } else {
                // A brand-new account with an empty hash would be un-authenticatable
                // (password_hash is NOT NULL and '' never matches). Skip rather than
                // create a broken row — the normal flow always sends the hash.
                if ($fields['password_hash'] === '') {
                    LogService::log('mail.replica', 'upsert_account', "Cuenta {$email} omitida: sin password_hash en el payload.");
                    return;
                }
                $fields['created_at'] = date('Y-m-d H:i:s');
                Database::insert('mail_accounts', $fields);
            }
            if ($copyTo !== null && $copyTo !== '') {
                try { MailPolicyService::ensureCopyMap(); } catch (\Throwable) {}
            }
        } catch (\Throwable $e) {
            LogService::log('mail.replica', 'upsert_account', "Fallo upsert cuenta {$email}: " . $e->getMessage());
        }
    }

    /** NODE-side: remove a domain from this node's LOCAL mail_domains (+ its accounts). */
    public static function deleteLocalMailDomain(string $domain): void
    {
        $domain = strtolower(trim($domain));
        if ($domain === '') return;
        try {
            $dom = Database::fetchOne("SELECT id FROM mail_domains WHERE domain = :d", ['d' => $domain]);
            if ($dom) {
                Database::delete('mail_accounts', 'mail_domain_id = :id', ['id' => (int)$dom['id']]);
                Database::delete('mail_domains', 'id = :id', ['id' => (int)$dom['id']]);
            }
        } catch (\Throwable) {}
    }

    /** NODE-side: remove an account from this node's LOCAL mail_accounts. */
    public static function deleteLocalMailAccount(string $email): void
    {
        $email = strtolower(trim($email));
        if ($email === '') return;
        try { Database::delete('mail_accounts', 'email = :e', ['e' => $email]); } catch (\Throwable) {}
    }

    /**
     * Replicate a mail operation to every mail REPLICA node so each keeps a full
     * LOCAL copy of the domains/mailboxes. This is the core of the backup-replica
     * model: a slave must have its own copy in its own DB, so it can serve mail
     * when the master is DOWN (it must NOT depend on reading the master's DB).
     *
     * Enqueued (retried by the worker if a node is momentarily unreachable) and
     * idempotent on the node side (nodeCreate* upsert; nodeDelete* are no-ops if
     * absent). Runs from the master; a slave never calls this.
     */
    public static function replicateMailOp(string $action, array $payload): int
    {
        $n = 0;
        foreach (self::getMailReplicaNodes() as $node) {
            ClusterService::enqueue((int)$node['id'], $action, $payload);
            $n++;
        }
        return $n;
    }

    /** MASTER-side: add 'mail' to a node's services so mail ops replicate to it. */
    public static function markNodeAsMail(int $nodeId): void
    {
        try {
            $node = Database::fetchOne("SELECT services, mail_hostname FROM cluster_nodes WHERE id = :id", ['id' => $nodeId]);
            if (!$node) return;
            $services = json_decode((string)($node['services'] ?? '[]'), true) ?: [];
            if (!in_array('mail', $services, true)) {
                $services[] = 'mail';
                Database::update('cluster_nodes', [
                    'services'      => json_encode($services),
                    'mail_hostname' => $node['mail_hostname'] ?: Settings::get('mail_hostname', ''),
                ], 'id = :id', ['id' => $nodeId]);
            }
        } catch (\Throwable $e) {
            LogService::log('mail.replica', 'mark_node', "Fallo marcar nodo #{$nodeId} como mail: " . $e->getMessage());
        }
    }

    /**
     * MASTER-side: push ALL existing domains + mailboxes to a node, so a freshly
     * installed replica gets the current state (replicateMailOp only covers future
     * creations). Idempotent on the node side. Call after installing mail on a slave.
     *
     * @return array{domains:int, mailboxes:int}
     */
    public static function resyncMailToNode(int $nodeId): array
    {
        $domains = Database::fetchAll("SELECT * FROM mail_domains WHERE status != 'deleted' ORDER BY domain");
        $dc = 0; $mc = 0; $ac = 0;
        foreach ($domains as $d) {
            ClusterService::enqueue($nodeId, 'mail_create_domain', [
                'domain'           => $d['domain'],
                'dkim_selector'    => $d['dkim_selector'] ?: 'default',
                'dkim_private_key' => $d['dkim_private_key'] ?? '',
            ]);
            $dc++;
            $accts = Database::fetchAll(
                "SELECT a.*, d.domain FROM mail_accounts a JOIN mail_domains d ON d.id = a.mail_domain_id
                 WHERE a.mail_domain_id = :did AND a.status != 'deleted'",
                ['did' => (int)$d['id']]
            );
            foreach ($accts as $a) {
                ClusterService::enqueue($nodeId, 'mail_create_mailbox', [
                    'email'         => $a['email'],
                    'home_dir'      => $a['home_dir'],
                    'quota_mb'      => (int)$a['quota_mb'],
                    'domain'        => $a['domain'],
                    'local_part'    => $a['local_part'],
                    'password_hash' => $a['password_hash'],
                    'display_name'  => $a['display_name'] ?? '',
                    'send_mode'     => $a['send_mode'] ?? 'normal',
                    'rate_limit_per_hour' => (int)($a['rate_limit_per_hour'] ?? 0),
                ] + (!empty($a['copy_to']) ? ['copy_to' => (string)$a['copy_to']] : []));   // «Enviar copia a…»
                $mc++;
                if (in_array($a['autoresponder_enabled'] ?? null, [true, 't', 'true', 1, '1'], true)) {
                    ClusterService::enqueue($nodeId, 'mail_update_autoresponder', [
                        'email'    => $a['email'],
                        'home_dir' => $a['home_dir'],
                        'enabled'  => true,
                        'subject'  => (string)($a['autoresponder_subject'] ?? ''),
                        'body'     => (string)($a['autoresponder_body'] ?? ''),
                    ]);
                }
            }
            // Aliases of this domain.
            $aliases = Database::fetchAll(
                "SELECT source, destination, is_catchall, is_active FROM mail_aliases WHERE mail_domain_id = :did",
                ['did' => (int)$d['id']]
            );
            foreach ($aliases as $al) {
                ClusterService::enqueue($nodeId, 'mail_upsert_alias', [
                    'domain'      => $d['domain'],
                    'source'      => $al['source'],
                    'destination' => $al['destination'],
                    'is_catchall' => !empty($al['is_catchall']),
                    'is_active'   => in_array($al['is_active'], [true, 't', 'true', 1, '1'], true),
                ]);
                $ac++;
            }
        }
        LogService::log('mail.replica', 'resync', "Resync a nodo #{$nodeId}: {$dc} dominios, {$mc} buzones, {$ac} aliases encolados.");
        return ['domains' => $dc, 'mailboxes' => $mc, 'aliases' => $ac];
    }

    /**
     * Mail REPLICA nodes: online cluster nodes that have a mail server installed
     * (services include 'mail'). These get a full copy of every domain/mailbox.
     */
    public static function getMailReplicaNodes(): array
    {
        try {
            $rows = Database::fetchAll(
                "SELECT * FROM cluster_nodes WHERE status = 'online' AND services::text LIKE '%mail%' ORDER BY id"
            ) ?: [];
            // Exclude a possible self-row: in some topologies the local node has its
            // own cluster_nodes row. Replicating to self would loopback-POST a job the
            // master already ran locally (idempotent but wasteful). Filter by local IPs.
            $localIps = [];
            foreach (preg_split('/\s+/', trim((string)shell_exec("hostname -I 2>/dev/null"))) as $ip) {
                if ($ip !== '') $localIps[$ip] = true;
            }
            // Also the WireGuard IP.
            $wg = trim((string)shell_exec("ip -o -4 addr show 2>/dev/null | awk '{print \$4}' | cut -d/ -f1 | grep '^10\\.10\\.70\\.' | head -1"));
            if ($wg !== '') $localIps[$wg] = true;
            return array_values(array_filter($rows, function ($n) use ($localIps) {
                $host = parse_url((string)($n['api_url'] ?? ''), PHP_URL_HOST) ?: '';
                return $host === '' || !isset($localIps[$host]);
            }));
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Get mail nodes (cluster_nodes with 'mail' in services).
     */
    public static function getMailNodes(): array
    {
        return Database::fetchAll("
            SELECT * FROM cluster_nodes
            WHERE services::text LIKE '%mail%'
            ORDER BY name
        ");
    }

    // ═══════════════════════════════════════════════════════════
    // ─── Statistics ──────────────────────────────────────────
    // ═══════════════════════════════════════════════════════════

    public static function getStats(): array
    {
        $totalDomains = Database::fetchOne("SELECT COUNT(*) AS cnt FROM mail_domains WHERE status = 'active'");
        $totalAccounts = Database::fetchOne("SELECT COUNT(*) AS cnt FROM mail_accounts WHERE status = 'active'");
        $totalAliases = Database::fetchOne("SELECT COUNT(*) AS cnt FROM mail_aliases WHERE is_active = true");
        $totalUsedMb = Database::fetchOne("SELECT COALESCE(SUM(used_mb), 0) AS total FROM mail_accounts");
        $totalQuotaMb = Database::fetchOne("SELECT COALESCE(SUM(quota_mb), 0) AS total FROM mail_accounts WHERE status = 'active'");

        return [
            'domains'        => (int)($totalDomains['cnt'] ?? 0),
            'accounts'       => (int)($totalAccounts['cnt'] ?? 0),
            'aliases'        => (int)($totalAliases['cnt'] ?? 0),
            'used_mb'        => (int)($totalUsedMb['total'] ?? 0),
            'quota_mb'       => (int)($totalQuotaMb['total'] ?? 0),
        ];
    }

    // ═══════════════════════════════════════════════════════════
    // ─── Internal helpers ────────────────────────────────────
    // ═══════════════════════════════════════════════════════════

    // ═══════════════════════════════════════════════════════════
    // ─── Node Setup (remote provisioning via cluster API) ──────
    // ═══════════════════════════════════════════════════════════

    /**
     * Accept mail setup request and launch background installer.
     *
     * Returns 202-style response immediately with a task_id.
     * The actual installation runs in bin/mail-setup-run.php via nohup.
     * Master polls progress via mail_setup_status action.
     *
     * Security: requires setup_token (one-time token generated by master)
     * in addition to the normal cluster bearer token.
     */
    public static function nodeSetupMail(array $payload): array
    {
        $dbPass   = $payload['db_pass'] ?? '';
        $hostname = $payload['mail_hostname'] ?? '';
        $mailMode = in_array(($payload['mail_mode'] ?? 'full'), ['satellite', 'relay', 'full', 'external'], true) ? $payload['mail_mode'] : 'full';

        if ($mailMode === 'full' && (!$dbPass || !$hostname)) {
            return ['ok' => false, 'error' => 'Missing db_pass or mail_hostname'];
        }
        if ($mailMode === 'satellite' && !$hostname) {
            return ['ok' => false, 'error' => 'Missing mail_hostname'];
        }
        if ($mailMode === 'relay' && (!$hostname || empty($payload['wireguard_ip']))) {
            return ['ok' => false, 'error' => 'Missing mail_hostname or wireguard_ip'];
        }

        // Verify setup token (one-time, generated by master)
        $expectedToken = Settings::get('mail_setup_token', '');
        $receivedToken = $payload['setup_token'] ?? '';
        if (!$expectedToken || !hash_equals($expectedToken, $receivedToken)) {
            return ['ok' => false, 'error' => 'Invalid or missing setup_token. Generate one from the master panel first.'];
        }

        // Invalidate the one-time token immediately
        Settings::set('mail_setup_token', '');

        // Check if setup is already running
        $existingTaskId = Settings::get('mail_setup_task_id', '');
        if ($existingTaskId) {
            $progressFile = self::setupProgressFile($existingTaskId);
            if (file_exists($progressFile)) {
                $progress = json_decode(file_get_contents($progressFile), true);
                if (($progress['status'] ?? '') === 'running') {
                    return ['ok' => false, 'error' => 'Setup already in progress', 'task_id' => $existingTaskId];
                }
            }
        }

        // Generate task ID
        $taskId = 'mail-setup-' . $mailMode . '-' . time() . '-' . bin2hex(random_bytes(4));
        Settings::set('mail_setup_task_id', $taskId);

        // Write initial progress
        $progressFile = self::setupProgressFile($taskId);
        file_put_contents($progressFile, json_encode([
            'status'      => 'starting',
            'step'        => 0,
            'total_steps' => 9,
            'message'     => 'Iniciando instalacion...',
            'updated_at'  => date('Y-m-d H:i:s'),
        ]));

        // Launch background process
        $payloadB64 = base64_encode(json_encode($payload));
        $cmd = sprintf(
            'nohup /usr/bin/php %s %s %s > /dev/null 2>&1 &',
            escapeshellarg(dirname(__DIR__, 2) . '/bin/mail-setup-run.php'),
            escapeshellarg($taskId),
            escapeshellarg($payloadB64)
        );
        shell_exec($cmd);

        return [
            'ok'      => true,
            'async'   => true,
            'task_id' => $taskId,
            'message' => 'Mail setup started in background. Poll mail_setup_status for progress.',
        ];
    }

    /**
     * Return current setup progress (called from master via polling).
     *
     * Detects stale/dead processes:
     * - If status is 'running' but the PID is no longer alive → mark as 'failed' (process died)
     * - If status is 'running' but updated_at is >10 min old → mark as 'stale' (hung process)
     */
    public static function nodeSetupStatus(array $payload): array
    {
        $taskId = $payload['task_id'] ?? '';
        if (!$taskId) {
            return ['ok' => false, 'error' => 'Missing task_id'];
        }

        $progressFile = self::setupProgressFile($taskId);
        if (!file_exists($progressFile)) {
            return ['ok' => false, 'error' => 'Task not found'];
        }

        $progress = json_decode(file_get_contents($progressFile), true);
        if (!$progress) {
            return ['ok' => false, 'error' => 'Corrupt progress file'];
        }

        // Dead process detection
        if (($progress['status'] ?? '') === 'running') {
            $pid = $progress['pid'] ?? 0;
            $updatedAt = $progress['updated_at'] ?? '';

            // Check 1: PID no longer alive (killed, OOM, crash)
            if ($pid > 0 && !file_exists("/proc/{$pid}")) {
                $progress['status'] = 'failed';
                $progress['errors'][] = [
                    'step'    => $progress['current'] ?? 'unknown',
                    'command' => 'process_died',
                    'exit'    => -1,
                    'output'  => "Background process (PID {$pid}) is no longer running. Likely killed by OOM or crash. Check dmesg and the setup log file.",
                ];
                $progress['failed_at'] = date('Y-m-d H:i:s');
                file_put_contents($progressFile, json_encode($progress, JSON_PRETTY_PRINT));
            }
            // Check 2: Progress not updated in >10 minutes (hung process)
            elseif ($updatedAt && (time() - strtotime($updatedAt)) > 600) {
                $staleSince = round((time() - strtotime($updatedAt)) / 60);
                $progress['status'] = 'stale';
                $progress['errors'][] = [
                    'step'    => $progress['current'] ?? 'unknown',
                    'command' => 'process_stale',
                    'exit'    => -2,
                    'output'  => "No progress update in {$staleSince} minutes. Process may be hung at step: {$progress['current']}. PID: {$pid}.",
                ];
                $progress['stale_at'] = date('Y-m-d H:i:s');
                file_put_contents($progressFile, json_encode($progress, JSON_PRETTY_PRINT));
            }
        }

        // Include log file path for troubleshooting
        $safeTaskId = preg_replace('/[^a-zA-Z0-9_-]/', '', $taskId);
        $logFile = dirname(__DIR__, 2) . '/storage/logs/mail-setup-' . $safeTaskId . '.log';
        $progress['log_available'] = file_exists($logFile);

        // Include last 30 lines of log for quick debugging
        if ($progress['log_available'] && in_array($progress['status'] ?? '', ['failed', 'stale', 'completed_with_errors'])) {
            $logContent = file_get_contents($logFile);
            $logLines = explode("\n", $logContent);
            $progress['log_tail'] = implode("\n", array_slice($logLines, -30));
        }

        return ['ok' => true, 'progress' => $progress];
    }

    /**
     * Generate a one-time setup token on this node.
     * Called via cluster API before starting mail_setup_node.
     */
    public static function nodeGenerateSetupToken(array $payload): array
    {
        $token = bin2hex(random_bytes(32));
        Settings::set('mail_setup_token', $token);
        return ['ok' => true, 'setup_token' => $token];
    }

    private static function setupProgressFile(string $taskId): string
    {
        return dirname(__DIR__, 2) . '/storage/mail-setup-' . preg_replace('/[^a-zA-Z0-9_-]/', '', $taskId) . '.json';
    }

    /** Devuelve true si ha cambiado alguna de las dos tablas. */
    private static function updateDkimSigningTable(string $domain, string $selector): bool
    {
        $changed = false;
        // Sustituye las líneas de ESTE dominio (exactas: no las de otro dominio que lo
        // contenga) por las del selector actual. Antes solo añadía si el dominio no
        // estaba, así que un cambio de selector nunca llegaba a OpenDKIM.
        $tables = [
            '/etc/opendkim/signing.table' => [
                "*@{$domain} {$selector}._domainkey.{$domain}",
                static fn(string $l) => (bool)preg_match('/^\*@' . preg_quote($domain, '/') . '\s/', $l),
            ],
            '/etc/opendkim/key.table' => [
                "{$selector}._domainkey.{$domain} {$domain}:{$selector}:/etc/opendkim/keys/{$domain}/{$selector}.private",
                static fn(string $l) => (bool)preg_match('/^[^\s]+\._domainkey\.' . preg_quote($domain, '/') . '\s/', $l),
            ],
        ];
        foreach ($tables as $file => [$line, $isOurs]) {
            $lines = is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES) ?: []) : [];
            $kept = array_values(array_filter($lines, static fn($l) => trim($l) !== '' && !$isOurs($l)));
            $new = array_merge($kept, [$line]);
            if ($new !== array_values(array_filter($lines, static fn($l) => trim($l) !== ''))) {
                file_put_contents($file, implode("\n", $new) . "\n");
                $changed = true;
            }
        }
        return $changed;
    }

    private static function removeDkimSigningTable(string $domain): void
    {
        foreach (['/etc/opendkim/signing.table', '/etc/opendkim/key.table'] as $file) {
            if (!is_file($file)) continue;
            $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            $filtered = array_filter($lines, fn($line) => !str_contains($line, $domain));
            file_put_contents($file, implode("\n", $filtered) . "\n");
        }
    }

    // ═══════════════════════════════════════════════════════════
    // ─── DB Password Rotation ────────────────────────────────
    // ═══════════════════════════════════════════════════════════

    /**
     * Propagate a new musedock_mail password to all active mail nodes.
     * Called from master after ALTER USER on master PG.
     */
    public static function rotateDbPassword(string $newPassword): array
    {
        $nodes = self::getMailNodes();
        $dbPort = \MuseDockPanel\Env::int('DB_PORT', 5433);
        $results = [];

        // Update local mail config files if local mail is configured
        if (Settings::get('mail_local_configured', '') === '1') {
            $localResult = self::nodeRotateDbPassword([
                'db_pass' => $newPassword,
                'db_port' => (string)$dbPort,
                'db_name' => 'musedock_panel',
                'db_user' => 'musedock_mail',
            ]);
            $results[] = ['node' => 'Local (este servidor)', 'ok' => $localResult['ok'] ?? false, 'error' => $localResult['error'] ?? ''];
        }

        foreach ($nodes as $node) {
            if (($node['status'] ?? '') !== 'online') {
                $results[] = ['node' => $node['name'], 'ok' => false, 'error' => 'Nodo no online, omitido'];
                continue;
            }

            $token = \MuseDockPanel\Services\ReplicationService::decryptPassword($node['auth_token'] ?? '');
            try {
                $result = ClusterService::callNodeDirect($node['api_url'], $token, 'POST', 'api/cluster/action', [
                    'action'  => 'mail_rotate_db_password',
                    'payload' => [
                        'db_pass' => $newPassword,
                        'db_port' => (string)$dbPort,
                        'db_name' => 'musedock_panel',
                        'db_user' => 'musedock_mail',
                    ],
                ], 30, [
                    'metadata' => $node['metadata'] ?? null,
                ]);
                $results[] = ['node' => $node['name'], 'ok' => $result['data']['ok'] ?? false, 'error' => $result['error'] ?? ''];
            } catch (\Exception $e) {
                $results[] = ['node' => $node['name'], 'ok' => false, 'error' => $e->getMessage()];
            }
        }

        return $results;
    }

    /**
     * Update DB password in Postfix/Dovecot config files and restart services.
     * Runs ON THE NODE when receiving mail_rotate_db_password action.
     */
    public static function nodeRotateDbPassword(array $payload): array
    {
        $newPass = $payload['db_pass'] ?? '';
        if (!$newPass) {
            return ['ok' => false, 'error' => 'Missing db_pass'];
        }

        $updated = [];

        // Update Postfix SQL lookup files (password = line)
        $postfixFiles = [
            '/etc/postfix/pgsql-virtual-domains.cf',
            '/etc/postfix/pgsql-virtual-mailboxes.cf',
            '/etc/postfix/pgsql-virtual-aliases.cf',
        ];
        foreach ($postfixFiles as $file) {
            if (!is_file($file)) continue;
            $content = file_get_contents($file);
            $newContent = preg_replace('/^password\s*=\s*.*$/m', 'password = ' . $newPass, $content);
            file_put_contents($file, $newContent);
            $updated[] = basename($file);
        }

        // Update Dovecot SQL config (password= inside connect line)
        $dovecotSql = '/etc/dovecot/dovecot-sql.conf';
        if (is_file($dovecotSql)) {
            $content = file_get_contents($dovecotSql);
            $newContent = preg_replace('/password=\S+/', 'password=' . $newPass, $content);
            file_put_contents($dovecotSql, $newContent);
            $updated[] = 'dovecot-sql.conf';
        }

        // Restart services
        $services = [];
        foreach (['postfix', 'dovecot'] as $svc) {
            exec("systemctl restart {$svc} 2>&1", $out, $code);
            exec("systemctl is-active {$svc} 2>&1", $statusOut, $statusCode);
            $services[$svc] = $statusCode === 0 ? 'active' : 'failed';
        }

        $allActive = !in_array('failed', $services);

        return [
            'ok'       => $allActive,
            'updated'  => $updated,
            'services' => $services,
        ];
    }

    /**
     * Consolidated state of "mail backup replica" for a SLAVE node's own UI.
     *
     * In backup-replica mode the master keeps serving mailboxes; this slave keeps
     * a live copy (Dovecot dsync) so it can take over on failover. The slave's UI
     * needs three things to guide the operator through setup:
     *   - are the mail services installed here yet? (postfix + dovecot)
     *   - is dsync replication configured with the master?
     *   - what is the master's IP/hostname (the partner to replicate from)?
     *
     * Read-only. Safe to call on every /mail render for a slave.
     */
    public static function slaveMailReplicaStatus(): array
    {
        // Services installed locally on this slave?
        $svc = [];
        foreach (['postfix', 'dovecot'] as $s) {
            exec("systemctl is-active {$s} 2>/dev/null", $o, $c);
            // "installed" is broader than "active": a freshly-installed but stopped
            // unit still counts as present. `is-active` returns 'inactive'/'failed'
            // for an installed-but-down unit and errors for a truly-absent one.
            $state = trim(implode('', $o));
            $svc[$s] = [
                'installed' => ($state !== '' && $state !== 'unknown') || is_dir("/etc/{$s}"),
                'active'    => $state === 'active',
            ];
            $o = [];
        }
        $servicesInstalled = $svc['postfix']['installed'] && $svc['dovecot']['installed'];
        $servicesActive    = $svc['postfix']['active'] && $svc['dovecot']['active'];

        // dsync configured? (the drop-in written by MailReplicationService)
        $dsyncConfigured = is_file(MailReplicationService::DROPIN) || is_file(MailReplicationService::LEGACY_DROPIN);
        $dsyncPartner = Settings::get('mail_replication_partner', '');

        // Who is the master (partner to replicate from)? La réplica va por la VPN: la
        // IP de la que llegan los latidos; cluster_master_ip puede ser la pública.
        $masterIp = Settings::get('cluster_master_heartbeat_ip', '') ?: Settings::get('cluster_master_ip', '');

        // Is an install running right now? (background task started by the master)
        $installing = false; $installProgress = null;
        $taskId = Settings::get('mail_setup_task_id', '');
        if ($taskId !== '' && !$servicesActive) {
            $prog = self::nodeSetupStatus(['task_id' => $taskId]);
            $status = $prog['status'] ?? ($prog['progress']['status'] ?? '');
            if (in_array($status, ['starting', 'running'], true)) {
                $installing = true;
                $installProgress = $prog['progress'] ?? $prog;
            }
        }

        $nextStep = $installing ? 'installing'
                  : (!$servicesInstalled ? 'install_services'
                  : (!$dsyncConfigured ? 'configure_dsync' : 'ready'));

        return [
            'services'           => $svc,
            'services_installed' => $servicesInstalled,
            'services_active'    => $servicesActive,
            'dsync_configured'   => $dsyncConfigured,
            'dsync_partner'      => $dsyncPartner,
            'master_ip'          => $masterIp,
            'installing'         => $installing,
            'install_progress'   => $installProgress,
            // The operator's next step, so the view can show one clear call to action.
            'next_step'          => $nextStep,
        ];
    }

    /**
     * MASTER-side: quick per-slave replica status for the Infra table, so each row
     * shows whether the node already has the replica (and the button reads
     * "Reinstalar" instead of "Instalar"). Best-effort + cached briefly; a slow or
     * down node must not block the page.
     *
     * Returns one of: 'unknown' | 'none' | 'installing' | 'services_only' | 'ready'.
     */
    public static function slaveReplicaStateFor(int $nodeId): string
    {
        // Read the value the heartbeat already stored in node metadata — instant,
        // never blocks the page, never fails on a slow/TLS-flaky node. It refreshes
        // every heartbeat (~30s). Returns 'unknown' until the first heartbeat with
        // the new field arrives (e.g. a node not yet updated to this version).
        try {
            $node = ClusterService::getNode($nodeId);
            if ($node) {
                $meta = json_decode((string)($node['metadata'] ?? '{}'), true) ?: [];
                $v = (string)($meta['mail_replica'] ?? '');
                if (in_array($v, ['ready', 'installing', 'services_only', 'none'], true)) {
                    return $v;
                }
            }
        } catch (\Throwable) {}
        return 'unknown';
    }

    /**
     * MASTER-side orchestrator: prepare a SLAVE node to be a mail backup replica.
     *
     * This is the ONLY correct place to set this up, because everything it needs
     * lives on the master: the musedock_mail password in clear, the pg_hba of the
     * master's DB, and the shared dsync secret. It runs on the master and drives
     * the slave over the existing (authenticated) master→slave cluster channel.
     *
     * Steps:
     *   1. Ensure the master's musedock_mail role + password (clear text in hand).
     *   2. Open the master's pg_hba so musedock_mail can connect from the slave's
     *      WG IP to musedock_panel (NORMAL connection, not replication) — fix C.
     *   3. Ensure a shared dsync secret (clear text) — fix D.
     *   4. Configure the master's OWN dsync side pointing at the slave, with that
     *      secret — fix D (both ends configured, same secret).
     *   5. Call the slave to (a) install mail services reading the master's DB with
     *      the clear password (fix A — no per-node-key decryption), and (b) set up
     *      its dsync side with the same shared secret.
     *
     * @param int $slaveNodeId  cluster_nodes.id of the slave
     */
    public static function prepareMailReplicaOnNode(int $slaveNodeId): array
    {
        $steps = [];
        $node = ClusterService::getNode($slaveNodeId);
        if (!$node) {
            return ['ok' => false, 'error' => "Nodo #{$slaveNodeId} no encontrado."];
        }
        // Resolve the slave's WireGuard IP from its api_url host.
        $slaveWgIp = parse_url((string)($node['api_url'] ?? ''), PHP_URL_HOST) ?: '';
        if (!filter_var($slaveWgIp, FILTER_VALIDATE_IP)) {
            return ['ok' => false, 'error' => "No se pudo determinar la IP WireGuard del nodo #{$slaveNodeId}."];
        }
        $masterWgIp = ReplicationService::detectWireguardIp();
        if (!filter_var($masterWgIp, FILTER_VALIDATE_IP)) {
            return ['ok' => false, 'error' => 'No se pudo determinar la IP WireGuard del master.'];
        }

        // 1) musedock_mail password on the master (clear text).
        $mailPass = self::ensureMasterMailPassword();
        if ($mailPass === '') {
            return ['ok' => false, 'error' => 'No se pudo obtener/crear la contraseña de correo del master.'];
        }
        $steps[] = ['name' => 'Password musedock_mail del master', 'ok' => true, 'output' => 'OK'];

        // 2) Open the master's pg_hba for musedock_mail from the slave WG /32.
        $hba = self::openMasterHbaForMailUser($slaveWgIp);
        $steps[] = ['name' => 'pg_hba master → musedock_mail desde slave', 'ok' => $hba['ok'], 'output' => $hba['output'] ?? ''];
        if (!$hba['ok']) {
            return ['ok' => false, 'steps' => $steps, 'error' => 'No se pudo abrir pg_hba del master: ' . ($hba['output'] ?? '')];
        }

        // 3) Shared dsync secret (clear text), reused on both ends.
        $secret = MailReplicationService::currentSecret();
        if ($secret === '') $secret = bin2hex(random_bytes(24));

        // 4) Configure the MASTER's own dsync side, pointing at the slave.
        $localDsync = MailReplicationService::configureNode($slaveWgIp, false, $secret);
        $steps[] = ['name' => 'dsync lado master → slave', 'ok' => !empty($localDsync['ok']), 'output' => $localDsync['error'] ?? 'OK'];
        if (empty($localDsync['ok'])) {
            return ['ok' => false, 'steps' => $steps, 'error' => 'No se pudo configurar dsync en el master: ' . ($localDsync['error'] ?? '')];
        }

        // 5) Drive the slave over the cluster channel: install services reading the
        //    master DB (clear password), then set up its dsync side with the secret.
        $installRes = ClusterService::callNode($slaveNodeId, 'POST', 'api/cluster/action', [
            'action'  => 'mail_setup_backup_replica',
            'payload' => [
                'master_db_host' => $masterWgIp,
                'master_db_pass' => $mailPass,       // clear, over TLS+token channel
                'mail_hostname'  => (string)($node['mail_hostname'] ?? Settings::get('mail_hostname', '')),
                'dsync_secret'   => $secret,
                'dsync_partner'  => $masterWgIp,
            ],
        ]);
        // Two levels of success: (1) the HTTP call reached the slave (transport ok)
        // and (2) the slave's handler itself succeeded (remote ok). callNode wraps
        // the remote return in 'result'/'data'; a transport-ok call can still carry
        // a remote failure. Check BOTH so we never enqueue finalize on a silent fail.
        $remote = $installRes['result'] ?? $installRes['data'] ?? [];
        $transportOk = !empty($installRes['ok']);
        $remoteOk    = !empty($remote['ok']) || !empty($remote['install']['task_id']) || !empty($remote['task_id']);
        $steps[] = ['name' => 'Instalar réplica en el slave', 'ok' => $transportOk && $remoteOk,
            'output' => (!$transportOk ? ($installRes['error'] ?? 'sin conexión con el nodo')
                       : (!$remoteOk ? ($remote['error'] ?? 'el nodo rechazó la instalación') : 'OK'))];
        if (!$transportOk) {
            return ['ok' => false, 'steps' => $steps, 'error' => 'No se pudo contactar con el nodo slave: ' . ($installRes['error'] ?? 'error de red/TLS')];
        }
        if (!$remoteOk) {
            return ['ok' => false, 'steps' => $steps, 'error' => 'El nodo rechazó la instalación: ' . ($remote['error'] ?? 'error remoto')];
        }

        // Surface the slave's background install task_id so the UI can poll its
        // progress via /settings/cluster/mail-setup-progress?node_id=..&task_id=..
        $taskId = $remote['install']['task_id']
               ?? $remote['task_id']
               ?? '';
        if ($taskId !== '') {
            // Master-side timer for the progress endpoint + the node the UI polls.
            Settings::set('mail_setup_started_at', date('Y-m-d H:i:s'));
            Settings::set('mail_setup_node_id', (string)$slaveNodeId);
            Settings::set('mail_setup_task_id', $taskId);
        }

        // 6) Finalize (dsync + initial sync) must wait until the slave's background
        //    install finishes. Enqueue it so the cluster worker retries until the
        //    slave reports Dovecot ready — avoids the install/dsync race (H4) and
        //    guarantees the initial mailbox sync happens (H2). The job is idempotent
        //    (finalizeBackupReplica no-ops once mail_replica_pending is cleared).
        // High max_attempts: the worker runs ~every minute, so 40 attempts covers a
        // ~40-min install window. Each failed attempt while Dovecot installs simply
        // reschedules; once ready, finalize succeeds and stops.
        ClusterService::enqueue($slaveNodeId, 'mail_finalize_backup_replica', [
            'partner_ip' => $masterWgIp,
        ], 5, 40);
        $steps[] = ['name' => 'Programar dsync + sync inicial', 'ok' => true, 'output' => 'encolado (reintenta hasta que la instalación termine)'];

        // Mark the node as a mail node so future domain/mailbox ops replicate to it,
        // and push ALL existing domains/mailboxes so its local DB starts in sync.
        self::markNodeAsMail($slaveNodeId);
        $resync = self::resyncMailToNode($slaveNodeId);
        $steps[] = ['name' => 'Sincronizar buzones existentes', 'ok' => true,
            'output' => "{$resync['domains']} dominios, {$resync['mailboxes']} buzones encolados"];

        LogService::log('mail.replica_prepare', (string)$slaveNodeId,
            "Réplica de correo preparada en nodo #{$slaveNodeId} ({$slaveWgIp}); finalización encolada.");
        return [
            'ok'       => true,
            'steps'    => $steps,
            'slave_ip' => $slaveWgIp,
            'node_id'  => $slaveNodeId,
            'task_id'  => $taskId,   // for progress polling
        ];
    }

    /**
     * SLAVE-side handler (invoked by the master orchestrator over the cluster
     * channel): install mail services reading the MASTER's DB, then set up the
     * dsync side with the shared secret. All secrets come in the payload over the
     * authenticated TLS+token channel — never decrypted from local settings.
     */
    public static function nodeSetupBackupReplica(array $payload): array
    {
        $masterDbHost = (string)($payload['master_db_host'] ?? '');
        $masterDbPass = (string)($payload['master_db_pass'] ?? '');
        $hostname     = (string)($payload['mail_hostname'] ?? Settings::get('mail_hostname', ''));
        $dsyncSecret  = (string)($payload['dsync_secret'] ?? '');
        $dsyncPartner = (string)($payload['dsync_partner'] ?? $masterDbHost);

        if (!filter_var($masterDbHost, FILTER_VALIDATE_IP)) {
            return ['ok' => false, 'error' => 'master_db_host no válido'];
        }
        if ($masterDbPass === '') {
            return ['ok' => false, 'error' => 'Falta master_db_pass (lo envía la orquestación del master).'];
        }
        if ($hostname === '') {
            return ['ok' => false, 'error' => 'Falta mail_hostname para este nodo.'];
        }

        // A one-time setup token is required by nodeSetupMail; generate one locally
        // (this call is already authenticated at the cluster layer).
        $token = self::nodeGenerateSetupToken([])['setup_token'] ?? '';

        // Install mail services on THIS node reading its OWN LOCAL DB (127.0.0.1).
        // This is the key of the backup-replica model: the node's Postfix/Dovecot
        // read domains/mailboxes from its LOCAL musedock_panel (replicated by the
        // mail-op sync), so it keeps working when the master is DOWN. It must NOT
        // depend on reading the master's DB over WireGuard. A local musedock_mail
        // role + password is ensured here first.
        $localMailPass = self::ensureLocalMailRole();
        $install = self::nodeSetupMail([
            'db_host'       => '127.0.0.1',
            'db_port'       => (string)\MuseDockPanel\Env::int('DB_PORT', 5433),
            'db_name'       => \MuseDockPanel\Env::get('DB_NAME', 'musedock_panel'),
            'db_user'       => 'musedock_mail',
            'db_pass'       => $localMailPass,
            'mail_hostname' => $hostname,
            'mail_mode'     => 'full',
            'setup_token'   => $token,
        ]);
        if (empty($install['ok']) && empty($install['task_id'])) {
            return ['ok' => false, 'error' => 'Instalación de servicios de correo falló: ' . ($install['error'] ?? '')];
        }

        // Stash the dsync params so the SECOND phase (finalizeBackupReplica) can
        // configure dsync + initial sync once Dovecot is actually installed. We do
        // NOT configure dsync now because the installer is still running in the
        // background and configureNode would abort (no /etc/dovecot yet) — H4 race.
        Settings::set('mail_db_source', 'local');
        Settings::set('mail_replica_pending', '1');
        Settings::set('mail_replica_dsync_partner', $dsyncPartner);
        // Secret stored encrypted, consistent with how the shared secret is kept.
        Settings::set('mail_replica_dsync_secret_enc', ReplicationService::encryptPassword($dsyncSecret));

        return [
            'ok'      => true,
            'install' => $install,
            'phase'   => 'installing',
            'note'    => 'Servicios en instalación (background). El master finalizará dsync + sync inicial al terminar.',
        ];
    }

    /**
     * SLAVE-side phase 2 (invoked by the master once services are installed):
     * configure this node's dsync side and pull the initial sync of existing
     * mailboxes from the master. Idempotent; only acts if a replica was pending.
     */
    public static function finalizeBackupReplica(array $payload = []): array
    {
        if (Settings::get('mail_replica_pending', '') !== '1') {
            return ['ok' => true, 'skipped' => true, 'note' => 'No hay réplica pendiente de finalizar.'];
        }
        // Dovecot may still be installing in the background (takes minutes). If it
        // isn't ready, return a failure so the queue RETRIES — the finalize job is
        // enqueued with a high max_attempts (see prepareMailReplicaOnNode) so it
        // keeps retrying across the install window instead of giving up after 3.
        $dovecotReady = is_dir('/etc/dovecot')
            && trim((string)shell_exec('command -v dovecot 2>/dev/null')) !== '';
        if (!$dovecotReady) {
            return ['ok' => false, 'error' => 'Dovecot aún no está instalado; reintentando…', 'retryable' => true];
        }
        $partner = Settings::get('mail_replica_dsync_partner', '');
        $secret  = ReplicationService::decryptPassword(Settings::get('mail_replica_dsync_secret_enc', ''));
        if (!filter_var($partner, FILTER_VALIDATE_IP) || $secret === '') {
            return ['ok' => false, 'error' => 'Parámetros de dsync no disponibles para finalizar.'];
        }

        // Configure this node's dsync side with the shared secret.
        $dsync = MailReplicationService::configureNode($partner, false, $secret);
        if (empty($dsync['ok'])) {
            return ['ok' => false, 'error' => 'No se pudo configurar dsync: ' . ($dsync['error'] ?? '')];
        }

        // Pull the initial sync of EXISTING mailboxes from the master (H2 fix):
        // without this, the slave would only replicate mail delivered AFTER setup.
        $sync = MailReplicationService::initialSync($partner);

        Settings::set('mail_replica_pending', '0');
        LogService::log('mail.replica_finalize', $partner, 'dsync + sync inicial completados en el slave.');
        return ['ok' => true, 'dsync' => $dsync, 'initial_sync' => $sync];
    }

    /** Master's musedock_mail password in clear (create/store encrypted if missing). */
    /**
     * NODE-side: ensure a LOCAL musedock_mail role exists in this node's own panel
     * DB, with SELECT on the mail tables, and return its password. Used so a replica
     * slave's Postfix/Dovecot read from 127.0.0.1 (its own copy), independent of the
     * master. Reuses the same idempotent create/grant as the master path.
     */
    public static function ensureLocalMailRole(): string
    {
        return self::ensureMasterMailPassword();
    }

    private static function ensureMasterMailPassword(): string
    {
        $enc = Settings::get('mail_db_password_enc', '');
        if ($enc !== '') {
            $dec = ReplicationService::decryptPassword($enc);
            if ($dec !== '') return $dec;
        }
        // Not set yet (mail not installed on master) — generate, store, and ensure
        // the role exists with it.
        $pass = bin2hex(random_bytes(20));
        Settings::set('mail_db_password_enc', ReplicationService::encryptPassword($pass));
        $escaped = str_replace("'", "''", $pass);
        $port = (int)\MuseDockPanel\Env::get('DB_PORT', '5433');
        $db   = \MuseDockPanel\Env::get('DB_NAME', 'musedock_panel');
        $sql = "DO \$\$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname='musedock_mail') THEN "
             . "CREATE ROLE musedock_mail WITH LOGIN PASSWORD '{$escaped}'; "
             . "ELSE ALTER ROLE musedock_mail WITH LOGIN PASSWORD '{$escaped}'; END IF; END \$\$;";
        // SQL con la contraseña por stdin: no debe verse en la línea de comandos (ps)
        DatabaseService::runWithStdin('sudo -u postgres psql -p ' . $port . ' -d ' . escapeshellarg($db)
            . ' -v ON_ERROR_STOP=1 2>&1', $sql . "\n");
        foreach ([
            "GRANT CONNECT ON DATABASE {$db} TO musedock_mail",
            'GRANT USAGE ON SCHEMA public TO musedock_mail',
            'GRANT SELECT ON mail_domains, mail_accounts, mail_aliases TO musedock_mail',
        ] as $g) {
            shell_exec('sudo -u postgres psql -p ' . $port . ' -d ' . escapeshellarg($db)
                . ' -c ' . escapeshellarg($g) . ' 2>&1');
        }
        return $pass;
    }

    /**
     * Add a pg_hba line letting musedock_mail connect from the slave's WG /32 to
     * the panel DB (a NORMAL connection — NOT replication, which G1 already covers).
     * Idempotent + reload only the panel cluster.
     */
    private static function openMasterHbaForMailUser(string $slaveWgIp): array
    {
        if (!filter_var($slaveWgIp, FILTER_VALIDATE_IP)) {
            return ['ok' => false, 'output' => 'IP de slave no válida'];
        }
        $cluster = PgClusterService::getPanelCluster();
        if (!$cluster || empty($cluster['hba_file'])) {
            return ['ok' => false, 'output' => 'No se pudo resolver el pg_hba del clúster panel'];
        }
        $db   = \MuseDockPanel\Env::get('DB_NAME', 'musedock_panel');
        $line = "host    {$db}    musedock_mail    {$slaveWgIp}/32    scram-sha-256";
        $hba  = (string)@file_get_contents($cluster['hba_file']);
        if (!str_contains($hba, $line)) {
            ReplicationService::backupFile($cluster['hba_file']);
            if (@file_put_contents($cluster['hba_file'], rtrim($hba) . "\n{$line}\n") === false) {
                return ['ok' => false, 'output' => 'No se pudo escribir pg_hba'];
            }
        }
        shell_exec('pg_ctlcluster ' . escapeshellarg($cluster['version']) . ' '
            . escapeshellarg($cluster['cluster']) . ' reload 2>&1');

        // Open the panel DB port (5433) in the master's firewall ONLY to the slave's
        // WG /32. G1 opened listen_addresses + pg_hba but NOT the firewall, so the
        // slave's connection was dropped at the packet level (the installer hangs on
        // "verify PostgreSQL connectivity", step 1/10). Scope it to the slave; never
        // expose 5433 to the public interface.
        $port = (int)$cluster['port'];
        $safeSlave = escapeshellarg($slaveWgIp);
        shell_exec('iptables -C INPUT -p tcp -s ' . $safeSlave . ' --dport ' . $port
            . ' -j ACCEPT 2>/dev/null || iptables -A INPUT -p tcp -s ' . $safeSlave
            . ' --dport ' . $port . ' -j ACCEPT 2>/dev/null');

        return ['ok' => true, 'output' => $line . " + firewall 5433←{$slaveWgIp}"];
    }

    /**
     * Check if mail stack is configured on this node.
     * Runs ON THE NODE — checks for mail_node_configured setting and key config files.
     */
    public static function nodeCheckConfigured(): array
    {
        $configured = Settings::get('mail_node_configured', '') === '1';
        $mode = self::getCurrentMailMode();

        if ($mode === 'external') {
            return [
                'ok' => true,
                'configured' => Settings::get('mail_smtp_host', '') !== '',
                'details' => [
                    'mode' => 'external',
                    'smtp_host' => Settings::get('mail_smtp_host', '') !== '',
                ],
            ];
        }

        if ($mode === 'satellite') {
            $hasPostfix = is_file('/etc/postfix/main.cf');
            $hasDkim = is_file('/etc/opendkim.conf');
            return [
                'ok' => true,
                'configured' => $configured && $hasPostfix && $hasDkim,
                'details' => [
                    'mode' => 'satellite',
                    'setting' => $configured,
                    'postfix' => $hasPostfix,
                    'opendkim' => $hasDkim,
                ],
            ];
        }

        if ($mode === 'relay') {
            $hasPostfix = is_file('/etc/postfix/main.cf');
            $hasDkim = is_file('/etc/opendkim/key.table') && is_file('/etc/opendkim/signing.table');
            $hasSasl = is_file('/etc/sasldb2') || trim((string)shell_exec('command -v saslpasswd2 2>/dev/null')) !== '';
            return [
                'ok' => true,
                'configured' => $configured && $hasPostfix && $hasDkim && $hasSasl,
                'details' => [
                    'mode' => 'relay',
                    'setting' => $configured,
                    'postfix' => $hasPostfix,
                    'opendkim_multi_domain' => $hasDkim,
                    'sasl' => $hasSasl,
                ],
            ];
        }

        // Full mode: verify key config files exist
        $hasPostfix  = is_file('/etc/postfix/pgsql-virtual-domains.cf');
        $hasDovecot  = is_file('/etc/dovecot/dovecot-sql.conf');

        return [
            'ok'         => true,
            'configured' => $configured && $hasPostfix && $hasDovecot,
            'details'    => [
                'mode' => 'full',
                'setting'  => $configured,
                'postfix'  => $hasPostfix,
                'dovecot'  => $hasDovecot,
            ],
        ];
    }

    // ═══════════════════════════════════════════════════════════
    // ─── Mail TLS certificate via Caddy (not certbot) ────────
    // ═══════════════════════════════════════════════════════════

    /**
     * Obtain the mail hostname's TLS certificate THROUGH CADDY instead of certbot.
     *
     * certbot --standalone needs to own port 80, which Caddy already binds on a
     * MuseDock master — so certbot fails ("Could not bind TCP port 80") and the
     * installer fell back to a self-signed cert (clients then warn on connect).
     *
     * Caddy already manages ACME for every hosting domain (HTTP-01 + DNS-01 via
     * Cloudflare), so the right move is to let Caddy issue this one too: register
     * the mail hostname as a Caddy route, wait for Caddy to obtain the cert, then
     * copy it where Postfix/Dovecot read it. No port conflict, auto-renewal comes
     * for free, and it reuses the panel's existing TLS policy.
     *
     * Returns ['ok'=>bool, 'cert'=>path, 'key'=>path, 'issuer'=>..., 'error'=>...].
     */
    /**
     * Ruta mínima del hostname de correo en Caddy, para que Caddy tenga y renueve
     * su certificado. Las rutas por API se pierden al reiniciar Caddy sin --resume,
     * así que el reparador de arranque (cli/repair-caddy-routes.php) la repone.
     * Idempotente: si ya está, no la vuelve a añadir (Caddy rechazaría el POST con
     * "duplicate ID").
     */
    public static function ensureMailCertRoute(string $hostname): array
    {
        $routeId = 'mail-cert-' . preg_replace('/[^a-z0-9]/', '', strtolower($hostname));
        if (self::caddyApiRequest('GET', '/id/' . $routeId)['ok']) {
            return ['ok' => true, 'added' => false];
        }
        $route = [
            '@id'   => $routeId,
            'match' => [['host' => [$hostname]]],
            'handle'=> [['handler' => 'static_response', 'status_code' => 200, 'body' => 'mail']],
        ];
        $add = self::caddyApiRequest('POST', '/config/apps/http/servers/srv0/routes', $route);
        if (!$add['ok']) {
            return ['ok' => false, 'error' => "Caddy no aceptó la ruta de {$hostname} (HTTP {$add['code']}): " . substr(trim($add['body']), 0, 200)];
        }
        return ['ok' => true, 'added' => true];
    }

    public static function ensureMailCertViaCaddy(string $hostname, int $waitSeconds = 60): array
    {
        $caddyApi = 'http://localhost:2019';

        // Is Caddy actually up?
        $ping = @file_get_contents($caddyApi . '/config/apps/http', false, stream_context_create(['http' => ['timeout' => 3]]));
        if ($ping === false) {
            return ['ok' => false, 'error' => 'Caddy no responde en su API; no se puede emitir el cert por Caddy.'];
        }

        // 1. Register a minimal route for the mail hostname so Caddy provisions a
        //    certificate for it (served content is irrelevant — a 200 is enough).
        $routeRes = self::ensureMailCertRoute($hostname);
        if (!$routeRes['ok']) {
            return $routeRes;
        }

        // Make sure the panel's TLS catch-all covers this host (idempotent).
        try {
            SystemService::ensureTlsCatchAllPolicy($caddyApi);
        } catch (\Throwable) {}

        // 2. Wait for Caddy to obtain the certificate.
        $found = self::findCaddyCert($hostname);
        for ($i = 0; $i < $waitSeconds && $found === null; $i++) {
            sleep(1);
            $found = self::findCaddyCert($hostname);
        }
        if ($found === null) {
            return ['ok' => false, 'error' => "Caddy no emitió el certificado de {$hostname} en {$waitSeconds}s "
                . "(posible rate-limit de Let's Encrypt o DNS-01 fallando). El correo sigue con el cert actual."];
        }

        // 3. Copy into a stable path Postfix/Dovecot read, so a Caddy storage
        //    reshuffle does not break mail. A cron keeps it fresh after renewals.
        $dir = '/etc/mail-certs';
        @mkdir($dir, 0755, true);
        // mail.crt/mail.key are the stable paths used by both legacy nodes and
        // current installations. Keep the hostname copies for compatibility,
        // but always configure and refresh the stable pair.
        if (!@copy($found['crt'], "{$dir}/mail.crt") || !@copy($found['key'], "{$dir}/mail.key")) {
            return ['ok' => false, 'error' => "No se pudo copiar el cert de Caddy a {$dir}."];
        }
        @chmod("{$dir}/mail.crt", 0644);
        @chmod("{$dir}/mail.key", 0600);
        @copy($found['crt'], "{$dir}/{$hostname}.crt");
        @copy($found['key'], "{$dir}/{$hostname}.key");
        @chmod("{$dir}/{$hostname}.crt", 0644);
        @chmod("{$dir}/{$hostname}.key", 0600);

        // 4. Install a small refresh cron so renewals propagate to mail.
        self::installMailCertRefreshCron($hostname, $found['crt'], $found['key']);

        $issuer = trim((string)shell_exec('openssl x509 -in ' . escapeshellarg("{$dir}/{$hostname}.crt") . ' -noout -issuer 2>/dev/null'));
        return [
            'ok'     => true,
            'cert'   => "{$dir}/mail.crt",
            'key'    => "{$dir}/mail.key",
            'issuer' => $issuer,
        ];
    }

    /**
     * Locate Caddy's on-disk cert/key that covers a hostname.
     *
     * Caddy often issues a WILDCARD (*.musedock.com) via DNS-01 rather than a
     * per-host cert, so there is no mail.musedock.com.crt file — the cert is
     * stored as wildcard_.musedock.com.crt. Match by the certificate's SAN
     * (exact host OR the wildcard for its parent domain), not by filename.
     */
    private static function findCaddyCert(string $hostname): ?array
    {
        $roots = [
            '/var/lib/caddy/.local/share/caddy/certificates',
            '/var/lib/caddy/.config/caddy/certificates',
            '/root/.local/share/caddy/certificates',
        ];
        // Wildcard that would cover this host, e.g. *.musedock.com for mail.musedock.com
        $parent = preg_replace('/^[^.]+\./', '', $hostname);
        $wildcard = '*.' . $parent;

        $files = [];
        foreach ($roots as $root) {
            if (!is_dir($root)) continue;
            $crts = shell_exec('find ' . escapeshellarg($root) . ' -type f -name "*.crt" 2>/dev/null');
            $files = array_merge($files, array_filter(preg_split('/\r?\n/', (string)$crts), 'strlen'));
        }
        return self::freshestCert($files, $hostname, $wildcard);
    }

    /**
     * De los certificados que cubren $hostname, el que caduca más tarde (nunca uno caducado).
     * Antes valía el primero que se encontraba: al pasar Caddy al comodín, el del propio
     * nombre se quedó en disco sin renovar y el correo de filemon seguía con él el día que
     * caducaba (2026-12-30), con el comodín válido al lado.
     */
    public static function freshestCert(array $files, string $hostname, string $wildcard): ?array
    {
        $best = null;
        $bestEnd = time();
        foreach ($files as $crt) {
            $key = preg_replace('/\.crt$/', '.key', (string)$crt);
            if (!is_file($crt) || $key === $crt || !is_file($key)) continue;
            $info = @openssl_x509_parse((string)@file_get_contents($crt));
            if (!is_array($info)) continue;
            $names = array_map('trim', explode(',', (string)($info['extensions']['subjectAltName'] ?? '')));
            if (!in_array("DNS:{$hostname}", $names, true) && !in_array("DNS:{$wildcard}", $names, true)) continue;
            $end = (int)($info['validTo_time_t'] ?? 0);
            if ($end > $bestEnd) {
                $best = ['crt' => $crt, 'key' => $key];
                $bestEnd = $end;
            }
        }
        return $best;
    }

    /** Cron that re-copies Caddy's cert to /etc/mail-certs after renewals + reloads mail. */
    private static function installMailCertRefreshCron(string $hostname, string $srcCrt, string $srcKey): void
    {
        @file_put_contents('/usr/local/bin/musedock-mail-cert-sync.sh', self::mailCertSyncScript($hostname));
        @chmod('/usr/local/bin/musedock-mail-cert-sync.sh', 0755);
        @file_put_contents('/etc/cron.d/musedock-mail-cert-sync',
            "# Sync mail TLS cert from Caddy (renewals) every 6h\n"
            . "17 */6 * * * root /usr/local/bin/musedock-mail-cert-sync.sh >/dev/null 2>&1\n");
        @chmod('/etc/cron.d/musedock-mail-cert-sync', 0644);
    }

    /** El script de copia: elige, igual que freshestCert(), el certificado que caduca más tarde. */
    public static function mailCertSyncScript(string $hostname, string $dir = '/etc/mail-certs', string $search = '/var/lib/caddy /root/.local'): string
    {
        // Match the cert by SAN (covers a wildcard *.parent), not by filename, so a
        // *.musedock.com cert is picked up for mail.musedock.com after each Caddy
        // renewal — same logic as findCaddyCert().
        $parent = preg_replace('/^[^.]+\./', '', $hostname);
        return "#!/usr/bin/env bash\n"
            . "# MuseDock — keep mail TLS cert in sync with Caddy's (auto-renewed) cert.\n"
            . "set -e\n"
            . "HOST=" . escapeshellarg($hostname) . "\n"
            . "WILD=" . escapeshellarg('DNS:*.' . $parent) . "\n"
            . "# El que caduca más tarde; uno caducado nunca.\n"
            . "CRT=\"\"; BEST=\$(date +%s)\n"
            . "for c in \$(find {$search} -type f -name '*.crt' 2>/dev/null); do\n"
            . "  [ -f \"\${c%.crt}.key\" ] || continue\n"
            . "  san=\$(openssl x509 -in \"\$c\" -noout -ext subjectAltName 2>/dev/null | tr ',' '\\n' | tr -d ' ') || true\n"
            . "  echo \"\$san\" | grep -qxF -e \"DNS:\$HOST\" -e \"\$WILD\" || continue\n"
            . "  end=\$(date -d \"\$(openssl x509 -in \"\$c\" -noout -enddate | cut -d= -f2)\" +%s 2>/dev/null) || continue\n"
            . "  if [ \"\$end\" -gt \"\$BEST\" ]; then CRT=\"\$c\"; BEST=\"\$end\"; fi\n"
            . "done\n"
            . "[ -z \"\$CRT\" ] && exit 0\n"
            . "KEY=\"\${CRT%.crt}.key\"\n"
            . "if ! cmp -s \"\$CRT\" {$dir}/mail.crt 2>/dev/null; then\n"
            . "  cp \"\$CRT\" {$dir}/mail.crt; cp \"\$KEY\" {$dir}/mail.key\n"
            . "  cp \"\$CRT\" {$dir}/{$hostname}.crt; cp \"\$KEY\" {$dir}/{$hostname}.key\n"
            . "  chmod 644 {$dir}/mail.crt {$dir}/{$hostname}.crt; chmod 600 {$dir}/mail.key {$dir}/{$hostname}.key\n"
            . "  systemctl reload postfix dovecot 2>/dev/null || true\n"
            . "fi\n";
    }

    /**
     * Marcas de «correo local» que le faltan a un nodo que se montó como réplica de correo.
     * El instalador de réplicas solo pone mail_node_configured; sin las otras, al tomar el
     * mando el panel decía «instalación local incompleta» y no aplicaba en este servidor los
     * dominios nuevos (filemon, 2026-12-30). Vacío = no hay nada que poner.
     */
    public static function missingLocalMailFlags(array $s, string $mode, bool $installed): array
    {
        $host = trim((string)($s['mail_local_hostname'] ?? '')) ?: trim((string)($s['mail_hostname'] ?? ''));
        if ($mode !== 'full' || !$installed || $host === '' || ($s['mail_node_configured'] ?? '') !== '1'
            || ($s['mail_local_configured'] ?? '') === '1') {
            return [];
        }
        return ['mail_local_configured' => '1', 'mail_local_enabled' => '1', 'mail_enabled' => '1', 'mail_local_hostname' => $host];
    }

    /** Al tomar el mando: pone esas marcas. No toca ningún servicio. */
    public static function adoptLocalMail(): array
    {
        $s = [];
        foreach (['mail_local_hostname', 'mail_hostname', 'mail_node_configured', 'mail_local_configured'] as $k) {
            $s[$k] = Settings::get($k, '');
        }
        $flags = self::missingLocalMailFlags($s, self::getCurrentMailMode(),
            is_file('/etc/postfix/main.cf') && is_file('/etc/dovecot/dovecot.conf'));
        foreach ($flags as $k => $v) {
            Settings::set($k, $v);
        }
        if ($flags) {
            LogService::log('mail.adopt_local', 'local', "Correo local marcado como configurado ({$flags['mail_local_hostname']})");
        }
        return $flags;
    }

    /** Minimal Caddy admin API request helper. */
    private static function caddyApiRequest(string $method, string $path, ?array $body = null): array
    {
        $ch = curl_init('http://localhost:2019' . $path);
        $opts = [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = json_encode($body);
        }
        curl_setopt_array($ch, $opts);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['ok' => $code >= 200 && $code < 300, 'code' => $code, 'body' => (string)$resp];
    }

    /**
     * TLS certificate status for the mail hostname, for the UI badge.
     * Returns ['state' => valid|selfsigned|expiring|expired|missing, 'label',
     *          'class', 'issuer', 'expires', 'days_left'].
     */
    public static function certStatus(?string $hostname = null): array
    {
        $hostname = $hostname ?: (string)Settings::get('mail_hostname', '');

        // Prefer the cert Postfix is actually configured to use.
        $crt = trim((string)shell_exec("postconf -h smtpd_tls_cert_file 2>/dev/null"));
        if ($crt === '' || !is_file($crt)) {
            foreach (['/etc/mail-certs/mail.crt', "/etc/mail-certs/{$hostname}.crt",
                      "/etc/letsencrypt/live/{$hostname}/fullchain.pem"] as $c) {
                if ($c !== '' && is_file($c)) { $crt = $c; break; }
            }
        }
        if ($crt === '' || !is_file($crt)) {
            return ['state' => 'missing', 'label' => 'Sin certificado', 'class' => 'secondary',
                    'issuer' => '', 'expires' => '', 'days_left' => null];
        }

        $issuer  = trim((string)shell_exec('openssl x509 -in ' . escapeshellarg($crt) . ' -noout -issuer 2>/dev/null'));
        $enddate = trim((string)shell_exec('openssl x509 -in ' . escapeshellarg($crt) . ' -noout -enddate 2>/dev/null'));
        $expires = str_replace('notAfter=', '', $enddate);
        $ts = $expires !== '' ? strtotime($expires) : 0;
        $daysLeft = $ts ? (int)floor(($ts - time()) / 86400) : null;

        $selfSigned = $hostname !== '' && (stripos($issuer, "CN = {$hostname}") !== false
                    || stripos($issuer, "CN={$hostname}") !== false);

        if ($selfSigned) {
            return ['state' => 'selfsigned', 'label' => 'Auto-firmado (los clientes avisarán)',
                    'class' => 'warning', 'issuer' => $issuer, 'expires' => $expires, 'days_left' => $daysLeft];
        }
        if ($daysLeft !== null && $daysLeft < 0) {
            return ['state' => 'expired', 'label' => 'Certificado CADUCADO', 'class' => 'danger',
                    'issuer' => $issuer, 'expires' => $expires, 'days_left' => $daysLeft];
        }
        if ($daysLeft !== null && $daysLeft <= 10) {
            return ['state' => 'expiring', 'label' => "Caduca en {$daysLeft} días", 'class' => 'warning',
                    'issuer' => $issuer, 'expires' => $expires, 'days_left' => $daysLeft];
        }
        return ['state' => 'valid', 'label' => 'Certificado válido', 'class' => 'success',
                'issuer' => $issuer, 'expires' => $expires, 'days_left' => $daysLeft];
    }
}
