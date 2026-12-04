# گزارش بازبینی انتقادی مشخصات DDL ناوگان

وضعیت: بازبینی منبع و بازبینی ایستای Migration اجرایی انجام شد؛ آزمون موتور واقعی و پذیرش نهایی همچنان باز است.  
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

### 2.2 اتصال رزروها به تخصیص اجرایی — اصلاح ساختاری انجام شد
- در `fleet_assignments` دو FK به رزرو راننده و خودرو افزوده شد.
- در `fleet_executive_service_runs` نیز دو FK رزرو منبع تعریف شد.
- ساخت/تغییر assignment یا run و رزروهای منابع باید در یک transaction انجام شود؛ هیچ تخصیص تأییدشده/اجرای برنامه‌ریزی‌شده‌ای بدون رزرو متناظر معتبر نیست.
- تطبیق driver_id/vehicle_id و بازه زمانی رزرو با assignment/run در service validator و زیر قفل ردیف منبع کنترل می‌شود؛ FK به‌تنهایی این تطبیق چندستونی را تضمین نمی‌کند.

### 2.3 درخواست فعال در بیش از یک مأموریت
قید «هر درخواست فقط یک مأموریت فعال» در متن اولیه صرفاً به کنترل PHP واگذار شده بود.
- اصلاح در Migration 043: ستون generated ذخیره‌شده `active_request_id` مقدار `request_id` را فقط در حالت `status='active'` می‌گیرد و در سایر وضعیت‌ها NULL است؛ unique index روی آن در MySQL 5.7 و MariaDB 10.4+ مانع اتصال هم‌زمان یک درخواست به بیش از یک مأموریت فعال می‌شود. قفل ردیف درخواست و کنترل transaction همچنان برای سازگاری وضعیت و پیام خطای قابل‌فهم اجباری است.
- این قید باید در تست رقابت هم‌زمان دو dispatcher پوشش داده شود.

### 2.4 وضعیت توقف و مسیر مسافر
اتصال itinerary به `mission_leg_id`، pickup stop و dropoff stop به تنهایی تضمین نمی‌کند هر دو توقف متعلق به همان leg و ترتیب pickup قبل از dropoff باشد.
- اصلاح: validator تراکنشی باید تعلق هر دو توقف به همان leg و تقدم sequence را بررسی کند؛ تست‌های منفی برای stopهای متعلق به leg دیگر الزامی است.
- در صورت تعویض راننده، itinerary باید بتواند برای هر leg یک segment مستقل داشته باشد؛ یک ردیف itinerary نباید ناخواسته چند راننده را پوشش دهد.

### 2.5 چند اجرای سرویس مدیران در یک روز — اصلاح شد
- مشخصات DDL به `run_no SMALLINT UNSIGNED DEFAULT 1` و unique `(service_id,service_date,run_no)` اصلاح شد.
- هر سرویس می‌تواند در یک روز چند اجرای مستقل داشته باشد؛ run_no در محدوده همان سرویس و روز یکتا و افزایشی است.
- هر run به رزرو راننده و خودرو متصل است تا تداخل با مأموریت اصلی قابل کنترل باشد.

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

## 2.9 یکپارچگی itinerary و تحویل مسافر — اصلاح ساختاری

در بازبینی جدید مشخص شد FKهای ساده برای جلوگیری از ارجاع itinerary به توقفِ مأموریت یا leg دیگر کافی نیستند. مشخصات DDL اکنون قیود مرکب زیر را مقرر می‌کند:

- passenger به request با کلید مرکب `(id,request_id)` متصل می‌شود؛ pickup/dropoff هر passenger نیز با `(stop_id,request_id)` به توقف همان درخواست FK می‌شود.
- itinerary با `(passenger_id,request_id)` به passenger همان درخواست متصل می‌شود و با `(mission_id,request_id)` به عضویت request در mission متصل می‌ماند.
- itinerary با `(mission_id,request_id)` به اتصال request/mission متصل می‌شود؛ active بودن اتصال همچنان با قفل request و validator در transaction کنترل می‌شود.
- `(mission_leg_id,mission_id)` تضمین می‌کند leg متعلق به همان mission باشد.
- `(pickup_mission_stop_id,mission_leg_id)` و `(dropoff_mission_stop_id,mission_leg_id)` هر دو توقف را به همان leg itinerary محدود می‌کنند.
- transfer با کلیدهای مرکب، هر دو itinerary را به همان passenger و هر assignment را به leg متناظر متصل می‌کند. متفاوت بودن legها، ترتیب زمانی، دو تأیید راننده و تأیید مسئول در validator کنترل می‌شود.

