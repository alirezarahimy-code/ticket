<?php
declare(strict_types=1);

/**
 * فهرست رسمی سیستم‌های قابل انتخاب و تشخیص خودکار نام کامپیوتر کلاینت در «ثبت درخواست».
 *
 * چرایی معماری:
 * ۱) این ماژول کاملاً مستقل از صفحات مدیریتی «شناسنامه‌های فنی» کار می‌کند تا همهٔ
 *    کاربران مجاز به ثبت درخواست بتوانند نام سیستم را از فهرست رسمی (Active Directory + جدول assets)
 *    ببینند، جست‌وجو کنند و انتخاب نمایند، بدون آن‌که دسترسی مشاهده/ویرایش جزئیات سخت‌افزاری باز شود.
 * ۲) هیچ دستور DDL (مانند CREATE/ALTER/DROP) در این مسیر اجرا نمی‌شود تا قرارداد Zero-DDL
 *    مرکز درخواست‌ها (T04) در همهٔ درخواست‌های وب حفظ بماند.
 */

if (!function_exists('asset_display_name')) {
    require_once dirname(__DIR__, 3) . '/asset-names.php';
}

/** تبدیل ارقام فارسی و عربی به لاتین برای یکسان‌سازی جست‌وجوی نام سیستم و شماره اموال. */
function request_center_ascii_digits(string $value): string
{
    return strtr($value, [
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
    ]);
}

/**
 * آیا رکورد جدول assets یک سیستم واقعی و قابل انتخاب در فرم ثبت درخواست IT است؟
 * رکوردهای اسقاطی/خارج‌شده و رکوردهای موقت بدون نام واقعی (مثل CLIENT-192-168-...) حذف می‌شوند.
 */
function request_center_asset_is_selectable(array $row): bool
{
    $lifecycle = strtolower(trim((string) ($row['lifecycle_status'] ?? 'in_stock')));
    if (in_array($lifecycle, ['retired', 'disposed'], true)) {
        return false;
    }
    return asset_display_name((string) ($row['hostname'] ?? '')) !== '';
}

/** ساخت رشتهٔ کمکی جست‌وجو (نام سیستم، نام کامل دامنه، کد اموال، پلاک و سریال) برای کومبوباکس. */
function request_center_asset_search_tokens(array $row): string
{
    $hostname = trim((string) ($row['hostname'] ?? ''));
    $display = asset_display_name($hostname);
    $tag = trim((string) ($row['asset_tag'] ?? ''));
    if (asset_is_auto_domain_tag($tag) || stripos($tag, 'CLIENT-') === 0) {
        $tag = '';
    }
    $parts = array_filter([
        $display,
        $hostname,
        $tag,
        trim((string) ($row['asset_number'] ?? '')),
        trim((string) ($row['plaque_number'] ?? '')),
        trim((string) ($row['serial_number'] ?? '')),
    ], static fn (string $item): bool => $item !== '');

    $joined = implode(' ', array_unique($parts));
    $normalized = request_center_ascii_digits($joined);
    return function_exists('mb_strtolower') ? mb_strtolower($normalized, 'UTF-8') : strtolower($normalized);
}

/** کلید کوتاه نام کامپیوتر (بخش اول قبل از نقطهٔ دامنه) برای تطبیق دقیق NetBIOS با FQDN. */
function request_center_short_host_key(string $hostname): string
{
    $display = asset_display_name($hostname);
    if ($display === '') {
        return '';
    }
    $short = explode('.', $display)[0] ?? $display;
    return asset_identity_key($short);
}

/**
 * همگام‌سازی سبک و بدون DDL فهرست کامپیوترهای Active Directory در جدول assets.
 * با کش ۱۵ دقیقه‌ای روی دیسک اجرا می‌شود تا بار اضافی به Domain Controller تحمیل نشود.
 */
