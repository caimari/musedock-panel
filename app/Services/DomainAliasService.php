<?php
namespace MuseDockPanel\Services;

use MuseDockPanel\Database;

class DomainAliasService
{
    /**
     * Get all aliases/redirects for an account.
     */
    public static function getAll(int $accountId): array
    {
        return Database::fetchAll(
            "SELECT * FROM hosting_domain_aliases WHERE hosting_account_id = :id ORDER BY type, domain",
            ['id' => $accountId]
        );
    }

    /**
     * Get aliases only (type=alias).
     */
    public static function getAliases(int $accountId): array
    {
        return Database::fetchAll(
            "SELECT * FROM hosting_domain_aliases WHERE hosting_account_id = :id AND type = 'alias' ORDER BY domain",
            ['id' => $accountId]
        );
    }

    /**
     * Get redirects only (type=redirect).
     */
    public static function getRedirects(int $accountId): array
    {
        return Database::fetchAll(
            "SELECT * FROM hosting_domain_aliases WHERE hosting_account_id = :id AND type = 'redirect' ORDER BY domain",
            ['id' => $accountId]
        );
    }

    /**
     * Get alias domains as flat array (for Caddy rebuild).
     */
    public static function getAliasDomains(int $accountId): array
    {
        $rows = self::getAliases($accountId);
        return array_column($rows, 'domain');
    }

