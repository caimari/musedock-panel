<?php
/** De qué nodos se avisa por UID distintos. Uso: php tests/uid_alert_nodes_test.php */
require dirname(__DIR__) . '/app/Services/ClusterDriftService.php';

use MuseDockPanel\Services\ClusterDriftService as C;

$bad = 0;
$n = 0;
function check(string $t, bool $c): void { global $bad, $n; $n++; $bad += $c ? 0 : 1; echo ($c ? '  ok  ' : '  MAL ') . $t . "\n"; }
$my = ['configured' => false, 'is_slave' => false];

check('solo ficheros, con PostgreSQL propio → no se avisa', C::isFileCopyOnly(['pg' => ['16/main' => ['in_recovery' => false]], 'mysql' => $my]));
check('solo ficheros, sin PostgreSQL → no se avisa', C::isFileCopyOnly(['pg' => [], 'mysql' => $my]));
check('réplica de PostgreSQL → se avisa', !C::isFileCopyOnly(['pg' => ['a' => ['in_recovery' => false], 'b' => ['in_recovery' => true, 'streaming' => false]], 'mysql' => $my]));
check('réplica de MariaDB → se avisa', !C::isFileCopyOnly(['pg' => [], 'mysql' => ['configured' => false, 'is_slave' => true]]));
check('MariaDB configurada pero parada → se avisa', !C::isFileCopyOnly(['pg' => [], 'mysql' => ['configured' => true, 'error' => 'parado']]));
check('sin datos del nodo → se avisa', !C::isFileCopyOnly(null) && !C::isFileCopyOnly([]) && !C::isFileCopyOnly(['pg' => []]));
echo $bad ? "\n{$bad} de {$n} MAL\n" : "\nTodo correcto: {$n} comprobaciones\n";
exit($bad ? 1 : 0);
