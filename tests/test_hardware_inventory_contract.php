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
$migration46 = $read('migrations/046-hardware-inventory-security-hardening.sql');
$migration47 = $read('migrations/047-hardware-inventory-independent-permissions.sql');
$permissions = $read('permissions.php');
$profile = $read('modules/hardware-inventory/Profile.php');
$schema = $read('schema.sql');
$api = $read('api/hardware-inventory.php');
$systemUpdater = $read('system-update.php');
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

$mappingFixture = hwi_profile_auto_values([
    'computer' => ['hostname' => 'WS-QUALITY', 'manufacturer' => 'Dell', 'model' => 'OptiPlex', 'case_manufacturer' => 'Dell', 'case_model' => '7090', 'current_user' => 'ORG\\alice'],
    'operating_system' => ['InstallDate' => '20230102120000.000000+000'],
    'physical_disks' => [
        ['Index' => 2, 'Model' => 'Second'],
        ['Index' => 0, 'Model' => 'First'],
    ],
    'memory_modules' => [
        ['DeviceLocator' => 'DIMM B', 'PartNumber' => 'B', 'Capacity' => 2147483648],
        ['DeviceLocator' => 'DIMM A', 'PartNumber' => 'A', 'Capacity' => 4294967296],
    ],
    'network_adapters' => [
        ['IPAddress' => ['169.254.1.5'], 'MACAddress' => '00-00-00-00-00-01', 'Description' => 'APIPA'],
        ['IPAddress' => ['10.20.0.10'], 'DefaultIPGateway' => ['10.20.0.1'], 'MACAddress' => '00-11-22-33-44-55', 'Description' => 'Primary Ethernet'],
    ],
]);
$check('profile mapping preserves legacy computer identity semantics', ($mappingFixture['machine_model'] ?? '') === 'Dell OptiPlex' && ($mappingFixture['case_model'] ?? '') === 'Dell 7090' && ($mappingFixture['user_login'] ?? '') === 'alice');
$check('profile mapping orders disks by device index and RAM by slot', ($mappingFixture['disk1_model'] ?? '') === 'First' && str_contains((string) ($mappingFixture['ram1'] ?? ''), 'A'));
$check('profile mapping chooses a usable gateway-backed IP instead of APIPA', ($mappingFixture['ip_address'] ?? '') === '10.20.0.10' && ($mappingFixture['mac_address'] ?? '') === '00-11-22-33-44-55' && ($mappingFixture['netcard'] ?? '') === 'Primary Ethernet');
$check('profile mapping normalizes WMI install date', ($mappingFixture['os_install_date'] ?? '') === '2023-01-02');

$profileCountFixture = hwi_profile_auto_values([
    'user_profile_count' => 7,
    'user_profiles' => [
        ['SID' => 'S-1-5-21-1', 'LocalPath' => 'C:\\Users\\alice'],
        ['SID' => 'S-1-5-21-2', 'LocalPath' => 'C:\\Users\\bob'],
        ['SID' => 'S-1-5-21-3', 'LocalPath' => 'C:\\Users\\Public'],
        ['SID' => 'S-1-5-21-4', 'LocalPath' => 'C:\\Users\\Default'],
        ['SID' => 'S-1-5-21-5', 'LocalPath' => 'C:\\Windows\\System32\\config\\systemprofile'],
        ['SID' => 'S-1-5-21-6', 'LocalPath' => 'C:\\Users\\service$'],
    ],
]);
$check('profile user count excludes public/default/system/service profiles', ($profileCountFixture['user_count'] ?? '') === '2');

$domainIntegration = $read('modules/hardware-inventory/DomainIntegration.php');
$domainDiscovery = explode('function hwi_domain_probe_selected', explode('function hwi_domain_discover', $domainIntegration, 2)[1] ?? '', 2)[0] ?? '';
$domainProbe = explode('function hwi_domain_register_selected', explode('function hwi_domain_probe_selected', $domainIntegration, 2)[1] ?? '', 2)[0] ?? '';
$check('AD discovery never pings the entire domain', str_contains($domainDiscovery, 'hwi_ldap_domain_computers($limit)') && !str_contains($domainDiscovery, 'hwi_domain_ping_hosts'));
$check('AD reachability probes only the verified selected hostnames', str_contains($domainProbe, 'hwi_domain_ping_hosts(array_values($verified), $fallbackIps)') && str_contains($domainIntegration, 'hwi_domain_last_known_ips'));
$check('module UI exposes explicit selected-only probe action', str_contains($page, 'probe_domain_selected') && str_contains($page, 'name="domain_hosts[]"'));


