<?php
declare(strict_types=1);
define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/lib/fa-digits.php';
require APP_ROOT . '/lib/tickets-sla.php';
require APP_ROOT . '/modules/request-center/lib/ticket-table.php';
require APP_ROOT . '/modules/request-center/lib/governance.php';
function cfg($key, $default) { return $default; }
function e($value) { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function check($value, $label) { if (!$value) throw new RuntimeException($label); echo "OK $label\n"; }
date_default_timezone_set('Asia/Tehran');
$stamp = '2025-03-21 14:32:00';
$rows = [];
foreach (['new','manager_review','assigned','in_progress','waiting_user','pending','resolved','closed','cancelled','rejected'] as $i=>$status) {
    $rows[] = ['id'=>$i+1,'ticket_no'=>'RC-'.($i+1),'subject'=>'درخواست آزمایشی <نمونه>', 'assignee_name'=>$i === 0 ? null : 'مسئول تست', 'status'=>$status,'created_at'=>$stamp,'updated_at'=>$stamp,'due_at'=>null];
}
ob_start();
rc_render_ticket_table($rows, ['workspace'=>'agent','agent_view'=>'team','metric'=>'active','p'=>2], 'جدول آزمایشی');
$html = ob_get_clean();
if (in_array('--html', $argv, true)) { echo $html; exit; }
check(substr_count($html,'scope="col"') === 7, 'seven column headers');
check(preg_match_all('/rc-ticket-tone-([a-z]+)/', $html, $m) === 10 && count(array_unique($m[1])) === 10, 'ten distinct status colors');
check(str_contains($html,'۱۴۰۴/۰۱/۰۱ ۱۴:۳۲') && !str_contains($html,'2025-03-21'), 'no Gregorian dates in table output');
check(str_contains($html,'agent_view=team&amp;metric=active&amp;p=2') && str_contains($html,'&lt;نمونه&gt;'), 'escaped rows and preserved filter context');
check(rc_display_datetime(null) === '—' && rc_display_datetime('0000-00-00') === '—', 'empty dates');
check(gov_parse_datetime(gov_datetime_input($stamp)) === $stamp, 'Jalali schedule round trip');
check(gov_parse_datetime('۱۴۰۴/۰۱/۰۱ ۲۴:۰۰') === null && gov_parse_datetime('۱۴۰۴/۰۷/۳۱ ۱۴:۳۲') === null, 'invalid date and time rejected');
check(gov_parse_datetime('2025-03-21T14:32') === $stamp, 'legacy machine input still accepted');
