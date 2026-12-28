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
if (($metadata['version'] ?? null) !== '1.63.13' || version_compare((string) ($metadata['requires_version'] ?? '0'), '1.63.10', '>')) {
    fwrite(STDERR, "Historical 1.63.10 -> 1.63.13 fixture; for current ZIPs use tests/test_hwi_r5_apply.php.\n");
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
        throw new RuntimeException("The clean 1.63.10 schema snapshot is incomplete; missing base table {$baseTable}.");
    }
}
$db->exec("CREATE TABLE IF NOT EXISTS users (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, username VARCHAR(190) NOT NULL UNIQUE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$db->exec("CREATE TABLE IF NOT EXISTS role_permissions (role VARCHAR(40) NOT NULL, permission VARCHAR(80) NOT NULL, PRIMARY KEY(role,permission)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$db->exec("CREATE TABLE IF NOT EXISTS user_access_group_permissions (group_id INT UNSIGNED NOT NULL, permission_code VARCHAR(100) NOT NULL, assigned_by INT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(group_id,permission_code)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$db->exec("INSERT INTO user_access_groups(id,name) VALUES (1,'HWI base updater fixture') ON DUPLICATE KEY UPDATE name=VALUES(name)");
$db->exec("INSERT IGNORE INTO role_permissions(role,permission) VALUES ('agent','assets.view'),('agent','asset.edit'),('agent','asset.extract')");
$db->exec("INSERT IGNORE INTO user_access_group_permissions(group_id,permission_code) VALUES (1,'assets.view'),(1,'asset.edit'),(1,'asset.extract')");

$tempRoot = sys_get_temp_dir().'/hwi-base-updater-'.bin2hex(random_bytes(6));
if (!mkdir($tempRoot,0700,true)) throw new RuntimeException('Cannot create base updater fixture.');
file_put_contents($tempRoot.'/VERSION',"1.63.10\n");
file_put_contents($tempRoot.'/system-update.php',"base-updater-sentinel\n");
file_put_contents($tempRoot.'/index.php',"base-index-sentinel\n");
define('APP_ROOT',$tempRoot);
require $baseUpdaterPath;

$upload=['error'=>UPLOAD_ERR_OK,'name'=>'ticket-hardware-inventory-1.63.13-update.zip','size'=>filesize($zipPath),'tmp_name'=>$zipPath];
$result=system_update_apply($upload,['id'=>1]);
if (($result['from']??null)!=='1.63.10'||($result['version']??null)!=='1.63.13') throw new RuntimeException('The original 1.63.10 updater did not apply the 1.63.13 package.');
if (trim((string)file_get_contents(APP_ROOT.'/VERSION'))!=='1.63.13') throw new RuntimeException('Base updater did not write target VERSION.');
if (trim((string)file_get_contents(APP_ROOT.'/index.php'))==='base-index-sentinel') throw new RuntimeException('Base updater did not replace application files.');
$updaterText=(string)file_get_contents(APP_ROOT.'/system-update.php');
if (!str_contains($updaterText,'usort($entries')||!str_contains($updaterText,'is_link($target)')) throw new RuntimeException('The package did not replace the legacy updater with the rollback-safe updater.');
$applied=(int)$db->query("SELECT COUNT(*) FROM schema_updates WHERE migration LIKE '04%hardware-inventory%'")->fetchColumn();
if ($applied!==8) throw new RuntimeException('Expected exactly eight Hardware Inventory migrations (043-050) recorded, got '.$applied);
foreach (['hardware_inventory_agents','hardware_inventory_snapshots'] as $t) {
    $c=$db->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?'); $c->execute([$t]);
    if ((int)$c->fetchColumn()!==1) throw new RuntimeException('Table missing after update: '.$t);
}
if ($GLOBALS['hwiBaseUpdaterBackups']<1) throw new RuntimeException('Updater did not create a pre-update backup.');
echo "1.63.10 -> 1.63.13 update applied by the ORIGINAL 1.63.10 updater: files replaced with rollback-safe updater, 8 migrations recorded, tables present, backup taken.\n";
