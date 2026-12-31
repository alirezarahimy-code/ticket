# ثبت بستهٔ ترمیمی r28 — Hardware Inventory 1.63.13 (OCS)

> تاریخ ثبت: 2026-12-31 · شاخهٔ ثبت: `arena/0252ad53-ticket`
> این سند فقط محل نگهداری بسته و مستندات آن را ثبت می‌کند. بسته در این شاخه نصب نشده و هیچ مهاجرت SQL اجرا نشده است.

## مشخصات بسته

| مورد | مقدار |
|---|---|
| نام بسته | `ticket-hardware-inventory-1.63.13-r28-ocs-repair.zip` |
| نسخه | `1.63.13` (نیازمند نسخهٔ `1.63.13`) |
| عنوان | ترمیم کامل ماژول مستقل شناسنامه فنی و اتصال OCS |
| محل نگهداری | `downloads/ticket-hardware-inventory-1.63.13-r28-ocs-repair.zip` |
| فایل checksum | `downloads/ticket-hardware-inventory-1.63.13-r28-ocs-repair.zip.sha256` |
| حجم | 58,114,903 بایت |
| SHA-256 | `57156af4af6f293a1a8374934a8b59f8718923c540c9de9a915fb0aacec15143` |
| منبع اصلی | GitHub Actions، اجرای `52983403297`، شاخهٔ `arena/hwi-ocs-preserve-full-module`، کامیت `82420c266640102b2f6bdf3de1d3bf0fc2aa34d8` |
| Artifact | `18337232697` |

## محتوای بسته

- `manifest.json` + مهاجرت‌های `049`، `050`، `052`، `053`، `054`
- ماژول کامل Hardware Inventory، آداپتور OCS (`api/ocs-adapter.php`، `modules/hardware-inventory/OcsXmlAdapter.php`) و صفحهٔ مستقل `hardware-inventory.php`
- Agent رسمی OCS Inventory NG 2.11.0.1 برای x86 و x64
- قرارداد شناسنامه: ۷۶ فیلد (۵۱ خودکار و ۲۵ دستی)؛ مقدارهای دستی در برداشت OCS بازنویسی نمی‌شوند.

## مستندات ثبت‌شده

- `docs/HARDWARE-INVENTORY-1.63.13-RELEASE-FA.md` — معرفی بستهٔ r28
- `docs/HARDWARE-INVENTORY-1.63.13-OCS-INSTALL-GUIDE-FA.md` — راهنمای بازیابی و استقرار OCS
- `docs/HARDWARE-INVENTORY-1.63.13-INSTALL-GUIDE-FA.md` — راهنمای نصب نسخهٔ ۱٫۶۳٫۱۳
- `docs/hardware-inventory/RELEASE-ACCEPTANCE-1.63.13-FA.md` — پذیرش انتشار
- `docs/third-party/OCS-Windows-Agent-LICENSE-2.11.0.1.txt` — مجوز Agent رسمی OCS
- `modules/hardware-inventory/README-FA.md` — راهنمای ماژول
- `modules/hardware-inventory/THIRD-PARTY-NOTICES.md` — اعلان‌های شخص ثالث
- `modules/hardware-inventory/agent/README-FA.md` — راهنمای Agent ویندوز
- `modules/hardware-inventory/agent/HowToInstall-FA.txt` — نصب Agent

## وضعیت شاخه

- `VERSION` این شاخه `1.63.12` است. بسته برای نسخهٔ `1.63.13` ساخته شده است؛ پیش از نصب، نسخهٔ سامانه باید `1.63.13` باشد.
- فقط ZIP، checksum و مستندات اضافه شده‌اند؛ کد ماژول نصب نشده و `downloads/index.html` (صفحهٔ انتشار ۱٫۶۳٫۱۲) تغییر نکرده است.
- پیش از نصب: پشتیبان پایگاه داده، بررسی SHA-256 و سپس نصب از بخش «به‌روزرسانی و پشتیبان‌گیری». پس از نصب، سلامت ZIP و migration باید بررسی شود.
