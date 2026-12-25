<?php
declare(strict_types=1);

if (!defined("APP_ROOT")) { http_response_code(404); exit; }
// Included only after the workspace and schema checks in Pages/index.php.
$metric = $_GET['metric'] ?? null;
$metricTitles = [
    'total' => 'همهٔ درخواست‌ها', 'active' => 'درخواست‌های در گردش',
    'overdue' => 'خارج از SLA/OLA', 'unassigned' => 'بدون مسئول',
    'awaiting_assignment' => 'در انتظار ارجاع', 'awaiting_supervisor' => 'در انتظار بررسی سوپروایزر',
    'waiting_user' => 'در انتظار پاسخ کاربر', 'due_soon' => 'موعد در ۲۴ ساعت آینده',
    'closed' => 'بسته‌شده', 'rejected' => 'ردشده',
];
$workspaceMetrics = [
    'requester' => ['total', 'active', 'waiting_user', 'awaiting_supervisor'],
    'agent' => ['total', 'active', 'overdue', 'due_soon'],
    'supervisor' => ['total', 'active', 'overdue', 'awaiting_supervisor', 'unassigned', 'awaiting_assignment', 'waiting_user', 'due_soon', 'rejected'],
    'admin' => ['total', 'active', 'overdue', 'unassigned', 'awaiting_assignment', 'awaiting_supervisor', 'closed', 'rejected'],
];
if (!is_string($metric) || !in_array($metric, $workspaceMetrics[$workspace] ?? [], true)) {
    return;
}
$filters = ['workspace_metric' => $metric];
if ($workspace === 'requester') {
    $filters['requester_id'] = (int) $user['id'];
} elseif ($workspace === 'agent' && $agentView === 'mine') {
    $filters['assigned_to'] = (int) $user['id'];
}
$metricPage = min(100000, max(1, (int) ($_GET['p'] ?? 1)));
$result = $repo->listVisible($user, $metricPage, 50, $filters);
$lastPage = max(1, (int) ceil($result['total'] / 50));
$metricUrl = $workspaceUrl . '&metric=' . rawurlencode($metric);
if ($metricPage > $lastPage) {
    redirect($metricUrl . '&p=' . $lastPage);
}
header("X-Content-Type-Options: nosniff");
header("Referrer-Policy: same-origin");
header("Cache-Control: private, no-store");
require_once dirname(__DIR__, 3) . '/lib/render.php';
render_header($metricTitles[$metric], $user);
?>
<section class="page-heading">
    <div><h1><?= $escape($metricTitles[$metric]) ?></h1><p><?= fa_digits_text(number_format($result['total'])) ?> درخواست در محدودهٔ دسترسی شما</p></div>
    <a class="button secondary" href="<?= $escape($workspaceUrl) ?>">بازگشت به فضای کاری</a>
</section>
<section class="card" style="padding:16px">
<?php if (!$result['rows']): ?><p class="muted">درخواستی برای نمایش وجود ندارد.</p><?php endif; ?>
<?php foreach ($result['rows'] as $row): ?>
    <p><a href="<?= $escape('request-center.php?' . http_build_query(['page'=>'ticket', 'id'=>(int) $row['id'], 'workspace'=>$workspace, 'agent_view'=>$agentView])) ?>"><strong><?= $escape($row['ticket_no'] ?: ('#' . $row['id'])) ?></strong> · <?= $escape($row['subject']) ?></a> — <?= $escape($statusLabels[$row['status']] ?? $row['status']) ?></p>
<?php endforeach; ?>
<?php if ($lastPage > 1): ?><nav aria-label="صفحه‌بندی درخواست‌ها">
    <?php if ($metricPage > 1): ?><a class="button secondary" href="<?= $escape($metricUrl . '&p=' . ($metricPage - 1)) ?>">قبلی</a><?php endif; ?>
    <span><?= fa_digits_text((string) $metricPage) ?> از <?= fa_digits_text((string) $lastPage) ?></span>
    <?php if ($metricPage < $lastPage): ?><a class="button secondary" href="<?= $escape($metricUrl . '&p=' . ($metricPage + 1)) ?>">بعدی</a><?php endif; ?>
</nav><?php endif; ?>
</section>
<?php render_footer(); exit;
