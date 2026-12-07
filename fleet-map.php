<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/render.php';
require_once __DIR__ . '/modules/fleet/FleetService.php';
require_once __DIR__ . '/modules/fleet/FleetGeoClient.php';

$user = require_login();
$canSearch = user_can_any($user, [
    'fleet.request.create', 'fleet.destination.view', 'fleet.destination.manage',
    'fleet.dispatch.view', 'fleet.mission.view',
    'fleet.executive_service.view', 'fleet.executive_service.manage',
]);
$canCreateRequest = user_can($user, 'fleet.request.create');
$canManagePins = user_can($user, 'fleet.destination.manage');
$canManageExec = user_can($user, 'fleet.executive_service.manage');
$pickHomeMode = $canManageExec && trim((string) ($_GET['mode'] ?? '')) === 'pick-home';
$canRoute = user_can_any($user, [
    'fleet.request.create', 'fleet.dispatch.view', 'fleet.mission.view',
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
$geoConfigured = fleet_geo_configured();
$vazirFontsReady = is_file(__DIR__ . '/assets/fonts/Vazirmatn-Regular.woff2')
    && is_file(__DIR__ . '/assets/fonts/Vazirmatn-Bold.woff2');
$vazirSemiReady = is_file(__DIR__ . '/assets/fonts/Vazirmatn-SemiBold.woff2');
$notoFontsReady = is_file(__DIR__ . '/assets/fonts/noto-sans-arabic-arabic-400-normal.woff2')
    && is_file(__DIR__ . '/assets/fonts/noto-sans-arabic-arabic-700-normal.woff2');
$mapFontsReady = $vazirFontsReady || $notoFontsReady;
$mapAssetsReady = is_file(__DIR__ . '/assets/vendor/maplibre-gl/maplibre-gl.mjs')
    && is_file(__DIR__ . '/assets/vendor/maplibre-gl/maplibre-gl-worker.mjs')
    && is_file(__DIR__ . '/assets/vendor/maplibre-gl/maplibre-gl.css');
$tileVerFile = __DIR__ . '/storage/fleet-offline/tile-cache/.version';
$tileVerRaw = is_file($tileVerFile) ? trim((string) @file_get_contents($tileVerFile)) : '';
$tileVer = preg_replace('/[^a-zA-Z0-9_-]/', '', $tileVerRaw) ?: 'v1';
$assetVer = (function_exists('app_version') ? rawurlencode(app_version()) : '1.64.0') . '-r10';
render_header('نقشه آفلاین و مسیریابی ناوگان', $user);
?>
<?php if ($mapAssetsReady): ?><link rel="stylesheet" href="assets/vendor/maplibre-gl/maplibre-gl.css?v=<?= e($assetVer) ?>"><?php endif; ?>
<link rel="stylesheet" href="assets/fleet-map.css?v=<?= e($assetVer) ?>">
<main class="fleet-map-page" dir="rtl">
  <header class="fleet-map-heading">
    <div>
      <span class="fleet-map-eyebrow">مدیریت ناوگان · نقشه برداری ۱۰۰٪ آفلاین</span>
      <h1>نقشه و مسیریابی تهران و البرز</h1>
      <p>شبکه کامل معابر و بزرگراه‌ها، محدوده مناطق شهرداری، طرح ترافیک و آلودگی هوا و اماکن عمومی برگزیده (مترو، حمل‌ونقل، درمان، دولتی و نظامی) — کاملاً آفلاین و بدون ارسال داده به اینترنت.</p>
    </div>
    <div class="fleet-map-top-actions">
      <?php if ($canCreateRequest): ?><a class="button" href="fleet.php?page=new-request">ثبت درخواست خودرو</a><?php endif; ?>
      <a class="button secondary" href="fleet.php">بازگشت به ناوگان</a>
    </div>
  </header>
  <?php $canManageSettings = user_can($user, 'fleet.settings.manage'); ?>
  <?php if (!$geoConfigured): ?>
    <div class="fleet-map-alert warn">سرویس نقشهٔ آفلاین هنوز فعال نیست. همچنان می‌توانید مکان‌های سازمانی ثبت‌شده را در پایین ببینید و درخواست خودرو را به‌صورت دستی ثبت کنید.<?php if ($canManageSettings): ?> برای نصب و فعال‌سازی یک‌کلیک به <a href="fleet.php?page=settings#offline-installer"><strong>تنظیمات ناوگان ← نصب بستهٔ نقشه آفلاین</strong></a> بروید.<?php endif; ?></div>
  <?php endif; ?>
  <?php if (!$mapAssetsReady): ?>
    <div class="fleet-map-alert warn">فایل‌های محلی نمایشگر نقشه (MapLibre) هنوز نصب نشده‌اند.<?php if ($canManageSettings): ?> فایل‌های دانلودشده را در <code>storage/fleet-offline/</code> قرار داده و از <a href="fleet.php?page=settings#offline-installer"><strong>تنظیمات ناوگان</strong></a> با یک کلیک نصب کنید.<?php else: ?> لطفاً با مدیر سامانه هماهنگ کنید.<?php endif; ?></div>
  <?php elseif (!$mapFontsReady): ?>
    <div class="fleet-map-alert info">فونت فارسی محلی برچسب نقشه (<code>Vazirmatn</code> / <code>Noto Sans Arabic</code>) یافت نشد؛ نقشه بدون برچسب متنی نمایش داده می‌شود.<?php if ($canManageSettings): ?> <a href="fleet.php?page=settings#offline-installer">نصب از تنظیمات ناوگان</a><?php endif; ?></div>
  <?php endif; ?>
  <section class="fleet-map-layout" id="fleetMapLayout">
    <aside class="fleet-map-sidebar">
      <div class="fleet-map-card">
        <h2>مقصدهای سازمانی ثبت‌شده</h2>
        <p class="fleet-map-help">انتخاب سریع مبدأ و مقصد از فهرست مقصدهای فعال ناوگان:</p>
        <input id="fleetMapDestFilter" type="search" maxlength="100" placeholder="فیلتر نام یا کد مقصد سازمانی...">
        <div id="fleetMapDestList" class="fleet-map-results fleet-map-dest-list"></div>
      </div>

      <div class="fleet-map-card">
        <h2>جست‌وجوی خیابان اصلی و مکان‌ها</h2>
        <form id="fleetMapSearchForm" class="fleet-map-search">
          <label for="fleetMapQuery">نام میدان، خیابان اصلی، محله یا مرکز مهم</label>
          <div class="fleet-map-search-row">
            <div class="fleet-map-search-input-wrap">
              <input id="fleetMapQuery" type="search" maxlength="160" placeholder="مثلاً انقلاب، میدان ونک، کرج..." autocomplete="off">
              <button id="fleetMapQueryClear" class="fleet-map-search-clear" type="button" aria-label="پاک‌کردن جست‌وجو" title="پاک‌کردن جست‌وجو" hidden>×</button>
            </div>
            <button class="button" type="submit" <?= $geoConfigured ? '' : 'disabled' ?>>جست‌وجو</button>
          </div>
        </form>
        <div id="fleetMapSearchStatus" class="fleet-map-status" role="status"><?= $geoConfigured ? 'حداقل دو حرف بنویسید تا نتایج به‌صورت زنده در فهرست و با پین مشکی روی نقشه نمایش داده شوند.' : 'برای جست‌وجوی OSM، سرویس مکانی باید فعال باشد.' ?></div>
        <div id="fleetMapResults" class="fleet-map-results"></div>
      </div>

      <div class="fleet-map-card">
        <h2>مسیر، مسافت و زمان سفر</h2>
        <p class="fleet-map-help">مبدأ، توقف‌های میانی (اختیاری) و مقصد را از جست‌وجو، فهرست بالا یا <strong>کلیک مستقیم روی نقشه</strong> انتخاب کنید و سپس «محاسبه مسیر و زمان» را بزنید.</p>
        <label for="fleetMapProfile">نوع وسیله نقلیه</label>
        <select id="fleetMapProfile">
          <option value="auto">خودروی سواری / ون</option>
          <option value="bus">مینی‌بوس / اتوبوس</option>
          <option value="truck">خودروی سنگین</option>
        </select>
        <label for="fleetMapPreference">اولویت مسیریابی</label>
        <select id="fleetMapPreference">
          <option value="shortest" selected>نزدیک‌ترین مسیر (کوتاه‌ترین از خیابان‌های مجاز)</option>
          <option value="fastest">سریع‌ترین مسیر (اولویت بزرگراه و معابر اصلی)</option>
        </select>
        <ol id="fleetMapRouteStops" class="fleet-map-route-stops"></ol>
        <div id="fleetMapMetrics" class="fleet-map-metrics" hidden>
          <div><span class="label">مسافت کل</span><strong id="fleetMapDistance">—</strong></div>
          <div><span class="label">زمان تقریبی</span><strong id="fleetMapDuration">—</strong></div>
        </div>
        <div class="fleet-map-actions">
          <button id="fleetMapCalculate" class="button" type="button" <?= ($canRoute && $geoConfigured) ? '' : 'disabled' ?>>محاسبه مسیر و زمان</button>
          <button id="fleetMapSwap" class="button secondary" type="button" title="جابه‌جایی مبدأ و مقصد">معکوس</button>
          <button id="fleetMapClear" class="button secondary" type="button">پاک‌کردن</button>
        </div>
        <?php if ($canCreateRequest): ?>
          <a id="fleetMapUseInRequest" class="button fleet-map-prefill-link" href="fleet.php?page=new-request" hidden>استفاده در فرم درخواست خودرو</a>
        <?php endif; ?>
        <div id="fleetMapRouteStatus" class="fleet-map-status" role="status"><?= $canRoute ? 'حداقل دو نقطه (مبدأ و مقصد) انتخاب کنید.' : 'مجوز محاسبه مسیر برای حساب شما فعال نیست.' ?></div>
      </div>

      <?php if ($pickHomeMode): ?>
      <div class="fleet-map-card fleet-map-home-card" id="fleetMapHomePinCard">
        <h2>ثبت محرمانهٔ منزل عضو سرویس مدیران</h2>
        <p class="fleet-map-help">این نقطه فقط به‌صورت <strong>خصوصی (<code>private</code>)</strong> ذخیره می‌شود، هرگز در جست‌وجوی عمومی نقشه دیده نمی‌شود و هندسهٔ مسیر آن در مسیریابی ماسک می‌گردد.</p>
        <label for="fleetMapHomeLabel">برچسب داخلی (اختیاری)</label>
        <input id="fleetMapHomeLabel" maxlength="190" placeholder="مثلاً منزل عضو شمال تهران">
        <label for="fleetMapHomeAddress">نشانی/نشانه داخلی (اختیاری)</label>
        <input id="fleetMapHomeAddress" maxlength="500" placeholder="توضیح کوتاه داخلی">
        <div id="fleetMapCoordinates" class="fleet-map-coords">برای انتخاب محل منزل، روی نقشه کلیک کنید.</div>
        <button id="fleetMapSaveHomePin" class="button" type="button" disabled>ثبت نقطه محرمانه و دریافت شناسه</button>
        <a id="fleetMapUseHomeLink" class="button fleet-map-prefill-link" href="fleet.php?page=executive-services" hidden>بازگشت و پرکردن شناسه منزل در سرویس مدیران</a>
        <div id="fleetMapHomePinStatus" class="fleet-map-status" role="status"><?= $geoConfigured ? 'ابتدا روی نقشه کلیک کنید.' : 'برای ثبت پین روی نقشه، سرویس مکانی باید فعال باشد؛ در غیر این صورت در فرم سرویس مدیران فیلد شناسه منزل را خالی بگذارید تا UUID محرمانه خودکار ساخته شود.' ?></div>
      </div>
      <?php elseif ($canManagePins): ?>
      <div class="fleet-map-card" id="fleetMapPinCard">
        <h2>ثبت مقصد سازمانی روی نقشه</h2>
        <p class="fleet-map-help">ابتدا روی نقشه کلیک کنید تا پین قرار گیرد؛ سپس کد و عنوان را ذخیره کنید.</p>
        <label for="fleetMapPinCode">کد مقصد (انگلیسی، مثلاً HQ-01)</label>
        <input id="fleetMapPinCode" maxlength="40" placeholder="HQ-01" dir="ltr" data-fa-digits="off">
        <label for="fleetMapPinTitle">عنوان مقصد</label>
        <input id="fleetMapPinTitle" maxlength="190" placeholder="نام محل یا ساختمان">
        <label for="fleetMapPinType">نوع مقصد</label>
        <select id="fleetMapPinType">
          <option value="office">اداری / سازمانی</option>
          <option value="city">شهری</option>
          <option value="restricted">محدود</option>
          <option value="other">سایر</option>
        </select>
        <label for="fleetMapPinAddress">توضیح نشانی (اختیاری)</label>
        <input id="fleetMapPinAddress" maxlength="500" placeholder="خیابان اصلی یا نشانه نزدیک">
        <label for="fleetMapPinNotes">یادداشت مقصد</label>
        <textarea id="fleetMapPinNotes" rows="2" maxlength="2000" placeholder="توضیحات تکمیلی"></textarea>
        <label class="fleet-map-check"><input id="fleetMapPinRestricted" type="checkbox"> مقصد محدود (نیازمند مجوز راننده)</label>
        <div id="fleetMapCoordinates" class="fleet-map-coords">هنوز نقطه‌ای روی نقشه انتخاب نشده است.</div>
        <button id="fleetMapSavePin" class="button" type="button" disabled>ثبت مقصد انتخاب‌شده</button>
        <div id="fleetMapPinStatus" class="fleet-map-status" role="status">برای انتخاب نقطه، روی نقشه کلیک کنید.</div>
        <div id="fleetMapPinRetryWrap"></div>
      </div>
      <?php else: ?>
      <div class="fleet-map-card fleet-map-privacy">
        <strong>مشاهده مختصات نقطه</strong>
        <p>کلیک روی نقشه مختصات موقت را نمایش می‌دهد؛ ثبت مقصد جدید نیازمند مجوز مدیریت مقصدهاست.</p>
        <div id="fleetMapCoordinates" class="fleet-map-coords">هنوز نقطه‌ای انتخاب نشده است.</div>
      </div>
      <?php endif; ?>
      <div class="fleet-map-attribution">© OpenStreetMap contributors (ODbL) · بدون ارسال داده به اینترنت · ترافیک زنده محاسبه نمی‌شود.</div>
    </aside>
    <div class="fleet-map-canvas-wrap" id="fleetMapCanvasWrap">
      <?php if ($mapAssetsReady && $geoConfigured): ?>
      <div class="fleet-map-toolbar" role="toolbar" aria-label="ابزارهای نقشه">
        <button id="fleetMapToggleSidebar" class="fleet-map-tool-btn" type="button" title="جمع‌کردن یا نمایش ستون کناری">نمای عریض</button>
        <button id="fleetMapLayersBtn" class="fleet-map-tool-btn" type="button" aria-expanded="false" aria-controls="fleetMapLayersPanel">لایه‌ها و طرح‌ها</button>
        <button id="fleetMapThemeBtn" class="fleet-map-tool-btn" type="button" title="تغییر نمای روز و شب نقشه">نمای شب</button>
        <span class="fleet-map-tool-sep" aria-hidden="true"></span>
        <button id="fleetMapJumpTehran" class="fleet-map-tool-btn fleet-map-jump-btn" type="button">تهران</button>
        <button id="fleetMapJumpKaraj" class="fleet-map-tool-btn fleet-map-jump-btn" type="button">کرج</button>
      </div>
      <div id="fleetMapLayersPanel" class="fleet-map-layers-panel" hidden>
        <div class="fleet-map-layers-head">
          <strong>لایه‌های نقشه</strong>
          <button id="fleetMapLayersClose" type="button" class="fleet-map-layers-close" aria-label="بستن">×</button>
        </div>
        <div class="fleet-map-layers-group">محدوده‌ها و طرح‌های شهری</div>
        <label class="fleet-map-layer-opt"><input type="checkbox" data-layer-toggle="districts" checked><span class="swatch sw-district"></span><span>محدوده مناطق شهرداری</span></label>
        <label class="fleet-map-layer-opt"><input type="checkbox" data-layer-toggle="zone_traffic"><span class="swatch sw-traffic"></span><span>محدوده طرح ترافیک تهران</span></label>
        <label class="fleet-map-layer-opt"><input type="checkbox" data-layer-toggle="zone_pollution"><span class="swatch sw-pollution"></span><span>طرح کنترل آلودگی هوا</span></label>
        <div class="fleet-map-layers-group">اماکن عمومی برگزیده</div>
        <label class="fleet-map-layer-opt"><input type="checkbox" data-layer-toggle="metro" checked><span class="swatch sw-metro"></span><span>خطوط و ایستگاه‌های مترو</span></label>
        <label class="fleet-map-layer-opt"><input type="checkbox" data-layer-toggle="transit" checked><span class="swatch sw-transit"></span><span>اتوبوس، تاکسی و پایانه‌ها</span></label>
        <label class="fleet-map-layer-opt"><input type="checkbox" data-layer-toggle="medical" checked><span class="swatch sw-medical"></span><span>مراکز درمانی و بیمارستان‌ها</span></label>
        <label class="fleet-map-layer-opt"><input type="checkbox" data-layer-toggle="government" checked><span class="swatch sw-gov"></span><span>اماکن دولتی و عمومی</span></label>
        <label class="fleet-map-layer-opt"><input type="checkbox" data-layer-toggle="military" checked><span class="swatch sw-military"></span><span>مراکز نظامی و انتظامی</span></label>
        <div class="fleet-map-layers-group">ظاهر نقشه</div>
        <label class="fleet-map-layer-opt"><input type="checkbox" data-layer-toggle="buildings3d"><span class="swatch sw-bldg"></span><span>ساختمان‌های سه‌بعدی (زوم بالا)</span></label>
        <?php if ($canManageSettings): ?>
        <div class="fleet-map-layers-foot">
          <button id="fleetMapClearCacheBtn" type="button" class="fleet-map-cache-btn">پاک‌سازی کش کاشی‌ها</button>
          <span id="fleetMapCacheStatus" class="fleet-map-cache-status"></span>
        </div>
        <?php endif; ?>
      </div>
      <div id="fleetMapZoneBanner" class="fleet-map-zone-banner" hidden></div>
      <button id="fleetMapCoordPill" class="fleet-map-coord-pill" type="button" title="برای کپی مختصات کلیک کنید" dir="ltr" data-fa-digits="off">35.6892, 51.3890 · z11</button>
      <?php endif; ?>
      <div id="fleetMapCanvas" aria-label="نقشه آفلاین ناوگان">
        <?php if (!$mapAssetsReady || !$geoConfigured): ?>
          <div class="fleet-map-empty-canvas">
            <strong>نمایشگر برداری آفلاین آماده پیکربندی است</strong>
            <p><?= !$geoConfigured ? 'سرویس مکانی غیرفعال است؛ همچنان می‌توانید از لیست مقصدهای سازمانی در ستون کناری مبدأ و مقصد را انتخاب کرده و مستقیم به فرم درخواست خودرو بروید.' : 'فایل‌های MapLibre را از تنظیمات ناوگان ← نصب بستهٔ نقشه آفلاین نصب کنید.' ?></p>
          </div>
        <?php endif; ?>
      </div>
      <div class="fleet-map-legend">
        <span><i class="fleet-map-legend-origin"></i> مبدأ</span>
        <span><i class="fleet-map-legend-wp"></i> توقف میانی</span>
        <span><i class="fleet-map-legend-dest"></i> مقصد</span>
        <span><i class="fleet-map-legend-search"></i> نتیجه جست‌وجو</span>
        <span><i class="fleet-map-legend-hwy"></i> بزرگراه</span>
        <span><i class="fleet-map-legend-primary"></i> خیابان اصلی</span>
        <span><i class="fleet-map-legend-park"></i> فضای سبز</span>
        <span><i class="fleet-map-legend-med"></i> درمانی</span>
        <span><i class="fleet-map-legend-dist"></i> مرز منطقه</span>
        <span><i class="fleet-map-legend-tz"></i> طرح ترافیک</span>
        <span><i class="fleet-map-legend-pz"></i> آلودگی هوا</span>
      </div>
    </div>
  </section>
  <input type="hidden" id="fleetMapCsrf" value="<?= e($csrf) ?>">
  <input type="hidden" id="fleetMapCanRoute" value="<?= $canRoute ? '1' : '0' ?>">
  <input type="hidden" id="fleetMapCanPin" value="<?= $canManagePins ? '1' : '0' ?>">
  <input type="hidden" id="fleetMapPickHome" value="<?= $pickHomeMode ? '1' : '0' ?>">
  <input type="hidden" id="fleetMapCanCreateReq" value="<?= $canCreateRequest ? '1' : '0' ?>">
  <input type="hidden" id="fleetMapCanManageSettings" value="<?= $canManageSettings ? '1' : '0' ?>">
  <input type="hidden" id="fleetMapGeoConfigured" value="<?= $geoConfigured ? '1' : '0' ?>">
  <input type="hidden" id="fleetMapAssetsReady" value="<?= $mapAssetsReady ? '1' : '0' ?>">
  <input type="hidden" id="fleetMapFontsReady" value="<?= $mapFontsReady ? '1' : '0' ?>">
  <input type="hidden" id="fleetMapVazirReady" value="<?= $vazirFontsReady ? '1' : '0' ?>">
  <input type="hidden" id="fleetMapVazirSemiReady" value="<?= $vazirSemiReady ? '1' : '0' ?>">
  <input type="hidden" id="fleetMapNotoReady" value="<?= $notoFontsReady ? '1' : '0' ?>">
  <input type="hidden" id="fleetMapTileVer" value="<?= e($tileVer) ?>">
</main>
<script type="module" src="assets/fleet-map.js?v=<?= e($assetVer) ?>"></script>
<?php render_footer(); ?>
