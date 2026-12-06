<?php
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

/**
 * One-click offline map bundle installer for the Fleet Management module.
 *
 * Scans `storage/fleet-offline/` (already protected by `Require all denied`,
 * ignored by Git, and preserved across in-app updates via SYSTEM_UPDATE_PROTECTED)
 * and safely installs downloaded offline artifacts using pure PHP — zero npm,
 * zero external internet requests, and zero OS shell execution (`exec`/`proc_open`).
 *
 * Supported artifacts inside `storage/fleet-offline/`:
 *  1. `maplibre-gl-6.20.0.tgz` (or any `maplibre-gl-*.tgz` / raw dist files)
 *  2. `noto-sans-arabic-5.3.0.tgz` (or any `*noto-sans-arabic*.tgz` / raw woff2 files)
 *  3. Branch archive `*.zip` containing `geo-service/public/index.php` (extracts ONLY
 *     `geo-service/`, `docker/fleet/`, and `docker-compose.fleet.yml`)
 *  4. `iran-latest.osm.pbf` (or `iran-*.osm.pbf`) + optional matching `.md5` sidecar
 *  5. Optional pre-built `tehran-alborz.osm.pbf`, `valhalla_tiles.tar`, and Docker
 *     image archives (`*.tar` / `*.tar.gz` in root or `docker-images/`)
 */

const FLEET_OFFLINE_REL_DIR = 'storage/fleet-offline';
const FLEET_OFFLINE_MAPLIBRE_SHA512_B64 = '7manvqXeNoN0mKRzenYDopkb3VW9j7iag45RvopkOVFZ7c+La7CBWtK8eBS5bKrI6NyxqAIxPxIG1PMcotcY1w==';
const FLEET_OFFLINE_FONTS_SHA512_B64 = 'i3t6GR0LOReyJVEk+YfYCnxv53wuIelg7Y9NGNvOq4Diq/EP0YszaGXkQwfQNigLjfO4POrLaPGM0sNliGYk7A==';

function fleet_offline_root(): string
{
    return rtrim(APP_ROOT, "/\\") . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'fleet-offline';
}

function fleet_offline_deny_htaccess(): string
{
    return "# دسترسی مستقیم وب مسدود است\nRequire all denied\nDeny from all\n";
}

function fleet_offline_ensure_dir(?string $baseRoot = null): string
{
    $root = $baseRoot !== null ? rtrim($baseRoot, "/\\") : fleet_offline_root();
    if (!is_dir($root) && !@mkdir($root, 0750, true) && !is_dir($root)) {
        throw new RuntimeException('ساخت پوشهٔ «storage/fleet-offline» ممکن نشد؛ دسترسی نوشتن وب‌سرور روی پوشهٔ storage را بررسی کنید.');
    }
    $ht = $root . DIRECTORY_SEPARATOR . '.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, fleet_offline_deny_htaccess());
    }
    $readme = $root . DIRECTORY_SEPARATOR . 'README-FA.txt';
    if (!is_file($readme)) {
        $guide = "پوشهٔ نصب یک‌کلیک بستهٔ نقشهٔ آفلاین مدیریت ناوگان\n"
            . "==================================================\n\n"
            . "فایل‌های دانلودشده را مستقیماً داخل همین پوشه (storage/fleet-offline) قرار دهید:\n"
            . "  1. maplibre-gl-6.20.0.tgz                (نمایشگر نقشه برداری MapLibre)\n"
            . "  2. noto-sans-arabic-5.3.0.tgz            (فونت فارسی برچسب نقشه — اختیاری)\n"
            . "  3. iran-latest.osm.pbf                   (دادهٔ نقشهٔ ایران OSM — ~220 MB)\n"
            . "  4. iran-latest.osm.pbf.md5               (فایل کنترلی MD5 نقشه — اختیاری ولی پیشنهادی)\n"
            . "  5. arena-8b25ac53-ticket.zip             (بایگانی geo-service و docker — در صورت نبود پوشه geo-service)\n"
            . "  6. اختیاری: tehran-alborz.osm.pbf / valhalla_tiles.tar / فایل‌های .tar ایمیج‌های Docker\n"
            . "     (فایل‌های .tar ایمیج‌های Docker را می‌توانید داخل زیرپوشهٔ docker-images نیز بگذارید)\n\n"
            . "سپس در مرورگر وارد «مدیریت ناوگان -> تنظیمات و اولویت» شوید و دکمهٔ\n"
            . "«نصب و فعال‌سازی همهٔ موارد یافت‌شده» را بزنید.\n";
        @file_put_contents($readme, $guide);
    }
    return $root;
}

function fleet_offline_format_bytes(int $bytes): string
{
    if ($bytes >= 1073741824) return number_format($bytes / 1073741824, 2) . ' GB';
    if ($bytes >= 1048576) return number_format($bytes / 1048576, 1) . ' MB';
    if ($bytes >= 1024) return number_format($bytes / 1024, 1) . ' KB';
    return $bytes . ' B';
}

function fleet_offline_atomic_write(string $destPath, string $content, int $mode = 0644): void
{
    $dir = dirname($destPath);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('ساخت پوشهٔ مقصد ممکن نشد: ' . $dir);
    }
    $tmp = $destPath . '.tmp.' . bin2hex(random_bytes(6));
    $written = @file_put_contents($tmp, $content, LOCK_EX);
    if ($written === false || $written !== strlen($content)) {
        @unlink($tmp);
        throw new RuntimeException('نوشتن فایل مقصد ناموفق بود (دسترسی یا فضای دیسک را بررسی کنید): ' . basename($destPath));
    }
    @chmod($tmp, $mode);
    if (!@rename($tmp, $destPath)) {
        // Fallback on Windows when target exists and is locked briefly
        if (!@copy($tmp, $destPath)) {
            @unlink($tmp);
            throw new RuntimeException('جایگزینی فایل مقصد ناموفق بود: ' . basename($destPath));
        }
        @unlink($tmp);
        @chmod($destPath, $mode);
    }
}

function fleet_offline_stream_copy(string $srcPath, string $destPath, bool $moveInstead = false): void
{
    $dir = dirname($destPath);
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException('ساخت پوشهٔ مقصد دادهٔ نقشه ممکن نشد: ' . $dir);
    }
    $realSrc = realpath($srcPath);
    $realDest = is_file($destPath) ? realpath($destPath) : false;
    if ($realSrc !== false && $realDest !== false && $realSrc === $realDest) {
        return;
    }
    if ($moveInstead && @rename($srcPath, $destPath)) {
        @chmod($destPath, 0644);
        return;
    }
    $tmp = $destPath . '.part.' . bin2hex(random_bytes(6));
    $in = @fopen($srcPath, 'rb');
    if ($in === false) {
        throw new RuntimeException('بازکردن فایل مبدأ ناموفق بود: ' . basename($srcPath));
    }
    $out = @fopen($tmp, 'wb');
    if ($out === false) {
        fclose($in);
        throw new RuntimeException('ایجاد فایل موقت مقصد ناموفق بود: ' . basename($destPath));
    }
    $copied = stream_copy_to_stream($in, $out);
    fclose($in);
    fclose($out);
    $expected = @filesize($srcPath);
    if ($copied === false || ($expected !== false && $copied !== $expected)) {
        @unlink($tmp);
        throw new RuntimeException('کپی فایل ناقص انجام شد (فضای دیسک را بررسی کنید): ' . basename($srcPath));
    }
    @chmod($tmp, 0644);
    if (!@rename($tmp, $destPath)) {
        @unlink($destPath);
        if (!@rename($tmp, $destPath)) {
            @unlink($tmp);
            throw new RuntimeException('نهایی‌سازی فایل مقصد ناموفق بود: ' . basename($destPath));
        }
    }
    if ($moveInstead) {
        @unlink($srcPath);
    }
}

/**
 * Pure-PHP streaming reader for .tgz / .tar.gz archives (supports USTAR, PAX x/g, GNU LongName L).
 * Extracts ONLY members whose normalized path is explicitly listed in `$wantedMap`
 * (`['package/dist/maplibre-gl.mjs' => 'maplibre-gl.mjs', ...]`).
 *
 * @param array<string, string> $wantedMap
 * @return array<string, string> Map of logical key => raw file bytes
 */
