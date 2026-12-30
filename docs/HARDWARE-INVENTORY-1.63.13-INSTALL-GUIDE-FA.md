# راهنمای نصب و راه‌اندازی Ticket Hardware Inventory — نسخه 1.63.13 r27 (OCS)

این بسته برای ارتقای سامانه Ticket از **1.63.12 به 1.63.13** ساخته می‌شود. مبنای کد ماژول، 1.63.13 r26 است و r27 مسیر جمع‌آوری اطلاعات را به OCS Inventory NG Windows Agent 2.11.0.1 متصل می‌کند.

## ۱. نکته مهم درباره Agent

Agent جدید **OCS Inventory NG Windows Agent 2.11.0.1** است؛ نه HardwareInventory.Agent.exe اختصاصی Ticket و نه OCS Server.

OCS Agent روی هر کلاینت به‌صورت Standalone اجرا می‌شود، XML محلی تولید می‌کند و اسکریپت Ticket آن را به Adapter می‌فرستد. OCS Management Server یا دیتابیس OCS نصب نمی‌شود. فایل Setup رسمی هر دو معماری x86 و x64 داخل ZIP به‌روزرسانی قرار می‌گیرد؛ بنابراین برای فعال‌سازی نصب کلاینت نیازی به دریافت Agent از Artifact جداگانه نیست.

## ۲. محتویات بسته

- ZIP به‌روزرسانی Ticket 1.63.13 r27: کد ماژول، migrations 043 تا 049، API/Adapter، اسکریپت‌های GPO، OCS Setup x86/x64 و راهنماها.
- فایل‌های OCS در مسیر files/client-agent/x86 و files/client-agent/x64 داخل ZIP هستند.
- پس از نصب به‌روزرسانی، مسیر client-agent در ریشه سامانه شامل اسکریپت‌ها و Setupهای OCS خواهد بود.
- config.php، .env، storage و uploads جایگزین نمی‌شوند.

## ۳. پشتیبان‌گیری و پیش‌نیاز

1. نسخه سامانه را کنترل کنید؛ باید 1.63.12 باشد.
2. از دیتابیس و کل پوشه نصب نسخه پشتیبان بگیرید و بازیابی را روی Staging آزمایش کنید.
3. پایگاه داده باید MySQL/MariaDB سازگار با نسخه فعلی و InnoDB باشد.
4. گواهی HTTPS سامانه باید روی کلاینت‌ها معتبر و مورد اعتماد Windows باشد.
5. برای Windows 7 SP1، TLS 1.2 و .NET Framework مناسب باید نصب و فعال باشد.
6. برای GPO، دسترسی Computer Startup Script و Share فقط‌خواندنی برای کلاینت‌های مجاز لازم است.
7. برای تولید فایل‌های اعتبارنامه، سرور Ticket باید Windows باشد و ابزار PHP CLI با دسترسی Administrator اجرا شود.

## ۴. نصب به‌روزرسانی Ticket

1. از ZIP جامع، فایل به‌روزرسانی داخلی را انتخاب کنید؛ در این نسخه خود ZIP r27 خروجی نهایی است.
2. وارد Ticket شوید و صفحه رسمی «به‌روزرسانی سامانه» را باز کنید.
3. ZIP به‌روزرسانی را بارگذاری کنید؛ پوشه کامل یا ZIPهای Agent جداگانه را بارگذاری نکنید.
4. نسخه پیش‌نیاز 1.63.12 و مقصد 1.63.13 را کنترل کنید.
5. نصب‌کننده داخلی manifest، SHA-256 فایل‌ها و migrations را بررسی می‌کند، از نسخه موجود پشتیبان می‌گیرد، migrations ثبت‌نشده را اجرا و فایل‌ها را جایگزین می‌کند.
6. نصب‌کننده فقط migrationهایی را که قبلاً در schema_updates ثبت نشده‌اند، به ترتیب 043 تا 049 اجرا می‌کند؛ هیچ فایل SQL را دستی اجرا نکنید.
7. پس از پیام موفقیت، نسخه Ticket را کنترل کنید؛ باید 1.63.13 باشد.
8. وجود این فایل‌ها را بررسی کنید:
   - api/ocs-adapter.php
   - modules/hardware-inventory/OcsXmlAdapter.php
   - client-agent/Collect-OCSInventory.ps1
   - client-agent/Install-OCSAgent-GPO.ps1
   - client-agent/x86/OCS-NG-Windows-Agent-Setup.exe
   - client-agent/x64/OCS-NG-Windows-Agent-Setup.exe

## ۵. ثبت رایانه‌های منتخب

