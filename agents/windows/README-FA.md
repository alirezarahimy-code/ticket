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

کد خروجی صفر به معنی دریافت پاسخ موفق از API است. این نسخه فعلاً اجرای یک‌باره دارد؛ سرویس ویندوز، زمان‌بندی GPO، صف آفلاین/ارسال مجدد و مدیریت چرخش توکن در مراحل بعدی تکمیل می‌شوند.

## همگام‌سازی Active Directory
ابتدا هنگام صدور توکن در صفحه ماژول، گزینه «مجاز به همگام‌سازی Active Directory» را برای عامل اختصاصی سرور دامنه فعال کنید. توکن معمولی کلاینت‌ها اجازه اجرای API دایرکتوری ندارد.

این فرمان را روی یک رایانه عضو دامنه و با حسابی اجرا کنید که دسترسی Read به OUهای موردنظر دارد. احراز هویت از اعتبارنامه یکپارچه Windows/Negotiate استفاده می‌کند؛ رمز عبور AD در متغیر یا پایگاه داده ذخیره نمی‌شود.

```powershell
$env:TICKET_INVENTORY_DIRECTORY_URL = 'https://ticket.example.org/api/hardware-inventory-directory.php'
$env:TICKET_INVENTORY_TOKEN = '<64-hex-agent-token>'
$env:TICKET_AD_SERVER = 'dc01.example.local'
$env:TICKET_AD_DOMAIN = 'example.local'
$env:TICKET_AD_BASE_DN = 'OU=Computers,DC=example,DC=local'
$env:TICKET_AD_LDAPS = 'true'
$env:TICKET_AD_PORT = '636'
.\\bin\\Release\\net10.0-windows\\win-x64\\publish\\Ticket.HardwareInventory.Agent.exe --sync-ad
```

LDAPS به‌صورت پیش‌فرض فعال است و گواهی DC باید در زنجیره اعتماد Windows معتبر باشد. برای LDAP بدون TLS فقط در شبکه آزمایشگاهی ایزوله، `TICKET_AD_LDAPS=false` و پورت 389 را تنظیم کنید. جست‌وجو با LDAP paging انجام می‌شود. اگر جست‌وجو کامل نشود یا رکورد GUID نامعتبر داشته باشد، پیام نهایی complete ارسال نمی‌شود و رایانه‌های قبلی stale نمی‌شوند.

## پوشش فعلی
System / OS، BIOS، مادربرد، شاسی، CPU، ماژول‌های RAM و اطلاعات اسلات/حداکثر ظرفیت SMBIOS، دیسک‌های فیزیکی و پارتیشن‌ها با enrichment اختیاری Storage Management و SMART، آداپتورهای شبکه، GPU، مانیتورهای EDID از WMI، TPM، درایوهای نوری، USB، چاپگرها و باتری. داده‌های SMART و TPM به provider، درایور و سطح دسترسی وابسته‌اند؛ نبود داده به معنی سلامت قطعه نیست. الگوریتم تفسیر SMART و نگاشت نوع/فرم RAM از Marco (MIT) اقتباس شده است؛ اما پوشش WMI وابسته به مدل دیسک، درایور و سطح دسترسی است. نبود داده از WMI به معنی سلامت قطعه نیست.
