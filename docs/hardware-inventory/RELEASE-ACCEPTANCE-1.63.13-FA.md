# Hardware Inventory 1.63.13 r27 — OCS Release Acceptance (FA)

## وضعیت و اصل پذیرش

r27 بر پایه ماژول 1.63.13 r26 است و جمع‌آوری کلاینت را به OCS Inventory NG Windows Agent 2.11.0.1 در حالت Standalone متصل می‌کند. OCS Server نصب نمی‌شود. تست‌های CI و XML نمونه، اثبات نصب واقعی GPO یا پوشش کامل ۵۱ فیلد خودکار نیستند.

تا زمانی که شواهد پایلوت واقعی Windows 7 SP1 x86 و Windows 10/11 x64 ثبت نشده، وضعیت انتشار **Release Candidate / پذیرش باز** است.

## 1) نسخه و اصالت OCS Agent

- دریافت Setup رسمی از GitHub Release تگ 2.11.0.1 پروژه OCSInventory-NG/WindowsAgent.
- بسته x86 و x64 باید پیش از استخراج با SHA-256 پین‌شده در workflow کنترل شوند.
- فایل استخراج‌شده باید Windows PE executable معتبر باشد و نسخه FileVersion/ProductVersion پس از نصب 2.11.0.1 باشد.
- گزینه‌های نصب Silent باید Standalone را انتخاب کنند: /S /NOSPLASH /NO_SYSTRAY /NOTAG /NO_SERVICE.
- امضای Authenticode و Publisher فایل‌های رسمی باید روی کلاینت پایلوت بررسی شود؛ هش فایل به‌تنهایی جایگزین اعتبار ناشر نیست.

## 2) XML واقعی و قرارداد داده

برای هر معماری:
- OCSInventory.exe با /local و /xml اجرا شود و XML محلی واقعی تولید کند.
- XML بدون DTD/ENTITY و با سقف اندازه مجاز به api/ocs-adapter.php ارسال شود.
- Adapter با شناسه Agent، توکن، Timestamp و HMAC-SHA256 درخواست را احراز هویت کند.
- hostname داخل XML باید دقیقاً با Agent ثبت‌شده در hardware_inventory_agents تطبیق کند؛ mismatch باید رد شود.
- XML به قرارداد JSON نسخه 1 تبدیل شود و کلاینت JSON را با Nonce و HMAC مستقل به api/hardware-inventory.php بفرستد.
- API اصلی باید Snapshot را ثبت کند، ACK معتبر برگرداند و Nonce تکراری را رد کند.
- تمام ۵۱ فیلد خودکار با شناسنامه مرجع مقایسه شوند. هر فیلدی که OCS استاندارد نمی‌دهد باید به‌عنوان not-attempted/unsupported ثبت شود؛ مقدار ساختگی یا وضعیت موفق کاذب مجاز نیست.
- اگر OCS یک بخش را گزارش نکند، مقدار قبلی آن بخش حفظ شود و provenance جدید به‌عنوان not-attempted باقی بماند.

## 3) حفاظت ۲۵ فیلد دستی

- پیش از اولین OCS Snapshot از شناسنامه پایلوت خروجی بگیرید.
- حداقل دو برداشت متوالی با OCS اجرا کنید.
- مقادیر ۲۵ فیلد دستی قبل/بعد باید دقیقاً برابر باشند.
- پروفایل دستی در hardware_inventory_profiles نگهداری می‌شود و API/Adapter OCS نباید آن جدول را UPDATE/DELETE کند.
- هر اختلاف حتی در یک فیلد دستی، شکست پذیرش است.

## 4) GPO، Credential و ACL

- ابتدا یک Windows 10/11 x64 و یک Windows 7 SP1 x86 انتخاب شوند.
- فایل credential هر دستگاه باید فقط به SYSTEM، Administrators و DOMAIN\COMPUTER$ دسترسی خواندن داشته باشد.
- حساب Computer یک دستگاه نباید بتواند فایل credential دستگاه دیگر را بخواند.
- Startup Script با هویت SYSTEM اجرا شود و اگر فایل COMPUTERNAME.ini وجود ندارد، آن دستگاه خارج از محدوده نصب بماند.
- OCS Agent باید بدون Windows Service نصب شود؛ Scheduled Task روزانه با هویت SYSTEM ساخته شود.
- TLS 1.2 و اعتبار گواهی HTTPS روی هر دو نسخه ویندوز بررسی شود.
- خطاهای نصب، ACL، Scheduled Task و ارتباط API باید در ProgramData لاگ شوند.

## 5) صف آفلاین و Retry

- پس از تولید XML، ارتباط API را موقتاً قطع کنید.
- XML باید در %ProgramData%\Ticket-HardwareInventory\OCS\outbox باقی بماند.
- پس از بازگشت ارتباط، همان XML باید دوباره ارسال و فقط پس از ACK معتبر حذف شود.
- خطای Adapter یا API نباید باعث حذف XML شود.
- ارسال دوباره با همان محتوای XML نباید به Agent اشتباه متصل شود؛ hostname binding باید برقرار باشد.

## 6) Agent و Collector قدیمی

- GPO جدید نباید Agent اختصاصی قدیمی Ticket را خودکار حذف کند.
- پس از دو Snapshot معتبر و تأیید پوشش داده، اسکریپت Uninstall-LegacyHardwareInventoryAgent.ps1 فقط روی کلاینت‌های پذیرفته‌شده اجرا شود؛ سپس ابزار cleanup-legacy-hwi-agent.php فایل‌های سمت سرور Agent اختصاصی را با پشتیبان‌گیری حذف کند.
- داده‌های ProgramData و صف قدیمی تا زمانی که نیاز به Rollback وجود دارد حفظ شوند؛ -PurgeData در پایلوت استفاده نشود.
- OCS Rollback با Uninstall-OCSAgent.ps1 باید Task و OCS Agent را حذف کند و داده‌های OCS را به‌صورت پیش‌فرض نگه دارد.
- Collector قدیمی Assets شامل client-agent/Collect-Inventory.ps1، tools/collect_server_inventory.ps1 و api/inventory.php تا زمانی که مسیرهای قدیمی Assets منتقل و آزموده نشده‌اند حذف نشود.

## 7) شواهد و تصمیم انتشار

| مورد | مدرک لازم | وضعیت اولیه |
|---|---|---|
| OCS x86/x64 | SHA-256 آرشیو رسمی، نسخه نصب‌شده، Publisher | CI + نیازمند کلاینت واقعی |
| XML Parser | fixture و تست نگاشت PHP | CI |
| HMAC/hostname binding | تست Adapter و API با توکن معتبر/نامعتبر و hostname متفاوت | CI |
| GPO/ACL | خروجی icacls برای دو کلاینت | باز؛ نیازمند دامنه واقعی |
| Windows 7 SP1 x86 | TLS 1.2، .NET Framework، نصب و برداشت XML | باز |
| Windows 10/11 x64 | نصب و برداشت XML | باز |
| ۵۱ فیلد خودکار | مقایسه شناسنامه و XML واقعی | باز |
| ۲۵ فیلد دستی | گزارش مقایسه قبل/بعد دو برداشت | باز |
| Retry آفلاین | فایل outbox قبل و بعد ACK | CI + نیازمند شبکه واقعی |
| حذف Agent قدیمی | گزارش سرویس و مسیرهای نصب پس از پذیرش | باز |

انتشار سراسری فقط پس از Pass شدن تمام موارد باز، تأیید مالک شبکه/امنیت و نگهداری گزارش‌های پایلوت مجاز است.
