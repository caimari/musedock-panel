<?php
namespace MuseDockPanel\Controllers;

use MuseDockPanel\Database;
use MuseDockPanel\Settings;
use MuseDockPanel\Services\FederationService;
use MuseDockPanel\Services\FederationMigrationService;
use MuseDockPanel\Services\ClusterService;
use MuseDockPanel\Services\SystemService;
use MuseDockPanel\Services\LogService;
use MuseDockPanel\Security\TlsClient;

/**
 * FederationApiController — API endpoints for inter-panel federation communication.
 *
 * These endpoints are called by remote peers during migration operations.
 * Authentication: Bearer token via ApiAuthMiddleware (same as cluster API).
 *
 * All endpoints receive migration_id for traceability.
 */
class FederationApiController
{
    /**
     * Valida los identificadores que llegan del otro nodo (dominio, usuario, versión PHP,
     * rutas, shell y bases de datos) antes de usarlos en comandos, rutas o configuración.
     * Devuelve true y responde con error si algo no es válido.
     */
    /** Ejecuta una sentencia SQL en MySQL/MariaDB pasándola como argumento escapado. */
    private function mysqlRun(string $sql, ?array &$out = null): int
    {
        $out = $out ?? [];
        exec('mysql -e ' . escapeshellarg($sql) . ' 2>&1', $out, $rc);
        return $rc;
    }

