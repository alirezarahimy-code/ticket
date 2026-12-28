# نصب واقعی Agent روی یک رایانهٔ ویندوزی بدون دامنه (نسخهٔ ۱.۶۳.۱۳)

> این راهنما برای حالتی است که سامانه روی همان رایانه با XAMPP اجرا می‌شود،
> دامنه و شبکه وجود ندارد، و می‌خواهیم مسیر واقعی Agent (سرویس ویندوز + HMAC)
> کار کند — نه یک شناسنامهٔ دستی.
>
> قاعدهٔ ثابت: API فقط `https://` با گواهی مورد اعتماد ویندوز می‌پذیرد.
> `http://`، `localhost` و خاموش‌کردن اعتبارسنجی گواهی در هیچ مرحله‌ای مجاز نیست.
> پس اولین کار، ساختن یک نام و یک گواهی معتبر محلی است.

علامت‌ها: 🖥️ روی همین رایانه (سرور و Agent یکی هستند) — ▶️ دستور — ✅ چیزی که باید ببینید.

بسته‌های بازبینی r7 که این راهنما با آن‌ها کار می‌کند:

- `dist\HardwareInventory.Agent-1.63.13-win-x64.zip` — Agent و اسکریپت‌های نصب
- `dist\ticket-update-1.63.13-hardware-inventory-cumulative-20261215-r7.zip` — بستهٔ به‌روزرسانی سامانه

هر دو با `tools\hardware-inventory\Build-Release-Packages.ps1` از همین سورس ساخته می‌شوند.

---

## گام ۰ — نقطهٔ شروع و بررسی وضعیت

▶️

```powershell
cd C:\xampp\htdocs\ticket
C:\xampp\php\php.exe tools\hardware-inventory\Test-InventoryReadiness.php
```

✅ در حالت اولیه این دو خط را می‌بینید:

```
[FAIL] فایل اجرایی: غایب؛ با build-agent.ps1 بسازید و در publish/win-x64 بگذارید
[WARN] نشانی API: hwi_agent_endpoint تنظیم نشده است؛ ...
```

این ابزار چیزی نمی‌نویسد. تا پایان راهنما هر دو خط باید `OK` شوند.
(خط `فایل اجرایی` مربوط به دکمهٔ «نصب خودکار» است؛ برای نصب دستی این راهنما لازم نیست،
ولی در گام ۹ توضیح داده شده که چطور رفع شود.)

---

## گام ۱ — انتخاب نام میزبان

گواهی باید با نامی که در نشانی می‌نویسید یکی باشد. `localhost` و `127.0.0.1`
عمداً رد می‌شوند، پس یک نام محلی می‌سازیم: `ticket.local`.

▶️ افزودن نام به فایل hosts (پنجرهٔ PowerShell با **Run as administrator**):

```powershell
Add-Content -LiteralPath "$env:WINDIR\System32\drivers\etc\hosts" -Value "`r`n127.0.0.1`tticket.local"
```

✅ بررسی:

```powershell
Resolve-DnsName ticket.local -ErrorAction SilentlyContinue | Select-Object Name, IPAddress
```

اگر `Resolve-DnsName` نبود، این هم کافی است:

```powershell
Test-Connection ticket.local -Count 1 -Quiet
```

✅ `True`

> این نام فقط روی همین رایانه معنا دارد. برای رایانه‌های دیگر باید در DNS ثبت شود
> و گواهی ریشه هم روی آن‌ها نصب شود (گام ۹).

---

## گام ۲ — ساخت گواهی و مورد اعتماد کردن آن

▶️ یک بلوک، در همان پنجرهٔ Administrator:

```powershell
$certs = 'C:\certs'
New-Item -ItemType Directory -Force -Path $certs | Out-Null
$cert = New-SelfSignedCertificate `
  -Type Custom `
  -Subject 'CN=ticket.local' `
  -DnsName 'ticket.local','localhost' `
  -KeySpec Signature `
  -KeyExportPolicy Exportable `
  -KeyLength 2048 `
  -HashAlgorithm sha256 `
  -CertStoreLocation 'Cert:\LocalMachine\My' `
  -NotAfter (Get-Date).AddYears(5)
$cert.Thumbprint
```

