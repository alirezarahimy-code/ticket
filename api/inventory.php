<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/asset-names.php';

require dirname(__DIR__) . '/bootstrap.php';
require dirname(__DIR__) . '/inventory.php';
require dirname(__DIR__) . '/asset-profile.php';

header('Content-Type: application/json; charset=utf-8');

function inventory_api_response(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function inventory_api_text(mixed $value, int $maxLength = 255): string
{
    $value = trim((string) $value);
    return function_exists('mb_substr') ? mb_substr($value, 0, $maxLength) : substr($value, 0, $maxLength);
}

function inventory_api_json(mixed $value): string
{
    $json = json_encode(is_array($value) ? $value : [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return $json === false ? '[]' : $json;
}

function inventory_api_asset_tag(array $payload): string
{
    $provided = inventory_api_text($payload['asset_tag'] ?? '', 100);
    if ($provided !== '') {
        $provided = strtoupper((string) preg_replace('/[^A-Za-z0-9_-]/', '-', $provided));
        if ($provided !== '') {
            return $provided;
        }
    }
    $hostname = inventory_api_text($payload['hostname'] ?? 'UNKNOWN', 60);
    $hostname = strtoupper((string) preg_replace('/[^A-Za-z0-9_-]/', '-', $hostname));
    $fingerprint = implode('|', [
        inventory_api_text($payload['serial_number'] ?? ''),
        inventory_api_text($payload['mac_address'] ?? ''),
        $hostname,
    ]);
    return substr('CLIENT-' . ($hostname !== '' ? $hostname : 'UNKNOWN') . '-' . strtoupper(substr(hash('sha256', $fingerprint), 0, 10)), 0, 100);
}

function inventory_api_manual_fields(array $existing): array
{
    $manual = is_array($existing['manual_entries'] ?? null) ? $existing['manual_entries'] : [];
    if ($manual !== []) {
        return $manual;
    }
    foreach (['printers', 'scanners', 'monitors', 'case', 'mouse', 'keyboard'] as $key) {
        if (array_key_exists($key, $existing)) {
            $manual[$key] = $existing[$key];
        }
    }
    return $manual;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    inventory_api_response(405, ['ok' => false, 'error' => 'فقط درخواست POST مجاز است.']);
}

$expectedToken = (string) cfg('security.inventory_token', '');
$providedToken = (string) ($_SERVER['HTTP_X_INVENTORY_TOKEN'] ?? '');
if ($expectedToken === '' || $providedToken === '' || !hash_equals($expectedToken, $providedToken)) {
    inventory_api_response(401, ['ok' => false, 'error' => 'توکن Inventory معتبر نیست.']);
}

$contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($contentLength > 5 * 1024 * 1024) {
    inventory_api_response(413, ['ok' => false, 'error' => 'حجم اطلاعات Inventory بیش از حد مجاز است.']);
}

$raw = file_get_contents('php://input');
$raw = function_exists('fa_digits_normalize_digits') ? fa_digits_normalize_digits((string) $raw) : $raw;
$payload = json_decode(is_string($raw) ? $raw : '', true);
if (!is_array($payload)) {
    inventory_api_response(400, ['ok' => false, 'error' => 'بدنه JSON معتبر نیست.']);
}

$hostname = inventory_api_text($payload['hostname'] ?? '', 190);
if ($hostname === '') {
    inventory_api_response(422, ['ok' => false, 'error' => 'نام سیستم الزامی است.']);
}
if (inventory_hardware_score($payload) === 0) {
    inventory_api_response(422, ['ok' => false, 'error' => 'درخواست دریافت شد، اما هیچ ردیف سخت‌افزاری قابل‌استفاده‌ای ندارد؛ روی کلاینت دسترسی WMI/CIM و اجرای اسکریپت را بررسی کنید.']);
}

$assetTag = inventory_api_asset_tag($payload);
$receivedPayload = $payload;
/* ۱.۶۳.۱-r19 — هویت دستگاه پیش از asset_tag پرسیده می‌شود.
 *
 * چرا: asset_tag برای همهٔ کلاینت‌های ویندوزی یکسان است (CLIENT-<ip> یا
 * ثابت)، پس جست‌وجو با آن می‌توانست رکورد سیستم دیگری را برگرداند و
 * دستگاه واقعی رکورد تازه بسازد. ترتیب تازه: سریال ← MAC ← نام ← تگ.
 */
$existing = false;
$resolved = 0;
$boundAssetId = max(0, (int) ($payload['asset_id'] ?? 0));
if ($boundAssetId > 0) {
    $boundQuery = db()->prepare('SELECT * FROM assets WHERE id = ? LIMIT 1');
    $boundQuery->execute([$boundAssetId]);
    $existing = $boundQuery->fetch();
    $tagMatches = $existing && strcasecmp(trim((string) ($existing['asset_tag'] ?? '')), $assetTag) === 0;
    $hostMatches = $existing && strcasecmp(trim((string) ($existing['hostname'] ?? '')), $hostname) === 0;
    $serialMatches = $existing && trim((string) ($payload['serial_number'] ?? '')) !== ''
        && strcasecmp(trim((string) ($existing['serial_number'] ?? '')), trim((string) $payload['serial_number'])) === 0;
    $normalizeMac = static function ($value): string {
        return strtoupper((string) preg_replace('/[^A-Fa-f0-9]/', '', (string) $value));
    };
    $macMatches = $existing && $normalizeMac($payload['mac_address'] ?? '') !== ''
        && $normalizeMac($existing['mac_address'] ?? '') === $normalizeMac($payload['mac_address'] ?? '');
    if (!$existing || !$tagMatches || !$hostMatches || (!$serialMatches && !$macMatches)) {
        inventory_api_response(409, ['ok' => false, 'error' => 'شناسه شناسنامه مقیدشده با هویت دستگاه تطبیق ندارد؛ ثبت متوقف شد.']);
    }
    $resolved = $boundAssetId;
} else {
    if (function_exists('asset_resolve_by_machine')) {
        $byMachine = asset_resolve_by_machine($hostname, $payload['serial_number'] ?? null, $payload['mac_address'] ?? null);
        $resolved = (int) ($byMachine['id'] ?? 0);
    }
    if ($resolved > 0) {
        $refetch = db()->prepare('SELECT * FROM assets WHERE id = ? LIMIT 1');
        $refetch->execute([$resolved]);
        $existing = $refetch->fetch();
    }
    if (!$existing) {
        $assetQuery = db()->prepare('SELECT * FROM assets WHERE asset_tag = ? LIMIT 1');
        $assetQuery->execute([$assetTag]);
        $existing = $assetQuery->fetch();
    }
    if (!$existing) {
        $resolved = asset_resolve_id($hostname, null, $payload['serial_number'] ?? null);
        if ($resolved > 0) {
            $refetch = db()->prepare('SELECT * FROM assets WHERE id = ? LIMIT 1');
            $refetch->execute([$resolved]);
            $existing = $refetch->fetch();
        }
    }
}
$existingId = 0;
$existingPeripherals = [];
$previousStatus = [];
if ($existing) {
    $existingId = (int) $existing['id'];
    $existingPeripherals = json_decode((string) ($existing['peripherals_json'] ?? ''), true) ?: [];
    $previous = inventory_saved_asset_snapshot($existing);
    $previousStatus = $previous['collection_status'] ?? [];
    $payload = inventory_merge_missing_values($payload, $previous);
    if ((int) ($payload['memory_mb'] ?? 0) <= 0 && (int) ($previous['memory_mb'] ?? 0) > 0) {
        $payload['memory_mb'] = (int) $previous['memory_mb'];
    }
}
$payload = inventory_apply_collection_status_metadata($payload, $previousStatus, 'agent');

$domainUsername = inventory_api_text($payload['domain_username'] ?? '', 190);
$ownerId = null;
$departmentId = null;
if ($domainUsername !== '') {
    $ownerQuery = db()->prepare('SELECT id, department_id FROM users WHERE username = ? AND is_active = 1 LIMIT 1');
    $ownerQuery->execute([$domainUsername]);
    $owner = $ownerQuery->fetch();
    if ($owner) {
        $ownerId = (int) $owner['id'];
        $departmentId = $owner['department_id'] !== null ? (int) $owner['department_id'] : null;
    }
}

$peripherals = is_array($payload['peripherals'] ?? null) ? $payload['peripherals'] : [];
$hardware = is_array($payload['hardware'] ?? null) ? $payload['hardware'] : [];
$operatingSystem = is_array($hardware['operating_system'] ?? null) ? $hardware['operating_system'] : [];
$manufacturer = inventory_api_text($payload['manufacturer'] ?? ($hardware['manufacturer'] ?? ''), 190);
$model = inventory_api_text($payload['model'] ?? ($hardware['model'] ?? ''), 190);
$osArchitecture = inventory_api_text($payload['os_architecture'] ?? ($operatingSystem['OSArchitecture'] ?? ''), 40);
$osSerial = inventory_api_text($payload['os_serial'] ?? '', 190);
$manual = inventory_api_manual_fields($existingPeripherals);
if ($manual !== []) {
    $peripherals['manual_entries'] = $manual;
    $payload['peripherals'] = $peripherals;
}

$values = [
    $hostname,
    inventory_api_text($payload['serial_number'] ?? '', 190),
    inventory_api_text($payload['computer_type'] ?? '', 100),
    $manufacturer,
    $model,
    $ownerId,
    $departmentId,
    inventory_api_text($payload['operating_system'] ?? '', 255),
    $osArchitecture,
    $osSerial,
    inventory_api_text($payload['ip_address'] ?? '', 100),
    inventory_api_text($payload['mac_address'] ?? '', 100),
    inventory_api_text($payload['cpu'] ?? '', 255),
    max(0, (int) ($payload['memory_mb'] ?? 0)),
    inventory_api_json($payload['disks'] ?? []),
    inventory_api_json($payload['software'] ?? []),
    inventory_api_json($hardware),
    inventory_api_json($peripherals),
    $domainUsername,
    inventory_api_text($payload['antivirus'] ?? '', 255),
];

/** @var PDO|null $pdo */
$pdo = null;
try {
    $pdo = db();
    asset_profile_ensure_schema();
    $pdo->beginTransaction();
    if ($existingId > 0) {
        db()->prepare('UPDATE assets SET hostname = ?, serial_number = ?, computer_type = ?, manufacturer = ?, model = ?, owner_user_id = COALESCE(?, owner_user_id), department_id = COALESCE(?, department_id), operating_system = ?, os_architecture = ?, os_serial = ?, ip_address = ?, mac_address = ?, cpu = ?, memory_mb = ?, disks_json = ?, software_json = ?, hardware_json = ?, peripherals_json = ?, domain_username = ?, antivirus = ?, source = "agent", last_inventory_at = NOW() WHERE id = ?')->execute([...$values, $existingId]);
        $assetId = $existingId;
    } else {
        db()->prepare('INSERT INTO assets (asset_tag, hostname, hostname_key, serial_number, computer_type, manufacturer, model, owner_user_id, department_id, operating_system, os_architecture, os_serial, ip_address, mac_address, cpu, memory_mb, disks_json, software_json, hardware_json, peripherals_json, domain_username, antivirus, source, last_inventory_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "agent", NOW())')->execute(inventory_asset_insert_params($assetTag, $values));
        $assetId = (int) db()->lastInsertId();
    }
    if (function_exists('asset_sync_identity_key')) { asset_sync_identity_key($assetId); }
    sync_inventory_rows($assetId, $payload, 'agent');
    asset_profile_apply_auto($assetId, asset_profile_auto_values($payload), 0, false);
    $snapshot = $receivedPayload;
    $snapshot['asset_tag'] = $assetTag;
    $snapshot['received_at'] = date('c');
    db()->prepare('INSERT INTO asset_inventory_history (asset_id, snapshot_json, collected_by) VALUES (?, ?, NULL)')->execute([$assetId, inventory_api_json($snapshot)]);
    activity_log(['action_code' => 'agent_inventory_collected', 'module' => 'api', 'target_type' => 'asset', 'target_id' => $assetId, 'target_label' => $assetTag, 'meta' => ['hostname' => $hostname]]);
    record_asset_history($assetId, 'inventory_collected', 'برداشت خودکار Inventory کلاینت', null, null, 'اطلاعات Agent کلاینت به‌روزرسانی شد.');
    $pdo->commit();
} catch (Throwable $exception) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    app_error_log('[inventory-api] save failed: ' . $exception->getMessage());
    inventory_api_response(500, ['ok' => false, 'error' => 'ذخیره Inventory انجام نشد.']);
}

inventory_api_response(200, [
    'ok' => true,
    'asset_id' => $assetId,
    'asset_tag' => $assetTag,
    'owner_matched' => $ownerId !== null,
]);