    /** Auditoría 2026-11-30: migration_id con el formato que generan los peers (UUID o «reclone-<n>»). */
    private function validMigrationId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[A-Za-z0-9-]{1,36}$/', $id) === 1;
    }

    /** Auditoría 2026-11-30: hash de /etc/shadow con formato crypt válido (o bloqueado con «!»). */
    private function validPasswordHash(mixed $hash): bool
    {
        return is_string($hash) && strlen($hash) <= 512
            && preg_match('#^!?\$(1|5|6|y|gy|7|2[abxy])\$[./A-Za-z0-9$=]+$#', $hash) === 1;
    }

    /**
     * Auditoría 2026-11-30: ¿preparó ESTE nodo (con /prepare) un destino para ese dominio y usuario?
     * Es lo único que autoriza a finalize/rollback a tocar el usuario, sus bases y su carpeta.
     * $anyMigration=true acepta el registro de cualquier migración (re-clonado forzado, que
     * borra el clon anterior con un migration_id nuevo «reclone-<n>»).
     * Compatibilidad: los prepare anteriores a esta versión no guardaban dominio/usuario; se
     * aceptan si hay «Preparing destination for: <dominio>» y «Destination prepared» con el
     * mismo UID que tiene hoy el usuario, en la misma migración.
     */
    private function hasPrepareRecord(string $migrationId, string $domain, string $username, bool $anyMigration = false): bool
    {
        if ($domain === '' || $username === '') {
            return false;
        }
        try {
            $sql = "SELECT migration_id FROM hosting_migration_logs
                     WHERE step = 'prepare' AND message = 'Tentative destination state'
                       AND metadata->>'domain' = :d AND metadata->>'username' = :u";
            $params = ['d' => $domain, 'u' => $username];
            if (!$anyMigration) {
                $sql .= ' AND migration_id = :m';
                $params['m'] = $migrationId;
            }
            if (Database::fetchOne($sql . ' LIMIT 1', $params)) {
                return true;
            }

            // Formato antiguo (prepare hecho antes de esta versión).
            $uid = trim((string)shell_exec('id -u ' . escapeshellarg($username) . ' 2>/dev/null'));
            $sqlOld = "SELECT a.migration_id FROM hosting_migration_logs a
                         JOIN hosting_migration_logs b ON b.migration_id = a.migration_id
                        WHERE a.step = 'prepare' AND a.message = :msg
                          AND b.step = 'prepare' AND b.message = 'Destination prepared'
                          AND (b.metadata->>'domain') IS NULL AND b.metadata->>'uid' = :uid";
            $paramsOld = ['msg' => "Preparing destination for: {$domain}", 'uid' => $uid];
            if (!$anyMigration) {
                $sqlOld .= ' AND a.migration_id = :m';
                $paramsOld['m'] = $migrationId;
            }
            return $uid !== '' && (bool)Database::fetchOne($sqlOld . ' LIMIT 1', $paramsOld);
        } catch (\Throwable) {
            return false;
        }
    }

    private function rejectInvalidIdentity(array $input): bool
    {
        $err = null;
        $domain = $input['domain'] ?? null;
        $username = $input['username'] ?? null;

        if ($domain !== null && $domain !== '' &&
            (!is_string($domain) || strlen($domain) > 253
                || !preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/i', $domain))) {
            $err = 'Dominio no válido';
        } elseif ($username !== null && $username !== '' &&
            (!is_string($username) || !preg_match('/^[a-z][a-z0-9_-]{0,31}$/i', $username))) {
            $err = 'Usuario no válido';
        } elseif (isset($input['php_version']) && (!is_string($input['php_version']) || !preg_match('/^\d\.\d$/', $input['php_version']))) {
            $err = 'Versión de PHP no válida';
        } elseif (isset($input['home_dir']) && $input['home_dir'] !== ''
            && (!is_string($input['home_dir']) || !preg_match('#^/var/www/vhosts/[A-Za-z0-9._-]+$#', $input['home_dir']) || str_contains($input['home_dir'], '..'))) {
            $err = 'Directorio home no válido';
        } elseif (isset($input['document_root']) && $input['document_root'] !== ''
            && (!is_string($input['document_root']) || !preg_match('#^/var/www/vhosts/[A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)*$#', $input['document_root']) || str_contains($input['document_root'], '..'))) {
            $err = 'Document root no válido';
        } elseif (isset($input['shell']) && $input['shell'] !== '') {
            $shells = @file('/etc/shells', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            $shells[] = '/usr/sbin/nologin';
            $shells[] = '/bin/false';
            if (!is_string($input['shell']) || !in_array($input['shell'], $shells, true)) {
                $err = 'Shell no válida';
            }
        }

        if ($err === null) {
            foreach (($input['databases'] ?? []) as $db) {
                if (!is_array($db)
                    || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', (string)($db['db_name'] ?? ''))
                    || !preg_match('/^[A-Za-z0-9_.-]{0,64}$/', (string)($db['db_user'] ?? ''))
                    || !in_array($db['db_type'] ?? 'pgsql', ['pgsql', 'mysql', 'mariadb'], true)) {
                    $err = 'Nombre o usuario de base de datos no válido';
                    break;
                }
            }
        }

        if ($err !== null) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => $err]);
            return true;
        }
        return false;
    }

    /**
     * GET /api/federation/health
     * Lightweight health check for federation peers.
     */
    public function health(): void
    {
        header('Content-Type: application/json');

        $diskFree = @disk_free_space('/var/www/vhosts');
        $loadAvg = sys_getloadavg();

        echo json_encode([
            'ok' => true,
            'data' => [
                'hostname' => gethostname(),
                'disk_free_mb' => $diskFree ? (int)($diskFree / 1048576) : 0,
                'load_1m' => $loadAvg[0] ?? 0,
                'time' => date('Y-m-d H:i:s'),
                'panel_version' => PANEL_VERSION,
            ],
        ]);
    }

    /**
     * POST /api/federation/check-space
     * Check if enough disk space is available.
     */
    public function checkSpace(): void
    {
        header('Content-Type: application/json');
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        $requiredMb = (int)($input['required_mb'] ?? 500);

        $availableMb = (int)(disk_free_space('/var/www/vhosts') / 1048576);

        if ($availableMb < $requiredMb) {
            echo json_encode(['ok' => false, 'error' => "Not enough disk space: {$availableMb}MB available, {$requiredMb}MB required"]);
            return;
        }

        echo json_encode(['ok' => true, 'data' => ['available_mb' => $availableMb]]);
    }

    /**
     * POST /api/federation/check-conflicts
     * Dry-run validation: check if domain, username, UID would conflict.
     */
    public function checkConflicts(): void
    {
        header('Content-Type: application/json');
        $input = json_decode(file_get_contents('php://input'), true) ?? [];

        if ($this->rejectInvalidIdentity($input)) return;

        $conflicts = [];

        // Check domain
        $domain = $input['domain'] ?? '';
        if ($domain) {
            $existing = Database::fetchOne('SELECT id FROM hosting_accounts WHERE domain = :d', ['d' => $domain]);
            if ($existing) {
                $conflicts[] = "Domain '{$domain}' already exists on this server";
            }
        }

        // Check username
        $username = $input['username'] ?? '';
        if ($username) {
            $output = [];
            exec('id ' . escapeshellarg($username) . ' 2>&1', $output, $rc);
            if ($rc === 0) {
                $conflicts[] = "Username '{$username}' already exists as system user";
            }
        }

        // Check UID
        $uid = (int)($input['system_uid'] ?? 0);
        if ($uid > 0) {
            $output = [];
            exec("getent passwd {$uid} 2>&1", $output, $rc);
            if ($rc === 0) {
                $conflicts[] = "UID {$uid} is occupied (will be reassigned)";
            }
        }

        // Check disk space
        $diskQuota = (int)($input['disk_quota_mb'] ?? 0);
        $availableMb = (int)(disk_free_space('/var/www/vhosts') / 1048576);

        echo json_encode([
            'ok' => empty($conflicts) || !in_array("Domain '{$domain}' already exists on this server", $conflicts),
            'data' => [
                'conflicts' => $conflicts,
                'disk_available_mb' => $availableMb,
                'uid_available' => empty(array_filter($conflicts, fn($c) => str_contains($c, 'UID'))),
            ],
        ]);
    }

    /**
     * POST /api/federation/prepare
     * Prepare destination for migration: create tentative user + DB (not active).
     */
    public function prepare(): void
    {
        header('Content-Type: application/json');
        $input = json_decode(file_get_contents('php://input'), true) ?? [];

        if ($this->rejectInvalidIdentity($input)) return;

        $migrationId = $input['migration_id'] ?? '';
        $domain      = $input['domain'] ?? '';
        $username    = $input['username'] ?? '';
        $uid         = (int)($input['system_uid'] ?? 0);
        $homeDir     = $input['home_dir'] ?? '';
        $docRoot     = $input['document_root'] ?? '';
        $phpVersion  = $input['php_version'] ?? '8.3';
        $shell       = $input['shell'] ?? '/usr/sbin/nologin';

        if (empty($domain) || empty($username)) {
            echo json_encode(['ok' => false, 'error' => 'domain and username are required']);
            return;
        }
        if (!$this->validMigrationId($migrationId)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'migration_id no válido']);
            return;
        }

        // Check domain not already hosted
        $existing = Database::fetchOne('SELECT id FROM hosting_accounts WHERE domain = :d', ['d' => $domain]);
        if ($existing) {
            echo json_encode(['ok' => false, 'error' => "Domain already exists: {$domain}"]);
            return;
        }

        // Auditoría 2026-11-30: el destino nunca adopta un usuario que ya exista (root, el
        // administrador, vmail o el de OTRA cuenta): solo el que creó un prepare anterior de esta
        // misma migración (reintento). Antes username=root acababa en «usermod -p <hash> root».
        $userExisted = trim((string)shell_exec('id -u ' . escapeshellarg($username) . ' 2>/dev/null')) !== '';
        if ($userExisted) {
            $why = SystemService::protectedSystemUserReason($username);
            $owner = Database::fetchOne('SELECT domain FROM hosting_accounts WHERE username = :u', ['u' => $username]);
            if ($why !== null || $owner || !$this->hasPrepareRecord($migrationId, $domain, $username)) {
                http_response_code(409);
                $reason = $why !== null ? "usuario del sistema protegido ({$why})"
                    : ($owner ? "es el usuario de otra cuenta de este servidor" : "ya existe en este servidor y no lo creó esta migración");
                FederationMigrationService::log($migrationId, 'prepare', 'error', "Prepare rechazado: el usuario {$username} {$reason}");
                echo json_encode(['ok' => false, 'error' => "El usuario {$username} {$reason}. Elimínalo o usa otro nombre."]);
                return;
            }
        }

        FederationMigrationService::log($migrationId, 'prepare', 'info', "Preparing destination for: {$domain}");

        // Try to preserve the origin UID; if taken, pass null so createSystemUser
        // allocates from the dedicated hosting band (never the OS/admin range) and
        // records the divergence — keeping federated nodes consistent.
        $assignedUid = null;
        if ($uid > 0) {
            $output = [];
            exec("getent passwd {$uid} 2>&1", $output, $rc);
            if ($rc !== 0) {
                $assignedUid = $uid; // UID available
            }
        }

        // Create system user (tentative — not added to hosting_accounts yet)
        $createdUid = SystemService::createSystemUser($username, $homeDir, $shell, $assignedUid);
        if ($createdUid === null) {
            echo json_encode(['ok' => false, 'error' => "Failed to create system user: {$username}"]);
            return;
        }

        // Auditoría 2026-11-30: estado del destino provisional (lo exigen finalize y rollback).
        FederationMigrationService::log($migrationId, 'prepare', 'info', 'Tentative destination state', [
            'domain'       => $domain,
            'username'     => $username,
            'uid'          => $createdUid,
            'created_user' => !$userExisted,
            'peer_id'      => (int)($_REQUEST['_api_peer_id'] ?? 0),
            'tentative'    => true,
        ]);

        // Set the same password hash as origin (preserves user's password).
        // Auditoría 2026-11-30: solo al usuario recién creado por esta migración y con formato crypt válido.
        $passwordHash = $input['password_hash'] ?? '';
        if (!empty($passwordHash) && $passwordHash !== '!' && $passwordHash !== '*') {
            if ($this->validPasswordHash($passwordHash) && SystemService::protectedSystemUserReason($username) === null) {
                SystemService::setPasswordHash($username, $passwordHash);
            } else {
                FederationMigrationService::log($migrationId, 'prepare', 'warn', 'Hash de contraseña no válido: no se aplica');
            }
        }

        // Create directory structure
        SystemService::createDirectories($username, $homeDir, $docRoot);

        // Create databases (tentative) — with original credentials from origin
        $databases = $input['databases'] ?? [];
        $dbCredentials = $input['db_credentials'] ?? [];
        $createdDbs = [];
        $dbErrors = [];
        foreach ($databases as $db) {
            $dbName = $db['db_name'] ?? '';
            $dbUser = $db['db_user'] ?? '';
            $dbType = $db['db_type'] ?? 'pgsql';

            if (empty($dbName)) continue;

            // Get original password from db_credentials (extracted from .env on origin)
            $dbPass = $dbCredentials[$dbName]['db_pass'] ?? '';

            if ($dbType === 'pgsql') {
                $out = [];
                $safeUser = str_replace('"', '""', $dbUser);
                $safePass = str_replace("'", "''", $dbPass);

                // Create user with original password (or no password if not available)
                if (!empty($dbPass)) {
                    exec("sudo -u postgres psql -c " . escapeshellarg("CREATE USER \"{$safeUser}\" WITH PASSWORD '{$safePass}'") . " 2>&1", $out, $rc1);
                } else {
                    exec("sudo -u postgres createuser " . escapeshellarg($dbUser) . " 2>&1", $out, $rc1);
                }

                exec("sudo -u postgres createdb -O " . escapeshellarg($dbUser) . " " . escapeshellarg($dbName) . " 2>&1", $out, $rc2);

                // Grant all privileges (ownership + schema access)
                exec("sudo -u postgres psql -c " . escapeshellarg("GRANT ALL PRIVILEGES ON DATABASE \"{$dbName}\" TO \"{$safeUser}\"") . " 2>&1", $out);

                // Verify DB exists
                exec("sudo -u postgres psql -lqt 2>/dev/null | grep -w " . escapeshellarg($dbName), $out, $rcVerify);
                if ($rcVerify !== 0) {
                    $dbErrors[] = "{$dbName} (pgsql): creation failed";
                } else {
                    $createdDbs[] = $dbName;
                }
            } else {
                $out = [];
                $safeUser = str_replace(['\\', "'"], ['\\\\', "\\'"], $dbUser);
                $safePass = str_replace(['\\', "'"], ['\\\\', "\\'"], $dbPass);
                $safeDb   = str_replace('`', '``', $dbName);

                $rc1 = $this->mysqlRun("CREATE DATABASE IF NOT EXISTS `{$safeDb}`", $out);

                if (!empty($dbPass)) {
                    $rc2 = $this->mysqlRun("CREATE USER IF NOT EXISTS '{$safeUser}'@'localhost' IDENTIFIED BY '{$safePass}'", $out);
                    $this->mysqlRun("ALTER USER '{$safeUser}'@'localhost' IDENTIFIED BY '{$safePass}'", $out);
                } else {
                    $rc2 = $this->mysqlRun("CREATE USER IF NOT EXISTS '{$safeUser}'@'localhost'", $out);
                }

                $rc3 = $this->mysqlRun("GRANT ALL ON `{$safeDb}`.* TO '{$safeUser}'@'localhost'", $out);
                $this->mysqlRun('FLUSH PRIVILEGES', $out);

                // Verify DB exists
                $rcVerify = $this->mysqlRun("USE `{$safeDb}`", $out);
                if ($rcVerify !== 0) {
                    $dbErrors[] = "{$dbName} (mysql): creation failed";
                } else {
                    $createdDbs[] = $dbName;
                }
            }
        }

        if (!empty($dbErrors)) {
            FederationMigrationService::log($migrationId, 'prepare', 'warn', "Some databases failed to create", ['errors' => $dbErrors]);
        }

        FederationMigrationService::log($migrationId, 'prepare', 'info', "Destination prepared", [
            'uid' => $createdUid,
            'databases' => $createdDbs,
            'domain' => $domain,
            'username' => $username,
        ]);

        echo json_encode([
            'ok' => true,
            'data' => [
                'uid' => $createdUid,
                'username' => $username,
                'databases' => $createdDbs,
            ],
        ]);
    }

    /**
     * POST /api/federation/finalize
     * Finalize hosting on destination: create FPM pool, Caddy route, activate account.
     */
    public function finalize(): void
    {
        header('Content-Type: application/json');
        $input = json_decode(file_get_contents('php://input'), true) ?? [];

        if ($this->rejectInvalidIdentity($input)) return;

        $migrationId = $input['migration_id'] ?? '';
        $domain      = $input['domain'] ?? '';
        $username    = $input['username'] ?? '';

        // Auditoría 2026-11-30: solo se activa lo que preparó /prepare en ESTE nodo para esa misma
        // migración, dominio y usuario (si no, cualquiera con token creaba un pool de PHP y una ruta
        // de Caddy con el usuario de otra cuenta).
        if (!$this->validMigrationId($migrationId) || $domain === '' || $username === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'migration_id, domain y username son obligatorios']);
            return;
        }
        if (SystemService::protectedSystemUserReason($username) !== null
            || !$this->hasPrepareRecord($migrationId, $domain, $username)) {
            http_response_code(409);
            echo json_encode(['ok' => false, 'error' => 'No hay un prepare de esta migración para ese dominio y usuario en este servidor']);
            return;
        }
        if (Database::fetchOne('SELECT id FROM hosting_accounts WHERE domain = :d', ['d' => $domain])) {
            http_response_code(409);
            echo json_encode(['ok' => false, 'error' => "El dominio {$domain} ya está activo en este servidor"]);
            return;
        }

        // Get account info from the prepare step
        $homeDir = "/var/www/vhosts/{$domain}";
        $docRoot = "{$homeDir}/httpdocs";

        // Try to read PHP version from existing account data or default
        $phpVersion = $input['php_version'] ?? '8.3';
        $hostingType = $input['hosting_type'] ?? 'php';

        FederationMigrationService::log($migrationId, 'finalize', 'info', "Finalizing hosting: {$domain} (type: {$hostingType})");

        // Create PHP-FPM pool
        SystemService::createFpmPool($username, $phpVersion, $homeDir);

        // Apply FPM pool config from origin (pm, max_children, etc.)
        $fpmConfig = $input['fpm_config'] ?? [];
        $phpConfig = $input['php_config'] ?? [];
        if (!empty($fpmConfig) || !empty($phpConfig)) {
            $poolFile = "/etc/php/{$phpVersion}/fpm/pool.d/{$username}.conf";
            if (file_exists($poolFile)) {
                $poolContent = file_get_contents($poolFile);

                // Auditoría 2026-11-30: LISTA BLANCA. El master de PHP-FPM corre como root y abre
                // rutas como access.log/slowlog/prefix, y PHP acepta auto_append_file,
                // include_path o sendmail_path: del otro nodo solo se copian los ajustes del
                // gestor de procesos y los límites que permite HostingPhpSettingsService,
                // con su misma validación. El resto se queda con los valores por defecto.
                $fpmAllowed = [
                    'pm'                        => '/^(static|dynamic|ondemand)$/',
                    'pm.max_children'           => '/^\d{1,5}$/',
                    'pm.start_servers'          => '/^\d{1,5}$/',
                    'pm.min_spare_servers'      => '/^\d{1,5}$/',
                    'pm.max_spare_servers'      => '/^\d{1,5}$/',
                    'pm.max_requests'           => '/^\d{1,8}$/',
                    'pm.process_idle_timeout'   => '/^\d{1,6}[smhd]?$/',
                    'request_terminate_timeout' => '/^\d{1,6}[smhd]?$/',
                ];
                $receivedCount = count((array)$fpmConfig) + count((array)$phpConfig);
                $cleanFpm = [];
                foreach ((array)$fpmConfig as $k => $v) {
                    $v = is_scalar($v) ? trim((string)$v) : '';
                    if (is_string($k) && isset($fpmAllowed[$k]) && preg_match($fpmAllowed[$k], $v)) {
                        $cleanFpm[$k] = $v;
                    }
                }
                $phpSubset = [];
                foreach ((array)$phpConfig as $k => $v) {
                    if (is_string($k) && isset(\MuseDockPanel\Services\HostingPhpSettingsService::ALLOWED[$k]) && is_scalar($v)) {
                        $phpSubset[$k] = (string)$v;
                    }
                }
                [$cleanPhp] = \MuseDockPanel\Services\HostingPhpSettingsService::validate($phpSubset);
                $fpmConfig = $cleanFpm;
                $phpConfig = $cleanPhp;
                $ignoredCount = $receivedCount - count($fpmConfig) - count($phpConfig);
                if ($ignoredCount > 0) {
                    FederationMigrationService::log($migrationId, 'finalize', 'info',
                        "Ajustes de PHP-FPM del origen no copiados (fuera de la lista blanca o no válidos): {$ignoredCount}");
                }

                // Apply FPM settings
                foreach ($fpmConfig as $key => $value) {
                    $pattern = '/^\s*' . preg_quote($key, '/') . '\s*=\s*.+$/m';
                    if (preg_match($pattern, $poolContent)) {
                        $poolContent = preg_replace($pattern, "{$key} = {$value}", $poolContent);
                    } else {
                        $poolContent .= "\n{$key} = {$value}\n";
                    }
                }

                // Apply PHP settings
                foreach ($phpConfig as $key => $value) {
                    $directive = "php_admin_value[{$key}]";
                    $pattern = '/^\s*php(?:_admin)?_value\[' . preg_quote($key, '/') . '\]\s*=\s*.+$/m';
                    if (preg_match($pattern, $poolContent)) {
                        $poolContent = preg_replace($pattern, "{$directive} = {$value}", $poolContent);
                    } else {
                        $poolContent .= "\n{$directive} = {$value}\n";
                    }
                }

                file_put_contents($poolFile, $poolContent);
                exec("systemctl reload php{$phpVersion}-fpm 2>&1");

                FederationMigrationService::log($migrationId, 'finalize', 'info',
                    'FPM pool config applied: pm=' . ($fpmConfig['pm'] ?? 'default') . ', PHP settings: ' . count($phpConfig));
            }
        }

        // Add Caddy route
        SystemService::addCaddyRoute($domain, $docRoot, $username, $phpVersion, $hostingType);

        // Set proper ownership (critical — failure here means broken permissions)
        $chownOut = [];
        exec("chown -R " . escapeshellarg($username) . ":www-data " . escapeshellarg($homeDir) . " 2>&1", $chownOut, $chownRc);
        if ($chownRc !== 0) {
            $chownError = implode("\n", $chownOut);
            FederationMigrationService::log($migrationId, 'finalize', 'error', "chown failed: {$chownError}");
            // Don't abort — try to continue. Log but the verify step will catch permission issues.
            // Admin can fix manually if needed.
        }

        // Verify ownership actually took effect
        $stat = @stat($docRoot);
        if ($stat) {
            $ownerInfo = posix_getpwuid($stat['uid']);
            if (($ownerInfo['name'] ?? '') !== $username) {
                FederationMigrationService::log($migrationId, 'finalize', 'warn',
                    "Ownership mismatch after chown: expected {$username}, got " . ($ownerInfo['name'] ?? 'unknown'));
            }
        }

        // Insert into hosting_accounts (now officially exists on this server)
        $accountId = Database::insert('hosting_accounts', [
            'domain'        => $domain,
            'username'      => $username,
            'system_uid'    => (int)trim(shell_exec("id -u " . escapeshellarg($username) . " 2>/dev/null") ?: '0'),
            'home_dir'      => $homeDir,
            'document_root' => $docRoot,
            'php_version'   => $phpVersion,
            'hosting_type'  => $hostingType,
            'fpm_socket'    => "/run/php/php{$phpVersion}-fpm-{$username}.sock",
            'status'        => 'active',
            'shell'         => '/usr/sbin/nologin',
            'disk_quota_mb' => (int)($input['disk_quota_mb'] ?? 0),
            'description'   => $input['description'] ?? '',
            'customer_id'   => !empty($input['customer_id']) ? (int)$input['customer_id'] : null,
        ]);

        // Recreate databases in hosting_databases
        $databases = $input['databases'] ?? [];
        foreach ($databases as $db) {
            Database::insert('hosting_databases', [
                'account_id' => $accountId,
                'db_name'    => $db['db_name'] ?? '',
                'db_user'    => $db['db_user'] ?? '',
                'db_type'    => $db['db_type'] ?? 'pgsql',
            ]);
        }

        // Recreate subdomains (DB records + Caddy routes)
        $subdomains = $input['subdomains'] ?? [];
        foreach ($subdomains as $sub) {
            $subFqdn = $sub['subdomain'] ?? '';
            $subDocRoot = $sub['document_root'] ?? '';
            $subPhpVer = $sub['php_version'] ?? $phpVersion;

            if (empty($subFqdn)) continue;

            $subHostingType = $sub['hosting_type'] ?? 'php';

            Database::insert('hosting_subdomains', [
                'account_id'    => $accountId,
                'subdomain'     => $subFqdn,
                'document_root' => $subDocRoot,
                'php_version'   => $subPhpVer,
                'hosting_type'  => $subHostingType,
                'status'        => 'active',
            ]);

            // Create Caddy route for subdomain with correct hosting type
            if (!empty($subDocRoot)) {
                SystemService::addCaddyRoute($subFqdn, $subDocRoot, $username, $subPhpVer, $subHostingType);
            }
        }

        // Recreate domain aliases (DB records + Caddy routes for aliases, redirects for redirects)
        $aliases = $input['aliases'] ?? [];
        foreach ($aliases as $alias) {
            $aliasDomain = $alias['domain'] ?? '';
            $aliasType = $alias['type'] ?? 'alias';

            if (empty($aliasDomain)) continue;

            Database::insert('hosting_domain_aliases', [
                'hosting_account_id' => $accountId,
                'domain'             => $aliasDomain,
                'type'               => $aliasType,
                'redirect_code'      => $alias['redirect_code'] ?? null,
            ]);

            // Create Caddy route: alias = same content as main, redirect = 301/302
            if ($aliasType === 'alias') {
                SystemService::addCaddyRoute($aliasDomain, $docRoot, $username, $phpVersion);
            }
        }

        FederationMigrationService::log($migrationId, 'finalize', 'info', "Hosting finalized on destination", [
            'account_id' => $accountId,
        ]);

        echo json_encode([
            'ok' => true,
            'data' => ['account_id' => $accountId],
        ]);
    }

    /**
     * POST /api/federation/verify
     * Verify hosting works on destination. Multi-layer checks:
     *   1. HTTP 200 on main domain
     *   2. Response body > 500 bytes (not empty/error page)
     *   3. No "Fatal error" / "Parse error" in response
     *   4. PHP execution works (via direct FPM socket test)
     *   5. Database connectivity (if databases exist)
     *   6. Key static assets reachable (CSS/JS/images)
     *   7. File ownership correct
     */
    public function verify(): void
    {
        header('Content-Type: application/json');
        $input = json_decode(file_get_contents('php://input'), true) ?? [];

        $domain = $input['domain'] ?? '';
        $checks = [];

        // 1. Main page HTTP check (via HTTPS + SNI using local resolve, bypass DNS)
        // Use HTTPS because Caddy routes match on TLS SNI + Host header.
        $targetHost = strtolower(trim((string)$domain));
        if ($targetHost === '' || !preg_match('/^[a-z0-9.-]+$/', $targetHost)) {
            echo json_encode(['ok' => false, 'error' => 'Invalid domain for verification']);
            return;
        }

        $verifyUrl = "https://{$targetHost}/";
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_RESOLVE => ["{$targetHost}:443:127.0.0.1"],
        ];
        $localCaddyCa = TlsClient::detectLocalCaddyCaFile();
        $opts = array_replace($opts, TlsClient::forUrl($verifyUrl, [
            'tls_ca_file' => $localCaddyCa,
        ]));

        $ch = curl_init($verifyUrl);
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        $checks['http_ok'] = $httpCode >= 200 && $httpCode < 400;
        $checks['http_code'] = $httpCode;
        $checks['response_size'] = strlen($body ?: '');
        $checks['size_ok'] = strlen($body ?: '') > 500;
        $checks['no_fatal'] = !str_contains($body ?: '', 'Fatal error')
                            && !str_contains($body ?: '', 'Parse error')
                            && !str_contains($body ?: '', 'syntax error')
                            && !str_contains($body ?: '', 'SQLSTATE[');
        $checks['curl_error'] = $error ?: null;

        // 2. PHP execution test (FPM socket direct)
        $account = Database::fetchOne('SELECT * FROM hosting_accounts WHERE domain = :d', ['d' => $domain]);
        if ($account) {
            $fpmSocket = $account['fpm_socket'] ?? "/run/php/php" . ($account['php_version'] ?? '8.3') . "-fpm-{$account['username']}.sock";
            $checks['fpm_socket_exists'] = file_exists($fpmSocket);

            // 3. Database connectivity (test each DB)
            $databases = Database::fetchAll('SELECT * FROM hosting_databases WHERE account_id = :aid', ['aid' => $account['id']]);
            $checks['databases_ok'] = true;
            $checks['databases_checked'] = 0;
            foreach ($databases as $db) {
                $checks['databases_checked']++;
                if (($db['db_type'] ?? 'pgsql') === 'pgsql') {
                    $out = [];
                    exec("psql -U " . escapeshellarg($db['db_user']) . " -d " . escapeshellarg($db['db_name']) . " -c 'SELECT 1' 2>&1", $out, $rc);
                    if ($rc !== 0) $checks['databases_ok'] = false;
                } else {
                    $out = [];
                    exec("mysql -u " . escapeshellarg($db['db_user']) . " " . escapeshellarg($db['db_name']) . " -e 'SELECT 1' 2>&1", $out, $rc);
                    if ($rc !== 0) $checks['databases_ok'] = false;
                }
            }

            // 4. File ownership check
            $docRoot = $account['document_root'];
            if (is_dir($docRoot)) {
                $stat = stat($docRoot);
                $ownerInfo = posix_getpwuid($stat['uid'] ?? 0);
                $checks['ownership_ok'] = ($ownerInfo['name'] ?? '') === $account['username'];
                $checks['owner'] = $ownerInfo['name'] ?? 'unknown';
            } else {
                $checks['ownership_ok'] = false;
                $checks['owner'] = 'dir_missing';
            }

            // 5. Static assets spot check (look for common files)
            $checks['assets_checked'] = 0;
            $checks['assets_found'] = 0;
            $assetPatterns = ['*.css', '*.js', '*.png', '*.jpg', '*.ico'];
            foreach ($assetPatterns as $pattern) {
                $found = glob("{$docRoot}/{$pattern}") ?: glob("{$docRoot}/wp-content/**/{$pattern}");
                if (!empty($found)) {
                    $checks['assets_found']++;
                }
                $checks['assets_checked']++;
            }
        }

        // Pass/fail decision: core checks must pass, others are warnings
        $allOk = $checks['http_ok'] && $checks['size_ok'] && $checks['no_fatal'];
        if (isset($checks['fpm_socket_exists']) && !$checks['fpm_socket_exists']) {
            $allOk = false;
        }

        echo json_encode([
            'ok' => $allOk,
            'data' => $checks,
        ]);
    }

    /**
     * GET /api/federation/server-info
     * Return local server info (public IP, disk, PHP versions).
     */
    public function serverInfo(): void
    {
        header('Content-Type: application/json');
        echo json_encode([
            'ok' => true,
            'data' => FederationService::getServerInfo(),
        ]);
    }

    /**
     * POST /api/federation/install-ssh-key
     * Install a remote peer's SSH public key in authorized_keys.
     */
    public function installSshKey(): void
    {
        header('Content-Type: application/json');
        $input = json_decode(file_get_contents('php://input'), true) ?? [];

        $publicKey = $input['public_key'] ?? '';
        if (empty($publicKey)) {
            echo json_encode(['ok' => false, 'error' => 'public_key is required']);
            return;
        }

        FederationService::installSshKey($publicKey);

        // Return our own public key for bidirectional exchange
        $localKeyPath = '/root/.ssh/id_ed25519.pub';
        $localKey = file_exists($localKeyPath) ? trim(file_get_contents($localKeyPath)) : null;

        echo json_encode([
            'ok' => true,
            'data' => ['peer_public_key' => $localKey],
        ]);
    }

    /**
     * POST /api/federation/rollback
     * Clean up tentative resources created during a failed/cancelled migration.
     */
    public function rollback(): void
    {
        header('Content-Type: application/json');
        $input = json_decode(file_get_contents('php://input'), true) ?? [];

        if ($this->rejectInvalidIdentity($input)) return;

        $migrationId = $input['migration_id'] ?? '';
        $domain      = $input['domain'] ?? '';
        $username    = $input['username'] ?? '';
        // Nunca borrar usuarios del sistema (UID < 1000) ni con dominio vacío (evita rm -rf del directorio padre)
        if ($domain === '') {
            echo json_encode(['ok' => false, 'error' => 'domain is required']);
            return;
        }
        if ($username !== '') {
            $rbUid = trim((string)shell_exec('id -u ' . escapeshellarg($username) . ' 2>/dev/null'));
            // Auditoría 2026-11-30: también el 1000 y cualquier usuario que no sea de hosting.
            if (($rbUid !== '' && (int)$rbUid <= 1000) || SystemService::protectedSystemUserReason($username) !== null) {
                http_response_code(403);
                echo json_encode(['ok' => false, 'error' => 'Usuario del sistema protegido']);
                return;
            }
        }

        // Auditoría 2026-11-30: rollback borra bases, carpeta y usuario. Solo se permite si ESTE nodo
        // tiene registrado un prepare de esa migración para ese dominio y usuario. El re-clonado
        // forzado (migration_id «reclone-<n>») borra el clon que dejó una migración anterior: vale
        // el prepare de cualquier migración para ese mismo dominio y usuario. Sin registro: 409 sin tocar nada.
        if (!$this->validMigrationId($migrationId) || $username === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'migration_id y username son obligatorios']);
            return;
        }
        $isReclone = str_starts_with($migrationId, 'reclone-');
        $acctOwner = Database::fetchOne('SELECT username FROM hosting_accounts WHERE domain = :d', ['d' => $domain]);
        if (($acctOwner && (string)$acctOwner['username'] !== $username)
            || !$this->hasPrepareRecord($migrationId, $domain, $username, $isReclone)) {
            http_response_code(409);
            echo json_encode(['ok' => false, 'error' => 'No hay un destino preparado por esta migración para ese dominio y usuario: no se borra nada']);
            return;
        }

        FederationMigrationService::log($migrationId, 'rollback', 'info', "Rolling back destination: {$domain}");

        // Remove Caddy route (if exists)
        $config = require PANEL_ROOT . '/config/panel.php';
        $caddyApi = $config['caddy_api'] ?? 'http://localhost:2019';
        $routeId = SystemService::caddyRouteId($domain);

        $ch = curl_init("{$caddyApi}/id/{$routeId}");
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => 'DELETE', CURLOPT_RETURNTRANSFER => true]);
        curl_exec($ch);
        curl_close($ch);

        // Remove FPM pool
        $phpVersions = ['7.4', '8.0', '8.1', '8.2', '8.3', '8.4'];
        foreach ($phpVersions as $v) {
            $poolFile = "/etc/php/{$v}/fpm/pool.d/{$username}.conf";
            if (file_exists($poolFile)) {
                @unlink($poolFile);
                @exec("systemctl reload php{$v}-fpm 2>&1");
            }
        }

        // Remove databases BEFORE deleting the account (so the FK query still works)
        $account = Database::fetchOne('SELECT id FROM hosting_accounts WHERE domain = :d', ['d' => $domain]);
        if ($account) {
            $databases = Database::fetchAll(
                'SELECT * FROM hosting_databases WHERE account_id = :aid',
                ['aid' => $account['id']]
            );
            // Drop system-level databases first
            foreach ($databases as $db) {
                if (($db['db_type'] ?? 'pgsql') === 'pgsql') {
                    exec("sudo -u postgres dropdb --if-exists " . escapeshellarg($db['db_name']) . " 2>&1", $out, $rc);
                    exec("sudo -u postgres dropuser --if-exists " . escapeshellarg($db['db_user']) . " 2>&1", $out, $rc);
                } else {
                    $rc = $this->mysqlRun('DROP DATABASE IF EXISTS `' . str_replace('`', '``', (string)$db['db_name']) . '`', $out);
                    $rc = $this->mysqlRun("DROP USER IF EXISTS '" . str_replace(['\\', "'"], ['\\\\', "\\'"], (string)$db['db_user']) . "'@'localhost'", $out);
                }
                FederationMigrationService::log($migrationId, 'rollback', 'info',
                    "Dropped database: {$db['db_name']} (rc: " . ($rc ?? '?') . ")");
            }
            // Delete DB records
            Database::delete('hosting_databases', 'account_id = :aid', ['aid' => $account['id']]);
            Database::delete('hosting_subdomains', 'account_id = :aid', ['aid' => $account['id']]);
            Database::delete('hosting_domain_aliases', 'hosting_account_id = :aid', ['aid' => $account['id']]);
        }

        // Remove hosting_accounts record
        Database::delete('hosting_accounts', 'domain = :d', ['d' => $domain]);

        // Delete system user and files
        if (!empty($username)) {
            exec("pkill -u " . escapeshellarg($username) . " 2>&1", $out, $rc);
            exec("userdel -r " . escapeshellarg($username) . " 2>&1", $out, $rc);
        }

        // Also clean home directory
        $homeDir = "/var/www/vhosts/{$domain}";
        if (is_dir($homeDir)) {
            exec("rm -rf " . escapeshellarg($homeDir) . " 2>&1", $out, $rc);
        }

        FederationMigrationService::log($migrationId, 'rollback', 'info', "Destination cleanup completed: {$domain}");

        echo json_encode(['ok' => true]);
    }

    /**
     * POST /api/federation/complete
     * Notification from origin that migration is fully complete.
     * Triggers slave sync on the destination master so obelix/filemon get the new hosting.
     */
    public function complete(): void
    {
        header('Content-Type: application/json');
        $input = json_decode(file_get_contents('php://input'), true) ?? [];

        if ($this->rejectInvalidIdentity($input)) return;

        $migrationId = $input['migration_id'] ?? '';
        $domain = $input['domain'] ?? '';

        FederationMigrationService::log($migrationId, 'complete', 'info', 'Migration completed notification received from origin');

        // Trigger slave sync: enqueue create_hosting to all web slave nodes
        // This is the same mechanism used when a hosting is created normally.
        // Only sync if the hosting is fully operational (status = active, FPM running).
        if (Settings::get('cluster_role', 'standalone') === 'master' && !empty($domain)) {
            $account = Database::fetchOne('SELECT * FROM hosting_accounts WHERE domain = :d', ['d' => $domain]);
            if ($account) {
                // Sanity check: FPM socket exists = hosting is operational
                $fpmSocket = $account['fpm_socket'] ?? '';
                if ($fpmSocket && !file_exists($fpmSocket)) {
                    FederationMigrationService::log($migrationId, 'complete', 'warn',
                        "FPM socket missing ({$fpmSocket}) — slave sync will proceed but hosting may not be fully operational");
                }
                $nodes = ClusterService::getWebNodes();
                foreach ($nodes as $node) {
                    ClusterService::enqueue((int)$node['id'], 'sync-hosting', [
                        'hosting_action' => 'create_hosting',
                        'hosting_data' => [
                            'username'       => $account['username'],
                            'domain'         => $account['domain'],
                            'home_dir'       => $account['home_dir'],
                            'document_root'  => $account['document_root'],
                            'php_version'    => $account['php_version'] ?? '8.3',
                            'uid'            => $account['system_uid'],
                            'shell'          => $account['shell'] ?? '/usr/sbin/nologin',
                            'disk_quota_mb'  => $account['disk_quota_mb'] ?? 0,
                        ],
                    ]);
                }
                FederationMigrationService::log($migrationId, 'complete', 'info',
                    'Slave sync enqueued for ' . count($nodes) . ' web nodes');
            }
        }

        echo json_encode(['ok' => true]);
    }

    /**
     * POST /api/federation/handshake
     * Bidirectional peer registration. When panel A adds panel B,
     * panel A calls this endpoint on panel B so B auto-registers A.
     */
    public function handshake(): void
    {
        header('Content-Type: application/json');
        $input = json_decode(file_get_contents('php://input'), true) ?? [];

        $peerName    = $input['name'] ?? '';
        $peerApiUrl  = $input['api_url'] ?? '';
        $peerToken   = $input['auth_token'] ?? '';
        $sshHost     = $input['ssh_host'] ?? '';
        $sshPort     = (int)($input['ssh_port'] ?? 22);
        $sshUser     = $input['ssh_user'] ?? 'root';
        $sshKeyPath  = $input['ssh_key_path'] ?? '/root/.ssh/id_ed25519';
        $publicKey   = $input['public_key'] ?? '';

        if (empty($peerName) || empty($peerApiUrl) || empty($peerToken)) {
            echo json_encode(['ok' => false, 'error' => 'name, api_url, and auth_token are required']);
            return;
        }

        // Auditoría 2026-11-30: datos del peer con formato estricto (se usan luego en ssh/rsync).
        $sshHostOk = $sshHost === '' || (is_string($sshHost) && (filter_var($sshHost, FILTER_VALIDATE_IP)
            || preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/i', $sshHost)));
        if (!is_string($peerName) || !preg_match('/^[A-Za-z0-9._ ()-]{1,100}$/', $peerName)
            || !is_string($peerApiUrl) || !filter_var($peerApiUrl, FILTER_VALIDATE_URL) || !str_starts_with($peerApiUrl, 'https://')
            || !is_string($peerToken) || strlen($peerToken) > 512 || preg_match('/\s/', $peerToken)
            || !$sshHostOk || $sshPort < 1 || $sshPort > 65535
            || !is_string($sshUser) || !preg_match('/^[a-z_][a-z0-9_-]{0,31}$/i', $sshUser)
            || !is_string($sshKeyPath) || !preg_match('#^/root/\.ssh/[A-Za-z0-9._-]+$#', $sshKeyPath) || str_contains($sshKeyPath, '..')
            || !is_string($publicKey)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Datos del peer no válidos']);
            return;
        }

        // Check if auto-accept is enabled (default: no — requires manual approval)
        $autoAccept = Settings::get('federation_auto_accept_peers', '0') === '1';

        // Check if this peer is already registered
        $existing = Database::fetchOne('SELECT id, status, metadata FROM federation_peers WHERE api_url = :url', ['url' => rtrim($peerApiUrl, '/')]);

        // Auditoría 2026-11-30: un handshake solo puede actualizar el registro del peer que se
        // autentica con SU token. Antes, quien tuviera el token local reescribía el auth_token y el
        // ssh_host de cualquier peer ya aprobado con solo poner su api_url. Un registro pendiente de
        // aprobación solo lo puede rehacer la misma IP que lo creó.
        if ($existing) {
            $callerPeerId = (int)($_REQUEST['_api_peer_id'] ?? 0);
            $fromIp = \MuseDockPanel\Security\ClientIp::resolve();
            $meta = is_array($existing['metadata'] ?? null) ? $existing['metadata'] : (json_decode((string)($existing['metadata'] ?? ''), true) ?: []);
            $samePeer = $callerPeerId > 0 && $callerPeerId === (int)$existing['id'];
            $samePending = ($existing['status'] ?? '') === 'pending_approval'
                && $fromIp !== '' && hash_equals((string)($meta['handshake_client_ip'] ?? ''), $fromIp);
            if (!$samePeer && !$samePending) {
                LogService::log('federation.handshake.rejected', $peerName,
                    "Handshake rechazado: intenta reescribir el peer #{$existing['id']} ({$peerApiUrl}) sin su token (desde {$fromIp})");
                http_response_code(409);
                echo json_encode(['ok' => false, 'error' => 'Ese panel ya está registrado aquí. Para volver a emparejarlo, bórralo antes en este panel.']);
                return;
            }
        }

        // Mientras el admin no lo apruebe: ni clave SSH instalada.
        $isPending = !$autoAccept && (!$existing || ($existing['status'] ?? '') === 'pending_approval');
        if ($existing) {
            // Update existing peer (already approved)
            FederationService::updatePeer($existing['id'], [
                'name'         => $peerName,
                'auth_token'   => $peerToken,
                'ssh_host'     => $sshHost,
                'ssh_port'     => $sshPort,
                'ssh_user'     => $sshUser,
                'ssh_key_path' => $sshKeyPath,
            ]);
            $peerId = $existing['id'];
        } elseif ($autoAccept) {
            // Auto-accept: register new peer directly
            $result = FederationService::addPeer($peerName, $peerApiUrl, $peerToken, [
                'host'     => $sshHost,
                'port'     => $sshPort,
                'user'     => $sshUser,
                'key_path' => $sshKeyPath,
            ]);
            if (!$result['ok']) {
                echo json_encode($result);
                return;
            }
            $peerId = $result['id'];
        } else {
            // Manual approval required: create peer in 'pending_approval' status
            $encryptedToken = \MuseDockPanel\Services\ReplicationService::encryptPassword($peerToken);
            $peerId = Database::insert('federation_peers', [
                'name'         => $peerName,
                'api_url'      => rtrim($peerApiUrl, '/'),
                'auth_token'   => $encryptedToken,
                'ssh_host'     => $sshHost,
                'ssh_port'     => $sshPort,
                'ssh_user'     => $sshUser,
                'ssh_key_path' => $sshKeyPath,
                'status'       => 'pending_approval',
                'metadata'     => json_encode(['handshake_from' => $_SERVER['REMOTE_ADDR'] ?? '', 'handshake_at' => date('Y-m-d H:i:s'),
                    'handshake_client_ip' => \MuseDockPanel\Security\ClientIp::resolve()]),
            ]);
            LogService::log('federation.handshake.pending', $peerName,
                "Peer handshake received — pending admin approval (from: " . ($_SERVER['REMOTE_ADDR'] ?? '') . ")");
        }

        // Install SSH key if provided
        if (!empty($publicKey) && !$isPending) {
            FederationService::installSshKey($publicKey);
        }

        // Return our info so the caller can update their records
        $localKeyPath = $sshKeyPath . '.pub';
        if (!file_exists($localKeyPath)) {
            $localKeyPath = '/root/.ssh/id_ed25519.pub';
        }
        $localPublicKey = file_exists($localKeyPath) ? trim(file_get_contents($localKeyPath)) : null;

        // Auditoría 2026-11-30: ya NO se devuelve cluster_local_token (con él un peer federado era
        // «nodo 0» en /api/cluster/action). Ningún cliente lo usaba (performHandshake ignora este
        // campo): se deja vacío para que los paneles antiguos sigan leyendo la misma respuesta.
        echo json_encode([
            'ok' => true,
            'data' => [
                'peer_id'         => $peerId,
                'hostname'        => gethostname(),
                'public_key'      => $localPublicKey,
                'auth_token'      => '',
            ],
        ]);
    }

    /**
     * POST /api/federation/pause-sync
     * Hard-stop slave sync for a specific domain during migration.
     *
     * Three-layer blocking:
     *   1. Setting flag (soft) — workers check this
     *   2. Add domain to filesync_exclusions_list (hard) — rsync --exclude skips it
     *   3. Reload lsyncd config (hard) — real-time sync also excludes it
     *
     * Auto-expires after 2 hours to prevent permanent sync blockage.
     */
    public function pauseSync(): void
    {
        header('Content-Type: application/json');
        $input = json_decode(file_get_contents('php://input'), true) ?? [];

        if ($this->rejectInvalidIdentity($input)) return;

        $migrationId = $input['migration_id'] ?? '';
        $domain = $input['domain'] ?? '';
        $action = $input['action'] ?? 'pause'; // 'pause' or 'resume'

        if (empty($domain)) {
            echo json_encode(['ok' => false, 'error' => 'domain is required']);
            return;
        }

        $exclusionsList = Settings::get('filesync_exclusions_list', '');
        $exclusions = array_filter(array_map('trim', explode("\n", $exclusionsList)));

        if ($action === 'pause') {
            // 1. Setting flag (checked by workers)
            Settings::set("federation_sync_paused_{$domain}", '1');
            // Store expiry timestamp (auto-expire after 2 hours)
            Settings::set("federation_sync_paused_{$domain}_expires", (string)(time() + 7200));

            // 2. Add to exclusions list (hard block for rsync)
            $domainPath = "/var/www/vhosts/{$domain}";
            if (!in_array($domainPath, $exclusions)) {
                $exclusions[] = $domainPath;
                Settings::set('filesync_exclusions_list', implode("\n", $exclusions));
            }

            // 3. Reload lsyncd if running (picks up new exclusions)
            exec('systemctl is-active lsyncd 2>/dev/null', $out, $rc);
            if ($rc === 0) {
                // Regenerate lsyncd config with new exclusion
                \MuseDockPanel\Services\FileSyncService::generateLsyncdConfig();
                exec('systemctl reload lsyncd 2>&1');
            }

            FederationMigrationService::log($migrationId, 'sync_pause', 'info',
                "Slave sync HARD-STOPPED for: {$domain} (exclusion + lsyncd reload, expires in 2h)");
        } else {
            // Resume: remove all three layers
            Settings::set("federation_sync_paused_{$domain}", '0');
            Settings::set("federation_sync_paused_{$domain}_expires", '');

            // Remove from exclusions list
            $domainPath = "/var/www/vhosts/{$domain}";
            $exclusions = array_filter($exclusions, fn($e) => $e !== $domainPath);
            Settings::set('filesync_exclusions_list', implode("\n", $exclusions));

            // Reload lsyncd
            exec('systemctl is-active lsyncd 2>/dev/null', $out, $rc);
            if ($rc === 0) {
                \MuseDockPanel\Services\FileSyncService::generateLsyncdConfig();
                exec('systemctl reload lsyncd 2>&1');
            }

            FederationMigrationService::log($migrationId, 'sync_pause', 'info',
                "Slave sync RESUMED for: {$domain}");
        }

        echo json_encode(['ok' => true]);
    }

    // ═══════════════════════════════════════════════════════════════
    // Backup API (federation peers as remote backup storage)
    // ═══════════════════════════════════════════════════════════════

    private const BACKUP_DIR = '/opt/musedock-panel/storage/backups';

    /**
     * Nombre de copia seguro: una sola carpeta, sin "." ni "..". Antes basename('..') pasaba y
     * backups/delete o un receive-upload fallido hacían rm -rf de la carpeta storage/.
     */
    private static function safeBackupName(mixed $name): string
    {
        $name = basename((string)$name);
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._@+-]{0,200}$/', $name) && !str_contains($name, '..') ? $name : '';
    }

    /**
     * GET /api/federation/backups/list
     * List all backups on this panel.
     */
    public function backupsList(): void
    {
        header('Content-Type: application/json');

        $backups = [];
        $dir = self::BACKUP_DIR;
        if (is_dir($dir)) {
            foreach (glob("{$dir}/*/metadata.json") as $metaFile) {
                $meta = @json_decode(file_get_contents($metaFile), true);
                if (!$meta) continue;

                $backupDir = dirname($metaFile);
                $meta['dir_name'] = basename($backupDir);

                // Calculate size
                $size = 0;
                foreach (glob("{$backupDir}/*") as $f) {
                    if (is_file($f)) $size += filesize($f);
                }
                if (is_dir("{$backupDir}/databases")) {
                    foreach (glob("{$backupDir}/databases/*") as $f) {
                        if (is_file($f)) $size += filesize($f);
                    }
                }
                $meta['size_bytes'] = $size;
                $meta['size_human'] = $size >= 1048576 ? round($size / 1048576, 1) . ' MB' : round($size / 1024) . ' KB';

                $backups[] = $meta;
            }
        }

        usort($backups, fn($a, $b) => strtotime($b['date'] ?? '0') - strtotime($a['date'] ?? '0'));

        echo json_encode([
            'ok' => true,
            'data' => ['backups' => $backups, 'count' => count($backups)],
        ]);
    }

    /**
     * POST /api/federation/backups/receive
     * Receive a backup sent via rsync. Called after rsync completes to confirm receipt.
     */
    public function backupsReceive(): void
    {
        header('Content-Type: application/json');
        $input = json_decode(file_get_contents('php://input'), true) ?? [];

        $backupName = self::safeBackupName($input['backup_name'] ?? '');
        if (empty($backupName)) {
            echo json_encode(['ok' => false, 'error' => 'backup_name is required']);
            return;
        }

        $backupPath = self::BACKUP_DIR . '/' . $backupName;
        if (!is_dir($backupPath) || !file_exists($backupPath . '/metadata.json')) {
            echo json_encode(['ok' => false, 'error' => 'Backup not found after transfer']);
            return;
        }

        echo json_encode(['ok' => true]);
    }

    /**
     * GET /api/federation/backups/download?backup_name=xxx
     * Stream a backup as tar.gz for download.
     */
    public function backupsDownload(): void
    {
        $backupName = self::safeBackupName($_GET['backup_name'] ?? '');
        if (empty($backupName)) {
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'error' => 'backup_name is required']);
            return;
        }

        $backupPath = self::BACKUP_DIR . '/' . $backupName;
        if (!is_dir($backupPath) || !file_exists($backupPath . '/metadata.json')) {
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'error' => 'Backup not found']);
            return;
        }

        // Stream as tar.gz
        header('Content-Type: application/gzip');
        header('Content-Disposition: attachment; filename="' . $backupName . '.tar.gz"');
        passthru('tar czf - -C ' . escapeshellarg($backupPath) . ' . 2>/dev/null');
    }

    /**
     * POST /api/federation/backups/receive-upload
     * Receive a backup via HTTP multipart upload (for environments with limited SSH).
     */
    public function backupsReceiveUpload(): void
    {
        header('Content-Type: application/json');

        $backupName = self::safeBackupName($_POST['backup_name'] ?? '');
        if (empty($backupName) || !isset($_FILES['backup'])) {
            echo json_encode(['ok' => false, 'error' => 'backup_name and backup file are required']);
            return;
        }

        $uploadedFile = $_FILES['backup']['tmp_name'] ?? '';
        if (!$uploadedFile || !file_exists($uploadedFile)) {
            echo json_encode(['ok' => false, 'error' => 'Upload failed']);
            return;
        }

        $backupPath = self::BACKUP_DIR . '/' . $backupName;
        @mkdir($backupPath, 0750, true);

        // Extract tar
        $cmd = sprintf('tar xf %s -C %s 2>&1', escapeshellarg($uploadedFile), escapeshellarg($backupPath));
        exec($cmd, $out, $rc);

        if ($rc !== 0 || !file_exists($backupPath . '/metadata.json')) {
            exec('rm -rf ' . escapeshellarg($backupPath));
            echo json_encode(['ok' => false, 'error' => 'Failed to extract backup (exit ' . $rc . ')']);
            return;
        }

        echo json_encode(['ok' => true]);
    }

    /**
     * POST /api/federation/backups/delete
     * Delete a backup on this panel.
     */
    public function backupsDelete(): void
    {
        header('Content-Type: application/json');
        $input = json_decode(file_get_contents('php://input'), true) ?? [];

        $backupName = self::safeBackupName($input['backup_name'] ?? '');
        if (empty($backupName)) {
            echo json_encode(['ok' => false, 'error' => 'backup_name is required']);
            return;
        }

        $backupPath = self::BACKUP_DIR . '/' . $backupName;
        if (!is_dir($backupPath)) {
            echo json_encode(['ok' => false, 'error' => 'Backup not found']);
            return;
        }

        exec('rm -rf ' . escapeshellarg($backupPath) . ' 2>&1', $out, $rc);
        echo json_encode(['ok' => $rc === 0]);
    }
}
