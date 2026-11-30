# عامل ویندوزی Hardware Inventory

این پروژه عامل اولیهٔ ویندوزی است که اطلاعات پایهٔ سخت‌افزار را با WMI می‌خواند و از طریق HTTPS به API ماژول ارسال می‌کند.

## پیش‌نیازها
- Windows 10/11 یا Windows Server با WMI فعال
- .NET 10 SDK برای Build؛ خروجی انتشار به‌صورت self-contained win-x64 است
- HTTPS معتبر و دسترسی خروجی از کلاینت به سرور
- توکن مستقل صادرشده از صفحه «موجودی سخت‌افزار»

## Build و انتشار
از پوشه `agents/windows`:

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

کد خروجی صفر یعنی صف محلی خالی شده و همه گزارش‌های صف‌شده پاسخ موفق API گرفته‌اند. اگر سرور در دسترس نباشد، گزارش ابتدا به‌صورت اتمیک در مسیر زیر ذخیره می‌شود و در اجرای بعدی، گزارش‌های قدیمی‌تر قبل از گزارش جدید ارسال می‌شوند:

`%LOCALAPPDATA%\Ticket\HardwareInventory\outbox`

صف تا ۱۰۰۰ گزارش یا ۱ گیگابایت ظرفیت دارد؛ در صورت پرشدن، فایل‌های قبلی حذف نمی‌شوند و اجرای جدید با خطا متوقف می‌شود تا داده بی‌صدا از دست نرود. فایل‌های صف حاوی Snapshot سخت‌افزار هستند و باید مانند داده سازمانی محافظت شوند. پوشه از ACL پیش‌فرض پروفایل کاربر ویندوز استفاده می‌کند؛ برای اجرای تحت حساب سرویس، همان حساب باید پروفایل و دسترسی پایدار به این مسیر داشته باشد.

## زمان‌بندی اجرای خودکار

پس از تنظیم متغیرهای محیطی در سطح User یا Machine و بازکردن PowerShell با همان حسابی که قرار است عامل را اجرا کند:

```powershell
Set-ExecutionPolicy -Scope Process Bypass
.\install-task.ps1
```

این اسکریپت Task Scheduler را برای اجرای هر ۶ ساعت ثبت می‌کند. وظایف از طریق \`run-agent.ps1\` اجرا می‌شوند؛ خروجی و خطاها در \`%LOCALAPPDATA%\Ticket\HardwareInventory\logs\` با نگهداری ۳۰ روزه ثبت می‌شوند. وظیفه به‌صورت پیش‌فرض با حساب کاربر فعلی و فقط هنگام ورود همان کاربر اجرا می‌شود؛ این نسخه Windows Service نیست و اجرای مستقل در زمان Logoff را تضمین نمی‌کند.
برای اجرای بدون نشست کاربر، نصب‌کننده از gMSA دامنه نیز پشتیبانی می‌کند: ابتدا gMSA را در Active Directory ایجاد کنید، رایانه میزبان را مجاز به دریافت رمز مدیریت‌شده کنید، دسترسی Read به OU هدف و حق Log on as a batch job را بدهید؛ سپس متغیرهای \`TICKET_*\` را در سطح Machine تنظیم و نصب‌کننده را از PowerShell مدیر اجرا کنید:
 \`.\install-task.ps1 -IncludeDirectorySync -ServiceAccount 'CORP\gmsaInventory$'\`
در این حالت هیچ رمز عبوری در اسکریپت یا Task Scheduler ذخیره نمی‌شود. این روش جایگزین Windows Service نیست؛ از Task Scheduler با هویت gMSA استفاده می‌کند.

```powershell
.\uninstall-task.ps1
```

اسکریپت حذف، صف محلی گزارش‌ها را پاک نمی‌کند.

## همگام‌سازی Active Directory

گزارش‌های AD نیز صف آفلاین مستقل دارند: `%LOCALAPPDATA%\\Ticket\\HardwareInventory\\directory-outbox`. دسته‌ها با ترتیب زمانی ذخیره می‌شوند؛ هنگام اجرای بعدی ابتدا صف قبلی ارسال می‌شود و تا زمانی که حتی یک دسته باقی مانده باشد، جست‌وجوی جدید AD آغاز نمی‌شود. اگر جست‌وجوی LDAP در میانهٔ کار قطع شود، دستهٔ نهایی complete ساخته نمی‌شود؛ بنابراین رکوردهای قبلی stale نمی‌شوند. این صف مانند صف سخت‌افزار حاوی اطلاعات سازمانی است و باید با ACL حساب اجراکننده محافظت شود.

ابتدا هنگام صدور توکن در صفحه ماژول، گزینه «مجاز به همگام‌سازی Active Directory» را برای عامل اختصاصی سرور دامنه فعال کنید. توکن معمولی کلاینت‌ها اجازه اجرای API دایرکتوری ندارد.

برای نصب وظیفه زمان‌بندی‌شده AD، پس از تنظیم متغیرهای زیر، نصب‌کننده را با گزینه `-IncludeDirectorySync` اجرا کنید: `.\install-task.ps1 -IncludeDirectorySync`. این وظیفه نیز فقط در نشست کاربر واردشده اجرا می‌شود.

هنگام صدور عامل AD در صفحه ماژول، علاوه بر فعال‌کردن مجوز AD، دامنه و Search Base DN مجاز را نیز ثبت کنید. سرور همین محدوده را در پایگاه داده کنترل می‌کند و عامل نمی‌تواند با ارسال گزارش، دامنه یا محدوده stale-marking را گسترش دهد. پس از اجرای مهاجرت 050، توکن عامل AD را با این محدوده صادر یا مجدداً صادر کنید.

این فرمان را روی یک رایانه عضو دامنه و با حسابی اجرا کنید که دسترسی Read به OUهای موردنظر دارد. احراز هویت از اعتبارنامه یکپارچه Windows/Negotiate استفاده می‌کند؛ رمز عبور AD در متغیر یا پایگاه داده ذخیره نمی‌شود.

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
System / OS، BIOS، مادربرد، شاسی، CPU، ماژول‌های RAM و اطلاعات اسلات/حداکثر ظرفیت SMBIOS، دیسک‌های فیزیکی و پارتیشن‌ها با enrichment اختیاری Storage Management و SMART، آداپتورهای شبکه، GPU، مانیتورهای EDID از WMI، TPM، درایوهای نوری، USB، چاپگرها و باتری. داده‌های SMART و TPM به provider، درایور و سطح دسترسی وابسته‌اند؛ نبود داده به معنی سلامت قطعه نیست. الگوریتم تفسیر SMART و نگاشت نوع/فرم RAM از Marco (MIT) اقتباس شده است؛ اما پوشش WMI وابسته به مدل دیسک، درایور و سطح دسترسی است. نبود داده از WMI به معنی سلامت قطعه نیست.
`. در این حالت هیچ رمز عبوری در اسکریپت یا Task Scheduler ذخیره نمی‌شود. این حالت جایگزین Windows Service نیست؛ از Task Scheduler با هویت gMSA استفاده می‌کند. برای حذف وظایف:

```powershell
.\uninstall-task.ps1
```

اسکریپت حذف، صف محلی گزارش‌ها را پاک نمی‌کند.

## همگام‌سازی Active Directory

گزارش‌های AD نیز صف آفلاین مستقل دارند: `%LOCALAPPDATA%\\Ticket\\HardwareInventory\\directory-outbox`. دسته‌ها با ترتیب زمانی ذخیره می‌شوند؛ هنگام اجرای بعدی ابتدا صف قبلی ارسال می‌شود و تا زمانی که حتی یک دسته باقی مانده باشد، جست‌وجوی جدید AD آغاز نمی‌شود. اگر جست‌وجوی LDAP در میانهٔ کار قطع شود، دستهٔ نهایی complete ساخته نمی‌شود؛ بنابراین رکوردهای قبلی stale نمی‌شوند. این صف مانند صف سخت‌افزار حاوی اطلاعات سازمانی است و باید با ACL حساب اجراکننده محافظت شود.

ابتدا هنگام صدور توکن در صفحه ماژول، گزینه «مجاز به همگام‌سازی Active Directory» را برای عامل اختصاصی سرور دامنه فعال کنید. توکن معمولی کلاینت‌ها اجازه اجرای API دایرکتوری ندارد.

برای نصب وظیفه زمان‌بندی‌شده AD، پس از تنظیم متغیرهای زیر، نصب‌کننده را با گزینه `-IncludeDirectorySync` اجرا کنید: `.\install-task.ps1 -IncludeDirectorySync`. این وظیفه نیز فقط در نشست کاربر واردشده اجرا می‌شود.

هنگام صدور عامل AD در صفحه ماژول، علاوه بر فعال‌کردن مجوز AD، دامنه و Search Base DN مجاز را نیز ثبت کنید. سرور همین محدوده را در پایگاه داده کنترل می‌کند و عامل نمی‌تواند با ارسال گزارش، دامنه یا محدوده stale-marking را گسترش دهد. پس از اجرای مهاجرت 050، توکن عامل AD را با این محدوده صادر یا مجدداً صادر کنید.

این فرمان را روی یک رایانه عضو دامنه و با حسابی اجرا کنید که دسترسی Read به OUهای موردنظر دارد. احراز هویت از اعتبارنامه یکپارچه Windows/Negotiate استفاده می‌کند؛ رمز عبور AD در متغیر یا پایگاه داده ذخیره نمی‌شود.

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
System / OS، BIOS، مادربرد، شاسی، CPU، ماژول‌های RAM و اطلاعات اسلات/حداکثر ظرفیت SMBIOS، دیسک‌های فیزیکی و پارتیشن‌ها با enrichment اختیاری Storage Management و SMART، آداپتورهای شبکه، GPU، مانیتورهای EDID از WMI، TPM، درایوهای نوری، USB، چاپگرها و باتری. داده‌های SMART و TPM به provider، درایور و سطح دسترسی وابسته‌اند؛ نبود داده به معنی سلامت قطعه نیست. الگوریتم تفسیر SMART و نگاشت نوع/فرم RAM از Marco (MIT) اقتباس شده است؛ اما پوشش WMI وابسته به مدل دیسک، درایور و سطح دسترسی است. نبود داده از WMI به معنی سلامت قطعه نیست.
