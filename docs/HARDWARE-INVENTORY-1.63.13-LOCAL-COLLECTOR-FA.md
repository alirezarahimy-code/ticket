# استخراج شناسنامه با Collector محلی (مدل GLPI) — نسخهٔ ۱.۶۳.۱۳

## ایدهٔ کار
روی هر رایانه یک اسکریپت PowerShell **به‌صورت محلی** اطلاعات را از WMI و رجیستری می‌خواند و یک فایل JSON در پوشهٔ اشتراکی سرور می‌گذارد. سرور تیک آن فایل‌ها را بررسی و ذخیره می‌کند و صفحهٔ شناسنامه، ۷۶ فیلد را از آخرین برداشت پر می‌کند. فیلدهای دستی (از جمله شماره اموال) هرگز توسط این مسیر تغییر نمی‌کنند.

نیازی به این‌ها نیست: exe، امضای دیجیتال، HTTPS، تایپ رمز، WinRM یا DCOM از سرور به کلاینت.

## مرحلهٔ ۰ — آزمون روی یک رایانه (بدون هیچ تنظیم شبکه‌ای)
1. روی یک رایانهٔ ویندوزی، PowerShell را **به‌عنوان Administrator** باز کنید و `Collect-HardwareInventory.ps1` را کنارش بگذارید.
2. اجرا:
   `powershell -ExecutionPolicy Bypass -File .\Collect-HardwareInventory.ps1 -OutFile C:\Temp\pc.json`
3. در صفحهٔ «Hardware Inventory» ← کارت «استخراج شناسنامه» ← «بارگذاری دستی فایل شناسنامه» ← `pc.json`.
4. شناسنامه را باز کنید. اگر فیلدی خالی بود، در همان صفحه کنار آن «بررسی ناموفق (دلیل)» یا «بدون داده» دیده می‌شود. لاگ: `C:\ProgramData\TicketHardwareInventory\collector.log`.

این مرحله ثابت می‌کند «جمع‌آوری محلی + ذخیره + نگاشت فیلدها» کار می‌کند. تا این مرحله موفق نشده، سراغ GPO نروید.

## مرحلهٔ ۱ — پوشه‌ها و اشتراک روی سرور
سرور باید عضو دامنه باشد (برای دادن دسترسی به گروه Domain Computers). اگر نیست، پوشهٔ ورودی را روی یک سرور فایل دامنه بسازید و مسیر UNC آن را در `config.php` تیک (بخش «تنظیم مسیر در تیک» پایین‌تر) بگذارید.

در CMD سرور (به‌عنوان Administrator؛ `CORP` را با نام دامنه عوض کنید و `APACHEUSER` را با حسابی که سرویس Apache/زمپ با آن اجرا می‌شود):

```
mkdir D:\hwi-inbox
mkdir D:\hwi-tools
copy Collect-HardwareInventory.ps1 D:\hwi-tools\
copy Install-HardwareInventory.ps1 D:\hwi-tools\
net share hwi-inbox$=D:\hwi-inbox /GRANT:"CORP\Domain Computers",CHANGE
net share hwi-tools$=D:\hwi-tools /GRANT:"CORP\Domain Computers",READ
icacls D:\hwi-inbox /inheritance:r /grant "SYSTEM:(OI)(CI)F" "Administrators:(OI)(CI)F" "CORP\Domain Computers:(OI)(CI)(W)" "APACHEUSER:(OI)(CI)M"
icacls D:\hwi-tools /inheritance:r /grant "SYSTEM:(OI)(CI)F" "Administrators:(OI)(CI)F" "CORP\Domain Computers:(OI)(CI)(RX)"
```

معنی دسترسی‌ها: رایانه‌ها فقط می‌توانند فایل **بسازند** (نه بخوانند، فهرست ببینند یا حذف کنند) و از پوشهٔ ابزار فقط **بخوانند**. **تنظیم مسیر در تیک:** تیک فایل `.env` را برای PHP نمی‌خواند. فایل `config.php` تیک (کنار `index.php`) را باز کنید و داخل آرایهٔ اصلی، کنار کلیدهای `app` و `database`، این کلید را اضافه کنید:

```php
'hardware_inventory' => ['inbox_dir' => 'D:/hwi-inbox'],
```

بعد از ذخیره، نیازی به ریستارت نیست. اگر این کلید را نگذارید، پوشهٔ پیش‌فرض `storage/hardware-inventory-inbox` (داخل برنامه) استفاده می‌شود؛ در هر حالت سامانه خودکار یک فایل `.htaccess` با `Require all denied` داخل پوشه می‌سازد تا فایل‌ها از وب قابل خواندن نباشند. **بهتر است پوشه بیرون از `htdocs` باشد.** حساب سرویس Apache باید به پوشه دسترسی Modify داشته باشد (در `icacls` بالا `APACHEUSER`).

## مرحلهٔ ۲ — آزمون از یک رایانهٔ دامنه
روی یک رایانهٔ دامنه (Administrator):
```
powershell -ExecutionPolicy Bypass -File \\SERVER\hwi-tools$\Install-HardwareInventory.ps1 -ToolsShare \\SERVER\hwi-tools$ -InboxPath \\SERVER\hwi-inbox$ -RunNow
```
حدود یک دقیقه بعد فایل در `D:\hwi-inbox` ظاهر می‌شود. فایل‌های کمتر از ۶۰ ثانیه عمداً در همان نوبت پردازش نمی‌شوند. در صفحه «دریافت و پردازش شناسنامه‌های رسیده» را بزنید.

