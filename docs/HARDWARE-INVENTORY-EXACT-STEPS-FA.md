# راهنمای دقیق برای ۲۰۰ رایانه در دامنه — دستور به دستور

> این سند هیچ حدسی ندارد. هر دستور گفته که **روی کدام رایانه** و **در کدام پوشه**
> اجرا شود، و بعدش **دقیقاً چه چیزی باید ببینید**.
>
> علامت‌ها:
> 🖥️ **SERVER** = رایانه‌ای که سامانه (XAMPP) روی آن است
> 💻 **CLIENT** = هر رایانهٔ دیگر (۲۰۰ عدد)
> ▶️ = دستوری که باید بزنید
> ✅ = چیزی که باید ببینید

---

## پیش‌نیاز: فقط یک چیز

روی **SERVER**، پوشهٔ سامانه را پیدا کنید. در PowerShell (Run as administrator):

```
▶️ Test-Path 'C:\xampp\htdocs\ticket\VERSION'
```
✅ `True`

اگر `False` بود، این‌ها را به ترتیب امتحان کنید تا یکی `True` بدهد:

```
▶️ Test-Path 'D:\xampp\htdocs\ticket\VERSION'
▶️ Test-Path 'C:\laragon\www\ticket\VERSION'
▶️ Test-Path 'C:\wamp64\www\ticket\VERSION'
```

> از اینجا به بعد هر جا `$ROOT` نوشته‌ام، یعنی همان مسیری که `True` داد.
> **مهم:** هر پنجرهٔ PowerShell تازه، حافظه‌اش خالی است. پس در هر جایی که یک
> پنجرهٔ تازه باز می‌کنید، **اول همان خط زیر را بزنید** تا `$ROOT` تعریف شود.
> (در همهٔ دستورهای این سند، هر جا لازم بوده این خط هم آمده است.)

```
▶️ $ROOT = 'C:\xampp\htdocs\ticket'
```

---

# بخش الف — روی SERVER

## گام ۱: نصب بستهٔ به‌روزرسانی

**روی SERVER**

فایل بسته و فایل `.sha256` کنارش را در پوشهٔ Downloads بگذارید. بعد:

```
▶️ $zip = "$env:USERPROFILE\Downloads\ticket-update-1.63.13-hardware-inventory-cumulative-20261204-r6.zip"
▶️ (Get-FileHash $zip -Algorithm SHA256).Hash.ToLower()
▶️ (Get-Content "$zip.sha256") -split '\s+' | Select-Object -First 1
▶️ (Get-Item $zip).Length
```

> فقط r6 را از artifact انتشار/CI دریافت کنید. r5 بستهٔ قدیمی است و شامل سخت‌سازی
> ACL و فایل اجرایی Agent نیست؛ اگر r6 و فایل `.sha256` آن هنوز منتشر نشده‌اند، نصب را متوقف کنید.

✅ خط اول و خط دوم باید **دقیقاً یکی** باشند (هر دو ۶۴ کاراکتر هگز).
خط سوم فقط حجم است؛ همین که فایلی با این حجم ساخته شد کافی است.
اگر دو هش یکی نبود، دانلود ناقص است: دوباره دانلود کنید و نصب نکنید.

سپس بسته را از همان مسیری که همیشه نصب می‌کنید نصب کنید.

✅ بعد از نصب، در سامانه باید `VERSION` برابر `1.63.13` باشد. در PowerShell:

```
▶️ $ROOT = 'C:\xampp\htdocs\ticket'
▶️ Get-Content "$ROOT\VERSION"
```
✅ `1.63.13`

---

## گام ۲: بررسی اینکه ابزارها سر جایش هست و سالم‌اند

**روی SERVER** — پنجرهٔ PowerShell با دسترسی Administrator. این بلوک را یک‌جا بزنید
(خط اول `$ROOT` را دوباره تعریف می‌کند، پس در پنجرهٔ تازه هم کار می‌کند):

```
▶️ $ROOT = 'C:\xampp\htdocs\ticket'
▶️ Test-Path "$ROOT\tools\hardware-inventory\Deploy-ToDomain.ps1"
▶️ Test-Path "$ROOT\tools\hardware-inventory\Test-PowerShellFiles.ps1"
```
✅ هر دو باید `True` باشند.

