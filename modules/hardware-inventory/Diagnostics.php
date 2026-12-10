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
        '043-hardware-inventory-core.sql',
        '044-hardware-inventory-notes-and-tags.sql',
        '045-hardware-inventory-profiles.sql',
        '046-hardware-inventory-security-hardening.sql',
        '047-hardware-inventory-independent-permissions.sql',
        '048-hardware-inventory-view-permission-dependency.sql',
        '049-hardware-inventory-search-index.sql',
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
        'hardware_inventory_nonces',
        'hardware_inventory_previous_tokens',
        'hardware_inventory_rate_limits',
    ] as $table) {
        $tables[$table] = hwi_table_exists($pdo, $table);
    }

    $columns = [];
    foreach ([
        ['hardware_inventory_snapshots', 'search_text'],
        ['hardware_inventory_snapshots', 'machine_guid'],
        ['hardware_inventory_profiles', 'field_key'],
    ] as [$table, $column]) {
        $columns[$table . '.' . $column] = hwi_column_exists($pdo, $table, $column);
    }

    return [
        'applied' => $applied,
        'tables' => $tables,
        'columns' => $columns,
        'ok' => !in_array(false, $applied, true) && !in_array(false, $tables, true) && !in_array(false, $columns, true),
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
