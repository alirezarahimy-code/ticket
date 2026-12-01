<?php
declare(strict_types=1);

/*
 * End-to-end HTTP integration for the ingestion endpoint.
 * The local router simulates HTTPS termination through $_SERVER['HTTPS']; actual
 * certificate/TLS and Windows Service behavior are exercised by the Windows job.
 */
$host = getenv('HWI_DB_HOST') ?: '127.0.0.1';
$portDb = getenv('HWI_DB_PORT') ?: '3306';
$name = getenv('HWI_DB_NAME') ?: 'hwi_test';
$user = getenv('HWI_DB_USER') ?: 'root';
$pass = getenv('HWI_DB_PASSWORD') ?: 'root';
$pdo = new PDO(
    "mysql:host={$host};port={$portDb};dbname={$name};charset=utf8mb4",
    $user,
    $pass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$root = dirname(__DIR__);
$temp = sys_get_temp_dir() . '/hwi-api-' . bin2hex(random_bytes(8));
mkdir($temp, 0770, true);
mkdir($temp . '/api', 0770, true);
if (!copy($root . '/api/hardware-inventory.php', $temp . '/api/hardware-inventory.php')) {
    throw new RuntimeException('Cannot stage api/hardware-inventory.php for HTTP integration.');
}

file_put_contents($temp . '/bootstrap.php', <<<'BOOTSTRAP'
<?php
declare(strict_types=1);
function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $host = getenv('HWI_DB_HOST') ?: '127.0.0.1';
    $port = getenv('HWI_DB_PORT') ?: '3306';
    $name = getenv('HWI_DB_NAME') ?: 'hwi_test';
    $user = getenv('HWI_DB_USER') ?: 'root';
    $pass = getenv('HWI_DB_PASSWORD') ?: 'root';
    return $pdo = new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}
function app_error_log(string $message): void { error_log($message); }
BOOTSTRAP
);

file_put_contents($temp . '/router.php', <<<'ROUTER'
<?php
declare(strict_types=1);
$_SERVER['HTTPS'] = strtolower((string)($_SERVER['HTTP_X_HWI_TEST_TLS'] ?? 'on')) === 'on' ? 'on' : 'off';
if (isset($_SERVER['HTTP_X_HWI_TEST_REMOTE'])) $_SERVER['REMOTE_ADDR'] = (string)$_SERVER['HTTP_X_HWI_TEST_REMOTE'];
require __DIR__ . '/api/hardware-inventory.php';
ROUTER
);

$listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (!$listener) throw new RuntimeException("Cannot allocate API test port: {$errstr}");
$socketName = stream_socket_get_name($listener, false);
fclose($listener);
$port = (int)substr(strrchr((string)$socketName, ':'), 1);
$logPath = $temp . '/server.log';
$env = getenv();
$env['HWI_DB_HOST'] = $host;
$env['HWI_DB_PORT'] = (string)$portDb;
$env['HWI_DB_NAME'] = $name;
$env['HWI_DB_USER'] = $user;
$env['HWI_DB_PASSWORD'] = $pass;
$env['HWI_TRUSTED_PROXY_IPS'] = '127.0.0.1';
$process = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:{$port}", $temp . '/router.php'],
    [0 => ['pipe', 'r'], 1 => ['file', $logPath, 'a'], 2 => ['file', $logPath, 'a']],
    $pipes,
    $temp,
    $env
);
if (!is_resource($process)) throw new RuntimeException('Cannot start PHP built-in server for API integration.');
fclose($pipes[0]);