function request_center_sync_ad_computers_if_stale(bool $force = false, int $ttlSeconds = 900): array
{
    if (!function_exists('ldap_cfg') || !function_exists('ldap_connect')) {
        return ['synced' => false, 'reason' => 'ldap_unavailable', 'added' => 0, 'updated' => 0];
    }
    $enabled = (bool) ldap_cfg('enabled', false);
    $host = trim((string) ldap_cfg('host', ''));
    $baseDn = trim((string) ldap_cfg('base_dn', ''));
    if (!$enabled || $host === '' || $baseDn === '') {
        return ['synced' => false, 'reason' => 'ldap_disabled', 'added' => 0, 'updated' => 0];
    }

    $cacheDir = defined('APP_ROOT') ? APP_ROOT . '/storage' : dirname(__DIR__, 3) . '/storage';
    $cacheFile = $cacheDir . '/rc_ad_computers_sync.json';
    $now = time();
    $cache = [];
    if (is_file($cacheFile)) {
        $decoded = json_decode((string) @file_get_contents($cacheFile), true);
        if (is_array($decoded)) {
            $cache = $decoded;
        }
    }

    if (!$force) {
        $lastSync = (int) ($cache['last_sync_at'] ?? 0);
        if ($lastSync > 0 && ($now - $lastSync) < max(60, $ttlSeconds)) {
            return [
                'synced' => false,
                'reason' => 'cache_fresh',
                'added' => (int) ($cache['added'] ?? 0),
                'updated' => (int) ($cache['updated'] ?? 0),
            ];
        }
        $lastAttempt = (int) ($cache['last_attempt_at'] ?? 0);
        if ($lastAttempt > 0 && ($now - $lastAttempt) < 120) {
            return ['synced' => false, 'reason' => 'recent_attempt', 'added' => 0, 'updated' => 0];
        }
    }

    if (is_dir($cacheDir) && is_writable($cacheDir)) {
        $cache['last_attempt_at'] = $now;
        @file_put_contents($cacheFile, json_encode($cache, JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    $connection = null;
    try {
        $ssl = (bool) ldap_cfg('ssl', false);
        $port = (int) ldap_cfg('port', $ssl ? 636 : 389);
        $connection = str_starts_with($host, 'ldap://') || str_starts_with($host, 'ldaps://')
            ? @ldap_connect($host)
            : @ldap_connect(($ssl ? 'ldaps://' : 'ldap://') . $host, $port);
        if (!$connection) {
            return ['synced' => false, 'reason' => 'connect_failed', 'added' => 0, 'updated' => 0];
        }
        @ldap_set_option($connection, LDAP_OPT_PROTOCOL_VERSION, 3);
        @ldap_set_option($connection, LDAP_OPT_REFERRALS, 0);
        if (defined('LDAP_OPT_NETWORK_TIMEOUT')) {
            @ldap_set_option($connection, LDAP_OPT_NETWORK_TIMEOUT, 3);
        }
        if (defined('LDAP_OPT_TIMELIMIT')) {
            @ldap_set_option($connection, LDAP_OPT_TIMELIMIT, 4);
        }
        if ((bool) ldap_cfg('use_tls', false) && function_exists('ldap_start_tls')) {
            if (!@ldap_start_tls($connection)) {
                @ldap_unbind($connection);
                return ['synced' => false, 'reason' => 'tls_failed', 'added' => 0, 'updated' => 0];
            }
        }
        $bindDn = trim((string) ldap_cfg('bind_dn', ''));
        $bindPassword = (string) ldap_cfg('bind_password', '');
        $bound = $bindDn !== '' ? @ldap_bind($connection, $bindDn, $bindPassword) : @ldap_bind($connection);
        if (!$bound) {
            @ldap_unbind($connection);
            return ['synced' => false, 'reason' => 'bind_failed', 'added' => 0, 'updated' => 0];
        }

        $extraFilter = trim((string) ldap_cfg('computer_filter', ''));
        $filter = $extraFilter !== ''
            ? '(&(objectCategory=computer)(objectClass=computer)' . $extraFilter . ')'
            : '(&(objectCategory=computer)(objectClass=computer))';
        $attributes = ['dnshostname', 'name', 'cn', 'useraccountcontrol'];

        $adHosts = [];
        $cookie = '';
        do {
            if (function_exists('ldap_control_paged_result')) {
                @ldap_control_paged_result($connection, 500, false, $cookie);
            }
            $search = @ldap_search($connection, $baseDn, $filter, $attributes);
            if (!$search) {
                break;
            }
            $entries = @ldap_get_entries($connection, $search);
            $count = is_array($entries) ? (int) ($entries['count'] ?? 0) : 0;
            for ($i = 0; $i < $count; $i++) {
                $entry = $entries[$i] ?? [];
                $uac = (int) ($entry['useraccountcontrol'][0] ?? 0);
                if (($uac & 2) === 2) {
                    continue; // کامپیوتر غیرفعال در Active Directory
                }
                $rawHost = trim((string) ($entry['dnshostname'][0] ?? ''));
                if ($rawHost === '') {
                    $rawHost = trim((string) ($entry['name'][0] ?? ($entry['cn'][0] ?? '')));
                }
                $rawHost = rtrim($rawHost, '$');
                $display = asset_display_name($rawHost);
                if ($display === '') {
                    continue;
                }
                $adHosts[] = $rawHost;
                if (count($adHosts) >= 2500) {
                    break 2;
                }
            }
            if (function_exists('ldap_control_paged_result_response')) {
                $estimated = 0;
                @ldap_control_paged_result_response($connection, $search, $cookie, $estimated);
            } else {
                $cookie = '';
            }
        } while ($cookie !== '');

        @ldap_unbind($connection);
        $connection = null;

        if ($adHosts === []) {
            $cache = ['last_sync_at' => $now, 'last_attempt_at' => $now, 'added' => 0, 'updated' => 0];
            if (is_dir($cacheDir) && is_writable($cacheDir)) {
                @file_put_contents($cacheFile, json_encode($cache, JSON_UNESCAPED_UNICODE), LOCK_EX);
            }
            return ['synced' => true, 'reason' => 'empty_ad', 'added' => 0, 'updated' => 0];
        }

        // پیش‌بارگذاری یکجای کلیدهای فعلی جدول assets برای جلوگیری از N+1 کوئری
        $byKey = [];
        $byShort = [];
        $byTag = [];
        $existingRows = db()->query('SELECT id, asset_tag, hostname, hostname_key FROM assets')->fetchAll();
        foreach ($existingRows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $tagUpper = strtoupper(trim((string) ($row['asset_tag'] ?? '')));
            if ($tagUpper !== '') {
                $byTag[$tagUpper] = $row;
            }
            $hKey = trim((string) ($row['hostname_key'] ?? ''));
            if ($hKey === '') {
                $hKey = asset_identity_key((string) ($row['hostname'] ?? ''));
            }
            if ($hKey !== '') {
                $byKey[$hKey] = $row;
            }
            $sKey = request_center_short_host_key((string) ($row['hostname'] ?? ''));
            if ($sKey !== '' && !isset($byShort[$sKey])) {
                $byShort[$sKey] = $row;
            }
        }

        $added = 0;
        $updated = 0;
        $hasHostnameKeyCol = db_column_present('assets', 'hostname_key');
        $updateSql = $hasHostnameKeyCol
            ? 'UPDATE assets SET hostname = ?, hostname_key = ?, updated_at = NOW() WHERE id = ?'
            : 'UPDATE assets SET hostname = ?, updated_at = NOW() WHERE id = ?';
        $updateStmt = db()->prepare($updateSql);

        foreach ($adHosts as $rawHost) {
            $fullKey = asset_identity_key($rawHost);
            $shortKey = request_center_short_host_key($rawHost);
            if ($fullKey === '') {
                continue;
            }
            $shortLabel = strtoupper(explode('.', asset_display_name($rawHost))[0] ?? '');
            $tag = substr('DOMAIN-' . (string) preg_replace('/[^A-Za-z0-9_-]/', '-', $shortLabel), 0, 90);
            $tagUpper = strtoupper($tag);

            $existing = $byKey[$fullKey] ?? ($shortKey !== '' ? ($byShort[$shortKey] ?? null) : null) ?? ($byTag[$tagUpper] ?? null);
            if (is_array($existing)) {
                $existingId = (int) $existing['id'];
                $existingDisplay = asset_display_name((string) ($existing['hostname'] ?? ''));
                $existingKey = trim((string) ($existing['hostname_key'] ?? ''));
                if ($existingDisplay === '' || ($hasHostnameKeyCol && $existingKey !== $fullKey)) {
                    $params = $hasHostnameKeyCol ? [$rawHost, $fullKey, $existingId] : [$rawHost, $existingId];
                    $updateStmt->execute($params);
                    $updated++;
                }
                $byKey[$fullKey] = ['id' => $existingId, 'asset_tag' => $existing['asset_tag'], 'hostname' => $rawHost, 'hostname_key' => $fullKey];
                if ($shortKey !== '') {
                    $byShort[$shortKey] = $byKey[$fullKey];
                }
                continue;
            }

            $inserted = false;
            foreach (['domain', 'manual'] as $sourceVal) {
                try {
                    if ($hasHostnameKeyCol) {
                        $ins = db()->prepare('INSERT INTO assets (asset_tag, hostname, hostname_key, computer_type, source) VALUES (?, ?, ?, \'\', ?)');
                        $ins->execute([$tag, $rawHost, $fullKey, $sourceVal]);
                    } else {
                        $ins = db()->prepare('INSERT INTO assets (asset_tag, hostname, computer_type, source) VALUES (?, ?, \'\', ?)');
                        $ins->execute([$tag, $rawHost, $sourceVal]);
                    }
                    $inserted = true;
                    break;
                } catch (Throwable) {
                    // اگر ستون source روی نصب قدیمی مقدار domain را نپذیرفت، بدون اجرای DDL با manual ذخیره می‌کنیم.
                }
            }
            if ($inserted) {
                $newId = (int) db()->lastInsertId();
                $newRow = ['id' => $newId, 'asset_tag' => $tag, 'hostname' => $rawHost, 'hostname_key' => $fullKey];
                $byKey[$fullKey] = $newRow;
                if ($shortKey !== '') {
                    $byShort[$shortKey] = $newRow;
                }
                $byTag[$tagUpper] = $newRow;
                $added++;
            }
        }

        $cache = ['last_sync_at' => $now, 'last_attempt_at' => $now, 'added' => $added, 'updated' => $updated];
        if (is_dir($cacheDir) && is_writable($cacheDir)) {
            @file_put_contents($cacheFile, json_encode($cache, JSON_UNESCAPED_UNICODE), LOCK_EX);
        }
        return ['synced' => true, 'reason' => 'ok', 'added' => $added, 'updated' => $updated];
    } catch (Throwable) {
        if ($connection) {
            @ldap_unbind($connection);
        }
        return ['synced' => false, 'reason' => 'exception', 'added' => 0, 'updated' => 0];
    }
}

/** امتیاز غنای اطلاعات رکورد برای انتخاب بهترین نماینده در صورت وجود دو رکورد هم‌نام. */
function request_center_asset_row_quality(array $row): int
{
    $score = 0;
    if ((int) ($row['owner_user_id'] ?? 0) > 0) {
        $score += 8;
    }
    if (trim((string) ($row['ip_address'] ?? '')) !== '') {
        $score += 4;
    }
    if (trim((string) ($row['domain_username'] ?? '')) !== '') {
        $score += 4;
    }
    if (trim((string) ($row['asset_number'] ?? '')) !== '' || trim((string) ($row['plaque_number'] ?? '')) !== '') {
        $score += 2;
    }
    $tag = trim((string) ($row['asset_tag'] ?? ''));
    if ($tag !== '' && !asset_is_auto_domain_tag($tag) && stripos($tag, 'CLIENT-') !== 0) {
        $score += 1;
    }
    return $score;
}

/**
 * واکشی فهرست کامل سیستم‌های رسمی و قابل انتخاب برای فرم ثبت درخواست IT.
 * این فهرست فقط اطلاعات هویت انتخابی سیستم را برمی‌گرداند و برای همهٔ کاربران مجاز به ثبت درخواست باز است.
 */
function request_center_selectable_assets(int $includeAssetId = 0): array
{
    $cols = ['id', 'asset_tag', 'hostname'];
    foreach (['hostname_key', 'asset_number', 'plaque_number', 'serial_number', 'owner_user_id', 'department_id', 'ip_address', 'domain_username', 'lifecycle_status', 'updated_at'] as $optionalCol) {
        if (db_column_present('assets', $optionalCol)) {
            $cols[] = $optionalCol;
        }
    }
    $sql = 'SELECT ' . implode(', ', $cols) . ' FROM assets WHERE COALESCE(TRIM(hostname), \'\') <> \'\' ORDER BY hostname ASC, id ASC';
    $rows = db()->query($sql)->fetchAll();

    $deduped = [];
    foreach ($rows as $row) {
        if (!request_center_asset_is_selectable($row)) {
            continue;
        }
        $display = asset_display_name((string) ($row['hostname'] ?? ''));
        $dedupeKey = request_center_short_host_key($display);
        if ($dedupeKey === '') {
            $dedupeKey = 'id:' . (int) $row['id'];
        }
        $row['display_name'] = $display;
        $row['search_tokens'] = request_center_asset_search_tokens($row);

        if (!isset($deduped[$dedupeKey])) {
            $deduped[$dedupeKey] = $row;
            continue;
        }
        // اگر رکورد خاصی قبلاً انتخاب شده، همان شناسه حفظ شود تا انتخاب کاربر در بازگشت از خطا نپرد.
        if ($includeAssetId > 0 && (int) $row['id'] === $includeAssetId) {
            $deduped[$dedupeKey] = $row;
            continue;
        }
        if ($includeAssetId > 0 && (int) $deduped[$dedupeKey]['id'] === $includeAssetId) {
            continue;
        }
        if (request_center_asset_row_quality($row) > request_center_asset_row_quality($deduped[$dedupeKey])) {
            $deduped[$dedupeKey] = $row;
        }
    }

    $result = array_values($deduped);
    usort($result, static fn (array $a, array $b): int => strnatcasecmp((string) $a['display_name'], (string) $b['display_name']));
    return $result;
}

/** اعتبارسنجی شناسهٔ سیستم انتخاب‌شده هنگام ثبت درخواست IT (بدون قفل asset_scope مدیریتی). */
function request_center_find_selectable_asset_by_id(int $assetId): ?array
{
    if ($assetId <= 0) {
        return null;
    }
    $cols = ['id', 'asset_tag', 'hostname'];
    if (db_column_present('assets', 'lifecycle_status')) {
        $cols[] = 'lifecycle_status';
    }
    $stmt = db()->prepare('SELECT ' . implode(', ', $cols) . ' FROM assets WHERE id = ? LIMIT 1');
    $stmt->execute([$assetId]);
    $row = $stmt->fetch();
    if (!is_array($row) || !request_center_asset_is_selectable($row)) {
        return null;
    }
    return $row;
}

/** یافتن یکتای سیستم رسمی از روی نام دقیق تایپ‌شده توسط کاربر (بدون پذیرش متن آزاد خارج از فهرست). */
function request_center_find_selectable_asset_by_exact_name(string $typedName): ?array
{
    $normalized = trim(request_center_ascii_digits($typedName));
    if ($normalized === '') {
        return null;
    }
    $targetKey = request_center_short_host_key($normalized);
    if ($targetKey === '') {
        return null;
    }
    $matches = [];
    foreach (request_center_selectable_assets() as $asset) {
        if (request_center_short_host_key((string) $asset['hostname']) === $targetKey
            || strcasecmp((string) $asset['display_name'], $normalized) === 0) {
            $matches[] = $asset;
        }
    }
    return count($matches) === 1 ? $matches[0] : null;
}

/** آیا IP کلاینت یک آدرس شبکهٔ داخلی (LAN) جدا از خود سرور است که بتوان از آن نام سیستم را پرسید؟ */
function request_center_ip_is_probable_lan_client(string $ip): bool
{
    $ip = trim($ip);
    if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
        return false;
    }
    if (str_starts_with($ip, '127.') || $ip === '0.0.0.0') {
        return false;
    }
    $serverAddr = trim((string) ($_SERVER['SERVER_ADDR'] ?? ''));
    if ($serverAddr !== '' && $ip === $serverAddr) {
        return false;
    }
    $long = ip2long($ip);
    if ($long === false) {
        return false;
    }
    // 10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16, 169.254.0.0/16, 100.64.0.0/10
    return (($long & 0xFF000000) === 0x0A000000)
        || (($long & 0xFFF00000) === 0xAC100000)
        || (($long & 0xFFFF0000) === 0xC0A80000)
        || (($long & 0xFFFF0000) === 0xA9FE0000)
        || (($long & 0xFFC00000) === 0x64400000);
}

/**
 * استعلام مستقیم نام کامپیوتر ویندوزی از پورت UDP 137 (پروتکل استاندارد RFC 1002 NetBIOS NBSTAT).
 * بدون نیاز به احراز هویت ویندوزی یا ابزار خارجی، در چند ده میلی‌ثانیه نام واقعی سیستم کلاینت را برمی‌گرداند.
 */
function request_center_netbios_nbstat_hostname(string $ip, int $timeoutMs = 350): string
{
    if (!request_center_ip_is_probable_lan_client($ip) || !function_exists('stream_socket_client')) {
        return '';
    }
    $errno = 0;
    $errstr = '';
    $sec = max(0.1, min(1.5, $timeoutMs / 1000));
    $sock = @stream_socket_client('udp://' . $ip . ':137', $errno, $errstr, $sec);
    if (!is_resource($sock)) {
        return '';
    }
    try {
        $wholeSec = (int) floor($sec);
        $microSec = (int) round(($sec - $wholeSec) * 1_000_000);
        @stream_set_timeout($sock, $wholeSec, $microSec);

        $txId = random_bytes(2);
        $packet = $txId
            . "\x00\x00" // Query flags
            . "\x00\x01" // QDCOUNT = 1
            . "\x00\x00\x00\x00\x00\x00"
            . "\x20CKAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA\x00" // Encoded '*' wildcard
            . "\x00\x21" // NBSTAT
            . "\x00\x01"; // IN

        $written = @fwrite($sock, $packet);
        if ($written !== strlen($packet)) {
            return '';
        }
        $resp = @fread($sock, 1024);
        if (!is_string($resp) || strlen($resp) < 57 || substr($resp, 0, 2) !== $txId) {
            return '';
        }

        $len = strlen($resp);
        $pos = 12;
        // رد شدن از نام پاسخ (پشتیبانی از هر دو حالت نام کامل ۳۴ بایتی و فشرده‌سازی اشاره‌گر 0xC0)
        while ($pos < $len) {
            $b = ord($resp[$pos]);
            if ($b === 0) {
                $pos++;
                break;
            }
            if (($b & 0xC0) === 0xC0) {
                $pos += 2;
                break;
            }
            $pos += 1 + $b;
        }
        // TYPE(2) + CLASS(2) + TTL(4) + RDLENGTH(2) + NUM_NAMES(1) = 11 bytes
        if (($pos + 11) > $len) {
            return '';
        }
        $rrType = (ord($resp[$pos]) << 8) | ord($resp[$pos + 1]);
        if ($rrType !== 0x0021) {
            return '';
        }
        $numNames = ord($resp[$pos + 10]);
        $pos += 11;

        $workstationCandidate = '';
        for ($i = 0; $i < $numNames && ($pos + 18) <= $len; $i++, $pos += 18) {
            $rawName = substr($resp, $pos, 15);
            $suffix = ord($resp[$pos + 15]);
            $flags = (ord($resp[$pos + 16]) << 8) | ord($resp[$pos + 17]);
            $isGroup = ($flags & 0x8000) !== 0;
            $isConflictOrDereg = ($flags & 0x1800) !== 0;
            if ($isGroup || $isConflictOrDereg) {
                continue;
            }
            $clean = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', '', $rawName));
            if ($clean === '' || stripos($clean, 'IS~') === 0) {
                continue;
            }
            $display = asset_display_name($clean);
            if ($display === '') {
                continue;
            }
            if ($suffix === 0x20) {
                return $display;
            }
            if ($suffix === 0x00 && $workstationCandidate === '') {
                $workstationCandidate = $display;
            }
        }
        return $workstationCandidate;
    } catch (Throwable) {
        return '';
    } finally {
        @fclose($sock);
    }
}

/** مسیر کمکی ویندوزی (nbtstat -A) فقط در صورت بسته‌بودن سوکت UDP خام در PHP روی سرور XAMPP ویندوز. */
function request_center_windows_nbtstat_hostname(string $ip, float $timeoutSec = 1.2): string
{
    if (PHP_OS_FAMILY !== 'Windows' || !request_center_ip_is_probable_lan_client($ip) || !function_exists('proc_open')) {
        return '';
    }
    if (preg_match('/^\d{1,3}(?:\.\d{1,3}){3}$/', $ip) !== 1) {
        return '';
    }
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = @proc_open(['nbtstat', '-A', $ip], $descriptors, $pipes, null, null, ['bypass_shell' => true]);
    if (!is_resource($proc)) {
        return '';
    }
    @fclose($pipes[0]);
    @stream_set_blocking($pipes[1], false);
    @stream_set_blocking($pipes[2], false);

    $output = '';
    $deadline = microtime(true) + max(0.3, min(2.0, $timeoutSec));
    while (microtime(true) < $deadline) {
        $chunk = @stream_get_contents($pipes[1]);
        if (is_string($chunk) && $chunk !== '') {
            $output .= $chunk;
        }
        $status = @proc_get_status($proc);
        if (!is_array($status) || empty($status['running'])) {
            $rest = @stream_get_contents($pipes[1]);
            if (is_string($rest)) {
                $output .= $rest;
            }
            break;
        }
        usleep(40_000);
    }
    @fclose($pipes[1]);
    @fclose($pipes[2]);
    $finalStatus = @proc_get_status($proc);
    if (is_array($finalStatus) && !empty($finalStatus['running'])) {
        @proc_terminate($proc);
    }
    @proc_close($proc);

    if ($output === '') {
        return '';
    }
    if (preg_match_all('/^\s*([A-Za-z0-9][A-Za-z0-9._-]{0,30})\s+<00>\s+UNIQUE\b/im', $output, $matches)) {
        foreach ($matches[1] as $candidate) {
            if (stripos($candidate, 'IS~') === 0) {
                continue;
            }
            $display = asset_display_name($candidate);
            if ($display !== '') {
                return $display;
            }
        }
    }
    return '';
}

/** کش سبک نگاشت IP کلاینت به نام سیستم در storage برای پاسخ آنی در بارگذاری‌های بعدی. */
function request_center_ip_host_cache_read(string $ip): ?array
{
    $cacheFile = (defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 3)) . '/storage/rc_client_host_cache.json';
    if (!is_file($cacheFile)) {
        return null;
    }
    $data = json_decode((string) @file_get_contents($cacheFile), true);
    if (!is_array($data) || !isset($data[$ip]) || !is_array($data[$ip])) {
        return null;
    }
    $entry = $data[$ip];
    $age = time() - (int) ($entry['ts'] ?? 0);
    $hostname = (string) ($entry['hostname'] ?? '');
    $ttl = $hostname !== '' ? 3600 : 180;
    return ($age >= 0 && $age < $ttl) ? $entry : null;
}

function request_center_ip_host_cache_write(string $ip, string $hostname, string $source): void
{
    $cacheDir = (defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 3)) . '/storage';
    if (!is_dir($cacheDir) || !is_writable($cacheDir)) {
        return;
    }
    $cacheFile = $cacheDir . '/rc_client_host_cache.json';
    $data = [];
    if (is_file($cacheFile)) {
        $decoded = json_decode((string) @file_get_contents($cacheFile), true);
        if (is_array($decoded)) {
            $data = $decoded;
        }
    }
    $now = time();
    foreach ($data as $k => $v) {
        if (!is_array($v) || ($now - (int) ($v['ts'] ?? 0)) > 86400) {
            unset($data[$k]);
        }
    }
    if (count($data) > 1000) {
        $data = array_slice($data, -500, null, true);
    }
    $data[$ip] = ['hostname' => $hostname, 'source' => $source, 'ts' => $now];
    @file_put_contents($cacheFile, json_encode($data, JSON_UNESCAPED_UNICODE), LOCK_EX);
}

