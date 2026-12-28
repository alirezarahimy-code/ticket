<?php
declare(strict_types=1);
if (!class_exists(mysqli::class)) throw new RuntimeException('The full-app smoke test requires the mysqli extension.');
$host = getenv('HWI_DB_HOST') ?: '127.0.0.1';
$dbPort = (int)(getenv('HWI_DB_PORT') ?: '3306');
$dbUser = getenv('HWI_DB_USER');
$dbPass = getenv('HWI_DB_PASSWORD');
if ($dbUser === false || $dbUser === '' || $dbPass === false) throw new RuntimeException('Provide explicit disposable MySQL credentials.');
$dbName = 'hwi_full_app_qc_' . bin2hex(random_bytes(5));
$root = dirname(__DIR__);
$configPath = $root . '/config.php';
if (file_exists($configPath) || is_link($configPath)) throw new RuntimeException('Refusing to touch installed config.php; run this fixture from a separate clean QC copy.');
$mysqli = new mysqli($host, $dbUser, $dbPass, '', $dbPort);
$mysqli->set_charset('utf8mb4');
$mysqli->query("CREATE DATABASE {$dbName} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$mysqli->select_db($dbName);
$userId = 0;
$agentId = 0;
$temp = sys_get_temp_dir() . '/hwi-full-app-' . bin2hex(random_bytes(8));
mkdir($temp, 0770, true);
$process = null;
try {
    $schemaSql = file_get_contents($root . '/schema.sql');
    if (!is_string($schemaSql) || $schemaSql === '') throw new RuntimeException('The full application schema.sql is missing or empty.');
    if (!$mysqli->multi_query($schemaSql)) throw new RuntimeException('Full schema import failed: ' . $mysqli->error);
    do {
        if ($result = $mysqli->store_result()) $result->free();
        if (!$mysqli->more_results()) break;
        if (!$mysqli->next_result()) throw new RuntimeException('Full schema import failed: ' . $mysqli->error);
    } while (true);
    $pdo = new PDO(
        "mysql:host={$host};port={$dbPort};dbname={$dbName};charset=utf8mb4",
        $dbUser,
        $dbPass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $pdo->prepare("INSERT INTO users(username,full_name,role,is_primary_admin,is_it_agent,is_active,auth_source) VALUES(?,?, 'primary_admin',1,1,1,'local')")
        ->execute(['hwi-full-app-qc', 'Hardware Inventory QC']);
    $userId = (int)$pdo->lastInsertId();
    $agentUuid = '44444444-5555-4666-8777-888888888888';
    $token = 'hwi-full-app-' . str_repeat('f', 48);
    $pdo->prepare('INSERT INTO hardware_inventory_agents(agent_uuid,token_hash,token_label,hostname,is_enabled,last_seen_at) VALUES(?,?,?,?,1,NOW())')
        ->execute([$agentUuid, hash('sha256',$token), 'Full application QC', 'HWI-FULL-APP-CI']);
    $agentId = (int)$pdo->lastInsertId();
    $payload = [
        'schema_version'=>1,
        'captured_at'=>gmdate('Y-m-d\TH:i:s\Z'),
        'computer'=>['hostname'=>'HWI-FULL-APP-CI','manufacturer'=>'QC Manufacturer','model'=>'QC Full App','current_user'=>'ORG\\qc-admin'],
        'operating_system'=>['Caption'=>'Windows 11','Version'=>'10.0'],
        'bios'=>['SerialNumber'=>'QC-FULL-001'],
        'directory'=>['status'=>'synchronized','organizational_unit'=>'OU=QC'],
        'processors'=>[['Name'=>'QC Full App CPU']],
        'memory_modules'=>[['Capacity'=>8589934592,'Manufacturer'=>'QC']],
        'physical_disks'=>[],
        'installed_software'=>[['name'=>'QC Full App','version'=>'1.0','publisher'=>'OpenAI Test','registry_key'=>'QC\\FullApp']],
    ];
    $payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $pdo->prepare('INSERT INTO hardware_inventory_snapshots(agent_id,captured_at,payload_sha256,payload_json) VALUES(?,?,?,?)')
        ->execute([$agentId,date('Y-m-d H:i:s'),hash('sha256',$payloadJson),$payloadJson]);
    $config = [
        'database'=>['host'=>$host,'port'=>$dbPort,'name'=>$dbName,'user'=>$dbUser,'password'=>$dbPass,'charset'=>'utf8mb4'],
        'app'=>['name'=>'Hardware Inventory QC','base_url'=>'http://127.0.0.1','timezone'=>'Asia/Tehran','key'=>str_repeat('q',64)],
        'security'=>['enforce_https'=>false,'hsts'=>'off','session_idle_days'=>30],
        'ldap'=>['enabled'=>false],
    ];
    file_put_contents($configPath, "<?php\nreturn " . var_export($config,true) . ";\n");
    $router = <<<'ROUTER'
<?php
declare(strict_types=1);
$root = (string)getenv('HWI_APP_ROOT');
$path = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
if ($path === '/__hwi_qc_seed') {
    require_once $root . '/session_bootstrap.php';
    app_session_start();
    $_SESSION['user_id'] = (int)getenv('HWI_QC_USER_ID');
    session_write_close();
    header('Content-Type: text/plain; charset=utf-8');
    echo 'seeded';
    return true;
}
return false;
ROUTER;
    file_put_contents($temp . '/router.php', $router);
    $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$listener) throw new RuntimeException("Cannot allocate full-app smoke port: {$errstr}");
    $socketName = stream_socket_get_name($listener,false);
    fclose($listener);
    $port = (int)substr(strrchr((string)$socketName,':'),1);
    $env = getenv();
    $env['HWI_APP_ROOT'] = $root;
    $env['HWI_QC_USER_ID'] = (string)$userId;
    $env['ITSM_CONFIG_PATH'] = $configPath;
    $logPath = $temp . '/server.log';
    $process = proc_open(
        [PHP_BINARY,'-S',"127.0.0.1:{$port}",'-t',$root,$temp . '/router.php'],
        [0=>['pipe','r'],1=>['file',$logPath,'a'],2=>['file',$logPath,'a']],
        $pipes,
        $root,
        $env
    );
    if (!is_resource($process)) throw new RuntimeException('Cannot start the real Ticket PHP application server.');
    fclose($pipes[0]);
    $deadline = microtime(true) + 20;
    $ready = false;
    do {
        $socket = @fsockopen('127.0.0.1',$port,$e,$m,0.25);
        if (is_resource($socket)) { fclose($socket); $ready=true; break; }
        usleep(100000);
    } while (microtime(true) < $deadline);
    if (!$ready) throw new RuntimeException('Full application PHP server did not start: ' . (is_file($logPath)?file_get_contents($logPath):''));
    $request = static function(string $path, string $cookie='') use ($port): array {
        $headers = $cookie !== '' ? ['Cookie: '.$cookie] : [];
        $context = stream_context_create(['http'=>['method'=>'GET','header'=>implode("\r\n",$headers),'ignore_errors'=>true,'follow_location'=>0,'timeout'=>30]]);
        $body = @file_get_contents("http://127.0.0.1:{$port}{$path}",false,$context);
        $status=0; $setCookie=''; $location='';
        foreach (($http_response_header??[]) as $line) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/',$line,$m)) $status=(int)$m[1];
            if (stripos($line,'Set-Cookie:')===0 && preg_match('/^Set-Cookie:\s*([^;]+)/i',$line,$m)) $setCookie=$m[1];
        }
        foreach (($http_response_header ?? []) as $line) {
            if (stripos($line, 'Location:') === 0) $location = trim(substr($line, 9));
        }
        return [$status,is_string($body)?$body:'',$setCookie,$location];
    };
    [$seedStatus,$seedBody,$cookie] = $request('/__hwi_qc_seed');
    if ($seedStatus!==200 || $seedBody!=='seeded' || $cookie==='') throw new RuntimeException('Could not establish authenticated QC session for the full application.');
    [$redirectStatus,,,$destination] = $request('/index.php?page=hardware-inventory&id=' . $agentId,$cookie);
    if ($redirectStatus !== 303 || $destination !== 'hardware-inventory.php?id=' . $agentId) throw new RuntimeException('Legacy bookmark did not redirect to the standalone module.');
    [$status,$html] = $request('/'.$destination,$cookie);
    if ($status!==200
        || !str_contains($html,'شناسنامه کامل دستگاه')
        || !str_contains($html,'HWI-FULL-APP-CI')
        || !str_contains($html,'QC Full App')
        || !str_contains($html,'تاریخچه برداشت‌های دستگاه')) {
        throw new RuntimeException('The standalone hardware-inventory route did not render expected data: HTTP '.$status.'. '.substr($html,0,2200).'. Server log: '.(is_file($logPath)?file_get_contents($logPath):''));
    }
    $q=$pdo->prepare("SELECT COUNT(*) FROM hardware_inventory_events WHERE agent_id=? AND event_type='device_profile_viewed'");
    $q->execute([$agentId]);
    if ((int)$q->fetchColumn()!==1) throw new RuntimeException('The real application route did not record the device-profile audit event.');
    echo "Full Ticket application smoke: real bootstrap.php + index.php route rendered the Hardware Inventory page with an authenticated primary-admin session and MariaDB schema; inventory content and audit event verified.\n";
} finally {
    if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    if (is_file($configPath)) unlink($configPath);
    if (is_dir($temp)) {
        $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temp,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
        foreach($it as $file){ if($file->isDir()) rmdir($file->getPathname()); else unlink($file->getPathname()); }
        rmdir($temp);
    }
    $mysqli->query("DROP DATABASE IF EXISTS {$dbName}");
    $mysqli->close();
}