✅ یک رشتهٔ ۴۰ کاراکتری چاپ می‌شود. آن را یادداشت کنید.

▶️ مورد اعتماد کردن گواهی (بدون این کار، Agent گواهی را رد می‌کند):

```powershell
Export-Certificate -Cert $cert -FilePath "$certs\ticket.local.cer" -Force | Out-Null
Import-Certificate -FilePath "$certs\ticket.local.cer" -CertStoreLocation 'Cert:\LocalMachine\Root' | Out-Null
```

✅ بررسی با نام، نه IP، و **بدون** هیچ استثنای گواهی (اگر گواهی مورد اعتماد نباشد،
`curl` با کد ۶۰ تمام می‌شود و عدد چاپ نمی‌شود):

```powershell
curl.exe -s -o "$env:TEMP\hwi.html" -w "%{http_code}" https://ticket.local/ticket/hardware-inventory.php
```

✅ `302` (یعنی گواهی پذیرفته شد و صفحه به ورود هدایت شد).
اگر خطای گواهی دیدید، Apache بالا نیامده یا نشانی با نام گواهی یکی نیست؛
`C:\xampp\apache\logs\error.log` را بخوانید.

---

## گام ۳ — گذاشتن گواهی روی Apache

Apache در XAMPP از `C:\xampp\apache\conf\extra\httpd-ssl.conf` استفاده می‌کند و
روی پورت ۴۴۳ گوش می‌دهد. فقط فایل گواهی و کلید را عوض می‌کنیم.

▶️ ساخت فایل‌های PEM از همان گواهی:

```powershell
$pass = 'HwiTemp-2026!'
$pfx  = 'C:\certs\ticket.local.pfx'
$sec  = ConvertTo-SecureString -String $pass -Force -AsPlainText
Export-PfxCertificate -Cert $cert -FilePath $pfx -Password $sec | Out-Null

& C:\xampp\apache\bin\openssl.exe pkcs12 -in $pfx -clcerts -nokeys -out C:\certs\ticket.local.crt -passin "pass:$pass"
& C:\xampp\apache\bin\openssl.exe pkcs12 -in $pfx -nocerts -nodes -out C:\certs\ticket.local.key -passin "pass:$pass"
Remove-Item $pfx -Force
```

✅ دو فایل `ticket.local.crt` و `ticket.local.key` در `C:\certs` ساخته می‌شوند.

▶️ پشتیبان‌گیری و جایگزینی:

```powershell
$stamp = Get-Date -Format 'yyyyMMddHHmmss'
Copy-Item 'C:\xampp\apache\conf\ssl.crt\server.crt' "C:\xampp\apache\conf\ssl.crt\server.crt.$stamp.bak" -Force
Copy-Item 'C:\xampp\apache\conf\ssl.key\server.key' "C:\xampp\apache\conf\ssl.key\server.key.$stamp.bak" -Force
Copy-Item 'C:\certs\ticket.local.crt' 'C:\xampp\apache\conf\ssl.crt\server.crt' -Force
Copy-Item 'C:\certs\ticket.local.key' 'C:\xampp\apache\conf\ssl.key\server.key' -Force
```

▶️ ری‌استارت Apache از XAMPP Control Panel (Stop ← Start).

---

## گام ۴ — ثبت نشانی API در سامانه

نشانی نهایی همیشه به `/api/hardware-inventory.php` ختم می‌شود.

▶️

```powershell
cd C:\xampp\htdocs\ticket
C:\xampp\php\php.exe tools\hardware-inventory\Prepare-Agent.php --endpoint=https://ticket.local/ticket/api/hardware-inventory.php
```

