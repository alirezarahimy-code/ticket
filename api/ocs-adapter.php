<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__) . '/modules/hardware-inventory/OcsXmlAdapter.php';
require_once dirname(__DIR__) . '/modules/hardware-inventory/TrustedProxy.php';
require_once dirname(__DIR__) . '/modules/hardware-inventory/RateLimit.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function hwi_ocs_reply(int $status, array $data): never
{
    http_response_code($status);
    if ($status === 429) header('Retry-After: 60');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function hwi_ocs_security_log(string $event, string $agentUuid = ''): void
{
    $entry = [
        'event' => $event,
        'agent' => preg_match('/^[0-9a-f-]{36}$/i', $agentUuid) ? strtolower($agentUuid) : null,
        'source_ip_sha256' => hash('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown')),
        'occurred_at' => gmdate('c'),
    ];
    $line = '[hardware-inventory-ocs-security] ' . json_encode($entry, JSON_UNESCAPED_SLASHES);
    if (function_exists('app_error_log')) app_error_log($line); else error_log($line);
}

if (!hwi_proxy_request_is_https($_SERVER)) {
    hwi_ocs_security_log('ocs_transport_insecure_rejected');
    hwi_ocs_reply(400, ['ok'=>false,'error'=>'https_required']);
}
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    header('Allow: POST');
    hwi_ocs_reply(405, ['ok'=>false,'error'=>'method_not_allowed']);
}

try {
    $pdo = db();
    $ip = hwi_proxy_client_ip($_SERVER);
    if (!hwi_count_ip_attempt($pdo, $ip)) hwi_ocs_reply(429, ['ok'=>false,'error'=>'rate_limit_exceeded']);
} catch (Throwable $e) {
    if (function_exists('app_error_log')) app_error_log('[hardware-inventory-ocs] IP accounting failed (' . get_class($e) . ').');
    hwi_ocs_reply(503, ['ok'=>false,'error'=>'rate_limit_unavailable']);
}

$length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($length < 2 || $length > 8 * 1024 * 1024) hwi_ocs_reply(413, ['ok'=>false,'error'=>'xml_size_invalid']);
$raw = file_get_contents('php://input');
if (!is_string($raw) || $raw === '' || strlen($raw) > 8 * 1024 * 1024) hwi_ocs_reply(400, ['ok'=>false,'error'=>'empty_body']);

$agentUuid = strtolower(trim((string) ($_SERVER['HTTP_X_AGENT_ID'] ?? '')));
$token = trim((string) ($_SERVER['HTTP_X_AGENT_TOKEN'] ?? ''));
$timestamp = trim((string) ($_SERVER['HTTP_X_AGENT_TIMESTAMP'] ?? ''));
$nonce = strtolower(trim((string) ($_SERVER['HTTP_X_AGENT_NONCE'] ?? '')));
$signature = strtolower(trim((string) ($_SERVER['HTTP_X_AGENT_SIGNATURE'] ?? '')));
$uuidPattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';
if (!preg_match($uuidPattern, $agentUuid)
    || !preg_match('/^[A-Za-z0-9_-]{32,160}$/', $token)
    || !preg_match('/^\d{10}$/', $timestamp)
    || !preg_match($uuidPattern, $nonce)
    || !preg_match('/^[0-9a-f]{64}$/', $signature)) {
    hwi_ocs_security_log('ocs_credentials_rejected', $agentUuid);
    hwi_ocs_reply(401, ['ok'=>false,'error'=>'agent_credentials_missing']);
}
if (abs(time() - (int) $timestamp) > 300) {
    hwi_ocs_security_log('ocs_request_expired', $agentUuid);
    hwi_ocs_reply(401, ['ok'=>false,'error'=>'request_expired']);
}