function fleet_offline_extract_targz_members(string $tgzPath, array $wantedMap, int $maxMemberBytes = 15_000_000): array
{
    if (!function_exists('gzopen')) {
        throw new RuntimeException('افزونهٔ zlib در PHP سرور فعال نیست؛ استخراج فایل‌های .tgz ممکن نیست.');
    }
    if (!is_file($tgzPath) || !is_readable($tgzPath)) {
        throw new RuntimeException('فایل فشرده قابل خواندن نیست: ' . basename($tgzPath));
    }
    $fh = @gzopen($tgzPath, 'rb');
    if ($fh === false) {
        throw new RuntimeException('بازکردن فایل .tgz ناموفق بود (ممکن است فایل آسیب دیده باشد): ' . basename($tgzPath));
    }

    $readExact = static function ($stream, int $len): string {
        $buf = '';
        while (strlen($buf) < $len) {
            $chunk = gzread($stream, min(65536, $len - strlen($buf)));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $buf .= $chunk;
        }
        return $buf;
    };

    $skipExact = static function ($stream, int $len): bool {
        $left = $len;
        while ($left > 0) {
            $chunk = gzread($stream, min(65536, $left));
            if ($chunk === false || $chunk === '') {
                return false;
            }
            $left -= strlen($chunk);
        }
        return true;
    };

    $parseTarSize = static function (string $field): int {
        if ($field === '') return 0;
        $first = ord($field[0]);
        if (($first & 0x80) !== 0) {
            // GNU base-256 unsigned size
            $val = $first & 0x7f;
            for ($i = 1, $n = strlen($field); $i < $n; $i++) {
                $val = ($val * 256) + ord($field[$i]);
            }
            return (int) $val;
        }
        $clean = trim($field, " \0");
        if ($clean === '') return 0;
        if (preg_match('/^[0-7]+$/', $clean) !== 1) {
            throw new RuntimeException('ساختار اندازهٔ فایل داخل آرشیو TAR معتبر نیست.');
        }
        return (int) octdec($clean);
    };

    $parsePax = static function (string $blob): array {
        $meta = [];
        $pos = 0;
        $total = strlen($blob);
        while ($pos < $total) {
            $sp = strpos($blob, ' ', $pos);
            if ($sp === false) break;
            $recLen = (int) substr($blob, $pos, $sp - $pos);
            if ($recLen <= 0 || $pos + $recLen > $total) break;
            $record = substr($blob, $sp + 1, $recLen - ($sp - $pos) - 1);
            $record = rtrim($record, "\n");
            $eq = strpos($record, '=');
            if ($eq !== false) {
                $meta[substr($record, 0, $eq)] = substr($record, $eq + 1);
            }
            $pos += $recLen;
        }
        return $meta;
    };

    $found = [];
    $paxGlobal = [];
    $paxNext = [];
    $gnuLongName = null;
    $zeroBlocks = 0;
    $entriesSeen = 0;
    $wantedTotal = count($wantedMap);

    try {
        while (!gzeof($fh)) {
            $header = $readExact($fh, 512);
            if ($header === '') {
                break;
            }
            if (strlen($header) < 512) {
                throw new RuntimeException('فایل .tgz ناقص است (انتهای غیرمنتظره در هدر TAR): ' . basename($tgzPath));
            }
            if ($header === str_repeat("\0", 512)) {
                $zeroBlocks++;
                if ($zeroBlocks >= 2) break;
                continue;
            }
            $zeroBlocks = 0;
            $entriesSeen++;
            if ($entriesSeen > 20000) {
                throw new RuntimeException('تعداد فایل‌های داخل آرشیو .tgz بیش از حد مجاز است.');
            }

            // Verify TAR header checksum (unsigned byte sum with checksum field treated as spaces)
            $storedStr = trim(substr($header, 148, 8), " \0");
            if ($storedStr === '' || preg_match('/^[0-7]+$/', $storedStr) !== 1) {
                throw new RuntimeException('فایل .tgz معتبر نیست (کنترلی هدر TAR نامعتبر است): ' . basename($tgzPath));
            }
            $storedSum = (int) octdec($storedStr);
            $unsignedSum = 0;
            $signedSum = 0;
            for ($i = 0; $i < 512; $i++) {
                $b = ($i >= 148 && $i < 156) ? 32 : ord($header[$i]);
                $unsignedSum += $b;
                $signedSum += ($b > 127 ? $b - 256 : $b);
            }
            if ($storedSum !== $unsignedSum && $storedSum !== $signedSum) {
                throw new RuntimeException('فایل .tgz آسیب دیده یا ناقص است (خطای checksum در TAR): ' . basename($tgzPath));
            }

            $name = rtrim(substr($header, 0, 100), "\0");
            $prefix = rtrim(substr($header, 345, 155), "\0");
            $typeFlag = $header[156];
            $size = $parseTarSize(substr($header, 124, 12));
            if ($size < 0 || $size > 512_000_000) {
                throw new RuntimeException('اندازهٔ یکی از فایل‌های داخل آرشیو خارج از محدوده مجاز است.');
            }
            $pad = (512 - ($size % 512)) % 512;

            if ($typeFlag === 'x' || $typeFlag === 'g') {
                if ($size > 1_048_576) {
                    throw new RuntimeException('هدر PAX داخل آرشیو بیش از حد بزرگ است.');
                }
                $blob = $size > 0 ? $readExact($fh, $size) : '';
                if (strlen($blob) !== $size || ($pad > 0 && !$skipExact($fh, $pad))) {
                    throw new RuntimeException('فایل .tgz ناقص است (هدر PAX).');
                }
                $parsed = $parsePax($blob);
                if ($typeFlag === 'g') {
                    $paxGlobal = array_merge($paxGlobal, $parsed);
                } else {
                    $paxNext = array_merge($paxNext, $parsed);
                }
                continue;
            }
            if ($typeFlag === 'L') {
                if ($size > 65536) {
                    throw new RuntimeException('نام فایل داخل آرشیو بیش از حد طولانی است.');
                }
                $blob = $size > 0 ? $readExact($fh, $size) : '';
                if (strlen($blob) !== $size || ($pad > 0 && !$skipExact($fh, $pad))) {
                    throw new RuntimeException('فایل .tgz ناقص است (GNU LongName).');
                }
                $gnuLongName = rtrim($blob, "\0");
                continue;
            }

            $meta = array_merge($paxGlobal, $paxNext);
            $paxNext = [];

            if (isset($meta['path']) && $meta['path'] !== '') {
                $fullPath = $meta['path'];
            } elseif ($gnuLongName !== null) {
                $fullPath = $gnuLongName;
            } else {
                $fullPath = $prefix !== '' ? ($prefix . '/' . $name) : $name;
            }
            $gnuLongName = null;

            if (isset($meta['size']) && ctype_digit($meta['size'])) {
                $size = (int) $meta['size'];
                $pad = (512 - ($size % 512)) % 512;
            }

            // Normalize path safely
            $norm = ltrim(str_replace('\\', '/', $fullPath), './');
            $isRegular = ($typeFlag === '0' || $typeFlag === "\0");
            $hasUnsafe = str_contains($norm, "\0") || str_contains($norm, '..');

            if ($isRegular && !$hasUnsafe && isset($wantedMap[$norm])) {
                if ($size > $maxMemberBytes) {
                    throw new RuntimeException('اندازهٔ فایل «' . $norm . '» از سقف مجاز بیشتر است.');
                }
                $data = $size > 0 ? $readExact($fh, $size) : '';
                if (strlen($data) !== $size || ($pad > 0 && !$skipExact($fh, $pad))) {
                    throw new RuntimeException('فایل .tgz ناقص است هنگام خواندن: ' . $norm);
                }
                $found[$wantedMap[$norm]] = $data;
                if (count($found) === $wantedTotal) {
                    break;
                }
                continue;
            }

            if (($size + $pad) > 0 && !$skipExact($fh, $size + $pad)) {
                throw new RuntimeException('فایل .tgz ناقص است: ' . basename($tgzPath));
            }
        }
    } finally {
        gzclose($fh);
    }

    return $found;
}

/**
 * Scan `storage/fleet-offline/` and current installed targets to build a live status snapshot.
 *
 * @return array<string, mixed>
 */