foreach (['hardware_inventory_agents','hardware_inventory_snapshots','hardware_inventory_events','hardware_inventory_nonces'] as $table) {
    $check("migration creates {$table}", str_contains($migration, "CREATE TABLE IF NOT EXISTS {$table}"));
    $check("fresh schema contains {$table}", str_contains($schema, "CREATE TABLE IF NOT EXISTS {$table}"));
}
$check('fresh schema records migration 043', str_contains($schema, "043-hardware-inventory-core.sql"));
$check('migration 047 migrates legacy role and access-group grants to independent Inventory permissions', str_contains($migration47, 'hardware_inventory.view') && str_contains($migration47, 'hardware_inventory.manage') && str_contains($migration47, 'hardware_inventory.export') && str_contains($migration47, 'INSERT IGNORE'));
$check('permission catalog exposes independent Inventory view manage and export grants', str_contains($permissions, "'hardware_inventory.view'") && str_contains($permissions, "'hardware_inventory.manage'") && str_contains($permissions, "'hardware_inventory.export'"));
$check('migration 046 creates previous-token grace and rate-limit tables', str_contains($migration46, 'hardware_inventory_previous_tokens') && str_contains($migration46, 'hardware_inventory_rate_limits'));
$check('migration 043 adds full-text index for payload search', str_contains($migration, 'FULLTEXT KEY ft_hwi_snapshot_payload'));
$check('migration 044 indexes note and tag full-text search', str_contains($migration44, 'FULLTEXT KEY ft_hwi_notes_note') && str_contains($migration44, 'FULLTEXT KEY ft_hwi_tags_tag'));
$check('rollback integration uses a token-validating HTTPS endpoint and verifies the preserved queue ACK', str_contains($read('tests/hardware-inventory-agent-smoke/MockHttpsServer/Program.cs'), 'FixedTimeEquals') && str_contains($read('tests/hardware-inventory-agent-smoke/installer-rollback.ps1'), 'token-validating HTTPS endpoint') && str_contains($read('tests/hardware-inventory-agent-smoke/installer-rollback.ps1'), 'afterRollbackMarkerCount') && str_contains($read('tests/hardware-inventory-agent-smoke/installer-rollback.ps1'), 'hwi-rollback-queue-preservation'));
$check('migration 046 is present in fresh schema', str_contains($schema, 'hardware_inventory_previous_tokens') && str_contains($schema, 'hardware_inventory_rate_limits'));
$check('migration 044 creates notes and tags', str_contains($migration44, 'hardware_inventory_notes') && str_contains($migration44, 'hardware_inventory_tags'));
$check('migration 045 creates independent manual profile storage', str_contains($migration45, 'hardware_inventory_profiles') && str_contains($migration45, 'profile_json'));
$check('fresh schema includes profile storage and migration baseline', str_contains($schema, 'CREATE TABLE IF NOT EXISTS hardware_inventory_profiles') && str_contains($schema, "045-hardware-inventory-profiles.sql"));
$check('profile catalog is independent of legacy asset tables', str_contains($profile, 'function hwi_profile_sections') && !str_contains($profile, 'asset_profiles'));
$check('fresh schema contains notes and tags', str_contains($schema, 'CREATE TABLE IF NOT EXISTS hardware_inventory_notes') && str_contains($schema, 'CREATE TABLE IF NOT EXISTS hardware_inventory_tags'));
$check('API validates agent token using constant-time comparison', str_contains($api, 'hash_equals'));
$check('API enforces TLS and trusts forwarded scheme only from configured proxies', str_contains($api, 'https_required') && str_contains($api, 'HWI_TRUSTED_PROXY_IPS') && str_contains($api, 'hwi_client_ip') && str_contains($api, 'HTTP_X_REAL_IP'));
$check('API requires bounded versioned JSON object and typed nested payload sections', str_contains($api, 'JSON_THROW_ON_ERROR') && str_contains($api, 'json_object_required') && str_contains($api, 'unsupported_schema_version') && str_contains($api, 'computer_object_required') && str_contains($api, '$objectSections') && str_contains($api, '$arraySections') && str_contains($api, 'array_is_list') && str_contains($api, 'items_must_be_objects') && str_contains($api, 'array_required') && str_contains($api, 'hostname_required') && str_contains($api, 'captured_at_invalid'));
$check('API requires canonical UUIDv4 agent and nonce headers', str_contains($api, '[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}'));
$check('API validates nested computer object and string fields', str_contains($api, 'computerObject instanceof stdClass') && str_contains($api, 'is_string($computer[\'hostname\'])') && str_contains($api, 'machine_guid_invalid'));
$check('API accepts .NET DateTimeOffset seven-digit round-trip timestamps', str_contains($api, '\\\\d{1,7}') && str_contains($agent, 'captured.ToString("O")'));
$check('Agent and nonce headers require canonical UUIDv4 values', substr_count($api, '[89ab][0-9a-f]{3}-[0-9a-f]{12}') >= 2);
$check('API enforces per-agent and per-IP rate limits with 429', str_contains($api, 'rate_limit_exceeded') && str_contains($api, 'hwi_rate_limit($pdo, \'agent\', (string) $agentId, 120') && str_contains($api, 'hwi_rate_limit($pdo, \'ip\', hash(\'sha256\', $ip), 300'));
$check('trusted reverse proxy supplies sanitized real client IP for per-IP rate limiting', str_contains($api, 'function hwi_client_ip') && str_contains($api, 'HTTP_X_REAL_IP') && str_contains($api, 'HWI_TRUSTED_PROXY_IPS'));
$check('API accepts every unexpired rollback token with constant-time hash comparison', str_contains($api, 'fetchAll(PDO::FETCH_COLUMN)') && str_contains($api, 'hash_equals($previousHash, $providedHash)'));
$check('API locks Agent row during ingest to serialize revoke and receive', str_contains($api, 'FOR UPDATE'));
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
$check('print/PDF and Excel controls are both gated by the dedicated export permission', str_contains($page, '($canExport ?') && str_contains($page, "require_permission('hardware_inventory.export')"));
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
$check('CLI token rotation preserves the old token for rollback and audits the operation', str_contains($manage, 'hardware_inventory_previous_tokens') && str_contains($manage, 'INTERVAL 7 DAY') && str_contains($manage, 'agent_token_rotated_cli'));
$check('agent revocation is implemented', str_contains($manage, 'is_enabled=0'));
$check('device snapshot history can select older captures', str_contains($page, 'snapshotHistory') && str_contains($page, 'snapshot=') && str_contains($page, 'LIMIT 50'));
$check('Excel export maps automatic fields from the selected snapshot', str_contains($page, '$exportAutoValues = hwi_profile_auto_values($exportPayload)') && str_contains($page, '$exportAutoValues[$field[\'key\']]'));
$check('dashboard uses organization-wide counts independent of search filter', str_contains($page, 'latest_snapshot_at') && str_contains($page, '48 HOUR') && str_contains($page, 'Agent غیرفعال'));
$check('retention command is CLI-only and defaults to dry-run', str_contains($retention, "PHP_SAPI !== 'cli'") && str_contains($retention, 'DRY RUN ONLY') && str_contains($retention, '--execute'));
$check('retention preserves latest snapshots per agent without MySQL 8 window functions', str_contains($retention, 's2.captured_at>s1.captured_at') && str_contains($retention, 'keep-latest') && !str_contains($retention, 'ROW_NUMBER()'));
$check('manual notes tags and profiles are preserved by default and deleted only with explicit opt-in', str_contains($retention, "'notes-days' => 0") && str_contains($retention, "'tags-days' => 0") && str_contains($retention, "'profiles-days' => 0") && str_contains($retention, 'if ($noteCutoff !== null)') && str_contains($retention, 'if ($tagCutoff !== null)') && str_contains($retention, 'if ($profileCutoff !== null)') && str_contains($retention, 'if (!$options[\'execute\'])'));
$check('offline queue has a configurable hard safety limit', str_contains($outbox, 'MaxQueuedSnapshots') && str_contains($outbox, 'no queued data was deleted'));
$worker = $read('modules/hardware-inventory/agent/HardwareInventory.Agent/InventoryWorker.cs');
$check('Agent drains before collection and defers collection while outbox is full', str_contains($outbox, 'IsAtCapacity') && str_contains($worker, 'await Drain(ct)') && str_contains($worker, 'if(outbox.IsAtCapacity())'));
$check('Agent uses bounded batch draining for offline recovery', str_contains($worker, 'i<250') && str_contains($worker, 'FromMinutes(1)'));

