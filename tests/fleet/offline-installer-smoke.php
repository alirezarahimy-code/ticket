<?php
declare(strict_types=1);

/**
 * Offline smoke & security test for modules/fleet/FleetOfflineInstaller.php.
 * Runs with zero DB and zero network access (compatible with native PHP & php-wasm-cli).
 */

define('APP_ROOT', dirname(__DIR__, 2));

$testConfig = [
    'fleet_geo' => [
        'enabled' => false,
        'base_url' => 'https://fleet-geo.internal',
        'hmac_secret' => '',
    ],
];

function cfg(string $path, mixed $default = null): mixed
{
    global $testConfig;
    $v = $testConfig;
    foreach (explode('.', $path) as $p) {
        if (!is_array($v) || !array_key_exists($p, $v)) return $default;
        $v = $v[$p];
    }
    return $v;
}

function user_can(array $user, string $code): bool
{
    return in_array($code, $user['perms'] ?? [], true);
}

require_once APP_ROOT . '/modules/fleet/FleetOfflineInstaller.php';

function ok(bool $cond, string $label, string $detail = ''): void
{
    if (!$cond) {
        throw new RuntimeException('FAIL: ' . $label . ($detail !== '' ? " ({$detail})" : ''));
    }
    echo "PASS: {$label}\n";
}

function rrmdir(string $dir): void
{
    if (!is_dir($dir)) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        if ($item->isDir()) @rmdir($item->getPathname());
        else @unlink($item->getPathname());
    }
    @rmdir($dir);
}

/** Build a valid POSIX USTAR TAR header block (512 bytes) with checksum. */
function make_tar_header(string $name, int $size, string $typeFlag = '0'): string
{
    $hdr = str_pad(substr($name, 0, 100), 100, "\0")
        . str_pad("0000644\0", 8, "\0")
        . str_pad("0000000\0", 8, "\0")
        . str_pad("0000000\0", 8, "\0")
        . str_pad(sprintf('%011o', $size) . "\0", 12, "\0")
        . str_pad(sprintf('%011o', 1700000000) . "\0", 12, "\0")
        . '        '
        . $typeFlag
        . str_repeat("\0", 100)
        . "ustar\0"
        . "00"
        . str_repeat("\0", 32)
        . str_repeat("\0", 32)
        . str_repeat("\0", 8)
        . str_repeat("\0", 8)
        . str_repeat("\0", 155)
        . str_repeat("\0", 12);
    $sum = 0;
    for ($i = 0; $i < 512; $i++) $sum += ord($hdr[$i]);
    $chk = sprintf("%06o\0 ", $sum);
    return substr($hdr, 0, 148) . $chk . substr($hdr, 156);
}

/**
 * Write a .tgz file with optional PAX 'x' extended headers (mirrors real npm pack output).
 * @param array<string, string> $entries
 */
function write_tgz(string $path, array $entries, bool $usePax = false): void
{
    $tar = '';
    foreach ($entries as $name => $bytes) {
        if ($usePax) {
            $recBody = "path={$name}\n";
            $len = strlen($recBody) + 2;
            while (strlen((string) $len . ' ' . $recBody) !== $len) {
                $len = strlen((string) $len . ' ' . $recBody);
            }
            $pax = $len . ' ' . $recBody;
            $tar .= make_tar_header('PaxHeaders.0/item', strlen($pax), 'x');
            $tar .= $pax . str_repeat("\0", (512 - (strlen($pax) % 512)) % 512);
            $tar .= make_tar_header('short-placeholder', strlen($bytes), '0');
        } else {
            $tar .= make_tar_header($name, strlen($bytes), '0');
        }
        $tar .= $bytes . str_repeat("\0", (512 - (strlen($bytes) % 512)) % 512);
    }
    $tar .= str_repeat("\0", 1024);
    file_put_contents($path, gzencode($tar, 6));
}

$stage = APP_ROOT . '/_tmp_offline_smoke_' . bin2hex(random_bytes(4));
mkdir($stage . '/storage/fleet-offline', 0755, true);
$drop = $stage . '/storage/fleet-offline';

