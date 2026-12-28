# بستهٔ نصبی Agent موجودی سخت‌افزار — ۱.۶۳.۱۳ (win-x64)

این بسته **خودکفا (self-contained)** است: .NET Runtime لازم ندارد و روی ویندوز
x64 بدون نصب پیش‌نیاز اجرا می‌شود.

## فایل‌ها

| فایل | حجم | SHA-256 |
|---|---:|---|
| `HardwareInventory.Agent-1.63.13-win-x64.zip` | __BYTES__ بایت | `__SHA256__` |
| `HardwareInventory.Agent.exe` پس از استخراج | __EXEBYTES__ بایت | — |

> workflow «Build and publish Hardware Inventory agent» روی runner ویندوزی `dotnet publish`
> را اجرا می‌کند و ZIP و `.sha256` را می‌سازد. اجرای دستی به‌طور پیش‌فرض فقط CI/artifact است؛
> ساخت Release immutable نیازمند فعال‌کردن صریح `publish_release` پس از بررسی artifactهاست
> (یا ارسال tag ساخت مشخص‌شده). بنابراین هشِ بالا با ZIP همان اجرا محاسبه می‌شود. ناشر محلی
> `tools/publish-agent-release.ps1 -Zip <path>` نیز پیش از انتشار، Release و Git tag موجود را رد می‌کند.

پیش از نصب، هش را بررسی کنید:

```powershell
Get-FileHash .\HardwareInventory.Agent-1.63.13-win-x64.zip -Algorithm SHA256
```

## آیا به Agent نیاز دارم؟

**Windows Agent روش پیشنهادی است** برای برداشت دوره‌ای با هویت دستگاه: توکن اختصاصی، HMAC و HTTPS معتبر.

Collector محلی فقط مسیر جایگزینِ Legacy در دامنهٔ مورد اعتماد است. Inbox آن به‌طور پیش‌فرض خاموش می‌ماند؛ فرمان یک‌خطی setup به HTTPS معتبر و capability مدیر با اعتبار ۱۵ دقیقه نیاز دارد. JSON Collector امضای دستگاه ندارد و hostname قابل جعل است. پیش از فعال‌سازی باید Share/NTFS را به گروه Security رایانه‌های مجاز محدود کنید؛ `Everyone`، `Users` و کل `Domain Computers` را مجاز نکنید.

برای نصب Agent: سامانه ← موجودی سخت‌افزار ← تنظیمات و امنیت ← ایجاد Agent و دریافت توکن یک‌باره؛ سپس ZIP را استخراج و `START-HERE.cmd` را با Run as Administrator اجرا کنید. نصب دستی به WinRM نیاز ندارد؛ استقرار راه‌دور دامنه به SMB/WinRM و مجوزهای مربوط نیازمند است.

## نصب Agent (خلاصه)

1. در سامانه: موجودی سخت‌افزار ← تنظیمات و امنیت ← بخش Agent ← «ایجاد Agent» و کپی توکن.
2. ZIP را روی رایانه باز کنید (مثلاً `C:\Temp\hwi-agent`).
3. در PowerShell با دسترسی Administrator:

```powershell
cd C:\Temp\hwi-agent
.\install.ps1 -AgentId "<شناسه>" -Endpoint "https://ticket.example.local" -TokenSecureString (Read-Host -AsSecureString "Token")
```

4. سرویس `TicketHardwareInventory` ساخته و اجرا می‌شود؛ اولین برداشت چند دقیقه بعد می‌رسد.

## نکته‌های امنیتی

- توکن Agent فقط یک‌بار نمایش داده می‌شود؛ گم شد، توکن را بچرخانید (Rotate).
- Agent هیچ رمز دامنه‌ای ذخیره نمی‌کند؛ برای کشف دامنه، Collector را جدا اجرا کنید.
- ZIP بدون امضای کد منتشر شده است؛ اگر سازمان شما Code Signing دارد، با
  `tools/hardware-inventory/Sign-Agent.ps1` امضا و سپس با
  `-ExpectedSignerThumbprint` نصب کنید.
