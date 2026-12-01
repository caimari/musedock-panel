<?php
namespace MuseDockPanel\Controllers;

use MuseDockPanel\Auth;
use MuseDockPanel\Database;
use MuseDockPanel\Env;
use MuseDockPanel\Flash;
use MuseDockPanel\Router;
use MuseDockPanel\Settings;
use MuseDockPanel\View;
use MuseDockPanel\Security\TlsClient;
use MuseDockPanel\Services\LogService;
use MuseDockPanel\Services\ClusterService;
use MuseDockPanel\Services\FederationService;
use MuseDockPanel\Services\ReplicationService;
use MuseDockPanel\Services\DatabaseService;
use MuseDockPanel\Services\UserExecService;

class BackupController
{
    private const BACKUP_DIR = PANEL_ROOT . '/storage/backups';

    /**
     * List all backups
     */
    public function index(): void
    {
        $backups = [];
        $backupDir = self::BACKUP_DIR;

        if (is_dir($backupDir)) {
            foreach (glob("{$backupDir}/*/metadata.json") as $metaFile) {
                $dir = dirname($metaFile);
                $meta = @json_decode(file_get_contents($metaFile), true);
                if (!$meta) continue;

                $meta['dir_name'] = basename($dir);
                $meta['full_path'] = $dir;

                // Count database dumps
                $dbDir = $dir . '/databases';
                $meta['db_count'] = is_dir($dbDir) ? count(glob("{$dbDir}/*.sql")) : 0;

                // Check if files.tar.gz exists
                $meta['has_files'] = file_exists($dir . '/files.tar.gz');

                $backups[] = $meta;
            }
        }

        // Sort by date descending
        usort($backups, fn($a, $b) => strtotime($b['date'] ?? '0') - strtotime($a['date'] ?? '0'));

        // Get cluster nodes + federation peers for remote backup options
        $nodes = ClusterService::getNodes();
        $federationPeers = [];
        try { $federationPeers = FederationService::getPeers(); } catch (\Throwable) {}

        View::render('backups/index', [
            'layout' => 'main',
            'pageTitle' => 'Backups',
            'backups' => $backups,
            'nodes' => $nodes,
            'federationPeers' => $federationPeers,
        ]);
    }

