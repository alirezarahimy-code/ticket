# گزارش تغییرات نسخهٔ ۱.۶۴.۰ — ماژول مستقل مدیریت ناوگان

- **نسخهٔ هدف:** `1.64.0`
- **پیش‌نیاز حداقل نسخه:** `1.63.12`
- **تاریخ:** ۱۴۰۵/۰۹/۱۵ (`2026-12-06`)
- **مهاجرت پایگاه داده:** `migrations/043-fleet-core.sql` (تکرارپذیر، ۳۲ جدول مستقل `fleet_*` بدون تغییر در جداول هسته)
- **ساخت بستهٔ آپدیت (ZIP + SHA-256):**
  ```bash
  python3 tools/build_release_1_64_0.py --out-dir downloads
  ```

## تغییرات اصلی
1. **ماژول کامل مدیریت ناوگان (`fleet.php`, `modules/fleet/`, `assets/fleet.{css,js}`):**
   - **۱۶ زیرصفحه در `fleet.php` + صفحهٔ مستقل نقشه (`fleet-map.php`)** شامل داشبورد، ثبت و ویرایش درخواست خودرو (یک‌طرفه / رفت‌وبرگشت + توقف میانی)، فهرست (با جست‌وجوی سریع) و جزئیات درخواست، دیسپچ و تجمیع، جایگزینی **غیرمخرب** راننده (`status = 'reassigned'`)، تحویل دوطرفهٔ مسافر، پیشنهادها (تأیید و **رد صریح با ثبت در `fleet_approvals`**)، فهرست مأموریت‌ها (با جست‌وجو و فیلتر وضعیت)، **جزئیات مأموریت و برگ مأموریت چاپی (`page=mission-detail`)** به همراه لغو ایمن پیش از شروع، پنل راننده (بهینه‌شده برای موبایل)، رانندگان/حضور/رزرو دستی + تاریخچهٔ خودرو و وضعیت، خودروها/ویرایش/تعمیرات + تاریخچهٔ وضعیت، مقصدها/مجوزها/استثناهای محدود، سرویس منظم مدیران (تعریف/ویرایش/فعال‌سازی، افزودن عضو با انتخاب محرمانهٔ منزل یا UUID خودکار، تغییر ترتیب اعضا، حذف توقف سازمانی، غیبت توقف، تعویض راننده)، گزارش‌ها + CSV ایمن با UTF-8 BOM، ممیزی (`page=audit` با `before_json` و جدول رسمی `fleet_approvals`) و تنظیمات.
   - **ورودی و نمایش کامل تقویم شمسی** (تبدیل هر ۱۶ فیلد تاریخ/ساعت به انتخابگر زوجی تقویم شمسی + ساعت و هر ۷ فیلد تاریخ به `data-jalali` با پشتیبانی از ارقام فارسی، عربی و میلادی ISO)، یکپارچگی کامل با **۴ تم سامانه (`current|ruby|indigo|copper`) و حالت تاریک (`dark mode`)**، استایل چاپ اختصاصی برگ مأموریت (`@media print`) و سازگاری کامل با `Content-Security-Policy` سخت‌گیرانه (بدون هیچ `<script>` یا `onchange`/`onclick` درون‌خطی).
2. **حالت دوگانهٔ هوشمند (`dual_graceful`, `strict_routing = false`):**
   - بدون روشن‌بودن سرویس نقشه نیز کل سامانه بر اساس ظرفیت، حضور امروز راننده، عدم تداخل رزرو و مجوز/استثنای مقصدهای محدود با هشدار شفاف و ممیزی `capacity_fallback` کار می‌کند و برای اعضای سرویس مدیران نیز در صورت خالی‌گذاشتن `home_geo_ref` به‌صورت خودکار UUID محرمانه می‌سازد.
3. **مجوزها (`permissions.php` و `lib/render.php`):**
   - کاتالوگ کامل ۲۴ مجوز `fleet.*` (شامل `fleet.destination.exception`)، اعطای پیش‌فرض به `primary_admin` و `support_manager`، مجوز درخواست شخصی برای کاربران، و نمایش خودکار منوی ناوگان برای رانندگان فعال.
