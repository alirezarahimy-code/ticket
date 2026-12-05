# سرویس مکانی داخلی ناوگان

این پوشه پایه اجرایی سرویس مستقل مکانی است؛ این سرویس هنوز نصب یا به محیط عملیاتی متصل نشده است. آن را فقط در شبکه خصوصی و پشت firewall اجرا کنید. هیچ route عمومی اینترنتی برای آن تعریف نکنید.

## اجزا

- `public/index.php`: API داخلی PHP بدون Composer یا framework.
- `public/.htaccess`: rewrite مسیرهای API به front controller برای Apache؛ در Nginx باید معادل `try_files $uri /index.php?$query_string;` فقط در virtual host خصوصی تنظیم شود.
- `sql/001-fleet-geo.sql`: schema مرجع PostGIS شامل مکان‌ها، polygon پوشش فعال تهران/البرز، nonce replay protection و شمارنده نرخ.
- `sql/002-import-osm-places.sql`: ساخت فهرست جست‌وجوی مکان‌ها و خیابان‌های نام‌دار پس از import با osm2pgsql.
- `import/import-osm-tehran-alborz.sh`: دریافت PBF ایران، برش با polygon مصوب تهران/البرز، import اولیه به PostGIS و اجرای SQL مکان‌ها.
- `import/import-organization-places.php`: ورود مقصدهای سازمانی و نقاط منزل از CSV با حفظ `geo_ref` موجود در MariaDB.
- `import/build-valhalla-graph.sh`: ساخت graph نسخه‌دار Valhalla از همان PBF بریده‌شده‌ای که به PostGIS وارد شده است.
- `import/organization-places.template.csv`: قالب CSV نقاط سازمانی.
- PostGIS مرجع یگانه geo_ref و مختصات است.
- Valhalla باید فقط روی loopback یا شبکه خصوصی قابل دسترسی باشد.

## متغیرهای محیطی

- `FLEET_GEO_PG_DSN`: مانند `pgsql:host=127.0.0.1;port=5432;dbname=fleet_geo`
- `FLEET_GEO_PG_USER`
- `FLEET_GEO_PG_PASSWORD`
- `FLEET_GEO_HMAC_SECRET`: دقیقاً همان secret تنظیم‌شده در config.php سامانه؛ حداقل ۳۲ بایت.
- `FLEET_GEO_VALHALLA_URL`: مانند `http://127.0.0.1:8002`
- `FLEET_GEO_DATA_VERSION`: شناسه نسخه import داده.
- `FLEET_GEO_MAX_CLOCK_SKEW`: اختیاری، پیش‌فرض ۶۰ ثانیه.
- `FLEET_GEO_RATE_LIMIT`: اختیاری، پیش‌فرض ۱۲۰ درخواست در دقیقه برای هر شناسه کلاینت.
- `FLEET_GEO_TILE_RATE_LIMIT`: اختیاری، پیش‌فرض ۹۰۰ درخواست کاشی در دقیقه؛ حداکثر ۱۸۰۰.

PHP باید افزونه‌های PDO_PGSQL، cURL، JSON و mbstring را داشته باشد. برای endpoint کاشی، جداول `fleet_osm_point`، `fleet_osm_line` و `fleet_osm_polygon` نیز باید موجود باشند. وب‌سرور باید document root را فقط روی پوشه public قرار دهد. فایل‌های SQL و مستندات نباید از وب قابل دریافت باشند.

## نصب پایه

1. یک دیتابیس PostgreSQL مستقل با PostGIS 3.0 یا جدیدتر بسازید؛ endpoint کاشی از ST_TileEnvelope و ST_AsMVT استفاده می‌کند.
2. PostGIS و SQL این پوشه را اجرا کنید.
3. متغیرهای محیطی را در secret store سرویس تنظیم کنید؛ secret را در Git یا فایل قابل دانلود قرار ندهید.
4. graph مسیریابی را با `bash geo-service/import/build-valhalla-graph.sh` بسازید؛ این مرحله ابزارهای `valhalla_build_config`، `valhalla_build_timezones`، `valhalla_build_admins`، `valhalla_build_tiles` و `valhalla_build_extract` را لازم دارد. دیتابیس admin از PBF کامل ایران ساخته می‌شود تا مرزهای استان/کشور حفظ شوند؛ graph از همان PBF برش‌خورده PostGIS ساخته می‌شود.
5. سرویس را با `valhalla_service /path/to/valhalla.json 1` روی loopback اجرا کنید و `FLEET_GEO_VALHALLA_URL=http://127.0.0.1:8002` قرار دهید. دسترسی مستقیم به پورت Valhalla را به شبکه عمومی باز نکنید.
6. سرویس PHP را با TLS معتبر داخلی، محدودیت دسترسی شبکه و document root پوشه public بالا بیاورید. در Apache، mod_rewrite و AllowOverride برای این پوشه فعال باشد؛ در Nginx، rewrite معادل را فقط در server block داخلی تنظیم کنید.
7. ابتدا با داده آزمایشی محدود، جست‌وجو، resolve، replay، tile و route را آزمایش کنید.

