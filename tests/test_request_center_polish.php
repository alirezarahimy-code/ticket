<?php
declare(strict_types=1);
// Deterministic scope/count fixture. SQLite substitutes the two MySQL clock expressions.
define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/lib/notify-users.php';
require APP_ROOT . '/lib/fa-digits.php';
require APP_ROOT . '/lib/tickets-sla.php';
require APP_ROOT . '/modules/request-center/RequestCenterRepository.php';
function check($ok, $label) { if (!$ok) throw new RuntimeException($label); echo "OK $label\n"; }
function ticket_scope(array $user, string $alias): array { return ["WHERE $alias.service_group = ?", [$user['group']]]; }
final class ClockFixturePDO extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false {
        return parent::prepare(str_replace(['DATE_ADD(NOW(), INTERVAL 24 HOUR)','NOW()'], ["'2026-12-07 10:00:00'","'2026-12-06 10:00:00'"], $query), $options);
    }
}
$db = new ClockFixturePDO('sqlite::memory:');
$db->exec('CREATE TABLE users(id INTEGER,full_name); INSERT INTO users VALUES(1,"One"),(2,"Two"); CREATE TABLE departments(id,name);
CREATE TABLE tickets(id INTEGER,ticket_no,subject,status,priority,service_group,ticket_type,created_at,updated_at,due_at,first_response_at,ola_response_due_at,ola_due_at,ola_escalation_1_at,ola_escalation_2_at,sla_paused_at,requester_id INTEGER,assigned_to INTEGER,department_id)');
$insert = $db->prepare('INSERT INTO tickets VALUES(?,?,?, ?,"normal",?,"request","2026-12-01","2026-12-05",?,NULL,NULL,?,NULL,NULL,?,?,?,NULL)');
foreach ([
    [1,'new','it','2026-12-06 09:00:00',null,null,1,null],
    [2,'manager_review','it','2026-12-06 12:00:00',null,null,1,2],
    [3,'pending','it',null,'2026-12-06 09:00:00',null,1,2],
    [4,'waiting_user','it','2026-12-06 09:00:00',null,'2026-12-06 08:00:00',2,2],
    [5,'closed','it',null,null,null,1,2],
    [6,'resolved','it',null,null,null,1,2],
    [7,'rejected','it',null,null,null,1,2],
    [8,'new','support','2026-12-06 08:00:00',null,null,1,2],
] as [$id,$status,$group,$due,$ola,$paused,$requester,$assignee]) {
    $insert->execute([$id,"T-$id","Ticket $id",$status,$group,$due,$ola,$paused,$requester,$assignee]);
}
$repo = new RequestCenterRepository($db);
$user = ['group'=>'it'];
foreach ([[],['requester_id'=>1],['assigned_to'=>2]] as $filters) {
    $summary = $repo->workspaceSummary($user,$filters);
    foreach ($summary as $metric=>$count) {
        $result = $repo->listVisible($user, 1, 50, $filters + ['workspace_metric'=>$metric]);
        check($result['total'] === $count && count($result['rows']) === $count && !in_array(8,array_column($result['rows'],'id'),true), "$metric parity and scope " . json_encode($filters));
    }
}
check($repo->workspaceSummary($user)['overdue'] === 2 && $repo->workspaceSummary($user)['due_soon'] === 1, 'SLA/OLA and paused deadlines');
check(notification_target_url(['ticket_id'=>37]) === 'request-center.php?page=ticket&id=37', 'ticket notification route');
check(notification_target_url(['notification_type'=>'food_cancel_request']) === 'index.php?page=dashboard#food-cancel-requests', 'food notification route unchanged');
check(notification_target_url(['notification_type'=>'system_health_alert']) === 'index.php?page=system-health', 'system health notification route');
check(notification_target_url([]) === 'index.php?page=notifications', 'unlinked notification fallback');
date_default_timezone_set('Asia/Tehran');
check(fa_digits_text(jalali_date('2025-03-21 14:32:00')) === '۱۴۰۴/۰۱/۰۱ ۱۴:۳۲', 'Jalali date with local time and Persian digits');
