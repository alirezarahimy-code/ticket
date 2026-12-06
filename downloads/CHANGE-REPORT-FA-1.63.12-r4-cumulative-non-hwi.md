# گزارش تغییرات — بستهٔ تجمیعی ۱٫۶۳٫۱۲ (ویرایش چهارم / r4)

**فایل بسته:** `ticket-update-1.63.12-r4-cumulative-non-hwi-20261204.zip`
**نسخه:** ۱٫۶۳٫۱۲ (بدون تغییر شمارهٔ نسخه؛ فقط ویرایش بسته)
**حداقل نسخهٔ مبدأ:** ۱٫۶۳٫۷
**مهاجرت‌ها:** `042-food-invoice-finalization-state.sql` (همان مهاجرت idempotent پیشین — Zero-DDL جدید ندارد)
**پایه:** بستهٔ کامل تجمیعی ۱٫۶۳٫۱۱-r1 + اصلاحات r1، r2 و r3

---

## ۱) صورت مسئله (گزارش کاربر پس از جابه‌جایی سرور از سرور ۱ به سرور ۲)

1. **فونت چاپ فیش به‌هم ریخته است.** در «تنظیمات/طراحی فیش» ظاهر درست است، اما روی کاغذ چاپ‌شده فونت **Tahoma و خیلی درشت** است.
2. **Worker کار نمی‌کند** و آزمون سلامت می‌گوید: «تسک `food-ticket-worker` با این نام پیدا نشد (ممکن است نام دیگری داشته باشد)».

---

## ۲) ریشه‌یابی

### باگ ۱ — فونت چاپ (تأییدشده با کد و با علامت گزارش‌شده)

- چاپ فیش، تصویری است که **سرور** با GD/FreeType می‌سازد: `food_ticket_tpl_render_gd()`.
- انتخاب فونت در `food_ticket_tpl_find_font()` این ترتیب را داشت: «فونت قالب → Tahoma → Arial».
- فونت قالب (مثلاً **B Nazanin**) فایل TTF نداشت و روی سرور جدید هم نصب نبود؛ بنابراین GD **بی‌صدا** به **Tahoma** می‌افتاد.
- عرض و ارتفاع Tahoma در یک pt از B Nazanin بزرگ‌تر است؛ نتیجه: فیش **Tahoma و درشت** — دقیقاً همان چیزی که روی کاغذ دیده شد.
- «تنظیمات درست بود» چون بوم طراحی در **مرورگر** و با فونت نصب‌شده روی **رایانهٔ کاربر** رسم می‌شود (`font-family:'B Nazanin',Tahoma`)، نه با فونت سرور. یعنی پیش‌نمایش و چاپ از دو منبع فونت متفاوت می‌آمدند.
- مسیر چاپ شبکه می‌توانست بی‌صدا به رندرر قدیمی متنی (`food_ticket_np_send_event` با `font_px` ثابت) هم بیفتد؛ آن مسیر هم فقط Tahoma/Arial می‌شناخت.
- هیچ‌کدام از این جانشینی‌ها در لاگ چاپ ثبت نمی‌شد؛ پس علت پیدا نبود.

### باگ ۲ — نام تسک Worker (تأییدشده با کد)

- نصب‌کنندهٔ رسمی تسک را با نام **`FoodTicket-Worker`** می‌سازد (`install-food-worker-SERVICE.ps1`، `status-food-worker-SERVICE.ps1`، `restart-food-worker-SERVICE.bat`).
- اما `food-ticket-selftest.php` نام **`food-ticket-worker`** را با `schtasks /Query /TN` می‌پرسید؛ این نام هرگز وجود ندارد.
- نتیجه: حتی وقتی Worker سالم نصب و در حال اجرا بود، آزمون سلامت هشدار «تسک پیدا نشد» می‌داد. ابزارهای `tools/diagnose_food_worker.php` و `tools/diagnose_food_full.php` هم نام قدیمی `Food Ticket PHP Worker` را می‌پرسیدند.

---

## ۳) اصلاحات این ویرایش

### الف) فونت چاپ: قطعی، قابل‌تشخیص و هم‌خوان با طراحی

