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
$migration48 = $read('migrations/048-hardware-inventory-view-permission-dependency.sql');
$migration49 = $read('migrations/049-hardware-inventory-deployment-queue.sql');
$deploymentQueue = $read('modules/hardware-inventory/DeploymentQueue.php');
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
require_once $root . '/modules/hardware-inventory/DomainIntegration.php';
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
$sessionSelection = hwi_domain_selected_from_discovery(['PC-01'], [['hostname'=>'PC-01'],['hostname'=>'PC-02']]);
$selectionRejected = false;
try { hwi_domain_selected_from_discovery(['PC-03'], [['hostname'=>'PC-01'],['hostname'=>'PC-02']]); } catch (RuntimeException) { $selectionRejected = true; }
$check('only explicitly checked rows from the current AD session are accepted', $sessionSelection === ['PC-01'] && $selectionRejected);

$check('profile catalog contains exactly 76 fields', count($profileFields) === 76);
$check('profile catalog classifies 51 automatic and 25 manual fields', count($automaticKeys) === 51 && count($manualKeys) === 25);
$sanitizedManual = hwi_profile_sanitize_manual_values(['degree'=>'invalid-option','registry_date'=>'2026-99-99','connected_internet'=>'yes','record_number'=>str_repeat('R',1100)]);
$check('manual profile rejects invalid select, impossible date and malformed boolean values while bounding text length', ($sanitizedManual['degree'] ?? 'x') === '' && ($sanitizedManual['registry_date'] ?? 'x') === '' && ($sanitizedManual['connected_internet'] ?? 'x') === '' && strlen((string)($sanitizedManual['record_number'] ?? '')) <= 1000);
$validManual = hwi_profile_sanitize_manual_values(['degree'=>'کارشناسی','registry_date'=>'2026-12-02','connected_internet'=>'0']);
$check('manual profile preserves valid select, date and explicit false values', ($validManual['degree'] ?? '') === 'کارشناسی' && ($validManual['registry_date'] ?? '') === '2026-12-02' && ($validManual['connected_internet'] ?? '') === '0');
if (!defined('APP_ROOT')) define('APP_ROOT', $root);
require_once $root . '/asset-profile.php';
$legacyFieldMap = [];
foreach (asset_profile_sections() as $legacySection) foreach ($legacySection['fields'] as $legacyField) {
    $legacyFieldMap[(string)$legacyField['key']] = [(string)($legacyField['type'] ?? 'text'), !empty($legacyField['auto'])];
}
$newFieldMap = [];
foreach ($profileFields as $newField) $newFieldMap[(string)$newField['key']] = [(string)($newField['type'] ?? 'text'), !empty($newField['auto'])];
ksort($legacyFieldMap);
ksort($newFieldMap);
$check('independent profile preserves every legacy field key, type and auto/manual classification', $legacyFieldMap === $newFieldMap && count($legacyFieldMap) === 76);
$check('every automatic source field has a collector mapping', array_diff($automaticKeys, array_keys($sampleMapped)) === []);
$sampleStatusMapped = hwi_profile_auto_values([
    'collection_status' => [
        'root/cimv2|Win32_DiskDrive' => ['attempted'=>true,'ok'=>false,'count'=>0,'error'=>'ManagementException'],
        'root/cimv2|Win32_PhysicalMemory' => ['attempted'=>true,'ok'=>true,'count'=>0],
    ],
    'directory' => ['status'=>'not_domain_joined'],
]);
$check('failed hardware queries are distinguishable from successful empty queries', hwi_profile_field_status($sampleStatusMapped, 'disk1_model') === 'بررسی ناموفق (ManagementException)' && hwi_profile_field_status($sampleStatusMapped, 'ram1') === 'پرس‌وجو موفق بود؛ موردی برای این فیلد پیدا نشد');
$priorDiskSnapshot = [
    'physical_disks' => [['Index'=>0,'Model'=>'Previously detected SSD','SerialNumber'=>'SERIAL-PREVIOUS']],
    'collection_status' => ['root/cimv2|Win32_DiskDrive'=>['attempted'=>true,'ok'=>true,'count'=>1]],
];
$currentFailedDiskSnapshot = [
    'physical_disks' => [],
    'collection_status' => ['root/cimv2|Win32_DiskDrive'=>['attempted'=>true,'ok'=>false,'count'=>0,'error'=>'ManagementException']],
];
$historyFallback = hwi_profile_auto_values_with_history($currentFailedDiskSnapshot, [$priorDiskSnapshot]);
$emptyIsAuthoritative = hwi_profile_auto_values_with_history([
    'physical_disks' => [],
    'collection_status' => ['root/cimv2|Win32_DiskDrive'=>['attempted'=>true,'ok'=>true,'count'=>0]],
], [$priorDiskSnapshot]);
$check('failed current disk query keeps the last successful disk serial visible with an explicit stale-value warning', ($historyFallback['disk1_serial'] ?? '') === 'SERIAL-PREVIOUS' && str_contains(hwi_profile_field_status($historyFallback, 'disk1_serial'), 'آخرین مقدار موفق قبلی'));
$check('successful empty hardware query is not overwritten by an older snapshot', ($emptyIsAuthoritative['disk1_serial'] ?? '') === '' && !str_contains(hwi_profile_field_status($emptyIsAuthoritative, 'disk1_serial'), 'آخرین مقدار موفق قبلی'));

