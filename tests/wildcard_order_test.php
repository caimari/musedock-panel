<?php
/** Orden de las rutas de Caddy: un comodín no puede tapar la web de un nombre concreto. Uso: php tests/wildcard_order_test.php */
require dirname(__DIR__) . '/app/Services/DomainAliasService.php';

use MuseDockPanel\Services\DomainAliasService as D;

$bad = 0;
$n = 0;
function check(string $t, bool $c): void
{
    global $bad, $n;
    $n++;
    $bad += $c ? 0 : 1;
    echo ($c ? '  ok  ' : '  MAL ') . $t . "\n";
}
$r = static fn(string $id, array $hosts) => json_decode(json_encode(
    ['@id' => $id, 'handle' => [['handler' => 'x', 'vacio' => new stdClass()]]] + ($hosts ? ['match' => [['host' => $hosts]]] : [])
));
$ids = static fn(?array $l) => $l === null ? null : implode(',', array_map(static fn($x) => $x->{'@id'}, $l));

check('web tapada → comodín detrás', $ids(D::wildcardsLast([$r('a', ['a.com']), $r('w', ['*.m.com']), $r('b', ['b.com']), $r('f', ['f.m.com']), $r('c', ['c.com'])])) === 'a,b,f,w,c');
check('ya ordenado → no se toca', D::wildcardsLast([$r('f', ['f.m.com']), $r('w', ['*.m.com'])]) === null);
check('la atiende antes otra ruta → no se toca', D::wildcardsLast([$r('red', ['f.m.com']), $r('w', ['*.m.com']), $r('f', ['f.m.com'])]) === null);
check('otro dominio o más niveles → no se toca', D::wildcardsLast([$r('w', ['*.m.com']), $r('x', ['f.n.com']), $r('y', ['a.b.m.com']), $r('z', ['m.com'])]) === null);
check('no pasa por detrás de una ruta para cualquier nombre', D::wildcardsLast([$r('w', ['*.m.com']), $r('todo', []), $r('f', ['f.m.com'])]) === null);
check('dos comodines', $ids(D::wildcardsLast([$r('w1', ['*.m.com']), $r('w2', ['*.n.com']), $r('f', ['f.m.com']), $r('g', ['g.n.com'])])) === 'f,w1,g,w2');
$l = D::wildcardsLast([$r('w', ['*.m.com']), $r('f', ['f.m.com'])]);
check('repetir no cambia nada y los {} siguen siendo {}', D::wildcardsLast($l) === null && str_contains(json_encode($l), '"vacio":{}'));
echo $bad ? "\n{$bad} de {$n} MAL\n" : "\nTodo correcto: {$n} comprobaciones\n";
exit($bad ? 1 : 0);
