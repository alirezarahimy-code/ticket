<?php
declare(strict_types=1);

/**
 * برش فاز استقلال فاز ۲ — ارسال بایت‌به‌بایت از index.php.
 * این فایل لایهٔ «chrome مشترک سایت» است: هدر ناوبری، فوتر، وضعیت فعال ماژول لیست‌مرتب،
 * و یادآور نمایش شاجومد/بازرسی غذا (که از قبل در رندر تمام صفحه‌ها نقش chrome داشت).
 * مالکیت و رفتار هیچ‌کدام تغییر نکرده است؛ فقط محل تعریف جابه‌جا شده تا هم index.php
 * و هم ورودی مستقل modules/request-center بتوانند همان صفحه‌ها را بدون front controller اجرا کنند.
 */

require_once __DIR__ . '/release-notes.php';

function render_header(string $title, ?array $user = null): void
{
    global $page;
    $isRequestCenterEntry = defined('REQUEST_CENTER_INDEPENDENT_ENTRY') && REQUEST_CENTER_INDEPENDENT_ENTRY === true;
    $appName = setting('app_name', (string) cfg('app.name', 'سامانه درخواست پشتیبانی'));
    $logo = setting('app_logo', (string) cfg('app.logo', ''));
    $flashes = take_flash();
    $theme = $user ? valid_choice((string) setting('theme_user_' . (int) $user['id'], 'current'), ['current', 'ruby', 'indigo', 'copper'], 'current') : 'current';
    $notificationSummary = ($user && !$isRequestCenterEntry)
        ? notification_header_summary((int) $user['id'], $user)
        : ['unread' => 0, 'latest' => 0];
    $notificationCount = $notificationSummary['unread'];
    $layoutPage = 'dashboard';
    $layoutAdmin = false;
    $layoutCss = '';
    try {
        if (function_exists('admin_layout_design_page_key')
            && function_exists('admin_layout_design_is_admin')
            && function_exists('admin_layout_design_css_for_page')) {
            $layoutPage = admin_layout_design_page_key($page ?? ($_GET['page'] ?? 'dashboard'));
            $layoutAdmin = $user !== null && admin_layout_design_is_admin($user);
            $layoutCss = admin_layout_design_css_for_page($layoutPage);
        }
    } catch (Throwable $exception) {
        app_error_log('page layout enhancement skipped: ' . $exception->getMessage());
        $layoutPage = 'dashboard';
        $layoutAdmin = false;
        $layoutCss = '';
    }
    $bodyPageClass = ($page ?? '') === 'organization' ? 'page-organization' : '';
    $themeMode = app_theme_mode();
    // ردیف برند: دکمهٔ «حالت شب» و پیل هویتی کاربر کنار مشخصات سامانه می‌نشینند تا هدر کوتاه‌تر شود (تصمیم مالک ۲۰۲۶-۱۱-۱۴).
    $brandTools = '';
    if ($user) {
        $brandTools = '<div class="brand-tools">' . app_theme_toggle_markup()
            . ($isRequestCenterEntry
                ? '<span class="profile-shortcut">' . e((string) ($user['full_name'] ?? $user['username'] ?? '')) . '</span>'
                : '<a class="profile-shortcut" href="index.php?page=profile#appearance">🎨 انتخاب تم</a><a class="profile-shortcut" href="index.php?page=profile">پروفایل: ' . e((string) $user['username']) . '</a>')
            . '</div>';
    }
    echo '<!doctype html><html lang="fa" dir="rtl" data-theme="' . e($theme) . '" data-theme-mode="' . e($themeMode) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="' . ($themeMode === 'dark' ? '#101915' : '#174f43') . '"><title>' . e($title . ' | ' . $appName) . '</title><link rel="stylesheet" href="assets/style.css?v=3.4.63">' . ($layoutAdmin ? '<link rel="stylesheet" href="assets/admin-layout-design.css?v=9">' : '') . ($layoutCss !== '' ? '<style id="admin-page-layout-rules">' . $layoutCss . '</style>' : '') . '<link rel="stylesheet" href="assets/theme-mode.css?v=3"><link rel="stylesheet" href="assets/topbar-chrome.css?v=2">' . (($page ?? '') === 'logging-dashboard' ? '<link rel="stylesheet" href="assets/logging-dashboard.css?v=1">' : '') . '</head><body class="' . e($bodyPageClass) . '" data-theme-mode="' . e($themeMode) . '" data-layout-page="' . e($layoutPage) . '" data-layout-design-admin="' . ($layoutAdmin ? '1' : '0') . '" data-weekend-days="' . e(implode(',', sla_business_hours()['weekend'])) . '"><div class="app-shell"><header class="topbar"><div class="topbar-inner"><a class="brand" href="' . ($isRequestCenterEntry ? 'request-center.php' : 'index.php') . '"><span class="brand-mark">' . ($logo ? '<img src="' . e($logo) . '" alt="' . e($appName) . '">' : '<span class="brand-glyph">پ</span>') . '</span><span><strong>' . e($appName) . '</strong><small>مرکز خدمات و پشتیبانی</small></span></a>' . ($user ? $brandTools : app_theme_toggle_markup());
    if ($user) {
        $menuIcons = [
            'home' => '<path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/>',
            'ticket' => '<path d="M3 9a3 3 0 0 0 0 6v3a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-3a3 3 0 0 1 0-6V6a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2z"/>',
            'disc' => '<circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="3"/>',
            'traffic' => '<path d="M3 21h18"/><path d="M5 21V7l8-4v18"/><path d="M19 21V11l-6-4"/>',
            'food' => '<path d="M3 2v7c0 1.1.9 2 2 2h4a2 2 0 0 0 2-2V2"/><path d="M7 2v20"/><path d="M21 15V2a5 5 0 0 0-5 5v6c0 1.1.9 2 2 2h3zm0 0v7"/>',
            'support' => '<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94z"/>',
            'fleet' => '<path d="M3 13l1.5-5A2 2 0 0 1 6.4 6.5h11.2A2 2 0 0 1 19.5 8l1.5 5v5h-2v-2H5v2H3z"/><circle cx="7.5" cy="13" r="1"/><circle cx="16.5" cy="13" r="1"/><path d="M6 6.5l1-2h10l1 2"/>',
            'reports' => '<line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/>',
            'settings' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/>',
            'bell' => '<path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/>',
            'logout' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>',
        ];
        $menuIcon = static function (string $name) use ($menuIcons): string {
            return '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true" focusable="false">' . ($menuIcons[$name] ?? '') . '</svg>';
        };
        $menuLink = static function (string $href, string $label, string $icon) use ($menuIcon): string {
            return '<a href="' . e($href) . '">' . $menuIcon($icon) . '<span>' . e($label) . '</span></a>';
        };
        $submenuLink = static function (string $href, string $label): string {
            return '<li><a href="' . e($href) . '">' . e($label) . '</a></li>';
        };
        $submenu = static function (string $id, string $label, string $icon, array $links) use ($menuIcon): string {
            if (!$links) {
                return '';
            }
            return '<li class="has-submenu"><details class="nav-dropdown"><summary aria-controls="' . e($id) . '">' . $menuIcon($icon) . '<span>' . e($label) . '</span><span class="arrow" aria-hidden="true"></span></summary><ul class="submenu" id="' . e($id) . '">' . implode('', $links) . '</ul></details></li>';
        };
        if ($isRequestCenterEntry) {
            require_once dirname(__DIR__) . '/modules/request-center/lib/navigation.php';
            request_center_render_navigation($user, $menuLink, $menuIcon);
        } else {
        // «پشتیبانی» دیگر صفحات مرکز درخواست‌ها را تکرار نمی‌کند؛ آن‌ها به ماژول منتقل شدند (تصمیم مالک ۲۰۲۶-۱۱-۱۴).
        // خدمات/دانش‌نامه/صف کاری/تغییر و مشکل/پنل سوپروایزر/OLA فقط داخل «مرکز درخواست‌ها» در دسترس‌اند.
        $supportLinks = [];
        require_once dirname(__DIR__) . '/modules/hardware-inventory/LegacyRoutes.php';
        if (hwi_route_allowed($user)) {
            $supportLinks[] = $submenuLink('hardware-inventory.php', 'موجودی سخت‌افزار و نرم‌افزار');
        }
        $reportLinks = [];
        if (user_can($user, 'reports.view')) {
            $reportLinks[] = $submenuLink('index.php?page=reports', 'گزارش درخواست‌ها');
        }
        if (user_can($user, 'analytics.view')) {
            $reportLinks[] = $submenuLink('index.php?page=analytics', 'چارت‌ها');
        }
        if (user_can_any($user, ['logs.activity', 'audit.view', 'logs.view'])) {
            $reportLinks[] = $submenuLink('index.php?page=activity-log', 'لاگ سامانه');
        }
        if (user_can($user, 'system.health')) {
            $reportLinks[] = $submenuLink('index.php?page=logging-dashboard', 'داشبورد مانیتورینگ لاگینگ');
            $reportLinks[] = $submenuLink('index.php?page=system-health', 'سلامت سامانه');
        }
        $adminLinks = [];
        if (user_can($user, 'org.view')) {
            $adminLinks[] = $submenuLink('index.php?page=organization', 'سازمان');
        }
        if (user_can_any($user, ['settings.general', 'settings.domain', 'settings.users'])) {
            $adminLinks[] = $submenuLink('index.php?page=settings', 'تنظیمات');
        }
        if (user_can($user, 'backup.view')) {
            $adminLinks[] = $submenuLink('index.php?page=backup', 'به‌روزرسانی و پشتیبان‌گیری');
        }
        if (user_can($user, 'chatbot.manage')) {
            $adminLinks[] = $submenuLink('index.php?page=chatbot-admin', 'مدیریت بات سخنگو');
        }
        $menuItems = [
            '<li>' . $menuLink('index.php', 'داشبورد', 'home') . '</li>',
        ];
        // ورودی رسمی «مرکز درخواست‌ها» — سامانهٔ مستقل با پوستهٔ مرکزی (بازگردانی تصمیم مالک ۲۰۲۶-۱۱-۱۰)
        if (user_can_any($user, ['ticket.create', 'ticket.view_own', 'ticket.edit', 'queue.view', 'ticket.view_unit', 'ticket.view_all', 'supervisor.panel']) || user_is_primary_admin($user)) {
            $menuItems[] = '<li>' . $menuLink('request-center.php', 'مرکز درخواست‌ها', 'ticket') . '</li>';
        }
        // ماژول مستقل مدیریت ناوگان؛ مجوزهای آن از کاتالوگ ناوگان کنترل می‌شوند و رانندگان فعال نیز به برنامه خود دسترسی دارند.
        $showFleetMenu = user_can_any($user, [
            'fleet.request.create', 'fleet.request.view_own', 'fleet.request.view_all', 'fleet.request.manage',
            'fleet.dispatch.view', 'fleet.dispatch.assign', 'fleet.dispatch.approve',
            'fleet.driver.view', 'fleet.driver.manage', 'fleet.driver.presence',
            'fleet.vehicle.view', 'fleet.vehicle.manage',
            'fleet.mission.view', 'fleet.mission.execute',
            'fleet.destination.view', 'fleet.destination.manage', 'fleet.destination.exception',
            'fleet.executive_service.view', 'fleet.executive_service.manage',
            'fleet.report.view', 'fleet.audit.view', 'fleet.settings.manage',
        ]);
        if (!$showFleetMenu && !empty($user['id']) && function_exists('db_table_exists') && db_table_exists('fleet_drivers')) {
            try {
                $fleetDriverCheck = db()->prepare('SELECT 1 FROM fleet_drivers WHERE user_id = ? AND is_active = 1 LIMIT 1');
                $fleetDriverCheck->execute([(int) $user['id']]);
                $showFleetMenu = (bool) $fleetDriverCheck->fetchColumn();
            } catch (Throwable) {
                $showFleetMenu = false;
            }
        }
        if ($showFleetMenu) {
            $menuItems[] = '<li>' . $menuLink('fleet.php', 'مدیریت ناوگان', 'fleet') . '</li>';
        }
        // ورودی رسمی «مرکز درخواست‌ها» — خانهٔ اصلی همهٔ صفحات چرخهٔ درخواست (تصمیم مالک ۲۰۲۶-۱۱-۱۰)؛
        // صفحات تک‌محصولی پشتیبانی دیگر در منوی اصلی تکرار نمی‌شوند (تصمیم مالک ۲۰۲۶-۱۱-۱۴).
        if (user_can($user, 'cddvd.view')) {
            $menuItems[] = '<li>' . $menuLink('index.php?page=cd-dvd', 'کنترل CD/DVD', 'disc') . '</li>';
        }
        if (user_can($user, 'traffic.view')) {
            $menuItems[] = '<li>' . $menuLink('index.php?page=traffic-control', 'کنترل تردد', 'traffic') . '</li>';
        }
        if (user_can($user, 'foodorder.self')) {
            $menuItems[] = '<li>' . $menuLink('index.php?page=food-order', 'سفارش غذا', 'food') . '</li>';
        }
        $showFoodMenu = function_exists('food_ticket_is_allowed')
            ? food_ticket_is_allowed($user)
            : (user_is_primary_admin($user) || user_can_any($user, [
                'food.dashboard', 'food.monitor', 'food.reports', 'food.employees', 'food.guest',
                'food.groups', 'food.db', 'food.printer', 'food.design', 'food.health',
                'food.menu', 'food.manual_attendance', 'food.emergency_window', 'food.absent.own_deputy',
            ]));
        if ($showFoodMenu) {
            $menuItems[] = '<li>' . $menuLink('index.php?page=food-ticket', 'سامانه مدیریت غذا', 'food') . '</li>';
        }
        $menuItems[] = $submenu('menu-support', 'پشتیبانی', 'support', $supportLinks);
        $menuItems[] = $submenu('menu-reports', 'گزارش‌ها', 'reports', $reportLinks);
        $menuItems[] = $submenu('menu-management', 'مدیریت', 'settings', $adminLinks);
        $menuItems[] = '<li>' . $menuLink('index.php?page=help', 'راهنما', 'support') . '</li>';
        if (user_can($user, 'notif.view')) {
    $menuItems[] = '<li class="notification-item"><a class="notification-link" href="index.php?page=notifications">' . $menuIcon('bell') . '<span>اعلان‌ها</span>' . ($notificationCount > 0 ? '<b>' . (int) $notificationCount . '</b>' : '') . '</a></li>';
        }
        $menuItems[] = '<li class="logout"><form method="post" action="index.php" class="logout-form">' . csrf_field() . '<input type="hidden" name="action" value="logout"><button class="logout-link" type="submit">' . $menuIcon('logout') . '<span>خروج</span></button></form></li>';
        echo '<div class="header-tools"><form class="global-search header-search" method="get" action="index.php"><input type="hidden" name="page" value="search"><input name="q" placeholder="جست‌وجو در صفحه‌ها، درخواست، دارایی یا دانش‌نامه"></form>' . ($layoutAdmin ? '<button class="layout-design-launch" type="button" data-layout-design-launch data-layout-page-title="' . e(admin_layout_design_page_label($layoutPage)) . '" aria-pressed="false">🎨 طراحی همین صفحه</button>' : '') . '</div>';
        echo '<nav class="navbar" aria-label="ناوبری اصلی"><ul class="menu">' . implode('', $menuItems) . '</ul></nav>';
        }
    }
      echo '</div></header><div class="content-wrap">';
      echo '<div class="ambient-orbits" aria-hidden="true"><span class="orbit orbit-reusable orbit-reusable--top orbit-reusable--lg"></span><span class="orbit orbit-reusable orbit-reusable--ring orbit-reusable--md"></span><span class="orbit orbit-reusable orbit-reusable--bottom orbit-reusable--xl"></span><span class="orbit orbit-reusable orbit-reusable--side orbit-reusable--sm"></span><span class="orbit orbit-reusable orbit-reusable--corner orbit-reusable--md"></span></div>';
     if ($user && !$isRequestCenterEntry) {
         echo '<div id="notification-toasts" class="notification-toasts" data-cursor="' . (int) $notificationSummary['latest'] . '" aria-live="polite"></div>';
     }
     foreach ($flashes as $flash) {
         echo '<div class="alert ' . e($flash['type']) . '">' . e($flash['message']) . '</div>';
     }
     // توکن CSRF را پیش از بستن session بساز تا فرم‌های همین صفحه معتبر بمانند.
     csrf_token();
     // آزادسازی قفل فایل session پس از رندر هدر تا درخواست‌های موازی (پولینگ اعلان‌ها و
     // بارگذاری تصاویر/فونت) پشت سر هم بلاک نشوند. فقط خواندن session بعد از این ممکن است.
     if (function_exists('session_write_close') && session_status() === PHP_SESSION_ACTIVE) {
         @session_write_close();
     }
 }

