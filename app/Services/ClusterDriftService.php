<?php
namespace MuseDockPanel\Services;

use MuseDockPanel\Mcp\McpInventory;
use MuseDockPanel\Settings;

/**
 * Vigilante de diferencias master ↔ slave (genérico, para cualquier pareja).
 *
 * Compara el inventario de ESTE servidor (el master) con el de un nodo, en lo que
 * importa para que un relevo funcione: programas de supervisor, unidades systemd
 * propias, tareas cron, webs del Caddyfile fuera del panel, versiones y extensiones
 * de PHP, Node/npm/Composer, paquetes relevantes y nº de hostings del panel.
 *
 * - "missing_or_different": falta en el nodo o es distinto → hay que arreglarlo.
 * - "only_on_node": existe solo en el nodo → informativo (puede ser legítimo).
 * En un slave es normal que los programas estén con autostart=false y los crons
 * desactivados (#MUSEDOCK-OFF#): eso NO cuenta como diferencia.
 * Solo lectura: no cambia nada en ningún servidor.
 */
final class ClusterDriftService
{
    /** Paquetes que suelen aportar runtimes/servicios que una app necesita. */
    // Sin "php-*" sin versión (metapaquetes: las extensiones ya se comparan por
    // versión) ni "python3-*" (base del sistema): solo generaban ruido.
    private const RELEVANT_PKG_RE = '/^(php\d+\.\d+-|nodejs$|redis|postgresql-\d+$|mysql-server|mariadb-server|supervisor$|caddy$|composer$|imagemagick|ghostscript$|ffmpeg$|libvips|chromium|wkhtmltopdf$|poppler-utils$|tesseract-ocr$|golang|openjdk|ruby$|memcached$|rabbitmq-server$|elasticsearch$|meilisearch$)/';

    public static function fetchNodeInventory(int $nodeId): array
    {
        $r = ClusterService::callNode($nodeId, 'POST', 'api/cluster/action', ['action' => 'clone-inventory', 'payload' => ['section' => 'all']]);
        $inv = $r['data']['inventory'] ?? null;
        if (empty($r['ok']) || !is_array($inv)) {
            throw new \RuntimeException('El nodo no devolvió su inventario: ' . ($r['data']['error'] ?? $r['error'] ?? '?')
                . ' (¿versión del panel anterior a 1.0.240?)');
        }
        return $inv;
    }

    public static function compareWithNode(int $nodeId): array
    {
        $node = ClusterService::getNode($nodeId);
        if (!$node) {
            throw new \RuntimeException("Nodo {$nodeId} no encontrado.");
        }
        $local = McpInventory::build('all', false);
        $remote = self::fetchNodeInventory($nodeId);
        $r = self::compare($local, $remote);
        // Mismo indicador en los dos lados (el del inventario: dominios del panel,
        // incluidos los alias). Antes se comparaba el nº de hostings de la BD del
        // master con ese indicador del nodo, que cuenta también los alias.
        $masterHostings = (int)($local['sites']['panel_hostings'] ?? -1);
        $nodeHostings = (int)($remote['sites']['panel_hostings'] ?? -1);
        if ($masterHostings >= 0 && $nodeHostings >= 0 && $nodeHostings !== $masterHostings) {
            $r['missing_or_different'][] = "Dominios del panel (hostings + alias): master {$masterHostings}, nodo {$nodeHostings} (usa cluster_sync_hostings).";
        }
        $r['node'] = $node['name'];
        $r['in_sync'] = $r['missing_or_different'] === [];
        return $r;
    }

