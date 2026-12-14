# ============================================================================
#  راه‌اندازی Collector محلی Legacy — فقط با مجوز HTTPS کوتاه‌عمر
#  Legacy collector bootstrap — authenticated, HTTPS-only, Inbox opt-in
#
#  این روش امضای دستگاه ندارد. Inbox باید از قبل با ACL محدود به گروه امنیتی
#  رایانه‌های مجاز تنظیم و مدیر آن را صریحاً فعال کرده باشد. برای ثبت احرازشده
#  از Windows Agent با توکن اختصاصی و HMAC استفاده کنید.
#
#  این اسکریپت فقط با فرمان کوتاه‌عمر صادرشده از صفحهٔ HTTPS اجرا می‌شود؛ مسیر
#  Inbox از endpoint می‌آید و هیچ پارامتر/مسیر دستیِ بدون capability پذیرفته نیست.
#  TLS certificate validation همیشه روشن می‌ماند.
# ============================================================================

param(
    [string]$ServerUrl = '',
    [int]$SetupStamp = 0,
    [string]$SetupKey = '',
    [string]$TaskName = 'TicketHardwareInventory-Collector',
    [int]$Hour = 12,
    [switch]$NoRunNow,
    [switch]$PrintJson
)

$ErrorActionPreference = 'Stop'

