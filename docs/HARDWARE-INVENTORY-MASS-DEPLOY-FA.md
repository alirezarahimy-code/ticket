# استقرار روی ۲۰۰ رایانه — بدون رفتن به تک‌تک آن‌ها

> این سند برای وقتی است که تعداد رایانه‌ها زیاد است و نمی‌توان روی هر کدام
> یک خط PowerShell چسباند. هدف: **یک بار کار روی سرور، صفر بار کار روی کلاینت‌ها.**

---

## کدام روش برای شما درست است؟

| وضعیت | روش | تعداد کار روی کلاینت |
|---|---|---|
| رایانه‌ها در **دامنه (Active Directory)** هستند | **GPO** ← بخش ۱ | **صفر** |
| در دامنه نیستند، ولی یک شبکهٔ مشترک دارند | **توزیع دستی از سرور** ← بخش ۲ | یک اجرا روی هر کدام، از راه دور |
| فقط ۲ تا ۵ رایانه | Collector یک‌خطی | یک خط روی هر کدام |
| فقط خود سرور | Agent یا Collector | یک بار |

برای ۲۰۰ رایانه در دامنه، **بخش ۱** پاسخ است. برای جمع‌آوری احرازشده، Agent ویندوز روش پیشنهادی است؛ این راهنما Collector قدیمیِ SMB را توضیح می‌دهد که Inbox آن به‌طور پیش‌فرض خاموش و JSON آن بدون امضای دستگاه است.

---

## بخش ۱ — استقرار با GPO (پیشنهادی)

### مرحلهٔ ۱: گروه مجاز و یک‌بار راه‌اندازی روی سرور

Collector قدیمی احراز هویت دستگاه ندارد. ابتدا در Active Directory یک گروه
Global Security بسازید و فقط رایانه‌های مجاز را عضو کنید؛ `Everyone`، `Users`
و کل `Domain Computers` را برای نوشتن به کار نبرید. نمونه (OU را با مسیر واقعی
جایگزین کنید):

```powershell
New-ADGroup -Name 'HWI-Collectors' -SamAccountName 'HWI-Collectors' `
  -GroupScope Global -GroupCategory Security -Path (Get-ADDomain).UsersContainer
