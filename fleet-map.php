<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/render.php';
require_once __DIR__ . '/modules/fleet/FleetService.php';

$user = require_login();
$canSearch = user_can_any($user, [
    'fleet.request.create', 'fleet.destination.view', 'fleet.destination.manage',
    'fleet.dispatch.view', 'fleet.mission.view',
    'fleet.executive_service.view', 'fleet.executive_service.manage',
]);
$canRoute = user_can_any($user, [
    'fleet.dispatch.view', 'fleet.mission.view',
    'fleet.executive_service.view', 'fleet.executive_service.manage',
]);
if (!$canSearch) {
    security_log_access_denied($user, 'fleet.geo.search', 'fleet-map');
    http_response_code(403);
    render_header('نقشه ناوگان', $user);
    echo '<main class="container"><h1>دسترسی مجاز نیست</h1><p>برای مشاهده نقشه مکانی ناوگان مجوز لازم را ندارید.</p></main>';
    render_footer();
    exit;
}

$csrf = function_exists('csrf_token') ? csrf_token() : '';
render_header('نقشه آفلاین ناوگان', $user);
?>
<link rel="stylesheet" href="assets/vendor/maplibre-gl/maplibre-gl.css">
<link rel="stylesheet" href="assets/fleet-map.css">
<main class="fleet-map-page" dir="rtl">
  <header class="fleet-map-heading">
    <div>
      <span class="fleet-map-eyebrow">مدیریت ناوگان</span>
      <h1>نقشه آفلاین تهران و البرز</h1>
      <p>نقشه از کاشی‌های برداری سرویس داخلی بارگذاری می‌شود؛ هیچ tile یا منبع نقشه عمومی اینترنتی استفاده نمی‌شود.</p>
    </div>
    <a class="button secondary" href="fleet.php?page=destinations">بازگشت به مقصدها</a>
  </header>
  <section class="fleet-map-layout">
    <aside class="fleet-map-sidebar">
      <div class="fleet-map-card">
        <h2>جست‌وجوی مکان</h2>
        <form id="fleetMapSearchForm" class="fleet-map-search">
          <label for="fleetMapQuery">نام خیابان، محله یا مکان</label>
          <div class="fleet-map-search-row">
            <input id="fleetMapQuery" type="search" maxlength="160" placeholder="مثلاً میدان ونک" autocomplete="off">
            <button class="button" type="submit">جست‌وجو</button>
          </div>
        </form>
        <div id="fleetMapSearchStatus" class="fleet-map-status" role="status">برای شروع، نام یک مکان را جست‌وجو کنید.</div>
        <div id="fleetMapResults" class="fleet-map-results"></div>
      </div>
      <div class="fleet-map-card">
        <h2>مسیر خودرو</h2>
        <p class="fleet-map-help">نقاط جست‌وجوشده را به ترتیب به مسیر اضافه کنید. مسیر فقط با پاسخ معتبر Valhalla نمایش داده می‌شود.</p>
        <label for="fleetMapProfile">نوع وسیله نقلیه</label>
        <select id="fleetMapProfile">
          <option value="auto">خودروی سواری</option>
          <option value="bus">مینی‌بوس / اتوبوس</option>
          <option value="truck">خودروی سنگین</option>
        </select>
        <ol id="fleetMapRouteStops" class="fleet-map-route-stops"></ol>
        <div class="fleet-map-actions">
          <button id="fleetMapCalculate" class="button" type="button" <?= $canRoute ? '' : 'disabled' ?>>محاسبه مسیر</button>
          <button id="fleetMapClear" class="button secondary" type="button">پاک‌کردن</button>
        </div>
        <div id="fleetMapRouteStatus" class="fleet-map-status" role="status"><?= $canRoute ? 'حداقل دو نقطه برای محاسبه مسیر لازم است.' : 'مجوز مشاهده مسیر برای حساب شما فعال نیست.' ?></div>
      </div>
      <div class="fleet-map-card fleet-map-privacy">
        <strong>انتخاب نقطه آزاد</strong>
        <p>کلیک روی نقشه فقط مختصات موقت را نشان می‌دهد. ذخیره نقطه جدید تا زمان نصب مرز پوشش معتبر و فعال‌شدن API ثبت نقطه غیرفعال است.</p>
        <div id="fleetMapCoordinates">هنوز نقطه‌ای انتخاب نشده است.</div>
      </div>
      <div class="fleet-map-attribution">© OpenStreetMap contributors · داده نقشه باید مطابق ODbL و با ذکر منبع استفاده شود.</div>
    </aside>
    <div class="fleet-map-canvas-wrap">
      <div id="fleetMapCanvas" aria-label="نقشه آفلاین ناوگان"></div>
      <div class="fleet-map-legend"><span><i class="fleet-map-legend-road"></i> معابر</span><span><i class="fleet-map-legend-area"></i> سطوح و ساختمان‌ها</span><span><i class="fleet-map-legend-point"></i> نقاط مکانی</span></div>
    </div>
  </section>
  <input type="hidden" id="fleetMapCsrf" value="<?= e($csrf) ?>">
  <input type="hidden" id="fleetMapCanRoute" value="<?= $canRoute ? '1' : '0' ?>">
</main>
<script type="module" src="assets/fleet-map.js"></script>
<?php render_footer(); ?>
