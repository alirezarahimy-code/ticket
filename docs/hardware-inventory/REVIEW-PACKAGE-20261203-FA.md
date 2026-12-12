# بررسی بستهٔ `ticket-update-1.63.13-hardware-inventory-20261203.zip`

تاریخ بررسی: ۲۰۲۶-۱۲-۱۲ · مبنا: همان شاخهٔ `arena/370656ad-ticket`

## ۱. آنچه در بسته هست

| مورد | مقدار |
|---|---|
| حجم | ۴۶۵٬۹۰۸ بایت |
| نسخه در manifest | `1.63.13` |
| فایل‌ها | ۱۰۰ (بستهٔ **فقط ماژول**، نه کل سامانه) |
| مهاجرت‌ها | ۸ فایل (۰۴۳ تا ۰۵۰) — هم در ریشهٔ `migrations/` و هم کپی‌شده در `files/migrations/` |
| exe ایجنت | **ندارد** |

## ۲. نسبت به بستهٔ ما (۱۴۴ فایل)

هر ۱۶ اصلاح آخر (بازبینی ۱ تا ۱۹) در این بسته هم هست: `$inboxResults`، بنر LDAP،
`hwi_agent_package_ready()`، `hwi_is_https()`، کارت نگهداشت داده، مهاجرت ۰۵۰،
تشخیص نصب تحمل‌پذیر، حذف `hwi_stream_csv` و پنجرهٔ صفحه‌بندی.

**۴۴ فایل اضافه دارد** که در بستهٔ ما نیست:

- ویزارد نصب و راه‌اندازی: `INSTALL-INVENTORY.cmd`، `Install-Inventory.ps1` (۲۷۹ خط)، `00-INSTALL-1.63.13-FA.txt`
- ابزار آماده‌سازی: `tools/hardware-inventory/Prepare-Agent.php` (ذخیرهٔ endpoint + ثبت رایانه + توکن)
- سنجش و آمادگی: `Test-InventoryReadiness.php`، `Measure-AgentPerformance.ps1`
- آزمون‌ها: ۱۸ فایل (`tests/hardware-inventory-agent-smoke/*` شامل Mock HTTPS و آزمون rollback نصب‌کننده،
  و ۱۰ آزمون PHP برای API/مهاجرت/صفحه/updater)
- صف نصب: `DeploymentQueue.php`، `run-hardware-inventory-deployment-worker.php`،
  `Register-Deployment-WorkerTask.ps1`، `Initialize-DeploymentQueueKey.ps1`
- ابزار امضای داخلی: `Initialize-InternalCodeSigning.ps1`، `Install-InternalCodeSigningTrust.ps1`
- مستندات ۱.۶۳.۱۲ و ۱.۶۳.۱۴
- افزودن `hwi_agent_list_html()` در `Page.php` (نمایش بهتر فهرست Agentها)

## ۳. ایرادهای مسدودکنندهٔ همین بسته

### ۳.۱ صف نصب عملاً مرده است (مهم)
`DeploymentQueue.php` به جدول‌های `hardware_inventory_deployment_batches` و
`hardware_inventory_deployment_jobs` نیاز دارد، ولی:
- هیچ‌یک از ۸ مهاجرت این جدول‌ها را نمی‌سازد،
- خود `DeploymentQueue.php` تابع `ensureSchema()` ندارد،
- `DomainIntegration.php` هیچ ارجاعی به صف ندارد (`hwi_domain_enqueue_selected` صدا زده نمی‌شود).

نتیجه: دکمهٔ نصب هیچ کاری را در صف نمی‌گذارد و کارگر همیشه «۰ کار» پردازش می‌کند.
همین جدول‌ها در نصب فعلی شما از فایل قدیمی `049-hardware-inventory-deployment-queue.sql` آمده‌اند
که در این بسته نیست — یعنی همان شمارهٔ ۰۴۹ تکراری.

### ۳.۲ مهاجرت‌ها دو بار در بسته‌اند
`migrations/*.sql` هم در ریشه (برای updater) و هم در `files/migrations/*` (که در ریشهٔ برنامه کپی می‌شود).
دومی اضافی است و شمارش/مقایسهٔ نسخه‌ها را مبهم می‌کند.

### ۳.۳ نسخه ناهمخوان
`VERSION` = ۱.۶۳.۱۳ ولی مستندات ۱.۶۳.۱۲ و ۱.۶۳.۱۴ داخل بسته است.

### ۳.۴ صف نصب بدون زمان‌بندی راه نمی‌افتد
حتی اگر جدول‌ها ساخته شوند، `run-hardware-inventory-deployment-worker.php` باید با
Scheduled Task یا cron اجرا شود؛ نصب‌کننده این کار را خودکار انجام نمی‌دهد.

### ۳.۵ ابزار امضای داخلی، تغییر سیاست امنیتی سیستم است
`Install-InternalCodeSigningTrust.ps1` یک CA داخلی را به Trust Store رایانه‌ها اضافه می‌کند.
این تصمیم سازمانی است و نباید بی‌صدا در بستهٔ نصب باشد.

## ۴. پیشنهاد ادغام

| بخش | تصمیم پیشنهادی |
|---|---|
| `Install-Inventory.ps1` + `INSTALL-INVENTORY.cmd` + `00-INSTALL…` | ✅ وارد بستهٔ ما شود |
| `Prepare-Agent.php` | ✅ وارد شود (کار روزمره را ساده می‌کند) |
| `Test-InventoryReadiness.php`، `Measure-AgentPerformance.ps1` | ✅ وارد شود |
| ۱۸ فایل آزمون | ✅ وارد شود (پوشهٔ `tests/` در بسته ضرری ندارد) |
| `DeploymentQueue.php` + worker + task + key | ⛔ تا وقتی مهاجرت جدول‌ها و اتصال به دکمهٔ نصب اضافه نشود، وارد نشود |
| ابزار CA داخلی | ⚠️ فقط با تأیید صریح شما |
| `files/migrations/*` | ⛔ حذف شود (تکرار) |
| مستندات ۱.۶۳.۱۲ / ۱.۶۳.۱۴ | ⛔ وارد نشود (گمراه‌کننده) |

اگر صف نصب را می‌خواهید، کار لازم: مهاجرت ۰۵۱ برای دو جدول، اتصال `hwi_domain_enqueue_selected`
به دکمهٔ نصب، و ثبت Scheduled Task در نصب‌کننده. در غیر این صورت، ساده‌تر است حذف شود.

## ۵. فایل ۳۳ مگابایتی Agent

محدودیت وب‌سایت GitHub برای هر فایل ۲۵ مگابایت است؛ به همین دلیل آپلود رد می‌شود.
راه درست: **Release asset** (محدودیت ۱۰۰ مگابایت برای هر فایل):

```
gh release create hwi-agent-1.63.13 .\HardwareInventory.Agent.exe ^
   --title "Hardware Inventory Agent 1.63.13" --notes "self-contained win-x64"
```

فایل را نباید داخل مخزن گذاشت: هر بار clone/کپی سنگین می‌شود و سقف مخزن را پر می‌کند.
هش SHA-256 همان فایل را در صفحهٔ تنظیمات ماژول بگذارید تا نصب‌کننده آن را pin کند.
