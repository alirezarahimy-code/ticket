# سرویس مکانی داخلی ناوگان

این پوشه پایه اجرایی سرویس مستقل مکانی است؛ این سرویس هنوز نصب یا به محیط عملیاتی متصل نشده است. آن را فقط در شبکه خصوصی و پشت firewall اجرا کنید. هیچ route عمومی اینترنتی برای آن تعریف نکنید.

## اجزا

- `public/index.php`: API داخلی PHP بدون Composer یا framework.
- `public/.htaccess`: rewrite مسیرهای API به front controller برای Apache؛ در Nginx باید معادل `try_files $uri /index.php?$query_string;` فقط در virtual host خصوصی تنظیم شود.
- `sql/001-fleet-geo.sql`: schema مرجع PostGIS، nonce replay protection و شمارنده نرخ.
- PostGIS مرجع یگانه geo_ref و مختصات است.
- Valhalla باید فقط روی loopback یا شبکه خصوصی قابل دسترسی باشد.

## متغیرهای محیطی

- `FLEET_GEO_PG_DSN`: مانند `pgsql:host=127.0.0.1;port=5432;dbname=fleet_geo`
- `FLEET_GEO_PG_USER`
- `FLEET_GEO_PG_PASSWORD`
- `FLEET_GEO_HMAC_SECRET`: دقیقاً همان secret تنظیم‌شده در config.php سامانه؛ حداقل ۳۲ بایت.
- `FLEET_GEO_VALHALLA_URL`: مانند `http://127.0.0.1:8002`
- `FLEET_GEO_DATA_VERSION`: شناسه نسخه import داده.
- `FLEET_GEO_MAX_CLOCK_SKEW`: اختیاری، پیش‌فرض ۶۰ ثانیه.
- `FLEET_GEO_RATE_LIMIT`: اختیاری، پیش‌فرض ۱۲۰ درخواست در دقیقه برای هر شناسه کلاینت.

PHP باید افزونه‌های PDO_PGSQL، cURL و JSON را داشته باشد. وب‌سرور باید document root را فقط روی پوشه public قرار دهد. فایل‌های SQL و مستندات نباید از وب قابل دریافت باشند.

## نصب پایه

1. یک دیتابیس PostgreSQL مستقل بسازید.
2. PostGIS و SQL این پوشه را اجرا کنید.
3. متغیرهای محیطی را در secret store سرویس تنظیم کنید؛ secret را در Git یا فایل قابل دانلود قرار ندهید.
4. Valhalla را با graph ساخته‌شده از همان نسخه OSM روی شبکه داخلی اجرا کنید.
5. سرویس PHP را با TLS معتبر داخلی، محدودیت دسترسی شبکه و document root پوشه public بالا بیاورید. در Apache، mod_rewrite و AllowOverride برای این پوشه فعال باشد؛ در Nginx، rewrite معادل را فقط در server block داخلی تنظیم کنید.
6. ابتدا با داده آزمایشی محدود، جست‌وجو، resolve، replay و route را آزمایش کنید.

## قرارداد

- `GET /internal/fleet/v1/places/search?q=...&limit=20`
- `POST /internal/fleet/v1/places/resolve`
- `POST /internal/fleet/v1/route/vehicle`

امضای HMAC دقیقاً مطابق `docs/architecture/FLEET-GEO-API-CONTRACT.md` است. timestamp باید در بازه مجاز باشد؛ nonce با درج اتمیک در PostgreSQL فقط یک‌بار پذیرفته می‌شود. بدنه خام پیش از JSON decode امضا می‌شود.

## ورود داده

این schema به‌تنهایی داده نقشه تولید نمی‌کند. importer OSM، استخراج معابر/POI، آدرس‌دهی فارسی، geocoding و ساخت graph/tile باید جداگانه تکمیل و با داده واقعی تهران و البرز آزمون شوند. تا آن زمان search فقط نقاطی را می‌یابد که به‌طور معتبر در `fleet_geo_places` وارد شده باشند و route فقط وقتی پاسخ می‌دهد که Valhalla graph مناسب داشته باشد.

## وضعیت آزمون

این package هنوز روی PostgreSQL/PostGIS/Valhalla اجرا نشده است. پیش از هر استفاده عملیاتی، lint PHP، اجرای SQL روی نسخه هدف، آزمون HMAC/replay/rate-limit، resolve، route چندتوقفی، مسیر ناممکن، محدودیت محدوده و آزمون بار الزامی است.
