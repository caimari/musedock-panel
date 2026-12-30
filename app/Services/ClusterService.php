<?php
namespace MuseDockPanel\Services;

use MuseDockPanel\Database;
use MuseDockPanel\Settings;
use MuseDockPanel\Security\TlsClient;
use MuseDockPanel\Env;
use MuseDockPanel\Services\FirewallService;
use MuseDockPanel\Services\NotificationService;

class ClusterService
{
    private static ?bool $clusterNodesHasStandby = null;

    // ═══════════════════════════════════════════════════════════
    // ─── Node Management ─────────────────────────────────────
    // ═══════════════════════════════════════════════════════════

    private static function clusterNodesHasStandbyColumn(): bool
    {
        if (self::$clusterNodesHasStandby !== null) {
            return self::$clusterNodesHasStandby;
        }

        try {
            $row = Database::fetchOne(
                "SELECT 1
                 FROM information_schema.columns
                 WHERE table_schema = 'public'
                   AND table_name = 'cluster_nodes'
                   AND column_name = 'standby'
                 LIMIT 1"
            );
            self::$clusterNodesHasStandby = !empty($row);
        } catch (\Throwable) {
            self::$clusterNodesHasStandby = false;
        }

        return self::$clusterNodesHasStandby;
    }

    public static function getNodes(): array
    {
        return Database::fetchAll('SELECT * FROM cluster_nodes ORDER BY name');
    }

    /**
     * Summarize replication DRIFT toward each node: cluster_queue items that
     * FAILED (exhausted retries = "dead", they never self-heal) or are stuck
     * pending. The panel replicates by events + a manual "Sync Todo"; there is
     * no auto-reconciliation, so dead items are silent drift. The dashboard uses
     * this to warn the admin instead of the drift going unnoticed (as happened
     * with 163 dead alias/redirect items that sat unnoticed since July).
     *
     * Returns ['total_dead'=>int, 'total_pending'=>int, 'nodes'=>[{node_id,name,
     * dead,pending,oldest,sample_error}], 'has_drift'=>bool]. Read-only, cheap.
     */
    public static function getSyncDriftSummary(): array
    {
        $out = ['total_dead' => 0, 'total_pending' => 0, 'nodes' => [], 'has_drift' => false];
        try {
            $rows = Database::fetchAll(
                "SELECT q.node_id,
                        COUNT(*) FILTER (WHERE q.status = 'failed' AND q.attempts >= q.max_attempts) AS dead,
                        COUNT(*) FILTER (WHERE q.status = 'pending') AS pending,
                        MIN(q.created_at) FILTER (WHERE q.status = 'failed' AND q.attempts >= q.max_attempts) AS oldest,
                        (ARRAY_AGG(q.error_message) FILTER (WHERE q.status = 'failed' AND q.attempts >= q.max_attempts))[1] AS sample_error
                 FROM cluster_queue q
                 WHERE q.status IN ('failed','pending')
                 GROUP BY q.node_id"
            );
        } catch (\Throwable $e) {
            // Older schema / no queue table: no drift info, fail safe (no banner).
            return $out;
        }
        $nodeNames = [];
        foreach (self::getNodes() as $n) { $nodeNames[(int)$n['id']] = $n['name'] ?? ('#' . $n['id']); }
        foreach ($rows as $r) {
            $dead = (int)($r['dead'] ?? 0);
            $pending = (int)($r['pending'] ?? 0);
            if ($dead === 0 && $pending === 0) continue;
            $out['total_dead'] += $dead;
            $out['total_pending'] += $pending;
            $out['nodes'][] = [
                'node_id'      => (int)$r['node_id'],
                'name'         => $nodeNames[(int)$r['node_id']] ?? ('#' . $r['node_id']),
                'dead'         => $dead,
                'pending'      => $pending,
                'oldest'       => $r['oldest'] ?? null,
                'sample_error' => $r['sample_error'] ?? '',
            ];
        }
        $out['has_drift'] = $out['total_dead'] > 0;
        // Detalle de las operaciones muertas (sin el contenido, que puede llevar hashes), para el modal del Dashboard
        $out['items'] = [];
        if ($out['has_drift']) {
            try {
                foreach (Database::fetchAll(
                    "SELECT q.id, q.node_id, q.action, q.payload->>'hosting_action' AS hosting_action,
                            coalesce(q.payload->'hosting_data'->>'domain', q.payload->'hosting_data'->>'main_domain') AS domain,
                            q.attempts, q.max_attempts, q.error_message, q.created_at
                     FROM cluster_queue q
                     WHERE q.status = 'failed' AND q.attempts >= q.max_attempts
                     ORDER BY q.created_at DESC, q.id DESC LIMIT 100"
                ) as $r) {
                    $r['node'] = $nodeNames[(int)$r['node_id']] ?? ('#' . $r['node_id']);
                    $out['items'][] = $r;
                }
            } catch (\Throwable) {
            }
        }
        return $out;
    }

