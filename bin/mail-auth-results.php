<?php
/**
 * Cabecera Authentication-Results en el correo que entra a los buzones, y cierre de la autenticación en el puerto 25.
 *
 * - rspamd (que ya comprueba SPF, DKIM y DMARC para puntuar spam) escribe su resultado en Authentication-Results,
 *   firmada con el nombre del servidor de correo (myhostname de Postfix, p. ej. mail.ejemplo.com).
 * - El correo enviado con usuario y contraseña lleva «auth=pass smtp.mailfrom=…»: sin eso, quien lo recibe no puede
 *   distinguirlo de una suplantación del propio dominio. Solo se activa si TODOS los puertos que aceptan contraseña
 *   comprueban que el remitente de sobre pertenece a la cuenta (reject_authenticated_sender_login_mismatch); si no,
 *   se deja como estaba, porque esa cabecera daría por buena una dirección falsificada.
 * - La cabecera tiene que ir firmada con el nombre del servidor. rspamd usa como firma el milter_macro_daemon_name de
 *   Postfix, y en los puertos de envío estaba puesto a «ORIGINATING» (nada más lo usa aquí): se quita.
 * - Los puertos de recepción (25 y la entrada por proxy 2525) dejan de aceptar contraseña: para enviar están 587/465.
 *   Si los registros muestran que alguien la usa en el 25, no se toca y se avisa (--force para hacerlo igualmente).
 * - Quita las Authentication-Results que traiga el correo de fuera (nadie puede colar una inventada).
 * - OpenDKIM pasa a modo "s" (solo firma lo que sale): rspamd ya verifica DKIM.
 *
 * Guarda copia de lo que cambia; si Postfix o rspamd no validan la configuración nueva, deja todo como estaba.
 * Idempotente.
 *
 * Uso (como root): php /opt/musedock-panel/bin/mail-auth-results.php [--dry-run] [--force]
 * --dry-run también funciona sin root (solo lee).
 */

/** Puertos por los que entra correo de otros servidores: ahí nadie necesita contraseña. */
function mailAuthIsReceptionPort(string $service): bool
{
    $port = str_contains($service, ':') ? substr($service, strrpos($service, ':') + 1) : $service;
    return in_array($port, ['smtp', '25', '2525'], true);
}

/**
 * Qué hay que cambiar y si es seguro anunciar «auth=pass».
 *
 * @param list<string> $services servicios inet que ejecutan smtpd (p. ej. smtp, submission, 10.0.0.1:2525)
 * @param array<string,array<string,string>> $perService opciones -o de cada servicio
 * @param array<string,string> $globals valores de main.cf
 * @return array{disable:list<string>,rename:list<string>,authHeader:bool,problems:list<string>}
 */
function mailAuthEvaluate(array $services, array $perService, array $globals): array
{
    $disable = [];
    $rename = [];
    $problems = [];
    $host = trim((string)($globals['myhostname'] ?? ''));
    $isHost = static fn(string $v): bool => $v === '' || $v === '$myhostname' || $v === $host;
    if (!$isHost(trim((string)($globals['milter_macro_daemon_name'] ?? '')))) {
        $problems[] = 'main.cf: milter_macro_daemon_name no es el nombre del servidor y la cabecera saldría firmada con otro';
    }
    $submission = 0;
    foreach ($services as $service) {
        $opt = fn(string $k): string => trim((string)($perService[$service][$k] ?? $globals[$k] ?? ''));
        if (!$isHost(trim((string)($perService[$service]['milter_macro_daemon_name'] ?? '')))) {
            $rename[] = $service;
        }
        if ($opt('smtpd_sasl_auth_enable') !== 'yes') {
            continue;
        }
        if (mailAuthIsReceptionPort($service)) {
            $disable[] = $service;
            continue;
        }
        $submission++;
        $rules = preg_split('/[\s,]+/', $opt('smtpd_sender_restrictions'), -1, PREG_SPLIT_NO_EMPTY);
        $checked = false;
        foreach ($rules as $rule) {
            if ($rule === 'reject_authenticated_sender_login_mismatch' || $rule === 'reject_sender_login_mismatch') {
                $checked = true;
                break;
            }
            if (str_starts_with($rule, 'permit')) {
                break; // un permit antes de la comprobación la deja sin efecto
            }
        }
        if (!$checked) {
            $problems[] = "{$service}: acepta contraseña y no comprueba el remitente (reject_authenticated_sender_login_mismatch)";
        }
        if ($opt('smtpd_sender_login_maps') === '') {
            $problems[] = "{$service}: sin smtpd_sender_login_maps (no se sabe qué direcciones son de cada cuenta)";
        }
    }
    if ($submission === 0) {
        $problems[] = 'no hay ningún puerto de envío con contraseña (587/465)';
    }
    return ['disable' => $disable, 'rename' => $rename, 'authHeader' => !$problems, 'problems' => $problems];
}

