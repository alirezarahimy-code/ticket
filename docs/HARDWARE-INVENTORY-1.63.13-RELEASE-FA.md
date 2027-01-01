# Ticket Hardware Inventory 1.63.13 — بستهٔ r29 (کنترل تغییر سخت‌افزار و شناسنامه)

## هدف این بسته

این بسته برای نصب مجدد/ترمیم نسخهٔ ۱٫۶۳٫۱۳ ساخته می‌شود و ادامهٔ بستهٔ r28 است. r29 همهٔ فایل‌های متعلق به Hardware Inventory، مستندات، ابزارها و اسکریپت‌های ایجنت را به‌صورت کامل حمل می‌کند و تغییرات r29 را روی نصب موجود اعمال می‌کند: کنترل تغییر سخت‌افزار با تصمیم مدیر IT، اتصال تیکت‌های IT به شناسنامه، کمبوی زندهٔ کاربران AD، سه فیلد خودکار شناسنامه، گزارش‌های اصلاح‌شده و کارت «لیست سیاه» در داشبورد.

جزئیات تغییرات در `downloads/CHANGE-REPORT-FA-1.63.13-r29.md` و مشخصات بسته در `docs/HARDWARE-INVENTORY-1.63.13-r29-PACKAGE-FA.md` آمده است.

## ساختار کامل ماژول

نقطهٔ ورود مستقل `hardware-inventory.php` و تمام فایل‌های `modules/hardware-inventory` همراه بسته هستند. فایل `index.php` نیز از همان مبنای r26 بازگردانده شده است؛ `LegacyRoutes.php` نشانی‌های قدیمی `index.php?page=inventory` و `index.php?page=hardware-inventory` را به صفحهٔ مستقل هدایت می‌کند و نام میزبان جست‌وجوشده را در انتقال حفظ می‌کند. هشت تب ماژول:

1. داشبورد
2. رایانه‌ها و شناسنامه
3. فرم تحویل
4. راهنما (شروع از اینجا)
5. موجودی نرم‌افزار
6. گزارش‌ها و خروجی
7. تاریخچه و Audit
8. تنظیمات و امنیت

صفحهٔ رایانه‌ها شامل جست‌وجو، صفحه‌بندی، فهرست Active Directory، پینگ گروهی، انتخاب چندتایی، جزئیات دستگاه، شناسنامه، تاریخچهٔ Snapshot، یادداشت‌ها و برچسب‌ها است. فرم تحویل، موجودی نرم‌افزار، گزارش‌ها و تنظیمات نیز به‌صورت صفحات مستقل حفظ شده‌اند.

## قرارداد شناسنامه

ساختار شناسنامه دقیقاً **۷۶ فیلد** است:
- ۵۱ فیلد خودکار
- ۲۵ فیلد دستی

فیلدهای دستی در جدول پروفایل مستقل نگهداری می‌شوند. API برداشت و Adapter مربوط به OCS اجازهٔ نوشتن در آن جدول را ندارند. Asset Tag/شماره اموال یک ویژگی مدیریتی جدا از ۷۶ فیلد شناسنامه است؛ فقط وقتی مقدار قبلی خالی باشد از BIOS پر می‌شود و مقدار دستی موجود بازنویسی نمی‌شود.

## Agent و Collector

- **تنها مسیر برداشت:** Agent رسمی OCS Inventory NG 2.11.0.1 (x86/x64) در حالت Standalone، سپس Adapter امن XML و API ماژول. OCS Server یا دیتابیس جداگانه لازم نیست.
- **حذف کامل مسیرهای قدیمی:** این بسته هیچ فایل، سورس، باینری، اسکریپت یا ابزار ایجنت و Collector اختصاصی قدیمی را حمل نمی‌کند. مسیر قدیمی در سامانه غیرفعال است و توکن آن پذیرفته نمی‌شود.

اعتبارنامهٔ OCS در جداول مستقل `hardware_inventory_ocs_credentials` و `hardware_inventory_ocs_previous_tokens` نگهداری می‌شود. فایل اعتبارنامهٔ هر دستگاه با ACL محدود به Computer Account خودش، SYSTEM و Administrators محافظت می‌شود.

