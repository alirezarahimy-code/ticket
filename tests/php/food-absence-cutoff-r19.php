<?php
// Run with PHP CLI + PDO SQLite; optionally pass the extracted release's files directory.
declare(strict_types=1);
$root = $argv[1] ?? dirname(__DIR__, 2);
require $root . '/permissions.php';
require $root . '/lib/org-grouping.php';
function org_has_company_schema(): bool { return true; }
function db(): PDO { return $GLOBALS['fixture']; }
function org_ensure_schema(): void {}
function app_error_log(string $message): void {}
function food_order_user_can(array $user, string $code): bool { return user_can($user, $code); }
function food_ticket_parse_date(string $date): string { return $date; }
function food_ticket_digits(string $value): string { return preg_replace('/\D/', '', $value); }
function food_order_digits(string $value): string { return food_ticket_digits($value); }
function food_order_schema_ensure(): void {}
function food_order_iso_date(string $date): string { return $date; }
function food_order_today(): string { return '2026-12-02'; }
function db_table_exists(string $table): bool { return true; }
function food_ticket_absence_warning_range(): array { return $GLOBALS['warning_range']; }
function food_order_jalali_label(string $iso): string { return $iso; }
function food_order_meal_type(string $meal): string { return $meal; }
function food_order_report_summary(string $from, string $to, string $meal): array {
    $stmt = db()->prepare('SELECT status, COUNT(*) AS n FROM food_orders WHERE food_date BETWEEN ? AND ? AND meal_type=? GROUP BY status');
    $stmt->execute([$from,$to,$meal]);
    $counts = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    return ['active'=>$counts['active']??0,'cancelled'=>$counts['cancelled']??0,'total'=>array_sum($counts)];
}
function food_order_mode(): string { return 'INTERNAL-DB'; }
function food_ticket_invoice_month_key_for_day(string $date): string { return $date; }
function food_ticket_absence_excuses(string $from, string $to, ?int $id): array { return $id === 4 ? ($GLOBALS['fixture_excuses'] ?? []) : []; }
function load_functions(string $file, array $names): void {
    $source = file_get_contents($file);
    foreach ($names as $name) {
        if (!preg_match('/^function ' . $name . '\(.*?^\}/ms', $source, $match)) throw new RuntimeException($name);
        eval($match[0]);
    }
}
load_functions($root . '/food-ticket.php', ['food_ticket_is_primary_admin', 'food_ticket_absent_lunch_scope',
    'food_ticket_can_view_absent_lunch', 'food_ticket_can_manage_absence_excuses', 'food_ticket_route_allowed', 'food_ticket_api_absent', 'food_ticket_api_aggregate_report', 'food_ticket_aggregate_sort_people', 'food_ticket_aggregate_last_name', 'food_ticket_absence_last_closed_day', 'food_ticket_absence_calendar_warning']);
