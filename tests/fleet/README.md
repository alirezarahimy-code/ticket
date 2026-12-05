# آزمون محلی Migration ناوگان 043

این آزمون فقط برای **clone آزمایشی نسخه 1.63.12 پیش از Migration 043** است. به‌هیچ‌وجه آن را روی دیتابیس زنده یا دیتابیسی که داده عملیاتی دارد اجرا نکنید.

## پیش‌نیازها

- Windows PowerShell 7 یا جدیدتر
- کلاینت خط فرمان `mysql` یا `mariadb` متناسب با سرور
- یک clone/restore مستقل از دیتابیس نسخه 1.63.12 که جدول‌های `users`، `org_units` و `schema_updates` را دارد، Migration شماره 042 در `schema_updates` ثبت شده و هنوز هیچ جدول `fleet_*` ندارد
- دسترسی کاربر دیتابیس به خواندن metadata و ایجاد جدول، index و foreign key
- فایل option امن MySQL؛ رمز عبور را در خط فرمان، متغیر قابل چاپ یا گزارش قرار ندهید
- هر فرمان کلاینت به‌صورت پیش‌فرض پس از ۱۸۰ ثانیه timeout می‌شود؛ با `-CommandTimeoutSeconds` می‌توان آن را بین ۱۰ تا ۳۶۰۰ ثانیه تنظیم کرد

نمونه فایل option (مقادیر را در سیستم خودتان وارد کنید):

```ini
[client]
host=127.0.0.1
port=3306
user=fleet_migration_test
password=SET_LOCALLY
```

فایل را فقط برای حساب کاربری مجاز قابل خواندن کنید. مسیر آن به اسکریپت داده می‌شود؛ محتویاتش چاپ یا در گزارش ذخیره نمی‌شود.

## اجرای آزمون

1. از دیتابیس 1.63.12 یک clone مستقل بسازید و آن را با نامی که دقیقاً به `_fleet_test` ختم می‌شود ایجاد/restore کنید؛ مثلاً `ticket_16312_fleet_test`.
2. مطمئن شوید clone شامل جدول‌های `users` و `org_units` است و هیچ جدول `fleet_*` ندارد.
3. از ریشه مخزن اجرا کنید:

```powershell
pwsh -File .\tests\fleet\run-migration-043.ps1 `
  -Database "ticket_16312_fleet_test" `
  -DefaultsFile "C:\secure\fleet-test.cnf" `
  -MysqlPath "C:\mysql\bin\mysql.exe" `
  -ReportPath ".\fleet-migration-test-report.json"
```

اگر کلاینت در PATH باشد، مقدار `-MysqlPath mysql` کافی است.

## معیار قبولی

اسکریپت:
- نسخه سرور را می‌خواند و فقط MySQL 5.7+ یا MariaDB 10.4+ را می‌پذیرد.
- پیش از اجرا وجود `users`، `org_units` و `schema_updates`، ثبت Migration 042، ثبت‌نشدن Migration 043 و نبود جدول‌های ناوگان را کنترل می‌کند.
- Migration 043 را با همان کلاینت خط فرمان اجرا می‌کند.
- وجود دقیقاً همان ۳۲ نام جدول مصوب، نام دقیق هر ۸۵ قید foreign key طبق manifest استخراج‌شده از DDL، InnoDB بودن تمام جدول‌ها و collation دقیق `utf8mb4_unicode_ci` را بررسی می‌کند.
- وجود ستون generated `active_request_id` و unique index متناظر را کنترل می‌کند تا یک درخواست نتواند در دو مأموریت با وضعیت active ثبت شود.
- تشخیص جدول‌ها و شمارش foreign keyها را با `LEFT(table_name, 6) = 'fleet_'` انجام می‌دهد تا به escapeهای `LIKE` و تفاوت SQL mode وابسته نباشد.
- نام جدول‌ها را بین اجرای اول و دوم مقایسه می‌کند.
- همان Migration را بار دوم اجرا و ثابت‌ماندن شمارش‌ها و نام جدول‌ها را کنترل می‌کند.
- گزارش JSON با نتیجه PASS/FAIL و نسخه موتور تولید می‌کند.