## مرحلهٔ ۳ — استقرار برای همهٔ رایانه‌ها با GPO
Group Policy Management ← GPO جدید روی OUی رایانه‌ها ← Computer Configuration ← Policies ← Windows Settings ← Scripts ← **Startup** ← تب PowerShell Scripts ← Add:
- Script Name: `\\SERVER\hwi-tools$\Install-HardwareInventory.ps1`
- Script Parameters: `-ToolsShare \\SERVER\hwi-tools$ -InboxPath \\SERVER\hwi-inbox$`
- (توصیه‌شده) افزودن `-CollectorSha256 <مقدار نمایش‌داده‌شده در «تنظیمات و امنیت»>` تا فقط همان نسخهٔ Collector نصب شود.

با هر بوت، اسکریپت آخرین Collector را کپی می‌کند و دو Scheduled Task (روزانه ۱۲:۳۰ و هنگام بوت، با هویت SYSTEM) می‌سازد. برای به‌روزرسانی Collector فقط فایل `D:\hwi-tools\Collect-HardwareInventory.ps1` را عوض کنید؛ با بوت بعدی همه می‌گیرند. روی رایانه‌های روشن، `gpupdate /force` و ریستارت یا انتظار تا بوت بعدی لازم است.

## بخش‌های صفحهٔ Hardware Inventory
نوار تب بالای صفحه:
- **رایانه‌ها و شناسنامه:** فهرست رایانه‌ها، دریافت شناسنامه‌ها، اتصال به AD، شناسنامهٔ کامل ۷۶ فیلدی هر رایانه (چاپ/PDF/Excel).
- **موجودی نرم‌افزار:** همهٔ نرم‌افزارهای ناوگان با تعداد رایانه و نسخه‌ها؛ با کلیک روی هر نرم‌افزار، فهرست رایانه‌هایش. آمار تا ۱۵ دقیقه در حافظهٔ موقت می‌ماند و با هر برداشت جدید خودکار تازه می‌شود.
- **گزارش‌ها و خروجی:** CSV (باز شدن مستقیم در Excel): شناسنامهٔ کامل همهٔ رایانه‌ها (۷۶ ستون)، موجودی نرم‌افزار، رایانه‌های بدون ارتباط اخیر، و **پوشش دامنه** (کدام رایانه‌های AD هنوز شناسنامه ندارند). نیاز به مجوز `hardware_inventory.export`.
- **تاریخچه و Audit:** آخرین ۲۰۰ رخداد ماژول با فیلتر نوع. خروجی‌ها و دانلودها در «لاگ سامانه» ثبت می‌شوند.
- **تنظیمات و امنیت:** وضعیت پوشهٔ ورودی، تعداد هویت‌ها، قواعد پذیرش، دانلود فایل‌های راه‌اندازی، و آخرین فایل‌های ردشده با دلیل.

برای دیدن اینکه کدام رایانه‌ها هنوز گزارش نداده‌اند: «گزارش‌ها و خروجی» ← «پوشش دامنه».

## استفادهٔ روزمره
- دکمهٔ «دریافت و پردازش شناسنامه‌های رسیده» همهٔ فایل‌های رسیده را می‌گیرد. هر فایل فقط وقتی پذیرفته می‌شود که رایانه در Active Directory **فعال** باشد، هویتش لغو نشده باشد و ساختار JSON معتبر باشد. فایل‌های ردشده در `rejected\` با فایل `.reason.txt` می‌مانند و فایل‌های پذیرفته در `processed\` (۳۰ روز).
- برای اجرای فوری روی یک رایانه: `schtasks /Run /TN TicketHardwareInventory-Daily` (روی همان رایانه).
- رایانهٔ آفلاین: فایل در `C:\ProgramData\TicketHardwareInventory\outbox` می‌ماند (حداکثر ۵ فایل) و در اجرای بعدی ارسال می‌شود.

## عیب‌یابی
| نشانه | بررسی |
|---|---|
| فایلی در inbox نمی‌آید | `C:\ProgramData\TicketHardwareInventory\collector.log` و `install.log` روی رایانه؛ آیا `\\SERVER\hwi-inbox$` از آن رایانه باز می‌شود؟ دسترسی Domain Computers؟ |
| فایل می‌آید ولی «ردشد» | متن دلیل در جدول نتیجهٔ صفحه؛ فایل `.reason.txt` |
| فیلدی خالی است | کنار فیلد وضعیت منبع (WMI) نوشته شده؛ `collector.log` را ببینید |
| «بررسی ناموفق» برای کلاس Storage یا SecurityCenter2 | در ویندوز سرور یا نسخه‌های قدیمی طبیعی است؛ فیلدهای دیسک از منبع جایگزین پر می‌شوند |

## حذف
روی رایانه: `Install-HardwareInventory.ps1 -Uninstall` (Taskها و پوشهٔ محلی حذف می‌شود).

## مدل اعتماد (صریح)
هر حساب رایانهٔ دامنه می‌تواند فایل در inbox بگذارد؛ سرور رد نمی‌کند مگر ساختار نامعتبر، رایانه در AD نباشد یا غیرفعال باشد. یک رایانهٔ آلوده می‌تواند نام رایانهٔ دیگری را در فایل بنویسد. کاهش خطر: تغییر `machine_guid` برای یک نام ثبت و در رخدادهای ممیزی دیده می‌شود. اگر این سطح اعتماد برای شما کافی نیست، از Agent با توکن (مسیر قدیمی ماژول) استفاده کنید.

## مجوز
منطق دیسک و سریال از GLPI Agent (GPL v2) برگرفته است؛ جزئیات در `modules/hardware-inventory/THIRD-PARTY-NOTICES.md`. استفادهٔ داخلی بدون اشکال است؛ اگر اسکریپت را بیرون از سازمان بدهید، سورس و این اعلان باید همراهش باشد.
