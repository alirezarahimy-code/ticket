<?php
declare(strict_types=1);

/**
 * Build the 1.63.13 r29 Hardware Inventory update package.
 *
 * Update ZIP rules (system-update.php):
 *   manifest.json + migrations/*.sql at the ZIP root + files/... only.
 * The manifest.files list must match the files/ entries in the ZIP exactly.
 *
 * r28 is the base file set (agent, OCS binaries, scripts, docs). Current
 * project files replace matching r28 paths, and the new r29 files/migrations
 * are added. Existing artifacts are never overwritten.
 *
 * Usage: php tools/build_hwi_1_63_13_r29.php [path-to-r28.zip]
 */

$root = dirname(__DIR__);
$r28Candidates = array_filter([
    $argv[1] ?? null,
    getenv('HWI_R28_ZIP') ?: null,
    $root . '/downloads/ticket-hardware-inventory-1.63.13-r28-ocs-repair.zip',
    'C:/Users/MINI-HP/Downloads/ticket-hardware-inventory-1.63.13-r28-ocs-repair.zip',
]);
$r28 = null;
foreach ($r28Candidates as $candidate) {
    if (is_file((string) $candidate)) { $r28 = (string) $candidate; break; }
}
if ($r28 === null) {
    fwrite(STDERR, "r28 base ZIP not found. Pass its path as the first argument.\n");
    exit(1);
}

const VERSION = '1.63.13';
const PACKAGE_NAME = 'ticket-hardware-inventory-1.63.13-r29-change-control';

$hwiMigrations = [
    '043-hardware-inventory-core.sql',
    '044-hardware-inventory-notes-and-tags.sql',
    '045-hardware-inventory-profiles.sql',
    '046-hardware-inventory-security-hardening.sql',
    '047-hardware-inventory-independent-permissions.sql',
    '048-hardware-inventory-view-permission-dependency.sql',
    '049-hardware-inventory-search-index.sql',
    '050-hardware-inventory-handovers.sql',
    '052-hardware-inventory-switches.sql',
    '053-hardware-inventory-core.sql',
    '054-hardware-inventory-ocs-credentials.sql',
    '055-hardware-inventory-change-control.sql',
];

$zip = new ZipArchive();
if ($zip->open($r28) !== true) {
    fwrite(STDERR, "Cannot open r28 ZIP: {$r28}\n");
    exit(1);
}

/** @var array<string,string> $files relative path under files/ => content */
$files = [];
$baseMigrations = [];
for ($i = 0; $i < $zip->numFiles; $i++) {
    $name = (string) $zip->getNameIndex($i);
    if (str_ends_with($name, '/')) continue;
    if (str_starts_with($name, 'files/')) {
        $rel = substr($name, 6);
        if (str_starts_with($rel, 'migrations/')) continue; // rebuilt below
        $files[$rel] = (string) $zip->getFromIndex($i);
    } elseif (str_starts_with($name, 'migrations/')) {
        $baseMigrations[substr($name, 11)] = (string) $zip->getFromIndex($i);
    }
}
$zip->close();

// Drop every legacy Ticket-specific agent/collector artifact inherited from r28.
// Only the official OCS Agent 2.11.0.1 path and its adapter/API are allowed.
$legacyExact = [
    'modules/hardware-inventory/AgentSigning.php',
    'modules/hardware-inventory/CollectorAccess.php',
    'modules/hardware-inventory/DeploymentQueue.php',
    'modules/hardware-inventory/ServerSetup.php',
    'api/inventory.php',
    'api/system-alarms.php',
    'tools/create-hardware-inventory-agent.php',
    'tools/manage-hardware-inventory-agent.php',
    'tools/run-hardware-inventory-deployment-worker.php',
    'docs/HARDWARE-INVENTORY-1.63.13-INSTALL-GUIDE-FA.md',
    'docs/hardware-inventory/AGENT-HANDOFF-1.63.13-FA.md',
    'docs/hardware-inventory/LEGACY-ASSET-TABLES-FA.md',
];
$allowedTools = ['Explain-Profile.php', 'Update-DocFieldCounts.ps1'];
foreach (array_keys($files) as $rel) {
    if (in_array($rel, $legacyExact, true)
        || str_starts_with($rel, 'modules/hardware-inventory/agent/')
        || (str_starts_with($rel, 'tools/hardware-inventory/') && !in_array(substr($rel, strlen('tools/hardware-inventory/')), $allowedTools, true))) {
        unset($files[$rel]);
    }
}

// Current project files replace matching r28 paths.
foreach (array_keys($files) as $rel) {
    $local = $root . '/' . $rel;
    if (is_file($local)) $files[$rel] = (string) file_get_contents($local);
}

// Overlay local trees and specific files (adds new r29 files too).
$overlayTree = static function (string $dir) use (&$files, $root): void {
    if (!is_dir($root . '/' . $dir)) return;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $item) {
        if (!$item->isFile()) continue;
        $rel = str_replace('\\', '/', substr($item->getPathname(), strlen($root) + 1));
        if (str_contains($rel, '/bin/') || str_contains($rel, '/obj/') || str_contains($rel, '__pycache__')) continue;
        if (preg_match('/\.(pdb|pyc)$/i', $rel)) continue;
        if (str_starts_with($rel, 'files/')) continue;
        $files[$rel] = (string) file_get_contents($item->getPathname());
    }
};
$overlayTree('modules/hardware-inventory');
$overlayTree('client-agent');
$overlayTree('tools/hardware-inventory');

