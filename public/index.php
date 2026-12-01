<?php
/**
 * MuseDock Panel - Entry Point
 * Independent hosting panel on port 8444
 */

if (!defined('PANEL_ROOT')) define('PANEL_ROOT', dirname(__DIR__));



// Autoloader
spl_autoload_register(function ($class) {
    $prefix = 'MuseDockPanel\\';
    if (strncmp($prefix, $class, strlen($prefix)) !== 0) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = PANEL_ROOT . '/app/' . str_replace('\\', '/', $relative) . '.php';
    if (file_exists($file)) {
        require $file;
    }
});

// Config
$config = require PANEL_ROOT . '/config/panel.php';
define('PANEL_VERSION', $config['version']);

$requestPath = strtok($_SERVER['REQUEST_URI'] ?? '/', '?') ?: '/';
if (rtrim($requestPath, '/') === '/api/internal/smtp-config') {
    (new \MuseDockPanel\Controllers\MailController())->internalSmtpConfig();
    exit;
}

// IP allowlist (ALLOWED_IPS in .env)
$allowedIps = array_values($config['allowed_ips'] ?? []);
// El mapa de dominios del proxy de entrada alternativa tiene su propia clave (IngressService).
// La API de las sondas de bloqueos de Cloudflare (CfGuardController) también: va con token de sonda.
if (!empty($allowedIps) && rtrim($requestPath, '/') !== '/api/ingress/domains'
    && !str_starts_with($requestPath, '/api/cf-guard/')
    && !\MuseDockPanel\ChatGpt\IngressPolicy::exempt($requestPath, $_SERVER)) {
    // Auditoría 2026-11-30: IP del cliente centralizada (PANEL_PROXY_SECRET, último salto de Caddy).
    $clientIp = \MuseDockPanel\Security\ClientIp::resolve();

    $cidrMatch = static function (string $ip, string $rule): bool {
        if (!str_contains($rule, '/')) {
            return false;
        }

        [$subnet, $prefix] = explode('/', $rule, 2);
        if (!is_numeric($prefix)) {
            return false;
        }

        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }

        $prefix = (int)$prefix;
        $maxBits = strlen($ipBin) * 8;
        if ($prefix < 0 || $prefix > $maxBits) {
            return false;
        }

        $fullBytes = intdiv($prefix, 8);
        $remainingBits = $prefix % 8;

        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
            return false;
        }

        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;
        return (ord($ipBin[$fullBytes]) & $mask) === (ord($subnetBin[$fullBytes]) & $mask);
    };

    $isAllowed = false;
    foreach ($allowedIps as $rule) {
        $rule = trim((string)$rule);
        if ($rule === '') {
            continue;
        }
        if ($clientIp !== '' && ($rule === $clientIp || $cidrMatch($clientIp, $rule))) {
            $isAllowed = true;
            break;
        }
    }

    if (!$isAllowed) {
        http_response_code(403);
        if (str_starts_with($requestPath, '/api/')) {
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'error' => 'Access denied by IP allowlist']);
        } else {
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'Access denied by IP allowlist.';
        }
        exit;
    }
}

// Dedicated direct host never falls through to panel administration, even with a forged Host.
if (\MuseDockPanel\DirectMcp\Gateway::host($_SERVER) || in_array($requestPath, ['/mcp','/oauth/authorize','/oauth/token','/oauth/revoke'], true)) {
    (new \MuseDockPanel\Controllers\DirectMcpController())->endpoint();
}

// OAuth discovery/token routes have no panel session and never reach admin routing.
if (\MuseDockPanel\ChatGpt\IngressPolicy::publicPath($requestPath)) {
    (new \MuseDockPanel\Controllers\ChatGptController())->publicEndpoint();
}
// Tunnel endpoint is locally reachable only; it uses independent OAuth grants.
if ($requestPath === '/api/mcp/chatgpt') {
    (new \MuseDockPanel\Controllers\ChatGptController())->mcp();
}

// Session (hardened)
ini_set('session.save_path', $config['session']['path']);
// Detrás de Caddy, PHP no ve HTTPS: se cree X-Forwarded-Proto solo si la conexión es local.
$sessionIsHttps = \MuseDockPanel\Security\ClientIp::isHttps();
$sessionLifetime = max(300, (int)($config['session']['lifetime'] ?? 7200));
ini_set('session.cookie_secure', $sessionIsHttps ? '1' : '0');
ini_set('session.cookie_httponly', '1');
// Lax y no Strict: con Strict el navegador no manda la cookie al abrir un enlace del panel
// desde otro sitio (un correo de aviso en Gmail) y parecía que se cerraba la sesión. Los POST
// de otros sitios siguen sin cookie y además llevan token CSRF.
ini_set('session.cookie_samesite', 'Lax');
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
// Las sesiones con "Mantener la sesión iniciada" duran días: el limpiador no debe borrarlas antes.
$rememberMax = (int)($config['session']['remember_max_days'] ?? 1825) * 86400;
ini_set('session.gc_maxlifetime', (string)max($sessionLifetime * 2, $rememberMax));
session_name($config['session']['name']);
session_start();

// Caducidad por inactividad (SESSION_LIFETIME, 2 h por defecto) para sesiones con login.
// Con "Mantener la sesión iniciada" no caduca por inactividad, sino en la fecha fijada al entrar.
if (isset($_SESSION['panel_user'])) {
    $lastSeen = (int)($_SESSION['_last_seen'] ?? 0);
    $rememberUntil = (int)($_SESSION['_remember_until'] ?? 0);
    if ($rememberUntil > 0 ? time() > $rememberUntil : ($lastSeen > 0 && (time() - $lastSeen) > $sessionLifetime)) {
        $_SESSION = [];
        session_regenerate_id(true);
    } else {
        $_SESSION['_last_seen'] = time();
    }
}

// Security headers
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('X-XSS-Protection: 1; mode=block');
header('Referrer-Policy: strict-origin-when-cross-origin');
// CSP mínima compatible con los scripts/estilos en línea de las vistas: sin marcos ajenos, sin <base> ni plugins.
header("Content-Security-Policy: frame-ancestors 'none'; base-uri 'self'; object-src 'none'");
// Auditoría 2026-11-30: política más estricta en modo solo-informe (no bloquea) para ver qué rompería.
// Orígenes reales de las vistas: cdn.jsdelivr.net (bootstrap, bootstrap-icons, chart.js, sweetalert2).
// Pendiente (trabajo futuro): nonce por petición y quitar 'unsafe-inline' de script-src.
header("Content-Security-Policy-Report-Only: default-src 'self'; "
    . "script-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; "
    . "style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; "
    . "font-src 'self' data: https://cdn.jsdelivr.net; "
    . "img-src 'self' data: blob:; connect-src 'self'; form-action 'self'; "
    . "frame-ancestors 'none'; base-uri 'self'; object-src 'none'");
header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');

// HSTS is intentionally disabled by default for the admin panel port (8444),
// to avoid browser lockouts when cert mode changes (ACME/internal fallback).
// Enable only when explicitly configured and only on canonical HTTPS/443.
$isHttpsReq = \MuseDockPanel\Security\ClientIp::isHttps();
$hstsEnabled = \MuseDockPanel\Env::bool('PANEL_HSTS_ENABLED', false);
$reqPort = (int)($_SERVER['HTTP_X_FORWARDED_PORT'] ?? 0);
if ($reqPort <= 0) {
    $hostHeader = (string)($_SERVER['HTTP_HOST'] ?? '');
    if ($hostHeader !== '' && str_contains($hostHeader, ':')) {
        $parts = explode(':', $hostHeader);
        $tail = (string)end($parts);
        $candidate = (int)$tail;
        if ($candidate > 0) {
            $reqPort = $candidate;
        }
    }
}
if ($reqPort <= 0) {
    $reqPort = (int)($_SERVER['SERVER_PORT'] ?? ($isHttpsReq ? 443 : 80));
}
if ($hstsEnabled && $isHttpsReq && $reqPort === 443) {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

// Auto-run pending migrations (safe — uses transactions + IF NOT EXISTS)
try {
    $pendingMigrations = \MuseDockPanel\Services\MigrationService::getPending();
    if (!empty($pendingMigrations)) {
        \MuseDockPanel\Services\MigrationService::runPending();
    }
} catch (\Throwable) {
    // Database may not be ready yet (first-run) — skip silently
}

// Share config with views
\MuseDockPanel\View::share('panelVersion', PANEL_VERSION);
\MuseDockPanel\View::share('panelName', $config['name']);
\MuseDockPanel\View::share('panelHostname', gethostname() ?: php_uname('n'));
\MuseDockPanel\View::share('currentUser', \MuseDockPanel\Auth::user());

// ===============================
// Portal module discovery
// ===============================
// If the portal package is installed and licensed, let it register its routes.
// The portal runs on a separate port with its own entry point, but can also
// register routes under /portal/* prefix on the admin panel for cross-linking.
if (file_exists('/opt/musedock-portal/bootstrap.php')
    && \MuseDockPanel\Services\LicenseService::hasFeature(\MuseDockPanel\Services\LicenseService::FEATURE_PORTAL)) {
    require_once '/opt/musedock-portal/bootstrap.php';
}

// ===============================
// First-run setup (no admin exists)
// ===============================
// Auditoría 2026-11-30: fail-closed; si no se puede saber si hay admins (BD caída), 503 en vez de abrir /setup.
if (\MuseDockPanel\Controllers\SetupController::setupState() === 'error') {
    http_response_code(503);
    header('Retry-After: 30');
    if (str_starts_with($requestPath, '/api/')) {
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'Panel no disponible (base de datos)']);
    } else {
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Panel no disponible temporalmente (base de datos). Reintenta en unos segundos.';
    }
    exit;
}
if (\MuseDockPanel\Controllers\SetupController::needsSetup()) {
    \MuseDockPanel\Router::get('/setup', 'SetupController@index');
    \MuseDockPanel\Router::post('/setup/install', 'SetupController@install');
    // Redirect everything else to setup
    $setupUri = strtok($_SERVER['REQUEST_URI'], '?');
    $setupUri = rtrim($setupUri, '/') ?: '/';
    if (!in_array($setupUri, ['/setup', '/setup/install']) && !preg_match('/\.(css|js|png|svg|ico)$/', $setupUri)) {
        header('Location: /setup');
        exit;
    }
    \MuseDockPanel\Router::dispatch();
    return;
}