function fleet_offline_scan(?string $appRoot = null, ?string $dropDir = null): array
{
    $root = rtrim($appRoot ?? APP_ROOT, "/\\");
    $dir = $dropDir !== null ? rtrim($dropDir, "/\\") : ($root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'fleet-offline');
    $dirExists = is_dir($dir);
    $dirWritable = $dirExists && is_writable($dir);

    $files = [];
    if ($dirExists) {
        $entries = @scandir($dir) ?: [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $full = $dir . DIRECTORY_SEPARATOR . $entry;
            if (!is_file($full)) continue;
            $files[] = [
                'name' => $entry,
                'path' => $full,
                'lower' => strtolower($entry),
                'size' => (int) (@filesize($full) ?: 0),
                'mtime' => (int) (@filemtime($full) ?: 0),
            ];
        }
        usort($files, static fn(array $a, array $b): int => $b['mtime'] <=> $a['mtime']);
    }

    $pickFirst = static function (callable $predicate) use ($files): ?array {
        foreach ($files as $f) {
            if ($predicate($f)) return $f;
        }
        return null;
    };

    // 1. MapLibre tarball (or already-extracted dist files placed directly in folder)
    $maplibreTgz = $pickFirst(static fn(array $f): bool => preg_match('/^maplibre-gl.*\.(tgz|tar\.gz)$/', $f['lower']) === 1);
    $maplibreRawReady = $dirExists
        && is_file($dir . DIRECTORY_SEPARATOR . 'maplibre-gl.mjs')
        && is_file($dir . DIRECTORY_SEPARATOR . 'maplibre-gl-worker.mjs')
        && is_file($dir . DIRECTORY_SEPARATOR . 'maplibre-gl.css');
    $maplibreInstalled = is_file($root . '/assets/vendor/maplibre-gl/maplibre-gl.mjs')
        && is_file($root . '/assets/vendor/maplibre-gl/maplibre-gl-worker.mjs')
        && is_file($root . '/assets/vendor/maplibre-gl/maplibre-gl.css')
        && filesize($root . '/assets/vendor/maplibre-gl/maplibre-gl.mjs') > 0;

    // 2. Noto Sans Arabic tarball (or raw woff2 files)
    $fontsTgz = $pickFirst(static fn(array $f): bool => preg_match('/noto-sans-arabic.*\.(tgz|tar\.gz)$/', $f['lower']) === 1);
    $fontFiles = [
        'noto-sans-arabic-arabic-400-normal.woff2',
        'noto-sans-arabic-arabic-700-normal.woff2',
        'noto-sans-arabic-latin-400-normal.woff2',
        'noto-sans-arabic-latin-700-normal.woff2',
    ];
    $fontsRawReady = $dirExists;
    $fontsInstalled = is_file($root . '/assets/fonts/OFL-1.1.txt');
    foreach ($fontFiles as $ff) {
        if (!is_file($dir . DIRECTORY_SEPARATOR . $ff)) $fontsRawReady = false;
        if (!is_file($root . '/assets/fonts/' . $ff) || filesize($root . '/assets/fonts/' . $ff) <= 0) $fontsInstalled = false;
    }

    // 3. Branch ZIP containing geo-service/ + docker/fleet/ + docker-compose.fleet.yml
    $geoZip = null;
    if (class_exists('ZipArchive')) {
        foreach ($files as $f) {
            if (!str_ends_with($f['lower'], '.zip')) continue;
            // Skip core ticket update ZIPs to avoid inspecting unrelated packages unnecessarily
            $za = new ZipArchive();
            if ($za->open($f['path']) === true) {
                for ($i = 0, $n = min($za->numFiles, 5000); $i < $n; $i++) {
                    $en = str_replace('\\', '/', (string) $za->getNameIndex($i));
                    if ($en === 'geo-service/public/index.php' || str_ends_with($en, '/geo-service/public/index.php')) {
                        $geoZip = $f;
                        break;
                    }
                }
                $za->close();
            }
            if ($geoZip !== null) break;
        }
    }
    $geoFilesInstalled = is_file($root . '/geo-service/public/index.php')
        && is_file($root . '/geo-service/sql/001-fleet-geo.sql')
        && is_file($root . '/docker-compose.fleet.yml');

    // 4. Iran OSM PBF + optional MD5 sidecar
    $iranPbf = $pickFirst(static fn(array $f): bool => str_ends_with($f['lower'], '.osm.pbf') && str_starts_with($f['lower'], 'iran'));
    if ($iranPbf === null) {
        $iranPbf = $pickFirst(static fn(array $f): bool => str_ends_with($f['lower'], '.osm.pbf') && !str_contains($f['lower'], 'tehran'));
    }
    $iranMd5 = null;
    if ($iranPbf !== null) {
        $exactMd5 = $iranPbf['path'] . '.md5';
        if (is_file($exactMd5)) {
            $iranMd5 = ['name' => basename($exactMd5), 'path' => $exactMd5, 'size' => (int) (@filesize($exactMd5) ?: 0)];
        } else {
            $iranMd5 = $pickFirst(static fn(array $f): bool => str_ends_with($f['lower'], '.osm.pbf.md5'));
        }
    }
    $stagedPbfPath = $root . '/geo-service/data/iran-latest.osm.pbf';
    $iranPbfStaged = is_file($stagedPbfPath) && filesize($stagedPbfPath) > 0;
    $iranPbfStagedSize = $iranPbfStaged ? (int) filesize($stagedPbfPath) : 0;

    // 5. Optional pre-built clipped PBF & Valhalla tiles
    $clippedPbf = $pickFirst(static fn(array $f): bool => str_ends_with($f['lower'], '.osm.pbf') && str_contains($f['lower'], 'tehran'));
    $clippedStaged = is_file($root . '/geo-service/data/tehran-alborz.osm.pbf') && filesize($root . '/geo-service/data/tehran-alborz.osm.pbf') > 0;

    $valhallaTar = $pickFirst(static fn(array $f): bool => $f['lower'] === 'valhalla_tiles.tar' || (str_contains($f['lower'], 'valhalla') && str_contains($f['lower'], 'tile') && str_ends_with($f['lower'], '.tar')));
    $valhallaStaged = is_file($root . '/geo-service/data/valhalla_tiles.tar') && filesize($root . '/geo-service/data/valhalla_tiles.tar') > 0;

    // 6. Optional saved Docker image archives (.tar / .tar.gz) in drop root or docker-images/
    $dockerImages = [];
    foreach ($files as $f) {
        if ($maplibreTgz && $f['path'] === $maplibreTgz['path']) continue;
        if ($fontsTgz && $f['path'] === $fontsTgz['path']) continue;
        if ($valhallaTar && $f['path'] === $valhallaTar['path']) continue;
        if (str_ends_with($f['lower'], '.tar') || str_ends_with($f['lower'], '.tar.gz')) {
            $dockerImages[] = $f;
        }
    }
    $dockerSub = $dir . DIRECTORY_SEPARATOR . 'docker-images';
    if (is_dir($dockerSub)) {
        foreach ((@scandir($dockerSub) ?: []) as $de) {
            if ($de === '.' || $de === '..') continue;
            $df = $dockerSub . DIRECTORY_SEPARATOR . $de;
            $dl = strtolower($de);
            if (is_file($df) && (str_ends_with($dl, '.tar') || str_ends_with($dl, '.tar.gz'))) {
                $dockerImages[] = [
                    'name' => 'docker-images/' . $de,
                    'path' => $df,
                    'lower' => $dl,
                    'size' => (int) (@filesize($df) ?: 0),
                    'mtime' => (int) (@filemtime($df) ?: 0),
                ];
            }
        }
    }

    // 7. Existing local override & generated host scripts
    $localCfgPath = $dir . DIRECTORY_SEPARATOR . 'fleet-geo.local.php';
    $localCfg = null;
    if (is_file($localCfgPath)) {
        $loaded = @include $localCfgPath;
        if (is_array($loaded)) $localCfg = $loaded;
    }
    $reportPath = $dir . DIRECTORY_SEPARATOR . 'last-install-report.json';
    $lastReport = null;
    if (is_file($reportPath)) {
        $dec = json_decode((string) @file_get_contents($reportPath), true);
        if (is_array($dec)) $lastReport = $dec;
    }

    $foundCount = 0;
    if ($maplibreTgz || $maplibreRawReady) $foundCount++;
    if ($fontsTgz || $fontsRawReady) $foundCount++;
    if ($geoZip) $foundCount++;
    if ($iranPbf) $foundCount++;
    if ($clippedPbf) $foundCount++;
    if ($valhallaTar) $foundCount++;

    $genDir = $dir . DIRECTORY_SEPARATOR . 'generated';
    return [
        'drop_dir' => $dir,
        'drop_dir_rel' => FLEET_OFFLINE_REL_DIR,
        'drop_dir_exists' => $dirExists,
        'drop_dir_writable' => $dirWritable,
        'found_count' => $foundCount,
        'zlib_ready' => function_exists('gzopen'),
        'zip_ready' => class_exists('ZipArchive'),
        'curl_ready' => function_exists('curl_init'),
        'maplibre' => [
            'found' => $maplibreTgz !== null || $maplibreRawReady,
            'mode' => $maplibreTgz !== null ? 'tgz' : ($maplibreRawReady ? 'raw' : 'none'),
            'file' => $maplibreTgz,
            'installed' => $maplibreInstalled,
        ],
        'fonts' => [
            'found' => $fontsTgz !== null || $fontsRawReady,
            'mode' => $fontsTgz !== null ? 'tgz' : ($fontsRawReady ? 'raw' : 'none'),
            'file' => $fontsTgz,
            'installed' => $fontsInstalled,
        ],
        'geo_bundle' => [
            'found' => $geoZip !== null,
            'file' => $geoZip,
            'installed' => $geoFilesInstalled,
        ],
        'iran_pbf' => [
            'found' => $iranPbf !== null,
            'file' => $iranPbf,
            'md5_file' => $iranMd5,
            'installed' => $iranPbfStaged,
            'installed_size' => $iranPbfStagedSize,
        ],
        'clipped_pbf' => [
            'found' => $clippedPbf !== null,
            'file' => $clippedPbf,
            'installed' => $clippedStaged,
        ],
        'valhalla_tiles' => [
            'found' => $valhallaTar !== null,
            'file' => $valhallaTar,
            'installed' => $valhallaStaged,
        ],
        'docker_images' => $dockerImages,
        'local_config_exists' => $localCfg !== null,
        'local_config_enabled' => !empty($localCfg['enabled']),
        'local_config_base_url' => (string) ($localCfg['base_url'] ?? ''),
        'local_config_has_secret' => strlen((string) ($localCfg['hmac_secret'] ?? '')) >= 32,
        'local_ca_exists' => is_file($dir . DIRECTORY_SEPARATOR . 'certs' . DIRECTORY_SEPARATOR . 'fleet-geo.crt'),
        'scripts_generated' => is_file($genDir . DIRECTORY_SEPARATOR . 'activate-fleet-geo.sh')
            && is_file($genDir . DIRECTORY_SEPARATOR . 'activate-fleet-geo.ps1')
            && is_file($genDir . DIRECTORY_SEPARATOR . '.env.fleet'),
        'last_report' => $lastReport,
    ];
}

/**
 * Validate an HTTPS base URL for fleet_geo (same strict contract as FleetGeoClient).
 */
function fleet_offline_validate_https_url(string $url): string
{
    $clean = rtrim(trim($url), '/');
    $parts = parse_url($clean);
    if (!is_array($parts)
        || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
        || empty($parts['host'])
        || isset($parts['user'])
        || isset($parts['pass'])
        || isset($parts['query'])
        || isset($parts['fragment'])) {
        throw new RuntimeException('نشانی سرویس نقشه باید HTTPS معتبر و بدون نام‌کاربری/رمز یا پارامتر باشد (مثلاً https://127.0.0.1:8443).');
    }
    return $clean;
}

/**
 * Safely extract ONLY `geo-service/`, `docker/fleet/`, and `docker-compose.fleet.yml` from a branch ZIP.
 */
