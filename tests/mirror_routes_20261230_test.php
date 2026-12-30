#!/usr/bin/env php
<?php
/**
 * MuseDock Panel — Qué rutas del Caddyfile del master se ponen al tomar el mando (standalone, sin PHPUnit).
 *
 * Solo lógica: no habla con Caddy ni con la base de datos.
 *
 * Usage: php tests/mirror_routes_20261230_test.php
 */
define('PANEL_ROOT', dirname(__DIR__));
spl_autoload_register(function ($class) {
    $prefix = 'MuseDockPanel\\';
    if (strncmp($prefix, $class, strlen($prefix)) !== 0) return;
    $file = PANEL_ROOT . '/app/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (file_exists($file)) require $file;
});
use MuseDockPanel\Services\ConfigMirrorService as C;

$pass = 0; $fail = 0;
function ok(string $n, bool $c) { global $pass, $fail; if ($c) { $pass++; echo "  ✓ {$n}\n"; } else { $fail++; echo "  ✗ {$n}\n"; } }
function live(?string $id, array $hosts): array { return ($id === null ? [] : ['@id' => $id]) + ['match' => [['host' => $hosts]]]; }
function site(array $hosts, array $needs = ['/run/grande.sock']): array { return ['id' => 'cfmirror-x', 'hosts' => $hosts, 'wild' => str_starts_with($hosts[0], '*.'), 'needs' => $needs]; }
$yes = fn($p) => true; $no = fn($p) => false;

echo "Lo que necesita una ruta\n";
$route = ['match' => [['host' => ['a.com']]], 'handle' => [['handler' => 'subroute', 'routes' => [
    ['handle' => [['handler' => 'vars', 'root' => '/var/www/a']]],
    ['handle' => [['handler' => 'reverse_proxy', 'upstreams' => [['dial' => 'unix//run/php/a.sock'], ['dial' => '127.0.0.1:80']]]]],
    ['handle' => [['handler' => 'vars', 'root' => '{env.X}']]]]]]];
ok('socket y carpeta, sin puertos ni variables', C::routeNeeds($route) === ['/var/www/a', '/run/php/a.sock']);

echo "Elegir rutas\n";
$h = [live('hosting-musedockcom', ['musedock.com'])];
$r = C::pickRoutes([site(['musedock.com'])], $h, $yes);
ok('manda la del master sobre la del hosting (30-12)', count($r['routes']) === 1 && $r['overrides'] === ['musedock.com'] && $r['served'] === []);
$r = C::pickRoutes([site(['musedock.com'])], $h, $no);
ok('si aquí no existe su socket, sigue la del hosting y se dice', $r['routes'] === [] && $r['served'] === ['musedock.com'] && count($r['kept']) === 1);
$r = C::pickRoutes([site(['tenant.com'])], [live('route_tenant_com', ['tenant.com'])], $yes);
ok('la de otra aplicación no se toca', $r['routes'] === [] && $r['served'] === ['tenant.com'] && $r['kept'] === []);
$r = C::pickRoutes([site(['musedock.com'])], [live(null, ['musedock.com']), ...$h], $yes);
ok('si ya hay delante una propia del Caddyfile, nada', $r['routes'] === []);
$r = C::pickRoutes([site(['musedock.com'])], [live('cfmirror-musedock-com', ['musedock.com']), ...$h], $yes);
ok('repetir el relevo la actualiza', count($r['routes']) === 1);
$r = C::pickRoutes([site(['a.com', 'b.com'])], [live('hosting-a', ['a.com']), live('route_b', ['b.com'])], $yes);
ok('mezcla con otra aplicación: no se tapa', $r['routes'] === [] && $r['overrides'] === []);
$r = C::pickRoutes([site(['nueva.com']), site(['*.musedock.com'])], $h, $no);
ok('lo que falta se mete como siempre', count($r['routes']) === 2 && $r['overrides'] === []);
$r = C::pickRoutes([site(['*.a.com'])], [live('hosting-a', ['*.a.com'])], $yes);
ok('un comodín no pasa delante', $r['routes'] === []);
$r = C::pickRoutes([site(['MuseDock.com'])], $h, $yes);
ok('mayúsculas da igual', $r['overrides'] === ['MuseDock.com']);

echo "\n{$pass} bien, {$fail} mal\n";
exit($fail ? 1 : 0);