$check('non-domain devices report AD fields as not applicable', hwi_profile_field_status($sampleStatusMapped, 'ad_dn') === 'این رایانه عضو دامنه نیست');
$check('Agent reports per-query collection status with safe exception type only', str_contains($agent, 'collection_status=collectionStatus') && str_contains($agent, 'status[key]=new {attempted=true,ok=false') && str_contains($agent, 'error=ex.GetType().Name'));
$check('profile UI displays per-field collection errors', str_contains($page, 'hwi_profile_field_status($autoValues, $key)'));
$check('sample profile mapping resolves machine identity and CPU', ($sampleMapped['hostname'] ?? '') === 'WS-001' && ($sampleMapped['machine_serial'] ?? '') === 'BIOS-123' && ($sampleMapped['cpu_model'] ?? '') === 'CPU Test');

$multiComponentFixture = hwi_profile_auto_values([
    'processors' => [
        ['Name' => 'Socket 1', 'NumberOfCores' => 8],
        ['Name' => 'Socket 2', 'NumberOfCores' => 12],
    ],
    'graphics_adapters' => [
        ['Name' => 'GPU A high-memory', 'AdapterRAM' => 4294967295],
        ['Name' => 'GPU B 2GB', 'AdapterRAM' => 2147483648],
    ],
]);
$check('CPU core field totals all physical processor sockets', ($multiComponentFixture['cpu_cores'] ?? '') === '20');
$check('GPU AdapterRAM overflow sentinel is not misreported as 4 GiB', ($multiComponentFixture['gpu1_memory'] ?? '') === '' && ($multiComponentFixture['gpu2_memory'] ?? '') === '2.0 GB');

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
$diskSerialFixture = hwi_profile_auto_values(['physical_disks' => [['Index'=>0,'Model'=>'Disk A','SerialNumber'=>'SERIAL-A'],['Index'=>1,'Model'=>'Disk B','SerialNumber'=>'SERIAL-B']]]);
$check('physical disk serial numbers are mapped to both fixed legacy profile fields', ($diskSerialFixture['disk1_serial'] ?? '') === 'SERIAL-A' && ($diskSerialFixture['disk2_serial'] ?? '') === 'SERIAL-B');
$check('derived computer type provenance includes the operating-system query', str_contains($profile, "'root/cimv2|Win32_OperatingSystem' => ['computer_type']"));
$check('case model provenance includes the computer-system fallback source', str_contains($profile, "'root/cimv2|Win32_ComputerSystem' => ['computer_type','user_login','machine_model','case_model']"));
$nonDomainProfile = hwi_profile_auto_values(['captured_at'=>'2026-12-02T01:00:00Z','directory'=>['status'=>'not_domain_joined']]);
$check('non-domain devices do not display the snapshot capture time as an Active Directory scan time', ($nonDomainProfile['ad_scanned_at'] ?? 'unexpected') === '' && hwi_profile_field_status($nonDomainProfile, 'ad_scanned_at') === 'این رایانه عضو دامنه نیست');
$statusFixture = hwi_profile_auto_values(['collection_status' => ['root/cimv2|Win32_ComputerSystem'=>['attempted'=>true,'ok'=>true,'count'=>1], 'root/cimv2|Win32_SystemEnclosure'=>['attempted'=>true,'ok'=>false,'count'=>0,'error'=>'ManagementException']], 'computer'=>['computer_type'=>'Desktop'], 'operating_system'=>['Caption'=>'Windows 11']]);
$check('field provenance does not label a populated derived field as fully failed when one fallback source fails', hwi_profile_field_status($statusFixture, 'computer_type') === 'مقدار دریافت شده؛ بخشی از منابع تکمیلی این فیلد با خطا مواجه شده است');
$check('profile mapping chooses a usable gateway-backed IP instead of APIPA', ($mappingFixture['ip_address'] ?? '') === '10.20.0.10' && ($mappingFixture['mac_address'] ?? '') === '00-11-22-33-44-55' && ($mappingFixture['netcard'] ?? '') === 'Primary Ethernet');
$check('profile mapping normalizes WMI install date', ($mappingFixture['os_install_date'] ?? '') === '2023-01-02');

