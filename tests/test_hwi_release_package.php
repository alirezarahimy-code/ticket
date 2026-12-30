<?php
declare(strict_types=1);

$repoRoot = dirname(__DIR__);
$zipPath = $argv[1] ?? '';
if ($zipPath === '' || !is_file($zipPath)) {
    fwrite(STDERR, "Usage: php tests/test_hwi_release_package.php path/to/update.zip\n");
    exit(2);
}
if (!class_exists('ZipArchive')) throw new RuntimeException('ZipArchive is required for updater integration.');

$tempRoot = sys_get_temp_dir() . '/hwi-updater-package-' . bin2hex(random_bytes(6));
if (!mkdir($tempRoot, 0700, true)) throw new RuntimeException('Cannot create updater integration root.');
file_put_contents($tempRoot . '/VERSION', "1.63.12\n");
define('APP_ROOT', $tempRoot);
require $repoRoot . '/system-update.php';

$package = system_update_read_package($zipPath);
if ($package['current'] !== '1.63.12' || $package['version'] !== '1.63.13' || $package['mode'] !== 'upgrade') {
    throw new RuntimeException('Official updater did not recognize the expected 1.63.12 -> 1.63.13 upgrade.');
}
$expectedMigrations = [
    '053-hardware-inventory-core.sql',
    '044-hardware-inventory-notes-and-tags.sql',
    '045-hardware-inventory-profiles.sql',
    '046-hardware-inventory-security-hardening.sql',
    '047-hardware-inventory-independent-permissions.sql',
    '048-hardware-inventory-view-permission-dependency.sql',
    '049-hardware-inventory-search-index.sql',
    '050-hardware-inventory-handovers.sql',
    '052-hardware-inventory-switches.sql',
];
if ($package['migrations'] !== $expectedMigrations) throw new RuntimeException('Updater migration order/list differs from the release contract.');
$stage = $tempRoot . '/stage';
if (!mkdir($stage, 0700, true)) throw new RuntimeException('Cannot create updater stage.');
system_update_extract_package($zipPath, $stage, $package['manifest']);
foreach ($expectedMigrations as $migration) {
    $primary = $stage . '/migrations/' . $migration;
    $recovery = $stage . '/files/migrations/' . $migration;
    if (!is_file($primary) || !is_file($recovery) || hash_file('sha256', $primary) !== hash_file('sha256', $recovery)) {
        throw new RuntimeException('Missing or inconsistent recovery migration ' . $migration);
    }
}
$requiredFiles = [
    'VERSION','system-update.php','permissions.php','index.php','lib/render.php','schema.sql',
    'hardware-inventory.php','api/hardware-inventory.php','api/ocs-adapter.php',
    'modules/hardware-inventory/.htaccess','modules/hardware-inventory/Page.php',
    'modules/hardware-inventory/Views.php','modules/hardware-inventory/Dashboard.php',
    'modules/hardware-inventory/Handover.php','modules/hardware-inventory/ExtractionReadiness.php',
    'modules/hardware-inventory/Export.php','modules/hardware-inventory/Diagnostics.php',
    'modules/hardware-inventory/DomainIntegration.php','modules/hardware-inventory/Profile.php',
    'modules/hardware-inventory/OcsXmlAdapter.php','modules/hardware-inventory/AssetBridge.php',
    'modules/hardware-inventory/CollectorAccess.php','modules/hardware-inventory/LegacyRoutes.php',
    'client-agent/Install-OCSAgent-GPO.ps1','client-agent/Collect-OCSInventory.ps1',
    'client-agent/Configure-OCSInventory-Task.ps1','client-agent/Provision-OCSCredentials.ps1',
    'client-agent/x86/OCS-NG-Windows-Agent-Setup.exe','client-agent/x64/OCS-NG-Windows-Agent-Setup.exe',
    'tools/provision-ocs-gpo.php','docs/HARDWARE-INVENTORY-1.63.13-OCS-INSTALL-GUIDE-FA.md',
    'docs/hardware-inventory/RELEASE-ACCEPTANCE-1.63.13-FA.md',
    'tools/hardware-inventory/Sign-Agent.ps1','tools/hardware-inventory/Test-NetworkAcceptance.ps1'
];
foreach ($requiredFiles as $relative) {
    if (!is_file($stage . '/files/' . $relative)) throw new RuntimeException('Updater stage is missing required full-module/OCS file ' . $relative);
}
if (trim((string) file_get_contents($stage . '/files/VERSION')) !== '1.63.13') {
    throw new RuntimeException('Staged VERSION does not match package manifest.');
}

/* Negative tests: the official updater must reject unsupported bases and incomplete ZIPs. */
file_put_contents($tempRoot . '/VERSION', "1.63.11\n");
$prerequisiteRejected = false;
try { system_update_read_package($zipPath); } catch (RuntimeException) { $prerequisiteRejected = true; }
if (!$prerequisiteRejected) throw new RuntimeException('Official updater did not reject an unsupported base version.');
file_put_contents($tempRoot . '/VERSION', "1.63.12\n");

$missingMigrationZip = $tempRoot . '/missing-migration.zip';
if (!copy($zipPath, $missingMigrationZip)) throw new RuntimeException('Cannot create negative-test ZIP.');
$bad = new ZipArchive();
if ($bad->open($missingMigrationZip) !== true) throw new RuntimeException('Cannot open negative-test ZIP.');
$bad->deleteName('migrations/052-hardware-inventory-switches.sql');
$bad->close();
$rejected = false;
try { system_update_read_package($missingMigrationZip); } catch (RuntimeException) { $rejected = true; }
if (!$rejected) throw new RuntimeException('Official updater accepted a package with a missing declared migration.');

echo "Hardware Inventory package integration passed: official updater reader/extractor, minimum-version guard, nine-migration order, all eight module tabs and independent entrypoint, OCS x86/x64 installers, server acceptance scripts/runbook, file manifest and missing-migration rejection.\n";
