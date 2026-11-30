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

$pdo->exec("CREATE TABLE IF NOT EXISTS users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(190) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$root = dirname(__DIR__);
$migrations = [
    'migrations/043-hardware-inventory-core.sql',
    'migrations/044-hardware-inventory-notes-and-tags.sql',
    'migrations/045-hardware-inventory-profiles.sql',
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

$requiredTables = [
    'hardware_inventory_agents',
    'hardware_inventory_snapshots',
    'hardware_inventory_events',
    'hardware_inventory_nonces',
    'hardware_inventory_notes',
    'hardware_inventory_tags',
    'hardware_inventory_profiles',
];
foreach ($requiredTables as $table) {
    $q = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
    $q->execute([$table]);
    if ((int) $q->fetchColumn() !== 1) {
        throw new RuntimeException("Missing migrated table: {$table}");
    }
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
              SELECT id FROM (
                SELECT id, ROW_NUMBER() OVER (PARTITION BY agent_id ORDER BY captured_at DESC, id DESC) AS rn
                FROM hardware_inventory_snapshots
              ) ranked WHERE rn <= 2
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

    $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
    $q = $pdo->prepare('SELECT created_by FROM hardware_inventory_notes WHERE agent_id = ?');
    $q->execute([$agentId]);
    if ($q->fetchColumn() !== null) {
        throw new RuntimeException('User deletion did not preserve note with a null author.');
    }

    $pdo->prepare('DELETE FROM hardware_inventory_agents WHERE id = ?')->execute([$agentId]);
    foreach (['hardware_inventory_snapshots', 'hardware_inventory_events', 'hardware_inventory_nonces', 'hardware_inventory_notes', 'hardware_inventory_tags', 'hardware_inventory_profiles'] as $table) {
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

echo "Hardware Inventory MariaDB: 7 tables, repeatability, CRUD, FK, cascade and retention checks passed.\\n";
