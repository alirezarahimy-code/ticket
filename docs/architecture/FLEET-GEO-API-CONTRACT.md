# قرارداد سرویس مکانی داخلی ناوگان

وضعیت: کلاینت PHP، درگاه هم‌مبدأ، پایه API PostGIS/Valhalla، pipeline اولیه ورود OSM و endpoint کاشی MVT در شاخه ثبت شده‌اند؛ نصب و آزمون واقعی سرویس هنوز انجام نشده است.

## 1. اجزای تحویل‌شده

- modules/fleet/FleetGeoClient.php: کلاینت HTTPS سمت سرور، امضای HMAC، اعتبارسنجی geo_ref و محدودیت timeout/response.
- fleet-map-api.php: درگاه JSON پشت نشست سامانه، کنترل مجوز و CSRF.
- config.sample.php: نمونه تنظیمات fleet_geo. مقادیر واقعی فقط در config.php محلی نصب مقصد قرار می‌گیرند.
- مرورگر مستقیماً به سرویس مکانی وصل نمی‌شود؛ فقط با endpoint هم‌مبدأ سامانه PHP ارتباط می‌گیرد.

## 2. تنظیمات

~~~php
'fleet_geo' => [
    'enabled' => true,
    'base_url' => 'https://fleet-geo.internal',
    'hmac_secret' => 'GENERATE_AT_LEAST_32_RANDOM_BYTES',
    'connect_timeout' => 2,
    'timeout' => 8,
],
~~~

- فقط HTTPS مجاز است؛ گواهی TLS باید با CA مورد اعتماد سیستم‌عامل/PHP اعتبارسنجی شود.
- redirect دنبال نمی‌شود.
- کلید HMAC در مرورگر، مخزن Git، گزارش یا لاگ قرار نمی‌گیرد.
- تولید کلید نمونه: `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`. مقدار خروجی فقط در config.php سرور سامانه و secret store سرویس مکانی قرار گیرد.
- نصب تازه، بخش fleet_geo را به‌صورت خاموش در config.php می‌سازد. در نصب موجود، نبود این کلیدها به معنی خاموش‌بودن سرویس است؛ برای فعال‌سازی، بخش fleet_geo را دستی و با مقادیر محیط مقصد به config.php اضافه کنید.
- برای هر درخواست، زمان Unix، nonce تصادفی ۱۶ بایتی و امضای HMAC-SHA256 ارسال می‌شود.
- سمت سرویس، اختلاف ساعت حداکثر ۶۰ ثانیه و یکتایی nonce باید اتمیک کنترل شود. nonceهای پذیرفته‌شده حداقل ۱۲۰ ثانیه نگهداری شوند.

## 3. امضای درخواست

هدرها:
- X-Fleet-Timestamp: زمان Unix بر حسب ثانیه.
- X-Fleet-Nonce: ۳۲ رقم hex.
- X-Fleet-Signature: امضای hex با HMAC-SHA256.
- Accept: application/json
- Content-Type: application/json; charset=utf-8

رشته canonical دقیقاً با newline ساخته می‌شود:

~~~text
timestamp
nonce
HTTP_METHOD
request-target
sha256(raw-body)
~~~

request-target مسیر و query دقیق ارسال‌شده، بدون scheme/host است. برای GET بدنه خالی است. برای POST باید همان بایت‌های JSON دریافتی hash شوند؛ parse و serialize مجدد پیش از بررسی امضا مجاز نیست.

امضا برابر hex(HMAC-SHA256(canonical, shared_secret)) است. سرویس باید مقایسه امضا را constant-time انجام دهد، nonce را در storage مشترک و اتمیک ثبت کند و درخواست تکراری را رد کند. کلید نامعتبر، timestamp خارج بازه یا nonce تکراری باید پاسخ 401/replay بدهد.

## 4. APIهای سرویس مکانی

### جست‌وجوی مکان

GET /internal/fleet/v1/places/search?q=<urlencoded>&limit=20

محدودیت‌ها: عبارت ۱ تا ۱۶۰ نویسه، حداکثر ۲۵ نتیجه.

نمونه پاسخ:

~~~json
{
  "items": [
    {
      "geo_ref": "550e8400-e29b-41d4-a716-446655440000",
      "label": "نمونه مقصد سازمانی",
      "kind": "organization",
      "display_address": "تهران، ..."
    }
  ],
  "data_version": "tehran-alborz-2026-01"
}
~~~

هر نتیجه باید geo_ref پایدار و یکتا داشته باشد. داده خام مختصات نباید در پاسخ جست‌وجوی عمومی به مرورگر برگردد.

### Resolve

POST /internal/fleet/v1/places/resolve

درخواست:

~~~json
{
  "geo_refs": [
    "550e8400-e29b-41d4-a716-446655440000"
  ]
}
~~~

پاسخ داخلی برای مصرف PHP:

~~~json
{
  "items": [
    {
      "geo_ref": "550e8400-e29b-41d4-a716-446655440000",
      "latitude": 35.7,
      "longitude": 51.4,
      "label": "نمونه مقصد سازمانی"
    }
  ],
  "data_version": "tehran-alborz-2026-01"
}
~~~

مختصات فقط بین PHP و سرویس مکانی/موتور مسیریابی ردوبدل می‌شود؛ در MariaDB عملیاتی ذخیره یا به کاربر نهایی ارسال نمی‌شود.

### مسیر خودرو

POST /internal/fleet/v1/route/vehicle

درخواست:

~~~json
{
  "geo_refs": [
    "550e8400-e29b-41d4-a716-446655440000",
    "550e8400-e29b-41d4-a716-446655440001"
  ],
  "profile": "auto"
}
~~~

پروفایل‌های فعلی: auto، bus، truck. سرویس باید تعداد نقاط را حداکثر ۱۲ و شناسه‌ها را معتبر بداند، آن‌ها را در PostGIS resolve کند و به Valhalla بدهد. تکرار geo_ref در فهرست مجاز است؛ مسیر رفت‌وبرگشت ممکن است از یک نقطه عبور مجدد داشته باشد و ترتیب ورودی باید حفظ شود.

درخواست Valhalla باید با آرایه locations شامل lat/lon مرتب، costing برابر پروفایل، units=kilometers و directions_type=maneuvers ساخته شود. خروجی Valhalla در قالب trip است: summary.length بر حسب کیلومتر به distance_m تبدیل می‌شود، summary.time همان duration_s است و برای هر leg، summary.length/time و shape به ساختار نرمال‌شده بالا تبدیل می‌شوند. در خروجی Valhalla، n نقطه توقف از نوع break برابر n-1 leg ایجاد می‌کند؛ سرویس wrapper باید این تطابق را پیش از پاسخ بررسی کند. مرجع: https://valhalla.github.io/valhalla/api/route/api-reference/.

پاسخ مورد انتظار:

~~~json
{
  "status": "ok",
  "distance_m": 12400,
  "duration_s": 1800,
  "legs": [
    {
      "distance_m": 12400,
      "duration_s": 1800,
      "shape": "encoded-polyline",
      "maneuvers": []
    }
  ],
  "data_version": "tehran-alborz-2026-01",
  "traffic_live": false
}
~~~

زمان صرفاً تخمین مبتنی بر داده شبکه راه و costing موتور است؛ نباید به‌عنوان ترافیک زنده معرفی شود. مسیر ناممکن باید پاسخ دامنه‌ای روشن بدهد، نه خط مستقیم یا زمان ساختگی.


### کاشی برداری نقشه

GET /internal/fleet/v1/tiles/{z}/{x}/{y}.pbf

- خروجی Mapbox Vector Tile از PostGIS و جداول واردشده با prefix برابر fleet_osm است.
- لایه‌ها: roads، areas، points و boundaries؛ ویژگی‌های اصلی راه، کاربری/ساختمان، POI و مرزهای اداری admin_levelهای 4/6/8 در tile قرار می‌گیرند. تمام هندسه‌ها به coverage فعال تهران/البرز clip می‌شوند.
- zoom مجاز ۰ تا ۱۸ است؛ x و y باید در محدوده همان zoom باشند.
- پاسخ حداکثر ۲ MB است و با Content-Type برابر application/vnd.mapbox-vector-tile برمی‌گردد.
- این endpoint فقط داده OSM را منتشر می‌کند؛ نقاط منزل و داده سازمانی خصوصی وارد tile عمومی نمی‌شوند.
- احراز هویت HMAC و nonce برای هر درخواست همچنان اجباری است؛ rate limit کاشی جداگانه با پیش‌فرض ۹۰۰ درخواست در دقیقه تنظیم می‌شود.

