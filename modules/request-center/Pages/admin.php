<?php
declare(strict_types=1);

// محافظ: این فایل فقط از طریق نقاط ورود معتبر (index.php هسته یا request-center.php) بارگذاری می‌شود؛ دسترسی مستقیم قطعاً ممنوع.
if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/lib/http-errors.php';
require_once dirname(__DIR__) . '/lib/html-feedback.php';

/** Primary-admin workspace for module configuration, scoped audit and operations. */
if (!user_is_primary_admin($user)) {
    request_center_error_page(403, 'دسترسی مجاز نیست', 'دسترسی به مدیریت مرکز درخواست‌ها فقط برای ادمین اصلی فعال است.');
}

$summary = $repo->workspaceSummary($user);
$adminRecentFilters = [
    'q' => trim((string) ($_GET['recent_q'] ?? $_GET['q'] ?? '')),
    'status' => valid_choice((string) ($_GET['recent_status'] ?? $_GET['status'] ?? ''), ['new', 'manager_review', 'assigned', 'in_progress', 'waiting_user', 'pending', 'resolved', 'closed', 'cancelled', 'rejected'], ''),
    'priority' => valid_choice((string) ($_GET['recent_priority'] ?? $_GET['priority'] ?? ''), ['normal', 'urgent', 'critical'], ''),
    'service_group' => valid_choice((string) ($_GET['recent_service_group'] ?? $_GET['service_group'] ?? ''), ['it', 'support'], ''),
];
$adminRecentFilters['q'] = function_exists('mb_substr')
    ? mb_substr($adminRecentFilters['q'], 0, 100, 'UTF-8')
    : substr($adminRecentFilters['q'], 0, 100);
$recent = $repo->listVisible($user, 1, 12, array_filter($adminRecentFilters, static fn ($value): bool => $value !== ''));

// The primary-admin workspace exposes a scoped operational audit trail.
// Never render event details here: they may contain internal-note or private payloads.
[$adminAuditWhere, $adminAuditParams] = ticket_scope($user);
$adminAuditQuery = db()->prepare(
    'SELECT e.id, e.event_type, e.from_status, e.to_status, e.created_at, '
    . 'u.full_name AS actor_name, t.id AS ticket_id, t.ticket_no, t.subject '
    . 'FROM ticket_events e JOIN tickets t ON t.id = e.ticket_id '
    . 'LEFT JOIN users u ON u.id = e.user_id ' . $adminAuditWhere
    . ' ORDER BY e.created_at DESC, e.id DESC LIMIT 20'
);
$adminAuditQuery->execute($adminAuditParams);
$adminAuditRows = $adminAuditQuery->fetchAll();
// Configuration changes are stored in the central audit stream, not ticket_events.
$adminConfigAuditQuery = db()->prepare(
    'SELECT a.id, a.action_code, a.created_at, a.result, u.full_name AS actor_name '
    . 'FROM activity_logs a LEFT JOIN users u ON u.id = a.user_id '
    . "WHERE a.action_code IN ('request_center_work_hours_updated', 'ola_policy_created', 'ola_policy_updated', 'rc_capacity_updated', 'rc_holiday_saved', 'rc_holiday_deleted') "
    . 'ORDER BY a.created_at DESC, a.id DESC LIMIT 20'
);
$adminConfigAuditQuery->execute();
$adminConfigAuditRows = $adminConfigAuditQuery->fetchAll(PDO::FETCH_ASSOC);
$businessHours = function_exists('sla_business_hours')
    ? sla_business_hours()
    : ['start' => 8, 'end' => 16, 'weekend' => [4, 5]];
