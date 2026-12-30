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
    '050-hardware-inventory-agent-directory-scope.sql',
    '052-hardware-inventory-switches.sql',
];
if ($package['migrations'] !== $expectedMigrations) throw new RuntimeException('Updater migration order/list differs from the release contract.');
$stage = $tempRoot . '/stage';
if (!mkdir($stage, 0700, true)) throw new RuntimeException('Cannot create updater stage.');
system_update_extract_package($zipPath, $stage, $package['manifest']);
foreach ($expectedMigrations as $migration) {
    if (!is_file($stage . '/migrations/' . $migration)) throw new RuntimeException('Updater stage is missing migration ' . $migration);
}
foreach (['VERSION','system-update.php','permissions.php','index.php','lib/render.php','schema.sql','api/hardware-inventory.php','modules/hardware-inventory/Page.php','modules/hardware-inventory/DomainIntegration.php','modules/hardware-inventory/DeploymentQueue.php','modules/hardware-inventory/Profile.php','modules/hardware-inventory/agent/deploy-via-smb.ps1','modules/hardware-inventory/agent/publish/win-x64/HardwareInventory.Agent.exe','modules/hardware-inventory/agent/publish/win-x64/appsettings.json','modules/hardware-inventory/agent/publish/win-x64/install.ps1','modules/hardware-inventory/agent/publish/win-x64/uninstall.ps1','modules/hardware-inventory/agent/publish/win-x64/README-FA.md','modules/hardware-inventory/agent/publish/win-x64/HardwareInventory.Agent.pdb','docs/hardware-inventory/RELEASE-ACCEPTANCE-1.63.13-FA.md','tools/hardware-inventory/Sign-Agent.ps1','tools/hardware-inventory/Test-NetworkAcceptance.ps1','tools/hardware-inventory/Initialize-InternalCodeSigning.ps1','tools/hardware-inventory/Install-InternalCodeSigningTrust.ps1','tools/hardware-inventory/Measure-AgentPerformance.ps1','tools/hardware-inventory/Initialize-DeploymentQueueKey.ps1','tools/hardware-inventory/Register-Deployment-WorkerTask.ps1','tools/run-hardware-inventory-deployment-worker.php'] as $relative) {
    if (!is_file($stage . '/files/' . $relative)) throw new RuntimeException('Updater stage is missing application file ' . $relative);
}
if (trim((string) file_get_contents($stage . '/files/VERSION')) !== '1.63.13') {
    throw new RuntimeException('Staged VERSION does not match package manifest.');
}
$agentExecutable = $stage . '/files/modules/hardware-inventory/agent/publish/win-x64/HardwareInventory.Agent.exe';
if (!is_file($agentExecutable) || filesize($agentExecutable) < 1024 * 1024) {
    throw new RuntimeException('The update ZIP does not contain the published Windows x64 Agent executable.');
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
$bad->deleteName('migrations/050-hardware-inventory-agent-directory-scope.sql');
$bad->close();
$rejected = false;
try { system_update_read_package($missingMigrationZip); } catch (RuntimeException) { $rejected = true; }
if (!$rejected) throw new RuntimeException('Official updater accepted a package with a missing declared migration.');

echo "Hardware Inventory package integration passed: official updater reader/extractor, minimum-version guard, nine-migration order, server acceptance scripts/runbook, file manifest and missing-migration rejection.\n";
