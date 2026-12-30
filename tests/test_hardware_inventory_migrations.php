<?php
declare(strict_types=1);

function hwi_fixture_env(string $key): string
{
    $value = getenv($key);
    if ($value === false || ($key !== 'HWI_DB_PASSWORD' && $value === '')) {
        throw new RuntimeException('Set '.$key.' explicitly for the disposable HWI test database.');
    }
    if ($key === 'HWI_DB_NAME' && !preg_match('/^hwi_(?:test|updater_test)(?:_[a-zA-Z0-9]+)?$/D', $value)) {
        throw new RuntimeException('Only a disposable hwi_test or hwi_updater_test database is allowed.');
    }
    return $value;
}


$host = getenv('HWI_DB_HOST') ?: '127.0.0.1';
$port = getenv('HWI_DB_PORT') ?: '3306';
$name = hwi_fixture_env('HWI_DB_NAME');
$user = hwi_fixture_env('HWI_DB_USER');
$pass = hwi_fixture_env('HWI_DB_PASSWORD');
$pdo = new PDO(
    "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
    $user,
    $pass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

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
    'migrations/053-hardware-inventory-core.sql',
    'migrations/044-hardware-inventory-notes-and-tags.sql',
    'migrations/045-hardware-inventory-profiles.sql',
    'migrations/046-hardware-inventory-security-hardening.sql',
    'migrations/047-hardware-inventory-independent-permissions.sql',
    'migrations/048-hardware-inventory-view-permission-dependency.sql',
    'migrations/049-hardware-inventory-search-index.sql',
    'migrations/050-hardware-inventory-handovers.sql',
    'migrations/052-hardware-inventory-switches.sql',
    'migrations/054-hardware-inventory-ocs-credentials.sql',
];

