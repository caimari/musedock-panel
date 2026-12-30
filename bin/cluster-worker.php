#!/usr/bin/env php
<?php
/**
 * MuseDock Panel — Cluster Worker
 *
 * Runs as cron every minute. Performs:
 * 1. Process pending queue items
 * 2. Send heartbeat to all nodes
 * 3. Check for unreachable nodes and send alerts
 * 4. Log results
 *
 * Usage:
 *   php bin/cluster-worker.php
 *   (or via cron: * * * * * /usr/bin/php /opt/musedock-panel/bin/cluster-worker.php >> /opt/musedock-panel/storage/logs/cluster-worker.log 2>&1)
 */

define('PANEL_ROOT', dirname(__DIR__));
define('MUSEDOCK_QUEUE_WORKER', true);   // lo que el cron encola no lanza un procesado inmediato aparte
define('PANEL_VERSION', '1.0.4');

// Autoloader
spl_autoload_register(function ($class) {
    $prefix = 'MuseDockPanel\\';
    if (strncmp($prefix, $class, strlen($prefix)) !== 0) return;
    $file = PANEL_ROOT . '/app/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (file_exists($file)) require $file;
});

// Load .env and config
\MuseDockPanel\Env::load(PANEL_ROOT . '/.env');
$config = require PANEL_ROOT . '/config/panel.php';

// Lock file to prevent overlapping runs
$lockFile = PANEL_ROOT . '/storage/cluster-worker.lock';
$lockFp = fopen($lockFile, 'c');
if (!flock($lockFp, LOCK_EX | LOCK_NB)) {
    // Another instance is running
    fclose($lockFp);
    exit(0);
}

// Write PID
ftruncate($lockFp, 0);
fwrite($lockFp, (string)getmypid());

$startTime = microtime(true);
$logLines = [];

function logMsg(string $msg): void
{
    global $logLines;
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $msg;
    $logLines[] = $line;
}

function panelAccessUrl(string $path = '/'): string
{
    $panelPort = (int)\MuseDockPanel\Env::get('PANEL_PORT', 8444);
    if ($panelPort <= 0) {
        $panelPort = 8444;
    }

    $host = trim((string)\MuseDockPanel\Settings::get('panel_hostname', ''));
    if ($host === '') {
        $host = trim((string)\MuseDockPanel\Settings::get('server_ip', ''));
    }
    if ($host === '') {
        $host = trim((string)shell_exec("hostname -I 2>/dev/null | awk '{print \$1}'"));
    }
    if ($host === '') {
        $host = '127.0.0.1';
    }

    $path = '/' . ltrim($path, '/');
    return "https://{$host}:{$panelPort}{$path}";
}

function pushMonitorAlert(string $type, string $message, float $value = 0.0, ?string $details = null, int $cooldownSeconds = 900): void
{
    try {
        $host = gethostname() ?: 'localhost';
        $cooldownSeconds = max(60, min(86400, $cooldownSeconds));
        $recent = \MuseDockPanel\Database::fetchOne(
            "SELECT id FROM monitor_alerts
             WHERE host = :host
               AND type = :type
               AND ts > NOW() - (CAST(:cooldown_seconds AS integer) * INTERVAL '1 second')",
            [
                'host' => $host,
                'type' => $type,
                'cooldown_seconds' => $cooldownSeconds,
            ]
        );
        if ($recent) {
            return;
        }

        \MuseDockPanel\Database::insert('monitor_alerts', [
            'host' => $host,
            'type' => $type,
            'message' => $message,
            'value' => $value,
            'details' => $details,
        ]);
    } catch (\Throwable $e) {
        logMsg("  Monitor alert insert error ({$type}): " . $e->getMessage());
    }
}

try {
    // Verify database connectivity
    \MuseDockPanel\Database::connect();
} catch (\Throwable $e) {
    logMsg("ERROR: Database connection failed: " . $e->getMessage());
    goto cleanup;
}

use MuseDockPanel\Services\ClusterService;
use MuseDockPanel\Services\FileSyncService;
use MuseDockPanel\Services\LogService;
use MuseDockPanel\Settings;

// ─── Step 0: ¿Soy un master caducado? ─────────────────────────
// Si este nodo vuelve (caída, reinicio del proveedor) creyéndose master y otro
// nodo se promovió mientras tanto, se aísla antes de seguir empujando cambios.
if (Settings::get('cluster_role', 'standalone') === 'master') {
    try {
        $stale = \MuseDockPanel\Services\FailoverSafetyService::checkStaleMaster();
        if (!empty($stale['stale']) && empty($stale['skipped'])) {
            logMsg('*** MASTER CADUCADO: ' . ($stale['reason'] ?? '') . ' — aislado (BD de datos en solo lectura, hooks demote) ***');
        }
    } catch (\Throwable $e) {
        logMsg('Stale-master check error: ' . $e->getMessage());
    }
}

// ─── Step 0-rejoin: reincorporación pendiente de un master apartado ──
// Si al apartarse no pudo reincorporarse solo como copia, se reintenta cada 5 min (por si el motivo desaparece) y se recuerda
// por correo cada 6 h; el Dashboard muestra el aviso con el botón «Reincorporar como copia».
try {
    $rj = \MuseDockPanel\Services\FailoverSafetyService::rejoinPending();
    if ($rj !== null && Settings::get('cluster_role', '') === 'slave') {
        \MuseDockPanel\Services\FailoverSafetyService::clearRejoinPending();
    } elseif ($rj !== null && Settings::get('cluster_fenced', '0') === '1') {
        $running = (int)Settings::get('cluster_rejoin_running_at', '0');
        $busy = $running > 0 && time() - $running < 3600;
        if (!$busy && \MuseDockPanel\Services\FailoverSafetyService::rejoinRetryDue($rj, time())) {
            $rj['last_try'] = time();
            Settings::set(\MuseDockPanel\Services\FailoverSafetyService::REJOIN_KEY, json_encode($rj, JSON_UNESCAPED_UNICODE));
            $try = \MuseDockPanel\Services\FailoverSafetyService::autoRejoinAsSlave((string)$rj['host']);
            if (!empty($try['done'])) {
                \MuseDockPanel\Services\FailoverSafetyService::clearRejoinPending();
                logMsg('Reincorporación automática hecha: este servidor es copia de ' . $rj['name']);
                \MuseDockPanel\Services\NotificationService::send('Failover: este servidor ya es espejo del nuevo master',
                    "Se ha reincorporado solo como copia de {$rj['name']} ({$rj['host']}) en un reintento.", 'failover');
            } else {
                $rj['reason'] = (string)($try['reason'] ?? $rj['reason']);
                if (\MuseDockPanel\Services\FailoverSafetyService::rejoinReminderDue($rj, time())) {
                    $rj['last_mail'] = time();
                    [$subject, $body] = \MuseDockPanel\Services\FailoverSafetyService::rejoinEmail((string)$rj['name'], (string)$rj['host'], $rj['reason'], true);
                    \MuseDockPanel\Services\NotificationService::send($subject, $body);
                }
                Settings::set(\MuseDockPanel\Services\FailoverSafetyService::REJOIN_KEY, json_encode($rj, JSON_UNESCAPED_UNICODE));
            }
        }
    }
} catch (\Throwable $e) {
    logMsg('Reincorporación pendiente error: ' . $e->getMessage());
}

// ─── Step 0-digest: avisos de nodo agrupados (un correo por incidente) ──
// Envía juntos los avisos apuntados cuando el más antiguo cumple la ventana (Ajustes: alerts_digest_seconds).
try {
    $sentDigest = \MuseDockPanel\Services\NotificationDigestService::flush();
    if ($sentDigest > 0) {
        logMsg("Avisos agrupados enviados: {$sentDigest}");
    }
} catch (\Throwable $e) {
    logMsg('Avisos agrupados error: ' . $e->getMessage());
}

// ─── Step 0-sysmail: correo del sistema (cron, root) entregado en el propio servidor ──
// Solo en modo auto (ajuste mail_system_local_mode) y como mucho cada hora; con copia de main.cf y marcha atrás.
try {
    $sm = \MuseDockPanel\Services\SystemMailService::periodic();
    if ($sm !== '') {
        logMsg($sm);
    }
} catch (\Throwable $e) {
    logMsg('Correo del sistema error: ' . $e->getMessage());
}

// ─── Step 0-webmail: programa de captura del correo de las webs, instalado donde lo usen los pools ──
try {
    $wm = \MuseDockPanel\Services\MailCaptureService::periodic();
    if ($wm !== '') {
        logMsg($wm);
    }
} catch (\Throwable $e) {
    logMsg('Captura de correo de webs error: ' . $e->getMessage());
}

// ─── Step 0a: Vigilancia del nodo tras relevos (ClusterGuardService) ──
// Nace del relevo del 2026-10-18: un slave vigilándose a sí mismo, Dovecot fallido horas sin
// aviso, PostgreSQL sin arrancar, lsyncd sin instalar en el nodo que pasó a mandar.
// Todo idempotente; nada de esto borra datos. Cada pieza falla por separado.
foreach ([
    'IP del master' => static fn() => \MuseDockPanel\Services\ClusterGuardService::ensureMasterIpNotSelf(),
    'Orden de arranque' => static fn() => \MuseDockPanel\Services\ClusterGuardService::ensureWireguardOrdering(),
    'Solo-lectura de arranque' => static fn() => \MuseDockPanel\Services\ClusterGuardService::ensureFencedConfConsistent(),
    'Dueños de ficheros' => static fn() => \MuseDockPanel\Services\WebPermissionService::periodic(),
    'Dueños al momento' => static fn() => \MuseDockPanel\Services\WebPermissionService::instantFix(),
    'Mapa de copias de correo' => static fn() => \MuseDockPanel\Services\MailPolicyService::ensureCopyMapIfNeeded(),
    'DKIM contra el DNS' => static function () { $n = \MuseDockPanel\Services\MailService::refreshDkimDnsStatus(); return $n > 0 ? "comprobadas {$n} claves DKIM contra el DNS" : ''; },
    'Claves DKIM públicas' => static function () { $n = \MuseDockPanel\Services\MailService::repairMissingDkimPublic(); return $n > 0 ? "rellenadas {$n} claves públicas DKIM que faltaban" : ''; },
    'Bloqueos Cloudflare' => static fn() => \MuseDockPanel\Services\FailoverService::pullCfGuardFromPeers(),
    'Servicios' => static fn() => implode(' | ', \MuseDockPanel\Services\ClusterGuardService::ensureServices()),
    'lsyncd' => static fn() => \MuseDockPanel\Services\FileSyncService::ensureLsyncdInstalled(),
    'Cola de inotify' => static fn() => \MuseDockPanel\Services\FileSyncService::ensureInotifyLimits(),
    'Copia de ficheros' => static fn() => \MuseDockPanel\Services\ClusterService::ensureFileSyncTowardSlaves(),
    'Salud de las bases de datos' => static fn() => \MuseDockPanel\Services\PanelDbHealthService::periodic(),
] as $guardName => $guardFn) {
    try {
        $gm = $guardFn();
        if ($gm !== '') {
            logMsg("Guardián · {$guardName}: {$gm}");
        }
    } catch (\Throwable $e) {
        logMsg("Guardián · {$guardName} error: " . $e->getMessage());
    }
}
// Qué le falta a este nodo para tomar el mando de verdad (cada 30 min; avisa una vez por cosa nueva)
// Tras actualizar el panel, el resultado guardado es de la versión anterior (puede mostrar un aviso ya corregido): se repite enseguida.
$hrStored = json_decode((string)Settings::get('ha_readiness_last', 'null'), true);
$hrStale = ($hrStored['version'] ?? '') !== \MuseDockPanel\Services\UpdateService::currentVersion();
if (time() - (int)Settings::get('ha_readiness_run_at', '0') >= 1800 || $hrStale) {
    Settings::set('ha_readiness_run_at', (string)time());
    try {
        $hr = \MuseDockPanel\Services\ClusterGuardService::checkAndNotify();
        $hw = count(array_filter($hr['issues'], static fn($i) => $i['severity'] === 'warn'));
        if ($hw > 0) {
            logMsg("Guardián · Preparación para el mando: {$hw} punto(s) por resolver");
        }
    } catch (\Throwable $e) {
        logMsg('Guardián · Preparación error: ' . $e->getMessage());
    }
}