// Middleware
\MuseDockPanel\Router::middleware('ApiAuthMiddleware');
\MuseDockPanel\Router::middleware('AuthMiddleware');

// ===============================
// API Routes (token auth via ApiAuthMiddleware)
// ===============================
\MuseDockPanel\Router::get('/api/health', 'ClusterApiController@health');
\MuseDockPanel\Router::get('/api/domains', 'ClusterApiController@domains');
\MuseDockPanel\Router::get('/api/cluster/status', 'ClusterApiController@status');
\MuseDockPanel\Router::get('/api/cluster/heartbeat', 'ClusterApiController@heartbeat');
\MuseDockPanel\Router::post('/api/cluster/action', 'ClusterApiController@action');

// MCP server (Model Context Protocol). Apagado por defecto; autenticación propia
// por token Bearer dentro del controlador (no pasa por ApiAuthMiddleware).
// Emparejamiento de nodos: público, pero solo responde con la ventana abierta en el
// master (404 si no) y unirse exige aprobar el código en el master.
\MuseDockPanel\Router::post('/api/pair/request', 'ClusterPairController@request');
\MuseDockPanel\Router::post('/api/mcp', 'McpController@handle');
// Mapa de dominios para el proxy de entrada alternativa (clave propia en el controlador).
\MuseDockPanel\Router::get('/api/ingress/domains', 'IngressController@domains');
// Sondas de bloqueos de Cloudflare (token de sonda; mismo protocolo que MuseDock CMS)
\MuseDockPanel\Router::get('/api/cf-guard/targets', 'CfGuardController@apiTargets');
\MuseDockPanel\Router::post('/api/cf-guard/report', 'CfGuardController@apiReport');
\MuseDockPanel\Router::get('/api/mcp', 'McpController@handle');

// Federation API (token auth — called by remote peers)
\MuseDockPanel\Router::get('/api/federation/health', 'FederationApiController@health');
\MuseDockPanel\Router::post('/api/federation/check-space', 'FederationApiController@checkSpace');
\MuseDockPanel\Router::post('/api/federation/check-conflicts', 'FederationApiController@checkConflicts');
\MuseDockPanel\Router::post('/api/federation/prepare', 'FederationApiController@prepare');
\MuseDockPanel\Router::post('/api/federation/finalize', 'FederationApiController@finalize');
\MuseDockPanel\Router::post('/api/federation/verify', 'FederationApiController@verify');
\MuseDockPanel\Router::get('/api/federation/server-info', 'FederationApiController@serverInfo');
\MuseDockPanel\Router::post('/api/federation/install-ssh-key', 'FederationApiController@installSshKey');
\MuseDockPanel\Router::post('/api/federation/rollback', 'FederationApiController@rollback');
\MuseDockPanel\Router::post('/api/federation/complete', 'FederationApiController@complete');
\MuseDockPanel\Router::post('/api/federation/handshake', 'FederationApiController@handshake');
\MuseDockPanel\Router::post('/api/federation/pause-sync', 'FederationApiController@pauseSync');

// Federation Backup API (remote backup storage)
\MuseDockPanel\Router::get('/api/federation/backups/list', 'FederationApiController@backupsList');
\MuseDockPanel\Router::post('/api/federation/backups/receive', 'FederationApiController@backupsReceive');
\MuseDockPanel\Router::get('/api/federation/backups/download', 'FederationApiController@backupsDownload');
\MuseDockPanel\Router::post('/api/federation/backups/receive-upload', 'FederationApiController@backupsReceiveUpload');
\MuseDockPanel\Router::post('/api/federation/backups/delete', 'FederationApiController@backupsDelete');

// ===============================
// Routes
// ===============================

// Portal stub (shows "not activated" or redirects to portal if licensed)
\MuseDockPanel\Router::get('/portal', 'PortalStubController@index');

// Auth
\MuseDockPanel\Router::get('/login', 'AuthController@loginForm');
\MuseDockPanel\Router::post('/login/submit', 'AuthController@login');
\MuseDockPanel\Router::get('/login/mfa', 'AuthController@mfaForm');
\MuseDockPanel\Router::post('/login/mfa/verify', 'AuthController@mfaVerify');
// Auditoría 2026-11-30: cerrar sesión solo por POST + CSRF; GET /logout vuelve al panel sin cerrar.
\MuseDockPanel\Router::get('/logout', 'AuthController@logout');
\MuseDockPanel\Router::post('/logout', 'AuthController@logout');

// Dashboard
\MuseDockPanel\Router::get('/', 'DashboardController@index');
\MuseDockPanel\Router::get('/dashboard/processes', 'DashboardController@processes');
\MuseDockPanel\Router::get('/dashboard/process-detail', 'DashboardController@processDetail');
\MuseDockPanel\Router::post('/dashboard/process-kill', 'DashboardController@processKill');
\MuseDockPanel\Router::post('/settings/dismiss-alert', 'DashboardController@dismissAlert');

// Monitoring
\MuseDockPanel\Router::get('/monitor', 'MonitorController@index');
\MuseDockPanel\Router::get('/monitor/api/metrics', 'MonitorController@apiMetrics');
\MuseDockPanel\Router::get('/monitor/api/status', 'MonitorController@apiStatus');
\MuseDockPanel\Router::get('/monitor/api/realtime', 'MonitorController@apiRealtime');
\MuseDockPanel\Router::get('/monitor/api/network-detail', 'MonitorController@apiNetworkDetail');
\MuseDockPanel\Router::get('/monitor/api/disk-detail', 'MonitorController@apiDiskDetail');
\MuseDockPanel\Router::get('/monitor/api/bandwidth', 'MonitorController@apiBandwidth');
\MuseDockPanel\Router::get('/monitor/api/alerts', 'MonitorController@apiAlerts');
\MuseDockPanel\Router::post('/monitor/api/alerts/ack', 'MonitorController@apiAckAlert');
\MuseDockPanel\Router::post('/monitor/api/alerts/clear', 'MonitorController@apiClearAlerts');
\MuseDockPanel\Router::post('/monitor/settings', 'MonitorController@saveSettings');

