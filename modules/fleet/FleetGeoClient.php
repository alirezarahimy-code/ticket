<?php
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

/**
 * Server-side client for the isolated Fleet Geo service.
 *
 * The shared secret is held only in config.php. Requests are signed over
 * timestamp, nonce, method, exact request target and SHA-256 body digest.
 * The Geo service must enforce timestamp skew and persist nonces atomically.
 */

/**
 * Read optional installer-managed local override stored strictly inside
 * `storage/fleet-offline/fleet-geo.local.php` (denied from web via .htaccess).
 * An explicit enabled configuration in `config.php` always takes precedence.
 *
 * @return array<string, mixed>
 */
function fleet_geo_local_config(bool $reload = false): array
{
    static $cached = null;
    if ($reload || $cached === null) {
        $cached = [];
        $path = rtrim(APP_ROOT, "/\\") . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'fleet-offline' . DIRECTORY_SEPARATOR . 'fleet-geo.local.php';
        if (is_file($path) && is_readable($path)) {
            $loaded = @include $path;
            if (is_array($loaded)) {
                $cached = $loaded;
            }
        }
    }
    return $cached;
}

function fleet_geo_setting(string $key, mixed $default = null): mixed
{
    $cfgEnabled = (bool) cfg('fleet_geo.enabled', false)
        && trim((string) cfg('fleet_geo.base_url', '')) !== ''
        && strlen((string) cfg('fleet_geo.hmac_secret', '')) >= 32;
    if ($cfgEnabled) {
        return cfg('fleet_geo.' . $key, $default);
    }
    $local = fleet_geo_local_config();
    if (!empty($local['enabled']) && array_key_exists($key, $local)) {
        return $local[$key];
    }
    return cfg('fleet_geo.' . $key, $default);
}

function fleet_geo_configured(): bool
{
    return (bool) fleet_geo_setting('enabled', false)
        && trim((string) fleet_geo_setting('base_url', '')) !== ''
        && strlen((string) fleet_geo_setting('hmac_secret', '')) >= 32;
}

function fleet_geo_strict_routing(): bool
{
    return (bool) cfg('fleet_geo.strict_routing', false);
}

function fleet_geo_base_url(): string
{
    $base = rtrim(trim((string) fleet_geo_setting('base_url', '')), '/');
    $parts = parse_url($base);
    if (!is_array($parts)
        || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
        || empty($parts['host'])
        || isset($parts['user'])
        || isset($parts['pass'])
        || isset($parts['query'])
        || isset($parts['fragment'])) {
        throw new RuntimeException('نشانی سرویس مکانی باید یک نشانی HTTPS معتبر و بدون اطلاعات ورود باشد.');
    }
    return $base;
}

function fleet_geo_trusted_ca_path(): ?string
{
    $rel = trim((string) fleet_geo_setting('ca_cert', ''));
    if ($rel === '' || str_contains($rel, "\0") || str_contains($rel, '..')) {
        return null;
    }
    $certsDir = realpath(rtrim(APP_ROOT, "/\\") . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'fleet-offline' . DIRECTORY_SEPARATOR . 'certs');
    if ($certsDir === false || !is_dir($certsDir)) {
        return null;
    }
    $candidate = str_starts_with($rel, 'storage/')
        ? (rtrim(APP_ROOT, "/\\") . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel))
        : ($certsDir . DIRECTORY_SEPARATOR . basename($rel));
    $real = realpath($candidate);
    if ($real === false || !is_file($real) || !is_readable($real)) {
        return null;
    }
    if (!str_starts_with($real, $certsDir . DIRECTORY_SEPARATOR)) {
        return null;
    }
    $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
    return in_array($ext, ['crt', 'pem'], true) ? $real : null;
}