// ─── Step 0b: Copia de la configuración del sistema del master (en un slave) ──
// Cada 5 min, si está activada (MCP config_mirror): supervisor, cron, Caddyfile y
// pools de PHP del master, adaptados al papel de reserva y verificados.
if (Settings::get('cluster_role', 'standalone') === 'slave' && Settings::get('cluster_config_mirror', '0') === '1'
    && time() - (int)Settings::get('cluster_config_mirror_run_at', '0') >= 300) {
    Settings::set('cluster_config_mirror_run_at', (string)time());
    try {
        $mirror = \MuseDockPanel\Services\ConfigMirrorService::run(true);
        $changed = array_filter($mirror['actions'] ?? [], static fn($a) => !in_array($a['result'], ['igual', 'omitido'], true));
        logMsg('Config mirror: ' . count($changed) . ' cambios, ' . count($mirror['issues'] ?? []) . ' avisos');
    } catch (\Throwable $e) {
        logMsg('Config mirror error: ' . $e->getMessage());
    }
}

// ─── Step 0c: Auditoría del firewall (cada 15 min, en cualquier rol) ──
// Para el aviso del dashboard si algo sensible queda expuesto a internet.
$fwStored = json_decode((string)Settings::get('firewall_audit_last', 'null'), true);
$fwStale = is_array($fwStored) && ($fwStored['version'] ?? '') !== \MuseDockPanel\Services\UpdateService::currentVersion();
if (time() - (int)Settings::get('firewall_audit_run_at', '0') >= 900 || $fwStale) {
    Settings::set('firewall_audit_run_at', (string)time());
    try {
        $fwAudit = \MuseDockPanel\Services\FirewallAuditService::refreshStored();
        if (!empty($fwAudit['ok']) && ($fwAudit['critical'] ?? 0) > 0) {
            logMsg('Firewall: ' . $fwAudit['summary']);
        }
    } catch (\Throwable $e) {
        logMsg('Firewall audit error: ' . $e->getMessage());
    }
}

// ─── Step 0d: Salud de las réplicas (cada 5 min, en cualquier rol) ──
// Slot perdido o a punto, réplica de PG sin recibir, MariaDB parada, Redis
// desenganchado: se avisa (y se avisa de nuevo cuando se arregla).
if (time() - (int)Settings::get('replication_health_run_at', '0') >= 300) {
    Settings::set('replication_health_run_at', (string)time());
    try {
        $rh = \MuseDockPanel\Services\ReplicationHealthService::checkAndNotify();
        if (!empty($rh['issues'])) {
            logMsg('Réplica: ' . count($rh['issues']) . ' problema(s): ' . implode(' | ', $rh['issues']));
        }
        // Configuración de la réplica de buzones (orden de carga, sin usuarios del sistema).
        foreach (\MuseDockPanel\Services\MailReplicationService::ensureHealthyConfig() as $fix) {
            logMsg('Correo: ' . $fix);
        }
        // Réplica rota con el principal sano (p. ej. el principal volvió con un disco más
        // antiguo que esta réplica): rehacerla sola, sin borrar nada (aparte, en segundo plano).
        $ar = \MuseDockPanel\Services\ReplicationAutoRepairService::launch();
        if ($ar !== '') {
            logMsg('Réplica: ' . $ar);
        }
    } catch (\Throwable $e) {
        logMsg('Replication health error: ' . $e->getMessage());
    }
}

// ─── Step 0h: Rutas de Caddy que deberían estar y faltan (cada 5 min) ────
// Redirecciones sueltas de la base de datos y la ruta de CardDAV: se perdían en
// recargas o cambios de rol (en el relevo del 2026-10-03 faltaban en Filemon).
if (time() - (int)Settings::get('route_guard_run_at', '0') >= 300) {
    Settings::set('route_guard_run_at', (string)time());
    try {
        $made = \MuseDockPanel\Services\DomainAliasService::ensureStandaloneRedirectRoutes();
        if ($made) {
            logMsg('Redirecciones restauradas en Caddy: ' . implode(', ', $made));
        }
        if (\MuseDockPanel\Services\CardDavService::isInstalled()) {
            $davHost = \MuseDockPanel\Services\CardDavService::host();
            $ch = curl_init('http://localhost:2019/id/' . \MuseDockPanel\Services\CardDavService::routeIdForHost($davHost));
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);
            curl_exec($ch);
            $davCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($davCode === 404) {
                $dr = \MuseDockPanel\Services\CardDavService::ensureCaddyRoute($davHost, (string)Settings::get('carddav_php_version', '8.3') ?: '8.3');
                logMsg('Ruta CardDAV restaurada: ' . (!empty($dr['ok']) ? 'OK' : ($dr['error'] ?? '?')));
            }
        }
    } catch (\Throwable $e) {
        logMsg('Route guard error: ' . $e->getMessage());
    }
}

// ─── Step 0p: Portal de clientes (cada 5 min, si está instalado) ─────────────
// Encendido (servicio + ruta de Caddy con su nombre propio) solo en el que manda y
// apagado en las copias; repone la ruta tras una recarga de Caddy. En una copia,
// además, trae del master sus clientes y a quién pertenece cada hosting.
if (\MuseDockPanel\Services\PortalService::installed()
    && time() - (int)Settings::get('portal_guard_run_at', '0') >= 300) {
    Settings::set('portal_guard_run_at', (string)time());
    try {
        foreach (\MuseDockPanel\Services\PortalService::apply() as $line) {
            logMsg($line);
        }
        if (Settings::get('cluster_role', 'standalone') === 'slave') {
            $ps = \MuseDockPanel\Services\PortalService::pullFromMaster();
            if (empty($ps['ok'])) {
                logMsg('Portal: clientes del master no copiados: ' . ($ps['error'] ?? implode('; ', $ps['issues'] ?? [])));
            }
        }
    } catch (\Throwable $e) {
        logMsg('Portal guard error: ' . $e->getMessage());
    }
}

// ─── Step 0j2: ¿Se ha quedado sin conexión el sitio entero de algún nodo? ────────
// Antes de los demás avisos: si la copia y todo su sitio (oficina) están sin Internet y el
// que manda está fuera, las webs siguen: un aviso informativo y el resto en silencio.
try {
    foreach (\MuseDockPanel\Services\SiteOutageService::evaluate(ClusterService::getUnreachableNodes(2)) as $line) {
        logMsg('Sitio: ' . $line);
    }
} catch (\Throwable $e) {
    logMsg('Site outage check error: ' . $e->getMessage());
}

// ─── Step 0j5: Uso de los buzones (correos, sin leer, espacio), cada 30 min ──────────
// Las páginas leen lo guardado y no preguntan a Dovecot en cada carga.
if (Settings::get('mail_enabled', '0') === '1' && time() - (int)Settings::get('mail_usage_refreshed_at', '0') >= 1800) {
    Settings::set('mail_usage_refreshed_at', (string)time());
    try {
        $mu = \MuseDockPanel\Services\MailService::refreshUsage();
        if ($mu > 0) {
            logMsg("Correo: uso de {$mu} buzones actualizado");
        }
    } catch (\Throwable $e) {
        logMsg('Uso de buzones error: ' . $e->getMessage());
    }
}

// ─── Step 0j4: Jaulas de correo de fail2ban al día (p. ej. las de ataques lentos) ───
try {
    $fs = \MuseDockPanel\Services\Fail2banReportService::syncPanelConfig();
    if ($fs !== '') {
        logMsg('Seguridad: ' . $fs);
    }
    $mj = \MuseDockPanel\Services\MailPolicyService::ensureFail2banCurrent();
    if ($mj !== '') {
        logMsg('Seguridad: ' . $mj);
    }
} catch (\Throwable $e) {
    logMsg('Jaulas de correo error: ' . $e->getMessage());
}

// ─── Step 0j3: Informe de seguridad (fail2ban), cada N días por la noche ──────────
try {
    $f2r = \MuseDockPanel\Services\Fail2banReportService::maybeSend();
    if ($f2r !== '') {
        logMsg('Seguridad: ' . $f2r);
    }
} catch (\Throwable $e) {
    logMsg('Informe de seguridad error: ' . $e->getMessage());
}

// ─── Step 0k: ¿Responden los testigos externos? (cada 5 min) ──────────────────
// Uno caído no afecta (decide el otro); los dos caídos tampoco bloquean (se decide con la
// vista de este nodo), pero se pierde la protección contra cortes de red: se avisa.
if (\MuseDockPanel\Services\WitnessService::all() && time() - (int)Settings::get('witness_check_at', '0') >= 300) {
    Settings::set('witness_check_at', (string)time());
    try {
        $wState = json_decode((string)Settings::get('witness_health', '{}'), true) ?: [];
        foreach (\MuseDockPanel\Services\WitnessService::all() as $w) {
            $a = \MuseDockPanel\Services\WitnessService::query($w);
            $n = (string)$w['name'];
            $s = $wState[$n] ?? ['down_since' => 0, 'alerted' => false];
            if (!empty($a['ok'])) {
                if (!empty($s['alerted'])) {
                    \MuseDockPanel\Services\NotificationService::send("Testigo {$n}: responde de nuevo", "El testigo {$n} ({$w['url']}) vuelve a responder.", 'witness');
                }
                $s = ['down_since' => 0, 'alerted' => false];
            } else {
                $s['down_since'] = $s['down_since'] ?: time();
                if (empty($s['alerted']) && time() - $s['down_since'] >= 600) {
                    $others = count(\MuseDockPanel\Services\WitnessService::all()) - 1;
                    \MuseDockPanel\Services\NotificationService::send("Testigo {$n}: no responde",
                        "El testigo {$n} ({$w['url']}) no responde desde hace 10 min: " . ($a['error'] ?? '?') . ".\n"
                        . ($others > 0 ? 'Los relevos siguen protegidos por el otro testigo.' : 'Sin testigos, los relevos se deciden solo con la vista de este nodo.'), 'witness');
                    $s['alerted'] = true;
                    logMsg("Testigo {$n} no responde desde hace 10 min");
                }
            }
            $wState[$n] = $s;
        }
        Settings::set('witness_health', json_encode($wState));
    } catch (\Throwable $e) {
        logMsg('Witness health error: ' . $e->getMessage());
    }
}