// Hosting Accounts
\MuseDockPanel\Router::get('/accounts', 'AccountController@index');
\MuseDockPanel\Router::get('/accounts/create', 'AccountController@create');
\MuseDockPanel\Router::get('/accounts/sessions-cleanup', 'AccountController@sessionsCleanupPreview');
\MuseDockPanel\Router::post('/accounts/sessions-cleanup', 'AccountController@sessionsCleanup');
\MuseDockPanel\Router::post('/accounts/store', 'AccountController@store');
\MuseDockPanel\Router::post('/accounts/store-async', 'AccountController@storeAsync');
\MuseDockPanel\Router::get('/accounts/provision-stream', 'AccountController@provisionStream');
\MuseDockPanel\Router::get('/accounts/provision-status', 'AccountController@provisionStatus');
\MuseDockPanel\Router::post('/accounts/bulk-disable-wp-cron', 'AccountController@bulkDisableWpCron');
\MuseDockPanel\Router::get('/accounts/import', 'AccountController@importList');
\MuseDockPanel\Router::post('/accounts/import', 'AccountController@importStore');
\MuseDockPanel\Router::get('/accounts/{id}', 'AccountController@show');
\MuseDockPanel\Router::get('/accounts/{id}/bandwidth', 'AccountController@apiBandwidth');
\MuseDockPanel\Router::get('/accounts/{id}/stats', 'AccountController@stats');
\MuseDockPanel\Router::get('/accounts/{id}/edit', 'AccountController@edit');
\MuseDockPanel\Router::post('/accounts/{id}/update', 'AccountController@update');
\MuseDockPanel\Router::post('/accounts/{id}/delete', 'AccountController@delete');
\MuseDockPanel\Router::post('/accounts/{id}/suspend', 'AccountController@suspend');
\MuseDockPanel\Router::post('/accounts/{id}/activate', 'AccountController@activate');
\MuseDockPanel\Router::post('/accounts/{id}/change-password', 'AccountController@changePassword');
\MuseDockPanel\Router::post('/accounts/{id}/renew-ssl', 'AccountController@renewSsl');
\MuseDockPanel\Router::post('/accounts/{id}/rename-user', 'AccountController@renameUser');
\MuseDockPanel\Router::post('/accounts/{id}/php', 'AccountController@updatePhp');
\MuseDockPanel\Router::post('/accounts/{id}/mail-mode', 'AccountController@updateMailMode');
\MuseDockPanel\Router::post('/accounts/{id}/sensitive-files', 'AccountController@updateSensitiveFiles');
\MuseDockPanel\Router::post('/accounts/{id}/fpm-pool', 'AccountController@updateFpmPool');
\MuseDockPanel\Router::post('/accounts/{id}/hosting-type', 'AccountController@updateHostingType');

// File Manager
\MuseDockPanel\Router::get('/accounts/{id}/files', 'FileManagerController@index');
\MuseDockPanel\Router::get('/accounts/{id}/files/edit', 'FileManagerController@edit');
\MuseDockPanel\Router::post('/accounts/{id}/files/save', 'FileManagerController@save');
\MuseDockPanel\Router::post('/accounts/{id}/files/mkdir', 'FileManagerController@mkdir');
\MuseDockPanel\Router::post('/accounts/{id}/files/delete', 'FileManagerController@delete');
\MuseDockPanel\Router::post('/accounts/{id}/files/rename', 'FileManagerController@rename');
\MuseDockPanel\Router::post('/accounts/{id}/files/chmod', 'FileManagerController@chmod');
\MuseDockPanel\Router::post('/accounts/{id}/files/upload', 'FileManagerController@upload');
\MuseDockPanel\Router::get('/accounts/{id}/files/download', 'FileManagerController@download');
\MuseDockPanel\Router::post('/accounts/{id}/files/write-mode', 'FileManagerController@activateWriteMode');
\MuseDockPanel\Router::get('/accounts/{id}/audit-log', 'FileManagerController@auditLog');
\MuseDockPanel\Router::get('/accounts/{id}/audit-log/export', 'FileManagerController@auditLogExport');

// Global Audit Log
\MuseDockPanel\Router::get('/admin/file-audit-log', 'FileManagerController@globalAuditLog');

// Domain Aliases & Redirects
\MuseDockPanel\Router::post('/accounts/{id}/aliases/add', 'AccountController@addAlias');
\MuseDockPanel\Router::post('/accounts/{id}/aliases/{alias_id}/delete', 'AccountController@removeAlias');
\MuseDockPanel\Router::post('/accounts/{id}/redirects/add', 'AccountController@addRedirect');
\MuseDockPanel\Router::post('/accounts/{id}/redirects/{alias_id}/delete', 'AccountController@removeAlias');

// Subdomains
\MuseDockPanel\Router::get('/accounts/{id}/subdomains/{sub_id}', 'AccountController@showSubdomain');
\MuseDockPanel\Router::get('/accounts/{id}/subdomains/{sub_id}/edit', 'AccountController@editSubdomain');
\MuseDockPanel\Router::post('/accounts/{id}/subdomains/{sub_id}/update', 'AccountController@updateSubdomain');
\MuseDockPanel\Router::post('/accounts/{id}/subdomains/{sub_id}/php', 'AccountController@updateSubdomainPhp');
\MuseDockPanel\Router::post('/accounts/{id}/subdomains/{sub_id}/hosting-type', 'AccountController@updateSubdomainHostingType');
\MuseDockPanel\Router::post('/accounts/{id}/subdomains/{sub_id}/federation-migrate', 'AccountController@federateSubdomain');
\MuseDockPanel\Router::post('/accounts/{id}/subdomains/add', 'AccountController@addSubdomain');
\MuseDockPanel\Router::post('/accounts/{id}/subdomains/adopt', 'AccountController@adoptSubdomain');
\MuseDockPanel\Router::post('/accounts/{id}/subdomains/{sub_id}/toggle-status', 'AccountController@toggleSubdomainStatus');
\MuseDockPanel\Router::post('/accounts/{id}/subdomains/{sub_id}/delete', 'AccountController@removeSubdomain');
\MuseDockPanel\Router::post('/accounts/{id}/toggle-wp-cron', 'AccountController@toggleWpCron');
\MuseDockPanel\Router::post('/accounts/{id}/wp-harden', 'AccountController@wpHarden');
\MuseDockPanel\Router::post('/accounts/{id}/subdomains/{sub_id}/promote', 'AccountController@promoteSubdomain');

// Migration
\MuseDockPanel\Router::get('/accounts/{id}/migrate', 'MigrationController@index');
\MuseDockPanel\Router::post('/accounts/{id}/migrate/url', 'MigrationController@fromUrl');
\MuseDockPanel\Router::post('/accounts/{id}/migrate/ssh', 'MigrationController@fromSsh');
\MuseDockPanel\Router::post('/accounts/{id}/migrate/db', 'MigrationController@migrateDb');
\MuseDockPanel\Router::post('/accounts/{id}/migrate/test-ssh', 'MigrationController@testSsh');
\MuseDockPanel\Router::post('/accounts/{id}/migrate/check-local', 'MigrationController@checkLocal');
\MuseDockPanel\Router::post('/accounts/{id}/migrate/ssh-prepare', 'MigrationController@sshPrepare');
\MuseDockPanel\Router::get('/accounts/{id}/migrate/ssh-stream', 'MigrationController@sshStream');
\MuseDockPanel\Router::get('/accounts/{id}/migrate/ssh-status', 'MigrationController@sshStatus');
\MuseDockPanel\Router::post('/accounts/{id}/migrate/ssh-cancel', 'MigrationController@sshCancel');
\MuseDockPanel\Router::post('/accounts/{id}/migrate/ssh-resume', 'MigrationController@sshResume');
\MuseDockPanel\Router::post('/accounts/{id}/migrate/subdomain', 'MigrationController@migrateSubdomain');

// Federation Migration (master-to-master)
\MuseDockPanel\Router::get('/accounts/{id}/federation-migrate', 'FederationController@migrateForm');
\MuseDockPanel\Router::post('/accounts/{id}/federation-migrate/start', 'FederationController@migrateStart');
\MuseDockPanel\Router::post('/accounts/{id}/federation-migrate/execute', 'FederationController@migrateExecute');
\MuseDockPanel\Router::get('/accounts/{id}/federation-migrate/progress', 'FederationController@migrateProgress');
\MuseDockPanel\Router::post('/accounts/{id}/federation-migrate/pause', 'FederationController@migratePause');
\MuseDockPanel\Router::post('/accounts/{id}/federation-migrate/resume', 'FederationController@migrateResume');
\MuseDockPanel\Router::post('/accounts/{id}/federation-migrate/cancel', 'FederationController@migrateCancel');
\MuseDockPanel\Router::get('/accounts/{id}/federation-migrate/logs', 'FederationController@migrateLogs');

// Federation Clone Actions
\MuseDockPanel\Router::post('/accounts/{id}/federation-clone/update', 'FederationController@cloneUpdate');
\MuseDockPanel\Router::post('/accounts/{id}/federation-clone/reclone', 'FederationController@cloneReclone');
\MuseDockPanel\Router::post('/accounts/{id}/federation-clone/promote', 'FederationController@clonePromote');
\MuseDockPanel\Router::get('/accounts/{id}/federation-clone/status', 'FederationController@cloneStatus');

// Domains
\MuseDockPanel\Router::get('/domains', 'DomainController@index');
\MuseDockPanel\Router::post('/domains/check-dns', 'DomainController@checkDns');
// Manual domain provisioning: independent from the MCP/OAuth routes.
\MuseDockPanel\Router::get('/domains/dns-sync', 'DomainDnsSyncController@index');
\MuseDockPanel\Router::post('/domains/dns-sync/plan', 'DomainDnsSyncController@plan');
\MuseDockPanel\Router::post('/domains/dns-sync/apply', 'DomainDnsSyncController@apply');
\MuseDockPanel\Router::post('/domains/dns-sync/verify', 'DomainDnsSyncController@verify');
\MuseDockPanel\Router::post('/domains/add-redirect', 'DomainController@addRedirect');
\MuseDockPanel\Router::post('/domains/delete-redirect', 'DomainController@deleteRedirect');

