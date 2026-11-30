# Windows Agent

ساخت با .NET SDK 10 روی Windows:
~~~powershell
.\publish-win-x64.ps1
~~~

نصب پس از ساخت و ایجاد Agent در سامانه:
~~~powershell
.\install.ps1 -AgentId "UUID" -Token "TOKEN" -Endpoint "https://ticket.example/api/hardware-inventory.php"
~~~

Agent به‌صورت Windows Service اجرا می‌شود. توکن با DPAPI LocalMachine محافظت و برداشت‌های ارسال‌نشده در SQLite با WAL و synchronous=FULL نگهداری می‌شوند. WMI/CIM و رجیستری Uninstall منبع داده‌اند؛ Win32_Product استفاده نمی‌شود. برداشت شامل ComputerSystem، BIOS، OS، CPU، BaseBoard، RAM، دیسک، شبکه، GPU، مانیتور، چاپگر و نرم‌افزارهای ثبت‌شده است. در سیستم عضو Domain، Agent با اعتبارنامهٔ حساب سرویس از LDAP اطلاعات Computer Object، OU، گروه‌های کامپیوتر و آخرین تغییر را می‌خواند و در صورت وجود، GPOهای اعمال‌شده را از RSOP/WMI ثبت می‌کند. در قطع ارتباط با Domain، خطا باعث از دست‌رفتن برداشت سخت‌افزاری نمی‌شود و وضعیت AD به‌صورت unavailable ثبت خواهد شد.

سرویس باید با حسابی اجرا شود که اجازه خواندن WMI و رجیستری موردنیاز را دارد. برای استقرار سازمانی، نصب از طریق GPO/SCCM/Intune و حساب سرویس کم‌اختیار پیشنهاد می‌شود.


## حذف سرویس
برای حذف سرویس و فایل‌های اجرایی بدون حذف صف آفلاین و توکن محافظت‌شده:
~~~powershell
.\\uninstall.ps1
~~~
برای پاک‌سازی کامل داده‌های محلی نیز باید صریحاً از گزینهٔ `-PurgeData` استفاده شود.