foreach ([
    'hardware-inventory.php',
    'index.php',
    'permissions.php',
    'api/hardware-inventory.php',
    'api/ocs-adapter.php',
    'tools/maintain-hardware-inventory.php',
    'tools/provision-ocs-gpo.php',
    'tools/build_hwi_1_63_13_r29.php',
    // اصلاحات لاگینگ (دسته‌بندی و گزارش‌ها) — در کنار ماژول شناسنامه در یک بسته
    'lib/render.php',
    'lib/logging-core.php',
    'lib/logging-csrf.php',
    'lib/activity-audit.php',
    'logging-dashboard.php',
    'system-health.php',
    'cron/check_logging_health.php',
    'cron/deliver_logging_issue_notifications.php',
    'cron/export_logging_agent_bundle.php',
    'cron/export_logging_integrity.php',
    'cron/rebuild_logging_issues.php',
    'VERSION',
    'docs/HARDWARE-INVENTORY-1.63.13-RELEASE-FA.md',
    'docs/HARDWARE-INVENTORY-1.63.13-OCS-INSTALL-GUIDE-FA.md',
    'docs/HARDWARE-INVENTORY-1.63.13-ROLLBACK-FA.md',
    'docs/HARDWARE-INVENTORY-1.63.13-r29-PACKAGE-FA.md',
    'docs/hardware-inventory/RELEASE-ACCEPTANCE-1.63.13-FA.md',
    'docs/third-party/OCS-Windows-Agent-LICENSE-2.11.0.1.txt',
] as $rel) {
    if (is_file($root . '/' . $rel)) $files[$rel] = (string) file_get_contents($root . '/' . $rel);
}
// Package builder itself
$files['tools/build_hwi_1_63_13_r29.php'] = (string) file_get_contents(__FILE__);
$files['VERSION'] = VERSION . "\n";

// Collect migrations: project copies, falling back to the r28 copy (053).
$migrationContents = [];
foreach ($hwiMigrations as $migration) {
    $local = $root . '/migrations/' . $migration;
    if (is_file($local)) $migrationContents[$migration] = (string) file_get_contents($local);
    elseif (isset($baseMigrations[$migration])) $migrationContents[$migration] = $baseMigrations[$migration];
    else { fwrite(STDERR, "Missing migration: {$migration}\n"); exit(1); }
}
foreach ($migrationContents as $migration => $content) {
    $files['migrations/' . $migration] = $content;
}

ksort($files, SORT_STRING);

$sha256 = [];
foreach ($files as $rel => $content) $sha256[$rel] = hash('sha256', $content);

$manifest = [
    'name' => PACKAGE_NAME,
    'version' => VERSION,
    'requires_version' => VERSION,
    'date' => '2027-01-01',
    'revision' => 'r29',
    'title' => 'بستهٔ ۱٫۶۳٫۱۳ r29 — کنترل تغییر سخت‌افزار، شناسنامه، گزارش‌ها و اصلاح لاگینگ',
    'description' => '1.63.13 r29 combined update: hardware change control (pending/approve/block), extraction interval, IT ticket history on computer profiles, live Active Directory user dropdown, three automatic profile fields, corrected change/ticket reports, blacklist dashboard card, all Hardware Inventory migrations (043-055), official OCS Agent scripts, full documentation, plus logging/reporting fixes (permission-based reports menu, charts removed, emergency failure logs with sanitized detail, and corrected error categorization so normal security events are not escalated to catastrophe and critical errors are not labeled minor). No legacy Ticket-specific agent or collector files are included.',
    'migrations' => $hwiMigrations,
    'files' => array_keys($files),
    'sha256' => $sha256,
    'notes' => 'Same-version repair/reinstall for Ticket 1.63.13. Idempotent migrations; migrations already recorded in schema_updates are skipped. Back up database and files before applying the package from the update page.',
];

$output = $root . '/downloads/' . PACKAGE_NAME . '.zip';
$sidecar = $output . '.sha256';
if (file_exists($output) || file_exists($sidecar)) {
    fwrite(STDERR, "Refusing to overwrite existing artifact: {$output}\n");
    exit(1);
}

$tmp = $output . '.building';
@unlink($tmp);
$out = new ZipArchive();
if ($out->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    fwrite(STDERR, "Cannot create ZIP: {$tmp}\n");
    exit(1);
}
$out->addFromString('manifest.json', json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
foreach ($migrationContents as $migration => $content) {
    $out->addFromString('migrations/' . $migration, $content);
}
foreach ($files as $rel => $content) {
    if ($rel === 'VERSION' || str_starts_with($rel, 'migrations/')) { /* also under files/ per manifest */ }
    $out->addFromString('files/' . $rel, $content);
}
$out->close();
rename($tmp, $output);

$digest = hash_file('sha256', $output);
file_put_contents($sidecar, $digest . ' *' . basename($output) . "\n");
echo "PACKAGE " . basename($output) . "\n";
echo "files=" . count($files) . " migrations=" . count($migrationContents) . " bytes=" . filesize($output) . " sha256={$digest}\n";