// ─── Step 0l: Blindar WordPress (cada 30 min, en todos los nodos) ──────────────
// Reglas de Caddy de cada WordPress al día (nivel nuevo, Jetpack instalado o quitado…),
// lista de baneos de fail2ban en Caddy y, en el master, código de los "strict" cerrado
// otra vez si caducó el desbloqueo o alguien lo abrió. Marca local: cada nodo lo suyo.
// Un solo sentido de copia: el master envía, el slave solo recibe (lsyncd parado en el slave)
try {
    $fsRole = \MuseDockPanel\Services\FileSyncService::ensureLsyncdForRole();
    if ($fsRole['action'] !== 'none') {
        logMsg('Copia de ficheros según rol: ' . $fsRole['detail']);
    }
} catch (\Throwable $e) {
    logMsg('Copia según rol error: ' . $e->getMessage());
}
$wpMark = '/var/lib/musedock/wp-harden-ensure.at';
if (Settings::get('cluster_fenced', '0') !== '1' && time() - (int)@filemtime($wpMark) >= 1800) {
    @mkdir(dirname($wpMark), 0755, true);
    @touch($wpMark);
    try {
        // Registro de accesos de los hostings (tráfico web del monitor, ancho de banda por
        // hosting y fail2ban de WordPress): a un nodo que recibió las webs por sincronización
        // o relevo le faltaba.
        $al = \MuseDockPanel\Services\SystemService::ensureHostingAccessLogAll();
        if (!empty($al['added']) || ($al['logger'] ?? '') === 'creado' || empty($al['ok'])) {
            logMsg('Registro de accesos de hostings: ' . json_encode($al, JSON_UNESCAPED_UNICODE));
        }
        $wp = \MuseDockPanel\Services\WordPressHardenService::ensureAll();
        if ($wp['fixed'] || $wp['locked']) {
            logMsg('Blindar WordPress: reglas al día en ' . implode(', ', $wp['fixed']) . ($wp['locked'] ? '; código cerrado otra vez en ' . implode(', ', $wp['locked']) : ''));
        }
    } catch (\Throwable $e) {
        logMsg('Blindar WordPress error: ' . $e->getMessage());
    }
    // Nombre de envío de Postfix (smtp_helo_name) de este servidor: que siga el guardado.
    try {
        if (!empty(\MuseDockPanel\Services\MailHeloService::ensure()['changed'])) {
            logMsg('Postfix: nombre de envío aplicado (' . (\MuseDockPanel\Services\MailHeloService::name() ?: 'por defecto') . ')');
        }
    } catch (\Throwable $e) {
        logMsg('Nombre de envío error: ' . $e->getMessage());
    }
    // Nodos con el nombre de reserva del cambio de rol: ponerles su nombre de máquina.
    try {
        foreach (\MuseDockPanel\Services\ClusterService::renameFallbackNodes() as $rn) {
            logMsg("Nodo renombrado: {$rn}");
        }
    } catch (\Throwable $e) {
        logMsg('Renombrar nodos error: ' . $e->getMessage());
    }
    // En el principal: recuperar clientes nacidos en otro nodo (p. ej. el principal anterior
    // tras un cambio de rol). Solo añade; nunca cambia ni borra.
    try {
        $mg = \MuseDockPanel\Services\PortalService::mergeFromPeers(true);
        if (!empty($mg['customers']) || !empty($mg['links'])) {
            logMsg('Clientes recuperados de otros nodos: ' . implode(', ', $mg['customers']) . ' | hostings: ' . implode(', ', $mg['links']));
        }
    } catch (\Throwable $e) {
        logMsg('Recuperar clientes error: ' . $e->getMessage());
    }
    // Licencia del portal a punto de caducar o caducada: aviso al administrador (una vez por etapa).
    try {
        \MuseDockPanel\Services\LicenseService::autoRenewPortal();
        \MuseDockPanel\Services\LicenseService::checkExpiryAndAlert();
    } catch (\Throwable $e) {
        logMsg('Aviso de licencia error: ' . $e->getMessage());
    }
    // En el master: ¿hay apps nuevas en /opt o /srv que no llegarían al servidor de relevo?
    try {
        $unsynced = \MuseDockPanel\Services\FileSyncService::checkUnsyncedAndAlert();
        if ($unsynced) {
            logMsg('Carpetas sin copia al relevo: ' . implode(', ', array_keys($unsynced)));
        }
    } catch (\Throwable $e) {
        logMsg('Carpetas sin copia error: ' . $e->getMessage());
    }
    // En el master: ¿algún usuario de hosting tiene otro UID en un nodo? (lsyncd reenviaría todo sin parar)
    try {
        $uidDiff = \MuseDockPanel\Services\ClusterDriftService::checkUidsAndAlert();
        if ($uidDiff) {
            logMsg('UID distintos entre servidores: ' . implode(' | ', $uidDiff));
        }
    } catch (\Throwable $e) {
        logMsg('UID entre servidores error: ' . $e->getMessage());
    }
}

// ─── Sesiones de PHP caducadas de los hostings (cada noche, en todos los nodos) ──
// La limpieza de PHP no vacía las carpetas sessions/ de los hostings: se acumulaban
// cientos de miles de ficheros. Solo sess_* sin usar en más de N h (24 por defecto).
$sessMark = '/var/lib/musedock/session-cleanup.day';
if (\MuseDockPanel\Services\SessionCleanupService::enabled() && (int)date('G') === 4 && @file_get_contents($sessMark) !== date('Y-m-d')) {
    @mkdir(dirname($sessMark), 0755, true);
    @file_put_contents($sessMark, date('Y-m-d'));
    try {
        $sc = \MuseDockPanel\Services\SessionCleanupService::run(true);
        logMsg("Sesiones caducadas borradas: {$sc['files']} ficheros, " . round($sc['bytes'] / 1048576) . ' MB');
    } catch (\Throwable $e) {
        logMsg('Limpieza de sesiones error: ' . $e->getMessage());
    }
}

// ─── Relay privado de reserva ───────────────────────────────────────────────
// Cada minuto: en un nodo con relay de reserva, en marcha solo si manda y tiene la IP
// flotante. Cada 5 min, en el que manda con relay: dominios y usuarios a los nodos de reserva.
try {
    $rl0 = \MuseDockPanel\Services\MailService::ensureRelayStandbyListen();
    if ($rl0 !== '') {
        logMsg('Relay de reserva: ' . $rl0);
    }
    $rs = \MuseDockPanel\Services\MailService::ensureRelayStandbyState();
    if ($rs !== '') {
        logMsg('Relay de reserva: ' . $rs);
    }
    $px = \MuseDockPanel\Services\MailService::ensureProxiedSmtpListener();
    if ($px !== '') {
        logMsg('Correo: ' . $px);
    }
    $aq = \MuseDockPanel\Services\MailService::ensureAliasQuery();
    if ($aq !== '') {
        logMsg('Correo: ' . $aq);
    }
    $sv = \MuseDockPanel\Services\MailService::ensureSieveConfig();
    if ($sv !== '') {
        logMsg('Correo: ' . $sv);
    }
    $sl = \MuseDockPanel\Services\MailPolicyService::ensureSenderLoginCf();
    if ($sl !== '') {
        logMsg('Correo: ' . $sl);
    }
    $or = \MuseDockPanel\Services\MailOutboundRelayService::ensure();
    if (!empty($or['changed']) || !empty($or['error'])) {
        logMsg('Relé de salida: ' . ($or['message'] ?? $or['error'] ?? ''));
    }
    $pc = \MuseDockPanel\Services\MailService::ensureProxiedClientListeners();
    if ($pc !== '') {
        logMsg('Correo: ' . $pc);
    }
    $rl = \MuseDockPanel\Services\MailService::ensureRelayLocalSubmission();
    if ($rl !== '') {
        logMsg('Relay privado: ' . $rl);
    }
    if (time() - (int)Settings::get('mail_relay_standby_sync_at', '0') >= 300) {
        Settings::set('mail_relay_standby_sync_at', (string)time());
        foreach (\MuseDockPanel\Services\MailService::syncRelayStandbyNodes() as $node => $res) {
            logMsg("Relay de reserva → {$node}: {$res}");
        }
    }
} catch (\Throwable $e) {
    logMsg('Relay de reserva error: ' . $e->getMessage());
}

// ─── Step 0i0: Hilos de Claude Code y Codex hacia las réplicas (cada 5 min, si está activado) ──
try {
    \MuseDockPanel\Services\AiThreadsSyncService::kick();
} catch (\Throwable $e) {
    logMsg('Copia de hilos error: ' . $e->getMessage());
}

// ─── Step 0i1: En un slave, rutas de las webs del CMS al día (cada hora) ──────
// El CMS solo repara sus rutas en el master: la réplica se quedaba con dominios y redirecciones
// antiguos que salían a la luz al tomar el mando. Solo lee la base de datos (sirve la réplica).
$cmsRepair = '/var/www/vhosts/musedock.com/httpdocs/cli/repair-caddy-routes.php';
if (Settings::get('cluster_role', '') === 'slave' && Settings::get('cluster_fenced', '0') !== '1' && is_file($cmsRepair)
    && time() - (int)Settings::get('cms_routes_check_at', '0') >= 3600) {
    Settings::set('cms_routes_check_at', (string)time());
    $phpBin = is_executable('/usr/bin/php8.3') ? '/usr/bin/php8.3' : PHP_BINARY;
    $o = (string)shell_exec('timeout 60 ' . escapeshellarg($phpBin) . ' ' . escapeshellarg($cmsRepair) . ' 2>&1');
    if (preg_match_all('/^\s*\[(?:MISS|VIEJA|SOBRA|ROUTES)\].*$/mu', $o, $m)) {
        logMsg('Rutas del CMS en la réplica: ' . implode(' | ', array_map('trim', array_slice($m[0], 0, 12))));
    }
}

// ─── Step 0i2: Rutas de hostings perdidas en Caddy (cada 10 min) ──────────────
// Un "caddy reload" desde el Caddyfile o un arranque sin --resume borra las rutas que el
// panel puso por la API; la web se queda sin servir hasta que alguien las rehace.
if (Settings::get('cluster_fenced', '0') !== '1'
    && time() - (int)Settings::get('caddy_routes_check_at', '0') >= 600) {
    Settings::set('caddy_routes_check_at', (string)time());
    try {
        foreach (\MuseDockPanel\Services\DomainAliasService::ensureRuntimeRoutes() as $d => $res) {
            logMsg("Caddy: {$d}: {$res}");
        }
        $pki = \MuseDockPanel\Services\SystemService::ensureCaddySkipInstallTrust();
        if ($pki !== '') {
            logMsg('Caddy: ' . $pki);
        }
    } catch (\Throwable $e) {
        logMsg('Caddy rutas de hostings error: ' . $e->getMessage());
    }
}