## 5. درگاه سامانه PHP

fleet-map-api.php از نشست موجود سامانه استفاده می‌کند و مجوزهای زیر را می‌پذیرد: fleet.request.create، fleet.destination.view، fleet.dispatch.view، fleet.mission.view، fleet.executive_service.view و fleet.executive_service.manage.

- GET fleet-map-api.php?action=search&q=...
- POST fleet-map-api.php?action=route
- GET fleet-map-api.php?action=tile&z={z}&x={x}&y={y} (کاشی MVT با نشست سامانه و کنترل مجوز)

Resolve فقط ارتباط داخلی PHP با Geo service است و از درگاه مرورگر ارائه نمی‌شود تا مختصات خام نقاط به کاربران عادی افشا نشود. جست‌وجوی PHP نتایج عمومی OSM و نیز geo_refهای مقصد سازمانی فعال را عبور می‌دهد؛ نقاطی که در PostGIS با visibility=private علامت خورده‌اند (از جمله نقاط منزل) حتی اگر به‌صورت OSM یا داده سازمانی باشند، در جست‌وجو نمایش داده نمی‌شوند. محاسبه مسیر برای کاربران دارای مجوز dispatch یا mission روی مقصدهای فعال ثبت‌شده مجاز است. برای مسیر سرویس مدیران، مجوز مشاهده یا مدیریت سرویس مدیران به‌تنهایی مجوز route محسوب می‌شود؛ در این حالت برای مسیر دارای نقطه منزل، فیلد service_id باید ارسال شود و فقط geo_ref منزل اعضای فعال همان سرویس فعال (با اعتبار پایان‌نیافته) پذیرفته می‌شود؛ استفاده از نقاط منزل سرویس دیگر رد می‌شود. این شناسه‌های منزل از endpoint جست‌وجوی عمومی مقصدها بازگردانده نمی‌شوند. برای POST، هدر X-CSRF-TOKEN با توکن نشست الزامی است. درخواست GET کاشی از نشست سامانه استفاده می‌کند و فقط لایه‌های OSM را می‌خواند؛ داده‌های منزل و داده‌های خصوصی سازمانی در MVT قرار نمی‌گیرند. درخواست POST باید JSON باشد. بدنه حداکثر ۱۶ KiB است. پاسخ upstream هنگام دریافت در سقف ۲ MB متوقف می‌شود. پاسخ‌ها Cache-Control: no-store دارند. endpoint خطاهای داخلی سرویس را به مرورگر افشا نمی‌کند. محدودیت نرخ search/route فعلی ۴۰ درخواست در دقیقه برای هر IP و عملیات است؛ tile به‌دلیل بارگذاری چندکاشی، سقف جداگانه ۹۰۰ درخواست در دقیقه دارد.

## 6. الزامات پیاده‌سازی سرویس سمت نقشه

1. سرویس جداگانه باید روی شبکه داخلی نصب شود و هیچ endpoint آن از اینترنت عمومی قابل دسترس نباشد.
2. احراز هویت HMAC مطابق بخش ۳، rate limit بر اساس شناسه سرویس و ثبت audit فنی اجرا شود.
3. PostGIS مرجع یگانه geo_ref، مختصات، جست‌وجو و داده‌های سازمانی است.
4. Valhalla فقط موتور مسیریابی است؛ API باید نسخه داده و وضعیت خطا را برگرداند.
5. پاسخ‌ها schema-version داشته باشند؛ حداکثر اندازه پاسخ و تعداد توقف‌ها محدود باشد.
6. مسیرهای دارای مختصات خارج محدوده داده، نقطه ناموجود یا اتصال شبکه ناممکن باید صریحاً رد شوند.
7. tile، glyph، font، sprite و style نمایشگر باید داخلی باشند؛ هیچ fallback اینترنتی مجاز نیست.

## 7. مواردی که هنوز اجرا نشده‌اند

