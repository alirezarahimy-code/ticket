# عامل ویندوزی Hardware Inventory

این پروژه عامل اولیهٔ ویندوزی است که اطلاعات پایهٔ سخت‌افزار را با WMI می‌خواند و از طریق HTTPS به API ماژول ارسال می‌کند.

## پیش‌نیازها
- Windows 10/11 یا Windows Server با PowerShell/WMI فعال
- .NET 10 SDK برای Build؛ خروجی انتشار به‌صورت self-contained win-x64 است
- HTTPS معتبر و دسترسی خروجی از کلاینت به سرور
- توکن مستقل صادرشده از صفحه «موجودی سخت‌افزار»

## Build و انتشار
از پوشه `agents/windows`:

```powershell
dotnet restore
dotnet publish -c Release -r win-x64 --self-contained true
```

## اجرا
متغیرها را در محیط امن سیستم تنظیم کنید؛ توکن را داخل فایل متنی، اسکریپت عمومی یا مخزن کد قرار ندهید:

```powershell
$env:TICKET_INVENTORY_URL = 'https://ticket.example.org/api/hardware-inventory.php'
$env:TICKET_INVENTORY_TOKEN = '<64-hex-agent-token>'
.\bin\Release\net10.0-windows\win-x64\publish\Ticket.HardwareInventory.Agent.exe
```

کد خروجی صفر به معنی دریافت پاسخ موفق از API است. این نسخه فعلاً اجرای یک‌باره دارد؛ سرویس ویندوز، زمان‌بندی GPO، صف آفلاین/ارسال مجدد و مدیریت چرخش توکن در نسخه‌های بعدی تکمیل می‌شوند.

## پوشش فعلی
System / OS، CPU، ماژول‌های RAM، دیسک‌های فیزیکی، آداپتورهای شبکه، GPU، مانیتورهای قابل‌خواندن از WMI و درایوهای نوری. اطلاعات SMART پیشرفته، SMBIOS Type 16/17 خام، TPM و برخی جزئیات EDID در این نسخه پیاده‌سازی نشده‌اند. نبود داده از WMI به معنی سلامت قطعه نیست.
