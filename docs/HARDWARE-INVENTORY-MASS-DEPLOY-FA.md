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

برای ۲۰۰ رایانه در دامنه، **بخش ۱** پاسخ است.

---

## بخش ۱ — استقرار با GPO (پیشنهادی)

### مرحلهٔ ۱: یک‌بار روی سرور

روی خود سرور (همان رایانه‌ای که سامانه روی آن است)، Windows PowerShell را با
**Run as administrator** باز کنید و این را اجرا کنید:

```powershell
cd C:\xampp\htdocs\ticket\tools\hardware-inventory
.\Deploy-ToDomain.ps1 -DomainNetbios "CORP" -WhatIf
```

> `-WhatIf` یعنی «فقط نشانم بده چه کار می‌کنی، انجام نده». اول با این اجرا کنید
> و خروجی را بخوانید. `CORP` را با نام کوتاه دامنهٔ خودتان عوض کنید.

اگر خروجی درست بود، بدون `-WhatIf` اجرا کنید:

```powershell
.\Deploy-ToDomain.ps1 -DomainNetbios "CORP"
```

این اسکریپت سه کار می‌کند:

1. دو پوشه می‌سازد و به اشتراک می‌گذارد:
   - `\\SERVER\hwi-tools$` — فقط خواندنی، Collector داخلش
   - `\\SERVER\hwi-inbox$` — فقط نوشتنی، شناسنامه‌ها آنجا می‌آیند
2. مجوزها را درست تنظیم می‌کند (هر رایانه نمی‌تواند فایل رایانهٔ دیگر را بخواند)
3. یک GPO با نام «Ticket Hardware Inventory Collector» می‌سازد

**نشانهٔ موفقیت:** در پایان می‌نویسد «اشتراک ساخته شد» و «GPO ساخته شد».

> اگر به‌جای «GPO ساخته شد» پیام «ماژول GroupPolicy روی این رایانه نصب نیست» آمد،
> یعنی ابزارهای مدیریت GPO روی سرور نصب نیستند. یک‌بار نصبشان کنید و همین دستور را
> دوباره بزنید:
> - Windows 10/11: `Add-WindowsCapability -Online -Name Rsat.GroupPolicy.Management.Tools~~~~0.0.1.0`
> - Windows Server: `Install-WindowsFeature GPMC`
>
> دو پوشه و دو اشتراک در همان اجرای قبل ساخته شده‌اند؛ اجرای دوباره فقط GPO را می‌سازد.
> اگر نمی‌خواهید نصب کنید، در `gpmc.msc` روی Group Policy Objects راست‌کلیک ← New ←
> نام `Ticket Hardware Inventory Collector`، بعد مراحل بخش بعد را ادامه دهید.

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

مجوز خواندن برای `Domain Computers` نیست. روی سرور:

```powershell
icacls C:\hwi-tools /grant '*S-1-5-32-545:(OI)(CI)RX'
```

### «Access is denied» هنگام نوشتن در inbox

```powershell
icacls C:\hwi-inbox /grant '*S-1-5-32-545:(OI)(CI)W'
```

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
