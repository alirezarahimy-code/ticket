# ماژول شناسنامه سخت‌افزاری — Ticket 1.63.13 r27 (OCS)

## معماری نهایی جمع‌آوری اطلاعات

عامل جمع‌آوری اطلاعات این نسخه **OCS Inventory NG Windows Agent 2.11.0.1** است؛ فایل اجرایی HardwareInventory.Agent.exe عامل OCS نیست و در بسته r27 به‌عنوان Collector جدید توزیع نمی‌شود.

OCS Agent به‌صورت Standalone روی کلاینت اجرا می‌شود و خروجی XML محلی تولید می‌کند. اسکریپت Ticket خروجی XML را با HMAC به api/ocs-adapter.php می‌فرستد؛ Adapter پس از احراز هویت، XML را به قرارداد JSON ماژول تبدیل می‌کند و کلاینت همان JSON را با امضای مستقل به api/hardware-inventory.php می‌فرستد. API اصلی مسئول ثبت Snapshot، کنترل Nonce، Rate Limit و ثبت زمان آخرین ارتباط است. **OCS Management Server نصب نمی‌شود و لازم نیست.**

## شناسنامه و حفاظت داده

- فرم شناسنامه مطابق ساختار فعلی Profile.php باقی می‌ماند: **۷۶ فیلد، شامل ۵۱ فیلد خودکار و ۲۵ فیلد دستی**.
- ۲۵ فیلد دستی فقط در hardware_inventory_profiles ذخیره می‌شوند؛ Adapter OCS اصلاً این فیلدها را تولید یا به‌روزرسانی نمی‌کند.
- داده‌های خودکار از Snapshot خوانده می‌شوند. اگر OCS XML بخشی را ارائه نکند، مقدار قبلی آن بخش در Snapshot جدید حفظ می‌شود و وضعیت منبع «در این برداشت تلاش نشده» باقی می‌ماند؛ مقدار ساختگی ساخته نمی‌شود.
- برای فیلدهایی که OCS استاندارد پوشش نمی‌دهد، پذیرش نهایی باید با XML واقعی کلاینت‌های سازمان انجام شود. مقدار خالی یا داده قبلی به‌عنوان برداشت تازه و موفق تلقی نمی‌شود.
- شماره اموال موجود در hardware_inventory_agents.asset_tag فقط زمانی از BIOS/ASSETTAG پر می‌شود که مقدار فعلی خالی باشد؛ مقدار دستی موجود هرگز بازنویسی نمی‌شود.
- شماره سریال دیسک از بخش STORAGES/SERIALNUMBER به physical_disks.SerialNumber نگاشت می‌شود.
- اطلاعات دستی ۲۵ فیلد، یادداشت‌ها، برچسب‌ها و تاریخچه Snapshot از مسیر جمع‌آوری OCS تغییر نمی‌کنند.

## اجزای تحویل

- api/ocs-adapter.php: احراز هویت HMAC و تبدیل XML؛ بدون نوشتن Snapshot.
- modules/hardware-inventory/OcsXmlAdapter.php: parser امن XML و نگاشت به قرارداد Snapshot فعلی.
- api/hardware-inventory.php: API اصلی موجود؛ ذخیره Snapshot، کنترل Nonce، HMAC، Rate Limit و revoke.
- client-agent/Collect-OCSInventory.ps1: اجرای OCS، ارسال XML، ارسال JSON امضاشده و صف پایدار خروجی در صورت قطع ارتباط.
- client-agent/Install-OCSAgent-GPO.ps1: نصب/ارتقای OCS Agent رسمی x86/x64 و تنظیم Scheduled Task.
- client-agent/Provision-OCSCredentials.ps1: نصب اعتبارنامه اختصاصی هر کلاینت در ProgramData با ACL محدود.
- client-agent/Configure-OCSInventory-Task.ps1: ساخت Scheduled Task روزانه با هویت SYSTEM.
- client-agent/Test-OCSAgent-Deployment.ps1: کنترل نصب، نسخه، اعتبارنامه و Task.
- client-agent/Uninstall-OCSAgent.ps1: حذف OCS و Task برای Rollback؛ داده‌ها را به‌صورت پیش‌فرض نگه می‌دارد.
- client-agent/Uninstall-LegacyHardwareInventoryAgent.ps1: حذف Agent اختصاصی قدیمی Ticket پس از پذیرش OCS؛ داده‌ها را به‌صورت پیش‌فرض حفظ می‌کند.
- tools/provision-ocs-gpo.php: تولید فایل اعتبارنامه مجزا برای هر رایانه و اعمال ACL حساب Computer.
- migrations 043 تا 049: اجزای دیتابیس ماژول r26؛ Adapter OCS migration جدیدی به دیتابیس اضافه نمی‌کند.

## راه‌اندازی GPO

