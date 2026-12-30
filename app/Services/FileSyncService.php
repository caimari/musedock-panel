<?php
namespace MuseDockPanel\Services;

use MuseDockPanel\Database;
use MuseDockPanel\Settings;
use MuseDockPanel\Security\TlsClient;

/**
 * FileSyncService — Handles file synchronization between master and slave nodes.
 *
 * Supports two methods:
 *   - SSH (rsync): Classic rsync over SSH, works well over WireGuard (~5 MB/s)
 *   - HTTPS (API): Tar + POST via panel API, faster between VPS (~24 MB/s), no SSH needed
 */
class FileSyncService
{
    // ═══════════════════════════════════════════════════════════════
    // Configuration helpers
    // ═══════════════════════════════════════════════════════════════

    /** Fichero de huellas SSH de las máquinas a las que copia el panel. */
    public const KNOWN_HOSTS = '/etc/musedock/filesync_known_hosts';

    /**
     * Opciones SSH de identidad de la otra máquina: la primera vez se guarda su huella
     * (accept-new) y después se exige la misma. Antes no se comprobaba
     * (StrictHostKeyChecking=no + /dev/null): otra máquina que se hiciera pasar por la
     * copia habría recibido los ficheros. Si la huella cambia (máquina reinstalada) la
     * copia se para y se avisa; se olvida al volver a configurar o emparejar el destino.
     */
    public static function hostKeyOpts(): string
    {
        if (!is_dir(dirname(self::KNOWN_HOSTS))) {
            @mkdir(dirname(self::KNOWN_HOSTS), 0700, true);
        }
        return '-o StrictHostKeyChecking=accept-new -o UserKnownHostsFile=' . self::KNOWN_HOSTS;
    }

    /** Olvida la huella guardada de una máquina (destino reconfigurado o reinstalado). */
    public static function forgetHostKey(string $host): void
    {
        $host = trim($host);
        if ($host === '' || !is_file(self::KNOWN_HOSTS)) {
            return;
        }
        exec('ssh-keygen -R ' . escapeshellarg($host) . ' -f ' . escapeshellarg(self::KNOWN_HOSTS) . ' 2>&1', $o, $rc);
        @unlink(self::KNOWN_HOSTS . '.old');
        if ($rc === 0) {
            LogService::log('filesync.ssh', $host, 'Huella SSH olvidada (destino reconfigurado): se guardará la nueva en la próxima conexión');
        }
    }

    public static function getConfig(): array
    {
        return [
            'enabled'          => Settings::get('filesync_enabled', '0') === '1',
            'sync_mode'        => Settings::get('filesync_sync_mode', 'periodic'), // 'periodic' or 'lsyncd'
            'method'           => Settings::get('filesync_method', 'ssh'),     // 'ssh' or 'https'
            'ssh_port'         => (int)self::settingOr('filesync_ssh_port', '22'),
            'ssh_key_path'     => self::settingOr('filesync_ssh_key_path', '/root/.ssh/id_ed25519'),
            'ssh_user'         => self::settingOr('filesync_ssh_user', 'root'),
            'interval_minutes' => (int)Settings::get('filesync_interval', '10'),
            'bandwidth_limit'  => (int)Settings::get('filesync_bwlimit', '0'), // KB/s, 0=unlimited
            'exclude_patterns' => Settings::get('filesync_exclude', '.cache,*.log,*.tmp,node_modules'),
            'rsync_default_excludes' => self::settingOr('filesync_rsync_default_excludes', implode("\n", self::FALLBACK_RSYNC_DEFAULT_EXCLUDES)),
            'lsyncd_default_excludes' => self::settingOr('filesync_lsyncd_default_excludes', implode("\n", self::FALLBACK_LSYNCD_DEFAULT_EXCLUDES)),
            'lsyncd_auto_heal' => Settings::get('filesync_lsyncd_auto_heal', '0') === '1',
            // Opcionales (apagadas por defecto; probar primero en un nodo): que viajen las ACL y los atributos
            // extendidos, y que las carpetas de caché/sesiones/vistas/registros lleguen VACÍAS en vez de no llegar.
            'lsyncd_acls'      => Settings::get('filesync_lsyncd_acls', '0') === '1',
            'lsyncd_keep_dirs' => Settings::get('filesync_lsyncd_keep_dirs', '0') === '1',
            'sync_ssl_certs'   => Settings::get('filesync_ssl_certs', '0') === '1',
            'ssl_cert_path'    => Settings::get('filesync_ssl_cert_path', ''),
            'rewrite_db_host'  => Settings::get('filesync_rewrite_dbhost', '1') === '1',
            'db_dumps'         => Settings::get('filesync_db_dumps', '0') === '1',
            'db_dump_mysql'    => Settings::get('filesync_db_dump_mysql', '1') === '1',
            'db_dump_pgsql'    => Settings::get('filesync_db_dump_pgsql', '1') === '1',
            'db_dump_path'     => Settings::get('filesync_db_dump_path', '/tmp/musedock-dumps'),
        ];
    }

    public static function saveConfig(array $data): void
    {
        $keys = [
            'filesync_enabled', 'filesync_sync_mode', 'filesync_method',
            'filesync_ssh_port', 'filesync_ssh_key_path', 'filesync_ssh_user',
            'filesync_interval', 'filesync_bwlimit', 'filesync_exclude',
            'filesync_rsync_default_excludes', 'filesync_lsyncd_default_excludes',
            'filesync_lsyncd_auto_heal', 'filesync_lsyncd_acls', 'filesync_lsyncd_keep_dirs',
            'filesync_ssl_certs', 'filesync_ssl_cert_path', 'filesync_rewrite_dbhost',
            'filesync_db_dumps', 'filesync_db_dump_mysql', 'filesync_db_dump_pgsql',
            'filesync_db_dump_path',
        ];
        foreach ($keys as $key) {
            if (isset($data[$key])) {
                Settings::set($key, $data[$key]);
            }
        }
    }

    /** Carpetas cuyo CONTENIDO no se copia pero que deben existir en la copia (Laravel necesita storage/framework/*). */
    public const KEEP_DIR_CONTAINERS = [
        'storage/framework/cache', 'storage/framework/sessions', 'storage/framework/views',
        'storage/logs', 'storage/cache', 'logs', 'sessions',
    ];

    /**
     * Cambia «carpeta» por «carpeta/*» en esas exclusiones: rsync copia la carpeta VACÍA pero no su contenido.
     * Hoy se excluye la carpeta entera, así que en la réplica nunca existen y Laravel da 500 («Please provide a
     * valid cache path», relevo 2026-10-18). El resto de patrones no se toca. Las exclusiones siguen protegidas
     * del borrado (rsync no borra lo excluido) y delete="running" no borra al arrancar. Pura.
     */
    public static function keepDirExcludes(array $patterns): array
    {
        $out = [];
        foreach ($patterns as $p) {
            $out[] = in_array($p, self::KEEP_DIR_CONTAINERS, true) ? $p . '/*' : $p;
        }
        return array_values(array_unique($out));
    }

    /** Líneas del bloque rsync de lsyncd para que viajen ACL y atributos extendidos (rsync -A -X). Pura. */
    public static function rsyncPreserveLines(bool $acls): string
    {
        return $acls ? "        acls     = true,\n        xattrs   = true,\n" : '';
    }

    public static function parseExcludePatterns(string $raw): array
    {
        $parts = preg_split('/[\r\n,]+/', $raw) ?: [];
        $parts = array_map('trim', $parts);
        $parts = array_filter($parts, static fn($p) => $p !== '');
        return array_values(array_unique($parts));
    }

    /**
     * Ajustes que NUNCA pueden quedar vacíos (tienen un valor por defecto sensato). Un valor guardado vacío —por
     * ejemplo copiado desde otro nodo que nunca los configuró— se trata como «sin definir».
     */
    public const NEVER_EMPTY = ['filesync_ssh_key_path', 'filesync_ssh_user', 'filesync_ssh_port',
        'filesync_rsync_default_excludes', 'filesync_lsyncd_default_excludes'];

    /** Valor guardado, o el por defecto si falta O está vacío (Settings::get solo usa el por defecto si falta del todo). Pura salvo Settings. */
    public static function settingOr(string $key, string $default): string
    {
        return self::valueOrDefault(Settings::get($key, ''), $default);
    }

    /** Pura: el valor si no está vacío (tras recortar), si no el por defecto. */
    public static function valueOrDefault(string $stored, string $default): string
    {
        return trim($stored) !== '' ? $stored : $default;
    }

    public static function getRsyncDefaultExcludes(): array
    {
        return self::parseExcludePatterns(self::settingOr(
            'filesync_rsync_default_excludes',
            implode("\n", self::FALLBACK_RSYNC_DEFAULT_EXCLUDES)
        ));
    }

    public static function getLsyncdDefaultExcludes(): array
    {
        return self::parseExcludePatterns(self::settingOr(
            'filesync_lsyncd_default_excludes',
            implode("\n", self::FALLBACK_LSYNCD_DEFAULT_EXCLUDES)
        ));
    }

    // ═══════════════════════════════════════════════════════════════
    // SSH Key Management
    // ═══════════════════════════════════════════════════════════════

    /**
     * Generate an SSH key pair if it doesn't exist.
     */
    public static function generateSshKey(string $keyPath = ''): array
    {
        if ($keyPath === '') {
            $keyPath = self::settingOr('filesync_ssh_key_path', '/root/.ssh/id_ed25519');
        }

        if (file_exists($keyPath)) {
            $pubKey = @file_get_contents($keyPath . '.pub');
            return ['ok' => true, 'exists' => true, 'public_key' => trim($pubKey ?: ''), 'path' => $keyPath];
        }

        $dir = dirname($keyPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }

        $cmd = sprintf(
            'ssh-keygen -t ed25519 -f %s -N "" -C "musedock-panel-sync" 2>&1',
            escapeshellarg($keyPath)
        );
        $output = shell_exec($cmd);

        if (file_exists($keyPath . '.pub')) {
            $pubKey = trim(file_get_contents($keyPath . '.pub'));
            return ['ok' => true, 'exists' => false, 'public_key' => $pubKey, 'path' => $keyPath];
        }

        return ['ok' => false, 'error' => 'No se pudo generar la clave SSH: ' . $output];
    }

    /**
     * Get the public key content.
     */
    public static function getPublicKey(string $keyPath = ''): string
    {
        if ($keyPath === '') {
            $keyPath = self::settingOr('filesync_ssh_key_path', '/root/.ssh/id_ed25519');
        }
        $pubFile = $keyPath . '.pub';
        return file_exists($pubFile) ? trim(file_get_contents($pubFile)) : '';
    }

    /**
     * Install a public key in authorized_keys (called on slave via API).
     */
    public static function installPublicKey(string $publicKey): array
    {
        $publicKey = trim($publicKey);
        // Una sola línea y con formato de clave: sin saltos para no colar opciones (command=...) ni más claves.
        if (empty($publicKey) || !preg_match('/^ssh-[a-z0-9-]+ [A-Za-z0-9+\/=]+( [^\r\n]*)?$/', $publicKey)) {
            return ['ok' => false, 'error' => 'Clave publica invalida'];
        }

        $authFile = '/root/.ssh/authorized_keys';
        $dir = dirname($authFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }

        // Check if already installed
        $existing = file_exists($authFile) ? file_get_contents($authFile) : '';
        if (str_contains($existing, $publicKey)) {
            return ['ok' => true, 'message' => 'La clave ya esta instalada'];
        }

        // Append
        file_put_contents($authFile, $publicKey . "\n", FILE_APPEND);
        chmod($authFile, 0600);

        return ['ok' => true, 'message' => 'Clave publica instalada correctamente'];
    }

    /**
     * Test SSH connection to a remote host.
     */
    public static function testSshConnection(string $host, int $port = 22, string $keyPath = '', string $user = ''): array
    {
        if ($keyPath === '') {
            $keyPath = self::settingOr('filesync_ssh_key_path', '/root/.ssh/id_ed25519');
        }
        if ($user === '') {
            $user = self::settingOr('filesync_ssh_user', 'root');
        }
        $user = preg_replace('/[^a-zA-Z0-9_.-]/', '', (string)$user) ?: 'root';

        $cmd = sprintf(
            'ssh ' . self::hostKeyOpts() . ' -o ConnectTimeout=8 -o BatchMode=yes -o PasswordAuthentication=no -o PreferredAuthentications=publickey -o IdentitiesOnly=yes -o NumberOfPasswordPrompts=0 -p %d -i %s %s@%s "echo OK" 2>&1',
            $port,
            escapeshellarg($keyPath),
            escapeshellarg($user),
            escapeshellarg($host)
        );

        $output = trim((string)shell_exec($cmd));

        // The command redirects stderr into stdout (2>&1), and ssh legitimately
        // writes warnings there — most notably "Warning: Permanently added
        // '<host>' to the list of known hosts" whenever the host is not yet in
        // known_hosts (guaranteed here, since we force UserKnownHostsFile=/dev/null).
        //
        // Comparing the whole output with === 'OK' therefore reported a WORKING
        // connection as broken: the full-sync then silently skipped files, DB dumps
        // and certificates with "SSH no disponible", while ssh from a shell worked
        // fine. Match the marker anywhere in the output instead, and only treat the
        // absence of the marker as failure.
        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            if (trim($line) === 'OK') {
                return ['ok' => true, 'message' => 'Conexion SSH exitosa'];
            }
        }