function fleet_offline_extract_geo_zip(string $zipPath, string $appRoot): int
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('افزونهٔ ZipArchive در PHP سرور فعال نیست؛ استخراج فایل ZIP ممکن نیست.');
    }
    $za = new ZipArchive();
    if ($za->open($zipPath) !== true) {
        throw new RuntimeException('بازکردن فایل ZIP بستهٔ سرویس نقشه ناموفق بود.');
    }
    $count = 0;
    try {
        // Detect GitHub top-level wrapper folder prefix, e.g. "ticket-arena-8b25ac53-ticket/"
        $prefix = '';
        for ($i = 0, $n = $za->numFiles; $i < $n; $i++) {
            $raw = str_replace('\\', '/', (string) $za->getNameIndex($i));
            if ($raw === 'geo-service/public/index.php') {
                $prefix = '';
                break;
            }
            if (preg_match('#^([^/]+/)geo-service/public/index\.php$#', $raw, $m) === 1) {
                $prefix = $m[1];
                break;
            }
        }

        for ($i = 0, $n = $za->numFiles; $i < $n; $i++) {
            $stat = $za->statIndex($i);
            if (!is_array($stat)) continue;
            $rawName = (string) ($stat['name'] ?? '');
            if (str_contains($rawName, "\0") || str_contains($rawName, '\\')) {
                throw new RuntimeException('مسیر ناامن در فایل ZIP شناسایی شد.');
            }
            if (str_ends_with($rawName, '/')) continue;

            // Reject Unix symlinks inside ZIP (external_attributes mode 0120000)
            $opsys = 0;
            $attr = 0;
            if ($za->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === ZipArchive::OPSYS_UNIX) {
                $unixType = ($attr >> 16) & 0170000;
                if ($unixType === 0120000) {
                    throw new RuntimeException('پیوند نمادین (symlink) ناامن در فایل ZIP شناسایی و رد شد.');
                }
            }

            if ($prefix !== '') {
                if (!str_starts_with($rawName, $prefix)) continue;
                $rel = substr($rawName, strlen($prefix));
            } else {
                $rel = $rawName;
            }
            $rel = ltrim($rel, '/');
            if ($rel === '' || str_starts_with($rel, '/') || preg_match('#(^|/)\.\.(/|$)#', $rel) === 1) {
                throw new RuntimeException('مسیر بازگشتی (..) ناامن در فایل ZIP شناسایی و رد شد.');
            }

            // Explicit allowlist ONLY — never touch core app PHP files, config.php, .env, storage, or geo-service/data
            $allowed = ($rel === 'docker-compose.fleet.yml')
                || str_starts_with($rel, 'docker/fleet/')
                || (str_starts_with($rel, 'geo-service/') && !str_starts_with($rel, 'geo-service/data/'));
            if (!$allowed) continue;

            $uncompSize = (int) ($stat['size'] ?? 0);
            if ($uncompSize < 0 || $uncompSize > 20_000_000) {
                throw new RuntimeException('اندازهٔ یکی از فایل‌های داخل ZIP بیش از سقف مجاز است: ' . $rel);
            }
            $bytes = $za->getFromIndex($i);
            if ($bytes === false) {
                throw new RuntimeException('خواندن فایل از داخل ZIP ناموفق بود: ' . $rel);
            }
            $dest = rtrim($appRoot, "/\\") . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            $mode = str_ends_with($rel, '.sh') ? 0755 : 0644;
            fleet_offline_atomic_write($dest, $bytes, $mode);
            $count++;
        }
    } finally {
        $za->close();
    }

    if ($count === 0) {
        throw new RuntimeException('فایل ZIP انتخاب‌شده شامل پوشهٔ geo-service نبود.');
    }
    // Guarantee Apache denies direct web access to geo-service/
    $geoHt = rtrim($appRoot, "/\\") . DIRECTORY_SEPARATOR . 'geo-service' . DIRECTORY_SEPARATOR . '.htaccess';
    if (!is_file($geoHt)) {
        fleet_offline_atomic_write($geoHt, fleet_offline_deny_htaccess(), 0644);
    }
    return $count;
}

/**
 * Write `storage/fleet-offline/fleet-geo.local.php` safely (chmod 0600, strict var_export values).
 */
function fleet_offline_write_local_config(string $dropDir, bool $enabled, string $baseUrl, string $hmacSecret, string $caCertRel = ''): string
{
    $cleanUrl = fleet_offline_validate_https_url($baseUrl);
    if (strlen($hmacSecret) < 32 || strlen($hmacSecret) > 256) {
        throw new RuntimeException('کلید محرمانه HMAC باید بین ۳۲ تا ۲۵۶ کاراکتر باشد.');
    }
    $payload = [
        'enabled' => $enabled,
        'base_url' => $cleanUrl,
        'hmac_secret' => $hmacSecret,
        'ca_cert' => $caCertRel,
        'connect_timeout' => 2,
        'timeout' => 12,
        'updated_at' => gmdate('c'),
    ];
    $php = "<?php\ndeclare(strict_types=1);\n"
        . "// Auto-generated by Fleet Offline Map Installer. Protected by storage/.htaccess.\n"
        . "if (!defined('APP_ROOT')) { http_response_code(404); exit; }\n"
        . "return " . var_export($payload, true) . ";\n";
    $path = rtrim($dropDir, "/\\") . DIRECTORY_SEPARATOR . 'fleet-geo.local.php';
    fleet_offline_atomic_write($path, $php, 0600);
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate($path, true);
    }
    return $path;
}

/**
 * Generate ready-to-run `.env.fleet`, TLS Compose override, and Linux/Windows activation scripts
 * inside `storage/fleet-offline/generated/` (protected from direct web access).
 */
