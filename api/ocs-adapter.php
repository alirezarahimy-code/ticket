<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';
require dirname(__DIR__) . '/modules/hardware-inventory/OcsXmlAdapter.php';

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

function hwi_ocs_https(): bool
{
    $https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
    if ($https !== '' && $https !== 'off' && $https !== '0') return true;
    if (strtolower((string) ($_SERVER['REQUEST_SCHEME'] ?? '')) === 'https') return true;
    $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $trusted = array_values(array_filter(array_map('trim', explode(',', (string) (getenv('HWI_TRUSTED_PROXY_IPS') ?: '')))));
    return $remote !== '' && in_array($remote, $trusted, true)
        && strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0])) === 'https';
}

function hwi_ocs_rate(PDO $pdo, string $scope, string $key, int $limit): bool
{
    $sql = "INSERT INTO hardware_inventory_rate_limits (scope_type,scope_key,window_started_at,request_count)
            VALUES (?,?,NOW(),1)
            ON DUPLICATE KEY UPDATE
              request_count=IF(window_started_at < NOW() - INTERVAL 1 MINUTE,1,request_count+1),
              window_started_at=IF(window_started_at < NOW() - INTERVAL 1 MINUTE,NOW(),window_started_at)";
    $pdo->prepare($sql)->execute([$scope, $key]);
    $q = $pdo->prepare('SELECT request_count FROM hardware_inventory_rate_limits WHERE scope_type=? AND scope_key=?');
    $q->execute([$scope, $key]);
    return (int) $q->fetchColumn() <= $limit;
}

if (!hwi_ocs_https()) hwi_ocs_reply(400, ['ok'=>false,'error'=>'https_required']);
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    header('Allow: POST');
    hwi_ocs_reply(405, ['ok'=>false,'error'=>'method_not_allowed']);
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
if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $agentUuid)
    || !preg_match('/^[A-Za-z0-9_-]{32,160}$/', $token)
    || !preg_match('/^\d{10}$/', $timestamp)
    || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $nonce)
    || !preg_match('/^[0-9a-f]{64}$/', $signature)) {
    hwi_ocs_reply(401, ['ok'=>false,'error'=>'agent_credentials_missing']);
}
if (abs(time() - (int) $timestamp) > 300) hwi_ocs_reply(401, ['ok'=>false,'error'=>'request_expired']);

try {
    $pdo = db();
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    if (!hwi_ocs_rate($pdo, 'ip', hash('sha256', $ip), 300)) hwi_ocs_reply(429, ['ok'=>false,'error'=>'rate_limit_exceeded']);

    $find = $pdo->prepare('SELECT id,hostname,token_hash,is_enabled FROM hardware_inventory_agents WHERE agent_uuid=? LIMIT 1');
    $find->execute([$agentUuid]);
    $agent = $find->fetch(PDO::FETCH_ASSOC);
    if (!$agent || (int) ($agent['is_enabled'] ?? 0) !== 1) hwi_ocs_reply(401, ['ok'=>false,'error'=>'agent_unauthorized']);

    $providedHash = hash('sha256', $token);
    $tokenValid = is_string($agent['token_hash'] ?? null) && hash_equals((string) $agent['token_hash'], $providedHash);
    if (!$tokenValid) {
        $previous = $pdo->prepare('SELECT token_hash FROM hardware_inventory_previous_tokens WHERE agent_id=? AND expires_at>NOW()');
        $previous->execute([(int) $agent['id']]);
        foreach ($previous->fetchAll(PDO::FETCH_COLUMN) as $previousHash) {
            if (is_string($previousHash) && hash_equals($previousHash, $providedHash)) { $tokenValid = true; break; }
        }
    }
    if (!$tokenValid) hwi_ocs_reply(401, ['ok'=>false,'error'=>'agent_unauthorized']);

    $signedMessage = $timestamp . "\n" . $nonce . "\n" . $raw;
    $expected = hash_hmac('sha256', $signedMessage, $token);
    if (!hash_equals($expected, $signature)) hwi_ocs_reply(401, ['ok'=>false,'error'=>'agent_signature_invalid']);
    if (!hwi_ocs_rate($pdo, 'agent', (string) (int) $agent['id'], 120)) hwi_ocs_reply(429, ['ok'=>false,'error'=>'rate_limit_exceeded']);

    $payload = hwi_ocs_parse_xml($raw);
    $previousQuery = $pdo->prepare('SELECT payload_json FROM hardware_inventory_snapshots WHERE agent_id=? ORDER BY captured_at DESC,id DESC LIMIT 1');
    $previousQuery->execute([(int)$agent['id']]);
    $previousRaw = $previousQuery->fetchColumn();
    $previousPayload = is_string($previousRaw) ? json_decode($previousRaw, true) : null;
    if (is_array($previousPayload)) {
        $payload = hwi_ocs_merge_previous_payload($payload, $previousPayload);
    }
    $registeredHostname = strtolower(rtrim(trim((string) ($agent['hostname'] ?? '')), '.'));
    $reportedHostname = strtolower(rtrim(trim((string) ($payload['computer']['hostname'] ?? '')), '.'));
    $registeredShort = explode('.', $registeredHostname, 2)[0] ?? '';
    $reportedShort = explode('.', $reportedHostname, 2)[0] ?? '';
    if ($registeredShort === '' || $reportedShort === '' || $registeredShort !== $reportedShort) {
        hwi_ocs_reply(409, ['ok'=>false,'error'=>'agent_hostname_binding_mismatch']);
    }

    $payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($payloadJson) || $payloadJson === '') {
        hwi_ocs_reply(422, ['ok'=>false,'error'=>'ocs_payload_encode_failed']);
    }
    hwi_ocs_reply(200, [
        'ok'=>true,
        'agent_id'=>$agentUuid,
        'payload'=>$payload,
        'payload_sha256'=>hash('sha256', $payloadJson),
    ]);
} catch (Throwable $e) {
    if (function_exists('app_error_log')) app_error_log('[hardware-inventory-ocs-adapter] ' . get_class($e));
    hwi_ocs_reply(422, ['ok'=>false,'error'=>'ocs_xml_rejected']);
}