    /**
     * Show form to create a new backup
     */
    public function create(): void
    {
        $accounts = Database::fetchAll("
            SELECT id, username, domain
            FROM hosting_accounts
            WHERE status = 'active'
            ORDER BY username
        ");

        View::render('backups/create', [
            'layout' => 'main',
            'pageTitle' => 'Crear Backup',
            'accounts' => $accounts,
            'autoBackupEnabled' => Settings::get('auto_backup_enabled', '0') === '1',
            'autoBackupFrequency' => Settings::get('auto_backup_frequency', 'daily'),
            'autoBackupTime' => Settings::get('auto_backup_time', '03:00'),
            'autoBackupRetainDaily' => (int) Settings::get('auto_backup_retain_daily', '7'),
            'autoBackupRetainWeekly' => (int) Settings::get('auto_backup_retain_weekly', '4'),
            'autoBackupScope' => Settings::get('auto_backup_scope', 'full'),
            'backupExclusions' => Settings::get('backup_exclusions', ''),
            'autoBackupRemoteEnabled' => Settings::get('auto_backup_remote_enabled', '0') === '1',
            'autoBackupRemoteNodeId' => (int) Settings::get('auto_backup_remote_node_id', '0'),
            'nodes' => ClusterService::getNodes(),
            'federationPeers' => (function() { try { return FederationService::getPeers(); } catch (\Throwable) { return []; } })(),
        ]);
    }

    /**
     * Launch backup in background (AJAX)
     */
    public function store(): void
    {
        header('Content-Type: application/json');

        $accountId = (int) ($_POST['account_id'] ?? 0);
        $includeFiles = isset($_POST['include_files']) || ($_POST['include_files'] ?? '') === '1';
        $includeDatabases = isset($_POST['include_databases']) || ($_POST['include_databases'] ?? '') === '1';

        if (empty($accountId)) {
            echo json_encode(['ok' => false, 'error' => 'Debes seleccionar una cuenta.']);
            exit;
        }

        if (!$includeFiles && !$includeDatabases) {
            echo json_encode(['ok' => false, 'error' => 'Debes seleccionar al menos archivos o bases de datos.']);
            exit;
        }

        // Check if a backup is already running
        $statusFile = self::BACKUP_DIR . '/.backup_status.json';
        if (file_exists($statusFile)) {
            $existing = @json_decode(file_get_contents($statusFile), true);
            if ($existing && ($existing['status'] ?? '') === 'running') {
                // Check if the process is actually still running
                $pid = $existing['pid'] ?? 0;
                if ($pid > 0 && file_exists("/proc/{$pid}")) {
                    echo json_encode(['ok' => false, 'error' => 'Ya hay un backup en curso. Espera a que termine.']);
                    exit;
                }
                // Process died, clean up stale status
            }
        }

        $account = Database::fetchOne("SELECT * FROM hosting_accounts WHERE id = :id", ['id' => $accountId]);
        if (!$account) {
            echo json_encode(['ok' => false, 'error' => 'Cuenta no encontrada.']);
            exit;
        }

        $username = $account['username'];
        $domain = $account['domain'];
        $timestamp = date('Y-m-d_His');
        $backupName = "{$username}_{$timestamp}";

        // Count total steps for progress
        $totalSteps = 0;
        if ($includeFiles) $totalSteps++;
        if ($includeDatabases) {
            $dbCount = Database::fetchOne(
                "SELECT COUNT(*) as cnt FROM hosting_databases WHERE account_id = :id",
                ['id' => $accountId]
            );
            $totalSteps += max(1, (int)($dbCount['cnt'] ?? 0));
        }
        $totalSteps++; // metadata step

        // Write initial status
        $status = [
            'status' => 'running',
            'backup_name' => $backupName,
            'username' => $username,
            'domain' => $domain,
            'account_id' => $accountId,
            'include_files' => $includeFiles,
            'include_databases' => $includeDatabases,
            'started_at' => date('Y-m-d H:i:s'),
            'step' => 0,
            'total_steps' => $totalSteps,
            'current_task' => 'Iniciando backup...',
            'pid' => 0,
            'errors' => [],
        ];
        file_put_contents($statusFile, json_encode($status, JSON_PRETTY_PRINT));

        // Build the worker command
        $scope = ($_POST['scope'] ?? 'full') === 'httpdocs' ? 'httpdocs' : 'full';
        $workerScript = PANEL_ROOT . '/bin/backup-worker.php';
        $args = sprintf(
            '%d %s %s %s %s',
            $accountId,
            $includeFiles ? '1' : '0',
            $includeDatabases ? '1' : '0',
            escapeshellarg($backupName),
            escapeshellarg($scope)
        );
        $cmd = sprintf(
            'php %s %s > /dev/null 2>&1 & echo $!',
            escapeshellarg($workerScript),
            $args
        );

        $pid = trim((string)shell_exec($cmd));

        // Update status with PID
        $status['pid'] = (int)$pid;
        file_put_contents($statusFile, json_encode($status, JSON_PRETTY_PRINT));

        echo json_encode([
            'ok' => true,
            'backup_name' => $backupName,
            'pid' => (int)$pid,
            'message' => "Backup iniciado para {$domain}",
        ]);
        exit;
    }

    /**
     * GET /backups/status (JSON) — Poll backup progress
     */
    public function status(): void
    {
        header('Content-Type: application/json');

        $statusFile = self::BACKUP_DIR . '/.backup_status.json';
        if (!file_exists($statusFile)) {
            echo json_encode(['ok' => true, 'status' => 'idle']);
            exit;
        }

        $data = @json_decode(file_get_contents($statusFile), true);
        if (!$data) {
            echo json_encode(['ok' => true, 'status' => 'idle']);
            exit;
        }

        // If running, verify process is alive
        if (($data['status'] ?? '') === 'running') {
            $pid = $data['pid'] ?? 0;
            if ($pid > 0 && !file_exists("/proc/{$pid}")) {
                // Process died unexpectedly
                $data['status'] = 'error';
                $data['current_task'] = 'El proceso de backup termino inesperadamente';
                file_put_contents($statusFile, json_encode($data, JSON_PRETTY_PRINT));
            }
        }

        echo json_encode(array_merge(['ok' => true], $data));
        exit;
    }

    /**
     * POST /backups/status/clear — Clear finished backup status
     */
    public function statusClear(): void
    {
        header('Content-Type: application/json');
        $statusFile = self::BACKUP_DIR . '/.backup_status.json';
        if (file_exists($statusFile)) {
            @unlink($statusFile);
        }
        echo json_encode(['ok' => true]);
        exit;
    }

    /**
     * Download a specific backup file
     */
    public function download(): void
    {
        $file = $_GET['path'] ?? '';
        if (empty($file)) {
            Flash::set('error', 'Archivo no especificado.');
            Router::redirect('/backups');
            return;
        }

        // Security: only allow basename to prevent traversal
        $file = basename($file);
        $backupId = self::sanitizeBackupName($_GET['backup'] ?? '');
        if ($backupId === '') {
            Flash::set('error', 'Backup no valido.');
            Router::redirect('/backups');
            return;
        }

        // Determine subfolder
        $subdir = $_GET['subdir'] ?? '';
        $subdir = ($subdir === 'databases') ? 'databases/' : '';

        $fullPath = self::BACKUP_DIR . '/' . $backupId . '/' . $subdir . $file;

        // Validate path is within backup dir
        $realPath = realpath($fullPath);
        $realBackupDir = realpath(self::BACKUP_DIR);

        if (!$realPath || !$realBackupDir || !self::isPathWithin($realPath, $realBackupDir)) {
            Flash::set('error', 'Archivo no encontrado o ruta no valida.');
            Router::redirect('/backups');
            return;
        }

        if (!file_exists($realPath) || !is_file($realPath)) {
            Flash::set('error', 'Archivo no encontrado.');
            Router::redirect('/backups');
            return;
        }

        // Build a descriptive download name: backupId_filename (e.g. picaliascomcalamar_2026-03-24_103154_files.tar.gz)
        $downloadName = $backupId ? $backupId . '_' . basename($realPath) : basename($realPath);

        // Stream the file
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $downloadName . '"');
        header('Content-Length: ' . filesize($realPath));
        header('Cache-Control: no-cache');
        readfile($realPath);
        exit;
    }

