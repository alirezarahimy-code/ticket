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
    '043-hardware-inventory-core.sql',
    '044-hardware-inventory-notes-and-tags.sql',
    '045-hardware-inventory-profiles.sql',
    '046-hardware-inventory-security-hardening.sql',
    '047-hardware-inventory-independent-permissions.sql',
    '048-hardware-inventory-view-permission-dependency.sql',
    '049-hardware-inventory-deployment-queue.sql',
];
if ($package['migrations'] !== $expectedMigrations) throw new RuntimeException('Updater migration order/list differs from the release contract.');
$stage = $tempRoot . '/stage';
if (!mkdir($stage, 0700, true)) throw new RuntimeException('Cannot create updater stage.');
system_update_extract_package($zipPath, $stage, $package['manifest']);
foreach ($expectedMigrations as $migration) {
    if (!is_file($stage . '/migrations/' . $migration)) throw new RuntimeException('Updater stage is missing migration ' . $migration);
}
foreach (['VERSION','system-update.php','permissions.php','index.php','lib/render.php','schema.sql','api/hardware-inventory.php','api/ocs-adapter.php','modules/hardware-inventory/Page.php','modules/hardware-inventory/DomainIntegration.php','modules/hardware-inventory/Profile.php','modules/hardware-inventory/OcsXmlAdapter.php','modules/hardware-inventory/README-FA.md','client-agent/Collect-OCSInventory.ps1','client-agent/Provision-OCSCredentials.ps1','client-agent/Configure-OCSInventory-Task.ps1','client-agent/Install-OCSAgent-GPO.ps1','client-agent/Test-OCSAgent-Deployment.ps1','client-agent/Uninstall-OCSAgent.ps1','client-agent/Uninstall-LegacyHardwareInventoryAgent.ps1','client-agent/x86/OCS-NG-Windows-Agent-Setup.exe','client-agent/x64/OCS-NG-Windows-Agent-Setup.exe','client-agent/upstream/OCS-Windows-Agent-2.11.0.1_x86.zip','client-agent/upstream/OCS-Windows-Agent-2.11.0.1_x64.zip','docs/third-party/OCS-Windows-Agent-LICENSE-2.11.0.1.txt','docs/hardware-inventory/RELEASE-ACCEPTANCE-1.63.13-FA.md','tools/provision-ocs-gpo.php','tools/cleanup-legacy-hwi-agent.php'] as $relative) {
    if (!is_file($stage . '/files/' . $relative)) throw new RuntimeException('Updater stage is missing application file ' . $relative);
}
if (trim((string) file_get_contents($stage . '/files/VERSION')) !== '1.63.13') {
    throw new RuntimeException('Staged VERSION does not match package manifest.');
}
if (is_file($stage . '/files/modules/hardware-inventory/agent/publish/win-x64/HardwareInventory.Agent.exe')) {
    throw new RuntimeException('Custom Ticket .NET Agent binary must not be shipped as the OCS Agent.');
}

/* Negative tests: the official updater must reject unsupported bases and incomplete ZIPs. */
file_put_contents($tempRoot . '/VERSION', "1.63.10\n");
$prerequisiteRejected = false;
try { system_update_read_package($zipPath); } catch (RuntimeException) { $prerequisiteRejected = true; }
if (!$prerequisiteRejected) throw new RuntimeException('Official updater did not reject an unsupported base version.');
file_put_contents($tempRoot . '/VERSION', "1.63.12\n");

$missingMigrationZip = $tempRoot . '/missing-migration.zip';
if (!copy($zipPath, $missingMigrationZip)) throw new RuntimeException('Cannot create negative-test ZIP.');
$bad = new ZipArchive();
if ($bad->open($missingMigrationZip) !== true) throw new RuntimeException('Cannot open negative-test ZIP.');
$bad->deleteName('migrations/049-hardware-inventory-deployment-queue.sql');
$bad->close();
$rejected = false;
try { system_update_read_package($missingMigrationZip); } catch (RuntimeException) { $rejected = true; }
if (!$rejected) throw new RuntimeException('Official updater accepted a package with a missing declared migration.');

echo "Hardware Inventory package integration passed: official updater reader/extractor, minimum-version guard, seven-migration order, OCS x86/x64 installers, server acceptance scripts/runbook, file manifest and missing-migration rejection.\n";