اگر یکی `False` بود: بستهٔ گام ۱ نصب نشده. **به گام ۱ برگردید، ادامه ندهید.**

بعد سلامت همهٔ فایل‌های PowerShell ماژول را بررسی کنید. این ابزار خودش مسیر
سامانه را از محل فایل پیدا می‌کند، پس `-Root` لازم نیست:

```
▶️ $ROOT = 'C:\xampp\htdocs\ticket'
▶️ cd "$ROOT"
▶️ .\tools\hardware-inventory\Test-PowerShellFiles.ps1
```
✅ دو خط آخر باید این باشد (خروجی سبز):

```
همه درست است: 23 فایل بررسی شد
0 problems
```

> اگر تعداد فایل کمی فرق داشت اشکالی ندارد؛ مهم خط `0 problems` است.
> اگر `-Root ""` را هم بدهید، اسکریپت حالا خطا نمی‌دهد و مسیر خودش را برمی‌دارد.
> اگر در صفحه `Root:` دیدید، یعنی PowerShell منتظر مقدار پارامتر است؛ `Ctrl+C`
> بزنید و همان فرمان بالا را بدون `-Root` اجرا کنید.

---

## گام ۳: بررسی ماژول‌های ActiveDirectory و GroupPolicy

`ActiveDirectory` برای خواندن فهرست رایانه‌ها لازم است و `GroupPolicy` برای ساخت
خودکار GPO در گام ۵. هر دو باید باشند.

**روی SERVER**

```
▶️ Get-Module -ListAvailable -Name ActiveDirectory | Select-Object Name, Version
▶️ Get-Module -ListAvailable -Name GroupPolicy | Select-Object Name, Version
```

✅ باید یک خط با `ActiveDirectory` ببینید. اگر `GroupPolicy` هم یک خط داشت، عالی —
گام ۵ خودش GPO را می‌سازد.

اگر خط `ActiveDirectory` **هیچ خطی** نداشت:

- اگر SERVER یک Windows Server است:
```
▶️ Install-WindowsFeature RSAT-AD-PowerShell
```
- اگر SERVER ویندوز ۱۰ یا ۱۱ است:
```
▶️ Add-WindowsCapability -Online -Name Rsat.ActiveDirectory.DS-LDS.Tools~~~~0.0.1.0
```

اگر خط `GroupPolicy` **هیچ خطی** نداشت (همین باعث خطای `Get-GPO is not recognized`
در گام ۵ شد):

- اگر SERVER یک Windows Server است:
```
▶️ Install-WindowsFeature GPMC
```
- اگر SERVER ویندوز ۱۰ یا ۱۱ است:
```
▶️ Add-WindowsCapability -Online -Name Rsat.GroupPolicy.Management.Tools~~~~0.0.1.0
```

بعد دستورهای اول گام را دوباره بزنید تا هر دو خط را ببینید. **تا خط `ActiveDirectory`
را نبینید، گام ۵ کار نمی‌کند؛ تا خط `GroupPolicy` را نبینید، گام ۵ GPO را نمی‌سازد
(اما بقیهٔ کارها را می‌کند).**

---

## گام ۳-الف: محدود کردن رایانه‌های مجاز برای Collector قدیمی

Collector Inbox به‌طور پیش‌فرض خاموش است و JSON آن امضای دستگاه ندارد. برای
استفاده از آن، یک گروه Global Security بسازید و فقط حساب رایانه‌های مجاز را
عضو کنید؛ هرگز `Everyone`، `Users` یا کل `Domain Computers` را مجاز نکنید.
نمونهٔ زیر را با OU واقعی عوض کنید:

```powershell
▶️ New-ADGroup -Name 'HWI-Collectors' -SamAccountName 'HWI-Collectors' -GroupScope Global -GroupCategory Security -Path (Get-ADDomain).UsersContainer
▶️ $pcs = Get-ADComputer -SearchBase 'OU=Workstations,DC=corp,DC=local' -Filter 'Enabled -eq $true'
▶️ Add-ADGroupMember -Identity 'HWI-Collectors' -Members $pcs
```

