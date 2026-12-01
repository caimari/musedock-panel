<?php
namespace MuseDockPanel\Services;

/**
 * Operaciones sobre ficheros de un hosting hechas COMO EL USUARIO del hosting, y
 * directorio temporal privado del panel.
 *
 * Auditoría 2026-11-30: el panel corre como root. Leer, escribir, extraer o copiar como
 * root dentro del home de un cliente permite que un enlace simbólico (o un cambio de
 * enlace entre la comprobación y el uso) le haga leer o pisar cualquier fichero del
 * servidor. Aquí todo lo que toca el home del cliente se hace con `sudo -u <usuario>`
 * (mismo patrón que bin/musedock-fileop) y los temporales del panel van a un
 * directorio de root 0700 con nombres aleatorios (antes /tmp con nombres predecibles).
 *
 * Los comandos se lanzan con proc_open y argv en array: sin shell, sin escapes.
 */
class UserExecService
{
    /** Directorio de trabajo privado del panel (root, 0700). */
    public const PRIVATE_TMP = '/var/lib/musedock-panel/tmp';

    /** Usuario de hosting válido: nombre como los crea el panel y UID >= 1000. */
    public static function isValidUser(string $user): bool
    {
        if (!preg_match('/^[a-z][a-z0-9_-]{0,31}$/i', $user)) {
            return false;
        }
        $pw = function_exists('posix_getpwnam') ? @posix_getpwnam($user) : false;
        return is_array($pw) && (int)$pw['uid'] >= 1000;
    }

    /**
     * Devuelve el directorio temporal privado (lo crea 0700 si no existe) o null si no es
     * seguro: enlace simbólico, dueño distinto del proceso o no se pudo crear.
     */
    public static function privateTmpDir(): ?string
    {
        $euid = function_exists('posix_geteuid') ? posix_geteuid() : 0;
        foreach ([dirname(self::PRIVATE_TMP), self::PRIVATE_TMP] as $d) {
            clearstatcache(true, $d);
            if (is_link($d)) {
                return null;
            }
            if (!is_dir($d)) {
                $old = umask(077);
                $made = @mkdir($d, 0700);
                umask($old);
                if (!$made && !is_dir($d)) {
                    return null;
                }
            }
            clearstatcache(true, $d);
            if (is_link($d) || !is_dir($d) || @fileowner($d) !== $euid) {
                return null;
            }
            if (((int)@fileperms($d) & 0077) !== 0) {
                @chmod($d, 0700);
            }
        }
        return self::PRIVATE_TMP;
    }

    /**
     * Ruta nueva y aleatoria dentro del directorio privado (el fichero NO se crea).
     * Prefijo/sufijo solo con caracteres seguros. Null si el directorio no es seguro.
     */
    public static function privateTempPath(string $prefix, string $suffix = ''): ?string
    {
        $dir = self::privateTmpDir();
        if ($dir === null) {
            return null;
        }
        $prefix = preg_replace('/[^A-Za-z0-9_-]/', '', $prefix);
        $suffix = preg_replace('/[^A-Za-z0-9._-]/', '', $suffix);
        return $dir . '/' . $prefix . bin2hex(random_bytes(12)) . $suffix;
    }

    /** Crea un fichero vacío 0600 con nombre aleatorio en el directorio privado. */
    public static function createPrivateFile(string $prefix, string $suffix = ''): ?string
    {
        $path = self::privateTempPath($prefix, $suffix);
        if ($path === null) {
            return null;
        }
        $old = umask(077);
        $fh = @fopen($path, 'x');
        umask($old);
        if ($fh === false) {
            return null;
        }
        fclose($fh);
        @chmod($path, 0600);
        return $path;
    }

    /**
     * ¿Es un fichero regular del directorio privado, del propio proceso y sin enlaces?
     * Para no consumir (importar, extraer) ficheros que haya podido dejar otro usuario.
     */
    public static function isPrivateFile(string $path): bool
    {
        $dir = self::privateTmpDir();
        if ($dir === null || dirname($path) !== $dir) {
            return false;
        }
        clearstatcache(true, $path);
        $euid = function_exists('posix_geteuid') ? posix_geteuid() : 0;
        return !is_link($path) && is_file($path) && @fileowner($path) === $euid;
    }