// ─── Step 0i3: Certificados de Caddy al relevo (cada 6 h, solo si cambian) ─────
// Al tomar el mando, el relevo los encuentra ya en su Caddy y no hay minutos de error
// de certificado esperando a que el DNS apunte a él.
if (Settings::get('cluster_role', '') === 'master' && Settings::get('cluster_fenced', '0') !== '1'
    && time() - (int)Settings::get('caddy_certs_sync_at', '0') >= 21600) {
    Settings::set('caddy_certs_sync_at', (string)time());
    try {
        foreach (\MuseDockPanel\Services\CaddyCertSyncService::syncToNodes() as $node => $res) {
            logMsg("Certificados de Caddy → {$node}: {$res}");
        }
    } catch (\Throwable $e) {
        logMsg('Certificados de Caddy error: ' . $e->getMessage());
    }
}

// ─── Step 0j: El master reenvía su configuración de relevo cada 30 min ────────
// Si una copia estuvo caída cuando cambió (p. ej. tras un relevo), el envío pudo agotar
// sus reintentos; así ninguna se queda con papeles viejos (principal/relevo, modo, titular).
if (Settings::get('cluster_role', '') === 'master' && Settings::get('cluster_fenced', '0') !== '1'
    && time() - (int)Settings::get('failover_config_repush_at', '0') >= 1800) {
    Settings::set('failover_config_repush_at', (string)time());
    try {
        \MuseDockPanel\Services\FailoverService::pushConfigToSlaves();
    } catch (\Throwable $e) {
        logMsg('Failover config repush error: ' . $e->getMessage());
    }
}

// ─── Step 0i: Vigilante de entrada (normal ↔ alternativa) de otros servidores ───
try {
    if (\MuseDockPanel\Services\IngressWatchService::config()['servers']) {
        $iw = \MuseDockPanel\Services\IngressWatchService::run();
        foreach ((array)($iw['log'] ?? []) as $l) {
            if (str_contains($l, '→') || str_contains($l, 'MAL')) {
                logMsg('Entrada: ' . $l);
            }
        }
    }
} catch (\Throwable $e) {
    logMsg('Ingress watch error: ' . $e->getMessage());
}

// ─── Step 0g: Entrada alternativa por proxy (8443 + PROXY protocol) ─────
// Una recarga de Caddy desde el Caddyfile la quita: se vuelve a poner.
try {
    $ing = \MuseDockPanel\Services\IngressService::ensure();
    if (!empty($ing['changed'])) {
        logMsg('Entrada por proxy restaurada: ' . implode(', ', $ing['changed']) . (empty($ing['ok']) ? ' (errores: ' . implode('; ', $ing['errors'] ?? []) . ')' : ''));
    }
} catch (\Throwable $e) {
    logMsg('Ingress error: ' . $e->getMessage());
}

// Restore only an explicitly activated direct MCP route; never touch firewall rules.
// Si falla, se dice el motivo y no se repite cada minuto (tras un relevo salía 28 veces seguidas
// sin explicar nada); en un nodo apartado, con el Caddy principal parado a propósito, no se avisa.
try {
    \MuseDockPanel\DirectMcp\CaddyRoute::maintain();
    Settings::set('mcp_route_last_error', '');
} catch (\Throwable $mcpRouteErr) {
    $why = $mcpRouteErr->getMessage() !== '' ? $mcpRouteErr->getMessage() : 'sin detalle';
    $apartado = is_file(\MuseDockPanel\Services\FailoverSafetyService::FENCE_FLAG);
    if (!$apartado && ($why !== Settings::get('mcp_route_last_error', '') || time() - (int)Settings::get('mcp_route_error_at', '0') >= 1800)) {
        Settings::set('mcp_route_last_error', $why);
        Settings::set('mcp_route_error_at', (string)time());
        logMsg('MCP directo: no se pudo mantener la ruta protegida: ' . $why);
    }
}

// ─── Step 0f: Aviso en las terminales si este servidor es copia ─────────
try {
    \MuseDockPanel\Services\ClusterService::refreshRoleBanner();
} catch (\Throwable $e) {
    logMsg('Role banner error: ' . $e->getMessage());
}

// ─── Step 0e: Apuntar que cada réplica de PostgreSQL está recibiendo ─────
// Si el master se cae de verdad, la réplica deja de recibir y la promoción solo puede
// saber si estaba al día por esto: "recibía hace menos de X minutos". Sin ello se
// bloqueaba siempre (miraba segundos desde la última transacción).
try {
    $panelPortW = (int)\MuseDockPanel\Env::int('DB_PORT', 5432);
    foreach (\MuseDockPanel\Services\PgClusterService::listClusters() as $c) {
        if ($c['cluster'] === 'panel' || (int)$c['port'] === $panelPortW) {
            continue;
        }
        $st = \MuseDockPanel\Services\ReplicationService::getPgSlaveStatusForCluster($c);
        if ($st !== null && !empty($st['streaming'])) {
            @touch(\MuseDockPanel\Services\ReplicationService::streamingMarkFile($c));
        }
    }
} catch (\Throwable $e) {
    logMsg('Streaming mark error: ' . $e->getMessage());
}

// ─── Step 1: Process pending queue items ──────────────────────
logMsg("Processing queue...");
try {
    // Apartado (fence): no se empuja nada a otros nodos; los datos de aquí son viejos.
    $queueResults = \MuseDockPanel\Settings::get('cluster_fenced', '0') === '1' ? [] : ClusterService::processQueue();
    $ok = 0;
    $fail = 0;
    foreach ($queueResults as $r) {
        if ($r['ok']) {
            $ok++;
            logMsg("  Queue item #{$r['id']} ({$r['action']}): OK");
        } else {
            $fail++;
            logMsg("  Queue item #{$r['id']} ({$r['action']}): FAILED - " . ($r['error'] ?? '?'));
        }
    }
    if (empty($queueResults)) {
        logMsg("  No pending items.");
    } else {
        logMsg("  Queue processed: {$ok} OK, {$fail} failed.");
    }
} catch (\Throwable $e) {
    logMsg("ERROR processing queue: " . $e->getMessage());
}

// ─── Step 2: Send heartbeat to all nodes ──────────────────────
logMsg("Sending heartbeats...");
try {
    $heartbeatResults = ClusterService::checkAllNodes();
    foreach ($heartbeatResults as $hb) {
        $icon = $hb['ok'] ? 'OK' : 'FAIL';
        logMsg("  Node #{$hb['id']} ({$hb['name']}): {$icon}" . ($hb['error'] ? " - {$hb['error']}" : ''));
    }
    if (empty($heartbeatResults)) {
        logMsg("  No nodes configured.");
    }
} catch (\Throwable $e) {
    logMsg("ERROR sending heartbeats: " . $e->getMessage());
}

// ─── Step 2a: Reconciliation — query slaves that may have acted autonomously ──
// Only runs on master. When a slave reconnects after being on its own,
// check if it changed DNS locally (Camino B) before the master takes any action.
$myClusterRole = Settings::get('cluster_role', 'standalone');
if ($myClusterRole === 'master') {
    try {
        $nodes = ClusterService::getActiveNodes();
        foreach ($nodes as $node) {
            // Only check nodes that just came back online (status was 'offline' or 'error')
            $prevStatus = $node['status'] ?? '';
            if (!in_array($prevStatus, ['offline', 'error'])) continue;

            // Skip if heartbeat just failed (still offline)
            $justOnline = false;
            foreach ($heartbeatResults ?? [] as $hb) {
                if (($hb['id'] ?? 0) == $node['id'] && ($hb['ok'] ?? false)) {
                    $justOnline = true;
                    break;
                }
            }
            if (!$justOnline) continue;

            logMsg("  Reconciliation: node #{$node['id']} ({$node['name']}) just reconnected — querying local state...");
            try {
                $stateResp = ClusterService::callNode((int)$node['id'], 'POST', 'api/cluster/action', [
                    'action' => 'query-local-state',
                    'payload' => [],
                ]);

                // callNode devuelve el cuerpo en 'data' (antes se leía $stateResp['state'],
                // que no existe, y la reconciliación nunca veía el estado del slave).
                if (($stateResp['ok'] ?? false) && !empty($stateResp['data']['state'])) {
                    $remoteState = $stateResp['data']['state'];
                    $dnsChanged = $remoteState['failover_dns_changed_locally'] ?? false;
                    $ifaceMode = $remoteState['failover_iface_mode'] ?? 'normal';
                    $remoteRole = $remoteState['cluster_role'] ?? 'slave';

                    logMsg("    Remote state: iface={$ifaceMode}, dns_changed={$dnsChanged}, role={$remoteRole}");

                    if ($dnsChanged) {
                        // Slave changed DNS autonomously — DON'T touch DNS until resolved
                        logMsg("    *** SLAVE CHANGED DNS LOCALLY (Camino B) — master will NOT modify DNS ***");
                        logMsg("    DNS was changed at: " . ($remoteState['failover_dns_changed_at'] ?? '?'));
                        \MuseDockPanel\Services\LogService::log('cluster.reconcile', $node['name'],
                            "Slave changed DNS autonomously while master was down. " .
                            "DNS state deferred to slave. Manual review recommended.");
                        \MuseDockPanel\Services\NotificationService::send(
                            "Reconciliación: {$node['name']} cambió DNS autónomamente",
                            "El nodo {$node['name']} cambió los DNS mientras el master estaba caído (Camino B).\n\n" .
                            "Estado interfaz: {$ifaceMode}\n" .
                            "Rol actual: {$remoteRole}\n" .
                            "DNS cambiado: " . ($remoteState['failover_dns_changed_at'] ?? '?') . "\n\n" .
                            "Revisa el estado del failover antes de tomar acciones."
                        );
                    } elseif ($ifaceMode === 'nat') {
                        logMsg("    Slave in NAT mode (Camino A already handled or in progress)");
                    }
                }
            } catch (\Throwable $re) {
                logMsg("    Reconciliation query failed: " . $re->getMessage());
            }
        }
    } catch (\Throwable $e) {
        logMsg("ERROR in reconciliation: " . $e->getMessage());
    }
}