✅ با `Get-ADGroupMember HWI-Collectors -Recursive` باید فقط حساب‌های رایانه‌ای
(نام‌های ختم‌شونده به `$`) ببینید. پس از افزودن، رایانه‌های هدف را راه‌اندازی
مجدد کنید تا حساب ماشین عضویت جدید را برای SMB دریافت کند.

## گام ۴: آزمایش خشک — هیچ تغییری نمی‌دهد

**روی SERVER**

```
▶️ $ROOT = 'C:\xampp\htdocs\ticket'
▶️ cd "$ROOT\tools\hardware-inventory"
▶️ .\Deploy-ToDomain.ps1 -DomainNetbios "CORP" -CollectorGroup "CORP\HWI-Collectors" -InboxServiceAccount "SYSTEM" -WhatIf
```

> `CORP` را با **نام کوتاه دامنهٔ خودتان** عوض کنید. برای پیدا کردنش:
> ```
> ▶️ $env:USERDNSDOMAIN
> ```
> اگر `ticket.local` داد، نام کوتاه معمولاً `TICKET` است.
> برای اطمینان کامل:
> ```
> ▶️ (Get-ADDomain).NetBIOSName
> ```

✅ باید این‌ها را ببینید:

```
[HWI] دامنه: corp.local
[HWI] سامانه: C:\xampp\htdocs\ticket  (نسخه 1.63.13)
=== آماده سازی پوشه ها ===
[HWI] [WhatIf] ساخت C:\hwi-tools
[HWI] [WhatIf] ساخت C:\hwi-inbox
...
[HWI] [WhatIf] GPO ساخته نمی شود.
=== پایان ===
```

**هیچ خط `FAIL` یا `متوقف شد` نباید باشد.**

اگر `متوقف شد` دیدید، متنش را بخوانید — دقیقاً می‌گوید چه چیزی کم است.

---

## گام ۵: اجرای واقعی

**روی SERVER** — فقط اگر گام ۴ بی‌مشکل بود:

```
▶️ $ROOT = 'C:\xampp\htdocs\ticket'
▶️ cd "$ROOT\tools\hardware-inventory"
▶️ .\Deploy-ToDomain.ps1 -DomainNetbios "CORP" -CollectorGroup "CORP\HWI-Collectors" -InboxServiceAccount "SYSTEM"
```

✅ باید ببینید:

```
[HWI] ساخته شد: C:\hwi-tools
[HWI] ساخته شد: C:\hwi-inbox
[HWI] Collector و نصب کننده در پوشه ابزار کپی شدند.
[HWI] مجوزها تنظیم شدند: Inbox فقط برای گروه مجاز، بدون خواندن/فهرست/حذف.
[HWI] اشتراک ساخته شد: \\NER-PC-IT\hwi-tools$
[HWI] اشتراک ساخته شد: \\NER-PC-IT\hwi-inbox$
=== ساخت GPO ===
[HWI] GPO ساخته شد: Ticket Hardware Inventory Collector
```

> اگر در گام ۳ ماژول `GroupPolicy` را نداشتید، در این گام به‌جای خط `GPO ساخته شد`
> این پیام زرد را می‌بینید: «ماژول GroupPolicy روی این رایانه نصب نیست؛ GPO را یک‌بار
> دستی می‌سازیم.» — دو پوشه و دو اشتراک و کپی ابزار همه انجام شده‌اند. در این حالت
> به گام ۳ برگردید، فرمان نصب GPMC را بزنید و بعد همین گام ۵ را دوباره اجرا کنید؛
> این بار GPO خودش ساخته می‌شود. (یا در گام ۸ خودتان GPO را در `gpmc.msc` بسازید.)

---

## گام ۶: بررسی دو پوشهٔ مشترک

**روی SERVER**

```
▶️ Get-SmbShare -Name 'hwi-tools$','hwi-inbox$' | Format-Table Name, Path
```
✅ دو خط: `hwi-tools$` → `C:\hwi-tools` و `hwi-inbox$` → `C:\hwi-inbox`

```
▶️ Test-Path 'C:\hwi-tools\Collect-HardwareInventory.ps1'
▶️ Test-Path 'C:\hwi-tools\Install-HardwareInventory.ps1'
```
✅ هر دو `True`