// Databases
\MuseDockPanel\Router::get('/databases', 'DatabaseController@index');
\MuseDockPanel\Router::get('/databases/create', 'DatabaseController@create');
\MuseDockPanel\Router::post('/databases/store', 'DatabaseController@store');
\MuseDockPanel\Router::post('/databases/{id}/delete', 'DatabaseController@delete');
\MuseDockPanel\Router::post('/databases/{id}/edit-credentials', 'DatabaseController@editCredentials');
\MuseDockPanel\Router::post('/databases/associate', 'DatabaseController@associate');
\MuseDockPanel\Router::get('/databases/accounts-json', 'DatabaseController@getAccounts');
// Database Backups
\MuseDockPanel\Router::post('/databases/backup', 'DatabaseController@backup');
\MuseDockPanel\Router::post('/databases/backup-all', 'DatabaseController@backupAll');
\MuseDockPanel\Router::post('/databases/backups/bulk-transfer', 'DatabaseController@bulkTransferBackups');
\MuseDockPanel\Router::post('/databases/backups/bulk-delete', 'DatabaseController@bulkDeleteBackups');
\MuseDockPanel\Router::post('/databases/backups/cleanup', 'DatabaseController@cleanupBackups');
\MuseDockPanel\Router::get('/databases/backups/{id}/download', 'DatabaseController@downloadBackup');
\MuseDockPanel\Router::post('/databases/backups/{id}/restore', 'DatabaseController@restoreBackup');
\MuseDockPanel\Router::post('/databases/backups/{id}/delete', 'DatabaseController@deleteBackup');
\MuseDockPanel\Router::post('/databases/backups/{id}/transfer', 'DatabaseController@transferBackup');
\MuseDockPanel\Router::post('/databases/backup-settings', 'DatabaseController@saveBackupSettings');

// Customers
\MuseDockPanel\Router::get('/customers', 'CustomerController@index');
\MuseDockPanel\Router::get('/customers/create', 'CustomerController@create');
\MuseDockPanel\Router::post('/customers/store', 'CustomerController@store');
\MuseDockPanel\Router::get('/customers/merge-peers', 'CustomerController@mergePeersPreview');
\MuseDockPanel\Router::post('/customers/merge-peers', 'CustomerController@mergePeers');
\MuseDockPanel\Router::get('/customers/{id}', 'CustomerController@show');
\MuseDockPanel\Router::post('/customers/{id}/link', 'CustomerController@link');
\MuseDockPanel\Router::post('/customers/{id}/portal-toggle', 'CustomerController@portalToggle');
\MuseDockPanel\Router::get('/customers/{id}/edit', 'CustomerController@edit');
\MuseDockPanel\Router::post('/customers/{id}/update', 'CustomerController@update');
\MuseDockPanel\Router::post('/customers/{id}/delete', 'CustomerController@delete');

// Mail
\MuseDockPanel\Router::get('/mail', 'MailController@index');
\MuseDockPanel\Router::get('/mail/domains/create', 'MailController@domainCreate');
\MuseDockPanel\Router::post('/mail/domains/store', 'MailController@domainStore');
\MuseDockPanel\Router::get('/mail/helo', 'MailController@heloCheck');
\MuseDockPanel\Router::post('/mail/helo', 'MailController@heloSave');
\MuseDockPanel\Router::post('/mail/outbound-relay', 'MailController@outboundRelaySave');
\MuseDockPanel\Router::get('/mail/domains/{id}', 'MailController@domainShow');
\MuseDockPanel\Router::get('/mail/domains/{id}/summary', 'MailController@domainSummary');
\MuseDockPanel\Router::post('/mail/domains/{id}/usage-refresh', 'MailController@domainUsageRefresh');
\MuseDockPanel\Router::post('/mail/domains/{id}/delete', 'MailController@domainDelete');
\MuseDockPanel\Router::post('/mail/domains/{id}/regenerate-dkim', 'MailController@domainRegenerateDkim');
\MuseDockPanel\Router::get('/mail/domains/{id}/accounts/create', 'MailController@accountCreate');
\MuseDockPanel\Router::post('/mail/domains/{id}/accounts/store', 'MailController@accountStore');
\MuseDockPanel\Router::get('/mail/accounts/{account_id}/edit', 'MailController@accountEdit');
\MuseDockPanel\Router::post('/mail/accounts/{account_id}/update', 'MailController@accountUpdate');
\MuseDockPanel\Router::post('/mail/accounts/{account_id}/delete', 'MailController@accountDelete');
\MuseDockPanel\Router::post('/mail/domains/{id}/aliases/store', 'MailController@aliasStore');
\MuseDockPanel\Router::post('/mail/domains/{id}/aliases/{alias_id}/delete', 'MailController@aliasDelete');
\MuseDockPanel\Router::post('/mail/domains/{id}/aliases/{alias_id}/update', 'MailController@aliasUpdate');
\MuseDockPanel\Router::post('/mail/domains/{id}/bulk-delete', 'MailController@bulkDelete');
\MuseDockPanel\Router::get('/mail/nodes/health', 'MailController@nodeHealth');
\MuseDockPanel\Router::post('/mail/repair-local', 'MailController@repairLocal');
\MuseDockPanel\Router::post('/mail/test-send', 'MailController@testSend');
\MuseDockPanel\Router::post('/mail/relay/domains/store', 'MailController@relayDomainStore');
\MuseDockPanel\Router::post('/mail/relay/domains/{id}/refresh', 'MailController@relayDomainRefresh');
\MuseDockPanel\Router::post('/mail/relay/domains/refresh-all', 'MailController@relayDomainsRefreshAll');
\MuseDockPanel\Router::post('/mail/deliverability/check', 'MailController@deliverabilityCheck');
\MuseDockPanel\Router::post('/mail/relay/domains/{id}/delete', 'MailController@relayDomainDelete');
// Send policies (anti-abuse)
\MuseDockPanel\Router::get('/mail/policies', 'MailController@policyStatus');
\MuseDockPanel\Router::post('/mail/policies/toggle', 'MailController@policyToggle');
\MuseDockPanel\Router::post('/mail/policies/default-rate', 'MailController@policyDefaultRate');
\MuseDockPanel\Router::post('/mail/accounts/{account_id}/policy', 'MailController@accountPolicy');
\MuseDockPanel\Router::post('/mail/domains/{id}/policy', 'MailController@domainPolicy');
\MuseDockPanel\Router::post('/mail/relay/users/store', 'MailController@relayUserStore');
\MuseDockPanel\Router::post('/mail/relay/users/{id}/update', 'MailController@relayUserUpdate');
\MuseDockPanel\Router::post('/mail/relay/users/{id}/delete', 'MailController@relayUserDelete');
\MuseDockPanel\Router::post('/mail/relay/queue/flush', 'MailController@relayQueueFlush');
\MuseDockPanel\Router::post('/mail/relay/queue/delete', 'MailController@relayQueueDelete');
\MuseDockPanel\Router::post('/mail/relay/queue/delete-message', 'MailController@relayQueueDeleteMessage');
\MuseDockPanel\Router::post('/mail/relay/log/clear', 'MailController@relayLogClear');
\MuseDockPanel\Router::post('/mail/migrations/preflight', 'MailController@migrationPreflight');
\MuseDockPanel\Router::post('/mail/migrations/relay/execute', 'MailController@migrationRelayExecute');
\MuseDockPanel\Router::post('/mail/webmail/save', 'MailController@webmailSave');
\MuseDockPanel\Router::post('/mail/webmail/install', 'MailController@webmailInstall');
\MuseDockPanel\Router::get('/mail/webmail/status', 'MailController@webmailStatus');
\MuseDockPanel\Router::post('/mail/carddav/install', 'MailController@carddavInstall');
\MuseDockPanel\Router::get('/mail/carddav/status', 'MailController@carddavStatus');
\MuseDockPanel\Router::post('/mail/carddav/prepare-replica', 'MailController@carddavPrepareReplica');
\MuseDockPanel\Router::get('/mail/carddav/replica-status', 'MailController@carddavReplicaStatus');
\MuseDockPanel\Router::post('/mail/resync-node', 'MailController@mailResyncNode');
\MuseDockPanel\Router::post('/mail/carddav/resync-node', 'MailController@carddavResyncNode');
\MuseDockPanel\Router::post('/mail/webmail/aliases/store', 'MailController@webmailAliasStore');
\MuseDockPanel\Router::post('/mail/webmail/aliases/delete', 'MailController@webmailAliasDelete');
\MuseDockPanel\Router::post('/mail/webmail/sieve-enable', 'MailController@webmailEnableSieve');

