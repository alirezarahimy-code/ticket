<?php
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
require_once APP_ROOT . '/inventory.php';
require_once APP_ROOT . '/asset-profile.php';
require_once APP_ROOT . '/adapters/ocs-adapter.php';

function ocs_check(string $name, bool $ok): void
{
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $name . PHP_EOL;
    if (!$ok) {
        $GLOBALS['ocs_test_failed'] = true;
    }
}

$xml = file_get_contents(__DIR__ . '/fixtures/ocs-inventory-sample.xml');
$result = ocs_inventory_parse_xml((string) $xml);
$inventory = $result['inventory'];
$automatic = asset_profile_auto_values($inventory);
$manualKeys = [];
$automaticKeys = [];
foreach (asset_profile_sections() as $section) {
    foreach ($section['fields'] as $field) {
        if (!empty($field['auto'])) {
            $automaticKeys[] = $field['key'];
        } else {
            $manualKeys[] = $field['key'];
        }
    }
}
ocs_check('profile still has exactly 76 fields', count($automaticKeys) + count($manualKeys) === 76);
ocs_check('profile still has 51 automatic and 25 manual fields', count($automaticKeys) === 51 && count($manualKeys) === 25);
ocs_check('hostname maps from OCS HARDWARE/NAME', ($inventory['hostname'] ?? '') === 'WS-OCS-TEST01');
ocs_check('logged-on account supports the OCS HARDWARE/USERID field', ($inventory['domain_username'] ?? '') === 'EXAMPLE\\test.user');
ocs_check('device is explicitly classified as a Windows client', ($inventory['computer_type'] ?? '') === 'Windows client');
ocs_check('BIOS serial maps to machine identity serial', ($inventory['serial_number'] ?? '') === 'BIOS-SERIAL-001');
ocs_check('CPU model and core count are mapped', ($automatic['cpu_model'] ?? '') === 'Example CPU 8-Core' && ($automatic['cpu_cores'] ?? '') === '8');
ocs_check('RAM total is mapped without changing profile schema', (int) ($inventory['memory_mb'] ?? 0) === 16384);
ocs_check('OCS memory module capacity is converted from MB to bytes', (int) ($inventory['hardware']['memory_modules'][0]['Capacity'] ?? 0) === 8589934592);
ocs_check('decimal OCS disk sizes are rounded, not concatenated', ocs_inventory_number('42949.67296') === 42950);
ocs_check('disk model and serial are mapped', ($automatic['disk1_model'] ?? '') === 'Example SSD 512GB' && ($automatic['disk1_serial'] ?? '') === 'DISK-SERIAL-001');
ocs_check('motherboard identity is mapped', ($automatic['motherboard_serial'] ?? '') === 'BOARD-TEST-001');
ocs_check('software inventory is retained', count($inventory['software'] ?? []) === 1);
ocs_check('OCS INPUTS map keyboard and mouse peripherals', ($automatic['keyboard_model'] ?? '') === 'Example USB Keyboard' && ($automatic['mouse_model'] ?? '') === 'Example USB Mouse');
ocs_check('adapter does not emit any manual profile keys', count(array_intersect(array_keys($automatic), $manualKeys)) === 0);
$inventoryApiSource = file_get_contents(APP_ROOT . '/api/inventory.php');
ocs_check('Inventory API refreshes only mapped automatic fields on every scan', strpos((string) $inventoryApiSource, 'asset_profile_apply_auto($assetId, asset_profile_auto_values($payload), 0, true);') !== false && count(array_intersect(array_keys($automatic), $manualKeys)) === 0);

$rejected = false;
try {
    ocs_inventory_parse_xml('<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><REQUEST><CONTENT><HARDWARE><NAME>BAD</NAME></HARDWARE></CONTENT></REQUEST>');
} catch (RuntimeException) {
    $rejected = true;
}
ocs_check('DTD/XXE payload is rejected', $rejected);

$malformed = false;
try {
    ocs_inventory_parse_xml('<REQUEST><CONTENT><HARDWARE>');
} catch (RuntimeException) {
    $malformed = true;
}
ocs_check('malformed XML is rejected', $malformed);

$oversized = false;
try {
    ocs_inventory_parse_xml(str_repeat('A', 32), 16);
} catch (RuntimeException) {
    $oversized = true;
}
ocs_check('oversized XML is rejected', $oversized);

exit(!empty($GLOBALS['ocs_test_failed']) ? 1 : 0);
