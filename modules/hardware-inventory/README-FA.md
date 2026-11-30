# ماژول مستقل شناسنامه سخت‌افزاری

این پوشه مالک پیاده‌سازی جدید Hardware Inventory است. کد قدیمی inventory.php و api/inventory.php فقط برای سازگاری تاریخی باقی می‌مانند و وابستگی اجرایی این ماژول نیستند.

## اجزا
- migrations/043-hardware-inventory-core.sql: جداول مستقل Agent، Snapshot، Event و Nonce.
- migrations/044-hardware-inventory-notes-and-tags.sql: برچسب‌ها و یادداشت‌های دستی دستگاه.
- api/hardware-inventory.php: دریافت امن و idempotent داده از Agent.
- tools/create-hardware-inventory-agent.php: ساخت هویت و توکن یک Agent از CLI؛ توکن فقط یک بار چاپ می‌شود.
- tools/manage-hardware-inventory-agent.php: چرخش و ابطال امن توکن Agent.
- agent/HardwareInventory.Agent: Windows Service مبتنی بر .NET 10، جمع‌آوری WMI، صف SQLite آفلاین و ارسال مجدد.

## استقرار مرحله‌ای
1. از پایگاه‌داده نسخه پشتیبان بگیرید.
2. migrationهای 043 و 044 را روی محیط آزمایشی اجرا کنید.
3. از ریشه سامانه اجرا کنید: php tools/create-hardware-inventory-agent.php --label="نام دستگاه".
4. شناسه Agent و توکن چاپ‌شده را فقط در فرایند نصب امن Agent وارد کنید.
5. Agent را با endpoint نهایی HTTPS تنظیم و به‌صورت Windows Service نصب کنید.
6. برای چرخش توکن: php tools/manage-hardware-inventory-agent.php --rotate=AGENT-UUID و برای ابطال: php tools/manage-hardware-inventory-agent.php --revoke=AGENT-UUID.
7. برای نصب مجدد، نصب‌کننده Agent را اجرا کنید؛ توکن در prompt مخفی پرسیده می‌شود و با DPAPI محافظت می‌شود.
8. دریافت را در جدول‌های hardware_inventory_agents و hardware_inventory_snapshots بررسی کنید.

## قرارداد داده
هر برداشت یک JSON کامل و مستقل است. سرور بر اساس SHA-256 از payload تکرارهای یکسان را حذف می‌کند. Nonce یکتا، بازپخش درخواست HTTP را رد می‌کند. Agent تا دریافت پاسخ موفق، داده را در SQLite نگه می‌دارد. داده‌های این ماژول در جدول‌های مستقل ذخیره می‌شوند؛ هیچ ستون یا رکوردی از جدول قدیمی assets را تغییر نمی‌دهند.


- Agent به‌صورت Windows Service با نام ثابت `TicketHardwareInventory` نصب می‌شود؛ نصب‌کننده اجرای elevated را الزام می‌کند، UUID و HTTPS را اعتبارسنجی می‌کند و خطاهای ساخت/راه‌اندازی سرویس را گزارش می‌دهد.
- فهرست نرم‌افزارها از رجیستری Uninstall در هر دو نمای ۳۲ و ۶۴ بیتی HKLM و hive کاربران بارگذاری‌شده در HKU خوانده می‌شود؛ HKCU حساب LocalSystem به‌اشتباه به‌عنوان کاربر تعاملی گزارش نمی‌شود. پروفایل‌هایی که hive آن‌ها بارگذاری نشده باشد در این برداشت رجیستری دیده نمی‌شوند.