    /**
     * Show restore confirmation page
     */
    public function restore(array $params): void
    {
        $backupId = self::sanitizeBackupName($params['id'] ?? '');
        if ($backupId === '') {
            Flash::set('error', 'Backup no valido.');
            Router::redirect('/backups');
            return;
        }
        $backupPath = self::BACKUP_DIR . '/' . $backupId;
        $metaFile = $backupPath . '/metadata.json';

        if (!file_exists($metaFile)) {
            Flash::set('error', 'Backup no encontrado.');
            Router::redirect('/backups');
            return;
        }

        $meta = json_decode(file_get_contents($metaFile), true);
        if (!$meta) {
            Flash::set('error', 'Metadata del backup corrupta.');
            Router::redirect('/backups');
            return;
        }

        $meta['dir_name'] = $backupId;
        $meta['has_files'] = file_exists($backupPath . '/files.tar.gz');

        // List database dumps
        $dbFiles = [];
        $dbDir = $backupPath . '/databases';
        if (is_dir($dbDir)) {
            foreach (glob("{$dbDir}/*.sql") as $sqlFile) {
                $dbFiles[] = [
                    'filename' => basename($sqlFile),
                    'name' => basename($sqlFile, '.sql'),
                    'size' => filesize($sqlFile),
                ];
            }
        }
        $meta['db_files'] = $dbFiles;

        // Check if account still exists
        $account = Database::fetchOne("SELECT * FROM hosting_accounts WHERE username = :u", ['u' => $meta['username'] ?? '']);
        $meta['account_exists'] = (bool) $account;
        $meta['account'] = $account;

        // Detect if hosting DB (port 5432) is replicating — cannot restore DBs on a slave
        $isDbReplica = false;
        $replicaMaster = '';
        try {
            $recovery = trim((string) shell_exec("sudo -u postgres psql -p 5432 -tAc \"SELECT pg_is_in_recovery()\" 2>/dev/null"));
            if ($recovery === 't') {
                $isDbReplica = true;
                $sender = trim((string) shell_exec("sudo -u postgres psql -p 5432 -tAc \"SELECT sender_host FROM pg_stat_wal_receiver LIMIT 1\" 2>/dev/null"));
                if ($sender) $replicaMaster = $sender;
            }
        } catch (\Throwable) {}

        // Get cluster nodes for "restore to slave" option
        $nodes = ClusterService::getNodes();

        View::render('backups/restore', [
            'layout' => 'main',
            'pageTitle' => 'Restaurar Backup',
            'backup' => $meta,
            'isDbReplica' => $isDbReplica,
            'replicaMaster' => $replicaMaster,
            'nodes' => $nodes,
        ]);
    }

