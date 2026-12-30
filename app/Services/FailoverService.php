<?php
namespace MuseDockPanel\Services;

use MuseDockPanel\Database;
use MuseDockPanel\Settings;
use MuseDockPanel\Security\TlsClient;
use MuseDockPanel\Services\ReplicationService;

/**
 * FailoverService — Multi-ISP failover orchestration for MuseDock Panel.
 *
 * Dynamic server architecture: users create servers with any name/IP/role.
 * Servers are grouped by role:
 *   - primary:  Main servers (VPS, datacenter) — normal DNS target
 *   - failover: Local/backup servers that take over when primary fails
 *   - backup:   Last-resort server (e.g. dynamic IP behind NAT + caddy-l4)
 *
 * Each primary has a "failover_to" mapping to a failover server.
 * If all primary + failover are down, traffic goes to the backup via caddy-l4.
 *
 * States: NORMAL → DEGRADED → PRIMARY_DOWN → EMERGENCY
 */
class FailoverService
{
    // ─── Failover states ─────────────────────────────────────
    public const STATE_NORMAL       = 'normal';        // All primaries up
    public const STATE_DEGRADED     = 'degraded';      // Some primaries down, failover active
    public const STATE_PRIMARY_DOWN = 'primary_down';  // All primaries down, failover servers active
    public const STATE_EMERGENCY    = 'emergency';     // Everything down, backup active (caddy-l4)

    // ─── Server roles ────────────────────────────────────────
    /** Diarios de registros DNS movidos (la vuelta solo devuelve lo anotado). */
    public const DNS_JOURNAL        = 'failover_dns_journal';
    public const DNS_JOURNAL_BACKUP = 'failover_dns_journal_backup';

    public const ROLE_PRIMARY  = 'primary';
    public const ROLE_FAILOVER = 'failover';
    public const ROLE_BACKUP   = 'backup';
    public const ROLE_REPLICA  = 'replica';   // Passive DB-only replica, never promotes

    // ─── Failover modes ──────────────────────────────────────
    public const MODE_MANUAL   = 'manual';
    public const MODE_SEMIAUTO = 'semiauto';
    public const MODE_AUTO     = 'auto';

    // ─── Default settings (scalar keys in panel_settings) ────
    private static array $defaultSettings = [
        'failover_mode'             => self::MODE_MANUAL,
        'failover_state'            => self::STATE_NORMAL,
        'failover_state_since'      => '',
        'failover_last_action'      => '',
        'failover_last_action_at'   => '',

        // DynDNS for backup server with dynamic IP
        'failover_dyndns_provider'  => '',
        'failover_dyndns_hostname'  => '',
        'failover_dyndns_last_ip'   => '',

        // TTL strategy
        'failover_ttl_normal'       => '300',
        'failover_ttl_alert'        => '60',
        'failover_ttl_failover'     => '60',

        // Health check thresholds
        'failover_check_interval'   => '60',
        // 5 comprobaciones seguidas (~5 min con el worker cada minuto): un reinicio
        // normal del proveedor (1-3 min) no debe provocar un relevo.
        'failover_down_threshold'   => '5',
        'failover_up_threshold'     => '5',
        'failover_check_timeout'    => '10',
        'failover_cooldown_minutes' => '15',  // min after failback before allowing re-failover
        // Titular: el servidor al que se dio el mando con un cambio de rol planificado.
        // En modo auto, tras un relevo por caída, el mando vuelve a él cuando lleva
        // failover_return_stable_minutes respondiendo bien y es copia al día.
        'failover_preferred_ip'           => '',
        'failover_return_stable_minutes'  => '15',
        // ¿Ha caído el principal o todo su sitio? Comprobaciones de OTRAS máquinas del
        // mismo sitio que no dependen del principal (una por línea: host:puerto o
        // ping:host). Si alguna responde, el sitio sigue vivo: lo normal es que el
        // principal vuelva solo (p. ej. HA de Proxmox lo arranca en otra máquina), así
        // que se espera failover_site_alive_wait_minutes antes de tomar el mando.
        'failover_site_probes'               => '',
        'failover_site_alive_wait_minutes'   => '15',

        // Health severity thresholds (configurable by admin)
        'failover_disk_critical_pct'  => '5',   // <5% free → critical (failover)
        'failover_disk_warning_pct'   => '10',  // <10% free → warning (notify only)
        'failover_load_critical_mult' => '3',   // load > 3x cores → critical
        'failover_load_warning_mult'  => '2',   // load > 2x cores → warning
        'failover_pg_panel_severity'  => 'warning', // pg_panel down = warning (not critical)
        'failover_pg_hosting_severity' => 'critical', // pg_hosting down = critical (failover)
        'failover_mysql_severity'     => 'warning',   // mysql down = warning (not critical)
        'failover_caddy_severity'     => 'critical',  // caddy down = critical (failover)

        // caddy-l4
        'failover_caddy_l4_bin'     => '/usr/local/bin/caddy-l4',
        'failover_caddy_l4_conf'    => '/etc/caddy/caddy-l4.json',
        'failover_caddy_normal_port' => '443',
        'failover_caddy_backup_port' => '8443',

        // Local interface self-check (per-node, NOT synced to slaves)
        // Allows detecting when primary ethernet fails and only NAT/backup remains
        'failover_iface_primary'    => '',      // e.g. "eth0", "enp3s0" — main ethernet iface
        'failover_iface_backup'     => '',      // e.g. "eth1", "wlan0" — backup iface (NAT/DynDNS)
        'failover_iface_primary_ip' => '',      // expected IP on primary iface (for validation)
        'failover_iface_mode'       => 'normal', // normal | nat — current detected state
        'failover_dns_changed_locally' => '0',  // flag: this node changed DNS autonomously (Camino B)
        'failover_dns_changed_at'   => '',      // timestamp of autonomous DNS change
    ];

    // ═══════════════════════════════════════════════════════════
    // ─── Servers (dynamic JSON in panel_settings) ─────────────
    // ═══════════════════════════════════════════════════════════

    /**
     * Get all configured failover servers.
     * Stored as JSON array in failover_servers setting.
     * Each server: {id, name, ip, role, port, failover_to, dyndns, enabled, failover_priority}
     *
     * failover_priority: 1 = highest priority (promotes first). Only relevant for 'failover' role.
     * Servers with role 'replica' never promote — they only replicate DB.
     *
     * @return array<int, array{id:string, name:string, ip:string, role:string, port:int, failover_to:string, dyndns:bool, enabled:bool, failover_priority:int}>
     */
    public static function getServers(): array
    {
        $raw = Settings::get('failover_servers', '[]');
        $servers = json_decode($raw, true);
        return is_array($servers) ? $servers : [];
    }

    /**
     * Save servers configuration.
     */
    public static function saveServers(array $servers): void
    {
        // Ensure each server has an id
        foreach ($servers as &$s) {
            if (empty($s['id'])) {
                $s['id'] = substr(md5(uniqid('', true)), 0, 8);
            }
        }
        unset($s);
        Settings::set('failover_servers', json_encode($servers));
    }

    /**
     * Vecinos de un servidor (comprobaciones del mismo sitio): una por línea, "ping:host" o
     * "host:puerto" ([v6]:puerto). Se quitan las líneas que no tienen ese formato.
     */
    public static function normalizeSiteProbes(string $raw): string
    {
        $out = [];
        foreach (preg_split('/[\r\n,]+/', $raw) ?: [] as $l) {
            $l = trim($l);
            if ($l !== '' && (preg_match('/^ping:[A-Za-z0-9.:\-]+$/', $l) || preg_match('/^\[?[A-Za-z0-9.:\-]+\]?:\d{1,5}$/', $l))) {
                $out[$l] = true;
            }
        }
        return implode("\n", array_keys($out));
    }

    /**
     * Get server by id.
     */
    public static function getServer(string $id): ?array
    {
        foreach (self::getServers() as $s) {
            if ($s['id'] === $id) return $s;
        }
        return null;
    }

    /**
     * Get servers filtered by role.
     */
    public static function getServersByRole(string $role): array
    {
        return array_values(array_filter(self::getServers(), fn($s) => ($s['role'] ?? '') === $role && ($s['enabled'] ?? true)));
    }

    /**
     * Get the failover server that should promote, sorted by priority (1 = highest).
     * Used for election when multiple failover slaves exist.
     *
     * @return array Ordered list of failover servers, highest priority first
     */
    public static function getFailoverServersByPriority(): array
    {
        $servers = self::getServersByRole(self::ROLE_FAILOVER);

        // LAST-RESORT NET for the ELECTION ONLY: if no failover-role servers are
        // configured, derive candidates from the live cluster nodes so shouldPromote()
        // still has a deterministic "who promotes" answer. NOTE: this does NOT enable
        // DNS/traffic failover — the cluster nodes only expose their WireGuard
        // private IP (10.10.70.x), which is useless (and dangerous) as a public DNS
        // target. Public-DNS failover REQUIRES the configured failover_servers list
        // (public IPs + Cloudflare zone mapping); the failover-worker still skips
        // automatic action when that list is empty. This net's real value is
        // tie-breaking when the list IS configured but priority numbers weren't set.
        if (empty($servers)) {
            foreach (\MuseDockPanel\Services\ClusterService::getWebNodes() as $n) {
                $host = parse_url((string)($n['api_url'] ?? ''), PHP_URL_HOST) ?: '';
                if ($host === '') continue;
                $servers[] = [
                    'id'   => (string)($n['id'] ?? ''),
                    'name' => $n['name'] ?? $host,
                    'ip'   => $host,
                    'role' => self::ROLE_FAILOVER,
                    'failover_priority' => 99,   // no explicit priority
                    'enabled' => true,
                    '_from_cluster' => true,
                ];
            }
        }

        // Completeness per IP (more services / has mail = "more complete"), used
        // ONLY to break ties when priorities aren't explicitly differentiated.
        $completeness = self::nodeCompletenessMap();

        usort($servers, function ($a, $b) use ($completeness) {
            // 1) Explicit priority wins (1 = highest). If the admin set IDs/
            //    priorities, they are respected — forced.
            $pa = (int)($a['failover_priority'] ?? 99);
            $pb = (int)($b['failover_priority'] ?? 99);
            if ($pa !== $pb) return $pa - $pb;
            // 2) Tie → the MOST COMPLETE node first (has mail, more services).
            $ca = $completeness[$a['ip'] ?? ''] ?? 0;
            $cb = $completeness[$b['ip'] ?? ''] ?? 0;
            if ($ca !== $cb) return $cb - $ca; // higher completeness first
            // 3) Still tied → lowest id first (deterministic "el primero").
            return strcmp((string)($a['id'] ?? ''), (string)($b['id'] ?? ''));
        });
        return $servers;
    }