// ─── Step 2b: Mail node health check ────────────────────────────
// Solo el master (o un panel solo): una copia no vigila el correo del master. Antes avisaba
// a la primera lectura fallida y mortadelo, ya copia, mandó 12 correos en un día por
// cortes de un minuto (2026-10-04). Ahora: aviso si el fallo dura N minutos seguidos
// (Ajustes → Avisos, 5 por defecto), recordatorio cada monitor_alert_repeat_hours y
// aviso de recuperación.
if (Settings::get('mail_enabled', '0') === '1' && Settings::get('cluster_role', 'standalone') !== 'slave') {
    logMsg("Checking mail nodes...");
    try {
        $mailNodes = \MuseDockPanel\Services\MailService::getMailNodes();
        $afterSec = 60 * \MuseDockPanel\Services\AlertPolicyService::mailNodeAfterMinutes();
        $repeatSec = 3600 * max(1, (int)Settings::get('monitor_alert_repeat_hours', '12'));
        foreach ($mailNodes as $mn) {
            if ($mn['standby'] ?? false) continue; // skip standby nodes

            $stKey = 'mail_node_health_' . (int)$mn['id'];
            $st = json_decode((string)Settings::get($stKey, ''), true) ?: ['fail_since' => 0, 'alerted_at' => 0];
            $health = \MuseDockPanel\Services\MailService::checkMailNodeHealth((int)$mn['id']);
            if (!$health['ok']) {
                // Un reintento: por la VPN se pierde a ratos una conexión suelta (~3 %).
                sleep(3);
                $health = \MuseDockPanel\Services\MailService::checkMailNodeHealth((int)$mn['id']);
            }
            if ($health['ok']) {
                logMsg("  Mail node #{$mn['id']} ({$mn['name']}): ALL OK");
                if (!empty($st['alerted_at'])) {
                    $mins = (int)round((time() - (int)$st['fail_since']) / 60);
                    \MuseDockPanel\Services\NotificationService::send("Nodo de correo recuperado: {$mn['name']}",
                        "El correo de {$mn['name']} vuelve a responder bien (problema de unos {$mins} min).", 'mail_node');
                }
                if (!empty($st['fail_since'])) {
                    Settings::set($stKey, json_encode(['fail_since' => 0, 'alerted_at' => 0]));
                }
                continue;
            }

            $apiDown = isset($health['services']['panel_api']) && empty($health['services']['panel_api']['ok']);
            $failedSvcs = [];
            foreach ($health['services'] ?? [] as $svc => $info) {
                if (!$info['ok']) {
                    $portLabel = isset($info['port']) ? " (port {$info['port']})" : '';
                    $failedSvcs[] = "{$svc}{$portLabel}: " . ($info['error'] ?? '');
                }
            }
            $dbHealth = $health['db_health'] ?? [];
            if ($apiDown) {
                // Sin API no se pudo preguntar por la base de datos: no culpar a PostgreSQL.
                $failedSvcs[] = 'db: no se pudo consultar (la API del panel del nodo no respondió)';
            } elseif (!empty($dbHealth['message'])) {
                $failedSvcs[] = 'db: ' . $dbHealth['message'];
            }
            $failMsg = implode(', ', $failedSvcs) ?: 'unknown mail health failure';
            logMsg("  Mail node #{$mn['id']} ({$mn['name']}): DEGRADED - {$failMsg}");

            $st['fail_since'] = $st['fail_since'] ?: time();
            $lasting = time() - (int)$st['fail_since'];
            if ($lasting >= $afterSec && (empty($st['alerted_at']) || time() - (int)$st['alerted_at'] >= $repeatSec)) {
                try {
                    \MuseDockPanel\Services\NotificationService::send(
                        "Nodo de correo con problemas: {$mn['name']}",
                        "El correo de {$mn['name']} falla desde hace " . (int)round($lasting / 60) . " min:\n{$failMsg}\n\n"
                        . ($apiDown ? "La API del panel de ese nodo no responde: puede ser la red/VPN entre nodos o el panel de ese nodo, no necesariamente el correo.\n" : '')
                        . "Revisa los servicios de correo y la réplica de PostgreSQL de ese nodo.",
                        'mail_node'
                    );
                    $st['alerted_at'] = time();
                } catch (\Throwable $ne) {
                    logMsg("  Failed to send mail node alert: " . $ne->getMessage());
                }
            }
            Settings::set($stKey, json_encode($st));
        }
        if (empty($mailNodes)) {
            logMsg("  No mail nodes configured.");
        }

        $oldPaused = ClusterService::getOldPausedMailQueueItems(24);
        if (!empty($oldPaused)) {
            $lastAlert = (int)Settings::get('mail_queue_paused_alert_last', '0');
            if ($lastAlert < time() - 21600) {
                $first = $oldPaused[0];
                $count = count($oldPaused);
                \MuseDockPanel\Services\NotificationService::send(
                    "Cola mail pausada >24h",
                    "{$count} accion(es) de mail llevan mas de 24h pausadas. Primer nodo: " .
                    ($first['node_name'] ?? ('#' . ($first['node_id'] ?? '?'))) .
                    ". Motivo: " . ($first['paused_reason'] ?? '?'),
                    'mail_queue'
                );
                Settings::set('mail_queue_paused_alert_last', (string)time());
            }
            logMsg("  Mail queue: " . count($oldPaused) . " item(s) paused for more than 24h.");
        }
    } catch (\Throwable $e) {
        logMsg("ERROR checking mail nodes: " . $e->getMessage());
    }
}

// ─── Step 2c: TLS trust / expiry alerts ───────────────────────
logMsg("Checking TLS trust/expiry...");
try {
    $tlsNodes = ClusterService::getNodes();
    $tlsAlertStateRaw = Settings::get('cluster_tls_alert_state', '{}');
    $tlsAlertState = json_decode($tlsAlertStateRaw, true);
    if (!is_array($tlsAlertState)) {
        $tlsAlertState = [];
    }

    $now = time();
    $seenTlsNodes = [];

    foreach ($tlsNodes as $node) {
        $nid = (string)($node['id'] ?? '0');
        if ($nid === '0') {
            continue;
        }
        $seenTlsNodes[] = $nid;

        if (!empty($node['standby'])) {
            logMsg("  Node #{$nid} ({$node['name']}): standby, skipping TLS alerts");
            continue;
        }

        $mutedUntil = Settings::get("cluster_node_{$nid}_muted_until", '');
        if ($mutedUntil && strtotime($mutedUntil) > $now) {
            logMsg("  Node #{$nid} ({$node['name']}): TLS alerts muted until {$mutedUntil}");
            continue;
        }

        $tls = ClusterService::getNodeTlsSummary($node);
        $tlsStatus = (string)($tls['status'] ?? 'info');
        $tlsMode = (string)($tls['mode'] ?? 'none');
        $daysLeft = $tls['days_left'] ?? null;
        $isExpiringCa = ($tlsMode === 'ca')
            && in_array($tlsStatus, ['warning', 'critical'], true)
            && is_numeric($daysLeft);

        $prev = $tlsAlertState[$nid] ?? null;

        if (!$isExpiringCa) {
            if (is_array($prev) && in_array((string)($prev['status'] ?? ''), ['warning', 'critical'], true)) {
                $nodeName = (string)($node['name'] ?? "#{$nid}");
                ClusterService::sendAlert(
                    "[MuseDock Cluster] TLS recuperado: {$nodeName}",
                    "El estado TLS del nodo {$nodeName} ha vuelto a normal.\n"
                    . "Estado actual: " . ($tls['summary'] ?? 'OK') . "\n"
                    . "Fecha: " . date('Y-m-d H:i:s')
                );
                LogService::log('cluster.tls', 'recovered', "Nodo {$nodeName} recuperado TLS");
                logMsg("  Node #{$nid} ({$nodeName}): TLS recovered, notification sent.");
            }
            unset($tlsAlertState[$nid]);
            continue;
        }

        $repeatEvery = ($tlsStatus === 'critical') ? 21600 : 86400; // critical: 6h, warning: 24h
        $lastAlert = (int)($prev['last_alert'] ?? 0);
        $prevStatus = (string)($prev['status'] ?? '');
        $statusChanged = ($prevStatus !== $tlsStatus);
        $dueByTime = ($lastAlert === 0) || (($now - $lastAlert) >= $repeatEvery);

        if ($statusChanged || $dueByTime) {
            $nodeName = (string)($node['name'] ?? "#{$nid}");
            $severity = $tlsStatus === 'critical' ? 'CRITICA' : 'WARNING';
            $subject = "[MuseDock Cluster] ALERTA TLS {$severity}: {$nodeName}";
            $body = "Nodo: {$nodeName}\n"
                . "URL: " . ($node['api_url'] ?? '') . "\n"
                . "Estado TLS: " . ($tls['summary'] ?? $tlsStatus) . "\n"
                . "Modo: {$tlsMode}\n"
                . "Dias restantes: " . (string)($daysLeft ?? '?') . "\n"
                . "Expira: " . (string)($tls['not_after'] ?? '?') . "\n"
                . "CA local: " . (string)($tls['ca_file'] ?? '-') . "\n"
                . "Detalle: " . (string)($tls['detail'] ?? '-') . "\n"
                . "Fecha: " . date('Y-m-d H:i:s') . "\n\n"
                . "Revise el nodo en /settings/cluster.";

            ClusterService::sendAlert($subject, $body);
            LogService::log('cluster.tls', 'expiry-alert', "Nodo {$nodeName} {$tlsStatus} ({$daysLeft} dias)");
            logMsg("  Node #{$nid} ({$nodeName}): TLS {$tlsStatus} alert sent.");

            $tlsAlertState[$nid] = [
                'status' => $tlsStatus,
                'last_alert' => $now,
                'summary' => (string)($tls['summary'] ?? ''),
            ];
        } else {
            $remaining = max(0, $repeatEvery - ($now - $lastAlert));
            logMsg("  Node #{$nid} ({$node['name']}): TLS {$tlsStatus} throttled, next alert in {$remaining}s.");
            $tlsAlertState[$nid] = [
                'status' => $tlsStatus,
                'last_alert' => $lastAlert,
                'summary' => (string)($tls['summary'] ?? ''),
            ];
        }
    }

    foreach (array_keys($tlsAlertState) as $nid) {
        if (!in_array((string)$nid, $seenTlsNodes, true)) {
            unset($tlsAlertState[$nid]);
        }
    }

    Settings::set('cluster_tls_alert_state', json_encode($tlsAlertState));
} catch (\Throwable $e) {
    logMsg("ERROR checking TLS expiry: " . $e->getMessage());
}