## منابع و مجوزها
پیاده‌سازی این ماژول مستقل و تازه‌نویسی شده است؛ از این پروژه‌ها فقط برای مقایسهٔ قابلیت‌ها و الگوهای معماری استفاده شده و کد آن‌ها در این شاخه کپی یا vendored نشده است:
- [Windows Inventory Lite](https://github.com/didimozg/windows-inventory-lite) — MIT.
- [Marco](https://github.com/djlactose/Marco) — MIT.
- [GLPI Agent](https://github.com/glpi-project/glpi-agent) — GPL-2.0.
- [OCS Inventory Windows Agent](https://github.com/OCSInventory-NG/WindowsAgent) — GPL-2.0؛ فایل مجوز Agent وابستگی‌های ثالث همراه را جداگانه مشمول مجوزهای خودشان می‌داند.
- [osquery](https://github.com/osquery/osquery) — Apache-2.0 OR GPL-2.0-only.
- [Wazuh](https://github.com/wazuh/wazuh) — مجوز برحسب جزء متفاوت است؛ بخش اصلی GPL-2.0 و موتور جدید AGPL-3.0-or-later/dual-licensed.

هیچ کد GPL/AGPL از این پروژه‌ها وارد ماژول نشده است. در صورت افزودن کد یا باینری ثالث، نسخه، فایل مجوز، copyright و اعلان‌های وابستگی باید پیش از توزیع ثبت شوند.

## وضعیت فعلی
این commit هسته دریافت و صف محلی Agent را اضافه می‌کند. صفحهٔ جستجو و مشاهدهٔ شناسنامه، قطعات، نرم‌افزارها، OU و GPO به منوی سامانه متصل شده است. کد جمع‌آوری LDAP/RSOP نیز اضافه شده، اما اعتبارسنجی روی Domain Controller واقعی، ویرایش دستی مشخصات قطعات و ثبت گردش‌کار تعمیرات، سخت‌سازی نصب در مقیاس سازمانی و بسته MSI امضاشده هنوز باقی است؛ نباید این موارد را آماده بهره‌برداری اعلام کرد.


## شناسنامه کامل دستگاه (نسخه 1.63.14)

- ساختار شناسنامه از تعریف ۷۶ فیلد موجود در `asset-profile.php` اقتباس شده است: ۵۱ فیلد خودکار و ۲۵ فیلد دستی.
- داده‌های خودکار از آخرین Snapshot Agent خوانده می‌شوند و با دریافت Snapshot جدید به‌روزرسانی می‌شوند.
- فیلدهای دستی در جدول مستقل `hardware_inventory_profiles` نگهداری می‌شوند و با برداشت‌های بعدی پاک یا بازنویسی نمی‌شوند.
- خروجی Excel برای شناسنامه و چاپ مرورگر (از جمله ذخیره PDF) در صفحه دستگاه در دسترس است.
- برای ارتقای نصب موجود، مهاجرت افزایشی `045-hardware-inventory-profiles.sql` را از بسته به‌روزرسانی اجرا کنید. نصب تازه نیز از `schema.sql` همین جدول را دریافت می‌کند.
- مقادیر سخت‌افزاری یا دامین که Agent/دسترسی ویندوز قادر به خواندنشان نباشد، به‌صورت «در برداشت موجود نیست» نشان داده می‌شوند؛ مقدار ساختگی تولید نمی‌شود.

- ثبت و مدیریت Agent از داخل صفحه ماژول انجام می‌شود؛ توکن فقط یک‌بار پس از ایجاد/چرخش نمایش داده می‌شود.


## تکمیل پایداری و نگهداری در نسخه 1.63.15

- داشبورد تعداد کل دستگاه‌ها، فعال/غیرفعال، ارتباط قدیمی‌تر از ۴۸ ساعت و آخرین دریافت را مستقل از فیلتر جستجو نمایش می‌دهد.
- فرمان نگهداری اطلاعات در tools/maintain-hardware-inventory.php فقط CLI است و به‌صورت پیش‌فرض Dry Run اجرا می‌شود. برای حذف باید --execute صریحاً تعیین شود.
- پاک‌سازی Snapshotها حداقل آخرین سه برداشت هر دستگاه را حفظ می‌کند. یادداشت‌ها، برچسب‌ها و فیلدهای دستی حذف نمی‌شوند.
- صف SQLite Agent سقف پیش‌فرض ۱۰٬۰۰۰ برداشت دارد و در زمان پرشدن، داده تأییدنشده را حذف نمی‌کند.
- Agent فقط پس از دریافت JSON با ok=true و acknowledged=true صف را ACK و حذف می‌کند.
- جزئیات نصب و ارتقا در docs/HARDWARE-INVENTORY-1.63.15-RELEASE-FA.md درج شده است.
