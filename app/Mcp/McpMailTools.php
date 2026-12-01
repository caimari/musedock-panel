<?php
namespace MuseDockPanel\Mcp;

use MuseDockPanel\Services\ClusterService;
use MuseDockPanel\Services\CloudflareService;
use MuseDockPanel\Services\LogService;
use MuseDockPanel\Services\MailPolicyService;
use MuseDockPanel\Services\MailService;
use MuseDockPanel\Services\ReplicationService;
use MuseDockPanel\Settings;

/**
 * Herramientas MCP de CORREO (fase 1b): crear dominio, publicar su DNS en
 * Cloudflare, crear buzones y alias, y verificar.
 *
 * Reglas de seguridad (las aplica también McpTools::call):
 *  - Las de escritura exigen el interruptor "Permitir acciones que modifican"
 *    (Settings mcp_allow_write) y solo corren en el panel LOCAL, nunca en un slave
 *    ni reenviadas a otro nodo.
 *  - Sin `apply: true` solo devuelven el PLAN (qué harían). Además se anuncian como
 *    no-solo-lectura, así que el cliente MCP pide permiso al usuario en cada una.
 *  - Reutilizan el código del panel (MailService::createDomain/createAccount/
 *    createAlias), así que el DKIM, la carpeta del buzón y la réplica a los nodos de
 *    correo ocurren exactamente igual que desde la interfaz web.
 *  - Contraseñas: si no se pasa una, se genera y se guarda CIFRADA en "Credenciales
 *    pendientes" (Ajustes → MCP) para verla allí una vez. Nunca vuelve al chat.
 */
final class McpMailTools
{
    private const DOMAIN_RE = '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*\.[a-z]{2,}$/';
    private const LOCAL_RE  = '/^[a-z0-9]([a-z0-9._-]*[a-z0-9])?$/';

    public static function definitions(): array
    {
        $apply = ['type' => 'boolean', 'description' => 'false (por defecto) = solo devuelve el plan. true = lo ejecuta. Muestra primero el plan al usuario y pide su confirmación.'];
        $o = static fn(array $props, array $req) => ['type' => 'object', 'properties' => (object)$props, 'required' => $req, 'additionalProperties' => false];

        return [
            'mail_domain_create' => [
                'write' => true,
                'title' => 'Crear dominio de correo',
                'description' => 'Da de alta un dominio de correo en este panel (con su clave DKIM), igual que desde Mail → Dominios. Siguiente paso: mail_dns_publish. Requiere "Permitir acciones que modifican".',
                'inputSchema' => $o(['domain' => ['type' => 'string', 'description' => 'p. ej. midominio.com'], 'apply' => $apply], ['domain']),
            ],
            'mail_dns_publish' => [
                'write' => true, 'destructive' => true,
                'title' => 'Publicar DNS de correo en Cloudflare',
                'description' => 'Publica en Cloudflare los registros que necesita un dominio de correo de este panel: MX, SPF, DKIM y DMARC. Detecta conflictos (MX de otro proveedor, Enrutamiento de correo de Cloudflare, otro SPF/DKIM/DMARC): por defecto NO los toca y no añade el MX propio si hay otro MX, para no repartir el correo entre dos servidores. Con replace_conflicts=true sustituye los conflictivos. El dominio debe estar en una cuenta de Cloudflare del panel. Requiere "Permitir acciones que modifican".',
                'inputSchema' => $o([
                    'domain' => ['type' => 'string'],
                    'replace_conflicts' => ['type' => 'boolean', 'description' => 'Sustituir/borrar registros que chocan (revisa antes el plan)'],
                    'spf_add' => ['type' => 'string', 'description' => 'Opcional: términos a AÑADIR al SPF existente, separados por espacios (p. ej. "include:spf.proveedor-de-envio.com"). Edita el único registro SPF, nunca crea otro.'],
                    'apply' => $apply,
                ], ['domain']),
            ],
            'mail_mailbox_create' => [
                'write' => true,
                'title' => 'Crear buzón',
                'description' => 'Crea un buzón en un dominio de correo existente. Si no se indica contraseña, se genera una segura que el usuario verá UNA vez en Ajustes → MCP → Credenciales pendientes (nunca se devuelve en el chat). No pidas ni escribas contraseñas en la conversación. Requiere "Permitir acciones que modifican".',
                'inputSchema' => $o([
                    'email' => ['type' => 'string', 'description' => 'usuario@dominio'],
                    'display_name' => ['type' => 'string'],
                    'quota_mb' => ['type' => 'integer', 'description' => '0 = sin límite. Por defecto, la cuota por defecto del panel.'],
                    'password' => ['type' => 'string', 'description' => 'Opcional y desaconsejado (quedaría en el historial del chat). Mejor omitirla.'],
                    'apply' => $apply,
                ], ['email']),
            ],
            'mail_alias_create' => [
                'write' => true,
                'title' => 'Crear alias o catch-all',
                'description' => 'Crea un alias (reenvío) en un dominio de correo existente. source="alias@dominio" para un alias, o "@dominio" para el catch-all (todo lo que no exista va a destination; si ya había un catch-all, se sustituye). destination puede ser un buzón local u otra dirección. Requiere "Permitir acciones que modifican".',
                'inputSchema' => $o([
                    'source' => ['type' => 'string', 'description' => 'alias@dominio o @dominio (catch-all)'],
                    'destination' => ['type' => 'string', 'description' => 'buzón o dirección de destino'],
                    'apply' => $apply,
                ], ['source', 'destination']),
            ],
            'mail_alias_update' => [
                'write' => true,
                'title' => 'Cambiar el destino de un alias',
                'description' => 'Cambia a dónde reenvía un alias (o el catch-all "@dominio"): una o varias direcciones separadas por comas. Para que un buzón se quede su correo y además mande copia, el alias con su mismo nombre debe incluirlo a él: "buzon@x → buzon@x, copia@y". Avisa si el cambio hace que un buzón deje de quedarse su correo. Con active=false lo pausa sin borrarlo. Se replica a los nodos de correo. Si hay varios alias con el mismo nombre se niega y los enumera (sobra uno: mail_alias_delete). Primero sin apply. Requiere "Permitir acciones que modifican".',
                'inputSchema' => $o([
                    'source' => ['type' => 'string', 'description' => 'alias@dominio o @dominio (catch-all)'],
                    'destination' => ['type' => 'string', 'description' => 'Destino nuevo completo: una o varias direcciones separadas por comas'],
                    'active' => ['type' => 'boolean', 'description' => 'Opcional: false = pausar el alias, true = reactivarlo'],
                    'apply' => $apply,
                ], ['source', 'destination']),
            ],
            'mail_alias_delete' => [
                'write' => true, 'destructive' => true,
                'title' => 'Borrar un alias',
                'description' => 'Borra un alias (o el catch-all "@dominio"). El plan explica qué pasará con el correo que llegue a esa dirección (se queda en su buzón, va al catch-all o rebota) y qué otros alias apuntan a ella. Si hay varios alias con el mismo nombre, indica destination para elegir cuál borrar. No borra ningún correo. Se replica a los nodos de correo. Primero sin apply. Requiere "Permitir acciones que modifican".',
                'inputSchema' => $o([
                    'source' => ['type' => 'string', 'description' => 'alias@dominio o @dominio (catch-all)'],
                    'destination' => ['type' => 'string', 'description' => 'Solo si hay varios con el mismo nombre: el destino exacto del que se borra'],
                    'apply' => $apply,
                ], ['source']),
            ],
            'mail_mailbox_delete' => [
                'write' => true, 'destructive' => true,
                'title' => 'Borrar un buzón',
                'description' => 'Borra un buzón y su carpeta de correo, aquí y en los nodos de correo. Protecciones: (1) se niega si el buzón tiene correos (en cualquier carpeta, papelera incluida) salvo confirm_messages=true; (2) se niega si algún alias o el catch-all le entrega correo (rebotaría) salvo aliases_ok=true, y los enumera; (3) avisa si parece la cuenta SMTP de una web (web-…). Si el buzón tenía copias (alias con su nombre), el alias pasa a reenviar a esas copias para que no se pierda correo; para convertir el buzón en alias, después mail_alias_update o mail_alias_create. Primero sin apply. Requiere "Permitir acciones que modifican".',
                'inputSchema' => $o([
                    'email' => ['type' => 'string', 'description' => 'buzón a borrar'],
                    'confirm_messages' => ['type' => 'boolean', 'description' => 'Borrar aunque tenga correos (se pierden). Solo tras confirmarlo el usuario.'],
                    'aliases_ok' => ['type' => 'boolean', 'description' => 'Borrar aunque haya alias que le entregan correo (rebotarán). Solo tras confirmarlo el usuario.'],
                    'apply' => $apply,
                ], ['email']),
            ],
            'mail_sender_map_apply' => [
                'write' => true,
                'title' => 'Aplicar el mapa de remitentes de Postfix',
                'description' => 'Regenera en ESTE servidor el mapa que dice quién puede usar qué dirección como remitente al enviar con usuario y contraseña (puertos 587/465, webmail, Thunderbird, móvil): cada buzón puede enviar como sí mismo y como los alias concretos (no el catch-all) que le llegan, también por varios reenvíos. Hace lo mismo que guardar una política desde Correo: copia de seguridad del fichero anterior, recarga de Postfix y prueba real con postmap; si la prueba falla, vuelve solo a la copia anterior. No toca buzones, alias ni DNS. Con apply=false dice si ya está aplicado. Requiere "Permitir acciones que modifican".',
                'inputSchema' => $o(['apply' => $apply], []),
            ],
            'mail_domain_alias' => [
                'write' => true,
                'title' => 'Dominio alias (sinónimo) de otro dominio de correo',
                'description' => 'Hace que un dominio sea sinónimo de otro: todo lo que llegue a X@alias se entrega en X@destino (mismos buzones y alias; se conserva el nombre de usuario). Da de alta el dominio alias en el correo del panel si no existe (con su DKIM, para cuando se publique su DNS) y crea su catch-all "@alias" → "@destino" (Postfix reescribe @otrodominio conservando el usuario). Se niega si el dominio alias ya tiene buzones propios (el catch-all les quitaría el correo). No toca el DNS: después, mail_dns_publish del dominio alias. Primero sin apply.',
                'inputSchema' => $o([
                    'alias_domain' => ['type' => 'string', 'description' => 'p. ej. ejemplo.net'],
                    'target_domain' => ['type' => 'string', 'description' => 'Dominio de correo existente en el panel, p. ej. ejemplo.com'],
                    'apply' => $apply,
                ], ['alias_domain', 'target_domain']),
            ],
            'mail_dkim_selector' => [
                'write' => true,
                'title' => 'Cambiar el selector DKIM de un dominio de correo',
                'description' => 'Para cuando otro remitente (un proveedor de envío, la web…) ya publica su clave en default._domainkey del dominio y mail_dns_publish da DKIM "conflicto": el panel pasa a firmar con otro selector (por defecto "musedock") con la MISMA clave, y las dos conviven sin tocar la del otro. Reinstala la clave en OpenDKIM aquí y en las réplicas. No toca el DNS: después, mail_dns_publish (crea el registro del nuevo selector). Primero sin apply.',
                'inputSchema' => $o([
                    'domain' => ['type' => 'string'],
                    'selector' => ['type' => 'string', 'description' => 'Nuevo selector (por defecto musedock)'],
                    'apply' => $apply,
                ], ['domain']),
            ],
            'mail_replication_status' => [
                'write' => false,
                'title' => 'Copia en vivo de los buzones (dsync) con el otro nodo de correo',
                'description' => 'Solo lectura. Dice si este nodo replica el CONTENIDO de los buzones (Dovecot dsync) con su pareja, y por buzón: si el replicador lo conoce, última sincronización correcta y si falló. Avisa de los buzones del panel que el replicador aún no tiene. Con `node` se consulta el otro nodo. Sirve para confirmar que el correo recibido también está en el slave antes de un relevo.',
                'inputSchema' => $o(['domain' => ['type' => 'string', 'description' => 'Opcional: solo los buzones de este dominio']], []),
            ],
            'mail_resync_node' => [
                'write' => true,
                'title' => 'Reenviar todo el correo (dominios, buzones, alias) a un nodo réplica',
                'description' => 'En el MASTER. Reenvía a un nodo de correo réplica (el slave de correo) TODOS los dominios de correo, buzones (con su hash de contraseña) y alias del panel: lo que le falte se crea y lo que tenga se actualiza; en el nodo NUNCA se borra nada. Es el botón "Sincronizar" de Mail → Infraestructura. Úsalo cuando mail_replication_status diga que al nodo le faltan dominios o buzones. Con copy_mail=true pide además a Dovecot una copia completa de todos los buzones hacia la pareja (dsync) — mejor en una segunda llamada, cuando la cola ya haya creado los buzones en el nodo. Primero sin apply.',
                'inputSchema' => $o([
                    'target_node' => ['type' => 'string', 'description' => 'Id o nombre del nodo réplica (list_nodes)'],
                    'copy_mail' => ['type' => 'boolean', 'description' => 'Forzar además la copia completa del contenido de los buzones (dsync)'],
                    'apply' => $apply,
                ], ['target_node']),
            ],
            'mail_mailbox_stats' => [
                'write' => false,
                'title' => 'Cifras de uso de los buzones (sin contenido)',
                'description' => 'Solo lectura y SOLO CIFRAS por buzón: cuántos correos tiene, cuántos sin leer, cuánto ocupa, su cuota y el porcentaje usado, y la fecha del último correo recibido. Nunca asuntos, remitentes, destinatarios ni contenido (protección de datos: solo lo necesario para mantener el servicio). Cada consulta queda registrada en el log del panel. Opcional: un dominio o un buzón concreto.',
                'inputSchema' => $o([
                    'domain' => ['type' => 'string', 'description' => 'Opcional: solo los buzones de este dominio'],
                    'email' => ['type' => 'string', 'description' => 'Opcional: solo este buzón'],
                ], []),
            ],
            'mail_domain_verify' => [
                'write' => false,
                'title' => 'Verificar correo de un dominio',
                'description' => 'Comprueba desde DNS público (1.1.1.1 y 8.8.8.8) que MX, SPF, DKIM (clave completa) y DMARC coinciden con lo que espera el panel, y que OpenDKIM valida la clave (opendkim-testkey). Solo lectura.',
                'inputSchema' => $o(['domain' => ['type' => 'string']], ['domain']),
            ],
        ];
    }

