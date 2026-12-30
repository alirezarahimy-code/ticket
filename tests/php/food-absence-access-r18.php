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
function food_order_mode(): string { return 'INTERNAL-DB'; }
function food_ticket_invoice_month_key_for_day(string $date): string { return $date; }
function food_ticket_absence_excuses(string $from, string $to, ?int $id): array { return []; }
function load_functions(string $file, array $names): void {
    $source = file_get_contents($file);
    foreach ($names as $name) {
        if (!preg_match('/^function ' . $name . '\(.*?^\}/ms', $source, $match)) throw new RuntimeException($name);
        eval($match[0]);
    }
}
load_functions($root . '/food-ticket.php', ['food_ticket_is_primary_admin', 'food_ticket_absent_lunch_scope',
    'food_ticket_can_view_absent_lunch', 'food_ticket_can_manage_absence_excuses', 'food_ticket_route_allowed', 'food_ticket_api_absent', 'food_ticket_absence_last_closed_day']);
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
db()->exec('DELETE FROM org_unit_managers WHERE unit_id=5');
check(!food_ticket_can_view_absent_lunch(actor(50)), 'removing appointment denies report');
db()->exec('DROP TABLE org_units');
check(!food_ticket_can_view_absent_lunch(actor(20)), 'org query failure denies report');