## سناریوهای بازبینی مجوز و جایگزینی راننده

این سناریوها پس از نصب روی clone آزمایشی، با دو حساب دارای مجوزهای متفاوت اجرا شوند:

1. حسابی که فقط `fleet.dispatch.assign` دارد، صفحه مأموریت‌ها را باز کند؛ صفحه نباید هنگام آماده‌سازی داده‌های هشدار غیبت خطای مجوز یا خطای 500 بدهد و فرم جایگزینی نباید نمایش داده شود. داده‌های تحویل‌های معلق نیز نباید برای این حساب بارگذاری شوند.
2. حسابی که هر دو مجوز `fleet.dispatch.assign` و `fleet.dispatch.approve` دارد، صفحه مأموریت‌ها را باز کند؛ فقط تخصیص‌های تأییدشده امروز برای مأموریت‌های `assigned` یا `in_progress` که راننده‌شان حاضر ثبت نشده، در هشدار ظاهر شوند.
3. تخصیص مربوط به مأموریت لغوشده یا تکمیل‌شده نباید هشدار غیبت ایجاد کند.
4. جایگزینی باید برای راننده فاقد حضور امروز، خودروی غیرفعال/کم‌ظرفیت، رزرو متعارض یا نداشتن مجوز مقصد محدود رد شود.
5. جایگزینی موفق باید در یک تراکنش، assignment و هر دو رزرو را به منابع جدید متصل کند، رزروهای قبلی را لغو کند و audit با علت تغییر ثبت کند.
6. اجرای هم‌زمان دو جایگزینی برای یک راننده/خودروی جدید نباید رزرو متداخل ایجاد کند؛ این مورد نیازمند آزمون concurrency واقعی روی InnoDB است.
7. در فهرست درخواست‌ها، درخواست دارای یک یا چند waypoint باید مبدأ را از اولین توقف `pickup` و مقصد را از اولین توقف `dropoff` نشان دهد؛ توقف میانی نباید به‌عنوان مقصد نمایش داده شود.
8. پیشنهاد تخصیص درخواست تکی و تجمیعی و نیز تأیید نهایی آن باید waypoint ثبت‌شده در مقصدهای ناوگان و مکان عمومی OSM را بپذیرد؛ geo_ref ناشناخته، غیرفعال یا private/home باید رد شود.
9. در صفحه اصلی ناوگان، کلاینت Geo باید پیش از سرویس بارگذاری شود؛ با Geo Service فعال، درخواست دارای waypoint عمومی OSM باید مسیر و امکان تخصیص را بررسی کند.
10. اگر سرویس مکانی خاموش باشد، waypoint عمومی OSM نباید به‌اشتباه به‌عنوان مقصد داخلی معتبر تلقی شود؛ درخواست باید با علت نقطه حل‌نشده از تخصیص خارج بماند.
11. در تعویض راننده، محل تحویل می‌تواند مقصد فعال ناوگان یا مکان عمومی OSM باشد؛ مقصد نهایی مرحله جدید همچنان باید مقصد فعال ناوگان باشد و home/private ref نباید به‌عنوان محل تحویل عمومی پذیرفته شود.
12. ثبت مقصد جدید باید geo_ref را از `resolve-public` سرویس مکانی عبور دهد؛ UUID منزل مدیر یا نقطه private نباید در `fleet_destinations` ثبت شود و قطع Geo Service باید ثبت مقصد را fail-closed متوقف کند.
13. ثبت درخواست با waypoint عمومی OSM باید عنوان نقطه را از Geo Service دریافت و ذخیره کند؛ waypoint خصوصی یا ناشناخته باید رد شود.
14. در اجرای سرویس مدیران، ثبت توقف دوم پیش از توقف اول باید رد شود؛ فقط اولین توقف تکمیل‌نشده بر اساس Snapshot همان اجرا قابل ثبت است، حتی اگر ترتیب توقف‌های تعریف سرویس بعداً تغییر کند.

## سناریوی حریم خصوصی مسیر سرویس مدیران

