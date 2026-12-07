<?php
declare(strict_types=1);

/**
 * Optional CLI pre-warmer for the local gzipped MVT disk tile cache.
 * Populates storage/fleet-offline/tile-cache/<version>/<z>/<x>/<y>.pbf.gz
 * over Tehran & Karaj metro area so first map load and panning are instant.
 *
 * Usage:
 *   php geo-service/import/warm-tile-cache.php [--min-z=8] [--max-z=12] [--reset]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$root = dirname(__DIR__, 2);
if (!defined('APP_ROOT')) {
    define('APP_ROOT', $root);
}

$cfgPath = $root . DIRECTORY_SEPARATOR . 'config.php';
$__fleetWarmCfg = is_file($cfgPath) ? (include $cfgPath) : [];
if (!is_array($__fleetWarmCfg)) {
    $__fleetWarmCfg = [];
}

if (!function_exists('cfg')) {
    function cfg(string $path, mixed $default = null): mixed
    {
        global $__fleetWarmCfg;
        $cur = $__fleetWarmCfg;
        foreach (explode('.', $path) as $seg) {
            if (!is_array($cur) || !array_key_exists($seg, $cur)) {
                return $default;
            }
            $cur = $cur[$seg];
        }
        return $cur;
    }
}

require_once $root . '/modules/fleet/FleetGeoClient.php';

$minZ = 8;
$maxZ = 12;
$reset = false;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--min-z=(\d+)$/', $arg, $m)) {
        $minZ = max(7, min(14, (int) $m[1]));
    } elseif (preg_match('/^--max-z=(\d+)$/', $arg, $m)) {
        $maxZ = max(7, min(14, (int) $m[1]));
    } elseif ($arg === '--reset') {
        $reset = true;
    }
}
if ($maxZ < $minZ) {
    $maxZ = $minZ;
}

if (!fleet_geo_configured()) {
    fwrite(STDERR, "Fleet geo service is not enabled yet. Enable it in Fleet -> Settings first.\n");
    exit(2);
}

$cacheRoot = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'fleet-offline' . DIRECTORY_SEPARATOR . 'tile-cache';
if (!is_dir($cacheRoot) && !@mkdir($cacheRoot, 0750, true) && !is_dir($cacheRoot)) {
    fwrite(STDERR, "Unable to create tile cache directory: {$cacheRoot}\n");
    exit(1);
}

$verFile = $cacheRoot . DIRECTORY_SEPARATOR . '.version';
if ($reset || !is_file($verFile)) {
    $ver = 'v' . date('YmdHis');
    @file_put_contents($verFile, $ver . "\n", LOCK_EX);
} else {
    $ver = preg_replace('/[^a-zA-Z0-9._-]/', '', trim((string) @file_get_contents($verFile))) ?: 'v1';
}

function lon_to_x(float $lon, int $z): int
{
    return (int) floor((($lon + 180.0) / 360.0) * (1 << $z));
}

function lat_to_y(float $lat, int $z): int
{
    $rad = deg2rad($lat);
    return (int) floor((1.0 - log(tan($rad) + 1.0 / cos($rad)) / M_PI) / 2.0 * (1 << $z));
}

// Wider bbox for z<=10 (full Tehran & Alborz provinces), focused metro bbox for z>=11 (Tehran + Karaj)
$done = 0;
$skipped = 0;
$failed = 0;
$t0 = microtime(true);

echo "Warming offline tile cache (version={$ver}, z={$minZ}..{$maxZ})...\n";

for ($z = $minZ; $z <= $maxZ; $z++) {
    if ($z <= 10) {
        $minLon = 50.25; $maxLon = 53.15; $minLat = 34.95; $maxLat = 36.25;
    } elseif ($z <= 12) {
        $minLon = 50.80; $maxLon = 51.70; $minLat = 35.48; $maxLat = 35.92;
    } else {
        $minLon = 51.12; $maxLon = 51.58; $minLat = 35.58; $maxLat = 35.83;
    }
    $x0 = max(0, lon_to_x($minLon, $z));
    $x1 = min((1 << $z) - 1, lon_to_x($maxLon, $z));
    $y0 = max(0, lat_to_y($maxLat, $z));
    $y1 = min((1 << $z) - 1, lat_to_y($minLat, $z));
    $zTotal = ($x1 - $x0 + 1) * ($y1 - $y0 + 1);
    echo "  z={$z}: {$zTotal} tiles (x={$x0}..{$x1}, y={$y0}..{$y1})\n";
    for ($x = $x0; $x <= $x1; $x++) {
        $dir = $cacheRoot . DIRECTORY_SEPARATOR . $ver . DIRECTORY_SEPARATOR . $z . DIRECTORY_SEPARATOR . $x;
        for ($y = $y0; $y <= $y1; $y++) {
            $dst = $dir . DIRECTORY_SEPARATOR . $y . '.pbf.gz';
            if (is_file($dst)) {
                $skipped++;
                continue;
            }
            try {
                $raw = fleet_geo_tile($z, $x, $y);
                if (!is_dir($dir)) {
                    @mkdir($dir, 0750, true);
                }
                $gz = function_exists('gzencode') ? gzencode($raw, 6) : false;
                if (is_string($gz)) {
                    $tmp = $dst . '.tmp.' . getmypid();
                    if (@file_put_contents($tmp, $gz) !== false) {
                        @rename($tmp, $dst);
                    }
                }
                $done++;
            } catch (Throwable $e) {
                $failed++;
                fwrite(STDERR, "    warn z={$z}/{$x}/{$y}: {$e->getMessage()}\n");
            }
        }
    }
}

// Also warm official restricted traffic zones GeoJSON if endpoint is available
if (function_exists('fleet_geo_zones')) {
    try {
        $zones = fleet_geo_zones();
        $zDir = $cacheRoot . DIRECTORY_SEPARATOR . $ver;
        if (!is_dir($zDir)) {
            @mkdir($zDir, 0750, true);
        }
        $zJson = json_encode($zones, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (is_string($zJson)) {
            $zGz = function_exists('gzencode') ? gzencode($zJson, 6) : false;
            if (is_string($zGz)) {
                @file_put_contents($zDir . DIRECTORY_SEPARATOR . 'zones.geojson.gz', $zGz, LOCK_EX);
            }
        }
        echo "  Cached restricted zones GeoJSON (" . count($zones['features'] ?? []) . " features).\n";
    } catch (Throwable $e) {
        fwrite(STDERR, "  warn zones cache: {$e->getMessage()}\n");
    }
}

$elapsed = round(microtime(true) - $t0, 1);
echo "Done in {$elapsed}s: generated={$done}, skipped={$skipped}, failed={$failed}.\n";
exit($failed > 0 && $done === 0 ? 1 : 0);
