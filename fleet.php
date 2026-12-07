<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/render.php';
require_once __DIR__ . '/modules/fleet/FleetGeoClient.php';
require_once __DIR__ . '/modules/fleet/FleetService.php';
require_once __DIR__ . '/modules/fleet/FleetOfflineInstaller.php';

$page = 'fleet';
$user = require_login();

function fleet_page_url(string $sub = 'dashboard', array $extra = []): string
{
    return 'fleet.php?' . http_build_query(array_merge(['page' => $sub], $extra));
}

function fleet_dt_local_value(?string $mysqlDt): string
{
    if (!$mysqlDt) return '';
    $ts = strtotime($mysqlDt);
    return $ts === false ? '' : date('Y-m-d\TH:i', $ts);
}

function fleet_all_permissions(): array
{
    return [
        'fleet.request.create', 'fleet.request.view_own', 'fleet.request.view_all', 'fleet.request.manage',
        'fleet.dispatch.view', 'fleet.dispatch.assign', 'fleet.dispatch.approve',
        'fleet.driver.view', 'fleet.driver.manage', 'fleet.driver.presence',
        'fleet.vehicle.view', 'fleet.vehicle.manage',
        'fleet.mission.view', 'fleet.mission.execute',
        'fleet.destination.view', 'fleet.destination.manage', 'fleet.destination.exception',
        'fleet.executive_service.view', 'fleet.executive_service.manage',
        'fleet.report.view', 'fleet.audit.view', 'fleet.settings.manage',
    ];
}

function fleet_page_rules(): array
{
    return [
        'dashboard' => fleet_all_permissions(),
        'new-request' => ['fleet.request.create'],
        'requests' => ['fleet.request.view_own', 'fleet.request.view_all', 'fleet.request.manage', 'fleet.dispatch.view'],
        'request-detail' => ['fleet.request.view_own', 'fleet.request.view_all', 'fleet.request.manage', 'fleet.dispatch.view', 'fleet.audit.view'],
        'drivers' => ['fleet.driver.view', 'fleet.driver.manage', 'fleet.driver.presence'],
        'vehicles' => ['fleet.vehicle.view', 'fleet.vehicle.manage'],
        'dispatch' => ['fleet.dispatch.view', 'fleet.dispatch.assign', 'fleet.dispatch.approve'],
        'candidates' => ['fleet.dispatch.assign', 'fleet.dispatch.approve'],
        'missions' => ['fleet.mission.view', 'fleet.dispatch.view'],
        'mission-detail' => ['fleet.mission.view', 'fleet.dispatch.view', 'fleet.dispatch.approve', 'fleet.audit.view'],
        'my-missions' => [], // Authorized by active fleet_drivers row (or fleet.mission.execute)
        'destinations' => ['fleet.destination.view', 'fleet.destination.manage', 'fleet.destination.exception'],
        'executive-services' => ['fleet.executive_service.view', 'fleet.executive_service.manage'],
        'reports' => ['fleet.report.view'],
        'audit' => ['fleet.audit.view'],
        'settings' => ['fleet.settings.manage'],
    ];
}

try {
    fleet_require_schema();
} catch (Throwable $schemaErr) {
    render_header('مدیریت ناوگان', $user);
    echo '<main class="fleet-shell"><div class="fleet-alert bad"><strong>آماده‌سازی ناوگان کامل نیست:</strong> ' . e($schemaErr->getMessage()) . '</div></main>';
    render_footer();
    exit;
}

$currentDriverId = fleet_current_driver_id($user);
$hasAnyFleetPerm = user_can_any($user, fleet_all_permissions());
if (!$hasAnyFleetPerm && $currentDriverId <= 0) {
    security_log_access_denied($user, 'fleet.*', 'fleet');
    http_response_code(403);
    render_header('مدیریت ناوگان', $user);
    echo '<main class="fleet-shell"><div class="fleet-alert bad"><strong>دسترسی مجاز نیست:</strong> شما مجوزی در ماژول مدیریت ناوگان ندارید و به‌عنوان راننده فعال نیز ثبت نشده‌اید.</div></main>';
    render_footer();
    exit;
}

$rules = fleet_page_rules();
$requestedSub = trim((string) ($_GET['page'] ?? ''));
if ($requestedSub === '') {
    $sub = $hasAnyFleetPerm ? 'dashboard' : 'my-missions';
} elseif (isset($rules[$requestedSub])) {
    $sub = $requestedSub;
} else {
    $sub = $hasAnyFleetPerm ? 'dashboard' : 'my-missions';
}

if ($sub === 'my-missions') {
    if ($currentDriverId <= 0 && !user_can($user, 'fleet.mission.execute')) {
        security_log_access_denied($user, 'fleet.mission.execute', 'fleet:my-missions');
        http_response_code(403);
        render_header('مدیریت ناوگان', $user);
        echo '<main class="fleet-shell"><div class="fleet-alert bad">این صفحه ویژه رانندگان فعال ناوگان است.</div></main>';
        render_footer();
        exit;
    }
} elseif (!user_can_any($user, $rules[$sub])) {
    if ($sub === 'dashboard' && $currentDriverId > 0) {
        header('Location: ' . fleet_page_url('my-missions'));
        exit;
    }
    security_log_access_denied($user, implode('|', $rules[$sub]), 'fleet:' . $sub);
    http_response_code(403);
    render_header('مدیریت ناوگان', $user);
    echo '<main class="fleet-shell"><div class="fleet-alert bad">مجوز دسترسی به این بخش از ماژول ناوگان را ندارید.</div></main>';
    render_footer();
    exit;
}

// =========================================================================
// POST actions (all CSRF-protected, audited via FleetService)
// =========================================================================
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    require_csrf();
    $action = trim((string) ($_POST['action'] ?? ''));
    $redirectSub = $sub;
    $redirectExtra = [];
    try {
        switch ($action) {
            case 'create_request':
                $id = fleet_create_request($user, $_POST);
                flash('success', 'درخواست خودرو با موفقیت ثبت شد.');
                $redirectSub = 'request-detail';
                $redirectExtra = ['id' => $id];
                break;

            case 'update_request':
                $reqId = (int) ($_POST['request_id'] ?? 0);
                fleet_update_request($user, $reqId, $_POST);
                flash('success', 'درخواست خودرو ویرایش شد (پیشنهادهای باز قبلی در صورت وجود لغو شدند).');
                $redirectSub = 'request-detail';
                $redirectExtra = ['id' => $reqId];
                break;

            case 'cancel_request':
                fleet_cancel_request($user, (int) ($_POST['request_id'] ?? 0), (string) ($_POST['reason'] ?? ''));
                flash('success', 'درخواست لغو شد.');
                $redirectSub = 'requests';
                break;

            case 'suggest_request':
                $missionId = fleet_suggest_for_request($user, (int) ($_POST['request_id'] ?? 0));
                flash('success', 'پیشنهادهای تخصیص ایجاد شدند.');
                $redirectSub = 'candidates';
                $redirectExtra = ['mission_id' => $missionId];
                break;

            case 'suggest_grouped_requests':
                $ids = is_array($_POST['request_ids'] ?? null) ? $_POST['request_ids'] : [];
                $missionId = fleet_suggest_grouped_requests($user, $ids);
                flash('success', 'پیشنهاد تخصیص مشترک (تجمیعی) ایجاد شد.');
                $redirectSub = 'candidates';
                $redirectExtra = ['mission_id' => $missionId];
                break;

            case 'approve_candidate':
                fleet_approve_candidate($user, (int) ($_POST['candidate_id'] ?? 0), (string) ($_POST['reason'] ?? ''));
                flash('success', 'تخصیص راننده و خودرو با موفقیت تأیید و رزروها ثبت شدند.');
                $redirectSub = 'missions';
                break;

            case 'reject_candidate':
                fleet_reject_candidate($user, (int) ($_POST['candidate_id'] ?? 0), (string) ($_POST['reason'] ?? ''));
                flash('success', 'پیشنهاد تخصیص رد و در گزارش تأییدیه‌ها و ممیزی ثبت شد.');
                $redirectSub = 'candidates';
                break;

            case 'cancel_mission':
                $cancelMissionId = (int) ($_POST['mission_id'] ?? 0);
                fleet_cancel_mission($user, $cancelMissionId, (string) ($_POST['reason'] ?? ''));
                flash('success', 'مأموریت لغو شد، رزرو راننده/خودرو آزاد گردید و درخواست‌های متصل به صف برگشتند.');
                $redirectSub = 'mission-detail';
                $redirectExtra = ['id' => $cancelMissionId];
                break;

            case 'reassign_assignment':
                $newAssignId = fleet_reassign_assignment($user, (int) ($_POST['assignment_id'] ?? 0), (int) ($_POST['driver_id'] ?? 0), (string) ($_POST['reason'] ?? ''));
                flash('success', 'راننده جایگزین با حفظ سابقه تخصیص قبلی ثبت شد (تخصیص جدید #' . $newAssignId . ').');
                $redirectSub = 'dispatch';
                break;

            case 'create_transfer_leg':
                $transferPayload = $_POST;
                if ((int) ($transferPayload['vehicle_id'] ?? 0) <= 0 && (int) ($transferPayload['driver_id'] ?? 0) > 0) {
                    $vq = db()->prepare('SELECT default_vehicle_id FROM fleet_drivers WHERE id = ? AND is_active = 1 LIMIT 1');
                    $vq->execute([(int) $transferPayload['driver_id']]);
                    $transferPayload['vehicle_id'] = (int) ($vq->fetchColumn() ?: 0);
                }
                fleet_create_transfer_leg($user, $transferPayload);
                flash('success', 'مرحله تحویل مسافر برنامه‌ریزی شد؛ در انتظار تأیید هر دو راننده است.');
                $redirectSub = 'dispatch';
                break;

            case 'cancel_transfer':
                fleet_cancel_transfer($user, (int) ($_POST['transfer_id'] ?? 0), (string) ($_POST['reason'] ?? ''));
                flash('success', 'تحویل معلق لغو و رزروهای مرحله جدید آزاد شدند.');
                $redirectSub = 'dispatch';
                break;

            case 'confirm_transfer':
                fleet_driver_confirm_transfer($user, (int) ($_POST['transfer_id'] ?? 0), (string) ($_POST['side'] ?? ''));
                flash('success', 'تأیید تحویل مسافر ثبت شد.');
                $redirectSub = 'my-missions';
                break;

            case 'driver_start':
                fleet_driver_start_assignment($user, (int) ($_POST['assignment_id'] ?? 0));
                flash('success', 'شروع مأموریت ثبت شد.');
                $redirectSub = 'my-missions';
                break;

            case 'driver_passenger_event':
                $evCode = (string) ($_POST['event_code'] ?? '');
                fleet_driver_passenger_event($user, (int) ($_POST['assignment_id'] ?? 0), (int) ($_POST['itinerary_id'] ?? 0), $evCode, (string) ($_POST['reason'] ?? ''));
                flash('success', $evCode === 'no_show' ? 'عدم حضور مسافر ثبت شد.' : 'وضعیت مسافر به‌روزرسانی شد.');
                $redirectSub = 'my-missions';
                break;

            case 'cancel_passenger_itinerary':
                $cMissionId = fleet_cancel_passenger_itinerary($user, (int) ($_POST['itinerary_id'] ?? 0), (string) ($_POST['reason'] ?? ''));
                flash('success', 'مسافر با موفقیت از برنامه سفر این مأموریت لغو شد.');
                $redirectSub = 'mission-detail';
                $redirectExtra = ['id' => $cMissionId];
                break;

            case 'driver_complete_stop':
                fleet_driver_complete_mission_stop($user, (int) ($_POST['assignment_id'] ?? 0), (int) ($_POST['stop_id'] ?? 0));
                flash('success', 'توقف میانی تکمیل شد.');
                $redirectSub = 'my-missions';
                break;

            case 'driver_complete':
                fleet_driver_complete_assignment($user, (int) ($_POST['assignment_id'] ?? 0));
                flash('success', 'پایان مأموریت ثبت و منابع آزاد شدند.');
                $redirectSub = 'my-missions';
                break;

            case 'driver_issue':
                fleet_driver_report_issue($user, (int) ($_POST['assignment_id'] ?? 0), (string) ($_POST['reason'] ?? ''));
                flash('success', 'گزارش مشکل/تأخیر در سوابق ثبت شد.');
                $redirectSub = 'my-missions';
                break;

            case 'save_vehicle':
                fleet_save_vehicle($user, $_POST);
                flash('success', 'خودرو با موفقیت ثبت شد.');
                $redirectSub = 'vehicles';
                break;

            case 'update_vehicle':
                fleet_update_vehicle($user, (int) ($_POST['vehicle_id'] ?? 0), $_POST);
                flash('success', 'مشخصات خودرو ویرایش شد.');
                $redirectSub = 'vehicles';
                break;

            case 'set_vehicle_status':
                fleet_set_vehicle_status($user, (int) ($_POST['vehicle_id'] ?? 0), (string) ($_POST['status'] ?? ''), (string) ($_POST['reason'] ?? ''));
                flash('success', 'وضعیت خودرو تغییر کرد.');
                $redirectSub = 'vehicles';
                break;

            case 'save_driver':
                fleet_save_driver($user, $_POST);
                flash('success', 'راننده جدید ثبت شد.');
                $redirectSub = 'drivers';
                break;

            case 'change_driver_vehicle':
                fleet_change_driver_vehicle($user, (int) ($_POST['driver_id'] ?? 0), (int) ($_POST['vehicle_id'] ?? 0), (string) ($_POST['reason'] ?? ''));
                flash('success', 'خودروی ثابت راننده تغییر یافت.');
                $redirectSub = 'drivers';
                break;

            case 'deactivate_driver':
                fleet_deactivate_driver($user, (int) ($_POST['driver_id'] ?? 0), (string) ($_POST['reason'] ?? ''));
                flash('success', 'راننده غیرفعال شد و خودروی ثابت او آزاد گردید.');
                $redirectSub = 'drivers';
                break;

            case 'set_presence':
                fleet_set_presence($user, (int) ($_POST['driver_id'] ?? 0), (string) ($_POST['status'] ?? ''), (string) ($_POST['note'] ?? ''));
                flash('success', 'وضعیت حضور امروز راننده ثبت شد.');
                $redirectSub = 'drivers';
                break;

            case 'create_manual_reservation':
                $tType = (string) ($_POST['target_type'] ?? '');
                fleet_create_manual_reservation(
                    $user,
                    $tType,
                    (int) ($_POST['target_id'] ?? 0),
                    (string) ($_POST['starts_at'] ?? ''),
                    (string) ($_POST['ends_at'] ?? ''),
                    (string) ($_POST['reservation_type'] ?? 'unavailable'),
                    (string) ($_POST['note'] ?? '')
                );
                flash('success', 'رزرو دستی / عدم دسترسی ثبت شد.');
                $redirectSub = $tType === 'vehicle' ? 'vehicles' : 'drivers';
                break;

            case 'cancel_manual_reservation':
                $tType = (string) ($_POST['target_type'] ?? '');
                fleet_cancel_manual_reservation($user, $tType, (int) ($_POST['reservation_id'] ?? 0), (string) ($_POST['reason'] ?? ''));
                flash('success', 'رزرو دستی لغو شد.');
                $redirectSub = $tType === 'vehicle' ? 'vehicles' : 'drivers';
                break;

            case 'save_destination':
                fleet_save_destination($user, $_POST);
                flash('success', 'مقصد جدید ثبت شد.');
                $redirectSub = 'destinations';
                break;

            case 'update_destination':
                fleet_update_destination($user, (int) ($_POST['destination_id'] ?? 0), $_POST);
                flash('success', 'مقصد ویرایش شد.');
                $redirectSub = 'destinations';
                break;

            case 'toggle_destination_active':
                fleet_set_destination_active($user, (int) ($_POST['destination_id'] ?? 0), ((int) ($_POST['is_active'] ?? 0)) === 1, (string) ($_POST['reason'] ?? ''));
                flash('success', 'وضعیت فعال/غیرفعال مقصد به‌روزرسانی شد.');
                $redirectSub = 'destinations';
                break;

            case 'grant_destination_permission':
                fleet_grant_destination_permission($user, $_POST);
                flash('success', 'مجوز مقصد محدود برای راننده ثبت شد.');
                $redirectSub = 'destinations';
                break;

            case 'revoke_destination_permission':
                fleet_revoke_destination_permission($user, (int) ($_POST['permission_id'] ?? 0), (string) ($_POST['reason'] ?? ''));
                flash('success', 'مجوز مقصد محدود لغو شد.');
                $redirectSub = 'destinations';
                break;

            case 'grant_destination_exception':
                fleet_grant_destination_exception($user, $_POST);
                flash('success', 'استثنای موقت مقصد محدود ثبت شد.');
                $redirectSub = 'destinations';
                break;

            case 'revoke_destination_exception':
                fleet_revoke_destination_exception($user, (int) ($_POST['exception_id'] ?? 0), (string) ($_POST['reason'] ?? ''));
                flash('success', 'استثنای مقصد محدود لغو شد.');
                $redirectSub = 'destinations';
                break;

            case 'save_executive_service':
                fleet_save_executive_service($user, $_POST);
                flash('success', 'سرویس مدیران ثبت شد.');
                $redirectSub = 'executive-services';
                break;

            case 'update_executive_service':
                fleet_update_executive_service($user, (int) ($_POST['service_id'] ?? 0), $_POST);
                flash('success', 'مشخصات سرویس مدیران به‌روزرسانی شد.');
                $redirectSub = 'executive-services';
                break;

            case 'toggle_executive_service':
                $isActiveSvc = (int) ($_POST['is_active'] ?? 0) === 1;
                fleet_toggle_executive_service($user, (int) ($_POST['service_id'] ?? 0), $isActiveSvc, (string) ($_POST['reason'] ?? ''));
                flash('success', $isActiveSvc ? 'سرویس مدیران فعال شد.' : 'سرویس مدیران غیرفعال شد.');
                $redirectSub = 'executive-services';
                break;

            case 'add_executive_member':
                fleet_add_executive_member($user, $_POST);
                flash('success', 'عضو و توقف منزل او با موفقیت اضافه شدند.');
                $redirectSub = 'executive-services';
                break;

            case 'reorder_executive_member':
                fleet_reorder_executive_member($user, (int) ($_POST['member_id'] ?? 0), (int) ($_POST['pickup_sequence'] ?? 1));
                flash('success', 'ترتیب عضو و توقف‌های سرویس با موفقیت مرتب شد.');
                $redirectSub = 'executive-services';
                break;

            case 'deactivate_executive_member':
                fleet_deactivate_executive_member($user, (int) ($_POST['member_id'] ?? 0), (string) ($_POST['reason'] ?? ''));
                flash('success', 'عضویت مدیر غیرفعال و ترتیب توقف‌ها بازتنظیم شد.');
                $redirectSub = 'executive-services';
                break;

            case 'add_executive_stop':
                fleet_add_executive_stop($user, $_POST);
                flash('success', 'توقف سرویس مدیران ثبت شد.');
                $redirectSub = 'executive-services';
                break;

            case 'remove_executive_stop':
                fleet_remove_executive_stop($user, (int) ($_POST['stop_id'] ?? 0), (string) ($_POST['reason'] ?? ''));
                flash('success', 'توقف سازمانی حذف و ترتیب توقف‌ها بازتنظیم شد.');
                $redirectSub = 'executive-services';
                break;

            case 'create_executive_run':
                $execRunPayload = $_POST;
                if ((int) ($execRunPayload['vehicle_id'] ?? 0) <= 0 && (int) ($execRunPayload['driver_id'] ?? 0) > 0) {
                    $vq = db()->prepare('SELECT default_vehicle_id FROM fleet_drivers WHERE id = ? AND is_active = 1 LIMIT 1');
                    $vq->execute([(int) $execRunPayload['driver_id']]);
                    $execRunPayload['vehicle_id'] = (int) ($vq->fetchColumn() ?: 0);
                }
                fleet_create_executive_run($user, $execRunPayload);
                flash('success', 'اجرای روزانه سرویس مدیران با Snapshot و رزرو منابع ایجاد شد.');
                $redirectSub = 'executive-services';
                break;

            case 'swap_executive_run_driver':
                fleet_swap_executive_run_driver($user, (int) ($_POST['run_id'] ?? 0), (int) ($_POST['driver_id'] ?? 0), (string) ($_POST['reason'] ?? ''));
                flash('success', 'راننده اجرای سرویس مدیران جایگزین شد.');
                $redirectSub = 'executive-services';
                break;

            case 'cancel_executive_run':
                fleet_cancel_executive_run($user, (int) ($_POST['run_id'] ?? 0), (string) ($_POST['reason'] ?? ''));
                flash('success', 'اجرای برنامه‌ریزی‌شده سرویس مدیران لغو شد.');
                $redirectSub = 'executive-services';
                break;

            case 'driver_start_exec_run':
                fleet_driver_start_executive_run($user, (int) ($_POST['run_id'] ?? 0));
                flash('success', 'شروع سرویس مدیران ثبت شد.');
                $redirectSub = 'my-missions';
                break;

            case 'driver_complete_exec_stop':
                fleet_driver_complete_executive_stop($user, (int) ($_POST['run_id'] ?? 0), (int) ($_POST['stop_id'] ?? 0));
                flash('success', 'تکمیل توقف سرویس مدیران ثبت شد.');
                $redirectSub = 'my-missions';
                break;

            case 'driver_skip_exec_stop':
                fleet_driver_skip_executive_stop($user, (int) ($_POST['run_id'] ?? 0), (int) ($_POST['stop_id'] ?? 0), (string) ($_POST['reason'] ?? ''));
                flash('success', 'غیبت/رد توقف منزل مدیر ثبت شد.');
                $redirectSub = (string) ($_POST['return_page'] ?? 'my-missions') === 'executive-services' ? 'executive-services' : 'my-missions';
                break;

            case 'driver_complete_exec_run':
                fleet_driver_complete_executive_run($user, (int) ($_POST['run_id'] ?? 0));
                flash('success', 'پایان سرویس مدیران ثبت و منابع آزاد شدند.');
                $redirectSub = 'my-missions';
                break;

            case 'save_priority_rule':
                $ver = fleet_save_priority_rule($user, $_POST);
                flash('success', 'نسخه جدید قواعد اولویت ناوگان (v' . $ver . ') فعال شد.');
                $redirectSub = 'settings';
                break;

            case 'save_fleet_settings':
                fleet_save_settings($user, $_POST);
                flash('success', 'تنظیمات مسیریابی و زمان پیش‌فرض ناوگان ذخیره شد.');
                $redirectSub = 'settings';
                break;

            case 'install_offline_map_bundle':
                $rep = fleet_offline_install_bundle($user, $_POST);
                if ((int) ($rep['error_count'] ?? 0) > 0) {
                    flash('error', 'نصب با ' . (int) $rep['error_count'] . ' خطا به پایان رسید (' . (int) $rep['ok_count'] . ' مورد موفق). جزئیات هر مرحله را در گزارش پایین ببینید.');
                } elseif (!empty($rep['geo_activated'])) {
                    flash('success', 'همهٔ موارد یافت‌شده نصب و سرویس نقشهٔ آفلاین با موفقیت فعال شد! (' . (int) $rep['ok_count'] . ' مرحله موفق)');
                } else {
                    flash('success', (int) $rep['ok_count'] . ' مورد با موفقیت نصب و آماده شد. گام ورود نقشه به PostGIS و فعال‌سازی سرویس بومی را در پایین ببینید.');
                }
                $redirectSub = 'settings';
                break;

            case 'test_fleet_geo_connection':
                $probe = fleet_offline_test_and_enable_geo(
                    $user,
                    (string) ($_POST['geo_base_url'] ?? ''),
                    (string) ($_POST['geo_hmac_secret'] ?? '')
                );
                flash($probe['ok'] ? 'success' : 'error', (string) $probe['message']);
                $redirectSub = 'settings';
                break;

            case 'disable_local_fleet_geo':
                fleet_offline_disable_local_geo($user);
                flash('success', 'اتصال محلی سرویس نقشه غیرفعال شد (حالت ظرفیت‌محور بدون نقشه فعال است).');
                $redirectSub = 'settings';
                break;

            default:
                throw new RuntimeException('عملیات درخواستی پشتیبانی نمی‌شود.');
        }
    } catch (PDOException $e) {
        flash('error', fleet_friendly_db_exception($e)->getMessage());
    } catch (RuntimeException $e) {
        flash('error', $e->getMessage());
    } catch (Throwable $e) {
        error_log('[fleet-ui] unexpected error on action=' . (string) ($_POST['action'] ?? '') . ': ' . $e->getMessage());
        flash('error', 'خطای داخلی هنگام انجام عملیات رخ داد؛ لطفاً دوباره تلاش کنید یا با مدیر سامانه تماس بگیرید.');
    }
    header('Location: ' . fleet_page_url($redirectSub, $redirectExtra));
    exit;
}

// =========================================================================
// Safe CSV Exports (UTF-8 BOM + spreadsheet formula injection defense)
// =========================================================================
$export = trim((string) ($_GET['export'] ?? ''));
if ($sub === 'reports' && in_array($export, ['requests', 'drivers', 'vehicles'], true)) {
    $from = fleet_date_input((string) ($_GET['from'] ?? '')) ?? date('Y-m-01');
    $to = fleet_date_input((string) ($_GET['to'] ?? '')) ?? date('Y-m-d');
    if ($to < $from) [$from, $to] = [$to, $from];
    $fromStart = $from . ' 00:00:00';
    $toExclusive = date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00';
    $pdo = db();
    if ($export === 'requests') {
        $q = $pdo->prepare('SELECT request_no, requester_name_snapshot, org_unit_name_snapshot, urgency, status, passenger_count, required_at, return_required, return_at, purpose, created_at FROM fleet_requests WHERE required_at >= ? AND required_at < ? ORDER BY required_at ASC');
        $q->execute([$fromStart, $toExclusive]);
        $rows = array_map(static fn(array $r): array => [
            $r['request_no'], $r['requester_name_snapshot'], $r['org_unit_name_snapshot'] ?? '',
            fleet_label_urgency((string) $r['urgency']), fleet_label_status((string) $r['status']),
            $r['passenger_count'], fleet_fmt_dt((string) $r['required_at']), ((int) $r['return_required'] === 1 ? 'بله' : 'خیر'),
            $r['return_at'] ? fleet_fmt_dt((string) $r['return_at']) : '', $r['purpose'], fleet_fmt_dt((string) $r['created_at']),
        ], $q->fetchAll(PDO::FETCH_ASSOC));
        fleet_send_csv("fleet-requests-{$from}-to-{$to}.csv", ['شماره درخواست', 'درخواست‌کننده', 'واحد سازمانی', 'فوریت', 'وضعیت', 'مسافر', 'زمان رفت', 'رفت‌وبرگشت', 'زمان برگشت', 'علت سفر', 'تاریخ ثبت'], $rows);
    }
    if ($export === 'drivers') {
        $q = $pdo->prepare(
            "SELECT u.full_name, COUNT(*) AS completed_tasks,
                    SUM(GREATEST(0, TIMESTAMPDIFF(MINUTE, GREATEST(x.st, ?), LEAST(x.en, ?)))) AS overlap_minutes
             FROM (
                SELECT driver_id, started_at AS st, completed_at AS en FROM fleet_assignments WHERE status='completed' AND started_at < ? AND completed_at >= ?
                UNION ALL
                SELECT driver_id, actual_start AS st, actual_end AS en FROM fleet_executive_service_runs WHERE status='completed' AND actual_start < ? AND actual_end >= ?
             ) x
             JOIN fleet_drivers d ON d.id = x.driver_id
             JOIN users u ON u.id = d.user_id
             GROUP BY x.driver_id, u.full_name
             ORDER BY overlap_minutes DESC"
        );
        $q->execute([$fromStart, $toExclusive, $toExclusive, $fromStart, $toExclusive, $fromStart]);
        $rows = array_map(static fn(array $r): array => [
            $r['full_name'], (int) $r['completed_tasks'], (int) $r['overlap_minutes'], number_format(((int) $r['overlap_minutes']) / 60, 2),
        ], $q->fetchAll(PDO::FETCH_ASSOC));
        fleet_send_csv("fleet-drivers-{$from}-to-{$to}.csv", ['نام راننده', 'تعداد مأموریت/سرویس', 'جمع دقایق در بازه', 'جمع ساعت'], $rows);
    }
    if ($export === 'vehicles') {
        $q = $pdo->prepare(
            "SELECT v.vehicle_code, v.plate_number, COUNT(*) AS completed_tasks,
                    SUM(GREATEST(0, TIMESTAMPDIFF(MINUTE, GREATEST(x.st, ?), LEAST(x.en, ?)))) AS overlap_minutes
             FROM (
                SELECT vehicle_id, started_at AS st, completed_at AS en FROM fleet_assignments WHERE status='completed' AND started_at < ? AND completed_at >= ?
                UNION ALL
                SELECT vehicle_id, actual_start AS st, actual_end AS en FROM fleet_executive_service_runs WHERE status='completed' AND actual_start < ? AND actual_end >= ?
             ) x
             JOIN fleet_vehicles v ON v.id = x.vehicle_id
             GROUP BY x.vehicle_id, v.vehicle_code, v.plate_number
             ORDER BY overlap_minutes DESC"
        );
        $q->execute([$fromStart, $toExclusive, $toExclusive, $fromStart, $toExclusive, $fromStart]);
        $rows = array_map(static fn(array $r): array => [
            $r['vehicle_code'], $r['plate_number'], (int) $r['completed_tasks'], (int) $r['overlap_minutes'], number_format(((int) $r['overlap_minutes']) / 60, 2),
        ], $q->fetchAll(PDO::FETCH_ASSOC));
        fleet_send_csv("fleet-vehicles-{$from}-to-{$to}.csv", ['کد خودرو', 'پلاک', 'تعداد مأموریت/سرویس', 'جمع دقایق در بازه', 'جمع ساعت'], $rows);
    }
}
if ($sub === 'audit' && $export === 'audit_csv') {
    $auditRows = fleet_audit_rows($user, [
        'entity_type' => (string) ($_GET['entity_type'] ?? ''),
        'action_code' => (string) ($_GET['action_code'] ?? ''),
        'from' => (string) ($_GET['from'] ?? ''),
        'to' => (string) ($_GET['to'] ?? ''),
        'limit' => 500,
    ]);
    $rows = array_map(static fn(array $r): array => [
        $r['id'], fleet_fmt_dt((string) $r['created_at']), $r['actor_name'] ?: ($r['actor_username'] ?: 'سیستم'),
        $r['entity_type'], $r['entity_id'], $r['action_code'], $r['result'],
        $r['reason'] ?? '', $r['before_json'] ?? '', $r['after_json'] ?? '', $r['ip_address'] ?? '',
    ], $auditRows);
    fleet_send_csv('fleet-audit-' . date('Y-m-d') . '.csv', ['شناسه', 'زمان', 'کاربر', 'موجودیت', 'شناسه رکورد', 'عملیات', 'نتیجه', 'دلیل', 'قبل (JSON)', 'بعد (JSON)', 'IP'], $rows);
}

