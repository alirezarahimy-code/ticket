<?php
declare(strict_types=1);

$zipPath = $argv[1] ?? '';
if ($zipPath === '' || !is_file($zipPath)) {
    fwrite(STDERR, "Usage: php tests/test_hwi_updater_rollback.php path/to/update.zip\n");
    exit(2);
}
if (!class_exists('ZipArchive')) throw new RuntimeException('ZipArchive is required.');
$host = getenv('HWI_DB_HOST') ?: '127.0.0.1';
$port = getenv('HWI_DB_PORT') ?: '3306';
$name = getenv('HWI_DB_NAME') ?: 'hwi_updater_test';
$user = getenv('HWI_DB_USER') ?: 'root';
$pass = getenv('HWI_DB_PASSWORD') ?: 'root';
$GLOBALS['hwiRollbackPdo'] = new PDO(
    "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
    $user,
    $pass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
$GLOBALS['hwiRollbackBackups'] = 0;

function db(): PDO { return $GLOBALS['hwiRollbackPdo']; }
function cfg(string $key, mixed $default = null): mixed
{
    return match ($key) {
        'database.host' => getenv('HWI_DB_HOST') ?: '127.0.0.1',
        'database.port' => (int) (getenv('HWI_DB_PORT') ?: 3306),
        'database.user' => getenv('HWI_DB_USER') ?: 'root',
        'database.name' => getenv('HWI_DB_NAME') ?: 'hwi_updater_test',
        default => $default,
    };
}
function backup_mysql_binary(string $name): ?string { return '/usr/bin/mysql'; }
function create_backup_bundle(): array
{
    $GLOBALS['hwiRollbackBackups']++;
    return ['path'=>'','name'=>'rollback-test-backup'];
}
function backup_run_process(string $binary, array $args, string $sqlFile): void
{
    throw new RuntimeException('Unexpected migration execution in rollback-only test.');
}
function save_audit_required(int $actorId, string $eventType, ?int $entityId, array $details): void {}

$db = db();
$db->exec("CREATE TABLE IF NOT EXISTS schema_updates (
    id INT AUTO_INCREMENT PRIMARY KEY,
    version VARCHAR(32) NOT NULL,
    migration VARCHAR(190) NOT NULL,
    applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_schema_update (version,migration)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
foreach ([
    '043-hardware-inventory-core.sql',
    '044-hardware-inventory-notes-and-tags.sql',
    '045-hardware-inventory-profiles.sql',
    '046-hardware-inventory-security-hardening.sql',
    '047-hardware-inventory-independent-permissions.sql',
] as $migration) {
    $db->prepare('INSERT IGNORE INTO schema_updates(version,migration) VALUES(?,?)')->execute(['1.63.12',$migration]);
}

$db->prepare('INSERT IGNORE INTO schema_updates(version,migration) VALUES(?,?)')->execute(['1.63.13','048-hardware-inventory-view-permission-dependency.sql']);
$db->prepare('INSERT IGNORE INTO schema_updates(version,migration) VALUES(?,?)')->execute(['1.63.13','049-hardware-inventory-deployment-queue.sql']);
$db->prepare('INSERT IGNORE INTO schema_updates(version,migration) VALUES(?,?)')->execute(['1.63.13','050-hardware-inventory-agent-directory-scope.sql']);
$db->prepare('INSERT IGNORE INTO schema_updates(version,migration) VALUES(?,?)')->execute(['1.63.13','052-hardware-inventory-switches.sql']);

$tempRoot = sys_get_temp_dir() . '/hwi-updater-rollback-' . bin2hex(random_bytes(6));
if (!mkdir($tempRoot,0700,true)) throw new RuntimeException('Cannot create rollback integration root.');
mkdir($tempRoot . '/modules/hardware-inventory',0700,true);
mkdir($tempRoot . '/tools',0700,true);
file_put_contents($tempRoot . '/VERSION',"1.63.12\n");
file_put_contents($tempRoot . '/index.php',"index-sentinel\n");
file_put_contents($tempRoot . '/permissions.php',"permissions-sentinel\n");
file_put_contents($tempRoot . '/system-update.php',"updater-sentinel\n");
file_put_contents($tempRoot . '/modules/hardware-inventory/Page.php',"page-sentinel\n");
$lateTarget = $tempRoot . '/tools/manage-hardware-inventory-agent.php';
if (!mkdir($lateTarget,0700,true)) throw new RuntimeException('Cannot prepare late destination failure fixture.');
define('APP_ROOT',$tempRoot);
require dirname(__DIR__) . '/system-update.php';

$upload = ['error'=>UPLOAD_ERR_OK,'name'=>'ticket-hardware-inventory-1.63.13-r27-update.zip','size'=>filesize($zipPath),'tmp_name'=>$zipPath];
$failed = false;
try { system_update_apply($upload,['id'=>1]); }
catch (RuntimeException $e) {
    $failed = str_contains($e->getMessage(),'بازیابی شدند')
        && str_contains($e->getMessage(),'tools/manage-hardware-inventory-agent.php');
}
if (!$failed) throw new RuntimeException('Updated official updater did not report the simulated late copy failure and successful restoration.');
foreach ([
    'VERSION'=>'1.63.12',
    'index.php'=>'index-sentinel',
    'permissions.php'=>'permissions-sentinel',
    'system-update.php'=>'updater-sentinel',
    'modules/hardware-inventory/Page.php'=>'page-sentinel',
] as $relative=>$expected) {
    if (trim((string) file_get_contents(APP_ROOT . '/' . $relative)) !== $expected) {
        throw new RuntimeException('Updated updater failed to restore ' . $relative);
    }
}
if (!is_dir($lateTarget)) throw new RuntimeException('Updated updater replaced the deliberate destination directory.');
if ($GLOBALS['hwiRollbackBackups'] !== 1) throw new RuntimeException('Updated updater did not create its safety backup before replacing files.');

echo "Hardware Inventory updater rollback integration: updated official updater restored all prior files, including itself, and VERSION after a late file-copy failure.\n";
