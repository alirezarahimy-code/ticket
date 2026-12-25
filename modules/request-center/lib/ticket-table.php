<?php
declare(strict_types=1);

function rc_display_datetime(mixed $value, bool $withTime = true): string
{
    $raw = trim((string) $value);
    if ($raw === '' || str_starts_with($raw, '0000-00-00')) {
        return '—';
    }
    $date = jalali_date($raw, $withTime);
    return $date === '' ? '—' : fa_digits_text($date);
}

/** Render already-scoped rows. This view does not fetch or filter records. */
function rc_render_ticket_table(array $rows, array $context, string $label): void
{
    $statuses = [
        'new'=>['جدید','blue'], 'manager_review'=>['در انتظار ارجاع','amber'],
        'assigned'=>['ارجاع‌شده','violet'], 'in_progress'=>['در حال انجام','cyan'],
        'waiting_user'=>['در انتظار پاسخ کاربر','rose'], 'pending'=>['در انتظار پاسخ','purple'],
        'resolved'=>['حل‌شده','green'], 'closed'=>['بسته‌شده','slate'],
        'cancelled'=>['لغوشده','orange'], 'rejected'=>['ردشده','red'],
    ];
    ?>
    <div class="rc-ticket-list-scroll" tabindex="0" role="region" aria-label="<?= e($label) ?>">
        <table class="rc-ticket-list">
            <thead><tr>
                <th scope="col">شماره درخواست</th><th scope="col">درخواست</th><th scope="col">مسئول</th>
                <th scope="col">وضعیت</th><th scope="col">تاریخ ثبت</th>
                <th scope="col">آخرین به‌روزرسانی</th><th scope="col">موعد SLA</th>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $row):
                $status = (string) ($row['status'] ?? '');
                [$statusLabel, $tone] = $statuses[$status] ?? [$status ?: 'نامشخص', 'slate'];
                $id = (int) $row['id'];
                $url = 'request-center.php?' . http_build_query(['page'=>'ticket', 'id'=>$id] + $context);
            ?>
                <tr>
                    <td class="rc-ticket-number"><bdi><?= e(fa_digits_text((string) ($row['ticket_no'] ?: '#' . $id))) ?></bdi></td>
                    <th scope="row"><a href="<?= e($url) ?>"><?= e($row['subject']) ?></a></th>
                    <td><?= e($row['assignee_name'] ?: 'بدون مسئول') ?></td>
                    <td><span class="rc-ticket-badge rc-ticket-tone-<?= $tone ?>"><?= e($statusLabel) ?></span></td>
                    <?php foreach (['created_at', 'updated_at', 'due_at'] as $key): ?>
                        <td class="rc-ticket-date"><bdi dir="ltr"><?= e(rc_display_datetime($row[$key] ?? null)) ?></bdi></td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
}