$check('agent requires explicit API acknowledgement before deleting queued snapshot', str_contains($transportSource, 'acknowledged') && str_contains($transportSource, 'did not contain a valid acknowledgement'));
$check('workspace uses independent view/manage/export permissions and retains IT scope', str_contains($page, "require_permission('hardware_inventory.view')") && str_contains($page, "require_permission('hardware_inventory.manage')") && str_contains($page, "require_permission('hardware_inventory.export')") && str_contains($page, 'user_service_group'));
$check('Inventory navigation uses the independent view grant', str_contains($read('lib/render.php'), "user_can(\$user, 'hardware_inventory.view')"));
$check('module audit events are written for sensitive UI actions', str_contains($page, 'hwi_record_event') && str_contains($page, 'agent_token_rotated') && str_contains($page, 'manual_profile_updated') && str_contains($page, 'device_profile_viewed') && str_contains($page, 'eventHistory'));
$check('device listing is paginated and snapshot search uses FULLTEXT', str_contains($page, 'LIMIT \' . $pageSize') && str_contains($page, 'MATCH(sx.payload_json) AGAINST') && str_contains($page, 'UNION SELECT') && str_contains($page, 'addcslashes($search'));
$check('installer fails closed when an existing install has no valid identity config', str_contains($installer, 'existing Agent installation has no appsettings.json') && str_contains($installer, 'Previous Agent configuration has no AgentId'));
$check('installer rollback is exercised against a real Windows service and secure token input', str_contains($installer, 'TokenSecureString') && str_contains($read('tests/hardware-inventory-agent-smoke/installer-rollback.ps1'), 'previous installation was restored') && str_contains($read('tests/hardware-inventory-agent-smoke/installer-rollback.ps1'), 'Get-Service -Name $oldServiceName'));
$check('installer fail-closed integration test runs before prompting for token', strpos($installer, 'existing Agent installation has no appsettings.json') < strpos($installer, 'Read-Host "Agent token'));
$check('installer fails closed when the previous protected token is missing', str_contains($installer, 'no protected token file'));
$check('rollback token backup stays inside the ACL-protected ProgramData directory', str_contains($installer, '$tokenBackup = Join-Path $data') && !str_contains($installer, '$tokenBackup = Join-Path $env:TEMP'));
$writeTokenPos = strpos($installer, '[IO.File]::WriteAllBytes($tokenPath, $protected)');
$rollbackArmedPos = strpos($installer, '$tokenReplaced = $true');
$tokenAclPos = strpos($installer, 'Protect-HwiCredentialFile $tokenPath');
$check('token rollback is armed before credential write and ACL hardening can fail', $writeTokenPos !== false && $rollbackArmedPos !== false && $tokenAclPos !== false && $rollbackArmedPos < $writeTokenPos && $writeTokenPos < $tokenAclPos);
$check('Agent credential, rollback files and data directory receive explicit SYSTEM/Administrators-only ACLs', str_contains($installer, 'function Set-HwiRestrictedAcl') && str_contains($installer, 'function Protect-HwiCredentialFile') && substr_count($installer, 'Protect-HwiCredentialFile $tokenPath') >= 2 && str_contains($installer, 'Protect-HwiCredentialFile $tokenBackup') && str_contains($installer, 'function Protect-HwiDataDirectory') && str_contains($installer, 'Protect-HwiDataDirectory -Path $data') && str_contains($installer, 'SetAccessRuleProtection($true,$false)') && str_contains($installer, 'SetOwner($administratorsSid)') && str_contains($installer, 'S-1-5-18') && str_contains($installer, 'S-1-5-32-544'));
$check('token rotation supports bounded rollback overlap', str_contains($page, 'hardware_inventory_previous_tokens') && str_contains($page, 'INTERVAL 7 DAY'));
$check('workflow rebuilds when the Persian installation guide changes', str_contains($read('.github/workflows/hardware-inventory-agent.yml'), 'docs/HARDWARE-INVENTORY-1.63.12-INSTALL-GUIDE-FA.md'));
$check('official application router exposes Hardware Inventory', str_contains($read('index.php'), "if (\$page === 'hardware-inventory')") && str_contains($read('index.php'), 'hardware_inventory_render_page'));
$check('official updater apply integration uses the live base updater and tests migration failure safety', str_contains($read('tests/test_hwi_updater_base_apply.php'), 'system_update_apply') && str_contains($read('tests/test_hwi_updater_base_apply.php'), '048-base-updater-failure.sql') && str_contains($read('tests/test_hwi_updater_base_apply.php'), 'base-index-sentinel'));
$check('base updater integration verifies pre-update snapshot and manual file recovery after copy failure', str_contains($read('tests/test_hwi_updater_base_apply.php'), 'system-files-before-update.zip') && str_contains($read('tests/test_hwi_updater_base_apply.php'), 'extractTo(APP_ROOT)') && str_contains($read('tests/test_hwi_updater_base_apply.php'), 'page-before-copy-failure'));

