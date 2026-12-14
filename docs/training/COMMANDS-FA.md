# فهرست دستورهای کلیپ — عیناً به ترتیب

همهٔ دستورها همان‌هایی هستند که در کلیپ آموزشی گفته و نشان داده شده‌اند،
به همان ترتیب. هیچ دستوری خلاصه نشده است.

**سرور:** `srv-ticket`
**مسیر سامانه:** `C:\xampp\htdocs\ticket`

> هر دستور را عیناً در PowerShell (Run as administrator) بزنید.
> دستورهای داخل کادر، یک واحد هستند و باید با هم اجرا شوند.

---

## استخراج شناسنامه — از صفر تا آخر

سرور شما:  srv-ticket

مسیر سامانه روی سرور:

C:\xampp\htdocs\ticket

این کلیپ، تمام مسیر را قدم‌به‌قدم نشان می‌دهد:

۱. بررسی بستهٔ به‌روزرسانی ۱.۶۳.۱۳

۲. نصب بسته و دیدن نسخه

۳. بررسی ابزارها و ماژول اکتیو دایرکتوری

۴. آزمایش خشک، بعد اجرای واقعی

۵. ساخت اشتراک‌ها و افزودن اسکریپت به GPO

۶. اعمال روی حدود ۲۰۰ رایانه، پردازش، نتیجه

روی هیچ رایانهٔ کلاینتی دست نمی‌زنیم.

---

## گام ۱ — بررسی بستهٔ دانلودی

```powershell
$ROOT = 'C:\xampp\htdocs\ticket'
$zip  = "$env:USERPROFILE\Downloads\ticket-update-1.63.13-hardware-inventory-cumulative-20261205.zip"
```

```powershell
(Get-Item $zip).Length
Get-FileHash $zip -Algorithm SHA256 | Select-Object -ExpandProperty Hash
```

**انتظار:** طول باید این باشد:  1585630

**هش باید این باشد:**

ba3d58bf569e8bf2e71f3f6a5b97c3b6180ae3917f0cdbb0d5f1a5dcdb42a520

**هشدار:** اگر یکی از این دو فرق داشت، فایل ناقص است: دوباره دانلود کنید.

## گام ۲ — نصب بسته و دیدن نسخه

بسته را از همان مسیری که همیشه نصب می‌کنید، نصب کنید.

بعد در PowerShell (Run as administrator):

```powershell
cd C:\xampp\htdocs\ticket
Get-Content .\VERSION
```

**انتظار:** خروجی باید دقیقاً این باشد:  1.63.13

مرورگر را با Ctrl+F5 رفرش کنید.

فایل‌های قدیمی را ببینید و پاک کنید (اسم‌شان عیناً یکی است):

```powershell
Get-ChildItem "$env:USERPROFILE\Downloads\ticket-update-*.zip" | Select-Object Name, Length, LastWriteTime
Remove-Item "$env:USERPROFILE\Downloads\ticket-update-1.63.12*.zip" -Force
```

---

## گام ۳ — بررسی ابزارها و سلامت فایل‌ها

```powershell
Test-Path "$ROOT\tools\hardware-inventory\Deploy-ToDomain.ps1"
Test-Path "$ROOT\tools\hardware-inventory\Test-PowerShellFiles.ps1"
```

**انتظار:** هر دو باید True باشند. اگر False بود، بسته نصب نشده.

حالا سلامت همهٔ فایل‌های پاورشل را بررسی کنید:

```powershell
cd C:\xampp\htdocs\ticket
.\tools\hardware-inventory\Test-PowerShellFiles.ps1 -Root "$ROOT"
```

**انتظار:** باید ببینید:  0 problems

(تعداد فایل‌های بررسی‌شده هم بالای خروجی نوشته می‌شود)

## گام ۴ — ماژول ActiveDirectory

```powershell
Get-Module -ListAvailable -Name ActiveDirectory
```

