<?php
declare(strict_types=1);

// محافظ: این فایل فقط از طریق نقاط ورود معتبر (index.php هسته یا request-center.php) بارگذاری می‌شود؛ دسترسی مستقیم قطعاً ممنوع.
if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/lib/http-errors.php';

/**
 * Request Center requester workspace: create-request page.
 *
 * This page intentionally executes in the legacy front-controller scope while
 * its ownership moves into the module. Existing helpers, permission checks,
 * URLs, form fields and rendering behavior are preserved verbatim.
 */

if ($page === 'new-ticket') {
    $user = require_login();
    if (!user_can($user, 'ticket.create')) {
        request_center_error_page(403, 'دسترسی مجاز نیست', 'دسترسی به ثبت درخواست برای این حساب فعال نیست.');
    }
    if (defined('REQUEST_CENTER_INDEPENDENT_ENTRY')) {
        request_center_assert_create_schema();
    }
    $cdDvdRequestRecord = null;
    $retryDraft = is_array($_SESSION['rc_create_retry'] ?? null) ? $_SESSION['rc_create_retry'] : [];
    if ($retryDraft !== [] && (int) ($retryDraft['saved_at'] ?? 0) < time() - 1800) {
        $retryDraft = [];
    }
    // Consume the draft on page render so it cannot unexpectedly reappear in a
    // later, unrelated request; the user can still submit this rendered form.
    unset($_SESSION['rc_create_retry']);
    $subjectDefault = (string) ($retryDraft['subject'] ?? '');
    $descriptionDefault = (string) ($retryDraft['description'] ?? '');
    $retryServiceGroup = in_array((string) ($retryDraft['service_group'] ?? ''), ['it', 'support'], true) ? (string) $retryDraft['service_group'] : '';
    $retryServiceId = max(0, (int) ($retryDraft['service_id'] ?? 0));
    $retryUnitId = max(0, (int) ($retryDraft['requesting_unit_id'] ?? 0));
    $retryPriority = in_array((string) ($retryDraft['priority'] ?? ''), ['normal', 'urgent', 'critical'], true) ? (string) $retryDraft['priority'] : '';
    $retryAssetId = max(0, (int) ($retryDraft['asset_id'] ?? 0));
    $retrySupportLocation = (string) ($retryDraft['support_location'] ?? '');
    $retrySupportEquipment = (string) ($retryDraft['support_equipment'] ?? '');
    $retryParentTicketId = max(0, (int) ($retryDraft['parent_ticket_id'] ?? 0));
    $retryCustom = is_array($retryDraft['custom'] ?? null) ? $retryDraft['custom'] : [];
    if (($_GET['request'] ?? '') === 'cd_dvd_edit') {
        $candidate = cd_dvd_fetch_record((int) ($_GET['record_id'] ?? 0));
        if ($candidate && !cd_dvd_can_edit_records($user) && cd_dvd_can_view_record($candidate, $user)) {
            $cdDvdRequestRecord = $candidate;
            $subjectDefault = 'درخواست اصلاح رکورد CD/DVD ' . $candidate['media'] . ' ' . $candidate['serial'];
            $descriptionDefault = "لطفاً رکورد CD/DVD زیر را بررسی و در صورت تأیید اصلاح کنید.\n\n"
                . 'شناسه رکورد: ' . $candidate['id'] . "\n"
                . 'رسانه: ' . $candidate['media'] . "\n"
                . 'شماره: ' . $candidate['serial'] . "\n"
                . 'جهت: ' . ($candidate['direction'] === 'IN' ? 'ورود' : 'خروج') . "\n"
                . 'تاریخ: ' . $candidate['date_str'] . "\n"
                . 'شرح فعلی: ' . $candidate['info_desc'] . "\n\n"
                . 'شرح اصلاح موردنیاز: ';
        }
    }
    if ($cdDvdRequestRecord === null && $retryDraft === []) {
        // پیش‌پرکردن متن از آریا؛ در صورت وجود پیش‌نویس بازیابی‌شده، متن ارسالی کاربر اولویت دارد.
        $subjectDefault = mb_substr(trim((string) ($_GET['subject'] ?? '')), 0, 255, 'UTF-8');
        $descriptionDefault = mb_substr(trim((string) ($_GET['description'] ?? '')), 0, 5000, 'UTF-8');
    }
    require_once dirname(__DIR__) . '/lib/client-assets.php';
    $categories = db()->query('SELECT * FROM categories WHERE is_active = 1 ORDER BY service_group, name')->fetchAll();
    $clientIp = inventory_client_ip();
    $userAssets = request_center_selectable_assets($retryAssetId);
    if ($userAssets === []) {
        // اگر جدول assets هنوز هیچ سیستم نام‌گذاری‌شده‌ای ندارد، همگام‌سازی سبک AD را بی‌درنگ امتحان کن.
        request_center_sync_ad_computers_if_stale(false);
        $userAssets = request_center_selectable_assets($retryAssetId);
    }
    $clientDetection = request_center_detect_client_computer($user, $clientIp, $userAssets, false);
    $autoAssetId = (int) ($clientDetection['id'] ?? 0);
    $autoAssetSource = (string) ($clientDetection['source'] ?? '');
    $departments = [];
    // بخش‌های سازمانی از چارت سازمانی (org_units) خوانده می‌شوند و برای همهٔ نقش‌ها
    // نمایش داده می‌شوند تا درخواست به بخش انتخاب‌شده مسیردهی شود.
    if (defined('REQUEST_CENTER_INDEPENDENT_ENTRY')) {
        $departments = request_center_org_deputy_units($user);
    } else {
        org_ensure_schema();
        org_ticket_schema_ensure();
        $departments = function_exists('org_root_units') ? org_root_units() : org_deputy_units();
        ticket_service_ensure_schema();
    }
    $services = db()->query('SELECT id, name, code, service_group, requires_asset, default_priority, default_ticket_type, category_id FROM service_catalog WHERE is_active = 1 ORDER BY service_group, name')->fetchAll();
    $cdDvdServiceId = 0;
    if ($cdDvdRequestRecord) {
        $cdDvdServiceQuery = db()->prepare("SELECT id FROM service_catalog WHERE code = 'SUP-CDDVD' AND is_active = 1 LIMIT 1");
        $cdDvdServiceQuery->execute();
        $cdDvdServiceId = (int) ($cdDvdServiceQuery->fetchColumn() ?: 0);
    }
    $serviceFields = [];
    if ($services) {
        $serviceFieldQuery = db()->prepare('SELECT * FROM service_catalog_fields WHERE service_id = ? ORDER BY sort_order, id');
        foreach ($services as $service) {
            $serviceFieldQuery->execute([(int) $service['id']]);
            $serviceFields[(int) $service['id']] = $serviceFieldQuery->fetchAll();
        }
    }
    // ۱.۳۷.۲ (درخواست کاربر): فرم ثبت درخواست همیشه با حوزهٔ «خدمات کامپیوتری و IT» باز می‌شود.
    // تنها مسیر CD/DVD (که رسیدگی‌اش در پشتیبانی است) روی «پشتیبانی» می‌ماند.
    $ticketDefaultGroup = $cdDvdRequestRecord ? 'support' : 'it';
    $creationToken = '';
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['rc_create_tokens'] = is_array($_SESSION['rc_create_tokens'] ?? null)
            ? $_SESSION['rc_create_tokens']
            : [];
        foreach ($_SESSION['rc_create_tokens'] as $issuedToken => $issuedAt) {
            if (!is_string($issuedToken) || (int) $issuedAt < time() - 1800) {
                unset($_SESSION['rc_create_tokens'][$issuedToken]);
            }
        }
        $creationToken = bin2hex(random_bytes(32));
        $_SESSION['rc_create_tokens'][$creationToken] = time();
        // Keep the session bounded even if a user opens many create tabs.
        if (count($_SESSION['rc_create_tokens']) > 12) {
            asort($_SESSION['rc_create_tokens']);
            $_SESSION['rc_create_tokens'] = array_slice($_SESSION['rc_create_tokens'], -12, null, true);
        }
    }
    if ($creationToken === '') {
        request_center_error_page(503, 'نشست ثبت در دسترس نیست', 'نشست کاربری برای صدور کلید ثبت امن در دسترس نیست؛ صفحه را دوباره باز کنید.');
    }
    render_header('ثبت درخواست', $user);
    echo '<style id="rc-requester-create-page">