$pcs = Get-ADComputer -SearchBase 'OU=Workstations,DC=corp,DC=local' -Filter 'Enabled -eq $true'
Add-ADGroupMember -Identity 'HWI-Collectors' -Members $pcs
```

پس از تغییر عضویت، رایانه‌های هدف را reboot کنید تا حساب ماشین عضویت تازه را
برای SMB دریافت کند. سپس روی سرور برنامه، Windows PowerShell را با
**Run as administrator** باز کنید:

```powershell
cd C:\xampp\htdocs\ticket\tools\hardware-inventory
.\Deploy-ToDomain.ps1 -DomainNetbios 'CORP' -CollectorGroup 'CORP\HWI-Collectors' -InboxServiceAccount 'SYSTEM' -WhatIf
```

`-WhatIf` فقط بررسی می‌کند. اگر Apache/PHP با حسابی غیر از `SYSTEM` اجرا می‌شود،
نام آن را برای `-InboxServiceAccount` بدهید. پس از بازبینی خروجی، بدون `-WhatIf` اجرا کنید:

```powershell
.\Deploy-ToDomain.ps1 -DomainNetbios 'CORP' -CollectorGroup 'CORP\HWI-Collectors' -InboxServiceAccount 'SYSTEM'
```

این اسکریپت دو پوشه و Share را می‌سازد؛ ACLها را از نو تنظیم می‌کند؛ سپس GPO را
می‌سازد. ابزار فقط برای گروه مجاز Read دارد. Inbox در Share فقط به مدیران و گروه
Collector Change می‌دهد و NTFS برای اعضا فقط حق عبور و ساخت فایل جدید دارد؛ آن‌ها
نمی‌توانند فهرست کنند، فایل دیگران را بخوانند/بازنویسی/حذف کنند. حساب Apache/PHP
برای پردازش فایل‌ها دسترسی Modify می‌گیرد.

**نشانهٔ موفقیت:** در پایان مجوزهای محدود و سپس «GPO ساخته شد» دیده می‌شود.

> اگر به‌جای «GPO ساخته شد» پیام «ماژول GroupPolicy روی این رایانه نصب نیست» آمد،
> یعنی ابزارهای مدیریت GPO روی سرور نصب نیستند. یک‌بار نصبشان کنید و همین دستور را
> دوباره بزنید:
> - Windows 10/11: `Add-WindowsCapability -Online -Name Rsat.GroupPolicy.Management.Tools~~~~0.0.1.0`
> - Windows Server: `Install-WindowsFeature GPMC`
>
> اگر گروه Collector تازه ایجاد شده، پس از افزودن رایانه‌ها GPO را لینک کنید و
> رایانه‌های هدف را reboot کنید تا عضویت AD برای حساب ماشین تازه شود.

### مرحلهٔ ۲: اضافه کردن اسکریپت Startup به GPO

اسکریپت نمی‌تواند این مرحله را خودکار انجام دهد (نیاز به Group Policy
Management Console دارد). یک بار به‌صورت دستی:

1. `gpmc.msc` را باز کنید (یا `Win+R` ← `gpmc.msc`)
2. GPO با نام **Ticket Hardware Inventory Collector** را پیدا کنید
3. راست‌کلیک ← **Edit**
4. بروید به: `Computer Configuration` ← `Policies` ← `Windows Settings` ←
   `Scripts (Startup/Shutdown)` ← **Startup**
5. دوبار کلیک روی **Startup** ← `Add…`
6. پر کنید:

| فیلد | مقدار |
|---|---|
| Script Name | `powershell.exe` |
| Script Parameters | `-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "\\SERVER\hwi-tools$\Install-HardwareInventory.ps1" -ToolsShare "\\SERVER\hwi-tools$" -InboxPath "\\SERVER\hwi-inbox$"` |

(به‌جای `SERVER` نام واقعی سرور خودتان را بگذارید.)

7. `OK` ← `OK`

### مرحلهٔ ۳: لینک کردن GPO به OU رایانه‌ها

در `gpmc.msc`، روی OU که رایانه‌ها داخلش هستند راست‌کلیک ← **Link an Existing GPO**
← همان GPO را انتخاب کنید.

**نشانهٔ موفقیت:** GPO در ستون `Linked` آن OU دیده می‌شود.

### مرحلهٔ ۴: ری‌استارت

هر رایانه در بوت بعدی، Collector را نصب می‌کند و یک وظیفهٔ روزانه می‌سازد.
**هیچ کاری روی هیچ کلاینتی لازم نیست.**

برای اینکه منتظر ری‌استارت نمانید، می‌توانید GPO را روی همه اعمال کنید:

```powershell
# روی خود سرور، بعد از لینک کردن GPO:
gpupdate /force /boot
```

یا از راه دور روی همه، یک‌جا:

```powershell
# فهرست رایانه‌ها را از AD بگیر و یک‌جا اجبار کن
$pcs = (Get-ADComputer -Filter 'Enabled -eq $true' -SearchBase 'OU=Computers,DC=corp,DC=local').Name
Invoke-Command -ComputerName $pcs -ScriptBlock { gpupdate /force } -ThrottleLimit 30
```

---

## بخش ۲ — توزیع دستی از سرور (بدون GPO)

اگر دامنه ندارید یا نمی‌خواهید GPO بسازید، می‌توانید از سرور روی همه push کنید:

```powershell
# فهرست رایانه‌ها را در یک فایل بگذارید (هر خط یک نام)
# سپس:
.\Deploy-ToDomain.ps1 -DomainNetbios "CORP" -SkipGpo -Computers (Get-Content .\pcs.txt)
```

یا همهٔ رایانه‌های AD:

```powershell
$pcs = (Get-ADComputer -Filter 'Enabled -eq $true' -SearchBase 'OU=Computers,DC=corp,DC=local').Name
.\Deploy-ToDomain.ps1 -DomainNetbios "CORP" -SkipGpo -Computers $pcs
```

> این روش به دسترسی WinRM روی رایانه‌ها نیاز دارد. اگر WinRM بسته است،
> روش GPO تنها راه بدون دست‌زدن است.

---

## بعد از توزیع — چه اتفاقی می‌افتد

```
هر رایانه (در بوت):
  └─ Collector را از \\SERVER\hwi-tools$ می‌گیرد
  └─ در C:\ProgramData\TicketHardwareInventory نصب می‌کند
  └─ دو وظیفه می‌سازد: ONSTART و DAILY 12:30
  └─ همان لحظه یک‌بار اجرا می‌کند

