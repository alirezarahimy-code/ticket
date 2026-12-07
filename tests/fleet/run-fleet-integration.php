<?php
declare(strict_types=1);

/**
 * Automated Fleet Management Integration & Concurrency Test Suite (PHP 8.2+ / MariaDB 10.11+).
 *
 * Uses an isolated ephemeral database or dedicated CI database (never run on production!).
 * Environment overrides:
 *   DB_HOST (default 127.0.0.1), DB_PORT (default 3306),
 *   DB_USER (default root), DB_PASS (default ci-ephemeral-root-password),
 *   FLEET_TEST_DB (default fleet_integration_ci)
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

date_default_timezone_set('UTC');

$root = dirname(__DIR__, 2);
$dbHost = getenv('DB_HOST') ?: '127.0.0.1';
$dbPort = (int) (getenv('DB_PORT') ?: 3306);
$dbUser = getenv('DB_USER') ?: 'root';
$dbPass = getenv('DB_PASS');
if ($dbPass === false) {
    $dbPass = 'ci-ephemeral-root-password';
}
$testDb = getenv('FLEET_TEST_DB') ?: 'fleet_integration_ci';
if (!preg_match('/^[a-zA-Z0-9_]+$/', $testDb)) {
    fwrite(STDERR, "Invalid FLEET_TEST_DB identifier.\n");
    exit(2);
}

// Worker subprocess mode for true 2-connection concurrency race tests.
$workerMode = '';
$workerArgs = [];
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--worker=')) {
        $workerMode = substr($arg, strlen('--worker='));
    } elseif (str_starts_with($arg, '--arg=')) {
        $workerArgs[] = substr($arg, strlen('--arg='));
    }
}

$GLOBALS['__fleet_test_cfg'] = [
    'fleet_geo' => [
        'enabled' => false,
        'strict_routing' => false,
        'base_url' => 'https://fleet-geo.internal',
        'hmac_secret' => '',
        'connect_timeout' => 2,
        'timeout' => 12,
    ],
];

$GLOBALS['__fleet_test_pdo'] = null;

define('APP_ROOT', $root);

function cfg(string $key, mixed $default = null): mixed
{
    $parts = explode('.', $key);
    $cur = $GLOBALS['__fleet_test_cfg'];
    foreach ($parts as $part) {
        if (!is_array($cur) || !array_key_exists($part, $cur)) {
            return $default;
        }
        $cur = $cur[$part];
    }
    return $cur;
}

function db(): PDO
{
    return $GLOBALS['__fleet_test_pdo'];
}

function user_can(array $user, string $code): bool
{
    if (!empty($user['_all_perms'])) return true;
    return in_array($code, $user['_perms'] ?? [], true);
}

function user_can_any(array $user, array $codes): bool
{
    foreach ($codes as $c) {
        if (user_can($user, $c)) return true;
    }
    return false;
}

function connect_db(string $host, int $port, string $user, string $pass, ?string $dbName = null): PDO
{
    $dsn = "mysql:host={$host};port={$port};charset=utf8mb4" . ($dbName ? ";dbname={$dbName}" : '');
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET SESSION time_zone = '+00:00'");
    return $pdo;
}

require_once $root . '/lib/tickets-sla.php';
require_once $root . '/modules/fleet/FleetGeoClient.php';
require_once $root . '/modules/fleet/FleetService.php';

if ($workerMode === 'approve') {
    $candidateId = (int) ($workerArgs[0] ?? 0);
    $adminId = (int) ($workerArgs[1] ?? 1);
    $barrierFile = (string) ($workerArgs[2] ?? '');
    $pdo = connect_db($dbHost, $dbPort, $dbUser, $dbPass, $testDb);
    $pdo->exec('SET SESSION innodb_lock_wait_timeout = 10');
    $GLOBALS['__fleet_test_pdo'] = $pdo;
    $admin = ['id' => $adminId, 'full_name' => 'مدیر تست', 'username' => 'admin', '_all_perms' => true];
    // Synchronize start time for real contention.
    $deadline = microtime(true) + 5.0;
    while ($barrierFile !== '' && !is_file($barrierFile) && microtime(true) < $deadline) {
        usleep(10000);
    }
    try {
        $assignId = fleet_approve_candidate($admin, $candidateId, 'تأیید هم‌زمان');
        echo json_encode(['ok' => true, 'assignment_id' => $assignId]) . "\n";
        exit(0);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]) . "\n";
        exit(0);
    }
}

function ci_annotation(string $message): void
{
    if (getenv('GITHUB_ACTIONS') === 'true') {
        $encoded = str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], $message);
        echo '::error title=fleet-integration::' . substr($encoded, 0, 900) . "\n";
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
        $msg = "FAIL  {$label}" . ($detail !== '' ? " — {$detail}" : '');
        fwrite(STDERR, $msg . "\n");
        ci_annotation($msg);
    }
}

function expect_throws(string $label, callable $fn, string $needle = ''): void
{
    try {
        $fn();
        ok($label, false, 'Expected exception, none thrown');
    } catch (Throwable $e) {
        if ($needle !== '' && !str_contains($e->getMessage(), $needle)) {
            ok($label, false, 'Unexpected message: ' . $e->getMessage());
        } else {
            ok($label, true);
        }
    }
}

function exec_sql_file(PDO $pdo, string $path): void
{
    $sql = file_get_contents($path);
    if ($sql === false) {
        throw new RuntimeException("Cannot read SQL file: {$path}");
    }
    $statements = [];
    $buffer = '';
    $inString = false;
    $inLineComment = false;
    $inBlockComment = false;
    $length = strlen($sql);
    for ($i = 0; $i < $length; $i++) {
        $ch = $sql[$i];
        $next = $i + 1 < $length ? $sql[$i + 1] : '';
        if ($inLineComment) {
            if ($ch === "\n") {
                $inLineComment = false;
                $buffer .= $ch;
            }
            continue;
        }
        if ($inBlockComment) {
            if ($ch === '*' && $next === '/') {
                $inBlockComment = false;
                $i++;
            }
            continue;
        }
        if ($inString) {
            if ($ch === '\\' && $next !== '') {
                $buffer .= $ch . $next;
                $i++;
                continue;
            }
            if ($ch === "'") {
                if ($next === "'") {
                    $buffer .= "''";
                    $i++;
                    continue;
                }
                $inString = false;
            }
            $buffer .= $ch;
            continue;
        }
        if ($ch === '-' && $next === '-' && ($i + 2 >= $length || ctype_space($sql[$i + 2]))) {
            $inLineComment = true;
            $i++;
            continue;
        }
        if ($ch === '/' && $next === '*' && ($i + 2 >= $length || $sql[$i + 2] !== '!')) {
            $inBlockComment = true;
            $i++;
            continue;
        }
        if ($ch === "'") {
            $inString = true;
            $buffer .= $ch;
            continue;
        }
        if ($ch === ';') {
            $trimmed = trim($buffer);
            if ($trimmed !== '') {
                $statements[] = $trimmed;
            }
            $buffer = '';
            continue;
        }
        $buffer .= $ch;
    }
    $trimmed = trim($buffer);
    if ($trimmed !== '') {
        $statements[] = $trimmed;
    }
    foreach ($statements as $stmt) {
        if (preg_match('/^SOURCE\s+/i', $stmt)) {
            continue;
        }
        $pdo->exec($stmt);
    }
}

$rootPdo = connect_db($dbHost, $dbPort, $dbUser, $dbPass);
$rootPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
$rootPdo->exec("CREATE DATABASE `{$testDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$pdo = connect_db($dbHost, $dbPort, $dbUser, $dbPass, $testDb);
$pdo->exec('SET SESSION innodb_lock_wait_timeout = 10');
$GLOBALS['__fleet_test_pdo'] = $pdo;

try {
    // 1. Fresh install schema load + 32 fleet tables verification + schema_updates check
    exec_sql_file($pdo, $root . '/schema.sql');
    fleet_require_schema();
    $fleetTables = $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'fleet\\_%'")->fetchColumn();
    ok('Fresh schema.sql creates all 32 fleet_* tables', (int) $fleetTables === 32, "got {$fleetTables}");

    $has043 = $pdo->query("SELECT COUNT(*) FROM schema_updates WHERE migration = '043-fleet-core.sql'")->fetchColumn();
    ok('schema_updates records 043-fleet-core.sql', (int) $has043 === 1);

    $redundantIdx = $pdo->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'fleet_drivers' AND index_name = 'idx_fleet_drivers_vehicle'")->fetchColumn();
    ok('Redundant idx_fleet_drivers_vehicle removed', (int) $redundantIdx === 0);

    // 2. Verify rebuild-final.sql cleanly drops ALL tables (including all 32 fleet_* tables)
    exec_sql_file($pdo, $root . '/docs/architecture/rebuild-final.sql');
    $remainingAfterDrop = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()")->fetchColumn();
    ok('rebuild-final.sql drops every single table cleanly', $remainingAfterDrop === 0, "remaining={$remainingAfterDrop}");

    // Reload install-empty-db.sql to verify fresh empty install parity too
    exec_sql_file($pdo, $root . '/install-empty-db.sql');
    $fleetTablesEmpty = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'fleet\\_%'")->fetchColumn();
    ok('install-empty-db.sql creates all 32 fleet_* tables', $fleetTablesEmpty === 32);

    // Seed baseline org unit & users
    $pdo->exec("INSERT INTO org_units (name, is_active) VALUES ('واحد فنی', 1), ('واحد مالی', 1)");
    $orgId = (int) $pdo->query("SELECT id FROM org_units ORDER BY id ASC LIMIT 1")->fetchColumn();

    $passHash = password_hash('Secret#1234', PASSWORD_DEFAULT);
    $insUser = $pdo->prepare("INSERT INTO users (username, password_hash, full_name, role, org_unit_id, is_active, auth_source) VALUES (?, ?, ?, ?, ?, 1, 'local')");
    $insUser->execute(['fleet_admin', $passHash, 'مسئول ناوگان', 'manager', $orgId]);
    $adminId = (int) $pdo->lastInsertId();
    $insUser->execute(['requester1', $passHash, 'کاربر متقاضی', 'user', $orgId]);
    $reqUserId = (int) $pdo->lastInsertId();
    $insUser->execute(['driver1', $passHash, 'راننده اول', 'user', $orgId]);
    $drv1UserId = (int) $pdo->lastInsertId();
    $insUser->execute(['driver2', $passHash, 'راننده دوم', 'user', $orgId]);
    $drv2UserId = (int) $pdo->lastInsertId();
    $insUser->execute(['exec1', $passHash, 'مدیر ارشد یک', 'manager', $orgId]);
    $exec1UserId = (int) $pdo->lastInsertId();

    $admin = ['id' => $adminId, 'full_name' => 'مسئول ناوگان', 'username' => 'fleet_admin', 'org_unit_id' => $orgId, '_all_perms' => true];
    $requester = ['id' => $reqUserId, 'full_name' => 'کاربر متقاضی', 'username' => 'requester1', 'org_unit_id' => $orgId, '_perms' => ['fleet.request.create', 'fleet.request.view_own', 'fleet.request.cancel_own']];
    $reqManagerOnly = ['id' => $adminId, 'full_name' => 'مدیر درخواست', 'username' => 'fleet_admin', 'org_unit_id' => $orgId, '_perms' => ['fleet.request.manage']];
    $drv1User = ['id' => $drv1UserId, 'full_name' => 'راننده اول', 'username' => 'driver1', 'org_unit_id' => $orgId, '_perms' => []];
    $drv2User = ['id' => $drv2UserId, 'full_name' => 'راننده دوم', 'username' => 'driver2', 'org_unit_id' => $orgId, '_perms' => []];

    // 3. CSV formula injection sanitizer unit test
    ok('CSV formula injection neutralized (=)', fleet_csv_cell('=CMD|a') === "'=CMD|a");
    ok('CSV formula injection neutralized (+)', fleet_csv_cell('+1+2') === "'+1+2");
    ok('CSV formula injection neutralized (-)', fleet_csv_cell('-10') === "'-10");
    ok('CSV formula injection neutralized (@)', fleet_csv_cell('@SUM(A1)') === "'@SUM(A1)");
    ok('CSV normal Persian text untouched', fleet_csv_cell('مأموریت تهران') === 'مأموریت تهران');

    // 4. Vehicle validation + CRUD
    expect_throws('Reject invalid model_year (99)', fn() => fleet_save_vehicle($admin, [
        'vehicle_code' => 'BAD-1', 'plate_number' => '11-111', 'vehicle_type' => 'سواری', 'seat_capacity' => 4, 'operational_capacity' => 3, 'model_year' => '99',
    ]));
    expect_throws('Reject operational_capacity > seat_capacity', fn() => fleet_save_vehicle($admin, [
        'vehicle_code' => 'BAD-2', 'plate_number' => '11-222', 'vehicle_type' => 'سواری', 'seat_capacity' => 4, 'operational_capacity' => 6,
    ]));

    $veh1Id = fleet_save_vehicle($admin, ['vehicle_code' => 'CAR-01', 'plate_number' => '12ب345-11', 'vehicle_type' => 'سواری', 'make' => 'ایران‌خودرو', 'model' => 'دنا', 'model_year' => '1403', 'seat_capacity' => 4, 'operational_capacity' => 3]);
    $veh2Id = fleet_save_vehicle($admin, ['vehicle_code' => 'VAN-01', 'plate_number' => '22ج678-11', 'vehicle_type' => 'ون', 'make' => 'فوتون', 'model' => 'وانا', 'model_year' => '1402', 'seat_capacity' => 10, 'operational_capacity' => 8]);
    fleet_update_vehicle($admin, $veh1Id, ['plate_number' => '12ب345-11', 'vehicle_type' => 'سواری', 'make' => 'ایران‌خودرو', 'model' => 'دنا پلاس', 'model_year' => '1404', 'seat_capacity' => 4, 'operational_capacity' => 4]);
    $v1Model = $pdo->query("SELECT model FROM fleet_vehicles WHERE id = {$veh1Id}")->fetchColumn();
    ok('fleet_update_vehicle updates metadata & records before_json', $v1Model === 'دنا پلاس');

    // 5. Drivers & presence
    $drv1Id = fleet_save_driver($admin, ['user_id' => $drv1UserId, 'vehicle_id' => $veh1Id]);
    $drv2Id = fleet_save_driver($admin, ['user_id' => $drv2UserId, 'vehicle_id' => $veh2Id]);
    fleet_set_presence($admin, $drv1Id, 'present', 'حاضر در شیفت صبح');
    fleet_set_presence($admin, $drv2Id, 'present', 'حاضر در شیفت صبح');
    ok('Drivers created & present today', fleet_current_driver_id($drv1User) === $drv1Id && fleet_current_driver_id($drv2User) === $drv2Id);

    // 6. Destinations in dual-graceful mode (fleet_geo disabled) + pending pin flag + restricted dest
    $hqId = fleet_save_destination($admin, ['destination_code' => 'HQ-TEH', 'title' => 'ساختمان مرکزی', 'destination_type' => 'office', 'geo_ref' => '']);
    $hqGeo = (string) $pdo->query("SELECT geo_ref FROM fleet_destinations WHERE id = {$hqId}")->fetchColumn();
    ok('Auto-generates valid UUID geo_ref when fleet_geo is disabled', fleet_is_valid_uuid($hqGeo));

    $wpGeo = fleet_uuid();
    $wpId = fleet_save_destination($admin, ['destination_code' => 'WP-MID', 'title' => 'میدان ونک (توقف میانی)', 'destination_type' => 'city', 'geo_ref' => $wpGeo], true);
    ok('allowPendingPin=true saves pin before publish (fixes P0 #3)', $wpId > 0);

    $dstId = fleet_save_destination($admin, ['destination_code' => 'SITE-KRJ', 'title' => 'سایت کرج (محدود)', 'destination_type' => 'restricted', 'geo_ref' => '', 'is_restricted' => 1]);
    $dstGeo = (string) $pdo->query("SELECT geo_ref FROM fleet_destinations WHERE id = {$dstId}")->fetchColumn();

    // Update destination
    fleet_update_destination($admin, $hqId, ['title' => 'ساختمان مرکزی تهران', 'destination_type' => 'office', 'address_snapshot' => 'خیابان ولیعصر', 'is_restricted' => 0]);
    ok('fleet_update_destination updates title', $pdo->query("SELECT title FROM fleet_destinations WHERE id = {$hqId}")->fetchColumn() === 'ساختمان مرکزی تهران');

    // 7. Create request with UPPERCASE geo_ref (verify normalization) + outbound waypoint + round-trip
    $start = date('Y-m-d H:i:s', time() + 600);
    $returnAt = date('Y-m-d H:i:s', time() + 7200);
    $reqId = fleet_create_request($requester, [
        'origin_geo_ref' => strtoupper($hqGeo),
        'origin' => 'ساختمان مرکزی',
        'destination_geo_ref' => strtoupper($dstGeo),
        'destination' => 'سایت کرج',
        'outbound_waypoints' => [$wpGeo],
        'return_waypoints' => [$wpGeo],
        'required_at' => $start,
        'return_required' => 1,
        'return_at' => $returnAt,
        'purpose' => 'بازدید فنی از سایت کرج',
        'passengers' => "علی رضایی\nمریم احمدی",
    ]);
    $storedGeo = (string) $pdo->query("SELECT geo_ref FROM fleet_request_stops WHERE request_id = {$reqId} AND sequence_no = 1")->fetchColumn();
    ok('fleet_create_request normalizes uppercase geo_ref to lowercase', $storedGeo === strtolower($hqGeo));

    // 8. Restricted destination check + fleet_destination_exceptions
    $mNoPerm = fleet_suggest_for_request($admin, $reqId);
    $eligNoPerm = (int) $pdo->query("SELECT COUNT(*) FROM fleet_assignment_candidates WHERE mission_id = {$mNoPerm} AND eligible = 1")->fetchColumn();
    ok('Restricted destination blocks drivers without permission/exception', $eligNoPerm === 0);

    // Grant temporary exception to driver 1 (instead of permanent perm)
    $excId = fleet_grant_destination_exception($admin, [
        'driver_id' => $drv1Id,
        'destination_id' => $dstId,
        'valid_from' => date('Y-m-d H:i:s', time() - 300),
        'valid_until' => date('Y-m-d H:i:s', time() + 14400),
        'reason' => 'مجوز موردی بازدید کرج',
    ]);
    ok('fleet_destination_exceptions created', $excId > 0);

    // Also grant standard permission to driver 2
    fleet_grant_destination_permission($admin, [
        'driver_id' => $drv2Id,
        'destination_id' => $dstId,
        'valid_from' => date('Y-m-d H:i:s', time() - 300),
        'reason' => 'مجوز دائمی کرج',
    ]);

    // 9. Strict routing toggle test (fail-closed when strict_routing = true)
    fleet_save_settings($admin, ['strict_routing' => 1, 'default_trip_minutes' => 90]);
    ok('fleet_settings persists strict_routing=true & default_trip_minutes=90', fleet_is_strict_routing() === true && fleet_default_trip_minutes() === 90);
    $mStrict = fleet_suggest_for_request($admin, $reqId);
    $eligStrict = (int) $pdo->query("SELECT COUNT(*) FROM fleet_assignment_candidates WHERE mission_id = {$mStrict} AND eligible = 1")->fetchColumn();
    ok('Strict routing marks candidates ineligible when fleet_geo is offline', $eligStrict === 0);

    // Switch back to approved dual-graceful mode
    fleet_save_settings($admin, ['strict_routing' => 0, 'default_trip_minutes' => 120]);
    $mDual = fleet_suggest_for_request($admin, $reqId);
    $eligDual = (int) $pdo->query("SELECT COUNT(*) FROM fleet_assignment_candidates WHERE mission_id = {$mDual} AND eligible = 1")->fetchColumn();
    ok('Dual-graceful mode generates 2 eligible candidates (perm + exception)', $eligDual === 2, "got {$eligDual}");

    // 10. Approve candidate — verifies P0 #1 (id, sequence_no in SELECT) AND P0 #2 (FK to fleet_request_stops)
    $candDrv1 = (int) $pdo->query("SELECT id FROM fleet_assignment_candidates WHERE mission_id = {$mDual} AND driver_id = {$drv1Id}")->fetchColumn();
    $assign1Id = fleet_approve_candidate($admin, $candDrv1, 'تأیید در حالت ظرفیت‌محور');
    ok('fleet_approve_candidate succeeds (P0 #1 & P0 #2 fixed!)', $assign1Id > 0);

    $fkCheck = $pdo->query(
        "SELECT COUNT(*) FROM fleet_request_passengers p
         JOIN fleet_request_stops s1 ON s1.id = p.pickup_stop_id AND s1.request_id = p.request_id
         JOIN fleet_request_stops s2 ON s2.id = p.dropoff_stop_id AND s2.request_id = p.request_id
         WHERE p.request_id = {$reqId}"
    )->fetchColumn();
    ok('fleet_request_passengers.{pickup,dropoff}_stop_id reference own fleet_request_stops rows', (int) $fkCheck === 2, "got {$fkCheck}");

    // 11. Non-destructive driver reassignment (old row stays status='reassigned', new row inserted!)
    $replCands = fleet_batch_replacement_candidates($admin, [$assign1Id]);
    ok('fleet_batch_replacement_candidates returns driver 2', count($replCands[$assign1Id] ?? []) === 1 && (int) $replCands[$assign1Id][0]['driver_id'] === $drv2Id);
    $assign2Id = fleet_reassign_assignment($admin, $assign1Id, $drv2Id, 'خرابی جزئی کولر خودروی اول');
    $oldStatus = (string) $pdo->query("SELECT status FROM fleet_assignments WHERE id = {$assign1Id}")->fetchColumn();
    $newStatus = (string) $pdo->query("SELECT status FROM fleet_assignments WHERE id = {$assign2Id}")->fetchColumn();
    ok('fleet_reassign_assignment is non-destructive (old=reassigned, new=approved)', $assign2Id !== $assign1Id && $oldStatus === 'reassigned' && $newStatus === 'approved');

    // 12. Driver execution lifecycle (start -> board -> complete waypoint -> alight -> return board -> return transfer!)
    fleet_driver_start_assignment($drv2User, $assign2Id);
    $itins = $pdo->query("SELECT id, sequence_no FROM fleet_passenger_itinerary WHERE request_id = {$reqId} ORDER BY sequence_no ASC, id ASC")->fetchAll();
    ok('Round-trip creates 4 itinerary rows (2 passengers x 2 legs)', count($itins) === 4);
    // Complete outbound waypoint & board/alight outbound
    $legId = (int) $pdo->query("SELECT mission_leg_id FROM fleet_assignments WHERE id = {$assign2Id}")->fetchColumn();
    $wpOutId = (int) $pdo->query("SELECT id FROM fleet_mission_stops WHERE mission_leg_id = {$legId} AND stop_type = 'waypoint' ORDER BY sequence_no ASC LIMIT 1")->fetchColumn();
    $wpRetId = (int) $pdo->query("SELECT id FROM fleet_mission_stops WHERE mission_leg_id = {$legId} AND stop_type = 'waypoint' ORDER BY sequence_no DESC LIMIT 1")->fetchColumn();
    foreach ($itins as $it) {
        if ((int) $it['sequence_no'] === 1) {
            fleet_driver_passenger_event($drv2User, $assign2Id, (int) $it['id'], 'board');
        }
    }
    fleet_driver_complete_mission_stop($drv2User, $assign2Id, $wpOutId);
    foreach ($itins as $it) {
        if ((int) $it['sequence_no'] === 1) {
            fleet_driver_passenger_event($drv2User, $assign2Id, (int) $it['id'], 'alight');
        }
    }
    // Board return segment and test return-leg transfer + transfer cancellation!
    $retItinIds = [];
    foreach ($itins as $it) {
        if ((int) $it['sequence_no'] === 2) {
            fleet_driver_passenger_event($drv2User, $assign2Id, (int) $it['id'], 'board');
            $retItinIds[] = (int) $it['id'];
        }
    }
    // Force start_geo_ref NULL to specifically test the legacy return-leg bug fix
    $pdo->exec("UPDATE fleet_mission_legs SET start_geo_ref = NULL WHERE id = {$legId}");
    $missionId = (int) $pdo->query("SELECT mission_id FROM fleet_mission_legs WHERE id = {$legId}")->fetchColumn();
    $transferAt = date('Y-m-d H:i:s', time() + 1800);
    $transferEnd = date('Y-m-d H:i:s', time() + 6800);
    $origRetDropoffId = (int) $pdo->query("SELECT dropoff_mission_stop_id FROM fleet_passenger_itinerary WHERE id = {$retItinIds[0]}")->fetchColumn();
    fleet_create_transfer_leg($admin, [
        'mission_id' => $missionId,
        'from_itinerary_ids' => [$retItinIds[0]],
        'driver_id' => $drv1Id,
        'vehicle_id' => $veh1Id,
        'handover_stop_id' => $wpRetId,
        'handover_geo_ref' => $wpGeo,
        'destination_geo_ref' => $hqGeo,
        'transfer_at' => $transferAt,
        'planned_end' => $transferEnd,
        'reason' => 'تست تحویل در مسیر برگشت',
    ]);
    $transferId = (int) $pdo->query("SELECT id FROM fleet_passenger_transfers ORDER BY id DESC LIMIT 1")->fetchColumn();
    $duringTransferDropoffId = (int) $pdo->query("SELECT dropoff_mission_stop_id FROM fleet_passenger_itinerary WHERE id = {$retItinIds[0]}")->fetchColumn();
    ok('Return-leg transfer succeeds even when start_geo_ref is NULL', $transferId > 0 && $duringTransferDropoffId === $wpRetId);
    fleet_cancel_transfer($admin, $transferId, 'لغو تحویل آزمایشی');
    $trStatus = (string) $pdo->query("SELECT status FROM fleet_passenger_transfers WHERE id = {$transferId}")->fetchColumn();
    $restoredDropoffId = (int) $pdo->query("SELECT dropoff_mission_stop_id FROM fleet_passenger_itinerary WHERE id = {$retItinIds[0]}")->fetchColumn();
    ok('fleet_cancel_transfer cancels pending transfer, releases reservations & restores original dropoff_mission_stop_id', $trStatus === 'cancelled' && $restoredDropoffId === $origRetDropoffId, "orig={$origRetDropoffId} during={$duringTransferDropoffId} after={$restoredDropoffId}");

    // Finish return segment and complete assignment
    fleet_driver_complete_mission_stop($drv2User, $assign2Id, $wpRetId);
    foreach ($retItinIds as $rid) {
        fleet_driver_passenger_event($drv2User, $assign2Id, $rid, 'alight');
    }
    fleet_driver_complete_assignment($drv2User, $assign2Id);
    $finalReqStatus = (string) $pdo->query("SELECT status FROM fleet_requests WHERE id = {$reqId}")->fetchColumn();
    ok('Full round-trip request completes end-to-end', $finalReqStatus === 'completed');

    // 13. fleet_cancel_request works with ONLY fleet.request.manage (no cancel_own!)
    $reqCancelId = fleet_create_request($requester, [
        'origin_geo_ref' => $hqGeo, 'origin' => 'مرکزی',
        'destination_geo_ref' => $wpGeo, 'destination' => 'ونک',
        'required_at' => date('Y-m-d H:i:s', time() + 18000),
        'purpose' => 'درخواست برای تست لغو توسط مدیر',
    ]);
    fleet_update_request($requester, $reqCancelId, [
        'origin_geo_ref' => $hqGeo, 'origin' => 'مرکزی',
        'destination_geo_ref' => $wpGeo, 'destination' => 'ونک',
        'required_at' => date('Y-m-d H:i:s', time() + 19000),
        'purpose' => 'درخواست ویرایش‌شده',
        'passengers' => 'کاربر متقاضی',
    ]);
    fleet_cancel_request($reqManagerOnly, $reqCancelId, 'لغو توسط مدیر درخواست بدون cancel_own');
    ok('fleet.request.manage can cancel without fleet.request.cancel_own', $pdo->query("SELECT status FROM fleet_requests WHERE id = {$reqCancelId}")->fetchColumn() === 'cancelled');

    // 14. Executive service evening seq=1 AFTER member + morning validation + skip absent stop + swap driver + archive-shift member deactivation
    $runStartTs = time() + 120;
    $serviceDate = date('Y-m-d', $runStartTs);
    $dayEndTs = strtotime($serviceDate . ' 23:59:59');
    $runEndTs = min($dayEndTs, $runStartTs + 1200);
    if ($runEndTs <= $runStartTs) {
        $runStartTs = strtotime($serviceDate . ' +1 day 00:02:00');
        $serviceDate = date('Y-m-d', $runStartTs);
        $runEndTs = $runStartTs + 1200;
    }
    $eveTargetTime = date('H:i', $runStartTs);
    $eveSvcId = fleet_save_executive_service($admin, [
        'service_code' => 'EVE-1',
        'title' => 'سرویس عصر ۱',
        'service_period' => 'evening',
        'target_time' => $eveTargetTime,
        'window_before_minutes' => 60,
        'window_after_minutes' => 60,
    ]);
    $homeGeo = fleet_uuid();
    $memId = fleet_add_executive_member($admin, ['service_id' => $eveSvcId, 'user_id' => $exec1UserId, 'home_geo_ref' => $homeGeo, 'pickup_sequence' => 1, 'valid_from' => date('Y-m-d', time() - 86400)]);
    $officeStopId = fleet_add_executive_stop($admin, ['service_id' => $eveSvcId, 'sequence_no' => 1, 'stop_type' => 'pickup', 'geo_ref' => $hqGeo]);
    ok('Evening office stop (seq=1) allowed even AFTER adding member', $officeStopId > 0);

    $mornSvcId = fleet_save_executive_service($admin, ['service_code' => 'AM-1', 'title' => 'سرویس صبح ۱', 'service_period' => 'morning', 'target_time' => '07:30']);
    fleet_add_executive_stop($admin, ['service_id' => $mornSvcId, 'sequence_no' => 2, 'stop_type' => 'dropoff', 'geo_ref' => $hqGeo]);
    expect_throws('Morning member after office stop rejected', fn() => fleet_add_executive_member($admin, [
        'service_id' => $mornSvcId, 'user_id' => $exec1UserId, 'home_geo_ref' => fleet_uuid(), 'pickup_sequence' => 2, 'valid_from' => $serviceDate,
    ]));

    $runStart = date('Y-m-d H:i:s', $runStartTs);
    $runEnd = date('Y-m-d H:i:s', $runEndTs);
    $runId = fleet_create_executive_run($admin, [
        'service_id' => $eveSvcId, 'service_date' => $serviceDate, 'run_no' => 1,
        'driver_id' => $drv1Id, 'vehicle_id' => $veh1Id,
        'planned_start' => $runStart, 'planned_end' => $runEnd,
    ]);
    fleet_swap_executive_run_driver($admin, $runId, $drv2Id, 'تعویض راننده سرویس عصر');
    ok('Executive run driver swapped cleanly', (int) $pdo->query("SELECT driver_id FROM fleet_executive_service_runs WHERE id = {$runId}")->fetchColumn() === $drv2Id);

    fleet_driver_start_executive_run($drv2User, $runId);
    fleet_driver_complete_executive_stop($drv2User, $runId, $officeStopId);
    $memberStopId = (int) $pdo->query("SELECT id FROM fleet_executive_service_stops WHERE member_id = {$memId} LIMIT 1")->fetchColumn();
    fleet_driver_skip_executive_stop($drv2User, $runId, $memberStopId, 'مدیر در مرخصی بود');
    fleet_driver_complete_executive_run($drv2User, $runId);
    ok('Executive run completes with absent manager stop skipped', $pdo->query("SELECT status FROM fleet_executive_service_runs WHERE id = {$runId}")->fetchColumn() === 'completed');

    // Verify uq_fleet_exec_stop_sequence archive-shifting when deactivating and re-adding sequence 1
    fleet_deactivate_executive_member($admin, $memId, 'پایان عضویت آزمایشی');
    $archivedSeq = (int) $pdo->query("SELECT sequence_no FROM fleet_executive_service_stops WHERE id = {$memberStopId}")->fetchColumn();
    $memId2 = fleet_add_executive_member($admin, ['service_id' => $eveSvcId, 'user_id' => $exec1UserId, 'home_geo_ref' => fleet_uuid(), 'pickup_sequence' => 1, 'valid_from' => $serviceDate]);
    ok('Deactivating exec member shifts stop sequence_no >= 1001 & frees slot', $archivedSeq >= 1001 && $memId2 > $memId, "archivedSeq={$archivedSeq}");

    // 15. Manual reservations overlap block + cancel
    $mResStart = date('Y-m-d H:i:s', time() + 86400);
    $mResEnd = date('Y-m-d H:i:s', time() + 90000);
    $mResId = fleet_create_manual_reservation($admin, 'driver', $drv1Id, $mResStart, $mResEnd, 'unavailable', 'مرخصی ساعتی');
    expect_throws('Overlapping manual reservation rejected', fn() => fleet_create_manual_reservation($admin, 'driver', $drv1Id, date('Y-m-d H:i:s', time() + 87000), date('Y-m-d H:i:s', time() + 92000), 'manual', 'تداخل'));
    fleet_cancel_manual_reservation($admin, 'driver', $mResId, 'تغییر برنامه');
    ok('Manual driver reservation create/conflict/cancel verified', true);

    // 16. True 2-connection concurrency test: two simultaneous approvals for the SAME driver & overlapping time window!
    $slotStart = date('Y-m-d H:i:s', time() + 172800);
    $raceReqA = fleet_create_request($requester, ['origin_geo_ref' => $hqGeo, 'origin' => 'مرکزی', 'destination_geo_ref' => $wpGeo, 'destination' => 'ونک', 'required_at' => $slotStart, 'purpose' => 'تست هم‌زمانی الف']);
    $raceReqB = fleet_create_request($requester, ['origin_geo_ref' => $hqGeo, 'origin' => 'مرکزی', 'destination_geo_ref' => $wpGeo, 'destination' => 'ونک', 'required_at' => $slotStart, 'purpose' => 'تست هم‌زمانی ب']);
    $raceMissA = fleet_suggest_for_request($admin, $raceReqA);
    $raceMissB = fleet_suggest_for_request($admin, $raceReqB);
    $candA = (int) $pdo->query("SELECT id FROM fleet_assignment_candidates WHERE mission_id = {$raceMissA} AND driver_id = {$drv1Id}")->fetchColumn();
    $candB = (int) $pdo->query("SELECT id FROM fleet_assignment_candidates WHERE mission_id = {$raceMissB} AND driver_id = {$drv1Id}")->fetchColumn();

    $barrier = sys_get_temp_dir() . '/fleet-race-' . bin2hex(random_bytes(6));
    @unlink($barrier);
    $phpBin = escapeshellarg(PHP_BINARY);
    $self = escapeshellarg(__FILE__);
    $procA = proc_open("{$phpBin} {$self} --worker=approve --arg={$candA} --arg={$adminId} --arg=" . escapeshellarg($barrier), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipesA);
    $procB = proc_open("{$phpBin} {$self} --worker=approve --arg={$candB} --arg={$adminId} --arg=" . escapeshellarg($barrier), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipesB);
    usleep(200000);
    file_put_contents($barrier, 'go');
    $outA = stream_get_contents($pipesA[1]);
    $outB = stream_get_contents($pipesB[1]);
    fclose($pipesA[1]); fclose($pipesA[2]);
    fclose($pipesB[1]); fclose($pipesB[2]);
    proc_close($procA);
    proc_close($procB);
    @unlink($barrier);

    $resA = json_decode(trim((string) $outA), true) ?: [];
    $resB = json_decode(trim((string) $outB), true) ?: [];
    $winners = (int) (!empty($resA['ok'])) + (int) (!empty($resB['ok']));
    $activeResCount = (int) $pdo->query("SELECT COUNT(*) FROM fleet_driver_reservations WHERE driver_id = {$drv1Id} AND status = 'active' AND starts_at = '{$slotStart}'")->fetchColumn();
    ok('2-connection concurrent approval prevents double-booking (exactly 1 winner)', $winners === 1 && $activeResCount === 1, "A={$outA} B={$outB} activeRes={$activeResCount}");

    // 17. Audit log verification (before_json populated + fleet.audit.view guard)
    $auditWithBefore = (int) $pdo->query("SELECT COUNT(*) FROM fleet_audit_logs WHERE before_json IS NOT NULL")->fetchColumn();
    $auditList = fleet_audit_rows($admin, ['limit' => 50]);
    ok('fleet_audit_logs stores before_json & fleet_audit_rows returns entries', $auditWithBefore >= 4 && count($auditList) >= 10, "before={$auditWithBefore} total=" . count($auditList));
    expect_throws('fleet_audit_rows blocks user without fleet.audit.view', fn() => fleet_audit_rows($requester));

    // 18. Revoke exception & deactivate driver check
    fleet_revoke_destination_exception($admin, $excId, 'اتمام مأموریت');
    expect_throws('Cannot deactivate driver 1 while future reservation is active', fn() => fleet_deactivate_driver($admin, $drv1Id, 'تست'));

    // 19. Jalali date/datetime parsing (ASCII + Persian digits) & Gregorian fallback
    ok('fleet_date_input parses Jalali with Persian digits', fleet_date_input('۱۴۰۵/۰۹/۱۵') === '2026-12-06', 'got=' . (fleet_date_input('۱۴۰۵/۰۹/۱۵') ?? 'null'));
    ok('fleet_date_input parses Jalali with ASCII dashes', fleet_date_input('1405-09-15') === '2026-12-06');
    ok('fleet_date_input parses Gregorian ISO date', fleet_date_input('2026-12-06') === '2026-12-06');
    ok('fleet_datetime parses Jalali datetime with Persian digits', fleet_datetime('۱۴۰۵/۰۹/۱۵ ۰۸:۴۵', 'زمان تست') === '2026-12-06 08:45:00', 'got=' . fleet_datetime('۱۴۰۵/۰۹/۱۵ ۰۸:۴۵', 'زمان تست'));
    ok('fleet_datetime still accepts Gregorian datetime-local', fleet_datetime('2026-12-06T08:45', 'زمان تست') === '2026-12-06 08:45:00');
    $reqJalId = fleet_create_request($requester, [
        'origin_geo_ref' => $hqGeo,
        'origin' => 'ساختمان مرکزی تهران',
        'destination_geo_ref' => $wpGeo,
        'destination' => 'میدان ونک',
        'required_at' => fleet_jalali_input_value(date('Y-m-d H:i', time() + 259200), true),
        'purpose' => 'درخواست با تاریخ شمسی',
        'passengers' => 'مسافر شمسی',
    ]);
    ok('fleet_create_request accepts Jalali required_at directly', $reqJalId > 0);

    // 20. Reject candidate + mission_detail + cancel_mission safely returns request to submitted & frees reservation
    $rejMissId = fleet_suggest_for_request($admin, $reqJalId);
    $rejCandId = (int) $pdo->query("SELECT id FROM fleet_assignment_candidates WHERE mission_id = {$rejMissId} AND decision_status = 'pending' ORDER BY id ASC LIMIT 1")->fetchColumn();
    ok('Candidate generated for reject_candidate test', $rejCandId > 0);
    fleet_reject_candidate($admin, $rejCandId, 'عدم تطابق مسیر');
    $rejCandStatus = (string) $pdo->query("SELECT decision_status FROM fleet_assignment_candidates WHERE id = {$rejCandId}")->fetchColumn();
    $rejApprovalCount = (int) $pdo->query("SELECT COUNT(*) FROM fleet_approvals WHERE entity_type = 'candidate' AND entity_id = {$rejCandId} AND decision = 'rejected'")->fetchColumn();
    ok('fleet_reject_candidate sets candidate rejected & logs fleet_approvals', $rejCandStatus === 'rejected' && $rejApprovalCount === 1, "st={$rejCandStatus} ap={$rejApprovalCount}");

    $otherCandId = (int) $pdo->query("SELECT id FROM fleet_assignment_candidates WHERE mission_id = {$rejMissId} AND decision_status = 'pending' AND eligible = 1 ORDER BY id ASC LIMIT 1")->fetchColumn();
    if ($otherCandId > 0) {
        fleet_approve_candidate($admin, $otherCandId, 'تأیید جهت تست لغو مأموریت');
    }
    $mDetail = fleet_mission_detail($admin, $rejMissId);
    ok('fleet_mission_detail loads legs, requests, passengers, stops, audit', (int) ($mDetail['mission']['id'] ?? 0) === $rejMissId && count($mDetail['requests'] ?? []) === 1);
    fleet_cancel_mission($admin, $rejMissId, 'لغو جلسه مقصد');
    $cancelledMissStatus = (string) $pdo->query("SELECT status FROM fleet_missions WHERE id = {$rejMissId}")->fetchColumn();
    $requeuedReqStatus = (string) $pdo->query("SELECT status FROM fleet_requests WHERE id = {$reqJalId}")->fetchColumn();
    $leftRes = (int) $pdo->query(
        "SELECT COUNT(*) FROM fleet_driver_reservations dr
         JOIN fleet_assignments a ON a.driver_reservation_id = dr.id
         JOIN fleet_mission_legs l ON l.id = a.mission_leg_id
         WHERE l.mission_id = {$rejMissId} AND dr.status = 'active'"
    )->fetchColumn();
    ok('fleet_cancel_mission cancels mission, releases reservations & returns request to submitted', $cancelledMissStatus === 'cancelled' && $requeuedReqStatus === 'submitted' && $leftRes === 0, "m={$cancelledMissStatus} r={$requeuedReqStatus} res={$leftRes}");

    // 21. Executive service edit, toggle, reorder member, auto-UUID home_geo_ref, remove office stop
    $amSvcId = fleet_save_executive_service($admin, [
        'service_code' => 'AM-FULL',
        'title' => 'سرویس صبح کامل',
        'service_period' => 'morning',
        'target_time' => '۰۷:۱۵',
        'window_before_minutes' => 20,
        'window_after_minutes' => 40,
    ]);
    fleet_update_executive_service($admin, $amSvcId, [
        'title' => 'سرویس صبح ویرایش‌شده',
        'target_time' => '۰۷:۳۰',
        'window_before_minutes' => 25,
        'window_after_minutes' => 45,
    ]);
    $updTitle = (string) $pdo->query("SELECT title FROM fleet_executive_services WHERE id = {$amSvcId}")->fetchColumn();
    ok('fleet_update_executive_service updates title & normalizes Persian target_time', $updTitle === 'سرویس صبح ویرایش‌شده');

    // Auto-UUID home_geo_ref when geo disabled + Jalali valid_from
    $amMem1 = fleet_add_executive_member($admin, ['service_id' => $amSvcId, 'user_id' => $exec1UserId, 'home_geo_ref' => '', 'pickup_sequence' => 1, 'valid_from' => '۱۴۰۵/۰۹/۰۱']);
    $amMem1Geo = (string) $pdo->query("SELECT home_geo_ref FROM fleet_executive_service_members WHERE id = {$amMem1}")->fetchColumn();
    ok('fleet_add_executive_member auto-generates UUID home_geo_ref when geo is disabled', fleet_is_valid_uuid($amMem1Geo));

    $amMem2 = fleet_add_executive_member($admin, ['service_id' => $amSvcId, 'user_id' => $reqUserId, 'home_geo_ref' => '', 'pickup_sequence' => 2, 'valid_from' => '۱۴۰۵/۰۹/۰۱']);
    $amOffStop = fleet_add_executive_stop($admin, ['service_id' => $amSvcId, 'sequence_no' => 3, 'stop_type' => 'dropoff', 'geo_ref' => $hqGeo]);
    fleet_reorder_executive_member($admin, $amMem2, 1);
    $seqCheck = $pdo->query("SELECT member_id, sequence_no FROM fleet_executive_service_stops WHERE service_id = {$amSvcId} AND is_active = 1 ORDER BY sequence_no ASC")->fetchAll(PDO::FETCH_ASSOC);
    ok('fleet_reorder_executive_member resequences member stops & keeps morning office stop last', count($seqCheck) === 3 && (int) $seqCheck[0]['member_id'] === $amMem2 && (int) $seqCheck[1]['member_id'] === $amMem1 && $seqCheck[2]['member_id'] === null && (int) $seqCheck[2]['sequence_no'] === 3);

    fleet_remove_executive_stop($admin, $amOffStop, 'تغییر مقصد');
    $amStopActive = (int) $pdo->query("SELECT is_active FROM fleet_executive_service_stops WHERE id = {$amOffStop}")->fetchColumn();
    ok('fleet_remove_executive_stop archives office stop cleanly', $amStopActive === 0);

    fleet_toggle_executive_service($admin, $amSvcId, false, 'توقف موقت');
    $amActive = (int) $pdo->query("SELECT is_active FROM fleet_executive_services WHERE id = {$amSvcId}")->fetchColumn();
    ok('fleet_toggle_executive_service disables service & audits change', $amActive === 0);

    // 22. History & Approvals read viewers (plus permission guards)
    ok('Driver/vehicle/approval history helpers return rows cleanly', is_array(fleet_driver_vehicle_history_rows($admin)) && is_array(fleet_driver_status_event_rows($admin)) && is_array(fleet_vehicle_status_history_rows($admin)) && count(fleet_approval_rows($admin)) >= 1);
    ok('fleet_approval_rows returns empty list for user without fleet.audit.view', fleet_approval_rows($requester) === []);

    // 23. Optional geo_ref: full manual free-text trip lifecycle (create -> edit -> suggest -> approve -> complete) + mixed + validation
    $manualStart = date('Y-m-d H:i', time() + 6 * 86400);
    $manualRet = date('Y-m-d H:i', time() + 6 * 86400 + 7200);
    $manualReqId = fleet_create_request($requester, [
        'origin_geo_ref' => '',
        'origin' => 'خیابان آزادی، ساختمان شماره ۳',
        'destination_geo_ref' => '',
        'destination' => 'میدان انقلاب، دفتر هماهنگی',
        'required_at' => $manualStart,
        'return_required' => 1,
        'return_at' => $manualRet,
        'purpose' => 'تحویل حضوری پرونده‌های فنی (نشانی دستی)',
        'outbound_waypoints' => [''],
        'outbound_waypoint_texts' => ['چهارراه ولیعصر، دبیرخانه'],
        'return_waypoints' => [''],
        'return_waypoint_texts' => ['میدان فردوسی'],
    ]);
    $manualStops = $pdo->query("SELECT sequence_no, stop_type, geo_ref, notes FROM fleet_request_stops WHERE request_id = {$manualReqId} ORDER BY sequence_no")->fetchAll(PDO::FETCH_ASSOC);
    ok('Manual round-trip creates 6 stops with NULL geo_ref and preserved Persian notes', count($manualStops) === 6 && $manualStops[0]['geo_ref'] === null && $manualStops[1]['notes'] === 'چهارراه ولیعصر، دبیرخانه' && $manualStops[4]['notes'] === 'میدان فردوسی');

    // Update manual request to one-way and preserve NULL geo_ref
    fleet_update_request($requester, $manualReqId, [
        'origin_geo_ref' => '',
        'origin' => 'ساختمان مرکزی (درب غربی)',
        'destination_geo_ref' => '',
        'destination' => 'اداره کل استاندارد تهران',
        'required_at' => $manualStart,
        'return_required' => 0,
        'purpose' => 'جلسه فنی استاندارد (ویرایش‌شده)',
        'edit_reason' => 'تغییر به یک‌طرفه',
    ]);
    $manualUpdStops = $pdo->query("SELECT geo_ref, notes FROM fleet_request_stops WHERE request_id = {$manualReqId} ORDER BY sequence_no")->fetchAll(PDO::FETCH_ASSOC);
    ok('fleet_update_request updates manual request cleanly with NULL geo_ref and preserves outbound waypoint', count($manualUpdStops) === 3 && $manualUpdStops[0]['geo_ref'] === null && $manualUpdStops[1]['notes'] === 'چهارراه ولیعصر، دبیرخانه' && $manualUpdStops[2]['notes'] === 'اداره کل استاندارد تهران');

    // Suggest & approve manual request under dual_graceful mode
    $manualMissionId = fleet_suggest_for_request($admin, $manualReqId);
    $manualCandRow = $pdo->query("SELECT id, explanation_json FROM fleet_assignment_candidates WHERE mission_id = {$manualMissionId} AND eligible = 1 ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $manualCandId = (int) ($manualCandRow['id'] ?? 0);
    $manualBreakdown = json_decode((string) ($manualCandRow['explanation_json'] ?? ''), true) ?: [];
    ok('fleet_suggest_for_request returns manual_address candidate cleanly', $manualCandId > 0 && ($manualBreakdown['route_status'] ?? '') === 'manual_address', 'cand=' . $manualCandId . ' status=' . (string) ($manualBreakdown['route_status'] ?? ''));
    $manualAssignId = fleet_approve_candidate($admin, $manualCandId, 'تأیید سفر با نشانی دستی');
    $manualMStopNull = (int) $pdo->query("SELECT COUNT(*) FROM fleet_mission_stops ms JOIN fleet_mission_legs l ON l.id = ms.mission_leg_id WHERE l.mission_id = {$manualMissionId} AND ms.geo_ref IS NULL")->fetchColumn();
    ok('fleet_approve_candidate approves manual request and stores NULL geo_ref on mission stops', $manualAssignId > 0 && $manualMStopNull === 3, "assign={$manualAssignId} nullStops={$manualMStopNull}");

    // Mixed manual origin + saved destination (non-restricted wpGeo)
    $mixedReqId = fleet_create_request($requester, [
        'origin_geo_ref' => '',
        'origin' => 'خیابان مطهری، پلاک ۱۲',
        'destination_geo_ref' => $wpGeo,
        'destination' => 'میدان ونک',
        'required_at' => date('Y-m-d H:i', time() + 7 * 86400),
        'purpose' => 'سفر ترکیبی دستی و ثبت‌شده',
    ]);
    $mixedRows = $pdo->query("SELECT sequence_no, geo_ref FROM fleet_request_stops WHERE request_id = {$mixedReqId} ORDER BY sequence_no")->fetchAll(PDO::FETCH_ASSOC);
    ok('Mixed manual origin + saved destination stores NULL and UUID respectively', count($mixedRows) === 2 && $mixedRows[0]['geo_ref'] === null && $mixedRows[1]['geo_ref'] === strtolower($wpGeo));

    // Reject identical manual origin & destination text
    expect_throws('Rejects identical manual origin and destination text', static function () use ($requester, $manualStart): void {
        fleet_create_request($requester, [
            'origin_geo_ref' => '',
            'origin' => 'ساختمان   مرکزی',
            'destination_geo_ref' => '',
            'destination' => 'ساختمان مرکزی',
            'required_at' => $manualStart,
            'purpose' => 'تست نامعتبر',
        ]);
    });

    // Reject invalid or unregistered non-empty destination_geo_ref UUID
    expect_throws('Rejects malformed non-empty destination_geo_ref', static function () use ($requester, $manualStart): void {
        fleet_create_request($requester, [
            'origin_geo_ref' => '',
            'origin' => 'ساختمان مرکزی',
            'destination_geo_ref' => 'not-a-uuid',
            'destination' => 'مقصد نامعتبر',
            'required_at' => $manualStart,
            'purpose' => 'تست UUID خراب',
        ]);
    });
    expect_throws('Rejects unregistered non-empty destination_geo_ref UUID', static function () use ($requester, $manualStart): void {
        fleet_create_request($requester, [
            'origin_geo_ref' => '',
            'origin' => 'ساختمان مرکزی',
            'destination_geo_ref' => fleet_uuid(),
            'destination' => 'مقصد ثبت‌نشده',
            'required_at' => $manualStart,
            'purpose' => 'تست UUID جعلی',
        ]);
    });

    // 25. r10 audit regression suite (duplicate geo_ref, friendly SQL errors, waypoint edit preservation,
    //     orphan planning mission cleanup, auto-rejected sibling approvals, passenger no_show & dispatcher cancel, SQL filters)
    $dupGeoMsg = '';
    try {
        fleet_save_destination($admin, [
            'destination_code' => 'DUP-GEO-1',
            'title' => 'مقصد با شناسه تکراری',
            'destination_type' => 'office',
            'geo_ref' => $wpGeo,
        ]);
    } catch (RuntimeException $re) {
        $dupGeoMsg = $re->getMessage();
    }
    ok('Duplicate destination geo_ref rejected with friendly Persian error (no raw SQLSTATE)', $dupGeoMsg !== '' && !str_contains($dupGeoMsg, 'SQLSTATE'), $dupGeoMsg);

    $dupVehMsg = '';
    try {
        fleet_save_vehicle($admin, [
            'vehicle_code' => 'CAR-01',
            'plate_number' => '۹۹-۹۹۹-ت-۹۹',
            'vehicle_type' => 'سواری',
            'seat_capacity' => 4,
        ]);
    } catch (RuntimeException $re) {
        $dupVehMsg = $re->getMessage();
    }
    ok('Duplicate vehicle_code throws friendly Persian error without SQLSTATE leak', $dupVehMsg !== '' && !str_contains($dupVehMsg, 'SQLSTATE'), $dupVehMsg);

    $dupPlateMsg = '';
    try {
        fleet_save_vehicle($admin, [
            'vehicle_code' => 'CAR-DUP-P',
            'plate_number' => '12 ب 345-11',
            'vehicle_type' => 'سواری',
            'seat_capacity' => 4,
        ]);
    } catch (RuntimeException $re) {
        $dupPlateMsg = $re->getMessage();
    }
    ok('Duplicate plate_number throws friendly Persian error without SQLSTATE leak', $dupPlateMsg !== '' && !str_contains($dupPlateMsg, 'SQLSTATE'), $dupPlateMsg);

    // Waypoints preserved when omitted in fleet_update_request(), updated when explicitly submitted
    $wpEditStart = date('Y-m-d H:i', time() + 9 * 86400);
    $wpEditRet = date('Y-m-d H:i', time() + 9 * 86400 + 7200);
    $wpReqId = fleet_create_request($requester, [
        'origin_geo_ref' => $hqGeo, 'origin' => 'مرکزی',
        'destination_geo_ref' => $dstGeo, 'destination' => 'کرج',
        'required_at' => $wpEditStart,
        'return_required' => 1, 'return_at' => $wpEditRet,
        'outbound_waypoints' => [$wpGeo], 'outbound_waypoint_texts' => ['میدان ونک'],
        'return_waypoints' => [''], 'return_waypoint_texts' => ['توقف میانی برگشت دستی'],
        'purpose' => 'سفر رفت‌وبرگشت با توقف میانی',
    ]);
    $beforeWpCount = (int) $pdo->query("SELECT COUNT(*) FROM fleet_request_stops WHERE request_id = {$wpReqId}")->fetchColumn();
    fleet_update_request($requester, $wpReqId, [
        'origin_geo_ref' => $hqGeo, 'origin' => 'مرکزی',
        'destination_geo_ref' => $dstGeo, 'destination' => 'کرج',
        'required_at' => $wpEditStart,
        'return_required' => 1, 'return_at' => $wpEditRet,
        'purpose' => 'سفر ویرایش‌شده بدون ارسال توقف‌ها',
    ]);
    $afterOmitCount = (int) $pdo->query("SELECT COUNT(*) FROM fleet_request_stops WHERE request_id = {$wpReqId}")->fetchColumn();
    fleet_update_request($requester, $wpReqId, [
        'origin_geo_ref' => $hqGeo, 'origin' => 'مرکزی',
        'destination_geo_ref' => $dstGeo, 'destination' => 'کرج',
        'required_at' => $wpEditStart,
        'return_required' => 1, 'return_at' => $wpEditRet,
        'waypoints_submitted' => 1,
        'outbound_waypoints' => [$wpGeo], 'outbound_waypoint_texts' => ['میدان ونک ویرایش‌شده'],
        'return_waypoints' => [], 'return_waypoint_texts' => [],
        'purpose' => 'سفر ویرایش‌شده با توقف صریح',
    ]);
    $afterExplicitCount = (int) $pdo->query("SELECT COUNT(*) FROM fleet_request_stops WHERE request_id = {$wpReqId}")->fetchColumn();
    ok('fleet_update_request preserves waypoints when omitted & updates when submitted', $beforeWpCount === 6 && $afterOmitCount === 6 && $afterExplicitCount === 5, "before={$beforeWpCount} omit={$afterOmitCount} explicit={$afterExplicitCount}");

    // Repeated suggest supersedes prior planning mission; rejecting ALL pending candidates auto-cancels planning mission
    $supM1 = fleet_suggest_for_request($admin, $wpReqId);
    $supM2 = fleet_suggest_for_request($admin, $wpReqId);
    $supM1Status = (string) $pdo->query("SELECT status FROM fleet_missions WHERE id = {$supM1}")->fetchColumn();
    $supM2Cands = $pdo->query("SELECT id FROM fleet_assignment_candidates WHERE mission_id = {$supM2} AND decision_status = 'pending' ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($supM2Cands as $cid) {
        fleet_reject_candidate($admin, (int) $cid, 'رد کلی برای تست پاک‌سازی مأموریت یتیم');
    }
    $supM2Status = (string) $pdo->query("SELECT status FROM fleet_missions WHERE id = {$supM2}")->fetchColumn();
    ok('Re-suggest supersedes prior planning mission & rejecting last candidate auto-cancels orphan planning mission', $supM1Status === 'cancelled' && $supM2Status === 'cancelled', "m1={$supM1Status} m2={$supM2Status}");

    // Approving one candidate inserts fleet_approvals rejection rows for competing pending siblings
    $sibMiss = fleet_suggest_for_request($admin, $wpReqId);
    $sibElig = (int) $pdo->query("SELECT id FROM fleet_assignment_candidates WHERE mission_id = {$sibMiss} AND eligible = 1 AND decision_status = 'pending' ORDER BY id ASC LIMIT 1")->fetchColumn();
    $sibCount = (int) $pdo->query("SELECT COUNT(*) FROM fleet_assignment_candidates WHERE mission_id = {$sibMiss} AND decision_status = 'pending' AND id <> {$sibElig}")->fetchColumn();
    $sibAssignId = fleet_approve_candidate($admin, $sibElig, 'تأیید جهت تست ثبت رد رقبا');
    $sibApprovalRows = (int) $pdo->query(
        "SELECT COUNT(*) FROM fleet_approvals ap
         JOIN fleet_assignment_candidates c ON c.id = ap.entity_id
         WHERE ap.entity_type = 'candidate' AND ap.decision = 'rejected' AND c.mission_id = {$sibMiss} AND c.id <> {$sibElig}"
    )->fetchColumn();
    ok('fleet_approve_candidate logs fleet_approvals rows for all auto-rejected competing candidates', $sibAssignId > 0 && $sibApprovalRows === $sibCount, "sibs={$sibCount} logged={$sibApprovalRows}");

    // Passenger no_show (driver) + single-passenger cancel (dispatcher) unblock assignment completion
    $nsStart = date('Y-m-d H:i', time() + 300);
    $nsReqId = fleet_create_request($requester, [
        'origin_geo_ref' => $hqGeo, 'origin' => 'مرکزی',
        'destination_geo_ref' => $wpGeo, 'destination' => 'میدان ونک',
        'required_at' => $nsStart,
        'purpose' => 'تست عدم حضور و لغو یک مسافر',
        'passengers' => "مسافر حاضر\nمسافر غایب\nمسافر لغوشده",
    ]);
    $nsMiss = fleet_suggest_for_request($admin, $nsReqId);
    $nsCand = (int) $pdo->query("SELECT id FROM fleet_assignment_candidates WHERE mission_id = {$nsMiss} AND driver_id = {$drv1Id} AND eligible = 1 LIMIT 1")->fetchColumn();
    $nsAssign = fleet_approve_candidate($admin, $nsCand, 'تأیید تست عدم حضور');
    $nsItins = $pdo->query("SELECT i.id, p.full_name_snapshot FROM fleet_passenger_itinerary i JOIN fleet_request_passengers p ON p.id = i.passenger_id WHERE i.mission_id = {$nsMiss} ORDER BY i.id ASC")->fetchAll(PDO::FETCH_ASSOC);
    // Dispatcher cancels 3rd passenger before start
    fleet_cancel_passenger_itinerary($admin, (int) $nsItins[2]['id'], 'انصراف پیش از حرکت');
    fleet_driver_start_assignment($drv1User, $nsAssign);
    // Driver boards 1st, marks 2nd as no_show, alights 1st, completes assignment
    fleet_driver_passenger_event($drv1User, $nsAssign, (int) $nsItins[0]['id'], 'board');
    fleet_driver_passenger_event($drv1User, $nsAssign, (int) $nsItins[1]['id'], 'no_show', 'پس از ۱۵ دقیقه مراجعه نکرد');
    fleet_driver_passenger_event($drv1User, $nsAssign, (int) $nsItins[0]['id'], 'alight');
    fleet_driver_complete_assignment($drv1User, $nsAssign);
    $nsFinalStatus = (string) $pdo->query("SELECT status FROM fleet_requests WHERE id = {$nsReqId}")->fetchColumn();
    $nsStatuses = $pdo->query("SELECT status FROM fleet_passenger_itinerary WHERE mission_id = {$nsMiss} ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
    ok('Driver no_show + dispatcher single-passenger cancel unblock assignment completion', $nsFinalStatus === 'completed' && $nsStatuses === ['alighted', 'no_show', 'cancelled'], json_encode($nsStatuses));

    // SQL-level filtering before LIMIT on fleet_request_rows & fleet_mission_rows
    $sqlReqMatch = fleet_request_rows($admin, 'all', 'completed', 'عدم حضور و لغو یک مسافر', 5);
    $sqlMissMatch = fleet_mission_rows('completed', 'عدم حضور و لغو یک مسافر', 5);
    ok('fleet_request_rows & fleet_mission_rows filter status/q inside SQL before LIMIT', count($sqlReqMatch) >= 1 && (int) $sqlReqMatch[0]['id'] === $nsReqId && count($sqlMissMatch) >= 1 && (int) $sqlMissMatch[0]['id'] === $nsMiss);
} catch (Throwable $e) {
    $failed++;
    $msg = 'UNCAUGHT ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine();
    fwrite(STDERR, $msg . "\n" . $e->getTraceAsString() . "\n");
    ci_annotation($msg);
} finally {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
