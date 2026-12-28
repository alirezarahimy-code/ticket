<?php
declare(strict_types=1);

$zipPath = $argv[1] ?? '';
if ($zipPath === '' || !is_file($zipPath)) {
    fwrite(STDERR, "Usage: php tests/test_hwi_updater_apply.php path/to/update.zip\n");
    exit(2);
}
if (!class_exists('ZipArchive')) throw new RuntimeException('ZipArchive is required.');
// Historical regression fixture; this is not the R5 apply test.
$metadataZip = new ZipArchive();
if ($metadataZip->open($zipPath) !== true) throw new RuntimeException('Cannot open ZIP.');
$metadata = json_decode((string) $metadataZip->getFromName('manifest.json'), true);
$metadataZip->close();
if (($metadata['version'] ?? null) !== '1.63.12' || version_compare((string) ($metadata['requires_version'] ?? '0'), '1.63.11', '>')) {
    fwrite(STDERR, "Historical 1.63.11 -> 1.63.12 fixture; for current ZIPs use tests/test_hwi_r5_apply.php.\n");
    exit(2);
}
$host = getenv('HWI_DB_HOST') ?: '127.0.0.1';
$port = getenv('HWI_DB_PORT') ?: '3306';
$name = getenv('HWI_DB_NAME') ?: 'hwi_test';
$user = getenv('HWI_DB_USER') ?: 'root';
$pass = getenv('HWI_DB_PASSWORD') ?: 'root';
$GLOBALS['hwiUpdaterPdo'] = new PDO(
    "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
    $user,
    $pass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
$GLOBALS['hwiUpdaterBackupCount'] = 0;

function db(): PDO { return $GLOBALS['hwiUpdaterPdo']; }
function cfg(string $key, mixed $default = null): mixed
{
    return match ($key) {
        'database.host' => getenv('HWI_DB_HOST') ?: '127.0.0.1',
        'database.port' => (int) (getenv('HWI_DB_PORT') ?: 3306),
        'database.user' => getenv('HWI_DB_USER') ?: 'root',
        'database.name' => getenv('HWI_DB_NAME') ?: 'hwi_test',
        default => $default,
    };
}
function backup_mysql_binary(string $name): ?string { return '/usr/bin/mysql'; }
function create_backup_bundle(): array
{
    $GLOBALS['hwiUpdaterBackupCount']++;
    return ['path' => '', 'name' => 'test-backup-' . $GLOBALS['hwiUpdaterBackupCount']];
}
function backup_run_process(string $binary, array $args, string $sqlFile): void
{
    $sql = file_get_contents($sqlFile);
    if (!is_string($sql)) throw new RuntimeException('Cannot read migration file.');
    foreach (preg_split('/;\s*(?:\r?\n|$)/', trim($sql)) ?: [] as $statement) {
        $statement = trim($statement);
        if ($statement === '') continue;
        try { db()->exec($statement); }
        catch (Throwable $e) { throw new RuntimeException('ERROR: ' . $e->getMessage(), 0, $e); }
    }
}
function save_audit_required(int $actorId, string $eventType, ?int $entityId, array $details): void {}

$db = db();
$db->exec("CREATE TABLE IF NOT EXISTS users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(190) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$db->exec("CREATE TABLE IF NOT EXISTS role_permissions (
    role VARCHAR(40) NOT NULL,
    permission VARCHAR(80) NOT NULL,
    PRIMARY KEY(role,permission)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$db->exec("CREATE TABLE IF NOT EXISTS user_access_group_permissions (
    group_id INT UNSIGNED NOT NULL,
    permission_code VARCHAR(100) NOT NULL,
    assigned_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(group_id,permission_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$tempRoot = sys_get_temp_dir() . '/hwi-updater-apply-' . bin2hex(random_bytes(6));
if (!mkdir($tempRoot, 0700, true)) throw new RuntimeException('Cannot create updater integration root.');
file_put_contents($tempRoot . '/VERSION', "1.63.11\n");
file_put_contents($tempRoot . '/permissions.php', "before-update\n");
define('APP_ROOT', $tempRoot);
$updaterSource = getenv('HWI_UPDATER_SOURCE') ?: dirname(__DIR__) . '/system-update.php';
if (!is_file($updaterSource)) throw new RuntimeException('Updater source file was not found: ' . $updaterSource);
require $updaterSource;

$upload = ['error'=>UPLOAD_ERR_OK,'name'=>'ticket-hardware-inventory-1.63.12-update.zip','size'=>filesize($zipPath),'tmp_name'=>$zipPath];
$result = system_update_apply($upload, ['id'=>1]);
$expected = [
    '053-hardware-inventory-core.sql',
    '044-hardware-inventory-notes-and-tags.sql',
    '045-hardware-inventory-profiles.sql',
    '046-hardware-inventory-security-hardening.sql',
    '047-hardware-inventory-independent-permissions.sql',
];
if ($result['from'] !== '1.63.11' || $result['version'] !== '1.63.12' || $result['migrations'] !== $expected) {
    throw new RuntimeException('Official updater did not apply the expected base-to-target migration sequence.');
}
if (trim((string) file_get_contents(APP_ROOT . '/VERSION')) !== '1.63.12') {
    throw new RuntimeException('Official updater did not replace VERSION after success.');
}
if (trim((string) file_get_contents(APP_ROOT . '/permissions.php')) === 'before-update') {
    throw new RuntimeException('Official updater did not replace the permissions catalog file.');
}
$recorded = (int) $db->query("SELECT COUNT(*) FROM schema_updates WHERE version='1.63.12'")->fetchColumn();
if ($recorded !== 5) throw new RuntimeException('Official updater did not record all five applied migrations.');
foreach (['hardware_inventory_agents','hardware_inventory_snapshots','hardware_inventory_previous_tokens','hardware_inventory_rate_limits'] as $table) {
    $q = $db->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
    $q->execute([$table]);
    if ((int) $q->fetchColumn() !== 1) throw new RuntimeException('Official updater did not create ' . $table);
}

/* Build a syntactically valid package whose final migration fails before any app files are copied. */
$badZipPath = $tempRoot . '/intentional-migration-failure.zip';
$input = new ZipArchive();
$output = new ZipArchive();
if ($input->open($zipPath) !== true || $output->open($badZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    throw new RuntimeException('Cannot create updater failure fixture.');
}
try {
    $manifestRaw = $input->getFromName('manifest.json');
    if (!is_string($manifestRaw)) throw new RuntimeException('Package manifest is missing.');
    $manifest = json_decode($manifestRaw, true, 64, JSON_THROW_ON_ERROR);
    $manifest['version'] = '1.63.13';
    $manifest['requires_version'] = '1.63.12';
    $manifest['migrations'][] = '048-hwi-ci-failure.sql';
    for ($i=0; $i<$input->numFiles; $i++) {
        $entry = (string) $input->getNameIndex($i);
        if ($entry === '' || str_ends_with($entry, '/')) continue;
        if ($entry === 'manifest.json') {
            $output->addFromString('manifest.json', json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
        } elseif ($entry === 'files/VERSION') {
            $output->addFromString('files/VERSION', "1.63.13\n");
        } else {
            $bytes = $input->getFromIndex($i);
            if ($bytes === false) throw new RuntimeException('Cannot read ZIP entry ' . $entry);
            $output->addFromString($entry, $bytes);
        }
    }
    $output->addFromString('migrations/048-hwi-ci-failure.sql', "THIS IS INTENTIONALLY INVALID SQL;\n");
} finally {
    $input->close();
    $output->close();
}

file_put_contents(APP_ROOT . '/VERSION', "1.63.12\n");
file_put_contents(APP_ROOT . '/permissions.php', "sentinel-before-failed-update\n");
$failureUpload = ['error'=>UPLOAD_ERR_OK,'name'=>'intentional-migration-failure.zip','size'=>filesize($badZipPath),'tmp_name'=>$badZipPath];
$failedAsExpected = false;
try { system_update_apply($failureUpload, ['id'=>1]); }
catch (RuntimeException $e) { $failedAsExpected = str_contains($e->getMessage(), '048-hwi-ci-failure.sql'); }
if (!$failedAsExpected) throw new RuntimeException('Official updater did not stop on the deliberately failing migration.');
if (trim((string) file_get_contents(APP_ROOT . '/VERSION')) !== '1.63.12'
    || trim((string) file_get_contents(APP_ROOT . '/permissions.php')) !== 'sentinel-before-failed-update') {
    throw new RuntimeException('Failed migration changed application files or VERSION before the copy phase.');
}
if ((int) $db->query("SELECT COUNT(*) FROM schema_updates WHERE migration='048-hwi-ci-failure.sql'")->fetchColumn() !== 0) {
    throw new RuntimeException('Failed migration was incorrectly recorded as applied.');
}
if ($GLOBALS['hwiUpdaterBackupCount'] < 2) throw new RuntimeException('Updater did not create a backup before the failure scenario.');

if ((getenv('HWI_TEST_UPDATER_MODE') ?: 'hardened') !== 'base') {
    /* Force a failure after two files have already been replaced and verify the updater restores them. */
    $copyFailureZip = $tempRoot . '/intentional-file-copy-failure.zip';
    $zip = new ZipArchive();
    if ($zip->open($copyFailureZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Cannot create file-copy rollback fixture.');
    $rollbackManifest = [
        'name' => 'hwi-updater-rollback-test',
        'version' => '1.63.13',
        'requires_version' => '1.63.12',
        'migrations' => [],
        'files' => ['VERSION','aaa-new-file.txt','permissions.php','zz/fail/child.txt'],
    ];
    $zip->addFromString('manifest.json', json_encode($rollbackManifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $zip->addFromString('files/VERSION', "1.63.13\n");
    $zip->addFromString('files/aaa-new-file.txt', "must-be-removed-on-rollback\n");
    $zip->addFromString('files/permissions.php', "replacement-permissions\n");
    $zip->addFromString('files/zz/fail/child.txt', "this-file-must-not-be-copied\n");
    $zip->close();
    file_put_contents(APP_ROOT . '/VERSION', "1.63.12\n");
    file_put_contents(APP_ROOT . '/permissions.php', "permissions-before-copy-failure\n");
    file_put_contents(APP_ROOT . '/zz', "blocking-file-before-copy-failure\n");
    $copyFailureUpload = ['error'=>UPLOAD_ERR_OK,'name'=>'intentional-file-copy-failure.zip','size'=>filesize($copyFailureZip),'tmp_name'=>$copyFailureZip];
    $copyFailedAsExpected = false;
    try { system_update_apply($copyFailureUpload, ['id'=>1]); }
    catch (RuntimeException $e) { $copyFailedAsExpected = str_contains($e->getMessage(), 'فایل‌های قبلی و VERSION بازیابی شدند'); }
    if (!$copyFailedAsExpected) throw new RuntimeException('Updater did not report a successful file rollback after the forced copy failure.');
    if (trim((string) file_get_contents(APP_ROOT . '/VERSION')) !== '1.63.12') throw new RuntimeException('VERSION was not restored after partial file-copy failure.');
    if (trim((string) file_get_contents(APP_ROOT . '/permissions.php')) !== 'permissions-before-copy-failure') throw new RuntimeException('An overwritten application file was not restored after partial file-copy failure.');
    if (is_file(APP_ROOT . '/aaa-new-file.txt')) throw new RuntimeException('A newly-created application file was not removed after partial file-copy failure.');
    if (trim((string) file_get_contents(APP_ROOT . '/zz')) !== 'blocking-file-before-copy-failure') throw new RuntimeException('The pre-existing path that triggered rollback was modified.');
    if ($GLOBALS['hwiUpdaterBackupCount'] < 3) throw new RuntimeException('Updater did not create a backup before the file-copy rollback scenario.');
    
    
}

if ((getenv('HWI_TEST_UPDATER_MODE') ?: 'hardened') === 'base') {
    echo "Hardware Inventory base-updater integration: 1.63.11 updater applied the final ZIP, all five migrations and files; migration-failure safety passed.\\n";
} else {
    echo "Hardware Inventory updater integration: hardened updater applied all five migrations and files; migration-failure safety and partial-file-copy rollback restored overwritten files, removed new files and preserved VERSION. Windows Agent rollback/ACK is covered by the separate Windows integration test.\\n";
}