/** Líneas de los registros en las que alguien se autenticó por el puerto 25 (postfix/smtpd, sin submission/smtps). */
function mailAuthPort25Logins(string $logDir = '/var/log'): int
{
    $n = 0;
    foreach (glob("{$logDir}/mail.log*") ?: [] as $file) {
        $h = @gzopen($file, 'rb'); // lee también los ficheros sin comprimir
        if (!$h) {
            continue;
        }
        while (($line = gzgets($h)) !== false) {
            if (str_contains($line, ' postfix/smtpd[') && str_contains($line, 'sasl_username=')) {
                $n++;
            }
        }
        gzclose($h);
    }
    return $n;
}

function mailAuthRspamdConf(bool $authHeader): string
{
    $skip = $authHeader ? 'false' : 'true';
    $why = $authHeader
        ? "# También en el correo autenticado (auth=pass): Postfix ya obliga a que el remitente sea de la cuenta."
        : "# Sin cabecera en el correo autenticado: falta comprobar el remitente en algún puerto con contraseña.";
    return <<<CONF
# MuseDock Panel: resultados SPF/DKIM/DMARC del correo entrante en
# Authentication-Results (authserv-id = myhostname de Postfix).
use = ["authentication-results"];
{$why}
skip_local = false;
skip_authenticated = {$skip};
routines {
  authentication-results {
    header = "Authentication-Results";
    # 0 = quitar TODAS las Authentication-Results que traiga el mensaje.
    remove = 0;
    add_smtp_user = false;
  }
}

CONF;
}

if (defined('MAIL_AUTH_LIB')) {
    return; // las pruebas solo cargan las funciones
}

$dry = in_array('--dry-run', $argv, true);
$force = in_array('--force', $argv, true);
if (!$dry && function_exists('posix_geteuid') && posix_geteuid() !== 0) {
    fwrite(STDERR, "Hay que ejecutarlo como root (con --dry-run se puede sin serlo).\n");
    exit(1);
}
$stamp = date('Ymd_His');
$rspamdFile = '/etc/rspamd/local.d/milter_headers.conf';
$dkimFile = '/etc/opendkim.conf';
$masterFile = '/etc/postfix/master.cf';

if (!is_dir('/etc/rspamd/local.d')) {
    fwrite(STDERR, "rspamd no está instalado aquí (/etc/rspamd/local.d no existe).\n");
    exit(1);
}

// Servicios smtpd de master.cf, sus opciones -o y los valores de main.cf.
$services = [];
foreach (explode("\n", (string)shell_exec('postconf -M 2>/dev/null')) as $line) {
    $f = preg_split('/\s+/', trim($line));
    if (count($f) >= 8 && $f[1] === 'inet' && $f[7] === 'smtpd') {
        $services[] = $f[0];
    }
}
$perService = [];
foreach (explode("\n", (string)shell_exec('postconf -P 2>/dev/null')) as $line) {
    if (preg_match('#^([^/]+)/inet/([a-z0-9_]+)\s*=\s*(.*)$#', trim($line), $m)) {
        $perService[$m[1]][$m[2]] = $m[3];
    }
}
$globals = [];
foreach (['smtpd_sasl_auth_enable', 'smtpd_sender_restrictions', 'smtpd_sender_login_maps', 'milter_macro_daemon_name', 'myhostname'] as $k) {
    $globals[$k] = trim((string)shell_exec('postconf -h ' . escapeshellarg($k) . ' 2>/dev/null'));
}
if (!$services) {
    fwrite(STDERR, "No se ha podido leer la configuración de Postfix (postconf -M). No se toca nada.\n");
    exit(1);
}

$eval = mailAuthEvaluate($services, $perService, $globals);
$disable = $eval['disable'];
$authHeader = $eval['authHeader'];
$rename = $eval['rename'];
if ($disable && !$force) {
    $used = mailAuthPort25Logins();
    if ($used > 0) {
        fwrite(STDERR, "Aviso: hay {$used} accesos con contraseña por el puerto 25 en los registros. No se cierra;\n"
            . "pásalos a 587/465 o repite con --force. La cabecera para correo autenticado queda desactivada.\n");
        $disable = [];
        $authHeader = false;
    }
}
foreach ($eval['problems'] as $p) {
    echo "No se activa auth=pass — {$p}\n";
}

