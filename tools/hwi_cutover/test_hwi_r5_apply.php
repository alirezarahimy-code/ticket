<?php
declare(strict_types=1);
// Applies the official updater to an isolated filesystem and a SQLite registry.
// The MySQL runner and backup service are fixtures; no production SQL is executed.
$zip = $argv[1] ?? '';
if (!is_file($zip)) throw new RuntimeException('Pass the R5 updater ZIP.');
$root = sys_get_temp_dir().'/hwi-r5-apply-'.bin2hex(random_bytes(8));
if (!mkdir($root,0700)) throw new RuntimeException('Cannot create fixture.');
define('APP_ROOT',$root);
require dirname(__DIR__).'/system-update.php';
final class HwiMigrationRegistry extends PDO
{
    public function exec(string $statement): int|false
    {
        if (str_starts_with($statement, 'CREATE TABLE IF NOT EXISTS schema_updates')) {
            $statement = 'CREATE TABLE IF NOT EXISTS schema_updates (version TEXT, migration TEXT, UNIQUE(version,migration))';
        }
        return parent::exec($statement);
    }
}
$GLOBALS['fixtureRegistry'] = new HwiMigrationRegistry('sqlite::memory:');
$GLOBALS['fixtureRuns'] = [];
$GLOBALS['fixtureBackups'] = 0;
function db(): PDO { return $GLOBALS['fixtureRegistry']; }
function cfg(string $key, mixed $default = null): mixed { return $default; }
function backup_mysql_binary(string $name): ?string { return 'fixture-only'; }
function create_backup_bundle(): array
{
    $GLOBALS['fixtureBackups']++;
    return ['name'=>'fixture-backup','path'=>''];
}
function backup_run_process(string $binary, array $args, string $sqlFile): void
{
    if ($binary !== 'fixture-only' || !is_file($sqlFile) || filesize($sqlFile) === 0) throw new RuntimeException('Invalid migration fixture.');
    $GLOBALS['fixtureRuns'][] = basename($sqlFile);
}
function save_audit_required(mixed ...$unused): void {}
function hwi_apply_check(bool $condition, string $what): void
{
    if (!$condition) throw new RuntimeException($what);
    echo "OK $what\n";
}
try {
    file_put_contents($root.'/VERSION', "1.63.12\n");
    file_put_contents($root.'/config.php', 'fixture config must survive');
    $request = ['name'=>'R5.zip','size'=>filesize($zip),'tmp_name'=>$zip,'error'=>UPLOAD_ERR_OK];
    $m = system_update_read_package($zip);
    hwi_apply_check(count($m['migrations']) === 9 && end($m['migrations']) === '052-hardware-inventory-switches.sql','exactly nine HWI migrations and 052 last');
    $result = system_update_apply($request, ['id'=>1]);
    hwi_apply_check($result['migrations'] === $m['migrations'] && $GLOBALS['fixtureRuns'] === $m['migrations'], 'upgrade dispatches all nine migrations in order');
    hwi_apply_check(trim(file_get_contents($root.'/VERSION')) === '1.63.13', 'upgrade writes VERSION');
    hwi_apply_check(file_get_contents($root.'/config.php') === 'fixture config must survive', 'config preserved');
    foreach ($m['migrations'] as $migration) {
        hwi_apply_check(hash_file('sha256',$root.'/migrations/'.$migration) === $m['manifest']['sha256']['migrations/'.$migration], 'installed recovery copy '.$migration);
    }
    $result = system_update_apply($request, ['id'=>1]);
    hwi_apply_check($result['mode'] === 'reinstall' && $result['migrations'] === [] && count($GLOBALS['fixtureRuns']) === 9, 'same-version reinstall does not rerun recorded migrations');
    hwi_apply_check($GLOBALS['fixtureBackups'] === 2, 'backup hook called for upgrade and reinstall');
    // A previously installed module with 043–050 recorded, but no 052, needs only 052.
    $GLOBALS['fixtureRegistry'] = new HwiMigrationRegistry('sqlite::memory:');
    system_update_ensure_table();
    $mark = db()->prepare('INSERT INTO schema_updates (version,migration) VALUES (?,?)');
    foreach (array_slice($m['migrations'], 0, 8) as $migration) $mark->execute(['1.63.13', $migration]);
    $GLOBALS['fixtureRuns'] = [];
    $result = system_update_apply($request, ['id'=>1]);
    hwi_apply_check($result['migrations'] === ['052-hardware-inventory-switches.sql'] && $GLOBALS['fixtureRuns'] === $result['migrations'], 'recorded 043–050 leaves only 052 to run');
    echo "PASS: full updater file apply with a simulated MySQL runner.\n";
} finally {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        if ($file->isDir()) rmdir($file->getPathname()); else unlink($file->getPathname());
    }
    rmdir($root);
}