/**
 * صفحه‌هایی که لیست‌شان در سمت سرور محدود یا صفحه‌بندی شده است، مرتب‌ساز موقت را ندارند
 * تا فقط بخشی از داده مرتب نشود. پس از اضافه‌شدن «کل نتایج فیلتر» این فهرست خالی می‌شود.
 */
function list_sort_page_off(): bool
{
    return in_array((string) ($_GET['page'] ?? ''), ['logs', 'activity-log', 'traffic-control', 'domain-scan'], true);
}

function inspection_food_reminder_markup(?array $user): string
{
    if (!$user || setting('inspection_food_absence_alarm_enabled', '1') === '0') {
        return '';
    }
    $role = (string) ($user['role'] ?? '');
    $isInspectionUser = in_array($role, ['inspector', 'guard'], true)
        || (function_exists('user_is_key_role') && user_is_key_role($user, 'inspection'));
    if (!$isInspectionUser) {
        return '';
    }

    $now = new DateTimeImmutable('now', new DateTimeZone(date_default_timezone_get()));
    $todayReminder = $now->setTime(11, 0, 0);
    $dueNow = $now >= $todayReminder;
    $nextReminder = $dueNow ? $todayReminder->modify('+1 day') : $todayReminder;
    $name = trim((string) ($user['full_name'] ?? ''));
    if ($name === '') {
        $name = (string) ($user['username'] ?? '');
    }
    return '<div class="inspection-food-reminder" id="inspection-food-reminder" hidden aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="inspection-food-reminder-title" data-user-id="' . (int) ($user['id'] ?? 0) . '" data-timezone="' . e(date_default_timezone_get()) . '" data-server-now="' . $now->getTimestamp() . '" data-today-reminder-at="' . $todayReminder->getTimestamp() . '" data-next-reminder-at="' . $nextReminder->getTimestamp() . '" data-due-now="' . ($dueNow ? '1' : '0') . '"><section class="inspection-food-reminder-card"><div class="inspection-food-reminder-icon" aria-hidden="true">!</div><p class="inspection-food-reminder-heading">توجه</p><h2 id="inspection-food-reminder-title">آقای «' . e($name) . '» لطفا استعلام غایبین گروه های غذایی رو انجام بدید برای ثبت در گروه غذایی.</h2><button type="button" class="button inspection-food-reminder-dismiss">متوجه شدم</button></section></div>';
}