    /**
     * IP → completeness score from each cluster node's services. Mail-capable
     * nodes score far higher (a full web+mail node is "more complete" than a
     * web-only one), so with no explicit priorities the failover prefers the
     * most capable surviving node — the one closest to what the master offered.
     */
    private static function nodeCompletenessMap(): array
    {
        $map = [];
        foreach (\MuseDockPanel\Services\ClusterService::getNodes() as $n) {
            $host = parse_url((string)($n['api_url'] ?? ''), PHP_URL_HOST) ?: '';
            if ($host === '') continue;
            $svc = json_decode((string)($n['services'] ?? '[]'), true);
            $svc = is_array($svc) ? $svc : [];
            $map[$host] = count($svc) + (in_array('mail', $svc, true) ? 100 : 0);
        }
        return $map;
    }

    /**
     * Should this server (by IP) promote given the election rules?
     * Only the highest-priority live failover server should promote.
     *
     * @param string $myIp  This server's IP
     * @param array  $downIps  IPs that are confirmed down
     * @return bool
     */
    public static function shouldPromote(string $myIp, array $downIps): bool
    {
        // Los llamantes pasan la PRIMERA IP de `hostname -I`; en un servidor con
        // varias IPs (p. ej. pública + LAN en la misma interfaz) puede no ser la
        // configurada en failover_servers y el nodo no se promovería nunca. Se
        // compara también con todas las IPs locales.
        $localIps = array_filter(preg_split('/\s+/', trim((string)shell_exec('hostname -I 2>/dev/null'))) ?: []);
        $candidates = self::getFailoverServersByPriority();

        foreach ($candidates as $srv) {
            $srvIp = $srv['ip'] ?? '';
            if (!$srvIp) continue;

            // Skip servers that are down
            if (in_array($srvIp, $downIps, true)) continue;

            // First alive server in priority order: is it me?
            return $srvIp === $myIp || in_array($srvIp, $localIps, true);
        }

        // No candidates alive — shouldn't happen but don't promote
        return false;
    }

    // ═══════════════════════════════════════════════════════════
    // ─── Configuration ────────────────────────────────────────
    // ═══════════════════════════════════════════════════════════

    /**
     * Get scalar failover settings (merges defaults with stored values).
     */
    public static function getConfig(): array
    {
        $config = [];
        foreach (self::$defaultSettings as $key => $default) {
            $config[$key] = Settings::get($key, $default);
        }
        return $config;
    }

    /**
     * Save scalar failover settings.
     */
    public static function saveConfig(array $data): void
    {
        foreach ($data as $key => $value) {
            if (array_key_exists($key, self::$defaultSettings)) {
                Settings::set($key, (string)$value);
            }
        }
    }

    public static function getState(): string
    {
        return Settings::get('failover_state', self::STATE_NORMAL);
    }

    /**
     * Check if failover is configured (at least one primary + one failover server).
     */
    public static function isConfigured(): bool
    {
        $servers = self::getServers();
        $hasPrimary  = !empty(array_filter($servers, fn($s) => ($s['role'] ?? '') === self::ROLE_PRIMARY));
        $hasFailover = !empty(array_filter($servers, fn($s) => ($s['role'] ?? '') === self::ROLE_FAILOVER));
        return $hasPrimary && $hasFailover;
    }

    // ═══════════════════════════════════════════════════════════
    // ─── Health Checks ────────────────────────────────────────
    // ═══════════════════════════════════════════════════════════
    // ─── Local Interface Self-Check ─────────────────────────
    // ═══════════════════════════════════════════════════════════

    /**
     * Check local network interfaces to detect if primary ethernet is down.
     * Returns the current interface mode: 'normal' or 'nat'.
     *
     * @return array{mode:string, primary_up:bool, backup_up:bool, primary_ip:string, details:string}
     */
    public static function checkLocalInterfaces(): array
    {
        $c = self::getConfig();
        $primaryIface  = trim($c['failover_iface_primary'] ?? '');
        $backupIface   = trim($c['failover_iface_backup'] ?? '');
        $expectedIp    = trim($c['failover_iface_primary_ip'] ?? '');

        if (!$primaryIface) {
            return ['mode' => 'normal', 'primary_up' => true, 'backup_up' => true,
                    'primary_ip' => '', 'details' => 'No primary interface configured'];
        }

        // Check if primary interface is UP and has the expected IP
        $primaryUp = false;
        $primaryIp = '';
        $ifaceState = trim((string)shell_exec("cat /sys/class/net/" . escapeshellarg($primaryIface) . "/operstate 2>/dev/null"));

        if ($ifaceState === 'up') {
            // Get IP from the interface
            $ipOutput = trim((string)shell_exec("ip -4 addr show " . escapeshellarg($primaryIface) . " 2>/dev/null | grep -oP 'inet \\K[\\d.]+'"));
            $primaryIp = $ipOutput;

            if ($expectedIp) {
                $primaryUp = ($primaryIp === $expectedIp);
            } else {
                $primaryUp = !empty($primaryIp);
            }
        }

        // Check backup interface if configured
        $backupUp = true;
        if ($backupIface) {
            $backupState = trim((string)shell_exec("cat /sys/class/net/" . escapeshellarg($backupIface) . "/operstate 2>/dev/null"));
            $backupUp = ($backupState === 'up');
        }

        $mode = $primaryUp ? 'normal' : ($backupUp ? 'nat' : 'isolated');

        return [
            'mode'       => $mode,
            'primary_up' => $primaryUp,
            'backup_up'  => $backupUp,
            'primary_ip' => $primaryIp,
            'primary_iface' => $primaryIface,
            'backup_iface'  => $backupIface,
            'details'    => match ($mode) {
                'normal'   => "Primary iface {$primaryIface} UP ({$primaryIp})",
                'nat'      => "Primary iface {$primaryIface} DOWN — using backup {$backupIface} (NAT mode)",
                'isolated' => "ALL interfaces DOWN — server isolated",
            },
        ];
    }

    /**
     * Handle interface failover: called when primary iface is detected down.
     * Camino A: notify master if reachable.
     * Camino B: act autonomously if master is unreachable.
     *
     * @return array{ok:bool, path:string, actions:array}
     */
    public static function handleIfaceFailover(): array
    {
        $c = self::getConfig();
        $actions = [];
        $path = 'unknown';

        // Try to reach the master (Camino A)
        $masterReachable = false;
        $masterIp = Settings::get('cluster_master_ip', '');

        if ($masterIp) {
            $panelPort = (int)Settings::get('panel_port', '8444') ?: 8444;
            $ch = curl_init("https://{$masterIp}:{$panelPort}/api/health");
            $headers = ['Accept: application/json'];
            $masterToken = self::resolveApiTokenForIp($masterIp);
            if ($masterToken !== '') {
                $headers[] = 'Authorization: Bearer ' . $masterToken;
            }
            $opts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_HTTPHEADER => $headers,
            ];
            $opts = array_replace($opts, TlsClient::forUrl("https://{$masterIp}:{$panelPort}/api/health"));
            curl_setopt_array($ch, $opts);
            $resp = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $masterReachable = ($code >= 200 && $code < 500);
        }

        if ($masterReachable) {
            // ── Camino A: Master alive → notify it to handle DNS ──
            $path = 'A';
            $myIp = trim((string)shell_exec("hostname -I | awk '{print \$1}'"));

            try {
                $nodes = ClusterService::getActiveNodes();
                foreach ($nodes as $node) {
                    $nodeUrl = $node['api_url'] ?? '';
                    if (str_contains($nodeUrl, $masterIp)) {
                        $result = ClusterService::callNode((int)$node['id'], 'POST', 'api/cluster/action', [
                            'action'  => 'notify-iface-down',
                            'payload' => [
                                'slave_ip'  => $myIp,
                                'mode'      => 'nat',
                                'dyndns_ip' => self::resolveDynDns(),
                            ],
                        ]);
                        $actions[] = "Notificado a master: " . ($result['ok'] ? 'OK' : ($result['error'] ?? 'error'));
                        break;
                    }
                }
            } catch (\Throwable $e) {
                $actions[] = "Error notificando a master: " . $e->getMessage();
                // Fall through to Camino B
                $masterReachable = false;
            }
        }