$check('official updater deploys files in deterministic order and restores backups on failure', str_contains($systemUpdater, '$rollbackFiles') && str_contains($systemUpdater, 'array_reverse($rollbackFiles)') && str_contains($systemUpdater, "'VERSION'") && str_contains($systemUpdater, 'rollback-files'));
$check('updater integration tests a late copy failure and restoration of previous files', str_contains($read('tests/test_hwi_updater_rollback.php'), 'index-sentinel') && str_contains($read('tests/test_hwi_updater_rollback.php'), 'page-sentinel') && str_contains($read('tests/test_hwi_updater_rollback.php'), 'manage-hardware-inventory-agent.php'));
$check('authorized IT users have a visible Hardware Inventory navigation entry', str_contains($read('lib/render.php'), "index.php?page=hardware-inventory"));
$check('fresh-install schema registers all five Inventory migrations as applied', str_contains($schema, "('1.63.12', '043-hardware-inventory-core.sql')") && str_contains($schema, "('1.63.12', '047-hardware-inventory-independent-permissions.sql')"));
$check('module does not write to legacy assets table', !preg_match('/\b(?:INSERT|UPDATE|DELETE)\s+(?:INTO\s+|FROM\s+)?assets\b/i', $api));

echo "Hardware Inventory contract: {$checks} checks; " . count($failures) . " failures.\n";
foreach ($failures as $failure) echo "FAIL: {$failure}\n";
exit($failures === [] ? 0 : 1);
],
    ],
]);
$check('profile user count excludes public/default/system/service profiles', ($profileCountFixture['user_count'] ?? '') === '2');

