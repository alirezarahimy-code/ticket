# فونت فارسی سامانه

فونت‌ها به‌صورت محلی و بدون وابستگی به اینترنت استفاده می‌شوند:

- `Vazirmatn-Regular.woff2`, `Vazirmatn-SemiBold.woff2`, `Vazirmatn-Bold.woff2`: متن اصلی رابط کاربری
- `Shabnam-Regular.woff2`, `Shabnam-Medium.woff2`, `Shabnam-Bold.woff2`: تیترها و عنوان‌ها
- `Vazir-Code.woff2`: کد، شناسه‌ها و مقادیر فنی
- `Samim-Regular.woff2`, `Samim-Medium.woff2`, `Samim-Bold.woff2`: فونت جایگزین آماده برای بخش‌های محتوایی آینده

ترتیب فعلی عمداً فقط Vazirmatn و Shabnam را در رابط اصلی فعال می‌کند تا ظاهر سامانه یکدست بماند.

## فونت اختیاری برچسب‌های نقشه آفلاین ناوگان (MapLibre GL)

برای نمایش برچسب‌های فارسی روی نقشه آفلاین (`fleet-map.php`)، فونت محلی `Noto Sans Arabic` از بسته پین‌شده `@fontsource/noto-sans-arabic@5.3.0` (تحت مجوز `OFL-1.1`) در زمان ساخت با اسکریپت‌های زیر به همین پوشه اضافه می‌شود:

- Linux/macOS: `bash scripts/vendor-map-fonts.sh`
- Windows PowerShell: `pwsh -File scripts/vendor-map-fonts.ps1`

فایل‌های تولیدی (بدون تغییر فونت‌های اصلی بالا):
- `noto-sans-arabic-arabic-400-normal.woff2`
- `noto-sans-arabic-arabic-700-normal.woff2`
- `noto-sans-arabic-latin-400-normal.woff2`
- `noto-sans-arabic-latin-700-normal.woff2`
- `OFL-1.1.txt` و `NOTO-SANS-ARABIC-SHA256SUMS`

در نبود این فایل‌ها، نقشه آفلاین همچنان بدون برچسب متنی کار می‌کند و هیچ درخواستی به اینترنت ارسال نمی‌شود.