    /**
     * Execute restore from backup
     */
    public function restoreExecute(array $params): void
    {
        $backupId = self::sanitizeBackupName($params['id'] ?? '');
        if ($backupId === '') {
            Flash::set('error', 'Backup no valido.');
            Router::redirect('/backups');
            return;
        }
        $backupPath = self::BACKUP_DIR . '/' . $backupId;
        $metaFile = $backupPath . '/metadata.json';

        if (!file_exists($metaFile)) {
            Flash::set('error', 'Backup no encontrado.');
            Router::redirect('/backups');
            return;
        }

        $meta = json_decode(file_get_contents($metaFile), true);
        if (!$meta) {
            Flash::set('error', 'Metadata del backup corrupta.');
            Router::redirect('/backups');
            return;
        }

        // Admin password confirmation
        $password = $_POST['admin_password'] ?? '';
        $user = Auth::user();
        if ($user) {
            $admin = Database::fetchOne("SELECT * FROM panel_admins WHERE id = :id", ['id' => $user['id']]);
            if (!$admin || !password_verify($password, $admin['password_hash'])) {
                Flash::set('error', 'Contrasena de administrador incorrecta.');
                Router::redirect('/backups/' . urlencode($backupId) . '/restore');
                return;
            }
        }

        $username = $meta['username'] ?? '';
        $account = Database::fetchOne("SELECT * FROM hosting_accounts WHERE username = :u", ['u' => $username]);
        if (!$account) {
            Flash::set('error', "La cuenta '{$username}' ya no existe. No se puede restaurar.");
            Router::redirect('/backups');
            return;
        }

        $homeDir = $account['home_dir'];
        $restoreFiles = isset($_POST['restore_files']);
        $restoreDatabases = isset($_POST['restore_databases']);

        // Block DB restore if this node is a replication slave
        if ($restoreDatabases) {
            $recovery = trim((string) shell_exec("sudo -u postgres psql -p 5432 -tAc \"SELECT pg_is_in_recovery()\" 2>/dev/null"));
            if ($recovery === 't') {
                Flash::set('error', 'No se pueden restaurar bases de datos: este nodo esta replicando desde un master. Promueve a standalone primero.');
                Router::redirect('/backups/' . urlencode($backupId) . '/restore');
                return;
            }
        }
        $errors = [];

        // Restore files
        if ($restoreFiles && file_exists($backupPath . '/files.tar.gz')) {
            // Auditoría 2026-11-30: antes tar como root dentro del home y `chown -R .../httpdocs/`
            // (la barra final sigue el enlace si el cliente cambia httpdocs por un enlace a /).
            // Ahora se extrae COMO EL USUARIO (archivo por stdin, sin dueños ni permisos del tar)
            // y el chown es -R -P, sin barra final y solo si no es un enlace.
            $scope = $meta['scope'] ?? 'httpdocs';
            $chownTarget = ($scope === 'full') ? rtrim($homeDir, '/') : rtrim($homeDir, '/') . '/httpdocs';
            $username = (string)$account['username'];
            // Lo que hubiera de root dentro pasa al usuario antes (si no, no podría sobrescribirlo)
            if (is_dir($chownTarget)) {
                UserExecService::chownTree($username, $chownTarget, $homeDir, $username);
            }
            $res = UserExecService::extractTar($username, $backupPath . '/files.tar.gz', $homeDir, $homeDir, true, [], null);
            if (!$res['ok'] || trim($res['out']) !== '') {
                $errors[] = 'Advertencia al extraer archivos: ' . substr(trim($res['out']), 0, 500);
            }
            if (is_dir($chownTarget) && !UserExecService::chownTree($username, $chownTarget, $homeDir, $username)) {
                $errors[] = 'No se pudo ajustar el propietario de ' . $chownTarget . ' (enlace simbolico o fuera del hosting).';
            }
        }

        // Restore databases
        if ($restoreDatabases) {
            $dbDir = $backupPath . '/databases';
            if (is_dir($dbDir)) {
                foreach (glob("{$dbDir}/*.sql") as $sqlFile) {
                    $dbName = basename($sqlFile, '.sql');

                    // Check db type from metadata
                    $dbType = 'mysql';
                    foreach ($meta['databases'] ?? [] as $dbInfo) {
                        if (($dbInfo['name'] ?? '') === $dbName) {
                            $dbType = $dbInfo['type'] ?? 'mysql';
                            break;
                        }
                    }

                    // Auditoría 2026-11-30: el volcado puede venir de otro nodo; se importa con el
                    // cliente en sandbox (mysql) o en modo restringido (psql): sin `\!` ni ficheros.
                    if ($dbType === 'mysql') {
                        $mysqlCmd = $this->buildMysqlCommand();
                        if ($mysqlCmd) {
                            $output = DatabaseService::importMysqlDump($mysqlCmd, $dbName, $sqlFile)['out'];
                            if (!empty($output) && stripos($output, 'ERROR') !== false) {
                                $errors[] = "Error al importar {$dbName}: {$output}";
                            }
                        }
                    } elseif ($dbType === 'pgsql') {
                        $output = DatabaseService::importPgDump($dbName, $sqlFile)['out'];
                        if (!empty($output) && stripos($output, 'ERROR') !== false) {
                            $errors[] = "Error al importar {$dbName}: {$output}";
                        }
                    }
                }
            }
        }

        // Restart FPM
        $phpVersion = self::normalizePhpVersion($account['php_version'] ?? '8.3');
        $fpmService = 'php' . $phpVersion . '-fpm';
        shell_exec(sprintf('systemctl restart %s 2>&1', escapeshellarg($fpmService)));

        LogService::log('backup.restore', $account['domain'], "Backup restaurado: {$backupId}");

        if (!empty($errors)) {
            Flash::set('warning', 'Backup restaurado con advertencias: ' . implode('; ', $errors));
        } else {
            Flash::set('success', "Backup '{$backupId}' restaurado exitosamente para {$account['domain']}.");
        }

        Router::redirect('/backups');
    }

