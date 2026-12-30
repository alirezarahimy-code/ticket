<?php
declare(strict_types=1);

require_once __DIR__ . '/Diagnostics.php';
if (is_file(__DIR__ . '/ExtractionReadiness.php')) require_once __DIR__ . '/ExtractionReadiness.php';
if (is_file(__DIR__ . '/AgentSigning.php')) require_once __DIR__ . '/AgentSigning.php';

/**
 * Hardware Inventory — secondary views (software inventory, reports/exports, audit, settings & security).
 * Reached through hardware-inventory.php?view=software|reports|audit|settings
 * and protected by the same permissions as the main page (view / manage / export).
 */

function hwi_view_titles(): array
{
    return [
        'dashboard' => 'داشبورد',
        'computers' => 'رایانه‌ها و شناسنامه',
        'handover' => 'فرم تحویل',
        'guide' => 'راهنما (شروع از اینجا)',
        'software' => 'موجودی نرم‌افزار',
        'reports' => 'گزارش‌ها و خروجی',
        'audit' => 'تاریخچه و Audit',
        'settings' => 'تنظیمات و امنیت',
    ];
}

function hwi_tabs(string $active): string
{
    $html = '<nav class="hwi-tabs" aria-label="بخش‌های موجودی سخت‌افزار" style="display:flex;flex-wrap:wrap;gap:8px;margin:0 0 16px">';
    foreach (hwi_view_titles() as $key => $title) {
        // هر تب نشانی صریح خودش را دارد — از جمله «رایانه‌ها و شناسنامه».
        // پیش از این این تب به `hardware-inventory.php` (بدون query) می‌رفت و چون
        // صفحه به‌طور پیش‌فرض روی داشبورد باز می‌شد، کلیک روی آن هیچ کاری نمی‌کرد.
        $href = 'hardware-inventory.php?view=' . $key;
        $on = $key === $active;
        $html .= '<a class="button' . ($on ? '' : ' secondary') . '"' . ($on ? ' aria-current="page"' : '') . ' href="' . e($href) . '">' . e($title) . '</a>';
    }
    return $html . '</nav>';
}

/** CSV cell safe against spreadsheet formula injection. */
function hwi_csv_cell(mixed $value): string
{
    $text = is_scalar($value) || $value === null ? (string) $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE);
    $text = str_replace(["\r\n", "\r", "\n"], ' ', $text);
    if ($text !== '' && strpbrk($text[0], "=+-@\t") !== false) $text = "'" . $text;
    return $text;
}