    /**
     * Ejecuta argv sin shell. stdin: texto ($stdin) o fichero abierto por el panel
     * ($stdinFile, útil para pasar un archivo privado a un proceso del usuario).
     * stderr va junto a stdout. Devuelve ['code' => int, 'out' => string].
     */
    public static function run(array $argv, ?string $stdin = null, ?string $stdinFile = null, ?string $cwd = '/'): array
    {
        $desc = [
            0 => $stdinFile !== null ? ['file', $stdinFile, 'r'] : ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['redirect', 1],
        ];
        $proc = @proc_open(array_values(array_map('strval', $argv)), $desc, $pipes, $cwd);
        if (!is_resource($proc)) {
            return ['code' => 127, 'out' => 'No se pudo lanzar el proceso'];
        }
        if ($stdinFile === null) {
            if ($stdin !== null && $stdin !== '') {
                @fwrite($pipes[0], $stdin);
            }
            fclose($pipes[0]);
        }
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $code = proc_close($proc);
        return ['code' => (int)$code, 'out' => $out === false ? '' : $out];
    }

    /** Igual que run(), como el usuario del hosting. */
    public static function asUser(string $user, array $argv, ?string $stdin = null, ?string $stdinFile = null): array
    {
        if (!self::isValidUser($user)) {
            return ['code' => 126, 'out' => 'Usuario de hosting no válido'];
        }
        return self::run(array_merge(['sudo', '-n', '-H', '-u', $user, '--'], $argv), $stdin, $stdinFile);
    }

    /** Argumento de comando para `sudo -u <usuario> --` ya escapado (para líneas de shell). */
    public static function sudoPrefix(string $user): ?string
    {
        return self::isValidUser($user) ? 'sudo -n -H -u ' . escapeshellarg($user) . ' --' : null;
    }

    /** ¿$path (ya resuelto) es $base o está dentro de $base? */
    public static function isWithin(string $path, string $base): bool
    {
        $base = rtrim($base, '/');
        return $path === $base || str_starts_with($path, $base . '/');
    }

    /**
     * Directorio de destino seguro dentro del home: existe, no es enlace y su ruta real
     * está dentro del home real. Devuelve la ruta real o null.
     */
    public static function safeDirWithin(string $dir, string $homeDir): ?string
    {
        $dir = rtrim($dir, '/');
        clearstatcache(true, $dir);
        if ($dir === '' || is_link($dir) || !is_dir($dir)) {
            return null;
        }
        $real = realpath($dir);
        $realHome = realpath(rtrim($homeDir, '/'));
        if ($real === false || $realHome === false || !self::isWithin($real, $realHome)) {
            return null;
        }
        return $real;
    }

