# Windows Agent — موجودی سخت‌افزار (۱٫۶۳٫۱۳ r6)

## شروع سریع

1. ZIP و فایل `.sha256` آن را از Release با برچسب `agent-1.63.13-win-x64-r6` دریافت و هش را کنترل کنید.
2. ZIP را کامل استخراج کنید.
3. روی `START-HERE.cmd` راست‌کلیک کنید و **Run as administrator** را بزنید.
4. نشانی پایهٔ HTTPS سامانه، UUID و توکن اختصاصی همان رایانه را وارد کنید.
5. وضعیت سرویس `TicketHardwareInventory` و اولین Snapshot را در صفحهٔ Hardware Inventory کنترل کنید.

Release قدیمی بدون پسوند `-r6` با کد نهایی r6 هم‌نسخه نیست. توکن برای هر رایانه جداگانه است و فقط یک‌بار نمایش داده می‌شود. گواهی HTTPS باید روی Windows مورد اعتماد باشد؛ HTTP، `localhost` برای مقصد Agent و خاموش‌کردن اعتبارسنجی TLS پشتیبانی نمی‌شوند.

فایل اجرایی self-contained است و .NET Runtime جدا لازم ندارد. به‌دلیل تک‌فایلی/فشرده بودن، Windows ممکن است هنگام اجرا بخشی از runtime را در `%TEMP%` باز کند؛ فضای موقت کافی نگه دارید و پوشهٔ دادهٔ `ProgramData` را حذف نکنید تا صف آفلاین حفظ شود.

## فایل‌های ZIP مستقل

- `HardwareInventory.Agent.exe` — فایل اجرایی self-contained برای Windows x64؛ .NET Runtime جداگانه لازم ندارد.
- `START-HERE.cmd` / `START-HERE.ps1` — بررسی پیش‌نیاز، راهنمای نشانی HTTPS و نصب.
- `install.ps1` و `uninstall.ps1` — نصب/حذف سرویس.
- `Install-HardwareInventory.ps1` و `deploy-via-smb.ps1` — ابزارهای استقرار دامنه‌ای.
- `Collect-HardwareInventory.ps1` — Collector قدیمی، نه مسیر اصلی Agent.

## نصب دستی سطح پایین

پس از ساخت Agent برای همان دستگاه در صفحهٔ سامانه:

```powershell
.\install.ps1 -AgentId '<UUID>' -Endpoint 'https://ticket.example.local/api/hardware-inventory.php'
```

اگر `TokenSecureString` ندهید، نصب‌کننده توکن را به‌صورت مخفی می‌پرسد. نصب‌کننده به Administrator نیاز دارد و توکن را با حفاظت محلی Windows نگه می‌دارد.

## صف و حذف

Agent ابتدا Snapshot را جمع‌آوری می‌کند، صف محلی را برای ارسال می‌فرستد و فقط پس از ACK معتبر آن را حذف می‌کند. در قطعی شبکه، داده در صف محلی می‌ماند و بعداً تلاش مجدد می‌شود. حذف سرویس به‌تنهایی صف و توکن محافظت‌شده را پاک نمی‌کند؛ برای حذف کامل باید گزینهٔ `-PurgeData` را آگاهانه به‌کار ببرید.

## ساخت برای توسعه‌دهنده

روی Windows با .NET SDK نسخهٔ ۱۰، از ریشهٔ مخزن اجرا کنید:

```powershell
.\modules\hardware-inventory\agent\build-agent.ps1
```

خروجی اجرایی در `modules/hardware-inventory/agent/publish/win-x64/HardwareInventory.Agent.exe` قرار می‌گیرد. ZIP انتشار r6 در CI ویندوزی از سورس همان revision ساخته و smoke/regression می‌شود.

## عیب‌یابی

- نصب/ثبت: فایل `START-HERE.log` را ببینید.
- سرویس: `Get-Service -Name TicketHardwareInventory`.
- Snapshot نرسیده: HTTPS خروجی، نام DNS و گواهی، endpoint و token همان Agent را بررسی کنید.
- فهرست AD خالی: تنظیمات LDAP/PHP را بررسی کنید؛ LDAP برای نصب دستی Agent لازم نیست.

راهنمای کامل در ZIP updater r6، مسیر `files/docs/HARDWARE-INVENTORY-1.63.13-END-TO-END-FA.md` است.