function fleet_geo_validate_refs(array $geoRefs, int $max = 25): array
{
    if (!$geoRefs || count($geoRefs) > $max) {
        throw new RuntimeException('تعداد نقاط مکانی خارج از محدوده مجاز است.');
    }
    $validated = [];
    foreach ($geoRefs as $geoRef) {
        if (!is_string($geoRef) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', trim($geoRef)) !== 1) {
            throw new RuntimeException('شناسه یکی از نقاط مکانی معتبر نیست.');
        }
        $validated[] = strtolower(trim($geoRef));
    }
    return $validated;
}

function fleet_geo_signed_headers(string $method, string $target, string $body, string $accept = 'application/json'): array
{
    $secret = (string) fleet_geo_setting('hmac_secret', '');
    if (strlen($secret) < 32) {
        throw new RuntimeException('کلید ارتباط سرویس مکانی تنظیم نشده است.');
    }
    $timestamp = (string) time();
    $nonce = bin2hex(random_bytes(16));
    $canonical = implode("\n", [
        $timestamp,
        $nonce,
        strtoupper($method),
        $target,
        hash('sha256', $body),
    ]);
    $signature = hash_hmac('sha256', $canonical, $secret);
    return [
        'X-Fleet-Timestamp: ' . $timestamp,
        'X-Fleet-Nonce: ' . $nonce,
        'X-Fleet-Signature: ' . $signature,
        'Accept: ' . $accept,
        'Content-Type: application/json; charset=utf-8',
    ];
}