4. **نقشهٔ آفلاین سادهٔ تهران و البرز (`fleet-map.php`, `fleet-map-api.php`, `assets/fleet-map.{js,css}`, `geo-service/`):**
   - کاملاً بدون اینترنت و بدون `innerHTML`؛ تفکیک Rate Limit کاشی/API؛ ثبت محرمانهٔ پین منزل (`?mode=pick-home` → `pin_home` با `visibility='private'` و عدم نمایش در جست‌وجو/`resolve-public` و ممیزی بدون ثبت مختصات) و ماسک حریم خصوصی (`shape`/`maneuvers` حذف + ممیزی) برای مسیرهای دارای منزل مدیران.
5. **استقرار، چک‌لیست UAT و تست خودکار:**
   - بستهٔ آمادهٔ `docker-compose.fleet.yml` و `docker/fleet/` (PHP 8.2 + MariaDB 10.11 + پروفایل‌های اختیاری PostGIS 16 و Valhalla).
   - چک‌لیست آزمون پذیرش محیط واقعی در `docs/FLEET-UAT-CHECKLIST-FA.md`.
   - تست یکپارچگی + هم‌زمانی ۲اتصاله روی MariaDB 10.11، تست زندهٔ HTTP هر ۱۷ نما و CSVها، و تست زندهٔ `geo-service` روی PostgreSQL 16 + PostGIS 3.4 (شامل `pin-home` محرمانه) در CI.

## اصلاحات و بازطراحی مبتنی بر آزمون محیط واقعی (`20261206-r2`)
- **بازگردانی منوی «سامانه مدیریت غذا» و نوار بالای مستقل (`lib/render.php`, `assets/topbar-chrome.css`):** در صفحه‌های مستقل (`fleet.php`، `fleet-map.php`، `request-center.php`) که `food-ticket.php` بارگذاری نمی‌شود، بررسی پشتیبان مجوزهای غذا (`primary_admin` و همهٔ کدهای `food.*` شامل `food.absent.own_deputy`) اضافه شد تا منوی غذا هرگز ناپدید نشود. فرم‌های «خروج» و «جست‌وجوی سراسری» به `action="index.php"` هدایت شدند و در عرض `<= 1440px` شکستن مرتب منوی بالا فعال شد (بدون دست‌کاری `assets/style.css`).
- **ثبت آزاد و دستی نشانی مبدأ، مقصد و توقف‌های بین‌راهی (`modules/fleet/FleetService.php`, `FleetHelpers.php` — بدون نیاز به مهاجرت جدید):** شناسهٔ مکانی (`geo_ref`) برای درخواست‌ها اختیاری (`NULL`) شد؛ کاربران بدون نیاز به ثبت قبلی مکان می‌توانند نشانی مبدأ، مقصد و تا ۳ توقف رفت/برگشت را دستی بنویسند یا به‌دلخواه از مکان‌های ثبت‌شده انتخاب کنند (در صورت ارسال `geo_ref` غیرخالی، اعتبارسنجی دقیق UUID و فعال‌بودن مکان در `fleet_destinations` و مجوز اماکن محدود همچنان برقرار است).
- **بازطراحی کامل رابط و تجربهٔ کاربری (`fleet.php`, `assets/fleet.css`, `assets/fleet.js`):** منوی کناری راست‌به‌چپ دسته‌بندی‌شده در ۴ گروه با شمارنده‌های زنده و آیکون خطی، حذف بنر زرد فنی دائمی و جایگزینی با نشانگر آرام وضعیت نقشه، هدر فشردهٔ هر صفحه با دکمه‌های مرتبط، کارت‌های KPI قابل‌کلیک و راهنمای راه‌اندازی سریع مدیران، فرم سه‌مرحله‌ای ثبت درخواست با کارت‌های متوازن مبدأ ← مقصد، صف اعزام تب‌بندی‌شده (`صف انتظار` / `جایگزینی راننده` / `تحویل مسافر`)، فرم‌های مدیریتی بازشو (`<details class="fleet-drawer">`) و بازنویسی کامل اصطلاحات فنی به فارسی روان («مکان‌های سازمانی و مجوزها»).

