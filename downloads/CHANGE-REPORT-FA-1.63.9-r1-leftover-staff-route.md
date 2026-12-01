# گزارش انتشار ۱٫۶۳٫۹ — رفع نهایی دسترسی فهرست پرسنل غذای باقیمانده

## مبنای انتشار و علت اصلاح تکمیلی

این نسخه از بستهٔ منتشرشدهٔ **۱٫۶۳٫۸** به‌روزرسانی می‌شود و همهٔ اصلاح‌های آن و نسخه‌های قبل، از جمله محدودسازی گزارش غایبین مدیر معاونت و اصلاح‌های CD/DVD، را حفظ می‌کند.

پس از گزارش کاربر مشخص شد اصلاح ۱٫۶۳٫۸ فقط مجوز را داخل handler فهرست پرسنل تغییر داده بود؛ اما نگهبان مرکزی `food_ticket_route_allowed` پیش از اجرای آن handler درخواست را رد می‌کرد. در نتیجه حساب دارای `food.menu_edit` ولی فاقد `food.menu` هنوز فهرست را دریافت نمی‌کرد.

## اصلاح نهایی

- نگهبان مرکزی مسیر اکنون درخواست GET فهرست پرسنل را برای هر یک از مجوزهای `food.menu` یا `food.menu_edit` می‌پذیرد.
- شرط دسترسی در endpoint نیز با همین مجوزها هماهنگ است؛ نقش‌ها و محدودهٔ داده تغییر نکرده‌اند: فقط کاربران فعال و قابل تخصیص همان شرکت (`user` و `local_user`) برگردانده می‌شوند.
- مدیران بدون این دو مجوز همچنان دسترسی ندارند. مهاجرت پایگاه‌داده‌ای لازم نیست.

## لینک‌های مستقیم GitHub

- بستهٔ به‌روزرسانی: `https://github.com/alirezarahimy-code/ticket/raw/v1.63.9-r1-leftover-staff-route/downloads/ticket-update-1.63.9-r1-leftover-staff-route-20261119.zip`
- SHA-256 به‌روزرسانی: `https://github.com/alirezarahimy-code/ticket/raw/v1.63.9-r1-leftover-staff-route/downloads/ticket-update-1.63.9-r1-leftover-staff-route-20261119.zip.sha256`
- بستهٔ کامل: `https://github.com/alirezarahimy-code/ticket/raw/v1.63.9-r1-leftover-staff-route/downloads/ticket-full-1.63.9-r1-leftover-staff-route-20261119.zip`
- SHA-256 بستهٔ کامل: `https://github.com/alirezarahimy-code/ticket/raw/v1.63.9-r1-leftover-staff-route/downloads/ticket-full-1.63.9-r1-leftover-staff-route-20261119.zip.sha256`

## آزمون و نصب

- آزمون رگرسیون هم نگهبان مرکزی مسیر و هم مجوز داخل endpoint را بررسی می‌کند.
- پیش‌نیاز بستهٔ به‌روزرسانی: نسخهٔ **۱٫۶۳٫۷ یا بالاتر**. بسته تجمیعی، محتوای اصلاحی نسخهٔ ۱٫۶۳٫۸ را نیز در خود دارد؛ پیش از نصب پشتیبان بگیرید.
- پس از نصب، صفحه را با `Ctrl+F5` تازه‌سازی و فهرست را با حساب دارای `food.menu_edit` بررسی کنید.