$profileCountFixture = hwi_profile_auto_values(['user_profile_count' => 2]);
$check('profile maps the locally filtered real-user count', ($profileCountFixture['user_count'] ?? '') === '2');

$clientAndPrinterFixture = hwi_profile_auto_values([
    'computer' => ['computer_type' => 'لپ‌تاپ'],
    'operating_system' => ['Caption' => 'Microsoft Windows 11 Pro'],
    'printers' => [
        ['Name' => 'Microsoft XPS Document Writer', 'DriverName' => 'Microsoft XPS', 'PortName' => 'PORTPROMPT:'],
        ['Name' => 'Network Laser', 'DriverName' => 'PCL', 'PortName' => 'TCP001', 'Network' => true],
        ['Name' => 'HP LaserJet', 'DriverName' => 'HP PCL', 'PortName' => 'USB001'],
    ],
]);
$serverFixture = hwi_profile_auto_values(['operating_system' => ['Caption' => 'Microsoft Windows Server 2022 Standard']]);
$check('computer type follows the legacy Windows client/server rule, not chassis type', ($clientAndPrinterFixture['computer_type'] ?? '') === 'Windows client' && ($serverFixture['computer_type'] ?? '') === 'Windows Server');
$check('printer mapping excludes virtual printers and prefers a physical local printer', ($clientAndPrinterFixture['printer_model'] ?? '') === 'HP LaserJet (پرینتر فیزیکی)');

$domainIntegration = $read('modules/hardware-inventory/DomainIntegration.php');
$domainDiscovery = explode('function hwi_domain_probe_selected', explode('function hwi_domain_discover', $domainIntegration, 2)[1] ?? '', 2)[0] ?? '';
$domainProbe = explode('function hwi_domain_register_selected', explode('function hwi_domain_probe_selected', $domainIntegration, 2)[1] ?? '', 2)[0] ?? '';
$check('AD discovery requires LDAP paging and refuses silently truncated directory results', str_contains($domainIntegration, 'ldap_control_paged_result_response') && str_contains($domainIntegration, 'فهرست ناقص نمایش داده نمی‌شود') && str_contains($domainIntegration, 'min(10000, $limit)') && str_contains($page, 'hwi_domain_discover(10000)'));
$check('AD discovery never pings the entire domain', str_contains($domainDiscovery, 'hwi_ldap_domain_computers($limit)') && !str_contains($domainDiscovery, 'hwi_domain_ping_hosts'));
$check('AD reachability probes only the verified selected hostnames', str_contains($domainProbe, 'hwi_domain_ping_hosts(array_values($verified), $fallbackIps)') && str_contains($domainIntegration, 'hwi_domain_last_known_ips'));
$check('module UI exposes explicit selected-only probe action', str_contains($page, 'probe_domain_selected') && str_contains($page, 'name="domain_hosts[]"'));