    /**
     * ¿La orden «suspend_hosting» pide quitar el dominio de Caddy (en vez de poner la página de mantenimiento)?
     * Pura: acepta lo que llega por JSON o por formulario (true, 1, '1', 'true', 'on'…); cualquier otra cosa es no.
     */
    public static function wantsCaddyRemoval(array $hostingData): bool
    {
        return filter_var($hostingData['remove_caddy'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /** Get only nodes with web service — use for hosting sync (excludes mail-only nodes) */
    public static function getWebNodes(): array
    {
        return Database::fetchAll("SELECT * FROM cluster_nodes WHERE services::text LIKE '%web%' ORDER BY name");
    }

    /** Get only nodes NOT in standby — use for sync, queue processing, alerts */
    public static function getActiveNodes(): array
    {
        if (self::clusterNodesHasStandbyColumn()) {
            return Database::fetchAll('SELECT * FROM cluster_nodes WHERE standby = false ORDER BY name');
        }
        // Legacy schema fallback: standby column missing
        return Database::fetchAll('SELECT * FROM cluster_nodes ORDER BY name');
    }

    public static function getNode(int $id): ?array
    {
        return Database::fetchOne('SELECT * FROM cluster_nodes WHERE id = :id', ['id' => $id]);
    }

    /**
     * True if $ip belongs to a REGISTERED cluster node (its api_url host or a
     * WireGuard/address field in metadata). Used to gate destructive failover
     * actions so a leaked token can't point a node at an arbitrary IP and wipe
     * its databases. Also accepts the local node's own IPs.
     */
    public static function isKnownNodeIp(string $ip): bool
    {
        $ip = trim($ip);
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        // Local IPs count as known.
        foreach (preg_split('/\s+/', trim((string) shell_exec('hostname -I 2>/dev/null'))) as $lip) {
            if ($lip !== '' && $lip === $ip) return true;
        }
        // Never treat wildcard/loopback as a "known node" even if it appears in
        // node metadata — that would let a destructive action target this host.
        $dangerous = ['0.0.0.0', '127.0.0.1', '::', '::1'];
        if (in_array($ip, $dangerous, true)) {
            return false;
        }
        foreach (self::getNodes() as $n) {
            $host = parse_url((string)($n['api_url'] ?? ''), PHP_URL_HOST) ?: '';
            if ($host !== '' && $host === $ip) return true;
            // metadata may carry wg_ip / address — only accept valid, non-dangerous IPs.
            $meta = json_decode((string)($n['metadata'] ?? '{}'), true);
            if (is_array($meta)) {
                foreach (['wg_ip', 'address', 'ip', 'private_ip'] as $k) {
                    $v = trim((string)($meta[$k] ?? ''));
                    if ($v !== '' && filter_var($v, FILTER_VALIDATE_IP) && !in_array($v, $dangerous, true) && $v === $ip) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /**
     * Describe TLS trust state for a node from current metadata/config.
     *
     * status: ok|warning|critical|info
     * mode: pin|ca|auto|none
     */
    public static function getNodeTlsSummary(array $node, int $warnDays = 14, int $criticalDays = 7): array
    {
        $apiUrl = trim((string)($node['api_url'] ?? ''));
        $scheme = strtolower((string)(parse_url($apiUrl, PHP_URL_SCHEME) ?? ''));
        $host = strtolower((string)(parse_url($apiUrl, PHP_URL_HOST) ?? ''));

        $meta = json_decode((string)($node['metadata'] ?? '{}'), true);
        $meta = is_array($meta) ? $meta : [];
        $tlsPin = trim((string)($meta['tls_pin'] ?? ''));
        $tlsCaFile = trim((string)($meta['tls_ca_file'] ?? ''));

        if ($scheme !== 'https') {
            return [
                'status' => 'info',
                'mode' => 'none',
                'summary' => 'Nodo HTTP (sin TLS)',
                'host' => $host,
                'ca_file' => '',
                'days_left' => null,
                'not_after' => null,
            ];
        }

        if ($tlsPin !== '') {
            $pinShort = str_starts_with($tlsPin, 'sha256//')
                ? substr($tlsPin, 0, 20) . '...'
                : (str_starts_with($tlsPin, '/') ? basename($tlsPin) : substr($tlsPin, 0, 16) . '...');
            return [
                'status' => 'ok',
                'mode' => 'pin',
                'summary' => 'Pin TLS activo',
                'detail' => $pinShort,
                'host' => $host,
                'ca_file' => '',
                'days_left' => null,
                'not_after' => null,
            ];
        }

        if ($tlsCaFile === '') {
            return [
                'status' => self::isPrivateOrLocalHost($host) ? 'warning' : 'info',
                'mode' => 'auto',
                'summary' => self::isPrivateOrLocalHost($host)
                    ? 'Sin CA fija (auto-bootstrap en red privada)'
                    : 'Sin CA fija',
                'host' => $host,
                'ca_file' => '',
                'days_left' => null,
                'not_after' => null,
            ];
        }

        if (!is_file($tlsCaFile) || !is_readable($tlsCaFile)) {
            return [
                'status' => 'critical',
                'mode' => 'ca',
                'summary' => 'CA no accesible',
                'detail' => $tlsCaFile,
                'host' => $host,
                'ca_file' => $tlsCaFile,
                'days_left' => null,
                'not_after' => null,
            ];
        }

        $pem = (string)@file_get_contents($tlsCaFile);
        $cert = @openssl_x509_parse($pem);
        if (!is_array($cert) || empty($cert['validTo_time_t'])) {
            return [
                'status' => 'critical',
                'mode' => 'ca',
                'summary' => 'CA inválida',
                'detail' => basename($tlsCaFile),
                'host' => $host,
                'ca_file' => $tlsCaFile,
                'days_left' => null,
                'not_after' => null,
            ];
        }

        $now = time();
        $notAfterTs = (int)$cert['validTo_time_t'];
        $daysLeft = (int)floor(($notAfterTs - $now) / 86400);
        $notAfter = date('Y-m-d H:i:s', $notAfterTs);
        $subjectCn = self::extractCertCn($cert['subject'] ?? null);
        $issuerCn = self::extractCertCn($cert['issuer'] ?? null);

        $status = 'ok';
        $summary = 'CA válida';
        if ($daysLeft < 0) {
            $status = 'critical';
            $summary = 'CA expirada';
        } elseif ($daysLeft <= $criticalDays) {
            $status = 'critical';
            $summary = "CA vence en {$daysLeft} día(s)";
        } elseif ($daysLeft <= $warnDays) {
            $status = 'warning';
            $summary = "CA vence en {$daysLeft} día(s)";
        }

        return [
            'status' => $status,
            'mode' => 'ca',
            'summary' => $summary,
            'detail' => trim(($subjectCn ? $subjectCn : basename($tlsCaFile)) . ($issuerCn ? " · issuer: {$issuerCn}" : '')),
            'host' => $host,
            'ca_file' => $tlsCaFile,
            'days_left' => $daysLeft,
            'not_after' => $notAfter,
        ];
    }

    public static function addNode(
        string $name,
        string $apiUrl,
        string $authToken,
        array $services = ['web'],
        array $metadata = []
    ): int
    {
        // Nodo nuevo o emparejado otra vez (p. ej. reinstalado): su huella SSH antigua ya
        // no vale; la copia de ficheros guardará la nueva en la primera conexión.
        $host = (string)parse_url($apiUrl, PHP_URL_HOST);
        if ($host !== '') {
            FileSyncService::forgetHostKey($host);
        }
        $encryptedToken = ReplicationService::encryptPassword($authToken);
        $cleanMeta = array_filter([
            'tls_pin' => trim((string)($metadata['tls_pin'] ?? '')),
            'tls_ca_file' => trim((string)($metadata['tls_ca_file'] ?? '')),
        ], static fn($v) => $v !== '');

        return Database::insert('cluster_nodes', [
            'name'       => $name,
            'api_url'    => rtrim($apiUrl, '/'),
            'auth_token' => $encryptedToken,
            'status'     => 'offline',
            'role'       => 'standalone',
            'services'   => json_encode($services),
            'metadata'   => json_encode($cleanMeta, JSON_UNESCAPED_SLASHES),
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public static function updateNode(int $id, array $data): void
    {
        // Encrypt token if present
        if (isset($data['auth_token']) && $data['auth_token'] !== '') {
            $data['auth_token'] = ReplicationService::encryptPassword($data['auth_token']);
        }
        $data['updated_at'] = date('Y-m-d H:i:s');
        Database::update('cluster_nodes', $data, 'id = :id', ['id' => $id]);
    }

    /**
     * Nodo cuyo host (el de api_url) ES exactamente esta IP o nombre. Nunca por subcadena: buscar «10.10.70.1» con
     * LIKE '%10.10.70.1%' también casa 10.10.70.154 y 10.10.70.156, y así una prueba que quería aislar a mortadelo
     * ordenó apartarse a Filemon (relevo 2026-10-18). null si ninguno o si hay más de uno (ambiguo: no se adivina).
     */
    public static function getNodeByHost(string $host): ?array
    {
        $found = [];
        foreach (self::getNodes() as $n) {
            if (strcasecmp((string)(parse_url((string)($n['api_url'] ?? ''), PHP_URL_HOST) ?: ''), $host) === 0) {
                $found[] = $n;
            }
        }
        return count($found) === 1 ? $found[0] : null;
    }

    public static function removeNode(int $id): void
    {
        // Delete related queue items first (cascade should handle it, but be explicit)
        Database::delete('cluster_queue', 'node_id = :nid', ['nid' => $id]);
        Database::delete('cluster_nodes', 'id = :id', ['id' => $id]);
    }

    public static function generateToken(): string
    {
        return bin2hex(openssl_random_pseudo_bytes(32));
    }

    public static function getLocalStatus(): array
    {
        // Effective role: cluster_role (DB) takes priority over PANEL_ROLE (.env)
        $clusterRole = Settings::get('cluster_role', '');
        $envRole = Env::get('PANEL_ROLE', 'standalone');
        $role = ($clusterRole !== '' && $clusterRole !== 'standalone') ? $clusterRole : $envRole;

        // Uptime
        $uptime = trim((string)shell_exec('uptime -s 2>/dev/null'));

        // PostgreSQL 5432 (main cluster)
        $pg5432 = self::checkServiceStatus('postgresql', 5432);

        // PostgreSQL 5433 (panel cluster)
        $pg5433 = self::checkServiceStatus('postgresql', 5433);

        // MySQL status
        $mysqlStatus = self::checkServiceStatus('mysql', 3306);

        // Replication status
        $pgReplication = null;
        $mysqlReplication = null;
        $replRole = Settings::get('repl_role', 'standalone');

        try {
            if ($replRole === 'master') {
                $pgReplication = ReplicationService::getPgMasterStatus();
                $mysqlReplication = ReplicationService::getMysqlMasterStatus();
            } elseif ($replRole === 'slave') {
                $pgReplication = ReplicationService::getPgSlaveStatus();
                $mysqlReplication = ReplicationService::getMysqlSlaveStatus();
            }
        } catch (\Throwable) {}

        // Disk usage
        $diskUsage = self::parseDiskUsage();

        // RAM usage
        $ramUsage = self::parseMemInfo();

        // CPU load
        $cpuLoad = self::parseCpuLoad();

        // Hosting count
        $hostingCount = 0;
        try {
            $row = Database::fetchOne('SELECT COUNT(*) AS cnt FROM hosting_accounts');
            $hostingCount = (int)($row['cnt'] ?? 0);
        } catch (\Throwable) {}

        // Panel version
        $panelVersion = defined('PANEL_VERSION') ? PANEL_VERSION : '0.4.0';

        // Active hostings
        $hostings = [];
        try {
            $hostings = Database::fetchAll("SELECT id, domain, username, status FROM hosting_accounts WHERE status != 'deleted' ORDER BY domain");
        } catch (\Throwable) {}

        return [
            'role'              => $role,
            'repl_role'         => $replRole,
            'cluster_role'      => Settings::get('cluster_role', 'standalone'),
            'uptime'            => $uptime,
            'pg_5432_status'    => $pg5432,
            'pg_5433_status'    => $pg5433,
            'mysql_status'      => $mysqlStatus,
            'pg_replication'    => $pgReplication,
            'mysql_replication' => $mysqlReplication,
            'disk_usage'        => $diskUsage,
            'ram_usage'         => $ramUsage,
            'cpu_load'          => $cpuLoad,
            'hosting_count'     => $hostingCount,
            'panel_version'     => $panelVersion,
            'hostings'          => $hostings,
            'timestamp'         => date('Y-m-d H:i:s'),
        ];
    }

    private static function checkServiceStatus(string $service, int $port): array
    {
        $running = false;
        $replRole = 'standalone';

        if ($service === 'postgresql') {
            // Check if port is listening
            $check = trim((string)shell_exec("ss -tlnp 2>/dev/null | grep ':{$port} '"));
            $running = !empty($check);

            if ($running) {
                // Detect replication role
                try {
                    $isInRecovery = trim((string)shell_exec("sudo -u postgres psql -p {$port} -tAc \"SELECT pg_is_in_recovery()\" 2>/dev/null"));
                    if ($isInRecovery === 't') {
                        $replRole = 'slave';
                    } elseif ($isInRecovery === 'f') {
                        // Check if has any replication connections
                        $replCount = trim((string)shell_exec("sudo -u postgres psql -p {$port} -tAc \"SELECT count(*) FROM pg_stat_replication\" 2>/dev/null"));
                        $replRole = ((int)$replCount > 0) ? 'master' : 'standalone';
                    }
                } catch (\Throwable) {}
            }
        } elseif ($service === 'mysql') {
            $check = trim((string)shell_exec("ss -tlnp 2>/dev/null | grep ':{$port} '"));
            $running = !empty($check);

            if ($running) {
                try {
                    $slaveStatus = trim((string)shell_exec("mysql -e \"SHOW SLAVE STATUS\\G\" 2>/dev/null"));
                    if (!empty($slaveStatus) && str_contains($slaveStatus, 'Slave_IO_Running')) {
                        $replRole = 'slave';
                    } else {
                        $masterStatus = trim((string)shell_exec("mysql -e \"SHOW MASTER STATUS\\G\" 2>/dev/null"));
                        if (!empty($masterStatus) && str_contains($masterStatus, 'File:')) {
                            $replRole = 'master';
                        }
                    }
                } catch (\Throwable) {}
            }
        }

        return [
            'running'  => $running,
            'repl_role' => $replRole,
        ];
    }

    private static function parseDiskUsage(): array
    {
        $output = trim((string)shell_exec("df -h / 2>/dev/null | tail -1"));
        if (!$output) {
            return ['total' => '?', 'used' => '?', 'available' => '?', 'percent' => '?'];
        }
        $parts = preg_split('/\s+/', $output);
        return [
            'total'     => $parts[1] ?? '?',
            'used'      => $parts[2] ?? '?',
            'available' => $parts[3] ?? '?',
            'percent'   => $parts[4] ?? '?',
        ];
    }

    private static function parseMemInfo(): array
    {
        $meminfo = @file_get_contents('/proc/meminfo');
        if (!$meminfo) {
            return ['total' => 0, 'used' => 0, 'available' => 0, 'percent' => 0];
        }

        $total = 0;
        $available = 0;
        if (preg_match('/MemTotal:\s+(\d+)/', $meminfo, $m)) $total = (int)$m[1];
        if (preg_match('/MemAvailable:\s+(\d+)/', $meminfo, $m)) $available = (int)$m[1];
        $used = $total - $available;
        $percent = $total > 0 ? round(($used / $total) * 100, 1) : 0;

        return [
            'total'     => round($total / 1024, 0),   // MB
            'used'      => round($used / 1024, 0),
            'available' => round($available / 1024, 0),
            'percent'   => $percent,
        ];
    }

    private static function parseCpuLoad(): array
    {
        $loadavg = @file_get_contents('/proc/loadavg');
        if (!$loadavg) {
            return ['1min' => 0, '5min' => 0, '15min' => 0];
        }
        $parts = explode(' ', $loadavg);
        return [
            '1min'  => (float)($parts[0] ?? 0),
            '5min'  => (float)($parts[1] ?? 0),
            '15min' => (float)($parts[2] ?? 0),
        ];
    }

    // ═══════════════════════════════════════════════════════════
    // ─── Queue Management ────────────────────────────────────
    // ═══════════════════════════════════════════════════════════

    private static bool $kickRegistered = false;

    /**
     * Pide que la cola se procese YA (una vez por petición, al terminar): una configuración del relevo, un hosting, un usuario o un buzón nuevos
     * llegan a las réplicas en segundos y no en la siguiente vuelta del cron. Segundo plano, sin esperar; solo en el master sin apartar.
     */
    private static function kickQueue(): void
    {
        if (self::$kickRegistered || defined('MUSEDOCK_QUEUE_WORKER') || Settings::get('cluster_role', '') !== 'master' || Settings::get('cluster_fenced', '0') === '1') {
            return;
        }
        self::$kickRegistered = true;
        register_shutdown_function(static function (): void {
            $root = defined('PANEL_ROOT') ? PANEL_ROOT : dirname(__DIR__, 2);
            @shell_exec('nohup /usr/bin/php ' . escapeshellarg($root . '/bin/cluster-queue-kick.php') . ' >/dev/null 2>&1 &');
        });
    }

    public static function enqueue(int $nodeId, string $action, array $payload, int $priority = 5, int $maxAttempts = 3): int
    {
        self::kickQueue();   // procesar ya (una vez por petición), sin esperar a la vuelta del cron
        $idempotencyKey = self::buildQueueIdempotencyKey($nodeId, $action, $payload);
        if ($idempotencyKey !== null) {
            $existing = Database::fetchOne(
                "SELECT id FROM cluster_queue WHERE status = 'pending' AND idempotency_key = :k LIMIT 1",
                ['k' => $idempotencyKey]
            );
            if ($existing) {
                Database::update('cluster_queue', [
                    'payload'      => json_encode($payload),
                    'priority'     => $priority,
                    'scheduled_at' => date('Y-m-d H:i:s'),
                ], 'id = :id', ['id' => (int)$existing['id']]);
                return (int)$existing['id'];
            }
        }

        $pausedReason = null;
        $pausedAt = null;
        if (str_starts_with($action, 'mail_')) {
            $latestHealth = self::getLatestMailQueuePauseState($nodeId);
            if (!empty($latestHealth['pause_queue'])) {
                $pausedReason = (string)($latestHealth['reason'] ?: 'node_mail_db_degraded');
                $pausedAt = date('Y-m-d H:i:s');
            }
        }

        return Database::insert('cluster_queue', [
            'node_id'      => $nodeId,
            'action'       => $action,
            'payload'      => json_encode($payload),
            'status'       => 'pending',
            'idempotency_key' => $idempotencyKey,
            'paused_reason' => $pausedReason,
            'paused_at' => $pausedAt,
            'priority'     => $priority,
            'attempts'     => 0,
            'max_attempts' => max(1, $maxAttempts),
            'scheduled_at' => date('Y-m-d H:i:s'),
            'created_at'   => date('Y-m-d H:i:s'),
        ]);
    }

    private static function buildQueueIdempotencyKey(int $nodeId, string $action, array $payload): ?string
    {
        if (!str_starts_with($action, 'mail_')) {
            return null;
        }

        // For aliases the unique target is the SOURCE address, not email/domain.
        // Bug fix: without this, several aliases on the same domain all fell back
        // to $payload['domain'] and produced the SAME idempotency key, so only
        // the first of a batch was enqueued and the rest were dropped as
        // "duplicates" — leaving the slave missing aliases after a resync.
        $target = $payload['email']
            ?? $payload['source']          // mail_upsert_alias / mail_delete_alias
            ?? $payload['domain']
            ?? $payload['home_dir']
            ?? $payload['mail_hostname']
            ?? '';

        $target = trim((string)$target);
        if ($target === '') {
            return null;
        }

        return hash('sha256', $nodeId . '|' . $action . '|' . strtolower($target));
    }

    private static function getLatestMailQueuePauseState(int $nodeId): array
    {
        try {
            $row = Database::fetchOne(
                "SELECT pause_queue, status, message
                 FROM mail_node_health
                 WHERE node_id = :nid
                 ORDER BY checked_at DESC
                 LIMIT 1",
                ['nid' => $nodeId]
            );
            if (!$row) {
                return ['pause_queue' => false, 'reason' => ''];
            }
            $pause = filter_var($row['pause_queue'] ?? false, FILTER_VALIDATE_BOOLEAN);
            return [
                'pause_queue' => $pause,
                'reason' => $pause ? ((string)($row['status'] ?? 'node_mail_db_degraded')) : '',
                'message' => (string)($row['message'] ?? ''),
            ];
        } catch (\Throwable) {
            return ['pause_queue' => false, 'reason' => ''];
        }
    }

    public static function getPendingQueue(int $nodeId = 0): array
    {
        $standbyFilter = self::clusterNodesHasStandbyColumn()
            ? ' AND (n.standby IS NULL OR n.standby = false)'
            : '';

        if ($nodeId > 0) {
            return Database::fetchAll(
                "SELECT q.*, n.name AS node_name
                 FROM cluster_queue q
                 LEFT JOIN cluster_nodes n ON n.id = q.node_id
                 WHERE q.status = 'pending'
                   AND q.paused_reason IS NULL
                   AND q.node_id = :nid{$standbyFilter}
                 ORDER BY q.priority ASC, q.scheduled_at ASC",
                ['nid' => $nodeId]
            );
        }
        return Database::fetchAll(
            "SELECT q.*, n.name AS node_name
             FROM cluster_queue q
             LEFT JOIN cluster_nodes n ON n.id = q.node_id
             WHERE q.status = 'pending'
               AND q.paused_reason IS NULL{$standbyFilter}
             ORDER BY q.priority ASC, q.scheduled_at ASC"
        );
    }

    public static function pauseMailQueueForNode(int $nodeId, string $reason): int
    {
        $stmt = Database::query(
            "UPDATE cluster_queue
             SET paused_reason = :reason, paused_at = COALESCE(paused_at, NOW())
             WHERE node_id = :nid
               AND status = 'pending'
               AND action LIKE 'mail\\_%' ESCAPE '\\'
               AND paused_reason IS NULL",
            ['nid' => $nodeId, 'reason' => $reason]
        );
        return $stmt->rowCount();
    }

    public static function resumeMailQueueForNode(int $nodeId): int
    {
        $stmt = Database::query(
            "UPDATE cluster_queue
             SET paused_reason = NULL, paused_at = NULL
             WHERE node_id = :nid
               AND status = 'pending'
               AND action LIKE 'mail\\_%' ESCAPE '\\'
               AND paused_reason IS NOT NULL",
            ['nid' => $nodeId]
        );
        return $stmt->rowCount();
    }

    public static function getOldPausedMailQueueItems(int $hours = 24): array
    {
        return Database::fetchAll(
            "SELECT q.*, n.name AS node_name
             FROM cluster_queue q
             LEFT JOIN cluster_nodes n ON n.id = q.node_id
             WHERE q.status = 'pending'
               AND q.action LIKE 'mail\\_%' ESCAPE '\\'
               AND q.paused_reason IS NOT NULL
               AND q.paused_at < NOW() - make_interval(hours => :hours)
             ORDER BY q.paused_at ASC",
            ['hours' => $hours]
        );
    }

    public static function processQueue(): array
    {
        $pending = self::getPendingQueue();
        $results = [];

        foreach ($pending as $item) {
            $id = (int)$item['id'];
            $nodeId = (int)$item['node_id'];

            // Mark as processing
            Database::update('cluster_queue', [
                'status'     => 'processing',
                'started_at' => date('Y-m-d H:i:s'),
                'attempts'   => (int)$item['attempts'] + 1,
            ], 'id = :id', ['id' => $id]);

            $payload = json_decode($item['payload'] ?? '{}', true) ?: [];

            try {
                $response = self::callNode($nodeId, 'POST', 'api/cluster/action', [
                    'action'  => $item['action'],
                    'payload' => $payload,
                ]);

                if ($response['ok']) {
                    self::markCompleted($id);
                    $results[] = ['id' => $id, 'ok' => true, 'action' => $item['action']];
                } else {
                    $error = $response['error'] ?? 'Remote node returned error';
                    self::markFailed($id, $error);
                    $results[] = ['id' => $id, 'ok' => false, 'action' => $item['action'], 'error' => $error];
                }
            } catch (\Throwable $e) {
                self::markFailed($id, $e->getMessage());
                $results[] = ['id' => $id, 'ok' => false, 'action' => $item['action'], 'error' => $e->getMessage()];
            }
        }

        return $results;
    }

    public static function markCompleted(int $id): void
    {
        Database::update('cluster_queue', [
            'status'       => 'completed',
            'completed_at' => date('Y-m-d H:i:s'),
        ], 'id = :id', ['id' => $id]);
    }

    public static function markFailed(int $id, string $error): void
    {
        $item = Database::fetchOne('SELECT attempts, max_attempts FROM cluster_queue WHERE id = :id', ['id' => $id]);
        $status = 'failed';
        if ($item && (int)$item['attempts'] < (int)$item['max_attempts']) {
            $status = 'pending'; // Will be retried
        }

        Database::update('cluster_queue', [
            'status'        => $status,
            'error_message' => $error,
        ], 'id = :id', ['id' => $id]);
    }

    public static function retryItem(int $id): void
    {
        $item = Database::fetchOne('SELECT attempts, max_attempts FROM cluster_queue WHERE id = :id', ['id' => $id]);
        if (!$item) return;

        if ((int)$item['attempts'] < (int)$item['max_attempts']) {
            Database::update('cluster_queue', [
                'status'        => 'pending',
                'error_message' => null,
                'started_at'    => null,
                'completed_at'  => null,
            ], 'id = :id', ['id' => $id]);
        }
    }

    public static function cleanOldItems(int $daysOld = 30): int
    {
        $cutoff = date('Y-m-d H:i:s', strtotime("-{$daysOld} days"));
        return Database::delete(
            'cluster_queue',
            "status = 'completed' AND completed_at < :cutoff",
            ['cutoff' => $cutoff]
        );
    }

    public static function cleanFailedItems(): int
    {
        return Database::delete('cluster_queue', "status = 'failed'", []);
    }

    public static function retryQueueItem(int $id): bool
    {
        $item = Database::fetchOne(
            "SELECT id, status FROM cluster_queue WHERE id = :id",
            ['id' => $id]
        );
        if (!$item || $item['status'] !== 'failed') {
            return false;
        }
        Database::query(
            "UPDATE cluster_queue SET status = 'pending', attempts = 0, error_message = NULL, started_at = NULL, completed_at = NULL WHERE id = :id",
            ['id' => $id]
        );
        return true;
    }

    public static function retryAllFailed(): int
    {
        $stmt = Database::query(
            "UPDATE cluster_queue SET status = 'pending', attempts = 0, error_message = NULL, started_at = NULL, completed_at = NULL WHERE status = 'failed'"
        );
        return $stmt->rowCount();
    }

    public static function getQueueStats(): array
    {
        $rows = Database::fetchAll(
            "SELECT status, COUNT(*) AS cnt FROM cluster_queue GROUP BY status"
        );
        $stats = ['pending' => 0, 'processing' => 0, 'completed' => 0, 'failed' => 0];
        foreach ($rows as $r) {
            $stats[$r['status']] = (int)$r['cnt'];
        }
        return $stats;
    }

    public static function getRecentQueue(int $limit = 20): array
    {
        return Database::fetchAll(
            "SELECT q.*, n.name AS node_name FROM cluster_queue q LEFT JOIN cluster_nodes n ON n.id = q.node_id ORDER BY q.created_at DESC LIMIT :lim",
            ['lim' => $limit]
        );
    }

    // ═══════════════════════════════════════════════════════════
    // ─── Remote API Calls ────────────────────────────────────
    // ═══════════════════════════════════════════════════════════

    public static function callNode(int $nodeId, string $method, string $endpoint, array $data = []): array
    {
        $node = self::getNode($nodeId);
        if (!$node) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'Node not found'];
        }

        $token = ReplicationService::decryptPassword($node['auth_token']);
        $apiUrl = rtrim($node['api_url'], '/');

        $res = self::callNodeDirect($apiUrl, $token, $method, $endpoint, $data, 30, [
            'metadata' => $node['metadata'] ?? null,
            'node_id'  => (int)$node['id'],
        ]);
        // Un nodo registrado por un nombre que el relevo ha movido a ESTE servidor falla con un
        // error de TLS que no dice nada (se estaba llamando a sí mismo): se explica.
        if (empty($res['ok']) && !empty($res['error'])) {
            $res['error'] = ClusterGuardService::explainNodeError($apiUrl, (string)$res['error']);
        }
        return $res;
    }

    /**
     * En el MASTER, cada pocos minutos: si la copia de ficheros se usa en el cluster pero este
     * master no está emitiendo (lsyncd sin activar o parado), la pone en marcha hacia cada slave
     * que ya contesta. Al promover un nodo con el antiguo master caído no se pudo hacer (sin SSH
     * al otro lado) y nadie lo reintentaba al volver: Filemon y Obelix quedaron sin copiar ficheros
     * horas tras el relevo del 2026-10-18. adoptPeerAsFileSyncTarget es idempotente.
     */
    public static function ensureFileSyncTowardSlaves(): string
    {
        if (Settings::get('cluster_role', '') !== 'master' || is_file(FailoverSafetyService::FENCE_FLAG) || !ClusterGuardService::filesyncWanted()) {
            return '';
        }
        if (FileSyncService::getConfig()['sync_mode'] !== 'lsyncd' && Settings::get('filesync_enabled', '0') === '1') {
            return ''; // modo periódico: lo hace el worker de copia, no lsyncd
        }
        $running = trim((string)shell_exec('systemctl is-active lsyncd 2>/dev/null')) === 'active';
        if ($running && Settings::get('filesync_enabled', '0') === '1') {
            return '';
        }
        if (time() - (int)Settings::get('filesync_ensure_at', '0') < 600) {
            return '';
        }
        Settings::set('filesync_ensure_at', (string)time());
        $mine = ClusterGuardService::localIps();
        $done = [];
        foreach (self::getNodes() as $n) {
            $host = (string)(parse_url((string)($n['api_url'] ?? ''), PHP_URL_HOST) ?: '');
            if (($n['role'] ?? '') !== 'slave' || ($n['status'] ?? '') !== 'online' || !filter_var($host, FILTER_VALIDATE_IP) || in_array($host, $mine, true)) {
                continue;
            }
            try {
                $r = self::adoptPeerAsFileSyncTarget($host);
                $done[] = "{$n['name']}: " . (!empty($r['ok']) ? 'copia de ficheros en marcha' : ('no se pudo (' . ($r['error'] ?? '?') . ')'));
                if (empty($r['ok']) && time() - (int)Settings::get('filesync_ensure_alert_at', '0') >= 21600) {
                    Settings::set('filesync_ensure_alert_at', (string)time());
                    NotificationService::send('Copia de ficheros sin arrancar en ' . gethostname(),
                        "Este servidor manda pero no está copiando ficheros a «{$n['name']}»: " . ($r['error'] ?? 'error desconocido')
                        . "\n\nMientras tanto, los ficheros nuevos de las webs solo están aquí.", 'lsyncd');
                }
            } catch (\Throwable $e) {
                $done[] = "{$n['name']}: error " . $e->getMessage();
            }
        }
        if ($done) {
            LogService::log('cluster.guard', 'filesync-ensure', implode(' | ', $done));
        }
        return $done ? 'Copia de ficheros hacia los slaves: ' . implode(' | ', $done) : '';
    }

    /**
     * Pregunta a un nodo por otra dirección (la pública) cuando la VPN no va. Solo si se tiene guardada la CA de ESE nodo:
     * la conexión se verifica contra ella, así que el token nunca se manda a quien no sea él, y no se aprende ninguna nueva.
     */
    public static function callNodeVia(array $node, string $apiUrl, string $method, string $endpoint, array $data = [], int $timeout = 12): array
    {
        $meta = json_decode((string)($node['metadata'] ?? '{}'), true) ?: [];
        $ca = (string)($meta['tls_ca_file'] ?? '');
        if ($ca === '' || !is_file($ca) || !str_starts_with($apiUrl, 'https://')) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'sin certificado guardado de ese nodo: no se le pregunta por internet'];
        }
        return self::callNodeDirect($apiUrl, ReplicationService::decryptPassword((string)$node['auth_token']), $method, $endpoint, $data, $timeout,
            ['tls_ca_file' => $ca, 'no_bootstrap' => true]);
    }

    public static function callNodeDirect(
        string $apiUrl,
        string $token,
        string $method,
        string $endpoint,
        array $data = [],
        int $timeout = 30,
        array $tlsContext = []
    ): array
    {
        $url = rtrim($apiUrl, '/') . '/' . ltrim($endpoint, '/');
        $method = strtoupper($method);
        $payload = in_array($method, ['POST', 'PUT'], true) ? json_encode($data) : null;

        $request = self::executeNodeRequest($url, $token, $method, $payload, $timeout, $tlsContext);

        $error = (string)($request['error'] ?? '');
        if (($request['response'] === false || $error !== '')
            && empty($tlsContext['no_bootstrap'])
            && self::shouldAutoBootstrapTls($url, $tlsContext, $error)
        ) {
            $bootstrap = self::autoBootstrapTlsTrust($apiUrl, $token, $timeout, $tlsContext);
            if (!empty($bootstrap['ok']) && !empty($bootstrap['tls_context']) && is_array($bootstrap['tls_context'])) {
                $tlsContext = $bootstrap['tls_context'];
                $request = self::executeNodeRequest($url, $token, $method, $payload, $timeout, $tlsContext);
            }
        }

        $response = $request['response'];
        $httpCode = (int)($request['http_code'] ?? 0);
        $error = (string)($request['error'] ?? '');

        if ($response === false || $error !== '') {
            return ['ok' => false, 'status' => $httpCode, 'data' => null, 'error' => $error !== '' ? $error : 'Connection failed'];
        }

        $decoded = json_decode((string)$response, true);
        $ok = $httpCode >= 200 && $httpCode < 300;

        return [
            'ok'     => $ok,
            'status' => $httpCode,
            'data'   => $decoded,
            'error'  => $ok ? '' : ($decoded['error'] ?? $decoded['message'] ?? "HTTP {$httpCode}"),
        ];
    }

    private static function executeNodeRequest(
        string $url,
        string $token,
        string $method,
        ?string $payload,
        int $timeout,
        array $tlsContext
    ): array {
        $opts = [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $token,
                'Content-Type: application/json',
                'Accept: application/json',
            ],
        ];
        $opts = array_replace($opts, TlsClient::forUrl($url, $tlsContext));

        $ch = curl_init();
        curl_setopt_array($ch, $opts);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload ?? '{}');
        } elseif ($method === 'PUT') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload ?? '{}');
        } elseif ($method === 'DELETE') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
        }

        $response = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        return [
            'response'  => $response,
            'http_code' => $httpCode,
            'error'     => $error,
        ];
    }

