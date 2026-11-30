<?php
declare(strict_types=1);

/**
 * Independent Hardware Inventory read-only workspace.
 * Mutations and agent credentials are intentionally handled by CLI/API, not browser forms.
 */
function hardware_inventory_render_page(array $user): never
{
    $viewer = require_permission('assets.view');
    if (!is_global_ticket_role((string) ($viewer['role'] ?? '')) && user_service_group($viewer) !== 'it') {
        security_log_access_denied($viewer, 'hardware_inventory.scope.it', 'hardware-inventory');
        http_response_code(403);
        exit('این بخش فقط برای مدیران سامانه و کاربران مجاز حوزه IT قابل دسترسی است.');
    }

    $agents = [];
    $selected = null;
    $snapshot = null;
    $schemaReady = true;
    try {
        $agents = db()->query(
            'SELECT a.*, (SELECT COUNT(*) FROM hardware_inventory_snapshots s WHERE s.agent_id=a.id) AS snapshot_count,
             (SELECT MAX(s.captured_at) FROM hardware_inventory_snapshots s WHERE s.agent_id=a.id) AS last_snapshot_at
             FROM hardware_inventory_agents a ORDER BY a.hostname, a.agent_uuid'
        )->fetchAll(PDO::FETCH_ASSOC);
        $selectedId = max(0, (int) ($_GET['id'] ?? 0));
        if ($selectedId > 0) {
            $q = db()->prepare('SELECT * FROM hardware_inventory_agents WHERE id=? LIMIT 1');
            $q->execute([$selectedId]);
            $selected = $q->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($selected) {
                $s = db()->prepare('SELECT * FROM hardware_inventory_snapshots WHERE agent_id=? ORDER BY captured_at DESC,id DESC LIMIT 1');
                $s->execute([$selectedId]);
                $snapshot = $s->fetch(PDO::FETCH_ASSOC) ?: null;
            }
        }
    } catch (PDOException $e) {
        $schemaReady = false;
    }

    render_header('Inventory مستقل', $viewer);
    echo '<section class="page-heading"><div><span class="eyebrow">HARDWARE INVENTORY</span><h1>شناسنامه سخت‌افزاری مستقل</h1><p>وضعیت Agentهای ویندوز، آخرین برداشت و تاریخچهٔ دریافت‌شده از صف آفلاین.</p></div></section>';
    if (!$schemaReady) {
        echo '<section class="card" style="padding:20px"><h2>ساختار ماژول هنوز نصب نشده است</h2><p>پس از پشتیبان‌گیری، migration شماره 043 را روی پایگاه‌داده اجرا کنید. این ماژول جداول مستقل دارد و جدول قدیمی assets را تغییر نمی‌دهد.</p></section>';
    } else {
        echo '<section class="stats-grid"><article class="stat-card"><span>Agent ثبت‌شده</span><strong>' . count($agents) . '</strong></article><article class="stat-card"><span>Agent فعال</span><strong>' . count(array_filter($agents, static fn(array $a): bool => (int) $a['is_enabled'] === 1)) . '</strong></article><article class="stat-card"><span>برداشت دریافت‌شده</span><strong>' . array_sum(array_map(static fn(array $a): int => (int) $a['snapshot_count'], $agents)) . '</strong></article></section>';
        echo '<section class="card ticket-table"><div class="table-header"><span>نام دستگاه</span><span>شناسه / برچسب</span><span>وضعیت</span><span>آخرین دریافت</span><span>برداشت‌ها</span></div>';
        foreach ($agents as $agent) {
            $label = trim((string) ($agent['hostname'] ?? '')) ?: (string) $agent['agent_uuid'];
            echo '<a class="table-row" href="index.php?page=hardware-inventory&id=' . (int) $agent['id'] . '"><span class="ticket-title"><b>' . e($label) . '</b><small>' . e((string) $agent['token_label']) . '</small></span><span><code>' . e((string) $agent['agent_uuid']) . '</code></span><span>' . ((int) $agent['is_enabled'] === 1 ? 'فعال' : 'غیرفعال') . '</span><span>' . e((string) ($agent['last_snapshot_at'] ?? 'هنوز دریافت نشده')) . '</span><span>' . (int) $agent['snapshot_count'] . '</span></a>';
        }
        if ($agents === []) echo '<div class="empty-state">هنوز Agent ثبت نشده است. ابتدا migration را اجرا و سپس ابزار CLI ساخت Agent را اجرا کنید.</div>';
        echo '</section>';
        if ($selected) {
            echo '<section class="card" style="padding:20px;margin-top:18px"><h2>آخرین برداشت: ' . e((string) ($selected['hostname'] ?? $selected['agent_uuid'])) . '</h2><p>زمان برداشت: ' . e((string) ($snapshot['captured_at'] ?? 'بدون داده')) . ' · آخرین ارتباط: ' . e((string) ($selected['last_seen_at'] ?? 'نامشخص')) . '</p>';
            if ($snapshot) {
                $decoded = json_decode((string) $snapshot['payload_json'], true);
                echo '<pre dir="ltr" style="white-space:pre-wrap;overflow:auto;max-height:620px;background:var(--surface-2,#f4f4f4);padding:16px;border-radius:10px">' . e(json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}') . '</pre>';
            } else {
                echo '<p>هنوز هیچ برداشت سخت‌افزاری از این Agent دریافت نشده است.</p>';
            }
            echo '</section>';
        }
    }
    echo '<section class="card" style="padding:18px;margin-top:18px"><h2>ساخت Agent جدید</h2><p>از خط فرمان سرور و در ریشه سامانه اجرا کنید: <code>php tools/create-hardware-inventory-agent.php --label="نام دستگاه"</code>. توکن فقط یک بار چاپ می‌شود و باید با نصب‌کننده امن ویندوز به Agent تحویل داده شود.</p></section>';
    render_footer();
    exit;
}