/** Newest snapshot of every computer, one payload in memory at a time. @return Generator<array> */
function hwi_latest_snapshots(PDO $pdo): Generator
{
    $list = $pdo->query('SELECT a.id AS agent_id, a.hostname, a.is_enabled, a.last_seen_at,
            (SELECT s.id FROM hardware_inventory_snapshots s WHERE s.agent_id=a.id ORDER BY s.captured_at DESC,s.id DESC LIMIT 1) AS snapshot_id
        FROM hardware_inventory_agents a ORDER BY a.hostname, a.id')->fetchAll(PDO::FETCH_ASSOC);
    $one = $pdo->prepare('SELECT captured_at,payload_json FROM hardware_inventory_snapshots WHERE id=?');
    foreach ($list as $row) {
        if ((int) $row['snapshot_id'] <= 0) continue;
        $one->execute([(int) $row['snapshot_id']]);
        $snap = $one->fetch(PDO::FETCH_ASSOC);
        if (!$snap) continue;
        $payload = json_decode((string) $snap['payload_json'], true);
        if (!is_array($payload)) continue;
        yield $row + ['captured_at' => (string) $snap['captured_at'], 'payload' => $payload];
    }
}

/** Aggregate software from current snapshots; no cross-request cache. */
function hwi_software_aggregate(PDO $pdo): array
{
    $items = [];
    $computers = 0;
    foreach (hwi_latest_snapshots($pdo) as $row) {
        $computers++;
        $list = $row['payload']['installed_software'] ?? [];
        if (!is_array($list)) continue;
        foreach ($list as $app) {
            if (!is_array($app)) continue;
            $name = trim((string) ($app['name'] ?? ''));
            if ($name === '') continue;
            $publisher = trim((string) ($app['publisher'] ?? ''));
            $key = function_exists('mb_strtolower') ? mb_strtolower($name . '|' . $publisher) : strtolower($name . '|' . $publisher);
            if (!isset($items[$key])) {
                if (count($items) >= 20000) continue;
                $items[$key] = ['name' => $name, 'publisher' => $publisher, 'versions' => [], 'hosts' => []];
            }
            $version = trim((string) ($app['version'] ?? ''));
            $host = (string) $row['hostname'];
            if (isset($items[$key]['hosts'][$host])) continue; // same program in machine + user scope counts once per computer
            $items[$key]['hosts'][$host] = [$version, (int) $row['agent_id']];
            $items[$key]['versions'][$version] = ($items[$key]['versions'][$version] ?? 0) + 1;
        }
    }
    $result = ['computers' => $computers, 'items' => $items, 'built_at' => date('Y-m-d H:i:s')];
    return $result;
}

function hwi_view_software(PDO $pdo): void
{
    $agg = hwi_software_aggregate($pdo);
    $q = trim((string) ($_GET['q'] ?? ''));
    $selectedKey = (string) ($_GET['software'] ?? '');
    echo '<section class="page-heading"><div><span class="eyebrow">SOFTWARE</span><h1>موجودی نرم‌افزار</h1><p>نرم‌افزارهای نصب‌شده در آخرین شناسنامهٔ هر رایانه (' . (int) $agg['computers'] . ' رایانه). به‌روزرسانی آمار: ' . e((string) ($agg['built_at'] ?? '')) . '</p></div></section>';
    if ($selectedKey !== '' && isset($agg['items'][$selectedKey])) {
        $item = $agg['items'][$selectedKey];
        echo '<section class="card" style="padding:18px;margin:14px 0"><h2>' . hwi_value_html($item['name']) . '</h2><p>ناشر: ' . (hwi_value_html($item['publisher']) ?: '—') . ' · نصب‌شده روی ' . count($item['hosts']) . ' رایانه</p>';
        echo '<div class="table-scroll"><table class="data-table"><thead><tr><th>رایانه</th><th>نسخه</th></tr></thead><tbody>';
        foreach ($item['hosts'] as $host => [$version, $agentId]) {
            echo '<tr><td><a href="hardware-inventory.php?id=' . (int) $agentId . '">' . hwi_value_html((string) $host) . '</a></td><td>' . (hwi_value_html((string) $version) ?: '—') . '</td></tr>';
        }
        echo '</tbody></table></div><p><a class="button secondary" href="hardware-inventory.php?view=software">بازگشت به فهرست نرم‌افزارها</a></p></section>';
        return;
    }
    echo '<form method="get" class="card" style="padding:14px;margin:14px 0"><input type="hidden" name="view" value="software"><div class="form-row"><input type="search" name="q" value="' . e($q) . '" placeholder="جستجوی نام نرم‌افزار یا ناشر" style="flex:1"> <button class="button" type="submit">جستجو</button> <a class="button secondary" href="hardware-inventory.php?view=software">پاک‌کردن</a></div></form>';
    $rows = [];
    foreach ($agg['items'] as $key => $item) {
        if ($q !== '' && (function_exists('mb_stripos') ? mb_stripos($item['name'] . ' ' . $item['publisher'], $q) : stripos($item['name'] . ' ' . $item['publisher'], $q)) === false) continue;
        $rows[] = [$key, $item];
    }
    usort($rows, static fn(array $a, array $b): int => count($b[1]['hosts']) <=> count($a[1]['hosts']) ?: strcasecmp($a[1]['name'], $b[1]['name']));
    $total = count($rows);
    $perPage = 100;
    $pageNo = min(max(1, (int) ($_GET['page_no'] ?? 1)), max(1, (int) ceil($total / $perPage)));
    echo '<section class="card" style="padding:18px;margin:14px 0"><p>' . $total . ' نرم‌افزار' . ($q !== '' ? ' برای «' . e($q) . '»' : '') . '</p>';
    if ($total === 0) {
        echo '<p class="muted">هنوز شناسنامه‌ای با فهرست نرم‌افزار دریافت نشده است.</p></section>';
        return;
    }
    echo '<div class="table-scroll"><table class="data-table"><thead><tr><th>نرم‌افزار</th><th>ناشر</th><th>تعداد رایانه</th><th>نسخه‌ها</th></tr></thead><tbody>';
    foreach (array_slice($rows, ($pageNo - 1) * $perPage, $perPage) as [$key, $item]) {
        arsort($item['versions']);
        $versionText = [];
        foreach (array_slice($item['versions'], 0, 3, true) as $version => $count) $versionText[] = ($version !== '' ? $version : '—') . ' (' . $count . ')';
        $link = 'hardware-inventory.php?view=software&amp;software=' . rawurlencode((string) $key);
        echo '<tr><td><a href="' . $link . '">' . hwi_value_html($item['name']) . '</a></td><td>' . (hwi_value_html($item['publisher']) ?: '—') . '</td><td>' . count($item['hosts']) . '</td><td>' . hwi_value_html(implode('، ', $versionText)) . (count($item['versions']) > 3 ? ' …' : '') . '</td></tr>';
    }
    echo '</tbody></table></div>';
    $pages = (int) ceil($total / $perPage);
    if ($pages > 1) {
        echo '<p style="margin-top:12px">';
        for ($i = 1; $i <= $pages; $i++) {
            echo '<a class="button' . ($i === $pageNo ? '' : ' secondary') . '" style="margin:2px" href="hardware-inventory.php?view=software&amp;page_no=' . $i . ($q !== '' ? '&amp;q=' . rawurlencode($q) : '') . '">' . $i . '</a>';
        }
        echo '</p>';
    }
    echo '</section>';
}

/** Column definitions of the exact 76-field profile: [key => label] with auto/manual flag. */
function hwi_profile_columns(): array
{
    $columns = [];
    foreach (hwi_profile_sections() as $section) {
        foreach ($section['fields'] as $field) $columns[] = ['key' => (string) $field['key'], 'label' => (string) $field['label'], 'auto' => !empty($field['auto'])];
    }
    return $columns;
}

function hwi_report_profiles(PDO $pdo): never
{
    $columns = hwi_profile_columns();
    $header = ['رایانه', 'زمان برداشت'];
    foreach ($columns as $c) $header[] = $c['label'] . ($c['auto'] ? ' (خودکار)' : ' (دستی)');
    $manualStmt = hwi_profile_report_statement($pdo);
    $rows = (static function () use ($pdo, $columns, $manualStmt): Generator {
        foreach (hwi_latest_snapshots($pdo) as $row) {
            $manualStmt->execute([(int) $row['agent_id']]);
            $profile = $manualStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            $manualRaw = (string) ($profile['profile_json'] ?? '{}');
            $auto = hwi_profile_auto_values($row['payload'], $profile);
            $manual = json_decode($manualRaw, true);
            $manual = is_array($manual) ? $manual : [];
            $manualOverride = hwi_profile_auto_overrides($manualRaw);
            if ($manualOverride !== []) $auto = hwi_profile_apply_overrides($auto, $manualOverride);
            unset($manual['_auto_overrides']);
            $line = [(string) $row['hostname'], (string) $row['captured_at']];
            foreach ($columns as $c) $line[] = hwi_profile_text($c['auto'] ? ($auto[$c['key']] ?? '') : ($manual[$c['key']] ?? ''));
            yield $line;
        }
    })();
    hwi_excel_download('hardware-profiles-' . date('Ymd-His') . '.xlsx', 'شناسنامهٔ کامل رایانه‌ها', $header, $rows);
}

/**
 * Software inventory in three shapes, because one row per program per computer
 * turns into tens of thousands of rows on a normal fleet:
 *   summary (default) — one row per computer with the list in a single cell;
 *   apps              — one row per program with the number of computers;
 *   detail            — the old one row per program per computer.
 */
function hwi_report_software(PDO $pdo): never
{
    $mode = (string) ($_GET['mode'] ?? 'summary');
    if (!in_array($mode, ['summary', 'apps', 'detail'], true)) $mode = 'summary';
    if ($mode === 'detail') {
        $rows = (static function () use ($pdo): Generator {
            foreach (hwi_latest_snapshots($pdo) as $row) {
                foreach (($row['payload']['installed_software'] ?? []) as $app) {
                    if (!is_array($app) || trim((string) ($app['name'] ?? '')) === '') continue;
                    yield [(string) $row['hostname'], (string) $app['name'], (string) ($app['version'] ?? ''), (string) ($app['publisher'] ?? ''), (string) ($app['scope'] ?? '')];
                }
            }
        })();
        hwi_excel_download('hardware-software-detail-' . date('Ymd-His') . '.xlsx', 'موجودی نرم‌افزارها (تفصیلی)', ['رایانه', 'نرم‌افزار', 'نسخه', 'ناشر', 'محدوده نصب'], $rows);
    }
    if ($mode === 'apps') {
        $agg = hwi_software_aggregate($pdo);
        $items = array_values(array_filter($agg['items'], static fn($item): bool => is_array($item) && ($item['hosts'] ?? []) !== []));
        usort($items, static fn(array $a, array $b): int => count($b['hosts']) <=> count($a['hosts']));
        $rows = (static function () use ($items): Generator {
            foreach ($items as $item) {
                $versions = array_keys($item['versions'] ?? []);
                sort($versions, SORT_NATURAL);
                $versions = array_slice(array_values(array_filter($versions, static fn($v): bool => trim((string) $v) !== '')), 0, 8);
                yield [(string) $item['name'], (string) $item['publisher'], implode(' · ', $versions), count($item['hosts'])];
            }
        })();
        hwi_excel_download('hardware-software-apps-' . date('Ymd-His') . '.xlsx', 'نرم‌افزارها و تعداد رایانه', ['نرم‌افزار', 'ناشر', 'نسخه‌ها', 'تعداد رایانه'], $rows);
    }
    // summary: one row per computer, so the sheet stays as short as the fleet.
    $limit = 20000; // Excel cell ceiling is 32,767 characters; keep a safe margin.
    $rows = (static function () use ($pdo, $limit): Generator {
        foreach (hwi_latest_snapshots($pdo) as $row) {
            $names = [];
            foreach (($row['payload']['installed_software'] ?? []) as $app) {
                if (!is_array($app)) continue;
                $name = trim((string) ($app['name'] ?? ''));
                if ($name === '') continue;
                $version = trim((string) ($app['version'] ?? ''));
                $label = $version !== '' ? $name . ' (' . $version . ')' : $name;
                $names[$label] = true;
            }
            $names = array_keys($names);
            sort($names, SORT_NATURAL | SORT_FLAG_CASE);
            $text = implode(' · ', $names);
            if (strlen($text) > $limit) {
                $text = (function_exists('mb_substr') ? mb_substr($text, 0, $limit, 'UTF-8') : substr($text, 0, $limit))
                    . ' … (فهرست کامل در خروجی تفصیلی)';
            }
            yield [(string) $row['hostname'], count($names), $text];
        }
    })();
    hwi_excel_download('hardware-software-' . date('Ymd-His') . '.xlsx', 'موجودی نرم‌افزارها (هر رایانه یک ردیف)', ['رایانه', 'تعداد نرم‌افزار', 'نرم‌افزارها (نام و نسخه)'], $rows);
}

function hwi_report_stale(PDO $pdo): never
{
    $stmt = $pdo->query("SELECT a.hostname, a.is_enabled, a.last_seen_at, (SELECT MAX(s.captured_at) FROM hardware_inventory_snapshots s WHERE s.agent_id=a.id) AS last_snapshot
        FROM hardware_inventory_agents a WHERE a.is_enabled=1 AND (a.last_seen_at IS NULL OR a.last_seen_at < NOW() - INTERVAL 48 HOUR) ORDER BY a.hostname");
    hwi_excel_download('hardware-stale-' . date('Ymd-His') . '.xlsx', 'رایانه‌های بدون ارتباط اخیر', ['رایانه', 'آخرین ارتباط', 'آخرین برداشت'], (static function () use ($stmt): Generator {
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) yield [(string) $r['hostname'], (string) ($r['last_seen_at'] ?? 'هرگز'), (string) ($r['last_snapshot'] ?? 'هرگز')];
    })());
}

/**
 * Coverage of the domain: every enabled AD computer with the age of its newest snapshot.
 * @param list<array> $adComputers rows from hwi_ldap_domain_computers()
 * @return list<array{hostname:string,status:string,last_snapshot:string}> missing first, then stale, then current
 */
function hwi_coverage_rows(PDO $pdo, array $adComputers, int $staleDays = 7, ?int $now = null): array
{
    $now ??= time();
    $latest = [];
    foreach ($pdo->query('SELECT a.hostname, MAX(s.captured_at) AS last_at FROM hardware_inventory_agents a JOIN hardware_inventory_snapshots s ON s.agent_id=a.id GROUP BY a.id, a.hostname')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $host = strtolower((string) $r['hostname']);
        foreach ([$host, explode('.', $host)[0]] as $key) {
            if (!isset($latest[$key]) || strcmp((string) $r['last_at'], $latest[$key]) > 0) $latest[$key] = (string) $r['last_at'];
        }
    }
    $rows = [];
    $seen = [];
    foreach ($adComputers as $pc) {
        if (!is_array($pc) || empty($pc['enabled'])) continue;
        $name = trim((string) ($pc['hostname'] ?? ''));
        if ($name === '' || isset($seen[strtolower($name)])) continue;
        $seen[strtolower($name)] = true;
        $last = $latest[strtolower($name)] ?? $latest[strtolower(explode('.', $name)[0])] ?? null;
        if ($last === null) $status = 'بدون شناسنامه';
        elseif ($now - (int) strtotime($last) > $staleDays * 86400) $status = 'قدیمی (بیش از ' . $staleDays . ' روز)';
        else $status = 'به‌روز';
        $rows[] = ['hostname' => $name, 'status' => $status, 'last_snapshot' => $last ?? ''];
    }
    $order = static fn(string $st): int => $st === 'بدون شناسنامه' ? 0 : (str_starts_with($st, 'قدیمی') ? 1 : 2);
    usort($rows, static fn(array $a, array $b): int => $order($a['status']) <=> $order($b['status']) ?: strcasecmp($a['hostname'], $b['hostname']));
    return $rows;
}

function hwi_report_coverage(PDO $pdo): never
{
    try {
        $computers = hwi_ldap_domain_computers(10000);
    } catch (Throwable) {
        http_response_code(502);
        exit('دریافت فهرست رایانه‌های Active Directory ناموفق بود؛ تنظیمات LDAP را بررسی کنید.');
    }
    $rows = hwi_coverage_rows($pdo, is_array($computers) ? $computers : []);
    hwi_excel_download('hardware-coverage-' . date('Ymd-His') . '.xlsx', 'پوشش دامنه', ['رایانهٔ دامنه', 'وضعیت شناسنامه', 'آخرین برداشت'], (static function () use ($rows): Generator {
        foreach ($rows as $r) yield [$r['hostname'], $r['status'], $r['last_snapshot']];
    })());
}

function hwi_audit_log(array $viewer, string $code, array $meta = []): void
{
    // The system-wide activity log is best effort: a logging problem must never block a report.
    try {
        if (function_exists('activity_log')) activity_log(['user' => $viewer, 'action_code' => $code, 'meta' => $meta]);
    } catch (Throwable) {
    }
}

function hwi_view_reports(bool $canExport): void
{
    $hwiCounts = hwi_profile_counts();
    echo '<section class="page-heading"><div><span class="eyebrow">REPORTS</span><h1>گزارش‌ها و خروجی</h1><p>همهٔ خروجی‌ها فایل Excel (xlsx) از آخرین شناسنامهٔ هر رایانه هستند.</p></div></section>';
    $reports = [
        ['profiles', 'شناسنامهٔ کامل همهٔ رایانه‌ها', 'یک ردیف برای هر رایانه با هر ' . $hwiCounts['total'] . ' فیلد شناسنامه (' . $hwiCounts['auto'] . ' فیلد خودکار و ' . $hwiCounts['manual'] . ' فیلد دستی).'],
        ['software', 'موجودی نرم‌افزارها (هر رایانه یک ردیف)', 'برای هر رایانه: تعداد نرم‌افزار و فهرست نام و نسخه‌ها در یک سلول؛ کوتاه و خوانا. '
            . 'دو شکل دیگر هم در همان ردیف هست: «بر اساس نرم‌افزار» و «تفصیلی».', [
                ['apps', 'بر اساس نرم‌افزار'],
                ['detail', 'تفصیلی (هر نرم‌افزار یک ردیف)'],
            ]],
        ['coverage', 'پوشش دامنه: کدام رایانه‌ها شناسنامه ندارند', 'همهٔ رایانه‌های فعال Active Directory با وضعیت: بدون شناسنامه، قدیمی (بیش از ۷ روز) یا به‌روز. نیاز به اتصال LDAP دارد.'],
        ['stale', 'رایانه‌های بدون ارتباط اخیر', 'رایانه‌های فعالی که بیش از ۴۸ ساعت برداشتی نفرستاده‌اند.'],
        ['network', 'شبکه و اتصال سوییچ', 'برای هر رایانه: IP، مک‌آدرس، کارت شبکه و نام/آی‌پی/پورت سوییچ متصل.'],
        ['incomplete', 'شناسنامه‌های ناقص', 'رایانه‌هایی که فیلد خودکار خالی دارند، با درصد کامل‌بودن و فهرست همان فیلدهای خالی.'],
        ['events', 'تاریخچهٔ رویدادها', 'همهٔ رخدادهای ماژول (برداشت، ویرایش، توکن، فرم تحویل) با زمان و جزئیات.'],
    ];
    echo '<section class="hwi-card"><h2>گزارش‌های آماده</h2><div class="table-scroll"><table class="data-table">'
        . '<thead><tr><th style="width:38%">گزارش</th><th>محتوا</th><th style="width:200px">خروجی</th></tr></thead><tbody>';
    foreach ($reports as $report) {
        [$key, $title, $text] = $report;
        $alternates = is_array($report[3] ?? null) ? $report[3] : [];
        $links = '';
        if ($canExport) {
            $links = '<a class="button" href="hardware-inventory.php?view=reports&amp;download=' . e($key) . '">دانلود Excel</a>';
            foreach ($alternates as [$mode, $label]) {
                $links .= ' <a class="button secondary" style="margin-top:6px" href="hardware-inventory.php?view=reports&amp;download=' . e($key) . '&amp;mode=' . e($mode) . '">' . e($label) . '</a>';
            }
        } else {
            $links = '<small class="muted">مجوز خروجی لازم است</small>';
        }
        echo '<tr><td><b>' . e($title) . '</b></td><td>' . e($text) . '</td><td>' . $links . '</td></tr>';
    }
    echo '</tbody></table></div>'
        . '<p class="muted" style="margin-top:12px">فایل‌ها با پسوند xlsx هستند و در Excel باز می‌شوند؛ '
        . 'خروجی و چاپ شناسنامهٔ یک رایانه از صفحهٔ همان رایانه (دکمه‌های «چاپ / ذخیره PDF» و «Excel») در دسترس است.</p></section>';
}

function hwi_event_label(string $type): string
{
    static $labels = [
        'local_inventory_imported' => 'دریافت شناسنامه (Collector محلی)',
        'snapshot_received' => 'دریافت برداشت از Agent',
        'profile_extracted' => 'استخراج شناسنامه',
        'handover_printed' => 'ثبت چاپ فرم تحویل',
        'machine_guid_changed' => 'تغییر شناسهٔ ماشین (بررسی شود)',
        'manual_profile_updated' => 'ویرایش فیلدهای دستی',
        'agent_registered' => 'ثبت هویت رایانه',
        'agent_token_rotated' => 'صدور توکن جدید',
        'agent_revoked' => 'لغو هویت رایانه',
        'agent_created' => 'ایجاد هویت رایانه',
        'agent_created_from_ad' => 'ایجاد هویت از Active Directory',
        'agent_token_rotated_from_ad' => 'تعویض توکن هنگام استقرار از دامنه',
        'agent_remote_deployment_succeeded' => 'نصب موفق Agent از راه دور',
        'agent_remote_deployment_failed' => 'نصب ناموفق Agent از راه دور',
        'agent_remote_deployment_blocked' => 'نصب راه‌دور مسدود شد',
        'asset_tag_updated' => 'به‌روزرسانی شناسهٔ اموال',
        'device_profile_viewed' => 'مشاهدهٔ شناسنامه',
        'profile_exported' => 'خروجی شناسنامه',
        'tag_added' => 'افزودن برچسب', 'tag_removed' => 'حذف برچسب',
        'note_created' => 'ثبت یادداشت',
    ];
    return $labels[$type] ?? $type;
}

function hwi_view_audit(PDO $pdo): void
{
    $type = (string) ($_GET['type'] ?? '');
    $types = $pdo->query('SELECT DISTINCT event_type FROM hardware_inventory_events ORDER BY event_type')->fetchAll(PDO::FETCH_COLUMN);
    echo '<section class="page-heading"><div><span class="eyebrow">AUDIT</span><h1>تاریخچه و Audit</h1><p>آخرین ۲۰۰ رخداد ماژول. عملیات سراسری (خروجی‌ها و دانلودها) در «لاگ سامانه» ثبت می‌شود.</p></div></section>';
    echo '<form method="get" class="card" style="padding:14px;margin:14px 0"><input type="hidden" name="view" value="audit"><div class="form-row"><select name="type"><option value="">همهٔ رخدادها</option>';
    foreach ($types as $t) echo '<option value="' . e((string) $t) . '"' . ($t === $type ? ' selected' : '') . '>' . e(hwi_event_label((string) $t)) . '</option>';
    echo '</select> <button class="button" type="submit">فیلتر</button> <a class="button secondary" href="index.php?page=activity-log">لاگ سامانه</a></div></form>';
    $sql = 'SELECT e.id,e.event_type,e.occurred_at,e.payload_json,e.agent_id,a.hostname FROM hardware_inventory_events e LEFT JOIN hardware_inventory_agents a ON a.id=e.agent_id' . ($type !== '' ? ' WHERE e.event_type=?' : '') . ' ORDER BY e.id DESC LIMIT 200';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($type !== '' ? [$type] : []);
    $events = $stmt->fetchAll(PDO::FETCH_ASSOC);
    echo '<section class="card" style="padding:18px;margin:14px 0">';
    if ($events === []) {
        echo '<p class="muted">رخدادی ثبت نشده است.</p></section>';
        return;
    }
    echo '<div class="table-scroll"><table class="data-table"><thead><tr><th>زمان</th><th>رخداد</th><th>رایانه</th><th>جزئیات</th></tr></thead><tbody>';
    foreach ($events as $ev) {
        $host = (string) ($ev['hostname'] ?? '');
        echo '<tr><td>' . e((string) $ev['occurred_at']) . '</td><td>' . e(hwi_event_label((string) $ev['event_type'])) . '</td><td>'
            . ($host !== '' ? '<a href="hardware-inventory.php?id=' . (int) $ev['agent_id'] . '">' . hwi_value_html($host) . '</a>' : '—')
            . '</td><td><code dir="ltr">' . e(function_exists('mb_substr') ? mb_substr((string) $ev['payload_json'], 0, 240) : substr((string) $ev['payload_json'], 0, 240)) . '</code></td></tr>';
    }
    echo '</tbody></table></div></section>';
}

/** Last rejected inbox files with the stored reason (helps find why a computer never shows up). */
function hwi_inbox_recent_rejected(int $limit = 15): array
{
    $dir = hwi_inbox_dir() . DIRECTORY_SEPARATOR . 'rejected';
    $files = is_dir($dir) ? (glob($dir . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . '*.reason.txt') ?: []) : [];
    usort($files, static fn(string $a, string $b): int => (int) @filemtime($b) <=> (int) @filemtime($a));
    $out = [];
    foreach (array_slice($files, 0, $limit) as $file) {
        $code = trim((string) @file_get_contents($file));
        $out[] = ['file' => preg_replace('/\.reason\.txt$/', '', basename($file)), 'time' => date('Y-m-d H:i', (int) @filemtime($file)), 'reason' => hwi_ingest_error_text($code)];
    }
    return $out;
}

/** SHA-256 of the files computers will run, for the installer's -CollectorSha256 pin. */
function hwi_tool_hashes(): array
{
    $out = [];
    foreach (['collector' => 'Collect-HardwareInventory.ps1', 'installer' => 'Install-HardwareInventory.ps1'] as $key => $file) {
        $path = __DIR__ . '/agent/' . $file;
        $out[$key] = is_file($path) ? (string) hash_file('sha256', $path) : '';
    }
    return $out;
}

function hwi_serve_download(string $which): never
{
    $root = dirname(__DIR__, 2);
    $files = [
        'collector' => [__DIR__ . '/agent/Collect-HardwareInventory.ps1', 'Collect-HardwareInventory.ps1'],
        'installer' => [__DIR__ . '/agent/Install-HardwareInventory.ps1', 'Install-HardwareInventory.ps1'],
        // The zero-config one-liner. tools/ is denied by Apache on purpose, so it is
        // served from here instead of being made world-readable.
        'oneliner' => [$root . '/tools/hardware-inventory/one-line-collector.ps1', 'one-line-collector.ps1'],
        'guide' => [$root . '/docs/HARDWARE-INVENTORY-1.63.13-LOCAL-COLLECTOR-FA.md', 'HARDWARE-INVENTORY-LOCAL-COLLECTOR-FA.md'],
    ];
    if (!isset($files[$which]) || !is_file($files[$which][0])) {
        http_response_code(404);
        exit('فایل پیدا نشد.');
    }
    while (ob_get_level() > 0) @ob_end_clean();
    $body = (string) file_get_contents($files[$which][0]);
    if ($which === 'oneliner' && str_starts_with($body, "\xEF\xBB\xBF")) {
        // Windows PowerShell 5.1 keeps a UTF-8 BOM inside the downloaded string, so
        // [scriptblock]::Create() no longer sees param() as the first statement.
        $body = substr($body, 3);
    }
    header('Content-Type: ' . ($which === 'oneliner' ? 'text/plain; charset=utf-8' : 'application/octet-stream'));
    header('Content-Disposition: attachment; filename="' . $files[$which][1] . '"');
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . (string) strlen($body));
    echo $body;
    exit;
}

