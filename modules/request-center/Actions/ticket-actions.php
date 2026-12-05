<?php

declare(strict_types=1);

/**
 * actions/ticket-actions.php — ۷ اکشن POST چرخهٔ کامل درخواست‌ها (فاز ۲ بازسازی، برش ۲ — نسخهٔ ۱.۶۲.۱۳).
 *
 * شرح فارسی بخش‌ها (به ترتیب داخل فایل):
 *   create_ticket               ثبت درخواست جدید (با پیوست‌ها، حوزه، و ارجاع خودکار به کارشناس)
 *   cancel_ticket               ثبت درخواستِ لغو از سوی کاربر ثبت‌کننده
 *   decide_ticket_cancellation  تصمیم مسئول دربارهٔ لغو (تأیید یا رد)
 *   claim_ticket                برداشتن درخواست از صف توسط کارشناس (به عهده گرفتن)
 *   reopen_ticket               بازگشایی درخواستِ بسته‌شده
 *   reply                       ثبت پاسخ/گفتگو روی درخواست (با پیوست و تغییر وضعیت)
 *   update_ticket               ویرایش مشخصات درخواست (اولویت، حوزه، مسئول و ...)
 *
 * این فایل توسط رجیستری مستقل Actions/dispatch.php بارگذاری می‌شود و در حوزهٔ
 * اجرایی request_center_handle_post اجرا می‌گردد؛ قرارداد متغیرهای $action و $user
 * از سوی POST runner تأمین می‌شود. مسیر legacy فقط یک فراخوان سازگاری باقی مانده است.
 */

