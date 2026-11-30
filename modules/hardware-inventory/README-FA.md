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
