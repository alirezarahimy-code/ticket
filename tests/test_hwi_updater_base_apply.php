<?php
declare(strict_types=1);

$zipPath = $argv[1] ?? '';
$baseUpdaterPath = $argv[2] ?? '';
if ($zipPath === '' || !is_file($zipPath) || $baseUpdaterPath === '' || !is_file($baseUpdaterPath)) {
    fwrite(STDERR, "Usage: php tests/test_hwi_updater_base_apply.php path/to/update.zip path/to/base-system-update.php\n");
    exit(2);
}
if (!class_exists('ZipArchive')) throw new RuntimeException('ZipArchive is required.');
// Historical regression fixture; this is not the R5 apply test.
$metadataZip = new ZipArchive();
if ($metadataZip->open($zipPath) !== true) throw new RuntimeException('Cannot open ZIP.');
$metadata = json_decode((string) $metadataZip->getFromName('manifest.json'), true);
$metadataZip->close();
if (($metadata['version'] ?? null) !== '1.63.14' || version_compare((string) ($metadata['requires_version'] ?? '0'), '1.63.13', '>')) {
    fwrite(STDERR, "Historical 1.63.13 -> 1.63.14 fixture; for current ZIPs use tests/test_hwi_r5_apply.php.\n");
    exit(2);
}
$host = getenv('HWI_DB_HOST') ?: '127.0.0.1';
$port = getenv('HWI_DB_PORT') ?: '3306';
$name = getenv('HWI_DB_NAME') ?: 'hwi_updater_test';
$user = getenv('HWI_DB_USER') ?: 'root';
$pass = getenv('HWI_DB_PASSWORD') ?: 'root';
if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) throw new RuntimeException('Unsafe test database name.');
$adminPdo = new PDO(
    "mysql:host={$host};port={$port};charset=utf8mb4",
    $user,
    $pass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$adminPdo->exec("CREATE DATABASE IF NOT EXISTS `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$GLOBALS['hwiBaseUpdaterPdo'] = new PDO(
    "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
    $user,
    $pass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
$GLOBALS['hwiBaseUpdaterBackups'] = 0;
$GLOBALS['hwiBaseUpdaterBackupPaths'] = [];
function db(): PDO { return $GLOBALS['hwiBaseUpdaterPdo']; }
function cfg(string $key, mixed $default = null): mixed {
    return match ($key) {
        'database.host' => getenv('HWI_DB_HOST') ?: '127.0.0.1',
        'database.port' => (int) (getenv('HWI_DB_PORT') ?: 3306),
        'database.user' => getenv('HWI_DB_USER') ?: 'root',
        'database.name' => getenv('HWI_DB_NAME') ?: 'hwi_updater_test',
        default => $default,
    };
}
function backup_mysql_binary(string $name): ?string { return '/usr/bin/mysql'; }
function create_backup_bundle(): array {
    $GLOBALS['hwiBaseUpdaterBackups']++;
    $path = sys_get_temp_dir().'/hwi-base-updater-backup-'.bin2hex(random_bytes(5));
    if (!mkdir($path,0700,true)) throw new RuntimeException('Cannot create base updater backup fixture.');
    $GLOBALS['hwiBaseUpdaterBackupPaths'][] = $path;
    return ['path'=>$path,'name'=>basename($path)];
}
function backup_run_process(string $binary, array $args, string $sqlFile): void {
    $sql = file_get_contents($sqlFile);
    if (!is_string($sql)) throw new RuntimeException('ERROR: cannot read migration.');
    foreach (preg_split('/;\\s*(?:\\r?\\n|$)/', trim($sql)) ?: [] as $statement) {
        $statement = trim($statement);
        if ($statement === '') continue;
        try { db()->exec($statement); } catch (Throwable $e) { throw new RuntimeException('ERROR: '.$e->getMessage(),0,$e); }
    }
}
function save_audit_required(...$args): void {}

$db = db();
$baseTableCheck = $db->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
foreach (['settings','departments','users','tickets','role_permissions','user_access_groups','user_access_group_permissions'] as $baseTable) {
    $baseTableCheck->execute([$baseTable]);
    if ((int) $baseTableCheck->fetchColumn() !== 1) {
        throw new RuntimeException("The clean 1.63.13 schema snapshot is incomplete; missing base table {$baseTable}.");
    }
}
$db->exec("CREATE TABLE IF NOT EXISTS users (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, username VARCHAR(190) NOT NULL UNIQUE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$db->exec("CREATE TABLE IF NOT EXISTS role_permissions (role VARCHAR(40) NOT NULL, permission VARCHAR(80) NOT NULL, PRIMARY KEY(role,permission)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$db->exec("CREATE TABLE IF NOT EXISTS user_access_group_permissions (group_id INT UNSIGNED NOT NULL, permission_code VARCHAR(100) NOT NULL, assigned_by INT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(group_id,permission_code)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$db->exec("INSERT INTO user_access_groups(id,name) VALUES (1,'HWI base updater fixture') ON DUPLICATE KEY UPDATE name=VALUES(name)");
$db->exec("INSERT IGNORE INTO role_permissions(role,permission) VALUES ('agent','assets.view'),('agent','asset.edit'),('agent','asset.extract')");
$db->exec("INSERT IGNORE INTO user_access_group_permissions(group_id,permission_code) VALUES (1,'assets.view'),(1,'asset.edit'),(1,'asset.extract')");

/* A real 1.63.13 install already has 043-050 recorded; reproduce that baseline so
   the updater is exercised against the state this package actually ships. */
$db->exec("CREATE TABLE IF NOT EXISTS schema_updates (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, version VARCHAR(20) NOT NULL, migration VARCHAR(190) NOT NULL, applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_schema_updates_migration (migration)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
foreach ([
    '053-hardware-inventory-core.sql',
    '044-hardware-inventory-notes-and-tags.sql',
    '045-hardware-inventory-profiles.sql',
    '046-hardware-inventory-security-hardening.sql',
    '047-hardware-inventory-independent-permissions.sql',
    '048-hardware-inventory-view-permission-dependency.sql',
    '049-hardware-inventory-search-index.sql',
    '050-hardware-inventory-handovers.sql',
] as $baselineMigration) {
    $db->prepare("INSERT IGNORE INTO schema_updates (version, migration) VALUES ('1.63.13', ?)")->execute([$baselineMigration]);
}

$tempRoot = sys_get_temp_dir().'/hwi-base-updater-'.bin2hex(random_bytes(6));
if (!mkdir($tempRoot,0700,true)) throw new RuntimeException('Cannot create base updater fixture.');
file_put_contents($tempRoot.'/VERSION',"1.63.13\n");
file_put_contents($tempRoot.'/system-update.php',"base-updater-sentinel\n");
file_put_contents($tempRoot.'/index.php',"base-index-sentinel\n");
define('APP_ROOT',$tempRoot);
require $baseUpdaterPath;

$upload=['error'=>UPLOAD_ERR_OK,'name'=>'ticket-hardware-inventory-1.63.14-update.zip','size'=>filesize($zipPath),'tmp_name'=>$zipPath];
$result=system_update_apply($upload,['id'=>1]);
if (($result['from']??null)!=='1.63.13'||($result['version']??null)!=='1.63.14') throw new RuntimeException('The 1.63.13 base updater did not apply the 1.63.14 candidate package.');
if (trim((string)file_get_contents(APP_ROOT.'/VERSION'))!=='1.63.14') throw new RuntimeException('Base updater did not write target VERSION.');
if (trim((string)file_get_contents(APP_ROOT.'/index.php'))==='base-index-sentinel') throw new RuntimeException('Base updater did not replace application files.');
$updaterText=(string)file_get_contents(APP_ROOT.'/system-update.php');
if (!str_contains($updaterText,'usort($entries')||!str_contains($updaterText,'is_link($target)')) throw new RuntimeException('The package did not replace the legacy updater with the rollback-safe updater.');
// The 1.63.13 baseline already recorded 043-050 (the cumulative package ships all
// eight). The updater decides by migration **filename**, not by row version, so a
// later package that re-lists them must not run them again and must not duplicate
// the registry rows.
$baselineMigrations=(int)$db->query("SELECT COUNT(*) FROM schema_updates WHERE migration IN ('053-hardware-inventory-core.sql','044-hardware-inventory-notes-and-tags.sql','045-hardware-inventory-profiles.sql','046-hardware-inventory-security-hardening.sql','047-hardware-inventory-independent-permissions.sql','048-hardware-inventory-view-permission-dependency.sql','049-hardware-inventory-search-index.sql','050-hardware-inventory-handovers.sql')")->fetchColumn();
$duplicateMigrations=(int)$db->query("SELECT COUNT(*) FROM (SELECT migration FROM schema_updates GROUP BY migration HAVING COUNT(*) > 1) d")->fetchColumn();
$newMigrations=(int)$db->query("SELECT COUNT(*) FROM schema_updates WHERE migration LIKE '%hardware-inventory%' AND version NOT IN ('1.63.13','1.63.14')")->fetchColumn();
if ($baselineMigrations!==8 || $duplicateMigrations!==0 || $newMigrations!==0) throw new RuntimeException('The 1.63.14 package must preserve the 1.63.13 migration baseline (043-050) without reapplying or duplicating it.');
$firstSnapshot = $GLOBALS['hwiBaseUpdaterBackupPaths'][0] . '/system-files-before-update.zip';
if (!is_file($firstSnapshot)) throw new RuntimeException('Base updater did not create its pre-update file snapshot.');
$snapshotZip = new ZipArchive();
if ($snapshotZip->open($firstSnapshot) !== true) throw new RuntimeException('Cannot open the base updater file snapshot.');
try {
    if ($snapshotZip->getFromName('index.php') !== "base-index-sentinel\n"
        || $snapshotZip->getFromName('system-update.php') !== "base-updater-sentinel\n") {
        throw new RuntimeException('Base updater file snapshot cannot restore the original application files.');
    }
} finally { $snapshotZip->close(); }

/* Verify the base updater does not replace any application files when a later migration fails. */
$badZip=$tempRoot.'/failing-package.zip';
$source=new ZipArchive();$target=new ZipArchive();
if($source->open($zipPath)!==true||$target->open($badZip,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true) throw new RuntimeException('Cannot create failure package.');
try {
    $manifest=json_decode((string)$source->getFromName('manifest.json'),true,64,JSON_THROW_ON_ERROR);
    $manifest['version']='1.63.14';$manifest['requires_version']='1.63.13';$manifest['migrations'][]='049-base-updater-failure.sql';
    for($i=0;$i<$source->numFiles;$i++){
        $entry=(string)$source->getNameIndex($i);
        if($entry===''||str_ends_with($entry,'/')) continue;
        if($entry==='manifest.json') $target->addFromString($entry,json_encode($manifest,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        elseif($entry==='files/VERSION') $target->addFromString($entry,"1.63.14\n");
        else $target->addFromString($entry,(string)$source->getFromIndex($i));
    }
    $target->addFromString('migrations/049-base-updater-failure.sql',"THIS IS INTENTIONALLY INVALID SQL;\n");
} finally {$source->close();$target->close();}
file_put_contents(APP_ROOT.'/VERSION',"1.63.13\n");
file_put_contents(APP_ROOT.'/index.php',"index-before-failed-update\n");
file_put_contents(APP_ROOT.'/system-update.php',"updater-before-failed-update\n");
$failed=false;
try {system_update_apply(['error'=>UPLOAD_ERR_OK,'name'=>'failing.zip','size'=>filesize($badZip),'tmp_name'=>$badZip],['id'=>1]);}
catch(RuntimeException $e){$failed=str_contains($e->getMessage(),'049-base-updater-failure.sql');}
if(!$failed) throw new RuntimeException('Base updater did not stop on the intentionally failing migration.');
if(trim((string)file_get_contents(APP_ROOT.'/VERSION'))!=='1.63.13'
    ||trim((string)file_get_contents(APP_ROOT.'/index.php'))!=='index-before-failed-update'
    ||trim((string)file_get_contents(APP_ROOT.'/system-update.php'))!=='updater-before-failed-update'){
    throw new RuntimeException('Base updater replaced application files or VERSION after migration failure.');
}

/* Simulate a late copy failure with the legacy updater, then restore its pre-update file snapshot. */
file_put_contents(APP_ROOT.'/VERSION',"1.63.13\n");
file_put_contents(APP_ROOT.'/index.php',"index-before-copy-failure\n");
file_put_contents(APP_ROOT.'/system-update.php',"updater-before-copy-failure\n");
file_put_contents(APP_ROOT.'/permissions.php',"permissions-before-copy-failure\n");
file_put_contents(APP_ROOT.'/modules/hardware-inventory/Page.php',"page-before-copy-failure\n");
$lateTarget=APP_ROOT.'/tools/manage-hardware-inventory-agent.php';
if(is_file($lateTarget)) unlink($lateTarget);
if(!is_dir($lateTarget)&&!mkdir($lateTarget,0700,true)) throw new RuntimeException('Cannot prepare legacy updater copy-failure fixture.');
$copyFailed=false;
try { system_update_apply($upload,['id'=>1]); }
catch(RuntimeException $e) { $copyFailed=true; }
if(!$copyFailed) throw new RuntimeException('Legacy updater did not stop on the deliberate late file-copy failure.');
$latestBackupPath=end($GLOBALS['hwiBaseUpdaterBackupPaths']);
$latestSnapshot=$latestBackupPath.'/system-files-before-update.zip';
if(!is_file($latestSnapshot)) throw new RuntimeException('Legacy updater did not retain a file snapshot for manual recovery.');
$restoreZip=new ZipArchive();
if($restoreZip->open($latestSnapshot)!==true) throw new RuntimeException('Cannot open legacy updater recovery snapshot.');
try {
    if(!$restoreZip->extractTo(APP_ROOT)) throw new RuntimeException('Cannot restore legacy updater file snapshot.');
} finally { $restoreZip->close(); }
foreach ([
    'VERSION'=>'1.63.13',
    'index.php'=>'index-before-copy-failure',
    'system-update.php'=>'updater-before-copy-failure',
    'permissions.php'=>'permissions-before-copy-failure',
    'modules/hardware-inventory/Page.php'=>'page-before-copy-failure',
] as $relative=>$expected) {
    if(trim((string)file_get_contents(APP_ROOT.'/'.$relative))!==$expected) {
        throw new RuntimeException('Legacy updater recovery snapshot failed to restore '.$relative);
    }
}
if($GLOBALS['hwiBaseUpdaterBackups']<3) throw new RuntimeException('Legacy updater did not create a backup before the late copy failure.');

echo "Base-updater integration passed: the actual 1.63.13 updater installed the 1.63.14 ZIP, the 1.63.13 baseline (043-050) preserved without reapplication or duplication, and the new rollback-safe updater; a later migration failure left application files and VERSION untouched; a late file-copy failure was manually restored from the pre-update snapshot.\n";
