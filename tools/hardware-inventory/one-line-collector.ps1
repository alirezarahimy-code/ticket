# ============================================================================
#  نصب Collector موجودی سختافزار -- یک خط، بدون پیکربندی
#  Install the Hardware Inventory collector -- one line, zero configuration
# ============================================================================
#
#  چرا این فایل؟
#  روش قبلی سه مدرک میخواست (AgentId، Endpoint با HTTPS، توکن) و یک سرویس
#  ویندوز نصب میکرد. برای "هر کسی که بتواند با آن کار کند" این تنها راه نیست:
#  Collector محلی هیچ رمزی لازم ندارد. تنها چیزی که لازم دارد نشانی یک پوشهٔ
#  مشترک روی سرور است -- و همین را میشود از خود سامانه پرسید.
#
#  این اسکریپت:
#    ۱) مسیر پوشهٔ ورودی را از خود سامانه میگیرد (بدون پرسیدن از کاربر)
#    ۲) Collector را در ProgramData کپی میکند
#    ۳) یک وظیفهٔ زمانبندیشده (SYSTEM، روزانه + زمان ورود) میسازد
#    ۴) یکبار همین حالا اجرا میکند تا فوراً در سامانه دیده شود
#    ۵) در پایان یک خط گزارش سرخ/سبز میدهد
#
#  استفاده -- روی خود رایانه، در PowerShell (Run as Administrator):
#
#     irm "https://RAW/SERVER/tools/hardware-inventory/one-line-collector.ps1" | iex
#
#  یا با پارامترها (اگر معرفی خودکار را نمیخواهید):
#
#     .\one-line-collector.ps1 -ServerUrl "http://ticket.local" -InboxPath "\\server\hwi-inbox$"
#
#  بعد از نصب: در سامانه <- موجودی سختافزار <- "رایانهها و شناسنامه" <- دکمهٔ
#  "دریافت و پردازش شناسنامهها". همین. هیچ سرویسی، هیچ توکنی، هیچ گواهیای.
#
param(
    [string]$ServerUrl = '',
    [string]$InboxPath = '',
    [int]$SetupStamp = 0,
    [string]$SetupKey = '',
    [string]$TaskName = 'TicketHardwareInventory-Collector',
    [int]$Hour = 12,
    [switch]$NoRunNow,
    [switch]$PrintJson
)

$ErrorActionPreference = 'Stop'

