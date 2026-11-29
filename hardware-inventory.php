<?php
declare(strict_types=1);

if (!function_exists('current_user')) require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/modules/hardware-inventory/src/AgentAuthenticator.php';
require_once __DIR__ . '/modules/hardware-inventory/src/InventoryService.php';
if (!function_exists('render_header')) require_once __DIR__ . '/lib/render.php';

use Ticket\HardwareInventory\AgentAuthenticator;

$page = 'hardware-inventory';
$user = require_permission('assets.view');
if (!is_global_ticket_role($user['role'] ?? '') && user_service_group($user) !== 'it') {
    security_log_access_denied($user, 'assets.scope.it', 'hardware-inventory');
    http_response_code(403);
    exit('این بخش فقط برای حوزه IT در دسترس است.');
}
$issuedToken = (string) ($_SESSION['hardware_inventory_issued_token'] ?? '');
$issuedLabel = (string) ($_SESSION['hardware_inventory_issued_label'] ?? '');
unset($_SESSION['hardware_inventory_issued_token'], $_SESSION['hardware_inventory_issued_label']);
if ($issuedToken === '') $issuedToken = null;
$errorMessage = '';
$successMessage = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require_csrf(false);
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'issue_agent') {
            $editor = require_permission('asset.edit');
            $issuedLabel = trim((string) ($_POST['label'] ?? ''));
            $issued = AgentAuthenticator::issue(db(), $issuedLabel, (int) $editor['id'], isset($_POST['can_directory_sync']) && $_POST['can_directory_sync'] === '1', trim((string) ($_POST['directory_domain'] ?? '')) ?: null, trim((string) ($_POST['directory_search_base_dn'] ?? '')) ?: null);
            $_SESSION['hardware_inventory_issued_token'] = $issued['token'];
            $_SESSION['hardware_inventory_issued_label'] = $issuedLabel;
            redirect('index.php?page=hardware-inventory');
        } elseif ($action === 'revoke_agent') {
            require_permission('asset.edit');
            AgentAuthenticator::revoke(db(), max(0, (int) ($_POST['agent_id'] ?? 0)));
            $successMessage = 'دسترسی عامل لغو شد.';
        } elseif ($action === 'link_directory_asset') {
            require_permission('asset.edit');
            $guid = strtolower(trim((string) ($_POST['directory_guid'] ?? '')));
            $assetIdRaw = trim((string) ($_POST['asset_id'] ?? ''));
            if ($assetIdRaw !== '' && !ctype_digit($assetIdRaw)) throw new RuntimeException('شناسه دارایی باید عددی باشد.');
            $assetId = $assetIdRaw === '' ? 0 : (int) $assetIdRaw;
            if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $guid)) {
                throw new RuntimeException('شناسه رایانه در Active Directory معتبر نیست.');
            }
            if ($assetId > 0) {
                $checkAsset = db()->prepare('SELECT id FROM inventory_assets WHERE id = ? LIMIT 1');
                $checkAsset->execute([$assetId]);
                if (!$checkAsset->fetchColumn()) throw new RuntimeException('دارایی انتخاب‌شده وجود ندارد.');
                $conflict = db()->prepare('SELECT directory_guid FROM inventory_directory_computers WHERE linked_asset_id = ? AND directory_guid <> ? LIMIT 1');
                $conflict->execute([$assetId, $guid]);
                if ($conflict->fetchColumn()) throw new RuntimeException('این دارایی قبلاً به یک رایانه AD دیگر متصل شده است.');
            }
            db()->prepare('UPDATE inventory_directory_computers SET linked_asset_id = ? WHERE directory_guid = ?')->execute([$assetId > 0 ? $assetId : null, $guid]);
            $successMessage = 'پیوند دستی Active Directory به دارایی به‌روزرسانی شد.';
        } elseif ($action === 'save_note') {
            $editor = require_permission('asset.edit');
            $assetId = max(0, (int) ($_POST['asset_id'] ?? 0));
            $field = trim((string) ($_POST['field_key'] ?? ''));
            $value = trim((string) ($_POST['field_value'] ?? ''));
            if ($assetId <= 0 || !in_array($field, ['location', 'owner', 'department', 'notes'], true)) {
                throw new RuntimeException('فیلد یا شناسه دارایی معتبر نیست.');
            }
            db()->prepare(
                'INSERT INTO inventory_asset_notes (asset_id, field_key, field_value, updated_by, updated_at)
                 VALUES (?, ?, ?, ?, NOW())
                 ON DUPLICATE KEY UPDATE field_value = VALUES(field_value), updated_by = VALUES(updated_by), updated_at = NOW()'
            )->execute([$assetId, $field, $value, (int) $editor['id']]);
            $successMessage = 'اطلاعات تکمیلی ذخیره شد.';
        }
    } catch (Throwable $e) {
        $errorMessage = $e instanceof PDOException
            ? 'ساختار پایگاه داده آماده نیست یا عملیات دیتابیس ناموفق بود. مهاجرت 043 را اجرا و گزارش فنی را بررسی کنید.'
            : $e->getMessage();
    }
}

