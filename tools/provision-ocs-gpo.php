<?php
declare(strict_types=1);

/**
 * Provision per-computer OCS GPO credentials for already registered HWI Agents.
 * Run from an elevated Windows CLI. The output directory must be a dedicated
 * credential share outside the Ticket web root.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/bootstrap.php';

function ocs_cli_fail(string $message, int $code = 1): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit($code);
}

function ocs_cli_uuid(): string
{
    return sprintf('%04x%04x-%04x-4%03x-%04x-%04x%04x%04x',
        random_int(0,65535), random_int(0,65535), random_int(0,65535),
        random_int(0,4095), random_int(0,16383) | 32768,
        random_int(0,65535), random_int(0,65535), random_int(0,65535));
}

function ocs_cli_icacls(string $file, string $account): void
{
    if (PHP_OS_FAMILY !== 'Windows') {
        throw new RuntimeException('Per-computer Active Directory ACL provisioning requires Windows and icacls.exe.');
    }
    $command = ['icacls.exe', $file, '/inheritance:r', '/grant:r',
        '*S-1-5-18:(F)', '*S-1-5-32-544:(F)', $account . ':(R)'];
    $pipes = [];
    $process = proc_open($command, [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Could not start icacls.exe.');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]); fclose($pipes[2]);
    $code = proc_close($process);
    if ($code !== 0) throw new RuntimeException('icacls failed for ' . basename($file) . ': ' . trim((string)$stderr . ' ' . (string)$stdout));
}

$options = getopt('', ['share:', 'domain:', 'hosts:', 'all-enabled']);
$share = trim((string)($options['share'] ?? ''));
$domain = trim((string)($options['domain'] ?? ''));
$allEnabled = array_key_exists('all-enabled', $options);
$hostArg = trim((string)($options['hosts'] ?? ''));
if ($share === '' || $domain === '' || (!$allEnabled && $hostArg === '') || ($allEnabled && $hostArg !== '')) {
    ocs_cli_fail('Usage: php tools/provision-ocs-gpo.php --share="D:\\OCS-Credentials" --domain=DOMAIN (--all-enabled | --hosts=PC01,PC02)');
}
if (preg_match('/^[A-Za-z0-9.-]{1,190}$/', $domain) !== 1) ocs_cli_fail('Domain name contains invalid characters.');
if (!is_dir($share) || !is_writable($share)) ocs_cli_fail('Credential share directory does not exist or is not writable.');
$shareReal = realpath($share);
$appRoot = realpath(dirname(__DIR__));
if ($shareReal === false || $appRoot === false || stripos($shareReal, $appRoot . DIRECTORY_SEPARATOR) === 0 || strcasecmp($shareReal, $appRoot) === 0) {
    ocs_cli_fail('Credential share must be outside the Ticket web root.');
}
if (PHP_OS_FAMILY !== 'Windows') ocs_cli_fail('Run this provisioner on the Windows Ticket server so per-computer NTFS ACLs can be applied.');

$hosts = [];
if (!$allEnabled) {
    foreach (preg_split('/[,;\s]+/', $hostArg, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $host) {
        $host = trim($host);
        if (preg_match('/^[A-Za-z0-9._-]{1,190}$/', $host) !== 1) ocs_cli_fail('Invalid hostname: ' . $host);
        $hosts[strtolower($host)] = $host;
    }
    if ($hosts === []) ocs_cli_fail('No valid hostnames were supplied.');
}

$pdo = db();
$where = "WHERE is_enabled=1 AND hostname IS NOT NULL AND TRIM(hostname)<>''";
$params = [];
if (!$allEnabled) {
    $placeholders = implode(',', array_fill(0, count($hosts), '?'));
    $where .= ' AND (LOWER(hostname) IN (' . $placeholders . ') OR LOWER(SUBSTRING_INDEX(hostname, ".", 1)) IN (' . $placeholders . '))';
    $params = array_merge(array_keys($hosts), array_keys($hosts));
}
$query = $pdo->prepare('SELECT id,agent_uuid,hostname,token_hash FROM hardware_inventory_agents ' . $where . ' ORDER BY hostname,id');
$query->execute($params);
$agents = $query->fetchAll(PDO::FETCH_ASSOC);
if ($agents === []) ocs_cli_fail('No enabled registered Agent records matched the selection.');
if (!$allEnabled && count($agents) !== count($hosts)) ocs_cli_fail('One or more selected hostnames are not registered/enabled in Hardware Inventory.');

$written = [];
$temporaryFiles = [];
$pdo->beginTransaction();
try {
    foreach ($agents as $agent) {
        $hostname = trim((string)$agent['hostname']);
        if (preg_match('/^[A-Za-z0-9._-]{1,190}$/', $hostname) !== 1) throw new RuntimeException('Invalid registered hostname.');
        $agentId = (int)$agent['id'];
        $uuid = strtolower((string)$agent['agent_uuid']);
        $oldHash = (string)($agent['token_hash'] ?? '');
        $token = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        if (preg_match('/^[a-f0-9]{64}$/i', $oldHash) === 1) {
            $pdo->prepare('INSERT INTO hardware_inventory_previous_tokens (agent_id,token_hash,expires_at) VALUES (?,?,DATE_ADD(NOW(), INTERVAL 7 DAY)) ON DUPLICATE KEY UPDATE expires_at=VALUES(expires_at)')
                ->execute([$agentId, $oldHash]);
        }
        $pdo->prepare('UPDATE hardware_inventory_agents SET token_hash=?,token_label=? WHERE id=?')
            ->execute([hash('sha256', $token), substr('OCS GPO: ' . $hostname, 0, 120), $agentId]);

        $shortHostname = explode('.', $hostname, 2)[0];
        if (preg_match('/^[A-Za-z0-9_-]{1,63}$/', $shortHostname) !== 1) throw new RuntimeException('Invalid short computer name for ' . $hostname);
        foreach ($written as $prior) {
            if (strcasecmp((string)($prior['short_hostname'] ?? ''), $shortHostname) === 0) {
                throw new RuntimeException('Duplicate short computer name detected: ' . $shortHostname);
            }
        }
        $filename = $shortHostname . '.ini';
        $destination = rtrim($shareReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $filename;
        $temporary = $destination . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $temporaryFiles[] = $temporary;
        $body = 'agent_id=' . $uuid . "\r\n" . 'agent_token=' . $token . "\r\n";
        if (file_put_contents($temporary, $body, LOCK_EX) === false) throw new RuntimeException('Could not write credential file for ' . $hostname);

        $backup = null;
        if (is_file($destination)) {
            $backup = $destination . '.' . bin2hex(random_bytes(6)) . '.bak';
            if (!@rename($destination, $backup)) throw new RuntimeException('Could not stage previous credential file for ' . $hostname);
        }
        if (!@rename($temporary, $destination)) {
            if ($backup !== null) @rename($backup, $destination);
            throw new RuntimeException('Could not atomically publish credential file for ' . $hostname);
        }
        $written[] = ['destination'=>$destination,'backup'=>$backup,'short_hostname'=>$shortHostname];
        ocs_cli_icacls($destination, $domain . '\\' . $shortHostname . '$');

        $eventJson = json_encode(['hostname'=>$hostname,'credential_file'=>$filename,'scope'=>'computer-account-only'], JSON_UNESCAPED_SLASHES);
        $pdo->prepare('INSERT INTO hardware_inventory_events (agent_id,event_uuid,event_type,occurred_at,payload_json) VALUES (?,?,?,?,?)')
            ->execute([$agentId, ocs_cli_uuid(), 'ocs_gpo_credentials_provisioned', date('Y-m-d H:i:s'), is_string($eventJson) ? $eventJson : '{}']);
    }

    $pdo->commit();
    foreach ($written as $item) {
        if (is_string($item['backup'] ?? null)) @unlink($item['backup']);
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    foreach ($temporaryFiles as $temporary) @unlink($temporary);
    foreach (array_reverse($written) as $item) {
        $destination = (string)($item['destination'] ?? '');
        $backup = $item['backup'] ?? null;
        if ($destination !== '' && is_file($destination)) @unlink($destination);
        if (is_string($backup) && is_file($backup)) @rename($backup, $destination);
    }
    ocs_cli_fail('Provisioning rolled back: ' . $e->getMessage());
}

echo 'Provisioned ' . count($written) . ' per-computer OCS credential files.' . PHP_EOL;
echo 'Share: ' . $shareReal . PHP_EOL;
echo 'Only SYSTEM, Administrators and the matching DOMAIN\\COMPUTER$ account were granted access on each file.' . PHP_EOL;
);

        $eventJson = json_encode(['hostname'=>$hostname,'credential_file'=>$filename,'scope'=>'computer-account-only'], JSON_UNESCAPED_SLASHES);
        $pdo->prepare('INSERT INTO hardware_inventory_events (agent_id,event_uuid,event_type,occurred_at,payload_json) VALUES (?,?,?,?,?)')
            ->execute([$agentId, ocs_cli_uuid(), 'ocs_gpo_credentials_provisioned', date('Y-m-d H:i:s'), is_string($eventJson) ? $eventJson : '{}']);
    }

    $pdo->commit();
    foreach ($written as $item) {
        if (is_string($item['backup'] ?? null)) @unlink($item['backup']);
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    foreach ($temporaryFiles as $temporary) @unlink($temporary);
    foreach (array_reverse($written) as $item) {
        $destination = (string)($item['destination'] ?? '');
        $backup = $item['backup'] ?? null;
        if ($destination !== '' && is_file($destination)) @unlink($destination);
        if (is_string($backup) && is_file($backup)) @rename($backup, $destination);
    }
    ocs_cli_fail('Provisioning rolled back: ' . $e->getMessage());
}

echo 'Provisioned ' . count($written) . ' per-computer OCS credential files.' . PHP_EOL;
echo 'Share: ' . $shareReal . PHP_EOL;
echo 'Only SYSTEM, Administrators and the matching DOMAIN\\COMPUTER$ account were granted access on each file.' . PHP_EOL;
);

        $eventJson = json_encode(['hostname'=>$hostname,'credential_file'=>$filename,'scope'=>'computer-account-only'], JSON_UNESCAPED_SLASHES);
        $pdo->prepare('INSERT INTO hardware_inventory_events (agent_id,event_uuid,event_type,occurred_at,payload_json) VALUES (?,?,?,?,?)')
            ->execute([$agentId, ocs_cli_uuid(), 'ocs_gpo_credentials_provisioned', date('Y-m-d H:i:s'), is_string($eventJson) ? $eventJson : '{}']);
    }

    $pdo->commit();
    foreach ($written as $item) {
        if (is_string($item['backup'] ?? null)) @unlink($item['backup']);
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    foreach ($temporaryFiles as $temporary) @unlink($temporary);
    foreach (array_reverse($written) as $item) {
        $destination = (string)($item['destination'] ?? '');
        $backup = $item['backup'] ?? null;
        if ($destination !== '' && is_file($destination)) @unlink($destination);
        if (is_string($backup) && is_file($backup)) @rename($backup, $destination);
    }
    ocs_cli_fail('Provisioning rolled back: ' . $e->getMessage());
}

echo 'Provisioned ' . count($written) . ' per-computer OCS credential files.' . PHP_EOL;
echo 'Share: ' . $shareReal . PHP_EOL;
echo 'Only SYSTEM, Administrators and the matching DOMAIN\\COMPUTER$ account were granted access on each file.' . PHP_EOL;
);

        $eventJson = json_encode(['hostname'=>$hostname,'credential_file'=>$filename,'scope'=>'computer-account-only'], JSON_UNESCAPED_SLASHES);
        $pdo->prepare('INSERT INTO hardware_inventory_events (agent_id,event_uuid,event_type,occurred_at,payload_json) VALUES (?,?,?,?,?)')
            ->execute([$agentId, ocs_cli_uuid(), 'ocs_gpo_credentials_provisioned', date('Y-m-d H:i:s'), is_string($eventJson) ? $eventJson : '{}']);
    }

    $pdo->commit();
    foreach ($written as $item) {
        if (is_string($item['backup'] ?? null)) @unlink($item['backup']);
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    foreach ($temporaryFiles as $temporary) @unlink($temporary);
    foreach (array_reverse($written) as $item) {
        $destination = (string)($item['destination'] ?? '');
        $backup = $item['backup'] ?? null;
        if ($destination !== '' && is_file($destination)) @unlink($destination);
        if (is_string($backup) && is_file($backup)) @rename($backup, $destination);
    }
    ocs_cli_fail('Provisioning rolled back: ' . $e->getMessage());
}

echo 'Provisioned ' . count($written) . ' per-computer OCS credential files.' . PHP_EOL;
echo 'Share: ' . $shareReal . PHP_EOL;
echo 'Only SYSTEM, Administrators and the matching DOMAIN\\COMPUTER$ account were granted access on each file.' . PHP_EOL;