1. **فونت فارسی همراه سامانه:** `assets/fonts/Vazirmatn-Regular.ttf` و `assets/fonts/Vazirmatn-Bold.ttf` به بسته اضافه شد (تبدیل‌شده از همان `woff2` موجود سامانه؛ شامل ۲۱۳ گلیف Arabic Presentation Forms-B که رندرر GD لازم دارد).
2. **ترتیب جدید انتخاب فونت:** `storage/fonts/` → `assets/fonts/` (Vazirmatn) → فونت‌های ویندوز → Tahoma/Arial. یعنی روی سروری که فونت فارسی ندارد، **Vazirmatn** چاپ می‌شود، نه Tahoma.
3. **پشتیبانی از فونت دلخواه مدیر:** هر فایل TTF/OTF در `storage/fonts/` اولویت اول است و نیازی به نصب فونت در ویندوز نیست؛ نام‌های رایج فارسی (`B Nazanin`, `B Titr`, `B Yekan`, `B Mitra`, …) با نام فایل‌های متعارفشان جست‌وجو می‌شوند.
4. **ثبت جانشینی فونت:** نگاشت «درخواست‌شده → واقعی» ساخته می‌شود و در لاگ چاپ به‌شکل `font=B Nazanin→Vazirmatn` و در «آزمون جامع کارگر/چاپ» نمایش داده می‌شود.
5. **چاپ شبکه هرگز بی‌صدا به رندرر قدیمی نمی‌افتد:** `food_ticket_send_raw_payload()` در صورت نیاز `food-ticket-templates.php` را همان‌جا بارگذاری می‌کند؛ اگر باز هم مجبور به مسیر قدیمی یا مسیر متنی ویندوز شود، در `app_error_log` صریح ثبت می‌شود.
6. **بوم طراحی = چاپ واقعی:** `food-designer.js` نگاشت فونت واقعی سرور را از پاسخ «پیش‌نمایش واقعی» می‌گیرد و همان خانواده را در بوم رسم می‌کند (`fdCssFont` / `PrintVazirmatn`). پیش از این، بوم با فونت رایانهٔ کاربر و چاپ با فونت سرور رسم می‌شد.
7. **چاپ صف ویندوز:** اگر درایور فونت دیگری به کار ببرد، در لاگ چاپ و لاگ برنامه ثبت می‌شود (GDI+ فقط فونت‌های نصب‌شده را می‌بیند).

### ب) Worker و Task Scheduler

1. آزمون سلامت دیگر نام ساختگی `food-ticket-worker` را نمی‌پرسد؛ یک‌بار `schtasks /Query /FO CSV /NH` می‌گیرد و:
   - نام رسمی `FoodTicket-Worker` و نام‌های قدیمی را (بدون حساسیت به حرف بزرگ/کوچک) پیدا می‌کند و **نام واقعی** را گزارش می‌دهد؛
   - اگر نام دیگری داشت، تسک‌های مشابه (food/ticket/worker) را فهرست می‌کند؛
   - اگر هیچ‌کدام نبود، راهنمای نصب درست را نشان می‌دهد.
2. وجود `cron/food_ticket_worker.php` و `run-food-worker-service.cmd` جداگانه بررسی می‌شود (تسک هست ولی فایل اجرایی نیست = چاپ نمی‌کند).
3. پیام راهنما هم اصلاح شد: «آخرین نتیجهٔ اجرای تسک FoodTicket-Worker را ببینید».
4. `tools/diagnose_food_worker.php` و `tools/diagnose_food_full.php` حالا نام رسمی و نام قدیمی را هر دو امتحان می‌کنند.
5. **راه‌انداز Worker خودمکان‌یاب شد:** `run-food-worker-service.cmd` قبلاً مسیر را ثابت روی `C:\xampp\htdocs\ticket` و `C:\xampp\php\php.exe` داشت. اگر پوشهٔ برنامه در سرور ۲ جای دیگری باشد (یا مسیر PHP فرق کند)، تسک بدون هیچ پیامی بلافاصله تمام می‌شد — یعنی «Worker کار نمی‌کند» حتی وقتی تسک سالم ثبت شده بود. اکنون مسیر از محل خود فایل (`%~dp0`) گرفته می‌شود و `php.exe` به‌ترتیب از `FOOD_PHP`، `php` همراه برنامه، مسیرهای رایج XAMPP/Laragon/WAMP و در آخر `PATH` پیدا می‌شود. اگر پیدا نشد یا `config.php` نبود، در `storage/food_ticket_logs/worker-YYYYMMDD.log` خط `FATAL …` نوشته می‌شود و اجرا با کد خطا تمام می‌شود (به‌جای حلقهٔ بی‌پایان).
6. **نمایش لاگ راه‌انداز در آزمون سلامت:** آخرین خط `worker-*.log` (شامل `BOOT root=… php=… config=…`) نمایش داده می‌شود؛ پس روی سرور ۲ بی‌درنگ معلوم می‌شود مسیر یا php اشتباه است یا نه. اگر حساب وب‌سایت اجازهٔ خواندن فهرست Task Scheduler را نداشته باشد، پیام «پیدا نشد» دیگر به‌صورت هشدار گمراه‌کننده نشان داده نمی‌شود و صریح می‌گوید دسترسی کافی نیست.

### ج) گزارش‌های داخل سامانه

