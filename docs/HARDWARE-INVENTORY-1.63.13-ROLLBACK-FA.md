# راهنمای Rollback — Hardware Inventory ۱.۶۳.۱۳

## اصل مهم
ماژول فقط جدول‌های `hardware_inventory_*` را می‌سازد و **هیچ جدول قدیمی (assets، tickets، …) را تغییر نمی‌دهد**. بازگشت کامل، بدون خطر برای داده‌های قدیمی انجام می‌شود. این مراحل روی یک نصب واقعی (با فرم «به‌روزرسانی» تیک) اجرا و آزمایش شده‌اند.

## الف) پیش از نصب (همیشه)
1. پشتیبان کامل از «پشتیبان‌گیری» تیک بگیرید و نسخه‌ای از آن را **بیرون از سرور** نگه دارید.
2. ابزار `hwi-preflight.php` را اجرا کنید (راهنمای تست)؛ فقط وقتی «SAFE TO INSTALL» نوشت نصب کنید.
3. نسخه‌ای از `config.php` کنار آن نگه دارید.

بستهٔ ارتقا هم قبل از اعمال، خودکار یک پوشه می‌سازد: `storage\backups\<تاریخ-ساعت>\` شامل دیتابیس (`<نام‌دیتابیس>.sql`) و اسنپشات فایل‌ها (`system-files-before-update.zip`). **این پوشه را پاک نکنید.**

## ب) اگر نصب وسط راه شکست خورد
جایگزینی فایل‌ها «rollback-safe» است: اگر کپی فایل‌ها وسط کار خطا بدهد، فایل‌های قبلی (و خود updater) و `VERSION` خودکار بازمی‌گردند. مهاجرت‌های دیتابیس قبل از فایل‌ها اعمال می‌شوند و فقط جدول تازه می‌سازند؛ نیازی به بازگرداندن دیتابیس نیست.

## ج) بازگشت کامل به ۱.۶۳.۱۰ (پس از نصب موفق) — چهار مرحله
**۱. بازگردانی فایل‌های جایگزین‌شده.** `config.php` فعلی را جدا کپی کنید (اسنپشات نسخهٔ قدیمی‌تر آن را دارد). سپس `storage\backups\<آخرین پوشه>\system-files-before-update.zip` را روی پوشهٔ برنامه استخراج (Extract) و فایل‌های موجود را جایگزین کنید. بعد `config.php` خودتان را برگردانید. `VERSION` باید `1.63.10` شود.

**۲. حذف فایل‌هایی که بسته اضافه کرده بود** (۴۷ فایل: ماژول، مستندات، مهاجرت‌ها، `api/hardware-inventory.php`). اسنپشات این‌ها را حذف نمی‌کند. ابزار `hwi-rollback-files.php` فقط همین‌ها را برمی‌دارد:
```
php hwi-rollback-files.php --app="C:\xampp\htdocs\ticket" --package="C:\path\ticket-update-1.63.13-hardware-inventory-20261205.zip"
```
این دستور **فقط نشان می‌دهد** چه چیزی حذف می‌شود و چیزی را عوض نمی‌کند. فهرست را بخوانید و اگر درست بود با `--yes` دوباره اجرا کنید. فقط فایل‌های فهرست‌شدهٔ بسته، فقط داخل پوشهٔ برنامه و پوشه‌های خالی‌شده حذف می‌شوند.

**۳. دیتابیس.** دو راه:
   - **ساده‌ترین:** بازیابی پشتیبان دیتابیس قبل از نصب (داده‌های بعد از نصب از دست می‌روند).
   - **فقط حذف ماژول** (داده‌های بقیهٔ سامانه حفظ می‌شود). ابتدا پشتیبان بگیرید، سپس:
```sql
SET FOREIGN_KEY_CHECKS=0;
DROP TABLE IF EXISTS hardware_inventory_rate_limits, hardware_inventory_previous_tokens,
  hardware_inventory_profiles, hardware_inventory_tags, hardware_inventory_notes,
  hardware_inventory_nonces, hardware_inventory_events, hardware_inventory_snapshots,
  hardware_inventory_agents;
SET FOREIGN_KEY_CHECKS=1;
DELETE FROM role_permissions WHERE permission LIKE 'hardware_inventory.%';
DELETE FROM user_access_group_permissions WHERE permission_code LIKE 'hardware_inventory.%';
DELETE FROM schema_updates WHERE migration LIKE '04%-hardware-inventory-%';
```
   با حذف جدول‌ها، **همهٔ شناسنامه‌ها، فیلدهای دستی و برداشت‌های ماژول پاک می‌شوند.** اگر لازم دارید، قبلش از «گزارش‌ها و خروجی ← شناسنامهٔ کامل همهٔ رایانه‌ها» یک CSV بگیرید.

**۴. بررسی.** کش مرورگر را پاک کنید (Ctrl+F5) و این‌ها را ببینید:
- صفحهٔ «تغییرات سامانه» نسخه را ۱.۶۳.۱۰ نشان بدهد.
- `SELECT COUNT(*) FROM schema_updates WHERE migration LIKE '04%-hardware-inventory-%';` عدد `0` بدهد.
- منوی Hardware Inventory نباشد و صفحه‌های دارایی‌ها، درخواست‌ها و گزارش‌ها بدون تغییر کار کنند.
- `php hwi-preflight.php ...` دوباره «SAFE TO INSTALL» بدهد؛ یعنی سامانه دقیقاً به نقطهٔ شروع برگشته و می‌توانید دوباره امتحان کنید (نصب مجدد بعد از Rollback هم آزمایش شده و کار می‌کند).

## د) رایانه‌ها (Collector محلی)
- GPO Startup را از OU بردارید (Unlink).
- روی رایانه‌ها (یا با یک GPO دیگر): `Install-HardwareInventory.ps1 -Uninstall` دو Task و پوشهٔ `C:\ProgramData\TicketHardwareInventory` را پاک می‌کند.
- اشتراک‌های `hwi-inbox$` و `hwi-tools$` و پوشه‌هایشان را حذف کنید.
- کلید `hardware_inventory` را از `config.php` بردارید (اختیاری؛ بی‌اثر می‌شود).

## هـ) نسخهٔ مستقل
دیتابیس مخصوص آن را Drop و پوشه را حذف کنید. روی تیک اثری ندارد.
