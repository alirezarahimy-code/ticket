# گزارش بازبینی انتقادی مشخصات DDL ناوگان

وضعیت: بازبینی منبع انجام شد؛ موارد زیر باید پیش از تولید Migration اجرایی اعمال شوند.  
مبنای بررسی: `schema.sql`, `permissions.php`, `system-update.php`, `migrations/042-food-invoice-finalization-state.sql` در شاخه `arena/fleet-management`.

## 1. یافته‌های قطعی از سورس سامانه

1. `users.id` و `org_units.id` از نوع `INT UNSIGNED` هستند؛ FKهای ناوگان به این دو جدول باید دقیقاً همین نوع را داشته باشند.
2. `role_permissions` کلید مرکب `(role, permission)` دارد و کاتالوگ مجوزها در `permissions.php` تعریف می‌شود.
3. `permissions.php` علاوه بر کاتالوگ، پیش‌فرض نقش‌ها را جداگانه در `permission_defaults_raw()` نگه می‌دارد. صرف افزودن مجوز به کاتالوگ باعث اعطای آن به نقش‌ها نمی‌شود.
4. نقش `primary_admin` همه کدهای کاتالوگ را ضمنی دارد؛ سایر نقش‌ها بر اساس پیش‌فرض یا تنظیم سفارشی نقش کنترل می‌شوند.
5. `system-update.php` نام Migration را در کل دیتابیس سراسری یکتا فرض می‌کند و پیش از اجرای آن backup می‌گیرد. Migration نام‌گذاری‌شده پس از انتشار نباید تغییر کند.
6. اجرای SQL با ابزار خط فرمان mysql و به ترتیب manifest انجام می‌شود؛ هر فایل پس از اجرای موفق در `schema_updates` ثبت می‌شود.
7. فایل `042-food-invoice-finalization-state.sql` الگوی سازگاری MySQL 5.7 را با بررسی `information_schema` و dynamic SQL برای افزودن idempotent ستون/ایندکس نشان می‌دهد.

## 2. ایرادها و اصلاحات لازم در مشخصات اولیه

### 2.1 چرخه FK بین راننده و خودرو
در متن اولیه `fleet_drivers.default_vehicle_id` به `fleet_vehicles` اشاره می‌کند، درحالی‌که هر دو جدول در ابتدا وابسته به هم به نظر می‌رسند.
- اصلاح: ابتدا `fleet_vehicles`، سپس `fleet_drivers` با ستون nullable بدون FK، سپس افزودن FK مجزا. ترتیب migration باید همین باشد.
- قاعده کسب‌وکار: خودروی پیش‌فرض راننده باید با تاریخچه جاری خودرو سازگار باشد؛ این قاعده در service layer و transaction کنترل شود.

### 2.2 اتصال رزروها به تخصیص اجرایی
در طرح اولیه رزرو راننده/خودرو و assignment دو ساختار مستقل‌اند و هیچ FK مشخصی تضمین نمی‌کند تخصیص دقیقاً به همان دو رزروی اشاره کند که برایش ساخته شده‌اند.
- اصلاح لازم: در `fleet_assignments` دو ستون `driver_reservation_id` و `vehicle_reservation_id` با FK به جدول رزروهای متناظر افزوده شود.
- برای اجرای سرویس مدیران نیز در `fleet_executive_service_runs` رزرو راننده و خودرو ثبت شود یا run به assignment/رزروهای مشخص متصل گردد.
- ساخت/تغییر assignment و رزروهای منابع باید در یک transaction انجام شود؛ هیچ تخصیص تأییدشده‌ای بدون رزروهای متناظر معتبر نیست.

### 2.3 درخواست فعال در بیش از یک مأموریت
قید «هر درخواست فقط یک مأموریت فعال» در متن اولیه صرفاً به کنترل PHP واگذار شده بود.
- اصلاح پیشنهادی برای MySQL 5.7+: ستون generated nullable با مقدار request_id فقط در حالت active و unique index روی آن، در صورت سازگاری واقعی با نسخه هدف. اگر رفتار دقیق در نسخه حداقل قابل اتکا نبود، قفل ردیف درخواست و کنترل transaction اجباری می‌ماند.
- این قید باید در تست رقابت هم‌زمان دو dispatcher پوشش داده شود.

### 2.4 وضعیت توقف و مسیر مسافر
اتصال itinerary به `mission_leg_id`، pickup stop و dropoff stop به تنهایی تضمین نمی‌کند هر دو توقف متعلق به همان leg و ترتیب pickup قبل از dropoff باشد.
- اصلاح: validator تراکنشی باید تعلق هر دو توقف به همان leg و تقدم sequence را بررسی کند؛ تست‌های منفی برای stopهای متعلق به leg دیگر الزامی است.
- در صورت تعویض راننده، itinerary باید بتواند برای هر leg یک segment مستقل داشته باشد؛ یک ردیف itinerary نباید ناخواسته چند راننده را پوشش دهد.

### 2.5 چند اجرای سرویس مدیران در یک روز
قید unique روی `(service_id, service_date)` فقط یک اجرای روزانه را اجازه می‌دهد.
- این تصمیم با نیاز فعلی «سرویس روزانه» هم‌خوان است، اما برای سرویس‌های تکرارشونده/شیفت دوم محدودکننده است.
- پیش از DDL اجرایی، مدل باید به `run_no` یا `service_slot` توسعه یابد یا صریحاً یک اجرا در روز به‌عنوان قاعده مصوب باقی بماند. تا آن زمان unique فعلی blocker انتشار است.

