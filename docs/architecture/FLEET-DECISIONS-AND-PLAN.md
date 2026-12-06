# تصمیمات تأییدشده و نقشه اجرای ماژول مدیریت ناوگان (v1.64.0)

این سند مرجع رسمی تصمیمات تأییدشده مالک محصول برای شاخه `arena/8b25ac53-ticket` (ادامه `arena/fleet-management`) است.

## ۱. تصمیمات قطعی‌شده

| موضوع | تصمیم تأییدشده | توضیح |
|---|---|---|
| **مجوز اجرا و شاخه** | `code_push_draft_pr` | اعمال تغییرات، کامیت و پوش **فقط** روی شاخه `arena/8b25ac53-ticket` + باز کردن **Draft PR** به `main` جهت اجرای واقعی GitHub Actions CI (`PHP 8.2` + `MariaDB 10.11`). **هیچ تغییری روی `main` و هیچ ادغام (merge) خودکاری انجام نمی‌شود.** |
| **حالت fallback سرویس نقشه و مسیریابی** | `dual_graceful` (پیش‌فرض `strict_routing = false`) | وقتی `fleet_geo` خاموش یا موقتاً خارج از دسترس است، ثبت مقصد (با UUID خودکار در حالت خاموش)، تولید پیشنهاد و تأیید تخصیص بر اساس ظرفیت، حضور امروز، عدم تداخل رزرو و مجوز/استثنای مقصدهای محدود با **هشدار شفاف فارسی** و ثبت در ممیزی (`capacity_fallback`) مجاز است. وقتی `fleet_geo` فعال باشد، مسیریابی Valhalla اجرا می‌شود. گزینه `strict_routing` برای حالت Fail-Closed در `fleet_settings` و `config.php` حفظ شده است. |
| **دامنه نقشه آفلاین** | **ساده و کاربردی** | فقط نمایش نقشه آفلاین تهران و البرز، انتخاب مبدأ/مقصد/توقف میانی، فهرست مقصدهای سازمانی، جست‌وجوی خیابان‌های اصلی/میدان‌ها/مکان‌های شاخص، مسیریابی خودرو و محاسبه **مسافت (کیلومتر)** و **زمان تقریبی (دقیقه)**. پلاک منازل (`addr:housenumber`) و نام دقیق کوچه‌های بن‌بست (`noexit`) خارج از دامنه هستند. |
| **حریم خصوصی منازل مدیران** | حذف هندسه + ممیزی | شناسه‌های `home_geo_ref` در نقشه عمومی جست‌وجو نمی‌شوند و در محاسبه مسیر سرویس مدیران، `shape` و `maneuvers` پیش از ارسال به مرورگر حذف شده و تنها خلاصه مسافت/زمان بازگردانده و در `fleet_audit_logs` ثبت می‌شود. |
| **نسخه‌گذاری** | `1.64.0` | ارتقای `VERSION` و `README.md` به `1.64.0`؛ بستهٔ منتشرشدهٔ پین‌شده `downloads/ticket-update-1.63.12-r1-cumulative-non-hwi-20261119.zip` و `.sha256` آن کاملاً دست‌نخورده و تغییرناپذیر باقی می‌مانند. |
| **محیط اجرا و تست** | سه‌لایه (`php-wasm-cli` + CI + Docker) | تست‌های نحوی/استاتیک محلی، تست‌های واقعی یکپارچگی و هم‌زمانی دواتصاله در GitHub Actions (`PHP 8.2` + `mariadb:10.11`) و بسته آماده استقرار `docker-compose.fleet.yml`. |

## ۲. خلاصه فازهای پیاده‌سازی‌شده (فازهای ۱ تا ۳ + Docker)

