# نصب و راه‌اندازی Windows Agent — ۱٫۶۳٫۱۳ r6

Agent روش پیشنهادی دریافت شناسنامه است: هویت اختصاصی هر رایانه، HMAC-SHA256، HTTPS معتبر و صف محلی که تا دریافت تأیید سرور حفظ می‌شود.

## دریافت

ZIP و checksum را از همان Release بگیرید:

- [Agent Windows x64 r6](https://github.com/alirezarahimy-code/ticket/releases/download/agent-1.63.13-win-x64-r6/HardwareInventory.Agent-1.63.13-win-x64.zip)
- [فایل SHA-256](https://github.com/alirezarahimy-code/ticket/releases/download/agent-1.63.13-win-x64-r6/HardwareInventory.Agent-1.63.13-win-x64.zip.sha256)

Release بدون پسوند `-r6` قدیمی است و جایگزین این فایل نیست. قبل از استخراج، SHA-256 را با sidecar مقایسه کنید. ZIP را کامل استخراج کنید؛ .NET Runtime جدا لازم نیست.

## نصب دستی روی یک رایانه

1. در سامانه، صفحهٔ Hardware Inventory ← رایانه‌ها را با HTTPS معتبر باز کنید.
2. بخش «ثبت دستی Agent (برای نصب دستی روی یک رایانه)» را باز کنید، عنوان رایانه را بزنید و «ایجاد Agent و صدور توکن» را انتخاب کنید. شناسه و توکن فقط همین یک‌بار نشان داده می‌شوند؛ آن‌ها را برای همان رایانه نگه دارید.
3. ZIP را روی رایانهٔ مقصد (برای نمونه `C:\Temp\hwi-agent`) کامل استخراج کنید.
4. روی `START-HERE.cmd` راست‌کلیک ← **Run as administrator**.
5. نشانی پایهٔ سامانه را به شکل `https://ticket.example.local/ticket` وارد کنید؛ مسیر `hardware-inventory.php` یا `api/hardware-inventory.php` را اضافه نکنید. `localhost` برای کلاینت‌ها درست نیست.
6. شناسه و توکن همان رایانه را وارد کنید. نصب‌کننده سرویس `TicketHardwareInventory` را می‌سازد و راه‌اندازی می‌کند.

بررسی سرویس:

```powershell
Get-Service -Name TicketHardwareInventory
```

بعد از حدود ۱ تا ۳ دقیقه، صفحهٔ رایانه‌ها را تازه کنید، دستگاه را باز کنید و زمان Snapshot را بررسی کنید. اگر نصب متوقف شد، `START-HERE.log` کنار ZIP را بخوانید. هر دستگاه باید UUID و توکن جداگانه داشته باشد.

## استقرار دامنه‌ای

پس از موفقیت یک رایانهٔ آزمایشی، یکی از این روش‌ها را انتخاب کنید:

- صفحهٔ Hardware Inventory: رایانه‌های AD را تازه‌سازی و چند مقصد آزمایشی را انتخاب کنید؛ استقرار خودکار به HTTPS، میزبان برنامهٔ Windows، SMB/WinRM و حساب مجاز مقصد نیاز دارد.
- نصب دستی روی مقصدها یا ابزار استقرار سازمانی.

برای استقرار روی ناوگان، ابتدا چند رایانه را آزمایش کنید و تا وقتی سرویس و Snapshot آن‌ها دیده نشده به همه گسترش ندهید. نصب دستی به WinRM نیاز ندارد.

## امنیت و عیب‌یابی

- API فقط HTTPS و امضای HMAC معتبر می‌پذیرد. گواهی باید روی Windows مورد اعتماد و نام DNS آن منطبق باشد؛ TLS را خاموش یا دور نزنید.
- فایل اجرایی پیش‌فرض امضای Authenticode سازمانی ندارد؛ sidecar SHA-256 تمامیت ZIP را کنترل می‌کند. اگر سیاست سازمان امضای ناشر را الزام می‌کند، امضای سازمانی لازم است.
- اگر فهرست AD خالی است، LDAP/PHP و تنظیمات دامنه را بررسی کنید؛ این موضوع مانع نصب Agent دستی نیست.
- اگر سرویس اجراست ولی Snapshot نرسیده، `START-HERE.log`، Firewall خروجی HTTPS، Endpoint و وضعیت Agent در سامانه را بررسی کنید.

راهنمای سرتاسری از نصب به‌روزرسانی تا استخراج: [`HARDWARE-INVENTORY-1.63.13-END-TO-END-FA.md`](HARDWARE-INVENTORY-1.63.13-END-TO-END-FA.md).
