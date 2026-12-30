<?php
namespace MuseDockPanel\Services;

use MuseDockPanel\Settings;

/**
 * Una caída = un aviso al ocurrir y otro al terminar.
 *
 * El 2026-12-30 una caída con relevo sacó unos 20 correos: un aviso por síntoma, repetidos y desde varios
 * servidores. Ahora los avisos de una misma caída se apuntan en un «incidente» y solo se envía:
 *  1. al ocurrir: qué ha caído, quién manda y si las webs responden;
 *  2. al terminar: ha vuelto (y, si hubo relevo, está sincronizado), con el resumen de lo ocurrido.
 * Además, solo si hace falta: cae OTRO nodo, hay webs con error, no se sincroniza en 30 min, o un recordatorio cada
 * 12 h si sigue caído. Los avisos sin tipo (relevo abortado o fallido, hay que decidir algo) salen siempre al momento.
 *
 * Quién avisa: el que manda. Una copia solo avisa si su master no responde y nadie ha tomado el mando. El que vuelve
 * de una caída se calla una hora: al acabar, lo que siga roto vuelve a avisar de forma normal (SiteOutageService::rearm).
 *
 * Seguro por diseño: si no se puede guardar el incidente, los avisos salen como siempre. Todo queda en el registro.
 * Apagar: ajuste alerts_incident = 0.
 */
final class IncidentService
{
    /** Avisos que son consecuencia de la caída de otro nodo (en el que manda). */
    public const PEER_TYPES = ['failover', 'node_down', 'replication', 'lsyncd', 'mail_node', 'witness', 'config_mirror', 'ha_readiness'];

    public const WAIT = 240;            // espera máxima para contar el relevo en un solo aviso
    public const WAIT_SLAVE = 120;      // margen de una copia antes de decir que nadie ha tomado el mando
    public const BACK_STABLE = 180;     // el nodo lleva este rato respondiendo: ha vuelto
    public const SYNC_AFTER = 300;      // tras un relevo, cuándo se mira si ya está sincronizado
    public const SYNC_LIMIT = 2400;     // …y cuándo se avisa de que no lo está
    public const REMIND = 43200;
    public const HOLD = 3600;           // silencio del que vuelve, y del ruido no relacionado con el nodo caído

    /** Solo pruebas: carpeta aislada. */
    public static ?string $dir = null;
    /** Solo pruebas: hora simulada. */
    public static ?int $clock = null;

    private static function now(): int
    {
        return self::$clock ?? time();
    }

    public static function enabled(): bool
    {
        return Settings::get('alerts_incident', '1') !== '0';
    }

    private static function dir(): string
    {
        return self::$dir ?? ((defined('PANEL_ROOT') ? PANEL_ROOT : dirname(__DIR__, 2)) . '/storage/state/notify-incident');
    }

    public static function state(): array
    {
        $s = json_decode((string)@file_get_contents(self::dir() . '/state.json'), true);
        return is_array($s) ? $s : [];
    }

