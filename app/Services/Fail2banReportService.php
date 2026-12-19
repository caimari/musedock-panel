<?php
namespace MuseDockPanel\Services;

use MuseDockPanel\Settings;

/**
 * Ataques que fail2ban ha visto y bloqueado: para consultarlos (MCP security_attacks) y
 * para el informe de seguridad (por la noche, correo y Telegram).
 *
 * Lee el registro de fail2ban (/var/log/fail2ban.log y sus rotados, también .gz) y el estado actual
 * (fail2ban-client). Por jail: bloqueos, intentos fallidos ("Found"), IPs distintas, las
 * que más insisten y las bloqueadas ahora. Solo lectura.
 *
 * Informe: cada N días (Ajustes → Avisos, por defecto 7; 1 = diario). Lo manda el servidor
 * que manda (o uno solo), con sus datos y los de sus
 * nodos (acción de cluster fail2ban-report), para no recibir uno por servidor. Tipo de
 * aviso 'security_report' (activo por defecto; se silencia en Ajustes → Avisos).
 */
final class Fail2banReportService
{
    /** Hora (UTC) a partir de la cual se manda el informe. */
    private const REPORT_HOUR_UTC = 21;

    /** Máximo de horas que se pueden resumir (28 días, lo que suele guardar logrotate). */
    public const MAX_HOURS = 672;

    public static function installed(): bool
    {
        return trim((string)shell_exec('command -v fail2ban-client 2>/dev/null')) !== '';
    }

    /** Resumen de las últimas $hours horas de ESTE servidor. */
    public static function summary(int $hours = 24, int $top = 10): array
    {
        $hours = max(1, min(self::MAX_HOURS, $hours));
        $host = (string)(Settings::get('panel_hostname', '') ?: gethostname());
        if (!self::installed()) {
            return ['host' => $host, 'installed' => false];
        }
        $since = time() - $hours * 3600;
        $jails = [];
        $ipBans = [];
        $ipFound = [];
        foreach (glob('/var/log/fail2ban.log*') ?: [] as $f) {
            if ((int)@filemtime($f) < $since) {
                continue;   // rotado anterior al periodo
            }
            $fh = @gzopen($f, 'r');   // lee igual los comprimidos y los que no
            if (!$fh) {
                continue;
            }
            while (($l = gzgets($fh)) !== false) {
                if (!preg_match('/^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)\S*\s.*?\[([^\]]+)\]\s+(Ban|Found|Unban)\s+(\S+)/', $l, $m)) {
                    continue;
                }
                $ts = strtotime($m[1]);
                if ($ts === false || $ts < $since) {
                    continue;
                }
                [$jail, $what, $ip] = [$m[2], $m[3], $m[4]];
                $jails[$jail] ??= ['bans' => 0, 'attempts' => 0, 'ips' => []];
                if ($what === 'Ban') {
                    $jails[$jail]['bans']++;
                    $ipBans[$ip] = ($ipBans[$ip] ?? 0) + 1;
                } elseif ($what === 'Found') {
                    $jails[$jail]['attempts']++;
                    $ipFound[$ip] = ($ipFound[$ip] ?? 0) + 1;
                }
                if ($what !== 'Unban') {
                    $jails[$jail]['ips'][$ip] = ($jails[$jail]['ips'][$ip] ?? 0) + 1;
                }
            }
            gzclose($fh);
        }

        // Bloqueadas ahora.
        $bannedNow = [];
        preg_match('/Jail list:\s*(.+)$/m', (string)shell_exec('fail2ban-client status 2>&1'), $jm);
        foreach (array_filter(array_map('trim', explode(',', $jm[1] ?? ''))) as $j) {
            preg_match('/Banned IP list:\s*(.*)$/m', (string)shell_exec('fail2ban-client status ' . escapeshellarg($j) . ' 2>&1'), $bm);
            $list = array_values(array_filter(preg_split('/\s+/', trim($bm[1] ?? '')) ?: []));
            if ($list) {
                $bannedNow[$j] = $list;
            }
            $jails[$j] ??= ['bans' => 0, 'attempts' => 0, 'ips' => []];
        }

        $out = [];
        $tot = ['bans' => 0, 'attempts' => 0, 'ips' => 0, 'banned_now' => 0];
        $allIps = [];
        foreach ($jails as $j => $d) {
            arsort($d['ips']);
            $out[$j] = ['bans' => $d['bans'], 'attempts' => $d['attempts'], 'distinct_ips' => count($d['ips']),
                'banned_now' => count($bannedNow[$j] ?? []), 'top_ips' => array_slice($d['ips'], 0, 5, true)];
            $tot['bans'] += $d['bans'];
            $tot['attempts'] += $d['attempts'];
            $tot['banned_now'] += count($bannedNow[$j] ?? []);
            $allIps += $d['ips'];
        }
        $tot['ips'] = count($allIps);
        ksort($out);
        $topIps = [];
        foreach (array_keys($allIps) as $ip) {
            $topIps[$ip] = ['bans' => $ipBans[$ip] ?? 0, 'attempts' => $ipFound[$ip] ?? 0];
        }
        uasort($topIps, static fn($a, $b) => [$b['bans'], $b['attempts']] <=> [$a['bans'], $a['attempts']]);
        return ['host' => $host, 'installed' => true, 'hours' => $hours, 'totals' => $tot, 'jails' => $out,
            'top_ips' => array_slice($topIps, 0, max(1, $top), true), 'banned_now' => $bannedNow];
    }