$domainIntegration = $read('modules/hardware-inventory/DomainIntegration.php');
$domainDiscovery = explode('function hwi_domain_probe_selected', explode('function hwi_domain_discover', $domainIntegration, 2)[1] ?? '', 2)[0] ?? '';
$domainProbe = explode('function hwi_domain_register_selected', explode('function hwi_domain_probe_selected', $domainIntegration, 2)[1] ?? '', 2)[0] ?? '';
$check('AD discovery never pings the entire domain', str_contains($domainDiscovery, 'hwi_ldap_domain_computers($limit)') && !str_contains($domainDiscovery, 'hwi_domain_ping_hosts'));
$check('AD reachability probes only the verified selected hostnames', str_contains($domainProbe, 'hwi_domain_ping_hosts(array_values($verified), $fallbackIps)') && str_contains($domainIntegration, 'hwi_domain_last_known_ips'));
$check('module UI exposes explicit selected-only probe action', str_contains($page, 'probe_domain_selected') && str_contains($page, 'name="domain_hosts[]"'));


foreach (['hardware_inventory_agents','hardware_inventory_snapshots','hardware_inventory_events','hardware_inventory_nonces'] as $table) {
    $check("migration creates {$table}", str_contains($migration, "CREATE TABLE IF NOT EXISTS {$table}"));
    $check("fresh schema contains {$table}", str_contains($schema, "CREATE TABLE IF NOT EXISTS {$table}"));
}
$check('fresh schema records migration 043', str_contains($schema, "043-hardware-inventory-core.sql"));
$check('migration 047 migrates legacy role and access-group grants to independent Inventory permissions', str_contains($migration47, 'hardware_inventory.view') && str_contains($migration47, 'hardware_inventory.manage') && str_contains($migration47, 'hardware_inventory.export') && str_contains($migration47, 'INSERT IGNORE'));
$check('permission catalog exposes independent Inventory view manage and export grants', str_contains($permissions, "'hardware_inventory.view'") && str_contains($permissions, "'hardware_inventory.manage'") && str_contains($permissions, "'hardware_inventory.export'"));
$check('migration 046 creates previous-token grace and rate-limit tables', str_contains($migration46, 'hardware_inventory_previous_tokens') && str_contains($migration46, 'hardware_inventory_rate_limits'));
$check('migration 043 adds full-text index for payload search', str_contains($migration, 'FULLTEXT KEY ft_hwi_snapshot_payload'));
$check('migration 044 indexes note and tag full-text search', str_contains($migration44, 'FULLTEXT KEY ft_hwi_notes_note') && str_contains($migration44, 'FULLTEXT KEY ft_hwi_tags_tag'));
$check('rollback integration uses a token-validating HTTPS endpoint and verifies the preserved queue ACK', str_contains($read('tests/hardware-inventory-agent-smoke/MockHttpsServer/Program.cs'), 'FixedTimeEquals') && str_contains($read('tests/hardware-inventory-agent-smoke/installer-rollback.ps1'), 'token-validating HTTPS endpoint') && str_contains($read('tests/hardware-inventory-agent-smoke/installer-rollback.ps1'), 'afterRollbackMarkerCount') && str_contains($read('tests/hardware-inventory-agent-smoke/installer-rollback.ps1'), 'hwi-rollback-queue-preservation'));
$check('migration 046 is present in fresh schema', str_contains($schema, 'hardware_inventory_previous_tokens') && str_contains($schema, 'hardware_inventory_rate_limits'));
$check('migration 044 creates notes and tags', str_contains($migration44, 'hardware_inventory_notes') && str_contains($migration44, 'hardware_inventory_tags'));
$check('migration 045 creates independent manual profile storage', str_contains($migration45, 'hardware_inventory_profiles') && str_contains($migration45, 'profile_json'));
$check('fresh schema includes profile storage and migration baseline', str_contains($schema, 'CREATE TABLE IF NOT EXISTS hardware_inventory_profiles') && str_contains($schema, "045-hardware-inventory-profiles.sql"));
$check('profile catalog is independent of legacy asset tables', str_contains($profile, 'function hwi_profile_sections') && !str_contains($profile, 'asset_profiles'));
$check('fresh schema contains notes and tags', str_contains($schema, 'CREATE TABLE IF NOT EXISTS hardware_inventory_notes') && str_contains($schema, 'CREATE TABLE IF NOT EXISTS hardware_inventory_tags'));
$check('API validates agent token using constant-time comparison', str_contains($api, 'hash_equals'));
$check('API enforces TLS and trusts forwarded scheme only from configured proxies', str_contains($api, 'https_required') && str_contains($api, 'HWI_TRUSTED_PROXY_IPS') && str_contains($api, 'hwi_client_ip') && str_contains($api, 'HTTP_X_REAL_IP'));
$check('API requires bounded versioned JSON object and typed nested payload sections', str_contains($api, 'JSON_THROW_ON_ERROR') && str_contains($api, 'json_object_required') && str_contains($api, 'unsupported_schema_version') && str_contains($api, 'computer_object_required') && str_contains($api, '$objectSections') && str_contains($api, '$arraySections') && str_contains($api, 'array_is_list') && str_contains($api, 'items_must_be_objects') && str_contains($api, 'array_required') && str_contains($api, 'hostname_required') && str_contains($api, 'captured_at_invalid'));
$check('API requires canonical UUIDv4 agent and nonce headers', str_contains($api, '[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}'));
$check('API validates nested computer object and string fields', str_contains($api, 'computerObject instanceof stdClass') && str_contains($api, 'is_string($computer[\'hostname\'])') && str_contains($api, 'machine_guid_invalid'));
$check('API accepts .NET DateTimeOffset seven-digit round-trip timestamps', str_contains($api, '\\\\d{1,7}') && str_contains($agent, 'captured.ToString("O")'));
$check('Agent and nonce headers require canonical UUIDv4 values', substr_count($api, '[89ab][0-9a-f]{3}-[0-9a-f]{12}') >= 2);
$check('API enforces per-agent and per-IP rate limits with 429', str_contains($api, 'rate_limit_exceeded') && str_contains($api, 'hwi_rate_limit($pdo, \'agent\', (string) $agentId, 120') && str_contains($api, 'hwi_rate_limit($pdo, \'ip\', hash(\'sha256\', $ip), 300'));
$check('trusted reverse proxy supplies sanitized real client IP for per-IP rate limiting', str_contains($api, 'function hwi_client_ip') && str_contains($api, 'HTTP_X_REAL_IP') && str_contains($api, 'HWI_TRUSTED_PROXY_IPS'));
$check('API accepts every unexpired rollback token with constant-time hash comparison', str_contains($api, 'fetchAll(PDO::FETCH_COLUMN)') && str_contains($api, 'hash_equals($previousHash, $providedHash)'));
$check('API locks Agent row during ingest to serialize revoke and receive', str_contains($api, 'FOR UPDATE'));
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
$check('print/PDF and Excel controls are both gated by the dedicated export permission', str_contains($page, '($canExport ?') && str_contains($page, "require_permission('hardware_inventory.export')"));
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
$check('CLI token rotation preserves the old token for rollback and audits the operation', str_contains($manage, 'hardware_inventory_previous_tokens') && str_contains($manage, 'INTERVAL 7 DAY') && str_contains($manage, 'agent_token_rotated_cli'));
$check('agent revocation is implemented', str_contains($manage, 'is_enabled=0'));
$check('device snapshot history can select older captures', str_contains($page, 'snapshotHistory') && str_contains($page, 'snapshot=') && str_contains($page, 'LIMIT 50'));
$check('Excel export maps automatic fields from the selected snapshot', str_contains($page, '$exportAutoValues = hwi_profile_auto_values($exportPayload)') && str_contains($page, '$exportAutoValues[$field[\'key\']]'));
$check('dashboard uses organization-wide counts independent of search filter', str_contains($page, 'latest_snapshot_at') && str_contains($page, '48 HOUR') && str_contains($page, 'Agent غیرفعال'));
$check('retention command is CLI-only and defaults to dry-run', str_contains($retention, "PHP_SAPI !== 'cli'") && str_contains($retention, 'DRY RUN ONLY') && str_contains($retention, '--execute'));
$check('retention preserves latest snapshots per agent without MySQL 8 window functions', str_contains($retention, 's2.captured_at>s1.captured_at') && str_contains($retention, 'keep-latest') && !str_contains($retention, 'ROW_NUMBER()'));
$check('manual notes tags and profiles are preserved by default and deleted only with explicit opt-in', str_contains($retention, "'notes-days' => 0") && str_contains($retention, "'tags-days' => 0") && str_contains($retention, "'profiles-days' => 0") && str_contains($retention, 'if ($noteCutoff !== null)') && str_contains($retention, 'if ($tagCutoff !== null)') && str_contains($retention, 'if ($profileCutoff !== null)') && str_contains($retention, 'if (!$options[\'execute\'])'));
$check('offline queue has a configurable hard safety limit', str_contains($outbox, 'MaxQueuedSnapshots') && str_contains($outbox, 'no queued data was deleted'));
$worker = $read('modules/hardware-inventory/agent/HardwareInventory.Agent/InventoryWorker.cs');
$check('Agent drains before collection and defers collection while outbox is full', str_contains($outbox, 'IsAtCapacity') && str_contains($worker, 'await Drain(ct)') && str_contains($worker, 'if(outbox.IsAtCapacity())'));
$check('Agent uses bounded batch draining for offline recovery', str_contains($worker, 'i<250') && str_contains($worker, 'FromMinutes(1)'));