    /** Cambia el incidente con bloqueo (lo usan varios procesos). $fn recibe y devuelve el estado. false = no se pudo guardar. */
    private static function update(callable $fn): bool
    {
        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            return false;
        }
        $lock = @fopen($dir . '/lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            return false;
        }
        try {
            $json = json_encode($fn(self::state()), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $tmp = $dir . '/state.tmp';
            return $json !== false && @file_put_contents($tmp, $json) !== false && @rename($tmp, $dir . '/state.json');
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public static function isOpen(array $s): bool
    {
        return !empty($s['since']);
    }

    private static function opened(array $s, int $now): array
    {
        return self::isOpen($s) ? $s : ['since' => $now, 'nodes' => [], 'events' => [], 'closed' => $s['closed'] ?? []];
    }

    public static function withEvent(array $s, string $text, int $now): array
    {
        foreach ($s['events'] ?? [] as $e) {
            if ($e['text'] === $text) {
                return $s;
            }
        }
        if (count($s['events'] ?? []) < 40) {
            $s['events'][] = ['at' => $now, 'text' => $text];
        }
        return $s;
    }

    /** Nombre corto: «Filemon (154)» → «Filemon». */
    public static function short(string $name): string
    {
        return trim((string)preg_replace('/\s*\(.*\)\s*$/', '', $name)) ?: $name;
    }

    // ── Lo que van contando los vigilantes ──────────────────────────────────

    /** Un nodo lleva caído más del margen. true = lo cuenta el incidente (no enviar el aviso suelto). */
    public static function nodeDown(string $name, string $ip, string $diag, int $since): bool
    {
        if (!self::enabled() || AlertPolicyService::muted('node_down') || AlertPolicyService::inMaintenance()
            || SiteOutageService::quiet('node_down', $name . "\n" . $ip) || self::follower()) {
            return false;
        }
        return self::update(static function (array $s) use ($name, $ip, $diag, $since): array {
            $s = self::opened($s, self::now());
            // El mismo servidor apuntado antes solo por su IP: se le pone el nombre.
            if ($ip !== '' && isset($s['nodes'][$ip]) && $ip !== $name) {
                $s['nodes'][$name] = $s['nodes'][$ip];
                unset($s['nodes'][$ip]);
                foreach (['old_master', 'master_down'] as $k) {
                    if (($s[$k] ?? '') === $ip) {
                        $s[$k] = $name;
                    }
                }
            }
            if (!isset($s['nodes'][$name])) {
                $s['nodes'][$name] = ['ip' => $ip, 'since' => $since, 'diag' => $diag, 'told' => false];
                $s = self::withEvent($s, self::short($name) . ' deja de responder', $since);
            }
            return $s;
        });
    }

    /** Este servidor es copia y su master no responde. */
    public static function masterDown(string $masterIp, int $since): bool
    {
        if (!self::enabled() || AlertPolicyService::inMaintenance()) {
            return false;
        }
        $name = self::nodeName($masterIp);
        return self::update(static function (array $s) use ($name, $masterIp, $since): array {
            $s = self::opened($s, self::now());
            if (empty($s['master_down'])) {
                $s['master_down'] = $name;
                $s['master_ip'] = $masterIp;
                $s['master_down_at'] = self::now();
                $s['nodes'][$name] ??= ['ip' => $masterIp, 'since' => $since, 'diag' => '', 'told' => false];
                $s = self::withEvent($s, self::short($name) . ' (master) deja de responder', $since);
            }
            return $s;
        });
    }

    /** Este servidor empieza a tomar el mando: tarda un par de minutos y mientras no se dice «no hay relevo». */
    public static function promoting(): void
    {
        if (self::enabled() && self::isOpen(self::state())) {
            self::update(static function (array $s): array {
                $s['promoting_at'] = self::now();
                return $s;
            });
        }
    }

    /** Este servidor ha tomado el mando (ClusterService::promoteToMaster, salvo en un cambio de mando planificado). */
    public static function takeover(string $oldMasterIp): bool
    {
        if (!self::enabled()) {
            return false;
        }
        $name = $oldMasterIp !== '' ? self::nodeName($oldMasterIp) : '';
        $hb = (int)strtotime((string)Settings::get('cluster_master_last_heartbeat', ''));
        return self::update(static function (array $s) use ($name, $oldMasterIp, $hb): array {
            $now = self::now();
            $s = self::opened($s, $now);
            unset($s['returning'], $s['takeover_told']);
            $s['takeover'] = $now;
            $s['back_since'] = 0;
            $s['old_master'] = ($s['master_down'] ?? '') ?: $name;
            if ($s['old_master'] !== '') {
                $s['nodes'][$s['old_master']] ??= ['ip' => $oldMasterIp, 'since' => $hb > $now - 86400 ? $hb : $now, 'diag' => '', 'told' => false];
            }
            return self::withEvent($s, 'Este servidor toma el mando', $now);
        });
    }

    /** El relevo ha movido el DNS (FailoverService::transitionTo). $failed: registros que no se pudieron cambiar. */
    public static function dnsMoved(int $failed): bool
    {
        $s = self::state();
        if (!self::enabled() || !self::isOpen($s) || empty($s['takeover']) || !empty($s['takeover_told'])) {
            return false;
        }
        return self::update(static function (array $s) use ($failed): array {
            $s['dns'] = ['failed' => $failed];
            return self::withEvent($s, 'DNS movido a este servidor' . ($failed ? " ({$failed} registros han fallado)" : ''), self::now());
        });
    }

    /** Resultado de la prueba de las webs. true = lo cuenta el incidente. */
    public static function webs(int $ok, int $total, array $badDomains): bool
    {
        $s = self::state();
        if (!self::enabled() || !self::isOpen($s) || empty($s['takeover']) || !empty($s['takeover_told'])) {
            return false;
        }
        return self::update(static function (array $s) use ($ok, $total, $badDomains): array {
            $s['webs'] = ['ok' => $ok, 'total' => $total, 'bad' => array_slice($badDomains, 0, 30)];
            return $s;
        });
    }

    /** NotificationService::send: ¿este aviso es parte del incidente? true = apuntado, no se envía. */
    public static function capture(string $type, string $subject, string $message): bool
    {
        if (!self::enabled() || $type === '') {
            return false;
        }
        // Si el cluster-worker no está pasando, nadie contaría el incidente: que salga.
        $tick = (int)@filemtime(self::dir() . '/tick');
        if (\time() - $tick > 900 && self::uptime() > 900) {
            return false;
        }
        $s = self::state();
        $follower = self::follower();
        $mark = [];
        if (self::fenced() && empty($s['returning']) && ($s['closed']['fence'] ?? '') !== self::fenceId()) {
            $mark = ['returning' => true];    // vuelve apartado: el que manda ya lo está contando (una vez por apartado)
            $s = ['closed' => $s['closed'] ?? []];    // lo que contaba antes de caer ya no vale
        } elseif (!self::isOpen($s)) {
            if (!$follower || self::fenced() || self::masterAlive()) {
                return false;                     // una copia sin noticias de su master: se espera a saber qué pasa
            }
        }
        if (!self::belongs($s + $mark, $type, $subject . "\n" . $message, $follower, self::now())) {
            return false;
        }
        $done = self::update(static function (array $s) use ($mark, $type, $subject): array {
            if ($mark && empty($s['returning'])) {
                $s = ['closed' => $s['closed'] ?? []];
            }
            $s = self::withEvent(self::opened($s, self::now()) + $mark, $subject, self::now());
            $s['types'] = array_values(array_unique(array_merge($s['types'] ?? [], [$type])));
            return $s;
        });
        if ($done) {
            LogService::log('notify.incident', $type, 'Apuntado en el incidente, no enviado: ' . $subject);
        }
        return $done;
    }

    /** Pura: ¿el aviso es de esta caída? */
    public static function belongs(array $s, string $type, string $text, bool $follower, int $now): bool
    {
        if ($follower && !empty($s['returning'])) {
            return $type === 'failover' || NotificationDigestService::isGroupable($type);
        }
        if (!in_array($type, self::PEER_TYPES, true)) {
            return false;       // un servicio parado o una web con error AQUÍ avisa siempre
        }
        if ($type === 'failover' || $now - (int)($s['since'] ?? $now) < self::HOLD) {
            return true;
        }
        foreach ($s['nodes'] ?? [] as $name => $n) {
            foreach ([self::short((string)$name), (string)($n['ip'] ?? '')] as $a) {
                if (strlen($a) >= 3 && stripos($text, $a) !== false) {
                    return true;
                }
            }
        }
        return false;
    }

    /** ¿El aviso final ya dijo que se puede devolver el mando? (failover-worker lo repetía al rato) */
    public static function coversReturn(): bool
    {
        $s = self::state();
        return self::enabled() && ((self::isOpen($s) && !empty($s['takeover']))
            || (!empty($s['closed']['takeover']) && self::now() - (int)$s['closed']['at'] < 86400));
    }

    // ── Decidir y enviar (cluster-worker, cada minuto) ──────────────────────

    public static function tick(): array
    {
        if (!is_dir(self::dir())) {
            @mkdir(self::dir(), 0750, true);
        }
        @touch(self::dir() . '/tick');
        $s = self::state();
        if (!self::isOpen($s) || (int)($s['retry_at'] ?? 0) > self::now()) {
            return [];
        }
        $facts = [
            'follower' => self::follower(),
            'master_ip' => (string)Settings::get('cluster_master_ip', ''),
            'host' => ucfirst(explode('.', (string)gethostname())[0]),
            'down' => array_values(array_map(static fn($n) => (string)$n['name'],
                array_filter(ClusterService::getUnreachableNodes(2), static fn($n) => empty($n['standby'])))),
            'master_alive' => self::masterAlive(),
            'sync' => static fn(string $name): array => self::syncProblems($name),
        ];
        [$new, $msgs, $closed] = self::decide($s, $facts, self::now());
        $sent = true;
        foreach ($msgs as [$subject, $short, $detail]) {
            $sent = NotificationService::deliver($subject, $short . ($detail !== '' ? "\n\n" . $detail : ''), 'failover', $short) && $sent;
        }
        if ($msgs && !$sent && (int)($s['fails'] ?? 0) < 12) {
            // Sin red o sin correo: se reintenta cada 5 min (hasta 1 h) en vez de darlo por contado.
            self::update(static function (array $cur): array {
                $cur['fails'] = (int)($cur['fails'] ?? 0) + 1;
                $cur['retry_at'] = self::now() + 290;
                return $cur;
            });
            return ['aviso del incidente no enviado: se reintenta'];
        }
        self::update(static function (array $cur) use ($new, $closed, $s): array {
            if ($closed) {
                return ['closed' => ['at' => self::now(), 'takeover' => !empty($s['takeover']), 'fence' => !empty($s['returning']) ? self::fenceId() : ($s['closed']['fence'] ?? '')]];
            }
            // Lo apuntado por otros procesos mientras se enviaba no se pierde.
            $new['events'] = $cur['events'] ?? $new['events'] ?? [];
            $new['nodes'] = ($new['nodes'] ?? []) + ($cur['nodes'] ?? []);
            $new['types'] = $cur['types'] ?? $new['types'] ?? [];
            foreach (['takeover', 'old_master', 'dns', 'webs', 'master_down', 'master_ip', 'promoting_at'] as $k) {
                if (!isset($new[$k]) && isset($cur[$k])) {
                    $new[$k] = $cur[$k];
                }
            }
            unset($new['fails'], $new['retry_at']);
            return $new;
        });
        if ($closed) {
            SiteOutageService::rearm($s['types'] ?? []);
            LogService::log('notify.incident', 'end', 'Fin del incidente: ' . count($s['events'] ?? []) . ' sucesos apuntados');
        }
        return array_map(static fn($m) => 'incidente: ' . $m[0], $msgs) ?: ($closed ? ['incidente cerrado'] : []);
    }

    /**
     * Pura: qué enviar ahora. @return array{0:array,1:array<int,array{0:string,1:string,2:string}>,2:bool}
     * estado nuevo, mensajes [asunto, texto corto, detalle] y si el incidente se cierra.
     */
    public static function decide(array $s, array $f, int $now): array
    {
        $host = $f['host'];
        $isMaster = !$f['follower'];
        $names = static fn(array $n): string => implode(', ', array_map([self::class, 'short'], $n));

        // Este servidor es el que vuelve: callado; al acabar, lo que siga roto avisa por su cuenta.
        if (!$isMaster && empty($s['master_down'])) {
            if (empty($s['returning']) && !empty($f['master_alive'])) {
                $s['back_since'] = ($s['back_since'] ?? 0) ?: $now;      // no era una caída: se deja asentar
                return [$s, [], $now - $s['back_since'] >= self::SYNC_AFTER];
            }
            return [$s, [], $now - (int)$s['since'] >= self::HOLD];
        }

        // Copia con el master caído y nadie ha tomado el mando.
        if (!$isMaster) {
            if (!empty($s['takeover']) || $now - (int)($s['promoting_at'] ?? 0) < 600) {
                // Tomando el mando ahora mismo (o el rol leído al empezar la pasada es el de antes).
                return [$s, [], $now - max((int)($s['takeover'] ?? 0), (int)($s['promoting_at'] ?? 0)) >= self::HOLD];
            }
            if ($f['master_ip'] !== ($s['master_ip'] ?? $f['master_ip'])) {
                return [$s, [], true];      // otro servidor ha tomado el mando: lo cuenta él
            }
            $m = self::short((string)$s['master_down']);
            $since = (int)($s['nodes'][$s['master_down']]['since'] ?? $s['since']);
            if (!empty($f['master_alive'])) {
                $s['back_since'] = ($s['back_since'] ?? 0) ?: $now;
                if ($now - $s['back_since'] < self::BACK_STABLE) {
                    return [$s, [], false];
                }
                if (empty($s['told_at'])) {
                    return [$s, [], true];  // corte corto que no se llegó a avisar
                }
                $mins = self::mins($since, $s['back_since']);
                return [$s, [["{$m} ha vuelto (estuvo {$mins} sin responder)",
                    "{$m} vuelve a responder y sigue mandando. No hubo relevo. No tienes que hacer nada.", self::summary($s)]], true];
            }
            $s['back_since'] = 0;
            if (empty($s['told_at'])) {
                if ($now - (int)($s['master_down_at'] ?? $s['since']) < self::WAIT_SLAVE) {
                    return [$s, [], false];
                }
                $s['told_at'] = $now;
                return [$s, [["{$m} no responde y todavía NO hay relevo",
                    "{$m} (el que manda) lleva " . self::mins($since, $now) . " sin responder. Sus webs y servicios pueden estar caídos.\n"
                    . "{$host} es su copia y todavía no ha tomado el mando. Para hacerlo tú: panel de {$host} → Dashboard → Tomar el mando.", self::summary($s)]], false];
            }
            return self::remind($s, $now, $m, "Nadie ha tomado el mando. Para hacerlo: panel de {$host} → Dashboard → Tomar el mando.");
        }

        // Este servidor manda. Primero, contar el relevo (con el DNS y las webs ya comprobados, si llegan a tiempo).
        if (!empty($s['takeover']) && empty($s['takeover_told'])) {
            if ((!isset($s['dns']) || !isset($s['webs'])) && $now - (int)$s['takeover'] < self::WAIT) {
                return [$s, [], false];
            }
            $old = self::short((string)($s['old_master'] ?? ''));
            $w = $s['webs'] ?? null;
            $bad = $w['bad'] ?? [];
            $webs = $w === null ? 'Las webs aún no se han podido comprobar.'
                : ($bad ? "Webs funcionando: {$w['ok']} de {$w['total']}. Con error: " . implode(', ', array_slice($bad, 0, 8)) . (count($bad) > 8 ? '…' : '')
                    : "Webs funcionando: {$w['ok']} de {$w['total']}.");
            $dns = !isset($s['dns']) ? "\nEl cambio de DNS no consta como hecho: revísalo en el Dashboard."
                : ($s['dns']['failed'] > 0 ? "\n{$s['dns']['failed']} registros DNS no se han podido cambiar: revísalo en el Dashboard." : '');
            $isDown = $old !== '' && (in_array($s['old_master'], $f['down'], true) || !empty($s['master_down']));
            foreach ($s['nodes'] as $k => $n) {
                if ($k === ($s['old_master'] ?? '')) {
                    $s['nodes'][$k]['told'] = true;
                }
            }
            $s['takeover_told'] = $s['told_at'] = $now;
            $s['master_down'] = '';
            return [$s, [[$isDown ? "{$old} ha caído: {$host} ha tomado el mando" : "{$host} ha tomado el mando",
                $webs . $dns . "\n" . ($bad || $dns !== '' ? 'Conviene que lo mires.' : 'No tienes que hacer nada.')
                . ($old !== '' ? " Te llegará otro aviso cuando {$old} vuelva y esté sincronizado." : ''), self::summary($s)]], false];
        }

        // Nodos caídos que aún no se han contado.
        $msgs = [];
        $new = array_keys(array_filter($s['nodes'] ?? [], static fn($n, $k) => empty($n['told']) && in_array($k, $f['down'], true), ARRAY_FILTER_USE_BOTH));
        if ($new) {
            $diag = trim(implode("\n\n", array_filter(array_map(static fn($k) => (string)$s['nodes'][$k]['diag'], $new))));
            foreach ($new as $k) {
                $s['nodes'][$k]['told'] = true;
            }
            $s['told_at'] = $now;
            $s['back_since'] = 0;
            $since = min(array_map(static fn($k) => (int)$s['nodes'][$k]['since'], $new));
            return [$s, [[$names($new) . (count($new) > 1 ? ' no responden' : ' no responde') . ' (' . self::mins($since, $now) . ')',
                "{$host} sigue mandando y funciona con normalidad. Te llegará otro aviso cuando " . (count($new) > 1 ? 'vuelvan.' : 'vuelva.'), $diag]], false];
        }
        $still = array_values(array_intersect(array_keys($s['nodes'] ?? []), $f['down']));
        if ($still) {
            $s['back_since'] = 0;
            return self::remind($s, $now, $names($still), "{$host} sigue mandando.");
        }
        $s['back_since'] = ($s['back_since'] ?? 0) ?: $now;
        $quiet = $now - $s['back_since'];
        if (empty($s['takeover'])) {
            if ($quiet < self::BACK_STABLE) {
                return [$s, [], false];
            }
            $told = array_filter($s['nodes'] ?? [], static fn($n) => !empty($n['told']));
            if (!$told) {
                return [$s, [], true];      // volvió antes de contarlo
            }
            $mins = self::mins(min(array_column($told, 'since')), $s['back_since']);
            return [$s, [[$names(array_keys($told)) . (count($told) > 1 ? ' han vuelto' : ' ha vuelto') . " (estuvo {$mins} sin responder)",
                'Vuelve a responder. Si algo no se pone al día solo, llegará su aviso.', self::summary($s)]], true];
        }

        // Tras un relevo: no basta con que responda, tiene que ser ya copia al día.
        if ($quiet < self::SYNC_AFTER) {
            return [$s, $msgs, false];
        }
        $oldFull = (string)($s['old_master'] ?? '');
        $old = self::short($oldFull);
        if ($oldFull === '') {
            return [$s, [], true];
        }
        $bad = ($f['sync'])($oldFull);
        $mins = self::mins((int)($s['nodes'][$oldFull]['since'] ?? $s['since']), $s['back_since']);
        if (!$bad) {
            return [$s, [["{$old} ha vuelto y está sincronizado (estuvo {$mins} sin responder)",
                "{$host} sigue mandando y {$old} ya es su copia al día. No tienes que hacer nada.\n"
                . "Si quieres devolverle el mando: Dashboard → Pasar el mando a… {$old}.", self::summary($s)]], true];
        }
        if ($quiet < self::SYNC_LIMIT) {
            return [$s, [], false];
        }
        return [$s, [["{$old} ha vuelto, pero NO está sincronizado",
            "{$host} sigue mandando y las webs funcionan, pero {$old} aún no sirve de copia. Falta: " . implode('; ', $bad) . ".\n"
            . 'Hay que revisarlo: mientras tanto no hay servidor de relevo.', self::summary($s)]], true];
    }

    private static function remind(array $s, int $now, string $who, string $extra): array
    {
        if ($now - (int)($s['told_at'] ?? $now) < self::REMIND) {
            return [$s, [], false];
        }
        $s['told_at'] = $now;
        return [$s, [["{$who} sigue sin responder", $extra . ' Recordatorio cada 12 horas.', self::summary($s)]], false];
    }

    private static function mins(int $from, int $to): string
    {
        $m = max(1, (int)round(($to - $from) / 60));
        return $m < 120 ? "{$m} min" : round($m / 60, 1) . ' h';
    }

    private static function summary(array $s): string
    {
        $ev = $s['events'] ?? [];
        usort($ev, static fn($a, $b) => $a['at'] <=> $b['at']);
        return $ev ? "── Qué ha pasado ──\n" . implode("\n", array_map(static fn($e) => gmdate('H:i', (int)$e['at']) . ' UTC  ' . $e['text'], $ev)) : '';
    }

    // ── Datos de este servidor ──────────────────────────────────────────────

    private static function follower(): bool
    {
        return Settings::get('cluster_role', 'standalone') === 'slave' || self::fenced();
    }

    private static function fenced(): bool
    {
        return is_file(FailoverSafetyService::FENCE_FLAG) || Settings::get('cluster_fenced', '0') === '1';
    }

    private static function fenceId(): string
    {
        return (string)(@filemtime(FailoverSafetyService::FENCE_FLAG) ?: Settings::get('cluster_fenced_at', ''));
    }

    private static function uptime(): float
    {
        return (float)@file_get_contents('/proc/uptime');
    }

    private static function masterAlive(): bool
    {
        $hb = (string)Settings::get('cluster_master_last_heartbeat', '');
        return $hb !== '' && self::now() - (int)strtotime($hb) < 150;
    }

    private static function node(string $nameOrIp): ?array
    {
        $public = [];
        try {
            foreach (FailoverService::getServers() as $f) {
                if ((string)($f['ip'] ?? '') === $nameOrIp) {
                    $public[] = self::short(strtolower(explode('.', (string)($f['name'] ?? ''))[0]));
                }
            }
        } catch (\Throwable) {
        }
        foreach (ClusterService::getNodes() as $n) {
            $ip = (string)(parse_url((string)($n['api_url'] ?? ''), PHP_URL_HOST) ?: '');
            if ((string)$n['name'] === $nameOrIp || $ip === $nameOrIp || in_array(strtolower(self::short((string)$n['name'])), $public, true)) {
                return $n;
            }
        }
        return null;
    }

    private static function nodeName(string $ip): string
    {
        return (string)(self::node($ip)['name'] ?? $ip);
    }

    /** Qué le falta para ser copia al día (vacío = nada). */
    private static function syncProblems(string $name): array
    {
        $n = self::node($name);
        if ($n === null) {
            return ['no figura entre los nodos del clúster'];
        }
        try {
            $pre = RoleSwitchService::preflight((int)$n['id']);
        } catch (\Throwable $e) {
            return ['no se ha podido comprobar (' . $e->getMessage() . ')'];
        }
        return !empty($pre['ok']) ? [] : (array_values(array_map(static fn($c) => $c['name'] . ' (' . $c['detail'] . ')',
            array_filter($pre['checks'] ?? [], static fn($c) => !$c['ok'] && $c['blocking']))) ?: ['las comprobaciones no han terminado']);
    }
}