foreach (['hardware_inventory_agents','hardware_inventory_snapshots','hardware_inventory_events','hardware_inventory_nonces'] as $table) {
    $check("migration creates {$table}", str_contains($migration, "CREATE TABLE IF NOT EXISTS {$table}"));
    $check("fresh schema contains {$table}", str_contains($schema, "CREATE TABLE IF NOT EXISTS {$table}"));
}
$check('fresh schema records migration 043', str_contains($schema, "043-hardware-inventory-core.sql"));
$check('migration 047 migrates legacy role and access-group grants to independent Inventory permissions', str_contains($migration47, 'hardware_inventory.view') && str_contains($migration47, 'hardware_inventory.manage') && str_contains($migration47, 'hardware_inventory.export') && str_contains($migration47, 'INSERT IGNORE'));
$check('migration 048 grants view to roles and groups that already manage or export inventory', str_contains($migration48, 'hardware_inventory.manage') && str_contains($migration48, 'hardware_inventory.export') && str_contains($migration48, 'hardware_inventory.view') && str_contains($migration48, 'GROUP BY group_id'));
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
$check('API recursively bounds payload depth, node count, strings, keys and collection sizes', str_contains($api, 'function hwi_validate_payload_tree') && str_contains($api, 'payload_nesting_too_deep') && str_contains($api, 'payload_too_complex') && str_contains($api, 'payload_string_too_long') && str_contains($api, 'payload_collection_too_large') && str_contains($api, 'count($payload[$section]) > 10000') && str_contains($api, 'count($row) > 256'));
$check('API rejects malformed hostname characters before persisting device identity', str_contains($api, 'hostname_invalid') && str_contains($api, "^[A-Za-z0-9][A-Za-z0-9._-]*$"));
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
$check('Windows service name matches installer service name', (str_contains($read('modules/hardware-inventory/agent/HardwareInventory.Agent/Program.cs'), 'ServiceName="TicketHardwareInventory"') || str_contains($read('modules/hardware-inventory/agent/HardwareInventory.Agent/Program.cs'), 'ServiceName = "TicketHardwareInventory"')) && str_contains($installer, 'ServiceName="TicketHardwareInventory"'));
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
$check('asset tag is included in the printable device profile and Excel export without changing the 76-field legacy catalog', str_contains($page, 'شماره اموال') && str_contains($page, "'شماره اموال'") && str_contains($page, "\$selected['asset_tag']"));
$check('installer supports both source and extracted Agent bundle layouts', str_contains($installer, '$PublishPath = $PSScriptRoot'));
$check('installer protects token with DPAPI', str_contains($installer, 'DataProtectionScope]::LocalMachine'));
$check('uninstaller preserves local queue unless explicitly purged', str_contains($uninstaller, 'PurgeData') && str_contains($uninstaller, 'Local inventory queue and DPAPI token retained'));
$check('Agent can be enrolled from the module UI with one-time token display', str_contains($page, 'create_agent') && str_contains($page, 'hwi_agent_token_once'));
$check('Agent token rotation and revocation are available in the module UI', str_contains($page, 'rotate_agent_token') && str_contains($page, 'revoke_agent'));
$check('agent token rotation is implemented', str_contains($manage, '--rotate=') && str_contains($manage, 'token_hash=?'));
$check('CLI token rotation preserves the old token for rollback and audits the operation', str_contains($manage, 'hardware_inventory_previous_tokens') && str_contains($manage, 'INTERVAL 7 DAY') && str_contains($manage, 'agent_token_rotated_cli'));
$check('agent revocation is implemented', str_contains($manage, 'is_enabled=0'));
$check('device snapshot history can select older captures', str_contains($page, 'snapshotHistory') && str_contains($page, 'snapshot=') && str_contains($page, 'LIMIT 50'));
$check('Excel export maps automatic fields from the selected snapshot and last-successful history', str_contains($page, '$exportAutoValues = hwi_profile_auto_values_with_history($exportPayload, $priorSnapshotPayloads)') && str_contains($page, '$exportAutoValues[$field[\'key\']]') && str_contains($page, 'SELECT payload_json FROM hardware_inventory_snapshots'));
$check('dashboard uses organization-wide counts independent of search filter', str_contains($page, 'latest_snapshot_at') && str_contains($page, '48 HOUR') && str_contains($page, 'Agent غیرفعال'));
$check('retention command is CLI-only and defaults to dry-run', str_contains($retention, "PHP_SAPI !== 'cli'") && str_contains($retention, 'DRY RUN ONLY') && str_contains($retention, '--execute'));
$check('retention preserves latest snapshots per agent without MySQL 8 window functions', str_contains($retention, 's2.captured_at>s1.captured_at') && str_contains($retention, 'keep-latest') && !str_contains($retention, 'ROW_NUMBER()'));
$check('manual notes tags and profiles are preserved by default and deleted only with explicit opt-in', str_contains($retention, "'notes-days' => 0") && str_contains($retention, "'tags-days' => 0") && str_contains($retention, "'profiles-days' => 0") && str_contains($retention, 'if ($noteCutoff !== null)') && str_contains($retention, 'if ($tagCutoff !== null)') && str_contains($retention, 'if ($profileCutoff !== null)') && str_contains($retention, 'if (!$options[\'execute\'])'));
$check('offline queue has a configurable hard safety limit', str_contains($outbox, 'MaxQueuedSnapshots') && str_contains($outbox, 'no queued data was deleted'));
$worker = $read('modules/hardware-inventory/agent/HardwareInventory.Agent/InventoryWorker.cs');
$check('Agent drains before collection and defers collection while outbox is full', str_contains($outbox, 'IsAtCapacity') && str_contains($worker, 'await Drain(ct)') && (str_contains($worker, 'if(outbox.IsAtCapacity())') || str_contains($worker, 'if (outbox.IsAtCapacity())')));
$check('Agent uses bounded batch draining for offline recovery', (str_contains($worker, 'i<250') || str_contains($worker, 'i < 250')) && str_contains($worker, 'FromMinutes(1)'));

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
$check('workflow rebuilds when the Persian installation guide changes', str_contains($read('.github/workflows/hardware-inventory-agent.yml'), 'docs/HARDWARE-INVENTORY-1.63.13-INSTALL-GUIDE-FA.md'));
$check('official application router exposes Hardware Inventory', str_contains($read('index.php'), "if (\$page === 'hardware-inventory')") && str_contains($read('index.php'), 'hardware_inventory_render_page'));
$check('official updater apply integration uses the live base updater and tests migration failure safety', str_contains($read('tests/test_hwi_updater_base_apply.php'), 'system_update_apply') && str_contains($read('tests/test_hwi_updater_base_apply.php'), '050-base-updater-failure.sql') && str_contains($read('tests/test_hwi_updater_base_apply.php'), 'base-index-sentinel'));
$check('base updater integration verifies pre-update snapshot and manual file recovery after copy failure', str_contains($read('tests/test_hwi_updater_base_apply.php'), 'system-files-before-update.zip') && str_contains($read('tests/test_hwi_updater_base_apply.php'), 'extractTo(APP_ROOT)') && str_contains($read('tests/test_hwi_updater_base_apply.php'), 'page-before-copy-failure'));