1. کاربری که فقط مجوز dispatch دارد، نباید بتواند route را با home_geo_ref عضو سرویس مدیران فراخوانی کند؛ پاسخ باید 403 باشد.
2. کاربری که مجوز route و مشاهده/مدیریت سرویس مدیران را دارد، باید همراه route دارای home_geo_ref، مقدار service_id را ارسال کند.
3. فقط home_geo_ref اعضای فعال همان service_id در سرویس فعال با اعتبار پایان‌نیافته پذیرفته شود؛ home_geo_ref عضو سرویس دیگر حتی با مجوز سراسری مدیریت باید رد شود.
4. درخواست دارای home_geo_ref بدون service_id یا با service_id نامعتبر باید رد شود.
5. home_geo_ref نباید از endpoint جست‌وجوی عمومی مقصدها برگردد.
6. عضویت غیرفعال، سرویس غیرفعال، عضویت هنوز شروع‌نشده و عضویت منقضی‌شده نباید به‌عنوان نقطه مجاز route پذیرفته شوند.
8. مقایسه geo_ref باید نسبت به بزرگی/کوچکی حروف مستقل باشد؛ UUID ذخیره‌شده با حروف بزرگ و همان UUID در درخواست با حروف کوچک باید نتیجه یکسان داشته باشند.
7. این سناریوها باید با حساب‌های مجزا و داده آزمایشی اجرا شوند؛ پاسخ route نباید مختصات خام خانه‌ها را به مرورگر برگرداند.

## آزمون smoke کلاینت مکانی

این آزمون بدون دیتابیس و بدون اتصال شبکه، اعتبارسنجی شناسه‌ها، پذیرش تکرار نقطه در مسیر رفت‌وبرگشت، محدودیت ورودی، پروفایل خودرو، محدوده z/x/y کاشی و هدر Accept امضاشده MVT را بررسی می‌کند:

~~~bash
php ./tests/fleet/geo-client-smoke.php
~~~

این آزمون سرویس PostGIS/Valhalla، TLS واقعی، replay cache سمت سرویس یا API end-to-end را تأیید نمی‌کند.

## محدودیت آزمون

PASS فقط اجرای 043 و اجرای مجدد آن را روی همان clone تأیید می‌کند. این آزمون به‌تنهایی موارد زیر را تأیید نمی‌کند:
- اجرای کامل `system-update.php` و ثبت `schema_updates`
- نصب تازه از `schema.sql` یا `install-empty-db.sql`
- تطبیق کامل schema نصب تازه با مسیر ارتقا
- rollback، بازیابی backup یا شکست تزریقی در میانه اجرای DDL
- رفتار برنامه PHP، مجوزها، تراکنش‌های تخصیص و مسیرهای واقعی ماژول

در صورت FAIL، اسکریپت هیچ DROP، DELETE یا restore خودکاری انجام نمی‌دهد. چون DDL در MySQL/MariaDB ممکن است implicit commit داشته باشد، clone آزمایشی را از snapshot اولیه بازگردانید و سپس علت را بررسی کنید. برای آزمون شکست نیمه‌کاره نیز از clone جداگانه و قابل دورریختن استفاده کنید.

**هشدار:** اسکریپت عمداً نام دیتابیس را محدود می‌کند و تنها روی نامی که به `_fleet_test` ختم شود اجرا می‌شود؛ این کنترل جایگزین تهیه clone و snapshot نیست.


## بررسی syntax فایل‌های PHP

این آزمون مستقل از دیتابیس است و syntax فایل‌های اصلی ماژول، درگاه مکانی، API داخلی و importer CSV را بررسی می‌کند؛ runner لینوکس همچنین syntax اسکریپت Bash ورود OSM را با bash -n کنترل می‌کند:

Windows PowerShell:

```powershell
pwsh -File .\\tests\\fleet\\run-php-lint.ps1
```

Linux:

```bash
bash ./tests/fleet/run-php-lint.sh
```

این runner فقط وقتی PASS می‌دهد که PHP CLI در PATH باشد و همه فایل‌های فهرست‌شده از `php -l` عبور کنند. این آزمون، اجرای برنامه، اتصال DB، مجوزها یا رفتار تراکنش‌ها را تأیید نمی‌کند.


