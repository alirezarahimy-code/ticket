# موجودی سخت‌افزار — راهنمای مرحله‌به‌مرحلهٔ فعلی (۱.۶۳.۱۳ r6)

> این سند جایگزین دستورهای قدیمی r5 است. بسته‌ها و فایل‌های تاریخی را حذف یا
> بازنویسی نکنید؛ r6 فایل جداگانه دارد. اگر Artifact نسخهٔ r6 و فایل `.sha256`
> آن هنوز در Release/CI موجود نیست، نصب را متوقف کنید و از r5 برای محیط عملیاتی
> استفاده نکنید.

## ۱. نصب به‌روزرسانی سامانه

1. از Release/CI همان نسخه، هر دو فایل را بگیرید:
   - `ticket-update-1.63.13-hardware-inventory-cumulative-20261204-r6.zip`
   - فایل `.sha256` کنار آن
2. هش را مقایسه کنید:

```powershell
$zip = "$env:USERPROFILE\Downloads\ticket-update-1.63.13-hardware-inventory-cumulative-20261204-r6.zip"
(Get-FileHash $zip -Algorithm SHA256).Hash.ToLower()
(Get-Content "$zip.sha256") -split '\s+' | Select-Object -First 1
```

دو خط باید عیناً یکی باشند. در غیر این صورت نصب نکنید و فایل را دوباره دریافت
کنید. پیش از نصب، از فایل‌ها و پایگاه داده پشتیبان بگیرید و بسته را با updater
معمول سامانه نصب کنید. شمارهٔ نسخه پس از نصب همچنان `1.63.13` است.

## ۲. روش پیشنهادی: Windows Agent احرازشده

1. در «تنظیمات و امنیت» کنترل کنید که بستهٔ Windows x64 Agent آماده و hash آن
   نمایش داده شود. r6 فایل اجرایی را در مسیر package خود قرار می‌دهد؛ فایل قدیمی
   را روی آن کپی نکنید.
2. برای نصب دستی، ZIP رسمی Agent را روی رایانهٔ مقصد استخراج کنید و
   `START-HERE.cmd` را با **Run as administrator** اجرا کنید. گواهی HTTPS سامانه
   باید برای Windows معتبر باشد.
3. برای استقرار راه‌دور دامنه، مجوزها و ارتباط SMB/WinRM را طبق سیاست سازمان
   تنظیم کنید؛ نصب دستی به WinRM نیاز ندارد.
4. در سامانه، توکن اختصاصی و زمان آخرین Snapshot را بررسی کنید. API فقط HTTPS و
   درخواست امضاشدهٔ Agent را می‌پذیرد.

جزئیات نصب و امنیت در `HARDWARE-INVENTORY-1.63.13-AGENT-FA.md` است.

## ۳. مسیر جایگزین: Collector قدیمی روی SMB

Collector محلی Legacy و بدون امضای دستگاه است؛ hostname قابل جعل است و Inbox
به‌طور پیش‌فرض خاموش می‌ماند. پیش از فعال‌سازی:

1. مدیر واردشده در سامانه، اعتبار ACL را تأیید کند.
2. فقط حساب‌های رایانه‌ای مجاز را به گروه Global Security مانند
   `CORP\HWI-Collectors` اضافه کنید؛ `Everyone`، `Users` و کل `Domain Computers`
   مجاز نیستند.
3. عضویت Group و ACL Share/NTFS را با ابزار `Deploy-ToDomain.ps1` اعمال کنید.
   NTFS برای گروه فقط Traverse/Create files دارد؛ نه List/Read/Modify/Delete.
   حساب Apache/PHP باید برای پردازش فایل‌ها Modify داشته باشد.
4. پس از تغییر عضویت حساب‌های رایانه، کلاینت‌ها را reboot کنید. سپس Inbox را
   در تنظیمات سامانه صریحاً فعال کنید.
5. فرمان یک‌خطی Collector فقط با HTTPS معتبر و capability مدیر با اعتبار ۱۵ دقیقه
   صادر می‌شود. اگر گواهی معتبر ندارید، اعتبارسنجی TLS را خاموش نکنید؛ از Agent
   مورد تأیید سازمان یا بارگذاری دستی JSON استفاده کنید.

راهنمای دقیق دامنه و ACL: `HARDWARE-INVENTORY-EXACT-STEPS-FA.md` و
`HARDWARE-INVENTORY-1.63.13-LOCAL-COLLECTOR-FA.md`.

## ۴. کنترل پس از نصب

- در صفحهٔ رایانه‌ها، Agentهای احرازشده و زمان آخرین Snapshot را بررسی کنید.
- در Collector قدیمی، فایل‌های Inbox را فقط پس از تطبیق سیاست AD پردازش کنید.
- Snapshot جدید باید `captured_at` داشته باشد؛ تاریخ شناسنامه از زمان برداشت
  انتخاب‌شده می‌آید، نه از زمان امروز.
- هنگام پر بودن صف Collector (۵ JSON) فایل‌های منتظر حذف نمی‌شوند؛ برداشت تازه
  تا تخلیهٔ صف به تعویق می‌افتد.

## راهنماهای مرتبط

- نصب Agent: `HARDWARE-INVENTORY-1.63.13-AGENT-FA.md`
- اجرای دامنه‌ای Collector قدیمی: `HARDWARE-INVENTORY-EXACT-STEPS-FA.md`
- محدودیت‌ها و قرارداد r6: `HARDWARE-INVENTORY-1.63.13-RELEASE-FA.md`