- **فاز ۱ (اصلاحات بحرانی و سازگاری CI):**
  - رفع ۶ باگ ۱۰۰٪ مسدودکننده (`fleet_approve_candidate` SELECT و FK به `fleet_request_stops`، `action=pin` با `allowPendingPin`، اندپوینت `/internal/fleet/v1/places/resolve`، پذیرش `length >= 0 / time >= 0` برای بخش‌های میانی رفت‌وبرگشت در `valhalla_route`، خواندن `BYTEA` stream resource در MVT).
  - رفع تمام خطاهای CI شاخه (`schema_updates` برای `043-fleet-core.sql`، افزودن ۳۲ جدول `fleet_*` به `docs/architecture/rebuild-final.sql`، اسکن `modules/fleet` در `tools/test_access_coverage_offline.php`، افزودن صفحه `page=audit` با مجوز `fleet.audit.view`، بازتولید system map، و ارتقای نسخه به `1.64.0`).
  - افزودن `.htaccess` برای `geo-service/` و `scripts/`، حذف اندیس تکراری `idx_fleet_drivers_vehicle`، بازگردانی مستند فونت‌های فارسی در `assets/fonts/README.md` و اصلاح `SHA256SUMS` در اسکریپت‌های vendor.
- **فاز ۲ (سرویس، هم‌زمانی، CRUD، ممیزی و گزارش‌گیری):**
  - خارج‌کردن تمام فراخوانی‌های HTTP سرویس مکانی از داخل تراکنش‌های `FOR UPDATE` و ترتیب قفل یکسان (`fleet_requests` ← `fleet_missions` ← `fleet_drivers` ← `fleet_vehicles`) برای جلوگیری از AB-BA Deadlock.
  - جایگزینی **غیرمخرب** راننده (`status = 'reassigned'` روی ردیف قدیمی + درج ردیف جدید و به‌روزرسانی انتقال‌های معلق).
  - فعال‌سازی کامل `fleet_destination_exceptions` و `fleet_settings`، ویرایش درخواست/خودرو/مقصد، غیرفعال‌سازی راننده/مقصد/عضو، لغو مجوز و تحویل معلق، رزروهای دستی راننده و خودرو، غیبت مدیر (`stop_skipped`) و تعویض راننده در سرویس مدیران، رفع باگ توقف سازمانی سرویس عصر (`seq = 1`) و سرویس صبح، رفع باگ `start_geo_ref = NULL` در تحویل مسیر برگشت و بررسی نقاط محدود در توقف‌های میانی.
  - انتقال CSS به `assets/fleet.css`، برچسب‌های فارسی و `data-confirm`، رفع باگ گزارش سفرهای شبانه (برش بازه زمانی)، خروجی CSV با UTF-8 BOM و محافظت تزریق فرمول اکسل، و ثبت `before_json` در `fleet_audit_logs`.
- **فاز ۳ (سرویس نقشه و رابط کاربری ساده آفلاین):**
  - تفکیک سطل Rate Limit (`tile:` در برابر `api:`)، ساده‌سازی و فیلتر zoom-based کاشی‌های MVT، نقل‌قول `a."natural"` و پشتیبانی `office`/`railway`/`public_transport`/`bus_stop`، اندپوینت `/internal/fleet/v1/health`، `DISTINCT ON (source_id)` در `002-import-osm-places.sql` و محدودکردن `ON CONFLICT` به `org:%` در `import-organization-places.php`.
  - پاسخ `401` JSON در `fleet-map-api.php`، allowlist اکشن پیش از Rate Limit، اندپوینت `action=destinations`، حذف resolve تکراری، و ماسک حریم خصوصی مسیر منزل مدیران.
  - بازنویسی ایمن `assets/fleet-map.js` (بدون `innerHTML`، نشانی مطلق tile بدون encode شدن `{z}/{x}/{y}`، `decodePolyline6` ایمن، حفظ مارکر مقصد ذخیره‌شده، نمایش مسافت و زمان و لینک پرکردن خودکار فرم درخواست خودرو).
- **بسته Docker و تست‌های خودکار CI:**
  - `docker-compose.fleet.yml` و `docker/fleet/*` (PHP 8.2 Apache + MariaDB 10.11 + PostGIS 16 + Valhalla اختیاری با پروفایل `routing`).
  - `tests/fleet/run-fleet-integration.php` شامل تست‌های چرخه کامل و تست واقعی هم‌زمانی ۲ اتصال موازی روی MariaDB 10.11 در GitHub Actions CI.
