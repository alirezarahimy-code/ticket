# عامل ویندوزی Hardware Inventory

عامل ویندوزی اطلاعات سخت‌افزار و Active Directory را با دسترسی‌های بومی Windows جمع‌آوری می‌کند و از طریق HTTPS به API ماژول می‌فرستد. خروجی انتشار به‌صورت self-contained برای Windows x64 است.

## پیش‌نیازها
- Windows 10/11 یا Windows Server با WMI فعال
- .NET 10 SDK فقط برای Build؛ برای اجرای بستهٔ انتشار نیازی به نصب Runtime نیست
- HTTPS معتبر و دسترسی خروجی از کلاینت به سرور
- توکن عامل صادرشده از صفحه «موجودی سخت‌افزار»

## Build و انتشار
از پوشه agents/windows اجرا کنید:

```powershell
dotnet restore
dotnet publish -c Release -r win-x64 --self-contained true
```

## اجرای جمع‌آوری سخت‌افزار
متغیرها را در محیط امن سیستم تنظیم کنید؛ توکن را داخل فایل متنی، اسکریپت عمومی یا مخزن کد قرار ندهید:

```powershell
$env:TICKET_INVENTORY_URL = 'https://ticket.example.org/api/hardware-inventory.php'
$env:TICKET_INVENTORY_TOKEN = '<64-hex-agent-token>'
.\bin\Release\net10.0-windows\win-x64\publish\Ticket.HardwareInventory.Agent.exe
```

گزارش پیش از ارسال در صف محلی و به‌صورت اتمیک ذخیره می‌شود. در اجرای دستی یا Task Scheduler مسیر صف `%LOCALAPPDATA%\Ticket\HardwareInventory\outbox` است؛ در Windows Service مسیر صف به `%ProgramData%\Ticket\HardwareInventory\service-data\outbox` منتقل می‌شود.

صف تا ۱۰۰۰ گزارش یا ۱ گیگابایت ظرفیت دارد. در صورت پرشدن، فایل‌های قبلی حذف نمی‌شوند و اجرای جدید با خطا متوقف می‌شود. در اجرای بعدی، گزارش‌های قدیمی‌تر پیش از گزارش جدید ارسال می‌شوند. فایل‌های صف حاوی Snapshot سخت‌افزار هستند و باید مانند داده سازمانی محافظت شوند؛ پوشه از ACL پیش‌فرض پروفایل حساب اجراکننده استفاده می‌کند.

## نصب به‌صورت Windows Service (روش پیشنهادی برای سرور)
این روش بدون ورود کاربر اجرا می‌شود. ابتدا متغیرهای زیر را در سطح Machine تنظیم کنید؛ توکن را فقط در محیط امن و با دسترسی محدود نگه دارید:

```powershell
[Environment]::SetEnvironmentVariable('TICKET_INVENTORY_URL', 'https://ticket.example.org/api/hardware-inventory.php', 'Machine')
[Environment]::SetEnvironmentVariable('TICKET_INVENTORY_TOKEN', '<64-hex-agent-token>', 'Machine')
[Environment]::SetEnvironmentVariable('TICKET_INVENTORY_INTERVAL_MINUTES', '360', 'Machine')
```

اگر همگام‌سازی AD نیز لازم است، این متغیرها را هم در سطح Machine تنظیم کنید:

```powershell
[Environment]::SetEnvironmentVariable('TICKET_INVENTORY_DIRECTORY_URL', 'https://ticket.example.org/api/hardware-inventory-directory.php', 'Machine')
[Environment]::SetEnvironmentVariable('TICKET_AD_SERVER', 'dc01.example.local', 'Machine')
[Environment]::SetEnvironmentVariable('TICKET_AD_DOMAIN', 'example.local', 'Machine')
[Environment]::SetEnvironmentVariable('TICKET_AD_BASE_DN', 'OU=Computers,DC=example,DC=local', 'Machine')
[Environment]::SetEnvironmentVariable('TICKET_AD_LDAPS', 'true', 'Machine')
[Environment]::SetEnvironmentVariable('TICKET_AD_PORT', '636', 'Machine')
```

PowerShell را با دسترسی مدیر باز کنید. برای اجرای سرویس با حساب LocalSystem:

```powershell
.\install-service.ps1
```

برای محیط دامنه، gMSA گزینهٔ مناسب‌تری است. gMSA را در Active Directory بسازید، رایانه میزبان را در گروه مجاز به دریافت رمز مدیریت‌شده قرار دهید و حق `Log on as a service` را برای حساب در سیاست امنیتی میزبان/GPO مجاز کنید. ماژول PowerShell مربوط به Active Directory باید روی میزبان نصب باشد. نصب‌کننده `Test-ADServiceAccount` را بررسی می‌کند و در صورت نیاز حساب را روی میزبان نصب می‌کند:

```powershell
.\install-service.ps1 -ServiceAccount 'CORP\gmsaInventory$'
```

نصب‌کننده توکن را با Windows DPAPI در سطح LocalMachine رمز می‌کند و در `%ProgramData%\Ticket\HardwareInventory\agent-token.dpapi` با ACL محدود به SYSTEM، Administrators و حساب سرویس نگه می‌دارد؛ پس از شروع موفق سرویس، متغیر Machine حاوی توکن خام پاک می‌شود. برای چرخش توکن، مقدار جدید را موقتاً در Machine `TICKET_INVENTORY_TOKEN` قرار دهید و اجرا کنید: `.\rotate-agent-token.ps1`. سرویس با فاصلهٔ پیش‌فرض ۶ ساعت اجرا می‌شود؛ مقدار `TICKET_INVENTORY_INTERVAL_MINUTES` بین ۱۵ تا ۱۴۴۰ دقیقه قابل تنظیم است. گزارش‌های عملیاتی در Windows Application Event Log با منبع Ticket Hardware Inventory ثبت می‌شوند. صف‌های سخت‌افزار و AD سرویس در `%ProgramData%\Ticket\HardwareInventory\service-data` ذخیره می‌شوند و ACL آن‌ها به SYSTEM، Administrators و حساب سرویس محدود است. اگر متغیرهای AD تنظیم شده باشند، هر چرخه پس از جمع‌آوری سخت‌افزار، همگام‌سازی AD را نیز اجرا می‌کند. برای حذف سرویس:

```powershell
.\uninstall-service.ps1
```

حذف سرویس فایل توکن DPAPI را پاک می‌کند، اما صف‌های محلی سخت‌افزار و AD را برای بازیابی یا نصب مجدد نگه می‌دارد.

## زمان‌بندی جایگزین با Task Scheduler
اگر نمی‌خواهید Windows Service نصب کنید، می‌توانید عامل را با حساب کاربر فعلی و فقط هنگام ورود همان کاربر اجرا کنید:

```powershell
Set-ExecutionPolicy -Scope Process Bypass
.\install-task.ps1 -IncludeDirectorySync
```

این وظایف هر ۶ ساعت اجرا می‌شوند و برای اجرای مستقل در زمان Logoff مناسب نیستند. برای حذف آن‌ها:

```powershell
.\uninstall-task.ps1
```

اسکریپت حذف، صف‌های محلی را پاک نمی‌کند.

## همگام‌سازی Active Directory
گزارش‌های AD صف آفلاین مستقل دارند. در اجرای دستی یا Task Scheduler مسیر `%LOCALAPPDATA%\Ticket\HardwareInventory\directory-outbox` است؛ در Windows Service مسیر `%ProgramData%\Ticket\HardwareInventory\service-data\directory-outbox` استفاده می‌شود.

دسته‌ها با ترتیب زمانی ذخیره می‌شوند. در اجرای بعدی ابتدا صف قبلی ارسال می‌شود و تا وقتی حتی یک دسته باقی مانده باشد، جست‌وجوی جدید AD آغاز نمی‌شود. اگر جست‌وجوی LDAP در میانهٔ کار قطع شود، دستهٔ نهایی complete ساخته نمی‌شود؛ بنابراین رکوردهای قبلی stale نمی‌شوند. این صف نیز حاوی داده سازمانی است و باید با ACL حساب اجراکننده محافظت شود.

ابتدا هنگام صدور توکن در صفحه ماژول، گزینه «مجاز به همگام‌سازی Active Directory» را برای عامل اختصاصی سرور دامنه فعال کنید و دامنه و Search Base DN مجاز را ثبت کنید. توکن معمولی کلاینت‌ها اجازه اجرای API دایرکتوری ندارد. سرور دامنه و Search Base را با تنظیم ثبت‌شده برای عامل تطبیق می‌دهد؛ عامل نمی‌تواند با ارسال گزارش محدوده stale-marking را گسترش دهد. پس از اجرای مهاجرت 050، توکن عامل AD را با این محدوده صادر یا مجدداً صادر کنید.

این فرمان را روی رایانه عضو دامنه و با حسابی اجرا کنید که دسترسی Read به OUهای موردنظر دارد. احراز هویت از اعتبارنامه یکپارچه Windows/Negotiate استفاده می‌کند؛ رمز عبور AD در متغیر یا پایگاه داده ذخیره نمی‌شود.

```powershell
$env:TICKET_INVENTORY_DIRECTORY_URL = 'https://ticket.example.org/api/hardware-inventory-directory.php'
$env:TICKET_INVENTORY_TOKEN = '<64-hex-agent-token>'
$env:TICKET_AD_SERVER = 'dc01.example.local'
$env:TICKET_AD_DOMAIN = 'example.local'
$env:TICKET_AD_BASE_DN = 'OU=Computers,DC=example,DC=local'
$env:TICKET_AD_LDAPS = 'true'
$env:TICKET_AD_PORT = '636'
.\bin\Release\net10.0-windows\win-x64\publish\Ticket.HardwareInventory.Agent.exe --sync-ad
```

LDAPS به‌صورت پیش‌فرض فعال است و گواهی DC باید در زنجیره اعتماد Windows معتبر باشد. برای LDAP بدون TLS فقط در شبکه آزمایشگاهی ایزوله، `TICKET_AD_LDAPS=false` و پورت 389 را تنظیم کنید. جست‌وجو با LDAP paging انجام می‌شود. اگر جست‌وجو کامل نشود، هیچ رایانه‌ای برنگرداند یا رکورد GUID نامعتبر داشته باشد، همگام‌سازی ناقص ثبت می‌شود و رایانه‌های قبلی stale نمی‌شوند.

## پوشش فعلی
System / OS، BIOS، مادربرد، شاسی، CPU، ماژول‌های RAM و اطلاعات اسلات/حداکثر ظرفیت SMBIOS، دیسک‌های فیزیکی و پارتیشن‌ها با enrichment اختیاری Storage Management و SMART، آداپتورهای شبکه، GPU، مانیتورهای EDID از WMI، TPM، درایوهای نوری، USB، چاپگرها و باتری. داده‌های SMART و TPM به provider، درایور و سطح دسترسی وابسته‌اند؛ نبود داده به معنی سلامت قطعه نیست. الگوریتم تفسیر SMART و نگاشت نوع/فرم RAM از Marco (MIT) اقتباس شده است؛ پوشش WMI نیز به مدل سخت‌افزار، درایور و سطح دسترسی وابسته است.