        if (!$masterReachable) {
            // ── Camino B: Master unreachable → act autonomously ──
            $path = 'B';

            // 1. Activate caddy-l4 locally
            $l4Result = self::activateCaddyL4($c);
            $actions = array_merge($actions, $l4Result);

            // 2. Switch Caddy to backup port
            $portResult = self::switchCaddyPort($c);
            $actions = array_merge($actions, $portResult);

            // 3. Change DNS directly via Cloudflare (we have synced credentials)
            $backupIp = self::resolveDynDns();
            if (!$backupIp) {
                $backupServers = self::getServersByRole(self::ROLE_BACKUP);
                $backupIp = !empty($backupServers) ? ($backupServers[0]['ip'] ?? '') : '';
            }

            if ($backupIp) {
                $accounts = CloudflareService::getConfiguredAccounts();
                $ttl = (int)($c['failover_ttl_failover'] ?: 60);

                // Get all IPs that should be redirected to backup
                $sourceIps = [];
                foreach (self::getServers() as $srv) {
                    if (($srv['role'] ?? '') === self::ROLE_BACKUP) continue;
                    if ($srv['ip'] && !in_array($srv['ip'], $sourceIps)) {
                        $sourceIps[] = $srv['ip'];
                    }
                }

                foreach ($sourceIps as $srcIp) {
                    foreach ($accounts as $acct) {
                        foreach ($acct['zones'] ?? [] as $zone) {
                            $r = CloudflareService::batchUpdateIp($acct['token'], $zone['id'], $srcIp, $backupIp, $ttl, self::DNS_JOURNAL_BACKUP);
                            if ($r['updated'] > 0) {
                                $actions[] = "DNS {$srcIp}→{$backupIp}: zone {$zone['name']} — {$r['updated']} records";
                            }
                        }
                    }
                }

                Settings::set('failover_state', self::STATE_EMERGENCY);
                Settings::set('failover_state_since', date('Y-m-d H:i:s'));
                $actions[] = "Estado cambiado a EMERGENCY (actuación autónoma)";

                // Flag: this node changed DNS autonomously — master must check before acting
                Settings::set('failover_dns_changed_locally', '1');
                Settings::set('failover_dns_changed_at', date('Y-m-d H:i:s'));
            } else {
                $actions[] = "ERROR: No hay IP de backup disponible (sin DynDNS ni backup estático)";
            }
        }

        // Update local interface mode
        Settings::set('failover_iface_mode', 'nat');

        LogService::log('failover.iface', $path === 'A' ? 'notify-master' : 'autonomous',
            "Interface failover (Camino {$path}): " . implode('; ', $actions));

        NotificationService::send(
            "Failover: Interfaz principal caída",
            "La interfaz principal ha caído. Modo: NAT.\n" .
            "Camino: {$path}\n" .
            "Acciones: " . implode("\n", $actions)
        );