function fleet_geo_request(string $method, string $pathAndQuery, ?array $payload = null, bool $expectMvt = false): array|string
{
    if (!fleet_geo_configured()) {
        throw new RuntimeException('سرویس نقشه آفلاین هنوز در تنظیمات سامانه فعال نشده است.');
    }
    if (!function_exists('curl_init')) {
        throw new RuntimeException('افزونه cURL در PHP سرور فعال نیست؛ ارتباط امن با سرویس مکانی ممکن نیست.');
    }
    if (!in_array($method, ['GET', 'POST'], true)
        || $pathAndQuery === ''
        || $pathAndQuery[0] !== '/'
        || str_contains($pathAndQuery, '#')) {
        throw new RuntimeException('درخواست سرویس مکانی معتبر نیست.');
    }

    $body = $payload === null
        ? ''
        : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $url = fleet_geo_base_url() . $pathAndQuery;
    $headers = fleet_geo_signed_headers($method, $pathAndQuery, $body, $expectMvt ? 'application/vnd.mapbox-vector-tile' : 'application/json');
    $handle = curl_init($url);
    if ($handle === false) {
        throw new RuntimeException('ایجاد اتصال به سرویس مکانی ممکن نشد.');
    }

    $connectTimeout = max(1, min(10, (int) fleet_geo_setting('connect_timeout', 2)));
    $timeout = max($connectTimeout, min(45, (int) fleet_geo_setting('timeout', 25)));
    $maxResponseBytes = $expectMvt ? 4_000_000 : 2_000_000;
    $responseBody = '';
    $responseTooLarge = false;
    $curlOpts = [
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$responseBody, &$responseTooLarge, $maxResponseBytes): int {
            $length = strlen($chunk);
            if (strlen($responseBody) + $length > $maxResponseBytes) {
                $responseTooLarge = true;
                return 0;
            }
            $responseBody .= $chunk;
            return $length;
        },
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => $connectTimeout,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_MAXREDIRS => 0,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_HEADER => false,
    ];
    $caPath = fleet_geo_trusted_ca_path();
    if ($caPath !== null) {
        $curlOpts[CURLOPT_CAINFO] = $caPath;
    }
    curl_setopt_array($handle, $curlOpts);
    if ($method === 'POST') {
        curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
    }

    $transferOk = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $contentType = strtolower((string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE));
    $curlError = curl_errno($handle);
    curl_close($handle);

    if ($responseTooLarge) {
        throw new RuntimeException('پاسخ سرویس مکانی از اندازه مجاز بزرگ‌تر است.');
    }
    if ($transferOk === false || $curlError !== 0) {
        throw new RuntimeException('ارتباط با سرویس مکانی برقرار نشد یا زمان پاسخ به پایان رسید.');
    }
    if ($status < 200 || $status >= 300) {
        if ($status === 422 && str_contains($contentType, 'application/json')) {
            $errJson = json_decode((string) $responseBody, true);
            $errCode = is_array($errJson) ? (string) ($errJson['error'] ?? '') : '';
            $friendly422 = [
                'stop_outside_coverage' => 'یکی از نقاط انتخاب‌شده خارج از محدوده پوشش تهران و البرز است.',
                'pin_outside_coverage' => 'نقطه انتخاب‌شده خارج از محدوده پوشش تهران و البرز است.',
                'route_not_found' => 'مسیر خودرویی مجازی بین نقاط انتخاب‌شده یافت نشد (ممکن است یکی از نقاط دور از خیابان‌های قابل تردد یا در محدوده غیرمجاز باشد).',
                'road_network_not_ready' => 'شبکهٔ خیابان‌های نقشه (OSM) هنوز در پایگاه‌داده PostGIS وارد نشده است؛ ابتدا اسکریپت راه‌اندازی نقشه را اجرا کنید.',
                'invalid_route_preference' => 'اولویت مسیریابی معتبر نیست (فقط کوتاه‌ترین یا سریع‌ترین مجاز است).',
                'at_least_two_stops_required' => 'برای محاسبه مسیر حداقل دو نقطه لازم است.',
                'invalid_stop_coordinates' => 'مختصات یکی از نقاط مسیر معتبر نیست.',
                'unknown_or_inactive_geo_ref' => 'این نقطه مکانی در سرویس نقشه یافت نشد یا خارج از محدوده پوشش است.',
                'invalid_geo_ref' => 'شناسه نقطه مکانی معتبر نیست.',
                'invalid_geo_refs' => 'فهرست شناسه‌های مکانی معتبر نیست.',
                'invalid_pin' => 'اطلاعات یا مختصات نقطه انتخاب‌شده معتبر نیست.',
            ];
            if (isset($friendly422[$errCode])) {
                throw new RuntimeException($friendly422[$errCode]);
            }
        }
        throw new RuntimeException($status === 404
            ? 'سرویس مکانی مسیر درخواستی را ارائه نمی‌کند.'
            : 'سرویس مکانی درخواست را نپذیرفت. وضعیت HTTP: ' . $status);
    }
    if ($expectMvt) {
        if (!str_contains($contentType, 'application/vnd.mapbox-vector-tile')) {
            throw new RuntimeException('پاسخ کاشی نقشه در قالب MVT معتبر نیست.');
        }
        return (string) $responseBody;
    }
    if (!str_contains($contentType, 'application/json')) {
        throw new RuntimeException('پاسخ سرویس مکانی JSON معتبر نیست.');
    }

    try {
        $decoded = json_decode((string) $responseBody, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new RuntimeException('ساختار پاسخ سرویس مکانی معتبر نیست.');
    }
    if (!is_array($decoded)) {
        throw new RuntimeException('ساختار پاسخ سرویس مکانی معتبر نیست.');
    }
    return $decoded;
}

