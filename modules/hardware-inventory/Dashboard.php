<?php
declare(strict_types=1);

/**
 * Dashboard and the additional reports.
 *
 * Everything here is read-only. Queries are wrapped so a partially migrated database
 * (or a MySQL build without JSON functions) shows a smaller dashboard instead of an
 * error page.
 */

/** @return array<string,mixed> */
function hwi_dashboard_data(PDO $pdo): array
{
    $data = [
        'agents_total' => 0, 'agents_enabled' => 0, 'agents_disabled' => 0,
        'seen_24h' => 0, 'never_seen' => 0, 'stale_7d' => 0,
        'snapshots' => 0, 'storage_mb' => 0.0, 'latest_capture' => null,
        'inbox_pending' => 0, 'inbox_processed' => 0,
        'handovers' => 0, 'last_handover' => null,
        'os_top' => [], 'model_top' => [], 'manufacturer_top' => [],
        'completeness' => ['avg_auto' => 0, 'below_half' => 0, 'checked' => 0],
        'recent_events' => [],
    ];

    try {
        // Aliases must match the $data keys: the loop below copies a column only when
        // a key with that exact name exists, so "total"/"enabled" would be dropped.
        $row = $pdo->query("SELECT COUNT(*) AS agents_total,
                COALESCE(SUM(is_enabled = 1), 0) AS agents_enabled,
                COALESCE(SUM(is_enabled = 0), 0) AS agents_disabled,
                COALESCE(SUM(is_enabled = 1 AND last_seen_at >= NOW() - INTERVAL 24 HOUR), 0) AS seen_24h,
                COALESCE(SUM(is_enabled = 1 AND last_seen_at IS NULL), 0) AS never_seen,
                COALESCE(SUM(is_enabled = 1 AND (last_seen_at IS NULL OR last_seen_at < NOW() - INTERVAL 7 DAY)), 0) AS stale_7d
            FROM hardware_inventory_agents")->fetch(PDO::FETCH_ASSOC) ?: [];
        foreach ($row as $key => $value) if (array_key_exists($key, $data)) $data[$key] = (int) $value;
    } catch (Throwable) {
    }

    try {
        $row = $pdo->query('SELECT COUNT(*) AS c, COALESCE(SUM(LENGTH(payload_json)), 0) AS bytes, MAX(captured_at) AS latest FROM hardware_inventory_snapshots')->fetch(PDO::FETCH_ASSOC) ?: [];
        $data['snapshots'] = (int) ($row['c'] ?? 0);
        $data['storage_mb'] = round(((int) ($row['bytes'] ?? 0)) / 1048576, 1);
        $data['latest_capture'] = $row['latest'] ?? null;
    } catch (Throwable) {
    }

    try {
        $data['inbox_pending'] = count(hwi_inbox_pending());
    } catch (Throwable) {
    }
    try {
        $data['inbox_processed'] = count(hwi_inbox_processed());
    } catch (Throwable) {
    }
    try {
        $data['handovers'] = (int) $pdo->query('SELECT COUNT(*) FROM hardware_inventory_handovers')->fetchColumn();
        $data['last_handover'] = $pdo->query('SELECT MAX(printed_at) FROM hardware_inventory_handovers')->fetchColumn() ?: null;
    } catch (Throwable) {
    }

    // Distribution over the newest snapshot of each computer. JSON functions keep this
    // to one query; if the server does not support them the cards simply stay empty.
    $latest = '(SELECT agent_id, MAX(id) AS id FROM hardware_inventory_snapshots GROUP BY agent_id)';
    foreach ([
        'os_top' => ['$.operating_system.Caption', 8],
        'model_top' => ['$.computer.model', 8],
        'manufacturer_top' => ['$.computer.manufacturer', 8],
    ] as $bucket => [$path, $limit]) {
        try {
            $stmt = $pdo->query("SELECT JSON_UNQUOTE(JSON_EXTRACT(s.payload_json, '" . $path . "')) AS label, COUNT(*) AS total
                FROM hardware_inventory_snapshots s
                JOIN " . $latest . " l ON l.id = s.id
                WHERE JSON_UNQUOTE(JSON_EXTRACT(s.payload_json, '" . $path . "')) IS NOT NULL
                  AND JSON_UNQUOTE(JSON_EXTRACT(s.payload_json, '" . $path . "')) <> ''
                GROUP BY label ORDER BY total DESC LIMIT " . (int) $limit);
            $data[$bucket] = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable) {
            $data[$bucket] = [];
        }
    }

    try {
        $checked = 0;
        $sum = 0;
        $below = 0;
        $autoStmt = $pdo->prepare('SELECT payload_json FROM hardware_inventory_snapshots WHERE agent_id = ? ORDER BY captured_at DESC, id DESC LIMIT 1');
        $manualStmt = $pdo->prepare('SELECT profile_json FROM hardware_inventory_profiles WHERE agent_id = ? LIMIT 1');
        foreach ($pdo->query('SELECT id FROM hardware_inventory_agents WHERE is_enabled = 1 LIMIT 400')->fetchAll(PDO::FETCH_COLUMN) as $agentId) {
            $autoStmt->execute([(int) $agentId]);
            $payload = json_decode((string) ($autoStmt->fetchColumn() ?: '{}'), true);
            $auto = is_array($payload) ? hwi_profile_auto_values($payload) : [];
            $manualStmt->execute([(int) $agentId]);
            $manualRaw = (string) ($manualStmt->fetchColumn() ?: '{}');
            $manual = json_decode($manualRaw, true);
            $manual = is_array($manual) ? $manual : [];
            // Corrections on the auto-but-correctable fields are not manual fields;
            // counting them would inflate the "filled manually" figure.
            $overrides = hwi_profile_auto_overrides($manualRaw);
            if ($overrides !== []) $auto = hwi_profile_apply_overrides($auto, $overrides);
            unset($manual['_auto_overrides']);
            $stats = hwi_profile_completeness($auto, $manual);
            $checked++;
            $sum += (int) $stats['auto_percent'];
            if ((int) $stats['auto_percent'] < 50) $below++;
        }
        $data['completeness'] = ['avg_auto' => $checked > 0 ? (int) round($sum / $checked) : 0, 'below_half' => $below, 'checked' => $checked];
    } catch (Throwable) {
    }

    try {
        $data['recent_events'] = $pdo->query('SELECT e.event_type, e.occurred_at, a.hostname
            FROM hardware_inventory_events e LEFT JOIN hardware_inventory_agents a ON a.id = e.agent_id
            ORDER BY e.id DESC LIMIT 12')->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable) {
    }

    return $data;
}

/** Horizontal bar list: [label => count]. */
function hwi_dashboard_bars(array $rows, int $max = 8): string
{
    if ($rows === []) return '<p class="muted">داده‌ای برای نمایش نیست.</p>';
    $top = 0;
    foreach ($rows as $row) $top = max($top, (int) ($row['total'] ?? $row['count'] ?? 0));
    $top = max(1, $top);
    $html = '<div class="hwi-bars">';
    foreach (array_slice($rows, 0, $max) as $row) {
        $label = trim((string) ($row['label'] ?? $row['name'] ?? '—'));
        $count = (int) ($row['total'] ?? $row['count'] ?? 0);
        $width = max(2, (int) round($count * 100 / $top));
        $html .= '<div class="hwi-bar-row"><span class="hwi-bar-label" title="' . e($label) . '">' . e($label !== '' ? $label : 'نامشخص') . '</span>'
            . '<span class="hwi-bar-track"><span class="hwi-bar-fill" style="width:' . $width . '%"></span></span>'
            . '<span class="hwi-bar-value">' . number_format($count) . '</span></div>';
    }
    return $html . '</div>';
}

function hwi_dashboard_styles(): string
{
    return '<style>
    .hwi-kpi-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:12px;margin-bottom:14px}
    .hwi-kpi{background:#fff;border:1px solid #e5e7eb;border-radius:14px;padding:14px 16px}
    .hwi-kpi b{display:block;font-size:1.65rem;line-height:1.2;color:#0f172a}
    .hwi-kpi span{color:#64748b;font-size:.85rem}
    .hwi-kpi.is-warn b{color:#b45309}.hwi-kpi.is-bad b{color:#b42318}.hwi-kpi.is-good b{color:#067647}
    .hwi-bars{display:flex;flex-direction:column;gap:8px}
    .hwi-bar-row{display:grid;grid-template-columns:minmax(120px,34%) 1fr 56px;align-items:center;gap:10px;font-size:.88rem}
    .hwi-bar-label{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .hwi-bar-track{background:#eef2f7;border-radius:999px;height:10px;overflow:hidden}
    .hwi-bar-fill{display:block;height:100%;background:linear-gradient(90deg,#2563eb,#38bdf8);border-radius:999px}
    .hwi-bar-value{text-align:left;color:#475569;font-variant-numeric:tabular-nums}
    .hwi-two-col{display:grid;grid-template-columns:1fr 1fr;gap:14px}
    @media(max-width:900px){.hwi-two-col{grid-template-columns:1fr}}
    </style>';
}

function hwi_view_dashboard(PDO $pdo): void
{
    $d = hwi_dashboard_data($pdo);
    echo hwi_dashboard_styles();
    echo '<section class="hwi-card"><div class="hwi-card-head"><h2>داشبورد موجودی</h2>'
        . '<a class="button secondary" href="hardware-inventory.php?view=reports">گزارش‌ها</a></div>'
        . '<p class="muted">آخرین برداشت ثبت‌شده: ' . e((string) ($d['latest_capture'] ?? '—')) . '</p>';

    $kpi = static function (string $label, string $value, string $tone = ''): string {
        return '<div class="hwi-kpi' . ($tone !== '' ? ' is-' . $tone : '') . '"><b>' . e($value) . '</b><span>' . e($label) . '</span></div>';
    };
    echo '<div class="hwi-kpi-grid">'
        . $kpi('کل رایانه‌ها', number_format((int) $d['agents_total']))
        . $kpi('فعال (Agent روشن)', number_format((int) $d['agents_enabled']), 'good')
        . $kpi('بدون برداشت در ۲۴ ساعت', number_format((int) $d['agents_enabled'] - (int) $d['seen_24h']), 'warn')
        . $kpi('هرگز وصل نشده', number_format((int) $d['never_seen']), (int) $d['never_seen'] > 0 ? 'bad' : '')
        . $kpi('قدیمی‌تر از ۷ روز', number_format((int) $d['stale_7d']), 'warn')
        . $kpi('برداشت‌های ذخیره‌شده', number_format((int) $d['snapshots']))
        . $kpi('حجم دادهٔ موجودی', number_format((float) $d['storage_mb'], 1) . ' MB')
        . $kpi('میانگین کامل‌بودن', (int) $d['completeness']['avg_auto'] . '٪', (int) $d['completeness']['avg_auto'] >= 70 ? 'good' : 'warn')
        . $kpi('فرم‌های تحویل ثبت‌شده', number_format((int) $d['handovers']))
        . '</div>';

    echo '<div class="hwi-two-col"><div><h3>سیستم‌عامل‌ها</h3>' . hwi_dashboard_bars((array) $d['os_top']) . '</div>'
        . '<div><h3>مدل دستگاه‌ها</h3>' . hwi_dashboard_bars((array) $d['model_top']) . '</div></div>';
    echo '<div class="hwi-two-col" style="margin-top:14px"><div><h3>سازنده‌ها</h3>' . hwi_dashboard_bars((array) $d['manufacturer_top']) . '</div>'
        . '<div><h3>وضعیت ورودی Collector</h3>'
        . '<p>فایل‌های در انتظار پردازش: <b>' . number_format((int) $d['inbox_pending']) . '</b></p>'
        . '<p>فایل‌های پردازش‌شده: <b>' . number_format((int) $d['inbox_processed']) . '</b></p>'
        . '<p>رایانه‌هایی که کمتر از نیم فیلد خودکار دارند: <b>' . number_format((int) $d['completeness']['below_half']) . '</b> از '
        . number_format((int) $d['completeness']['checked']) . '</p></div></div>';

    if ((array) $d['recent_events'] !== []) {
        echo '<h3 style="margin-top:16px">آخرین رویدادها</h3><div class="table-scroll"><table class="data-table"><thead><tr><th>رایانه</th><th>رویداد</th><th>زمان</th></tr></thead><tbody>';
        foreach ((array) $d['recent_events'] as $event) {
            echo '<tr><td>' . e((string) ($event['hostname'] ?? '—')) . '</td><td>' . e(hwi_event_label((string) ($event['event_type'] ?? ''))) . '</td><td dir="ltr">' . e((string) ($event['occurred_at'] ?? '')) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</section>';
}

/** Every computer with its network identity and switch attachment. */
function hwi_report_network(PDO $pdo): never
{
    $header = ['رایانه', 'IP', 'مک‌آدرس', 'کارت شبکه', 'نام سوییچ', 'آی‌پی سوییچ', 'پورت سوییچ', 'آخرین برداشت'];
    $manualStmt = $pdo->prepare('SELECT profile_json FROM hardware_inventory_profiles WHERE agent_id = ? LIMIT 1');
    $rows = (static function () use ($pdo, $manualStmt): Generator {
        foreach (hwi_latest_snapshots($pdo) as $row) {
            $auto = hwi_profile_auto_values($row['payload']);
            $manualStmt->execute([(int) $row['agent_id']]);
            $manualRaw = (string) ($manualStmt->fetchColumn() ?: '{}');
            $manual = json_decode($manualRaw, true);
            $manual = is_array($manual) ? $manual : [];
            $overrides = hwi_profile_auto_overrides($manualRaw);
            if ($overrides !== []) $auto = hwi_profile_apply_overrides($auto, $overrides);
            unset($manual['_auto_overrides']);
            yield [
                (string) $row['hostname'],
                hwi_profile_text($auto['ip_address'] ?? ''),
                hwi_profile_text($auto['mac_address'] ?? ''),
                hwi_profile_text($auto['netcard'] ?? ''),
                (string) ($manual['switch_name'] ?? ''),
                (string) ($manual['switch_ip'] ?? ''),
                (string) ($manual['switch_port'] ?? ''),
                (string) $row['captured_at'],
            ];
        }
    })();
    hwi_excel_download('hardware-network-' . date('Ymd-His') . '.xlsx', 'شبکه و اتصال سوییچ', $header, $rows);
}

/** Computers whose profile is not complete, with the missing automatic fields. */
function hwi_report_incomplete(PDO $pdo): never
{
    $header = ['رایانه', 'درصد کامل‌بودن (خودکار)', 'خودکار پرشده', 'خودکار قابل‌اعمال', 'فیلدهای خودکار خالی', 'فیلدهای دستی خالی'];
    $manualStmt = $pdo->prepare('SELECT profile_json FROM hardware_inventory_profiles WHERE agent_id = ? LIMIT 1');
    $rows = (static function () use ($pdo, $manualStmt): Generator {
        foreach (hwi_latest_snapshots($pdo) as $row) {
            $auto = hwi_profile_auto_values($row['payload']);
            $manualStmt->execute([(int) $row['agent_id']]);
            $manualRaw = (string) ($manualStmt->fetchColumn() ?: '{}');
            $manual = json_decode($manualRaw, true);
            $manual = is_array($manual) ? $manual : [];
            // Corrections on the auto-but-correctable fields are not manual fields;
            // counting them would inflate the "filled manually" figure.
            $overrides = hwi_profile_auto_overrides($manualRaw);
            if ($overrides !== []) $auto = hwi_profile_apply_overrides($auto, $overrides);
            unset($manual['_auto_overrides']);
            $stats = hwi_profile_completeness($auto, $manual);
            if ((int) $stats['auto_percent'] >= 100) continue;
            $labels = [];
            foreach (hwi_profile_columns() as $column) {
                if (!empty($column['auto']) && in_array($column['key'], (array) $stats['auto_missing'], true)) $labels[] = $column['label'];
            }
            $manualLabels = [];
            foreach (hwi_profile_columns() as $column) {
                if (empty($column['auto']) && in_array($column['key'], (array) $stats['manual_missing'], true)) $manualLabels[] = $column['label'];
            }
            yield [
                (string) $row['hostname'],
                (int) $stats['auto_percent'],
                (int) $stats['auto_filled'],
                (int) $stats['auto_total'],
                implode('، ', $labels),
                implode('، ', $manualLabels),
            ];
        }
    })();
    hwi_excel_download('hardware-incomplete-' . date('Ymd-His') . '.xlsx', 'شناسنامه‌های ناقص', $header, $rows);
}

/** Audit trail as a spreadsheet (who did what, on which computer). */
function hwi_report_events(PDO $pdo): never
{
    $stmt = $pdo->query('SELECT e.occurred_at, a.hostname, e.event_type, e.payload_json
        FROM hardware_inventory_events e LEFT JOIN hardware_inventory_agents a ON a.id = e.agent_id
        ORDER BY e.id DESC LIMIT 20000');
    $rows = (static function () use ($stmt): Generator {
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $payload = json_decode((string) ($row['payload_json'] ?? ''), true);
            $summary = [];
            if (is_array($payload)) foreach ($payload as $key => $value) {
                if (is_scalar($value) && !is_bool($value)) $summary[] = $key . '=' . $value;
            }
            yield [
                (string) ($row['occurred_at'] ?? ''),
                (string) ($row['hostname'] ?? '—'),
                hwi_event_label((string) ($row['event_type'] ?? '')),
                implode('، ', array_slice($summary, 0, 6)),
            ];
        }
    })();
    hwi_excel_download('hardware-events-' . date('Ymd-His') . '.xlsx', 'تاریخچهٔ رویدادها', ['زمان', 'رایانه', 'رویداد', 'جزئیات'], $rows);
}