    /**
     * Update notes metadata for a backup
     */
    public function updateNotes(array $params): void
    {
        View::verifyCsrf();
        header('Content-Type: application/json');

        $backupId = self::sanitizeBackupName($params['id'] ?? '');
        if ($backupId === '') {
            echo json_encode(['ok' => false, 'error' => 'Backup no valido']);
            exit;
        }
        $backupPath = self::BACKUP_DIR . '/' . $backupId;
        $metaFile = $backupPath . '/metadata.json';

        if (!is_dir($backupPath) || !file_exists($metaFile)) {
            echo json_encode(['ok' => false, 'error' => 'Backup no encontrado']);
            exit;
        }

        $meta = @json_decode(file_get_contents($metaFile), true);
        if (!$meta) {
            echo json_encode(['ok' => false, 'error' => 'Metadata corrupto']);
            exit;
        }

        $meta['notes'] = trim($_POST['notes'] ?? '');
        file_put_contents($metaFile, json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        echo json_encode(['ok' => true]);
        exit;
    }

    public function delete(array $params): void
    {
        $backupId = self::sanitizeBackupName($params['id'] ?? '');
        if ($backupId === '') {
            Flash::set('error', 'Backup no valido.');
            Router::redirect('/backups');
            return;
        }
        $backupPath = self::BACKUP_DIR . '/' . $backupId;

        // Validate path is within backup dir
        $realPath = realpath($backupPath);
        $realBackupDir = realpath(self::BACKUP_DIR);

        if (!$realPath || !$realBackupDir || !self::isPathWithin($realPath, $realBackupDir) || $realPath === $realBackupDir) {
            Flash::set('error', 'Backup no encontrado o ruta no valida.');
            Router::redirect('/backups');
            return;
        }

        if (!is_dir($realPath)) {
            Flash::set('error', 'Backup no encontrado.');
            Router::redirect('/backups');
            return;
        }

        // Admin password confirmation
        $password = $_POST['admin_password'] ?? '';
        $user = Auth::user();
        if ($user) {
            $admin = Database::fetchOne("SELECT * FROM panel_admins WHERE id = :id", ['id' => $user['id']]);
            if (!$admin || !password_verify($password, $admin['password_hash'])) {
                Flash::set('error', 'Contrasena de administrador incorrecta.');
                Router::redirect('/backups');
                return;
            }
        }

        // Read metadata for logging
        $metaFile = $realPath . '/metadata.json';
        $meta = file_exists($metaFile) ? json_decode(file_get_contents($metaFile), true) : [];
        $domain = $meta['domain'] ?? $backupId;

        // Delete directory recursively
        $cmd = sprintf('rm -rf %s 2>&1', escapeshellarg($realPath));
        shell_exec($cmd);

        LogService::log('backup.delete', $domain, "Backup eliminado: {$backupId}");
        Flash::set('success', "Backup '{$backupId}' eliminado.");
        Router::redirect('/backups');
    }

    // ================================================================
    // Auto-Backup Settings
    // ================================================================

    /**
     * Save auto-backup configuration
     */
    public function saveAutoBackupSettings(): void
    {
        $enabled = ($_POST['auto_backup_enabled'] ?? '0') === '1' ? '1' : '0';
        $frequency = in_array($_POST['auto_backup_frequency'] ?? '', ['daily', 'weekly']) ? $_POST['auto_backup_frequency'] : 'daily';
        $time = $_POST['auto_backup_time'] ?? '03:00';
        $retainDaily = max(1, min(90, (int)($_POST['auto_backup_retain_daily'] ?? 7)));
        $retainWeekly = max(0, min(52, (int)($_POST['auto_backup_retain_weekly'] ?? 4)));
        $scope = ($_POST['auto_backup_scope'] ?? 'full') === 'httpdocs' ? 'httpdocs' : 'full';
        $exclusions = trim($_POST['backup_exclusions'] ?? '');

        Settings::set('auto_backup_enabled', $enabled);
        Settings::set('auto_backup_frequency', $frequency);
        Settings::set('auto_backup_time', $time);
        Settings::set('auto_backup_retain_daily', (string)$retainDaily);
        Settings::set('auto_backup_retain_weekly', (string)$retainWeekly);
        Settings::set('auto_backup_scope', $scope);
        Settings::set('backup_exclusions', $exclusions);

        // Remote backup settings
        $remoteEnabled = ($_POST['auto_backup_remote_enabled'] ?? '0') === '1' ? '1' : '0';
        $remoteNodeId = max(0, (int) ($_POST['auto_backup_remote_node_id'] ?? 0));
        Settings::set('auto_backup_remote_enabled', $remoteEnabled);
        Settings::set('auto_backup_remote_node_id', (string) $remoteNodeId);

        // Write or remove cron
        $this->updateAutoBackupCron($enabled === '1', $time);

        LogService::log('backup.settings', 'auto-backup', "Auto-backup " . ($enabled === '1' ? 'enabled' : 'disabled') . " freq={$frequency} time={$time} retain={$retainDaily}d+{$retainWeekly}w scope={$scope}");
        Flash::set('success', 'Configuracion de backups automaticos guardada.');
        Router::redirect('/backups/create');
    }

    /**
     * Update the cron file for auto-backups
     */
    private function updateAutoBackupCron(bool $enabled, string $time): void
    {
        $cronFile = '/etc/cron.d/musedock-auto-backup';

        if (!$enabled) {
            if (file_exists($cronFile)) {
                @unlink($cronFile);
            }
            return;
        }

        // Parse time HH:MM
        $parts = explode(':', $time);
        $hour = max(0, min(23, (int)($parts[0] ?? 3)));
        $minute = max(0, min(59, (int)($parts[1] ?? 0)));

        $workerPath = PANEL_ROOT . '/bin/auto-backup-worker.php';

        $cronContent = "# MuseDock Panel — Automatic hosting backups\n";
        $cronContent .= "{$minute} {$hour} * * * root php {$workerPath} > /dev/null 2>&1\n";

        file_put_contents($cronFile, $cronContent);
        @chmod($cronFile, 0644);
    }

    // ================================================================
    // Remote Backup Operations
    // ================================================================

    /**
     * POST /backups/{id}/transfer — Launch background transfer to remote node
     */
    public function transferToNode(array $params): void
    {
        header('Content-Type: application/json');

        $backupId = self::sanitizeBackupName($params['id'] ?? '');
        $nodeId = (int) ($_POST['node_id'] ?? 0);
        $peerId = (int) ($_POST['peer_id'] ?? 0);
        $backupPath = self::BACKUP_DIR . '/' . $backupId;

        if ($backupId === '' || (!$nodeId && !$peerId)) {
            echo json_encode(['ok' => false, 'error' => 'Nodo o peer no especificado.']);
            exit;
        }

        if (!is_dir($backupPath) || !file_exists($backupPath . '/metadata.json')) {
            echo json_encode(['ok' => false, 'error' => 'Backup no encontrado.']);
            exit;
        }

        // Determine target name for messages
        $targetName = '';
        if ($peerId) {
            $peer = FederationService::getPeer($peerId);
            if (!$peer) { echo json_encode(['ok' => false, 'error' => 'Peer no encontrado.']); exit; }
            $targetName = $peer['name'];
        } else {
            $node = ClusterService::getNode($nodeId);
            if (!$node) { echo json_encode(['ok' => false, 'error' => 'Nodo no encontrado.']); exit; }
            $targetName = $node['name'];
        }

        // Check if a transfer is already running
        $statusFile = self::BACKUP_DIR . '/.transfer_status.json';
        if (file_exists($statusFile)) {
            $existing = @json_decode(file_get_contents($statusFile), true);
            if ($existing && ($existing['status'] ?? '') === 'running') {
                $pid = $existing['pid'] ?? 0;
                if ($pid > 0 && file_exists("/proc/{$pid}")) {
                    echo json_encode(['ok' => false, 'error' => 'Ya hay una transferencia en curso.']);
                    exit;
                }
            }
        }

        // Launch background worker (pass peer_id as 3rd arg if federation, method as 4th)
        $workerScript = PANEL_ROOT . '/bin/backup-transfer-worker.php';
        $transferMethod = ($_POST['transfer_method'] ?? 'ssh') === 'http' ? 'http' : 'ssh';
        if ($peerId) {
            $cmd = sprintf(
                'php %s %s %d %d %s > /dev/null 2>&1 & echo $!',
                escapeshellarg($workerScript),
                escapeshellarg($backupId),
                0, // nodeId = 0
                $peerId,
                escapeshellarg($transferMethod)
            );
        } else {
            $cmd = sprintf(
                'php %s %s %d > /dev/null 2>&1 & echo $!',
                escapeshellarg($workerScript),
                escapeshellarg($backupId),
                $nodeId
            );
        }
        $pid = trim((string) shell_exec($cmd));

        echo json_encode([
            'ok' => true,
            'message' => "Transferencia iniciada a {$targetName}",
            'pid' => (int) $pid,
        ]);
        exit;
    }

    /**
     * GET /backups/transfer/status — Poll transfer progress (JSON)
     */
    public function transferStatus(): void
    {
        header('Content-Type: application/json');

        $statusFile = self::BACKUP_DIR . '/.transfer_status.json';
        if (!file_exists($statusFile)) {
            echo json_encode(['ok' => true, 'status' => 'idle']);
            exit;
        }

        $data = @json_decode(file_get_contents($statusFile), true);
        if (!$data) {
            echo json_encode(['ok' => true, 'status' => 'idle']);
            exit;
        }

        // If running, verify process is alive
        if (($data['status'] ?? '') === 'running') {
            $pid = $data['pid'] ?? 0;
            if ($pid > 0 && !file_exists("/proc/{$pid}")) {
                $data['status'] = 'error';
                $data['error'] = 'El proceso de transferencia termino inesperadamente';
                file_put_contents($statusFile, json_encode($data, JSON_PRETTY_PRINT));
            }
        }

        echo json_encode(array_merge(['ok' => true], $data));
        exit;
    }

    /**
     * POST /backups/transfer/clear — Clear finished transfer status
     */
    public function transferClear(): void
    {
        header('Content-Type: application/json');
        $statusFile = self::BACKUP_DIR . '/.transfer_status.json';
        if (file_exists($statusFile)) {
            @unlink($statusFile);
        }
        echo json_encode(['ok' => true]);
        exit;
    }

    /**
     * GET /backups/remote — List backups on a remote node (JSON)
     */
    public function listRemoteBackups(): void
    {
        header('Content-Type: application/json');

        $nodeId = (int) ($_GET['node_id'] ?? 0);
        $peerId = (int) ($_GET['peer_id'] ?? 0);

        if ($peerId) {
            // Federation peer — call via federation API
            $peer = FederationService::getPeer($peerId);
            if (!$peer) { echo json_encode(['ok' => false, 'error' => 'Peer no encontrado.']); exit; }

            $result = FederationService::callPeerApi($peer, 'GET', '/api/federation/backups/list');
            if ($result['ok']) {
                $list = self::filterRemoteBackups($result['data']['backups'] ?? $result['backups'] ?? []);
                echo json_encode(['ok' => true, 'backups' => $list, 'count' => count($list)]);
            } else {
                echo json_encode(['ok' => false, 'error' => $result['error'] ?? 'Error de conexion']);
            }
            exit;
        }

        if (!$nodeId) {
            echo json_encode(['ok' => false, 'error' => 'Nodo no especificado.']);
            exit;
        }

        $result = ClusterService::callNode($nodeId, 'POST', 'api/cluster/action', ['action' => 'list-backups']);

        if ($result['ok'] && $result['data']) {
            $list = self::filterRemoteBackups($result['data']['backups'] ?? []);
            echo json_encode(['ok' => true, 'backups' => $list, 'count' => count($list)]);
        } else {
            echo json_encode(['ok' => false, 'error' => $result['error'] ?? 'Error de conexion']);
        }
        exit;
    }

    /**
     * POST /backups/remote/fetch — Download a backup from a remote node and save locally
     */
    public function fetchFromNode(): void
    {
        header('Content-Type: application/json');

        $nodeId = (int) ($_POST['node_id'] ?? 0);
        $peerId = (int) ($_POST['peer_id'] ?? 0);
        $backupName = self::sanitizeBackupName($_POST['backup_name'] ?? '');

        if ((!$nodeId && !$peerId) || !$backupName) {
            echo json_encode(['ok' => false, 'error' => 'Faltan parametros.']);
            exit;
        }

        // Federation peer — fetch via SSH/rsync
        if ($peerId) {
            $peer = FederationService::getPeer($peerId);
            if (!$peer) { echo json_encode(['ok' => false, 'error' => 'Peer no encontrado.']); exit; }

            $localPath = self::BACKUP_DIR . '/' . $backupName;
            if (is_dir($localPath) && file_exists($localPath . '/metadata.json')) {
                echo json_encode(['ok' => false, 'error' => 'El backup ya existe localmente.']);
                exit;
            }

            @mkdir($localPath, 0750, true);
            $sshTarget = FederationService::getSshTarget($peer);
            $remotePath = '/opt/musedock-panel/storage/backups/' . $backupName . '/';
            try {
                $sshOpts = self::buildPeerSshOptions($peer);
            } catch (\Throwable $e) {
                echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
                exit;
            }

            // Auditoría 2026-11-30: -e como un solo argumento escapado (antes "ssh %s" con
            // argumentos ya escapados dentro de comillas dobles).
            $cmd = sprintf(
                'rsync -az -e %s %s:%s %s 2>&1',
                escapeshellarg('ssh ' . $sshOpts),
                escapeshellarg($sshTarget),
                escapeshellarg($remotePath),
                escapeshellarg($localPath . '/')
            );
            exec($cmd, $out, $rc);

            if ($rc !== 0 || !file_exists($localPath . '/metadata.json')) {
                @exec('rm -rf ' . escapeshellarg($localPath));
                echo json_encode(['ok' => false, 'error' => 'rsync fallo (exit ' . $rc . '): ' . implode("\n", array_slice($out, -3))]);
                exit;
            }

            $meta = @json_decode(file_get_contents($localPath . '/metadata.json'), true);
            LogService::log('backup.fetch', $meta['domain'] ?? $backupName, "Backup recuperado del peer: {$peer['name']}");
            echo json_encode(['ok' => true, 'message' => "Backup recuperado de {$peer['name']}"]);
            exit;
        }

        $node = ClusterService::getNode($nodeId);
        if (!$node) {
            echo json_encode(['ok' => false, 'error' => 'Nodo no encontrado.']);
            exit;
        }

        // Check if backup already exists locally
        $localPath = self::BACKUP_DIR . '/' . $backupName;
        if (is_dir($localPath) && file_exists($localPath . '/metadata.json')) {
            echo json_encode(['ok' => false, 'error' => 'El backup ya existe localmente.']);
            exit;
        }

        // Download via cluster API — this endpoint streams binary, not JSON
        $token = ReplicationService::decryptPassword($node['auth_token'] ?? '');
        $url = rtrim($node['api_url'], '/') . '/api/cluster/action';

        // Auditoría 2026-11-30: temporal en el directorio privado del panel, nombre aleatorio
        // (antes /tmp con nombre predecible: otro usuario podía dejar ahí un enlace).
        $tmpFile = UserExecService::createPrivateFile('backup_fetch_', '.tar.gz');
        $fp = $tmpFile !== null ? fopen($tmpFile, 'w') : false;
        if ($fp === false) {
            echo json_encode(['ok' => false, 'error' => 'No se pudo crear el fichero temporal privado.']);
            exit;
        }

        $opts = [
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => 600,
            CURLOPT_CONNECTTIMEOUT => 30,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $token,
                'Content-Type: application/json',
                'Accept: application/gzip',
            ],
            CURLOPT_POSTFIELDS => json_encode(['action' => 'download-backup', 'backup_name' => $backupName]),
            CURLOPT_FILE => $fp,
        ];
        $opts = array_replace($opts, TlsClient::forUrl($url, [
            'metadata' => $node['metadata'] ?? null,
        ]));

        $ch = curl_init($url);
        curl_setopt_array($ch, $opts);

        curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $error = curl_error($ch);
        curl_close($ch);
        fclose($fp);

        if ($error || $httpCode >= 400 || filesize($tmpFile) < 100) {
            $errBody = (string)@file_get_contents($tmpFile, false, null, 0, 65536);
            @unlink($tmpFile);
            // Try reading error from response if it was JSON
            if (str_contains($contentType ?? '', 'json')) {
                $errData = @json_decode($errBody, true);
                echo json_encode(['ok' => false, 'error' => $errData['error'] ?? "Error HTTP {$httpCode}"]);
            } else {
                echo json_encode(['ok' => false, 'error' => $error ?: "Error HTTP {$httpCode}"]);
            }
            exit;
        }

        // Extract to local backup directory
        @mkdir($localPath, 0750, true);
        $cmd = sprintf('tar xzf %s --no-same-owner -C %s 2>&1', escapeshellarg($tmpFile), escapeshellarg($localPath));
        shell_exec($cmd);
        @unlink($tmpFile);

        if (!file_exists($localPath . '/metadata.json')) {
            shell_exec(sprintf('rm -rf %s 2>&1', escapeshellarg($localPath)));
            echo json_encode(['ok' => false, 'error' => 'Backup descargado pero sin metadata.json']);
            exit;
        }

        $meta = @json_decode(file_get_contents($localPath . '/metadata.json'), true);
        LogService::log('backup.fetch', $meta['domain'] ?? $backupName, "Backup recuperado del nodo: {$node['name']}");

        echo json_encode(['ok' => true, 'message' => "Backup recuperado de {$node['name']}"]);
        exit;
    }

