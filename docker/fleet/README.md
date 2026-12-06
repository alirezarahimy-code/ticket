# راهنمای اجرای سریع Docker برای ماژول مدیریت ناوگان

این بسته محیط یکپارچه **PHP 8.2 (Apache) + MariaDB 10.11** و به‌صورت اختیاری **PostGIS 16 + `geo-service` + Valhalla** را برای تست، توسعه و استقرار داخلی فراهم می‌کند.

## ۱) اجرای سریع سامانه + دیتابیس (حالت دوگانه بدون نقشه / ظرفیت‌محور)

```bash
docker compose -f docker-compose.fleet.yml up -d --build
```

- سامانه روی `http://localhost:8080` بالا می‌آید و `schema.sql` به‌صورت خودکار (شامل تمام ۳۲ جدول `fleet_*` و رکورد `043-fleet-core.sql`) بارگذاری می‌شود.
- برای اجرای تست‌های خودکار یکپارچگی و هم‌زمانی دواتصاله داخل کانتینر:

```bash
docker compose -f docker-compose.fleet.yml exec app \
  env DB_HOST=mariadb DB_USER=root DB_PASS=change-root-in-env \
  php tests/fleet/run-fleet-integration.php
```

## ۲) فعال‌سازی اختیاری سرویس نقشه آفلاین تهران و البرز + Valhalla

1. دارایی‌های آفلاین MapLibre (و در صورت تمایل فونت فارسی) را از قبل دریافت کنید:
   ```bash
   bash scripts/vendor-maplibre.sh
   bash scripts/vendor-map-fonts.sh   # اختیاری
   ```
2. سرویس‌های پروفایل `geo` (و `routing` پس از قراردادن فایل گراف Valhalla در ولوم `fleet_valhalla_tiles`) را اجرا کنید:
   ```bash
   docker compose -f docker-compose.fleet.yml --profile geo --profile routing up -d --build
   ```
3. مرز پوشش تهران و البرز و داده OSM را مطابق `geo-service/README.md` درون PostGIS وارد کنید.
4. برای امنیت محیط عملیاتی، مقابل `geo-service` یک reverse proxy با **HTTPS (TLS)** داخلی قرار دهید و `FLEET_GEO_ENABLED=true`، `FLEET_GEO_BASE_URL=https://...` و `FLEET_GEO_HMAC_SECRET` (حداقل ۳۲ کاراکتر تصادفی) را تنظیم کنید.