function fleet_offline_generate_host_scripts(string $dropDir, string $hmacSecret, int $tlsPort = 8443): void
{
    $genDir = rtrim($dropDir, "/\\") . DIRECTORY_SEPARATOR . 'generated';
    $certDir = rtrim($dropDir, "/\\") . DIRECTORY_SEPARATOR . 'certs';
    if (!is_dir($genDir)) @mkdir($genDir, 0750, true);
    if (!is_dir($certDir)) @mkdir($certDir, 0750, true);
    @file_put_contents($genDir . DIRECTORY_SEPARATOR . '.htaccess', fleet_offline_deny_htaccess());
    @file_put_contents($certDir . DIRECTORY_SEPARATOR . '.htaccess', fleet_offline_deny_htaccess());

    // Preserve existing DB password in .env.fleet if already generated
    $envPath = $genDir . DIRECTORY_SEPARATOR . '.env.fleet';
    $pgPass = bin2hex(random_bytes(16));
    if (is_file($envPath)) {
        $existing = (string) @file_get_contents($envPath);
        if (preg_match('/^FLEET_GEO_DB_PASSWORD=([A-Za-z0-9_\-]+)$/m', $existing, $m) === 1) {
            $pgPass = $m[1];
        }
    }

    $tlsPort = max(1024, min(65535, $tlsPort));
    $envContent = "# Auto-generated by Fleet Offline Map Installer (" . gmdate('Y-m-d') . ")\n"
        . "FLEET_GEO_ENABLED=true\n"
        . "FLEET_GEO_STRICT_ROUTING=false\n"
        . "FLEET_GEO_TLS_PORT={$tlsPort}\n"
        . "FLEET_GEO_BASE_URL=https://127.0.0.1:{$tlsPort}\n"
        . "FLEET_GEO_HMAC_SECRET={$hmacSecret}\n"
        . "FLEET_GEO_DB=fleet_geo\n"
        . "FLEET_GEO_DB_USER=fleet_geo\n"
        . "FLEET_GEO_DB_PASSWORD={$pgPass}\n"
        . "FLEET_GEO_DATA_VERSION=tehran-alborz-" . date('Ymd') . "\n";
    fleet_offline_atomic_write($envPath, $envContent, 0600);

    // Apache SSL vhost snippet using already-available php:8.2-apache mod_ssl (zero extra Docker images!)
    $sslVhost = "<VirtualHost *:443>\n"
        . "  DocumentRoot /var/www/geo/public\n"
        . "  SSLEngine on\n"
        . "  SSLCertificateFile /etc/fleet-geo-certs/fleet-geo.crt\n"
        . "  SSLCertificateKeyFile /etc/fleet-geo-certs/fleet-geo.key\n"
        . "  <Directory /var/www/geo/public>\n"
        . "    AllowOverride All\n"
        . "    Require all granted\n"
        . "  </Directory>\n"
        . "</VirtualHost>\n";
    fleet_offline_atomic_write($genDir . DIRECTORY_SEPARATOR . 'geo-ssl.conf', $sslVhost, 0644);

    // Docker Compose override exposing HTTPS locally on 127.0.0.1:<tlsPort>.
    // Relative paths are anchored at APP_ROOT via `--project-directory` in the generated scripts.
    $overrideYml = "services:\n"
        . "  postgis:\n"
        . "    volumes:\n"
        . "      - ./geo-service/data:/fleet-data:ro\n"
        . "  geo-service:\n"
        . "    ports:\n"
        . "      - \"127.0.0.1:\${FLEET_GEO_TLS_PORT:-{$tlsPort}}:443\"\n"
        . "    volumes:\n"
        . "      - ./storage/fleet-offline/certs:/etc/fleet-geo-certs:ro\n"
        . "      - ./storage/fleet-offline/generated/geo-ssl.conf:/etc/apache2/sites-available/fleet-geo-ssl.conf:ro\n"
        . "    entrypoint: [\"/bin/sh\", \"-c\", \"a2enmod ssl >/dev/null 2>&1 && a2ensite fleet-geo-ssl >/dev/null 2>&1 && exec docker-php-entrypoint apache2-foreground\"]\n"
        . "  valhalla:\n"
        . "    volumes:\n"
        . "      - ./geo-service/data:/custom_files\n";
    fleet_offline_atomic_write($genDir . DIRECTORY_SEPARATOR . 'docker-compose.geo-tls.yml', $overrideYml, 0644);

    // Linux / macOS one-shot script
    $sh = "#!/usr/bin/env bash\n"
        . "set -euo pipefail\n"
        . "SCRIPT_DIR=\"\$(cd -- \"\$(dirname -- \"\${BASH_SOURCE[0]}\")\" && pwd)\"\n"
        . "OFFLINE_DIR=\"\$(cd -- \"\$SCRIPT_DIR/..\" && pwd)\"\n"
        . "APP_ROOT=\"\$(cd -- \"\$OFFLINE_DIR/../..\" && pwd)\"\n"
        . "CERT_DIR=\"\$OFFLINE_DIR/certs\"\n"
        . "ENV_FILE=\"\$SCRIPT_DIR/.env.fleet\"\n\n"
        . "command -v docker >/dev/null 2>&1 || { echo 'Docker پیدا نشد. ابتدا Docker را نصب و اجرا کنید.' >&2; exit 1; }\n"
        . "mkdir -p \"\$CERT_DIR\" \"\$APP_ROOT/geo-service/data\"\n\n"
        . "echo '==> 1) بارگذاری ایمیج‌های آفلاین Docker (در صورت وجود فایل .tar)...'\n"
        . "shopt -s nullglob\n"
        . "for img in \"\$OFFLINE_DIR\"/*.tar \"\$OFFLINE_DIR\"/*.tar.gz \"\$OFFLINE_DIR\"/docker-images/*.tar \"\$OFFLINE_DIR\"/docker-images/*.tar.gz; do\n"
        . "  base=\"\$(basename \"\$img\")\"\n"
        . "  case \"\$base\" in maplibre-gl*|*noto-sans-arabic*|valhalla_tiles.tar) continue ;; esac\n"
        . "  echo \"  docker load -i \$base\"\n"
        . "  docker load -i \"\$img\"\n"
        . "done\n"
        . "shopt -u nullglob\n\n"
        . "echo '==> 2) بررسی یا صدور گواهی HTTPS داخلی (self-signed برای 127.0.0.1)...'\n"
        . "if [[ ! -s \"\$CERT_DIR/fleet-geo.crt\" || ! -s \"\$CERT_DIR/fleet-geo.key\" ]]; then\n"
        . "  if command -v openssl >/dev/null 2>&1; then\n"
        . "    openssl req -x509 -nodes -newkey rsa:2048 -days 1825 \\\n"
        . "      -keyout \"\$CERT_DIR/fleet-geo.key\" -out \"\$CERT_DIR/fleet-geo.crt\" \\\n"
        . "      -subj '/CN=fleet-geo.internal' \\\n"
        . "      -addext 'subjectAltName=IP:127.0.0.1,DNS:localhost,DNS:fleet-geo.internal'\n"
        . "  else\n"
        . "    docker run --rm -v \"\$CERT_DIR:/certs\" php:8.2-apache openssl req -x509 -nodes -newkey rsa:2048 -days 1825 \\\n"
        . "      -keyout /certs/fleet-geo.key -out /certs/fleet-geo.crt \\\n"
        . "      -subj '/CN=fleet-geo.internal' \\\n"
        . "      -addext 'subjectAltName=IP:127.0.0.1,DNS:localhost,DNS:fleet-geo.internal'\n"
        . "  fi\n"
        . "  chmod 600 \"\$CERT_DIR/fleet-geo.key\"\n"
        . "  chmod 644 \"\$CERT_DIR/fleet-geo.crt\"\n"
        . "fi\n\n"
        . "echo '==> 3) اجرای سرویس‌های PostGIS و geo-service (HTTPS روی 127.0.0.1:{$tlsPort})...'\n"
        . "cd \"\$APP_ROOT\"\n"
        . "PROFILES=(--profile geo)\n"
        . "if [[ -s \"\$APP_ROOT/geo-service/data/valhalla_tiles.tar\" ]]; then\n"
        . "  PROFILES+=(--profile routing)\n"
        . "fi\n"
        . "docker compose --project-directory \"\$APP_ROOT\" -f docker-compose.fleet.yml -f \"\$SCRIPT_DIR/docker-compose.geo-tls.yml\" --env-file \"\$ENV_FILE\" \"\${PROFILES[@]}\" up -d --build postgis geo-service\n"
        . "if [[ -s \"\$APP_ROOT/geo-service/data/valhalla_tiles.tar\" ]]; then\n"
        . "  docker compose --project-directory \"\$APP_ROOT\" -f docker-compose.fleet.yml -f \"\$SCRIPT_DIR/docker-compose.geo-tls.yml\" --env-file \"\$ENV_FILE\" --profile routing up -d valhalla\n"
        . "fi\n\n"
        . "echo ''\n"
        . "echo '✓ سرویس‌های نقشه آفلاین بالا آمدند.'\n"
        . "echo 'اکنون در سامانه وارد «مدیریت ناوگان -> تنظیمات و اولویت» شوید و دکمهٔ «تست و فعال‌سازی اتصال نقشه» را بزنید.'\n"
        . "if [[ -s \"\$APP_ROOT/geo-service/data/iran-latest.osm.pbf\" ]]; then\n"
        . "  echo 'نکته: برای ورود داده‌های خیابان‌ها/مکان‌های تهران و البرز از iran-latest.osm.pbf به PostGIS، اسکریپت زیر را اجرا کنید:'\n"
        . "  echo '  bash geo-service/import/import-osm-tehran-alborz.sh'\n"
        . "fi\n";
    fleet_offline_atomic_write($genDir . DIRECTORY_SEPARATOR . 'activate-fleet-geo.sh', $sh, 0755);

    // Windows PowerShell one-shot script
    $ps1 = "\$ErrorActionPreference = 'Stop'\n"
        . "\$ScriptDir = Split-Path -Parent \$MyInvocation.MyCommand.Path\n"
        . "\$OfflineDir = Resolve-Path (Join-Path \$ScriptDir '..')\n"
        . "\$AppRoot = Resolve-Path (Join-Path \$OfflineDir '..\\..')\n"
        . "\$CertDir = Join-Path \$OfflineDir 'certs'\n"
        . "\$EnvFile = Join-Path \$ScriptDir '.env.fleet'\n\n"
        . "if (-not (Get-Command docker -ErrorAction SilentlyContinue)) {\n"
        . "  Write-Error 'Docker Desktop پیدا نشد. ابتدا Docker را نصب و اجرا کنید.'\n"
        . "  exit 1\n"
        . "}\n"
        . "New-Item -ItemType Directory -Force -Path \$CertDir | Out-Null\n"
        . "New-Item -ItemType Directory -Force -Path (Join-Path \$AppRoot 'geo-service\\data') | Out-Null\n\n"
        . "Write-Host '==> 1) Loading offline Docker image archives (if any)...'\n"
        . "\$SearchDirs = @(\$OfflineDir, (Join-Path \$OfflineDir 'docker-images'))\n"
        . "foreach (\$d in \$SearchDirs) {\n"
        . "  if (-not (Test-Path \$d)) { continue }\n"
        . "  Get-ChildItem -Path \$d -File | Where-Object { \$_.Name -match '\\.(tar|tar\\.gz)\$' } | ForEach-Object {\n"
        . "    if (\$_.Name -like 'maplibre-gl*' -or \$_.Name -like '*noto-sans-arabic*' -or \$_.Name -eq 'valhalla_tiles.tar') { return }\n"
        . "    Write-Host \"  docker load -i \$(\$_.Name)\"\n"
        . "    docker load -i \$_.FullName\n"
        . "  }\n"
        . "}\n\n"
        . "\$Crt = Join-Path \$CertDir 'fleet-geo.crt'\n"
        . "\$Key = Join-Path \$CertDir 'fleet-geo.key'\n"
        . "if (-not (Test-Path \$Crt) -or -not (Test-Path \$Key)) {\n"
        . "  Write-Host '==> 2) Generating local self-signed HTTPS cert (127.0.0.1 / fleet-geo.internal)...'\n"
        . "  docker run --rm -v \"\${CertDir}:/certs\" php:8.2-apache openssl req -x509 -nodes -newkey rsa:2048 -days 1825 `\n"
        . "    -keyout /certs/fleet-geo.key -out /certs/fleet-geo.crt `\n"
        . "    -subj '/CN=fleet-geo.internal' `\n"
        . "    -addext 'subjectAltName=IP:127.0.0.1,DNS:localhost,DNS:fleet-geo.internal'\n"
        . "}\n\n"
        . "Write-Host '==> 3) Starting PostGIS & geo-service on https://127.0.0.1:{$tlsPort} ...'\n"
        . "Set-Location \$AppRoot\n"
        . "\$Override = Join-Path \$ScriptDir 'docker-compose.geo-tls.yml'\n"
        . "docker compose --project-directory \$AppRoot -f docker-compose.fleet.yml -f \$Override --env-file \$EnvFile --profile geo up -d --build postgis geo-service\n"
        . "if (Test-Path (Join-Path \$AppRoot 'geo-service\\data\\valhalla_tiles.tar')) {\n"
        . "  docker compose --project-directory \$AppRoot -f docker-compose.fleet.yml -f \$Override --env-file \$EnvFile --profile routing up -d valhalla\n"
        . "}\n"
        . "Write-Host ''\n"
        . "Write-Host 'Done! Open Fleet -> Settings in your browser and click the test/activate button.' -ForegroundColor Green\n";
    fleet_offline_atomic_write($genDir . DIRECTORY_SEPARATOR . 'activate-fleet-geo.ps1', $ps1, 0644);
}

