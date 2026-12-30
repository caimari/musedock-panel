#!/usr/bin/env php
<?php
/**
 * Una caída = un aviso al ocurrir y otro al terminar (IncidentService). Simula caídas completas con el reloj, los
 * ajustes y los nodos falsos: NO usa la base de datos, NO llama a otros servidores y NO envía nada.
 *
 * Usage: php tests/incident_test.php
 */
namespace MuseDockPanel {
    final class Settings {
        public static array $v = [];
        public static function get(string $k, string $d = ''): string { return self::$v[$k] ?? $d; }
        public static function set(string $k, string $x): void { self::$v[$k] = $x; }
    }
    final class Database {
        public static function fetchAll(string $q, array $p = []): array { return []; }
    }
}
namespace MuseDockPanel\Services {
    final class LogService { public static array $l = []; public static function log($a, $t = null, $d = null): void { self::$l[] = "$a|$t|$d"; } }
    final class ClusterService {
        public static array $down = [];
        public static array $nodes = [['id' => 1, 'name' => 'uno (10.0.0.1)', 'api_url' => 'https://10.0.0.1:8444'], ['id' => 3, 'name' => 'tres', 'api_url' => 'https://10.0.0.3:8444']];
        public static function getUnreachableNodes(int $m = 5): array { return array_values(array_filter(self::$nodes, static fn($n) => in_array($n['name'], self::$down, true))); }
        public static function getNodes(): array { return self::$nodes; }
    }
    final class FailoverService { public static function getServers(): array { return []; } }
    final class RoleSwitchService {
        public static array $bad = [];
        public static function preflight(int $id): array { return ['ok' => !self::$bad, 'checks' => array_map(static fn($b) => ['name' => $b, 'ok' => false, 'detail' => 'x', 'blocking' => true], self::$bad)]; }
    }
}
namespace {
define('PANEL_ROOT', sys_get_temp_dir() . '/incident-test-' . getmypid());   // ni la carpeta de avisos real
mkdir(PANEL_ROOT . '/storage', 0700, true);
spl_autoload_register(function ($class) {
    $prefix = 'MuseDockPanel\\';
    if (strncmp($prefix, $class, strlen($prefix)) !== 0) return;
    $file = dirname(__DIR__) . '/app/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (file_exists($file)) require $file;
});

use MuseDockPanel\Settings as Cfg;
use MuseDockPanel\Services\ClusterService as C;
use MuseDockPanel\Services\IncidentService as I;
use MuseDockPanel\Services\NotificationDigestService as D;
use MuseDockPanel\Services\NotificationService as N;
use MuseDockPanel\Services\RoleSwitchService as R;

$pass = 0; $fail = 0; $out = []; $netOk = true;
function ok(string $n, bool $c, string $d = '') { global $pass, $fail;
    if ($c) { $pass++; echo "  ✓ {$n}\n"; } else { $fail++; echo "  ✗ {$n}" . ($d !== '' ? " — {$d}" : '') . "\n"; } }
N::$sink = function (string $s, string $m, string $t) use (&$out, &$netOk): bool { if ($netOk) { $out[] = [$s, $m, $t]; } return $netOk; };
$dir = PANEL_ROOT . '/inc';
$t0 = 1800000000;
function start(string $title, string $role) { global $dir, $out, $netOk, $t0;
    echo "\n{$title}\n";
    array_map('unlink', glob($dir . '/*') ?: []); array_map('unlink', glob(D::dir() . '/*') ?: []);
    I::$dir = $dir; I::$clock = $t0; $out = []; $netOk = true; C::$down = []; R::$bad = [];
    // Canales cortados: aunque algo fallara, de aquí no sale ningún correo.
    Cfg::$v = ['cluster_role' => $role, 'cluster_master_ip' => '10.0.0.1', 'alerts_kill_channels' => '["email","telegram"]',
        'notify_email_method' => 'php', 'notify_email_to' => 'nadie@example.invalid', 'cluster_master_last_heartbeat' => date('Y-m-d H:i:s', $t0)];
    I::tick();
}
/** Pasa $min minutos con el cluster-worker; $alive: llega el latido del master. */
function run(int $min, bool $alive = false) { for ($i = 0; $i < $min; $i++) { I::$clock += 60; touch(I::$dir . '/tick', time());
    if ($alive) Cfg::$v['cluster_master_last_heartbeat'] = date('Y-m-d H:i:s', I::$clock); I::tick(); } }
function subjects(): string { global $out; return implode(' | ', array_column($out, 0)); }
function noise(string $n) { foreach ([['node_down', "Nodo caído: {$n}"], ['replication', 'Réplica con problemas'], ['lsyncd', 'Copia de ficheros parada'], ['mail_node', "Nodo de correo con problemas: {$n}"], ['witness', 'Testigo no responde'], ['failover', 'Failover: el servidor caído ha vuelto'], ['ha_readiness', 'Nodo no preparado']] as [$t, $s]) N::send($s, 'detalle', $t); }

start('1. Caída con relevo, como la del 30 de diciembre (visto desde el que toma el mando)', 'slave');
run(3);
N::send('Relevo en espera: uno no responde, pero su sitio sí', 'x', 'failover');
run(2); C::$down = ['uno (10.0.0.1)'];
ok('la copia apunta la caída del master', I::masterDown('10.0.0.1', $t0));
run(1);
Cfg::$v['cluster_role'] = 'master'; I::takeover('10.0.0.1'); run(1);
ok('aún no avisa: espera a DNS y webs', $out === [], subjects());
I::dnsMoved(0); I::webs(202, 202, []); run(1);
ok('UN aviso: quién cae, quién manda y las webs', count($out) === 1 && str_starts_with($out[0][0], 'uno ha caído: ') && str_contains($out[0][0], 'ha tomado el mando') && str_contains($out[0][1], '202 de 202') && str_contains($out[0][1], 'No tienes que hacer nada'), subjects() . json_encode($out));
for ($i = 0; $i < 3; $i++) { noise('uno'); I::nodeDown('uno (10.0.0.1)', '10.0.0.1', '', $t0); run(3); }
ok('los avisos de síntomas no se envían', count($out) === 1, subjects());
N::send('Servicio caído: Caddy', 'aquí', 'service_down'); D::flush(true);
ok('un servicio caído en el que manda SÍ avisa', count($out) === 2 && $out[1][0] === 'Servicio caído: Caddy', subjects());
C::$down = []; noise('uno'); run(4); R::$bad = ['PostgreSQL main'];
run(5); ok('ha vuelto pero aún se sincroniza: callado', count($out) === 2, subjects());
R::$bad = []; run(2);
ok('UN aviso final: ha vuelto y está sincronizado', count($out) === 3 && str_contains($out[2][0], 'uno ha vuelto y está sincronizado (estuvo '), subjects());
ok('con el resumen de lo ocurrido, sin repetir', substr_count($out[2][1], 'Réplica con problemas') === 1 && str_contains($out[2][1], 'DNS movido') && str_contains($out[2][1], 'Este servidor toma el mando'), $out[2][1]);
ok('el aviso semanal de «listo para volver» no lo repite', I::coversReturn());
run(30); ok('después, nada más', count($out) === 3, subjects());
noise('uno'); D::flush(true); ok('terminado el incidente, un fallo nuevo avisa', count($out) > 3);
echo "\n  ── Así llegan ──\n"; foreach ([$out[0], $out[2]] as $m) echo '  » ' . str_replace("\n", "\n    ", $m[0] . "\n" . $m[1]) . "\n";

start('2. Webs con error y DNS a medias tras el relevo', 'slave');
C::$down = ['uno (10.0.0.1)']; I::masterDown('10.0.0.1', $t0); Cfg::$v['cluster_role'] = 'master'; I::takeover('10.0.0.1'); I::dnsMoved(2); I::webs(200, 202, ['a.com', 'b.com']); run(1);
ok('lo dice en el mismo aviso', count($out) === 1 && str_contains($out[0][1], '200 de 202') && str_contains($out[0][1], 'a.com, b.com') && str_contains($out[0][1], '2 registros DNS') && str_contains($out[0][1], 'Conviene que lo mires'), json_encode($out));
start('2b. Relevo sin noticias de DNS ni webs', 'slave');
C::$down = ['uno (10.0.0.1)']; Cfg::$v['cluster_role'] = 'master'; I::takeover('10.0.0.1'); run(5);
ok('avisa igualmente a los 4 minutos y lo dice', count($out) === 1 && str_contains($out[0][1], 'no consta'), json_encode($out));

start('3. Vuelve pero no se sincroniza', 'slave');
C::$down = ['uno (10.0.0.1)']; Cfg::$v['cluster_role'] = 'master'; I::takeover('10.0.0.1'); I::dnsMoved(0); I::webs(5, 5, []); run(2); C::$down = []; R::$bad = ['PostgreSQL main', 'MariaDB'];
run(38); ok('se le da margen', count($out) === 1, subjects()); run(4);
ok('avisa de que hay que mirarlo, con lo que falta', count($out) === 2 && str_contains($out[1][0], 'NO está sincronizado') && str_contains($out[1][1], 'MariaDB'), json_encode($out));
run(60); ok('una sola vez', count($out) === 2);

start('4. El master cae y NADIE toma el mando', 'slave');
C::$down = ['uno (10.0.0.1)']; run(5); I::masterDown('10.0.0.1', $t0); run(3);
ok('avisa la copia', count($out) === 1 && str_contains($out[0][0], 'todavía NO hay relevo'), subjects());
N::send('Failover: la promoción automática FALLÓ', 'x'); ok('un relevo fallido avisa al momento', count($out) === 2);
run(700); ok('sigue caído: silencio hasta las 12 h', count($out) === 2, subjects()); run(40); ok('recordatorio a las 12 h', count($out) === 3 && str_contains($out[2][0], 'sigue sin responder'), subjects());
C::$down = []; run(5, true); ok('avisa al volver', count($out) === 4 && str_contains($out[3][0], 'uno ha vuelto'), subjects());

start('4b. El relevo tarda más de dos minutos', 'slave');
C::$down = ['uno (10.0.0.1)']; run(5); I::masterDown('10.0.0.1', $t0); I::promoting(); run(5);
ok('mientras se toma el mando no dice que no hay relevo', $out === [], subjects());
I::takeover('10.0.0.1'); run(1); ok('ni si el worker leyó el rol antiguo', $out === [], subjects());
Cfg::$v['cluster_role'] = 'master'; I::dnsMoved(0); I::webs(3, 3, []); run(1);
ok('y luego el aviso normal', count($out) === 1 && str_contains($out[0][0], 'ha tomado el mando'), subjects());

start('5. Corte corto del master', 'slave');
run(5); I::masterDown('10.0.0.1', $t0); run(1); run(10, true);
ok('no se avisa de nada', $out === [] && !I::isOpen(I::state()), subjects());
start('5b. Otro servidor toma el mando', 'slave');
run(5); I::masterDown('10.0.0.1', $t0); Cfg::$v['cluster_master_ip'] = '10.0.0.3'; run(3, true);
ok('lo cuenta el otro', $out === [] && !I::isOpen(I::state()), subjects());

start('6. Cae la copia (sin relevo)', 'master');
C::$down = ['uno (10.0.0.1)']; I::nodeDown('uno (10.0.0.1)', '10.0.0.1', 'No responde ni a ping', $t0 - 300); noise('uno'); run(2);
ok('un aviso, con el diagnóstico', count($out) === 1 && str_starts_with($out[0][0], 'uno no responde') && str_contains($out[0][1], 'ni a ping'), subjects());
C::$down[] = 'tres'; I::nodeDown('tres', '10.0.0.3', '', I::$clock); run(2);
ok('si cae OTRO, se avisa', count($out) === 2 && str_starts_with($out[1][0], 'tres no responde'), subjects());
C::$down = []; run(5); ok('un aviso al volver los dos', count($out) === 3 && str_contains($out[2][0], 'han vuelto'), subjects());

start('7. El que vuelve apartado se calla', 'master');
Cfg::$v['cluster_fenced'] = '1'; Cfg::$v['cluster_fenced_at'] = 'x1';
N::send('Failover: este servidor se ha aislado', 'x', 'failover'); noise('uno'); N::send('Servicio caído: Dovecot', 'x', 'service_down');
N::sendEventEmail('server_reboot', 'Reinicio detectado', 'x'); D::flush(true);
ok('no envía nada', $out === [], subjects());
ok('el reinicio queda apuntado', str_contains(json_encode(I::state(), JSON_UNESCAPED_UNICODE), 'Reinicio detectado'));
N::send('Recordatorio: sigue apartado (decide tú)', 'x'); ok('lo que hay que decidir sale siempre', count($out) === 1);
Cfg::$v['service_guard_state'] = '{"dovecot":{"since":1,"alerted":5}}'; run(61);
ok('a la hora vuelve a avisar de lo que siga roto', !I::isOpen(I::state()) && str_contains(Cfg::$v['service_guard_state'], '"alerted":0'));
N::send('Servicio caído: Dovecot', 'x', 'service_down'); D::flush(true); ok('y ese aviso ya sale', count($out) === 2, subjects());

start('8. Avisos de seguridad en plena caída', 'master');
C::$down = ['uno (10.0.0.1)']; I::nodeDown('uno (10.0.0.1)', '10.0.0.1', '', $t0);
foreach (['login_anomaly', 'public_exposure', 'DISK_HIGH', 'cert', 'system_changes'] as $t) N::send("S {$t}", 'x', $t);
ok('salen todos al momento', count($out) === 5, subjects());

start('9. Sin correo en el momento de la caída', 'master');
$netOk = false; C::$down = ['uno (10.0.0.1)']; I::nodeDown('uno (10.0.0.1)', '10.0.0.1', '', $t0); run(8); $netOk = true; run(6);
ok('se reintenta hasta que sale, una vez', count($out) === 1, subjects());

start('10. Si algo falla, los avisos salen como siempre', 'master');
I::$dir = '/proc/no-se-puede'; ok('no se puede guardar: no se traga la caída', @I::nodeDown('uno', '10.0.0.1', '', $t0) === false);
I::$dir = $dir; Cfg::$v['alerts_incident'] = '0'; I::nodeDown('uno', '10.0.0.1', '', $t0); N::send('Nodo caído: uno', 'x', 'node_down'); D::flush(true);
ok('apagado con alerts_incident=0', count($out) === 1, subjects());
start('10b. Mantenimiento programado', 'master'); Cfg::$v['alerts_maintenance_until'] = (string)(time() + 3600);
C::$down = ['uno (10.0.0.1)']; I::nodeDown('uno (10.0.0.1)', '10.0.0.1', '', $t0); N::send('Nodo caído: uno', 'x', 'node_down'); run(5);
ok('callado', $out === [], subjects());

exec('rm -rf ' . escapeshellarg(PANEL_ROOT));
echo "\n" . ($fail === 0 ? "Todo correcto: {$pass} comprobaciones" : "{$fail} fallo(s) de " . ($pass + $fail)) . "\n";
exit($fail === 0 ? 0 : 1);
}