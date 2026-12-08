#!/usr/bin/env php
<?php
/**
 * MuseDock Panel — Espacio usado por cada hosting (du), aparte del colector.
 *
 * Lo lanza monitor-collector.php en segundo plano cuando toca (monitor_disk_scan_interval_seconds).
 * Antes iba dentro del colector: un du lento (5,5 min el 2026-12-06 en mortadelo) lo bloqueaba,
 * se perdían medidas y saltaba el aviso «Parada detectada» sin que el servidor se hubiera parado.
 *
 * Usage: php bin/disk-usage-scan.php
 */

define('PANEL_ROOT', dirname(__DIR__));

spl_autoload_register(function ($class) {
    $prefix = 'MuseDockPanel\\';
    if (strncmp($prefix, $class, strlen($prefix)) !== 0) return;
    $file = PANEL_ROOT . '/app/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (file_exists($file)) require $file;
});

\MuseDockPanel\Env::load(PANEL_ROOT . '/.env');
$config = require PANEL_ROOT . '/config/panel.php';

use MuseDockPanel\Database;
use MuseDockPanel\Settings;

// Un solo recorrido a la vez
$lockFp = fopen(PANEL_ROOT . '/storage/disk-usage-scan.lock', 'c');
if (!$lockFp || !flock($lockFp, LOCK_EX | LOCK_NB)) {
    exit(0);
}

$log = static function (string $msg): void {
    echo '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n";
};

$start = microtime(true);
try {
    Database::connect();
    $duRunMs = max(1, min(1000, (int) Settings::get('monitor_du_run_ms', '10')));
    $duPauseMs = max(1, min(5000, (int) Settings::get('monitor_du_pause_ms', '30')));   // por defecto: 25 % del tiempo

    $accounts = Database::fetchAll("SELECT id, home_dir FROM hosting_accounts WHERE status = 'active'");
    $homeDirs = array_filter(array_column($accounts, 'home_dir'), fn($d) => is_dir($d));
    if (!$homeDirs) {
        exit(0);
    }
    $cmd = sprintf(
        'DU_THROTTLE_RUN_MS=%d DU_THROTTLE_PAUSE_MS=%d %s/bin/du-throttled -sm %s 2>/dev/null',
        $duRunMs,
        $duPauseMs,
        PANEL_ROOT,
        implode(' ', array_map('escapeshellarg', $homeDirs))
    );
    $diskMap = [];
    foreach (explode("\n", trim((string) shell_exec($cmd))) as $line) {
        if (preg_match('/^(\d+)\s+(.+)$/', $line, $m)) {
            $diskMap[rtrim($m[2], '/')] = (int) $m[1];
        }
    }
    $updated = 0;
    foreach ($accounts as $acc) {
        $mb = $diskMap[rtrim($acc['home_dir'], '/')] ?? null;
        if ($mb !== null) {
            Database::query('UPDATE hosting_accounts SET disk_used_mb = :mb WHERE id = :id', ['mb' => $mb, 'id' => $acc['id']]);
            $updated++;
        }
    }
    $log(sprintf('Disk usage updated for %d accounts in %.1fs.', $updated, microtime(true) - $start));
} catch (\Throwable $e) {
    $log('ERROR updating disk usage: ' . $e->getMessage());
}
