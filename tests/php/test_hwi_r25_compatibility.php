<?php
declare(strict_types=1);
// Offline: updater read/stage, permission hierarchy and synthetic switch lookup. No scan.
$root = dirname(__DIR__);
$zip = $argv[1] ?? '';
if (!is_file($zip)) throw new RuntimeException('Pass the update ZIP as the first argument');
$stage = sys_get_temp_dir() . '/hwi-r25-' . bin2hex(random_bytes(6));
mkdir($stage, 0700, true);
define('APP_ROOT', $stage);
require $root . '/system-update.php';
require $root . '/permissions.php';
require $root . '/modules/hardware-inventory/SwitchSnmp.php';
function check_hwi(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo "OK $label\n";
}
file_put_contents($stage . '/VERSION', "1.63.12\n");
$package = system_update_read_package($zip);
check_hwi($package['mode'] === 'upgrade' && $package['version'] === '1.63.13','r25 base accepted');
check_hwi(count($package['migrations']) === 11 && end($package['migrations']) === '052-hardware-inventory-switches.sql','migration order retained');
$unpacked = $stage . '/unpacked';
mkdir($unpacked);
system_update_extract_package($zip,$unpacked,$package['manifest']);
check_hwi(is_file($unpacked.'/files/hardware-inventory.php') && is_file($unpacked.'/migrations/052-hardware-inventory-switches.sql'),'verified staging files');
file_put_contents($stage . '/VERSION', "1.63.11\n");
try { system_update_read_package($zip); throw new LogicException('Old version not rejected'); }
catch (RuntimeException $error) { check_hwi(true,'old base rejected'); }
file_put_contents($stage . '/VERSION', "1.63.13\n");
check_hwi(system_update_read_package($zip)['mode'] === 'reinstall','1.63.13 same-version update accepted');
check_hwi(in_array('hardware_inventory.view', role_permissions_add_parents(['hardware_inventory.manage']), true),'HWI permission dependency retained');
foreach (['food.invoice_edit','food.invoice_delete','food.absence_excuses'] as $code) {
    check_hwi(in_array($code, permission_all_codes(), true),"r25 permission $code");
}
check_hwi(hwi_switch_communities() === [],'no implicit SNMP credentials');
function db(): PDO { return $GLOBALS['test_pdo']; }
$GLOBALS['test_pdo'] = new PDO('sqlite::memory:');
db()->exec("CREATE TABLE hardware_inventory_switch_links (mac TEXT,switch_name TEXT,switch_ip TEXT,switch_port TEXT,switch_port_desc TEXT,updated_at TEXT);
    INSERT INTO hardware_inventory_switch_links VALUES ('001122334455','Fixture switch','192.0.2.10','Port 5','Test port','2026-12-06');");
$row = hwi_switch_link_for_mac('00:11:22:33:44:55');
check_hwi(($row['switch_port'] ?? '') === 'Port 5' && ($row['switch_name'] ?? '') === 'Fixture switch','stored MAC resolves to expected switch and port');
check_hwi(hwi_switch_link_for_mac('00:11:22:33:44:56') === null,'unknown MAC has no switch link');
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stage,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $file) {
    if ($file->isDir()) rmdir($file->getPathname()); else unlink($file->getPathname());
}
rmdir($stage);
