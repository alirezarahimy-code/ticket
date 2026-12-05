<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/render.php';
require_once __DIR__ . '/modules/fleet/FleetGeoClient.php';
require_once __DIR__ . '/modules/fleet/FleetService.php';

$page = 'fleet';
$user = require_login();

function fleet_page_url(string $page = 'dashboard', array $extra = []): string
{
    return 'fleet.php?' . http_build_query(array_merge(['page' => $page], $extra));
}

function fleet_page_guard(array $user, string $page): void
{
    // Driver self-service is authorized by the active fleet_drivers row after schema preflight,
    // not by granting a broad role permission to every user who might be a driver.
    if ($page === 'my-missions') return;
    $rules = [
        'dashboard' => ['fleet.request.create', 'fleet.request.view_own', 'fleet.dispatch.view', 'fleet.driver.view', 'fleet.mission.view'],
        'new-request' => ['fleet.request.create'],
        'requests' => ['fleet.request.view_own', 'fleet.request.view_all', 'fleet.dispatch.view'],
        'drivers' => ['fleet.driver.view', 'fleet.driver.manage', 'fleet.driver.presence'],
        'vehicles' => ['fleet.vehicle.view', 'fleet.vehicle.manage'],
        'dispatch' => ['fleet.dispatch.view'],
        'candidates' => ['fleet.dispatch.assign', 'fleet.dispatch.approve'],
        'missions' => ['fleet.mission.view'],
        'my-missions' => ['fleet.request.create', 'fleet.mission.execute'],
        'destinations' => ['fleet.destination.view', 'fleet.destination.manage'],
        'executive-services' => ['fleet.executive_service.view', 'fleet.executive_service.manage'],
        'settings' => ['fleet.settings.manage'],
        'reports' => ['fleet.report.view'],
    ];
    $allowed = $rules[$page] ?? [];
    if (!$allowed || !user_can_any($user, $allowed)) {
        security_log_access_denied($user, implode('|', $allowed), 'fleet-' . $page);
        http_response_code(403);
        render_header('عدم دسترسی به مدیریت ناوگان', $user);
        echo '<section class="page-heading"><div><span class="eyebrow">مدیریت ناوگان</span><h1>دسترسی مجاز نیست</h1><p>برای دریافت مجوز مناسب با مسئول سامانه هماهنگ کنید.</p></div><a class="button" href="index.php">بازگشت</a></section>';
        render_footer();
        exit;
    }
}

$activePage = trim((string) ($_GET['page'] ?? 'dashboard'));
$validPages = ['dashboard', 'new-request', 'requests', 'drivers', 'vehicles', 'dispatch', 'candidates', 'missions', 'destinations', 'my-missions', 'executive-services', 'settings', 'reports'];
if (!in_array($activePage, $validPages, true)) $activePage = 'dashboard';
fleet_page_guard($user, $activePage);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        require_csrf();
        fleet_require_schema();
        $action = (string) ($_POST['action'] ?? '');
        $returnPage = (string) ($_POST['return_page'] ?? 'dashboard');
        if (!in_array($returnPage, $validPages, true)) $returnPage = 'dashboard';
        switch ($action) {
            case 'create_request':
                $id = fleet_create_request($user, $_POST);
                flash('success', 'درخواست خودرو با موفقیت ثبت شد. شماره درخواست: ' . $id);
                $returnPage = 'requests';
                break;
            case 'save_vehicle':
                $id = fleet_save_vehicle($user, $_POST);
                flash('success', 'خودرو ثبت شد. شناسه: ' . $id);
                $returnPage = 'vehicles';
                break;
            case 'set_vehicle_status':
                fleet_set_vehicle_status($user, (int) ($_POST['vehicle_id'] ?? 0), (string) ($_POST['status'] ?? ''), (string) ($_POST['reason'] ?? ''));
                flash('success', 'وضعیت خودرو و سابقه آن ثبت شد.');
                $returnPage = 'vehicles';
                break;
            case 'save_driver':
                $id = fleet_save_driver($user, $_POST);
                flash('success', 'راننده و خودروی ثابت او ثبت شدند. شناسه: ' . $id);
                $returnPage = 'drivers';
                break;
            case 'change_driver_vehicle':
                fleet_change_driver_vehicle($user, (int) ($_POST['driver_id'] ?? 0), (int) ($_POST['vehicle_id'] ?? 0), (string) ($_POST['reason'] ?? ''));
                flash('success', 'خودروی ثابت راننده با ثبت تاریخچه تغییر کرد.');
                $returnPage = 'drivers';
                break;
            case 'set_presence':
                fleet_set_presence($user, (int) ($_POST['driver_id'] ?? 0), (string) ($_POST['status'] ?? ''), (string) ($_POST['note'] ?? ''));
                flash('success', 'وضعیت حضور راننده ثبت شد.');
                $returnPage = 'drivers';
                break;
            case 'suggest_assignment':
                $missionId = fleet_suggest_for_request($user, (int) ($_POST['request_id'] ?? 0));
                flash('success', 'پیشنهادهای تخصیص ساخته شد. گزینه‌های واجد شرایط را بررسی کنید.');
                redirect(fleet_page_url('candidates', ['mission_id' => $missionId]));
                break;
            case 'suggest_group':
                $requestIds = $_POST['request_ids'] ?? [];
                if (!is_array($requestIds)) throw new RuntimeException('فهرست درخواست‌های انتخاب‌شده معتبر نیست.');
                $missionId = fleet_suggest_grouped_requests($user, $requestIds);
                flash('success', 'پیشنهاد مأموریت مشترک ساخته شد؛ درخواست‌ها مستقل باقی مانده‌اند.');
                redirect(fleet_page_url('candidates', ['mission_id' => $missionId]));
                break;
            case 'approve_candidate':
                $id = fleet_approve_candidate($user, (int) ($_POST['candidate_id'] ?? 0), (string) ($_POST['reason'] ?? ''));
                flash('success', 'تخصیص با موفقیت تأیید شد. شناسه تخصیص: ' . $id);
                $returnPage = 'missions';
                break;
            case 'create_transfer_leg':
                $id = fleet_create_transfer_leg($user, $_POST);
                flash('success', 'مرحله جایگزین و درخواست تحویل دوطرفه ایجاد شد. شناسه تخصیص: ' . $id);
                $returnPage = 'missions';
                break;
            case 'reassign_assignment':
                fleet_reassign_assignment($user, (int) ($_POST['assignment_id'] ?? 0), (int) ($_POST['driver_id'] ?? 0), (string) ($_POST['reason'] ?? ''));
                flash('success', 'راننده و خودروی ثابت جایگزین به تخصیص تأییدشده متصل شدند.');
                $returnPage = 'missions';
                break;
            case 'driver_confirm_transfer':
                fleet_driver_confirm_transfer($user, (int) ($_POST['transfer_id'] ?? 0), (string) ($_POST['side'] ?? ''));
                flash('success', 'تأیید تحویل/دریافت ثبت شد.');
                $returnPage = 'my-missions';
                break;
            case 'driver_start_mission':
                fleet_driver_start_assignment($user, (int) ($_POST['assignment_id'] ?? 0));
                flash('success', 'شروع مأموریت ثبت شد.');
                $returnPage = 'my-missions';
                break;
            case 'driver_board_passenger':
                fleet_driver_passenger_event($user, (int) ($_POST['assignment_id'] ?? 0), (int) ($_POST['itinerary_id'] ?? 0), 'board');
                flash('success', 'سوارشدن مسافر ثبت شد.');
                $returnPage = 'my-missions';
                break;
            case 'driver_alight_passenger':
                fleet_driver_passenger_event($user, (int) ($_POST['assignment_id'] ?? 0), (int) ($_POST['itinerary_id'] ?? 0), 'alight');
                flash('success', 'پیاده‌شدن مسافر ثبت شد.');
                $returnPage = 'my-missions';
                break;
            case 'driver_complete_mission':
                fleet_driver_complete_assignment($user, (int) ($_POST['assignment_id'] ?? 0));
                flash('success', 'پایان مأموریت ثبت شد.');
                $returnPage = 'my-missions';
                break;
            case 'driver_complete_mission_stop':
                fleet_driver_complete_mission_stop($user, (int) ($_POST['assignment_id'] ?? 0), (int) ($_POST['stop_id'] ?? 0));
                flash('success', 'تکمیل توقف میانی ثبت شد.');
                $returnPage = 'my-missions';
                break;
            case 'driver_report_issue':
                fleet_driver_report_issue($user, (int) ($_POST['assignment_id'] ?? 0), (string) ($_POST['reason'] ?? ''));
                flash('success', 'گزارش مشکل/تأخیر ثبت شد.');
                $returnPage = 'my-missions';
                break;
            case 'cancel_request':
                fleet_cancel_request($user, (int) ($_POST['request_id'] ?? 0), (string) ($_POST['reason'] ?? ''));
                flash('success', 'درخواست لغو شد.');
                $returnPage = 'requests';
                break;
            case 'save_destination':
                $id = fleet_save_destination($user, $_POST);
                flash('success', 'مقصد ثبت شد. شناسه: ' . $id);
                $returnPage = 'destinations';
                break;
            case 'grant_destination':
                fleet_grant_destination_permission($user, $_POST);
                flash('success', 'مجوز ورود راننده به مقصد ثبت شد.');
                $returnPage = 'destinations';
                break;
            case 'save_executive_service':
                $id = fleet_save_executive_service($user, $_POST);
                flash('success', 'برنامه سرویس مدیران ثبت شد. شناسه: ' . $id);
                $returnPage = 'executive-services';
                break;
            case 'add_executive_member':
                $id = fleet_add_executive_member($user, $_POST);
                flash('success', 'عضو به سرویس مدیران افزوده شد. شناسه: ' . $id);
                $returnPage = 'executive-services';
                break;
            case 'add_executive_stop':
                $id = fleet_add_executive_stop($user, $_POST);
                flash('success', 'توقف سرویس ثبت شد. شناسه: ' . $id);
                $returnPage = 'executive-services';
                break;
            case 'create_executive_run':
                $id = fleet_create_executive_run($user, $_POST);
                flash('success', 'اجرای روزانه سرویس و رزرو راننده/خودرو ثبت شد. شناسه اجرا: ' . $id);
                $returnPage = 'executive-services';
                break;
            case 'save_priority_rule':
                $version = fleet_save_priority_rule($user, $_POST);
                flash('success', 'قاعده اولویت ناوگان با نسخه ' . $version . ' فعال شد.');
                $returnPage = 'settings';
                break;
            case 'driver_start_executive_run':
                fleet_driver_start_executive_run($user, (int) ($_POST['run_id'] ?? 0));
                flash('success', 'شروع سرویس مدیران ثبت شد.');
                $returnPage = 'my-missions';
                break;
            case 'driver_complete_executive_stop':
                fleet_driver_complete_executive_stop($user, (int) ($_POST['run_id'] ?? 0), (int) ($_POST['stop_id'] ?? 0));
                flash('success', 'تکمیل توقف سرویس ثبت شد.');
                $returnPage = 'my-missions';
                break;
            case 'driver_complete_executive_run':
                fleet_driver_complete_executive_run($user, (int) ($_POST['run_id'] ?? 0));
                flash('success', 'پایان سرویس مدیران ثبت شد.');
                $returnPage = 'my-missions';
                break;
            default:
                throw new RuntimeException('عملیات ناوگان شناخته‌شده نیست.');
        }
        redirect(fleet_page_url($returnPage));
    } catch (Throwable $exception) {
        flash('danger', $exception instanceof RuntimeException ? $exception->getMessage() : 'عملیات انجام نشد. خطا در گزارش سامانه ثبت شد.');
        app_error_log('[fleet] ' . get_class($exception) . ': ' . $exception->getMessage());
        redirect(fleet_page_url($activePage, isset($_GET['mission_id']) ? ['mission_id' => (int) $_GET['mission_id']] : []));
    }
}

try {
    fleet_require_schema();
} catch (Throwable $exception) {
    http_response_code(503);
    render_header('مدیریت ناوگان — آماده‌سازی پایگاه داده', $user);
    echo '<section class="page-heading"><div><span class="eyebrow">مرحله نصب</span><h1>ساختار پایگاه داده ناوگان آماده نیست</h1><p>' . e($exception->getMessage()) . '</p></div></section>';
    render_footer();
    exit;
}

$currentDriverId = fleet_current_driver_id($user);
if ($activePage === 'my-missions' && $currentDriverId <= 0) {
    security_log_access_denied($user, 'active fleet driver', 'fleet-my-missions');
    http_response_code(403);
    render_header('فضای کاری راننده', $user);
    echo '<section class="page-heading"><h1>دسترسی راننده فعال نیست</h1><p>برای مشاهده برنامه مأموریت‌ها، حساب کاربری باید در فهرست رانندگان فعال ناوگان ثبت شده باشد.</p></section>';
    render_footer();
    exit;
}
$canDispatch = user_can($user, 'fleet.dispatch.view');
$canManageDrivers = user_can($user, 'fleet.driver.manage');
$canManageVehicles = user_can($user, 'fleet.vehicle.manage');
$canManageDestinations = user_can($user, 'fleet.destination.manage');
$canManageExecutive = user_can($user, 'fleet.executive_service.manage');
$canPresence = user_can($user, 'fleet.driver.presence');
$canApprove = user_can($user, 'fleet.dispatch.approve');
$canAssign = user_can($user, 'fleet.dispatch.assign');
$canReassign = $canAssign && $canApprove;
$canCreateRequest = user_can($user, 'fleet.request.create');

