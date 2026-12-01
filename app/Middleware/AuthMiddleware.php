<?php
namespace MuseDockPanel\Middleware;

use MuseDockPanel\Auth;
use MuseDockPanel\Flash;
use MuseDockPanel\Router;
use MuseDockPanel\View;

class AuthMiddleware
{
    private static array $publicPaths = ['/login', '/login/submit', '/login/mfa', '/login/mfa/verify', '/portal'];
    /**
     * Auditoría 2026-11-30: antes pasaba sin sesión cualquier /api/*. Ahora solo las rutas que se
     * autentican por sí mismas (ApiAuthMiddleware o token propio en el controlador); el resto
     * de /api/* exige sesión como cualquier página. Al registrar una API nueva sin sesión, añadirla aquí.
     */
    private static array $selfAuthApiExact = [
        '/api/health',          // ApiAuthMiddleware (Bearer de nodo)
        '/api/domains',         // ApiAuthMiddleware (Bearer de nodo)
        '/api/pair/request',    // ClusterPairController: ventana de emparejamiento + código
        '/api/mcp',             // McpController: Bearer propio
        '/api/mcp/chatgpt',     // ChatGptController: túnel local con OAuth propio
        '/api/ingress/domains', // IngressController: clave propia
    ];
    private static array $selfAuthApiPrefixes = [
        '/api/cluster/',        // ApiAuthMiddleware (Bearer de nodo)
        '/api/federation/',     // ApiAuthMiddleware (Bearer de peer)
        '/api/cf-guard/',       // CfGuardController: token de sonda
        '/api/internal/',       // MailController::internalSmtpConfig: solo local + Bearer
        '/api/chatgpt/',        // ChatGptController: OAuth propio
    ];

    public static function handle(): bool
    {
        $uri = strtok($_SERVER['REQUEST_URI'], '?');
        $uri = rtrim($uri, '/') ?: '/';

        // Allow static assets: solo si es un fichero real de public/ (antes bastaba con que la
        // ruta acabase en .css/.png... y /mail/domains/1.png se servía sin iniciar sesión).
        if (preg_match('/\.(css|js|png|jpg|svg|ico|woff2?)$/', $uri) && self::isPublicFile($uri)) {
            return true;
        }

        // Allow public paths
        if (in_array($uri, self::$publicPaths)) {
            return true;
        }

        // APIs que se autentican por sí mismas (ApiAuthMiddleware o el propio controlador)
        if (in_array($uri, self::$selfAuthApiExact, true)) {
            return true;
        }
        foreach (self::$selfAuthApiPrefixes as $prefix) {
            if (str_starts_with($uri, $prefix)) {
                return true;
            }
        }
        $isApi = str_starts_with($uri, '/api/');

        // Check auth
        if (!Auth::check()) {
            $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
            $wantJson = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
            $isFetch = !empty($_SERVER['HTTP_SEC_FETCH_MODE']) && $_SERVER['HTTP_SEC_FETCH_MODE'] !== 'navigate';
            if ($isAjax || $wantJson || $isFetch || $isApi) {
                header('Content-Type: application/json', true, 401);
                echo json_encode(['ok' => false, 'error' => 'Sesión expirada. Recarga la página.']);
                exit;
            }
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
                // Tras entrar, volver aquí (p. ej. el enlace de un correo de aviso).
                $_SESSION['_intended'] = substr((string)$_SERVER['REQUEST_URI'], 0, 500);
            }
            Router::redirect('/login');
            return false;
        }

        // CSRF validation on all POST requests (except login)
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!View::verifyCsrf()) {
                // If AJAX/fetch request, return JSON error instead of redirect
                $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
                $wantJson = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
                $isFetch = !empty($_SERVER['HTTP_SEC_FETCH_MODE']) && $_SERVER['HTTP_SEC_FETCH_MODE'] !== 'navigate';
                if ($isAjax || $wantJson || $isFetch) {
                    header('Content-Type: application/json', true, 403);
                    echo json_encode(['ok' => false, 'error' => 'Token CSRF inválido. Recarga la página e intenta de nuevo.']);
                    exit;
                }
                Flash::set('error', 'Token CSRF invalido. Recarga la pagina e intenta de nuevo.');
                $referer = (string)($_SERVER['HTTP_REFERER'] ?? '/');
                // Only allow same-origin referer redirects
                // Auditoría 2026-11-30: parse_url de «https://x//evil.com» da «//evil.com»;
                // Router::redirect() ya rechaza «//» y «/\», aquí se valida también.
                $refererPath = (string)(parse_url($referer, PHP_URL_PATH) ?: '/');
                Router::redirect(Router::isSafeLocalPath($refererPath) ? $refererPath : '/');
                return false;
            }
        }

        return true;
    }

    private static function isPublicFile(string $uri): bool
    {
        $publicDir = realpath(dirname(__DIR__, 2) . '/public');
        $file = $publicDir !== false ? realpath($publicDir . $uri) : false;
        return $file !== false
            && is_file($file)
            && str_starts_with($file, $publicDir . '/')
            && !str_ends_with($file, '.php');
    }
}