## سرویس مکانی داخلی

پایه اجرایی سرویس در `geo-service/` قرار دارد:
- `geo-service/sql/001-fleet-geo.sql`: جداول PostGIS، شناسه‌های مکانی، nonceهای ضد replay و شمارنده rate limit.
- `geo-service/public/index.php`: API امضاشده HMAC برای search، resolve، route خودرو و vector tile.
- `geo-service/sql/002-import-osm-places.sql`: انتقال خیابان‌های نام‌دار و POIهای OSM به فهرست جست‌وجو.
- `geo-service/import/import-osm-tehran-alborz.sh`: دریافت، checksum، برش polygon، import osm2pgsql و index مکان‌ها؛ فقط دیتابیس staging با پسوند `_fleet_geo_stage` پذیرفته می‌شود.
- `geo-service/import/build-valhalla-graph.sh`: ساخت graph نسخه‌دار از همان PBF برش‌خورده؛ دیتابیس admin از PBF کامل ایران ساخته می‌شود.
- `geo-service/import/import-organization-places.php`: همگام‌سازی مقصدها و نقاط منزل دارای geo_ref موجود از CSV.
- `geo-service/README.md`: تنظیمات، نصب خصوصی و مراحل ورود داده.

آزمون‌های پذیرش لازم پس از فراهم شدن PostgreSQL/PostGIS و Valhalla:
1. امضای معتبر و timestamp در بازه مجاز پذیرفته شود.
2. امضای نادرست، timestamp منقضی و nonce تکراری رد شوند.
3. rate limit پس از سقف تنظیم‌شده پاسخ 429 بدهد.
4. search فقط مکان‌های فعال را برگرداند و حداکثر ۲۵ نتیجه بدهد.
5. resolve برای UUID ناشناخته/غیرفعال رد شود.
5-الف. جست‌وجو مکان‌های OSM عمومی و مقصدهای سازمانی فعال را برگرداند؛ home refs با visibility=private حتی اگر UUID آن‌ها در OSM وجود داشته باشد، هرگز در نتایج جست‌وجو ظاهر نشوند.
6. route دو تا دوازده نقطه، ترتیب ورودی و توقف تکراری را حفظ کند.
7. مسیر ناممکن پاسخ خطای دامنه‌ای بدهد؛ خط مستقیم یا زمان ساختگی تولید نشود.
8. پاسخ route دارای تعداد leg برابر تعداد نقاط منهای یک، نسخه داده و `traffic_live=false` باشد.
9. پاسخ بیش از ۲ MB متوقف شود و خطای داخلی/secret در پاسخ عمومی افشا نشود.
10. کاشی MVT برای z/x/y معتبر با سه لایه roads/areas/points برگردد؛ مختصات خارج zoom 0..18 با خطا رد شود.
11. tile نباید نقاط منزل یا داده خصوصی سازمانی را منتشر کند؛ فقط جداول OSM در آن استفاده شوند.
11-الف. marker `is_public_osm` از سرویس به FleetGeoClient برسد تا درگاه PHP بتواند نتایج OSM را بدون بازکردن دسترسی به home refs عبور دهد.
12. درخواست tile بدون HMAC معتبر، nonce یکتا یا پس از عبور از rate limit رد شود.
13. import OSM فقط در دیتابیس staging خالی با پسوند `_fleet_geo_stage` اجرا شود و اگر هرکدام از جدول‌های prefix fleet_osm از قبل وجود دارند متوقف شود.
13-الف. graph Valhalla باید از همان checksum فایل PBF برش‌خورده PostGIS ساخته شود و build جدید نباید tile directory نسخه قبلی را overwrite کند.
14. CSV سازمانی باید UUID تکراری، مختصات خارج محدوده، ستون ناقص و label خالی را رد کند؛ rollback باید کل فایل را اتمیک نگه دارد.

این‌ها سناریوهای پذیرش‌اند و هنوز اجرای واقعی آن‌ها گزارش نشده است.