$olaPolicies = [];
$olaPolicyAvailable = false;
$adminDepartments = db()->query('SELECT id, name FROM departments ORDER BY name, id')->fetchAll(PDO::FETCH_ASSOC);
// ظرفیت نوبت‌ها — مقادیر فعلی برای فرم «ظرفیت روزانهٔ نوبت‌ها»
$rcCapacityRows = db()->query("SELECT `key`, `value` FROM settings WHERE `key` IN ('rc.daily_capacity_assignee', 'rc.team_daily_capacity') OR `key` LIKE 'rc.team_daily_capacity_dept_%'")->fetchAll(PDO::FETCH_ASSOC);
$rcCapacityMap = [];
foreach ($rcCapacityRows as $capacityRow) {
    $rcCapacityMap[(string) $capacityRow['key']] = (string) $capacityRow['value'];
}
$rcCapacityAssignee = isset($rcCapacityMap['rc.daily_capacity_assignee']) && is_numeric(trim($rcCapacityMap['rc.daily_capacity_assignee'])) ? max(1, (int) $rcCapacityMap['rc.daily_capacity_assignee']) : 8;
$rcCapacityTeam = isset($rcCapacityMap['rc.team_daily_capacity']) && is_numeric(trim($rcCapacityMap['rc.team_daily_capacity'])) ? max(0, (int) $rcCapacityMap['rc.team_daily_capacity']) : 24;
$rcCapacityDept = [];
foreach ($rcCapacityMap as $key => $value) {
    if (preg_match('/^rc\.team_daily_capacity_dept_([0-9]+)$/', $key, $m) && is_numeric(trim($value))) {
        $rcCapacityDept[(int) $m[1]] = max(0, (int) $value);
    }
}
// تعطیلات رسمی — فهرست برای کارت مدیریت تعطیلات سمت ماژول (سراسری)
$rcHolidayRows = [];
try {
    $rcHolidayRows = db()->query("SELECT id, holiday_date, title FROM holidays WHERE is_active = 1 AND holiday_date >= CURDATE() - INTERVAL 3 MONTH ORDER BY holiday_date ASC LIMIT 60")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable) {
    $rcHolidayRows = [];
}
try {
    $olaPolicyAvailable = (bool) db()->query("SHOW TABLES LIKE 'ola_policies'")->fetchColumn();
    if ($olaPolicyAvailable) {
        $olaPolicies = db()->query(
            'SELECT p.id, p.name, p.department_id, p.priority, p.response_minutes, '
            . 'p.resolution_minutes, p.escalation_1_minutes, p.escalation_2_minutes, p.is_active, '
            . 'd.name AS department_name FROM ola_policies p '
            . 'LEFT JOIN departments d ON d.id = p.department_id '
            . 'ORDER BY p.department_id IS NULL DESC, p.department_id, p.priority, p.id'
        )->fetchAll();
    }
} catch (Throwable) {
    // The OLA policy table is optional on pre-migration installations.
    $olaPolicyAvailable = false;
    $olaPolicies = [];
}
$adminAuditLabels = [
    'created' => 'ثبت درخواست', 'assigned' => 'ارجاع', 'assignment_changed' => 'تغییر مسئول',
    'status_changed' => 'تغییر وضعیت', 'reply' => 'پاسخ', 'internal_note' => 'یادداشت داخلی',
    'claimed' => 'دریافت توسط کارشناس', 'rated' => 'ثبت رضایت',
    'supervisor_approved' => 'تأیید سوپروایزر', 'supervisor_rework' => 'بازگشت برای اصلاح',
    'supervisor_reopened' => 'بازگشایی سوپروایزر', 'ticket_rejected' => 'رد درخواست',
    'cancellation_requested' => 'درخواست لغو', 'cancellation_approved' => 'تأیید لغو',
    'cancellation_rejected' => 'رد درخواست لغو', 'auto_closed' => 'بستن خودکار',
    'bulk_status_changed' => 'تغییر گروهی وضعیت', 'priority_changed' => 'تغییر اولویت', 'due_date_changed' => 'تغییر موعد پاسخ/حل',
    'ola_policy_created' => 'ایجاد سیاست OLA', 'ola_policy_updated' => 'ویرایش سیاست OLA',
    'request_center_work_hours_updated' => 'تغییر تقویم کاری SLA/OLA',
    'rc_capacity_updated' => 'تغییر ظرفیت نوبت‌ها',
    'rc_holiday_saved' => 'ثبت/ویرایش تعطیلات', 'rc_holiday_deleted' => 'حذف تعطیل',
];
$escapeAdmin = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$adminStatusLabels = [
    'new' => 'جدید', 'manager_review' => 'در انتظار ارجاع', 'assigned' => 'ارجاع‌شده',
    'in_progress' => 'در حال انجام', 'waiting_user' => 'در انتظار پاسخ کاربر',
    'pending' => 'در انتظار پاسخ کاربر', 'resolved' => 'حل‌شده', 'closed' => 'بسته‌شده',
    'cancelled' => 'لغوشده', 'rejected' => 'ردشده',
];
$adminDateTime = static function (mixed $value): string {
    return $value ? fa_digits_text(jalali_date((string) $value)) ?: '—' : '—';
};
$adminStatusTones = [
    'new'=>'blue', 'manager_review'=>'amber', 'assigned'=>'violet', 'in_progress'=>'cyan',
    'waiting_user'=>'rose', 'pending'=>'rose', 'resolved'=>'green', 'closed'=>'slate',
    'cancelled'=>'orange', 'rejected'=>'red',
];
$adminEventTones = [
    'created'=>'blue', 'assigned'=>'violet', 'assignment_changed'=>'violet', 'claimed'=>'cyan',
    'status_changed'=>'amber', 'bulk_status_changed'=>'amber', 'priority_changed'=>'orange',
    'reply'=>'cyan', 'internal_note'=>'slate', 'rated'=>'green', 'supervisor_approved'=>'green',
    'supervisor_rework'=>'rose', 'supervisor_reopened'=>'blue', 'ticket_rejected'=>'red',
    'cancellation_requested'=>'orange', 'cancellation_approved'=>'green', 'cancellation_rejected'=>'red',
    'auto_closed'=>'slate', 'due_date_changed'=>'amber', 'sla_alert'=>'red', 'ola_alert'=>'rose',
];
// فقط مقصدهایی را نشان بده که همین حساب مجوز ورود به آن‌ها را دارد؛
 // وجود نقش primary_admin به‌تنهایی جایگزین مجوزهای مستقل صف/نظارت/گزارش نیست.