// ─── Step 2d: lsyncd health (sync congestion / SSH refused) ─────────────
logMsg("Checking lsyncd health...");
try {
    $fsCfg = FileSyncService::getConfig();
    $lsyncdMode = (string)($fsCfg['sync_mode'] ?? 'periodic');
    $lsyncdEnabled = (bool)($fsCfg['enabled'] ?? false);

    if ($lsyncdEnabled && $lsyncdMode === 'lsyncd') {
        $ls = FileSyncService::getLsyncdStatus();
        $now = time();
        $stateRaw = Settings::get('cluster_lsyncd_alert_state', '{}');
        $state = json_decode($stateRaw, true);
        if (!is_array($state)) $state = [];

        $isCritical = (($ls['health'] ?? 'ok') === 'critical');
        $hasConnRefused = !empty($ls['connection_refused_recent']);
        $hasIssue = $isCritical || $hasConnRefused;

        // Margen anti-rebote: un reinicio de lsyncd (p. ej. al dar de alta un hosting) hace un
        // reescaneo con cola enorme que sube y baja del umbral. Solo se avisa si el problema
        // aguanta $lsyncdGrace s, y el «recuperado» solo sale tras $lsyncdGrace s estables.
        $lsyncdGrace = max(0, (int)Settings::get('alerts_lsyncd_grace_seconds', '600'));
        $inGrace = false;
        if ($hasIssue) {
            unset($state['ok_since']);
            if (empty($state['active'])) {
                if (empty($state['bad_since'])) $state['bad_since'] = $now;
                $inGrace = ($now - (int)$state['bad_since']) < $lsyncdGrace;
            }
        }

        if ($hasIssue && $inGrace) {
            logMsg("  lsyncd issue in grace period (" . ($now - (int)$state['bad_since']) . "s of {$lsyncdGrace}s), no alert yet.");
        } elseif ($hasIssue) {
            $badNodes = [];
            foreach (($ls['ssh_unreachable'] ?? []) as $n) {
                $badNodes[] = (string)($n['node_name'] ?? ($n['host'] ?? 'nodo'));
            }
            $badNodesTxt = !empty($badNodes) ? implode(', ', $badNodes) : 'sin identificar';
            $rssMb = (int)($ls['rss_mb'] ?? 0);
            $activeEvents = (int)($ls['active_events'] ?? 0);
            $logMb = (int)($ls['log_size_mb'] ?? 0);
            $recentErrors = trim((string)($ls['recent_errors'] ?? ''));
            $severity = $isCritical ? 'CRITICA' : 'WARNING';

            $lastAlert = (int)($state['last_alert'] ?? 0);
            $repeatEvery = $isCritical ? 900 : 1800; // 15m / 30m
            if ($lastAlert === 0 || ($now - $lastAlert) >= $repeatEvery) {
                $subject = "[MuseDock Cluster] ALERTA SYNC {$severity}: lsyncd congestionado";
                $body = "Se detectó un problema en sincronización de archivos (lsyncd).\n\n"
                    . "Modo: lsyncd\n"
                    . "Health: " . strtoupper((string)($ls['health'] ?? 'unknown')) . "\n"
                    . "SSH no accesible en: {$badNodesTxt}\n"
                    . "RSS lsyncd: {$rssMb} MB\n"
                    . "Eventos activos en cola: {$activeEvents}\n"
                    . "Tamaño log lsyncd: {$logMb} MB\n"
                    . "Errores recientes:\n" . ($recentErrors !== '' ? $recentErrors : '(sin detalle)') . "\n\n"
                    . "Acción recomendada: Cluster > Archivos > botón 'Autocorregir (contener)'.\n"
                    . "Fecha: " . date('Y-m-d H:i:s');

                \MuseDockPanel\Services\NotificationService::send($subject, $body, 'lsyncd');
                LogService::log('cluster.lsyncd', 'alert', "lsyncd issue: rss={$rssMb}MB queue={$activeEvents} bad_nodes={$badNodesTxt}");
                logMsg("  lsyncd alert sent ({$severity}): rss={$rssMb}MB, queue={$activeEvents}, bad_nodes={$badNodesTxt}");
                pushMonitorAlert(
                    'LSYNCD_SYNC_DEGRADED',
                    "lsyncd degradado: SSH no accesible hacia {$badNodesTxt}. Ir a /settings/cluster#archivos",
                    (float)$rssMb,
                    "Health: " . strtoupper((string)($ls['health'] ?? 'unknown'))
                    . "\nSSH no accesible: {$badNodesTxt}"
                    . "\nRSS: {$rssMb} MB"
                    . "\nCola activa: {$activeEvents}"
                    . "\nLog lsyncd: {$logMb} MB"
                    . "\n\nAcción recomendada: Cluster > Archivos > Autocorregir (contener).",
                    $repeatEvery
                );

                $state['active'] = 1;
                $state['last_alert'] = $now;
                $state['last_health'] = (string)($ls['health'] ?? 'unknown');
                $state['last_summary'] = "rss={$rssMb}MB queue={$activeEvents} nodes={$badNodesTxt}";
            } else {
                $remaining = $repeatEvery - ($now - $lastAlert);
                logMsg("  lsyncd issue throttled, next alert in {$remaining}s.");

                // Keep /monitor visibility even during throttling windows.
                // This avoids "silent" degraded states after deploy/restart.
                $host = gethostname() ?: 'localhost';
                $recentMonitor = \MuseDockPanel\Database::fetchOne(
                    "SELECT id FROM monitor_alerts
                     WHERE host = :host
                       AND type = 'LSYNCD_SYNC_DEGRADED'
                       AND ts > NOW() - INTERVAL '2 hours'
                     LIMIT 1",
                    ['host' => $host]
                );
                if (!$recentMonitor) {
                    pushMonitorAlert(
                        'LSYNCD_SYNC_DEGRADED',
                        "lsyncd degradado: SSH no accesible hacia {$badNodesTxt}. Ir a /settings/cluster#archivos",
                        (float)$rssMb,
                        "Health: " . strtoupper((string)($ls['health'] ?? 'unknown'))
                        . "\nSSH no accesible: {$badNodesTxt}"
                        . "\nRSS: {$rssMb} MB"
                        . "\nCola activa: {$activeEvents}"
                        . "\nLog lsyncd: {$logMb} MB"
                        . "\n\nAcción recomendada: Cluster > Archivos > Autocorregir (contener).",
                        300
                    );
                    logMsg("  lsyncd monitor alert inserted during throttling window.");
                }
            }

            // Optional auto-heal (disabled by default to avoid unexpected mode switches)
            $autoHeal = Settings::get('filesync_lsyncd_auto_heal', '0') === '1';
            if ($autoHeal) {
                $lastAutoHeal = (int)($state['last_autoheal'] ?? 0);
                if ($lastAutoHeal === 0 || ($now - $lastAutoHeal) >= 1800) {
                    $heal = FileSyncService::autoHealLsyncd();
                    $state['last_autoheal'] = $now;
                    $actions = implode(' | ', (array)($heal['actions'] ?? []));
                    LogService::log('cluster.lsyncd', 'autofix-auto', $actions !== '' ? $actions : 'autoheal executed');
                    logMsg("  lsyncd auto-heal executed: " . ($actions !== '' ? $actions : 'ok'));
                    \MuseDockPanel\Services\NotificationService::send(
                        '[MuseDock Cluster] lsyncd auto-heal ejecutado',
                        "Se ejecutó auto-heal en lsyncd.\nAcciones: " . ($actions !== '' ? $actions : 'N/A') . "\nFecha: " . date('Y-m-d H:i:s'),
                        'lsyncd'
                    );
                }
            }
        } elseif (!empty($state['active']) || !empty($state['bad_since'])) {
            // Ya estaba degradado (o en margen): solo se da por bueno tras $lsyncdGrace s seguidos bien.
            if (empty($state['ok_since'])) $state['ok_since'] = $now;
            if (($now - (int)$state['ok_since']) < $lsyncdGrace) {
                logMsg("  lsyncd OK but stabilizing (" . ($now - (int)$state['ok_since']) . "s of {$lsyncdGrace}s).");
            } else {
              if (!empty($state['active'])) {
                \MuseDockPanel\Services\NotificationService::send(
                    '[MuseDock Cluster] lsyncd recuperado',
                    "El estado de lsyncd volvió a normal.\nFecha: " . date('Y-m-d H:i:s'),
                    'lsyncd'
                );
                LogService::log('cluster.lsyncd', 'recovered', 'lsyncd back to normal');
                logMsg("  lsyncd recovered notification sent.");
                pushMonitorAlert(
                    'LSYNCD_SYNC_RECOVERED',
                    'lsyncd recuperado: sincronización en estado normal. Ver /settings/cluster#archivos',
                    0.0,
                    "Estado de lsyncd normalizado.\nFecha: " . date('Y-m-d H:i:s'),
                    3600
                );
              } else {
                logMsg("  lsyncd health OK.");
              }
              $state = [];
            }
        }

        Settings::set('cluster_lsyncd_alert_state', json_encode($state));
    } else {
        logMsg("  lsyncd health check skipped (filesync disabled or mode={$lsyncdMode}).");
    }
} catch (\Throwable $e) {
    logMsg("ERROR checking lsyncd health: " . $e->getMessage());
}

// ─── Step 3: Check for unreachable nodes (escalating alerts) ──
logMsg("Checking unreachable nodes...");
try {
    $timeoutMinutes = (int)(Settings::get('cluster_unreachable_timeout', '300')) / 60;
    if ($timeoutMinutes < 1) $timeoutMinutes = 5;

    $unreachable = ClusterService::getUnreachableNodes((int)$timeoutMinutes);

    // Load per-node alert state: JSON { nodeId: { "first_seen": ts, "last_alert": ts, "alert_count": n } }
    $alertStateRaw = Settings::get('cluster_node_alert_state', '{}');
    $alertState = json_decode($alertStateRaw, true) ?: [];

    // Escalating intervals in seconds: 1min, 5min, 15min, 30min, 45min, 60min, 2h, 4h, 8h, 12h
    $escalationIntervals = [60, 300, 900, 1800, 2700, 3600, 7200, 14400, 28800, 43200];

    $now = time();
    $unreachableIds = [];

    if (!empty($unreachable)) {
        logMsg("  Unreachable nodes: " . implode(', ', array_column($unreachable, 'name')));

        foreach ($unreachable as $node) {
            $nid = (string)$node['id'];
            $unreachableIds[] = $nid;

            // Skip standby nodes — they're intentionally offline
            if (!empty($node['standby'])) {
                logMsg("  Node #{$nid} ({$node['name']}): in standby, skipping alerts");
                continue;
            }

            // Check if alerts are muted for this node
            $mutedUntil = Settings::get("cluster_node_{$nid}_muted_until", '');
            if ($mutedUntil && strtotime($mutedUntil) > $now) {
                logMsg("  Node #{$nid} ({$node['name']}): alerts muted until {$mutedUntil}");
                continue;
            }

            // Initialize state for newly detected offline nodes
            if (!isset($alertState[$nid])) {
                $alertState[$nid] = [
                    'first_seen' => $now,
                    'last_alert' => 0,
                    'alert_count' => 0,
                ];
            }

            $state = &$alertState[$nid];
            $alertCount = (int)$state['alert_count'];
            $lastAlert = (int)$state['last_alert'];

            // Determine the required interval for the next alert
            $intervalIdx = min($alertCount, count($escalationIntervals) - 1);
            $requiredInterval = $escalationIntervals[$intervalIdx];

            $elapsed = $now - $lastAlert;

            // Una caída corta (un reinicio de 2 min, una mudanza de VM) no avisa: solo si dura.
            $graceOk = ($now - (int)$state['first_seen']) >= 60 * \MuseDockPanel\Services\AlertPolicyService::outageAfterMinutes();
            if ($graceOk && $elapsed >= $requiredInterval) {
                // Time to send alert
                $downSince = date('Y-m-d H:i:s', (int)$state['first_seen']);
                $downMinutes = round(($now - (int)$state['first_seen']) / 60);
                $nextIdx = min($alertCount + 1, count($escalationIntervals) - 1);
                $nextMinutes = round($escalationIntervals[$nextIdx] / 60);
                $vpnIp = (string)parse_url((string)$node['api_url'], PHP_URL_HOST);
                $pubIp = ($node['role'] ?? '') === 'master' ? \MuseDockPanel\Services\OutageDiagnosisService::primaryPublicIp() : '';
                $diag = \MuseDockPanel\Services\OutageDiagnosisService::diagnose($node['name'], $vpnIp, $pubIp);

                $alertMsg = "{$node['name']} no responde a este servidor desde hace {$downMinutes} min (desde las {$downSince}).\n\n"
                    . "DIAGNÓSTICO: {$diag['text']}\n" . implode("\n", $diag['checks']) . "\n\n"
                    . "Si es un reinicio o un trabajo programado, no hay que hacer nada: al volver llega \"Nodo recuperado\".\n"
                    . "Siguiente aviso, si sigue caído: en {$nextMinutes} min. Silenciarlo desde el dashboard: " . panelAccessUrl('/') . "\n"
                    . "Fecha: " . date('Y-m-d H:i:s');

                // El incidente lo cuenta una vez (y otra al volver); sin él, avisos escalonados como siempre.
                if (!\MuseDockPanel\Services\IncidentService::nodeDown((string)$node['name'], $vpnIp, (string)$diag['text'], (int)$state['first_seen'])) ClusterService::sendAlert(
                    "[MuseDock Cluster] Nodo caído: {$node['name']} ({$downMinutes} min)",
                    $alertMsg,
                    'node_down'
                );

                $state['last_alert'] = $now;
                $state['alert_count']++;

                LogService::log('cluster.alert', 'unreachable', "Nodo {$node['name']} caido (alerta #{$state['alert_count']}, proxima en {$nextMinutes}min)");
                logMsg("  Node #{$nid} ({$node['name']}): ALERT #{$state['alert_count']} sent. Next in {$nextMinutes}min.");
            } else {
                $remaining = $requiredInterval - $elapsed;
                logMsg("  Node #{$nid} ({$node['name']}): throttled, next alert in {$remaining}s.");
            }

            unset($state);
        }
    } else {
        logMsg("  All nodes reachable.");
    }

    // Clear state for nodes that came back online
    $cleared = false;
    foreach (array_keys($alertState) as $nid) {
        if (!in_array($nid, $unreachableIds)) {
            // Node recovered — send recovery notification
            $recoveredNode = null;
            foreach (ClusterService::getNodes() as $n) {
                if ((string)$n['id'] === $nid) { $recoveredNode = $n; break; }
            }
            $nodeName = $recoveredNode ? $recoveredNode['name'] : "#{$nid}";
            $downMinutes = round(($now - (int)$alertState[$nid]['first_seen']) / 60);

            // Solo si antes se avisó de la caída (una caída corta que no avisó, tampoco avisa al volver).
            if ((int)($alertState[$nid]['alert_count'] ?? 0) > 0) {
                ClusterService::sendAlert(
                    "[MuseDock Cluster] Nodo recuperado: {$nodeName}",
                    "{$nodeName} vuelve a responder. Estuvo sin responder unos {$downMinutes} minutos.\n"
                    . "Fecha: " . date('Y-m-d H:i:s'),
                    'node_down'
                );
            }

            // Clear mute if was muted
            Settings::set("cluster_node_{$nid}_muted_until", '');

            LogService::log('cluster.recovery', 'online', "Nodo {$nodeName} recuperado tras {$downMinutes}min caido");
            logMsg("  Node #{$nid} ({$nodeName}): RECOVERED after {$downMinutes}min. Notification sent.");

            unset($alertState[$nid]);
            $cleared = true;
        }
    }

    // Persist alert state
    Settings::set('cluster_node_alert_state', json_encode($alertState));

} catch (\Throwable $e) {
    logMsg("ERROR checking unreachable: " . $e->getMessage());
}