1. در صفحه Hardware Inventory، فهرست Active Directory را دریافت کنید؛ در صورت نیاز رایانه‌های منتخب را Ping کنید.
2. رایانه‌های موردنظر را انتخاب و «ثبت رایانه‌های انتخاب‌شده برای OCS» را اجرا کنید.
3. روی سرور Ticket و در PowerShell/CMD با دسترسی Administrator، ابزار زیر را اجرا کنید:
   - همه Agentهای فعال ثبت‌شده:
     php tools/provision-ocs-gpo.php --share="D:\OCS-Credentials" --domain=ORG --all-enabled
   - فقط چند رایانه:
     php tools/provision-ocs-gpo.php --share="D:\OCS-Credentials" --domain=ORG --hosts=PC-01,PC-02
4. پوشه اعتبارنامه باید خارج از Web Root باشد و به‌صورت Share در دسترس Computer Accountها قرار گیرد. ابزار برای هر رایانه فایل COMPUTERNAME.ini می‌سازد و ACL آن را فقط به SYSTEM، Administrators و ORG\COMPUTER$ می‌دهد.
5. پوشه client-agent بسته را به یک Share فقط‌خواندنی برای کلاینت‌های مجاز منتقل کنید؛ زیرپوشه‌های x86 و x64 و فایل‌های PS1 باید کنار هم بمانند.
6. در Group Policy Preferences، متغیرهای Machine زیر را تعریف کنید:
   - HWI_OCS_CREDENTIAL_ROOT = مسیر UNC پوشه اعتبارنامه
   - HWI_OCS_ADAPTER_ENDPOINT = نشانی HTTPS مسیر /api/ocs-adapter.php
   - HWI_AGENT_ENDPOINT = نشانی HTTPS مسیر /api/hardware-inventory.php
7. اسکریپت client-agent\Install-OCSAgent-GPO.ps1 را به‌عنوان Computer Startup Script و با هویت SYSTEM اجرا کنید.
8. اسکریپت فقط رایانه‌ای را نصب می‌کند که فایل اعتبارنامه اختصاصی خودش را در Share داشته باشد. OCS Agent نسخه 2.11.0.1 به‌صورت Standalone نصب می‌شود؛ سپس Scheduled Task روزانه ایجاد می‌شود.
9. گزارش کلاینت در %ProgramData%\Ticket-HardwareInventory\logs و XMLهای ارسال‌نشده در پوشه outbox نگهداری می‌شوند.

## امنیت

- هر دو Endpoint فقط HTTPS را می‌پذیرند.
- هر درخواست با شناسه Agent، توکن، Timestamp، Nonce و HMAC-SHA256 امضا می‌شود.
- Adapter فقط XML را تبدیل می‌کند؛ API اصلی با امضای JSON مستقل، Nonce و Rate Limit آن را ذخیره می‌کند.
- توکن هر رایانه مجزا است؛ فایل اعتبارنامه در Share با ACL حساب Computer محدود می‌شود و در خط فرمان قرار نمی‌گیرد.
- توکن قبلی تا ۷ روز پس از Rotation برای Rollback پذیرفته می‌شود.
- XMLهای تأییدنشده حذف نمی‌شوند و در اجرای بعدی دوباره ارسال می‌شوند.

## Agent و Collector قدیمی

- Agent اختصاصی .NET با نام سرویس TicketHardwareInventory، Agent رسمی OCS نیست. GPO جدید آن را خودکار حذف نمی‌کند.
- پس از موفقیت پایلوت و دریافت حداقل دو Snapshot معتبر از هر گروه ویندوزی، اسکریپت client-agent/Uninstall-LegacyHardwareInventoryAgent.ps1 را روی کلاینت‌های تأییدشده اجرا کنید. گزینه -PurgeData را تا پایان بررسی صف SQLite و نیاز به Rollback استفاده نکنید.
- برای حذف فایل‌های سمت سرور Agent اختصاصی و Worker قدیمی، پس از پذیرش OCS و تهیه پشتیبان، ابزار tools/cleanup-legacy-hwi-agent.php را با --backup-dir خارج از Web Root و --confirm=remove-legacy-agent اجرا کنید. این ابزار Collector قدیمی Assets را حذف نمی‌کند.
- Collector قدیمی Assets یعنی client-agent/Collect-Inventory.ps1، tools/collect_server_inventory.ps1، api/inventory.php و asset-profile.php حفظ می‌شوند تا صفحات قدیمی Assets از کار نیفتند. حذف آن‌ها فقط پس از انتقال و آزمون کامل آن گردش کار مجاز است.

## محدودیت پذیرش

تست CI و XML نمونه، جایگزین اجرای واقعی OCS Agent روی Windows 7 SP1 x86 و Windows 10/11 x64 نیست. پیش از نصب سراسری باید نسخه Agent، TLS 1.2، GPO، ACL، XML واقعی، تطبیق hostname، دو برداشت متوالی و عدم تغییر ۲۵ فیلد دستی بررسی شوند. OCS ممکن است بعضی داده‌های خاص WMI/AD را در XML استاندارد ندهد؛ این موارد باید در گزارش پایلوت مشخص شوند.
