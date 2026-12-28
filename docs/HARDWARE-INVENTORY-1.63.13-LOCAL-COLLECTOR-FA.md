# استخراج شناسنامه با Collector محلی (مدل GLPI) — نسخهٔ ۱.۶۳.۱۳

## ایدهٔ کار
روی هر رایانه یک اسکریپت PowerShell **به‌صورت محلی** اطلاعات را از WMI و رجیستری می‌خواند و یک فایل JSON در پوشهٔ اشتراکی سرور می‌گذارد. سرور تیک آن فایل‌ها را بررسی و ذخیره می‌کند و صفحهٔ شناسنامه، ۷۹ فیلد را از آخرین برداشت پر می‌کند. فیلدهای دستی (از جمله شماره اموال) هرگز توسط این مسیر تغییر نمی‌کنند.

ارسال JSON خود Collector روی SMB است و به Agent exe، توکن دستگاه، WinRM یا DCOM نیاز ندارد؛ اما فرمان نصب یک‌خطی از HTTPS با گواهی معتبر و مجوز موقت مدیر استفاده می‌کند. این مسیر Legacy است و هویت دستگاه را امضا نمی‌کند.

## مرحلهٔ ۰ — آزمون روی یک رایانه (بدون هیچ تنظیم شبکه‌ای)
1. روی یک رایانهٔ ویندوزی، PowerShell را **به‌عنوان Administrator** باز کنید و `Collect-HardwareInventory.ps1` را کنارش بگذارید.
2. اجرا:
   `powershell -ExecutionPolicy Bypass -File .\Collect-HardwareInventory.ps1 -OutFile C:\Temp\pc.json`
3. در صفحهٔ «Hardware Inventory» ← کارت «استخراج شناسنامه» ← «بارگذاری دستی فایل شناسنامه» ← `pc.json`.
4. شناسنامه را باز کنید. اگر فیلدی خالی بود، در همان صفحه کنار آن «بررسی ناموفق (دلیل)» یا «بدون داده» دیده می‌شود. لاگ: `C:\ProgramData\TicketHardwareInventory\collector.log`.

این مرحله ثابت می‌کند «جمع‌آوری محلی + ذخیره + نگاشت فیلدها» کار می‌کند. تا این مرحله موفق نشده، سراغ GPO نروید.

## مرحلهٔ ۱ — ساخت گروه مجاز و اشتراک روی سرور

Collector قدیمی احراز هویت رمزنگاری‌شدهٔ دستگاه ندارد؛ بنابراین نوشتن عمومی
`Everyone`، `Users` یا کل `Domain Computers` مجاز نیست. روی Domain Controller
یا سرور دارای RSAT، یک گروه Global از نوع Security بسازید و فقط حساب رایانه‌های
مجاز را عضو کنید. نمونهٔ زیر را با OU واقعی خود جایگزین کنید:

```powershell
New-ADGroup -Name 'HWI-Collectors' -SamAccountName 'HWI-Collectors' `
  -GroupScope Global -GroupCategory Security -Path (Get-ADDomain).UsersContainer
$pcs = Get-ADComputer -SearchBase 'OU=Workstations,DC=corp,DC=local' -Filter 'Enabled -eq $true'
Add-ADGroupMember -Identity 'HWI-Collectors' -Members $pcs
```

پس از افزودن رایانه‌ها، آن‌ها را راه‌اندازی مجدد کنید تا هویت SMB حساب ماشین
عضویت جدید را دریافت کند. از گروهی استفاده نکنید که کاربرها یا گروه‌های گسترده‌ای
را در بر می‌گیرد.

روی **سرور برنامه**، Windows PowerShell را به‌عنوان Administrator اجرا کنید:

```powershell
cd C:\xampp\htdocs\ticket\tools\hardware-inventory
.\Deploy-ToDomain.ps1 -DomainNetbios 'CORP' `
  -CollectorGroup 'CORP\HWI-Collectors' -InboxServiceAccount 'SYSTEM' -WhatIf
.\Deploy-ToDomain.ps1 -DomainNetbios 'CORP' `
  -CollectorGroup 'CORP\HWI-Collectors' -InboxServiceAccount 'SYSTEM'
