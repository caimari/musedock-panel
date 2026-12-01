<?php
namespace MuseDockPanel\Security;

/**
 * IP real del cliente y esquema (https) detrás de Caddy.
 *
 * Auditoría 2026-11-30: antes cualquier proceso local que llamase a :8445 podía fingir IP
 * con X-Forwarded-For (saltaba el límite de login, el aviso de login anómalo y envenenaba
 * el log de fail2ban). Con PANEL_PROXY_SECRET en .env, las cabeceras del proxy solo se
 * creen si la petición trae «X-MuseDock-Proxy: <secreto>» (lo añade Caddy). Sin la variable
 * se mantiene el comportamiento anterior (nodos aún sin configurar).
 */
class ClientIp
{
    private const LOCAL = ['127.0.0.1', '::1'];

    /** ¿Se puede confiar en X-Real-Ip / X-Forwarded-For / X-Forwarded-Proto de esta petición? */
    public static function trustsProxyHeaders(?array $server = null): bool
    {
        $server ??= $_SERVER;
        if (!in_array($server['REMOTE_ADDR'] ?? '', self::LOCAL, true)) {
            return false;
        }
        $secret = self::proxySecret();
        if ($secret === '') {
            return true; // Compatibilidad: sin secreto configurado, como antes.
        }
        $sent = (string)($server['HTTP_X_MUSEDOCK_PROXY'] ?? '');
        return $sent !== '' && hash_equals($secret, $sent);
    }

    public static function resolve(?array $server = null): string
    {
        $server ??= $_SERVER;
        $remoteAddr = (string)($server['REMOTE_ADDR'] ?? '');

        if (self::trustsProxyHeaders($server)) {
            // Caddy sobrescribe X-Real-Ip con {remote_host}: es lo más fiable.
            $realIp = trim((string)($server['HTTP_X_REAL_IP'] ?? ''));
            if (filter_var($realIp, FILTER_VALIDATE_IP)) {
                return $realIp;
            }
            // Si no, el ÚLTIMO salto de XFF (el que añade Caddy); el primero lo puede poner el cliente.
            $fromXff = self::lastValidForwardedIp((string)($server['HTTP_X_FORWARDED_FOR'] ?? ''));
            if ($fromXff !== '') {
                return $fromXff;
            }
        }

        return filter_var($remoteAddr, FILTER_VALIDATE_IP) ? $remoteAddr : '';
    }

    /** HTTPS directo o X-Forwarded-Proto=https de un proxy de confianza. */
    public static function isHttps(?array $server = null): bool
    {
        $server ??= $_SERVER;
        if (!empty($server['HTTPS']) && $server['HTTPS'] !== 'off') {
            return true;
        }
        return self::trustsProxyHeaders($server)
            && strtolower((string)($server['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }

    private static function proxySecret(): string
    {
        $v = class_exists(\MuseDockPanel\Env::class) ? \MuseDockPanel\Env::get('PANEL_PROXY_SECRET', '') : '';
        return trim((string)$v);
    }

    private static function lastValidForwardedIp(string $header): string
    {
        if ($header === '') {
            return '';
        }
        // Solo el último elemento: si no es válido no se retrocede a los que pone el cliente.
        $parts = explode(',', $header);
        $candidate = trim((string)end($parts));
        return filter_var($candidate, FILTER_VALIDATE_IP) ? $candidate : '';
    }
}
