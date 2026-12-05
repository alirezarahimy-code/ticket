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

function fleet_geo_configured(): bool
{
    return (bool) cfg('fleet_geo.enabled', false)
        && trim((string) cfg('fleet_geo.base_url', '')) !== ''
        && strlen((string) cfg('fleet_geo.hmac_secret', '')) >= 32;
}

function fleet_geo_base_url(): string
{
    $base = rtrim(trim((string) cfg('fleet_geo.base_url', '')), '/');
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
    if (count(array_unique($validated)) !== count($validated)) {
        throw new RuntimeException('یک نقطه مکانی در فهرست توقف‌ها تکرار شده است.');
    }
    return $validated;
}

function fleet_geo_signed_headers(string $method, string $target, string $body): array
{
    $secret = (string) cfg('fleet_geo.hmac_secret', '');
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
        'Accept: application/json',
        'Content-Type: application/json; charset=utf-8',
    ];
}

function fleet_geo_request(string $method, string $pathAndQuery, ?array $payload = null): array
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
    $headers = fleet_geo_signed_headers($method, $pathAndQuery, $body);
    $handle = curl_init($url);
    if ($handle === false) {
        throw new RuntimeException('ایجاد اتصال به سرویس مکانی ممکن نشد.');
    }

    $connectTimeout = max(1, min(10, (int) cfg('fleet_geo.connect_timeout', 2)));
    $timeout = max($connectTimeout, min(30, (int) cfg('fleet_geo.timeout', 8)));
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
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
    ]);
    if ($method === 'POST') {
        curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
    }

    $responseBody = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $contentType = strtolower((string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE));
    $curlError = curl_errno($handle);
    curl_close($handle);

    if ($responseBody === false || $curlError !== 0) {
        throw new RuntimeException('ارتباط با سرویس مکانی برقرار نشد یا زمان پاسخ به پایان رسید.');
    }
    if (strlen((string) $responseBody) > 2_000_000) {
        throw new RuntimeException('پاسخ سرویس مکانی از اندازه مجاز بزرگ‌تر است.');
    }
    if ($status < 200 || $status >= 300) {
        throw new RuntimeException($status === 404
            ? 'سرویس مکانی مسیر درخواستی را ارائه نمی‌کند.'
            : 'سرویس مکانی درخواست را نپذیرفت. وضعیت HTTP: ' . $status);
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

function fleet_geo_search(string $query, int $limit = 20): array
{
    $query = trim($query);
    if ($query === '' || mb_strlen($query, 'UTF-8') > 160) {
        throw new RuntimeException('عبارت جست‌وجوی مکان خالی یا بیش از حد طولانی است.');
    }
    $limit = max(1, min(25, $limit));
    return fleet_geo_request('GET', '/internal/fleet/v1/places/search?' . http_build_query([
        'q' => $query,
        'limit' => $limit,
    ], '', '&', PHP_QUERY_RFC3986));
}

function fleet_geo_resolve(array $geoRefs): array
{
    return fleet_geo_request('POST', '/internal/fleet/v1/places/resolve', [
        'geo_refs' => fleet_geo_validate_refs($geoRefs),
    ]);
}

function fleet_geo_route_vehicle(array $geoRefs, string $profile = 'auto'): array
{
    if (!in_array($profile, ['auto', 'bus', 'truck'], true)) {
        throw new RuntimeException('پروفایل مسیریابی خودرو معتبر نیست.');
    }
    return fleet_geo_request('POST', '/internal/fleet/v1/route/vehicle', [
        'geo_refs' => fleet_geo_validate_refs($geoRefs, 12),
        'profile' => $profile,
    ]);
}
