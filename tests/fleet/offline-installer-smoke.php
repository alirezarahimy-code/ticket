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
    $za->addFromString('ticket-arena-8b25ac53-ticket/geo-service/sql/002-import-osm-places.sql', '-- sql2');
    $za->addFromString('ticket-arena-8b25ac53-ticket/docker/fleet/Dockerfile.geo', 'FROM php:8.2-apache');
    $za->addFromString('ticket-arena-8b25ac53-ticket/docker-compose.fleet.yml', 'name: ticket-fleet');
    $za->addFromString('ticket-arena-8b25ac53-ticket/config.php', '<?php // MUST BE IGNORED');
    $za->addFromString('ticket-arena-8b25ac53-ticket/index.php', '<?php // MUST BE IGNORED');
    $za->close();

    // Stage optional Windows osm2pgsql ZIP (PHP must detect it, NOT extract .exe files)
    $oz = new ZipArchive();
    $oz->open($drop . '/osm2pgsql-2.3.1-x64.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $oz->addFromString('osm2pgsql.exe', 'MZ-fake');
    $oz->close();

    // Use Geofabrik's real date-stamped filename iran-261205.osm.pbf paired with iran-latest.osm.pbf.md5
    $pbfBytes = 'FAKE-OSM-PBF-CONTENT-' . str_repeat('X', 2048);
    file_put_contents($drop . '/iran-261205.osm.pbf', $pbfBytes);
    file_put_contents($drop . '/iran-latest.osm.pbf.md5', md5($pbfBytes) . "  iran-261205.osm.pbf\n");

    // 4. Scan detects all 4 artifacts + osm2pgsql ZIP
    $scanBefore = fleet_offline_scan($stage, $drop);
    ok(
        $scanBefore['found_count'] === 4
            && $scanBefore['maplibre']['found']
            && $scanBefore['fonts']['found']
            && $scanBefore['geo_bundle']['found']
            && $scanBefore['osm2pgsql']['found']
            && $scanBefore['iran_pbf']['found']
            && $scanBefore['iran_pbf']['file']['name'] === 'iran-261205.osm.pbf'
            && $scanBefore['iran_pbf']['md5_file']['name'] === 'iran-latest.osm.pbf.md5',
        'fleet_offline_scan detects maplibre, fonts, fallback zip, osm2pgsql zip & iran-261205.osm.pbf + iran-latest.osm.pbf.md5',
        'found=' . $scanBefore['found_count']
    );

    // 5. One-click install (native non-Docker mode)
    $rep = fleet_offline_install_bundle($admin, [
        'geo_base_url' => 'https://127.0.0.1:8443',
        'pg_host' => '127.0.0.1',
        'pg_port' => '5432',
        'pg_db' => 'fleet_geo',
        'pg_user' => 'fleet_geo',
    ], $stage, $drop, true);
    ok($rep['error_count'] === 0 && $rep['ok_count'] === 4, 'One-click installer completes all 4 artifact steps with 0 errors', json_encode($rep['steps'], JSON_UNESCAPED_UNICODE));
    ok(is_file($stage . '/assets/vendor/maplibre-gl/maplibre-gl.mjs') && is_file($stage . '/assets/vendor/maplibre-gl/SHA256SUMS') && is_file($stage . '/assets/vendor/maplibre-gl/.htaccess'), 'MapLibre assets + SHA256SUMS + .htaccess installed');
    ok(is_file($stage . '/assets/fonts/noto-sans-arabic-arabic-700-normal.woff2') && is_file($stage . '/assets/fonts/OFL-1.1.txt') && is_file($stage . '/assets/fonts/NOTO-SANS-ARABIC-SHA256SUMS'), 'Noto Sans Arabic fonts (PAX tar.gz) + OFL + checksums installed');
    ok(is_file($stage . '/geo-service/public/index.php') && is_file($stage . '/geo-service/.htaccess'), 'Fallback ZIP extracted geo-service/ + .htaccess');
    ok(!is_file($stage . '/config.php') && !is_file($stage . '/index.php'), 'Fallback ZIP NEVER extracts core config.php or index.php');
    ok(!is_file($drop . '/tools/osm2pgsql/osm2pgsql.exe'), 'PHP NEVER extracts osm2pgsql.exe (handled safely by PowerShell script)');
    ok(is_file($stage . '/geo-service/data/iran-latest.osm.pbf') && is_file($stage . '/geo-service/data/iran-latest.osm.pbf.sha256') && is_file($stage . '/geo-service/data/.htaccess'), 'iran-261205.osm.pbf verified by iran-latest.osm.pbf.md5 and staged with SHA-256 + .htaccess');
    ok(
        is_file($drop . '/generated/.env.fleet')
            && is_file($drop . '/generated/apache-fleet-geo-native.conf')
            && is_file($drop . '/generated/nginx-fleet-geo-native.conf')
            && is_file($drop . '/generated/setup-native-windows.ps1')
            && is_file($drop . '/generated/setup-native-linux.sh')
            && is_file($stage . '/geo-service/.env.local.php')
            && is_file($drop . '/fleet-geo.local.php'),
        'Generated native .env.fleet, geo-service/.env.local.php, Apache/Nginx configs, Linux/Windows non-Docker scripts & local config'
    );
    $localCfg = require $drop . '/fleet-geo.local.php';
    $geoEnv = require $stage . '/geo-service/.env.local.php';
    ok(
        $localCfg['enabled'] === false
            && strlen((string) $localCfg['hmac_secret']) === 64
            && $geoEnv['FLEET_GEO_HMAC_SECRET'] === $localCfg['hmac_secret']
            && $geoEnv['FLEET_GEO_ROUTE_MODE'] === 'auto',
        'Local config stays safely disabled offline and geo-service/.env.local.php shares exact 64-char HMAC secret + route_mode=auto'
    );

    // 5b. When geo-service/ is already installed (bundled in 1.64.0 update ZIP), no ZIP or docker-compose.fleet.yml is required!
    @unlink($stage . '/docker-compose.fleet.yml');
    @unlink($drop . '/ticket-arena-8b25ac53-ticket.zip');
    $scanInstalled = fleet_offline_scan($stage, $drop);
    ok($scanInstalled['geo_bundle']['installed'] === true && $scanInstalled['geo_bundle']['found'] === false, 'Bundled geo-service/ is recognized as installed without docker-compose.fleet.yml or extra ZIP');

    // 6. Verify MD5 mismatch is rejected with date-mismatch hint, and skip_pbf_md5 override succeeds
    file_put_contents($drop . '/iran-latest.osm.pbf.md5', str_repeat('0', 32) . "  iran-261206.osm.pbf\n");
    $repBadMd5 = fleet_offline_install_bundle($admin, ['configure_geo' => 0], $stage, $drop, true);
    $pbfStep = array_values(array_filter($repBadMd5['steps'], static fn(array $s): bool => $s['key'] === 'iran_pbf'))[0] ?? [];
    ok(($pbfStep['status'] ?? '') === 'error' && str_contains((string) ($pbfStep['detail'] ?? ''), 'iran-261206.osm.pbf'), 'Rejects mismatched MD5 and surfaces adjacent-day filename hint');

    $repSkipMd5 = fleet_offline_install_bundle($admin, ['configure_geo' => 0, 'skip_pbf_md5' => 1], $stage, $drop, true);
    $pbfSkip = array_values(array_filter($repSkipMd5['steps'], static fn(array $s): bool => $s['key'] === 'iran_pbf'))[0] ?? [];
    ok(($pbfSkip['status'] ?? '') === 'ok', 'skip_pbf_md5 option allows staging iran-261205.osm.pbf when .md5 rotated a day later');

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

    // 10. Verify generated native scripts require ZERO Docker & Apache conf binds strictly to 127.0.0.1
    $shBody = (string) file_get_contents($drop . '/generated/setup-native-linux.sh');
    $psPath = $drop . '/generated/setup-native-windows.ps1';
    $psBody = (string) file_get_contents($psPath);
    $apBody = (string) file_get_contents($drop . '/generated/apache-fleet-geo-native.conf');
    ok(
        !str_contains($shBody, 'docker ')
            && !str_contains($psBody, 'docker ')
            && str_contains($shBody, '003-derive-coverage-from-osm.sql')
            && str_contains($psBody, '003-derive-coverage-from-osm.sql')
            && str_contains($psBody, 'osm2pgsql*.zip')
            && str_contains($apBody, 'Listen 127.0.0.1:8443')
            && str_contains($apBody, 'Require local'),
        'Generated native Windows/Linux scripts have ZERO Docker commands and Apache vhost is loopback-only'
    );

    // 11. Verify setup-native-windows.ps1 is 100% pure ASCII with CRLF (Windows PowerShell 5.1 ANSI-safe)
    //     and passes real PowerShell AST parser when pwsh is installed (e.g. GitHub Actions ubuntu-latest)
    ok(
        preg_match('/[^\x00-\x7F]/', $psBody) === 0
            && str_contains($psBody, "\r\n")
            && preg_match('/(?<!\r)\n/', $psBody) === 0
            && str_contains($psBody, "PGCLIENTENCODING = 'UTF8'")
            && str_contains($psBody, 'function Invoke-NativeChecked')
            && str_contains($psBody, 'function Invoke-PsqlSql')
            && str_contains($psBody, 'tehran-alborz.lua')
            && str_contains($psBody, '005-map-tile-indexes.sql')
            && str_contains($psBody, '$TablespaceDir')
            && str_contains($psBody, '$IndexesOnly')
            && str_contains($psBody, '$WarmCache')
            && str_contains($psBody, '$SkipRouting')
            && str_contains($psBody, 'pg_available_extensions')
            && str_contains($shBody, '--skip-routing')
            && str_contains($shBody, 'pg_available_extensions')
            && str_contains($shBody, 'tehran-alborz.lua')
            && str_contains($shBody, '005-map-tile-indexes.sql'),
        'Generated setup-native-windows.ps1 is pure ASCII, CRLF, builds pgRouting by default (-SkipRouting opt-out), uses Flex Lua + partial GiST indexes + TablespaceDir/WarmCache + UTF-8 wrappers'
    );
    $installerSrc = (string) file_get_contents(APP_ROOT . '/modules/fleet/FleetOfflineInstaller.php');
    ok(
        !str_contains($installerSrc, 'activate-fleet-geo'),
        'FleetOfflineInstaller.php has no stale activate-fleet-geo references'
    );
    if (is_executable('/usr/bin/pwsh') && function_exists('proc_open')) {
        $psCmd = '$errs = $null; [void][System.Management.Automation.Language.Parser]::ParseFile($env:FLEET_PS1_CHECK, [ref]$null, [ref]$errs); '
            . 'if ($errs -and $errs.Count -gt 0) { $errs | ForEach-Object { [Console]::Error.WriteLine($_.ToString()) }; exit 1 }';
        $childEnv = array_merge($_ENV, getenv() ?: [], ['FLEET_PS1_CHECK' => $psPath]);
        $proc = proc_open(
            ['/usr/bin/pwsh', '-NoProfile', '-NonInteractive', '-Command', $psCmd],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $childEnv
        );
        ok(is_resource($proc), 'Launched pwsh AST parser for setup-native-windows.ps1');
        fclose($pipes[0]);
        $pwOut = stream_get_contents($pipes[1]);
        $pwErr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $pwCode = proc_close($proc);
        ok($pwCode === 0, 'pwsh AST parser accepts setup-native-windows.ps1 with zero errors' . ($pwErr !== '' ? ': ' . trim($pwErr) : ''));
        unset($pwOut);
    }

    echo "All Fleet offline installer smoke tests passed.\n";
} finally {
    rrmdir($stage);
}