$geoConfigured = fleet_geo_configured();
$strictRouting = fleet_is_strict_routing();
$canViewMap = user_can_any($user, ['fleet.request.create', 'fleet.destination.view', 'fleet.destination.manage', 'fleet.dispatch.view', 'fleet.mission.view', 'fleet.executive_service.view', 'fleet.executive_service.manage']);
$pdo = db();

$assetVer = (function_exists('app_version') ? rawurlencode(app_version()) : '1.64.0') . '-r10';
$fleetVer = trim((string) @file_get_contents(__DIR__ . '/VERSION')) ?: '1.64.0';

// Live sidebar counters (lightweight indexed counts)
$navQueueCount = user_can_any($user, $rules['dispatch'])
    ? (int) $pdo->query("SELECT COUNT(*) FROM fleet_requests WHERE status IN ('submitted','approved')")->fetchColumn()
    : 0;
$navActiveMissions = user_can_any($user, $rules['missions'])
    ? (int) $pdo->query("SELECT COUNT(*) FROM fleet_missions WHERE status IN ('assigned','in_progress')")->fetchColumn()
    : 0;
$navCandCount = user_can_any($user, $rules['candidates'])
    ? (int) $pdo->query("SELECT COUNT(*) FROM fleet_assignments WHERE status='proposed'")->fetchColumn()
    : 0;
$navMyMissions = ($currentDriverId > 0)
    ? (function () use ($pdo, $currentDriverId): int {
        $q = $pdo->prepare("SELECT COUNT(*) FROM fleet_assignments a JOIN fleet_mission_legs l ON l.id=a.mission_leg_id JOIN fleet_missions m ON m.id=l.mission_id WHERE a.driver_id=? AND a.status='approved' AND m.status IN ('assigned','in_progress')");
        $q->execute([$currentDriverId]);
        return (int) $q->fetchColumn();
    })()
    : 0;

$pageMeta = [
    'dashboard' => ['داشبورد ناوگان', 'نمای کلی درخواست‌های باز، مأموریت‌های فعال و آماده‌به‌کاری رانندگان و خودروها'],
    'new-request' => ['ثبت درخواست خودرو', 'نشانی مبدأ و مقصد را به‌صورت دستی بنویسید یا از مکان‌های ثبت‌شده انتخاب کنید'],
    'requests' => ['درخواست‌های خودرو', 'پیگیری وضعیت درخواست‌ها، جزئیات مسیر و سوابق سفر'],
    'request-detail' => ['جزئیات درخواست خودرو', 'بررسی توقف‌ها، مسافران، وضعیت تخصیص و تاریخچهٔ درخواست'],
    'dispatch' => ['صف اعزام و تخصیص', 'بررسی درخواست‌های در انتظار، جایگزینی راننده و تحویل مسافر'],
    'candidates' => ['پیشنهادهای تخصیص', 'مقایسه و تأیید خودرو و رانندهٔ پیشنهادی برای مأموریت‌ها'],
    'missions' => ['مأموریت‌های ناوگان', 'مشاهده و مدیریت مأموریت‌های تخصیص‌یافته، در حال انجام و تکمیل‌شده'],
    'mission-detail' => ['جزئیات مأموریت و برگهٔ سفر', 'مشاهدهٔ مسیر، توقف‌ها و چاپ برگهٔ رسمی مأموریت'],
    'my-missions' => ['پنل راننده', 'مأموریت‌های امروز و ثبت وضعیت سوار و پیاده شدن مسافران'],
    'drivers' => ['رانندگان و حضور روزانه', 'مدیریت رانندگان، ثبت حضور امروز و بازه‌های مرخصی یا عدم دسترسی'],
    'vehicles' => ['خودروهای ناوگان', 'مدیریت مشخصات خودروها، ظرفیت، وضعیت فنی و تعمیرات'],
    'destinations' => ['مکان‌های سازمانی و مجوزها', 'ثبت مکان‌های پرتکرار و مدیریت مجوزهای ورود به مکان‌های محدود'],
    'executive-services' => ['سرویس مدیران', 'برنامه‌ریزی سرویس‌های رفت‌وآمد روزانه، اعضا و اجراهای نوبتی'],
    'reports' => ['گزارش‌ها و خروجی اکسل', 'گزارش عملکرد درخواست‌ها، رانندگان و خودروها با خروجی CSV'],
    'audit' => ['گزارش ممیزی', 'ثبت تغییرناپذیر تمامی تغییرات و عملیات‌های انجام‌شده در ناوگان'],
    'settings' => ['تنظیمات و اولویت‌بندی', 'پیکربندی حالت مسیریابی، زمان پیش‌فرض سفر و رتبه‌بندی واحدها'],
];
[$pageTitle, $pageDesc] = $pageMeta[$sub] ?? ['مدیریت ناوگان', 'سامانهٔ هماهنگی درخواست خودرو و مأموریت‌های سازمانی'];

$fleetIcon = static function (string $name): string {
    $paths = [
        'home' => '<path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V20h14V9.5"/>',
        'list' => '<path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/>',
        'send' => '<path d="M22 2 11 13"/><path d="M22 2 15 22l-4-9-9-4Z"/>',
        'sparkles' => '<path d="M12 3v18M3 12h18M6.5 6.5l11 11M17.5 6.5l-11 11"/>',
        'flag' => '<path d="M4 21V4h12l-2 5 2 5H4"/>',
        'wheel' => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="2.5"/><path d="M12 14.5V21M3.5 10.5 9.6 11.6M20.5 10.5l-6.1 1.1"/>',
        'users' => '<circle cx="9" cy="7" r="4"/><path d="M2 21v-2a4 4 0 0 1 4-4h6a4 4 0 0 1 4 4v2"/><path d="M16 3.5a3.5 3.5 0 0 1 0 7M22 21v-2a4 4 0 0 0-3-3.85"/>',
        'car' => '<path d="M5 17H3v-5l2-5h14l2 5v5h-2"/><circle cx="7.5" cy="17.5" r="2"/><circle cx="16.5" cy="17.5" r="2"/><path d="M9.5 17.5h5"/>',
        'pin' => '<path d="M12 21s7-5.4 7-11a7 7 0 1 0-14 0c0 5.6 7 11 7 11Z"/><circle cx="12" cy="10" r="2.5"/>',
        'briefcase' => '<rect x="3" y="7" width="18" height="13" rx="2"/><path d="M8 7V5a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>',
        'chart' => '<path d="M3 20h18"/><path d="M7 16v-5M12 16V7M17 16v-8"/>',
        'shield' => '<path d="M12 2 4 5v6c0 5 3.4 9.5 8 11 4.6-1.5 8-6 8-11V5Z"/>',
        'sliders' => '<path d="M4 7h16M4 17h16"/><circle cx="9" cy="7" r="2.5"/><circle cx="15" cy="17" r="2.5"/>',
        'map' => '<path d="M3 6 9 3l6 3 6-3v15l-6 3-6-3-6 3Z"/><path d="M9 3v15M15 6v15"/>',
    ];
    return '<svg class="fleet-nav-ico" viewBox="0 0 24 24" aria-hidden="true">' . ($paths[$name] ?? '') . '</svg>';
};

$navGroups = [
    [
        'title' => 'سفرهای من',
        'items' => [
            ['dashboard', 'داشبورد', 'home', $hasAnyFleetPerm, 0, ''],
            ['requests', 'درخواست‌های خودرو', 'list', user_can_any($user, $rules['requests']), 0, ''],
            ['my-missions', 'پنل راننده', 'wheel', $currentDriverId > 0 || user_can($user, 'fleet.mission.execute'), $navMyMissions, ''],
        ],
    ],
    [
        'title' => 'اعزام و عملیات',
        'items' => [
            ['dispatch', 'صف اعزام و تخصیص', 'send', user_can_any($user, $rules['dispatch']), $navQueueCount, 'warn'],
            ['candidates', 'پیشنهادهای تخصیص', 'sparkles', user_can_any($user, $rules['candidates']), $navCandCount, ''],
            ['missions', 'مأموریت‌ها', 'flag', user_can_any($user, $rules['missions']), $navActiveMissions, ''],
        ],
    ],
    [
        'title' => 'منابع ناوگان',
        'items' => [
            ['drivers', 'رانندگان و حضور', 'users', user_can_any($user, $rules['drivers']), 0, ''],
            ['vehicles', 'خودروها', 'car', user_can_any($user, $rules['vehicles']), 0, ''],
            ['destinations', 'مکان‌های سازمانی', 'pin', user_can_any($user, $rules['destinations']), 0, ''],
            ['executive-services', 'سرویس مدیران', 'briefcase', user_can_any($user, $rules['executive-services']), 0, ''],
        ],
    ],
    [
        'title' => 'گزارش و تنظیمات',
        'items' => [
            ['reports', 'گزارش‌ها و اکسل', 'chart', user_can_any($user, $rules['reports']), 0, ''],
            ['audit', 'گزارش ممیزی', 'shield', user_can_any($user, $rules['audit']), 0, ''],
            ['settings', 'تنظیمات و اولویت', 'sliders', user_can_any($user, $rules['settings']), 0, ''],
        ],
    ],
];