function fleet_geo_search(string $query, int $limit = 40): array
{
    $query = trim($query);
    if ($query === '' || mb_strlen($query, 'UTF-8') > 160) {
        throw new RuntimeException('عبارت جست‌وجوی مکان خالی یا بیش از حد طولانی است.');
    }
    $limit = max(1, min(100, $limit));
    $response = fleet_geo_request('GET', '/internal/fleet/v1/places/search?' . http_build_query([
        'q' => $query,
        'limit' => $limit,
    ], '', '&', PHP_QUERY_RFC3986));
    if (!isset($response['items']) || !is_array($response['items'])) {
        throw new RuntimeException('ساختار نتایج جست‌وجوی سرویس مکانی معتبر نیست.');
    }
    $items = [];
    foreach (array_slice($response['items'], 0, $limit) as $item) {
        if (!is_array($item)
            || !isset($item['geo_ref'], $item['label'])
            || !is_string($item['geo_ref'])
            || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $item['geo_ref']) !== 1
            || !is_string($item['label'])
            || trim($item['label']) === '') {
            continue;
        }
        $row = [
            'geo_ref' => strtolower($item['geo_ref']),
            'label' => mb_substr(trim($item['label']), 0, 190, 'UTF-8'),
            'kind' => isset($item['kind']) ? mb_substr((string) $item['kind'], 0, 40, 'UTF-8') : 'place',
            'display_address' => isset($item['display_address']) ? mb_substr(trim((string) $item['display_address']), 0, 500, 'UTF-8') : '',
            'region_label' => isset($item['region_label']) ? mb_substr(trim((string) $item['region_label']), 0, 240, 'UTF-8') : '',
            'is_public_osm' => (int) ($item['is_public_osm'] ?? 0) === 1 ? 1 : 0,
        ];
        if (isset($item['latitude'], $item['longitude'])
            && is_numeric($item['latitude']) && is_numeric($item['longitude'])) {
            $lat = (float) $item['latitude'];
            $lng = (float) $item['longitude'];
            if (is_finite($lat) && is_finite($lng) && $lat >= -90.0 && $lat <= 90.0 && $lng >= -180.0 && $lng <= 180.0) {
                $row['latitude'] = round($lat, 6);
                $row['longitude'] = round($lng, 6);
            }
        }
        $items[] = $row;
    }
    $totalMatched = isset($response['total_matched']) && is_numeric($response['total_matched'])
        ? max(count($items), (int) $response['total_matched'])
        : count($items);
    return [
        'items' => $items,
        'total_matched' => $totalMatched,
        'data_version' => isset($response['data_version']) ? (string) $response['data_version'] : '',
    ];
}

function fleet_geo_reverse(float $latitude, float $longitude): array
{
    if (!is_finite($latitude) || !is_finite($longitude)
        || $latitude < -90.0 || $latitude > 90.0
        || $longitude < -180.0 || $longitude > 180.0) {
        throw new RuntimeException('مختصات ارسالی برای دریافت نشانی معتبر نیست.');
    }
    $latR = round($latitude, 6);
    $lngR = round($longitude, 6);
    $response = fleet_geo_request('GET', '/internal/fleet/v1/places/reverse?' . http_build_query([
        'lat' => sprintf('%.6F', $latR),
        'lng' => sprintf('%.6F', $lngR),
    ], '', '&', PHP_QUERY_RFC3986));
    $fallback = sprintf('%.5f, %.5f', $latR, $lngR);
    $label = isset($response['label']) && is_string($response['label']) && trim($response['label']) !== ''
        ? mb_substr(trim($response['label']), 0, 190, 'UTF-8')
        : $fallback;
    return [
        'in_coverage' => (bool) ($response['in_coverage'] ?? false),
        'latitude' => $latR,
        'longitude' => $lngR,
        'label' => $label,
        'street' => isset($response['street']) && is_string($response['street']) ? mb_substr(trim($response['street']), 0, 190, 'UTF-8') : '',
        'place_name' => isset($response['place_name']) && is_string($response['place_name']) ? mb_substr(trim($response['place_name']), 0, 190, 'UTF-8') : '',
        'region_label' => isset($response['region_label']) && is_string($response['region_label']) ? mb_substr(trim($response['region_label']), 0, 240, 'UTF-8') : '',
        'display_address' => isset($response['display_address']) && is_string($response['display_address']) ? mb_substr(trim($response['display_address']), 0, 500, 'UTF-8') : '',
        'data_version' => isset($response['data_version']) ? (string) $response['data_version'] : '',
    ];
}