    public static function has(string $name): bool
    {
        return array_key_exists($name, self::definitions());
    }

    public static function run(string $name, array $args): array
    {
        return match ($name) {
            'mail_domain_create'  => self::domainCreate($args),
            'mail_dns_publish'    => self::dnsPublish($args),
            'mail_mailbox_create' => self::mailboxCreate($args),
            'mail_alias_create'   => self::aliasCreate($args),
            'mail_alias_update'   => self::aliasUpdate($args),
            'mail_alias_delete'   => self::aliasDelete($args),
            'mail_mailbox_delete' => self::mailboxDelete($args),
            'mail_sender_map_apply' => self::senderMapApply($args),
            'mail_domain_alias'   => self::domainAlias($args),
            'mail_domain_verify'  => self::domainVerify($args),
            'mail_replication_status' => self::replicationStatus($args),
            'mail_resync_node'    => self::resyncNode($args),
            'mail_dkim_selector'  => self::dkimSelector($args),
            'mail_mailbox_stats'  => self::mailboxStats($args),
            default               => throw new \InvalidArgumentException("Herramienta desconocida: {$name}"),
        };
    }

    // ── Cifras de los buzones ─────────────────────────────────────────────

    /**
     * Solo cifras por buzón (Dovecot): correos, sin leer, tamaño, cuota y fecha del último
     * recibido. Nada de asuntos, remitentes ni contenido. Cada consulta se registra.
     */
    private static function mailboxStats(array $args): array
    {
        $domain = strtolower(trim((string)($args['domain'] ?? '')));
        $email = strtolower(trim((string)($args['email'] ?? '')));
        $where = "a.status = 'active'";
        $params = [];
        if ($email !== '') {
            $where .= ' AND lower(a.email) = :e';
            $params['e'] = $email;
        } elseif ($domain !== '') {
            $where .= ' AND lower(d.domain) = :d';
            $params['d'] = $domain;
        }
        $rows = \MuseDockPanel\Database::fetchAll(
            "SELECT a.email, a.quota_mb, d.domain FROM mail_accounts a JOIN mail_domains d ON d.id = a.mail_domain_id WHERE {$where} ORDER BY d.domain, a.email",
            $params
        );
        if (trim((string)shell_exec('command -v doveadm 2>/dev/null')) === '') {
            return ['ok' => false, 'error' => 'Dovecot (doveadm) no está en este servidor'];
        }
        $out = [];
        $tot = ['mailboxes' => 0, 'messages' => 0, 'unseen' => 0, 'size_mb' => 0.0];
        foreach ($rows as $r) {
            $u = escapeshellarg((string)$r['email']);
            $st = trim((string)shell_exec("doveadm -f tab mailbox status -u {$u} -t 'messages unseen vsize' '*' 2>/dev/null"));
            $lines = preg_split('/\R/', $st) ?: [];
            $vals = count($lines) >= 2 ? array_combine(explode("\t", $lines[0]), explode("\t", $lines[1]) + [0, 0, 0]) : null;
            $last = '';
            $uids = trim((string)shell_exec("doveadm -f tab search -u {$u} mailbox INBOX all 2>/dev/null | tail -1"));
            if (preg_match('/\s(\d+)$/', $uids, $m)) {
                $f = trim((string)shell_exec("doveadm -f tab fetch -u {$u} date.received mailbox INBOX uid {$m[1]} 2>/dev/null | tail -1"));
                $last = preg_match('/^\d{4}-\d\d-\d\d/', $f) ? $f : '';
            }
            $sizeMb = $vals ? round((int)$vals['vsize'] / 1048576, 1) : null;
            $quota = (int)($r['quota_mb'] ?? 0);
            $out[] = [
                'mailbox' => (string)$r['email'],
                'messages' => $vals ? (int)$vals['messages'] : null,
                'unread' => $vals ? (int)$vals['unseen'] : null,
                'size_mb' => $sizeMb,
                'quota_mb' => $quota ?: 'sin límite',
                'used_pct' => ($quota > 0 && $sizeMb !== null) ? round($sizeMb * 100 / $quota, 1) : null,
                'last_received' => $last ?: null,
            ] + ($vals ? [] : ['note' => 'Dovecot no devolvió datos (¿buzón aún sin crear en disco?)']);
            if ($vals) {
                $tot['mailboxes']++;
                $tot['messages'] += (int)$vals['messages'];
                $tot['unseen'] += (int)$vals['unseen'];
                $tot['size_mb'] += (float)$sizeMb;
            }
        }
        $tot['size_mb'] = round($tot['size_mb'], 1);
        $scope = $email !== '' ? $email : ($domain !== '' ? $domain : 'todos');
        LogService::log('mcp.mail-stats', $scope, 'Consulta por MCP de cifras de uso de buzones (sin contenido): ' . count($out) . ' buzón(es)');
        return ['scope' => $scope, 'totals' => $tot, 'mailboxes' => $out,
            'note' => 'Solo cifras (sin asuntos, remitentes ni contenido). Esta consulta queda registrada en el log del panel.'];
    }