$check('official updater deploys files in deterministic order and restores backups on failure', str_contains($systemUpdater, '$rollbackFiles') && str_contains($systemUpdater, 'array_reverse($rollbackFiles)') && str_contains($systemUpdater, "'VERSION'") && str_contains($systemUpdater, 'rollback-files'));
$check('updater integration tests a late copy failure and restoration of previous files', str_contains($read('tests/test_hwi_updater_rollback.php'), 'index-sentinel') && str_contains($read('tests/test_hwi_updater_rollback.php'), 'page-sentinel') && str_contains($read('tests/test_hwi_updater_rollback.php'), 'manage-hardware-inventory-agent.php'));
$check('authorized IT users have a visible Hardware Inventory navigation entry', str_contains($read('lib/render.php'), "index.php?page=hardware-inventory"));
$check('fresh-install schema records 043-047 as base migrations and 048-049 as 1.63.13 additions', str_contains($schema, "('1.63.12', '043-hardware-inventory-core.sql')") && str_contains($schema, "('1.63.12', '047-hardware-inventory-independent-permissions.sql')") && str_contains($schema, "('1.63.13', '048-hardware-inventory-view-permission-dependency.sql')") && str_contains($schema, "('1.63.13', '049-hardware-inventory-deployment-queue.sql')"));
$check('module does not write to legacy assets table', !preg_match('/\b(?:INSERT|UPDATE|DELETE)\s+(?:INTO\s+|FROM\s+)?assets\b/i', $api));
$check('migration 049 creates durable deployment batch and per-device job tables', str_contains($migration49,'hardware_inventory_deployment_batches') && str_contains($migration49,'hardware_inventory_deployment_jobs') && str_contains($migration49,'lease_until'));
$check('deployment secrets use authenticated AES-256-GCM encryption and an external key file', str_contains($deploymentQueue,"aes-256-gcm") && str_contains($deploymentQueue,'HWI_DEPLOYMENT_ENCRYPTION_KEY_FILE') && str_contains($deploymentQueue,'secret_ciphertext'));
$check('remote deployment is queued from the web action and worker supports leased retries', str_contains($page,'hwi_domain_enqueue_selected(') && str_contains($deploymentQueue,'hwi_deployment_claim') && str_contains($deploymentQueue,'hwi_deployment_worker_run'));
$check('Agent registration and deployment queue use one advisory lock and caller-owned transaction', str_contains($domainIntegration, 'GET_LOCK') && str_contains($domainIntegration, 'RELEASE_LOCK') && str_contains($domainIntegration, '$manageTransaction') && str_contains($deploymentQueue, 'hwi_domain_registration_lock($pdo)') && str_contains($deploymentQueue, 'hwi_domain_register_selected($eligible, $user, true, false, true, $directorySnapshot, $pdo)'));
$check('active deployment jobs are rechecked under the registration lock before Agent tokens rotate', strpos($deploymentQueue, 'hwi_domain_registration_lock($pdo)') < strpos($deploymentQueue, 'SELECT DISTINCT LOWER(hostname)') && strpos($deploymentQueue, 'SELECT DISTINCT LOWER(hostname)') < strpos($deploymentQueue, 'hwi_domain_register_selected($eligible'));
$check('internal code-signing and endpoint trust bootstrap scripts are included', str_contains($read('tools/hardware-inventory/Initialize-InternalCodeSigning.ps1'),'New-SelfSignedCertificate') && str_contains($read('tools/hardware-inventory/Install-InternalCodeSigningTrust.ps1'),'TrustedPublisher'));



