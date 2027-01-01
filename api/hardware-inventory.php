<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__) . '/modules/hardware-inventory/AssetBridge.php';
require_once dirname(__DIR__) . '/modules/hardware-inventory/Ingest.php';
require_once dirname(__DIR__) . '/modules/hardware-inventory/RateLimit.php';
require_once dirname(__DIR__) . '/modules/hardware-inventory/HardwareChanges.php';
require_once dirname(__DIR__) . '/modules/hardware-inventory/Schedule.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function hwi_reply(int $status, array $data): never
{
    http_response_code($status);
    if ($status === 429) header('Retry-After: 60');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// TrustedProxy.php keeps HWI_TRUSTED_PROXY_IPS compatibility and validates HTTP_X_REAL_IP.
require_once dirname(__DIR__) . '/modules/hardware-inventory/TrustedProxy.php';

function hwi_request_is_https(): bool
{
    return hwi_proxy_request_is_https($_SERVER);
}

function hwi_client_ip(): string
{
    return hwi_proxy_client_ip($_SERVER);
}

function hwi_security_log(string $event, string $agentUuid = ''): void
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $entry = [
        'event' => $event,
        'agent' => preg_match('/^[0-9a-f-]{36}$/i', $agentUuid) ? strtolower($agentUuid) : null,
        'source_ip_sha256' => hash('sha256', $ip),
        'occurred_at' => gmdate('c'),
    ];
    $line = '[hardware-inventory-security] ' . json_encode($entry, JSON_UNESCAPED_SLASHES);
    // ثبت به‌عنوان رویداد امنیتی (نه خطای PHP سامانه)، تا در لاگینگ
    // به SYS-PHP-001 گروه‌بندی و به‌عنوان «فاجعه» تشدید نشود.
    if (function_exists('system_log')) {
        system_log('warning', 'hardware-inventory', 'رویداد امنیتی سخت‌افزار: ' . $event, [
            'code' => 'SEC-ACL-001',
            'category' => 'security',
            'technical' => $line,
        ]);
    } elseif (function_exists('app_error_log')) {
        app_error_log($line);
    } else {
        error_log($line);
    }
}

/** Bound the decoded JSON tree independently of the HTTP body-size limit. */
function hwi_validate_payload_tree(mixed $value, int $depth, int &$nodes): ?string
{
    if ($depth > 32) return 'payload_nesting_too_deep';
    $nodes++;
    if ($nodes > 50000) return 'payload_too_complex';
    if (is_string($value)) {
        if (strlen($value) > 65536) return 'payload_string_too_long';
        if (str_contains($value, "\0")) return 'payload_string_contains_nul';
        return null;
    }
    if (is_float($value) && !is_finite($value)) return 'payload_number_invalid';
    if (is_array($value)) {
        if (count($value) > 10000) return 'payload_collection_too_large';
        foreach ($value as $key => $child) {
            if (is_string($key) && (strlen($key) > 128 || preg_match('/[\\x00-\\x1f\\x7f]/', $key))) return 'payload_key_invalid';
            $error = hwi_validate_payload_tree($child, $depth + 1, $nodes);
            if ($error !== null) return $error;
        }
    }
    return null;
}

// Agent credentials and inventory are never accepted over plaintext transport.
// Forwarded scheme headers count only when REMOTE_ADDR is a configured trusted proxy.
if (!hwi_request_is_https()) {
    hwi_security_log('agent_transport_insecure_rejected');
    hwi_reply(400, ['ok'=>false,'error'=>'https_required']);
}
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    header('Allow: POST');
    hwi_reply(405, ['ok'=>false,'error'=>'method_not_allowed']);
}

// Count HTTPS POST attempts before reading the body. There is deliberately no
// shared ingest transaction: a validation or authentication failure cannot undo it.
try {
    $pdo = db();
    $requestAllowed = hwi_count_ip_attempt($pdo, hwi_client_ip());
} catch (Throwable $error) {
    hwi_security_log('agent_ip_rate_limit_unavailable');
    hwi_reply(503, ['ok'=>false,'error'=>'rate_limit_unavailable']);
}
if (!$requestAllowed) {
    hwi_security_log('agent_ip_rate_limited');
    hwi_reply(429, ['ok'=>false,'error'=>'rate_limit_exceeded']);
}

$length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($length < 2 || $length > 8*1024*1024) hwi_reply(413, ['ok'=>false,'error'=>'payload_size_invalid']);
$raw = file_get_contents('php://input');
if (!is_string($raw) || $raw === '') hwi_reply(400, ['ok'=>false,'error'=>'empty_body']);
if (strlen($raw) > 8 * 1024 * 1024) hwi_reply(413, ['ok'=>false,'error'=>'payload_size_invalid']);