    // ── Guardas y utilidades ─────────────────────────────────────────────

    private static function replicationStatus(array $args): array
    {
        $st = \MuseDockPanel\Services\MailReplicationService::status();
        if (empty($st['configured'])) {
            return $st;
        }
        $only = strtolower(trim((string)($args['domain'] ?? '')));
        // doveadm replicator status '*': username, priority, fast sync, full sync, success sync, failed
        $users = [];
        foreach (preg_split('/\R/', (string)shell_exec("doveadm replicator status '*' 2>/dev/null")) as $line) {
            $c = preg_split('/\s{2,}|\t/', trim($line));
            if (count($c) < 5 || strtolower($c[0]) === 'username') {
                continue;
            }
            $users[strtolower($c[0])] = ['last_ok' => $c[4] ?? '', 'failed' => strtolower(trim((string)end($c))) === 'y'];
        }
        $boxes = [];
        $missing = [];
        foreach (\MuseDockPanel\Database::fetchAll("SELECT lower(email) AS email FROM mail_accounts ORDER BY email") as $r) {
            if ($only !== '' && !str_ends_with($r['email'], '@' . $only)) {
                continue;
            }
            if (!isset($users[$r['email']])) {
                $missing[] = $r['email'];
                continue;
            }
            $boxes[$r['email']] = $users[$r['email']];
        }
        unset($st['replicator']);
        $st['nodes_compared'] = self::compareWithReplicas();
        return $st + [
            'mailboxes' => $boxes,
            'failed' => array_keys(array_filter($boxes, fn($b) => $b['failed'])),
            'not_in_replicator' => $missing,
            'note' => $missing
                ? 'Los buzones de not_in_replicator aún no se han replicado nunca: Dovecot los añade al recibir o al tocar su primer correo. Sin correo todavía, no es un fallo.'
                : null,
        ];
    }

