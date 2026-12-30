<?php
/**
 * Copia los hilos de Claude Code y Codex del master a sus réplicas (ver AiThreadsSyncService).
 * Lo lanza cluster-worker cada 5 minutos si está activado; también se puede ejecutar a mano.
 *
 * Uso (como root):
 *   php bin/ai-threads-sync.php            copia lo nuevo (el índice de Codex, una vez por hora)
 *   php bin/ai-threads-sync.php --all      también el índice de Codex, ya
 *   php bin/ai-threads-sync.php enable|disable
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';

use MuseDockPanel\Services\AiThreadsSyncService;
use MuseDockPanel\Settings;

if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
    fwrite(STDERR, "Hay que ejecutarlo como root.\n");
    exit(1);
}
$arg = $argv[1] ?? '';
if ($arg === 'enable' || $arg === 'disable') {
    Settings::set('ai_threads_sync', $arg === 'enable' ? '1' : '0');
    echo 'Copia de hilos: ' . ($arg === 'enable' ? 'activada' : 'desactivada') . "\n";
    exit(0);
}
$r = AiThreadsSyncService::run($arg === '--all');
$log = PANEL_ROOT . '/storage/logs/ai-threads-sync.log';
if (is_file($log) && filesize($log) > 1048576) {
    rename($log, $log . '.1');
}
foreach ($r['lines'] as $l) {
    $l = '[' . date('Y-m-d H:i:s') . '] ' . $l . "\n";
    echo $l;
    file_put_contents($log, $l, FILE_APPEND);
}
if (!$r['ok']) {
    AiThreadsSyncService::warnIfStale(implode(' | ', array_slice($r['lines'], 0, 5)));
}
exit($r['ok'] ? 0 : 1);