1. وارد صفحه «شناسنامه سخت‌افزاری مستقل» شوید.
2. دریافت/تازه‌سازی فهرست Active Directory را اجرا کنید.
3. در صورت نیاز، فقط رایانه‌های منتخب را Ping کنید.
4. رایانه‌های موردنظر را انتخاب و «ثبت رایانه‌های انتخاب‌شده برای OCS» را بزنید.
5. این مرحله هویت Agent و توکن هش‌شده را در جدول‌های ماژول ثبت می‌کند؛ توکن خام در مرورگر نمایش داده نمی‌شود.

## ۶. ساخت اعتبارنامه اختصاصی برای GPO

روی سرور Ticket، پوشه‌ای خارج از Web Root بسازید؛ نمونه: D:\OCS-Credentials. آن را به‌صورت Share در دسترس Computer Accountهای مجاز قرار دهید. مجوز Share باید فقط خواندن باشد؛ ACL فایل‌ها به‌صورت جداگانه توسط ابزار تنظیم می‌شود.

از Command Prompt یا PowerShell با دسترسی Administrator در ریشه Ticket اجرا کنید:

~~~powershell
php tools/provision-ocs-gpo.php --share="D:\OCS-Credentials" --domain=ORG --all-enabled
~~~

برای محدود کردن به چند رایانه:

~~~powershell
php tools/provision-ocs-gpo.php --share="D:\OCS-Credentials" --domain=ORG --hosts=PC-01,PC-02
~~~

ORG را با NetBIOS Domain واقعی جایگزین کنید. ابزار برای هر Agent فعال ثبت‌شده، توکن جدید می‌سازد، توکن قبلی را برای ۷ روز جهت Rollback نگه می‌دارد، فایل COMPUTERNAME.ini می‌سازد و ACL آن را فقط به SYSTEM، Administrators و ORG\COMPUTER$ می‌دهد. هیچ توکنی در خروجی کنسول چاپ نمی‌شود.

اگر ابزار با خطای icacls مواجه شد، فایل را روی Share عمومی قرار ندهید؛ ابتدا ACL را اصلاح کنید و فرمان را مجدداً اجرا کنید.

## ۷. آماده‌سازی Share نصب و متغیرهای GPO

1. پوشه client-agent نصب‌شده در ریشه Ticket را به Share جداگانه‌ای منتقل کنید؛ نمونه \\FILESERVER\HWI-Deploy\client-agent.
2. ساختار x86، x64 و فایل‌های PS1 باید حفظ شود.
3. در Group Policy Preferences بخش Computer Configuration → Preferences → Windows Settings → Environment این متغیرها را در سطح Machine تعریف کنید:
   - HWI_OCS_CREDENTIAL_ROOT = \\FILESERVER\OCS-Credentials
   - HWI_OCS_ADAPTER_ENDPOINT = https://ticket.example.local/api/ocs-adapter.php
   - HWI_AGENT_ENDPOINT = https://ticket.example.local/api/hardware-inventory.php
4. در Computer Configuration → Policies → Windows Settings → Scripts → Startup، اسکریپت زیر را با Windows PowerShell و اجرای SYSTEM اضافه کنید:
   \\FILESERVER\HWI-Deploy\client-agent\Install-OCSAgent-GPO.ps1
5. GPO را ابتدا فقط به OU یا Security Group آزمایشی لینک کنید. رایانه‌ای که فایل COMPUTERNAME.ini ندارد، خارج از محدوده نصب باقی می‌ماند.

## ۸. رفتار نصب و جمع‌آوری روی کلاینت

- اسکریپت معماری x86/x64 را تشخیص می‌دهد و OCS Agent 2.11.0.1 را در حالت Silent و بدون Windows Service نصب/ارتقا می‌کند.
- اعتبارنامه مخصوص همان Computer را از Share می‌خواند و در %ProgramData%\Ticket-HardwareInventory\device-credentials.ini ذخیره می‌کند؛ ACL محلی فقط SYSTEM و Administrators را مجاز می‌کند.
- Scheduled Task روزانه با هویت SYSTEM و زمان پراکنده بین ساعت 01:00 تا 04:59 ساخته می‌شود.
- OCS با /local و /xml خروجی XML تولید می‌کند. XML به Adapter فرستاده می‌شود؛ پس از تبدیل به قرارداد JSON، payload با HMAC مستقل به API اصلی ارسال می‌شود.
- XML فقط پس از پاسخ acknowledged=true حذف می‌شود. در صورت قطع شبکه، فایل در outbox باقی می‌ماند و در اجرای بعدی دوباره ارسال می‌شود.
- گزارش‌ها در %ProgramData%\Ticket-HardwareInventory\logs قرار می‌گیرند.

## ۹. کنترل نصب و اولین برداشت

روی یک کلاینت آزمایشی با PowerShell Administrator اجرا کنید:

~~~powershell
.\Test-OCSAgent-Deployment.ps1
~~~