$rspamdConf = mailAuthRspamdConf($authHeader);
$dkim = is_file($dkimFile) ? (string)file_get_contents($dkimFile) : '';
$dkimNew = preg_replace('/^(\s*Mode\s+)sv\s*$/mi', '${1}s', $dkim);

$plan = [];
foreach ($disable as $service) {
    $plan[] = "Postfix: el puerto «{$service}» deja de aceptar contraseña";
}
foreach ($rename as $service) {
    $plan[] = "Postfix: el puerto «{$service}» firma con el nombre del servidor (quita milter_macro_daemon_name)";
}
if (!is_file($rspamdFile) || (string)file_get_contents($rspamdFile) !== $rspamdConf) {
    $plan[] = "escribir {$rspamdFile} (skip_authenticated = " . ($authHeader ? 'false' : 'true') . ')';
}
if ($dkim !== '' && $dkimNew !== $dkim) {
    $plan[] = "OpenDKIM: Mode sv → s en {$dkimFile} (solo firma; rspamd verifica)";
}
if (!$plan) {
    echo "OK: ya estaba aplicado.\n";
    exit(0);
}
echo "Cambios:\n - " . implode("\n - ", $plan) . "\n";
if ($dry) {
    echo "(--dry-run: no se ha cambiado nada)\n";
    exit(0);
}

// 1) Postfix primero: la cabecera no se activa con el 25 todavía abierto.
if ($disable || $rename) {
    $backup = "{$masterFile}.bak.{$stamp}";
    if (!copy($masterFile, $backup)) {
        fwrite(STDERR, "No se pudo copiar {$masterFile}; no se toca nada.\n");
        exit(1);
    }
    $ok = true;
    foreach ($disable as $service) {
        exec('postconf -P ' . escapeshellarg("{$service}/inet/smtpd_sasl_auth_enable=no") . ' 2>&1', $out, $rc);
        $ok = $ok && $rc === 0;
    }
    foreach ($rename as $service) {
        exec('postconf -PX ' . escapeshellarg("{$service}/inet/milter_macro_daemon_name") . ' 2>&1', $out, $rc);
        $ok = $ok && $rc === 0;
    }
    exec('postfix check 2>&1', $out, $rc);
    $ok = $ok && $rc === 0;
    if ($ok) {
        exec('postfix reload 2>&1', $out, $rc);
        $ok = $rc === 0;
    }
    if (!$ok) {
        copy($backup, $masterFile);
        shell_exec('postfix reload 2>&1');
        fwrite(STDERR, "Postfix no aceptó el cambio; master.cf restaurado:\n" . implode("\n", $out ?? []) . "\n");
        exit(1);
    }
    echo "Postfix recargado (copia: {$backup})\n";
}

// 2) rspamd
$rspamdOld = is_file($rspamdFile) ? (string)file_get_contents($rspamdFile) : null;
if ($rspamdOld !== $rspamdConf) {
    if ($rspamdOld !== null) {
        copy($rspamdFile, "{$rspamdFile}.bak.{$stamp}");
    }
    file_put_contents($rspamdFile, $rspamdConf);
    $test = trim((string)shell_exec('rspamadm configtest 2>&1'));
    if (stripos($test, 'syntax OK') === false) {
        $rspamdOld === null ? @unlink($rspamdFile) : file_put_contents($rspamdFile, $rspamdOld);
        fwrite(STDERR, "rspamd no valida la configuración nueva; se deja como estaba:\n{$test}\n");
        exit(1);
    }
    echo trim((string)shell_exec('systemctl reload rspamd 2>&1')) ?: "rspamd recargado";
    echo "\n";
}

if ($dkim !== '' && $dkimNew !== $dkim) {
    copy($dkimFile, "{$dkimFile}.bak.{$stamp}");
    file_put_contents($dkimFile, $dkimNew);
    // milter_default_action=accept: unos segundos sin OpenDKIM no rechazan correo.
    $o = trim((string)shell_exec('systemctl restart opendkim 2>&1'));
    $active = trim((string)shell_exec('systemctl is-active opendkim 2>/dev/null')) === 'active';
    if (!$active) {
        copy("{$dkimFile}.bak.{$stamp}", $dkimFile);
        shell_exec('systemctl restart opendkim 2>&1');
        fwrite(STDERR, "OpenDKIM no arrancó con Mode s; restaurado. {$o}\n");
        exit(1);
    }
    echo "OpenDKIM reiniciado (modo s)\n";
}
$host = trim((string)shell_exec('postconf -h myhostname 2>/dev/null'));
echo "Hecho. Authentication-Results firmadas como: {$host}\n";
