<?php
namespace MuseDockPanel\Controllers;

use MuseDockPanel\Database;
use MuseDockPanel\Flash;
use MuseDockPanel\Router;
use MuseDockPanel\Settings;
use MuseDockPanel\View;
use MuseDockPanel\Services\LogService;
use MuseDockPanel\Services\MailService;
use MuseDockPanel\Services\ClusterService;
use MuseDockPanel\Services\WebmailService;

class MailController
{
    private const OPENDKIM_MILTER_SOCKET = 'unix:/run/opendkim/opendkim.sock';

    private static function isSlave(): bool
    {
        $role = Settings::get('cluster_role', '');
        if ($role === '' || $role === 'standalone') $role = \MuseDockPanel\Env::get('PANEL_ROLE', 'standalone');
        return $role === 'slave';
    }

    private function relayLogPerPageFromRequest(): int
    {
        $value = (int)($_POST['relay_log_per_page'] ?? $_GET['relay_log_per_page'] ?? 25);
        return in_array($value, [25, 100, 200, 500, 1000], true) ? $value : 25;
    }

    private function relayLogPageFromRequest(): int
    {
        return max(1, (int)($_POST['relay_log_page'] ?? $_GET['relay_log_page'] ?? 1));
    }

    private function redirectQueueWithRelayLogState(?int $forcedPage = null): void
    {
        $query = [
            'tab' => 'queue',
            'relay_log_page' => $forcedPage !== null ? max(1, $forcedPage) : $this->relayLogPageFromRequest(),
            'relay_log_per_page' => $this->relayLogPerPageFromRequest(),
        ];
        Router::redirect('/mail?' . http_build_query($query));
    }

    // ═══════════════════════════════════════════════════════════
    // ─── Dashboard / Overview ────────────────────────────────
    // ═══════════════════════════════════════════════════════════

    /** GET (JSON): IP de salida, DNS inverso y nombre de envío de ESTE servidor. Solo lee. */
    public function heloCheck(): void
    {
        header('Content-Type: application/json');
        echo json_encode(\MuseDockPanel\Services\MailHeloService::check() + ['configured' => \MuseDockPanel\Services\MailHeloService::name()]);
    }

    /** POST: nombre de envío (smtp_helo_name) de ESTE servidor. No se copia a los demás. */
    public function heloSave(): void
    {
        $r = \MuseDockPanel\Services\MailHeloService::set((string)($_POST['mail_helo_name'] ?? ''));
        Flash::set(!empty($r['ok']) ? 'success' : 'error', !empty($r['ok'])
            ? 'Nombre de envío guardado' . (!empty($r['changed']) ? ' y aplicado en Postfix.' : '.')
            : (string)$r['error']);
        Router::redirect('/mail?tab=antispam');
    }

    /**
     * POST: relé de salida (modo y relés). Se guarda aquí y, en el master, se copia a sus
     * nodos. Contraseña vacía = conservar la guardada.
     */
    public function outboundRelaySave(): void
    {
        $relays = [];
        foreach ((array)($_POST['relay_host'] ?? []) as $i => $host) {
            $relays[] = ['label' => $_POST['relay_label'][$i] ?? '', 'host' => $host, 'port' => $_POST['relay_port'][$i] ?? 587,
                'user' => $_POST['relay_user'][$i] ?? '', 'pass' => $_POST['relay_pass'][$i] ?? '', 'tls' => $_POST['relay_tls'][$i] ?? 'starttls'];
        }
        $r = \MuseDockPanel\Services\MailOutboundRelayService::save((string)($_POST['relay_mode'] ?? 'off'), $relays);
        if (empty($r['ok'])) {
            Flash::set('error', (string)($r['error'] ?? 'No se pudo guardar'));
            Router::redirect('/mail?tab=antispam');
            return;
        }
        $copied = Settings::get('cluster_role', '') === 'master' ? \MuseDockPanel\Services\MailOutboundRelayService::pushToNodes() : [];
        $msg = 'Relé de salida guardado.' . (!empty($r['message']) ? ' ' . $r['message'] . '.' : '') . (!empty($r['error']) ? ' ERROR: ' . $r['error'] : '');
        if ($copied) {
            $msg .= ' Copiado a: ' . implode(', ', array_map(static fn($n, $v) => "{$n} ({$v})", array_keys($copied), $copied)) . '.';
        }
        Flash::set(!empty($r['error']) ? 'warning' : 'success', $msg);
        Router::redirect('/mail?tab=antispam');
    }

    public function index(): void
    {
        if (!isset($_GET['tab']) && empty($_GET['setup'])) {
            Router::redirect('/mail?tab=general');
            return;
        }

        $clusterRole = Settings::get('cluster_role', '');
        if ($clusterRole === '') $clusterRole = \MuseDockPanel\Env::get('PANEL_ROLE', 'standalone');

        $stats = MailService::getStats();
        $domains = MailService::getDomains();
        $mailNodes = MailService::getMailNodes();
        $mailHealthByNode = MailService::getLatestMailHealthByNode();
        $mailHealthAlerts = MailService::getMailHealthAlerts();
        $mailMode = MailService::getCurrentMailMode();
        $smtpConfig = MailService::getSmtpConfig(false);
        $adminEmail = $this->currentAdminEmail();
        $testSendProfile = MailService::resolveTestFromAddress('recommended', (string)($smtpConfig['from_address'] ?? ''), $adminEmail);
        $requestedTab = (string)($_GET['tab'] ?? '');
        $deliverabilityRequested = $requestedTab === 'deliverability';
        $deliverabilityRunChecks = $deliverabilityRequested && !empty($_SESSION['mail_deliverability_check_once']);
        unset($_SESSION['mail_deliverability_check_once']);
        $deliverabilityRows = $deliverabilityRequested
            ? MailService::getDeliverabilityRows($deliverabilityRunChecks)
            : [];
        $internalSmtpToken = MailService::getInternalSmtpToken(true);
        $relayDomains = MailService::getRelayDomains();
        $relayUsers = MailService::getRelayUsers();
        $relayLogPerPage = (int)($_GET['relay_log_per_page'] ?? 25);
        $relayLogPerPageAllowed = [25, 100, 200, 500, 1000];
        if (!in_array($relayLogPerPage, $relayLogPerPageAllowed, true)) {
            $relayLogPerPage = 25;
        }
        $relayLogPage = ($mailMode === 'relay')
            ? MailService::getRelayLogPage((int)($_GET['relay_log_page'] ?? 1), $relayLogPerPage, !empty($_GET['relay_log_all']))
            : ['entries' => [], 'total' => 0, 'page' => 1, 'per_page' => $relayLogPerPage, 'pages' => 1];
        $relayLogs = $relayLogPage['entries'];
        $relayQueue = ($mailMode === 'relay') ? MailService::getMailQueueEntries(200) : [];
        $mailDeliveryStats = MailService::getDeliveryLogStats();
        $mailMigrations = MailService::getMailMigrations(8);
        $webmailConfig = WebmailService::config();
        $webmailProviders = WebmailService::providers();
        $webmailInstallStatus = WebmailService::installStatus();
        $relayNewCredentials = $_SESSION['relay_new_credentials'] ?? null;
        unset($_SESSION['relay_new_credentials']);

        // Slaves cannot setup mail — only show read-only data
        $showSetup = false;
        $clusterNodes = [];
        if ($clusterRole !== 'slave') {
            $showSetup = ($_GET['setup'] ?? '') === '1';
            $clusterNodes = ClusterService::getNodes();
        }

        $mailLocalConfigured = Settings::get('mail_local_configured', '') === '1';
        $mailLocalHostname   = Settings::get('mail_local_hostname', '');
        $localMailRepairStatus = $clusterRole !== 'slave' ? $this->getLocalMailRepairStatus() : [];
        $mailSetupPrefill = $clusterRole !== 'slave' ? $this->buildMailSetupPrefill($clusterNodes) : [];
        // For a slave: the state of its mail backup-replica (services + dsync).
        $slaveMailReplica = $clusterRole === 'slave' ? MailService::slaveMailReplicaStatus() : [];

        View::render('mail/index', [
            'layout'              => 'main',
            'pageTitle'           => 'Mail',
            'stats'               => $stats,
            'domains'             => $domains,
            'mailNodes'           => $mailNodes,
            'mailHealthByNode'    => $mailHealthByNode,
            'mailHealthAlerts'    => $mailHealthAlerts,
            'showSetup'           => $showSetup,
            'clusterNodes'        => $clusterNodes,
            'mailLocalConfigured' => $mailLocalConfigured,
            'mailLocalHostname'   => $mailLocalHostname,
            'localMailRepairStatus' => $localMailRepairStatus,
            'clusterRole'         => $clusterRole,
            'mailMode'            => $mailMode,
            'smtpConfig'          => $smtpConfig,
            'adminEmail'          => $adminEmail,
            'testSendProfile'     => $testSendProfile,
            'deliverabilityRows'  => $deliverabilityRows,
            'internalSmtpToken'   => $internalSmtpToken,
            'relayDomains'        => $relayDomains,
            'relayUsers'          => $relayUsers,
            'relayLogs'           => $relayLogs,
            'relayLogPage'        => $relayLogPage,
            'relayQueue'          => $relayQueue,
            'mailDeliveryStats'   => $mailDeliveryStats,
            'mailMigrations'      => $mailMigrations,
            'webmailConfig'       => $webmailConfig,
            'webmailProviders'    => $webmailProviders,
            'webmailInstallStatus'=> $webmailInstallStatus,
            'relayNewCredentials' => $relayNewCredentials,
            'mailSetupPrefill'    => $mailSetupPrefill,
            'slaveMailReplica'    => $slaveMailReplica,
        ]);
    }

    // ═══════════════════════════════════════════════════════════
    // ─── Mail Domains ────────────────────────────────────────
    // ═══════════════════════════════════════════════════════════