## نصب‌کنندهٔ یک‌کلیک بستهٔ نقشهٔ آفلاین (`20261206-r3`)
- **پوشهٔ استاندارد و محافظت‌شده (`storage/fleet-offline/`):** با `.htaccess` (`Require all denied`)، مستثنا از Git و محافظت‌شده در `SYSTEM_UPDATE_PROTECTED` (به‌روزرسانی‌های بعدی هرگز فایل‌های ۲۲۰ مگابایتی نقشه را پاک نمی‌کنند).
- **نصب یک‌کلیک از داخل «تنظیمات و اولویت» (`modules/fleet/FleetOfflineInstaller.php`, `fleet.php`, `fleet-map.php`):** بدون نیاز به `npm`، اینترنت یا اجرای دستور سیستمی (`exec`)، با یک دکمه فایل‌های `maplibre-gl-6.20.0.tgz`، `noto-sans-arabic-5.3.0.tgz` (استخراج‌کنندهٔ جریانی خالص PHP با پشتیبانی از USTAR/PAX/GNU-LongName و بررسی SHA-512)، بایگانی ZIP حاوی `geo-service/` و `docker/` (فقط مسیرهای مجاز و مقاوم در برابر zip-slip/symlink)، و `iran-latest.osm.pbf` (با کنترل خودکار `.md5` و تولید `.sha256`) را در مسیرهای نهایی نصب و آماده می‌کند.
- **پیکربندی ایمن محلی و اسکریپت آمادهٔ Docker/HTTPS (`FleetGeoClient.php`):** تولید خودکار کلید ۶۴کاراکتری HMAC، ذخیرهٔ امن در `storage/fleet-offline/fleet-geo.local.php` (`chmod 0600`؛ اولویت همچنان با `config.php` در صورت فعال‌بودن)، پشتیبانی از گواهی CA محلی داخل `storage/fleet-offline/certs/` با حفظ کامل `CURLOPT_SSL_VERIFYPEER=true`، و تولید اسکریپت‌های تک‌دستوری `activate-fleet-geo.ps1` (ویندوز) و `activate-fleet-geo.sh` (لینوکس) به همراه دکمهٔ «تست و فعال‌سازی اتصال سرویس نقشه».

## نصب‌کنندهٔ بومی بدون Docker و گنجاندن `geo-service` در بستهٔ آپدیت (`20261206-r4`)
- **حذف نیاز به Docker و حذف دانلود `arena-8b25ac53-ticket.zip`:** کل پوشهٔ `geo-service/` (با حفاظت `.htaccess` `Require all denied`) مستقیماً درون بستهٔ آپدیت `1.64.0` گنجانده شد تا به هیچ ZIP جداگانه یا Docker نیاز نباشد.
- **اسکریپت‌های بومی ویندوز و لینوکس (`setup-native-windows.ps1`، `setup-native-linux.sh`):** همراه با فایل آمادهٔ `geo-service/.env.local.php` (`chmod 0600`، بدون نیاز به متغیر محیطی سیستم‌عامل)، `apache-fleet-geo-native.conf` (برای XAMPP/WAMP/Laragon/Apache با `Require local` روی `127.0.0.1:8443`) و `nginx-fleet-geo-native.conf`. شناسایی خودکار `iran-261205.osm.pbf` (فایل‌های تاریخ‌دار Geofabrik) + `iran-latest.osm.pbf.md5` و `osm2pgsql-*.zip` در ویندوز.
- **استخراج خودکار مرز تهران/البرز داخل PostGIS (`geo-service/sql/003-derive-coverage-from-osm.sql`):** بدون نیاز به `osmium`، `ogr2ogr` یا Python/`shapely`؛ همچنین حذف رکوردهای خارج از تهران و البرز برای کاهش حجم دیتابیس.
- **مسیریابی بومی سه‌لایه (`geo-service/public/index.php` + `004-build-pgrouting-network.sql`):** حالت `FLEET_GEO_ROUTE_MODE=auto` به‌صورت خودکار از Valhalla (در صورت وجود)، سپس **pgRouting** داخلی PostGIS (سازگار با pgRouting 3.x و 4.0.3 بدون نیاز به `pgr_createTopology`) و در نبود گراف از تخمین شهری (`1.32×` ضریب مسیر) استفاده می‌کند.

