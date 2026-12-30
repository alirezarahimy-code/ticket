# یادداشت انتشار Ticket Hardware Inventory 1.63.13 r27 — OCS

## هدف نسخه

این r27 بر پایه کد ماژول 1.63.13 r26 ساخته می‌شود. تغییر اصلی، جایگزینی مسیر جمع‌آوری کلاینت با **OCS Inventory NG Windows Agent 2.11.0.1** است. OCS Agent در حالت Standalone XML محلی تولید می‌کند؛ OCS Server نصب نمی‌شود.

## آنچه حفظ شده است

- شناسنامه ۷۶ فیلدی موجود: ۵۱ خودکار و ۲۵ دستی.
- فرم، ساختار جدول‌های ماژول، جدول Snapshot و جدول پروفایل دستی.
- مجوزهای مستقل ماژول، تاریخچه Snapshot، یادداشت‌ها، برچسب‌ها و خروجی‌ها.
- API اصلی api/hardware-inventory.php و احراز هویت HMAC، Nonce، Rate Limit، ثبت رویداد و کنترل Agent فعال/غیرفعال.
- migrations 043 تا 049 از پایه r26؛ Adapter OCS migration جدیدی اضافه نمی‌کند.
- فهرست AD، انتخاب چند رایانه و بررسی Ping در صفحه Hardware Inventory.

## تغییرات r27

- اضافه شدن modules/hardware-inventory/OcsXmlAdapter.php برای تبدیل XML رسمی OCS به قرارداد Snapshot فعلی.
- اضافه شدن api/ocs-adapter.php با احراز هویت Agent و تطبیق دقیق hostname ثبت‌شده با XML.
- اضافه شدن Collector PowerShell با امضای HMAC برای XML و JSON، outbox پایدار و حذف XML فقط پس از ACK API اصلی.
- اضافه شدن GPO installer برای OCS Agent 2.11.0.1 در x86 و x64، نصب Standalone بدون Windows Service و Scheduled Task روزانه.
- اضافه شدن ابزار CLI برای ساخت فایل اعتبارنامه مجزای هر رایانه و ACL محدود به Computer Account.
- نگاشت BIOS Asset Tag فقط برای پر کردن شماره اموال خالی؛ شماره سریال دیسک از STORAGES/SERIALNUMBER به Snapshot منتقل می‌شود.
- اضافه شدن اسکریپت‌های Test و Uninstall برای OCS و حذف Agent اختصاصی قدیمی پس از پذیرش.
- تغییر عملیات انتخاب رایانه در UI: ثبت هویت Agent برای OCS؛ توکن خام در مرورگر نمایش داده نمی‌شود و فایل‌های اعتبارنامه با ابزار CLI ساخته می‌شوند.

## نگاشت داده و حفاظت دستی

Adapter فقط داده‌های خودکار را از XML استخراج می‌کند. فیلدهای دستی در hardware_inventory_profiles هستند و در مسیر Adapter/API به‌روزرسانی نمی‌شوند. اگر XML استاندارد OCS یک بخش را نداشته باشد، مقدار قبلی Snapshot برای همان بخش حفظ می‌شود و provenance آن منبع به‌عنوان تلاش‌نشده باقی می‌ماند. اگر مقدار قبلی وجود نداشته باشد، مقدار ساختگی تولید نمی‌شود.

## Agent/Collector قدیمی

- Agent اختصاصی .NET قبلی به‌عنوان Agent جدید r27 توزیع نمی‌شود.
- GPO جدید آن را خودکار حذف نمی‌کند. پس از دو Snapshot معتبر و تأیید عدم تغییر ۲۵ فیلد دستی، می‌توان Uninstall-LegacyHardwareInventoryAgent.ps1 را روی کلاینت اجرا کرد؛ ابزار cleanup-legacy-hwi-agent.php فایل‌های سمت سرور Agent اختصاصی را با پشتیبان‌گیری حذف می‌کند.
- Collector قدیمی Assets (client-agent/Collect-Inventory.ps1، tools/collect_server_inventory.ps1 و api/inventory.php) تا زمان انتقال و آزمون کامل صفحات قدیمی حذف نمی‌شود.

## محدودیت پذیرش

تست XML نمونه و CI، جایگزین اجرای واقعی OCS 2.11.0.1 روی Windows 7 SP1 x86 و Windows 10/11 x64 نیست. موارد زیر باید در پایلوت ثبت شوند:
- TLS 1.2 و اعتماد گواهی HTTPS روی کلاینت.
- نصب GPO و ACL اختصاصی Computer Account.
- XML واقعی OCS و نگاشت تمام ۵۱ فیلد خودکار.
- دو برداشت متوالی، ارسال مجدد outbox پس از قطع ارتباط و تطبیق hostname.
- حفظ تمام ۲۵ فیلد دستی.

تا تأیید این موارد، r27 وضعیت Release Candidate دارد و نصب سراسری توصیه نمی‌شود.