## مهاجرت‌های ماژول استخراج (r29)

این بسته همهٔ مهاجرت‌های ماژول استخراج را در ریشهٔ `migrations/` و کپی `files/migrations/` حمل می‌کند:

- `043-hardware-inventory-core.sql` — جداول اصلی ماژول.
- `044-hardware-inventory-notes-and-tags.sql` — یادداشت‌ها و برچسب‌ها.
- `045-hardware-inventory-profiles.sql` — جدول مستقل شناسنامهٔ دستی.
- `046-hardware-inventory-security-hardening.sql` — سخت‌سازی امنیتی.
- `047-hardware-inventory-independent-permissions.sql` — مجوزهای مستقل ماژول.
- `048-hardware-inventory-view-permission-dependency.sql` — وابستگی مجوز مشاهده.
- `049-hardware-inventory-search-index.sql` — افزودن search_text و حذف Fulltext پرهزینهٔ payload.
- `050-hardware-inventory-handovers.sql` — جداول فرم تحویل.
- `052-hardware-inventory-switches.sql` — فرادادهٔ سوییچ و نگاشت MAC/Port.
- `053-hardware-inventory-core.sql` — هم‌تراز با نصب‌های قبلی.
- `054-hardware-inventory-ocs-credentials.sql` — اعتبارنامه‌های جداگانهٔ OCS.
- `055-hardware-inventory-change-control.sql` — کنترل تغییر سخت‌افزار (تغییر تازهٔ r29).

همهٔ مهاجرت‌ها idempotent هستند؛ مهاجرت‌هایی که در `schema_updates` ثبت شده‌اند دوباره اجرا نمی‌شوند. مهاجرت ۰۴۹ با نام متفاوت از صف استقرار قدیمی r27 است؛ بنابراین جدول صف قبلی حذف نمی‌شود.

## امنیت و رفتار برداشت OCS

Adapter فقط HTTPS معتبر را می‌پذیرد و HMAC-SHA256، Timestamp، Nonce یکتا، محدودیت نرخ و اندازهٔ XML را کنترل می‌کند. XML با DTD/External Entity پردازش نمی‌شود. خروجی XML تا دریافت ACK معتبر در صف محلی می‌ماند. اگر OCS بخشی را گزارش نکند، مقدار ساختگی تولید نمی‌شود؛ مقدار قبلی معتبر حفظ می‌شود و فیلد فاقد دادهٔ قبلی خالی/ناموجود می‌ماند. پوشش واقعی هر فیلد باید روی کلاینت‌های پایلوت اندازه‌گیری شود.

## آزمون و محدودیت

آزمون‌های CI این بسته شامل بررسی قرارداد ۷۶ فیلدی، تست Adapter XML، تست مهاجرت‌های MariaDB، تست API و توکن‌های مستقل، تست صفحات ماژول، بررسی بسته با Reader/Extractor واقعی updater و Parse اسکریپت‌های PowerShell است. این آزمون‌ها جایگزین آزمایش واقعی با Domain Controller، GPO، Firewall، SMB/WinRM، آنتی‌ویروس و کلاینت‌های سازمان نیستند.

این بسته روی سرور عملیاتی کاربر نصب نشده است. پیش از استقرار انبوه باید نسخهٔ پشتیبان کامل تهیه و OCS روی یک Windows 7 x86 و یک Windows 10/11 x64 پایلوت شود.

## مشخصات تحویل

- Version: `1.63.13` (same-version repair/reinstall)
- Source baseline: `arena/8b25ac53-ticket`
- Repair branch: `arena/hwi-ocs-preserve-full-module`
- Main branch: دست‌نخورده
- Package includes: entrypoint مستقل، تمام صفحات ماژول، APIها، Agent رسمی OCS x86/x64، اسکریپت‌های GPO و Collector OCS، ابزار GPO، همهٔ مهاجرت‌های ماژول و راهنمای فارسی. هیچ فایل ایجنت یا Collector اختصاصی قدیمی در بسته نیست.
