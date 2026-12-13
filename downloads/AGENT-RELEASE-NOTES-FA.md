# بستهٔ نصبی Agent موجودی سخت‌افزار — ۱.۶۳.۱۳ (win-x64)

این بسته **خودکفا (self-contained)** است: .NET Runtime لازم ندارد و روی ویندوز
x64 بدون نصب پیش‌نیاز اجرا می‌شود.

## فایل‌ها

| فایل | حجم | SHA-256 |
|---|---:|---|
| `HardwareInventory.Agent-1.63.13-win-x64.zip` | __BYTES__ بایت | `__SHA256__` |
| `HardwareInventory.Agent.exe` پس از استخراج | __EXEBYTES__ بایت | — |

> **این بسته خودکار ساخته و منتشر می‌شود.** workflow «Build and publish Hardware Inventory
> agent» روی runner ویندوزی `dotnet publish` را اجرا می‌کند، ZIP و `.sha256` می‌سازد و به همین
> Release می‌چسباند؛ بنابراین هشِ بالا همیشه با فایل واقعی یکی است. اگر فایل را از جای دیگری
> دارید، `tools/publish-agent-release.ps1 -Zip <path>` همان کار را از رایانهٔ خودتان می‌کند.

پیش از نصب، هش را بررسی کنید:

```powershell
Get-FileHash .\HardwareInventory.Agent-1.63.13-win-x64.zip -Algorithm SHA256
```

## آیا به Agent نیاز دارم؟

**نه، اگر فقط می‌خواهید شناسنامه‌ها را ببینید.** ساده‌ترین راه، جمع‌کنندهٔ محلی
(Collector) است: یک خط PowerShell روی هر رایانه، بدون توکن، بدون گواهی، بدون سرویس.

در سامانه ← موجودی سخت‌افزار ← «رایانه‌ها و شناسنامه» ← کارت **«ساده‌ترین راه: یک خط روی هر رایانه»**. همان خط را کپی کنید و در PowerShell (Run as Administrator) بزنید.

## Agent برای چه کسی است؟

وقتی می‌خواهید رایانه‌ها **خودشان و دوره‌ای** بفرستند و شبکه‌تان این‌ها را دارد:

- HTTPS با گواهی معتبر (Agent توکن را در بدنهٔ امضاشده می‌فرستد)
- یک حساب برای نصب سرویس روی هر رایانه
- توانایی ساخت Agent در سامانه و گرفتن توکن آن

اگر یکی از این‌ها نیست، از Collector استفاده کنید. هر دو یک JSON می‌سازند و
داده‌شان در سامانه یکسان دیده می‌شود.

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
