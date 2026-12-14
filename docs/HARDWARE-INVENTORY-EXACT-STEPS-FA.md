# دستورالعمل دقیق و بدون حدس — نصب و استخراج شناسنامه در r6

این دستورالعمل جایگزین نسخه‌های قدیمی همین فایل است. راهنمای اصلی شامل checksum، نصب به‌روزرسانی، Agent، کنترل Snapshot و عیب‌یابی در [`HARDWARE-INVENTORY-1.63.13-END-TO-END-FA.md`](HARDWARE-INVENTORY-1.63.13-END-TO-END-FA.md) است.

## الف) روی سرور برنامه

1. فقط ZIP با نام `ticket-update-1.63.13-hardware-inventory-cumulative-20261204-r6.zip` و فایل `.sha256` همان Release را دریافت کنید؛ `BUILD_PENDING` یا r5 را نصب نکنید.
2. در PowerShell روی Windows، هش را کنترل کنید:

```powershell
$zip = Join-Path $env:USERPROFILE 'Downloads\ticket-update-1.63.13-hardware-inventory-cumulative-20261204-r6.zip'
$expected = ((Get-Content "$zip.sha256" -Raw -Encoding ASCII).Trim() -split '\s+')[0].ToLowerInvariant()
$actual = (Get-FileHash $zip -Algorithm SHA256).Hash.ToLowerInvariant()
if ($actual -ne $expected) { throw 'هش یکی نیست؛ نصب نکنید.' }
```

3. backup دیتابیس، فایل‌های برنامه و `config.php` بگیرید.
4. از سامانه به **پشتیبانی ← به‌روزرسانی و پشتیبان‌گیری** بروید و ZIP را در بخش «به‌روزرسانی سامانه» بارگذاری کنید. تیک نادیده‌گرفتن پیش‌نیاز را نزنید.
5. پس از پیام موفقیت، `VERSION` باید `1.63.13` باشد. در تنظیمات Hardware Inventory وضعیت Migrationهای `043` تا `050` را ببینید.
6. ابزار سلامت PowerShell بسته را از ریشهٔ نصب کنترل کنید:

```powershell
$ROOT = 'C:\xampp\htdocs\ticket'
Push-Location $ROOT
.\tools\hardware-inventory\Test-PowerShellFiles.ps1
Pop-Location
```

انتظار می‌رود `0 problems` ببینید. اگر مسیر نصب شما متفاوت است، فقط مقدار `$ROOT` را به مسیر واقعی تغییر دهید.

## ب) آزمون یک رایانه

1. صفحهٔ `https://<نام-DNS>/<مسیر>/hardware-inventory.php?view=computers` را باز کنید؛ گواهی HTTPS باید در Windows معتبر باشد.
2. بخش «ثبت دستی Agent» ← «ایجاد Agent و صدور توکن». شناسه و توکن را فقط برای رایانهٔ آزمایشی بردارید.
3. ZIP مستقل Agent r6 را کامل در رایانهٔ آزمایشی استخراج کنید؛ `START-HERE.cmd` را با Run as administrator اجرا کنید.
4. نشانی پایهٔ HTTPS را وارد کنید؛ نه `localhost` و نه مسیر `/hardware-inventory.php` یا `/api/...`. سپس شناسه و توکن همان دستگاه را وارد کنید.
5. وضعیت سرویس را بررسی کنید:

```powershell
Get-Service -Name TicketHardwareInventory
```

باید `Running` باشد. بعد صفحه را تازه کنید، روی نام رایانه بزنید و زمان Snapshot و فیلدهای خودکار را ببینید. فیلدهای دستی را وارد و ذخیره کنید.

## ج) گسترش دامنه

فقط بعد از موفقیت پایلوت، از فهرست AD چند رایانهٔ آنلاین را تیک بزنید و با SMB/WinRM و حساب مجاز، «نصب خودکار Agent» را اجرا کنید. ابتدا ۳ تا ۵ رایانه؛ پس از کنترل سرویس و Snapshot همهٔ آن‌ها، دسته‌های بعدی. نصب خودکار از میزبان PHP ویندوزی انجام می‌شود؛ روی Linux باید Agent را دستی یا با ابزار سازمان نصب کرد.

**یادآوری:** برای Agent، HTTPS و توکن اختصاصی هر رایانه الزامی است. Collector قدیمی فقط روش Legacy است؛ Inbox پیش‌فرض خاموش می‌ماند و استفاده از آن نیازمند ACL محدود و فعال‌سازی صریح مدیر است. راه‌اندازی ۲۰۰ رایانه با GPO Collector، مسیر اصلی r6 نیست.

# خلاصهٔ یک‌صفحه‌ای

| مرحله | کجا | کار | نتیجهٔ مورد انتظار |
|---:|---|---|---|
| ۱ | سرور | دریافت r6 و sidecarهای `.sha256` | هر دو ZIP checksum معتبر دارند |
| ۲ | سرور | backup و نصب updater از به‌روزرسانی و پشتیبان‌گیری | پیام موفقیت و VERSION برابر 1.63.13 |
| ۳ | سرور | کنترل وضعیت Migrationها | 043 تا 050 ثبت شده‌اند |
| ۴ | رایانهٔ آزمایشی | ایجاد UUID/token و اجرای `START-HERE.cmd` با Administrator | سرویس TicketHardwareInventory در حال اجرا |
| ۵ | سامانه | تازه‌سازی فهرست و بازکردن رایانه | زمان Snapshot و فیلدهای خودکار دیده می‌شوند |
| ۶ | سامانه | واردکردن فیلدهای دستی و ذخیره | مقدارها پس از refresh باقی می‌مانند |
| ۷ | دامنه | نصب خودکار روی ۳ تا ۵ رایانه و بررسی نتیجه | سرویس و Snapshot هر پایلوت تأیید شده‌اند |
| ۸ | دامنه | گسترش تدریجی استقرار | فقط پس از موفقیت مرحلهٔ پایلوت |