## قرارداد

- `GET /internal/fleet/v1/places/search?q=...&limit=20`
- `POST /internal/fleet/v1/places/resolve`
- `POST /internal/fleet/v1/places/resolve-public` (فقط مکان‌های فعال عمومی OSM و مقصد سازمانی؛ نقاط منزل خصوصی را برنمی‌گرداند)
- `POST /internal/fleet/v1/places/pin`, `publish-pin`, `discard-pin` (ایجاد موقت، انتشار پس از ثبت MariaDB یا پاک‌سازی نقطه مقصد؛ فقط داخل coverage polygon)
- `POST /internal/fleet/v1/route/vehicle`
- `GET /internal/fleet/v1/tiles/{z}/{x}/{y}.pbf` (کاشی برداری MVT از لایه‌های OSM؛ zoom صفر تا ۱۸)

امضای HMAC دقیقاً مطابق `docs/architecture/FLEET-GEO-API-CONTRACT.md` است. timestamp باید در بازه مجاز باشد؛ nonce با درج اتمیک در PostgreSQL فقط یک‌بار پذیرفته می‌شود. بدنه خام پیش از JSON decode امضا می‌شود.

## ورود داده نقشه پایه

1. یک دیتابیس staging خالی و جدا از production بسازید که نام آن به `_fleet_geo_stage` ختم شود (هر دو importer این پسوند را اجباری می‌کنند) و PostGIS را با `sql/001-fleet-geo.sql` فعال کنید.
2. GDAL 3.1 یا جدیدتر با ogr2ogr، osmium-tool، Python 3 و بسته‌های shapely و pyproj را روی ماشین import نصب کنید. فایل polygon به‌صورت خودکار از مرزهای واقعی boundary=administrative و admin_level=4 در همان PBF ایران ساخته می‌شود؛ حاشیه ۲ کیلومتر و metadata شامل relation id و checksum ثبت می‌شود. اگر دو استان دقیقاً پیدا نشوند یا مساحت غیرمنطقی باشد، اسکریپت متوقف می‌شود؛ مستطیل یا مختصات حدسی تولید نمی‌شود.
3. `PGDATABASE`، `PGHOST` و `PGUSER` را تنظیم کنید. اعتبارنامه PostgreSQL را با `.pgpass` یا روش امن libpq بدهید؛ رمز را در خط فرمان ننویسید. هر دو importer در این شاخه فقط روی دیتابیس دارای پسوند `_fleet_geo_stage` اجرا می‌شوند و برای دیتابیس عملیاتی عمداً متوقف خواهند شد.
4. روی دیتابیس staging خالی اجرا کنید: `bash geo-service/import/import-osm-tehran-alborz.sh`. فایل‌های tehran-alborz-buffer.poly، tehran-alborz-buffer.geojson و metadata/checksum آن‌ها در پوشه data ذخیره می‌شوند؛ polygon نیز در fleet_geo_coverage با coverage_code نسخه‌دار ثبت می‌شود.
5. اسکریپت PBF ایران را از Geofabrik دریافت می‌کند، مرز دو استان را از multipolygonهای admin_level=4 همان PBF استخراج می‌کند، checksum و metadata نگه می‌دارد، با polygon برش می‌دهد، با `osm2pgsql --hstore-all` جداول `fleet_osm_*` را می‌سازد و سپس خیابان‌های نام‌دار و POIهای نام‌دار را در `fleet_geo_places` ثبت می‌کند.
6. این اسکریپت import اولیه است و عمداً اگر جداول `fleet_osm_*` از قبل باشند متوقف می‌شود. برای نسخه داده جدید، دیتابیس staging جدید بسازید؛ داده موجود را درجا حذف یا overwrite نکنید.
7. داده مقصدهای سازمانی و نقاط منزل که `geo_ref` آن‌ها از MariaDB آمده، باید با همان UUID و مختصات تأییدشده در CSV وارد شوند؛ importer پیش از هر ردیف وجود coverage فعال را بررسی می‌کند و مختصات خارج polygon عملیاتی تهران/البرز را رد می‌کند: `php geo-service/import/import-organization-places.php /path/to/approved-places.csv`
   قالب CSV در `geo-service/import/organization-places.template.csv` است. ستون kind باید برای مقصد عمومی `destination` و برای منزل مدیر `home` باشد. نقاط home در PostGIS با visibility=private ذخیره می‌شوند و endpoint جست‌وجو آن‌ها را برنمی‌گرداند؛ این CSV شامل اطلاعات حساس منازل است و نباید در Git یا پوشه عمومی قرار گیرد.