    /** Compara dos inventarios de McpInventory::build('all'). */
    public static function compare(array $m, array $s): array
    {
        $diff = [];
        $extra = [];
        $notes = [];
        $checked = [];

        // ── Supervisor ──
        $sup = static function (array $inv): array {
            $o = [];
            foreach (($inv['services']['supervisor']['programs'] ?? []) as $p) {
                $o[$p['program']] = implode(' | ', [trim((string)$p['command']), (string)($p['user'] ?? ''), (string)($p['directory'] ?? ''), 'numprocs=' . (int)($p['numprocs'] ?? 1)]);
            }
            return $o;
        };
        [$ms, $ss] = [$sup($m), $sup($s)];
        foreach ($ms as $name => $sig) {
            if (!isset($ss[$name])) {
                $diff[] = "Supervisor: falta el programa '{$name}' en el nodo.";
            } elseif ($ss[$name] !== $sig) {
                $diff[] = "Supervisor: el programa '{$name}' es distinto (comando/usuario/carpeta/procesos).";
            }
        }
        foreach (array_diff_key($ss, $ms) as $name => $_) {
            $extra[] = "Supervisor: el programa '{$name}' solo existe en el nodo.";
        }
        $checked[] = 'supervisor: ' . count($ms) . ' programas';

        // ── Unidades systemd propias ──
        $units = static fn(array $inv) => array_column($inv['services']['custom_units'] ?? [], 'exec', 'unit');
        [$mu, $su] = [$units($m), $units($s)];
        foreach ($mu as $u => $exec) {
            if (!array_key_exists($u, $su)) {
                $diff[] = "systemd: falta la unidad propia '{$u}' en el nodo.";
            } elseif ((string)$su[$u] !== (string)$exec) {
                $diff[] = "systemd: la unidad '{$u}' ejecuta algo distinto.";
            }
        }
        foreach (array_diff_key($su, $mu) as $u => $_) {
            $extra[] = "systemd: la unidad '{$u}' solo existe en el nodo.";
        }
        $checked[] = 'systemd: ' . count($mu) . ' unidades propias';

        // ── Cron (desactivado en el slave = presente) ──
        $cron = static function (array $inv): array {
            $o = [];
            foreach (($inv['cron']['entries'] ?? []) as $e) {
                $src = (string)$e['source'];
                if (!str_starts_with($src, 'crontab:')) {
                    $src = 'cron.d/' . preg_replace('/\.(disabled|musedock-off)$/', '', basename($src));
                }
                $o[$src . ' → ' . preg_replace('/\s+/', ' ', trim((string)$e['line']))] = true;
            }
            return $o;
        };
        [$mc, $sc] = [$cron($m), $cron($s)];
        foreach (array_diff_key($mc, $sc) as $k => $_) {
            $diff[] = "Cron: falta en el nodo: {$k}";
        }
        foreach (array_diff_key($sc, $mc) as $k => $_) {
            $extra[] = "Cron: solo en el nodo: {$k}";
        }
        $checked[] = 'cron: ' . count($mc) . ' tareas';

        // ── Webs del Caddyfile fuera del panel ──
        $sites = static function (array $inv): array {
            $o = [];
            foreach (($inv['sites']['caddyfile_sites'] ?? []) as $site) {
                if (($site['kind'] ?? '') === 'panel') {
                    continue;
                }
                foreach (($site['labels'] ?? []) as $l) {
                    $o[strtolower((string)$l)] = true;
                }
            }
            return $o;
        };
        [$mw, $sw] = [$sites($m), $sites($s)];
        // Webs del master guardadas aparte en el slave (config_mirror): se ponen al promover.
        $staged = [];
        foreach (($s['sites']['caddyfile_staged_sites'] ?? []) as $site) {
            foreach (($site['labels'] ?? []) as $l) {
                $staged[strtolower((string)$l)] = true;
            }
        }
        $stagedOk = array_intersect_key(array_diff_key($mw, $sw), $staged);
        if ($stagedOk) {
            $notes[] = 'Caddyfile: ' . count($stagedOk) . ' webs del master guardadas aparte en el nodo (se ponen al promover).';
        }
        foreach (array_diff_key($mw, $sw, $staged) as $l => $_) {
            $diff[] = "Caddyfile: falta la web '{$l}' en el nodo.";
        }
        foreach (array_diff_key($sw, $mw) as $l => $_) {
            $extra[] = "Caddyfile: la web '{$l}' solo existe en el nodo.";
        }
        $checked[] = 'Caddyfile: ' . count($mw) . ' webs';

        // ── UID de los usuarios de hosting ──
        $uid = self::uidDiffs($m, $s);
        array_push($diff, ...$uid['diff']);
        array_push($notes, ...$uid['notes']);
        array_push($checked, ...$uid['checked']);

        // ── PHP ──
        $mp = $m['runtime']['php'] ?? [];
        $sp = $s['runtime']['php'] ?? [];
        foreach ($mp as $ver => $info) {
            if (!isset($sp[$ver])) {
                $diff[] = "PHP: falta la versión {$ver} en el nodo.";
                continue;
            }
            $missing = array_diff((array)($info['extensions'] ?? []), (array)($sp[$ver]['extensions'] ?? []));
            if ($missing) {
                $diff[] = "PHP {$ver}: faltan extensiones en el nodo: " . implode(', ', $missing) . '.';
            }
        }
        $checked[] = 'PHP: ' . implode(', ', array_keys($mp));

        // ── Node / npm global / Composer ──
        $mn = (string)($m['runtime']['node'] ?? '');
        $sn = (string)($s['runtime']['node'] ?? '');
        if ($mn !== '' && $sn === '') {
            $diff[] = "Node: el master tiene {$mn} y el nodo no tiene Node.";
        } elseif ($mn !== '' && preg_replace('/^v(\d+).*/', '$1', $mn) !== preg_replace('/^v(\d+).*/', '$1', $sn)) {
            $diff[] = "Node: versión mayor distinta (master {$mn}, nodo {$sn}).";
        }
        // Los paquetes npm globales suelen ser herramientas de quien administra (no de la
        // app): se informan como nota, no como diferencia que bloquee.
        $npm = array_diff((array)($m['runtime']['npm_global'] ?? []), (array)($s['runtime']['npm_global'] ?? []));
        if ($npm) {
            $notes[] = 'npm global (herramientas, no suele afectar a las apps): faltan en el nodo: ' . implode(', ', $npm) . '.';
        }
        // `php` a secas (crons, scripts, Composer) usa la versión por defecto del
        // sistema: si difiere, tras un relevo los mismos crons corren con otro PHP.
        $mcli = (string)($m['runtime']['php_default_cli'] ?? '');
        $scli = (string)($s['runtime']['php_default_cli'] ?? '');
        if ($mcli !== '' && $scli !== '' && $mcli !== $scli) {
            $diff[] = "PHP por defecto distinto (master {$mcli}, nodo {$scli}): los crons y scripts que llaman a `php` correrían con otra versión tras un relevo. "
                . "En el nodo: update-alternatives --set php /usr/bin/php{$mcli}";
        }
        if (!empty($m['runtime']['composer']) && empty($s['runtime']['composer'])) {
            $diff[] = in_array('composer', (array)($s['runtime']['apt_manual'] ?? []), true)
                ? "Composer: está instalado en el nodo pero `composer --version` falla (PHP por defecto del nodo: " . ($scli ?: '?') . ')'
                : 'Composer: el nodo no lo tiene.';
        }
        $checked[] = 'Node/npm/Composer';

        // ── Paquetes relevantes ──
        $pk = static fn(array $inv) => array_values(array_filter((array)($inv['runtime']['apt_manual'] ?? []),
            static fn($p) => is_string($p) && preg_match(self::RELEVANT_PKG_RE, $p)));
        $missingPkgs = array_values(array_diff($pk($m), $pk($s)));
        if ($missingPkgs) {
            $diff[] = 'Paquetes: faltan en el nodo: ' . implode(', ', array_slice($missingPkgs, 0, 40)) . (count($missingPkgs) > 40 ? '…' : '') . '.';
        }
        $checked[] = 'paquetes relevantes (php, node, redis, postgresql, supervisor, imagemagick, ffmpeg…)';

        return ['missing_or_different' => $diff, 'only_on_node' => $extra, 'notes' => $notes, 'checked' => $checked];
    }