.page-heading{align-items:center;margin-bottom:18px}.page-heading h1{font-size:25px;letter-spacing:-.3px}.page-heading p{color:var(--muted,#66758b);font-size:13px}
.form-card{max-width:1040px;margin:0 auto 34px;padding:clamp(16px,2.4vw,28px);border:1px solid #e2e9f2;border-radius:16px;box-shadow:0 8px 28px rgba(25,55,90,.06)}
.form-card form{display:block}.form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px 18px;align-items:start}
.form-grid>label,.form-grid fieldset{display:flex;flex-direction:column;gap:7px;min-width:0;color:#334a66;font-size:12px;font-weight:700}
.form-grid>label.full,.form-grid fieldset.full{grid-column:1/-1}
.form-grid input:not([type=radio]):not([type=checkbox]):not([type=file]),.form-grid select,.form-grid textarea{width:100%;max-width:100%;min-height:42px;padding:10px 12px;border:1px solid #d9e2ee;border-radius:9px;background:#fff;color:#172b4d;font:inherit;font-size:13px;transition:border-color .15s,box-shadow .15s}
.form-grid textarea{min-height:105px;resize:vertical;line-height:1.9}
.form-grid input:focus,.form-grid select:focus,.form-grid textarea:focus{outline:0;border-color:#6e9bcf;box-shadow:0 0 0 3px rgba(36,89,166,.12)}
.form-grid input[readonly]{background:#f5f7fa;color:#738198}
.form-grid .field-help,.form-grid small{font-size:11px;font-weight:400;color:#718198;line-height:1.8}
.form-grid .group-combo{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px}
.form-grid .group-option{display:flex;align-items:center;gap:8px;padding:12px;border:1px solid #dce5f0;border-radius:10px;background:#f9fbfe;cursor:pointer}
.form-grid .group-option:has(input:checked){border-color:#8db0d8;background:#eff6ff;color:#1d4f86}
.form-grid .group-option input{accent-color:#2459a6}
.ticket-number-box{display:flex;align-items:center;justify-content:space-between;gap:12px;margin:0 0 20px;padding:12px 16px;border:1px solid #d9e6f5;border-radius:11px;background:linear-gradient(110deg,#f1f7ff,#fbfdff);color:#526780;font-size:12px}
.ticket-number-box strong{font-size:17px;color:#1f548f;direction:ltr;font-variant-numeric:tabular-nums}
.form-grid fieldset.service-fields{grid-column:1/-1;margin:0;padding:16px;border:1px solid #dfe7f0;border-radius:12px;background:#fbfcfe}
.form-grid fieldset.service-fields legend{padding:0 8px;color:#254f7e;font-size:13px}
.form-grid .asset-combo-box{position:relative;display:flex;align-items:center}
.form-grid .asset-combo-box .asset-search{padding-left:36px}
.form-grid .asset-clear-btn{position:absolute;left:8px;top:50%;transform:translateY(-50%);width:24px;height:24px;padding:0;border:0;border-radius:50%;background:#eef2f8;color:#4a5d78;font-size:15px;line-height:1;cursor:pointer;display:inline-flex;align-items:center;justify-content:center}
.form-grid .asset-clear-btn:hover{background:#dce6f5;color:#1d4f86}
.form-grid .asset-clear-btn[hidden]{display:none!important}
.form-grid .asset-results{max-height:240px;overflow:auto;border:1px solid #dce5f0;border-radius:9px;background:#fff;box-shadow:0 8px 20px rgba(20,45,80,.08)}
.form-grid .asset-results [role=option]{padding:9px 12px;cursor:pointer;direction:ltr;text-align:right;unicode-bidi:plaintext}
.form-grid .asset-results [role=option]:hover,.form-grid .asset-results [role=option].active{background:#eff6ff;color:#1d4f86}
.form-grid .asset-results [role=option][aria-selected=true]{font-weight:700;background:#e8f1fd}
.form-grid .file-input{padding:14px;border:1px dashed #b8c9dc;border-radius:11px;background:#f9fbfe}
.form-grid input[type=file]{max-width:100%;font-size:12px}
.form-card .actions{display:flex;justify-content:flex-end;margin-top:20px;padding-top:16px;border-top:1px solid #edf1f6}
.form-card .actions .button{min-width:170px;min-height:44px;font-weight:800}
@media(max-width:700px){.page-heading{align-items:flex-start;gap:12px}.page-heading h1{font-size:21px}.form-grid{grid-template-columns:1fr;gap:13px}.form-grid>label.full,.form-grid fieldset.full{grid-column:auto}.form-card{padding:15px;margin-inline:0}.form-grid .group-combo{grid-template-columns:1fr}.form-card .actions .button{width:100%}}
.form-grid label[hidden],.form-grid fieldset[hidden]{display:none!important}.form-grid .asset-results[hidden]{display:none!important}
</style>';
    echo '<section class="page-heading"><div><span class="eyebrow">درخواست جدید</span><h1>ثبت درخواست</h1><p>ابتدا حوزه خدمت را انتخاب کنید تا فرم و مسیر رسیدگی درست نمایش داده شود.</p></div><a class="button secondary" href="request-center.php">بازگشت به مرکز درخواست‌ها</a></section><section class="card form-card"><form method="post" enctype="multipart/form-data">' . csrf_field() . '<input type="hidden" name="action" value="create_ticket"><input type="hidden" name="request_token" value="' . e($creationToken) . '">' . ($cdDvdRequestRecord ? '<input type="hidden" name="cd_dvd_record_id" value="' . (int) $cdDvdRequestRecord['id'] . '">' : '');
    echo '<div class="ticket-number-box" data-next-it="' . e(request_center_ticket_number_peek('IT')) . '" data-next-support="' . e(request_center_ticket_number_peek('SUP')) . '"><span>شماره درخواست:</span><strong id="ticket-number-preview">' . e($ticketDefaultGroup === 'support' ? request_center_ticket_number_peek('SUP') : request_center_ticket_number_peek('IT')) . '</strong></div>';
    echo '<div class="form-grid"><label class="full">موضوع درخواست<input name="subject" required maxlength="255" value="' . e($subjectDefault) . '" placeholder="مثلاً: اختلال در اتصال به پرینتر واحد مالی"></label><label>حوزه خدمت<div class="group-combo"><label class="group-option"><input type="radio" name="service_group" value="it"' . (($retryServiceGroup !== '' ? $retryServiceGroup : $ticketDefaultGroup) === 'it' ? ' checked' : '') . '><span>خدمات کامپیوتری و IT</span></label><label class="group-option"><input type="radio" name="service_group" value="support"' . (($retryServiceGroup !== '' ? $retryServiceGroup : $ticketDefaultGroup) === 'support' ? ' checked' : '') . '><span>خدمات پشتیبانی</span></label></div></label><input type="hidden" name="category_id" id="category-selector" value=""><label>خدمت از کاتالوگ<select name="service_id" id="service-selector" required><option value="">انتخاب کنید…</option>';
    foreach ($services as $service) {
        $selectedServiceId = $cdDvdServiceId > 0 ? $cdDvdServiceId : $retryServiceId;
        $selected = ($selectedServiceId > 0 && (int) $service['id'] === $selectedServiceId) ? ' selected' : '';
        echo '<option value="' . (int) $service['id'] . '" data-service-group="' . e($service['service_group']) . '" data-category-id="' . (int) ($service['category_id'] ?? 0) . '" data-requires-asset="' . (int) $service['requires_asset'] . '"' . $selected . '>' . e($service['name']) . '</option>';
    }
    echo '</select><small class="field-help">ابتدا حوزه و سپس خدمت را انتخاب کنید؛ دسته‌بندی، اولویت و مسیر رسیدگی خودکار تنظیم می‌شود.</small></label>';
    if ($departments) {
        $myUnitId = function_exists('user_org_unit_id') ? user_org_unit_id($user) : 0;
        $sectionOverride = function_exists('org_section_override_allowed')
            ? org_section_override_allowed((string) ($user['role'] ?? ''))
            : in_array((string) ($user['role'] ?? ''), ['agent', 'supervisor', 'support_manager', 'primary_admin'], true);
        $myRootId = 0;
        if (function_exists('org_nearest_root_id') && $myUnitId > 0) {
            $myRootId = org_nearest_root_id($myUnitId, true);
        }
        if (!$sectionOverride) {
            // بیشتر نقش‌ها — حتی مدیر — بخش را از جایگاه خود در چارت می‌گیرند و قابل تغییر نیست؛
            // مقدار نهایی سمت سرور دوباره از چارت محاسبه می‌شود.
            $autoSectionName = '';
            foreach ($departments as $department) {
                if ((int) $department['id'] === $myRootId) {
                    $autoSectionName = (string) $department['name'];
                    break;
                }
            }
            $displayText = $autoSectionName !== ''
                ? $autoSectionName
                : 'بدون جایگاه — جایگاه فعالی در چارت سازمانی برای حساب شما ثبت نشده است';
            echo '<label>بخش سازمانی درخواست‌کننده<input value="' . e($displayText) . '" readonly><input type="hidden" name="requesting_unit_id" value="' . (int) $myRootId . '"><small class="field-help">به‌صورت خودکار از جایگاه شما در چارت سازمانی ثبت می‌شود و قابل تغییر نیست.</small></label>';
        } else {
            $preselectId = $retryUnitId > 0 ? $retryUnitId : ($myRootId > 0 ? $myRootId : $myUnitId);
            $mySectionKnown = false;
            foreach ($departments as $department) {
                if ((int) $department['id'] === $preselectId) {
                    $mySectionKnown = true;
                    break;
                }
            }
            if (!$mySectionKnown && $myRootId > 0) {
                $preselectId = $myRootId;
            }
            echo '<label>بخش سازمانی درخواست‌کننده<select name="requesting_unit_id" required><option value="">انتخاب کنید…</option>';
            foreach ($departments as $department) {
                echo '<option value="' . (int) $department['id'] . '" ' . ((int) $department['id'] === $preselectId ? 'selected' : '') . '>' . e($department['name']) . '</option>';
            }
            echo '</select><small class="field-help">' . ($mySectionKnown ? 'بخش سازمانی شما به‌صورت پیش‌فرض انتخاب شده است؛ ' : '') . 'درخواست به بخش انتخاب‌شده ارجاع داده می‌شود.</small></label>';
        }
    } else {
        echo '<label>بخش سازمانی درخواست‌کننده<input value="هیچ بخش سازمانی‌ای در چارت سازمانی تعریف نشده است" readonly></label>';
    }
     $selectedAssetInitial = $retryAssetId > 0 ? $retryAssetId : $autoAssetId;
     $assetLabelInitial = ($selectedAssetInitial > 0 && $retryAssetId === 0 && $autoAssetSource !== '')
         ? 'تشخیص خودکار (قابل تغییر)'
         : 'الزامی برای خدمات IT';
     echo '<label>اولویت<select name="priority"><option value="">پیش‌فرض خدمت</option><option value="normal"' . ($retryPriority === 'normal' ? ' selected' : '') . '>عادی</option><option value="urgent"' . ($retryPriority === 'urgent' ? ' selected' : '') . '>فوری</option><option value="critical"' . ($retryPriority === 'critical' ? ' selected' : '') . '>حیاتی</option></select></label><label class="ticket-asset-field" data-asset-combo data-asset-required-group="it" data-auto-asset-id="' . (int) $autoAssetId . '" data-auto-source="' . e($autoAssetSource) . '" data-has-retry="' . ($retryAssetId > 0 ? '1' : '0') . '">سیستم مرتبط <span class="auto-label" data-asset-label>' . e($assetLabelInitial) . '</span><div class="asset-combo-box"><input type="text" id="asset-search" name="asset_search_text" class="asset-search" placeholder="جستجو و انتخاب نام سیستم (مثلاً نام رایانه، کد اموال یا پلاک)" autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="asset-results" aria-required="true"><button type="button" class="asset-clear-btn" data-asset-clear hidden aria-label="تغییر یا پاک‌کردن سیستم انتخاب‌شده" title="تغییر سیستم">×</button></div><select name="asset_id" id="asset-selector" class="asset-native" tabindex="-1" aria-hidden="true"><option value="">بدون سیستم خاص / انتخاب نشده</option>';
     foreach ($userAssets as $asset) {
          // The choice label is exactly the computer's displayed name; asset tags,
          // IPs and automatic status text belong outside <option>.
          echo '<option value="' . (int) $asset['id'] . '" data-search="' . e((string) ($asset['search_tokens'] ?? '')) . '" ' . ((int) $asset['id'] === $selectedAssetInitial ? 'selected' : '') . '>' . e(asset_name_or($asset['hostname'])) . '</option>';
     }
       echo '</select><div class="asset-results" id="asset-results" role="listbox" hidden></div><small class="field-help" data-asset-help>برای همهٔ خدمات IT، انتخاب سیستم مرتبط از فهرست رسمی الزامی است؛ نام سیستم شما خودکار تشخیص داده می‌شود و در صورت نیاز می‌توانید آن را جست‌وجو و تغییر دهید.</small><small class="field-error" data-asset-error hidden></small></label><label class="support-field">محل خدمت / اتاق<span class="auto-label">برای پشتیبانی الزامی</span><input name="support_location" value="' . e($retrySupportLocation) . '" placeholder="ساختمان، طبقه، اتاق یا محل دقیق"></label><label class="support-field">تجهیز یا مورد درخواست<textarea name="support_equipment" rows="2" placeholder="مثلاً صندلی، میز، پرینتر عمومی یا تجهیزات اتاق">' . e($retrySupportEquipment) . '</textarea></label>' . ((is_staff_role($user['role']) || is_it_agent($user)) ? '<label>ارجاع به درخواست قبلی (اختیاری، کارشناسان)<input type="number" name="parent_ticket_id" value="' . ($retryParentTicketId > 0 ? $retryParentTicketId : '') . '" placeholder="شناسه داخلی درخواست"></label>' : '') . '<label class="full">شرح کامل مشکل<textarea name="description" required rows="8" placeholder="چه اتفاقی افتاده؟ از چه زمانی؟ چه پیامی می‌بینید؟">' . e($descriptionDefault) . '</textarea></label>';
      foreach ($serviceFields as $serviceId => $fields) {
          if (!$fields) { continue; }
          echo '<fieldset class="service-fields" data-service-fields="' . $serviceId . '"><legend>اطلاعات تکمیلی خدمت</legend><div class="form-grid">';
          foreach ($fields as $field) {
              $required = (int) $field['is_required'] === 1 ? ' required' : '';
              $name = 'custom[' . e($field['field_key']) . ']';
              $options = json_decode((string) $field['options_json'], true) ?: [];
              if ($field['field_type'] === 'textarea') {
                  echo '<label class="full">' . e($field['label']) . '<textarea name="' . $name . '" rows="3"' . $required . '>' . e((string) ($retryCustom[$field['field_key']] ?? '')) . '</textarea></label>';
              } elseif ($field['field_type'] === 'select') {
                  echo '<label>' . e($field['label']) . '<select name="' . $name . '"' . $required . '><option value="">انتخاب کنید</option>';
                  foreach ($options as $option) { echo '<option value="' . e($option) . '"' . ((string) ($retryCustom[$field['field_key']] ?? '') === (string) $option ? ' selected' : '') . '>' . e($option) . '</option>'; }
                  echo '</select></label>';
              } else {
                   $inputType = $field['field_type'] === 'number' ? 'number' : 'text';
                   $placeholder = $field['field_type'] === 'date' ? '۱۴۰۵/۰۱/۰۱' : '';
                   echo '<label>' . e($field['label']) . '<input type="' . $inputType . '" name="' . $name . '" value="' . e((string) ($retryCustom[$field['field_key']] ?? '')) . '" placeholder="' . $placeholder . '"' . $required . '></label>';
              }
          }
          echo '</div></fieldset>';
      }
      echo '<label class="full file-input">پیوست اختیاری<input type="file" name="attachment" accept=".pdf,.png,.jpg,.jpeg,.gif,.webp,.doc,.docx,.xls,.xlsx,.txt,.zip"><small>حداکثر ۸ مگابایت؛ PDF، تصویر، Word، Excel، TXT و ZIP</small><small class="field-help" data-attachment-feedback aria-live="polite">در صورت نیاز یک فایل پیوست کنید.</small></label></div><div class="actions"><button class="button" type="submit">ثبت درخواست</button></div></form></section>';
    echo '<script id="rc-create-form-interactions" nonce="' . e(csp_nonce()) . '">
(function(){
 var form=document.querySelector(".form-card form");if(!form)return;
 var service=document.getElementById("service-selector"),category=document.getElementById("category-selector");
 var groupInputs=Array.prototype.slice.call(form.querySelectorAll("[name=\"service_group\"]"));
 var assetWrap=form.querySelector("[data-asset-combo]"),assetSearch=document.getElementById("asset-search");
 var assetSelect=document.getElementById("asset-selector"),assetResults=document.getElementById("asset-results");
 var assetClear=form.querySelector("[data-asset-clear]"),assetLabel=form.querySelector("[data-asset-label]");
 var assetError=form.querySelector("[data-asset-error]"),numberBox=form.querySelector(".ticket-number-box");
 var numberPreview=document.getElementById("ticket-number-preview");
 var supportFields=Array.prototype.slice.call(form.querySelectorAll(".support-field"));
 var customFields=Array.prototype.slice.call(form.querySelectorAll("[data-service-fields]"));
 var submit=form.querySelector("button[type=\"submit\"]");
 var attachment=form.querySelector("[name=attachment]"),attachmentFeedback=form.querySelector("[data-attachment-feedback]");
 var userTouchedAsset=assetWrap&&assetWrap.dataset.hasRetry==="1";
 var detectedAssetId=assetWrap?String(assetWrap.dataset.autoAssetId||""):"";
 var digitMap={"۰":"0","۱":"1","۲":"2","۳":"3","۴":"4","۵":"5","۶":"6","۷":"7","۸":"8","۹":"9","٠":"0","١":"1","٢":"2","٣":"3","٤":"4","٥":"5","٦":"6","٧":"7","٨":"8","٩":"9"};
 function normText(str){
  return String(str||"").replace(/[۰-۹٠-٩]/g,function(ch){return digitMap[ch]||ch;}).trim().toLocaleLowerCase();
 }
 function getAssetOptions(){return assetSelect?Array.prototype.slice.call(assetSelect.options).slice(1):[];}
 var assetOptions=getAssetOptions();
 function updateClearBtn(){
  if(!assetClear||!assetSearch)return;
  assetClear.hidden=group()!=="it"||(!assetSearch.value&&(!assetSelect||!assetSelect.value));
 }
 function group(){var selected=groupInputs.find(function(input){return input.checked;});return selected?selected.value:"it";}
 function selectedService(){return service&&service.selectedOptions.length?service.selectedOptions[0]:null;}
 function applyAssetSelection(option,isAuto){
  if(!assetSelect||!assetSearch||!option)return;
  assetSelect.value=option.value;
  assetSearch.value=option.text;
  if(assetResults)assetResults.hidden=true;
  assetSearch.setAttribute("aria-expanded","false");
  assetSearch.removeAttribute("aria-activedescendant");
  assetSearch.setCustomValidity("");
  assetActiveIndex=-1;
  if(assetLabel)assetLabel.textContent=isAuto?"تشخیص خودکار (قابل تغییر)":"انتخاب‌شده از فهرست رسمی";
  if(assetLive)assetLive.textContent="سیستم "+option.text+" انتخاب شد.";
  if(assetError)assetError.hidden=true;
  updateClearBtn();
 }
 function bindExactTypedAsset(){
  if(!assetSelect||!assetSearch||assetSelect.value)return false;
  var q=normText(assetSearch.value);
  if(!q)return false;
  var exact=assetOptions.filter(function(opt){return normText(opt.text)===q;});
  if(exact.length===1){
   applyAssetSelection(exact[0],false);
   return true;
  }
  return false;
 }
 function renderAssets(query){
  if(!assetResults||!assetSearch)return;
  assetOptions=getAssetOptions();
  var q=normText(query||"");
  var matches=assetOptions.filter(function(option){
   if(!q)return true;
   var hay=normText(option.text+" "+(option.dataset.search||""));
   return hay.indexOf(q)!==-1;
  });
  assetResults.innerHTML="";
  var selectedIdx=-1;
  matches.forEach(function(option,idx){
   var isCurrent=!!(assetSelect&&assetSelect.value&&option.value===assetSelect.value);
   if(isCurrent)selectedIdx=idx;
   var item=document.createElement("div");item.setAttribute("role","option");item.tabIndex=-1;item.id="asset-option-"+idx;item.dataset.value=option.value;item.textContent=option.text;item.setAttribute("aria-selected",isCurrent?"true":"false");
   function choose(){userTouchedAsset=true;applyAssetSelection(option,false);}
   item.addEventListener("click",choose);item.addEventListener("keydown",function(event){if(event.key==="Enter"||event.key===" "){event.preventDefault();choose();}});
   assetResults.appendChild(item);
  });
  assetResults.hidden=matches.length===0;assetSearch.setAttribute("aria-expanded",matches.length?"true":"false");
  if(selectedIdx>=0&&!q&&assetResults.children[selectedIdx]){
   assetResults.children[selectedIdx].scrollIntoView({block:"nearest"});
  }
 }

 var assetActiveIndex=-1;
 var assetLive=document.createElement("div");assetLive.className="sr-only";assetLive.setAttribute("role","status");assetLive.setAttribute("aria-live","polite");
 if(assetResults&&assetResults.parentNode)assetResults.parentNode.insertBefore(assetLive,assetResults.nextSibling);
 if(assetSearch){assetSearch.setAttribute("role","combobox");assetSearch.setAttribute("aria-autocomplete","list");assetSearch.setAttribute("aria-controls","asset-results");assetSearch.setAttribute("aria-expanded","false");}
 function assetItems(){return assetResults?Array.prototype.slice.call(assetResults.querySelectorAll("[role=option]")):[];}
 function focusAsset(index){var options=assetItems();if(!options.length){assetActiveIndex=-1;return;}assetActiveIndex=(index+options.length)%options.length;options.forEach(function(item,i){item.setAttribute("aria-selected",i===assetActiveIndex?"true":"false");item.classList.toggle("active",i===assetActiveIndex);});var active=options[assetActiveIndex];active.scrollIntoView({block:"nearest"});assetSearch.setAttribute("aria-activedescendant",active.id);}
 function sync(){
  var g=group(),opt=selectedService();
  Array.prototype.forEach.call(service.options,function(option){
   if(!option.value)return;
   var allowed=option.dataset.serviceGroup===g;
   option.hidden=!allowed;option.disabled=!allowed;
  });
  if(opt&&opt.value&&opt.dataset.serviceGroup!==g){service.value="";opt=null;}
  if(category)category.value=opt?(opt.dataset.categoryId||""):"";
  customFields.forEach(function(fieldset){
   var active=!!opt&&fieldset.dataset.serviceFields===opt.value;
   fieldset.hidden=!active;
   Array.prototype.forEach.call(fieldset.querySelectorAll("input,select,textarea"),function(input){input.disabled=!active;});
  });
  supportFields.forEach(function(label){
   var active=g==="support";label.hidden=!active;
   Array.prototype.forEach.call(label.querySelectorAll("input,textarea,select"),function(input){input.disabled=!active;input.required=active&&input.name==="support_location";});
  });
  var requiresAsset=g==="it";
  if(assetWrap){assetWrap.hidden=g!=="it";assetSearch.disabled=g!=="it";assetSearch.required=requiresAsset;assetSearch.setAttribute("aria-required",requiresAsset?"true":"false");}
  if(assetSelect){assetSelect.disabled=g!=="it";assetSelect.required=false;}
  if(!requiresAsset&&assetSearch){assetSearch.setCustomValidity("");if(assetError)assetError.hidden=true;}
  if(numberBox&&numberPreview){numberPreview.textContent=g==="support"?numberBox.dataset.nextSupport:numberBox.dataset.nextIt;}
  if(submit)submit.disabled=false;
  updateClearBtn();
 }
 if(attachment){
   attachment.addEventListener("change",function(){
    var file=attachment.files&&attachment.files[0];
    if(!file){if(attachmentFeedback)attachmentFeedback.textContent="در صورت نیاز یک فایل پیوست کنید.";attachment.setCustomValidity("");return;}
    if(file.size>8*1024*1024){attachment.value="";attachment.setCustomValidity("حجم فایل پیوست نباید بیشتر از ۸ مگابایت باشد.");if(attachmentFeedback)attachmentFeedback.textContent="حجم فایل بیش از ۸ مگابایت است؛ فایل کوچک‌تری انتخاب کنید.";attachment.reportValidity();return;}
    attachment.setCustomValidity("");
    if(attachmentFeedback)attachmentFeedback.textContent=file.name+" · "+(file.size/1024/1024).toFixed(2)+" مگابایت";
   });
  }
 if(service)service.addEventListener("change",sync);
 groupInputs.forEach(function(input){input.addEventListener("change",function(){
  if(service)service.value="";
  if(group()!=="it"){
   if(assetSelect)assetSelect.value="";
   if(assetSearch)assetSearch.value="";
  }else if(assetSelect&&!assetSelect.value&&detectedAssetId&&detectedAssetId!=="0"){
   var autoOpt=getAssetOptions().find(function(o){return o.value===detectedAssetId;});
   if(autoOpt)applyAssetSelection(autoOpt,true);
  }
  sync();
 });});
 if(assetClear){
  assetClear.addEventListener("click",function(){
   userTouchedAsset=true;
   if(assetSelect)assetSelect.value="";
   if(assetSearch){assetSearch.value="";assetSearch.setCustomValidity("");assetSearch.focus();}
   if(assetLabel)assetLabel.textContent="الزامی برای خدمات IT";
   updateClearBtn();
   renderAssets("");
  });
 }
 if(assetSearch){
  assetSearch.addEventListener("input",function(){
   userTouchedAsset=true;
   if(assetSelect)assetSelect.value="";
   if(assetLabel)assetLabel.textContent="الزامی برای خدمات IT";
   assetActiveIndex=-1;
   assetSearch.removeAttribute("aria-activedescendant");
   assetSearch.setCustomValidity("");
   updateClearBtn();
   renderAssets(assetSearch.value);
   if(assetLive){var count=assetItems().length;assetLive.textContent=count?count+" سیستم در فهرست؛ با کلیدهای جهت‌دار انتخاب کنید.":"سیستمی با این عبارت پیدا نشد.";}
  });
  assetSearch.addEventListener("focus",function(){
   // اگر سیستمی از قبل انتخاب شده، همهٔ سیستم‌ها را نشان بده تا تغییر آن با یک کلیک انجام شود.
   renderAssets(assetSelect&&assetSelect.value?"":assetSearch.value);
  });
  assetSearch.addEventListener("click",function(){
   if(assetResults&&assetResults.hidden){
    renderAssets(assetSelect&&assetSelect.value?"":assetSearch.value);
   }
  });
  assetSearch.addEventListener("keydown",function(event){
   if(event.key==="ArrowDown"){event.preventDefault();if(assetResults.hidden)renderAssets(assetSelect&&assetSelect.value?"":assetSearch.value);focusAsset(assetActiveIndex+1);}
   if(event.key==="ArrowUp"&&!assetResults.hidden){event.preventDefault();focusAsset(assetActiveIndex<0?assetItems().length-1:assetActiveIndex-1);}
   if(event.key==="Home"&&!assetResults.hidden){event.preventDefault();focusAsset(0);}
   if(event.key==="End"&&!assetResults.hidden){event.preventDefault();focusAsset(assetItems().length-1);}
   if(event.key==="Enter"&&!assetResults.hidden&&assetActiveIndex>=0){event.preventDefault();var active=assetItems()[assetActiveIndex];if(active)active.click();}
   if(event.key==="Escape"){assetResults.hidden=true;assetSearch.setAttribute("aria-expanded","false");assetSearch.removeAttribute("aria-activedescendant");assetActiveIndex=-1;}
  });
  assetSearch.addEventListener("blur",function(){window.setTimeout(function(){if(assetResults&&!assetResults.contains(document.activeElement)){assetResults.hidden=true;assetSearch.setAttribute("aria-expanded","false");assetSearch.removeAttribute("aria-activedescendant");assetActiveIndex=-1;bindExactTypedAsset();}},140);});
 }
 if(form){
  form.addEventListener("submit",function(event){
   var requires=group()==="it";
   if(requires&&(!assetSelect||!assetSelect.value)){
    bindExactTypedAsset();
   }
   if(requires&&(!assetSelect||!assetSelect.value)){
    event.preventDefault();
    var msg=getAssetOptions().length===0
     ?"هیچ سیستم رسمی در فهرست ثبت نشده است؛ تنظیم دامین (Active Directory) یا ثبت سیستم توسط واحد IT لازم است."
     :"سیستم مرتبط را از فهرست رسمی سیستم‌ها انتخاب کنید.";
    assetSearch.setCustomValidity(msg);
    assetSearch.reportValidity();
    assetSearch.focus();
    if(assetError){assetError.textContent=msg;assetError.hidden=false;}
    return;
   }
   if(assetSearch)assetSearch.setCustomValidity("");
   if(attachment&&attachment.files&&attachment.files[0]&&attachment.files[0].size>8*1024*1024){event.preventDefault();attachment.setCustomValidity("حجم فایل پیوست نباید بیشتر از ۸ مگابایت باشد.");attachment.reportValidity();return;}
   if(submit){submit.disabled=true;submit.textContent="در حال ثبت درخواست…";}
  });
 }
 document.addEventListener("click",function(event){if(assetResults&&assetSearch&&assetWrap&&!assetWrap.contains(event.target)){assetResults.hidden=true;assetSearch.setAttribute("aria-expanded","false");}});
 sync();
 if(assetSelect&&assetSelect.value&&assetSearch){
  var current=assetOptions.find(function(option){return option.value===assetSelect.value;});
  if(current){assetSearch.value=current.text;updateClearBtn();}
 }
 // همگام‌سازی غیرمسدودکنندهٔ فهرست سیستم‌های Active Directory و تشخیص نام شبکهٔ کلاینت (NetBIOS / DNS)
 if(window.fetch&&assetSelect&&assetSearch){
  window.fetch("request-center.php?action=detect_client_asset",{credentials:"same-origin",headers:{"Accept":"application/json"}})
   .then(function(res){return res.ok?res.json():null;})
   .then(function(payload){
    if(!payload||!payload.ok)return;
    if(Array.isArray(payload.assets)&&payload.assets.length){
     var prevValue=assetSelect.value;
     while(assetSelect.options.length>1){assetSelect.remove(1);}
     payload.assets.forEach(function(item){
      var opt=document.createElement("option");
      opt.value=String(item.id);
      opt.textContent=String(item.name||"");
      opt.dataset.search=String(item.search||"");
      if(prevValue&&String(item.id)===prevValue)opt.selected=true;
      assetSelect.appendChild(opt);
     });
     assetOptions=getAssetOptions();
     if(prevValue){assetSelect.value=prevValue;}
    }
    var detId=payload.detected_id?String(payload.detected_id):"";
    if(detId&&detId!=="0"){
     detectedAssetId=detId;
     if(!userTouchedAsset&&group()==="it"&&(!assetSelect.value||payload.authoritative_ip)){
      var detOpt=assetOptions.find(function(o){return o.value===detId;});
      if(detOpt)applyAssetSelection(detOpt,true);
     }
    }
    if(assetResults&&!assetResults.hidden){
     renderAssets(assetSelect&&assetSelect.value?"":assetSearch.value);
    }
   })
   .catch(function(){});
 }
})();
</script>'; 
    echo '<script src="modules/request-center/Assets/request-center.js" defer></script>';
    render_footer();
    exit;
}
