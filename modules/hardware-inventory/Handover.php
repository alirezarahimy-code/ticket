<?php
declare(strict_types=1);

/**
 * Hand-over forms (فرم تحویل دستگاه).
 *
 * The operator picks a computer, the form shows the recipient details that already
 * exist in the profile, and the print button produces an A4 page that is signed on
 * paper and filed physically. Every printed form is also stored here, with a snapshot
 * of the device details at that moment, so the module can prove later what was handed
 * over, to whom and when.
 */

/** Data needed for one hand-over form: device summary + recipient fields. */
function hwi_handover_context(PDO $pdo, int $agentId): ?array
{
    if ($agentId <= 0) return null;
    $agent = $pdo->prepare('SELECT id, hostname, asset_tag, agent_uuid FROM hardware_inventory_agents WHERE id = ? LIMIT 1');
    $agent->execute([$agentId]);
    $row = $agent->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;

    $snapshot = $pdo->prepare('SELECT payload_json, captured_at FROM hardware_inventory_snapshots WHERE agent_id = ? ORDER BY captured_at DESC, id DESC LIMIT 1');
    $snapshot->execute([$agentId]);
    $latest = $snapshot->fetch(PDO::FETCH_ASSOC) ?: ['payload_json' => '{}', 'captured_at' => null];
    $payload = json_decode((string) $latest['payload_json'], true);
    $payload = is_array($payload) ? $payload : [];

    $manual = [];
    $profile = $pdo->prepare('SELECT profile_json FROM hardware_inventory_profiles WHERE agent_id = ? LIMIT 1');
    $profile->execute([$agentId]);
    $rawManual = $profile->fetchColumn();
    if (is_string($rawManual)) {
        $decoded = json_decode($rawManual, true);
        $manual = is_array($decoded) ? $decoded : [];
    }

    $auto = function_exists('hwi_profile_auto_values') ? hwi_profile_auto_values($payload, hwi_profile_last_editor($pdo, $agentId)) : [];
    // The operator's corrections on the auto-but-correctable fields (switch triple)
    // must win over the collection everywhere — the hand-over paper is the signed
    // copy, so it must never print a stale collected value.
    if (function_exists('hwi_profile_auto_overrides') && function_exists('hwi_profile_apply_overrides')) {
        $auto = hwi_profile_apply_overrides($auto, hwi_profile_auto_overrides(is_string($rawManual) ? $rawManual : null));
    }
    $manual = array_filter($manual, static fn($k): bool => $k !== '_auto_overrides', ARRAY_FILTER_USE_KEY);
    $value = static fn(string $key): string => trim((string) (hwi_profile_text($auto[$key] ?? '') ?: ($manual[$key] ?? '')));

    return [
        'agent_id' => (int) $row['id'],
        'hostname' => (string) $row['hostname'],
        'asset_tag' => (string) ($row['asset_tag'] ?? ''),
        'captured_at' => (string) ($latest['captured_at'] ?? ''),
        'fields' => [
            'recipient_name' => trim((string) ($manual['owner_full_name'] ?? '')),
            'recipient_unit' => trim((string) ($manual['unit_name'] ?? '')),
            'recipient_personnel_number' => trim((string) ($manual['personnel_number'] ?? '')),
            'recipient_phone' => trim((string) ($manual['phone'] ?? '')),
            'device_model' => $value('machine_model'),
            'device_serial' => $value('machine_serial'),
            'device_os' => $value('os_name'),
            'device_cpu' => $value('cpu_model'),
            'device_ram' => $value('ram_total'),
            'device_disk' => trim($value('disk1_model') . ' ' . $value('disk1_capacity')),
            'device_monitor' => $value('monitor_model'),
            'device_ip' => $value('ip_address'),
            'device_mac' => $value('mac_address'),
            'plaque_number' => trim((string) ($manual['plaque_number'] ?? '')),
            'plaque_monitor' => trim((string) ($manual['plaque_monitor'] ?? '')),
            // The switch triple is collected automatically and correctable by hand.
            // Reading it from the manual JSON only made the printed form blank on
            // every machine whose switch data came from the collector.
            'switch_name' => $value('switch_name'),
            'switch_ip' => $value('switch_ip'),
            'switch_port' => $value('switch_port'),
            'record_number' => $value('record_number') ?: (string) $row['hostname'],
            'registrar_name' => hwi_profile_text($auto['registrar_name'] ?? ''),
        ],
    ];
}