/** تشخیص نام شبکهٔ کلاینت از IP با ترکیب کش، NetBIOS UDP 137، nbtstat ویندوز و Reverse DNS. */
function request_center_probe_ip_hostname(string $ip, bool $allowNetworkProbe): array
{
    if (!request_center_ip_is_probable_lan_client($ip)) {
        return ['hostname' => '', 'source' => ''];
    }
    $cached = request_center_ip_host_cache_read($ip);
    if ($cached !== null) {
        $cachedHost = asset_display_name((string) ($cached['hostname'] ?? ''));
        if ($cachedHost !== '' || !$allowNetworkProbe) {
            return ['hostname' => $cachedHost, 'source' => $cachedHost !== '' ? ((string) ($cached['source'] ?? 'ip_cache')) : ''];
        }
    }
    if (!$allowNetworkProbe) {
        return ['hostname' => '', 'source' => ''];
    }

    $nbHost = request_center_netbios_nbstat_hostname($ip, 350);
    if ($nbHost !== '') {
        request_center_ip_host_cache_write($ip, $nbHost, 'netbios');
        return ['hostname' => $nbHost, 'source' => 'netbios'];
    }

    $nbtCmdHost = request_center_windows_nbtstat_hostname($ip, 1.2);
    if ($nbtCmdHost !== '') {
        request_center_ip_host_cache_write($ip, $nbtCmdHost, 'nbtstat');
        return ['hostname' => $nbtCmdHost, 'source' => 'nbtstat'];
    }

    $ptr = @gethostbyaddr($ip);
    if (is_string($ptr) && $ptr !== '' && $ptr !== $ip) {
        $dnsHost = asset_display_name($ptr);
        if ($dnsHost !== '') {
            request_center_ip_host_cache_write($ip, $dnsHost, 'rdns');
            return ['hostname' => $dnsHost, 'source' => 'rdns'];
        }
    }

    request_center_ip_host_cache_write($ip, '', 'miss');
    return ['hostname' => '', 'source' => ''];
}

