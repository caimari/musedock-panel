<?php
namespace MuseDockPanel\Services;

use MuseDockPanel\Settings;

/**
 * Vigila dos fallos que pasaban sin que nadie avisara:
 *  - un PostgreSQL que se cae y se recupera solo una y otra vez (systemd lo ve «activo» todo el rato);
 *  - una copia horaria de la BD del panel que se corta a medias (pg_dump falla dentro de una tubería y el cron no lo nota).
 *
 * Caso real (2026-12-30): una tabla corrupta tumbaba la BD del panel de Obelix 2.880 veces al día desde el 17-12. La
 * promoción automática falló por eso y a todas las copias les faltaban 11 de 44 tablas.
 *
 * Solo lee y avisa: no repara ni reinicia nada.
 */
final class PanelDbHealthService
{
    public const DUMP_END = 'PostgreSQL database dump complete';
    private const CHECK_EVERY = 1800;
    private const REMIND_EVERY = 43200;
    private const CRASH_THRESHOLD = 3;

    /** Reinicios internos por caída que hay en un trozo de log desde $since (marca de tiempo Unix). */
    public static function crashCount(string $log, int $since): int
    {
        $n = 0;
        foreach (explode("\n", $log) as $line) {
            if (!str_contains($line, 'all server processes terminated; reinitializing')) {
                continue;
            }
            if (preg_match('/^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)(?:\.\d+)? (\S+)/', $line, $m)) {
                $ts = strtotime($m[1] . ' ' . $m[2]);
                if ($ts !== false && $ts >= $since) {
                    $n++;
                }
            }
        }
        return $n;
    }

    /** ¿Qué le pasa a la última copia? null = nada. $tail son los últimos bytes del volcado ya descomprimido. */
    public static function backupProblem(?int $mtime, string $tail, int $now): ?string
    {
        if ($mtime === null) {
            return 'no hay ninguna copia horaria de la base de datos del panel';
        }
        if ($now - $mtime > 3 * 3600) {
            return 'la última copia de la base de datos del panel tiene ' . (int)floor(($now - $mtime) / 3600) . ' h';
        }
        return str_contains($tail, self::DUMP_END) ? null
            : 'la última copia de la base de datos del panel está INCOMPLETA (pg_dump se cortó): no serviría para restaurar';
    }

    /** Lo llama el cluster-worker cada minuto; comprueba cada media hora. Devuelve texto para el log ('' = nada). */
    public static function periodic(): string
    {
        $now = time();
        if ($now - (int)Settings::get('panel_db_health_at', '0') < self::CHECK_EVERY) {
            return '';
        }
        Settings::set('panel_db_health_at', (string)$now);

        $problems = [];
        foreach (PgClusterService::listClusters() as $c) {
            $log = "/var/log/postgresql/postgresql-{$c['version']}-{$c['cluster']}.log";
            if (!is_readable($log)) {
                continue;
            }
            $n = self::crashCount((string)shell_exec('tail -c 2000000 ' . escapeshellarg($log) . ' 2>/dev/null'), $now - 3600);
            if ($n >= self::CRASH_THRESHOLD) {
                $problems['crash-' . $c['key']] = "PostgreSQL {$c['key']} se ha caído y recuperado {$n} veces en la última hora (mira {$log}; una tabla corrupta lo provoca)";
            }
        }

        $files = array_filter(glob(dirname(__DIR__, 2) . '/storage/backups/panel-*.sql.gz') ?: [],
            static fn(string $f): bool => $now - (int)filemtime($f) >= 180);   // las recién empezadas aún se están escribiendo
        usort($files, static fn(string $a, string $b): int => filemtime($b) <=> filemtime($a));
        // Un panel sin la copia horaria configurada no recibe avisos de ella.
        if ($files || is_file('/etc/cron.d/musedock-backup')) {
            $last = $files[0] ?? null;
            $tail = $last !== null ? (string)shell_exec('gzip -dc ' . escapeshellarg($last) . ' 2>/dev/null | tail -c 400') : '';
            $p = self::backupProblem($last !== null ? (int)filemtime($last) : null, $tail, $now);
            if ($p !== null) {
                $problems['backup'] = $p;
            }
        }

        if (!$problems) {
            Settings::set('panel_db_health_alert', '');
            return '';
        }
        $keys = implode(',', array_keys($problems));
        $prev = json_decode((string)Settings::get('panel_db_health_alert', ''), true) ?: [];
        if (($prev['keys'] ?? '') !== $keys || $now - (int)($prev['at'] ?? 0) >= self::REMIND_EVERY) {
            Settings::set('panel_db_health_alert', json_encode(['keys' => $keys, 'at' => $now]));
            NotificationService::send('Base de datos con problemas en ' . gethostname(),
                '- ' . implode("\n- ", $problems)
                . "\n\nImporta aunque todo parezca funcionar: si a este servidor le toca tomar el mando, puede fallar.");
        }
        return implode(' | ', $problems);
    }
}
