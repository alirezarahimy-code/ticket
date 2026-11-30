# Windows Agent

ساخت با .NET SDK 10 روی Windows:
~~~powershell
.\publish-win-x64.ps1
~~~

نصب پس از ساخت و ایجاد Agent در صفحه «Inventory مستقل» سامانه (توکن در پنجره نصب به‌صورت مخفی پرسیده می‌شود):
~~~powershell
.\install.ps1 -AgentId "UUID" -Endpoint "https://ticket.example/api/hardware-inventory.php"
~~~

پس از استخراج بستهٔ Windows x64، فایل‌های `HardwareInventory.Agent.exe`، `install.ps1` و `uninstall.ps1` کنار هم هستند؛ PowerShell را با دسترسی Administrator باز کنید و `./install.ps1 -AgentId "UUID" -Endpoint "https://ticket.example/api/hardware-inventory.php"` را اجرا کنید. توکن به‌صورت مخفی درخواست می‌شود.\n\nAgent به‌صورت Windows Service اجرا می‌شود. توکن با DPAPI LocalMachine محافظت و برداشت‌های ارسال‌نشده در SQLite با WAL و synchronous=FULL نگهداری می‌شوند. WMI/CIM و رجیستری Uninstall منبع داده‌اند؛ Win32_Product استفاده نمی‌شود. برداشت شامل ComputerSystem، BIOS، OS، CPU، BaseBoard، RAM، دیسک، شبکه، GPU، مانیتور، چاپگر و نرم‌افزارهای ثبت‌شده است. در سیستم عضو Domain، Agent با اعتبارنامهٔ حساب سرویس از LDAP اطلاعات Computer Object، OU، گروه‌های کامپیوتر و آخرین تغییر را می‌خواند و در صورت وجود، GPOهای اعمال‌شده را از RSOP/WMI ثبت می‌کند. در قطع ارتباط با Domain، خطا باعث از دست‌رفتن برداشت سخت‌افزاری نمی‌شود و وضعیت AD به‌صورت unavailable ثبت خواهد شد.

سرویس باید با حسابی اجرا شود که اجازه خواندن WMI و رجیستری موردنیاز را دارد. برای استقرار سازمانی، نصب از طریق GPO/SCCM/Intune و حساب سرویس کم‌اختیار پیشنهاد می‌شود.


## حذف سرویس
برای حذف سرویس و فایل‌های اجرایی بدون حذف صف آفلاین و توکن محافظت‌شده:
~~~powershell
.\\uninstall.ps1
~~~
برای پاک‌سازی کامل داده‌های محلی نیز باید صریحاً از گزینهٔ `-PurgeData` استفاده شود.


در نسخه 1.63.13، جمع‌آوری اطلاعات تکمیلی شناسنامه نیز اضافه شده است: نوع رایانه و شاسی، شمار پروفایل‌های محلی، کارت صدا، محصولات آنتی‌ویروس و ویژگی‌های تکمیلی AD شامل آخرین ورود ثبت‌شده، آخرین مشاهده، زمان اسکن و توضیح شیء کامپیوتر. اطلاعاتی که به‌دلیل سطح دسترسی یا محدودیت سخت‌افزار قابل خواندن نباشند خالی می‌مانند.