// Settings
\MuseDockPanel\Router::get('/settings/services', 'SettingsController@services');
\MuseDockPanel\Router::post('/settings/services/action', 'SettingsController@serviceAction');
\MuseDockPanel\Router::get('/settings/crons', 'SettingsController@crons');
\MuseDockPanel\Router::post('/settings/crons/save', 'SettingsController@cronSave');
\MuseDockPanel\Router::post('/settings/crons/update', 'SettingsController@cronUpdate');
\MuseDockPanel\Router::post('/settings/crons/delete', 'SettingsController@cronDelete');
\MuseDockPanel\Router::post('/settings/crons/export', 'SettingsController@cronExport');
\MuseDockPanel\Router::post('/settings/crons/import', 'SettingsController@cronImport');
\MuseDockPanel\Router::get('/settings/caddy', 'SettingsController@caddy');
\MuseDockPanel\Router::post('/settings/caddy/delete-route', 'SettingsController@caddyDeleteRoute');
\MuseDockPanel\Router::post('/settings/caddy/export', 'SettingsController@caddyExport');
\MuseDockPanel\Router::post('/settings/caddy/import', 'SettingsController@caddyImport');
\MuseDockPanel\Router::get('/settings/server', 'SettingsController@server');
\MuseDockPanel\Router::post('/settings/server/save', 'SettingsController@serverSave');
\MuseDockPanel\Router::post('/settings/server/hostname', 'SettingsController@serverHostname');
\MuseDockPanel\Router::post('/settings/server/acme-assist', 'SettingsController@serverAcmeAssist');
\MuseDockPanel\Router::post('/settings/server/dns-provider/install', 'SettingsController@serverInstallDnsProvider');
\MuseDockPanel\Router::get('/settings/dns', 'SettingsController@dns');
\MuseDockPanel\Router::post('/settings/dns/save', 'SettingsController@dnsSave');
\MuseDockPanel\Router::get('/musedock/plugins/caddy-domain-manager/dns-accounts', 'SettingsController@dnsRedirect');
\MuseDockPanel\Router::get('/settings/php', 'SettingsController@php');
\MuseDockPanel\Router::post('/settings/php/ini-save', 'SettingsController@phpIniSave');
\MuseDockPanel\Router::post('/settings/php/opcache-save', 'SettingsController@phpOpcacheSave');
\MuseDockPanel\Router::get('/settings/security', 'SettingsController@security');
\MuseDockPanel\Router::post('/settings/security/save', 'SettingsController@securitySave');
\MuseDockPanel\Router::post('/settings/security/hardening-fix', 'SettingsController@securityHardeningFix');
\MuseDockPanel\Router::post('/settings/security/pg-ssl-enable', 'SettingsController@pgSslEnable');
\MuseDockPanel\Router::post('/settings/security/pg-ssl-disable', 'SettingsController@pgSslDisable');
\MuseDockPanel\Router::get('/settings/ssl', 'SettingsController@ssl');
\MuseDockPanel\Router::get('/settings/fail2ban', 'SettingsController@fail2ban');
\MuseDockPanel\Router::post('/settings/fail2ban/unban', 'SettingsController@fail2banUnban');
\MuseDockPanel\Router::post('/settings/fail2ban/ban', 'SettingsController@fail2banBan');
\MuseDockPanel\Router::post('/settings/fail2ban/whitelist', 'SettingsController@fail2banWhitelist');
\MuseDockPanel\Router::post('/settings/fail2ban/toggle-jail', 'SettingsController@fail2banToggleJail');
\MuseDockPanel\Router::post('/settings/fail2ban/install', 'SettingsController@fail2banInstall');
\MuseDockPanel\Router::post('/settings/fail2ban/setup-jails', 'SettingsController@fail2banSetupJails');
\MuseDockPanel\Router::post('/settings/fail2ban/export', 'SettingsController@fail2banExport');
\MuseDockPanel\Router::post('/settings/fail2ban/import', 'SettingsController@fail2banImport');
\MuseDockPanel\Router::get('/settings/logs', 'SettingsController@logs');
\MuseDockPanel\Router::post('/settings/logs/clear', 'SettingsController@logClear');

// System Health
\MuseDockPanel\Router::get('/settings/health', 'SettingsController@health');
\MuseDockPanel\Router::post('/settings/health/repair-cron', 'SettingsController@healthRepairCron');
\MuseDockPanel\Router::post('/settings/health/fix-timezone', 'SettingsController@healthFixTimezone');
\MuseDockPanel\Router::post('/settings/health/repair-db', 'SettingsController@healthRepairDb');
\MuseDockPanel\Router::post('/settings/health/install-package', 'SettingsController@healthInstallPackage');

// Portal Settings
\MuseDockPanel\Router::get('/settings/portal', 'PortalSettingsController@index');
\MuseDockPanel\Router::post('/settings/portal/save', 'PortalSettingsController@save');
\MuseDockPanel\Router::post('/settings/portal/favicon', 'PortalSettingsController@saveFavicon');
\MuseDockPanel\Router::post('/settings/portal/address', 'PortalSettingsController@saveAddress');
\MuseDockPanel\Router::post('/settings/portal/send-invitation', 'PortalSettingsController@sendInvitation');
\MuseDockPanel\Router::post('/settings/portal/revoke-access', 'PortalSettingsController@revokeAccess');
\MuseDockPanel\Router::post('/settings/portal/activate', 'PortalSettingsController@activate');
\MuseDockPanel\Router::post('/settings/portal/license', 'PortalSettingsController@license');
\MuseDockPanel\Router::get('/settings/portal/install-status', 'PortalSettingsController@installStatus');

// Updates
\MuseDockPanel\Router::get('/settings/updates', 'UpdateController@index');
\MuseDockPanel\Router::post('/settings/updates/check', 'UpdateController@check');
\MuseDockPanel\Router::post('/settings/updates/run', 'UpdateController@run');
\MuseDockPanel\Router::get('/settings/updates/api/status', 'UpdateController@apiStatus');