```

`CORP` را با نام NetBIOS دامنه و مسیر OU را با محیط خود عوض کنید. اگر Apache/PHP
با حساب دیگری اجرا می‌شود، همان حساب را به‌جای `SYSTEM` در
`-InboxServiceAccount` بدهید. اسکریپت ACL پوشه‌ها و Share را از نو تنظیم می‌کند:

- ابزار برای همان گروه مجاز فقط Read دارد.
- Inbox در Share فقط به مدیران و `HWI-Collectors` دسترسی Change می‌دهد؛ روی NTFS
  اعضای گروه فقط حق عبور و **ساخت فایل جدید** دارند. آن‌ها نمی‌توانند فهرست کنند،
  فایل دیگران را بخوانند/بازنویسی/حذف کنند.
- حساب Apache/PHP دسترسی Modify دارد تا JSON را پردازش و به پوشه‌های `processed`
  و `rejected` منتقل کند.
- مجوزهای به‌ارث‌رسیده و ACEهای قدیمی پوشهٔ Inbox پاک می‌شوند؛ بنابراین اجرای ابزار
  روی پوشهٔ موجود نیز مجوز `Everyone`/`Users` را باقی نمی‌گذارد.

وضعیت را بررسی کنید:

```powershell
Get-SmbShareAccess -Name 'hwi-inbox$'
icacls C:\hwi-inbox
```

در Share فقط `BUILTIN\Administrators` و `CORP\HWI-Collectors` باید مجاز باشند.
در NTFS، گروه Collector نباید `(OI)(CI)W` بگیرد؛ فقط `X` و `WD` روی خود پوشه
(عبور و Create files) درست است. هر ACE نوشتن برای `Everyone`، `Users` یا
`Domain Computers` را حذف کنید. مسیر پوشه را در `config.php` تنظیم کنید:

```php
'hardware_inventory' => ['inbox_dir' => 'D:/hwi-inbox'],
```

مسیر Inbox را بیرون از webroot نگه دارید. **تنظیم در سامانه:** تب «تنظیمات و امنیت»
را باز کنید و فقط پس از تأیید ACL، گزینهٔ Inbox را صریحاً فعال کنید. Inbox به‌طور
پیش‌فرض خاموش است؛ فرمان راه‌اندازی یک‌خطی هم تنها روی HTTPS با گواهی معتبر و
capability مدیر با عمر ۱۵ دقیقه صادر می‌شود.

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
- **رایانه‌ها و شناسنامه:** فهرست رایانه‌ها، دریافت شناسنامه‌ها، اتصال به AD، شناسنامهٔ کامل ۷۹ فیلدی هر رایانه (چاپ/PDF/Excel).
- **موجودی نرم‌افزار:** همهٔ نرم‌افزارهای ناوگان با تعداد رایانه و نسخه‌ها؛ با کلیک روی هر نرم‌افزار، فهرست رایانه‌هایش. آمار در هر بار نمایش از آخرین برداشت‌های موجود محاسبه می‌شود و کش ۱۵ دقیقه‌ای ندارد.
- **گزارش‌ها و خروجی:** فایل Excel واقعی (xlsx): شناسنامهٔ کامل همهٔ رایانه‌ها (۷۹ ستون)، موجودی نرم‌افزار، رایانه‌های بدون ارتباط اخیر، و **پوشش دامنه** (کدام رایانه‌های AD هنوز شناسنامه ندارند). نیاز به مجوز `hardware_inventory.export`.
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
| فایلی در inbox نمی‌آید | `C:\ProgramData\TicketHardwareInventory\collector.log` و `install.log` روی رایانه؛ آیا `\\SERVER\hwi-inbox$` از آن رایانه باز می‌شود؟ آیا حساب رایانه عضو گروه `HWI-Collectors` است و پس از عضویت reboot شده؟ |
| فایل می‌آید ولی «ردشد» | متن دلیل در جدول نتیجهٔ صفحه؛ فایل `.reason.txt` |
| فیلدی خالی است | کنار فیلد وضعیت منبع (WMI) نوشته شده؛ `collector.log` را ببینید |
| «بررسی ناموفق» برای کلاس Storage یا SecurityCenter2 | در ویندوز سرور یا نسخه‌های قدیمی طبیعی است؛ فیلدهای دیسک از منبع جایگزین پر می‌شوند |

## حذف
روی رایانه: `Install-HardwareInventory.ps1 -Uninstall` (Taskها و پوشهٔ محلی حذف می‌شود).

## مدل اعتماد (صریح)
هر حساب رایانهٔ دامنه می‌تواند فایل در inbox بگذارد؛ سرور رد نمی‌کند مگر ساختار نامعتبر، رایانه در AD نباشد یا غیرفعال باشد. یک رایانهٔ آلوده می‌تواند نام رایانهٔ دیگری را در فایل بنویسد. کاهش خطر: تغییر `machine_guid` برای یک نام ثبت و در رخدادهای ممیزی دیده می‌شود. اگر این سطح اعتماد برای شما کافی نیست، از Agent با توکن (مسیر قدیمی ماژول) استفاده کنید.

## مجوز
منطق دیسک و سریال از GLPI Agent (GPL v2) برگرفته است؛ جزئیات در `modules/hardware-inventory/THIRD-PARTY-NOTICES.md`. استفادهٔ داخلی بدون اشکال است؛ اگر اسکریپت را بیرون از سازمان بدهید، سورس و این اعلان باید همراهش باشد.
