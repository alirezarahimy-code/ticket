<?php
declare(strict_types=1);
require dirname(__DIR__) . '/modules/hardware-inventory/OcsXmlAdapter.php';
require dirname(__DIR__) . '/modules/hardware-inventory/Profile.php';

function check_ocs(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$xml = file_get_contents(__DIR__ . '/fixtures/ocs-agent-2.11-sample.xml');
if (!is_string($xml)) throw new RuntimeException('OCS fixture missing.');
$payload = hwi_ocs_parse_xml($xml);
check_ocs(($payload['schema_version'] ?? null) === 1, 'schema version');
check_ocs(($payload['computer']['hostname'] ?? '') === 'WS-OCS-TEST01', 'hostname mapping');
check_ocs(($payload['computer']['machine_guid'] ?? '') === '4C4C4544-0030-4C10-8053-B5C04F373633', 'machine GUID mapping');
check_ocs(($payload['computer']['asset_tag'] ?? '') === 'ASSET-123', 'BIOS asset tag mapping');
check_ocs(($payload['bios']['SerialNumber'] ?? '') === 'BIOS-SERIAL-001', 'BIOS serial mapping');
check_ocs(($payload['physical_disks'][0]['SerialNumber'] ?? '') === 'DISK-SERIAL-001', 'hard disk serial mapping');
check_ocs(($payload['processors'][0]['NumberOfCores'] ?? 0) === 8, 'CPU cores mapping');
check_ocs(($payload['memory_modules'][0]['Capacity'] ?? 0) === 8589934592, 'memory capacity conversion');
check_ocs(($payload['network_adapters'][0]['MACAddress'] ?? '') === '00:11:22:33:44:55', 'MAC mapping');
check_ocs(($payload['installed_software'][0]['name'] ?? '') === 'Example App', 'software mapping');
check_ocs(($payload['operating_system']['SerialNumber'] ?? '') === '00330-80000-00000-AA123', 'Windows serial extension mapping');
check_ocs(($payload['operating_system']['WindowsDirectory'] ?? '') === 'C:\\Windows', 'Windows directory extension mapping');
check_ocs(($payload['operating_system']['SystemDrive'] ?? '') === 'C:', 'system drive extension mapping');
check_ocs(($payload['computer']['case_model'] ?? '') === 'Tower-ATX', 'case model extension mapping');
check_ocs(($payload['computer']['enclosure_serial'] ?? '') === 'CASE-SERIAL-001', 'case serial extension mapping');
check_ocs(($payload['user_profile_count'] ?? 0) === 7, 'user profile count extension mapping');
check_ocs(($payload['antivirus_products'][0]['displayName'] ?? '') === 'Microsoft Defender', 'antivirus extension mapping');

$auto = hwi_profile_auto_values($payload);
check_ocs(($auto['hostname'] ?? '') === 'WS-OCS-TEST01', 'profile hostname');
check_ocs(($auto['machine_serial'] ?? '') === 'BIOS-SERIAL-001', 'profile BIOS serial');
check_ocs(($auto['disk1_serial'] ?? '') === 'DISK-SERIAL-001', 'profile disk serial');
check_ocs(($auto['ram_total'] ?? '') !== '', 'profile total RAM');
check_ocs(($auto['ip_address'] ?? '') === '10.10.20.21', 'profile primary IP');
check_ocs(($auto['mac_address'] ?? '') === '00:11:22:33:44:55', 'profile MAC');

$manual = [];
foreach (hwi_profile_sections() as $section) {
    foreach ($section['fields'] as $field) if (empty($field['auto'])) $manual[] = $field['key'];
}
check_ocs(count($manual) === 25, 'manual field count remains 25');
foreach ($manual as $key) check_ocs(!array_key_exists($key, $auto), 'manual field leaked into automatic mapping: ' . $key);

$previous = $payload;
$previous['directory'] = ['status'=>'synchronized','distinguished_name'=>'OU=Clients,DC=example,DC=local','operating_system'=>'Windows 10','operating_system_version'=>'10.0.19045','last_logon'=>'2026-12-29','last_seen'=>'2026-12-29','scanned_at'=>'2026-12-29','online'=>true,'description'=>'IT'];
$previous['antivirus_products'] = [['displayName'=>'Existing AV']];
$previous['user_profile_count'] = 12;
$merged = hwi_ocs_merge_previous_payload($payload, $previous);
check_ocs(($merged['directory']['distinguished_name'] ?? '') === 'OU=Clients,DC=example,DC=local', 'unsupported AD fields preserved');
check_ocs(($merged['directory']['status'] ?? null) === '', 'preserved AD provenance is not falsely marked synchronized');
check_ocs(($merged['antivirus_products'][0]['displayName'] ?? '') === 'Microsoft Defender', 'successful AV scan replaces prior value');
check_ocs(($merged['user_profile_count'] ?? 0) === 7, 'successful profile count replaces prior value');

$emptySuccessful = str_replace(
    [
        '<ANTIVIRUS_PRODUCTS STATUS="ok"><PRODUCT DISPLAY_NAME="Microsoft Defender"/></ANTIVIRUS_PRODUCTS>',
        '<USER_PROFILES STATUS="ok" COUNT="7"/>',
    ],
    [
        '<ANTIVIRUS_PRODUCTS STATUS="ok"></ANTIVIRUS_PRODUCTS>',
        '<USER_PROFILES STATUS="ok" COUNT="0"/>',
    ],
    $xml
);
$emptyPayload = hwi_ocs_parse_xml($emptySuccessful);
$emptyMerged = hwi_ocs_merge_previous_payload($emptyPayload, $previous);
check_ocs(($emptyMerged['antivirus_products'] ?? []) === [], 'successful empty AV scan clears stale AV');
check_ocs(($emptyMerged['user_profile_count'] ?? -1) === 0, 'successful zero profile count clears stale count');

$failedScan = str_replace('ANTIVIRUS_PRODUCTS STATUS="ok"', 'ANTIVIRUS_PRODUCTS STATUS="unavailable"', $emptySuccessful);
$failedPayload = hwi_ocs_parse_xml($failedScan);
$failedMerged = hwi_ocs_merge_previous_payload($failedPayload, $previous);
check_ocs(($failedMerged['antivirus_products'][0]['displayName'] ?? '') === 'Existing AV', 'failed AV query preserves last trusted value');

$rejected = false;
try { hwi_ocs_parse_xml('<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><REQUEST><CONTENT/></REQUEST>'); }
catch (RuntimeException $e) { $rejected = true; }
check_ocs($rejected, 'DTD/entity rejection');

echo "OCS adapter contract passed.\n";