// Notifications
\MuseDockPanel\Router::get('/settings/mcp', 'McpController@settings');
\MuseDockPanel\Router::get('/settings/mcp/chatgpt/approve', 'ChatGptController@approve');
\MuseDockPanel\Router::post('/settings/mcp/chatgpt/approve', 'ChatGptController@approve');
\MuseDockPanel\Router::post('/settings/mcp/chatgpt/save', 'ChatGptController@save');
\MuseDockPanel\Router::post('/settings/mcp/chatgpt/action', 'ChatGptController@action');
\MuseDockPanel\Router::get('/settings/mcp/direct/approve', 'DirectMcpController@approve');
\MuseDockPanel\Router::post('/settings/mcp/direct/approve', 'DirectMcpController@approve');
\MuseDockPanel\Router::post('/settings/mcp/direct/save', 'DirectMcpController@save');
\MuseDockPanel\Router::get('/settings/alerts', 'AlertsController@index');
\MuseDockPanel\Router::post('/settings/alerts/save', 'AlertsController@save');
\MuseDockPanel\Router::post('/settings/alerts/kill', 'AlertsController@kill');
\MuseDockPanel\Router::get('/settings/witnesses', 'WitnessController@index');
// Bloqueos de Cloudflare (CfGuardController)
\MuseDockPanel\Router::get('/settings/cf-guard', 'CfGuardController@index');
\MuseDockPanel\Router::post('/settings/cf-guard', 'CfGuardController@save');
\MuseDockPanel\Router::post('/settings/cf-guard/probe', 'CfGuardController@createProbe');
\MuseDockPanel\Router::post('/settings/cf-guard/probe/revoke', 'CfGuardController@revokeProbe');
\MuseDockPanel\Router::post('/settings/cf-guard/inventory', 'CfGuardController@inventory');
\MuseDockPanel\Router::post('/settings/cf-guard/clear-log', 'CfGuardController@clearLog');
\MuseDockPanel\Router::post('/settings/cf-guard/original', 'CfGuardController@setOriginal');
\MuseDockPanel\Router::get('/settings/cf-guard/probe.py', 'CfGuardController@downloadProbe');
\MuseDockPanel\Router::get('/settings/witnesses/status', 'WitnessController@status');
\MuseDockPanel\Router::post('/settings/witnesses/script', 'WitnessController@script');
\MuseDockPanel\Router::post('/settings/witnesses/add', 'WitnessController@add');
\MuseDockPanel\Router::post('/settings/witnesses/remove', 'WitnessController@remove');
\MuseDockPanel\Router::get('/docs/witnesses', 'DocsController@witnesses');
\MuseDockPanel\Router::get('/docs/cf-guard', 'DocsController@cfGuard');
\MuseDockPanel\Router::get('/docs/fail2ban-cluster', 'DocsController@fail2banCluster');
\MuseDockPanel\Router::get('/docs/config-mirror', 'DocsController@configMirror');
\MuseDockPanel\Router::get('/docs/dns-guard', 'DocsController@dnsGuard');
\MuseDockPanel\Router::get('/docs/node-guard', 'DocsController@nodeGuard');
\MuseDockPanel\Router::get('/docs/system-mail', 'DocsController@systemMail');
\MuseDockPanel\Router::get('/docs/web-mail', 'DocsController@webMail');
\MuseDockPanel\Router::get('/mail/web-audit', 'WebMailAuditController@index');
\MuseDockPanel\Router::post('/mail/web-audit/smtp', 'WebMailAuditController@smtp');
\MuseDockPanel\Router::get('/mail/web-capture', 'WebMailCaptureController@index');
\MuseDockPanel\Router::get('/mail/web-capture/view', 'WebMailCaptureController@show');
\MuseDockPanel\Router::post('/mail/web-capture/delete', 'WebMailCaptureController@delete');
\MuseDockPanel\Router::post('/mail/web-capture/purge', 'WebMailCaptureController@purge');
\MuseDockPanel\Router::get('/docs/mcp-nodes', 'DocsController@mcpNodes');
\MuseDockPanel\Router::get('/docs/wordpress-security', 'DocsController@wordpressSecurity');
\MuseDockPanel\Router::get('/docs/alerts', 'DocsController@alerts');
\MuseDockPanel\Router::get('/docs/notifications', 'DocsController@notifications');
\MuseDockPanel\Router::post('/settings/mcp/save', 'McpController@save');
\MuseDockPanel\Router::post('/settings/mcp/hosting-create', 'McpController@hostingCreate');
\MuseDockPanel\Router::post('/settings/mcp/token', 'McpController@token');
\MuseDockPanel\Router::post('/settings/mcp/credentials/clear', 'McpController@clearCredentials');
\MuseDockPanel\Router::post('/settings/mcp/password-requests', 'McpController@passwordRequest');
\MuseDockPanel\Router::post('/settings/mcp/change-requests', 'McpController@changeRequests');
\MuseDockPanel\Router::get('/settings/notifications', 'NotificationController@index');
\MuseDockPanel\Router::post('/settings/notifications/save', 'NotificationController@save');
\MuseDockPanel\Router::post('/settings/notifications/test-email', 'NotificationController@testEmail');
\MuseDockPanel\Router::post('/settings/notifications/test-telegram', 'NotificationController@testTelegram');
\MuseDockPanel\Router::post('/settings/notifications/reveal', 'NotificationController@reveal');

// Replication
\MuseDockPanel\Router::get('/settings/replication', 'ReplicationController@index');
\MuseDockPanel\Router::get('/settings/replication/status', 'ReplicationController@status');
\MuseDockPanel\Router::post('/settings/replication/test-connection', 'ReplicationController@testConnection');
// Mode 1: Master (activate + users + IPs)
\MuseDockPanel\Router::post('/settings/replication/activate-master', 'ReplicationController@activateMaster');
\MuseDockPanel\Router::post('/settings/replication/reset-standalone', 'ReplicationController@resetStandalone');
\MuseDockPanel\Router::post('/settings/replication/repl-user/create', 'ReplicationController@createReplUser');
\MuseDockPanel\Router::post('/settings/replication/repl-user/delete', 'ReplicationController@deleteReplUser');
\MuseDockPanel\Router::get('/settings/replication/repl-users', 'ReplicationController@listReplUsers');
\MuseDockPanel\Router::post('/settings/replication/authorized-ip/add', 'ReplicationController@addAuthorizedIp');
\MuseDockPanel\Router::post('/settings/replication/authorized-ip/remove', 'ReplicationController@removeAuthorizedIp');
\MuseDockPanel\Router::get('/settings/replication/authorized-ips', 'ReplicationController@listAuthorizedIps');
// Mode 2: Slave (manual)
\MuseDockPanel\Router::post('/settings/replication/convert-to-slave', 'ReplicationController@convertToSlave');
\MuseDockPanel\Router::post('/settings/replication/test-slave-master', 'ReplicationController@testSlaveMaster');
// Mode 2b: Slave per explicit PostgreSQL cluster (safe path)
\MuseDockPanel\Router::get('/settings/replication/pg-clusters', 'ReplicationController@listPgClusters');
\MuseDockPanel\Router::post('/settings/replication/setup-master-cluster', 'ReplicationController@setupMasterCluster');
\MuseDockPanel\Router::post('/settings/replication/preflight', 'ReplicationController@preflight');
\MuseDockPanel\Router::post('/settings/replication/convert-to-slave-cluster', 'ReplicationController@convertToSlaveCluster');
// Mail replication (Dovecot dsync — real mailbox HA between mail nodes)
\MuseDockPanel\Router::post('/settings/cluster/mail-replication/setup', 'ClusterController@mailReplicationSetup');
\MuseDockPanel\Router::get('/settings/cluster/mail-replication/status', 'ClusterController@mailReplicationStatus');
// Failover safety (read-only preflights; never promote/rebuild by themselves)
\MuseDockPanel\Router::post('/settings/cluster/failover/preflight-promote', 'ClusterController@preflightPromote');
\MuseDockPanel\Router::post('/settings/cluster/failover/plan-rebuild', 'ClusterController@planRebuild');
\MuseDockPanel\Router::post('/settings/cluster/failover/preflight-switchover', 'ClusterController@preflightSwitchover');
// Replication matrix + per-instance CRUD
\MuseDockPanel\Router::get('/settings/replication/matrix', 'ReplicationController@matrix');
\MuseDockPanel\Router::post('/settings/replication/instance/save', 'ReplicationController@saveInstance');
\MuseDockPanel\Router::post('/settings/replication/instance/delete', 'ReplicationController@deleteInstance');
// Mode 3: Auto (cluster)
\MuseDockPanel\Router::post('/settings/replication/auto-configure', 'ReplicationController@autoConfigure');
// Switchover
\MuseDockPanel\Router::post('/settings/replication/promote', 'ReplicationController@promote');
\MuseDockPanel\Router::post('/settings/replication/demote', 'ReplicationController@demote');

