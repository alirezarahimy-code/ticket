<?php
declare(strict_types=1);

/**
 * Installation diagnostics for the module.
 *
 * The updater records every migration it runs in `schema_updates`, keyed by the
 * file name. A cumulative package therefore legitimately runs only the migrations
 * that were not applied before, so an administrator who installs the same release
 * twice sees "1 migration". This helper turns that into a visible checklist:
 * which of the module's migrations are recorded, which tables and columns exist.
 */

/** The migrations that belong to this module, in order. */
function hwi_module_migrations(): array
{
    return [
        '053-hardware-inventory-core.sql',
        '044-hardware-inventory-notes-and-tags.sql',
        '045-hardware-inventory-profiles.sql',
        '046-hardware-inventory-security-hardening.sql',
        '047-hardware-inventory-independent-permissions.sql',
        '048-hardware-inventory-view-permission-dependency.sql',
        '049-hardware-inventory-search-index.sql',
        '050-hardware-inventory-handovers.sql',
        '052-hardware-inventory-switches.sql',
        '054-hardware-inventory-ocs-credentials.sql',
    ];
}

/**
 * @return array{applied: array<string,bool>, tables: array<string,bool>, columns: array<string,bool>, ok: bool}
 */
function hwi_installation_status(PDO $pdo): array
{
    $applied = [];
    $recorded = [];
    if (hwi_table_exists($pdo, 'schema_updates')) {
        try {
            $stmt = $pdo->query('SELECT migration FROM schema_updates');
            foreach ((array) $stmt->fetchAll(PDO::FETCH_COLUMN) as $name) {
                $recorded[(string) $name] = true;
            }
        } catch (Throwable) {
            $recorded = [];
        }
    }
    foreach (hwi_module_migrations() as $migration) {
        $applied[$migration] = isset($recorded[$migration]);
    }

    $tables = [];
    foreach ([
        'hardware_inventory_agents',
        'hardware_inventory_snapshots',
        'hardware_inventory_profiles',
        'hardware_inventory_events',
        'hardware_inventory_notes',
        'hardware_inventory_tags',
        'hardware_inventory_handovers',
        'hardware_inventory_nonces',
        'hardware_inventory_previous_tokens',
        'hardware_inventory_rate_limits',
        'hardware_inventory_switches',
        'hardware_inventory_switch_links',
    ] as $table) {
        $tables[$table] = hwi_table_exists($pdo, $table);
    }

    // Only columns the module really reads are checked. They are split in two groups so
    // an optional add-on never blocks the page: `required` stops the page, `optional`
    // is reported as information only.
    $requiredColumns = [
        ['hardware_inventory_agents', 'agent_uuid'],
        ['hardware_inventory_agents', 'token_hash'],
        ['hardware_inventory_snapshots', 'payload_sha256'],
        ['hardware_inventory_snapshots', 'payload_json'],
        ['hardware_inventory_snapshots', 'search_text'],
        ['hardware_inventory_profiles', 'profile_json'],
        ['hardware_inventory_switch_links', 'mac'],
        ['hardware_inventory_switch_links', 'ip'],
        ['hardware_inventory_switch_links', 'switch_ip'],
        ['hardware_inventory_switch_links', 'switch_name'],
        ['hardware_inventory_switch_links', 'switch_port'],
        ['hardware_inventory_switch_links', 'switch_port_desc'],
        ['hardware_inventory_switch_links', 'updated_at'],
        ['hardware_inventory_switches', 'switch_ip'],
        ['hardware_inventory_switches', 'community'],
        ['hardware_inventory_switches', 'version'],
        ['hardware_inventory_switches', 'system_name'],
        ['hardware_inventory_switches', 'system_description'],
        ['hardware_inventory_switches', 'last_seen_at'],
        ['hardware_inventory_switches', 'created_at'],
    ];
    $optionalColumns = [
        ['hardware_inventory_agents', 'machine_guid'],
        ['hardware_inventory_agents', 'last_seen_at'],
    ];
    $ocsTables = [];
    foreach (['hardware_inventory_ocs_credentials', 'hardware_inventory_ocs_previous_tokens'] as $table) {
        $ocsTables[$table] = hwi_table_exists($pdo, $table);
    }
    $columns = [];
    foreach ($requiredColumns as [$table, $column]) {
        $columns[$table . '.' . $column] = hwi_column_exists($pdo, $table, $column);
    }
    $optional = [];
    foreach ($optionalColumns as [$table, $column]) {
        $optional[$table . '.' . $column] = hwi_column_exists($pdo, $table, $column);
    }

    $missingTables = array_keys(array_filter($tables, static fn (bool $exists): bool => !$exists));
    $missingColumns = array_keys(array_filter($columns, static fn (bool $exists): bool => !$exists));
    // Only the real schema effects block the page. A migration row can legitimately be
    // missing (fresh import, restored dump, or a package that renamed the file), and the
    // page must still work when the tables and columns it needs are there.
    $reasons = [];
    foreach ($missingTables as $table) {
        $reasons[] = 'جدول غایب: ' . $table;
    }
    foreach ($missingColumns as $column) {
        $reasons[] = 'ستون غایب: ' . $column;
    }
    $unrecorded = array_keys(array_filter($applied, static fn (bool $done): bool => !$done));

    return [
        'applied' => $applied,
        'tables' => $tables,
        'columns' => $columns,
        'optional' => $optional,
        'ocs_tables' => $ocsTables,
        'reasons' => $reasons,
        'unrecorded' => $unrecorded,
        'ok' => $reasons === [],
    ];
}

function hwi_table_exists(PDO $pdo, string $table): bool
{
    try {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $stmt->execute([$table]);
        return (int) $stmt->fetchColumn() > 0;
    } catch (Throwable) {
        return false;
    }
}

function hwi_column_exists(PDO $pdo, string $table, string $column): bool
{
    try {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $stmt->execute([$table, $column]);
        return (int) $stmt->fetchColumn() > 0;
    } catch (Throwable) {
        return false;
    }
}
