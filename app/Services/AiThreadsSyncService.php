<?php
namespace MuseDockPanel\Services;

use MuseDockPanel\Settings;

/**
 * Copia los hilos de Claude Code y Codex de cada hosting del master a sus réplicas, para poder seguir
 * trabajando en ellas tras un relevo. lsyncd excluye esas carpetas (cambian sin parar y llevan credenciales).
 *
 *  - Se activa con el ajuste ai_threads_sync = 1 (apagado de fábrica).
 *  - Solo copia el master, y solo a réplicas que pueden tomar el mando (no a las que solo guardan ficheros).
 *  - Nunca borra en el destino ni pisa un fichero más nuevo que el suyo.
 *  - No copia credenciales: en la réplica se inicia sesión una vez.
 *  - En el destino escribe el propio usuario del hosting, no root: un enlace suyo no lleva a otro sitio.
 */
class AiThreadsSyncService
{
    private const BASE = '/var/www/vhosts';
    /** Fuera de /var/lib/musedock: donde esa carpeta es solo de root, el usuario del hosting no podría entrar. */
    private const WORK = '/var/lib/musedock-ai-threads';
    private const EVERY = 300;
    private const DB_EVERY = 3600;

    /** Carpetas y ficheros de cada hosting que se copian. */
    public const PATHS = [
        '.claude/projects', '.claude/file-history',
        '.codex/sessions', '.codex/archived_sessions', '.codex/attachments', '.codex/generated_images',
        '.codex/memories', '.codex/session_index.jsonl',
    ];

    /** Índices de Codex (SQLite): se copian como foto coherente, no el fichero en uso. Sin la cola de mensajes ni los logs. */
    public const DATABASES = ['state_5.sqlite', 'thread_history_1.sqlite', 'turn_metadata_1.sqlite', 'goals_1.sqlite', 'memories_1.sqlite'];

    public static function enabled(): bool
    {
        return Settings::get('ai_threads_sync', '0') === '1';
    }

    /** Desde cluster-worker: lo lanza aparte, para no retrasar al worker. */
    public static function kick(): void
    {
        if (!self::enabled() || Settings::get('cluster_role', '') !== 'master' || Settings::get('cluster_fenced', '0') === '1'
            || time() - (int)Settings::get('ai_threads_run_at', '0') < self::EVERY) {
            return;
        }
        Settings::set('ai_threads_run_at', (string)time());
        shell_exec('setsid nohup nice -n 15 ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(PANEL_ROOT . '/bin/ai-threads-sync.php') . ' > /dev/null 2>&1 &');
    }

    /** ¿La ruta existe sin pasar por ningún enlace simbólico dentro del hosting? */
    public static function plainPath(string $home, string $rel): bool
    {
        $p = rtrim($home, '/');
        foreach (explode('/', $rel) as $part) {
            $p .= '/' . $part;
            if ($part === '' || $part === '..' || is_link($p) || !file_exists($p)) {
                return false;
            }
        }
        return true;
    }

    /** Lo que hay que copiar de un hosting. @return string[] */
    public static function pathsOf(string $home): array
    {
        return array_values(array_filter(self::PATHS, static fn(string $rel): bool => self::plainPath($home, $rel)));
    }

    /** Hostings con hilos: usuario => carpeta. */
    private static function homes(): array
    {
        $out = [];
        foreach (glob(self::BASE . '/*', GLOB_ONLYDIR) ?: [] as $home) {
            if (is_link($home) || !self::pathsOf($home)) {
                continue;
            }
            $pw = posix_getpwuid((int)fileowner($home . '/' . self::pathsOf($home)[0]));
            if ($pw && $pw['uid'] >= 1000 && rtrim((string)$pw['dir'], '/') === $home) {
                $out[$pw['name']] = $home;
            }
        }
        return $out;
    }

    /** Réplicas a las que copiar: nombre => ip. */
    private static function targets(): array
    {
        $out = [];
        foreach (ClusterService::getWebNodes() as $n) {
            $h = ClusterService::callNode((int)$n['id'], 'POST', 'api/cluster/action', ['action' => 'role-switch-health', 'payload' => []]);
            $health = $h['data']['result'] ?? null;
            if (empty($h['ok']) || !is_array($health) || ($health['role'] ?? '') !== 'slave' || ClusterDriftService::isFileCopyOnly($health)) {
                continue;
            }
            $ip = (string)parse_url((string)$n['api_url'], PHP_URL_HOST);
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                $out[(string)$n['name']] = $ip;
            }
        }
        return $out;
    }