    /** Este servidor y, si manda, sus nodos (por la API del cluster). */
    public static function clusterSummaries(int $hours = 24): array
    {
        $all = [self::summary($hours)];
        if (Settings::get('cluster_role', 'standalone') === 'master') {
            foreach (ClusterService::getActiveNodes() as $n) {
                try {
                    $r = ClusterService::callNode((int)$n['id'], 'POST', 'api/cluster/action', ['action' => 'fail2ban-report', 'payload' => ['hours' => $hours]]);
                    $all[] = !empty($r['ok']) && is_array($r['data']['report'] ?? null)
                        ? $r['data']['report']
                        : ['host' => (string)$n['name'], 'error' => (string)($r['data']['error'] ?? $r['error'] ?? 'sin respuesta')];
                } catch (\Throwable $e) {
                    $all[] = ['host' => (string)$n['name'], 'error' => $e->getMessage()];
                }
            }
        }
        return $all;
    }

    /** Texto del informe (correo y Telegram). */
    public static function reportText(array $summaries, int $days = 1): string
    {
        $lines = [];
        foreach ($summaries as $s) {
            $h = (string)($s['host'] ?? '?');
            if (!empty($s['error'])) {
                $lines[] = "■ {$h}: no se pudo consultar ({$s['error']})";
                continue;
            }
            if (empty($s['installed'])) {
                $lines[] = "■ {$h}: fail2ban no está instalado";
                continue;
            }
            $t = $s['totals'];
            $lines[] = "■ {$h}: {$t['bans']} bloqueos, {$t['attempts']} intentos fallidos de {$t['ips']} IPs; bloqueadas ahora: {$t['banned_now']}";
            foreach ($s['jails'] as $j => $d) {
                if ($d['bans'] || $d['attempts'] || $d['banned_now']) {
                    $lines[] = "   · {$j}: {$d['bans']} bloqueos, {$d['attempts']} intentos, {$d['distinct_ips']} IPs" . ($d['banned_now'] ? ", {$d['banned_now']} bloqueadas ahora" : '');
                }
            }
            $top = array_slice($s['top_ips'] ?? [], 0, 5, true);
            if ($top) {
                $lines[] = '   Las que más insisten: ' . implode(', ', array_map(static fn($ip, $v) => "{$ip} ({$v['bans']}b/{$v['attempts']}i)", array_keys($top), $top));
            }
        }
        $period = $days <= 1 ? 'las últimas 24 h' : "los últimos {$days} días";
        return "Ataques vistos y bloqueados por fail2ban en {$period}:\n\n" . implode("\n", $lines)
            . "\n\nb = bloqueos, i = intentos fallidos. No hay que hacer nada: fail2ban ya bloqueó a quien insistía. "
            . "Si una IP propia aparece bloqueada, desbloquéala (MCP fail2ban_manage).";
    }