$canViewAllRequests = user_can_any($user, ['fleet.request.view_all', 'fleet.dispatch.view']);
$canViewDrivers = user_can_any($user, ['fleet.driver.view', 'fleet.driver.manage', 'fleet.driver.presence']);
$canViewVehicles = user_can_any($user, ['fleet.vehicle.view', 'fleet.vehicle.manage']);
$canViewDestinations = user_can_any($user, ['fleet.destination.view', 'fleet.destination.manage']);
$requests = [];
if (in_array($activePage, ['dashboard', 'requests', 'dispatch'], true)
    && user_can_any($user, ['fleet.request.view_own', 'fleet.request.view_all', 'fleet.dispatch.view'])) {
    $requests = fleet_request_rows($user, $canViewAllRequests ? 'all' : 'own');
}
$drivers = [];
$driverVehicleHistory = [];
if ($activePage === 'drivers' && $canManageDrivers) {
    $driverVehicleHistory = db()->query("SELECT h.*, u.full_name AS driver_name, v.vehicle_code, v.plate_number, a.full_name AS approved_by_name FROM fleet_driver_vehicle_history h JOIN fleet_drivers d ON d.id=h.driver_id JOIN users u ON u.id=d.user_id JOIN fleet_vehicles v ON v.id=h.vehicle_id LEFT JOIN users a ON a.id=h.approved_by ORDER BY h.starts_at DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
}
$vehicles = [];
$vehicleStatusHistory = [];
if ($activePage === 'vehicles' && $canManageVehicles) {
    $vehicleStatusHistory = db()->query("SELECT h.*, v.vehicle_code, u.full_name AS changed_by_name FROM fleet_vehicle_status_history h JOIN fleet_vehicles v ON v.id=h.vehicle_id LEFT JOIN users u ON u.id=h.changed_by ORDER BY h.started_at DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
}
$destinations = [];
$activeUsers = [];
if (($canViewDrivers || $canManageExecutive || $canAssign) && in_array($activePage, ['dashboard', 'drivers', 'dispatch', 'destinations', 'executive-services', 'missions'], true)) {
    $drivers = db()->query("SELECT d.id, d.user_id, d.default_vehicle_id, d.is_active, u.full_name, u.username, v.vehicle_code, v.plate_number, v.operational_capacity, v.is_active AS vehicle_active, v.status AS vehicle_status, p.status AS presence_status FROM fleet_drivers d JOIN users u ON u.id = d.user_id LEFT JOIN fleet_vehicles v ON v.id = d.default_vehicle_id LEFT JOIN fleet_driver_presence p ON p.driver_id = d.id AND p.work_date = CURRENT_DATE() WHERE u.is_active = 1 ORDER BY d.is_active DESC, u.full_name LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
}
if (($canViewVehicles || $canManageExecutive || $canAssign) && in_array($activePage, ['dashboard', 'vehicles', 'drivers', 'dispatch', 'executive-services', 'missions'], true)) {
    $vehicles = db()->query('SELECT * FROM fleet_vehicles ORDER BY is_active DESC, vehicle_code LIMIT 500')->fetchAll(PDO::FETCH_ASSOC);
}
if (($canViewDestinations || $canManageExecutive || $canAssign) && in_array($activePage, ['dashboard', 'destinations', 'new-request', 'dispatch', 'missions', 'executive-services'], true)) {
    $destinations = db()->query('SELECT * FROM fleet_destinations WHERE is_active = 1 ORDER BY title LIMIT 500')->fetchAll(PDO::FETCH_ASSOC);
}
if (($activePage === 'drivers' && $canManageDrivers) || ($activePage === 'executive-services' && $canManageExecutive)) {
    $activeUsers = db()->query("SELECT u.id, u.full_name, u.username FROM users u WHERE u.is_active = 1 AND NOT EXISTS (SELECT 1 FROM fleet_drivers d WHERE d.user_id = u.id) ORDER BY u.full_name LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
}

$executiveServices = [];
$executiveMembers = [];
$executiveStops = [];
$executiveRuns = [];
if (in_array($activePage, ['executive-services', 'dashboard'], true) && user_can_any($user, ['fleet.executive_service.view', 'fleet.executive_service.manage'])) {
    $executiveServices = db()->query('SELECT * FROM fleet_executive_services WHERE is_active = 1 ORDER BY service_period, target_time, title')->fetchAll(PDO::FETCH_ASSOC);
}
if ($activePage === 'executive-services' && user_can($user, 'fleet.executive_service.manage')) {
    $executiveMembers = db()->query("SELECT m.*, s.title AS service_title FROM fleet_executive_service_members m JOIN fleet_executive_services s ON s.id=m.service_id WHERE m.is_active=1 ORDER BY s.title, m.pickup_sequence, m.member_name_snapshot")->fetchAll(PDO::FETCH_ASSOC);
    $executiveStops = db()->query("SELECT st.*, s.title AS service_title, m.member_name_snapshot FROM fleet_executive_service_stops st JOIN fleet_executive_services s ON s.id=st.service_id LEFT JOIN fleet_executive_service_members m ON m.id=st.member_id WHERE st.is_active=1 ORDER BY s.title, st.sequence_no")->fetchAll(PDO::FETCH_ASSOC);
    $executiveRuns = db()->query("SELECT r.*, s.title AS service_title, d.id AS driver_id, u.full_name AS driver_name, v.plate_number, p.status AS presence_status FROM fleet_executive_service_runs r JOIN fleet_executive_services s ON s.id=r.service_id JOIN fleet_drivers d ON d.id=r.driver_id JOIN users u ON u.id=d.user_id JOIN fleet_vehicles v ON v.id=r.vehicle_id LEFT JOIN fleet_driver_presence p ON p.driver_id=d.id AND p.work_date=r.service_date ORDER BY r.service_date DESC, s.title, r.run_no DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
}
$orgUnits = [];
$activePriorityRule = null;
$priorityConfig = [];
if ($activePage === 'settings' && user_can($user, 'fleet.settings.manage')) {
    $orgUnits = db()->query('SELECT id, name, parent_id, unit_type, sort_order FROM org_units WHERE is_active = 1 ORDER BY company_id, parent_id, sort_order, name')->fetchAll(PDO::FETCH_ASSOC);
    $activePriorityRule = db()->query('SELECT * FROM fleet_priority_rules WHERE is_active = 1 ORDER BY rule_version DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: null;
    $priorityConfig = $activePriorityRule ? (json_decode((string) $activePriorityRule['config_json'], true) ?: []) : [];
}
$transferRows = [];
$transferGroups = [];
if ($activePage === 'missions' && $canReassign) {
    $transferRows = db()->query("SELECT DISTINCT i.id AS itinerary_id, i.passenger_id, i.request_id, i.dropoff_mission_stop_id, dropoff_stop.geo_ref AS final_destination_geo_ref, p.full_name_snapshot, r.request_no, m.id AS mission_id, m.mission_no, a.id AS assignment_id, a.driver_id AS from_driver_id, u.full_name AS from_driver_name, handover_stop.id AS handover_stop_id, handover_stop.sequence_no AS handover_sequence_no, handover_stop.geo_ref AS handover_geo_ref, handover_stop.note AS handover_note FROM fleet_passenger_itinerary i JOIN fleet_request_passengers p ON p.id=i.passenger_id AND p.request_id=i.request_id JOIN fleet_requests r ON r.id=i.request_id JOIN fleet_mission_legs l ON l.id=i.mission_leg_id JOIN fleet_missions m ON m.id=l.mission_id JOIN fleet_assignments a ON a.mission_leg_id=l.id JOIN fleet_drivers d ON d.id=a.driver_id JOIN users u ON u.id=d.user_id JOIN fleet_mission_stops pickup_stop ON pickup_stop.id=i.pickup_mission_stop_id JOIN fleet_mission_stops dropoff_stop ON dropoff_stop.id=i.dropoff_mission_stop_id JOIN fleet_mission_stops handover_stop ON handover_stop.mission_leg_id=l.id AND handover_stop.stop_type='waypoint' AND handover_stop.sequence_no>pickup_stop.sequence_no AND handover_stop.sequence_no<dropoff_stop.sequence_no JOIN fleet_request_stops request_waypoint ON request_waypoint.request_id=i.request_id AND request_waypoint.stop_type='waypoint' AND request_waypoint.geo_ref=handover_stop.geo_ref WHERE i.status='boarded' AND a.status='started' AND m.status='in_progress' AND NOT EXISTS (SELECT 1 FROM fleet_passenger_transfers t WHERE t.from_itinerary_id=i.id AND t.status IN ('pending','confirmed')) ORDER BY assignment_id, handover_sequence_no, itinerary_id")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($transferRows as $transferRow) $transferGroups[(int)$transferRow['assignment_id'].':'.(int)$transferRow['handover_stop_id']][] = $transferRow;
}
$absentAssignments = [];
$replacementCandidates = [];
if ($activePage === 'missions' && $canReassign) {
    $absentAssignments = db()->query("SELECT a.id AS assignment_id, a.starts_at, a.ends_at, m.mission_no, u.full_name AS driver_name, p.status AS presence_status FROM fleet_assignments a JOIN fleet_mission_legs l ON l.id=a.mission_leg_id JOIN fleet_missions m ON m.id=l.mission_id JOIN fleet_drivers d ON d.id=a.driver_id JOIN users u ON u.id=d.user_id LEFT JOIN fleet_driver_presence p ON p.driver_id=d.id AND p.work_date=DATE(a.starts_at) WHERE a.status='approved' AND m.status IN ('assigned','in_progress') AND DATE(a.starts_at)=CURRENT_DATE() AND (p.status IS NULL OR p.status<>'present') ORDER BY a.starts_at LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($absentAssignments as $absentAssignment) {
        $replacementCandidates[(int) $absentAssignment['assignment_id']] = fleet_assignment_replacement_candidates($user, (int) $absentAssignment['assignment_id']);
    }
}
$pendingTransfers = [];
if ($activePage === 'missions' && $canReassign) {
    $pendingTransfers = db()->query("SELECT t.id, t.transferred_at, t.reason, t.passenger_condition, t.from_driver_confirmed_at, t.to_driver_confirmed_at, p.full_name_snapshot, m.mission_no, fu.full_name AS from_driver_name, tu.full_name AS to_driver_name FROM fleet_passenger_transfers t JOIN fleet_request_passengers p ON p.id=t.passenger_id JOIN fleet_mission_legs fl ON fl.id=t.from_mission_leg_id JOIN fleet_missions m ON m.id=fl.mission_id JOIN fleet_assignments fa ON fa.id=t.from_assignment_id JOIN fleet_drivers fd ON fd.id=fa.driver_id JOIN users fu ON fu.id=fd.user_id JOIN fleet_assignments ta ON ta.id=t.to_assignment_id JOIN fleet_drivers td ON td.id=ta.driver_id JOIN users tu ON tu.id=td.user_id WHERE t.status='pending' ORDER BY t.transferred_at")->fetchAll(PDO::FETCH_ASSOC);
}
$transferConfirmations = [];
if ($activePage === 'my-missions' && $currentDriverId > 0) {
    $tc = db()->prepare("SELECT t.id, t.status, t.transferred_at, t.reason, t.passenger_condition, t.from_driver_confirmed_at, t.to_driver_confirmed_at, p.full_name_snapshot, m.mission_no, fa.driver_id AS from_driver_id, fu.full_name AS from_driver_name, ta.driver_id AS to_driver_id, tu.full_name AS to_driver_name FROM fleet_passenger_transfers t JOIN fleet_request_passengers p ON p.id=t.passenger_id JOIN fleet_mission_legs fl ON fl.id=t.from_mission_leg_id JOIN fleet_missions m ON m.id=fl.mission_id JOIN fleet_assignments fa ON fa.id=t.from_assignment_id JOIN fleet_drivers fd ON fd.id=fa.driver_id JOIN users fu ON fu.id=fd.user_id JOIN fleet_assignments ta ON ta.id=t.to_assignment_id JOIN fleet_drivers td ON td.id=ta.driver_id JOIN users tu ON tu.id=td.user_id WHERE t.status='pending' AND (fa.driver_id=? OR ta.driver_id=?) ORDER BY t.transferred_at");
    $tc->execute([$currentDriverId, $currentDriverId]);
    $transferConfirmations = $tc->fetchAll(PDO::FETCH_ASSOC);
}
$driverExecutiveRuns = [];
if ($activePage === 'my-missions' && $currentDriverId > 0) {
    $er = db()->prepare("SELECT r.*, s.title AS service_title, s.service_period, v.plate_number, v.vehicle_code FROM fleet_executive_service_runs r JOIN fleet_executive_services s ON s.id=r.service_id JOIN fleet_vehicles v ON v.id=r.vehicle_id WHERE r.driver_id = ? AND r.status IN ('planned','in_progress') ORDER BY r.planned_start LIMIT 50");
    $er->execute([$currentDriverId]);
    $driverExecutiveRuns = $er->fetchAll(PDO::FETCH_ASSOC);
}
$driverAssignments = [];
if ($activePage === 'my-missions' && $currentDriverId > 0) {
    $dq = db()->prepare("SELECT a.id AS assignment_id, a.status AS assignment_status, a.starts_at, a.ends_at, a.mission_leg_id, m.id AS mission_id, m.mission_no, reqs.request_no, reqs.purpose, v.plate_number, v.vehicle_code FROM fleet_assignments a JOIN fleet_mission_legs l ON l.id = a.mission_leg_id JOIN fleet_missions m ON m.id = l.mission_id JOIN (SELECT mr.mission_id, GROUP_CONCAT(DISTINCT r.request_no ORDER BY r.request_no SEPARATOR ', ') AS request_no, GROUP_CONCAT(DISTINCT r.purpose ORDER BY r.purpose SEPARATOR ' / ') AS purpose FROM fleet_mission_requests mr JOIN fleet_requests r ON r.id = mr.request_id WHERE mr.status = 'active' GROUP BY mr.mission_id) reqs ON reqs.mission_id = m.id JOIN fleet_vehicles v ON v.id = a.vehicle_id WHERE a.driver_id = ? AND a.status IN ('approved','started') ORDER BY a.starts_at ASC LIMIT 100");
    $dq->execute([$currentDriverId]);
    $driverAssignments = $dq->fetchAll(PDO::FETCH_ASSOC);
}
$missions = [];
if (in_array($activePage, ['dashboard', 'missions'], true) && user_can($user, 'fleet.mission.view')) {
    $missions = db()->query("SELECT m.id, m.mission_no, m.status, m.planned_start, m.planned_end, reqs.request_no, reqs.purpose, u.full_name AS driver_name, v.plate_number FROM fleet_missions m JOIN (SELECT mr.mission_id, GROUP_CONCAT(DISTINCT r.request_no ORDER BY r.request_no SEPARATOR ', ') AS request_no, GROUP_CONCAT(DISTINCT r.purpose ORDER BY r.purpose SEPARATOR ' / ') AS purpose FROM fleet_mission_requests mr JOIN fleet_requests r ON r.id = mr.request_id WHERE mr.status = 'active' GROUP BY mr.mission_id) reqs ON reqs.mission_id = m.id LEFT JOIN (SELECT mission_id, MAX(sequence_no) AS sequence_no FROM fleet_mission_legs GROUP BY mission_id) latest_leg ON latest_leg.mission_id = m.id LEFT JOIN fleet_mission_legs l ON l.mission_id = latest_leg.mission_id AND l.sequence_no = latest_leg.sequence_no LEFT JOIN fleet_assignments a ON a.mission_leg_id = l.id AND a.status IN ('approved','started','completed') LEFT JOIN fleet_drivers d ON d.id = a.driver_id LEFT JOIN users u ON u.id = d.user_id LEFT JOIN fleet_vehicles v ON v.id = a.vehicle_id ORDER BY m.planned_start DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
}

$candidates = [];
$missionId = max(0, (int) ($_GET['mission_id'] ?? 0));
if ($activePage === 'candidates' && $missionId > 0) {
    $cq = db()->prepare("SELECT c.id, c.eligible, c.score, c.rejection_codes_json, c.explanation_json, c.decision_status, d.id AS driver_id, u.full_name, v.vehicle_code, v.plate_number, v.operational_capacity, m.mission_no, m.planned_start, m.planned_end, reqs.request_no, reqs.passenger_count, reqs.request_count FROM fleet_assignment_candidates c JOIN fleet_drivers d ON d.id = c.driver_id JOIN users u ON u.id = d.user_id JOIN fleet_vehicles v ON v.id = c.vehicle_id JOIN fleet_missions m ON m.id = c.mission_id JOIN (SELECT mr.mission_id, GROUP_CONCAT(r.request_no ORDER BY r.id SEPARATOR ', ') AS request_no, SUM(r.passenger_count) AS passenger_count, COUNT(*) AS request_count FROM fleet_mission_requests mr JOIN fleet_requests r ON r.id = mr.request_id WHERE mr.status = 'proposed' GROUP BY mr.mission_id) reqs ON reqs.mission_id = m.id WHERE c.mission_id = ? ORDER BY c.eligible DESC, c.score ASC, c.id ASC");
    $cq->execute([$missionId]);
    $candidates = $cq->fetchAll(PDO::FETCH_ASSOC);
}

if ($canViewAllRequests) {
    $requestCount = (int) db()->query("SELECT COUNT(*) FROM fleet_requests WHERE status IN ('submitted','approved')")->fetchColumn();
} elseif (user_can($user, 'fleet.request.view_own')) {
    $requestCountQuery = db()->prepare("SELECT COUNT(*) FROM fleet_requests WHERE requester_user_id = ? AND status IN ('submitted','approved')");
    $requestCountQuery->execute([(int) $user['id']]);
    $requestCount = (int) $requestCountQuery->fetchColumn();
} else {
    $requestCount = null;
}
$reportStart = trim((string) ($_GET['date_from'] ?? date('Y-m-01')));
$reportEnd = trim((string) ($_GET['date_to'] ?? date('Y-m-d')));
$reportStartParsed = DateTime::createFromFormat('!Y-m-d', $reportStart);
if (!$reportStartParsed || $reportStartParsed->format('Y-m-d') !== $reportStart) $reportStart = date('Y-m-01');
$reportEndParsed = DateTime::createFromFormat('!Y-m-d', $reportEnd);
if (!$reportEndParsed || $reportEndParsed->format('Y-m-d') !== $reportEnd) $reportEnd = date('Y-m-d');
if ($reportStart > $reportEnd) [$reportStart, $reportEnd] = [$reportEnd, $reportStart];
$reportSummary = ['requests' => 0, 'missions' => 0, 'completed_assignments' => 0, 'driver_minutes' => 0];
$reportRequestStatuses = [];
$reportMissionStatuses = [];
$reportDriverHours = [];
$reportVehicleHours = [];
if ($activePage === 'reports' && user_can($user, 'fleet.report.view')) {
    $rangeStart = $reportStart . ' 00:00:00';
    $rangeEnd = date('Y-m-d', strtotime($reportEnd . ' +1 day')) . ' 00:00:00';
    $rq = db()->prepare('SELECT COUNT(*) FROM fleet_requests WHERE created_at >= ? AND created_at < ?');
    $rq->execute([$rangeStart, $rangeEnd]);
    $reportSummary['requests'] = (int) $rq->fetchColumn();
    $mq = db()->prepare('SELECT COUNT(*) FROM fleet_missions WHERE created_at >= ? AND created_at < ?');
    $mq->execute([$rangeStart, $rangeEnd]);
    $reportSummary['missions'] = (int) $mq->fetchColumn();
    $aq = db()->prepare("SELECT COUNT(*) FROM fleet_assignments WHERE status='completed' AND completed_at >= ? AND completed_at < ?");
    $aq->execute([$rangeStart, $rangeEnd]);
    $reportSummary['completed_assignments'] = (int) $aq->fetchColumn();
    $requestStatusQ = db()->prepare('SELECT status, COUNT(*) AS total FROM fleet_requests WHERE created_at >= ? AND created_at < ? GROUP BY status ORDER BY total DESC');
    $requestStatusQ->execute([$rangeStart, $rangeEnd]);
    $reportRequestStatuses = $requestStatusQ->fetchAll(PDO::FETCH_ASSOC);
    $missionStatusQ = db()->prepare('SELECT status, COUNT(*) AS total FROM fleet_missions WHERE created_at >= ? AND created_at < ? GROUP BY status ORDER BY total DESC');
    $missionStatusQ->execute([$rangeStart, $rangeEnd]);
    $reportMissionStatuses = $missionStatusQ->fetchAll(PDO::FETCH_ASSOC);
    $driverHoursQ = db()->prepare("SELECT x.driver_id, u.full_name, COUNT(*) AS completed_tasks, SUM(x.minutes) AS total_minutes FROM (SELECT driver_id, TIMESTAMPDIFF(MINUTE, started_at, completed_at) AS minutes FROM fleet_assignments WHERE status='completed' AND started_at >= ? AND completed_at < ? UNION ALL SELECT driver_id, TIMESTAMPDIFF(MINUTE, actual_start, actual_end) AS minutes FROM fleet_executive_service_runs WHERE status='completed' AND actual_start >= ? AND actual_end < ?) x JOIN fleet_drivers d ON d.id=x.driver_id JOIN users u ON u.id=d.user_id GROUP BY x.driver_id, u.full_name ORDER BY total_minutes DESC");
    $driverHoursQ->execute([$rangeStart, $rangeEnd, $rangeStart, $rangeEnd]);
    $reportDriverHours = $driverHoursQ->fetchAll(PDO::FETCH_ASSOC);
    foreach ($reportDriverHours as $driverRow) $reportSummary['driver_minutes'] += (int) $driverRow['total_minutes'];
    $vehicleHoursQ = db()->prepare("SELECT x.vehicle_id, v.vehicle_code, v.plate_number, SUM(x.tasks) AS completed_tasks, SUM(x.minutes) AS total_minutes FROM (SELECT vehicle_id, COUNT(*) AS tasks, SUM(TIMESTAMPDIFF(MINUTE, started_at, completed_at)) AS minutes FROM fleet_assignments WHERE status='completed' AND started_at >= ? AND completed_at < ? GROUP BY vehicle_id UNION ALL SELECT vehicle_id, COUNT(*) AS tasks, SUM(TIMESTAMPDIFF(MINUTE, actual_start, actual_end)) AS minutes FROM fleet_executive_service_runs WHERE status='completed' AND actual_start >= ? AND actual_end < ? GROUP BY vehicle_id) x JOIN fleet_vehicles v ON v.id=x.vehicle_id GROUP BY x.vehicle_id, v.vehicle_code, v.plate_number ORDER BY total_minutes DESC LIMIT 50");
    $vehicleHoursQ->execute([$rangeStart, $rangeEnd, $rangeStart, $rangeEnd]);
    $reportVehicleHours = $vehicleHoursQ->fetchAll(PDO::FETCH_ASSOC);
}
$counts = [
    'requests' => $requestCount,
    'drivers' => $canViewDrivers ? (int) db()->query('SELECT COUNT(*) FROM fleet_drivers WHERE is_active = 1')->fetchColumn() : null,
    'vehicles' => $canViewVehicles ? (int) db()->query("SELECT COUNT(*) FROM fleet_vehicles WHERE is_active = 1 AND status = 'active'")->fetchColumn() : null,
    'missions' => user_can($user, 'fleet.mission.view') ? (int) db()->query("SELECT COUNT(*) FROM fleet_missions WHERE status IN ('assigned','in_progress')")->fetchColumn() : null,
    'destinations' => $canViewDestinations ? (int) db()->query("SELECT COUNT(*) FROM fleet_destinations WHERE is_active = 1")->fetchColumn() : null,
];

$nav = ['dashboard' => 'داشبورد'];
if ($canCreateRequest) $nav['new-request'] = 'ثبت درخواست';
if (user_can_any($user, ['fleet.request.view_own', 'fleet.request.view_all', 'fleet.dispatch.view'])) $nav['requests'] = 'درخواست‌ها';
if ($canDispatch) $nav['dispatch'] = 'صف تخصیص';
if (user_can_any($user, ['fleet.driver.view', 'fleet.driver.manage', 'fleet.driver.presence'])) $nav['drivers'] = 'رانندگان';
if (user_can_any($user, ['fleet.vehicle.view', 'fleet.vehicle.manage'])) $nav['vehicles'] = 'خودروها';
if (user_can($user, 'fleet.mission.view')) $nav['missions'] = 'مأموریت‌ها';
if ($currentDriverId > 0) $nav['my-missions'] = 'برنامه راننده';
if (user_can_any($user, ['fleet.destination.view', 'fleet.destination.manage'])) $nav['destinations'] = 'مقصدها';
if (user_can_any($user, ['fleet.executive_service.view', 'fleet.executive_service.manage'])) $nav['executive-services'] = 'سرویس مدیران';
if (user_can($user, 'fleet.settings.manage')) $nav['settings'] = 'تنظیمات اولویت';
if (user_can($user, 'fleet.report.view')) $nav['reports'] = 'گزارش‌ها';

render_header('مدیریت ناوگان', $user);
if (user_can_any($user, ['fleet.request.create', 'fleet.destination.view', 'fleet.destination.manage', 'fleet.dispatch.view', 'fleet.mission.view', 'fleet.executive_service.view', 'fleet.executive_service.manage'])) {
    echo '<div class="fleet-map-entry" style="margin:8px 0 14px"><a class="button secondary" href="fleet-map.php">نقشه آفلاین و مسیریابی</a></div>';
}
?>
<style>
.fleet-shell{max-width:1440px;margin:0 auto;padding:10px 0 34px;color:var(--ink,#172b27)}
.fleet-head{display:flex;align-items:flex-end;justify-content:space-between;gap:16px;flex-wrap:wrap;margin:8px 0 18px}
.fleet-head h1{font-size:clamp(23px,3vw,32px);margin:3px 0 6px}
.fleet-head p{margin:0;color:var(--muted);font-size:13px}
.fleet-eyebrow{color:var(--accent,#167c68);font-weight:800;font-size:12px;letter-spacing:.04em}
.fleet-nav{display:flex;gap:7px;flex-wrap:wrap;margin:16px 0 20px}
.fleet-nav a{border:1px solid var(--line);border-radius:11px;padding:8px 13px;color:var(--muted);font-size:13px;font-weight:700;text-decoration:none;background:var(--surface,#fff)}
.fleet-nav a.active,.fleet-nav a:hover{background:var(--navy,#174f43);border-color:var(--navy,#174f43);color:#fff}
.fleet-stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin:14px 0 20px}
.fleet-stat,.fleet-panel{background:var(--surface,#fff);border:1px solid var(--line);border-radius:16px;padding:16px;box-shadow:0 6px 22px rgba(20,40,35,.035)}
.fleet-stat small{display:block;color:var(--muted);font-size:12px}.fleet-stat strong{display:block;font-size:27px;margin-top:5px}
.fleet-panel{margin:14px 0}.fleet-panel h2{font-size:17px;margin:0 0 13px}
.fleet-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
.fleet-form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
.fleet-field{display:flex;flex-direction:column;gap:6px;min-width:0}
.fleet-field.full{grid-column:1/-1}
.fleet-field label{font-size:12px;font-weight:700;color:var(--muted)}
.fleet-field input,.fleet-field select,.fleet-field textarea{width:100%;min-width:0;border:1px solid var(--line);border-radius:10px;padding:10px 11px;background:var(--surface);color:var(--ink);font:inherit;font-size:13px}
.fleet-field textarea{min-height:84px;resize:vertical}
.fleet-actions{display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-top:14px}
.fleet-table-wrap{overflow:auto}
.fleet-table{width:100%;border-collapse:collapse;min-width:720px;font-size:13px}
.fleet-table th,.fleet-table td{padding:10px 9px;border-bottom:1px solid var(--line);text-align:right;vertical-align:middle}
.fleet-table th{color:var(--muted);font-size:11px;white-space:nowrap}
.fleet-pill{display:inline-flex;border-radius:999px;padding:4px 9px;font-size:11px;font-weight:800;background:rgba(22,124,104,.10);color:var(--accent,#167c68)}
.fleet-pill.warn{background:rgba(190,120,25,.12);color:#a36512}
.fleet-pill.bad{background:rgba(180,50,50,.10);color:#ad3434}
.fleet-muted{color:var(--muted);font-size:12px}
.fleet-empty{padding:22px;text-align:center;color:var(--muted);border:1px dashed var(--line);border-radius:12px}
.fleet-note{padding:11px 13px;border-radius:10px;background:var(--panel,#f3f6f4);color:var(--muted);font-size:12px;line-height:1.9}
.fleet-inline-form{display:flex;gap:6px;align-items:center;flex-wrap:wrap}
.fleet-inline-form input{max-width:190px}
@media(max-width:850px){.fleet-stats{grid-template-columns:repeat(2,minmax(0,1fr))}.fleet-grid{grid-template-columns:1fr}}
@media(max-width:600px){.fleet-form-grid{grid-template-columns:1fr}.fleet-field.full{grid-column:auto}.fleet-stat strong{font-size:22px}.fleet-panel{padding:12px}}
</style>
<main class="fleet-shell">
  <header class="fleet-head">
    <div><div class="fleet-eyebrow">سامانه عملیاتی حمل‌ونقل سازمان</div><h1>مدیریت ناوگان</h1><p>درخواست، منابع، تخصیص تأییدشده و سوابق مأموریت در یک محیط یکپارچه</p></div>
    <?php if ($canCreateRequest): ?><a class="button" href="<?= e(fleet_page_url('new-request')) ?>">＋ ثبت درخواست خودرو</a><?php endif; ?>
  </header>
  <nav class="fleet-nav" aria-label="بخش‌های مدیریت ناوگان">
    <?php foreach ($nav as $key => $label): ?><a class="<?= $activePage === $key ? 'active' : '' ?>" href="<?= e(fleet_page_url($key)) ?>"><?= e($label) ?></a><?php endforeach; ?>
  </nav>

<?php if ($activePage === 'dashboard'): ?>
  <section class="fleet-stats">
    <?php if ($counts['requests'] !== null): ?><div class="fleet-stat"><small><?= $canViewAllRequests ? 'درخواست‌های در انتظار تخصیص' : 'درخواست‌های باز من' ?></small><strong><?= $counts['requests'] ?></strong></div><?php endif; ?>
    <?php if ($canViewDrivers): ?><div class="fleet-stat"><small>رانندگان فعال</small><strong><?= $counts['drivers'] ?></strong></div><?php endif; ?>
    <?php if ($canViewVehicles): ?><div class="fleet-stat"><small>خودروهای آماده</small><strong><?= $counts['vehicles'] ?></strong></div><?php endif; ?>
    <?php if (user_can($user, 'fleet.mission.view')): ?><div class="fleet-stat"><small>مأموریت‌های فعال</small><strong><?= $counts['missions'] ?></strong></div><?php endif; ?>
  </section>
  <section class="fleet-grid">
    <?php if (user_can_any($user, ['fleet.request.view_own', 'fleet.request.view_all', 'fleet.dispatch.view'])): ?><div class="fleet-panel"><h2>درخواست‌های اخیر</h2><?php if (!$requests): ?><div class="fleet-empty">هنوز درخواستی ثبت نشده است.</div><?php else: ?><div class="fleet-table-wrap"><table class="fleet-table"><thead><tr><th>شماره</th><th>درخواست‌کننده</th><th>زمان</th><th>وضعیت</th></tr></thead><tbody><?php foreach (array_slice($requests,0,8) as $r): ?><tr><td><?= e($r['request_no']) ?></td><td><?= e($r['requester_name_snapshot']) ?></td><td><?= e($r['required_at']) ?></td><td><?= e($r['status']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div><?php endif; ?>
    <div class="fleet-panel"><h2>وضعیت منابع</h2><?php if ($canViewDrivers): ?><p>رانندگان ثبت‌شده: <strong><?= count($drivers) ?></strong></p><?php endif; ?><?php if ($canViewVehicles): ?><p>خودروهای فعال: <strong><?= count($vehicles) ?></strong></p><?php endif; ?><?php if ($canViewDestinations): ?><p>مقصدهای فعال: <strong><?= count($destinations) ?></strong></p><?php endif; ?><div class="fleet-note">رزروهای آینده مستقل از حضور امروز هستند. هنگام تخصیص برای امروز، حضور راننده نیز کنترل می‌شود.</div></div>
  </section>
<?php elseif ($activePage === 'new-request'): ?>
  <section class="fleet-panel"><h2>ثبت درخواست خودرو</h2>
    <form method="post" class="fleet-form-grid"><?= csrf_field() ?><input type="hidden" name="action" value="create_request"><input type="hidden" name="return_page" value="requests">
      <div class="fleet-field"><label>زمان موردنیاز</label><input type="datetime-local" name="required_at" required value="<?= e(date('Y-m-d\\TH:i', time()+7200)) ?>"></div>
      <div class="fleet-field"><label>فوریت</label><select name="urgency"><option value="normal">عادی</option><?php if (user_can($user, 'fleet.request.urgency_override')): ?><option value="urgent">فوری</option><option value="critical">بحرانی</option><?php endif; ?></select><?php if (!user_can($user, 'fleet.request.urgency_override')): ?><small class="fleet-muted">فوریت بالاتر توسط مسئول مجاز ناوگان تعیین می‌شود.</small><?php endif; ?></div>
      <div class="fleet-field"><label>مبدأ</label><input name="origin" required maxlength="500" placeholder="نشانی یا محل حرکت"></div>
      <div class="fleet-field"><label>مبدأ ثبت‌شده (الزامی)</label><select name="origin_geo_ref" required><option value="">انتخاب نشده</option><?php foreach ($destinations as $d): ?><option value="<?= e($d['geo_ref']) ?>"><?= e($d['title']) ?></option><?php endforeach; ?></select></div>
      <div class="fleet-field"><label>مقصد</label><input name="destination" required maxlength="500" placeholder="نشانی مقصد"></div>
      <div class="fleet-field"><label>مقصد ثبت‌شده (برای تخصیص الزامی)</label><select name="destination_geo_ref" required><option value="">انتخاب مقصد ثبت‌شده</option><?php foreach ($destinations as $d): ?><option value="<?= e($d['geo_ref']) ?>"><?= e($d['title']) ?><?= (int)$d['is_restricted']===1 ? ' — محدود' : '' ?></option><?php endforeach; ?></select></div>
      <div class="fleet-field full"><label>توقف‌های میانی مسیر رفت (اختیاری؛ به ترتیب)</label><div class="fleet-form-grid"><?php for ($wi=1;$wi<=3;$wi++): ?><div class="fleet-field"><label>توقف رفت <?= $wi ?></label><select name="outbound_waypoints[]"><option value="">بدون توقف</option><?php foreach ($destinations as $d): ?><option value="<?= e($d['geo_ref']) ?>"><?= e($d['title']) ?></option><?php endforeach; ?></select></div><?php endfor; ?></div></div>
      <div class="fleet-field"><label>نیاز به بازگشت</label><select name="return_required" id="fleet-return"><option value="0">خیر</option><option value="1">بله</option></select></div>
      <div class="fleet-field"><label>زمان بازگشت (در صورت نیاز)</label><input type="datetime-local" name="return_at"></div>
      <div class="fleet-field full"><label>توقف‌های میانی مسیر بازگشت (اختیاری؛ به ترتیب از مقصد به مبدأ)</label><div class="fleet-form-grid"><?php for ($wi=1;$wi<=3;$wi++): ?><div class="fleet-field"><label>توقف بازگشت <?= $wi ?></label><select name="return_waypoints[]"><option value="">بدون توقف</option><?php foreach ($destinations as $d): ?><option value="<?= e($d['geo_ref']) ?>"><?= e($d['title']) ?></option><?php endforeach; ?></select></div><?php endfor; ?></div></div>
      <div class="fleet-field full"><label>علت و شرح مأموریت</label><input name="purpose" required maxlength="500" placeholder="هدف استفاده از خودرو"></div>
      <div class="fleet-field full"><label>نام مسافران (هر نفر در یک خط؛ حداکثر ۳۰ نفر)</label><textarea name="passengers" placeholder="در صورت خالی بودن، درخواست‌کننده به‌عنوان مسافر ثبت می‌شود."></textarea></div>
      <div class="fleet-field full"><div class="fleet-note">اولویت درخواست هنگام ثبت ذخیره می‌شود و بر اساس قاعده سازمانی، فوریت و زمان درخواست مرتب خواهد شد. برای جلوگیری از دور زدن مقصدهای محدود، مقصد باید از فهرست مقصدهای ثبت‌شده انتخاب شود. مبدأ و مقصد باید هر دو از نقاط مکانی ثبت‌شده انتخاب شوند؛ برای رفت‌وبرگشت، مسیر برگشت نیز از همین دو نقطه ساخته می‌شود.</div></div>
      <div class="fleet-actions fleet-field full"><button class="button" type="submit">ثبت درخواست</button><a class="button secondary" href="<?= e(fleet_page_url('requests')) ?>">انصراف</a></div>
    </form>
  </section>
<?php elseif ($activePage === 'requests' || $activePage === 'dispatch'): ?>
  <section class="fleet-panel"><h2><?= $activePage === 'dispatch' ? 'صف درخواست‌ها برای تخصیص' : 'درخواست‌های خودرو' ?></h2>
    <?php if (!$requests): ?><div class="fleet-empty">درخواستی برای نمایش وجود ندارد.</div><?php else: ?><div class="fleet-table-wrap"><table class="fleet-table"><thead><tr><th>شماره</th><th>درخواست‌کننده</th><th>واحد</th><th>مسافر</th><th>فوریت</th><th>زمان موردنیاز</th><th>وضعیت</th><th>عملیات</th></tr></thead><tbody>
    <?php foreach ($requests as $r): ?><tr><td><strong><?= e($r['request_no']) ?></strong></td><td><?= e($r['requester_name_snapshot']) ?></td><td><?= e($r['org_unit_name_snapshot'] ?? '—') ?></td><td><?= (int)$r['passenger_total'] ?></td><td><?= e($r['urgency']) ?></td><td><?= e($r['required_at']) ?></td><td><span class="fleet-pill <?= $r['status']==='cancelled'?'bad':'' ?>"><?= e($r['status']) ?></span></td><td>
      <?php if ($activePage === 'dispatch' && $canAssign && in_array($r['status'],['submitted','approved'],true)): ?><form method="post" class="fleet-inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="suggest_assignment"><input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>"><button class="button small" type="submit">پیشنهاد تخصیص</button></form>
      <?php elseif ((int)$r['requester_user_id']===(int)$user['id'] && user_can($user,'fleet.request.cancel_own') && in_array($r['status'],['submitted','approved'],true)): ?><form method="post" class="fleet-inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="cancel_request"><input type="hidden" name="return_page" value="requests"><input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>"><input name="reason" required placeholder="علت لغو"><button class="button danger small" type="submit">لغو</button></form><?php else: ?>—<?php endif; ?>
    </td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
  </section>
  <?php if ($activePage === 'dispatch' && $canAssign): ?>
    <section class="fleet-panel"><h2>پیشنهاد مأموریت مشترک</h2><p class="fleet-muted">فقط درخواست‌هایی قابل تجمیع‌اند که زمان، مبدأ، مقصد و برنامه بازگشت یکسان داشته باشند. ظرفیت مجموع مسافران و تمام محدودیت‌های راننده/خودرو دوباره بررسی می‌شود.</p>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="suggest_group"><input type="hidden" name="return_page" value="dispatch">
        <div class="fleet-table-wrap"><table class="fleet-table"><thead><tr><th>انتخاب</th><th>شماره درخواست</th><th>زمان</th><th>مبدأ/مقصد</th><th>مسافر</th><th>فوریت</th></tr></thead><tbody>
        <?php $groupableRequests = array_values(array_filter($requests, static fn(array $item): bool => in_array($item['status'], ['submitted','approved'], true))); ?>
        <?php foreach ($groupableRequests as $gr): ?><tr><td><input type="checkbox" name="request_ids[]" value="<?= (int)$gr['id'] ?>"></td><td><?= e($gr['request_no']) ?></td><td><?= e($gr['required_at']) ?></td><td><?= e(($gr['origin_snapshot'] ?? '—').' ← '.($gr['destination_snapshot'] ?? '—')) ?></td><td><?= (int)$gr['passenger_total'] ?></td><td><?= e($gr['urgency']) ?></td></tr><?php endforeach; ?>
        </tbody></table></div>
        <div class="fleet-actions"><button class="button" type="submit" <?= count($groupableRequests)<2?'disabled':'' ?>>تحلیل و پیشنهاد مأموریت مشترک</button><span class="fleet-muted">حداقل ۲ و حداکثر ۱۰ درخواست</span></div>
      </form>
    </section>
  <?php endif; ?>
<?php elseif ($activePage === 'drivers'): ?>
  <?php if ($canManageDrivers): ?><section class="fleet-panel"><h2>ثبت راننده از کاربران سامانه</h2><form method="post" class="fleet-form-grid"><?= csrf_field() ?><input type="hidden" name="action" value="save_driver"><input type="hidden" name="return_page" value="drivers">
    <div class="fleet-field"><label>کاربر</label><select name="user_id" required><option value="">انتخاب کاربر فعال</option><?php foreach ($activeUsers as $u): ?><option value="<?= (int)$u['id'] ?>"><?= e($u['full_name'] . ' — ' . $u['username']) ?></option><?php endforeach; ?></select></div>
    <div class="fleet-field"><label>خودروی ثابت</label><select name="vehicle_id" required><option value="">انتخاب خودرو</option><?php foreach ($vehicles as $v): if ((int)$v['is_active']===1 && $v['status']==='active'): ?><option value="<?= (int)$v['id'] ?>"><?= e($v['vehicle_code'].' — '.$v['plate_number']) ?></option><?php endif; endforeach; ?></select></div>
    <div class="fleet-actions fleet-field full"><button class="button" type="submit">ثبت راننده</button></div>
  </form></section><?php endif; ?>
  <section class="fleet-panel"><h2>فهرست رانندگان و حضور امروز</h2><?php if (!$drivers): ?><div class="fleet-empty">راننده‌ای ثبت نشده است.</div><?php else: ?><div class="fleet-table-wrap"><table class="fleet-table"><thead><tr><th>راننده</th><th>کد کاربری</th><th>خودروی ثابت</th><th>ظرفیت</th><th>حضور امروز</th><th>عملیات</th><?php if ($canManageDrivers): ?><th>تغییر خودروی ثابت</th><?php endif; ?></tr></thead><tbody><?php foreach ($drivers as $d): ?><tr><td><?= e($d['full_name']) ?></td><td><?= e($d['username']) ?></td><td><?= e(($d['vehicle_code']??'').' — '.($d['plate_number']??'')) ?></td><td><?= (int)($d['operational_capacity']??0) ?></td><td><span class="fleet-pill <?= $d['presence_status']==='present'?'':'warn' ?>"><?= $d['presence_status']==='present'?'حاضر':($d['presence_status']==='absent'?'غایب':'ثبت نشده') ?></span></td><td><?php if ($canPresence): ?><form method="post" class="fleet-inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="set_presence"><input type="hidden" name="return_page" value="drivers"><input type="hidden" name="driver_id" value="<?= (int)$d['id'] ?>"><select name="status"><option value="present">حاضر</option><option value="absent">غایب</option></select><input name="note" placeholder="توضیح (اختیاری)"><button class="button small" type="submit">ثبت</button></form><?php else: ?>—<?php endif; ?></td><?php if ($canManageDrivers): ?><td><form method="post" class="fleet-inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="change_driver_vehicle"><input type="hidden" name="return_page" value="drivers"><input type="hidden" name="driver_id" value="<?= (int)$d['id'] ?>"><select name="vehicle_id" required><option value="">خودروی جدید</option><?php foreach ($vehicles as $v): if ((int)$v['is_active']===1 && $v['status']==='active' && (int)$v['id']!==(int)$d['default_vehicle_id']): $owner=null; foreach ($drivers as $ownerDriver) if ((int)$ownerDriver['default_vehicle_id']===(int)$v['id']) $owner=(int)$ownerDriver['id']; if ($owner===null): ?><option value="<?= (int)$v['id'] ?>"><?= e($v['vehicle_code'].' — '.$v['plate_number']) ?></option><?php endif; endif; endforeach; ?></select><input name="reason" required maxlength="500" placeholder="علت تغییر"><button class="button small" type="submit">تغییر</button></form></td><?php endif; ?></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
  <?php if ($canManageDrivers): ?><section class="fleet-panel"><h2>تاریخچه خودروی ثابت رانندگان</h2><?php if (!$driverVehicleHistory): ?><div class="fleet-empty">سابقه‌ای ثبت نشده است.</div><?php else: ?><div class="fleet-table-wrap"><table class="fleet-table"><thead><tr><th>راننده</th><th>خودرو</th><th>شروع</th><th>پایان</th><th>علت</th><th>تأییدکننده</th></tr></thead><tbody><?php foreach ($driverVehicleHistory as $vh): ?><tr><td><?= e($vh['driver_name']) ?></td><td><?= e($vh['vehicle_code'].' — '.$vh['plate_number']) ?></td><td><?= e($vh['starts_at']) ?></td><td><?= e($vh['ends_at']??'—') ?></td><td><?= e($vh['change_reason']??'—') ?></td><td><?= e($vh['approved_by_name']??'—') ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section><?php endif; ?>
<?php elseif ($activePage === 'vehicles'): ?>
  <?php if ($canManageVehicles): ?><section class="fleet-panel"><h2>ثبت خودرو</h2><form method="post" class="fleet-form-grid"><?= csrf_field() ?><input type="hidden" name="action" value="save_vehicle"><input type="hidden" name="return_page" value="vehicles">
    <div class="fleet-field"><label>کد خودرو</label><input name="vehicle_code" required maxlength="40"></div><div class="fleet-field"><label>پلاک</label><input name="plate_number" required maxlength="40"></div>
    <div class="fleet-field"><label>نوع خودرو</label><input name="vehicle_type" required maxlength="40" placeholder="سواری، ون، مینی‌بوس..."></div><div class="fleet-field"><label>ظرفیت صندلی</label><input type="number" name="seat_capacity" min="1" max="60" required value="4"></div>
    <div class="fleet-field"><label>ظرفیت عملیاتی</label><input type="number" name="operational_capacity" min="1" max="60" required value="4"></div><div class="fleet-field"><label>سازنده</label><input name="make" maxlength="100"></div>
    <div class="fleet-field"><label>مدل</label><input name="model" maxlength="100"></div><div class="fleet-field"><label>سال ساخت</label><input type="number" name="model_year" min="1900" max="2200"></div>
    <div class="fleet-field full"><label>یادداشت</label><input name="notes" maxlength="1000"></div><div class="fleet-actions fleet-field full"><button class="button" type="submit">ثبت خودرو</button></div>
  </form></section><?php endif; ?>
  <section class="fleet-panel"><h2>فهرست خودروها</h2><div class="fleet-table-wrap"><table class="fleet-table"><thead><tr><th>کد</th><th>پلاک</th><th>نوع</th><th>سازنده/مدل</th><th>ظرفیت صندلی</th><th>ظرفیت عملیاتی</th><th>وضعیت</th><?php if ($canManageVehicles): ?><th>تغییر وضعیت</th><?php endif; ?></tr></thead><tbody><?php foreach ($vehicles as $v): ?><tr><td><?= e($v['vehicle_code']) ?></td><td><?= e($v['plate_number']) ?></td><td><?= e($v['vehicle_type']) ?></td><td><?= e(trim(($v['make']??'').' '.($v['model']??''))) ?></td><td><?= (int)$v['seat_capacity'] ?></td><td><?= (int)$v['operational_capacity'] ?></td><td><?= e($v['status']) ?></td><?php if ($canManageVehicles): ?><td><form method="post" class="fleet-inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="set_vehicle_status"><input type="hidden" name="return_page" value="vehicles"><input type="hidden" name="vehicle_id" value="<?= (int)$v['id'] ?>"><select name="status"><option value="active" <?= $v['status']==='active'?'selected':'' ?>>فعال</option><option value="maintenance" <?= $v['status']==='maintenance'?'selected':'' ?>>تعمیرات</option><option value="inactive" <?= $v['status']==='inactive'?'selected':'' ?>>غیرفعال</option></select><input name="reason" required maxlength="500" placeholder="علت تغییر"><button class="button small" type="submit">ثبت</button></form></td><?php endif; ?></tr><?php endforeach; ?></tbody></table></div></section>
  <?php if ($canManageVehicles): ?><section class="fleet-panel"><h2>تاریخچه وضعیت خودروها</h2><?php if (!$vehicleStatusHistory): ?><div class="fleet-empty">سابقه‌ای ثبت نشده است.</div><?php else: ?><div class="fleet-table-wrap"><table class="fleet-table"><thead><tr><th>خودرو</th><th>وضعیت</th><th>شروع</th><th>پایان</th><th>علت/یادداشت</th><th>ثبت‌کننده</th></tr></thead><tbody><?php foreach ($vehicleStatusHistory as $vh): ?><tr><td><?= e($vh['vehicle_code']) ?></td><td><?= e($vh['status']) ?></td><td><?= e($vh['started_at']) ?></td><td><?= e($vh['ended_at']??'—') ?></td><td><?= e($vh['note']??'—') ?></td><td><?= e($vh['changed_by_name']??'—') ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section><?php endif; ?>
<?php elseif ($activePage === 'candidates'): ?>
  <section class="fleet-panel"><h2>پیشنهادهای تخصیص</h2><?php if (!$candidates): ?><div class="fleet-empty">پیشنهادی پیدا نشد یا همه گزینه‌ها بررسی شده‌اند.</div><?php else: ?><div class="fleet-note">درخواست‌های این مأموریت: <?= e($candidates[0]['request_no']) ?> — مجموع مسافران: <?= (int)$candidates[0]['passenger_count'] ?>. رتبه‌بندی فعلی براساس تناسب ظرفیت و امکان‌پذیری رزرو/حضور/مجوز مقصد است. امتیاز مسیر تا اتصال سرویس مسیریابی آفلاین محاسبه نمی‌شود.</div><div class="fleet-table-wrap"><table class="fleet-table"><thead><tr><th>راننده</th><th>خودرو</th><th>ظرفیت</th><th>امتیاز</th><th>وضعیت</th><th>دلیل عدم احراز</th><th>تأیید</th></tr></thead><tbody><?php foreach ($candidates as $c): $reject=json_decode((string)($c['rejection_codes_json']??'[]'),true)?:[]; ?><tr><td><?= e($c['full_name']) ?></td><td><?= e($c['vehicle_code'].' — '.$c['plate_number']) ?></td><td><?= (int)$c['operational_capacity'] ?></td><td><?= e((string)$c['score']) ?></td><td><span class="fleet-pill <?= (int)$c['eligible']===1?'':'bad' ?>"><?= (int)$c['eligible']===1?'واجد شرایط':'غیرمجاز' ?></span></td><td><?= e(implode('، ',$reject)) ?></td><td><?php if ($canApprove && (int)$c['eligible']===1 && $c['decision_status']==='pending'): ?><form method="post" class="fleet-inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="approve_candidate"><input type="hidden" name="return_page" value="missions"><input type="hidden" name="candidate_id" value="<?= (int)$c['id'] ?>"><input name="reason" required placeholder="دلیل تأیید"><button class="button small" type="submit">تأیید تخصیص</button></form><?php else: ?><?= e($c['decision_status']) ?><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<?php elseif ($activePage === 'missions'): ?>
  <section class="fleet-panel"><h2>مأموریت‌های تخصیص‌یافته</h2><?php if (!$missions): ?><div class="fleet-empty">هنوز مأموریت تأییدشده‌ای وجود ندارد.</div><?php else: ?><div class="fleet-table-wrap"><table class="fleet-table"><thead><tr><th>شماره مأموریت</th><th>درخواست</th><th>شرح</th><th>راننده</th><th>خودرو</th><th>شروع برنامه‌ای</th><th>پایان برنامه‌ای</th><th>وضعیت</th></tr></thead><tbody><?php foreach ($missions as $m): ?><tr><td><?= e($m['mission_no']) ?></td><td><?= e($m['request_no']) ?></td><td><?= e($m['purpose']) ?></td><td><?= e($m['driver_name']??'—') ?></td><td><?= e($m['plate_number']??'—') ?></td><td><?= e($m['planned_start']) ?></td><td><?= e($m['planned_end']) ?></td><td><?= e($m['status']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>



  <?php if ($canReassign): ?>
    <section class="fleet-panel"><h2>هشدار عدم حضور راننده در تخصیص‌های امروز</h2>
      <?php if (!$absentAssignments): ?><div class="fleet-empty">برای تخصیص‌های امروز راننده غایب یا فاقد ثبت حضور پیدا نشد.</div><?php else: ?>
        <?php foreach ($absentAssignments as $absent): $options=$replacementCandidates[(int)$absent['assignment_id']]??[]; ?>
          <article class="fleet-panel" style="border-style:dashed"><strong><?= e($absent['mission_no']) ?></strong><p>راننده فعلی: <?= e($absent['driver_name']) ?> · شروع: <?= e($absent['starts_at']) ?></p><p class="fleet-warning"><?= $absent['presence_status']==='absent'?'راننده غایب ثبت شده است.':'برای راننده حضور امروز ثبت نشده است.' ?></p>
            <?php if ($options): ?><form method="post" class="fleet-form-grid"><?= csrf_field() ?><input type="hidden" name="action" value="reassign_assignment"><input type="hidden" name="return_page" value="missions"><input type="hidden" name="assignment_id" value="<?= (int)$absent['assignment_id'] ?>"><div class="fleet-field"><label>راننده و خودروی جایگزین مجاز</label><select name="driver_id" required><option value="">انتخاب جایگزین</option><?php foreach ($options as $option): ?><option value="<?= (int)$option['driver_id'] ?>"><?= e($option['full_name'].' — '.$option['vehicle_code'].' / '.$option['plate_number']) ?></option><?php endforeach; ?></select></div><div class="fleet-field"><label>علت جایگزینی</label><input name="reason" required maxlength="500" placeholder="علت عدم حضور و تغییر تخصیص"></div><div class="fleet-actions fleet-field"><button class="button" type="submit">تأیید جایگزینی راننده و خودرو</button></div></form><?php else: ?><div class="fleet-warning">جایگزین واجد شرایط پیدا نشد؛ ظرفیت، حضور، رزروها و مجوز مقصدها مانع پیشنهاد شده‌اند.</div><?php endif; ?>
          </article>
        <?php endforeach; ?>
      <?php endif; ?>
    </section>
    <section class="fleet-panel"><h2>تحویل‌های در انتظار تأیید رانندگان</h2>
      <?php if (!$pendingTransfers): ?><div class="fleet-empty">تحویل معلقی ثبت نشده است.</div><?php else: ?><div class="fleet-table-wrap"><table class="fleet-table"><thead><tr><th>مأموریت</th><th>مسافر</th><th>راننده فعلی</th><th>راننده جایگزین</th><th>زمان برنامه‌ای</th><th>تأییدها</th></tr></thead><tbody><?php foreach ($pendingTransfers as $pt): ?><tr><td><?= e($pt['mission_no']) ?></td><td><?= e($pt['full_name_snapshot']) ?></td><td><?= e($pt['from_driver_name']) ?></td><td><?= e($pt['to_driver_name']) ?></td><td><?= e($pt['transferred_at']) ?></td><td><?= !empty($pt['from_driver_confirmed_at'])?'تحویل تأیید شد':'انتظار راننده فعلی' ?> / <?= !empty($pt['to_driver_confirmed_at'])?'دریافت تأیید شد':'انتظار راننده جایگزین' ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
    </section>
    <section class="fleet-panel"><h2>برنامه‌ریزی تحویل مسافر به راننده جایگزین</h2>
      <p class="fleet-muted">فقط مسافرانی نمایش داده می‌شوند که در مأموریت جاری سوار هستند. محل تحویل باید با توقف پیاده‌شدن برنامه‌ریزی‌شده مسافر منطبق باشد؛ پس از ثبت مرحله جدید، هر دو راننده باید تحویل/دریافت را تأیید کنند.</p>
      <?php if (!$transferGroups): ?><div class="fleet-empty">در حال حاضر مسافر سوارشده‌ای برای تحویل بین رانندگان وجود ندارد.</div><?php else: ?>
        <?php foreach ($transferGroups as $fromAssignmentId => $groupRows): $firstTransfer=$groupRows[0]; ?>
          <article class="fleet-panel" style="border-style:dashed"><div class="fleet-head"><div><strong><?= e($firstTransfer['mission_no']) ?></strong><p>راننده فعلی: <?= e($firstTransfer['from_driver_name']) ?></p><p class="fleet-muted">محل تحویل: <?= e($firstTransfer['handover_note']??'توقف پایانی مرحله') ?></p></div></div>
            <form method="post" class="fleet-form-grid"><?= csrf_field() ?><input type="hidden" name="action" value="create_transfer_leg"><input type="hidden" name="return_page" value="missions"><input type="hidden" name="mission_id" value="<?= (int)$firstTransfer['mission_id'] ?>"><input type="hidden" name="handover_stop_id" value="<?= (int)$firstTransfer['handover_stop_id'] ?>"><input type="hidden" name="handover_geo_ref" value="<?= e($firstTransfer['handover_geo_ref']) ?>">
              <div class="fleet-field full"><label>مسافران قابل انتقال</label><?php foreach ($groupRows as $tr): ?><label class="fleet-check"><input type="checkbox" name="from_itinerary_ids[]" value="<?= (int)$tr['itinerary_id'] ?>"> <?= e($tr['full_name_snapshot'].' — '.$tr['request_no']) ?></label><?php endforeach; ?></div>
              <div class="fleet-field"><label>راننده جایگزین</label><select name="driver_id" required><option value="">انتخاب راننده</option><?php foreach ($drivers as $d): if ((int)$d['id']!==(int)$firstTransfer['from_driver_id'] && (int)$d['is_active']===1 && (int)($d['vehicle_active']??0)===1 && ($d['vehicle_status']??'')==='active'): ?><option value="<?= (int)$d['id'] ?>"><?= e($d['full_name'].' — '.($d['vehicle_code']??'')) ?></option><?php endif; endforeach; ?></select></div>
              <div class="fleet-field"><label>خودروی ثابت راننده</label><select name="vehicle_id" required><option value="">انتخاب خودرو</option><?php foreach ($vehicles as $v): if ((int)$v['is_active']===1 && $v['status']==='active'): ?><option value="<?= (int)$v['id'] ?>"><?= e($v['vehicle_code'].' — '.$v['plate_number']) ?></option><?php endif; endforeach; ?></select></div>
              <div class="fleet-field"><label>مقصد نهایی ادامه سفر</label><select name="destination_geo_ref" required><option value="">انتخاب مقصد نهایی</option><?php foreach ($destinations as $d): if ((string)$d['geo_ref']===(string)$firstTransfer['final_destination_geo_ref']): ?><option value="<?= e($d['geo_ref']) ?>" selected><?= e($d['title']) ?></option><?php endif; endforeach; ?></select></div>
              <div class="fleet-field"><label>زمان تحویل/شروع مرحله</label><input type="datetime-local" name="transfer_at" required value="<?= e(date('Y-m-d\TH:i',time()+1800)) ?>"></div>
              <div class="fleet-field"><label>پایان برنامه‌ای</label><input type="datetime-local" name="planned_end" required value="<?= e(date('Y-m-d\TH:i',time()+7200)) ?>"></div>
              <div class="fleet-field full"><label>علت تعویض راننده</label><input name="reason" required maxlength="500" placeholder="شرح علت و ضرورت تغییر راننده"></div>
              <div class="fleet-field full"><label>وضعیت مسافر هنگام تحویل</label><input name="passenger_condition" maxlength="500" placeholder="اختیاری"></div>
              <div class="fleet-actions fleet-field full"><button class="button" type="submit">ایجاد مرحله جدید و درخواست تأیید دو راننده</button></div>
            </form>
          </article>
        <?php endforeach; ?>
      <?php endif; ?>
    </section>
  <?php endif; ?>
<?php elseif ($activePage === 'reports'): ?>
  <section class="fleet-panel"><h2>گزارش عملکرد ناوگان</h2>
    <form method="get" class="fleet-form-grid"><input type="hidden" name="page" value="reports"><div class="fleet-field"><label>از تاریخ</label><input type="date" name="date_from" value="<?= e($reportStart) ?>" required></div><div class="fleet-field"><label>تا تاریخ</label><input type="date" name="date_to" value="<?= e($reportEnd) ?>" required></div><div class="fleet-actions fleet-field"><button class="button" type="submit">اعمال بازه</button></div></form>
  </section>
  <section class="fleet-stats">
    <div class="fleet-stat"><small>درخواست‌های ثبت‌شده</small><strong><?= (int)$reportSummary['requests'] ?></strong></div>
    <div class="fleet-stat"><small>مأموریت‌های ایجادشده</small><strong><?= (int)$reportSummary['missions'] ?></strong></div>
    <div class="fleet-stat"><small>مراحل تخصیص تکمیل‌شده</small><strong><?= (int)$reportSummary['completed_assignments'] ?></strong></div>
    <div class="fleet-stat"><small>مجموع ساعات ثبت‌شده رانندگان</small><strong><?= number_format($reportSummary['driver_minutes']/60,1) ?></strong></div>
  </section>
  <section class="fleet-grid">
    <div class="fleet-panel"><h3>وضعیت درخواست‌ها</h3><?php if (!$reportRequestStatuses): ?><div class="fleet-empty">داده‌ای در این بازه وجود ندارد.</div><?php else: ?><div class="fleet-table-wrap"><table class="fleet-table"><thead><tr><th>وضعیت</th><th>تعداد</th></tr></thead><tbody><?php foreach ($reportRequestStatuses as $row): ?><tr><td><?= e($row['status']) ?></td><td><?= (int)$row['total'] ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div>
    <div class="fleet-panel"><h3>وضعیت مأموریت‌ها</h3><?php if (!$reportMissionStatuses): ?><div class="fleet-empty">داده‌ای در این بازه وجود ندارد.</div><?php else: ?><div class="fleet-table-wrap"><table class="fleet-table"><thead><tr><th>وضعیت</th><th>تعداد</th></tr></thead><tbody><?php foreach ($reportMissionStatuses as $row): ?><tr><td><?= e($row['status']) ?></td><td><?= (int)$row['total'] ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div>
  </section>
  <section class="fleet-panel"><h3>ساعات و تعداد کارهای تکمیل‌شده رانندگان</h3><?php if (!$reportDriverHours): ?><div class="fleet-empty">در این بازه کار تکمیل‌شده‌ای ثبت نشده است.</div><?php else: ?><div class="fleet-table-wrap"><table class="fleet-table"><thead><tr><th>راننده</th><th>تعداد مأموریت/سرویس</th><th>دقایق</th><th>ساعت</th></tr></thead><tbody><?php foreach ($reportDriverHours as $row): ?><tr><td><?= e($row['full_name']) ?></td><td><?= (int)$row['completed_tasks'] ?></td><td><?= (int)$row['total_minutes'] ?></td><td><?= number_format(((int)$row['total_minutes'])/60,1) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
  <section class="fleet-panel"><h3>استفاده از خودروها</h3><?php if (!$reportVehicleHours): ?><div class="fleet-empty">در این بازه کار تکمیل‌شده‌ای برای خودروها ثبت نشده است.</div><?php else: ?><div class="fleet-table-wrap"><table class="fleet-table"><thead><tr><th>کد خودرو</th><th>پلاک</th><th>تعداد کار تکمیل‌شده</th><th>ساعت استفاده</th></tr></thead><tbody><?php foreach ($reportVehicleHours as $row): ?><tr><td><?= e($row['vehicle_code']) ?></td><td><?= e($row['plate_number']) ?></td><td><?= (int)$row['completed_tasks'] ?></td><td><?= number_format(((int)$row['total_minutes'])/60,1) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<?php elseif ($activePage === 'settings'): ?>
  <?php
    $orgUnitMap = [];
    foreach ($orgUnits as $ou) $orgUnitMap[(int)$ou['id']] = $ou;
    $orgDepth = [];
    foreach ($orgUnits as $ou) {
        $depth = 0; $parent = (int)($ou['parent_id'] ?? 0); $seen = [(int)$ou['id'] => true];
        while ($parent > 0 && isset($orgUnitMap[$parent]) && $depth < 30 && !isset($seen[$parent])) {
            $seen[$parent] = true; $depth++; $parent = (int)($orgUnitMap[$parent]['parent_id'] ?? 0);
        }
        $orgDepth[(int)$ou['id']] = $depth;
    }
  ?>
  <section class="fleet-panel"><h2>قاعده اولویت درخواست‌ها</h2>
    <p class="fleet-muted">ترتیب قطعی: جایگاه سازمانی، سپس فوریت، سپس زمان ثبت. رتبه کوچک‌تر یعنی اولویت بالاتر. وزن سازمانی طوری محدود می‌شود که فوریت نتواند رتبه سازمانی را جابه‌جا کند.</p>
    <?php if ($activePriorityRule): ?><div class="fleet-note">قاعده فعال: نسخه <?= (int)$activePriorityRule['rule_version'] ?> — <?= e($activePriorityRule['title']) ?> — وزن سازمانی <?= (int)$activePriorityRule['organization_weight'] ?> / وزن فوریت <?= (int)$activePriorityRule['urgency_weight'] ?></div><?php else: ?><div class="fleet-note">هنوز قاعده صریحی ثبت نشده است؛ تا ثبت قاعده، واحدهای سازمانی رتبه پیش‌فرض یکسان دارند.</div><?php endif; ?>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="save_priority_rule"><input type="hidden" name="return_page" value="settings">
      <div class="fleet-form-grid">
        <div class="fleet-field"><label>عنوان قاعده</label><input name="title" required maxlength="190" value="اولویت سازمانی ناوگان"></div>
        <div class="fleet-field"><label>وزن جایگاه سازمانی</label><input type="number" name="organization_weight" min="1" max="100000" value="<?= (int)($activePriorityRule['organization_weight']??1000) ?>" required></div>
        <div class="fleet-field"><label>وزن فوریت</label><input type="number" name="urgency_weight" min="1" max="10000" value="<?= (int)($activePriorityRule['urgency_weight']??100) ?>" required></div>
      </div>
      <div class="fleet-table-wrap"><table class="fleet-table"><thead><tr><th>واحد سازمانی</th><th>نوع</th><th>سطح چارت</th><th>رتبه اولویت</th></tr></thead><tbody>
      <?php foreach ($orgUnits as $ou): $oid=(int)$ou['id']; $defaultRank=($orgDepth[$oid]*100)+max(1,min(99,(int)$ou['sort_order']))+1; $rank=(int)($priorityConfig['org_unit_rank'][(string)$oid]??$defaultRank); ?>
        <tr><td><?= e($ou['name']) ?></td><td><?= e($ou['unit_type']??'—') ?></td><td><?= (int)$orgDepth[$oid] ?></td><td><input type="number" name="org_unit_rank[<?= $oid ?>]" min="1" max="9999" required value="<?= $rank ?>"></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
      <div class="fleet-actions"><button class="button" type="submit">فعال‌سازی نسخه جدید قاعده اولویت</button></div>
    </form>
  </section>

<?php elseif ($activePage === 'executive-services'): ?>
  <?php if ($canManageExecutive): ?>
    <section class="fleet-grid">
      <div class="fleet-panel"><h2>تعریف سرویس پایه مدیران</h2><form method="post" class="fleet-form-grid"><?= csrf_field() ?><input type="hidden" name="action" value="save_executive_service"><input type="hidden" name="return_page" value="executive-services">
        <div class="fleet-field"><label>کد سرویس</label><input name="service_code" required maxlength="32" placeholder="EXEC-MORNING"></div>
        <div class="fleet-field"><label>عنوان سرویس</label><input name="title" required maxlength="190" placeholder="سرویس صبحگاهی مدیران"></div>
        <div class="fleet-field"><label>نوع سرویس</label><select name="service_period"><option value="morning">صبحگاهی</option><option value="evening">بازگشت عصرگاهی</option></select></div>
        <div class="fleet-field"><label>ساعت هدف</label><input type="time" name="target_time" required value="07:00"></div>
        <div class="fleet-field"><label>دقیقه زودتر</label><input type="number" name="window_before_minutes" min="0" max="240" value="30"></div>
        <div class="fleet-field"><label>دقیقه دیرتر</label><input type="number" name="window_after_minutes" min="0" max="240" value="60"></div>
        <div class="fleet-actions fleet-field full"><button class="button" type="submit">ثبت سرویس</button></div>
      </form></div>
      <div class="fleet-panel"><h2>افزودن مدیر/عضو سرویس</h2><form method="post" class="fleet-form-grid"><?= csrf_field() ?><input type="hidden" name="action" value="add_executive_member"><input type="hidden" name="return_page" value="executive-services">
        <div class="fleet-field"><label>سرویس</label><select name="service_id" required><option value="">انتخاب سرویس</option><?php foreach ($executiveServices as $s): ?><option value="<?= (int)$s['id'] ?>"><?= e($s['title']) ?></option><?php endforeach; ?></select></div>
        <div class="fleet-field"><label>کاربر سامانه</label><select name="user_id" required><option value="">انتخاب مدیر</option><?php foreach ($activeUsers as $u): ?><option value="<?= (int)$u['id'] ?>"><?= e($u['full_name'].' — '.$u['username']) ?></option><?php endforeach; ?></select></div>
        <div class="fleet-field full"><label>شناسه مکانی منزل در PostGIS</label><input name="home_geo_ref" required maxlength="36" placeholder="UUID مکانی؛ نشانی منزل در MariaDB ذخیره نمی‌شود"></div>
        <div class="fleet-field"><label>شروع عضویت</label><input type="date" name="valid_from" required value="<?= e(date('Y-m-d')) ?>"></div>
        <div class="fleet-field"><label>پایان عضویت (اختیاری)</label><input type="date" name="valid_until"></div>
        <div class="fleet-field"><label>ترتیب منزل بین مدیران</label><input type="number" name="pickup_sequence" min="1" max="999" value="1"><small class="fleet-muted">صبح: از توقف ۱ شروع می‌شود و سازمان باید آخر مسیر باشد. عصر: توقف سازمانی به‌صورت توقف ۱ ثبت می‌شود و منزل مدیران از توقف ۲ به بعد قرار می‌گیرد.</small></div>
        <div class="fleet-actions fleet-field full"><button class="button" type="submit">افزودن عضو</button></div>
      </form></div>
      <div class="fleet-panel"><h2>تعریف توقف سازمانی</h2><p class="fleet-muted">توقف منزل هر عضو هنگام افزودن عضو به‌صورت خودکار ایجاد می‌شود؛ این فرم برای توقف سازمانی و سایر توقف‌های بدون عضو است.</p><form method="post" class="fleet-form-grid"><?= csrf_field() ?><input type="hidden" name="action" value="add_executive_stop"><input type="hidden" name="return_page" value="executive-services">
        <div class="fleet-field"><label>سرویس</label><select name="service_id" required><option value="">انتخاب سرویس</option><?php foreach ($executiveServices as $s): ?><option value="<?= (int)$s['id'] ?>"><?= e($s['title']) ?></option><?php endforeach; ?></select></div>
        <div class="fleet-field"><label>شماره ترتیب توقف سازمانی</label><input type="number" name="sequence_no" min="1" max="999" required value="1"></div>
        <div class="fleet-field"><label>نوع توقف</label><select name="stop_type"><option value="pickup">سوارکردن</option><option value="dropoff">پیاده‌کردن</option></select></div>
        <div class="fleet-field full"><label>نقطه مکانی سازمانی</label><select name="geo_ref" required><option value="">انتخاب نقطه مکانی</option><?php foreach ($destinations as $d): ?><option value="<?= e($d['geo_ref']) ?>"><?= e($d['title']) ?></option><?php endforeach; ?></select></div>
        <div class="fleet-actions fleet-field full"><button class="button" type="submit">ثبت توقف</button></div>
      </form></div>
      <div class="fleet-panel"><h2>برنامه‌ریزی اجرای روزانه</h2><form method="post" class="fleet-form-grid"><?= csrf_field() ?><input type="hidden" name="action" value="create_executive_run"><input type="hidden" name="return_page" value="executive-services">
        <div class="fleet-field"><label>سرویس</label><select name="service_id" required><option value="">انتخاب سرویس</option><?php foreach ($executiveServices as $s): ?><option value="<?= (int)$s['id'] ?>"><?= e($s['title'].' — '.($s['service_period']==='morning'?'صبح':'عصر')) ?></option><?php endforeach; ?></select></div>
        <div class="fleet-field"><label>تاریخ اجرا</label><input type="date" name="service_date" required value="<?= e(date('Y-m-d',strtotime('+1 day'))) ?>"></div>
        <div class="fleet-field"><label>شماره نوبت</label><input type="number" name="run_no" min="1" max="999" value="1" required></div>
        <div class="fleet-field"><label>راننده</label><select name="driver_id" required><option value="">انتخاب راننده</option><?php foreach ($drivers as $d): if ((int)$d['is_active']===1 && (int)($d['vehicle_active']??0)===1 && ($d['vehicle_status']??'')==='active'): ?><option value="<?= (int)$d['id'] ?>"><?= e($d['full_name'].' — '.($d['vehicle_code']??'')) ?></option><?php endif; endforeach; ?></select></div>
        <div class="fleet-field"><label>خودروی ثابت</label><select name="vehicle_id" required><option value="">انتخاب خودرو</option><?php foreach ($vehicles as $v): if ((int)$v['is_active']===1 && $v['status']==='active'): ?><option value="<?= (int)$v['id'] ?>"><?= e($v['vehicle_code'].' — '.$v['plate_number']) ?></option><?php endif; endforeach; ?></select></div>
        <div class="fleet-field"><label>شروع برنامه‌ای</label><input type="datetime-local" name="planned_start" required value="<?= e(date('Y-m-d',strtotime('+1 day')).'T06:00') ?>"></div>
        <div class="fleet-field"><label>پایان برنامه‌ای</label><input type="datetime-local" name="planned_end" required value="<?= e(date('Y-m-d',strtotime('+1 day')).'T07:00') ?>"></div>
        <div class="fleet-field full"><div class="fleet-note">با ثبت اجرا، رزرو راننده و خودروی ثابت او ایجاد می‌شود تا با مأموریت‌های اصلی تداخل نکند. ترتیب توقف‌ها در snapshot اجرا نگهداری می‌شود و تغییرات بعدی برنامه، اجرای ثبت‌شده را بازنویسی نمی‌کند.</div></div>
        <div class="fleet-actions fleet-field full"><button class="button" type="submit">ثبت اجرا و رزرو منابع</button></div>
      </form></div>
    </section>
  <?php endif; ?>
  <section class="fleet-panel"><h2>سرویس‌های فعال</h2><?php if (!$executiveServices): ?><div class="fleet-empty">سرویسی تعریف نشده است.</div><?php else: ?><div class="fleet-table-wrap"><table class="fleet-table"><thead><tr><th>کد</th><th>عنوان</th><th>دوره</th><th>ساعت هدف</th><th>اعضا</th><th>توقف‌ها</th></tr></thead><tbody><?php foreach ($executiveServices as $s): ?><tr><td><?= e($s['service_code']) ?></td><td><?= e($s['title']) ?></td><td><?= $s['service_period']==='morning'?'صبحگاهی':'عصرگاهی' ?></td><td><?= e(substr((string)$s['target_time'],0,5)) ?></td><td><?php $mc=db()->prepare('SELECT COUNT(*) FROM fleet_executive_service_members WHERE service_id=? AND is_active=1');$mc->execute([(int)$s['id']]);echo (int)$mc->fetchColumn(); ?></td><td><?php $sc=db()->prepare('SELECT COUNT(*) FROM fleet_executive_service_stops WHERE service_id=? AND is_active=1');$sc->execute([(int)$s['id']]);echo (int)$sc->fetchColumn(); ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
  <?php if ($canManageExecutive): ?>
    <section class="fleet-grid">
      <div class="fleet-panel"><h2>اعضای سرویس</h2><div class="fleet-table-wrap"><table class="fleet-table"><thead><tr><th>سرویس</th><th>عضو</th><th>ترتیب</th><th>اعتبار</th></tr></thead><tbody><?php foreach ($executiveMembers as $m): ?><tr><td><?= e($m['service_title']) ?></td><td><?= e($m['member_name_snapshot']) ?></td><td><?= (int)$m['pickup_sequence'] ?></td><td><?= e($m['valid_from'].' تا '.($m['valid_until']??'بدون پایان')) ?></td></tr><?php endforeach; ?></tbody></table></div></div>
      <div class="fleet-panel"><h2>توقف‌های تعریف‌شده</h2><div class="fleet-table-wrap"><table class="fleet-table"><thead><tr><th>سرویس</th><th>ترتیب</th><th>عضو</th><th>نوع</th></tr></thead><tbody><?php foreach ($executiveStops as $st): ?><tr><td><?= e($st['service_title']) ?></td><td><?= (int)$st['sequence_no'] ?></td><td><?= e($st['member_name_snapshot']??'—') ?></td><td><?= $st['stop_type']==='pickup'?'سوارکردن':'پیاده‌کردن' ?></td></tr><?php endforeach; ?></tbody></table></div></div>
    </section>
    <section class="fleet-panel"><h2>اجراهای برنامه‌ریزی‌شده</h2><div class="fleet-table-wrap"><table class="fleet-table"><thead><tr><th>تاریخ</th><th>سرویس</th><th>نوبت</th><th>راننده</th><th>خودرو</th><th>زمان</th><th>وضعیت</th></tr></thead><tbody><?php foreach ($executiveRuns as $run): ?><tr><td><?= e($run['service_date']) ?></td><td><?= e($run['service_title']) ?></td><td><?= (int)$run['run_no'] ?></td><td><?= e($run['driver_name']) ?></td><td><?= e($run['plate_number']) ?></td><td><?= e($run['planned_start'].' تا '.$run['planned_end']) ?></td><td><?= e($run['status']) ?><?php if ($run['service_date']===date('Y-m-d') && $run['status']==='planned' && $run['presence_status']!=='present'): ?><p class="fleet-warning">هشدار: حضور راننده ثبت نشده است</p><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div></section>
  <?php endif; ?>
<?php elseif ($activePage === 'my-missions'): ?>
  <section class="fleet-panel"><h2>برنامه مأموریت‌های من</h2>
  <?php if (!$driverAssignments): ?><div class="fleet-empty">در حال حاضر مأموریت تخصیص‌یافته‌ای برای شما وجود ندارد.</div><?php else: ?>
    <?php foreach ($driverAssignments as $assignment): ?>
      <article class="fleet-panel" style="border-style:dashed">
        <div class="fleet-head"><div><strong><?= e($assignment['mission_no']) ?></strong><p><?= e($assignment['request_no'].' — '.$assignment['purpose']) ?></p><p class="fleet-muted"><?= e($assignment['starts_at'].' تا '.$assignment['ends_at']) ?> · <?= e($assignment['vehicle_code'].' / '.$assignment['plate_number']) ?></p></div><span class="fleet-pill"><?= e($assignment['assignment_status']) ?></span></div>
        <?php if ($assignment['assignment_status']==='approved'): ?><form method="post" class="fleet-actions"><?= csrf_field() ?><input type="hidden" name="action" value="driver_start_mission"><input type="hidden" name="return_page" value="my-missions"><input type="hidden" name="assignment_id" value="<?= (int)$assignment['assignment_id'] ?>"><button class="button" type="submit">شروع مأموریت</button></form><?php endif; ?>
        <?php $routeStopsQ=db()->prepare('SELECT id, sequence_no, stop_type, note, status, planned_arrival FROM fleet_mission_stops WHERE mission_leg_id=? ORDER BY sequence_no'); $routeStopsQ->execute([(int)$assignment['mission_leg_id']]); $routeStops=$routeStopsQ->fetchAll(PDO::FETCH_ASSOC); ?>
        <?php if ($routeStops): ?><div class="fleet-panel"><h3>توقف‌های مسیر این مرحله</h3><div class="fleet-table-wrap"><table class="fleet-table"><thead><tr><th>ترتیب</th><th>نوع</th><th>محل</th><th>زمان برنامه‌ای</th><th>وضعیت</th><th>عملیات</th></tr></thead><tbody><?php foreach ($routeStops as $routeStop): ?><tr><td><?= (int)$routeStop['sequence_no'] ?></td><td><?= $routeStop['stop_type']==='pickup'?'سوارکردن':($routeStop['stop_type']==='dropoff'?'پیاده‌کردن':'توقف میانی') ?></td><td><?= e($routeStop['note']??'—') ?></td><td><?= e($routeStop['planned_arrival']??'—') ?></td><td><?= e($routeStop['status']) ?></td><td><?php if ($assignment['assignment_status']==='started' && $routeStop['stop_type']==='waypoint' && $routeStop['status']!=='completed'): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="driver_complete_mission_stop"><input type="hidden" name="return_page" value="my-missions"><input type="hidden" name="assignment_id" value="<?= (int)$assignment['assignment_id'] ?>"><input type="hidden" name="stop_id" value="<?= (int)$routeStop['id'] ?>"><button class="button small" type="submit">ثبت انجام توقف</button></form><?php else: ?>—<?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div></div><?php endif; ?>
        <?php $itq=db()->prepare('SELECT i.id, i.sequence_no, i.status, r.return_required, p.full_name_snapshot, ps.note AS pickup_note, ds.note AS dropoff_note FROM fleet_passenger_itinerary i JOIN fleet_request_passengers p ON p.id=i.passenger_id AND p.request_id=i.request_id JOIN fleet_requests r ON r.id=i.request_id JOIN fleet_mission_stops ps ON ps.id=i.pickup_mission_stop_id JOIN fleet_mission_stops ds ON ds.id=i.dropoff_mission_stop_id WHERE i.mission_leg_id=? AND i.mission_id=? ORDER BY i.sequence_no'); $itq->execute([(int)$assignment['mission_leg_id'],(int)$assignment['mission_id']]); $itineraries=$itq->fetchAll(PDO::FETCH_ASSOC); ?>
        <?php if ($itineraries): ?><div class="fleet-table-wrap"><table class="fleet-table"><thead><tr><th>مسافر</th><th>بخش سفر</th><th>مبدأ سوارشدن</th><th>مقصد پیاده‌شدن</th><th>وضعیت</th><th>ثبت رویداد</th></tr></thead><tbody><?php foreach ($itineraries as $it): ?><tr><td><?= e($it['full_name_snapshot']) ?></td><td><?= (int)$it['sequence_no']===1?'رفت':((int)$it['sequence_no']===2 && (int)$it['return_required']===1?'بازگشت':'ادامه سفر — بخش '.(int)$it['sequence_no']) ?></td><td><?= e($it['pickup_note']??'—') ?></td><td><?= e($it['dropoff_note']??'—') ?></td><td><?= e($it['status']) ?></td><td><?php if ($assignment['assignment_status']==='started' && $it['status']==='planned'): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="driver_board_passenger"><input type="hidden" name="return_page" value="my-missions"><input type="hidden" name="assignment_id" value="<?= (int)$assignment['assignment_id'] ?>"><input type="hidden" name="itinerary_id" value="<?= (int)$it['id'] ?>"><button class="button small" type="submit">ثبت سوارشدن</button></form><?php elseif ($assignment['assignment_status']==='started' && $it['status']==='boarded'): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="driver_alight_passenger"><input type="hidden" name="return_page" value="my-missions"><input type="hidden" name="assignment_id" value="<?= (int)$assignment['assignment_id'] ?>"><input type="hidden" name="itinerary_id" value="<?= (int)$it['id'] ?>"><button class="button small" type="submit">ثبت پیاده‌شدن</button></form><?php else: ?>—<?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
        <?php if ($assignment['assignment_status']==='started'): ?>
          <div class="fleet-grid"><form method="post" class="fleet-inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="driver_report_issue"><input type="hidden" name="return_page" value="my-missions"><input type="hidden" name="assignment_id" value="<?= (int)$assignment['assignment_id'] ?>"><input name="reason" required placeholder="شرح تأخیر یا مشکل"><button class="button secondary small" type="submit">ثبت مشکل</button></form>
          <form method="post" class="fleet-inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="driver_complete_mission"><input type="hidden" name="return_page" value="my-missions"><input type="hidden" name="assignment_id" value="<?= (int)$assignment['assignment_id'] ?>"><button class="button" type="submit">اتمام مأموریت</button></form></div>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>
  <?php endif; ?></section>


  <section class="fleet-panel"><h2>تأییدهای تحویل مسافر</h2>
    <?php if (!$transferConfirmations): ?><div class="fleet-empty">درخواست تحویل در انتظار تأیید شما وجود ندارد.</div><?php else: ?>
      <?php foreach ($transferConfirmations as $tr): ?>
        <article class="fleet-panel" style="border-style:dashed"><strong><?= e($tr['full_name_snapshot']) ?> — <?= e($tr['mission_no']) ?></strong><p>راننده فعلی: <?= e($tr['from_driver_name']) ?> · راننده جایگزین: <?= e($tr['to_driver_name']) ?></p><p class="fleet-muted">زمان برنامه‌ریزی‌شده: <?= e($tr['transferred_at']) ?> · <?= e($tr['reason']) ?><?= !empty($tr['passenger_condition'])?' — وضعیت مسافر: '.e($tr['passenger_condition']):'' ?></p>
          <?php if ((int)$tr['from_driver_id']===$currentDriverId): ?>
            <?php if (empty($tr['from_driver_confirmed_at'])): ?><form method="post" class="fleet-actions"><?= csrf_field() ?><input type="hidden" name="action" value="driver_confirm_transfer"><input type="hidden" name="return_page" value="my-missions"><input type="hidden" name="transfer_id" value="<?= (int)$tr['id'] ?>"><input type="hidden" name="side" value="from"><button class="button" type="submit">تأیید تحویل مسافر</button></form><?php else: ?><span class="fleet-pill">تحویل شما تأیید شده؛ منتظر راننده جایگزین</span><?php endif; ?>
          <?php elseif ((int)$tr['to_driver_id']===$currentDriverId): ?>
            <?php if (empty($tr['to_driver_confirmed_at'])): ?><form method="post" class="fleet-actions"><?= csrf_field() ?><input type="hidden" name="action" value="driver_confirm_transfer"><input type="hidden" name="return_page" value="my-missions"><input type="hidden" name="transfer_id" value="<?= (int)$tr['id'] ?>"><input type="hidden" name="side" value="to"><button class="button" type="submit">تأیید دریافت مسافر</button></form><?php else: ?><span class="fleet-pill">دریافت شما تأیید شده؛ منتظر راننده فعلی</span><?php endif; ?>
          <?php endif; ?>
        </article>
      <?php endforeach; ?>
    <?php endif; ?>
  </section>
  <section class="fleet-panel"><h2>سرویس‌های مدیران در برنامه من</h2>
    <?php if (!$driverExecutiveRuns): ?><div class="fleet-empty">اجرای سرویس مدیران برای شما برنامه‌ریزی نشده است.</div><?php else: ?>
      <?php foreach ($driverExecutiveRuns as $run): ?>
        <?php $snapQ=db()->prepare("SELECT metadata_json FROM fleet_executive_run_events WHERE run_id=? AND event_code='plan_snapshot' ORDER BY id ASC LIMIT 1"); $snapQ->execute([(int)$run['id']]); $runSnapshot=json_decode((string)$snapQ->fetchColumn(),true)?:[]; $runStops=is_array($runSnapshot['stops']??null)?$runSnapshot['stops']:[]; ?>
        <article class="fleet-panel" style="border-style:dashed"><div class="fleet-head"><div><strong><?= e($run['service_title']) ?> — <?= $run['service_period']==='morning'?'صبحگاهی':'عصرگاهی' ?></strong><p><?= e($run['service_date'].' · نوبت '.$run['run_no']) ?></p><p class="fleet-muted"><?= e($run['planned_start'].' تا '.$run['planned_end']) ?> · <?= e($run['vehicle_code'].' / '.$run['plate_number']) ?></p></div><span class="fleet-pill"><?= e($run['status']) ?></span></div>
          <?php if ($run['status']==='planned'): ?><form method="post" class="fleet-actions"><?= csrf_field() ?><input type="hidden" name="action" value="driver_start_executive_run"><input type="hidden" name="return_page" value="my-missions"><input type="hidden" name="run_id" value="<?= (int)$run['id'] ?>"><button class="button" type="submit">شروع سرویس مدیران</button></form><?php endif; ?>
          <?php if ($run['status']==='in_progress'): ?>
            <div class="fleet-table-wrap"><table class="fleet-table"><thead><tr><th>ترتیب</th><th>عضو</th><th>نوع توقف</th><th>وضعیت</th><th>عملیات</th></tr></thead><tbody>
            <?php $completedStops=0; foreach ($runStops as $stop): $stopQ=db()->prepare("SELECT COUNT(*) FROM fleet_executive_run_events WHERE run_id=? AND service_stop_id=? AND event_code='stop_completed'"); $stopQ->execute([(int)$run['id'],(int)$stop['id']]); $isStopDone=(int)$stopQ->fetchColumn()>0; if($isStopDone)$completedStops++; ?>
              <tr><td><?= (int)$stop['sequence_no'] ?></td><td><?= e($stop['member_name_snapshot']??'توقف سازمانی') ?></td><td><?= ($stop['stop_type']??'')==='pickup'?'سوارکردن':'پیاده‌کردن' ?></td><td><?= $isStopDone?'تکمیل‌شده':'در انتظار' ?></td><td><?php if (!$isStopDone): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="driver_complete_executive_stop"><input type="hidden" name="return_page" value="my-missions"><input type="hidden" name="run_id" value="<?= (int)$run['id'] ?>"><input type="hidden" name="stop_id" value="<?= (int)$stop['id'] ?>"><button class="button small" type="submit">ثبت انجام توقف</button></form><?php else: ?>—<?php endif; ?></td></tr>
            <?php endforeach; ?>
            </tbody></table></div>
            <?php if ($runStops && $completedStops===count($runStops)): ?><form method="post" class="fleet-actions"><?= csrf_field() ?><input type="hidden" name="action" value="driver_complete_executive_run"><input type="hidden" name="return_page" value="my-missions"><input type="hidden" name="run_id" value="<?= (int)$run['id'] ?>"><button class="button" type="submit">اتمام سرویس مدیران</button></form><?php endif; ?>
          <?php endif; ?>
        </article>
      <?php endforeach; ?>
    <?php endif; ?>
  </section>
<?php elseif ($activePage === 'destinations'): ?>
  <?php if ($canManageDestinations): ?><section class="fleet-grid"><div class="fleet-panel"><h2>ثبت مقصد</h2><form method="post" class="fleet-form-grid"><?= csrf_field() ?><input type="hidden" name="action" value="save_destination"><input type="hidden" name="return_page" value="destinations"><div class="fleet-field"><label>کد مقصد</label><input name="destination_code" required></div><div class="fleet-field"><label>عنوان</label><input name="title" required></div><div class="fleet-field"><label>نوع</label><select name="destination_type"><option value="office">اداری</option><option value="city">شهری</option><option value="restricted">محدود</option><option value="other">سایر</option></select></div><div class="fleet-field"><label>شناسه مکانی PostGIS</label><input name="geo_ref" required maxlength="36" placeholder="UUID از سرویس نقشه"></div><div class="fleet-field full"><label>نشانی نمایشی</label><input name="address_snapshot" maxlength="500"></div><div class="fleet-field full"><label>یادداشت مقصد</label><textarea name="notes" rows="3" maxlength="2000"></textarea></div><div class="fleet-field full"><label><input type="checkbox" name="is_restricted" value="1"> مقصد محدود است و نیاز به مجوز راننده دارد</label></div><div class="fleet-actions fleet-field full"><button class="button" type="submit">ثبت مقصد</button></div></form></div>
  <div class="fleet-panel"><h2>اعطای مجوز ورود راننده</h2><form method="post" class="fleet-form-grid"><?= csrf_field() ?><input type="hidden" name="action" value="grant_destination"><input type="hidden" name="return_page" value="destinations"><div class="fleet-field"><label>راننده</label><select name="driver_id" required><option value="">انتخاب راننده</option><?php foreach ($drivers as $d): ?><option value="<?= (int)$d['id'] ?>"><?= e($d['full_name']) ?></option><?php endforeach; ?></select></div><div class="fleet-field"><label>مقصد</label><select name="destination_id" required><option value="">انتخاب مقصد</option><?php foreach ($destinations as $d): if ((int)$d['is_restricted']===1): ?><option value="<?= (int)$d['id'] ?>"><?= e($d['title']) ?></option><?php endif; endforeach; ?></select></div><div class="fleet-field"><label>شروع اعتبار</label><input type="datetime-local" name="valid_from" required value="<?= e(date('Y-m-d\\TH:i')) ?>"></div><div class="fleet-field"><label>پایان اعتبار (اختیاری)</label><input type="datetime-local" name="valid_until"></div><div class="fleet-field full"><label>علت</label><input name="reason" maxlength="500"></div><div class="fleet-actions fleet-field full"><button class="button" type="submit">اعطای مجوز</button></div></form></div></section><?php endif; ?>
  <section class="fleet-panel"><h2>مقصدهای فعال</h2><div class="fleet-table-wrap"><table class="fleet-table"><thead><tr><th>کد</th><th>عنوان</th><th>نوع</th><th>شناسه مکانی</th><th>یادداشت</th><th>محدودیت</th></tr></thead><tbody><?php foreach ($destinations as $d): ?><tr><td><?= e($d['destination_code']) ?></td><td><?= e($d['title']) ?></td><td><?= e($d['destination_type']) ?></td><td><code><?= e($d['geo_ref']) ?></code></td><td><?= e($d['notes'] ?? '') ?></td><td><?= (int)$d['is_restricted']===1?'محدود':'عمومی' ?></td></tr><?php endforeach; ?></tbody></table></div></section>
<?php endif; ?>
</main>
<?php render_footer(); ?>