$agentIds = [];
$checks = 0;
$assert = static function (string $name, bool $ok) use (&$checks): void {
    $checks++;
    if (!$ok) throw new RuntimeException("API integration failed: {$name}");
};
$uuid = static function (): string {
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    $h = bin2hex($b);
    return substr($h,0,8).'-'.substr($h,8,4).'-'.substr($h,12,4).'-'.substr($h,16,4).'-'.substr($h,20,12);
};
$send = static function (
    string $agentUuid,
    string $token,
    string $body,
    ?string $nonce = null,
    array $extraHeaders = [],
    ?int $timestampOffset = null,
    ?string $signatureOverride = null,
    bool $includeSignature = true
) use ($port, $uuid): array {
    $nonce ??= $uuid();
    $timestamp = (string)(time() + ($timestampOffset ?? 0));
    $signature = $signatureOverride ?? hash_hmac('sha256', $timestamp . "\\n" . $nonce . "\\n" . $body, $token);
    $headers = [
        'Content-Type: application/json',
        'X-Agent-Id: ' . $agentUuid,
        'X-Agent-Token: ' . $token,
        'X-Agent-Timestamp: ' . $timestamp,
        'X-Agent-Nonce: ' . $nonce,
    ];
    if ($includeSignature) $headers[] = 'X-Agent-Signature: ' . $signature;
    foreach ($extraHeaders as $header) $headers[] = $header;
    $context = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => implode("\r\n", $headers),
        'content' => $body,
        'ignore_errors' => true,
        'timeout' => 10,
    ]]);
    $response = @file_get_contents("http://127.0.0.1:{$port}/api/hardware-inventory.php", false, $context);
    $status = 0;
    foreach (($http_response_header ?? []) as $line) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $line, $m)) { $status = (int)$m[1]; break; }
    }
    $decoded = is_string($response) ? json_decode($response, true) : null;
    return [$status, is_array($decoded) ? $decoded : [], $http_response_header ?? []];
};
$payload = static function (array $overrides = []): string {
    $document = [
        'schema_version' => 1,
        'captured_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'computer' => (object)['hostname' => 'HWI-API-CI'],
        'operating_system' => (object)[],
        'bios' => (object)[],
        'directory' => (object)[],
        'processors' => [],
        'motherboards' => [],
        'memory_modules' => [],
        'physical_disks' => [],
        'logical_disks' => [],
        'network_adapters' => [],
        'graphics_adapters' => [],
        'monitors' => [],
        'display_monitors' => [],
        'printers' => [],
        'pnp_devices' => [],
        'audio_devices' => [],
        'antivirus_products' => [],
        'network_interfaces' => [],
        'installed_software' => [],
        'user_profile_count' => 0,
    ];
    foreach ($overrides as $key => $value) $document[$key] = $value;
    return json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
};