Collector (هر اجرا):
  └─ WMI/CIM و رجیستری را می‌خواند
  └─ یک JSON می‌سازد
  └─ در \\SERVER\hwi-inbox$ می‌گذارد (اگر شبکه نبود، در صف محلی می‌ماند)

شما (یک‌بار، در سامانه):
  └─ رایانه‌ها و شناسنامه ← «دریافت و پردازش شناسنامه‌ها»
```

---

## چطور بفهمم ۲۰۰ رایانه واقعاً وصل شدند؟

### ۱. کشوی ورودی را بشمارید

روی سرور:

```powershell
(Get-ChildItem C:\hwi-inbox -Filter *.json).Count
```

هر رایانه یک فایل می‌گذارد. بعد از چند ساعت باید عدد نزدیک ۲۰۰ باشد.

### ۲. در سامانه بشمارید

`رایانه‌ها و شناسنامه` ← بالای صفحه، «کلی / شناسنامه‌دار / بدون شناسنامه»
را نشان می‌دهد.

### ۳. اگر عدد کم بود

```powershell
# کدام رایانه‌ها فایل نفرستادند؟
$sent = (Get-ChildItem C:\hwi-inbox -Filter *.json).Name
$all  = (Get-ADComputer -Filter 'Enabled -eq $true' -SearchBase 'OU=Computers,DC=corp,DC=local').Name
$all | Where-Object { $sent -notcontains "$_.json" }
```

دلایل رایج:
- رایانه خاموش بوده (در بوت بعدی حل می‌شود)
- رایانه در OU دیگری است که GPO به آن لینک نشده
- مجوز `hwi-inbox$` غلط است ← مرحلهٔ ۱ را دوباره اجرا کنید

---

## عیب‌یابی

### «Collector not reachable at \\SERVER\hwi-tools$\...»

عضویت حساب رایانه در `HWI-Collectors`، reboot پس از تغییر عضویت و دسترسی Read گروه به Share ابزار را بررسی کنید. از `Domain Computers` یا `Everyone` استفاده نکنید.

### «Access is denied» هنگام نوشتن در inbox

عضویت رایانه در `HWI-Collectors` و reboot را بررسی کنید. Share باید Change را فقط به آن گروه بدهد؛ در NTFS فقط `X,WD` روی خود پوشه مجاز است. به گروه `(OI)(CI)W`، `Everyone` یا `Users` ندهید؛ در صورت نیاز ACL را با `Deploy-ToDomain.ps1` بازسازی کنید.

### فایل‌ها در inbox هستند ولی سامانه نمی‌بیندشان

یعنی `inbox_dir` در `config.php` با مسیر واقعی فرق دارد:

```php
'hardware_inventory' => ['inbox_dir' => '\\\\SERVER\\hwi-inbox$'],
```

بعد Apache را ری‌استارت کنید.

### هیچ رایانه‌ای نصب نشد

GPO لینک نشده. در `gpmc.msc` ستون Linked را چک کنید، و روی یک رایانهٔ آزمایشی:

```powershell
gpresult /r /scope computer | Select-String "Ticket Hardware"
```

اگر GPO را نمی‌بینید، لینک یا فیلترینگ WMI مانع است.

---

## دستور حذف از همه — در صورت نیاز

یک GPO جدا یا همان GPO را با این پارامترها تنظیم کنید:

```powershell
powershell.exe -ExecutionPolicy Bypass -File "\\SERVER\hwi-tools$\Install-HardwareInventory.ps1" -Uninstall
```

وظایف و فایل‌های محلی حذف می‌شوند. دادهٔ سامانه دست‌نخورده می‌ماند.