// Cluster
\MuseDockPanel\Router::get('/settings/cluster', 'ClusterController@index');
\MuseDockPanel\Router::post('/settings/cluster/add-node', 'ClusterController@addNode');
\MuseDockPanel\Router::post('/settings/cluster/update-node', 'ClusterController@updateNode');
\MuseDockPanel\Router::post('/settings/cluster/remove-node/{id}', 'ClusterController@removeNode');
\MuseDockPanel\Router::post('/settings/cluster/test-node', 'ClusterController@testNode');
\MuseDockPanel\Router::get('/settings/cluster/node-status', 'ClusterController@nodeStatus');
\MuseDockPanel\Router::get('/settings/cluster/caddy-audit', 'ClusterController@caddyAudit');
\MuseDockPanel\Router::post('/settings/cluster/caddy-sync-modules', 'ClusterController@caddySyncModules');
\MuseDockPanel\Router::post('/settings/cluster/caddy-sync-status', 'ClusterController@caddySyncStatus');
\MuseDockPanel\Router::get('/settings/cluster/node-status-quick', 'ClusterController@nodeStatusQuick');
\MuseDockPanel\Router::get('/settings/cluster/ping-node', 'ClusterController@pingNode');
\MuseDockPanel\Router::post('/settings/cluster/process-queue', 'ClusterController@processQueue');
\MuseDockPanel\Router::post('/settings/cluster/promote', 'ClusterController@promoteLocal');
\MuseDockPanel\Router::get('/settings/cluster/role-switch/preflight', 'ClusterController@roleSwitchPreflight');
\MuseDockPanel\Router::get('/settings/cluster/nodes-overview', 'ClusterController@nodesOverview');
\MuseDockPanel\Router::get('/settings/cluster/role-switch/active', 'ClusterController@roleSwitchActive');
\MuseDockPanel\Router::post('/settings/cluster/role-switch/dns-plan', 'ClusterController@roleSwitchDnsPlan');
\MuseDockPanel\Router::post('/settings/cluster/role-switch/start', 'ClusterController@roleSwitchStart');
\MuseDockPanel\Router::get('/settings/cluster/role-switch/status', 'ClusterController@roleSwitchStatus');
\MuseDockPanel\Router::post('/settings/cluster/demote', 'ClusterController@demoteLocal');
\MuseDockPanel\Router::post('/cluster/rejoin', 'ClusterController@rejoinLocal');
\MuseDockPanel\Router::post('/settings/cluster/generate-token', 'ClusterController@generateToken');
\MuseDockPanel\Router::post('/settings/cluster/save-settings', 'ClusterController@saveSettings');
\MuseDockPanel\Router::post('/settings/cluster/save-setting', 'ClusterController@saveSetting');
\MuseDockPanel\Router::post('/settings/cluster/verify-admin-password', 'ClusterController@verifyAdminPassword');
\MuseDockPanel\Router::get('/settings/cluster/config-mirror', 'ClusterController@configMirrorStatus');
\MuseDockPanel\Router::post('/settings/cluster/config-mirror', 'ClusterController@configMirrorSet');
\MuseDockPanel\Router::post('/settings/cluster/clean-queue', 'ClusterController@cleanQueue');
\MuseDockPanel\Router::post('/settings/cluster/retry-queue', 'ClusterController@retryQueue');
\MuseDockPanel\Router::post('/settings/cluster/sync-all-hostings', 'ClusterController@syncAllHostings');
\MuseDockPanel\Router::post('/settings/cluster/filesync-settings', 'ClusterController@saveFileSyncSettings');
\MuseDockPanel\Router::post('/settings/cluster/generate-ssh-key', 'ClusterController@generateSshKey');
\MuseDockPanel\Router::post('/settings/cluster/install-ssh-key', 'ClusterController@installSshKey');
\MuseDockPanel\Router::post('/settings/cluster/test-ssh', 'ClusterController@testSshConnection');
\MuseDockPanel\Router::post('/settings/cluster/sync-files-now', 'ClusterController@syncFilesNow');
\MuseDockPanel\Router::get('/settings/cluster/sync-progress', 'ClusterController@syncProgress');
\MuseDockPanel\Router::post('/settings/cluster/check-dbhost', 'ClusterController@checkDbHost');
\MuseDockPanel\Router::post('/settings/cluster/full-sync', 'ClusterController@fullSync');
\MuseDockPanel\Router::post('/settings/cluster/lsyncd-install', 'ClusterController@lsyncdInstall');
\MuseDockPanel\Router::post('/settings/cluster/lsyncd-start', 'ClusterController@lsyncdStart');
\MuseDockPanel\Router::post('/settings/cluster/lsyncd-stop', 'ClusterController@lsyncdStop');
\MuseDockPanel\Router::post('/settings/cluster/lsyncd-reload', 'ClusterController@lsyncdReload');
\MuseDockPanel\Router::post('/settings/cluster/lsyncd-autofix', 'ClusterController@lsyncdAutofix');
\MuseDockPanel\Router::post('/settings/cluster/lsyncd-retry', 'ClusterController@lsyncdRetry');
\MuseDockPanel\Router::get('/settings/cluster/lsyncd-status', 'ClusterController@lsyncdStatus');
\MuseDockPanel\Router::post('/settings/cluster/node-standby', 'ClusterController@toggleNodeStandby');
\MuseDockPanel\Router::get('/settings/cluster/browse-vhosts', 'ClusterController@browseVhosts');
\MuseDockPanel\Router::post('/settings/cluster/save-exclusions', 'ClusterController@saveExclusions');
\MuseDockPanel\Router::post('/settings/cluster/mute-node-alerts', 'ClusterController@muteNodeAlerts');
\MuseDockPanel\Router::post('/settings/cluster/unmute-node-alerts', 'ClusterController@unmuteNodeAlerts');
\MuseDockPanel\Router::post('/settings/cluster/prepare-mail-replica', 'ClusterController@prepareMailReplica');
\MuseDockPanel\Router::post('/settings/cluster/setup-mail-node', 'ClusterController@setupMailNode');
\MuseDockPanel\Router::post('/settings/cluster/setup-mail-local', 'ClusterController@setupMailLocal');
\MuseDockPanel\Router::get('/settings/cluster/mail-setup-progress', 'ClusterController@mailSetupProgress');
\MuseDockPanel\Router::get('/settings/cluster/mail-setup-progress-local', 'ClusterController@mailSetupProgressLocal');
\MuseDockPanel\Router::post('/settings/cluster/rotate-mail-db-password', 'ClusterController@rotateMailDbPassword');
\MuseDockPanel\Router::post('/settings/cluster/toggle-node-service', 'ClusterController@toggleNodeService');

// Federation
\MuseDockPanel\Router::get('/settings/federation', 'FederationController@index');
\MuseDockPanel\Router::post('/settings/federation/add-peer', 'FederationController@addPeer');
\MuseDockPanel\Router::post('/settings/federation/update-peer', 'FederationController@updatePeer');
\MuseDockPanel\Router::post('/settings/federation/remove-peer/{id}', 'FederationController@removePeer');
\MuseDockPanel\Router::post('/settings/federation/approve-peer/{id}', 'FederationController@approvePeer');
\MuseDockPanel\Router::post('/settings/federation/test-peer', 'FederationController@testPeer');
\MuseDockPanel\Router::post('/settings/federation/exchange-keys', 'FederationController@exchangeKeys');
\MuseDockPanel\Router::post('/settings/federation/generate-pairing-code', 'FederationController@generatePairingCode');
\MuseDockPanel\Router::post('/settings/federation/connect-with-code', 'FederationController@connectWithCode');

// Failover
\MuseDockPanel\Router::post('/settings/failover/save-config', 'FailoverController@saveConfig');
\MuseDockPanel\Router::post('/settings/failover/save-servers', 'FailoverController@saveServers');
\MuseDockPanel\Router::post('/settings/failover/save-cf-accounts', 'FailoverController@saveCfAccounts');
\MuseDockPanel\Router::post('/settings/failover/pull-cf-accounts', 'FailoverController@pullCfAccounts');
\MuseDockPanel\Router::post('/settings/failover/verify-cf-token', 'FailoverController@verifyCfToken');
\MuseDockPanel\Router::get('/settings/failover/check-health', 'FailoverController@checkHealth');
\MuseDockPanel\Router::post('/settings/failover/execute', 'FailoverController@execute');
\MuseDockPanel\Router::get('/settings/failover/caddy-l4-preview', 'FailoverController@caddyL4Preview');
\MuseDockPanel\Router::get('/settings/failover/status', 'FailoverController@status');
\MuseDockPanel\Router::get('/settings/failover/domains-not-cf', 'FailoverController@domainsNotCf');
\MuseDockPanel\Router::post('/settings/failover/install-caddy-l4', 'FailoverController@installCaddyL4');
\MuseDockPanel\Router::get('/settings/failover/caddy-l4-status', 'FailoverController@caddyL4Status');
\MuseDockPanel\Router::get('/settings/failover/test-ifaces', 'FailoverController@testIfaces');
\MuseDockPanel\Router::post('/settings/failover/test-remote-sources', 'FailoverController@testRemoteSources');

// Cloudflare DNS Manager
\MuseDockPanel\Router::get('/settings/cloudflare-dns', 'CloudflareDnsController@index');
\MuseDockPanel\Router::get('/settings/cloudflare-dns/zones', 'CloudflareDnsController@listZones');
\MuseDockPanel\Router::get('/settings/cloudflare-dns/records', 'CloudflareDnsController@listRecords');
\MuseDockPanel\Router::post('/settings/cloudflare-dns/create-record', 'CloudflareDnsController@createRecord');
\MuseDockPanel\Router::post('/settings/cloudflare-dns/update-record', 'CloudflareDnsController@updateRecord');
\MuseDockPanel\Router::post('/settings/cloudflare-dns/delete-record', 'CloudflareDnsController@deleteRecord');
\MuseDockPanel\Router::post('/settings/cloudflare-dns/toggle-proxy', 'CloudflareDnsController@toggleProxy');
\MuseDockPanel\Router::post('/settings/cloudflare-dns/bulk-action', 'CloudflareDnsController@bulkAction');
\MuseDockPanel\Router::post('/settings/cloudflare-dns/guard-save', 'CloudflareDnsController@guardSave');
\MuseDockPanel\Router::get('/settings/cloudflare-dns/guard-check', 'CloudflareDnsController@guardCheck');

// Proxy Routes (permanent SNI proxy via caddy-l4)
\MuseDockPanel\Router::get('/settings/proxy-routes', 'ProxyRouteController@index');
\MuseDockPanel\Router::post('/settings/proxy-routes/save', 'ProxyRouteController@save');
\MuseDockPanel\Router::post('/settings/proxy-routes/delete', 'ProxyRouteController@delete');
\MuseDockPanel\Router::post('/settings/proxy-routes/toggle', 'ProxyRouteController@toggle');
\MuseDockPanel\Router::post('/settings/proxy-routes/test', 'ProxyRouteController@test');
\MuseDockPanel\Router::get('/settings/proxy-routes/preview', 'ProxyRouteController@preview');