```
▶️ Get-ChildItem 'C:\hwi-tools' | Select-Object Name, Length
```
✅ دو فایل: `Collect-HardwareInventory.ps1` (حدود ۳۱ KB) و `Install-HardwareInventory.ps1` (حدود ۵ KB)

---

## گام ۷: گفتن مسیر ورودی به سامانه

سامانه باید بداند شناسنامه‌ها را کجا بخواند.

**روی SERVER** — فایل `$ROOT\config.php` را باز کنید (با Notepad یا VS Code) و
داخل آرایهٔ اصلی `return [` این خط را اضافه کنید:

```php
'hardware_inventory' => ['inbox_dir' => '\\\\NER-PC-IT\\hwi-inbox$'],
```

> به‌جای `NER-PC-IT` نام واقعی سرور را بگذارید (همان که `$env:COMPUTERNAME` می‌دهد).
> در PHP هر `\` باید دوبار نوشته شود، پس چهار بک‌اسلش ابتدای مسیر می‌شود.

برای اطمینان از نام:

```
▶️ $env:COMPUTERNAME
```

سپس Apache را ری‌استارت کنید (XAMPP Control Panel ← Apache ← Stop ← Start).

✅ بررسی:

```
▶️ $ROOT = 'C:\xampp\htdocs\ticket'
▶️ cd "$ROOT"
▶️ C:\xampp\php\php.exe -r "require 'bootstrap.php'; echo hwi_inbox_dir(), PHP_EOL;"
```
✅ باید `\\NER-PC-IT\hwi-inbox$` چاپ شود — نه یک مسیر `C:\...`

---

## گام ۸: اضافه کردن اسکریپت به GPO

**روی SERVER** — این تنها مرحله‌ای است که اسکریپت نمی‌تواند خودکار انجام دهد.

```
▶️ gpmc.msc
```

> اگر در گام ۵ پیام «ماژول GroupPolicy نصب نیست» دیدید و GPO ساخته نشده، اول در همان
> `gpmc.msc` روی **Group Policy Objects** راست‌کلیک کنید ← **New** ← نام:
> `Ticket Hardware Inventory Collector` ← `OK`. بعد ادامهٔ کلیک‌ها:

سپس دقیقاً این ۷ کلیک:

1. در درخت سمت چپ: `Forest: corp.local` ← `Domains` ← `corp.local` ← **Group Policy Objects**
2. در لیست وسط، روی **Ticket Hardware Inventory Collector** کلیک کنید
3. راست‌کلیک ← **Edit**
4. پنجرهٔ جدید باز می‌شود. در درخت سمت چپ بروید به:
   `Computer Configuration` ← `Policies` ← `Windows Settings` ←
   `Scripts (Startup/Shutdown)`
5. روی **Startup** دوبار کلیک کنید
6. در پنجرهٔ Startup Properties: دکمهٔ **Add…** را بزنید
7. پر کنید:

| فیلد | مقدار دقیق |
|---|---|
| **Script Name** | `powershell.exe` |
| **Script Parameters** | `-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "\\NER-PC-IT\hwi-tools$\Install-HardwareInventory.ps1" -ToolsShare "\\NER-PC-IT\hwi-tools$" -InboxPath "\\NER-PC-IT\hwi-inbox$" -DailyAt 12:30` |

> اگر نام سرور شما `NER-PC-IT` نیست، آن را با نام واقعی عوض کنید. **هر سه** جای مسیر.

`OK` ← `OK` ← پنجرهٔ Edit را ببندید

✅ در پنجرهٔ Startup باید یک خط با `powershell.exe` ببینید.

---

## گام ۹: لینک کردن GPO به OU رایانه‌ها

**روی SERVER** — در همان `gpmc.msc`

1. OU که رایانه‌ها داخلش هستند را پیدا کنید. برای دیدنش:
```
▶️ Get-ADComputer -Filter 'Enabled -eq $true' | Select-Object -First 1 -ExpandProperty DistinguishedName
```
✅ مثلاً `CN=PC-01,OU=Workstations,OU=Corp,DC=corp,DC=local`
→ یعنی OU مورد نظر `OU=Workstations,OU=Corp,DC=corp,DC=local` است

2. در `gpmc.msc` روی آن OU راست‌کلیک کنید
3. **Link an Existing GPO…**
4. `Ticket Hardware Inventory Collector` را انتخاب کنید ← `OK`

✅ زیر آن OU، GPO با آیکون لینک دیده می‌شود.

---

## گام ۱۰: اجبار کردن اعمال، بدون انتظار برای ری‌استارت

**روی SERVER**

```
▶️ $pcs = (Get-ADComputer -Filter 'Enabled -eq $true' -SearchBase 'OU=Workstations,OU=Corp,DC=corp,DC=local').Name
▶️ $pcs.Count
```
✅ تعداد رایانه‌ها — باید نزدیک ۲۰۰ باشد

```
▶️ Invoke-Command -ComputerName $pcs -ScriptBlock { gpupdate /force } -ThrottleLimit 30 -ErrorAction SilentlyContinue
```

✅ برای هر رایانه یک خط `Updating policy...` می‌آید. خطاها را نادیده بگیرید
(رایانه‌های خاموش).

---

# بخش ب — بررسی نتیجه

## گام ۱۱: شمارش فایل‌های رسیده

**روی SERVER** — ۱۵ دقیقه بعد از گام ۱۰:

```
▶️ (Get-ChildItem 'C:\hwi-inbox' -Filter *.json).Count
```
✅ عددی که به‌تدریج به ۲۰۰ نزدیک می‌شود

اگر صفر ماند، به گام ۱۳ بروید.

---

## گام ۱۲: پردازش در سامانه

**در مرورگر روی SERVER**

```
▶️ Start-Process "http://localhost/ticket/hardware-inventory.php?view=computers"
```

در صفحه: دکمهٔ **«دریافت و پردازش شناسنامه‌ها»** را بزنید.

✅ پیام سبز مثل: «12 شناسنامهٔ انتخاب‌شده پردازش شد» (عدد جلوتر تعداد واقعی است)

سپس ستون‌های بالا: **کلی** باید نزدیک ۲۰۰ باشد.

---

## گام ۱۳: اگر رایانه‌ای وصل نشد

**روی SERVER** — فهرست رایانه‌های گم‌شده:

```
▶️ $sent = (Get-ChildItem 'C:\hwi-inbox' -Filter *.json).BaseName
▶️ $all  = (Get-ADComputer -Filter 'Enabled -eq $true' -SearchBase 'OU=Workstations,OU=Corp,DC=corp,DC=local').Name
▶️ $all | Where-Object { $sent -notcontains $_ }
```

سپس روی **یکی** از آن‌ها دستی بررسی کنید:

```
▶️ Invoke-Command -ComputerName 'PC-07' -ScriptBlock {
     Test-Path 'C:\ProgramData\TicketHardwareInventory\Collect-HardwareInventory.ps1'
     Get-Content 'C:\ProgramData\TicketHardwareInventory\install.log' -ErrorAction SilentlyContinue
   }