منبع PBF: [Geofabrik Iran](https://download.geofabrik.de/asia/iran/index.html). راهنمای رسمی ساخت graph: [Valhalla Mjolnir](https://valhalla.github.io/valhalla/mjolnir/getting_started_guide/) و [Valhalla Installation](https://valhalla.github.io/valhalla/start/installation/). داده OpenStreetMap تحت ODbL است؛ attribution مناسب و رعایت شرایط انتشار داده مشتق‌شده الزامی است. جست‌وجو حروف عربی/فارسی رایج (ي/ی، ك/ک و چند صورت الف/ه) را یکسان‌سازی می‌کند و روی عبارت نرمال‌شده index سه‌حرفی دارد. فقط مکان‌های OSM و مقصدهای سازمانی با visibility عمومی وارد نتایج می‌شوند؛ نقاط منزل با visibility خصوصی از جست‌وجو حذف‌اند. این pipeline نقاط و خیابان‌های نام‌دار را برای search وارد می‌کند؛ endpoint کاشی برداری MVT نیز از جداول OSM واردشده، لایه‌های راه/سطوح/نقاط را ارائه می‌دهد. graph Valhalla با script جداگانه ساخته می‌شود. آدرس‌دهی فارسی کامل، geocoding شماره پلاک و تضمین پوشش همه کوچه‌ها هنوز مراحل جداگانه‌اند.

تا زمان import معتبر، search فقط نقاط موجود در `fleet_geo_places` را می‌یابد و route فقط وقتی پاسخ می‌دهد که Valhalla graph سازگار با همان نسخه PBF ساخته شده باشد.

## وضعیت آزمون

این package و import pipeline هنوز روی PostgreSQL/PostGIS/Valhalla اجرا نشده‌اند. مستندات رسمی Valhalla می‌گویند پشتیبانی Windows کامل نیست؛ برای استقرار پایدار، سرویس مکانی را روی Linux داخلی جدا از XAMPP اجرا کنید و ارتباط را فقط روی شبکه خصوصی نگه دارید. پیش از هر استفاده عملیاتی، lint PHP، اجرای SQL روی نسخه هدف، آزمون HMAC/replay/rate-limit، resolve، route چندتوقفی، مسیر ناممکن، محدودیت محدوده و آزمون بار الزامی است.

لایه MVT با نام boundaries نیز مرزهای اداری OSM با admin_levelهای 4، 6 و 8 را از tags کامل hstore ارائه می‌کند؛ برای همین import اولیه از --hstore-all استفاده می‌کند.

برای نمایش برچسب فارسی در MapLibre، Noto Sans Arabic از Fontsource به‌صورت فایل‌های محلی و با OFL-1.1 تهیه می‌شود؛ اسکریپت vendor fontها هیچ endpoint اینترنتی را در زمان اجرای سامانه استفاده نمی‌کند.


### استقرار کاملاً آفلاین

- اگر ماشین PostGIS به اینترنت دسترسی ندارد، فایل PBF ایران را از یک ماشین متصل و با checksum معتبر دریافت کنید و به مسیر FLEET_GEO_PBF_FILE منتقل کنید؛ اسکریپت در صورت وجود فایل، curl را لازم ندارد و از همان PBF محلی استفاده می‌کند.
- اسکریپت‌های vendor-maplibre و vendor-map-fonts را روی یک ماشین build متصل اجرا کنید؛ سپس کل پوشه‌های assets/vendor/maplibre-gl و assets/fonts را به بسته استقرار آفلاین اضافه کنید.
- در زمان اجرای سامانه، tile، font، style و API فقط از دامنه داخلی و سرویس PostGIS/Valhalla داخل شبکه خوانده می‌شوند؛ هیچ CDN یا سرویس عمومی نقشه استفاده نمی‌شود.

در clipping نهایی، relationهای boundary=administrative با strategy smart و گزینه‌های تکمیل relation نگه داشته می‌شوند تا خطوط مرزی استان/شهرستان ناقص نشوند.

تمام مراحل import نقاط OSM، import CSV مقصد/خانه، جست‌وجو، resolve و route به coverage فعال tehran-alborz-v1 مقید هستند. لایه‌های MVT نیز به همین polygon clip می‌شوند؛ بنابراین داده‌های complete-way خارج از محدوده وارد نتایج یا tile نمی‌شوند.

در import OSM، نشانی‌های ثبت‌شده روی node و polygon نیز وارد جست‌وجو می‌شوند: addr:street، addr:housenumber، addr:place، suburb، district، city و postcode در label/display_address/search_text لحاظ می‌شوند. پوشش شماره پلاک وابسته به داده واقعی OSM است و برای تمام ساختمان‌ها تضمین نمی‌شود.