try {
    $pdo->beginTransaction();
    $find = $pdo->prepare('SELECT id,hostname,is_enabled FROM hardware_inventory_agents WHERE agent_uuid=? LIMIT 1 FOR UPDATE');
    $find->execute([$agentUuid]);
    $agent = $find->fetch(PDO::FETCH_ASSOC);
    if (!$agent || (int) ($agent['is_enabled'] ?? 0) !== 1) {
        $pdo->rollBack();
        hwi_ocs_security_log('ocs_agent_rejected', $agentUuid);
        hwi_ocs_reply(401, ['ok'=>false,'error'=>'agent_unauthorized']);
    }

    // OCS uses its own credential row; it must never rotate or impersonate the
    // existing x64 Ticket Agent token for the same computer.
    $providedHash = hash('sha256', $token);
    $credentialQuery = $pdo->prepare('SELECT token_hash,is_enabled FROM hardware_inventory_ocs_credentials WHERE agent_id=? LIMIT 1 FOR UPDATE');
    $credentialQuery->execute([(int) $agent['id']]);
    $ocsCredential = $credentialQuery->fetch(PDO::FETCH_ASSOC);
    $tokenValid = is_array($ocsCredential)
        && (int) ($ocsCredential['is_enabled'] ?? 0) === 1
        && is_string($ocsCredential['token_hash'] ?? null)
        && hash_equals((string) $ocsCredential['token_hash'], $providedHash);
    if (!$tokenValid && is_array($ocsCredential) && (int) ($ocsCredential['is_enabled'] ?? 0) === 1) {
        $previous = $pdo->prepare('SELECT token_hash FROM hardware_inventory_ocs_previous_tokens WHERE agent_id=? AND expires_at>NOW()');
        $previous->execute([(int) $agent['id']]);
        foreach ($previous->fetchAll(PDO::FETCH_COLUMN) as $previousHash) {
            if (is_string($previousHash) && hash_equals($previousHash, $providedHash)) {
                $tokenValid = true;
                break;
            }
        }
    }
    if (!$tokenValid) {
        $pdo->rollBack();
        hwi_ocs_security_log('ocs_token_rejected', $agentUuid);
        hwi_ocs_reply(401, ['ok'=>false,'error'=>'agent_unauthorized']);
    }

    $signedMessage = $timestamp . "\n" . $nonce . "\n" . $raw;
    $expected = hash_hmac('sha256', $signedMessage, $token);
    if (!hash_equals($expected, $signature)) {
        $pdo->rollBack();
        hwi_ocs_security_log('ocs_signature_rejected', $agentUuid);
        hwi_ocs_reply(401, ['ok'=>false,'error'=>'agent_signature_invalid']);
    }
    if (hwi_rate_limit($pdo, 'agent', (string) (int) $agent['id'], 120) === 0) {
        $pdo->commit();
        hwi_ocs_reply(429, ['ok'=>false,'error'=>'rate_limit_exceeded']);
    }

    // The XML conversion endpoint is authenticated independently; a nonce may be consumed once only.
    $pdo->prepare('INSERT INTO hardware_inventory_nonces(agent_id,nonce,seen_at) VALUES(?,?,NOW())')
        ->execute([(int) $agent['id'], $nonce]);
    $pdo->commit();

    $payload = hwi_ocs_parse_xml($raw);
    $previousQuery = $pdo->prepare('SELECT payload_json FROM hardware_inventory_snapshots WHERE agent_id=? ORDER BY captured_at DESC,id DESC LIMIT 1');
    $previousQuery->execute([(int) $agent['id']]);
    $previousRaw = $previousQuery->fetchColumn();
    $previousPayload = is_string($previousRaw) ? json_decode($previousRaw, true) : null;
    if (is_array($previousPayload)) $payload = hwi_ocs_merge_previous_payload($payload, $previousPayload);

    $registeredHostname = strtolower(rtrim(trim((string) ($agent['hostname'] ?? '')), '.'));
    $reportedHostname = strtolower(rtrim(trim((string) ($payload['computer']['hostname'] ?? '')), '.'));
    $registeredShort = explode('.', $registeredHostname, 2)[0] ?? '';
    $reportedShort = explode('.', $reportedHostname, 2)[0] ?? '';
    if ($registeredShort === '' || $reportedShort === '' || $registeredShort !== $reportedShort) {
        hwi_ocs_security_log('ocs_hostname_binding_mismatch', $agentUuid);
        hwi_ocs_reply(409, ['ok'=>false,'error'=>'agent_hostname_binding_mismatch']);
    }

    $payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($payloadJson) || $payloadJson === '') hwi_ocs_reply(422, ['ok'=>false,'error'=>'ocs_payload_encode_failed']);
    hwi_ocs_reply(200, [
        'ok'=>true,
        'agent_id'=>$agentUuid,
        'payload'=>$payload,
        'payload_sha256'=>hash('sha256', $payloadJson),
    ]);
} catch (PDOException $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    if ((string) $e->getCode() === '23000') hwi_ocs_reply(409, ['ok'=>false,'error'=>'nonce_replayed']);
    if (function_exists('app_error_log')) app_error_log('[hardware-inventory-ocs] database failure (' . get_class($e) . ').');
    hwi_ocs_reply(500, ['ok'=>false,'error'=>'ocs_adapter_failed']);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    if (function_exists('app_error_log')) app_error_log('[hardware-inventory-ocs-adapter] ' . get_class($e));
    hwi_ocs_reply(422, ['ok'=>false,'error'=>'ocs_xml_rejected']);
}