load_functions($root . '/food-ticket-order-source.php', ['food_order_internal_items']);
$GLOBALS['fixture'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
db()->exec(<<<'SQL'
CREATE TABLE org_units (id INT, parent_id INT, company_id INT, name TEXT, unit_type TEXT, is_active INT, manager_user_id INT);
CREATE TABLE org_unit_managers (unit_id INT, user_id INT);
INSERT INTO org_units VALUES
 (1,NULL,1,'CEO','ceo',1,100), (2,1,1,'Deputy','deputy',1,20),
 (3,2,1,'Office','department',1,30), (4,3,1,'Nested','department',1,NULL),
 (5,1,1,'Independent Management','management',1,NULL), (6,5,1,'Management Child','department',1,NULL),
 (7,NULL,1,'Independent Unit','liaison',1,70), (8,7,1,'Unit Child','department',1,NULL),
 (9,2,2,'Wrong Company','department',1,NULL), (10,2,1,'Disabled','department',0,NULL),
 (11,2,1,'Non-independent management','management',1,110), (12,1,1,'Inactive root','deputy',0,120);
INSERT INTO org_unit_managers VALUES (5,50),(3,31),(2,20),(12,121);
CREATE TABLE users (id INT, org_unit_id INT,is_active INT, employee_number TEXT,national_code TEXT,first_name TEXT,last_name TEXT,full_name TEXT);
INSERT INTO users SELECT id,id,1,CAST(id AS TEXT),CAST(id+1000 AS TEXT),'Employee',name,name FROM org_units;
INSERT INTO users VALUES (90,4,0,'90','1090','Inactive','User','Inactive User');
ALTER TABLE users ADD COLUMN company_id INT DEFAULT 1;
CREATE TABLE food_orders (id INT, employee_id INT, calendar_item_id INT, food_date TEXT, created_at TEXT, meal_type TEXT,status TEXT);
INSERT INTO food_orders SELECT id,id,1,'2026-12-01','2026-11-25','lunch','active' FROM users;
INSERT INTO food_orders VALUES (100,4,1,'2026-12-01','2026-11-25','dinner','active'), (101,4,1,'2026-12-01','2026-11-25','lunch','cancelled');
CREATE TABLE food_calendar_items (id INT,food_id INT);
CREATE TABLE food_catalog (id INT,food_name TEXT);
INSERT INTO food_calendar_items VALUES (1,1);
INSERT INTO food_catalog VALUES (1,'Rice');
CREATE TABLE food_ticket_events (punch_date TEXT,national_code TEXT,personnel_code TEXT,user_id INT,print_status TEXT,meal_type TEXT,event_type TEXT);
INSERT INTO food_ticket_events VALUES ('2026-12-01','1003','3',3,'printed','lunch','printed'),('2026-12-01','1004','4',4,'printed','dinner','printed');
ALTER TABLE food_ticket_events ADD COLUMN id INT DEFAULT 1;
ALTER TABLE food_ticket_events ADD COLUMN full_name TEXT;
ALTER TABLE food_ticket_events ADD COLUMN punch_time TEXT;
ALTER TABLE food_ticket_events ADD COLUMN food_type TEXT;
ALTER TABLE food_ticket_events ADD COLUMN source_uid TEXT;
CREATE TABLE food_monthly_prices (food_id INT,invoice_month TEXT,price_irr INT);
CREATE TABLE food_monthly_invoices (invoice_month TEXT,finalized_at TEXT);
SQL);
function check(bool $ok, string $case): void { if (!$ok) throw new RuntimeException($case); echo "OK $case\n"; }
function actor(int $id, string $role = 'manager'): array { return ['id'=>$id,'role'=>$role]; }
$_SERVER['REQUEST_METHOD'] = 'GET';
foreach ([actor(30), actor(31), actor(110), actor(120), actor(121), []] as $user) {
    check(!food_ticket_route_allowed($user, 'absent'), 'denied report: ' . ($user['id'] ?? 'anonymous'));
}
foreach ([[20,[2,3,4,11],['2','4','11'],'Deputy'], [50,[5,6],['5','6'],'Independent Management'], [70,[7,8],['7','8'],'Independent Unit']] as [$id,$unitIds,$codes,$label]) {
    $user = actor($id);
    $scope = food_ticket_absent_lunch_scope($user);
    $actual = $scope['unit_ids']; sort($actual);
    check(food_ticket_route_allowed($user, 'absent') && !$scope['global'] && $actual === $unitIds, "scoped route and unit IDs: $label");
    $totals = [];
    $rows = food_ticket_api_absent('2026-12-01', null, $totals, $user);
    $actual = array_column($rows,'pc'); sort($actual,SORT_NUMERIC);
    check($actual === $codes && array_unique(array_column($rows,'dep')) === [$label], "scoped rows and authoritative label: $label");
    check($totals['total_ordered_portions'] === count($unitIds) && $totals['expected_absent'] === count($codes), "scoped totals: $label");
    check(!isset($rows[0]['nat'], $rows[0]['user_id']) && !array_key_exists('user_id',$rows[0]), "redaction: $label");
}
check(food_ticket_route_allowed(actor(100,'primary_admin'),'absence-excuses'), 'primary admin can excuse');
check(!food_ticket_route_allowed(actor(200,'support_manager'),'absence-excuses'), 'support manager has no default excuse grant');
$GLOBALS['__role_permission_sets']['support_manager']['food.absence_excuses'] = true;
$GLOBALS['__role_permission_sets']['manager']['food.absence_excuses'] = true;
check(!food_ticket_route_allowed(actor(30),'absence-excuse-users'), 'stale grant cannot enable manager lookup');
check(food_ticket_route_allowed(actor(200,'support_manager'),'absence-excuse-users'), 'explicit support grant enables lookup');
check(food_ticket_route_allowed(actor(200,'support_manager'),'absent'), 'support report is independent of excuse grant');
$_SERVER['REQUEST_METHOD'] = 'POST';
check(food_ticket_route_allowed(actor(200,'support_manager'),'absence-excuses') && !food_ticket_route_allowed(actor(50),'absence-excuses'), 'excuse POST restricted');
$totals = [];
check(count(food_ticket_api_absent('2026-12-01', null, $totals, actor(100,'primary_admin'), null, true)) > 4, 'authorized day editor still loads all eligible rows');
unset($GLOBALS['__role_permission_sets']['support_manager']['food.absence_excuses']);
check(!food_ticket_route_allowed(actor(200,'support_manager'),'absence-excuses'), 'revocation disables write');
db()->exec("INSERT INTO food_orders VALUES (201,2,1,'2026-12-02','2026-11-25','lunch','active'), (202,2,1,'2026-12-03','2026-11-25','lunch','active')");
db()->exec("INSERT INTO food_monthly_prices VALUES (1,'2026-11-01',5500000)");
$rows = food_ticket_api_absent('2026-12-01','2026-12-03',$totals,actor(20));
check(array_values(array_unique(array_column($rows,'foodDate'))) === ['2026-12-01','2026-12-02'] && array_sum(array_column($rows,'amount_irr')) === 22000000 && $totals['total_ordered_portions'] === 5, 'mixed range: includes today in rows, money and totals, excludes future');
check(count(food_ticket_api_absent('2026-12-02',null,$totals,actor(20))) === 1 && $totals['expected_absent'] === 1, 'today-only report returns the pending receipt');
check(food_ticket_api_absent('2026-12-03',null,$totals,actor(20)) === [] && array_sum($totals) === 0, 'future-only report is empty');
check(count(food_ticket_api_absent('2026-12-02',null,$totals,actor(100,'primary_admin'),null,true)) === 1, 'authorized editor retains current-day access');
$GLOBALS['warning_range'] = ['from'=>'2026-12-01','to'=>'2026-12-03'];
$warning = food_ticket_absence_calendar_warning(2);
check($warning['count'] === 1 && $warning['amount'] === 5500000 && $warning['to'] === '2026-12-01', 'employee warning excludes today and future from amount, count and displayed range');
$GLOBALS['warning_range'] = ['from'=>'2026-12-02','to'=>'2026-12-03'];
check(food_ticket_absence_calendar_warning(2) === null, 'today/future warning is absent');
check(food_ticket_absence_last_closed_day('2027-01-01') === '2026-12-31', 'year boundary');
$_SERVER['REQUEST_METHOD'] = 'GET';
foreach ([actor(30,'primary_admin') + ['handling_unit_code'=>'it','is_it_agent'=>1],
          actor(30,'admin') + ['is_primary_admin'=>1], actor(200,'support_manager')] as $user) {
    check(food_ticket_route_allowed($user,'absent') && food_ticket_absent_lunch_scope($user)['global'], 'global report: ' . $user['role']);
    $globalRows = food_ticket_api_absent('2026-12-01','2026-12-03',$totals,$user);
    $labels = array_column($globalRows,'dep','pc');
    check($labels[4] === 'Deputy' && $labels[6] === 'Independent Management' && $labels[8] === 'Independent Unit', 'server labels across units: ' . $user['role']);
    check(array_values(array_unique(array_column($globalRows,'foodDate'))) === ['2026-12-01','2026-12-02'], 'global rows include today but not future: ' . $user['role']);
}
check(!food_ticket_route_allowed(actor(30,'manager') + ['handling_unit_code'=>'support'],'absent'), 'generic support-classified manager still denied');
check(!food_ticket_route_allowed(actor(200,'support_manager'),'absence-excuses'), 'global report does not grant excuse editing');
$globalReport = food_ticket_api_aggregate_report('2026-12-01','2026-12-03',actor(30,'primary_admin'));
$scopedReport = food_ticket_api_aggregate_report('2026-12-01','2026-12-03',actor(20));
$deniedReport = food_ticket_api_aggregate_report('2026-12-01','2026-12-03',actor(30));
check(count($globalReport['printed_people']) === 2 && count($globalReport['absent_people']) > 3
    && $globalReport['counts']['expected_absent'] === count($globalReport['absent_people'])
    && $globalReport['counts']['lunch_orders'] > $globalReport['counts']['absence_ordered_portions'], 'global aggregate reconciles through today');
check($scopedReport['printed_people'] === [] && count($scopedReport['absent_people']) === 4
    && $scopedReport['counts']['absence_ordered_portions'] === 5, 'scoped aggregate only exposes subtree');
check(!isset($deniedReport['absent_people'], $deniedReport['counts']['absent']) && !array_key_exists('absent_people',$deniedReport), 'aggregate absence redaction');
load_functions($root . '/food-ticket.php', ['food_ticket_absence_calendar_marks', 'food_ticket_validate_absence_warning_template']);
check(food_ticket_absence_calendar_marks(2,'2026-12-01','2026-12-03','2026-12-02') === ['2026-12-01'=>'absent','2026-12-02'=>'pending'], 'calendar: personal past absence, pending today, no future');
$GLOBALS['fixture_excuses'] = ['2026-12-01'=>[4=>['is_excused'=>true,'note'=>'private']]];
check(food_ticket_absence_calendar_marks(4,'2026-12-01','2026-12-03','2026-12-02') === ['2026-12-01'=>'excused'], 'calendar: recipient isolation and only date/status returned for an excuse');
check(food_ticket_absence_calendar_marks(2,'2026-12-03','2026-12-31','2026-12-02') === [], 'calendar: future-only month is empty');
check(food_ticket_validate_absence_warning_template('  {نام}: {تعداد}  ') === '{نام}: {تعداد}' && food_ticket_validate_absence_warning_template('  ') === '', 'warning template accepts tokens and blank default');
try { food_ticket_validate_absence_warning_template(str_repeat('غ',1201)); throw new LogicException('expected validation failure'); }
catch (RuntimeException $e) { check(true, 'warning template length is bounded'); }
db()->exec("INSERT INTO food_ticket_events (punch_date,national_code,personnel_code,user_id,print_status,meal_type,event_type) VALUES ('2026-12-02','1002','2',2,'printed','lunch','printed')");
check(food_ticket_api_absent('2026-12-02',null,$totals,actor(20)) === [] && $totals['printed_ordered_portions'] === 1, 'today pending absence clears after receipt');
db()->exec('DELETE FROM org_unit_managers WHERE unit_id=5');
check(!food_ticket_can_view_absent_lunch(actor(50)), 'removing appointment denies report');
db()->exec('DROP TABLE org_units');
check(!food_ticket_can_view_absent_lunch(actor(20)), 'org query failure denies report');