    private static function shouldAutoBootstrapTls(string $url, array $tlsContext, string $error): bool
    {
        if (!preg_match('#^https://#i', $url)) {
            return false;
        }
        if ($error === '') {
            return false;
        }

        $caPath = self::contextValue($tlsContext, ['tls_ca_file', 'ca_file', 'tls_cafile']);
        $hasPin = self::contextValue($tlsContext, ['tls_pin', 'pin', 'tls_public_key_pin']) !== null;
        if ($hasPin) {
            return false;
        }

        $tlsErr = strtolower($error);
        $isCertError = str_contains($tlsErr, 'ssl certificate problem')
            || str_contains($tlsErr, 'unable to get local issuer certificate')
            || str_contains($tlsErr, 'self signed certificate')
            || str_contains($tlsErr, 'certificate verify failed');
        if (!$isCertError) {
            return false;
        }

        $host = strtolower((string)(parse_url($url, PHP_URL_HOST) ?? ''));
        if (!self::isPrivateOrLocalHost($host)) {
            return false;
        }

        // If CA is already configured manually, do not override.
        // Only allow automatic re-bootstrap for auto-managed node CA files.
        // (An auto-managed CA that exists but is UNREADABLE by this process —
        // e.g. written root:root 0640 by the cluster worker, so the PHP-FPM
        // panel user can't read it — still reaches the `return true` below and
        // gets re-bootstrapped; otherwise verification silently falls back to
        // the system bundle and the node shows "pending / 0 domains" forever.)
        if ($caPath !== null && !str_contains($caPath, '/storage/tls/node-')) {
            return false;
        }

        return true;
    }

    private static function autoBootstrapTlsTrust(string $apiUrl, string $token, int $timeout, array $tlsContext): array
    {
        $host = strtolower((string)(parse_url($apiUrl, PHP_URL_HOST) ?? ''));
        if ($host === '') {
            return ['ok' => false, 'error' => 'invalid_host'];
        }

        $caPem = '';
        $bootstrapMode = 'signed';
        $nonce = bin2hex(random_bytes(16));
        $bootstrapUrl = rtrim($apiUrl, '/') . '/api/cluster/action';
        $bootstrapPayload = json_encode([
            'action'  => 'tls-export-ca',
            'payload' => ['nonce' => $nonce],
        ]);
        $seedCaPem = self::extractCaFromPeerChain($apiUrl) ?? '';

        // Signed export using a TOFU seed CA: avoids sending auth token over TLS with verification disabled.
        if ($seedCaPem !== '') {
            $tmpCaPath = @tempnam(sys_get_temp_dir(), 'mdtls-');
            if (is_string($tmpCaPath) && $tmpCaPath !== '' && @file_put_contents($tmpCaPath, $seedCaPem) !== false) {
                @chmod($tmpCaPath, 0600);
                $req = self::executeNodeRequest(
                    $bootstrapUrl,
                    $token,
                    'POST',
                    $bootstrapPayload ?: '{}',
                    min($timeout, 15),
                    ['tls_ca_file' => $tmpCaPath]
                );
                @unlink($tmpCaPath);

                $raw = $req['response'] ?? false;
                $httpCode = (int)($req['http_code'] ?? 0);
                $curlError = (string)($req['error'] ?? '');

                if ($raw !== false && $curlError === '' && $httpCode >= 200 && $httpCode < 300) {
                    $decoded = json_decode((string)$raw, true);
                    if (is_array($decoded) && !empty($decoded['ok'])) {
                        $respNonce = (string)($decoded['nonce'] ?? '');
                        $signedCa = (string)($decoded['ca_pem'] ?? '');
                        $caSha = strtolower((string)($decoded['ca_sha256'] ?? ''));
                        $sig = strtolower((string)($decoded['sig'] ?? ''));

                        if ($respNonce === $nonce && $signedCa !== '' && $caSha !== '' && $sig !== '') {
                            $calcSha = strtolower(hash('sha256', $signedCa));
                            $expectedSig = strtolower(hash_hmac('sha256', $nonce . '|' . $caSha, $token));
                            if (hash_equals($calcSha, $caSha) && hash_equals($expectedSig, $sig)) {
                                $caPem = $signedCa;
                            }
                        }
                    }
                }
            } elseif (is_string($tmpCaPath) && $tmpCaPath !== '' && is_file($tmpCaPath)) {
                @unlink($tmpCaPath);
            }
        }

        // Backward-compatibility fallback for older nodes without tls-export-ca action.
        // TOFU over private network: extracts the CA issuer cert from the peer TLS chain.
        if ($caPem === '') {
            $bootstrapMode = 'peer-chain';
            $caPem = $seedCaPem !== '' ? $seedCaPem : (self::extractCaFromPeerChain($apiUrl) ?? '');
            if ($caPem === '') {
                return ['ok' => false, 'error' => 'bootstrap_unavailable'];
            }
        }

        $parsed = @openssl_x509_parse($caPem);
        if (!is_array($parsed)) {
            return ['ok' => false, 'error' => 'bootstrap_invalid_certificate'];
        }

        $caPath = self::storeNodeCaFile($host, $caPem);
        if ($caPath === null) {
            return ['ok' => false, 'error' => 'bootstrap_store_failed'];
        }

        $nodeId = (int)($tlsContext['node_id'] ?? 0);
        if ($nodeId > 0) {
            self::persistNodeTlsCaPath($nodeId, $caPath);
        }

        $meta = [];
        $rawMeta = $tlsContext['metadata'] ?? null;
        if (is_string($rawMeta)) {
            $tmp = json_decode($rawMeta, true);
            $meta = is_array($tmp) ? $tmp : [];
        } elseif (is_array($rawMeta)) {
            $meta = $rawMeta;
        }
        $meta['tls_ca_file'] = $caPath;
        $tlsContext['metadata'] = $meta;

        LogService::log('cluster.tls', 'auto-bootstrap', "CA remota autoconfigurada para {$host} ({$bootstrapMode})");

        return ['ok' => true, 'tls_context' => $tlsContext];
    }

    private static function extractCaFromPeerChain(string $apiUrl): ?string
    {
        $host = (string)(parse_url($apiUrl, PHP_URL_HOST) ?? '');
        $port = (int)(parse_url($apiUrl, PHP_URL_PORT) ?? 443);
        if ($host === '' || $port < 1 || $port > 65535) {
            return null;
        }

        $context = stream_context_create([
            'ssl' => [
                'capture_peer_cert' => true,
                'capture_peer_cert_chain' => true,
                'verify_peer' => false,
                'verify_peer_name' => false,
                'SNI_enabled' => true,
                'peer_name' => $host,
            ],
        ]);

        $errno = 0;
        $errstr = '';
        $client = @stream_socket_client(
            "ssl://{$host}:{$port}",
            $errno,
            $errstr,
            10,
            STREAM_CLIENT_CONNECT,
            $context
        );
        if ($client === false) {
            return null;
        }

        $params = stream_context_get_params($client);
        @fclose($client);

        $chain = $params['options']['ssl']['peer_certificate_chain'] ?? [];
        if (!is_array($chain) || empty($chain)) {
            $single = $params['options']['ssl']['peer_certificate'] ?? null;
            if ($single) {
                $chain = [$single];
            }
        }
        if (empty($chain)) {
            return null;
        }

        $candidate = end($chain);
        if (!$candidate) {
            return null;
        }

        $pem = '';
        if (!@openssl_x509_export($candidate, $pem) || trim($pem) === '') {
            return null;
        }

        $parsed = @openssl_x509_parse($pem);
        if (!is_array($parsed)) {
            return null;
        }
        return $pem;
    }

    private static function storeNodeCaFile(string $host, string $caPem): ?string
    {
        $baseDir = dirname(__DIR__, 2) . '/storage/tls';
        if (!is_dir($baseDir) && !@mkdir($baseDir, 0750, true) && !is_dir($baseDir)) {
            return null;
        }

        $safeHost = preg_replace('/[^a-z0-9_.-]/i', '_', $host);
        $path = $baseDir . '/node-' . $safeHost . '-root-ca.pem';
        $bytes = @file_put_contents($path, $caPem);
        if ($bytes === false || $bytes < 1) {
            return null;
        }
        @chmod($path, 0640);

        // The CA is written by whoever ran the bootstrap — often root (cluster
        // worker / cron). With 0640 root:root the PHP-FPM user that serves the
        // panel CANNOT read it, so every later TLS verification to that node
        // fails ("unable to get local issuer certificate") and the node shows as
        // "pending / 0 domains" in the UI even though replication works.
        // Align ownership with the panel directory's owner so both root and the
        // web user can read it.
        $ownerUid = @fileowner($baseDir);
        $ownerGid = @filegroup($baseDir);
        if ($ownerUid !== false && @fileowner($path) !== $ownerUid) {
            @chown($path, $ownerUid);
        }
        if ($ownerGid !== false && @filegroup($path) !== $ownerGid) {
            @chgrp($path, $ownerGid);
        }
        return $path;
    }

    private static function persistNodeTlsCaPath(int $nodeId, string $caPath): void
    {
        try {
            $node = self::getNode($nodeId);
            if (!$node) {
                return;
            }
            $meta = json_decode($node['metadata'] ?? '{}', true);
            $meta = is_array($meta) ? $meta : [];
            $meta['tls_ca_file'] = $caPath;
            Database::update('cluster_nodes', [
                'metadata' => json_encode($meta, JSON_UNESCAPED_SLASHES),
                'updated_at' => date('Y-m-d H:i:s'),
            ], 'id = :id', ['id' => $nodeId]);
        } catch (\Throwable) {
            // Best effort only.
        }
    }

    private static function contextValue(array $context, array $keys): ?string
    {
        foreach ($keys as $k) {
            if (isset($context[$k]) && trim((string)$context[$k]) !== '') {
                return trim((string)$context[$k]);
            }
        }

        $meta = $context['metadata'] ?? null;
        if (is_string($meta)) {
            $decoded = json_decode($meta, true);
            $meta = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($meta)) {
            $meta = [];
        }

        foreach ($keys as $k) {
            if (isset($meta[$k]) && trim((string)$meta[$k]) !== '') {
                return trim((string)$meta[$k]);
            }
        }
        return null;
    }

    private static function isPrivateOrLocalHost(string $host): bool
    {
        if ($host === 'localhost') {
            return true;
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
                return str_starts_with(strtolower($host), 'fc')
                    || str_starts_with(strtolower($host), 'fd')
                    || $host === '::1';
            }
            return false;
        }