## رابط نقشه آفلاین

- صفحه `fleet-map.php` فقط برای کاربران دارای مجوزهای مکانی ناوگان در دسترس است.
- `assets/fleet-map.js` و `assets/fleet-map.css` رابط جست‌وجو، انتخاب نقطه، مسیر چندتوقفی و نمایش MVT را فراهم می‌کنند.
- فایل‌های MapLibre در زمان توسعه/استقرار با `bash scripts/vendor-maplibre.sh` یا `pwsh -File .\\scripts\\vendor-maplibre.ps1` و نسخه ثابت 6.20.0 در مسیر `assets/vendor/maplibre-gl/` قرار می‌گیرند؛ هیچ CDN در زمان اجرا استفاده نمی‌شود.
- endpoint جدید `POST /internal/fleet/v1/places/resolve-public` فقط رکوردهای فعال با `visibility=public` و source مجاز OSM یا مقصد سازمانی را resolve می‌کند؛ home/private ref نباید در پاسخ باشد.
- `fleet-map-api.php?action=resolve` فقط یک نقطه در هر درخواست می‌پذیرد، CSRF را بررسی می‌کند و پیش از resolve عمومی، مقصد فعال MariaDB را کنترل می‌کند.
- مسیر خودرو می‌تواند از نقاط عمومی OSM عبور کند؛ نقاط منزل همچنان فقط با مجوز سرویس مدیران، service_id و عضویت فعال همان سرویس قابل استفاده‌اند.
- کلیک آزاد روی نقشه نقطه موقت را نشان می‌دهد؛ ثبت pin با مجوز مدیریت مقصد، CSRF و کنترل ST_Covers فقط روی coverage فعال `tehran-alborz-v1` انجام می‌شود؛ وجود coverage فعال دیگری به‌تنهایی کافی نیست. اجرای عملیاتی آن به import واقعی polygon وابسته است.
- لایه‌های برچسب فارسی با فونت محلی Noto Sans Arabic تعریف شده‌اند؛ فایل‌های فونت و MapLibre باید vendor و رندر واقعی آن‌ها بدون اینترنت آزموده شود. هیچ fallback اینترنتی مجاز نیست.
- پس از نصب vendor assets، با قطع اینترنت مرورگر باید فقط به همان دامنه سامانه و سرویس مکانی داخلی درخواست بفرستد؛ این مورد باید در DevTools و آزمون شبکه تأیید شود.


## تولید مرز واقعی تهران و البرز

اسکریپت geo-service/import/extract-tehran-alborz-boundary.py مرزها را از همان PBF ایران استخراج می‌کند؛ منبع جداگانه یا فایل دستی لازم نیست. این اسکریپت فقط multipolygonهای boundary=administrative و admin_level=4 را می‌پذیرد، باید دقیقاً یک استان تهران و یک استان البرز را با نام‌های فارسی/انگلیسی تطبیق دهد، مساحت تجمیعی را در محدوده sanity-check کنترل کند، سپس ۲ کیلومتر حاشیه را در CRS متریک اضافه و خروجی poly را به WGS84 تبدیل می‌کند. فایل provenance شامل relation idهای OSM، checksum PBF، CRS و buffer distance تولید می‌شود.

پیش‌نیازهای محیط import:
- GDAL 3.1+ با ابزار ogr2ogr و osmium-tool
- Python 3، بسته‌های shapely و pyproj
- osmium-tool، osm2pgsql و کلاینت PostgreSQL

اجرای دستی روی PBF staging:

```bash
python3 geo-service/import/extract-tehran-alborz-boundary.py \
  geo-service/data/iran-latest.osm.pbf \
  geo-service/data/tehran-alborz-buffer.poly --force
```

این pipeline هنوز روی یک PBF واقعی اجرا نشده است؛ پس تطبیق نام‌های واقعی OSM و صحت خروجی poly باید در staging تأیید شود. شکست در یافتن دقیق دو مرز یا بررسی مساحت باعث توقف می‌شود.


## بررسی syntax نقشه و pipeline جغرافیایی