/* Decode as an object first: JSON arrays and scalar values are not inventory documents. */
try {
    $document = json_decode($raw, false, 64, JSON_THROW_ON_ERROR);
    $payload = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
} catch (JsonException) {
    hwi_reply(400, ['ok'=>false,'error'=>'json_invalid']);
}
if (!$document instanceof stdClass || !is_array($payload)) {
    hwi_reply(400, ['ok'=>false,'error'=>'json_object_required']);
}
$payloadNodes = 0;
$payloadTreeError = hwi_validate_payload_tree($payload, 0, $payloadNodes);
if ($payloadTreeError !== null) hwi_reply(422, ['ok'=>false,'error'=>$payloadTreeError]);
if (!isset($payload['schema_version']) || !is_int($payload['schema_version']) || $payload['schema_version'] !== 1) {
    hwi_reply(422, ['ok'=>false,'error'=>'unsupported_schema_version']);
}
$computerObject = $document->computer ?? null;
$computer = $payload['computer'] ?? null;
if (!($computerObject instanceof stdClass) || !is_array($computer)) hwi_reply(422, ['ok'=>false,'error'=>'computer_object_required']);
if (!isset($computer['hostname']) || !is_string($computer['hostname'])) hwi_reply(422, ['ok'=>false,'error'=>'hostname_required']);
$objectSections = ['operating_system','bios','directory'];
foreach ($objectSections as $section) {
    if (!(($document->{$section} ?? null) instanceof stdClass)) hwi_reply(422, ['ok'=>false,'error'=>$section.'_object_required']);
}
$arraySections = [
    'processors','motherboards','memory_modules','physical_disks','logical_disks',
    'network_adapters','graphics_adapters','monitors','display_monitors','printers',
    'pnp_devices','audio_devices','antivirus_products','network_interfaces','installed_software',
];
foreach ($arraySections as $section) {
    if (!isset($payload[$section]) || !is_array($payload[$section]) || !array_is_list($payload[$section])) {
        hwi_reply(422, ['ok'=>false,'error'=>$section.'_array_required']);
    }
    if (count($payload[$section]) > 10000) hwi_reply(422, ['ok'=>false,'error'=>$section.'_too_many_items']);
    foreach ($payload[$section] as $row) {
        if (!is_array($row) || array_is_list($row) || count($row) > 256) {
            hwi_reply(422, ['ok'=>false,'error'=>$section.'_items_must_be_objects']);
        }
    }
}
if (!isset($payload['user_profile_count']) || !is_int($payload['user_profile_count']) || $payload['user_profile_count'] < 0) {
    hwi_reply(422, ['ok'=>false,'error'=>'user_profile_count_invalid']);
}
$hostname = trim($computer['hostname']);
if ($hostname === '' || strlen($hostname) > 190 || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $hostname) !== 1) hwi_reply(422, ['ok'=>false,'error'=>'hostname_invalid']);
$capturedRaw = $payload['captured_at'] ?? null;
if (!is_string($capturedRaw) || $capturedRaw === '') hwi_reply(422, ['ok'=>false,'error'=>'captured_at_required']);
if (!preg_match('/^(\\d{4})-(\\d{2})-(\\d{2})T(\\d{2}):(\\d{2}):(\\d{2})(?:\\.\\d{1,7})?(Z|[+-](?:(?:0\\d|1[0-3]):[0-5]\\d|14:00))$/D', $capturedRaw, $timeParts)
    || !checkdate((int) $timeParts[2], (int) $timeParts[3], (int) $timeParts[1])
    || (int) $timeParts[4] > 23 || (int) $timeParts[5] > 59 || (int) $timeParts[6] > 59) {
    hwi_reply(422, ['ok'=>false,'error'=>'captured_at_invalid']);
}
try {
    $capturedDate = new DateTimeImmutable($capturedRaw);
} catch (Throwable) {
    hwi_reply(422, ['ok'=>false,'error'=>'captured_at_invalid']);
}
$capturedUnix = $capturedDate->getTimestamp();
if ($capturedUnix < time() - (90 * 86400) || $capturedUnix > time() + 300) {
    hwi_reply(422, ['ok'=>false,'error'=>'captured_at_out_of_range']);
}
$captured = $capturedDate->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
$machineGuidRaw = $computer['machine_guid'] ?? '';
if ($machineGuidRaw !== null && !is_string($machineGuidRaw)) hwi_reply(422, ['ok'=>false,'error'=>'machine_guid_invalid']);
$machineGuid = trim((string) ($machineGuidRaw ?? ''));
if (strlen($machineGuid) > 100) hwi_reply(422, ['ok'=>false,'error'=>'machine_guid_too_long']);
$assetTagRaw = $computer['asset_tag'] ?? '';
if ($assetTagRaw !== null && !is_string($assetTagRaw)) hwi_reply(422, ['ok'=>false,'error'=>'asset_tag_invalid']);
$assetTag = trim((string) ($assetTagRaw ?? ''));
if (strlen($assetTag) > 100) hwi_reply(422, ['ok'=>false,'error'=>'asset_tag_too_long']);

