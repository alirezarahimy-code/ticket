# Hardware Inventory 1.63.13 — انتشار تجمیعی r6

## فایل‌های انتشار

Release رسمی `agent-1.63.13-win-x64-r6` شامل چهار فایل است: ZIP به‌روزرسانی سامانه، ZIP مستقل Windows Agent x64 و sidecar SHA-256 هرکدام. ZIP به‌روزرسانی روی پایهٔ تأییدشدهٔ `1.63.12 r7` ساخته می‌شود و فایل اجرایی Agent r6 را برای استقرار سروری دارد؛ ZIP مستقل برای نصب دستی Windows است.

> ZIP با وضعیت `BUILD_PENDING` فقط artifact آماده‌سازی است و نباید به‌عنوان انتشار نهایی نصب شود. Release قدیمی `agent-1.63.13-win-x64` از مبنای قبلی است؛ فقط پسوند `-r6` را به‌کار ببرید.

## لینک‌ها

- [ZIP به‌روزرسانی r6](https://github.com/alirezarahimy-code/ticket/releases/download/agent-1.63.13-win-x64-r6/ticket-update-1.63.13-hardware-inventory-cumulative-20261204-r6.zip)
- [SHA-256 به‌روزرسانی](https://github.com/alirezarahimy-code/ticket/releases/download/agent-1.63.13-win-x64-r6/ticket-update-1.63.13-hardware-inventory-cumulative-20261204-r6.zip.sha256)
- [ZIP مستقل Agent r6](https://github.com/alirezarahimy-code/ticket/releases/download/agent-1.63.13-win-x64-r6/HardwareInventory.Agent-1.63.13-win-x64.zip)
- [SHA-256 Agent](https://github.com/alirezarahimy-code/ticket/releases/download/agent-1.63.13-win-x64-r6/HardwareInventory.Agent-1.63.13-win-x64.zip.sha256)

## دامنه و قرارداد

- بستهٔ تجمیعی برای ارتقا از `1.63.10` تا `1.63.12` است و اصلاحات پایهٔ `1.63.12 r7` را حفظ می‌کند.
- مهاجرت‌های ماژول `043` تا `050` از طریق updater سامانه اجرا و ثبت می‌شوند؛ اجرای دستی migrationها روش نصب نیست.
- شناسنامه **۷۹ فیلد** دارد: ۵۷ خودکار و ۲۲ دستی. Snapshotها تاریخچه‌اند و مقدار دستی با دریافت جدید پاک نمی‌شود.
- Agent احرازشده روش پیشنهادی است: توکن اختصاصی دستگاه، HMAC-SHA256 و HTTPS با اعتبارسنجی عادی گواهی.
- Collector محلی فقط Legacy/opt-in است؛ Inbox پیش‌فرض خاموش و JSON آن فاقد امضای دستگاه است. مسیر آن نباید با روش Agent مخلوط شود.

## نصب

1. backup از پایگاه داده، فایل‌های برنامه و تنظیمات.
2. تطبیق SHA-256 هر دو ZIP با sidecar.
3. نصب ZIP به‌روزرسانی از «پشتیبانی ← به‌روزرسانی و پشتیبان‌گیری»؛ پیش‌نیاز نسخه را دور نزنید.
4. تأیید `VERSION=1.63.13` و Migrationهای `043` تا `050`.
5. نصب Agent روی یک رایانهٔ پایلوت و مشاهدهٔ سرویس و اولین Snapshot.
6. پس از موفقیت، استقرار مرحله‌ای.

دستورالعمل کامل فارسی: [`HARDWARE-INVENTORY-1.63.13-END-TO-END-FA.md`](HARDWARE-INVENTORY-1.63.13-END-TO-END-FA.md).

## محدودیت پذیرش

CI می‌تواند build، smoke و regression را تأیید کند؛ ولی شبکهٔ واقعی سازمان، Domain Controller، مجوزهای SMB/WinRM و سخت‌افزارهای متفاوت مقصد باید در محیط خودتان با یک پایلوت کنترل شوند. Agent پیش‌فرض امضای Authenticode سازمانی ندارد. TLS معتبر برای Agent الزامی است.
