<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$checks = 0;
$failures = [];
$check = static function (string $name, bool $ok) use (&$checks, &$failures): void {
    $checks++;
    if (!$ok) $failures[] = $name;
};
$read = static function (string $path) use ($root): string {
    $value = file_get_contents($root . '/' . $path);
    return is_string($value) ? $value : '';
};
$migration = $read('migrations/043-hardware-inventory-core.sql');
$migration44 = $read('migrations/044-hardware-inventory-notes-and-tags.sql');
$migration45 = $read('migrations/045-hardware-inventory-profiles.sql');
$profile = $read('modules/hardware-inventory/Profile.php');
$schema = $read('schema.sql');
$api = $read('api/hardware-inventory.php');
$agent = $read('modules/hardware-inventory/agent/HardwareInventory.Agent/InventoryCollector.cs');
$directory = $read('modules/hardware-inventory/agent/HardwareInventory.Agent/DirectoryCollector.cs');
$outbox = $read('modules/hardware-inventory/agent/HardwareInventory.Agent/OutboxStore.cs');
$transport = $read('modules/hardware-inventory/agent/HardwareInventory.Agent/InventoryTransport.cs');
$installer = $read('modules/hardware-inventory/agent/install.ps1');
$uninstaller = $read('modules/hardware-inventory/agent/uninstall.ps1');
$page = $read('modules/hardware-inventory/Page.php');
$manage = $read('tools/manage-hardware-inventory-agent.php');

foreach (['hardware_inventory_agents','hardware_inventory_snapshots','hardware_inventory_events','hardware_inventory_nonces'] as $table) {
    $check("migration creates {$table}", str_contains($migration, "CREATE TABLE IF NOT EXISTS {$table}"));
    $check("fresh schema contains {$table}", str_contains($schema, "CREATE TABLE IF NOT EXISTS {$table}"));
}
$check('fresh schema records migration 043', str_contains($schema, "043-hardware-inventory-core.sql"));
$check('migration 044 creates notes and tags', str_contains($migration44, 'hardware_inventory_notes') && str_contains($migration44, 'hardware_inventory_tags'));
$check('migration 045 creates independent manual profile storage', str_contains($migration45, 'hardware_inventory_profiles') && str_contains($migration45, 'profile_json'));
$check('fresh schema includes profile storage and migration baseline', str_contains($schema, 'CREATE TABLE IF NOT EXISTS hardware_inventory_profiles') && str_contains($schema, "045-hardware-inventory-profiles.sql"));
$check('profile catalog is independent of legacy asset tables', str_contains($profile, 'function hwi_profile_sections') && !str_contains($profile, 'asset_profiles'));
$check('fresh schema contains notes and tags', str_contains($schema, 'CREATE TABLE IF NOT EXISTS hardware_inventory_notes') && str_contains($schema, 'CREATE TABLE IF NOT EXISTS hardware_inventory_tags'));
$check('API validates agent token using constant-time comparison', str_contains($api, 'hash_equals'));
$check('API enforces request timestamp window', str_contains($api, 'request_expired') && str_contains($api, '300'));
$check('API rejects replayed nonce', str_contains($api, 'nonce_replayed') && str_contains($api, 'hardware_inventory_nonces'));
$check('API enforces payload limit', str_contains($api, '8*1024*1024'));
$check('collector avoids Win32_Product', !str_contains($agent, 'Win32_Product'));
$check('collector provides profile-specific missing hardware sources', str_contains($agent, 'Win32_SystemEnclosure') && str_contains($agent, 'Win32_SoundDevice') && str_contains($agent, 'SecurityCenter2') && str_contains($agent, 'user_profile_count'));
$check('AD collector captures last logon and online state', str_contains($directory, 'lastLogonTimestamp') && str_contains($directory, 'last_seen') && str_contains($directory, 'online'));
foreach (['Win32_BIOS','Win32_Processor','Win32_BaseBoard','Win32_PhysicalMemory','Win32_DiskDrive','Win32_NetworkAdapterConfiguration','Win32_VideoController'] as $class) {
    $check("collector includes {$class}", str_contains($agent, $class));
}
$check('outbox uses SQLite WAL', str_contains($outbox, 'journal_mode=WAL'));
$check('SQLite native provider is initialized', str_contains($read('modules/hardware-inventory/agent/HardwareInventory.Agent/Program.cs'), 'Batteries_V2.Init'));
$check('offline inventory payload is DPAPI encrypted', str_contains($outbox, 'ProtectedData.Protect') && str_contains($outbox, 'ProtectedData.Unprotect'));
$check('transport requires HTTPS', str_contains($transport, 'Uri.UriSchemeHttps'));
$check('AD collector queries LDAP computer objects', str_contains($directory, 'SearchRequest') && str_contains($directory, 'distinguishedName'));
$check('AD collector includes RSOP GPO metadata', str_contains($directory, 'RSOP_GPO'));
$check('LDAP channel signing and sealing are enabled', str_contains($directory, 'SessionOptions.Signing = true') && str_contains($directory, 'SessionOptions.Sealing = true'));
$check('profile manual fields are CSRF protected and separately persisted', str_contains($page, 'save_profile') && str_contains($page, 'hardware_inventory_profiles') && str_contains($page, 'require_csrf()'));
$check('profile UI offers print and spreadsheet export', str_contains($page, 'window.print()') && str_contains($page, 'export=excel'));
$check('profile automatic values are mapped from agent snapshots', str_contains($page, 'hwi_profile_auto_values') && str_contains($profile, "'machine_serial' => $bios['SerialNumber']"));
$check('profile catalog retains all 76 source fields and 51 auto flags', substr_count($profile, '"key"') >= 76 && substr_count($profile, '"auto":true') === 51);
$check('device tags are persisted and removable', str_contains($page, 'hardware_inventory_tags') && str_contains($page, 'remove_tag'));
$check('asset tag can be maintained by authorized operator', str_contains($page, 'set_asset_tag') && str_contains($page, 'UPDATE hardware_inventory_agents SET asset_tag'));
$check('installer protects token with DPAPI', str_contains($installer, 'DataProtectionScope]::LocalMachine'));
$check('uninstaller preserves local queue unless explicitly purged', str_contains($uninstaller, 'PurgeData') && str_contains($uninstaller, 'Local inventory queue and DPAPI token retained'));
$check('agent token rotation is implemented', str_contains($manage, '--rotate=') && str_contains($manage, 'token_hash=?'));
$check('agent revocation is implemented', str_contains($manage, 'is_enabled=0'));
$check('workspace is restricted to IT/global roles', str_contains($page, "require_permission('assets.view')") && str_contains($page, 'user_service_group'));
$check('module does not write to legacy assets table', !preg_match('/\b(?:INSERT|UPDATE|DELETE)\s+(?:INTO\s+|FROM\s+)?assets\b/i', $api));

echo "Hardware Inventory contract: {$checks} checks; " . count($failures) . " failures.\n";
foreach ($failures as $failure) echo "FAIL: {$failure}\n";
exit($failures === [] ? 0 : 1);