    /**
     * Lee un fichero COMO EL USUARIO (máximo $maxBytes). Null si no existe, no es legible
     * por el usuario o falla. Un enlace a un fichero de root ya no se puede leer.
     */
    public static function readFile(string $user, string $path, int $maxBytes = 2097152): ?string
    {
        $r = self::asUser($user, ['python3', '-c', '
import sys
p, n = sys.argv[1], int(sys.argv[2])
try:
    with open(p, "rb") as f:
        sys.stdout.buffer.write(f.read(n))
except OSError:
    sys.exit(3)
', $path, (string)max(1, $maxBytes)]);
        return $r['code'] === 0 ? $r['out'] : null;
    }

    /**
     * Escribe (trunca) un fichero COMO EL USUARIO. Conserva el modo del fichero si existe;
     * si no existe lo crea 0600. Devuelve true si se escribió.
     */
    public static function writeFile(string $user, string $path, string $content): bool
    {
        $r = self::asUser($user, ['python3', '-c', '
import os, sys
p = sys.argv[1]
data = sys.stdin.buffer.read()
try:
    fd = os.open(p, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, "wb") as f:
        f.write(data)
except OSError:
    sys.exit(3)
', $path], $content);
        return $r['code'] === 0;
    }

    /**
     * Copia un fichero del panel ($src, p. ej. la subida temporal de PHP) a $dir/$name
     * COMO EL USUARIO, sin seguir enlaces en el destino (O_NOFOLLOW) y comprobando la
     * carpeta ya abierta contra $base. Mismo método que la subida del portal.
     * Devuelve ['ok' => bool, 'error' => string, 'size' => int].
     */
    public static function uploadFile(string $user, string $base, string $dir, string $name, string $src, int $mode = 0644): array
    {
        if (!preg_match('/^[A-Za-z0-9_.-]{1,255}$/', $name) || trim($name, '.') === '') {
            return ['ok' => false, 'error' => 'Nombre de archivo no válido'];
        }
        $realBase = realpath(rtrim($base, '/'));
        if ($realBase === false || is_link($src) || !is_file($src)) {
            return ['ok' => false, 'error' => 'Origen o destino no válido'];
        }
        $r = self::asUser($user, ['python3', '-c', '
import json, os, sys
d, name, base, mode = sys.argv[1], sys.argv[2], sys.argv[3], int(sys.argv[4], 8)
try:
    dfd = os.open(d, os.O_RDONLY | os.O_DIRECTORY)
    real = os.path.realpath("/proc/self/fd/%d" % dfd)
    if real != base and not real.startswith(base.rstrip("/") + "/"):
        print(json.dumps({"ok": False, "error": "Ruta fuera del hosting"})); sys.exit(1)
    out = os.open(name, os.O_WRONLY | os.O_CREAT | os.O_TRUNC | os.O_NOFOLLOW, mode, dir_fd=dfd)
    size = 0
    with os.fdopen(out, "wb") as f:
        while True:
            chunk = sys.stdin.buffer.read(1048576)
            if not chunk:
                break
            f.write(chunk)
            size += len(chunk)
    print(json.dumps({"ok": True, "size": size}))
except OSError as e:
    print(json.dumps({"ok": False, "error": "Es un enlace simbólico" if e.errno == 40 else e.strerror}))
    sys.exit(1)
', $dir, $name, $realBase, sprintf('%o', $mode)], null, $src);
        $res = json_decode(trim($r['out']), true);
        if (!is_array($res)) {
            return ['ok' => false, 'error' => 'Error en la copia: ' . substr($r['out'], 0, 200)];
        }
        return $res + ['error' => ''];
    }

    /**
     * Abre la lectura de un fichero COMO EL USUARIO para enviarlo (descargas grandes).
     * Devuelve [proc, stdoutPipe, size] o null si no es un fichero regular legible
     * por el usuario o está fuera de $base.
     */
    public static function openRead(string $user, string $base, string $path): ?array
    {
        $realBase = realpath(rtrim($base, '/'));
        if ($realBase === false || !self::isValidUser($user)) {
            return null;
        }
        // Ruta real resuelta por el propio usuario y tamaño (si no la puede ver, falla)
        $st = self::asUser($user, ['python3', '-c', '
import os, stat, sys
p = os.path.realpath(sys.argv[1])
s = os.stat(p)
if not stat.S_ISREG(s.st_mode) or not os.access(p, os.R_OK):
    sys.exit(3)
print(p); print(s.st_size)
', $path]);
        if ($st['code'] !== 0) {
            return null;
        }
        $lines = explode("\n", trim($st['out']));
        $real = $lines[0] ?? '';
        $size = (int)($lines[1] ?? 0);
        if ($real === '' || !self::isWithin($real, $realBase)) {
            return null;
        }
        $desc = [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']];
        $proc = @proc_open(['sudo', '-n', '-H', '-u', $user, '--', 'cat', '--', $real], $desc, $pipes, '/');
        if (!is_resource($proc)) {
            return null;
        }
        return [$proc, $pipes[1], $size];
    }

    /**
     * Prepara un directorio del hosting para extraer como el usuario: comprueba que no es
     * enlace y está dentro del home; pasa a usuario lo que hubiera de root dentro (chown
     * -R -P: no sigue enlaces, sin barra final). Devuelve la ruta real o null.
     */
    public static function prepareTargetDir(string $user, string $dir, string $homeDir, ?string $group = 'www-data'): ?string
    {
        $real = self::safeDirWithin($dir, $homeDir);
        if ($real === null || !self::isValidUser($user)) {
            return null;
        }
        if ($group !== null) {
            self::chownTree($user, $real, $homeDir, $group);
        }
        return $real;
    }

    /** chown -R -P -- usuario:grupo sobre un directorio del home (sin seguir enlaces). */
    public static function chownTree(string $user, string $dir, string $homeDir, string $group = 'www-data'): bool
    {
        $real = self::safeDirWithin($dir, $homeDir);
        if ($real === null || !self::isValidUser($user) || !preg_match('/^[a-z_][a-z0-9_-]{0,31}$/i', $group)) {
            return false;
        }
        return self::run(['chown', '-R', '-P', '--', $user . ':' . $group, $real])['code'] === 0;
    }

    /**
     * Extrae un .tar(.gz) COMO EL USUARIO en $destDir (dentro de $homeDir). El archivo se
     * pasa por stdin (lo abre el panel), así puede estar en el directorio privado.
     * Sin conservar dueño ni permisos del archivo. Con $group se hace chown -R -P del destino
     * antes y después (null = el llamante se ocupa). Devuelve ['ok','code','out'].
     */
    public static function extractTar(string $user, string $archive, string $destDir, string $homeDir, bool $gzip = true, array $extraArgs = [], ?string $group = 'www-data'): array
    {
        $dest = self::prepareTargetDir($user, $destDir, $homeDir, $group);
        if ($dest === null) {
            return ['ok' => false, 'code' => 1, 'out' => 'Destino no válido (enlace simbólico o fuera del hosting)'];
        }
        if (is_link($archive) || !is_file($archive)) {
            return ['ok' => false, 'code' => 1, 'out' => 'Archivo no válido'];
        }
        $argv = array_merge(['tar', $gzip ? '-xzf' : '-xf', '-', '--no-same-owner', '--no-same-permissions', '-C', $dest], $extraArgs);
        $r = self::asUser($user, $argv, null, $archive);
        if ($group !== null) {
            self::chownTree($user, $dest, $homeDir, $group);
        }
        return ['ok' => $r['code'] === 0, 'code' => $r['code'], 'out' => $r['out']];
    }

    /**
     * Extrae un .zip COMO EL USUARIO (zipfile de Python leyendo por stdin; descarta rutas
     * absolutas y con ".."). Devuelve ['ok','code','out'].
     */
    public static function extractZip(string $user, string $archive, string $destDir, string $homeDir, ?string $group = 'www-data'): array
    {
        $dest = self::prepareTargetDir($user, $destDir, $homeDir, $group);
        if ($dest === null) {
            return ['ok' => false, 'code' => 1, 'out' => 'Destino no válido (enlace simbólico o fuera del hosting)'];
        }
        if (is_link($archive) || !is_file($archive)) {
            return ['ok' => false, 'code' => 1, 'out' => 'Archivo no válido'];
        }
        $r = self::asUser($user, ['python3', '-c', '
import shutil, sys, tempfile, zipfile
dest = sys.argv[1]
try:
    with tempfile.TemporaryFile() as t:
        shutil.copyfileobj(sys.stdin.buffer, t)
        t.seek(0)
        with zipfile.ZipFile(t) as z:
            z.extractall(dest)
except Exception as e:
    print("unzip: %s" % e)
    sys.exit(2)
', $dest], null, $archive);
        if ($group !== null) {
            self::chownTree($user, $dest, $homeDir, $group);
        }
        return ['ok' => $r['code'] === 0, 'code' => $r['code'], 'out' => $r['out']];
    }

    /** Copia un fichero del panel a $destDir/$name como el usuario (para el «sin descomprimir»). */
    public static function copyInto(string $user, string $src, string $destDir, string $homeDir, string $name): array
    {
        $dest = self::safeDirWithin($destDir, $homeDir);
        if ($dest === null) {
            return ['ok' => false, 'error' => 'Destino no válido (enlace simbólico o fuera del hosting)'];
        }
        return self::uploadFile($user, $homeDir, $dest, $name, $src, 0644);
    }
}