    private static function sh(string $cmd, ?int &$rc = null): string
    {
        $o = [];
        exec($cmd . ' 2>&1', $o, $rc);
        return trim(implode("\n", array_slice($o, -4)));
    }

    /** @return array{ok:bool, lines:string[]} */
    public static function run(bool $forceDb = false): array
    {
        $lines = [];
        $fail = 0;
        @mkdir(self::WORK, 0711, true);
        $lock = fopen(self::WORK . '/.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            return ['ok' => true, 'lines' => ['ya hay una copia en marcha']];
        }
        if (Settings::get('cluster_role', '') !== 'master' || Settings::get('cluster_fenced', '0') === '1') {
            return ['ok' => true, 'lines' => ['este servidor no manda: no copia']];
        }
        $targets = self::targets();
        if (!$targets) {
            return ['ok' => false, 'lines' => ['ninguna réplica disponible']];
        }
        $ssh = 'ssh -o BatchMode=yes -o ConnectTimeout=8 -o IdentitiesOnly=yes -o StrictHostKeyChecking=accept-new -o UserKnownHostsFile='
            . FileSyncService::KNOWN_HOSTS . ' -i /root/.ssh/id_ed25519';
        $doDb = $forceDb || time() - (int)Settings::get('ai_threads_db_at', '0') >= self::DB_EVERY;
        foreach (self::homes() as $user => $home) {
            $snapErr = '';
            $snap = $doDb ? self::snapshot($user, $home, $snapErr) : null;
            if ($snapErr !== '') {
                $fail++;
                $lines[] = "{$user}: índice de Codex: {$snapErr}";
            }
            foreach ($targets as $name => $ip) {
                $asUser = 'cd / && runuser -u ' . $user . ' -- rsync';
                $src = implode(' ', array_map(static fn($r) => escapeshellarg("{$home}/./{$r}"), self::pathsOf($home)));
                $err = self::sh("rsync -rltpRuz --partial --timeout=120 --bwlimit=6000 -e " . escapeshellarg($ssh)
                    . ' --rsync-path=' . escapeshellarg($asUser) . " {$src} " . escapeshellarg("root@{$ip}:{$home}/"), $rc);
                // 24: un fichero desapareció mientras se copiaba (hilo en uso): normal.
                if ($rc !== 0 && $rc !== 24) {
                    $fail++;
                    $lines[] = "{$user} → {$name}: ERROR rsync {$rc} " . mb_substr($err, 0, 300);
                    continue;
                }
                if ($snap) {
                    $err = self::sendDatabases($user, $home, $snap, $ssh, $ip);
                    if ($err !== '') {
                        $fail++;
                        $lines[] = "{$user} → {$name}: índice de Codex: {$err}";
                        continue;
                    }
                }
                $lines[] = "{$user} → {$name}: OK" . ($snap ? ' (con índice de Codex)' : '');
            }
        }
        if ($doDb && !$fail) {
            Settings::set('ai_threads_db_at', (string)time());
        }
        if (!$fail) {
            Settings::set('ai_threads_ok_at', (string)time());
            Settings::set('ai_threads_warned', '0');
        }
        return ['ok' => !$fail, 'lines' => $lines];
    }

