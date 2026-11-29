# ماژول مستقل Hardware Inventory

این ماژول در کنار سامانه Ticket اجرا می‌شود، اما مالک داده و منطق شناسنامه سخت‌افزاری خود است. جدول‌های آن فقط پیشوند `inventory_` دارند و جدول‌های قدیمی `assets`، `asset_profiles` و کدهای `inventory.php` را تغییر نمی‌دهند.

## وضعیت پیاده‌سازی

- هستهٔ مستقل دریافت گزارش، حل هویت چندشناسه‌ای، ذخیرهٔ Snapshot و ثبت تغییر قطعه ایجاد شده است.
- احراز هویت عامل به‌ازای هر دستگاه و قابلیت لغو توکن طراحی و پیاده‌سازی شده است.
- API گزارش نسخه‌دار در `api/hardware-inventory.php` قرار دارد.
- مهاجرت افزایشی دیتابیس در `migrations/043-hardware-inventory-core.sql` است.
- صفحه مدیریتی اولیه در مسیر `index.php?page=hardware-inventory` اضافه شده است.
- Agent ویندوزی اولیه در `agents/windows` ایجاد شده و WMI را به‌صورت یک‌باره جمع‌آوری و ارسال می‌کند.
- الگوریتم‌های نگاشت SMBIOS RAM و تفسیر SMART/Storage از پروژه Marco (MIT) با ذکر منبع اقتباس شده‌اند؛ جزئیات در `THIRD-PARTY-NOTICES.md` است.
- مهاجرت 044 مخزن مستقل اشیای Active Directory و تاریخچه Sync را ایجاد می‌کند؛ خود سرویس LDAP/AD هنوز پیاده‌سازی نشده است.

## قرارداد گزارش Agent

`POST /api/hardware-inventory.php` با هدر `Authorization: Bearer <64-hex-token>` و بدنه JSON:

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

وضعیت هر دسته فقط با `success/complete` اجازهٔ مقایسه و حذف قطعات غایب را می‌دهد. `partial`، `failed`، `unsupported` و `not_run` هیچ‌گاه باعث پاک‌شدن Snapshot قبلی آن دسته نمی‌شوند. hostname و MAC به‌تنهایی کلید ادغام خودکار نیستند. گزارش تکراری با `report_id` قبلی idempotent است.

## نصب اولیه

1. از دیتابیس نسخهٔ پشتیبان تهیه کنید.
2. فایل‌های `migrations/043-hardware-inventory-core.sql` و `migrations/044-hardware-inventory-directory.sql` را به‌ترتیب روی همان دیتابیس اجرا کنید.
3. در محیط HTTPS، یک عامل با توکن مجزای همان دستگاه ثبت کنید. توکن فقط هنگام صدور نمایش داده می‌شود.
4. عامل گزارش را به مسیر API بالا ارسال می‌کند.

تا زمان تکمیل صفحات مدیریت و Agent ویندوزی، این ماژول را برای استقرار عملیاتی فعال نکنید.
