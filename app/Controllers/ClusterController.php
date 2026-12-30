<?php
namespace MuseDockPanel\Controllers;

use MuseDockPanel\Database;
use MuseDockPanel\View;
use MuseDockPanel\Flash;
use MuseDockPanel\Settings;
use MuseDockPanel\Env;
use MuseDockPanel\Services\ClusterService;
use MuseDockPanel\Services\FileSyncService;
use MuseDockPanel\Services\MailService;
use MuseDockPanel\Services\ReplicationService;
use MuseDockPanel\Services\LogService;
use MuseDockPanel\Services\SystemService;

class ClusterController
{
    /** True when THIS node is a slave (role from settings, falling back to .env). */
    private function isSlaveNode(): bool
    {
        $role = Settings::get('cluster_role', '');
        if ($role === '' || $role === 'standalone') $role = Env::get('PANEL_ROLE', 'standalone');
        return $role === 'slave';
    }

    /**
     * GET /settings/cluster
     */
    public function index(): void
    {
        $nodes = ClusterService::getNodes();
        $localStatus = [];
        try {
            $localStatus = ClusterService::getLocalStatus();
        } catch (\Throwable) {}

        $queueStats = [];
        try {
            $queueStats = ClusterService::getQueueStats();
        } catch (\Throwable) {}

        $recentQueue = [];
        try {
            $recentQueue = ClusterService::getRecentQueue(20);
        } catch (\Throwable) {}

        $settings = Settings::getAll();

        // Decrypt local token for display
        $localToken = '';
        $rawToken = $settings['cluster_local_token'] ?? '';
        if ($rawToken) {
            $localToken = ReplicationService::decryptPassword($rawToken);
        }

        // Enrich nodes with mute status
        $now = time();
        foreach ($nodes as &$node) {
            $mutedUntil = Settings::get("cluster_node_{$node['id']}_muted_until", '');
            $node['alerts_muted'] = ($mutedUntil && strtotime($mutedUntil) > $now);
            $node['tls_summary'] = ClusterService::getNodeTlsSummary($node);
        }
        unset($node);

        // Failover data
        $failoverConfig = [];
        $failoverStatus = [];
        $failoverServers = [];
        $cfAccounts = [];
        try {
            $failoverConfig = \MuseDockPanel\Services\FailoverService::getConfig();
            $failoverStatus = \MuseDockPanel\Services\FailoverService::getStatusSummary();
            $failoverServers = \MuseDockPanel\Services\FailoverService::getServers();
            $cfAccounts = \MuseDockPanel\Services\CloudflareService::getConfiguredAccounts();
        } catch (\Throwable $e) {
            error_log("Failover data load error: " . $e->getMessage());
        }

        View::render('settings/cluster', [
            'layout'         => 'main',
            'pageTitle'      => 'Cluster',
            'nodes'          => $nodes,
            'localStatus'    => $localStatus,
            'queueStats'     => $queueStats,
            'recentQueue'    => $recentQueue,
            'settings'       => $settings,
            'localToken'     => $localToken,
            'failoverConfig'  => $failoverConfig,
            'failoverStatus'  => $failoverStatus,
            'failoverServers' => $failoverServers,
            'cfAccounts'      => $cfAccounts,
            'filesyncRsyncDefaultExcludes' => FileSyncService::getRsyncDefaultExcludes(),
            'filesyncLsyncdDefaultExcludes' => FileSyncService::getLsyncdDefaultExcludes(),
        ]);
    }

    /**
     * POST /settings/cluster/add-node
     */
    public function addNode(): void
    {
        View::verifyCsrf();

        $name   = trim($_POST['node_name'] ?? '');
        $apiUrl = trim($_POST['api_url'] ?? '');
        $token  = trim($_POST['auth_token'] ?? '');
        $tlsPin = trim($_POST['tls_pin'] ?? '');
        $tlsCaFile = trim($_POST['tls_ca_file'] ?? '');

        if ($name === '' || $apiUrl === '' || $token === '') {
            Flash::set('error', 'Todos los campos son obligatorios');
            header('Location: /settings/cluster#nodos');
            exit;
        }

        if (!filter_var($apiUrl, FILTER_VALIDATE_URL)) {
            Flash::set('error', 'URL de API no valida');
            header('Location: /settings/cluster#nodos');
            exit;
        }
        if ($tlsPin !== '' && !$this->isValidTlsPin($tlsPin)) {
            Flash::set('error', 'TLS pin no valido (usa formato sha256//...)');
            header('Location: /settings/cluster#nodos');
            exit;
        }
        if ($tlsCaFile !== '' && (!is_file($tlsCaFile) || !is_readable($tlsCaFile))) {
            Flash::set('error', 'Ruta CA no valida o no legible en este servidor.');
            header('Location: /settings/cluster#nodos');
            exit;
        }

        $tlsContext = [
            'metadata' => [
                'tls_pin' => $tlsPin,
                'tls_ca_file' => $tlsCaFile,
            ],
        ];

        // Test connection before saving
        $testResult = ClusterService::callNodeDirect($apiUrl, $token, 'POST', 'api/cluster/action', [
            'action' => 'test-connection',
        ], 30, $tlsContext);

        if (!$testResult['ok']) {
            Flash::set('error', 'No se pudo conectar al nodo: ' . ($testResult['error'] ?? 'Error desconocido'));
            header('Location: /settings/cluster#nodos');
            exit;
        }

        // Parse services from checkboxes (default to ["web"] if none selected)
        $services = $_POST['services'] ?? ['web'];
        $validServices = array_intersect($services, ['web', 'mail']);
        if (empty($validServices)) $validServices = ['web'];

        $id = ClusterService::addNode($name, $apiUrl, $token, array_values($validServices), [
            'tls_pin' => $tlsPin,
            'tls_ca_file' => $tlsCaFile,
        ]);
        LogService::log('cluster.node', 'add', "Nodo anadido: {$name} ({$apiUrl}), servicios: " . implode(',', $validServices) . ", ID: {$id}");
        Flash::set('success', "Nodo '{$name}' anadido correctamente");
        header('Location: /settings/cluster#nodos');
        exit;
    }

    /**
     * POST /settings/cluster/update-node
     */
    public function updateNode(): void
    {
        View::verifyCsrf();

        $id     = (int)($_POST['node_id'] ?? 0);
        $name   = trim($_POST['node_name'] ?? '');
        $apiUrl = trim($_POST['api_url'] ?? '');
        $token  = trim($_POST['auth_token'] ?? '');

        if ($id < 1) {
            Flash::set('error', 'ID de nodo no valido');
            header('Location: /settings/cluster#nodos');
            exit;
        }

        $node = ClusterService::getNode($id);
        if (!$node) {
            Flash::set('error', 'Nodo no encontrado');
            header('Location: /settings/cluster#nodos');
            exit;
        }

        $data = [];
        if ($name !== '') $data['name'] = $name;
        if ($apiUrl !== '') $data['api_url'] = $apiUrl;
        if ($token !== '') $data['auth_token'] = $token;
        if (array_key_exists('tls_pin', $_POST) || array_key_exists('tls_ca_file', $_POST)) {
            $tlsPin = trim($_POST['tls_pin'] ?? '');
            $tlsCaFile = trim($_POST['tls_ca_file'] ?? '');
            if ($tlsPin !== '' && !$this->isValidTlsPin($tlsPin)) {
                Flash::set('error', 'TLS pin no valido (usa formato sha256//...)');
                header('Location: /settings/cluster#nodos');
                exit;
            }
            if ($tlsCaFile !== '' && (!is_file($tlsCaFile) || !is_readable($tlsCaFile))) {
                Flash::set('error', 'Ruta CA no valida o no legible en este servidor.');
                header('Location: /settings/cluster#nodos');
                exit;
            }
            $meta = json_decode($node['metadata'] ?? '{}', true);
            $meta = is_array($meta) ? $meta : [];
            $meta['tls_pin'] = $tlsPin;
            $meta['tls_ca_file'] = $tlsCaFile;
            if ($meta['tls_pin'] === '') unset($meta['tls_pin']);
            if ($meta['tls_ca_file'] === '') unset($meta['tls_ca_file']);
            $data['metadata'] = json_encode($meta, JSON_UNESCAPED_SLASHES);
        }

        if (!empty($data)) {
            ClusterService::updateNode($id, $data);
            LogService::log('cluster.node', 'update', "Nodo actualizado: ID {$id}");
            Flash::set('success', 'Nodo actualizado correctamente');
        }

        header('Location: /settings/cluster#nodos');
        exit;
    }

    /**
     * POST /settings/cluster/toggle-node-service (JSON)
     * Toggle a service (web/mail) on a node.
     */
    public function toggleNodeService(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');

        $nodeId  = (int)($_POST['node_id'] ?? 0);
        $service = trim($_POST['service'] ?? '');

        if (!$nodeId || !in_array($service, ['web', 'mail'])) {
            echo json_encode(['ok' => false, 'error' => 'Parametros invalidos']);
            exit;
        }

        $node = ClusterService::getNode($nodeId);
        if (!$node) {
            echo json_encode(['ok' => false, 'error' => 'Nodo no encontrado']);
            exit;
        }

        $services = json_decode($node['services'] ?? '["web"]', true) ?: ['web'];
        $isRemoving = in_array($service, $services);
        $confirmed = !empty($_POST['confirmed']);

        if ($isRemoving) {
            // Check for active data before removing — require confirmation
            if (!$confirmed) {
                $count = 0;
                $label = '';
                if ($service === 'web') {
                    $row = Database::fetchOne("SELECT COUNT(*) AS cnt FROM hosting_accounts WHERE status != 'deleted'");
                    $count = (int)($row['cnt'] ?? 0);
                    $label = $count . ' hosting(s) activo(s)';
                } elseif ($service === 'mail') {
                    $row = Database::fetchOne("SELECT COUNT(*) AS cnt FROM mail_domains WHERE mail_node_id = :nid", ['nid' => $nodeId]);
                    $count = (int)($row['cnt'] ?? 0);
                    $label = $count . ' dominio(s) de correo';
                }
                if ($count > 0) {
                    echo json_encode([
                        'ok' => false,
                        'confirm_required' => true,
                        'count' => $count,
                        'label' => $label,
                        'service' => $service,
                        'message' => "Este nodo tiene {$label}.",
                    ]);
                    exit;
                }
            }

            $services = array_values(array_diff($services, [$service]));
            if (empty($services)) {
                echo json_encode(['ok' => false, 'error' => 'El nodo debe tener al menos un servicio']);
                exit;
            }
        } else {
            // Activating a service — verify prerequisites
            if ($service === 'mail') {
                // Check if the mail stack is installed on this node
                $token = \MuseDockPanel\Services\ReplicationService::decryptPassword($node['auth_token'] ?? '');
                $configured = false;
                try {
                    $check = ClusterService::callNodeDirect($node['api_url'], $token, 'POST', 'api/cluster/action', [
                        'action' => 'mail_check_configured',
                        'payload' => [],
                    ], 10, [
                        'metadata' => $node['metadata'] ?? null,
                    ]);
                    $configured = !empty($check['data']['configured']);
                } catch (\Exception $e) {
                    // Node unreachable — can't verify
                }

                if (!$configured) {
                    echo json_encode([
                        'ok' => false,
                        'setup_required' => true,
                        'error' => 'El stack de mail no esta instalado en este nodo. Configuralo primero desde Mail → Configurar Nodo de Mail.',
                    ]);
                    exit;
                }
            }

            $services[] = $service;
        }

        ClusterService::updateNode($nodeId, ['services' => json_encode(array_values($services))]);
        LogService::log('cluster.node', 'services-changed', "Servicios del nodo {$node['name']} actualizados: " . json_encode($services));

        echo json_encode(['ok' => true, 'services' => array_values($services)]);
        exit;
    }