    /** Foto coherente de los índices de Codex, hecha por el propio usuario. Devuelve su carpeta o null si no hay. */
    private static function snapshot(string $user, string $home, string &$error): ?string
    {
        $dbs = array_filter(self::DATABASES, static fn(string $f): bool => self::plainPath($home, ".codex/{$f}"));
        if (!$dbs) {
            return null;
        }
        $dir = self::WORK . '/' . $user;
        if (!is_dir($dir)) {
            mkdir($dir, 0700);
            chown($dir, $user);
        }
        $py = 'import sqlite3,sys,os
s,d=sys.argv[1:3]
for f in sys.argv[3:]:
    a=os.path.join(s,f); b=os.path.join(d,f)
    m=max(os.path.getmtime(x) for x in (a,a+"-wal") if os.path.exists(x))
    if os.path.exists(b) and int(os.path.getmtime(b))==int(m): continue
    t=b+".new"
    if os.path.exists(t): os.remove(t)
    x=sqlite3.connect(a,timeout=20); y=sqlite3.connect(t); x.backup(y); y.execute("pragma journal_mode=delete"); y.close(); x.close()
    os.chmod(t,0o600); os.utime(t,(m,m)); os.replace(t,b)
';
        $err = self::sh('timeout 120 runuser -u ' . escapeshellarg($user) . ' -- python3 -I -c ' . escapeshellarg($py) . ' '
            . escapeshellarg("{$home}/.codex") . ' ' . escapeshellarg($dir) . ' ' . implode(' ', array_map('escapeshellarg', $dbs)), $rc);
        if ($rc !== 0) {
            $error = "ERROR {$rc} al hacer la foto: " . mb_substr($err, -300);
            return null;
        }
        return $dir;
    }

    /** Envía la foto y la pone en su sitio si allí nadie usa Codex y lo que hay es más viejo. '' si todo bien. */
    private static function sendDatabases(string $user, string $home, string $snap, string $ssh, string $ip): string
    {
        $in = "{$home}/.codex/.sync-in";
        $u = 'cd / && runuser -u ' . $user . ' -- ';
        $err = self::sh($ssh . ' ' . escapeshellarg("root@{$ip}") . ' ' . escapeshellarg($u . 'mkdir -p -m 700 ' . escapeshellarg($in)), $rc);
        if ($rc === 0) {
            $err = self::sh("rsync -rltpz --timeout=120 --bwlimit=6000 --include='*.sqlite' --exclude='*' -e " . escapeshellarg($ssh)
                . ' --rsync-path=' . escapeshellarg($u . 'rsync') . ' ' . escapeshellarg("{$snap}/") . ' ' . escapeshellarg("root@{$ip}:{$in}/"), $rc);
        }
        if ($rc !== 0) {
            return "ERROR {$rc} " . mb_substr($err, 0, 300);
        }
        $err = self::sh($ssh . ' ' . escapeshellarg("root@{$ip}") . ' '
            . escapeshellarg($u . 'sh -c ' . escapeshellarg(self::placeScript($in))), $rc);
        return $rc === 0 ? '' : "ERROR {$rc} " . mb_substr($err, 0, 300);
    }

    /** Guion que corre en la réplica como el usuario del hosting. */
    public static function placeScript(string $in): string
    {
        return 'cd ' . escapeshellarg($in) . ' || exit 1; pgrep -u "$(id -u)" -x codex >/dev/null && exit 0; '
            . 'for f in *.sqlite; do [ -f "$f" ] || continue; d="../$f"; n="$d"; [ "$d-wal" -nt "$d" ] && [ -s "$d-wal" ] && n="$d-wal"; '
            . 'if [ ! -e "$d" ] || [ "$f" -nt "$n" ]; then cp -p "$f" "$d.new" && rm -f "$d-wal" "$d-shm" && mv -f "$d.new" "$d" || exit 1; fi; done';
    }

    /** Un solo aviso si lleva más de un día sin poder copiar. */
    public static function warnIfStale(string $why): void
    {
        $ok = (int)Settings::get('ai_threads_ok_at', '0');
        if ($ok === 0) {
            Settings::set('ai_threads_ok_at', (string)time());   // primera vez: empieza a contar ahora
            return;
        }
        if (time() - $ok < 86400 || Settings::get('ai_threads_warned', '0') === '1') {
            return;
        }
        Settings::set('ai_threads_warned', '1');
        NotificationService::send('Los hilos de Claude y Codex llevan más de un día sin copiarse a la réplica',
            "Los hilos de " . gethostname() . " no se copian desde " . date('Y-m-d H:i', $ok) . ".\n\nMotivo: {$why}\n\n"
            . 'No afecta a las webs. Para probar a mano: php ' . PANEL_ROOT . '/bin/ai-threads-sync.php');
    }
}