$legacyOcsAgentId = 0;
$legacyOcsHash = hash('sha256', 'r27-ocs-token-before-separation');
$legacyTicketHash = hash('sha256', 'ticket-agent-token-before-r27-ocs');
$legacyOcsNoGraceHash = hash('sha256', 'r27-ocs-token-without-grace');
$legacyOcsNoGraceAgentId = 0;
foreach ($migrations as $path) {
    if ($path === 'migrations/054-hardware-inventory-ocs-credentials.sql') {
        $legacyInsert = $pdo->prepare("INSERT INTO hardware_inventory_agents (agent_uuid,token_hash,token_label,hostname,is_enabled) VALUES (?,?,?,?,1)");
        $legacyInsert->execute(['99999999-8888-4777-8666-555555555555', $legacyOcsHash, 'OCS GPO: LEGACY-W7', 'LEGACY-W7']);
        $legacyOcsAgentId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO hardware_inventory_previous_tokens(agent_id,token_hash,expires_at) VALUES(?,?,DATE_ADD(NOW(), INTERVAL 7 DAY))')
            ->execute([$legacyOcsAgentId, $legacyTicketHash]);
        $legacyInsert->execute(['99999999-8888-4777-8666-555555555556', $legacyOcsNoGraceHash, 'OCS GPO: LEGACY-W7-NOGRACE', 'LEGACY-W7-NOGRACE']);
        $legacyOcsNoGraceAgentId = (int) $pdo->lastInsertId();
    }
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

// Migration 054 must split the old r27 OCS hash from the Ticket Agent hash.
$legacyAgent = $pdo->prepare('SELECT token_hash,token_label FROM hardware_inventory_agents WHERE id=?');
$legacyAgent->execute([$legacyOcsAgentId]);
$legacyAgentRow = $legacyAgent->fetch(PDO::FETCH_ASSOC);
$legacyOcsCredential = $pdo->prepare('SELECT token_hash FROM hardware_inventory_ocs_credentials WHERE agent_id=?');
$legacyOcsCredential->execute([$legacyOcsAgentId]);
if (!is_array($legacyAgentRow)
    || !hash_equals($legacyTicketHash, (string) $legacyAgentRow['token_hash'])
    || (string) $legacyAgentRow['token_label'] !== 'Ticket Agent (restored from pre-OCS token)'
    || !hash_equals($legacyOcsHash, (string) $legacyOcsCredential->fetchColumn())) {
    throw new RuntimeException('Migration 054 did not split the r27 OCS token from the existing Ticket Agent token.');
}
$oldGraceCount = $pdo->prepare('SELECT COUNT(*) FROM hardware_inventory_previous_tokens WHERE agent_id=?');
$oldGraceCount->execute([$legacyOcsAgentId]);
if ((int) $oldGraceCount->fetchColumn() !== 0) {
    throw new RuntimeException('Migration 054 left shared old OCS grace hashes in the Ticket Agent token table.');
}

$noGraceAgent = $pdo->prepare('SELECT token_hash,token_label FROM hardware_inventory_agents WHERE id=?');
$noGraceAgent->execute([$legacyOcsNoGraceAgentId]);
$noGraceAgentRow = $noGraceAgent->fetch(PDO::FETCH_ASSOC);
$noGraceOcsCredential = $pdo->prepare('SELECT token_hash FROM hardware_inventory_ocs_credentials WHERE agent_id=?');
$noGraceOcsCredential->execute([$legacyOcsNoGraceAgentId]);
if (!is_array($noGraceAgentRow)
    || hash_equals($legacyOcsNoGraceHash, (string) $noGraceAgentRow['token_hash'])
    || (string) $noGraceAgentRow['token_label'] !== 'Ticket Agent token requires reissue'
    || !hash_equals($legacyOcsNoGraceHash, (string) $noGraceOcsCredential->fetchColumn())) {
    throw new RuntimeException('Migration 054 did not isolate OCS credentials when the pre-OCS Ticket Agent token grace hash had expired.');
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
    'hardware_inventory_ocs_credentials',
    'hardware_inventory_ocs_previous_tokens',
    'hardware_inventory_rate_limits',
    'hardware_inventory_handovers',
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

foreach ([
    'hardware_inventory_snapshots' => 'ft_hwi_snapshot_search',
    'hardware_inventory_notes' => 'ft_hwi_notes_note',
    'hardware_inventory_tags' => 'ft_hwi_tags_tag',
] as $table => $index) {
    $q = $pdo->prepare('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=? AND index_type=\'FULLTEXT\'');
    $q->execute([$table,$index]);
    if ((int) $q->fetchColumn() !== 1) throw new RuntimeException("Missing FULLTEXT index {$index} on {$table}.");
}

$columns = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');
foreach (['hardware_inventory_snapshots'=>['search_text'],
    'hardware_inventory_switch_links'=>['mac','ip','switch_name','switch_ip','switch_port','switch_port_desc','updated_at'],
    'hardware_inventory_switches'=>['switch_ip','community','version','system_name','system_description','last_seen_at','created_at']] as $table => $required) {
    foreach ($required as $column) {
        $columns->execute([$table,$column]);
        if ((int)$columns->fetchColumn() !== 1) throw new RuntimeException("Missing {$table}.{$column}");
    }
}
$indexes = $pdo->query("SELECT index_name,column_name FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='hardware_inventory_snapshots'")->fetchAll(PDO::FETCH_KEY_PAIR);
if (($indexes['ft_hwi_snapshot_search'] ?? null) !== 'search_text' || isset($indexes['ft_hwi_snapshot_payload'])) {
    throw new RuntimeException('Migration 049 search index layout is wrong.');
}

$pdo->beginTransaction();
try {
    $pdo->exec("INSERT INTO users (username) VALUES ('hwi-ci-user')");
    $userId = (int) $pdo->lastInsertId();
    $agentUuid = '11111111-2222-4333-8444-555555555555';
    $q = $pdo->prepare("INSERT INTO hardware_inventory_agents (agent_uuid, token_hash, token_label) VALUES (?, ?, ?)");
    $q->execute([$agentUuid, str_repeat('a', 64), 'CI test agent']);
    $agentId = (int) $pdo->lastInsertId();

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

echo "Hardware Inventory DB: 9 tables, repeatability, CRUD, FK, cascade, retention and independent permission migration checks passed.\\n";