// ─── Step 3b: Slave — pull failover config from master ───────
//     On boot or if config hasn't been synced in 1 hour, pull from master.
//     This ensures the slave always has the latest failover config.
$clusterRoleForSync = Settings::get('cluster_role', 'standalone');
$selfStandbyForSync = Settings::get('cluster_self_standby', '0') === '1';
if ($clusterRoleForSync === 'slave' && !$selfStandbyForSync) {
    $lastSync = Settings::get('failover_config_synced_at', '');
    $syncAge = $lastSync ? (time() - strtotime($lastSync)) : 99999;
    // Pull every hour, or on first boot (never synced)
    if ($syncAge > 3600) {
        logMsg("Pulling failover config from master (last sync: " . ($lastSync ?: 'never') . ")...");
        try {
            $pulled = \MuseDockPanel\Services\FailoverService::pullConfigFromMaster();
            logMsg($pulled ? "  Failover config synced from master." : "  Could not pull config (master unreachable or not configured).");
        } catch (\Throwable $e) {
            logMsg("  ERROR pulling failover config: " . $e->getMessage());
        }
    }
}

// ─── Step 4: Slave — detect master down ──────────────────────
$clusterRole = Settings::get('cluster_role', 'standalone');
if ($clusterRole === 'slave') {

    // If this slave is in standby mode, skip master-down checks entirely
    $selfStandby = Settings::get('cluster_self_standby', '0') === '1';
    if ($selfStandby) {
        logMsg("Slave in standby mode — skipping master heartbeat check.");
    } else {

    logMsg("Checking master heartbeat (slave mode)...");
    try {
        $masterLastHb = Settings::get('cluster_master_last_heartbeat', '');
        $masterIp = Settings::get('cluster_master_ip', '');
        $timeoutSec = (int)Settings::get('cluster_unreachable_timeout', '300');

        if ($masterLastHb && $masterIp) {
            $age = time() - strtotime($masterLastHb);

            if ($age > $timeoutSec) {
                // If this slave local admin endpoint is down, "master down" alerts are often
                // false positives (master cannot deliver heartbeat here). Suppress email spam.
                $localPanelPort = (int)\MuseDockPanel\Env::get('PANEL_PORT', 8444);
                if ($localPanelPort <= 0) $localPanelPort = 8444;
                $localHttpsUrl = "https://127.0.0.1:{$localPanelPort}/";
                $localHttpsCode = trim((string)shell_exec('curl -sk -o /dev/null -w "%{http_code}" --max-time 3 ' . escapeshellarg($localHttpsUrl) . ' 2>/dev/null'));
                $localHttpsOk = in_array($localHttpsCode, ['200', '301', '302', '403'], true);

                // July 2026 false-alarm fix: a stale heartbeat can mean "master is
                // down" OR "I (the slave) was offline and couldn't RECEIVE it". The
                // local-panel check above passes once the slave has recovered, so
                // it doesn't catch a slave that rebooted (Proxmox failover / power
                // cut) — exactly what produced a false "Master caído" email. Before
                // alerting, ACTIVELY probe the master: if it answers now, it isn't
                // down (the stale heartbeat was our own downtime). Also suppress if
                // this slave booted more recently than the timeout window.
                $masterReachable = false;
                $mport = (int)\MuseDockPanel\Env::get('PANEL_PORT', 8444) ?: 8444;
                $fp = @fsockopen($masterIp, $mport, $e1, $e2, 4);
                if ($fp) { $masterReachable = true; @fclose($fp); }
                if (!$masterReachable) {
                    $ping = trim((string)shell_exec('ping -c1 -W2 ' . escapeshellarg($masterIp) . ' >/dev/null 2>&1 && echo up'));
                    if ($ping === 'up') $masterReachable = true;
                }
                $uptime = (float)@file_get_contents('/proc/uptime');
                $slaveJustBooted = $uptime > 0 && $uptime < $timeoutSec;

                $suppressReason = '';
                if (!$localHttpsOk)       $suppressReason = "HTTPS local fallo (HTTP {$localHttpsCode})";
                elseif ($masterReachable) $suppressReason = "el master {$masterIp} SÍ responde ahora (heartbeat viejo por caída propia del slave)";
                elseif ($slaveJustBooted) $suppressReason = "el slave arrancó hace " . round($uptime) . "s (< timeout {$timeoutSec}s), probablemente reinicio propio";

                if ($suppressReason !== '') {
                    logMsg("  [FALSE-POSITIVE] {$suppressReason}; se suprime la alerta de master caído.");
                    LogService::log('cluster.alert', 'master-down-suppressed', "Master-down suprimido: {$suppressReason}");
                } else {

                // Master is down — escalating re-alert intervals to avoid spam
                $lastAlert = Settings::get('cluster_master_down_alerted', '');
                $alertAge = $lastAlert ? (time() - strtotime($lastAlert)) : 99999;
                $alertCount = (int)Settings::get('cluster_master_down_alert_count', '0');

                // Escalation: 1st immediate, then 1h x6, then 6h x4, then daily
                if ($alertCount === 0) {
                    $reAlertInterval = 0; // first alert: immediate
                } elseif ($alertCount <= 6) {
                    $reAlertInterval = 3600; // 1 hour
                } elseif ($alertCount <= 10) {
                    $reAlertInterval = 21600; // 6 hours
                } else {
                    $reAlertInterval = 86400; // daily
                }

                if ($alertAge > $reAlertInterval) {
                    // Send alert via configured channels
                    $notifyEmail = Settings::get('cluster_slave_notify_email', '1') === '1';
                    $notifyTelegram = Settings::get('cluster_slave_notify_telegram', '1') === '1';

                    $subject = '[MuseDock Cluster] ALERTA: Master caido';
                    $body = "El servidor Master ({$masterIp}) no envia heartbeat desde hace " . round($age / 60) . " minutos.\n\n"
                          . "Ultimo heartbeat: {$masterLastHb}\n"
                          . "Timeout configurado: {$timeoutSec}s\n"
                          . "Servidor slave: " . gethostname() . "\n"
                          . "Fecha: " . date('Y-m-d H:i:s') . "\n\n"
                          . "Puede promover este servidor a Master desde:\n"
                          . panelAccessUrl('/settings/cluster');

                    if (($notifyEmail || $notifyTelegram)
                        && !\MuseDockPanel\Services\IncidentService::masterDown($masterIp, (int)strtotime($masterLastHb))) {
                        if ($notifyEmail && $notifyTelegram) {
                            \MuseDockPanel\Services\NotificationService::send($subject, $body);
                        } elseif ($notifyEmail) {
                            \MuseDockPanel\Services\NotificationService::sendEmail($subject, $body);
                        } elseif ($notifyTelegram) {
                            \MuseDockPanel\Services\NotificationService::sendTelegram($subject . "\n\n" . $body);
                        }
                    }

                    Settings::set('cluster_master_down_alerted', date('Y-m-d H:i:s'));
                    Settings::set('cluster_master_down_alert_count', (string)($alertCount + 1));
                    LogService::log('cluster.alert', 'master-down', "Master {$masterIp} sin heartbeat desde hace " . round($age / 60) . " min (alerta #{$alertCount})");
                    logMsg("  ALERT #{$alertCount}: Master {$masterIp} down for " . round($age / 60) . " min. Notification sent.");

                    // Auto-failover if enabled
                    $autoFailover = Settings::get('cluster_auto_failover', '0') === '1';
                    if ($autoFailover) {
                        logMsg("  AUTO-FAILOVER: Promoting to master...");
                        $result = ClusterService::promoteToMaster();
                        if ($result['ok']) {
                            logMsg("  AUTO-FAILOVER: Success — this server is now Master.");
                            LogService::log('cluster.failover', 'auto-promote', "Auto-failover ejecutado: promovido a master");
                            \MuseDockPanel\Services\NotificationService::send(
                                '[MuseDock Cluster] Auto-Failover ejecutado',
                                "Este servidor ha sido promovido automaticamente a Master tras detectar que {$masterIp} no responde.\n\nFecha: " . date('Y-m-d H:i:s'),
                                'failover'
                            );
                        } else {
                            logMsg("  AUTO-FAILOVER: FAILED — " . implode(', ', $result['errors'] ?? []));
                            LogService::log('cluster.failover', 'auto-promote-failed', implode(', ', $result['errors'] ?? []));
                        }
                    }
                } else {
                    logMsg("  Master down (already alerted " . round($alertAge / 60) . " min ago).");
                }
                }
            } else {
                // Master is alive — clear alert flags
                if (Settings::get('cluster_master_down_alerted', '')) {
                    Settings::set('cluster_master_down_alerted', '');
                    Settings::set('cluster_master_down_alert_count', '0');
                }
                logMsg("  Master {$masterIp} alive (last heartbeat {$age}s ago).");
            }
        } else {
            logMsg("  No master heartbeat recorded yet.");
        }
    } catch (\Throwable $e) {
        logMsg("ERROR checking master: " . $e->getMessage());
    }

    } // end if (!$selfStandby)
}