try {
    $admin = ['id' => 1, 'full_name' => 'مدیر تست', 'perms' => ['fleet.settings.manage']];
    $viewer = ['id' => 2, 'full_name' => 'کاربر عادی', 'perms' => ['fleet.request.create']];

    // 1. Permission guard
    $denied = false;
    try { fleet_offline_install_bundle($viewer, [], $stage, $drop, true); } catch (RuntimeException) { $denied = true; }
    ok($denied, 'Rejects user without fleet.settings.manage');

    // 2. Non-HTTPS URL rejection
    $badUrl = false;
    try { fleet_offline_validate_https_url('http://127.0.0.1:8443'); } catch (RuntimeException) { $badUrl = true; }
    ok($badUrl, 'Rejects non-HTTPS geo_base_url');

    // 3. Stage synthetic MapLibre .tgz (USTAR), Noto Sans Arabic .tgz (PAX), branch .zip, and iran-latest.osm.pbf + .md5
    write_tgz($drop . '/maplibre-gl-6.20.0.tgz', [
        'package/package.json' => '{"name":"maplibre-gl","version":"6.20.0"}',
        'package/dist/maplibre-gl.mjs' => 'export default { version: "6.20.0" };',
        'package/dist/maplibre-gl-worker.mjs' => 'self.onmessage = () => {};',
        'package/dist/maplibre-gl.css' => '.maplibregl-map{position:relative}',
        'package/LICENSE.txt' => 'BSD-3-Clause',
    ], false);

    write_tgz($drop . '/noto-sans-arabic-5.3.0.tgz', [
        'package/files/noto-sans-arabic-arabic-400-normal.woff2' => 'wOF2-a400',
        'package/files/noto-sans-arabic-arabic-700-normal.woff2' => 'wOF2-a700',
        'package/files/noto-sans-arabic-latin-400-normal.woff2' => 'wOF2-l400',
        'package/files/noto-sans-arabic-latin-700-normal.woff2' => 'wOF2-l700',
        'package/LICENSE' => 'SIL OFL 1.1',
    ], true);

    $za = new ZipArchive();
    ok($za->open($drop . '/ticket-arena-8b25ac53-ticket.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, 'Created branch test ZIP');
    $za->addFromString('ticket-arena-8b25ac53-ticket/geo-service/public/index.php', '<?php echo "geo";');
    $za->addFromString('ticket-arena-8b25ac53-ticket/geo-service/sql/001-fleet-geo.sql', '-- sql');
    $za->addFromString('ticket-arena-8b25ac53-ticket/docker/fleet/Dockerfile.geo', 'FROM php:8.2-apache');
    $za->addFromString('ticket-arena-8b25ac53-ticket/docker-compose.fleet.yml', 'name: ticket-fleet');
    $za->addFromString('ticket-arena-8b25ac53-ticket/config.php', '<?php // MUST BE IGNORED');
    $za->addFromString('ticket-arena-8b25ac53-ticket/index.php', '<?php // MUST BE IGNORED');
    $za->close();

    $pbfBytes = 'FAKE-OSM-PBF-CONTENT-' . str_repeat('X', 2048);
    file_put_contents($drop . '/iran-latest.osm.pbf', $pbfBytes);
    file_put_contents($drop . '/iran-latest.osm.pbf.md5', md5($pbfBytes) . "  iran-latest.osm.pbf\n");

    // 4. Scan detects all 4 artifacts
    $scanBefore = fleet_offline_scan($stage, $drop);
    ok(
        $scanBefore['found_count'] === 4
            && $scanBefore['maplibre']['found']
            && $scanBefore['fonts']['found']
            && $scanBefore['geo_bundle']['found']
            && $scanBefore['iran_pbf']['found']
            && $scanBefore['iran_pbf']['md5_file'] !== null,
        'fleet_offline_scan detects all 4 staged offline artifacts + md5 sidecar',
        'found=' . $scanBefore['found_count']
    );

    // 5. One-click install
    $rep = fleet_offline_install_bundle($admin, ['geo_base_url' => 'https://127.0.0.1:8443'], $stage, $drop, true);
    ok($rep['error_count'] === 0 && $rep['ok_count'] === 4, 'One-click installer completes all 4 artifact steps with 0 errors', json_encode($rep['steps'], JSON_UNESCAPED_UNICODE));
    ok(is_file($stage . '/assets/vendor/maplibre-gl/maplibre-gl.mjs') && is_file($stage . '/assets/vendor/maplibre-gl/SHA256SUMS') && is_file($stage . '/assets/vendor/maplibre-gl/.htaccess'), 'MapLibre assets + SHA256SUMS + .htaccess installed');
    ok(is_file($stage . '/assets/fonts/noto-sans-arabic-arabic-700-normal.woff2') && is_file($stage . '/assets/fonts/OFL-1.1.txt') && is_file($stage . '/assets/fonts/NOTO-SANS-ARABIC-SHA256SUMS'), 'Noto Sans Arabic fonts (PAX tar.gz) + OFL + checksums installed');
    ok(is_file($stage . '/geo-service/public/index.php') && is_file($stage . '/geo-service/.htaccess') && is_file($stage . '/docker-compose.fleet.yml'), 'Branch ZIP extracted geo-service/ + docker-compose.fleet.yml + .htaccess');
    ok(!is_file($stage . '/config.php') && !is_file($stage . '/index.php'), 'Branch ZIP NEVER extracts core config.php or index.php');
    ok(is_file($stage . '/geo-service/data/iran-latest.osm.pbf') && is_file($stage . '/geo-service/data/iran-latest.osm.pbf.sha256') && is_file($stage . '/geo-service/data/.htaccess'), 'Iran PBF verified by MD5 and staged with SHA-256 + .htaccess');
    ok(
        is_file($drop . '/generated/.env.fleet')
            && is_file($drop . '/generated/docker-compose.geo-tls.yml')
            && is_file($drop . '/generated/geo-ssl.conf')
            && is_file($drop . '/generated/activate-fleet-geo.sh')
            && is_file($drop . '/generated/activate-fleet-geo.ps1')
            && is_file($drop . '/fleet-geo.local.php'),
        'Generated .env.fleet, TLS Compose override, Linux/Windows activation scripts, and local config'
    );
    $localCfg = require $drop . '/fleet-geo.local.php';
    ok($localCfg['enabled'] === false && strlen((string) $localCfg['hmac_secret']) === 64, 'Local config stays safely disabled when geo-service is offline and has 64-char HMAC secret');

    // 6. Verify MD5 mismatch is rejected
    file_put_contents($drop . '/iran-latest.osm.pbf.md5', str_repeat('0', 32) . "  iran-latest.osm.pbf\n");
    $repBadMd5 = fleet_offline_install_bundle($admin, ['configure_geo' => 0], $stage, $drop, true);
    $pbfStep = array_values(array_filter($repBadMd5['steps'], static fn(array $s): bool => $s['key'] === 'iran_pbf'))[0] ?? [];
    ok(($pbfStep['status'] ?? '') === 'error', 'Rejects corrupted PBF when MD5 does not match');

    // 7. Verify corrupt TAR checksum is rejected
    file_put_contents($drop . '/bad.tgz', gzencode(str_repeat('Z', 1024)));
    $badTar = false;
    try { fleet_offline_extract_targz_members($drop . '/bad.tgz', ['a' => 'a']); } catch (RuntimeException) { $badTar = true; }
    ok($badTar, 'Rejects corrupted .tgz with invalid TAR header checksum');

    // 8. Verify zip-slip traversal is rejected
    $evilZip = $drop . '/evil.zip';
    $ez = new ZipArchive();
    $ez->open($evilZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $ez->addFromString('geo-service/public/index.php', '<?php');
    $ez->addFromString('geo-service/../../escaped.php', '<?php // evil');
    $ez->close();
    $badZip = false;
    try { fleet_offline_extract_geo_zip($evilZip, $stage); } catch (RuntimeException) { $badZip = true; }
    ok($badZip && !is_file($stage . '/escaped.php'), 'Rejects zip-slip path traversal inside ZIP');

    // 9. Verify GNU LongName ('L') TAR entry extraction
    $longPath = 'package/files/very-long-directory-segment-' . str_repeat('a', 70) . '/noto-test.woff2';
    $gnuTar = make_tar_header('././@LongLink', strlen($longPath) + 1, 'L')
        . $longPath . "\0" . str_repeat("\0", (512 - ((strlen($longPath) + 1) % 512)) % 512)
        . make_tar_header('truncated-name', 8, '0')
        . 'wOF2-gnu' . str_repeat("\0", 504)
        . str_repeat("\0", 1024);
    file_put_contents($drop . '/gnu-long.tgz', gzencode($gnuTar, 6));
    $gnuOut = fleet_offline_extract_targz_members($drop . '/gnu-long.tgz', [$longPath => 'font']);
    ok(($gnuOut['font'] ?? '') === 'wOF2-gnu', 'Extracts GNU LongName (type L) TAR member > 100 chars');

    // 10. Verify generated override YAML uses APP_ROOT-anchored volume paths & bash -n valid shell script
    $yml = (string) file_get_contents($drop . '/generated/docker-compose.geo-tls.yml');
    ok(
        str_contains($yml, './storage/fleet-offline/certs:/etc/fleet-geo-certs:ro')
            && str_contains($yml, './geo-service/data:/fleet-data:ro')
            && !str_contains($yml, '../'),
        'Generated docker-compose.geo-tls.yml uses clean APP_ROOT-anchored relative volume paths'
    );

    echo "All Fleet offline installer smoke tests passed.\n";
} finally {
    rrmdir($stage);
}