## رفع خطای کپی فایل بزرگ PBF در XAMPP ویندوز و تنظیم خودکار Apache (`20261206-r5`)
- **رفع خطای `stream_copy_to_stream()` روی فایل‌های >۲۰۰ مگابایت در PHP ویندوز (`modules/fleet/FleetOfflineInstaller.php`):** جایگزینی با کپی بومی سیستم‌عامل (`copy()` / Win32 `CopyFileEx`) و fallback جریانی در تکه‌های ۲ مگابایتی، همراه با بررسی اولیهٔ فضای خالی دیسک و پیام دقیق حجم.
- **خواندن مستقیم از `storage/fleet-offline/` + سوییچ `-ConfigureApache` در `setup-native-windows.ps1`:** تشخیص خودکار مسیر XAMPP (مانند `C:\xampp` یا `D:\xampp`)، تنظیم خودکار `extension=pdo_pgsql` در `php.ini`، `libpq.dll`، `mod_ssl`، `mod_rewrite` و `Include` در `httpd.conf` با پشتیبان‌گیری `.bak`، اعتبارسنجی `httpd.exe -t`، صدور گواهی SAN سازگار با OpenSSL 1.0/1.1/3.x، و دکمهٔ «کپی دستور» در `fleet.php?page=settings`.

## رفع خطای پارسر PowerShell 5.1 و مقاوم‌سازی اجرای ویندوز (`20261206-r6`)
- **رفع خطای `TerminatorExpectedAtEndOfString` در Windows PowerShell 5.1 (`modules/fleet/FleetOfflineInstaller.php`):** خط ۲۸۲ اسکریپت `setup-native-windows.ps1` دارای متن فارسی UTF-8 بدون BOM بود که در codepage ویندوز (`cp1252`/`cp1256`) بایت `0x82` حرف «ق» به‌عنوان `U+201A` (`‚` — پایان‌دهندهٔ رشتهٔ تکی در PowerShell 5.1) خوانده می‌شد. کل `setup-native-windows.ps1` به **ASCII خالص با پایان خط CRLF** تبدیل شد.
- **حفظ کامل رشته‌های فارسی در `psql.exe` ویندوز:** تنظیم `PGCLIENTENCODING=UTF8` در زمان اجرا (با بازگردانی در `finally`) تا `fleet_geo_normalize_fa` و جست‌وجوی «تهران/البرز» و ویرگول فارسی در فایل‌های `001`/`002`/`003` هرگز با codepage کنسول ویندوز خراب نشوند.
- **مقاوم‌سازی اجرای بومی و `-ConfigureApache`:** ارسال دستورات SQL مدیریتی از طریق فایل موقت UTF-8 بدون BOM (`Invoke-PsqlSql` برای حذف باگ حذف `"` در PowerShell 5.1)، پوشش `Invoke-NativeChecked` برای جلوگیری از خطای کاذب stderr در PowerShell ISE، انتقال مالکیت جداول `fleet_geo_*` به کاربر `fleet_geo` (حذف هشدار `ANALYZE`)، جست‌وجوی کامل‌تر `default.style` برای `osm2pgsql`، پشتیبانی از `php_pdo_pgsql.dll` در `php.ini` و بررسی `httpd-xampp.conf` پیش از افزودن `libpq.dll`.
- **تست رگرسیون (`tests/fleet/offline-installer-smoke.php`):** بررسی ASCII خالص، CRLF، `PGCLIENTENCODING=UTF8` و اعتبارسنجی واقعی AST با `pwsh` در CI.

## نکات پیش و پس از نصب
- پیش از ارتقا از پایگاه داده پشتیبان کامل بگیرید.
- بستهٔ `1.63.12` قبلی در `downloads/` دست‌نخورده باقی مانده است.
- پس از نصب، مرورگر را با `Ctrl+F5` تازه‌سازی کنید و در صورت نیاز از «تنظیمات ← نقش‌ها» مجوزهای `fleet.*` نقش‌ها را بررسی کنید.
- برای فعال‌سازی اختیاری نقشهٔ آفلاین تهران/البرز، راهنمای `docker/fleet/README.md` و `geo-service/README.md` را دنبال کنید.