- `help-guide.php`: دو بخش تازه — «فونت چاپ فیش و هم‌خوانی با پیش‌نمایش» و «نام تسک Worker در Task Scheduler».
- `chatbot.php`: دو پاسخ تازه (`food_print_font` و `food_worker_task_name`).
- `lib/release-notes.php`: ویرایش `20261204-r4` با توضیح جانشینی فونت و نام تسک.

---

## ۴) کارهایی که مدیر باید پس از نصب انجام دهد

1. پیش از نصب، از فایل‌ها و پایگاه داده پشتیبان بگیرید.
2. بسته را نصب کنید؛ سپس صفحه را با **Ctrl+F5** تازه کنید.
3. «سامانه مدیریت غذا ← تنظیمات ← طراحی فیش» را باز کنید و یک‌بار **«به‌روزرسانی پیش‌نمایش»** را بزنید. زیر تصویر باید فونت واقعی سرور نوشته شود:
   - اگر نوشت `font: B Nazanin → Vazirmatn` یعنی فونت قالب روی سرور نبوده و Vazirmatn جانشین شده است؛ چاپ هم دقیقاً همان است.
   - اگر ظاهر دقیق B Nazanin را می‌خواهید، فایل `BNazanin.ttf` را در `storage/fonts/` سرور کپی کنید.
4. «اتصال پایگاه‌ها ← آزمون جامع کارگر/چاپ» را ببینید:
   - ردیف «زمان‌بند ویندوز» نام واقعی تسک را نشان می‌دهد؛
   - بخش «فونت‌های چاپ قالب» فونت هر المان و مسیر TTF واقعی را فهرست می‌کند.
5. اگر Worker سالم نیست، روی سرور با دسترسی Administrator: `install-food-worker-SERVICE.bat` و سپس `status-food-worker-SERVICE.bat`.

> نکته: برای اعمال فونت جدید روی فیش‌های بعدی، نیازی به راه‌اندازی مجدد چاپگر نیست؛ Worker در چرخهٔ بعدی همان تنظیمات را می‌خواند. اگر Worker را ری‌استارت کردید، از `restart-food-worker-SERVICE.bat` استفاده کنید (نام تسک در آن از قبل `FoodTicket-Worker` است).

---

## ۵) آزمون‌ها

### اجراشده و موفق

- `python3 -m unittest tests.test_food_print_font_and_worker_task_static` → ۱۳ آزمون OK
- `tests/test_release_1_63_12_cumulative_non_hwi.py` → سازگاری بسته، مانیفست، SHA-256 و مهاجرت ۰۴۲ (۸۱ فایل)
- `tests/test_version_source_of_truth_static.py` → VERSION = 1.63.12
- `tests/test_request_center_it_client_asset_static.py`، `test_route_security_static.py`، `test_release_1_62_14_service_actions_static.py`، `test_release_1_62_15_service_modal_fix_static.py`، `test_asset_identity_ui_static.py`، `test_logging_system_contract.py`، `test_delivery_link_contract_static.py`
- توازن توکن‌های PHP و `node --check` روی `food-ticket-web/assets/food-designer.js`

### تأییدنشده در سندباکس فعلی

- اجرای واقعی PHP در سندباکس ممکن نیست (PHP CLI نصب نیست)؛ بنابراین **چاپ واقعی روی چاپگر** و **اجرای واقعی Task Scheduler** فقط پس از نصب روی سرور قابل تأیید است. کدهای تغییر‌یافته از نظر ساختار و توازن توکن بررسی شده‌اند، اما اجرای زمان‌اجرا تأییدنشده است.
- صحت رندر TTF با GD روی سرور ویندوز (فونت همراه سامانه) در سندباکس قابل آزمون نیست.

---

## ۶) فایل‌های تغییر‌یافته در این ویرایش

```
VERSION (بدون تغییر مقدار)
assets/fonts/README.md
assets/fonts/Vazirmatn-Bold.ttf        (جدید)
assets/fonts/Vazirmatn-Regular.ttf     (جدید)
chatbot.php
food-ticket-netprint.php
food-ticket-runtime.php
food-ticket-selftest.php
food-ticket-templates.php
food-ticket-web/assets/food-designer.js
help-guide.php
lib/release-notes.php
tests/test_food_print_font_and_worker_task_static.py   (جدید)
tests/test_release_1_63_12_cumulative_non_hwi.py
run-food-worker-service.cmd
tests/test_release_1_63_12_cumulative_non_hwi.py
tools/build_release_1_63_12.py
tools/diagnose_food_full.php
tools/diagnose_food_worker.php
```

بسته‌های r1، r2 و r3 در `downloads/` دست‌نخورده باقی می‌مانند؛ صفحهٔ `downloads/index.html` فقط به همین بسته (r4) اشاره می‌کند.