- نصب واقعی PostgreSQL/PostGIS و اجرای schema روی نسخه هدف.
- اجرای pipeline روی PBF واقعی، بررسی relationهای دقیق تهران/البرز، تأیید مساحت و QA داده‌های واردشده.
- اجرای scriptهای vendor برای MapLibre و Noto Sans Arabic و آزمون رندر فارسی در مرورگر بدون اینترنت.
- ساخت graph واقعی Valhalla و آزمون routeهای چندتوقفی، مسیر ناممکن، محدودیت وسیله نقلیه و تطابق نسخه graph با PBF.
- آزمون end-to-end جست‌وجو، resolve، ثبت pin، انتشار/بازیابی pin، MVT و route در staging.
- اجرای runnerهای PHP/JS/Bash و آزمون امنیت HMAC، replay، rate-limit، CSRF و privacy.
- تست گواهی CA داخلی، بار tile، latency و آزمون عملیاتی در شبکه مقصد.

وجود کد کلاینت، API و UI به‌تنهایی به معنی نصب یا تأیید runtime سرویس نقشه نیست.


## Resolve عمومی برای رابط نقشه

برای نمایش نتیجه جست‌وجوی عمومی در مرورگر، مسیر `POST /internal/fleet/v1/places/resolve-public` اضافه شده است. این مسیر فقط رکوردهای فعال با `visibility='public'` و منبع `osm:%` یا `org:destination:%` را برمی‌گرداند. نقاط منزل حتی در صورت دانستن UUID از این مسیر resolve نمی‌شوند. لایه PHP سامانه ابتدا مقصد فعال را در MariaDB بررسی می‌کند و سپس برای سایر refs از resolve عمومی استفاده می‌کند. مسیر خودرو نیز همین اعتبارسنجی عمومی را پیش از پذیرش OSM refs انجام می‌دهد؛ home refs همچنان فقط با service_id و عضویت معتبر همان سرویس پذیرفته می‌شوند.


## ایجاد مقصد با کلیک روی نقشه

ثبت نقطه از مرورگر فقط از مسیر PHP احراز هویت‌شده و دارای CSRF مجاز است. PHP مجوز fleet.destination.manage را بررسی می‌کند. سرویس مکانی ابتدا مختصات را با ST_Covers روی polygon فعال با کد دقیق `tehran-alborz-v1` می‌سنجد؛ فعال بودن coverage دیگری جایگزین این محدوده عملیاتی نیست و نبود آن با خطای کنترل‌شده رد می‌شود. نقطه با visibility خصوصی و source_id موقت ساخته می‌شود. فقط پس از درج موفق مقصد در MariaDB، publish-pin آن را با source_id سازمانی و visibility عمومی منتشر می‌کند. در صورت شکست درج MariaDB، discard-pin نقطه pending را غیرفعال می‌کند. نقاط pending/private هرگز در جست‌وجوی عمومی یا MVT منتشر نمی‌شوند.

در صورت شکست موقت publish پس از ثبت MariaDB، لایه PHP می‌تواند با action=republish و پس از تأیید فعال‌بودن geo_ref در fleet_destinations، انتشار را idempotent تکرار کند؛ نقطه تا زمان موفقیت همچنان private است.

تمام مسیرهای OSM place import، search، resolve-public، route resolution و MVT tile به coverage فعال `tehran-alborz-v1` محدودند. خطوط و سطوح عبوری در MVT با هندسه coverage clip می‌شوند؛ نقاط بیرون coverage در tile منتشر نمی‌شوند. نبود coverage، import و tile را fail-closed متوقف می‌کند.


runner فقط‌خواندنی پس از import داده: `bash tests/fleet/run-geo-staging-check.sh`. این runner فقط دیتابیس staging با پسوند `_fleet_geo_stage` را می‌پذیرد و coverage، مرز استان، داده عمومی خارج coverage، privacy خانه‌ها و MVT را بررسی می‌کند.

جست‌وجو علاوه بر نام مکان و خیابان، node و polygonهای دارای تگ‌های نشانی OSM (خیابان، شماره پلاک، مکان، محله، منطقه، شهر و کدپستی) را نیز ایندکس می‌کند. این قابلیت geocoder شماره پلاک کامل یا interpolation نیست؛ فقط نشانی‌هایی را می‌یابد که در داده OSM ثبت شده باشند.