    /**
     * UID de los usuarios de hosting: master contra nodo. Las ACL se guardan ordenadas por UID:
     * si un mismo usuario tiene UID distinto en master y nodo, rsync -A (lsyncd) ve las ACL
     * distintas en cada ciclo y reenvía los mismos ficheros sin parar (CPU al 99 %, logs de GB).
     * Además, un usuario local del nodo en la banda de hosting (20000-59999) que no existe en
     * el master hará chocar el próximo UID libre. Entrada: inventarios (basta la sección 'sites').
     *
     * @return array{diff: string[], notes: string[], checked: string[]}
     */
    public static function uidDiffs(array $m, array $s): array
    {
        $diff = [];
        $notes = [];
        $checked = [];
        $mHu = (array)($m['sites']['hosting_uids'] ?? []);
        $sHu = $s['sites']['hosting_uids'] ?? null;
        if (!is_array($sHu)) {
            $notes[] = 'UID: el nodo no informa de los UID de sus usuarios (panel anterior); actualízalo para poder comprobarlos.';
            return ['diff' => $diff, 'notes' => $notes, 'checked' => $checked];
        }
        $bad = 0;
        foreach ($mHu as $user => $uid) {
            if (isset($sHu[$user]) && (int)$sHu[$user] !== (int)$uid) {
                $diff[] = "UID distinto: '{$user}' es {$uid} en el master y {$sHu[$user]} en el nodo "
                    . '(las ACL se ordenan por UID: lsyncd reenviará sus ficheros en cada ciclo).';
                $bad++;
            }
        }
        $mBand = (array)($m['sites']['band_users'] ?? []);
        // El panel da a cada hosting nuevo el menor UID libre de la banda: un usuario local del nodo
        // solo estorba si su UID está a punto de ser el siguiente (los lejanos no chocan en años).
        $horizon = ($mBand ? max($mBand) : SystemService::HOSTING_UID_MIN - 1) + 1000;
        foreach ((array)($s['sites']['band_users'] ?? []) as $user => $uid) {
            if (!isset($mBand[$user])) {
                if ((int)$uid > $horizon) {
                    continue;
                }
                $diff[] = "Usuario '{$user}' (UID {$uid}) solo existe en el nodo y ocupa la banda de hosting "
                    . "20000-59999 cerca de los UID en uso: puede chocar con un hosting nuevo del master. Muévelo fuera de la banda (p. ej. a 31000 o más).";
                $bad++;
            } elseif ((int)$mBand[$user] !== (int)$uid) {
                $diff[] = "UID distinto en la banda de hosting: '{$user}' es {$mBand[$user]} en el master y {$uid} en el nodo.";
                $bad++;
            }
        }
        $checked[] = 'UID de hosting: ' . count($mHu) . ' usuarios' . ($bad ? " ({$bad} diferencias)" : ' (iguales)');
        return ['diff' => $diff, 'notes' => $notes, 'checked' => $checked];
    }