# Windows PowerShell 5.1 defaults to SSL3/TLS1.0 on many servers, and any modern
# IIS rejects that with "Could not create SSL/TLS secure channel". Ask for TLS 1.2.
try {
    [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12 -bor [Net.ServicePointManager]::SecurityProtocol
} catch { }
# A self-signed certificate on an internal server is normal (https://localhost/ticket).
# The collector sends no credentials, so accepting the certificate here is a
# deliberate, documented trade-off -- without it the one-liner cannot run at all.
$script:HwiSkipCertCheck = $false
function Enable-InternalCertificate {
    param([switch]$Quiet)
    $script:HwiSkipCertCheck = $true
    if (-not ('HwiTrustAll' -as [type])) {
        Add-Type -TypeDefinition @'
using System.Net;
using System.Security.Cryptography.X509Certificates;
public class HwiTrustAll : ICertificatePolicy {
    public bool CheckValidationResult(ServicePoint sp, X509Certificate cert, WebRequest req, int problem) { return true; }
}
'@
    }
    [Net.ServicePointManager]::CertificatePolicy = New-Object HwiTrustAll
    if (-not $Quiet) { Say 'برای سرور داخلی با گواهی self-signed، بررسی گواهی موقتاً نادیده گرفته شد.' }
}

function Say([string]$t) { Write-Host "[HWI] $t" }
function Bad([string]$t) { Write-Host "[HWI] STOP: $t" -ForegroundColor Red; exit 1 }

# ---- ۰) فقط PowerShell ویندوز ---------------------------------------------
if ($PSVersionTable.PSEdition -ne 'Desktop' -and -not $IsWindows) {
    Bad 'این اسکریپت باید روی ویندوز و در PowerShell اجرا شود.'
}

# ---- ۱) اگر ServerUrl داده نشده، سعی کن از جای نصب فعلی یا localhost ------
if (-not $ServerUrl) {
    if ($env:HWI_SERVER_URL) { $ServerUrl = $env:HWI_SERVER_URL }
}
if (-not $ServerUrl) {
    # اگر اسکریپت از داخل خود سامانه اجرا شود (پوشهٔ tools)، ریشه را از مسیر بگیر.
    $maybeRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
    if ($PSScriptRoot -and (Test-Path -LiteralPath (Join-Path $maybeRoot 'VERSION'))) {
        $port = 80
        $ServerUrl = "http://$($env:COMPUTERNAME)/ticket"
        Say "ریشهٔ سامانه در همین رایانه پیدا شد؛ سعی میکنم نشانی را خودم تشخیص دهم."
    }
}
# When run as:  irm "http://host/ticket/hardware-inventory.php?view=settings&download=oneliner&t=..&k=.." | iex
# neither ServerUrl nor the token arrive as parameters, but the full URL is still
# visible in our own command line. Recover all three from it.
if (-not $ServerUrl -or -not $SetupKey) {
    $rawCommand = ''
    try { $rawCommand = [string](Get-CimInstance Win32_Process -Filter "ProcessId=$PID").CommandLine } catch { }
    if (-not $rawCommand) { try { $rawCommand = [Environment]::CommandLine } catch { } }
    if ($rawCommand -match '(https?://[^"'']+?/hardware-inventory\.php)\?[^"'']*?[?&]t=(\d+)[^"'']*?[?&]k=([0-9a-f]{64})') {
        if (-not $ServerUrl) { $ServerUrl = $Matches[1] -replace '/hardware-inventory\.php$', '' }
        if (-not $SetupStamp) { $SetupStamp = [int]$Matches[2] }
        if (-not $SetupKey)   { $SetupKey = $Matches[3] }
        Say 'نشانی و مجوز نصب از همان خط فرمان خوانده شد.'
    } elseif ($rawCommand -match '(https?://[^"'' ]+?)/hardware-inventory\.php') {
        if (-not $ServerUrl) { $ServerUrl = $Matches[1] }
    }
}
if (-not $ServerUrl) {
    Bad 'نشانی سامانه را بدهید: -ServerUrl "http://SERVER/ticket"'
}
# "localhost" روی این رایانه یعنی همین رایانه. اگر این خط روی یک کلاینت اجرا
# شود، به سامانه وصل نمیشود و خطای SSL میدهد -- بیربط به گواهی.
if ($ServerUrl -match '^https?://(localhost|127\.0\.0\.1|\[::1\])([:/]|$)') {
    Bad ("این خط نشانی سامانه را "localhost" دارد، یعنی "همین رایانه".`n" +
         '  روی رایانههای دیگر این آدرس به خودشان اشاره میکند، نه به سرور.`n' +
         '  راه درست: صفحهٔ "رایانهها و شناسنامه <- تنظیمات" را با نشانی واقعی سرور باز کنید`n' +
         "  (مثلاً http://SERVER/ticket -- نه localhost) و خط را دوباره کپی کنید.`n" +
         '  یا: -ServerUrl "http://SERVER/ticket"')
}
$ServerUrl = $ServerUrl.TrimEnd('/')

# ---- ۲) خودآزمون سامانه: هست؟ مجوز دارد؟ مسیر پوشه چیست؟ -----------------
Say "بررسی سامانه: $ServerUrl"
$probe = $null
$probeError = ''
$probeUrl = "$ServerUrl/hardware-inventory.php?hwi_collector_setup=1"
if ($SetupKey) { $probeUrl += "&t=$SetupStamp&k=$SetupKey" }
try {
    $probe = Invoke-RestMethod -Uri $probeUrl -Method Get -UseBasicParsing -TimeoutSec 25
} catch {
    $probeError = $_.Exception.Message
    # A trust/certificate error on an internal server is expected; retry once with
    # the certificate accepted rather than sending the user to a dead end.
    if ($probeError -match 'SSL|trust|certificate|TLS' -and $ServerUrl -match '^https://') {
        Enable-InternalCertificate
        try {
            $probe = Invoke-RestMethod -Uri $probeUrl -Method Get -UseBasicParsing -TimeoutSec 25
            $probeError = ''
        } catch {
            $probeError = $_.Exception.Message
        }
    }
    # اگر ۴۰۳ برگشت یعنی سامانه هست ولی کاربر وارد نشده/مجوز ندارد -- پیام روشن بده.
    if ($_.Exception.Response -and [int]$_.Exception.Response.StatusCode -eq 403) {
        Bad 'سامانه پیدا شد ولی این حساب اجازهٔ "مدیریت موجودی سختافزار" ندارد. با حساب مدیر سامانه در مرورگر وارد شوید، بعد دوباره اجرا کنید.'
    }
    if ($_.Exception.Response -and [int]$_.Exception.Response.StatusCode -eq 302) {
        Bad ("سامانه شما را به صفحهٔ ورود فرستاد، یعنی این دستور "مجوز نصب" نداشت.`n" +
             '  راه درست: خط آمادهشدهٔ داخل خود سامانه را کپی کنید (رایانهها و شناسنامه <- تنظیمات <- "سادهترین راه")؛ آن خط مجوز را همراه دارد.`n' +
             '  اگر آن خط را عوض کردهاید، دوباره از سامانه کپی کنید.')
    }
    if ($_.Exception.Response -and [int]$_.Exception.Response.StatusCode -eq 403) {
        Bad ("مجوز نصب منقضی یا نامعتبر است.`n" +
             '  خط فرمان را دوباره از سامانه کپی کنید؛ هر خط تا ۷ روز معتبر است.')
    }
}

if (-not $probe) {
    if (-not $InboxPath) {
        Bad "نتوانستم سامانه را بخوانم ($probeError). اگر سامانه از این رایانه در دسترس نیست، مسیر پوشه را دستی بدهید: -InboxPath `"\\SERVER\hwi-inbox$`""
    }
    Say 'سامانه پاسخ نداد؛ با مسیر دستی ادامه میدهم.'
    $collectorUrl = "$ServerUrl/hardware-inventory.php?view=settings&download=collector"
} else {
    if (-not $InboxPath) { $InboxPath = [string]$probe.inbox_path }
    if (-not $InboxPath) { Bad 'سامانه مسیر پوشهٔ ورودی را برنگرداند؛ -InboxPath را دستی بدهید.' }
    $collectorUrl = [string]$probe.collector_url
    if ([string]$probe.hint) { Say ([string]$probe.hint) }
}

Say "پوشهٔ ورودی: $InboxPath"

# ---- ۳) Collector را بگیر (از خود سامانه، تا نیازی به فایل دستی نباشد) ----
$dest = Join-Path $env:ProgramData 'TicketHardwareInventory'
New-Item -ItemType Directory -Path $dest -Force | Out-Null
$collector = Join-Path $dest 'Collect-HardwareInventory.ps1'

$localCopy = $null
if ($PSScriptRoot) {
    $candidate = Join-Path $PSScriptRoot 'Collect-HardwareInventory.ps1'
    if (Test-Path -LiteralPath $candidate) { $localCopy = $candidate }
    $candidate2 = Join-Path (Split-Path -Parent $PSScriptRoot) 'modules\hardware-inventory\agent\Collect-HardwareInventory.ps1'
    if (-not $localCopy -and (Test-Path -LiteralPath $candidate2)) { $localCopy = $candidate2 }
}
if ($localCopy) {
    Copy-Item -LiteralPath $localCopy -Destination $collector -Force
    Say 'Collector از همین بستهٔ نصب کپی شد.'
} else {
    Say 'دریافت Collector از سامانه…'
    try {
        Invoke-WebRequest -Uri $collectorUrl -OutFile $collector -UseBasicParsing -TimeoutSec 60
    } catch {
        Bad "دریافت Collector ممکن نشد: $($_.Exception.Message)"
    }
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
