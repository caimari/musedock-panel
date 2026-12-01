<?php
namespace MuseDockPanel\Controllers;

use MuseDockPanel\Services\ClusterPairingService;

/**
 * POST /api/pair/request — endpoint PÚBLICO (sin token) por el que un servidor pide
 * unirse a este cluster. Solo existe mientras el master tiene abierta la ventana de
 * emparejamiento (fuera de ella responde 404), limita solicitudes por IP y no da
 * acceso a nada por sí mismo: unirse exige además que alguien con acceso de
 * escritura al master apruebe el código. Ver ClusterPairingService.
 */
class ClusterPairController
{
    public function request(): void
    {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        $raw = (string)file_get_contents('php://input', false, null, 0, 8192);
        $in = json_decode($raw, true);
        // Auditoría 2026-11-30: la IP que ve el admin es la de la conexión (ClientIp: solo cree
        // las cabeceras del proxy si vienen de Caddy con PANEL_PROXY_SECRET). Si las cabeceras
        // declaran otra IP se muestran las dos, marcadas, para no aprobar un nodo engañado.
        $realIp = \MuseDockPanel\Security\ClientIp::resolve();
        $declaredIp = '';
        foreach ([$_SERVER['HTTP_X_REAL_IP'] ?? '', explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))[0]] as $cand) {
            if (filter_var(trim((string)$cand), FILTER_VALIDATE_IP)) {
                $declaredIp = trim((string)$cand);
                break;
            }
        }
        $fromIp = $realIp !== '' ? $realIp : (string)($_SERVER['REMOTE_ADDR'] ?? '');
        if ($declaredIp !== '' && $declaredIp !== $fromIp) {
            $fromIp .= " (declarada {$declaredIp} — NO COINCIDE)";
        }
        [$code, $body] = ClusterPairingService::handleIncomingRequest(is_array($in) ? $in : [], $fromIp);
        http_response_code($code);
        echo json_encode($body);
    }
}