/**
 * A plain-language guide: what the module does, in which order, and what each button
 * produces. Written for a first-time administrator, not for a developer.
 */
function hwi_view_guide(PDO $pdo): void
{
    $ldapHost = function_exists('ldap_cfg') ? trim((string) ldap_cfg('host', '')) : '';
    $ldapBase = function_exists('ldap_cfg') ? trim((string) ldap_cfg('base_dn', '')) : '';
    $ldapReady = $ldapHost !== '' && $ldapBase !== '' && function_exists('ldap_connect');
    $hwiCounts = hwi_profile_counts();
    $canPing = function_exists('exec') || function_exists('shell_exec');
    $pending = function_exists('hwi_inbox_pending') ? hwi_inbox_pending() : 0;
    $agentsOk = 0;
    try {
        $agentsOk = (int) $pdo->query('SELECT COUNT(*) FROM hardware_inventory_agents WHERE is_enabled=1')->fetchColumn();
    } catch (Throwable) {
        $agentsOk = 0;
    }
    $chip = static function (string $label, bool $ok, string $yes, string $no): string {
        return '<li><span class="badge ' . ($ok ? 'success' : '') . '">' . ($ok ? 'آماده' : 'نیاز به تنظیم') . '</span> <b>' . e($label) . '</b>: '
            . ($ok ? e($yes) : e($no)) . '</li>';
    };

    echo '<section class="hwi-card"><h2>این ماژول چه کاری می‌کند؟</h2>'
        . '<p>۱) فهرست رایانه‌های دامنه را از Active Directory می‌خواند. '
        . '۲) برای هر رایانه یک «شناسنامه» می‌سازد: ۷۹ فیلد که ' . $hwiCounts['auto'] . ' فیلد آن خودکار از خود سیستم خوانده می‌شود '
        . 'و ' . $hwiCounts['manual'] . ' فیلد دستی را شما پر می‌کنید (سه فیلد سوییچ خودکار پر می‌شوند و در صورت نیاز اصلاح می‌شوند). '
        . '۳) می‌تواند آنلاین/آفلاین بودن هر سیستم را بررسی کند. '
        . '۴) تاریخچهٔ هر رایانه (RAM، دیسک، نرم‌افزار، تغییرات) را نگه می‌دارد.</p>'
        . '<p class="muted">هیچ‌چیز به‌طور خودکار روی رایانه‌ها تغییر نمی‌کند؛ تا وقتی خودتان تیک نزنید و دکمه را نزنید، '
        . 'هیچ عملیاتی روی سیستم‌ها اجرا نمی‌شود.</p></section>';

    echo '<section class="hwi-card"><h2>وضعیت آماده‌بودن</h2><ul class="hwi-facts" style="display:block">'
        . $chip('اتصال دامنه (LDAP)', $ldapReady, 'کنترلر ' . $ldapHost . ' و Base DN تنظیم شده است',
            'آدرس کنترلر دامنه و Base DN را در تنظیمات سامانه وارد کنید')
        . $chip('امکان ping از سرور', $canPing, 'سرویس وب می‌تواند وضعیت شبکه را بررسی کند',
            'تابع exec در PHP بسته است؛ وضعیت آنلاین/آفلاین بررسی نمی‌شود')
        . '<li><span class="badge">' . ($pending > 0 ? 'در انتظار' : 'خالی') . '</span> <b>فایل‌های Legacy Inbox رسیده</b>: '
        . $pending . ' فایل در پوشهٔ ورودی</li>'
        . '<li><span class="badge">' . ($agentsOk > 0 ? 'success' : '') . '</span> <b>Agent فعال</b>: ' . $agentsOk . ' دستگاه</li>'
        . '</ul></section>';

    echo '<section class="hwi-card"><h2>پاسخ کوتاه به پرسش‌های رایج</h2>'
        . '<h3>۱) فهرست سیستم‌های دامنه را کجا ببینم؟</h3>'
        . '<p>تب <strong>رایانه‌ها و شناسنامه</strong> ← کارت «دریافت فهرست از Active Directory» ← دکمهٔ '
        . '<strong>دریافت / تازه‌سازی فهرست دامنه</strong>. آدرس کنترلر دامنه و Base DN باید در تنظیمات ثبت شده باشد.</p>'
        . '<h3>۲) چطور بفهمم کدام سیستم آنلاین است؟</h3>'
        . '<p>در جدول، رایانه‌های موردنظر را تیک بزنید و <strong>بررسی آنلاین‌بودن انتخاب‌شده‌ها</strong> را بزنید. '
        . 'ستون وضعیت شبکه برای هر ردیف آنلاین یا آفلاین می‌شود.</p>'
        . '<h3>۳) چطور شناسنامهٔ سیستم را بگیرم؟</h3>'
        . '<ul><li><strong>Windows 10/11 و Server x64:</strong> Agent اختصاصی Ticket را با نصب راه‌دور از همین جدول نصب کنید؛ '
        . 'این مسیر برداشت اصلی ۵۱ فیلد خودکار است و به‌صورت سرویس دوره‌ای Snapshot می‌فرستد.</li>'
        . '<li><strong>Windows 7/x86 و کلاینت‌های قدیمی:</strong> گزینهٔ «ثبت برای OCS / جایگزینی Collector قدیمی» را انتخاب کنید؛ '
        . 'سپس ابزار اعتبارنامهٔ جداگانه و GPO، Agent رسمی OCS را نصب و Scheduled Task را فعال می‌کند. OCS Server جدا لازم نیست.</li>'
        . '<li><strong>Collector محلی و Inbox قدیمی:</strong> فقط برای بازگشت اضطراری نگهداری شده و مسیر پیشنهادی نصب جدید نیست.</li></ul>'
        . '<h3>۴) اجرای خودکار وجود دارد؟</h3>'
        . '<p>بله. Agent اختصاصی Ticket به‌صورت سرویس ویندوزی دوره‌ای اجرا می‌شود؛ OCS روی کلاینت‌های قدیمی با Scheduled Task اجرا می‌شود. '
        . 'هر دو برداشت را از طریق HTTPS و HMAC به API همین ماژول می‌فرستند.</p>'
        . '<h3>۵) آیا باید فایل XML یا JSON را دستی به سرور کپی کنم؟</h3>'
        . '<p>خیر. در مسیر OCS، GPO فقط فایل اعتبارنامهٔ مختص همان Computer Account را از Share محدودشده می‌خواند؛ '
        . 'XML در صف محلی می‌ماند و پس از ارسال موفق و دریافت ACK حذف می‌شود. توکن OCS از توکن Agent اختصاصی جداست.</p>'
        . '<h3>۶) فیلدهای دستی چه می‌شوند؟</h3>'
        . '<p>' . $hwiCounts['manual'] . ' فیلد دستی مستقل‌اند؛ برداشت جدید آن‌ها را بازنویسی یا پاک نمی‌کند. '
        . 'Asset Tag/شماره اموال نیز ویژگی مدیریتی جداگانه است و فقط در صورت خالی‌بودن مقدار قبلی از BIOS پر می‌شود.</p></section>';

    echo '<section class="hwi-card"><h2>مسیر پیشنهادی برای بار اول</h2><ol style="line-height:2.2">'
        . '<li>تنظیمات سامانه ← بخش دامنه/LDAP: آدرس کنترلر، Base DN و کاربر خواندن دامنه را وارد کنید.</li>'
        . '<li>تب رایانه‌ها ← «دریافت فهرست دامنه» و سپس «بررسی آنلاین‌بودن» روی چند سیستم آزمایشی.</li>'
        . '<li>برای یک Windows 10/11 x64، Agent اختصاصی Ticket را نصب و دریافت Snapshot را بررسی کنید.</li>'
        . '<li>برای یک Windows 7/x86، OCS را از مسیر GPO نصب کنید و تحویل XML/ACK را بررسی کنید.</li>'
        . '<li>شناسنامهٔ دستگاه را باز کنید؛ ۷۶ فیلد، شماره سریال دیسک، شماره اموال و تاریخچهٔ Snapshot را کنترل کنید.</li>'
        . '<li>۲۵ فیلد دستی را وارد کنید، Snapshot بعدی را دریافت کنید و مطمئن شوید هیچ مقدار دستی تغییر نکرده است.</li>'
        . '<li>پس از موفقیت پایلوت، Agent/OCS را متناسب با گروه کلاینت‌ها توزیع کنید؛ Collector قدیمی را فقط پس از تأیید بازنشسته کنید.</li></ol>'
        . '<p class="muted">آزمایش واقعی با یک کلاینت x64 و یک کلاینت قدیمی x86 پیش از استقرار انبوه الزامی است.</p></section>';

}

