# راهنمای نصب Hardware Inventory — نسخهٔ ۱٫۶۳٫۱۳ r6

این راهنما خلاصهٔ مسیر عملیاتی است. **راهنمای اصلی و قدم‌به‌قدم از دریافت ZIP تا دیدن Snapshot:** [`HARDWARE-INVENTORY-1.63.13-END-TO-END-FA.md`](HARDWARE-INVENTORY-1.63.13-END-TO-END-FA.md).

## بسته‌های r6

- به‌روزرسانی: [ZIP](https://github.com/alirezarahimy-code/ticket/releases/download/agent-1.63.13-win-x64-r6/ticket-update-1.63.13-hardware-inventory-cumulative-20261204-r6.zip) و [SHA-256](https://github.com/alirezarahimy-code/ticket/releases/download/agent-1.63.13-win-x64-r6/ticket-update-1.63.13-hardware-inventory-cumulative-20261204-r6.zip.sha256)
- Windows Agent x64: [ZIP](https://github.com/alirezarahimy-code/ticket/releases/download/agent-1.63.13-win-x64-r6/HardwareInventory.Agent-1.63.13-win-x64.zip) و [SHA-256](https://github.com/alirezarahimy-code/ticket/releases/download/agent-1.63.13-win-x64-r6/HardwareInventory.Agent-1.63.13-win-x64.zip.sha256)

فقط فایل‌های همین Release r6 را با sidecar همان ZIP استفاده کنید. بسته‌های آماده‌سازی `BUILD_PENDING` و Release قدیمی بدون پسوند `-r6` فایل‌های نهایی این راهنما نیستند.

## مراحل خلاصه

1. از دیتابیس، پوشهٔ برنامه و `config.php` پشتیبان بگیرید.
2. SHA-256 هر دو ZIP را با sidecar تطبیق دهید؛ mismatch یعنی توقف.
3. در سامانه، **پشتیبانی ← به‌روزرسانی و پشتیبان‌گیری**، ZIP به‌روزرسانی را نصب کنید. پیش‌نیاز را نادیده نگیرید و Migrationها را دستی اجرا نکنید.
4. تأیید کنید `VERSION=1.63.13` و Migrationهای `043` تا `050` ثبت شده‌اند.
5. روی یک رایانهٔ آزمایشی، از صفحهٔ رایانه‌ها Agent بسازید و توکن یک‌باره بگیرید؛ ZIP Agent را کامل استخراج و `START-HERE.cmd` را با Run as administrator اجرا کنید.
6. نشانی سامانه باید HTTPS با گواهی معتبر باشد. پس از دیدن سرویس `TicketHardwareInventory`، زمان Snapshot را در صفحهٔ همان رایانه کنترل کنید.
7. فقط بعد از موفقیت پایلوت، نصب دستی یا نصب خودکار دامنه‌ای را در دسته‌های کوچک گسترش دهید.

جزئیات PowerShell، checksum، HTTPS، عیب‌یابی و پایان کار در راهنمای اصلی آمده است. Collector قدیمی یک روش جایگزینِ خاموش به‌طور پیش‌فرض است؛ برای روش اصلی از Agent احرازشده استفاده کنید.