این runner فقط syntax را بررسی می‌کند و هیچ دیتابیس، PBF، سرویس نقشه یا شبکه‌ای را اجرا نمی‌کند:

```bash
bash tests/fleet/run-geo-lint.sh
```

پیش‌نیازها: Bash، Python 3 و Node.js. این آزمون، نصب GDAL/Shapely/pyproj، استخراج واقعی مرز، صحت هندسه، import PostGIS یا اجرای Valhalla را تأیید نمی‌کند.


## ثبت مقصد با کلیک روی نقشه و کنترل محدوده

1. پس از import موفق staging، باید یک ردیف فعال در fleet_geo_coverage با coverage_code برابر tehran-alborz-v1 وجود داشته باشد.
2. مختصات داخل polygon باید پذیرفته شود؛ مختصات خارج از polygon حتی اگر داخل bounding box کلی باشد باید با 422 رد شود.
3. اگر coverage فعال `tehran-alborz-v1` وجود نداشته باشد، حتی با وجود coverage فعال دیگری، endpoint pin باید 503 بدهد و هیچ نقطه‌ای نسازد.
4. نقطه تازه ابتدا با visibility=private و source_id از نوع pin:pending ساخته شود؛ جست‌وجو و resolve عمومی نباید آن را برگردانند.
5. پس از ثبت موفق مقصد در MariaDB، publish-pin باید source_id را به org:destination تبدیل و visibility را public کند.
6. اگر ثبت MariaDB شکست خورد، discard-pin باید نقطه pending را غیرفعال کند؛ شکست پاک‌سازی باید در log ثبت شود.
7. کاربر بدون fleet.destination.manage نباید بتواند action=pin را اجرا کند؛ CSRF، rate limit و HMAC سرویس مکانی نیز باید برقرار باشند.
8. خطای publish پس از ثبت MariaDB باید به‌عنوان وضعیت نیازمند اصلاح ثبت شود؛ نقطه خصوصی باقی می‌ماند و در جست‌وجوی عمومی ظاهر نمی‌شود.

این سناریوها هنوز در محیط واقعی PostGIS اجرا نشده‌اند.

- MVT باید علاوه بر roads/areas/points لایه boundaries را با admin_levelهای 4، 6 و 8 برگرداند؛ این لایه فقط از tags کامل hstore خوانده می‌شود و import جدید باید با --hstore-all اجرا شده باشد.

- اگر درج مقصد در MariaDB موفق و publish در PostGIS ناموفق شد، مقصد در MariaDB باقی می‌ماند اما نقطه private می‌ماند؛ action=republish فقط پس از کنترل فعال‌بودن همان geo_ref در fleet_destinations اجازه انتشار مجدد می‌دهد.


## برچسب‌های فارسی نقشه

- نسخه MapLibre GL JS روی 6.20.0 ثابت است.
- فونت Noto Sans Arabic از Fontsource 5.3.0 و با مجوز OFL-1.1 به‌صورت local vendor می‌شود.
- چهار فایل WOFF2 برای Arabic/Latin و وزن‌های 400/700 لازم است؛ اسکریپت‌های Bash و PowerShell آن‌ها را همراه license و checksum در assets/fonts می‌گذارند.
- در صورت موجودبودن فایل‌ها، style از font-faces محلی و لایه‌های label برای مرز استان، خیابان و نقاط استفاده می‌کند؛ glyph CDN یا RTL plugin بیرونی استفاده نمی‌شود.
- این رفتار باید پس از vendor شدن فایل‌ها در مرورگر فارسی و با شبکه قطع‌شده بررسی شود؛ آزمون رندر واقعی هنوز اجرا نشده است.

- فرم ثبت مقصد روی نقشه باید نشانی نمایشی و یادداشت مستقل را در fleet_destinations.address_snapshot و fleet_destinations.notes ذخیره کند؛ notes حداکثر ۲۰۰۰ کاراکتر است.

