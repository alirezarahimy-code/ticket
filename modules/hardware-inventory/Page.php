<?php
declare(strict_types=1);

/** Independent Hardware Inventory workspace; all device data is read from module-owned tables. */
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
    $search = trim((string) ($_GET['q'] ?? ''));
    try {
        $sql = 'SELECT a.*, (SELECT COUNT(*) FROM hardware_inventory_snapshots s WHERE s.agent_id=a.id) AS snapshot_count,
                (SELECT MAX(s.captured_at) FROM hardware_inventory_snapshots s WHERE s.agent_id=a.id) AS last_snapshot_at
                FROM hardware_inventory_agents a';
        $params = [];
        if ($search !== '') {
            $sql .= ' WHERE a.hostname LIKE ? OR a.agent_uuid LIKE ? OR a.asset_tag LIKE ?';
            $like = '%' . $search . '%';
            $params = [$like, $like, $like];
        }
        $sql .= ' ORDER BY a.hostname, a.agent_uuid';
        $q = db()->prepare($sql);
        $q->execute($params);
        $agents = $q->fetchAll(PDO::FETCH_ASSOC);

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
    echo '<section class="page-heading"><div><span class="eyebrow">HARDWARE INVENTORY</span><h1>شناسنامه سخت‌افزاری مستقل</h1><p>مدیریت Agentهای ویندوز، مشخصات سخت‌افزار و نرم‌افزار و تاریخچه برداشت آفلاین.</p></div></section>';
    if (!$schemaReady) {
        echo '<section class="card" style="padding:20px"><h2>ساختار ماژول هنوز نصب نشده است</h2><p>پس از پشتیبان‌گیری، migration شماره 043 را روی پایگاه‌داده اجرا کنید. این ماژول جداول مستقل دارد و جدول قدیمی assets را تغییر نمی‌دهد.</p></section>';
    } else {
        $active = count(array_filter($agents, static fn(array $a): bool => (int) $a['is_enabled'] === 1));
        $snapshots = array_sum(array_map(static fn(array $a): int => (int) $a['snapshot_count'], $agents));
        echo '<section class="stats-grid"><article class="stat-card"><span>Agentهای منطبق</span><strong>' . count($agents) . '</strong></article><article class="stat-card"><span>Agent فعال</span><strong>' . $active . '</strong></article><article class="stat-card"><span>برداشت دریافت‌شده</span><strong>' . $snapshots . '</strong></article></section>';
        echo '<form method="get" class="card" style="padding:14px;margin:14px 0"><input type="hidden" name="page" value="hardware-inventory"><div class="form-row"><input type="search" name="q" value="' . e($search) . '" placeholder="جستجو بر اساس نام سیستم، UUID یا Asset Tag"><button class="btn btn-primary" type="submit">جستجو</button><a class="btn btn-secondary" href="index.php?page=hardware-inventory">پاک‌کردن</a></div></form>';
        echo '<section class="card ticket-table"><div class="table-header"><span>نام دستگاه</span><span>شناسه / برچسب</span><span>وضعیت</span><span>آخرین دریافت</span><span>برداشت‌ها</span></div>';
        foreach ($agents as $agent) {
            $label = trim((string) ($agent['hostname'] ?? '')) ?: (string) $agent['agent_uuid'];
            echo '<a class="table-row" href="index.php?page=hardware-inventory&id=' . (int) $agent['id'] . '"><span class="ticket-title"><b>' . e($label) . '</b><small>' . e((string) $agent['token_label']) . '</small></span><span><code>' . e((string) $agent['agent_uuid']) . '</code></span><span>' . ((int) $agent['is_enabled'] === 1 ? 'فعال' : 'غیرفعال') . '</span><span>' . e((string) ($agent['last_snapshot_at'] ?? 'هنوز دریافت نشده')) . '</span><span>' . (int) $agent['snapshot_count'] . '</span></a>';
        }
        if ($agents === []) echo '<div class="empty-state">Agent منطبقی پیدا نشد. برای ثبت دستگاه جدید، ابتدا ابزار CLI ساخت Agent را اجرا کنید.</div>';
        echo '</section>';

        if ($selected) {
            $data = $snapshot ? json_decode((string) $snapshot['payload_json'], true) : [];
            $data = is_array($data) ? $data : [];
            $computer = is_array($data['computer'] ?? null) ? $data['computer'] : [];
            $os = is_array($data['operating_system'] ?? null) ? $data['operating_system'] : [];
            $directory = is_array($data['directory'] ?? null) ? $data['directory'] : [];
            $cpuRows = is_array($data['processors'] ?? null) ? $data['processors'] : [];
            $ramRows = is_array($data['memory_modules'] ?? null) ? $data['memory_modules'] : [];
            $ramBytes = array_sum(array_map(static fn($r): int => is_array($r) ? (int) ($r['Capacity'] ?? 0) : 0, $ramRows));
            $cpuNames = array_values(array_filter(array_map(static fn($r): string => is_array($r) ? (string) ($r['Name'] ?? '') : '', $cpuRows)));
            $cpuLabel = $cpuNames !== [] ? implode(' · ', array_unique($cpuNames)) : 'نامشخص';
            echo '<section class="card" style="padding:20px;margin-top:18px"><h2>شناسنامه: ' . e((string) ($computer['hostname'] ?? $selected['hostname'] ?? $selected['agent_uuid'])) . '</h2><p>زمان برداشت: ' . e((string) ($snapshot['captured_at'] ?? 'بدون داده')) . ' · آخرین ارتباط: ' . e((string) ($selected['last_seen_at'] ?? 'نامشخص')) . '</p>';
            if ($snapshot) {
                echo '<div class="stats-grid"><article class="stat-card"><span>سازنده / مدل</span><strong>' . e(trim((string) ($computer['manufacturer'] ?? '') . ' ' . (string) ($computer['model'] ?? '')) ?: 'نامشخص') . '</strong></article><article class="stat-card"><span>پردازنده</span><strong>' . e($cpuLabel) . '</strong></article><article class="stat-card"><span>حافظه RAM</span><strong>' . ($ramBytes > 0 ? number_format($ramBytes / 1073741824, 1) . ' GB' : 'نامشخص') . '</strong></article><article class="stat-card"><span>سیستم‌عامل</span><strong>' . e((string) ($os['Caption'] ?? 'نامشخص')) . '</strong><small>' . e((string) ($os['Version'] ?? '')) . '</small></article></div>';
                echo '<p>دامنه: ' . e((string) ($computer['domain'] ?? '—')) . ' · OU: ' . e((string) ($directory['organizational_unit'] ?? 'ثبت‌نشده')) . ' · وضعیت AD: ' . e((string) ($directory['status'] ?? 'نامشخص')) . ' · کاربر جاری: ' . e((string) ($computer['current_user'] ?? '—')) . ' · Machine ID: <code>' . e((string) ($computer['machine_id'] ?? '—')) . '</code></p>';
                $gpos = is_array($directory['applied_gpos'] ?? null) ? $directory['applied_gpos'] : [];
                if ($gpos !== []) { echo '<h3>Group Policyهای اعمال‌شده</h3><ul>'; foreach ($gpos as $gpo) if (is_array($gpo)) echo '<li>' . e((string) ($gpo['name'] ?? $gpo['guid'] ?? 'GPO')) . '</li>'; echo '</ul>'; }
                $sections = [
                    'motherboards' => ['برد اصلی', ['Manufacturer','Product','SerialNumber','Version']],
                    'memory_modules' => ['ماژول‌های RAM', ['Manufacturer','PartNumber','Capacity','Speed','SerialNumber']],
                    'physical_disks' => ['دیسک‌های فیزیکی', ['Model','SerialNumber','InterfaceType','MediaType','Size']],
                    'logical_disks' => ['درایوها', ['DeviceID','VolumeName','FileSystem','Size','FreeSpace']],
                    'network_adapters' => ['کارت‌های شبکه', ['Description','MACAddress','IPAddress','DefaultIPGateway']],
                    'graphics_adapters' => ['پردازنده‌های گرافیکی', ['Name','VideoProcessor','DriverVersion','AdapterRAM']],
                    'monitors' => ['نمایشگرها', ['InstanceName','ManufacturerName','ProductCodeID','SerialNumberID']],
                    'printers' => ['چاپگرها', ['Name','DriverName','PortName','Default']],
                ];
                foreach ($sections as $key => [$title, $fields]) {
                    $rows = is_array($data[$key] ?? null) ? $data[$key] : [];
                    if ($rows === []) continue;
                    echo '<h3 style="margin-top:22px">' . e($title) . '</h3><div class="table-scroll"><table class="data-table"><thead><tr>';
                    foreach ($fields as $field) echo '<th>' . e($field) . '</th>';
                    echo '</tr></thead><tbody>';
                    foreach ($rows as $row) {
                        if (!is_array($row)) continue;
                        echo '<tr>';
                        foreach ($fields as $field) {
                            $value = $row[$field] ?? '';
                            if (is_array($value)) $value = implode(', ', array_map('strval', $value));
                            echo '<td>' . e((string) $value) . '</td>';
                        }
                        echo '</tr>';
                    }
                    echo '</tbody></table></div>';
                }
                $software = is_array($data['installed_software'] ?? null) ? $data['installed_software'] : [];
                echo '<h3 style="margin-top:22px">نرم‌افزارهای نصب‌شده (' . count($software) . ')</h3><div class="table-scroll"><table class="data-table"><thead><tr><th>نرم‌افزار</th><th>نسخه</th><th>ناشر</th><th>شناسه رجیستری</th></tr></thead><tbody>';
                foreach (array_slice($software, 0, 250) as $app) {
                    if (!is_array($app)) continue;
                    echo '<tr><td>' . e((string) ($app['name'] ?? '')) . '</td><td>' . e((string) ($app['version'] ?? '')) . '</td><td>' . e((string) ($app['publisher'] ?? '')) . '</td><td>' . e((string) ($app['registry_key'] ?? '')) . '</td></tr>';
                }
                echo '</tbody></table></div><details style="margin-top:18px"><summary>مشاهده JSON خام برداشت</summary><pre dir="ltr" style="white-space:pre-wrap;overflow:auto;max-height:620px;background:var(--surface-2,#f4f4f4);padding:16px;border-radius:10px">' . e(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}') . '</pre></details>';
            } else {
                echo '<p>هنوز هیچ برداشت سخت‌افزاری از این Agent دریافت نشده است.</p>';
            }
            echo '</section>';
        }
    }
    echo '<section class="card" style="padding:18px;margin-top:18px"><h2>ثبت Agent جدید</h2><p>از خط فرمان سرور و در ریشه سامانه اجرا کنید: <code>php tools/create-hardware-inventory-agent.php --label="نام دستگاه"</code>. توکن فقط یک بار چاپ می‌شود و در نصب‌کننده ویندوز به‌صورت مخفی دریافت خواهد شد.</p><p>برای چرخش یا ابطال توکن از ابزار manage-hardware-inventory-agent.php استفاده کنید.</p></section>';
    render_footer();
    exit;
}