        if (str_starts_with($host, '10.') || str_starts_with($host, '127.') || str_starts_with($host, '192.168.')) {
            return true;
        }
        if (preg_match('/^172\.(1[6-9]|2[0-9]|3[0-1])\./', $host)) {
            return true;
        }
        return false;
    }

    private static function extractCertCn(mixed $dn): string
    {
        if (!is_array($dn)) {
            return '';
        }
        $cn = $dn['CN'] ?? '';
        if (is_array($cn)) {
            $cn = $cn[0] ?? '';
        }
        return trim((string)$cn);
    }

    // ═══════════════════════════════════════════════════════════
    // ─── Heartbeat ───────────────────────────────────────────
    // ═══════════════════════════════════════════════════════════

    public static function sendHeartbeat(int $nodeId): array
    {
        $node = self::getNode($nodeId);
        $isStandby = !empty($node['standby']) ? '1' : '0';

        // Build DB associations hash to send with heartbeat (master only)
        $clusterRole = \MuseDockPanel\Settings::get('cluster_role', 'standalone');
        $dbHash = '';
        if ($clusterRole === 'master') {
            $dbHash = self::computeDbAssociationsHash();
        }
        $queryParams = "standby={$isStandby}";
        if ($dbHash) {
            $queryParams .= "&db_hash={$dbHash}";
        }

        $result = self::callNode($nodeId, 'GET', "api/cluster/heartbeat?{$queryParams}");

        if ($result['ok']) {
            $remoteData = $result['data'] ?? [];

            // Merge heartbeat info into metadata (preserve existing fields like alerts_muted/tls_*).
            // Re-read current row because callNodeDirect may have updated metadata (e.g. TLS bootstrap).
            $currentNode = self::getNode($nodeId) ?: $node;
            $existingMeta = json_decode($currentNode['metadata'] ?? '{}', true) ?: [];
            if (array_key_exists('repl_role', $remoteData) && (string)$remoteData['repl_role'] !== '') {
                $existingMeta['repl_role'] = $remoteData['repl_role'];
            }
            if (array_key_exists('pg_replication', $remoteData)) {
                $existingMeta['pg_replication'] = $remoteData['pg_replication'];
            }
            if (array_key_exists('mysql_replication', $remoteData)) {
                $existingMeta['mysql_replication'] = $remoteData['mysql_replication'];
            }
            if (array_key_exists('pg_5432_status', $remoteData)) {
                $existingMeta['pg_5432_status'] = $remoteData['pg_5432_status'];
            }
            if (array_key_exists('mysql_status', $remoteData)) {
                $existingMeta['mysql_status'] = $remoteData['mysql_status'];
            }
            if (array_key_exists('hosting_count', $remoteData)) {
                $existingMeta['hosting_count'] = (int)$remoteData['hosting_count'];
            }
            if (!empty($remoteData['panel_version'])) {
                $existingMeta['panel_version'] = (string)$remoteData['panel_version'];
            }
            if (array_key_exists('mail_replica', $remoteData)) {
                $existingMeta['mail_replica'] = (string)$remoteData['mail_replica'];
            }

            Database::update('cluster_nodes', [
                'status'       => 'online',
                'last_seen_at' => date('Y-m-d H:i:s'),
                'role'         => $remoteData['role'] ?? 'unknown',
                'metadata'     => json_encode($existingMeta),
                'updated_at'   => date('Y-m-d H:i:s'),
            ], 'id = :id', ['id' => $nodeId]);

            // If slave reported db_hash mismatch, push full DB associations — como
            // mucho una vez cada 30 min por nodo. Si el slave no tiene los hostings
            // (p. ej. clonado por debajo del panel), cada latido encolaba de nuevo una
            // operación por hosting que fallaba ("not found on slave") y la cola se
            // llenaba de fallidas cada minuto.
            if (!empty($remoteData['db_hash_mismatch'])) {
                $throttleKey = "cluster_dbpush_last_{$nodeId}";
                if (time() - (int)\MuseDockPanel\Settings::get($throttleKey, '0') >= 1800) {
                    \MuseDockPanel\Settings::set($throttleKey, (string)time());
                    self::pushDbAssociationsToNode($nodeId);
                }
            }
        } else {
            Database::update('cluster_nodes', [
                'status'     => 'offline',
                'updated_at' => date('Y-m-d H:i:s'),
            ], 'id = :id', ['id' => $nodeId]);
        }

        return $result;
    }

    /**
     * Compute a hash of all DB associations (hosting_databases) for comparison.
     * Returns a short md5 hash of the sorted db_name→domain mapping.
     */
    /**
     * "Sincronizar Todo" hacia un nodo: encola create_hosting (que en el slave
     * crea o ADOPTA el hosting), sus alias/redirects y sus registros de BD, más los
     * redirects standalone. No borra nada en el nodo. Las operaciones fallidas
     * antiguas de ese nodo se marcan canceladas (esta sincronización las sustituye).
     * La usan el botón del panel y la herramienta MCP cluster_sync_hostings.
     *
     * @return array{hostings:int, redirects:int}
     */
    public static function enqueueFullHostingSync(int $nodeId, ?string $onlyDomain = null): array
    {
        $accounts = Database::fetchAll("SELECT * FROM hosting_accounts WHERE status != 'deleted' ORDER BY id");
        if ($onlyDomain !== null) {
            $accounts = array_values(array_filter($accounts, static fn($a) => strcasecmp((string)$a['domain'], $onlyDomain) === 0));
        }
        $count = 0;

        foreach ($accounts as $acc) {
            // Get password hash from system for exact replication
            $passwordHash = SystemService::getPasswordHash($acc['username']);

            self::enqueue($nodeId, 'sync-hosting', [
                'hosting_action' => 'create_hosting',
                'hosting_data' => [
                    'username' => $acc['username'],
                    'domain' => $acc['domain'],
                    'home_dir' => $acc['home_dir'],
                    'document_root' => $acc['document_root'],
                    'php_version' => $acc['php_version'] ?? '8.3',
                    'password' => '',
                    'password_hash' => $passwordHash,
                    'shell' => $acc['shell'] ?? '/usr/sbin/nologin',
                    'system_uid' => $acc['system_uid'] ?? null,
                    'caddy_route_id' => $acc['caddy_route_id'] ?? null,
                    // Si el master sirve DE VERDAD el dominio ahora mismo (caddy_route_id
                    // puede ser un dato viejo: p. ej. un hosting con el pool desactivado
                    // cuya ruta ya no existe). El slave que adopta solo crea ruta si true.
                    'caddy_served' => self::caddyServesHost((string)$acc['domain']),
                    'customer_id' => $acc['customer_id'] ?? null,
                    'disk_quota_mb' => $acc['disk_quota_mb'] ?? 1024,
                    'description' => $acc['description'] ?? '',
                ],
            ], 5);

            // Also sync domain aliases & redirects for this account
            $aliases = DomainAliasService::exportForSync((int)$acc['id']);
            if (!empty($aliases)) {
                self::enqueue($nodeId, 'sync-hosting', [
                    'hosting_action' => 'sync_domain_aliases',
                    'hosting_data' => [
                        'main_domain' => $acc['domain'],
                        'aliases'     => $aliases,
                        'username'    => $acc['username'],
                        'document_root' => $acc['document_root'],
                        'php_version' => $acc['php_version'] ?? '8.3',
                        'caddy_served' => self::caddyServesHost((string)$acc['domain']),
                    ],
                ], 6); // Lower priority than create_hosting (5) — runs after
            }

            // Y sus subdominios (api., portal.…): antes no se enviaban y la copia se
            // quedaba sin ellos (sin ruta ni certificado al tomar el mando).
            $subdomains = SubdomainService::exportForSync((int)$acc['id']);
            if (!empty($subdomains)) {
                self::enqueue($nodeId, 'sync-hosting', [
                    'hosting_action' => 'sync_subdomains',
                    'hosting_data' => [
                        'main_domain' => $acc['domain'],
                        'subdomains'  => $subdomains,
                    ],
                ], 6);
            }

            // Also sync database registrations for this account
            $databases = Database::fetchAll(
                "SELECT db_name, db_user, db_type, created_at FROM hosting_databases WHERE account_id = :aid",
                ['aid' => (int)$acc['id']]
            );
            if (!empty($databases)) {
                self::enqueue($nodeId, 'sync-hosting', [
                    'hosting_action' => 'sync_databases',
                    'hosting_data' => [
                        'main_domain' => $acc['domain'],
                        'databases'   => $databases,
                    ],
                ], 7); // After aliases (6), after create_hosting (5)
            }

            $count++;
        }

        $sr = 0;
        if ($onlyDomain === null) {
            // Standalone redirects (domain → URL, NO hosting account). These are NOT
            // covered by the per-hosting loop above (they have hosting_account_id =
            // NULL), so before this they never reached a slave. Enqueue each one.
            $standalone = Database::fetchAll(
                "SELECT domain, target_url, redirect_code, preserve_path, customer_id
                 FROM hosting_domain_aliases WHERE hosting_account_id IS NULL AND type = 'redirect'"
            );
            foreach ($standalone as $red) {
                self::enqueue($nodeId, 'sync-hosting', [
                    'hosting_action' => 'sync_standalone_redirect',
                    'hosting_data'   => [
                        'domain'        => $red['domain'],
                        'target_url'    => $red['target_url'],
                        'redirect_code' => (int)($red['redirect_code'] ?? 301),
                        'preserve_path' => in_array((string)($red['preserve_path'] ?? 't'), ['t','1','true'], true),
                        'customer_id'   => $red['customer_id'] ?? null,
                    ],
                ], 6);
                $sr++;
            }

            // Supersede stale DEAD queue items for this node: a fresh full sync
            // re-provisions everything, so old exhausted-retry 'failed' rows no longer
            // reflect reality. Mark them cancelled so the dashboard drift banner
            // clears once this sync completes (instead of showing ancient failures).
            try {
                Database::query(
                    "UPDATE cluster_queue SET status = 'cancelled'
                     WHERE node_id = :nid AND status = 'failed' AND attempts >= max_attempts",
                    ['nid' => $nodeId]
                );
            } catch (\Throwable) {}
        }

        return ['hostings' => $count, 'redirects' => $sr];
    }

    /** ¿Existe en Caddy una ruta con ese @id? */
    private static function caddyRouteIdExists(string $routeId): bool
    {
        if (!preg_match('/^[A-Za-z0-9._-]+$/', $routeId)) {
            return false;
        }
        $ctx = stream_context_create(['http' => ['timeout' => 4, 'ignore_errors' => true]]);
        $body = @file_get_contents('http://localhost:2019/id/' . $routeId, false, $ctx);
        $code = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                $code = (int)$m[1];
            }
        }
        return $code >= 200 && $code < 300 && trim((string)$body) !== '' && trim((string)$body) !== 'null';
    }

    /** ¿Algún servidor HTTP de Caddy de este nodo ya tiene una ruta para $host? */
    private static function caddyServesHost(string $host): bool
    {
        $host = strtolower($host);
        $ctx = stream_context_create(['http' => ['timeout' => 4]]);
        $servers = json_decode((string)@file_get_contents('http://localhost:2019/config/apps/http/servers', false, $ctx), true);
        foreach (is_array($servers) ? $servers : [] as $srv) {
            foreach (($srv['routes'] ?? []) as $route) {
                foreach (($route['match'] ?? []) as $m) {
                    if (in_array($host, array_map('strtolower', (array)($m['host'] ?? [])), true)) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    public static function computeDbAssociationsHash(): string
    {
        $rows = Database::fetchAll(
            "SELECT d.db_name, d.db_user, d.db_type, a.domain
             FROM hosting_databases d
             JOIN hosting_accounts a ON a.id = d.account_id
             WHERE a.status != 'deleted'
             ORDER BY d.db_name"
        );
        return md5(json_encode($rows));
    }

    /**
     * Push full DB associations to a slave node via the queue.
     * Groups by hosting account to send one sync_databases per account.
     */
    private static function pushDbAssociationsToNode(int $nodeId): void
    {
        $accounts = Database::fetchAll(
            "SELECT id, domain FROM hosting_accounts WHERE status != 'deleted'"
        );

        foreach ($accounts as $acc) {
            $databases = Database::fetchAll(
                "SELECT db_name, db_user, db_type, created_at FROM hosting_databases WHERE account_id = :aid",
                ['aid' => (int)$acc['id']]
            );

            // Always send — even empty list means "no databases for this account"
            // so the slave can remove stale entries
            self::enqueue($nodeId, 'sync-hosting', [
                'hosting_action' => 'sync_databases',
                'hosting_data' => [
                    'main_domain' => $acc['domain'],
                    'databases'   => $databases,
                ],
            ], 8); // Low priority — background reconciliation
        }

        LogService::log('cluster.sync', 'heartbeat', "DB associations push triggered for node #{$nodeId} (hash mismatch)");
    }

    public static function checkAllNodes(): array
    {
        $nodes = self::getNodes();
        $summary = [];

        foreach ($nodes as $node) {
            // Always send heartbeat — even to standby nodes (carries standby flag)
            $result = self::sendHeartbeat((int)$node['id']);
            $status = !empty($node['standby']) ? 'standby' : ($result['ok'] ? 'online' : 'offline');
            $summary[] = [
                'id'     => $node['id'],
                'name'   => $node['name'],
                'ok'     => $result['ok'],
                'status' => $status,
                'error'  => $result['error'] ?? '',
            ];
        }

        return $summary;
    }

    public static function isNodeReachable(int $nodeId): bool
    {
        $node = self::getNode($nodeId);
        if (!$node || empty($node['last_seen_at'])) {
            return false;
        }

        $lastSeen = strtotime($node['last_seen_at']);
        return (time() - $lastSeen) < 300; // 5 minutes
    }

    public static function getUnreachableNodes(int $timeoutMinutes = 5): array
    {
        $cutoff = date('Y-m-d H:i:s', strtotime("-{$timeoutMinutes} minutes"));
        return Database::fetchAll(
            "SELECT * FROM cluster_nodes WHERE last_seen_at IS NULL OR last_seen_at < :cutoff ORDER BY name",
            ['cutoff' => $cutoff]
        );
    }

    // ═══════════════════════════════════════════════════════════
    // ─── Hosting Sync ────────────────────────────────────────
    // ═══════════════════════════════════════════════════════════

    public static function syncHostingToNode(int $nodeId, string $action, array $hostingData): array
    {
        return self::callNode($nodeId, 'POST', 'api/cluster/action', [
            'action'  => 'sync-hosting',
            'payload' => [
                'hosting_action' => $action,
                'hosting_data'   => $hostingData,
            ],
        ]);
    }

    public static function handleSyncAction(string $action, array $payload): array
    {
        $hostingAction = $payload['hosting_action'] ?? $action;
        $hostingData = $payload['hosting_data'] ?? $payload;

        try {
            switch ($hostingAction) {
                case 'create_hosting':
                    $domain = $hostingData['domain'] ?? '';
                    $username = $hostingData['username'] ?? '';
                    $homeDir = $hostingData['home_dir'] ?? '/var/www/vhosts/' . $domain;
                    $documentRoot = $hostingData['document_root'] ?? $homeDir . '/httpdocs';
                    $phpVersion = $hostingData['php_version'] ?? '8.3';
                    $password = $hostingData['password'] ?? '';
                    $shell = $hostingData['shell'] ?? '/usr/sbin/nologin';

                    // Check if already exists in DB
                    $existing = Database::fetchOne(
                        "SELECT id, system_uid FROM hosting_accounts WHERE domain = :d OR username = :u",
                        ['d' => $domain, 'u' => $username]
                    );
                    if ($existing) {
                        // Hosting exists — repair system user if needed
                        $expectedUid = isset($hostingData['system_uid']) ? (int)$hostingData['system_uid'] : null;
                        $passwordHash = $hostingData['password_hash'] ?? '';
                        $repairs = SystemService::repairSystemUser($username, $expectedUid, $shell, $passwordHash);

                        // Update DB record — sync all fields from master
                        $updateFields = ['shell' => $shell];
                        if ($expectedUid && $expectedUid > 0) {
                            $updateFields['system_uid'] = $expectedUid;
                        }
                        // Sync caddy_route_id from master
                        if (!empty($hostingData['caddy_route_id'])) {
                            $updateFields['caddy_route_id'] = $hostingData['caddy_route_id'];
                        }
                        // Sync quota
                        if (isset($hostingData['disk_quota_mb'])) {
                            $updateFields['disk_quota_mb'] = (int)$hostingData['disk_quota_mb'];
                        }
                        // Sync PHP version
                        if (!empty($hostingData['php_version'])) {
                            $updateFields['php_version'] = $hostingData['php_version'];
                        }
                        // Recalculate disk usage on this server
                        if ($homeDir && is_dir($homeDir)) {
                            $duOutput = trim((string)shell_exec(sprintf('/opt/musedock-panel/bin/du-throttled -sm %s 2>/dev/null | cut -f1', escapeshellarg($homeDir))));
                            if (is_numeric($duOutput)) {
                                $updateFields['disk_used_mb'] = (int)$duOutput;
                            }
                        }
                        Database::update('hosting_accounts', $updateFields, 'id = :id', ['id' => (int)$existing['id']]);

                        $repairMsg = implode(', ', $repairs);
                        LogService::log('cluster.sync', $domain, "Hosting exists, repaired: {$repairMsg}");
                        return ['ok' => true, 'message' => "Hosting {$domain} exists — repaired: {$repairMsg}"];
                    }

                    // Force same UID as master for consistency
                    $forceUid = isset($hostingData['system_uid']) ? (int)$hostingData['system_uid'] : null;

                    // ADOPTAR en vez de crear: si el slave ya tiene el usuario del
                    // sistema (con el MISMO uid que el master) y su carpeta —p. ej. un
                    // slave clonado por debajo del panel con rsync—, solo se registra
                    // el hosting en la BD del panel. createAccount() crearía un pool de
                    // PHP propio, añadiría una ruta de Caddy duplicando la que ya sirve
                    // el dominio y haría chown -R de toda la carpeta.
                    $existingUid = trim((string)shell_exec(sprintf('id -u %s 2>/dev/null', escapeshellarg($username))));
                    $adopt = $username !== '' && ctype_digit($existingUid) && is_dir($homeDir)
                        && ($forceUid === null || (int)$existingUid === $forceUid);
                    if ($adopt) {
                        $result = ['success' => true, 'uid' => (int)$existingUid, 'caddy_route_id' => $hostingData['caddy_route_id'] ?? null];
                        $served = self::caddyServesHost($domain);
                        // ¿Lo sirve el master? caddy_served (masters ≥ 1.0.237) es el dato
                        // real; en masters anteriores se usa caddy_route_id como aproximación.
                        $masterServes = array_key_exists('caddy_served', $hostingData)
                            ? !empty($hostingData['caddy_served'])
                            : !empty($hostingData['caddy_route_id']);
                        if (!$served && $masterServes) {
                            // El master lo sirve y aquí nadie lo sirve: se añade su ruta.
                            $result['caddy_route_id'] = SystemService::addCaddyRoute($domain, $documentRoot, $username, $phpVersion) ?: null;
                        }
                        LogService::log('cluster.sync', $domain, "Hosting adoptado: usuario {$username} (uid {$existingUid}) y {$homeDir} ya existían; solo se registra en el panel"
                            . ($served ? ' (Caddy ya servía el dominio)' : ($masterServes ? ' (se añade su ruta de Caddy)' : ' (sin ruta de Caddy, como en el master)')));
                    } else {
                        // Create system account (user, dirs, PHP-FPM, Caddy)
                        $result = SystemService::createAccount($username, $domain, $homeDir, $documentRoot, $phpVersion, $password, $shell, $forceUid);
                    }

                    if (!($result['success'] ?? false)) {
                        return ['ok' => false, 'message' => $result['error'] ?? 'System account creation failed'];
                    }

                    // Apply password hash from master (exact copy, not plaintext)
                    $passwordHash = $hostingData['password_hash'] ?? '';
                    if ($passwordHash) {
                        SystemService::setPasswordHash($username, $passwordHash);
                    }

                    // customer_id comes from the master's customers table, which
                    // is NOT replicated to slaves. Inserting it blindly hits
                    //   hosting_accounts_customer_id_fkey: Key (customer_id)=(N)
                    //   is not present in table "customers"
                    // and the whole hosting creation fails — which then cascades
                    // into "hosting not found on slave" for all its database syncs.
                    // The customer link is organizational metadata, not needed for
                    // the slave to serve the site, so drop it to NULL when the
                    // customer does not exist locally.
                    $customerId = $hostingData['customer_id'] ?? null;
                    if ($customerId !== null) {
                        $exists = Database::fetchOne(
                            'SELECT id FROM customers WHERE id = :id',
                            ['id' => $customerId]
                        );
                        if (!$exists) {
                            LogService::log('cluster.sync', 'customer-missing',
                                "Hosting {$domain}: customer_id={$customerId} no existe en el slave; se guarda sin cliente asociado");
                            $customerId = null;
                        }
                    }

                    // Insert into hosting_accounts DB
                    $fpmSocket = "unix//run/php/php{$phpVersion}-fpm-{$username}.sock";
                    $accountId = Database::insert('hosting_accounts', [
                        'customer_id'    => $customerId,
                        'domain'         => $domain,
                        'username'       => $username,
                        'system_uid'     => $result['uid'] ?? null,
                        'home_dir'       => $homeDir,
                        'document_root'  => $documentRoot,
                        'php_version'    => $phpVersion,
                        'fpm_socket'     => $fpmSocket,
                        'disk_quota_mb'  => $hostingData['disk_quota_mb'] ?? 1024,
                        'caddy_route_id' => $result['caddy_route_id'] ?? null,
                        'description'    => $hostingData['description'] ?? 'Synced from master',
                        'shell'          => $shell,
                    ]);

                    // Insert primary domain
                    Database::insert('hosting_domains', [
                        'account_id' => $accountId,
                        'domain'     => $domain,
                        'is_primary' => true,
                    ]);

                    LogService::log('cluster.sync', $domain, "Hosting synced from master: {$username}@{$domain}");

                    return ['ok' => true, 'message' => "Account {$domain} created and registered"];

                case 'update_hosting':
                    if (!empty($hostingData['id'])) {
                        $updateFields = array_intersect_key($hostingData, array_flip(['domain', 'username', 'status', 'php_version']));
                        $updateFields['updated_at'] = date('Y-m-d H:i:s');
                        Database::update('hosting_accounts', $updateFields, 'id = :id', ['id' => (int)$hostingData['id']]);
                    }
                    return ['ok' => true, 'message' => 'Hosting updated'];

                case 'update_hosting_full':
                    $domain = $hostingData['domain'] ?? '';
                    $username = $hostingData['username'] ?? '';
                    if (empty($domain)) {
                        return ['ok' => false, 'message' => 'Domain required for update_hosting_full'];
                    }

                    $existing = Database::fetchOne(
                        "SELECT * FROM hosting_accounts WHERE domain = :d",
                        ['d' => $domain]
                    );
                    if (!$existing) {
                        return ['ok' => false, 'message' => "Hosting {$domain} not found on slave"];
                    }

                    $updateFields = ['updated_at' => date('Y-m-d H:i:s')];
                    $changes = [];

                    // Sync document_root
                    $newDocRoot = $hostingData['document_root'] ?? '';
                    if (!empty($newDocRoot) && $newDocRoot !== $existing['document_root']) {
                        // Create directory if needed
                        if (!is_dir($newDocRoot)) {
                            @mkdir($newDocRoot, 0755, true);
                            @chown($newDocRoot, $existing['username']);
                        }
                        // Update Caddy route
                        $phpVer = $hostingData['php_version'] ?? $existing['php_version'];
                        SystemService::updateCaddyDocumentRoot($domain, $newDocRoot, $existing['username'], $phpVer);
                        $updateFields['document_root'] = $newDocRoot;
                        $changes[] = "document_root: {$existing['document_root']} -> {$newDocRoot}";
                    }

                    // Sync PHP version
                    if (!empty($hostingData['php_version']) && $hostingData['php_version'] !== $existing['php_version']) {
                        $updateFields['php_version'] = $hostingData['php_version'];
                        $changes[] = "php: {$existing['php_version']} -> {$hostingData['php_version']}";
                    }

                    // Sync shell
                    if (!empty($hostingData['shell']) && $hostingData['shell'] !== $existing['shell']) {
                        shell_exec(sprintf('usermod -s %s %s 2>&1', escapeshellarg($hostingData['shell']), escapeshellarg($existing['username'])));
                        $updateFields['shell'] = $hostingData['shell'];
                        $changes[] = "shell: {$hostingData['shell']}";
                    }

                    // Sync disk quota
                    if (isset($hostingData['disk_quota_mb'])) {
                        $updateFields['disk_quota_mb'] = (int)$hostingData['disk_quota_mb'];
                    }

                    // Sync description
                    if (isset($hostingData['description'])) {
                        $updateFields['description'] = $hostingData['description'];
                    }

                    Database::update('hosting_accounts', $updateFields, 'id = :id', ['id' => (int)$existing['id']]);

                    $changeMsg = !empty($changes) ? implode(', ', $changes) : 'metadata only';
                    LogService::log('cluster.sync', $domain, "Hosting updated from master: {$changeMsg}");
                    return ['ok' => true, 'message' => "Hosting {$domain} updated: {$changeMsg}"];

                case 'wp_harden':
                    // Blindar WordPress: nivel y xmlrpc del master → reglas de Caddy de este nodo.
                    // El código cerrado (strict) llega con los ficheros (lsyncd), no se toca aquí.
                    $acc = Database::fetchOne('SELECT * FROM hosting_accounts WHERE domain = :d', ['d' => (string)($hostingData['domain'] ?? '')]);
                    if (!$acc) {
                        return ['ok' => false, 'message' => 'Hosting not found on this node'];
                    }
                    $x = $hostingData['wp_allow_xmlrpc'] ?? 'keep';
                    $r = \MuseDockPanel\Services\WordPressHardenService::setLevel($acc, (string)($hostingData['wp_harden'] ?? 'standard'),
                        $x === 'keep' ? 'keep' : ($x === null ? null : in_array($x, [true, 'true', 't', '1', 1], true)), false);
                    return ['ok' => !empty($r['ok']), 'message' => 'wp_harden ' . ($r['level'] ?? '?') . (empty($r['ok']) ? ': ' . json_encode($r['roots'] ?? []) : '')];

                case 'suspend_hosting':
                    $username = $hostingData['username'] ?? '';
                    if (!$username) return ['ok' => false, 'message' => 'Username required'];
                    // BUG FIX: suspendAccount needs (username, fpmSocket, domain,
                    // phpVersion) and returns void (throws on error). The old code
                    // passed only $username and read $result['success'] — it failed
                    // with "Too few arguments" and always reported failure. Resolve
                    // the socket/params from THIS node's local hosting record.
                    $acc = Database::fetchOne("SELECT * FROM hosting_accounts WHERE username = :u", ['u' => $username]);
                    if (!$acc) return ['ok' => false, 'message' => "Hosting {$username} not found on slave"];
                    $php = $acc['php_version'] ?? ($hostingData['php_version'] ?? '8.3');
                    $sock = $acc['fpm_socket'] ?? "unix//run/php/php{$php}-fpm-{$username}.sock";
                    // «Quitar de Caddy» elegido en el master: la réplica también quita la ruta (si no, quedaría una
                    // página de mantenimiento que taparía a quien sirva ese dominio después, p. ej. el CMS)
                    $removeCaddy = self::wantsCaddyRemoval($hostingData);
                    try {
                        SystemService::suspendAccount($username, $sock, $acc['domain'] ?? ($hostingData['domain'] ?? ''), $php, $removeCaddy);
                        // Sin apuntarlo aquí, al tomar el mando esta réplica la volvía a encender.
                        Database::update('hosting_accounts', ['status' => 'suspended', 'updated_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $acc['id']]);
                        return ['ok' => true, 'message' => "Hosting {$username} suspended" . ($removeCaddy ? ' (ruta de Caddy quitada)' : '')];
                    } catch (\Throwable $e) {
                        return ['ok' => false, 'message' => 'suspend failed: ' . $e->getMessage()];
                    }

                case 'activate_hosting':
                    $username = $hostingData['username'] ?? '';
                    if (!$username) return ['ok' => false, 'message' => 'Username required'];
                    $acc = Database::fetchOne("SELECT * FROM hosting_accounts WHERE username = :u", ['u' => $username]);
                    if (!$acc) return ['ok' => false, 'message' => "Hosting {$username} not found on slave"];
                    $php = $acc['php_version'] ?? ($hostingData['php_version'] ?? '8.3');
                    $sock = $acc['fpm_socket'] ?? "unix//run/php/php{$php}-fpm-{$username}.sock";
                    try {
                        SystemService::activateAccount($username, $sock, $acc['domain'] ?? '', $acc['document_root'] ?? '', $php);
                        Database::update('hosting_accounts', ['status' => 'active', 'updated_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $acc['id']]);
                        return ['ok' => true, 'message' => "Hosting {$username} activated"];
                    } catch (\Throwable $e) {
                        return ['ok' => false, 'message' => 'activate failed: ' . $e->getMessage()];
                    }

                case 'delete_hosting':
                    $username = $hostingData['username'] ?? '';
                    $domain = $hostingData['domain'] ?? '';
                    $homeDir = $hostingData['home_dir'] ?? '';
                    $deleteFiles = !empty($hostingData['delete_files']);
                    $deleteDatabases = !empty($hostingData['delete_databases']);
                    $deleteMail = !empty($hostingData['delete_mail']);

                    if (!$username) {
                        return ['ok' => false, 'message' => 'Username required'];
                    }

                    // Get account info from local DB
                    $acc = null;
                    if ($domain) {
                        $acc = Database::fetchOne("SELECT * FROM hosting_accounts WHERE domain = :d", ['d' => $domain]);
                    }

                    // Clean up redirect routes
                    if ($acc) {
                        $redirects = DomainAliasService::getRedirects((int)$acc['id']);
                        foreach ($redirects as $r) {
                            SystemService::removeCaddyRedirectRoute($r['domain']);
                        }

                        // Delete subdomains (Caddy routes) — graceful if table doesn't exist yet
                        try {
                            $subdomains = SubdomainService::getAll((int)$acc['id']);
                            foreach ($subdomains as $sub) {
                                SubdomainService::delete((int)$sub['id'], $deleteFiles);
                            }
                        } catch (\Exception $e) {
                            // hosting_subdomains table may not exist on this node yet
                        }
                    }

                    // Delete databases on slave
                    if ($deleteDatabases && $acc) {
                        $dbs = Database::fetchAll("SELECT * FROM hosting_databases WHERE account_id = :id", ['id' => $acc['id']]);
                        foreach ($dbs as $db) {
                            $dbType = $db['db_type'] ?? 'mysql';
                            if ($dbType === 'pgsql') {
                                shell_exec(sprintf('sudo -u postgres psql -c %s 2>&1', escapeshellarg("DROP DATABASE IF EXISTS \"{$db['db_name']}\" WITH (FORCE);")));
                                shell_exec(sprintf('sudo -u postgres psql -c %s 2>&1', escapeshellarg("DROP USER IF EXISTS \"{$db['db_user']}\";")));
                            } else {
                                $mysqlCmd = 'mysql';
                                if (file_exists('/etc/mysql/debian.cnf')) {
                                    $mysqlCmd = 'mysql --defaults-file=/etc/mysql/debian.cnf';
                                }
                                $sql = "DROP DATABASE IF EXISTS `{$db['db_name']}`; DROP USER IF EXISTS '{$db['db_user']}'@'localhost'; FLUSH PRIVILEGES;";
                                shell_exec(sprintf('%s -e %s 2>&1', $mysqlCmd, escapeshellarg($sql)));
                            }
                        }
                    }

                    // Delete mail domain on slave
                    if ($deleteMail && $domain) {
                        $mailDomain = Database::fetchOne("SELECT id FROM mail_domains WHERE domain = :d", ['d' => $domain]);
                        if ($mailDomain) {
                            MailService::deleteDomain((int)$mailDomain['id']);
                        }
                    }

                    // Delete system account (user, FPM, Caddy route)
                    SystemService::deleteAccount($username, $domain, $homeDir ?: "/var/www/vhosts/{$domain}");

                    // Delete files on slave
                    if ($deleteFiles && $homeDir) {
                        $safeHome = rtrim($homeDir, '/');
                        if (str_contains($safeHome, '/var/www/vhosts/') && substr_count($safeHome, '/') >= 4) {
                            shell_exec(sprintf('rm -rf %s 2>&1', escapeshellarg($safeHome)));
                        }
                    }

                    // Remove from local DB
                    if ($acc) {
                        Database::delete('hosting_accounts', 'id = :id', ['id' => $acc['id']]);
                    }

                    LogService::log('cluster.sync', $domain, "Account deleted from master sync" . ($deleteFiles ? ' (files removed)' : '') . ($deleteDatabases ? ' (DBs removed)' : ''));
                    return ['ok' => true, 'message' => 'Account deleted'];

                case 'rename_user':
                    $oldUsername = $hostingData['old_username'] ?? '';
                    $newUsername = $hostingData['new_username'] ?? '';
                    $domain = $hostingData['domain'] ?? '';
                    $phpVersion = $hostingData['php_version'] ?? '8.3';
                    if (empty($oldUsername) || empty($newUsername)) {
                        return ['ok' => false, 'message' => 'old_username and new_username required'];
                    }
                    // Check if user exists on this system
                    $linuxCheck = trim((string)shell_exec(sprintf('id -u %s 2>/dev/null', escapeshellarg($oldUsername))));
                    if (empty($linuxCheck)) {
                        // Old user doesn't exist — maybe already renamed or never created
                        return ['ok' => true, 'message' => "User {$oldUsername} not found on slave, skipping rename"];
                    }
                    $result = SystemService::renameUser($oldUsername, $newUsername, $domain, $phpVersion);
                    if (!($result['success'] ?? false)) {
                        return ['ok' => false, 'message' => $result['error'] ?? 'Rename failed'];
                    }
                    // Update DB
                    $existing = Database::fetchOne("SELECT id FROM hosting_accounts WHERE username = :u", ['u' => $oldUsername]);
                    if ($existing) {
                        Database::update('hosting_accounts', [
                            'username'   => $newUsername,
                            'fpm_socket' => $result['fpm_socket'] ?? '',
                            'caddy_route_id' => $result['caddy_route_id'] ?? '',
                            'updated_at' => date('Y-m-d H:i:s'),
                        ], 'id = :id', ['id' => (int)$existing['id']]);
                        Database::query("UPDATE hosting_databases SET db_user = :new WHERE db_user = :old", ['new' => $newUsername, 'old' => $oldUsername]);
                    }
                    LogService::log('cluster.sync', $domain, "User renamed from master: {$oldUsername} -> {$newUsername}");
                    return ['ok' => true, 'message' => "User renamed: {$oldUsername} -> {$newUsername}"];

                case 'change_password':
                    $username = $hostingData['username'] ?? '';
                    $passwordHash = $hostingData['password_hash'] ?? '';
                    if (empty($username) || empty($passwordHash)) {
                        return ['ok' => false, 'message' => 'username and password_hash required'];
                    }
                    SystemService::setPasswordHash($username, $passwordHash);
                    LogService::log('cluster.sync', $username, "Password synced from master");
                    return ['ok' => true, 'message' => "Password updated for {$username}"];

                case 'add_domain_alias':
                    $mainDomain = $hostingData['main_domain'] ?? '';
                    $aliasDomain = $hostingData['alias_domain'] ?? '';
                    $type = $hostingData['type'] ?? 'alias';
                    if (empty($mainDomain) || empty($aliasDomain)) {
                        return ['ok' => false, 'message' => 'main_domain and alias_domain required'];
                    }
                    $account = Database::fetchOne("SELECT * FROM hosting_accounts WHERE domain = :d", ['d' => $mainDomain]);
                    if (!$account) {
                        return ['ok' => false, 'message' => "Hosting {$mainDomain} not found on slave"];
                    }
                    if ($type === 'alias') {
                        $result = DomainAliasService::addAlias((int)$account['id'], $aliasDomain);
                    } else {
                        $code = (int)($hostingData['redirect_code'] ?? 301);
                        $preservePath = (bool)($hostingData['preserve_path'] ?? true);
                        $result = DomainAliasService::addRedirect((int)$account['id'], $aliasDomain, $code, $preservePath);
                    }
                    LogService::log('cluster.sync', $mainDomain, "Domain {$type} synced from master: {$aliasDomain}");
                    return $result;

                case 'remove_domain_alias':
                    $mainDomain = $hostingData['main_domain'] ?? '';
                    $aliasDomain = $hostingData['alias_domain'] ?? '';
                    if (empty($aliasDomain)) {
                        return ['ok' => false, 'message' => 'alias_domain required'];
                    }
                    $row = Database::fetchOne("SELECT id FROM hosting_domain_aliases WHERE domain = :d", ['d' => $aliasDomain]);
                    if ($row) {
                        $result = DomainAliasService::remove((int)$row['id']);
                        LogService::log('cluster.sync', $mainDomain, "Domain alias/redirect removed from master: {$aliasDomain}");
                        return $result;
                    }
                    return ['ok' => true, 'message' => "Alias {$aliasDomain} not found on slave, skipping"];

                // Standalone redirect (domain → target URL, NO hosting account).
                // These were never replicated before — the master only synced
                // redirects attached to a hosting, so standalone ones stayed
                // master-only. Idempotent upsert: create/refresh the Caddy route
                // and the DB row (hosting_account_id = NULL).
                case 'sync_standalone_redirect':
                    $domain    = strtolower(trim((string)($hostingData['domain'] ?? '')));
                    $targetUrl = trim((string)($hostingData['target_url'] ?? ''));
                    $code      = (int)($hostingData['redirect_code'] ?? 301);
                    $preserve  = (bool)($hostingData['preserve_path'] ?? true);
                    $customerId = !empty($hostingData['customer_id']) ? (int)$hostingData['customer_id'] : null;
                    if ($domain === '' || $targetUrl === '') {
                        return ['ok' => false, 'message' => 'domain y target_url requeridos'];
                    }
                    if (!in_array($code, [301, 302], true)) $code = 301;
                    $targetDomain = preg_replace('#^https?://#', '', rtrim($targetUrl, '/'));
                    $targetDomain = explode('/', (string)$targetDomain)[0];
                    // (Re)create the Caddy route on this node.
                    $routeId = SystemService::addCaddyRedirectRoute($domain, $targetDomain, $code, $preserve);
                    // Upsert the DB row (keyed by domain; standalone = NULL account).
                    $existing = Database::fetchOne("SELECT id FROM hosting_domain_aliases WHERE domain = :d", ['d' => $domain]);
                    if ($existing) {
                        Database::query(
                            "UPDATE hosting_domain_aliases SET type='redirect', redirect_code=:c, preserve_path=:pp,
                                    caddy_route_id=:rid, customer_id=:cid, target_url=:t, hosting_account_id=NULL WHERE id=:id",
                            ['c'=>$code,'pp'=>$preserve?'t':'f','rid'=>$routeId,'cid'=>$customerId,'t'=>$targetUrl,'id'=>(int)$existing['id']]
                        );
                    } else {
                        Database::query(
                            "INSERT INTO hosting_domain_aliases (hosting_account_id, domain, type, redirect_code, preserve_path, caddy_route_id, customer_id, target_url)
                             VALUES (NULL, :d, 'redirect', :c, :pp, :rid, :cid, :t)",
                            ['d'=>$domain,'c'=>$code,'pp'=>$preserve?'t':'f','rid'=>$routeId,'cid'=>$customerId,'t'=>$targetUrl]
                        );
                    }
                    LogService::log('cluster.sync', $domain, "Standalone redirect synced from master: {$domain} → {$targetUrl}");
                    return ['ok' => true, 'message' => "Standalone redirect {$domain} synced"];

                case 'remove_standalone_redirect':
                    $domain = strtolower(trim((string)($hostingData['domain'] ?? '')));
                    if ($domain === '') return ['ok' => false, 'message' => 'domain requerido'];
                    $row = Database::fetchOne("SELECT id, caddy_route_id FROM hosting_domain_aliases WHERE domain = :d AND hosting_account_id IS NULL", ['d' => $domain]);
                    if ($row) {
                        if (!empty($row['caddy_route_id'])) {
                            $cfg = require PANEL_ROOT . '/config/panel.php';
                            $capi = rtrim($cfg['caddy']['api_url'], '/');
                            $ch = curl_init("{$capi}/id/{$row['caddy_route_id']}");
                            curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => 'DELETE', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
                            curl_exec($ch); curl_close($ch);
                        }
                        Database::query("DELETE FROM hosting_domain_aliases WHERE id = :id", ['id' => (int)$row['id']]);
                        LogService::log('cluster.sync', $domain, "Standalone redirect removed from master: {$domain}");
                        return ['ok' => true, 'message' => "Standalone redirect {$domain} removed"];
                    }
                    return ['ok' => true, 'message' => "Standalone redirect {$domain} not found on slave, skipping"];

                case 'sync_domain_aliases':
                    $mainDomain = $hostingData['main_domain'] ?? '';
                    $aliases = $hostingData['aliases'] ?? [];
                    $account = Database::fetchOne("SELECT * FROM hosting_accounts WHERE domain = :d", ['d' => $mainDomain]);
                    if (!$account) {
                        return ['ok' => false, 'message' => "Hosting {$mainDomain} not found on slave"];
                    }
                    // ¿Tocar Caddy? Solo si el master sirve el dominio (caddy_served, desde
                    // 1.0.237; antes siempre) y aquí no lo sirve otra cosa que no sea la
                    // ruta del propio panel (p. ej. un bloque fijo del Caddyfile de un
                    // slave clonado): si no, se registrarían bien los alias pero se
                    // crearía una ruta que el master no tiene o que duplica la existente.
                    $touchCaddy = true;
                    if (array_key_exists('caddy_served', $hostingData)) {
                        $panelRouteHere = !empty($account['caddy_route_id'])
                            && self::caddyRouteIdExists((string)$account['caddy_route_id']);
                        $touchCaddy = !empty($hostingData['caddy_served'])
                            && ($panelRouteHere || !self::caddyServesHost($mainDomain));
                    }
                    DomainAliasService::importFromMaster((int)$account['id'], $account, $aliases, $touchCaddy);
                    LogService::log('cluster.sync', $mainDomain, "Domain aliases synced from master: " . count($aliases) . " entries");
                    return ['ok' => true, 'message' => "Aliases synced for {$mainDomain}"];

                case 'sync_databases':
                    $mainDomain = $hostingData['main_domain'] ?? '';
                    $databases = $hostingData['databases'] ?? [];
                    $account = Database::fetchOne("SELECT id FROM hosting_accounts WHERE domain = :d", ['d' => $mainDomain]);
                    if (!$account) {
                        return ['ok' => false, 'message' => "Hosting {$mainDomain} not found on slave"];
                    }
                    $accountId = (int)$account['id'];

                    // Get currently registered databases for this account on slave
                    $existing = Database::fetchAll(
                        "SELECT db_name FROM hosting_databases WHERE account_id = :aid",
                        ['aid' => $accountId]
                    );
                    $existingNames = array_column($existing, 'db_name');

                    $added = 0;
                    foreach ($databases as $db) {
                        if (in_array($db['db_name'], $existingNames, true)) continue;
                        Database::insert('hosting_databases', [
                            'account_id' => $accountId,
                            'db_name'    => $db['db_name'],
                            'db_user'    => $db['db_user'],
                            'db_type'    => $db['db_type'],
                            'created_at' => $db['created_at'] ?? date('Y-m-d H:i:s'),
                        ]);
                        $added++;
                    }

                    // Remove databases on slave that no longer exist on master
                    $masterNames = array_column($databases, 'db_name');
                    $removed = 0;
                    foreach ($existingNames as $name) {
                        if (!in_array($name, $masterNames, true)) {
                            Database::query(
                                "DELETE FROM hosting_databases WHERE account_id = :aid AND db_name = :n",
                                ['aid' => $accountId, 'n' => $name]
                            );
                            $removed++;
                        }
                    }

                    LogService::log('cluster.sync', $mainDomain, "Databases synced: +{$added} -{$removed} for {$mainDomain}");
                    return ['ok' => true, 'message' => "Databases synced for {$mainDomain}: +{$added} -{$removed}"];

                case 'add_subdomain':
                    $mainDomain = $hostingData['main_domain'] ?? '';
                    $subdomain = $hostingData['subdomain'] ?? '';
                    if (empty($mainDomain) || empty($subdomain)) {
                        return ['ok' => false, 'message' => 'main_domain and subdomain required'];
                    }
                    $account = Database::fetchOne("SELECT * FROM hosting_accounts WHERE domain = :d", ['d' => $mainDomain]);
                    if (!$account) {
                        return ['ok' => false, 'message' => "Hosting {$mainDomain} not found on slave"];
                    }
                    $result = SubdomainService::create((int)$account['id'], $subdomain, $hostingData['document_root'] ?? null);
                    LogService::log('cluster.sync', $mainDomain, "Subdomain synced from master: {$subdomain}");
                    return $result;

                case 'remove_subdomain':
                    $subdomain = $hostingData['subdomain'] ?? '';
                    if (empty($subdomain)) {
                        return ['ok' => false, 'message' => 'subdomain required'];
                    }
                    $row = Database::fetchOne("SELECT id FROM hosting_subdomains WHERE subdomain = :s", ['s' => $subdomain]);
                    if ($row) {
                        $result = SubdomainService::delete((int)$row['id']);
                        LogService::log('cluster.sync', $subdomain, "Subdomain removed from master");
                        return $result;
                    }
                    return ['ok' => true, 'message' => "Subdomain {$subdomain} not found on slave, skipping"];

                case 'sync_subdomains':
                    $mainDomain = $hostingData['main_domain'] ?? '';
                    $subdomains = $hostingData['subdomains'] ?? [];
                    $account = Database::fetchOne("SELECT * FROM hosting_accounts WHERE domain = :d", ['d' => $mainDomain]);
                    if (!$account) {
                        return ['ok' => false, 'message' => "Hosting {$mainDomain} not found on slave"];
                    }
                    SubdomainService::importFromMaster((int)$account['id'], $account, $subdomains);
                    LogService::log('cluster.sync', $mainDomain, "Subdomains synced from master: " . count($subdomains) . " entries");
                    return ['ok' => true, 'message' => "Subdomains synced for {$mainDomain}"];

                default:
                    return ['ok' => false, 'message' => "Unknown hosting action: {$hostingAction}"];
            }
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    // ═══════════════════════════════════════════════════════════
    // ─── Failover ────────────────────────────────────────────
    // ═══════════════════════════════════════════════════════════

    /**
     * Tras promover este nodo: el antiguo master pasa a ser SU nodo (si no lo tenía),
     * con su clave SSH instalada, y la copia de ficheros en vivo (lsyncd) va hacia él
     * con la misma configuración que tenía el master (filesync_snapshot, que el master
     * manda en pushConfigToSlaves). Así los ficheros siguen en espejo sea quien sea el
     * principal, sin rsync a mano. No borra nada en este nodo; lsyncd sí es ESPEJO
     * hacia el otro (como siempre: el principal manda).
     */
    public static function adoptPeerAsFileSyncTarget(string $peerIp): array
    {
        return self::adoptPeerAsFileSyncTargetInner($peerIp);
    }

    /**
     * Nodos que se registraron con el nombre de reserva ("Antiguo master (IP)") porque en ese
     * momento no contestaron (p. ej. en mitad de un cambio de rol): cuando ya contestan, se
     * les pone su nombre de máquina. Solo cambia el nombre que se ve; nada más.
     */
    public static function renameFallbackNodes(): array
    {
        $done = [];
        foreach (self::getNodes() as $n) {
            if (!preg_match('/^Antiguo master \(([^)]+)\)$/', (string)$n['name'], $m)) {
                continue;
            }
            try {
                $st = self::callNode((int)$n['id'], 'POST', 'api/cluster/action', ['action' => 'query-local-state', 'payload' => []]);
                $host = (string)($st['data']['state']['hostname'] ?? $st['data']['state']['panel_hostname'] ?? '');
                $short = preg_replace('/[^A-Za-z0-9_-]/', '', explode('.', $host)[0]);
                if ($short !== '') {
                    Database::update('cluster_nodes', ['name' => "{$short} ({$m[1]})"], 'id = :id', ['id' => (int)$n['id']]);
                    $done[] = "{$n['name']} → {$short} ({$m[1]})";
                }
            } catch (\Throwable) {
            }
        }
        return $done;
    }

    private static function adoptPeerAsFileSyncTargetInner(string $peerIp): array
    {
        $steps = [];
        if (!filter_var($peerIp, FILTER_VALIDATE_IP)) {
            return ['ok' => false, 'error' => 'IP del otro nodo no válida', 'steps' => $steps];
        }
        // 1) Nodo registrado.
        $node = Database::fetchOne("SELECT * FROM cluster_nodes WHERE api_url LIKE :u LIMIT 1", ['u' => '%//' . $peerIp . ':%']);
        if (!$node) {
            $token = ReplicationService::decryptPassword(Settings::get('cluster_local_token', ''));
            if ($token === '') {
                return ['ok' => false, 'error' => 'este panel no tiene cluster_local_token', 'steps' => $steps];
            }
            $id = self::addNode("Antiguo master ({$peerIp})", "https://{$peerIp}:" . (int)Env::get('PANEL_PORT', 8444), $token, ['web', 'mail']);
            Database::update('cluster_nodes', ['role' => 'slave', 'status' => 'online'], 'id = :id', ['id' => $id]);
            $node = self::getNode($id);
            $steps[] = "registrado como nodo #{$id}";
            try {
                $st = self::callNode($id, 'POST', 'api/cluster/action', ['action' => 'query-local-state', 'payload' => []]);
                $host = (string)($st['data']['state']['hostname'] ?? $st['data']['state']['panel_hostname'] ?? '');
                if ($host !== '') {
                    Database::update('cluster_nodes', ['name' => explode('.', $host)[0] . " ({$peerIp})"], 'id = :id', ['id' => $id]);
                }
            } catch (\Throwable) {
            }
        } else {
            $steps[] = "ya era el nodo #{$node['id']}";
        }
        $nodeId = (int)$node['id'];

        // 2) Clave SSH de este nodo en el otro (para lsyncd/rsync).
        $keyPath = Settings::get('filesync_ssh_key_path', '/root/.ssh/id_ed25519') ?: '/root/.ssh/id_ed25519';
        if (!is_file($keyPath)) {
            FileSyncService::generateSshKey($keyPath);
            $steps[] = "clave SSH generada en {$keyPath}";
        }
        $pub = FileSyncService::getPublicKey($keyPath);
        $r = self::callNode($nodeId, 'POST', 'api/cluster/action', ['action' => 'install-ssh-key', 'payload' => ['public_key' => $pub]]);
        // Lo que importa es que SSH entre, no que la API conteste: se comprueba de verdad.
        $ssh = FileSyncService::testSshConnection($peerIp, (int)(Settings::get('filesync_ssh_port', '22') ?: 22), $keyPath, Settings::get('filesync_ssh_user', 'root') ?: 'root');
        $sshOk = !empty($ssh['ok']);
        $steps[] = (!empty($r['ok']) ? 'clave SSH instalada por la API' : 'la API del otro nodo no respondió (' . ($r['error'] ?? '?') . ')')
            . ($sshOk ? '; SSH al otro nodo: OK' : '; SSH al otro nodo: FALLA');
        if (!$sshOk) {
            return ['ok' => false, 'error' => 'sin acceso SSH al otro nodo: no se puede copiar ficheros', 'steps' => $steps];
        }

        // 3) Configuración de copia de ficheros como la tenía el master.
        $snap = json_decode(Settings::get('filesync_snapshot', ''), true);
        if (!is_array($snap)) {
            // No llegó por pushConfigToSlaves (master con versión anterior): pedírsela.
            $r2 = self::callNode($nodeId, 'POST', 'api/cluster/action', ['action' => 'filesync-snapshot', 'payload' => []]);
            $snap = $r2['data']['result']['snapshot'] ?? $r2['data']['snapshot'] ?? null;
            $steps[] = is_array($snap) ? 'configuración de copia pedida al otro nodo' : 'el otro nodo no dio su configuración de copia: se usan los valores de este';
        }
        if (is_array($snap)) {
            foreach ($snap as $k => $v) {
                if (str_starts_with((string)$k, 'filesync_') && $k !== 'filesync_extra_nodes') {
                    // Un valor vacío de lo que tiene valor por defecto (llave SSH, usuario, puerto, exclusiones) no se
                    // copia: el otro nodo nunca lo configuró y aquí dejaría la copia sin exclusiones (Obelix, 2026-10-18)
                    if (trim((string)$v) === '' && in_array((string)$k, FileSyncService::NEVER_EMPTY, true)) {
                        continue;
                    }
                    Settings::set((string)$k, (string)$v);
                }
            }
            $steps[] = 'configuración de copia de ficheros tomada del master';
        }
        if (Settings::get('filesync_extra_paths', '') !== '') {
            Settings::set('filesync_extra_nodes', (string)$nodeId);
        }
        if (is_array($snap) && ($snap['filesync_enabled'] ?? '0') !== '1') {
            return ['ok' => true, 'steps' => array_merge($steps, ['el master no tenía activada la copia de ficheros: no se activa'])];
        }
        // lsyncd puede no estar instalado (el nodo era una copia y nunca emitió): sin él no hay copia.
        if (!FileSyncService::isLsyncdInstalled()) {
            $inst = FileSyncService::installLsyncd();
            $steps[] = !empty($inst['ok']) ? 'lsyncd instalado (no lo tenía)' : 'ERROR: lsyncd no está instalado y no se pudo instalar';
            if (empty($inst['ok'])) {
                return ['ok' => false, 'error' => 'lsyncd no está instalado y no se pudo instalar', 'steps' => $steps];
            }
        }
        Settings::set('filesync_enabled', '1');
        Settings::set(FileSyncService::STOPPED_BY_FAILOVER, '0');
        $gen = FileSyncService::generateLsyncdConfig();
        if (!empty($gen['ok'])) {
            shell_exec('systemctl enable lsyncd 2>&1; systemctl restart lsyncd 2>&1');
        }
        $running = trim((string)shell_exec('systemctl is-active lsyncd 2>/dev/null')) === 'active';
        $steps[] = $running ? 'lsyncd en marcha hacia el otro nodo (espejo en vivo)' : 'ERROR lsyncd no arrancó: ' . ($gen['error'] ?? '');
        LogService::log('cluster.failover', 'adopt-peer', "Copia de ficheros en vivo hacia {$peerIp}: " . implode('; ', $steps));
        return ['ok' => $running, 'steps' => $steps];
    }

    /** Para mostrar el avance en la terminal (bin/cluster-switch.php); en web no hace nada. */
    public static $progressCb = null;

    /** true durante un cambio de mando planificado: el aviso explícito lo da RoleSwitchService, no los genéricos. */
    public static bool $quietNotices = false;

    /** Se llama en cuanto el nodo promovido ya sirve con escritura (antes de lo lento). */
    public static $servingCb = null;

    public static function progress(string $msg): void
    {
        if (is_callable(self::$progressCb)) {
            (self::$progressCb)($msg);
        }
    }

    /**
     * Deja la MariaDB de ESTE nodo como réplica de $newMasterIp (por GTID si no hay nada divergente; si no, copia
     * completa). Es el paso «MariaDB» del demote, aparte para poder repetirlo solo (cluster-switch mysql-rejoin).
     * @return array{results:array,errors:array}
     */
    public static function rejoinMysqlAsSlave(string $newMasterIp): array
    {
        $results = [];
        $errors = [];
            try {
                $mysqlUser = Settings::get('repl_mysql_user', 'repl_user');
                $mysqlPass = ReplicationService::decryptPassword(Settings::get('repl_mysql_pass', ''));
                $mysqlPort = (int)Settings::get('repl_mysql_port', '3306');

                // MySQL/MariaDB has no pg_rewind: a former master that took writes
                // during the outage has diverged from the new master. Doing a plain
                // CHANGE MASTER over its existing datadir would apply the new
                // master's binlog on top of divergent rows → silent corruption.
                // seed=true forces a FULL rebuild from the new master (dump+import),
                // discarding the divergent local data — the MySQL equivalent of the
                // PG rewind/basebackup path. This is the only safe way to demote.
                // Si este nodo no tiene nada que el nuevo master no tenga (cambio de roles
                // limpio: se puso en solo lectura antes de promover al otro), basta con
                // seguirle por GTID: solo llega lo nuevo, en segundos. Si no cuadra, copia
                // completa (lo único seguro tras escrituras divergentes).
                // ¿Ya replica de ese master y funciona? Entonces no hay nada que hacer: antes
                // se volvía a comparar GTID y podía acabar en otra copia completa.
                $already = [];
                try {
                    $already = ReplicationService::getMysqlPdo()?->query('SHOW SLAVE STATUS')->fetch(\PDO::FETCH_ASSOC) ?: [];
                } catch (\Throwable) {
                }
                if (($already['Master_Host'] ?? '') === $newMasterIp && ($already['Slave_IO_Running'] ?? '') === 'Yes' && ($already['Slave_SQL_Running'] ?? '') === 'Yes') {
                    $results['mysql_mode'] = 'ya replicaba de ' . $newMasterIp . ': no se toca';
                    self::progress('MariaDB: ya es réplica de ' . $newMasterIp . ' y funciona: no se toca');
                    $result = ['ok' => true, 'skipped' => 'ya replicando'];
                } else {
                $gtid = FailoverSafetyService::mysqlCanFollowByGtid($newMasterIp, $mysqlPort, $mysqlUser, $mysqlPass);
                $results['mysql_mode'] = $gtid['ok'] ? 'solo lo nuevo (GTID)' : 'copia completa: ' . ($gtid['reason'] ?? '?');
                self::progress('MariaDB: ' . $results['mysql_mode']);
                $result = ReplicationService::setupMysqlSlave($newMasterIp, $mysqlPort, $mysqlUser, $mysqlPass, !$gtid['ok']);
                if (!empty($result['ok']) && $gtid['ok']) {
                    // Que de verdad replique: unos segundos y mirar los dos hilos.
                    sleep(4);
                    try {
                        $st = ReplicationService::getMysqlPdo()?->query('SHOW SLAVE STATUS')->fetch(\PDO::FETCH_ASSOC) ?: [];
                        if (($st['Slave_IO_Running'] ?? '') !== 'Yes' || ($st['Slave_SQL_Running'] ?? '') !== 'Yes') {
                            $result = ['ok' => false, 'error' => 'réplica GTID no arrancó: ' . trim(($st['Last_IO_Error'] ?? '') . ' ' . ($st['Last_SQL_Error'] ?? ''))];
                        }
                    } catch (\Throwable $e) {
                        $result = ['ok' => false, 'error' => $e->getMessage()];
                    }
                }
                if (empty($result['ok']) && $gtid['ok']) {
                    self::progress('MariaDB: el seguimiento por GTID falló; se hace la copia completa');
                    $result = ReplicationService::setupMysqlSlave($newMasterIp, $mysqlPort, $mysqlUser, $mysqlPass, true);
                    $results['mysql_mode'] = 'copia completa (falló el GTID)';
                }
                }
                $results['mysql_demote'] = $result;
                self::progress('MariaDB: ' . (!empty($result['ok']) ? 'OK, replicando' : 'ERROR ' . ($result['error'] ?? '')));
                if (!$result['ok']) {
                    $errors[] = 'MySQL demote: ' . ($result['error'] ?? 'Unknown error');
                }
            } catch (\Throwable $e) {
                $errors[] = 'MySQL demote: ' . $e->getMessage();
            }
        return ['results' => $results, 'errors' => $errors];
    }

    /**
     * Promote this node to master.
     *
     * @param bool   $force       skip the fencing gate (DANGEROUS: only when you
     *                            have physically verified the old master is off)
     * @param string $oldMasterIp old master to fence; defaults to the configured one
     */
    public static function promoteToMaster(bool $force = false, string $oldMasterIp = '', bool $allowAlive = false, ?array $independent = null): array
    {
        $errors = [];
        $results = [];

        // Un slave que se vigila a sí mismo (cluster_master_ip = una IP suya) no sabría a quién aislar.
        if ($oldMasterIp === '') {
            ClusterGuardService::ensureMasterIpNotSelf();
        }

        // ── FENCING GATE ────────────────────────────────────────────
        // Promoting while the old master is still alive and writable creates
        // split-brain: two masters accepting divergent writes, with no automatic
        // way to reconcile them afterwards. Refuse unless the old master is
        // proven down / stopped, or the operator explicitly forces it.
        $oldMasterIp = $oldMasterIp !== '' ? $oldMasterIp : (string)Settings::get('cluster_master_ip', '');
        if ($oldMasterIp !== '') {
            // Un master vivo y sano no se aparta para promover otro «a mano»: si el aislamiento o la promoción
            // fallan a medias se quedan los dos sin servir (2026-10-18). Eso es el cambio de rol planificado.
            if (!$force && !$allowAlive) {
                $blocked = FailoverSafetyService::promoteBlockReason($oldMasterIp, FailoverSafetyService::masterIsHealthy($oldMasterIp), $force, $allowAlive);
                if ($blocked !== null) {
                    LogService::log('cluster.failover', 'promote-refused', "Promoción rechazada: el master {$oldMasterIp} está sano");
                    return ['ok' => false, 'results' => $results, 'errors' => [$blocked]];
                }
            }
            IncidentService::promoting();
            $fence = FailoverSafetyService::fenceOldMaster($oldMasterIp, $force, $independent);
            $results['fencing'] = $fence;
            if (empty($fence['fenced'])) {
                // Si se le llegó a pedir que se apartara, puede haberlo hecho aunque no lo confirmara: se le deja
                // como estaba y se avisa, en vez de dejarlo apartado y sin nadie que mande.
                $undo = FailoverSafetyService::requestUnfence($oldMasterIp);
                $results['unfence_old_master'] = $undo;
                LogService::log('cluster.failover', 'promote-aborted', 'Promoción abortada: ' . ($fence['error'] ?? 'no se pudo aislar el master antiguo') . ' · reactivar al master antiguo: ' . ($undo['message'] ?? '?'));
                try {
                    NotificationService::send('Promoción abortada en ' . gethostname(),
                        "Este servidor intentó promoverse pero no pudo aislar al master actual ({$oldMasterIp}): " . ($fence['error'] ?? '?')
                        . "\n\nReactivar al master antiguo: " . ($undo['message'] ?? '?') . (empty($undo['ok']) ? "\nOJO: si sigue apartado, reactívalo con: php bin/cluster-switch.php unfence (en ese servidor)." : '')
                        . "\n\nEste servidor sigue como estaba (réplica).");
                } catch (\Throwable) {
                }
                return [
                    'ok'      => false,
                    'results' => $results,
                    'errors'  => [$fence['error'] ?? 'No se pudo aislar el master antiguo'],
                ];
            }
            LogService::log('cluster.failover', 'fence', 'Fencing del master antiguo: ' . ($fence['method'] ?? '?'));
        } else {
            $results['fencing'] = ['fenced' => true, 'method' => 'none', 'message' => 'Sin master antiguo configurado'];
        }

        // Reservar el WAL ANTES de promover: la promoción hace un checkpoint que ya puede reciclar justo el tramo que
        // el antiguo master necesita para volver con un rebobinado (2026-12-30: acabó en copia completa). Se repite
        // después, por si aquí no se pudo.
        try {
            $results['pg_reserve_before_promote'] = self::reserveWalForOldMaster($oldMasterIp !== '' ? $oldMasterIp : (string)Settings::get('repl_remote_ip', ''));
        } catch (\Throwable $e) {
            $results['pg_reserve_before_promote'] = ['ok' => false, 'error' => $e->getMessage()];
        }

        // Promote EVERY PostgreSQL cluster that is actually in recovery, each via
        // its own (version, cluster). The old code ran
        //   pg_ctl promote -D /var/lib/postgresql/{detectPgVersion()}/main
        // which mixed the psql CLIENT version with a hardcoded 'main' — on a
        // multi-cluster host that is a nonexistent path (16/main) or the wrong
        // cluster (14/main), so the promotion silently did nothing useful.
        try {
            $pgResults = FailoverSafetyService::promoteAllPgClusters();
            $results['pg_promote'] = $pgResults;
            foreach ($pgResults as $key => $r) {
                if (empty($r['ok'])) {
                    $errors[] = "PG {$key}: " . ($r['message'] ?? 'no se pudo promover');
                }
            }
        } catch (\Throwable $e) {
            $errors[] = 'PG promote: ' . $e->getMessage();
        }

        // Reservar desde YA el WAL que el antiguo master necesitará para reincorporarse
        // con un rebobinado (solo lo cambiado). Sin esto, el nuevo master borraba ese WAL
        // en unas horas y la vuelta acababa en copia completa (2026-10-03).
        try {
            $results['pg_reserve_for_old_master'] = self::reserveWalForOldMaster($oldMasterIp !== '' ? $oldMasterIp : (string)Settings::get('repl_remote_ip', ''));
        } catch (\Throwable $e) {
            $results['pg_reserve_for_old_master'] = ['ok' => false, 'error' => $e->getMessage()];
        }

        // Promote MySQL/MariaDB and PERSIST it. The old code only ran STOP SLAVE
        // and left read_only=1 in my.cnf, so the next restart silently turned the
        // brand-new master read-only again.
        try {
            $myResult = FailoverSafetyService::promoteMysqlPersistent();
            $results['mysql_promote'] = $myResult;
            if (empty($myResult['ok'])) {
                $errors[] = 'MySQL promote: ' . ($myResult['error'] ?? 'fallo');
            }
        } catch (\Throwable $e) {
            $errors[] = 'MySQL promote: ' . $e->getMessage();
        }

        // Redis: si este nodo lo replicaba del master, pasa a ser el principal
        // (colas, sesiones y caché de las apps siguen funcionando con escritura).
        try {
            $redisResult = FailoverSafetyService::promoteRedis();
            $results['redis_promote'] = $redisResult;
            if (empty($redisResult['ok'])) {
                $errors[] = 'Redis promote: ' . ($redisResult['error'] ?? $redisResult['message'] ?? 'fallo');
            }
        } catch (\Throwable $e) {
            $errors[] = 'Redis promote: ' . $e->getMessage();
        }

        // Comprobación final de las bases: si algo no acepta escrituras, la promoción falla (y el cambio se deshace
        // antes de mover el DNS) en vez de dejar webs dando 500.
        foreach (FailoverSafetyService::verifyDatabasesWritable() as $wp) {
            self::progress('ATENCIÓN: ' . $wp);
            $errors[] = 'Bases de datos: ' . $wp;
        }

        // This node is now the source of truth: it must NOT keep receiving files
        // from anyone, and it must not be a push target. Stop the local pusher if
        // this node was previously a slave.
        try {
            $results['filesync'] = FailoverSafetyService::stopLocalFileSync();
        } catch (\Throwable $e) {
            $errors[] = 'lsyncd: ' . $e->getMessage();
        }

        // Mail failover: domains still point at the old (dead) mail node via
        // mail_node_id, so new mail would try to deliver there and users would see
        // an empty mailbox. The messages are already here because dsync kept this
        // node in sync, so repoint every domain served by the old node to this one.
        try {
            $localNode = self::getNodeByHost(trim((string)shell_exec("hostname -I | awk '{print \$1}'")));
            $oldMailNode = (int)Settings::get('mail_default_node_id', '0');
            $newMailNodeId = $localNode ? (int)$localNode['id'] : 0;
            if ($oldMailNode > 0 && $newMailNodeId > 0 && $oldMailNode !== $newMailNodeId) {
                $results['mail_failover'] = MailReplicationService::reassignMailNode($oldMailNode, $newMailNodeId);
            } else {
                $results['mail_failover'] = ['ok' => true, 'skipped' => 'sin reasignacion necesaria'];
            }
        } catch (\Throwable $e) {
            $errors[] = 'mail failover: ' . $e->getMessage();
        }

        // Update env and settings — all three role indicators must be consistent
        self::updateEnvRole('master');
        Settings::set('repl_role', 'master');
        Settings::set('cluster_role', 'master');
        try {
            self::refreshRoleBanner();
        } catch (\Throwable) {
        }
        // Stamp the promotion time so DAV snapshots carry "last promotion wins"
        // ordering (CardDavService::exportSnapshot / applySnapshot C2 guard).
        Settings::set('cluster_promoted_at', gmdate('c'));
        Settings::set('cluster_role_changed_at', (string)time());   // lo usa SystemWatchService

        try {
            Database::update('servers', ['role' => 'master'], 'is_local = true');
        } catch (\Throwable) {}

        // Lo copiado del master por ConfigMirrorService (supervisor, cron, Caddyfile)
        // estaba apagado en este slave: se enciende con su configuración original.
        try {
            $results['config_mirror'] = ConfigMirrorService::activate();
            // Que se vea si las webs del Caddyfile del master NO se pusieron (antes pasaba
            // en silencio y faltaban, p. ej., *.musedock.com y license.musedock.com).
            foreach ((array)$results['config_mirror'] as $line) {
                if (is_string($line) && str_contains($line, 'NO puesto')) {
                    self::progress('ATENCIÓN: ' . $line);
                    $errors[] = 'Caddyfile del master: ' . $line;
                    try {
                        NotificationService::send('Relevo: faltan webs del Caddyfile del master',
                            gethostname() . " se ha promovido, pero las webs escritas en el Caddyfile del master no se han puesto:\n{$line}\n\nEl resto funciona. Revísalo cuanto antes.");
                    } catch (\Throwable) {
                    }
                }
            }
        } catch (\Throwable $e) {
            $errors[] = 'Config mirror (activar): ' . $e->getMessage();
        }

        // Correo: si este nodo era réplica de correo, el panel ya lo trata como servidor local.
        try {
            $results['mail_local'] = MailService::adoptLocalMail();
        } catch (\Throwable $e) {
            $errors[] = 'Correo local (marcas): ' . $e->getMessage();
        }

        // Portal de clientes: el que manda lo sirve (servicio + ruta de Caddy con su
        // nombre propio). Si falla, se avisa pero no deshace la promoción.
        try {
            $results['portal'] = PortalService::apply();
            foreach ($results['portal'] as $line) {
                if (str_contains((string)$line, 'NO ')) {
                    $errors[] = 'Portal de clientes: ' . $line;
                }
            }
        } catch (\Throwable $e) {
            $errors[] = 'Portal de clientes: ' . $e->getMessage();
        }

        // Scripts de relevo del administrador (/etc/musedock/hooks/promote.d): lo que
        // el panel no gestiona (IP flotante, supervisor, crons, dominios de apps).
        // Van DESPUÉS de promover PostgreSQL/Redis, para que las apps arranquen ya
        // con escritura. Un fallo se informa, pero no deshace la promoción.
        try {
            $results['hooks'] = RoleHookService::run('promote', ['MUSEDOCK_OLD_MASTER_IP' => $oldMasterIp]);
            foreach ($results['hooks'] as $h) {
                if (empty($h['ok'])) {
                    $errors[] = "Hook promote {$h['file']}: " . ($h['skipped'] ?? ('exit ' . ($h['exit_code'] ?? '?')));
                }
            }
        } catch (\Throwable $e) {
            $errors[] = 'Hooks promote: ' . $e->getMessage();
        }

        // Abrir los puertos públicos (web y, si hay correo, los del correo) para servir el tráfico
        try {
            $fwResults = FirewallService::openPublicPorts();
            $results['firewall'] = $fwResults;
            foreach ($fwResults as $fwr) {
                if (!$fwr['ok']) {
                    $errors[] = "Firewall: no se pudo abrir puerto {$fwr['port']}";
                }
            }
        } catch (\Throwable $e) {
            $errors[] = 'Firewall: ' . $e->getMessage();
        }

        // Si este nodo estaba apartado (marca en disco: Caddy principal bloqueado y panel
        // de rescate), ahora es el master: se reactiva para que sirva las webs.
        if (is_file(FailoverSafetyService::FENCE_FLAG) || Settings::get('cluster_fenced', '0') === '1') {
            self::progress('Este nodo estaba apartado: se reactiva (Caddy principal, sin panel de rescate)');
            $results['unfence'] = FailoverSafetyService::unfenceSelf();
        }

        // Ya con escritura y las webs en marcha: se avisa al que pasa el mando para que empiece a reenviarle las
        // visitas YA; lo lento (avisos, correo, DAV, copia de ficheros) va después y no alarga el corte.
        if (self::$servingCb) {
            try { (self::$servingCb)(); } catch (\Throwable) {}
        }

        LogService::log('cluster.failover', 'promote', 'Servidor promovido a master (puertos 80/443 abiertos)' . (empty($errors) ? '' : ' (con errores: ' . implode(', ', $errors) . ')'));

        if (!self::$quietNotices && !IncidentService::takeover($oldMasterIp)) {
            NotificationService::send(
                'Failover: Slave promovido a Master',
                'El servidor ha sido promovido a Master. Puertos HTTP/HTTPS abiertos al publico.',
                'failover'
            );
        }

        // Tell all other nodes to reconfigure replication to point to this (new) master
        $myIp = trim((string)shell_exec("hostname -I | awk '{print \$1}'"));
        if ($myIp) {
            self::broadcastReconfigureReplication($myIp, $oldMasterIp !== '' ? [$oldMasterIp] : []);
        }

        // Fase B (simple): this promoted node is now the mail source of truth. Push
        // its current domains/mailboxes to every OTHER mail node so they converge on
        // this node's state. When the old master returns as a slave, it receives this
        // resync and re-absorbs the mailboxes created during the outage. (No in-flight
        // bidirectional merge — last promotion wins, which is the safe simple model.)
        try {
            foreach (\MuseDockPanel\Services\MailService::getMailReplicaNodes() as $mnode) {
                \MuseDockPanel\Services\MailService::resyncMailToNode((int)$mnode['id']);
            }
            $results['mail_resync'] = 'enqueued to mail nodes';
        } catch (\Throwable $e) {
            $errors[] = 'mail resync: ' . $e->getMessage();
        }

        // CardDAV/CalDAV: same "last promotion wins" model. This node is now the
        // DAV source of truth, so push its contacts/calendars snapshot to the
        // other nodes immediately (don't wait for the next cron tick). The old
        // master, when it returns as a slave, re-absorbs this snapshot. The
        // periodic carddav-sync-worker keeps them converged thereafter.
        try {
            if (\MuseDockPanel\Services\CardDavService::isInstalled()) {
                foreach (\MuseDockPanel\Services\CardDavService::replicaNodes() as $dnode) {
                    \MuseDockPanel\Services\CardDavService::syncToNode((int)$dnode['id']);
                }
                $results['carddav_resync'] = 'pushed to DAV nodes';
            }
        } catch (\Throwable $e) {
            $errors[] = 'carddav resync: ' . $e->getMessage();
        }

        // Ficheros en vivo hacia el antiguo master (registrarlo como nodo si hace falta).
        $peerIp = Settings::get('cluster_master_heartbeat_ip', '') ?: Settings::get('repl_remote_ip', '');
        if ($peerIp === '' && filter_var($oldMasterIp, FILTER_VALIDATE_IP)) {
            $peerIp = $oldMasterIp;
        }
        if (filter_var($peerIp, FILTER_VALIDATE_IP)) {
            self::progress("Ficheros: copia en vivo hacia el antiguo master ({$peerIp})");
            try {
                $results['filesync_peer'] = self::adoptPeerAsFileSyncTarget($peerIp);
            } catch (\Throwable $e) {
                $errors[] = 'Copia de ficheros hacia el antiguo master: ' . $e->getMessage();
            }
        }

        // Ya mandando: dueños de ficheros de las webs y carpetas de Laravel que lsyncd no copia (en segundo plano,
        // un relevo no puede esperar a recorrer todas las webs) y, pasados unos segundos, una prueba de cada web
        // contra este mismo servidor con aviso si alguna da 5xx. Nada de esto toca el relevo si falla.
        // Si la promoción tuvo errores se va a deshacer: ni permisos ni prueba de webs (solo meten ruido).
        if ($errors) {
            $results['web_permissions'] = $results['web_smoke'] = 'omitido: la promoción tuvo errores';
        } else {
        try {
            $results['web_permissions'] = WebPermissionService::onPromote();
        } catch (\Throwable $e) {
            $results['web_permissions'] = 'error: ' . $e->getMessage();
        }
        try {
            $results['web_smoke'] = WebSmokeService::scheduleAfterPromote();
        } catch (\Throwable $e) {
            $results['web_smoke'] = 'error: ' . $e->getMessage();
        }
        }

        return [
            'ok'      => empty($errors),
            'results' => $results,
            'errors'  => $errors,
        ];
    }

    public static function demoteToSlave(string $newMasterIp): array
    {
        // Una sola conversión a la vez, la lance quien la lance (terminal, botón, API o el reintento automático): dos a la
        // vez se pisan el slot y el directorio de datos (2026-12-30).
        $lock = FailoverSafetyService::acquireLock('demote');
        if ($lock === false) {
            return ['ok' => false, 'busy' => true, 'results' => [], 'errors' => ['Ya hay una conversión a réplica en curso en este servidor: espera a que termine']];
        }
        try {
            return self::demoteToSlaveLocked($newMasterIp);
        } finally {
            FailoverSafetyService::releaseLock($lock);
        }
    }

    private static function demoteToSlaveLocked(string $newMasterIp): array
    {
        $errors = [];
        $results = [];

        if (!filter_var($newMasterIp, FILTER_VALIDATE_IP)) {
            return ['ok' => false, 'results' => [], 'errors' => ['IP del nuevo master no valida']];
        }

        // Reconfigure every local PG cluster as a slave of the new master. Prefer
        // pg_rewind (incremental — absorbs only what changed while this node was
        // master) and fall back to a full pg_basebackup when rewind isn't possible.
        // This replaces the old single-cluster setupPgSlave() (now a blocked legacy
        // stub) which would have failed here.
        try {
            $pgUser = Settings::get('repl_pg_user', Settings::get('repl_panel_slave_ip', '') !== '' ? 'repl_panel' : 'replicator');
            $pgPass = ReplicationService::decryptPassword(Settings::get('repl_pg_password', Settings::get('repl_pg_pass', '')));
            // La BD del PANEL nunca se reconstruye desde otro nodo: no va por réplica
            // física (cada panel tiene la suya, a veces de otra versión mayor) y un
            // rewind/basebackup sobre ella dejaría este panel sin su base de datos.
            $panelDbPort = (int)\MuseDockPanel\Env::int('DB_PORT', 5432);
            $allClusters = PgClusterService::listClusters();
            foreach ($allClusters as $cluster) {
                if ($cluster['cluster'] === 'panel'
                    || (count($allClusters) > 1 && (int)$cluster['port'] === $panelDbPort)) {
                    $results['pg_demote'][$cluster['key']] = ['ok' => true, 'skipped' => 'BD del panel: no se reconstruye'];
                    continue;
                }
                $srcPort = (int)$cluster['port']; // same cluster identity on the new master
                // Try incremental rewind first.
                self::progress("PostgreSQL {$cluster['key']}: rebobinando desde el nuevo master (solo lo cambiado)…");
                $r = ReplicationService::rewindPgClusterFrom($cluster, $newMasterIp, $srcPort, $pgUser, $pgPass);
                if (empty($r['ok'])) {
                    // Rewind not possible/failed → full basebackup rebuild (confirmed wipe).
                    $why = trim((string)($r['error'] ?? ''));
                    foreach (array_reverse($r['steps'] ?? []) as $st) {
                        if (empty($st['ok']) && !empty($st['output'])) {
                            $why .= ' | ' . $st['name'] . ': ' . mb_substr(trim((string)$st['output']), 0, 400);
                            break;
                        }
                    }
                    self::progress("PostgreSQL {$cluster['key']}: el rebobinado no fue posible ({$why}); copia completa…");
                    LogService::log('cluster.failover', 'pg-rewind-failed', "{$cluster['key']}: {$why}");
                    $rewindError = $why;
                    $r = ReplicationService::setupPgSlaveForCluster($cluster, $newMasterIp, $srcPort, $pgUser, $pgPass, true);
                    $r['rewind_error'] = $rewindError;
                }
                self::progress("PostgreSQL {$cluster['key']}: " . (!empty($r['ok']) ? 'OK, replicando' : 'ERROR ' . ($r['error'] ?? '')));
                $results['pg_demote'][$cluster['key']] = $r;
                if (empty($r['ok'])) {
                    $errors[] = "PG demote {$cluster['key']}: " . ($r['error'] ?? 'error desconocido');
                }
            }
        } catch (\Throwable $e) {
            $errors[] = 'PG demote: ' . $e->getMessage();
        }

        // Reconfigure MySQL as slave — solo si MySQL forma parte de la réplica. Si
        // nunca se configuró (repl_mysql_role = standalone), el "rebuild" con seed
        // haría un dump+import contra un master sin réplica y fallaría (o peor).
        if (!FailoverSafetyService::mysqlReplicationConfigured()) {
            $results['mysql_demote'] = ['ok' => true, 'skipped' => 'MySQL no está en réplica'];
        } else {
            $my = self::rejoinMysqlAsSlave($newMasterIp);
            foreach ($my['results'] as $k => $v) {
                $results[$k] = $v;
            }
            foreach ($my['errors'] as $e) {
                $errors[] = $e;
            }
        }

        // Redis: réplica del nuevo master (antes se quedaba de principal).
        self::progress('Redis: pasando a réplica del nuevo master');
        try {
            $rr = FailoverSafetyService::demoteRedis($newMasterIp);
            $results['redis_demote'] = $rr;
            if (empty($rr['ok'])) {
                $errors[] = 'Redis demote: ' . ($rr['error'] ?? $rr['message'] ?? 'fallo');
            }
        } catch (\Throwable $e) {
            $errors[] = 'Redis demote: ' . $e->getMessage();
        }

        // Update env and settings — all three role indicators must be consistent
        self::updateEnvRole('slave');
        Settings::set('repl_role', 'slave');
        Settings::set('cluster_role', 'slave');
        Settings::set('cluster_demoted_at', (string)time());   // el vigilante de cambios del sistema lo usa (SystemWatchService)
        try {
            FileSyncService::ensureLsyncdForRole();   // pasa a slave: deja de enviar, solo recibe
        } catch (\Throwable) {
        }
        try {
            self::refreshRoleBanner();
        } catch (\Throwable) {
        }
        Settings::set('repl_remote_ip', $newMasterIp);
        // El master que vigila este slave es el NUEVO. Antes se quedaba la IP anterior (la de este
        // mismo servidor, que era el master) y el latido, que llega por VPN, no la sustituía: el
        // slave se vigilaba a sí mismo y no notaría que el master real cae (relevo 2026-10-18).
        Settings::set('cluster_master_ip', $newMasterIp);
        Settings::set('cluster_master_heartbeat_ip', $newMasterIp);
        Settings::set('cluster_master_last_heartbeat', date('Y-m-d H:i:s'));
        Settings::set('cluster_master_down_alerted', '');
        Settings::set('cluster_master_down_alert_count', '0');

        try {
            Database::update('servers', ['role' => 'slave'], 'is_local = true');
        } catch (\Throwable) {}

        // Close public ports (80/443) — only removes failover-tagged rules
        try {
            $fwResults = FirewallService::closePublicPorts();
            $results['firewall'] = $fwResults;
        } catch (\Throwable $e) {
            $errors[] = 'Firewall: ' . $e->getMessage();
        }

        LogService::log('cluster.failover', 'demote', "Servidor degradado a slave, nuevo master: {$newMasterIp} (puertos 80/443 cerrados)" . (empty($errors) ? '' : ' (con errores: ' . implode(', ', $errors) . ')'));

        if (!self::$quietNotices) {
            NotificationService::send(
                'Failover: Master degradado a Slave',
                "El servidor ha sido degradado a Slave. Nuevo master: {$newMasterIp}. Puertos HTTP/HTTPS cerrados.",
                'failover'
            );
        }

        // Si este nodo estaba aislado como master caducado (fenceStaleMaster), ya es
        // legítimamente slave: se quita la marca y el solo-lectura forzado (el de la
        // réplica lo gestiona PostgreSQL por estar en recuperación).
        if (Settings::get('cluster_fenced', '0') === '1') {
            foreach (PgClusterService::listClusters() as $c) {
                shell_exec('runuser -u postgres -- psql -p ' . (int)$c['port'] . ' -Xc '
                    . escapeshellarg('ALTER SYSTEM RESET default_transaction_read_only') . ' 2>&1');
                shell_exec('runuser -u postgres -- psql -p ' . (int)$c['port'] . ' -Xc '
                    . escapeshellarg('SELECT pg_reload_conf()') . ' 2>&1');
            }
            Settings::set('cluster_fenced', '0');
            $results['unfenced'] = true;
        }
        // El solo-lectura que el guardián de arranque dejó en conf.d (si lo hubo) ya no procede.
        FailoverSafetyService::clearFencedReadOnlyConf();
        // Ya es copia: nada pendiente de reincorporar (aviso permanente del Dashboard y recordatorios).
        FailoverSafetyService::clearRejoinPending();

        // Lo copiado del master se vuelve a apagar (programas parados, crons off) y el
        // Caddyfile vuelve a ser el propio de slave.
        try {
            $results['config_mirror'] = ConfigMirrorService::deactivate();
        } catch (\Throwable $e) {
            $errors[] = 'Config mirror (desactivar): ' . $e->getMessage();
        }

        // Portal de clientes: solo lo sirve el que manda (servicio y ruta de Caddy fuera).
        try {
            $results['portal'] = PortalService::stop();
        } catch (\Throwable $e) {
            $errors[] = 'Portal de clientes (parar): ' . $e->getMessage();
        }

        // Ya es slave legítimo: fuera la marca de apartado y el panel de rescate, y Caddy
        // arrancado como en cualquier slave (antes quedaba parado y el panel sin web).
        if (is_file(FailoverSafetyService::FENCE_FLAG)) {
            self::progress('Quitando el aislamiento: Caddy de slave en marcha, sin panel de rescate');
            @unlink(FailoverSafetyService::FENCE_FLAG);
            shell_exec('php ' . escapeshellarg(dirname(__DIR__, 2) . '/bin/panel-rescue.php') . ' stop 2>&1');
            shell_exec('systemctl start caddy 2>&1');
            $results['caddy'] = trim((string)shell_exec('systemctl is-active caddy 2>/dev/null'));
        }
        // El correo que paró el aislamiento vuelve como réplica (la réplica de buzones lo necesita).
        if ($mail = FailoverSafetyService::resumeMailIntake()) {
            self::progress('Correo en marcha de nuevo como réplica: ' . implode(', ', $mail));
            $results['mail'] = $mail;
        }

        // Pedir al nuevo master su configuración de relevo (quién es principal, modo,
        // titular…): si este nodo estuvo caído, el envío de cuando se promovió el otro pudo
        // agotar sus reintentos, y este nodo seguiría creyéndose el principal: no vigilaría
        // al nuevo master ni le sustituiría si cae.
        try {
            foreach (self::getNodes() as $n) {
                if ((string)parse_url((string)$n['api_url'], PHP_URL_HOST) === $newMasterIp) {
                    $pr = self::callNode((int)$n['id'], 'POST', 'api/cluster/action', ['action' => 'push-failover-config', 'payload' => []]);
                    $results['failover_config'] = !empty($pr['ok']) ? 'pedida al nuevo master' : ('no se pudo pedir: ' . ($pr['error'] ?? '?'));
                    self::progress('Configuración del relevo: ' . $results['failover_config']);
                    break;
                }
            }
        } catch (\Throwable $e) {
            $results['failover_config'] = 'error: ' . $e->getMessage();
        }

        // Scripts de relevo del administrador (/etc/musedock/hooks/demote.d): parar
        // lo que solo debe correr en el master, soltar la IP flotante, etc.
        try {
            $results['hooks'] = RoleHookService::run('demote', ['MUSEDOCK_NEW_MASTER_IP' => $newMasterIp]);
            foreach ($results['hooks'] as $h) {
                if (empty($h['ok'])) {
                    $errors[] = "Hook demote {$h['file']}: " . ($h['skipped'] ?? ('exit ' . ($h['exit_code'] ?? '?')));
                }
            }
        } catch (\Throwable $e) {
            $errors[] = 'Hooks demote: ' . $e->getMessage();
        }

        // Tell all other nodes to reconfigure replication to point to the (restored) master
        self::broadcastReconfigureReplication($newMasterIp);

        return [
            'ok'      => empty($errors),
            'results' => $results,
            'errors'  => $errors,
        ];
    }

    /**
     * Broadcast reconfigure-replication to all other active cluster nodes.
     * Each node will re-run setupPgSlave/setupMysqlSlave pointing to $newMasterIp.
     * If direct call fails, enqueue for retry.
     */
    /**
     * En el nuevo master: crea en cada PostgreSQL (menos el del panel) el slot físico con
     * el nombre que usará el antiguo master al volver como copia (<su host>_<ver><clúster>,
     * ReplicationService::replicaSlotName en ese nodo), con el WAL reservado desde ahora.
     */
    public static function reserveWalForOldMaster(string $oldIp): array
    {
        if (!filter_var($oldIp, FILTER_VALIDATE_IP)) {
            return ['ok' => false, 'skipped' => 'sin IP del antiguo master'];
        }
        $host = '';
        $nodeName = '';
        foreach (self::getNodes() as $n) {
            if ((string)parse_url((string)$n['api_url'], PHP_URL_HOST) !== $oldIp) {
                continue;
            }
            $nodeName = (string)($n['name'] ?? '');
            $r = self::callNode((int)$n['id'], 'POST', 'api/cluster/action', ['action' => 'query-local-state', 'payload' => []]);
            $host = (string)($r['data']['state']['hostname'] ?? '');
            if ($host === '') {
                $meta = json_decode((string)($n['metadata'] ?? ''), true) ?: [];
                $host = (string)($meta['hostname'] ?? '');
            }
            break;
        }
        $label = self::walSlotLabel($host, $nodeName);
        if ($label === '') {
            return ['ok' => false, 'skipped' => "no se sabe el nombre del antiguo master ({$oldIp})"];
        }
        $panelPort = (int)\MuseDockPanel\Env::int('DB_PORT', 5432);
        $done = [];
        foreach (PgClusterService::listClusters() as $c) {
            if ($c['cluster'] === 'panel' || (int)$c['port'] === $panelPort) {
                continue;
            }
            $slot = substr($label . '_' . (int)$c['version'] . preg_replace('/[^a-z0-9]/', '', strtolower((string)$c['cluster'])), 0, 63);
            ReplicationService::queryCluster($c, "SELECT pg_create_physical_replication_slot('{$slot}', true) WHERE NOT EXISTS (SELECT 1 FROM pg_replication_slots WHERE slot_name = '{$slot}')");
            $ok = ReplicationService::queryCluster($c, "SELECT restart_lsn FROM pg_replication_slots WHERE slot_name = '{$slot}'");
            $done[$c['key']] = isset($ok[0][0]) && $ok[0][0] !== '' ? "slot {$slot} desde {$ok[0][0]}" : "slot {$slot}: NO creado";
        }
        self::progress('WAL reservado para el antiguo master: ' . implode('; ', $done));
        return ['ok' => true, 'slots' => $done];
    }

    /**
     * Nombre con el que el antiguo master pedirá su slot (su hostname corto). En un relevo por caída no contesta: se usa el
     * nombre con el que está registrado («mortadelo (10.10.70.1)» → mortadelo). '' = no se sabe.
     */
    public static function walSlotLabel(string $hostname, string $nodeName): string
    {
        $src = $hostname;
        if ($src === '') {
            $src = (string)(preg_split('/[\s(]+/', trim($nodeName))[0] ?? '');
            if (filter_var($src, FILTER_VALIDATE_IP)) {
                return '';
            }
        }
        return strtolower((string)preg_replace('/[^a-z0-9]/i', '', explode('.', $src)[0]));
    }

    /**
     * Aviso al abrir una terminal (VS Code o SSH) cuando este servidor es COPIA: lo que
     * se edite aquí se sobrescribe desde el master. Solo avisa, no bloquea nada. Cuando
     * el servidor manda, el aviso desaparece. Lo llaman la promoción, el paso a copia y
     * el cluster-worker cada minuto (por si el rol cambió de otra forma).
     */
    public static function refreshRoleBanner(): void
    {
        $dir = '/etc/musedock';
        $txt = "{$dir}/role-banner.txt";
        $sh = "{$dir}/role-banner.sh";
        $role = (string)Settings::get('cluster_role', '');
        $fenced = Settings::get('cluster_fenced', '0') === '1' || is_file(FailoverSafetyService::FENCE_FLAG);

        $msg = '';
        if ($fenced) {
            $msg = "⚠ ESTE SERVIDOR ESTÁ APARTADO (no sirve webs ni acepta escrituras).\n"
                 . "  No edites aquí: lo que cambies no llegará a ningún sitio y se sobrescribirá.\n";
        } elseif ($role === 'slave') {
            $mip = (string)Settings::get('cluster_master_ip', '');
            $mname = $mip;
            foreach (self::getNodes() as $n) {
                if ((string)parse_url((string)$n['api_url'], PHP_URL_HOST) === $mip) {
                    $mname = (string)$n['name'];
                }
            }
            $msg = "⚠ ESTE SERVIDOR ES COPIA de " . ($mname !== '' ? $mname : 'otro servidor') . " (manda allí).\n"
                 . "  Lo que edites aquí se sobrescribirá. Edita en el master o pásale el mando a este.\n";
        }

        @mkdir($dir, 0755, true);
        $cur = is_file($txt) ? (string)file_get_contents($txt) : '';
        if ($cur !== $msg) {
            if ($msg === '') {
                @unlink($txt);
            } else {
                file_put_contents($txt, $msg);
                @chmod($txt, 0644);
            }
        }

        // El script que lo enseña (una vez por sesión y solo en terminales interactivas) y
        // los dos enganches: /etc/profile.d (SSH, shells de login) y /etc/bash.bashrc (la
        // terminal de VS Code no es de login y no lee profile.d).
        $script = "# MuseDock: aviso si este servidor es copia o está apartado. Lo gestiona el panel.\n"
            . "case \$- in *i*) ;; *) return 0 2>/dev/null || exit 0 ;; esac\n"
            . "[ -n \"\$MUSEDOCK_ROLE_BANNER\" ] && return 0 2>/dev/null\n"
            . "export MUSEDOCK_ROLE_BANNER=1\n"
            . "if [ -s {$txt} ]; then printf '\\n\\033[1;33m'; cat {$txt}; printf '\\033[0m\\n'; fi\n";
        if (!is_file($sh) || file_get_contents($sh) !== $script) {
            file_put_contents($sh, $script);
            @chmod($sh, 0644);
        }
        $hook = "[ -r {$sh} ] && . {$sh}  # musedock-role-banner";
        $profiled = '/etc/profile.d/zz-musedock-role-banner.sh';
        if (!is_file($profiled) || trim((string)file_get_contents($profiled)) !== $hook) {
            @file_put_contents($profiled, $hook . "\n");
            @chmod($profiled, 0644);
        }
        $bashrc = '/etc/bash.bashrc';
        if (is_file($bashrc) && !str_contains((string)file_get_contents($bashrc), 'musedock-role-banner')) {
            @file_put_contents($bashrc, "\n" . $hook . "\n", FILE_APPEND);
        }
    }

    public static function broadcastReconfigureReplication(string $newMasterIp, array $skipIps = []): void
    {
        $nodes = self::getActiveNodes();
        $myIp = trim((string)shell_exec("hostname -I | awk '{print \$1}'"));

        foreach ($nodes as $node) {
            $nodeUrl = $node['api_url'] ?? '';
            // Skip self (the node that just promoted/demoted)
            if ($myIp && str_contains($nodeUrl, $myIp)) {
                continue;
            }
            // Skip the new master itself (it doesn't need to replicate from itself)
            if (str_contains($nodeUrl, $newMasterIp)) {
                continue;
            }
            // Ni el antiguo master: lo convierte en copia el cambio de rol (demote), con
            // sus comprobaciones, no un aviso.
            $host = (string)parse_url($nodeUrl, PHP_URL_HOST);
            if ($host !== '' && in_array($host, $skipIps, true)) {
                continue;
            }

            // La IP que ese nodo debe usar para replicar es la de ESTE servidor por la ruta
            // hacia él (normalmente la VPN), no "la primera de hostname -I", que suele ser
            // la pública: la réplica por la pública choca con el cortafuegos.
            $nodeHost = (string)parse_url($nodeUrl, PHP_URL_HOST);
            $reachIp = $newMasterIp;
            // Solo si el nuevo master es ESTE servidor (promote): entonces se le da la IP
            // propia por la ruta hacia ese nodo. En un demote el nuevo master es otro y su
            // IP se pasa tal cual (antes se sustituía por la de este servidor: error).
            $isMe = in_array($newMasterIp, preg_split('/\s+/', trim((string)shell_exec('hostname -I 2>/dev/null'))) ?: [], true);
            if ($isMe && $nodeHost !== '' && filter_var($nodeHost, FILTER_VALIDATE_IP)
                && preg_match('/\bsrc\s+(\S+)/', (string)shell_exec('ip route get ' . escapeshellarg($nodeHost) . ' 2>/dev/null'), $rm)
                && filter_var($rm[1], FILTER_VALIDATE_IP)) {
                $reachIp = $rm[1];
            }
            try {
                $result = self::callNode((int)$node['id'], 'POST', 'api/cluster/action', [
                    'action'  => 'reconfigure-replication',
                    'payload' => ['new_master_ip' => $reachIp],
                ]);

                if ($result['ok'] ?? false) {
                    LogService::log('cluster.replication', 'broadcast',
                        "Nodo {$node['name']} reconfigurado → master {$reachIp}");
                } else {
                    LogService::log('cluster.replication', 'broadcast-warn',
                        "Nodo {$node['name']}: " . ($result['error'] ?? json_encode($result['errors'] ?? [])));
                }
            } catch (\Throwable $e) {
                // Do NOT enqueue a blind reconfigure for an unreachable node.
                //
                // An unreachable node here is very likely the OLD MASTER. Queuing
                // "become a slave of the new master" means that the moment it comes
                // back it would rebuild itself from the new master and destroy its
                // own data — data that may contain writes the new master never saw —
                // with no preflight, no backup and no human decision.
                //
                // Rebuilding a recovered old master is a deliberate, preflighted
                // operation (FailoverSafetyService::planRebuildAsSlave). Flag it for
                // the operator instead of doing it behind their back.
                Settings::set('cluster_pending_rebuild_nodes',
                    trim(Settings::get('cluster_pending_rebuild_nodes', '') . ',' . $node['id'], ','));
                LogService::log('cluster.replication', 'broadcast-manual-needed',
                    "Nodo {$node['name']} inalcanzable: NO se reconfigura automaticamente (podria ser el master antiguo "
                    . "y perder datos). Requiere reconstruccion manual revisada: " . $e->getMessage());
            }
        }
    }

    public static function updateEnvRole(string $role): void
    {
        $envFile = (defined('PANEL_ROOT') ? PANEL_ROOT : '/opt/musedock-panel') . '/.env';
        if (!file_exists($envFile)) return;

        $content = file_get_contents($envFile);

        if (preg_match('/^PANEL_ROLE=.*$/m', $content)) {
            $content = preg_replace('/^PANEL_ROLE=.*$/m', "PANEL_ROLE={$role}", $content);
        } else {
            $content .= "\nPANEL_ROLE={$role}\n";
        }

        file_put_contents($envFile, $content);
    }

    // ═══════════════════════════════════════════════════════════
    // ─── Notifications ───────────────────────────────────────
    // ═══════════════════════════════════════════════════════════

    /**
     * Send alert via all configured notification channels.
     * Delegates to the unified NotificationService.
     */
    public static function sendAlert(string $subject, string $message, string $type = ''): void
    {
        NotificationService::send($subject, $message, $type);
    }
}