همچنین شماره تماس مسافر در نسخه اول اصلاً جمع‌آوری/ذخیره نمی‌شود؛ متن آدرس منزل و محل تحویل شخصی نیز از snapshotهای عملیاتی MariaDB حذف شد و فقط geo_ref نگهداری می‌شود. audit باید پیش از ثبت، هرگونه تلفن/آدرس/داده مکانی حساس را redact کند.

قید یکتایی اتصال فعال اکنون به ستون generated و unique index واقعی در Migration 043 تبدیل شده است. پذیرش سازگاری نحوی و اجرایی آن همچنان نیازمند اجرای واقعی روی MySQL 5.7 و MariaDB 10.4+ است؛ بازبینی متن سند معادل تست موتور نیست.

## 3. قرارداد نهایی مجوزها و Migration

- فایل `043-fleet-core.sql` فقط schema عملیاتی ناوگان را ایجاد می‌کند؛ seed کردن نقش‌ها و مجوزها در SQL انجام نمی‌شود.
- کاتالوگ و پیش‌فرض مجوزها از طریق فایل `permissions.php` در بسته نصب/ارتقا به‌روزرسانی می‌شود.
- اگر داده‌های سفارشی نقش‌ها وجود داشته باشد، انتشار کدهای جدید نباید تنظیمات سفارشی را بازنویسی یا مجوز تازه را ناخواسته اعطا کند.
- نام Migration پس از انتشار ثابت می‌ماند؛ اصلاح ساختار بعد از انتشار با Migration افزایشی جدید انجام می‌شود.
- چون updater فایل‌ها را بعد از اجرای Migration کپی می‌کند، نسخه جدید `permissions.php` در همان بسته فقط پس از موفقیت Migration جایگزین می‌شود. در نتیجه کد جدید باید با schema قدیم نیز تا لحظه کپی فایل fatal نشود؛ فایل permissions نباید هنگام load به جدول‌های fleet وابسته شود.

## 4. دروازه‌های باقی‌مانده برای پذیرش Migration اجرایی

موارد زیر هنوز باید پیش از پذیرش نهایی و تحویل فایل `043-fleet-core.sql` بسته یا در تست‌های آن اثبات شوند:

1. **اتصال فعال درخواست به مأموریت:** Migration 043 ستون generated `active_request_id` و unique index `uq_fleet_mission_request_active` را ایجاد می‌کند؛ قفل ردیف `fleet_requests` و کنترل مجدد در همان transaction نیز الزامی است. تست رقابت دو dispatcher باید اثبات کند فقط یکی از دو اتصال فعال موفق می‌شود.
2. **مسیر چندمرحله‌ای مسافر:** تأیید شود itinerary یک ردیف مستقل برای هر segment/leg دارد؛ pickup و dropoff باید متعلق به همان leg باشند و ترتیب pickup قبل از dropoff باشد. تعویض راننده یک segment جدید می‌سازد و انتقال رسمی جداگانه ثبت می‌شود.
3. **مجوزها:** کدهای پیشنهادی و ماتریس نقش‌ها در همین سند مشخص شده‌اند؛ پیاده‌سازی در `permissions.php` در بسته کد مرحله توسعه انجام می‌شود و تست عدم اعطای ناخواسته به نقش‌های سفارشی لازم است.
4. **حریم خصوصی و نگهداری:** تلفن مسافر در نسخه اول جمع‌آوری نمی‌شود؛ آدرس منزل فقط در PostGIS می‌ماند. مدت نگهداری audit باید مطابق سیاست سازمان باشد و تا تصویب آن هیچ purge خودکاری اجرا نمی‌شود.
5. **آزمون موتور واقعی:** DDL باید روی MySQL 5.7 و MariaDB 10.4+ اجرا شود؛ تست نصب تازه، ارتقا از clone نسخه 1.63.12، اجرای مجدد، شکست نیمه‌کاره و restore الزامی است.
6. **تراکنش منابع:** assignment و executive run باید رزروهای راننده/خودرو را در یک transaction بسازند، ردیف‌های مرجع را `FOR UPDATE` قفل کنند و تطبیق منبع/بازه را بررسی کنند.
7. **یکپارچگی SQL:** بازبینی ایستای ماشینی انجام شد: ۳۲ جدول یکتا، ۸۵ FK با نام یکتا (حداکثر طول نام ۴۲)، همه parent keyهای ارجاع‌شده یکتا و موجود، تمام indexهای سمت فرزند موجود، ترتیب ایجاد parent پیش از child معتبر، ۳۲ CREATE TABLE IF NOT EXISTS، بدون ALTER یا seed. هر دو schema نصب تازه نیز ۱۱۹ جدول یکتا دارند و همان ۳۲ جدول ناوگان را شامل می‌شوند؛ شبیه‌سازی split installer نیز دقیقاً ۳۲ statement تولید کرد. آزمون موتور واقعی همچنان الزامی است.