    /**
     * POST /settings/cluster/remove-node/{id}
     */
    public function removeNode(): void
    {
        View::verifyCsrf();

        $id = (int)($_REQUEST['id'] ?? $_POST['node_id'] ?? 0);
        if ($id < 1) {
            Flash::set('error', 'ID de nodo no valido');
            header('Location: /settings/cluster#nodos');
            exit;
        }

        // Verify admin password
        $password = $_POST['password'] ?? '';
        $adminId = $_SESSION['panel_user']['id'] ?? 0;
        if (!$adminId || !$password) {
            Flash::set('error', 'Contraseña requerida para eliminar un nodo');
            header('Location: /settings/cluster#nodos');
            exit;
        }
        $admin = Database::fetchOne("SELECT password_hash FROM panel_admins WHERE id = :id", ['id' => $adminId]);
        if (!$admin || !password_verify($password, $admin['password_hash'])) {
            Flash::set('error', 'Contraseña incorrecta');
            header('Location: /settings/cluster#nodos');
            exit;
        }

        $node = ClusterService::getNode($id);
        if (!$node) {
            Flash::set('error', 'Nodo no encontrado');
            header('Location: /settings/cluster#nodos');
            exit;
        }

        $name = $node['name'];
        ClusterService::removeNode($id);
        LogService::log('cluster.node', 'remove', "Nodo eliminado: {$name}, ID: {$id}");
        Flash::set('success', "Nodo '{$name}' eliminado correctamente");
        header('Location: /settings/cluster#nodos');
        exit;
    }

    /**
     * POST /settings/cluster/test-node (JSON response)
     */
    public function testNode(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');

        $apiUrl = trim($_POST['api_url'] ?? '');
        $token  = trim($_POST['auth_token'] ?? '');
        $tlsPin = trim($_POST['tls_pin'] ?? '');
        $tlsCaFile = trim($_POST['tls_ca_file'] ?? '');

        if (!$apiUrl || !$token) {
            echo json_encode(['ok' => false, 'message' => 'URL y token son obligatorios']);
            exit;
        }
        if ($tlsPin !== '' && !$this->isValidTlsPin($tlsPin)) {
            echo json_encode(['ok' => false, 'message' => 'TLS pin no valido (usa formato sha256//...)']);
            exit;
        }
        if ($tlsCaFile !== '' && (!is_file($tlsCaFile) || !is_readable($tlsCaFile))) {
            echo json_encode(['ok' => false, 'message' => 'Ruta CA no valida o no legible en este servidor.']);
            exit;
        }

        $tlsContext = [
            'metadata' => [
                'tls_pin' => $tlsPin,
                'tls_ca_file' => $tlsCaFile,
            ],
        ];

        // Test basic connection
        $testResult = ClusterService::callNodeDirect($apiUrl, $token, 'POST', 'api/cluster/action', [
            'action' => 'test-connection',
        ], 30, $tlsContext);

        if (!$testResult['ok']) {
            echo json_encode(['ok' => false, 'message' => 'No se pudo conectar: ' . ($testResult['error'] ?? 'Error')]);
            exit;
        }

        // Get remote status
        $statusResult = ClusterService::callNodeDirect($apiUrl, $token, 'GET', 'api/cluster/status', [], 30, $tlsContext);
        $remoteStatus = $statusResult['data']['data'] ?? $statusResult['data'] ?? [];

        echo json_encode([
            'ok'      => true,
            'message' => 'Conexion exitosa',
            'remote'  => $remoteStatus,
        ]);
        exit;
    }

    /**
     * GET /settings/cluster/node-status (JSON for AJAX polling)
     */
    /**
     * POST /settings/cluster/mail-replication/setup (JSON)
     * Configure real mailbox replication (Dovecot dsync) between this node and a
     * partner mail node so email survives a failover. dry_run=1 previews.
     */
    public function mailReplicationSetup(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');
        $nodeId = (int)($_POST['node_id'] ?? 0);
        $dryRun = ($_POST['dry_run'] ?? '') === '1';
        if ($nodeId < 1) {
            echo json_encode(['ok' => false, 'error' => 'Nodo pareja no especificado']);
            exit;
        }
        $result = \MuseDockPanel\Services\MailReplicationService::setupPair($nodeId, $dryRun);
        if (!$dryRun && !empty($result['ok'])) {
            LogService::log('mail.replication', 'setup', "Replicacion de correo configurada con nodo #{$nodeId}");
        }
        echo json_encode($result);
        exit;
    }

    /**
     * GET /settings/cluster/mail-replication/status (JSON)
     */
    public function mailReplicationStatus(): void
    {
        header('Content-Type: application/json');
        echo json_encode(\MuseDockPanel\Services\MailReplicationService::status());
        exit;
    }

    /**
     * POST /settings/cluster/failover/preflight-promote (JSON)
     * Read-only: can this node be promoted safely right now? Checks whether the
     * old master is really fenced, so we never create two writable masters.
     */
    public function preflightPromote(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');

        $oldMasterIp = trim($_POST['old_master_ip'] ?? '') ?: (string)Settings::get('cluster_master_ip', '');
        if ($oldMasterIp === '') {
            echo json_encode(['ok' => false, 'error' => 'No hay IP del master antiguo configurada']);
            exit;
        }
        $fence = \MuseDockPanel\Services\FailoverSafetyService::fenceOldMaster($oldMasterIp, false);
        $pgPlan = \MuseDockPanel\Services\FailoverSafetyService::promoteAllPgClusters(true);
        $myPlan = \MuseDockPanel\Services\FailoverSafetyService::promoteMysqlPersistent(true);

        echo json_encode([
            'ok'      => true,
            'fencing' => $fence,
            'pg_plan' => $pgPlan,
            'mysql_plan' => $myPlan,
            'can_promote' => !empty($fence['fenced']),
        ]);
        exit;
    }

    /**
     * POST /settings/cluster/failover/plan-rebuild (JSON)
     * Read-only plan for rebuilding this (recovered old master) as a slave of the
     * current master. Never executes.
     */
    public function planRebuild(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');

        $newMasterIp = trim($_POST['new_master_ip'] ?? '') ?: (string)Settings::get('cluster_master_ip', '');
        echo json_encode(\MuseDockPanel\Services\FailoverSafetyService::planRebuildAsSlave($newMasterIp));
        exit;
    }

    /**
     * POST /settings/cluster/failover/preflight-switchover (JSON)
     * Read-only: is it safe to switch the master role back to a target node?
     */
    public function preflightSwitchover(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');

        $nodeId = (int)($_POST['node_id'] ?? 0);
        if ($nodeId < 1) {
            echo json_encode(['ok' => false, 'error' => 'Nodo no especificado']);
            exit;
        }
        echo json_encode(\MuseDockPanel\Services\FailoverSafetyService::preflightSwitchover($nodeId));
        exit;
    }

    /**
     * GET /settings/cluster/caddy-audit (JSON)
     *
     * Compare every node's Caddy binary against the master's. DNS provider
     * modules (cloudflare, route53, …) are compiled INTO the binary, so they
     * never arrive via DB replication or lsyncd: a stock Caddy on a new slave
     * looks healthy but cannot issue DNS-01 certificates on failover. This makes
     * that drift visible. Read-only — it never modifies a binary.
     */
    public function caddyAudit(): void
    {
        header('Content-Type: application/json');
        echo json_encode(['ok' => true] + \MuseDockPanel\Services\CaddyBinaryService::auditNodes());
        exit;
    }

    /**
     * POST /settings/cluster/caddy-sync-modules (JSON)
     * Build the master's missing Caddy DNS modules into a node (via xcaddy on
     * that node). Supports dry_run=1 to preview without touching anything.
     */
    public function caddySyncModules(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');

        $nodeId = (int)($_POST['node_id'] ?? 0);
        $dryRun = ($_POST['dry_run'] ?? '') === '1';
        if ($nodeId < 1) {
            echo json_encode(['ok' => false, 'error' => 'Nodo no especificado']);
            exit;
        }

        $result = \MuseDockPanel\Services\CaddyBinaryService::syncModulesToNode($nodeId, $dryRun);
        if (!$dryRun && !empty($result['ok'])) {
            LogService::log('cluster.caddy', 'sync-modules', "Compilación de módulos DNS iniciada en el nodo #{$nodeId}");
        }
        echo json_encode($result);
        exit;
    }

    /**
     * POST /settings/cluster/caddy-sync-status (JSON)
     * Poll the async Caddy module build on a node (see syncModulesToNode). The
     * build runs for minutes on the node; this returns fast on each poll.
     */
    public function caddySyncStatus(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');
        $nodeId = (int)($_POST['node_id'] ?? 0);
        $tasks = $_POST['tasks'] ?? [];
        if (!is_array($tasks)) { $tasks = json_decode((string)$tasks, true) ?: []; }
        if ($nodeId < 1) { echo json_encode(['ok' => false, 'error' => 'Nodo no especificado']); exit; }
        echo json_encode(\MuseDockPanel\Services\CaddyBinaryService::moduleBuildStatus($nodeId, $tasks));
        exit;
    }

    public function nodeStatus(): void
    {
        header('Content-Type: application/json');

        $nodes = ClusterService::getNodes();
        $nodesData = [];

        foreach ($nodes as $node) {
            $result = ClusterService::sendHeartbeat((int)$node['id']);
            $currentNode = ClusterService::getNode((int)$node['id']) ?: $node;
            $nodesData[] = [
                'id'           => $node['id'],
                'name'         => $node['name'],
                'api_url'      => $node['api_url'],
                'status'       => $result['ok'] ? 'online' : 'offline',
                'role'         => $result['data']['role'] ?? $node['role'] ?? 'unknown',
                'last_seen_at' => $result['ok'] ? date('Y-m-d H:i:s') : ($node['last_seen_at'] ?? null),
                'error'        => $result['error'] ?? '',
                'tls'          => ClusterService::getNodeTlsSummary($currentNode),
            ];
        }

        $localStatus = [];
        try {
            $localStatus = ClusterService::getLocalStatus();
        } catch (\Throwable) {}

        // Master monitoring info (for slaves)
        $masterInfo = null;
        $masterIp = Settings::get('cluster_master_ip', '');
        if ($masterIp) {
            $masterLastHb = Settings::get('cluster_master_last_heartbeat', '');
            $masterInfo = [
                'ip'             => $masterIp,
                'last_heartbeat' => $masterLastHb,
                'age_seconds'    => $masterLastHb ? (time() - strtotime($masterLastHb)) : null,
            ];
        }

        echo json_encode([
            'ok'          => true,
            'nodes'       => $nodesData,
            'local'       => $localStatus,
            'queue_stats' => ClusterService::getQueueStats(),
            'master_info' => $masterInfo,
            'timestamp'   => date('Y-m-d H:i:s'),
        ], JSON_PRETTY_PRINT);
        exit;
    }

    /**
     * GET /settings/cluster/node-status-quick?node_id=X (JSON)
     * Returns node data from DB instantly (no heartbeat/ping).
     */
    public function nodeStatusQuick(): void
    {
        header('Content-Type: application/json');

        $nodeId = (int)($_GET['node_id'] ?? 0);
        if ($nodeId < 1) {
            echo json_encode(['ok' => false, 'error' => 'Node ID requerido']);
            exit;
        }

        $node = ClusterService::getNode($nodeId);
        if (!$node) {
            echo json_encode(['ok' => false, 'error' => 'Nodo no encontrado']);
            exit;
        }

        $lastSeen = $node['last_seen_at'] ?? null;
        $age = $lastSeen ? (time() - strtotime($lastSeen)) : null;

        $mutedUntil = Settings::get("cluster_node_{$nodeId}_muted_until", '');
        $isMuted = ($mutedUntil && strtotime($mutedUntil) > time());

        echo json_encode([
            'ok'             => true,
            'id'             => $node['id'],
            'name'           => $node['name'],
            'api_url'        => $node['api_url'],
            'status'         => $node['status'] ?? 'offline',
            'role'           => $node['role'] ?? 'unknown',
            'last_seen_at'   => $lastSeen,
            'age_seconds'    => $age,
            'sync_lag'       => (int)($node['sync_lag_seconds'] ?? 0),
            'alerts_muted'   => $isMuted,
            'tls'            => ClusterService::getNodeTlsSummary($node),
        ]);
        exit;
    }

    /**
     * GET /settings/cluster/ping-node?node_id=X (JSON)
     * Performs a live heartbeat to a single node (may be slow if offline).
     */
    public function pingNode(): void
    {
        header('Content-Type: application/json');

        $nodeId = (int)($_GET['node_id'] ?? 0);
        if ($nodeId < 1) {
            echo json_encode(['ok' => false, 'error' => 'Node ID requerido']);
            exit;
        }

        $node = ClusterService::getNode($nodeId);
        if (!$node) {
            echo json_encode(['ok' => false, 'error' => 'Nodo no encontrado']);
            exit;
        }

        $result = ClusterService::sendHeartbeat($nodeId);

        echo json_encode([
            'ok'           => $result['ok'],
            'status'       => $result['ok'] ? 'online' : 'offline',
            'role'         => $result['data']['role'] ?? $node['role'] ?? 'unknown',
            'last_seen_at' => $result['ok'] ? date('Y-m-d H:i:s') : ($node['last_seen_at'] ?? null),
            'error'        => $result['error'] ?? '',
            'response_ms'  => $result['data']['response_ms'] ?? null,
        ]);
        exit;
    }