    /**
     * Configuración de fail2ban del panel (config/fail2ban) al día en /etc/fail2ban, como
     * hace update.sh: un servidor que recibe la versión nueva sin pasar por update.sh
     * (p. ej. el que publica) se quedaba con las jaulas viejas. Copia lo que cambió, prueba
     * la configuración (fail2ban-client -t) y recarga; si la prueba falla, deja lo de antes.
     */
    public static function syncPanelConfig(): string
    {
        $src = (defined('PANEL_ROOT') ? PANEL_ROOT : '/opt/musedock-panel') . '/config/fail2ban';
        if (!self::installed() || !is_dir($src) || !is_dir('/etc/fail2ban')) {
            return '';
        }
        $map = [];
        foreach (['filter.d', 'action.d', 'fail2ban.d'] as $d) {
            foreach (glob("{$src}/{$d}/*.conf") ?: [] as $f) {
                $map[$f] = "/etc/fail2ban/{$d}/" . basename($f);
            }
        }
        if (is_file("{$src}/musedock.conf")) {
            $map["{$src}/musedock.conf"] = '/etc/fail2ban/jail.d/musedock.conf';
        }
        $changed = [];
        $restart = false;
        $backup = [];
        foreach ($map as $from => $to) {
            $new = (string)@file_get_contents($from);
            $old = is_file($to) ? (string)@file_get_contents($to) : null;
            if ($old === $new) {
                continue;
            }
            @mkdir(dirname($to), 0755, true);
            $backup[$to] = $old;
            if (@file_put_contents($to, $new) === false) {
                continue;
            }
            $changed[] = str_replace('/etc/fail2ban/', '', $to);
            $restart = $restart || str_contains($to, '/fail2ban.d/');
        }
        if (!$changed) {
            return '';
        }
        exec('fail2ban-client -t >/dev/null 2>&1', $o, $rc);
        if ($rc !== 0) {
            foreach ($backup as $to => $old) {
                $old === null ? @unlink($to) : @file_put_contents($to, $old);
            }
            LogService::log('fail2ban', 'sync', 'Configuración nueva del panel no pasó la prueba; se deja la anterior: ' . implode(', ', $changed));
            return 'configuración de fail2ban del panel NO aplicada (no pasó la prueba): ' . implode(', ', $changed);
        }
        // dbpurgeage (fail2ban.d) es del servidor: solo se aplica reiniciando. Los
        // bloqueos vigentes se restauran desde su base de datos al arrancar.
        shell_exec($restart ? 'systemctl restart fail2ban 2>&1' : 'fail2ban-client reload 2>&1');
        LogService::log('fail2ban', 'sync', 'Configuración del panel aplicada: ' . implode(', ', $changed));
        return 'configuración de fail2ban del panel aplicada: ' . implode(', ', $changed);
    }

    /** ¿Toca ya? $last y $today en formato Y-m-d; $days = cada cuántos días. */
    public static function isDue(string $last, string $today, int $days): bool
    {
        if ($last === '') {
            return true;
        }
        $a = strtotime($last . ' UTC');
        $b = strtotime($today . ' UTC');
        if ($a === false || $b === false) {
            return true;
        }
        return intdiv($b - $a, 86400) >= max(1, $days);
    }

    public static function subject(int $days, int $bans, int $tries): string
    {
        $name = match (true) {
            $days <= 1 => 'Informe diario de seguridad',
            $days === 7 => 'Informe semanal de seguridad',
            default => "Informe de seguridad ({$days} días)",
        };
        return "{$name}: {$bans} bloqueos, {$tries} intentos";
    }

    /** cluster-worker: el informe, cada N días, a partir de las 21:00 UTC. */
    public static function maybeSend(): string
    {
        if (Settings::get('cluster_role', 'standalone') === 'slave') {
            return '';   // lo manda el que manda, con los datos de este
        }
        $today = gmdate('Y-m-d');
        $days = AlertPolicyService::securityReportDays();
        if ((int)gmdate('G') < self::REPORT_HOUR_UTC || !self::isDue(Settings::get('fail2ban_report_sent', ''), $today, $days)) {
            return '';
        }
        Settings::set('fail2ban_report_sent', $today);
        if (AlertPolicyService::muted('security_report')) {
            return '';
        }
        $sum = self::clusterSummaries($days * 24);
        $bans = array_sum(array_map(static fn($s) => (int)($s['totals']['bans'] ?? 0), $sum));
        $tries = array_sum(array_map(static fn($s) => (int)($s['totals']['attempts'] ?? 0), $sum));
        NotificationService::send(self::subject($days, $bans, $tries), self::reportText($sum, $days), 'security_report');
        return "informe de seguridad enviado ({$days} días: {$bans} bloqueos, {$tries} intentos)";
    }
}