// محافظ: فایل اکشن فقط در runtime احرازشدهٔ سامانه بارگذاری می‌شود؛ دسترسی مستقیم ممنوع.
if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

        // ───── گروه اکشن: چرخهٔ کامل درخواست‌ها (ثبت/پاسخ/ارجاع/بستن) ─────
        if ($action === 'create_ticket') {
            // مجوز باید در handler سمت سرور هم کنترل شود؛ پنهان‌کردن فرم کافی نیست.
            $user = require_permission('ticket.create');
            if (defined('REQUEST_CENTER_INDEPENDENT_ENTRY')) {
                $requestToken = trim((string) ($_POST['request_token'] ?? ''));
                if (!is_array($_SESSION['rc_create_tokens'] ?? null)) {
                    $_SESSION['rc_create_tokens'] = [];
                }
                $issuedTokens = $_SESSION['rc_create_tokens'];
                $issuedAt = is_array($issuedTokens) ? ($issuedTokens[$requestToken] ?? null) : null;
                if (!preg_match('/^[a-f0-9]{64}$/', $requestToken)
                    || !is_numeric($issuedAt)
                    || (int) $issuedAt < time() - 1800) {
                    throw new RuntimeException('این فرم قبلاً ارسال شده یا اعتبار آن پایان یافته است؛ صفحه ثبت درخواست را تازه کنید.');
                }
                // Consume before any write. PHP's active session lock serializes
                // duplicate submissions from the same authenticated session.
                unset($_SESSION['rc_create_tokens'][$requestToken]);
                request_center_assert_create_schema();
            } else {
                ticket_service_ensure_schema();
                org_ticket_schema_ensure();
            }
            $subject = post_value('subject');
            $description = post_value('description');
            $categoryId = (int) ($_POST['category_id'] ?? 0) ?: null;
            $serviceId = (int) ($_POST['service_id'] ?? 0) ?: null;
            $ticketType = valid_choice(post_value('ticket_type', 'incident'), ['incident', 'request', 'problem', 'change'], 'incident');
            if (!is_staff_role($user['role']) && in_array($ticketType, ['problem', 'change'], true)) {
                $ticketType = 'request';
            }
             $serviceGroup = valid_choice(post_value('service_group', user_service_group($user)), ['it', 'support'], 'support');
             $handlingUnitId = null;
             $service = null;
             $customFields = [];
             $cdDvdRequestId = (int) ($_POST['cd_dvd_record_id'] ?? 0);
             $cdDvdRequestRecord = null;
             if ($cdDvdRequestId > 0) {
                 $cdDvdRequestRecord = cd_dvd_fetch_record($cdDvdRequestId);
                 if (!$cdDvdRequestRecord || cd_dvd_can_edit_records($user) || !cd_dvd_can_view_record($cdDvdRequestRecord, $user)) {
                     throw new RuntimeException('رکورد CD/DVD برای درخواست اصلاح معتبر نیست.');
                 }
                 $customFields['_cd_dvd_request'] = 'edit';
                 $customFields['_cd_dvd_record_id'] = (string) $cdDvdRequestId;
                 $serviceGroup = 'support';
                 $serviceId = null;
                 $categoryId = null;
             }
            if ($serviceId !== null) {
                $serviceQuery = db()->prepare('SELECT * FROM service_catalog WHERE id = ? AND is_active = 1 LIMIT 1');
                $serviceQuery->execute([$serviceId]);
                $service = $serviceQuery->fetch();
                if (!$service) {
                    throw new RuntimeException('خدمت انتخاب‌شده فعال نیست.');
                }
                $serviceGroup = (string) $service['service_group'];
                // وقتی خدمت از کاتالوگ انتخاب شده است، دسته‌بندی مرجع از خود رکورد خدمت خوانده می‌شود
                // تا مقدار جاماندهٔ فیلد مخفی مرورگر باعث خطای ناسازگاری حوزه نشود.
                $categoryId = (int) ($service['category_id'] ?? 0) ?: null;
                $handlingUnitId = (int) ($service['handling_unit_id'] ?? 0) ?: null;
                $ticketType = valid_choice((string) ($service['default_ticket_type'] ?? $ticketType), ['incident', 'request', 'problem', 'change'], $ticketType);
                $fieldQuery = db()->prepare('SELECT * FROM service_catalog_fields WHERE service_id = ? ORDER BY sort_order, id');
                $fieldQuery->execute([$serviceId]);
                foreach ($fieldQuery->fetchAll() as $field) {
                    $fieldValue = trim((string) ($_POST['custom'][$field['field_key']] ?? ''));
                    if ((int) $field['is_required'] === 1 && $fieldValue === '') {
                        throw new RuntimeException('فیلد «' . $field['label'] . '» الزامی است.');
                    }
                    if ($field['field_type'] === 'select' && $fieldValue !== '') {
                        $options = json_decode((string) $field['options_json'], true) ?: [];
                        if (!in_array($fieldValue, $options, true)) {
                            throw new RuntimeException('مقدار فیلد «' . $field['label'] . '» معتبر نیست.');
                        }
                    }
                    if ($field['field_type'] === 'date' && $fieldValue !== '' && jalali_input_to_gregorian($fieldValue) === null) {
                        throw new RuntimeException('تاریخ فیلد «' . $field['label'] . '» باید به‌صورت جلالی وارد شود.');
                    }
                    $customFields[$field['field_key']] = $fieldValue;
                 }
             }
             if ($cdDvdRequestRecord) {
                 $serviceGroup = 'support';
                 $ticketType = 'request';
             }
             if ($serviceId === null && !$cdDvdRequestRecord) {
                 throw new RuntimeException('نوع خدمت را از فهرست انتخاب کنید.');
             }
             if ($categoryId !== null) {
                $categoryCheck = db()->prepare('SELECT id, name, service_group, is_active FROM categories WHERE id = ? LIMIT 1');
                $categoryCheck->execute([$categoryId]);
                $categoryRow = $categoryCheck->fetch();
                $categoryCompatible = is_array($categoryRow)
                    && (int) ($categoryRow['is_active'] ?? 0) === 1
                    && (string) ($categoryRow['service_group'] ?? '') === $serviceGroup;
                if (!$categoryCompatible) {
                    if ($service !== null) {
                        // خودترمیم خدمات قبلی کاتالوگ که هنگام تعریف به دسته‌بندی حوزهٔ دیگر وصل شده بودند:
                        // اگر دستهٔ هم‌نام فعال در همان حوزه وجود داشت جایگزین می‌شود و در غیر این صورت به «بدون دسته» اصلاح می‌گردد.
                        $replacementCategoryId = null;
                        if (is_array($categoryRow) && trim((string) ($categoryRow['name'] ?? '')) !== '') {
                            $sameNameCat = db()->prepare('SELECT id FROM categories WHERE service_group = ? AND name = ? AND is_active = 1 LIMIT 1');
                            $sameNameCat->execute([$serviceGroup, trim((string) $categoryRow['name'])]);
                            $foundCatId = (int) ($sameNameCat->fetchColumn() ?: 0);
                            if ($foundCatId > 0) {
                                $replacementCategoryId = $foundCatId;
                            }
                        }
                        $categoryId = $replacementCategoryId;
                        try {
                            db()->prepare('UPDATE service_catalog SET category_id = ? WHERE id = ?')->execute([$replacementCategoryId, (int) $service['id']]);
                        } catch (Throwable) {
                        }
                    } else {
                        throw new RuntimeException('دسته‌بندی انتخاب‌شده با حوزه خدمت سازگار نیست.');
                    }
                }
            }
            if ($handlingUnitId !== null) {
                $unitVerify = db()->prepare('SELECT code FROM handling_units WHERE id = ? AND is_active = 1 LIMIT 1');
                $unitVerify->execute([$handlingUnitId]);
                if ((string) $unitVerify->fetchColumn() !== $serviceGroup) {
                    $handlingUnitId = null;
                }
            }
            if ($handlingUnitId === null) {
                $unitQuery = db()->prepare('SELECT id FROM handling_units WHERE code = ? AND is_active = 1 LIMIT 1');
                $unitQuery->execute([$serviceGroup]);
                $handlingUnitId = (int) ($unitQuery->fetchColumn() ?: 0) ?: null;
            }
            $departmentId = (int) ($_POST['department_id'] ?? 0) ?: (int) ($user['department_id'] ?? 0) ?: null;
            if (!is_global_ticket_role($user['role']) && !is_it_agent($user)) {
                $departmentId = (int) ($user['department_id'] ?? 0) ?: null;
            }
            // بخش سازمانی درخواست‌کننده از چارت سازمانی (org_units) جدا از مسیر رسیدگی
            // در ستون مستقل ذخیره می‌شود و درخواست به همان بخش مسیردهی می‌شود.
            // فقط نقش‌های ثبت به‌جای دیگران (کارشناس/سوپروایزر/مدیر پشتیبانی/ادمین اصلی)
            // می‌توانند بخش را دستی انتخاب کنند؛ بقیه — حتی مدیر — مقدار از چارت خوانده می‌شود.
            $sectionOverride = function_exists('org_section_override_allowed')
                ? org_section_override_allowed((string) ($user['role'] ?? ''))
                : in_array((string) ($user['role'] ?? ''), ['agent', 'supervisor', 'support_manager', 'primary_admin'], true);
            if ($sectionOverride) {
                $requestingUnitId = (int) ($_POST['requesting_unit_id'] ?? 0) ?: null;
                if ($requestingUnitId !== null && function_exists('org_unit_by_id')) {
                    $requestingUnit = org_unit_by_id($requestingUnitId);
                    $allowedTypes = function_exists('org_root_types') ? org_root_types() : ['deputy'];
                    if (!$requestingUnit || !in_array((string) ($requestingUnit['unit_type'] ?? ''), $allowedTypes, true) || (int) ($requestingUnit['is_active'] ?? 0) !== 1) {
                        throw new RuntimeException('بخش سازمانی انتخاب‌شده معتبر نیست؛ از فهرست بخش‌های سازمانی یک گزینهٔ فعال انتخاب کنید.');
                    }
                }
                $requestCenterRoots = function_exists('org_root_units') ? org_root_units() : [];
                if ($requestingUnitId === null && ($requestCenterRoots !== [] || (function_exists('org_deputy_units') && org_deputy_units() !== []))) {
                    throw new RuntimeException('انتخاب «بخش سازمانی درخواست‌کننده» الزامی است.');
                }
            } else {
                $myOrgUnitId = function_exists('user_org_unit_id') ? user_org_unit_id($user) : (int) ($user['org_unit_id'] ?? 0);
                $requestingUnitId = ($myOrgUnitId > 0 && function_exists('org_nearest_root_id'))
                    ? (org_nearest_root_id($myOrgUnitId, true) ?: null)
                    : null;
                // کاربر بدون جایگاه فعال: درخواست با «بدون جایگاه» ثبت می‌شود (نه خطا).
            }
            if ($requestingUnitId !== null && function_exists('org_unit_routing_department_id')) {
                $routingDepartmentId = org_unit_routing_department_id($requestingUnitId);
                if ($routingDepartmentId > 0) {
                    $departmentId = $routingDepartmentId;
                }
            }
            require_once dirname(__DIR__) . '/lib/client-assets.php';
            $assetId = (int) ($_POST['asset_id'] ?? 0) ?: null;
            if ($serviceGroup !== 'it') {
                $assetId = null;
            }
            // طبق سیاست ثبت درخواست، برای همهٔ خدمات IT انتخاب سیستم از فهرست رسمی (AD + جدول assets) الزامی است
            // و همهٔ کاربران مجاز به ثبت درخواست می‌توانند هر سیستم رسمی فعال را انتخاب کنند.
            $requiresAsset = $serviceGroup === 'it';
            if ($requiresAsset && $assetId === null) {
                $typedAssetName = trim((string) ($_POST['asset_search_text'] ?? ''));
                if ($typedAssetName !== '') {
                    $exactAsset = request_center_find_selectable_asset_by_exact_name($typedAssetName);
                    if ($exactAsset !== null) {
                        $assetId = (int) $exactAsset['id'];
                        $_POST['asset_id'] = (string) $assetId;
                    }
                }
            }
            if ($requiresAsset && $assetId === null) {
                throw new RuntimeException('برای همهٔ خدمات IT، انتخاب «سیستم مرتبط» از فهرست رسمی الزامی است. نام سیستم را جست‌وجو و از فهرست انتخاب کنید.');
            }
            if ($assetId !== null) {
                $assetRow = request_center_find_selectable_asset_by_id($assetId);
                if ($assetRow === null) {
                    throw new RuntimeException('سیستم انتخاب‌شده در فهرست رسمی سیستم‌های فعال یافت نشد.');
                }
            }
             $supportLocation = post_value('support_location');
             $supportEquipment = post_value('support_equipment');
             if ($cdDvdRequestRecord && $supportLocation === '') {
                 $supportLocation = 'کنترل CD/DVD';
             }
            if ($serviceGroup === 'support' && $supportLocation === '') {
                throw new RuntimeException('برای درخواست پشتیبانی، محل خدمت یا اتاق را وارد کنید.');
            }
            $priority = valid_choice(post_value('priority') ?: (string) ($service['default_priority'] ?? 'normal'), ['normal', 'urgent', 'critical'], 'normal');
            $parentTicketId = (int) ($_POST['parent_ticket_id'] ?? 0) ?: null;
            $canReferenceTicket = is_staff_role($user['role']) || is_it_agent($user);
            if ($parentTicketId !== null) {
                $parentTicket = $canReferenceTicket ? fetch_ticket($parentTicketId) : null;
                if (!$parentTicket || !can_view_ticket($parentTicket, $user)) {
                    $parentTicketId = null;
                    flash('warning', 'درخواست مرجع نامعتبر بود و نادیده گرفته شد.');
                }
            }
            $slaMinutes = priority_sla_minutes($priority);
            $createdAt = new DateTimeImmutable('now', new DateTimeZone((string) cfg('app.timezone', 'Asia/Tehran')));
            $dueAt = business_due_at($slaMinutes, $createdAt)->format('Y-m-d H:i:s');
            $ola = ola_deadlines($departmentId, $priority, $createdAt->format('Y-m-d H:i:s'));
            if ($subject === '' || $description === '') {
                throw new RuntimeException('عنوان و شرح مشکل الزامی است.');
            }
            // Reserve and commit the sequential identifier before opening the ticket
            // transaction; a later rollback must not make an already observed number reusable.
            $ticketNo = defined('REQUEST_CENTER_INDEPENDENT_ENTRY')
                ? request_center_ticket_number_next(ticket_number_prefix($serviceGroup))
                : ticket_number_next(ticket_number_prefix($serviceGroup));
            db()->beginTransaction();
            $agentId = choose_handling_agent($serviceGroup, $departmentId, (int) $user['id']);
            $initialStatus = $agentId ? 'assigned' : 'manager_review';
            $query = db()->prepare('INSERT INTO tickets (ticket_no, subject, description, category_id, service_id, requesting_unit_id, ticket_type, parent_ticket_id, custom_fields, service_group, department_id, asset_id, handling_unit_id, support_location, support_equipment, priority, requester_id, assigned_to, assigned_at, status, sla_minutes, due_at, ola_policy_id, ola_response_due_at, ola_due_at, ola_escalation_1_at, ola_escalation_2_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ' . ($agentId ? 'NOW()' : 'NULL') . ', "' . $initialStatus . '", ?, ?, ?, ?, ?, ?, ?)');
            $query->execute([$ticketNo, $subject, $description, $categoryId, $serviceId, $requestingUnitId, $ticketType, $parentTicketId, json_encode($customFields, JSON_UNESCAPED_UNICODE), $serviceGroup, $departmentId, $assetId, $handlingUnitId, $supportLocation ?: null, $supportEquipment ?: null, $priority, $user['id'], $agentId, $slaMinutes, $dueAt, $ola['policy_id'], $ola['response_due_at'], $ola['due_at'], $ola['escalation_1_at'], $ola['escalation_2_at']]);
            $ticketId = (int) db()->lastInsertId();
            if ($ticketId > 0) {
                ticket_number_cache_set($ticketId, $ticketNo);
            }
            $workflow = new RequestCenterWorkflowService(db());
            $messageId = $workflow->appendMessage($ticketId, (int) $user['id'], $description);
            store_attachment($messageId, $_FILES['attachment'] ?? []);
             $ticketAuditMeta = [
                 'subject' => $subject,
                 'priority' => $priority,
                 'initial_status' => $initialStatus,
                 'due_at' => $dueAt,
                 'ola_policy_id' => $ola['policy_id'],
                 'ola_response_due_at' => $ola['response_due_at'],
                 'ola_due_at' => $ola['due_at'],
                 'ola_escalation_1_at' => $ola['escalation_1_at'],
                 'ola_escalation_2_at' => $ola['escalation_2_at'],
             ];
             $ticketEventDetails = [
                 'department_id' => $departmentId,
                 'sla_minutes' => $slaMinutes,
                 'due_at' => $dueAt,
                 'ola_policy_id' => $ola['policy_id'],
                 'ola_response_due_at' => $ola['response_due_at'],
                 'ola_due_at' => $ola['due_at'],
                 'ola_escalation_1_at' => $ola['escalation_1_at'],
                 'ola_escalation_2_at' => $ola['escalation_2_at'],
                 'ticket_type' => $ticketType,
                 'service_id' => $serviceId,
             ];
             if ($cdDvdRequestRecord) {
                 $ticketAuditMeta['cd_dvd_record_id'] = $cdDvdRequestId;
                 $ticketEventDetails['cd_dvd_record_id'] = $cdDvdRequestId;
             }
             save_audit_required((int) $user['id'], 'ticket_created', $ticketId, $ticketAuditMeta);
             log_ticket_event($ticketId, (int) $user['id'], 'created', null, $initialStatus, $ticketEventDetails);
            if ($agentId) {
                // مبدأ null است چون درخواست مستقیم با وضعیت assigned ساخته شد و هیچ‌وقت در
                // manager_review نبود؛ ثبت گذاری که رخ نداده، تاریخچه را دروغ می‌کرد.
                log_ticket_event($ticketId, (int) $user['id'], 'auto_assigned', null, 'assigned', ['assigned_to' => $agentId]);
            }
            request_center_notify_ticket_parties($ticketId, 'ticket_created', 'درخواست جدید ثبت شد', 'درخواست ' . ticket_number($ticketId) . ' برای رسیدگی ثبت شد.', (int) $user['id'], true);
            if ($assetId) {
                record_asset_history((int) $assetId, 'ticket_created', 'ثبت درخواست ' . ticket_number($ticketId), (int) $user['id'], $ticketId, $subject);
            }
            db_commit_or_fail('ticket:create_ticket');
            flash('success', 'درخواست ' . ticket_number($ticketId) . ' ثبت شد.');
            redirect(request_center_ticket_return_url($ticketId));
        }

        if ($action === 'cancel_ticket') {
            $cancelUser = require_permission('ticket.create');
            $ticketId = (int) ($_POST['ticket_id'] ?? 0);
            $ticket = fetch_ticket($ticketId);
            $requesterCanCancel = $ticket && ticket_requester_can_cancel($ticket, $cancelUser);
            $unitHeadCanRequestCancel = !$requesterCanCancel && $ticket
                && function_exists('request_center_manager_can_request_cancel')
                && request_center_manager_can_request_cancel($ticket, $cancelUser);
            if (!$requesterCanCancel && !$unitHeadCanRequestCancel) {
                throw new RuntimeException('فقط ثبت‌کنندهٔ درخواست یا مدیر واحدِ همان زیرمجموعه می‌تواند برای درخواستِ باز «درخواست لغو» ثبت کند.');
            }
            $oldStatus = (string) $ticket['status'];
            $reason = post_value('cancel_reason');
            if ($reason === '') {
                throw new RuntimeException('برای لغو یا درخواست لغو درخواست، دلیل را بنویسید.');
            }
            if (mb_strlen($reason, 'UTF-8') > 1000) {
                throw new RuntimeException('دلیل لغو نباید بیشتر از ۱۰۰۰ نویسه باشد.');
            }

            // لغو مستقیم فقط برای ثبت‌کننده؛ مدیر واحد همیشه مسیر «درخواست لغو» دارد.
            $directCancellation = $requesterCanCancel && ticket_requester_can_cancel_directly($ticket);
            db()->beginTransaction();
            if ($directCancellation) {
                [$cancelDueAt, $cancelPauseAt, $cancelPauseMinutes] = ticket_sla_transition($ticket, 'cancelled', (string) $ticket['priority']);
                $cancelOla = ticket_ola_transition($ticket, 'cancelled', (string) $ticket['priority']);
                $workflow = new RequestCenterWorkflowService(db());
                $cancelApplied = $workflow->transition($ticketId, $oldStatus, 'cancelled', [
                    'due_at' => $cancelDueAt,
                    'sla_paused_at' => $cancelPauseAt,
                    'sla_pause_minutes' => $cancelPauseMinutes,
                    'ola_policy_id' => $cancelOla['policy_id'],
                    'ola_response_due_at' => $cancelOla['response_due_at'],
                    'ola_due_at' => $cancelOla['due_at'],
                    'ola_escalation_1_at' => $cancelOla['escalation_1_at'],
                    'ola_escalation_2_at' => $cancelOla['escalation_2_at'],
                ], 'requester_cancel', [
                    'requester_id' => (int) $cancelUser['id'],
                    'priority' => $ticket['priority'],
                    'department_id' => $ticket['department_id'] ?? null,
                    'service_group' => $ticket['service_group'] ?? null,
                    'due_at' => $ticket['due_at'] ?? null,
                    'sla_minutes' => $ticket['sla_minutes'] ?? null,
                    'sla_paused_at' => $ticket['sla_paused_at'] ?? null,
                    'sla_pause_minutes' => $ticket['sla_pause_minutes'] ?? null,
                    'ola_policy_id' => $ticket['ola_policy_id'] ?? null,
                    'ola_response_due_at' => $ticket['ola_response_due_at'] ?? null,
                    'ola_due_at' => $ticket['ola_due_at'] ?? null,
                    'ola_escalation_1_at' => $ticket['ola_escalation_1_at'] ?? null,
                    'ola_escalation_2_at' => $ticket['ola_escalation_2_at'] ?? null,
                ]);
                if (!$cancelApplied) {
                    throw new RuntimeException('وضعیت درخواست هم‌زمان تغییر کرد؛ صفحه را تازه کنید.');
                }
                (new RequestCenterWorkflowService(db()))->appendMessage($ticketId, (int) $cancelUser['id'], 'درخواست پیش از ارجاع به کارشناس، به درخواست ثبت‌کننده لغو شد: ' . $reason);
                $cancelSlaOlaAudit = [
                    'due_at' => $cancelDueAt,
                    'sla_paused_at' => $cancelPauseAt,
                    'sla_pause_minutes' => $cancelPauseMinutes,
                    'ola_policy_id' => $cancelOla['policy_id'],
                    'ola_response_due_at' => $cancelOla['response_due_at'],
                    'ola_due_at' => $cancelOla['due_at'],
                    'ola_escalation_1_at' => $cancelOla['escalation_1_at'],
                    'ola_escalation_2_at' => $cancelOla['escalation_2_at'],
                ];
                save_audit_required((int) $cancelUser['id'], 'ticket_cancelled_by_requester', $ticketId, [
                    'reason' => $reason,
                    'from_status' => $oldStatus,
                    'to_status' => 'cancelled',
                    'sla_ola' => $cancelSlaOlaAudit,
                ]);
                log_ticket_event($ticketId, (int) $cancelUser['id'], 'cancelled_by_requester', $oldStatus, 'cancelled', [
                    'reason' => $reason,
                    'mode' => 'direct_before_assignment',
                    'sla_ola' => $cancelSlaOlaAudit,
                ]);
                request_center_notify_ticket_parties($ticketId, 'ticket_cancelled', 'درخواست لغو شد', 'درخواست ' . ticket_number($ticketId) . ' پیش از ارجاع به کارشناس، به درخواست ثبت‌کننده لغو شد: ' . $reason, (int) $cancelUser['id'], true);
                record_asset_history((int) ($ticket['asset_id'] ?? 0), 'ticket_cancelled', 'لغو درخواست ' . ticket_number($ticketId), (int) $cancelUser['id'], $ticketId, $reason);
                db_commit_or_fail('ticket:cancelled_by_requester');
                flash('success', 'درخواست لغو شد؛ سابقه و پیام‌های آن برای پیگیری حفظ می‌شوند.');
            } else {
                $workflow = new RequestCenterWorkflowService(db());
                $requestRecorded = $workflow->requestCancellation($ticketId, (int) $cancelUser['id'], $oldStatus, $reason);
                if (!$requestRecorded) {
                    throw new RuntimeException('وضعیت درخواست یا درخواست لغو هم‌زمان تغییر کرد؛ صفحه را تازه کنید.');
                }
                (new RequestCenterWorkflowService(db()))->appendMessage($ticketId, (int) $cancelUser['id'], ($unitHeadCanRequestCancel ? 'درخواست لغو از سوی مدیر واحدِ زیرمجموعه ثبت شد: ' : 'درخواست لغو درخواست ثبت شد: ') . $reason);
                save_audit_required((int) $cancelUser['id'], 'ticket_cancellation_requested', $ticketId, ['reason' => $reason, 'status' => $oldStatus, 'actor' => $unitHeadCanRequestCancel ? 'unit_head' : 'requester']);
                log_ticket_event($ticketId, (int) $cancelUser['id'], 'cancellation_requested', $oldStatus, $oldStatus, ['reason' => $reason, 'actor' => $unitHeadCanRequestCancel ? 'unit_head' : 'requester']);
                request_center_notify_ticket_parties($ticketId, 'ticket_cancellation_requested', 'درخواست لغو درخواست ثبت شد', ($unitHeadCanRequestCancel ? 'مدیر واحدِ زیرمجموعه' : 'ثبت‌کننده') . ' درخواست لغو درخواست ' . ticket_number($ticketId) . ' را ثبت کرده است. تا تصمیم مسئول، گفت‌وگو ادامه دارد اما تغییر وضعیت و ارجاع متوقف است.', (int) $cancelUser['id'], true);
                db_commit_or_fail('ticket:cancel_request_submitted');
                flash('info', 'درخواست لغو ثبت شد؛ تا تصمیم مسئول، گفت‌وگو ادامه دارد اما تغییر وضعیت و ارجاع متوقف است.');
            }
            redirect(request_center_ticket_return_url($ticketId));
        }

        if ($action === 'decide_ticket_cancellation') {
            $decisionUser = require_login();
            $ticketId = (int) ($_POST['ticket_id'] ?? 0);
            $ticket = fetch_ticket($ticketId);
            $decisionHandlerLevel = $ticket ? ticket_handler_level($ticket, $decisionUser) : '';
            $supervisorCanDecideCancellation = $ticket
                && request_center_can_supervise_ticket($ticket, $decisionUser)
                && user_can($decisionUser, 'supervisor.decide');
            if (!$ticket || !can_view_ticket($ticket, $decisionUser)
                || (!in_array($decisionHandlerLevel, ['manager', 'assignee'], true) && !$supervisorCanDecideCancellation)
                || (int) ($ticket['cancel_requested_by'] ?? 0) === (int) $decisionUser['id']) {
                throw new RuntimeException('فقط مسئول رسیدگی یا مدیر مجاز همان حوزه و غیر از درخواست‌کننده می‌تواند درخواست لغو را بررسی کند.');
            }
            if (empty($ticket['cancel_requested_at'])) {
                throw new RuntimeException('درخواست لغوِ درانتظاری برای این درخواست وجود ندارد.');
            }
            if (!in_array((string) $ticket['status'], ticket_cancellation_decision_statuses(), true)) {
                throw new RuntimeException('درخواست لغوِ درانتظاری برای این درخواست وجود ندارد.');
            }
            $rawDecision = post_value('decision');
            if (!in_array($rawDecision, ['approve', 'reject'], true)) {
                throw new RuntimeException('تصمیم دربارهٔ درخواست لغو معتبر نیست؛ دوباره تلاش کنید.');
            }
            $decision = $rawDecision;
            $note = post_value('decision_note');
            if ($note === '') {
                throw new RuntimeException('برای تصمیم دربارهٔ درخواست لغو، دلیل تصمیم را بنویسید.');
            }
            if (in_array((string) $ticket['status'], ['closed', 'cancelled'], true) && $decision === 'approve') {
                throw new RuntimeException('درخواست قبلاً بسته/لغو شده است؛ برای پاک‌سازی درخواست قدیمی، «رد و ادامهٔ رسیدگی» را بزنید.');
            }
            if (mb_strlen($note, 'UTF-8') > 1000) {
                throw new RuntimeException('یادداشت تصمیم نباید بیشتر از ۱۰۰۰ نویسه باشد.');
            }
            $oldStatus = (string) $ticket['status'];
            $requestAt = (string) $ticket['cancel_requested_at'];
            $requestReason = (string) ($ticket['cancel_request_reason'] ?? '');
            db()->beginTransaction();
            if ($decision === 'approve') {
                [$cancelDueAt, $cancelPauseAt, $cancelPauseMinutes] = ticket_sla_transition($ticket, 'cancelled', (string) $ticket['priority']);
                $cancelOla = ticket_ola_transition($ticket, 'cancelled', (string) $ticket['priority']);
                $workflow = new RequestCenterWorkflowService(db());
                $approved = $workflow->transition($ticketId, $oldStatus, 'cancelled', [
                    'resolved_at' => null,
                    'cancel_requested_at' => null,
                    'cancel_requested_by' => null,
                    'cancel_request_reason' => null,
                    'due_at' => $cancelDueAt,
                    'sla_paused_at' => $cancelPauseAt,
                    'sla_pause_minutes' => $cancelPauseMinutes,
                    'ola_policy_id' => $cancelOla['policy_id'],
                    'ola_response_due_at' => $cancelOla['response_due_at'],
                    'ola_due_at' => $cancelOla['due_at'],
                    'ola_escalation_1_at' => $cancelOla['escalation_1_at'],
                    'ola_escalation_2_at' => $cancelOla['escalation_2_at'],
                ], 'cancellation_approved', [
                    'requester_id' => $ticket['requester_id'],
                    'assigned_to' => $ticket['assigned_to'] ?? null,
                    'cancel_requested_at' => $requestAt,
                    'priority' => $ticket['priority'],
                    'department_id' => $ticket['department_id'] ?? null,
                    'service_group' => $ticket['service_group'] ?? null,
                    'due_at' => $ticket['due_at'] ?? null,
                    'sla_minutes' => $ticket['sla_minutes'] ?? null,
                    'sla_paused_at' => $ticket['sla_paused_at'] ?? null,
                    'sla_pause_minutes' => $ticket['sla_pause_minutes'] ?? null,
                    'ola_policy_id' => $ticket['ola_policy_id'] ?? null,
                    'ola_response_due_at' => $ticket['ola_response_due_at'] ?? null,
                    'ola_due_at' => $ticket['ola_due_at'] ?? null,
                    'ola_escalation_1_at' => $ticket['ola_escalation_1_at'] ?? null,
                    'ola_escalation_2_at' => $ticket['ola_escalation_2_at'] ?? null,
                ]);
                if (!$approved) {
                    throw new RuntimeException('درخواست لغو یا وضعیت درخواست هم‌زمان تغییر کرد؛ صفحه را تازه کنید.');
                }
                $decisionBody = 'درخواست لغو درخواست تأیید شد: ' . $requestReason . ($note !== '' ? "\nیادداشت مسئول: " . $note : '');
                (new RequestCenterWorkflowService(db()))->appendMessage($ticketId, (int) $decisionUser['id'], $decisionBody);
                $cancelSlaOlaAudit = [
                    'due_at' => $cancelDueAt,
                    'sla_paused_at' => $cancelPauseAt,
                    'sla_pause_minutes' => $cancelPauseMinutes,
                    'ola_policy_id' => $cancelOla['policy_id'],
                    'ola_response_due_at' => $cancelOla['response_due_at'],
                    'ola_due_at' => $cancelOla['due_at'],
                    'ola_escalation_1_at' => $cancelOla['escalation_1_at'],
                    'ola_escalation_2_at' => $cancelOla['escalation_2_at'],
                ];
                save_audit_required((int) $decisionUser['id'], 'ticket_cancellation_approved', $ticketId, ['reason' => $requestReason, 'note' => $note, 'sla_ola' => $cancelSlaOlaAudit]);
                log_ticket_event($ticketId, (int) $decisionUser['id'], 'cancellation_approved', $oldStatus, 'cancelled', ['reason' => $requestReason, 'note' => $note, 'requested_at' => $requestAt, 'sla_ola' => $cancelSlaOlaAudit]);
                request_center_notify_ticket_parties($ticketId, 'ticket_cancelled', 'درخواست لغو تأیید شد', 'درخواست لغو درخواست ' . ticket_number($ticketId) . ' توسط مسئول رسیدگی تأیید شد.', (int) $decisionUser['id'], true);
                record_asset_history((int) ($ticket['asset_id'] ?? 0), 'ticket_cancelled', 'تأیید لغو درخواست ' . ticket_number($ticketId), (int) $decisionUser['id'], $ticketId, $requestReason . ($note !== '' ? "\n" . $note : ''));
                db_commit_or_fail('ticket:cancel_request_approved');
                flash('success', 'درخواست لغو تأیید شد؛ تاریخچهٔ درخواست حفظ شده است.');
            } else {
                $workflow = new RequestCenterWorkflowService(db());
                $requestRejected = $workflow->rejectCancellation($ticketId, $oldStatus, $requestAt, [
                    'requester_id' => $ticket['requester_id'],
                    'assigned_to' => $ticket['assigned_to'] ?? null,
                    'priority' => $ticket['priority'],
                    'department_id' => $ticket['department_id'] ?? null,
                    'service_group' => $ticket['service_group'] ?? null,
                ]);
                if (!$requestRejected) {
                    throw new RuntimeException('درخواست لغو هم‌زمان بررسی شده است؛ صفحه را تازه کنید.');
                }
                $isStaleClosed = in_array($oldStatus, ['closed', 'cancelled'], true);
                $rejectBody = $isStaleClosed
                    ? 'درخواست لغو قدیمی پاک‌سازی شد (درخواست قبلاً ' . request_center_status_label($oldStatus) . ' شده بود): ' . $note
                    : 'درخواست لغو رد شد و رسیدگی ادامه می‌یابد: ' . $note;
                (new RequestCenterWorkflowService(db()))->appendMessage($ticketId, (int) $decisionUser['id'], $rejectBody);
                save_audit_required((int) $decisionUser['id'], 'ticket_cancellation_rejected', $ticketId, ['reason' => $requestReason, 'note' => $note]);
                log_ticket_event($ticketId, (int) $decisionUser['id'], 'cancellation_rejected', $oldStatus, $oldStatus, ['reason' => $requestReason, 'note' => $note, 'requested_at' => $requestAt]);
                request_center_notify_ticket_parties($ticketId, 'ticket_cancellation_rejected', 'درخواست لغو رد شد', $isStaleClosed ? 'درخواست لغو قدیمی درخواست ' . ticket_number($ticketId) . ' پاک‌سازی شد: ' . $note : 'مسئول رسیدگی درخواست لغو درخواست ' . ticket_number($ticketId) . ' را رد کرد. رسیدگی ادامه می‌یابد: ' . $note, (int) $decisionUser['id'], true);
                db_commit_or_fail('ticket:cancel_request_rejected');
                flash('info', $isStaleClosed ? 'درخواست لغو قدیمی پاک‌سازی شد.' : 'درخواست لغو رد شد و درخواست برای ادامهٔ رسیدگی فعال ماند.');
            }
            redirect(request_center_ticket_return_url($ticketId));
        }

        if ($action === 'claim_ticket') {
            $claimUser = require_login();
            $ticketId = (int) ($_POST['ticket_id'] ?? 0);
            $ticket = fetch_ticket($ticketId);
            if (!$ticket || !can_view_ticket($ticket, $claimUser)) {
                throw new RuntimeException('درخواست پیدا نشد یا دسترسی ندارید.');
            }
            if (function_exists('ticket_sole_unit_head') && ticket_sole_unit_head($claimUser)) {
                // مدیر واحدِ صرف حق ندارد خودش را کارشناس کند؛ ارجاع فقط به کارشناس واجد شرایط است.
                throw new RuntimeException('مدیر واحد نمی‌تواند درخواست را به‌عنوان کارشناس برداشت کند؛ درخواست را به کارشناس ارجاع دهید.');
            }
            if (!ticket_assignee_is_eligible($ticket, $claimUser, 'ticket_notification_user_can')) {
                throw new RuntimeException('برداشتن درخواست فقط برای مسئول فعال و دارای دسترسی رسیدگی در همین حوزه و بخش سازمانی مجاز است.');
            }
            $claimTicketGroup = (string) ($ticket['service_group'] ?? '');
            if (($claimUser['role'] ?? '') === 'support_manager' && $claimTicketGroup !== 'support') {
                throw new RuntimeException('این درخواست به حوزه شما تعلق ندارد.');
            }
            if (in_array(($claimUser['role'] ?? ''), ['agent', 'manager'], true) && $claimTicketGroup !== user_service_group($claimUser)) {
                throw new RuntimeException('این درخواست به حوزه شما تعلق ندارد.');
            }
            if (!empty($ticket['cancel_requested_at'])) {
                throw new RuntimeException('لغو این درخواست در انتظار تصمیم مسئول است؛ ابتدا آن را تأیید یا رد کنید.');
            }
            if (!empty($ticket['assigned_to']) || !in_array($ticket['status'], ['new', 'manager_review'], true)) {
                throw new RuntimeException('این درخواست قبلاً به کارشناس ارجاع شده است.');
            }
            db()->beginTransaction();
            $workflow = new RequestCenterWorkflowService(db());
            $claimed = $workflow->transition($ticketId, (string) $ticket['status'], 'assigned', [
                'assigned_to' => (int) $claimUser['id'],
                'assigned_at' => RequestCenterSqlExpression::now(),
            ], 'standard', [
                'requester_id' => $ticket['requester_id'],
                'assigned_to' => null,
                'priority' => $ticket['priority'],
                'department_id' => $ticket['department_id'] ?? null,
                'service_group' => $ticket['service_group'] ?? null,
                'due_at' => $ticket['due_at'] ?? null,
                'sla_minutes' => $ticket['sla_minutes'] ?? null,
                'sla_paused_at' => $ticket['sla_paused_at'] ?? null,
                'sla_pause_minutes' => $ticket['sla_pause_minutes'] ?? null,
                'ola_policy_id' => $ticket['ola_policy_id'] ?? null,
                'ola_response_due_at' => $ticket['ola_response_due_at'] ?? null,
                'ola_due_at' => $ticket['ola_due_at'] ?? null,
                'ola_escalation_1_at' => $ticket['ola_escalation_1_at'] ?? null,
                'ola_escalation_2_at' => $ticket['ola_escalation_2_at'] ?? null,
                'cancel_requested_at' => null,
            ]);
            if (!$claimed) {
                throw new RuntimeException('این درخواست هم‌زمان توسط شخص دیگری برداشته شد.');
            }
            save_audit_required((int) $claimUser['id'], 'ticket_claimed', $ticketId);
            log_ticket_event($ticketId, (int) $claimUser['id'], 'claimed', (string) $ticket['status'], 'assigned', ['assigned_to' => (int) $claimUser['id']]);
            request_center_notify_ticket_parties($ticketId, 'ticket_updated', 'درخواست به کارشناس ارجاع شد', 'درخواست ' . ticket_number($ticketId) . ' توسط ' . ($claimUser['full_name'] ?? 'کارشناس') . ' برای رسیدگی برداشته شد.', (int) $claimUser['id'], true);
            db_commit_or_fail('ticket:claim_ticket');
            flash('success', 'درخواست به شما ارجاع شد.');
            redirect(request_center_ticket_return_url($ticketId));
        }

        if ($action === 'reopen_ticket') {
            $user = require_permission('ticket.reply');
            $ticketId = (int) ($_POST['ticket_id'] ?? 0);
            $ticket = fetch_ticket($ticketId);
            if (!$ticket || (int) $ticket['requester_id'] !== (int) $user['id']) {
                throw new RuntimeException('فقط ثبت‌کننده درخواست می‌تواند آن را بازگشایی کند.');
            }
            if ($ticket['status'] !== 'resolved') {
                throw new RuntimeException('فقط درخواست حل‌شده و هنوز بسته‌نشده قابل بازگشایی است.');
            }
            if (!empty($ticket['cancel_requested_at'])) {
                throw new RuntimeException('لغو این درخواست در انتظار تصمیم مسئول است؛ پس از تصمیم او دربارهٔ بازگشایی اقدام کنید.');
            }
            $reason = post_value('reopen_reason');
            if ($reason === '') {
                throw new RuntimeException('توضیح دهید چه چیزی هنوز برطرف نشده است.');
            }
            if (mb_strlen($reason, 'UTF-8') > 1000) {
                throw new RuntimeException('دلیل بازگشایی نباید بیشتر از ۱۰۰۰ نویسه باشد.');
            }
            $reopenStatus = !empty($ticket['assigned_to']) ? 'in_progress' : 'manager_review';
            $reopenDue = business_due_at(priority_sla_minutes((string) $ticket['priority']))->format('Y-m-d H:i:s');
            $reopenOla = ola_deadlines((int) ($ticket['department_id'] ?? 0), (string) $ticket['priority'], (new DateTimeImmutable('now', new DateTimeZone((string) cfg('app.timezone', 'Asia/Tehran'))))->format('Y-m-d H:i:s'));
            db()->beginTransaction();
            $workflow = new RequestCenterWorkflowService(db());
            $reopened = $workflow->transition($ticketId, 'resolved', $reopenStatus, [
                'resolved_at' => null,
                'due_at' => $reopenDue,
                'ola_policy_id' => $reopenOla['policy_id'],
                'ola_response_due_at' => $reopenOla['response_due_at'],
                'ola_due_at' => $reopenOla['due_at'],
                'ola_escalation_1_at' => $reopenOla['escalation_1_at'],
                'ola_escalation_2_at' => $reopenOla['escalation_2_at'],
                'sla_paused_at' => null,
                'sla_pause_minutes' => 0,
            ], 'requester_reopen', [
                'requester_id' => $ticket['requester_id'],
                'cancel_requested_at' => null,
                'assigned_to' => $ticket['assigned_to'] ?? null,
                'priority' => $ticket['priority'],
                'department_id' => $ticket['department_id'] ?? null,
                'service_group' => $ticket['service_group'] ?? null,
                'due_at' => $ticket['due_at'] ?? null,
                'sla_minutes' => $ticket['sla_minutes'] ?? null,
                'sla_paused_at' => $ticket['sla_paused_at'] ?? null,
                'sla_pause_minutes' => $ticket['sla_pause_minutes'] ?? null,
                'ola_policy_id' => $ticket['ola_policy_id'] ?? null,
                'ola_response_due_at' => $ticket['ola_response_due_at'] ?? null,
                'ola_due_at' => $ticket['ola_due_at'] ?? null,
                'ola_escalation_1_at' => $ticket['ola_escalation_1_at'] ?? null,
                'ola_escalation_2_at' => $ticket['ola_escalation_2_at'] ?? null,
            ]);
            if (!$reopened) {
                throw new RuntimeException('وضعیت درخواست هم‌زمان تغییر کرد. صفحه را تازه کنید.');
            }
            (new RequestCenterWorkflowService(db()))->appendMessage($ticketId, (int) $user['id'], 'مشکل حل نشده است (بازگشایی توسط کاربر): ' . $reason);
            $reopenSlaOlaAudit = [
                'due_at' => $reopenDue,
                'sla_paused_at' => null,
                'sla_pause_minutes' => 0,
                'ola_policy_id' => $reopenOla['policy_id'],
                'ola_response_due_at' => $reopenOla['response_due_at'],
                'ola_due_at' => $reopenOla['due_at'],
                'ola_escalation_1_at' => $reopenOla['escalation_1_at'],
                'ola_escalation_2_at' => $reopenOla['escalation_2_at'],
            ];
            save_audit_required((int) $user['id'], 'ticket_reopened_by_user', $ticketId, ['reason' => $reason, 'sla_ola' => $reopenSlaOlaAudit]);
            log_ticket_event($ticketId, (int) $user['id'], 'reopened_by_user', 'resolved', $reopenStatus, ['reason' => $reason, 'sla_ola' => $reopenSlaOlaAudit]);
            request_center_notify_ticket_staff($ticketId, 'ticket_reopened', 'کاربر اعلام کرد مشکل حل نشده است', 'درخواست ' . ticket_number($ticketId) . ' توسط ثبت‌کننده بازگشایی شد: ' . $reason, (int) $user['id'], true);
            db_commit_or_fail('ticket:reopen_ticket');
            flash('info', 'درخواست دوباره برای رسیدگی ارسال شد.');
            redirect(request_center_ticket_return_url($ticketId));
        }

        if ($action === 'reply') {
            if (!user_can($user, 'ticket.reply')) {
                throw new RuntimeException('دسترسی پاسخ به درخواست برای نقش شما مجاز نیست.');
            }
            $ticketId = (int) ($_POST['ticket_id'] ?? 0);
            $ticket = fetch_ticket($ticketId);
            if (!$ticket || !can_view_ticket($ticket, $user)) {
                throw new RuntimeException('درخواست پیدا نشد یا دسترسی ندارید.');
            }
            $isStaffUser = is_staff_role((string) $user['role']) || user_is_primary_admin($user);
            $asRequester = ticket_user_is_requester($ticket, $user);
            if ((int) $ticket['requester_id'] === (int) $user['id'] && $ticket['status'] === 'closed' && !ticket_rating_is_current($ticket)) {
                throw new RuntimeException('ثبت امتیاز رضایت برای این درخواست الزامی است.');
            }
            if (in_array((string) $ticket['status'], ['cancelled', 'rejected'], true)) {
                throw new RuntimeException('درخواست لغوشده قابل ادامهٔ مکالمه نیست؛ برای نیاز جدید، درخواست تازه ثبت کنید.');
            }
            if ($ticket['status'] === 'closed') {
                throw new RuntimeException('درخواست بسته‌شده قابل ویرایش نیست.');
            }
            if ($asRequester && $ticket['status'] === 'resolved') {
                throw new RuntimeException('این درخواست حل‌شده است. امتیاز خود را ثبت کنید، یا اگر مشکل برطرف نشده «مشکل حل نشده» را بزنید.');
            }
            $body = post_value('body');
            if ($body === '') {
                throw new RuntimeException('متن پاسخ را وارد کنید.');
            }
            if (!empty($_POST['is_internal']) && (!$isStaffUser || $asRequester || !ticket_can_see_internal($ticket, $user))) {
                throw new RuntimeException('یادداشت داخلی برای درخواست‌کننده مجاز نیست؛ پیام عمومی ارسال کنید.');
            }
            $internal = !empty($_POST['is_internal']) ? 1 : 0;
            $oldStatus = (string) $ticket['status'];
            $newStatus = $oldStatus;
            $cancelPendingReply = !empty($ticket['cancel_requested_at']);
            // بازگشت خودکار از انتظار با پاسخ کاربر؛ هنگام لغو در انتظار، فقط گفت‌وگو ثبت می‌شود.
            $implicitRequesterResume = false;
            if (!$internal) {
                if ($asRequester) {
                    // پاسخ کاربر فقط وقتی وضعیت را عوض می‌کند که درخواست منتظر او بوده است.
                    if (ticket_is_waiting_status($oldStatus)) {
                        if ($cancelPendingReply) {
                            $newStatus = $oldStatus;
                        } else {
                            $newStatus = !empty($ticket['assigned_to']) ? 'in_progress' : 'manager_review';
                            $implicitRequesterResume = true;
                        }
                    }
                } else {
                    if (ticket_reply_starts_work($ticket, $user)) {
                        $newStatus = 'in_progress';
                    }
                    $afterStatus = valid_choice(post_value('after_status'), ['', 'waiting_user', 'resolved'], '');
                    if ($afterStatus !== '') {
                        if ($cancelPendingReply) {
                            throw new RuntimeException('لغو این درخواست در انتظار تصمیم مسئول است؛ ابتدا آن را تأیید یا رد کنید.');
                        }
                        if (!user_can($user, 'ticket.edit') || !in_array(ticket_handler_level($ticket, $user), ['manager', 'assignee'], true)) {
                            throw new RuntimeException('فقط کارشناس مسئول یا مدیر واحد می‌تواند وضعیت درخواست را تغییر دهد.');
                        }
                        if (empty($ticket['assigned_to'])) {
                            throw new RuntimeException('برای تغییر وضعیت، ابتدا درخواست باید به کارشناس ارجاع شود.');
                        }
                        if (!in_array($afterStatus, ticket_allowed_transitions($oldStatus), true)) {
                            throw new RuntimeException('تغییر وضعیت از «' . request_center_status_label($oldStatus) . '» به «' . request_center_status_label($afterStatus) . '» مجاز نیست.');
                        }
                        $newStatus = $afterStatus;
                    } elseif ($cancelPendingReply && $newStatus !== $oldStatus) {
                        // هنگام درخواست لغو، پاسخ کارشناس وضعیت خودکار را هم عوض نمی‌کند؛ فقط گفت‌وگو ثبت می‌شود.
                        $newStatus = $oldStatus;
                    }
                }
            }
            $setFirstResponse = $isStaffUser && !$asRequester && in_array(ticket_handler_level($ticket, $user), ['manager', 'assignee'], true) && !$internal;
            $setResolvedAt = $newStatus === 'resolved' && $oldStatus !== 'resolved';
            [$replyDueAt, $replyPauseAt, $replyPauseMinutes] = ticket_sla_transition($ticket, $newStatus, (string) $ticket['priority']);
            $replyOla = ticket_ola_transition($ticket, $newStatus, (string) $ticket['priority']);
            db()->beginTransaction();
            $replyLock = db()->prepare('SELECT status, cancel_requested_at, assigned_to, priority, first_response_at FROM tickets WHERE id = ? FOR UPDATE');
            $replyLock->execute([$ticketId]);
            $lockedReply = $replyLock->fetch();
            if (!$lockedReply || (string) $lockedReply['status'] !== $oldStatus
                || (int) ($lockedReply['assigned_to'] ?? 0) !== (int) ($ticket['assigned_to'] ?? 0)
                || (string) $lockedReply['priority'] !== (string) $ticket['priority']
                || (string) ($lockedReply['first_response_at'] ?? '') !== (string) ($ticket['first_response_at'] ?? '')) {
                throw new RuntimeException('وضعیت درخواست هم‌زمان تغییر کرد؛ پیام شما ذخیره نشد. صفحه را تازه کنید.');
            }
            if (!empty($lockedReply['cancel_requested_at']) && $newStatus !== $oldStatus) {
                if ($implicitRequesterResume) {
                    // مسابقهٔ ثبت درخواست لغو با پاسخ کاربر: پیام ثبت می‌شود، وضعیت دست‌نخورده می‌ماند.
                    $newStatus = $oldStatus;
                    [$replyDueAt, $replyPauseAt, $replyPauseMinutes] = ticket_sla_transition($ticket, $newStatus, (string) $ticket['priority']);
                    $replyOla = ticket_ola_transition($ticket, $newStatus, (string) $ticket['priority']);
                } else {
                    throw new RuntimeException('درخواست لغو هم‌زمان ثبت شد؛ تغییر وضعیت متوقف است. بدون تغییر وضعیت دوباره ارسال کنید.');
                }
            }
            $workflow = new RequestCenterWorkflowService(db());
            $messageId = $workflow->appendMessage($ticketId, (int) $user['id'], $body, (bool) $internal);
            store_attachment($messageId, $_FILES['attachment'] ?? []);
            $replyUpdates = [
                'due_at' => $replyDueAt,
                'sla_paused_at' => $replyPauseAt,
                'sla_pause_minutes' => $replyPauseMinutes,
                'ola_policy_id' => $replyOla['policy_id'],
                'ola_response_due_at' => $replyOla['response_due_at'],
                'ola_due_at' => $replyOla['due_at'],
                'ola_escalation_1_at' => $replyOla['escalation_1_at'],
                'ola_escalation_2_at' => $replyOla['escalation_2_at'],
            ];
            if ($setFirstResponse) {
                $replyUpdates['first_response_at'] = RequestCenterSqlExpression::coalesceNow();
            }
            if ($setResolvedAt) {
                $replyUpdates['resolved_at'] = RequestCenterSqlExpression::now();
            }
            $replyTransitionKind = !empty($lockedReply['cancel_requested_at']) && $newStatus === $oldStatus
                ? 'same_state'
                : 'standard';
            $workflow = new RequestCenterWorkflowService(db());
            $replySaved = $workflow->transition($ticketId, $oldStatus, $newStatus, $replyUpdates, $replyTransitionKind, [
                'requester_id' => $ticket['requester_id'],
                'assigned_to' => $ticket['assigned_to'] ?? null,
                'first_response_at' => $ticket['first_response_at'] ?? null,
                'priority' => $ticket['priority'],
                'department_id' => $ticket['department_id'] ?? null,
                'service_group' => $ticket['service_group'] ?? null,
                'due_at' => $ticket['due_at'] ?? null,
                'sla_minutes' => $ticket['sla_minutes'] ?? null,
                'sla_paused_at' => $ticket['sla_paused_at'] ?? null,
                'sla_pause_minutes' => $ticket['sla_pause_minutes'] ?? null,
                'ola_policy_id' => $ticket['ola_policy_id'] ?? null,
                'ola_response_due_at' => $ticket['ola_response_due_at'] ?? null,
                'ola_due_at' => $ticket['ola_due_at'] ?? null,
                'ola_escalation_1_at' => $ticket['ola_escalation_1_at'] ?? null,
                'ola_escalation_2_at' => $ticket['ola_escalation_2_at'] ?? null,
                'cancel_requested_at' => $lockedReply['cancel_requested_at'] ?? null,
            ]);
            if (!$replySaved) {
                throw new RuntimeException('وضعیت درخواست هم‌زمان تغییر کرد؛ پیام شما ذخیره نشد. صفحه را تازه کنید.');
            }
            $slaOlaAudit = [
                'due_at' => $replyDueAt,
                'sla_paused_at' => $replyPauseAt,
                'sla_pause_minutes' => $replyPauseMinutes,
                'ola_policy_id' => $replyOla['policy_id'],
                'ola_response_due_at' => $replyOla['response_due_at'],
                'ola_due_at' => $replyOla['due_at'],
                'ola_escalation_1_at' => $replyOla['escalation_1_at'],
                'ola_escalation_2_at' => $replyOla['escalation_2_at'],
            ];
            save_audit_required((int) $user['id'], 'ticket_replied', $ticketId, [
                'from_status' => $oldStatus,
                'to_status' => $newStatus,
                'message_id' => $messageId,
                'is_internal' => (bool) $internal,
                'first_response_set' => $setFirstResponse,
                'sla_ola' => $slaOlaAudit,
            ]);
            if ($newStatus !== $oldStatus) {
                log_ticket_event($ticketId, (int) $user['id'], 'status_changed', $oldStatus, $newStatus, $slaOlaAudit);
            }
            log_ticket_event($ticketId, (int) $user['id'], $internal ? 'internal_note' : 'reply', $oldStatus, $newStatus, [
                'message_id' => $messageId,
                'is_internal' => (bool) $internal,
                'sla_ola' => $slaOlaAudit,
            ]);
            if ($newStatus === 'resolved' && $oldStatus !== 'resolved') {
                request_center_notify_ticket_resolved($ticketId, (int) $user['id'], true);
                record_asset_history((int) ($ticket['asset_id'] ?? 0), 'ticket_resolved', 'حل مشکل درخواست ' . ticket_number($ticketId), (int) $user['id'], $ticketId, 'وضعیت به حل‌شده تغییر کرد.');
            } elseif ($internal) {
                request_center_notify_ticket_staff($ticketId, 'internal_note', 'یادداشت داخلی جدید', 'در درخواست ' . ticket_number($ticketId) . ' یادداشت داخلی ثبت شد.', (int) $user['id'], true);
            } elseif (!$asRequester && $isStaffUser) {
                request_center_notify_user((int) $ticket['requester_id'], 'ticket_reply', 'پاسخ جدید به درخواست', 'برای درخواست ' . ticket_number($ticketId) . ' پاسخ جدید ثبت شد.', (int) $ticketId, true);
            } else {
                request_center_notify_ticket_staff($ticketId, 'ticket_reply', 'پاسخ جدید کاربر', 'کاربر در درخواست ' . ticket_number($ticketId) . ' پاسخ جدید ثبت کرد.', (int) $user['id'], true);
            }
            if (!$internal) {
                record_asset_history(
                    (int) ($ticket['asset_id'] ?? 0),
                    'ticket_reply',
                    'پاسخ جدید در درخواست ' . ticket_number($ticketId),
                    (int) $user['id'],
                    $ticketId,
                    $body
                );
            }
            db_commit_or_fail('ticket:reply');
            flash('success', 'پاسخ شما ثبت شد.');
            redirect(request_center_ticket_return_url($ticketId));
        }

        if ($action === 'unit_head_ticket_update') {
            // «مدیر واحدِ صرف» (رئیس چارت، بدون نشانۀ کارشناسی): اصلاح عنوان/توضیح/اولویت
            // روی درخواستِ بازِ زیرمجموعه‌اش + «ارجاع، فقط تا پیش از تخصیص». هیچ اختیار کارشناسی‌ای
            // در این مسیر ارائه نمی‌شود؛ تصمیم نهایی لغو و بستن هم‌چنان با مسئول رسیدگی/سوپروایزر است.
            $headUser = require_login();
            if (!function_exists('ticket_sole_unit_head') || !ticket_sole_unit_head($headUser)) {
                throw new RuntimeException('این عملیات فقط برای مدیر واحدِ دارای زیرمجموعه در چارت مجاز است.');
            }
            $ticketId = (int) ($_POST['ticket_id'] ?? 0);
            $ticket = fetch_ticket($ticketId);
            if (!$ticket || !ticket_user_can_view($ticket, $headUser)) {
                throw new RuntimeException('درخواست پیدا نشد یا به واحد شما تعلق ندارد.');
            }
            $handlerLevel = ticket_handler_level($ticket, $headUser);
            if ($handlerLevel !== 'assigner') {
                throw new RuntimeException('این درخواست در حوزهٔ اختیار شما نیست؛ فقط درخواست‌های باز ثبت‌شده توسط زیرمجموعهٔ واحدتان قابل ویرایش هستند.');
            }
            $status = (string) $ticket['status'];
            if (in_array($status, ['closed', 'cancelled', 'rejected'], true)) {
                throw new RuntimeException('درخواستِ بسته/لغو/ردشده از این مسیر قابل ویرایش نیست.');
            }
            if (!empty($ticket['cancel_requested_at'])) {
                throw new RuntimeException('لغو این درخواست در انتظار تصمیم مسئول است؛ ابتدا تصمیم انجام شود.');
            }
            $subject = trim((string) ($_POST['subject'] ?? ''));
            $subjectLength = function_exists('mb_strlen') ? mb_strlen($subject, 'UTF-8') : strlen($subject);
            if ($subject === '' || $subjectLength > 180) {
                throw new RuntimeException('عنوان درخواست الزامی است و حداکثر ۱۸۰ نویسه می‌تواند باشد.');
            }
            $description = trim((string) ($_POST['description'] ?? ''));
            $descriptionLength = function_exists('mb_strlen') ? mb_strlen($description, 'UTF-8') : strlen($description);
            if ($description === '' || $descriptionLength > 20000) {
                throw new RuntimeException('توضیحات درخواست الزامی است و حداکثر ۲۰۰۰۰ نویسه می‌تواند باشد.');
            }
            $priority = valid_choice(post_value('priority'), ['normal', 'urgent', 'critical'], (string) $ticket['priority']);
            $subjectChanged = $subject !== (string) $ticket['subject'];
            $descriptionChanged = $description !== (string) $ticket['description'];
            $priorityChanged = $priority !== (string) $ticket['priority'];
            // ارجاع فقط برای درخواست تخصیص‌نشده و در وضعیت نو/در انتظار ارجاع.
            $assignee = (int) ($ticket['assigned_to'] ?? 0) ?: null;
            $postedAssignee = (int) ($_POST['assigned_to'] ?? 0) ?: null;
            $assignNow = false;
            if ($postedAssignee !== null) {
                if (!empty($ticket['assigned_to'])) {
                    if ($postedAssignee !== (int) $ticket['assigned_to']) {
                        throw new RuntimeException('این درخواست قبلاً ارجاع شده است؛ تغییر مسئول فقط با تأیید سوپروایزر امکان‌پذیر است.');
                    }
                } elseif (in_array($status, ['new', 'manager_review'], true)) {
                    $assignNow = true;
                    $assignee = $postedAssignee;
                } else {
                    throw new RuntimeException('ارجاع فقط در وضعیت «نو» یا «در انتظار ارجاع» ممکن است.');
                }
            }
            $editNote = post_value('edit_note');
            $editNoteLength = function_exists('mb_strlen') ? mb_strlen($editNote, 'UTF-8') : strlen($editNote);
            if (($priorityChanged || $assignNow) && $editNote === '') {
                throw new RuntimeException('برای تغییر اولویت یا ارجاع، ثبت دلیل قابل مشاهده برای درخواست‌کننده الزامی است.');
            }
            if ($editNoteLength > 1000) {
                throw new RuntimeException('دلیل ویرایش نباید بیشتر از ۱۰۰۰ نویسه باشد.');
            }
            $assigneeRow = null;
            if ($assignNow && $assignee) {
                $assigneeQuery = db()->prepare('SELECT u.id, u.full_name, u.department_id, u.role, u.is_active, u.is_it_agent, u.is_primary_admin, hu.code AS handling_unit_code FROM users u LEFT JOIN handling_units hu ON hu.id = u.handling_unit_id WHERE u.id = ? AND u.is_active = 1 LIMIT 1');
                $assigneeQuery->execute(array($assignee));
                $assigneeRow = $assigneeQuery->fetch();
                $ticketGroupForAssign = (string) ($ticket['service_group'] ?? 'it');
                $assigneeRole = (string) ($assigneeRow['role'] ?? '');
                $assigneeHu = (string) ($assigneeRow['handling_unit_code'] ?? '');
                $assigneeDepartmentOk = $assigneeRole !== 'manager'
                    || ((int) ($ticket['department_id'] ?? 0) > 0
                        && (int) ($assigneeRow['department_id'] ?? 0) === (int) ($ticket['department_id'] ?? 0));
                // قانون: حوزه را فهرست کارشناسان تعیین می‌کند، نه نقش ادمین اصلی.
                $assigneeGroupOk = $assigneeRow && ticket_assignee_group_ok($ticket, $assigneeRow);
                if (!$assigneeRow || !ticket_assignee_is_eligible($ticket, $assigneeRow, 'ticket_notification_user_can') || !$assigneeGroupOk || !$assigneeDepartmentOk) {
                    throw new RuntimeException('کارشناس انتخاب‌شده به این درخواست تعلق ندارد.');
                }
            }
            $newStatus = $assignNow ? 'assigned' : $status;
            $slaMinutes = priority_sla_minutes($priority);
            [$newDueAt, $newPauseAt, $newPauseMinutes] = ticket_sla_transition($ticket, $newStatus, $priority);
            $ola = ticket_ola_transition($ticket, $newStatus, $priority);
            db()->beginTransaction();
            $workflowUpdates = [
                'priority' => $priority,
                'subject' => $subject,
                'description' => $description,
                'sla_minutes' => $slaMinutes,
                'due_at' => $newDueAt,
                'ola_policy_id' => $ola['policy_id'],
                'ola_response_due_at' => $ola['response_due_at'],
                'ola_due_at' => $ola['due_at'],
                'ola_escalation_1_at' => $ola['escalation_1_at'],
                'ola_escalation_2_at' => $ola['escalation_2_at'],
                'sla_paused_at' => $newPauseAt,
                'sla_pause_minutes' => $newPauseMinutes,
            ];
            if ($assignNow) {
                $workflowUpdates['assigned_to'] = $assignee;
                $workflowUpdates['assigned_at'] = RequestCenterSqlExpression::now();
            }
            $workflow = new RequestCenterWorkflowService(db());
            $workflowKind = $newStatus === $status ? 'same_state' : 'standard';
            $updated = $workflow->transition($ticketId, $status, $newStatus, $workflowUpdates, $workflowKind, [
                'requester_id' => $ticket['requester_id'],
                'assigned_to' => $ticket['assigned_to'] ?? null,
                'first_response_at' => $ticket['first_response_at'] ?? null,
                'priority' => $ticket['priority'],
                'department_id' => $ticket['department_id'] ?? null,
                'service_group' => $ticket['service_group'] ?? null,
                'due_at' => $ticket['due_at'] ?? null,
                'sla_minutes' => $ticket['sla_minutes'] ?? null,
                'sla_paused_at' => $ticket['sla_paused_at'] ?? null,
                'sla_pause_minutes' => $ticket['sla_pause_minutes'] ?? null,
                'ola_policy_id' => $ticket['ola_policy_id'] ?? null,
                'ola_response_due_at' => $ticket['ola_response_due_at'] ?? null,
                'ola_due_at' => $ticket['ola_due_at'] ?? null,
                'ola_escalation_1_at' => $ticket['ola_escalation_1_at'] ?? null,
                'ola_escalation_2_at' => $ticket['ola_escalation_2_at'] ?? null,
                'cancel_requested_at' => null,
            ]);
            if (!$updated) {
                throw new RuntimeException('وضعیت درخواست هم‌زمان تغییر کرد؛ صفحه را تازه کنید.');
            }
            save_audit_required((int) $headUser['id'], 'unit_head_ticket_updated', $ticketId, [
                'subject_changed' => $subjectChanged,
                'description_changed' => $descriptionChanged,
                'from_priority' => (string) $ticket['priority'],
                'to_priority' => $priority,
                'assigned_to' => $assignNow ? $assignee : null,
                'assign_now' => $assignNow,
                'note' => $editNote,
            ]);
            if ($editNote !== '') {
                (new RequestCenterWorkflowService(db()))->appendMessage($ticketId, (int) $headUser['id'], $editNote);
                log_ticket_event($ticketId, (int) $headUser['id'], 'reply');
            }
            log_ticket_event($ticketId, (int) $headUser['id'], 'edited', $status, $newStatus, [
                'subject_changed' => $subjectChanged,
                'description_changed' => $descriptionChanged,
                'priority_changed' => $priorityChanged,
                'assigned_to' => $assignNow ? $assignee : null,
            ]);
            if ($assignNow) {
                log_ticket_event($ticketId, (int) $headUser['id'], 'assignment_changed', $status, $newStatus, [
                    'assignment_source' => 'unit_head',
                    'to_assigned_to' => $assignee,
                    'to_assignee_name' => (string) ($assigneeRow['full_name'] ?? ''),
                    'reason' => $editNote,
                ]);
                request_center_notify_ticket_parties(
                    $ticketId,
                    'ticket_updated',
                    'درخواست به کارشناس ارجاع شد',
                    'درخواست ' . ticket_number($ticketId) . ' توسط مدیر واحد به «' . (string) ($assigneeRow['full_name'] ?? 'کارشناس') . '» ارجاع شد.',
                    (int) $headUser['id'],
                    true
                );
            } elseif ($priorityChanged) {
                request_center_notify_ticket_parties(
                    $ticketId,
                    'ticket_updated',
                    'اولویت درخواست تغییر کرد',
                    'درخواست ' . ticket_number($ticketId) . ': اولویت به «' . priority_label($priority) . '» تغییر کرد.',
                    (int) $headUser['id'],
                    true
                );
            }
            db_commit_or_fail('ticket:unit_head_ticket_update');
            flash('success', 'ویرایش/ارجاع درخواست ثبت شد.');
            redirect(request_center_ticket_return_url($ticketId));
        }

        if ($action === 'update_ticket') {
            $staffUser = require_login();
            if (!user_can($staffUser, 'ticket.edit')) {
                throw new RuntimeException('دسترسی ویرایش درخواست برای نقش شما مجاز نیست.');
            }
            $ticketId = (int) ($_POST['ticket_id'] ?? 0);
            $ticket = fetch_ticket($ticketId);
            if (!$ticket || !can_view_ticket($ticket, $staffUser)) {
                throw new RuntimeException('درخواست پیدا نشد یا به واحد شما تعلق ندارد.');
            }
            $handlerLevel = ticket_handler_level($ticket, $staffUser);
            if ($handlerLevel === 'assigner') {
                // مدیر واحدِ صرف مسیر اختصاصی «ویرایش و ارجاع» دارد؛ مسیر مدیریتیِ عمومی برایش بسته است.
                throw new RuntimeException('اصلاح/ارجاع این درخواست از کارت «ویرایش و ارجاع» قابل انجام است.');
            }
            if ($handlerLevel === '') {
                throw new RuntimeException('فقط مدیر واحد یا کارشناس مسئول همین درخواست می‌تواند آن را تغییر دهد.');
            }
            if (in_array((string) $ticket['status'], ['closed', 'cancelled', 'rejected'], true)) {
                throw new RuntimeException('درخواست بسته‌شده یا لغوشده از مسیر عادی قابل تغییر نیست.');
            }
            if (!empty($ticket['cancel_requested_at'])) {
                throw new RuntimeException('لغو این درخواست در انتظار تصمیم مسئول است؛ ابتدا آن را تأیید یا رد کنید.');
            }
            $oldStatus = (string) $ticket['status'];
            $status = valid_choice(post_value('status'), ['new','manager_review','assigned','in_progress','waiting_user','pending','resolved','closed'], $oldStatus);
            if ($status === 'closed') {
                throw new RuntimeException('بستن نهایی فقط از طریق تأیید سوپروایزر انجام می‌شود.');
            }
            $canAssign = $handlerLevel === 'manager';
            // کارشناس مسئول فقط وضعیت کار خودش را عوض می‌کند؛ ارجاع و اولویت با مدیر واحد است.
            $priority = $canAssign ? valid_choice(post_value('priority'), ['normal','urgent','critical'], (string) $ticket['priority']) : (string) $ticket['priority'];
            $assignee = $canAssign ? ((int) ($_POST['assigned_to'] ?? 0) ?: null) : ((int) ($ticket['assigned_to'] ?? 0) ?: null);
            if (!$canAssign && !in_array($status, ['in_progress', 'waiting_user', 'resolved', $oldStatus], true)) {
                throw new RuntimeException('این وضعیت فقط توسط مدیر واحد قابل تنظیم است.');
            }
            $assigneeChanged = (int) $assignee !== (int) ($ticket['assigned_to'] ?? 0);
            $priorityChanged = (string) $ticket['priority'] !== $priority;
            if ($oldStatus === 'resolved' && $status === 'resolved' && $assigneeChanged) {
                throw new RuntimeException('برای تغییر مسئول درخواست حل‌شده، ابتدا وضعیت را برای ادامهٔ رسیدگی تغییر دهید.');
            }
            $ticketGroupForAssign = (string) ($ticket['service_group'] ?? 'it');
            $assigneeRow = null;
            if ($assignee) {
                 $assigneeQuery = db()->prepare('SELECT u.id, u.full_name, u.department_id, u.role, u.is_active, u.is_it_agent, u.is_primary_admin, hu.code AS handling_unit_code FROM users u LEFT JOIN handling_units hu ON hu.id = u.handling_unit_id WHERE u.id = ? AND u.is_active = 1 LIMIT 1');
                 $assigneeQuery->execute([$assignee]);
                 $assigneeRow = $assigneeQuery->fetch();
                 $assigneeRole = (string) ($assigneeRow['role'] ?? '');
                 $assigneeHu = (string) ($assigneeRow['handling_unit_code'] ?? '');
                 // قانون: حوزه را فهرست کارشناسان تعیین می‌کند، نه نقش ادمین اصلی.
                 $assigneeGroupOk = $assigneeRow && ticket_assignee_group_ok($ticket, $assigneeRow);
                 $assigneeDepartmentOk = $assigneeRole !== 'manager'
                     || ((int) ($ticket['department_id'] ?? 0) > 0
                         && (int) ($assigneeRow['department_id'] ?? 0) === (int) $ticket['department_id']);
                 $staffGroupOk = true;
                 $staffDept = (int) ($staffUser['department_id'] ?? 0);
                 $deptOk = true;
                 if (($staffUser['role'] ?? '') === 'support_manager' && $ticketGroupForAssign !== 'support') {
                     $staffGroupOk = false;
                 } elseif (in_array(($staffUser['role'] ?? ''), ['agent', 'manager'], true) && user_service_group($staffUser) !== $ticketGroupForAssign) {
                     $staffGroupOk = false;
                 }
                 if (($staffUser['role'] ?? '') === 'manager' && user_service_group($staffUser) === 'support' && $staffDept > 0) {
                     $deptOk = (int) ($assigneeRow['department_id'] ?? 0) === $staffDept
                         && (int) ($ticket['department_id'] ?? 0) === $staffDept;
                 }
                 if (!$assigneeRow || !ticket_assignee_is_eligible($ticket, $assigneeRow, 'ticket_notification_user_can') || !$assigneeGroupOk || !$assigneeDepartmentOk || !$staffGroupOk || !$deptOk) {
                    throw new RuntimeException('کارشناس انتخاب‌شده به این واحد تعلق ندارد.');
                }
            }
            if ($assignee && in_array($status, ['new', 'manager_review'], true)) {
                $status = 'assigned';
            }
            if (!$assignee) {
                if (in_array($status, ['assigned', 'in_progress', 'waiting_user', 'pending'], true)) {
                    $status = 'manager_review';
                } elseif ($status === 'resolved') {
                    throw new RuntimeException('برای «حل‌شده» درخواست باید کارشناس مسئول داشته باشد.');
                }
            }
            if ($status !== $oldStatus && !in_array($status, ticket_allowed_transitions($oldStatus), true)) {
                throw new RuntimeException('تغییر وضعیت از «' . request_center_status_label($oldStatus) . '» به «' . request_center_status_label($status) . '» مجاز نیست.');
            }
            $updateNote = post_value('update_note');
            if ($status !== $oldStatus && in_array($status, ['waiting_user', 'resolved'], true) && $updateNote === '') {
                throw new RuntimeException($status === 'waiting_user'
                    ? 'برای «در انتظار پاسخ کاربر»، سؤال یا اطلاعات لازم را در پیام بنویسید تا کاربر بداند چه چیزی ارسال کند.'
                    : 'برای «حل‌شده»، شرح راه‌حل یا نتیجهٔ کار را در پیام بنویسید.');
            }
            if ($status !== $oldStatus && $updateNote === '') {
                throw new RuntimeException('برای هر تغییر وضعیت، ثبت توضیح اقدام قابل مشاهده برای درخواست‌کننده الزامی است.');
            }
            if (($assigneeChanged || $priorityChanged) && $updateNote === '') {
                throw new RuntimeException('برای تغییر مسئول یا اولویت، ثبت دلیل قابل مشاهده برای درخواست‌کننده الزامی است.');
            }
            if (mb_strlen($updateNote, 'UTF-8') > 5000) {
                throw new RuntimeException('پیام مدیریت درخواست نباید بیشتر از ۵۰۰۰ نویسه باشد.');
            }
            $slaMinutes = priority_sla_minutes($priority);
            [$newDueAt, $newPauseAt, $newPauseMinutes] = ticket_sla_transition($ticket, $status, $priority);
            $ola = ticket_ola_transition($ticket, $status, $priority);
            $workflowUpdates = [
                'priority' => $priority,
                'assigned_to' => $assignee,
                'assigned_at' => $assignee
                    ? ($assigneeChanged ? RequestCenterSqlExpression::now() : RequestCenterSqlExpression::coalesceNow())
                    : null,
                'resolved_at' => $status === 'resolved'
                    ? RequestCenterSqlExpression::coalesceNow()
                    : null,
                'sla_minutes' => $slaMinutes,
                'due_at' => $newDueAt,
                'ola_policy_id' => $ola['policy_id'],
                'ola_response_due_at' => $ola['response_due_at'],
                'ola_due_at' => $ola['due_at'],
                'ola_escalation_1_at' => $ola['escalation_1_at'],
                'ola_escalation_2_at' => $ola['escalation_2_at'],
                'sla_paused_at' => $newPauseAt,
                'sla_pause_minutes' => $newPauseMinutes,
            ];
            $firstResponseRecorded = $updateNote !== '' && empty($ticket['first_response_at']);
            if ($firstResponseRecorded) {
                $workflowUpdates['first_response_at'] = RequestCenterSqlExpression::coalesceNow();
            }
            db()->beginTransaction();
            $workflow = new RequestCenterWorkflowService(db());
            $workflowKind = $status === $oldStatus ? 'same_state' : 'standard';
            $updated = $workflow->transition($ticketId, $oldStatus, $status, $workflowUpdates, $workflowKind, [
                'requester_id' => $ticket['requester_id'],
                'assigned_to' => $ticket['assigned_to'] ?? null,
                'first_response_at' => $ticket['first_response_at'] ?? null,
                'priority' => $ticket['priority'],
                'department_id' => $ticket['department_id'] ?? null,
                'service_group' => $ticket['service_group'] ?? null,
                'due_at' => $ticket['due_at'] ?? null,
                'sla_minutes' => $ticket['sla_minutes'] ?? null,
                'sla_paused_at' => $ticket['sla_paused_at'] ?? null,
                'sla_pause_minutes' => $ticket['sla_pause_minutes'] ?? null,
                'ola_policy_id' => $ticket['ola_policy_id'] ?? null,
                'ola_response_due_at' => $ticket['ola_response_due_at'] ?? null,
                'ola_due_at' => $ticket['ola_due_at'] ?? null,
                'ola_escalation_1_at' => $ticket['ola_escalation_1_at'] ?? null,
                'ola_escalation_2_at' => $ticket['ola_escalation_2_at'] ?? null,
                'cancel_requested_at' => null,
            ]);
            if (!$updated) {
                throw new RuntimeException('وضعیت درخواست هم‌زمان تغییر کرد؛ صفحه را تازه کنید.');
            }
            $slaOlaAudit = [
                'due_at' => $newDueAt,
                'sla_paused_at' => $newPauseAt,
                'sla_pause_minutes' => $newPauseMinutes,
                'ola_policy_id' => $ola['policy_id'],
                'ola_response_due_at' => $ola['response_due_at'],
                'ola_due_at' => $ola['due_at'],
                'ola_escalation_1_at' => $ola['escalation_1_at'],
                'ola_escalation_2_at' => $ola['escalation_2_at'],
            ];
            save_audit_required((int) $staffUser['id'], 'ticket_updated', $ticketId, [
                'from_status' => $oldStatus,
                'to_status' => $status,
                'from_priority' => (string) $ticket['priority'],
                'to_priority' => $priority,
                'assigned_to' => $assignee,
                'from_assigned_to' => $assigneeChanged ? ($ticket['assigned_to'] ?? null) : null,
                'to_assigned_to' => $assigneeChanged ? $assignee : null,
                'from_assignee_name' => $assigneeChanged ? (string) ($ticket['assignee_name'] ?? '') : '',
                'to_assignee_name' => $assigneeChanged ? (string) ($assigneeRow['full_name'] ?? '') : '',
                'assignment_source' => $assigneeChanged ? 'manager' : null,
                'reason' => ($status !== $oldStatus || $assigneeChanged || $priorityChanged) ? $updateNote : '',
                'first_response_recorded' => $firstResponseRecorded,
                'sla_ola' => $slaOlaAudit,
            ]);
            if ($updateNote !== '') {
                (new RequestCenterWorkflowService(db()))->appendMessage($ticketId, (int) $staffUser['id'], $updateNote);
                log_ticket_event($ticketId, (int) $staffUser['id'], 'reply');
                record_asset_history((int) ($ticket['asset_id'] ?? 0), 'ticket_reply', 'پیام مدیریت در درخواست ' . ticket_number($ticketId), (int) $staffUser['id'], $ticketId, $updateNote);
            }
            if ($assigneeChanged) {
                log_ticket_event($ticketId, (int) $staffUser['id'], 'assignment_changed', $oldStatus, $status, [
                    'assignment_source' => 'manager',
                    'from_assigned_to' => $ticket['assigned_to'] ?? null,
                    'to_assigned_to' => $assignee,
                    'from_assignee_name' => (string) ($ticket['assignee_name'] ?? ''),
                    'to_assignee_name' => (string) ($assigneeRow['full_name'] ?? ''),
                    'reason' => $updateNote,
                    'first_response_recorded' => $firstResponseRecorded,
                    'sla_ola' => $slaOlaAudit,
                ]);
            } elseif ($status !== $oldStatus) {
                log_ticket_event($ticketId, (int) $staffUser['id'], 'status_changed', $oldStatus, $status, ['reason' => $updateNote, 'first_response_recorded' => $firstResponseRecorded, 'sla_ola' => $slaOlaAudit]);
            }
            if ($status !== $oldStatus) {
                if ($status === 'resolved') {
                    record_asset_history((int) ($ticket['asset_id'] ?? 0), 'ticket_resolved', 'حل مشکل درخواست ' . ticket_number($ticketId), (int) $staffUser['id'], $ticketId, 'وضعیت به ' . request_center_status_label($status) . ' تغییر کرد.');
                }
            }
            if ($priorityChanged) {
                log_ticket_event($ticketId, (int) $staffUser['id'], 'priority_changed', $status, $status, [
                    'from' => (string) $ticket['priority'],
                    'to' => $priority,
                    'reason' => $updateNote,
                    'sla_ola' => $slaOlaAudit,
                ]);
            }
            if ($status === 'resolved' && $oldStatus !== 'resolved') {
                request_center_notify_ticket_resolved($ticketId, (int) $staffUser['id'], true);
            } elseif ($status !== $oldStatus || $assigneeChanged || (string) $ticket['priority'] !== $priority) {
                $changeSummary = [];
                if ($status !== $oldStatus) {
                    $changeSummary[] = 'وضعیت به «' . request_center_status_label($status) . '» تغییر کرد';
                }
                if ($assigneeChanged) {
                    $changeSummary[] = $assignee
                        ? 'مسئول رسیدگی تغییر کرد'
                        : 'درخواست از مسئول قبلی پس گرفته و به صف ارجاع برگشت';
                }
                if ((string) $ticket['priority'] !== $priority) {
                    $changeSummary[] = 'اولویت به «' . priority_label($priority) . '» تغییر کرد';
                }
                request_center_notify_ticket_parties(
                    $ticketId,
                    'ticket_updated',
                    'درخواست به‌روزرسانی شد',
                    'درخواست ' . ticket_number($ticketId) . ': ' . implode('؛ ', $changeSummary) . '.',
                    (int) $staffUser['id'],
                    true
                );
            }
            db_commit_or_fail('ticket:update_ticket');
            flash('success', 'تغییرات درخواست ذخیره شد.');
            redirect(request_center_ticket_return_url($ticketId));
        }

        if ($action === 'update_due_date') {
            $staffUser = require_login();
            if (!user_can($staffUser, 'ticket.edit')) {
                throw new RuntimeException('دسترسی ویرایش درخواست برای نقش شما مجاز نیست.');
            }
            $ticketId = (int) ($_POST['ticket_id'] ?? 0);
            $ticket = fetch_ticket($ticketId);
            if (!$ticket || !can_view_ticket($ticket, $staffUser)) {
                throw new RuntimeException('درخواست پیدا نشد یا به واحد شما تعلق ندارد.');
            }
            $handlerLevel = ticket_handler_level($ticket, $staffUser);
            if ($handlerLevel === '' || $handlerLevel === 'assigner') {
                throw new RuntimeException('فقط مدیر واحدِ رسیدگی یا کارشناس مسئول همین درخواست می‌تواند مهلت را تغییر دهد.');
            }
            if (in_array((string) $ticket['status'], ['closed', 'cancelled', 'rejected'], true)) {
                throw new RuntimeException('درخواست بسته‌شده از این مسیر قابل تغییر نیست.');
            }
            if (!empty($ticket['cancel_requested_at'])) {
                throw new RuntimeException('لغو این درخواست در انتظار تصمیم مسئول است؛ ابتدا آن را تأیید یا رد کنید.');
            }
            // ورودی جدید: تاریخ شمسی (تقویم شمسی صفحه) + ساعت جدا؛ ورودی legacy «due_at» هم پشتیبانی می‌شود.
            $rawDue = trim((string) ($_POST['due_at'] ?? ''));
            $dueDateJalali = trim((string) ($_POST['due_date_jalali'] ?? ''));
            $dueTime = trim((string) ($_POST['due_time'] ?? ''));
            if ($dueDateJalali !== '') {
                $gregorian = jalali_input_to_gregorian($dueDateJalali);
                if ($gregorian === null) {
                    throw new RuntimeException('تاریخ مهلت واردشده معتبر نیست.');
                }
                if (!preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', $dueTime)) {
                    throw new RuntimeException('ساعت مهلت واردشده معتبر نیست.');
                }
                [$dueHour, $dueMinute] = array_map('intval', explode(':', $dueTime));
                $rawDue = sprintf('%s %02d:%02d:00', substr($gregorian, 0, 10), $dueHour, $dueMinute);
            }
            if ($rawDue === '') {
                throw new RuntimeException('مهلت واردشده معتبر نیست.');
            }
            $parsed = strtotime($rawDue);
            if ($parsed === false || $parsed < strtotime('2020-01-01 00:00:00') || $parsed > strtotime('2100-01-01 00:00:00')) {
                throw new RuntimeException('مهلت واردشده معتبر نیست.');
            }
            $dueNote = trim((string) post_value('due_note'));
            if ($dueNote === '') {
                throw new RuntimeException('برای تغییر مهلت، ثبت دلیل قابل مشاهده برای درخواست‌کننده الزامی است.');
            }
            if (mb_strlen($dueNote, 'UTF-8') > 1000) {
                throw new RuntimeException('دلیل تغییر مهلت نباید بیشتر از ۱۰۰۰ نویسه باشد.');
            }
            $ticketStatus = (string) $ticket['status'];
            $oldDue = (string) ($ticket['due_at'] ?? '');
            $newDue = date('Y-m-d H:i:s', $parsed);
            if ($oldDue === $newDue) {
                flash('info', 'مهلت تغییر نکرد.');
                redirect(request_center_ticket_return_url($ticketId));
            }
            $expected = [
                'requester_id' => $ticket['requester_id'],
                'assigned_to' => $ticket['assigned_to'] ?? null,
                'first_response_at' => $ticket['first_response_at'] ?? null,
                'priority' => $ticket['priority'],
                'department_id' => $ticket['department_id'] ?? null,
                'service_group' => $ticket['service_group'] ?? null,
                'due_at' => $ticket['due_at'] ?? null,
                'sla_minutes' => $ticket['sla_minutes'] ?? null,
                'sla_paused_at' => $ticket['sla_paused_at'] ?? null,
                'sla_pause_minutes' => $ticket['sla_pause_minutes'] ?? null,
                'ola_policy_id' => $ticket['ola_policy_id'] ?? null,
                'ola_response_due_at' => $ticket['ola_response_due_at'] ?? null,
                'ola_due_at' => $ticket['ola_due_at'] ?? null,
                'ola_escalation_1_at' => $ticket['ola_escalation_1_at'] ?? null,
                'ola_escalation_2_at' => $ticket['ola_escalation_2_at'] ?? null,
            ];
            db()->beginTransaction();
            $workflow = new RequestCenterWorkflowService(db());
            $transitioned = $workflow->transition($ticketId, $ticketStatus, $ticketStatus, ['due_at' => $newDue], 'same_state', $expected);
            if (!$transitioned) {
                throw new RuntimeException('درخواست هم‌زمان تغییر کرده است؛ صفحه را تازه‌سازی و دوباره تلاش کنید.');
            }
            $visibleNote = 'مهلت رسیدگی از «' . ($oldDue !== '' ? persian_date($oldDue) : 'ثبت‌نشده') . '» به «' . persian_date($newDue) . '» تغییر کرد — ' . $dueNote;
            $workflow->appendMessage($ticketId, (int) $staffUser['id'], $visibleNote);
            db_commit_or_fail('ticket:update_due_date');
            log_ticket_event($ticketId, (int) $staffUser['id'], 'due_date_changed', $ticketStatus, $ticketStatus, [
                'from' => $oldDue,
                'to' => $newDue,
                'reason' => $dueNote,
            ]);
            request_center_notify_ticket_parties(
                $ticketId,
                'ticket_updated',
                'مهلت رسیدگی تغییر کرد',
                'مهلت رسیدگی ' . ticket_number($ticketId) . ' به «' . persian_date($newDue) . '» تغییر کرد.',
                (int) $staffUser['id'],
                true
            );
            flash('success', 'مهلت رسیدگی به‌روزرسانی شد.');
            redirect(request_center_ticket_return_url($ticketId));
        }

        if ($action === 'agent_transfer_ticket') {
            $staffUser = require_login();
            if (!user_can($staffUser, 'ticket.edit')) {
                throw new RuntimeException('دسترسی ویرایش درخواست برای نقش شما مجاز نیست.');
            }
            $ticketId = (int) ($_POST['ticket_id'] ?? 0);
            $ticket = fetch_ticket($ticketId);
            if (!$ticket || !can_view_ticket($ticket, $staffUser)) {
                throw new RuntimeException('درخواست پیدا نشد یا به واحد شما تعلق ندارد.');
            }
            $handlerLevel = ticket_handler_level($ticket, $staffUser);
            if ($handlerLevel === 'manager') {
                throw new RuntimeException('مدیر واحد می‌تواند مسئول رسیدگی را از فرم «مدیریت درخواست» تغییر دهد.');
            }
            if ($handlerLevel !== 'assignee') {
                throw new RuntimeException('فقط کارشناس مسئول همین درخواست می‌تواند آن را منتقل کند.');
            }
            if (in_array((string) $ticket['status'], ['closed', 'cancelled', 'rejected'], true)) {
                throw new RuntimeException('درخواست بسته‌شده یا لغوشده قابل انتقال نیست.');
            }
            if (!empty($ticket['cancel_requested_at'])) {
                throw new RuntimeException('لغو این درخواست در انتظار تصمیم مسئول است؛ تا روشن شدن وضعیت، انتقال مجاز نیست.');
            }
            $toAssigneeId = (int) ($_POST['assigned_to'] ?? 0);
            if ($toAssigneeId <= 0) {
                throw new RuntimeException('کارشناس مقصد را انتخاب کنید. برداشتن مسئول از مسیر مدیر واحد انجام می‌شود.');
            }
            $oldAssigneeId = (int) ($ticket['assigned_to'] ?? 0);
            if ($toAssigneeId === $oldAssigneeId) {
                flash('info', 'مسئول رسیدگی تغییری نکرد.');
                redirect(request_center_ticket_return_url($ticketId));
            }
            $transferReason = trim((string) post_value('transfer_reason', ''));
            if (mb_strlen($transferReason, 'UTF-8') < 10) {
                throw new RuntimeException('برای انتقال درخواست، ثبت دلیل با حداقل ۱۰ نویسه الزامی است.');
            }
            if (mb_strlen($transferReason, 'UTF-8') > 1000) {
                throw new RuntimeException('دلیل انتقال نباید بیشتر از ۱۰۰۰ نویسه باشد.');
            }
            $ticketStatus = (string) $ticket['status'];
            $ticketGroupForAssign = (string) ($ticket['service_group'] ?? 'it');
            $assigneeQuery = db()->prepare('SELECT u.id, u.full_name, u.department_id, u.role, u.is_active, u.is_it_agent, u.is_primary_admin, hu.code AS handling_unit_code FROM users u LEFT JOIN handling_units hu ON hu.id = u.handling_unit_id WHERE u.id = ? AND u.is_active = 1 LIMIT 1');
            $assigneeQuery->execute([$toAssigneeId]);
            $assigneeRow = $assigneeQuery->fetch();
            $assigneeRole = (string) ($assigneeRow['role'] ?? '');
            $assigneeHu = (string) ($assigneeRow['handling_unit_code'] ?? '');
            // قانون: حوزه را فهرست کارشناسان تعیین می‌کند، نه نقش ادمین اصلی.
            $assigneeGroupOk = $assigneeRow && ticket_assignee_group_ok($ticket, $assigneeRow);
            $assigneeDepartmentOk = $assigneeRole !== 'manager'
                || ((int) ($ticket['department_id'] ?? 0) > 0 && (int) ($assigneeRow['department_id'] ?? 0) === (int) $ticket['department_id']);
            if (!$assigneeRow || !ticket_assignee_is_eligible($ticket, $assigneeRow, 'ticket_notification_user_can') || !$assigneeGroupOk || !$assigneeDepartmentOk) {
                throw new RuntimeException('کارشناس انتخاب‌شده به این حوزه و واحد تعلق ندارد یا واجد شرایط رسیدگی نیست.');
            }
            $oldAssigneeName = (string) ($ticket['assignee_name'] ?? '');
            $newAssigneeName = (string) ($assigneeRow['full_name'] ?? '');
            $expected = [
                'requester_id' => $ticket['requester_id'],
                'assigned_to' => $ticket['assigned_to'] ?? null,
                'first_response_at' => $ticket['first_response_at'] ?? null,
                'priority' => $ticket['priority'],
                'department_id' => $ticket['department_id'] ?? null,
                'service_group' => $ticket['service_group'] ?? null,
                'due_at' => $ticket['due_at'] ?? null,
                'sla_minutes' => $ticket['sla_minutes'] ?? null,
                'sla_paused_at' => $ticket['sla_paused_at'] ?? null,
                'sla_pause_minutes' => $ticket['sla_pause_minutes'] ?? null,
                'ola_policy_id' => $ticket['ola_policy_id'] ?? null,
                'ola_response_due_at' => $ticket['ola_response_due_at'] ?? null,
                'ola_due_at' => $ticket['ola_due_at'] ?? null,
                'ola_escalation_1_at' => $ticket['ola_escalation_1_at'] ?? null,
                'ola_escalation_2_at' => $ticket['ola_escalation_2_at'] ?? null,
                'cancel_requested_at' => null,
            ];
            db()->beginTransaction();
            $workflow = new RequestCenterWorkflowService(db());
            $transitioned = $workflow->transition(
                $ticketId,
                $ticketStatus,
                $ticketStatus,
                ['assigned_to' => $toAssigneeId, 'assigned_at' => RequestCenterSqlExpression::now()],
                'same_state',
                $expected
            );
            if (!$transitioned) {
                throw new RuntimeException('درخواست هم‌زمان تغییر کرده است؛ صفحه را تازه‌سازی و دوباره تلاش کنید.');
            }
            $visibleNote = 'مسئول رسیدگی از «' . ($oldAssigneeName !== '' ? $oldAssigneeName : 'بدون مسئول') . '» به «' . $newAssigneeName . '» تغییر کرد — ' . $transferReason;
            $workflow->appendMessage($ticketId, (int) $staffUser['id'], $visibleNote);
            db_commit_or_fail('ticket:agent_transfer_ticket');
            save_audit_required((int) $staffUser['id'], 'ticket_agent_transfer', $ticketId, [
                'from_assigned_to' => $oldAssigneeId > 0 ? $oldAssigneeId : null,
                'to_assigned_to' => $toAssigneeId,
                'from_assignee_name' => $oldAssigneeName,
                'to_assignee_name' => $newAssigneeName,
                'reason' => $transferReason,
            ]);
            log_ticket_event($ticketId, (int) $staffUser['id'], 'assignment_changed', $ticketStatus, $ticketStatus, [
                'assignment_source' => 'agent',
                'from_assigned_to' => $oldAssigneeId > 0 ? $oldAssigneeId : null,
                'to_assigned_to' => $toAssigneeId,
                'from_assignee_name' => $oldAssigneeName,
                'to_assignee_name' => $newAssigneeName,
                'reason' => $transferReason,
            ]);
            request_center_notify_ticket_parties(
                $ticketId,
                'ticket_updated',
                'مسئول رسیدگی تغییر کرد',
                'درخواست ' . ticket_number($ticketId) . ' به «' . $newAssigneeName . '» منتقل شد.',
                (int) $staffUser['id'],
                true
            );
            flash('success', 'درخواست به کارشناس انتخاب‌شده منتقل شد. تاریخچهٔ تغییر در مکالمه ثبت شد.');
            redirect(request_center_ticket_return_url($ticketId));
        }