$agentUuid = trim((string) ($_SERVER['HTTP_X_AGENT_ID'] ?? ''));
$token = trim((string) ($_SERVER['HTTP_X_AGENT_TOKEN'] ?? ''));
$timestamp = trim((string) ($_SERVER['HTTP_X_AGENT_TIMESTAMP'] ?? ''));
$nonce = trim((string) ($_SERVER['HTTP_X_AGENT_NONCE'] ?? ''));
$signature = strtolower(trim((string) ($_SERVER['HTTP_X_AGENT_SIGNATURE'] ?? '')));
if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $agentUuid)
    || !preg_match('/^[A-Za-z0-9_-]{32,160}$/', $token)
    || !preg_match('/^\d{10}$/', $timestamp)
    || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $nonce)
    || !preg_match('/^[0-9a-f]{64}$/', $signature)) {
    hwi_security_log('agent_credentials_rejected', $agentUuid);
    hwi_reply(401, ['ok'=>false,'error'=>'agent_credentials_missing']);
}
if (abs(time() - (int) $timestamp) > 300) { hwi_security_log('agent_request_expired', $agentUuid); hwi_reply(401, ['ok'=>false,'error'=>'request_expired']); }

try {
    $pdo = db();
    $pdo->beginTransaction();

    /* OCS is the only accepted collector identity. Lock the device row so a
       disable/rotation cannot race an ingest request. Legacy Ticket Agent
       token_hash values in hardware_inventory_agents are never accepted here. */
    $find = $pdo->prepare('SELECT id,is_enabled FROM hardware_inventory_agents WHERE agent_uuid=? LIMIT 1 FOR UPDATE');
    $find->execute([$agentUuid]);
    $agent = $find->fetch(PDO::FETCH_ASSOC);
    if (!$agent || (int) $agent['is_enabled'] !== 1) {
        $pdo->rollBack();
        hwi_security_log('agent_authentication_rejected', $agentUuid);
        hwi_reply(401, ['ok'=>false,'error'=>'agent_unauthorized']);
    }

    $providedHash = hash('sha256', $token);
    $authKind = 'ocs_agent';
    $ocsCredentialQuery = $pdo->prepare('SELECT token_hash,is_enabled FROM hardware_inventory_ocs_credentials WHERE agent_id=? LIMIT 1 FOR UPDATE');
    $ocsCredentialQuery->execute([(int) $agent['id']]);
    $ocsCredential = $ocsCredentialQuery->fetch(PDO::FETCH_ASSOC);
    $tokenValid = is_array($ocsCredential)
        && (int) ($ocsCredential['is_enabled'] ?? 0) === 1
        && is_string($ocsCredential['token_hash'] ?? null)
        && hash_equals((string) $ocsCredential['token_hash'], $providedHash);
    if (!$tokenValid && is_array($ocsCredential) && (int) ($ocsCredential['is_enabled'] ?? 0) === 1) {
        $ocsPrevious = $pdo->prepare('SELECT token_hash FROM hardware_inventory_ocs_previous_tokens WHERE agent_id=? AND expires_at>NOW()');
        $ocsPrevious->execute([(int) $agent['id']]);
        foreach ($ocsPrevious->fetchAll(PDO::FETCH_COLUMN) as $previousHash) {
            if (is_string($previousHash) && hash_equals($previousHash, $providedHash)) {
                $tokenValid = true;
                break;
            }
        }
    }
    if (!$tokenValid) {
        $pdo->rollBack();
        hwi_security_log('agent_authentication_rejected', $agentUuid);
        hwi_reply(401, ['ok'=>false,'error'=>'agent_unauthorized']);
    }

    $signedMessage = $timestamp . "\n" . $nonce . "\n" . $raw;
    $expectedSignature = hash_hmac('sha256', $signedMessage, $token);
    if (!hash_equals($expectedSignature, $signature)) {
        $pdo->rollBack();
        hwi_security_log('agent_signature_rejected', $agentUuid);
        hwi_reply(401, ['ok'=>false,'error'=>'agent_signature_invalid']);
    }

    $agentId = (int) $agent['id'];
    /* Authenticated per-Agent limit; IP limit was already enforced before credential lookup. */
    if (hwi_rate_limit($pdo, 'agent', (string) $agentId, 120) === 0) {
        $pdo->commit();
        hwi_security_log('agent_rate_limited', $agentUuid);
        hwi_reply(429, ['ok'=>false,'error'=>'rate_limit_exceeded']);
    }

    $n = $pdo->prepare('INSERT INTO hardware_inventory_nonces(agent_id,nonce,seen_at) VALUES(?,?,NOW())');
    $n->execute([$agentId, $nonce]);
    $payloadHash = hash('sha256', $raw);
    $safeHostname = function_exists('mb_substr') ? mb_substr($hostname, 0, 190) : substr($hostname, 0, 190);
    // The computer list searches search_text only (migration 049); without this the
    // Agent path stored snapshots that no serial or software search could ever find.
    $searchText = hwi_ingest_search_text($payload);
    $hardwareStateSupported = hwi_hardware_state_supported($pdo);
    $previousSnapshotId = 0;
    $previousPayload = null;
    if ($hardwareStateSupported) {
        $previousQuery = $pdo->prepare("SELECT id,payload_json FROM hardware_inventory_snapshots WHERE agent_id=? AND hardware_state='approved' ORDER BY captured_at DESC,id DESC LIMIT 1");
    } else {
        $previousQuery = $pdo->prepare('SELECT id,payload_json FROM hardware_inventory_snapshots WHERE agent_id=? ORDER BY captured_at DESC,id DESC LIMIT 1');
    }
    $previousQuery->execute([$agentId]);
    $previousRow = $previousQuery->fetch(PDO::FETCH_ASSOC);
    if (is_array($previousRow)) {
        $previousSnapshotId = (int) ($previousRow['id'] ?? 0);
        $decodedPrevious = json_decode((string) ($previousRow['payload_json'] ?? ''), true);
        if (is_array($decodedPrevious)) $previousPayload = $decodedPrevious;
    }
    $hardwareChanges = $previousPayload !== null ? hwi_hardware_changes_between($previousPayload, $payload) : [];
    $agentBlocked = hwi_agent_is_blocked($pdo, $agentId);
    $snapshotState = ($hardwareStateSupported && $previousSnapshotId > 0 && $hardwareChanges !== [])
        ? ($agentBlocked ? 'blocked' : 'pending')
        : 'approved';

    if ($hardwareStateSupported) {
        $s = $pdo->prepare('INSERT INTO hardware_inventory_snapshots(agent_id,captured_at,payload_sha256,payload_json,search_text,hardware_state)
            VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id), captured_at=VALUES(captured_at), received_at=NOW(), search_text=VALUES(search_text), hardware_state=VALUES(hardware_state)');
        $s->execute([$agentId, $captured, $payloadHash, $raw, $searchText, $snapshotState]);
    } else {
        $s = $pdo->prepare('INSERT INTO hardware_inventory_snapshots(agent_id,captured_at,payload_sha256,payload_json,search_text)
            VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id), captured_at=VALUES(captured_at), received_at=NOW(), search_text=VALUES(search_text)');
        $s->execute([$agentId, $captured, $payloadHash, $raw, $searchText]);
    }
    $snapshotId = (int) $pdo->lastInsertId();

    $hardwareChangeId = 0;
    $hardwareChangeNew = false;
    $hardwareChangeSummary = '';
    if ($hardwareStateSupported) {
        if (in_array($snapshotState, ['pending', 'blocked'], true)) {
            $summary = hwi_hardware_change_summary($hardwareChanges);
            $hardwareChangeSummary = $summary;
            $changeHash = hwi_hardware_change_hash($hardwareChanges);
            $detailsJson = json_encode(['changes'=>$hardwareChanges, 'baseline_snapshot_id'=>$previousSnapshotId], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $openStatus = $snapshotState === 'blocked' ? 'blocked' : 'pending';
            $openQuery = $pdo->prepare('SELECT id,snapshot_id FROM hardware_inventory_changes WHERE agent_id=? AND status=? ORDER BY id DESC LIMIT 1 FOR UPDATE');
            $openQuery->execute([$agentId, $openStatus]);
            $openChange = $openQuery->fetch(PDO::FETCH_ASSOC);
            if (is_array($openChange)) {
                $hardwareChangeId = (int) $openChange['id'];
                $hardwareChangeNew = (int) ($openChange['snapshot_id'] ?? 0) !== $snapshotId;
                $pdo->prepare('UPDATE hardware_inventory_changes SET snapshot_id=?,baseline_snapshot_id=?,change_hash=?,summary=?,details_json=?,updated_at=NOW() WHERE id=?')
                    ->execute([$snapshotId, $previousSnapshotId, $changeHash, $summary, is_string($detailsJson) ? $detailsJson : '{}', $hardwareChangeId]);
            } else {
                $pdo->prepare('INSERT INTO hardware_inventory_changes(agent_id,snapshot_id,baseline_snapshot_id,change_hash,summary,details_json,status) VALUES(?,?,?,?,?,?,?)')
                    ->execute([$agentId, $snapshotId, $previousSnapshotId, $changeHash, $summary, is_string($detailsJson) ? $detailsJson : '{}', $openStatus]);
                $hardwareChangeId = (int) $pdo->lastInsertId();
                $hardwareChangeNew = true;
            }
        } elseif ($hardwareChanges === []) {
            $pdo->prepare("UPDATE hardware_inventory_changes SET status='superseded',decided_at=NOW(),decision_note=? WHERE agent_id=? AND status='pending'")
                ->execute(['سخت‌افزار به وضعیت تأییدشدهٔ قبلی برگشت.', $agentId]);
        }
    }

    $u = $pdo->prepare("UPDATE hardware_inventory_agents SET hostname=?,machine_guid=NULLIF(?,''),asset_tag=COALESCE(NULLIF(asset_tag,''),NULLIF(?,'')),last_seen_at=NOW() WHERE id=?");
    $u->execute([$safeHostname, $machineGuid, $assetTag, $agentId]);
    $pdo->prepare('UPDATE hardware_inventory_ocs_credentials SET last_seen_at=NOW() WHERE agent_id=?')->execute([$agentId]);

    $eventType = 'snapshot_received_ocs';
    $event = $pdo->prepare('INSERT INTO hardware_inventory_events(agent_id,event_uuid,event_type,occurred_at,payload_json) VALUES(?,?,?,?,?)');
    $event->execute([$agentId, sprintf('%04x%04x-%04x-4%03x-%04x-%04x%04x%04x', random_int(0,65535), random_int(0,65535), random_int(0,65535), random_int(0,4095), random_int(0,16383)|32768, random_int(0,65535), random_int(0,65535), random_int(0,65535)), $eventType, date('Y-m-d H:i:s'), json_encode(['snapshot_id'=>$snapshotId,'payload_sha256'=>$payloadHash,'hardware_state'=>$snapshotState], JSON_UNESCAPED_SLASHES)]);
    if ($hardwareChangeId > 0 && $hardwareChangeNew) {
        $changeEventType = $snapshotState === 'blocked' ? 'hardware_change_blocked_ingest' : 'hardware_change_pending';
        $event->execute([$agentId, sprintf('%04x%04x-%04x-4%03x-%04x-%04x%04x%04x', random_int(0,65535), random_int(0,65535), random_int(0,65535), random_int(0,4095), random_int(0,16383)|32768, random_int(0,65535), random_int(0,65535), random_int(0,65535)), $changeEventType, date('Y-m-d H:i:s'), json_encode(['change_id'=>$hardwareChangeId,'snapshot_id'=>$snapshotId,'summary'=>$hardwareChangeSummary], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    }
    $pdo->commit();

    /* Keep Request Center's «سیستم مرتبط» list current; never fail the ingest for it. */
    try { hwi_assets_sync_payload($pdo, $payload); } catch (Throwable) {}

    $effectiveInterval = hwi_agent_scan_interval($pdo, $agentId);
    hwi_reply(200, ['ok'=>true,'acknowledged'=>true,'snapshot_id'=>$snapshotId,'payload_sha256'=>$payloadHash,'scan_interval_days'=>$effectiveInterval,'hardware_change_pending'=>$snapshotState === 'pending','hardware_state'=>$snapshotState,'blocked'=>$agentBlocked]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    if ($e instanceof PDOException && (string) $e->getCode() === '23000') hwi_reply(409, ['ok'=>false,'error'=>'nonce_replayed']);
    hwi_security_log('agent_ingest_failed');
    if (function_exists('app_error_log')) app_error_log('[hardware-inventory] ingest failed (' . get_class($e) . ').');
    hwi_reply(500, ['ok'=>false,'error'=>'ingest_failed']);
}