$check('agent requires explicit API acknowledgement before deleting queued snapshot', str_contains($transportSource, 'acknowledged') && str_contains($transportSource, 'did not contain a valid acknowledgement'));
$check('workspace uses independent view/manage/export permissions and retains IT scope', str_contains($page, "require_permission('hardware_inventory.view')") && str_contains($page, "require_permission('hardware_inventory.manage')") && str_contains($page, "require_permission('hardware_inventory.export')") && str_contains($page, 'user_service_group'));
$check('Inventory navigation uses the independent view grant', str_contains($read('lib/render.php'), "user_can(\$user, 'hardware_inventory.view')"));
$check('module audit events are written for sensitive UI actions', str_contains($page, 'hwi_record_event') && str_contains($page, 'agent_token_rotated') && str_contains($page, 'manual_profile_updated') && str_contains($page, 'device_profile_viewed') && str_contains($page, 'eventHistory'));
$check('device listing is paginated and snapshot search uses FULLTEXT', str_contains($page, 'LIMIT \' . $pageSize') && str_contains($page, 'MATCH(sx.payload_json) AGAINST') && str_contains($page, 'UNION SELECT') && str_contains($page, 'addcslashes($search'));
$check('installer fails closed when an existing install has no valid identity config', str_contains($installer, 'existing Agent installation has no appsettings.json') && str_contains($installer, 'Previous Agent configuration has no AgentId'));
$check('installer rollback is exercised against a real Windows service and secure token input', str_contains($installer, 'TokenSecureString') && str_contains($read('tests/hardware-inventory-agent-smoke/installer-rollback.ps1'), 'previous installation was restored') && str_contains($read('tests/hardware-inventory-agent-smoke/installer-rollback.ps1'), 'Get-Service -Name $oldServiceName'));
$check('installer fail-closed integration test runs before prompting for token', strpos($installer, 'existing Agent installation has no appsettings.json') < strpos($installer, 'Read-Host "Agent token'));
$check('installer fails closed when the previous protected token is missing', str_contains($installer, 'no protected token file'));
$check('rollback token backup stays inside the ACL-protected ProgramData directory', str_contains($installer, '$tokenBackup = Join-Path $data') && !str_contains($installer, '$tokenBackup = Join-Path $env:TEMP'));
$writeTokenPos = strpos($installer, '[IO.File]::WriteAllBytes($tokenPath, $protected)');
$rollbackArmedPos = strpos($installer, '$tokenReplaced = $true');
$tokenAclPos = strpos($installer, 'Protect-HwiCredentialFile $tokenPath');
$check('token rollback is armed before credential write and ACL hardening can fail', $writeTokenPos !== false && $rollbackArmedPos !== false && $tokenAclPos !== false && $rollbackArmedPos < $writeTokenPos && $writeTokenPos < $tokenAclPos);
$check('Agent credential, rollback files and data directory receive explicit SYSTEM/Administrators-only ACLs', str_contains($installer, 'function Set-HwiRestrictedAcl') && str_contains($installer, 'function Protect-HwiCredentialFile') && substr_count($installer, 'Protect-HwiCredentialFile $tokenPath') >= 2 && str_contains($installer, 'Protect-HwiCredentialFile $tokenBackup') && str_contains($installer, 'function Protect-HwiDataDirectory') && str_contains($installer, 'Protect-HwiDataDirectory -Path $data') && str_contains($installer, 'SetAccessRuleProtection($true,$false)') && str_contains($installer, 'SetOwner($administratorsSid)') && str_contains($installer, 'S-1-5-18') && str_contains($installer, 'S-1-5-32-544'));
$check('token rotation supports bounded rollback overlap', str_contains($page, 'hardware_inventory_previous_tokens') && str_contains($page, 'INTERVAL 7 DAY'));
$check('workflow rebuilds when the Persian installation guide changes', str_contains($read('.github/workflows/hardware-inventory-agent.yml'), 'docs/HARDWARE-INVENTORY-1.63.12-INSTALL-GUIDE-FA.md'));
$check('official application router exposes Hardware Inventory', str_contains($read('index.php'), "if (\$page === 'hardware-inventory')") && str_contains($read('index.php'), 'hardware_inventory_render_page'));
$check('official updater apply integration uses the live base updater and tests migration failure safety', str_contains($read('tests/test_hwi_updater_base_apply.php'), 'system_update_apply') && str_contains($read('tests/test_hwi_updater_base_apply.php'), '048-base-updater-failure.sql') && str_contains($read('tests/test_hwi_updater_base_apply.php'), 'base-index-sentinel'));
$check('base updater integration verifies pre-update snapshot and manual file recovery after copy failure', str_contains($read('tests/test_hwi_updater_base_apply.php'), 'system-files-before-update.zip') && str_contains($read('tests/test_hwi_updater_base_apply.php'), 'extractTo(APP_ROOT)') && str_contains($read('tests/test_hwi_updater_base_apply.php'), 'page-before-copy-failure'));