try {
    $deadline = microtime(true) + 15;
    $serverReady = false;
    do {
        $socket = @fsockopen('127.0.0.1', $port, $e, $m, 0.25);
        if (is_resource($socket)) { fclose($socket); $serverReady = true; break; }
        usleep(100000);
    } while (microtime(true) < $deadline);
    if (!$serverReady) throw new RuntimeException('PHP API test server did not start: ' . (is_file($logPath) ? file_get_contents($logPath) : ''));

    $agentUuid = '11111111-2222-4333-8444-555555555555';
    $token = 'hwi-test-' . str_repeat('a', 48);
    $pdo->prepare('INSERT INTO hardware_inventory_agents(agent_uuid,token_hash,token_label,is_enabled) VALUES(?,?,?,1)')
        ->execute([$agentUuid, hash('sha256', $token), 'API integration']);
    $agentId = (int)$pdo->lastInsertId();
    $agentIds[] = $agentId;

    [$status, $body] = $send($agentUuid, $token, $payload(), null, ['X-HWI-Test-TLS: off']);
    [$status, $body] = $send($agentUuid, $token, $payload(), null, [], null, null, false);
    $assert('missing HMAC signature is rejected', $status === 401 && ($body['error'] ?? '') === 'agent_credentials_missing');

    [$status, $body] = $send($agentUuid, $token, $payload(), null, [], null, str_repeat('0', 64));
    $assert('invalid HMAC signature is rejected', $status === 401 && ($body['error'] ?? '') === 'agent_signature_invalid');
    $assert('plain HTTP is rejected', $status === 400 && ($body['error'] ?? '') === 'https_required');

    [$status, $body] = $send($agentUuid, $token, $payload(), null, [
        'X-HWI-Test-TLS: off',
        'X-Forwarded-Proto: https',
        'X-Real-IP: 198.51.100.25',
    ]);
    $assert('trusted reverse proxy HTTPS forwarding is accepted', $status === 200 && ($body['acknowledged'] ?? false) === true);

    [$status, $body] = $send($agentUuid, $token, $payload(), null, [
        'X-HWI-Test-TLS: off',
        'X-HWI-Test-REMOTE: 10.20.30.40',
        'X-Forwarded-Proto: https',
    ]);
    $assert('untrusted proxy cannot spoof forwarded HTTPS', $status === 400 && ($body['error'] ?? '') === 'https_required');

    [$status, $body] = $send($agentUuid, $token, '[]');
    $assert('top-level JSON array is rejected', $status === 400 && ($body['error'] ?? '') === 'json_object_required');

    [$status, $body] = $send($agentUuid, $token, $payload(['schema_version' => 99]));
    $assert('unsupported schema version is rejected', $status === 422 && ($body['error'] ?? '') === 'unsupported_schema_version');

    [$status, $body] = $send($agentUuid, $token, $payload(['computer' => (object)['hostname' => '']]));
    $assert('empty hostname is rejected', $status === 422 && ($body['error'] ?? '') === 'hostname_required');

    [$status, $body] = $send($agentUuid, $token, $payload(['captured_at' => 'not-a-date']));
    $assert('invalid capture timestamp is rejected', $status === 422 && ($body['error'] ?? '') === 'captured_at_invalid');

    [$status, $body] = $send($agentUuid, 'wrong-' . str_repeat('b', 48), $payload());
    $assert('invalid token is rejected', $status === 401 && ($body['error'] ?? '') === 'agent_unauthorized');

    [$status, $body] = $send($agentUuid, $token, $payload(), null, [], -600);
    $assert('expired request timestamp is rejected', $status === 401 && ($body['error'] ?? '') === 'request_expired');

    $replayNonce = $uuid();
    [$firstStatus] = $send($agentUuid, $token, $payload(), $replayNonce);
    [$replayStatus, $replayBody] = $send($agentUuid, $token, $payload(), $replayNonce);
    $assert('replayed nonce is rejected', $firstStatus === 200 && $replayStatus === 409 && ($replayBody['error'] ?? '') === 'nonce_replayed');

    $oldToken = 'old-hwi-token-' . str_repeat('c', 40);
    $pdo->prepare('INSERT INTO hardware_inventory_previous_tokens(agent_id,token_hash,expires_at) VALUES(?,?,DATE_ADD(NOW(), INTERVAL 7 DAY))')
        ->execute([$agentId, hash('sha256', $oldToken)]);
    [$status, $body] = $send($agentUuid, $oldToken, $payload());
    $assert('unexpired previous token is accepted during rollback grace', $status === 200 && ($body['acknowledged'] ?? false) === true);

    $rateUuid = '22222222-3333-4444-8555-666666666666';
    $rateToken = 'hwi-rate-' . str_repeat('d', 48);
    $pdo->prepare('INSERT INTO hardware_inventory_agents(agent_uuid,token_hash,token_label,is_enabled) VALUES(?,?,?,1)')
        ->execute([$rateUuid, hash('sha256', $rateToken), 'Rate integration']);
    $rateAgentId = (int)$pdo->lastInsertId();
    $agentIds[] = $rateAgentId;
    $ratePayload = $payload();
    $lastStatus = 0;
    for ($i = 0; $i < 120; $i++) {
        [$lastStatus] = $send($rateUuid, $rateToken, $ratePayload);
        if ($lastStatus !== 200) throw new RuntimeException("Rate limit blocked request " . ($i + 1) . " before the configured 120/minute threshold (HTTP {$lastStatus}).");
    }
    [$status, $body, $headers] = $send($rateUuid, $rateToken, $ratePayload);
    $assert('per-Agent rate limit returns 429 after 120 accepted requests', $status === 429 && ($body['error'] ?? '') === 'rate_limit_exceeded');
    $assert('rate limit response includes Retry-After', in_array('Retry-After: 60', $headers, true));

    $pdo->prepare("UPDATE hardware_inventory_rate_limits SET window_started_at='2020-01-01 00:00:00' WHERE scope_type='agent' AND scope_key=?")
        ->execute([(string)$rateAgentId]);
    [$status, $body] = $send($rateUuid, $rateToken, $ratePayload);
    $assert('rate limit recovers after its window expires', $status === 200 && ($body['acknowledged'] ?? false) === true);

    $pdo->prepare('UPDATE hardware_inventory_agents SET is_enabled=0 WHERE id=?')->execute([$agentId]);
    [$status, $body] = $send($agentUuid, $token, $payload());
    $assert('revoked Agent cannot ingest a new snapshot', $status === 401 && ($body['error'] ?? '') === 'agent_unauthorized');

    echo "Hardware Inventory API integration: {$checks} HTTP, schema, proxy, auth, replay, token-grace, rate-limit and revocation checks passed.\n";
} finally {
    foreach ($agentIds as $id) {
        $pdo->prepare('DELETE FROM hardware_inventory_agents WHERE id=?')->execute([$id]);
    }
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
    if (is_dir($temp)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            if ($file->isDir()) rmdir($file->getPathname());
            else unlink($file->getPathname());
        }
        rmdir($temp);
    }
}