function fleet_geo_resolve_public(array $geoRefs): array
{
    $refs = fleet_geo_validate_refs($geoRefs);
    $response = fleet_geo_request('POST', '/internal/fleet/v1/places/resolve-public', [
        'geo_refs' => $refs,
    ]);
    if (!isset($response['items']) || !is_array($response['items'])) {
        throw new RuntimeException('ساختار پاسخ resolve عمومی سرویس مکانی معتبر نیست.');
    }
    $items = [];
    $expectedRefs = array_fill_keys(array_unique($refs), true);
    foreach ($response['items'] as $item) {
        if (!is_array($item) || !isset($item['geo_ref'], $item['latitude'], $item['longitude'])) continue;
        $ref = strtolower((string) $item['geo_ref']);
        if (!isset($expectedRefs[$ref])) throw new RuntimeException('سرویس مکانی شناسه عمومی خارج از درخواست برگردانده است.');
        $lat = filter_var($item['latitude'], FILTER_VALIDATE_FLOAT);
        $lon = filter_var($item['longitude'], FILTER_VALIDATE_FLOAT);
        if ($lat === false || $lon === false || $lat < -90 || $lat > 90 || $lon < -180 || $lon > 180) {
            throw new RuntimeException('مختصات مکان عمومی معتبر نیست.');
        }
        $items[$ref] = [
            'geo_ref' => $ref,
            'latitude' => (float) $lat,
            'longitude' => (float) $lon,
            'label' => isset($item['label']) ? mb_substr((string) $item['label'], 0, 190, 'UTF-8') : '',
        ];
    }
    return ['items' => array_values($items), 'data_version' => (string) ($response['data_version'] ?? '')];
}

function fleet_geo_create_pin(float $latitude, float $longitude, string $label, string $address = ''): array
{
    if (!is_finite($latitude) || !is_finite($longitude)
        || $latitude < 24 || $latitude > 41 || $longitude < 44 || $longitude > 64) {
        throw new RuntimeException('مختصات نقطه خارج از محدوده معتبر است.');
    }
    $response = fleet_geo_request('POST', '/internal/fleet/v1/places/pin', [
        'latitude' => $latitude,
        'longitude' => $longitude,
        'label' => mb_substr(trim($label), 0, 190, 'UTF-8'),
        'display_address' => mb_substr(trim($address), 0, 500, 'UTF-8'),
    ]);
    $ref = strtolower((string) ($response['geo_ref'] ?? ''));
    if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $ref) !== 1
        || ($response['visibility'] ?? '') !== 'private_pending') {
        throw new RuntimeException('پاسخ ایجاد نقطه مکانی معتبر نیست.');
    }
    return ['geo_ref' => $ref, 'coverage_code' => (string) ($response['coverage_code'] ?? '')];
}

function fleet_geo_create_home_pin(float $latitude, float $longitude, string $label, string $address = ''): array
{
    if (!is_finite($latitude) || !is_finite($longitude)
        || $latitude < 24 || $latitude > 41 || $longitude < 44 || $longitude > 64) {
        throw new RuntimeException('مختصات نقطه منزل خارج از محدوده معتبر است.');
    }
    $cleanLabel = mb_substr(trim($label), 0, 190, 'UTF-8');
    if ($cleanLabel === '') {
        $cleanLabel = 'منزل محرمانه عضو سرویس مدیران';
    }
    $response = fleet_geo_request('POST', '/internal/fleet/v1/places/pin-home', [
        'latitude' => $latitude,
        'longitude' => $longitude,
        'label' => $cleanLabel,
        'display_address' => mb_substr(trim($address), 0, 500, 'UTF-8'),
    ]);
    $ref = strtolower((string) ($response['geo_ref'] ?? ''));
    if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $ref) !== 1
        || ($response['visibility'] ?? '') !== 'private'
        || ($response['kind'] ?? '') !== 'home') {
        throw new RuntimeException('پاسخ ایجاد نقطه محرمانه منزل معتبر نیست.');
    }
    return ['geo_ref' => $ref, 'coverage_code' => (string) ($response['coverage_code'] ?? '')];
}