$agents = [];
$assets = [];
$selectedAsset = null;
$components = [];
$changes = [];
$notes = [];
$directoryComputers = [];
$allAssetsForLink = [];
$directoryRun = null;
$directoryReady = false;
$schemaReady = true;
try {
    $agents = db()->query('SELECT id, agent_uuid, label, token_prefix, status, platform, can_directory_sync, directory_domain, directory_search_base_dn, agent_version, last_seen_at, created_at FROM inventory_agents ORDER BY created_at DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q !== '') {
        $like = '%' . $q . '%';
        $stmt = db()->prepare('SELECT * FROM inventory_assets WHERE hostname LIKE ? OR fqdn LIKE ? OR system_serial LIKE ? ORDER BY last_reported_at DESC LIMIT 250');
        $stmt->execute([$like, $like, $like]);
        $assets = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $assets = db()->query('SELECT * FROM inventory_assets ORDER BY last_reported_at DESC LIMIT 250')->fetchAll(PDO::FETCH_ASSOC);
    }
    try {
        $directoryComputers = db()->query('SELECT c.directory_guid, c.domain_name, c.hostname, c.dns_hostname, c.ou_path, c.description, c.site_name, c.enabled, c.operating_system, c.operating_system_version, c.last_logon_timestamp, c.linked_asset_id, a.hostname AS linked_asset_hostname, c.last_seen_at, c.stale_since FROM inventory_directory_computers c LEFT JOIN inventory_assets a ON a.id = c.linked_asset_id ORDER BY c.last_seen_at DESC LIMIT 200')->fetchAll(PDO::FETCH_ASSOC);
        $allAssetsForLink = db()->query('SELECT id, hostname FROM inventory_assets ORDER BY hostname LIMIT 1000')->fetchAll(PDO::FETCH_ASSOC);
        $directoryRun = db()->query("SELECT sync_uuid, domain_name, CASE WHEN MAX(is_complete) = 1 THEN 'success' ELSE 'partial' END AS status, MAX(is_complete) AS is_complete, SUM(objects_seen) AS objects_seen, SUM(objects_created) AS objects_created, SUM(objects_updated) AS objects_updated, SUM(objects_stale) AS objects_stale, SUM(conflicts) AS conflicts, SUM(error_count) AS error_count, MAX(completed_at) AS completed_at FROM inventory_directory_sync_runs WHERE sync_uuid = (SELECT sync_uuid FROM inventory_directory_sync_runs ORDER BY started_at DESC, id DESC LIMIT 1) GROUP BY sync_uuid, domain_name")->fetch(PDO::FETCH_ASSOC) ?: null;
        $directoryReady = true;
    } catch (PDOException) {
        $directoryReady = false;
    }
    $selectedId = max(0, (int) ($_GET['asset_id'] ?? 0));
    if ($selectedId > 0) {
        $stmt = db()->prepare('SELECT * FROM inventory_assets WHERE id = ? LIMIT 1');
        $stmt->execute([$selectedId]);
        $selectedAsset = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($selectedAsset) {
            $stmt = db()->prepare('SELECT category, component_key, component_type, payload_json, last_seen_at FROM inventory_components WHERE asset_id = ? AND is_present = 1 ORDER BY category, component_key');
            $stmt->execute([$selectedId]);
            $components = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt = db()->prepare('SELECT category, component_key, change_type, before_json, after_json, created_at FROM inventory_changes WHERE asset_id = ? ORDER BY created_at DESC LIMIT 100');
            $stmt->execute([$selectedId]);
            $changes = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt = db()->prepare('SELECT field_key, field_value FROM inventory_asset_notes WHERE asset_id = ?');
            $stmt->execute([$selectedId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $note) $notes[$note['field_key']] = $note['field_value'];
        }
    }
} catch (PDOException $e) {
    $schemaReady = false;
}

render_header('موجودی سخت‌افزار', $user);
echo '<section class="page-heading"><div><span class="eyebrow">HARDWARE INVENTORY</span><h1>مدیریت موجودی سخت‌افزار</h1><p>مخزن مستقل شناسنامه‌ها، عامل‌های نصب‌شده، Snapshotها و تغییرات قطعات.</p></div><div class="page-actions"><a class="button secondary" href="index.php?page=assets">شناسنامه‌های قدیمی</a></div></section>';
if ($successMessage !== '') echo '<div class="alert success">' . e($successMessage) . '</div>';
if ($errorMessage !== '') echo '<div class="alert danger">' . e($errorMessage) . '</div>';
if ($issuedToken !== null) {
    echo '<section class="card" style="border:1px solid var(--success,#27845b)"><h2>توکن عامل — نمایش یک‌باره</h2><p>این مقدار را در Secret Store یا متغیر محیطی مقصد ذخیره کنید. آن را در تیکت یا گزارش عمومی قرار ندهید.</p><code style="display:block;overflow-wrap:anywhere;padding:14px;background:var(--surface-2,#f4f5f7)">' . e($issuedToken) . '</code><p class="muted">عامل: ' . e($issuedLabel) . '</p></section>';
}
if (!$schemaReady) {
    echo '<section class="card"><h2>پایگاه داده هنوز آماده نیست</h2><p>ابتدا از دیتابیس پشتیبان بگیرید و سپس مهاجرت‌های <code>043</code> تا <code>050</code> را به‌ترتیب اجرا کنید. این ماژول جداول قدیمی دارایی را تغییر نمی‌دهد.</p></section>';
    render_footer();
    exit;
}

echo '<div class="grid grid-2">';
echo '<section class="card"><h2>ثبت عامل جدید</h2><p class="muted">برای هر رایانه یک توکن مستقل صادر کنید؛ توکن قابل لغو است و فقط هنگام صدور نمایش داده می‌شود.</p>';
if (user_can($user, 'asset.edit')) {
    echo '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="issue_agent"><label>نام عامل / رایانه<input name="label" maxlength="190" required placeholder="مثلاً PC-IT-014"></label><label class="checkbox-label"><input type="checkbox" name="can_directory_sync" value="1"> مجاز به همگام‌سازی Active Directory (فقط برای عامل سرور دامنه)</label><label>دامنه مجاز AD<input name="directory_domain" maxlength="190" placeholder="corp.example.local"></label><label>محدوده جست‌وجوی مجاز (Search Base DN)<input name="directory_search_base_dn" maxlength="1000" placeholder="OU=Computers,DC=corp,DC=example,DC=local"></label><button class="button" type="submit">صدور توکن عامل</button></form>';
} else {
    echo '<p>برای صدور یا لغو عامل، مجوز ویرایش دارایی لازم است.</p>';
}
echo '</section><section class="card"><h2>خلاصه موجودی</h2><div class="inventory-summary"><div><strong>' . count($assets) . '</strong><span>دارایی در فهرست جاری</span></div><div><strong>' . count(array_filter($agents, static fn($a) => $a['status'] === 'active')) . '</strong><span>عامل فعال (۱۰۰ مورد اخیر)</span></div><div><strong>' . count(array_filter($agents, static fn($a) => !empty($a['last_seen_at']) && strtotime((string)$a['last_seen_at']) > time() - 86400)) . '</strong><span>عامل گزارش‌دهنده در ۲۴ ساعت</span></div></div></section></div>';

echo '<section class="card"><div class="page-heading"><div><h2>عامل‌های ثبت‌شده</h2><p class="muted">وضعیت اتصال بر اساس آخرین heartbeat / گزارش</p></div></div><div class="table-wrap"><table><thead><tr><th>نام</th><th>شناسه</th><th>توکن</th><th>مجوز و محدوده AD</th><th>وضعیت</th><th>آخرین ارتباط</th><th>عملیات</th></tr></thead><tbody>';
foreach ($agents as $agent) {
    echo '<tr><td>' . e($agent['label']) . '</td><td><code>' . e($agent['agent_uuid']) . '</code></td><td><code>' . e($agent['token_prefix']) . '…</code></td><td>' . ((int) ($agent['can_directory_sync'] ?? 0) === 1 ? e((string) ($agent['directory_domain'] ?? 'مجاز') . ' / ' . (string) ($agent['directory_search_base_dn'] ?? '')) : '—') . '</td><td>' . e($agent['status']) . '</td><td>' . e((string) ($agent['last_seen_at'] ?? '—')) . '</td><td>';
    if ($agent['status'] === 'active' && user_can($user, 'asset.edit')) {
        echo '<form method="post" onsubmit="return confirm(\'توکن این عامل لغو شود؟\')">' . csrf_field() . '<input type="hidden" name="action" value="revoke_agent"><input type="hidden" name="agent_id" value="' . (int) $agent['id'] . '"><button class="button danger small" type="submit">لغو دسترسی</button></form>';
    } else echo '—';
    echo '</td></tr>';
}
if (!$agents) echo '<tr><td colspan="7">هنوز عاملی ثبت نشده است.</td></tr>';
echo '</tbody></table></div></section>';

echo '<section class="card"><div class="page-heading"><div><h2>فهرست دارایی‌ها</h2><p class="muted">هویت داخلی هر دارایی ثابت است؛ hostname و MAC به‌تنهایی مبنای ادغام نیستند.</p></div></div><form method="get" class="inline-form"><input name="q" value="' . e((string) ($_GET['q'] ?? '')) . '" placeholder="جست‌وجوی نام، FQDN یا سریال"><button class="button secondary" type="submit">جست‌وجو</button></form>';
echo '</section>';
if ($directoryReady) {
    echo '<section class="card"><div class="page-heading"><div><h2>کشف رایانه‌های Active Directory</h2><p class="muted">اشیای دایرکتوری مستقل از Agent نگهداری می‌شوند؛ همگام‌سازی ناقص نباید باعث حذف رایانه‌ها شود.</p></div></div>';
    if ($directoryRun) {
        echo '<p>دامنه: <strong>' . e($directoryRun['domain_name']) . '</strong> • آخرین اجرا: ' . e((string) ($directoryRun['completed_at'] ?? 'در حال اجرا')) . ' • وضعیت: ' . e($directoryRun['status']) . ' • کامل: ' . ((int) $directoryRun['is_complete'] === 1 ? 'بله' : 'خیر') . '</p>';
        echo '<p class="muted">مشاهده‌شده: ' . (int) $directoryRun['objects_seen'] . ' • ایجاد: ' . (int) $directoryRun['objects_created'] . ' • به‌روزرسانی: ' . (int) $directoryRun['objects_updated'] . ' • تعارض: ' . (int) $directoryRun['conflicts'] . ' • خطا: ' . (int) $directoryRun['error_count'] . '</p>';
    } else {
        echo '<p>هنوز اجرای همگام‌سازی Active Directory ثبت نشده است. عامل اختصاصی دامنه را با گزینه مجوز AD اجرا کنید.</p>';
    }
    echo '<datalist id="hardware-inventory-assets">';
    foreach ($allAssetsForLink as $linkAsset) echo '<option value="' . (int) $linkAsset['id'] . '" label="' . e($linkAsset['hostname']) . '"></option>';
    echo '</datalist>';
    echo '<div class="table-wrap"><table><thead><tr><th>نام رایانه</th><th>دامنه</th><th>OU</th><th>توضیحات AD</th><th>سایت</th><th>فعال</th><th>سیستم‌عامل</th><th>آخرین ورود</th><th>وضعیت Sync</th><th>پیوند با دارایی</th><th>آخرین مشاهده</th></tr></thead><tbody>';
    foreach ($directoryComputers as $computer) {
        echo '<tr><td>' . e((string) ($computer['dns_hostname'] ?: $computer['hostname'] ?: '—')) . '</td><td>' . e($computer['domain_name']) . '</td><td>' . e((string) ($computer['ou_path'] ?? '—')) . '</td><td>' . e((string) ($computer['description'] ?? '—')) . '</td><td>' . e((string) ($computer['site_name'] ?? '—')) . '</td><td>' . ($computer['enabled'] === null ? 'نامشخص' : ((int) $computer['enabled'] === 1 ? 'بله' : 'خیر')) . '</td><td>' . e(trim((string) ($computer['operating_system'] ?? '') . ' ' . (string) ($computer['operating_system_version'] ?? ''))) . '</td><td>' . e((string) ($computer['last_logon_timestamp'] ?? '—')) . '</td><td>' . (!empty($computer['stale_since']) ? 'قدیمی / خارج از آخرین Sync کامل' : 'مشاهده‌شده در Sync') . '</td><td>';
        if (user_can($user, 'asset.edit')) {
            echo '<form method="post" class="inline-form">' . csrf_field() . '<input type="hidden" name="action" value="link_directory_asset"><input type="hidden" name="directory_guid" value="' . e($computer['directory_guid']) . '"><input type="text" name="asset_id" list="hardware-inventory-assets" inputmode="numeric" pattern="[0-9]*" value="' . ((int) ($computer['linked_asset_id'] ?? 0) > 0 ? (int) $computer['linked_asset_id'] : '') . '" placeholder="شناسه دارایی / خالی برای قطع پیوند"><button class="button secondary small" type="submit">ذخیره</button></form>';
        } else {
            echo e((string) ($computer['linked_asset_hostname'] ?? 'بدون پیوند'));
        }
        echo '</td><td>' . e($computer['last_seen_at']) . '</td></tr>';
    }
    if (!$directoryComputers) echo '<tr><td colspan="11">هنوز رایانه‌ای از Active Directory دریافت نشده است.</td></tr>';
    echo '</tbody></table></div></section>';
} else {
    echo '<section class="card"><h2>Active Directory</h2><p>برای فعال‌شدن مخزن رایانه‌های AD، مهاجرت‌های 044 تا 049 را اجرا کنید.</p></section>';
}

echo '<section class="card">';
echo '<div class="table-wrap"><table><thead><tr><th>نام رایانه</th><th>سازنده / مدل</th><th>سریال</th><th>آخرین گزارش</th><th></th></tr></thead><tbody>';

foreach ($assets as $asset) {
    echo '<tr><td>' . e($asset['hostname']) . '</td><td>' . e(trim((string) ($asset['manufacturer'] ?? '') . ' ' . (string) ($asset['model'] ?? ''))) . '</td><td>' . e((string) ($asset['system_serial'] ?? '—')) . '</td><td>' . e((string) ($asset['last_reported_at'] ?? '—')) . '</td><td><a class="button secondary small" href="hardware-inventory.php?asset_id=' . (int) $asset['id'] . '">جزئیات</a></td></tr>';
}
if (!$assets) echo '<tr><td colspan="5">هنوز گزارشی دریافت نشده است.</td></tr>';
echo '</tbody></table></div></section>';

if ($selectedAsset) {
    echo '<section class="card"><h2>شناسنامه: ' . e($selectedAsset['hostname']) . '</h2><p class="muted">شناسه داخلی: ' . e($selectedAsset['asset_uuid']) . ' • ' . e((string) ($selectedAsset['fqdn'] ?? '')) . '</p>';
    echo '<h3>اطلاعات تکمیلی دستی</h3>';
    if (user_can($user, 'asset.edit')) {
        foreach (['location' => 'مکان استقرار', 'owner' => 'مسئول / تحویل‌گیرنده', 'department' => 'واحد سازمانی', 'notes' => 'توضیحات'] as $key => $label) {
            echo '<form method="post" class="inline-form">' . csrf_field() . '<input type="hidden" name="action" value="save_note"><input type="hidden" name="asset_id" value="' . (int) $selectedAsset['id'] . '"><input type="hidden" name="field_key" value="' . e($key) . '"><label>' . e($label) . '<input name="field_value" maxlength="4000" value="' . e((string) ($notes[$key] ?? '')) . '"></label><button class="button secondary small" type="submit">ذخیره</button></form>';
        }
    }
    echo '<h3>قطعات شناسایی‌شده</h3><div class="table-wrap"><table><thead><tr><th>دسته</th><th>کلید قطعه</th><th>نوع</th><th>مشخصات</th></tr></thead><tbody>';
    foreach ($components as $component) {
        echo '<tr><td>' . e($component['category']) . '</td><td>' . e($component['component_key']) . '</td><td>' . e($component['component_type']) . '</td><td><code>' . e((string) $component['payload_json']) . '</code></td></tr>';
    }
    if (!$components) echo '<tr><td colspan="4">اطلاعات قطعه‌ای دریافت نشده است.</td></tr>';
    echo '</tbody></table></div><h3>تاریخچه تغییرات</h3><div class="table-wrap"><table><thead><tr><th>زمان</th><th>دسته</th><th>قطعه</th><th>تغییر</th></tr></thead><tbody>';
    foreach ($changes as $change) echo '<tr><td>' . e($change['created_at']) . '</td><td>' . e($change['category']) . '</td><td>' . e($change['component_key']) . '</td><td>' . e($change['change_type']) . '</td></tr>';
    if (!$changes) echo '<tr><td colspan="4">تغییری ثبت نشده است.</td></tr>';
    echo '</tbody></table></div></section>';
}
render_footer();