/**
 * نوار تبِ صفحهٔ راهنما — «راهنمای کامل» و «تغییرات نسخه‌ها».
 *
 * تصمیم مالک ۲۰۲۶-۱۱-۱۶: کارت تغییرات نباید هر بار روی داشبورد باز شود.
 * یک پاپ‌آپ حداکثر یک‌بار نشان داده می‌شود؛ مرجع همیشگی همان این تب است.
 *
 * @param string $active 'guide' یا 'releases'
 */
function help_tabs_nav_html(string $active = 'guide'): string
{
    $tabs = [
        'guide' => ['index.php?page=help', 'راهنمای کامل سامانه'],
        'releases' => ['index.php?page=help&tab=releases', 'تغییرات نسخه‌ها'],
    ];
    $html = '<nav class="help-tabs" aria-label="بخش‌های راهنما"><style>'
        . '.help-tabs{display:flex;gap:.4rem;flex-wrap:wrap;max-width:1100px;margin:0 auto 1rem;'
        . 'border-bottom:1px solid #e2e8f0;padding-bottom:.5rem;}'
        . '.help-tabs a{display:inline-flex;align-items:center;padding:.45rem .95rem;border-radius:10px 10px 0 0;'
        . 'text-decoration:none;color:#475569;font-weight:600;font-size:.92rem;border:1px solid transparent;border-bottom:0;}'
        . '.help-tabs a:hover{background:#f8fafc;color:#0f766e;}'
        . '.help-tabs a.active{background:#fff;color:#0f766e;border-color:#e2e8f0;'
        . 'box-shadow:inset 0 -2px 0 #0f766e;}'
        . '@media print{.help-tabs{display:none !important;}}'
        . '</style>';
    foreach ($tabs as $key => $tab) {
        $html .= '<a href="' . e($tab[0]) . '"'
            . ($key === $active ? ' class="active" aria-current="page"' : '')
            . '>' . e($tab[1]) . '</a>';
    }
    return $html . '</nav>';
}