function hwi_view_settings(PDO $pdo, bool $canManage): void
{
    if ($canManage) {
        $ocsBase = function_exists('hwi_agent_endpoint_configured') ? rtrim(hwi_agent_endpoint_configured(), '/') : '';
        $ocsAdapterUrl = $ocsBase !== '' ? $ocsBase . '/api/ocs-adapter.php' : 'ابتدا نشانی پایهٔ HTTPS سامانه را در تنظیمات Agent وارد کنید';
        $ocsInventoryUrl = $ocsBase !== '' ? $ocsBase . '/api/hardware-inventory.php' : 'ابتدا نشانی پایهٔ HTTPS سامانه را در تنظیمات Agent وارد کنید';
        $ocsX86Ready = is_file(dirname(__DIR__, 2) . '/client-agent/x86/OCS-NG-Windows-Agent-Setup.exe');
        $ocsX64Ready = is_file(dirname(__DIR__, 2) . '/client-agent/x64/OCS-NG-Windows-Agent-Setup.exe');
        $ocsSchemaReady = hwi_table_exists($pdo, 'hardware_inventory_ocs_credentials') && hwi_table_exists($pdo, 'hardware_inventory_ocs_previous_tokens');
        echo '<section class="card" style="padding:18px;margin:14px 0"><h3>اتصال OCS Inventory NG به ماژول شناسنامه</h3>'
            . '<p>این روش از Agent رسمی OCS نسخه 2.11.0.1 در حالت Standalone برای جایگزینی Collector محلی قدیمی (به‌ویژه Windows 7/x86) استفاده می‌کند؛ OCS Server و پایگاه دادهٔ جداگانه لازم نیست. Agent اختصاصی Ticket برای کلاینت‌های جدید x64 حفظ می‌شود. خروجی XML به Adapter امن تبدیل و از API اصلی همین ماژول ثبت می‌شود.</p>'
            . '<ul><li>نصب‌کننده x86: <b>' . ($ocsX86Ready ? 'موجود' : 'موجود نیست') . '</b></li>'
            . '<li>نصب‌کننده x64: <b>' . ($ocsX64Ready ? 'موجود' : 'موجود نیست') . '</b></li>'
            . '<li>جداول اعتبارنامهٔ مستقل OCS: <b>' . ($ocsSchemaReady ? 'آماده' : 'مهاجرت 054 لازم است') . '</b></li>'
            . '<li>Adapter XML: <code dir="ltr">' . e($ocsAdapterUrl) . '</code></li>'
            . '<li>API اصلی Snapshot: <code dir="ltr">' . e($ocsInventoryUrl) . '</code></li></ul>'
            . '<p><b>مراحل دامنه:</b> در تب «رایانه‌ها و شناسنامه» رایانه‌های انتخابی را ثبت کنید؛ روی سرور Windows یک Share اعتبارنامه خارج از DocumentRoot بسازید؛ ابزار <code dir="ltr">tools/provision-ocs-gpo.php</code> را برای همان نام‌های میزبان اجرا کنید؛ سپس کل پوشهٔ <code dir="ltr">client-agent</code> را به Share استقرار منتقل و اسکریپت <code dir="ltr">Install-OCSAgent-GPO.ps1</code> را با پارامترهای Adapter، API و Credential Share از طریق GPO اجرا کنید.</p>'
            . '<p class="muted">اعتبارنامهٔ OCS در جدول جداگانه نگهداری می‌شود و توکن Agent اختصاصی Ticket را تغییر نمی‌دهد. فایل هر دستگاه با ACL محدود به Computer Account خودش، SYSTEM و Administrators محافظت می‌شود. Collector قدیمی فقط پس از پایلوت بازنشسته می‌شود؛ Agent اختصاصی حذف نمی‌شود.</p></section>';
        $snmpConfigured = function_exists('hwi_switch_communities') && hwi_switch_communities() !== [];
        echo '<section class="card" style="padding:16px"><h3>وضعیت سوییچ</h3><p>اسکن خودکار غیرفعال است. تنظیمات SNMP فقط سمت سرور نگهداری می‌شوند.</p><p>' . ($snmpConfigured ? 'تنظیمات تعریف شده‌اند.' : 'تنظیمات تعریف نشده‌اند.') . '</p></section>';
        echo '<section class="card" style="padding:16px"><h3>پراکسی مورداعتماد و TLS</h3>'
            . '<p>فقط IP یا CIDR پراکسی‌های تحت کنترل خود را وارد کنید. پراکسی باید هدرهای X-Forwarded-Proto و X-Real-IP ورودی را بازنویسی کند، نه اینکه مقدار کاربر را عبور دهد. اگر فیلد خالی باشد، فهرست محیط استفاده می‌شود.</p>'
            . (hwi_is_https() ? '<form method="post" action="hardware-inventory.php?view=settings">' . csrf_field()
                . '<input type="hidden" name="hwi_action" value="save_trusted_proxies">'
                . '<label>نشانی‌ها و CIDRها، جداشده با ویرگول <input type="text" name="hwi_trusted_proxies" dir="ltr" maxlength="4096" value="' . e((string) setting('hwi_trusted_proxies', '')) . '"></label>'
                . '<button type="submit" class="button">ذخیرهٔ پراکسی‌ها</button></form>'
                : '<p>برای تغییر فهرست از اتصال HTTPS معتبر استفاده کنید.</p>')
            . '</section>';
        $endpoint = hwi_agent_endpoint_configured();
        $displayEndpoint = $endpoint;
        $endpointInput = $endpoint;
        $effectiveHost = '';
        $transportWarning = '';
        try {
            $displayEndpoint = hwi_domain_agent_endpoint();
        } catch (RuntimeException $e) {
            $displayEndpoint = $endpointInput = '';
            $transportWarning = $e->getMessage();
        }
        try {
            $effectiveHost = hwi_agent_host_configured();
        } catch (RuntimeException $e) {
            $transportWarning = $e->getMessage();
        }
        $root = hwi_agent_root_ca_path();
        $signerThumb = function_exists('hwi_agent_signer_thumbprint') ? hwi_agent_signer_thumbprint() : '';
        $signingCert = function_exists('hwi_agent_signer_cert_path') ? hwi_agent_signer_cert_path() : '';
        echo '<section class="card" style="padding:16px"><h3>Agent، HTTPS و گواهی</h3>'
            . '<p>در هر شبکه نام یا IP و نشانی خودتان را وارد کنید؛ اگر از IP استفاده کنید رکورد DNS لازم نیست. دکمه‌های پایین همین صفحه پورت ۴۴۳، گواهی TLS و امضای Agent را روی همین سرور خودکار انجام می‌دهند.</p>'
            . '<form method="post" action="hardware-inventory.php?view=settings" enctype="multipart/form-data">' . csrf_field()
            . '<input type="hidden" name="hwi_action" value="save_agent_transport">'
            . '<label>نشانی عمومی HTTPS <input type="text" name="endpoint" dir="ltr" required maxlength="2048" placeholder="https://inventory.example.local/ticket" value="' . e($endpointInput) . '"></label>'
            . '<label>نام میزبان برای رایانه‌ها <input type="text" name="agent_host" dir="ltr" maxlength="255" placeholder="inventory.example.local" value="' . e((string) setting('hwi_agent_host', '')) . '"></label>'
            . '<label>بارگذاری گواهی ریشه (CER/CRT/PEM، حداکثر ۶۴ کیلوبایت) <input type="file" name="root_ca_file" accept=".cer,.crt,.pem"></label>'
            . '<label>یا مسیر فایل گواهی روی سرور (اختیاری) <input type="text" name="agent_root_ca" dir="ltr" value="' . e((string) setting('hwi_agent_root_ca', '')) . '"></label>'
            . '<button type="submit" class="button">ذخیرهٔ تنظیمات Agent</button></form>'
            . '<table><tbody><tr><th>نشانی API</th><td>' . ($endpoint === '' ? 'تنظیم نشده' : ($displayEndpoint === '' ? 'نامعتبر' : '<bdi dir="ltr">' . e($displayEndpoint) . '</bdi>'))
            . ($endpoint === '' && $displayEndpoint !== '' ? ' — پیش‌نمایش: <bdi dir="ltr">' . e($displayEndpoint) . '</bdi>' : '') . '</td></tr>'
            . '<tr><th>نام میزبان برای رایانه‌ها</th><td><bdi>' . e($effectiveHost ?: 'از نشانی API گرفته می‌شود') . '</bdi></td></tr>'
            . '<tr><th>گواهی ریشه</th><td><bdi>' . e($root ?: 'پیدا نشد') . '</bdi></td></tr></tbody></table>'
            . ($transportWarning !== '' ? '<p role="status">' . e($transportWarning) . '</p>' : '')
            . ($endpoint !== '' && $root === '' ? '<p role="status">رایانه‌ها ممکن است گواهی را نپذیرند؛ گواهی ریشه را بارگذاری کنید.</p>' : '')
            . '</section>';
        // Readiness (pre-flight) panel: every prerequisite for extraction, with a
        // one-click remediation button for each blocking server-side item.
        if (function_exists('hwi_extraction_readiness')) {
            $readinessRows = hwi_extraction_readiness();
            $rOk = 0; $rWarn = 0; $rFail = 0;
            foreach ($readinessRows as $rr) {
                $rs = (string) ($rr[1] ?? 'warn');
                if ($rs === 'ok') $rOk++;
                elseif ($rs === 'fail') $rFail++;
                else $rWarn++;
            }
            $summaryBadge = $rFail > 0
                ? '<span class="badge" style="color:#b42318;background:#fdecea">' . $rFail . ' ایراد</span>'
                : ($rWarn > 0 ? '<span class="badge" style="color:#b45309;background:#fef3c7">' . $rWarn . ' هشدار</span>' : '<span class="badge" style="color:#137333;background:#e6f4ea">همه سالم</span>');
            echo '<section class="card" style="padding:16px;margin:14px 0"><h3>بررسی آمادگی استخراج (پیش‌پرواز)</h3>'. "";
            echo '<p>این بررسی همهٔ پیش‌نیازهای استخراج شناسنامه را مثل یک آزمون اجرا می‌کند و نتیجه را نشان می‌دهد. '
                . 'نتیجهٔ آزمون: ' . $rOk . ' سالم، ' . $rWarn . ' هشدار، ' . $rFail . ' ایراد. ' . $summaryBadge . '</p>'
                . '<p>هر مورد با دکمهٔ «فعال‌سازی» رفع می‌شود: موارد سروری روی همین سرور اجرا می‌شوند و موارد مقصدی صفحهٔ آماده‌سازی را باز می‌کنند.</p>'
                . '<div class="table-scroll"><table class="data-table"><thead><tr><th>پیش‌نیاز</th><th>وضعیت</th><th>توضیح</th><th>اقدام</th></tr></thead><tbody>';
            foreach ($readinessRows as $readinessRow) {
                $rLabel = (string) ($readinessRow[0] ?? '');
                $rStatus = (string) ($readinessRow[1] ?? 'warn');
                $rMessage = (string) ($readinessRow[2] ?? '');
                $rAction = (string) ($readinessRow[3] ?? '');
                $badge = $rStatus === 'ok' ? '<span class="badge" style="color:#137333;background:#e6f4ea">سالم</span>'
                    : ($rStatus === 'fail' ? '<span class="badge" style="color:#b42318;background:#fdecea">ایراد</span>'
                        : '<span class="badge" style="color:#b45309;background:#fef3c7">هشدار</span>');
                $actionHtml = '';
                if ($rAction !== '' && $canManage) {
                    if (str_starts_with($rAction, 'link:')) {
                        $linkHref = substr($rAction, 5);
                        $actionHtml = '<a class="button secondary" href="' . e($linkHref) . '" target="_self">فعال‌سازی</a>';
                    } else {
                        $actionHtml = '<form method="post" action="hardware-inventory.php?view=settings" style="margin:0">' . csrf_field()
                            . '<input type="hidden" name="hwi_action" value="' . e($rAction) . '">'
                            . '<button type="submit" class="button secondary" data-hwi-confirm="این اقدام روی همین سرور اجرا شود؟">فعال‌سازی</button></form>';
                    }
                }
                echo '<tr><td>' . e($rLabel) . '</td><td>' . $badge . '</td><td>' . e($rMessage) . '</td><td>' . $actionHtml . '</td></tr>';
            }
            echo '</tbody></table></div></section>';
        }
        // Target-side preparation: the readiness buttons for WinRM/SMB/RPC point here.
        // It runs Prepare-HwiTarget.ps1 against the selected computers over WMI/RPC and
        // really opens the ports on the target; it is not a navigation link.
        $prepareHosts = [];
        try {
            foreach ($pdo->query('SELECT hostname FROM hardware_inventory_agents WHERE is_enabled=1 ORDER BY hostname')->fetchAll(PDO::FETCH_COLUMN) as $agentHost) {
                $agentHost = trim((string) $agentHost);
                if ($agentHost !== '') $prepareHosts[] = $agentHost;
            }
        } catch (Throwable $prepareHostError) {
            $prepareHosts = [];
        }
        $prepareResults = $_SESSION['hwi_prepare_results_once'] ?? null;
        unset($_SESSION['hwi_prepare_results_once']);
        echo '<section class="card" id="prepare-targets" style="padding:16px;margin:14px 0"><h3>آماده‌سازی رایانه‌های مقصد (فعال‌سازی WinRM و پورت‌ها)</h3>'
            . '<p>این دکمه روی رایانه‌های مقصد زیر با کانال WMI/RPC (TCP 135) و حساب Administrator محلی اجرا می‌شود، سرویس WinRM را روشن می‌کند و قواعد فایروال ورودی پورت‌های ۵۹۸۵ (WinRM)، ۴۴۵ (SMB) و ۱۳۵ (RPC) را باز می‌کند. اگر پورت ۵۹۸۵ از قبل باز باشد، همان را گزارش می‌کند.</p>'
            . '<p class="muted">شرط لازم: پورت ۱۳۵ (RPC/WMI) روی مقصد باز باشد و حساب واردشده Administrator محلی آن مقصد باشد. اگر هر دو فیلد حساب خالی بماند، هویت ویندوزی سرور سامانه استفاده می‌شود. اگر پورت ۱۳۵ هم بسته باشد، هیچ کانال راه‌دوری وجود ندارد و باید اسکریپت را روی خود مقصد اجرا کنید یا از GPO استفاده کنید.</p>';
        if (is_array($prepareResults) && $prepareResults !== []) {
            echo '<div class="table-scroll"><table class="data-table"><thead><tr><th>رایانه</th><th>وضعیت</th><th>پیام</th></tr></thead><tbody>';
            foreach ($prepareResults as $prepareRow) {
                if (!is_array($prepareRow)) continue;
                $prepareStatus = (string) ($prepareRow['status'] ?? 'failed');
                $prepareBadge = $prepareStatus === 'prepared'
                    ? '<span class="badge" style="color:#137333;background:#e6f4ea">آماده شد</span>'
                    : '<span class="badge" style="color:#b42318;background:#fdecea">ناموفق</span>';
                echo '<tr><td>' . hwi_value_html((string) ($prepareRow['hostname'] ?? '')) . '</td><td>' . $prepareBadge . '</td><td>' . e((string) ($prepareRow['message'] ?? '')) . '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
        if ($canManage) {
            echo '<form method="post" action="hardware-inventory.php?view=settings" style="margin-top:12px">' . csrf_field()
                . '<input type="hidden" name="hwi_action" value="prepare_targets">'
                . '<label>نام رایانه‌های مقصد (هر خط یک نام؛ یا جداشده با ویرگول)<textarea name="target_hosts" rows="4" dir="ltr" style="width:100%;max-width:640px;font-family:monospace">' . e(implode("\n", $prepareHosts)) . '</textarea></label>'
                . '<label>نام کاربری Administrator مقصد (اختیاری) <input type="text" name="domain_username" dir="ltr" maxlength="190" placeholder="DOMAIN\\administrator"></label>'
                . '<label>رمز عبور (اختیاری) <input type="password" name="domain_password" dir="ltr" maxlength="512" autocomplete="off"></label>'
                . '<button type="submit" class="button" data-hwi-confirm="WinRM و پورت‌های مقصد روی رایانه‌های فهرست‌شده فعال شوند؟">فعال‌سازی روی رایانه‌های مقصد</button></form>';
        }
        echo '</section>';
        $lanIps = function_exists('hwi_server_lan_addresses') ? hwi_server_lan_addresses() : [];
        $tlsHostValue = '';
        try {
            if ($effectiveHost !== '') $tlsHostValue = hwi_server_tls_host_from_input($effectiveHost);
        } catch (Throwable) {
            $tlsHostValue = '';
        }
        echo '<section class="card" style="padding:16px"><h3>راه‌اندازی خودکار سرور (فقط مدیر)</h3>'
            . '<p>این دکمه‌ها روی همین سرور ویندوزی اجرا می‌شوند و به دسترسی Administrator روی سرور نیاز دارند: باز کردن پورت ۴۴۳، ساخت و نصب گواهی TLS، و امضای Agent. پورت‌های روی رایانه‌های مقصد (WinRM ۵۹۸۵، SMB ۴۴۵، RPC ۱۳۵) از بخش «آماده‌سازی رایانه‌های مقصد» در همین صفحه فعال می‌شوند.</p>'
            . '<p role="status">پس از «ساخت و نصب گواهی TLS»، گواهی ریشه به‌طور خودکار در بخش بالا شناسایی می‌شود؛ نیازی به بارگذاری دستی آن نیست.</p>'
            . (!empty($lanIps) ? '<p>نشانی IP این سرور: ' . hwi_value_html(implode(', ', $lanIps)) . ' — اگر در «نشانی عمومی HTTPS» از IP استفاده کنید رکورد DNS لازم نیست و گواهی هم با IP SAN ساخته می‌شود.</p>' : '')
            . '<form method="post" action="hardware-inventory.php?view=settings">' . csrf_field()
            . '<input type="hidden" name="hwi_action" value="server_open_https_port">'
            . '<button type="submit" class="button secondary" data-hwi-confirm="قانون فایروال ورودی TCP 443 روی همین سرور اضافه شود؟">باز کردن پورت ۴۴۳ روی سرور</button></form>'
            . '<form method="post" action="hardware-inventory.php?view=settings" style="margin-top:12px">' . csrf_field()
            . '<input type="hidden" name="hwi_action" value="server_install_tls">'
            . '<label>نام میزبان یا IP برای گواهی TLS <input type="text" name="tls_host" dir="ltr" required maxlength="255" value="' . e($tlsHostValue) . '" placeholder="inventory.example.local"></label>'
            . '<button type="submit" class="button secondary" data-hwi-confirm="گواهی TLS ساخته و جایگزین گواهی فعلی Apache شود؟ Apache چند ثانیه راه‌اندازی مجدد می‌شود.">ساخت و نصب گواهی TLS</button></form>'
            . '<form method="post" action="hardware-inventory.php?view=settings" style="margin-top:12px">' . csrf_field()
            . '<input type="hidden" name="hwi_action" value="server_sign_agent">'
            . '<button type="submit" class="button secondary" data-hwi-confirm="Agent منتشرشده با گواهی داخلی امضا شود؟ فایل اجرایی تغییر می‌کند و نصب‌های بعدی از گواهی امضا استفاده می‌کنند.">امضای Agent</button></form>'
            . '<table><tbody>'
            . '<tr><th>امضای Agent</th><td>' . ($signerThumb !== '' ? 'گواهی تنظیم‌شده: <bdi dir="ltr">' . e($signerThumb) . '</bdi>' : 'بدون گواهی — کنترل با SHA-256 بسته') . '</td></tr>'
            . '<tr><th>گواهی عمومی امضاکننده</th><td><bdi>' . e($signingCert ?: 'پیدا نشد') . '</bdi></td></tr>'
            . '</tbody></table>'
            . '</section>';
    }
    $dir = hwi_inbox_dir();
    $https = function_exists('hwi_is_https') ? hwi_is_https() : (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off');
    $inboxEnabled = (string) setting('hwi_inbox_enabled', '0') === '1';
    $adRequired = (string) setting('hwi_inbox_require_ad_host', '1') === '1';
    $count = static fn(string $pattern): int => count(glob($pattern) ?: []);
    $sep = DIRECTORY_SEPARATOR;
    $searchPending = null;
    try {
        $searchPending = (int) $pdo->query("SELECT COUNT(*) FROM hardware_inventory_snapshots WHERE COALESCE(search_text,'') = ''")->fetchColumn();
    } catch (Throwable $searchError) {
        $searchPending = null;
    }
    try {
        $agents = $pdo->query('SELECT COALESCE(SUM(is_enabled=1),0) AS enabled, COALESCE(SUM(is_enabled=0),0) AS disabled, COUNT(*) AS total FROM hardware_inventory_agents')->fetch(PDO::FETCH_ASSOC) ?: ['enabled' => 0, 'disabled' => 0, 'total' => 0];
    } catch (Throwable $agentsError) {
        // A partial installation must still render the diagnostics instead of a 500.
        $agents = ['enabled' => 0, 'disabled' => 0, 'total' => 0];
    }
    $dirShared = $dir !== '' && (str_starts_with($dir, '\\\\') || str_starts_with($dir, '//'));
    $dirStatus = !is_dir($dir)
        ? 'قابل دسترسی نیست (وجود ندارد یا حساب اجرای وب به اشتراک دسترسی ندارد)'
        : (is_writable($dir) ? 'آماده' : 'قابل نوشتن نیست (دسترسی حساب Apache/PHP روی اشتراک و NTFS را بررسی کنید)');
    $rows = [
        ['پوشهٔ ورودی Collector', hwi_value_html($dir) . (is_dir($dir) ? '' : ' <span class="badge">قابل دسترسی نیست</span>') . ($dirShared ? '' : ' <span class="badge">مسیر محلی؛ برای رایانه‌های دیگر UNC لازم است</span>'), $dirStatus, true],
        ['پذیرش فایل‌های بدون امضای Collector', $inboxEnabled ? 'فعال (ریسک‌پذیری صریح مدیر)' : 'خاموش (پیش‌فرض امن)', 'Agent احراز هویت‌شده به این گزینه نیاز ندارد'],
        ['فایل‌های در انتظار پردازش', (string) hwi_inbox_pending($dir), 'با دکمهٔ «دریافت و پردازش» در صفحهٔ رایانه‌ها دریافت می‌شوند'],
        ['فایل‌های پردازش‌شده / ردشده', $count($dir . $sep . 'processed' . $sep . '*' . $sep . '*.json') . ' / ' . $count($dir . $sep . 'rejected' . $sep . '*' . $sep . '*.json'), 'نگهداشت پیش‌فرض نامحدود است؛ حذف فقط با سیاست صریح روز در پایین همین صفحه'],
        ['سیاست فیلتر Active Directory', $adRequired ? 'فقط نام میزبان‌های فعال دامنه' : 'بدون فیلتر دامنه (هر نویسنده می‌تواند hostname را جعل کند)', 'این فیلتر هویت SMB نویسنده را اثبات نمی‌کند'],
        ['هویت رایانه‌ها (فعال / لغوشده)', (int) $agents['enabled'] . ' / ' . (int) $agents['disabled'], 'هویت لغوشده فایل جدید نمی‌پذیرد'],
        ['اتصال HTTPS برای این صفحه', $https ? 'بله' : 'خیر', 'Setup و دانلود بدون کوکی Collector فقط روی HTTPS با گواهی معتبر؛ HTTP دور زده نمی‌شود'],
        ['حداکثر اندازهٔ فایل شناسنامه', '۸ مگابایت', 'اعتبارسنجی ساختار، طول و عمق قبل از ذخیره'],
        ['امضای Agent (اختیاری)', $signerThumb !== '' ? 'گواهی تنظیم شده' : 'بدون گواهی — کنترل با SHA-256 بسته',
            'بدون گواهی امضا هم نصب انجام می‌شود؛ هش فایل اجرایی پیش از نصب بررسی می‌شود'],
        ['حمل‌ونقل Agent', 'فقط HTTPS (اجباری)',
            'HTTP پشتیبانی نمی‌شود؛ گواهی سرور و زنجیرهٔ CA باید در Windows معتبر باشد'],
    ];
    if ($searchPending !== null) {
        $rows[] = ['ایندکس جست‌وجو', $searchPending === 0 ? 'کامل' : number_format($searchPending) . ' شناسنامه بدون ایندکس',
            'با php tools/maintain-hardware-inventory.php --backfill-search --execute تکمیل می‌شود'];
    }
    echo '<section class="page-heading"><div><span class="eyebrow">SETTINGS</span><h1>تنظیمات و امنیت</h1><p>وضعیت واقعی پوشهٔ ورودی، هویت رایانه‌ها و قواعد امنیتی دریافت شناسنامه.</p></div></section>';
    echo '<section class="card" style="padding:18px;margin:14px 0"><div class="table-scroll"><table class="data-table"><thead><tr><th>مورد</th><th>مقدار</th><th>توضیح</th></tr></thead><tbody>';
    foreach ($rows as $row) {
        $html = !empty($row[3]);
        echo '<tr><td>' . e((string) $row[0]) . '</td><td>' . ($html ? (string) $row[1] : e((string) $row[1])) . '</td><td>' . e((string) $row[2]) . '</td></tr>';
    }
    echo '</tbody></table></div></section>';
    echo '<section class="card" style="padding:18px;margin:14px 0"><h2>قواعد پذیرش شناسنامه</h2><ul>'
        . '<li>Collector Inbox به‌طور پیش‌فرض خاموش است؛ Agent ویندوز با توکن اختصاصی و HMAC کار می‌کند و به Inbox/SMB وابسته نیست.</li>'
        . '<li>اگر مدیر Collector را فعال کند، JSON امضانشده و غیرقابل‌اعتماد می‌ماند. ACL پوشه را فقط به گروه رایانه‌های مجاز بدهید؛ Everyone/Users را مجاز نکنید.</li>'
        . '<li>فیلتر Active Directory فقط hostname را تطبیق می‌دهد و اثبات هویت نویسنده نیست؛ در نبود LDAP، سیاست اجباری باعث توقف پردازش می‌شود.</li>'
        . '<li>هویت لغوشده در ماژول، Agent API فایل جدید نمی‌پذیرد.</li>'
        . '<li>فایل کمتر از ۶۰ ثانیه عمر، در همان نوبت پردازش نمی‌شود (ناقص‌نوشته‌شدن).</li>'
        . '<li>فایل ردشده با دلیلش بایگانی می‌شود؛ فیلدهای دستی هرگز با دریافت شناسنامه تغییر نمی‌کنند.</li>'
        . '<li>دسترسی‌ها مستقل‌اند: hardware_inventory.view / manage / export.</li></ul></section>';
    if ($canManage) {
        echo '<section class="card" style="padding:18px;margin:14px 0"><h2>فایل‌های راه‌اندازی رایانه‌ها</h2><p>این فایل‌ها را در پوشهٔ اشتراکی ابزارها (hwi-tools$) قرار دهید.</p>'
            . '<a class="button" href="hardware-inventory.php?view=settings&amp;download=collector">Collect-HardwareInventory.ps1</a> '
            . '<a class="button" href="hardware-inventory.php?view=settings&amp;download=installer">Install-HardwareInventory.ps1</a> '
            . '<a class="button secondary" href="hardware-inventory.php?view=settings&amp;download=guide">راهنمای راه‌اندازی</a>'
            . '<p style="margin-top:12px">برای اینکه رایانه‌ها فقط همین نسخهٔ Collector را نصب کنند، در پارامتر GPO مقدار <code dir="ltr">-CollectorSha256</code> را بگذارید:</p>'
            . '<p>' . hwi_value_html(hwi_tool_hashes()['collector']) . '</p></section>';
    }
    if ($canManage) {
        $snapshotCap = function_exists('hwi_snapshot_max') ? hwi_snapshot_max() : 0;
        $inboxKeep = 0;
        try {
            $inboxKeep = (int) setting('hwi_inbox_keep_days', '0');
        } catch (Throwable) {
            $inboxKeep = 0;
        }
        $bridgeOn = !function_exists('hwi_assets_sync_enabled') || hwi_assets_sync_enabled();
        echo '<section class="card" style="padding:18px;margin:14px 0"><h2>فهرست «سیستم مرتبط» در مرکز درخواست</h2>'
            . '<p class="muted">مرکز درخواست، فیلد «سیستم مرتبط» را از جدول سیستم‌های سامانه پر می‌کند. '
            . 'این گزینه باعث می‌شود هر رایانه‌ای که شناسنامه‌اش برداشت شد، خودکار در آن فهرست هم ثبت شود '
            . '(فقط افزودن رایانهٔ تازه و به‌روزرسانی IP؛ هیچ رکوردی حذف یا بازنویسی نمی‌شود).</p>'
            . '<form method="post" action="hardware-inventory.php?view=settings">' . csrf_field()
            . '<input type="hidden" name="hwi_action" value="save_assets_bridge">'
            . '<label style="display:block;margin:8px 0"><input type="checkbox" name="assets_sync" value="1"' . ($bridgeOn ? ' checked' : '') . '> '
            . 'رایانه‌های برداشت‌شده به فهرست مرکز درخواست اضافه شوند</label>'
            . '<button class="button secondary" type="submit">ذخیره</button></form>'
            . ($bridgeOn
                ? '<form method="post" action="hardware-inventory.php?view=settings" style="margin-top:10px">' . csrf_field()
                    . '<input type="hidden" name="hwi_action" value="sync_assets_now">'
                    . '<button class="button secondary" type="submit">همگام‌سازی همین حالا</button></form>'
                : '')
            . '</section>';
        echo '<section class="card" style="padding:18px;margin:14px 0"><h2>نگهداشت داده (حذف خودکار)</h2>'
            . '<p class="muted">پیش‌فرض: هیچ داده‌ای حذف نمی‌شود. هر عددی که اینجا وارد کنید، حذف خودکار را روشن می‌کند.</p>'
            . '<form method="post" action="hardware-inventory.php?view=settings">' . csrf_field()
            . '<input type="hidden" name="hwi_action" value="save_retention">'
            . '<div class="form-row"><label>حداکثر نسخهٔ تاریخی هر رایانه (۰ = نامحدود)'
            . '<input type="number" min="0" max="1000" name="snapshot_max" value="' . (int) $snapshotCap . '"></label>'
            . '<label>نگهداری فایل‌های بایگانی‌شده (روز، ۰ = همیشه)'
            . '<input type="number" min="0" max="3650" name="inbox_keep_days" value="' . (int) $inboxKeep . '"></label>'
            . '<button class="button secondary" type="submit">ذخیرهٔ سیاست نگهداشت</button></div></form>'
            . '<p class="muted">' . ($snapshotCap === 0 && $inboxKeep === 0
                ? 'وضعیت فعلی: حذف خودکار خاموش است.'
                : 'وضعیت فعلی: سقف ' . (int) $snapshotCap . ' نسخه و نگهداری ' . (int) $inboxKeep . ' روز.')
            . '</p></section>';
    }
    if ($canManage) {
        $hwiStatus = hwi_installation_status($pdo);
        echo '<section class="card" style="padding:18px;margin:14px 0"><h2>وضعیت نصب ماژول و مهاجرت‌ها</h2>';
        if ($hwiStatus['ok']) {
            echo '<p style="color:#067647"><strong>سالم است:</strong> همهٔ جدول‌ها، ستون‌ها و مهاجرت‌های ماژول موجودند.</p>';
        } else {
            echo '<p style="color:#b42318"><strong>ناقص است:</strong> ' . e(implode('؛ ', (array) $hwiStatus['reasons'])) . '</p>';
        }
        echo '<div class="table-scroll"><table class="data-table"><thead><tr><th>مهاجرت</th><th>ثبت‌شده در schema_updates</th></tr></thead><tbody>';
        foreach ($hwiStatus['applied'] as $migration => $done) {
            echo '<tr><td><code dir="ltr">' . e($migration) . '</code></td><td>' . ($done ? '✓ بله' : '<strong style="color:#b42318">✗ نه</strong>') . '</td></tr>';
        }
        echo '</tbody></table></div>';
        $missingTables = array_keys(array_filter($hwiStatus['tables'], static fn (bool $v): bool => !$v));
        $missingColumns = array_keys(array_filter($hwiStatus['columns'], static fn (bool $v): bool => !$v));
        if ($missingTables !== []) {
            echo '<p style="color:#b42318">جدول‌های موجود نیستند: <code dir="ltr">' . e(implode(', ', $missingTables)) . '</code></p>';
        }
        if ($missingColumns !== []) {
            echo '<p style="color:#b42318">ستون‌های موجود نیستند: <code dir="ltr">' . e(implode(', ', $missingColumns)) . '</code></p>';
        }
        $unrecorded = (array) ($hwiStatus['unrecorded'] ?? []);
        if ($unrecorded !== [] && $hwiStatus['ok']) {
            echo '<p class="muted">این مهاجرت‌ها در <code dir="ltr">schema_updates</code> ثبت نشده‌اند ولی اثرشان روی پایگاه‌داده موجود است: <code dir="ltr">'
                . e(implode(', ', $unrecorded)) . '</code></p>';
        }
        $missingOptional = array_keys(array_filter((array) ($hwiStatus['optional'] ?? []), static fn (bool $v): bool => !$v));
        if ($missingOptional !== []) {
            echo '<p class="muted">ستون‌های اختیاری غایب (صفحه را متوقف نمی‌کنند): <code dir="ltr">' . e(implode(', ', $missingOptional)) . '</code></p>';
        }
        echo '<p class="muted">اگر مهاجرت‌ها «ثبت‌شده» هستند ولی جدولی نیست، یعنی فایل SQL در نصب قبلی نصفه اجرا شده؛ '
            . 'همان فایل را دستی اجرا کنید: <code dir="ltr">mysql -u USER -p DBNAME &lt; migrations/049-hardware-inventory-search-index.sql</code></p>'
            . '<p class="muted">اگر بستهٔ تجمعی را دوباره نصب کنید و فقط یک مهاجرت اجرا شود، این رفتار درست است: '
            . 'مهاجرت‌های قبلی یک‌بار در <code dir="ltr">schema_updates</code> ثبت شده‌اند و تکرار نمی‌شوند.</p></section>';
    }
    if ($canManage) {
        $agentExe = hwi_agent_package_ready() ? hwi_agent_package_path() : '';
        $agentHash = $agentExe !== '' ? (string) @hash_file('sha256', $agentExe) : '';
        echo '<section class="card" style="padding:18px;margin:14px 0"><h2>انتقال و یکپارچگی Agent</h2>'
            . '<p><strong>حمل‌ونقل:</strong> فقط HTTPS معتبر و اعتبارسنجی عادی زنجیرهٔ گواهی پشتیبانی می‌شود؛ HTTP مجاز نیست.</p>'
            . '<p class="muted">اگر گواهی یا زنجیرهٔ CA مورد اعتماد نیست، نصب را متوقف و اعتماد TLS را درست کنید؛ هیچ callback یا گزینه‌ای برای نادیده‌گرفتن گواهی وجود ندارد.</p>'
            . '<hr style="border:0;border-top:1px solid var(--border,#e5e5e5);margin:16px 0">'
            . '<p><strong>یکپارچگی بستهٔ Agent:</strong> '
            . ($agentHash !== '' ? 'فایل اجرایی موجود است؛ SHA-256: <code dir="ltr">' . e($agentHash) . '</code>' : 'فایل اجرایی روی سرور نیست؛ نصب خودکار غیرفعال است')
            . '</p><p class="muted">اگر گواهی Code Signing تنظیم نشده باشد، نصب‌کننده همین هش را پیش از دست‌زدن به سرویس بررسی می‌کند؛'
            . ' با تنظیم <code dir="ltr">HWI_AGENT_SIGNER_THUMBPRINT</code> کنترل امضا هم اضافه می‌شود.</p></section>';
    }
    if ($canManage) {
        if ($inboxEnabled && $adRequired && (!function_exists('ldap_connect') || trim((string) cfg('ldap.host', '')) === '')) {
            echo '<section class="hwi-card" style="border-color:#f0c9c4;background:#fff7f6;margin:14px 0"><p style="margin:0"><strong>Collector Inbox روشن است اما LDAP تنظیم نشده.</strong> '
                . 'پردازش fail-closed می‌ماند تا اتصال Active Directory آماده شود. فیلتر hostname به‌تنهایی هویت فایل را ثابت نمی‌کند.</p></section>';
        }
        echo '<section class="card" style="padding:18px;margin:14px 0"><h2>سیاست پذیرش Collector Inbox (legacy)</h2>'
            . '<form method="post" action="hardware-inventory.php?view=settings">' . csrf_field()
            . '<input type="hidden" name="hwi_action" value="save_inbox_policy">'
            . '<div class="form-group"><label for="hwi-inbox-dir">مسیر پوشهٔ ورودی Collector</label>'
            . '<input id="hwi-inbox-dir" type="text" dir="ltr" name="inbox_dir" value="' . e($dir) . '" placeholder="\\\\SERVER\\hwi-inbox$" style="width:100%;max-width:560px;font-family:monospace">'
            . '<span class="muted" style="display:block;margin-top:4px">برای Collector روی رایانه‌های دیگر مسیر شبکه‌ای UNC لازم است (مثل <code dir="ltr">\\\\SERVER\\hwi-inbox$</code>). حساب اجرای وب باید روی همان اشتراک دسترسی Change و روی NTFS دسترسی Modify داشته باشد. خالی گذاشتن = بازگشت به مقدار config.php.</span></div>'
            . '<div class="form-group"><label for="hwi-inbox-enabled">پذیرش فایل‌های JSON بدون امضای دستگاه</label>'
            . '<select id="hwi-inbox-enabled" name="inbox_enabled">'
            . '<option value="0"' . ($inboxEnabled ? '' : ' selected') . '>خاموش — پیش‌فرض امن؛ Agent همچنان کار می‌کند</option>'
            . '<option value="1"' . ($inboxEnabled ? ' selected' : '') . '>روشن — فقط با ACL محدود و مسئولیت مدیر</option>'
            . '</select></div>'
            . '<div class="form-group"><label for="hwi-require-ad">فیلتر hostname به رایانه‌های فعال Active Directory</label>'
            . '<select id="hwi-require-ad" name="require_ad_host">'
            . '<option value="1"' . ($adRequired ? ' selected' : '') . '>اجباری — fail-closed در نبود LDAP (پیش‌فرض)</option>'
            . '<option value="0"' . ($adRequired ? '' : ' selected') . '>خاموش — هر نویسندهٔ Inbox می‌تواند hostname را جعل کند</option>'
            . '</select></div>'
            . '<p class="muted">ACL اشتراک و NTFS را به گروه اختصاصی رایانه‌های مجاز محدود کنید؛ Everyone/Users را اضافه نکنید. تطبیق Active Directory، اعتبار SMB نویسنده را اثبات نمی‌کند. برای دادهٔ مورد اعتماد از Agent ویندوز با توکن اختصاصی استفاده کنید.</p>'
            . '<button class="button" type="submit">ذخیرهٔ سیاست</button></form></section>';
    }
    $rejected = hwi_inbox_recent_rejected();
    echo '<section class="card" style="padding:18px;margin:14px 0"><h2>آخرین فایل‌های ردشده</h2>';
    if ($rejected === []) {
        echo '<p class="muted">فایل ردشده‌ای وجود ندارد.</p>';
    } else {
        echo '<div class="table-scroll"><table class="data-table"><thead><tr><th>زمان</th><th>فایل</th><th>دلیل</th></tr></thead><tbody>';
        foreach ($rejected as $r) echo '<tr><td>' . e($r['time']) . '</td><td dir="ltr">' . e($r['file']) . '</td><td>' . e($r['reason']) . '</td></tr>';
        echo '</tbody></table></div>';
    }
    echo '</section>';
}

/** Dispatcher called by hardware_inventory_render_page(). Never returns. */
function hwi_render_view(string $view, array $viewer, bool $canManage, bool $canExport): never
{
    $pdo = db();
    $download = (string) ($_GET['download'] ?? '');
    if ($view === 'reports' && $download !== '') {
        $viewer = require_permission('hardware_inventory.export');
        if (!in_array($download, ['profiles', 'software', 'stale', 'coverage', 'network', 'incomplete', 'events'], true)) {
            http_response_code(404);
            exit('گزارش نامعتبر است.');
        }
        $reportMode = trim((string) ($_GET['mode'] ?? ''));
        hwi_audit_log($viewer, 'hardware_inventory_report_exported', $reportMode !== ''
            ? ['report' => $download, 'mode' => $reportMode]
            : ['report' => $download]);
        match ($download) {
            'profiles' => hwi_report_profiles($pdo),
            'software' => hwi_report_software($pdo),
            'stale' => hwi_report_stale($pdo),
            'coverage' => hwi_report_coverage($pdo),
            'network' => hwi_report_network($pdo),
            'incomplete' => hwi_report_incomplete($pdo),
            'events' => hwi_report_events($pdo),
        };
    }
    if ($view === 'settings' && $download !== '') {
        $viewer = require_permission('hardware_inventory.manage');
        hwi_audit_log($viewer, 'hardware_inventory_tool_downloaded', ['file' => $download]);
        hwi_serve_download($download);
    }
    $titles = hwi_view_titles();
    render_header($titles[$view] . ' | موجودی سخت‌افزار', $viewer);
    if (function_exists('hwi_styles')) echo hwi_styles();
    echo hwi_tabs($view);
    echo '<div class="hwi-cards">';
    try {
        match ($view) {
            'dashboard' => hwi_view_dashboard($pdo),
            'handover' => hwi_view_handover($pdo, $viewer, $canManage),
            'guide' => hwi_view_guide($pdo),
            'software' => hwi_view_software($pdo),
            'reports' => hwi_view_reports($canExport),
            'audit' => hwi_view_audit($pdo),
            'settings' => hwi_view_settings($pdo, $canManage),
        };
    } catch (Throwable $e) {
        if (function_exists('app_error_log')) app_error_log('[hardware-inventory] view ' . $view . ' failed (' . get_class($e) . ').');
        echo '<section class="hwi-card"><p>نمایش این بخش ناموفق بود؛ لاگ سامانه را بررسی کنید.</p></section>';
    }
    echo '</div>';
    render_footer();
    exit;
}
