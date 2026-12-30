<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';
require dirname(__DIR__) . '/inventory.php';
require dirname(__DIR__) . '/asset-profile.php';
require dirname(__DIR__) . '/adapters/ocs-adapter.php';

header('Content-Type: application/json; charset=utf-8');

function ocs_api_reply(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Per-device file-backed rate limiter; shared storage is required for multi-node deployments. */
function ocs_api_rate_allowed(string $deviceId, int $limit = 12, int $windowSeconds = 600): bool
{
    $directory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'ticket-ocs-rate-v1';
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        return false;
    }
    $path = $directory . DIRECTORY_SEPARATOR . hash('sha256', $deviceId) . '.json';
    $handle = @fopen($path, 'c+');
    if ($handle === false) {
        return false;
    }
    try {
        if (!flock($handle, LOCK_EX)) {
            return false;
        }
        $raw = stream_get_contents($handle);
        $times = json_decode(is_string($raw) ? $raw : '', true);
        if (!is_array($times)) {
            $times = [];
        }
        $cutoff = time() - $windowSeconds;
        $times = array_values(array_filter($times, static fn ($value): bool => is_int($value) && $value >= $cutoff));
        if (count($times) >= $limit) {
            return false;
        }
        $times[] = time();
        rewind($handle);
        ftruncate($handle, 0);
        fwrite($handle, json_encode($times));
        fflush($handle);
        return true;
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    ocs_api_reply(405, ['ok' => false, 'error' => 'فقط درخواست POST مجاز است.']);
}

$contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($contentLength <= 0 || $contentLength > 5 * 1024 * 1024) {
    ocs_api_reply(413, ['ok' => false, 'error' => 'حجم XML خالی یا بیش از حد مجاز است.']);
}

$deviceId = trim((string) ($_SERVER['HTTP_X_OCS_DEVICE'] ?? ''));
$timestamp = trim((string) ($_SERVER['HTTP_X_OCS_TIMESTAMP'] ?? ''));
$nonce = strtolower(trim((string) ($_SERVER['HTTP_X_OCS_NONCE'] ?? '')));
$signature = strtolower(trim((string) ($_SERVER['HTTP_X_OCS_SIGNATURE'] ?? '')));
if ($deviceId === '' || strlen($deviceId) > 128 || preg_match('/^[A-Za-z0-9._:-]+$/', $deviceId) !== 1
    || !ctype_digit($timestamp) || preg_match('/^[a-f0-9]{32}$/', $nonce) !== 1
    || preg_match('/^[a-f0-9]{64}$/', $signature) !== 1) {
    ocs_api_reply(401, ['ok' => false, 'error' => 'سرآیندهای احراز هویت OCS معتبر نیستند.']);
}

$issuedAt = (int) $timestamp;
if (abs(time() - $issuedAt) > 300) {
    ocs_api_reply(401, ['ok' => false, 'error' => 'زمان درخواست خارج از بازه مجاز است.']);
}

$deviceSecrets = cfg('security.ocs_device_secrets', []);
if (is_string($deviceSecrets)) {
    $decodedSecrets = json_decode($deviceSecrets, true);
    $deviceSecrets = is_array($decodedSecrets) ? $decodedSecrets : [];
}
$secret = is_array($deviceSecrets) ? (string) ($deviceSecrets[$deviceId] ?? '') : '';
if ($secret === '') {
    ocs_api_reply(401, ['ok' => false, 'error' => 'دستگاه مجاز یا کلید اختصاصی آن تعریف نشده است.']);
}

$body = file_get_contents('php://input');
if (!is_string($body) || $body === '' || strlen($body) > 5 * 1024 * 1024) {
    ocs_api_reply(400, ['ok' => false, 'error' => 'بدنه XML قابل خواندن نیست.']);
}
$bodyHash = hash('sha256', $body);
$canonical = $deviceId . "\n" . $timestamp . "\n" . $nonce . "\n" . $bodyHash;
$expected = hash_hmac('sha256', $canonical, $secret);
if (!hash_equals($expected, $signature)) {
    ocs_api_reply(401, ['ok' => false, 'error' => 'امضای درخواست معتبر نیست.']);
}

if (!ocs_api_rate_allowed($deviceId)) {
    header('Retry-After: 600');
    ocs_api_reply(429, ['ok' => false, 'error' => 'تعداد درخواست‌های این دستگاه در بازه زمانی مجاز بیش از حد است.']);
}

/* Atomic one-time nonce reservation prevents replay on a single application host. */
$nonceDirectory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'ticket-ocs-nonce-v1';
if (!is_dir($nonceDirectory) && !@mkdir($nonceDirectory, 0700, true) && !is_dir($nonceDirectory)) {
    ocs_api_reply(503, ['ok' => false, 'error' => 'ذخیره‌ساز ضدتکرار درخواست در دسترس نیست.']);
}
$noncePath = $nonceDirectory . DIRECTORY_SEPARATOR . hash('sha256', $deviceId . '|' . $nonce) . '.nonce';
$nonceHandle = @fopen($noncePath, 'x');
if ($nonceHandle === false) {
    ocs_api_reply(409, ['ok' => false, 'error' => 'این درخواست قبلاً دریافت شده است.']);
}
fwrite($nonceHandle, (string) $issuedAt);
fclose($nonceHandle);

/* Best-effort cleanup; timestamp validation remains the primary replay boundary. */
if (random_int(1, 50) === 1) {
    foreach (glob($nonceDirectory . DIRECTORY_SEPARATOR . '*.nonce') ?: [] as $oldNonce) {
        if (is_file($oldNonce) && filemtime($oldNonce) < time() - 900) {
            @unlink($oldNonce);
        }
    }
}

try {
    $result = ocs_inventory_parse_xml($body);
} catch (Throwable $exception) {
    app_error_log('[ocs-adapter] XML rejected: ' . $exception->getMessage());
    ocs_api_reply(422, ['ok' => false, 'error' => 'ساختار XML پذیرفته نشد.']);
}

$payload = $result['inventory'];
$hardwareScore = inventory_hardware_score($payload);
if ($hardwareScore < 3) {
    ocs_api_reply(422, ['ok' => false, 'error' => 'اطلاعات سخت‌افزاری کافی برای ساخت Snapshot وجود ندارد.']);
}

/* A signing key proves who sent the XML; this binding proves which asset it may update. */
$deviceBindings = cfg('security.ocs_device_bindings', []);
if (is_string($deviceBindings)) {
    $decodedBindings = json_decode($deviceBindings, true);
    $deviceBindings = is_array($decodedBindings) ? $decodedBindings : [];
}
$binding = is_array($deviceBindings) ? ($deviceBindings[$deviceId] ?? null) : null;
if (!is_array($binding)) {
    ocs_api_reply(403, ['ok' => false, 'error' => 'برای این دستگاه اتصال صریح به شناسنامه تعریف نشده است.']);
}
$expectedHostname = trim((string) ($binding['hostname'] ?? ''));
$expectedAssetTag = trim((string) ($binding['asset_tag'] ?? ''));
if ($expectedAssetTag === '' || preg_match('/^[A-Za-z0-9_-]{1,100}$/', $expectedAssetTag) !== 1) {
    ocs_api_reply(403, ['ok' => false, 'error' => 'قالب شماره شناسنامه در اتصال دستگاه معتبر نیست.']);
}

/* Resolve the configured tag to one existing asset before forwarding anything.
 * This prevents a typo or stale binding from silently creating a new asset. */
$boundAssetQuery = db()->prepare('SELECT id, asset_tag, hostname, serial_number, mac_address FROM assets WHERE UPPER(TRIM(asset_tag)) = UPPER(TRIM(?)) ORDER BY id ASC LIMIT 2');
$boundAssetQuery->execute([$expectedAssetTag]);
$boundAssets = $boundAssetQuery->fetchAll(PDO::FETCH_ASSOC);
if (count($boundAssets) !== 1) {
    ocs_api_reply(409, ['ok' => false, 'error' => 'تگ شناسنامه باید دقیقاً به یک رکورد موجود متصل باشد.']);
}
$boundAsset = $boundAssets[0];
$boundAssetId = (int) ($boundAsset['id'] ?? 0);
$storedHostname = trim((string) ($boundAsset['hostname'] ?? ''));
$storedSerial = trim((string) ($boundAsset['serial_number'] ?? ''));
$storedMac = strtoupper(preg_replace('/[^A-Fa-f0-9]/', '', (string) ($boundAsset['mac_address'] ?? '')) ?? '');
$configuredMac = strtoupper(preg_replace('/[^A-Fa-f0-9]/', '', (string) ($binding['mac_address'] ?? '')) ?? '');
if ($boundAssetId <= 0 || strcasecmp($storedHostname, $expectedHostname) !== 0
    || ($expectedSerial !== '' && strcasecmp($storedSerial, $expectedSerial) !== 0)
    || ($configuredMac !== '' && $storedMac !== $configuredMac)) {
    ocs_api_reply(409, ['ok' => false, 'error' => 'اتصال تنظیم‌شده با هویت رکورد موجود در شناسنامه یکسان نیست.']);
}
$expectedSerial = trim((string) ($binding['serial_number'] ?? ''));
$expectedMac = strtoupper(preg_replace('/[^A-Fa-f0-9]/', '', (string) ($binding['mac_address'] ?? '')) ?? '');
$actualHostname = trim((string) ($result['metadata']['hostname'] ?? ''));
$actualSerial = trim((string) ($payload['serial_number'] ?? ''));
$actualMac = strtoupper(preg_replace('/[^A-Fa-f0-9]/', '', (string) ($payload['mac_address'] ?? '')) ?? '');
$hasStrongIdentity = $expectedSerial !== '' || $expectedMac !== '';
if ($expectedHostname === '' || $expectedAssetTag === '' || !$hasStrongIdentity
    || strcasecmp($expectedHostname, $actualHostname) !== 0
    || ($expectedSerial !== '' && strcasecmp($expectedSerial, $actualSerial) !== 0)
    || ($expectedMac !== '' && $expectedMac !== $actualMac)) {
    ocs_api_reply(409, ['ok' => false, 'error' => 'هویت XML با اتصال ثبت‌شده دستگاه تطبیق ندارد؛ Snapshot قرنطینه شد.']);
}
$payload['asset_tag'] = $expectedAssetTag;
$payload['asset_id'] = $boundAssetId;

ocs_api_reply(200, [
    'ok' => true,
    'device_id' => $deviceId,
    'hostname' => (string) ($result['metadata']['hostname'] ?? ''),
    'payload' => $payload,
    'metadata' => $result['metadata'],
]);
