<?php
declare(strict_types=1);

/**
 * Hardware Inventory — one-step Agent preparation (CLI only).
 *
 * This tool exists so a non-technical operator can run one file and get a ready
 * Agent installation. It does two things and prints the result as JSON:
 *
 *   1. Saves the API address the Agent must call (setting hwi_agent_endpoint)
 *      when it is missing, and keeps the plain-HTTP policy consistent with it.
 *   2. Enrolls one hostname: it reuses the existing Agent row for that host or
 *      creates it, rotates the token and prints the new UUID and token once.
 *
 *   php tools/hardware-inventory/Prepare-Agent.php --enroll=PC-01
 *   php tools/hardware-inventory/Prepare-Agent.php --enroll=PC-01 --endpoint=http://server/ticket/api/hardware-inventory.php
 *   php tools/hardware-inventory/Prepare-Agent.php
 *
 * Nothing is deleted. An existing Agent keeps its identity; only its token is
 * rotated, and the previous token stays valid for 7 days for rollback.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__, 2) . '/bootstrap.php';

function hwi_setup_out(array $data, int $code = 0): never
{
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
    exit($code);
}

function hwi_setup_uuid(): string
{
    return sprintf(
        '%04x%04x-%04x-4%03x-%04x-%04x%04x%04x',
        random_int(0, 65535), random_int(0, 65535), random_int(0, 65535),
        random_int(0, 4095), random_int(16383, 16383) | 32768,
        random_int(0, 65535), random_int(0, 65535), random_int(0, 65535)
    );
}

function hwi_setup_token(): string
{
    return rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
}

$options = [];
foreach (array_slice($argv, 1) as $arg) {
    if (!str_starts_with($arg, '--')) continue;
    $parts = explode('=', $arg, 2);
    $options[substr($parts[0], 2)] = $parts[1] ?? '1';
}

try {
    $appRoot = dirname(__DIR__, 2);
    $basePath = '/' . basename($appRoot);
    $localHost = (string) (gethostname() ?: '');
    $explicit = trim((string) ($options['endpoint'] ?? ''));
    $stored = trim((string) setting('hwi_agent_endpoint', ''));
    $endpoint = $explicit !== '' ? $explicit : $stored;

    if ($endpoint === '') {
        if ($localHost === '') {
            throw new RuntimeException('نام سرور خوانده نشد؛ نشانی API را با --endpoint وارد کنید.');
        }
        $endpoint = 'http://' . $localHost . $basePath . '/api/hardware-inventory.php';
    }
    if (
        preg_match('#^https?://[A-Za-z0-9][A-Za-z0-9.-]*(:[0-9]{1,5})?(/[A-Za-z0-9._~/-]*)?$#', $endpoint) !== 1
        || !str_ends_with($endpoint, '/api/hardware-inventory.php')
    ) {
        throw new RuntimeException('نشانی API معتبر نیست؛ نمونهٔ درست: http://SERVER/ticket/api/hardware-inventory.php');
    }

    $isHttps = str_starts_with(strtolower($endpoint), 'https://');
    save_setting('hwi_agent_endpoint', $endpoint);
    save_setting('hwi_agent_allow_http', $isHttps ? '0' : '1');

    $result = ['ok' => true, 'endpoint' => $endpoint, 'allow_http' => !$isHttps];

    $hostname = trim((string) ($options['enroll'] ?? ''));
    if ($hostname !== '') {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,189}$/', $hostname) !== 1) {
            throw new RuntimeException('نام رایانه معتبر نیست: ' . $hostname);
        }
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $find = $pdo->prepare(
                'SELECT id, agent_uuid, token_hash FROM hardware_inventory_agents
                 WHERE LOWER(hostname) = LOWER(?) OR LOWER(token_label) = LOWER(?)
                 ORDER BY id ASC LIMIT 1 FOR UPDATE'
            );
            $find->execute([$hostname, $hostname]);
            $row = $find->fetch(PDO::FETCH_ASSOC);
            $token = hwi_setup_token();
            $tokenHash = hash('sha256', $token);
            if (is_array($row)) {
                $agentId = (int) $row['id'];
                $uuid = (string) $row['agent_uuid'];
                $oldHash = (string) $row['token_hash'];
                if ($oldHash !== '') {
                    $pdo->prepare(
                        'INSERT INTO hardware_inventory_previous_tokens (agent_id,token_hash,expires_at)
                         VALUES (?,?,DATE_ADD(NOW(), INTERVAL 7 DAY))
                         ON DUPLICATE KEY UPDATE token_hash=VALUES(token_hash),expires_at=VALUES(expires_at)'
                    )->execute([$agentId, $oldHash]);
                }
                $pdo->prepare(
                    'UPDATE hardware_inventory_agents SET token_hash=?,token_label=?,hostname=?,is_enabled=1 WHERE id=?'
                )->execute([$tokenHash, $hostname, $hostname, $agentId]);
                $result['reused'] = true;
            } else {
                $uuid = hwi_setup_uuid();
                $pdo->prepare(
                    'INSERT INTO hardware_inventory_agents (agent_uuid,token_hash,token_label,hostname,is_enabled)
                     VALUES (?,?,?,?,1)'
                )->execute([$uuid, $tokenHash, $hostname, $hostname]);
                $agentId = (int) $pdo->lastInsertId();
                $result['reused'] = false;
            }
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        $result['hostname'] = $hostname;
        $result['agent_id'] = $agentId;
        $result['agent_uuid'] = $uuid;
        $result['token'] = $token;
    }

    hwi_setup_out($result);
} catch (Throwable $error) {
    hwi_setup_out(['ok' => false, 'error' => $error->getMessage()], 1);
}