$deployScript = $read('modules/hardware-inventory/agent/deploy-via-smb.ps1');
$check('selected deployment is queued from the page and the worker probes only its selected host', str_contains($page, 'hwi_domain_enqueue_selected(') && str_contains($deploymentQueue, 'hwi_domain_ping_hosts([$host])'));
$check('checkbox POSTs are restricted to the current session AD discovery list', str_contains($domainIntegration, 'function hwi_domain_selected_from_discovery') && substr_count($page, 'hwi_domain_selected_from_discovery(') >= 3);
$check('disabled AD computer accounts are shown and excluded from Agent enrollment', str_contains($page, 'حساب AD') && str_contains($domainIntegration, "empty(") && str_contains($domainIntegration, "'enabled'"));
$check('remote Agent deployment uses encrypted PowerShell remoting and runs installer elevated', str_contains($deployScript, 'New-PSSession -ComputerName $ComputerName -Credential $credential') && str_contains($deployScript, 'Invoke-Command -Session $session') && str_contains($deployScript, '[Security.SecureString]$TokenSecureString'));
$check('remote Agent deployment does not put passwords or enrollment tokens in process arguments or temporary files', !str_contains($deployScript, 'schtasks.exe') && !str_contains($deployScript, 'enrollment.token') && str_contains($deployScript, 'ITSM_SCAN_PASS'));
$check('remote deployment credentials and action are HTTPS-only', str_contains($page, '$hwiSecurePage') && str_contains($page, 'نصب خودکار فقط در HTTPS فعال است') && str_contains($deploymentQueue, '$secureRequest'));
$check('existing Agent token rotation retains seven-day rollback token', str_contains($domainIntegration, 'hardware_inventory_previous_tokens') && str_contains($domainIntegration, 'INTERVAL 7 DAY') && str_contains($domainIntegration, 'agent_token_rotated_from_ad'));
$check('remote Agent deployment success, failure and disabled-host blocks are audited', str_contains($deploymentQueue, 'agent_remote_deployment_succeeded') && str_contains($deploymentQueue, 'agent_remote_deployment_failed') && str_contains($deploymentQueue, 'agent_remote_deployment_blocked'));
$check('Agent filters system/public/service profiles locally and sends only the count', str_contains($agent, 'SELECT SID,LocalPath,Loaded,Special FROM Win32_UserProfile') && str_contains($agent, 'CountRealUserProfiles') && str_contains($agent, 'user_profile_count=userProfileCount') && !str_contains($agent, 'user_profiles=userProfiles') && str_contains($agent, 'systemprofile') && str_contains($agent, 'networkservice'));
$check('Agent API requires HMAC-SHA256 over timestamp, nonce and exact request body', str_contains($api, 'HTTP_X_AGENT_SIGNATURE') && str_contains($api, "hash_hmac('sha256', " . '$signedMessage, $token)') && str_contains($api, 'agent_signature_invalid') && str_contains($transport, 'HMACSHA256') && str_contains($transport, 'X-Agent-Signature'));
$check('unauthenticated API attempts are IP-rate-limited before Agent lookup', strpos($api, "hwi_rate_limit(" . '$pdo' . ", 'ip'") < strpos($api, "SELECT id,token_hash,is_enabled FROM hardware_inventory_agents") && str_contains($api, 'agent_ip_rate_limited'));
$check('security audit records authentication failures without raw IP or credential material', str_contains($api, 'function hwi_security_log') && str_contains($api, 'source_ip_sha256') && str_contains($api, 'agent_signature_rejected') && str_contains($api, 'agent_authentication_rejected') && !str_contains(explode('function hwi_rate_limit', explode('function hwi_security_log', $api, 2)[1] ?? '', 2)[0] ?? '', 'token') && !str_contains($api, '$e->getMessage()'));
$check('agent signature canonicalization uses timestamp, nonce and exact payload bytes', (str_contains($transport, 'timestamp+"\\n"+nonce+"\\n"+payload') || str_contains($transport, 'timestamp + "\\n" + nonce + "\\n" + payload')) && str_contains($api, '$timestamp . "\\n" . $nonce . "\\n" . $raw'));
$check('API does not require or store detailed local user profile paths', !str_contains($api, 'user_profiles'));
echo "Hardware Inventory contract: {$checks} checks; " . count($failures) . " failures.\n";
foreach ($failures as $failure) echo "FAIL: {$failure}\n";
exit($failures === [] ? 0 : 1);