function fleet_geo_publish_pin(string $geoRef): void
{
    $refs = fleet_geo_validate_refs([$geoRef], 1);
    $response = fleet_geo_request('POST', '/internal/fleet/v1/places/publish-pin', ['geo_ref' => $refs[0]]);
    if (($response['published'] ?? false) !== true || strtolower((string) ($response['geo_ref'] ?? '')) !== $refs[0]) {
        throw new RuntimeException('انتشار نقطه مکانی در فهرست مقصدهای عمومی تأیید نشد.');
    }
}

function fleet_geo_discard_pin(string $geoRef): void
{
    $refs = fleet_geo_validate_refs([$geoRef], 1);
    $response = fleet_geo_request('POST', '/internal/fleet/v1/places/discard-pin', ['geo_ref' => $refs[0]]);
    if (($response['discarded'] ?? false) !== true) {
        throw new RuntimeException('پاک‌سازی نقطه موقت مکانی تأیید نشد.');
    }
}

function fleet_geo_resolve(array $geoRefs): array
{
    $refs = fleet_geo_validate_refs($geoRefs);
    $response = fleet_geo_request('POST', '/internal/fleet/v1/places/resolve', [
        'geo_refs' => $refs,
    ]);
    if (!isset($response['items']) || !is_array($response['items'])) {
        throw new RuntimeException('ساختار پاسخ resolve سرویس مکانی معتبر نیست.');
    }
    $resolvedByRef = [];
    $expectedRefs = array_fill_keys(array_unique($refs), true);
    foreach ($response['items'] as $item) {
        if (!is_array($item) || !isset($item['geo_ref'], $item['latitude'], $item['longitude'])) {
            throw new RuntimeException('مختصات یکی از نقاط مکانی در پاسخ سرویس موجود نیست.');
        }
        $ref = strtolower((string) $item['geo_ref']);
        if (!isset($expectedRefs[$ref]) || isset($resolvedByRef[$ref])) {
            throw new RuntimeException('سرویس مکانی شناسه اضافی یا تکراری برگردانده است.');
        }
        $lat = filter_var($item['latitude'], FILTER_VALIDATE_FLOAT);
        $lon = filter_var($item['longitude'], FILTER_VALIDATE_FLOAT);
        if ($lat === false || $lon === false || $lat < -90 || $lat > 90 || $lon < -180 || $lon > 180) {
            throw new RuntimeException('مختصات یکی از نقاط مکانی معتبر نیست.');
        }
        $resolvedByRef[$ref] = [
            'geo_ref' => $ref,
            'latitude' => (float) $lat,
            'longitude' => (float) $lon,
            'label' => isset($item['label']) ? mb_substr((string) $item['label'], 0, 190, 'UTF-8') : '',
        ];
    }
    if (count($resolvedByRef) !== count($expectedRefs)) {
        throw new RuntimeException('سرویس مکانی همه نقاط درخواستی را resolve نکرد.');
    }
    $resolved = [];
    foreach (array_keys($expectedRefs) as $ref) $resolved[] = $resolvedByRef[$ref];
    return ['items' => $resolved, 'data_version' => (string) ($response['data_version'] ?? '')];
}