موارد زیر در طراحی بسته شده‌اند: کف سازگاری MySQL 5.7/MariaDB 10.4، عدم اتکا به CHECK، اتصال رزروها به assignment/run، چند اجرای سرویس در روز با `run_no`، تولید شماره با ULID، نرمال‌سازی پلاک و عدم ذخیره متن آدرس منزل در MariaDB.

## 6. ماتریس پیشنهادی حداقل دسترسی ناوگان

مبنای واقعی سامانه: `permission_catalog()` کاتالوگ را تعریف می‌کند، `permission_defaults_raw()` پیش‌فرض نقش‌ها را نگه می‌دارد، `permission_edit_map()` رابطه مجوز مشاهده/ویرایش را تعریف می‌کند. نقش `primary_admin` همه کدهای کاتالوگ را ضمنی دارد. نقش‌های دیگر صرفاً با افزودن کد به کاتالوگ دسترسی نمی‌گیرند؛ باید پیش‌فرض یا تنظیم سفارشی‌شان جداگانه بررسی شود.

### کدهای مجوز پیشنهادی
- درخواست‌کننده: `fleet.request.create`, `fleet.request.view_own`, `fleet.request.cancel_own`.
- مشاهده واحد: `fleet.request.view_unit`; مشاهده سراسری: `fleet.request.view_all`.
- مسئول عملیات: `fleet.dispatch.view`, `fleet.dispatch.assign`, `fleet.dispatch.approve`, `fleet.request.manage`.
- راننده: `fleet.driver.self`, `fleet.mission.execute`, `fleet.passenger.transfer`.
- مدیریت راننده/خودرو: `fleet.driver.manage`, `fleet.driver.presence`, `fleet.vehicle.manage`.
- سرویس مدیران: `fleet.executive_service.view`, `fleet.executive_service.manage`.
- مقصد: `fleet.destination.view`, `fleet.destination.manage`, `fleet.destination.override`.
- گزارش و پیکربندی: `fleet.report.view`, `fleet.audit.view`, `fleet.settings.manage`.

### پیش‌فرض پیشنهادی نقش‌ها (نیازمند پیاده‌سازی در permissions.php)
- `primary_admin`: همه مجوزها از مسیر موجود `permission_all_codes()`.
- `user`: فقط create/view_own/cancel_own و مشاهده سرویس/مأموریت شخصی در حدی که راننده/کاربر مجاز است؛ هیچ دسترسی dispatch یا داده دیگران ندارد.
- `manager`: create/view_own/cancel_own و view_unit؛ بدون تخصیص یا مدیریت ناوگان.
- `supervisor`: فقط در صورت تأیید مسئولیت عملیاتی ناوگان؛ پیش‌فرض امن، بدون اعطای خودکار dispatch.
- `support_manager`: دسترسی عملیاتی dispatch و مدیریت رانندگان/خودروها/سرویس مدیران/مقصدها/گزارش؛ override مقصد و audit حساس باید جداگانه و محدود باشد.
- `agent`, `inspector`, `guard`, `local_user`: بدون دسترسی ناوگان به‌صورت پیش‌فرض، مگر آنکه مسئولیت سازمانی‌شان صریحاً تعیین شود.
- تمام مجوزهای حساس به داده منزل/تماس و override باید در سطح action و query نیز enforce شوند؛ پنهان‌کردن منو کافی نیست.

### رابطه مشاهده/ویرایش
در `permission_edit_map()` باید برای هر جفت مدیریت/مشاهده رابطه parent/child تعریف شود، مانند `fleet.vehicle.view -> fleet.vehicle.manage` و `fleet.destination.view -> fleet.destination.manage`. مجوزهای عملیاتی غیر CRUD مانند approve, assign, override, audit نباید به‌صورت ضمنی از مجوز view نتیجه شوند.



## 7. وضعیت

