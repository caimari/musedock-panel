<?php
namespace MuseDockPanel\Controllers;

use MuseDockPanel\Env;
use MuseDockPanel\Services\LicenseService;
use MuseDockPanel\View;

/**
 * Stub controller for when the portal module is not installed.
 * Shows "Portal no activado" page or redirects to portal if active.
 */
class PortalStubController
{
    public function index(): void
    {
        $portalInstalled = file_exists('/opt/musedock-portal/bootstrap.php');
        $portalLicensed = $portalInstalled && LicenseService::hasFeature(LicenseService::FEATURE_PORTAL);

        if ($portalLicensed) {
            $portalPort = (int)Env::get('PORTAL_PORT', '8446');
            if ($portalPort < 1 || $portalPort > 65535) {
                $portalPort = 8446;
            }
            $hostWithoutPort = self::trustedHost();
            header("Location: https://{$hostWithoutPort}:{$portalPort}/");
            exit;
        }

        include PANEL_ROOT . '/resources/views/portal-stub.php';
    }

    /**
     * Auditoría 2026-11-30: la cabecera Host la pone el cliente (ruta pública: redirección abierta).
     * Se usa el nombre configurado del portal; si no hay, el Host solo vale si es uno de los
     * nombres del panel o una IP literal; si no, el nombre del panel o del servidor.
     */
    private static function trustedHost(): string
    {
        $portalHost = \MuseDockPanel\Services\PortalService::hostname();
        if ($portalHost !== '' && \MuseDockPanel\Services\PortalService::validHostname($portalHost)) {
            return $portalHost;
        }

        $panelHost = \MuseDockPanel\Services\PortalService::normalizeHostname((string)\MuseDockPanel\Settings::get('panel_hostname', ''));
        $serverHost = strtolower((string)(gethostname() ?: ''));
        $requested = strtolower((string)preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
        $requestedBare = trim($requested, '[]');

        $known = array_filter([$panelHost, $serverHost, 'localhost']);
        if ($requested !== '' && (in_array($requested, $known, true) || filter_var($requestedBare, FILTER_VALIDATE_IP))) {
            return filter_var($requestedBare, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? '[' . $requestedBare . ']' : $requested;
        }

        return $panelHost !== '' ? $panelHost : ($serverHost !== '' ? $serverHost : 'localhost');
    }
}