سپس:
1. وجود OCS Agent و نسخه 2.11.0.1 را کنترل کنید.
2. وجود Scheduled Task با نام Ticket OCS Hardware Inventory را کنترل کنید.
3. لاگ gpo-install.log و ocs-collector.log را بررسی کنید.
4. در Ticket، همان Agent را باز کنید و Snapshot جدید، زمان دریافت، CPU، RAM، BIOS Serial، Disk Serial، BIOS Asset Tag (فقط اگر شماره اموال قبلاً خالی بوده)، MAC و IP را کنترل کنید.
5. حداقل دو برداشت متوالی بگیرید و ۲۵ فیلد دستی را قبل و بعد مقایسه کنید.
6. یک بار ارتباط API را موقتاً قطع کنید؛ XML باید در outbox باقی بماند و پس از بازگشت ارتباط ارسال شود.

## ۱۰. فیلدهای ۷۶گانه و محدودیت OCS

فرم و دیتابیس شناسنامه تغییر نمی‌کنند: ۵۱ فیلد خودکار و ۲۵ فیلد دستی. Adapter فقط داده‌های خودکار موجود در XML را نگاشت می‌کند. OCS استاندارد ممکن است برخی اطلاعات خاص مانند OU و Last Logon دامنه، تعداد پروفایل‌های محلی، تاریخ نصب ویندوز یا برخی جزئیات تجهیزات جانبی را ارائه نکند. برای این موارد:
- اگر Snapshot قبلی مقدار معتبر داشته باشد، مقدار قبلی حفظ می‌شود و وضعیت منبع جدید «در این برداشت تلاش نشده» است.
- اگر هیچ مقدار قبلی وجود نداشته باشد، مقدار ساختگی تولید نمی‌شود.
- تکمیل پوشش ۵۱ فیلد فقط پس از بررسی XML واقعی کلاینت‌های سازمان و ثبت موارد کمبود پذیرفته می‌شود.
- ۲۵ فیلد دستی از مسیر OCS خارج‌اند و نباید تغییر کنند.

## ۱۱. Agent و Collector قدیمی

- Agent اختصاصی قبلی Ticket با سرویس TicketHardwareInventory در نصب GPO جدید خودکار حذف نمی‌شود.
- پس از پذیرش OCS، روی کلاینت‌های تأییدشده اجرا کنید:
  client-agent\Uninstall-LegacyHardwareInventoryAgent.ps1
  این اسکریپت سرویس و فایل‌های نصب Agent اختصاصی را حذف می‌کند و داده‌های ProgramData را حفظ می‌کند. -PurgeData را فقط پس از اطمینان از عدم نیاز به صف SQLite و Rollback استفاده کنید.
- برای Rollback خود OCS، client-agent\Uninstall-OCSAgent.ps1 را اجرا کنید؛ Task و OCS Agent حذف می‌شوند و داده‌های OCS به‌صورت پیش‌فرض حفظ می‌شوند.
- برای حذف فایل‌های سمت سرور Agent اختصاصی .NET و Worker قدیمی، پس از پذیرش OCS و تهیه پشتیبان، از ریشه Ticket اجرا کنید:  
  php tools/cleanup-legacy-hwi-agent.php --backup-dir="D:\HWI-Legacy-Backup" --confirm=remove-legacy-agent  
  این ابزار ابتدا ZIP پشتیبان خارج از Web Root می‌سازد و فقط پوشه Agent اختصاصی، DeploymentQueue.php و ابزارهای Worker امضای Agent را حذف می‌کند. اگر پاک‌سازی شکست بخورد، بازیابی از ZIP را تلاش می‌کند.
- Collector قدیمی Assets شامل client-agent/Collect-Inventory.ps1، tools/collect_server_inventory.ps1 و api/inventory.php است. این فایل‌ها و asset-profile.php حذف نمی‌شوند؛ هنوز به مسیرهای قدیمی Assets متصل‌اند. حذف آن‌ها فقط پس از انتقال و آزمون کامل مسیرهای قدیمی مجاز است.

## ۱۲. معیار پایان پایلوت

- یک کلاینت Windows 10/11 x64 و یک کلاینت Windows 7 SP1 x86 آزمایش شده باشند.
- GPO و Scheduled Task بدون دخالت کاربر عادی اجرا شوند.
- هر دستگاه فقط اعتبارنامه اختصاصی خودش را بخواند.
- XML واقعی از OCS 2.11.0.1 تولید و به Snapshot تبدیل شود.
- دو برداشت متوالی موفق باشند و صف آفلاین پس از قطع ارتباط تخلیه شود.
- ۲۵ فیلد دستی بدون تغییر بمانند.
- فهرست ۵۱ فیلد خودکار با نتیجه واقعی تطبیق داده شود و مواردی که OCS استاندارد ارائه نمی‌کند صریحاً ثبت شوند.
- Agent قدیمی فقط پس از تأیید این موارد حذف شود.

تا قبل از تکمیل این آزمون‌ها، نصب سراسری روی تمام رایانه‌های دامنه توصیه نمی‌شود.