    public function domainCreate(): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave. Solo el Master puede crear dominios de mail.');
            Router::redirect('/mail');
            return;
        }

        if (MailService::getCurrentMailMode() !== 'full') {
            Flash::set('warning', 'Los Mail Domains son solo para buzones en modo Correo Completo. En Relay Privado usa Mail > Relay > Dominios autorizados.');
            Router::redirect('/mail?tab=relay');
            return;
        }

        $customers = Database::fetchAll("SELECT id, name, email FROM customers WHERE status = 'active' ORDER BY name");
        $mailNodes = MailService::getMailNodes();
        $mailCreateAvailable = $this->hasMailBackendAvailable();

        // Dominios que ya son webs del panel (principal, extra, alias/redirección),
        // para avisar en el formulario y proponer su cliente.
        $hostingMap = [];
        $rows = Database::fetchAll(
            "SELECT lower(h.domain) AS d, h.id, h.domain, h.customer_id, 'principal' AS kind FROM hosting_accounts h WHERE h.status != 'deleted'
             UNION ALL
             SELECT lower(hd.domain), h.id, h.domain, h.customer_id, 'dominio extra' FROM hosting_domains hd JOIN hosting_accounts h ON h.id = hd.account_id WHERE h.status != 'deleted'
             UNION ALL
             SELECT lower(da.domain), h.id, h.domain, h.customer_id, CASE WHEN da.type = 'redirect' THEN 'redirección' ELSE 'alias' END
               FROM hosting_domain_aliases da JOIN hosting_accounts h ON h.id = da.hosting_account_id WHERE h.status != 'deleted'"
        );
        foreach ($rows as $r) {
            $hostingMap[$r['d']] ??= ['id' => (int)$r['id'], 'domain' => $r['domain'], 'customer_id' => $r['customer_id'] !== null ? (int)$r['customer_id'] : null, 'kind' => $r['kind']];
        }

        View::render('mail/domain-create', [
            'layout'    => 'main',
            'pageTitle' => 'Mail - New Domain',
            'customers' => $customers,
            'hostingMap' => $hostingMap,
            'mailNodes' => $mailNodes,
            'mailCreateAvailable' => $mailCreateAvailable,
            'mailCreateBlockedReason' => $mailCreateAvailable
                ? ''
                : 'No hay servidor de correo operativo (ni local ni nodo remoto online). Configuralo primero en Mail > Infra.',
        ]);
    }

    public function domainStore(): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave.');
            Router::redirect('/mail');
            return;
        }

        if (MailService::getCurrentMailMode() !== 'full') {
            Flash::set('warning', 'No se crean buzones en este modo. En Relay Privado autoriza el dominio desde Mail > Relay.');
            Router::redirect('/mail?tab=relay');
            return;
        }

        if (!$this->hasMailBackendAvailable()) {
            Flash::set('error', 'No puedes crear dominios de mail: no hay servidor de correo operativo (ni local ni nodo remoto online).');
            Router::redirect('/mail/domains/create');
            return;
        }

        $domain = strtolower(trim($_POST['domain'] ?? ''));
        $customerId = !empty($_POST['customer_id']) ? (int)$_POST['customer_id'] : null;
        $mailNodeId = !empty($_POST['mail_node_id']) ? (int)$_POST['mail_node_id'] : null;
        $maxAccounts = (int)($_POST['max_accounts'] ?? 0);

        if (empty($domain)) {
            Flash::set('error', 'El dominio es obligatorio.');
            Router::redirect('/mail/domains/create');
            return;
        }

        // Validate domain format
        if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*\.[a-z]{2,}$/', $domain)) {
            Flash::set('error', 'Formato de dominio no valido.');
            Router::redirect('/mail/domains/create');
            return;
        }

        $existing = MailService::getDomainByName($domain);
        if ($existing) {
            Flash::set('error', "El dominio {$domain} ya existe.");
            Router::redirect('/mail/domains/create');
            return;
        }

        // Si el dominio ya es una web del panel, el correo aparecerá también en su
        // ficha de hosting; sin cliente elegido, hereda el del hosting.
        $hosting = MailService::hostingForDomain($domain);
        if ($hosting && $customerId === null && !empty($hosting['customer_id'])) {
            $customerId = (int)$hosting['customer_id'];
        }

        try {
            $id = MailService::createDomain($domain, $customerId, $mailNodeId, [
                'max_accounts' => $maxAccounts,
            ]);
            LogService::log('mail.domain.create', $domain, "Mail domain created" . ($mailNodeId ? " on node #{$mailNodeId}" : '')
                . ($hosting ? " (hosting {$hosting['domain']}, {$hosting['kind']})" : ''));
            Flash::set('success', "Dominio de mail {$domain} creado."
                . ($hosting ? " Este dominio también es una web del panel (hosting {$hosting['domain']}, {$hosting['kind']}): su correo se ve también en la ficha del hosting." : ''));
            Router::redirect('/domains/dns-sync?created=1&scope=mail&domain=' . rawurlencode($domain));
        } catch (\Throwable $e) {
            Flash::set('error', 'Error: ' . $e->getMessage());
            Router::redirect('/mail/domains/create');
        }
    }

    private function hasMailBackendAvailable(): bool
    {
        if (Settings::get('mail_local_configured', '') === '1') {
            return true;
        }

        foreach (MailService::getMailNodes() as $node) {
            if ((string)($node['status'] ?? '') === 'online') {
                return true;
            }
        }

        return false;
    }

    private function buildMailSetupPrefill(array $clusterNodes): array
    {
        $mailMode = MailService::getCurrentMailMode();
        $setupNodeIdRaw = trim((string)Settings::get('mail_setup_node_id', 'local'));
        $setupNodeId = ctype_digit($setupNodeIdRaw) ? (int)$setupNodeIdRaw : 0;
        $setupMode = $setupNodeId > 0 ? 'remote' : 'local';

        $nodeById = [];
        foreach ($clusterNodes as $node) {
            $id = (int)($node['id'] ?? 0);
            if ($id > 0) {
                $nodeById[$id] = $node;
            }
        }
        if ($setupMode === 'remote' && !isset($nodeById[$setupNodeId])) {
            $setupMode = 'local';
            $setupNodeId = 0;
        }

        $targetLabel = 'Este servidor (local)';
        if ($setupMode === 'remote' && isset($nodeById[$setupNodeId])) {
            $targetLabel = (string)($nodeById[$setupNodeId]['name'] ?? ('Nodo #' . $setupNodeId));
        }

        return [
            'setup_mode' => $setupMode,
            'node_id' => $setupNodeId,
            'target_label' => $targetLabel,
            'mail_mode' => $mailMode,
            'mail_hostname' => trim((string)(
                Settings::get('mail_local_hostname', '')
                ?: Settings::get('mail_hostname', '')
                ?: Settings::get('mail_setup_hostname', '')
            )),
            'outbound_domain' => trim((string)Settings::get('mail_outbound_domain', '')),
            'wireguard_ip' => trim((string)Settings::get('mail_relay_wireguard_ip', '')),
            'wireguard_cidr' => trim((string)Settings::get('mail_relay_wireguard_cidr', \MuseDockPanel\Services\WireGuardService::vpnCidr('10.10.70.0/24'))),
            'relay_public_ip' => trim((string)Settings::get('mail_relay_public_ip', '')),
            'ssl_mode' => trim((string)Settings::get('mail_ssl_mode', 'letsencrypt')) ?: 'letsencrypt',
            'smtp_host' => trim((string)Settings::get('mail_smtp_host', '')),
            'smtp_port' => trim((string)Settings::get('mail_smtp_port', '587')) ?: '587',
            'smtp_encryption' => trim((string)Settings::get('mail_smtp_encryption', 'tls')) ?: 'tls',
            'smtp_user' => trim((string)Settings::get('mail_smtp_user', '')),
            'smtp_password' => $this->decryptSetting('mail_smtp_password_enc'),
            'from_address' => trim((string)Settings::get('mail_from_address', '')),
            'from_name' => trim((string)Settings::get('mail_from_name', '')),
            'relay_host' => trim((string)Settings::get('mail_relay_host', '')),
            'relay_port' => trim((string)Settings::get('mail_relay_port', '587')) ?: '587',
            'relay_user' => trim((string)Settings::get('mail_relay_user', '')),
            'relay_password' => $this->decryptSetting('mail_relay_password_enc'),
            'fallback_smtp_host' => trim((string)Settings::get('mail_relay_fallback_host', '')),
            'fallback_smtp_port' => trim((string)Settings::get('mail_relay_fallback_port', '587')) ?: '587',
            'fallback_smtp_user' => trim((string)Settings::get('mail_relay_fallback_user', '')),
            'fallback_smtp_password' => $this->decryptSetting('mail_relay_fallback_password_enc'),
        ];
    }

    private function decryptSetting(string $key): string
    {
        $enc = trim((string)Settings::get($key, ''));
        if ($enc === '') {
            return '';
        }

        try {
            return (string)\MuseDockPanel\Services\ReplicationService::decryptPassword($enc);
        } catch (\Throwable) {
            return '';
        }
    }

    /** GET (JSON): buzones y alias de un dominio, para la ventana rápida de la lista. */
    public function domainSummary(array $params): void
    {
        header('Content-Type: application/json');
        $id = (int)($params['id'] ?? 0);
        $domain = MailService::getDomain($id);
        if (!$domain) {
            echo json_encode(['ok' => false, 'error' => 'Dominio no encontrado']);
            return;
        }
        $mailboxes = Database::fetchAll(
            "SELECT id, email, display_name, status, quota_mb, used_mb, last_login_at FROM mail_accounts WHERE mail_domain_id = :d ORDER BY email",
            ['d' => $id]
        );
        // Correos y tamaño reales (Dovecot); el used_mb de la base no se mantiene al día.
        $usage = MailService::cachedUsage(array_column($mailboxes, 'email'));
        foreach ($mailboxes as &$m) {
            $m = array_merge($m, $usage[$m['email']] ?? []);
            $m['webmail'] = WebmailService::loginUrl((string)$m['email']);
        }
        unset($m);
        $aliases = Database::fetchAll(
            "SELECT source, destination, is_catchall, is_active FROM mail_aliases WHERE mail_domain_id = :d ORDER BY is_catchall DESC, source",
            ['d' => $id]
        );
        echo json_encode(['ok' => true, 'domain' => $domain['domain'], 'mailboxes' => $mailboxes, 'aliases' => $aliases], JSON_UNESCAPED_UNICODE);
    }

    /** POST (JSON): actualizar ya el uso de los buzones de un dominio (botón de la ficha). */
    public function domainUsageRefresh(array $params): void
    {
        header('Content-Type: application/json');
        $id = (int)($params['id'] ?? 0);
        if (!MailService::getDomain($id)) {
            echo json_encode(['ok' => false, 'error' => 'Dominio no encontrado']);
            return;
        }
        $emails = array_column(MailService::getAccounts($id), 'email');
        $n = MailService::refreshUsage($emails);
        echo json_encode(['ok' => true, 'updated' => $n]);
    }

    public function domainShow(array $params): void
    {
        $domain = MailService::getDomain((int)$params['id']);
        if (!$domain) {
            Flash::set('error', 'Dominio no encontrado.');
            Router::redirect('/mail');
            return;
        }

        $accounts = MailService::getAccounts((int)$params['id']);
        // Uso real (Dovecot) GUARDADO: lo pone al día el cluster-worker cada 30 min o el
        // botón de actualizar; la página no pregunta a Dovecot en cada carga.
        $usage = MailService::cachedUsage(array_column($accounts, 'email'));
        foreach ($accounts as &$acc) {
            $acc = array_merge($acc, $usage[$acc['email']] ?? []);
        }
        unset($acc);
        $aliases = MailService::getAliases((int)$params['id']);
        // Copias de cada buzón (alias de copia + la copy_to antigua) para el icono de la lista
        $aliasBySource = [];
        foreach ($aliases as $al) {
            if (!in_array($al['is_catchall'], [true, 't', 'true', 1, '1'], true)) {
                $aliasBySource[strtolower((string)$al['source'])][] = (string)$al['destination'];
            }
        }
        foreach ($accounts as &$acc) {
            $em = strtolower((string)$acc['email']);
            $own = $aliasBySource[$em] ?? [];
            $copies = count($own) === 1 ? (MailService::copiesFromDestination($em, $own[0]) ?? []) : [];
            $legacy = strtolower(trim((string)($acc['copy_to'] ?? '')));
            if ($legacy !== '' && !in_array($legacy, $copies, true)) {
                $copies[] = $legacy;
            }
            $acc['copies'] = $copies;
        }
        unset($acc);
        $dnsRecords = MailService::getDnsRecords((int)$params['id']);

        View::render('mail/domain-show', [
            'layout'     => 'main',
            'pageTitle'  => 'Mail - ' . $domain['domain'],
            'domain'     => $domain,
            'accounts'   => $accounts,
            'aliases'    => $aliases,
            'dnsRecords' => $dnsRecords,
            'readOnly'   => self::isSlave(),
        ]);
    }

    public function domainDelete(array $params): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave.');
            Router::redirect('/mail');
            return;
        }

        $domain = MailService::getDomain((int)$params['id']);
        if (!$domain) {
            Flash::set('error', 'Dominio no encontrado.');
            Router::redirect('/mail');
            return;
        }

        MailService::deleteDomain((int)$params['id']);
        LogService::log('mail.domain.delete', $domain['domain'], 'Mail domain deleted');
        Flash::set('success', "Dominio {$domain['domain']} eliminado.");
        Router::redirect('/mail');
    }

    public function domainRegenerateDkim(array $params): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave. La gestion de mail se realiza desde el master.');
            Router::redirect('/mail');
            return;
        }

        $domain = MailService::getDomain((int)$params['id']);
        if (!$domain) {
            Flash::set('error', 'Dominio no encontrado.');
            Router::redirect('/mail');
            return;
        }

        $result = MailService::generateDkim((int)$params['id']);
        if ($result['ok']) {
            // Enqueue DKIM key update on mail node or execute locally
            $dkimPayload = [
                'domain'           => $domain['domain'],
                'dkim_selector'    => $result['selector'],
                'dkim_private_key' => MailService::getDkimPrivateKey((int)$params['id']),
            ];
            if ($domain['mail_node_id']) {
                ClusterService::enqueue((int)$domain['mail_node_id'], 'mail_create_domain', $dkimPayload);
            } elseif (Settings::get('mail_local_configured', '') === '1') {
                MailService::nodeCreateDomain($dkimPayload);
            }
            LogService::log('mail.dkim.regenerate', $domain['domain'], 'DKIM key regenerated');
            Flash::set('success', 'Clave DKIM regenerada. Actualiza el registro DNS.');
        } else {
            Flash::set('error', 'Error: ' . ($result['error'] ?? 'Unknown'));
        }
        Router::redirect('/mail/domains/' . $params['id']);
    }

    // ═══════════════════════════════════════════════════════════
    // ─── Mail Accounts (Mailboxes) ──────────────────────────
    // ═══════════════════════════════════════════════════════════

    public function accountCreate(array $params): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave.');
            Router::redirect('/mail');
            return;
        }

        $domain = MailService::getDomain((int)$params['id']);
        if (!$domain) {
            Flash::set('error', 'Dominio no encontrado.');
            Router::redirect('/mail');
            return;
        }

        $customers = Database::fetchAll("SELECT id, name, email FROM customers WHERE status = 'active' ORDER BY name");
        $hostingAccounts = Database::fetchAll("SELECT id, domain, username FROM hosting_accounts WHERE status = 'active' ORDER BY domain");

        View::render('mail/account-create', [
            'layout'          => 'main',
            'pageTitle'       => 'Mail - New Account',
            'domain'          => $domain,
            'customers'       => $customers,
            'hostingAccounts' => $hostingAccounts,
        ]);
    }

    public function accountStore(array $params): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave.');
            Router::redirect('/mail');
            return;
        }

        $domainId = (int)$params['id'];
        $localPart = strtolower(trim($_POST['local_part'] ?? ''));
        $password = $_POST['password'] ?? '';
        $displayName = trim($_POST['display_name'] ?? '');
        $quotaMb = (int)($_POST['quota_mb'] ?? Settings::get('mail_default_quota_mb', '1024'));
        $customerId = !empty($_POST['customer_id']) ? (int)$_POST['customer_id'] : null;
        $accountId = !empty($_POST['account_id']) ? (int)$_POST['account_id'] : null;

        if (empty($localPart) || empty($password)) {
            Flash::set('error', 'Usuario y contraseña son obligatorios.');
            Router::redirect("/mail/domains/{$domainId}/accounts/create");
            return;
        }

        // Validate local part
        if (!preg_match('/^[a-z0-9]([a-z0-9._-]*[a-z0-9])?$/', $localPart)) {
            Flash::set('error', 'Formato de usuario no valido. Solo letras, numeros, puntos, guiones.');
            Router::redirect("/mail/domains/{$domainId}/accounts/create");
            return;
        }

        if (strlen($password) < 8) {
            Flash::set('error', 'La contraseña debe tener al menos 8 caracteres.');
            Router::redirect("/mail/domains/{$domainId}/accounts/create");
            return;
        }

        try {
            $id = MailService::createAccount($domainId, $localPart, $password, [
                'display_name' => $displayName,
                'quota_mb'     => $quotaMb,
                'customer_id'  => $customerId,
                'account_id'   => $accountId,
            ]);

            $domain = MailService::getDomain($domainId);
            $email = $localPart . '@' . ($domain['domain'] ?? '');
            LogService::log('mail.account.create', $email, "Mailbox created (quota: {$quotaMb}MB)");
            Flash::set('success', "Buzon {$email} creado.");
            Router::redirect("/mail/domains/{$domainId}");
        } catch (\Throwable $e) {
            Flash::set('error', 'Error: ' . $e->getMessage());
            Router::redirect("/mail/domains/{$domainId}/accounts/create");
        }
    }

    public function accountEdit(array $params): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave. La gestion de mail se realiza desde el master.');
            Router::redirect('/mail');
            return;
        }

        $account = MailService::getAccount((int)$params['account_id']);
        if (!$account) {
            Flash::set('error', 'Cuenta no encontrada.');
            Router::redirect('/mail');
            return;
        }

        $customers = Database::fetchAll("SELECT id, name, email FROM customers WHERE status = 'active' ORDER BY name");

        View::render('mail/account-edit', [
            'layout'    => 'main',
            'pageTitle' => 'Mail - Edit ' . $account['email'],
            'account'   => $account,
            'copies'    => MailService::getMailboxCopies($account),
            'usage'     => MailService::cachedUsage([$account['email']])[$account['email']] ?? null,
            'webmailUrl' => WebmailService::loginUrl((string)$account['email']),
            'customers' => $customers,
        ]);
    }

    public function accountUpdate(array $params): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave.');
            Router::redirect('/mail');
            return;
        }

        $accountId = (int)$params['account_id'];
        $account = MailService::getAccount($accountId);
        if (!$account) {
            Flash::set('error', 'Cuenta no encontrada.');
            Router::redirect('/mail');
            return;
        }

        $data = [
            'display_name' => trim($_POST['display_name'] ?? ''),
            'quota_mb'     => (int)($_POST['quota_mb'] ?? $account['quota_mb']),
            'status'       => $_POST['status'] ?? $account['status'],
            'autoresponder_enabled' => !empty($_POST['autoresponder_enabled']),
            'autoresponder_subject' => trim((string)($_POST['autoresponder_subject'] ?? '')),
            'autoresponder_body' => trim((string)($_POST['autoresponder_body'] ?? '')),
        ];

        // «Enviar copia a…»: vacío o una o varias direcciones válidas. Se valida antes de guardar nada;
        // se aplica después (alias de copia), no por la columna copy_to.
        $copyRaw = null;
        if (array_key_exists('copy_to', $_POST)) {
            $copyRaw = trim((string)$_POST['copy_to']);
            $bad = MailService::parseAddressList($copyRaw)['invalid'];
            if ($bad) {
                Flash::set('error', 'Dirección de copia no válida: ' . implode(', ', $bad) . '. No se ha cambiado nada.');
                Router::redirect("/mail/accounts/{$accountId}/edit");
                return;
            }
        }

        if (!empty($_POST['password']) || !empty($_POST['password_confirm'])) {
            if (strlen((string)($_POST['password'] ?? '')) < 8) {
                Flash::set('error', 'La contraseña debe tener al menos 8 caracteres.');
                Router::redirect("/mail/accounts/{$accountId}/edit");
                return;
            }
            // Doble campo: si viene la confirmación, debe coincidir (evita fijar una
            // contraseña con una errata que luego nadie sabe).
            if (array_key_exists('password_confirm', $_POST)
                && !hash_equals((string)$_POST['password'], (string)$_POST['password_confirm'])) {
                Flash::set('error', 'Las contraseñas no coinciden. No se ha cambiado nada.');
                Router::redirect("/mail/accounts/{$accountId}/edit");
                return;
            }
            $data['password'] = $_POST['password'];
        }

        MailService::updateAccount($accountId, $data);

        $copyError = null;
        if ($copyRaw !== null) {
            try {
                MailService::setMailboxCopies($accountId, $copyRaw);
            } catch (\Throwable $e) {
                $copyError = $e->getMessage();
            }
        }

        // Send policy (anti-abuse) — applied DB-live via the sender map.
        \MuseDockPanel\Services\MailPolicyService::setMailboxPolicy($accountId, [
            'send_mode'           => $_POST['send_mode'] ?? null,
            'rate_limit_per_hour' => $_POST['rate_limit_per_hour'] ?? null,
            'can_send'            => isset($_POST['can_send']),
        ]);
        // Refresh the Postfix sender-login map so mode/can_send changes take effect.
        \MuseDockPanel\Services\MailPolicyService::installSenderPolicy(self::mailDbCfg());

        LogService::log('mail.account.update', $account['email'], 'Mailbox updated');
        if ($copyError !== null) {
            Flash::set('error', "Buzon {$account['email']} actualizado, pero las copias NO se han cambiado: {$copyError}");
            Router::redirect("/mail/accounts/{$accountId}/edit");
            return;
        }
        Flash::set('success', "Buzon {$account['email']} actualizado.");
        Router::redirect("/mail/domains/{$account['mail_domain_id']}");
    }

    public function accountDelete(array $params): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave.');
            Router::redirect('/mail');
            return;
        }

        $accountId = (int)$params['account_id'];
        $account = MailService::getAccount($accountId);
        if (!$account) {
            Flash::set('error', 'Cuenta no encontrada.');
            Router::redirect('/mail');
            return;
        }

        $domainId = $account['mail_domain_id'];
        MailService::deleteAccount($accountId);
        LogService::log('mail.account.delete', $account['email'], 'Mailbox deleted');
        Flash::set('success', "Buzon {$account['email']} eliminado.");
        Router::redirect("/mail/domains/{$domainId}");
    }

    // ═══════════════════════════════════════════════════════════
    // ─── Mail Aliases ────────────────────────────────────────
    // ═══════════════════════════════════════════════════════════

    public function aliasStore(array $params): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave.');
            Router::redirect('/mail');
            return;
        }

        $domainId = (int)$params['id'];
        $source = strtolower(trim($_POST['source'] ?? ''));
        $destination = strtolower(trim($_POST['destination'] ?? ''));
        $isCatchall = isset($_POST['is_catchall']);

        if (empty($source) || empty($destination)) {
            Flash::set('error', 'Origen y destino son obligatorios.');
            Router::redirect("/mail/domains/{$domainId}");
            return;
        }

        try {
            MailService::createAlias($domainId, $source, $destination, $isCatchall);
            LogService::log('mail.alias.create', "{$source} -> {$destination}", 'Mail alias created');
            Flash::set('success', "Alias {$source} -> {$destination} creado.");
        } catch (\Throwable $e) {
            Flash::set('error', 'Error: ' . $e->getMessage());
        }
        Router::redirect("/mail/domains/{$domainId}");
    }

    /**
     * POST: borrar varios buzones o alias de un dominio a la vez (casillas de la ficha).
     * Exige la contraseña del administrador y solo toca elementos de ESE dominio.
     */
    public function bulkDelete(array $params): void
    {
        $domainId = (int)$params['id'];
        $back = "/mail/domains/{$domainId}";
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave.');
            Router::redirect($back);
            return;
        }
        $adminId = (int)($_SESSION['panel_user']['id'] ?? 0);
        $admin = $adminId ? Database::fetchOne('SELECT password_hash FROM panel_admins WHERE id = :id', ['id' => $adminId]) : null;
        if (!$admin || !password_verify((string)($_POST['admin_password'] ?? ''), (string)$admin['password_hash'])) {
            Flash::set('error', 'Contraseña de administrador incorrecta: no se ha borrado nada.');
            Router::redirect($back);
            return;
        }
        $type = ($_POST['type'] ?? '') === 'accounts' ? 'accounts' : 'aliases';
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])))));
        if (!$ids) {
            Flash::set('error', 'No has seleccionado nada.');
            Router::redirect($back);
            return;
        }
        $table = $type === 'accounts' ? 'mail_accounts' : 'mail_aliases';
        $col = $type === 'accounts' ? 'email' : 'source';
        $done = [];
        foreach ($ids as $id) {
            $row = Database::fetchOne("SELECT id, {$col} AS name FROM {$table} WHERE id = :id AND mail_domain_id = :d", ['id' => $id, 'd' => $domainId]);
            if (!$row) {
                continue;   // no es de este dominio: no se toca
            }
            try {
                $type === 'accounts' ? MailService::deleteAccount($id) : MailService::deleteAlias($id);
                $done[] = (string)$row['name'];
            } catch (\Throwable $e) {
                LogService::log('mail.bulk-delete', (string)$row['name'], 'Error: ' . $e->getMessage());
            }
        }
        LogService::log($type === 'accounts' ? 'mail.account.delete' : 'mail.alias.delete', 'varios', 'Borrado en grupo (' . count($done) . '): ' . implode(', ', $done));
        Flash::set($done ? 'success' : 'error', $done
            ? ($type === 'accounts' ? 'Buzones' : 'Alias') . ' borrados (' . count($done) . '): ' . implode(', ', $done)
            : 'No se ha borrado nada.');
        Router::redirect($back);
    }

    public function aliasUpdate(array $params): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave.');
            Router::redirect('/mail');
            return;
        }
        $domainId = (int)$params['id'];
        try {
            $active = isset($_POST['active']) ? $_POST['active'] === '1' : null;
            $r = MailService::updateAlias((int)$params['alias_id'], (string)($_POST['destination'] ?? ''), $active);
            $state = $r['was_active'] === $r['active'] ? '' : ($r['active'] ? '; reactivado' : '; PAUSADO');
            LogService::log('mail.alias.update', $r['source'], "Destino: {$r['old']} → {$r['new']}{$state}");
            Flash::set('success', "Alias {$r['source']} → {$r['new']}" . ($r['active'] ? '' : ' (pausado: no reenvía)') . '.');
        } catch (\Throwable $e) {
            Flash::set('error', 'No se pudo cambiar el alias: ' . $e->getMessage());
        }
        Router::redirect("/mail/domains/{$domainId}");
    }

    public function aliasDelete(array $params): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave.');
            Router::redirect('/mail');
            return;
        }

        $domainId = (int)$params['id'];
        MailService::deleteAlias((int)$params['alias_id']);
        LogService::log('mail.alias.delete', "Alias #{$params['alias_id']}", 'Mail alias deleted');
        Flash::set('success', 'Alias eliminado.');
        Router::redirect("/mail/domains/{$domainId}");
    }

    // ═══════════════════════════════════════════════════════════
    // ─── Mail Node Health ────────────────────────────────────
    // ═══════════════════════════════════════════════════════════

    public function nodeHealth(): void
    {
        header('Content-Type: application/json');

        $mailNodes = MailService::getMailNodes();
        $results = [];

        foreach ($mailNodes as $node) {
            $results[] = MailService::checkMailNodeHealth((int)$node['id']);
        }

        echo json_encode(['ok' => true, 'nodes' => $results]);
        exit;
    }

    public function repairLocal(): void
    {
        $ajax = $this->isJsonRequest();
        $repairStatus = $this->getLocalMailRepairStatus();

        if (self::isSlave()) {
            if ($ajax) {
                $this->jsonResponse(['ok' => false, 'error' => 'Este servidor es Slave. Repara el mail desde el nodo donde esta instalado o desde el master.'], 403);
                return;
            }
            Flash::set('error', 'Este servidor es Slave. Repara el mail desde el nodo donde esta instalado o desde el master.');
            Router::redirect('/mail?tab=infra');
            return;
        }

        if (!View::verifyCsrf()) {
            if ($ajax) {
                $this->jsonResponse(['ok' => false, 'error' => 'Token CSRF invalido. Recarga la pagina e intentalo de nuevo.'], 419);
                return;
            }
            Flash::set('error', 'Token CSRF invalido.');
            Router::redirect('/mail?tab=infra');
            return;
        }

        if (empty($repairStatus['repair_available'])) {
            $msg = 'No hay instalacion local de mail detectada en este nodo. Se bloquea la reparacion para evitar cambios no deseados.';
            if ($ajax) {
                $this->jsonResponse(['ok' => false, 'error' => $msg, 'status' => $repairStatus], 409);
                return;
            }
            Flash::set('warning', $msg);
            Router::redirect('/mail?tab=infra');
            return;
        }

        $adminPassword = (string)($_POST['admin_password'] ?? '');
        if (!$this->verifyAdminPassword($adminPassword)) {
            if ($ajax) {
                $this->jsonResponse(['ok' => false, 'error' => 'Password de admin incorrecta.'], 403);
                return;
            }
            Flash::set('error', 'Password de admin incorrecta.');
            Router::redirect('/mail?tab=infra');
            return;
        }

        try {
            $result = $this->repairLocalMailInstall();
        } catch (\Throwable $e) {
            $result = [
                'ok' => false,
                'messages' => ['Excepcion interna: ' . $e->getMessage()],
            ];
        }

        if ($ajax) {
            $this->jsonResponse([
                'ok' => (bool)($result['ok'] ?? false),
                'message' => ($result['ok'] ?? false)
                    ? 'Instalacion local de mail reparada.'
                    : 'No se pudo reparar mail local.',
                'messages' => $result['messages'] ?? [],
                'status' => $this->getLocalMailRepairStatus(),
            ], ($result['ok'] ?? false) ? 200 : 500);
            return;
        }

        if ($result['ok']) {
            Flash::set('success', 'Instalacion local de mail reparada: ' . implode('; ', $result['messages']));
        } else {
            Flash::set('error', 'No se pudo reparar mail local: ' . implode('; ', $result['messages']));
        }

        Router::redirect('/mail?tab=infra');
    }

    private function getLocalMailRepairStatus(): array
    {
        $postfixActive = $this->systemctlIsActive('postfix');
        $opendkimActive = $this->systemctlIsActive('opendkim');
        $postfixInstalled = trim((string)shell_exec('command -v postfix 2>/dev/null')) !== ''
            || is_file('/etc/postfix/main.cf');
        $opendkimInstalled = trim((string)shell_exec('command -v opendkim 2>/dev/null')) !== ''
            || is_file('/etc/opendkim.conf');
        $configured = Settings::get('mail_local_configured', '') === '1';
        $enabled = Settings::get('mail_enabled', '') === '1';
        $mailMode = MailService::getCurrentMailMode();
        $relayIp = trim((string)Settings::get('mail_relay_wireguard_ip', ''));
        $relayIpAssigned = ($mailMode === 'relay' && $relayIp !== '') ? $this->localIpv4IsAssigned($relayIp) : null;

        $partial = !$configured && (
            ($postfixInstalled && $opendkimInstalled)
            || $opendkimInstalled
            || $enabled
            || trim((string)Settings::get('mail_setup_hostname', '')) !== ''
            || trim((string)Settings::get('mail_hostname', '')) !== ''
        );

        $needsRepair = $partial
            || ($configured && (!$postfixActive || !$opendkimActive))
            || ($mailMode === 'relay' && $relayIpAssigned === false);
        $repairAvailable = $configured || $postfixInstalled || $opendkimInstalled;

        return [
            'configured' => $configured,
            'partial' => $partial,
            'needs_repair' => $needsRepair,
            'repair_available' => $repairAvailable,
            'postfix_installed' => $postfixInstalled,
            'opendkim_installed' => $opendkimInstalled,
            'postfix_active' => $postfixActive,
            'opendkim_active' => $opendkimActive,
            'relay_ip' => $relayIp,
            'relay_ip_assigned' => $relayIpAssigned,
            'hostname' => trim((string)(Settings::get('mail_local_hostname', '') ?: Settings::get('mail_hostname', '') ?: Settings::get('mail_setup_hostname', ''))),
        ];
    }

    private function repairLocalMailInstall(): array
    {
        $messages = [];
        $errors = [];
        $run = function (string $label, string $cmd) use (&$messages, &$errors): bool {
            $output = [];
            $code = 0;
            exec($cmd . ' 2>&1', $output, $code);
            $text = trim(implode("\n", $output));
            if ($code === 0) {
                $messages[] = "{$label}: OK";
                return true;
            }
            $errors[] = "{$label}: " . ($text !== '' ? $text : "exit {$code}");
            return false;
        };

        $run('paquetes', 'DEBIAN_FRONTEND=noninteractive apt-get install -y postfix opendkim opendkim-tools sasl2-bin libsasl2-modules ca-certificates openssl');
        $run('stop opendkim', 'systemctl stop opendkim || true');

        @mkdir('/run/opendkim', 0755, true);
        @chown('/run/opendkim', 'opendkim');
        @chgrp('/run/opendkim', 'opendkim');
        @chmod('/run/opendkim', 0755);

        @mkdir('/etc/tmpfiles.d', 0755, true);
        file_put_contents('/etc/tmpfiles.d/opendkim.conf', "d /run/opendkim 0755 opendkim opendkim -\n");

        @mkdir('/etc/systemd/system/opendkim.service.d', 0755, true);
        file_put_contents(
            '/etc/systemd/system/opendkim.service.d/runtime.conf',
            "[Service]\nType=simple\nUser=opendkim\nGroup=opendkim\nRuntimeDirectory=opendkim\nRuntimeDirectoryMode=0755\nPIDFile=\nExecStart=\nExecStart=/usr/sbin/opendkim -f -x /etc/opendkim.conf\n"
        );

        @mkdir('/etc/opendkim/keys', 0700, true);
        foreach (['/etc/opendkim/key.table', '/etc/opendkim/signing.table'] as $file) {
            if (!is_file($file)) {
                @touch($file);
            }
        }
        if (!is_file('/etc/opendkim/trusted.hosts')) {
            $cidr = trim((string)Settings::get('mail_relay_wireguard_cidr', \MuseDockPanel\Services\WireGuardService::vpnCidr('10.10.70.0/24')));
            file_put_contents('/etc/opendkim/trusted.hosts', "127.0.0.1\n::1\nlocalhost\n{$cidr}\n");
        }

        $conf = is_file('/etc/opendkim.conf') ? (string)file_get_contents('/etc/opendkim.conf') : '';
        if ($conf === '') {
            $conf = "Syslog yes\nUMask 007\nMode s\nCanonicalization relaxed/simple\nKeyTable /etc/opendkim/key.table\nSigningTable refile:/etc/opendkim/signing.table\nExternalIgnoreList /etc/opendkim/trusted.hosts\nInternalHosts /etc/opendkim/trusted.hosts\nSocket local:/run/opendkim/opendkim.sock\nOversignHeaders From\n";
        }
        if (preg_match('/^Socket\s+.*/m', $conf)) {
            $conf = preg_replace('/^Socket\s+.*/m', 'Socket local:/run/opendkim/opendkim.sock', $conf);
        } else {
            $conf .= "\nSocket local:/run/opendkim/opendkim.sock\n";
        }
        $conf = preg_replace('/^UserID\s+.*\n?/m', '', $conf);
        file_put_contents('/etc/opendkim.conf', $conf);
        file_put_contents('/etc/default/opendkim', "SOCKET=\"local:/run/opendkim/opendkim.sock\"\n");

        $run('permisos opendkim', 'chown -R opendkim:opendkim /etc/opendkim /run/opendkim');
        $run('postfix en grupo opendkim', 'usermod -aG opendkim postfix || true');
        $this->ensureOpenDkimMiltersConfigured($run);
        if (MailService::getCurrentMailMode() === 'relay') {
            $run('limpiar relayhost antiguo', "postconf -e 'relayhost ='");
            $run('limpiar transport antiguo', "postconf -e 'transport_maps ='");
            $run('limpiar smtp_sasl saliente', "postconf -e 'smtp_sasl_auth_enable = no'");
            $run('limpiar smtp_sasl_password_maps', "postconf -e 'smtp_sasl_password_maps ='");
            $run('limpiar smtp_sasl_security_options', "postconf -e 'smtp_sasl_security_options ='");
            $run('eliminar mapas relay antiguos', 'rm -f /etc/postfix/transport /etc/postfix/transport.db /etc/postfix/sasl_passwords /etc/postfix/sasl_passwords.db /etc/cron.d/musedock-relay-health');
        }
        $run('systemd reload', 'systemctl daemon-reload');
        $run('reset opendkim', 'systemctl reset-failed opendkim || true');
        $run('restart opendkim', 'systemctl restart opendkim');
        $run('restart postfix', 'systemctl restart postfix');

        $postfixActive = $this->systemctlIsActive('postfix');
        $opendkimActive = $this->systemctlIsActive('opendkim');
        if ($postfixActive && $opendkimActive) {
            $hostname = trim((string)(Settings::get('mail_local_hostname', '') ?: Settings::get('mail_hostname', '') ?: Settings::get('mail_setup_hostname', '')));
            if ($hostname === '') {
                $hostname = trim((string)shell_exec('hostname -f 2>/dev/null')) ?: trim((string)shell_exec('hostname 2>/dev/null'));
            }
            Settings::set('mail_local_configured', '1');
            Settings::set('mail_node_configured', '1');
            Settings::set('mail_enabled', '1');
            if ($hostname !== '') {
                Settings::set('mail_local_hostname', $hostname);
                Settings::set('mail_hostname', $hostname);
            }
            LogService::log('mail.repair_local', 'local', 'Mail local repair completed');
            return ['ok' => true, 'messages' => array_merge($messages, ['postfix activo', 'opendkim activo'])];
        }

        if (!$postfixActive) $errors[] = 'postfix no quedo activo';
        if (!$opendkimActive) $errors[] = 'opendkim no quedo activo';
        LogService::log('mail.repair_local_failed', 'local', implode('; ', $errors));
        return ['ok' => false, 'messages' => array_merge($messages, $errors)];
    }

    private function normalizeMiltersWithOpenDkim(string $value): string
    {
        $parts = array_values(array_filter(array_map(static function (string $part): string {
            return trim($part);
        }, explode(',', $value)), static function (string $part): bool {
            return $part !== '';
        }));

        $normalized = [];
        foreach ($parts as $part) {
            $key = strtolower($part);
            if (!isset($normalized[$key])) {
                $normalized[$key] = $part;
            }
        }

        $opendkimLower = strtolower(self::OPENDKIM_MILTER_SOCKET);
        if (!isset($normalized[$opendkimLower])) {
            // Put OpenDKIM first to ensure signing path is always present.
            $normalized = [$opendkimLower => self::OPENDKIM_MILTER_SOCKET] + $normalized;
        }

        return implode(',', array_values($normalized));
    }

    private function ensureOpenDkimMiltersConfigured(callable $run): void
    {
        $currentSmtpd = trim((string)shell_exec('postconf -h smtpd_milters 2>/dev/null'));
        $currentNonSmtpd = trim((string)shell_exec('postconf -h non_smtpd_milters 2>/dev/null'));

        $targetSmtpd = $this->normalizeMiltersWithOpenDkim($currentSmtpd);
        $targetNonSmtpd = $this->normalizeMiltersWithOpenDkim($currentNonSmtpd);

        $run('postfix milter_default_action', "postconf -e 'milter_default_action = accept'");
        $run('postfix milter_protocol', "postconf -e 'milter_protocol = 6'");
        $run('postfix smtpd_milters', 'postconf -e ' . escapeshellarg('smtpd_milters = ' . $targetSmtpd));
        $run('postfix non_smtpd_milters', 'postconf -e ' . escapeshellarg('non_smtpd_milters = ' . $targetNonSmtpd));
    }

    private function systemctlIsActive(string $service): bool
    {
        if (!preg_match('/^[a-zA-Z0-9_.@-]+$/', $service)) {
            return false;
        }

        exec('systemctl is-active --quiet ' . escapeshellarg($service), $out, $code);
        return $code === 0;
    }

    private function localIpv4IsAssigned(string $ip): bool
    {
        $output = (string)shell_exec('ip -o -4 addr show 2>/dev/null');
        foreach (explode("\n", $output) as $line) {
            if (preg_match_all('/\binet\s+(\d{1,3}(?:\.\d{1,3}){3})\//', $line, $matches)) {
                foreach ($matches[1] as $assignedIp) {
                    if ($assignedIp === $ip) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function isJsonRequest(): bool
    {
        return ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest'
            || str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
    }

    private function jsonResponse(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function relayDomainStore(): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave.');
            Router::redirect('/mail?tab=relay');
            return;
        }

        try {
            $result = MailService::createRelayDomain((string)($_POST['domain'] ?? ''));
        } catch (\Throwable $e) {
            LogService::log('mail.relay_domain.create_failed', (string)($_POST['domain'] ?? ''), $e->getMessage());
            $result = ['ok' => false, 'error' => $e->getMessage()];
        }
        if ($result['ok'] ?? false) {
            Flash::set('success', 'Dominio relay creado. Revisa los TXT DKIM/SPF/DMARC en Entregabilidad.');
        } else {
            Flash::set('error', $result['error'] ?? 'No se pudo crear el dominio relay.');
        }
        Router::redirect('/mail?tab=relay');
    }

    public function relayDomainRefresh(array $params): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave.');
            Router::redirect('/mail?tab=relay');
            return;
        }

        $result = MailService::refreshRelayDomain((int)$params['id']);
        if ($result['ok'] ?? false) {
            $status = (string)($result['status'] ?? 'pending');
            $msg = $status === 'active'
                ? 'DNS del dominio relay validado y BD sincronizada (active).'
                : 'DNS refrescado y BD sincronizada, pero el dominio sigue pending.';
            Flash::set($status === 'active' ? 'success' : 'warning', $msg);
        } else {
            Flash::set('error', $result['error'] ?? 'Error verificando DNS.');
        }
        $tab = (string)($_POST['tab'] ?? 'relay');
        Router::redirect('/mail?tab=' . (in_array($tab, ['relay', 'deliverability'], true) ? $tab : 'relay'));
    }

    public function relayDomainsRefreshAll(): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave.');
            Router::redirect('/mail?tab=relay');
            return;
        }

        $result = MailService::refreshAllRelayDomains();
        $updated = (int)($result['updated'] ?? 0);
        $active = (int)($result['active'] ?? 0);
        $pending = (int)($result['pending'] ?? 0);
        if ($result['ok'] ?? false) {
            $message = sprintf(
                'Refresco DNS + BD completado: %d dominio(s), %d active, %d pending.',
                $updated,
                $active,
                $pending
            );
            if ($pending > 0) {
                $firstPending = $result['pending_domains'][0] ?? [];
                $pendingDomain = (string)($firstPending['domain'] ?? '');
                $missing = is_array($firstPending['missing'] ?? null) ? implode(', ', $firstPending['missing']) : '';
                if ($pendingDomain !== '') {
                    $message .= ' Ejemplo pendiente: ' . $pendingDomain . ($missing !== '' ? (' (faltan: ' . $missing . ').') : '.');
                }
                Flash::set('warning', $message);
            } else {
                Flash::set('success', $message);
            }
        } else {
            $firstError = (string)(($result['errors'][0]['error'] ?? '') ?: 'Error desconocido');
            Flash::set(
                'warning',
                sprintf(
                    'Sincronizacion parcial DNS + BD: %d actualizados, %d errores. Primer error: %s',
                    $updated,
                    count($result['errors'] ?? []),
                    $firstError
                )
            );
        }

        $tab = (string)($_POST['tab'] ?? 'relay');
        $anchor = in_array($tab, ['relay', 'deliverability'], true) ? $tab : 'relay';
        Router::redirect('/mail?tab=' . $anchor);
    }

    public function deliverabilityCheck(): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave.');
            Router::redirect('/mail?tab=deliverability');
            return;
        }

        $mode = MailService::getCurrentMailMode();
        if ($mode === 'relay') {
            $result = MailService::refreshAllRelayDomains();
            $updated = (int)($result['updated'] ?? 0);
            $active = (int)($result['active'] ?? 0);
            $pending = (int)($result['pending'] ?? 0);
            // Trigger one live render pass after refresh so A/PTR/blacklists are shown,
            // not only the deferred SPF/DKIM/DMARC snapshot from BD.
            $_SESSION['mail_deliverability_check_once'] = '1';
            if ($result['ok'] ?? false) {
                Flash::set(
                    $pending > 0 ? 'warning' : 'success',
                    sprintf('Comprobacion DNS relay completada: %d dominio(s), %d active, %d pending. Vista DNS actualizada.', $updated, $active, $pending)
                );
            } else {
                $firstError = (string)(($result['errors'][0]['error'] ?? '') ?: 'Error desconocido');
                Flash::set(
                    'warning',
                    sprintf('Comprobacion parcial DNS relay: %d actualizados, %d errores. Primer error: %s', $updated, count($result['errors'] ?? []), $firstError)
                );
            }
            Router::redirect('/mail?tab=deliverability');
            return;
        }

        $_SESSION['mail_deliverability_check_once'] = '1';
        Flash::set('success', 'Comprobacion DNS iniciada para entregabilidad.');
        Router::redirect('/mail?tab=deliverability');
    }

    public function relayDomainDelete(array $params): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave.');
            Router::redirect('/mail?tab=relay');
            return;
        }
        if (!$this->verifyAdminPassword((string)($_POST['admin_password'] ?? ''))) {
            Flash::set('error', 'Password de admin incorrecta.');
            Router::redirect('/mail?tab=relay');
            return;
        }

        $result = MailService::deleteRelayDomain((int)$params['id']);
        Flash::set(($result['ok'] ?? false) ? 'success' : 'error', ($result['ok'] ?? false) ? 'Dominio relay eliminado.' : ($result['error'] ?? 'Error eliminando dominio relay.'));
        Router::redirect('/mail?tab=relay');
    }

    public function relayUserStore(): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave.');
            Router::redirect('/mail?tab=relay');
            return;
        }

        try {
            $result = MailService::createRelayUser(
                (string)($_POST['username'] ?? ''),
                (string)($_POST['description'] ?? ''),
                (int)($_POST['rate_limit_per_hour'] ?? 200),
                (string)($_POST['allowed_from_domains'] ?? '')
            );
        } catch (\Throwable $e) {
            LogService::log('mail.relay_user.create_failed', (string)($_POST['username'] ?? ''), $e->getMessage());
            $result = ['ok' => false, 'error' => $e->getMessage()];
        }
        if ($result['ok'] ?? false) {
            $relayHost = \MuseDockPanel\Settings::get('mail_relay_wireguard_ip', '');
            if ($relayHost === '') {
                $relayHost = \MuseDockPanel\Settings::get('mail_relay_host', '');
            }
            $_SESSION['relay_new_credentials'] = [
                'username' => $result['username'],
                'password' => $result['password'],
                'host' => $relayHost,
                'port' => \MuseDockPanel\Settings::get('mail_relay_port', '587'),
            ];
            Flash::set('success', 'Usuario relay creado. Copia la contrasena ahora; no se volvera a mostrar.');
        } else {
            Flash::set('error', $result['error'] ?? 'No se pudo crear el usuario relay.');
        }
        Router::redirect('/mail?tab=relay');
    }

    public function relayUserUpdate(array $params): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave.');
            Router::redirect('/mail?tab=relay');
            return;
        }
        if (!$this->verifyAdminPassword((string)($_POST['admin_password'] ?? ''))) {
            Flash::set('error', 'Password de admin incorrecta.');
            Router::redirect('/mail?tab=relay');
            return;
        }

        try {
            $result = MailService::updateRelayUser(
                (int)$params['id'],
                (string)($_POST['description'] ?? ''),
                (int)($_POST['rate_limit_per_hour'] ?? 200),
                (string)($_POST['allowed_from_domains'] ?? ''),
                (string)($_POST['password_mode'] ?? 'keep'),
                (string)($_POST['new_password'] ?? '')
            );
        } catch (\Throwable $e) {
            LogService::log('mail.relay_user.update_failed', (string)($params['id'] ?? ''), $e->getMessage());
            $result = ['ok' => false, 'error' => $e->getMessage()];
        }

        if ($result['ok'] ?? false) {
            if (!empty($result['password_changed']) && !empty($result['password'])) {
                $relayHost = \MuseDockPanel\Settings::get('mail_relay_wireguard_ip', '');
                if ($relayHost === '') {
                    $relayHost = \MuseDockPanel\Settings::get('mail_relay_host', '');
                }
                $_SESSION['relay_new_credentials'] = [
                    'username' => $result['username'],
                    'password' => $result['password'],
                    'host' => $relayHost,
                    'port' => \MuseDockPanel\Settings::get('mail_relay_port', '587'),
                ];
                Flash::set('success', 'Usuario relay actualizado. Copia la nueva password ahora; no se volvera a mostrar.');
            } else {
                Flash::set('success', 'Usuario relay actualizado.');
            }
        } else {
            Flash::set('error', $result['error'] ?? 'No se pudo actualizar el usuario relay.');
        }
        Router::redirect('/mail?tab=relay');
    }

    public function relayUserDelete(array $params): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave.');
            Router::redirect('/mail?tab=relay');
            return;
        }
        if (!$this->verifyAdminPassword((string)($_POST['admin_password'] ?? ''))) {
            Flash::set('error', 'Password de admin incorrecta.');
            Router::redirect('/mail?tab=relay');
            return;
        }

        $result = MailService::deleteRelayUser((int)$params['id']);
        Flash::set(($result['ok'] ?? false) ? 'success' : 'error', ($result['ok'] ?? false) ? 'Usuario relay eliminado.' : ($result['error'] ?? 'Error eliminando usuario relay.'));
        Router::redirect('/mail?tab=relay');
    }

    public function relayQueueFlush(): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave.');
            $this->redirectQueueWithRelayLogState();
            return;
        }

        $result = MailService::flushMailQueue();
        Flash::set(($result['ok'] ?? false) ? 'success' : 'error', ($result['ok'] ?? false) ? 'Cola reintentada con postqueue -f.' : ($result['error'] ?? 'No se pudo reintentar la cola.'));
        $this->redirectQueueWithRelayLogState();
    }

    public function relayQueueDelete(): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave.');
            $this->redirectQueueWithRelayLogState();
            return;
        }
        if (!$this->verifyAdminPassword((string)($_POST['admin_password'] ?? ''))) {
            Flash::set('error', 'Password de admin incorrecta.');
            $this->redirectQueueWithRelayLogState();
            return;
        }

        $scope = (string)($_POST['scope'] ?? 'deferred');
        $scope = $scope === 'all' ? 'all' : 'deferred';
        $result = MailService::deleteMailQueue($scope);
        $label = $scope === 'all' ? 'toda la cola' : 'mensajes deferred';
        Flash::set(($result['ok'] ?? false) ? 'success' : 'error', ($result['ok'] ?? false) ? "Eliminados {$label}." : ($result['error'] ?? 'No se pudo limpiar la cola.'));
        $this->redirectQueueWithRelayLogState();
    }

    public function relayQueueDeleteMessage(): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave.');
            $this->redirectQueueWithRelayLogState();
            return;
        }
        if (!$this->verifyAdminPassword((string)($_POST['admin_password'] ?? ''))) {
            Flash::set('error', 'Password de admin incorrecta.');
            $this->redirectQueueWithRelayLogState();
            return;
        }

        $queueId = (string)($_POST['queue_id'] ?? '');
        $result = MailService::deleteMailQueueMessage($queueId);
        Flash::set(($result['ok'] ?? false) ? 'success' : 'error', ($result['ok'] ?? false) ? 'Mensaje eliminado de la cola.' : ($result['error'] ?? 'No se pudo eliminar el mensaje.'));
        $this->redirectQueueWithRelayLogState();
    }

    public function relayLogClear(): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave.');
            $this->redirectQueueWithRelayLogState(1);
            return;
        }
        if (!$this->verifyAdminPassword((string)($_POST['admin_password'] ?? ''))) {
            Flash::set('error', 'Password de admin incorrecta.');
            $this->redirectQueueWithRelayLogState(1);
            return;
        }

        $result = MailService::clearRelayLog();
        if ($result['ok'] ?? false) {
            $archived = (int)($result['archived'] ?? 0);
            Flash::set('success', 'Histórico vaciado: la tabla empieza de cero desde ahora. Lo anterior sigue guardado (enlace "ver también lo anterior")' . ($archived > 0 ? "; {$archived} eventos de mail.log archivados antes de vaciarlo." : '.'));
        } else {
            Flash::set('error', $result['error'] ?? 'No se pudo vaciar el historico del relay.');
        }

        $this->redirectQueueWithRelayLogState(1);
    }

    public function migrationPreflight(): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave.');
            Router::redirect('/mail?tab=migration');
            return;
        }

        $result = MailService::createMailMigrationPreflight(
            (string)($_POST['mode'] ?? 'relay'),
            (int)($_POST['target_node_id'] ?? 0),
            (int)($_SESSION['panel_user']['id'] ?? 0) ?: null
        );

        Flash::set(($result['ok'] ?? false) ? 'success' : 'error', ($result['ok'] ?? false)
            ? ('Preflight de migracion creado: ' . ($result['status'] ?? 'ok'))
            : ($result['error'] ?? 'No se pudo ejecutar el preflight.'));
        Router::redirect('/mail?tab=migration');
    }

    public function migrationRelayExecute(): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave.');
            Router::redirect('/mail?tab=migration');
            return;
        }

        $adminPassword = (string)($_POST['admin_password'] ?? '');
        if (!$this->verifyAdminPassword($adminPassword)) {
            Flash::set('error', 'Password de admin incorrecta.');
            Router::redirect('/mail?tab=migration');
            return;
        }

        $result = MailService::migrateRelayToNode(
            (int)($_POST['target_node_id'] ?? 0),
            !empty($_POST['switch_routing']),
            (int)($_SESSION['panel_user']['id'] ?? 0) ?: null
        );

        Flash::set(($result['ok'] ?? false) ? 'success' : 'error', ($result['ok'] ?? false)
            ? 'Migracion de relay completada.'
            : ($result['error'] ?? 'No se pudo migrar el relay.'));
        Router::redirect('/mail?tab=migration');
    }

    public function webmailSave(): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave.');
            Router::redirect('/mail?tab=webmail#webmail');
            return;
        }

        $result = WebmailService::saveConfig(
            (string)($_POST['provider'] ?? 'roundcube'),
            (string)($_POST['host'] ?? ''),
            (string)($_POST['imap_host'] ?? ''),
            (string)($_POST['smtp_host'] ?? '')
        );

        Flash::set(($result['ok'] ?? false) ? 'success' : 'error', ($result['ok'] ?? false)
            ? 'Configuracion de webmail guardada.'
            : ($result['error'] ?? 'No se pudo guardar webmail.'));
        Router::redirect('/mail?tab=webmail#webmail');
    }

    public function webmailInstall(): void
    {
        // AJAX requests (the progress-modal flow) get JSON; classic form posts keep
        // the redirect+flash behaviour.
        $isXhr = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
        $fail = function (string $msg) use ($isXhr) {
            if ($isXhr) { header('Content-Type: application/json'); echo json_encode(['ok' => false, 'error' => $msg]); return; }
            Flash::set('error', $msg);
            Router::redirect('/mail?tab=webmail#webmail');
        };

        if (self::isSlave()) { $fail('Este servidor es Slave.'); return; }

        $adminPassword = (string)($_POST['admin_password'] ?? '');
        if (!$this->verifyAdminPassword($adminPassword)) { $fail('Password de admin incorrecta.'); return; }

        $result = WebmailService::startInstall(
            (string)($_POST['provider'] ?? 'roundcube'),
            (string)($_POST['host'] ?? ''),
            (string)($_POST['imap_host'] ?? ''),
            (string)($_POST['smtp_host'] ?? '')
        );

        if ($isXhr) {
            header('Content-Type: application/json');
            echo json_encode($result, JSON_UNESCAPED_SLASHES);
            return;
        }
        Flash::set(($result['ok'] ?? false) ? 'success' : 'error', ($result['ok'] ?? false)
            ? 'Instalacion de Roundcube iniciada. Puedes refrescar esta pagina para ver el estado.'
            : ($result['error'] ?? 'No se pudo iniciar la instalacion de webmail.'));
        Router::redirect('/mail?tab=webmail#webmail');
    }

    public function webmailStatus(): void
    {
        header('Content-Type: application/json');
        echo json_encode(WebmailService::installStatus(), JSON_UNESCAPED_SLASHES);
    }

    public function carddavInstall(): void
    {
        $isXhr = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
        $fail = function (string $msg) use ($isXhr) {
            if ($isXhr) { header('Content-Type: application/json'); echo json_encode(['ok' => false, 'error' => $msg]); return; }
            Flash::set('error', $msg);
            Router::redirect('/mail?tab=general#carddav');
        };
        if (self::isSlave()) { $fail('Este servidor es Slave.'); return; }
        $adminPassword = (string)($_POST['admin_password'] ?? '');
        if (!$this->verifyAdminPassword($adminPassword)) { $fail('Password de admin incorrecta.'); return; }

        $result = \MuseDockPanel\Services\CardDavService::startInstall(
            (string)($_POST['host'] ?? \MuseDockPanel\Services\CardDavService::host()),
            (string)($_POST['imap_host'] ?? '127.0.0.1')
        );
        if ($isXhr) {
            header('Content-Type: application/json');
            echo json_encode($result, JSON_UNESCAPED_SLASHES);
            return;
        }
        Flash::set(($result['ok'] ?? false) ? 'success' : 'error', ($result['ok'] ?? false)
            ? 'Instalacion de contactos (CardDAV) iniciada. Refresca para ver el estado.'
            : ($result['error'] ?? 'No se pudo iniciar la instalacion de CardDAV.'));
        Router::redirect('/mail?tab=general#carddav');
    }

    public function carddavStatus(): void
    {
        header('Content-Type: application/json');
        echo json_encode(\MuseDockPanel\Services\CardDavService::installStatus(), JSON_UNESCAPED_SLASHES);
    }

    public function carddavPrepareReplica(): void
    {
        $isXhr = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
        $fail = function (string $msg) use ($isXhr) {
            if ($isXhr) { header('Content-Type: application/json'); echo json_encode(['ok' => false, 'error' => $msg]); return; }
            Flash::set('error', $msg);
            Router::redirect('/mail?tab=infra#carddav-replica');
        };
        if (self::isSlave()) { $fail('Este servidor es Slave; prepara la réplica desde el Master.'); return; }
        $adminPassword = (string)($_POST['admin_password'] ?? '');
        if (!$this->verifyAdminPassword($adminPassword)) { $fail('Password de admin incorrecta.'); return; }
        $nodeId = (int)($_POST['node_id'] ?? 0);
        if ($nodeId <= 0) { $fail('Nodo slave no indicado.'); return; }

        $result = \MuseDockPanel\Services\CardDavService::prepareReplicaOnNode($nodeId);
        if ($isXhr) {
            header('Content-Type: application/json');
            echo json_encode($result, JSON_UNESCAPED_SLASHES);
            return;
        }
        Flash::set(($result['ok'] ?? false) ? 'success' : 'error',
            ($result['ok'] ?? false) ? ($result['message'] ?? 'Réplica CardDAV preparada en el slave.')
            : ($result['error'] ?? 'No se pudo preparar la réplica CardDAV.'));
        Router::redirect('/mail?tab=infra#carddav-replica');
    }

    public function carddavReplicaStatus(): void
    {
        header('Content-Type: application/json');
        $nodeId = (int)($_GET['node_id'] ?? 0);
        if ($nodeId <= 0) { echo json_encode(['status' => 'unknown', 'error' => 'node_id requerido']); return; }
        echo json_encode(\MuseDockPanel\Services\CardDavService::replicaStatusOnNode($nodeId), JSON_UNESCAPED_SLASHES);
    }

    /**
     * Manual re-sync of mail (domains + mailboxes + aliases) master → one slave.
     * Reuses resyncMailToNode (idempotent upsert; never deletes on the slave), so
     * it heals drift — e.g. aliases that didn't propagate — WITHOUT reinstalling.
     */
    public function mailResyncNode(): void
    {
        $isXhr = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
        $fail = function (string $msg) use ($isXhr) {
            if ($isXhr) { header('Content-Type: application/json'); echo json_encode(['ok' => false, 'error' => $msg]); return; }
            Flash::set('error', $msg);
            Router::redirect('/mail?tab=infra');
        };
        if (self::isSlave()) { $fail('Este servidor es Slave; sincroniza desde el Master.'); return; }
        $adminPassword = (string)($_POST['admin_password'] ?? '');
        if (!$this->verifyAdminPassword($adminPassword)) { $fail('Password de admin incorrecta.'); return; }
        $nodeId = (int)($_POST['node_id'] ?? 0);
        if ($nodeId <= 0) { $fail('Nodo no indicado.'); return; }

        try {
            $res = \MuseDockPanel\Services\MailService::resyncMailToNode($nodeId);
        } catch (\Throwable $e) {
            $fail('Error al sincronizar: ' . $e->getMessage()); return;
        }
        $msg = 'Sincronización encolada: ' . (int)($res['domains'] ?? 0) . ' dominios, '
             . (int)($res['mailboxes'] ?? 0) . ' buzones, ' . (int)($res['aliases'] ?? 0) . ' aliases. '
             . 'El nodo los aplicará en unos segundos (upsert, no borra nada).';
        if ($isXhr) { header('Content-Type: application/json'); echo json_encode(['ok' => true, 'message' => $msg] + $res, JSON_UNESCAPED_SLASHES); return; }
        Flash::set('success', $msg);
        Router::redirect('/mail?tab=infra');
    }

    /** Manual CardDAV/CalDAV re-sync (master pushes a full snapshot to one slave). */
    public function carddavResyncNode(): void
    {
        $isXhr = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
        $fail = function (string $msg) use ($isXhr) {
            if ($isXhr) { header('Content-Type: application/json'); echo json_encode(['ok' => false, 'error' => $msg]); return; }
            Flash::set('error', $msg);
            Router::redirect('/mail?tab=infra#carddav-replica');
        };
        if (self::isSlave()) { $fail('Este servidor es Slave; sincroniza desde el Master.'); return; }
        $adminPassword = (string)($_POST['admin_password'] ?? '');
        if (!$this->verifyAdminPassword($adminPassword)) { $fail('Password de admin incorrecta.'); return; }
        $nodeId = (int)($_POST['node_id'] ?? 0);
        if ($nodeId <= 0) { $fail('Nodo no indicado.'); return; }

        $res = \MuseDockPanel\Services\CardDavService::syncToNode($nodeId);
        $ok = !empty($res['ok']);
        $msg = $ok ? 'Contactos y calendarios sincronizados al nodo (snapshot completo enviado).'
                   : ('No se pudo sincronizar CardDAV: ' . ($res['error'] ?? 'error'));
        if ($isXhr) { header('Content-Type: application/json'); echo json_encode(['ok' => $ok, 'message' => $msg, 'error' => ($res['error'] ?? null)], JSON_UNESCAPED_SLASHES); return; }
        Flash::set($ok ? 'success' : 'error', $msg);
        Router::redirect('/mail?tab=infra#carddav-replica');
    }

    public function webmailAliasStore(): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave.');
            Router::redirect('/mail?tab=webmail#webmail');
            return;
        }
        $result = WebmailService::addAlias((string)($_POST['host'] ?? ''));
        Flash::set(($result['ok'] ?? false) ? 'success' : 'error', ($result['ok'] ?? false)
            ? 'Hostname adicional de webmail publicado.'
            : ($result['error'] ?? 'No se pudo añadir el hostname webmail.'));
        Router::redirect('/mail?tab=webmail#webmail');
    }

    public function webmailAliasDelete(): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave.');
            Router::redirect('/mail?tab=webmail#webmail');
            return;
        }
        $result = WebmailService::deleteAlias((string)($_POST['host'] ?? ''));
        Flash::set(($result['ok'] ?? false) ? 'success' : 'error', ($result['ok'] ?? false)
            ? 'Hostname adicional de webmail eliminado.'
            : ($result['error'] ?? 'No se pudo eliminar el hostname webmail.'));
        Router::redirect('/mail?tab=webmail#webmail');
    }

    public function webmailEnableSieve(): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave.');
            Router::redirect('/mail?tab=webmail#webmail');
            return;
        }
        $adminPassword = (string)($_POST['admin_password'] ?? '');
        if (!$this->verifyAdminPassword($adminPassword)) {
            Flash::set('error', 'Password de admin incorrecta.');
            Router::redirect('/mail?tab=webmail#webmail');
            return;
        }

        $messages = [];
        if (Settings::get('mail_local_configured', '') === '1') {
            $result = MailService::nodeEnableSieve([]);
            $messages[] = ($result['ok'] ?? false) ? 'local OK' : ('local ERROR: ' . ($result['error'] ?? 'unknown'));
        }
        foreach (MailService::getMailNodes() as $node) {
            ClusterService::enqueue((int)$node['id'], 'mail_enable_sieve', []);
            $messages[] = 'nodo ' . ($node['name'] ?? ('#' . $node['id'])) . ' encolado';
        }
        if (!$messages) {
            Flash::set('warning', 'No hay servidor de correo completo configurado donde activar Sieve.');
        } else {
            Settings::set('mail_webmail_sieve_enabled', '1');
            Flash::set('success', 'Activacion Sieve/ManageSieve: ' . implode('; ', $messages));
        }
        Router::redirect('/mail?tab=webmail#webmail');
    }

    private function verifyAdminPassword(string $password): bool
    {
        if ($password === '') return false;
        $adminId = (int)($_SESSION['panel_user']['id'] ?? 0);
        if ($adminId <= 0) return false;
        $admin = Database::fetchOne('SELECT password_hash FROM panel_admins WHERE id = :id', ['id' => $adminId]);
        return $admin && password_verify($password, (string)$admin['password_hash']);
    }

    private function currentAdminEmail(): string
    {
        $adminId = (int)($_SESSION['panel_user']['id'] ?? 0);
        if ($adminId <= 0) {
            return '';
        }
        $row = Database::fetchOne('SELECT email FROM panel_admins WHERE id = :id', ['id' => $adminId]);
        $email = strtolower(trim((string)($row['email'] ?? '')));
        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
    }

    public function testSend(): void
    {
        if (self::isSlave()) {
            Flash::set('error', 'Este servidor es Slave.');
            Router::redirect('/mail?tab=deliverability');
            return;
        }

        $to = trim((string)($_POST['test_email'] ?? ''));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            Flash::set('error', 'Email de destino no valido.');
            Router::redirect('/mail?tab=deliverability');
            return;
        }

        $cfg = MailService::getSmtpConfig(false);
        $source = trim((string)($_POST['test_from_source'] ?? 'recommended'));
        $resolvedFrom = MailService::resolveTestFromAddress(
            $source,
            (string)($cfg['from_address'] ?? ''),
            $this->currentAdminEmail()
        );
        $from = (string)($resolvedFrom['from'] ?? '');
        if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
            Flash::set('error', 'No hay remitente valido para test. Revisa mail_from_address o email admin.');
            Router::redirect('/mail?tab=deliverability');
            return;
        }
        $fromDomain = strtolower((string)substr(strrchr($from, '@') ?: '', 1));
        $unsubscribeMailbox = $fromDomain !== '' ? 'unsubscribe@' . $fromDomain : $from;

        $marker = 'MuseDock-Test-' . date('YmdHis') . '-' . bin2hex(random_bytes(3));
        $subject = "Test de envio MuseDock {$marker}";
        $textBody = "Este es un email de prueba de MuseDock Panel.\n\nSi lo ves, el envio funciona.\n\nMarker: {$marker}\n";
        $htmlBody = '<!doctype html><html><body style="font-family:Arial,sans-serif;background:#0b1220;color:#e2e8f0;padding:24px;">'
            . '<div style="max-width:680px;margin:0 auto;background:#111827;border:1px solid #334155;border-radius:12px;padding:20px;">'
            . '<h2 style="margin:0 0 12px;color:#38bdf8;">Test de envio MuseDock</h2>'
            . '<p style="margin:0 0 10px;">Este es un email de prueba de MuseDock Panel.</p>'
            . '<p style="margin:0 0 16px;">Si lo ves, el envio funciona.</p>'
            . '<p style="margin:0;font-family:monospace;color:#93c5fd;">Marker: ' . htmlspecialchars($marker, ENT_QUOTES, 'UTF-8') . '</p>'
            . '</div></body></html>';
        $multipart = $this->buildMultipartAlternativeBody($textBody, $htmlBody);

        $headers = [
            'From: ' . $from,
            'Reply-To: ' . $from,
            'Auto-Submitted: auto-generated',
            'X-MuseDock-Test: ' . $marker,
            'List-ID: MuseDock Panel Test <musedock-test.' . ($fromDomain !== '' ? $fromDomain : 'local') . '>',
            'List-Unsubscribe: <mailto:' . $unsubscribeMailbox . '?subject=unsubscribe>',
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $multipart['boundary'] . '"',
        ];

        $transport = strtolower(trim((string)($_POST['test_transport'] ?? 'auto')));
        if (!in_array($transport, ['auto', 'local', 'smtp', 'relay_auth'], true)) {
            $transport = 'auto';
        }

        $smtpCfg = MailService::getSmtpConfig(true);
        if ($transport === 'relay_auth') {
            $relayHost = trim((string)($_POST['relay_smtp_host'] ?? ''));
            $relayPort = (int)($_POST['relay_smtp_port'] ?? 587);
            $relayUser = trim((string)($_POST['relay_smtp_user'] ?? ''));
            $relayPass = (string)($_POST['relay_smtp_password'] ?? '');

            if ($relayHost === '' || $relayPort <= 0 || $relayUser === '' || $relayPass === '') {
                Flash::set('error', 'Para probar SMTP autenticado del relay indica host, puerto, usuario y password.');
                Router::redirect('/mail?tab=deliverability');
                return;
            }

            $smtpCfg = [
                'mode' => 'relay_auth',
                'host' => $relayHost,
                'port' => $relayPort,
                'encryption' => 'tls',
                'username' => $relayUser,
                'password' => $relayPass,
            ];
        }
        $mode = (string)($smtpCfg['mode'] ?? '');
        $hasSmtpTarget = trim((string)($smtpCfg['host'] ?? '')) !== '';
        $hasSmtpAuth = trim((string)($smtpCfg['username'] ?? '')) !== '';
        $canUseSmtp = $hasSmtpTarget && ($mode === 'external' || $hasSmtpAuth);
        $useSmtp = $transport === 'smtp' || $transport === 'relay_auth' || ($transport === 'auto' && $mode === 'external' && $canUseSmtp);

        $smtpError = '';
        $smtpDetail = '';
        if ($useSmtp && !$canUseSmtp) {
            Flash::set('error', 'No hay SMTP autenticado disponible en la configuracion actual para este test.');
            Router::redirect('/mail?tab=deliverability');
            return;
        }

        if ($useSmtp) {
            $sent = $this->sendMailViaSmtp(
                $smtpCfg,
                $from,
                $to,
                $subject,
                $headers,
                (string)$multipart['body'],
                $smtpError,
                $smtpDetail
            );
        } else {
            $envelope = '-f ' . escapeshellarg($from);
            $sent = @mail($to, $subject, (string)$multipart['body'], implode("\r\n", $headers), $envelope);
        }

        if (!$useSmtp) {
            usleep(400000);
        }

        $log = '';
        if (!$useSmtp) {
            foreach (['/var/log/mail.log', '/var/log/maillog'] as $file) {
                if (is_readable($file)) {
                    $cmd = sprintf("grep %s %s 2>/dev/null | tail -5", escapeshellarg($marker), escapeshellarg($file));
                    $log = trim((string)shell_exec($cmd));
                    if ($log !== '') {
                        break;
                    }
                }
            }
        }

        if (!$sent) {
            if ($useSmtp) {
                Flash::set('error', 'SMTP autenticado rechazo el test: ' . ($smtpError !== '' ? $smtpError : 'error de conexion/autenticacion.'));
            } else {
                Flash::set('error', 'PHP no pudo entregar el mensaje a Postfix/SMTP local. Revisa configuracion de mail().');
            }
        } elseif (!$useSmtp && stripos($log, 'status=bounced') !== false) {
            Flash::set('error', "Test enviado pero rebotado. Log: {$log}");
        } elseif (!$useSmtp && stripos($log, 'status=deferred') !== false) {
            Flash::set('warning', "Test en cola/deferred. Log: {$log}");
        } elseif (!$useSmtp && stripos($log, 'status=sent') !== false) {
            $postfixMilters = trim((string)shell_exec('postconf -h non_smtpd_milters 2>/dev/null'));
            $milterWarn = '';
            if ($postfixMilters === '' || stripos($postfixMilters, 'opendkim') === false) {
                $milterWarn = ' Aviso: non_smtpd_milters no incluye OpenDKIM; el test local podria salir sin firma DKIM.';
            }
            $extraWarn = !empty($resolvedFrom['warnings']) ? (' ' . implode(' ', (array)$resolvedFrom['warnings'])) : '';
            Flash::set('success', "Test enviado correctamente (texto+HTML) a {$to} con From/Return-Path {$from}. Canal: local.{$extraWarn}{$milterWarn}");
        } elseif ($useSmtp) {
            $extraWarn = !empty($resolvedFrom['warnings']) ? (' ' . implode(' ', (array)$resolvedFrom['warnings'])) : '';
            $detail = $smtpDetail !== '' ? (" Respuesta SMTP: {$smtpDetail}.") : '';
            $channel = $transport === 'relay_auth' ? 'relay autenticado SASL/STARTTLS' : 'SMTP autenticado';
            Flash::set('success', "Test {$channel} enviado (texto+HTML) a {$to} con From {$from}.{$detail}{$extraWarn}");
        } else {
            $extraWarn = !empty($resolvedFrom['warnings']) ? (' ' . implode(' ', (array)$resolvedFrom['warnings'])) : '';
            Flash::set('success', "Test entregado a la cola local (texto+HTML) para {$to} usando {$from}. Si no llega, revisa /var/log/mail.log. Marker: {$marker}.{$extraWarn}");
        }

        Router::redirect('/mail?tab=deliverability');
    }

    private function buildMultipartAlternativeBody(string $textBody, string $htmlBody): array
    {
        $boundary = '=_musedock_' . bin2hex(random_bytes(8));
        $body = '--' . $boundary . "\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
            . quoted_printable_encode($textBody) . "\r\n"
            . '--' . $boundary . "\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
            . quoted_printable_encode($htmlBody) . "\r\n"
            . '--' . $boundary . "--\r\n";
        return ['boundary' => $boundary, 'body' => $body];
    }

    private function sendMailViaSmtp(
        array $smtp,
        string $from,
        string $to,
        string $subject,
        array $headers,
        string $body,
        string &$error = '',
        string &$detail = ''
    ): bool {
        $host = trim((string)($smtp['host'] ?? ''));
        $port = (int)($smtp['port'] ?? 587);
        $user = trim((string)($smtp['username'] ?? ''));
        $pass = (string)($smtp['password'] ?? '');
        $encryption = strtolower(trim((string)($smtp['encryption'] ?? '')));

        if ($host === '' || $port <= 0) {
            $error = 'host/port SMTP no validos';
            return false;
        }

        $prefix = $encryption === 'ssl' ? 'ssl://' : '';
        $errno = 0;
        $errstr = '';
        $socket = @fsockopen($prefix . $host, $port, $errno, $errstr, 12);
        if (!$socket) {
            $error = trim($errstr) !== '' ? $errstr : ('conexion fallida (' . $errno . ')');
            return false;
        }

        stream_set_timeout($socket, 12);

        if (!$this->smtpExpect($socket, [220], $detail)) {
            $error = 'greeting SMTP invalido: ' . $detail;
            fclose($socket);
            return false;
        }

        fwrite($socket, "EHLO musedock-panel\r\n");
        if (!$this->smtpExpect($socket, [250], $detail)) {
            $error = 'EHLO rechazado: ' . $detail;
            fclose($socket);
            return false;
        }

        if ($encryption === 'tls') {
            fwrite($socket, "STARTTLS\r\n");
            if (!$this->smtpExpect($socket, [220], $detail)) {
                $error = 'STARTTLS rechazado: ' . $detail;
                fclose($socket);
                return false;
            }
            $cryptoOk = @stream_socket_enable_crypto(
                $socket,
                true,
                STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT
            );
            if (!$cryptoOk) {
                $error = 'no se pudo negociar TLS';
                fclose($socket);
                return false;
            }
            fwrite($socket, "EHLO musedock-panel\r\n");
            if (!$this->smtpExpect($socket, [250], $detail)) {
                $error = 'EHLO tras STARTTLS rechazado: ' . $detail;
                fclose($socket);
                return false;
            }
        }

        if ($user !== '') {
            fwrite($socket, "AUTH LOGIN\r\n");
            if (!$this->smtpExpect($socket, [334], $detail)) {
                $error = 'AUTH LOGIN no disponible: ' . $detail;
                fclose($socket);
                return false;
            }
            fwrite($socket, base64_encode($user) . "\r\n");
            if (!$this->smtpExpect($socket, [334], $detail)) {
                $error = 'SMTP no acepto usuario: ' . $detail;
                fclose($socket);
                return false;
            }
            fwrite($socket, base64_encode($pass) . "\r\n");
            if (!$this->smtpExpect($socket, [235], $detail)) {
                $error = 'SMTP no acepto password: ' . $detail;
                fclose($socket);
                return false;
            }
        }

        fwrite($socket, "MAIL FROM:<{$from}>\r\n");
        if (!$this->smtpExpect($socket, [250], $detail)) {
            $error = 'MAIL FROM rechazado: ' . $detail;
            fclose($socket);
            return false;
        }

        fwrite($socket, "RCPT TO:<{$to}>\r\n");
        if (!$this->smtpExpect($socket, [250, 251], $detail)) {
            $error = 'RCPT TO rechazado: ' . $detail;
            fclose($socket);
            return false;
        }

        fwrite($socket, "DATA\r\n");
        if (!$this->smtpExpect($socket, [354], $detail)) {
            $error = 'DATA rechazado: ' . $detail;
            fclose($socket);
            return false;
        }

        $wireHeaders = [
            'Date: ' . date('r'),
            'To: ' . $to,
            'Subject: ' . $subject,
        ];
        foreach ($headers as $header) {
            $wireHeaders[] = $header;
        }
        $message = implode("\r\n", $wireHeaders) . "\r\n\r\n" . $body;
        $message = preg_replace('/(?m)^\./', '..', $message);
        fwrite($socket, $message . "\r\n.\r\n");
        if (!$this->smtpExpect($socket, [250], $detail)) {
            $error = 'mensaje rechazado al finalizar DATA: ' . $detail;
            fclose($socket);
            return false;
        }

        fwrite($socket, "QUIT\r\n");
        fclose($socket);
        return true;
    }

    private function smtpExpect($socket, array $expectedCodes, string &$responseLine = ''): bool
    {
        $response = '';
        while (($line = fgets($socket, 1024)) !== false) {
            $response .= $line;
            if (isset($line[3]) && $line[3] === '-') {
                continue;
            }
            break;
        }
        $responseLine = trim($response);
        if ($responseLine === '' || !preg_match('/^(\d{3})/', $responseLine, $m)) {
            return false;
        }
        return in_array((int)$m[1], $expectedCodes, true);
    }

    public function internalSmtpConfig(): void
    {
        header('Content-Type: application/json');

        // Auditoría 2026-11-30: IP real con ClientIp (antes el PRIMER valor de X-Forwarded-For, que
        // pone el cliente: «X-Forwarded-For: 127.0.0.1» por Caddy pasaba por localhost).
        $client = \MuseDockPanel\Security\ClientIp::resolve();
        if (!in_array($client, ['127.0.0.1', '::1'], true)) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'localhost only']);
            return;
        }

        $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (!preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) {
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => 'Authorization header missing']);
            return;
        }

        $token = MailService::getInternalSmtpToken(false);
        if ($token === '' || !hash_equals($token, trim($m[1]))) {
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => 'Invalid token']);
            return;
        }

        echo json_encode(MailService::getSmtpConfig(true), JSON_UNESCAPED_SLASHES);
    }

    // ═══════════════════════════════════════════════════════════
    // ─── Send policies (anti-abuse) ──────────────────────────
    // ═══════════════════════════════════════════════════════════

    /** DB config for the sender-login pgsql lookup. */
    private static function mailDbCfg(): array
    {
        $enc = Settings::get('mail_db_password_enc', '');
        $pass = $enc !== '' ? \MuseDockPanel\Services\ReplicationService::decryptPassword($enc) : '';
        return [
            'host'     => \MuseDockPanel\Env::get('DB_HOST', '127.0.0.1'),
            'port'     => (int)\MuseDockPanel\Env::get('DB_PORT', '5433'),
            'dbname'   => \MuseDockPanel\Env::get('DB_NAME', 'musedock_panel'),
            'user'     => 'musedock_mail',
            'password' => $pass,
        ];
    }

    /** GET /mail/policies (JSON) — current policy state. */
    public function policyStatus(): void
    {
        header('Content-Type: application/json');
        echo json_encode(\MuseDockPanel\Services\MailPolicyService::status());
    }

    /** POST /mail/policies/toggle — flip a master switch and re-apply. */
    public function policyToggle(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');
        $key = $_POST['key'] ?? '';
        $on  = ($_POST['value'] ?? '') === '1';
        $allowed = [
            'whitelist' => 'mail_policy_whitelist_enabled',
            'ratelimit' => 'mail_policy_ratelimit_enabled',
            'fail2ban'  => 'mail_policy_fail2ban_enabled',
        ];
        if (!isset($allowed[$key])) {
            echo json_encode(['ok' => false, 'error' => 'Opción no válida']);
            return;
        }
        Settings::set($allowed[$key], $on ? '1' : '0');

        // Re-apply the relevant layer LOCALLY (master).
        $svc = '\MuseDockPanel\Services\MailPolicyService';
        $res = match ($key) {
            'whitelist' => $svc::installSenderPolicy(self::mailDbCfg()),
            'ratelimit' => $svc::applyRateLimit(),
            'fail2ban'  => $svc::applyFail2ban(),
        };
        // Propagate to the mail nodes (slaves): fail2ban and Rspamd rate-limit live
        // in the OS/Rspamd config, NOT the DB, so they don't replicate on their own.
        // Push the toggle + re-apply so a promoted slave has the SAME protections.
        $propagated = self::propagatePolicyToNodes($key, $on);
        LogService::log('mail.policy', 'toggle', "{$key} = " . ($on ? 'on' : 'off')
            . ($propagated ? " (propagado a {$propagated} nodo(s))" : ''));
        echo json_encode(['ok' => $res['ok'] ?? true, 'key' => $key, 'enabled' => $on,
            'result' => $res, 'propagated_nodes' => $propagated]);
    }

    /**
     * Push a policy toggle to every mail node so the whole cluster shares the same
     * anti-abuse protections (fail2ban / rate-limit / whitelist). Enqueued so it's
     * retried by the worker if a node is momentarily down. Returns node count.
     */
    private static function propagatePolicyToNodes(string $key, bool $on): int
    {
        $n = 0;
        foreach (MailService::getMailNodes() as $node) {
            ClusterService::enqueue((int)$node['id'], 'mail_apply_policy', [
                'key' => $key, 'value' => $on ? '1' : '0',
            ]);
            $n++;
        }
        return $n;
    }

    /** POST /mail/policies/default-rate — set the global rate limit. */
    public function policyDefaultRate(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');
        $rate = max(1, (int)($_POST['rate'] ?? 100));
        Settings::set('mail_policy_default_rate_limit', (string)$rate);
        $res = \MuseDockPanel\Services\MailPolicyService::applyRateLimit();
        // Propagate the new rate to every mail node (Rspamd config is per-node).
        $propagated = 0;
        foreach (MailService::getMailNodes() as $node) {
            ClusterService::enqueue((int)$node['id'], 'mail_set_rate', ['rate' => $rate]);
            $propagated++;
        }
        echo json_encode(['ok' => true, 'rate' => $rate, 'result' => $res, 'propagated_nodes' => $propagated]);
    }

    /** POST /mail/accounts/{account_id}/policy — per-mailbox policy. */
    public function accountPolicy(array $params): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');
        $id = (int)($params['account_id'] ?? 0);
        if ($id < 1) { echo json_encode(['ok' => false, 'error' => 'Buzón no válido']); return; }
        $res = \MuseDockPanel\Services\MailPolicyService::setMailboxPolicy($id, [
            'send_mode'           => $_POST['send_mode'] ?? null,
            'rate_limit_per_hour' => $_POST['rate_limit_per_hour'] ?? null,
            'can_send'            => isset($_POST['can_send']) ? ($_POST['can_send'] === '1') : null,
        ]);
        // Re-apply the sender map so send_mode/can_send changes take effect on the map too.
        \MuseDockPanel\Services\MailPolicyService::installSenderPolicy(self::mailDbCfg());
        echo json_encode($res);
    }

    /** POST /mail/domains/{id}/policy — per-domain default policy. */
    public function domainPolicy(array $params): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');
        $id = (int)($params['id'] ?? 0);
        if ($id < 1) { echo json_encode(['ok' => false, 'error' => 'Dominio no válido']); return; }
        $res = \MuseDockPanel\Services\MailPolicyService::setDomainPolicy($id, [
            'default_send_mode'           => $_POST['default_send_mode'] ?? null,
            'default_rate_limit_per_hour' => $_POST['default_rate_limit_per_hour'] ?? null,
            'send_allowed'                => isset($_POST['send_allowed']) ? ($_POST['send_allowed'] === '1') : null,
        ]);
        \MuseDockPanel\Services\MailPolicyService::installSenderPolicy(self::mailDbCfg());
        echo json_encode($res);
    }
}