- وقتی Geo Service و Valhalla فعال‌اند، هر پیشنهاد تکی/گروهی باید یک بار route خودرو را محاسبه کند، distance/duration را در explanation_json ثبت کند و اگر duration از پنجره مأموریت بیشتر است candidate را eligible=0 کند. وقتی سرویس تنظیم یا در دسترس نیست، route_status باید این وضعیت را آشکار کند و score نباید به‌صورت جعلی route-based معرفی شود.

- route duration فعلی فقط زمان رانندگی Valhalla است؛ تست باید نشان دهد فقط مسیرهایی که به‌تنهایی از کل پنجره بیشترند رد می‌شوند. زمان توقف و dwell فعلاً وارد برآورد نیست و نباید به‌عنوان ETA کامل نمایش داده شود.

- MapLibre v6 direct browser ESM auto-detects the matching same-origin worker; vendor package includes only maplibre-gl.mjs, maplibre-gl-worker.mjs, CSS and license. No extra shared-worker file is expected.

- استخراج PBF باید relationهای boundary را نیز به‌صورت کامل نگه دارد؛ osmium extract با strategy smart و گزینه‌های types=multipolygon,boundary و tags=boundary=administrative اجرا می‌شود تا خطوط مرز اداری در MVT ناقص نشوند.

- importer CSV باید بدون coverage فعال متوقف شود و هر ردیف خارج polygon فعال tehran-alborz-v1 را رد کند؛ نقاط داخل coverage با geo_ref ورودی حفظ و home همچنان private باقی بماند.

- OSM place import، جست‌وجو، resolve عمومی، resolve مسیر و MVT باید فقط geometryهای پوشیده‌شده توسط coverage فعال tehran-alborz-v1 را بپذیرند؛ tileهای بیرون محدوده نباید عارضه OSM خارج از coverage نمایش دهند و عارضه‌های عبوری باید روی مرز coverage clip شوند.


## بررسی پس از ورود داده واقعی PostGIS

پس از اجرای schema، ورود PBF و import مکان‌ها، روی همان دیتابیس staging اجرا کنید:

```bash
bash tests/fleet/run-geo-staging-check.sh
```

این runner فقط خواندنی است و فقط دیتابیسی با پسوند `_fleet_geo_stage` را می‌پذیرد. وجود coverage معتبر و مساحت معقول، جداول OSM، مرز اداری استان، مکان‌های عمومی داخل coverage، خصوصی‌بودن نقاط منزل و کارکرد پایه MVT را بررسی می‌کند. این آزمون جایگزین تست API احراز هویت‌شده، Valhalla route، عملکرد نقشه در مرورگر یا آزمون بار نیست.

- رابط نقشه باید تکرار یک geo_ref را در ترتیب توقف‌ها مجاز بداند (مثلاً مسیر رفت‌وبرگشت به یک نقطه)؛ حذف یکی از توقف‌های تکراری نباید marker نقطه را تا حذف آخرین تکرار بردارد.

- جست‌وجوی نشانی باید علاوه بر نام مکان‌ها، نقطه/ساختمان‌های OSM دارای addr:street، addr:housenumber، addr:place، محله، منطقه، شهر و کدپستی را وارد index کند؛ نتیجه باید بر اساس coverage فعال فیلتر شود. این قابلیت فقط برای نشانی‌هایی است که واقعاً در OSM ثبت شده‌اند و تضمین شماره پلاک برای همه ساختمان‌ها نیست.


## ممیزی هم‌زمانی رزرو راننده و خودرو

گزارش ممیزی استاتیک و سناریوهای آزمون موازی در فایل زیر ثبت شده است:

- `docs/architecture/FLEET-RESERVATION-CONCURRENCY-REVIEW.md`

در این گزارش مسیرهای ایجاد رزرو، ترتیب قفل راننده/خودرو، شرط هم‌پوشانی زمانی، وضعیت‌های مؤثر و سناریوهای اجباری آزمون روی دو اتصال مستقل تشریح شده‌اند.

**توجه:** بازبینی استاتیک به‌تنهایی اثبات runtime نیست. آزمون‌های هم‌زمانی باید روی clone دیتابیس با دو نشست مستقل اجرا شوند؛ دیتابیس زنده و CI نباید برای این منظور استفاده شوند.