- بررسی سورس واقعی: انجام شد.
- شناسایی ایرادهای مدل: انجام شد.
- اتصال رزروها به assignment و run: در مشخصات DDL اصلاح شد.
- چند اجرای سرویس در روز: با run_no پشتیبانی می‌شود.
- ماتریس پیشنهادی مجوزها: تدوین شد؛ هنوز در permissions.php پیاده‌سازی نشده است.
- Migration آزمایشی `migrations/043-fleet-core.sql`: ساخته شده؛ شامل ۳۲ جدول و ۸۵ FK.
- آزمون ایستای SQL: موفق؛ آزمون MySQL/MariaDB واقعی هنوز اجرا نشده.
- دیتابیس: دست‌نخورده.
- مرحله پنجم: باز و در حال تکمیل.


### تکمیل بازبینی ایستای سازگاری MySQL 5.7

بازبینی ماشینی تکمیلی روی آخرین محتوای `043-fleet-core.sql` انجام شد:
- نوع و signedness تمام ستون‌های FK با ستون مرجع، از جمله FKهای مرکب به `users` و `org_units`، تطبیق داده شد؛ مورد ناسازگار یا ستون مفقود پیدا نشد.
- ۳۲ جدول و ۱۳۶ تعریف index شناسایی شد.
- برآورد طول indexهای متنی با فرض utf8mb4 از سقف ۷۶۷ بایت قدیمی InnoDB عبور نمی‌کند؛ index حل‌نشده یا ستون index ناشناخته پیدا نشد.
- DDL از CHECK constraint وابسته به enforce موتور استفاده نمی‌کند؛ قواعد دامنه در service validator و transaction باید enforce شوند.
- نوع JSON استفاده شده و در MySQL 5.7 و MariaDB 10.4 موجود است، اما پذیرش نهایی همچنان نیازمند اجرای واقعی روی همان نسخه‌های هدف است.

این بررسی ایستا جایگزین اجرای موتور دیتابیس، بررسی collation در runtime، آزمون نصب/ارتقا و restore نیست.


## 8. بسته آزمون محلی Migration 043

برای فراهم‌کردن اجرای کنترل‌شده روی clone نسخه 1.63.12، دو فایل زیر افزوده شده‌اند:

- `tests/fleet/run-migration-043.ps1`
- `tests/fleet/README.md`

اسکریپت فقط روی نام دیتابیسی که به `_fleet_test` ختم شود اجرا می‌شود، وجود جدول‌های پایه `users` و `org_units` و نبود جدول‌های `fleet_*` را پیش‌شرط می‌گیرد، نسخه MySQL 5.7+ یا MariaDB 10.4+ را کنترل می‌کند، Migration را دو بار اجرا می‌کند و شمار جدول‌ها و FKها را با انتظار ۳۲ و ۸۵ می‌سنجد. رمز عبور در آرگومان خط فرمان یا گزارش قرار نمی‌گیرد و اسکریپت هیچ عملیات DROP/DELETE/restore خودکاری ندارد.

**وضعیت آزمون:** فقط harness و راهنمای اجرای محلی در شاخه ثبت شده‌اند. در محیط توسعه فعلی PowerShell و کلاینت/سرور MySQL یا MariaDB نصب نیست؛ بنابراین هنوز اجرای harness، آزمون موتور واقعی، نصب تازه، ارتقای کامل از طریق updater، failure injection و restore انجام نشده‌اند. تا دریافت گزارش PASS از محیط آزمایشی، Migration 043 پذیرفته‌شده تلقی نمی‌شود و مرحله پنجم باز می‌ماند.


### تکمیل کنترل‌های harness

در بازبینی بعدی، harness تقویت شد:
- خواندن هم‌زمان stdout و stderr کلاینت برای جلوگیری از قفل pipe در خروجی‌های حجیم.
- کنترل InnoDB بودن تمام ۳۲ جدول.
- مقایسه نام جدول‌های ایجادشده در اجرای اول و دوم، علاوه بر شمارش جدول و FK.
- ثبت تعداد جدول‌های InnoDB در گزارش JSON.

این موارد فقط کنترل‌های کد harness هستند؛ تا زمانی که اسکریپت روی clone واقعی اجرا نشود، نتیجه runtime محسوب نمی‌شوند.


### بازبینی قرارداد اجرای Migration در updater

