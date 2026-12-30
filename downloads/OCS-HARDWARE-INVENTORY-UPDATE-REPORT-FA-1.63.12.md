گزارش ساخت بسته OCS Hardware Inventory — نسخه 1.63.12

شاخه: arena/ocs-hardware-inventory-delivery
نسخه و پیش‌نیاز: 1.63.12 / 1.63.12
نوع: بسته Update برای System Update؛ نصب مجدد همان نسخه
مهاجرت دیتابیس: ندارد
Agent: OCS Inventory NG Windows Agent 2.11.0.1، x86 و x64

فایل‌های اجرایی همراه:
- client-agent/x86/OCS-NG-Windows-Agent-Setup.exe | SHA-256 EXE: 5ea27654ea0389e32bce9c10de1a49aef223ec5a03ae0401927a53fdb38b2404 | آرشیو رسمی: OCS-Windows-Agent-2.11.0.1_x86.zip | SHA-256 ZIP: c665f2a9f2f1ed29744b80c950af6f64eb6608f7af05016b22d34bb45a6234b6 | عضو ZIP: OCS-Windows-Agent-2.11.0.1_x86/OCS-Windows-Agent-Setup-x86.exe
- client-agent/x64/OCS-NG-Windows-Agent-Setup.exe | SHA-256 EXE: 6dd18e9a9a922a5a40df6ff1b7a851bf012d2ab5c3dbe556732fffb20b069018 | آرشیو رسمی: OCS-Windows-Agent-2.11.0.1_x64.zip | SHA-256 ZIP: 50273e19eddd63eb235dfba9114411e16a38ea6f5fdb96cec151a3769c449d01 | عضو ZIP: OCS-Windows-Agent-2.11.0.1_x64/OCS-Windows-Agent-Setup-x64.exe

کنترل‌ها:
- SHA-256 آرشیو رسمی x86/x64 پیش از استخراج.
- CRC آرشیوهای رسمی و ZIP نهایی.
- کنترل MZ برای فایل‌های Setup.
- manifest شامل فهرست دقیق فایل‌ها و SHA-256 تک‌تک فایل‌ها.
- payload شامل GPO installer، Collector، ساخت Scheduled Task و provision اعتبارنامه محافظت‌شده per-device است.
- API در برداشت مجدد فقط فیلدهای خودکار allowlist‌شده را refresh می‌کند؛ 25 فیلد دستی از mapper خودکار خارج‌اند.
- عدم وجود config.php، .env، storage، uploads و migration.
- فایل VERSION در payload همان 1.63.12 است؛ مهاجرت دیتابیس تعریف نشده است.

وضعیت پذیرش:
تست ایستا جایگزین اجرای واقعی Windows 7/10، HTTPS/TLS، GPO، و آزمون دو برداشت برای اثبات عدم تغییر 25 فیلد دستی نیست. تا پذیرش این موارد، نصب سراسری توصیه نمی‌شود.
