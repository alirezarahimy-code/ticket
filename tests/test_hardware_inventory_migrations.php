<?php
declare(strict_types=1);

$host = getenv('HWI_DB_HOST') ?: '127.0.0.1';
$port = getenv('HWI_DB_PORT') ?: '3306';
$name = getenv('HWI_DB_NAME') ?: 'hwi_test';
$user = getenv('HWI_DB_USER') ?: 'root';
$pass = getenv('HWI_DB_PASSWORD') ?: 'root';
$pdo = new PDO(
    "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
    $user,
    $pass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$lockName = 'hwi_test_' . bin2hex(random_bytes(8));
$lockCheck = $pdo->prepare('SELECT GET_LOCK(?, 1)');
$lockCheck->execute([$lockName]);
if ((int) $lockCheck->fetchColumn() !== 1) throw new RuntimeException('MySQL/MariaDB advisory locks are unavailable for serialized Agent registration.');
$unlockCheck = $pdo->prepare('SELECT RELEASE_LOCK(?)');
$unlockCheck->execute([$lockName]);
if ((int) $unlockCheck->fetchColumn() !== 1) throw new RuntimeException('MySQL/MariaDB advisory lock could not be released.');

$pdo->exec("CREATE TABLE IF NOT EXISTS users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(190) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$pdo->exec("CREATE TABLE IF NOT EXISTS role_permissions (role VARCHAR(40) NOT NULL, permission VARCHAR(80) NOT NULL, PRIMARY KEY(role,permission)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE IF NOT EXISTS user_access_group_permissions (group_id INT UNSIGNED NOT NULL, permission_code VARCHAR(100) NOT NULL, assigned_by INT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(group_id,permission_code)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("INSERT IGNORE INTO role_permissions(role,permission) VALUES ('support_manager','assets.view'),('support_manager','asset.edit'),('agent','asset.extract')");
$pdo->exec("INSERT IGNORE INTO user_access_group_permissions(group_id,permission_code) VALUES (7,'assets.view'),(7,'asset.edit'),(8,'asset.extract')");

$root = dirname(__DIR__);
$migrations = [
    'migrations/043-hardware-inventory-core.sql',
    'migrations/044-hardware-inventory-notes-and-tags.sql',
    'migrations/045-hardware-inventory-profiles.sql',
    'migrations/046-hardware-inventory-security-hardening.sql',
    'migrations/047-hardware-inventory-independent-permissions.sql',
    'migrations/048-hardware-inventory-view-permission-dependency.sql',
    'migrations/049-hardware-inventory-deployment-queue.sql',
    'migrations/050-hardware-inventory-agent-directory-scope.sql',
    'migrations/052-hardware-inventory-switches.sql',
];

foreach ($migrations as $path) {
    $sql = file_get_contents($root . '/' . $path);
    if (!is_string($sql)) {
        throw new RuntimeException("Cannot read migration: {$path}");
    }
    foreach (preg_split('/;\\s*(?:\\r?\\n|$)/', trim($sql)) ?: [] as $statement) {
        $statement = trim($statement);
        if ($statement !== '') {
            $pdo->exec($statement);
        }
    }
}

// Re-running the module migrations must be safe.
foreach ($migrations as $path) {
    $sql = file_get_contents($root . '/' . $path);
    foreach (preg_split('/;\\s*(?:\\r?\\n|$)/', trim((string) $sql)) ?: [] as $statement) {
        $statement = trim($statement);
        if ($statement !== '') {
            $pdo->exec($statement);
        }
    }
}

$permissionChecks = [
    ["SELECT COUNT(*) FROM role_permissions WHERE role='support_manager' AND permission='hardware_inventory.view'", 1],
    ["SELECT COUNT(*) FROM role_permissions WHERE role='support_manager' AND permission='hardware_inventory.manage'", 1],
    ["SELECT COUNT(*) FROM role_permissions WHERE role='agent' AND permission='hardware_inventory.export'", 1],
    ["SELECT COUNT(*) FROM role_permissions WHERE role='agent' AND permission='hardware_inventory.view'", 1],
    ["SELECT COUNT(*) FROM user_access_group_permissions WHERE group_id=7 AND permission_code='hardware_inventory.view'", 1],
    ["SELECT COUNT(*) FROM user_access_group_permissions WHERE group_id=7 AND permission_code='hardware_inventory.manage'", 1],
    ["SELECT COUNT(*) FROM user_access_group_permissions WHERE group_id=8 AND permission_code='hardware_inventory.export'", 1],
    ["SELECT COUNT(*) FROM user_access_group_permissions WHERE group_id=8 AND permission_code='hardware_inventory.view'", 1],
];
foreach ($permissionChecks as [$sql, $expected]) if ((int) $pdo->query($sql)->fetchColumn() !== $expected) throw new RuntimeException('Independent Inventory permission migration failed: ' . $sql);

$requiredTables = [
    'hardware_inventory_agents',
    'hardware_inventory_snapshots',
    'hardware_inventory_events',
    'hardware_inventory_nonces',
    'hardware_inventory_notes',
    'hardware_inventory_tags',
    'hardware_inventory_profiles',
    'hardware_inventory_previous_tokens',
    'hardware_inventory_rate_limits',
    'hardware_inventory_deployment_batches',
    'hardware_inventory_deployment_jobs',
    'hardware_inventory_switches',
    'hardware_inventory_switch_links',
];
foreach ($requiredTables as $table) {
    $q = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
    $q->execute([$table]);
    if ((int) $q->fetchColumn() !== 1) {
        throw new RuntimeException("Missing migrated table: {$table}");
    }
}

$directoryColumns = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='hardware_inventory_agents'")->fetchAll(PDO::FETCH_COLUMN);
foreach (['directory_domain', 'directory_search_base_dn'] as $column) {
    if (!in_array($column, $directoryColumns, true)) throw new RuntimeException("Missing Agent directory-scope column: {$column}");
}

$deploymentIndexes = $pdo->query('SHOW INDEX FROM hardware_inventory_deployment_jobs')->fetchAll(PDO::FETCH_COLUMN, 2);
if (!in_array('idx_hwi_deploy_job_hostname_status', $deploymentIndexes, true)) {
    throw new RuntimeException('Deployment active-host lookup index is missing. Existing indexes: ' . implode(', ', array_unique($deploymentIndexes)));
}

foreach ([
    'hardware_inventory_snapshots' => 'ft_hwi_snapshot_payload',
    'hardware_inventory_notes' => 'ft_hwi_notes_note',
    'hardware_inventory_tags' => 'ft_hwi_tags_tag',
] as $table => $index) {
    $q = $pdo->prepare('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=? AND index_type=\'FULLTEXT\'');
    $q->execute([$table,$index]);
    if ((int) $q->fetchColumn() !== 1) throw new RuntimeException("Missing FULLTEXT index {$index} on {$table}.");
}

$pdo->beginTransaction();
try {
    $pdo->exec("INSERT INTO users (username) VALUES ('hwi-ci-user')");
    $userId = (int) $pdo->lastInsertId();
    $agentUuid = '11111111-2222-4333-8444-555555555555';
    $q = $pdo->prepare("INSERT INTO hardware_inventory_agents (agent_uuid, token_hash, token_label) VALUES (?, ?, ?)");
    $q->execute([$agentUuid, str_repeat('a', 64), 'CI test agent']);

    $agentId = (int) $pdo->lastInsertId();

    $q = $pdo->prepare("INSERT INTO hardware_inventory_deployment_batches (batch_uuid,created_by,status,total_jobs) VALUES (?,?,'queued',1)");
    $q->execute(['cccccccc-dddd-4eee-8fff-000000000001',$userId]);
    $batchId = (int)$pdo->lastInsertId();
    $q = $pdo->prepare("INSERT INTO hardware_inventory_deployment_jobs (batch_id,agent_id,hostname,status,secret_ciphertext) VALUES (?,?,'CI-WS','queued',?)");
    $q->execute([$batchId,$agentId,base64_encode(random_bytes(64))]);
    $q = $pdo->prepare("SELECT status,hostname FROM hardware_inventory_deployment_jobs WHERE batch_id=?");
    $q->execute([$batchId]);
    $deploymentJob = $q->fetch(PDO::FETCH_ASSOC);
    if (!$deploymentJob || $deploymentJob['status'] !== 'queued' || $deploymentJob['hostname'] !== 'CI-WS') {
        throw new RuntimeException('Durable per-device deployment job did not persist.');
    }

    $q = $pdo->prepare("INSERT INTO hardware_inventory_snapshots (agent_id, captured_at, payload_sha256, payload_json) VALUES (?, NOW(), ?, ?)");
    $q->execute([$agentId, str_repeat('b', 64), '{"computer":{"hostname":"CI-WS"}}']);
    $q = $pdo->prepare("INSERT INTO hardware_inventory_events (agent_id, event_uuid, event_type, occurred_at, payload_json) VALUES (?, ?, 'ci_test', NOW(), '{}')");
    $q->execute([$agentId, 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee']);
    $q = $pdo->prepare("INSERT INTO hardware_inventory_nonces (agent_id, nonce) VALUES (?, ?)");
    $q->execute([$agentId, 'bbbbbbbb-cccc-4ddd-8eee-ffffffffffff']);
    $q = $pdo->prepare("INSERT INTO hardware_inventory_notes (agent_id, note, created_by) VALUES (?, 'migration smoke test', ?)");
    $q->execute([$agentId, $userId]);
    $q = $pdo->prepare("INSERT INTO hardware_inventory_tags (agent_id, tag, created_by) VALUES (?, 'ci-test', ?)");
    $q->execute([$agentId, $userId]);
    $q = $pdo->prepare("INSERT INTO hardware_inventory_profiles (agent_id, profile_json, updated_by) VALUES (?, ?, ?)");
    $q->execute([$agentId, '{"manual_field":"preserved"}', $userId]);

    $q = $pdo->prepare('SELECT profile_json FROM hardware_inventory_profiles WHERE agent_id = ?');
    $q->execute([$agentId]);
    if ($q->fetchColumn() !== '{"manual_field":"preserved"}') {
        throw new RuntimeException('Manual profile data did not persist.');
    }

    // Exercise the same retention semantics used by the maintenance command:
    // keep the newest two snapshots per agent even when they are older than cutoff.
    foreach (['2020-01-01 00:00:00', '2021-01-01 00:00:00', '2022-01-01 00:00:00', '2023-01-01 00:00:00'] as $index => $capturedAt) {
        $q = $pdo->prepare('INSERT INTO hardware_inventory_snapshots (agent_id, captured_at, payload_sha256, payload_json) VALUES (?, ?, ?, ?)');
        $q->execute([$agentId, $capturedAt, hash('sha256', 'retention-' . $index), '{}']);
    }
    $retentionSql = "DELETE FROM hardware_inventory_snapshots
        WHERE captured_at < '2025-01-01 00:00:00'
          AND id NOT IN (
            SELECT id FROM (
              SELECT s1.id FROM hardware_inventory_snapshots s1
              WHERE (SELECT COUNT(*) FROM hardware_inventory_snapshots s2
                     WHERE s2.agent_id=s1.agent_id
                       AND (s2.captured_at>s1.captured_at OR (s2.captured_at=s1.captured_at AND s2.id>s1.id))) < 2
            ) retained
          )
        LIMIT 1000";
    $pdo->exec($retentionSql);
    $q = $pdo->prepare('SELECT COUNT(*) FROM hardware_inventory_snapshots WHERE agent_id = ?');
    $q->execute([$agentId]);
    if ((int) $q->fetchColumn() !== 2) {
        throw new RuntimeException('Snapshot retention did not preserve exactly the two newest snapshots.');
    }

    $pdo->prepare('UPDATE hardware_inventory_events SET received_at = ? WHERE agent_id = ?')->execute(['2020-01-01 00:00:00', $agentId]);
    $pdo->prepare('UPDATE hardware_inventory_nonces SET seen_at = ? WHERE agent_id = ?')->execute(['2020-01-01 00:00:00', $agentId]);
    $pdo->exec("DELETE FROM hardware_inventory_events WHERE received_at < '2025-01-01 00:00:00' LIMIT 1000");
    $pdo->exec("DELETE FROM hardware_inventory_nonces WHERE seen_at < '2025-01-01 00:00:00' LIMIT 1000");
    foreach (['hardware_inventory_events', 'hardware_inventory_nonces'] as $retainedTable) {
        $q = $pdo->prepare("SELECT COUNT(*) FROM {$retainedTable} WHERE agent_id = ?");
        $q->execute([$agentId]);
        if ((int) $q->fetchColumn() !== 0) {
            throw new RuntimeException("Retention did not clear expired records from {$retainedTable}.");
        }
    }

    $pdo->prepare('INSERT INTO hardware_inventory_previous_tokens (agent_id,token_hash,expires_at) VALUES (?,?,DATE_ADD(NOW(), INTERVAL 7 DAY))')->execute([$agentId, str_repeat('c',64)]);
    $pdo->prepare('INSERT INTO hardware_inventory_previous_tokens (agent_id,token_hash,expires_at) VALUES (?,?,DATE_ADD(NOW(), INTERVAL 7 DAY))')->execute([$agentId, str_repeat('d',64)]);
    $pdo->prepare('INSERT INTO hardware_inventory_rate_limits (scope_type,scope_key,window_started_at,request_count) VALUES (?,?,NOW(),1)')->execute(['agent', (string) $agentId]);
    $q = $pdo->prepare('SELECT token_hash FROM hardware_inventory_previous_tokens WHERE agent_id=? AND expires_at>NOW()');
    $q->execute([$agentId]);
    if ($q->fetchColumn() !== str_repeat('c',64)) throw new RuntimeException('Previous token grace record did not persist.');
    $q = $pdo->prepare('SELECT COUNT(*) FROM hardware_inventory_previous_tokens WHERE agent_id=? AND expires_at>NOW()');
    $q->execute([$agentId]);
    if ((int) $q->fetchColumn() !== 2) throw new RuntimeException('Multiple token rotations did not preserve both rollback tokens.');
    $pdo->prepare('UPDATE hardware_inventory_previous_tokens SET expires_at=? WHERE agent_id=?')->execute(['2020-01-01 00:00:00', $agentId]);
    $pdo->prepare('DELETE FROM hardware_inventory_previous_tokens WHERE expires_at<NOW()')->execute();
    $pdo->prepare('UPDATE hardware_inventory_rate_limits SET window_started_at=? WHERE scope_key=?')->execute(['2020-01-01 00:00:00', (string) $agentId]);
    $pdo->exec('DELETE FROM hardware_inventory_rate_limits WHERE window_started_at < NOW() - INTERVAL 1 DAY');
    $q = $pdo->prepare('SELECT COUNT(*) FROM hardware_inventory_rate_limits WHERE scope_key=?');
    $q->execute([(string) $agentId]);
    if ((int) $q->fetchColumn() !== 0) throw new RuntimeException('Expired rate-limit window was not cleaned.');

    $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
    $q = $pdo->prepare('SELECT created_by FROM hardware_inventory_notes WHERE agent_id = ?');
    $q->execute([$agentId]);
    if ($q->fetchColumn() !== null) {
        throw new RuntimeException('User deletion did not preserve note with a null author.');
    }

    $pdo->prepare('DELETE FROM hardware_inventory_agents WHERE id = ?')->execute([$agentId]);
    foreach (['hardware_inventory_snapshots', 'hardware_inventory_events', 'hardware_inventory_nonces', 'hardware_inventory_notes', 'hardware_inventory_tags', 'hardware_inventory_profiles', 'hardware_inventory_previous_tokens'] as $table) {
        $q = $pdo->query("SELECT COUNT(*) FROM {$table}");
        if ((int) $q->fetchColumn() !== 0) {
            throw new RuntimeException("Agent cascade cleanup failed for {$table}.");
        }
    }
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $e;
}

require_once $root . '/modules/hardware-inventory/DeploymentQueue.php';
$queueAgentUuid = '22222222-3333-4444-8555-666666666666';
$pdo->prepare("INSERT INTO hardware_inventory_agents (agent_uuid,token_hash,token_label) VALUES (?,?,?)")
    ->execute([$queueAgentUuid,str_repeat('e',64),'Queue CI agent']);
$queueAgentId = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO hardware_inventory_deployment_batches (batch_uuid,status,total_jobs) VALUES (?,'queued',1)")
    ->execute(['dddddddd-eeee-4fff-8000-000000000002']);
$queueBatchId = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO hardware_inventory_deployment_jobs (batch_id,agent_id,hostname,status,secret_ciphertext) VALUES (?,?,'QUEUE-CI','queued',?)")
    ->execute([$queueBatchId,$queueAgentId,base64_encode(random_bytes(64))]);
$claimed = hwi_deployment_claim($pdo,'ci-worker-1');
if (!$claimed || (int)$claimed['attempt_count'] !== 1 || empty($claimed['lease_token'])) throw new RuntimeException('Deployment worker did not claim a leased per-device job.');
hwi_deployment_finish($pdo,$claimed,'queued','temporary network failure',60);
$pdo->prepare('UPDATE hardware_inventory_deployment_jobs SET next_attempt_at=NOW() WHERE id=?')->execute([(int)$claimed['id']]);
$claimedAgain = hwi_deployment_claim($pdo,'ci-worker-2');
if (!$claimedAgain || (int)$claimedAgain['attempt_count'] !== 2) throw new RuntimeException('Retryable deployment job was not safely claimable again.');
hwi_deployment_finish($pdo,$claimedAgain,'succeeded','');
$q = $pdo->prepare('SELECT status,secret_ciphertext FROM hardware_inventory_deployment_jobs WHERE id=?');
$q->execute([(int)$claimedAgain['id']]);
$finishedJob = $q->fetch(PDO::FETCH_ASSOC);
if (!$finishedJob || $finishedJob['status'] !== 'succeeded' || $finishedJob['secret_ciphertext'] !== null) throw new RuntimeException('Terminal deployment job did not clear its encrypted credential payload.');
$q = $pdo->prepare('SELECT status,succeeded_jobs FROM hardware_inventory_deployment_batches WHERE id=?');
$q->execute([$queueBatchId]);
$finishedBatch = $q->fetch(PDO::FETCH_ASSOC);
if (!$finishedBatch || $finishedBatch['status'] !== 'completed' || (int)$finishedBatch['succeeded_jobs'] !== 1) throw new RuntimeException('Deployment batch counters/status were not finalized after success.');
$pdo->prepare('DELETE FROM hardware_inventory_deployment_batches WHERE id=?')->execute([$queueBatchId]);
$pdo->prepare('DELETE FROM hardware_inventory_agents WHERE id=?')->execute([$queueAgentId]);

// Scale contract: enqueue and claim 600 independent devices, cycling three worker identities.
$scaleBatchUuid = 'eeeeeeee-ffff-4000-8000-000000000003';
$pdo->prepare("INSERT INTO hardware_inventory_deployment_batches (batch_uuid,status,total_jobs) VALUES (?,'queued',600)")
    ->execute([$scaleBatchUuid]);
$scaleBatchId = (int)$pdo->lastInsertId();
$insertAgent = $pdo->prepare("INSERT INTO hardware_inventory_agents (agent_uuid,token_hash,token_label) VALUES (?,?,?)");
$insertJob = $pdo->prepare("INSERT INTO hardware_inventory_deployment_jobs (batch_id,agent_id,hostname,status,secret_ciphertext) VALUES (?,?,?,'queued',?)");
for ($i=1; $i<=600; $i++) {
    $uuid = sprintf('33333333-4444-4555-8666-%012d',$i);
    $insertAgent->execute([$uuid,hash('sha256','queue-scale-'.$i),'Queue scale CI']);
    $agentId = (int)$pdo->lastInsertId();
    $insertJob->execute([$scaleBatchId,$agentId,sprintf('QUEUE-%04d',$i),base64_encode(random_bytes(64))]);
}
$claimedIds = [];
for ($i=0; $i<600; $i++) {
    $job = hwi_deployment_claim($pdo,'scale-worker-'.($i%3));
    if (!$job || (int)$job['batch_id'] !== $scaleBatchId) throw new RuntimeException('600-device queue lost a job or claimed a job from another batch.');
    $jobId = (int)$job['id'];
    if (isset($claimedIds[$jobId])) throw new RuntimeException('A deployment job was claimed more than once.');
    $claimedIds[$jobId] = true;
    hwi_deployment_finish($pdo,$job,'succeeded','');
}
$q = $pdo->prepare('SELECT status,total_jobs,succeeded_jobs FROM hardware_inventory_deployment_batches WHERE id=?');
$q->execute([$scaleBatchId]);
$scaleBatch = $q->fetch(PDO::FETCH_ASSOC);
if (!$scaleBatch || $scaleBatch['status'] !== 'completed' || (int)$scaleBatch['total_jobs'] !== 600 || (int)$scaleBatch['succeeded_jobs'] !== 600 || count($claimedIds)!==600) {
    throw new RuntimeException('600-device queue scale contract did not complete exactly once per device.');
}
$pdo->prepare('DELETE FROM hardware_inventory_deployment_batches WHERE id=?')->execute([$scaleBatchId]);
$pdo->exec("DELETE FROM hardware_inventory_agents WHERE agent_uuid LIKE '33333333-4444-4555-8666-%'");


echo "Hardware Inventory DB: 9 tables, repeatability, CRUD, FK, cascade, retention and independent permission migration checks passed.\\n";