### 2.6 کاتالوگ مجوزهای مستقل ناوگان
مجوزهای ناوگان نباید از `assets.*`, `traffic.*` یا `ticket.*` قرض گرفته شوند.
- مجموعه کدهای پیشنهادی:
  - `fleet.request.create`, `fleet.request.view_own`, `fleet.request.cancel_own`
  - `fleet.request.view_unit`, `fleet.request.view_all`, `fleet.request.manage`
  - `fleet.dispatch.view`, `fleet.dispatch.assign`, `fleet.dispatch.approve`
  - `fleet.driver.view`, `fleet.driver.manage`, `fleet.driver.presence`
  - `fleet.vehicle.view`, `fleet.vehicle.manage`
  - `fleet.mission.view`, `fleet.mission.execute`, `fleet.passenger.transfer`
  - `fleet.executive_service.view`, `fleet.executive_service.manage`
  - `fleet.destination.view`, `fleet.destination.manage`, `fleet.destination.override`
  - `fleet.report.view`, `fleet.audit.view`, `fleet.settings.manage`
- این کدها باید به `permission_catalog()` افزوده شوند و سیاست پیش‌فرض نقش‌ها در `permission_defaults_raw()` جداگانه و با حداقل دسترسی تعریف شود.
- هیچ دسترسی برای `user`, `manager`, `agent` یا نقش‌های دیگر صرفاً به دلیل اضافه شدن کد به کاتالوگ اعطا نمی‌شود.
- نگاشت والد/ویرایش باید در `permission_edit_map()` بررسی شود؛ کدهای حساس override و audit فقط به نقش‌های مجاز داده شوند.
- این تغییر کد PHP در بسته فایل‌هاست، نه DDL دیتابیس؛ Migration نباید نقش ENUM یا ساختار نقش‌های هسته را تغییر دهد.

### 2.7 شناسه‌های خارجی و حریم خصوصی
- FKهای هویتی و actor با سیاست SET NULL/RESTRICT متناسب با حفظ سابقه باقی بمانند.
- `phone_snapshot`، `home_address_snapshot` و هر اطلاعات تماس باید هدف، سطح دسترسی، مدت نگهداری و حذف/ناشناس‌سازی مشخص داشته باشند.
- آدرس منزل مدیران نباید در `fleet_audit_logs` یا خروجی عمومی به‌صورت متن کامل ذخیره شود؛ `geo_ref` و snapshot حداقلی کفایت می‌کند.
- دسترسی خواندن `home_geo_ref` نیز داده مکانی حساس تلقی شود و فقط به نقش‌های مجاز داده شود.

### 2.8 نسخه‌های پایگاه داده و CHECK
- حداقل سازگاری اعلام‌شده پروژه MySQL 5.7+/MariaDB 10.4+ است. در MySQL 5.7 قید CHECK اجرا نمی‌شود؛ پس صحت بازه‌ها، ظرفیت و وضعیت‌ها باید در PHP enforce شود.
- JSON در MySQL 5.7 پشتیبانی می‌شود، اما رفتار و محدودیت‌های MariaDB متفاوت است؛ تست باید روی نسخه‌های هدف واقعی انجام شود.
- از `ADD INDEX IF NOT EXISTS` و قابلیت‌های اختصاصی نسخه‌های جدید استفاده نشود؛ الگوی `information_schema` و dynamic SQL مانند Migration 042 به کار رود.
- تمام FKها باید engine یکسان، نوع دقیق یکسان و index مناسب داشته باشند.

## 3. قرارداد نهایی مجوزها و Migration

- فایل `043-fleet-core.sql` فقط schema عملیاتی ناوگان را ایجاد می‌کند؛ seed کردن نقش‌ها و مجوزها در SQL انجام نمی‌شود.
- کاتالوگ و پیش‌فرض مجوزها از طریق فایل `permissions.php` در بسته نصب/ارتقا به‌روزرسانی می‌شود.
- اگر داده‌های سفارشی نقش‌ها وجود داشته باشد، انتشار کدهای جدید نباید تنظیمات سفارشی را بازنویسی یا مجوز تازه را ناخواسته اعطا کند.
- نام Migration پس از انتشار ثابت می‌ماند؛ اصلاح ساختار بعد از انتشار با Migration افزایشی جدید انجام می‌شود.
- چون updater فایل‌ها را بعد از اجرای Migration کپی می‌کند، نسخه جدید `permissions.php` در همان بسته فقط پس از موفقیت Migration جایگزین می‌شود. در نتیجه کد جدید باید با schema قدیم نیز تا لحظه کپی فایل fatal نشود؛ فایل permissions نباید هنگام load به جدول‌های fleet وابسته شود.

## 4. دروازه قبل از ساخت 043

ساخت Migration اجرایی تا بسته‌شدن این موارد ممنوع است:
1. تعیین قطعی نسخه حداقل MySQL/MariaDB برای تست CI و محیط مقصد.
2. افزودن FK رزرو به assignment و run.
3. تصمیم قطعی درباره یک یا چند run در روز برای هر سرویس.
4. نهایی‌کردن generated unique یا قفل تراکنشی برای اتصال فعال request به mission.
5. بازبینی نهایی itinerary چند leg و transfer.
6. تکمیل permission catalog و ماتریس حداقل دسترسی در سند طراحی/بسته فایل‌ها.
7. مشخص‌کردن retention داده‌های تماس و منزل.
8. آزمون DDL روی هر دو موتور/نسخه هدف و تست نصب تازه/ارتقا/idempotency/failure/restore.

## 5. وضعیت

- بررسی سورس واقعی: انجام شد.
- شناسایی ایرادهای مدل: انجام شد.
- Migration اجرایی: ساخته نشده.
- دیتابیس: دست‌نخورده.
- مرحله پنجم: باز و در حال تکمیل.