# Windows PowerShell 5.1 may default to TLS 1.0. Request TLS 1.2, but keep
# the platform's normal certificate-chain and hostname validation enabled.
try {
    [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12 -bor [Net.ServicePointManager]::SecurityProtocol
} catch { }

function Say([string]$t) { Write-Host "[HWI] $t" }
function Bad([string]$t) { Write-Host "[HWI] STOP: $t" -ForegroundColor Red; exit 1 }

# ---- ۰) فقط PowerShell ویندوز ---------------------------------------------
if ($PSVersionTable.PSEdition -ne 'Desktop' -and -not $IsWindows) {
    Bad 'این اسکریپت باید روی ویندوز و در PowerShell اجرا شود.'
}

# ---- ۱) اعتبارسنجی URL پایه و capability کوتاه‌عمر ------------------------
if (-not $ServerUrl -and $env:HWI_SERVER_URL) { $ServerUrl = $env:HWI_SERVER_URL }
if (-not $ServerUrl) {
    Bad 'فرمان آمادهٔ HTTPS از صفحهٔ تنظیمات را کپی کنید؛ مجوز کوتاه‌عمر لازم است.'
}
$serverUri = $null
if (-not [Uri]::TryCreate($ServerUrl, [UriKind]::Absolute, [ref]$serverUri)) {
    Bad 'نشانی سامانه معتبر نیست؛ نشانی پایهٔ HTTPS را از صفحه کپی کنید.'
}
if ($serverUri.Scheme -ne [Uri]::UriSchemeHttps) {
    Bad 'Collector Setup فقط HTTPS معتبر را می‌پذیرد؛ بررسی زنجیرهٔ گواهی را خاموش نکنید.'
}
if ($serverUri.IsLoopback) {
    Bad 'نشانی localhost برای رایانهٔ هدف اشتباه است؛ از نام DNS سرور با گواهی معتبر استفاده کنید.'
}
if (-not [string]::IsNullOrEmpty($serverUri.UserInfo) -or -not [string]::IsNullOrEmpty($serverUri.Query) -or -not [string]::IsNullOrEmpty($serverUri.Fragment)) {
    Bad 'نشانی پایه نباید نام کاربری، رمز، query یا fragment داشته باشد.'
}
if ($serverUri.AbsolutePath -match '(?i)/(?:api/)?hardware-inventory\.php/?$') {
    Bad 'نشانی پایه را وارد کنید؛ مسیر hardware-inventory.php را اضافه نکنید.'
}
$ServerUrl = $serverUri.GetLeftPart([UriPartial]::Path).TrimEnd('/')
if ($SetupStamp -le 0 -or $SetupKey -notmatch '^[0-9a-fA-F]{64}$') {
    Bad 'مجوز Setup وجود ندارد یا معتبر نیست؛ فرمان تازهٔ HTTPS را از صفحهٔ تنظیمات کپی کنید.'
}

# ---- ۲) دریافت تنظیمات فقط با capability معتبر ----------------------------
$probe = $null
$probeError = ''
$collectorUrl = ''
$probeUrl = "$ServerUrl/hardware-inventory.php?hwi_collector_setup=1&t=$SetupStamp&k=$SetupKey"
Say "بررسی سامانهٔ HTTPS: $ServerUrl"
try {
    $probeResponse = Invoke-WebRequest -Uri $probeUrl -Method Get -UseBasicParsing -TimeoutSec 25 -MaximumRedirection 0 -ErrorAction Stop
    if ([int]$probeResponse.StatusCode -ne 200) { Bad ("پاسخ Setup غیرمنتظره است: HTTP $([int]$probeResponse.StatusCode)") }
    $probe = [string]$probeResponse.Content | ConvertFrom-Json -ErrorAction Stop
} catch {
    $probeError = $_.Exception.Message
    if ($_.Exception.Response -and [int]$_.Exception.Response.StatusCode -eq 403) {
        Bad 'مجوز Setup منقضی/نامعتبر است یا مدیر Inbox را خاموش کرده؛ فرمان تازه بگیرید و سیاست Inbox را بررسی کنید.'
    }
    if ($probeError -match '(?i)SSL|trust|certificate|TLS|secure channel') {
        Bad "اعتبارسنجی گواهی HTTPS شکست خورد؛ گواهی معتبر و زنجیرهٔ CA را نصب کنید و نام DNS را بررسی کنید. هیچ بررسی‌ای نادیده گرفته نمی‌شود. $probeError"
    }
    Bad "دریافت تنظیمات سامانه ناموفق بود: $probeError"
}
if (-not $probe -or -not $probe.ok) { Bad 'پاسخ Setup سامانه معتبر نیست.' }
if (-not [bool]$probe.inbox_usable) { Bad 'Inbox شبکه‌ای معتبر نیست؛ مدیر باید مسیر UNC و ACL محدود را تنظیم کند.' }
$InboxPath = [string]$probe.inbox_path
if ([string]::IsNullOrWhiteSpace($InboxPath) -or $InboxPath -notmatch '^(?:\\\\|//)[^\\/]+[\\/][^\\/]+(?:[\\/]|$)') {
    Bad 'پاسخ سامانه مسیر UNC معتبر ندارد؛ مسیر محلی یا درایو برای رایانهٔ دیگر پذیرفته نیست.'
}
$collectorUrl = [string]$probe.collector_url
$collectorUri = $null
if (-not [Uri]::TryCreate($collectorUrl, [UriKind]::Absolute, [ref]$collectorUri)
    -or $collectorUri.Scheme -ne [Uri]::UriSchemeHttps
    -or $collectorUri.Host -ine $serverUri.Host
    -or $collectorUri.Port -ne $serverUri.Port) {
    Bad 'نشانی دانلود Collector باید HTTPS و از همان میزبان/درگاه سامانه باشد.'
}
if ([string]$probe.hint) { Say ([string]$probe.hint) }

Say "پوشهٔ ورودی: $InboxPath"

# ---- ۳) Collector را بگیر (از خود سامانه، تا نیازی به فایل دستی نباشد) ----
$dest = Join-Path $env:ProgramData 'TicketHardwareInventory'
New-Item -ItemType Directory -Path $dest -Force | Out-Null
$collector = Join-Path $dest 'Collect-HardwareInventory.ps1'

Say 'دریافت Collector از سامانهٔ HTTPS با مجوز کوتاه‌عمر…'
try {
    Invoke-WebRequest -Uri $collectorUrl -OutFile $collector -UseBasicParsing -TimeoutSec 60 -MaximumRedirection 0 -ErrorAction Stop
} catch {
    if ($_.Exception.Message -match '(?i)SSL|trust|certificate|TLS|secure channel') {
        Bad "اعتبارسنجی گواهی HTTPS شکست خورد؛ گواهی معتبر و زنجیرهٔ CA را نصب کنید. $($_.Exception.Message)"
    }
    Bad "دریافت Collector ممکن نشد: $($_.Exception.Message)"
}
if (-not (Test-Path -LiteralPath $collector)) { Bad 'فایل Collector روی این رایانه قرار نگرفت.' }

# ---- ۴) config.json بساز (تنها ورودی: مسیر پوشه) --------------------------
$configPath = Join-Path $dest 'config.json'
$configBody = [ordered]@{ InboxPath = $InboxPath; JitterSeconds = 90 } | ConvertTo-Json
[System.IO.File]::WriteAllText($configPath, $configBody, (New-Object System.Text.UTF8Encoding($false)))
Say 'config.json نوشته شد (مسیر پوشه + پخششدن تصادفی بار).'

if ($PrintJson) {
    $collector | ForEach-Object { Say "collector: $_" }
    Say "config:    $configPath"
    Say "task:      $TaskName"
    return
}

# ---- ۵) وظیفهٔ زمانبندی: روزانه + زمان ورود، با SYSTEM -------------------
$ps = "$env:SystemRoot\System32\WindowsPowerShell\v1.0\powershell.exe"
# NOT $args: that is a PowerShell automatic variable.
$psArgs = "-NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File `"$collector`""

$existing = Get-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue
if ($existing) { Unregister-ScheduledTask -TaskName $TaskName -Confirm:$false }
$action = New-ScheduledTaskAction -Execute $ps -Argument $psArgs
$trigDaily = New-ScheduledTaskTrigger -Daily -At ([datetime]::Today.AddHours($Hour))
$trigLogon = New-ScheduledTaskTrigger -AtLogOn
$principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
$settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -DontStopIfGoingOnBatteries -AllowStartIfOnBatteries -ExecutionTimeLimit (New-TimeSpan -Minutes 30)
Register-ScheduledTask -TaskName $TaskName -Action $action -Trigger @($trigDaily, $trigLogon) -Principal $principal -Settings $settings -Description 'Hardware Inventory collector (Ticket)' | Out-Null
Say "وظیفهٔ "$TaskName" ثبت شد (روزانه ساعت $Hour + زمان ورود، با SYSTEM)."

# ---- ۶) همین حالا یکبار اجرا کن -----------------------------------------
if (-not $NoRunNow) {
    Say 'اجرای نخست (همین حالا)…'
    & $ps -NoProfile -ExecutionPolicy Bypass -File $collector | Out-Null
    $outbox = Join-Path $dest 'outbox'
    $waiting = @(Get-ChildItem -LiteralPath $outbox -Filter '*.json' -ErrorAction SilentlyContinue).Count
    $log = Join-Path $dest 'collector.log'
    if ($waiting -eq 0 -and (Test-Path -LiteralPath $log)) {
        Say 'برداشت انجام شد و به پوشهٔ ورودی تحویل داده شد. ✅'
    } elseif ($waiting -gt 0) {
        Say "برداشت انجام شد ولی تحویل به پوشهٔ ورودی ممکن نشد؛ $waiting فایل در outbox منتظر است."
        Say "مسیر را بررسی کنید: $InboxPath"
        Say 'دسترسی: حساب SYSTEM باید روی این پوشه دسترسی Create (نوشتن فایل جدید) داشته باشد.'
    } else {
        Say "برداشت اجرا شد ولی نشانهای از تحویل نبود. لاگ: $log"
    }
}

Write-Host ''
Say 'تمام. حالا در سامانه: موجودی سختافزار <- "رایانهها و شناسنامه" <- دکمهٔ "دریافت و پردازش شناسنامهها".'
Say "برای حذف:  Unregister-ScheduledTask -TaskName '$TaskName' -Confirm:`$false"