$adminLinks = [
    ['title' => 'کاتالوگ خدمات و فرم‌ها', 'description' => 'خدمات، دسته‌بندی‌ها و فیلدهای تکمیلی فرم ثبت درخواست', 'url' => 'request-center.php?page=services'],
];
if (user_can($user, 'reports.view')) {
    $adminLinks[] = ['title' => 'گزارش‌های SLA/OLA', 'description' => 'گزارش درخواست‌ها، موعدها و موارد خارج از تعهد در محدودهٔ مجاز', 'url' => 'request-center.php?page=reports'];
}
$adminLinks[] = ['title' => 'خروجی Excel تصمیمات سوپروایزر', 'description' => 'صورت‌جلسهٔ تصمیمات (تأیید نهایی، برگشت برای اصلاح، بازگشایی، رد درخواست) با فیلتر جلالی', 'url' => 'request-center.php?action=export_decisions'];
if (user_can($user, 'analytics.view')) {
    $adminLinks[] = ['title' => 'تحلیل عملکرد', 'description' => 'توزیع وضعیت، اولویت، واحدها و رضایت کارشناسان', 'url' => 'request-center.php?page=analytics'];
}
$adminLinks[] = ['title' => 'تقویم موعد کارشناسان', 'description' => 'نمای ماهانهٔ موعد SLA، پاسخ OLA و حل OLA در محدودهٔ دسترسی مدیر اصلی', 'url' => 'request-center.php?workspace=admin&calendar=1'];
if (user_can($user, 'queue.view')) {
    $adminLinks[] = ['title' => 'صف عملیاتی همه درخواست‌ها', 'description' => 'ورود به صف مجاز برای ارجاع، پیگیری و عملیات گروهی', 'url' => 'request-center.php?page=queue'];
    foreach ([
        'unassigned' => 'درخواست‌های بدون مسئول',
        'overdue' => 'درخواست‌های خارج از SLA/OLA',
        'waiting_user' => 'درخواست‌های منتظر پاسخ کاربر',
        'cancellation_requested' => 'درخواست‌های منتظر تصمیم لغو',
        'resolved' => 'درخواست‌های حل‌شده',
    ] as $queue => $label) {
        $adminLinks[] = [
            'title' => $label,
            'description' => 'بازکردن صف عملیاتی با حفظ کنترل دامنه و مجوز سمت سرور',
            'url' => 'request-center.php?page=queue&queue=' . $queue,
        ];
    }
}
if (user_can($user, 'supervisor.panel')) {
    $adminLinks[] = ['title' => 'پنل نظارت', 'description' => 'بررسی درخواست‌های حل‌شده و تصمیم‌های مدیریتی با مجوز سوپروایزر', 'url' => 'request-center.php?page=supervisor'];
}
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: private, no-store');
?>
<?php
$__rcRender = dirname(__DIR__, 3) . '/lib/render.php';
if (is_file($__rcRender)) { require_once $__rcRender; }
render_header('مدیریت مرکز درخواست‌ها', $user);
?>
<div class="rc-page rc-admin-page">
<link rel="stylesheet" href="modules/request-center/Assets/request-center.css?v=20261114rc1">
<style>
.rc-admin-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin:18px 0}
.rc-admin-stat{background:var(--white,#fffdf8);border:1px solid var(--line);border-radius:13px;padding:16px;min-width:0;min-height:94px;box-shadow:0 3px 12px rgba(65,70,44,.06)}
.rc-admin-stat:hover,.rc-admin-stat:focus-visible{border-color:var(--navy-2);text-decoration:underline}
.rc-admin-stat strong{display:block;font-size:27px;line-height:1.4;font-variant-numeric:tabular-nums}
.rc-admin-stat span{color:var(--muted);font-size:12px}
.rc-admin-layout{display:grid;grid-template-columns:minmax(0,1fr) minmax(180px,230px);gap:16px}
.rc-admin-layout>*{min-width:0}
.rc-admin-links{display:grid;gap:10px;align-content:start}
.rc-admin-link{display:block;background:var(--white,#fffdf8);border:1px solid var(--line);border-radius:12px;padding:14px 16px;text-decoration:none;transition:border-color .15s,transform .15s,box-shadow .15s}
.rc-admin-link b{display:block;margin-bottom:3px}.rc-admin-link small{color:var(--muted)}
.rc-admin-link:hover{border-color:var(--navy-2);box-shadow:0 5px 16px rgba(65,70,44,.09);transform:translateY(-1px);text-decoration:none}
.rc-admin-table{width:100%;border-collapse:collapse;min-width:620px}
.rc-admin-table th,.rc-admin-table td{padding:11px 12px;text-align:right;border-bottom:1px solid var(--line);overflow-wrap:anywhere}
.rc-admin-table th{font-size:12px;color:var(--muted);background:var(--paper);white-space:nowrap}
.rc-admin-table tbody tr:hover{background:var(--teal-light)}
.rc-admin-table td{vertical-align:middle}
.rc-admin-recent{padding:16px;min-width:0}
.rc-admin-recent .rc-admin-table{min-width:640px}
.rc-admin-scroll{overflow-x:auto;border:1px solid var(--line);border-radius:10px}
.rc-admin-scroll:focus-visible{outline:2px solid var(--teal);outline-offset:2px}
.rc-admin-recent .rc-admin-table th,.rc-admin-recent .rc-admin-table td{padding:9px 10px}
.rc-admin-table td.rc-nowrap,.rc-nowrap time{white-space:nowrap}
.rc-admin-links .rc-admin-link{padding:10px 12px;font-size:13px;line-height:1.55}
.rc-admin-badge{display:inline-block;padding:3px 8px;border-radius:999px;background:#e8edf3;color:#354458;font-size:12px;font-weight:700;white-space:nowrap}
.rc-tone-blue{background:#dbeafe;color:#1e40af}.rc-tone-amber{background:#fef3c7;color:#854d0e}
.rc-tone-violet{background:#ede9fe;color:#5b21b6}.rc-tone-cyan{background:#cffafe;color:#155e75}
.rc-tone-rose{background:#fce7f3;color:#9d174d}.rc-tone-green{background:#dcfce7;color:#166534}
.rc-tone-orange{background:#ffedd5;color:#9a3412}.rc-tone-red{background:#fee2e2;color:#991b1b}

.rc-admin-page form label{display:grid;gap:5px;min-width:150px;font-size:12px;color:var(--muted)}
.rc-admin-page form input:not([type=hidden]):not([type=checkbox]),.rc-admin-page form select,.rc-admin-page form textarea{max-width:100%;min-height:38px;padding:8px 10px;border:1px solid var(--line);border-radius:8px;background:var(--white,#fffdf8);font:inherit;font-size:12px}
.rc-admin-page form input:focus,.rc-admin-page form select:focus,.rc-admin-page form textarea:focus{outline:0;border-color:var(--navy-2);box-shadow:0 0 0 3px rgba(37,107,86,.14)}
.rc-workspace-tabs{display:flex;gap:8px;flex-wrap:wrap;margin:4px 0 14px}
.rc-workspace-tabs a{padding:7px 14px;border:1px solid var(--line);border-radius:999px;background:var(--white,#fffdf8);color:var(--muted);font-size:13px;font-weight:600;white-space:nowrap;text-decoration:none}
.rc-workspace-tabs a.active{background:var(--navy);border-color:var(--navy);color:#fff}
.heading{display:flex;align-items:center;justify-content:space-between;gap:18px;margin-bottom:20px;flex-wrap:wrap}
.heading h1{font-size:23px;margin:0;line-height:1.45;letter-spacing:-.25px}
.heading p{margin:4px 0 0;color:var(--muted)}
@media(max-width:1050px){.rc-admin-layout{grid-template-columns:1fr}}
@media(max-width:850px){.rc-admin-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.rc-admin-layout{grid-template-columns:1fr}}
@media(max-width:480px){.rc-admin-grid{grid-template-columns:1fr 1fr}.rc-admin-stat strong{font-size:22px}}
</style>
<?php if (count($workspaceOptions) > 1): ?><nav class="rc-workspace-tabs" aria-label="فضاهای کاری"><?php foreach ($workspaceOptions as $key => $label): ?><a class="<?= $key === 'admin' ? 'active' : '' ?>" href="request-center.php?workspace=<?= $escapeAdmin($key) ?>"><?= $escapeAdmin($label) ?></a><?php endforeach; ?></nav><?php endif; ?>
<?php request_center_render_flashes(); ?>
<script src="modules/request-center/Assets/request-center.js" defer></script>
<section class="heading"><div><h1>مدیریت مرکز درخواست‌ها</h1><p>نمای عملیاتی و میان‌برهای پیکربندی ماژول؛ دسترسی داده‌ها همچنان تابع سیاست دامنهٔ هسته است.</p></div><a class="button" href="request-center.php?page=new-ticket">ثبت درخواست</a></section>
<section class="rc-admin-grid" aria-label="شاخص‌های کلیدی">
<a class="rc-admin-stat" href="request-center.php?workspace=admin&amp;metric=total"><strong><?= number_format($summary['total']) ?></strong><span>کل درخواست‌های قابل مشاهده</span></a>
<a class="rc-admin-stat" href="request-center.php?workspace=admin&amp;metric=active"><strong><?= number_format($summary['active']) ?></strong><span>درخواست‌های در گردش</span></a>
<a class="rc-admin-stat" href="request-center.php?workspace=admin&amp;metric=overdue"><strong><?= number_format($summary['overdue']) ?></strong><span>خارج از SLA/OLA</span></a>
<a class="rc-admin-stat" href="request-center.php?workspace=admin&amp;metric=unassigned"><strong><?= number_format($summary['unassigned']) ?></strong><span>بدون مسئول</span></a>
<a class="rc-admin-stat" href="request-center.php?workspace=admin&amp;metric=awaiting_assignment"><strong><?= number_format($summary['awaiting_assignment']) ?></strong><span>در انتظار ارجاع</span></a>
<a class="rc-admin-stat" href="request-center.php?workspace=admin&amp;metric=awaiting_supervisor"><strong><?= number_format($summary['awaiting_supervisor']) ?></strong><span>در انتظار بررسی سوپروایزر</span></a>
<a class="rc-admin-stat" href="request-center.php?workspace=admin&amp;metric=closed"><strong><?= number_format($summary['closed']) ?></strong><span>بسته‌شده</span></a>
<a class="rc-admin-stat" href="request-center.php?workspace=admin&amp;metric=rejected"><strong><?= number_format($summary['rejected']) ?></strong><span>ردشده</span></a>
</section>
<div class="rc-admin-layout">
<section class="card rc-admin-recent" aria-labelledby="rc-admin-recent-title">
<h2 id="rc-admin-recent-title">آخرین درخواست‌های به‌روزشده</h2>
<form method="get" action="request-center.php" style="display:flex;gap:9px;flex-wrap:wrap;align-items:end;margin:12px 0 16px">
<input type="hidden" name="workspace" value="admin">
<label>جست‌وجو<input type="search" name="recent_q" maxlength="100" value="<?= $escapeAdmin($adminRecentFilters['q']) ?>" placeholder="شماره یا عنوان"></label>
<label>وضعیت<select name="recent_status"><option value="">همه وضعیت‌ها</option><?php foreach ($adminStatusLabels as $key => $label): ?><option value="<?= $escapeAdmin($key) ?>" <?= $adminRecentFilters['status'] === $key ? 'selected' : '' ?>><?= $escapeAdmin($label) ?></option><?php endforeach; ?></select></label>
<label>اولویت<select name="recent_priority"><option value="">همه اولویت‌ها</option><?php foreach (['normal' => 'عادی', 'urgent' => 'فوری', 'critical' => 'بحرانی'] as $key => $label): ?><option value="<?= $key ?>" <?= $adminRecentFilters['priority'] === $key ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></label>
<label>حوزه خدمت<select name="recent_service_group"><option value="">همه حوزه‌ها</option><option value="it" <?= $adminRecentFilters['service_group'] === 'it' ? 'selected' : '' ?>>فناوری اطلاعات</option><option value="support" <?= $adminRecentFilters['service_group'] === 'support' ? 'selected' : '' ?>>پشتیبانی</option></select></label>
<button class="button" type="submit">جست‌وجو</button><a class="button secondary" href="request-center.php?workspace=admin">پاک‌کردن</a>
</form>
<?php if (!$recent['rows']): ?><p class="muted">درخواستی در محدودهٔ دسترسی وجود ندارد.</p><?php else: ?>
<div class="rc-admin-scroll" tabindex="0" role="region" aria-labelledby="rc-admin-recent-title"><table class="rc-admin-table"><thead><tr><th>درخواست</th><th>مسئول</th><th>وضعیت</th><th>آخرین به‌روزرسانی</th><th>موعد SLA</th></tr></thead><tbody>
<?php foreach ($recent['rows'] as $row): ?>
<tr><td><a href="request-center.php?<?= $escapeAdmin(http_build_query(array_merge(['page' => 'ticket', 'id' => (int) $row['id'], 'workspace' => 'admin'], $adminRecentFilters))) ?>"><?= $escapeAdmin($row['ticket_no'] ?: ('#' . $row['id'])) ?> · <?= $escapeAdmin($row['subject']) ?></a></td><td><?= $escapeAdmin($row['assignee_name'] ?: 'بدون مسئول') ?></td><td><span class="rc-admin-badge rc-tone-<?= $adminStatusTones[$row['status']] ?? 'slate' ?>"><?= $escapeAdmin($adminStatusLabels[(string) $row['status']] ?? $row['status']) ?></span></td><td class="rc-nowrap"><bdi dir="ltr"><?= $escapeAdmin($adminDateTime($row['updated_at'])) ?></bdi></td><td class="rc-nowrap"><bdi dir="ltr"><?= $escapeAdmin($adminDateTime($row['due_at'])) ?></bdi></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</section>
<aside class="rc-admin-links" aria-label="مدیریت و گزارش‌ها">
<?php foreach ($adminLinks as $link): ?><a class="rc-admin-link" href="<?= $escapeAdmin($link['url']) ?>"><b><?= $escapeAdmin($link['title']) ?></b><small><?= $escapeAdmin($link['description']) ?></small></a><?php endforeach; ?>
</aside>
</div>
<section class="card" id="sla-work-hours" style="padding:16px;margin-top:18px">
<h2>تقویم کاری محاسبه SLA/OLA</h2>
<p class="muted">این ساعت‌ها و روزهای تعطیل مبنای محاسبهٔ مهلت‌های کاری هستند. تغییر آن‌ها موعدهای ذخیره‌شدهٔ درخواست‌های موجود را بازنویسی نمی‌کند.</p>
<form method="post" class="rc-admin-link" style="display:flex;gap:14px;flex-wrap:wrap;align-items:end">
<?= csrf_field() ?><input type="hidden" name="action" value="save_rc_work_hours">
<label>ساعت شروع<input type="number" min="0" max="23" name="work_start_hour" required value="<?= (int) $businessHours['start'] ?>"></label>
<label>ساعت پایان<input type="number" min="1" max="24" name="work_end_hour" required value="<?= (int) $businessHours['end'] ?>"></label>
<fieldset style="border:1px solid #e4eaf1;border-radius:9px;padding:8px 12px"><legend>روزهای تعطیل هفتگی</legend>
<div class="rc-weekday-row">
<?php foreach ([6 => 'شنبه', 7 => 'یکشنبه', 1 => 'دوشنبه', 2 => 'سه‌شنبه', 3 => 'چهارشنبه', 4 => 'پنجشنبه', 5 => 'جمعه'] as $day => $label): ?>
<label class="rc-weekday-item"><input type="checkbox" name="weekend_days[]" value="<?= $day ?>" <?= in_array($day, $businessHours['weekend'], true) ? 'checked' : '' ?>><?= $label ?></label>
<?php endforeach; ?>
</div>
</fieldset>
<button class="button" type="submit">ذخیره تقویم کاری</button>
</form>
</section>
<section class="card" id="rc-capacity" style="padding:16px;margin-top:18px">
<h2>ظرفیت روزانهٔ نوبت‌ها</h2>
<p class="muted">سقف تعداد نوبت هر کارشناس در یک روز و سقف تجمعی هر تیم. تغییر این اعداد فقط برای ثبت نوبت‌های بعدی اعمال می‌شود؛ نوبت‌های ثبت‌شده دست‌نخورده می‌مانند. سقف تیم را می‌توانید برای هر واحد سازمانی جدا تنظیم کنید (خالی یعنی ارث‌بری از سقف سراسری؛ صفر یعنی غیرفعال).</p>
<form method="post" class="rc-admin-link" style="display:flex;gap:14px;flex-wrap:wrap;align-items:end">
<?= csrf_field() ?><input type="hidden" name="action" value="save_rc_capacity">
<label>سقف روزانهٔ هر کارشناس<input type="number" min="1" max="100" name="assignee_cap" required value="<?= (int) $rcCapacityAssignee ?>"></label>
<label>سقف تجمعی تیم (سراسری؛ صفر = غیرفعال)<input type="number" min="0" max="500" name="team_cap" required value="<?= (int) $rcCapacityTeam ?>"></label>
<?php if ($adminDepartments): ?><fieldset style="border:1px solid #e4eaf1;border-radius:9px;padding:8px 12px"><legend>استثنای واحدهای سازمانی</legend>
<?php foreach ($adminDepartments as $department): ?>
<label style="display:inline-flex;gap:6px;align-items:center;margin:4px 8px"><?= $escapeAdmin($department['name']) ?> <input type="number" min="0" max="500" name="dept_cap[<?= (int) $department['id'] ?>]" value="<?= isset($rcCapacityDept[(int) $department['id']]) ? (int) $rcCapacityDept[(int) $department['id']] : '' ?>" placeholder="ارث‌بری" style="width:95px"></label>
<?php endforeach; ?>
</fieldset><?php endif; ?>
<button class="button" type="submit">ذخیره ظرفیت‌ها</button>
</form>
</section>
<section class="card" id="rc-holidays" style="padding:16px;margin-top:18px">
<h2>تعطیلات رسمی <span style="font-size:12px;color:#b91c1c;font-weight:400">(سراسری)</span></h2>
<p class="muted">این تعطیلات در کل سامانه اعمال می‌شود: موعدهای SLA/OLA، وضعیت نوبت‌ها در مرکز درخواست‌ها و سایر ماژول‌ها. برای تقویم سالانه و ورود گروهی CSV/ICS به <a href="index.php?page=holidays">تابلوی تعطیلات اصلی</a> بروید.</p>
<form method="post" class="rc-admin-link" style="display:flex;gap:12px;flex-wrap:wrap;align-items:end;margin-bottom:12px">
<?= csrf_field() ?><input type="hidden" name="action" value="rc_holiday_save">
<label>تاریخ جلالی<div class="jalali-picker" data-jalali-picker><input name="holiday_date" required autocomplete="off" placeholder="1405/01/01" style="width:130px"><button type="button" class="calendar-trigger" aria-label="بازکردن تقویم">▦</button><div class="jalali-calendar" hidden></div></div></label>
<label>عنوان تعطیلی<input name="holiday_title" required maxlength="190" placeholder="نوروز" style="min-width:180px"></label>
<button class="button" type="submit">ذخیره تعطیل</button>
</form>
<?php if (!$rcHolidayRows): ?><p class="muted">تعطیلی فعالی از سه ماه گذشته به‌بعد ثبت نشده است.</p><?php else: ?>
<div style="overflow-x:auto"><table class="rc-admin-table"><thead><tr><th>تاریخ</th><th>عنوان</th><th></th></tr></thead><tbody>
<?php foreach ($rcHolidayRows as $rcHolidayRow): ?>
<tr>
<td><?= $escapeAdmin(jalali_date((string) $rcHolidayRow['holiday_date'], false)) ?></td>
<td><?= $escapeAdmin($rcHolidayRow['title']) ?></td>
<td><form method="post" data-confirm="این تعطیل حذف شود؟ موعدهای SLA جدید دیگر این روز را حساب نمی‌کنند." style="margin:0"><?= csrf_field() ?><input type="hidden" name="action" value="rc_holiday_delete"><input type="hidden" name="holiday_id" value="<?= (int) $rcHolidayRow['id'] ?>"><button class="mini-button danger" type="submit">حذف</button></form></td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</section>
<section class="card" id="ola-policies" style="padding:16px;margin-top:18px">
<h2>سیاست‌های OLA</h2>
<p class="muted">این تنظیمات مهلت پاسخ، حل و پله‌های ارجاع را برای درخواست‌های جدید و محاسبه‌های مجدد بعدی تعیین می‌کند؛ تغییر سیاست، موعد ثبت‌شدهٔ درخواست‌های موجود را بی‌صدا بازنویسی نمی‌کند.</p>
<?php if ($olaPolicyAvailable): ?>
<form method="post" class="rc-admin-link" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;align-items:end;margin-bottom:14px">
<?= csrf_field() ?><input type="hidden" name="action" value="create_ola_policy">
<label>نام سیاست جدید<input name="policy_name" required maxlength="190" placeholder="نام قابل تشخیص سیاست"></label>
<label>حوزه سازمانی<select name="department_id"><option value="0">سراسری</option><?php foreach ($adminDepartments as $department): ?><option value="<?= (int) $department['id'] ?>"><?= $escapeAdmin($department['name']) ?></option><?php endforeach; ?></select></label>
<label>اولویت<select name="priority" required><option value="">انتخاب اولویت</option><?php foreach (['critical' => 'بحرانی', 'urgent' => 'فوری', 'normal' => 'عادی'] as $key => $label): ?><option value="<?= $key ?>"><?= $label ?></option><?php endforeach; ?></select></label>
<label>مهلت پاسخ (دقیقه)<input type="number" min="1" max="525600" name="response_minutes" required></label>
<label>مهلت حل (دقیقه)<input type="number" min="1" max="525600" name="resolution_minutes" required></label>
<label>ارجاع اول (دقیقه)<input type="number" min="1" max="525600" name="escalation_1_minutes" required></label>
<label>ارجاع دوم (دقیقه)<input type="number" min="1" max="525600" name="escalation_2_minutes" required></label>
<label class="check-label"><input type="checkbox" name="is_active" value="1"> فعال‌سازی پس از ایجاد</label>
<button class="button" type="submit">ایجاد سیاست OLA</button>
<small class="muted">سیاست جدید به‌صورت پیش‌فرض غیرفعال ساخته می‌شود. فعال‌سازی فقط در صورت نبود سیاست فعال هم‌حوزه و هم‌اولویت مجاز است.</small>
</form>
<?php endif; ?>
<?php if (!$olaPolicyAvailable): ?><p class="muted">جدول سیاست OLA در این نصب موجود نیست؛ این بخش بدون تغییر Schema غیرفعال است.</p>
<?php elseif (!$olaPolicies): ?><p class="muted">هنوز سیاستی ثبت نشده است؛ می‌توانید از فرم بالا سیاست موردنیاز سازمان را تعریف کنید.</p>
<?php else: ?>
<div class="rc-admin-links">
<?php foreach ($olaPolicies as $policy): ?>
<form method="post" class="rc-admin-link" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;align-items:end">
<?= csrf_field() ?><input type="hidden" name="action" value="update_ola_policy"><input type="hidden" name="policy_id" value="<?= (int) $policy['id'] ?>">
<label>نام سیاست<input name="policy_name" required maxlength="190" value="<?= $escapeAdmin($policy['name']) ?>"></label>
<label>حوزه سازمانی<select name="department_id"><option value="0">سراسری</option><?php foreach ($adminDepartments as $department): ?><option value="<?= (int) $department['id'] ?>" <?= (int) ($policy['department_id'] ?? 0) === (int) $department['id'] ? 'selected' : '' ?>><?= $escapeAdmin($department['name']) ?></option><?php endforeach; ?></select></label>
<label>اولویت<select name="priority"><?php foreach (['critical' => 'بحرانی', 'urgent' => 'فوری', 'normal' => 'عادی'] as $key => $label): ?><option value="<?= $key ?>" <?= $policy['priority'] === $key ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></label>
<label>مهلت پاسخ (دقیقه)<input type="number" min="1" max="525600" name="response_minutes" required value="<?= (int) $policy['response_minutes'] ?>"></label>
<label>مهلت حل (دقیقه)<input type="number" min="1" max="525600" name="resolution_minutes" required value="<?= (int) $policy['resolution_minutes'] ?>"></label>
<label>ارجاع اول (دقیقه)<input type="number" min="1" max="525600" name="escalation_1_minutes" required value="<?= (int) $policy['escalation_1_minutes'] ?>"></label>
<label>ارجاع دوم (دقیقه)<input type="number" min="1" max="525600" name="escalation_2_minutes" required value="<?= (int) $policy['escalation_2_minutes'] ?>"></label>
<label class="check-label"><input type="checkbox" name="is_active" value="1" <?= (int) $policy['is_active'] === 1 ? 'checked' : '' ?>> فعال</label>
<button class="button" type="submit">ذخیره سیاست</button>
</form>
<?php endforeach; ?>
</div>
<?php endif; ?>
</section>
<section class="card" style="padding:16px;margin-top:18px" aria-labelledby="rc-admin-audit-title">
<h2 id="rc-admin-audit-title">آخرین رویدادهای عملیاتی</h2>
<p class="muted">فقط رخدادهای درخواست‌های قابل مشاهده در دامنهٔ دسترسی این حساب نمایش داده می‌شود. محتوای پیام‌ها و جزئیات یادداشت‌های داخلی در این فهرست بارگذاری یا افشا نمی‌شود.</p>
<?php if (!$adminAuditRows): ?><p class="muted">رخداد قابل نمایشی وجود ندارد.</p><?php else: ?>
<div style="overflow-x:auto"><table class="rc-admin-table"><thead><tr><th>زمان</th><th>درخواست</th><th>رخداد</th><th>عامل</th><th>تغییر وضعیت</th></tr></thead><tbody>
<?php foreach ($adminAuditRows as $event): ?>
<tr>
<td class="rc-nowrap"><bdi dir="ltr"><?= $escapeAdmin($adminDateTime($event['created_at'])) ?></bdi></td>
<td><a href="request-center.php?page=ticket&amp;id=<?= (int) $event['ticket_id'] ?>&amp;workspace=admin"><?= $escapeAdmin($event['ticket_no'] ?: ('#' . $event['ticket_id'])) ?> · <?= $escapeAdmin($event['subject']) ?></a></td>
<td><span class="rc-admin-badge rc-tone-<?= $adminEventTones[$event['event_type']] ?? 'slate' ?>"><?= $escapeAdmin($adminAuditLabels[(string) $event['event_type']] ?? $event['event_type']) ?></span></td>
<td><?= $escapeAdmin($event['actor_name'] ?: 'سامانه') ?></td>
<td><?= $escapeAdmin(($adminStatusLabels[$event['from_status']] ?? $event['from_status']) ?: '—') ?> ← <?= $escapeAdmin(($adminStatusLabels[$event['to_status']] ?? $event['to_status']) ?: '—') ?></td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</section>
<section class="card" style="padding:16px;margin-top:18px" aria-labelledby="rc-admin-config-audit-title">
<h2 id="rc-admin-config-audit-title">آخرین تغییرات پیکربندی مرکز درخواست‌ها</h2>
<p class="muted">تغییرات تقویم کاری و سیاست‌های OLA از دفتر ثبت مرکزی خوانده می‌شوند؛ جزئیات فنی یا داده‌های حساس در این فهرست نمایش داده نمی‌شود.</p>
<?php if (!$adminConfigAuditRows): ?><p class="muted">تغییر پیکربندی ثبت‌شده‌ای وجود ندارد.</p><?php else: ?>
<div style="overflow-x:auto"><table class="rc-admin-table"><thead><tr><th>زمان</th><th>عملیات</th><th>عامل</th><th>نتیجه</th></tr></thead><tbody>
<?php foreach ($adminConfigAuditRows as $event): ?>
<tr>
<td class="rc-nowrap"><bdi dir="ltr"><?= $escapeAdmin($adminDateTime($event['created_at'])) ?></bdi></td>
<td><?= $escapeAdmin($adminAuditLabels[(string) $event['action_code']] ?? $event['action_code']) ?></td>
<td><?= $escapeAdmin($event['actor_name'] ?: 'سامانه') ?></td>
<td><?= $escapeAdmin(['success' => 'موفق', 'failure' => 'ناموفق', 'denied' => 'ردشده', 'unknown' => 'نامشخص'][(string) $event['result']] ?? $event['result']) ?></td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</section>
<script id="rc-admin-config-interactions" nonce="<?= e(csp_nonce()) ?>">
(function(){
 var hours=document.querySelector('form input[name="action"][value="save_rc_work_hours"]');
 if(hours){
  var form=hours.closest("form"),start=form.querySelector("[name=work_start_hour]"),end=form.querySelector("[name=work_end_hour]");
  form.addEventListener("submit",function(event){
   var a=Number(start.value),b=Number(end.value);
   if(!Number.isInteger(a)||!Number.isInteger(b)||a<0||a>23||b<1||b>24||a>=b){
    event.preventDefault();end.setCustomValidity("ساعت پایان باید از ساعت شروع بیشتر باشد.");end.reportValidity();end.focus();return;
   }
   end.setCustomValidity("");
  });
  [start,end].forEach(function(input){input.addEventListener("input",function(){end.setCustomValidity("");});});
 }
 document.querySelectorAll('form input[name="action"][value="create_ola_policy"],form input[name="action"][value="update_ola_policy"]').forEach(function(marker){
  var form=marker.closest("form"),fields=["response_minutes","resolution_minutes","escalation_1_minutes","escalation_2_minutes"].map(function(name){return form.querySelector('[name="'+name+'"]');});
  form.addEventListener("submit",function(event){
   var values=fields.map(function(field){return Number(field.value);});
   var valid=values.every(function(value){return Number.isInteger(value)&&value>0&&value<=525600;});
   if(valid)valid=values[0]<=values[1]&&values[2]<values[3]&&values[3]<=values[1];
   if(!valid){
    event.preventDefault();
    fields[0].setCustomValidity("مهلت‌ها باید معتبر باشند: پاسخ حداکثر تا حل، ارجاع اول پیش از ارجاع دوم و ارجاع دوم حداکثر تا مهلت حل.");
    fields[0].reportValidity();fields[0].focus();return;
   }
   fields[0].setCustomValidity("");
  });
  fields.forEach(function(field){field.addEventListener("input",function(){fields[0].setCustomValidity("");});});
 });
 document.querySelectorAll('form[method="post"]').forEach(function(form){
  if(form.classList.contains("rc-admin-link")&&form.querySelector('[name="action"][value^="save_rc_"],[name="action"][value^="create_ola"],[name="action"][value^="update_ola"]')){
   form.addEventListener("submit",function(event){if(!form.reportValidity()){event.preventDefault();return;}var button=form.querySelector('button[type="submit"]');if(button){button.disabled=true;button.textContent="در حال ذخیره…";}});
  }
 });
})();
</script>
</div>
<?php render_footer(); ?>