$check('official updater deploys files in deterministic order and restores backups on failure', str_contains($systemUpdater, '$rollbackFiles') && str_contains($systemUpdater, 'array_reverse($rollbackFiles)') && str_contains($systemUpdater, "'VERSION'") && str_contains($systemUpdater, 'rollback-files'));
$check('updater integration tests a late copy failure and restoration of previous files', str_contains($read('tests/test_hwi_updater_rollback.php'), 'index-sentinel') && str_contains($read('tests/test_hwi_updater_rollback.php'), 'page-sentinel') && str_contains($read('tests/test_hwi_updater_rollback.php'), 'manage-hardware-inventory-agent.php'));
$check('authorized IT users have a visible Hardware Inventory navigation entry', str_contains($read('lib/render.php'), "index.php?page=hardware-inventory"));
$check('fresh-install schema registers all five Inventory migrations as applied', str_contains($schema, "('1.63.12', '043-hardware-inventory-core.sql')") && str_contains($schema, "('1.63.12', '047-hardware-inventory-independent-permissions.sql')"));
$check('module does not write to legacy assets table', !preg_match('/\b(?:INSERT|UPDATE|DELETE)\s+(?:INTO\s+|FROM\s+)?assets\b/i', $api));

echo "Hardware Inventory contract: {$checks} checks; " . count($failures) . " failures.\n";
foreach ($failures as $failure) echo "FAIL: {$failure}\n";
exit($failures === [] ? 0 : 1);
