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
        $data['inbox_pending'] = hwi_inbox_pending();
    } catch (Throwable) {
    }
    try {
        $data['inbox_processed'] = hwi_inbox_processed();
    } catch (Throwable) {
    }
    try {
        $data['handovers'] = (int) $pdo->query('SELECT COUNT(*) FROM hardware_inventory_handovers')->fetchColumn();
        $data['last_handover'] = $pdo->query('SELECT MAX(printed_at) FROM hardware_inventory_handovers')->fetchColumn() ?: null;
    } catch (Throwable) {
    }

    /**
     * Distributions over the newest snapshot of every computer.
     *
     * They are built with hwi_profile_auto_values() — the exact function the
     * identification sheet uses — instead of a JSON path, so the dashboard card and
     * the computer page can never disagree about a computer's OS/model/vendor. The
     * OS caption is also shortened («Microsoft Windows 11 Pro» → «Windows 11 Pro»)
     * so one Windows build does not split into two rows for two Microsoft spellings.
     */
    $distribute = static function (callable $labelOf, int $limit) use ($pdo): array {
        $counts = [];
        try {
            // Match the application-wide latest rule (captured_at DESC, id DESC),
            // rather than assuming higher ids always mean newer capture times.
            $latest = '(SELECT s1.agent_id, MAX(s1.id) AS id
                FROM hardware_inventory_snapshots s1
                JOIN (SELECT agent_id, MAX(captured_at) AS captured_at
                      FROM hardware_inventory_snapshots GROUP BY agent_id) latest_capture
                  ON latest_capture.agent_id=s1.agent_id AND latest_capture.captured_at=s1.captured_at
                GROUP BY s1.agent_id)';
            $stmt = $pdo->query('SELECT s.payload_json FROM hardware_inventory_snapshots s JOIN ' . $latest . ' l ON l.id = s.id');
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $json) {
                $payload = json_decode((string) $json, true);
                if (!is_array($payload)) continue;
                $label = trim((string) $labelOf($payload, hwi_profile_auto_values($payload)));
                if ($label === '') continue;
                $counts[$label] = ($counts[$label] ?? 0) + 1;
            }
        } catch (Throwable) {
        }
        arsort($counts);
        $rows = [];
        foreach (array_slice($counts, 0, $limit, true) as $label => $total) {
            $rows[] = ['label' => (string) $label, 'total' => (int) $total];
        }
        return $rows;
    };
    $data['os_top'] = $distribute(static function (array $payload, array $auto): string {
        // «Microsoft Windows 11 Pro» and «Windows 11 Pro» are the same system.
        return trim((string) preg_replace('/^Microsoft\s+/i', '', (string) ($auto['os_name'] ?? '')));
    }, 12);
    $data['model_top'] = $distribute(static fn(array $payload, array $auto): string => (string) ($auto['machine_model'] ?? ''), 12);
    $data['manufacturer_top'] = $distribute(static function (array $payload, array $auto): string {
        // There is no separate manufacturer field: the sheet shows «سازنده + مدل» as
        // the machine model, so the vendor is the collected manufacturer when present
        // and otherwise the first word of that combined string.
        $manufacturer = trim((string) (($payload['computer']['manufacturer'] ?? '')));
        if ($manufacturer !== '') return $manufacturer;
        $model = trim((string) ($auto['machine_model'] ?? ''));
        return $model === '' ? '' : (string) strtok($model, ' ');
    }, 12);

    try {
        $checked = 0;
        $sum = 0;
        $below = 0;
        $autoStmt = $pdo->prepare('SELECT payload_json FROM hardware_inventory_snapshots WHERE agent_id = ? ORDER BY captured_at DESC, id DESC LIMIT 1');
        $manualStmt = hwi_profile_report_statement($pdo);
        foreach ($pdo->query('SELECT id FROM hardware_inventory_agents WHERE is_enabled = 1 ORDER BY id LIMIT 400')->fetchAll(PDO::FETCH_COLUMN) as $agentId) {
            $autoStmt->execute([(int) $agentId]);
            $payload = json_decode((string) ($autoStmt->fetchColumn() ?: '{}'), true);
            $manualStmt->execute([(int) $agentId]);
            $profile = $manualStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            $manualRaw = (string) ($profile['profile_json'] ?? '{}');
            $auto = is_array($payload) ? hwi_profile_auto_values($payload, $profile) : [];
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

/** One distribution table: [label => count] as an ordered list, not a squeezed bar. */
function hwi_dashboard_bars(array $rows, int $max = 8, string $empty = 'داده‌ای برای نمایش نیست.'): string
{
    if ($rows === []) return '<p class="muted hwi-dist-empty">' . e($empty) . '</p>';
    $total = 0;
    foreach ($rows as $row) $total += (int) ($row['total'] ?? $row['count'] ?? 0);
    $total = max(1, $total);
    $html = '<div class="hwi-dist"><table class="hwi-dist-table"><tbody>';
    foreach (array_slice($rows, 0, $max) as $row) {
        $label = trim((string) ($row['label'] ?? $row['name'] ?? '—'));
        $count = (int) ($row['total'] ?? $row['count'] ?? 0);
        $share = (int) round($count * 100 / $total);
        $html .= '<tr><td class="hwi-dist-label" title="' . e($label) . '">' . e($label !== '' ? $label : 'نامشخص') . '</td>'
            . '<td class="hwi-dist-count">' . number_format($count) . '</td>'
            . '<td class="hwi-dist-share">' . $share . '٪</td>'
            . '<td class="hwi-dist-track"><span style="width:' . max(2, $share) . '%"></span></td></tr>';
    }
    return $html . '</tbody></table></div>';
}

function hwi_dashboard_styles(): string
{
    return '<style>
    .hwi-kpi-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:12px;margin-bottom:14px}
    .hwi-kpi{background:#fff;border:1px solid #e5e7eb;border-radius:14px;padding:14px 16px}
    .hwi-kpi b{display:block;font-size:1.65rem;line-height:1.2;color:#0f172a}
    .hwi-kpi span{color:#64748b;font-size:.85rem}
    .hwi-kpi.is-warn b{color:#b45309}.hwi-kpi.is-bad b{color:#b42318}.hwi-kpi.is-good b{color:#067647}
    .hwi-dist-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px;margin-bottom:14px}
    @media(max-width:1000px){.hwi-dist-grid{grid-template-columns:1fr}}
    .hwi-dist-card{margin:0}
    .hwi-dist{overflow:hidden}
    .hwi-dist-table{width:100%;border-collapse:collapse;font-size:.88rem}
    .hwi-dist-table td{padding:6px 4px;border-bottom:1px solid #f1f5f9;vertical-align:middle}
    .hwi-dist-table tr:last-child td{border-bottom:0}
    .hwi-dist-label{max-width:0;width:46%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .hwi-dist-count{width:52px;text-align:left;color:#0f172a;font-weight:600;font-variant-numeric:tabular-nums}
    .hwi-dist-share{width:46px;text-align:left;color:#64748b;font-variant-numeric:tabular-nums}
    .hwi-dist-track{width:30%;padding-left:0}
    .hwi-dist-track span{display:block;height:8px;border-radius:999px;background:linear-gradient(90deg,#2563eb,#38bdf8);min-width:4px}
    .hwi-dist-os .hwi-dist-track span{background:linear-gradient(90deg,#1d4ed8,#60a5fa)}
    .hwi-dist-model .hwi-dist-track span{background:linear-gradient(90deg,#0e7490,#22d3ee)}
    .hwi-dist-vendor .hwi-dist-track span{background:linear-gradient(90deg,#7c3aed,#c4b5fd)}
    .hwi-dist-empty{padding:10px 2px;font-size:.85rem}
    .hwi-collector-strip{margin:0}
    .hwi-strip-grid{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:10px}
    @media(max-width:900px){.hwi-strip-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
    .hwi-strip-cell{background:#f8fafc;border:1px solid #e5e7eb;border-radius:12px;padding:12px 14px;text-align:center}
    .hwi-strip-cell b{display:block;font-size:1.4rem;line-height:1.2;color:#0f172a;font-variant-numeric:tabular-nums}
    .hwi-strip-cell span{color:#64748b;font-size:.8rem}
    .hwi-strip-cell.is-warn{background:#fffbeb;border-color:#fde68a}.hwi-strip-cell.is-warn b{color:#b45309}
    .hwi-strip-cell.is-good{background:#f0fdf4;border-color:#bbf7d0}.hwi-strip-cell.is-good b{color:#067647}
    .hwi-strip-note{margin:10px 0 0;font-size:.8rem}
    </style>';
}

function hwi_view_dashboard(PDO $pdo): void
{
    $d = hwi_dashboard_data($pdo);
    echo hwi_dashboard_styles();
    echo '<section class="hwi-card"><div class="hwi-card-head"><h2>داشبورد موجودی</h2>'
        . '<span><a class="button" href="hardware-inventory.php?view=computers">رایانه‌ها و شناسنامه</a> '
        . '<a class="button secondary" href="hardware-inventory.php?view=reports">گزارش‌ها</a></span></div>'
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
        . $kpi('میانگین کامل‌بودن (حداکثر ۴۰۰ رایانهٔ فعال)', (int) $d['completeness']['avg_auto'] . '٪', (int) $d['completeness']['avg_auto'] >= 70 ? 'good' : 'warn')
        . $kpi('فرم‌های تحویل ثبت‌شده', number_format((int) $d['handovers']))
        . '</div>';

    // Three independent cards, one per distribution: OS, device model, manufacturer.
    // They share one style but never share one card, so a long model name cannot
    // squeeze the operating-system list.
    $distCards = [
        ['سیستم‌عامل‌ها', 'os_top', 'سیستم‌عاملی از برداشت‌ها خوانده نشده است؛ Collector یا Agent را بررسی کنید.', 'hwi-dist-os'],
        ['مدل دستگاه‌ها', 'model_top', 'مدل دستگاه در برداشت‌ها ثبت نشده است.', 'hwi-dist-model'],
        ['سازنده‌ها', 'manufacturer_top', 'سازنده در برداشت‌ها ثبت نشده است.', 'hwi-dist-vendor'],
    ];
    echo '<div class="hwi-dist-grid">';
    foreach ($distCards as [$distTitle, $distKey, $distEmpty, $distClass]) {
        echo '<section class="hwi-card hwi-dist-card ' . $distClass . '">'
            . '<div class="hwi-card-head"><h2>' . e($distTitle) . '</h2>'
            . '<span class="muted">' . number_format(count((array) $d[$distKey])) . ' مورد</span></div>'
            . hwi_dashboard_bars((array) $d[$distKey], 8, $distEmpty)
            . '</section>';
    }
    echo '</div>';

    // Collector intake: one full-width landscape strip under the three cards, as asked.
    $inboxPending = (int) $d['inbox_pending'];
    $inboxDone = (int) $d['inbox_processed'];
    echo '<section class="hwi-card hwi-collector-strip">'
        . '<div class="hwi-card-head"><h2>وضعیت ورودی Collector</h2><a class="button secondary" href="hardware-inventory.php?view=settings">تنظیمات ورودی</a></div>'
        . '<div class="hwi-strip-grid">'
        . '<div class="hwi-strip-cell' . ($inboxPending > 0 ? ' is-warn' : ' is-good') . '"><b>' . number_format($inboxPending) . '</b><span>فایل در انتظار پردازش</span></div>'
        . '<div class="hwi-strip-cell is-good"><b>' . number_format($inboxDone) . '</b><span>فایل پردازش‌شده</span></div>'
        . '<div class="hwi-strip-cell"><b>' . number_format((int) $d['completeness']['checked']) . '</b><span>رایانهٔ بررسی‌شده</span></div>'
        . '<div class="hwi-strip-cell' . ((int) $d['completeness']['below_half'] > 0 ? ' is-warn' : ' is-good') . '"><b>' . number_format((int) $d['completeness']['below_half']) . '</b><span>با کمتر از نیم فیلد خودکار</span></div>'
        . '<div class="hwi-strip-cell"><b>' . (int) $d['completeness']['avg_auto'] . '٪</b><span>میانگین کامل‌بودن (حداکثر ۴۰۰ رایانهٔ فعال) خودکار</span></div>'
        . '</div>'
        . '<p class="muted hwi-strip-note">پوشهٔ ورودی: <code dir="ltr">' . e(function_exists('hwi_inbox_dir') ? hwi_inbox_dir() : '—') . '</code>'
        . ' — شناسنامه‌های Collector همین‌جا خوانده می‌شوند.</p>'
        . '</section>';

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
            $overrides = hwi_profile_auto_overrides($manualRaw);
            if ($overrides !== []) $auto = hwi_profile_apply_overrides($auto, $overrides);
            yield [
                (string) $row['hostname'],
                hwi_profile_text($auto['ip_address'] ?? ''),
                hwi_profile_text($auto['mac_address'] ?? ''),
                hwi_profile_text($auto['netcard'] ?? ''),
                hwi_profile_text($auto['switch_name'] ?? ''),
                hwi_profile_text($auto['switch_ip'] ?? ''),
                hwi_profile_text($auto['switch_port'] ?? ''),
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
    $manualStmt = hwi_profile_report_statement($pdo);
    $rows = (static function () use ($pdo, $manualStmt): Generator {
        foreach (hwi_latest_snapshots($pdo) as $row) {
            $manualStmt->execute([(int) $row['agent_id']]);
            $profile = $manualStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            $manualRaw = (string) ($profile['profile_json'] ?? '{}');
            $auto = hwi_profile_auto_values($row['payload'], $profile);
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
