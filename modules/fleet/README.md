# ماژول مستقل مدیریت ناوگان (`modules/fleet`, v1.64.0)

ماژول مدیریت ناوگان و تردد سازمانی با دیتابیس ایزوله (۳۲ جدول `fleet_*` در `migrations/043-fleet-core.sql`) و قابلیت کار در **دو حالت**:

1. **حالت دوگانه پیش‌فرض (`strict_routing = false`):** وقتی سرویس نقشه آفلاین (`fleet_geo`) خاموش یا موقتاً خارج از دسترس است، ثبت مقصد (با تولید خودکار UUID در حالت خاموش)، تولید پیشنهاد و تأیید تخصیص بر اساس ظرفیت، حضور امروز راننده، عدم تداخل رزرو و مجوز/استثنای مقصدهای محدود با هشدار فارسی و ثبت در ممیزی (`capacity_fallback`) انجام می‌شود.
2. **حالت کامل با نقشه آفلاین تهران و البرز و Valhalla (`fleet_geo.enabled = true`):** نمایش کاشی‌های برداری MVT داخلی، انتخاب مبدأ/مقصد/توقف میانی، جست‌وجوی خیابان‌های اصلی/مکان‌ها و مقصدهای سازمانی، محاسبه مسیر خودرو، مسافت (کیلومتر) و زمان تقریبی (دقیقه) — بدون نیاز به اینترنت، پلاک منازل یا نام کوچه‌های بن‌بست. در صورت نیاز می‌توان `strict_routing = true` را در `fleet.php?page=settings` یا `config.php` فعال کرد.

## فایل‌های اصلی

- `fleet.php` + `assets/fleet.css`: ۱۵ زیرصفحه عملیاتی (داشبورد، ثبت/فهرست/جزئیات و ویرایش درخواست، دیسپچ و تجمیع و جایگزینی امن، پیشنهادها، مأموریت‌ها، پنل راننده، رانندگان/حضور/رزرو دستی، خودروها/ویرایش/تعمیرات، مقصدها/مجوزها/استثناهای محدود، سرویس مدیران با غیبت و تعویض راننده، گزارش‌ها + CSV ایمن، گزارش ممیزی `page=audit` و تنظیمات).
- `modules/fleet/FleetService.php`: لایه سرویس اتمیک (بدون DDL، فراخوانی‌های HTTP خارج از تراکنش `FOR UPDATE`، ترتیب قفل یکسان جهت پیشگیری از deadlock، جایگزینی غیرمخرب راننده با `status='reassigned'`).
- `modules/fleet/FleetHelpers.php`: برچسب‌های فارسی، `fleet_setting_get` و خروجی CSV با UTF-8 BOM و محافظت تزریق فرمول اکسل.
- `modules/fleet/FleetGeoClient.php`: کلاینت امضاشده HMAC-SHA256 + nonce فقط روی HTTPS.
- `fleet-map.php`, `fleet-map-api.php`, `assets/fleet-map.{js,css}`: نقشه و مسیریابی آفلاین با ماسک حریم خصوصی مسیر منازل مدیران (`shape` و `maneuvers` حذف و درخواست ممیزی می‌شود).
- `geo-service/`: سرویس ایزوله PostGIS + Valhalla (محافظت‌شده با `geo-service/.htaccess` در ریشه مخزن).
- `docker-compose.fleet.yml` و `docker/fleet/`: محیط آماده PHP 8.2 + MariaDB 10.11 + PostGIS + Valhalla.
- `tests/fleet/run-fleet-integration.php`: آزمون یکپارچگی کامل و هم‌زمانی دواتصاله روی MariaDB 10.11 (متصل به GitHub Actions CI).

## اسناد مرجع

- `docs/architecture/FLEET-DECISIONS-AND-PLAN.md` (تصمیمات تأییدشده و خلاصه اجرای فازهای ۱ تا ۳)
- `docs/architecture/FLEET-MANAGEMENT-ARCHITECTURE.md`
- `docs/architecture/FLEET-GEO-API-CONTRACT.md`
- `docs/architecture/FLEET-MIGRATION-PLAN.md`
- `docker/fleet/README.md`