    /**
     * Validate a domain for alias/redirect use.
     */
    public static function validateDomain(string $domain, int $excludeAccountId = 0): ?string
    {
        $domain = strtolower(trim($domain));

        if (empty($domain)) {
            return 'El dominio es obligatorio.';
        }

        // Basic format check
        if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $domain)) {
            return 'Formato de dominio inválido.';
        }

        // Check against hosting_accounts
        $existing = Database::fetchOne(
            "SELECT id, domain FROM hosting_accounts WHERE domain = :d",
            ['d' => $domain]
        );
        if ($existing) {
            return "El dominio '{$domain}' ya tiene un hosting propio.";
        }

        // Check against hosting_domain_aliases (exclude self if editing)
        $existingAlias = Database::fetchOne(
            "SELECT id, hosting_account_id FROM hosting_domain_aliases WHERE domain = :d",
            ['d' => $domain]
        );
        if ($existingAlias && (int)$existingAlias['hosting_account_id'] !== $excludeAccountId) {
            return "El dominio '{$domain}' ya está en uso como alias o redirección.";
        }

        // Check www variant
        $wwwDomain = "www.{$domain}";
        $existingWww = Database::fetchOne(
            "SELECT id FROM hosting_accounts WHERE domain = :d",
            ['d' => $wwwDomain]
        );
        if ($existingWww) {
            return "El dominio 'www.{$domain}' ya tiene un hosting propio.";
        }

        return null; // Valid
    }

    /**
     * Add a domain alias (same content as main domain).
     */
    public static function addAlias(int $accountId, string $domain): array
    {
        $domain = strtolower(trim($domain));
        $error = self::validateDomain($domain, $accountId);
        if ($error) {
            return ['ok' => false, 'error' => $error];
        }

        $account = Database::fetchOne("SELECT * FROM hosting_accounts WHERE id = :id", ['id' => $accountId]);
        if (!$account) {
            return ['ok' => false, 'error' => 'Cuenta no encontrada.'];
        }

        // Insert DB
        $id = Database::insert('hosting_domain_aliases', [
            'hosting_account_id' => $accountId,
            'domain'             => $domain,
            'type'               => 'alias',
            'redirect_code'      => 301,
            'preserve_path'      => true,
        ]);

        // Rebuild Caddy route with all aliases
        $rebuildOk = self::rebuildCaddyRoute($account);

        // Si este dominio tuvo antes una ruta de redirección suelta (redirect-<dominio>) en Caddy, queda huérfana
        // y, si algún día el orden de rutas cambia, taparía al alias en silencio (img.picalias.com, 2026-10-19).
        try {
            SystemService::removeCaddyRedirectRoute($domain);
        } catch (\Throwable) {
        }

        return [
            'ok'    => true,
            'id'    => $id,
            'caddy' => $rebuildOk,
        ];
    }

    /**
     * Add a domain redirect (301/302 to main domain).
     */
    public static function addRedirect(int $accountId, string $domain, int $code = 301, bool $preservePath = true): array
    {
        $domain = strtolower(trim($domain));
        $error = self::validateDomain($domain, $accountId);
        if ($error) {
            return ['ok' => false, 'error' => $error];
        }

        $account = Database::fetchOne("SELECT * FROM hosting_accounts WHERE id = :id", ['id' => $accountId]);
        if (!$account) {
            return ['ok' => false, 'error' => 'Cuenta no encontrada.'];
        }

        // Add Caddy redirect route
        $caddyRouteId = SystemService::addCaddyRedirectRoute($domain, $account['domain'], $code, $preservePath);

        // Insert DB
        $id = Database::insert('hosting_domain_aliases', [
            'hosting_account_id' => $accountId,
            'domain'             => $domain,
            'type'               => 'redirect',
            'redirect_code'      => $code,
            'preserve_path'      => $preservePath,
            'caddy_route_id'     => $caddyRouteId,
        ]);

        return [
            'ok'    => true,
            'id'    => $id,
            'caddy' => $caddyRouteId !== null,
        ];
    }

    /**
     * Remove an alias or redirect by ID.
     */
    public static function remove(int $aliasId): array
    {
        $row = Database::fetchOne("SELECT * FROM hosting_domain_aliases WHERE id = :id", ['id' => $aliasId]);
        if (!$row) {
            return ['ok' => false, 'error' => 'No encontrado.'];
        }

        $account = Database::fetchOne("SELECT * FROM hosting_accounts WHERE id = :id", ['id' => (int)$row['hosting_account_id']]);

        // Delete from DB
        Database::delete('hosting_domain_aliases', 'id = :id', ['id' => $aliasId]);

        if ($row['type'] === 'alias' && $account) {
            // Rebuild Caddy route without this alias
            self::rebuildCaddyRoute($account);
        } elseif ($row['type'] === 'redirect') {
            // Remove redirect Caddy route
            SystemService::removeCaddyRedirectRoute($row['domain']);
        }

        return ['ok' => true, 'domain' => $row['domain'], 'type' => $row['type']];
    }

    /**
     * Rebuild Caddy route for an account including all aliases.
     */
    public static function rebuildCaddyRoute(array $account): bool
    {
        $aliases = self::getAliasDomains((int)$account['id']);
        $routeId = SystemService::rebuildCaddyRouteWithAliases(
            $account['domain'],
            $aliases,
            $account['document_root'],
            $account['username'],
            $account['php_version'] ?? '8.3'
        );
        return $routeId !== null;
    }

    /**
     * Repone en Caddy las rutas de los hostings activos (y sus redirecciones) que falten.
     * Esas rutas solo viven en el runtime de Caddy: un arranque sin --resume o un
     * "caddy reload" desde el Caddyfile las borra y la web se queda sin servir ni
     * certificado (vocal9.com en asterisk, 2026-10-05). Solo AÑADE lo que falta: no toca
     * una ruta que ya existe ni un dominio que ya sirve otra ruta (p. ej. un bloque fijo
     * del Caddyfile). Devuelve [dominio => resultado] de lo que ha hecho o fallado.
     */
    public static function ensureRuntimeRoutes(): array
    {
        $config = require PANEL_ROOT . '/config/panel.php';
        $api = $config['caddy']['api_url'] ?? 'http://localhost:2019';
        // Límite corto: si la API de Caddy no responde, no bloquear al que llama (worker).
        $ctx = stream_context_create(['http' => ['timeout' => 5]]);
        $raw = @file_get_contents("{$api}/config/apps/http/servers", false, $ctx);
        $servers = json_decode((string)$raw, true);
        if (!is_array($servers)) {
            return [];
        }
        // En un slave, las webs que el master sirve desde su Caddyfile quedan aparte
        // (ConfigMirrorService) y se ponen al tomar el mando: no crearles ruta del panel.
        $masterCaddyfile = (string)@file_get_contents('/var/lib/musedock/Caddyfile.from-master');
        $served = [];
        foreach ($servers as $srv) {
            foreach ((is_array($srv) ? ($srv['routes'] ?? []) : []) as $route) {
                foreach (($route['match'] ?? []) as $m) {
                    foreach (($m['host'] ?? []) as $h) {
                        $served[strtolower((string)$h)] = true;
                    }
                }
            }
        }
        $routeExists = static function (string $id) use ($api): bool {
            $ch = curl_init("{$api}/id/" . rawurlencode($id));
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3]);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            return $code === 200 && trim((string)$body) !== '' && trim((string)$body) !== 'null';
        };

        $out = [];
        $accounts = Database::fetchAll("SELECT * FROM hosting_accounts WHERE status = 'active' ORDER BY id");
        foreach ($accounts as $acc) {
            $domain = strtolower(trim((string)$acc['domain']));
            if ($domain === '' || empty($acc['document_root']) || !is_dir((string)$acc['document_root'])) {
                continue;
            }
            if ($masterCaddyfile !== ''
                && preg_match('/(^|[\s,\/])' . preg_quote($domain, '/') . '(:\d+)?[\s,{]/m', $masterCaddyfile)) {
                continue;
            }
            $routeId = (string)($acc['caddy_route_id'] ?: SystemService::caddyRouteId($domain));
            $present = $routeExists($routeId);
            // La ruta existe pero le faltan alias (img.picalias.com, 2026-10-18: el alias se añadió
            // en mortadelo y la ruta de filemon no lo llevaba: sin ruta ni certificado tras el relevo).
            $missingAliases = $present ? self::aliasesMissingFromRoute($api, $routeId, self::getAliasDomains((int)$acc['id'])) : [];
            if ((!$present && !isset($served[$domain])) || $missingAliases) {
                $ok = SystemService::rebuildCaddyRouteWithAliases(
                    $domain,
                    self::getAliasDomains((int)$acc['id']),
                    (string)$acc['document_root'],
                    (string)$acc['username'],
                    (string)($acc['php_version'] ?? '8.3') ?: '8.3',
                    (string)($acc['hosting_type'] ?? 'php') ?: 'php'
                ) !== null;
                $out[$domain] = $ok
                    ? ($missingAliases ? 'ruta rehecha con los alias que faltaban: ' . implode(', ', $missingAliases) : 'ruta repuesta')
                    : 'FALLO al reponer la ruta';
            }
            foreach (self::getRedirects((int)$acc['id']) as $r) {
                $from = strtolower(trim((string)$r['domain']));
                if ($from === '' || isset($served[$from]) || $routeExists('redirect-' . str_replace('.', '-', $from))) {
                    continue;
                }
                $ok = SystemService::addCaddyRedirectRoute($from, $domain, (int)$r['redirect_code'], (bool)$r['preserve_path']) !== null;
                $out[$from] = $ok ? "redirección a {$domain} repuesta" : 'FALLO al reponer la redirección';
            }
            // Subdominios del hosting (api., portal.…): antes no se reponían y, tras un
            // cambio de mando, se quedaban sin ruta ni certificado (error 525 con proxy).
            foreach (Database::fetchAll("SELECT * FROM hosting_subdomains WHERE account_id = :id AND status = 'active'", ['id' => (int)$acc['id']]) as $sub) {
                $host = strtolower(trim((string)$sub['subdomain']));
                if ($host === '' || isset($served[$host]) || empty($sub['document_root']) || !is_dir((string)$sub['document_root'])) {
                    continue;
                }
                if ($masterCaddyfile !== ''
                    && preg_match('/(^|[\s,\/])' . preg_quote($host, '/') . '(:\d+)?[\s,{]/m', $masterCaddyfile)) {
                    continue;
                }
                if ($routeExists((string)($sub['caddy_route_id'] ?: SystemService::caddyRouteId($host)))) {
                    continue;
                }
                $ok = SystemService::addCaddyRoute(
                    $host,
                    (string)$sub['document_root'],
                    (string)$acc['username'],
                    (string)($sub['php_version'] ?? '') ?: ((string)($acc['php_version'] ?? '8.3') ?: '8.3'),
                    (string)($sub['hosting_type'] ?? 'php') ?: 'php'
                ) !== null;
                $out[$host] = $ok ? 'ruta del subdominio repuesta' : 'FALLO al reponer la ruta del subdominio';
            }
        }
        $order = self::fixWildcardOrder((string)$api);
        if ($order !== '') {
            $out['*'] = $order;
        }
        foreach ($out as $d => $res) {
            try {
                LogService::log('caddy.routes', $d, 'Ruta de Caddy que faltaba: ' . $res);
            } catch (\Throwable) {
            }
        }
        return $out;
    }

    /**
     * Caddy usa la primera ruta que casa: un comodín (*.dominio) puesto antes que la ruta de un nombre concreto
     * la tapa (2026-12-30: finder.musedock.com daba «Dominio no configurado» en Filemon porque su ruta se añadió
     * después del comodín del CMS). Devuelve la lista con esos comodines detrás de la última ruta que tapaban, o
     * null si no hay nada que mover. Pura: rutas decodificadas como objetos (conservan los {} vacíos).
     */
    public static function wildcardsLast(array $routes): ?array
    {
        $hosts = static function ($r): array {
            $o = [];
            foreach ((array)($r->match ?? []) as $m) {
                foreach ((array)($m->host ?? []) as $h) {
                    $o[] = strtolower((string)$h);
                }
            }
            return $o;
        };
        $moved = false;
        for ($i = count($routes) - 1; $i >= 0; $i--) {
            $wild = $hosts($routes[$i]);
            if (!$wild || array_filter($wild, static fn($h) => !str_starts_with($h, '*.'))) {
                continue;
            }
            $before = [];
            for ($k = 0; $k < $i; $k++) {
                $before += array_flip($hosts($routes[$k]));
            }
            $to = null;
            for ($j = $i + 1; $j < count($routes); $j++) {
                $hs = $hosts($routes[$j]);
                if (!$hs) {
                    break;      // ruta para cualquier nombre: el comodín tiene que seguir delante
                }
                foreach ($hs as $h) {
                    foreach ($wild as $w) {
                        if (!isset($before[$h]) && !str_starts_with($h, '*.')
                            && str_ends_with($h, substr($w, 1)) && substr_count($h, '.') === substr_count($w, '.')) {
                            $to = $j;
                        }
                    }
                }
            }
            if ($to !== null) {
                $r = array_splice($routes, $i, 1);
                array_splice($routes, $to, 0, $r);
                $moved = true;
            }
        }
        return $moved ? $routes : null;
    }

    /** Aplica wildcardsLast() al Caddy en marcha, en un solo cambio y solo si nadie lo ha tocado entretanto (ETag). */
    private static function fixWildcardOrder(string $api): string
    {
        $url = rtrim($api, '/') . '/config/apps/http/servers/srv0/routes';
        $etag = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
            CURLOPT_HEADERFUNCTION => static function ($c, string $l) use (&$etag): int {
                if (stripos($l, 'etag:') === 0) {
                    $etag = trim(substr($l, 5));
                }
                return strlen($l);
            }]);
        $list = json_decode((string)curl_exec($ch));
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $new = $code === 200 && $etag !== '' && is_array($list) ? self::wildcardsLast($list) : null;
        if ($new === null) {
            return '';
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => 'PATCH', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_POSTFIELDS => json_encode($new, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'If-Match: ' . $etag]]);
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $code >= 200 && $code < 300 ? 'comodín colocado detrás de las webs concretas que tapaba'
            : ($code === 412 ? '' : "FALLO al recolocar el comodín (HTTP {$code})");   // 412: otro cambió la lista; se reintenta en la próxima pasada
    }

    /**
     * Alias del hosting que la ruta viva de Caddy no lleva entre sus hosts. Si no se puede leer
     * la ruta devuelve [] (no tocar nada ante la duda). Un alias que ya sirve otra ruta propia
     * (p. ej. una redirección con ese nombre) tampoco cuenta como pendiente.
     */
    public static function aliasesMissingFromRoute(string $api, string $routeId, array $aliases): array
    {
        if (!$aliases) return [];
        $ctx = stream_context_create(['http' => ['timeout' => 5]]);
        $route = json_decode((string)@file_get_contents("{$api}/id/" . rawurlencode($routeId), false, $ctx), true);
        if (!is_array($route)) return [];
        $hosts = [];
        foreach (($route['match'] ?? []) as $m) {
            foreach (($m['host'] ?? []) as $h) {
                $hosts[strtolower((string)$h)] = true;
            }
        }
        if (!$hosts) return [];
        $missing = [];
        foreach ($aliases as $a) {
            $a = strtolower(trim((string)$a));
            if ($a !== '' && !isset($hosts[$a])) $missing[] = $a;
        }
        return $missing;
    }

    /**
     * Rebuild all Caddy redirect routes for an account.
     */
    public static function rebuildRedirects(array $account): void
    {
        $redirects = self::getRedirects((int)$account['id']);
        foreach ($redirects as $r) {
            SystemService::addCaddyRedirectRoute(
                $r['domain'],
                $account['domain'],
                (int)$r['redirect_code'],
                (bool)$r['preserve_path']
            );
        }
    }

    /**
     * Get all aliases/redirects for export (used in cluster sync).
     */
    public static function exportForSync(int $accountId): array
    {
        $rows = self::getAll($accountId);
        return array_map(fn($r) => [
            'domain'        => $r['domain'],
            'type'          => $r['type'],
            'redirect_code' => (int)$r['redirect_code'],
            'preserve_path' => (bool)$r['preserve_path'],
        ], $rows);
    }

    /**
     * Import aliases/redirects from master (used in Sync Todo).
     * Syncs the full list: adds missing, removes stale.
     */
    /**
     * @param bool $touchCaddy false = solo registra los alias en la BD, sin crear ni
     *   reconstruir rutas de Caddy (el master no sirve el dominio, o en este nodo lo
     *   sirve algo que no es del panel, p. ej. un bloque fijo del Caddyfile).
     */
    public static function importFromMaster(int $accountId, array $account, array $aliasData, bool $touchCaddy = true): void
    {
        $existing = self::getAll($accountId);
        $existingDomains = array_column($existing, 'domain');
        $incomingDomains = array_column($aliasData, 'domain');

        // Remove stale (exist locally but not in master)
        foreach ($existing as $e) {
            if (!in_array($e['domain'], $incomingDomains, true)) {
                self::remove((int)$e['id']);
            }
        }

        // Add missing (exist in master but not locally)
        foreach ($aliasData as $a) {
            if (!in_array($a['domain'], $existingDomains, true)) {
                if ($a['type'] === 'alias') {
                    Database::insert('hosting_domain_aliases', [
                        'hosting_account_id' => $accountId,
                        'domain'             => $a['domain'],
                        'type'               => 'alias',
                        'redirect_code'      => (int)($a['redirect_code'] ?? 301),
                        'preserve_path'      => (bool)($a['preserve_path'] ?? true),
                    ]);
                } elseif ($a['type'] === 'redirect') {
                    $caddyRouteId = $touchCaddy ? SystemService::addCaddyRedirectRoute(
                        $a['domain'],
                        $account['domain'],
                        (int)($a['redirect_code'] ?? 301),
                        (bool)($a['preserve_path'] ?? true)
                    ) : null;
                    Database::insert('hosting_domain_aliases', [
                        'hosting_account_id' => $accountId,
                        'domain'             => $a['domain'],
                        'type'               => 'redirect',
                        'redirect_code'      => (int)($a['redirect_code'] ?? 301),
                        'preserve_path'      => (bool)($a['preserve_path'] ?? true),
                        'caddy_route_id'     => $caddyRouteId,
                    ]);
                }
            }
        }

        // Rebuild Caddy hosting route with current aliases
        if ($touchCaddy) {
            self::rebuildCaddyRoute($account);
        }
    }

    // ── Redirecciones sueltas (sin hosting): /domains y MCP ─────────────────

    /** Comprueba una redirección suelta sin crear nada. ['ok'] o ['ok'=>false,'error']. */
    public static function checkStandaloneRedirect(string $domain, string $targetUrl): array
    {
        if (!preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?\.[a-z]{2,}$/i', $domain)) {
            return ['ok' => false, 'error' => 'Formato de dominio no valido.'];
        }
        if (!preg_match('#^https?://[a-z0-9.-]+\.[a-z]{2,}(:\d+)?(/.*)?$#i', $targetUrl)) {
            return ['ok' => false, 'error' => 'La URL destino debe empezar por https:// (o http://) y llevar un dominio.'];
        }
        if (Database::fetchOne("SELECT id FROM hosting_accounts WHERE domain = :d", ['d' => $domain])) {
            return ['ok' => false, 'error' => "'{$domain}' ya existe como cuenta de hosting."];
        }
        if (Database::fetchOne("SELECT id FROM hosting_domain_aliases WHERE domain = :d", ['d' => $domain])) {
            return ['ok' => false, 'error' => "'{$domain}' ya existe como alias o redirect."];
        }
        return ['ok' => true];
    }

    /**
     * Crea una redirección suelta: ruta en Caddy (con certificado), registro en
     * hosting_domain_aliases y copia a los nodos web si este servidor es el master.
     */
    public static function createStandaloneRedirect(string $domain, string $targetUrl, int $code = 301, bool $preservePath = true, ?int $customerId = null): array
    {
        $domain = strtolower(trim($domain));
        $targetUrl = trim($targetUrl);
        if ($targetUrl !== '' && !preg_match('#^https?://#i', $targetUrl)) {
            $targetUrl = 'https://' . $targetUrl;   // como antes: "ejemplo.com" vale
        }
        $chk = self::checkStandaloneRedirect($domain, $targetUrl);
        if (empty($chk['ok'])) {
            return $chk;
        }
        if (!in_array($code, [301, 302], true)) {
            $code = 301;
        }
        $targetDomain = preg_replace('#^https?://#', '', rtrim($targetUrl, '/'));
        $targetDomain = explode('/', $targetDomain)[0];

        $routeId = SystemService::addCaddyRedirectRoute($domain, $targetDomain, $code, $preservePath);
        Database::query(
            "INSERT INTO hosting_domain_aliases (hosting_account_id, domain, type, redirect_code, preserve_path, caddy_route_id, customer_id, target_url)
             VALUES (:aid, :d, 'redirect', :code, :pp, :rid, :cid, :target)",
            ['aid' => null, 'd' => $domain, 'code' => $code, 'pp' => $preservePath ? 't' : 'f', 'rid' => $routeId, 'cid' => $customerId, 'target' => $targetUrl]
        );
        LogService::log('domain.redirect', $domain, "Standalone redirect created: {$domain} → {$targetUrl} ({$code})");

        if (\MuseDockPanel\Settings::get('cluster_role', 'standalone') === 'master') {
            self::syncStandaloneRedirectToCluster('sync', $domain, $targetUrl, $code, $preservePath, $customerId);
        }
        return ['ok' => true, 'route_id' => $routeId, 'caddy' => $routeId !== null];
    }

    /** Encola el alta/baja de una redirección suelta en todos los nodos web. */
    public static function syncStandaloneRedirectToCluster(string $op, string $domain, string $targetUrl = '', int $code = 301, bool $preservePath = true, ?int $customerId = null): void
    {
        $action = $op === 'remove' ? 'remove_standalone_redirect' : 'sync_standalone_redirect';
        foreach (ClusterService::getWebNodes() as $node) {
            ClusterService::enqueue((int)$node['id'], 'sync-hosting', [
                'hosting_action' => $action,
                'hosting_data'   => [
                    'domain'        => $domain,
                    'target_url'    => $targetUrl,
                    'redirect_code' => $code,
                    'preserve_path' => $preservePath,
                    'customer_id'   => $customerId,
                ],
            ], 6);
        }
    }


    /**
     * Rutas de Caddy de las redirecciones sueltas que estén en la base de datos pero no
     * en Caddy (p. ej. llegaron a un nodo como datos pero la ruta se perdió en una
     * recarga o en un cambio de rol): se crean. Solo crea lo que falta, no borra nada.
     */
    public static function ensureStandaloneRedirectRoutes(): array
    {
        $api = rtrim((string)((require PANEL_ROOT . '/config/panel.php')['caddy']['api_url'] ?? 'http://localhost:2019'), '/');
        $created = [];
        $rows = Database::fetchAll("SELECT domain, target_url, redirect_code, preserve_path FROM hosting_domain_aliases WHERE type = 'redirect' AND hosting_account_id IS NULL AND COALESCE(target_url, '') <> ''");
        foreach ($rows as $r) {
            $domain = strtolower((string)$r['domain']);
            $id = 'redirect-' . str_replace('.', '-', $domain);
            $ch = curl_init("{$api}/id/{$id}");
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);
            curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code === 200 || $code === 0) {
                continue;   // existe (o Caddy no responde: no se toca)
            }
            $target = preg_replace('#^https?://#', '', rtrim((string)$r['target_url'], '/'));
            $target = explode('/', $target)[0];
            $pp = in_array($r['preserve_path'], [true, 't', '1', 1], true);
            if (SystemService::addCaddyRedirectRoute($domain, $target, (int)$r['redirect_code'] ?: 301, $pp) !== null) {
                $created[] = $domain;
            }
        }
        return $created;
    }

}
