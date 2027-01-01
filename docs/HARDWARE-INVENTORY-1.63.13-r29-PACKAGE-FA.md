# ثبت بستهٔ ۱٫۶۳٫۱۳ r29 — Hardware Inventory

> شاخهٔ ثبت: `arena/0252ad53-ticket` (همان شاخهٔ r28)

## مشخصات بسته

| مورد | مقدار |
|---|---|
| نام بسته | `ticket-hardware-inventory-1.63.13-r29-change-control.zip` |
| نسخه | `1.63.13` (نیازمند نسخهٔ `1.63.13`) |
| نوع | same-version repair/reinstall |
| ساختار | `manifest.json` + `migrations/*.sql` + `files/...` |
| مهاجرت‌ها | `043` تا `050`، `052`، `053`، `054`، `055` |
| فایل checksum | `downloads/ticket-hardware-inventory-1.63.13-r29-change-control.zip.sha256` |

## محتوای بسته

- ماژول کامل Hardware Inventory، نقطهٔ ورود `hardware-inventory.php`، APIها و Adapter OCS
- Agent رسمی OCS Inventory NG 2.11.0.1 برای x86 و x64 و همهٔ اسکریپت‌های GPO/نصب/استقرار OCS؛ هیچ فایل یا ابزار ایجنت و Collector اختصاصی قدیمی در بسته نیست
- ابزارهای `tools/` و `tools/hardware-inventory/`
- مستندات `docs/` شامل راهنمای نصب OCS، یادداشت انتشار، معیار پذیرش و همین سند
- گزارش تغییرات: `downloads/CHANGE-REPORT-FA-1.63.13-r29.md`

## تغییرات r29

جزئیات کامل در `downloads/CHANGE-REPORT-FA-1.63.13-r29.md` آمده است: بازهٔ استخراج، کنترل تغییر سخت‌افزار با تصمیم مدیر IT، اتصال تیکت‌های IT به شناسنامه، کمبوی زندهٔ کاربران AD، سه فیلد خودکار شناسنامه، گزارش‌های اصلاح‌شده و کارت «لیست سیاه» در داشبورد.

## وضعیت نصب

این بسته در همین شاخه فقط نگهداری می‌شود. نصب آن باید از بخش «به‌روزرسانی و پشتیبان‌گیری» و پس از پشتیبان‌گیری کامل انجام شود.
