<?php
declare(strict_types=1);

/**
 * Remove obsolete server-side .NET HardwareInventory.Agent source/deployment
 * files only after OCS pilot acceptance. A ZIP backup is mandatory.
 *
 * Usage:
 * php tools/cleanup-legacy-hwi-agent.php --backup-dir="D:\HWI-Legacy-Backup" --confirm=remove-legacy-agent
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/bootstrap.php';

function hwi_cleanup_fail(string $message): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}

$options = getopt('', ['backup-dir:', 'confirm:']);
$backupDir = trim((string)($options['backup-dir'] ?? ''));
$confirm = trim((string)($options['confirm'] ?? ''));
if ($confirm !== 'remove-legacy-agent' || $backupDir === '') {
    hwi_cleanup_fail('Usage: php tools/cleanup-legacy-hwi-agent.php --backup-dir="D:\\HWI-Legacy-Backup" --confirm=remove-legacy-agent');
}

$appRoot = realpath(dirname(__DIR__));
if (!is_string($appRoot)) hwi_cleanup_fail('Ticket root cannot be resolved.');
if (!class_exists('ZipArchive')) hwi_cleanup_fail('ZipArchive is required to create a rollback backup.');

if (!is_dir($backupDir) && !mkdir($backupDir, 0700, true) && !is_dir($backupDir)) {
    hwi_cleanup_fail('Cannot create backup directory.');
}
$backupReal = realpath($backupDir);
if (!is_string($backupReal) || strcasecmp($backupReal, $appRoot) === 0
    || stripos($backupReal, $appRoot . DIRECTORY_SEPARATOR) === 0) {
    hwi_cleanup_fail('Backup directory must be outside the Ticket web root.');
}
if (!is_writable($backupReal)) hwi_cleanup_fail('Backup directory is not writable.');

$pagePath = $appRoot . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'hardware-inventory' . DIRECTORY_SEPARATOR . 'Page.php';
$apiPath = $appRoot . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'hardware-inventory.php';
$ocsApiPath = $appRoot . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'ocs-adapter.php';
$legacyUninstall = $appRoot . DIRECTORY_SEPARATOR . 'client-agent' . DIRECTORY_SEPARATOR . 'Uninstall-LegacyHardwareInventoryAgent.ps1';
if (!is_file($pagePath) || !is_file($apiPath) || !is_file($ocsApiPath) || !is_file($legacyUninstall)) {
    hwi_cleanup_fail('OCS deployment files are incomplete; cleanup was not started.');
}
$page = (string)file_get_contents($pagePath);
if (str_contains($page, 'DeploymentQueue.php') || str_contains($page, 'hwi_deployment_')) {
    hwi_cleanup_fail('Page.php still references the old deployment queue; cleanup was not started.');
}

$relativePaths = [
    'modules/hardware-inventory/agent',
    'modules/hardware-inventory/DeploymentQueue.php',
    'tools/run-hardware-inventory-deployment-worker.php',
    'tools/hardware-inventory',
];
$targets = [];
foreach ($relativePaths as $relative) {
    $target = $appRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    if (is_link($target)) hwi_cleanup_fail('Symlink target is not allowed: ' . $relative);
    if (!file_exists($target)) continue;
    $real = realpath($target);
    if (!is_string($real) || ($real !== $appRoot && !str_starts_with($real, $appRoot . DIRECTORY_SEPARATOR))) {
        hwi_cleanup_fail('Target escapes Ticket root: ' . $relative);
    }
    $targets[] = ['relative'=>$relative,'path'=>$target];
}
if ($targets === []) {
    echo "No obsolete server-side HWI Agent files were found. No changes made." . PHP_EOL;
    exit(0);
}

$zipPath = $backupReal . DIRECTORY_SEPARATOR . 'legacy-hwi-agent-' . date('Ymd-His') . '.zip';
$zip = new ZipArchive();
if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
    hwi_cleanup_fail('Could not create mandatory legacy backup ZIP.');
}
try {
    foreach ($targets as $target) {
        $path = $target['path'];
        if (is_file($path)) {
            $zip->addFile($path, $target['relative']);
            continue;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $entry) {
            if ($entry->isLink()) throw new RuntimeException('Symlink found under legacy target: ' . $entry->getPathname());
            $relative = ltrim(str_replace('\\', '/', substr($entry->getPathname(), strlen($appRoot))), '/');
            if ($entry->isDir()) {
                $zip->addEmptyDir($relative);
            } elseif ($entry->isFile()) {
                $zip->addFile($entry->getPathname(), $relative);
            }
        }
    }
} catch (Throwable $e) {
    $zip->close();
    @unlink($zipPath);
    hwi_cleanup_fail('Backup failed; no files were removed: ' . $e->getMessage());
}
$zip->close();
if (!is_file($zipPath) || filesize($zipPath) < 100) {
    @unlink($zipPath);
    hwi_cleanup_fail('Backup ZIP verification failed; no files were removed.');
}
$verify = new ZipArchive();
if ($verify->open($zipPath) !== true || $verify->numFiles < 1) {
    if ($verify instanceof ZipArchive) $verify->close();
    @unlink($zipPath);
    hwi_cleanup_fail('Backup ZIP could not be reopened; no files were removed.');
}
$verify->close();

$removed = [];
try {
    foreach ($targets as $target) {
        $path = $target['path'];
        if (is_file($path)) {
            if (!unlink($path)) throw new RuntimeException('Could not remove ' . $target['relative']);
        } else {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($iterator as $entry) {
                if ($entry->isLink()) throw new RuntimeException('Symlink encountered during removal.');
                if ($entry->isDir()) {
                    if (!rmdir($entry->getPathname())) throw new RuntimeException('Could not remove directory ' . $entry->getPathname());
                } elseif ($entry->isFile()) {
                    if (!unlink($entry->getPathname())) throw new RuntimeException('Could not remove file ' . $entry->getPathname());
                }
            }
            if (!rmdir($path)) throw new RuntimeException('Could not remove directory ' . $target['relative']);
        }
        $removed[] = $target['relative'];
    }
} catch (Throwable $e) {
    $restore = new ZipArchive();
    $restored = $restore->open($zipPath) === true;
    if ($restored) {
        $restored = $restore->extractTo($appRoot);
        $restore->close();
    }
    hwi_cleanup_fail('Cleanup failed. Automatic restore ' . ($restored ? 'completed' : 'could not be confirmed') . '; backup retained at ' . $zipPath . '. Error: ' . $e->getMessage());
}

echo 'Backup: ' . $zipPath . PHP_EOL;
echo 'Removed obsolete server-side custom Agent files:' . PHP_EOL;
foreach ($removed as $relative) echo ' - ' . $relative . PHP_EOL;
echo 'Not removed: client-agent/Collect-Inventory.ps1, tools/collect_server_inventory.ps1, api/inventory.php, asset-profile.php, and any client-side Windows service.' . PHP_EOL;