render_header($pageTitle . ' · مدیریت ناوگان', $user);
?>
<link rel="stylesheet" href="assets/fleet.css?v=<?= e($assetVer) ?>">
<main class="fleet-shell" dir="rtl">
  <aside class="fleet-sidebar fleet-no-print" aria-label="ناوبری مدیریت ناوگان">
    <div class="fleet-side-brand">
      <div class="fleet-side-brand-title">
        <span>مدیریت ناوگان</span>
        <span class="fleet-side-ver">v<?= e($fleetVer) ?></span>
      </div>
      <?php
        $statusDot = $geoConfigured ? '' : ($strictRouting ? 'bad' : 'muted');
        $statusTxt = $geoConfigured ? 'نقشه آفلاین متصل' : ($strictRouting ? 'نقشه قطع (حالت سخت‌گیرانه)' : 'ثبت دستی و ظرفیت‌محور');
      ?>
      <?php if (user_can_any($user, $rules['settings'])): ?>
        <a class="fleet-side-status" href="<?= e(fleet_page_url('settings')) ?>" title="مدیریت وضعیت نقشه و مسیریابی">
          <span class="fleet-dot <?= e($statusDot) ?>"></span>
          <span><?= e($statusTxt) ?></span>
        </a>
      <?php else: ?>
        <span class="fleet-side-status">
          <span class="fleet-dot <?= e($statusDot) ?>"></span>
          <span><?= e($statusTxt) ?></span>
        </span>
      <?php endif; ?>
    </div>

    <?php if (user_can($user, 'fleet.request.create')): ?>
      <a class="button fleet-side-cta" href="<?= e(fleet_page_url('new-request')) ?>">+ ثبت درخواست خودرو</a>
    <?php endif; ?>

    <nav class="fleet-nav" aria-label="منوی بخش‌های ناوگان">
      <?php foreach ($navGroups as $grp):
          $visibleItems = array_values(array_filter($grp['items'], static fn(array $it): bool => (bool) $it[3]));
          if (!$visibleItems) continue;
      ?>
        <div class="fleet-nav-group">
          <div class="fleet-nav-group-title"><?= e($grp['title']) ?></div>
          <?php foreach ($visibleItems as [$slug, $label, $ico, , $badgeCount, $badgeCls]):
              $isActive = $sub === $slug
                  || ($sub === 'request-detail' && $slug === 'requests')
                  || ($sub === 'mission-detail' && $slug === 'missions');
          ?>
            <a class="<?= $isActive ? 'active' : '' ?>" href="<?= e(fleet_page_url($slug)) ?>">
              <span class="fleet-nav-label"><?= $fleetIcon($ico) ?><span><?= e($label) ?></span></span>
              <?php if ($badgeCount > 0): ?><span class="fleet-badge <?= e($badgeCls) ?>"><?= (int) $badgeCount ?></span><?php endif; ?>
            </a>
          <?php endforeach; ?>
        </div>
      <?php endforeach; ?>
      <?php if ($canViewMap && $geoConfigured): ?>
        <div class="fleet-nav-group">
          <a href="fleet-map.php">
            <span class="fleet-nav-label"><?= $fleetIcon('map') ?><span>نقشه آفلاین</span></span>
          </a>
        </div>
      <?php endif; ?>
    </nav>
  </aside>

  <div class="fleet-main">
    <header class="fleet-page-head fleet-no-print">
      <div>
        <h1><?= e($pageTitle) ?></h1>
        <p><?= e($pageDesc) ?></p>
      </div>
      <div class="fleet-page-actions">
        <?php if ($sub === 'drivers' && user_can($user, 'fleet.driver.manage')): ?>
          <button type="button" class="button fleet-btn-sm" data-open-drawer="drawerAddDriver">+ ثبت راننده جدید</button>
        <?php elseif ($sub === 'vehicles' && user_can($user, 'fleet.vehicle.manage')): ?>
          <button type="button" class="button fleet-btn-sm" data-open-drawer="drawerAddVehicle">+ ثبت خودرو جدید</button>
        <?php elseif ($sub === 'destinations' && user_can($user, 'fleet.destination.manage')): ?>
          <button type="button" class="button fleet-btn-sm" data-open-drawer="drawerAddDest">+ ثبت مکان جدید</button>
        <?php elseif ($sub === 'executive-services' && user_can($user, 'fleet.executive_service.manage')): ?>
          <button type="button" class="button fleet-btn-sm" data-open-drawer="drawerAddExec">+ تعریف سرویس جدید</button>
        <?php endif; ?>
        <?php if ($canViewMap && in_array($sub, ['dashboard', 'new-request', 'destinations', 'executive-services'], true)): ?>
          <a class="button secondary fleet-btn-sm" href="<?= $sub === 'executive-services' ? 'fleet-map.php?mode=pick-home' : 'fleet-map.php' ?>"><?= $sub === 'executive-services' ? 'انتخاب منزل روی نقشه' : 'نقشه آفلاین' ?></a>
        <?php endif; ?>
        <?php if ($sub !== 'new-request' && user_can($user, 'fleet.request.create') && in_array($sub, ['dashboard', 'requests', 'request-detail'], true)): ?>
          <a class="button fleet-btn-sm" href="<?= e(fleet_page_url('new-request')) ?>">+ درخواست خودرو</a>
        <?php endif; ?>
      </div>
    </header>

    <?php if (!$geoConfigured && $strictRouting): ?>
      <div class="fleet-alert bad">
        <strong>حالت مسیریابی سخت‌گیرانه فعال است اما سرویس نقشه آفلاین متصل نیست:</strong>
        تا زمان اتصال نقشه، تأیید تخصیص مسدود است. در صورت نیاز می‌توانید از بخش
        <a href="<?= e(fleet_page_url('settings')) ?>">تنظیمات</a>
        حالت ظرفیت‌محور را فعال کنید.
      </div>
    <?php endif; ?>

  <?php if ($sub === 'dashboard'):
      $openReqCount = (int) $pdo->query("SELECT COUNT(*) FROM fleet_requests WHERE status IN ('submitted','approved')")->fetchColumn();
      $activeMissionCount = (int) $pdo->query("SELECT COUNT(*) FROM fleet_missions WHERE status IN ('assigned','in_progress')")->fetchColumn();
      $presentDrivers = (int) $pdo->query("SELECT COUNT(*) FROM fleet_driver_presence p JOIN fleet_drivers d ON d.id=p.driver_id WHERE p.work_date=CURRENT_DATE() AND p.status='present' AND d.is_active=1")->fetchColumn();
      $totalDrivers = (int) $pdo->query("SELECT COUNT(*) FROM fleet_drivers WHERE is_active=1")->fetchColumn();
      $vehActive = (int) $pdo->query("SELECT COUNT(*) FROM fleet_vehicles WHERE is_active=1 AND status='active'")->fetchColumn();
      $vehMaint = (int) $pdo->query("SELECT COUNT(*) FROM fleet_vehicles WHERE is_active=1 AND status='maintenance'")->fetchColumn();
      $vehTotal = (int) $pdo->query("SELECT COUNT(*) FROM fleet_vehicles WHERE is_active=1")->fetchColumn();
      $destCount = (int) $pdo->query("SELECT COUNT(*) FROM fleet_destinations WHERE is_active=1")->fetchColumn();
      $todayExecRuns = (int) $pdo->query("SELECT COUNT(*) FROM fleet_executive_service_runs WHERE service_date=CURRENT_DATE() AND status IN ('planned','in_progress','completed')")->fetchColumn();
      $canManageSetup = user_can_any($user, ['fleet.vehicle.manage', 'fleet.driver.manage', 'fleet.destination.manage']);
      $recentReqs = fleet_request_rows($user, user_can_any($user, ['fleet.request.view_all', 'fleet.request.manage', 'fleet.dispatch.view']) ? 'all' : 'own', '', '', 10);
  ?>
    <section class="fleet-kpis">
      <a class="fleet-kpi kpi-amber" href="<?= e(fleet_page_url(user_can_any($user, $rules['dispatch']) ? 'dispatch' : 'requests')) ?>">
        <span>درخواست‌های در انتظار</span>
        <strong><?= $openReqCount ?></strong>
        <small>نیازمند بررسی و اعزام</small>
      </a>
      <a class="fleet-kpi kpi-blue" href="<?= e(fleet_page_url(user_can_any($user, $rules['missions']) ? 'missions' : 'requests')) ?>">
        <span>مأموریت‌های فعال</span>
        <strong><?= $activeMissionCount ?></strong>
        <small>تخصیص‌یافته یا در حال انجام</small>
      </a>
      <a class="fleet-kpi" href="<?= e(fleet_page_url(user_can_any($user, $rules['drivers']) ? 'drivers' : 'dashboard')) ?>">
        <span>رانندگان حاضر امروز</span>
        <strong><?= $presentDrivers ?> / <?= $totalDrivers ?></strong>
        <small>از کل رانندگان فعال</small>
      </a>
      <a class="fleet-kpi" href="<?= e(fleet_page_url(user_can_any($user, $rules['vehicles']) ? 'vehicles' : 'dashboard')) ?>">
        <span>خودروهای آماده</span>
        <strong><?= $vehActive ?> / <?= $vehTotal ?></strong>
        <small><?= $vehMaint > 0 ? ($vehMaint . ' خودرو در تعمیرات') : 'بدون خودرو در تعمیر' ?></small>
      </a>
      <a class="fleet-kpi kpi-slate" href="<?= e(fleet_page_url(user_can_any($user, $rules['destinations']) ? 'destinations' : 'dashboard')) ?>">
        <span>مکان‌های ثبت‌شده</span>
        <strong><?= $destCount ?></strong>
        <small>سرویس مدیران امروز: <?= $todayExecRuns ?></small>
      </a>
    </section>

    <?php if ($canManageSetup && ($vehTotal === 0 || $totalDrivers === 0)): ?>
      <section class="fleet-onboard">
        <h2>راهنمای راه‌اندازی سریع ناوگان</h2>
        <p>ثبت درخواست خودرو با نشانی دستی همین الان فعال است. برای امکان تخصیص خودرو و راننده، این مراحل را تکمیل کنید:</p>
        <div class="fleet-onboard-steps">
          <div class="fleet-onboard-item <?= $vehTotal > 0 ? 'is-done' : '' ?>">
            <div>
              <strong>۱. ثبت خودروهای ناوگان <?= $vehTotal > 0 ? '✓' : '' ?></strong>
              <span>پلاک، نوع خودرو و ظرفیت مسافر هر خودرو را ثبت کنید (<?= $vehTotal ?> مورد ثبت‌شده).</span>
            </div>
            <?php if (user_can($user, 'fleet.vehicle.manage')): ?>
              <a class="button <?= $vehTotal > 0 ? 'secondary' : '' ?> fleet-btn-sm" href="<?= e(fleet_page_url('vehicles')) ?>"><?= $vehTotal > 0 ? 'مشاهده خودروها' : 'ثبت اولین خودرو' ?></a>
            <?php endif; ?>
          </div>
          <div class="fleet-onboard-item <?= $totalDrivers > 0 ? 'is-done' : '' ?>">
            <div>
              <strong>۲. معرفی رانندگان <?= $totalDrivers > 0 ? '✓' : '' ?></strong>
              <span>کاربر راننده را به خودروی ثابت متصل کرده و حضور روزانه را ثبت کنید (<?= $totalDrivers ?> مورد).</span>
            </div>
            <?php if (user_can($user, 'fleet.driver.manage')): ?>
              <a class="button <?= $totalDrivers > 0 ? 'secondary' : '' ?> fleet-btn-sm" href="<?= e(fleet_page_url('drivers')) ?>"><?= $totalDrivers > 0 ? 'مشاهده رانندگان' : 'ثبت اولین راننده' ?></a>
            <?php endif; ?>
          </div>
          <div class="fleet-onboard-item <?= $destCount > 0 ? 'is-done' : '' ?>">
            <div>
              <strong>۳. مکان‌های پرتکرار (اختیاری) <?= $destCount > 0 ? '✓' : '' ?></strong>
              <span>برای انتخاب سریع‌تر یا کنترل مجوز اماکن محدود، مکان‌های سازمانی را ثبت کنید (<?= $destCount ?> مورد).</span>
            </div>
            <?php if (user_can($user, 'fleet.destination.manage')): ?>
              <a class="button secondary fleet-btn-sm" href="<?= e(fleet_page_url('destinations')) ?>">مدیریت مکان‌ها</a>
            <?php endif; ?>
          </div>
        </div>
      </section>
    <?php endif; ?>

    <section class="fleet-card">
      <div class="fleet-card-head">
        <h2>آخرین درخواست‌های خودرو</h2>
        <a class="button secondary fleet-btn-sm" href="<?= e(fleet_page_url('requests')) ?>">مشاهده همه</a>
      </div>
      <?php if (!$recentReqs): ?>
        <div class="fleet-empty">
          <strong>هنوز درخواست خودرویی ثبت نشده است</strong>
          <p>می‌توانید همین حالا با واردکردن نشانی مبدأ و مقصد، اولین درخواست خود را ثبت کنید.</p>
          <?php if (user_can($user, 'fleet.request.create')): ?>
            <a class="button fleet-btn-sm" href="<?= e(fleet_page_url('new-request')) ?>">+ ثبت درخواست خودرو</a>
          <?php endif; ?>
        </div>
      <?php else: ?>
        <div class="fleet-table-wrap"><table class="fleet-table">
          <thead><tr><th>شماره</th><th>درخواست‌کننده</th><th>مسیر (مبدأ ← مقصد)</th><th>زمان رفت</th><th>مسافر</th><th>فوریت</th><th>وضعیت</th><th></th></tr></thead>
          <tbody>
          <?php foreach ($recentReqs as $r): ?>
            <tr>
              <td class="fleet-mono"><?= e((string) $r['request_no']) ?></td>
              <td><strong><?= e((string) $r['requester_name_snapshot']) ?></strong><?php if (!empty($r['org_unit_name_snapshot'])): ?><br><span class="fleet-muted"><?= e((string) $r['org_unit_name_snapshot']) ?></span><?php endif; ?></td>
              <td><span class="fleet-route-cell"><span><?= e((string) ($r['origin_snapshot'] ?? '—')) ?></span><span class="fleet-sep">←</span><span><?= e((string) ($r['destination_snapshot'] ?? '—')) ?></span></span></td>
              <td class="fleet-mono" dir="ltr" title="<?= e((string) $r['required_at']) ?>"><?= e(fleet_fmt_dt((string) $r['required_at'])) ?></td>
              <td><?= (int) $r['passenger_count'] ?> نفر</td>
              <td><?= e(fleet_label_urgency((string) $r['urgency'])) ?></td>
              <td><span class="fleet-pill <?= e(fleet_status_pill_class((string) $r['status'])) ?>"><?= e(fleet_label_status((string) $r['status'])) ?></span></td>
              <td><a class="button secondary fleet-btn-sm" href="<?= e(fleet_page_url('request-detail', ['id' => (int) $r['id']])) ?>">جزئیات</a></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
      <?php endif; ?>
    </section>

  <?php elseif ($sub === 'new-request'):
      $destinations = $pdo->query("SELECT id, destination_code, title, destination_type, geo_ref, is_restricted FROM fleet_destinations WHERE is_active = 1 ORDER BY destination_type='office' DESC, title ASC")->fetchAll(PDO::FETCH_ASSOC);
      $destByGeo = [];
      foreach ($destinations as $d) {
          $destByGeo[strtolower((string) $d['geo_ref'])] = (string) $d['title'];
      }
      $cleanPrefillText = static function (mixed $raw, int $maxLen = 500): string {
          if (!is_string($raw)) return '';
          $cleaned = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $raw);
          $cleaned = trim(is_string($cleaned) ? $cleaned : $raw);
          return mb_substr($cleaned, 0, $maxLen, 'UTF-8');
      };
      $formatCoordFallback = static function (mixed $rawLat, mixed $rawLng): string {
          $lat = filter_var($rawLat, FILTER_VALIDATE_FLOAT);
          $lng = filter_var($rawLng, FILTER_VALIDATE_FLOAT);
          if ($lat === false || $lng === false || !is_finite((float) $lat) || !is_finite((float) $lng)) return '';
          if ((float) $lat < -90.0 || (float) $lat > 90.0 || (float) $lng < -180.0 || (float) $lng > 180.0) return '';
          return sprintf('مختصات %.5f, %.5f', (float) $lat, (float) $lng);
      };
      $rawOriginGeo = strtolower(trim((string) ($_GET['origin_geo'] ?? '')));
      $rawDestGeo = strtolower(trim((string) ($_GET['dest_geo'] ?? '')));
      $preOrigin = isset($destByGeo[$rawOriginGeo]) ? $rawOriginGeo : '';
      $preDest = isset($destByGeo[$rawDestGeo]) ? $rawDestGeo : '';
      $preOriginTitle = $preOrigin !== '' ? $destByGeo[$preOrigin] : $cleanPrefillText($_GET['origin_label'] ?? '');
      $preDestTitle = $preDest !== '' ? $destByGeo[$preDest] : $cleanPrefillText($_GET['dest_label'] ?? '');
      if ($preOriginTitle === '') {
          $preOriginTitle = $formatCoordFallback($_GET['origin_lat'] ?? null, $_GET['origin_lng'] ?? null);
      }
      if ($preDestTitle === '') {
          $preDestTitle = $formatCoordFallback($_GET['dest_lat'] ?? null, $_GET['dest_lng'] ?? null);
      }
      $rawWpLabels = is_array($_GET['wp'] ?? null) ? array_values($_GET['wp']) : [];
      $rawWpGeos = is_array($_GET['wp_geo'] ?? null) ? array_values($_GET['wp_geo']) : [];
      $preOutWps = [];
      $hasPreOutWp = false;
      for ($wi = 0; $wi < 3; $wi++) {
          $wg = strtolower(trim((string) ($rawWpGeos[$wi] ?? '')));
          $wgMatched = isset($destByGeo[$wg]) ? $wg : '';
          $wt = $wgMatched !== '' ? $destByGeo[$wgMatched] : $cleanPrefillText($rawWpLabels[$wi] ?? '');
          if ($wt !== '' || $wgMatched !== '') $hasPreOutWp = true;
          $preOutWps[$wi + 1] = ['geo' => $wgMatched, 'text' => $wt];
      }
      $prefilledFromMap = ($preOriginTitle !== '' || $preDestTitle !== '' || $hasPreOutWp);
      $defaultReqAt = date('Y-m-d\TH:i', time() + 3600);
  ?>
    <form method="post" action="<?= e(fleet_page_url('new-request')) ?>" id="fleetNewReqForm" class="fleet-steps">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create_request">

      <section class="fleet-step-card">
        <div class="fleet-step-head">
          <span class="fleet-step-num">۱</span>
          <div>
            <h2>مسیر سفر (مبدأ و مقصد)</h2>
            <small>نشانی یا نام مبدأ و مقصد را آزادانه بنویسید؛ انتخاب از مکان‌های ثبت‌شده اختیاری است.</small>
          </div>
        </div>
        <?php if ($prefilledFromMap): ?>
          <div class="fleet-alert info" style="margin:0 0 12px">اطلاعات مبدأ و مقصد<?= $hasPreOutWp ? ' و توقف‌های بین‌راهی' : '' ?> از نقشه آفلاین در فیلدهای زیر درج شد؛ در صورت نیاز می‌توانید عنوان آن‌ها را ویرایش کنید.</div>
        <?php endif; ?>

        <div class="fleet-route-grid">
          <div class="fleet-route-box">
            <div class="fleet-route-box-title">
              <span>مبدأ حرکت</span>
              <span class="fleet-pill soft">الزامی</span>
            </div>
            <div class="fleet-field">
              <label for="fOriginLabel">نام یا نشانی مبدأ *</label>
              <input id="fOriginLabel" name="origin" value="<?= e($preOriginTitle) ?>" maxlength="500" required placeholder="مثلاً ساختمان مرکزی، درب اصلی">
            </div>
            <?php if ($destinations): ?>
              <div class="fleet-field">
                <label for="fOriginGeo">انتخاب سریع از مکان‌های ثبت‌شده (اختیاری)</label>
                <select id="fOriginGeo" name="origin_geo_ref" data-place-target="fOriginLabel">
                  <option value="">— واردکردن دستی نشانی —</option>
                  <?php foreach ($destinations as $d): $g = strtolower((string) $d['geo_ref']); ?>
                    <option value="<?= e($g) ?>" data-title="<?= e((string) $d['title']) ?>" <?= $preOrigin === $g ? 'selected' : '' ?>><?= e($d['title'] . ' (' . $d['destination_code'] . ')') ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
            <?php else: ?>
              <input type="hidden" name="origin_geo_ref" value="">
            <?php endif; ?>
          </div>

          <div class="fleet-route-arrow" aria-hidden="true">←</div>

          <div class="fleet-route-box">
            <div class="fleet-route-box-title">
              <span>مقصد نهایی</span>
              <span class="fleet-pill soft">الزامی</span>
            </div>
            <div class="fleet-field">
              <label for="fDestLabel">نام یا نشانی مقصد *</label>
              <input id="fDestLabel" name="destination" value="<?= e($preDestTitle) ?>" maxlength="500" required placeholder="مثلاً اداره کل استان، خیابان ولیعصر">
            </div>
            <?php if ($destinations): ?>
              <div class="fleet-field">
                <label for="fDestGeo">انتخاب سریع از مکان‌های ثبت‌شده (اختیاری)</label>
                <select id="fDestGeo" name="destination_geo_ref" data-place-target="fDestLabel">
                  <option value="">— واردکردن دستی نشانی —</option>
                  <?php foreach ($destinations as $d): $g = strtolower((string) $d['geo_ref']); ?>
                    <option value="<?= e($g) ?>" data-title="<?= e((string) $d['title']) ?>" <?= $preDest === $g ? 'selected' : '' ?>><?= e($d['title'] . ' (' . $d['destination_code'] . ')' . ((int) $d['is_restricted'] === 1 ? ' [نیازمند مجوز]' : '')) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
            <?php else: ?>
              <input type="hidden" name="destination_geo_ref" value="">
            <?php endif; ?>
          </div>
        </div>

        <details class="fleet-details" style="margin-top:14px"<?= $hasPreOutWp ? ' open' : '' ?>>
          <summary>+ افزودن توقف‌های بین‌راهی (اختیاری — تا ۳ توقف در رفت و ۳ توقف در برگشت)</summary>
          <div class="fleet-details-box">
            <div class="fleet-grid-even-2">
              <div>
                <h3 style="margin-top:0">توقف‌های مسیر رفت</h3>
                <?php for ($w = 1; $w <= 3; $w++): $pw = $preOutWps[$w]; ?>
                  <div class="fleet-field" style="margin-bottom:10px">
                    <label for="fOutWpTxt<?= $w ?>">توقف رفت <?= $w ?></label>
                    <div class="<?= $destinations ? 'fleet-wp-row' : '' ?>">
                      <input id="fOutWpTxt<?= $w ?>" name="outbound_waypoint_texts[]" value="<?= e($pw['text']) ?>" maxlength="500" placeholder="نام یا نشانی توقف (اختیاری)">
                      <?php if ($destinations): ?>
                        <select name="outbound_waypoints[]" data-place-target="fOutWpTxt<?= $w ?>" aria-label="انتخاب مکان برای توقف رفت <?= $w ?>">
                          <option value="">دستی / بدون انتخاب</option>
                          <?php foreach ($destinations as $d): $dg = strtolower((string) $d['geo_ref']); ?>
                            <option value="<?= e($dg) ?>" data-title="<?= e((string) $d['title']) ?>" <?= $pw['geo'] === $dg ? 'selected' : '' ?>><?= e($d['title']) ?></option>
                          <?php endforeach; ?>
                        </select>
                      <?php else: ?>
                        <input type="hidden" name="outbound_waypoints[]" value="">
                      <?php endif; ?>
                    </div>
                  </div>
                <?php endfor; ?>
              </div>
              <div>
                <h3 style="margin-top:0">توقف‌های مسیر برگشت</h3>
                <?php for ($w = 1; $w <= 3; $w++): ?>
                  <div class="fleet-field" style="margin-bottom:10px">
                    <label for="fRetWpTxt<?= $w ?>">توقف برگشت <?= $w ?></label>
                    <div class="<?= $destinations ? 'fleet-wp-row' : '' ?>">
                      <input id="fRetWpTxt<?= $w ?>" name="return_waypoint_texts[]" maxlength="500" placeholder="فقط در سفر رفت‌وبرگشت">
                      <?php if ($destinations): ?>
                        <select name="return_waypoints[]" data-place-target="fRetWpTxt<?= $w ?>" aria-label="انتخاب مکان برای توقف برگشت <?= $w ?>">
                          <option value="">دستی / بدون انتخاب</option>
                          <?php foreach ($destinations as $d): ?>
                            <option value="<?= e(strtolower((string) $d['geo_ref'])) ?>" data-title="<?= e((string) $d['title']) ?>"><?= e($d['title']) ?></option>
                          <?php endforeach; ?>
                        </select>
                      <?php else: ?>
                        <input type="hidden" name="return_waypoints[]" value="">
                      <?php endif; ?>
                    </div>
                  </div>
                <?php endfor; ?>
              </div>
            </div>
          </div>
        </details>
      </section>

      <section class="fleet-step-card">
        <div class="fleet-step-head">
          <span class="fleet-step-num">۲</span>
          <div>
            <h2>زمان حرکت و نوع سفر</h2>
            <small>تاریخ شمسی و ساعت حرکت را مشخص کنید.</small>
          </div>
        </div>
        <div class="fleet-grid-even-2">
          <div class="fleet-field">
            <label for="fReqAt">تاریخ و ساعت رفت *</label>
            <?= fleet_dt_picker_html('required_at', $defaultReqAt, true, 'fReqAt') ?>
            <span class="fleet-hint">حداقل زمان مورد نیاز برای هماهنگی راننده را در نظر بگیرید.</span>
          </div>
          <div class="fleet-field fleet-return-box">
            <label for="fRetAt">تاریخ و ساعت بازگشت</label>
            <?= fleet_dt_picker_html('return_at', null, false, 'fRetAt') ?>
            <label class="fleet-check"><input type="checkbox" name="return_required" value="1" id="fRetCheck"> این سفر رفت‌وبرگشت است</label>
          </div>
        </div>
        <?php if (user_can($user, 'fleet.request.urgency_override')): ?>
          <div class="fleet-field" style="margin-top:14px;max-width:300px">
            <label for="fUrgency">درجه فوریت</label>
            <select id="fUrgency" name="urgency">
              <option value="normal">عادی</option>
              <option value="urgent">فوری</option>
              <option value="critical">بحرانی</option>
            </select>
          </div>
        <?php endif; ?>
      </section>

      <section class="fleet-step-card">
        <div class="fleet-step-head">
          <span class="fleet-step-num">۳</span>
          <div>
            <h2>شرح سفر و مسافران</h2>
            <small>موضوع مأموریت و فهرست همراهان (در صورت وجود) را وارد کنید.</small>
          </div>
        </div>
        <div class="fleet-grid-even-2">
          <div class="fleet-field">
            <label for="fPurpose">علت / شرح سفر *</label>
            <textarea id="fPurpose" name="purpose" rows="3" maxlength="500" required placeholder="مثلاً شرکت در جلسهٔ هماهنگی فنی یا تحویل مدارک"></textarea>
          </div>
          <div class="fleet-field">
            <label for="fPassengers">نام مسافران (هر نفر در یک خط)</label>
            <textarea id="fPassengers" name="passengers" rows="3" placeholder="<?= e((string) ($user['full_name'] ?? '')) ?>"></textarea>
            <span class="fleet-hint">اگر خالی بماند، نام خودتان به‌عنوان تنها مسافر ثبت می‌شود (حداکثر ۳۰ نفر).</span>
          </div>
        </div>
      </section>

      <div class="fleet-submit-bar">
        <span class="fleet-muted">پس از ثبت، درخواست در صف اعزام ناوگان قرار می‌گیرد و تا پیش از تخصیص قابل ویرایش است.</span>
        <div class="fleet-inline">
          <a class="button secondary" href="<?= e(fleet_page_url('requests')) ?>">انصراف</a>
          <button class="button" type="submit">ثبت درخواست خودرو</button>
        </div>
      </div>
    </form>

  <?php elseif ($sub === 'requests'):
      $canSeeAll = user_can_any($user, ['fleet.request.view_all', 'fleet.request.manage', 'fleet.dispatch.view']);
      $view = ($canSeeAll && (string) ($_GET['view'] ?? 'all') === 'all') ? 'all' : 'own';
      $statusFilter = trim((string) ($_GET['status'] ?? ''));
      $searchQ = trim((string) ($_GET['q'] ?? ''));
      $rows = fleet_request_rows($user, $view, $statusFilter, $searchQ, 250);
      $canManageReq = user_can($user, 'fleet.request.manage');
      $canCancelOwn = user_can($user, 'fleet.request.cancel_own');
  ?>
    <section class="fleet-card">
      <div class="fleet-card-head">
        <h2>فهرست درخواست‌های خودرو (<?= count($rows) ?><?= count($rows) >= 250 ? '+' : '' ?>)</h2>
        <div class="fleet-inline">
          <?php if ($canSeeAll): ?>
            <a class="button <?= $view === 'all' ? '' : 'secondary' ?> fleet-btn-sm" href="<?= e(fleet_page_url('requests', ['view' => 'all'])) ?>">همه درخواست‌ها</a>
            <a class="button <?= $view === 'own' ? '' : 'secondary' ?> fleet-btn-sm" href="<?= e(fleet_page_url('requests', ['view' => 'own'])) ?>">درخواست‌های من</a>
          <?php endif; ?>
          <form method="get" class="fleet-inline">
            <input type="hidden" name="page" value="requests">
            <input type="hidden" name="view" value="<?= e($view) ?>">
            <input type="search" name="q" value="<?= e($searchQ) ?>" placeholder="جست‌وجو شماره، نام، مقصد...">
            <select name="status" data-auto-submit="1">
              <option value="">همه وضعیت‌ها</option>
              <?php foreach (['submitted','approved','assigned','in_progress','completed','cancelled'] as $st): ?>
                <option value="<?= e($st) ?>" <?= $statusFilter === $st ? 'selected' : '' ?>><?= e(fleet_label_status($st)) ?></option>
              <?php endforeach; ?>
            </select>
            <button class="button secondary fleet-btn-sm" type="submit">جست‌وجو</button>
          </form>
        </div>
      </div>
      <?php if (!$rows): ?>
        <p class="fleet-muted">درخواستی مطابق این فیلتر یافت نشد.</p>
      <?php else: ?>
        <div class="fleet-table-wrap"><table class="fleet-table">
          <thead><tr><th>شماره</th><th>درخواست‌کننده</th><th>اولویت</th><th>مسیر (مبدأ ← مقصد)</th><th>زمان رفت</th><th>مسافر</th><th>وضعیت</th><th>عملیات</th></tr></thead>
          <tbody>
          <?php foreach ($rows as $r):
              $isOwn = (int) $r['requester_user_id'] === (int) $user['id'];
              $canCancel = in_array((string) $r['status'], ['submitted','approved'], true) && (($isOwn && $canCancelOwn) || $canManageReq);
          ?>
            <tr>
              <td class="fleet-mono"><?= e((string) $r['request_no']) ?></td>
              <td><?= e((string) $r['requester_name_snapshot']) ?><br><span class="fleet-muted"><?= e((string) ($r['org_unit_name_snapshot'] ?? '')) ?></span></td>
              <td class="fleet-mono"><?= (int) $r['priority_snapshot'] ?><br><span class="fleet-muted"><?= e(fleet_label_urgency((string) $r['urgency'])) ?></span></td>
              <td><span class="fleet-route-cell"><span><?= e((string) ($r['origin_snapshot'] ?? '—')) ?></span><span class="fleet-sep">←</span><span><?= e((string) ($r['destination_snapshot'] ?? '—')) ?></span></span><?php if ((int) $r['return_required'] === 1): ?> <span class="fleet-pill info">رفت‌وبرگشت</span><?php endif; ?></td>
              <td class="fleet-mono" dir="ltr" title="<?= e((string) $r['required_at']) ?>"><?= e(fleet_fmt_dt((string) $r['required_at'])) ?></td>
              <td><?= (int) $r['passenger_count'] ?></td>
              <td><span class="fleet-pill <?= e(fleet_status_pill_class((string) $r['status'])) ?>"><?= e(fleet_label_status((string) $r['status'])) ?></span></td>
              <td>
                <div class="fleet-inline">
                  <a class="button secondary fleet-btn-sm" href="<?= e(fleet_page_url('request-detail', ['id' => (int) $r['id']])) ?>">جزئیات / ویرایش</a>
                  <?php if ($canCancel): ?>
                    <form method="post" class="fleet-inline" data-confirm="آیا از لغو این درخواست مطمئن هستید؟">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="cancel_request">
                      <input type="hidden" name="request_id" value="<?= (int) $r['id'] ?>">
                      <input type="text" name="reason" required placeholder="علت لغو" maxlength="200">
                      <button class="button fleet-btn-sm fleet-btn-danger" type="submit">لغو</button>
                    </form>
                  <?php endif; ?>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
      <?php endif; ?>
    </section>

  <?php elseif ($sub === 'request-detail'):
      $reqId = (int) ($_GET['id'] ?? 0);
      $detail = null;
      try { $detail = fleet_request_detail($user, $reqId); } catch (Throwable $de) { echo '<div class="fleet-alert bad">' . e($de->getMessage()) . '</div>'; }
      if (!$detail):
  ?>
      <div class="fleet-alert warn">درخواست موردنظر یافت نشد. <a href="<?= e(fleet_page_url('requests')) ?>">بازگشت به فهرست</a></div>
  <?php else:
      $r = $detail['request'];
      $isOwn = (int) $r['requester_user_id'] === (int) $user['id'];
      $canEdit = in_array((string) $r['status'], ['submitted','approved'], true) && (($isOwn && user_can($user, 'fleet.request.create')) || user_can($user, 'fleet.request.manage'));
      $destinations = $canEdit ? $pdo->query("SELECT id, destination_code, title, geo_ref FROM fleet_destinations WHERE is_active = 1 ORDER BY title ASC")->fetchAll(PDO::FETCH_ASSOC) : [];
      $firstPickup = null;
      $firstDropoff = null;
      foreach ($detail['stops'] as $st) {
          if ($st['stop_type'] === 'pickup' && $firstPickup === null) $firstPickup = $st;
          if ($st['stop_type'] === 'dropoff' && $firstDropoff === null) $firstDropoff = $st;
      }
  ?>
    <section class="fleet-card">
      <div class="fleet-card-head">
        <h2>جزئیات درخواست <span class="fleet-mono"><?= e((string) $r['request_no']) ?></span> <span class="fleet-pill <?= e(fleet_status_pill_class((string) $r['status'])) ?>"><?= e(fleet_label_status((string) $r['status'])) ?></span></h2>
        <div class="fleet-inline">
          <?php if (in_array((string) $r['status'], ['submitted','approved'], true) && user_can($user, 'fleet.dispatch.assign')): ?>
            <form method="post" class="fleet-inline">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="suggest_request">
              <input type="hidden" name="request_id" value="<?= (int) $r['id'] ?>">
              <button class="button fleet-btn-sm" type="submit">تولید پیشنهاد تخصیص</button>
            </form>
          <?php endif; ?>
          <a class="button secondary fleet-btn-sm" href="<?= e(fleet_page_url('requests')) ?>">بازگشت</a>
        </div>
      </div>
      <div class="fleet-grid">
        <div><span class="fleet-muted">درخواست‌کننده</span><br><strong><?= e((string) $r['requester_name_snapshot']) ?></strong></div>
        <div><span class="fleet-muted">واحد سازمانی</span><br><strong><?= e((string) ($r['org_unit_name_snapshot'] ?? '—')) ?></strong></div>
        <div><span class="fleet-muted">فوریت / امتیاز اولویت</span><br><strong><?= e(fleet_label_urgency((string) $r['urgency'])) ?> (<?= (int) $r['priority_snapshot'] ?>)</strong></div>
        <div><span class="fleet-muted">زمان رفت</span><br><strong class="fleet-mono" dir="ltr" title="<?= e((string) $r['required_at']) ?>"><?= e(fleet_fmt_dt((string) $r['required_at'])) ?></strong></div>
        <div><span class="fleet-muted">رفت‌وبرگشت</span><br><strong><?= (int) $r['return_required'] === 1 ? ('بله — ' . e(fleet_fmt_dt($r['return_at'] ?? null))) : 'خیر (یک‌طرفه)' ?></strong></div>
        <div><span class="fleet-muted">تعداد مسافر</span><br><strong><?= (int) $r['passenger_count'] ?> نفر</strong></div>
      </div>
      <p style="margin-top:12px"><strong>شرح سفر:</strong> <?= e((string) $r['purpose']) ?></p>
      <?php if (!empty($r['cancel_reason'])): ?><div class="fleet-alert bad"><strong>علت لغو:</strong> <?= e((string) $r['cancel_reason']) ?></div><?php endif; ?>

      <div class="fleet-grid-2" style="margin-top:14px">
        <div>
          <h3>توقف‌های مسیر</h3>
          <ol class="fleet-stop-list">
            <?php foreach ($detail['stops'] as $st): ?>
              <li><span><strong>#<?= (int) $st['sequence_no'] ?></strong> <?= e(fleet_label_stop_type((string) $st['stop_type'])) ?>: <?= e((string) ($st['notes'] ?? '—')) ?></span><span class="fleet-muted fleet-mono"><?= e((string) ($st['target_at'] ?? '')) ?></span></li>
            <?php endforeach; ?>
          </ol>
        </div>
        <div>
          <h3>مسافران (<?= count($detail['passengers']) ?>)</h3>
          <ul class="fleet-stop-list">
            <?php foreach ($detail['passengers'] as $p): ?>
              <li><span><?= e((string) $p['full_name_snapshot']) ?></span><span class="fleet-pill <?= e(fleet_status_pill_class((string) $p['status'])) ?>"><?= e(fleet_label_status((string) $p['status'])) ?></span></li>
            <?php endforeach; ?>
          </ul>
        </div>
      </div>

      <?php if ($detail['missions']): ?>
        <h3>مأموریت‌ها و سوابق تخصیص</h3>
        <div class="fleet-table-wrap"><table class="fleet-table">
          <thead><tr><th>شماره مأموریت</th><th>وضعیت پیوند</th><th>وضعیت مأموریت</th><th>وضعیت تخصیص</th><th>راننده</th><th>خودرو</th></tr></thead>
          <tbody>
          <?php foreach ($detail['missions'] as $m): ?>
            <tr>
              <td class="fleet-mono">
                <?php if (user_can_any($user, $rules['mission-detail'])): ?>
                  <a href="<?= e(fleet_page_url('mission-detail', ['id' => (int) $m['id']])) ?>"><?= e((string) $m['mission_no']) ?></a>
                <?php else: ?>
                  <?= e((string) $m['mission_no']) ?>
                <?php endif; ?>
              </td>
              <td><?= e(fleet_label_status((string) $m['link_status'])) ?></td>
              <td><span class="fleet-pill <?= e(fleet_status_pill_class((string) $m['mission_status'])) ?>"><?= e(fleet_label_status((string) $m['mission_status'])) ?></span></td>
              <td><?= $m['assignment_status'] ? ('<span class="fleet-pill ' . e(fleet_status_pill_class((string) $m['assignment_status'])) . '">' . e(fleet_label_status((string) $m['assignment_status'])) . '</span>') : '—' ?></td>
              <td><?= e((string) ($m['driver_name'] ?? '—')) ?></td>
              <td><?= e(trim((string) (($m['vehicle_code'] ?? '') . ' ' . ($m['plate_number'] ?? ''))) ?: '—') ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
      <?php endif; ?>

      <?php if ($canEdit):
          $editOutWps = [];
          $editRetWps = [];
          $inRetWp = false;
          foreach ($detail['stops'] as $stWp) {
              if ($stWp['stop_type'] === 'dropoff' && !$inRetWp) {
                  $inRetWp = true;
                  continue;
              }
              if ($stWp['stop_type'] !== 'waypoint') continue;
              if ($inRetWp) $editRetWps[] = $stWp;
              else $editOutWps[] = $stWp;
          }
          $destByGeo = [];
          foreach ($destinations as $dItem) {
              $destByGeo[strtolower((string) $dItem['geo_ref'])] = (string) $dItem['title'];
          }
          $hasEditWps = ($editOutWps !== [] || $editRetWps !== []);
      ?>
        <details class="fleet-drawer" style="margin-top:14px">
          <summary>ویرایش این درخواست (پیش از تخصیص)</summary>
          <form method="post" class="fleet-drawer-body" data-confirm="تغییرات ذخیره شود؟ پیشنهادهای باز قبلی لغو خواهند شد.">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="update_request">
            <input type="hidden" name="request_id" value="<?= (int) $r['id'] ?>">
            <input type="hidden" name="waypoints_submitted" value="1">
            <div class="fleet-grid-even-2">
              <div class="fleet-field"><label for="fEditOrigin">نشانی / عنوان مبدأ *</label><input id="fEditOrigin" name="origin" value="<?= e((string) ($firstPickup['notes'] ?? '')) ?>" required></div>
              <div class="fleet-field"><label for="fEditDest">نشانی / عنوان مقصد *</label><input id="fEditDest" name="destination" value="<?= e((string) ($firstDropoff['notes'] ?? '')) ?>" required></div>
              <?php if ($destinations): ?>
              <div class="fleet-field"><label>مکان ثبت‌شده مبدأ (اختیاری)</label><select name="origin_geo_ref" data-place-target="fEditOrigin">
                <option value="">— نشانی دستی —</option>
                <?php foreach ($destinations as $d): $g = strtolower((string) $d['geo_ref']); ?>
                  <option value="<?= e($g) ?>" data-title="<?= e((string) $d['title']) ?>" <?= strtolower((string) ($firstPickup['geo_ref'] ?? '')) === $g ? 'selected' : '' ?>><?= e($d['title']) ?></option>
                <?php endforeach; ?>
              </select></div>
              <div class="fleet-field"><label>مکان ثبت‌شده مقصد (اختیاری)</label><select name="destination_geo_ref" data-place-target="fEditDest">
                <option value="">— نشانی دستی —</option>
                <?php foreach ($destinations as $d): $g = strtolower((string) $d['geo_ref']); ?>
                  <option value="<?= e($g) ?>" data-title="<?= e((string) $d['title']) ?>" <?= strtolower((string) ($firstDropoff['geo_ref'] ?? '')) === $g ? 'selected' : '' ?>><?= e($d['title']) ?></option>
                <?php endforeach; ?>
              </select></div>
              <?php else: ?>
                <input type="hidden" name="origin_geo_ref" value="">
                <input type="hidden" name="destination_geo_ref" value="">
              <?php endif; ?>
              <div class="fleet-field"><label>زمان رفت (شمسی)</label><?= fleet_dt_picker_html('required_at', (string) $r['required_at'], true) ?></div>
              <div class="fleet-field fleet-return-box"><label>زمان برگشت (شمسی)</label><?= fleet_dt_picker_html('return_at', $r['return_at'] ?? null, false) ?><label class="fleet-check"><input type="checkbox" name="return_required" value="1" <?= (int) $r['return_required'] === 1 ? 'checked' : '' ?>> رفت‌وبرگشت</label></div>
              <?php if (user_can($user, 'fleet.request.urgency_override')): ?>
              <div class="fleet-field"><label>فوریت</label><select name="urgency">
                <?php foreach (['normal','urgent','critical'] as $ug): ?><option value="<?= e($ug) ?>" <?= $r['urgency'] === $ug ? 'selected' : '' ?>><?= e(fleet_label_urgency($ug)) ?></option><?php endforeach; ?>
              </select></div>
              <?php endif; ?>
              <div class="fleet-field"><label>علت ویرایش</label><input name="edit_reason" placeholder="اختیاری" maxlength="400"></div>
            </div>
            <details class="fleet-drawer" style="margin-top:12px"<?= $hasEditWps ? ' open' : '' ?>>
              <summary>توقف‌های میانی رفت و برگشت (اختیاری — حداکثر ۳ مورد در هر مسیر<?= $hasEditWps ? (' · فعلی: ' . (count($editOutWps) + count($editRetWps))) : '' ?>)</summary>
              <div class="fleet-drawer-body">
                <div class="fleet-grid-3">
                  <?php for ($wi = 0; $wi < 3; $wi++):
                      $wItem = $editOutWps[$wi] ?? null;
                      $wGeo = strtolower(trim((string) ($wItem['geo_ref'] ?? '')));
                      $wNote = (string) ($wItem['notes'] ?? '');
                      $wInputId = 'fEditOutWp' . ($wi + 1);
                  ?>
                    <div class="fleet-field">
                      <label for="<?= e($wInputId) ?>">توقف رفت <?= $wi + 1 ?></label>
                      <input id="<?= e($wInputId) ?>" name="outbound_waypoint_texts[]" value="<?= e($wNote) ?>" placeholder="نشانی دستی یا انتخاب از فهرست" maxlength="400">
                      <?php if ($destinations || $wGeo !== ''): ?>
                        <select name="outbound_waypoints[]" data-place-target="<?= e($wInputId) ?>" style="margin-top:4px">
                          <option value="">— بدون مکان ثبت‌شده —</option>
                          <?php if ($wGeo !== '' && !isset($destByGeo[$wGeo])): ?>
                            <option value="<?= e($wGeo) ?>" data-title="<?= e($wNote) ?>" selected><?= e($wNote !== '' ? ($wNote . ' (نقطه نقشه)') : $wGeo) ?></option>
                          <?php endif; ?>
                          <?php foreach ($destinations as $d): $dg = strtolower((string) $d['geo_ref']); ?>
                            <option value="<?= e($dg) ?>" data-title="<?= e((string) $d['title']) ?>" <?= $wGeo === $dg ? 'selected' : '' ?>><?= e($d['title']) ?></option>
                          <?php endforeach; ?>
                        </select>
                      <?php else: ?>
                        <input type="hidden" name="outbound_waypoints[]" value="">
                      <?php endif; ?>
                    </div>
                  <?php endfor; ?>
                </div>
                <div class="fleet-grid-3" style="margin-top:10px">
                  <?php for ($wi = 0; $wi < 3; $wi++):
                      $wItem = $editRetWps[$wi] ?? null;
                      $wGeo = strtolower(trim((string) ($wItem['geo_ref'] ?? '')));
                      $wNote = (string) ($wItem['notes'] ?? '');
                      $wInputId = 'fEditRetWp' . ($wi + 1);
                  ?>
                    <div class="fleet-field">
                      <label for="<?= e($wInputId) ?>">توقف برگشت <?= $wi + 1 ?></label>
                      <input id="<?= e($wInputId) ?>" name="return_waypoint_texts[]" value="<?= e($wNote) ?>" placeholder="فقط برای سفر رفت‌وبرگشت" maxlength="400">
                      <?php if ($destinations || $wGeo !== ''): ?>
                        <select name="return_waypoints[]" data-place-target="<?= e($wInputId) ?>" style="margin-top:4px">
                          <option value="">— بدون مکان ثبت‌شده —</option>
                          <?php if ($wGeo !== '' && !isset($destByGeo[$wGeo])): ?>
                            <option value="<?= e($wGeo) ?>" data-title="<?= e($wNote) ?>" selected><?= e($wNote !== '' ? ($wNote . ' (نقطه نقشه)') : $wGeo) ?></option>
                          <?php endif; ?>
                          <?php foreach ($destinations as $d): $dg = strtolower((string) $d['geo_ref']); ?>
                            <option value="<?= e($dg) ?>" data-title="<?= e((string) $d['title']) ?>" <?= $wGeo === $dg ? 'selected' : '' ?>><?= e($d['title']) ?></option>
                          <?php endforeach; ?>
                        </select>
                      <?php else: ?>
                        <input type="hidden" name="return_waypoints[]" value="">
                      <?php endif; ?>
                    </div>
                  <?php endfor; ?>
                </div>
              </div>
            </details>
            <div class="fleet-grid-even-2" style="margin-top:12px">
              <div class="fleet-field"><label>شرح سفر</label><textarea name="purpose" rows="2" required><?= e((string) $r['purpose']) ?></textarea></div>
              <div class="fleet-field"><label>مسافران (هر نفر در یک خط)</label><textarea name="passengers" rows="2"><?= e(implode("\n", array_column($detail['passengers'], 'full_name_snapshot'))) ?></textarea></div>
            </div>
            <button class="button fleet-btn-sm" type="submit" style="margin-top:12px">ذخیره ویرایش</button>
          </form>
        </details>
      <?php endif; ?>

      <h3>تاریخچه رویدادها</h3>
      <div class="fleet-table-wrap"><table class="fleet-table">
        <thead><tr><th>زمان</th><th>رویداد</th><th>کاربر</th><th>تغییر وضعیت</th><th>توضیح</th></tr></thead>
        <tbody>
        <?php foreach ($detail['events'] as $ev): ?>
          <tr>
            <td class="fleet-mono" dir="ltr" title="<?= e((string) $ev['created_at']) ?>"><?= e(fleet_fmt_dt((string) $ev['created_at'])) ?></td>
            <td><?= e(fleet_label_event_code((string) $ev['event_code'])) ?></td>
            <td><?= e((string) ($ev['actor_name'] ?? 'سیستم')) ?></td>
            <td><?= e($ev['from_status'] ? fleet_label_status((string) $ev['from_status']) : '—') ?> ← <?= e($ev['to_status'] ? fleet_label_status((string) $ev['to_status']) : '—') ?></td>
            <td><?= e((string) ($ev['reason'] ?? '—')) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </section>
  <?php endif; ?>

  <?php elseif ($sub === 'dispatch'):
      $queue = $pdo->query("SELECT r.*, (SELECT s.notes FROM fleet_request_stops s WHERE s.request_id=r.id AND s.stop_type='pickup' ORDER BY s.sequence_no LIMIT 1) AS origin_snapshot, (SELECT s.notes FROM fleet_request_stops s WHERE s.request_id=r.id AND s.stop_type='dropoff' ORDER BY s.sequence_no LIMIT 1) AS destination_snapshot FROM fleet_requests r WHERE r.status IN ('submitted','approved') ORDER BY r.priority_snapshot ASC, r.required_at ASC, r.id ASC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
      $canAssign = user_can($user, 'fleet.dispatch.assign');
      $canApprove = user_can($user, 'fleet.dispatch.approve');
      $approvedAssignments = $pdo->query("SELECT a.id AS assignment_id, a.starts_at, a.ends_at, m.mission_no, u.full_name AS driver_name, v.plate_number, p.status AS presence_status FROM fleet_assignments a JOIN fleet_mission_legs l ON l.id=a.mission_leg_id JOIN fleet_missions m ON m.id=l.mission_id JOIN fleet_drivers d ON d.id=a.driver_id JOIN users u ON u.id=d.user_id JOIN fleet_vehicles v ON v.id=a.vehicle_id LEFT JOIN fleet_driver_presence p ON p.driver_id=d.id AND p.work_date=DATE(a.starts_at) WHERE a.status='approved' AND m.status IN ('assigned','in_progress') ORDER BY a.starts_at ASC LIMIT 80")->fetchAll(PDO::FETCH_ASSOC);
      $replMap = ($canAssign && $canApprove && $approvedAssignments)
          ? fleet_batch_replacement_candidates($user, array_column($approvedAssignments, 'assignment_id'))
          : [];
      $transferRows = $pdo->query("SELECT DISTINCT i.id AS itinerary_id, i.passenger_id, i.request_id, i.dropoff_mission_stop_id, dropoff_stop.geo_ref AS final_destination_geo_ref, p.full_name_snapshot, r.request_no, m.id AS mission_id, m.mission_no, a.id AS assignment_id, a.driver_id AS from_driver_id, u.full_name AS from_driver_name, handover_stop.id AS handover_stop_id, handover_stop.sequence_no AS handover_sequence_no, handover_stop.geo_ref AS handover_geo_ref, handover_stop.note AS handover_note FROM fleet_passenger_itinerary i JOIN fleet_request_passengers p ON p.id=i.passenger_id AND p.request_id=i.request_id JOIN fleet_requests r ON r.id=i.request_id JOIN fleet_mission_legs l ON l.id=i.mission_leg_id JOIN fleet_missions m ON m.id=l.mission_id JOIN fleet_assignments a ON a.mission_leg_id=l.id JOIN fleet_drivers d ON d.id=a.driver_id JOIN users u ON u.id=d.user_id JOIN fleet_mission_stops pickup_stop ON pickup_stop.id=i.pickup_mission_stop_id JOIN fleet_mission_stops dropoff_stop ON dropoff_stop.id=i.dropoff_mission_stop_id JOIN fleet_mission_stops handover_stop ON handover_stop.mission_leg_id=l.id AND handover_stop.stop_type='waypoint' AND handover_stop.sequence_no>pickup_stop.sequence_no AND handover_stop.sequence_no<dropoff_stop.sequence_no WHERE i.status='boarded' AND a.status='started' AND m.status='in_progress' AND handover_stop.status NOT IN ('completed','skipped') AND NOT EXISTS (SELECT 1 FROM fleet_passenger_transfers t WHERE t.from_itinerary_id=i.id AND t.status IN ('pending','confirmed')) ORDER BY assignment_id, handover_sequence_no, itinerary_id")->fetchAll(PDO::FETCH_ASSOC);
      $pendingTransfers = $pdo->query("SELECT t.id, t.transferred_at, t.reason, t.passenger_condition, t.from_driver_confirmed_at, t.to_driver_confirmed_at, p.full_name_snapshot, m.mission_no, fu.full_name AS from_driver_name, tu.full_name AS to_driver_name FROM fleet_passenger_transfers t JOIN fleet_request_passengers p ON p.id=t.passenger_id JOIN fleet_mission_legs fl ON fl.id=t.from_mission_leg_id JOIN fleet_missions m ON m.id=fl.mission_id JOIN fleet_assignments fa ON fa.id=t.from_assignment_id JOIN fleet_drivers fd ON fd.id=fa.driver_id JOIN users fu ON fu.id=fd.user_id JOIN fleet_assignments ta ON ta.id=t.to_assignment_id JOIN fleet_drivers td ON td.id=ta.driver_id JOIN users tu ON tu.id=td.user_id WHERE t.status='pending' ORDER BY t.transferred_at")->fetchAll(PDO::FETCH_ASSOC);
      $activeDrivers = $pdo->query("SELECT d.id, d.default_vehicle_id, u.full_name, v.vehicle_code, v.plate_number, v.operational_capacity FROM fleet_drivers d JOIN users u ON u.id=d.user_id JOIN fleet_vehicles v ON v.id=d.default_vehicle_id WHERE d.is_active=1 AND u.is_active=1 AND v.is_active=1 AND v.status='active' ORDER BY u.full_name")->fetchAll(PDO::FETCH_ASSOC);
  ?>
    <div class="fleet-tabs fleet-no-print" data-fleet-tabs="1" role="tablist" aria-label="بخش‌های صف اعزام">
      <button type="button" class="fleet-tab-btn active" role="tab" aria-selected="true" data-fleet-tab="queue">
        <span>صف انتظار</span>
        <?php if ($queue): ?><span class="fleet-badge warn"><?= count($queue) ?></span><?php endif; ?>
      </button>
      <button type="button" class="fleet-tab-btn" role="tab" aria-selected="false" data-fleet-tab="replace">
        <span>جایگزینی راننده</span>
        <?php if ($approvedAssignments): ?><span class="fleet-badge"><?= count($approvedAssignments) ?></span><?php endif; ?>
      </button>
      <button type="button" class="fleet-tab-btn" role="tab" aria-selected="false" data-fleet-tab="transfer">
        <span>تحویل مسافر</span>
        <?php if ($pendingTransfers): ?><span class="fleet-badge warn"><?= count($pendingTransfers) ?></span><?php endif; ?>
      </button>
    </div>

    <section class="fleet-card fleet-tab-panel" data-fleet-panel="queue">
      <div class="fleet-card-head">
        <h2>صف درخواست‌های در انتظار اعزام (مرتب‌شده بر اساس اولویت سازمانی)</h2>
        <?php if ($canAssign || $canApprove): ?><a class="button secondary fleet-btn-sm" href="<?= e(fleet_page_url('candidates')) ?>">مشاهده پیشنهادهای باز</a><?php endif; ?>
      </div>
      <?php if (!$queue): ?>
        <div class="fleet-empty"><strong>صف درخواست‌ها خالی است</strong><p>در حال حاضر درخواست بررسی‌نشده‌ای برای اعزام وجود ندارد.</p></div>
      <?php else: ?>
        <form method="post" id="fleetGroupForm">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="suggest_grouped_requests">
          <div class="fleet-table-wrap"><table class="fleet-table">
            <thead><tr><th>تجمیع</th><th>اولویت</th><th>شماره</th><th>درخواست‌کننده</th><th>مسیر (مبدأ ← مقصد)</th><th>زمان رفت</th><th>مسافر</th><th>عملیات</th></tr></thead>
            <tbody>
            <?php foreach ($queue as $r): ?>
              <tr>
                <td><input type="checkbox" name="request_ids[]" value="<?= (int) $r['id'] ?>"></td>
                <td class="fleet-mono"><?= (int) $r['priority_snapshot'] ?><br><span class="fleet-muted"><?= e(fleet_label_urgency((string) $r['urgency'])) ?></span></td>
                <td class="fleet-mono"><a href="<?= e(fleet_page_url('request-detail', ['id' => (int) $r['id']])) ?>"><?= e((string) $r['request_no']) ?></a></td>
                <td><?= e((string) $r['requester_name_snapshot']) ?><br><span class="fleet-muted"><?= e((string) ($r['org_unit_name_snapshot'] ?? '')) ?></span></td>
                <td><span class="fleet-route-cell"><span><?= e((string) ($r['origin_snapshot'] ?? '—')) ?></span><span class="fleet-sep">←</span><span><?= e((string) ($r['destination_snapshot'] ?? '—')) ?></span></span></td>
                <td class="fleet-mono" dir="ltr" title="<?= e((string) $r['required_at']) ?>"><?= e(fleet_fmt_dt((string) $r['required_at'])) ?></td>
                <td><?= (int) $r['passenger_count'] ?></td>
                <td>
                  <?php if ($canAssign): ?>
                    <button class="button fleet-btn-sm" type="submit" form="suggest-single-<?= (int) $r['id'] ?>">پیشنهاد تخصیص</button>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
          <?php if ($canAssign): ?>
            <div class="fleet-actions-bar"><button class="button secondary fleet-btn-sm" type="submit">پیشنهاد تجمیعی برای درخواست‌های تیک‌خورده (هم‌اولویت و هم‌مسیر)</button></div>
          <?php endif; ?>
        </form>
        <?php if ($canAssign): foreach ($queue as $r): ?>
          <form method="post" id="suggest-single-<?= (int) $r['id'] ?>" style="display:none">
            <?= csrf_field() ?><input type="hidden" name="action" value="suggest_request"><input type="hidden" name="request_id" value="<?= (int) $r['id'] ?>">
          </form>
        <?php endforeach; endif; ?>
      <?php endif; ?>
    </section>

    <section class="fleet-card fleet-tab-panel" data-fleet-panel="replace" hidden>
      <h2>تخصیص‌های تأییدشده (جایگزینی امن راننده با حفظ سابقه)</h2>
      <?php if (!$approvedAssignments): ?>
        <p class="fleet-muted">تخصیص شروع‌نشده‌ای برای جایگزینی وجود ندارد.</p>
      <?php else: ?>
        <div class="fleet-table-wrap"><table class="fleet-table">
          <thead><tr><th>مأموریت</th><th>بازه زمانی</th><th>راننده فعلی / خودرو</th><th>حضور</th><th>جایگزینی راننده</th></tr></thead>
          <tbody>
          <?php foreach ($approvedAssignments as $a):
              $aid = (int) $a['assignment_id'];
              $isTodayMissing = substr((string) $a['starts_at'], 0, 10) === date('Y-m-d') && ($a['presence_status'] ?? '') !== 'present';
              $cands = $replMap[$aid] ?? [];
          ?>
            <tr>
              <td class="fleet-mono"><?= e((string) $a['mission_no']) ?></td>
              <td class="fleet-mono" dir="ltr" title="<?= e($a['starts_at'] . ' - ' . $a['ends_at']) ?>"><?= e(fleet_fmt_dt((string) $a['starts_at'])) ?><br><?= e(fleet_fmt_dt((string) $a['ends_at'])) ?></td>
              <td><?= e((string) $a['driver_name']) ?><br><span class="fleet-muted"><?= e((string) $a['plate_number']) ?></span></td>
              <td><?php if ($isTodayMissing): ?><span class="fleet-pill bad">هشدار: غایب / ثبت‌نشده</span><?php else: ?><span class="fleet-pill"><?= e(fleet_label_status((string) ($a['presence_status'] ?: 'planned'))) ?></span><?php endif; ?></td>
              <td>
                <?php if ($canAssign && $canApprove && $cands): ?>
                  <form method="post" class="fleet-inline" data-confirm="راننده این تخصیص جایگزین شود؟ سابقه تخصیص قبلی با وضعیت جایگزین‌شده نگهداری می‌شود.">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="reassign_assignment">
                    <input type="hidden" name="assignment_id" value="<?= $aid ?>">
                    <select name="driver_id" required>
                      <?php foreach ($cands as $c): ?>
                        <option value="<?= (int) $c['driver_id'] ?>"><?= e($c['full_name'] . ' — ' . $c['plate_number'] . ' (ظرفیت ' . $c['operational_capacity'] . ')') ?></option>
                      <?php endforeach; ?>
                    </select>
                    <input name="reason" required placeholder="علت جایگزینی" maxlength="300">
                    <button class="button fleet-btn-sm" type="submit">جایگزینی</button>
                  </form>
                <?php elseif ($canAssign && $canApprove): ?>
                  <span class="fleet-muted">راننده واجد شرایط بدون تداخل یافت نشد.</span>
                <?php else: ?>
                  <span class="fleet-muted">—</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
      <?php endif; ?>
    </section>

    <section class="fleet-card fleet-tab-panel" data-fleet-panel="transfer" hidden>
      <h2>تحویل دوطرفه مسافر بین رانندگان</h2>
      <?php if ($pendingTransfers): ?>
        <h3>تحویل‌های در انتظار تأیید</h3>
        <div class="fleet-table-wrap"><table class="fleet-table">
          <thead><tr><th>مأموریت</th><th>مسافر</th><th>راننده تحویل‌دهنده</th><th>راننده تحویل‌گیرنده</th><th>زمان تحویل</th><th>تأیید دوطرفه</th><th>لغو</th></tr></thead>
          <tbody>
          <?php foreach ($pendingTransfers as $t): ?>
            <tr>
              <td class="fleet-mono"><?= e((string) $t['mission_no']) ?></td>
              <td><?= e((string) $t['full_name_snapshot']) ?></td>
              <td><?= e((string) $t['from_driver_name']) ?></td>
              <td><?= e((string) $t['to_driver_name']) ?></td>
              <td class="fleet-mono" dir="ltr" title="<?= e((string) $t['transferred_at']) ?>"><?= e(fleet_fmt_dt((string) $t['transferred_at'])) ?></td>
              <td>
                <span class="fleet-pill <?= $t['from_driver_confirmed_at'] ? '' : 'warn' ?>">دهنده: <?= $t['from_driver_confirmed_at'] ? 'تأیید' : 'منتظر' ?></span>
                <span class="fleet-pill <?= $t['to_driver_confirmed_at'] ? '' : 'warn' ?>">گیرنده: <?= $t['to_driver_confirmed_at'] ? 'تأیید' : 'منتظر' ?></span>
              </td>
              <td>
                <?php if ($canAssign && $canApprove): ?>
                  <form method="post" class="fleet-inline" data-confirm="این تحویل معلق لغو شود؟">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="cancel_transfer">
                    <input type="hidden" name="transfer_id" value="<?= (int) $t['id'] ?>">
                    <input name="reason" required placeholder="علت لغو">
                    <button class="button fleet-btn-sm fleet-btn-danger" type="submit">لغو تحویل</button>
                  </form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
      <?php endif; ?>

      <?php if ($transferRows && $canAssign && $canApprove): ?>
        <h3>ایجاد مرحله تحویل جدید (مسافران سوارشده با توقف میانی باز)</h3>
        <?php foreach ($transferRows as $tr): ?>
          <form method="post" class="fleet-details-box" style="margin-bottom:8px">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create_transfer_leg">
            <input type="hidden" name="mission_id" value="<?= (int) $tr['mission_id'] ?>">
            <input type="hidden" name="from_itinerary_ids[]" value="<?= (int) $tr['itinerary_id'] ?>">
            <input type="hidden" name="handover_stop_id" value="<?= (int) $tr['handover_stop_id'] ?>">
            <input type="hidden" name="handover_geo_ref" value="<?= e((string) $tr['handover_geo_ref']) ?>">
            <input type="hidden" name="destination_geo_ref" value="<?= e((string) $tr['final_destination_geo_ref']) ?>">
            <div class="fleet-inline">
              <strong><?= e($tr['mission_no'] . ' — ' . $tr['full_name_snapshot']) ?></strong>
              <span class="fleet-muted">(از <?= e((string) $tr['from_driver_name']) ?> در «<?= e((string) ($tr['handover_note'] ?: 'توقف #' . $tr['handover_sequence_no'])) ?>»)</span>
              <select name="driver_id" required data-sync-vehicle="1">
                <option value="">راننده جایگزین...</option>
                <?php foreach ($activeDrivers as $ad): if ((int) $ad['id'] === (int) $tr['from_driver_id']) continue; ?>
                  <option value="<?= (int) $ad['id'] ?>" data-vid="<?= (int) $ad['default_vehicle_id'] ?>"><?= e($ad['full_name'] . ' (' . $ad['plate_number'] . ')') ?></option>
                <?php endforeach; ?>
              </select>
              <input type="hidden" name="vehicle_id" value="">
              <?= fleet_dt_picker_html('transfer_at', date('Y-m-d H:i'), true) ?>
              <?= fleet_dt_picker_html('planned_end', date('Y-m-d H:i', time() + 3600), true) ?>
              <input name="reason" required placeholder="علت تحویل">
              <input name="passenger_condition" placeholder="وضعیت/توضیح">
              <button class="button fleet-btn-sm" type="submit">ثبت تحویل</button>
            </div>
          </form>
        <?php endforeach; ?>
      <?php elseif (!$pendingTransfers): ?>
        <p class="fleet-muted">در حال حاضر مسافر سوارشده با توقف میانی باز برای تحویل وجود ندارد.</p>
      <?php endif; ?>
    </section>

  <?php elseif ($sub === 'candidates'):
      $focusMissionId = (int) ($_GET['mission_id'] ?? 0);
      $sql = "SELECT c.*, m.mission_no, m.planned_start, m.planned_end, m.dispatcher_note, u.full_name AS driver_name, v.vehicle_code, v.plate_number, v.operational_capacity
              FROM fleet_assignment_candidates c
              JOIN fleet_missions m ON m.id = c.mission_id
              JOIN fleet_drivers d ON d.id = c.driver_id
              JOIN users u ON u.id = d.user_id
              JOIN fleet_vehicles v ON v.id = c.vehicle_id
              WHERE m.status = 'planning' AND c.decision_status = 'pending'";
      $params = [];
      if ($focusMissionId > 0) { $sql .= ' AND m.id = ?'; $params[] = $focusMissionId; }
      $sql .= ' ORDER BY m.id DESC, c.eligible DESC, c.score ASC LIMIT 120';
      $cq = $pdo->prepare($sql);
      $cq->execute($params);
      $candidates = $cq->fetchAll(PDO::FETCH_ASSOC);
      $canApprove = user_can($user, 'fleet.dispatch.approve');
  ?>
    <section class="fleet-card">
      <div class="fleet-card-head">
        <h2>پیشنهادهای تخصیص در انتظار تأیید</h2>
        <?php if ($focusMissionId > 0): ?><a class="button secondary fleet-btn-sm" href="<?= e(fleet_page_url('candidates')) ?>">نمایش همه پیشنهادها</a><?php endif; ?>
      </div>
      <?php if (!$candidates): ?>
        <p class="fleet-muted">پیشنهاد تخصیص بازی وجود ندارد. از صفحه «دیسپچ و تخصیص» روی یک درخواست پیشنهاد تولید کنید.</p>
      <?php else: ?>
        <div class="fleet-table-wrap"><table class="fleet-table">
          <thead><tr><th>مأموریت</th><th>راننده / خودرو</th><th>بازه</th><th>مسیریابی</th><th>وضعیت صلاحیت / دلایل</th><th>تأیید نهایی</th></tr></thead>
          <tbody>
          <?php foreach ($candidates as $c):
              $exp = json_decode((string) ($c['explanation_json'] ?? ''), true) ?: [];
              $rej = json_decode((string) ($c['rejection_codes_json'] ?? ''), true) ?: [];
              $rStatus = (string) ($exp['route_status'] ?? 'not_configured');
              $isFallback = ($exp['route_mode'] ?? '') === 'capacity_fallback';
          ?>
            <tr>
              <td><strong class="fleet-mono"><?= e((string) $c['mission_no']) ?></strong><br><span class="fleet-muted"><?= e((string) ($c['dispatcher_note'] ?? '')) ?></span></td>
              <td><?= e((string) $c['driver_name']) ?><br><span class="fleet-muted"><?= e($c['vehicle_code'] . ' · ' . $c['plate_number'] . ' (ظرفیت ' . $c['operational_capacity'] . ')') ?></span></td>
              <td class="fleet-mono" dir="ltr" title="<?= e($c['planned_start'] . ' - ' . $c['planned_end']) ?>"><?= e(fleet_fmt_dt((string) $c['planned_start'])) ?><br><?= e(fleet_fmt_dt((string) $c['planned_end'])) ?></td>
              <td>
                <span class="fleet-pill <?= $rStatus === 'ok' ? '' : ($isFallback ? 'warn' : 'bad') ?>"><?= e(fleet_label_route_status($rStatus)) ?></span>
                <?php if (isset($exp['route_distance_m'], $exp['route_duration_s']) && $exp['route_distance_m'] !== null): ?>
                  <br><span class="fleet-muted"><?= e(fleet_format_distance((int) $exp['route_distance_m']) . ' · ' . fleet_format_duration((int) $exp['route_duration_s'])) ?></span>
                <?php elseif (!empty($exp['route_warning'])): ?>
                  <br><span class="fleet-muted"><?= e((string) $exp['route_warning']) ?></span>
                <?php endif; ?>
              </td>
              <td>
                <?php if ((int) $c['eligible'] === 1): ?>
                  <span class="fleet-pill">واجد شرایط (امتیاز: <?= (int) $c['score'] ?>)</span>
                <?php else: ?>
                  <span class="fleet-pill bad">غیرمجاز</span>
                  <?php foreach ($rej as $code): ?><div class="fleet-muted">• <?= e(fleet_label_rejection((string) $code)) ?></div><?php endforeach; ?>
                <?php endif; ?>
              </td>
              <td>
                <?php if ($canApprove): ?>
                  <?php if ((int) $c['eligible'] === 1): ?>
                    <form method="post" class="fleet-inline" style="margin-bottom:6px" data-confirm="<?= e($isFallback ? 'هشدار: سرویس نقشه خاموش است و این تخصیص در حالت ظرفیت‌محور تأیید می‌شود. ادامه می‌دهید؟' : 'این تخصیص به‌صورت نهایی تأیید و رزروها ثبت شوند؟') ?>">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="approve_candidate">
                      <input type="hidden" name="candidate_id" value="<?= (int) $c['id'] ?>">
                      <input name="reason" required placeholder="دلیل تأیید" value="<?= $isFallback ? 'تأیید ظرفیت‌محور (بدون Valhalla)' : '' ?>">
                      <button class="button fleet-btn-sm" type="submit">تأیید و رزرو</button>
                    </form>
                  <?php endif; ?>
                  <details class="fleet-details">
                    <summary>رد / بایگانی پیشنهاد</summary>
                    <form method="post" class="fleet-inline fleet-details-box" data-confirm="این پیشنهاد تخصیص رد شود؟">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="reject_candidate">
                      <input type="hidden" name="candidate_id" value="<?= (int) $c['id'] ?>">
                      <input name="reason" required placeholder="دلیل رد پیشنهاد">
                      <button class="button fleet-btn-sm fleet-btn-danger" type="submit">رد پیشنهاد</button>
                    </form>
                  </details>
                <?php else: ?>
                  <span class="fleet-muted">—</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
      <?php endif; ?>
    </section>

  <?php elseif ($sub === 'missions'):
      $mStatus = trim((string) ($_GET['status'] ?? ''));
      $mQuery = trim((string) ($_GET['q'] ?? ''));
      $missions = fleet_mission_rows($mStatus, $mQuery, 200);
  ?>
    <section class="fleet-card">
      <div class="fleet-card-head">
        <h2>مأموریت‌های تخصیص‌یافته و انجام‌شده (<?= count($missions) ?><?= count($missions) >= 200 ? '+' : '' ?>)</h2>
        <form method="get" class="fleet-inline">
          <input type="hidden" name="page" value="missions">
          <input type="search" name="q" value="<?= e($mQuery) ?>" placeholder="شماره، راننده، پلاک، شرح...">
          <select name="status" data-auto-submit="1">
            <option value="">همه وضعیت‌ها</option>
            <?php foreach (['planning','assigned','in_progress','completed','cancelled'] as $st): ?>
              <option value="<?= e($st) ?>" <?= $mStatus === $st ? 'selected' : '' ?>><?= e(fleet_label_status($st)) ?></option>
            <?php endforeach; ?>
          </select>
          <button class="button secondary fleet-btn-sm" type="submit">جست‌وجو</button>
        </form>
      </div>
      <?php if (!$missions): ?>
        <p class="fleet-muted">مأموریتی مطابق این فیلتر یافت نشد.</p>
      <?php else: ?>
        <div class="fleet-table-wrap"><table class="fleet-table">
          <thead><tr><th>شماره مأموریت</th><th>درخواست‌ها</th><th>شرح</th><th>مراحل</th><th>راننده / خودرو</th><th>بازه برنامه‌ای</th><th>وضعیت</th><th>عملیات</th></tr></thead>
          <tbody>
          <?php foreach ($missions as $m): ?>
            <tr>
              <td class="fleet-mono"><a href="<?= e(fleet_page_url('mission-detail', ['id' => (int) $m['id']])) ?>"><?= e((string) $m['mission_no']) ?></a></td>
              <td class="fleet-mono"><?= e((string) ($m['request_no'] ?? '—')) ?></td>
              <td><?= e((string) ($m['purpose'] ?? '—')) ?></td>
              <td><?= (int) $m['leg_count'] ?></td>
              <td><?= e((string) ($m['driver_name'] ?? '—')) ?><br><span class="fleet-muted"><?= e(trim((string) (($m['vehicle_code'] ?? '') . ' ' . ($m['plate_number'] ?? '')))) ?></span></td>
              <td class="fleet-mono" dir="ltr" title="<?= e($m['planned_start'] . ' - ' . $m['planned_end']) ?>"><?= e(fleet_fmt_dt((string) $m['planned_start'])) ?><br><?= e(fleet_fmt_dt((string) $m['planned_end'])) ?></td>
              <td><span class="fleet-pill <?= e(fleet_status_pill_class((string) $m['status'])) ?>"><?= e(fleet_label_status((string) $m['status'])) ?></span></td>
              <td><a class="button secondary fleet-btn-sm" href="<?= e(fleet_page_url('mission-detail', ['id' => (int) $m['id']])) ?>">جزئیات / چاپ</a></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
      <?php endif; ?>
    </section>

  <?php elseif ($sub === 'mission-detail'):
      $mid = (int) ($_GET['id'] ?? 0);
      $md = null;
      try { $md = fleet_mission_detail($user, $mid); } catch (Throwable $me) { echo '<div class="fleet-alert bad">' . e($me->getMessage()) . '</div>'; }
      if (!$md):
  ?>
      <div class="fleet-alert warn">مأموریت موردنظر یافت نشد. <a href="<?= e(fleet_page_url('missions')) ?>">بازگشت به فهرست مأموریت‌ها</a></div>
  <?php else:
      $ms = $md['mission'];
      $canCancelMission = user_can($user, 'fleet.dispatch.approve') && in_array((string) $ms['status'], ['planning', 'assigned'], true);
  ?>
    <section class="fleet-card fleet-voucher">
      <div class="fleet-print-header">
        <strong><?= e(setting('app_name', (string) cfg('app.name', 'مرکز خدمات سازمان'))) ?> — برگ مأموریت و حوالهٔ خودرو</strong>
        <span>تاریخ چاپ: <?= e(fleet_fmt_dt(date('Y-m-d H:i:s'))) ?></span>
      </div>
      <div class="fleet-card-head">
        <h2>برگ مأموریت <span class="fleet-mono"><?= e((string) $ms['mission_no']) ?></span> <span class="fleet-pill <?= e(fleet_status_pill_class((string) $ms['status'])) ?>"><?= e(fleet_label_status((string) $ms['status'])) ?></span></h2>
        <div class="fleet-inline fleet-no-print">
          <button type="button" class="button fleet-btn-sm" data-print-btn="1">چاپ برگ مأموریت</button>
          <a class="button secondary fleet-btn-sm" href="<?= e(fleet_page_url('missions')) ?>">بازگشت به مأموریت‌ها</a>
        </div>
      </div>
      <div class="fleet-grid">
        <div><span class="fleet-muted">شروع برنامه‌ای</span><br><strong class="fleet-mono" dir="ltr"><?= e(fleet_fmt_dt((string) $ms['planned_start'])) ?></strong></div>
        <div><span class="fleet-muted">پایان برنامه‌ای</span><br><strong class="fleet-mono" dir="ltr"><?= e(fleet_fmt_dt($ms['planned_end'] ?? null)) ?></strong></div>
        <div><span class="fleet-muted">شروع واقعی</span><br><strong class="fleet-mono" dir="ltr"><?= e(fleet_fmt_dt($ms['actual_start'] ?? null)) ?></strong></div>
        <div><span class="fleet-muted">پایان واقعی</span><br><strong class="fleet-mono" dir="ltr"><?= e(fleet_fmt_dt($ms['actual_end'] ?? null)) ?></strong></div>
        <div><span class="fleet-muted">ایجادکننده</span><br><strong><?= e((string) ($ms['creator_name'] ?? 'سیستم')) ?></strong></div>
        <div><span class="fleet-muted">تاریخ ایجاد</span><br><strong class="fleet-mono" dir="ltr"><?= e(fleet_fmt_dt((string) $ms['created_at'])) ?></strong></div>
      </div>
      <?php if (!empty($ms['dispatcher_note'])): ?>
        <p style="margin-top:10px"><strong>یادداشت دیسپچ:</strong> <?= e((string) $ms['dispatcher_note']) ?></p>
      <?php endif; ?>

      <h3>مراحل و راننده / خودروی تخصیص‌یافته (<?= count($md['legs']) ?>)</h3>
      <?php if (!$md['legs']): ?><p class="fleet-muted">هنوز مرحله و تخصیصی ثبت نشده است.</p><?php else: ?>
        <div class="fleet-table-wrap"><table class="fleet-table">
          <thead><tr><th>مرحله</th><th>راننده</th><th>خودرو / پلاک</th><th>بازه تخصیص</th><th>تأییدکننده</th><th>وضعیت</th></tr></thead>
          <tbody>
          <?php foreach ($md['legs'] as $lg): ?>
            <tr>
              <td>#<?= (int) $lg['sequence_no'] ?></td>
              <td><?= e((string) ($lg['driver_name'] ?? '—')) ?></td>
              <td><?= e(trim((string) (($lg['vehicle_code'] ?? '') . ' · ' . ($lg['plate_number'] ?? '') . ' ' . ($lg['make'] ?? '') . ' ' . ($lg['model'] ?? ''))) ?: '—') ?></td>
              <td class="fleet-mono" dir="ltr"><?= e($lg['starts_at'] ? (fleet_fmt_dt((string) $lg['starts_at']) . ' تا ' . fleet_fmt_dt((string) $lg['ends_at'])) : '—') ?></td>
              <td><?= e((string) ($lg['approver_name'] ?? '—')) ?></td>
              <td><span class="fleet-pill <?= e(fleet_status_pill_class((string) ($lg['assignment_status'] ?: $lg['status']))) ?>"><?= e(fleet_label_status((string) ($lg['assignment_status'] ?: $lg['status']))) ?></span></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
      <?php endif; ?>

      <div class="fleet-grid-2" style="margin-top:12px">
        <div>
          <h3>درخواست‌های متصل (<?= count($md['requests']) ?>)</h3>
          <?php if (!$md['requests']): ?><p class="fleet-muted">درخواستی یافت نشد.</p><?php else: ?>
            <ul class="fleet-stop-list">
              <?php foreach ($md['requests'] as $mr): ?>
                <li>
                  <span><a class="fleet-mono" href="<?= e(fleet_page_url('request-detail', ['id' => (int) $mr['id']])) ?>"><?= e((string) $mr['request_no']) ?></a> — <strong><?= e((string) $mr['requester_name_snapshot']) ?></strong><br><span class="fleet-muted"><?= e((string) $mr['purpose']) ?> (<?= (int) $mr['passenger_count'] ?> نفر)</span></span>
                  <span class="fleet-pill <?= e(fleet_status_pill_class((string) $mr['link_status'])) ?>"><?= e(fleet_label_status((string) $mr['link_status'])) ?></span>
                </li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
        </div>
        <div>
          <h3>مسافران و برنامه سفر (<?= count($md['passengers']) ?>)</h3>
          <?php if (!$md['passengers']): ?><p class="fleet-muted">مسافری در برنامه سفر ثبت نشده است.</p><?php else:
              $canCancelPax = user_can_any($user, ['fleet.dispatch.assign', 'fleet.dispatch.approve'])
                  && in_array((string) $ms['status'], ['assigned', 'in_progress'], true);
          ?>
            <ul class="fleet-stop-list">
              <?php foreach ($md['passengers'] as $px): ?>
                <li>
                  <span><strong><?= e((string) $px['full_name_snapshot']) ?></strong> <span class="fleet-muted">(مرحله #<?= (int) $px['leg_seq'] ?> · توقف <?= (int) $px['pickup_seq'] ?> ← <?= (int) $px['dropoff_seq'] ?>)</span>
                  <?php if (!empty($px['boarded_at']) || !empty($px['alighted_at'])): ?><br><span class="fleet-muted fleet-mono">سوار: <?= e(fleet_fmt_dt($px['boarded_at'] ?? null)) ?> | پیاده: <?= e(fleet_fmt_dt($px['alighted_at'] ?? null)) ?></span><?php endif; ?></span>
                  <span class="fleet-inline">
                    <span class="fleet-pill <?= e(fleet_status_pill_class((string) $px['status'])) ?>"><?= e(fleet_label_status((string) $px['status'])) ?></span>
                    <?php if ($canCancelPax && (string) $px['status'] === 'planned'): ?>
                      <form method="post" class="fleet-inline fleet-no-print" data-confirm="این مسافر از برنامه سفر مأموریت لغو شود؟">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="cancel_passenger_itinerary">
                        <input type="hidden" name="itinerary_id" value="<?= (int) $px['id'] ?>">
                        <input name="reason" required placeholder="علت لغو مسافر" maxlength="250" style="max-width:140px;font-size:.82rem;padding:4px 7px">
                        <button class="button secondary fleet-btn-sm" type="submit">لغو مسافر</button>
                      </form>
                    <?php endif; ?>
                  </span>
                </li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
        </div>
      </div>

      <h3>توقف‌های مسیر (<?= count($md['stops']) ?>)</h3>
      <?php if (!$md['stops']): ?><p class="fleet-muted">توقفی ثبت نشده است.</p><?php else: ?>
        <div class="fleet-table-wrap"><table class="fleet-table">
          <thead><tr><th>مرحله / ترتیب</th><th>نوع</th><th>مقصد / نشانی</th><th>رسیدن برنامه‌ای</th><th>رسیدن / خروج واقعی</th><th>وضعیت</th></tr></thead>
          <tbody>
          <?php foreach ($md['stops'] as $st): ?>
            <tr>
              <td class="fleet-mono">L<?= (int) $st['leg_seq'] ?> #<?= (int) $st['sequence_no'] ?></td>
              <td><?= e(fleet_label_stop_type((string) $st['stop_type'])) ?></td>
              <td><strong><?= e((string) ($st['dest_title'] ?: ($st['note'] ?: 'نقطه مکانی'))) ?></strong><?php if (!empty($st['address_snapshot'])): ?><br><span class="fleet-muted"><?= e((string) $st['address_snapshot']) ?></span><?php endif; ?></td>
              <td class="fleet-mono" dir="ltr"><?= e(fleet_fmt_dt($st['planned_arrival'] ?? null)) ?></td>
              <td class="fleet-mono" dir="ltr"><?= e(fleet_fmt_dt($st['actual_arrival'] ?? null)) ?> / <?= e(fleet_fmt_dt($st['actual_departure'] ?? null)) ?></td>
              <td><span class="fleet-pill <?= e(fleet_status_pill_class((string) $st['status'])) ?>"><?= e(fleet_label_status((string) $st['status'])) ?></span></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
      <?php endif; ?>

      <?php if ($md['transfers']): ?>
        <h3>سوابق تحویل دوطرفه مسافر (<?= count($md['transfers']) ?>)</h3>
        <div class="fleet-table-wrap"><table class="fleet-table">
          <thead><tr><th>مسافر</th><th>از راننده</th><th>به راننده</th><th>زمان</th><th>علت</th><th>وضعیت</th></tr></thead>
          <tbody>
          <?php foreach ($md['transfers'] as $tr): ?>
            <tr>
              <td><?= e((string) $tr['full_name_snapshot']) ?></td>
              <td><?= e((string) $tr['from_driver_name']) ?></td>
              <td><?= e((string) $tr['to_driver_name']) ?></td>
              <td class="fleet-mono" dir="ltr"><?= e(fleet_fmt_dt((string) $tr['transferred_at'])) ?></td>
              <td><?= e((string) ($tr['reason'] ?? '—')) ?></td>
              <td><span class="fleet-pill <?= e(fleet_status_pill_class((string) $tr['status'])) ?>"><?= e(fleet_label_status((string) $tr['status'])) ?></span></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
      <?php endif; ?>

      <div class="fleet-print-signatures">
        <div><span>امضای مسئول دیسپچ / ناوگان</span><div class="fleet-sig-line"></div></div>
        <div><span>امضای راننده</span><div class="fleet-sig-line"></div></div>
        <div><span>امضای مسافر / تحویل‌گیرنده</span><div class="fleet-sig-line"></div></div>
      </div>

      <?php if ($canCancelMission): ?>
        <details class="fleet-details fleet-no-print" style="margin-top:16px">
          <summary>لغو مأموریت و بازگرداندن درخواست‌ها به صف</summary>
          <form method="post" class="fleet-details-box fleet-inline" data-confirm="این مأموریت لغو شود، رزرو راننده و خودرو آزاد گردد و درخواست‌های متصل به صف برگردند؟">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="cancel_mission">
            <input type="hidden" name="mission_id" value="<?= (int) $ms['id'] ?>">
            <input name="reason" required placeholder="علت رسمی لغو مأموریت">
            <button class="button fleet-btn-sm fleet-btn-danger" type="submit">تأیید لغو مأموریت</button>
          </form>
        </details>
      <?php endif; ?>

      <?php if ($md['audits']): ?>
        <details class="fleet-details fleet-no-print" style="margin-top:14px">
          <summary>تاریخچه رویدادها و ممیزی مأموریت (<?= count($md['audits']) ?>)</summary>
          <div class="fleet-table-wrap fleet-details-box"><table class="fleet-table">
            <thead><tr><th>زمان</th><th>کاربر</th><th>عملیات</th><th>دلیل</th></tr></thead>
            <tbody>
            <?php foreach ($md['audits'] as $al): ?>
              <tr>
                <td class="fleet-mono" dir="ltr"><?= e(fleet_fmt_dt((string) $al['created_at'])) ?></td>
                <td><?= e((string) ($al['actor_name'] ?? 'سیستم')) ?></td>
                <td class="fleet-mono"><?= e((string) $al['action_code']) ?></td>
                <td><?= e((string) ($al['reason'] ?? '—')) ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
        </details>
      <?php endif; ?>
    </section>
  <?php endif; ?>

  <?php elseif ($sub === 'my-missions'):
      $myAssignments = [];
      $myTransfers = [];
      $myExecRuns = [];
      if ($currentDriverId > 0) {
          $dq = $pdo->prepare("SELECT a.id AS assignment_id, a.status AS assignment_status, a.starts_at, a.ends_at, a.mission_leg_id, m.id AS mission_id, m.mission_no, reqs.request_no, reqs.purpose, v.plate_number, v.vehicle_code FROM fleet_assignments a JOIN fleet_mission_legs l ON l.id = a.mission_leg_id JOIN fleet_missions m ON m.id = l.mission_id JOIN (SELECT mr.mission_id, GROUP_CONCAT(DISTINCT r.request_no ORDER BY r.request_no SEPARATOR ', ') AS request_no, GROUP_CONCAT(DISTINCT r.purpose ORDER BY r.purpose SEPARATOR ' / ') AS purpose FROM fleet_mission_requests mr JOIN fleet_requests r ON r.id = mr.request_id WHERE mr.status = 'active' GROUP BY mr.mission_id) reqs ON reqs.mission_id = m.id JOIN fleet_vehicles v ON v.id = a.vehicle_id WHERE a.driver_id = ? AND a.status IN ('approved','started') ORDER BY a.starts_at ASC LIMIT 50");
          $dq->execute([$currentDriverId]);
          $myAssignments = $dq->fetchAll(PDO::FETCH_ASSOC);

          $tc = $pdo->prepare("SELECT t.id, t.status, t.transferred_at, t.reason, t.passenger_condition, t.from_driver_confirmed_at, t.to_driver_confirmed_at, p.full_name_snapshot, m.mission_no, fa.driver_id AS from_driver_id, fu.full_name AS from_driver_name, ta.driver_id AS to_driver_id, tu.full_name AS to_driver_name FROM fleet_passenger_transfers t JOIN fleet_request_passengers p ON p.id=t.passenger_id JOIN fleet_mission_legs fl ON fl.id=t.from_mission_leg_id JOIN fleet_missions m ON m.id=fl.mission_id JOIN fleet_assignments fa ON fa.id=t.from_assignment_id JOIN fleet_drivers fd ON fd.id=fa.driver_id JOIN users fu ON fu.id=fd.user_id JOIN fleet_assignments ta ON ta.id=t.to_assignment_id JOIN fleet_drivers td ON td.id=ta.driver_id JOIN users tu ON tu.id=td.user_id WHERE t.status='pending' AND (fa.driver_id=? OR ta.driver_id=?) ORDER BY t.transferred_at");
          $tc->execute([$currentDriverId, $currentDriverId]);
          $myTransfers = $tc->fetchAll(PDO::FETCH_ASSOC);

          $eq = $pdo->prepare("SELECT r.*, s.title AS service_title, s.service_period, v.plate_number FROM fleet_executive_service_runs r JOIN fleet_executive_services s ON s.id=r.service_id JOIN fleet_vehicles v ON v.id=r.vehicle_id WHERE r.driver_id=? AND r.status IN ('planned','in_progress') ORDER BY r.planned_start ASC LIMIT 20");
          $eq->execute([$currentDriverId]);
          $myExecRuns = $eq->fetchAll(PDO::FETCH_ASSOC);
      }
  ?>
    <?php if ($currentDriverId <= 0): ?>
      <div class="fleet-alert info">حساب کاربری شما در جدول رانندگان فعال ناوگان ثبت نشده است.</div>
    <?php endif; ?>

    <?php if ($myTransfers): ?>
      <section class="fleet-card">
        <h2>تحویل مسافر در انتظار تأیید شما</h2>
        <div class="fleet-table-wrap"><table class="fleet-table">
          <thead><tr><th>مأموریت</th><th>مسافر</th><th>نقش شما</th><th>زمان</th><th>دلیل</th><th>تأیید</th></tr></thead>
          <tbody>
          <?php foreach ($myTransfers as $t):
              $isFrom = (int) $t['from_driver_id'] === $currentDriverId;
              $alreadyDone = $isFrom ? !empty($t['from_driver_confirmed_at']) : !empty($t['to_driver_confirmed_at']);
          ?>
            <tr>
              <td class="fleet-mono"><?= e((string) $t['mission_no']) ?></td>
              <td><?= e((string) $t['full_name_snapshot']) ?></td>
              <td><?= $isFrom ? 'تحویل‌دهنده' : 'تحویل‌گیرنده' ?></td>
              <td class="fleet-mono" dir="ltr" title="<?= e((string) $t['transferred_at']) ?>"><?= e(fleet_fmt_dt((string) $t['transferred_at'])) ?></td>
              <td><?= e((string) $t['reason']) ?></td>
              <td>
                <?php if (!$alreadyDone): ?>
                  <form method="post" data-confirm="تحویل مسافر را تأیید می‌کنید؟">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="confirm_transfer">
                    <input type="hidden" name="transfer_id" value="<?= (int) $t['id'] ?>">
                    <input type="hidden" name="side" value="<?= $isFrom ? 'from' : 'to' ?>">
                    <button class="button fleet-btn-sm" type="submit">تأیید رسمی</button>
                  </form>
                <?php else: ?>
                  <span class="fleet-pill">تأیید شده توسط شما</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
      </section>
    <?php endif; ?>

    <section class="fleet-card">
      <h2>مأموریت‌های فعال من (<?= count($myAssignments) ?>)</h2>
      <?php if (!$myAssignments): ?>
        <p class="fleet-muted">مأموریت جاری یا آینده‌ای برای شما ثبت نشده است.</p>
      <?php else:
          $stopStmt = $pdo->prepare('SELECT * FROM fleet_mission_stops WHERE mission_leg_id=? ORDER BY sequence_no ASC');
          $itinStmt = $pdo->prepare('SELECT i.*, p.full_name_snapshot FROM fleet_passenger_itinerary i JOIN fleet_request_passengers p ON p.id=i.passenger_id WHERE i.mission_leg_id=? ORDER BY i.sequence_no ASC, i.id ASC');
          foreach ($myAssignments as $a):
              $stopStmt->execute([(int) $a['mission_leg_id']]);
              $stops = $stopStmt->fetchAll(PDO::FETCH_ASSOC);
              $itinStmt->execute([(int) $a['mission_leg_id']]);
              $itins = $itinStmt->fetchAll(PDO::FETCH_ASSOC);
      ?>
        <article class="fleet-mission-box">
          <header>
            <div>
              <strong class="fleet-mono"><?= e((string) $a['mission_no']) ?></strong>
              <span class="fleet-pill <?= e(fleet_status_pill_class((string) $a['assignment_status'])) ?>"><?= e(fleet_label_status((string) $a['assignment_status'])) ?></span>
              <div class="fleet-muted"><?= e($a['purpose'] . ' · خودرو ' . $a['plate_number'] . ' · ' . fleet_fmt_dt((string) $a['starts_at']) . ' تا ' . fleet_fmt_dt((string) $a['ends_at'])) ?></div>
            </div>
            <div class="fleet-inline">
              <?php if ($a['assignment_status'] === 'approved'): ?>
                <form method="post">
                  <?= csrf_field() ?><input type="hidden" name="action" value="driver_start"><input type="hidden" name="assignment_id" value="<?= (int) $a['assignment_id'] ?>">
                  <button class="button fleet-btn-sm" type="submit">شروع مأموریت</button>
                </form>
              <?php elseif ($a['assignment_status'] === 'started'): ?>
                <form method="post" data-confirm="پایان این مأموریت ثبت شود؟">
                  <?= csrf_field() ?><input type="hidden" name="action" value="driver_complete"><input type="hidden" name="assignment_id" value="<?= (int) $a['assignment_id'] ?>">
                  <button class="button fleet-btn-sm" type="submit">پایان مأموریت</button>
                </form>
              <?php endif; ?>
            </div>
          </header>
          <div class="fleet-grid-2">
            <div>
              <strong>توقف‌ها</strong>
              <ul class="fleet-stop-list">
                <?php foreach ($stops as $st): ?>
                  <li>
                    <span>#<?= (int) $st['sequence_no'] ?> · <?= e(fleet_label_stop_type((string) $st['stop_type'])) ?>: <?= e((string) ($st['note'] ?? '—')) ?></span>
                    <span class="fleet-inline">
                      <span class="fleet-pill <?= e(fleet_status_pill_class((string) $st['status'])) ?>"><?= e(fleet_label_status((string) $st['status'])) ?></span>
                      <?php if ($a['assignment_status'] === 'started' && $st['stop_type'] === 'waypoint' && !in_array((string) $st['status'], ['completed', 'skipped'], true)): ?>
                        <form method="post">
                          <?= csrf_field() ?><input type="hidden" name="action" value="driver_complete_stop"><input type="hidden" name="assignment_id" value="<?= (int) $a['assignment_id'] ?>"><input type="hidden" name="stop_id" value="<?= (int) $st['id'] ?>">
                          <button class="button secondary fleet-btn-sm" type="submit">تکمیل توقف</button>
                        </form>
                      <?php endif; ?>
                    </span>
                  </li>
                <?php endforeach; ?>
              </ul>
            </div>
            <div>
              <strong>مسافران</strong>
              <ul class="fleet-stop-list">
                <?php foreach ($itins as $it): ?>
                  <li>
                    <span><?= e((string) $it['full_name_snapshot']) ?> <span class="fleet-muted">(بخش <?= (int) $it['sequence_no'] ?>)</span></span>
                    <span class="fleet-inline">
                      <span class="fleet-pill <?= e(fleet_status_pill_class((string) $it['status'])) ?>"><?= e(fleet_label_status((string) $it['status'])) ?></span>
                      <?php if ($a['assignment_status'] === 'started' && $it['status'] === 'planned'): ?>
                        <form method="post">
                          <?= csrf_field() ?><input type="hidden" name="action" value="driver_passenger_event"><input type="hidden" name="assignment_id" value="<?= (int) $a['assignment_id'] ?>"><input type="hidden" name="itinerary_id" value="<?= (int) $it['id'] ?>"><input type="hidden" name="event_code" value="board">
                          <button class="button fleet-btn-sm" type="submit">سوار شد</button>
                        </form>
                        <form method="post" data-confirm="عدم حضور (نیامدن) این مسافر ثبت شود؟">
                          <?= csrf_field() ?><input type="hidden" name="action" value="driver_passenger_event"><input type="hidden" name="assignment_id" value="<?= (int) $a['assignment_id'] ?>"><input type="hidden" name="itinerary_id" value="<?= (int) $it['id'] ?>"><input type="hidden" name="event_code" value="no_show">
                          <button class="button secondary fleet-btn-sm" type="submit">عدم حضور</button>
                        </form>
                      <?php elseif ($a['assignment_status'] === 'started' && $it['status'] === 'boarded'): ?>
                        <form method="post">
                          <?= csrf_field() ?><input type="hidden" name="action" value="driver_passenger_event"><input type="hidden" name="assignment_id" value="<?= (int) $a['assignment_id'] ?>"><input type="hidden" name="itinerary_id" value="<?= (int) $it['id'] ?>"><input type="hidden" name="event_code" value="alight">
                          <button class="button secondary fleet-btn-sm" type="submit">پیاده شد</button>
                        </form>
                      <?php endif; ?>
                    </span>
                  </li>
                <?php endforeach; ?>
              </ul>
            </div>
          </div>
          <form method="post" class="fleet-inline" style="margin-top:8px">
            <?= csrf_field() ?><input type="hidden" name="action" value="driver_issue"><input type="hidden" name="assignment_id" value="<?= (int) $a['assignment_id'] ?>">
            <input name="reason" required placeholder="گزارش تأخیر، ترافیک یا مشکل خودرو..." style="max-width:340px;flex:1">
            <button class="button secondary fleet-btn-sm" type="submit">ثبت گزارش مشکل</button>
          </form>
        </article>
      <?php endforeach; endif; ?>
    </section>

    <?php if ($myExecRuns): ?>
      <section class="fleet-card">
        <h2>سرویس‌های مدیران من</h2>
        <?php foreach ($myExecRuns as $er):
            $snapQ = $pdo->prepare("SELECT metadata_json FROM fleet_executive_run_events WHERE run_id=? AND event_code='plan_snapshot' ORDER BY id ASC LIMIT 1");
            $snapQ->execute([(int) $er['id']]);
            $snap = json_decode((string) $snapQ->fetchColumn(), true) ?: [];
            $snapStops = is_array($snap['stops'] ?? null) ? $snap['stops'] : [];
            $evQ = $pdo->prepare("SELECT service_stop_id, event_code FROM fleet_executive_run_events WHERE run_id=? AND event_code IN ('stop_completed','stop_skipped')");
            $evQ->execute([(int) $er['id']]);
            $doneMap = [];
            foreach ($evQ->fetchAll(PDO::FETCH_ASSOC) as $ev) $doneMap[(int) $ev['service_stop_id']] = (string) $ev['event_code'];
        ?>
          <article class="fleet-mission-box">
            <header>
              <div>
                <strong><?= e($er['service_title'] . ' (' . ($er['service_period'] === 'morning' ? 'صبح' : 'عصر') . ')') ?></strong>
                <span class="fleet-pill <?= e(fleet_status_pill_class((string) $er['status'])) ?>"><?= e(fleet_label_status((string) $er['status'])) ?></span>
                <div class="fleet-muted"><?= e(fleet_fmt_date((string) $er['service_date']) . ' · نوبت ' . $er['run_no'] . ' · ' . fleet_fmt_dt((string) $er['planned_start']) . ' تا ' . fleet_fmt_dt((string) $er['planned_end'])) ?></div>
              </div>
              <div class="fleet-inline">
                <?php if ($er['status'] === 'planned'): ?>
                  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="driver_start_exec_run"><input type="hidden" name="run_id" value="<?= (int) $er['id'] ?>"><button class="button fleet-btn-sm" type="submit">شروع سرویس</button></form>
                <?php elseif ($er['status'] === 'in_progress'): ?>
                  <form method="post" data-confirm="پایان سرویس مدیران ثبت شود؟"><?= csrf_field() ?><input type="hidden" name="action" value="driver_complete_exec_run"><input type="hidden" name="run_id" value="<?= (int) $er['id'] ?>"><button class="button fleet-btn-sm" type="submit">پایان سرویس</button></form>
                <?php endif; ?>
              </div>
            </header>
            <ul class="fleet-stop-list">
              <?php foreach ($snapStops as $ss):
                  $sid = (int) ($ss['id'] ?? 0);
                  $stCode = $doneMap[$sid] ?? '';
                  $isMemberStop = !empty($ss['member_id']);
              ?>
                <li>
                  <span>#<?= (int) ($ss['sequence_no'] ?? 0) ?> · <?= e(fleet_label_stop_type((string) ($ss['stop_type'] ?? ''))) ?> — <?= $isMemberStop ? e((string) ($ss['member_name_snapshot'] ?? 'عضو #' . $ss['member_id'])) : 'توقف سازمانی' ?></span>
                  <span class="fleet-inline">
                    <?php if ($stCode === 'stop_completed'): ?>
                      <span class="fleet-pill">تکمیل شد</span>
                    <?php elseif ($stCode === 'stop_skipped'): ?>
                      <span class="fleet-pill warn">غایب / رد شد</span>
                    <?php else: ?>
                      <?php if ($er['status'] === 'in_progress'): ?>
                        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="driver_complete_exec_stop"><input type="hidden" name="run_id" value="<?= (int) $er['id'] ?>"><input type="hidden" name="stop_id" value="<?= $sid ?>"><button class="button fleet-btn-sm" type="submit">تکمیل توقف</button></form>
                      <?php endif; ?>
                      <?php if ($isMemberStop): ?>
                        <form method="post" class="fleet-inline" data-confirm="غیبت/رد شدن این توقف ثبت شود؟">
                          <?= csrf_field() ?><input type="hidden" name="action" value="driver_skip_exec_stop"><input type="hidden" name="run_id" value="<?= (int) $er['id'] ?>"><input type="hidden" name="stop_id" value="<?= $sid ?>">
                          <input name="reason" required placeholder="علت غیبت">
                          <button class="button secondary fleet-btn-sm" type="submit">غایب</button>
                        </form>
                      <?php endif; ?>
                    <?php endif; ?>
                  </span>
                </li>
              <?php endforeach; ?>
            </ul>
          </article>
        <?php endforeach; ?>
      </section>
    <?php endif; ?>

  <?php elseif ($sub === 'drivers'):
      $canManageDrivers = user_can($user, 'fleet.driver.manage');
      $canPresence = user_can($user, 'fleet.driver.presence');
      $canManualRes = user_can_any($user, ['fleet.driver.manage', 'fleet.dispatch.assign']);
      $drivers = $pdo->query("SELECT d.*, u.full_name, u.username, v.vehicle_code, v.plate_number, p.status AS today_presence, p.note AS presence_note FROM fleet_drivers d JOIN users u ON u.id=d.user_id LEFT JOIN fleet_vehicles v ON v.id=d.default_vehicle_id LEFT JOIN fleet_driver_presence p ON p.driver_id=d.id AND p.work_date=CURRENT_DATE() ORDER BY d.is_active DESC, u.full_name ASC")->fetchAll(PDO::FETCH_ASSOC);
      $freeVehicles = $pdo->query("SELECT v.id, v.vehicle_code, v.plate_number, v.operational_capacity FROM fleet_vehicles v WHERE v.is_active=1 AND v.status='active' AND NOT EXISTS (SELECT 1 FROM fleet_drivers d WHERE d.default_vehicle_id=v.id) ORDER BY v.vehicle_code")->fetchAll(PDO::FETCH_ASSOC);
      $candidateUsers = $pdo->query("SELECT u.id, u.full_name, u.username FROM users u WHERE u.is_active=1 AND u.auth_source <> 'food' AND NOT EXISTS (SELECT 1 FROM fleet_drivers d WHERE d.user_id=u.id) ORDER BY u.full_name LIMIT 300")->fetchAll(PDO::FETCH_ASSOC);
      $manualDriverRes = $pdo->query("SELECT r.*, u.full_name AS driver_name FROM fleet_driver_reservations r JOIN fleet_drivers d ON d.id=r.driver_id JOIN users u ON u.id=d.user_id WHERE r.source_type='manual' AND r.status IN ('active','confirmed') AND r.ends_at >= NOW() ORDER BY r.starts_at ASC LIMIT 60")->fetchAll(PDO::FETCH_ASSOC);
  ?>
    <section class="fleet-card">
      <h2>رانندگان ناوگان و حضور امروز (<?= count($drivers) ?>)</h2>
      <div class="fleet-table-wrap"><table class="fleet-table">
        <thead><tr><th>نام راننده</th><th>خودروی ثابت</th><th>وضعیت</th><th>حضور امروز</th><th>عملیات</th></tr></thead>
        <tbody>
        <?php foreach ($drivers as $d): ?>
          <tr>
            <td><strong><?= e((string) $d['full_name']) ?></strong><br><span class="fleet-muted fleet-mono"><?= e((string) $d['username']) ?></span></td>
            <td><?= $d['vehicle_code'] ? e($d['vehicle_code'] . ' — ' . $d['plate_number']) : '<span class="fleet-muted">بدون خودرو</span>' ?></td>
            <td><span class="fleet-pill <?= (int) $d['is_active'] === 1 ? '' : 'bad' ?>"><?= (int) $d['is_active'] === 1 ? 'فعال' : 'غیرفعال' ?></span></td>
            <td>
              <?php if ($d['today_presence']): ?><span class="fleet-pill <?= e(fleet_status_pill_class((string) $d['today_presence'])) ?>"><?= e(fleet_label_status((string) $d['today_presence'])) ?></span><?php else: ?><span class="fleet-pill warn">ثبت‌نشده</span><?php endif; ?>
              <?php if ($canPresence && (int) $d['is_active'] === 1): ?>
                <div class="fleet-inline" style="margin-top:4px">
                  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="set_presence"><input type="hidden" name="driver_id" value="<?= (int) $d['id'] ?>"><input type="hidden" name="status" value="present"><button class="button fleet-btn-sm" type="submit">حاضر</button></form>
                  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="set_presence"><input type="hidden" name="driver_id" value="<?= (int) $d['id'] ?>"><input type="hidden" name="status" value="absent"><button class="button secondary fleet-btn-sm" type="submit">غایب</button></form>
                </div>
              <?php endif; ?>
            </td>
            <td>
              <?php if ($canManageDrivers && (int) $d['is_active'] === 1): ?>
                <details class="fleet-details">
                  <summary>مدیریت / تغییر خودرو</summary>
                  <div class="fleet-details-box">
                    <?php if ($freeVehicles): ?>
                      <form method="post" class="fleet-inline" style="margin-bottom:6px">
                        <?= csrf_field() ?><input type="hidden" name="action" value="change_driver_vehicle"><input type="hidden" name="driver_id" value="<?= (int) $d['id'] ?>">
                        <select name="vehicle_id" required><?php foreach ($freeVehicles as $fv): ?><option value="<?= (int) $fv['id'] ?>"><?= e($fv['vehicle_code'] . ' — ' . $fv['plate_number']) ?></option><?php endforeach; ?></select>
                        <input name="reason" required placeholder="علت تغییر">
                        <button class="button fleet-btn-sm" type="submit">تغییر خودرو</button>
                      </form>
                    <?php endif; ?>
                    <form method="post" class="fleet-inline" data-confirm="این راننده غیرفعال شود و خودروی ثابت او آزاد گردد؟">
                      <?= csrf_field() ?><input type="hidden" name="action" value="deactivate_driver"><input type="hidden" name="driver_id" value="<?= (int) $d['id'] ?>">
                      <input name="reason" required placeholder="علت غیرفعال‌سازی">
                      <button class="button fleet-btn-sm fleet-btn-danger" type="submit">غیرفعال‌سازی</button>
                    </form>
                  </div>
                </details>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </section>

    <div class="fleet-drawer-row">
      <?php if ($canManageDrivers): ?>
        <details class="fleet-drawer" id="drawerAddDriver"<?= !$drivers ? ' open' : '' ?>>
          <summary>ثبت راننده جدید</summary>
          <div class="fleet-drawer-body">
            <form method="post">
              <?= csrf_field() ?><input type="hidden" name="action" value="save_driver">
              <div class="fleet-grid-even-2">
                <div class="fleet-field"><label>کاربر سامانه</label><select name="user_id" required><option value="">انتخاب کاربر...</option><?php foreach ($candidateUsers as $cu): ?><option value="<?= (int) $cu['id'] ?>"><?= e($cu['full_name'] . ' (' . $cu['username'] . ')') ?></option><?php endforeach; ?></select></div>
                <div class="fleet-field"><label>خودروی ثابت آزاد</label><select name="vehicle_id" required><option value="">انتخاب خودرو...</option><?php foreach ($freeVehicles as $fv): ?><option value="<?= (int) $fv['id'] ?>"><?= e($fv['vehicle_code'] . ' — ' . $fv['plate_number'] . ' (ظرفیت ' . $fv['operational_capacity'] . ')') ?></option><?php endforeach; ?></select></div>
              </div>
              <?php if (!$freeVehicles): ?><p class="fleet-muted" style="margin-top:8px">خودروی آزاد برای اتصال وجود ندارد؛ ابتدا از بخش «خودروها» خودروی جدید ثبت کنید.</p><?php endif; ?>
              <button class="button" type="submit" style="margin-top:12px">ثبت راننده</button>
            </form>
          </div>
        </details>
      <?php endif; ?>

      <?php if ($canManualRes): ?>
        <details class="fleet-drawer"<?= $manualDriverRes ? ' open' : '' ?>>
          <summary>ثبت مرخصی یا عدم دسترسی راننده<?= $manualDriverRes ? ' (' . count($manualDriverRes) . ' مورد فعال)' : '' ?></summary>
          <div class="fleet-drawer-body">
            <form method="post">
              <?= csrf_field() ?><input type="hidden" name="action" value="create_manual_reservation"><input type="hidden" name="target_type" value="driver">
              <div class="fleet-grid">
                <div class="fleet-field"><label>راننده</label><select name="target_id" required><?php foreach ($drivers as $d): if ((int) $d['is_active'] !== 1) continue; ?><option value="<?= (int) $d['id'] ?>"><?= e((string) $d['full_name']) ?></option><?php endforeach; ?></select></div>
                <div class="fleet-field"><label>نوع</label><select name="reservation_type"><option value="unavailable">عدم دسترسی / مرخصی</option><option value="manual">رزرو دستی</option></select></div>
                <div class="fleet-field"><label>شروع (شمسی)</label><?= fleet_dt_picker_html('starts_at', date('Y-m-d H:i'), true) ?></div>
                <div class="fleet-field"><label>پایان (شمسی)</label><?= fleet_dt_picker_html('ends_at', date('Y-m-d H:i', time() + 7200), true) ?></div>
              </div>
              <div class="fleet-field" style="margin-top:10px"><label>توضیح / علت *</label><input name="note" required placeholder="مثلاً مرخصی ساعتی"></div>
              <button class="button secondary" type="submit" style="margin-top:10px">ثبت بازه عدم دسترسی</button>
            </form>
            <?php if ($manualDriverRes): ?>
              <h3>بازه‌های فعال</h3>
              <ul class="fleet-stop-list">
                <?php foreach ($manualDriverRes as $mr): ?>
                  <li>
                    <span><strong><?= e((string) $mr['driver_name']) ?></strong> · <span class="fleet-mono" title="<?= e($mr['starts_at'] . ' - ' . $mr['ends_at']) ?>"><?= e(fleet_fmt_dt((string) $mr['starts_at']) . ' تا ' . fleet_fmt_dt((string) $mr['ends_at'])) ?></span> — <?= e((string) $mr['note']) ?></span>
                    <form method="post" class="fleet-inline" data-confirm="این رزرو دستی لغو شود؟"><?= csrf_field() ?><input type="hidden" name="action" value="cancel_manual_reservation"><input type="hidden" name="target_type" value="driver"><input type="hidden" name="reservation_id" value="<?= (int) $mr['id'] ?>"><input name="reason" required placeholder="علت"><button class="button fleet-btn-sm fleet-btn-danger" type="submit">لغو</button></form>
                  </li>
                <?php endforeach; ?>
              </ul>
            <?php endif; ?>
          </div>
        </details>
      <?php endif; ?>
    </div>

    <?php
      $dvhRows = fleet_driver_vehicle_history_rows($user, 50);
      $dseRows = fleet_driver_status_event_rows($user, 50);
    ?>
    <section class="fleet-card">
      <div class="fleet-grid-2">
        <details class="fleet-details">
          <summary>تاریخچهٔ تغییر خودروی ثابت رانندگان (<?= count($dvhRows) ?>)</summary>
          <div class="fleet-table-wrap fleet-details-box">
            <?php if (!$dvhRows): ?><p class="fleet-muted">سابقه‌ای ثبت نشده است.</p><?php else: ?>
              <table class="fleet-table">
                <thead><tr><th>راننده</th><th>خودرو / پلاک</th><th>شروع</th><th>پایان</th><th>علت / ثبت‌کننده</th></tr></thead>
                <tbody>
                <?php foreach ($dvhRows as $h): ?>
                  <tr>
                    <td><?= e((string) $h['driver_name']) ?></td>
                    <td><?= e($h['vehicle_code'] . ' · ' . $h['plate_number']) ?></td>
                    <td class="fleet-mono" dir="ltr"><?= e(fleet_fmt_dt((string) $h['starts_at'])) ?></td>
                    <td class="fleet-mono" dir="ltr"><?= $h['ends_at'] ? e(fleet_fmt_dt((string) $h['ends_at'])) : '<span class="fleet-pill">جاری</span>' ?></td>
                    <td><?= e((string) ($h['change_reason'] ?? '—')) ?><?php if (!empty($h['actor_name'])): ?><br><span class="fleet-muted"><?= e((string) $h['actor_name']) ?></span><?php endif; ?></td>
                  </tr>
                <?php endforeach; ?>
                </tbody>
              </table>
            <?php endif; ?>
          </div>
        </details>
        <details class="fleet-details">
          <summary>تاریخچهٔ رویدادهای وضعیت عملیاتی رانندگان (<?= count($dseRows) ?>)</summary>
          <div class="fleet-table-wrap fleet-details-box">
            <?php if (!$dseRows): ?><p class="fleet-muted">رویدادی ثبت نشده است.</p><?php else: ?>
              <table class="fleet-table">
                <thead><tr><th>راننده</th><th>وضعیت</th><th>شروع</th><th>پایان</th><th>منبع / توضیح</th></tr></thead>
                <tbody>
                <?php foreach ($dseRows as $ev): ?>
                  <tr>
                    <td><?= e((string) $ev['driver_name']) ?></td>
                    <td><span class="fleet-pill <?= e(fleet_status_pill_class((string) $ev['status'])) ?>"><?= e(fleet_label_status((string) $ev['status'])) ?></span></td>
                    <td class="fleet-mono" dir="ltr"><?= e(fleet_fmt_dt((string) $ev['started_at'])) ?></td>
                    <td class="fleet-mono" dir="ltr"><?= $ev['ended_at'] ? e(fleet_fmt_dt((string) $ev['ended_at'])) : '<span class="fleet-pill info">فعلی</span>' ?></td>
                    <td><span class="fleet-mono"><?= e($ev['source_type'] . ($ev['source_id'] ? (' #' . $ev['source_id']) : '')) ?></span><br><span class="fleet-muted"><?= e((string) ($ev['reason'] ?? '')) ?></span></td>
                  </tr>
                <?php endforeach; ?>
                </tbody>
              </table>
            <?php endif; ?>
          </div>
        </details>
      </div>
    </section>

  <?php elseif ($sub === 'vehicles'):
      $canManageVeh = user_can($user, 'fleet.vehicle.manage');
      $canManualVeh = user_can_any($user, ['fleet.vehicle.manage', 'fleet.dispatch.assign']);
      $vehicles = $pdo->query("SELECT v.*, u.full_name AS assigned_driver FROM fleet_vehicles v LEFT JOIN fleet_drivers d ON d.default_vehicle_id=v.id AND d.is_active=1 LEFT JOIN users u ON u.id=d.user_id ORDER BY v.status='active' DESC, v.vehicle_code ASC")->fetchAll(PDO::FETCH_ASSOC);
      $manualVehRes = $pdo->query("SELECT r.*, v.vehicle_code, v.plate_number FROM fleet_vehicle_reservations r JOIN fleet_vehicles v ON v.id=r.vehicle_id WHERE r.source_type='manual' AND r.status IN ('active','confirmed') AND r.ends_at >= NOW() ORDER BY r.starts_at ASC LIMIT 60")->fetchAll(PDO::FETCH_ASSOC);
  ?>
    <section class="fleet-card">
      <h2>فهرست خودروهای ناوگان (<?= count($vehicles) ?>)</h2>
      <div class="fleet-table-wrap"><table class="fleet-table">
        <thead><tr><th>کد</th><th>پلاک</th><th>نوع / مدل</th><th>سال</th><th>ظرفیت (عملیاتی/کل)</th><th>راننده ثابت</th><th>وضعیت</th><th>مدیریت</th></tr></thead>
        <tbody>
        <?php foreach ($vehicles as $v): ?>
          <tr>
            <td class="fleet-mono"><?= e((string) $v['vehicle_code']) ?></td>
            <td><strong><?= e((string) $v['plate_number']) ?></strong></td>
            <td><?= e(trim((string) ($v['vehicle_type'] . ' ' . ($v['make'] ?? '') . ' ' . ($v['model'] ?? '')))) ?></td>
            <td class="fleet-mono"><?= e((string) ($v['model_year'] ?? '—')) ?></td>
            <td><?= (int) $v['operational_capacity'] ?> / <?= (int) $v['seat_capacity'] ?></td>
            <td><?= e((string) ($v['assigned_driver'] ?? 'آزاد')) ?></td>
            <td><span class="fleet-pill <?= e(fleet_status_pill_class((string) $v['status'])) ?>"><?= e(fleet_label_status((string) $v['status'])) ?></span></td>
            <td>
              <?php if ($canManageVeh): ?>
                <details class="fleet-details">
                  <summary>ویرایش / تغییر وضعیت</summary>
                  <div class="fleet-details-box">
                    <form method="post" style="margin-bottom:8px">
                      <?= csrf_field() ?><input type="hidden" name="action" value="update_vehicle"><input type="hidden" name="vehicle_id" value="<?= (int) $v['id'] ?>">
                      <div class="fleet-inline">
                        <input name="plate_number" value="<?= e((string) $v['plate_number']) ?>" required placeholder="پلاک">
                        <input name="vehicle_type" value="<?= e((string) $v['vehicle_type']) ?>" required placeholder="نوع">
                        <input name="make" value="<?= e((string) ($v['make'] ?? '')) ?>" placeholder="برند">
                        <input name="model" value="<?= e((string) ($v['model'] ?? '')) ?>" placeholder="مدل">
                        <input name="model_year" type="number" min="1350" max="2100" value="<?= e((string) ($v['model_year'] ?? '')) ?>" placeholder="سال" style="max-width:90px">
                        <input name="seat_capacity" type="number" min="1" max="60" value="<?= (int) $v['seat_capacity'] ?>" required style="max-width:75px" title="ظرفیت کل">
                        <input name="operational_capacity" type="number" min="1" max="60" value="<?= (int) $v['operational_capacity'] ?>" required style="max-width:75px" title="ظرفیت عملیاتی">
                        <button class="button fleet-btn-sm" type="submit">ذخیره</button>
                      </div>
                    </form>
                    <form method="post" class="fleet-inline">
                      <?= csrf_field() ?><input type="hidden" name="action" value="set_vehicle_status"><input type="hidden" name="vehicle_id" value="<?= (int) $v['id'] ?>">
                      <select name="status"><?php foreach (['active','maintenance','inactive'] as $st): ?><option value="<?= e($st) ?>" <?= $v['status'] === $st ? 'selected' : '' ?>><?= e(fleet_label_status($st)) ?></option><?php endforeach; ?></select>
                      <input name="reason" required placeholder="علت تغییر وضعیت">
                      <button class="button secondary fleet-btn-sm" type="submit">تغییر وضعیت</button>
                    </form>
                  </div>
                </details>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </section>

    <div class="fleet-drawer-row">
      <?php if ($canManageVeh): ?>
        <details class="fleet-drawer" id="drawerAddVehicle"<?= !$vehicles ? ' open' : '' ?>>
          <summary>ثبت خودروی جدید</summary>
          <div class="fleet-drawer-body">
            <form method="post">
              <?= csrf_field() ?><input type="hidden" name="action" value="save_vehicle">
              <div class="fleet-grid">
                <div class="fleet-field"><label>کد خودرو (انگلیسی) *</label><input name="vehicle_code" required placeholder="CAR-01" dir="ltr" data-fa-digits="off"></div>
                <div class="fleet-field"><label>شماره پلاک *</label><input name="plate_number" required placeholder="۱۲ب۳۴۵-۱۱"></div>
                <div class="fleet-field"><label>نوع خودرو *</label><input name="vehicle_type" required placeholder="سواری / ون / مینی‌بوس"></div>
                <div class="fleet-field"><label>برند</label><input name="make" placeholder="ایران‌خودرو"></div>
                <div class="fleet-field"><label>مدل</label><input name="model" placeholder="دنا / پژو"></div>
                <div class="fleet-field"><label>سال ساخت (۱۳۵۰ تا ۲۱۰۰)</label><input name="model_year" type="number" min="1350" max="2100" placeholder="1403" dir="ltr"></div>
                <div class="fleet-field"><label>ظرفیت کل صندلی *</label><input name="seat_capacity" type="number" min="1" max="60" value="4" required dir="ltr"></div>
                <div class="fleet-field"><label>ظرفیت عملیاتی مسافر *</label><input name="operational_capacity" type="number" min="1" max="60" value="3" required dir="ltr"></div>
              </div>
              <div class="fleet-field" style="margin-top:10px"><label>یادداشت</label><input name="notes" maxlength="1000"></div>
              <button class="button" type="submit" style="margin-top:12px">ثبت خودرو</button>
            </form>
          </div>
        </details>
      <?php endif; ?>

      <?php if ($canManualVeh): ?>
        <details class="fleet-drawer"<?= $manualVehRes ? ' open' : '' ?>>
          <summary>ثبت تعمیرات زمان‌بندی‌شده یا رزرو دستی خودرو<?= $manualVehRes ? ' (' . count($manualVehRes) . ' مورد فعال)' : '' ?></summary>
          <div class="fleet-drawer-body">
            <form method="post">
              <?= csrf_field() ?><input type="hidden" name="action" value="create_manual_reservation"><input type="hidden" name="target_type" value="vehicle">
              <div class="fleet-grid">
                <div class="fleet-field"><label>خودرو</label><select name="target_id" required><?php foreach ($vehicles as $v): if ((int) $v['is_active'] !== 1) continue; ?><option value="<?= (int) $v['id'] ?>"><?= e($v['vehicle_code'] . ' — ' . $v['plate_number']) ?></option><?php endforeach; ?></select></div>
                <div class="fleet-field"><label>نوع</label><select name="reservation_type"><option value="maintenance">تعمیرات دوره‌ای</option><option value="unavailable">عدم دسترسی</option><option value="manual">رزرو دستی</option></select></div>
                <div class="fleet-field"><label>شروع (شمسی)</label><?= fleet_dt_picker_html('starts_at', date('Y-m-d H:i'), true) ?></div>
                <div class="fleet-field"><label>پایان (شمسی)</label><?= fleet_dt_picker_html('ends_at', date('Y-m-d H:i', time() + 7200), true) ?></div>
              </div>
              <div class="fleet-field" style="margin-top:10px"><label>توضیح / علت *</label><input name="note" required placeholder="مثلاً سرویس روغن و معاینه فنی"></div>
              <button class="button secondary" type="submit" style="margin-top:10px">ثبت رزرو دستی</button>
            </form>
            <?php if ($manualVehRes): ?>
              <h3>رزروهای فعال</h3>
              <ul class="fleet-stop-list">
                <?php foreach ($manualVehRes as $mr): ?>
                  <li>
                    <span><strong><?= e($mr['vehicle_code'] . ' · ' . $mr['plate_number']) ?></strong> · <span class="fleet-mono" title="<?= e($mr['starts_at'] . ' - ' . $mr['ends_at']) ?>"><?= e(fleet_fmt_dt((string) $mr['starts_at']) . ' تا ' . fleet_fmt_dt((string) $mr['ends_at'])) ?></span> — <?= e((string) $mr['note']) ?></span>
                    <form method="post" class="fleet-inline" data-confirm="این رزرو دستی لغو شود؟"><?= csrf_field() ?><input type="hidden" name="action" value="cancel_manual_reservation"><input type="hidden" name="target_type" value="vehicle"><input type="hidden" name="reservation_id" value="<?= (int) $mr['id'] ?>"><input name="reason" required placeholder="علت"><button class="button fleet-btn-sm fleet-btn-danger" type="submit">لغو</button></form>
                  </li>
                <?php endforeach; ?>
              </ul>
            <?php endif; ?>
          </div>
        </details>
      <?php endif; ?>
    </div>

    <?php $vshRows = fleet_vehicle_status_history_rows($user, 60); ?>
    <section class="fleet-card">
      <details class="fleet-details">
        <summary>تاریخچهٔ تغییر وضعیت خودروها (<?= count($vshRows) ?>)</summary>
        <div class="fleet-table-wrap fleet-details-box">
          <?php if (!$vshRows): ?><p class="fleet-muted">سابقه‌ای ثبت نشده است.</p><?php else: ?>
            <table class="fleet-table">
              <thead><tr><th>خودرو / پلاک</th><th>وضعیت</th><th>شروع</th><th>پایان</th><th>یادداشت / ثبت‌کننده</th></tr></thead>
              <tbody>
              <?php foreach ($vshRows as $vh): ?>
                <tr>
                  <td><?= e($vh['vehicle_code'] . ' · ' . $vh['plate_number']) ?></td>
                  <td><span class="fleet-pill <?= e(fleet_status_pill_class((string) $vh['status'])) ?>"><?= e(fleet_label_status((string) $vh['status'])) ?></span></td>
                  <td class="fleet-mono" dir="ltr"><?= e(fleet_fmt_dt((string) $vh['started_at'])) ?></td>
                  <td class="fleet-mono" dir="ltr"><?= $vh['ended_at'] ? e(fleet_fmt_dt((string) $vh['ended_at'])) : '<span class="fleet-pill">جاری</span>' ?></td>
                  <td><?= e((string) ($vh['note'] ?? '—')) ?><?php if (!empty($vh['actor_name'])): ?><br><span class="fleet-muted"><?= e((string) $vh['actor_name']) ?></span><?php endif; ?></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          <?php endif; ?>
        </div>
      </details>
    </section>

  <?php elseif ($sub === 'destinations'):
      $canManageDest = user_can($user, 'fleet.destination.manage');
      $canException = user_can($user, 'fleet.destination.exception');
      $destinations = $pdo->query("SELECT * FROM fleet_destinations ORDER BY is_active DESC, destination_type='office' DESC, title ASC")->fetchAll(PDO::FETCH_ASSOC);
      $restrictedDests = array_values(array_filter($destinations, static fn(array $d): bool => (int) $d['is_active'] === 1 && (int) $d['is_restricted'] === 1));
      $activeDrivers = $pdo->query("SELECT d.id, u.full_name FROM fleet_drivers d JOIN users u ON u.id=d.user_id WHERE d.is_active=1 AND u.is_active=1 ORDER BY u.full_name")->fetchAll(PDO::FETCH_ASSOC);
      $perms = $pdo->query("SELECT p.*, u.full_name AS driver_name, dst.title AS destination_title FROM fleet_driver_destination_permissions p JOIN fleet_drivers d ON d.id=p.driver_id JOIN users u ON u.id=d.user_id JOIN fleet_destinations dst ON dst.id=p.destination_id ORDER BY p.is_active DESC, p.id DESC LIMIT 80")->fetchAll(PDO::FETCH_ASSOC);
      $exceptions = $pdo->query("SELECT e.*, u.full_name AS driver_name, dst.title AS destination_title, au.full_name AS approver_name FROM fleet_destination_exceptions e JOIN fleet_drivers d ON d.id=e.driver_id JOIN users u ON u.id=d.user_id JOIN fleet_destinations dst ON dst.id=e.destination_id LEFT JOIN users au ON au.id=e.approved_by ORDER BY (e.revoked_at IS NULL) DESC, e.id DESC LIMIT 60")->fetchAll(PDO::FETCH_ASSOC);
  ?>
    <section class="fleet-card">
      <div class="fleet-card-head">
        <h2>مکان‌های ثبت‌شده (<?= count($destinations) ?>)</h2>
        <?php if ($canViewMap): ?><a class="button secondary fleet-btn-sm" href="fleet-map.php">ثبت مکان با کلیک روی نقشه</a><?php endif; ?>
      </div>
      <div class="fleet-alert info" style="margin-bottom:14px">
        ثبت مکان در این بخش <strong>اختیاری</strong> است؛ کاربران می‌توانند هنگام ثبت درخواست خودرو، مبدأ و مقصد را به‌صورت دستی تایپ کنند. ثبت مکان‌های پرتکرار صرفاً برای انتخاب سریع‌تر، محاسبهٔ مسیر روی نقشه و کنترل مجوز مکان‌های محدود کاربرد دارد.
      </div>
      <?php if (!$destinations): ?>
        <div class="fleet-empty"><strong>هنوز مکانی ثبت نشده است</strong><p>برای دسترسی سریع کاربران به ساختمان‌ها و مقاصد پرتکرار، اولین مکان را از فرم زیر اضافه کنید.</p></div>
      <?php else: ?>
      <div class="fleet-table-wrap"><table class="fleet-table">
        <thead><tr><th>کد</th><th>عنوان / نشانی</th><th>نوع</th><th>وضعیت</th><th>مدیریت</th></tr></thead>
        <tbody>
        <?php foreach ($destinations as $d): ?>
          <tr>
            <td class="fleet-mono"><?= e((string) $d['destination_code']) ?></td>
            <td><strong><?= e((string) $d['title']) ?></strong><?php if ((int) $d['is_restricted'] === 1): ?> <span class="fleet-pill bad">نیازمند مجوز</span><?php endif; ?><br><span class="fleet-muted"><?= e((string) ($d['address_snapshot'] ?? '')) ?></span></td>
            <td><?= e(fleet_label_destination_type((string) $d['destination_type'])) ?></td>
            <td><span class="fleet-pill <?= (int) $d['is_active'] === 1 ? '' : 'bad' ?>"><?= (int) $d['is_active'] === 1 ? 'فعال' : 'غیرفعال' ?></span></td>
            <td>
              <?php if ($canManageDest): ?>
                <details class="fleet-details">
                  <summary>ویرایش / وضعیت</summary>
                  <div class="fleet-details-box">
                    <form method="post" class="fleet-inline" style="margin-bottom:6px">
                      <?= csrf_field() ?><input type="hidden" name="action" value="update_destination"><input type="hidden" name="destination_id" value="<?= (int) $d['id'] ?>">
                      <input name="title" value="<?= e((string) $d['title']) ?>" required>
                      <select name="destination_type"><?php foreach (['office','city','restricted','other'] as $dt): ?><option value="<?= e($dt) ?>" <?= $d['destination_type'] === $dt ? 'selected' : '' ?>><?= e(fleet_label_destination_type($dt)) ?></option><?php endforeach; ?></select>
                      <input name="address_snapshot" value="<?= e((string) ($d['address_snapshot'] ?? '')) ?>" placeholder="نشانی">
                      <label class="fleet-check"><input type="checkbox" name="is_restricted" value="1" <?= (int) $d['is_restricted'] === 1 ? 'checked' : '' ?>> محدود</label>
                      <button class="button fleet-btn-sm" type="submit">ذخیره</button>
                    </form>
                    <form method="post" class="fleet-inline" data-confirm="وضعیت فعال/غیرفعال این مکان تغییر کند؟">
                      <?= csrf_field() ?><input type="hidden" name="action" value="toggle_destination_active"><input type="hidden" name="destination_id" value="<?= (int) $d['id'] ?>"><input type="hidden" name="is_active" value="<?= (int) $d['is_active'] === 1 ? '0' : '1' ?>">
                      <input name="reason" placeholder="توضیح (اختیاری)">
                      <button class="button secondary fleet-btn-sm" type="submit"><?= (int) $d['is_active'] === 1 ? 'غیرفعال‌کردن' : 'فعال‌کردن' ?></button>
                    </form>
                  </div>
                </details>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php endif; ?>
    </section>

    <div class="fleet-drawer-row">
      <?php if ($canManageDest): ?>
        <details class="fleet-drawer" id="drawerAddDest"<?= !$destinations ? ' open' : '' ?>>
          <summary>ثبت مکان سازمانی جدید</summary>
          <div class="fleet-drawer-body">
            <form method="post">
              <?= csrf_field() ?><input type="hidden" name="action" value="save_destination">
              <div class="fleet-grid">
                <div class="fleet-field"><label>کد مکان (انگلیسی) *</label><input name="destination_code" required placeholder="HQ-TEH" dir="ltr" data-fa-digits="off"></div>
                <div class="fleet-field"><label>عنوان مکان *</label><input name="title" required placeholder="ساختمان مرکزی"></div>
                <div class="fleet-field"><label>نوع مکان</label><select name="destination_type"><option value="office">اداری / سازمانی</option><option value="city">شهری</option><option value="restricted">محدود (نیازمند مجوز)</option><option value="other">سایر</option></select></div>
                <div class="fleet-field"><label>شناسه نقشه <?= $geoConfigured ? '*' : '(اختیاری — تولید خودکار)' ?></label><input name="geo_ref" <?= $geoConfigured ? 'required' : '' ?> placeholder="<?= $geoConfigured ? 'شناسه از نقشه آفلاین' : 'خالی بگذارید' ?>" dir="ltr" data-fa-digits="off"></div>
              </div>
              <div class="fleet-field" style="margin-top:10px"><label>نشانی نمایشی</label><input name="address_snapshot" maxlength="500" placeholder="مثلاً خیابان آزادی، ساختمان شماره ۱"></div>
              <label class="fleet-check"><input type="checkbox" name="is_restricted" value="1"> مکان محدود است (ورود نیازمند مجوز راننده)</label>
              <button class="button" type="submit" style="margin-top:10px">ثبت مکان</button>
            </form>
          </div>
        </details>

        <details class="fleet-drawer"<?= $perms ? ' open' : '' ?>>
          <summary>مجوزهای دائمی رانندگان برای مکان‌های محدود<?= $perms ? ' (' . count($perms) . ')' : '' ?></summary>
          <div class="fleet-drawer-body">
            <?php if ($restrictedDests): ?>
              <form method="post" style="margin-bottom:12px">
                <?= csrf_field() ?><input type="hidden" name="action" value="grant_destination_permission">
                <div class="fleet-grid">
                  <div class="fleet-field"><label>راننده</label><select name="driver_id" required><?php foreach ($activeDrivers as $ad): ?><option value="<?= (int) $ad['id'] ?>"><?= e((string) $ad['full_name']) ?></option><?php endforeach; ?></select></div>
                  <div class="fleet-field"><label>مکان محدود</label><select name="destination_id" required><?php foreach ($restrictedDests as $rd): ?><option value="<?= (int) $rd['id'] ?>"><?= e((string) $rd['title']) ?></option><?php endforeach; ?></select></div>
                  <div class="fleet-field"><label>شروع اعتبار (شمسی)</label><?= fleet_dt_picker_html('valid_from', date('Y-m-d H:i'), true) ?></div>
                  <div class="fleet-field"><label>پایان اعتبار (اختیاری)</label><?= fleet_dt_picker_html('valid_until', null, false) ?></div>
                </div>
                <div class="fleet-field" style="margin-top:8px"><label>دلیل</label><input name="reason" placeholder="حکم یا مجوز ورود"></div>
                <button class="button fleet-btn-sm" type="submit" style="margin-top:10px">اعطای مجوز</button>
              </form>
            <?php else: ?><p class="fleet-muted">مکان محدود فعالی تعریف نشده است.</p><?php endif; ?>
            <?php if ($perms): ?>
              <ul class="fleet-stop-list">
                <?php foreach ($perms as $p): ?>
                  <li>
                    <span><strong><?= e((string) $p['driver_name']) ?></strong> ← <?= e((string) $p['destination_title']) ?> <span class="fleet-pill <?= (int) $p['is_active'] === 1 ? '' : 'bad' ?>"><?= (int) $p['is_active'] === 1 ? 'فعال' : 'لغوشده' ?></span><br><span class="fleet-muted fleet-mono"><?= e(fleet_fmt_dt((string) $p['valid_from']) . ' تا ' . ($p['valid_until'] ? fleet_fmt_dt((string) $p['valid_until']) : 'نامحدود')) ?></span></span>
                    <?php if ((int) $p['is_active'] === 1): ?>
                      <form method="post" class="fleet-inline" data-confirm="این مجوز لغو شود؟"><?= csrf_field() ?><input type="hidden" name="action" value="revoke_destination_permission"><input type="hidden" name="permission_id" value="<?= (int) $p['id'] ?>"><input name="reason" required placeholder="علت لغو"><button class="button fleet-btn-sm fleet-btn-danger" type="submit">لغو</button></form>
                    <?php endif; ?>
                  </li>
                <?php endforeach; ?>
              </ul>
            <?php endif; ?>
          </div>
        </details>
      <?php endif; ?>

    <?php if ($canException): ?>
      <details class="fleet-drawer"<?= $exceptions ? ' open' : '' ?>>
        <summary>مجوزهای موقت (استثنا) برای مکان‌های محدود<?= $exceptions ? ' (' . count($exceptions) . ')' : '' ?></summary>
        <div class="fleet-drawer-body">
        <?php if ($restrictedDests): ?>
          <form method="post" style="margin-bottom:12px">
            <?= csrf_field() ?><input type="hidden" name="action" value="grant_destination_exception">
            <div class="fleet-grid">
              <div class="fleet-field"><label>راننده</label><select name="driver_id" required><?php foreach ($activeDrivers as $ad): ?><option value="<?= (int) $ad['id'] ?>"><?= e((string) $ad['full_name']) ?></option><?php endforeach; ?></select></div>
              <div class="fleet-field"><label>مکان محدود</label><select name="destination_id" required><?php foreach ($restrictedDests as $rd): ?><option value="<?= (int) $rd['id'] ?>"><?= e((string) $rd['title']) ?></option><?php endforeach; ?></select></div>
              <div class="fleet-field"><label>شروع استثنا (شمسی) *</label><?= fleet_dt_picker_html('valid_from', date('Y-m-d H:i'), true) ?></div>
              <div class="fleet-field"><label>پایان استثنا (شمسی) *</label><?= fleet_dt_picker_html('valid_until', date('Y-m-d H:i', time() + 86400), true) ?></div>
              <div class="fleet-field"><label>شناسه مأموریت (اختیاری)</label><input type="number" name="mission_id" min="1" placeholder="خالی = عمومی در بازه" dir="ltr"></div>
              <div class="fleet-field"><label>دلیل رسمی استثنا *</label><input name="reason" required placeholder="مجوز موردی مسئول حراست/ناوگان"></div>
            </div>
            <button class="button fleet-btn-sm" type="submit" style="margin-top:8px">ثبت استثنای موقت</button>
          </form>
        <?php endif; ?>
        <?php if ($exceptions): ?>
          <div class="fleet-table-wrap"><table class="fleet-table">
            <thead><tr><th>راننده</th><th>مقصد</th><th>بازه اعتبار</th><th>تأییدکننده</th><th>دلیل</th><th>وضعیت / لغو</th></tr></thead>
            <tbody>
            <?php foreach ($exceptions as $ex): ?>
              <tr>
                <td><?= e((string) $ex['driver_name']) ?></td>
                <td><?= e((string) $ex['destination_title']) ?></td>
                <td class="fleet-mono" title="<?= e($ex['valid_from'] . ' - ' . $ex['valid_until']) ?>"><?= e(fleet_fmt_dt((string) $ex['valid_from']) . ' تا ' . fleet_fmt_dt((string) $ex['valid_until'])) ?></td>
                <td><?= e((string) ($ex['approver_name'] ?? '—')) ?></td>
                <td><?= e((string) $ex['reason']) ?></td>
                <td>
                  <?php if ($ex['revoked_at'] === null): ?>
                    <form method="post" class="fleet-inline" data-confirm="این استثنا لغو شود؟"><?= csrf_field() ?><input type="hidden" name="action" value="revoke_destination_exception"><input type="hidden" name="exception_id" value="<?= (int) $ex['id'] ?>"><input name="reason" required placeholder="علت"><button class="button fleet-btn-sm fleet-btn-danger" type="submit">لغو</button></form>
                  <?php else: ?>
                    <span class="fleet-pill bad">لغوشده</span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
        <?php endif; ?>
        </div>
      </details>
    <?php endif; ?>
    </div>

  <?php elseif ($sub === 'executive-services'):
      $canManageExec = user_can($user, 'fleet.executive_service.manage');
      $services = $pdo->query("SELECT * FROM fleet_executive_services ORDER BY is_active DESC, service_period ASC, title ASC")->fetchAll(PDO::FETCH_ASSOC);
      $members = $pdo->query("SELECT m.*, s.title AS service_title, s.service_period FROM fleet_executive_service_members m JOIN fleet_executive_services s ON s.id=m.service_id WHERE m.is_active=1 ORDER BY m.service_id, m.pickup_sequence ASC")->fetchAll(PDO::FETCH_ASSOC);
      $stops = $pdo->query("SELECT st.*, s.title AS service_title, m.member_name_snapshot FROM fleet_executive_service_stops st JOIN fleet_executive_services s ON s.id=st.service_id LEFT JOIN fleet_executive_service_members m ON m.id=st.member_id WHERE st.is_active=1 ORDER BY st.service_id, st.sequence_no ASC")->fetchAll(PDO::FETCH_ASSOC);
      $runs = $pdo->query("SELECT r.*, s.title AS service_title, s.service_period, u.full_name AS driver_name, v.plate_number FROM fleet_executive_service_runs r JOIN fleet_executive_services s ON s.id=r.service_id JOIN fleet_drivers d ON d.id=r.driver_id JOIN users u ON u.id=d.user_id JOIN fleet_vehicles v ON v.id=r.vehicle_id ORDER BY r.service_date DESC, r.id DESC LIMIT 40")->fetchAll(PDO::FETCH_ASSOC);
      // Include active non-food users (keep drivers eligible too if they are members).
      $execUsers = $pdo->query("SELECT id, full_name, username FROM users WHERE is_active=1 AND auth_source <> 'food' ORDER BY full_name LIMIT 400")->fetchAll(PDO::FETCH_ASSOC);
      $activeDrivers = $pdo->query("SELECT d.id, d.default_vehicle_id, u.full_name, v.plate_number, v.operational_capacity FROM fleet_drivers d JOIN users u ON u.id=d.user_id JOIN fleet_vehicles v ON v.id=d.default_vehicle_id WHERE d.is_active=1 AND u.is_active=1 AND v.is_active=1 AND v.status='active' ORDER BY u.full_name")->fetchAll(PDO::FETCH_ASSOC);
      $officeDests = $pdo->query("SELECT geo_ref, title, destination_code FROM fleet_destinations WHERE is_active=1 ORDER BY destination_type='office' DESC, title ASC")->fetchAll(PDO::FETCH_ASSOC);
      $preHomeGeo = strtolower(trim((string) ($_GET['home_geo'] ?? '')));
      if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[1-5][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $preHomeGeo)) {
          $preHomeGeo = '';
      }
      $todayJalali = fleet_jalali_input_value(date('Y-m-d'), false);
  ?>
    <section class="fleet-card">
      <div class="fleet-card-head">
        <h2>سرویس‌های رفت‌وآمد مدیران (<?= count($services) ?>)</h2>
        <?php if ($canManageExec && $canViewMap): ?>
          <a class="button secondary fleet-btn-sm" href="fleet-map.php?mode=pick-home">انتخاب محرمانه منزل روی نقشه</a>
        <?php endif; ?>
      </div>
      <div class="fleet-alert info" style="margin-bottom:12px">حفاظت از حریم خصوصی: نشانی منزل مدیران در نقشهٔ عمومی نمایش یا جست‌وجو نمی‌شود و هنگام محاسبهٔ مسیر تنها مسافت و زمان تقریبی ثبت می‌گردد.</div>
      <?php if ($preHomeGeo !== ''): ?>
        <div class="fleet-alert ok" style="margin-top:8px">شناسه محرمانه منزل ثبت‌شده روی نقشه (<code class="fleet-mono"><?= e($preHomeGeo) ?></code>) به‌صورت خودکار در فرم افزودن عضو قرار گرفت.</div>
      <?php endif; ?>
      <?php if ($services): ?>
        <div class="fleet-table-wrap" style="margin-top:12px"><table class="fleet-table">
          <thead><tr><th>کد</th><th>عنوان سرویس</th><th>نوبت</th><th>ساعت هدف / پنجره</th><th>وضعیت</th><?php if ($canManageExec): ?><th>ویرایش / وضعیت</th><?php endif; ?></tr></thead>
          <tbody>
          <?php foreach ($services as $s): $sActive = (int) $s['is_active'] === 1; ?>
            <tr>
              <td class="fleet-mono"><?= e((string) $s['service_code']) ?></td>
              <td><strong><?= e((string) $s['title']) ?></strong></td>
              <td><?= $s['service_period'] === 'morning' ? 'صبح (منازل ← سازمان)' : 'عصر (سازمان ← منازل)' ?></td>
              <td class="fleet-mono" dir="ltr"><?= e(substr((string) $s['target_time'], 0, 5)) ?> <span class="fleet-muted">(-<?= (int) $s['window_before_minutes'] ?>/+<?= (int) $s['window_after_minutes'] ?>m)</span></td>
              <td><span class="fleet-pill <?= $sActive ? '' : 'bad' ?>"><?= $sActive ? 'فعال' : 'غیرفعال' ?></span></td>
              <?php if ($canManageExec): ?>
              <td>
                <details class="fleet-details"><summary>ویرایش / وضعیت</summary>
                  <div class="fleet-details-box">
                    <form method="post" class="fleet-inline" style="margin-bottom:6px">
                      <?= csrf_field() ?><input type="hidden" name="action" value="update_executive_service"><input type="hidden" name="service_id" value="<?= (int) $s['id'] ?>">
                      <input name="title" value="<?= e((string) $s['title']) ?>" required placeholder="عنوان">
                      <input type="time" name="target_time" value="<?= e(substr((string) $s['target_time'], 0, 5)) ?>" required dir="ltr">
                      <input type="number" name="window_before_minutes" min="0" max="240" value="<?= (int) $s['window_before_minutes'] ?>" title="پنجره قبل (دقیقه)" style="max-width:74px" dir="ltr">
                      <input type="number" name="window_after_minutes" min="0" max="240" value="<?= (int) $s['window_after_minutes'] ?>" title="پنجره بعد (دقیقه)" style="max-width:74px" dir="ltr">
                      <button class="button fleet-btn-sm" type="submit">ذخیره</button>
                    </form>
                    <form method="post" class="fleet-inline" data-confirm="<?= $sActive ? 'این سرویس غیرفعال شود؟' : 'این سرویس دوباره فعال شود؟' ?>">
                      <?= csrf_field() ?><input type="hidden" name="action" value="toggle_executive_service"><input type="hidden" name="service_id" value="<?= (int) $s['id'] ?>"><input type="hidden" name="is_active" value="<?= $sActive ? '0' : '1' ?>">
                      <input name="reason" placeholder="توضیح / علت">
                      <button class="button fleet-btn-sm <?= $sActive ? 'fleet-btn-danger' : 'secondary' ?>" type="submit"><?= $sActive ? 'غیرفعال‌سازی' : 'فعال‌سازی' ?></button>
                    </form>
                  </div>
                </details>
              </td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
      <?php endif; ?>
      <?php if ($canManageExec): ?>
        <details class="fleet-drawer" id="drawerAddExec" style="margin-top:14px"<?= (!$services || $preHomeGeo !== '') ? ' open' : '' ?>>
          <summary>مدیریت و تنظیم سرویس‌ها (تعریف سرویس، اعضا، توقف‌ها و اجرای روزانه)</summary>
          <div class="fleet-drawer-body">
          <div class="fleet-grid-2">
          <form method="post" class="fleet-details-box">
            <h3>۱) تعریف سرویس جدید</h3>
            <?= csrf_field() ?><input type="hidden" name="action" value="save_executive_service">
            <div class="fleet-grid">
              <div class="fleet-field"><label>کد سرویس *</label><input name="service_code" required placeholder="EXEC-AM-1" dir="ltr" data-fa-digits="off"></div>
              <div class="fleet-field"><label>عنوان *</label><input name="title" required placeholder="سرویس صبح شمال تهران"></div>
              <div class="fleet-field"><label>نوبت</label><select name="service_period"><option value="morning">صبح (منازل ← سازمان)</option><option value="evening">عصر (سازمان ← منازل)</option></select></div>
              <div class="fleet-field"><label>ساعت هدف *</label><input type="time" name="target_time" value="07:30" required dir="ltr"></div>
              <div class="fleet-field"><label>پنجره قبل (دقیقه)</label><input type="number" name="window_before_minutes" min="0" max="240" value="30" dir="ltr"></div>
              <div class="fleet-field"><label>پنجره بعد (دقیقه)</label><input type="number" name="window_after_minutes" min="0" max="240" value="60" dir="ltr"></div>
            </div>
            <button class="button fleet-btn-sm" type="submit" style="margin-top:8px">ایجاد سرویس</button>
          </form>

          <?php if ($services): ?>
          <form method="post" class="fleet-details-box">
            <h3>۲) افزودن عضو (توقف منزل خودکار ثبت می‌شود)</h3>
            <?= csrf_field() ?><input type="hidden" name="action" value="add_executive_member">
            <div class="fleet-grid">
              <div class="fleet-field"><label>سرویس</label><select name="service_id" required><?php foreach ($services as $s): ?><option value="<?= (int) $s['id'] ?>"><?= e($s['title'] . ' (' . ($s['service_period'] === 'morning' ? 'صبح' : 'عصر') . ')') ?></option><?php endforeach; ?></select></div>
              <div class="fleet-field"><label>کاربر / مدیر</label><select name="user_id" required><?php foreach ($execUsers as $eu): ?><option value="<?= (int) $eu['id'] ?>"><?= e($eu['full_name']) ?></option><?php endforeach; ?></select></div>
              <div class="fleet-field"><label>شناسه محرمانه منزل <?= $geoConfigured ? '*' : '(اختیاری — تولید خودکار)' ?></label><input name="home_geo_ref" value="<?= e($preHomeGeo) ?>" <?= $geoConfigured ? 'required' : '' ?> placeholder="<?= $geoConfigured ? 'از نقشه انتخاب کنید' : 'خالی بگذارید' ?>" dir="ltr" data-fa-digits="off"></div>
              <div class="fleet-field"><label>ترتیب عضو (1..N)</label><input type="number" name="pickup_sequence" min="1" max="998" value="1" required dir="ltr"></div>
              <div class="fleet-field"><label>شروع اعتبار (شمسی) *</label><input type="text" data-jalali name="valid_from" value="<?= e($todayJalali) ?>" required dir="ltr"></div>
              <div class="fleet-field"><label>پایان اعتبار (شمسی)</label><input type="text" data-jalali name="valid_until" dir="ltr"></div>
            </div>
            <button class="button fleet-btn-sm" type="submit" style="margin-top:8px">افزودن عضو</button>
          </form>

          <form method="post" class="fleet-details-box">
            <h3>۳) افزودن توقف سازمانی سرویس</h3>
            <p class="fleet-muted">در سرویس عصر توقف سازمانی همیشه شماره <strong>۱</strong> (حتی پس از افزودن اعضا) و در سرویس صبح بزرگ‌تر از آخرین ترتیب اعضا است.</p>
            <?= csrf_field() ?><input type="hidden" name="action" value="add_executive_stop">
            <div class="fleet-grid">
              <div class="fleet-field"><label>سرویس</label><select name="service_id" required><?php foreach ($services as $s): ?><option value="<?= (int) $s['id'] ?>"><?= e($s['title'] . ' (' . ($s['service_period'] === 'morning' ? 'صبح' : 'عصر') . ')') ?></option><?php endforeach; ?></select></div>
              <div class="fleet-field"><label>نوع توقف</label><select name="stop_type"><option value="dropoff">پیاده‌کردن (سرویس صبح)</option><option value="pickup">سوارکردن (سرویس عصر)</option></select></div>
              <div class="fleet-field"><label>شماره ترتیب *</label><input type="number" name="sequence_no" min="1" max="999" value="1" required dir="ltr"></div>
              <div class="fleet-field"><label>مکان سازمانی</label><select name="geo_ref" required><?php foreach ($officeDests as $od): ?><option value="<?= e(strtolower((string) $od['geo_ref'])) ?>"><?= e($od['title'] . ' (' . $od['destination_code'] . ')') ?></option><?php endforeach; ?></select></div>
            </div>
            <button class="button fleet-btn-sm" type="submit" style="margin-top:8px">ثبت توقف سازمانی</button>
          </form>

          <form method="post" class="fleet-details-box">
            <h3>۴) ایجاد اجرای روزانه سرویس</h3>
            <?= csrf_field() ?><input type="hidden" name="action" value="create_executive_run">
            <div class="fleet-grid">
              <div class="fleet-field"><label>سرویس</label><select name="service_id" required><?php foreach ($services as $s): ?><option value="<?= (int) $s['id'] ?>"><?= e($s['title']) ?></option><?php endforeach; ?></select></div>
              <div class="fleet-field"><label>تاریخ (شمسی) *</label><input type="text" data-jalali name="service_date" value="<?= e($todayJalali) ?>" required dir="ltr"></div>
              <div class="fleet-field"><label>راننده</label><select name="driver_id" required data-sync-vehicle="1"><option value="">انتخاب...</option><?php foreach ($activeDrivers as $ad): ?><option value="<?= (int) $ad['id'] ?>" data-vid="<?= (int) $ad['default_vehicle_id'] ?>"><?= e($ad['full_name'] . ' — ' . $ad['plate_number'] . ' (ظرفیت ' . $ad['operational_capacity'] . ')') ?></option><?php endforeach; ?></select><input type="hidden" name="vehicle_id" value=""></div>
              <div class="fleet-field"><label>شماره نوبت</label><input type="number" name="run_no" min="1" max="10" value="1" dir="ltr"></div>
              <div class="fleet-field"><label>شروع برنامه‌ای (شمسی) *</label><?= fleet_dt_picker_html('planned_start', date('Y-m-d H:i', time() + 1800), true) ?></div>
              <div class="fleet-field"><label>پایان برنامه‌ای (شمسی) *</label><?= fleet_dt_picker_html('planned_end', date('Y-m-d H:i', time() + 5400), true) ?></div>
            </div>
            <button class="button fleet-btn-sm" type="submit" style="margin-top:8px">ایجاد اجرا و رزرو</button>
          </form>
          <?php endif; ?>
          </div>
          </div>
        </details>
      <?php endif; ?>
    </section>

    <div class="fleet-grid-2">
      <section class="fleet-card">
        <h2>اعضای فعال سرویس‌ها (<?= count($members) ?>)</h2>
        <?php if (!$members): ?><p class="fleet-muted">عضوی ثبت نشده است.</p><?php else: ?>
          <ul class="fleet-stop-list">
            <?php foreach ($members as $m): ?>
              <li>
                <span><strong><?= e((string) $m['member_name_snapshot']) ?></strong> — <?= e($m['service_title'] . ' (ترتیب ' . $m['pickup_sequence'] . ')') ?><br><span class="fleet-muted fleet-mono">اعتبار: <?= e(fleet_fmt_date((string) $m['valid_from']) . ' تا ' . ($m['valid_until'] ? fleet_fmt_date((string) $m['valid_until']) : 'نامحدود')) ?></span></span>
                <?php if ($canManageExec): ?>
                  <div class="fleet-inline">
                    <form method="post" class="fleet-inline" title="تغییر ترتیب عضو">
                      <?= csrf_field() ?><input type="hidden" name="action" value="reorder_executive_member"><input type="hidden" name="member_id" value="<?= (int) $m['id'] ?>">
                      <input type="number" name="pickup_sequence" min="1" max="998" value="<?= (int) $m['pickup_sequence'] ?>" style="max-width:64px" dir="ltr">
                      <button class="button secondary fleet-btn-sm" type="submit">ترتیب</button>
                    </form>
                    <form method="post" class="fleet-inline" data-confirm="عضویت این مدیر غیرفعال و توقف‌ها بازتنظیم شوند؟"><?= csrf_field() ?><input type="hidden" name="action" value="deactivate_executive_member"><input type="hidden" name="member_id" value="<?= (int) $m['id'] ?>"><input name="reason" required placeholder="علت"><button class="button fleet-btn-sm fleet-btn-danger" type="submit">حذف عضویت</button></form>
                  </div>
                <?php endif; ?>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </section>
      <section class="fleet-card">
        <h2>ترتیب توقف‌های فعال (<?= count($stops) ?>)</h2>
        <?php if (!$stops): ?><p class="fleet-muted">توقفی ثبت نشده است.</p><?php else: ?>
          <ul class="fleet-stop-list">
            <?php foreach ($stops as $st): ?>
              <li>
                <span><strong><?= e((string) $st['service_title']) ?></strong> — #<?= (int) $st['sequence_no'] ?> · <?= e(fleet_label_stop_type((string) $st['stop_type'])) ?></span>
                <span class="fleet-inline">
                  <?= $st['member_id'] ? e((string) $st['member_name_snapshot']) : '<span class="fleet-pill info">سازمان</span>' ?>
                  <?php if ($canManageExec && !$st['member_id']): ?>
                    <form method="post" class="fleet-inline" data-confirm="این توقف سازمانی حذف شود؟">
                      <?= csrf_field() ?><input type="hidden" name="action" value="remove_executive_stop"><input type="hidden" name="stop_id" value="<?= (int) $st['id'] ?>">
                      <button class="button fleet-btn-sm fleet-btn-danger" type="submit">حذف</button>
                    </form>
                  <?php endif; ?>
                </span>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </section>
    </div>

    <section class="fleet-card">
      <h2>اجراهای روزانه سرویس مدیران (<?= count($runs) ?>)</h2>
      <?php if (!$runs): ?><p class="fleet-muted">اجرایی ثبت نشده است.</p><?php else: ?>
        <div class="fleet-table-wrap"><table class="fleet-table">
          <thead><tr><th>تاریخ / نوبت</th><th>سرویس</th><th>راننده / خودرو</th><th>بازه</th><th>وضعیت</th><th>مدیریت (جایگزینی / لغو)</th></tr></thead>
          <tbody>
          <?php foreach ($runs as $er): ?>
            <tr>
              <td class="fleet-mono" dir="ltr" title="<?= e((string) $er['service_date']) ?>"><?= e(fleet_fmt_date((string) $er['service_date']) . ' #' . $er['run_no']) ?></td>
              <td><?= e((string) $er['service_title']) ?></td>
              <td><?= e($er['driver_name'] . ' — ' . $er['plate_number']) ?></td>
              <td class="fleet-mono" dir="ltr" title="<?= e($er['planned_start'] . ' - ' . $er['planned_end']) ?>"><?= e(fleet_fmt_dt((string) $er['planned_start'])) ?><br><?= e(fleet_fmt_dt((string) $er['planned_end'])) ?></td>
              <td><span class="fleet-pill <?= e(fleet_status_pill_class((string) $er['status'])) ?>"><?= e(fleet_label_status((string) $er['status'])) ?></span></td>
              <td>
                <?php if ($canManageExec && $er['status'] === 'planned'): ?>
                  <details class="fleet-details"><summary>جایگزینی / لغو</summary>
                    <div class="fleet-details-box">
                      <form method="post" class="fleet-inline" style="margin-bottom:6px">
                        <?= csrf_field() ?><input type="hidden" name="action" value="swap_executive_run_driver"><input type="hidden" name="run_id" value="<?= (int) $er['id'] ?>">
                        <select name="driver_id" required><?php foreach ($activeDrivers as $ad): if ((int) $ad['id'] === (int) $er['driver_id']) continue; ?><option value="<?= (int) $ad['id'] ?>"><?= e($ad['full_name'] . ' (' . $ad['plate_number'] . ')') ?></option><?php endforeach; ?></select>
                        <input name="reason" required placeholder="علت جایگزینی">
                        <button class="button fleet-btn-sm" type="submit">جایگزینی</button>
                      </form>
                      <form method="post" class="fleet-inline" data-confirm="این اجرای سرویس مدیران لغو و رزروها آزاد شوند؟">
                        <?= csrf_field() ?><input type="hidden" name="action" value="cancel_executive_run"><input type="hidden" name="run_id" value="<?= (int) $er['id'] ?>">
                        <input name="reason" required placeholder="علت لغو">
                        <button class="button fleet-btn-sm fleet-btn-danger" type="submit">لغو اجرا</button>
                      </form>
                    </div>
                  </details>
                <?php else: ?><span class="fleet-muted">—</span><?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
      <?php endif; ?>
    </section>

  <?php elseif ($sub === 'reports'):
      $from = fleet_date_input((string) ($_GET['from'] ?? '')) ?? date('Y-m-01');
      $to = fleet_date_input((string) ($_GET['to'] ?? '')) ?? date('Y-m-d');
      if ($to < $from) [$from, $to] = [$to, $from];
      $fromStart = $from . ' 00:00:00';
      $toExclusive = date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00';
      $reqTotalQ = $pdo->prepare('SELECT COUNT(*) FROM fleet_requests WHERE required_at >= ? AND required_at < ?');
      $reqTotalQ->execute([$fromStart, $toExclusive]);
      $reqTotal = (int) $reqTotalQ->fetchColumn();
      $reqDoneQ = $pdo->prepare("SELECT COUNT(*) FROM fleet_requests WHERE status='completed' AND required_at >= ? AND required_at < ?");
      $reqDoneQ->execute([$fromStart, $toExclusive]);
      $reqDone = (int) $reqDoneQ->fetchColumn();
      $reqCancelQ = $pdo->prepare("SELECT COUNT(*) FROM fleet_requests WHERE status='cancelled' AND required_at >= ? AND required_at < ?");
      $reqCancelQ->execute([$fromStart, $toExclusive]);
      $reqCancel = (int) $reqCancelQ->fetchColumn();
      // Properly include overnight assignments/runs overlapping [fromStart, toExclusive), clipping duration inside window.
      $driverHoursQ = $pdo->prepare(
          "SELECT x.driver_id, u.full_name, COUNT(*) AS completed_tasks,
                  SUM(GREATEST(0, TIMESTAMPDIFF(MINUTE, GREATEST(x.st, ?), LEAST(x.en, ?)))) AS total_minutes
           FROM (
              SELECT driver_id, started_at AS st, completed_at AS en FROM fleet_assignments WHERE status='completed' AND started_at < ? AND completed_at >= ?
              UNION ALL
              SELECT driver_id, actual_start AS st, actual_end AS en FROM fleet_executive_service_runs WHERE status='completed' AND actual_start < ? AND actual_end >= ?
           ) x
           JOIN fleet_drivers d ON d.id = x.driver_id
           JOIN users u ON u.id = d.user_id
           GROUP BY x.driver_id, u.full_name
           ORDER BY total_minutes DESC LIMIT 100"
      );
      $driverHoursQ->execute([$fromStart, $toExclusive, $toExclusive, $fromStart, $toExclusive, $fromStart]);
      $driverHours = $driverHoursQ->fetchAll(PDO::FETCH_ASSOC);
      $vehicleHoursQ = $pdo->prepare(
          "SELECT x.vehicle_id, v.vehicle_code, v.plate_number, COUNT(*) AS completed_tasks,
                  SUM(GREATEST(0, TIMESTAMPDIFF(MINUTE, GREATEST(x.st, ?), LEAST(x.en, ?)))) AS total_minutes
           FROM (
              SELECT vehicle_id, started_at AS st, completed_at AS en FROM fleet_assignments WHERE status='completed' AND started_at < ? AND completed_at >= ?
              UNION ALL
              SELECT vehicle_id, actual_start AS st, actual_end AS en FROM fleet_executive_service_runs WHERE status='completed' AND actual_start < ? AND actual_end >= ?
           ) x
           JOIN fleet_vehicles v ON v.id = x.vehicle_id
           GROUP BY x.vehicle_id, v.vehicle_code, v.plate_number
           ORDER BY total_minutes DESC LIMIT 100"
      );
      $vehicleHoursQ->execute([$fromStart, $toExclusive, $toExclusive, $fromStart, $toExclusive, $fromStart]);
      $vehicleHours = $vehicleHoursQ->fetchAll(PDO::FETCH_ASSOC);
  ?>
    <section class="fleet-card">
      <div class="fleet-card-head">
        <h2>گزارش عملکرد ناوگان و دریافت فایل اکسل (CSV)</h2>
        <div class="fleet-inline">
          <a class="button secondary fleet-btn-sm" href="<?= e(fleet_page_url('reports', ['from' => $from, 'to' => $to, 'export' => 'requests'])) ?>">CSV درخواست‌ها</a>
          <a class="button secondary fleet-btn-sm" href="<?= e(fleet_page_url('reports', ['from' => $from, 'to' => $to, 'export' => 'drivers'])) ?>">CSV کارکرد رانندگان</a>
          <a class="button secondary fleet-btn-sm" href="<?= e(fleet_page_url('reports', ['from' => $from, 'to' => $to, 'export' => 'vehicles'])) ?>">CSV کارکرد خودروها</a>
        </div>
      </div>
      <form method="get" class="fleet-inline" style="margin-bottom:14px">
        <input type="hidden" name="page" value="reports">
        <label class="fleet-inline">از: <input type="text" data-jalali name="from" value="<?= e(fleet_jalali_input_value($from, false)) ?>" dir="ltr"></label>
        <label class="fleet-inline">تا: <input type="text" data-jalali name="to" value="<?= e(fleet_jalali_input_value($to, false)) ?>" dir="ltr"></label>
        <button class="button fleet-btn-sm" type="submit">اعمال بازه</button>
      </form>
      <div class="fleet-kpis" style="margin-bottom:14px">
        <div class="fleet-kpi"><span>کل درخواست‌ها</span><strong><?= $reqTotal ?></strong></div>
        <div class="fleet-kpi"><span>تکمیل‌شده</span><strong><?= $reqDone ?></strong></div>
        <div class="fleet-kpi"><span>لغوشده</span><strong><?= $reqCancel ?></strong></div>
      </div>
      <div class="fleet-grid-2">
        <div>
          <h3>کارکرد رانندگان (شامل سفرهای شبانه هم‌پوشان با بازه)</h3>
          <div class="fleet-table-wrap"><table class="fleet-table">
            <thead><tr><th>راننده</th><th>تعداد</th><th>دقیقه</th><th>ساعت</th></tr></thead>
            <tbody>
            <?php foreach ($driverHours as $dh): ?>
              <tr><td><?= e((string) $dh['full_name']) ?></td><td><?= (int) $dh['completed_tasks'] ?></td><td><?= (int) $dh['total_minutes'] ?></td><td><?= number_format(((int) $dh['total_minutes']) / 60, 2) ?></td></tr>
            <?php endforeach; if (!$driverHours): ?><tr><td colspan="4" class="fleet-muted">داده‌ای در این بازه ثبت نشده است.</td></tr><?php endif; ?>
            </tbody>
          </table></div>
        </div>
        <div>
          <h3>کارکرد خودروها</h3>
          <div class="fleet-table-wrap"><table class="fleet-table">
            <thead><tr><th>خودرو</th><th>تعداد</th><th>دقیقه</th><th>ساعت</th></tr></thead>
            <tbody>
            <?php foreach ($vehicleHours as $vh): ?>
              <tr><td><?= e($vh['vehicle_code'] . ' — ' . $vh['plate_number']) ?></td><td><?= (int) $vh['completed_tasks'] ?></td><td><?= (int) $vh['total_minutes'] ?></td><td><?= number_format(((int) $vh['total_minutes']) / 60, 2) ?></td></tr>
            <?php endforeach; if (!$vehicleHours): ?><tr><td colspan="4" class="fleet-muted">داده‌ای در این بازه ثبت نشده است.</td></tr><?php endif; ?>
            </tbody>
          </table></div>
        </div>
      </div>
    </section>

  <?php elseif ($sub === 'audit'):
      $fEntity = trim((string) ($_GET['entity_type'] ?? ''));
      $fAction = trim((string) ($_GET['action_code'] ?? ''));
      $fFrom = trim((string) ($_GET['from'] ?? ''));
      $fTo = trim((string) ($_GET['to'] ?? ''));
      $auditRows = fleet_audit_rows($user, ['entity_type' => $fEntity, 'action_code' => $fAction, 'from' => $fFrom, 'to' => $fTo, 'limit' => 200]);
  ?>
    <section class="fleet-card">
      <div class="fleet-card-head">
        <h2>گزارش ممیزی تغییرناپذیر ناوگان (<?= count($auditRows) ?>)</h2>
        <a class="button secondary fleet-btn-sm" href="<?= e(fleet_page_url('audit', ['entity_type' => $fEntity, 'action_code' => $fAction, 'from' => $fFrom, 'to' => $fTo, 'export' => 'audit_csv'])) ?>">خروجی CSV ممیزی</a>
      </div>
      <form method="get" class="fleet-inline" style="margin-bottom:12px">
        <input type="hidden" name="page" value="audit">
        <select name="entity_type">
          <option value="">همه موجودیت‌ها</option>
          <?php foreach (['request','mission','assignment','assignment_candidate','driver','vehicle','destination','driver_destination_permission','destination_exception','driver_reservation','vehicle_reservation','passenger_transfer','executive_service','executive_service_member','executive_service_stop','executive_run','executive_home_pin','priority_rule','settings'] as $et): ?>
            <option value="<?= e($et) ?>" <?= $fEntity === $et ? 'selected' : '' ?>><?= e($et) ?></option>
          <?php endforeach; ?>
        </select>
        <input name="action_code" value="<?= e($fAction) ?>" placeholder="کد عملیات (مثلاً assignment_approved)" dir="ltr" data-fa-digits="off">
        <input type="text" data-jalali name="from" value="<?= e(fleet_jalali_input_value(fleet_date_input($fFrom), false)) ?>" placeholder="از تاریخ (شمسی)" dir="ltr">
        <input type="text" data-jalali name="to" value="<?= e(fleet_jalali_input_value(fleet_date_input($fTo), false)) ?>" placeholder="تا تاریخ (شمسی)" dir="ltr">
        <button class="button fleet-btn-sm" type="submit">فیلتر</button>
      </form>
      <div class="fleet-table-wrap"><table class="fleet-table">
        <thead><tr><th>زمان</th><th>کاربر / IP</th><th>موجودیت</th><th>عملیات</th><th>دلیل</th><th>تغییرات (قبل / بعد)</th></tr></thead>
        <tbody>
        <?php foreach ($auditRows as $al): ?>
          <tr>
            <td class="fleet-mono" dir="ltr" title="<?= e((string) $al['created_at']) ?>"><?= e(fleet_fmt_dt((string) $al['created_at'])) ?></td>
            <td><?= e((string) ($al['actor_name'] ?: ($al['actor_username'] ?: 'سیستم'))) ?><br><span class="fleet-muted fleet-mono"><?= e((string) ($al['ip_address'] ?? '')) ?></span></td>
            <td class="fleet-mono"><?= e($al['entity_type'] . ' #' . $al['entity_id']) ?></td>
            <td class="fleet-mono"><?= e((string) $al['action_code']) ?></td>
            <td><?= e((string) ($al['reason'] ?? '—')) ?></td>
            <td>
              <?php if (!empty($al['before_json']) || !empty($al['after_json'])): ?>
                <details class="fleet-details"><summary>مشاهده JSON</summary>
                  <?php if (!empty($al['before_json'])): ?><div class="fleet-muted">قبل:</div><pre class="fleet-json"><?= e((string) $al['before_json']) ?></pre><?php endif; ?>
                  <?php if (!empty($al['after_json'])): ?><div class="fleet-muted">بعد:</div><pre class="fleet-json"><?= e((string) $al['after_json']) ?></pre><?php endif; ?>
                </details>
              <?php else: ?>—<?php endif; ?>
            </td>
          </tr>
        <?php endforeach; if (!$auditRows): ?><tr><td colspan="6" class="fleet-muted">رکورد ممیزی یافت نشد.</td></tr><?php endif; ?>
        </tbody>
      </table></div>
    </section>

    <?php $approvalRows = fleet_approval_rows($user, 80); ?>
    <section class="fleet-card">
      <details class="fleet-details">
        <summary>جدول رسمی تأییدیه‌ها، ردها و لغوهای دیسپچ (<?= count($approvalRows) ?>)</summary>
        <div class="fleet-table-wrap fleet-details-box">
          <?php if (!$approvalRows): ?><p class="fleet-muted">هنوز تصمیم تأیید/رد رسمی ثبت نشده است.</p><?php else: ?>
            <table class="fleet-table">
              <thead><tr><th>زمان</th><th>تصمیم‌گیرنده</th><th>موجودیت</th><th>نوع</th><th>تصمیم</th><th>دلیل</th></tr></thead>
              <tbody>
              <?php foreach ($approvalRows as $ap): ?>
                <tr>
                  <td class="fleet-mono" dir="ltr"><?= e(fleet_fmt_dt((string) $ap['decided_at'])) ?></td>
                  <td><?= e((string) ($ap['actor_name'] ?: ($ap['actor_username'] ?: 'سیستم'))) ?></td>
                  <td class="fleet-mono"><?= e($ap['entity_type'] . ' #' . $ap['entity_id']) ?></td>
                  <td class="fleet-mono"><?= e((string) $ap['approval_type']) ?></td>
                  <td><span class="fleet-pill <?= e(fleet_status_pill_class((string) $ap['decision'])) ?>"><?= e(fleet_label_status((string) $ap['decision'])) ?></span></td>
                  <td><?= e((string) ($ap['reason'] ?? '—')) ?></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          <?php endif; ?>
        </div>
      </details>
    </section>

  <?php elseif ($sub === 'settings'):
      $activeRule = $pdo->query("SELECT * FROM fleet_priority_rules WHERE is_active=1 ORDER BY rule_version DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
      $ruleCfg = $activeRule ? (json_decode((string) $activeRule['config_json'], true) ?: []) : [];
      $orgRanks = is_array($ruleCfg['org_unit_rank'] ?? null) ? $ruleCfg['org_unit_rank'] : [];
      $orgUnits = $pdo->query('SELECT id, name FROM org_units WHERE is_active=1 ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);
      try {
          fleet_offline_ensure_dir();
      } catch (Throwable) {
          // Shown gracefully via drop_dir_writable status below
      }
      $offlineScan = fleet_offline_scan();
      $geoHealth = fleet_geo_health();
      $defMin = fleet_default_trip_minutes();
      $cfgGeoLocked = (bool) cfg('fleet_geo.enabled', false) && strlen((string) cfg('fleet_geo.hmac_secret', '')) >= 32;
      $defaultGeoUrl = $offlineScan['local_config_base_url'] !== ''
          ? $offlineScan['local_config_base_url']
          : 'https://127.0.0.1:8443';
      $lastRep = is_array($offlineScan['last_report']) ? $offlineScan['last_report'] : null;
  ?>
    <section class="fleet-card" id="offline-installer">
      <div class="fleet-card-head">
        <div>
          <h2>نصب و فعال‌سازی یک‌کلیک نقشهٔ آفلاین (بدون نیاز به Docker)</h2>
          <p class="fleet-muted" style="margin:3px 0 0">فایل‌های دانلودشده را داخل پوشهٔ زیر قرار دهید و دکمهٔ نصب را بزنید؛ کاملاً بومی روی Apache/Nginx + PostgreSQL/PostGIS، بدون اینترنت، بدون <code>npm</code> و بدون Docker.</p>
        </div>
        <div class="fleet-inline">
          <a class="button secondary fleet-btn-sm" href="<?= e(fleet_page_url('settings')) ?>#offline-installer">بروزرسانی فهرست پوشه</a>
          <?php if ($offlineScan['maplibre']['installed']): ?>
            <a class="button secondary fleet-btn-sm" href="fleet-map.php">بازکردن نقشه آفلاین</a>
          <?php endif; ?>
        </div>
      </div>

      <div class="fleet-path-bar">
        <div style="min-width:0">
          <span class="fleet-muted" style="display:block;font-weight:700;margin-bottom:2px">مسیر پوشهٔ قرار دادن فایل‌ها روی سرور (محافظت‌شده از وب و امن هنگام آپدیت):</span>
          <code class="fleet-path-code" dir="ltr"><?= e((string) $offlineScan['drop_dir']) ?></code>
          <span class="fleet-muted" style="display:block;margin-top:3px">مسیر نسبی داخل پوشهٔ سامانه: <code dir="ltr"><?= e((string) $offlineScan['drop_dir_rel']) ?>/</code></span>
        </div>
        <button type="button" class="button secondary fleet-btn-sm" data-copy-text="<?= e((string) $offlineScan['drop_dir']) ?>">کپی مسیر</button>
      </div>

      <?php if (!$offlineScan['drop_dir_exists'] || !$offlineScan['drop_dir_writable']): ?>
        <div class="fleet-alert warn" style="margin-top:12px">
          پوشهٔ <code dir="ltr"><?= e((string) $offlineScan['drop_dir_rel']) ?>/</code> هنوز قابل نوشتن نیست. لطفاً این پوشه را ایجاد کنید و دسترسی نوشتن وب‌سرور (PHP/Apache) را روی آن بدهید.
        </div>
      <?php endif; ?>

      <div class="fleet-table-wrap" style="margin-top:14px">
        <table class="fleet-table">
          <thead>
            <tr>
              <th>مؤلفه</th>
              <th>نام فایل در پوشه</th>
              <th>وضعیت در پوشه</th>
              <th>وضعیت نصب در سامانه</th>
            </tr>
          </thead>
          <tbody>
            <tr>
              <td><strong>۱. نمایشگر نقشه (MapLibre GL)</strong><br><span class="fleet-muted">الزامی برای نمایش نقشه برداری</span></td>
              <td class="fleet-mono" dir="ltr">maplibre-gl-6.20.0.tgz</td>
              <td>
                <?php if ($offlineScan['maplibre']['mode'] === 'tgz' && $offlineScan['maplibre']['file']): ?>
                  <span class="fleet-pill info">یافت شد · <?= e(fleet_offline_format_bytes((int) $offlineScan['maplibre']['file']['size'])) ?></span>
                  <div class="fleet-muted fleet-mono" dir="ltr"><?= e((string) $offlineScan['maplibre']['file']['name']) ?></div>
                <?php elseif ($offlineScan['maplibre']['mode'] === 'raw'): ?>
                  <span class="fleet-pill info">فایل‌های استخراج‌شده یافت شد</span>
                <?php else: ?>
                  <span class="fleet-pill soft">در پوشه نیست</span>
                <?php endif; ?>
              </td>
              <td><span class="fleet-pill <?= $offlineScan['maplibre']['installed'] ? '' : 'warn' ?>"><?= $offlineScan['maplibre']['installed'] ? 'نصب‌شده ✓' : 'نصب‌نشده' ?></span></td>
            </tr>
            <tr>
              <td><strong>۲. فونت فارسی نقشه</strong><br><span class="fleet-muted">اختیاری · نمایش برچسب فارسی</span></td>
              <td class="fleet-mono" dir="ltr">noto-sans-arabic-5.3.0.tgz</td>
              <td>
                <?php if ($offlineScan['fonts']['mode'] === 'tgz' && $offlineScan['fonts']['file']): ?>
                  <span class="fleet-pill info">یافت شد · <?= e(fleet_offline_format_bytes((int) $offlineScan['fonts']['file']['size'])) ?></span>
                  <div class="fleet-muted fleet-mono" dir="ltr"><?= e((string) $offlineScan['fonts']['file']['name']) ?></div>
                <?php elseif ($offlineScan['fonts']['mode'] === 'raw'): ?>
                  <span class="fleet-pill info">فایل‌های woff2 یافت شد</span>
                <?php else: ?>
                  <span class="fleet-pill soft">در پوشه نیست</span>
                <?php endif; ?>
              </td>
              <td><span class="fleet-pill <?= $offlineScan['fonts']['installed'] ? '' : 'soft' ?>"><?= $offlineScan['fonts']['installed'] ? 'نصب‌شده ✓' : 'نصب‌نشده' ?></span></td>
            </tr>
            <tr>
              <td><strong>۳. دادهٔ نقشهٔ ایران (OSM PBF)</strong><br><span class="fleet-muted">فایل تاریخ‌دار مثل <code>iran-261205.osm.pbf</code> نیز خودکار شناسایی می‌شود</span></td>
              <td class="fleet-mono" dir="ltr">iran-*.osm.pbf<br><span class="fleet-muted">iran-latest.osm.pbf.md5</span></td>
              <td>
                <?php if ($offlineScan['iran_pbf']['found'] && $offlineScan['iran_pbf']['file']): ?>
                  <span class="fleet-pill info">یافت شد · <?= e(fleet_offline_format_bytes((int) $offlineScan['iran_pbf']['file']['size'])) ?></span>
                  <div class="fleet-muted fleet-mono" dir="ltr"><?= e((string) $offlineScan['iran_pbf']['file']['name']) ?><?= $offlineScan['iran_pbf']['md5_file'] ? ' + ' . e((string) $offlineScan['iran_pbf']['md5_file']['name']) . ' ✓' : '' ?></div>
                <?php else: ?>
                  <span class="fleet-pill soft">در پوشه نیست</span>
                <?php endif; ?>
              </td>
              <td>
                <?php if ($offlineScan['iran_pbf']['installed']): ?>
                  <span class="fleet-pill">آماده در geo-service/data ✓</span>
                  <div class="fleet-muted fleet-mono" dir="ltr"><?= e(fleet_offline_format_bytes((int) $offlineScan['iran_pbf']['installed_size'])) ?></div>
                <?php else: ?>
                  <span class="fleet-pill warn">منتقل‌نشده</span>
                <?php endif; ?>
              </td>
            </tr>
            <tr>
              <td><strong>۴. ابزار ورود نقشه به PostGIS (ویندوز)</strong><br><span class="fleet-muted">فقط روی سرور ویندوز؛ در لینوکس با <code>apt install osm2pgsql</code></span></td>
              <td class="fleet-mono" dir="ltr">osm2pgsql-2.3.1-x64.zip</td>
              <td>
                <?php if ($offlineScan['osm2pgsql']['found'] && $offlineScan['osm2pgsql']['file']): ?>
                  <span class="fleet-pill info">یافت شد · <?= e(fleet_offline_format_bytes((int) $offlineScan['osm2pgsql']['file']['size'])) ?></span>
                  <div class="fleet-muted fleet-mono" dir="ltr"><?= e((string) $offlineScan['osm2pgsql']['file']['name']) ?></div>
                <?php else: ?>
                  <span class="fleet-pill soft"><?= $offlineScan['osm2pgsql']['installed'] ? 'استخراج‌شده' : 'اختیاری (در PATH یا پوشه)' ?></span>
                <?php endif; ?>
              </td>
              <td>
                <?php if ($offlineScan['osm2pgsql']['installed']): ?>
                  <span class="fleet-pill">آماده ✓</span>
                <?php elseif ($offlineScan['osm2pgsql']['found']): ?>
                  <span class="fleet-pill info">آماده استخراج در اسکریپت</span>
                <?php else: ?>
                  <span class="fleet-pill soft">هنگام اجرا بررسی می‌شود</span>
                <?php endif; ?>
              </td>
            </tr>
            <tr>
              <td><strong>۵. هستهٔ سرویس نقشه (<code>geo-service</code>)</strong><br><span class="fleet-muted">به‌صورت داخلی همراه بستهٔ آپدیت سامانه نصب است</span></td>
              <td class="fleet-mono" dir="ltr">داخلی (نیاز به دانلود ندارد)</td>
              <td>
                <span class="fleet-pill soft"><?= $offlineScan['geo_bundle']['installed'] ? 'نصب همراه آپدیت' : ($offlineScan['geo_bundle']['found'] ? 'ZIP پشتیبان یافت شد' : 'آپدیت را نصب کنید') ?></span>
              </td>
              <td><span class="fleet-pill <?= $offlineScan['geo_bundle']['installed'] ? '' : 'warn' ?>"><?= $offlineScan['geo_bundle']['installed'] ? 'آماده ✓' : 'نصب‌نشده' ?></span></td>
            </tr>
            <tr>
              <td><strong>۶. اتصال زنده به سرویس نقشه (بومی)</strong><br><span class="fleet-muted">PostgreSQL + PostGIS + pgRouting روی وب‌سرور فعلی (HTTPS)</span></td>
              <td class="fleet-mono" dir="ltr"><?= e($cfgGeoLocked ? (string) cfg('fleet_geo.base_url', '') : $defaultGeoUrl) ?></td>
              <td>
                <?php if ($offlineScan['scripts_generated']): ?>
                  <span class="fleet-pill info">اسکریپت و تنظیم آماده است</span>
                <?php else: ?>
                  <span class="fleet-pill soft">هنگام نصب ساخته می‌شود</span>
                <?php endif; ?>
              </td>
              <td>
                <?php if ($geoHealth['status'] === 'ok'): ?>
                  <span class="fleet-pill">متصل و فعال ✓</span>
                  <?php
                    $rEng = (string) ($geoHealth['routing_engine'] ?? '');
                    $rEdges = (int) ($geoHealth['road_edges_count'] ?? 0);
                  ?>
                  <?php if ($rEng === 'pgrouting'): ?>
                    <div class="fleet-muted" style="margin-top:3px">مسیریابی خیابانی: <strong>pgRouting ✓</strong><?= $rEdges > 0 ? ' (' . e(number_format($rEdges)) . ' یال)' : '' ?></div>
                  <?php elseif ($rEng === 'osm_astar'): ?>
                    <div class="fleet-muted" style="margin-top:3px">مسیریابی خیابانی: <strong>PostGIS A* ✓</strong> (پیشنهاد: اجرای <code>004</code> برای سرعت بیشتر)</div>
                  <?php elseif ($rEng === 'valhalla'): ?>
                    <div class="fleet-muted" style="margin-top:3px">مسیریابی خیابانی: <strong>Valhalla ✓</strong></div>
                  <?php elseif ($rEng === 'estimate'): ?>
                    <div class="fleet-muted" style="margin-top:3px;color:#b45309">هشدار: حالت تخمین خطی فعال است (<code>FLEET_GEO_ROUTE_MODE=auto</code> تنظیم شود)</div>
                  <?php elseif ($rEng === 'none'): ?>
                    <div class="fleet-muted" style="margin-top:3px;color:#b91c1c">شبکه خیابان‌ها (OSM) هنوز وارد نشده است</div>
                  <?php endif; ?>
                <?php elseif ($geoHealth['configured']): ?>
                  <span class="fleet-pill warn">فعال ولی بدون پاسخ</span>
                <?php else: ?>
                  <span class="fleet-pill soft">غیرفعال</span>
                <?php endif; ?>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <form method="post" action="<?= e(fleet_page_url('settings')) ?>#offline-installer" class="fleet-installer-form" data-busy-form="1" style="margin-top:14px">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="install_offline_map_bundle">
        <input type="hidden" name="configure_geo" value="1">

        <details class="fleet-details" style="margin-bottom:12px">
          <summary>تنظیمات اختیاری PostgreSQL، نشانی سرویس و گزینه‌های نصب (پیش‌فرض آماده است)</summary>
          <div class="fleet-details-box">
            <div class="fleet-grid-even-2">
              <div class="fleet-field">
                <label for="fGeoUrl">نشانی HTTPS داخلی سرویس نقشه</label>
                <input id="fGeoUrl" name="geo_base_url" value="<?= e($defaultGeoUrl) ?>" placeholder="https://127.0.0.1:8443" dir="ltr" data-fa-digits="off" <?= $cfgGeoLocked ? 'disabled' : '' ?>>
                <span class="fleet-hint"><?= $cfgGeoLocked ? 'در حال حاضر از config.php خوانده می‌شود.' : 'پیش‌فرض محلی روی Apache/Nginx فعلی: https://127.0.0.1:8443' ?></span>
              </div>
              <div class="fleet-field">
                <label for="fGeoSecret">کلید محرمانه HMAC (اختیاری — حداقل ۳۲ کاراکتر)</label>
                <input id="fGeoSecret" type="password" name="geo_hmac_secret" value="" placeholder="<?= $offlineScan['local_config_has_secret'] ? 'ذخیره شده است (خالی = بدون تغییر)' : 'خالی = تولید خودکار امن ۶۴ کاراکتری' ?>" dir="ltr" autocomplete="new-password" data-fa-digits="off" <?= $cfgGeoLocked ? 'disabled' : '' ?>>
              </div>
              <div class="fleet-field">
                <label for="fPgHost">میزبان و پورت PostgreSQL</label>
                <div class="fleet-inline" style="gap:6px">
                  <input id="fPgHost" name="pg_host" value="<?= e((string) $offlineScan['pg']['host']) ?>" placeholder="127.0.0.1" dir="ltr" data-fa-digits="off" style="flex:2">
                  <input name="pg_port" value="<?= e((string) $offlineScan['pg']['port']) ?>" placeholder="5432" dir="ltr" data-fa-digits="off" style="flex:1" aria-label="پورت PostgreSQL">
                </div>
              </div>
              <div class="fleet-field">
                <label for="fPgDb">نام پایگاه‌داده و کاربر نقشه در PostgreSQL</label>
                <div class="fleet-inline" style="gap:6px">
                  <input id="fPgDb" name="pg_db" value="<?= e((string) $offlineScan['pg']['db']) ?>" placeholder="fleet_geo" dir="ltr" data-fa-digits="off">
                  <input name="pg_user" value="<?= e((string) $offlineScan['pg']['user']) ?>" placeholder="fleet_geo" dir="ltr" data-fa-digits="off" aria-label="کاربر PostgreSQL">
                </div>
              </div>
              <div class="fleet-field">
                <label for="fPgPass">رمز کاربر PostgreSQL (اختیاری)</label>
                <input id="fPgPass" type="password" name="pg_password" value="" placeholder="<?= $offlineScan['pg']['has_password'] ? 'ذخیره شده است (خالی = بدون تغییر)' : 'خالی = تولید خودکار امن' ?>" dir="ltr" autocomplete="new-password" data-fa-digits="off">
              </div>
            </div>
            <label class="fleet-check" style="margin-top:8px">
              <input type="checkbox" name="move_pbf" value="1">
              انتقال فایل بزرگ <code>.osm.pbf</code> به‌جای کپی (صرفه‌جویی ~۲۲۰ مگابایت در فضای دیسک)
            </label>
            <br>
            <label class="fleet-check">
              <input type="checkbox" name="skip_pbf_md5" value="1">
              ردکردن تطابق <code>.md5</code> (فقط اگر تاریخ <code>iran-YYMMDD.osm.pbf</code> با <code>iran-latest.osm.pbf.md5</code> یک روز اختلاف داشت)
            </label>
            <?php if (!$cfgGeoLocked): ?>
              <br>
              <label class="fleet-check">
                <input type="checkbox" name="force_enable_geo" value="1">
                فعال‌سازی تنظیم اتصال حتی اگر سرویس نقشه هنوز راه‌اندازی نشده باشد (پیشنهاد: خاموش)
              </label>
            <?php endif; ?>
          </div>
        </details>

        <div class="fleet-installer-actions">
          <button type="submit" class="button fleet-installer-cta" data-busy-text="در حال استخراج و بررسی سلامت فایل‌ها... لطفاً صفحه را نبندید">
            نصب و فعال‌سازی همهٔ موارد یافت‌شده<?= $offlineScan['found_count'] > 0 ? ' (' . (int) $offlineScan['found_count'] . ' فایل)' : '' ?>
          </button>
          <span class="fleet-muted">
            افزونه‌های PHP:
            zlib <?= $offlineScan['zlib_ready'] ? '✓' : '✗' ?> ·
            ZipArchive <?= $offlineScan['zip_ready'] ? '✓' : '✗' ?> ·
            cURL <?= $offlineScan['curl_ready'] ? '✓' : '✗' ?> ·
            pdo_pgsql <?= $offlineScan['pdo_pgsql_ready'] ? '✓' : '✗ (در php.ini فعال شود)' ?>
          </span>
        </div>
      </form>

      <?php if ($offlineScan['scripts_generated'] || $offlineScan['local_config_exists'] || $cfgGeoLocked): ?>
        <div class="fleet-inline" style="margin-top:10px;padding-top:10px;border-top:1px solid var(--line,#e2e8f0)">
          <form method="post" action="<?= e(fleet_page_url('settings')) ?>#offline-installer" class="fleet-inline">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="test_fleet_geo_connection">
            <button type="submit" class="button secondary fleet-btn-sm">تست و فعال‌سازی اتصال سرویس نقشه</button>
          </form>
          <?php if ($offlineScan['local_config_enabled'] && !$cfgGeoLocked): ?>
            <form method="post" action="<?= e(fleet_page_url('settings')) ?>#offline-installer" class="fleet-inline" data-confirm="اتصال محلی سرویس نقشه غیرفعال شود؟">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="disable_local_fleet_geo">
              <button type="submit" class="button secondary fleet-btn-sm">غیرفعال‌کردن اتصال محلی</button>
            </form>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <?php if ($offlineScan['scripts_generated'] && $geoHealth['status'] !== 'ok'): ?>
        <div class="fleet-alert info" style="margin-top:12px">
          <strong>گام پایانی — ورود نقشه به PostGIS و فعال‌سازی بدون Docker:</strong>
          به‌دلیل محدودیت امنیتی مرورگر، PHP دستور سیستمی اجرا نمی‌کند. فایل پیکربندی <code>geo-service/.env.local.php</code>، تنظیم آمادهٔ Apache/Nginx و اسکریپت بومی با کلید HMAC همگام‌شده برای شما ساخته شدند. تنها <strong>یک بار</strong> روی سرور اجرا کنید، Apache/Nginx را restart کنید و سپس دکمهٔ <strong>«تست و فعال‌سازی اتصال سرویس نقشه»</strong> بالا را بزنید:
          <?php
              $winCmd = 'powershell -ExecutionPolicy Bypass -File "' . rtrim(APP_ROOT, "/\\") . '\\storage\\fleet-offline\\generated\\setup-native-windows.ps1" -ConfigureApache -WithRouting';
              $linCmd = 'bash "' . rtrim(APP_ROOT, "/\\") . '/storage/fleet-offline/generated/setup-native-linux.sh" --with-routing';
          ?>
          <div class="fleet-cmd-grid">
            <div>
              <div class="fleet-inline" style="justify-content:space-between;margin-bottom:2px">
                <span class="fleet-muted">ویندوز (PowerShell با دسترسی Administrator — تنظیم خودکار XAMPP + مسیریابی):</span>
                <button type="button" class="button secondary fleet-btn-sm" data-copy-text="<?= e($winCmd) ?>">کپی دستور</button>
              </div>
              <code class="fleet-path-code" dir="ltr"><?= e($winCmd) ?></code>
              <span class="fleet-muted" style="display:block;margin-top:3px">گراف فشردهٔ مسیریابی خیابانی (<code>pgRouting</code>) به‌صورت پیش‌فرض ساخته می‌شود (و حتی بدون آن موتور داخلی PostGIS مسیر را از خیابان‌های مجاز می‌کشد). با <code>-ConfigureApache</code> فایل‌های XAMPP همراه بکاپ تنظیم می‌شوند؛ برای ردکردن ساخت گراف: <code>-SkipRouting</code>.</span>
            </div>
            <div>
              <div class="fleet-inline" style="justify-content:space-between;margin-bottom:2px">
                <span class="fleet-muted">لینوکس (Bash — پس از نصب postgresql + postgis + osm2pgsql):</span>
                <button type="button" class="button secondary fleet-btn-sm" data-copy-text="<?= e($linCmd) ?>">کپی دستور</button>
              </div>
              <code class="fleet-path-code" dir="ltr"><?= e($linCmd) ?></code>
              <span class="fleet-muted" style="display:block;margin-top:3px">گراف مسیریابی <code>pgRouting</code> به‌صورت پیش‌فرض (در صورت نصب بودن افزونه) ساخته می‌شود؛ برای ردکردن آن می‌توانید از <code>--skip-routing</code> استفاده کنید.</span>
            </div>
          </div>
          <div class="fleet-muted" style="margin-top:8px">
            تنظیم آمادهٔ وب‌سرور: <code dir="ltr">storage/fleet-offline/generated/apache-fleet-geo-native.conf</code> (یا <code dir="ltr">nginx-fleet-geo-native.conf</code>)
            <?php if (!$offlineScan['pdo_pgsql_ready']): ?>
              · <strong>یادآوری:</strong> افزونهٔ <code>extension=pdo_pgsql</code> در <code>php.ini</code> هنوز خاموش است.
            <?php endif; ?>
          </div>
        </div>
      <?php endif; ?>

      <?php if ($lastRep && !empty($lastRep['steps']) && is_array($lastRep['steps'])): ?>
        <div style="margin-top:14px">
          <h3 style="margin:0 0 8px">گزارش آخرین نصب <span class="fleet-muted" style="font-weight:400">(<?= e(fleet_fmt_dt((string) ($lastRep['ran_at'] ?? ''))) ?><?= !empty($lastRep['actor_name']) ? ' · ' . e((string) $lastRep['actor_name']) : '' ?>)</span></h3>
          <ul class="fleet-report-list">
            <?php foreach ($lastRep['steps'] as $st):
                $sCode = (string) ($st['status'] ?? 'info');
                $pCls = $sCode === 'ok' ? '' : ($sCode === 'error' ? 'bad' : ($sCode === 'warn' ? 'warn' : 'info'));
                $pLbl = $sCode === 'ok' ? 'موفق' : ($sCode === 'error' ? 'خطا' : ($sCode === 'warn' ? 'نیازمند اقدام' : 'اطلاع'));
            ?>
              <li>
                <span class="fleet-pill <?= e($pCls) ?>"><?= e($pLbl) ?></span>
                <div>
                  <strong><?= e((string) ($st['title'] ?? '')) ?></strong>
                  <div class="fleet-muted"><?= e((string) ($st['detail'] ?? '')) ?></div>
                </div>
              </li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>
    </section>

    <div class="fleet-grid-2">
      <section class="fleet-card">
        <h2>تنظیمات مسیریابی و زمان پیش‌فرض سفر</h2>
        <div class="fleet-alert <?= $geoHealth['status'] === 'ok' ? 'ok' : ($geoHealth['configured'] ? 'warn' : 'info') ?>" style="margin-bottom:12px">
          <strong>وضعیت سرویس نقشه آفلاین (<code>geo-service</code>):</strong>
          <?php if (!$geoHealth['configured']): ?>
            خاموش (در حالت دوگانهٔ ظرفیت‌محور بدون نقشه)
          <?php elseif ($geoHealth['status'] === 'ok'): ?>
            متصل و آماده (<?= $cfgGeoLocked ? '<code>config.php</code>' : 'تنظیم محلی نصب‌کننده' ?>) · پوشش تهران/البرز: <?= $geoHealth['coverage_ready'] ? 'تأییدشده' : 'بارگذاری‌نشده' ?> · نسخه داده: <span class="fleet-mono"><?= e((string) ($geoHealth['data_version'] ?: '—')) ?></span>
          <?php else: ?>
            پیکربندی‌شده اما در دسترس نیست (<?= e((string) ($geoHealth['error'] ?? $geoHealth['status'])) ?>)
          <?php endif; ?>
        </div>
        <form method="post">
          <?= csrf_field() ?><input type="hidden" name="action" value="save_fleet_settings">
          <label class="fleet-check">
            <input type="checkbox" name="strict_routing" value="1" <?= $strictRouting ? 'checked' : '' ?>>
            <strong>حالت مسیریابی سخت‌گیرانه (Fail-Closed):</strong> در نبود Valhalla، تأیید تخصیص و ثبت مقصد مسدود شود.
          </label>
          <p class="fleet-muted">پیشنهاد پیش‌فرض: خاموش (حالت دوگانه — هنگام روشن بودن Valhalla بررسی مسیر انجام می‌شود و هنگام خاموشی/اختلال، تخصیص ظرفیت‌محور با هشدار و ثبت ممیزی ادامه می‌یابد).</p>
          <div class="fleet-field" style="margin-top:10px">
            <label for="fDefMin">مدت پیش‌فرض سفر یک‌طرفه (دقیقه، بین ۱۵ تا ۱۴۴۰)</label>
            <input id="fDefMin" type="number" name="default_trip_minutes" min="15" max="1440" value="<?= $defMin ?>" required dir="ltr">
          </div>
          <button class="button" type="submit" style="margin-top:12px">ذخیره تنظیمات</button>
        </form>
      </section>

      <section class="fleet-card">
        <h2>قواعد اولویت‌بندی سازمانی (نسخه فعلی: v<?= (int) ($activeRule['rule_version'] ?? 0) ?>)</h2>
        <p class="fleet-muted">عدد رتبه کمتر = اولویت بالاتر. وزن جایگاه سازمانی باید حداقل ۳ برابر وزن فوریت باشد.</p>
        <form method="post">
          <?= csrf_field() ?><input type="hidden" name="action" value="save_priority_rule">
          <div class="fleet-grid">
            <div class="fleet-field"><label>عنوان نسخه</label><input name="title" value="<?= e((string) ($activeRule['title'] ?? 'اولویت سازمانی ناوگان')) ?>" required></div>
            <div class="fleet-field"><label>وزن جایگاه سازمانی</label><input type="number" name="organization_weight" min="3" max="100000" value="<?= (int) ($activeRule['organization_weight'] ?? 1000) ?>" required dir="ltr"></div>
            <div class="fleet-field"><label>وزن فوریت</label><input type="number" name="urgency_weight" min="1" max="10000" value="<?= (int) ($activeRule['urgency_weight'] ?? 100) ?>" required dir="ltr"></div>
          </div>
          <?php if ($orgUnits): ?>
            <h3>رتبه واحدهای سازمانی فعال</h3>
            <div class="fleet-grid">
              <?php foreach ($orgUnits as $idx => $ou): $oid = (string) (int) $ou['id']; ?>
                <div class="fleet-field"><label><?= e((string) $ou['name']) ?></label><input type="number" name="org_unit_rank[<?= e($oid) ?>]" min="1" max="9999" value="<?= (int) ($orgRanks[$oid] ?? (($idx + 1) * 10)) ?>" required dir="ltr"></div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
          <button class="button" type="submit" style="margin-top:12px">فعال‌سازی نسخه جدید قواعد</button>
        </form>
      </section>
    </div>
  <?php endif; ?>
  </div>
</main>
<script src="assets/fleet.js?v=<?= e($assetVer) ?>" defer></script>
<?php render_footer(); ?>