**یک خط با ActiveDirectory. اگر خالی بود، روی سرور:**

```powershell
Install-WindowsFeature RSAT-AD-PowerShell
```

روی ویندوز ۱۰ یا ۱۱:

```powershell
Add-WindowsCapability -Online -Name Rsat.ActiveDirectory.DS-LDS.Tools~~~~0.0.1.0
```

نام دامنه (در دستورهای بعد لازم است):

```powershell
(Get-ADDomain).NetBIOSName
(Get-ADDomain).DNSRoot
```

---

## گام ۵ — آزمایش خشک (هیچ تغییری نمی‌دهد)

```powershell
cd C:\xampp\htdocs\ticket\tools\hardware-inventory
```

```powershell
.\Deploy-ToDomain.ps1 -DomainNetbios "CORP" -TicketRoot "C:\xampp\htdocs\ticket" -WhatIf
```

«CORP» را با همان NetBIOSName که خواندید عوض کنید.

**باید ببینید:**

دامنه:  <DNSRoot>

سامانه:  C:\xampp\htdocs\ticket  (نسخه 1.63.13)

ساخته می‌شود:  C:\hwi-tools

GPO ساخته نمی‌شود  (چون WhatIf است)

**هشدار:** هیچ خط «متوقف شد» نباید باشد.

---

## گام ۶ — اجرای واقعی

```powershell
cd C:\xampp\htdocs\ticket\tools\hardware-inventory
.\Deploy-ToDomain.ps1 -DomainNetbios "CORP" -TicketRoot "C:\xampp\htdocs\ticket"
```

**انتظار:** ساخته شد: C:\hwi-tools و C:\hwi-inbox

**انتظار:** کالکتور و نصب‌کننده کپی شدند

**انتظار:** مجوزها: ابزار خواندن، ورودی نوشتن

**اشتراک‌ها ساخته شدند:**

\\srv-ticket\hwi-tools$

\\srv-ticket\hwi-inbox$

GPO ساخته شد: Ticket Hardware Inventory Collector

## گام ۷ — بازبینی دو اشتراک و فایل‌ها

```powershell
Get-SmbShare -Name 'hwi-tools$','hwi-inbox$' | Format-Table Name, Path
Test-Path 'C:\hwi-tools\Collect-HardwareInventory.ps1'
Test-Path 'C:\hwi-tools\Install-HardwareInventory.ps1'
```

---

## گام ۸ — معرفی مسیر ورودی به سامانه

فایل C:\xampp\htdocs\ticket\config.php را باز کنید و داخل آرایهٔ اصلی اضافه کنید:

```powershell
'hardware_inventory' => ['inbox_dir' => '\\\\srv-ticket\\hwi-inbox$'],
```

دقت: در PHP هر بک‌اسلش دو بار نوشته می‌شود؛ پس ابتدای مسیر چهار بک‌اسلش است.

سپس Apache را ری‌استارت کنید (XAMPP Control Panel ← Apache ← Stop ← Start).

**بررسی:**

```powershell
cd C:\xampp\htdocs\ticket
C:\xampp\php\php.exe -r "require 'bootstrap.php'; echo hwi_inbox_dir(), PHP_EOL;"
```

**خروجی باید دقیقاً این باشد:**

\\srv-ticket\hwi-inbox$

---

## گام ۹ — افزودن اسکریپت Startup به GPO

۱. GPO «Ticket Hardware Inventory Collector» را انتخاب کنید

۲. راست‌کلیک ← Edit

۳. Computer Configuration ← Policies ← Windows Settings

← Scripts (Startup/Shutdown) ← Startup

۴. دوبار کلیک ← دکمهٔ Add…

۵. Script Name:   powershell.exe

۶. Script Parameters — یک خط، بدون Enter:

```powershell
-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "\\srv-ticket\hwi-tools$\Install-HardwareInventory.ps1" -ToolsShare "\\srv-ticket\hwi-tools$" -InboxPath "\\srv-ticket\hwi-inbox$"
```

