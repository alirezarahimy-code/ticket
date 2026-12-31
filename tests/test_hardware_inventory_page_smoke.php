<?php
declare(strict_types=1);

function hwi_fixture_env(string $key): string
{
    $value = getenv($key);
    if ($value === false || ($key !== 'HWI_DB_PASSWORD' && $value === '')) {
        throw new RuntimeException('Set '.$key.' explicitly for the disposable HWI test database.');
    }
    if ($key === 'HWI_DB_NAME' && !preg_match('/^hwi_(?:test|updater_test)(?:_[a-zA-Z0-9]+)?$/D', $value)) {
        throw new RuntimeException('Only a disposable hwi_test or hwi_updater_test database is allowed.');
    }
    return $value;
}


/* Execute the real Hardware Inventory page handler over PHP's HTTP server and MariaDB. */
$host = getenv('HWI_DB_HOST') ?: '127.0.0.1';
$dbPort = getenv('HWI_DB_PORT') ?: '3306';
$name = hwi_fixture_env('HWI_DB_NAME');
$user = hwi_fixture_env('HWI_DB_USER');
$pass = hwi_fixture_env('HWI_DB_PASSWORD');
$root = dirname(__DIR__);
$pdo = new PDO(
    "mysql:host={$host};port={$dbPort};dbname={$name};charset=utf8mb4",
    $user,
    $pass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$fullNameColumn = $pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='users' AND column_name='full_name'");
if ((int)$fullNameColumn->fetchColumn() === 0) $pdo->exec('ALTER TABLE users ADD COLUMN full_name VARCHAR(190) NULL');

$agentUuid = '33333333-4444-4555-8666-777777777777';
$token = 'hwi-page-' . str_repeat('e', 48);
$pdo->prepare('INSERT INTO hardware_inventory_agents(agent_uuid,token_hash,token_label,hostname,is_enabled,last_seen_at) VALUES(?,?,?,?,1,NOW())')
    ->execute([$agentUuid, hash('sha256', $token), 'Page smoke test', 'HWI-PAGE-CI']);
$agentId = (int)$pdo->lastInsertId();
$payload = [
    'schema_version' => 1,
    'captured_at' => gmdate('Y-m-d\TH:i:s\Z'),
    'computer' => ['hostname'=>'HWI-PAGE-CI','manufacturer'=>'QC Manufacturer','model'=>'QC Model','current_user'=>'ORG\\qc-user'],
    'operating_system' => ['Caption'=>'Windows 11','Version'=>'10.0'],
    'bios' => ['SerialNumber'=>'QC-BIOS-001'],
    'directory' => ['status'=>'synchronized','organizational_unit'=>'OU=QC','applied_gpos'=>[]],
    'processors' => [['Name'=>'QC CPU']],
    'memory_modules' => [['Capacity'=>17179869184,'Manufacturer'=>'QC']],
    'physical_disks' => [],
    'installed_software' => [['name'=>'QC Test App','version'=>'1.0','publisher'=>'QC','registry_key'=>'QC\\App']],
];
$payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$pdo->prepare('INSERT INTO hardware_inventory_snapshots(agent_id,captured_at,payload_sha256,payload_json) VALUES(?,?,?,?)')
    ->execute([$agentId, date('Y-m-d H:i:s'), hash('sha256',$payloadJson), $payloadJson]);

$temp = sys_get_temp_dir() . '/hwi-page-' . bin2hex(random_bytes(8));
mkdir($temp, 0770, true);
$router = <<<'ROUTER'
<?php
declare(strict_types=1);

function hwi_fixture_env(string $key): string
{
    $value = getenv($key);
    if ($value === false || ($key !== 'HWI_DB_PASSWORD' && $value === '')) {
        throw new RuntimeException('Set '.$key.' explicitly for the disposable HWI test database.');
    }
    if ($key === 'HWI_DB_NAME' && !preg_match('/^hwi_(?:test|updater_test)(?:_[a-zA-Z0-9]+)?$/D', $value)) {
        throw new RuntimeException('Only a disposable hwi_test or hwi_updater_test database is allowed.');
    }
    return $value;
}

$GLOBALS['hwiPagePdo'] = new PDO(
    'mysql:host=' . getenv('HWI_DB_HOST') . ';port=' . getenv('HWI_DB_PORT') . ';dbname=' . getenv('HWI_DB_NAME') . ';charset=utf8mb4',
    getenv('HWI_DB_USER'),
    getenv('HWI_DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
$GLOBALS['hwiPageUser'] = ['id'=>1,'role'=>'support_manager','username'=>'hwi-page-ci'];
function db(): PDO { return $GLOBALS['hwiPagePdo']; }
function cfg(string $key, mixed $default = null): mixed { return $default; }
function setting(string $key, mixed $default = null): mixed { return $default; }
function ldap_cfg(string $key, mixed $default = null): mixed { return $default; }
function require_permission(string $permission): array { return $GLOBALS['hwiPageUser']; }
function user_can(array $user, string $permission): bool { return true; }
function is_global_ticket_role(string $role): bool { return false; }
function user_service_group(array $user): string { return 'it'; }
function security_log_access_denied(array $user, string $permission, string $page): void {}
function require_csrf(): void {}
function csrf_field(): string { return '<input type="hidden" name="_csrf" value="qc">'; }
function flash(string $type, string $message): void {}
function e(mixed $value): string { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function render_header(string $title, array $viewer): void { echo '<!doctype html><html lang="fa"><head><title>' . e($title) . '</title></head><body>'; }
function render_footer(): void { echo '</body></html>'; }
require rtrim((string)getenv('HWI_SOURCE_ROOT'), DIRECTORY_SEPARATOR) . '/modules/hardware-inventory/Page.php';
hardware_inventory_render_page();
ROUTER;
file_put_contents($temp . '/router.php', $router);

$listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (!$listener) throw new RuntimeException("Cannot allocate Page smoke-test port: {$errstr}");
$socketName = stream_socket_get_name($listener, false);
fclose($listener);
$port = (int)substr(strrchr((string)$socketName, ':'), 1);
$logPath = $temp . '/server.log';
$env = getenv();
$env['HWI_DB_HOST'] = $host;
$env['HWI_DB_PORT'] = (string)$dbPort;
$env['HWI_DB_NAME'] = $name;
$env['HWI_DB_USER'] = $user;
$env['HWI_DB_PASSWORD'] = $pass;
$env['HWI_SOURCE_ROOT'] = $root;
$process = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:{$port}", $temp . '/router.php'],
    [0 => ['pipe','r'], 1 => ['file',$logPath,'a'], 2 => ['file',$logPath,'a']],
    $pipes,
    $temp,
    $env
);
if (!is_resource($process)) throw new RuntimeException('Cannot start PHP server for Hardware Inventory page smoke test.');
fclose($pipes[0]);

try {
    $deadline = microtime(true) + 15;
    $serverReady = false;
    do {
        $socket = @fsockopen('127.0.0.1', $port, $e, $m, 0.25);
        if (is_resource($socket)) { fclose($socket); $serverReady = true; break; }
        usleep(100000);
    } while (microtime(true) < $deadline);
    if (!$serverReady) throw new RuntimeException('Hardware Inventory page server did not start: ' . (is_file($logPath) ? file_get_contents($logPath) : ''));

    $fetch = static function (string $query) use ($port): array {
        $context = stream_context_create(['http'=>['method'=>'GET','ignore_errors'=>true,'timeout'=>15]]);
        $body = @file_get_contents("http://127.0.0.1:{$port}/?{$query}", false, $context);
        $status = 0;
        foreach (($http_response_header ?? []) as $line) if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $line, $m)) { $status=(int)$m[1]; break; }
        return [$status, is_string($body) ? $body : ''];
    };

    [$listStatus,$listHtml] = $fetch('view=computers');
    if ($listStatus !== 200 || !str_contains($listHtml,'موجودی سخت‌افزار و نرم‌افزار') || !str_contains($listHtml,'HWI-PAGE-CI')) {
        throw new RuntimeException('Hardware Inventory list page did not render the seeded Agent: HTTP ' . $listStatus . '. ' . substr($listHtml,0,1200) . '. Server log: ' . (is_file($logPath) ? file_get_contents($logPath) : ''));
    }

    if (!str_contains($listHtml, 'OCS Inventory NG — جایگزین Collector قدیمی')
        || str_contains($listHtml, 'روش قدیمی / بازگشت')
        || str_contains($listHtml, 'hwi_collector_bootstrap')) {
        throw new RuntimeException('Normal computer workspace must expose OCS deployment and keep legacy Collector controls out of the primary UI.');
    }

    [$softwareStatus,$softwareHtml] = $fetch('view=software');
    if ($softwareStatus !== 200 || !str_contains($softwareHtml, 'QC Test App')) {
        throw new RuntimeException('Independent software inventory tab did not render the seeded installed application: HTTP ' . $softwareStatus . '. ' . substr($softwareHtml,0,1200) . '. Server log: ' . (is_file($logPath) ? file_get_contents($logPath) : ''));
    }

    [$dashboardStatus,$dashboardHtml] = $fetch('view=dashboard');
    if ($dashboardStatus !== 200 || !str_contains($dashboardHtml, 'داشبورد')) {
        throw new RuntimeException('Independent Hardware Inventory dashboard tab did not render: HTTP ' . $dashboardStatus . '. ' . substr($dashboardHtml,0,1000));
    }

    $tabChecks = [
        'handover' => 'فرم تحویل',
        'guide' => 'پاسخ کوتاه به پرسش‌های رایج',
        'reports' => 'گزارش',
        'audit' => 'تاریخچه',
        'settings' => 'اتصال OCS Inventory NG',
    ];
    foreach ($tabChecks as $tab => $expectedText) {
        [$tabStatus,$tabHtml] = $fetch('view=' . $tab);
        if ($tabStatus !== 200 || !str_contains($tabHtml, $expectedText)) {
            throw new RuntimeException('Independent Hardware Inventory tab ' . $tab . ' did not render expected content: HTTP ' . $tabStatus . '. ' . substr($tabHtml,0,1000));
        }
    }

    [$detailStatus,$detailHtml] = $fetch('id=' . $agentId);
    if ($detailStatus !== 200
        || !str_contains($detailHtml,'شناسنامه کامل دستگاه')
        || !str_contains($detailHtml,'QC Manufacturer')
        || !str_contains($detailHtml,'QC Test App')
        || !str_contains($detailHtml,'تاریخچه برداشت‌های دستگاه')
        || !str_contains($detailHtml,'رخدادهای ممیزی ماژول')) {
        throw new RuntimeException('Hardware Inventory detail page failed to render profile/history/audit sections: HTTP ' . $detailStatus . '. ' . substr($detailHtml,0,1600) . '. Server log: ' . (is_file($logPath) ? file_get_contents($logPath) : ''));
    }

    $q = $pdo->prepare("SELECT COUNT(*) FROM hardware_inventory_events WHERE agent_id=? AND event_type='device_profile_viewed'");
    $q->execute([$agentId]);
    if ((int)$q->fetchColumn() !== 1) throw new RuntimeException('Opening the detail page did not write the expected audit event.');

    echo "Hardware Inventory PHP page smoke: list and detail routes rendered from MariaDB; all eight tabs, software inventory, profile, snapshot history and audit sections verified.\n";
} finally {
    proc_terminate($process);
    proc_close($process);
    $pdo->prepare('DELETE FROM hardware_inventory_agents WHERE id=?')->execute([$agentId]);
    if (is_dir($temp)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            if ($file->isDir()) rmdir($file->getPathname());
            else unlink($file->getPathname());
        }
        rmdir($temp);
    }
}
