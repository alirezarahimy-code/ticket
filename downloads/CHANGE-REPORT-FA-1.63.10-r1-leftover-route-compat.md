# گزارش انتشار ۱٫۶۳٫۱۰ — سازگاری مسیر فهرست پرسنل با dispatcher قدیمی

## علت خطای ۴۰۴

پاسخ ثبت‌شدهٔ سرور «مسیر API برنامه غذایی پیدا نشد» است. این پیام از انتهای handler عمومی `food_order_api_handle()` صادر می‌شود؛ یعنی درخواست `food-menu/reconciliation-employees` در برخی استقرارها به handler عمومی سفارش غذا می‌رسد، نه مسیر اختصاصی food-ticket. اصلاح ۱٫۶۳٫۹ مسیر اختصاصی را به‌روزرسانی کرده بود، اما این مسیر سازگاری را نداشت.

## اصلاح

- مسیر GET `food-menu/reconciliation-employees` اکنون در handler عمومی سفارش غذا نیز پشتیبانی می‌شود؛ بنابراین چه dispatcher به مسیر food-ticket برود چه به handler عمومی سفارش، فهرست پاسخ می‌گیرد.
- مجوز همچنان باید `food.menu` یا `food.menu_edit` باشد؛ خروجی فقط کاربران فعال و قابل تخصیص (`user` و `local_user`) در همان شرکت را شامل می‌شود.
- اصلاح گزارش غایبین مدیر معاونت، اصلاح‌های CD/DVD و نسخه‌های ۱٫۶۳٫۸ و ۱٫۶۳٫۹ حفظ شده‌اند. مهاجرت تازه‌ای لازم نیست.

## دانلود مستقیم از GitHub

- بستهٔ به‌روزرسانی: `https://github.com/alirezarahimy-code/ticket/raw/v1.63.10-r1-leftover-route-compat/downloads/ticket-update-1.63.10-r1-leftover-route-compat-20261119.zip`
- SHA-256 به‌روزرسانی: `https://github.com/alirezarahimy-code/ticket/raw/v1.63.10-r1-leftover-route-compat/downloads/ticket-update-1.63.10-r1-leftover-route-compat-20261119.zip.sha256`
- بستهٔ کامل: `https://github.com/alirezarahimy-code/ticket/raw/v1.63.10-r1-leftover-route-compat/downloads/ticket-full-1.63.10-r1-leftover-route-compat-20261119.zip`
- SHA-256 کامل: `https://github.com/alirezarahimy-code/ticket/raw/v1.63.10-r1-leftover-route-compat/downloads/ticket-full-1.63.10-r1-leftover-route-compat-20261119.zip.sha256`

## پیش‌نیاز و آزمون

- بستهٔ تجمیعی از نسخهٔ **۱٫۶۳٫۷ یا بالاتر** قابل نصب است؛ پشتیبان بگیرید.
- آزمون رگرسیون هر دو مسیر dispatcher و مجوزهای فهرست را بررسی می‌کند.
- پس از نصب، با حساب دارای `food.menu_edit` فهرست را دوباره باز کنید. اگر خطا ماند، متن Response و نسخهٔ `VERSION` از همان پوشه‌ای را بفرستید که Apache سرو می‌کند؛ کوکی یا سربرگ Cookie نفرستید.