```

✅ اگر `True` داد و لاگ داشت: نصب شده، مشکل در نوشتن است ← گام ۱۴
✅ اگر `False` داد: GPO اعمال نشده ← گام ۱۵

---

## گام ۱۴: اگر نصب شده ولی فایل نمی‌فرستد

**روی SERVER** — مجوز پوشهٔ ورودی:

```
▶️ Get-SmbShareAccess -Name 'hwi-inbox$'
▶️ icacls C:\hwi-inbox
```
✅ Share باید `CORP\HWI-Collectors: Change` و مدیران را نشان دهد؛ NTFS برای گروه فقط
`X,WD` روی خود پوشه باشد. `Everyone`، `Users` یا `Domain Computers` نباید دسترسی
نوشتن داشته باشند. اگر ACL اشتباه است، ابزار استقرار را دوباره با `-CollectorGroup
"CORP\HWI-Collectors"` اجرا کنید؛ **به‌هیچ‌وجه Everyone را اضافه نکنید.**

---

## گام ۱۵: اگر GPO اعمال نشده

**روی CLIENT مورد نظر** — به‌عنوان Administrator:

```
▶️ gpresult /r /scope computer | Select-String "Ticket Hardware"
```
✅ باید نام GPO را ببینید

اگر ندیدید:

```
▶️ gpupdate /force
▶️ Restart-Computer
```

پس از بوت، دوباره:

```
▶️ Test-Path 'C:\ProgramData\TicketHardwareInventory\Collect-HardwareInventory.ps1'
```

---

# خلاصهٔ یک‌صفحه‌ای

| گام | کجا | دستور | چه باید ببینید |
|---:|---|---|---|
| ۱ | SERVER | مقایسهٔ هش فایل بسته با فایل `ticket-update-1.63.13-hardware-inventory-cumulative-20261204-r6.zip.sha256` و نصب بسته | `Get-Content "$ROOT\VERSION"` = `1.63.13` |
| ۲ | SERVER | `Test-Path "$ROOT\tools\hardware-inventory\Deploy-ToDomain.ps1"` و `Test-Path "$ROOT\tools\hardware-inventory\Test-PowerShellFiles.ps1"` و بعد `.\tools\hardware-inventory\Test-PowerShellFiles.ps1` | دو `True` و خط `0 problems` |
| ۳ | SERVER | `Get-Module -ListAvailable -Name ActiveDirectory \| Select-Object Name, Version` و `Get-Module -ListAvailable -Name GroupPolicy \| Select-Object Name, Version` | خط `ActiveDirectory`؛ برای ساخت GPO: خط `GroupPolicy`؛ اگر نبود `Add-WindowsCapability -Online -Name Rsat.GroupPolicy.Management.Tools~~~~0.0.1.0` |
| ۴ | SERVER | `.\Deploy-ToDomain.ps1 -DomainNetbios "CORP" -CollectorGroup "CORP\HWI-Collectors" -InboxServiceAccount "SYSTEM" -WhatIf` | بدون خط `متوقف شد` |
| ۵ | SERVER | `.\Deploy-ToDomain.ps1 -DomainNetbios "CORP"` | دو خط `اشتراک ساخته شد` |
| ۶ | SERVER | `Get-SmbShare -Name 'hwi-tools$','hwi-inbox$' \| Format-Table Name, Path` | دو خط: `hwi-tools$` و `hwi-inbox$` |
| ۷ | SERVER | ویرایش `config.php` + ری‌استارت Apache + `C:\xampp\php\php.exe -r "require 'bootstrap.php'; echo hwi_inbox_dir(), PHP_EOL;"` | `\\NER-PC-IT\hwi-inbox$` |
| ۸ | SERVER | `gpmc.msc` ← ۷ کلیک (جدول گام ۸)؛ اگر GPO نبود: راست‌کلیک Group Policy Objects ← New | خط `powershell.exe` در Startup |
| ۹ | SERVER | Link GPO به OU رایانه‌ها | آیکون لینک زیر OU |
| ۱۰ | SERVER | `$pcs = (Get-ADComputer -Filter 'Enabled -eq $true' -SearchBase 'OU=Workstations,OU=Corp,DC=corp,DC=local').Name` سپس `Invoke-Command -ComputerName $pcs -ScriptBlock { gpupdate /force } -ThrottleLimit 30 -ErrorAction SilentlyContinue` | خط `Updating policy...` برای هر رایانهٔ روشن |
| ۱۱ | SERVER | `(Get-ChildItem 'C:\hwi-inbox' -Filter *.json).Count` | عددی که به ۲۰۰ نزدیک می‌شود |
| ۱۲ | مرورگر | دکمهٔ «دریافت و پردازش شناسنامه‌ها» | پیام سبز «N شناسنامهٔ انتخاب‌شده پردازش شد» |
| ۱۳ | SERVER | `$all \| Where-Object { $sent -notcontains $_ }` (فهرست گام ۱۳) | نام رایانه‌های گم‌شده |
| ۱۴ | SERVER | `Get-SmbShareAccess -Name 'hwi-inbox$'` و `icacls C:\hwi-inbox` | فقط مدیران و `HWI-Collectors`; NTFS گروه `X,WD`; بدون Everyone/Users |
| ۱۵ | CLIENT | `gpresult /r /scope computer \| Select-String "Ticket Hardware"` | نام GPO |

**روی هیچ CLIENT دستوری اجرا نمی‌شود. صفر بار.**
