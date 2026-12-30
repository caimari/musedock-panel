#!/usr/bin/env php
<?php
/**
 * MuseDock Panel — Fallos del relevo del 2026-12-30 (standalone, sin PHPUnit).
 *
 * Solo lógica y ficheros temporales: no usa la base de datos ni llama a otros nodos.
 *
 * Usage: php tests/failover_20261230_test.php
 */
define('PANEL_ROOT', dirname(__DIR__));
spl_autoload_register(function ($class) {
    $prefix = 'MuseDockPanel\\';
    if (strncmp($prefix, $class, strlen($prefix)) !== 0) return;
    $file = PANEL_ROOT . '/app/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (file_exists($file)) require $file;
});

use MuseDockPanel\Services\ClusterService as C;
use MuseDockPanel\Services\FailoverSafetyService as S;
use MuseDockPanel\Services\FileSyncService as F;
use MuseDockPanel\Services\PanelDbHealthService as H;

$pass = 0; $fail = 0;
function ok(string $n, bool $c, string $d = '') { global $pass, $fail;
    if ($c) { $pass++; echo "  ✓ {$n}\n"; }
    else    { $fail++; echo "  ✗ {$n}" . ($d !== '' ? " — {$d}" : '') . "\n"; } }
function section(string $t) { echo "\n{$t}\n"; }

section('1. Copia de ficheros: lo que se manda al otro nodo');
ok('activada se manda activada', F::enabledForPeer('1', '0') === '1');
ok('apagada por el relevo se manda ACTIVADA (el fallo)', F::enabledForPeer('0', '1') === '1');
ok('apagada a propósito se manda apagada', F::enabledForPeer('0', '0') === '0');
ok('sin configurar se manda apagada', F::enabledForPeer('', '') === '0');

section('2. Preguntar al otro panel por internet si la VPN no va');
$servers = [
    ['name' => 'mortadelo', 'ip' => '207.180.246.223', 'enabled' => true],
    ['name' => 'filemon', 'ip' => '213.201.21.154', 'enabled' => true],
    ['name' => 'apagado', 'ip' => '203.0.113.9', 'enabled' => false],
    ['name' => 'raro', 'ip' => 'no-es-ip', 'enabled' => true],
    ['name' => 'repetido', 'ip' => '213.201.21.154', 'enabled' => true],
];
$u = S::publicPanelUrls($servers, ['10.10.70.1', '207.180.246.223'], 'https://10.10.70.154:8444');
ok('solo el otro, sin repetir, ni desactivados ni inválidos', $u === ['https://213.201.21.154:8444'], json_encode($u));
ok('usa el puerto del panel del nodo', S::publicPanelUrls([$servers[1]], [], 'https://10.10.70.154:9443') === ['https://213.201.21.154:9443']);
ok('no repite la dirección que ya falló', S::publicPanelUrls([$servers[1]], [], 'https://213.201.21.154:8444') === []);
ok('nunca sin cifrar', S::publicPanelUrls([$servers[1]], [], 'http://10.10.70.154:8444') === []);

section('3. Nombre del antiguo master para reservarle el registro');
ok('hostname completo', C::walSlotLabel('mortadelo.screenart.es', 'x') === 'mortadelo');
ok('sin hostname (el nodo está caído): del nombre registrado', C::walSlotLabel('', 'mortadelo (10.10.70.1)') === 'mortadelo');
ok('nombre con mayúsculas', C::walSlotLabel('', 'Filemon (154)') === 'filemon');
ok('nombre registrado como dominio', C::walSlotLabel('', 'asterisk.musedock.com') === 'asterisk');
ok('un nombre que es una IP no vale', C::walSlotLabel('', '10.10.70.1') === '');
ok('sin nada no inventa', C::walSlotLabel('', '') === '');

section('4. Una sola conversión a la vez');
$dir = sys_get_temp_dir() . '/fo-test-' . getmypid();
mkdir($dir);
$a = S::acquireLock('demote', $dir);
$b = S::acquireLock('demote', $dir);
ok('la primera entra', is_resource($a));
ok('la segunda no', $b === false);
$otro = S::acquireLock('stale', $dir);
ok('otro bloqueo distinto no estorba', is_resource($otro));
S::releaseLock($a);
$c = S::acquireLock('demote', $dir);
ok('al soltar, entra otra', is_resource($c));
// Un programa lanzado con el bloqueo puesto (p. ej. PostgreSQL) no debe heredarlo y dejarlo bloqueado para siempre
$p = proc_open(['sleep', '3'], [], $pipes);
S::releaseLock($c, false);
$d = S::acquireLock('demote', $dir);
ok('un proceso hijo no se queda con el bloqueo', is_resource($d));
proc_terminate($p);
S::releaseLock($d);
S::releaseLock($otro);
array_map('unlink', glob("{$dir}/*"));
rmdir($dir);

section('5. PostgreSQL que se cae una y otra vez');
$log = "2026-12-30 00:35:32.526 UTC [1131] LOG:  all server processes terminated; reinitializing\n"
    . "2026-12-30 00:36:02.033 UTC [1131] LOG:  all server processes terminated; reinitializing\n"
    . "2026-12-29 10:00:00.000 UTC [1131] LOG:  all server processes terminated; reinitializing\n"
    . "2026-12-30 00:36:02.291 UTC [1131] LOG:  database system is ready to accept connections\n";
ok('cuenta solo las recientes', H::crashCount($log, strtotime('2026-12-30 00:00:00 UTC')) === 2);
ok('un arranque normal no cuenta', H::crashCount("2026-12-30 00:36:02.291 UTC [1] LOG:  database system is ready to accept connections\n", 0) === 0);

section('6. Copia de seguridad del panel');
$now = 1798600000;
ok('completa y reciente: nada que decir', H::backupProblem($now - 600, "--\n-- PostgreSQL database dump complete\n--\n", $now) === null);
ok('cortada: avisa', str_contains((string)H::backupProblem($now - 600, "\\.\n\n\n", $now), 'INCOMPLETA'));
ok('vieja: avisa', H::backupProblem($now - 5 * 3600, '-- PostgreSQL database dump complete', $now) !== null);
ok('ninguna: avisa', H::backupProblem(null, '', $now) !== null);

echo "\n{$pass} bien, {$fail} mal\n";
exit($fail ? 1 : 0);
