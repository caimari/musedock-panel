#!/usr/bin/env php
<?php
/**
 * MuseDock Panel — Certificado del correo y marcas de correo local (standalone, sin PHPUnit).
 *
 * Certificados de prueba en una carpeta temporal; no toca el correo ni la base de datos.
 *
 * Usage: php tests/mail_cert_20261230_test.php
 */
define('PANEL_ROOT', dirname(__DIR__));
spl_autoload_register(function ($class) {
    $prefix = 'MuseDockPanel\\';
    if (strncmp($prefix, $class, strlen($prefix)) !== 0) return;
    $file = PANEL_ROOT . '/app/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (file_exists($file)) require $file;
});
use MuseDockPanel\Services\MailService as M;

$pass = 0; $fail = 0;
function ok(string $n, bool $c, string $d = '') { global $pass, $fail;
    if ($c) { $pass++; echo "  ✓ {$n}\n"; } else { $fail++; echo "  ✗ {$n}" . ($d !== '' ? " — {$d}" : '') . "\n"; } }

$t = sys_get_temp_dir() . '/mailcert-' . bin2hex(random_bytes(4));
mkdir("{$t}/caddy", 0700, true); mkdir("{$t}/bin"); mkdir("{$t}/out");
// systemctl de mentira: la prueba no recarga ningún servicio.
file_put_contents("{$t}/bin/systemctl", "#!/bin/sh\necho \"\$@\" >> {$t}/reloads\n"); chmod("{$t}/bin/systemctl", 0755);
function cert(string $name, string $san, int $days): string { global $t;
    $f = "{$t}/caddy/{$name}";
    exec("openssl req -x509 -newkey rsa:2048 -nodes -days {$days} -subj /CN=x -addext " . escapeshellarg("subjectAltName={$san}") . " -keyout {$f}.key -out {$f}.crt 2>/dev/null");
    return "{$f}.crt"; }
function sync(): int { global $t; file_put_contents("{$t}/s.sh", M::mailCertSyncScript('mail.ejemplo.com', "{$t}/out", "{$t}/caddy"));
    exec("PATH={$t}/bin:\$PATH bash {$t}/s.sh 2>&1", $o, $rc); if ($rc) echo implode("\n", $o) . "\n"; return $rc; }
$same = fn(string $c) => is_file("{$t}/out/mail.crt") && md5_file("{$t}/out/mail.crt") === md5_file($c)
    && md5_file("{$t}/out/mail.key") === md5_file(substr($c, 0, -4) . '.key');

$own  = cert('a-propio', 'DNS:mail.ejemplo.com', 2);
$wild = cert('b-comodin', 'DNS:*.ejemplo.com,DNS:ejemplo.com', 60);
$other = cert('c-otro', 'DNS:webmail.ejemplo.com', 300);
$like = cert('d-parecido', 'DNS:mail.ejemplo.com.otro.net', 300);
$nokey = cert('e-sinclave', 'DNS:mail.ejemplo.com', 300); unlink(substr($nokey, 0, -4) . '.key');
file_put_contents("{$t}/caddy/f-roto.crt", 'basura'); file_put_contents("{$t}/caddy/f-roto.key", 'basura');
$all = [$own, $wild, $other, $like, $nokey, "{$t}/caddy/f-roto.crt"];
$pick = fn(array $f) => M::freshestCert($f, 'mail.ejemplo.com', '*.ejemplo.com')['crt'] ?? null;

echo "1. Elegir certificado\n";
ok('gana el que caduca más tarde', $pick($all) === $wild);
ok('da igual el orden', $pick(array_reverse($all)) === $wild);
ok('otros nombres, sin clave o rotos no valen', $pick([$other, $like, $nokey, "{$t}/caddy/f-roto.crt"]) === null);
ok('si solo está el del nombre, ese', $pick([$own]) === $own);

echo "2. Script de copia\n";
copy($own, "{$t}/out/mail.crt"); copy(substr($own, 0, -4) . '.key', "{$t}/out/mail.key");
ok('termina bien', sync() === 0);
ok('cambia el viejo por el bueno, con su clave', $same($wild));
ok('recarga una vez', trim((string)@file_get_contents("{$t}/reloads")) === 'reload postfix dovecot');
sync();
ok('si no cambia nada, no recarga', substr_count((string)file_get_contents("{$t}/reloads"), 'reload') === 1);
$new = cert('a-renovado', 'DNS:mail.ejemplo.com', 90);
sync();
ok('una renovación posterior se copia', $same($new));
foreach (glob("{$t}/caddy/*") as $f) unlink($f);
ok('sin candidatos no toca nada', sync() === 0 && is_file("{$t}/out/mail.crt"));

echo "3. Marcas de correo local al tomar el mando\n";
$s = ['mail_hostname' => 'mail.ejemplo.com', 'mail_node_configured' => '1', 'mail_local_configured' => '', 'mail_local_hostname' => ''];
$f = M::missingLocalMailFlags($s, 'full', true);
ok('réplica de correo: se marcan', ($f['mail_local_configured'] ?? '') === '1' && ($f['mail_local_hostname'] ?? '') === 'mail.ejemplo.com');
ok('ya marcado: nada', M::missingLocalMailFlags(['mail_local_configured' => '1'] + $s, 'full', true) === []);
ok('relay: nada', M::missingLocalMailFlags($s, 'relay', true) === []);
ok('sin correo instalado: nada', M::missingLocalMailFlags($s, 'full', false) === []);
ok('nunca configurado: nada', M::missingLocalMailFlags(['mail_node_configured' => ''] + $s, 'full', true) === []);

exec('rm -rf ' . escapeshellarg($t));
echo "\n{$pass} bien, {$fail} mal\n";
exit($fail ? 1 : 0);
