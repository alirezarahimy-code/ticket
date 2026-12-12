<?php
declare(strict_types=1);

require_once __DIR__ . '/Profile.php';
require_once __DIR__ . '/Export.php';
require_once __DIR__ . '/Diagnostics.php';

/** Append-only module audit trail; never include tokens or raw inventory payloads. */
/**
 * Machine data (serials, models, versions, software names) must keep Latin digits and read
 * naturally even inside the RTL page. The global digit layer (lib/fa-digits.php) never touches
 * <code>, and dir="auto" lets the browser pick the direction from the content itself.
 * Without this a serial such as ENC-5521 was mistaken for a ticket code and printed as ENC-۵۵۲۱.
 */
function hwi_value_html(string $value): string
{
    $value = trim($value);
    return $value === '' ? '' : '<code class="hwi-val" dir="auto">' . e($value) . '</code>';
}

/**
 * The site CSP (script-src 'self' 'nonce-…') blocks inline event attributes, so every interaction of the
 * module uses data-hwi-* attributes handled by this single nonce'd script (event delegation).
 */
function hwi_behavior_script(): string
{
    $js = "(function(){document.addEventListener('click',function(e){var t=e.target.closest('[data-hwi-select-all],[data-hwi-copy],[data-hwi-print],[data-hwi-select],[data-hwi-confirm]');if(!t)return;"
        . "if(t.hasAttribute('data-hwi-confirm')&&!window.confirm(t.getAttribute('data-hwi-confirm'))){e.preventDefault();return;}"
        . "if(t.hasAttribute('data-hwi-select-all')){document.querySelectorAll(t.getAttribute('data-hwi-select-all')).forEach(function(x){x.checked=t.checked;});}"
        . "else if(t.hasAttribute('data-hwi-copy')){var el=document.getElementById(t.getAttribute('data-hwi-copy'));if(el&&navigator.clipboard){navigator.clipboard.writeText(el.value);}}"
        . "else if(t.hasAttribute('data-hwi-print')){window.print();}"
        . "else if(t.hasAttribute('data-hwi-select')){t.select();}});})();";
    $nonce = function_exists('csp_nonce') ? csp_nonce() : '';
    return '<script' . ($nonce !== '' ? ' nonce="' . e($nonce) . '"' : '') . '>' . $js . '</script>';
}

/**
 * The module carries its own layout rules so it looks the same on every install:
 * KPI cards run horizontally and wrap below each other, section cards sit in a
 * responsive two/three-column grid, and tables keep their cells aligned.
 * Inline styles need no extra request and the site CSP already allows style-src
 * 'unsafe-inline'.
 */
/** Single source of truth for "is this request HTTPS?" (proxy headers included). */
function hwi_is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    foreach (['REQUEST_SCHEME', 'HTTP_X_FORWARDED_PROTO'] as $key) {
        if (strtolower(trim((string) ($_SERVER[$key] ?? ''))) === 'https') {
            return true;
        }
    }
    return false;
}

function hwi_styles(): string
{
    return '<style>'
        . '.hwi-shell{display:block}'
        . '.hwi-hero{display:flex;gap:18px;flex-wrap:wrap;justify-content:space-between;align-items:center;'
        . 'padding:22px 24px;border-radius:18px;border:1px solid var(--line,#e3e9e5);'
        . 'background:linear-gradient(135deg,rgba(23,79,67,.07),rgba(23,79,67,.01))}'
        . '.hwi-hero h1{margin:4px 0 6px;font-size:24px}'
        . '.hwi-hero p{margin:0;max-width:70ch;line-height:1.9;color:var(--muted,#5b6b63)}'
        . '.hwi-kpi{display:grid;grid-template-columns:repeat(auto-fit,minmax(168px,1fr));gap:12px;margin:16px 0}'
        . '.hwi-kpi article{display:flex;flex-direction:column;gap:6px;padding:16px 18px;border-radius:15px;'
        . 'border:1px solid var(--line,#e3e9e5);background:var(--white,#fff);text-align:right}'
        . '.hwi-kpi span{font-size:12px;color:var(--muted,#5b6b63);line-height:1.7}'
        . '.hwi-kpi strong{font-size:27px;line-height:1.1}'
        . '.hwi-kpi small{font-size:11px;color:var(--muted,#5b6b63)}'
        . '.hwi-kpi .stat-card{display:flex;flex-direction:column;align-items:stretch;gap:6px;text-align:right;border-radius:15px}'
        . '.hwi-kpi .stat-card span{font-size:12px;line-height:1.75;color:var(--muted,#5b6b63)}'
        . '.hwi-kpi .stat-card strong{font-size:26px;line-height:1.15}'
        . '.hwi-cards>*{min-width:0}'
        . '.hwi-cards .stat-card{display:flex;flex-direction:column;align-items:stretch;gap:6px;text-align:right}'
        . '.hwi-cards .stat-card strong{font-size:1.05rem}'
        . '.hwi-cards .stat-card span{font-size:12.5px;line-height:1.85;color:var(--muted,#5b6b63)}'
        // Every tab shows its cards as full-width landscape strips: the title sits in a
        // narrow column and the content fills the rest, so nothing is squeezed anymore.
        . '.hwi-cards{display:grid;grid-template-columns:1fr;gap:14px;align-items:stretch;margin:14px 0}'
        . '.hwi-cards>section,.hwi-cards>.card{display:grid;grid-template-columns:minmax(160px,220px) minmax(0,1fr);'
        . 'column-gap:20px;row-gap:8px;align-items:start}'
        . '.hwi-cards>section>h2,.hwi-cards>section>h3,.hwi-cards>.card>h2,.hwi-cards>.card>h3{grid-column:1;'
        . 'font-size:15px;line-height:1.7;align-self:start;margin:0}'
        . '.hwi-cards>section>*:not(h2):not(h3),.hwi-cards>.card>*:not(h2):not(h3){grid-column:2}'
        . '.hwi-cards>section>p,.hwi-cards>.card>p{margin:0 0 6px}'
        . '.hwi-cards>section.hwi-wide,.hwi-cards>.card.hwi-wide{grid-template-columns:1fr}'
        // A card that carries a wide table (or has no heading) becomes a single full-width column.
        . '@supports selector(:has(*)){'
        . '.hwi-cards>section:has(.table-scroll),.hwi-cards>.card:has(.table-scroll),'
        . '.hwi-cards>section:not(:has(>h2)):not(:has(>h3)),.hwi-cards>.card:not(:has(>h2)):not(:has(>h3)){grid-template-columns:1fr}'
        . '.hwi-cards>section:has(.table-scroll)>*,.hwi-cards>.card:has(.table-scroll)>*,'
        . '.hwi-cards>section:not(:has(>h2)):not(:has(>h3))>*,.hwi-cards>.card:not(:has(>h2)):not(:has(>h3))>*{grid-column:1}}'
        . '@media (max-width:820px){.hwi-cards>section,.hwi-cards>.card{grid-template-columns:1fr;row-gap:6px}'
        . '.hwi-cards>section>h2,.hwi-cards>section>h3,.hwi-cards>.card>h2,.hwi-cards>.card>h3,'
        . '.hwi-cards>section>*:not(h2):not(h3),.hwi-cards>.card>*:not(h2):not(h3){grid-column:1}}'
        . '.hwi-card{padding:18px;border-radius:16px;border:1px solid var(--line,#e3e9e5);background:var(--white,#fff);margin:14px 0}'
        . '.hwi-cards h2,.hwi-card h2,.hwi-cards h3{margin:0 0 8px;font-size:16px;line-height:1.6}'
        . '.hwi-cards p,.hwi-card p{margin:6px 0;line-height:1.9}'
        . '.hwi-actions{display:flex;gap:8px;flex-wrap:wrap;margin-top:12px;align-items:center}'
        . '.hwi-actions form{margin:0}'
        . '.hwi-facts{display:flex;flex-wrap:wrap;gap:8px 18px;margin:8px 0 0;padding:0;list-style:none;font-size:13px}'
        . '.hwi-facts li{color:var(--muted,#5b6b63)}'
        . '.hwi-facts b{color:inherit}'
        . '.hwi-cards table.data-table td,.hwi-card table.data-table td,.hwi-cards table.data-table th,.hwi-card table.data-table th{vertical-align:middle}'
        . '.hwi-cards details>summary{cursor:pointer;color:var(--muted,#5b6b63);margin-top:8px}'
        . '.hwi-cards code,.hwi-facts code,.hwi-hero code{overflow-wrap:anywhere;word-break:break-word;direction:ltr;unicode-bidi:plaintext}'
        . '.hwi-cards .form-row,.hwi-card .form-row{display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end}'
        . '.hwi-cards input,.hwi-cards select,.hwi-cards textarea{max-width:100%}'
        . '.hwi-cards table.data-table{width:100%}'
        . '.hwi-cards table.data-table td{white-space:normal}'
        . '@media (max-width:640px){.hwi-hero{padding:16px}.hwi-kpi strong{font-size:22px}}'
        . '</style>';
}