    /**
     * POST /backups/remote/delete — Delete a backup on a remote node
     */
    public function deleteRemoteBackup(): void
    {
        header('Content-Type: application/json');

        $nodeId = (int) ($_POST['node_id'] ?? 0);
        $peerId = (int) ($_POST['peer_id'] ?? 0);
        $backupName = self::sanitizeBackupName($_POST['backup_name'] ?? '');

        if ((!$nodeId && !$peerId) || !$backupName) {
            echo json_encode(['ok' => false, 'error' => 'Faltan parametros.']);
            exit;
        }

        if ($peerId) {
            $peer = FederationService::getPeer($peerId);
            if (!$peer) { echo json_encode(['ok' => false, 'error' => 'Peer no encontrado.']); exit; }

            $result = FederationService::callPeerApi($peer, 'POST', '/api/federation/backups/delete', [
                'backup_name' => $backupName,
            ]);

            if ($result['ok'] ?? false) {
                LogService::log('backup.remote_delete', $backupName, "Backup eliminado del peer: {$peer['name']}");
                echo json_encode(['ok' => true, 'message' => "Backup eliminado de {$peer['name']}"]);
            } else {
                echo json_encode(['ok' => false, 'error' => $result['error'] ?? 'Error al eliminar']);
            }
            exit;
        }

        $result = ClusterService::callNode($nodeId, 'POST', 'api/cluster/action', [
            'action' => 'delete-backup',
            'backup_name' => $backupName,
        ]);

        if ($result['ok'] && ($result['data']['ok'] ?? false)) {
            LogService::log('backup.remote_delete', $backupName, "Backup eliminado del nodo remoto");
            echo json_encode(['ok' => true, 'message' => 'Backup eliminado del nodo remoto.']);
        } else {
            echo json_encode(['ok' => false, 'error' => $result['error'] ?? 'Error al eliminar']);
        }
        exit;
    }