    /**
     * ¿El nodo solo guarda copia de los ficheros (no replica ninguna base de datos) y por tanto no puede tomar el
     * mando? Ahí los UID distintos no estorban en un relevo y no se avisan. Sin datos del nodo: false (se avisa).
     */
    public static function isFileCopyOnly($health): bool
    {
        if (!is_array($health) || !isset($health['pg'], $health['mysql'])) {
            return false;
        }
        foreach ((array)$health['pg'] as $c) {
            if (!empty($c['in_recovery'])) {
                return false;
            }
        }
        return empty($health['mysql']['configured']) && empty($health['mysql']['is_slave']);
    }

    /**
     * En el master (cada ~30 min, desde cluster-worker): avisa —una vez por cada cambio de la
     * lista— de usuarios con UID distinto entre master y nodo web, o de usuarios locales del
     * nodo en la banda de hosting. Devuelve las diferencias encontradas.
     */
    public static function checkUidsAndAlert(): array
    {
        if (Settings::get('cluster_role', '') !== 'master') {
            return [];
        }
        $found = [];
        $copyOnly = false;
        $localOk = false;
        $local = [];
        try {
            $local = McpInventory::build('sites', false);
            $localOk = is_array($local['sites']['hosting_uids'] ?? null);
        } catch (\Throwable) {
        }
        if (!$localOk) {
            return [];
        }
        foreach (ClusterService::getWebNodes() as $node) {
            try {
                $r = ClusterService::callNode((int)$node['id'], 'POST', 'api/cluster/action', ['action' => 'clone-inventory', 'payload' => ['section' => 'sites']]);
                $inv = $r['data']['inventory'] ?? null;
                if (empty($r['ok']) || !is_array($inv)) {
                    continue; // nodo sin respuesta: de eso ya avisa node_down
                }
                $name = (string)($node['name'] ?? ('nodo ' . $node['id']));
                $diff = self::uidDiffs($local, $inv)['diff'];
                if ($diff) {
                    $h = ClusterService::callNode((int)$node['id'], 'POST', 'api/cluster/action', ['action' => 'role-switch-health', 'payload' => []]);
                    if (!empty($h['ok']) && self::isFileCopyOnly($h['data']['result'] ?? null)) {
                        $copyOnly = true;   // se sigue viendo en cluster_drift
                        continue;
                    }
                }
                foreach ($diff as $line) {
                    $found[] = "{$name}: {$line}";
                }
            } catch (\Throwable) {
            }
        }
        sort($found);
        $hash = $found ? md5(implode("\n", $found)) : '';
        if ($hash === Settings::get('uid_drift_hash', '')) {
            return $found;
        }
        Settings::set('uid_drift_hash', $hash);
        $host = trim((string)gethostname());
        if (!$found && $copyOnly) {
            return $found;  // no se han igualado: solo quedan los de una copia, que no se avisan
        }
        if (!$found) {
            NotificationService::send("UID de los hostings otra vez iguales en {$host}", "Los UID de los usuarios de hosting vuelven a coincidir entre este servidor y sus nodos.", 'uid_drift');
            return $found;
        }
        $msg = "Los usuarios de hosting de {$host} y los de sus nodos no tienen los mismos números (UID):\n\n  - "
            . implode("\n  - ", $found) . "\n\n"
            . "Por qué importa: las ACL de los ficheros se guardan ordenadas por UID. Con UID distintos, lsyncd cree que cada fichero cambia en cada ciclo y lo reenvía sin parar (CPU al 99 %, logs de GB al día). "
            . "Y en un relevo, los dueños numéricos de los ficheros no coincidirían.\n"
            . "Se avisa una vez por cada cambio de la lista.";
        NotificationService::send("UID de hostings distintos entre servidores en {$host}", $msg, 'uid_drift');
        return $found;
    }
}