    /**
     * POST /settings/cluster/process-queue
     */
    public function processQueue(): void
    {
        View::verifyCsrf();

        $results = ClusterService::processQueue();
        $ok = 0;
        $fail = 0;
        foreach ($results as $r) {
            if ($r['ok']) $ok++;
            else $fail++;
        }

        LogService::log('cluster.queue', 'process', "Procesados: {$ok} OK, {$fail} fallidos");

        if ($fail > 0) {
            Flash::set('warning', "Cola procesada: {$ok} completados, {$fail} fallidos");
        } elseif ($ok > 0) {
            Flash::set('success', "Cola procesada: {$ok} elementos completados");
        } else {
            Flash::set('info', 'No habia elementos pendientes en la cola');
        }

        header('Location: /settings/cluster#cola');
        exit;
    }

    // ─── Cambio de rol planificado (RoleSwitchService) ───────────────

    private function jsonOut(array $d): void
    {
        header('Content-Type: application/json');
        echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    private function adminPasswordOk(string $password): bool
    {
        $id = (int)($_SESSION['panel_user']['id'] ?? 0);
        $a = $id > 0 ? \MuseDockPanel\Database::fetchOne('SELECT password_hash FROM panel_admins WHERE id = :id', ['id' => $id]) : null;
        return $a && password_verify($password, (string)$a['password_hash']);
    }

    /** Nodo master visto desde un slave (el de la IP de la que replica). */
    private function masterNodeFromSlave(): ?array
    {
        $ip = \MuseDockPanel\Settings::get('repl_remote_ip', '') ?: \MuseDockPanel\Settings::get('cluster_master_heartbeat_ip', '');
        foreach (\MuseDockPanel\Services\ClusterService::getNodes() as $n) {
            if ($ip !== '' && str_contains((string)$n['api_url'], '//' . $ip . ':')) {
                return $n;
            }
        }
        return null;
    }

    /** GET /settings/cluster/role-switch/preflight?node=ID (master) */
    public function roleSwitchPreflight(): void
    {
        $this->jsonOut(\MuseDockPanel\Services\RoleSwitchService::preflight((int)($_GET['node'] ?? 0)));
    }

    /** POST /settings/cluster/role-switch/dns-plan: from, to → tarea (se sigue con role-switch/status). */
    public function roleSwitchDnsPlan(): void
    {
        View::verifyCsrf();
        $this->jsonOut(\MuseDockPanel\Services\RoleSwitchService::startDnsPlan((string)($_POST['from'] ?? ''), (string)($_POST['to'] ?? '')));
    }

    /** GET /settings/cluster/role-switch/active: el cambio de rol en curso o reciente (para el Dashboard). */
    public function roleSwitchActive(): void
    {
        $this->jsonOut(['ok' => true, 'task' => \MuseDockPanel\Services\RoleSwitchService::activeTask()]);
    }

    /** GET /settings/cluster/nodes-overview: qué copia guarda cada nodo (en el master). */
    public function nodesOverview(): void
    {
        $this->jsonOut(\MuseDockPanel\Services\RoleSwitchService::nodesOverview());
    }

    /** POST /settings/cluster/role-switch/start: node (en el master), admin_password */
    public function roleSwitchStart(): void
    {
        View::verifyCsrf();
        if (!$this->adminPasswordOk((string)($_POST['admin_password'] ?? ''))) {
            $this->jsonOut(['ok' => false, 'error' => 'Contraseña de administrador incorrecta.']);
        }
        $who = (string)($_SESSION['panel_user']['username'] ?? 'admin');
        if (\MuseDockPanel\Settings::get('cluster_role', '') === 'slave') {
            // Desde un slave: pedir al master que me pase el mando a mí.
            $m = $this->masterNodeFromSlave();
            if (!$m) {
                $this->jsonOut(['ok' => false, 'error' => 'Este slave no tiene registrado a su master como nodo (Ajustes → Cluster → Nodos).']);
            }
            $r = \MuseDockPanel\Services\ClusterService::callNode((int)$m['id'], 'POST', 'api/cluster/action', ['action' => 'role-switch-request', 'payload' => []]);
            $res = $r['data']['result'] ?? [];
            $this->jsonOut(!empty($res['ok']) ? ['ok' => true, 'task' => $res['task'], 'remote' => (int)$m['id']]
                : ['ok' => false, 'error' => $res['error'] ?? $r['error'] ?? 'el master no respondió', 'preflight' => $res['preflight'] ?? null]);
        }
        $this->jsonOut(\MuseDockPanel\Services\RoleSwitchService::start((int)($_POST['node'] ?? 0), $who));
    }

    /** GET /settings/cluster/role-switch/status?task=…[&remote=ID] */
    public function roleSwitchStatus(): void
    {
        $task = (string)($_GET['task'] ?? '');
        $remote = (int)($_GET['remote'] ?? 0);
        if ($remote > 0) {
            $r = \MuseDockPanel\Services\ClusterService::callNode($remote, 'POST', 'api/cluster/action', ['action' => 'role-switch-status', 'payload' => ['task' => $task]]);
            $this->jsonOut(is_array($r['data']['result'] ?? null) ? $r['data']['result'] : ['state' => 'unknown', 'error' => $r['error'] ?? 'sin respuesta', 'steps' => []]);
        }
        $this->jsonOut(\MuseDockPanel\Services\RoleSwitchService::status($task));
    }

    /**
     * POST /settings/cluster/promote
     */
    public function promoteLocal(): void
    {
        View::verifyCsrf();

        $result = ClusterService::promoteToMaster();
        if ($result['ok']) {
            Flash::set('success', 'Servidor promovido a Master correctamente');
        } else {
            Flash::set('error', 'Error al promover: ' . implode(', ', $result['errors'] ?? ['Error desconocido']));
        }

        header('Location: /settings/cluster');
        exit;
    }

    /**
     * POST /settings/cluster/demote
     */
    public function demoteLocal(): void
    {
        View::verifyCsrf();

        $newMasterIp = trim($_POST['new_master_ip'] ?? '');
        if (!filter_var($newMasterIp, FILTER_VALIDATE_IP)) {
            Flash::set('error', 'IP del nuevo master no valida');
            header('Location: /settings/cluster');
            exit;
        }

        $result = ClusterService::demoteToSlave($newMasterIp);
        if ($result['ok']) {
            Flash::set('success', 'Servidor degradado a Slave correctamente');
        } else {
            Flash::set('error', 'Error al degradar: ' . implode(', ', $result['errors'] ?? ['Error desconocido']));
        }

        header('Location: /settings/cluster');
        exit;
    }

    /**
     * POST /cluster/rejoin — el botón «Reincorporar como copia» del aviso rojo de un servidor apartado. Lanza en segundo plano
     * la reincorporación al nuevo master (la hace sola cluster-switch demote) y vuelve a la página de origen.
     */
    public function rejoinLocal(): void
    {
        View::verifyCsrf();
        $r = \MuseDockPanel\Services\FailoverSafetyService::startRejoinInBackground();
        Flash::set($r['ok'] ? 'success' : 'error', $r['message']);
        $back = (string)($_SERVER['HTTP_REFERER'] ?? '');
        $path = (string)(parse_url($back, PHP_URL_PATH) ?: '/');
        header('Location: ' . (str_starts_with($path, '/') && !str_starts_with($path, '//') ? $path : '/'));
        exit;
    }

    /**
     * POST /settings/cluster/generate-token (JSON response)
     */
    public function generateToken(): void
    {
        header('Content-Type: application/json');

        $token = ClusterService::generateToken();
        echo json_encode(['ok' => true, 'token' => $token]);
        exit;
    }

    /**
     * POST /settings/cluster/save-settings
     */
    public function saveSettings(): void
    {
        View::verifyCsrf();

        // Local token
        $localToken = trim($_POST['cluster_local_token'] ?? '');
        if ($localToken !== '') {
            Settings::set('cluster_local_token', ReplicationService::encryptPassword($localToken));
        }

        // Cluster role
        $clusterRole = $_POST['cluster_role'] ?? 'standalone';
        if (in_array($clusterRole, ['standalone', 'master', 'slave'], true)) {
            Settings::set('cluster_role', $clusterRole);
            // Also update PANEL_ROLE in .env so API reports correct role
            ClusterService::updateEnvRole($clusterRole);
        }

        // Intervals
        Settings::set('cluster_heartbeat_interval', (string)(int)($_POST['cluster_heartbeat_interval'] ?? 30));
        Settings::set('cluster_unreachable_timeout', (string)(int)($_POST['cluster_unreachable_timeout'] ?? 300));

        // Slave notification preferences
        Settings::set('cluster_slave_notify_email', isset($_POST['cluster_slave_notify_email']) ? '1' : '0');
        Settings::set('cluster_slave_notify_telegram', isset($_POST['cluster_slave_notify_telegram']) ? '1' : '0');
        Settings::set('cluster_auto_failover', isset($_POST['cluster_auto_failover']) ? '1' : '0');

        LogService::log('cluster.settings', 'save', 'Configuracion del cluster guardada');
        Flash::set('success', 'Configuracion del cluster guardada');
        header('Location: /settings/cluster#configuracion');
        exit;
    }

    /**
     * POST /settings/cluster/save-setting (AJAX, single key-value)
     */
    public function saveSetting(): void
    {
        header('Content-Type: application/json');
        View::verifyCsrf();

        $key = trim($_POST['key'] ?? '');
        $value = trim($_POST['value'] ?? '');

        $allowed = ['cluster_auto_failover'];
        if (!in_array($key, $allowed, true)) {
            echo json_encode(['ok' => false, 'error' => 'Setting not allowed']);
            return;
        }

        Settings::set($key, $value);
        echo json_encode(['ok' => true]);
    }

    /**
     * GET /settings/cluster/config-mirror (JSON): la copia de configuración en cada nodo.
     */
    public function configMirrorStatus(): void
    {
        header('Content-Type: application/json');
        $out = [];
        foreach (ClusterService::getNodes() as $n) {
            $row = ['id' => (int)$n['id'], 'name' => (string)$n['name']];
            try {
                $r = ClusterService::callNode((int)$n['id'], 'POST', 'api/cluster/action', ['action' => 'config-mirror-status', 'payload' => []]);
                $d = $r['data'] ?? [];
                $row += !empty($r['ok']) && !empty($d['ok'])
                    ? ['role' => $d['role'] ?? '?', 'enabled' => !empty($d['enabled']), 'last_run' => $d['last_run'] ?? null]
                    : ['error' => (string)($d['error'] ?? $r['error'] ?? 'sin respuesta') . ' (¿panel del nodo anterior a 1.0.356?)'];
            } catch (\Throwable $e) {
                $row['error'] = $e->getMessage();
            }
            $out[] = $row;
        }
        echo json_encode(['ok' => true, 'local_role' => Settings::get('cluster_role', 'standalone'), 'nodes' => $out], JSON_UNESCAPED_UNICODE);
        exit;
    }

    /**
     * POST /settings/cluster/config-mirror (JSON): activar o desactivar la copia de
     * configuración en un nodo. Exige la contraseña del administrador.
     */
    public function configMirrorSet(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');
        $adminId = (int)($_SESSION['panel_user']['id'] ?? 0);
        $admin = $adminId ? Database::fetchOne('SELECT password_hash FROM panel_admins WHERE id = :id', ['id' => $adminId]) : null;
        if (!$admin || !password_verify((string)($_POST['admin_password'] ?? ''), (string)$admin['password_hash'])) {
            echo json_encode(['ok' => false, 'error' => 'Contraseña de administrador incorrecta.']);
            exit;
        }
        $nodeId = (int)($_POST['node_id'] ?? 0);
        $node = $nodeId ? ClusterService::getNode($nodeId) : null;
        if (!$node) {
            echo json_encode(['ok' => false, 'error' => 'Nodo no encontrado.']);
            exit;
        }
        $on = ($_POST['enabled'] ?? '') === '1';
        $r = ClusterService::callNode($nodeId, 'POST', 'api/cluster/action', ['action' => 'config-mirror-set', 'payload' => ['enabled' => $on]]);
        $d = $r['data'] ?? [];
        $ok = !empty($r['ok']) && !empty($d['ok']);
        LogService::log('cluster.mirror', (string)$node['name'], 'Copia de configuración ' . ($on ? 'activada' : 'desactivada') . ' desde el panel' . ($ok ? '' : ' (FALLO)'));
        echo json_encode($ok ? ['ok' => true, 'message' => (string)($d['message'] ?? 'Hecho'), 'issues' => $d['issues'] ?? []]
            : ['ok' => false, 'error' => (string)($d['error'] ?? $r['error'] ?? 'El nodo no respondió')], JSON_UNESCAPED_UNICODE);
        exit;
    }

    /**
     * POST /settings/cluster/verify-admin-password (JSON)
     */
    public function verifyAdminPassword(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');

        $password = $_POST['password'] ?? '';
        $adminId = $_SESSION['panel_user']['id'] ?? 0;

        if (!$adminId || !$password) {
            echo json_encode(['ok' => false]);
            exit;
        }

        $admin = Database::fetchOne('SELECT password_hash FROM panel_admins WHERE id = :id', ['id' => $adminId]);
        if ($admin && password_verify($password, $admin['password_hash'])) {
            echo json_encode(['ok' => true]);
        } else {
            echo json_encode(['ok' => false]);
        }
        exit;
    }

    /**
     * POST /settings/cluster/clean-queue
     */
    public function cleanQueue(): void
    {
        View::verifyCsrf();

        $type = $_POST['type'] ?? 'completed';

        if ($type === 'failed') {
            $deleted = ClusterService::cleanFailedItems();
            LogService::log('cluster.queue', 'clean', "Eliminados {$deleted} elementos fallidos");
            Flash::set('success', "Se eliminaron {$deleted} elementos fallidos de la cola");
        } else {
            $deleted = ClusterService::cleanOldItems(0);
            LogService::log('cluster.queue', 'clean', "Eliminados {$deleted} elementos completados");
            Flash::set('success', "Se eliminaron {$deleted} elementos completados de la cola");
        }
        header('Location: /settings/cluster#cola');
        exit;
    }

    /**
     * POST /settings/cluster/retry-queue
     */
    public function retryQueue(): void
    {
        View::verifyCsrf();

        $itemId = (int)($_POST['item_id'] ?? 0);

        if ($itemId > 0) {
            $ok = ClusterService::retryQueueItem($itemId);
            if ($ok) {
                LogService::log('cluster.queue', 'retry', "Reintento elemento #{$itemId}");
                Flash::set('success', "Elemento #{$itemId} reencolado para reintento");
            } else {
                Flash::set('error', "No se pudo reintentar el elemento #{$itemId} (no existe o no está fallido)");
            }
        } else {
            $count = ClusterService::retryAllFailed();
            LogService::log('cluster.queue', 'retry-all', "Reencolados {$count} elementos fallidos");
            Flash::set('success', "Se reencolaron {$count} elementos fallidos para reintento");
        }

        header('Location: /settings/cluster#cola');
        exit;
    }

    /**
     * POST /settings/cluster/sync-all-hostings
     * Enqueue all existing hostings to a specific node
     */
    public function syncAllHostings(): void
    {
        View::verifyCsrf();
        // Un nodo apartado tiene datos viejos: re-provisionar desde aquí pisaría lo nuevo
        // del nodo que ahora es el principal.
        if (\MuseDockPanel\Settings::get('cluster_fenced', '0') === '1') {
            Flash::set('error', 'Este servidor está APARTADO: no se sincroniza nada desde aquí (pisaría los datos del principal actual).');
            header('Location: /settings/cluster');
            exit;
        }

        $nodeId = (int)($_POST['node_id'] ?? 0);
        if ($nodeId < 1) {
            Flash::set('error', 'Nodo no valido');
            header('Location: /settings/cluster');
            exit;
        }

        $node = ClusterService::getNode($nodeId);
        if (!$node) {
            Flash::set('error', 'Nodo no encontrado');
            header('Location: /settings/cluster');
            exit;
        }

        // Only allow from master
        $clusterRole = Settings::get('cluster_role', 'standalone');
        if ($clusterRole === 'slave') {
            Flash::set('error', 'Este servidor es Slave. Solo el Master puede sincronizar hostings.');
            header('Location: /settings/cluster');
            exit;
        }

        // Misma lógica que la herramienta MCP cluster_sync_hostings.
        ['hostings' => $count, 'redirects' => $sr] = ClusterService::enqueueFullHostingSync($nodeId);

        LogService::log('cluster.sync', 'sync-all', "Sincronizados {$count} hostings + {$sr} redirects standalone al nodo {$node['name']}");
        Flash::set('success', "{$count} hostings y {$sr} redirects standalone encolados para el nodo '{$node['name']}'");
        header('Location: /settings/cluster');
        exit;
    }

    // ═══════════════════════════════════════════════════════════════
    // File Sync
    // ═══════════════════════════════════════════════════════════════

    /**
     * POST /settings/cluster/filesync-settings
     */
    public function saveFileSyncSettings(): void
    {
        View::verifyCsrf();

        // Lo que decide el administrador manda sobre lo que apagó un relevo.
        Settings::set(FileSyncService::STOPPED_BY_FAILOVER, '0');
        FileSyncService::saveConfig([
            'filesync_enabled'         => isset($_POST['filesync_enabled']) ? '1' : '0',
            'filesync_sync_mode'       => in_array($_POST['filesync_sync_mode'] ?? '', ['periodic', 'lsyncd']) ? $_POST['filesync_sync_mode'] : 'periodic',
            'filesync_method'          => in_array($_POST['filesync_method'] ?? '', ['ssh', 'https']) ? $_POST['filesync_method'] : 'ssh',
            'filesync_ssh_port'        => (string)max(1, (int)($_POST['filesync_ssh_port'] ?? 22)),
            'filesync_ssh_key_path'    => trim($_POST['filesync_ssh_key_path'] ?? '/root/.ssh/id_ed25519'),
            'filesync_ssh_user'        => trim($_POST['filesync_ssh_user'] ?? 'root'),
            'filesync_interval'        => (string)max(1, (int)($_POST['filesync_interval'] ?? 10)),
            'filesync_bwlimit'         => (string)max(0, (int)($_POST['filesync_bwlimit'] ?? 0)),
            'filesync_exclude'         => trim($_POST['filesync_exclude'] ?? '.cache,*.log,*.tmp,node_modules'),
            'filesync_rsync_default_excludes' => trim($_POST['filesync_rsync_default_excludes'] ?? ''),
            'filesync_lsyncd_default_excludes' => trim($_POST['filesync_lsyncd_default_excludes'] ?? ''),
            'filesync_lsyncd_auto_heal' => isset($_POST['filesync_lsyncd_auto_heal']) ? '1' : '0',
            'filesync_ssl_certs'       => isset($_POST['filesync_ssl_certs']) ? '1' : '0',
            'filesync_ssl_cert_path'   => trim($_POST['filesync_ssl_cert_path'] ?? ''),
            'filesync_rewrite_dbhost'  => isset($_POST['filesync_rewrite_dbhost']) ? '1' : '0',
            'filesync_db_dumps'        => isset($_POST['filesync_db_dumps']) ? '1' : '0',
            'filesync_db_dump_mysql'   => isset($_POST['filesync_db_dump_mysql']) ? '1' : '0',
            'filesync_db_dump_pgsql'   => isset($_POST['filesync_db_dump_pgsql']) ? '1' : '0',
            'filesync_db_dump_path'    => trim($_POST['filesync_db_dump_path'] ?? '/tmp/musedock-dumps'),
        ]);

        LogService::log('cluster.filesync', 'save', 'Configuracion de sincronizacion de archivos guardada');
        Flash::set('success', 'Configuracion de sincronizacion de archivos guardada');
        header('Location: /settings/cluster#archivos');
        exit;
    }

    /**
     * POST /settings/cluster/generate-ssh-key (JSON)
     */
    public function generateSshKey(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');

        $keyPath = trim($_POST['key_path'] ?? FileSyncService::settingOr('filesync_ssh_key_path', '/root/.ssh/id_ed25519'));
        $result = FileSyncService::generateSshKey($keyPath);
        echo json_encode($result);
        exit;
    }

    /**
     * POST /settings/cluster/install-ssh-key (JSON)
     */
    public function installSshKey(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');

        $nodeId = (int)($_POST['node_id'] ?? 0);
        $node = ClusterService::getNode($nodeId);
        if (!$node) {
            echo json_encode(['ok' => false, 'error' => 'Nodo no encontrado']);
            exit;
        }

        $pubKey = FileSyncService::getPublicKey();
        if (!$pubKey) {
            echo json_encode(['ok' => false, 'error' => 'No hay clave publica generada. Genera una primero.']);
            exit;
        }

        // Send to remote node via API
        $token = ReplicationService::decryptPassword($node['auth_token'] ?? '');
        $result = ClusterService::callNodeDirect($node['api_url'], $token, 'POST', 'api/cluster/action', [
            'action' => 'install-ssh-key',
            'payload' => ['public_key' => $pubKey],
        ], 30, [
            'metadata' => $node['metadata'] ?? null,
        ]);

        echo json_encode($result['data'] ?? $result);
        exit;
    }

    /**
     * POST /settings/cluster/test-ssh (JSON)
     */
    public function testSshConnection(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');

        $nodeId = (int)($_POST['node_id'] ?? 0);
        $node = ClusterService::getNode($nodeId);
        if (!$node) {
            echo json_encode(['ok' => false, 'error' => 'Nodo no encontrado']);
            exit;
        }

        $host = FileSyncService::extractHostFromUrl($node['api_url']);
        $config = FileSyncService::getConfig();
        $result = FileSyncService::testSshConnection($host, $config['ssh_port'], $config['ssh_key_path'], $config['ssh_user'] ?? 'root');
        echo json_encode($result);
        exit;
    }

    /**
     * POST /settings/cluster/sync-files-now (JSON)
     * Launches sync in background and returns a sync_id for polling.
     */
    public function syncFilesNow(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');

        $nodeId = (int)($_POST['node_id'] ?? 0);

        if (Settings::get('cluster_role', 'standalone') !== 'master') {
            echo json_encode(['ok' => false, 'error' => 'Solo el master puede sincronizar archivos']);
            exit;
        }

        $node = ClusterService::getNode($nodeId);
        if (!$node) {
            echo json_encode(['ok' => false, 'error' => 'Nodo no encontrado']);
            exit;
        }

        // Generate unique sync ID and launch background process
        $syncId = 'sync-' . $nodeId . '-' . time();
        $progressFile = FileSyncService::progressFilePath($syncId);

        // Write initial progress
        file_put_contents($progressFile, json_encode([
            'status' => 'starting', 'total' => 0, 'current' => 0,
            'ok' => 0, 'fail' => 0, 'current_domain' => 'Iniciando...',
            'elapsed' => 0,
        ]));

        // Detached (setsid) so a panel restart does not kill an in-flight sync.
        $cmd = sprintf(
            'setsid /usr/bin/php /opt/musedock-panel/bin/filesync-run.php %d %s > /dev/null 2>&1 < /dev/null &',
            $nodeId,
            escapeshellarg($syncId)
        );
        shell_exec($cmd);

        LogService::log('cluster.filesync', 'manual', "Sync archivos iniciado al nodo {$node['name']} (ID: {$syncId})");

        echo json_encode(['ok' => true, 'sync_id' => $syncId, 'node_name' => $node['name']]);
        exit;
    }

    /**
     * GET /settings/cluster/sync-progress?sync_id=xxx (JSON)
     * Returns current sync progress for polling.
     */
    public function syncProgress(): void
    {
        header('Content-Type: application/json');
        $syncId = $_GET['sync_id'] ?? '';
        if (!$syncId) {
            echo json_encode(['error' => 'Missing sync_id']);
            exit;
        }

        $progress = FileSyncService::readProgress($syncId);
        if (!$progress) {
            echo json_encode(['status' => 'unknown', 'error' => 'Sync not found']);
            exit;
        }

        // Detect a zombie sync: the progress file still says 'running'/'starting'
        // but its worker died (e.g. the panel was restarted mid-sync) and nothing
        // updates it anymore. Without this the client polls a 'running' file
        // forever and the modal spins with no progress. If the file has not been
        // touched for a while, report it as stale so the UI can close and offer a
        // retry instead of hanging.
        $live = in_array($progress['status'] ?? '', ['running', 'starting'], true);
        if ($live) {
            $file = FileSyncService::progressFilePath($syncId);
            $mtime = ($file && is_file($file)) ? @filemtime($file) : 0;
            $staleFor = $mtime ? (time() - $mtime) : 0;
            if ($staleFor > 180) { // 3 min without any update = worker is gone
                $progress['status'] = 'error';
                $progress['stale'] = true;
                $progress['phase_label'] = 'Sincronización interrumpida (sin actividad ' . $staleFor . 's; el proceso terminó de forma inesperada). Vuelve a lanzarla.';
            }
        }

        echo json_encode($progress);
        exit;
    }

    /**
     * POST /settings/cluster/check-dbhost (JSON)
     * Check DB_HOST in all hostings' config files.
     */
    public function checkDbHost(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');

        $accounts = Database::fetchAll("SELECT * FROM hosting_accounts WHERE status = 'active' ORDER BY domain");
        $allWarnings = [];

        foreach ($accounts as $acc) {
            $path = ($acc['home_dir'] ?? '') . '/httpdocs';
            $check = FileSyncService::checkDbHostConfig($path);
            if (!empty($check['warnings'])) {
                foreach ($check['warnings'] as $w) {
                    $w['domain'] = $acc['domain'];
                    $allWarnings[] = $w;
                }
            }
        }

        echo json_encode([
            'ok' => true,
            'total_accounts' => count($accounts),
            'warnings' => $allWarnings,
            'warning_count' => count($allWarnings),
        ]);
        exit;
    }

    // ═══════════════════════════════════════════════════════════════
    // Node Alert Muting
    // ═══════════════════════════════════════════════════════════════

    /**
     * POST /settings/cluster/mute-node-alerts (JSON)
     * Mute alerts for a specific offline node.
     */
    public function muteNodeAlerts(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');

        $nodeId = (int)($_POST['node_id'] ?? 0);
        if ($nodeId < 1) {
            echo json_encode(['ok' => false, 'error' => 'Node ID requerido']);
            exit;
        }

        $node = ClusterService::getNode($nodeId);
        if (!$node) {
            echo json_encode(['ok' => false, 'error' => 'Nodo no encontrado']);
            exit;
        }

        // Mute indefinitely (set far future date) — unmute on recovery or manual action
        $mutedUntil = date('Y-m-d H:i:s', strtotime('+10 years'));
        Settings::set("cluster_node_{$nodeId}_muted_until", $mutedUntil);

        LogService::log('cluster.mute', 'mute', "Alertas silenciadas para nodo {$node['name']}");

        echo json_encode(['ok' => true, 'message' => "Alertas silenciadas para {$node['name']}"]);
        exit;
    }

    /**
     * POST /settings/cluster/unmute-node-alerts (JSON)
     * Unmute alerts for a specific node.
     */
    public function unmuteNodeAlerts(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');

        $nodeId = (int)($_POST['node_id'] ?? 0);
        if ($nodeId < 1) {
            echo json_encode(['ok' => false, 'error' => 'Node ID requerido']);
            exit;
        }

        $node = ClusterService::getNode($nodeId);
        if (!$node) {
            echo json_encode(['ok' => false, 'error' => 'Nodo no encontrado']);
            exit;
        }

        Settings::set("cluster_node_{$nodeId}_muted_until", '');

        LogService::log('cluster.mute', 'unmute', "Alertas reactivadas para nodo {$node['name']}");

        echo json_encode(['ok' => true, 'message' => "Alertas reactivadas para {$node['name']}"]);
        exit;
    }

    // ═══════════════════════════════════════════════════════════════
    // Full Sync Orchestrator
    // ═══════════════════════════════════════════════════════════════

    /**
     * POST /settings/cluster/full-sync (JSON)
     * Launches a background orchestrator that runs:
     *   1) Sync hostings (API) — always
     *   2) Sync files (rsync/SSH) — if SSH configured
     *   3) Sync SSL certs — if SSH configured and enabled
     * Returns sync_id for polling via syncProgress().
     */
    public function fullSync(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');

        $nodeId = (int)($_POST['node_id'] ?? 0);

        if (Settings::get('cluster_role', 'standalone') !== 'master') {
            echo json_encode(['ok' => false, 'error' => 'Solo el master puede ejecutar sincronizacion completa']);
            exit;
        }

        $node = ClusterService::getNode($nodeId);
        if (!$node) {
            echo json_encode(['ok' => false, 'error' => 'Nodo no encontrado']);
            exit;
        }

        // Generate unique sync ID and launch background process
        $syncId = 'fullsync-' . $nodeId . '-' . time();
        $progressFile = FileSyncService::progressFilePath($syncId);

        // Write initial progress
        file_put_contents($progressFile, json_encode([
            'status' => 'starting',
            'phase' => 'init',
            'phase_label' => 'Preparando sincronizacion completa...',
            'total' => 0, 'current' => 0, 'ok' => 0, 'fail' => 0,
            'current_domain' => '',
            'elapsed' => 0,
            'steps' => [],
        ]));

        // Launch as a fully detached process.
        //
        // 'nohup … &' alone keeps the job in the panel's process tree, so a
        // 'systemctl restart musedock-panel' mid-sync kills it (that is exactly
        // what left a sync dead at 3/25 with the progress file stuck on 'running',
        // spinning the modal forever). setsid makes it a new session leader,
        // independent of the panel, so it survives a panel restart.
        $cmd = sprintf(
            'setsid /usr/bin/php /opt/musedock-panel/bin/fullsync-run.php %d %s > /dev/null 2>&1 < /dev/null &',
            $nodeId,
            escapeshellarg($syncId)
        );
        shell_exec($cmd);

        LogService::log('cluster.fullsync', 'manual', "Sync completa iniciada al nodo {$node['name']} (ID: {$syncId})");

        echo json_encode(['ok' => true, 'sync_id' => $syncId, 'node_name' => $node['name']]);
        exit;
    }

    // ─── lsyncd Management ─────────────────────────────────────

    /** GET /settings/cluster/lsyncd-status (JSON) */
    public function lsyncdStatus(): void
    {
        header('Content-Type: application/json');
        echo json_encode(FileSyncService::getLsyncdStatus());
        exit;
    }

    /** POST /settings/cluster/lsyncd-install (JSON) */
    public function lsyncdInstall(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');
        $result = FileSyncService::installLsyncd();
        LogService::log('cluster.lsyncd', 'install', $result['ok'] ? 'lsyncd instalado' : 'Error instalando lsyncd');
        echo json_encode($result);
        exit;
    }

    /** POST /settings/cluster/lsyncd-start (JSON) */
    public function lsyncdStart(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');
        $result = FileSyncService::startLsyncd();
        LogService::log('cluster.lsyncd', 'start', $result['ok'] ? 'lsyncd iniciado' : 'Error iniciando lsyncd');
        echo json_encode($result);
        exit;
    }

    /** POST /settings/cluster/lsyncd-stop (JSON) */
    public function lsyncdStop(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');
        $result = FileSyncService::stopLsyncd();
        LogService::log('cluster.lsyncd', 'stop', $result['ok'] ? 'lsyncd detenido' : 'Error deteniendo lsyncd');
        echo json_encode($result);
        exit;
    }

    /** POST /settings/cluster/lsyncd-reload (JSON) */
    public function lsyncdReload(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');
        $result = FileSyncService::reloadLsyncd();
        LogService::log('cluster.lsyncd', 'reload', $result['ok'] ? 'lsyncd recargado' : 'Error recargando lsyncd');
        echo json_encode($result);
        exit;
    }

    /** POST /settings/cluster/lsyncd-autofix (JSON) */
    public function lsyncdAutofix(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');
        $result = FileSyncService::autoHealLsyncd();
        LogService::log(
            'cluster.lsyncd',
            'autofix',
            ($result['ok'] ?? false) ? 'Autocorrección ejecutada' : ('Autocorrección falló: ' . ($result['error'] ?? 'error desconocido'))
        );
        echo json_encode($result);
        exit;
    }

    /** POST /settings/cluster/lsyncd-retry (JSON) */
    public function lsyncdRetry(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');
        $result = FileSyncService::retryLsyncdSsh();
        LogService::log(
            'cluster.lsyncd',
            'retry',
            ($result['ok'] ?? false)
                ? 'Reintento SSH de lsyncd aplicado'
                : ('Reintento SSH falló: ' . ($result['error'] ?? 'error desconocido'))
        );
        echo json_encode($result);
        exit;
    }

    // ─── Node Standby (Maintenance Mode) ───────────────────

    /** POST /settings/cluster/node-standby (JSON) — requires admin password */
    public function toggleNodeStandby(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');

        $nodeId = (int)($_POST['node_id'] ?? 0);
        $action = $_POST['action'] ?? ''; // 'activate' or 'deactivate'
        $password = $_POST['admin_password'] ?? '';
        $reason = trim($_POST['reason'] ?? '');

        if (!$nodeId || !in_array($action, ['activate', 'deactivate'])) {
            echo json_encode(['ok' => false, 'error' => 'Parámetros inválidos']);
            exit;
        }

        // Verify admin password
        $adminId = $_SESSION['admin_id'] ?? $_SESSION['panel_user']['id'] ?? 0;
        $admin = Database::fetchOne('SELECT password_hash FROM panel_admins WHERE id = :id', ['id' => $adminId]);
        if (!$admin || !password_verify($password, $admin['password_hash'])) {
            echo json_encode(['ok' => false, 'error' => 'Contraseña incorrecta']);
            exit;
        }

        $node = ClusterService::getNode($nodeId);
        if (!$node) {
            echo json_encode(['ok' => false, 'error' => 'Nodo no encontrado']);
            exit;
        }

        if ($action === 'activate') {
            Database::update('cluster_nodes', [
                'standby'        => true,
                'standby_since'  => date('Y-m-d H:i:s'),
                'standby_reason' => $reason ?: 'Mantenimiento',
            ], 'id = :id', ['id' => $nodeId]);

            // Also mute alerts implicitly
            $meta = json_decode($node['metadata'] ?? '{}', true) ?: [];
            $meta['alerts_muted'] = true;
            $meta['alerts_muted_at'] = date('Y-m-d H:i:s');
            Database::update('cluster_nodes', [
                'metadata' => json_encode($meta),
            ], 'id = :id', ['id' => $nodeId]);

            // Regenerate lsyncd config excluding standby nodes — stop if none active
            $activeNodes = array_filter(ClusterService::getNodes(), fn($n) => empty($n['standby']) && $n['id'] !== $nodeId);
            if (empty($activeNodes)) {
                FileSyncService::stopLsyncd();
            } else {
                FileSyncService::reloadLsyncd();
            }

            // Notify the slave node to enter standby mode (short timeout — node may be unreachable)
            try {
                ClusterService::callNodeDirect(
                    rtrim($node['api_url'], '/'),
                    \MuseDockPanel\Services\ReplicationService::decryptPassword($node['auth_token']),
                    'POST', 'api/cluster/action',
                    ['action' => 'set-standby', 'payload' => ['enabled' => true, 'reason' => $reason ?: 'Mantenimiento']],
                    5, // 5s timeout
                    ['metadata' => $node['metadata'] ?? null]
                );
            } catch (\Throwable) {} // non-critical — node may already be unreachable

            LogService::log('cluster.standby', $node['name'], "Nodo en standby: {$reason}");
            echo json_encode(['ok' => true, 'message' => "Nodo {$node['name']} en standby. Sync, cola y alertas pausadas."]);
        } else {
            Database::update('cluster_nodes', [
                'standby'        => 0,
                'standby_since'  => null,
                'standby_reason' => null,
            ], 'id = :id', ['id' => $nodeId]);

            // Unmute alerts
            $meta = json_decode($node['metadata'] ?? '{}', true) ?: [];
            unset($meta['alerts_muted'], $meta['alerts_muted_at']);
            Database::update('cluster_nodes', [
                'metadata' => json_encode($meta),
            ], 'id = :id', ['id' => $nodeId]);

            // Notify the slave node to exit standby mode (short timeout to avoid blocking)
            try {
                ClusterService::callNodeDirect(
                    rtrim($node['api_url'], '/'),
                    \MuseDockPanel\Services\ReplicationService::decryptPassword($node['auth_token']),
                    'POST', 'api/cluster/action',
                    ['action' => 'set-standby', 'payload' => ['enabled' => false]],
                    5, // 5s timeout — don't block if slave is slow
                    ['metadata' => $node['metadata'] ?? null]
                );
            } catch (\Throwable) {} // non-critical

            // Push failover config to the reactivated node so it has the latest settings
            try {
                ClusterService::callNodeDirect(
                    rtrim($node['api_url'], '/'),
                    \MuseDockPanel\Services\ReplicationService::decryptPassword($node['auth_token']),
                    'POST', 'api/cluster/action',
                    ['action' => 'sync-failover-config', 'payload' => [
                        'config'         => call_user_func(function() {
                            $keys = \MuseDockPanel\Services\FailoverService::getSyncableConfigKeys();
                            $c = [];
                            foreach ($keys as $k) { $v = \MuseDockPanel\Settings::get($k, ''); if ($v !== '') $c[$k] = $v; }
                            // Con «Bloqueos Cloudflare» en blanco aquí, no se manda (no pisar la del otro nodo)
                            if (\MuseDockPanel\Services\CfGuardService::isConfigBlank()) {
                                foreach (\MuseDockPanel\Services\CfGuardService::SYNC_KEYS as $sk) { unset($c[$sk]); }
                            }
                            return $c;
                        }),
                        'servers'        => \MuseDockPanel\Services\FailoverService::getServers(),
                        'cf_accounts'    => \MuseDockPanel\Services\CloudflareService::getConfiguredAccounts(),
                        'remote_domains' => \MuseDockPanel\Settings::get('failover_remote_domains', ''),
                    ]],
                    10,
                    ['metadata' => $node['metadata'] ?? null]
                );
            } catch (\Throwable) {} // best-effort, worker will pull within 1h anyway

            // Regenerate lsyncd config including reactivated node and restart
            FileSyncService::reloadLsyncd();

            LogService::log('cluster.standby', $node['name'], 'Nodo reactivado');
            echo json_encode(['ok' => true, 'message' => "Nodo {$node['name']} reactivado. Config failover sincronizada, sync y alertas reanudadas."]);
        }
        exit;
    }

    // ─── Exclusion Browser ─────────────────────────────────────

    /** GET /settings/cluster/browse-vhosts?path=... (JSON) */
    public function browseVhosts(): void
    {
        header('Content-Type: application/json');

        $basePath = '/var/www/vhosts';
        $requestedPath = $_GET['path'] ?? '';

        // Security: resolve real path and ensure it's within /var/www/vhosts
        $targetPath = $requestedPath ? realpath($basePath . '/' . ltrim($requestedPath, '/')) : $basePath;
        if (!$targetPath || !str_starts_with($targetPath, $basePath) || !is_dir($targetPath)) {
            echo json_encode(['ok' => false, 'error' => 'Ruta no válida']);
            exit;
        }

        // Load current exclusions
        $exclusions = array_filter(array_map('trim', explode("\n", Settings::get('filesync_exclusions_list', ''))));

        $items = [];
        $entries = @scandir($targetPath);
        if ($entries === false) {
            echo json_encode(['ok' => false, 'error' => 'No se puede leer el directorio']);
            exit;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $fullPath = $targetPath . '/' . $entry;
            $relativePath = str_replace($basePath . '/', '', $fullPath);
            $isDir = is_dir($fullPath);

            $size = 0;
            if (!$isDir) {
                $size = @filesize($fullPath) ?: 0;
            }

            $items[] = [
                'name'     => $entry,
                'path'     => $relativePath,
                'is_dir'   => $isDir,
                'size'     => $size,
                'excluded' => in_array($relativePath, $exclusions),
            ];
        }

        // Sort: directories first, then alphabetical
        usort($items, function ($a, $b) {
            if ($a['is_dir'] !== $b['is_dir']) return $b['is_dir'] <=> $a['is_dir'];
            return strcasecmp($a['name'], $b['name']);
        });

        $currentRelative = str_replace($basePath . '/', '', $targetPath);
        $currentRelative = $currentRelative === $basePath ? '' : $currentRelative;

        echo json_encode([
            'ok'         => true,
            'path'       => $currentRelative,
            'items'      => $items,
            'exclusions' => $exclusions,
        ]);
        exit;
    }

    // ═══════════════════════════════════════════════════════════════
    // Mail Node Provisioning
    // ═══════════════════════════════════════════════════════════════

    /**
     * POST /settings/cluster/setup-mail-node (JSON)
     *
     * Remotely provisions a node as a mail server via the cluster API.
     * Flow:
     *   1. Generate a one-time setup_token on the remote node
     *   2. Send mail_setup_node with that token → node returns 202 + task_id
     *   3. Return task_id to frontend for polling via mail-setup-progress
     *
     * The actual installation runs asynchronously on the node.
     */
    /**
     * MASTER-only: prepare a slave node as a mail BACKUP REPLICA. Orchestrates the
     * whole thing from the master (pg_hba, clear password, shared dsync secret,
     * both dsync ends) over the authenticated master→slave channel.
     */
    public function prepareMailReplica(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');

        if ($this->isSlaveNode()) {
            echo json_encode(['ok' => false, 'error' => 'Esta acción se ejecuta desde el master, no desde un slave.']);
            exit;
        }

        // Require admin password (privileged, cross-node operation).
        $adminPassword = $_POST['admin_password'] ?? '';
        $adminId = $_SESSION['admin_id'] ?? $_SESSION['panel_user']['id'] ?? 0;
        $admin = Database::fetchOne('SELECT password_hash FROM panel_admins WHERE id = :id', ['id' => $adminId]);
        if (!$admin || !password_verify($adminPassword, $admin['password_hash'])) {
            echo json_encode(['ok' => false, 'error' => 'Contraseña de administrador incorrecta']);
            exit;
        }

        $nodeId = (int)($_POST['node_id'] ?? 0);
        if ($nodeId <= 0) {
            echo json_encode(['ok' => false, 'error' => 'Falta node_id del nodo slave.']);
            exit;
        }

        $res = \MuseDockPanel\Services\MailService::prepareMailReplicaOnNode($nodeId);
        echo json_encode($res);
    }

    public function setupMailNode(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');

        $nodeId       = (int)($_POST['node_id'] ?? 0);
        $mailHostname = trim($_POST['mail_hostname'] ?? '');
        $mailMode     = in_array($_POST['mail_mode'] ?? '', ['satellite', 'relay', 'full', 'external'], true)
                         ? $_POST['mail_mode'] : 'full';
        $outboundDomain = strtolower(trim($_POST['outbound_domain'] ?? ''));
        $wireguardIp = trim($_POST['wireguard_ip'] ?? '');
        $wireguardCidr = trim($_POST['wireguard_cidr'] ?? \MuseDockPanel\Services\WireGuardService::vpnCidr('10.10.70.0/24'));
        $relayPublicIp = trim($_POST['relay_public_ip'] ?? '');
        $sslMode      = in_array($_POST['ssl_mode'] ?? '', ['letsencrypt', 'selfsigned', 'manual'])
                         ? $_POST['ssl_mode'] : 'letsencrypt';
        $dbHost       = trim($_POST['db_host'] ?? 'localhost');

        // Require admin password for this destructive operation
        $adminPassword = $_POST['admin_password'] ?? '';
        $adminId = $_SESSION['admin_id'] ?? $_SESSION['panel_user']['id'] ?? 0;
        $admin = Database::fetchOne('SELECT password_hash FROM panel_admins WHERE id = :id', ['id' => $adminId]);
        if (!$admin || !password_verify($adminPassword, $admin['password_hash'])) {
            echo json_encode(['ok' => false, 'error' => 'Contrasena de administrador incorrecta']);
            exit;
        }

        if (!$nodeId || ($mailMode !== 'external' && !$mailHostname)) {
            echo json_encode(['ok' => false, 'error' => 'Faltan campos obligatorios: node_id, mail_hostname']);
            exit;
        }
        if ($mailMode === 'relay' && !filter_var($wireguardIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            echo json_encode(['ok' => false, 'error' => 'Relay Privado requiere IP WireGuard IPv4 valida.']);
            exit;
        }
        $node = ClusterService::getNode($nodeId);
        if (!$node) {
            echo json_encode(['ok' => false, 'error' => 'Nodo no encontrado']);
            exit;
        }

        // Validate hostname uniqueness (across nodes + local)
        if ($mailHostname !== '') {
            $existingHostname = Database::fetchOne(
                "SELECT id, name FROM cluster_nodes WHERE mail_hostname = :h AND id != :nid",
                ['h' => $mailHostname, 'nid' => $nodeId]
            );
            if ($existingHostname) {
                echo json_encode(['ok' => false, 'error' => "El hostname '{$mailHostname}' ya esta asignado al nodo '{$existingHostname['name']}'."]);
                exit;
            }
            $localHostname = Settings::get('mail_local_hostname', '');
            if ($localHostname && $localHostname === $mailHostname) {
                echo json_encode(['ok' => false, 'error' => "El hostname '{$mailHostname}' ya esta asignado al servidor local."]);
                exit;
            }
        }

        $token = \MuseDockPanel\Services\ReplicationService::decryptPassword($node['auth_token'] ?? '');
        $dbPort = \MuseDockPanel\Env::int('DB_PORT', 5433);

        // Step 0: Create/reuse musedock_mail PostgreSQL user on master (full mode only).
        // Replicas are read-only — CREATE USER must run on master, then replicates to all nodes.
        // Password is auto-generated once and stored encrypted in Settings for reuse across nodes.
        $dbPass = '';
        if ($mailMode === 'full') {
            $encryptedDbPass = Settings::get('mail_db_password_enc', '');
            if ($encryptedDbPass) {
                $dbPass = \MuseDockPanel\Services\ReplicationService::decryptPassword($encryptedDbPass);
            } else {
                $dbPass = bin2hex(random_bytes(20));
                Settings::set('mail_db_password_enc', \MuseDockPanel\Services\ReplicationService::encryptPassword($dbPass));
            }

            // Same as the setup path: role creation needs CREATEROLE, which
            // musedock_panel does not have. Do it as the postgres superuser.
            try {
                $escapedPass = str_replace("'", "''", $dbPass);
                $panelPort = (int)\MuseDockPanel\Env::get('DB_PORT', '5433');
                $panelDb   = \MuseDockPanel\Env::get('DB_NAME', 'musedock_panel');

                $sql = "DO \$\$ BEGIN "
                     . "IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname='musedock_mail') THEN "
                     . "CREATE ROLE musedock_mail WITH LOGIN PASSWORD '{$escapedPass}'; "
                     . "ELSE ALTER ROLE musedock_mail WITH LOGIN PASSWORD '{$escapedPass}'; END IF; END \$\$;";

                $runPsql = function (string $statement) use ($panelPort, $panelDb): array {
                    // SQL por stdin (puede llevar la contraseña): no debe verse en la línea de comandos (ps)
                    $cmd = 'sudo -u postgres psql -p ' . $panelPort . ' -d ' . escapeshellarg($panelDb)
                         . ' -v ON_ERROR_STOP=1 2>&1';
                    $res = \MuseDockPanel\Services\DatabaseService::runWithStdinEx($cmd, $statement . "\n");
                    return ['ok' => $res['code'] === 0, 'output' => trim($res['out'])];
                };

                foreach ([
                    $sql,
                    "GRANT CONNECT ON DATABASE {$panelDb} TO musedock_mail",
                    "GRANT USAGE ON SCHEMA public TO musedock_mail",
                    "GRANT SELECT ON mail_domains, mail_accounts, mail_aliases TO musedock_mail",
                ] as $stmt) {
                    $r = $runPsql($stmt);
                    if (!$r['ok']) {
                        echo json_encode(['ok' => false, 'error' => 'Error creando usuario musedock_mail en el master: ' . $r['output']]);
                        exit;
                    }
                }
            } catch (\Exception $e) {
                echo json_encode(['ok' => false, 'error' => 'Error creando usuario musedock_mail en el master: ' . $e->getMessage()]);
                exit;
            }
        }

        // Step 1: Generate one-time setup token on the remote node
        $tokenResult = ClusterService::callNodeDirect($node['api_url'], $token, 'POST', 'api/cluster/action', [
            'action' => 'mail_generate_setup_token',
            'payload' => [],
        ], 30, [
            'metadata' => $node['metadata'] ?? null,
        ]);

        $setupToken = $tokenResult['data']['setup_token'] ?? '';
        if (!$setupToken) {
            echo json_encode(['ok' => false, 'error' => 'No se pudo generar token de setup en el nodo: ' . ($tokenResult['error'] ?? 'Error desconocido')]);
            exit;
        }

        // Step 2: Send mail_setup_node — returns immediately with task_id
        $result = ClusterService::callNodeDirect($node['api_url'], $token, 'POST', 'api/cluster/action', [
            'action'  => 'mail_setup_node',
            'payload' => [
                'db_host'       => $dbHost,
                'db_port'       => (string)$dbPort,
                'db_name'       => 'musedock_panel',
                'db_user'       => 'musedock_mail',
                'db_pass'       => $dbPass,
                'mail_hostname' => $mailHostname,
                'mail_mode'     => $mailMode,
                'outbound_domain' => $outboundDomain,
                'wireguard_ip'  => $wireguardIp,
                'wireguard_cidr' => $wireguardCidr,
                'relay_public_ip' => $relayPublicIp,
                'ssl_mode'      => $sslMode,
                'smtp'          => [
                    'host' => trim($_POST['smtp_host'] ?? ''),
                    'port' => (int)($_POST['smtp_port'] ?? 587),
                    'username' => trim($_POST['smtp_user'] ?? ''),
                    'password' => (string)($_POST['smtp_password'] ?? ''),
                    'encryption' => $_POST['smtp_encryption'] ?? 'tls',
                    'from_address' => trim($_POST['from_address'] ?? ''),
                    'from_name' => trim($_POST['from_name'] ?? ''),
                ],
                'relay' => [
                    'host' => trim($_POST['relay_host'] ?? ''),
                    'port' => (int)($_POST['relay_port'] ?? 587),
                    'username' => trim($_POST['relay_user'] ?? ''),
                    'password' => (string)($_POST['relay_password'] ?? ''),
                ],
                'fallback_smtp' => [
                    'host' => trim($_POST['fallback_smtp_host'] ?? ''),
                    'port' => (int)($_POST['fallback_smtp_port'] ?? 2525),
                    'username' => trim($_POST['fallback_smtp_user'] ?? ''),
                    'password' => (string)($_POST['fallback_smtp_password'] ?? ''),
                ],
                'setup_token'   => $setupToken,
            ],
        ], 30, [
            'metadata' => $node['metadata'] ?? null,
        ]); // Short timeout — node should respond immediately

        $taskId = $result['data']['task_id'] ?? '';
        if (!$taskId) {
            echo json_encode(['ok' => false, 'error' => 'El nodo no devolvio task_id: ' . ($result['error'] ?? json_encode($result['data'] ?? []))]);
            exit;
        }

        // Store task info for polling (including start time for master-side timeout)
        Settings::set('mail_setup_node_id', (string)$nodeId);
        Settings::set('mail_setup_task_id', $taskId);
        Settings::set('mail_setup_hostname', $mailHostname);
        Settings::set('mail_mode', $mailMode);
        Settings::set('mail_relay_wireguard_ip', $wireguardIp);
        Settings::set('mail_relay_wireguard_cidr', $wireguardCidr);
        Settings::set('mail_relay_public_ip', $relayPublicIp);
        Settings::set('mail_setup_started_at', date('Y-m-d H:i:s'));

        // Update node services to include "mail" and save hostname
        $services = json_decode($node['services'] ?? '["web"]', true) ?: ['web'];
        if (!in_array('mail', $services)) {
            $services[] = 'mail';
        }
        ClusterService::updateNode($nodeId, [
            'services' => json_encode($services),
            'mail_hostname' => $mailHostname,
            'mail_mode' => $mailMode,
        ]);
        Settings::set('mail_enabled', '1');

        LogService::log('cluster.mail', 'setup-started', "Instalacion de mail iniciada en nodo {$node['name']} ({$mailHostname}), task: {$taskId}");

        echo json_encode([
            'ok'        => true,
            'async'     => true,
            'task_id'   => $taskId,
            'node_id'   => $nodeId,
            'node_name' => $node['name'],
            'message'   => 'Instalacion iniciada en background. Puede tardar varios minutos.',
        ]);
        exit;
    }

    /**
     * POST /settings/cluster/rotate-mail-db-password (JSON)
     *
     * Rotates the musedock_mail PostgreSQL password on master and propagates to all mail nodes.
     * Use if a node is compromised or as periodic security hygiene.
     */
    public function rotateMailDbPassword(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');

        $adminPassword = $_POST['admin_password'] ?? '';
        $adminId = $_SESSION['admin_id'] ?? $_SESSION['panel_user']['id'] ?? 0;
        $admin = Database::fetchOne('SELECT password_hash FROM panel_admins WHERE id = :id', ['id' => $adminId]);
        if (!$admin || !password_verify($adminPassword, $admin['password_hash'])) {
            echo json_encode(['ok' => false, 'error' => 'Contrasena de administrador incorrecta']);
            exit;
        }

        // Generate new password
        $newPass = bin2hex(random_bytes(20));
        $dbPort = \MuseDockPanel\Env::int('DB_PORT', 5433);

        // Update on master PostgreSQL
        try {
            $escapedPass = str_replace("'", "''", $newPass);
            Database::execute("ALTER USER musedock_mail WITH PASSWORD '{$escapedPass}'");
        } catch (\Exception $e) {
            echo json_encode(['ok' => false, 'error' => 'Error actualizando password en master PG: ' . $e->getMessage()]);
            exit;
        }

        // Store encrypted in Settings
        Settings::set('mail_db_password_enc', \MuseDockPanel\Services\ReplicationService::encryptPassword($newPass));

        // Propagate to all active mail nodes
        $nodeResults = MailService::rotateDbPassword($newPass);

        LogService::log('cluster.mail', 'db-password-rotated', 'Password de musedock_mail rotada. Nodos actualizados: ' . count($nodeResults));

        echo json_encode([
            'ok'      => true,
            'nodes'   => $nodeResults,
            'message' => 'Password rotada en master y propagada a los nodos.',
        ]);
        exit;
    }

    /**
     * POST /settings/cluster/setup-mail-local (JSON)
     *
     * Install Postfix/Dovecot/OpenDKIM/Rspamd on the master server itself.
     * Runs bin/mail-setup-run.php locally via nohup — no cluster node required.
     * The DB is local (localhost:5433), no replica needed.
     */
    public function setupMailLocal(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');

        $mailHostname = trim($_POST['mail_hostname'] ?? '');
        $mailMode     = in_array($_POST['mail_mode'] ?? '', ['satellite', 'relay', 'full', 'external'], true)
                         ? $_POST['mail_mode'] : 'full';
        $outboundDomain = strtolower(trim($_POST['outbound_domain'] ?? ''));
        $wireguardIp = trim($_POST['wireguard_ip'] ?? '');
        $wireguardCidr = trim($_POST['wireguard_cidr'] ?? \MuseDockPanel\Services\WireGuardService::vpnCidr('10.10.70.0/24'));
        $relayPublicIp = trim($_POST['relay_public_ip'] ?? '');
        $sslMode      = in_array($_POST['ssl_mode'] ?? '', ['letsencrypt', 'selfsigned', 'manual'])
                         ? $_POST['ssl_mode'] : 'letsencrypt';

        // Require admin password
        $adminPassword = $_POST['admin_password'] ?? '';
        $adminId = $_SESSION['admin_id'] ?? $_SESSION['panel_user']['id'] ?? 0;
        $admin = Database::fetchOne('SELECT password_hash FROM panel_admins WHERE id = :id', ['id' => $adminId]);
        if (!$admin || !password_verify($adminPassword, $admin['password_hash'])) {
            echo json_encode(['ok' => false, 'error' => 'Contrasena de administrador incorrecta']);
            exit;
        }

        if ($mailMode !== 'external' && !$mailHostname) {
            echo json_encode(['ok' => false, 'error' => 'Falta el hostname de mail']);
            exit;
        }
        if ($mailMode === 'relay' && !filter_var($wireguardIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            echo json_encode(['ok' => false, 'error' => 'Relay Privado requiere IP WireGuard IPv4 valida.']);
            exit;
        }
        if ($mailMode === 'relay' && !$this->localIpv4IsAssigned($wireguardIp)) {
            echo json_encode([
                'ok' => false,
                'error' => "La IP WireGuard {$wireguardIp} no esta asignada a este servidor. Usa la IP WireGuard real de este nodo o configura WireGuard antes de instalar el relay.",
            ]);
            exit;
        }

        // Validate hostname uniqueness (across nodes + local)
        if ($mailHostname !== '') {
            $existingHostname = Database::fetchOne(
                "SELECT id, name FROM cluster_nodes WHERE mail_hostname = :h",
                ['h' => $mailHostname]
            );
            if ($existingHostname) {
                echo json_encode(['ok' => false, 'error' => "El hostname '{$mailHostname}' ya esta asignado al nodo '{$existingHostname['name']}'."]);
                exit;
            }
        }

        $dbPort = \MuseDockPanel\Env::int('DB_PORT', 5433);

        // Create/reuse musedock_mail PostgreSQL user on this (master) server (full mode only).
        // Skipped when reading from the master's DB (backup-replica): the role already
        // exists on the master and this node has no local mail DB to grant on.
        $readsFromMaster = (($_POST['mail_db_source'] ?? '') === 'master');
        $dbPass = '';
        if ($mailMode === 'full' && !$readsFromMaster) {
            $encryptedDbPass = Settings::get('mail_db_password_enc', '');
            if ($encryptedDbPass) {
                $dbPass = \MuseDockPanel\Services\ReplicationService::decryptPassword($encryptedDbPass);
            } else {
                $dbPass = bin2hex(random_bytes(20));
                Settings::set('mail_db_password_enc', \MuseDockPanel\Services\ReplicationService::encryptPassword($dbPass));
            }

            // Creating a role requires CREATEROLE, which the panel's own DB user
            // (musedock_panel) deliberately does NOT have. Run the role creation
            // and grants as the postgres superuser via a local psql on the panel's
            // cluster port. The panel runs as root, so sudo -u postgres is available
            // (same pattern used elsewhere for privileged DB ops).
            try {
                $escapedPass = str_replace("'", "''", $dbPass);
                $panelPort = (int)\MuseDockPanel\Env::get('DB_PORT', '5433');
                $panelDb   = \MuseDockPanel\Env::get('DB_NAME', 'musedock_panel');

                $sql = "DO \$\$ BEGIN "
                     . "IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname='musedock_mail') THEN "
                     . "CREATE ROLE musedock_mail WITH LOGIN PASSWORD '{$escapedPass}'; "
                     . "ELSE ALTER ROLE musedock_mail WITH LOGIN PASSWORD '{$escapedPass}'; END IF; END \$\$;";

                $runPsql = function (string $statement) use ($panelPort, $panelDb): array {
                    // SQL por stdin (puede llevar la contraseña): no debe verse en la línea de comandos (ps)
                    $cmd = 'sudo -u postgres psql -p ' . $panelPort . ' -d ' . escapeshellarg($panelDb)
                         . ' -v ON_ERROR_STOP=1 2>&1';
                    $res = \MuseDockPanel\Services\DatabaseService::runWithStdinEx($cmd, $statement . "\n");
                    return ['ok' => $res['code'] === 0, 'output' => trim($res['out'])];
                };

                $steps = [
                    $sql,
                    "GRANT CONNECT ON DATABASE {$panelDb} TO musedock_mail",
                    "GRANT USAGE ON SCHEMA public TO musedock_mail",
                    "GRANT SELECT ON mail_domains, mail_accounts, mail_aliases TO musedock_mail",
                ];
                foreach ($steps as $stmt) {
                    $r = $runPsql($stmt);
                    if (!$r['ok']) {
                        echo json_encode(['ok' => false, 'error' => 'Error creando usuario musedock_mail: ' . $r['output']]);
                        exit;
                    }
                }
            } catch (\Exception $e) {
                echo json_encode(['ok' => false, 'error' => 'Error creando usuario musedock_mail: ' . $e->getMessage()]);
                exit;
            }
        }

        // Backup-replica mode (slave): read mail accounts from the MASTER's DB over
        // WireGuard instead of a local one. The master's 5433 is already exposed to
        // the WG (G1), and mail accounts live there — this node only mirrors the
        // messages via dsync. So point db_host at the master and use the master's
        // musedock_mail credential.
        //
        // This mode is ONLY valid on a real slave, and the master's DB password is
        // NOT taken from local encrypted settings (the encryption key is per-node,
        // so a replicated ciphertext can't be decrypted here). Instead the master
        // orchestrates this call and passes db_pass IN CLEAR over the cluster's
        // TLS+token channel. We just require it to be present.
        $dbHost = 'localhost';
        if ($readsFromMaster) {
            if (!$this->isSlaveNode()) {
                echo json_encode(['ok' => false, 'error' => 'mail_db_source=master solo es válido en un nodo slave.']);
                exit;
            }
            // La BD del master se alcanza por la VPN (IP de los latidos), no por la pública.
            $masterIp = trim($_POST['master_db_host'] ?? '') ?: (Settings::get('cluster_master_heartbeat_ip', '') ?: Settings::get('cluster_master_ip', ''));
            if (!filter_var($masterIp, FILTER_VALIDATE_IP)) {
                echo json_encode(['ok' => false, 'error' => 'No se conoce la IP del master. La orquestación debe enviarla.']);
                exit;
            }
            $dbHost = $masterIp;
            // Password provided IN CLEAR by the master orchestrator (never decrypted
            // from local settings — see comment above).
            $dbPass = (string)($_POST['master_db_pass'] ?? '');
            if ($dbPass === '') {
                echo json_encode(['ok' => false, 'error' => 'Falta la contraseña de correo del master (debe enviarla la orquestación del master).']);
                exit;
            }
        }

        // Launch mail-setup-run.php locally (same code that runs on remote nodes)
        $payload = [
            'db_host'       => $dbHost,
            'db_port'       => (string)$dbPort,
            'db_name'       => 'musedock_panel',
            'db_user'       => 'musedock_mail',
            'db_pass'       => $dbPass,
            'mail_hostname' => $mailHostname,
            'mail_mode'     => $mailMode,
            'outbound_domain' => $outboundDomain,
            'wireguard_ip'  => $wireguardIp,
            'wireguard_cidr' => $wireguardCidr,
            'relay_public_ip' => $relayPublicIp,
            'ssl_mode'      => $sslMode,
            'smtp'          => [
                'host' => trim($_POST['smtp_host'] ?? ''),
                'port' => (int)($_POST['smtp_port'] ?? 587),
                'username' => trim($_POST['smtp_user'] ?? ''),
                'password' => (string)($_POST['smtp_password'] ?? ''),
                'encryption' => $_POST['smtp_encryption'] ?? 'tls',
                'from_address' => trim($_POST['from_address'] ?? ''),
                'from_name' => trim($_POST['from_name'] ?? ''),
            ],
            'relay' => [
                'host' => trim($_POST['relay_host'] ?? ''),
                'port' => (int)($_POST['relay_port'] ?? 587),
                'username' => trim($_POST['relay_user'] ?? ''),
                'password' => (string)($_POST['relay_password'] ?? ''),
            ],
            'fallback_smtp' => [
                'host' => trim($_POST['fallback_smtp_host'] ?? ''),
                'port' => (int)($_POST['fallback_smtp_port'] ?? 2525),
                'username' => trim($_POST['fallback_smtp_user'] ?? ''),
                'password' => (string)($_POST['fallback_smtp_password'] ?? ''),
            ],
            'setup_token'   => 'local',  // Not validated for local setup
            'local_mode'    => true,
        ];

        // Generate task ID
        $taskId = 'mail-local-' . time() . '-' . bin2hex(random_bytes(4));

        // Write initial progress file
        $safeTaskId = preg_replace('/[^a-zA-Z0-9_-]/', '', $taskId);
        $progressFile = PANEL_ROOT . '/storage/mail-setup-' . $safeTaskId . '.json';
        file_put_contents($progressFile, json_encode([
            'status'      => 'starting',
            'step'        => 0,
            'total_steps' => 10,
            'message'     => 'Iniciando instalacion local...',
            'updated_at'  => date('Y-m-d H:i:s'),
        ]));

        // Launch background process
        $payloadB64 = base64_encode(json_encode($payload));
        $cmd = sprintf(
            'nohup /usr/bin/php %s %s %s > /dev/null 2>&1 &',
            escapeshellarg(PANEL_ROOT . '/bin/mail-setup-run.php'),
            escapeshellarg($taskId),
            escapeshellarg($payloadB64)
        );
        shell_exec($cmd);

        // Store task info for polling
        Settings::set('mail_setup_node_id', 'local');
        Settings::set('mail_setup_task_id', $taskId);
        Settings::set('mail_setup_hostname', $mailHostname);
        Settings::set('mail_mode', $mailMode);
        Settings::set('mail_relay_wireguard_ip', $wireguardIp);
        Settings::set('mail_relay_wireguard_cidr', $wireguardCidr);
        Settings::set('mail_relay_public_ip', $relayPublicIp);
        Settings::set('mail_setup_started_at', date('Y-m-d H:i:s'));
        Settings::set('mail_local_enabled', '1');
        Settings::set('mail_enabled', '1');
        Settings::set('mail_local_hostname', $mailHostname);

        LogService::log('cluster.mail', 'local-setup-started', "Instalacion de mail local iniciada ({$mailHostname}), task: {$taskId}");

        echo json_encode([
            'ok'        => true,
            'async'     => true,
            'task_id'   => $taskId,
            'node_id'   => 'local',
            'node_name' => 'Este servidor (local)',
            'message'   => 'Instalacion local iniciada en background. Puede tardar varios minutos.',
        ]);
        exit;
    }

    /**
     * GET /settings/cluster/mail-setup-progress-local?task_id=Y (JSON)
     *
     * Polls local setup progress by reading the progress file directly.
     */
    public function mailSetupProgressLocal(): void
    {
        header('Content-Type: application/json');

        try {
            $taskId = $_GET['task_id'] ?? '';
            if (!$taskId) {
                echo json_encode(['ok' => false, 'error' => 'task_id requerido']);
                exit;
            }

            // Master-side timeout
            $setupStarted = Settings::get('mail_setup_started_at', '');
            if ($setupStarted) {
                $elapsedMin = (time() - strtotime($setupStarted)) / 60;
                if ($elapsedMin > 15) {
                    echo json_encode([
                        'ok' => true,
                        'progress' => [
                            'status'  => 'timeout',
                            'step'    => 0,
                            'total_steps' => 10,
                            'current' => 'master_timeout',
                            'label'   => 'Timeout',
                            'errors'  => [[
                                'step'    => 'master_timeout',
                                'command' => 'polling_timeout',
                                'exit'    => -3,
                                'output'  => "No se completo en 15 minutos. Revisa los logs en storage/logs/.",
                            ]],
                            'elapsed_min' => round($elapsedMin, 1),
                        ],
                    ]);
                    Settings::set('mail_setup_started_at', '');
                    exit;
                }
            }

            // Read progress directly from local file (same as nodeSetupStatus but without cluster API)
            $result = MailService::nodeSetupStatus(['task_id' => $taskId]);

            // If completed, clean up tracking and mark local mail as configured
            $status = $result['progress']['status'] ?? '';
            if (in_array($status, ['completed', 'completed_with_errors', 'failed', 'stale', 'timeout'])) {
                Settings::set('mail_setup_started_at', '');
                Settings::set('mail_setup_task_id', '');

                if (in_array($status, ['completed', 'completed_with_errors'], true)) {
                    $detectedRelayPublicIp = trim((string)($result['progress']['relay_public_ip'] ?? ''));
                    if ($detectedRelayPublicIp !== '') {
                        Settings::set('mail_relay_public_ip', $detectedRelayPublicIp);
                    }
                }

                if ($status === 'completed') {
                    Settings::set('mail_node_configured', '1');
                    Settings::set('mail_local_configured', '1');
                }

                LogService::log('cluster.mail', "local-setup-{$status}", "Mail setup local {$status}");
            }

            echo json_encode($result);
            exit;
        } catch (\Throwable $e) {
            echo json_encode([
                'ok' => false,
                'error' => 'Error leyendo progreso local: ' . $e->getMessage(),
            ]);
            exit;
        }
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

    /**
     * GET /settings/cluster/mail-setup-progress?node_id=X&task_id=Y (JSON)
     *
     * Polls the remote node for setup progress.
     * Includes master-side timeout: if polling for >15 min with no completion,
     * returns a timeout error so the frontend stops polling.
     */
    public function mailSetupProgress(): void
    {
        header('Content-Type: application/json');

        $nodeId = (int)($_GET['node_id'] ?? 0);
        $taskId = $_GET['task_id'] ?? '';

        if (!$nodeId || !$taskId) {
            echo json_encode(['ok' => false, 'error' => 'node_id y task_id requeridos']);
            exit;
        }

        // Master-side timeout: if we started polling >15 min ago, give up
        $setupStarted = Settings::get('mail_setup_started_at', '');
        if ($setupStarted) {
            $elapsedMin = (time() - strtotime($setupStarted)) / 60;
            if ($elapsedMin > 15) {
                echo json_encode([
                    'ok' => true,
                    'progress' => [
                        'status'  => 'timeout',
                        'step'    => 0,
                        'total_steps' => 9,
                        'current' => 'master_timeout',
                        'label'   => 'Timeout',
                        'errors'  => [[
                            'step'    => 'master_timeout',
                            'command' => 'polling_timeout',
                            'exit'    => -3,
                            'output'  => "No se completo en 15 minutos. El nodo puede estar caido, la instalacion puede seguir en background, o el proceso murio. Verifica el nodo directamente.",
                        ]],
                        'elapsed_min' => round($elapsedMin, 1),
                    ],
                ]);
                // Clean up
                Settings::set('mail_setup_started_at', '');
                exit;
            }
        }

        $node = ClusterService::getNode($nodeId);
        if (!$node) {
            echo json_encode(['ok' => false, 'error' => 'Nodo no encontrado']);
            exit;
        }

        $token = \MuseDockPanel\Services\ReplicationService::decryptPassword($node['auth_token'] ?? '');
        $result = ClusterService::callNodeDirect($node['api_url'], $token, 'POST', 'api/cluster/action', [
            'action'  => 'mail_setup_status',
            'payload' => ['task_id' => $taskId],
        ], 30, [
            'metadata' => $node['metadata'] ?? null,
        ]);

        if (!($result['ok'] ?? false)) {
            // Node unreachable during setup
            echo json_encode([
                'ok' => true,
                'progress' => [
                    'status'  => 'node_unreachable',
                    'step'    => 0,
                    'total_steps' => 9,
                    'current' => 'node_unreachable',
                    'label'   => 'Nodo no accesible',
                    'errors'  => [[
                        'step'    => 'polling',
                        'command' => 'node_unreachable',
                        'exit'    => -4,
                        'output'  => 'No se pudo contactar al nodo: ' . ($result['error'] ?? 'Error desconocido') . '. La instalacion puede seguir en background.',
                    ]],
                ],
            ]);
            exit;
        }

        $response = $result['data'] ?? $result;

        // If completed, clean up tracking
        $status = $response['progress']['status'] ?? '';
        if (in_array($status, ['completed', 'completed_with_errors', 'failed', 'stale', 'timeout'])) {
            Settings::set('mail_setup_started_at', '');
            Settings::set('mail_setup_task_id', '');
            if (in_array($status, ['completed', 'completed_with_errors'], true)) {
                $detectedRelayPublicIp = trim((string)($response['progress']['relay_public_ip'] ?? ''));
                if ($detectedRelayPublicIp !== '') {
                    Settings::set('mail_relay_public_ip', $detectedRelayPublicIp);
                }
            }
            LogService::log('cluster.mail', "setup-{$status}", "Mail setup {$status} en nodo #{$nodeId}");
        }

        echo json_encode($response);
        exit;
    }

    /** POST /settings/cluster/save-exclusions (JSON) */
    public function saveExclusions(): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');

        $exclusions = $_POST['exclusions'] ?? '';
        // Store as newline-separated list
        Settings::set('filesync_exclusions_list', $exclusions);

        // Also update lsyncd config if active
        $config = FileSyncService::getConfig();
        if ($config['sync_mode'] === 'lsyncd') {
            FileSyncService::generateLsyncdConfig();
        }

        LogService::log('cluster.filesync', 'exclusions', 'Lista de exclusiones actualizada');
        echo json_encode(['ok' => true]);
        exit;
    }

    private function isValidTlsPin(string $pin): bool
    {
        $pin = trim($pin);
        if ($pin === '') {
            return true;
        }
        if (str_starts_with($pin, '/') && is_file($pin) && is_readable($pin)) {
            return true;
        }
        return (bool)preg_match('/^(sha256\/\/)?[A-Za-z0-9+\/=]{32,}$/', $pin);
    }
}