/** Next form number, e.g. HWI-1403-0007 (year of the Jalali date, module prefix). */
function hwi_handover_next_number(PDO $pdo, ?string $jalaliYear = null): string
{
    $year = $jalaliYear !== null && trim($jalaliYear) !== ''
        ? trim($jalaliYear)
        : (function_exists('gregorian_to_jalali')
            ? (string) gregorian_to_jalali((int) date('Y'), (int) date('n'), (int) date('j'))[0]
            : date('Y'));
    $prefix = 'HWI-' . $year . '-';
    try {
        $stmt = $pdo->prepare('SELECT form_number FROM hardware_inventory_handovers WHERE form_number LIKE ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$prefix . '%']);
        $last = (string) ($stmt->fetchColumn() ?: '');
        $next = $last !== '' ? ((int) substr($last, strlen($prefix))) + 1 : 1;
    } catch (Throwable) {
        $next = 1;
    }
    return $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
}

/**
 * Store one printed form. Returns the row id, or 0 when the schema is not ready.
 *
 * @param array{agent_id:int,hostname:string,asset_tag?:string,recipient_name:string,recipient_unit?:string,
 *              recipient_personnel_number?:string,recipient_phone?:string,delivered_by?:string,notes?:string,device:array} $data
 */
function hwi_handover_record(PDO $pdo, array $data, int $userId = 0): int
{
    $agentId = (int) ($data['agent_id'] ?? 0);
    if ($agentId <= 0) return 0;
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $formNumber = hwi_handover_next_number($pdo);
        try {
            $stmt = $pdo->prepare('INSERT INTO hardware_inventory_handovers
                (agent_id, form_number, hostname, asset_tag, recipient_name, recipient_unit,
                 recipient_personnel_number, recipient_phone, delivered_by, device_json, notes, printed_by)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
            $stmt->execute([
                $agentId,
                $formNumber,
                (string) ($data['hostname'] ?? ''),
                (string) ($data['asset_tag'] ?? ''),
                (string) ($data['recipient_name'] ?? ''),
                (string) ($data['recipient_unit'] ?? ''),
                (string) ($data['recipient_personnel_number'] ?? ''),
                (string) ($data['recipient_phone'] ?? ''),
                (string) ($data['delivered_by'] ?? ''),
                json_encode($data['device'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
                (string) ($data['notes'] ?? ''),
                $userId > 0 ? $userId : null,
            ]);
            return (int) $pdo->lastInsertId();
        } catch (Throwable $error) {
            // Only a duplicate unique key is eligible for a fresh-number retry.
            if ($error instanceof PDOException && (int) ($error->errorInfo[1] ?? 0) === 1062) continue;
            if (function_exists('app_error_log')) app_error_log('[hardware-inventory] handover insert failed.');
            return 0;
        }
    }
    if (function_exists('app_error_log')) app_error_log('[hardware-inventory] handover number contention.');
    return 0;
}

/** @return list<array> newest first */
function hwi_handover_list(PDO $pdo, int $limit = 50): array
{
    $limit = max(1, min(500, $limit));
    try {
        return $pdo->query('SELECT h.*, u.full_name AS printed_by_name, a.asset_tag AS current_asset_tag
            FROM hardware_inventory_handovers h
            LEFT JOIN users u ON u.id = h.printed_by
            LEFT JOIN hardware_inventory_agents a ON a.id = h.agent_id
            ORDER BY h.id DESC LIMIT ' . $limit)->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        return [];
    }
}

function hwi_handover_get(PDO $pdo, int $id): ?array
{
    if ($id <= 0) return null;
    try {
        $stmt = $pdo->prepare('SELECT h.*, u.full_name AS printed_by_name FROM hardware_inventory_handovers h
            LEFT JOIN users u ON u.id = h.printed_by WHERE h.id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Throwable) {
        return null;
    }
}

/** Editable fields of the picker form, trimmed to the column limits. */
function hwi_handover_public_fields(array $raw): array
{
    $clean = static function (mixed $value, int $limit): string {
        $text = trim((string) $value);
        return function_exists('mb_substr') ? mb_substr($text, 0, $limit) : substr($text, 0, $limit);
    };
    return [
        'recipient_name' => $clean($raw['recipient_name'] ?? '', 190),
        'recipient_unit' => $clean($raw['recipient_unit'] ?? '', 190),
        'recipient_personnel_number' => $clean($raw['recipient_personnel_number'] ?? '', 100),
        'recipient_phone' => $clean($raw['recipient_phone'] ?? '', 80),
        'delivered_by' => $clean($raw['delivered_by'] ?? '', 190),
        'notes' => $clean($raw['notes'] ?? '', 2000),
    ];
}

/** The A4 form exactly as it is printed, filled from a stored hand-over row. */
function hwi_handover_print_document(PDO $pdo, array $handover, bool $autoPrint = true, bool $terminate = true): void
{
    $device = json_decode((string) ($handover['device_json'] ?? '{}'), true);
    $device = is_array($device) ? $device : [];
    $value = static fn(string $key): string => trim((string) ($device[$key] ?? ''));
    $date = function_exists('persian_date') ? persian_date((string) ($handover['printed_at'] ?? '')) : (string) ($handover['printed_at'] ?? '');
    $row = static function (string $label, string $value, string $width = '50%'): string {
        return '<tr><th style="width:' . $width . '">' . e($label) . '</th><td>' . (trim($value) !== '' ? e($value) : '<span class="blank">&nbsp;</span>') . '</td></tr>';
    };
    header('Content-Type: text/html; charset=utf-8');
    // The site CSP is `script-src 'self' 'nonce-…'`: an inline <script> or an onclick=
    // without the nonce is simply dropped by the browser, which is exactly why pressing
    // «چاپ» never reached window.print(). The nonce below is the one from this request.
    $handoverNonce = function_exists('csp_nonce') ? (string) csp_nonce() : '';
    $handoverScript = static function (string $js) use ($handoverNonce): string {
        return '<script' . ($handoverNonce !== '' ? ' nonce="' . e($handoverNonce) . '"' : '') . '>' . $js . '</script>';
    };
    // سرتیترها با B Titr و متن فرم با B Nazanin؛ اگر این دو فونت روی رایانهٔ چاپ
    // نصب نباشند، فونت‌های همراه سامانه (Samim/Shabnam) جای آن‌ها می‌نشینند تا
    // فرم هرگز با فونت پیش‌فرض مرورگر چاپ نشود.
    echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8">'
        . '<title>فرم تحویل ' . e((string) ($handover['form_number'] ?? '')) . '</title>'
        . '<style>
        @font-face{font-family:"Samim";src:url("assets/fonts/Samim-Regular.woff2") format("woff2");font-weight:400;font-display:swap}
        @font-face{font-family:"Samim";src:url("assets/fonts/Samim-Bold.woff2") format("woff2");font-weight:700;font-display:swap}
        @font-face{font-family:"Shabnam";src:url("assets/fonts/Shabnam-Regular.woff2") format("woff2");font-weight:400;font-display:swap}
        @font-face{font-family:"Shabnam";src:url("assets/fonts/Shabnam-Bold.woff2") format("woff2");font-weight:700;font-display:swap}
        @page{size:A4;margin:12mm}
        *{box-sizing:border-box}
        body{font-family:"B Nazanin","B Nazanin Normal","Nazanin",Shabnam,"IRANSans",Tahoma,sans-serif;color:#111;margin:0;background:#fff;font-size:14px;line-height:1.9}
        .sheet{max-width:190mm;margin:0 auto;padding:6mm}
        header{display:flex;justify-content:space-between;align-items:flex-start;border-bottom:2px solid #111;padding-bottom:6px;margin-bottom:12px}
        header h1,h2,h3,.titr{font-family:"B Titr","B Titr Bold","Titr",Samim,Tahoma,sans-serif;font-weight:700}
        header h1{font-size:19px;margin:0}
        header .meta{font-size:12px;text-align:left;direction:ltr}
        h2{font-size:15px;margin:14px 0 6px;padding-bottom:3px;border-bottom:1px solid #bbb}
        table{width:100%;border-collapse:collapse;margin-bottom:8px}
        th,td{border:1px solid #999;padding:5px 7px;text-align:right;vertical-align:top}
        th{background:#f2f4f7;font-family:"B Titr","B Titr Bold","Titr",Samim,Tahoma,sans-serif;font-weight:700;font-size:13px;width:34%}
        .blank{display:block;min-height:16px;border-bottom:1px dotted #bbb}
        .sign{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:18px}
        .sign div{border:1px solid #999;border-radius:6px;height:26mm;padding:6px;font-size:12px;color:#555}
        .sign b{color:#111;font-size:13px;font-family:"B Titr","B Titr Bold","Titr",Samim,Tahoma,sans-serif}
        .note{font-size:11.5px;color:#444;margin-top:10px;line-height:1.9}
        .actions{text-align:center;margin:0 0 14px}
        .actions button{font-family:inherit;padding:8px 22px;border-radius:8px;border:1px solid #1d4ed8;background:#1d4ed8;color:#fff;cursor:pointer}
        .actions a{font-family:inherit;margin-right:8px;color:#1d4ed8}
        .print-hint{font-size:12px;color:#666;margin-top:6px}
        ul{margin:4px 0 0;padding-right:18px}
        @media print{.actions{display:none}.print-hint{display:none}body{font-size:13px}.sheet{padding:0;max-width:none}}
        </style></head><body><div class="sheet">';
    echo '<div class="actions"><button type="button" id="hwi-handover-print">چاپ فرم تحویل</button>'
        . '<a href="hardware-inventory.php?view=handover">بازگشت</a>'
        . '<p class="print-hint">اگر پنجرهٔ چاپ باز نشد، کلیدهای Ctrl+P (یا ⌘+P) را بزنید.</p></div>';
    echo '<header><div><h1>فرم تحویل دستگاه رایانه</h1><div>شمارهٔ فرم: <b dir="ltr">' . e((string) ($handover['form_number'] ?? '')) . '</b></div></div>'
        . '<div class="meta">تاریخ: ' . e($date) . '<br>چاپ توسط: ' . e((string) ($handover['printed_by_name'] ?? '—')) . '</div></header>';

    echo '<h2>مشخصات تحویل‌گیرنده</h2><table>'
        . $row('نام و نام خانوادگی', (string) ($handover['recipient_name'] ?? ''))
        . $row('واحد / محل خدمت', (string) ($handover['recipient_unit'] ?? ''))
        . $row('شماره پرسنلی', (string) ($handover['recipient_personnel_number'] ?? ''))
        . $row('شماره تماس', (string) ($handover['recipient_phone'] ?? ''))
        . '</table>';

    echo '<h2>مشخصات دستگاه</h2><table>'
        . $row('نام کامپیوتر', (string) ($handover['hostname'] ?? ''))
        . $row('شناسهٔ شناسنامه', $value('record_number') ?: (string) ($handover['hostname'] ?? ''))
        . $row('آخرین ویرایشگر شناسنامه', $value('registrar_name'))
        . $row('شماره اموال / برچسب', (string) ($handover['asset_tag'] ?? ''))
        . $row('مدل دستگاه', $value('device_model'))
        . $row('سریال دستگاه', $value('device_serial'))
        . $row('سیستم‌عامل', $value('device_os'))
        . $row('پردازنده', $value('device_cpu'))
        . $row('حافظه (RAM)', $value('device_ram'))
        . $row('هارد دیسک', $value('device_disk'))
        . $row('مانیتور', $value('device_monitor'))
        . $row('پلاک کیس / مانیتور', trim($value('plaque_number') . ' / ' . $value('plaque_monitor')))
        . '</table>';

    echo '<h2>شبکه و محل اتصال</h2><table>'
        . $row('آی‌پی دستگاه', $value('device_ip'))
        . $row('مک‌آدرس', $value('device_mac'))
        . $row('نام سوییچ', $value('switch_name'))
        . $row('آی‌پی سوییچ', $value('switch_ip'))
        . $row('پورت متصل به سوییچ', $value('switch_port'))
        . '</table>';

    if (trim((string) ($handover['notes'] ?? '')) !== '') {
        echo '<h2>توضیحات</h2><p>' . nl2br(e((string) $handover['notes'])) . '</p>';
    }

    echo '<h2>تعهد تحویل‌گیرنده</h2><ul>'
        . '<li>دستگاه در وضعیت سالم و کامل تحویل گرفته شد و مشخصات بالا با دستگاه مطابقت دارد.</li>'
        . '<li>مسئولیت حفاظت فیزیکی و استفادهٔ صحیح از دستگاه بر عهدهٔ تحویل‌گیرنده است.</li>'
        . '<li>هرگونه جابه‌جایی، تعمیر یا تغییر قطعات فقط با هماهنگی واحد فناوری اطلاعات انجام می‌شود.</li>'
        . '<li>در صورت خرابی یا مفقودی، موضوع بلافاصله به واحد فناوری اطلاعات گزارش می‌شود.</li>'
        . '</ul>';

    echo '<div class="sign"><div><b>تحویل‌گیرنده</b><br>نام و امضا:<br><br><br>تاریخ:</div>'
        . '<div><b>تحویل‌دهنده / واحد فناوری اطلاعات</b><br>نام و امضا:<br><br><br>تاریخ:</div></div>';
    echo '<div class="note">این فرم در دو نسخه تنظیم می‌شود: یک نسخه برای تحویل‌گیرنده و یک نسخه برای بایگانی واحد فناوری اطلاعات. '
        . 'شمارهٔ فرم برای پیگیری در سامانه ثبت شده است.</div>';
    echo '</div>';
    // Wait for the webfonts before printing, otherwise the first page can print with
    // the fallback font. The button keeps working even if the automatic call is blocked
    // by the browser (some browsers ignore print() that is not user-initiated).
    echo $handoverScript(
        'function hwiHandoverPrint(){try{window.print();}catch(e){}}'
        . 'document.getElementById("hwi-handover-print").addEventListener("click",hwiHandoverPrint);'
        . ($autoPrint
            ? 'var fired=false;function auto(){if(fired){return;}fired=true;hwiHandoverPrint();}'
              . 'if(document.fonts&&document.fonts.ready){document.fonts.ready.then(function(){setTimeout(auto,300);});'
              . 'setTimeout(auto,1500);}else{window.addEventListener("load",function(){setTimeout(auto,450);});}'
            : '')
    );
    echo '</body></html>';
    // The print page ends the request (nothing else may run after a document). The
    // runtime test passes $terminate=false so it can inspect the very same HTML.
    if ($terminate) exit;
}

/** Picker + editable recipient fields + the list of printed forms. */
function hwi_view_handover(PDO $pdo, array $viewer, bool $canManage): void
{
    $agentId = max(0, (int) ($_GET['agent'] ?? 0));
    $context = $agentId > 0 ? hwi_handover_context($pdo, $agentId) : null;

    echo '<section class="hwi-card"><div class="hwi-card-head"><h2>فرم تحویل دستگاه</h2>'
        . '<span class="muted">رایانه را انتخاب کنید؛ اطلاعات تحویل‌گیرنده از شناسنامه خوانده می‌شود.</span></div>';

    echo '<form method="get" action="hardware-inventory.php" class="hwi-form-row" style="display:flex;gap:10px;flex-wrap:wrap;align-items:end">'
        . '<input type="hidden" name="view" value="handover">'
        . '<label style="flex:1;min-width:260px">انتخاب رایانه<select name="agent" required>'
        . '<option value="">— انتخاب کنید —</option>';
    $agents = $pdo->query('SELECT id, hostname, asset_tag FROM hardware_inventory_agents WHERE is_enabled = 1 ORDER BY hostname LIMIT 2000')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($agents as $agent) {
        $label = (string) $agent['hostname'] . (!empty($agent['asset_tag']) ? ' — ' . (string) $agent['asset_tag'] : '');
        echo '<option value="' . (int) $agent['id'] . '"' . ((int) $agent['id'] === $agentId ? ' selected' : '') . '>' . e($label) . '</option>';
    }
    echo '</select></label><button class="button secondary" type="submit">نمایش اطلاعات</button></form>';

    if ($context === null && $agentId > 0) {
        echo '<p class="muted">این رایانه در ماژول موجودی ثبت نشده است؛ ابتدا شناسنامهٔ آن را دریافت کنید.</p>';
    }

    if ($context !== null) {
        $field = static function (string $key) use ($context): string {
            return e((string) ($context['fields'][$key] ?? ''));
        };
        $input = static function (string $name, string $label, string $value, string $extra = '') use ($canManage): string {
            return '<label>' . e($label) . '<input name="' . e($name) . '" value="' . e($value) . '"' . ($canManage ? '' : ' readonly') . ' ' . $extra . '></label>';
        };
        echo '<div class="hwi-handover-preview" style="margin-top:16px;border:1px solid #e5e7eb;border-radius:12px;padding:14px">'
            . '<h3 style="margin-top:0">پیش‌نمایش مشخصات</h3>'
            . '<div class="table-scroll"><table class="data-table"><tbody>'
            . '<tr><th>نام کامپیوتر</th><td>' . e((string) $context['hostname']) . '</td><th>شماره اموال</th><td>' . ($context['asset_tag'] !== '' ? e((string) $context['asset_tag']) : '—') . '</td></tr>'
            . '<tr><th>مدل</th><td>' . $field('device_model') . '</td><th>سریال</th><td>' . $field('device_serial') . '</td></tr>'
            . '<tr><th>سیستم‌عامل</th><td>' . $field('device_os') . '</td><th>حافظه</th><td>' . $field('device_ram') . '</td></tr>'
            . '<tr><th>هارد</th><td>' . $field('device_disk') . '</td><th>مانیتور</th><td>' . $field('device_monitor') . '</td></tr>'
            . '<tr><th>IP</th><td dir="ltr">' . $field('device_ip') . '</td><th>سوییچ / پورت</th><td>' . $field('switch_name') . ' — ' . $field('switch_port') . '</td></tr>'
            . '</tbody></table></div>'
            . ($context['captured_at'] !== '' ? '<p class="muted">آخرین برداشت این رایانه: ' . e((string) $context['captured_at']) . '</p>' : '')
            . '</div>';

        echo '<form method="post" action="hardware-inventory.php?view=handover" style="margin-top:14px">' . csrf_field()
            . '<input type="hidden" name="hwi_action" value="save_handover">'
            . '<input type="hidden" name="agent_id" value="' . (int) $context['agent_id'] . '">'
            . '<div class="form-row" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:10px">'
            . $input('recipient_name', 'نام و نام خانوادگی تحویل‌گیرنده', (string) $context['fields']['recipient_name'])
            . $input('recipient_unit', 'واحد / محل خدمت', (string) $context['fields']['recipient_unit'])
            . ($canManage
                ? $input('recipient_personnel_number', 'شماره پرسنلی', (string) $context['fields']['recipient_personnel_number'])
                    . $input('recipient_phone', 'شماره تماس', (string) $context['fields']['recipient_phone'])
                : '')
            . $input('delivered_by', 'تحویل‌دهنده (واحد فناوری اطلاعات)', (string) ($viewer['full_name'] ?? ''))
            . '</div>'
            . '<label style="display:block;margin-top:10px">توضیحات (اختیاری)<textarea name="notes" rows="2" placeholder="مثلاً همراه دستگاه: کیبورد، ماوس، کابل برق"></textarea></label>'
            . ($canManage
                ? '<div style="margin-top:12px;display:flex;gap:10px;flex-wrap:wrap"><button class="button" type="submit">ثبت و چاپ فرم تحویل</button>'
                    . '<a class="button secondary" href="hardware-inventory.php?id=' . (int) $context['agent_id'] . '">مشاهدهٔ شناسنامه</a></div>'
                : '<p class="muted" style="margin-top:12px">برای ثبت و چاپ فرم، مجوز مدیریت لازم است.</p>')
            . '</form>';
    }
    echo '</section>';

    $forms = hwi_handover_list($pdo, 50);
    echo '<section class="hwi-card"><h2>فرم‌های ثبت‌شده</h2>';
    if ($forms === []) {
        echo '<p class="muted">هنوز فرم تحویلی ثبت نشده است.</p></section>';
        return;
    }
    echo '<div class="table-scroll"><table class="data-table"><thead><tr><th>شمارهٔ فرم</th><th>رایانه</th><th>تحویل‌گیرنده</th><th>واحد</th><th>تاریخ چاپ</th><th>چاپ‌کننده</th><th></th></tr></thead><tbody>';
    foreach ($forms as $form) {
        $date = function_exists('persian_date') ? persian_date((string) ($form['printed_at'] ?? '')) : (string) ($form['printed_at'] ?? '');
        echo '<tr><td dir="ltr"><b>' . e((string) $form['form_number']) . '</b></td>'
            . '<td>' . e((string) $form['hostname']) . '</td>'
            . '<td>' . e((string) $form['recipient_name']) . '</td>'
            . '<td>' . e((string) ($form['recipient_unit'] ?? '')) . '</td>'
            . '<td>' . e($date) . '</td>'
            . '<td>' . e((string) ($form['printed_by_name'] ?? '—')) . '</td>'
            . '<td>' . ($canManage ? '<a class="button secondary" target="_blank" rel="noopener" href="hardware-inventory.php?view=handover&amp;print=' . (int) $form['id'] . '">چاپ مجدد</a>' : '—') . '</td></tr>';
    }
    echo '</tbody></table></div></section>';
}