✅ خروجی JSON با `"ok":true` و همان `endpoint`. این مقدار در تنظیم `hwi_agent_endpoint` ذخیره می‌شود.

---

## گام ۵ — صدور هویت و توکن Agent

هر رایانه یک UUID و یک توکن اختصاصی دارد. توکن فقط یک بار چاپ می‌شود.

▶️

```powershell
cd C:\xampp\htdocs\ticket
C:\xampp\php\php.exe tools\hardware-inventory\Prepare-Agent.php --enroll=MINI-HP --endpoint=https://ticket.local/ticket/api/hardware-inventory.php
```

✅ چیزی شبیه این:

```json
{"ok":true,"endpoint":"https://ticket.local/ticket/api/hardware-inventory.php",
 "hostname":"MINI-HP","agent_id":1,"agent_uuid":"⋯⋯","token":"⋯⋯","reused":false}
```

`agent_uuid` و `token` را نگه دارید. اگر دوباره اجرا کنید، همان Agent استفاده می‌شود،
توکن قبلی تا ۷ روز معتبر می‌ماند و توکن جدید چاپ می‌شود.

---

## گام ۶ — نصب سرویس Agent

از **همین کد داخل سامانه** استفاده کنید، نه از ZIP قدیمی. خروجی تازهٔ ساخت Agent
در این پوشه است و با سورس فعلی یکی است:

```
C:\xampp\htdocs\ticket\modules\hardware-inventory\agent\HardwareInventory.Agent\bin\Release\net10.0-windows\win-x64
```

اگر SHA-256 فایل اجرایی ZIP با این پوشه یکی نبود، ZIP از سورس قدیمی‌تری ساخته شده
و باید کنار گذاشته شود (همان دلیلی که `START-HERE.ps1` آن هم خطای نگارش داشت).

▶️ پنجرهٔ PowerShell با **Run as administrator**:

```powershell
cd C:\xampp\htdocs\ticket\modules\hardware-inventory\agent
powershell -ExecutionPolicy Bypass -File .\install.ps1 `
  -AgentId "<agent_uuid از گام ۵>" `
  -Endpoint "https://ticket.local/ticket/api/hardware-inventory.php" `
  -PublishPath "C:\xampp\htdocs\ticket\modules\hardware-inventory\agent\HardwareInventory.Agent\bin\Release\net10.0-windows\win-x64"
```

سپس توکن را در پیام مخفی وارد کنید (`Agent token (input hidden)`).

✅ `Installed and running. ...`

چه چیزی نصب می‌شود:

| مسیر | محتوا |
|---|---|
| `C:\Program Files\TicketHardwareInventory` | فایل اجرایی و `appsettings.json` |
| `C:\ProgramData\TicketHardwareInventory` | صف آفلاین SQLite و توکن محافظت‌شده با DPAPI |
| سرویس `TicketHardwareInventory` | اجرای خودکار با شروع ویندوز |

اگر نوشت `A valid HTTPS endpoint is required` یعنی نشانی اشتباه است؛
اگر نوشت `Run this installer from an elevated PowerShell session` یعنی پنجره Administrator نیست.

---

## گام ۷ — تأیید واقعی: داده رسیده باشد

Agent در لحظهٔ شروع یک برداشت می‌کند و بعد هر ۲۴ ساعت (قابل تغییر در گام ۸).

▶️ وضعیت سرویس:

```powershell
Get-Service TicketHardwareInventory | Select-Object Status, StartType
```

✅ `Running` و `Automatic`

▶️ رسیدن داده، بدون هیچ تغییری در داده (فقط شمارش):

```powershell
cd C:\xampp\htdocs\ticket
C:\xampp\php\php.exe -r "require 'bootstrap.php'; $p=db(); echo 'snapshots=', $p->query('SELECT COUNT(*) FROM hardware_inventory_snapshots')->fetchColumn(), PHP_EOL; echo 'agents=', $p->query('SELECT COUNT(*) FROM hardware_inventory_agents')->fetchColumn(), PHP_EOL;"
```

✅ `snapshots=` عددی بزرگ‌تر از صفر. اگر صفر ماند، گام ۱۰ را ببینید.

▶️ در مرورگر: `https://ticket.local/ticket/hardware-inventory.php?view=computers`