تابع واقعی `system-update.php` و `backup_run_process()` در `backup.php` نیز دوباره بررسی شدند:
- updater فایل SQL را به‌عنوان ورودی استاندارد به کلاینت MySQL می‌دهد؛ پس از خروج موفق کلاینت، نام Migration را در `schema_updates` ثبت می‌کند.
- در صورت خطای کلاینت، ثبت Migration انجام نمی‌شود؛ اما چون DDL ممکن است implicit commit داشته باشد، ممکن است بخشی از جدول‌های پیش‌تر ساخته‌شده باقی بمانند.
- فایل آزمون محلی نیز SQL را از stdin به کلاینت می‌دهد و اجرای دوباره را می‌سنجد؛ اما برای حفاظت از اعتبارنامه‌ها از option file استفاده می‌کند و **جایگزین آزمون کامل `system-update.php`، backup و ثبت `schema_updates` نیست**.
- تشخیص جدول‌ها در harness به `LEFT(table_name, 6) = 'fleet_'` تغییر کرد تا به escapeهای `LIKE` یا SQL mode وابسته نباشد و فقط `BASE TABLE`ها شمرده شوند.

**نتیجه:** قرارداد اجرای SQL و ثبت Migration در updater از نظر کد بررسی شد، ولی بسته ZIP واقعی ناوگان و مسیر end-to-end updater هنوز ساخته/آزموده نشده است. این کار پس از آماده‌شدن فایل‌های اجرایی ماژول و در مرحله بسته‌بندی انجام می‌شود؛ پذیرش فعلی 043 همچنان منوط به اجرای موتور واقعی روی clone است.


### کنترل خط مبنای نسخه 1.63.12 در harness

برای جلوگیری از اجرای ناخواسته روی clone نسخه‌ای دیگر، پیش‌شرط آزمون سخت‌گیرانه‌تر شد: وجود جدول‌های پایه `users`، `org_units` و `schema_updates)، ثبت شدن `042-food-invoice-finalization-state.sql)، ثبت‌نشدن `043-fleet-core.sql) و نبود هر جدول پایه با پیشوند `fleet_`. این کنترل صرفاً از روی metadata و تاریخچه migration دیتابیس انجام می‌شود و هیچ داده‌ای را تغییر نمی‌دهد.


### تکمیل آزمون تطبیق دقیق جداول

Harness اکنون فقط به شمارش ۳۲ جدول اکتفا نمی‌کند؛ فهرست کامل و صریح ۳۲ نام جدول مصوب در آن ثبت شده و نام‌های واقعی پس از اجرای Migration با آن مقایسه می‌شوند. شمارش foreign keyها نیز مانند شمارش جدول‌ها با پیشوند صریح `LEFT(table_name, 6) = 'fleet_'` انجام می‌شود تا هیچ‌کدام به escape یا SQL mode وابسته نباشند. پس از اجرای دوم نیز تعداد جدول‌ها، FKها، Engine و نام جدول‌ها باید بدون تغییر بماند.

این کنترل‌ها همچنان آزمون ایستا/آماده‌سازی harness هستند؛ تا اجرای واقعی PowerShell و موتور دیتابیس، نتیجه runtime صادر نمی‌شود.


### کنترل manifest دقیق کلیدهای خارجی در harness

اسکریپت آزمون محلی علاوه بر شمارش ۸۵ قید، اکنون نام دقیق هر ۸۵ قید foreign key را از DDL مصوب به‌صورت manifest ثابت نگه می‌دارد و نام‌های واقعی را از `information_schema.referential_constraints` می‌خواند. اجرای اول باید دقیقاً با manifest تطبیق کند و پس از اجرای مجدد نیز همان مجموعه نام‌ها حفظ شود. این کنترل حذف/تغییر نام یک قید را حتی در صورت ثابت ماندن شمارش کل FKها آشکار می‌کند.

این مورد نیز یک کنترل ایستای harness است؛ تا اجرای واقعی اسکریپت در PowerShell و موتور MySQL/MariaDB، نتیجه runtime محسوب نمی‌شود.


### کنترل collation در اجرای آزمایشی

Harness اکنون علاوه بر Engine، مقدار `table_collation` تمام ۳۲ جدول را در اجرای اول و اجرای مجدد بررسی می‌کند و انتظار دقیق `utf8mb4_unicode_ci` دارد. این کنترل از تفاوت collation ناخواسته در زمان اجرا جلوگیری می‌کند؛ با این حال charset ستون‌ها و رفتار مقایسه/مرتب‌سازی در داده واقعی همچنان باید در آزمون موتور و تست‌های برنامه بررسی شود.