function render_footer(): void
{
    $appName = setting('app_name', (string) cfg('app.name', 'سامانه درخواست پشتیبانی'));
    echo '<script nonce="' . e(csp_nonce()) . '">window.ITSM_LIST_SORT_OFF = ' . (list_sort_page_off() ? 'true' : 'false') . '; window.ITSM_CSRF = "' . e(csrf_token()) . '";</script><script defer src="assets/list-sort.js?v=2"></script><script defer src="assets/server-sort.js?v=1"></script>';
    $layoutUser = current_user();
    if ($layoutUser && function_exists('admin_layout_design_is_admin') && admin_layout_design_is_admin($layoutUser)) {
        echo '<script defer src="assets/admin-layout-design.js?v=10"></script>';
    }
    $footerChangelog = current_user() ? ' <a class="footer-link" href="index.php?page=release-notes">تغییرات سامانه</a> •' : '';
    echo '</div><footer class="footer">' . e($appName) . ' • نسخه سازمانی فارسی • سازنده سامانه: Ali.r.Rahimi •' . $footerChangelog . ' نسخهٔ سامانه ' . e(app_version()) . '</footer></div><script nonce="' . e(csp_nonce()) . '">window.ITSM_HOLIDAYS = ';
    try {
        $__h = db()->query("SELECT holiday_date, title FROM holidays WHERE is_active = 1")->fetchAll();
        $__out = [];
        foreach ($__h as $__row) {
            $g = (string) $__row["holiday_date"];
            $parts = explode("-", substr($g, 0, 10));
            if (count($parts) === 3) {
                [$gy, $gm, $gd] = [(int) $parts[0], (int) $parts[1], (int) $parts[2]];
                [$jy, $jm, $jd] = gregorian_to_jalali($gy, $gm, $gd);
                $__out[] = ["date" => $g, "jalali" => sprintf("%04d/%02d/%02d", $jy, $jm, $jd), "title" => (string) $__row["title"]];
            }
        }
        echo json_encode($__out, JSON_UNESCAPED_UNICODE);
    } catch (Throwable) {
        echo "[]";
    }
    // Optional feature modules are not loaded by the independent Request Center entry.
    // Keep the shared shell usable without importing food, chatbot or visual-effects modules.
    $inspectionReminder = function_exists('inspection_food_reminder_markup') ? inspection_food_reminder_markup($layoutUser) : '';
    if (is_file(__DIR__ . '/system-alarms.php')) {
        require_once __DIR__ . '/system-alarms.php';
    }
    $systemAlarmChrome = function_exists('system_alarm_chrome') ? system_alarm_chrome($layoutUser) : '';
    $particleScript = function_exists('particle_effect_script_tag') ? particle_effect_script_tag() : '';
    $triangleScript = function_exists('triangle_effect_script_tag') ? triangle_effect_script_tag() : '';
    $chatbotWidget = function_exists('chatbot_render_widget') ? chatbot_render_widget($layoutUser) : '';
    echo ';</script><script src="assets/jalali-calendar.js?v=3.4.7"></script><script src="assets/fa-digits.js?v=1"></script><script src="assets/app.js?v=3.4.30&theme-mode=2"></script>' . $particleScript . $triangleScript . $chatbotWidget . $inspectionReminder . $systemAlarmChrome;
    if ($systemAlarmChrome !== '') {
        echo '<script defer src="assets/system-alarm.js?v=1"></script>';
    }
    if ($inspectionReminder !== '') {
        echo '<script defer src="assets/inspection-food-reminder.js?v=1"></script>';
    }
    echo '</body></html>';
}