        return ['ok' => true, 'path' => $path, 'actions' => $actions];
    }

    /**
     * Handle interface recovery: primary interface came back up.
     */
    public static function handleIfaceRecovery(): array
    {
        $c = self::getConfig();
        $actions = [];

        // Notify master if reachable
        $masterIp = Settings::get('cluster_master_ip', '');
        if ($masterIp) {
            try {
                $myIp = trim((string)shell_exec("hostname -I | awk '{print \$1}'"));
                $nodes = ClusterService::getActiveNodes();
                foreach ($nodes as $node) {
                    if (str_contains($node['api_url'] ?? '', $masterIp)) {
                        ClusterService::callNode((int)$node['id'], 'POST', 'api/cluster/action', [
                            'action'  => 'notify-iface-up',
                            'payload' => ['slave_ip' => $myIp, 'mode' => 'normal'],
                        ]);
                        $actions[] = "Master notificado: interfaz recuperada";
                        break;
                    }
                }
            } catch (\Throwable) {
                $actions[] = "No se pudo notificar al master (se revertirá por health checks)";
            }
        }

        // Deactivate caddy-l4 if it was activated autonomously
        $l4Running = trim((string)shell_exec('systemctl is-active caddy-l4 2>/dev/null')) === 'active';
        if ($l4Running) {
            $actions = array_merge($actions, self::deactivateCaddyL4());
            $actions = array_merge($actions, self::restoreCaddyPort($c));
        }

        Settings::set('failover_iface_mode', 'normal');
        Settings::set('failover_dns_changed_locally', '0');
        Settings::set('failover_dns_changed_at', '');
        LogService::log('failover.iface', 'recovery', "Interface recovered: " . implode('; ', $actions));

        return ['ok' => true, 'actions' => $actions];
    }

    /**
     * Check if a host is reachable via /api/health endpoint (deep check).
     * Falls back to TCP connect if the panel port is not available.
     */
    public static function checkHost(string $ip, int $port = 443, int $timeout = 5): array
    {
        $start = microtime(true);
        $panelPort = (int)Settings::get('panel_port', '8444') ?: 8444;
        $apiToken = self::resolveApiTokenForIp($ip);

        // Try deep health check via /api/health endpoint first
        $healthUrl = "https://{$ip}:{$panelPort}/api/health";
        $ch = curl_init($healthUrl);
        $headers = ['Accept: application/json'];
        if ($apiToken !== '') {
            $headers[] = 'Authorization: Bearer ' . $apiToken;
        }
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => $headers,
        ];
        $opts = array_replace($opts, TlsClient::forUrl($healthUrl));
        curl_setopt_array($ch, $opts);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);
        $elapsed = round((microtime(true) - $start) * 1000);

        // Auth failed or endpoint hidden: treat as "no deep health available"
        // and fall back to TCP reachability instead of counting as CRITICAL.
        if (in_array($httpCode, [401, 403], true)) {
            $response = null;
        }

        if ($response && $httpCode > 0) {
            $data = json_decode($response, true);
            if (is_array($data)) {
                return [
                    'ok' => !empty($data['ok']),
                    'severity' => $data['severity'] ?? ($data['ok'] ? 'ok' : 'critical'),
                    'status' => $data['status'] ?? 'unknown',
                    'ms' => $elapsed,
                    'ip' => $ip,
                    'http_code' => $httpCode,
                    'checks' => $data['checks'] ?? [],
                    'role' => $data['role'] ?? '',
                    'version' => $data['version'] ?? '',
                    'method' => 'health_endpoint',
                ];
            }
        }

        // Fallback: TCP connect to the service port (443)
        $start2 = microtime(true);
        $conn = @fsockopen($ip, $port, $errno, $errstr, $timeout);
        $elapsed2 = round((microtime(true) - $start2) * 1000);

        if ($conn) {
            fclose($conn);
            return ['ok' => true, 'severity' => 'ok', 'ms' => $elapsed2, 'ip' => $ip, 'method' => 'tcp_fallback'];
        }
        // No response at all = critical (server completely unreachable)
        return [
            'ok' => false,
            'severity' => 'critical',
            'ms' => $elapsed + $elapsed2,
            'ip' => $ip,
            'error' => $curlError ?: ($errstr ?: 'Connection refused'),
            'method' => 'tcp_fallback',
        ];
    }

    /**
     * Resolve a Bearer token for a peer IP using known cluster node definitions.
     * Returns empty string when no token can be resolved.
     */
    private static function resolveApiTokenForIp(string $ip): string
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return '';
        }

        try {
            $nodes = Database::fetchAll('SELECT api_url, auth_token FROM cluster_nodes');
            foreach ($nodes as $node) {
                $host = parse_url((string)($node['api_url'] ?? ''), PHP_URL_HOST);
                if (!$host) {
                    continue;
                }

                if ($host === $ip || gethostbyname($host) === $ip) {
                    return ReplicationService::decryptPassword((string)($node['auth_token'] ?? ''));
                }
            }

            $sources = json_decode(Settings::get('failover_remote_domain_sources', '[]'), true) ?: [];
            foreach ($sources as $source) {
                $urlHost = parse_url((string)($source['url'] ?? ''), PHP_URL_HOST);
                $token = trim((string)($source['token'] ?? ''));
                if ($urlHost === '' || $token === '') {
                    continue;
                }

                if ($urlHost === $ip || gethostbyname($urlHost) === $ip) {
                    return $token;
                }
            }
        } catch (\Throwable) {
            return '';
        }

        return '';
    }

    /**
     * Check all configured servers.
     * @return array keyed by server id
     */
    public static function checkAllEndpoints(): array
    {
        $c = self::getConfig();
        $timeout = (int)($c['failover_check_timeout'] ?: 10);
        $results = [];

        foreach (self::getServers() as $server) {
            if (empty($server['enabled'] ?? true)) continue;

            $ip = $server['ip'] ?? '';
            // For backup servers with dyndns, resolve first
            if (($server['dyndns'] ?? false) && ($server['role'] ?? '') === self::ROLE_BACKUP) {
                $ip = self::resolveDynDns() ?: $ip;
            }
            if (!$ip) continue;

            $port = (int)($server['port'] ?? 443) ?: 443;
            $result = self::checkHost($ip, $port, $timeout);
            // El servidor de RESERVA, mientras no sirve las webs, tiene el 80/443 cerrados a
            // propósito (closePublicPorts al degradar; se abren al promover). Si su panel
            // responde, está vivo: no es una caída. Solo para la reserva: para el principal,
            // un 443 cerrado sí es una caída (y debe contar para el relevo).
            if (empty($result['ok']) && ($server['role'] ?? '') !== self::ROLE_PRIMARY && self::getState() === 'normal') {
                $panelPort = (int)Settings::get('panel_port', '8444') ?: 8444;
                $p = @fsockopen($ip, $panelPort, $e3, $s3, $timeout);
                if ($p) {
                    fclose($p);
                    $result = ['ok' => true, 'severity' => 'ok', 'ip' => $ip, 'method' => 'panel_port',
                        'note' => "puerto {$port} cerrado (normal en la reserva: se abre al tomar el mando); su panel responde"];
                }
            }
            $result['name'] = $server['name'] ?? '';
            $result['role'] = $server['role'] ?? '';
            $result['server_id'] = $server['id'] ?? '';
            $results[$server['id']] = $result;
        }

        return $results;
    }

    /**
     * Resolve dynamic DNS hostname to IP.
     */
    public static function resolveDynDns(): string
    {
        $hostname = Settings::get('failover_dyndns_hostname', '');
        if (!$hostname) return '';

        $resolved = gethostbyname($hostname);
        if ($resolved !== $hostname) {
            Settings::set('failover_dyndns_last_ip', $resolved);
            return $resolved;
        }
        return Settings::get('failover_dyndns_last_ip', '');
    }

    // ═══════════════════════════════════════════════════════════
    // ─── State Machine ────────────────────────────────────────
    // ═══════════════════════════════════════════════════════════

    /**
     * Evaluate what state we SHOULD be in based on health checks.
     */
    public static function evaluateState(array $checks): string
    {
        return self::stateFor(self::getServers(), $checks);
    }

    /** Lo mismo que evaluateState pero con la lista de servidores dada (pura: se puede probar sin ajustes). */
    public static function stateFor(array $servers, array $checks): string
    {
        $primaries = array_filter($servers, fn($s) => ($s['role'] ?? '') === self::ROLE_PRIMARY && ($s['enabled'] ?? true));
        $failovers = array_filter($servers, fn($s) => ($s['role'] ?? '') === self::ROLE_FAILOVER && ($s['enabled'] ?? true));

        if (empty($primaries)) return self::STATE_NORMAL;

        $primaryUp = 0;
        $primaryTotal = 0;
        foreach ($primaries as $s) {
            $primaryTotal++;
            if (!empty($checks[$s['id']]['ok'])) $primaryUp++;
        }

        // All primaries up → normal
        if ($primaryUp === $primaryTotal) return self::STATE_NORMAL;

        // Some primaries up → degraded
        if ($primaryUp > 0) return self::STATE_DEGRADED;

        // All primaries down — check failovers
        $failoverUp = 0;
        foreach ($failovers as $s) {
            if (!empty($checks[$s['id']]['ok'])) $failoverUp++;
        }

        if ($failoverUp > 0) return self::STATE_PRIMARY_DOWN;

        // Everything down
        return self::STATE_EMERGENCY;
    }

    /**
     * Lista de servidores con los papeles según quién manda de verdad: el master pasa a «primary» y los demás a «failover».
     * Pura. Devuelve la lista nueva (mismos servidores y datos; solo cambian role y failover_to).
     */
    public static function rolesForMaster(array $servers, string $masterId): array
    {
        $others = [];
        foreach ($servers as $s) {
            if (($s['id'] ?? '') !== $masterId && in_array($s['role'] ?? '', [self::ROLE_PRIMARY, self::ROLE_FAILOVER], true) && ($s['enabled'] ?? true)) {
                $others[] = (string)$s['id'];
            }
        }
        foreach ($servers as &$s) {
            if (($s['id'] ?? '') === $masterId) {
                $s['role'] = self::ROLE_PRIMARY;
                $s['failover_to'] = (string)($others[0] ?? '');
            } elseif (in_array($s['role'] ?? '', [self::ROLE_PRIMARY, self::ROLE_FAILOVER], true)) {
                $s['role'] = self::ROLE_FAILOVER;
                $s['failover_to'] = '';
            }
        }
        unset($s);
        return $servers;
    }

    /**
     * ¿Cuál de los servidores de la lista es el master real de este nodo? Master: el propio. Réplica: el único otro servidor
     * activo (con más de uno no se puede saber sin más datos: null). Puro.
     */
    public static function realMasterId(array $servers, string $myId, string $clusterRole, bool $fenced): ?string
    {
        if ($myId === '' || $fenced) {
            return null;    // un master apartado ya no manda: no se toca la lista
        }
        if ($clusterRole === 'master') {
            return $myId;
        }
        if ($clusterRole !== 'slave') {
            return null;
        }
        $others = array_values(array_filter($servers, static fn($s) => ($s['id'] ?? '') !== $myId && ($s['enabled'] ?? true)
            && in_array($s['role'] ?? '', [self::ROLE_PRIMARY, self::ROLE_FAILOVER], true)));
        return count($others) === 1 ? (string)$others[0]['id'] : null;
    }

    /**
     * Deja la lista de servidores del relevo con los papeles de quien manda de verdad en este nodo. Sin esto, tras un relevo
     * por caída la lista seguía diciendo «principal = el titular» (que ahora es réplica y está vivo): si caía el que manda, la
     * réplica «no veía ninguna caída del principal» y no se promovía sola (hueco visto el 2026-10-19). Lo hace cada nodo con lo
     * que sabe de sí mismo, en cada vuelta del vigilante; no empuja nada a los demás. @return array{changed:bool,master:?string}
     */
    public static function alignRolesWithRealMaster(): array
    {
        $servers = self::getServers();
        $mine = preg_split('/\s+/', trim((string)@shell_exec('hostname -I 2>/dev/null'))) ?: [];
        $myId = '';
        foreach ($servers as $s) {
            if (in_array((string)($s['ip'] ?? ''), $mine, true)) {
                $myId = (string)$s['id'];
            }
        }
        $fenced = Settings::get('cluster_fenced', '0') === '1' || is_file('/var/lib/musedock/fenced');
        $masterId = self::realMasterId($servers, $myId, (string)Settings::get('cluster_role', ''), $fenced);
        if ($masterId === null) {
            return ['changed' => false, 'master' => null];
        }
        $new = self::rolesForMaster($servers, $masterId);
        $same = true;
        foreach ($servers as $i => $s) {
            if (($s['role'] ?? '') !== ($new[$i]['role'] ?? '') || (string)($s['failover_to'] ?? '') !== (string)($new[$i]['failover_to'] ?? '')) {
                $same = false;
            }
        }
        if ($same) {
            return ['changed' => false, 'master' => $masterId];
        }
        self::saveServers($new);
        try {
            LogService::log('cluster.failover', 'align-roles', 'Papeles del relevo alineados con quien manda de verdad: principal = ' . $masterId);
        } catch (\Throwable) {
        }
        return ['changed' => true, 'master' => $masterId];
    }

    /**
     * Transition to a new failover state.
     */
    public static function transitionTo(string $newState, string $trigger = 'manual'): array
    {
        $currentState = self::getState();
        $c = self::getConfig();
        $log = [];

        if ($newState === $currentState) {
            return ['ok' => true, 'message' => 'Already in state: ' . $newState, 'actions' => []];
        }

        $log[] = "Transition: {$currentState} → {$newState} (trigger: {$trigger})";

        switch ($newState) {
            case self::STATE_NORMAL:
                $log = array_merge($log, self::actionFailback($c));
                break;
            case self::STATE_DEGRADED:
                $log = array_merge($log, self::actionDegraded($c));
                break;
            case self::STATE_PRIMARY_DOWN:
                $log = array_merge($log, self::actionPrimaryDown($c));
                break;
            case self::STATE_EMERGENCY:
                $log = array_merge($log, self::actionEmergency($c));
                break;
        }

        Settings::set('failover_state', $newState);
        Settings::set('failover_state_since', date('Y-m-d H:i:s'));
        Settings::set('failover_last_action', $trigger);
        Settings::set('failover_last_action_at', date('Y-m-d H:i:s'));

        LogService::log('failover.transition', $newState, implode("\n", $log));

        $stateLabel = self::stateLabel($newState);
        $dnsFailed = array_sum(array_map(static fn($l) => preg_match('/, (\d+) failed/', (string)$l, $m) ? (int)$m[1] : 0, $log));
        if ($newState === self::STATE_NORMAL || !IncidentService::dnsMoved($dnsFailed)) {
            NotificationService::send(
                "Failover: {$stateLabel}",
                "Estado: {$stateLabel}\nTrigger: {$trigger}\n\n" . implode("\n", $log),
                'failover'
            );
        }

        return ['ok' => true, 'state' => $newState, 'actions' => $log];
    }

    // ─── Failover actions ────────────────────────────────────

    /**
     * Failback to normal: restore DNS to primary IPs, stop caddy-l4.
     */
    private static function actionFailback(array $c): array
    {
        $log = [];
        $servers = self::getServers();
        $accounts = CloudflareService::getConfiguredAccounts();
        $ttl = (int)($c['failover_ttl_normal'] ?: 300);

        if (!CloudflareService::journal(self::DNS_JOURNAL) && !CloudflareService::journal(self::DNS_JOURNAL_BACKUP)) {
            $log[] = 'Sin diario de DNS movidos en este panel: no se devuelve ningún DNS a ciegas. '
                . 'Haz la vuelta desde el panel que hizo el relevo, o revisa los registros con failover_dns_plan.';
        }

        // Solo se devuelve lo que anotó el relevo (diario), no todo lo que apunte a la IP de relevo
        foreach ($servers as $srv) {
            if ($srv['role'] !== self::ROLE_PRIMARY) continue;
            $failoverSrv = self::getServer($srv['failover_to'] ?? '');
            if (!$failoverSrv) continue;

            foreach ($accounts as $acct) {
                foreach ($acct['zones'] ?? [] as $zone) {
                    $r = CloudflareService::revertJournal(self::DNS_JOURNAL, $acct['token'], $zone['id'], $failoverSrv['ip'], $ttl);
                    if ($r['updated'] > 0) $log[] = "DNS restore {$failoverSrv['name']}→{$srv['name']}: {$r['updated']} records";
                }
            }
        }

        // Revert backup IP records
        $backupIp = Settings::get('failover_dyndns_last_ip', '');
        if ($backupIp) {
            $firstPrimary = self::getServersByRole(self::ROLE_PRIMARY)[0] ?? null;
            if ($firstPrimary) {
                foreach ($accounts as $acct) {
                    foreach ($acct['zones'] ?? [] as $zone) {
                        $r = CloudflareService::revertJournal(self::DNS_JOURNAL_BACKUP, $acct['token'], $zone['id'], $backupIp, $ttl);
                        if ($r['updated'] > 0) $log[] = "DNS restore backup→{$firstPrimary['name']}: {$r['updated']} records";
                    }
                }
            }
        }

        $log = array_merge($log, self::deactivateCaddyL4());
        $log = array_merge($log, self::restoreCaddyPort($c));

        return $log;
    }

    /**
     * Degraded: some primaries down → redirect their DNS to failover servers.
     */
    private static function actionDegraded(array $c): array
    {
        $log = [];
        $checks = self::checkAllEndpoints();
        $accounts = CloudflareService::getConfiguredAccounts();
        $ttl = (int)($c['failover_ttl_failover'] ?: 60);

        foreach (self::getServers() as $srv) {
            if ($srv['role'] !== self::ROLE_PRIMARY) continue;
            if (!empty($checks[$srv['id']]['ok'])) continue; // this primary is up, skip

            $failoverSrv = self::getServer($srv['failover_to'] ?? '');
            if (!$failoverSrv) continue;

            foreach ($accounts as $acct) {
                foreach ($acct['zones'] ?? [] as $zone) {
                    $r = CloudflareService::batchUpdateIp($acct['token'], $zone['id'], $srv['ip'], $failoverSrv['ip'], $ttl, self::DNS_JOURNAL);
                    $log[] = "DNS {$srv['name']}→{$failoverSrv['name']}: zone {$zone['name']} — {$r['updated']} updated, {$r['failed']} failed";
                }
            }
        }

        $log = array_merge($log, self::lowerTtl($c));
        return $log;
    }

    /**
     * All primaries down → all DNS to failover servers.
     */
    private static function actionPrimaryDown(array $c): array
    {
        $log = [];
        $accounts = CloudflareService::getConfiguredAccounts();
        $ttl = (int)($c['failover_ttl_failover'] ?: 60);

        foreach (self::getServers() as $srv) {
            if ($srv['role'] !== self::ROLE_PRIMARY) continue;
            $failoverSrv = self::getServer($srv['failover_to'] ?? '');
            if (!$failoverSrv) continue;

            foreach ($accounts as $acct) {
                foreach ($acct['zones'] ?? [] as $zone) {
                    $r = CloudflareService::batchUpdateIp($acct['token'], $zone['id'], $srv['ip'], $failoverSrv['ip'], $ttl, self::DNS_JOURNAL);
                    $log[] = "DNS {$srv['name']}→{$failoverSrv['name']}: zone {$zone['name']} — {$r['updated']} updated";
                }
            }
        }

        return $log;
    }

    /**
     * Emergency: everything down → DNS to backup, activate caddy-l4.
     */
    private static function actionEmergency(array $c): array
    {
        $log = [];
        $backupIp = self::resolveDynDns();
        $backupServers = self::getServersByRole(self::ROLE_BACKUP);

        if (!$backupIp && !empty($backupServers)) {
            $backupIp = $backupServers[0]['ip'] ?? '';
        }
        if (!$backupIp) {
            $log[] = "ERROR: No backup IP available (no DynDNS or static backup)";
            return $log;
        }
        $log[] = "Backup IP: {$backupIp}";

        // Activate caddy-l4
        $log = array_merge($log, self::activateCaddyL4($c));

        // Switch Caddy to backup port
        $log = array_merge($log, self::switchCaddyPort($c));

        // DNS: all primary + failover IPs → backup IP
        $accounts = CloudflareService::getConfiguredAccounts();
        $ttl = (int)($c['failover_ttl_failover'] ?: 60);
        $allSourceIps = [];

        foreach (self::getServers() as $srv) {
            if ($srv['role'] === self::ROLE_BACKUP) continue;
            if ($srv['ip'] && !in_array($srv['ip'], $allSourceIps)) {
                $allSourceIps[] = $srv['ip'];
            }
        }

        foreach ($allSourceIps as $srcIp) {
            foreach ($accounts as $acct) {
                foreach ($acct['zones'] ?? [] as $zone) {
                    $r = CloudflareService::batchUpdateIp($acct['token'], $zone['id'], $srcIp, $backupIp, $ttl, self::DNS_JOURNAL_BACKUP);
                    if ($r['updated'] > 0) $log[] = "DNS {$srcIp}→backup: zone {$zone['name']} — {$r['updated']} records";
                }
            }
        }

        return $log;
    }

    // ═══════════════════════════════════════════════════════════
    // ─── caddy-l4 Management ──────────────────────────────────
    // ═══════════════════════════════════════════════════════════

    /**
     * Generate caddy-l4 JSON config for SNI-based TCP proxy.
     */
    public static function generateCaddyL4Config(array $c): array
    {
        $localDomains = self::getLocalDomains();
        $remoteDomains = self::getRemoteDomains();
        $backupPort = $c['failover_caddy_backup_port'] ?: '8443';

        // Find the second failover server for remote routing
        $failovers = self::getServersByRole(self::ROLE_FAILOVER);
        $remoteIp = count($failovers) > 1 ? ($failovers[1]['ip'] ?? '') : '';

        $routes = [];

        // ── 1. Permanent proxy routes (always active, highest priority) ──
        $proxyRoutes = ProxyRouteService::getCaddyL4Routes();
        foreach ($proxyRoutes as $pr) {
            $routes[] = $pr;
        }

        // ── 2. Emergency failover routes (active only during failover) ──
        if (!empty($localDomains)) {
            $routes[] = [
                'match' => [['tls' => ['sni' => $localDomains]]],
                'handle' => [['handler' => 'proxy', 'upstreams' => [['dial' => "localhost:{$backupPort}"]]]],
            ];
        }

        if (!empty($remoteDomains) && $remoteIp) {
            $routes[] = [
                'match' => [['tls' => ['sni' => $remoteDomains]]],
                'handle' => [['handler' => 'proxy', 'upstreams' => [['dial' => "{$remoteIp}:443"]]]],
            ];
        }

        // ── 3. Fallback ──
        $routes[] = [
            'handle' => [['handler' => 'proxy', 'upstreams' => [['dial' => "localhost:{$backupPort}"]]]],
        ];

        return [
            'apps' => [
                'layer4' => [
                    'servers' => [
                        'sni_proxy' => [
                            'listen' => [':443'],
                            'routes' => $routes,
                        ],
                        'http_redirect' => [
                            'listen' => [':80'],
                            'routes' => array_merge(
                                // Proxy routes port 80: Let's Encrypt HTTP-01 + plain HTTP
                                ProxyRouteService::getCaddyL4HttpRoutes(),
                                // Fallback: local HTTP
                                [['handle' => [['handler' => 'proxy', 'upstreams' => [['dial' => 'localhost:8080']]]]]]
                            ),
                        ],
                    ],
                ],
            ],
        ];
    }

    private static function activateCaddyL4(array $c): array
    {
        $log = [];
        $confPath = $c['failover_caddy_l4_conf'] ?: '/etc/caddy/caddy-l4.json';

        $config = self::generateCaddyL4Config($c);
        $json = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        if (file_put_contents($confPath, $json) === false) {
            $log[] = "ERROR: Failed to write caddy-l4 config to {$confPath}";
            return $log;
        }
        $log[] = "caddy-l4 config written to {$confPath}";

        $isRunning = trim(shell_exec('systemctl is-active caddy-l4 2>/dev/null') ?? '') === 'active';
        if ($isRunning) {
            exec('systemctl reload caddy-l4 2>&1', $out, $code);
            $log[] = $code === 0 ? "caddy-l4 reloaded" : "ERROR reloading caddy-l4: " . implode(' ', $out);
        } else {
            exec('systemctl start caddy-l4 2>&1', $out, $code);
            $log[] = $code === 0 ? "caddy-l4 started" : "ERROR starting caddy-l4: " . implode(' ', $out);
        }

        return $log;
    }

    private static function deactivateCaddyL4(): array
    {
        $log = [];
        $isRunning = trim(shell_exec('systemctl is-active caddy-l4 2>/dev/null') ?? '') === 'active';
        if ($isRunning) {
            exec('systemctl stop caddy-l4 2>&1', $out, $code);
            $log[] = $code === 0 ? "caddy-l4 stopped" : "ERROR stopping caddy-l4: " . implode(' ', $out);
        }
        return $log;
    }

    // ═══════════════════════════════════════════════════════════
    // ─── Caddy port switching ─────────────────────────────────
    // ═══════════════════════════════════════════════════════════

    // Auditoría 2026-11-30: antes se escribía el fichero de abajo y se hacía
    // `systemctl reload caddy`. Ningún Caddyfile lee ese fichero, así que el reload NO
    // cambiaba el puerto: solo sustituía la config entera por el Caddyfile y en pleno
    // relevo se perdían las rutas de runtime (hostings, tenants, alias) durante minutos.
    // Ahora el cambio es en caliente por la API y toca SOLO la clave
    // apps/http/servers/<srv>/listen (lectura previa + If-Match con su ETag), con foto de
    // rutas/hosts antes y después; si bajan, se deshace ese PATCH. Nunca recarga Caddy.
    // El fichero se mantiene como marca de estado ("Caddy está en el puerto de reserva"):
    // restoreCaddyPort solo actúa si existe. Un arranque posterior usa el autosave
    // (--resume), que ya lleva el listen cambiado, así que sigue siendo coherente. Un
    // `caddy reload` desde el Caddyfile devolvería el :443 (el Caddyfile no conoce el
    // override): no recargues Caddy durante un relevo.
    private const CADDY_PORT_OVERRIDE_FILE = '/etc/caddy/failover-port-override';

    private static function switchCaddyPort(array $c): array
    {
        $normalPort = (int)($c['failover_caddy_normal_port'] ?: 443) ?: 443;
        $backupPort = (int)($c['failover_caddy_backup_port'] ?: 8443) ?: 8443;
        @file_put_contents(self::CADDY_PORT_OVERRIDE_FILE, (string)$backupPort);
        $r = self::caddySwitchListenPort($normalPort, $backupPort, false);
        $log = $r['log'];
        $log[] = $r['ok']
            ? "Caddy → port {$backupPort} (en caliente por la API, rutas intactas)"
            : "WARNING: Caddy no cambió de puerto; sigue en :{$normalPort}";
        return $log;
    }

    private static function restoreCaddyPort(array $c): array
    {
        $log = [];
        if (!file_exists(self::CADDY_PORT_OVERRIDE_FILE)) {
            return $log;
        }
        $normalPort = (int)($c['failover_caddy_normal_port'] ?: 443) ?: 443;
        $backupPort = (int)($c['failover_caddy_backup_port'] ?: 8443) ?: 8443;
        // Si la entrada alternativa (IngressService) usa ese mismo puerto, el servidor
        // debe seguir escuchando en él: se añade el normal sin quitar el de reserva.
        $keepBackup = false;
        try {
            $ing = IngressService::config();
            $keepBackup = !empty($ing['enabled']) && (int)$ing['port'] === $backupPort;
        } catch (\Throwable) {
        }
        $r = self::caddySwitchListenPort($backupPort, $normalPort, $keepBackup);
        $log = $r['log'];
        if ($r['ok']) {
            @unlink(self::CADDY_PORT_OVERRIDE_FILE);
            $log[] = "Caddy restored to :{$normalPort} (en caliente por la API, rutas intactas)";
        } else {
            $log[] = "WARNING: Caddy no volvió a :{$normalPort}; se deja " . self::CADDY_PORT_OVERRIDE_FILE . " para reintentar";
        }
        return $log;
    }

    private static function caddyApiUrl(): string
    {
        try {
            $cfg = require PANEL_ROOT . '/config/panel.php';
            return rtrim((string)($cfg['caddy']['api_url'] ?? 'http://localhost:2019'), '/');
        } catch (\Throwable) {
            return 'http://localhost:2019';
        }
    }

    /** Llamada a la API de Caddy: ['code' => int, 'body' => string, 'etag' => string]. */
    private static function caddyApiCall(string $method, string $path, mixed $body = null, string $ifMatch = ''): array
    {
        $etag = '';
        $ch = curl_init(self::caddyApiUrl() . $path);
        $headers = ['Content-Type: application/json'];
        if ($ifMatch !== '') {
            $headers[] = 'If-Match: ' . $ifMatch;
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$etag): int {
                if (stripos($line, 'etag:') === 0) {
                    $etag = trim(substr($line, 5));
                }
                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_SLASHES));
        }
        $out = (string)curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['code' => $code, 'body' => $out, 'etag' => $etag];
    }

    /** Foto de apps/http/servers: nº total de rutas y conjunto de hosts (null si no se pudo leer). */
    private static function caddyRouteSnapshot(): ?array
    {
        $r = self::caddyApiCall('GET', '/config/apps/http/servers');
        $servers = $r['code'] === 200 ? json_decode($r['body'], true) : null;
        if (!is_array($servers)) {
            return null;
        }
        $routes = 0;
        $hosts = [];
        foreach ($servers as $name => $srv) {
            foreach ((is_array($srv) ? (array)($srv['routes'] ?? []) : []) as $route) {
                $routes++;
                foreach ((array)($route['match'] ?? []) as $m) {
                    foreach ((array)($m['host'] ?? []) as $h) {
                        if (is_string($h) && $h !== '') {
                            $hosts[$h] = true;
                        }
                    }
                }
            }
        }
        ksort($hosts);
        return ['servers' => $servers, 'routes' => $routes, 'hosts' => array_keys($hosts)];
    }

    private static function listenEntryPort(string $entry): ?int
    {
        return preg_match('/:(\d+)$/', $entry, $m) ? (int)$m[1] : null;
    }

    /**
     * Cambia en caliente el puerto de escucha del servidor web de Caddy (fromPort → toPort)
     * tocando SOLO /config/apps/http/servers/<srv>/listen. Con $keepFrom se añade toPort
     * sin quitar fromPort. Devuelve ['ok' => bool, 'log' => string[]].
     */
    private static function caddySwitchListenPort(int $fromPort, int $toPort, bool $keepFrom): array
    {
        $log = [];
        $before = self::caddyRouteSnapshot();
        if ($before === null) {
            return ['ok' => false, 'log' => ['ERROR: no se pudo leer la config de Caddy; no se toca el puerto']];
        }

        // Servidor web: el que escucha en fromPort (preferente srv0); si ya escucha en
        // toPort y no en fromPort, no hay nada que hacer.
        $server = null;
        $already = null;
        foreach ($before['servers'] as $name => $srv) {
            $ports = array_map(static fn($l) => self::listenEntryPort((string)$l), (array)($srv['listen'] ?? []));
            if (in_array($fromPort, $ports, true)) {
                if ($server === null || $name === 'srv0') {
                    $server = (string)$name;
                }
            } elseif (in_array($toPort, $ports, true) && ($already === null || $name === 'srv0')) {
                $already = (string)$name;
            }
        }
        if ($server === null) {
            return $already !== null
                ? ['ok' => true, 'log' => ["Caddy ({$already}) ya escucha en :{$toPort}"]]
                : ['ok' => false, 'log' => ["ERROR: ningún servidor de Caddy escucha en :{$fromPort}"]];
        }
        foreach ($before['servers'] as $name => $srv) {
            if ((string)$name === $server) {
                continue;
            }
            foreach ((array)($srv['listen'] ?? []) as $l) {
                if (self::listenEntryPort((string)$l) === $toPort) {
                    return ['ok' => false, 'log' => ["ERROR: :{$toPort} ya lo usa el servidor {$name} de Caddy; no se toca el puerto"]];
                }
            }
        }

        $path = "/config/apps/http/servers/{$server}/listen";
        $oldListen = null;
        $newListen = null;
        $written = false;
        for ($try = 0; $try < 3 && !$written; $try++) {
            $g = self::caddyApiCall('GET', $path);
            $oldListen = $g['code'] === 200 ? json_decode($g['body'], true) : null;
            if (!is_array($oldListen)) {
                return ['ok' => false, 'log' => ["ERROR: no se pudo leer {$path} (HTTP {$g['code']})"]];
            }
            $newListen = [];
            foreach ($oldListen as $l) {
                $l = (string)$l;
                if (self::listenEntryPort($l) === $fromPort) {
                    if ($keepFrom) {
                        $newListen[] = $l;
                    }
                    $newListen[] = (string)preg_replace('/:\d+$/', ':' . $toPort, $l);
                } else {
                    $newListen[] = $l;
                }
            }
            $newListen = array_values(array_unique($newListen));
            if ($newListen === $oldListen) {
                return ['ok' => true, 'log' => ["Caddy ({$server}) ya escucha en :{$toPort}"]];
            }
            $p = self::caddyApiCall('PATCH', $path, $newListen, $g['etag']);
            if ($p['code'] === 412) {
                $log[] = "Caddy: {$path} cambió entre lectura y escritura; se relee";
                continue;
            }
            if ($p['code'] < 200 || $p['code'] >= 300) {
                return ['ok' => false, 'log' => array_merge($log, ["ERROR: PATCH {$path} → HTTP {$p['code']}: " . trim($p['body'])])];
            }
            $written = true;
        }
        if (!$written) {
            return ['ok' => false, 'log' => array_merge($log, ["ERROR: {$path} cambiaba sin parar; no se tocó"])];
        }

        // Verificación: listen aplicado y ninguna ruta ni host perdido.
        $after = self::caddyRouteSnapshot();
        $chk = self::caddyApiCall('GET', $path);
        $applied = $chk['code'] === 200 && json_decode($chk['body'], true) === $newListen;
        $lost = $after === null ? ['(config ilegible)'] : array_values(array_diff($before['hosts'], $after['hosts']));
        $fewer = $after === null || $after['routes'] < $before['routes'];
        if (!$applied || $lost || $fewer) {
            $rv = self::caddyApiCall('PATCH', $path, $oldListen);
            $msg = "ERROR: tras cambiar {$path} " . (!$applied ? 'no quedó aplicado' : 'faltaban rutas/hosts ('
                . ($after['routes'] ?? '?') . "/{$before['routes']} rutas; perdidos: " . implode(', ', array_slice($lost, 0, 10)) . ')')
                . '; revertido el listen → HTTP ' . $rv['code'];
            LogService::log('failover.caddy_port', 'reverted', $msg);
            return ['ok' => false, 'log' => array_merge($log, [$msg])];
        }
        LogService::log('failover.caddy_port', 'switched',
            "{$server}: " . json_encode($oldListen) . ' → ' . json_encode($newListen)
            . " ({$after['routes']} rutas, " . count($after['hosts']) . ' hosts)');
        return ['ok' => true, 'log' => array_merge($log, ["Caddy {$server}: listen " . implode(',', $oldListen) . ' → ' . implode(',', $newListen)])];
    }

    // ═══════════════════════════════════════════════════════════
    // ─── TTL Management ───────────────────────────────────────
    // ═══════════════════════════════════════════════════════════

    private static function lowerTtl(array $c): array
    {
        $log = [];
        $ttl = (int)($c['failover_ttl_alert'] ?: 60);
        $accounts = CloudflareService::getConfiguredAccounts();

        foreach (self::getServersByRole(self::ROLE_PRIMARY) as $srv) {
            if (!$srv['ip']) continue;
            foreach ($accounts as $acct) {
                foreach ($acct['zones'] ?? [] as $zone) {
                    $r = CloudflareService::batchUpdateTtl($acct['token'], $zone['id'], $srv['ip'], $ttl);
                    if (($r['updated'] ?? 0) > 0) $log[] = "TTL→{$ttl}s for {$srv['name']}: {$r['updated']} records";
                }
            }
        }

        return $log;
    }

    // ═══════════════════════════════════════════════════════════
    // ─── Domain Inventory ─────────────────────────────────────
    // ═══════════════════════════════════════════════════════════

    public static function getLocalDomains(): array
    {
        try {
            $accounts = Database::fetchAll("SELECT domain FROM hosting_accounts WHERE status = 'active' ORDER BY domain");
            $domains = array_column($accounts, 'domain');
            $extras = Database::fetchAll(
                "SELECT d.domain FROM hosting_domains d JOIN hosting_accounts a ON a.id = d.account_id WHERE a.status = 'active'"
            );
            return array_unique(array_merge($domains, array_column($extras, 'domain')));
        } catch (\Throwable) {
            return [];
        }
    }

    public static function getRemoteDomains(): array
    {
        $domains = [];

        // 1. Try fetching from remote servers via /api/domains
        $remoteSources = self::getRemoteDomainSources();
        foreach ($remoteSources as $source) {
            $url = rtrim($source['url'] ?? '', '/') . '/api/domains';
            $token = $source['token'] ?? '';
            if (!$url || !$token) continue;

            $fetched = self::fetchRemoteDomains($url, $token);
            if (!empty($fetched)) {
                $domains = array_merge($domains, $fetched);
            }
        }

        // 2. Merge with manual textarea (always, as fallback/supplement)
        $raw = Settings::get('failover_remote_domains', '');
        if ($raw) {
            $manual = array_filter(array_map('trim', explode("\n", $raw)));
            $domains = array_merge($domains, $manual);
        }

        return array_values(array_unique($domains));
    }

    /**
     * Fetch domain list from a remote server's /api/domains endpoint.
     */
    public static function fetchRemoteDomains(string $url, string $token): array
    {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Authorization: Bearer ' . $token,
            ],
        ];
        $opts = array_replace($opts, TlsClient::forUrl($url));
        curl_setopt_array($ch, $opts);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode === 200 && $response) {
            $data = json_decode($response, true);
            if (is_array($data) && ($data['ok'] ?? false) && !empty($data['domains'])) {
                // Cache the result for when the remote server is unreachable
                Settings::set('failover_remote_domains_cache_' . md5($url), json_encode($data['domains']));
                Settings::set('failover_remote_domains_cache_at_' . md5($url), date('Y-m-d H:i:s'));
                return $data['domains'];
            }
        }

        // Fallback: use cached domains if remote is unreachable
        $cached = Settings::get('failover_remote_domains_cache_' . md5($url), '');
        if ($cached) {
            $cachedDomains = json_decode($cached, true);
            return is_array($cachedDomains) ? $cachedDomains : [];
        }

        return [];
    }

    /**
     * Get configured remote domain sources (servers that expose /api/domains).
     * Stored as JSON array: [{url, token, name}]
     */
    public static function getRemoteDomainSources(): array
    {
        $raw = Settings::get('failover_remote_domain_sources', '[]');
        $sources = json_decode($raw, true);
        return is_array($sources) ? $sources : [];
    }

    public static function saveRemoteDomainSources(array $sources): void
    {
        Settings::set('failover_remote_domain_sources', json_encode($sources));
    }

    public static function getDomainsNotInCloudflare(): array
    {
        $allDomains = self::getLocalDomains();
        $cfDomains = [];

        foreach (CloudflareService::getConfiguredAccounts() as $acct) {
            foreach ($acct['zones'] ?? [] as $zone) {
                $records = CloudflareService::getAllDomainRecords($acct['token'], $zone['id']);
                if ($records['ok']) {
                    foreach ($records['result'] ?? [] as $r) $cfDomains[] = $r['name'];
                }
            }
        }
        $cfDomains = array_unique($cfDomains);

        return array_filter($allDomains, function ($domain) use ($cfDomains) {
            foreach ($cfDomains as $cf) {
                if ($domain === $cf || str_ends_with($domain, '.' . $cf)) return false;
            }
            return true;
        });
    }

    // ═══════════════════════════════════════════════════════════
    // ─── History & Status ─────────────────────────────────────
    // ═══════════════════════════════════════════════════════════

    public static function getHistory(int $limit = 20): array
    {
        try {
            return Database::fetchAll(
                "SELECT * FROM panel_log WHERE action LIKE 'failover.%' ORDER BY created_at DESC LIMIT :limit",
                ['limit' => $limit]
            );
        } catch (\Throwable) {
            return [];
        }
    }

    public static function getStatusSummary(): array
    {
        $c = self::getConfig();
        $state = self::getState();
        $servers = self::getServers();

        return [
            'configured'     => self::isConfigured(),
            'state'          => $state,
            'state_label'    => self::stateLabel($state),
            'state_since'    => $c['failover_state_since'],
            'mode'           => $c['failover_mode'],
            'last_action'    => $c['failover_last_action'],
            'last_action_at' => $c['failover_last_action_at'],
            'servers'        => $servers,
            'dyndns'         => $c['failover_dyndns_hostname'],
            'dyndns_ip'      => $c['failover_dyndns_last_ip'],
            'caddy_l4_installed' => file_exists($c['failover_caddy_l4_bin']),
        ];
    }

    public static function stateLabel(string $state): string
    {
        return match ($state) {
            self::STATE_NORMAL       => 'Normal',
            self::STATE_DEGRADED     => 'Degradado — Failover parcial',
            self::STATE_PRIMARY_DOWN => 'Primarios caídos — Failover activo',
            self::STATE_EMERGENCY    => 'Emergencia — Backup activo',
            default                  => 'Desconocido',
        };
    }

    // ═══════════════════════════════════════════════════════════
    // ─── Config Sync (Master → Slaves) ───────────────────────
    // ═══════════════════════════════════════════════════════════

    /**
     * Keys that are "config" (set by admin, synced to slaves).
     * Excludes runtime state: failover_state, failover_state_since,
     * failover_last_action, failover_last_action_at, failover_dyndns_last_ip.
     */
    public static function getSyncableConfigKeys(): array
    {
        return [
            'failover_mode',
            'failover_dyndns_provider', 'failover_dyndns_hostname',
            'failover_ttl_normal', 'failover_ttl_alert', 'failover_ttl_failover',
            'failover_check_interval', 'failover_down_threshold',
            'failover_up_threshold', 'failover_check_timeout',
            'failover_cooldown_minutes',
            'failover_caddy_l4_bin', 'failover_caddy_l4_conf',
            'failover_caddy_normal_port', 'failover_caddy_backup_port',
            'failover_disk_critical_pct', 'failover_disk_warning_pct',
            'failover_load_critical_mult', 'failover_load_warning_mult',
            'failover_pg_panel_severity', 'failover_pg_hosting_severity',
            'failover_mysql_severity', 'failover_caddy_severity',
            'failover_dns_exclude', 'failover_dns_exclude_auto',
            'dns_guard',
            'failover_preferred_ip', 'failover_return_stable_minutes',
            'failover_site_probes', 'failover_site_alive_wait_minutes',
            'filesync_snapshot',
            // Bloqueos de Cloudflare: la configuración sigue al que manda (solo ajustes y huellas de sondas)
            'cf_guard_mode', 'cf_guard_restore_minutes', 'cf_guard_excluded', 'cf_guard_display_tz', 'cf_guard_probes', 'cf_guard_extra_hosts',
            // Bloqueo de ficheros sensibles por hosting: la lista de docroots sigue al que manda (mismas rutas en todos los nodos)
            'hosting_sensitive_roots', 'hosting_sensitive_deny',
        ];
    }

    /**
     * En el MASTER: si su configuración de «Bloqueos Cloudflare» está en blanco y otro nodo tiene la suya, la adopta
     * (modo, minutos, exclusiones y las huellas de las sondas). Tras un relevo el nuevo master tenía todo vacío y,
     * peor, su copia vacía podía pisar la del antiguo. Solo añade y nunca pisa una configuración que ya existe.
     * Cada 5 min como mucho; sin red cuando ya tiene configuración. Devuelve lo hecho o ''.
     */
    public static function pullCfGuardFromPeers(): string
    {
        if (Settings::get('cluster_role', '') !== 'master' || !CfGuardService::isConfigBlank()) {
            return '';
        }
        if (time() - (int)Settings::get('cf_guard_adopt_at', '0') < 300) {
            return '';
        }
        Settings::set('cf_guard_adopt_at', (string)time());
        $local = CfGuardService::exportConfig();
        foreach (ClusterService::getNodes() as $n) {
            if (($n['status'] ?? '') === 'offline') {
                continue;
            }
            $r = ClusterService::callNode((int)$n['id'], 'POST', 'api/cluster/action', ['action' => 'export-cf-guard', 'payload' => []]);
            $peer = $r['data']['result'] ?? null;
            if (empty($r['ok']) || !is_array($peer)) {
                continue;
            }
            $plan = CfGuardService::adoptionPlan($local, $peer);
            if (!$plan) {
                continue;
            }
            foreach ($plan as $k => $v) {
                Settings::set($k, (string)$v);
            }
            CfGuardService::event('info', "Configuración de bloqueos adoptada de «{$n['name']}»: modo {$plan['cf_guard_mode']}, "
                . count((array)json_decode($plan['cf_guard_probes'], true)) . ' sonda(s)'
                . (isset($plan['cf_guard_excluded']) ? ', exclusiones' : '') . '.');
            LogService::log('cf-guard', 'adopt', "Configuración adoptada de {$n['name']}");
            return "configuración de Bloqueos Cloudflare adoptada de «{$n['name']}» (modo {$plan['cf_guard_mode']})";
        }
        return '';
    }

    /**
     * Push full failover config to all slave nodes.
     * Called after any config save on the master.
     * If a slave is unreachable, the action is enqueued with 3 retries.
     */
    /**
     * En el master: traer las cuentas de Cloudflare que tengan otros nodos y aquí falten
     * (por nombre), p. ej. si se configuraron cuando otro nodo mandaba. Viajan por el
     * canal autenticado del cluster, igual que cuando el master las envía; nunca pasan
     * por la pantalla. Solo añade: las cuentas de aquí no se tocan. Sin $apply, solo dice
     * cuáles traería.
     */
    public static function pullCfAccountsFromPeers(bool $apply = false): array
    {
        $local = json_decode(Settings::get('failover_cf_accounts', '[]'), true) ?: [];
        $have = array_map(static fn($a) => strtolower((string)($a['name'] ?? '')), $local);
        $new = [];
        $nodes = [];
        foreach (ClusterService::getNodes() as $n) {
            $r = ClusterService::callNode((int)$n['id'], 'POST', 'api/cluster/action', ['action' => 'export-cf-accounts', 'payload' => []]);
            $d = $r['data'] ?? null;
            if (empty($r['ok']) || empty($d['ok'])) {
                $nodes[(string)$n['name']] = 'sin respuesta: ' . ($d['error'] ?? $r['error'] ?? '?');
                continue;
            }
            $names = [];
            foreach ((array)($d['accounts'] ?? []) as $acct) {
                $name = strtolower((string)($acct['name'] ?? ''));
                if ($name === '' || in_array($name, $have, true) || trim((string)($acct['token'] ?? '')) === '') {
                    continue;
                }
                $have[] = $name;
                $new[] = $acct;
                $names[] = (string)$acct['name'];
            }
            $nodes[(string)$n['name']] = $names ? 'trae ' . implode(', ', $names) : 'nada nuevo';
        }
        if ($apply && $new) {
            $kept = CloudflareService::storeIncomingAccounts(array_merge($local, $new));
            LogService::log('failover.cf', 'pull', 'Cuentas de Cloudflare traídas de otros nodos: ' . implode(', ', array_map(static fn($a) => (string)$a['name'], $new))
                . ($kept ? ' (token no válido en: ' . implode(', ', $kept) . ')' : ''));
        }
        return ['ok' => true, 'apply' => $apply, 'accounts' => array_map(static fn($a) => (string)$a['name'], $new), 'nodes' => $nodes];
    }

    public static function pushConfigToSlaves(bool $updateCaddyToken = false, ?string $caddyToken = null): array
    {
        $clusterRole = Settings::get('cluster_role', '');
        if ($clusterRole !== 'master') {
            return ['ok' => false, 'error' => 'Only master can push config'];
        }

        // Build the payload
        $configKeys = self::getSyncableConfigKeys();
        $config = [];
        foreach ($configKeys as $key) {
            $val = Settings::get($key, '');
            if ($val !== '') {
                $config[$key] = $val;
            }
        }
        // Un master con la configuración de «Bloqueos Cloudflare» en blanco NO la manda: pisaría la de un slave que
        // sí la tiene (p. ej. tras un relevo, la del antiguo master). Primero la adopta (pullCfGuardFromPeers).
        if (CfGuardService::isConfigBlank()) {
            foreach (CfGuardService::SYNC_KEYS as $k) {
                unset($config[$k]);
            }
        }

        $cfAccountsRaw = json_decode(Settings::get('failover_cf_accounts', '[]'), true);
        if (!is_array($cfAccountsRaw)) {
            $cfAccountsRaw = [];
        }

        // Tokens are stored encrypted with a key derived from THIS node's DB_PASS
        // (sha256(DB_PASS)). Every node has a different DB_PASS, so a slave can
        // never decrypt a token encrypted by the master — shipping the ciphertext
        // guaranteed failure, which is why the token never reached the slaves.
        //
        // When the operator explicitly asked to propagate the token, decrypt here
        // (we hold the key) and send the plaintext. The hop is protected by the
        // cluster's mutual-TLS channel and the payload is only sent to
        // authenticated nodes. Without that flag, ciphertext is kept as-is.
        // Siempre descifrado: el slave no puede descifrar lo cifrado con la clave de
        // este panel (ver CloudflareService::accountsForTransfer).
        $cfAccountsForPush = CloudflareService::accountsForTransfer();
        // Los nombres de máquina que conoce el master (su hostname, sus nodos) viajan al
        // slave, que es quien hace el relevo y debe dejarlos quietos.
        Settings::set('failover_dns_exclude_auto', implode(',', CloudflareService::machineNameLabels()));
        // Copia de ficheros del master, para que el slave, si se promueve, mande los
        // ficheros al antiguo master igual que se los mandaba él (ClusterService::adoptPeerAsFileSyncTarget).
        $fs = FileSyncService::snapshotForPeer();
        Settings::set('filesync_snapshot', json_encode($fs));
        $config['filesync_snapshot'] = Settings::get('filesync_snapshot', '');
        $config['failover_dns_exclude_auto'] = Settings::get('failover_dns_exclude_auto', '');

        $payload = [
            'config'            => $config,
            'servers'           => self::getServers(),
            'cf_accounts'       => $cfAccountsForPush,
            'remote_domains'    => Settings::get('failover_remote_domains', ''),
            'update_caddy_token' => $updateCaddyToken,
        ];
        // Token que debe tener Caddy, elegido por el master (CloudflareService::caddyTokenFor).
        // El slave lo compara con el suyo y solo reinicia Caddy si cambia, o siempre si
        // update_caddy_token (forzar). Sin esto el slave no toca Caddy.
        if ($caddyToken !== null && $caddyToken !== '') {
            $payload['caddy_token'] = $caddyToken;
        }

        // Push to all active cluster nodes
        $nodes = ClusterService::getActiveNodes();
        $results = [];

        foreach ($nodes as $node) {
            $nodeId = (int)($node['id'] ?? 0);
            if (!$nodeId) continue;

            // Try direct push first
            try {
                $response = ClusterService::callNode($nodeId, 'POST', 'api/cluster/action', [
                    'action'  => 'sync-failover-config',
                    'payload' => $payload,
                ]);

                if ($response['ok'] ?? false) {
                    // The push succeeding does NOT mean the Caddy token landed:
                    // the slave may lack update-caddy-token.sh or be unable to
                    // decrypt it. Surface that instead of reporting a clean OK.
                    $slave = $response['data']['result'] ?? $response['data'] ?? [];
                    $tokenErr = (string)($slave['caddy_token_error'] ?? '');
                    $tokenOk  = !empty($slave['caddy_token_updated']);
                    // Un slave con panel antiguo no entiende 'caddy_token': ni lo aplica ni da error.
                    if ($caddyToken !== null && $tokenErr === '' && !$tokenOk && empty($slave['caddy_token_checked'])) {
                        $tokenErr = 'su panel es antiguo y no sabe sincronizar el token; actualízalo (bin/update.sh) y vuelve a guardar';
                    }

                    $results[] = [
                        'node'                => $node['name'],
                        'ok'                  => true,
                        'method'              => 'direct',
                        'caddy_token_updated' => $tokenOk,
                        'caddy_token_error'   => $tokenErr,
                    ];
                    // La config de relevo se manda ENTERA: los envíos anteriores que fallaron
                    // a este nodo quedan superados por éste. Si no, el Dashboard seguía
                    // avisando de "desincronización" por fallos ya resueltos.
                    try {
                        Database::update('cluster_queue',
                            ['status' => 'cancelled', 'error_message' => 'Superado por un envío posterior correcto (' . date('Y-m-d H:i:s') . ')'],
                            "node_id = :n AND action = 'sync-failover-config' AND status IN ('failed','pending')", ['n' => $nodeId]);
                    } catch (\Throwable) {
                    }
                    LogService::log('failover.sync', 'push', "Config pushed to {$node['name']}"
                        . ($updateCaddyToken ? ($tokenOk ? ' (token Caddy OK)' : ' — TOKEN CADDY NO APLICADO: ' . $tokenErr) : ''));
                    continue;
                }
            } catch (\Throwable $e) {
                // Direct push failed, fall through to enqueue
            }

            // Direct push failed — enqueue for retry
            ClusterService::enqueue($nodeId, 'sync-failover-config', $payload, 3);
            $results[] = ['node' => $node['name'], 'ok' => false, 'method' => 'queued'];
            LogService::log('failover.sync', 'queued', "Config push queued for {$node['name']} (unreachable)");
        }

        return ['ok' => true, 'results' => $results];
    }

    /**
     * Pull failover config from master (called on slave boot/reconnect).
     * Returns true if config was successfully pulled and applied.
     */
    public static function pullConfigFromMaster(): bool
    {
        $clusterRole = Settings::get('cluster_role', '');
        if ($clusterRole !== 'slave') {
            return false;
        }

        $masterIp = Settings::get('cluster_master_ip', '');
        if (!$masterIp) return false;

        // Find master node in cluster_nodes
        $nodes = ClusterService::getNodes();
        $masterNode = null;
        foreach ($nodes as $node) {
            if (($node['role'] ?? '') === 'master' || str_contains($node['api_url'] ?? '', $masterIp)) {
                $masterNode = $node;
                break;
            }
        }

        // If no node found, try direct call with local token
        $panelPort = (int)(Settings::get('panel_port', '8444') ?: 8444);
        $localToken = Settings::get('cluster_local_token', '');

        if ($masterNode) {
            try {
                $response = ClusterService::callNode((int)$masterNode['id'], 'POST', 'api/cluster/action', [
                    'action' => 'pull-failover-config',
                    'payload' => [],
                ]);
            } catch (\Throwable $e) {
                LogService::log('failover.sync', 'pull-failed', "Cannot reach master: {$e->getMessage()}");
                return false;
            }
        } elseif ($localToken && $masterIp) {
            try {
                $response = ClusterService::callNodeDirect(
                    "https://{$masterIp}:{$panelPort}",
                    $localToken,
                    'POST',
                    'api/cluster/action',
                    ['action' => 'pull-failover-config', 'payload' => []]
                );
            } catch (\Throwable $e) {
                LogService::log('failover.sync', 'pull-failed', "Cannot reach master (direct): {$e->getMessage()}");
                return false;
            }
        } else {
            return false;
        }

        if (empty($response['ok'])) return false;

        // Apply received config
        $configKeys = self::getSyncableConfigKeys();
        foreach (($response['config'] ?? []) as $key => $value) {
            if (in_array($key, $configKeys, true)) {
                Settings::set($key, (string)$value);
            }
        }

        if (isset($response['servers']) && is_array($response['servers'])) {
            Settings::set('failover_servers', json_encode($response['servers']));
        }

        // Igual que al recibir el envío del master: una lista vacía no borra las cuentas
        // propias de este nodo (puede ser el único que las tiene).
        $incomingEmpty = isset($response['cf_accounts']) && $response['cf_accounts'] === [];
        $haveLocal = (json_decode(Settings::get('failover_cf_accounts', '[]'), true) ?: []) !== [];
        if (isset($response['cf_accounts']) && is_array($response['cf_accounts']) && !($incomingEmpty && $haveLocal)) {
            $kept = CloudflareService::storeIncomingAccounts($response['cf_accounts']);
            if ($kept) {
                LogService::log('failover.sync', 'cf-kept', 'Token de Cloudflare recibido no válido; se conserva el local en: ' . implode(', ', $kept));
            }
        }

        if (isset($response['remote_domains'])) {
            Settings::set('failover_remote_domains', (string)$response['remote_domains']);
        }

        Settings::set('failover_config_synced_at', date('Y-m-d H:i:s'));
        LogService::log('failover.sync', 'pull-ok', 'Failover config pulled from master');
        return true;
    }

    public static function stateBadgeClass(string $state): string
    {
        return match ($state) {
            self::STATE_NORMAL       => 'bg-success',
            self::STATE_DEGRADED     => 'bg-warning text-dark',
            self::STATE_PRIMARY_DOWN => 'bg-danger',
            self::STATE_EMERGENCY    => 'bg-danger',
            default                  => 'bg-secondary',
        };
    }
}
