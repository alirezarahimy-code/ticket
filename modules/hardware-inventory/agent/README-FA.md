# Windows Agent

ساخت با .NET SDK 10 روی Windows:
~~~powershell
.\publish-win-x64.ps1
~~~

نصب پس از ساخت و ایجاد Agent در سامانه:
~~~powershell
.\install.ps1 -AgentId "UUID" -Token "TOKEN" -Endpoint "https://ticket.example/api/hardware-inventory.php"
~~~

Agent به‌صورت Windows Service اجرا می‌شود. توکن با DPAPI LocalMachine محافظت و برداشت‌های ارسال‌نشده در SQLite با WAL و synchronous=FULL نگهداری می‌شوند. WMI/CIM و رجیستری Uninstall منبع داده‌اند؛ Win32_Product استفاده نمی‌شود. برداشت شامل ComputerSystem، BIOS، OS، CPU، BaseBoard، RAM، دیسک، شبکه، GPU، مانیتور و نرم‌افزارهای ثبت‌شده است.

سرویس باید با حسابی اجرا شود که اجازه خواندن WMI و رجیستری موردنیاز را دارد. برای استقرار سازمانی، نصب از طریق GPO/SCCM/Intune و حساب سرویس کم‌اختیار پیشنهاد می‌شود.
