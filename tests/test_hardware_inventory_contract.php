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
$retention = $read('tools/maintain-hardware-inventory.php');
$transportSource = $read('modules/hardware-inventory/agent/HardwareInventory.Agent/InventoryTransport.cs');
require_once $root . '/modules/hardware-inventory/Profile.php';
$profileSections = hwi_profile_sections();
$profileFields = [];
foreach ($profileSections as $section) foreach ($section['fields'] as $field) $profileFields[] = $field;
$automaticKeys = array_column(array_values(array_filter($profileFields, static fn(array $field): bool => !empty($field['auto']))), 'key');
$manualKeys = array_column(array_values(array_filter($profileFields, static fn(array $field): bool => empty($field['auto']))), 'key');
$sampleMapped = hwi_profile_auto_values([
    'computer' => ['hostname' => 'WS-001', 'model' => 'Model X', 'current_user' => 'ORG\\user'],
    'bios' => ['SerialNumber' => 'BIOS-123'],
    'operating_system' => ['Caption' => 'Windows 11', 'Version' => '10.0', 'SerialNumber' => 'OS-ID'],
    'processors' => [['Name' => 'CPU Test', 'ProcessorId' => 'CPU-ID', 'NumberOfCores' => 8]],
    'memory_modules' => [['Capacity' => 17179869184, 'Manufacturer' => 'Test']],
    'physical_disks' => [['Model' => 'SSD Test', 'Size' => 512000000000]],
    'network_adapters' => [['IPAddress' => ['10.0.0.1'], 'MACAddress' => '00-11-22-33-44-55', 'Description' => 'Ethernet']],
    'network_interfaces' => [['status' => 'Up']],
    'directory' => ['status' => 'synchronized', 'online' => true, 'last_logon' => '2026-01-01T00:00:00Z']
]);
$check('profile catalog contains exactly 76 fields', count($profileFields) === 76);
$check('profile catalog classifies 51 automatic and 25 manual fields', count($automaticKeys) === 51 && count($manualKeys) === 25);
$check('every automatic source field has a collector mapping', array_diff($automaticKeys, array_keys($sampleMapped)) === []);
$check('sample profile mapping resolves machine identity and CPU', ($sampleMapped['hostname'] ?? '') === 'WS-001' && ($sampleMapped['machine_serial'] ?? '') === 'BIOS-123' && ($sampleMapped['cpu_model'] ?? '') === 'CPU Test');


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
$check('installed software collector scans machine-wide and loaded user hives', str_contains($agent, 'RegistryHive.Users') && str_contains($agent, 'RegistryHive.LocalMachine'));
$check('loaded domain user SID filter matches four SID sub-authorities', str_contains($agent, '(?:5-21-(?:\\d+-){3}\\d+') );
$check('installed software collector avoids LocalSystem CurrentUser false inventory', !str_contains($agent, 'RegistryHive.CurrentUser'));
$check('installed software collector records user scope and SID', str_contains($agent, 'user_sid=userSid') && str_contains($agent, 'scope'));
$check('Windows service name matches installer service name', str_contains($read('modules/hardware-inventory/agent/HardwareInventory.Agent/Program.cs'), 'ServiceName="TicketHardwareInventory"') && str_contains($installer, 'ServiceName="TicketHardwareInventory"'));
$check('installer requires elevation and validates service operations', str_contains($installer, 'WindowsBuiltInRole]::Administrator') && str_contains($installer, 'Windows service creation failed'));
$check('Agent upgrade stages files and rolls back prior service and installation', str_contains($installer, '$stagePath') && str_contains($installer, '$backupPath') && str_contains($installer, 'previousServiceDeleted') && str_contains($installer, 'Automatic rollback'));
$check('Agent upgrade preserves identity and custom offline data location', str_contains($installer, 'AgentId mismatch') && str_contains($installer, 'oldDataDirectory') && str_contains($installer, '$tokenBackup'));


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
$check('profile automatic values are mapped from agent snapshots', str_contains($page, 'hwi_profile_auto_values') && str_contains($profile, "'machine_serial' =>") && str_contains($profile, "'SerialNumber'"));
$check('profile catalog retains all 76 source fields and 51 auto flags', substr_count($profile, '"key"') >= 76 && substr_count($profile, '"auto":true') === 51);
$check('device tags are persisted and removable', str_contains($page, 'hardware_inventory_tags') && str_contains($page, 'remove_tag'));
$check('asset tag can be maintained by authorized operator', str_contains($page, 'set_asset_tag') && str_contains($page, 'UPDATE hardware_inventory_agents SET asset_tag'));
$check('installer supports both source and extracted Agent bundle layouts', str_contains($installer, '$PublishPath = $PSScriptRoot'));
$check('installer protects token with DPAPI', str_contains($installer, 'DataProtectionScope]::LocalMachine'));
$check('uninstaller preserves local queue unless explicitly purged', str_contains($uninstaller, 'PurgeData') && str_contains($uninstaller, 'Local inventory queue and DPAPI token retained'));
$check('Agent can be enrolled from the module UI with one-time token display', str_contains($page, 'create_agent') && str_contains($page, 'hwi_agent_token_once'));
$check('Agent token rotation and revocation are available in the module UI', str_contains($page, 'rotate_agent_token') && str_contains($page, 'revoke_agent'));
$check('agent token rotation is implemented', str_contains($manage, '--rotate=') && str_contains($manage, 'token_hash=?'));
$check('agent revocation is implemented', str_contains($manage, 'is_enabled=0'));
$check('device snapshot history can select older captures', str_contains($page, 'snapshotHistory') && str_contains($page, 'snapshot=') && str_contains($page, 'LIMIT 50'));
$check('Excel export maps automatic fields from the selected snapshot', str_contains($page, '$exportAutoValues = hwi_profile_auto_values($exportPayload)') && str_contains($page, '$exportAutoValues[$field[\'key\']]'));
$check('dashboard uses organization-wide counts independent of search filter', str_contains($page, 'latest_snapshot_at') && str_contains($page, '48 HOUR') && str_contains($page, 'Agent غیرفعال'));
$check('retention command is CLI-only and defaults to dry-run', str_contains($retention, "PHP_SAPI !== 'cli'") && str_contains($retention, 'DRY RUN ONLY') && str_contains($retention, '--execute'));
$check('retention preserves latest snapshots per agent', str_contains($retention, 'ROW_NUMBER() OVER (PARTITION BY agent_id') && str_contains($retention, 'keep-latest'));
$check('retention never deletes operator notes, tags or manual profiles', str_contains($retention, 'Notes, tags, device records and manual profile fields are never deleted'));
$check('offline queue has a configurable hard safety limit', str_contains($outbox, 'MaxQueuedSnapshots') && str_contains($outbox, 'no queued data was deleted'));
$worker = $read('modules/hardware-inventory/agent/HardwareInventory.Agent/InventoryWorker.cs');
$check('Agent drains before collection and defers collection while outbox is full', str_contains($outbox, 'IsAtCapacity') && str_contains($worker, 'await Drain(ct)') && str_contains($worker, 'if(outbox.IsAtCapacity())'));
$check('Agent uses bounded batch draining for offline recovery', str_contains($worker, 'i<250') && str_contains($worker, 'FromMinutes(1)'));

$check('agent requires explicit API acknowledgement before deleting queued snapshot', str_contains($transportSource, 'acknowledged') && str_contains($transportSource, 'did not contain a valid acknowledgement'));
$check('workspace is restricted to IT/global roles', str_contains($page, "require_permission('assets.view')") && str_contains($page, 'user_service_group'));
$check('module does not write to legacy assets table', !preg_match('/\b(?:INSERT|UPDATE|DELETE)\s+(?:INTO\s+|FROM\s+)?assets\b/i', $api));

echo "Hardware Inventory contract: {$checks} checks; " . count($failures) . " failures.\n";
foreach ($failures as $failure) echo "FAIL: {$failure}\n";
exit($failures === [] ? 0 : 1);