// WireGuard
\MuseDockPanel\Router::get('/settings/wireguard', 'WireGuardController@index');
\MuseDockPanel\Router::post('/settings/wireguard/install', 'WireGuardController@install');
\MuseDockPanel\Router::post('/settings/wireguard/start', 'WireGuardController@start');
\MuseDockPanel\Router::post('/settings/wireguard/restart', 'WireGuardController@restart');
\MuseDockPanel\Router::post('/settings/wireguard/add-peer', 'WireGuardController@addPeer');
\MuseDockPanel\Router::post('/settings/wireguard/remove-peer', 'WireGuardController@removePeer');
\MuseDockPanel\Router::post('/settings/wireguard/update-peer', 'WireGuardController@updatePeer');
\MuseDockPanel\Router::post('/settings/wireguard/generate-keys', 'WireGuardController@generateKeys');
\MuseDockPanel\Router::post('/settings/wireguard/generate-config', 'WireGuardController@generateConfig');
\MuseDockPanel\Router::post('/settings/wireguard/ping', 'WireGuardController@pingPeer');
\MuseDockPanel\Router::get('/settings/wireguard/status', 'WireGuardController@status');

// Firewall
\MuseDockPanel\Router::get('/settings/firewall', 'FirewallController@index');
\MuseDockPanel\Router::post('/settings/firewall/add-rule', 'FirewallController@addRule');
\MuseDockPanel\Router::post('/settings/firewall/delete-rule', 'FirewallController@deleteRule');
\MuseDockPanel\Router::post('/settings/firewall/edit-rule', 'FirewallController@editRule');
\MuseDockPanel\Router::post('/settings/firewall/enable', 'FirewallController@enableFirewall');
\MuseDockPanel\Router::post('/settings/firewall/disable', 'FirewallController@disableFirewall');
\MuseDockPanel\Router::post('/settings/firewall/emergency', 'FirewallController@emergencyAllow');
\MuseDockPanel\Router::post('/settings/firewall/save', 'FirewallController@saveRules');
\MuseDockPanel\Router::post('/settings/firewall/toggle-ipv6-interface', 'FirewallController@toggleIpv6Interface');
\MuseDockPanel\Router::post('/settings/firewall/fix-ipv6-lockdown', 'FirewallController@fixIpv6Lockdown');
\MuseDockPanel\Router::post('/settings/firewall/lockdown-temporary', 'FirewallController@startTemporaryLockdown');
\MuseDockPanel\Router::post('/settings/firewall/lockdown-stop', 'FirewallController@stopTemporaryLockdown');
\MuseDockPanel\Router::post('/settings/firewall/toggle-change-watch', 'FirewallController@toggleChangeWatch');
\MuseDockPanel\Router::post('/settings/firewall/presets/save', 'FirewallController@savePreset');
\MuseDockPanel\Router::post('/settings/firewall/presets/delete', 'FirewallController@deletePreset');
\MuseDockPanel\Router::post('/settings/firewall/presets/apply', 'FirewallController@applyPreset');
\MuseDockPanel\Router::post('/settings/firewall/snapshots/save', 'FirewallController@saveFullSnapshot');
\MuseDockPanel\Router::post('/settings/firewall/snapshots/delete', 'FirewallController@deleteFullSnapshot');
\MuseDockPanel\Router::post('/settings/firewall/snapshots/apply', 'FirewallController@applyFullSnapshot');
\MuseDockPanel\Router::post('/settings/firewall/export', 'FirewallController@exportConfig');
\MuseDockPanel\Router::post('/settings/firewall/import', 'FirewallController@importConfig');
\MuseDockPanel\Router::get('/settings/firewall/suggest', 'FirewallController@suggestRules');

// Backups
\MuseDockPanel\Router::get('/backups', 'BackupController@index');
\MuseDockPanel\Router::get('/backups/create', 'BackupController@create');
\MuseDockPanel\Router::post('/backups/store', 'BackupController@store');
\MuseDockPanel\Router::get('/backups/status', 'BackupController@status');
\MuseDockPanel\Router::post('/backups/status/clear', 'BackupController@statusClear');
\MuseDockPanel\Router::get('/backups/download', 'BackupController@download');
\MuseDockPanel\Router::get('/backups/{id}/restore', 'BackupController@restore');
\MuseDockPanel\Router::post('/backups/{id}/restore', 'BackupController@restoreExecute');
\MuseDockPanel\Router::post('/backups/{id}/delete', 'BackupController@delete');
\MuseDockPanel\Router::post('/backups/{id}/notes', 'BackupController@updateNotes');
\MuseDockPanel\Router::post('/backups/auto-backup-settings', 'BackupController@saveAutoBackupSettings');
// Remote Backups (static routes before {id} wildcard)
\MuseDockPanel\Router::get('/backups/transfer/status', 'BackupController@transferStatus');
\MuseDockPanel\Router::post('/backups/transfer/clear', 'BackupController@transferClear');
\MuseDockPanel\Router::get('/backups/remote', 'BackupController@listRemoteBackups');
\MuseDockPanel\Router::post('/backups/remote/fetch', 'BackupController@fetchFromNode');
\MuseDockPanel\Router::post('/backups/remote/delete', 'BackupController@deleteRemoteBackup');
\MuseDockPanel\Router::post('/backups/{id}/transfer', 'BackupController@transferToNode');

// Changelog
\MuseDockPanel\Router::get('/changelog', 'ChangelogController@index');

// Docs
\MuseDockPanel\Router::get('/docs', 'DocsController@index');
\MuseDockPanel\Router::get('/docs/settings-sections', 'DocsController@settingsSections');
\MuseDockPanel\Router::get('/docs/mail-sections', 'DocsController@mailSections');
\MuseDockPanel\Router::get('/docs/mail/{slug}', 'DocsController@mailGuide');
\MuseDockPanel\Router::get('/docs/bugs-sections', 'DocsController@bugSections');
\MuseDockPanel\Router::get('/docs/bugs/{slug}', 'DocsController@bugGuide');
\MuseDockPanel\Router::get('/docs/settings/cluster', 'DocsController@clusterBasics');
\MuseDockPanel\Router::get('/docs/settings/federation', 'DocsController@federationBasics');
\MuseDockPanel\Router::post('/docs/settings/{slug}/shortcut-toggle', 'DocsController@settingsGuideShortcutToggle');
\MuseDockPanel\Router::get('/docs/settings/{slug}', 'DocsController@settingsGuide');
\MuseDockPanel\Router::get('/docs/cluster-basics', 'DocsController@clusterBasics');
\MuseDockPanel\Router::get('/docs/failover-modes', 'DocsController@failoverModes');
\MuseDockPanel\Router::get('/docs/role-switch', 'DocsController@roleSwitch');
\MuseDockPanel\Router::get('/docs/mail-modes', 'DocsController@mailModes');
\MuseDockPanel\Router::get('/docs/postgresql-mirror-master-slave', 'DocsController@postgresqlMirrorMasterSlave');
\MuseDockPanel\Router::get('/docs/install-recovery', 'DocsController@installRecovery');
\MuseDockPanel\Router::get('/docs/default-backups', 'DocsController@defaultBackups');
\MuseDockPanel\Router::get('/docs/security-operations', 'DocsController@securityOperations');
\MuseDockPanel\Router::get('/docs/firewall-operations', 'DocsController@firewallOperations');
\MuseDockPanel\Router::get('/docs/panel-tls-dns01', 'DocsController@panelTlsDns01');
\MuseDockPanel\Router::get('/docs/sync-archivos-lsyncd', 'DocsController@syncArchivosLsyncd');
\MuseDockPanel\Router::get('/docs/profile-mfa', 'DocsController@profileMfa');

// Profile
\MuseDockPanel\Router::get('/profile', 'ProfileController@index');
\MuseDockPanel\Router::post('/profile/username', 'ProfileController@updateUsername');
\MuseDockPanel\Router::post('/profile/email', 'ProfileController@updateEmail');
\MuseDockPanel\Router::post('/profile/password', 'ProfileController@updatePassword');
\MuseDockPanel\Router::post('/profile/mfa/start', 'ProfileController@mfaStart');
\MuseDockPanel\Router::post('/profile/mfa/enable', 'ProfileController@mfaEnable');
\MuseDockPanel\Router::post('/profile/mfa/disable', 'ProfileController@mfaDisable');

// System Users
\MuseDockPanel\Router::get('/system-users', 'SystemUserController@index');
\MuseDockPanel\Router::get('/system-users/:uid', 'SystemUserController@show');

// Activity Log
\MuseDockPanel\Router::get('/logs', 'LogController@index');
\MuseDockPanel\Router::post('/logs/clear', 'LogController@clear');
\MuseDockPanel\Router::post('/logs/clear-all', 'LogController@clearAll');

// Dispatch
\MuseDockPanel\Router::dispatch();