    // ================================================================
    // Helpers
    // ================================================================

    private function buildMysqlDumpCommand(): ?string
    {
        $authMethod = Env::get('MYSQL_AUTH_METHOD', 'socket');

        if ($authMethod === 'socket') {
            return 'mysqldump -u root';
        }

        if ($authMethod === 'password') {
            $pass = Env::get('MYSQL_ROOT_PASS', '');
            if (empty($pass)) {
                return null;
            }
            return 'mysqldump ' . \MuseDockPanel\Services\DatabaseService::mysqlDefaultsFileArg($pass) . ' -u root';
        }

        return null;
    }

    private function buildMysqlCommand(): ?string
    {
        $authMethod = Env::get('MYSQL_AUTH_METHOD', 'socket');

        if ($authMethod === 'socket') {
            return 'mysql -u root';
        }

        if ($authMethod === 'password') {
            $pass = Env::get('MYSQL_ROOT_PASS', '');
            if (empty($pass)) {
                return null;
            }
            return 'mysql ' . \MuseDockPanel\Services\DatabaseService::mysqlDefaultsFileArg($pass) . ' -u root';
        }

        return null;
    }

    private function formatSize(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return round($bytes / 1073741824, 2) . ' GB';
        }
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 2) . ' MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024, 2) . ' KB';
        }
        return $bytes . ' B';
    }

    private static function sanitizeBackupName(string $name): string
    {
        $name = basename(trim($name));
        if ($name === '') {
            return '';
        }

        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/', $name) ? $name : '';
    }

    /**
     * Auditoría 2026-11-30: lo que devuelve un nodo/peer se reenviaba tal cual al navegador.
     * Solo pasan entradas con dir_name, usuario y dominio con formato válido; el resto se
     * descarta. Los demás campos escalares se conservan (la vista los escapa).
     */
    private static function filterRemoteBackups($backups): array
    {
        if (!is_array($backups)) {
            return [];
        }
        $out = [];
        foreach ($backups as $b) {
            if (!is_array($b)) {
                continue;
            }
            $dir = (string)($b['dir_name'] ?? '');
            $user = (string)($b['username'] ?? '');
            $domain = strtolower((string)($b['domain'] ?? ''));
            if (!preg_match('/^[A-Za-z0-9._-]{1,128}$/', $dir) || trim($dir, '.') === ''
                || !preg_match('/^[a-z][a-z0-9_-]{0,31}$/i', $user)
                || strlen($domain) > 253
                || !preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/', $domain)) {
                continue;
            }
            $clean = [];
            foreach ($b as $k => $v) {
                if (is_string($k) && preg_match('/^[a-z0-9_]{1,40}$/', $k) && (is_scalar($v) || $v === null)) {
                    $clean[$k] = $v;
                } elseif ($k === 'databases' && is_array($v)) {
                    $clean[$k] = array_values(array_filter($v, 'is_array'));
                }
            }
            $clean['dir_name'] = $dir;
            $clean['username'] = $user;
            $clean['domain'] = $domain;
            $out[] = $clean;
        }
        return $out;
    }

    private static function isPathWithin(string $path, string $base): bool
    {
        $path = rtrim($path, DIRECTORY_SEPARATOR);
        $base = rtrim($base, DIRECTORY_SEPARATOR);
        return $path === $base || str_starts_with($path . DIRECTORY_SEPARATOR, $base . DIRECTORY_SEPARATOR);
    }

    private static function normalizePhpVersion(string $version): string
    {
        $version = trim($version);
        return preg_match('/^\d+\.\d+$/', $version) ? $version : '8.3';
    }

    private static function buildPeerSshOptions(array $peer): string
    {
        $port = (int)($peer['ssh_port'] ?? 22);
        if ($port < 1 || $port > 65535) {
            $port = 22;
        }

        $keyPath = trim((string)($peer['ssh_key_path'] ?? ''));
        if ($keyPath === '') {
            throw new \RuntimeException('Ruta de clave SSH no valida');
        }

        return sprintf('-p %d -i %s -o StrictHostKeyChecking=no', $port, escapeshellarg($keyPath));
    }
}
