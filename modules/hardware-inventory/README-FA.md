# ماژول مستقل Hardware Inventory

این ماژول در کنار سامانه Ticket اجرا می‌شود، اما مالک داده و منطق شناسنامه سخت‌افزاری خود است. جدول‌های آن فقط پیشوند `inventory_` دارند و جدول‌های قدیمی `assets`، `asset_profiles` و کدهای `inventory.php` را تغییر نمی‌دهند.

## وضعیت پیاده‌سازی

- هستهٔ مستقل دریافت گزارش، حل هویت چندشناسه‌ای، ذخیرهٔ Snapshot و ثبت تغییر قطعه ایجاد شده است.
- احراز هویت عامل به‌ازای هر دستگاه و قابلیت لغو توکن طراحی و پیاده‌سازی شده است.
- API گزارش نسخه‌دار در `api/hardware-inventory.php` قرار دارد.
- مهاجرت‌های افزایشی 043 تا 050 ساختار دارایی، عامل، Snapshot، AD، دسته‌های همگام‌سازی، قفل همزمانی دامنه، مجوز مستقل همگام‌سازی دایرکتوری، شرح رایانه AD، یکتایی پیوند دستی دارایی و محدوده مجاز AD برای هر عامل را ایجاد می‌کنند.
- صفحه مدیریتی اولیه در مسیر `index.php?page=hardware-inventory` اضافه شده است.
- Agent ویندوزی در `agents/windows` ایجاد شده و WMI/Storage/SMART را جمع‌آوری می‌کند. صف آفلاین سخت‌افزار و AD مستقل است؛ دسته‌های AD به ترتیب ارسال می‌شوند و تا تخلیه صف قبلی، اسکن جدید شروع نمی‌شود. اجرای دائمی به‌صورت Windows Service با LocalSystem یا gMSA، ثبت رخداد در Windows Event Log، نصب/حذف سرویس و Task Scheduler جایگزین فراهم شده است. توکن سرویس با DPAPI در سطح LocalMachine رمز می‌شود و ACL فایل به حساب سرویس محدود است؛ اسکریپت چرخش توکن نیز اضافه شده است.
- الگوریتم‌های نگاشت SMBIOS RAM و تفسیر SMART/Storage از پروژه Marco (MIT) با ذکر منبع اقتباس شده‌اند؛ جزئیات در `THIRD-PARTY-NOTICES.md` است.
- سرویس LDAP/AD در Agent ویندوزی با احراز هویت یکپارچه Negotiate و جست‌وجوی paged اضافه شده است؛ اشیای رایانه، OU، GUID، SID، UAC، OS و زمان‌های AD را به دسته‌های 250تایی ارسال می‌کند. فقط آخرین دسته پس از پایان کامل جست‌وجو و فقط در Search Base از پیش مجازشده برای همان عامل مجوز stale-marking می‌دهد؛ اگر جست‌وجو صفر رایانه برگرداند یا رکورد نامعتبر داشته باشد، همگام‌سازی ناقص ثبت می‌شود و stale-marking انجام نمی‌شود. پیوند AD به دارایی در صفحه به‌صورت دستی و یک‌به‌یک انجام می‌شود؛ هیچ ادغامی بر اساس hostname انجام نمی‌شود.

## قرارداد گزارش Agent

`POST /api/hardware-inventory.php` برای Snapshot سخت‌افزاری و `POST /api/hardware-inventory-directory.php` برای دسته‌های AD، هر دو با هدر `Authorization: Bearer <64-hex-token>` و بدنه JSON:

```json
{
  "schema_version": "1.0",
  "report_id": "8d1d8f7d-43c7-4ef2-9d31-72c8450d6f10",
  "agent_version": "0.1.0",
  "status": "partial",
  "started_at": "2026-11-30T08:00:00Z",
  "completed_at": "2026-11-30T08:00:08Z",
  "hostname": "PC-001",
  "fqdn": "pc-001.example.local",
  "domain_name": "example.local",
  "manufacturer": "OEM",
  "model": "Model",
  "os_name": "Windows",
  "os_version": "11",
  "os_architecture": "64-bit",
  "identifiers": {
    "smbios_uuid": "valid-system-uuid",
    "system_serial": "system-serial",
    "board_serial": "board-serial",
    "bios_serial": "bios-serial",
    "mac_address": "00-11-22-33-44-55"
  },
  "collection_status": {
    "memory": {"status": "success", "complete": true},
    "storage": {"status": "failed", "complete": false}
  },
  "components": {
    "memory": [{"component_key": "DIMM0", "type": "ram", "capacity_bytes": 17179869184}],
    "storage": []
  },
  "errors": []
}
```

وضعیت هر دسته فقط با `success/complete` اجازهٔ مقایسه و حذف قطعات غایب را می‌دهد. تغییرات تله‌متری متغیر مانند دما، سلامت لحظه‌ای، Wear، ساعات روشن‌بودن، سرعت لینک، شارژ باتری و وضعیت چاپگر در رویداد تعویض/تغییر سخت‌افزار شمرده نمی‌شوند؛ مقدار جاری آن‌ها همچنان در Snapshot نگهداری می‌شود. `partial`، `failed`، `unsupported` و `not_run` هیچ‌گاه باعث پاک‌شدن Snapshot قبلی آن دسته نمی‌شوند. hostname و MAC به‌تنهایی کلید ادغام خودکار نیستند. گزارش تکراری با `report_id` قبلی idempotent است.

## نصب اولیه

1. از دیتابیس نسخهٔ پشتیبان تهیه کنید.
2. فایل‌های `migrations/043-hardware-inventory-core.sql` تا `migrations/050-hardware-inventory-agent-directory-scope.sql` را به‌ترتیب روی همان دیتابیس اجرا کنید.
3. در محیط HTTPS، یک عامل با توکن مجزای همان دستگاه ثبت کنید. توکن فقط هنگام صدور نمایش داده می‌شود.
4. برای رایانه عادی، عامل سخت‌افزاری گزارش را به مسیر API بالا ارسال می‌کند. فقط برای عامل سرور دامنه گزینه «مجاز به همگام‌سازی Active Directory» را هنگام صدور توکن فعال کنید؛ API دایرکتوری توکن فاقد این قابلیت را رد می‌کند. فرمان `--sync-ad` همگام‌سازی AD را اجرا می‌کند.

Build و بررسی نحوی اسکریپت‌های استقرار در GitHub Actions انجام می‌شود؛ مهاجرت‌های 043 تا 050 نیز در MySQL 8 به‌صورت smoke test اجرا شده‌اند. با این حال پذیرش عملی روی رایانه‌های واقعی Windows، اجرای سرویس با gMSA و اتصال به Domain Controller سازمان هنوز انجام نشده است. استقرار گسترده با Group Policy هنوز آماده نشده است. در اجرای دستی و Task Scheduler صف‌ها در `%LOCALAPPDATA%\Ticket\HardwareInventory\outbox` و `%LOCALAPPDATA%\Ticket\HardwareInventory\directory-outbox` نگهداری می‌شوند؛ در Windows Service هر دو صف در `%ProgramData%\Ticket\HardwareInventory\service-data` با ACL محدود به حساب سرویس قرار دارند. حذف سرویس یا وظایف زمان‌بندی‌شده هیچ‌یک از صف‌ها را پاک نمی‌کند. فایل توکن محافظت‌شده سرویس در `%ProgramData%\Ticket\HardwareInventory\agent-token.dpapi` قرار دارد.
