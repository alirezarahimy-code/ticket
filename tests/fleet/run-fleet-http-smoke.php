<?php
declare(strict_types=1);

/**
 * End-to-End Live HTTP Smoke Test for Fleet UI, Map UI, Map API, CSV exports,
 * CSP compliance, and docker/fleet/config.docker.php parity (PHP 8.2+ / MariaDB 10.11+).
 *
 * Refuses to run if config.php already exists in repository root (never modifies a live install).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

date_default_timezone_set('UTC');

$root = dirname(__DIR__, 2);
$configPath = $root . '/config.php';
if (file_exists($configPath)) {
    fwrite(STDERR, "Refusing to run HTTP smoke test: {$configPath} already exists.\n");
    exit(2);
}

$dbHost = getenv('DB_HOST') ?: '127.0.0.1';
$dbPort = (int) (getenv('DB_PORT') ?: 3306);
$dbUser = getenv('DB_USER') ?: 'root';
$dbPass = getenv('DB_PASS');
if ($dbPass === false) {
    $dbPass = 'ci-ephemeral-root-password';
}
$testDb = getenv('FLEET_HTTP_TEST_DB') ?: 'fleet_http_smoke_ci';
if (!preg_match('/^[a-zA-Z0-9_]+$/', $testDb)) {
    fwrite(STDERR, "Invalid FLEET_HTTP_TEST_DB.\n");
    exit(2);
}

function ci_err(string $msg): void
{
    if (getenv('GITHUB_ACTIONS') === 'true') {
        $enc = str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], $msg);
        echo '::error title=fleet-http-smoke::' . substr($enc, 0, 900) . "\n";
    }
}

$passed = 0;
$failed = 0;
function ok(string $label, bool $cond, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "PASS  {$label}\n";
    } else {
        $failed++;
        $m = "FAIL  {$label}" . ($detail !== '' ? " — {$detail}" : '');
        fwrite(STDERR, $m . "\n");
        ci_err($m);
    }
}

function exec_sql_file(PDO $pdo, string $path): void
{
    $sql = file_get_contents($path);
    if ($sql === false) throw new RuntimeException("Cannot read {$path}");
    $buf = '';
    $inStr = false;
    $inLine = false;
    $inBlock = false;
    $len = strlen($sql);
    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        $nx = $i + 1 < $len ? $sql[$i + 1] : '';
        if ($inLine) { if ($ch === "\n") { $inLine = false; $buf .= $ch; } continue; }
        if ($inBlock) { if ($ch === '*' && $nx === '/') { $inBlock = false; $i++; } continue; }
        if ($inStr) {
            if ($ch === '\\' && $nx !== '') { $buf .= $ch . $nx; $i++; continue; }
            if ($ch === "'") { if ($nx === "'") { $buf .= "''"; $i++; continue; } $inStr = false; }
            $buf .= $ch;
            continue;
        }
        if ($ch === '-' && $nx === '-' && ($i + 2 >= $len || ctype_space($sql[$i + 2]))) { $inLine = true; $i++; continue; }
        if ($ch === '/' && $nx === '*' && ($i + 2 >= $len || $sql[$i + 2] !== '!')) { $inBlock = true; $i++; continue; }
        if ($ch === "'") { $inStr = true; $buf .= $ch; continue; }
        if ($ch === ';') {
            $t = trim($buf);
            if ($t !== '' && !preg_match('/^SOURCE\s+/i', $t)) $pdo->exec($t);
            $buf = '';
            continue;
        }
        $buf .= $ch;
    }
    $t = trim($buf);
    if ($t !== '' && !preg_match('/^SOURCE\s+/i', $t)) $pdo->exec($t);
}

function http_req(string $url, string $method = 'GET', ?string $cookieFile = null, array|string|null $body = null, array $headers = [], bool $follow = false): array
{
    $ch = curl_init($url);
    $respHeaders = [];
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return strlen($line);
        },
    ];
    if ($method === 'POST') {
        $opts[CURLOPT_POST] = true;
    } elseif ($method === 'GET') {
        $opts[CURLOPT_HTTPGET] = true;
    } else {
        $opts[CURLOPT_CUSTOMREQUEST] = $method;
    }
    curl_setopt_array($ch, $opts);
    if ($cookieFile !== null) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieFile);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
    }
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : $body);
    }
    if ($headers !== []) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    }
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return ['status' => $status, 'headers' => $respHeaders, 'body' => is_string($raw) ? $raw : '', 'error' => $err];
}

function extract_csrf(string $html): string
{
    if (preg_match('/name=["\'](?:csrf|csrf_token)["\']\s+value=["\']([^"\']+)["\']/i', $html, $m)) return $m[1];
    if (preg_match('/value=["\']([^"\']+)["\']\s+name=["\'](?:csrf|csrf_token)["\']/i', $html, $m)) return $m[1];
    return '';
}

function assert_clean_html(string $label, array $res): void
{
    $body = $res['body'];
    $hasPhpErr = preg_match('/(?:Fatal error|Parse error|Uncaught [A-Za-z0-9_\\\\]+|<b>(?:Warning|Notice|Deprecated)<\/b>)/i', $body) === 1;
    $hasInlineOnchange = preg_match('/\bonchange\s*=/i', $body) === 1;
    $hasUnnoncedInlineScript = preg_match('/<script(?![^>]*\bsrc=)(?![^>]*\bnonce=)[^>]*>/i', $body) === 1;
    $detail = "status={$res['status']}";
    if ($hasPhpErr) {
        preg_match('/.{0,120}(?:Fatal error|Parse error|Uncaught|Warning|Notice|Deprecated).{0,220}/i', strip_tags($body), $em);
        $detail .= ' phpErr=' . trim((string) ($em[0] ?? 'yes'));
    }
    if ($hasInlineOnchange) $detail .= ' inline-onchange=FOUND';
    if ($hasUnnoncedInlineScript) $detail .= ' unnonced-inline-script=FOUND';
    ok($label, $res['status'] === 200 && !$hasPhpErr && !$hasInlineOnchange && !$hasUnnoncedInlineScript && strlen($body) > 400, $detail);
}

function login_as(string $baseUrl, string $cookieFile, string $username, string $password): string
{
    $page = http_req($baseUrl . '/index.php?page=login', 'GET', $cookieFile);
    $csrf = extract_csrf($page['body']);
    if ($csrf === '') {
        throw new RuntimeException("Could not find csrf_token on login page for {$username} (status={$page['status']})");
    }
    $res = http_req($baseUrl . '/index.php?page=login', 'POST', $cookieFile, [
        'csrf' => $csrf,
        'action' => 'login',
        'username' => $username,
        'password' => $password,
    ], [], false);
    $loc = (string) ($res['headers']['location'] ?? '');
    if ($res['status'] !== 302 || $loc === '' || str_contains($loc, 'page=login')) {
        throw new RuntimeException("Login failed for {$username} (status={$res['status']} loc={$loc} err={$res['error']})");
    }
    $after = http_req($baseUrl . '/index.php', 'GET', $cookieFile, null, [], true);
    if ($after['status'] !== 200 || str_contains($after['body'], 'name="action" value="login"')) {
        throw new RuntimeException("Post-login session check failed for {$username} (status={$after['status']})");
    }
    return extract_csrf($after['body']);
}

$rootPdo = new PDO("mysql:host={$dbHost};port={$dbPort};charset=utf8mb4", $dbUser, $dbPass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$rootPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
$rootPdo->exec("CREATE DATABASE `{$testDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

// Pick a free ephemeral localhost TCP port.
$sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (!$sock) {
    fwrite(STDERR, "Failed to allocate port: {$errstr}\n");
    exit(1);
}
$addr = stream_socket_get_name($sock, false);
fclose($sock);
$port = (int) explode(':', (string) $addr)[1];
$baseUrl = "http://127.0.0.1:{$port}";

$createdConfig = false;
$serverProc = null;
$serverLog = sys_get_temp_dir() . '/fleet-http-smoke-' . $port . '.log';
$cookieAdmin = sys_get_temp_dir() . '/fleet-ck-admin-' . $port . '.txt';
$cookieDriver = sys_get_temp_dir() . '/fleet-ck-driver-' . $port . '.txt';

try {
    // Load install-empty-db.sql
    $pdo = new PDO("mysql:host={$dbHost};port={$dbPort};dbname={$testDb};charset=utf8mb4", $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET SESSION time_zone = '+00:00'");
    exec_sql_file($pdo, $root . '/install-empty-db.sql');

    // Mount docker/fleet/config.docker.php verbatim as temporary config.php (proving Docker config works!).
    copy($root . '/docker/fleet/config.docker.php', $configPath);
    $createdConfig = true;

    // Seed org unit, users & representative Fleet entities across all pages.
    $pdo->exec("INSERT INTO org_units (name, is_active) VALUES ('واحد فناوری اطلاعات', 1)");
    $orgId = (int) $pdo->query('SELECT id FROM org_units ORDER BY id ASC LIMIT 1')->fetchColumn();
    $hash = password_hash('FleetPass#1234', PASSWORD_DEFAULT);
    $uStmt = $pdo->prepare("INSERT INTO users (username, password_hash, full_name, role, org_unit_id, is_active, auth_source) VALUES (?, ?, ?, ?, ?, 1, 'local')");
    $uStmt->execute(['fleet_mgr', $hash, 'مدیر پشتیبانی ناوگان', 'support_manager', $orgId]);
    $mgrId = (int) $pdo->lastInsertId();
    $uStmt->execute(['fleet_drv', $hash, 'راننده نمونه', 'user', $orgId]);
    $drvUserId = (int) $pdo->lastInsertId();
    $uStmt->execute(['fleet_exec', $hash, 'مدیر ارشد نمونه', 'manager', $orgId]);
    $execUserId = (int) $pdo->lastInsertId();

    $hqGeo = '11111111-1111-4111-8111-111111111111';
    $siteGeo = '22222222-2222-4222-8222-222222222222';
    $homeGeo = '33333333-3333-4333-8333-333333333333';

    $pdo->prepare("INSERT INTO fleet_vehicles (vehicle_code, plate_number, plate_number_key, vehicle_type, make, model, model_year, seat_capacity, operational_capacity, status, is_active, created_by) VALUES ('VEH-101','12ب345-11','12ب34511','سواری','ایران‌خودرو','دنا پلاس',1404,4,3,'active',1,?)")->execute([$mgrId]);
    $vehId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO fleet_drivers (user_id, default_vehicle_id, is_active, created_by) VALUES (?, ?, 1, ?)")->execute([$drvUserId, $vehId, $mgrId]);
    $drvId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO fleet_driver_presence (driver_id, work_date, status, reported_at, reported_by, note) VALUES (?, CURRENT_DATE(), 'present', NOW(), ?, 'حاضر')")->execute([$drvId, $mgrId]);
    $pdo->prepare("INSERT INTO fleet_destinations (destination_code, title, destination_type, geo_ref, address_snapshot, is_restricted, is_active, created_by) VALUES ('HQ','ساختمان مرکزی','office',?,'تهران، ولیعصر',0,1,?), ('SITE-R','سایت محدود کرج','restricted',?,'کرج',1,1,?)")->execute([$hqGeo, $mgrId, $siteGeo, $mgrId]);
    $siteDestId = (int) $pdo->query("SELECT id FROM fleet_destinations WHERE destination_code='SITE-R'")->fetchColumn();
    $pdo->prepare("INSERT INTO fleet_destination_exceptions (driver_id, destination_id, valid_from, valid_until, reason, approved_by, created_by) VALUES (?, ?, NOW(), DATE_ADD(NOW(), INTERVAL 1 DAY), 'استثنای آزمایشی', ?, ?)")->execute([$drvId, $siteDestId, $mgrId, $mgrId]);

    // Seed an executive service (evening) with office stop + member for POST fallback test
    $svcStartTs = time() + 300;
    $svcDate = date('Y-m-d', $svcStartTs);
    $svcEndTs = min(strtotime($svcDate . ' 23:59:59'), $svcStartTs + 1800);
    if ($svcEndTs <= $svcStartTs) {
        $svcStartTs = strtotime($svcDate . ' +1 day 00:05:00');
        $svcDate = date('Y-m-d', $svcStartTs);
        $svcEndTs = $svcStartTs + 1800;
    }
    $pdo->prepare("INSERT INTO fleet_executive_services (service_code, title, service_period, target_time, window_before_minutes, window_after_minutes, is_active, created_by) VALUES ('EV-TEST','سرویس عصر تست','evening',?,60,60,1,?)")->execute([date('H:i:00', $svcStartTs), $mgrId]);
    $svcId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO fleet_executive_service_members (service_id, user_id, member_name_snapshot, home_geo_ref, valid_from, pickup_sequence, is_active, created_by) VALUES (?, ?, 'مدیر ارشد نمونه', ?, DATE_SUB(CURRENT_DATE(), INTERVAL 1 DAY), 1, 1, ?)")->execute([$svcId, $execUserId, $homeGeo, $mgrId]);
    $memId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO fleet_executive_service_stops (service_id, sequence_no, member_id, stop_type, geo_ref, is_active) VALUES (?, 1, NULL, 'pickup', ?, 1), (?, 2, ?, 'dropoff', ?, 1)")->execute([$svcId, $hqGeo, $svcId, $memId, $homeGeo]);

    // Seed a request & stops & passenger
    $pdo->prepare("INSERT INTO fleet_requests (request_no, requester_user_id, requester_name_snapshot, org_unit_id, org_unit_name_snapshot, priority_snapshot, urgency, status, passenger_count, required_at, return_required, purpose) VALUES ('FL-SMOKE-1', ?, 'مدیر پشتیبانی ناوگان', ?, 'واحد فناوری اطلاعات', 100, 'normal', 'submitted', 1, DATE_ADD(NOW(), INTERVAL 2 HOUR), 0, 'سفر تست HTTP')")->execute([$mgrId, $orgId]);
    $reqId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO fleet_request_stops (request_id, sequence_no, stop_type, geo_ref, notes) VALUES (?, 1, 'pickup', ?, 'ساختمان مرکزی'), (?, 2, 'dropoff', ?, 'سایت محدود کرج')")->execute([$reqId, $hqGeo, $reqId, $siteGeo]);
    $s1 = (int) $pdo->query("SELECT id FROM fleet_request_stops WHERE request_id={$reqId} AND sequence_no=1")->fetchColumn();
    $s2 = (int) $pdo->query("SELECT id FROM fleet_request_stops WHERE request_id={$reqId} AND sequence_no=2")->fetchColumn();
    $pdo->prepare("INSERT INTO fleet_request_passengers (request_id, full_name_snapshot, pickup_stop_id, dropoff_stop_id) VALUES (?, 'مسافر نمونه', ?, ?)")->execute([$reqId, $s1, $s2]);

    // Launch PHP built-in web server using docker/fleet/config.docker.php env vars!
    $env = array_merge($_ENV, [
        'DB_HOST' => $dbHost,
        'DB_PORT' => (string) $dbPort,
        'DB_NAME' => $testDb,
        'DB_USER' => $dbUser,
        'DB_PASS' => $dbPass,
        'APP_TIMEZONE' => 'UTC',
        'FLEET_GEO_ENABLED' => 'false',
        'FLEET_GEO_STRICT_ROUTING' => 'false',
        'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
    ]);
    $cmd = sprintf('%s -d display_errors=1 -d error_reporting=E_ALL -S 127.0.0.1:%d -t %s', escapeshellarg(PHP_BINARY), $port, escapeshellarg($root));
    $serverProc = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $serverLog, 'w'], 2 => ['file', $serverLog, 'a']], $pipes, $root, $env);
    if (!is_resource($serverProc)) {
        throw new RuntimeException('Failed to start php -S server');
    }

    // Wait for TCP port ready
    $ready = false;
    for ($w = 0; $w < 50; $w++) {
        $probe = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2);
        if ($probe) { fclose($probe); $ready = true; break; }
        usleep(100000);
    }
    ok('php -S started with docker/fleet/config.docker.php', $ready);
    if (!$ready) throw new RuntimeException('Server did not open port');

    // 1. Unauthenticated guards
    $unauthApi = http_req($baseUrl . '/fleet-map-api.php?action=destinations');
    $unauthJson = json_decode($unauthApi['body'], true);
    ok('Unauthenticated fleet-map-api returns 401 JSON (not 302)', $unauthApi['status'] === 401 && is_array($unauthJson) && !empty($unauthJson['error']), "status={$unauthApi['status']} body=" . substr($unauthApi['body'], 0, 120));

    $unauthPage = http_req($baseUrl . '/fleet.php');
    ok('Unauthenticated fleet.php redirects (302) to login', $unauthPage['status'] === 302, "status={$unauthPage['status']}");

    // 2. Log in as support_manager (verifies default fleet.* permissions incl. fleet.destination.exception!)
    login_as($baseUrl, $cookieAdmin, 'fleet_mgr', 'FleetPass#1234');
    ok('Logged in as support_manager', true);

    // 3. Render ALL 14 manager-accessible fleet.php sub-pages (+ my-missions checked as 403 for non-driver, 200 for active driver below!)
    $pages = [
        'dashboard',
        'new-request',
        'requests',
        'drivers',
        'vehicles',
        'dispatch',
        'candidates',
        'missions',
        'destinations',
        'executive-services',
        'reports',
        'audit',
        'settings',
    ];
    foreach ($pages as $pg) {
        $res = http_req($baseUrl . '/fleet.php?page=' . rawurlencode($pg), 'GET', $cookieAdmin);
        assert_clean_html("GET fleet.php?page={$pg}", $res);
    }
    $mgrMyMissions = http_req($baseUrl . '/fleet.php?page=my-missions', 'GET', $cookieAdmin);
    ok('Non-driver support_manager receives 403 on fleet.php?page=my-missions', $mgrMyMissions['status'] === 403, "status={$mgrMyMissions['status']}");
    $detailRes = http_req($baseUrl . "/fleet.php?page=request-detail&id={$reqId}", 'GET', $cookieAdmin);
    assert_clean_html('GET fleet.php?page=request-detail', $detailRes);
    $detailNorm = strtr($detailRes['body'], ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9']);
    ok(
        'request-detail shows Jalali year (14xx) & request_no',
        str_contains($detailNorm, 'FL-SMOKE-1') && preg_match('/14[0-9]{2}\/[01][0-9]\/[0-3][0-9]/', $detailNorm) === 1,
        'hasReq=' . (str_contains($detailNorm, 'FL-SMOKE-1') ? '1' : '0') . ' hasJalali=' . (preg_match('/14[0-9]{2}\/[01][0-9]\/[0-3][0-9]/', $detailNorm) === 1 ? '1' : '0')
    );

    $prefillRes = http_req($baseUrl . "/fleet.php?page=new-request&origin_geo={$hqGeo}&dest_geo={$siteGeo}", 'GET', $cookieAdmin);
    assert_clean_html('GET fleet.php?page=new-request with map pre-fill', $prefillRes);
    ok('support_manager sees fleet.destination.exception form', str_contains(http_req($baseUrl . '/fleet.php?page=destinations', 'GET', $cookieAdmin)['body'], 'grant_destination_exception'));
    ok('CSP-safe external assets/fleet.js is linked', str_contains($detailRes['body'], 'assets/fleet.js?v='));

    // 3b. Standalone topbar chrome integrity (food menu restored + logout/search point to index.php + grouped sidebar)
    ok(
        'Food management menu link is visible on standalone fleet.php for authorized user',
        str_contains($detailRes['body'], 'index.php?page=food-ticket') && str_contains($detailRes['body'], 'سامانه مدیریت غذا')
    );
    ok(
        'Standalone fleet.php header logout & global search forms target index.php',
        str_contains($detailRes['body'], 'action="index.php" class="logout-form"') && str_contains($detailRes['body'], 'class="global-search header-search" method="get" action="index.php"')
    );
    ok('Grouped RTL sidebar renders on fleet.php', str_contains($detailRes['body'], 'class="fleet-sidebar'));
    $settingsHtml = http_req($baseUrl . '/fleet.php?page=settings', 'GET', $cookieAdmin)['body'];
    ok(
        'Settings page renders one-click offline map installer panel for storage/fleet-offline',
        str_contains($settingsHtml, 'install_offline_map_bundle') && str_contains($settingsHtml, 'storage/fleet-offline')
    );

    // 3c. Manual free-text trip request via real HTTP POST (empty geo_refs + manual waypoint)
    $newReqBody = http_req($baseUrl . '/fleet.php?page=new-request', 'GET', $cookieAdmin)['body'];
    $csrfManual = extract_csrf($newReqBody);
    $manualPost = http_req($baseUrl . '/fleet.php?page=new-request', 'POST', $cookieAdmin, [
        'csrf' => $csrfManual,
        'action' => 'create_request',
        'origin_geo_ref' => '',
        'origin' => 'خیابان آزادی، ساختمان مرکزی',
        'destination_geo_ref' => '',
        'destination' => 'اداره کل فناوری اطلاعات',
        'required_at' => '1405/10/10 09:30',
        'purpose' => 'تست ثبت درخواست با نشانی دستی از مرورگر',
        'outbound_waypoints' => [''],
        'outbound_waypoint_texts' => ['میدان ولیعصر'],
    ]);
    $manualSavedCount = (int) $pdo->query("SELECT COUNT(*) FROM fleet_request_stops WHERE geo_ref IS NULL AND notes = 'اداره کل فناوری اطلاعات'")->fetchColumn();
    $manualWpSaved = (int) $pdo->query("SELECT COUNT(*) FROM fleet_request_stops WHERE geo_ref IS NULL AND stop_type = 'waypoint' AND notes = 'میدان ولیعصر'")->fetchColumn();
    ok('HTTP POST creates manual free-text trip request + waypoint with NULL geo_ref', $manualPost['status'] === 302 && $manualSavedCount === 1 && $manualWpSaved === 1, "status={$manualPost['status']} saved={$manualSavedCount} wp={$manualWpSaved}");

    // 4. Test real POST without vehicle_id (proving server-side default_vehicle_id fallback works without JS!)
    $execPage = http_req($baseUrl . '/fleet.php?page=executive-services', 'GET', $cookieAdmin);
    $csrf = extract_csrf($execPage['body']);
    $postExec = http_req($baseUrl . '/fleet.php?page=executive-services', 'POST', $cookieAdmin, [
        'csrf' => $csrf,
        'action' => 'create_executive_run',
        'service_id' => $svcId,
        'service_date' => $svcDate,
        'run_no' => 1,
        'driver_id' => $drvId,
        'vehicle_id' => '', // intentionally omitted!
        'planned_start' => date('Y-m-d\TH:i', $svcStartTs),
        'planned_end' => date('Y-m-d\TH:i', $svcEndTs),
    ], [], false);
    $createdRuns = (int) $pdo->query("SELECT COUNT(*) FROM fleet_executive_service_runs WHERE service_id={$svcId} AND vehicle_id={$vehId}")->fetchColumn();
    ok('POST create_executive_run auto-resolves default_vehicle_id server-side', $postExec['status'] === 302 && $createdRuns === 1, "status={$postExec['status']} runs={$createdRuns}");

    // 5. All 4 CSV exports (UTF-8 BOM + text/csv + 200)
    $from = date('Y-m-d', time() - 86400);
    $to = date('Y-m-d', time() + 86400);
    foreach (['requests', 'drivers', 'vehicles'] as $exp) {
        $csv = http_req($baseUrl . "/fleet.php?page=reports&from={$from}&to={$to}&export={$exp}", 'GET', $cookieAdmin);
        $isCsv = str_contains($csv['headers']['content-type'] ?? '', 'text/csv');
        $hasBom = str_starts_with($csv['body'], "\xEF\xBB\xBF");
        ok("CSV export reports ({$exp})", $csv['status'] === 200 && $isCsv && $hasBom, "status={$csv['status']} ct=" . ($csv['headers']['content-type'] ?? ''));
    }
    $auditCsv = http_req($baseUrl . '/fleet.php?page=audit&export=audit_csv', 'GET', $cookieAdmin);
    ok('CSV export audit_csv', $auditCsv['status'] === 200 && str_contains($auditCsv['headers']['content-type'] ?? '', 'text/csv') && str_starts_with($auditCsv['body'], "\xEF\xBB\xBF"));

    // 6. fleet-map.php (standard + ?mode=pick-home) & fleet-map-api.php
    $mapRes = http_req($baseUrl . '/fleet-map.php', 'GET', $cookieAdmin);
    assert_clean_html('GET fleet-map.php', $mapRes);
    $mapPickRes = http_req($baseUrl . '/fleet-map.php?mode=pick-home', 'GET', $cookieAdmin);
    assert_clean_html('GET fleet-map.php?mode=pick-home', $mapPickRes);
    ok('fleet-map.php?mode=pick-home shows confidential home pin card', str_contains($mapPickRes['body'], 'fleetMapSaveHomePin'));

    // Also smoke-test mission-detail voucher view, search filters, Jalali reports filter & pick-home prefill
    $pdo->prepare("INSERT INTO fleet_missions (mission_no, status, planned_start, planned_end, created_by) VALUES ('MS-SMOKE-1', 'planning', DATE_ADD(NOW(), INTERVAL 2 HOUR), DATE_ADD(NOW(), INTERVAL 3 HOUR), ?)")->execute([$mgrId]);
    $smokeMissId = (int) $pdo->lastInsertId();
    $mDetailRes = http_req($baseUrl . "/fleet.php?page=mission-detail&id={$smokeMissId}", 'GET', $cookieAdmin);
    assert_clean_html('GET fleet.php?page=mission-detail', $mDetailRes);
    $mDetailNorm = strtr($mDetailRes['body'], ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9']);
    ok('mission-detail renders trip voucher & print button', str_contains($mDetailNorm, 'MS-SMOKE-1') && str_contains($mDetailRes['body'], 'data-print-btn="1"'));
    assert_clean_html('GET fleet.php?page=requests with search q', http_req($baseUrl . '/fleet.php?page=requests&q=FL-SMOKE', 'GET', $cookieAdmin));
    assert_clean_html('GET fleet.php?page=missions with search q', http_req($baseUrl . '/fleet.php?page=missions&q=MS-SMOKE', 'GET', $cookieAdmin));
    assert_clean_html('GET fleet.php?page=reports with Jalali from/to', http_req($baseUrl . '/fleet.php?page=reports&from=1405%2F09%2F01&to=1405%2F09%2F29', 'GET', $cookieAdmin));
    $execPrefill = http_req($baseUrl . "/fleet.php?page=executive-services&home_geo={$homeGeo}", 'GET', $cookieAdmin);
    assert_clean_html('GET fleet.php?page=executive-services with home_geo prefill', $execPrefill);
    $execPrefillNorm = strtolower(strtr($execPrefill['body'], ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9']));
    ok('executive-services prefills home_geo & uses Jalali picker (zero datetime-local)', str_contains($execPrefillNorm, $homeGeo) && !str_contains($execPrefill['body'], 'type="datetime-local"'));

    $badHomeCsrf = http_req($baseUrl . '/fleet-map-api.php?action=pin_home', 'POST', $cookieAdmin, json_encode(['latitude' => 35.75, 'longitude' => 51.41, 'label' => 'منزل تست']), ['Content-Type: application/json']);
    ok('POST fleet-map-api.php?action=pin_home without CSRF rejected (419)', $badHomeCsrf['status'] === 419, "status={$badHomeCsrf['status']}");

    $destApi = http_req($baseUrl . '/fleet-map-api.php?action=destinations', 'GET', $cookieAdmin);
    $destJson = json_decode($destApi['body'], true);
    $destItems = $destJson['result']['items'] ?? null;
    ok('GET fleet-map-api.php?action=destinations returns 200 + org places when geo is off', $destApi['status'] === 200 && ($destJson['ok'] ?? false) === true && is_array($destItems) && count($destItems) === 2, "status={$destApi['status']} body=" . substr($destApi['body'], 0, 180));

    $badAction = http_req($baseUrl . '/fleet-map-api.php?action=not_allowed_xyz', 'GET', $cookieAdmin);
    ok('GET fleet-map-api.php rejects unknown action (400/404 JSON)', in_array($badAction['status'], [400, 404], true) && is_array(json_decode($badAction['body'], true)), "status={$badAction['status']}");

    $badCsrf = http_req($baseUrl . '/fleet-map-api.php?action=pin', 'POST', $cookieAdmin, json_encode(['latitude' => 35.7, 'longitude' => 51.4, 'label' => 'test']), ['Content-Type: application/json']);
    ok('POST fleet-map-api.php without CSRF rejected (419)', $badCsrf['status'] === 419, "status={$badCsrf['status']} body=" . substr($badCsrf['body'], 0, 120));

    // 7. Active driver (plain user role without fleet.mission.execute) sees nav link & my-missions!
    login_as($baseUrl, $cookieDriver, 'fleet_drv', 'FleetPass#1234');
    $drvHome = http_req($baseUrl . '/fleet.php?page=my-missions', 'GET', $cookieDriver);
    assert_clean_html('Driver GET fleet.php?page=my-missions (active-driver fallback)', $drvHome);
    ok('Driver sees scheduled executive run & sidebar link', str_contains($drvHome['body'], 'سرویس عصر تست') && str_contains($drvHome['body'], 'fleet.php'));

    // 8. Check 403 audit guard for plain driver/user
    $drvAudit = http_req($baseUrl . '/fleet.php?page=audit', 'GET', $cookieDriver);
    ok('Plain driver blocked from fleet.php?page=audit (403)', $drvAudit['status'] === 403, "status={$drvAudit['status']}");
} catch (Throwable $e) {
    $failed++;
    $msg = 'UNCAUGHT ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine();
    fwrite(STDERR, $msg . "\n");
    ci_err($msg);
} finally {
    if (is_resource($serverProc)) {
        proc_terminate($serverProc);
        proc_close($serverProc);
    }
    if ($createdConfig && is_file($configPath)) {
        @unlink($configPath);
    }
    @unlink($cookieAdmin);
    @unlink($cookieDriver);
    @unlink($serverLog);
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
}

echo "\nHTTP Smoke Summary: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