function fleet_geo_validate_route_response(array $response, int $expectedLegs): array
{
    $distance = $response['distance_m'] ?? null;
    $duration = $response['duration_s'] ?? null;
    if (($response['status'] ?? '') !== 'ok'
        || !is_numeric($distance) || !is_finite((float) $distance) || (float) $distance <= 0
        || !is_numeric($duration) || !is_finite((float) $duration) || (float) $duration <= 0
        || !isset($response['legs']) || !is_array($response['legs']) || count($response['legs']) !== $expectedLegs
        || empty($response['data_version'])
        || !array_key_exists('traffic_live', $response) || $response['traffic_live'] !== false) {
        throw new RuntimeException('پاسخ مسیریابی معتبر نیست یا مسیر قابل محاسبه نیست.');
    }
    foreach ($response['legs'] as $leg) {
        if (!is_array($leg)
            || !isset($leg['distance_m'], $leg['duration_s'], $leg['shape'])
            || !is_numeric($leg['distance_m']) || !is_numeric($leg['duration_s'])
            || (float) $leg['distance_m'] < 0 || (float) $leg['duration_s'] < 0
            || !is_string($leg['shape']) || $leg['shape'] === '') {
            throw new RuntimeException('اطلاعات یکی از بخش‌های مسیر معتبر نیست.');
        }
    }
    return $response;
}

function fleet_geo_route_vehicle(array $geoRefs, string $profile = 'auto', string $preference = 'shortest'): array
{
    if (!in_array($profile, ['auto', 'bus', 'truck'], true)) {
        throw new RuntimeException('پروفایل مسیریابی خودرو معتبر نیست.');
    }
    if (!in_array($preference, ['shortest', 'fastest'], true)) {
        throw new RuntimeException('اولویت مسیریابی معتبر نیست.');
    }
    $refs = fleet_geo_validate_refs($geoRefs, 12);
    if (count($refs) < 2) {
        throw new RuntimeException('برای محاسبه مسیر حداقل دو نقطه لازم است.');
    }
    $response = fleet_geo_request('POST', '/internal/fleet/v1/route/vehicle', [
        'geo_refs' => $refs,
        'profile' => $profile,
        'preference' => $preference,
    ]);
    return fleet_geo_validate_route_response($response, count($refs) - 1);
}

/**
 * Route through an ordered list of 2..12 stops where each stop is either:
 *   - ['geo_ref' => '<uuid>']
 *   - ['latitude' => float, 'longitude' => float, 'label' => string?]
 *
 * @param array<int, array<string, mixed>> $stops
 * @return array<string, mixed>
 */
function fleet_geo_route_stops(array $stops, string $profile = 'auto', string $preference = 'shortest'): array
{
    if (!in_array($profile, ['auto', 'bus', 'truck'], true)) {
        throw new RuntimeException('پروفایل مسیریابی خودرو معتبر نیست.');
    }
    if (!in_array($preference, ['shortest', 'fastest'], true)) {
        throw new RuntimeException('اولویت مسیریابی معتبر نیست.');
    }
    if (count($stops) < 2 || count($stops) > 12) {
        throw new RuntimeException('برای محاسبه مسیر بین ۲ تا ۱۲ نقطه لازم است.');
    }
    $uuidPattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';
    $normalized = [];
    $allRefs = true;
    $onlyRefs = [];
    foreach ($stops as $stop) {
        if (!is_array($stop)) {
            throw new RuntimeException('ساختار یکی از نقاط مسیر معتبر نیست.');
        }
        if (isset($stop['geo_ref']) && is_string($stop['geo_ref']) && trim($stop['geo_ref']) !== '') {
            $ref = strtolower(trim($stop['geo_ref']));
            if (preg_match($uuidPattern, $ref) !== 1) {
                throw new RuntimeException('شناسه مکانی یکی از نقاط مسیر معتبر نیست.');
            }
            $normalized[] = ['geo_ref' => $ref];
            $onlyRefs[] = $ref;
            continue;
        }
        $allRefs = false;
        $lat = filter_var($stop['latitude'] ?? null, FILTER_VALIDATE_FLOAT);
        $lng = filter_var($stop['longitude'] ?? null, FILTER_VALIDATE_FLOAT);
        if ($lat === false || $lng === false
            || !is_finite((float) $lat) || !is_finite((float) $lng)
            || (float) $lat < -90.0 || (float) $lat > 90.0
            || (float) $lng < -180.0 || (float) $lng > 180.0) {
            throw new RuntimeException('مختصات یکی از نقاط مسیر معتبر نیست.');
        }
        $label = isset($stop['label']) && is_string($stop['label'])
            ? mb_substr(trim($stop['label']), 0, 190, 'UTF-8')
            : '';
        $normalized[] = [
            'latitude' => round((float) $lat, 6),
            'longitude' => round((float) $lng, 6),
            'label' => $label !== '' ? $label : sprintf('%.5f, %.5f', (float) $lat, (float) $lng),
        ];
    }
    if ($allRefs) {
        return fleet_geo_route_vehicle($onlyRefs, $profile, $preference);
    }
    $response = fleet_geo_request('POST', '/internal/fleet/v1/route/vehicle', [
        'stops' => $normalized,
        'profile' => $profile,
        'preference' => $preference,
    ]);
    return fleet_geo_validate_route_response($response, count($normalized) - 1);
}