/**
 * Execute one-click offline bundle installation for everything discovered in `storage/fleet-offline/`.
 * Never throws away partial step successes; records a structured Persian report + `fleet_audit` entry.
 *
 * @param array<string, mixed> $user
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function fleet_offline_install_bundle(array $user, array $input = [], ?string $appRoot = null, ?string $dropDir = null, bool $skipAudit = false): array
{
    if (!user_can($user, 'fleet.settings.manage')) {
        throw new RuntimeException('مجوز نصب بستهٔ نقشه و تغییر تنظیمات ناوگان را ندارید.');
    }
    if (function_exists('set_time_limit')) {
        @set_time_limit(300);
    }

    $root = rtrim($appRoot ?? APP_ROOT, "/\\");
    $dir = fleet_offline_ensure_dir($dropDir ?? ($root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'fleet-offline'));
    $scan = fleet_offline_scan($root, $dir);

    $movePbf = !empty($input['move_pbf']);
    $forceEnable = !empty($input['force_enable_geo']);
    $wantGeoConfig = !isset($input['configure_geo']) || !empty($input['configure_geo']);
    $rawUrl = trim((string) ($input['geo_base_url'] ?? ''));
    $rawSecret = trim((string) ($input['geo_hmac_secret'] ?? ''));

    $steps = [];
    $okCount = 0;
    $warnCount = 0;
    $errCount = 0;
    $addStep = static function (string $key, string $title, string $status, string $detail) use (&$steps, &$okCount, &$warnCount, &$errCount): void {
        $steps[] = ['key' => $key, 'title' => $title, 'status' => $status, 'detail' => $detail];
        if ($status === 'ok') $okCount++;
        elseif ($status === 'warn') $warnCount++;
        elseif ($status === 'error') $errCount++;
    };

    // ── Step 1: MapLibre GL JS ───────────────────────────────────────────
    try {
        $destDir = $root . '/assets/vendor/maplibre-gl';
        if ($scan['maplibre']['mode'] === 'tgz' && is_array($scan['maplibre']['file'])) {
            $tgzPath = (string) $scan['maplibre']['file']['path'];
            $tgzName = (string) $scan['maplibre']['file']['name'];
            $sha512b64 = base64_encode((string) hash_file('sha512', $tgzPath, true));
            $hashPinned = hash_equals(FLEET_OFFLINE_MAPLIBRE_SHA512_B64, $sha512b64);

            $members = fleet_offline_extract_targz_members($tgzPath, [
                'package/dist/maplibre-gl.mjs' => 'maplibre-gl.mjs',
                'package/dist/maplibre-gl-worker.mjs' => 'maplibre-gl-worker.mjs',
                'package/dist/maplibre-gl.css' => 'maplibre-gl.css',
                'package/LICENSE.txt' => 'LICENSE.txt',
                'package/LICENSE' => 'LICENSE.fallback',
            ]);
            foreach (['maplibre-gl.mjs', 'maplibre-gl-worker.mjs', 'maplibre-gl.css'] as $req) {
                if (!isset($members[$req]) || $members[$req] === '') {
                    throw new RuntimeException('فایل ضروری ' . $req . ' داخل ' . $tgzName . ' یافت نشد.');
                }
            }
            $license = $members['LICENSE.txt'] ?? ($members['LICENSE.fallback'] ?? '');
            if ($license === '') {
                throw new RuntimeException('فایل مجوز LICENSE.txt داخل ' . $tgzName . ' یافت نشد.');
            }
            $sums = [];
            foreach (['maplibre-gl.mjs', 'maplibre-gl-worker.mjs', 'maplibre-gl.css'] as $fn) {
                fleet_offline_atomic_write($destDir . '/' . $fn, $members[$fn], 0644);
                $sums[] = hash('sha256', $members[$fn]) . '  ' . $fn;
            }
            fleet_offline_atomic_write($destDir . '/LICENSE.txt', $license, 0644);
            $sums[] = hash('sha256', $license) . '  LICENSE.txt';
            fleet_offline_atomic_write($destDir . '/SHA256SUMS', implode("\n", $sums) . "\n", 0644);
            if (!is_file($destDir . '/.htaccess')) {
                fleet_offline_atomic_write(
                    $destDir . '/.htaccess',
                    "<IfModule mod_mime.c>\n  AddType text/javascript .mjs\n</IfModule>\n",
                    0644
                );
            }
            $note = $hashPinned ? 'امضای SHA-512 نسخهٔ رسمی 6.20.0 تأیید شد.' : 'استخراج کامل انجام شد (نسخهٔ متفاوت از 6.20.0 پین‌شده).';
            $addStep('maplibre', 'نمایشگر نقشه MapLibre GL', 'ok', "از «{$tgzName}» در assets/vendor/maplibre-gl/ نصب شد. {$note}");
        } elseif ($scan['maplibre']['mode'] === 'raw') {
            $sums = [];
            foreach (['maplibre-gl.mjs', 'maplibre-gl-worker.mjs', 'maplibre-gl.css'] as $fn) {
                $src = $dir . DIRECTORY_SEPARATOR . $fn;
                fleet_offline_stream_copy($src, $destDir . '/' . $fn, false);
                $sums[] = hash_file('sha256', $destDir . '/' . $fn) . '  ' . $fn;
            }
            $licSrc = is_file($dir . DIRECTORY_SEPARATOR . 'LICENSE.txt') ? ($dir . DIRECTORY_SEPARATOR . 'LICENSE.txt') : null;
            if ($licSrc !== null) {
                fleet_offline_stream_copy($licSrc, $destDir . '/LICENSE.txt', false);
                $sums[] = hash_file('sha256', $destDir . '/LICENSE.txt') . '  LICENSE.txt';
            }
            fleet_offline_atomic_write($destDir . '/SHA256SUMS', implode("\n", $sums) . "\n", 0644);
            $addStep('maplibre', 'نمایشگر نقشه MapLibre GL', 'ok', 'فایل‌های استخراج‌شده در assets/vendor/maplibre-gl/ کپی و ثبت شدند.');
        } elseif ($scan['maplibre']['installed']) {
            $addStep('maplibre', 'نمایشگر نقشه MapLibre GL', 'ok', 'از قبل در assets/vendor/maplibre-gl/ نصب و آماده است.');
        } else {
            $addStep('maplibre', 'نمایشگر نقشه MapLibre GL', 'warn', 'فایل maplibre-gl-6.20.0.tgz در پوشهٔ storage/fleet-offline یافت نشد.');
        }
    } catch (Throwable $e) {
        $addStep('maplibre', 'نمایشگر نقشه MapLibre GL', 'error', $e->getMessage());
    }

    // ── Step 2: Noto Sans Arabic Fonts ───────────────────────────────────
    try {
        $fontList = [
            'noto-sans-arabic-arabic-400-normal.woff2',
            'noto-sans-arabic-arabic-700-normal.woff2',
            'noto-sans-arabic-latin-400-normal.woff2',
            'noto-sans-arabic-latin-700-normal.woff2',
        ];
        $fontDest = $root . '/assets/fonts';
        if ($scan['fonts']['mode'] === 'tgz' && is_array($scan['fonts']['file'])) {
            $tgzPath = (string) $scan['fonts']['file']['path'];
            $tgzName = (string) $scan['fonts']['file']['name'];
            $sha512b64 = base64_encode((string) hash_file('sha512', $tgzPath, true));
            $hashPinned = hash_equals(FLEET_OFFLINE_FONTS_SHA512_B64, $sha512b64);

            $wanted = [
                'package/LICENSE' => 'OFL-1.1.txt',
                'package/LICENSE.txt' => 'OFL-1.1.fallback',
            ];
            foreach ($fontList as $fn) {
                $wanted['package/files/' . $fn] = $fn;
            }
            $members = fleet_offline_extract_targz_members($tgzPath, $wanted, 5_000_000);
            foreach ($fontList as $fn) {
                if (!isset($members[$fn]) || $members[$fn] === '') {
                    throw new RuntimeException('فایل فونت ' . $fn . ' داخل ' . $tgzName . ' یافت نشد.');
                }
            }
            $ofl = $members['OFL-1.1.txt'] ?? ($members['OFL-1.1.fallback'] ?? '');
            if ($ofl === '') {
                throw new RuntimeException('فایل مجوز OFL داخل ' . $tgzName . ' یافت نشد.');
            }
            $sums = [];
            foreach ($fontList as $fn) {
                fleet_offline_atomic_write($fontDest . '/' . $fn, $members[$fn], 0644);
                $sums[] = hash('sha256', $members[$fn]) . '  ' . $fn;
            }
            fleet_offline_atomic_write($fontDest . '/OFL-1.1.txt', $ofl, 0644);
            $sums[] = hash('sha256', $ofl) . '  OFL-1.1.txt';
            fleet_offline_atomic_write($fontDest . '/NOTO-SANS-ARABIC-SHA256SUMS', implode("\n", $sums) . "\n", 0644);
            $note = $hashPinned ? 'امضای SHA-512 نسخهٔ رسمی 5.3.0 تأیید شد.' : 'استخراج کامل انجام شد.';
            $addStep('fonts', 'فونت فارسی نقشه (Noto Sans Arabic)', 'ok', "۴ فایل woff2 و مجوز OFL از «{$tgzName}» در assets/fonts/ نصب شد. {$note}");
        } elseif ($scan['fonts']['mode'] === 'raw') {
            $sums = [];
            foreach ($fontList as $fn) {
                fleet_offline_stream_copy($dir . DIRECTORY_SEPARATOR . $fn, $fontDest . '/' . $fn, false);
                $sums[] = hash_file('sha256', $fontDest . '/' . $fn) . '  ' . $fn;
            }
            foreach (['OFL-1.1.txt', 'LICENSE', 'LICENSE.txt'] as $lf) {
                if (is_file($dir . DIRECTORY_SEPARATOR . $lf)) {
                    fleet_offline_stream_copy($dir . DIRECTORY_SEPARATOR . $lf, $fontDest . '/OFL-1.1.txt', false);
                    $sums[] = hash_file('sha256', $fontDest . '/OFL-1.1.txt') . '  OFL-1.1.txt';
                    break;
                }
            }
            fleet_offline_atomic_write($fontDest . '/NOTO-SANS-ARABIC-SHA256SUMS', implode("\n", $sums) . "\n", 0644);
            $addStep('fonts', 'فونت فارسی نقشه (Noto Sans Arabic)', 'ok', 'فایل‌های فونت در assets/fonts/ کپی شدند.');
        } elseif ($scan['fonts']['installed']) {
            $addStep('fonts', 'فونت فارسی نقشه (Noto Sans Arabic)', 'ok', 'از قبل در assets/fonts/ نصب و آماده است.');
        } else {
            $addStep('fonts', 'فونت فارسی نقشه (Noto Sans Arabic)', 'info', 'یافت نشد (اختیاری؛ نقشه بدون برچسب فونت نیز کار می‌کند).');
        }
    } catch (Throwable $e) {
        $addStep('fonts', 'فونت فارسی نقشه (Noto Sans Arabic)', 'error', $e->getMessage());
    }

    // ── Step 3: geo-service/ + docker/fleet/ + docker-compose.fleet.yml ──
    try {
        if ($scan['geo_bundle']['found'] && is_array($scan['geo_bundle']['file'])) {
            $zPath = (string) $scan['geo_bundle']['file']['path'];
            $zName = (string) $scan['geo_bundle']['file']['name'];
            $extractedCount = fleet_offline_extract_geo_zip($zPath, $root);
            $addStep('geo_bundle', 'فایل‌های سرویس نقشه و Docker', 'ok', "{$extractedCount} فایل ایمن (geo-service/، docker/fleet/ و docker-compose.fleet.yml) از «{$zName}» استخراج شد.");
        } elseif ($scan['geo_bundle']['installed']) {
            $addStep('geo_bundle', 'فایل‌های سرویس نقشه و Docker', 'ok', 'پوشه‌های geo-service/ و docker-compose.fleet.yml از قبل روی سرور موجود هستند.');
        } else {
            $addStep('geo_bundle', 'فایل‌های سرویس نقشه و Docker', 'warn', 'فایل ZIP شامل geo-service در پوشه یافت نشد (فقط برای اجرای سرویس نقشه/Valhalla لازم است).');
        }
    } catch (Throwable $e) {
        $addStep('geo_bundle', 'فایل‌های سرویس نقشه و Docker', 'error', $e->getMessage());
    }

    // ── Step 4: Iran OSM PBF (+ optional MD5 verification) & extras ──────
    $geoDataDir = $root . '/geo-service/data';
    try {
        if ($scan['iran_pbf']['found'] && is_array($scan['iran_pbf']['file'])) {
            $pbfPath = (string) $scan['iran_pbf']['file']['path'];
            $pbfName = (string) $scan['iran_pbf']['file']['name'];
            $pbfSize = (int) $scan['iran_pbf']['file']['size'];
            $md5Note = 'بدون فایل .md5 کنترلی.';
            if (is_array($scan['iran_pbf']['md5_file'])) {
                $md5Raw = trim((string) @file_get_contents((string) $scan['iran_pbf']['md5_file']['path']));
                if (preg_match('/^([a-f0-9]{32})\b/i', $md5Raw, $m) !== 1) {
                    throw new RuntimeException('فرمت فایل کنترلی MD5 نامعتبر است: ' . $scan['iran_pbf']['md5_file']['name']);
                }
                $expectedMd5 = strtolower($m[1]);
                $actualMd5 = strtolower((string) hash_file('md5', $pbfPath));
                if (!hash_equals($expectedMd5, $actualMd5)) {
                    throw new RuntimeException("فایل «{$pbfName}» ناقص یا آسیب‌دیده است! MD5 موردانتظار: {$expectedMd5} — مقدار واقعی: {$actualMd5}");
                }
                $md5Note = "سلامت فایل با MD5 تأیید شد ({$actualMd5}).";
            }
            if (!is_dir($geoDataDir)) @mkdir($geoDataDir, 0750, true);
            @file_put_contents($geoDataDir . '/.htaccess', fleet_offline_deny_htaccess());
            $destPbf = $geoDataDir . '/iran-latest.osm.pbf';
            $alreadyIdentical = is_file($destPbf) && (int) filesize($destPbf) === $pbfSize;
            $srcSha = (string) hash_file('sha256', $pbfPath);
            if ($alreadyIdentical) {
                $destSha = (string) hash_file('sha256', $destPbf);
                if (!hash_equals($srcSha, $destSha)) {
                    $alreadyIdentical = false;
                }
            }
            if ($alreadyIdentical) {
                if ($movePbf) {
                    @unlink($pbfPath);
                }
                $actionTxt = $movePbf ? 'از قبل یکسان بود؛ نسخهٔ تکراری حذف شد.' : 'از قبل با همین SHA-256 در geo-service/data/ موجود است.';
            } else {
                fleet_offline_stream_copy($pbfPath, $destPbf, $movePbf);
                $actionTxt = $movePbf ? 'به geo-service/data/iran-latest.osm.pbf منتقل شد.' : 'در geo-service/data/iran-latest.osm.pbf کپی شد.';
            }
            fleet_offline_atomic_write($geoDataDir . '/iran-latest.osm.pbf.sha256', $srcSha . "  iran-latest.osm.pbf\n", 0644);
            $addStep('iran_pbf', 'دادهٔ نقشهٔ ایران (OpenStreetMap PBF)', 'ok', "«{$pbfName}» (" . fleet_offline_format_bytes($pbfSize) . ") {$actionTxt} {$md5Note}");
        } elseif ($scan['iran_pbf']['installed']) {
            $addStep('iran_pbf', 'دادهٔ نقشهٔ ایران (OpenStreetMap PBF)', 'ok', 'از قبل در geo-service/data/iran-latest.osm.pbf آماده است (' . fleet_offline_format_bytes((int) $scan['iran_pbf']['installed_size']) . ').');
        } else {
            $addStep('iran_pbf', 'دادهٔ نقشهٔ ایران (OpenStreetMap PBF)', 'info', 'فایل iran-latest.osm.pbf در پوشه یافت نشد.');
        }

        if ($scan['clipped_pbf']['found'] && is_array($scan['clipped_pbf']['file'])) {
            if (!is_dir($geoDataDir)) @mkdir($geoDataDir, 0750, true);
            @file_put_contents($geoDataDir . '/.htaccess', fleet_offline_deny_htaccess());
            fleet_offline_stream_copy((string) $scan['clipped_pbf']['file']['path'], $geoDataDir . '/tehran-alborz.osm.pbf', $movePbf);
            $addStep('clipped_pbf', 'برش نقشهٔ تهران و البرز', 'ok', 'در geo-service/data/tehran-alborz.osm.pbf قرار گرفت.');
        }
        if ($scan['valhalla_tiles']['found'] && is_array($scan['valhalla_tiles']['file'])) {
            if (!is_dir($geoDataDir)) @mkdir($geoDataDir, 0750, true);
            @file_put_contents($geoDataDir . '/.htaccess', fleet_offline_deny_htaccess());
            fleet_offline_stream_copy((string) $scan['valhalla_tiles']['file']['path'], $geoDataDir . '/valhalla_tiles.tar', $movePbf);
            $addStep('valhalla_tiles', 'گراف مسیریابی Valhalla', 'ok', 'در geo-service/data/valhalla_tiles.tar قرار گرفت.');
        }
    } catch (Throwable $e) {
        $addStep('iran_pbf', 'دادهٔ نقشهٔ ایران (OpenStreetMap PBF)', 'error', $e->getMessage());
    }

    // ── Step 5: Generate local HMAC secret, host scripts & connect geo-service ──
    $geoActivated = false;
    try {
        if ($wantGeoConfig) {
            $existingLocal = [];
            $localCfgFile = $dir . DIRECTORY_SEPARATOR . 'fleet-geo.local.php';
            if (is_file($localCfgFile)) {
                $tmpCfg = @include $localCfgFile;
                if (is_array($tmpCfg)) $existingLocal = $tmpCfg;
            }
            $cfgBase = function_exists('cfg') ? trim((string) cfg('fleet_geo.base_url', '')) : '';
            $cfgSecret = function_exists('cfg') ? trim((string) cfg('fleet_geo.hmac_secret', '')) : '';
            $cfgEnabled = function_exists('cfg') && (bool) cfg('fleet_geo.enabled', false) && strlen($cfgSecret) >= 32;

            $baseUrl = $rawUrl !== ''
                ? $rawUrl
                : (trim((string) ($existingLocal['base_url'] ?? '')) !== ''
                    ? (string) $existingLocal['base_url']
                    : ($cfgBase !== '' && $cfgBase !== 'https://fleet-geo.internal' && $cfgBase !== 'https://geo-proxy.internal'
                        ? $cfgBase
                        : 'https://127.0.0.1:8443'));
            $baseUrl = fleet_offline_validate_https_url($baseUrl);

            $secret = $rawSecret !== ''
                ? $rawSecret
                : (strlen((string) ($existingLocal['hmac_secret'] ?? '')) >= 32
                    ? (string) $existingLocal['hmac_secret']
                    : (strlen($cfgSecret) >= 32 ? $cfgSecret : bin2hex(random_bytes(32))));

            $port = (int) (parse_url($baseUrl, PHP_URL_PORT) ?: 8443);
            fleet_offline_generate_host_scripts($dir, $secret, $port);

            $caRel = is_file($dir . DIRECTORY_SEPARATOR . 'certs' . DIRECTORY_SEPARATOR . 'fleet-geo.crt')
                ? 'storage/fleet-offline/certs/fleet-geo.crt'
                : '';

            if ($cfgEnabled) {
                $geoActivated = true;
                $addStep('geo_config', 'پیکربندی و اسکریپت‌های سرویس نقشه', 'ok', 'سرویس نقشه از طریق config.php فعال است؛ اسکریپت‌های آمادهٔ راه‌اندازی نیز در storage/fleet-offline/generated/ به‌روز شدند.');
            } else {
                // Save prepared config (enabled=true temporarily to probe health, then revert to false unless reachable or forceEnable)
                fleet_offline_write_local_config($dir, true, $baseUrl, $secret, $caRel);
                if (function_exists('fleet_geo_local_config')) {
                    fleet_geo_local_config(true);
                }
                $probe = function_exists('fleet_geo_health') ? fleet_geo_health() : ['status' => 'disabled'];
                if (($probe['status'] ?? '') === 'ok') {
                    $geoActivated = true;
                    $addStep('geo_config', 'اتصال و فعال‌سازی سرویس نقشه (geo-service)', 'ok', "متصل و فعال شد ({$baseUrl}). پوشش تهران/البرز: " . (!empty($probe['coverage_ready']) ? 'آماده' : 'در انتظار ورود دادهٔ OSM') . '.');
                } elseif ($forceEnable) {
                    $geoActivated = true;
                    $addStep('geo_config', 'اتصال و فعال‌سازی سرویس نقشه (geo-service)', 'warn', "طبق انتخاب شما روی {$baseUrl} فعال شد، اما هنوز پاسخی از سرویس دریافت نشد (" . (string) ($probe['error'] ?? 'خاموش') . '). اسکریپت راه‌اندازی در storage/fleet-offline/generated/ ساخته شد.');
                } else {
                    fleet_offline_write_local_config($dir, false, $baseUrl, $secret, $caRel);
                    if (function_exists('fleet_geo_local_config')) {
                        fleet_geo_local_config(true);
                    }
                    $imgCount = count($scan['docker_images']);
                    $imgHint = $imgCount > 0 ? " ({$imgCount} فایل ایمیج Docker نیز شناسایی شد و در اسکریپت خودکار بارگذاری می‌شود)." : '';
                    $addStep(
                        'geo_config',
                        'پیکربندی و اسکریپت‌های Docker / PostGIS / Valhalla',
                        'warn',
                        "کلید امن HMAC، فایل .env.fleet و اسکریپت‌های یک‌کلیک activate-fleet-geo.ps1 (ویندوز) و activate-fleet-geo.sh (لینوکس) در storage/fleet-offline/generated/ ساخته شدند{$imgHint} چون سرویس نقشه روی {$baseUrl} هنوز روشن نیست، اتصال فعلاً غیرفعال نگه داشته شد تا سرعت سامانه افت نکند؛ پس از اجرای یک‌بارهٔ اسکریپت روی سرور، دکمهٔ «تست و فعال‌سازی اتصال نقشه» را بزنید."
                    );
                }
            }
        }
    } catch (Throwable $e) {
        $addStep('geo_config', 'پیکربندی سرویس نقشه (geo-service)', 'error', $e->getMessage());
    }

    $report = [
        'ran_at' => date('Y-m-d H:i:s'),
        'actor_id' => (int) ($user['id'] ?? 0),
        'actor_name' => (string) ($user['full_name'] ?? ($user['username'] ?? '')),
        'ok_count' => $okCount,
        'warn_count' => $warnCount,
        'error_count' => $errCount,
        'geo_activated' => $geoActivated,
        'steps' => $steps,
    ];
    @file_put_contents(
        $dir . DIRECTORY_SEPARATOR . 'last-install-report.json',
        json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n"
    );

    if (!$skipAudit && function_exists('fleet_audit') && function_exists('db')) {
        try {
            $pdo = db();
            fleet_audit($pdo, (int) $user['id'], 'settings', 1, 'fleet_offline_bundle_installed', [
                'ok_count' => $okCount,
                'warn_count' => $warnCount,
                'error_count' => $errCount,
                'geo_activated' => $geoActivated,
                'step_statuses' => array_column($steps, 'status', 'key'),
            ]);
        } catch (Throwable) {
            // Never hide a completed filesystem installation behind an audit failure
        }
    }

    return $report;
}

/**
 * Probe the prepared local `geo-service` HTTPS endpoint and enable it automatically if healthy.
 *
 * @param array<string, mixed> $user
 * @return array{ok: bool, message: string, health: array<string, mixed>}
 */