✅ رایانهٔ `MINI-HP` در فهرست است و «آخرین دریافت» زمان نزدیک دارد.

---

## گام ۸ — دورهٔ برداشت

پیش‌فرض ۱۴۴۰ دقیقه (۲۴ ساعت) است؛ کمینه ۱۵ دقیقه.

▶️

```powershell
notepad "C:\Program Files\TicketHardwareInventory\appsettings.json"
Restart-Service TicketHardwareInventory
```

در بخش `Inventory` مقدار `IntervalMinutes` را عوض کنید. هر ارتقای Agent این فایل را
بازنویسی می‌کند، پس مقدار را بعد از هر ارتقا دوباره بگذارید.

---

## گام ۹ — کارهای تکمیلی (اختیاری)

- **دکمهٔ «نصب خودکار Agent»:** فقط وقتی فعال است که کل خروجی publish در
  `modules\hardware-inventory\agent\publish\win-x64` باشد (`HardwareInventory.Agent.exe`
  به‌همراه DLLها؛ فایل اجرایی تنها کافی نیست). پوشهٔ
  `...\bin\Release\net10.0-windows\win-x64` را کامل به آن مسیر کپی کنید.
- **رایانه‌های دیگر:** نام `ticket.local` باید در DNS باشد، گواهی باید با همان نام
  صادر شود و گواهی ریشه روی همهٔ رایانه‌ها نصب شود. برای محیط واقعی از CA داخلی
  استفاده کنید، نه گواهی self-signed.
- **گواهی تازه:** هر بار گواهی عوض شود، فایل‌های Apache و مخزن ریشه ویندوز هم باید
  عوض شوند.

---

## گام ۱۰ — عیب‌یابی

| نشانه | علت | کار |
|---|---|---|
| سرویس `Running` است ولی `snapshots=0` | نشانی یا توکن غلط، یا گواهی پذیرفته نشد | `appsettings.json` را ببینید؛ در Event Viewer ← Windows Logs ← Application دنبال `TicketHardwareInventory` بگردید |
| `API 400: {"error":"https_required"}` | درخواست از HTTP آمده | نشانی باید `https://` باشد و Apache روی ۴۴۳ سالم باشد |
| `API 401` | توکن باطل یا چرخیده | گام ۵ را دوباره اجرا کنید و توکن تازه را در نصب وارد کنید (نصب مجدد) |
| خطای گواهی در لاگ Agent | گواهی در `LocalMachine\Root` نیست یا نام یکی نیست | گام ۲ و ۳ |
| برداشت خالی یا خراب | مشکل جمع‌آوری، نه انتقال | `& "C:\Program Files\TicketHardwareInventory\HardwareInventory.Agent.exe" --print-payload` را اجرا کنید |

`--print-payload` سند JSON را چاپ می‌کند و به سرور، صف یا توکن دست نمی‌زند.

---

## نقشهٔ کل مسیر

| گام | چه چیزی درست می‌شود | چه چیزی تأیید می‌کند |  |
|---:|---|---| --- |
| ۱ | نام میزبان | `Test-Connection ticket.local` |  |
| ۲ | گواهی معتبر ویندوز | `Test-Path Cert:\LocalMachine\Root\...` |  |
| ۳ | Apache روی ۴۴۳ با همان گواهی | `302` بدون خطای گواهی |  |
| ۴ | `hwi_agent_endpoint` | خروجی `ok:true` |  |
| ۵ | هویت و توکن | `agent_uuid` و `token` |  |
| ۶ | سرویس ویندوز | `Get-Service` = Running |  |
| ۷ | داده در سامانه | `snapshots` > 0 و حضور در فهرست |  |
|  |  |  |  |