function fleet_geo_tile(int $z, int $x, int $y): string
{
    if ($z < 0 || $z > 18 || $x < 0 || $y < 0 || $x >= (1 << $z) || $y >= (1 << $z)) {
        throw new RuntimeException('مختصات کاشی نقشه خارج از محدوده است.');
    }
    $path = '/internal/fleet/v1/tiles/' . $z . '/' . $x . '/' . $y . '.pbf';
    $tile = fleet_geo_request('GET', $path, null, true);
    if (!is_string($tile) || strlen($tile) > 4_000_000) {
        throw new RuntimeException('اندازه یا قالب کاشی نقشه معتبر نیست.');
    }
    return $tile;
}

/**
 * Fetch official Tehran restricted zones (limited_traffic_zone & low_emission_zone)
 * as GeoJSON FeatureCollection derived directly from PostGIS OSM data.
 *
 * @return array<string, mixed>
 */
function fleet_geo_zones(): array
{
    $resp = fleet_geo_request('GET', '/internal/fleet/v1/zones');
    if (($resp['type'] ?? '') !== 'FeatureCollection' || !isset($resp['features']) || !is_array($resp['features'])) {
        return ['type' => 'FeatureCollection', 'source' => 'none', 'features' => []];
    }
    return $resp;
}

function fleet_geo_health(): array
{
    if (!fleet_geo_configured()) {
        return [
            'configured' => false,
            'status' => 'disabled',
            'coverage_ready' => false,
            'routing_ready' => false,
            'pgrouting_ready' => false,
            'osm_roads_ready' => false,
            'road_edges_count' => 0,
            'routing_engine' => 'none',
            'data_version' => '',
        ];
    }
    try {
        $resp = fleet_geo_request('GET', '/internal/fleet/v1/health');
        return [
            'configured' => true,
            'status' => ($resp['status'] ?? '') === 'ok' ? 'ok' : 'degraded',
            'coverage_ready' => !empty($resp['coverage_ready']),
            'routing_ready' => !empty($resp['routing_ready']),
            'pgrouting_ready' => !empty($resp['pgrouting_ready']),
            'osm_roads_ready' => !empty($resp['osm_roads_ready']),
            'road_edges_count' => isset($resp['road_edges_count']) && is_numeric($resp['road_edges_count']) ? max(0, (int) $resp['road_edges_count']) : 0,
            'routing_engine' => isset($resp['routing_engine']) && is_string($resp['routing_engine']) ? (string) $resp['routing_engine'] : '',
            'data_version' => (string) ($resp['data_version'] ?? ''),
        ];
    } catch (Throwable $e) {
        return [
            'configured' => true,
            'status' => 'unreachable',
            'coverage_ready' => false,
            'routing_ready' => false,
            'pgrouting_ready' => false,
            'osm_roads_ready' => false,
            'road_edges_count' => 0,
            'routing_engine' => 'none',
            'data_version' => '',
            'error' => mb_substr($e->getMessage(), 0, 200, 'UTF-8'),
        ];
    }
}
