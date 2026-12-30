<?php
/** Copia de hilos de Claude/Codex: qué se copia y cómo se coloca el índice en la réplica. Uso: php tests/ai_threads_sync_test.php */
require dirname(__DIR__) . '/app/Services/AiThreadsSyncService.php';

use MuseDockPanel\Services\AiThreadsSyncService as A;

$bad = 0;
$n = 0;
function check(string $t, bool $c): void
{
    global $bad, $n;
    $n++;
    $bad += $c ? 0 : 1;
    echo ($c ? '  ok  ' : '  MAL ') . $t . "\n";
}
$tmp = sys_get_temp_dir() . '/hilos-' . getmypid();
$h = "{$tmp}/web";
mkdir("{$h}/.claude/projects", 0700, true);
mkdir("{$h}/.codex/.sync-in", 0700, true);
mkdir("{$tmp}/fuera", 0700);
symlink("{$tmp}/fuera", "{$h}/.codex/sessions");

echo "Qué se copia\n";
check('la carpeta de hilos, sí', in_array('.claude/projects', A::pathsOf($h), true));
check('lo que no existe, no', !in_array('.claude/file-history', A::pathsOf($h), true));
check('un enlace a otro sitio, no', !in_array('.codex/sessions', A::pathsOf($h), true));
check('nada de credenciales, ajustes, cola ni logs', !preg_match('/cred|auth|config|settings|queue|logs/', implode(' ', array_merge(A::PATHS, A::DATABASES))));

echo "Colocar el índice en la réplica\n";
$in = "{$h}/.codex/.sync-in";
$run = static function () use ($in): int {
    exec('sh -c ' . escapeshellarg(A::placeScript($in)), $o, $rc);
    clearstatcache();
    return $rc;
};
$put = static function (string $f, string $txt, int $ago): void {
    file_put_contents($f, $txt);
    touch($f, time() - $ago);
};
$db = "{$h}/.codex/state_5.sqlite";
$put("{$in}/state_5.sqlite", 'nuevo', 100);
check('no había → se pone', $run() === 0 && file_get_contents($db) === 'nuevo' && filemtime($db) === filemtime("{$in}/state_5.sqlite"));
$put($db, 'viejo', 500);
$put("{$db}-wal", 'resto', 500);
check('más viejo → se cambia, sin restos del anterior', $run() === 0 && file_get_contents($db) === 'nuevo' && !file_exists("{$db}-wal"));
$put($db, 'trabajo de aquí', 10);
check('más nuevo → no se pisa', $run() === 0 && file_get_contents($db) === 'trabajo de aquí');
$put($db, 'viejo', 500);
$put("{$db}-wal", 'cambios recientes', 10);
check('cambios recientes sin volcar → no se pisa', $run() === 0 && file_get_contents($db) === 'viejo' && file_exists("{$db}-wal"));

exec('rm -rf ' . escapeshellarg($tmp));
echo $bad ? "\n{$bad} de {$n} MAL\n" : "\nTodo correcto: {$n} comprobaciones\n";
exit($bad ? 1 : 0);