// ─── Step 4b: Incidente en curso: un aviso al caer y otro al volver ───────
try {
    foreach (\MuseDockPanel\Services\IncidentService::tick() as $line) {
        logMsg($line);
    }
} catch (\Throwable $e) {
    logMsg('Incidente error: ' . $e->getMessage());
}

// ─── Step 5: Clean old completed items (once a day check) ─────
$hour = (int)date('H');
$minute = (int)date('i');
if ($hour === 3 && $minute < 2) {
    logMsg("Running daily cleanup...");
    try {
        $cleaned = ClusterService::cleanOldItems(30);
        logMsg("  Cleaned {$cleaned} old completed queue items.");
    } catch (\Throwable $e) {
        logMsg("ERROR cleaning: " . $e->getMessage());
    }
}

// ─── Reenvío web temporal tras un «Pasar el mando»: quitarlo al cumplir el plazo ──
try {
    $fw = \MuseDockPanel\Services\TrafficForwardService::expire();
    if ($fw !== '') {
        logMsg($fw);
    }
} catch (\Throwable $e) {
    logMsg('Reenvío web error: ' . $e->getMessage());
}

// ─── Step 6: Regenerate lsyncd config if flag file exists ─────
$regenFlag = PANEL_ROOT . '/storage/lsyncd-regen.flag';
// Configuración generada por una versión anterior (delete = true borraba en la copia,
// al arrancar, lo que el origen no tuviera): regenerarla con delete = "running".
$lsyncdConf = (string)@file_get_contents('/etc/lsyncd/lsyncd.conf.lua');
// Igual si aún conecta sin comprobar la identidad de la otra máquina (StrictHostKeyChecking=no).
if (str_contains($lsyncdConf, 'auto-generated by MuseDock Panel')
    && (preg_match('/^\s*delete\s*=\s*true\s*,/m', $lsyncdConf) || str_contains($lsyncdConf, 'StrictHostKeyChecking=no'))
    && trim((string)shell_exec('systemctl is-active lsyncd 2>/dev/null')) === 'active') {
    @touch($regenFlag);
}
if (file_exists($regenFlag)) {
    logMsg("Lsyncd regen flag detected, regenerating config...");
    try {
        $syncMode = \MuseDockPanel\Services\FileSyncService::getConfig()['sync_mode'] ?? 'periodic';
        if ($syncMode === 'lsyncd') {
            $result = \MuseDockPanel\Services\FileSyncService::reloadLsyncd();
            if ($result['ok']) {
                logMsg("  Lsyncd config regenerated and reloaded.");
            } else {
                logMsg("  Lsyncd reload failed: " . ($result['error'] ?? '?'));
            }
        } else {
            $result = \MuseDockPanel\Services\FileSyncService::generateLsyncdConfig();
            if ($result['ok']) {
                shell_exec('systemctl restart lsyncd 2>&1');
                logMsg("  Lsyncd config regenerated and service restarted.");
            } else {
                logMsg("  Lsyncd config generation failed: " . ($result['error'] ?? '?'));
            }
        }
        @unlink($regenFlag);
    } catch (\Throwable $e) {
        logMsg("ERROR regenerating lsyncd: " . $e->getMessage());
    }
}

// ─── Step 7: Ensure TLS policies are correct (auto-heal after caddy reload) ─────
try {
    $config = require PANEL_ROOT . '/config/panel.php';
    $caddyApi = $config['caddy']['api_url'] ?? 'http://localhost:2019';
    $panelPort = (int)\MuseDockPanel\Env::get('PANEL_PORT', 8444);
    $caddyfile = @file_get_contents('/etc/caddy/Caddyfile') ?: '';
    $staticPanelTls = preg_match('/(^|\n)\s*(https?:\/\/[^\s{]+:' . preg_quote((string)$panelPort, '/') . '|:' . preg_quote((string)$panelPort, '/') . ')\b/', $caddyfile)
        && preg_match('/\btls\s+internal\b/', $caddyfile);
    $panelManaged = \MuseDockPanel\Services\SystemService::panelRuntimeManagedByPanel($caddyApi);
    if ($staticPanelTls || !$panelManaged) {
        $owner = $staticPanelTls ? 'Caddyfile static TLS' : (\MuseDockPanel\Services\SystemService::panelPortOwner($caddyApi) ?? 'unknown');
        logMsg("INFO: PANEL_PORT gestionado por {$owner}; se intentara reponer ruta runtime del dominio del panel si el listener apunta al panel interno.");
    }

    if (!\MuseDockPanel\Services\SystemService::ensureCaddyHttpServerReady($caddyApi, true)) {
        logMsg("WARNING: Caddy srv0/listeners not ready — skipping TLS policy check.");
    } else {
        // El :80 con la redirección http → https (Obelix 2026-10-19: Caddy arrancó sin él). Solo crea; nunca toca lo existente.
        try {
            $httpRedirect = \MuseDockPanel\Services\SystemService::ensureCaddyHttpRedirectServer($caddyApi);
            if (!empty($httpRedirect['changed']) || !$httpRedirect['ok']) {
                logMsg('Caddy :80: ' . $httpRedirect['message']);
            }
        } catch (\Throwable $e) {
            logMsg('Caddy :80 error: ' . $e->getMessage());
        }
        $panelRouteResult = \MuseDockPanel\Services\SystemService::ensurePanelDomainRouteFromSettings();
        if (!($panelRouteResult['ok'] ?? false)) {
            logMsg("WARNING: panel-domain route not ready — " . ($panelRouteResult['error'] ?? 'unknown error'));
        } elseif (!empty($panelRouteResult['warning'])) {
            logMsg("WARNING: panel-domain route — " . $panelRouteResult['warning']);
        }

        $policies = json_decode(@file_get_contents("{$caddyApi}/config/apps/tls/automation/policies") ?: '[]', true) ?: [];

        // Catch-all must include at least one ACME issuer without explicit DNS challenge.
        // Internal-only policies are invalid for public panel hostnames.
        $hasCorrectCatchAll = false;
        foreach ($policies as $p) {
            if (empty($p['subjects'])) {
                foreach ($p['issuers'] ?? [] as $iss) {
                    $module = (string)($iss['module'] ?? '');
                    $hasDnsChallenge = isset($iss['challenges']['dns']);
                    if ($module === 'acme' && !$hasDnsChallenge) {
                        $hasCorrectCatchAll = true;
                        break;
                    }
                }
                break;
            }
        }

        if (!$hasCorrectCatchAll) {
            logMsg("TLS policies missing or incorrect — regenerating...");
            \MuseDockPanel\Services\SystemService::ensureTlsCatchAllPolicy($caddyApi);
            logMsg("  TLS policies regenerated.");
        }
    }
} catch (\Throwable $e) {
    logMsg("ERROR checking TLS policies: " . $e->getMessage());
}

// ─── Certificate failure-loop monitor ───────────────────────────
// A dead domain (DNS moved / expired) retrying its cert forever exhausts Let's
// Encrypt's 5-failures/hour budget and can block certs for everything, including
// mail. Every ~30 min, scan Caddy's ACME failures and email the admin about any
// domain stuck in a failure loop so it can be taken down before it saturates.
try {
    $lastCertScan = (int)strtotime(\MuseDockPanel\Settings::get('cert_monitor_last_run', '') ?: '@0');
    if ((time() - $lastCertScan) >= 1800) {
        logMsg("Checking certificate failure loops...");
        $res = \MuseDockPanel\Services\CertMonitorService::checkAndAlert();
        if (!empty($res['alerted'])) {
            foreach ($res['alerted'] as $a) {
                logMsg("  ALERT: {$a['domain']} stuck in ACME failure loop ({$a['count']} fails)"
                    . ($a['rate_limited'] ? ' — RATE LIMITED' : ''));
            }
        } else {
            logMsg("  No domains over the failure threshold.");
        }
    }
} catch (\Throwable $e) {
    logMsg("ERROR in cert monitor: " . $e->getMessage());
}

// Cada 6 h: ¿el PHP de este servidor está en la versión corregida y sin procesos con el binario viejo?
// (también en réplicas y testigos: un nodo atrasado es el que se olvida)
try {
    if (time() - (int)strtotime(\MuseDockPanel\Settings::get('php_patch_last_run', '') ?: '@0') >= 21600) {
        $res = \MuseDockPanel\Services\PhpPatchService::checkAndAlert();
        logMsg('PHP: ' . (count($res['behind']) + count($res['stale']) ? count($res['behind']) . ' rama(s) atrasada(s), ' . count($res['stale']) . ' proceso(s) viejo(s)' : 'al día'));
    }
} catch (\Throwable $e) {
    logMsg('ERROR in php patch check: ' . $e->getMessage());
}

// Cada 6 h: ¿cada web que sirve este Caddy tiene un certificado válido y renovado?
// (lo anterior solo ve fallos en bucle; esto ve certificados sin renovar o que no son suyos)
try {
    $cw = json_decode((string)\MuseDockPanel\Settings::get('cert_watch_last', ''), true) ?: [];
    if (time() - (int)strtotime($cw['at'] ?? '@0') >= 21600 && \MuseDockPanel\Settings::get('cluster_fenced', '0') !== '1') {
        $res = \MuseDockPanel\Services\CertWatchService::checkAndAlert();
        logMsg("Certificados: {$res['checked']} webs, {$res['problems']} con problema" . ($res['no_dns'] ? ", {$res['no_dns']} sin DNS" : ''));
    }
} catch (\Throwable $e) {
    logMsg('ERROR en vigilancia de certificados: ' . $e->getMessage());
}

cleanup:

$elapsed = round((microtime(true) - $startTime) * 1000, 1);
logMsg("Done in {$elapsed}ms.");

// Write log
$logDir = PANEL_ROOT . '/storage/logs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0755, true);
}
$logFile = $logDir . '/cluster-worker.log';

// Rotate if > 5MB
if (file_exists($logFile) && filesize($logFile) > 5 * 1024 * 1024) {
    @rename($logFile, $logFile . '.' . date('Ymd-His'));
}

file_put_contents($logFile, implode("\n", $logLines) . "\n", FILE_APPEND | LOCK_EX);

// Release lock
flock($lockFp, LOCK_UN);
fclose($lockFp);
@unlink($lockFile);