function hwi_record_event(PDO $pdo, int $agentId, string $eventType, array $details = [], ?int $actorId = null): void
{
    $uuid = sprintf('%04x%04x-%04x-4%03x-%04x-%04x%04x%04x', random_int(0,65535), random_int(0,65535), random_int(0,65535), random_int(0,4095), random_int(0,16383) | 32768, random_int(0,65535), random_int(0,65535), random_int(0,65535));
    $json = json_encode(['actor_id'=>$actorId, 'details'=>$details], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $pdo->prepare('INSERT INTO hardware_inventory_events (agent_id,event_uuid,event_type,occurred_at,payload_json) VALUES (?,?,?,?,?)')
        ->execute([$agentId, $uuid, $eventType, date('Y-m-d H:i:s'), is_string($json) ? $json : '{}']);
}

require_once __DIR__ . '/DomainIntegration.php';
require_once __DIR__ . '/Ingest.php';
require_once __DIR__ . '/AssetBridge.php';
require_once __DIR__ . '/Dashboard.php';
require_once __DIR__ . '/Handover.php';
require_once __DIR__ . '/Views.php';

/** Independent Hardware Inventory workspace; all device data is read from module-owned tables. */
function hardware_inventory_render_page(): never
{
    $viewer = require_permission('hardware_inventory.view');
    $canManage = user_can($viewer, 'hardware_inventory.manage');
    $canExport = user_can($viewer, 'hardware_inventory.export');
    if (!is_global_ticket_role((string) ($viewer['role'] ?? '')) && user_service_group($viewer) !== 'it') {
        security_log_access_denied($viewer, 'hardware_inventory.scope.it', 'hardware-inventory');
        http_response_code(403);
        exit('این بخش فقط برای مدیران سامانه و کاربران مجاز حوزه IT قابل دسترسی است.');
    }

    // A half-installed module must explain itself instead of throwing a database error.
    $hwiInstall = hwi_installation_status(db());
    if (!$hwiInstall['ok']) {
        render_header('نصب ناقص ماژول موجودی سخت‌افزار', $viewer);
        echo hwi_styles();
        echo '<section class="card" style="padding:18px"><h2>نصب ماژول کامل نیست</h2>'
            . '<p>جدول‌ها یا مهاجرت‌های ماژول ناقص‌اند؛ تا تکمیل آن‌ها این صفحه کار نمی‌کند. هیچ تغییری در داده‌ها انجام نشد.</p>'
            . '<div class="table-scroll"><table class="data-table"><thead><tr><th>مهاجرت</th><th>وضعیت</th></tr></thead><tbody>';
        foreach ($hwiInstall['applied'] as $migration => $done) {
            echo '<tr><td><code dir="ltr">' . e($migration) . '</code></td><td>' . ($done ? 'ثبت‌شده' : '<strong>اجرا نشده</strong>') . '</td></tr>';
        }
        echo '</tbody></table></div>';
        echo '<p><strong>دلیل توقف:</strong> ' . e(implode('؛ ', (array) $hwiInstall['reasons'])) . '</p>';
        $missingTables = array_keys(array_filter($hwiInstall['tables'], static fn (bool $v): bool => !$v));
        if ($missingTables !== []) {
            echo '<p>جدول‌های غایب: <code dir="ltr">' . e(implode(', ', $missingTables)) . '</code></p>';
        }
        $missingColumns = array_keys(array_filter($hwiInstall['columns'], static fn (bool $v): bool => !$v));
        if ($missingColumns !== []) {
            echo '<p>ستون‌های غایب: <code dir="ltr">' . e(implode(', ', $missingColumns)) . '</code></p>';
        }
        echo '<p>هر فایل ثبت‌نشده را با mysql اجرا کنید؛ مثال: '
            . '<code dir="ltr">mysql -u USER -p DBNAME &lt; migrations/043-hardware-inventory-core.sql</code></p></section>';
        render_footer();
        exit;
    }

    if (session_status() === PHP_SESSION_NONE) session_start();
    /**
     * Guard the long-running actions against double submits and impatient refreshes.
     * A refused run leaves no partial state behind.
     */
    $hwiRequireActionBudget = static function (string $action, int $actorId, int $limit, int $window) : void {
        if (!hwi_module_throttle(db(), 'action', $action . ':' . $actorId, $limit, $window)) {
            flash('error', 'درخواست قبلی همین عملیات هنوز در حال اجراست یا بیش از حد مجاز تکرار شده؛ چند لحظه بعد دوباره تلاش کنید.');
            header('Location: hardware-inventory.php', true, 303);
            exit;
        }
    };


    $selectedId = max(0, (int) ($_GET['id'] ?? 0));
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST' && $selectedId === 0) {
        require_csrf();
        $hwiAction = (string) ($_POST['hwi_action'] ?? '');
        if ($hwiAction === 'discover_domain') {
            require_permission('hardware_inventory.manage');
            $hwiRequireActionBudget($hwiAction, (int) ($viewer['id'] ?? 0), 6, 60);
            $found = hwi_domain_discover(10000);
            $_SESSION['hwi_domain_computers'] = hwi_domain_session_rows($found);
            $_SESSION['hwi_domain_selected'] = [];
            flash('success', count($found) . ' رایانه از Active Directory دریافت شد. هنوز هیچ بررسی شبکه‌ای اجرا نشده است.');
            header('Location: hardware-inventory.php', true, 303);
            exit;
        }
        if ($hwiAction === 'probe_domain_selected') {
            require_permission('hardware_inventory.manage');
            $hwiRequireActionBudget($hwiAction, (int) ($viewer['id'] ?? 0), 6, 120);
            $selectedHosts = hwi_domain_selected_from_discovery((array) ($_POST['domain_hosts'] ?? []), (array) ($_SESSION['hwi_domain_computers'] ?? []));
            $probeResults = hwi_domain_probe_selected($selectedHosts);
            $computers = is_array($_SESSION['hwi_domain_computers'] ?? null) ? $_SESSION['hwi_domain_computers'] : [];
            $_SESSION['hwi_domain_selected'] = array_values(array_map(static fn(array $r): string => $r['hostname'], $probeResults));
            foreach ($computers as &$pc) {
                $key = strtolower((string) ($pc['hostname'] ?? ''));
                if (isset($probeResults[$key])) {
                    $pc['online'] = $probeResults[$key]['online'];
                    $pc['scanned_at'] = $probeResults[$key]['scanned_at'];
                }
            }
            unset($pc);
            $_SESSION['hwi_domain_computers'] = hwi_domain_session_rows($computers);
            $onlineCount = count(array_filter($probeResults, static fn(array $r): bool => $r['online']));
            flash('success', count($probeResults) . ' رایانه انتخاب‌شده بررسی شد؛ ' . $onlineCount . ' آنلاین و ' . (count($probeResults) - $onlineCount) . ' آفلاین/غیرقابل‌دسترسی.');
            header('Location: hardware-inventory.php', true, 303);
            exit;
        }
        if ($hwiAction === 'deploy_domain_selected') {
            require_permission('hardware_inventory.manage');
            $hwiRequireActionBudget($hwiAction, (int) ($viewer['id'] ?? 0), 3, 300);
            $deployment = hwi_domain_deploy_selected(
                hwi_domain_selected_from_discovery((array) ($_POST['domain_hosts'] ?? []), (array) ($_SESSION['hwi_domain_computers'] ?? [])),
                ['username'=>(string)($_POST['domain_username'] ?? ''),'password'=>(string)($_POST['domain_password'] ?? '')],
                $viewer
            );
            $_SESSION['hwi_domain_selected'] = array_values(array_map(static fn(array $r): string => (string)$r['hostname'], array_filter($deployment['results'], static fn(array $r): bool => in_array($r['status'], ['deployed','failed','offline'], true))));
            $_SESSION['hwi_deploy_results_once'] = $deployment['results'];
            $_SESSION['hwi_agent_tokens_once'] = $deployment['tokens'];
            $deployedCount = count(array_filter($deployment['results'], static fn(array $r): bool => $r['status'] === 'deployed'));
            $failedCount = count(array_filter($deployment['results'], static fn(array $r): bool => $r['status'] === 'failed'));
            flash($failedCount > 0 ? 'warning' : 'success', $deployedCount . ' Agent نصب و سرویس آن راه‌اندازی شد؛ دریافت اولین شناسنامه در انتظار است. ' . $failedCount . ' مورد ناموفق و ' . $deployment['offline'] . ' مورد آفلاین بود.');
            header('Location: hardware-inventory.php', true, 303);
            exit;
        }
        if ($hwiAction === 'register_domain_selected') {
            require_permission('hardware_inventory.manage');
            $result = hwi_domain_register_selected(hwi_domain_selected_from_discovery((array)($_POST['domain_hosts'] ?? []), (array) ($_SESSION['hwi_domain_computers'] ?? [])), $viewer);
            $_SESSION['hwi_agent_tokens_once'] = $result['tokens'];
            $_SESSION['hwi_domain_registration_result'] = $result['devices'];
            $_SESSION['hwi_domain_registration_errors_once'] = $result['errors'] ?? [];
            $registrationErrors = count((array) ($result['errors'] ?? []));
            $issuedTokens = count((array) ($result['tokens'] ?? []));
            $registrationMessage = count($result['devices']) . ' رایانه در ماژول شناسایی شد؛ ' . $registrationErrors . ' مورد رد شد.';
            // Registering without deployment issues no token: claiming "the token is shown
            // once" here made operators wait for a card that never appeared.
            $registrationMessage .= $issuedTokens > 0
                ? ' توکن ' . $issuedTokens . ' رایانهٔ جدید فقط همین‌بار نمایش داده می‌شود.'
                : ' برای دریافت توکن، «نصب خودکار Agent» را اجرا کنید یا از صفحهٔ هر رایانه توکن صادر کنید.';
            flash($registrationErrors > 0 ? 'warning' : 'success', $registrationMessage);
            header('Location: hardware-inventory.php', true, 303);
            exit;
        }
        if ($hwiAction === 'save_agent_transport') {
            require_permission('hardware_inventory.manage');
            $allowHttp = (string) ($_POST['allow_http'] ?? '0') === '1' ? '1' : '0';
            save_setting('hwi_agent_allow_http', $allowHttp);
            flash($allowHttp === '1' ? 'warning' : 'success', $allowHttp === '1'
                ? 'اجازهٔ HTTP روشن شد: توکن Agent روی شبکه به‌صورت غیررمزنگاری‌شده منتقل می‌شود. فقط در شبکهٔ داخلی و مطمئن استفاده کنید.'
                : 'حمل‌ونقل Agent به HTTPS محدود شد.');
            header('Location: hardware-inventory.php?view=settings', true, 303);
            exit;
        }
        if ($hwiAction === 'save_retention') {
            require_permission('hardware_inventory.manage');
            // Both limits are opt-in: 0 keeps everything. A non-zero value is stored with
            // an explicit warning in the UI so nobody deletes history by accident.
            $snapshotCap = max(0, min(1000, (int) ($_POST['snapshot_max'] ?? 0)));
            $inboxDays = max(0, min(3650, (int) ($_POST['inbox_keep_days'] ?? 0)));
            save_setting('hwi_snapshot_max', (string) $snapshotCap);
            save_setting('hwi_inbox_keep_days', (string) $inboxDays);
            flash('success', $snapshotCap === 0 && $inboxDays === 0
                ? 'حذف خودکار خاموش است: هیچ داده‌ای پاک نمی‌شود.'
                : 'سیاست نگهداشت ذخیره شد؛ تاریخچهٔ قدیمی‌تر از این سقف حذف می‌شود.');
            header('Location: hardware-inventory.php?view=settings', true, 303);
            exit;
        }
        if ($hwiAction === 'save_handover') {
            require_permission('hardware_inventory.manage');
            $handoverAgentId = max(0, (int) ($_POST['agent_id'] ?? 0));
            $handoverContext = hwi_handover_context(db(), $handoverAgentId);
            if ($handoverContext === null) {
                flash('error', 'رایانه انتخاب‌شده در ماژول موجودی پیدا نشد.');
                header('Location: hardware-inventory.php?view=handover', true, 303);
                exit;
            }
            $posted = hwi_handover_public_fields($_POST);
            if ($posted['recipient_name'] === '') {
                flash('error', 'نام تحویل‌گیرنده الزامی است.');
                header('Location: hardware-inventory.php?view=handover&agent=' . $handoverAgentId, true, 303);
                exit;
            }
            $handoverId = hwi_handover_record(db(), $posted + [
                'agent_id' => $handoverAgentId,
                'hostname' => (string) $handoverContext['hostname'],
                'asset_tag' => (string) $handoverContext['asset_tag'],
                'device' => array_merge((array) $handoverContext['fields'], [
                    'captured_at' => (string) $handoverContext['captured_at'],
                ]),
            ], (int) ($viewer['id'] ?? 0));
            if ($handoverId <= 0) {
                flash('error', 'ثبت فرم تحویل ناموفق بود؛ جدول فرم‌ها را بررسی کنید.');
                header('Location: hardware-inventory.php?view=handover&agent=' . $handoverAgentId, true, 303);
                exit;
            }
            if (function_exists('hwi_record_event')) {
                try { hwi_record_event(db(), $handoverAgentId, 'handover_printed', ['form_id' => $handoverId, 'recipient' => $posted['recipient_name']], (int) ($viewer['id'] ?? 0)); } catch (Throwable) {}
            }
            header('Location: hardware-inventory.php?view=handover&print=' . $handoverId, true, 303);
            exit;
        }
        if ($hwiAction === 'save_assets_bridge') {
            require_permission('hardware_inventory.manage');
            save_setting('hwi_assets_sync', empty($_POST['assets_sync']) ? '0' : '1');
            flash('success', empty($_POST['assets_sync'])
                ? 'همگام‌سازی با فهرست سیستم‌های مرکز درخواست خاموش شد؛ فهرست فعلی دست‌نخورده می‌ماند.'
                : 'همگام‌سازی روشن شد: رایانه‌های برداشت‌شده به فهرست «سیستم مرتبط» اضافه می‌شوند.');
            header('Location: hardware-inventory.php?view=settings', true, 303);
            exit;
        }
        if ($hwiAction === 'sync_assets_now') {
            require_permission('hardware_inventory.manage');
            $bridgeResult = function_exists('hwi_assets_sync_all') ? hwi_assets_sync_all(db()) : ['disabled' => true];
            if (!empty($bridgeResult['disabled'])) {
                flash('error', 'همگام‌سازی خاموش است؛ اول آن را روشن کنید.');
            } else {
                flash('success', 'همگام‌سازی انجام شد: ' . (int) ($bridgeResult['inserted'] ?? 0) . ' رایانهٔ تازه، '
                    . (int) ($bridgeResult['updated'] ?? 0) . ' به‌روزرسانی، ' . (int) ($bridgeResult['error'] ?? 0) . ' خطا.');
            }
            header('Location: hardware-inventory.php?view=settings', true, 303);
            exit;
        }
        if ($hwiAction === 'save_inbox_policy') {
            require_permission('hardware_inventory.manage');
            $requireAdHost = (string) ($_POST['require_ad_host'] ?? '0') === '1' ? '1' : '0';
            save_setting('hwi_inbox_require_ad_host', $requireAdHost);
            flash('success', $requireAdHost === '1'
                ? 'از این پس فقط رایانه‌هایی که در Active Directory فعال‌اند پذیرفته می‌شوند.'
                : 'از این پس شناسنامهٔ رایانه‌های خارج از دامنه هم پذیرفته می‌شود.');
            header('Location: hardware-inventory.php?view=settings', true, 303);
            exit;
        }
        if ($hwiAction === 'import_inbox') {
            require_permission('hardware_inventory.manage');
            $hwiRequireActionBudget($hwiAction, (int) ($viewer['id'] ?? 0), 10, 60);
            try {
                // The module must also work on machines that are not domain members:
                // the directory list is a filter, not a prerequisite. It is only
                // enforced when the administrator asks for it, and an unreachable
                // directory never blocks the local collector again.
                $requireAdHost = trim((string) setting('hwi_inbox_require_ad_host', '0')) === '1';
                $adHosts = [];
                try {
                    foreach (hwi_ldap_domain_computers(10000) as $adPc) {
                        if (!is_array($adPc) || empty($adPc['enabled'])) continue;
                        $adName = strtolower(trim((string) ($adPc['hostname'] ?? '')));
                        if ($adName === '') continue;
                        $adHosts[$adName] = true;
                        $adHosts[explode('.', $adName)[0]] = true;
                    }
                } catch (Throwable $directoryError) {
                    if (function_exists('app_error_log')) app_error_log('[hardware-inventory] directory list unavailable during inbox import (' . get_class($directoryError) . ').');
                }
                $adChecked = $adHosts !== [];
                if (!$adChecked && $requireAdHost) {
                    throw new RuntimeException('بررسی Active Directory در تنظیمات اجباری شده است ولی فهرست رایانه‌های دامنه در دسترس نیست؛ فایل‌ها پردازش نشدند.');
                }
                $import = hwi_inbox_import(db(), $adChecked ? $adHosts : null, (int) ($viewer['id'] ?? 0) ?: null);
                $_SESSION['hwi_inbox_results_once'] = $import['results'];
                $summary = $import['imported'] . ' شناسنامه دریافت شد؛ ' . $import['rejected'] . ' فایل رد شد؛ ' . $import['skipped'] . ' فایل برای نوبت بعد ماند.';
                if (!$adChecked) $summary .= ' (فهرست Active Directory در دسترس نبود؛ تطبیق نام میزبان با دامنه انجام نشد.)';
                flash($import['rejected'] > 0 || !$adChecked ? 'warning' : 'success', $summary);
            } catch (Throwable $e) {
                flash('error', $e instanceof RuntimeException ? $e->getMessage() : 'پردازش پوشهٔ ورودی ناموفق بود؛ لاگ سامانه را بررسی کنید.');
                if (!($e instanceof RuntimeException) && function_exists('app_error_log')) app_error_log('[hardware-inventory] inbox import failed (' . get_class($e) . ').');
            }
            header('Location: hardware-inventory.php', true, 303);
            exit;
        }
        if ($hwiAction === 'upload_snapshot') {
            require_permission('hardware_inventory.manage');
            $upload = $_FILES['hwi_file'] ?? null;
            if (!is_array($upload) || (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($upload['tmp_name'] ?? ''))) {
                flash('error', 'فایل شناسنامه انتخاب یا بارگذاری نشد.');
            } elseif ((int) ($upload['size'] ?? 0) > HWI_INGEST_MAX_BYTES) {
                flash('error', hwi_ingest_error_text('payload_size_invalid'));
            } else {
                $uploadRaw = (string) file_get_contents((string) $upload['tmp_name']);
                $uploadValid = hwi_ingest_validate($uploadRaw);
                if (!$uploadValid['ok']) {
                    flash('error', hwi_ingest_error_text((string) $uploadValid['error']));
                } else {
                    try {
                        $stored = hwi_ingest_store(db(), $uploadValid, 'upload', (int) ($viewer['id'] ?? 0) ?: null);
                        flash($stored['ok'] ? 'success' : 'error', $stored['ok']
                            ? ('شناسنامهٔ ' . $stored['hostname'] . ($stored['duplicate'] ? ' قبلاً ذخیره شده بود.' : ' ذخیره شد.'))
                            : hwi_ingest_error_text((string) $stored['error']));
                    } catch (Throwable $e) {
                        flash('error', 'ذخیرهٔ شناسنامه ناموفق بود؛ لاگ سامانه را بررسی کنید.');
                        if (function_exists('app_error_log')) app_error_log('[hardware-inventory] upload store failed (' . get_class($e) . ').');
                    }
                }
            }
            header('Location: hardware-inventory.php', true, 303);
            exit;
        }
        if ((string) ($_POST['hwi_action'] ?? '') === 'create_agent') {
            require_permission('hardware_inventory.manage');
            $label = trim((string) ($_POST['token_label'] ?? 'agent'));
            $label = function_exists('mb_substr') ? mb_substr($label, 0, 120) : substr($label, 0, 120);
            $uuid = sprintf('%04x%04x-%04x-4%03x-%04x-%04x%04x%04x', random_int(0,65535), random_int(0,65535), random_int(0,65535), random_int(0,4095), random_int(0,16383) | 32768, random_int(0,65535), random_int(0,65535), random_int(0,65535));
            $token = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
            $pdo = db();
            $pdo->beginTransaction();
            try {
                $pdo->prepare('INSERT INTO hardware_inventory_agents (agent_uuid,token_hash,token_label,is_enabled) VALUES (?,?,?,1)')
                    ->execute([$uuid, hash('sha256', $token), $label !== '' ? $label : 'agent']);
                $newAgentId = (int) $pdo->lastInsertId();
                hwi_record_event($pdo, $newAgentId, 'agent_created', ['label'=>$label], (int) ($viewer['id'] ?? 0) ?: null);
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
            $_SESSION['hwi_agent_token_once'] = ['uuid' => $uuid, 'token' => $token, 'operation' => 'created'];
            flash('success', 'Agent جدید ثبت شد. توکن فقط همین یک‌بار نمایش داده می‌شود.');
        }
        header('Location: hardware-inventory.php', true, 303);
        exit;
    }
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST' && $selectedId > 0) {
        require_csrf();
        $action = (string) ($_POST['hwi_action'] ?? '');
        require_permission('hardware_inventory.manage');
        $exists = db()->prepare('SELECT id FROM hardware_inventory_agents WHERE id=? LIMIT 1');
        $exists->execute([$selectedId]);
        if ($exists->fetchColumn()) {
            if ($action === 'save_note') {
                $note = trim((string) ($_POST['note'] ?? ''));
                $category = (string) ($_POST['category'] ?? 'general');
                $category = in_array($category, ['general','maintenance','purchase','warranty','incident'], true) ? $category : 'general';
                $note = function_exists('mb_substr') ? mb_substr($note, 0, 8000) : substr($note, 0, 8000);
                if ($note !== '') {
                    db()->prepare('INSERT INTO hardware_inventory_notes (agent_id,category,note,created_by) VALUES (?,?,?,?)')
                        ->execute([$selectedId, $category, $note, (int) ($viewer['id'] ?? 0) ?: null]);
                    hwi_record_event(db(), $selectedId, 'note_created', ['category'=>$category], (int) ($viewer['id'] ?? 0) ?: null);
                    flash('success', 'یادداشت دستگاه ثبت شد.');
                }
            } elseif ($action === 'add_tag') {
                $tag = trim((string) ($_POST['tag'] ?? ''));
                $tag = function_exists('mb_substr') ? mb_substr($tag, 0, 100) : substr($tag, 0, 100);
                if ($tag !== '') {
                    $tagInsert = db()->prepare('INSERT IGNORE INTO hardware_inventory_tags (agent_id,tag,created_by) VALUES (?,?,?)');
                    $tagInsert->execute([$selectedId, $tag, (int) ($viewer['id'] ?? 0) ?: null]);
                    if ($tagInsert->rowCount() > 0) hwi_record_event(db(), $selectedId, 'tag_added', ['tag'=>$tag], (int) ($viewer['id'] ?? 0) ?: null);
                    flash('success', $tagInsert->rowCount() > 0 ? 'برچسب دستگاه ثبت شد.' : 'این برچسب از قبل ثبت شده است.');
                }
            } elseif ($action === 'set_asset_tag') {
                $assetTag = trim((string) ($_POST['asset_tag'] ?? ''));
                $assetTag = function_exists('mb_substr') ? mb_substr($assetTag, 0, 100) : substr($assetTag, 0, 100);
                $assetUpdate = db()->prepare('UPDATE hardware_inventory_agents SET asset_tag=NULLIF(?, \'\') WHERE id=?');
                $assetUpdate->execute([$assetTag, $selectedId]);
                if ($assetUpdate->rowCount() > 0) hwi_record_event(db(), $selectedId, 'asset_tag_updated', ['has_asset_tag'=>$assetTag !== ''], (int) ($viewer['id'] ?? 0) ?: null);
                flash('success', 'Asset Tag دستگاه به‌روزرسانی شد.');
            } elseif ($action === 'save_profile') {
                $manual = [];
                foreach (hwi_profile_sections() as $section) {
                    foreach ($section['fields'] as $field) {
                        if (!empty($field['auto'])) continue;
                        $key = (string) $field['key'];
                        $value = trim((string) ($_POST['profile'][$key] ?? ''));
                        $limit = ($field['type'] ?? '') === 'textarea' ? 12000 : 1000;
                        $value = function_exists('mb_substr') ? mb_substr($value, 0, $limit) : substr($value, 0, $limit);
                        if (($field['type'] ?? '') === 'date' && $value !== '' && !preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $value)) {
                            $value = '';
                        }
                        if (($field['type'] ?? '') === 'bool' && !in_array($value, ['', '0', '1'], true)) $value = '';
                        $manual[$key] = $value;
                    }
                }
                $json = json_encode($manual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (is_string($json)) {
                    $profileSave = db()->prepare('INSERT INTO hardware_inventory_profiles (agent_id,profile_json,updated_by) VALUES (?,?,?) ON DUPLICATE KEY UPDATE profile_json=VALUES(profile_json),updated_by=VALUES(updated_by)');
                    $profileSave->execute([$selectedId, $json, (int) ($viewer['id'] ?? 0) ?: null]);
                    if ($profileSave->rowCount() > 0) hwi_record_event(db(), $selectedId, 'manual_profile_updated', ['field_count'=>count($manual)], (int) ($viewer['id'] ?? 0) ?: null);
                    flash('success', 'فیلدهای دستی شناسنامه ذخیره شد.');
                }
            } elseif ($action === 'rotate_agent_token') {
                $token = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
                $pdo = db();
                $pdo->beginTransaction();
                try {
                    $locked = $pdo->prepare('SELECT token_hash FROM hardware_inventory_agents WHERE id=? FOR UPDATE');
                    $locked->execute([$selectedId]);
                    $oldHash = $locked->fetchColumn();
                    if (!is_string($oldHash)) throw new RuntimeException('Agent no longer exists.');
                    $pdo->prepare('INSERT INTO hardware_inventory_previous_tokens (agent_id,token_hash,expires_at) VALUES (?,?,DATE_ADD(NOW(), INTERVAL 7 DAY)) ON DUPLICATE KEY UPDATE token_hash=VALUES(token_hash),expires_at=VALUES(expires_at)')
                        ->execute([$selectedId, $oldHash]);
                    $pdo->prepare('UPDATE hardware_inventory_agents SET token_hash=?,is_enabled=1,last_seen_at=NULL WHERE id=?')
                        ->execute([hash('sha256', $token), $selectedId]);
                    hwi_record_event($pdo, $selectedId, 'agent_token_rotated', ['previous_token_grace_days'=>7], (int) ($viewer['id'] ?? 0) ?: null);
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $e;
                }
                $_SESSION['hwi_agent_token_once'] = ['uuid' => (string) ($_POST['agent_uuid'] ?? ''), 'token' => $token, 'operation' => 'rotated'];
                flash('success', 'توکن جدید صادر شد؛ توکن قبلی تا ۷ روز برای امکان rollback معتبر می‌ماند.');
            } elseif ($action === 'revoke_agent') {
                $pdo = db();
                $pdo->beginTransaction();
                try {
                    $revoke = $pdo->prepare('UPDATE hardware_inventory_agents SET is_enabled=0 WHERE id=? AND is_enabled=1');
                    $revoke->execute([$selectedId]);
                    if ($revoke->rowCount() > 0) hwi_record_event($pdo, $selectedId, 'agent_revoked', [], (int) ($viewer['id'] ?? 0) ?: null);
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $e;
                }
                flash('success', 'Agent غیرفعال شد و دیگر امکان ارسال اطلاعات ندارد.');
            } elseif ($action === 'remove_tag') {
                $tagDelete = db()->prepare('DELETE FROM hardware_inventory_tags WHERE id=? AND agent_id=?');
                $tagDelete->execute([max(0, (int) ($_POST['tag_id'] ?? 0)), $selectedId]);
                if ($tagDelete->rowCount() > 0) hwi_record_event(db(), $selectedId, 'tag_removed', [], (int) ($viewer['id'] ?? 0) ?: null);
                flash('success', $tagDelete->rowCount() > 0 ? 'برچسب حذف شد.' : 'برچسبی برای حذف پیدا نشد.');
            }
        }
        header('Location: hardware-inventory.php?id=' . $selectedId, true, 303);
        exit;
    }

    $hwiView = (string) ($_GET['view'] ?? '');
    if ($hwiView === 'handover' && (int) ($_GET['print'] ?? 0) > 0 && $selectedId === 0) {
        require_permission('hardware_inventory.manage');
        $handoverRow = hwi_handover_get(db(), (int) $_GET['print']);
        if ($handoverRow === null) {
            http_response_code(404);
            exit('فرم تحویل پیدا نشد.');
        }
        hwi_handover_print_document(db(), $handoverRow);
    }
    if ($selectedId === 0 && in_array($hwiView, ['dashboard', 'guide', 'software', 'reports', 'audit', 'settings', 'handover'], true)) {
        hwi_render_view($hwiView, $viewer, $canManage, $canExport);
    }

    $agents = [];
    $notes = [];
    $tags = [];
    $selected = null;
    $snapshot = null;
    $snapshotHistory = [];
    $eventHistory = [];
    $agentPage = max(1, (int) ($_GET['page_no'] ?? 1));
    $pageSize = 50;
    $agentTotal = 0;
    $profileManual = [];
    $autoValues = [];
    $schemaReady = true;
    $dashboard = ['total' => 0, 'enabled' => 0, 'disabled' => 0, 'stale' => 0, 'latest_snapshot_at' => null];
    $search = trim((string) ($_GET['q'] ?? ''));
    try {
        $dashboardQuery = db()->query("SELECT
            COUNT(*) AS total,
            COALESCE(SUM(is_enabled = 1), 0) AS enabled,
            COALESCE(SUM(is_enabled = 0), 0) AS disabled,
            COALESCE(SUM(is_enabled = 1 AND (last_seen_at IS NULL OR last_seen_at < NOW() - INTERVAL 48 HOUR)), 0) AS stale,
            (SELECT MAX(captured_at) FROM hardware_inventory_snapshots) AS latest_snapshot_at
            FROM hardware_inventory_agents");
        $dashboard = $dashboardQuery->fetch(PDO::FETCH_ASSOC) ?: $dashboard;
        $where = '';
        $params = [];
        if ($search !== '') {
            $like = addcslashes($search, "\\\\%_") . '%';
            $terms = preg_split('/\\s+/u', preg_replace('/[^\\pL\\pN_]+/u', ' ', $search), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $booleanSearch = implode(' ', array_map(static fn(string $term): string => '+' . $term . '*', array_filter($terms, static fn(string $term): bool => strlen($term) >= 3)));
            $matchedIds = 'SELECT a0.id AS agent_id FROM hardware_inventory_agents a0
                WHERE a0.hostname LIKE ? OR a0.agent_uuid LIKE ? OR a0.asset_tag LIKE ?';
            $params = [$like, $like, $like];
            if ($booleanSearch !== '') {
                $matchedIds .= ' UNION SELECT sx.agent_id FROM hardware_inventory_snapshots sx WHERE MATCH(sx.search_text) AGAINST (? IN BOOLEAN MODE)
                    UNION SELECT tx.agent_id FROM hardware_inventory_tags tx WHERE MATCH(tx.tag) AGAINST (? IN BOOLEAN MODE)
                    UNION SELECT nx.agent_id FROM hardware_inventory_notes nx WHERE MATCH(nx.note) AGAINST (? IN BOOLEAN MODE)';
                array_push($params, $booleanSearch, $booleanSearch, $booleanSearch);
            }
            $where = ' WHERE a.id IN (SELECT matched.agent_id FROM (' . $matchedIds . ') matched)';
        }
        $count = db()->prepare('SELECT COUNT(*) FROM hardware_inventory_agents a' . $where);
        $count->execute($params);
        $agentTotal = (int) $count->fetchColumn();
        $pageCount = max(1, (int) ceil($agentTotal / $pageSize));
        $agentPage = min($agentPage, $pageCount);
        $offset = ($agentPage - 1) * $pageSize;
        $sql = 'SELECT a.*, (SELECT COUNT(*) FROM hardware_inventory_snapshots s WHERE s.agent_id=a.id) AS snapshot_count,
                (SELECT MAX(s.captured_at) FROM hardware_inventory_snapshots s WHERE s.agent_id=a.id) AS last_snapshot_at
                FROM hardware_inventory_agents a' . $where . ' ORDER BY a.hostname, a.agent_uuid LIMIT ' . $pageSize . ' OFFSET ' . $offset;
        $q = db()->prepare($sql);
        $q->execute($params);
        $agents = $q->fetchAll(PDO::FETCH_ASSOC);

        if ($selectedId > 0) {
            $q = db()->prepare('SELECT * FROM hardware_inventory_agents WHERE id=? LIMIT 1');
            $q->execute([$selectedId]);
            $selected = $q->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($selected) {
                $snapshotId = max(0, (int) ($_GET['snapshot'] ?? 0));
                if ($snapshotId > 0) {
                    $s = db()->prepare('SELECT * FROM hardware_inventory_snapshots WHERE agent_id=? AND id=? LIMIT 1');
                    $s->execute([$selectedId, $snapshotId]);
                } else {
                    $s = db()->prepare('SELECT * FROM hardware_inventory_snapshots WHERE agent_id=? ORDER BY captured_at DESC,id DESC LIMIT 1');
                    $s->execute([$selectedId]);
                }
                $snapshot = $s->fetch(PDO::FETCH_ASSOC) ?: null;
                $history = db()->prepare('SELECT id,captured_at,received_at FROM hardware_inventory_snapshots WHERE agent_id=? ORDER BY captured_at DESC,id DESC LIMIT 50');
                $history->execute([$selectedId]);
                $snapshotHistory = $history->fetchAll(PDO::FETCH_ASSOC);
                $p = db()->prepare('SELECT profile_json FROM hardware_inventory_profiles WHERE agent_id=? LIMIT 1');
                $p->execute([$selectedId]);
                $profileDecoded = json_decode((string) ($p->fetchColumn() ?: '{}'), true);
                $profileManual = is_array($profileDecoded) ? $profileDecoded : [];
                $n = db()->prepare('SELECT n.*, u.full_name AS author FROM hardware_inventory_notes n LEFT JOIN users u ON u.id=n.created_by WHERE n.agent_id=? ORDER BY n.created_at DESC LIMIT 100');
                $n->execute([$selectedId]);
                $notes = $n->fetchAll(PDO::FETCH_ASSOC);
                $t = db()->prepare('SELECT id,tag,created_at FROM hardware_inventory_tags WHERE agent_id=? ORDER BY tag');
                $t->execute([$selectedId]);
                $tags = $t->fetchAll(PDO::FETCH_ASSOC);
                $ev = db()->prepare('SELECT event_type,occurred_at,payload_json FROM hardware_inventory_events WHERE agent_id=? ORDER BY occurred_at DESC,id DESC LIMIT 50');
                $ev->execute([$selectedId]);
                $eventHistory = $ev->fetchAll(PDO::FETCH_ASSOC);
                if ((string) ($_GET['export'] ?? '') !== 'excel') {
                    // One row per device per day per session: recording every GET filled
                    // the event table with reload noise and wrote during a read request.
                    $viewKey = $selectedId . '|' . date('Y-m-d');
                    $viewedProfiles = is_array($_SESSION['hwi_viewed_profiles'] ?? null) ? $_SESSION['hwi_viewed_profiles'] : [];
                    if (!isset($viewedProfiles[$viewKey])) {
                        $viewedProfiles[$viewKey] = true;
                        if (count($viewedProfiles) > 400) $viewedProfiles = array_slice($viewedProfiles, -200, null, true);
                        $_SESSION['hwi_viewed_profiles'] = $viewedProfiles;
                        hwi_record_event(db(), $selectedId, 'device_profile_viewed', ['snapshot_id'=>(int) ($snapshot['id'] ?? 0)], (int) ($viewer['id'] ?? 0) ?: null);
                    }
                }
            }
        }
    } catch (PDOException $e) {
        $schemaReady = false;
    }

    if ($selected && (string) ($_GET['export'] ?? '') === 'excel' && function_exists('hwi_excel_download')) {
        require_permission('hardware_inventory.export');
        $exportPayload = $snapshot ? json_decode((string) $snapshot['payload_json'], true) : [];
        $exportPayload = is_array($exportPayload) ? $exportPayload : [];
        $exportAutoValues = hwi_profile_auto_values($exportPayload);
        $exportRows = [];
        foreach (hwi_profile_sections() as $section) foreach ($section['fields'] as $field) {
            $isAuto = !empty($field['auto']);
            $value = $isAuto ? ($exportAutoValues[$field['key']] ?? '') : ($profileManual[$field['key']] ?? '');
            $fieldStatus = $isAuto ? hwi_profile_field_status($exportAutoValues, (string) $field['key'], trim((string) $value) !== '') : '';
            $exportRows[] = [(string) $section['title'], (string) $field['label'], hwi_profile_text($value), $isAuto ? 'خودکار' : 'دستی', $fieldStatus];
        }
        hwi_record_event(db(), $selectedId, 'profile_exported', ['snapshot_id'=>(int) ($snapshot['id'] ?? 0)], (int) ($viewer['id'] ?? 0) ?: null);
        hwi_excel_download('hardware-profile-' . $selectedId . '.xlsx', 'شناسنامه سخت‌افزاری', ['بخش', 'عنوان فیلد', 'مقدار', 'روش تکمیل', 'وضعیت برداشت'], $exportRows, [2]); // ستون «مقدار» (سریال و مدل) لاتین می‌ماند
    }

    render_header('موجودی سخت‌افزار و نرم‌افزار', $viewer);
    echo hwi_styles();
    $domainTokens = $_SESSION['hwi_agent_tokens_once'] ?? [];
    unset($_SESSION['hwi_agent_tokens_once']);
    $deploymentResults = $_SESSION['hwi_deploy_results_once'] ?? [];
    unset($_SESSION['hwi_deploy_results_once']);
    $registrationErrorsOnce = $_SESSION['hwi_domain_registration_errors_once'] ?? [];
    unset($_SESSION['hwi_domain_registration_errors_once']);
    if (is_array($registrationErrorsOnce) && $registrationErrorsOnce !== []) {
        echo '<section class="card" style="padding:18px;margin:14px 0"><h2>موارد ردشده در ثبت Agent</h2><ul>';
        foreach ($registrationErrorsOnce as $registrationError) {
            if (!is_array($registrationError)) continue;
            echo '<li>' . e((string)($registrationError['hostname'] ?? '')) . ' — ' . e((string)($registrationError['message'] ?? '')) . '</li>';
        }
        echo '</ul></section>';
    }
    if (is_array($deploymentResults) && $deploymentResults !== []) {
        echo '<section class="card" style="padding:18px;margin:14px 0"><h2>نتیجه نصب Agent و شروع استخراج</h2><div class="table-scroll"><table class="data-table"><thead><tr><th>رایانه</th><th>وضعیت</th><th>جزئیات</th></tr></thead><tbody>';
        foreach ($deploymentResults as $resultRow) {
            if (!is_array($resultRow)) continue;
            $status = (string)($resultRow['status'] ?? '');
            $label = $status === 'deployed' ? 'Agent نصب شد؛ ارسال شناسنامه در حال آغاز است' : ($status === 'offline' ? 'آفلاین؛ رد شد' : 'ناموفق');
            echo '<tr><td>' . e((string)($resultRow['hostname'] ?? '')) . '</td><td>' . e($label) . '</td><td>' . e((string)($resultRow['message'] ?? '')) . '</td></tr>';
        }
        echo '</tbody></table></div></section>';
    }
    if (is_array($domainTokens) && $domainTokens !== []) {
        echo '<section class="card" style="padding:18px;margin:14px 0"><h2>توکن‌های Agent ایجادشده از دامنه</h2><p>هر توکن فقط یک‌بار نمایش داده می‌شود. آن را برای نصب Agent همان رایانه نگهداری کنید.</p><div class="table-scroll"><table class="data-table"><thead><tr><th>رایانه</th><th>Agent UUID</th><th>توکن یک‌بارمصرف</th></tr></thead><tbody>';
        foreach ($domainTokens as $entry) {
            echo '<tr><td>' . e((string)($entry['hostname'] ?? '')) . '</td><td><code>' . e((string)($entry['uuid'] ?? '')) . '</code></td><td><input readonly type="text" value="' . e((string)($entry['token'] ?? '')) . '" style="min-width:320px" data-hwi-select="1"></td></tr>';
        }
        echo '</tbody></table></div></section>';
    }
    $domainComputers = is_array($_SESSION['hwi_domain_computers'] ?? null) ? $_SESSION['hwi_domain_computers'] : [];
    // One-shot result of the last inbox import; read once and cleared so a refresh does not repeat it.
    $inboxResults = $_SESSION['hwi_inbox_results_once'] ?? null;
    unset($_SESSION['hwi_inbox_results_once']);
    echo hwi_tabs('computers');
    echo hwi_behavior_script();
    echo '<section class="hwi-hero"><div><span class="eyebrow">HARDWARE INVENTORY</span>'
        . '<h1>موجودی سخت‌افزار و نرم‌افزار</h1>'
        . '<p>شناسنامهٔ هر رایانه از Collector محلی یا Agent دریافت می‌شود و همان‌جا کامل یا ویرایش می‌شود؛ '
        . 'فیلدهای خودکار از برداشت و فیلدهای دستی از فرم شما پر می‌شوند.</p></div>'
        . '<div class="hwi-actions"><a class="button secondary" href="hardware-inventory.php?view=settings">تنظیمات و ابزارها</a></div></section>';
    if ($canManage) {
        $hwiPendingFiles = (int) hwi_inbox_pending();
        $hwiSecurePage = hwi_is_https();

        echo '<div class="hwi-cards">';
        echo '<section><h2>۱. Collector محلی <span class="badge success">پیشنهادی</span></h2>'
            . '<p><strong>یک‌بار روی هر رایانه</strong> نصب/زمان‌بندی می‌شود (دستی یا با GPO) و از آن پس فایل شناسنامه را '
            . 'در پوشهٔ ورودی می‌گذارد؛ بدون WinRM، بدون HTTPS و بدون رمز ذخیره‌شده.</p>'
            . '<ul class="hwi-facts"><li>پوشهٔ ورودی: <b dir="ltr">' . e(hwi_inbox_dir()) . '</b></li>'
            . '<li>فایل در انتظار پردازش: <b>' . $hwiPendingFiles . '</b></li></ul>'
            . '<div class="hwi-actions">'
            . '<form method="post" action="hardware-inventory.php">' . csrf_field()
            . '<button class="button" type="submit" name="hwi_action" value="import_inbox">دریافت و پردازش شناسنامه‌ها</button></form>'
            . '<form method="post" enctype="multipart/form-data" action="hardware-inventory.php">' . csrf_field()
            . '<input type="hidden" name="hwi_action" value="upload_snapshot">'
            . '<input type="file" name="hwi_file" accept=".json,application/json" required> '
            . '<button class="button secondary" type="submit">بارگذاری فایل شناسنامه</button></form></div>'
            . '<details><summary>راه‌اندازی روی رایانه‌ها</summary><p class="muted">فایل Collector و راهنمای نصب در بخش «تنظیمات» '
            . 'قابل دانلود است و با GPO یک‌بار روی همهٔ رایانه‌ها توزیع می‌شود.</p></details></section>';

        echo '<section><h2>۲. دریافت فهرست از Active Directory</h2>'
            . '<p>فهرست رایانه‌ها فقط از LDAP خوانده می‌شود؛ تا وقتی خودتان انتخابی نکنید هیچ عملیاتی روی رایانه‌ها اجرا نمی‌شود.</p>'
            . '<ul class="hwi-facts"><li>رایانه‌های فهرست فعلی: <b>' . count($domainComputers) . '</b></li>'
            . '<li>وضعیت اتصال: <b>' . ($hwiSecurePage ? 'HTTPS' : 'HTTP داخلی') . '</b></li></ul>'
            . '<div class="hwi-actions"><form method="post" action="hardware-inventory.php">' . csrf_field()
            . '<input type="hidden" name="hwi_action" value="discover_domain">'
            . '<button class="button secondary" type="submit">دریافت / تازه‌سازی فهرست دامنه</button></form></div></section>';

        echo '<section><h2>۳. Agent ویندوز <span class="badge">اختیاری</span></h2>'
            . '<p>استخراج دوره‌ای و خودکار. نصب از راه دور به WinRM و اعتبارنامهٔ مدیر نیاز دارد و '
            . 'در شبکه‌های بدون گواهی، مسیر Collector ساده‌تر و مطمئن‌تر است.</p>'
            . '<div class="hwi-actions"><a class="button secondary" href="hardware-inventory.php?view=settings">تنظیمات Agent، سیاست انتقال و هش بسته</a></div></section>';
        echo '</div>';

        if (!function_exists('ldap_connect')) {
            echo '<section class="hwi-card" style="border-color:#f0c9c4;background:#fff7f6">'
                . '<h2 style="color:#b42318">افزونهٔ LDAP در PHP فعال نیست</h2>'
                . '<p>همهٔ کارهای دامنه (دریافت فهرست، بررسی آنلاین، ثبت هویت و گزارش پوشش) به این افزونه نیاز دارند. '
                . 'در <code dir="ltr">php.ini</code> خط <code dir="ltr">extension=ldap</code> را از حالت توضیح خارج کنید و Apache را ری‌استارت کنید.</p>'
                . '<p class="muted">پس از فعال‌شدن، وضعیت این بخش سبز می‌شود: '
                . '<code dir="ltr">php -m | findstr ldap</code></p></section>';
        }

        if ($domainComputers !== []) {
            echo '<section class="hwi-card"><h2>رایانه‌های دامنه — انتخاب و عملیات</h2>'
                . '<p class="muted">فقط رایانه‌های تیک‌خورده پردازش می‌شوند.</p>';
            echo '<form method="post" action="hardware-inventory.php">' . csrf_field();
            if ($hwiSecurePage) {
                echo '<div class="form-row" style="gap:10px;margin:10px 0"><label>حساب مجاز نصب Agent '
                    . '<input type="text" name="domain_username" autocomplete="username" placeholder="DOMAIN\\username"></label>'
                    . '<label>رمز عبور <input type="password" name="domain_password" autocomplete="off" placeholder="فقط برای همین عملیات؛ ذخیره نمی‌شود"></label></div>';
            } else {
                echo '<p class="muted">فیلدهای رمز فقط در اتصال HTTPS نمایش داده می‌شوند؛ در HTTP داخلی ثبت هویت Agent بدون رمز انجام می‌شود.</p>';
            }
            echo '<div class="table-scroll"><table class="data-table"><thead><tr>'
                . '<th><input type="checkbox" data-hwi-select-all=".hwi-domain-pc" aria-label="انتخاب همه"></th>'
                . '<th>نام رایانه</th><th>سیستم‌عامل</th><th>حساب AD</th><th>وضعیت شبکه</th><th>OU / مسیر دامنه</th>'
                . '</tr></thead><tbody>';
            foreach ($domainComputers as $pc) {
                if (!is_array($pc)) continue;
                $host = (string) ($pc['hostname'] ?? '');
                $checked = in_array($host, (array) ($_SESSION['hwi_domain_selected'] ?? []), true);
                $online = $pc['online'] ?? null;
                $enabled = array_key_exists('enabled', $pc) ? (bool) $pc['enabled'] : null;
                $adBadge = $enabled === true ? '<span class="badge success">فعال</span>' : ($enabled === false ? '<span class="badge">غیرفعال</span>' : '<span class="badge">نامشخص</span>');
                $networkBadge = $online === true ? '<span class="badge success">آنلاین</span>' : ($online === false ? '<span class="badge">آفلاین</span>' : '<span class="badge">بررسی‌نشده</span>');
                echo '<tr><td><input class="hwi-domain-pc" type="checkbox" name="domain_hosts[]" value="' . e($host) . '"' . ($checked ? ' checked' : '') . '></td>'
                    . '<td><b>' . e($host) . '</b></td><td>' . e(trim((string) ($pc['os'] ?? '') . ' ' . (string) ($pc['os_version'] ?? ''))) . '</td>'
                    . '<td>' . $adBadge . '</td><td>' . $networkBadge . '</td><td dir="ltr">' . e((string) ($pc['dn'] ?? '')) . '</td></tr>';
            }
            echo '</tbody></table></div><div class="hwi-actions">'
                . '<button class="button secondary" type="submit" name="hwi_action" value="probe_domain_selected">بررسی آنلاین‌بودن انتخاب‌شده‌ها</button>'
                . '<button class="button secondary" type="submit" name="hwi_action" value="register_domain_selected">ثبت هویت Agent</button>';
            $agentReady = function_exists('hwi_agent_package_ready') && hwi_agent_package_ready();
            if (!$hwiSecurePage) {
                echo '<button class="button" type="button" disabled>نصب خودکار فقط در HTTPS</button>';
            } elseif (!$agentReady) {
                echo '<button class="button" type="button" disabled title="بستهٔ Agent روی سرور نیست">نصب خودکار (بستهٔ Agent نصب نشده)</button>';
            } else {
                echo '<button class="button" type="submit" name="hwi_action" value="deploy_domain_selected">نصب خودکار Agent</button>';
            }
            echo '</div><p class="muted">نصب خودکار با SMB و PowerShell Remoting انجام می‌شود؛ رمز و توکن در فایل موقت یا خط فرمان قرار نمی‌گیرند.</p></form></section>';
        }

        if (is_array($inboxResults) && $inboxResults !== []) {
            echo '<section class="hwi-card"><h2>نتیجهٔ آخرین پردازش شناسنامه‌ها</h2><div class="table-scroll">'
                . '<table class="data-table"><thead><tr><th>فایل</th><th>رایانه</th><th>وضعیت</th><th>توضیح</th></tr></thead><tbody>';
            foreach (array_slice($inboxResults, 0, 300) as $row) {
                if (!is_array($row)) continue;
                $st = (string) ($row['status'] ?? '');
                $badge = $st === 'imported' ? '<span class="badge success">دریافت شد</span>' : ($st === 'rejected' ? '<span class="badge">ردشد</span>' : '<span class="badge">نوبت بعد</span>');
                echo '<tr><td dir="ltr">' . e((string) ($row['file'] ?? '')) . '</td><td>' . e((string) ($row['host'] ?? '')) . '</td><td>' . $badge . '</td><td>' . e((string) ($row['message'] ?? '')) . '</td></tr>';
            }
            echo '</tbody></table></div></section>';
        }
    }
    $oneTimeToken = $_SESSION['hwi_agent_token_once'] ?? null;
    unset($_SESSION['hwi_agent_token_once']);
    if (is_array($oneTimeToken) && !empty($oneTimeToken['token'])) {
        echo '<section class="card" style="padding:18px;margin:14px 0;border:1px solid var(--border,#ddd)"><h2>توکن Agent — فقط همین یک‌بار</h2><p>شناسه Agent: <code>' . e((string) ($oneTimeToken['uuid'] ?? '')) . '</code></p><p>توکن را در نصب Agent وارد و در محل امن نگهداری کنید؛ بعد از بستن این صفحه قابل بازیابی نیست.</p><div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap"><input id="hwi-agent-token-once" type="text" readonly value="' . e((string) $oneTimeToken['token']) . '" style="min-width:min(100%,520px);flex:1"><button class="button secondary" type="button" data-hwi-copy="hwi-agent-token-once">کپی توکن</button></div></section>';
    }
    if (!$schemaReady) {
        echo '<section class="card" style="padding:20px"><h2>ساختار ماژول هنوز نصب نشده است</h2><p>بستهٔ رسمی ارتقای سامانه را نصب کنید؛ updater به‌صورت خودکار migrationهای 043 تا 047 را به‌ترتیب اجرا می‌کند. اجرای دستی SQL در نصب معمول توصیه نمی‌شود. این ماژول جداول مستقل دارد و جدول قدیمی assets را تغییر نمی‌دهد.</p></section>';
    } else {
        $snapshotsQuery = db()->query('SELECT COUNT(*) FROM hardware_inventory_snapshots');
        $snapshotTotal = (int) $snapshotsQuery->fetchColumn();
        echo '<section class="hwi-kpi"><article class="stat-card"><span>کل دستگاه‌ها</span><strong>' . (int) ($dashboard['total'] ?? 0) . '</strong></article><article class="stat-card"><span>Agent فعال</span><strong>' . (int) ($dashboard['enabled'] ?? 0) . '</strong></article><article class="stat-card"><span>Agent غیرفعال</span><strong>' . (int) ($dashboard['disabled'] ?? 0) . '</strong></article><article class="stat-card"><span>نیازمند بررسی ارتباط (بیش از ۴۸ ساعت)</span><strong>' . (int) ($dashboard['stale'] ?? 0) . '</strong></article><article class="stat-card"><span>کل برداشت‌ها</span><strong>' . $snapshotTotal . '</strong><small>آخرین دریافت: ' . e((string) ($dashboard['latest_snapshot_at'] ?? 'ثبت نشده')) . '</small></article></section>';
        echo '<form method="get" class="hwi-card" style="padding:14px;margin:14px 0"><div class="form-row"><input type="search" name="q" value="' . e($search) . '" placeholder="جستجو: نام، UUID، Asset Tag، شماره سریال، نرم‌افزار، برچسب یا یادداشت"><button class="button" type="submit">جستجو</button><a class="button secondary" href="hardware-inventory.php">پاک‌کردن</a></div></form>';
        echo '<section class="hwi-card ticket-table"><div class="table-header"><span>نام دستگاه</span><span>شناسه / برچسب</span><span>وضعیت</span><span>آخرین دریافت</span><span>برداشت‌ها</span></div>';
        foreach ($agents as $agent) {
            $label = trim((string) ($agent['hostname'] ?? '')) ?: (string) $agent['agent_uuid'];
            echo '<a class="table-row" href="hardware-inventory.php?id=' . (int) $agent['id'] . '"><span class="ticket-title"><b>' . e($label) . '</b><small>' . e((string) $agent['token_label']) . '</small></span><span><code>' . e((string) $agent['agent_uuid']) . '</code></span><span>' . ((int) $agent['is_enabled'] === 1 ? 'فعال' : 'غیرفعال') . '</span><span>' . e((string) ($agent['last_snapshot_at'] ?? 'هنوز دریافت نشده')) . '</span><span>' . (int) $agent['snapshot_count'] . '</span></a>';
        }
        if ($agents === []) echo '<div class="empty-state">Agent منطبقی پیدا نشد. برای ثبت دستگاه جدید، ابتدا ابزار CLI ساخت Agent را اجرا کنید.</div>';
        echo '</section>';
        $agentPages = (int) ceil($agentTotal / $pageSize);
        if ($agentPages > 1) {
            // Window of pages around the current one: a thousand computers must not
            // print a thousand links.
            $window = [];
            for ($p = 1; $p <= $agentPages; $p++) {
                if ($p === 1 || $p === $agentPages || abs($p - $agentPage) <= 3) {
                    $window[] = $p;
                }
            }
            echo '<nav class="form-row" aria-label="صفحه‌بندی دستگاه‌ها" style="justify-content:center;margin:14px 0">';
            $previousP = 0;
            foreach ($window as $p) {
                if ($previousP !== 0 && $p - $previousP > 1) echo '<span class="muted">…</span>';
                if ($p === $agentPage) {
                    echo '<strong class="button" aria-current="page">' . $p . '</strong>';
                } else {
                    echo '<a class="button secondary" href="hardware-inventory.php?q=' . rawurlencode($search) . '&amp;page_no=' . $p . '">' . $p . '</a>';
                }
                $previousP = $p;
            }
            echo '</nav>';
        }

        if ($selected) {
            $data = $snapshot ? json_decode((string) $snapshot['payload_json'], true) : [];
            $data = is_array($data) ? $data : [];
            $autoValues = hwi_profile_auto_values($data);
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
                echo '<div class="stats-grid"><article class="stat-card"><span>سازنده / مدل</span><strong>' . (hwi_value_html(trim((string) ($computer['manufacturer'] ?? '') . ' ' . (string) ($computer['model'] ?? ''))) ?: 'نامشخص') . '</strong></article><article class="stat-card"><span>پردازنده</span><strong>' . (hwi_value_html($cpuLabel) ?: 'نامشخص') . '</strong></article><article class="stat-card"><span>حافظه RAM</span><strong>' . ($ramBytes > 0 ? number_format($ramBytes / 1073741824, 1) . ' GB' : 'نامشخص') . '</strong></article><article class="stat-card"><span>سیستم‌عامل</span><strong>' . (hwi_value_html((string) ($os['Caption'] ?? '')) ?: 'نامشخص') . '</strong><small>' . hwi_value_html((string) ($os['Version'] ?? '')) . '</small></article></div>';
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
                            echo '<td>' . hwi_value_html((string) $value) . '</td>';
                        }
                        echo '</tr>';
                    }
                    echo '</tbody></table></div>';
                }
                // Only real printers: the OS also reports virtual ones (Print to PDF,
                // OneNote, Evernote…) that are not equipment and used to fill this table.
                $rawPrinters = is_array($data['printers'] ?? null) ? $data['printers'] : [];
                $printers = hwi_printers_visible($rawPrinters);
                $hiddenPrinters = count(array_filter($rawPrinters, static fn($row): bool => is_array($row))) - count($printers);
                echo '<h3 style="margin-top:22px">چاپگرها (' . count($printers) . ')</h3>';
                if ($printers === []) {
                    echo '<p class="muted">هیچ چاپگر فیزیکی یا اشتراکی روی این رایانه یافت نشد' . ($hiddenPrinters > 0 ? ' (' . $hiddenPrinters . ' چاپگر مجازی سیستم‌عامل نادیده گرفته شد)' : '') . '.</p>';
                } else {
                    echo '<div class="table-scroll"><table class="data-table"><thead><tr><th>نام</th><th>نوع</th><th>درایور</th><th>پورت</th><th>پیش‌فرض</th></tr></thead><tbody>';
                    foreach ($printers as $printer) {
                        echo '<tr><td>' . hwi_value_html((string) ($printer['Name'] ?? '')) . '</td>'
                            . '<td>' . e(hwi_printer_kind_label($printer)) . '</td>'
                            . '<td>' . hwi_value_html((string) ($printer['DriverName'] ?? '')) . '</td>'
                            . '<td dir="ltr">' . hwi_value_html((string) ($printer['PortName'] ?? '')) . '</td>'
                            . '<td>' . (!empty($printer['Default']) ? 'بله' : '—') . '</td></tr>';
                    }
                    echo '</tbody></table></div>';
                    if ($hiddenPrinters > 0) {
                        echo '<p class="muted" style="margin-top:6px">' . $hiddenPrinters . ' چاپگر مجازی سیستم‌عامل (PDF، OneNote، Evernote و مانند آن) نمایش داده نشد.</p>';
                    }
                }
                $software = is_array($data['installed_software'] ?? null) ? $data['installed_software'] : [];
                echo '<h3 style="margin-top:22px">نرم‌افزارهای نصب‌شده (' . count($software) . ')</h3><div class="table-scroll"><table class="data-table"><thead><tr><th>نرم‌افزار</th><th>نسخه</th><th>ناشر</th><th>شناسه رجیستری</th></tr></thead><tbody>';
                foreach (array_slice($software, 0, 250) as $app) {
                    if (!is_array($app)) continue;
                    echo '<tr><td>' . hwi_value_html((string) ($app['name'] ?? '')) . '</td><td>' . hwi_value_html((string) ($app['version'] ?? '')) . '</td><td>' . hwi_value_html((string) ($app['publisher'] ?? '')) . '</td><td>' . hwi_value_html((string) ($app['registry_key'] ?? '')) . '</td></tr>';
                }
                echo '</tbody></table></div><details style="margin-top:18px"><summary>مشاهده JSON خام برداشت</summary><pre dir="ltr" style="white-space:pre-wrap;overflow:auto;max-height:620px;background:var(--surface-2,#f4f4f4);padding:16px;border-radius:10px">' . e(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}') . '</pre></details>';
            } else {
                echo '<p>هنوز هیچ برداشت سخت‌افزاری از این Agent دریافت نشده است.</p>';
            }
            echo '</section>';
            echo '<section class="card" style="padding:18px;margin-top:18px"><h3>تاریخچه برداشت‌های دستگاه (آخرین ۵۰ مورد)</h3>';
            if ($snapshotHistory === []) {
                echo '<p class="muted">هنوز برداشتی برای این دستگاه ثبت نشده است.</p>';
            } else {
                echo '<div class="table-scroll"><table class="data-table"><thead><tr><th>زمان برداشت</th><th>زمان دریافت در سامانه</th><th>وضعیت نمایش</th></tr></thead><tbody>';
                foreach ($snapshotHistory as $historyRow) {
                    $historyId = (int) $historyRow['id'];
                    $isSelectedSnapshot = $snapshot && $historyId === (int) $snapshot['id'];
                    $historyUrl = 'hardware-inventory.php?id=' . $selectedId . '&snapshot=' . $historyId;
                    echo '<tr><td><a href="' . e($historyUrl) . '">' . e((string) $historyRow['captured_at']) . '</a></td><td>' . e((string) $historyRow['received_at']) . '</td><td>' . ($isSelectedSnapshot ? '<strong>در حال نمایش</strong>' : '<a href="' . e($historyUrl) . '">مشاهده این برداشت</a>') . '</td></tr>';
                }
                echo '</tbody></table></div>';
            }
            if ($snapshot && (int) $snapshot['id'] !== (int) ($snapshotHistory[0]['id'] ?? 0)) {
                echo '<p><a class="button secondary" href="hardware-inventory.php?id=' . $selectedId . '">بازگشت به آخرین شناسنامه</a></p>';
            }
            echo '</section>';
            echo '<style>code.hwi-val{font:inherit;background:none;padding:0;border:0;color:inherit;unicode-bidi:plaintext}</style>';
            $hwiCompleteness = hwi_profile_completeness($autoValues, $profileManual);
            $hwiCompleteHtml = '<div style="margin-top:10px;min-width:260px">'
                . '<div class="muted" style="font-size:12px;margin-bottom:4px">فیلدهای خودکار: ' . (int) $hwiCompleteness['auto_filled'] . ' از ' . (int) $hwiCompleteness['auto_total'] . ' (' . (int) $hwiCompleteness['auto_percent'] . '٪)</div>'
                . '<div style="height:8px;border-radius:6px;background:var(--surface-2,#eee);overflow:hidden"><div style="height:100%;width:' . (int) $hwiCompleteness['auto_percent'] . '%;background:linear-gradient(90deg,#2f9e44,#66d9a4)"></div></div>'
                . '<div class="muted" style="font-size:12px;margin:8px 0 4px">فیلدهای دستی ثبت‌شده: ' . (int) $hwiCompleteness['manual_filled'] . ' از ' . (int) $hwiCompleteness['manual_total'] . '</div>'
                . '<div style="height:8px;border-radius:6px;background:var(--surface-2,#eee);overflow:hidden"><div style="height:100%;width:' . ($hwiCompleteness['manual_total'] > 0 ? (int) round($hwiCompleteness['manual_filled'] * 100 / $hwiCompleteness['manual_total']) : 0) . '%;background:linear-gradient(90deg,#1971c2,#74c0fc)"></div></div>'
                . '</div>';
            echo '<style>@media print{body *{visibility:hidden!important}#hardware-profile,#hardware-profile *{visibility:visible!important}#hardware-profile{position:absolute;left:0;top:0;width:100%;border:0!important;box-shadow:none!important}#hardware-profile button,#hardware-profile a{display:none!important}}</style><section class="card" style="padding:20px;margin-top:18px" id="hardware-profile"><div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap"><div style="flex:1 1 320px"><h2>شناسنامه کامل دستگاه</h2><p class="muted">ساختار فیلدها مطابق شناسنامه فعلی سامانه؛ مقادیر خودکار از برداشت انتخاب‌شده و مقادیر دستی از فرم مستقل ذخیره می‌شوند.</p></div>' . $hwiCompleteHtml . '<div style="display:flex;gap:8px;flex-wrap:wrap">' . ($canExport ? '<button class="button secondary" type="button" data-hwi-print="1">چاپ / ذخیره PDF</button><a class="button secondary" href="hardware-inventory.php?id=' . $selectedId . '&export=excel' . ($snapshot ? '&snapshot=' . (int) $snapshot['id'] : '') . '">خروجی Excel</a>' : '') . '</div></div>';
            if ($canManage) echo '<form method="post" action="hardware-inventory.php?id=' . $selectedId . '">' . csrf_field() . '<input type="hidden" name="hwi_action" value="save_profile">';
            foreach (hwi_profile_sections() as $section) {
                echo '<h3 style="margin:22px 0 12px">' . e((string) $section['title']) . '</h3><div class="form-grid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:12px">';
                foreach ($section['fields'] as $field) {
                    $key = (string) $field['key'];
                    $label = (string) $field['label'];
                    $value = !empty($field['auto']) ? hwi_profile_text($autoValues[$key] ?? '') : (string) ($profileManual[$key] ?? '');
                    echo '<div class="form-group" style="min-width:0"><label for="hwi-profile-' . e($key) . '">' . e($label) . (!empty($field['auto']) ? ' <small class="muted">(خودکار)</small>' : ' <small class="muted">(دستی)</small>') . '</label>';
                    if (!empty($field['auto'])) {
                        echo '<div id="hwi-profile-' . e($key) . '" class="form-control" style="min-height:38px;background:var(--surface-2,#f5f5f5);padding:9px 11px;border-radius:8px;overflow-wrap:anywhere">' . ($value !== '' ? hwi_value_html($value) : e('در برداشت موجود نیست')) . '</div>';
                        $fieldStatus = hwi_profile_field_status($autoValues, $key, $value !== '');
                        if ($fieldStatus !== '') echo '<small class="muted" style="display:block;margin-top:5px">' . e($fieldStatus) . '</small>';
                    } elseif (!$canManage) {
                        echo '<div class="form-control" style="min-height:38px;padding:9px 11px;white-space:pre-wrap;overflow-wrap:anywhere">' . e($value !== '' ? $value : 'ثبت نشده') . '</div>';
                    } elseif (($field['type'] ?? '') === 'textarea') {
                        echo '<textarea id="hwi-profile-' . e($key) . '" name="profile[' . e($key) . ']" rows="3" maxlength="12000">' . e($value) . '</textarea>';
                    } elseif (($field['type'] ?? '') === 'select') {
                        echo '<select id="hwi-profile-' . e($key) . '" name="profile[' . e($key) . ']">';
                        foreach (($field['options'] ?? []) as $option) echo '<option value="' . e((string) $option) . '"' . ((string) $option === $value ? ' selected' : '') . '>' . e((string) ($option !== '' ? $option : '— انتخاب نشده —')) . '</option>';
                        echo '</select>';
                    } elseif (($field['type'] ?? '') === 'bool') {
                        echo '<select id="hwi-profile-' . e($key) . '" name="profile[' . e($key) . ']"><option value=""' . ($value === '' ? ' selected' : '') . '>نامشخص</option><option value="1"' . ($value === '1' ? ' selected' : '') . '>بله</option><option value="0"' . ($value === '0' ? ' selected' : '') . '>خیر</option></select>';
                    } else {
                        $type = ($field['type'] ?? '') === 'date' ? 'date' : 'text';
                        echo '<input id="hwi-profile-' . e($key) . '" type="' . $type . '" name="profile[' . e($key) . ']" value="' . e($value) . '" maxlength="1000">';
                    }
                    echo '</div>';
                }
                echo '</div>';
            }
            if ($canManage) echo '<div style="margin-top:18px"><button class="button" type="submit">ذخیره اطلاعات دستی شناسنامه</button></div></form>';
            echo '</section>';
            echo '<section class="card" style="padding:18px;margin-top:18px"><h3>رخدادهای ممیزی ماژول (آخرین ۵۰ مورد)</h3>';
            if ($eventHistory === []) echo '<p class="muted">رخدادی ثبت نشده است.</p>';
            else { echo '<div class="table-scroll"><table class="data-table"><thead><tr><th>عملیات</th><th>زمان</th><th>جزئیات</th></tr></thead><tbody>';
                foreach ($eventHistory as $eventRow) echo '<tr><td>' . e((string) $eventRow['event_type']) . '</td><td>' . e((string) $eventRow['occurred_at']) . '</td><td><code>' . e((string) $eventRow['payload_json']) . '</code></td></tr>';
                echo '</tbody></table></div>';
            }
            echo '</section>';
            if ($canManage) echo '<section class="card" style="padding:18px;margin-top:18px"><h3>مدیریت Agent این دستگاه</h3><p>برای تعویض توکن، نسخه جدید را در نصب Agent جایگزین کنید. غیرفعال‌سازی، ارسال‌های بعدی را رد می‌کند.</p><div style="display:flex;gap:10px;flex-wrap:wrap"><form method="post" action="hardware-inventory.php?id=' . $selectedId . '">' . csrf_field() . '<input type="hidden" name="hwi_action" value="rotate_agent_token"><input type="hidden" name="agent_uuid" value="' . e((string) $selected['agent_uuid']) . '"><button class="button secondary" type="submit">صدور توکن جدید</button></form>';
            if ($canManage && (int) $selected['is_enabled'] === 1) echo '<form method="post" action="hardware-inventory.php?id=' . $selectedId . '">' . csrf_field() . '<input type="hidden" name="hwi_action" value="revoke_agent"><button class="button danger" type="submit" data-hwi-confirm="Agent غیرفعال شود؟">غیرفعال‌سازی Agent</button></form>';
            if ($canManage) echo '</div></section>';
            echo '<section class="card" style="padding:20px;margin-top:18px"><h3>شناسه اموال</h3>';
            if ($canManage) echo '<form method="post" action="hardware-inventory.php?id=' . $selectedId . '" class="form-row">' . csrf_field() . '<input type="hidden" name="hwi_action" value="set_asset_tag"><input type="text" name="asset_tag" maxlength="100" value="' . e((string) ($selected['asset_tag'] ?? '')) . '" placeholder="Asset Tag / شماره اموال"><button class="button secondary" type="submit">ذخیره شناسه</button></form>';
            else echo '<p>' . e((string) ($selected['asset_tag'] ?? 'ثبت نشده')) . '</p>';
            echo '<h3 style="margin-top:20px">برچسب‌ها و یادداشت‌های دستگاه</h3><div style="display:flex;gap:8px;flex-wrap:wrap">';
            foreach ($tags as $tagRow) {
                echo '<span class="badge">' . e((string) $tagRow['tag']) . '</span>';
                if ($canManage) echo '<form method="post" action="hardware-inventory.php?id=' . $selectedId . '" style="display:inline">' . csrf_field() . '<input type="hidden" name="hwi_action" value="remove_tag"><input type="hidden" name="tag_id" value="' . (int) $tagRow['id'] . '"><button class="button secondary" type="submit" aria-label="حذف برچسب">×</button></form>';
            }
            echo '</div>';
            if ($canManage) {
                echo '<form method="post" action="hardware-inventory.php?id=' . $selectedId . '" class="form-row" style="margin-top:12px">' . csrf_field() . '<input type="hidden" name="hwi_action" value="add_tag"><input type="text" name="tag" maxlength="100" placeholder="برچسب جدید"><button class="button secondary" type="submit">افزودن برچسب</button></form>';
                echo '<form method="post" action="hardware-inventory.php?id=' . $selectedId . '" style="margin-top:18px">' . csrf_field() . '<input type="hidden" name="hwi_action" value="save_note"><div class="form-row"><select name="category"><option value="general">عمومی</option><option value="maintenance">تعمیر و نگهداری</option><option value="purchase">خرید</option><option value="warranty">گارانتی</option><option value="incident">خرابی / رخداد</option></select></div><textarea name="note" rows="3" maxlength="8000" required placeholder="یادداشت یا توضیح مربوط به این دستگاه"></textarea><button class="button" type="submit">ثبت یادداشت</button></form>';
            }
            echo '<h4 style="margin-top:20px">سوابق یادداشت</h4>';
            if ($notes === []) echo '<p class="muted">برای این دستگاه یادداشتی ثبت نشده است.</p>';
            foreach ($notes as $noteRow) echo '<article class="card" style="padding:12px;margin:8px 0"><p>' . nl2br(e((string) $noteRow['note'])) . '</p><small>' . e((string) $noteRow['category']) . ' · ' . e((string) ($noteRow['author'] ?? 'کاربر غیرفعال')) . ' · ' . e((string) $noteRow['created_at']) . '</small></article>';
            echo '</section>';
        }
    }
    if ($canManage) echo '<section class="card" style="padding:18px;margin-top:18px"><h2>ثبت Agent جدید</h2><p>برای هر کامپیوتر یک Agent ثبت کنید. توکن پس از ایجاد فقط یک‌بار نمایش داده می‌شود.</p><form method="post" action="hardware-inventory.php" class="form-row">' . csrf_field() . '<input type="hidden" name="hwi_action" value="create_agent"><input type="text" name="token_label" maxlength="120" placeholder="عنوان Agent / نام دستگاه (اختیاری)"><button class="button" type="submit">ایجاد Agent و صدور توکن</button></form></section>';
    render_footer();
    exit;
}