/** نرمال‌سازی نام کاربری دامین (حذف پیشوند DOMAIN\ و پسوند @domain) برای تطبیق با domain_username. */
function request_center_bare_username(string $username): string
{
    $u = strtolower(trim($username));
    if ($u === '') {
        return '';
    }
    if (str_contains($u, '\\')) {
        $parts = explode('\\', $u);
        $u = (string) end($parts);
    }
    if (str_contains($u, '@')) {
        $u = explode('@', $u)[0] ?? $u;
    }
    return trim($u);
}

/**
 * تشخیص هوشمند سیستم مرتبط کاربر هنگام ثبت درخواست IT و تطبیق قطعی آن با فهرست رسمی سیستم‌ها.
 * خروجی فقط شناسه‌ای از خود $selectableAssets برمی‌گرداند (بدون ساخت نام غیررسمی).
 */
function request_center_detect_client_computer(array $user, string $clientIp, array $selectableAssets, bool $allowNetworkProbe = false): array
{
    if ($selectableAssets === []) {
        return ['id' => 0, 'name' => '', 'source' => '', 'authoritative_ip' => false];
    }

    $byId = [];
    $byKey = [];
    $byShort = [];
    foreach ($selectableAssets as $asset) {
        $id = (int) ($asset['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $byId[$id] = $asset;
        $fKey = asset_identity_key((string) ($asset['hostname'] ?? ''));
        if ($fKey !== '' && !isset($byKey[$fKey])) {
            $byKey[$fKey] = $asset;
        }
        $sKey = request_center_short_host_key((string) ($asset['hostname'] ?? ''));
        if ($sKey !== '' && !isset($byShort[$sKey])) {
            $byShort[$sKey] = $asset;
        }
    }

    // ۱) تشخیص زنده از روی IP سیستمی که هم‌اکنون در حال ثبت درخواست است (NetBIOS / DNS / کش IP / ستون ip_address)
    if (request_center_ip_is_probable_lan_client($clientIp)) {
        $probed = request_center_probe_ip_hostname($clientIp, $allowNetworkProbe);
        if ($probed['hostname'] !== '') {
            $pKey = asset_identity_key($probed['hostname']);
            $pShort = request_center_short_host_key($probed['hostname']);
            $matched = ($pKey !== '' ? ($byKey[$pKey] ?? null) : null) ?? ($pShort !== '' ? ($byShort[$pShort] ?? null) : null);
            if (is_array($matched)) {
                $matchedId = (int) $matched['id'];
                if ($allowNetworkProbe && db_column_present('assets', 'ip_address') && trim((string) ($matched['ip_address'] ?? '')) !== $clientIp) {
                    try {
                        db()->prepare('UPDATE assets SET ip_address = ?, updated_at = NOW() WHERE id = ?')->execute([$clientIp, $matchedId]);
                    } catch (Throwable) {
                    }
                }
                return [
                    'id' => $matchedId,
                    'name' => (string) ($matched['display_name'] ?? asset_name_or($matched['hostname'])),
                    'source' => $probed['source'] ?: 'ip_probe',
                    'authoritative_ip' => true,
                ];
            }
        }

        foreach ($selectableAssets as $asset) {
            if (trim((string) ($asset['ip_address'] ?? '')) === $clientIp) {
                return [
                    'id' => (int) $asset['id'],
                    'name' => (string) ($asset['display_name'] ?? asset_name_or($asset['hostname'])),
                    'source' => 'asset_ip',
                    'authoritative_ip' => true,
                ];
            }
        }
    }

    // ۲) تطبیق با نام کاربری لاگین‌شده روی سیستم (برداشت‌شده توسط اسکن دامین یا ایجنت Inventory)
    $bareUser = request_center_bare_username((string) ($user['username'] ?? ''));
    if ($bareUser !== '' && !in_array($bareUser, ['admin', 'administrator', 'guest'], true)) {
        $userMatches = [];
        foreach ($selectableAssets as $asset) {
            $assetDomUser = request_center_bare_username((string) ($asset['domain_username'] ?? ''));
            if ($assetDomUser !== '' && $assetDomUser === $bareUser) {
                $userMatches[] = $asset;
            }
        }
        if ($userMatches !== []) {
            usort($userMatches, static fn (array $a, array $b): int => strcmp((string) ($b['updated_at'] ?? ''), (string) ($a['updated_at'] ?? '')));
            $pick = $userMatches[0];
            return [
                'id' => (int) $pick['id'],
                'name' => (string) ($pick['display_name'] ?? asset_name_or($pick['hostname'])),
                'source' => 'domain_username',
                'authoritative_ip' => false,
            ];
        }
    }

    // ۳) سیستم ثبت‌شده به نام همین کاربر در ستون owner_user_id
    $userId = (int) ($user['id'] ?? 0);
    if ($userId > 0) {
        foreach ($selectableAssets as $asset) {
            if ((int) ($asset['owner_user_id'] ?? 0) === $userId) {
                return [
                    'id' => (int) $asset['id'],
                    'name' => (string) ($asset['display_name'] ?? asset_name_or($asset['hostname'])),
                    'source' => 'owner_user',
                    'authoritative_ip' => false,
                ];
            }
        }

        // ۴) آخرین سیستم انتخاب‌شده در درخواست‌های IT قبلی همین کاربر
        try {
            $lastTicketAsset = db()->prepare('SELECT asset_id FROM tickets WHERE requester_id = ? AND service_group = \'it\' AND asset_id IS NOT NULL ORDER BY id DESC LIMIT 1');
            $lastTicketAsset->execute([$userId]);
            $lastAssetId = (int) ($lastTicketAsset->fetchColumn() ?: 0);
            if ($lastAssetId > 0 && isset($byId[$lastAssetId])) {
                $pick = $byId[$lastAssetId];
                return [
                    'id' => $lastAssetId,
                    'name' => (string) ($pick['display_name'] ?? asset_name_or($pick['hostname'])),
                    'source' => 'recent_ticket',
                    'authoritative_ip' => false,
                ];
            }
        } catch (Throwable) {
        }
    }

    if (count($selectableAssets) === 1) {
        $only = $selectableAssets[0];
        return [
            'id' => (int) $only['id'],
            'name' => (string) ($only['display_name'] ?? asset_name_or($only['hostname'])),
            'source' => 'single_asset',
            'authoritative_ip' => false,
        ];
    }

    return ['id' => 0, 'name' => '', 'source' => '', 'authoritative_ip' => false];
}

/**
 * اندپوینت JSON غیرمسدودکننده برای همگام‌سازی سبک کامپیوترهای AD و تشخیص زندهٔ نام سیستم کلاینت.
 * فقط برای کاربران واردشدهٔ دارای مجوز ثبت درخواست فعال است.
 */
function request_center_detect_client_asset_endpoint(array $user): never
{
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    if (!user_can($user, 'ticket.create')) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'دسترسی ثبت درخواست فعال نیست.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $syncInfo = request_center_sync_ad_computers_if_stale(false);
    $selectableAssets = request_center_selectable_assets();
    $clientIp = function_exists('inventory_client_ip') ? inventory_client_ip() : trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    $detected = request_center_detect_client_computer($user, $clientIp, $selectableAssets, true);

    $options = [];
    foreach ($selectableAssets as $asset) {
        $options[] = [
            'id' => (int) $asset['id'],
            'name' => asset_name_or($asset['hostname']),
            'search' => (string) ($asset['search_tokens'] ?? ''),
        ];
    }

    echo json_encode([
        'ok' => true,
        'detected_id' => (int) ($detected['id'] ?? 0),
        'detected_name' => (string) ($detected['name'] ?? ''),
        'detected_source' => (string) ($detected['source'] ?? ''),
        'authoritative_ip' => !empty($detected['authoritative_ip']),
        'ad_synced' => !empty($syncInfo['synced']),
        'assets' => $options,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
