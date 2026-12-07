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
        $guide = "پوشهٔ نصب یک‌کلیک بستهٔ نقشهٔ آفلاین مدیریت ناوگان (بدون نیاز به Docker)\n"
            . "=====================================================================\n\n"
            . "فایل‌های دانلودشده را مستقیماً داخل همین پوشه (storage/fleet-offline) قرار دهید:\n"
            . "  1. maplibre-gl-6.20.0.tgz                (نمایشگر نقشه برداری MapLibre GL)\n"
            . "  2. noto-sans-arabic-5.3.0.tgz            (فونت فارسی برچسب نقشه)\n"
            . "  3. iran-*.osm.pbf                        (مثلاً iran-261205.osm.pbf یا iran-latest.osm.pbf)\n"
            . "  4. iran-latest.osm.pbf.md5               (فایل کنترلی MD5 نقشه — اختیاری ولی پیشنهادی)\n"
            . "  5. osm2pgsql-2.3.1-x64.zip               (فقط برای سرور ویندوز؛ ابزار ورود نقشه به PostGIS)\n\n"
            . "نکته: پوشهٔ geo-service همراه بستهٔ آپدیت سامانه نصب شده و به دانلود ZIP جداگانه یا Docker نیازی نیست.\n\n"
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
    $expected = @filesize($srcPath);
    $free = @disk_free_space($dir);
    if ($expected !== false && $expected > 0 && $free !== false && $free < ($expected + 8_388_608)) {
        throw new RuntimeException(
            'فضای خالی دیسک برای کپی «' . basename($srcPath) . '» کافی نیست (موردنیاز: '
            . fleet_offline_format_bytes((int) $expected) . ' — فضای خالی: '
            . fleet_offline_format_bytes((int) $free)
            . '). می‌توانید در بخش «تنظیمات اختیاری» تیک «انتقال فایل بزرگ .osm.pbf به‌جای کپی» را بزنید.'
        );
    }
    $tmp = $destPath . '.part.' . bin2hex(random_bytes(6));
    $copiedOk = false;
    $copiedBytes = 0;

    // 1) Prefer OS-native file copy (Win32 CopyFileEx on Windows — avoids PHP stream_copy_to_stream mmap limits on >200 MB files)
    if (@copy($srcPath, $tmp)) {
        clearstatcache(true, $tmp);
        $tmpSize = @filesize($tmp);
        if ($tmpSize !== false && ($expected === false || $tmpSize === $expected)) {
            $copiedOk = true;
            $copiedBytes = (int) $tmpSize;
        } else {
            @unlink($tmp);
        }
    }

    // 2) Fallback: strict 2 MB chunked streaming copy
    if (!$copiedOk) {
        $in = @fopen($srcPath, 'rb');
        if ($in === false) {
            throw new RuntimeException('بازکردن فایل مبدأ ناموفق بود: ' . basename($srcPath));
        }
        $out = @fopen($tmp, 'wb');
        if ($out === false) {
            fclose($in);
            throw new RuntimeException('ایجاد فایل موقت مقصد ناموفق بود: ' . basename($destPath));
        }
        $copiedBytes = 0;
        $writeErr = false;
        while (!feof($in)) {
            $buf = fread($in, 2_097_152);
            if ($buf === false) {
                $writeErr = true;
                break;
            }
            if ($buf === '') {
                continue;
            }
            $len = strlen($buf);
            $writtenTotal = 0;
            while ($writtenTotal < $len) {
                $w = @fwrite($out, $writtenTotal === 0 ? $buf : substr($buf, $writtenTotal));
                if ($w === false || $w === 0) {
                    $writeErr = true;
                    break 2;
                }
                $writtenTotal += $w;
            }
            $copiedBytes += $writtenTotal;
        }
        fflush($out);
        fclose($in);
        fclose($out);
        clearstatcache(true, $tmp);
        $tmpSize = @filesize($tmp);
        if ($writeErr || ($expected !== false && $tmpSize !== $expected)) {
            @unlink($tmp);
            $freeNow = @disk_free_space($dir);
            $detail = 'کپی‌شده: ' . fleet_offline_format_bytes($copiedBytes)
                . ($expected !== false ? ' از ' . fleet_offline_format_bytes((int) $expected) : '')
                . ($freeNow !== false ? ' · فضای خالی دیسک: ' . fleet_offline_format_bytes((int) $freeNow) : '');
            throw new RuntimeException(
                'کپی فایل ناقص انجام شد (' . $detail . '): ' . basename($srcPath)
                . ' — پیشنهاد: در «تنظیمات اختیاری» تیک «انتقال فایل بزرگ .osm.pbf به‌جای کپی» را بزنید.'
            );
        }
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

    // 3. Optional fallback ZIP if geo-service/ is missing on an older install
    $geoFilesInstalled = is_file($root . '/geo-service/public/index.php')
        && is_file($root . '/geo-service/sql/001-fleet-geo.sql')
        && is_file($root . '/geo-service/sql/002-import-osm-places.sql');
    $geoZip = null;
    if (!$geoFilesInstalled && class_exists('ZipArchive')) {
        foreach ($files as $f) {
            if (!str_ends_with($f['lower'], '.zip')) continue;
            if (str_starts_with($f['lower'], 'osm2pgsql')) continue;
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

    // 3b. Optional Windows portable osm2pgsql-*.zip staged by admin (extracted by setup-native-windows.ps1, never by PHP)
    $osm2pgsqlZip = $pickFirst(static fn(array $f): bool => str_starts_with($f['lower'], 'osm2pgsql') && str_ends_with($f['lower'], '.zip'));
    $osm2pgsqlExe = $dir . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'osm2pgsql' . DIRECTORY_SEPARATOR . 'osm2pgsql.exe';
    $osm2pgsqlInstalled = is_file($osm2pgsqlExe);

    // 4. Iran OSM PBF (e.g. iran-261205.osm.pbf or iran-latest.osm.pbf) + optional MD5 sidecar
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

    // 5. Optional pre-built clipped PBF
    $clippedPbf = $pickFirst(static fn(array $f): bool => str_ends_with($f['lower'], '.osm.pbf') && str_contains($f['lower'], 'tehran'));
    $clippedStaged = is_file($root . '/geo-service/data/tehran-alborz.osm.pbf') && filesize($root . '/geo-service/data/tehran-alborz.osm.pbf') > 0;

    // 6. Existing local override, geo-service native env & generated native host scripts
    $localCfgPath = $dir . DIRECTORY_SEPARATOR . 'fleet-geo.local.php';
    $localCfg = null;
    if (is_file($localCfgPath)) {
        $loaded = @include $localCfgPath;
        if (is_array($loaded)) $localCfg = $loaded;
    }
    $geoEnvPath = $root . DIRECTORY_SEPARATOR . 'geo-service' . DIRECTORY_SEPARATOR . '.env.local.php';
    $geoEnv = null;
    if (is_file($geoEnvPath)) {
        $loadedEnv = @include $geoEnvPath;
        if (is_array($loadedEnv)) $geoEnv = $loadedEnv;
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

    $genDir = $dir . DIRECTORY_SEPARATOR . 'generated';
    $pgHost = '127.0.0.1';
    $pgPort = '5432';
    $pgDb = 'fleet_geo';
    if (is_array($geoEnv) && isset($geoEnv['FLEET_GEO_PG_DSN'])) {
        $dsnStr = (string) $geoEnv['FLEET_GEO_PG_DSN'];
        if (preg_match('/host=([^;\s]+)/', $dsnStr, $m)) $pgHost = $m[1];
        if (preg_match('/port=([0-9]+)/', $dsnStr, $m)) $pgPort = $m[1];
        if (preg_match('/dbname=([^;\s]+)/', $dsnStr, $m)) $pgDb = $m[1];
    }
    return [
        'drop_dir' => $dir,
        'drop_dir_rel' => FLEET_OFFLINE_REL_DIR,
        'drop_dir_exists' => $dirExists,
        'drop_dir_writable' => $dirWritable,
        'found_count' => $foundCount,
        'is_windows' => PHP_OS_FAMILY === 'Windows',
        'zlib_ready' => function_exists('gzopen'),
        'zip_ready' => class_exists('ZipArchive'),
        'curl_ready' => function_exists('curl_init'),
        'pdo_pgsql_ready' => extension_loaded('pdo_pgsql'),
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
        'osm2pgsql' => [
            'found' => $osm2pgsqlZip !== null,
            'file' => $osm2pgsqlZip,
            'installed' => $osm2pgsqlInstalled,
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
        'pg' => [
            'host' => $pgHost,
            'port' => $pgPort,
            'db' => $pgDb,
            'user' => is_array($geoEnv) && !empty($geoEnv['FLEET_GEO_PG_USER']) ? (string) $geoEnv['FLEET_GEO_PG_USER'] : 'fleet_geo',
            'has_password' => is_array($geoEnv) && !empty($geoEnv['FLEET_GEO_PG_PASSWORD']),
        ],
        'local_config_exists' => $localCfg !== null,
        'local_config_enabled' => !empty($localCfg['enabled']),
        'local_config_base_url' => (string) ($localCfg['base_url'] ?? ''),
        'local_config_has_secret' => strlen((string) ($localCfg['hmac_secret'] ?? '')) >= 32,
        'geo_env_exists' => is_file($geoEnvPath),
        'local_ca_exists' => is_file($dir . DIRECTORY_SEPARATOR . 'certs' . DIRECTORY_SEPARATOR . 'fleet-geo.crt'),
        'scripts_generated' => is_file($genDir . DIRECTORY_SEPARATOR . 'setup-native-windows.ps1')
            && is_file($genDir . DIRECTORY_SEPARATOR . 'setup-native-linux.sh')
            && is_file($genDir . DIRECTORY_SEPARATOR . 'apache-fleet-geo-native.conf'),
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
        'timeout' => 25,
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
 * Sanitize PostgreSQL identifier / host inputs for generated native configs & SQL.
 */
function fleet_offline_clean_pg_ident(string $raw, string $fallback): string
{
    $v = trim($raw);
    if ($v === '' || preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,47}$/', $v) !== 1) {
        return $fallback;
    }
    return $v;
}

function fleet_offline_clean_pg_host(string $raw): string
{
    $v = trim($raw);
    if ($v === '' || preg_match('/^[a-zA-Z0-9._:-]{1,120}$/', $v) !== 1) {
        return '127.0.0.1';
    }
    return $v;
}

/**
 * Write `geo-service/.env.local.php` (chmod 0600) so `geo-service/public/index.php` works natively
 * on Apache / XAMPP / WAMP / Nginx / PHP-FPM with ZERO Docker and ZERO OS environment variables.
 *
 * @return array{host:string,port:int,db:string,user:string,password:string,data_version:string}
 */
function fleet_offline_write_geo_env_local(
    string $appRoot,
    string $dropDir,
    string $hmacSecret,
    array $pgOpts = []
): array {
    $geoDir = rtrim($appRoot, "/\\") . DIRECTORY_SEPARATOR . 'geo-service';
    $envPhpPath = $geoDir . DIRECTORY_SEPARATOR . '.env.local.php';
    $existing = [];
    if (is_file($envPhpPath)) {
        $loaded = @include $envPhpPath;
        if (is_array($loaded)) $existing = $loaded;
    }
    $legacyEnv = rtrim($dropDir, "/\\") . DIRECTORY_SEPARATOR . 'generated' . DIRECTORY_SEPARATOR . '.env.fleet';
    $legacyPass = '';
    if (is_file($legacyEnv)) {
        $txt = (string) @file_get_contents($legacyEnv);
        if (preg_match('/^FLEET_GEO_DB_PASSWORD=([A-Za-z0-9_\-]+)$/m', $txt, $m) === 1) {
            $legacyPass = $m[1];
        }
    }

    $curHost = '127.0.0.1';
    $curPort = 5432;
    $curDb = 'fleet_geo';
    if (!empty($existing['FLEET_GEO_PG_DSN'])) {
        $dsn = (string) $existing['FLEET_GEO_PG_DSN'];
        if (preg_match('/host=([^;\s]+)/', $dsn, $m)) $curHost = $m[1];
        if (preg_match('/port=([0-9]+)/', $dsn, $m)) $curPort = (int) $m[1];
        if (preg_match('/dbname=([^;\s]+)/', $dsn, $m)) $curDb = $m[1];
    }

    $host = fleet_offline_clean_pg_host((string) ($pgOpts['host'] ?? '') !== '' ? (string) $pgOpts['host'] : $curHost);
    $port = (int) (($pgOpts['port'] ?? '') !== '' ? $pgOpts['port'] : $curPort);
    $port = max(1, min(65535, $port));
    $db = fleet_offline_clean_pg_ident((string) ($pgOpts['db'] ?? ''), $curDb);
    $user = fleet_offline_clean_pg_ident((string) ($pgOpts['user'] ?? ''), (string) ($existing['FLEET_GEO_PG_USER'] ?? 'fleet_geo'));
    $rawPass = trim((string) ($pgOpts['password'] ?? ''));
    if ($rawPass !== '') {
        if (preg_match('/[\r\n\0\']/', $rawPass) === 1) {
            throw new RuntimeException('رمز عبور PostgreSQL نباید شامل کاراکتر خط جدید یا کوتیشن تکی باشد.');
        }
        $pass = $rawPass;
    } elseif (!empty($existing['FLEET_GEO_PG_PASSWORD'])) {
        $pass = (string) $existing['FLEET_GEO_PG_PASSWORD'];
    } elseif ($legacyPass !== '') {
        $pass = $legacyPass;
    } else {
        $pass = bin2hex(random_bytes(16));
    }

    $dataVersion = 'tehran-alborz-' . date('Ymd');
    $payload = [
        'FLEET_GEO_PG_DSN' => "pgsql:host={$host};port={$port};dbname={$db}",
        'FLEET_GEO_PG_USER' => $user,
        'FLEET_GEO_PG_PASSWORD' => $pass,
        'FLEET_GEO_HMAC_SECRET' => $hmacSecret,
        'FLEET_GEO_ROUTE_MODE' => 'auto',
        'FLEET_GEO_VALHALLA_URL' => '',
        'FLEET_GEO_DATA_VERSION' => $dataVersion,
        'FLEET_GEO_MAX_CLOCK_SKEW' => '60',
    ];
    if (is_dir($geoDir)) {
        $php = "<?php\n"
            . "declare(strict_types=1);\n"
            . "// Auto-generated by Fleet Offline Map Installer (native non-Docker mode).\n"
            . "// Denied from direct HTTP access by geo-service/.htaccess and placed outside geo-service/public.\n"
            . "if (PHP_SAPI !== 'cli' && !defined('FLEET_GEO_ENTRY') && !defined('APP_ROOT')) { http_response_code(404); exit; }\n"
            . "return " . var_export($payload, true) . ";\n";
        fleet_offline_atomic_write($envPhpPath, $php, 0600);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($envPhpPath, true);
        }
    }

    return [
        'host' => $host,
        'port' => $port,
        'db' => $db,
        'user' => $user,
        'password' => $pass,
        'data_version' => $dataVersion,
    ];
}

/**
 * Generate ready-to-run NATIVE (Zero-Docker) configuration & setup scripts inside
 * `storage/fleet-offline/generated/`:
 *   - `.env.fleet`
 *   - `apache-fleet-geo-native.conf` (loopback HTTPS vhost for XAMPP/WAMP/Apache)
 *   - `nginx-fleet-geo-native.conf`  (loopback HTTPS server block for Nginx + PHP-FPM)
 *   - `setup-native-windows.ps1`     (native PostgreSQL + PostGIS + osm2pgsql + OpenSSL on Windows)
 *   - `setup-native-linux.sh`        (native PostgreSQL + PostGIS + osm2pgsql + OpenSSL on Linux)
 *
 * @param array<string, mixed> $pgOpts
 */
function fleet_offline_generate_host_scripts(
    string $dropDir,
    string $hmacSecret,
    int $tlsPort = 8443,
    ?string $appRoot = null,
    array $pgOpts = []
): void {
    $root = rtrim($appRoot ?? dirname($dropDir, 2), "/\\");
    $genDir = rtrim($dropDir, "/\\") . DIRECTORY_SEPARATOR . 'generated';
    $certDir = rtrim($dropDir, "/\\") . DIRECTORY_SEPARATOR . 'certs';
    if (!is_dir($genDir)) @mkdir($genDir, 0750, true);
    if (!is_dir($certDir)) @mkdir($certDir, 0750, true);
    @file_put_contents($genDir . DIRECTORY_SEPARATOR . '.htaccess', fleet_offline_deny_htaccess());
    @file_put_contents($certDir . DIRECTORY_SEPARATOR . '.htaccess', fleet_offline_deny_htaccess());

    $pg = fleet_offline_write_geo_env_local($root, $dropDir, $hmacSecret, $pgOpts);
    $tlsPort = max(1024, min(65535, $tlsPort));

    $envContent = "# Auto-generated by Fleet Offline Map Installer (" . gmdate('Y-m-d') . ") — Native mode (no Docker)\n"
        . "FLEET_GEO_ENABLED=true\n"
        . "FLEET_GEO_ROUTE_MODE=auto\n"
        . "FLEET_GEO_TLS_PORT={$tlsPort}\n"
        . "FLEET_GEO_BASE_URL=https://127.0.0.1:{$tlsPort}\n"
        . "FLEET_GEO_HMAC_SECRET={$hmacSecret}\n"
        . "FLEET_GEO_DB_HOST={$pg['host']}\n"
        . "FLEET_GEO_DB_PORT={$pg['port']}\n"
        . "FLEET_GEO_DB={$pg['db']}\n"
        . "FLEET_GEO_DB_USER={$pg['user']}\n"
        . "FLEET_GEO_DB_PASSWORD={$pg['password']}\n"
        . "FLEET_GEO_DATA_VERSION={$pg['data_version']}\n";
    fleet_offline_atomic_write($genDir . DIRECTORY_SEPARATOR . '.env.fleet', $envContent, 0600);

    $docRootSlash = str_replace('\\', '/', $root . '/geo-service/public');
    $certSlash = str_replace('\\', '/', $certDir . '/fleet-geo.crt');
    $keySlash = str_replace('\\', '/', $certDir . '/fleet-geo.key');

    // Detect XAMPP/Apache root dynamically from APP_ROOT if hosted inside .../xampp/htdocs/...
    $xamppHint = 'C:/xampp';
    if (preg_match('#^([A-Za-z]:[/\\\\][^/\\\\]*xampp[^/\\\\]*)[/\\\\]htdocs#i', $root, $xm) === 1) {
        $xamppHint = str_replace('\\', '/', $xm[1]);
    }

    // Ready-to-include Apache VirtualHost (works on XAMPP, WAMP, Laragon, Apache24, Linux Apache — NO Docker!)
    $apacheConf = "# Fleet Offline Geo API — Native Apache HTTPS VirtualHost (NO Docker)\n"
        . "# 1. Make sure mod_ssl & mod_rewrite are enabled in Apache (httpd.conf).\n"
        . "# 2. Make sure extension=pdo_pgsql is enabled in php.ini.\n"
        . "#    (On Windows XAMPP/mod_php, also add: LoadFile \"{$xamppHint}/php/libpq.dll\" before php_module)\n"
        . "# 3. Include this file at the bottom of httpd.conf (or sites-enabled) and restart Apache.\n\n"
        . "Listen 127.0.0.1:{$tlsPort}\n"
        . "<VirtualHost 127.0.0.1:{$tlsPort}>\n"
        . "  ServerName fleet-geo.internal\n"
        . "  DocumentRoot \"{$docRootSlash}\"\n"
        . "  SSLEngine on\n"
        . "  SSLCertificateFile \"{$certSlash}\"\n"
        . "  SSLCertificateKeyFile \"{$keySlash}\"\n"
        . "  <Directory \"{$docRootSlash}\">\n"
        . "    AllowOverride All\n"
        . "    Options -Indexes\n"
        . "    Require local\n"
        . "  </Directory>\n"
        . "</VirtualHost>\n";
    fleet_offline_atomic_write($genDir . DIRECTORY_SEPARATOR . 'apache-fleet-geo-native.conf', $apacheConf, 0644);

    // Ready-to-include Nginx HTTPS server block (for Linux Nginx + PHP-FPM — NO Docker!)
    $nginxConf = "# Fleet Offline Geo API — Native Nginx HTTPS block (NO Docker)\n"
        . "server {\n"
        . "  listen 127.0.0.1:{$tlsPort} ssl;\n"
        . "  server_name fleet-geo.internal localhost;\n"
        . "  root \"{$docRootSlash}\";\n"
        . "  ssl_certificate \"{$certSlash}\";\n"
        . "  ssl_certificate_key \"{$keySlash}\";\n"
        . "  allow 127.0.0.1;\n"
        . "  deny all;\n"
        . "  location / {\n"
        . "    try_files \$uri /index.php\$is_args\$args;\n"
        . "  }\n"
        . "  location ~ \\.php\$ {\n"
        . "    include fastcgi_params;\n"
        . "    fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;\n"
        . "    fastcgi_pass unix:/run/php/php8.2-fpm.sock; # Adjust PHP-FPM socket/port if needed\n"
        . "  }\n"
        . "}\n";
    fleet_offline_atomic_write($genDir . DIRECTORY_SEPARATOR . 'nginx-fleet-geo-native.conf', $nginxConf, 0644);

    $pgHost = $pg['host'];
    $pgPort = $pg['port'];
    $pgDb = $pg['db'];
    $pgUser = $pg['user'];
    $pgPass = $pg['password'];

    // Native Linux / Debian / Ubuntu / RHEL setup script (ZERO Docker!)
    $sh = "#!/usr/bin/env bash\n"
        . "set -euo pipefail\n"
        . "# Fleet Offline Map — Native Linux Installer (NO Docker required)\n"
        . "# Usage: bash storage/fleet-offline/generated/setup-native-linux.sh [--with-routing] [--skip-routing] [--force-reimport] [--keep-all-iran]\n\n"
        . "WITH_ROUTING=0\n"
        . "SKIP_ROUTING=0\n"
        . "FORCE_REIMPORT=0\n"
        . "PRUNE_OUTSIDE=true\n"
        . "for arg in \"\$@\"; do\n"
        . "  case \"\$arg\" in\n"
        . "    --with-routing) WITH_ROUTING=1 ;;\n"
        . "    --skip-routing) SKIP_ROUTING=1 ;;\n"
        . "    --force-reimport) FORCE_REIMPORT=1 ;;\n"
        . "    --keep-all-iran) PRUNE_OUTSIDE=false ;;\n"
        . "  esac\n"
        . "done\n\n"
        . "SCRIPT_DIR=\"\$(cd -- \"\$(dirname -- \"\${BASH_SOURCE[0]}\")\" && pwd)\"\n"
        . "OFFLINE_DIR=\"\$(cd -- \"\$SCRIPT_DIR/..\" && pwd)\"\n"
        . "APP_ROOT=\"\$(cd -- \"\$OFFLINE_DIR/../..\" && pwd)\"\n"
        . "CERT_DIR=\"\$OFFLINE_DIR/certs\"\n"
        . "PBF_FILE=\"\$APP_ROOT/geo-service/data/iran-latest.osm.pbf\"\n"
        . "SHA_FILE=\"\$APP_ROOT/geo-service/data/iran-latest.osm.pbf.sha256\"\n"
        . "DB_HOST=\"{$pgHost}\"\n"
        . "DB_PORT=\"{$pgPort}\"\n"
        . "DB_NAME=\"{$pgDb}\"\n"
        . "DB_USER=\"{$pgUser}\"\n"
        . "DB_PASS=\$(grep -m1 '^FLEET_GEO_DB_PASSWORD=' \"\$SCRIPT_DIR/.env.fleet\" | cut -d= -f2-)\n\n"
        . "for bin in psql osm2pgsql openssl; do\n"
        . "  if ! command -v \"\$bin\" >/dev/null 2>&1; then\n"
        . "    echo \"خطا: ابزار \$bin نصب نیست.\" >&2\n"
        . "    echo \"در اوبونتو/دبیان: sudo apt install postgresql postgis postgresql-16-pgrouting osm2pgsql php-pgsql openssl\" >&2\n"
        . "    exit 2\n"
        . "  fi\n"
        . "done\n\n"
        . "[[ -s \"\$PBF_FILE\" ]] || {\n"
        . "  PBF_FALLBACK=\$(ls -1t \"\$OFFLINE_DIR\"/iran*.osm.pbf \"\$OFFLINE_DIR\"/*.osm.pbf 2>/dev/null | head -n1 || true)\n"
        . "  if [[ -n \"\$PBF_FALLBACK\" && -s \"\$PBF_FALLBACK\" ]]; then\n"
        . "    PBF_FILE=\"\$PBF_FALLBACK\"\n"
        . "    echo \"استفاده مستقیم از فایل نقشه در پوشهٔ drop: \$PBF_FILE\"\n"
        . "  else\n"
        . "    echo \"فایل نقشه یافت نشد: \$PBF_FILE — ابتدا در تنظیمات سامانه دکمهٔ نصب را بزنید.\" >&2; exit 3;\n"
        . "  fi\n"
        . "}\n\n"
        . "run_pg_admin() {\n"
        . "  if [[ -n \"\${PGUSER:-}\" ]]; then\n"
        . "    psql -v ON_ERROR_STOP=1 -h \"\$DB_HOST\" -p \"\$DB_PORT\" \"\$@\"\n"
        . "  elif command -v sudo >/dev/null 2>&1 && id postgres >/dev/null 2>&1; then\n"
        . "    sudo -u postgres psql -v ON_ERROR_STOP=1 -p \"\$DB_PORT\" \"\$@\"\n"
        . "  else\n"
        . "    psql -v ON_ERROR_STOP=1 -h \"\$DB_HOST\" -p \"\$DB_PORT\" -U postgres \"\$@\"\n"
        . "  fi\n"
        . "}\n\n"
        . "echo '==> 1) ایجاد کاربر و پایگاه‌داده PostgreSQL + افزونه‌های PostGIS...'\n"
        . "ROLE_EXISTS=\$(run_pg_admin -XAtqc \"SELECT 1 FROM pg_roles WHERE rolname = '\$DB_USER'\")\n"
        . "if [[ \"\$ROLE_EXISTS\" != '1' ]]; then\n"
        . "  run_pg_admin -c \"CREATE ROLE \\\"\$DB_USER\\\" LOGIN PASSWORD '\$DB_PASS';\"\n"
        . "else\n"
        . "  run_pg_admin -c \"ALTER ROLE \\\"\$DB_USER\\\" WITH LOGIN PASSWORD '\$DB_PASS';\"\n"
        . "fi\n"
        . "DB_EXISTS=\$(run_pg_admin -XAtqc \"SELECT 1 FROM pg_database WHERE datname = '\$DB_NAME'\")\n"
        . "if [[ \"\$DB_EXISTS\" != '1' ]]; then\n"
        . "  run_pg_admin -c \"CREATE DATABASE \\\"\$DB_NAME\\\" OWNER \\\"\$DB_USER\\\" ENCODING 'UTF8';\"\n"
        . "fi\n"
        . "run_pg_admin -d \"\$DB_NAME\" -f \"\$APP_ROOT/geo-service/sql/001-fleet-geo.sql\"\n"
        . "run_pg_admin -d \"\$DB_NAME\" -c \"ALTER SCHEMA public OWNER TO \\\"\$DB_USER\\\"; GRANT ALL ON ALL TABLES IN SCHEMA public TO \\\"\$DB_USER\\\";\"\n\n"
        . "echo '==> 2) ورود دادهٔ OSM به PostGIS با osm2pgsql (بدون Docker — فیلتر تهران و البرز)...'\n"
        . "HAS_OSM=\$(PGPASSWORD=\"\$DB_PASS\" psql -h \"\$DB_HOST\" -p \"\$DB_PORT\" -U \"\$DB_USER\" -d \"\$DB_NAME\" -XAtqc \"SELECT to_regclass('public.fleet_osm_line') IS NOT NULL\")\n"
        . "FLEX_LUA=\"\$APP_ROOT/geo-service/import/tehran-alborz.lua\"\n"
        . "if [[ \"\$HAS_OSM\" != 't' || \"\$FORCE_REIMPORT\" -eq 1 ]]; then\n"
        . "  if [[ \"\$PRUNE_OUTSIDE\" == 'true' && -f \"\$FLEX_LUA\" ]]; then\n"
        . "    PGPASSWORD=\"\$DB_PASS\" osm2pgsql --create --output=flex -S \"\$FLEX_LUA\" \\\n"
        . "      --host \"\$DB_HOST\" --port \"\$DB_PORT\" --username \"\$DB_USER\" --database \"\$DB_NAME\" \\\n"
        . "      --cache \"\${OSM2PGSQL_CACHE_MB:-1024}\" --number-processes \"\${OSM2PGSQL_PROCESSES:-2}\" \\\n"
        . "      \"\$PBF_FILE\"\n"
        . "  else\n"
        . "    PGPASSWORD=\"\$DB_PASS\" osm2pgsql --create --slim --drop --hstore-all --output=pgsql \\\n"
        . "      --prefix fleet_osm --host \"\$DB_HOST\" --port \"\$DB_PORT\" --username \"\$DB_USER\" --database \"\$DB_NAME\" \\\n"
        . "      --cache \"\${OSM2PGSQL_CACHE_MB:-1024}\" --number-processes \"\${OSM2PGSQL_PROCESSES:-2}\" \\\n"
        . "      \"\$PBF_FILE\"\n"
        . "  fi\n"
        . "else\n"
        . "  echo '  جداول fleet_osm_* از قبل موجودند (برای ورود مجدد از --force-reimport استفاده کنید).'\n"
        . "fi\n\n"
        . "echo '==> 3) استخراج خودکار مرز استان‌های تهران و البرز و ثبت پوشش...'\n"
        . "PBF_SHA=\$(awk '{print \$1}' \"\$SHA_FILE\" 2>/dev/null || sha256sum \"\$PBF_FILE\" | awk '{print \$1}')\n"
        . "PGPASSWORD=\"\$DB_PASS\" psql -v ON_ERROR_STOP=1 -h \"\$DB_HOST\" -p \"\$DB_PORT\" -U \"\$DB_USER\" -d \"\$DB_NAME\" \\\n"
        . "  -c \"SET fleet.pbf_sha256 = '\$PBF_SHA'; SET fleet.prune_outside = '\$PRUNE_OUTSIDE';\" \\\n"
        . "  -f \"\$APP_ROOT/geo-service/sql/003-derive-coverage-from-osm.sql\"\n\n"
        . "echo '==> 3b) ساخت ایندکس‌های مکانی جزئی (Partial GiST) برای سرعت بالای کاشی‌ها...'\n"
        . "if [[ -f \"\$APP_ROOT/geo-service/sql/005-map-tile-indexes.sql\" ]]; then\n"
        . "  PGPASSWORD=\"\$DB_PASS\" psql -v ON_ERROR_STOP=1 -h \"\$DB_HOST\" -p \"\$DB_PORT\" -U \"\$DB_USER\" -d \"\$DB_NAME\" \\\n"
        . "    -f \"\$APP_ROOT/geo-service/sql/005-map-tile-indexes.sql\"\n"
        . "fi\n"
        . "mkdir -p \"\$OFFLINE_DIR/tile-cache\"\n"
        . "date -u +v%Y%m%d%H%M%S > \"\$OFFLINE_DIR/tile-cache/.version\"\n\n"
        . "echo '==> 4) ساخت فهرست جست‌وجوی فارسی خیابان‌ها و مکان‌ها...'\n"
        . "PGPASSWORD=\"\$DB_PASS\" psql -v ON_ERROR_STOP=1 -h \"\$DB_HOST\" -p \"\$DB_PORT\" -U \"\$DB_USER\" -d \"\$DB_NAME\" \\\n"
        . "  -f \"\$APP_ROOT/geo-service/sql/002-import-osm-places.sql\"\n\n"
        . "PGR_BUILT=0\n"
        . "if [[ \"\$SKIP_ROUTING\" -eq 0 ]]; then\n"
        . "  PGR_AVAIL=\$(run_pg_admin -d \"\$DB_NAME\" -XAtqc \"SELECT 1 FROM pg_available_extensions WHERE name = 'pgrouting'\" || true)\n"
        . "  HAS_PGR_TBL=\$(PGPASSWORD=\"\$DB_PASS\" psql -h \"\$DB_HOST\" -p \"\$DB_PORT\" -U \"\$DB_USER\" -d \"\$DB_NAME\" -XAtqc \"SELECT to_regclass('public.fleet_geo_road_edges') IS NOT NULL AND EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema='public' AND table_name='fleet_geo_road_edges' AND column_name='cost_m')\" || true)\n"
        . "  if [[ \"\$PGR_AVAIL\" == '1' ]]; then\n"
        . "    if [[ \"\$HAS_PGR_TBL\" != 't' || \"\$FORCE_REIMPORT\" -eq 1 || \"\$WITH_ROUTING\" -eq 1 ]]; then\n"
        . "      echo '==> 4b) ساخت گراف مسیریابی خیابانی بومی (pgRouting — پیش‌فرض، فشرده و سریع)...'\n"
        . "      run_pg_admin -d \"\$DB_NAME\" -c 'CREATE EXTENSION IF NOT EXISTS pgrouting;'\n"
        . "      PGPASSWORD=\"\$DB_PASS\" psql -v ON_ERROR_STOP=1 -h \"\$DB_HOST\" -p \"\$DB_PORT\" -U \"\$DB_USER\" -d \"\$DB_NAME\" \\\n"
        . "        -f \"\$APP_ROOT/geo-service/sql/004-build-pgrouting-network.sql\"\n"
        . "    else\n"
        . "      echo '  گراف pgRouting از قبل آماده است (برای بازسازی از --with-routing استفاده کنید).'\n"
        . "    fi\n"
        . "    PGR_BUILT=1\n"
        . "  elif [[ \"\$WITH_ROUTING\" -eq 1 ]]; then\n"
        . "    echo 'خطا: افزونه pgrouting در PostgreSQL نصب نیست (sudo apt install postgresql-16-pgrouting).' >&2\n"
        . "    exit 4\n"
        . "  else\n"
        . "    echo 'هشدار: افزونه pgrouting نصب نیست؛ مسیریابی خیابانی همچنان به‌صورت خودکار با موتور داخلی PostGIS (osm_astar) کار می‌کند. برای سرعت بیشتر postgresql-16-pgrouting را نصب و اسکریپت را با --with-routing اجرا کنید.'\n"
        . "  fi\n"
        . "fi\n\n"
        . "echo '==> 5) صدور گواهی HTTPS محلی (127.0.0.1)...'\n"
        . "mkdir -p \"\$CERT_DIR\"\n"
        . "if [[ ! -s \"\$CERT_DIR/fleet-geo.crt\" || ! -s \"\$CERT_DIR/fleet-geo.key\" ]]; then\n"
        . "  openssl req -x509 -nodes -newkey rsa:2048 -days 1825 \\\n"
        . "    -keyout \"\$CERT_DIR/fleet-geo.key\" -out \"\$CERT_DIR/fleet-geo.crt\" \\\n"
        . "    -subj '/CN=fleet-geo.internal' \\\n"
        . "    -addext 'subjectAltName=IP:127.0.0.1,DNS:localhost,DNS:fleet-geo.internal'\n"
        . "  chmod 600 \"\$CERT_DIR/fleet-geo.key\"\n"
        . "  chmod 644 \"\$CERT_DIR/fleet-geo.crt\"\n"
        . "fi\n\n"
        . "echo ''\n"
        . "echo '✓ پایگاه‌داده نقشهٔ آفلاین تهران و البرز و گواهی HTTPS آماده شد (بدون Docker).'\n"
        . "echo 'گام آخر — فعال‌سازی VirtualHost روی وب‌سرور فعلی (یکی از دو روش):'\n"
        . "echo \"  Apache: فایل \$SCRIPT_DIR/apache-fleet-geo-native.conf را Include کرده و apache2/httpd را restart کنید.\"\n"
        . "echo \"  Nginx:  فایل \$SCRIPT_DIR/nginx-fleet-geo-native.conf را در sites-enabled قرار داده و nginx را reload کنید.\"\n"
        . "echo 'سپس در سامانه وارد «مدیریت ناوگان -> تنظیمات و اولویت» شوید و دکمهٔ «تست و فعال‌سازی اتصال سرویس نقشه» را بزنید.'\n"
        . "if [[ \"\$PGR_BUILT\" -eq 0 ]]; then\n"
        . "  echo 'نکته: مسیریابی خیابانی مجاز با موتور داخلی PostGIS فعال است؛ برای بالاترین سرعت در مسیرهای طولانی، pgrouting را نصب و با --with-routing اجرا کنید.'\n"
        . "fi\n";
    fleet_offline_atomic_write($genDir . DIRECTORY_SEPARATOR . 'setup-native-linux.sh', $sh, 0755);

    // Native Windows PowerShell setup script (ZERO Docker! Works with XAMPP / WAMP / Laragon / Apache24)
    $ps1 = "param(\n"
        . "  [string]\$PgSuperUser = 'postgres',\n"
        . "  [string]\$PgSuperPassword = '',\n"
        . "  [int]\$CacheMB = 1024,\n"
        . "  [string]\$TablespaceDir = '',\n"
        . "  [switch]\$Slim,\n"
        . "  [switch]\$IndexesOnly,\n"
        . "  [switch]\$WarmCache,\n"
        . "  [switch]\$WithRouting,\n"
        . "  [switch]\$SkipRouting,\n"
        . "  [switch]\$ConfigureApache,\n"
        . "  [switch]\$ForceReimport,\n"
        . "  [switch]\$KeepAllIran\n"
        . ")\n"
        . "\$ErrorActionPreference = 'Stop'\n"
        . "\$ScriptDir  = Split-Path -Parent \$MyInvocation.MyCommand.Path\n"
        . "\$OfflineDir = (Resolve-Path (Join-Path \$ScriptDir '..')).Path\n"
        . "\$AppRoot    = (Resolve-Path (Join-Path \$OfflineDir '..\\..')).Path\n"
        . "\$CertDir    = Join-Path \$OfflineDir 'certs'\n"
        . "\$ToolsDir   = Join-Path \$OfflineDir 'tools\\osm2pgsql'\n"
        . "\$EnvFile    = Join-Path \$ScriptDir '.env.fleet'\n"
        . "\$PbfFile    = Join-Path \$AppRoot 'geo-service\\data\\iran-latest.osm.pbf'\n"
        . "\$ShaFile    = Join-Path \$AppRoot 'geo-service\\data\\iran-latest.osm.pbf.sha256'\n"
        . "\$DbHost     = '{$pgHost}'\n"
        . "\$DbPort     = '{$pgPort}'\n"
        . "\$DbName     = '{$pgDb}'\n"
        . "\$DbUser     = '{$pgUser}'\n\n"
        . "# Detect XAMPP root automatically (e.g. D:\\xampp when running inside D:\\xampp\\htdocs\\ticket)\n"
        . "\$XamppRoot = \$null\n"
        . "if (\$AppRoot -match '^([A-Za-z]:\\\\[^\\\\]*xampp[^\\\\]*)\\\\htdocs') { \$XamppRoot = \$Matches[1] }\n"
        . "if (-not \$XamppRoot) {\n"
        . "  foreach (\$xc in @('C:\\xampp','D:\\xampp','E:\\xampp')) { if (Test-Path (Join-Path \$xc 'apache\\conf\\httpd.conf')) { \$XamppRoot = \$xc; break } }\n"
        . "}\n\n"
        . "# Read generated DB password from .env.fleet\n"
        . "\$DbPass = ''\n"
        . "if (Test-Path \$EnvFile) {\n"
        . "  foreach (\$line in Get-Content \$EnvFile) {\n"
        . "    if (\$line -match '^FLEET_GEO_DB_PASSWORD=(.+)\$') { \$DbPass = \$Matches[1].Trim(); break }\n"
        . "  }\n"
        . "}\n"
        . "if (-not \$DbPass) { throw 'FLEET_GEO_DB_PASSWORD not found in .env.fleet. Re-run installer from Fleet Settings.' }\n\n"
        . "# Accept PBF in geo-service\\data\\ OR directly in storage\\fleet-offline\\iran-*.osm.pbf (saves 230 MB disk!)\n"
        . "if (-not (Test-Path \$PbfFile) -or (Get-Item \$PbfFile).Length -le 0) {\n"
        . "  \$dropPbf = Get-ChildItem -Path \$OfflineDir -Filter 'iran*.osm.pbf' -File -ErrorAction SilentlyContinue | Sort-Object LastWriteTime -Descending | Select-Object -First 1\n"
        . "  if (-not \$dropPbf) {\n"
        . "    \$dropPbf = Get-ChildItem -Path \$OfflineDir -Filter '*.osm.pbf' -File -ErrorAction SilentlyContinue | Sort-Object LastWriteTime -Descending | Select-Object -First 1\n"
        . "  }\n"
        . "  if (\$dropPbf) {\n"
        . "    \$PbfFile = \$dropPbf.FullName\n"
        . "    Write-Host \"Using PBF directly from drop folder: \$PbfFile\" -ForegroundColor Cyan\n"
        . "  } else {\n"
        . "    throw \"Map file (.osm.pbf) not found in geo-service\\data\\ or storage\\fleet-offline\\.\"\n"
        . "  }\n"
        . "}\n\n"
        . "# 1) Locate psql.exe (PostgreSQL 15-19)\n"
        . "\$Psql = \$null\n"
        . "\$cmdPsql = Get-Command psql.exe -ErrorAction SilentlyContinue\n"
        . "if (\$cmdPsql) { \$Psql = \$cmdPsql.Source }\n"
        . "if (-not \$Psql) {\n"
        . "  foreach (\$drv in @('C:', 'D:', 'E:', 'F:')) {\n"
        . "    foreach (\$ver in @('16','17','18','19','15')) {\n"
        . "      \$cand = \"\$drv\\Program Files\\PostgreSQL\\\$ver\\bin\\psql.exe\"\n"
        . "      if (Test-Path \$cand) { \$Psql = \$cand; break }\n"
        . "    }\n"
        . "    if (\$Psql) { break }\n"
        . "  }\n"
        . "}\n"
        . "if (-not \$Psql) {\n"
        . "  Write-Error 'PostgreSQL (psql.exe) not found! Please install PostgreSQL 16 + PostGIS bundle first.'\n"
        . "  exit 2\n"
        . "}\n"
        . "Write-Host \"Using psql: \$Psql\" -ForegroundColor Cyan\n\n"
        . "# 2) Locate osm2pgsql.exe (or auto-extract storage\\fleet-offline\\osm2pgsql-*.zip)\n"
        . "\$Osm2Pgsql = \$null\n"
        . "\$cmdOsm = Get-Command osm2pgsql.exe -ErrorAction SilentlyContinue\n"
        . "if (\$cmdOsm) { \$Osm2Pgsql = \$cmdOsm.Source }\n"
        . "if (-not \$Osm2Pgsql) {\n"
        . "  \$existing = Get-ChildItem -Path \$ToolsDir -Filter 'osm2pgsql.exe' -Recurse -ErrorAction SilentlyContinue | Select-Object -First 1\n"
        . "  if (\$existing) { \$Osm2Pgsql = \$existing.FullName }\n"
        . "}\n"
        . "if (-not \$Osm2Pgsql) {\n"
        . "  \$osmZip = Get-ChildItem -Path \$OfflineDir -Filter 'osm2pgsql*.zip' -File -ErrorAction SilentlyContinue | Sort-Object LastWriteTime -Descending | Select-Object -First 1\n"
        . "  if (\$osmZip) {\n"
        . "    Write-Host \"Extracting \$(\$osmZip.Name) to \$ToolsDir ...\" -ForegroundColor Cyan\n"
        . "    New-Item -ItemType Directory -Force -Path \$ToolsDir | Out-Null\n"
        . "    Expand-Archive -Path \$osmZip.FullName -DestinationPath \$ToolsDir -Force\n"
        . "    \$found = Get-ChildItem -Path \$ToolsDir -Filter 'osm2pgsql.exe' -Recurse -ErrorAction SilentlyContinue | Select-Object -First 1\n"
        . "    if (\$found) { \$Osm2Pgsql = \$found.FullName }\n"
        . "  }\n"
        . "}\n"
        . "if (-not \$Osm2Pgsql -and (Test-Path 'C:\\osm2pgsql\\osm2pgsql.exe')) { \$Osm2Pgsql = 'C:\\osm2pgsql\\osm2pgsql.exe' }\n"
        . "if (-not \$Osm2Pgsql) {\n"
        . "  Write-Error 'osm2pgsql.exe not found! Download osm2pgsql-2.3.1-x64.zip and place it inside storage\\fleet-offline\\ then re-run this script.'\n"
        . "  exit 2\n"
        . "}\n"
        . "Write-Host \"Using osm2pgsql: \$Osm2Pgsql\" -ForegroundColor Cyan\n\n"
        . "# Prompt securely for postgres superuser password if not supplied\n"
        . "if (-not \$PgSuperPassword) {\n"
        . "  if (\$env:PGPASSWORD) { \$PgSuperPassword = \$env:PGPASSWORD }\n"
        . "  else {\n"
        . "    \$sec = Read-Host \"Enter PostgreSQL superuser (\$PgSuperUser) password\" -AsSecureString\n"
        . "    \$bstr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR(\$sec)\n"
        . "    try { \$PgSuperPassword = [Runtime.InteropServices.Marshal]::PtrToStringAuto(\$bstr) }\n"
        . "    finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR(\$bstr) }\n"
        . "  }\n"
        . "}\n\n"
        . "\$Utf8NoBom = New-Object System.Text.UTF8Encoding(\$false)\n"
        . "function Invoke-NativeChecked([string]\$Exe, [string[]]\$ExeArgs, [string]\$Label = 'command') {\n"
        . "  \$prevEap = \$ErrorActionPreference\n"
        . "  \$ErrorActionPreference = 'Continue'\n"
        . "  try {\n"
        . "    & \$Exe @ExeArgs\n"
        . "    \$code = \$LASTEXITCODE\n"
        . "  } finally {\n"
        . "    \$ErrorActionPreference = \$prevEap\n"
        . "  }\n"
        . "  if (\$code -ne 0) { throw \"\$Label failed with exit code \$code\" }\n"
        . "}\n\n"
        . "function Invoke-PsqlChecked([string[]]\$PsqlArgs) {\n"
        . "  Invoke-NativeChecked \$Psql \$PsqlArgs 'psql'\n"
        . "}\n\n"
        . "function Invoke-PsqlSql([string]\$User, [string]\$Database, [string]\$Sql) {\n"
        . "  \$tmpSql = Join-Path ([System.IO.Path]::GetTempPath()) ('fleet-geo-' + [guid]::NewGuid().ToString('N') + '.sql')\n"
        . "  [System.IO.File]::WriteAllText(\$tmpSql, \$Sql, \$Utf8NoBom)\n"
        . "  try {\n"
        . "    Invoke-PsqlChecked @('-v','ON_ERROR_STOP=1','-h',\$DbHost,'-p',\$DbPort,'-U',\$User,'-d',\$Database,'-f',\$tmpSql)\n"
        . "  } finally {\n"
        . "    Remove-Item -Path \$tmpSql -Force -ErrorAction SilentlyContinue\n"
        . "  }\n"
        . "}\n\n"
        . "function Invoke-PsqlScalar([string]\$User, [string]\$Database, [string]\$Sql, [string]\$FailMsg = '') {\n"
        . "  \$prevEap = \$ErrorActionPreference\n"
        . "  \$ErrorActionPreference = 'Continue'\n"
        . "  try {\n"
        . "    \$out = & \$Psql -h \$DbHost -p \$DbPort -U \$User -d \$Database -XAtqc \$Sql\n"
        . "    \$code = \$LASTEXITCODE\n"
        . "  } finally {\n"
        . "    \$ErrorActionPreference = \$prevEap\n"
        . "  }\n"
        . "  if (\$code -ne 0) {\n"
        . "    if (\$FailMsg) { throw \$FailMsg }\n"
        . "    throw \"psql query failed with exit code \$code\"\n"
        . "  }\n"
        . "  return ((\$out | Out-String).Trim())\n"
        . "}\n\n"
        . "\$dbPassSql = \$DbPass.Replace(\"'\", \"''\")\n"
        . "\$oldPgPass = \$env:PGPASSWORD\n"
        . "\$oldPgEnc  = \$env:PGCLIENTENCODING\n"
        . "try {\n"
        . "  # Force UTF-8 client encoding so Persian literals in 001/002/003 SQL files never corrupt under Windows ANSI codepages\n"
        . "  \$env:PGCLIENTENCODING = 'UTF8'\n"
        . "  Write-Host '==> 1) Creating PostgreSQL role/database & PostGIS extensions...' -ForegroundColor Yellow\n"
        . "  \$env:PGPASSWORD = \$PgSuperPassword\n"
        . "  \$roleExists = Invoke-PsqlScalar \$PgSuperUser 'postgres' \"SELECT 1 FROM pg_roles WHERE rolname = '\$DbUser'\" 'Cannot connect to PostgreSQL as superuser. Check service status and password.'\n"
        . "  if (\$roleExists -ne '1') {\n"
        . "    Invoke-PsqlSql \$PgSuperUser 'postgres' \"CREATE ROLE `\"\$DbUser`\" LOGIN PASSWORD '\$dbPassSql';`n\"\n"
        . "  } else {\n"
        . "    Invoke-PsqlSql \$PgSuperUser 'postgres' \"ALTER ROLE `\"\$DbUser`\" WITH LOGIN PASSWORD '\$dbPassSql';`n\"\n"
        . "  }\n"
        . "  \$dbExists = Invoke-PsqlScalar \$PgSuperUser 'postgres' \"SELECT 1 FROM pg_database WHERE datname = '\$DbName'\"\n"
        . "  if (\$dbExists -ne '1') {\n"
        . "    if (\$TablespaceDir) {\n"
        . "      New-Item -ItemType Directory -Force -Path \$TablespaceDir | Out-Null\n"
        . "      \$tsPathSql = ((Resolve-Path \$TablespaceDir).Path -replace '\\\\','/').Replace(\"'\", \"''\")\n"
        . "      \$tsExists = Invoke-PsqlScalar \$PgSuperUser 'postgres' \"SELECT 1 FROM pg_tablespace WHERE spcname = 'fleet_geo_ts'\"\n"
        . "      if (\$tsExists -ne '1') {\n"
        . "        Write-Host \"  Creating PostgreSQL tablespace fleet_geo_ts at \$TablespaceDir ...\" -ForegroundColor Cyan\n"
        . "        try {\n"
        . "          Invoke-PsqlSql \$PgSuperUser 'postgres' \"CREATE TABLESPACE fleet_geo_ts OWNER `\"\$DbUser`\" LOCATION '\$tsPathSql';`n\"\n"
        . "        } catch {\n"
        . "          Write-Warning \"Could not create tablespace at \$TablespaceDir. Grant NETWORK SERVICE write access: icacls `\"\$TablespaceDir`\" /grant `\"NT AUTHORITY\\NETWORK SERVICE:(OI)(CI)F`\"\"\n"
        . "          throw\n"
        . "        }\n"
        . "      }\n"
        . "      Invoke-PsqlSql \$PgSuperUser 'postgres' \"CREATE DATABASE `\"\$DbName`\" OWNER `\"\$DbUser`\" ENCODING 'UTF8' TABLESPACE fleet_geo_ts;`n\"\n"
        . "      Invoke-PsqlSql \$PgSuperUser 'postgres' \"ALTER DATABASE `\"\$DbName`\" SET default_tablespace = 'fleet_geo_ts';`nALTER DATABASE `\"\$DbName`\" SET temp_tablespaces = 'fleet_geo_ts';`n\"\n"
        . "    } else {\n"
        . "      Invoke-PsqlSql \$PgSuperUser 'postgres' \"CREATE DATABASE `\"\$DbName`\" OWNER `\"\$DbUser`\" ENCODING 'UTF8';`n\"\n"
        . "    }\n"
        . "  } elseif (\$TablespaceDir) {\n"
        . "    New-Item -ItemType Directory -Force -Path \$TablespaceDir | Out-Null\n"
        . "    \$tsPathSql = ((Resolve-Path \$TablespaceDir).Path -replace '\\\\','/').Replace(\"'\", \"''\")\n"
        . "    \$tsExists = Invoke-PsqlScalar \$PgSuperUser 'postgres' \"SELECT 1 FROM pg_tablespace WHERE spcname = 'fleet_geo_ts'\"\n"
        . "    if (\$tsExists -ne '1') {\n"
        . "      Write-Host \"  Creating PostgreSQL tablespace fleet_geo_ts at \$TablespaceDir ...\" -ForegroundColor Cyan\n"
        . "      Invoke-PsqlSql \$PgSuperUser 'postgres' \"CREATE TABLESPACE fleet_geo_ts OWNER `\"\$DbUser`\" LOCATION '\$tsPathSql';`n\"\n"
        . "    }\n"
        . "    Invoke-PsqlSql \$PgSuperUser 'postgres' \"GRANT CREATE ON TABLESPACE fleet_geo_ts TO `\"\$DbUser`\";`nALTER DATABASE `\"\$DbName`\" SET default_tablespace = 'fleet_geo_ts';`nALTER DATABASE `\"\$DbName`\" SET temp_tablespaces = 'fleet_geo_ts';`n\"\n"
        . "  }\n"
        . "  Invoke-PsqlChecked @('-v','ON_ERROR_STOP=1','-h',\$DbHost,'-p',\$DbPort,'-U',\$PgSuperUser,'-d',\$DbName,'-f',(Join-Path \$AppRoot 'geo-service\\sql\\001-fleet-geo.sql'))\n"
        . "  \$ownerSql = \"ALTER SCHEMA public OWNER TO `\"\$DbUser`\";`n\"\n"
        . "  \$ownerSql += \"ALTER TABLE IF EXISTS fleet_geo_places OWNER TO `\"\$DbUser`\";`n\"\n"
        . "  \$ownerSql += \"ALTER TABLE IF EXISTS fleet_geo_coverage OWNER TO `\"\$DbUser`\";`n\"\n"
        . "  \$ownerSql += \"ALTER TABLE IF EXISTS fleet_geo_nonces OWNER TO `\"\$DbUser`\";`n\"\n"
        . "  \$ownerSql += \"ALTER TABLE IF EXISTS fleet_geo_rate_limits OWNER TO `\"\$DbUser`\";`n\"\n"
        . "  \$ownerSql += \"GRANT ALL ON ALL TABLES IN SCHEMA public TO `\"\$DbUser`\";`n\"\n"
        . "  \$ownerSql += \"GRANT ALL ON ALL SEQUENCES IN SCHEMA public TO `\"\$DbUser`\";`n\"\n"
        . "  Invoke-PsqlSql \$PgSuperUser \$DbName \$ownerSql\n\n"
        . "  \$env:PGPASSWORD = \$DbPass\n"
        . "  \$FlexLua = Join-Path \$AppRoot 'geo-service\\import\\tehran-alborz.lua'\n"
        . "  \$IdxSql  = Join-Path \$AppRoot 'geo-service\\sql\\005-map-tile-indexes.sql'\n"
        . "  \$TileCacheDir = Join-Path \$OfflineDir 'tile-cache'\n"
        . "  \$pgrBuilt = \$false\n\n"
        . "  if (\$IndexesOnly) {\n"
        . "    Write-Host '==> IndexesOnly: Skipping osm2pgsql import and refreshing partial GiST indexes...' -ForegroundColor Yellow\n"
        . "    if (Test-Path \$IdxSql) {\n"
        . "      Invoke-PsqlChecked @('-v','ON_ERROR_STOP=1','-h',\$DbHost,'-p',\$DbPort,'-U',\$DbUser,'-d',\$DbName,'-f',\$IdxSql)\n"
        . "    }\n"
        . "  } else {\n"
        . "    Write-Host '==> 2) Importing Tehran & Alborz OSM data into PostGIS (low-disk Flex Lua, NO Docker)...' -ForegroundColor Yellow\n"
        . "    \$hasOsm = Invoke-PsqlScalar \$DbUser \$DbName \"SELECT to_regclass('public.fleet_osm_line') IS NOT NULL\"\n"
        . "    if (\$hasOsm -ne 't' -or \$ForceReimport) {\n"
        . "      # Auto-pick RAM middle (zero temp middle tables on disk!) when host has >= 5.5 GB RAM\n"
        . "      \$useSlim = [bool]\$Slim\n"
        . "      \$totalRamGB = 0.0\n"
        . "      try {\n"
        . "        \$osInfo = Get-CimInstance -ClassName Win32_OperatingSystem -ErrorAction SilentlyContinue\n"
        . "        if (\$osInfo -and \$osInfo.TotalVisibleMemorySize) {\n"
        . "          \$totalRamGB = [math]::Round((\$osInfo.TotalVisibleMemorySize / 1048576.0), 1)\n"
        . "        }\n"
        . "      } catch {}\n"
        . "      if ((-not \$Slim) -and \$totalRamGB -gt 0 -and \$totalRamGB -lt 5.5) {\n"
        . "        \$useSlim = \$true\n"
        . "      }\n"
        . "      # Pre-flight disk free-space check on target PostgreSQL drive\n"
        . "      \$checkPath = 'C:\\'\n"
        . "      if (\$TablespaceDir) {\n"
        . "        \$checkPath = \$TablespaceDir\n"
        . "      } else {\n"
        . "        try {\n"
        . "          \$env:PGPASSWORD = \$PgSuperPassword\n"
        . "          \$checkPath = Invoke-PsqlScalar \$PgSuperUser 'postgres' 'SHOW data_directory'\n"
        . "        } catch { \$checkPath = 'C:\\' }\n"
        . "        \$env:PGPASSWORD = \$DbPass\n"
        . "      }\n"
        . "      \$modeLabel = if (\$useSlim) { 'slim-drop' } else { 'ram-low-disk' }\n"
        . "      if (\$checkPath -match '^([A-Za-z]):') {\n"
        . "        \$drvLetter = \$Matches[1].ToUpper()\n"
        . "        \$drv = Get-PSDrive -Name \$drvLetter -ErrorAction SilentlyContinue\n"
        . "        if (\$drv -and (\$null -ne \$drv.Free)) {\n"
        . "          \$freeGB = [math]::Round((\$drv.Free / 1GB), 2)\n"
        . "          \$needGB = if (\$KeepAllIran) { 7.5 } elseif (\$useSlim) { 3.0 } else { 1.2 }\n"
        . "          Write-Host \"  Target drive \${drvLetter}: free = \${freeGB} GB (RAM = \${totalRamGB} GB, mode = \$modeLabel)\" -ForegroundColor Cyan\n"
        . "          if (\$freeGB -lt \$needGB) {\n"
        . "            Write-Warning \"Drive \${drvLetter}: only has \${freeGB} GB free (recommended >= \${needGB} GB). You can pass -TablespaceDir 'D:\\pg-fleet-data' to store map tables on another drive.\"\n"
        . "          }\n"
        . "        }\n"
        . "      }\n"
        . "      if ((-not \$KeepAllIran) -and (Test-Path \$FlexLua)) {\n"
        . "        \$osmArgs = @('--create','--output=flex','-S',\$FlexLua,'-H',\$DbHost,'-P',\$DbPort,'-U',\$DbUser,'-d',\$DbName)\n"
        . "        if (\$useSlim) {\n"
        . "          \$osmArgs += @('--slim','--drop','-C',\"\$CacheMB\")\n"
        . "        }\n"
        . "        \$osmArgs += \$PbfFile\n"
        . "        Write-Host '  Using Flex profile tehran-alborz.lua (drops non-Tehran/Alborz data & private shop clutter).' -ForegroundColor Cyan\n"
        . "        Invoke-NativeChecked \$Osm2Pgsql \$osmArgs 'osm2pgsql'\n"
        . "      } else {\n"
        . "        \$osmArgs = @('--create','--slim','--drop','--hstore-all','--output=pgsql','--prefix','fleet_osm','-H',\$DbHost,'-P',\$DbPort,'-U',\$DbUser,'-d',\$DbName,'-C',\"\$CacheMB\")\n"
        . "        \$osmBinDir = Split-Path -Parent \$Osm2Pgsql\n"
        . "        \$styleCand = Join-Path \$osmBinDir 'default.style'\n"
        . "        if (-not (Test-Path \$styleCand)) {\n"
        . "          \$shareStyle = Join-Path (Split-Path -Parent \$osmBinDir) 'share\\osm2pgsql\\default.style'\n"
        . "          if (Test-Path \$shareStyle) { \$styleCand = \$shareStyle }\n"
        . "        }\n"
        . "        if (-not (Test-Path \$styleCand) -and (Test-Path \$ToolsDir)) {\n"
        . "          \$sf = Get-ChildItem -Path \$ToolsDir -Filter 'default.style' -Recurse -ErrorAction SilentlyContinue | Select-Object -First 1\n"
        . "          if (\$sf) { \$styleCand = \$sf.FullName }\n"
        . "        }\n"
        . "        if (Test-Path \$styleCand) { \$osmArgs += @('-S', \$styleCand) }\n"
        . "        \$osmArgs += \$PbfFile\n"
        . "        Invoke-NativeChecked \$Osm2Pgsql \$osmArgs 'osm2pgsql'\n"
        . "      }\n"
        . "    } else {\n"
        . "      Write-Host '  fleet_osm_* tables already exist (pass -ForceReimport to reload with low-disk Flex profile).' -ForegroundColor DarkGray\n"
        . "    }\n\n"
        . "    Write-Host '==> 3) Deriving Tehran & Alborz province coverage polygon in PostGIS...' -ForegroundColor Yellow\n"
        . "    \$pbfSha = if (Test-Path \$ShaFile) { ((Get-Content \$ShaFile -Raw).Trim() -split '\\s+')[0] } else { (Get-FileHash \$PbfFile -Algorithm SHA256).Hash.ToLower() }\n"
        . "    \$pruneFlag = if (\$KeepAllIran) { 'false' } else { 'true' }\n"
        . "    Invoke-PsqlChecked @('-v','ON_ERROR_STOP=1','-h',\$DbHost,'-p',\$DbPort,'-U',\$DbUser,'-d',\$DbName,'-c',\"SET fleet.pbf_sha256 = '\$pbfSha';\",'-c',\"SET fleet.prune_outside = '\$pruneFlag';\",'-f',(Join-Path \$AppRoot 'geo-service\\sql\\003-derive-coverage-from-osm.sql'))\n\n"
        . "    Write-Host '==> 3b) Creating partial GiST indexes for fast MVT tile serving...' -ForegroundColor Yellow\n"
        . "    if (Test-Path \$IdxSql) {\n"
        . "      Invoke-PsqlChecked @('-v','ON_ERROR_STOP=1','-h',\$DbHost,'-p',\$DbPort,'-U',\$DbUser,'-d',\$DbName,'-f',\$IdxSql)\n"
        . "    }\n\n"
        . "    Write-Host '==> 4) Indexing Persian streets, landmarks & curated public POIs...' -ForegroundColor Yellow\n"
        . "    Invoke-PsqlChecked @('-v','ON_ERROR_STOP=1','-h',\$DbHost,'-p',\$DbPort,'-U',\$DbUser,'-d',\$DbName,'-f',(Join-Path \$AppRoot 'geo-service\\sql\\002-import-osm-places.sql'))\n\n"
        . "    \$pgrBuilt = \$false\n"
        . "    if (-not \$SkipRouting) {\n"
        . "      \$env:PGPASSWORD = \$PgSuperPassword\n"
        . "      \$pgrAvail = Invoke-PsqlScalar \$PgSuperUser \$DbName \"SELECT 1 FROM pg_available_extensions WHERE name = 'pgrouting'\"\n"
        . "      \$env:PGPASSWORD = \$DbPass\n"
        . "      if (\$pgrAvail -eq '1') {\n"
        . "        \$hasPgrTbl = Invoke-PsqlScalar \$DbUser \$DbName \"SELECT to_regclass('public.fleet_geo_road_edges') IS NOT NULL AND EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema='public' AND table_name='fleet_geo_road_edges' AND column_name='cost_m')\"\n"
        . "        if (\$hasPgrTbl -ne 't' -or \$ForceReimport -or \$WithRouting) {\n"
        . "          Write-Host '==> 4b) Building contracted native pgRouting street graph (default, fast)...' -ForegroundColor Yellow\n"
        . "          \$env:PGPASSWORD = \$PgSuperPassword\n"
        . "          Invoke-PsqlSql \$PgSuperUser \$DbName \"CREATE EXTENSION IF NOT EXISTS pgrouting;`n\"\n"
        . "          \$env:PGPASSWORD = \$DbPass\n"
        . "          Invoke-PsqlChecked @('-v','ON_ERROR_STOP=1','-h',\$DbHost,'-p',\$DbPort,'-U',\$DbUser,'-d',\$DbName,'-f',(Join-Path \$AppRoot 'geo-service\\sql\\004-build-pgrouting-network.sql'))\n"
        . "        } else {\n"
        . "          Write-Host '  pgRouting street graph already built (pass -WithRouting to rebuild).' -ForegroundColor DarkGray\n"
        . "        }\n"
        . "        \$pgrBuilt = \$true\n"
        . "      } elseif (\$WithRouting) {\n"
        . "        throw 'pgrouting extension is not installed in PostgreSQL! Install the PostGIS Bundle (includes pgRouting) and re-run.'\n"
        . "      } else {\n"
        . "        Write-Warning 'pgrouting extension is not installed yet. Legal street routing will still work automatically via built-in PostGIS OSM A*. Install PostGIS Bundle + re-run with -WithRouting for maximum speed.'\n"
        . "      }\n"
        . "    }\n"
        . "  }\n\n"
        . "  # Invalidate any previously cached gzipped vector tiles so fresh styles/data load immediately\n"
        . "  New-Item -ItemType Directory -Force -Path \$TileCacheDir | Out-Null\n"
        . "  \$cacheVer = 'v' + (Get-Date).ToUniversalTime().ToString('yyyyMMddHHmmss')\n"
        . "  [System.IO.File]::WriteAllText((Join-Path \$TileCacheDir '.version'), \$cacheVer + \"`n\", \$Utf8NoBom)\n"
        . "  Write-Host \"  Tile cache version bumped to \$cacheVer\" -ForegroundColor DarkGray\n"
        . "} finally {\n"
        . "  \$env:PGPASSWORD = \$oldPgPass\n"
        . "  \$env:PGCLIENTENCODING = \$oldPgEnc\n"
        . "}\n\n"
        . "Write-Host '==> 5) Checking/creating local self-signed HTTPS cert (127.0.0.1)...' -ForegroundColor Yellow\n"
        . "New-Item -ItemType Directory -Force -Path \$CertDir | Out-Null\n"
        . "\$Crt = Join-Path \$CertDir 'fleet-geo.crt'\n"
        . "\$Key = Join-Path \$CertDir 'fleet-geo.key'\n"
        . "if (-not (Test-Path \$Crt) -or -not (Test-Path \$Key)) {\n"
        . "  \$OpenSsl = \$null\n"
        . "  if (\$XamppRoot) {\n"
        . "    \$xSsl = Join-Path \$XamppRoot 'apache\\bin\\openssl.exe'\n"
        . "    if (Test-Path \$xSsl) { \$OpenSsl = \$xSsl }\n"
        . "  }\n"
        . "  if (-not \$OpenSsl) {\n"
        . "    \$cmdSsl = Get-Command openssl.exe -ErrorAction SilentlyContinue\n"
        . "    if (\$cmdSsl) { \$OpenSsl = \$cmdSsl.Source }\n"
        . "  }\n"
        . "  \$sslCandidates = @(\n"
        . "    'C:\\xampp\\apache\\bin\\openssl.exe',\n"
        . "    'D:\\xampp\\apache\\bin\\openssl.exe',\n"
        . "    'E:\\xampp\\apache\\bin\\openssl.exe',\n"
        . "    'C:\\Apache24\\bin\\openssl.exe',\n"
        . "    'C:\\Program Files\\Git\\usr\\bin\\openssl.exe',\n"
        . "    'C:\\Program Files\\OpenSSL-Win64\\bin\\openssl.exe'\n"
        . "  )\n"
        . "  if (-not \$OpenSsl) {\n"
        . "    foreach (\$c in \$sslCandidates) { if (Test-Path \$c) { \$OpenSsl = \$c; break } }\n"
        . "  }\n"
        . "  if (-not \$OpenSsl) {\n"
        . "    \$dyn = Get-ChildItem -Path 'C:\\wamp64\\bin\\apache','C:\\laragon\\bin\\apache' -Filter 'openssl.exe' -Recurse -ErrorAction SilentlyContinue | Select-Object -First 1\n"
        . "    if (\$dyn) { \$OpenSsl = \$dyn.FullName }\n"
        . "  }\n"
        . "  if (-not \$OpenSsl) { throw 'openssl.exe not found (check XAMPP/Apache/Git installation).' }\n"
        . "  # Use standalone SAN config file so OpenSSL 1.0, 1.1 AND 3.x all work cleanly\n"
        . "  \$sanCnf = Join-Path \$CertDir 'openssl-san.tmp.cnf'\n"
        . "  @\"\n"
        . "[req]\n"
        . "distinguished_name = dn\n"
        . "x509_extensions = v3_req\n"
        . "prompt = no\n"
        . "[dn]\n"
        . "CN = fleet-geo.internal\n"
        . "[v3_req]\n"
        . "basicConstraints = CA:FALSE\n"
        . "keyUsage = digitalSignature, keyEncipherment\n"
        . "extendedKeyUsage = serverAuth\n"
        . "subjectAltName = @alt_names\n"
        . "[alt_names]\n"
        . "IP.1 = 127.0.0.1\n"
        . "DNS.1 = localhost\n"
        . "DNS.2 = fleet-geo.internal\n"
        . "\"@ | Set-Content -Path \$sanCnf -Encoding ASCII\n"
        . "  try {\n"
        . "    Invoke-NativeChecked \$OpenSsl @('req','-x509','-nodes','-newkey','rsa:2048','-days','1825','-keyout',\$Key,'-out',\$Crt,'-config',\$sanCnf) 'openssl'\n"
        . "    if (-not (Test-Path \$Crt)) { throw 'openssl failed to generate certificate.' }\n"
        . "  } finally {\n"
        . "    Remove-Item -Path \$sanCnf -Force -ErrorAction SilentlyContinue\n"
        . "  }\n"
        . "}\n\n"
        . "\$ApacheConf = (Join-Path \$ScriptDir 'apache-fleet-geo-native.conf') -replace '\\\\','/'\n"
        . "\$XamppSlash = if (\$XamppRoot) { \$XamppRoot -replace '\\\\','/' } else { '{$xamppHint}' }\n"
        . "if (\$ConfigureApache -and \$XamppRoot) {\n"
        . "  Write-Host \"==> 6) Auto-configuring XAMPP at \$XamppRoot (with .bak backups)...\" -ForegroundColor Yellow\n"
        . "  \$stamp = Get-Date -Format 'yyyyMMdd-HHmmss'\n"
        . "  \$phpIni = Join-Path \$XamppRoot 'php\\php.ini'\n"
        . "  \$httpdConf = Join-Path \$XamppRoot 'apache\\conf\\httpd.conf'\n"
        . "  if (Test-Path \$phpIni) {\n"
        . "    Copy-Item \$phpIni \"\$phpIni.bak.\$stamp\" -Force\n"
        . "    \$iniTxt = [System.IO.File]::ReadAllText(\$phpIni, \$Utf8NoBom)\n"
        . "    if (\$iniTxt -match '(?m)^\\s*;\\s*extension\\s*=\\s*(?:php_)?pdo_pgsql(?:\\.dll)?\\b') {\n"
        . "      \$iniTxt = \$iniTxt -replace '(?m)^\\s*;\\s*(extension\\s*=\\s*(?:php_)?pdo_pgsql(?:\\.dll)?\\b)', '\$1'\n"
        . "    } elseif (\$iniTxt -notmatch '(?m)^\\s*extension\\s*=\\s*(?:php_)?pdo_pgsql(?:\\.dll)?\\b') {\n"
        . "      \$iniTxt += \"`r`nextension=pdo_pgsql`r`n\"\n"
        . "    }\n"
        . "    [System.IO.File]::WriteAllText(\$phpIni, \$iniTxt, \$Utf8NoBom)\n"
        . "    Write-Host '  Enabled extension=pdo_pgsql in php.ini' -ForegroundColor Green\n"
        . "  }\n"
        . "  if (Test-Path \$httpdConf) {\n"
        . "    Copy-Item \$httpdConf \"\$httpdConf.bak.\$stamp\" -Force\n"
        . "    \$hcTxt = [System.IO.File]::ReadAllText(\$httpdConf, \$Utf8NoBom)\n"
        . "    \$hcTxt = \$hcTxt -replace '(?m)^\\s*#\\s*(LoadModule\\s+ssl_module\\b)', '\$1'\n"
        . "    \$hcTxt = \$hcTxt -replace '(?m)^\\s*#\\s*(LoadModule\\s+rewrite_module\\b)', '\$1'\n"
        . "    \$libpqLine = \"LoadFile `\"\$XamppSlash/php/libpq.dll`\"\"\n"
        . "    \$xamppExtra = Join-Path \$XamppRoot 'apache\\conf\\extra\\httpd-xampp.conf'\n"
        . "    \$extraHasLibpq = (Test-Path \$xamppExtra) -and ([System.IO.File]::ReadAllText(\$xamppExtra, \$Utf8NoBom) -match '(?m)^\\s*LoadFile\\s+.*libpq\\.dll')\n"
        . "    if ((Test-Path (Join-Path \$XamppRoot 'php\\libpq.dll')) -and (-not \$extraHasLibpq) -and (\$hcTxt -notmatch '(?m)^\\s*LoadFile\\s+.*libpq\\.dll')) {\n"
        . "      if (\$hcTxt -match '(?m)^\\s*Include\\s+.*httpd-xampp\\.conf') {\n"
        . "        \$hcTxt = \$hcTxt -replace '(?m)(^\\s*Include\\s+.*httpd-xampp\\.conf)', (\"# Required for pdo_pgsql in XAMPP Apache`r`n\" + \$libpqLine + \"`r`n\" + '\$1')\n"
        . "      } elseif (\$hcTxt -match '(?m)^\\s*LoadModule\\s+php') {\n"
        . "        \$hcTxt = \$hcTxt -replace '(?m)(^\\s*LoadModule\\s+php)', (\"# Required for pdo_pgsql in XAMPP Apache`r`n\" + \$libpqLine + \"`r`n\" + '\$1')\n"
        . "      } else {\n"
        . "        \$hcTxt = \"# Required for pdo_pgsql in XAMPP Apache`r`n\$libpqLine`r`n\" + \$hcTxt\n"
        . "      }\n"
        . "    }\n"
        . "    \$incLine = \"Include `\"\$ApacheConf`\"\"\n"
        . "    if (\$hcTxt -notmatch [regex]::Escape(\$ApacheConf)) {\n"
        . "      \$hcTxt += \"`r`n# Fleet Offline Geo API (loopback HTTPS only)`r`n\$incLine`r`n\"\n"
        . "    }\n"
        . "    [System.IO.File]::WriteAllText(\$httpdConf, \$hcTxt, \$Utf8NoBom)\n"
        . "    Write-Host '  Updated httpd.conf (mod_ssl, mod_rewrite, libpq.dll, Include vhost)' -ForegroundColor Green\n"
        . "    \$httpdExe = Join-Path \$XamppRoot 'apache\\bin\\httpd.exe'\n"
        . "    if (Test-Path \$httpdExe) {\n"
        . "      \$prevEap = \$ErrorActionPreference\n"
        . "      \$ErrorActionPreference = 'Continue'\n"
        . "      try { & \$httpdExe -t; \$htCode = \$LASTEXITCODE } finally { \$ErrorActionPreference = \$prevEap }\n"
        . "      if (\$htCode -ne 0) { Write-Warning \"httpd.exe -t reported an issue; backup saved at \$httpdConf.bak.\$stamp\" }\n"
        . "    }\n"
        . "  }\n"
        . "}\n\n"
        . "if (\$WarmCache) {\n"
        . "  \$warmScript = Join-Path \$AppRoot 'geo-service\\import\\warm-tile-cache.php'\n"
        . "  \$phpExe = if (\$XamppRoot -and (Test-Path (Join-Path \$XamppRoot 'php\\php.exe'))) { Join-Path \$XamppRoot 'php\\php.exe' } else { (Get-Command php.exe -ErrorAction SilentlyContinue).Source }\n"
        . "  if (\$phpExe -and (Test-Path \$warmScript)) {\n"
        . "    Write-Host '==> 7) Pre-warming Tehran & Karaj vector tile cache (z8..z12)...' -ForegroundColor Yellow\n"
        . "    \$prevEap = \$ErrorActionPreference\n"
        . "    \$ErrorActionPreference = 'Continue'\n"
        . "    try { & \$phpExe \$warmScript --min-z=8 --max-z=12 } finally { \$ErrorActionPreference = \$prevEap }\n"
        . "  } else {\n"
        . "    Write-Warning 'Skipping -WarmCache: php.exe or warm-tile-cache.php not found. You can run it after Apache restarts.'\n"
        . "  }\n"
        . "}\n\n"
        . "Write-Host ''\n"
        . "Write-Host '====================================================================' -ForegroundColor Green\n"
        . "Write-Host 'SUCCESS! Offline Tehran & Alborz map DB & cert are ready (NO Docker).' -ForegroundColor Green\n"
        . "if (\$ConfigureApache -and \$XamppRoot) {\n"
        . "  Write-Host 'Now RESTART Apache from XAMPP Control Panel, then open Fleet -> Settings and click:' -ForegroundColor Cyan\n"
        . "} else {\n"
        . "  Write-Host 'Final step on your existing Apache (or re-run with -ConfigureApache for XAMPP):' -ForegroundColor Cyan\n"
        . "  Write-Host '  1) In php.ini enable:     extension=pdo_pgsql'\n"
        . "  Write-Host \"     (XAMPP mod_php, in httpd.conf add: LoadFile `\"\$XamppSlash/php/libpq.dll`\")\"\n"
        . "  Write-Host \"  2) In httpd.conf add:     Include `\"\$ApacheConf`\"\"\n"
        . "  Write-Host '  3) Restart Apache, then open Fleet -> Settings and click:'\n"
        . "}\n"
        . "Write-Host '     [Test & Enable Geo Service Connection]'\n"
        . "if ((-not \$IndexesOnly) -and (-not \$pgrBuilt)) {\n"
        . "  Write-Host 'Note: Built-in PostGIS legal street routing (osm_astar) is active; re-run with -WithRouting after installing pgRouting for faster long-distance queries.' -ForegroundColor DarkGray\n"
        . "}\n"
        . "Write-Host '====================================================================' -ForegroundColor Green\n";
    // Keep setup-native-windows.ps1 pure ASCII with CRLF line endings so Windows PowerShell 5.1
    // parses it cleanly under EVERY Windows system ANSI codepage (cp1252, cp1256, cp437, etc.).
    $ps1Crlf = str_replace("\n", "\r\n", str_replace("\r\n", "\n", $ps1));
    fleet_offline_atomic_write($genDir . DIRECTORY_SEPARATOR . 'setup-native-windows.ps1', $ps1Crlf, 0644);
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
    $skipPbfMd5 = !empty($input['skip_pbf_md5']);
    $forceEnable = !empty($input['force_enable_geo']);
    $wantGeoConfig = !isset($input['configure_geo']) || !empty($input['configure_geo']);
    $rawUrl = trim((string) ($input['geo_base_url'] ?? ''));
    $rawSecret = trim((string) ($input['geo_hmac_secret'] ?? ''));
    $pgOpts = [
        'host' => (string) ($input['pg_host'] ?? ''),
        'port' => (string) ($input['pg_port'] ?? ''),
        'db' => (string) ($input['pg_db'] ?? ''),
        'user' => (string) ($input['pg_user'] ?? ''),
        'password' => (string) ($input['pg_password'] ?? ''),
    ];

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

    // ── Step 3: geo-service/ core (bundled inside 1.64.0 update ZIP; optional ZIP fallback) ──
    try {
        if ($scan['geo_bundle']['installed']) {
            $addStep('geo_bundle', 'هستهٔ سرویس نقشه (geo-service)', 'ok', 'پوشهٔ geo-service/ همراه بستهٔ به‌روزرسانی روی سرور نصب و آماده است.');
        } elseif ($scan['geo_bundle']['found'] && is_array($scan['geo_bundle']['file'])) {
            $zPath = (string) $scan['geo_bundle']['file']['path'];
            $zName = (string) $scan['geo_bundle']['file']['name'];
            $extractedCount = fleet_offline_extract_geo_zip($zPath, $root);
            $addStep('geo_bundle', 'هستهٔ سرویس نقشه (geo-service)', 'ok', "{$extractedCount} فایل ایمن از «{$zName}» استخراج شد.");
        } else {
            $addStep('geo_bundle', 'هستهٔ سرویس نقشه (geo-service)', 'warn', 'پوشهٔ geo-service/ یافت نشد؛ لطفاً جدیدترین بستهٔ آپدیت ۱.۶۴.۰ را نصب کنید.');
        }
    } catch (Throwable $e) {
        $addStep('geo_bundle', 'هستهٔ سرویس نقشه (geo-service)', 'error', $e->getMessage());
    }

    // ── Step 4: Iran OSM PBF (+ optional MD5 verification) & clipped PBF ──────
    $geoDataDir = $root . '/geo-service/data';
    try {
        if ($scan['iran_pbf']['found'] && is_array($scan['iran_pbf']['file'])) {
            $pbfPath = (string) $scan['iran_pbf']['file']['path'];
            $pbfName = (string) $scan['iran_pbf']['file']['name'];
            $pbfSize = (int) $scan['iran_pbf']['file']['size'];
            $md5Note = 'بدون فایل .md5 کنترلی.';
            if ($skipPbfMd5) {
                $md5Note = 'بررسی MD5 به درخواست شما رد شد.';
            } elseif (is_array($scan['iran_pbf']['md5_file'])) {
                $md5Raw = trim((string) @file_get_contents((string) $scan['iran_pbf']['md5_file']['path']));
                if (preg_match('/^([a-f0-9]{32})(?:\s+\*?(.+))?$/i', $md5Raw, $m) !== 1) {
                    throw new RuntimeException('فرمت فایل کنترلی MD5 نامعتبر است: ' . $scan['iran_pbf']['md5_file']['name']);
                }
                $expectedMd5 = strtolower($m[1]);
                $md5TargetName = trim((string) ($m[2] ?? ''));
                $actualMd5 = strtolower((string) hash_file('md5', $pbfPath));
                if (!hash_equals($expectedMd5, $actualMd5)) {
                    $dateHint = ($md5TargetName !== '' && strcasecmp($md5TargetName, $pbfName) !== 0 && !str_contains(strtolower($md5TargetName), 'latest'))
                        ? " (فایل .md5 متعلق به «{$md5TargetName}» است ولی فایل شما «{$pbfName}» — در صورت اطمینان از سالم‌بودن فایل می‌توانید گزینهٔ ردکردن MD5 را در تنظیمات پیشرفته فعال کنید)"
                        : '';
                    throw new RuntimeException("فایل «{$pbfName}» با MD5 داخل «{$scan['iran_pbf']['md5_file']['name']}» مطابقت ندارد! موردانتظار: {$expectedMd5} — واقعی: {$actualMd5}{$dateHint}");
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
            $addStep('iran_pbf', 'دادهٔ نقشهٔ ایران (OpenStreetMap PBF)', 'info', 'فایل iran-*.osm.pbf (مثلاً iran-261205.osm.pbf) در پوشه یافت نشد.');
        }

        if ($scan['clipped_pbf']['found'] && is_array($scan['clipped_pbf']['file'])) {
            if (!is_dir($geoDataDir)) @mkdir($geoDataDir, 0750, true);
            @file_put_contents($geoDataDir . '/.htaccess', fleet_offline_deny_htaccess());
            fleet_offline_stream_copy((string) $scan['clipped_pbf']['file']['path'], $geoDataDir . '/tehran-alborz.osm.pbf', $movePbf);
            $addStep('clipped_pbf', 'برش نقشهٔ تهران و البرز', 'ok', 'در geo-service/data/tehran-alborz.osm.pbf قرار گرفت.');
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
            fleet_offline_generate_host_scripts($dir, $secret, $port, $root, $pgOpts);

            $caRel = is_file($dir . DIRECTORY_SEPARATOR . 'certs' . DIRECTORY_SEPARATOR . 'fleet-geo.crt')
                ? 'storage/fleet-offline/certs/fleet-geo.crt'
                : '';

            if ($cfgEnabled) {
                $geoActivated = true;
                $addStep('geo_config', 'پیکربندی بومی و اسکریپت‌های راه‌اندازی', 'ok', 'سرویس نقشه از طریق config.php فعال است؛ فایل geo-service/.env.local.php و اسکریپت‌های بومی (بدون Docker) نیز به‌روز شدند.');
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
                    $addStep('geo_config', 'اتصال و فعال‌سازی سرویس نقشه (geo-service)', 'warn', "طبق انتخاب شما روی {$baseUrl} فعال شد، اما هنوز پاسخی از سرویس دریافت نشد (" . (string) ($probe['error'] ?? 'خاموش') . '). اسکریپت‌های بومی در storage/fleet-offline/generated/ ساخته شدند.');
                } else {
                    fleet_offline_write_local_config($dir, false, $baseUrl, $secret, $caRel);
                    if (function_exists('fleet_geo_local_config')) {
                        fleet_geo_local_config(true);
                    }
                    $osmHint = $scan['osm2pgsql']['found'] ? ' فایل osm2pgsql نیز در پوشه شناسایی شد و هنگام اجرای اسکریپت ویندوز به‌صورت خودکار استخراج می‌شود.' : '';
                    $addStep(
                        'geo_config',
                        'پیکربندی بومی بدون Docker (PostgreSQL + PostGIS + Apache/Nginx)',
                        'warn',
                        "کلید امن HMAC، فایل geo-service/.env.local.php، تنظیم آمادهٔ Apache/Nginx و اسکریپت‌های بومی setup-native-windows.ps1 و setup-native-linux.sh در storage/fleet-offline/generated/ ساخته شدند.{$osmHint} چون سرویس نقشه روی {$baseUrl} هنوز فعال نشده، اتصال فعلاً خاموش نگه داشته شد تا سرعت سامانه افت نکند؛ پس از اجرای یک‌بارهٔ اسکریپت و restart وب‌سرور، دکمهٔ «تست و فعال‌سازی اتصال سرویس نقشه» را بزنید."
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
        'message' => "سرویس نقشه روی {$baseUrl} پاسخ نداد (" . (string) ($h['error'] ?? $h['status']) . '). اتصال غیرفعال ماند؛ مطمئن شوید اسکریپت setup-native-windows.ps1 (در ویندوز) یا setup-native-linux.sh (در لینوکس) اجرا شده و Apache راه‌اندازی مجدد شده است.',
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
