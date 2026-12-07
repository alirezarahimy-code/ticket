# ماژول مستقل مدیریت ناوگان (`modules/fleet`, v1.64.0)

ماژول مدیریت ناوگان و تردد سازمانی با دیتابیس ایزوله (۳۲ جدول `fleet_*` در `migrations/043-fleet-core.sql`) و قابلیت کار در **دو حالت**:

1. **حالت دوگانه پیش‌فرض (`strict_routing = false`):** وقتی سرویس نقشه آفلاین (`fleet_geo`) خاموش یا موقتاً خارج از دسترس است، ثبت مقصد (با تولید خودکار UUID در حالت خاموش)، تولید پیشنهاد و تأیید تخصیص بر اساس ظرفیت، حضور امروز راننده، عدم تداخل رزرو و مجوز/استثنای مقصدهای محدود با هشدار فارسی و ثبت در ممیزی (`capacity_fallback`) انجام می‌شود.
2. **حالت کامل با نقشه و مسیریابی خیابانی آفلاین تهران و البرز (`fleet_geo.enabled = true`):** نمایش کاشی‌های برداری MVT داخلی، جست‌وجوی زندهٔ خیابان‌ها/مکان‌ها و مقصدهای سازمانی، انتخاب مبدأ/مقصد/توقف میانی، و مسیریابی خودکار خیابانی با زنجیرهٔ `Valhalla → pgRouting → PostGIS osm_astar` (با احترام به خیابان‌های یک‌طرفه، آزادراه‌ها و اولویت کوتاه‌ترین/سریع‌ترین مسیر و بدون برگشت خاموش به خط مستقیم) — بدون نیاز به اینترنت. در صورت نیاز می‌توان `strict_routing = true` را در `fleet.php?page=settings` یا `config.php` فعال کرد.

## فایل‌های موجود در بستهٔ اجرایی (Production ZIP)

- `fleet.php` + `assets/fleet.{css,js}`: ۱۶ زیرصفحه عملیاتی (داشبورد، ثبت/فهرست/جزئیات و ویرایش درخواست با توقف‌های میانی، دیسپچ و تجمیع و جایگزینی امن، پیشنهادها، مأموریت‌ها و جزئیات/برگه مأموریت و لغو/عدم حضور مسافر، پنل راننده، رانندگان/حضور/رزرو دستی، خودروها/ویرایش/تعمیرات، مقصدها/مجوزها/استثناهای محدود، سرویس مدیران با غیبت و تعویض راننده، گزارش‌ها + CSV ایمن، گزارش ممیزی `page=audit` و تنظیمات + نصب‌کننده آفلاین نقشه).
- `modules/fleet/FleetService.php`: لایه سرویس اتمیک (بدون DDL، فراخوانی‌های HTTP خارج از تراکنش `FOR UPDATE`، ترتیب قفل یکسان جهت پیشگیری از deadlock، جایگزینی غیرمخرب راننده با `status='reassigned'`).
- `modules/fleet/FleetHelpers.php`: برچسب‌های فارسی، `fleet_setting_get` و خروجی CSV با UTF-8 BOM و محافظت تزریق فرمول اکسل.
- `modules/fleet/FleetGeoClient.php`: کلاینت امضاشده HMAC-SHA256 + nonce فقط روی HTTPS.
- `modules/fleet/FleetOfflineInstaller.php`: مدیریت پوشه آفلاین و تولید اسکریپت‌های راه‌اندازی بومی Windows PowerShell و Linux Bash برای PostgreSQL/PostGIS/pgRouting.
- `fleet-map.php`, `fleet-map-api.php`, `assets/fleet-map.{js,css}`, `assets/vendor/maplibre-gl/`: نقشه و مسیریابی آفلاین با ماسک حریم خصوصی مسیر منازل مدیران (`shape` و `maneuvers` حذف و درخواست ممیزی می‌شود).
- `geo-service/`: سرویس ایزوله PostGIS / pgRouting / Valhalla همراه با اسکریپت‌های SQL (`001` تا `005`) و پروفایل `import/tehran-alborz.lua` (محافظت‌شده با `geo-service/.htaccess`).
- `migrations/043-fleet-core.sql`: مهاجرت idempotent ۳۲ جدول `fleet_*` (شامل یکتایی `geo_ref` در `fleet_destinations`).
- `GUIDE-FA-1.64.0-fleet-setup.html` و `CHANGE-REPORT-FA-1.64.0-r1-fleet-management.md` (در بستهٔ به‌روزرسانی و پوشهٔ `downloads/`): راهنمای گام‌به‌گام نصب/راه‌اندازی آفلاین و گزارش تغییرات نسخه.

## فایل‌های توسعه، معماری و تست (فقط در مخزن کد منبع Git)

موارد زیر عمداً برای سبک و امن ماندن محیط تولید در بستهٔ به‌روزرسانی (ZIP) قرار نمی‌گیرند و در صورت نیاز در مخزن Git قابل دسترسی هستند:

- `docker-compose.fleet.yml` و `docker/fleet/` (از جمله `docker/fleet/README.md`): محیط توسعه Docker برای PHP 8.2 + MariaDB 10.11 + PostGIS + Valhalla.
- `tests/fleet/run-fleet-integration.php` (و سایر تست‌های `tests/fleet/`): آزمون‌های یکپارچگی و هم‌زمانی دواتصاله روی MariaDB 10.11 (متصل به GitHub Actions CI).
- `docs/architecture/FLEET-*.md`: مستندات طراحی و تصمیمات معماری (`FLEET-DECISIONS-AND-PLAN.md`، `FLEET-MANAGEMENT-ARCHITECTURE.md`، `FLEET-GEO-API-CONTRACT.md`، `FLEET-MIGRATION-PLAN.md`).
