<?php
namespace MuseDockPanel;

use MuseDockPanel\Security\ClientIp;

class Auth
{
    /** Hash bcrypt de una contraseña aleatoria desechada (solo para igualar tiempos). */
    private const DUMMY_HASH = '$2y$10$.NFucMCVlMqGwqBjWJrbC.uBv6zPYXOaX6tfoBjrsv6icYnjfGe3a';

    /**
     * Auditoría 2026-11-30: sello de credenciales. Se guarda en la sesión al entrar y se compara
     * en cada petición: al cambiar la contraseña, las demás sesiones (incluidas las de «Mantener
     * la sesión iniciada») dejan de valer.
     */
    public static function credentialStamp(string $passwordHash): string
    {
        return hash('sha256', 'musedock-panel-session|' . $passwordHash);
    }

    /** Tras cambiar la contraseña propia: nuevo id de sesión y sello actualizado (esta sesión sigue). */
    public static function refreshCredentialStamp(string $passwordHash): void
    {
        session_regenerate_id(true);
        $_SESSION['_cred_stamp'] = self::credentialStamp($passwordHash);
        $_SESSION['_user_checked'] = time();
        // Mantener la cookie persistente si la sesión era de «Mantener la sesión iniciada».
        $until = (int)($_SESSION['_remember_until'] ?? 0);
        if ($until > time()) {
            $p = session_get_cookie_params();
            setcookie(session_name(), session_id(), [
                'expires' => $until, 'path' => $p['path'] ?: '/', 'domain' => $p['domain'],
                'secure' => $p['secure'], 'httponly' => true, 'samesite' => $p['samesite'] ?: 'Lax',
            ]);
        }
    }

    public static function findActiveUser(string $username): ?array
    {
        $username = trim($username);
        if ($username === '') {
            return null;
        }

        return Database::fetchOne(
            "SELECT * FROM panel_admins WHERE username = :username AND is_active = true",
            ['username' => $username]
        );
    }

    public static function verifyCredentials(string $username, string $password): ?array
    {
        $user = self::findActiveUser($username);
        if (!$user) {
            // Auditoría 2026-11-30: verificación ficticia para que un usuario inexistente
            // tarde lo mismo que uno real (no se puede enumerar por tiempo de respuesta).
            password_verify($password, self::DUMMY_HASH);
            return null;
        }

        if (!password_verify($password, (string)$user['password_hash'])) {
            return null;
        }

        return $user;
    }

    /** Días que dura "Mantener la sesión iniciada" (Ajustes → Seguridad). 0 = sin caducidad (5 años). */
    public static function rememberDays(): int
    {
        $d = (int)Settings::get('session_remember_days', '30');
        return $d <= 0 ? 1825 : min(1825, $d);
    }

    /**
     * $remember: la sesión dura rememberDays() aunque se cierre el navegador y no caduca
     * por inactividad. Sin marcar: cookie de navegador y caducidad por inactividad.
     */
    public static function loginUser(array $user, bool $remember = false): void
    {
        // Update last login
        Database::update('panel_admins', [
            'last_login_at' => date('Y-m-d H:i:s'),
            'last_login_ip' => ClientIp::resolve(),
        ], 'id = :id', ['id' => $user['id']]);

        // Regenerate session ID to prevent session fixation
        session_regenerate_id(true);

        $_SESSION['panel_user'] = [
            'id' => $user['id'],
            'username' => $user['username'],
            'role' => $user['role'],
        ];
        $_SESSION['_cred_stamp'] = self::credentialStamp((string)($user['password_hash'] ?? ''));
        $_SESSION['_user_checked'] = time();
        unset($_SESSION['_remember_until']);
        if ($remember) {
            $until = time() + self::rememberDays() * 86400;
            $_SESSION['_remember_until'] = $until;
            $p = session_get_cookie_params();
            setcookie(session_name(), session_id(), [
                'expires' => $until, 'path' => $p['path'] ?: '/', 'domain' => $p['domain'],
                'secure' => $p['secure'], 'httponly' => true, 'samesite' => $p['samesite'] ?: 'Lax',
            ]);
        }
    }

    /** Tras entrar, volver a la página que se pidió (p. ej. el enlace de un correo de aviso). */
    public static function intendedUrl(): string
    {
        $u = (string)($_SESSION['_intended'] ?? '');
        unset($_SESSION['_intended']);
        return preg_match('#^/(?!/)[^\s]*$#', $u) && !str_starts_with($u, '/login') ? $u : '/';
    }

    public static function attempt(string $username, string $password): bool
    {
        $user = self::verifyCredentials($username, $password);
        if (!$user) {
            return false;
        }

        self::loginUser($user);
        return true;
    }

    public static function check(): bool
    {
        if (!isset($_SESSION['panel_user'])) {
            return false;
        }

        // En cada petición (una consulta por clave primaria) se comprueba que el admin sigue
        // activo, se refresca su rol y se compara el sello de credenciales: un admin desactivado,
        // degradado o con la contraseña cambiada pierde el acceso sin esperar a que caduque.
        // Resultado memorizado por petición: check() se llama varias veces.
        static $checkedThisRequest = null;
        if ($checkedThisRequest !== null) {
            return $checkedThisRequest;
        }
        try {
            $row = Database::fetchOne(
                "SELECT role, password_hash FROM panel_admins WHERE id = :id AND is_active = true",
                ['id' => $_SESSION['panel_user']['id'] ?? 0]
            );
            if (!$row) {
                unset($_SESSION['panel_user'], $_SESSION['_user_checked'], $_SESSION['_cred_stamp']);
                return $checkedThisRequest = false;
            }
            $stamp = self::credentialStamp((string)($row['password_hash'] ?? ''));
            $own = (string)($_SESSION['_cred_stamp'] ?? '');
            if ($own === '') {
                // Sesiones abiertas antes de este cambio: se adoptan con el sello actual.
                $_SESSION['_cred_stamp'] = $stamp;
            } elseif (!hash_equals($stamp, $own)) {
                // Contraseña cambiada en otra sesión: esta queda cerrada.
                $_SESSION = [];
                session_regenerate_id(true);
                return $checkedThisRequest = false;
            }
            $_SESSION['panel_user']['role'] = $row['role'];
            $_SESSION['_user_checked'] = time();
        } catch (\Throwable) {
            // Sin base de datos no se cierra la sesión (evita quedarse fuera del panel).
        }

        return $checkedThisRequest = true;
    }

    public static function user(): ?array
    {
        return $_SESSION['panel_user'] ?? null;
    }

    public static function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 3600, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
    }

    public static function requireAuth(): void
    {
        if (!self::check()) {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && !str_starts_with((string)($_SERVER['REQUEST_URI'] ?? '/'), '/api/')) {
                $_SESSION['_intended'] = substr((string)($_SERVER['REQUEST_URI'] ?? '/'), 0, 500);
            }
            Router::redirect('/login');
        }
    }
}