        if (stripos($output, 'IDENTIFICATION HAS CHANGED') !== false || stripos($output, 'Host key verification failed') !== false) {
            return ['ok' => false, 'host_key_changed' => true,
                'error' => "La identidad SSH de {$host} ha cambiado desde la última conexión: la copia de ficheros no se conecta por seguridad. "
                    . 'Si has reinstalado esa máquina, vuelve a emparejarla (Cluster → Nodos) y se guardará la nueva. Si no, alguien podría estar haciéndose pasar por ella.'];
        }
        return ['ok' => false, 'error' => 'SSH falló: ' . ($output !== '' ? $output : 'sin salida')];
    }

    // ═══════════════════════════════════════════════════════════════
    // Method A: Rsync over SSH
    // ═══════════════════════════════════════════════════════════════

    /**
     * Sync a single hosting's home directory via rsync.
     * Syncs the entire home_dir (not just httpdocs) to preserve structure.
     * Uses --chown to fix ownership by username on the remote (handles UID mismatches).
     */
    public static function rsyncHosting(string $localPath, string $remoteHost, string $remotePath, array $options = []): array
    {
        $config = self::getConfig();
        $port = $options['ssh_port'] ?? $config['ssh_port'];
        $keyPath = $options['ssh_key_path'] ?? $config['ssh_key_path'];
        $user = $options['ssh_user'] ?? $config['ssh_user'];
        $bwLimit = $options['bandwidth_limit'] ?? $config['bandwidth_limit'];
        $excludes = self::parseExcludePatterns((string)($options['excludes'] ?? $config['exclude_patterns']));
        $ownerUser = $options['owner_user'] ?? '';

        if (!is_dir($localPath)) {
            return ['ok' => false, 'error' => "Directorio local no existe: {$localPath}"];
        }

        // Build rsync command
        // -a: archive (preserves permissions, symlinks, times)
        // -v: verbose
        // -z: compress during transfer
        $cmd = 'rsync -avz';
        if (empty($options['no_delete'])) {
            $cmd .= ' --delete'; // remove files on slave that don't exist on master
        }

        // Fix ownership on remote by username (solves UID mismatch between servers)
        if ($ownerUser) {
            $cmd .= ' --chown=' . escapeshellarg($ownerUser . ':' . $ownerUser);
        }

        // Bandwidth limit
        if ($bwLimit > 0) {
            $cmd .= ' --bwlimit=' . (int)$bwLimit;
        }

        // Built-in excludes (AI tools, IDE dirs — large, machine-specific)
        foreach (self::getRsyncDefaultExcludes() as $builtIn) {
            $cmd .= ' --exclude=' . escapeshellarg($builtIn);
        }

        // Exclude patterns (glob-style from config)
        foreach ($excludes as $pattern) {
            $cmd .= ' --exclude=' . escapeshellarg($pattern);
        }

        // Specific path exclusions (from visual browser)
        $specificExclusions = self::parseExcludePatterns(Settings::get('filesync_exclusions_list', ''));
        foreach ($specificExclusions as $excPath) {
            $cmd .= ' --exclude=' . escapeshellarg($excPath);
        }

        // Robustness: abort if no data flows for this long (a genuinely stalled
        // transfer / dropped network won't hang the whole sync forever).
        $ioTimeout = (int)($options['io_timeout'] ?? 300);
        $cmd .= ' --timeout=' . $ioTimeout;

        // SSH options
        $sshCmd = sprintf(
            'ssh ' . self::hostKeyOpts() . ' -o ConnectTimeout=15 -o BatchMode=yes -o PasswordAuthentication=no -o PreferredAuthentications=publickey -o IdentitiesOnly=yes -o NumberOfPasswordPrompts=0 -p %d -i %s',
            $port,
            escapeshellarg($keyPath)
        );
        $cmd .= ' -e ' . escapeshellarg($sshCmd);

        // Source and destination (ensure trailing slash on source)
        $cmd .= sprintf(
            ' %s/ %s@%s:%s/',
            escapeshellarg(rtrim($localPath, '/')),
            escapeshellarg($user),
            escapeshellarg($remoteHost),
            escapeshellarg(rtrim($remotePath, '/'))
        );

        $startTime = microtime(true);

        // A big hosting (e.g. several GB) can transfer for many minutes. The
        // caller's progress file must not look "stale" during that single rsync
        // (the sync-progress endpoint flags a file untouched for >180s as a dead
        // worker → false "Error"). If a `heartbeat` callable is passed, run rsync
        // via proc_open and fire the heartbeat every ~10s so the progress file
        // keeps a fresh mtime while data flows. No heartbeat → simple shell_exec.
        $heartbeat = $options['heartbeat'] ?? null;
        if (is_callable($heartbeat)) {
            $output = '';
            $proc = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (is_resource($proc)) {
                @stream_set_blocking($pipes[1], false);
                @stream_set_blocking($pipes[2], false);
                $lastBeat = microtime(true);
                while (true) {
                    $status = proc_get_status($proc);
                    $output .= (string) @stream_get_contents($pipes[1]);
                    $output .= (string) @stream_get_contents($pipes[2]);
                    if (!$status['running']) break;
                    if (microtime(true) - $lastBeat >= 10) {
                        try { $heartbeat(); } catch (\Throwable) {}
                        $lastBeat = microtime(true);
                    }
                    usleep(400000); // 0.4s
                }
                $output .= (string) @stream_get_contents($pipes[1]);
                $output .= (string) @stream_get_contents($pipes[2]);
                @fclose($pipes[1]); @fclose($pipes[2]);
                @proc_close($proc);
            } else {
                $output = shell_exec($cmd . ' 2>&1');
            }
        } else {
            $output = shell_exec($cmd . ' 2>&1');
        }
        $elapsed = round(microtime(true) - $startTime, 2);

        // Parse rsync exit code by checking output
        $success = $output !== null && !str_contains($output, 'rsync error');

        return [
            'ok' => $success,
            'output' => $output ?? '',
            'elapsed_seconds' => $elapsed,
            'method' => 'ssh',
        ];
    }

    /**
     * Sync all hostings via rsync to a remote host.
     */
    public static function rsyncAllHostings(string $remoteHost, array $options = []): array
    {
        $accounts = Database::fetchAll("SELECT * FROM hosting_accounts WHERE status = 'active' ORDER BY domain");
        $results = [];

        foreach ($accounts as $acc) {
            $localPath = rtrim($acc['home_dir'] ?? '', '/');
            $remotePath = $localPath; // Same path on slave — full vhost root

            $result = self::rsyncHosting($localPath, $remoteHost, $remotePath, $options);
            $result['domain'] = $acc['domain'];
            $result['username'] = $acc['username'];
            $results[] = $result;
        }

        return $results;
    }

    // ═══════════════════════════════════════════════════════════════
    // Method B: HTTPS via Panel API
    // ═══════════════════════════════════════════════════════════════

    /**
     * Sync a hosting's files via HTTPS API (tar + POST).
     * Master packs files, sends to slave's API endpoint.
     */
    public static function httpsSyncHosting(
        string $localPath,
        string $apiUrl,
        string $token,
        string $remotePath,
        string $ownerUser = '',
        array $tlsContext = []
    ): array
    {
        if (!is_dir($localPath)) {
            return ['ok' => false, 'error' => "Directorio local no existe: {$localPath}"];
        }

        // Create a temporary tar.gz of the directory
        $tmpFile = sys_get_temp_dir() . '/filesync_' . md5($localPath) . '_' . time() . '.tar.gz';
        $config = self::getConfig();
        $excludes = self::parseExcludePatterns((string)($config['exclude_patterns'] ?? ''));
        $specificExclusions = self::parseExcludePatterns(Settings::get('filesync_exclusions_list', ''));

        $excludeArgs = '';
        // Built-in/default excludes (AI tools, IDE dirs)
        foreach (self::getRsyncDefaultExcludes() as $builtIn) {
            $excludeArgs .= ' --exclude=' . escapeshellarg($builtIn);
        }
        foreach ($excludes as $pattern) {
            $excludeArgs .= ' --exclude=' . escapeshellarg($pattern);
        }
        foreach ($specificExclusions as $excPath) {
            $excludeArgs .= ' --exclude=' . escapeshellarg($excPath);
        }

        $tarCmd = sprintf(
            'tar czf %s -C %s %s . 2>&1',
            escapeshellarg($tmpFile),
            escapeshellarg($localPath),
            $excludeArgs
        );
        shell_exec($tarCmd);

        if (!file_exists($tmpFile) || filesize($tmpFile) === 0) {
            @unlink($tmpFile);
            return ['ok' => false, 'error' => 'No se pudo crear el archivo tar'];
        }

        $fileSize = filesize($tmpFile);

        // Send via CURL multipart POST
        $url = rtrim($apiUrl, '/') . '/api/cluster/action';
        $startTime = microtime(true);

        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => 600, // 10 min for large files
            CURLOPT_CONNECTTIMEOUT => 30,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $token,
                'Accept: application/json',
            ],
            CURLOPT_POSTFIELDS => [
                'action' => 'receive-files',
                'remote_path' => $remotePath,
                'owner_user' => $ownerUser,
                'archive' => new \CURLFile($tmpFile, 'application/gzip', 'files.tar.gz'),
            ],
        ];
        $opts = array_replace($opts, TlsClient::forUrl($url, $tlsContext));

        $ch = curl_init($url);
        curl_setopt_array($ch, $opts);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        $elapsed = round(microtime(true) - $startTime, 2);
        @unlink($tmpFile);

        if ($error) {
            return ['ok' => false, 'error' => "CURL error: {$error}", 'elapsed_seconds' => $elapsed];
        }

        $data = @json_decode($response, true);
        if ($httpCode >= 200 && $httpCode < 300 && ($data['ok'] ?? false)) {
            return [
                'ok' => true,
                'elapsed_seconds' => $elapsed,
                'file_size' => $fileSize,
                'method' => 'https',
            ];
        }

        return [
            'ok' => false,
            'error' => $data['error'] ?? "HTTP {$httpCode}: {$response}",
            'elapsed_seconds' => $elapsed,
        ];
    }

    /**
     * Receive files on the slave side (called by API).
     * Extracts uploaded tar.gz to the target directory.
     */
    public static function receiveFiles(string $remotePath, array $uploadedFile, string $ownerUser = ''): array
    {
        if (empty($uploadedFile['tmp_name']) || !file_exists($uploadedFile['tmp_name'])) {
            return ['ok' => false, 'error' => 'No se recibio ningun archivo'];
        }

        // Security: validate remote_path is under allowed directories
        $allowedPrefixes = ['/var/www/vhosts/', '/var/lib/caddy/', '/tmp/musedock-dumps'];
        $pathAllowed = false;
        // Sin ".." ni saltos de línea: "/var/www/vhosts/../../etc" empezaría por un prefijo válido.
        if (str_contains($remotePath, '..') || preg_match('/[\x00-\x1f]/', $remotePath)) {
            return ['ok' => false, 'error' => 'Ruta destino no permitida'];
        }
        foreach ($allowedPrefixes as $prefix) {
            if (str_starts_with($remotePath, $prefix)) {
                $pathAllowed = true;
                break;
            }
        }
        if (!$pathAllowed) {
            return ['ok' => false, 'error' => 'Ruta destino no permitida'];
        }

        // Ensure target directory exists
        if (!is_dir($remotePath)) {
            @mkdir($remotePath, 0755, true);
        }

        // Extract tar.gz to the directory
        $cmd = sprintf(
            'tar xzf %s -C %s 2>&1',
            escapeshellarg($uploadedFile['tmp_name']),
            escapeshellarg($remotePath)
        );
        $output = shell_exec($cmd);

        // Fix ownership: use owner_user from master if provided, else guess from DB
        $username = '';
        if ($ownerUser) {
            $username = $ownerUser;
        } else {
            $parts = explode('/', trim($remotePath, '/'));
            if (count($parts) >= 4) {
                $domain = $parts[3];
                $account = Database::fetchOne(
                    "SELECT username FROM hosting_accounts WHERE domain = :d",
                    ['d' => $domain]
                );
                if ($account) {
                    $username = $account['username'];
                }
            }
        }

        if ($username) {
            // Verify the user exists on this system before chown
            $userExists = shell_exec(sprintf('id %s 2>/dev/null', escapeshellarg($username)));
            if ($userExists) {
                shell_exec(sprintf(
                    'chown -R %s:%s %s 2>&1',
                    escapeshellarg($username),
                    escapeshellarg($username),
                    escapeshellarg($remotePath)
                ));
            }
        }

        return ['ok' => true, 'message' => 'Archivos extraidos correctamente', 'owner' => $username];
    }

    // ═══════════════════════════════════════════════════════════════
    // Unified sync method (picks SSH or HTTPS based on config)
    // ═══════════════════════════════════════════════════════════════

    /**
     * Sync a single hosting to a node using the configured method.
     */
    public static function syncHostingToNode(array $account, array $node): array
    {
        $config = self::getConfig();
        $homeDir = $account['home_dir'] ?? '';
        $username = $account['username'] ?? '';
        // Sync entire vhost root — not just /httpdocs — for a faithful mirror
        $localPath = rtrim($homeDir, '/');
        $remotePath = $localPath;

        if ($config['method'] === 'https') {
            // Decrypt token
            $token = ReplicationService::decryptPassword($node['auth_token'] ?? '');
            return self::httpsSyncHosting($localPath, $node['api_url'], $token, $remotePath, $username, [
                'metadata' => $node['metadata'] ?? null,
            ]);
        }

        // SSH method — extract host from API URL, pass owner for --chown
        $host = self::extractHostFromUrl($node['api_url']);
        return self::rsyncHosting($localPath, $host, $remotePath, ['owner_user' => $username]);
    }

    /**
     * Sync entire /var/www/vhosts/ to a node — one rsync for everything.
     * This is the preferred method: mirrors ALL vhosts, not just panel-registered ones.
     */
    public static function syncVhostsToNode(array $node): array
    {
        $config = self::getConfig();
        $vhostsPath = '/var/www/vhosts';

        if (!is_dir($vhostsPath)) {
            return ['ok' => false, 'error' => 'Directorio /var/www/vhosts no existe'];
        }

        $host = self::extractHostFromUrl($node['api_url']);
        return self::rsyncHosting($vhostsPath, $host, $vhostsPath, []);
    }

    /**
     * Sync all active hostings to a specific node.
     * If $progressFile is provided, write progress JSON to it after each hosting.
     */
    public static function syncAllToNode(int $nodeId, string $progressFile = ''): array
    {
        $node = ClusterService::getNode($nodeId);
        if (!$node) {
            return ['ok' => false, 'error' => 'Nodo no encontrado'];
        }

        $accounts = Database::fetchAll("SELECT * FROM hosting_accounts WHERE status = 'active' ORDER BY domain");
        $results = [];
        $ok = 0;
        $fail = 0;
        $total = count($accounts);
        $startTime = microtime(true);

        // Write initial progress
        if ($progressFile) {
            self::writeProgress($progressFile, [
                'status' => 'running', 'total' => $total, 'current' => 0,
                'ok' => 0, 'fail' => 0, 'current_domain' => '', 'details' => [],
                'elapsed' => 0, 'started_at' => date('Y-m-d H:i:s'),
            ]);
        }

        foreach ($accounts as $i => $acc) {
            $domain = $acc['domain'];

            // Update progress before sync
            if ($progressFile) {
                self::writeProgress($progressFile, [
                    'status' => 'running', 'total' => $total, 'current' => $i,
                    'ok' => $ok, 'fail' => $fail, 'current_domain' => $domain,
                    'phase' => 'syncing', 'details' => $results,
                    'elapsed' => round(microtime(true) - $startTime, 1),
                ]);
            }

            $result = self::syncHostingToNode($acc, $node);
            $result['domain'] = $domain;
            $results[] = $result;
            if ($result['ok']) $ok++; else $fail++;

            // Update progress after sync
            if ($progressFile) {
                self::writeProgress($progressFile, [
                    'status' => 'running', 'total' => $total, 'current' => $i + 1,
                    'ok' => $ok, 'fail' => $fail, 'current_domain' => $domain,
                    'phase' => 'done', 'details' => $results,
                    'elapsed' => round(microtime(true) - $startTime, 1),
                ]);
            }
        }

        // Sync SSL certs if enabled
        $sslResult = null;
        $config = self::getConfig();
        if ($config['sync_ssl_certs']) {
            if ($progressFile) {
                self::writeProgress($progressFile, [
                    'status' => 'running', 'total' => $total, 'current' => $total,
                    'ok' => $ok, 'fail' => $fail, 'current_domain' => 'Certificados SSL',
                    'phase' => 'ssl', 'details' => $results,
                    'elapsed' => round(microtime(true) - $startTime, 1),
                ]);
            }
            $sslResult = self::syncSslCerts($node);
        }

        // Sync DB dumps if enabled and streaming replication is not active
        $dbResult = null;
        if ($config['db_dumps']) {
            $streamingStatus = ReplicationService::isStreamingActive();
            $nodeRepl = ReplicationService::nodeReplicatesFromHere($node);
            if (!$streamingStatus['any_active'] && !$nodeRepl['pg'] && !$nodeRepl['mysql']) {
                if ($progressFile) {
                    self::writeProgress($progressFile, [
                        'status' => 'running', 'total' => $total, 'current' => $total,
                        'ok' => $ok, 'fail' => $fail, 'current_domain' => 'Bases de datos (dump)',
                        'phase' => 'db_dumps', 'details' => $results,
                        'elapsed' => round(microtime(true) - $startTime, 1),
                    ]);
                }
                $dumpResults = self::dumpAllDatabases();
                $dumpOk = count(array_filter($dumpResults, fn($r) => $r['ok']));
                if ($dumpOk > 0) {
                    $dbResult = self::syncDatabaseDumps($node);
                    $dbResult['dumped'] = count($dumpResults);
                    $dbResult['dump_ok'] = $dumpOk;
                } else {
                    $dbResult = ['ok' => true, 'dumped' => count($dumpResults), 'dump_ok' => 0, 'detail' => 'No hay bases de datos para exportar'];
                }
            }
        }

        $finalResult = [
            'ok' => $fail === 0,
            'total' => $total,
            'ok_count' => $ok,
            'fail_count' => $fail,
            'details' => $results,
            'ssl' => $sslResult,
            'db_dumps' => $dbResult,
            'elapsed' => round(microtime(true) - $startTime, 1),
        ];

        // Write final progress
        if ($progressFile) {
            $finalResult['status'] = 'completed';
            self::writeProgress($progressFile, $finalResult);
        }

        return $finalResult;
    }

    /**
     * Write progress to a JSON file atomically.
     */
    private static function writeProgress(string $file, array $data): void
    {
        $tmp = $file . '.tmp';
        file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE));
        rename($tmp, $file);
    }

    /**
     * Read sync progress from file.
     */
    public static function readProgress(string $syncId): ?array
    {
        $file = self::progressFilePath($syncId);
        if (!file_exists($file)) return null;
        $data = json_decode(file_get_contents($file), true);
        return is_array($data) ? $data : null;
    }

    /**
     * Get the progress file path for a sync operation.
     */
    public static function progressFilePath(string $syncId): string
    {
        return '/opt/musedock-panel/storage/logs/sync-progress-' . preg_replace('/[^a-zA-Z0-9_-]/', '', $syncId) . '.json';
    }

    // ═══════════════════════════════════════════════════════════════
    // SSL Certificate Sync
    // ═══════════════════════════════════════════════════════════════

    /**
     * Find the Caddy data directory where certificates are stored.
     */
    public static function findCaddyCertDir(): string
    {
        // Check configured path first — trust it even without is_dir() since rsync runs as root
        $configured = Settings::get('filesync_ssl_cert_path', '');
        if ($configured) {
            return $configured;
        }

        // Common Caddy cert locations
        $paths = [
            '/var/lib/caddy/.local/share/caddy/certificates',
            '/root/.local/share/caddy/certificates',
            '/home/caddy/.local/share/caddy/certificates',
        ];

        // Try getting caddy home from /etc/passwd
        $caddyPasswd = shell_exec("getent passwd caddy 2>/dev/null");
        if ($caddyPasswd) {
            $parts = explode(':', $caddyPasswd);
            $caddyHome = $parts[5] ?? '';
            if ($caddyHome) {
                array_unshift($paths, $caddyHome . '/.local/share/caddy/certificates');
            }
        }

        // Try caddy environ
        $environ = shell_exec('caddy environ 2>/dev/null');
        if ($environ && preg_match('/caddy\.AppDataDir=(.+)/m', $environ, $m)) {
            $paths[] = trim($m[1]) . '/certificates';
        }

        // Also try find as fallback (fast, only checks one level)
        $found = trim((string)shell_exec('find /var/lib/caddy -name certificates -type d 2>/dev/null | head -1'));
        if ($found) {
            array_unshift($paths, $found);
        }

        $paths = array_unique($paths);

        foreach ($paths as $path) {
            if (is_dir($path)) {
                return $path;
            }
        }

        // If no path is accessible (permission denied), but Caddy is running,
        // return the default path — rsync runs as root via SSH and CAN access it
        if (trim((string)shell_exec('pgrep -x caddy 2>/dev/null'))) {
            $caddyHome = '/var/lib/caddy';
            if (isset($caddyPasswd) && $caddyPasswd) {
                $parts = explode(':', $caddyPasswd);
                $caddyHome = $parts[5] ?? '/var/lib/caddy';
            }
            return $caddyHome . '/.local/share/caddy/certificates';
        }

        return '';
    }

    /**
     * Sync SSL certificates to a slave node.
     */
    public static function syncSslCerts(array $node): array
    {
        $certDir = self::findCaddyCertDir();
        if (!$certDir) {
            return ['ok' => false, 'error' => 'No se encontro el directorio de certificados de Caddy'];
        }

        $config = self::getConfig();
        $host = self::extractHostFromUrl($node['api_url']);

        if ($config['method'] === 'https') {
            $token = ReplicationService::decryptPassword($node['auth_token'] ?? '');
            // Send certs, slave will fix ownership to caddy:caddy
            $result = self::httpsSyncHosting($certDir, $node['api_url'], $token, $certDir, 'caddy', [
                'metadata' => $node['metadata'] ?? null,
            ]);
        } else {
            // Direct rsync for SSL certs (panel runs as root, can read caddy dirs)
            $port = $config['ssh_port'] ?? 22;
            $keyPath = $config['ssh_key_path'] ?? '/root/.ssh/id_ed25519';
            $user = $config['ssh_user'] ?? 'root';
            $bwLimit = (int)($config['bandwidth_limit'] ?? 0);

            // --update: si el nodo ya renovó por su cuenta un certificado del mismo
            // dominio (más nuevo), no se le pisa con el más viejo del master. Sin
            // --delete: los certificados propios del nodo nunca se tocan.
            $cmd = 'rsync -avz --update --chown=caddy:caddy';
            if ($bwLimit > 0) {
                $cmd .= ' --bwlimit=' . $bwLimit;
            }
            $sshCmd = sprintf(
                'ssh ' . self::hostKeyOpts() . ' -o ConnectTimeout=30 -p %d -i %s',
                $port, escapeshellarg($keyPath)
            );
            $cmd .= ' -e ' . escapeshellarg($sshCmd);
            $cmd .= sprintf(
                ' %s/ %s@%s:%s/ 2>&1',
                escapeshellarg(rtrim($certDir, '/')),
                escapeshellarg($user),
                escapeshellarg($host),
                escapeshellarg(rtrim($certDir, '/'))
            );

            $startTime = microtime(true);
            $output = trim((string)shell_exec($cmd));
            $elapsed = round(microtime(true) - $startTime, 2);

            $ok = (stripos($output, 'error') === false && stripos($output, 'rsync error') === false);
            $result = [
                'ok' => $ok,
                'elapsed_seconds' => $elapsed,
                'output' => $output,
            ];
            if (!$ok) {
                $result['error'] = $output;
            }
        }

        // Reload Caddy on slave so it picks up the new certificates
        if ($result['ok'] ?? false) {
            $reloadResult = self::reloadRemoteCaddy($host, $config);
            $result['caddy_reload'] = $reloadResult;
        }

        return $result;
    }

    /**
     * Recarga Caddy en el nodo por SSH para que lea los certificados copiados.
     *
     * NO con `systemctl reload caddy`: eso recarga desde el Caddyfile y borra las
     * rutas puestas por la API (dominio del panel, certificado del correo,
     * hostings) en los nodos sin --resume, cada vez que se copiaban certificados
     * (Filemon, 2026-10-01). Se vuelve a cargar la config QUE YA ESTÁ en marcha
     * (GET /config/ → POST /load con must-revalidate, para que no la salte por ser
     * idéntica): Caddy relee los certificados de su almacén y no pierde nada.
     */
    private static function reloadRemoteCaddy(string $host, array $config): array
    {
        $port = $config['ssh_port'] ?? 22;
        $keyPath = $config['ssh_key_path'] ?? '/root/.ssh/id_ed25519';
        $user = $config['ssh_user'] ?? 'root';

        $remote = 'f=$(mktemp) && curl -sf -o "$f" http://localhost:2019/config/ && [ -s "$f" ] '
            . '&& curl -sf -X POST -H "Content-Type: application/json" -H "Cache-Control: must-revalidate" '
            . '--data-binary @"$f" http://localhost:2019/load; rc=$?; rm -f "$f"; '
            . '[ $rc -eq 0 ] && echo reloaded-running-config || echo "caddy load failed rc=$rc"';
        $sshCmd = sprintf(
            'ssh ' . self::hostKeyOpts() . ' -o ConnectTimeout=10 -p %d -i %s %s@%s %s 2>&1',
            $port,
            escapeshellarg($keyPath),
            escapeshellarg($user),
            escapeshellarg($host),
            escapeshellarg($remote)
        );

        $output = trim((string)shell_exec($sshCmd));
        $ok = (stripos($output, 'error') === false && stripos($output, 'fail') === false);

        return ['ok' => $ok, 'output' => $output];
    }

    /**
     * Check if a valid SSL certificate exists for a domain.
     * Uses Caddy admin API first, falls back to filesystem check.
     */
    public static function hasCertForDomain(string $domain): bool
    {
        // Method 1: Check via Caddy admin API (works without filesystem permissions)
        $ch = curl_init("http://localhost:2019/id/{$domain}");
        if ($ch) {
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 2,
                CURLOPT_CONNECTTIMEOUT => 1,
            ]);
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            // If Caddy knows this domain, it likely has a cert
            if ($httpCode === 200 && $response) {
                return true;
            }
        }

        // Method 2: Filesystem check (works when running as root, e.g. cron)
        $certDir = self::findCaddyCertDir();
        if ($certDir) {
            // Direct subdirectory check
            if (is_dir($certDir . '/' . $domain)) {
                return true;
            }
            // Under ACME directory
            $acmeBase = dirname($certDir);
            foreach (['acme-v02.api.letsencrypt.org-directory', 'acme.zerossl.com-v2-DV90'] as $issuer) {
                if (is_dir($acmeBase . '/certificates/' . $issuer . '/' . $domain)) {
                    return true;
                }
            }
        }

        // Method 3: Shell fallback (find as root-capable processes)
        $found = trim((string)shell_exec(sprintf(
            'find /var/lib/caddy -type d -name %s 2>/dev/null | head -1',
            escapeshellarg($domain)
        )));

        return !empty($found);
    }

    // ═══════════════════════════════════════════════════════════════
    // .env / wp-config.php DB_HOST Validation & Rewrite
    // ═══════════════════════════════════════════════════════════════

    /**
     * Scan a hosting's files for DB_HOST settings and check if they're localhost.
     * Returns warnings for any non-localhost DB_HOST values found.
     */
    public static function checkDbHostConfig(string $httpdocsPath): array
    {
        $warnings = [];
        $files = [];

        // Check .env files (Laravel, generic)
        $envFiles = glob($httpdocsPath . '/{.env,.env.production}', GLOB_BRACE) ?: [];
        foreach ($envFiles as $f) {
            $content = @file_get_contents($f);
            if ($content && preg_match('/^DB_HOST\s*=\s*(.+)$/m', $content, $m)) {
                $host = trim($m[1], " \t\n\r\"'");
                if (!in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
                    $warnings[] = [
                        'file' => basename($f),
                        'path' => $f,
                        'current_value' => $host,
                        'type' => 'env',
                    ];
                }
                $files[] = $f;
            }
        }

        // Check wp-config.php (WordPress)
        $wpConfig = $httpdocsPath . '/wp-config.php';
        if (file_exists($wpConfig)) {
            $content = @file_get_contents($wpConfig);
            if ($content && preg_match("/define\s*\(\s*['\"]DB_HOST['\"]\s*,\s*['\"](.+?)['\"]/", $content, $m)) {
                $host = $m[1];
                if (!in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
                    $warnings[] = [
                        'file' => 'wp-config.php',
                        'path' => $wpConfig,
                        'current_value' => $host,
                        'type' => 'wp',
                    ];
                }
                $files[] = $wpConfig;
            }
        }

        return ['files_checked' => $files, 'warnings' => $warnings];
    }

    /**
     * Rewrite DB_HOST to localhost in .env and wp-config.php files.
     * Called on the slave after receiving files.
     */
    public static function rewriteDbHost(string $httpdocsPath): array
    {
        $changes = [];

        // .env files
        $envFiles = glob($httpdocsPath . '/{.env,.env.production}', GLOB_BRACE) ?: [];
        foreach ($envFiles as $f) {
            $content = @file_get_contents($f);
            if ($content && preg_match('/^DB_HOST\s*=\s*(.+)$/m', $content, $m)) {
                $host = trim($m[1], " \t\n\r\"'");
                if (!in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
                    $newContent = preg_replace('/^DB_HOST\s*=\s*.+$/m', 'DB_HOST=localhost', $content);
                    file_put_contents($f, $newContent);
                    $changes[] = ['file' => basename($f), 'old' => $host, 'new' => 'localhost'];
                }
            }
        }

        // wp-config.php
        $wpConfig = $httpdocsPath . '/wp-config.php';
        if (file_exists($wpConfig)) {
            $content = @file_get_contents($wpConfig);
            if ($content && preg_match("/define\s*\(\s*['\"]DB_HOST['\"]\s*,\s*['\"](.+?)['\"]/", $content, $m)) {
                $host = $m[1];
                if (!in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
                    $newContent = preg_replace(
                        "/define\s*\(\s*['\"]DB_HOST['\"]\s*,\s*['\"].+?['\"]\s*\)/",
                        "define('DB_HOST', 'localhost')",
                        $content
                    );
                    file_put_contents($wpConfig, $newContent);
                    $changes[] = ['file' => 'wp-config.php', 'old' => $host, 'new' => 'localhost'];
                }
            }
        }

        return $changes;
    }

    // ═══════════════════════════════════════════════════════════════
    // Helpers
    // ═══════════════════════════════════════════════════════════════

    /**
     * Extract hostname/IP from an API URL like https://10.10.70.156:8444
     */
    public static function extractHostFromUrl(string $url): string
    {
        $parsed = parse_url($url);
        return $parsed['host'] ?? '';
    }

    // ═══════════════════════════════════════════════════════════════
    // Database Dump Sync (Nivel 1 — simple cluster sync)
    // ═══════════════════════════════════════════════════════════════

    /**
     * Build mysqldump command with auth from .env
     */
    private static function buildMysqldumpCmd(): ?string
    {
        $authMethod = \MuseDockPanel\Env::get('MYSQL_AUTH_METHOD', 'socket');
        if ($authMethod === 'socket') return 'mysqldump -u root';
        if ($authMethod === 'password') {
            $pass = \MuseDockPanel\Env::get('MYSQL_ROOT_PASS', '');
            return $pass ? 'mysqldump ' . \MuseDockPanel\Services\DatabaseService::mysqlDefaultsFileArg($pass) . ' -u root' : null;
        }
        return null;
    }

    /**
     * Build mysql client command with auth from .env
     */
    private static function buildMysqlCmd(): ?string
    {
        $authMethod = \MuseDockPanel\Env::get('MYSQL_AUTH_METHOD', 'socket');
        if ($authMethod === 'socket') return 'mysql -u root';
        if ($authMethod === 'password') {
            $pass = \MuseDockPanel\Env::get('MYSQL_ROOT_PASS', '');
            return $pass ? 'mysql ' . \MuseDockPanel\Services\DatabaseService::mysqlDefaultsFileArg($pass) . ' -u root' : null;
        }
        return null;
    }

    /**
     * Dump all hosting databases to the dump path.
     * Returns array of results per database.
     */
    public static function dumpAllDatabases(): array
    {
        $config = self::getConfig();
        $dumpPath = $config['db_dump_path'];
        if (!is_dir($dumpPath)) {
            @mkdir($dumpPath, 0750, true);
        }

        $databases = Database::fetchAll("
            SELECT d.*, a.domain, a.username
            FROM hosting_databases d
            JOIN hosting_accounts a ON a.id = d.account_id
            WHERE a.status != 'deleted'
            ORDER BY d.db_name
        ");

        $results = [];
        $manifest = [];

        foreach ($databases as $db) {
            $dbName = $db['db_name'];
            $dbType = $db['db_type'] ?? 'pgsql';
            $dbUser = $db['db_user'];
            $dumpFile = $dumpPath . '/' . $dbName . '.sql.gz';

            // Skip if engine not selected for dump
            if ($dbType === 'mysql' && !$config['db_dump_mysql']) continue;
            if ($dbType === 'pgsql' && !$config['db_dump_pgsql']) continue;

            $generatedCols = [];

            if ($dbType === 'mysql') {
                $cmd = self::buildMysqldumpCmd();
                if (!$cmd) {
                    $results[] = ['db_name' => $dbName, 'db_type' => $dbType, 'ok' => false, 'error' => 'MySQL auth no disponible'];
                    continue;
                }

                // Detect GENERATED columns — these cause ERROR 3105 on restore
                $mysqlCmd = self::buildMysqlCmd();
                $genColsRaw = trim((string)shell_exec(sprintf(
                    '%s -N -e "SELECT CONCAT(TABLE_NAME, \'|\', COLUMN_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = %s AND EXTRA LIKE \'%%GENERATED%%\'" 2>/dev/null',
                    $mysqlCmd, escapeshellarg($dbName)
                )));
                $generatedCols = [];
                if ($genColsRaw) {
                    foreach (explode("\n", $genColsRaw) as $line) {
                        $p = explode('|', trim($line));
                        if (count($p) === 2) {
                            $generatedCols[$p[0]][] = $p[1];
                        }
                    }
                }

                // Use --complete-insert so INSERT has column names (needed for GENERATED col filtering)
                $fullCmd = sprintf('%s --single-transaction --quick --complete-insert %s 2>/dev/null | gzip > %s',
                    $cmd, escapeshellarg($dbName), escapeshellarg($dumpFile));
            } else {
                $fullCmd = sprintf('sudo -u postgres pg_dump -Fc %s 2>/dev/null | gzip > %s',
                    escapeshellarg($dbName), escapeshellarg($dumpFile));
            }

            shell_exec($fullCmd);
            $ok = file_exists($dumpFile) && filesize($dumpFile) > 20; // gzip header is ~20 bytes min

            $manifestEntry = [
                'db_name' => $dbName,
                'db_user' => $dbUser,
                'db_type' => $dbType,
                'domain'  => $db['domain'],
                'file'    => $dbName . '.sql.gz',
                'size'    => $ok ? filesize($dumpFile) : 0,
            ];
            if (!empty($generatedCols)) {
                $manifestEntry['generated_cols'] = $generatedCols;
            }
            $manifest[] = $manifestEntry;
            $results[] = ['db_name' => $dbName, 'db_type' => $dbType, 'ok' => $ok, 'file' => $dumpFile];
        }

        // Write manifest for the slave to know what to restore
        file_put_contents($dumpPath . '/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT));

        return $results;
    }

    /**
     * Sync database dumps to a slave node and trigger restore.
     */
    public static function syncDatabaseDumps(array $node): array
    {
        $config = self::getConfig();
        $dumpPath = $config['db_dump_path'];

        if (!is_dir($dumpPath) || !file_exists($dumpPath . '/manifest.json')) {
            return ['ok' => false, 'error' => 'No hay dumps para sincronizar. Ejecute dumpAllDatabases() primero.'];
        }

        $host = self::extractHostFromUrl($node['api_url']);

        // Step 1: rsync dump directory to slave
        if ($config['method'] === 'https') {
            $token = ReplicationService::decryptPassword($node['auth_token'] ?? '');
            $rsyncResult = self::httpsSyncHosting($dumpPath, $node['api_url'], $token, $dumpPath, 'root', [
                'metadata' => $node['metadata'] ?? null,
            ]);
        } else {
            $rsyncResult = self::rsyncHosting($dumpPath . '/', $host, $dumpPath . '/', [
                'owner_user' => 'root',
                'no_delete'  => false,
            ]);
        }

        if (!($rsyncResult['ok'] ?? false)) {
            return ['ok' => false, 'error' => 'Error sincronizando dumps: ' . ($rsyncResult['error'] ?? ''), 'rsync' => $rsyncResult];
        }

        // Step 2: Tell slave to restore via API
        $token = ReplicationService::decryptPassword($node['auth_token'] ?? '');
        // Restoring can take well over 30s when a DB is large (e.g. the CMS DB is
        // hundreds of MB) or the node is busy — that 30s cap was the cause of the
        // intermittent "Operation timed out after 30001 ms" restore failures. Give
        // it a realistic window; the next worker cycle retries anyway if it still
        // times out.
        $restoreResult = ClusterService::callNodeDirect($node['api_url'], $token, 'POST', 'api/cluster/action', [
            'action'  => 'restore-db-dumps',
            'payload' => ['dump_path' => $dumpPath],
        ], 180, [
            'metadata' => $node['metadata'] ?? null,
        ]);

        $restoreOk = $restoreResult['ok'] ?? false;
        // Surface WHY the restore failed. Previously this returned ok=false with no
        // 'error' field, so the worker logged an empty "Database dumps FAILED:" and
        // the real cause (auth, restore SQL error, unreachable node) was invisible.
        $restoreErr = '';
        if (!$restoreOk) {
            $data = $restoreResult['data'] ?? [];
            $restoreErr = $restoreResult['error']
                ?? (is_array($data) ? ($data['error'] ?? json_encode($data)) : (string)$data)
                ?: 'restauracion fallida sin detalle (revisar restore-db-dumps en el nodo)';
        }

        return [
            'ok'      => $restoreOk,
            'error'   => $restoreOk ? '' : ('Error al restaurar en el nodo: ' . $restoreErr),
            'rsync'   => $rsyncResult,
            'restore' => $restoreResult['data'] ?? $restoreResult,
        ];
    }

    /**
     * Restore database dumps on the slave side.
     * Each DB is: DROP + CREATE + IMPORT from dump file.
     */
    public static function restoreDatabaseDumps(string $dumpPath): array
    {
        $manifestFile = $dumpPath . '/manifest.json';
        if (!file_exists($manifestFile)) {
            return ['ok' => false, 'error' => 'Manifest no encontrado en ' . $dumpPath];
        }

        $manifest = json_decode(file_get_contents($manifestFile), true);
        if (!is_array($manifest)) {
            return ['ok' => false, 'error' => 'Manifest inválido'];
        }

        $results = [];
        foreach ($manifest as $entry) {
            $dbName = (string)($entry['db_name'] ?? '');
            $dbUser = (string)($entry['db_user'] ?? '');
            $dbType = (string)($entry['db_type'] ?? '');
            // Los nombres acaban en comandos de shell/SQL: solo caracteres de identificador.
            if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $dbName) || !preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $dbUser)
                || !in_array($dbType, ['pgsql', 'mysql', 'mariadb'], true)) {
                $results[] = ['db_name' => $dbName, 'ok' => false, 'error' => 'Nombre de base de datos o usuario no válido en el manifest'];
                continue;
            }
            $file = $dumpPath . '/' . basename((string)($entry['file'] ?? ''));

            if (!file_exists($file) || filesize($file) < 20) {
                $results[] = ['db_name' => $dbName, 'ok' => false, 'error' => 'Dump vacío o no encontrado'];
                continue;
            }

            $tempDb = $dbName . '_sync_tmp';

            // Strategy: Import into temp DB → DROP original → RENAME temp → original
            // This minimizes downtime to the instant of the rename.

            if ($dbType === 'pgsql') {
                // Ensure user exists
                shell_exec(sprintf(
                    'sudo -u postgres psql -c "DO \\$\\$ BEGIN IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = %s) THEN CREATE ROLE %s LOGIN; END IF; END \\$\\$;" 2>/dev/null',
                    "'" . str_replace("'", "''", $dbUser) . "'",
                    $dbUser
                ));

                // 1. Drop temp DB if leftover from a previous failed sync
                shell_exec(sprintf('sudo -u postgres dropdb --if-exists %s 2>/dev/null', escapeshellarg($tempDb)));

                // 2. Create temp DB and import
                shell_exec(sprintf('sudo -u postgres createdb -O %s %s 2>/dev/null', escapeshellarg($dbUser), escapeshellarg($tempDb)));
                $output = trim((string)shell_exec(sprintf(
                    'gunzip -c %s | sudo -u postgres pg_restore -d %s --no-owner --no-acl 2>&1 || gunzip -c %s | sudo -u postgres psql %s 2>&1',
                    escapeshellarg($file), escapeshellarg($tempDb),
                    escapeshellarg($file), escapeshellarg($tempDb)
                )));

                // 3. Terminate connections to the original DB
                shell_exec(sprintf(
                    'sudo -u postgres psql -c "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = %s AND pid <> pg_backend_pid()" 2>/dev/null',
                    "'" . str_replace("'", "''", $dbName) . "'"
                ));

                // 4. DROP original (WITH FORCE for PG13+, fallback for older)
                $dropResult = trim((string)shell_exec(sprintf(
                    'sudo -u postgres psql -c "DROP DATABASE IF EXISTS %s WITH (FORCE)" 2>&1',
                    '"' . str_replace('"', '""', $dbName) . '"'
                )));
                if (stripos($dropResult, 'ERROR') !== false) {
                    shell_exec(sprintf('sudo -u postgres dropdb --if-exists %s 2>/dev/null', escapeshellarg($dbName)));
                }

                // 5. RENAME temp → original (ALTER DATABASE ... RENAME TO is atomic)
                shell_exec(sprintf(
                    'sudo -u postgres psql -c "ALTER DATABASE %s RENAME TO %s" 2>/dev/null',
                    '"' . str_replace('"', '""', $tempDb) . '"',
                    '"' . str_replace('"', '""', $dbName) . '"'
                ));

                $ok = true; // pg_restore returns warnings that aren't errors
            } else {
                $mysqlCmd = self::buildMysqlCmd();
                if (!$mysqlCmd) {
                    $results[] = ['db_name' => $dbName, 'ok' => false, 'error' => 'MySQL auth no disponible'];
                    continue;
                }

                // SQL file to avoid shell escaping issues with backticks
                $sqlOps = $dumpPath . '/_restore_ops.sql';

                // Ensure user exists
                file_put_contents($sqlOps, "CREATE USER IF NOT EXISTS '{$dbUser}'@'localhost';\n");
                shell_exec(sprintf('%s < %s 2>/dev/null', $mysqlCmd, escapeshellarg($sqlOps)));

                // 1. Ensure DB and user exist
                file_put_contents($sqlOps, "CREATE DATABASE IF NOT EXISTS `{$dbName}`;\nGRANT ALL ON `{$dbName}`.* TO '{$dbUser}'@'localhost';\n");
                shell_exec(sprintf('%s < %s 2>/dev/null', $mysqlCmd, escapeshellarg($sqlOps)));

                // 2. Clean up any leftover temp DB from previous failed sync
                file_put_contents($sqlOps, "DROP DATABASE IF EXISTS `{$tempDb}`;\n");
                shell_exec(sprintf('%s < %s 2>/dev/null', $mysqlCmd, escapeshellarg($sqlOps)));

                // 3. Import directly into DB — dump already has DROP TABLE IF EXISTS per table
                // --force skips errors (e.g. GENERATED column inserts) and continues
                // sed: remove NO_AUTO_CREATE_USER + fix MySQL 8.0 collation
                $importCmd = sprintf(
                    'gunzip -c %s | sed "s/NO_AUTO_CREATE_USER,\\?//g; s/utf8mb4_0900_ai_ci/utf8mb4_unicode_ci/g" | %s --force %s 2>&1',
                    escapeshellarg($file),
                    $mysqlCmd,
                    escapeshellarg($dbName)
                );
                $output = trim((string)shell_exec($importCmd));

                // 4. Verify import: check table count
                file_put_contents($sqlOps, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '{$dbName}' AND table_type = 'BASE TABLE';\n");
                $tableCount = (int)trim((string)shell_exec(sprintf('%s -N < %s 2>/dev/null', $mysqlCmd, escapeshellarg($sqlOps))));

                @unlink($sqlOps);
                $ok = ($tableCount > 0);
            }

            $results[] = ['db_name' => $dbName, 'db_type' => $dbType, 'ok' => $ok, 'output' => substr($output ?? '', 0, 500)];
        }

        return ['ok' => true, 'databases' => $results];
    }

    /**
     * Create a safety backup of ALL hosting databases before activating streaming replication.
     * Saves to /var/backups/musedock/pre-replication/ with timestamp.
     */
    public static function backupAllDatabasesBeforeReplication(string $engine = 'all'): array
    {
        $backupDir = '/var/backups/musedock/pre-replication/' . date('Y-m-d_His');
        if (!is_dir($backupDir)) {
            @mkdir($backupDir, 0750, true);
        }

        $databases = Database::fetchAll("
            SELECT d.*, a.domain FROM hosting_databases d
            JOIN hosting_accounts a ON a.id = d.account_id
            ORDER BY d.db_name
        ");

        $results = [];
        foreach ($databases as $db) {
            $dbName = $db['db_name'];
            $dbType = $db['db_type'] ?? 'pgsql';

            // Only backup the relevant engine type
            if ($engine !== 'all' && $dbType !== ($engine === 'pg' ? 'pgsql' : 'mysql')) {
                continue;
            }

            $dumpFile = $backupDir . '/' . $dbName . '.sql.gz';

            if ($dbType === 'mysql') {
                $cmd = self::buildMysqldumpCmd();
                if ($cmd) {
                    shell_exec(sprintf('%s --single-transaction --quick %s 2>/dev/null | gzip > %s',
                        $cmd, escapeshellarg($dbName), escapeshellarg($dumpFile)));
                }
            } else {
                shell_exec(sprintf('sudo -u postgres pg_dump %s 2>/dev/null | gzip > %s',
                    escapeshellarg($dbName), escapeshellarg($dumpFile)));
            }

            $results[] = [
                'db_name' => $dbName,
                'db_type' => $dbType,
                'ok'      => file_exists($dumpFile) && filesize($dumpFile) > 20,
                'size'    => file_exists($dumpFile) ? filesize($dumpFile) : 0,
            ];
        }

        Settings::set('repl_pre_backup_path', $backupDir);

        return ['ok' => true, 'path' => $backupDir, 'databases' => $results];
    }

    /**
     * Recalculate disk_used_mb on a remote slave for all hosting accounts.
     * Runs a single SSH command that calculates `du -sm` for each home_dir
     * and returns the results, then updates the slave DB via its API.
     */
    public static function updateRemoteDiskUsage(array $node, array $accounts): array
    {
        $config = self::getConfig();
        $host = self::extractHostFromUrl($node['api_url']);
        $port = $config['ssh_port'] ?? 22;
        $keyPath = $config['ssh_key_path'] ?? '/root/.ssh/id_ed25519';
        $user = $config['ssh_user'] ?? 'root';

        // Build a single SSH command that runs du -sm on all home dirs
        $dirs = [];
        foreach ($accounts as $acc) {
            $homeDir = $acc['home_dir'] ?? '';
            if ($homeDir) {
                $dirs[] = escapeshellarg($homeDir);
            }
        }
        if (empty($dirs)) {
            return ['ok' => true, 'updated' => 0];
        }

        $duCmd = 'nice -n 19 ionice -c3 du -sm ' . implode(' ', $dirs) . ' 2>/dev/null';
        $sshCmd = sprintf(
            'ssh ' . self::hostKeyOpts() . ' -o ConnectTimeout=10 -p %d -i %s %s@%s %s 2>/dev/null',
            $port, escapeshellarg($keyPath), escapeshellarg($user),
            escapeshellarg($host), escapeshellarg($duCmd)
        );

        $output = trim((string)shell_exec($sshCmd));
        if (!$output) {
            return ['ok' => false, 'error' => 'SSH du command returned empty'];
        }

        // Parse du output: "765\t/var/www/vhosts/festgate.com"
        $diskMap = [];
        foreach (explode("\n", $output) as $line) {
            $parts = preg_split('/\s+/', trim($line), 2);
            if (count($parts) === 2 && is_numeric($parts[0])) {
                $diskMap[rtrim($parts[1], '/')] = (int)$parts[0];
            }
        }

        // Update the slave's hosting_accounts via SSH + psql
        $updated = 0;
        $sqlParts = [];
        foreach ($accounts as $acc) {
            $homeDir = rtrim($acc['home_dir'] ?? '', '/');
            if (isset($diskMap[$homeDir])) {
                $mb = $diskMap[$homeDir];
                $domain = $acc['domain'];
                // Domain is safe — only alphanumeric, dots and hyphens
                $safeDomain = preg_replace('/[^a-zA-Z0-9.\-]/', '', $domain);
                $sqlParts[] = sprintf(
                    "UPDATE hosting_accounts SET disk_used_mb = %d WHERE domain = '%s';",
                    $mb, $safeDomain
                );
                $updated++;
            }
        }

        if (!empty($sqlParts)) {
            $sql = implode(' ', $sqlParts);
            $remotePsql = sprintf(
                'ssh ' . self::hostKeyOpts() . ' -o ConnectTimeout=10 -p %d -i %s %s@%s %s 2>/dev/null',
                $port, escapeshellarg($keyPath), escapeshellarg($user),
                escapeshellarg($host),
                escapeshellarg("psql -U musedock_panel -d musedock_panel -c " . escapeshellarg($sql))
            );
            shell_exec($remotePsql);
        }

        // Also update local (master) disk usage
        $syncMode = (string)($config['sync_mode'] ?? 'periodic');
        $modeDefaults = $syncMode === 'lsyncd'
            ? self::getLsyncdDefaultExcludes()
            : self::getRsyncDefaultExcludes();
        $userExcludes = self::parseExcludePatterns((string)($config['exclude_patterns'] ?? ''));
        $specificExclusions = self::parseExcludePatterns(Settings::get('filesync_exclusions_list', ''));
        $duExcludePatterns = array_values(array_unique(array_merge($modeDefaults, $userExcludes, $specificExclusions)));

        $localTotalMb = 0;
        $localReplicableMb = 0;
        // Las medidas locales son las mismas para todos los nodos: se hacen una vez por
        // pasada (antes se repetían por cada nodo) y al ritmo suave del monitor (25 % de
        // un núcleo en vez de 50 %).
        static $localCache = [];
        $du = 'DU_THROTTLE_RUN_MS=10 DU_THROTTLE_PAUSE_MS=30 /opt/musedock-panel/bin/du-throttled';
        foreach ($accounts as $acc) {
            $homeDir = rtrim($acc['home_dir'] ?? '', '/');
            if ($homeDir && is_dir($homeDir)) {
                $localMb = $localCache[$homeDir]['total'] ??= (int)trim((string)shell_exec(sprintf($du . ' -sm %s 2>/dev/null | cut -f1', escapeshellarg($homeDir))));
                $localTotalMb += max(0, $localMb);
                if ($localMb > 0) {
                    Database::query(
                        "UPDATE hosting_accounts SET disk_used_mb = :mb WHERE id = :id",
                        ['mb' => $localMb, 'id' => (int)$acc['id']]
                    );
                }

                $excludeArgs = '';
                foreach ($duExcludePatterns as $pattern) {
                    $normalized = self::normalizeDuExcludePattern((string)$pattern);
                    if ($normalized !== '') {
                        $excludeArgs .= ' --exclude=' . escapeshellarg($normalized);
                    }
                }
                $localRepMb = $localCache[$homeDir]['rep'] ??= (int)trim((string)shell_exec(sprintf(
                    $du . ' -sm%s %s 2>/dev/null | cut -f1',
                    $excludeArgs,
                    escapeshellarg($homeDir)
                )));
                $localReplicableMb += max(0, $localRepMb);
            }
        }

        return [
            'ok' => true,
            'updated' => $updated,
            'disk_map' => $diskMap,
            'local_total_mb' => $localTotalMb,
            'local_replicable_mb' => $localReplicableMb,
        ];
    }

    private static function normalizeDuExcludePattern(string $pattern): string
    {
        $pattern = trim($pattern);
        if ($pattern === '') {
            return '';
        }

        // Keep explicit absolute paths and wildcard patterns as user-provided.
        if (str_starts_with($pattern, '/')
            || str_contains($pattern, '*')
            || str_contains($pattern, '?')
            || str_contains($pattern, '[')
        ) {
            return $pattern;
        }

        // Match at any depth under each hosting home.
        return str_contains($pattern, '/')
            ? '*/' . ltrim($pattern, '/')
            : '*/' . $pattern;
    }

    // ═══════════════════════════════════════════════════════════════
    // lsyncd — Real-time file sync
    // ═══════════════════════════════════════════════════════════════

    public static function isLsyncdInstalled(): bool
    {
        $path = trim((string)shell_exec('which lsyncd 2>/dev/null'));
        return $path !== '' && file_exists($path);
    }

    /**
     * En un nodo donde la copia de ficheros se usa (aquí o en lo que mandó el master) pero
     * lsyncd no está instalado: lo instala en segundo plano (como mucho una vez cada 6 h).
     * Obelix pasó a mandar el 2026-10-18 sin lsyncd instalado y no copió nada a nadie.
     * En un slave el paquete queda parado y sin arrancar con el sistema: solo manda el master.
     * Devuelve el texto de lo hecho o ''.
     */
    public static function ensureLsyncdInstalled(): string
    {
        if (self::isLsyncdInstalled() || !ClusterGuardService::filesyncWanted()) {
            return '';
        }
        if (time() - (int)Settings::get('lsyncd_install_try_at', '0') < 21600) {
            return '';
        }
        Settings::set('lsyncd_install_try_at', (string)time());
        $isSlave = (Settings::get('cluster_role', '') ?: \MuseDockPanel\Env::get('PANEL_ROLE', 'standalone')) === 'slave';
        $script = 'apt-get update -qq; DEBIAN_FRONTEND=noninteractive apt-get install -y -qq lsyncd; mkdir -p /etc/lsyncd'
            . ($isSlave ? '; systemctl disable --now lsyncd' : '');
        shell_exec('nohup flock -n /run/musedock-lsyncd-install.lock timeout 600 sh -c ' . escapeshellarg($script) . ' >/dev/null 2>&1 &');
        LogService::log('filesync', 'install-lsyncd', 'lsyncd no estaba instalado: instalación lanzada en segundo plano');
        return 'lsyncd no estaba instalado: instalándolo en segundo plano' . ($isSlave ? ' (queda parado: en un slave solo arranca si el nodo pasa a mandar)' : '');
    }

    /** Cola de avisos de inotify con la que lsyncd no se desborda en un servidor con muchas webs. */
    public const INOTIFY_QUEUE_TARGET = 1048576;

    public static function inotifyQueueLimit(): int
    {
        return (int)trim((string)@file_get_contents('/proc/sys/fs/inotify/max_queued_events'));
    }

    /**
     * Guardián (cada pasada del worker, como root): donde haya lsyncd, la cola de inotify a 1048576.
     * Con la de fábrica (16384) se desborda, lsyncd se reinicia y recopia todo /var/www/vhosts cada pocos minutos.
     * Persistente en /etc/sysctl.d/90-lsyncd.conf. Idempotente: no hace nada si ya está igual o por encima.
     */
    public static function ensureInotifyLimits(): string
    {
        if (!self::isLsyncdInstalled() || !ClusterGuardService::filesyncWanted()) {
            return '';
        }
        if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
            return '';
        }
        $current = self::inotifyQueueLimit();
        if ($current <= 0 || $current >= self::INOTIFY_QUEUE_TARGET) {
            return '';
        }
        $conf = '/etc/sysctl.d/90-lsyncd.conf';
        $line = 'fs.inotify.max_queued_events = ' . self::INOTIFY_QUEUE_TARGET;
        $old = is_file($conf) ? (string)file_get_contents($conf) : '';
        $new = preg_match('/^\s*fs\.inotify\.max_queued_events\s*=.*$/m', $old)
            ? preg_replace('/^\s*fs\.inotify\.max_queued_events\s*=.*$/m', $line, $old)
            : rtrim("# MuseDock: cola de inotify para lsyncd\n" . $old) . "\n" . $line . "\n";
        if (@file_put_contents($conf, $new) === false) {
            return "no se pudo escribir {$conf}";
        }
        shell_exec('sysctl -q -p ' . escapeshellarg($conf) . ' 2>&1');
        $now = self::inotifyQueueLimit();
        LogService::log('filesync', 'inotify-limit', "Cola de inotify {$current} → {$now} para lsyncd");
        // lsyncd ya arrancado conserva la cola vieja: hay que reiniciarlo para que use la nueva
        if (self::mayPushFiles() && trim((string)shell_exec('systemctl is-active lsyncd 2>/dev/null')) === 'active') {
            shell_exec('systemctl restart lsyncd 2>&1');
        }
        return "cola de avisos de cambios {$current} → {$now} (lsyncd reiniciado)";
    }

    public static function installLsyncd(): array
    {
        $output = shell_exec('apt-get update -qq 2>&1 && apt-get install -y -qq lsyncd 2>&1');
        $installed = self::isLsyncdInstalled();
        if ($installed) {
            @mkdir('/etc/lsyncd', 0755, true);
        }
        return ['ok' => $installed, 'output' => $output];
    }

    public static function getLsyncdStatus(): array
    {
        if (!self::isLsyncdInstalled()) {
            return [
                'installed' => false,
                'running' => false,
                'enabled' => false,
                'health' => 'unknown',
                'issues' => [],
            ];
        }

        $config = self::getConfig();
        $sshPort = (int)($config['ssh_port'] ?? 22);
        $sshUser = (string)($config['ssh_user'] ?? 'root');
        $syncMode = (string)($config['sync_mode'] ?? 'periodic');

        $active = trim((string)shell_exec('systemctl is-active lsyncd 2>/dev/null')) === 'active';
        $enabled = trim((string)shell_exec('systemctl is-enabled lsyncd 2>/dev/null')) === 'enabled';
        $pid = $active ? trim((string)shell_exec('pgrep -x lsyncd 2>/dev/null')) : '';
        $rssMb = self::readProcessRssMb((int)$pid);

        $logPath = '/var/log/lsyncd/lsyncd.log';
        $statusPath = '/var/log/lsyncd/lsyncd.status';
        $logTail = '';
        if (file_exists($logPath)) {
            $logTail = trim((string)shell_exec('tail -30 ' . escapeshellarg($logPath) . ' 2>/dev/null'));
        }

        $recentErrors = '';
        if (file_exists($logPath)) {
            $recentErrors = trim((string)shell_exec(
                "tail -250 " . escapeshellarg($logPath) . " 2>/dev/null | " .
                "grep -E 'Connection refused|rsync error|Permission denied|No route to host|connection unexpectedly closed|Host key verification failed|timed out' | tail -8"
            ));
        }
        $connectionRefusedRecent = stripos($recentErrors, 'Connection refused') !== false;

        $activeEvents = 0;
        if (file_exists($statusPath)) {
            $activeEvents = (int)trim((string)shell_exec("grep -c '^active ' " . escapeshellarg($statusPath) . " 2>/dev/null"));
        }

        $logSizeMb = file_exists($logPath) ? (int)round(filesize($logPath) / 1048576) : 0;
        $statusSizeMb = file_exists($statusPath) ? (int)round(filesize($statusPath) / 1048576) : 0;

        $sshChecks = [];
        $sshUnreachable = [];
        $apiDown = [];
        $nodes = ClusterService::getWebNodes();
        foreach ($nodes as $node) {
            if (!empty($node['standby'])) continue;
            $host = self::extractHostFromUrl((string)($node['api_url'] ?? ''));
            if ($host === '') continue;

            $apiUrl = trim((string)($node['api_url'] ?? ''));
            $apiPort = (int)(parse_url($apiUrl, PHP_URL_PORT) ?: 443);
            $sshOk = self::canConnectTcp($host, $sshPort, 1.5);
            $apiOk = self::canConnectTcp($host, $apiPort, 1.5);
            $entry = [
                'node_id' => (int)($node['id'] ?? 0),
                'node_name' => (string)($node['name'] ?? ('node-' . $host)),
                'host' => $host,
                'ssh_port' => $sshPort,
                'ssh_ok' => $sshOk,
                'api_port' => $apiPort,
                'api_ok' => $apiOk,
            ];
            $sshChecks[] = $entry;
            if (!$sshOk) $sshUnreachable[] = $entry;
            if (!$apiOk) $apiDown[] = $entry;
        }

        $health = 'ok';
        $issues = [];
        if (!$active) {
            $health = 'warning';
            $issues[] = 'lsyncd está detenido';
        }
        if (!empty($sshUnreachable)) {
            $health = 'warning';
            $issues[] = 'Hay nodos sin SSH accesible (Connection refused/timeouts)';
        }
        if ($connectionRefusedRecent) {
            $health = 'warning';
            $issues[] = 'Se detectaron errores recientes "Connection refused" en lsyncd';
        }
        if ($logSizeMb >= 1024) {
            $health = 'warning';
            $issues[] = 'El log de lsyncd es muy grande';
        }
        if ($rssMb >= 1024 || $activeEvents >= 5000) {
            $health = 'critical';
            $issues[] = 'Cola/RAM de lsyncd en nivel crítico';
        }
        // Desbordes de la cola de inotify: cada uno hace que lsyncd vuelva a recorrer y copiar todo el árbol
        // (mortadelo, 2026-12-05: 132 al día con la cola de fábrica de 16384 → un núcleo al 100 % sin parar)
        $overflows = 0;
        if (file_exists($logPath)) {
            $overflows = (int)trim((string)shell_exec('tail -c 50000000 ' . escapeshellarg($logPath) . " 2>/dev/null | grep -a -c 'OVERFLOW in event queue'"));
        }
        if ($overflows > 0) {
            $health = $health === 'critical' ? 'critical' : 'warning';
            $issues[] = "La cola de avisos de cambios se ha desbordado {$overflows} vez/veces hace poco: lsyncd vuelve a copiarlo todo cada vez"
                . ' (límite actual ' . self::inotifyQueueLimit() . '; el panel lo sube solo a ' . self::INOTIFY_QUEUE_TARGET . ')';
        }
        if ($syncMode !== 'lsyncd') {
            $issues[] = 'El modo actual de sync no es lsyncd (está en ' . $syncMode . ')';
        }

        return [
            'installed' => true,
            'running'   => $active,
            'enabled'   => $enabled,
            'pid'       => $pid,
            'log_tail'  => $logTail,
            'health'    => $health,
            'issues'    => $issues,
            'sync_mode' => $syncMode,
            'ssh_user'  => $sshUser,
            'ssh_port'  => $sshPort,
            'rss_mb'    => $rssMb,
            'active_events' => $activeEvents,
            'log_size_mb' => $logSizeMb,
            'inotify_overflows' => $overflows,
            'inotify_queue_limit' => self::inotifyQueueLimit(),
            'status_size_mb' => $statusSizeMb,
            'recent_errors' => $recentErrors,
            'connection_refused_recent' => $connectionRefusedRecent,
            'ssh_checks' => $sshChecks,
            'ssh_unreachable' => $sshUnreachable,
            'api_down' => $apiDown,
        ];
    }

    private static function readProcessRssMb(int $pid): int
    {
        if ($pid < 1) return 0;
        $statusPath = "/proc/{$pid}/status";
        if (!is_file($statusPath)) return 0;
        $content = @file_get_contents($statusPath);
        if (!$content) return 0;
        if (!preg_match('/^VmRSS:\s+(\d+)\s+kB$/m', $content, $m)) return 0;
        return (int)round(((int)$m[1]) / 1024);
    }

    private static function canConnectTcp(string $host, int $port, float $timeout = 1.5): bool
    {
        if ($host === '' || $port < 1 || $port > 65535) return false;
        $errno = 0;
        $errstr = '';
        $fp = @fsockopen($host, $port, $errno, $errstr, $timeout);
        if (!is_resource($fp)) return false;
        fclose($fp);
        return true;
    }

    /**
     * Requires N consecutive successful TCP connects to avoid flapping false-positives.
     */
    private static function canConnectTcpStable(string $host, int $port, int $checks = 3, int $sleepMs = 300): bool
    {
        $checks = max(1, $checks);
        $sleepMs = max(0, $sleepMs);
        for ($i = 0; $i < $checks; $i++) {
            if (!self::canConnectTcp($host, $port, 1.2)) {
                return false;
            }
            if ($i < ($checks - 1) && $sleepMs > 0) {
                usleep($sleepMs * 1000);
            }
        }
        return true;
    }

    /**
     * Generate lsyncd.conf.lua that watches /var/www/vhosts/ and syncs to all slave nodes.
     */
    /**
     * Default exclusion patterns that are always applied to lsyncd/rsync.
     * These are volatile or non-essential paths that cause excessive CPU
     * when synced in real-time (IDE files, conversation logs, caches, etc.).
     */
    /**
     * Default exclusion patterns always applied to periodic rsync.
     * IDE/AI tool directories that are large, machine-specific, and auto-recreate.
     */
    private const FALLBACK_RSYNC_DEFAULT_EXCLUDES = [
        '.claude',
        '.codex',
        '.cline',
        '.vscode-server',
        '.copilot',
        '.git',
        '.cache',
        // Volatile / non-essential runtime data. These are regenerated on the
        // slave and must NOT be copied — logs in particular can grow to tens of
        // GB (a CMS storage/logs was seen at 87 GB) and make a full sync crawl
        // for hours copying data that is pointless on a replica. lsyncd already
        // excluded these; the periodic/full rsync did not, until now.
        'logs',
        'storage/logs',
        'sessions',
        'storage/framework/cache',
        'storage/framework/sessions',
        'storage/framework/views',
        'storage/html-cache',
        'node_modules',
        'php-error.log',
    ];

    private const FALLBACK_LSYNCD_DEFAULT_EXCLUDES = [
        '.vscode-server',
        '.claude',
        '.claude.json',
        '.claude.json.tmp.*',
        '.codex',
        '.cline',
        '.copilot',
        '.gemini',
        '.git',
        '.cache',
        'node_modules',
        'sessions',
        'logs',
        'php-error.log',
        'storage/logs',
        'storage/framework/cache',
        'storage/framework/sessions',
        'storage/framework/views',
        'storage/html-cache',
        'storage/cache',
        '.glide_cache',
        'glide_cache',
        'proxy_cache',
        '*.tmp.*',
    ];

    /** Exclusiones de fábrica (para el botón "Valores por defecto" de Cluster → Archivos). */
    public static function factoryExcludes(): array
    {
        return ['rsync' => self::FALLBACK_RSYNC_DEFAULT_EXCLUDES, 'lsyncd' => self::FALLBACK_LSYNCD_DEFAULT_EXCLUDES];
    }

    /** Ajustes de copia de ficheros que se pasan al otro nodo (ninguno es secreto). */
    public const PEER_KEYS = ['filesync_enabled', 'filesync_method', 'filesync_sync_mode', 'filesync_ssh_user', 'filesync_ssh_port',
        'filesync_ssh_key_path', 'filesync_exclude', 'filesync_bwlimit', 'filesync_interval', 'filesync_lsyncd_auto_heal',
        'filesync_lsyncd_default_excludes', 'filesync_rsync_default_excludes', 'filesync_ssl_certs',
        'filesync_ssl_cert_path', 'filesync_extra_paths'];

    public static function snapshotForPeer(): array
    {
        $o = [];
        foreach (self::PEER_KEYS as $k) {
            $v = Settings::get($k, '');
            // Lo que este nodo nunca configuró va como cadena vacía y, al recibirlo, el otro nodo perdía sus valores por
            // defecto (Obelix: exclusiones y llave SSH vacías; copiaría y borraría .claude, logs, storage/framework…)
            if ($v === '' && in_array($k, self::NEVER_EMPTY, true)) {
                continue;
            }
            $o[$k] = $v;
        }
        $o['filesync_enabled'] = self::enabledForPeer((string)($o['filesync_enabled'] ?? ''), (string)Settings::get(self::STOPPED_BY_FAILOVER, '0'));
        return $o;
    }

    /** '1' = la copia la apagó un relevo, no el administrador: hay que volver a encenderla. */
    public const STOPPED_BY_FAILOVER = 'filesync_stopped_by_failover';

    /**
     * Valor de filesync_enabled que se da a conocer. Al promoverse, un nodo apaga su copia y la enciende hacia el antiguo
     * master; si este está caído no puede, y antes se guardaba y se mandaba «apagada» encima de la configuración buena:
     * nadie volvía a encenderla y los ficheros nuevos se quedaban en un solo servidor (2026-12-30).
     */
    public static function enabledForPeer(string $enabled, string $stoppedByFailover): string
    {
        return $enabled === '1' || $stoppedByFailover === '1' ? '1' : '0';
    }

    /**
     * Carpetas extra que lsyncd copia además de /var/www/vhosts (setting
     * filesync_extra_paths): apps que viven fuera de los hostings. Solo carpetas
     * existentes bajo /opt, /srv o /home; nunca el propio panel (cada nodo tiene el
     * suyo) ni rutas del sistema.
     */
    public static function extraPaths(?string $raw = null): array
    {
        $out = [];
        foreach (self::parseExcludePatterns($raw ?? Settings::get('filesync_extra_paths', '')) as $p) {
            $real = realpath(rtrim($p, '/'));
            if ($real === false || !is_dir($real) || !self::appPathAllowed($real)
                || str_starts_with($real . '/', '/opt/musedock-panel/')) {
                continue;
            }
            $out[$real] = true;
        }
        return array_keys($out);
    }

    /**
     * Dónde puede vivir una app que se copie aparte: /opt, /srv, /home o /var/www (menos
     * /var/www/vhosts, que ya se copia entera).
     */
    private static function appPathAllowed(string $p): bool
    {
        return (bool)preg_match('#^/(opt|srv|home)/[^/]#', $p)
            || (bool)preg_match('#^/var/www/(?!vhosts(/|$))[^/]#', $p);
    }

    /**
     * Carpetas de /opt, /srv o /var/www marcadas como propias de esta máquina (setting
     * filesync_local_paths): no se copian y no se avisa de ellas. Es de cada nodo (no va
     * en PEER_KEYS): cada servidor marca lo suyo.
     */
    public static function localPaths(): array
    {
        $out = [];
        foreach (self::parseExcludePatterns(Settings::get('filesync_local_paths', '')) as $p) {
            $out[rtrim($p, '/')] = true;
        }
        return array_keys($out);
    }

    /** Añade o quita carpetas propias de la máquina. Devuelve la lista resultante. */
    public static function setLocalPaths(array $add, array $remove = []): array
    {
        $norm = static function ($p): string {
            $p = rtrim(trim((string)$p), '/');
            return realpath($p) ?: $p;
        };
        $list = array_fill_keys(self::localPaths(), true);
        foreach ($add as $p) {
            $p = $norm($p);
            if (preg_match('#^/(opt|srv|var/www)/[^/]+$#', $p) && $p !== '/var/www/vhosts') {
                $list[$p] = true;
            }
        }
        foreach ($remove as $p) {
            unset($list[$norm($p)]);
        }
        $list = array_keys($list);
        sort($list);
        Settings::set('filesync_local_paths', implode("\n", $list));
        return $list;
    }

    /**
     * Carpetas de primer nivel de /opt, /srv y /var/www (menos vhosts) que no se copian a ningún nodo ni están
     * marcadas como propias de la máquina. Es lo que faltaría en el servidor de relevo si
     * este cae: una app nueva instalada fuera de los hostings. Se dejan fuera el propio
     * panel, lo que instala un paquete del sistema (dpkg) y las carpetas vacías u ocultas.
     *
     * @return array<string,string> carpeta => tamaño ('' si $sizes es false)
     */
    public static function unsyncedAppFolders(bool $sizes = true): array
    {
        // CardDAV lo instala el propio panel en cada nodo (sus datos van en base replicada).
        $covered = array_merge(self::extraPaths(), self::localPaths(), [dirname(CardDavService::BAIKAL_DIR)]);
        $panel = realpath(dirname(__DIR__, 2)) ?: '';
        $out = [];
        foreach (['/opt', '/srv', '/var/www'] as $base) {
            foreach (glob($base . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
                $name = basename($dir);
                if ($name[0] === '.' || $name === 'lost+found' || is_link($dir) || $dir === '/var/www/vhosts') {
                    continue;
                }
                $real = realpath($dir);
                if ($real === false || $real === $panel || count(@scandir($real) ?: []) <= 2) {
                    continue;
                }
                foreach ($covered as $c) {
                    if ($c === $real || str_starts_with($c, $real . '/')) {
                        continue 2;
                    }
                }
                exec('dpkg-query -S ' . escapeshellarg($real) . ' >/dev/null 2>&1', $o, $rc);
                if ($rc === 0) {
                    continue;
                }
                $out[$real] = $sizes ? (trim((string)shell_exec('timeout 20 du -sh ' . escapeshellarg($real) . ' 2>/dev/null | cut -f1')) ?: '?') : '';
            }
        }
        ksort($out);
        return $out;
    }

    /**
     * En el master con copia de ficheros activa: avisa (una vez por cambio de la lista)
     * de las carpetas de apps que no llegarían al servidor de relevo.
     */
    public static function checkUnsyncedAndAlert(): array
    {
        if (Settings::get('cluster_role', '') !== 'master' || Settings::get('filesync_enabled', '0') !== '1') {
            return [];
        }
        $found = self::unsyncedAppFolders();
        $hash = $found ? md5(implode("\n", array_keys($found))) : '';
        if ($hash === Settings::get('filesync_unsynced_hash', '')) {
            return $found;
        }
        Settings::set('filesync_unsynced_hash', $hash);
        if (!$found) {
            return $found;
        }
        $host = trim((string)gethostname());
        $lines = [];
        foreach ($found as $dir => $size) {
            $lines[] = "  - {$dir} ({$size})";
        }
        $msg = "En {$host} hay carpetas de aplicaciones (en /opt, /srv o /var/www) que NO se copian al servidor de relevo:\n\n"
            . implode("\n", $lines) . "\n\n"
            . "Si este servidor cae, el otro no las tendría (ni su código ni sus ficheros).\n"
            . "Para cada una, decide:\n"
            . "  - Es una app que debe seguir funcionando tras un relevo: añádela a la copia\n"
            . "    (MCP filesync_extra_paths, o en este servidor: php bin/cluster-switch.php sync-add <carpeta>).\n"
            . "    Si tiene base de datos, debe estar en una base replicada, no en la del panel.\n"
            . "  - Es algo solo de esta máquina (copias, herramientas, pruebas): márcala como propia\n"
            . "    (MCP filesync_extra_paths con local_paths, o: php bin/cluster-switch.php sync-local <carpeta>).\n\n"
            . "No se vuelve a avisar hasta que cambie la lista.";
        NotificationService::send("Carpetas sin copia al servidor de relevo en {$host}", $msg, 'filesync_unsynced');
        return $found;
    }

    /** Rol efectivo de este nodo (master / slave / standalone). */
    public static function clusterRole(): string
    {
        return (string)(Settings::get('cluster_role', '') ?: \MuseDockPanel\Env::get('PANEL_ROLE', 'standalone'));
    }

    /**
     * Regla única de la copia de ficheros: solo el nodo que manda (master) envía; un slave solo recibe.
     * Con el relevo el rol cambia y la copia cambia de sentido; nunca hay dos nodos enviándose a la vez.
     */
    public static function mayPushFiles(): bool
    {
        return self::clusterRole() === 'master';
    }

    /**
     * Deja lsyncd como manda el rol: en un slave parado y desactivado (solo recibe); en el master con la copia
     * en vivo activada, en marcha. Idempotente, la llama el worker en cada ciclo y los relevos.
     * @return array{action:string,detail:string}
     */
    public static function ensureLsyncdForRole(): array
    {
        $role = self::clusterRole();
        $alive = static fn(): bool => trim((string)shell_exec('pgrep -x lsyncd 2>/dev/null')) !== '';
        $active = trim((string)shell_exec('systemctl is-active lsyncd 2>/dev/null')) === 'active' || $alive();
        $enabled = trim((string)shell_exec('systemctl is-enabled lsyncd 2>/dev/null')) === 'enabled';
        if ($role === 'slave') {
            if ($active || $enabled) {
                shell_exec('systemctl disable --now lsyncd 2>&1');
                // Con el servicio SysV (init.d) el stop de systemd puede dejar el demonio vivo: se remata el proceso
                if ($alive()) {
                    shell_exec('pkill -TERM -x lsyncd 2>&1; sleep 2');
                    if ($alive()) {
                        shell_exec('pkill -KILL -x lsyncd 2>&1');
                    }
                }
                LogService::log('filesync', 'receive-only', 'Este nodo es slave: lsyncd parado y desactivado (solo recibe ficheros del master)');
                return ['action' => 'stopped', 'detail' => 'slave: lsyncd parado (solo recibe)'];
            }
            return ['action' => 'none', 'detail' => 'slave: lsyncd ya parado'];
        }
        if ($role !== 'master') {
            return ['action' => 'none', 'detail' => 'rol ' . $role . ': no se toca lsyncd'];
        }
        if ($active || !self::isLsyncdInstalled() || Settings::get('filesync_enabled', '0') !== '1'
            || (self::getConfig()['sync_mode'] ?? '') !== 'lsyncd'
            || Settings::get('cluster_fenced', '0') === '1' || is_file(FailoverSafetyService::FENCE_FLAG)) {
            return ['action' => 'none', 'detail' => 'master: nada que cambiar'];
        }
        $gen = self::generateLsyncdConfig();
        if (empty($gen['ok'])) {
            return ['action' => 'none', 'detail' => 'master: sin configuración (' . ($gen['error'] ?? '?') . ')'];
        }
        shell_exec('systemctl enable --now lsyncd 2>&1');
        LogService::log('filesync', 'send-resumed', 'Este nodo es master: lsyncd arrancado (envía a los otros nodos)');
        return ['action' => 'started', 'detail' => 'master: lsyncd arrancado'];
    }

    public static function generateLsyncdConfig(): array
    {
        if (!self::mayPushFiles()) {
            if (self::clusterRole() === 'slave') {
                self::ensureLsyncdForRole();
            }
            return ['ok' => false, 'receive_only' => true, 'error' => 'Este nodo no es el master (rol ' . self::clusterRole() . '): solo recibe ficheros, no envía'];
        }
        $config = self::getConfig();
        $nodes = ClusterService::getWebNodes();
        // Filter out standby and non-web nodes — DB-only replicas don't need file sync
        $nodes = array_filter($nodes, fn($n) => empty($n['standby']));
        if (empty($nodes)) {
            return ['ok' => false, 'error' => 'No hay nodos slave activos (todos en standby o ninguno configurado)'];
        }

        $port = $config['ssh_port'] ?? 22;
        $keyPath = $config['ssh_key_path'] ?? '/root/.ssh/id_ed25519';
        $user = $config['ssh_user'] ?? 'root';
        $bwLimit = $config['bandwidth_limit'] ?? 0;
        $userExcludes = self::parseExcludePatterns((string)($config['exclude_patterns'] ?? ''));

        $lua = "-- lsyncd configuration — auto-generated by MuseDock Panel\n";
        $lua .= "-- Do not edit manually; changes will be overwritten.\n\n";
        $lua .= "settings {\n";
        $lua .= "    logfile    = \"/var/log/lsyncd/lsyncd.log\",\n";
        $lua .= "    statusFile = \"/var/log/lsyncd/lsyncd.status\",\n";
        $lua .= "    nodaemon   = false,\n";
        $lua .= "    maxProcesses = 2,\n";
        $lua .= "    insist     = true,\n";
        $lua .= "}\n\n";

        // /var/www/vhosts + carpetas extra (apps fuera de los hostings, p. ej. /opt/<app>).
        // Las extra solo van a los nodos elegidos (filesync_extra_nodes): la copia es en
        // espejo (borra en destino) y otro nodo podría tener sus propias cosas ahí.
        $extra = self::extraPaths();
        $extraNodes = array_map('intval', self::parseExcludePatterns(Settings::get('filesync_extra_nodes', '')));
        foreach ($nodes as $node) {
          $sources = in_array((int)$node['id'], $extraNodes, true) ? array_merge(['/var/www/vhosts'], $extra) : ['/var/www/vhosts'];
          foreach ($sources as $src) {
            $host = self::extractHostFromUrl($node['api_url']);
            $nodeName = preg_replace('/[^a-zA-Z0-9_]/', '_', $node['name'] ?? 'node');

            $lua .= "-- Node: {$node['name']} ({$host}) — {$src}\n";
            $lua .= "sync {\n";
            $lua .= "    default.rsync,\n";
            $lua .= "    source = \"{$src}/\",\n";
            $lua .= "    target = \"{$user}@{$host}:{$src}/\",\n";
            $lua .= "    delay  = 15,\n";
            // "running": se copian los borrados que ocurren con lsyncd en marcha, pero NO en
            // la sincronización inicial al arrancar. Si el origen vuelve con un disco más
            // antiguo (p. ej. Proxmox lo arranca en otra máquina con la réplica de hace un
            // minuto), antes se borraban en la copia los ficheros de ese último minuto.
            $lua .= "    delete = \"running\",\n";

            // Merge built-in excludes + user pattern excludes + specific path exclusions
            $specificExclusions = self::parseExcludePatterns(Settings::get('filesync_exclusions_list', ''));
            $allExcludes = array_unique(array_merge(self::getLsyncdDefaultExcludes(), $userExcludes, $specificExclusions));
            if (!empty($config['lsyncd_keep_dirs'])) {
                $allExcludes = self::keepDirExcludes($allExcludes);
            }
            if (!empty($allExcludes)) {
                $lua .= "    exclude = {\n";
                foreach ($allExcludes as $ex) {
                    $lua .= "        \"" . addcslashes($ex, '"') . "\",\n";
                }
                $lua .= "    },\n";
            }

            // ControlMaster: lsyncd lanza un rsync (y un ssh) por tanda de cambios y
            // carpeta, cada `delay` s: sin reutilizar la conexión eran ~13 logins de
            // root por minuto en el nodo (Filemon, 2026-10-01), cada uno con su
            // sesión de systemd y su línea en auth.log.
            $sshRsh = "ssh " . self::hostKeyOpts() . " -o ConnectTimeout=8 -o BatchMode=yes -o PasswordAuthentication=no -o PreferredAuthentications=publickey -o IdentitiesOnly=yes -o NumberOfPasswordPrompts=0"
                . " -o ControlMaster=auto -o ControlPath=/run/musedock-lsyncd-%C -o ControlPersist=600 -o ServerAliveInterval=30"
                . " -p {$port} -i {$keyPath}";

            $lua .= "    rsync = {\n";
            $lua .= "        binary   = \"/opt/musedock-panel/bin/rsync-nice\",\n";
            $lua .= "        archive  = true,\n";
            $lua .= self::rsyncPreserveLines(!empty($config['lsyncd_acls']));
            $lua .= "        compress = true,\n";
            $lua .= "        rsh      = \"" . addcslashes($sshRsh, '"') . "\",\n";
            if ($bwLimit > 0) {
                $lua .= "        bwlimit  = {$bwLimit},\n";
            }
            $lua .= "    },\n";
            $lua .= "}\n\n";
          }
        }

        @mkdir('/etc/lsyncd', 0755, true);
        @mkdir('/var/log/lsyncd', 0755, true);
        $confPath = '/etc/lsyncd/lsyncd.conf.lua';
        $written = @file_put_contents($confPath, $lua);

        if ($written === false) {
            return ['ok' => false, 'error' => 'No se pudo escribir ' . $confPath];
        }

        return ['ok' => true, 'path' => $confPath, 'config' => $lua];
    }

    public static function startLsyncd(): array
    {
        // Regenerate config before starting
        $genResult = self::generateLsyncdConfig();
        if (!$genResult['ok']) {
            return $genResult;
        }

        shell_exec('systemctl enable lsyncd 2>&1');
        $output = shell_exec('systemctl restart lsyncd 2>&1');
        sleep(1);
        $status = self::getLsyncdStatus();

        return [
            'ok' => $status['running'],
            'output' => $output,
            'status' => $status,
        ];
    }

    public static function stopLsyncd(): array
    {
        shell_exec('systemctl stop lsyncd 2>&1');
        shell_exec('systemctl disable lsyncd 2>&1');
        sleep(1);
        $status = self::getLsyncdStatus();

        return [
            'ok' => !$status['running'],
            'status' => $status,
        ];
    }

    /**
     * Reload lsyncd config without stopping (e.g. after adding a new hosting/node).
     */
    public static function reloadLsyncd(): array
    {
        $genResult = self::generateLsyncdConfig();
        if (!$genResult['ok']) {
            return $genResult;
        }

        $output = shell_exec('systemctl restart lsyncd 2>&1');
        sleep(1);
        $status = self::getLsyncdStatus();

        return ['ok' => $status['running'], 'output' => $output, 'status' => $status];
    }

    /**
     * Emergency auto-heal for lsyncd congestion due to SSH failures.
     * If SSH is down but panel API is reachable, switch to periodic HTTPS sync
     * and stop lsyncd to prevent RAM/queue runaway.
     */
    public static function autoHealLsyncd(): array
    {
        $before = self::getLsyncdStatus();
        $actions = [];

        if (empty($before['installed'])) {
            return ['ok' => false, 'error' => 'lsyncd no está instalado', 'before' => $before, 'actions' => $actions];
        }

        $sshUnreachable = $before['ssh_unreachable'] ?? [];
        $apiDown = $before['api_down'] ?? [];
        $recentErrors = strtolower((string)($before['recent_errors'] ?? ''));
        $hasAuthIssue = $recentErrors !== '' && (
            str_contains($recentErrors, 'permission denied')
            || str_contains($recentErrors, 'too many authentication failures')
            || str_contains($recentErrors, 'host key verification failed')
            || str_contains($recentErrors, 'no route to host')
        );
        $hasSshIssue = !empty($sshUnreachable) || $hasAuthIssue;
        $allApiUp = empty($apiDown);

        if ($hasSshIssue && $allApiUp) {
            // Safe fallback: stop real-time SSH sync and move to periodic HTTPS.
            self::saveConfig([
                'filesync_sync_mode' => 'periodic',
                'filesync_method' => 'https',
            ]);
            $actions[] = 'Configuración cambiada a periodic + HTTPS';

            $stop = self::stopLsyncd();
            if ($stop['ok']) {
                $actions[] = 'lsyncd detenido para evitar crecimiento de cola/RAM';
            } else {
                $actions[] = 'No se pudo detener lsyncd automáticamente';
            }

            Settings::set('filesync_lsyncd_last_autofix', date('Y-m-d H:i:s'));
            Settings::set('filesync_lsyncd_last_autofix_reason', 'ssh_unreachable_fallback_https');
        } else {
            // If SSH is OK (or API is also down), do a lighter recovery attempt.
            $reload = self::reloadLsyncd();
            $actions[] = $reload['ok']
                ? 'lsyncd recargado/reiniciado'
                : 'Intento de recarga de lsyncd falló';

            Settings::set('filesync_lsyncd_last_autofix', date('Y-m-d H:i:s'));
            Settings::set('filesync_lsyncd_last_autofix_reason', $hasSshIssue ? 'ssh_unreachable_api_down' : 'reload_only');
        }

        $after = self::getLsyncdStatus();
        return ['ok' => true, 'before' => $before, 'after' => $after, 'actions' => $actions];
    }

    /**
     * Retry real-time SSH sync safely after a degraded state.
     * Only switches back to lsyncd+ssh if SSH to all active nodes is reachable.
     */
    public static function retryLsyncdSsh(): array
    {
        $configBefore = self::getConfig();
        $before = self::getLsyncdStatus();
        $actions = [];

        if (empty($before['installed'])) {
            return ['ok' => false, 'error' => 'lsyncd no está instalado', 'before' => $before];
        }

        $config = self::getConfig();
        $sshPort = (int)($config['ssh_port'] ?? 22);
        $sshKeyPath = (string)($config['ssh_key_path'] ?? '/root/.ssh/id_ed25519');
        $sshUser = (string)($config['ssh_user'] ?? 'root');

        $unstableNodes = [];
        $authFailedNodes = [];
        $nodes = ClusterService::getWebNodes();
        foreach ($nodes as $node) {
            if (!empty($node['standby'])) continue;
            $host = self::extractHostFromUrl((string)($node['api_url'] ?? ''));
            if ($host === '') continue;
            $nodeName = (string)($node['name'] ?? $host);

            if (!self::canConnectTcpStable($host, $sshPort, 3, 350)) {
                $unstableNodes[] = $nodeName;
                continue;
            }

            $sshCheck = self::testSshConnection($host, $sshPort, $sshKeyPath, $sshUser);
            if (!($sshCheck['ok'] ?? false)) {
                $authFailedNodes[] = $nodeName;
            }
        }

        if (!empty($unstableNodes) || !empty($authFailedNodes)) {
            $parts = [];
            if (!empty($unstableNodes)) {
                $parts[] = 'SSH inestable/no accesible: ' . implode(', ', array_unique($unstableNodes));
            }
            if (!empty($authFailedNodes)) {
                $parts[] = 'Autenticación por clave fallida: ' . implode(', ', array_unique($authFailedNodes));
            }
            return [
                'ok' => false,
                'error' => implode(' | ', $parts),
                'before' => $before,
                'status' => $before,
            ];
        }

        $sshUnreachable = $before['ssh_unreachable'] ?? [];
        if (!empty($sshUnreachable)) {
            $names = array_values(array_unique(array_map(
                static fn($n) => (string)($n['node_name'] ?? ($n['host'] ?? 'nodo')),
                $sshUnreachable
            )));
            return [
                'ok' => false,
                'error' => 'SSH aún no accesible: ' . implode(', ', $names),
                'before' => $before,
                'status' => $before,
            ];
        }

        self::saveConfig([
            'filesync_sync_mode' => 'lsyncd',
            'filesync_method' => 'ssh',
        ]);
        $actions[] = 'Configuración cambiada a lsyncd + SSH';

        $start = self::startLsyncd();
        $after = $start['status'] ?? self::getLsyncdStatus();

        if (!($start['ok'] ?? false) || empty($after['running'])) {
            self::saveConfig([
                'filesync_sync_mode' => (string)($configBefore['sync_mode'] ?? 'periodic'),
                'filesync_method' => (string)($configBefore['method'] ?? 'https'),
            ]);
            return [
                'ok' => false,
                'error' => (string)($start['error'] ?? 'No se pudo iniciar lsyncd'),
                'before' => $before,
                'after' => $after,
                'output' => (string)($start['output'] ?? ''),
                'rolled_back' => true,
                'actions' => $actions,
            ];
        }

        $actions[] = 'lsyncd iniciado correctamente';

        $details = "Reintento manual exitoso desde monitor/cluster.\n"
            . "Acciones: " . implode(' · ', $actions);
        self::pushMonitorAlert(
            'LSYNCD_SYNC_RECOVERED',
            'lsyncd recuperado: sync en tiempo real por SSH restablecido. Ir a /settings/cluster#archivos',
            null,
            $details
        );

        return [
            'ok' => true,
            'before' => $before,
            'after' => $after,
            'actions' => $actions,
            'output' => (string)($start['output'] ?? ''),
        ];
    }

    private static function pushMonitorAlert(string $type, string $message, ?float $value = null, string $details = ''): void
    {
        if (AlertPolicyService::hidden($type)) {
            return; // oculto del monitor (Ajustes → Avisos)
        }
        try {
            Database::insert('monitor_alerts', [
                'ts' => date('Y-m-d H:i:s'),
                'host' => (gethostname() ?: 'localhost'),
                'type' => $type,
                'message' => $message,
                'value' => $value,
                'acknowledged' => false,
                'details' => $details,
            ]);
        } catch (\Throwable $e) {
            // Best-effort notification path; do not fail main operation.
        }
    }
}