۷. OK ← OK ← پنجرهٔ Edit را ببندید.

---

## گام ۱۰ — لینک کردن GPO به OU رایانه‌ها

اول OU رایانه‌ها را پیدا کنید:

```powershell
Get-ADOrganizationalUnit -Filter * | Select-Object Name, DistinguishedName
```

**مسیر OU را بردارید و GPO را لینک کنید:**

```powershell
New-GPLink -Name 'Ticket Hardware Inventory Collector' -Target 'OU=Workstations,OU=Corp,DC=corp,DC=local'
```

یا در همان gpmc.msc:

روی OU رایانه‌ها راست‌کلیک ← Link an Existing GPO…

سپس GPO را انتخاب کنید ← OK

**انتظار:** در ستون Linked GPO، نام GPO دیده می‌شود.

اگر قبلاً لینک شده: «این GPO از قبل لینک شده است» — مشکلی نیست.

---

## گام ۱۱ — اعمال فوری روی همهٔ رایانه‌ها

مسیر OU رایانه‌های خودتان را از گام ۱۰ اینجا بگذارید:

```powershell
$pcs = (Get-ADComputer -Filter 'Enabled -eq $true' -SearchBase 'OU=Workstations,OU=Corp,DC=corp,DC=local').Name
$pcs.Count
```

**انتظار:** باید نزدیک ۲۰۰ باشد.

```powershell
Invoke-Command -ComputerName $pcs -ScriptBlock { gpupdate /force } -ThrottleLimit 30 -ErrorAction SilentlyContinue
```

**انتظار:** برای هر رایانهٔ روشن یک خط Updating policy… می‌آید.

رایانه‌های خاموش خطا می‌دهند؛ با SilentlyContinue نادیده گرفته می‌شود.

بدون این گام، هر رایانه فقط در ری‌استارت بعدی اسکریپت را می‌گیرد.

## گام ۱۲ — شمارش شناسنامه‌های رسیده

۱۵ دقیقه صبر کنید، بعد:

```powershell
(Get-ChildItem 'C:\hwi-inbox' -Filter *.json).Count
```

**انتظار:** عددی که به‌تدریج به ۲۰۰ نزدیک می‌شود.

اگر صفر ماند، ببینید کدام رایانه‌ها نفرستاده‌اند:

```powershell
$sent = (Get-ChildItem 'C:\hwi-inbox' -Filter *.json).BaseName
$all  = (Get-ADComputer -Filter 'Enabled -eq $true' -SearchBase 'OU=Workstations,OU=Corp,DC=corp,DC=local').Name
$all | Where-Object { $sent -notcontains $_ }
```

---

## گام ۱۳ — پردازش در سامانه و دیدن نتیجه

```powershell
Start-Process 'http://localhost/ticket/hardware-inventory.php?view=computers'
```

۱. دکمهٔ «دریافت و پردازش شناسنامه‌ها» را بزنید.

۲. پیام سبز: «… شناسنامه پردازش شد»

۳. ستون «کلی» باید نزدیک ۲۰۰ باشد.

۴. روی هر رایانه کلیک کنید: شناسنامهٔ کامل، ۷۹ فیلد

**انتظار:** از CPU و RAM و دیسک تا نرم‌افزارهای نصب‌شده و اطلاعات دامنه.

اگر رایانه‌ای نیامده، روی یکی‌شان دستی چک کنید:

```powershell
Invoke-Command -ComputerName 'PC-07' -ScriptBlock { Get-Content 'C:\ProgramData\TicketHardwareInventory\install.log' -ErrorAction SilentlyContinue }
```

«PC-07» را با نام رایانه‌ای که نیامده عوض کنید.

و یادتان باشد: هیچ‌کدام از رایانه‌ها نیاز به دست‌زدن نداشت.

---