    /** Compara dominios/buzones/alias de este master con cada réplica de correo. */
    private static function compareWithReplicas(): array
    {
        $out = [];
        // Mismas cifras que devuelve mail_domains en el nodo (igual con igual).
        $mine = [];
        foreach (\MuseDockPanel\Database::fetchAll(
            "SELECT d.domain,
                    (SELECT COUNT(*) FROM mail_accounts a WHERE a.mail_domain_id = d.id) AS mailboxes,
                    (SELECT COUNT(*) FROM mail_aliases al WHERE al.mail_domain_id = d.id) AS aliases
             FROM mail_domains d") as $d) {
            $mine[strtolower($d['domain'])] = [(int)$d['mailboxes'], (int)$d['aliases']];
        }
        foreach (MailService::getMailReplicaNodes() as $n) {
            try {
                $r = \MuseDockPanel\Services\ClusterService::callNode((int)$n['id'], 'POST', '/api/cluster/action',
                    ['action' => 'mcp-call', 'payload' => ['tool' => 'mail_domains', 'arguments' => []]]);
                $body = $r['data'] ?? [];
                if (empty($r['ok']) || empty($body['ok'])) {
                    $out[$n['name']] = ['error' => (string)($body['error'] ?? $r['error'] ?? 'sin respuesta')];
                    continue;
                }
                $theirs = [];
                foreach (($body['data']['domains'] ?? []) as $d) {
                    $theirs[strtolower($d['domain'])] = [(int)$d['mailboxes'], (int)$d['aliases']];
                }
                $missing = array_values(array_diff(array_keys($mine), array_keys($theirs)));
                $short = [];
                foreach ($mine as $dom => [$mb, $al]) {
                    if (isset($theirs[$dom]) && ($theirs[$dom][0] < $mb || $theirs[$dom][1] < $al)) {
                        $short[$dom] = "buzones {$theirs[$dom][0]}/{$mb}, alias {$theirs[$dom][1]}/{$al}";
                    }
                }
                $out[$n['name']] = ($missing || $short)
                    ? ['ok' => false, 'missing_domains' => $missing, 'incomplete_domains' => $short,
                       'fix' => "mail_resync_node target_node=\"{$n['name']}\""]
                    : ['ok' => true, 'note' => 'Tiene los mismos dominios, buzones y alias.'];
            } catch (\Throwable $e) {
                $out[$n['name']] = ['error' => $e->getMessage()];
            }
        }
        return $out;
    }

    private static function resyncNode(array $args): array
    {
        self::guardWritable();
        $want = trim((string)($args['target_node'] ?? ''));
        $node = null;
        foreach (MailService::getMailReplicaNodes() as $n) {
            if ((string)$n['id'] === $want || strcasecmp((string)$n['name'], $want) === 0 || stripos((string)$n['name'], $want) !== false) {
                $node = $n;
                break;
            }
        }
        if (!$node) {
            throw new \InvalidArgumentException("'{$want}' no es un nodo réplica de correo online. Mira mail_replication_status.");
        }
        $copy = !empty($args['copy_mail']);
        $nd = \MuseDockPanel\Database::fetchOne("SELECT COUNT(*) AS n FROM mail_domains WHERE status != 'deleted'")['n'] ?? 0;
        $nm = \MuseDockPanel\Database::fetchOne("SELECT COUNT(*) AS n FROM mail_accounts WHERE status != 'deleted'")['n'] ?? 0;
        $plan = ['node' => $node['name'], 'actions' => [
            "Encolar hacia {$node['name']}: {$nd} dominios y {$nm} buzones con sus alias (crea lo que falte, actualiza lo que haya; nunca borra en el nodo)",
        ]];
        if ($copy) {
            $plan['actions'][] = 'Pedir a Dovecot una copia completa de todos los buzones hacia la pareja (doveadm replicator replicate -f)';
        }
        if (empty($args['apply'])) {
            return ['status' => 'plan', 'apply' => false] + $plan;
        }
        $r = MailService::resyncMailToNode((int)$node['id']);
        $res = ['status' => 'encolado', 'queued' => $r] + $plan;
        if ($copy) {
            $o = trim((string)shell_exec("doveadm replicator replicate -f '*' 2>&1"));
            $res['copy_mail'] = $o !== '' ? $o : 'pedida';
        }
        $res['next'] = 'La cola lo procesa en ~1 min. Luego mail_replication_status (y, si los buzones aún no copian, otra llamada con copy_mail=true).';
        return $res;
    }

    private static function dkimSelector(array $args): array
    {
        $domain = self::domainArg($args);
        $row = self::requireDomain($domain);
        self::guardWritable();
        $new = strtolower(trim((string)($args['selector'] ?? ''))) ?: 'musedock';
        $old = (string)($row['dkim_selector'] ?? '') ?: 'default';
        if ($new === $old) {
            return ['status' => 'ya_esta', 'domain' => $domain, 'selector' => $old];
        }
        $plan = [
            'domain' => $domain,
            'actions' => [
                "El panel firmará con {$new}._domainkey.{$domain} (misma clave; antes {$old})",
                'Reinstalar la clave en OpenDKIM aquí y en las réplicas de correo (el slave de correo)',
                "No se toca el registro {$old}._domainkey existente (es de otro remitente)",
            ],
            'next' => "mail_dns_publish {$domain} para crear {$new}._domainkey",
        ];
        if (empty($args['apply'])) {
            return ['status' => 'plan', 'apply' => false] + $plan;
        }
        $r = MailService::setDkimSelector($domain, $new);
        if (empty($r['ok'])) {
            throw new \RuntimeException($r['error'] ?? 'No se pudo cambiar el selector.');
        }
        return ['status' => 'cambiado', 'old' => $r['old'], 'new' => $r['new'], 'replicas' => $r['replicas']] + $plan;
    }

    private static function domainAlias(array $args): array
    {
        $alias = self::domainArg(['domain' => $args['alias_domain'] ?? '']);
        $target = self::domainArg(['domain' => $args['target_domain'] ?? '']);
        if ($alias === $target) {
            throw new \InvalidArgumentException('El dominio alias y el de destino no pueden ser el mismo.');
        }
        $t = self::requireDomain($target);
        self::guardWritable();
        $a = MailService::getDomainByName($alias);
        $plan = ['alias_domain' => $alias, 'target_domain' => $target, 'actions' => []];
        if ($a) {
            $boxes = (int)(\MuseDockPanel\Database::fetchOne("SELECT COUNT(*) AS n FROM mail_accounts WHERE mail_domain_id = :d", ['d' => (int)$a['id']])['n'] ?? 0);
            if ($boxes > 0) {
                throw new \RuntimeException("{$alias} ya tiene {$boxes} buzón(es) propio(s): un catch-all hacia {$target} les quitaría el correo. No se hace nada; revisa esos buzones antes.");
            }
            $cur = \MuseDockPanel\Database::fetchOne("SELECT destination FROM mail_aliases WHERE mail_domain_id = :d AND is_catchall = true AND is_active = true", ['d' => (int)$a['id']]);
            if ($cur && strtolower((string)$cur['destination']) === '@' . $target) {
                return ['status' => 'ya_existe', 'note' => "{$alias} ya es sinónimo de {$target}."] + $plan;
            }
            if ($cur) {
                $plan['actions'][] = "Sustituir su catch-all actual (→ {$cur['destination']}) por → @{$target}";
            }
        } else {
            $plan['actions'][] = "Dar de alta {$alias} en el correo del panel (con su clave DKIM; cliente: el de {$target})";
        }
        $plan['actions'][] = "Catch-all @{$alias} → @{$target}: X@{$alias} se entrega en X@{$target}";
        $plan['actions'][] = 'Replicarlo a los nodos de correo (el slave de correo)';
        $plan['note'] = "Ojo: una dirección que no exista en {$target} se acepta y luego se devuelve con un rebote (el catch-all acepta cualquier nombre). El DNS no se toca: después, mail_dns_publish {$alias} (si el dominio recibe correo por el Email Routing de Cloudflare, lo detecta como conflicto).";
        if (empty($args['apply'])) {
            return ['status' => 'plan', 'apply' => false] + $plan;
        }
        if (!$a) {
            $id = MailService::createDomain($alias, !empty($t['customer_id']) ? (int)$t['customer_id'] : null, null, ['max_accounts' => 0]);
            $a = MailService::getDomain($id) ?? ['id' => $id];
        }
        MailService::createAlias((int)$a['id'], '@' . $alias, '@' . $target, true);
        LogService::log('mail.domain.alias', $alias, "Dominio alias de {$target} (via MCP)");
        return ['status' => 'hecho'] + $plan;
    }

    private static function guardWritable(): void
    {
        $role = Settings::get('cluster_role', '') ?: \MuseDockPanel\Env::get('PANEL_ROLE', 'standalone');
        if ($role === 'slave') {
            throw new \RuntimeException('Este servidor es slave: los cambios de correo se hacen en el master.');
        }
    }

    private static function domainArg(array $args): string
    {
        $d = strtolower(trim((string)($args['domain'] ?? '')));
        if (!preg_match(self::DOMAIN_RE, $d)) {
            throw new \InvalidArgumentException('Dominio no válido.');
        }
        return $d;
    }

    private static function requireDomain(string $domain): array
    {
        $row = MailService::getDomainByName($domain);
        if (!$row) {
            throw new \RuntimeException("El dominio de correo {$domain} no existe en este panel. Créalo antes con mail_domain_create.");
        }
        return $row;
    }

    /** Hostname del servidor que recibe el correo de este dominio. */
    private static function mailHostFor(array $domainRow): string
    {
        $nodeId = (int)($domainRow['mail_node_id'] ?? 0);
        if ($nodeId > 0) {
            $node = ClusterService::getNode($nodeId);
            if ($node && !empty($node['mail_hostname'])) {
                return strtolower((string)$node['mail_hostname']);
            }
        }
        return strtolower(Settings::get('mail_local_hostname', '') ?: Settings::get('mail_hostname', ''));
    }

    /** Registros esperados para el dominio (lo que publicamos y verificamos). */
    private static function expectedRecords(array $d): array
    {
        $domain = strtolower((string)$d['domain']);
        $host = self::mailHostFor($d);
        if ($host === '') {
            throw new \RuntimeException('No hay hostname de correo configurado en el panel (mail_local_hostname).');
        }
        $ip = gethostbyname($host);
        $ip = ($ip !== $host && filter_var($ip, FILTER_VALIDATE_IP)) ? $ip : '';
        $sel = (string)($d['dkim_selector'] ?? 'default') ?: 'default';
        $pub = (string)($d['dkim_public_key'] ?? '');
        $policy = (string)($d['dmarc_policy'] ?? '') ?: 'quarantine';

        $recs = [
            'mx' => ['type' => 'MX', 'name' => $domain, 'content' => $host, 'priority' => 10],
            'spf' => ['type' => 'TXT', 'name' => $domain, 'content' => 'v=spf1 mx' . ($ip ? " ip4:{$ip}" : '') . ' ~all'],
            'dmarc' => ['type' => 'TXT', 'name' => "_dmarc.{$domain}", 'content' => "v=DMARC1; p={$policy}; rua=mailto:postmaster@{$domain}"],
        ];
        if ($pub !== '') {
            $recs['dkim'] = ['type' => 'TXT', 'name' => "{$sel}._domainkey.{$domain}", 'content' => "v=DKIM1; k=rsa; p={$pub}"];
        }
        return $recs;
    }

    private static function txtNorm(string $v): string
    {
        // Cloudflare/dig devuelven TXT entre comillas y a veces troceado ("a" "b").
        $v = trim($v);
        if (str_starts_with($v, '"')) {
            preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/', $v, $m);
            $v = implode('', $m[1]);
        }
        return trim(preg_replace('/\s+/', ' ', $v));
    }

    private static function hostNorm(string $h): string
    {
        return rtrim(strtolower(trim($h)), '.');
    }

    // ── mail_domain_create ───────────────────────────────────────────────

    private static function domainCreate(array $args): array
    {
        $domain = self::domainArg($args);
        if ($row = MailService::getDomainByName($domain)) {
            return ['status' => 'ya_existe', 'domain' => $domain, 'id' => (int)$row['id'],
                'dkim' => !empty($row['dkim_public_key']) ? 'configurado' : 'SIN clave DKIM',
                'next' => 'Publica su DNS con mail_dns_publish.'];
        }
        self::guardWritable();
        if (MailService::getCurrentMailMode() !== 'full') {
            throw new \RuntimeException('El modo de correo del panel no es "correo completo": no se pueden alojar dominios aquí.');
        }
        $backend = Settings::get('mail_local_configured', '') === '1';
        foreach (MailService::getMailNodes() as $n) {
            $backend = $backend || (string)($n['status'] ?? '') === 'online';
        }
        if (!$backend) {
            throw new \RuntimeException('No hay servidor de correo disponible (ni local configurado ni nodo de correo online).');
        }

        $hosting = MailService::hostingForDomain($domain);
        $plan = ['domain' => $domain, 'actions' => [
            'Crear el dominio de correo en el panel (servidor de correo local)',
            'Generar su clave DKIM (selector "default") y cargarla en OpenDKIM',
            'Replicarlo a los nodos de correo del cluster (el slave de correo)',
        ], 'next' => 'Después: mail_dns_publish para publicar MX/SPF/DKIM/DMARC en Cloudflare.'];
        if ($hosting) {
            $plan['hosting'] = "Este dominio ya es una web del panel ({$hosting['kind']} del hosting {$hosting['domain']}). "
                . 'El hosting no se toca; el correo se verá también en la ficha de ese hosting'
                . (!empty($hosting['customer_id']) ? ' y el dominio de correo hereda su cliente.' : '.');
        }

        if (empty($args['apply'])) {
            return ['status' => 'plan', 'apply' => false] + $plan;
        }

        $id = MailService::createDomain($domain, !empty($hosting['customer_id']) ? (int)$hosting['customer_id'] : null, null, ['max_accounts' => 0]);
        LogService::log('mail.domain.create', $domain, 'Mail domain created (via MCP)' . ($hosting ? " (hosting {$hosting['domain']}, {$hosting['kind']})" : ''));
        $row = MailService::getDomain($id) ?? [];
        return ['status' => 'creado', 'domain' => $domain, 'id' => $id,
            'dkim' => !empty($row['dkim_public_key']) ? 'generado (selector ' . ($row['dkim_selector'] ?? 'default') . ')' : 'NO generado (revisa mail_dkim_auto)',
            'next' => 'Publica su DNS con mail_dns_publish (primero sin apply para ver el plan).'];
    }

    // ── mail_dns_publish ─────────────────────────────────────────────────

    private static function dnsPublish(array $args): array
    {
        $domain = self::domainArg($args);
        $row = self::requireDomain($domain);
        self::guardWritable();
        $expected = self::expectedRecords($row);
        $replace = !empty($args['replace_conflicts']);
        $apply = !empty($args['apply']);

        $zone = CloudflareService::findZoneForDomain($domain);
        if (!$zone && CloudflareService::refreshZones()) {
            $zone = CloudflareService::findZoneForDomain($domain);
        }
        if (!$zone) {
            throw new \RuntimeException("{$domain} no está en ninguna cuenta de Cloudflare del panel (Ajustes → Cloudflare DNS). Publica los registros a mano o añade la zona.");
        }
        $token = (string)$zone['token'];
        $zoneId = (string)$zone['zone_id'];

        $existing = static function (string $name, string $type) use ($token, $zoneId): array {
            $r = CloudflareService::listRecords($token, $zoneId, ['name' => $name, 'type' => $type]);
            if (empty($r['ok'])) {
                throw new \RuntimeException('Cloudflare no respondió al listar registros: ' . ($r['error'] ?? 'error'));
            }
            return is_array($r['result']) ? $r['result'] : [];
        };

        $plan = [];
        $emailRouting = false;

        // MX
        $mx = $expected['mx'];
        $curMx = $existing($mx['name'], 'MX');
        $ours = array_values(array_filter($curMx, fn($r) => self::hostNorm((string)$r['content']) === self::hostNorm($mx['content'])));
        $others = array_values(array_filter($curMx, fn($r) => self::hostNorm((string)$r['content']) !== self::hostNorm($mx['content'])));
        foreach ($others as $r) {
            $emailRouting = $emailRouting || preg_match('/^route\d+\.mx\.cloudflare\.net$/', self::hostNorm((string)$r['content']));
        }
        $plan['mx'] = [
            'expected' => "10 {$mx['content']}",
            'current' => array_map(fn($r) => ($r['priority'] ?? '') . ' ' . $r['content'], $curMx),
            'status' => $ours && !$others ? 'ok' : ($others ? 'conflicto' : 'crear'),
            'conflicting' => $others,
            'create' => !$ours,
        ];

        // TXT: SPF (apex, solo los v=spf1), DKIM, DMARC
        foreach (['spf', 'dkim', 'dmarc'] as $k) {
            if (!isset($expected[$k])) {
                $plan[$k] = ['status' => 'omitido', 'reason' => 'El dominio no tiene clave DKIM generada.'];
                continue;
            }
            $e = $expected[$k];
            $cur = $existing($e['name'], 'TXT');
            if ($k === 'spf') {
                $cur = array_values(array_filter($cur, fn($r) => str_starts_with(strtolower(self::txtNorm((string)$r['content'])), 'v=spf1')));
                // SPF: SUMAR, nunca sustituir. Un SPF existente suele autorizar a más
                // remitentes (otro servidor, un servicio de envío…); reemplazarlo por el
                // nuestro les quitaría el permiso y sus correos acabarían en spam.
                if (count($cur) === 1) {
                    $curTxt = self::txtNorm((string)$cur[0]['content']);
                    $terms = preg_split('/\s+/', strtolower($curTxt)) ?: [];
                    $ourIp = preg_match('/ip4:(\S+)/', $e['content'], $ipm) ? $ipm[1] : '';
                    // Restos del Email Routing de Cloudflare: si el MX ya no va a Cloudflare,
                    // su include sobra. Se EDITA el registro quitando solo ese término.
                    $cfInc = 'include:_spf.mx.cloudflare.net';
                    $mxOnCf = (bool)array_filter($curMx, fn($r) => str_contains(strtolower((string)$r['content']), '.mx.cloudflare.net'));
                    if (in_array($cfInc, $terms, true) && !$mxOnCf
                        && (array_intersect(['mx', '+mx'], $terms) || ($ourIp !== '' && in_array("ip4:{$ourIp}", $terms, true)))) {
                        $cleaned = trim(preg_replace('/\s+/', ' ', preg_replace('/(^|\s)' . preg_quote($cfInc, '/') . '(?=\s|$)/i', ' ', $curTxt)));
                        $plan['spf'] = ['name' => $e['name'], 'current' => [$curTxt], 'expected' => $cleaned, 'status' => 'limpiar',
                            'note' => 'Se quita solo include:_spf.mx.cloudflare.net (era del Email Routing de Cloudflare; el MX ya no va allí). El resto se mantiene.',
                            'conflicting' => [], 'create' => false, 'update_id' => (string)$cur[0]['id']];
                        continue;
                    }
                    if (array_intersect(['mx', '+mx'], $terms) || ($ourIp !== '' && in_array("ip4:{$ourIp}", $terms, true))) {
                        $plan['spf'] = ['name' => $e['name'], 'current' => [$curTxt], 'status' => 'ok',
                            'note' => 'El SPF actual ya autoriza a este servidor: se respeta tal cual (no se quita a otros remitentes).',
                            'conflicting' => [], 'create' => false, 'update_id' => (string)$cur[0]['id']];
                        continue;
                    }
                    $add = 'mx' . ($ourIp !== '' ? " ip4:{$ourIp}" : '');
                    $merged = preg_match('/\s[~+?-]?all$/i', $curTxt)
                        ? preg_replace('/\s([~+?-]?all)$/i', " {$add} $1", $curTxt)
                        : "{$curTxt} {$add}";
                    $plan['spf'] = ['name' => $e['name'], 'current' => [$curTxt], 'expected' => $merged, 'status' => 'ampliar',
                        'note' => 'Se AÑADE este servidor al SPF existente, sin quitar a nadie.',
                        'conflicting' => [], 'create' => false, 'update_id' => (string)$cur[0]['id']];
                    continue;
                }
            }
            if ($k === 'dmarc') {
                $cur = array_values(array_filter($cur, fn($r) => str_starts_with(strtolower(self::txtNorm((string)$r['content'])), 'v=dmarc1')));
            }
            $match = array_values(array_filter($cur, fn($r) => self::txtNorm((string)$r['content']) === $e['content']));
            $diff = array_values(array_filter($cur, fn($r) => self::txtNorm((string)$r['content']) !== $e['content']));
            $plan[$k] = [
                'name' => $e['name'],
                'expected' => $k === 'dkim' ? substr($e['content'], 0, 40) . '…' : $e['content'],
                'current' => array_map(fn($r) => mb_substr(self::txtNorm((string)$r['content']), 0, 90), $cur),
                'status' => $match && !$diff ? 'ok' : ($diff ? 'conflicto' : 'crear'),
                'conflicting' => $diff,
                'create' => !$match,
            ];
        }

        $notes = [];
        if ($emailRouting) {
            $notes[] = 'Detectado el Enrutamiento de correo de Cloudflare (MX route*.mx.cloudflare.net). Mientras esté activo, Cloudflare bloquea esos registros: desactívalo en Cloudflare → Correo electrónico → Enrutamiento de correo → Deshabilitar, y vuelve a lanzar esta herramienta. Si queda su DKIM (cf2024-1._domainkey), puedes borrarlo: no molesta, pero ya no se usa.';
        }
        if ($plan['mx']['status'] === 'conflicto' && !$replace) {
            $notes[] = 'Hay MX de otro servidor. NO se añade el MX propio: con dos MX el correo se repartiría entre ambos. Revisa el plan y relanza con replace_conflicts=true para sustituirlos.';
        }

        // spf_add: términos extra (otro proveedor de envío…) en el MISMO registro SPF.
        $spfAdd = array_values(array_filter(preg_split('/\s+/', strtolower(trim((string)($args['spf_add'] ?? '')))) ?: []));
        if ($spfAdd) {
            foreach ($spfAdd as $t) {
                if (!preg_match('/^[+~?-]?(include|a|mx|ip4|ip6|exists):[a-z0-9._:\/-]+$/', $t)) {
                    throw new \InvalidArgumentException("spf_add: \"{$t}\" no es un término SPF válido (p. ej. include:spf.proveedor.com, ip4:1.2.3.4).");
                }
            }
            $sp = $plan['spf'] ?? [];
            $base = (string)($sp['expected'] ?? ($sp['current'][0] ?? ''));
            if (empty($sp['update_id']) || !str_starts_with($base, 'v=spf1')) {
                throw new \RuntimeException('spf_add necesita que el dominio tenga ya UN registro SPF (publica primero sin spf_add).');
            }
            $terms = preg_split('/\s+/', strtolower($base)) ?: [];
            $missing = array_values(array_filter($spfAdd, fn($t) => !in_array($t, $terms, true)));
            if ($missing) {
                $add = implode(' ', $missing);
                $merged = preg_match('/\s[~+?-]?all$/i', $base) ? preg_replace('/\s([~+?-]?all)$/i', " {$add} $1", $base) : "{$base} {$add}";
                // mx/ip4 de este servidor, si los hay, al final (antes de all): solo estética, no cambia el resultado.
                $plan['spf']['expected'] = $merged;
                $plan['spf']['note'] = trim(($sp['status'] === 'limpiar' ? 'Se quita include:_spf.mx.cloudflare.net. ' : '') . "Se AÑADE {$add} al SPF existente (mismo registro, sin quitar a nadie).");
                if ($sp['status'] === 'ok') {
                    $plan['spf']['status'] = 'ampliar';
                }
            }
        }

        $summary = array_map(fn($p) => $p['status'], $plan);
        if (!$apply) {
            return ['status' => 'plan', 'apply' => false, 'domain' => $domain, 'zone' => $zone['zone'],
                'cloudflare_account' => $zone['account'] ?? null, 'summary' => $summary,
                'records' => self::stripIds($plan), 'notes' => $notes,
                'on_apply' => $replace ? 'Crea lo que falta y SUSTITUYE los conflictos.' : 'Crea lo que falta; los conflictos se dejan como están.'];
        }

        // ── Aplicar ──
        $done = [];
        $errors = [];
        $cf = static function (string $op, array $r) use (&$errors): bool {
            if (!empty($r['ok'])) {
                return true;
            }
            $errors[] = "{$op}: " . ($r['error'] ?? json_encode($r['errors'] ?? []));
            return false;
        };

        // MX: si hay conflicto y no se autoriza reemplazar, no se toca nada del MX.
        if ($plan['mx']['status'] !== 'ok') {
            if ($plan['mx']['conflicting'] && !$replace) {
                $done[] = 'MX: omitido por conflicto (no se añade el MX propio).';
            } else {
                $allDeleted = true;
                foreach ($plan['mx']['conflicting'] as $r) {
                    if ($cf("borrar MX {$r['content']}", CloudflareService::deleteRecord($token, $zoneId, (string)$r['id']))) {
                        $done[] = "MX {$r['content']}: borrado";
                    } else {
                        $allDeleted = false;
                    }
                }
                // Si algún MX ajeno no se pudo borrar (p. ej. Enrutamiento de correo de
                // Cloudflare activo), NO añadir el nuestro: dos MX = correo repartido.
                if (!$allDeleted) {
                    $done[] = 'MX: el propio NO se ha creado porque quedan MX de otro servidor.';
                } elseif ($plan['mx']['create'] && $cf('crear MX', CloudflareService::createRecord($token, $zoneId,
                        ['type' => 'MX', 'name' => $mx['name'], 'content' => $mx['content'], 'priority' => 10, 'ttl' => 1, 'proxied' => false]))) {
                    $done[] = "MX 10 {$mx['content']}: creado";
                }
            }
        }

        foreach (['spf', 'dkim', 'dmarc'] as $k) {
            $p = $plan[$k];
            if (($p['status'] ?? '') === 'ok' || ($p['status'] ?? '') === 'omitido') {
                continue;
            }
            if (($p['status'] ?? '') === 'limpiar') { // SPF: quitar el include sobrante de Cloudflare
                if ($cf('limpiar SPF', CloudflareService::updateRecord($token, $zoneId, (string)$p['update_id'],
                        ['type' => 'TXT', 'name' => $p['name'], 'content' => $p['expected'], 'ttl' => 1]))) {
                    $done[] = 'SPF: quitado include:_spf.mx.cloudflare.net (el resto se mantiene)';
                }
                continue;
            }
            if (($p['status'] ?? '') === 'ampliar') { // SPF: añadir este servidor sin quitar nada
                if ($cf('ampliar SPF', CloudflareService::updateRecord($token, $zoneId, (string)$p['update_id'],
                        ['type' => 'TXT', 'name' => $p['name'], 'content' => $p['expected'], 'ttl' => 1]))) {
                    $done[] = 'SPF: ampliado (' . ($p['expected'] ?? '') . ')';
                }
                continue;
            }
            $e = $expected[$k];
            if ($p['conflicting'] && !$replace) {
                $done[] = strtoupper($k) . ': omitido por conflicto (existe otro valor).';
                continue;
            }
            $conf = $p['conflicting'];
            if ($conf && $p['create']) {
                // Reutiliza el primero (PATCH) y borra el resto: nunca dos SPF/DKIM/DMARC.
                $first = array_shift($conf);
                if ($cf("actualizar {$k}", CloudflareService::updateRecord($token, $zoneId, (string)$first['id'], ['type' => 'TXT', 'name' => $e['name'], 'content' => $e['content'], 'ttl' => 1]))) {
                    $done[] = strtoupper($k) . ': sustituido';
                }
                foreach ($conf as $r) {
                    $cf("borrar {$k} duplicado", CloudflareService::deleteRecord($token, $zoneId, (string)$r['id']));
                }
            } elseif ($p['create']) {
                if ($cf("crear {$k}", CloudflareService::createRecord($token, $zoneId, ['type' => 'TXT', 'name' => $e['name'], 'content' => $e['content'], 'ttl' => 1, 'proxied' => false]))) {
                    $done[] = strtoupper($k) . ': creado';
                }
            } else {
                foreach ($conf as $r) { // ya existe el correcto: sobran los distintos
                    if ($cf("borrar {$k} sobrante", CloudflareService::deleteRecord($token, $zoneId, (string)$r['id']))) {
                        $done[] = strtoupper($k) . ': borrado valor sobrante';
                    }
                }
            }
        }

        LogService::log('mail.dns.publish', $domain, 'DNS de correo publicado en Cloudflare vía MCP: ' . implode('; ', $done) . ($errors ? ' | errores: ' . implode('; ', $errors) : ''));
        return ['status' => $errors ? 'con_errores' : 'publicado', 'domain' => $domain, 'zone' => $zone['zone'],
            'done' => $done, 'errors' => $errors, 'notes' => $notes,
            'next' => 'Espera 1-5 minutos y comprueba con mail_domain_verify.'];
    }

    private static function stripIds(array $plan): array
    {
        foreach ($plan as $k => $p) {
            unset($plan[$k]['update_id']);
            if (!empty($p['conflicting'])) {
                $plan[$k]['conflicting'] = array_map(fn($r) => trim(($r['priority'] ?? '') . ' ' . mb_substr(self::txtNorm((string)$r['content']), 0, 90)), $p['conflicting']);
            }
        }
        return $plan;
    }

    // ── mail_mailbox_create ──────────────────────────────────────────────

    private static function mailboxCreate(array $args): array
    {
        $email = strtolower(trim((string)($args['email'] ?? '')));
        if (!preg_match('/^([^@]+)@(.+)$/', $email, $m) || !preg_match(self::LOCAL_RE, $m[1]) || !preg_match(self::DOMAIN_RE, $m[2])) {
            throw new \InvalidArgumentException('Email no válido.');
        }
        [$local, $domain] = [$m[1], $m[2]];
        $row = self::requireDomain($domain);
        if (MailService::getAccountByEmail($email)) {
            return ['status' => 'ya_existe', 'email' => $email];
        }
        self::guardWritable();

        $quota = array_key_exists('quota_mb', $args) ? max(0, (int)$args['quota_mb']) : (int)Settings::get('mail_default_quota_mb', '1024');
        $given = (string)($args['password'] ?? '');
        if ($given !== '' && strlen($given) < 8) {
            throw new \InvalidArgumentException('La contraseña debe tener al menos 8 caracteres.');
        }
        $plan = ['email' => $email, 'display_name' => (string)($args['display_name'] ?? ''), 'quota_mb' => $quota,
            'password_mode' => $given !== '' ? 'la indicada (queda en el historial del chat: cámbiala luego desde el panel)' : 'se generará y se verá una vez en Ajustes → MCP → Credenciales pendientes'];
        if (empty($args['apply'])) {
            return ['status' => 'plan', 'apply' => false] + $plan;
        }

        $password = $given !== '' ? $given : McpCredentials::generate();
        MailService::createAccount((int)$row['id'], $local, $password, [
            'display_name' => (string)($args['display_name'] ?? ''),
            'quota_mb' => $quota,
        ]);
        LogService::log('mail.account.create', $email, "Mailbox created via MCP (quota: {$quota}MB)");
        if ($given === '') {
            $host = self::mailHostFor($row);
            McpCredentials::store('mail', $email, $password, ['imap' => "{$host}:993 SSL/TLS", 'smtp' => "{$host}:587 STARTTLS o 465 SSL/TLS", 'usuario' => $email]);
        }
        unset($password, $given);
        return ['status' => 'creado', 'email' => $email, 'quota_mb' => $quota,
            'password_mode' => $plan['password_mode'],
            'client_settings' => 'Servidor ' . self::mailHostFor($row) . ' — IMAP 993 SSL/TLS, SMTP 465 SSL/TLS, usuario = email completo.'];
    }

    /** Compatibilidad: Ajustes → MCP ahora usa McpCredentials::pending(). */
    public static function pendingCredentials(): array
    {
        return McpCredentials::pending();
    }

    // ── mail_alias_create ────────────────────────────────────────────────

    private static function aliasCreate(array $args): array
    {
        $source = strtolower(trim((string)($args['source'] ?? '')));
        // Una o varias direcciones separadas por coma, espacio o punto y coma (se guardan unidas por comas).
        $destList = array_values(array_unique(array_filter(preg_split('/[\s,;]+/', strtolower(trim((string)($args['destination'] ?? '')))) ?: [])));
        $dest = implode(',', $destList);
        if (!preg_match('/^([^@]*)@(.+)$/', $source, $m) || !preg_match(self::DOMAIN_RE, $m[2]) || ($m[1] !== '' && !preg_match(self::LOCAL_RE, $m[1]))) {
            throw new \InvalidArgumentException('source no válido: usa alias@dominio o @dominio para el catch-all.');
        }
        if (!$destList) {
            throw new \InvalidArgumentException('destination debe ser una dirección de correo válida.');
        }
        foreach ($destList as $d) {
            if (!filter_var($d, FILTER_VALIDATE_EMAIL)) {
                throw new \InvalidArgumentException("destination debe ser una dirección de correo válida (o varias separadas por comas): {$d}");
            }
        }
        $catchall = $m[1] === '';
        $row = self::requireDomain($m[2]);

        $current = \MuseDockPanel\Database::fetchAll("SELECT source, destination, is_catchall FROM mail_aliases WHERE mail_domain_id = :i", ['i' => $row['id']]);
        foreach ($current as $a) {
            if ($a['source'] === $source && $a['destination'] === $dest) {
                return ['status' => 'ya_existe', 'source' => $source, 'destination' => $dest];
            }
        }
        if (!$catchall && MailService::getAccountByEmail($source)) {
            $warn = "Ya existe un buzón {$source}: el alias hará que además se reenvíe a {$dest}.";
        }
        $replaces = $catchall ? array_values(array_filter($current, fn($a) => !empty($a['is_catchall']) && $a['is_catchall'] !== 'f')) : [];
        self::guardWritable();

        $plan = ['source' => $source, 'destination' => $dest, 'catch_all' => $catchall,
            'replaces_catch_all' => $replaces ? array_map(fn($a) => "{$a['source']} → {$a['destination']}", $replaces) : null,
            'warning' => $warn ?? null];
        if (empty($args['apply'])) {
            return ['status' => 'plan', 'apply' => false] + $plan;
        }
        MailService::createAlias((int)$row['id'], $source, $dest, $catchall);
        LogService::log('mail.alias.create', $source, "Alias {$source} -> {$dest}" . ($catchall ? ' (catch-all)' : '') . ' via MCP');
        return ['status' => 'creado'] + $plan;
    }

    // ── mail_alias_update / mail_alias_delete / mail_mailbox_delete ─────

    /** Valida "alias@dominio" o "@dominio" y devuelve [source, dominio(fila), filas del alias]. */
    private static function aliasLookup(string $raw): array
    {
        $source = strtolower(trim($raw));
        if (!preg_match('/^([^@]*)@(.+)$/', $source, $m) || !preg_match(self::DOMAIN_RE, $m[2]) || ($m[1] !== '' && !preg_match(self::LOCAL_RE, $m[1]))) {
            throw new \InvalidArgumentException('source no válido: usa alias@dominio o @dominio para el catch-all.');
        }
        $row = self::requireDomain($m[2]);
        $rows = \MuseDockPanel\Database::fetchAll(
            "SELECT id, source, destination, is_catchall, is_active FROM mail_aliases WHERE mail_domain_id = :d AND lower(source) = :s ORDER BY id",
            ['d' => (int)$row['id'], 's' => $source]
        );
        return [$source, $row, $rows];
    }

    private static function isTrue(mixed $v): bool
    {
        return in_array($v, [true, 't', 'true', 1, '1'], true);
    }

    /** Alias (de cualquier dominio) que entregan correo a $addr, sin contar los que se llaman igual. */
    private static function aliasesPointingTo(string $addr): array
    {
        $addr = strtolower($addr);
        $rows = \MuseDockPanel\Database::fetchAll(
            "SELECT source, destination, is_catchall FROM mail_aliases WHERE destination ILIKE :p AND lower(source) <> :a ORDER BY source",
            ['p' => '%' . $addr . '%', 'a' => $addr]
        );
        $out = [];
        foreach ($rows as $r) {
            if (in_array($addr, MailService::parseAddressList((string)$r['destination'])['valid'], true)) {
                $out[] = $r['source'] . ' → ' . $r['destination'] . (self::isTrue($r['is_catchall']) ? ' (catch-all)' : '');
            }
        }
        return $out;
    }

    private static function duplicateAliasesError(string $source, array $rows): \RuntimeException
    {
        $list = implode(' | ', array_map(static fn($r) => $r['source'] . ' → ' . $r['destination'], $rows));
        return new \RuntimeException("Hay " . count($rows) . " alias con el nombre {$source} ({$list}). Borra los que sobran con mail_alias_delete indicando su destination.");
    }

    private static function aliasUpdate(array $args): array
    {
        [$source, , $rows] = self::aliasLookup((string)($args['source'] ?? ''));
        if (!$rows) {
            throw new \RuntimeException("No existe el alias {$source}. Para crearlo, mail_alias_create.");
        }
        if (count($rows) > 1) {
            throw self::duplicateAliasesError($source, $rows);
        }
        $al = $rows[0];
        $parsed = MailService::parseAddressList((string)($args['destination'] ?? ''));
        if ($parsed['invalid']) {
            throw new \InvalidArgumentException('Dirección no válida: ' . implode(', ', $parsed['invalid']));
        }
        if (!$parsed['valid']) {
            throw new \InvalidArgumentException('destination no puede quedar vacío (para quitarlo, mail_alias_delete).');
        }
        $new = implode(',', $parsed['valid']);
        $active = array_key_exists('active', $args) ? (bool)$args['active'] : self::isTrue($al['is_active'] ?? true);

        $warnings = [];
        $isMailbox = !self::isTrue($al['is_catchall']) && MailService::getAccountByEmail($source);
        if ($isMailbox) {
            $wasCopy = MailService::copiesFromDestination($source, (string)$al['destination']) !== null;
            $isCopy = in_array($source, $parsed['valid'], true);
            if ($wasCopy && !$isCopy) {
                $warnings[] = "{$source} es un buzón y dejará de quedarse su correo: todo se reenviará a {$new}. Para que se lo quede y además copie, incluye {$source} en destination.";
            } elseif ($isCopy) {
                $copies = MailService::copiesFromDestination($source, $new) ?? [];
                $warnings[] = $copies ? "Alias de copia: el correo se queda en el buzón y se copia a " . implode(', ', $copies) . '.' : "Solo apunta al propio buzón: sin copias (mejor mail_alias_delete).";
            }
        }
        foreach ($parsed['valid'] as $d) {
            if ($d === $source && !$isMailbox) {
                $warnings[] = "{$source} no es un buzón: apuntarse a sí mismo no entrega en ningún sitio.";
            }
        }
        self::guardWritable();
        $plan = ['source' => $source, 'antes' => $al['destination'], 'despues' => $new,
            'activo' => $active, 'sin_cambios' => $al['destination'] === $new && self::isTrue($al['is_active'] ?? true) === $active,
            'avisos' => $warnings ?: null];
        if (empty($args['apply'])) {
            return ['status' => 'plan', 'apply' => false] + $plan;
        }
        MailService::updateAlias((int)$al['id'], $new, $active);
        LogService::log('mail.alias.update', $source, "Alias {$source}: {$al['destination']} -> {$new}" . ($active ? '' : ' (pausado)') . ' via MCP');
        return ['status' => 'cambiado'] + $plan;
    }

    private static function aliasDelete(array $args): array
    {
        [$source, $dom, $rows] = self::aliasLookup((string)($args['source'] ?? ''));
        if (!$rows) {
            throw new \RuntimeException("No existe el alias {$source}.");
        }
        $want = trim((string)($args['destination'] ?? ''));
        if ($want !== '') {
            $wantList = MailService::parseAddressList($want)['valid'];
            sort($wantList);
            $rows = array_values(array_filter($rows, static function ($r) use ($wantList) {
                $l = MailService::parseAddressList((string)$r['destination'])['valid'];
                sort($l);
                return $l === $wantList;
            }));
            if (!$rows) {
                throw new \RuntimeException("{$source} no tiene ningún alias con destino {$want}.");
            }
        }
        if (count($rows) > 1) {
            throw self::duplicateAliasesError($source, $rows);
        }
        $al = $rows[0];
        $all = \MuseDockPanel\Database::fetchAll(
            "SELECT id, destination FROM mail_aliases WHERE mail_domain_id = :d AND lower(source) = :s AND id <> :i ORDER BY id",
            ['d' => (int)$dom['id'], 's' => $source, 'i' => (int)$al['id']]
        );

        $catchall = self::isTrue($al['is_catchall']);
        if ($catchall) {
            $after = "Sin catch-all: el correo a direcciones de {$dom['domain']} que no existan rebotará.";
        } elseif ($all) {
            $after = 'Quedan ' . count($all) . " alias más con ese nombre: el correo seguirá yendo a " . implode(' y ', array_column($all, 'destination')) . '.';
        } elseif (MailService::getAccountByEmail($source)) {
            $copies = MailService::copiesFromDestination($source, (string)$al['destination']);
            $after = $copies !== null
                ? "{$source} es un buzón: sigue recibiendo su correo; dejan de enviarse copias" . ($copies ? ' a ' . implode(', ', $copies) : '') . '.'
                : "{$source} es un buzón: su correo volverá a quedarse en él (ya no se reenviará a {$al['destination']}).";
        } else {
            $ca = \MuseDockPanel\Database::fetchOne(
                "SELECT destination FROM mail_aliases WHERE mail_domain_id = :d AND is_catchall = true AND COALESCE(is_active, true) LIMIT 1",
                ['d' => (int)$dom['id']]
            );
            $after = $ca ? "El correo a {$source} irá al catch-all ({$ca['destination']})." : "El correo a {$source} rebotará (no hay buzón ni catch-all).";
        }
        $pointing = self::aliasesPointingTo($source);
        self::guardWritable();
        $plan = ['source' => $source, 'destination' => $al['destination'], 'catch_all' => $catchall,
            'que_pasara' => $after,
            'otros_alias_que_apuntan_aqui' => $pointing ?: null];
        if (empty($args['apply'])) {
            return ['status' => 'plan', 'apply' => false] + $plan;
        }
        MailService::deleteAlias((int)$al['id']);
        // La réplica guarda un alias por nombre y borra por nombre: si en el master quedan otros con el
        // mismo nombre, se le vuelve a mandar el que queda (idempotente).
        if ($all) {
            MailService::updateAlias((int)$all[0]['id'], (string)$all[0]['destination']);
        }
        LogService::log('mail.alias.delete', $source, "Alias {$source} -> {$al['destination']} borrado via MCP");
        return ['status' => 'borrado'] + $plan;
    }

    private static function mailboxDelete(array $args): array
    {
        $email = strtolower(trim((string)($args['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('email no válido.');
        }
        $acc = MailService::getAccountByEmail($email);
        if (!$acc) {
            throw new \RuntimeException("No existe el buzón {$email}.");
        }

        // Correos en TODAS las carpetas (papelera incluida)
        $messages = null;
        if (trim((string)shell_exec('command -v doveadm 2>/dev/null')) !== '') {
            $st = trim((string)shell_exec('doveadm -f tab mailbox status -u ' . escapeshellarg($email) . " -t 'messages' '*' 2>/dev/null"));
            $lines = preg_split('/\R/', $st) ?: [];
            if (count($lines) >= 2 && ctype_digit(trim($lines[1]))) {
                $messages = (int)trim($lines[1]);
            }
        }

        $pointing = self::aliasesPointingTo($email);
        $own = \MuseDockPanel\Database::fetchAll(
            "SELECT id, destination FROM mail_aliases WHERE mail_domain_id = :d AND lower(source) = :s AND is_catchall = false ORDER BY id",
            ['d' => (int)$acc['mail_domain_id'], 's' => $email]
        );
        $ownPlan = [];
        foreach ($own as $o) {
            $copies = MailService::copiesFromDestination($email, (string)$o['destination']);
            if ($copies === null) {
                $ownPlan[] = ['id' => (int)$o['id'], 'do' => 'keep', 'text' => "El alias {$email} → {$o['destination']} se queda: el correo seguirá llegando allí."];
            } elseif ($copies) {
                $ownPlan[] = ['id' => (int)$o['id'], 'do' => 'forward', 'dest' => implode(',', $copies), 'text' => "El alias de copia pasa a reenviar a " . implode(', ', $copies) . ' (antes de borrar el buzón, para que no se pierda nada).'];
            } else {
                $ownPlan[] = ['id' => (int)$o['id'], 'do' => 'delete', 'text' => "Se borra el alias {$email} → {$o['destination']} (apuntaría a un buzón que ya no existe)."];
            }
        }

        $blocked = [];
        if ($messages === null && empty($args['confirm_messages'])) {
            $blocked[] = 'No se pudo contar los correos del buzón: confirma con confirm_messages=true si de verdad se puede borrar.';
        } elseif ($messages > 0 && empty($args['confirm_messages'])) {
            $blocked[] = "El buzón tiene {$messages} correos (en alguna carpeta, papelera incluida). Revísalo en el webmail o confirma con confirm_messages=true (se perderán).";
        }
        if ($pointing && empty($args['aliases_ok'])) {
            $blocked[] = 'Hay alias que le entregan correo y rebotaría: cámbialos antes (mail_alias_update) o confirma con aliases_ok=true.';
        }
        $warnings = [];
        if (str_starts_with($email, 'web-')) {
            $warnings[] = 'Parece la cuenta SMTP de una web (web-…): esa web dejará de poder enviar correo.';
        }
        $isRoot = !function_exists('posix_geteuid') || posix_geteuid() === 0;
        if (!$isRoot) {
            $blocked[] = 'Este MCP corre sin root: no podría borrar la carpeta del buzón. Usa el MCP HTTP del panel.';
        }
        self::guardWritable();

        $plan = ['email' => $email, 'correos' => $messages, 'alias_que_le_entregan' => $pointing ?: null,
            'sus_alias' => $ownPlan ? array_column($ownPlan, 'text') : null,
            'avisos' => $warnings ?: null, 'bloqueado' => $blocked ?: null];
        if (empty($args['apply'])) {
            return ['status' => 'plan', 'apply' => false] + $plan;
        }
        if ($blocked) {
            throw new \RuntimeException('No se borra: ' . implode(' ', $blocked));
        }
        foreach ($ownPlan as $p) {
            if ($p['do'] === 'forward') {
                MailService::updateAlias($p['id'], $p['dest']);
            } elseif ($p['do'] === 'delete') {
                MailService::deleteAlias($p['id']);
            }
        }
        MailService::deleteAccount((int)$acc['id']);
        LogService::log('mail.account.delete', $email, 'Buzón borrado via MCP' . ($messages ? " ({$messages} correos, confirmado)" : ''));
        return ['status' => 'borrado'] + $plan;
    }

    // ── mail_sender_map_apply ────────────────────────────────────────────

    private static function senderMapApply(array $args): array
    {
        self::guardWritable();
        $cf = '/etc/postfix/pgsql-sender-login.cf';
        $txt = is_file($cf) && is_readable($cf) ? (string)file_get_contents($cf) : '';
        $already = str_contains($txt, 'WITH RECURSIVE');
        $plan = [
            'fichero' => $cf,
            'ya_aplicado' => $txt === '' ? 'desconocido (el panel no puede leer el fichero)' : $already,
            'whitelist_dominios' => MailPolicyService::whitelistEnabled(),
            'efecto' => 'Cada buzón activo con envío permitido podrá enviar como sí mismo y como los alias concretos que le lleguen (catch-all excluido). Copia del fichero anterior, recarga de Postfix y prueba con postmap; si falla, se restaura sola.',
        ];
        // Escribe en /etc/postfix y recarga Postfix: sin root (p. ej. mcp-stdio con un usuario normal) no se puede
        $isRoot = !function_exists('posix_geteuid') || posix_geteuid() === 0;
        $plan['puede_aplicar_desde_aqui'] = $isRoot ?: 'no: este MCP corre sin root; usa el MCP HTTP del panel o guarda una política desde Correo';
        if (empty($args['apply'])) {
            return ['status' => 'plan', 'apply' => false] + $plan;
        }
        if (!$isRoot) {
            throw new \RuntimeException('Este MCP corre sin root y no puede escribir en /etc/postfix ni recargar Postfix. No se ha cambiado nada: aplícalo desde el MCP HTTP del panel o guardando una política en Correo.');
        }
        $res = MailPolicyService::reapplySenderMap();
        LogService::log('mail.policy', 'sender-map', 'Mapa de remitentes reaplicado via MCP: ' . ($res['ok'] ? 'ok' : 'fallo'));
        if (!$res['ok']) {
            throw new \RuntimeException($res['output'] . (!empty($res['rolled_back']) ? ' (se ha restaurado la copia anterior)' : ''));
        }
        return ['status' => 'hecho', 'comprobado_con' => $res['probe'], 'detalle' => $res['output']] + $plan;
    }

    // ── mail_domain_verify ───────────────────────────────────────────────

    private static function dig(string $type, string $name, string $resolver): array
    {
        $out = (string)shell_exec('timeout 6 dig +short +time=2 +tries=1 ' . escapeshellarg($type) . ' ' . escapeshellarg($name) . ' @' . escapeshellarg($resolver) . ' 2>/dev/null');
        return array_values(array_filter(array_map('trim', explode("\n", $out))));
    }

    private static function domainVerify(array $args): array
    {
        $domain = self::domainArg($args);
        $row = self::requireDomain($domain);
        $exp = self::expectedRecords($row);
        $checks = [];

        foreach (['1.1.1.1', '8.8.8.8'] as $res) {
            $mx = array_map(fn($l) => self::hostNorm(preg_replace('/^\d+\s+/', '', $l)), self::dig('MX', $domain, $res));
            $checks["mx@{$res}"] = ['ok' => $mx === [self::hostNorm($exp['mx']['content'])], 'found' => $mx, 'expected' => [$exp['mx']['content']]];
        }
        $spf = array_values(array_filter(array_map([self::class, 'txtNorm'], self::dig('TXT', $domain, '1.1.1.1')), fn($v) => str_starts_with(strtolower($v), 'v=spf1')));
        // Igual que mail_dns_publish: vale cualquier SPF que autorice a este servidor
        // (mx o su ip4), aunque autorice también a otros remitentes.
        $spfTerms = count($spf) === 1 ? (preg_split('/\s+/', strtolower($spf[0])) ?: []) : [];
        $spfIp = preg_match('/ip4:(\S+)/', $exp['spf']['content'], $ipm) ? $ipm[1] : '';
        $spfOk = count($spf) === 1 && (array_intersect(['mx', '+mx'], $spfTerms) || ($spfIp !== '' && in_array("ip4:{$spfIp}", $spfTerms, true)));
        $spfNote = count($spf) > 1 ? 'Hay más de un SPF: los receptores lo tratan como error.' : null;
        if ($spfOk && in_array('include:_spf.mx.cloudflare.net', $spfTerms, true) && !array_filter(self::dig('MX', $domain, '1.1.1.1'), fn($l) => str_contains($l, '.mx.cloudflare.net'))) {
            $spfNote = 'Sobra include:_spf.mx.cloudflare.net (era del Email Routing de Cloudflare, ya no se usa). No molesta; se puede quitar.';
        }
        $checks['spf'] = ['ok' => $spfOk, 'found' => $spf, 'expected' => 'que autorice a este servidor (' . $exp['spf']['content'] . ')', 'note' => $spfNote];
        $dmarc = array_values(array_filter(array_map([self::class, 'txtNorm'], self::dig('TXT', "_dmarc.{$domain}", '1.1.1.1')), fn($v) => str_starts_with(strtolower($v), 'v=dmarc1')));
        $checks['dmarc'] = ['ok' => count($dmarc) === 1, 'found' => $dmarc, 'expected' => $exp['dmarc']['content']];
        if (isset($exp['dkim'])) {
            $dk = array_map([self::class, 'txtNorm'], self::dig('TXT', $exp['dkim']['name'], '1.1.1.1'));
            $pubFound = preg_match('/p=([A-Za-z0-9+\/=]+)/', str_replace(' ', '', implode('', $dk)), $pm) ? $pm[1] : '';
            $checks['dkim'] = ['ok' => $pubFound !== '' && $pubFound === (string)$row['dkim_public_key'],
                'name' => $exp['dkim']['name'], 'found' => $pubFound ? substr($pubFound, 0, 24) . '…' : null,
                'note' => $pubFound && $pubFound !== (string)$row['dkim_public_key'] ? 'La clave publicada NO coincide con la del panel.' : null];
            $selTk = (string)($row['dkim_selector'] ?: 'default');
            $keyFile = \MuseDockPanel\Services\MailService::dkimKeyFile($domain, $selTk);
            // Con -k se compara la clave PRIVADA de este servidor con el DNS; sin -k solo se comprueba que el registro está bien escrito
            $tk = (string)shell_exec('timeout 10 opendkim-testkey -d ' . escapeshellarg($domain) . ' -s ' . escapeshellarg($selTk)
                . (is_file($keyFile) ? ' -k ' . escapeshellarg($keyFile) : '') . ' -vvv 2>&1');
            $verdict = \MuseDockPanel\Services\MailService::testkeyVerdict($tk);
            $checks['opendkim_testkey'] = ['ok' => $verdict === 'ok' && is_file($keyFile),
                'output' => trim(implode(' | ', array_slice(array_filter(explode("\n", $tk)), -2))) ?: 'sin salida (¿opendkim-tools instalado? ¿permisos?)',
                'note' => $verdict === 'mismatch' ? 'La clave PRIVADA de este servidor NO es la del DNS (keys do not match): el correo sale con dkim=fail.'
                    : (!is_file($keyFile) ? 'No se encuentra la clave privada en ' . $keyFile . ': solo se ha comprobado el registro del DNS.'
                    : (str_contains($tk, 'key not secure') ? '"key not secure" = sin DNSSEC; es normal y no afecta.' : null))];
        } else {
            $checks['dkim'] = ['ok' => false, 'note' => 'El dominio no tiene clave DKIM en el panel.'];
        }
        $hostIp = gethostbyname($exp['mx']['content']);
        $checks['mail_host_resolves'] = ['ok' => filter_var($hostIp, FILTER_VALIDATE_IP) !== false, 'host' => $exp['mx']['content'], 'ip' => $hostIp];

        $failed = array_keys(array_filter($checks, fn($c) => empty($c['ok'])));
        return ['domain' => $domain, 'all_ok' => !$failed, 'failed' => $failed, 'checks' => $checks,
            'hint' => $failed ? 'Si acabas de publicar el DNS, espera unos minutos (TTL/propagación) y repite.' : 'Todo correcto: el dominio recibe y firma correo en este servidor.'];
    }
}
