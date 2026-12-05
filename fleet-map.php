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
$canManagePins = user_can($user, 'fleet.destination.manage');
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
$mapFontsReady = is_file(__DIR__ . '/assets/fonts/noto-sans-arabic-arabic-400-normal.woff2')
    && is_file(__DIR__ . '/assets/fonts/noto-sans-arabic-arabic-700-normal.woff2')
    && is_file(__DIR__ . '/assets/fonts/noto-sans-arabic-latin-400-normal.woff2')
    && is_file(__DIR__ . '/assets/fonts/noto-sans-arabic-latin-700-normal.woff2')
    && is_file(__DIR__ . '/assets/fonts/OFL-1.1.txt');
$mapAssetsReady = is_file(__DIR__ . '/assets/vendor/maplibre-gl/maplibre-gl.mjs')
    && is_file(__DIR__ . '/assets/vendor/maplibre-gl/maplibre-gl-worker.mjs')
    && is_file(__DIR__ . '/assets/vendor/maplibre-gl/maplibre-gl-shared.mjs')
    && is_file(__DIR__ . '/assets/vendor/maplibre-gl/maplibre-gl.css');
render_header('نقشه آفلاین ناوگان', $user);
?>
<?php if ($mapAssetsReady): ?><link rel="stylesheet" href="assets/vendor/maplibre-gl/maplibre-gl.css"><?php endif; ?>
<link rel="stylesheet" href="assets/fleet-map.css">
<main class="fleet-map-page" dir="rtl">
  <header class="fleet-map-heading">
    <div>
      <span class="fleet-map-eyebrow">مدیریت ناوگان</span>
      <h1>نقشه آفلاین تهران و البرز</h1>
      <p>نقشه از کاشی‌های برداری سرویس داخلی بارگذاری می‌شود؛ هیچ tile یا منبع نقشه عمومی اینترنتی استفاده نمی‌شود.</p>
    </div>
    <a class="button secondary" href="fleet.php">بازگشت به ناوگان</a>
  </header>
  <?php if (!$mapAssetsReady): ?><div class="fleet-map-privacy" style="padding:12px;border:1px solid #d97706;border-radius:10px;margin-bottom:12px">فایل‌های محلی MapLibre هنوز نصب نشده‌اند. در پوشه ریشه مخزن، اسکریپت scripts/vendor-maplibre.sh یا scripts/vendor-maplibre.ps1 را اجرا و فایل‌های assets/vendor/maplibre-gl را همراه بسته منتشر کنید.</div><?php endif; ?>
  <?php if ($mapAssetsReady && !$mapFontsReady): ?><div class="fleet-map-privacy" style="padding:10px;border:1px solid #d97706;border-radius:10px;margin-bottom:12px">فونت محلی فارسی هنوز نصب نشده است؛ نقشه بدون برچسب‌های متنی نمایش داده می‌شود. برای فعال‌سازی، scripts/vendor-map-fonts.sh یا scripts/vendor-map-fonts.ps1 را اجرا کنید.</div><?php endif; ?>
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
      <?php if ($canManagePins): ?>
      <div class="fleet-map-card" id="fleetMapPinCard">
        <h2>ثبت مقصد روی نقشه</h2>
        <p class="fleet-map-help">ابتدا روی نقشه کلیک کنید تا نقطه انتخاب شود؛ ثبت فقط داخل مرز پوشش تأییدشده امکان‌پذیر است.</p>
        <label for="fleetMapPinCode">کد مقصد</label><input id="fleetMapPinCode" maxlength="40" placeholder="کد مقصد">
        <label for="fleetMapPinTitle">عنوان مقصد</label><input id="fleetMapPinTitle" maxlength="190" placeholder="نام محل">
        <label for="fleetMapPinType">نوع مقصد</label>
        <select id="fleetMapPinType"><option value="office">اداری</option><option value="city">شهری</option><option value="restricted">محدود</option><option value="other">سایر</option></select>
        <label for="fleetMapPinAddress">نشانی نمایشی</label><input id="fleetMapPinAddress" maxlength="500" placeholder="نشانی اختیاری">
        <label for="fleetMapPinNotes">یادداشت مقصد</label><textarea id="fleetMapPinNotes" rows="3" maxlength="2000" placeholder="توضیحات تکمیلی"></textarea>
        <label><input id="fleetMapPinRestricted" type="checkbox"> این مقصد محدود است و نیاز به مجوز راننده دارد</label>
        <div id="fleetMapCoordinates">هنوز نقطه‌ای انتخاب نشده است.</div>
        <button id="fleetMapSavePin" class="button" type="button" disabled>ثبت مقصد انتخاب‌شده</button>
        <div id="fleetMapPinStatus" class="fleet-map-status" role="status">هنوز نقطه‌ای روی نقشه انتخاب نشده است.</div>
      </div>
      <?php else: ?>
      <div class="fleet-map-card fleet-map-privacy">
        <strong>انتخاب نقطه آزاد</strong>
        <p>کلیک روی نقشه فقط مختصات موقت را نشان می‌دهد و ذخیره آن نیازمند مجوز مدیریت مقصدهاست.</p>
        <div id="fleetMapCoordinates">هنوز نقطه‌ای انتخاب نشده است.</div>
      </div>
      <?php endif; ?>
      <div class="fleet-map-attribution">© OpenStreetMap contributors · داده نقشه باید مطابق ODbL و با ذکر منبع استفاده شود.</div>
    </aside>
    <div class="fleet-map-canvas-wrap">
      <div id="fleetMapCanvas" aria-label="نقشه آفلاین ناوگان"></div>
      <div class="fleet-map-legend"><span><i class="fleet-map-legend-road"></i> معابر</span><span><i class="fleet-map-legend-area"></i> سطوح و ساختمان‌ها</span><span><i class="fleet-map-legend-point"></i> نقاط مکانی</span><span>مرز استان و شهرستان</span></div>
    </div>
  </section>
  <input type="hidden" id="fleetMapCsrf" value="<?= e($csrf) ?>">
  <input type="hidden" id="fleetMapCanRoute" value="<?= $canRoute ? '1' : '0' ?>">
  <input type="hidden" id="fleetMapCanPin" value="<?= $canManagePins ? '1' : '0' ?>">
  <input type="hidden" id="fleetMapFontsReady" value="<?= $mapFontsReady ? '1' : '0' ?>">
</main>
<?php if ($mapAssetsReady): ?><script type="module" src="assets/fleet-map.js"></script><?php endif; ?>
<?php render_footer(); ?>