function fleet_offline_test_and_enable_geo(array $user, string $overrideUrl = '', string $overrideSecret = ''): array
{
    if (!user_can($user, 'fleet.settings.manage')) {
        throw new RuntimeException('مجوز تغییر تنظیمات ناوگان را ندارید.');
    }
    $dir = fleet_offline_ensure_dir();
    $localFile = $dir . DIRECTORY_SEPARATOR . 'fleet-geo.local.php';
    $existing = [];
    if (is_file($localFile)) {
        $tmp = @include $localFile;
        if (is_array($tmp)) $existing = $tmp;
    }

    $cfgEnabled = function_exists('cfg') && (bool) cfg('fleet_geo.enabled', false) && strlen((string) cfg('fleet_geo.hmac_secret', '')) >= 32;
    if ($cfgEnabled && $overrideUrl === '' && $overrideSecret === '') {
        $h = fleet_geo_health();
        $ok = ($h['status'] ?? '') === 'ok';
        return [
            'ok' => $ok,
            'message' => $ok
                ? 'اتصال به سرویس نقشه آفلاین (از طریق config.php) برقرار و سالم است.'
                : ('اتصال از طریق config.php برقرار نشد: ' . (string) ($h['error'] ?? $h['status'])),
            'health' => $h,
        ];
    }

    $baseUrl = trim($overrideUrl) !== '' ? trim($overrideUrl) : (string) ($existing['base_url'] ?? 'https://127.0.0.1:8443');
    $baseUrl = fleet_offline_validate_https_url($baseUrl);
    $secret = trim($overrideSecret) !== '' ? trim($overrideSecret) : (string) ($existing['hmac_secret'] ?? '');
    if (strlen($secret) < 32) {
        throw new RuntimeException('هنوز کلید HMAC محلی ساخته نشده است؛ ابتدا دکمهٔ «نصب و فعال‌سازی همهٔ موارد یافت‌شده» را بزنید یا کلید ۳۲+ کاراکتری وارد کنید.');
    }
    $caRel = is_file($dir . DIRECTORY_SEPARATOR . 'certs' . DIRECTORY_SEPARATOR . 'fleet-geo.crt')
        ? 'storage/fleet-offline/certs/fleet-geo.crt'
        : '';

    fleet_offline_write_local_config($dir, true, $baseUrl, $secret, $caRel);
    fleet_geo_local_config(true);
    $h = fleet_geo_health();
    if (($h['status'] ?? '') === 'ok') {
        if (function_exists('fleet_audit') && function_exists('db')) {
            try {
                fleet_audit(db(), (int) $user['id'], 'settings', 1, 'fleet_geo_local_enabled', ['base_url' => $baseUrl, 'coverage_ready' => !empty($h['coverage_ready'])]);
            } catch (Throwable) {
            }
        }
        return [
            'ok' => true,
            'message' => "اتصال HTTPS به سرویس نقشه روی {$baseUrl} تأیید و فعال شد! پوشش تهران/البرز: " . (!empty($h['coverage_ready']) ? 'آماده' : 'در انتظار ورود دادهٔ OSM') . '.',
            'health' => $h,
        ];
    }

    // Revert to disabled so portal pages don't suffer timeouts on dead endpoints
    fleet_offline_write_local_config($dir, false, $baseUrl, $secret, $caRel);
    fleet_geo_local_config(true);
    return [
        'ok' => false,
        'message' => "سرویس نقشه روی {$baseUrl} پاسخ نداد (" . (string) ($h['error'] ?? $h['status']) . '). اتصال غیرفعال ماند؛ مطمئن شوید اسکریپت activate-fleet-geo روی سرور اجرا شده است.',
        'health' => $h,
    ];
}

function fleet_offline_disable_local_geo(array $user): void
{
    if (!user_can($user, 'fleet.settings.manage')) {
        throw new RuntimeException('مجوز تغییر تنظیمات ناوگان را ندارید.');
    }
    $dir = fleet_offline_ensure_dir();
    $localFile = $dir . DIRECTORY_SEPARATOR . 'fleet-geo.local.php';
    if (!is_file($localFile)) return;
    $existing = @include $localFile;
    if (!is_array($existing)) return;
    $baseUrl = (string) ($existing['base_url'] ?? 'https://127.0.0.1:8443');
    $secret = (string) ($existing['hmac_secret'] ?? '');
    if (strlen($secret) >= 32) {
        fleet_offline_write_local_config($dir, false, $baseUrl, $secret, (string) ($existing['ca_cert'] ?? ''));
    } else {
        @unlink($localFile);
    }
    if (function_exists('fleet_geo_local_config')) {
        fleet_geo_local_config(true);
    }
    if (function_exists('fleet_audit') && function_exists('db')) {
        try {
            fleet_audit(db(), (int) $user['id'], 'settings', 1, 'fleet_geo_local_disabled', ['base_url' => $baseUrl]);
        } catch (Throwable) {
        }
    }
}
