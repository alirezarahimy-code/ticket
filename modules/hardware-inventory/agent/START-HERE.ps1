# ============================================================================
#  نصب Agent موجودی سختافزار -- یک کلیک، بدون پارامتر
#  Hardware Inventory Agent installer -- one click, no parameters
# ============================================================================
#
#  کافی است START-HERE.cmd را دوبار کلیک کنید. همین.
#
#  این فایل سه کار را خودش انجام میدهد و هیچکدام را از شما نمیپرسد:
#
#    1. دسترسی Administrator میگیرد
#    2. نشانی HTTPS سامانه را یکبار میپرسد و ذخیره میکند (بار بعد نمیپرسد)
#    3. اگر روی خود سرور اجرا شود: شناسه و توکن را خودکار از سامانه میگیرد
#       اگر روی رایانهٔ دیگر: دقیقاً میگوید کدام صفحه را باز کنید
#
#  اگر ثبت Agent ممکن نشد، نصب را متوقف میکند. Collector Legacy فقط از فرمان
#  مجاز و کوتاه‌عمر صفحهٔ تنظیمات اجرا میشود و این نصب‌کننده آن را دور نمیزند.
# ============================================================================

[CmdletBinding()]
param(
    [string]$ServerUrl = '',
    [string]$PhpPath = '',
    [string]$AgentId = '',
    [string]$Token = '',
    [switch]$Uninstall,
    [switch]$WhatIf
)

$ErrorActionPreference = 'Stop'
$root = $PSScriptRoot
if ([string]::IsNullOrWhiteSpace($root)) { $root = (Get-Location).Path }

$configPath = Join-Path $root 'start-here.json'
$logPath    = Join-Path $root 'START-HERE.log'

function Write-Log([string]$text) {
    try {
        Add-Content -LiteralPath $logPath -Encoding utf8 `
            -Value ("{0:yyyy-MM-dd HH:mm:ss}  {1}" -f (Get-Date), $text)
    } catch { }
}
function Say([string]$text, [string]$color = '') {
    if ($color) { Write-Host "[Inventory] $text" -ForegroundColor $color }
    else        { Write-Host "[Inventory] $text" }
    Write-Log $text
}
function Head([string]$text) {
    Write-Host ''
    Write-Host "=============== $text ===============" -ForegroundColor Cyan
    Write-Log "=== $text ==="
}
function Save-Config {
    try {
        $data = [ordered]@{}
        if (Test-Path -LiteralPath $configPath) {
            $old = Get-Content -LiteralPath $configPath -Raw -Encoding utf8 | ConvertFrom-Json
            foreach ($p in $old.PSObject.Properties) { $data[$p.Name] = $p.Value }
        }
        if (-not [string]::IsNullOrWhiteSpace($script:ServerUrl)) { $data['server'] = $script:ServerUrl.TrimEnd('/') }
        if (-not [string]::IsNullOrWhiteSpace($script:PhpPath))   { $data['php']    = $script:PhpPath }
        if (-not [string]::IsNullOrWhiteSpace($script:AgentId))   { $data['agent_id'] = $script:AgentId }
        [IO.File]::WriteAllText($configPath, ($data | ConvertTo-Json), [Text.UTF8Encoding]::new($false))
    } catch { }
}
function Load-Config {
    if (-not (Test-Path -LiteralPath $configPath)) { return }
    try {
        $data = Get-Content -LiteralPath $configPath -Raw -Encoding utf8 | ConvertFrom-Json
        if ([string]::IsNullOrWhiteSpace($script:ServerUrl) -and $data.server)   { $script:ServerUrl = [string]$data.server }
        if ([string]::IsNullOrWhiteSpace($script:PhpPath) -and $data.php)        { $script:PhpPath = [string]$data.php }
        if ([string]::IsNullOrWhiteSpace($script:AgentId) -and $data.agent_id)   { $script:AgentId = [string]$data.agent_id }
    } catch { }
}
function Pause-Close {
    Read-Host 'برای بستن پنجره Enter بزنید (Press Enter to close)' | Out-Null
}
# The ONLY hard stop. Everything here tells the person what to do next.
function Stop-Here([string]$problem, [string]$fix) {
    Write-Host ''
    Write-Host '############################################################' -ForegroundColor Red
    Write-Host '#  متوقف شد -- کار انجام نشد' -ForegroundColor Red
    Write-Host '#  STOPPED -- nothing was installed' -ForegroundColor Red
    Write-Host '############################################################' -ForegroundColor Red
    Write-Host ''
    Write-Host 'مشکل / Problem:' -ForegroundColor Red
    Write-Host "  $problem"
    Write-Host ''
    Write-Host 'راه حل / What to do:' -ForegroundColor Yellow
    Write-Host $fix
    Write-Host ''
    Write-Host 'این پیام در این فایل ذخیره شد / this text is saved in:' -ForegroundColor DarkGray
    Write-Host "  $logPath" -ForegroundColor DarkGray
    Write-Host ''
    Write-Log "STOPPED: $problem"
    Write-Log "FIX: $fix"
    Save-Config
    Pause-Close
    exit 1
}

# ---------------------------------------------------------------------------
#  0. Administrator
# ---------------------------------------------------------------------------
$identity  = [Security.Principal.WindowsIdentity]::GetCurrent()
$principal = [Security.Principal.WindowsPrincipal]::new($identity)
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    Write-Host '[Inventory] Asking for Administrator rights...' -ForegroundColor Yellow
    Write-Host '[Inventory] درخواست دسترسی Administrator...' -ForegroundColor Yellow
    $restart = @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', "`"$PSCommandPath`"")
    if ($ServerUrl)   { $restart += @('-ServerUrl',  "`"$ServerUrl`"") }
    if ($Uninstall)   { $restart += '-Uninstall' }
    try {
        Start-Process -FilePath 'powershell.exe' -Verb RunAs -ArgumentList $restart -Wait
    } catch {
        Write-Host ''
        Write-Host 'دسترسی Administrator داده نشد.' -ForegroundColor Red
        Write-Host 'Administrator rights were refused.' -ForegroundColor Red
        Write-Host 'راه درست: روی START-HERE.cmd راستکلیک کنید و "Run as administrator" را بزنید.' -ForegroundColor Yellow
        Pause-Close
    }
    exit
}

Write-Host ''
Write-Host '############################################################' -ForegroundColor Cyan
Write-Host '#                                                          #' -ForegroundColor Cyan
Write-Host '#   موجودی سختافزار -- نصب Agent                            #' -ForegroundColor Cyan
Write-Host '#   Hardware Inventory -- Agent setup                        #' -ForegroundColor Cyan
Write-Host '#   نسخه ۱.۶۳.۱۳                                            #' -ForegroundColor Cyan
Write-Host '#                                                          #' -ForegroundColor Cyan
Write-Host '############################################################' -ForegroundColor Cyan

Load-Config

# ---------------------------------------------------------------------------
#  1. فایلهای لازم
# ---------------------------------------------------------------------------
$exe = Join-Path $root 'publish\win-x64\HardwareInventory.Agent.exe'
if (-not (Test-Path -LiteralPath $exe -PathType Leaf)) {
    # tolerate a flat extract where the exe sits next to the scripts
    $flat = Join-Path $root 'HardwareInventory.Agent.exe'
    if (Test-Path -LiteralPath $flat -PathType Leaf) { $exe = $flat }
}
if (-not (Test-Path -LiteralPath $exe -PathType Leaf)) {
    Stop-Here "فایل HardwareInventory.Agent.exe پیدا نشد. داخل پوشه این است: $root" `
        "۱) ZIP را کامل استخراج کنید: روی ZIP راستکلیک <- Extract All <- Extract.`n   فقط فایل اجرایی exe را بیرون نکشید؛ همهٔ پوشهها لازم است.`n`n  ۲) ساختار درست بعد از استخراج:`n     START-HERE.cmd`n     publish\win-x64\HardwareInventory.Agent.exe`n     install.ps1"
}
$installer = Join-Path $root 'install.ps1'
if (-not (Test-Path -LiteralPath $installer -PathType Leaf)) {
    Stop-Here "فایل install.ps1 پیدا نشد. داخل پوشه این است: $root" `
        "ZIP را دوباره و کامل استخراج کنید. install.ps1 باید کنار START-HERE.cmd باشد.`n  اگر آن را از ZIP بیرون کشیدهاید، بقیهٔ فایلها جا ماندهاند."
}
$exeItem = Get-Item -LiteralPath $exe
$exeHash = (Get-FileHash -LiteralPath $exe -Algorithm SHA256).Hash.ToLowerInvariant()
Say ("Agent: {0:N0} bytes, sha256 {1}..." -f $exeItem.Length, $exeHash.Substring(0, 12))
Write-Log "exe path: $exe"

# A truncated 34 MB download is a common failure; catch it before the service.
if ($exeItem.Length -lt 20MB) {
    Stop-Here ("فایل Agent خیلی کوچک است ({0:N0} بایت). فایل کامل حدود ۳۴ مگابایت است." -f $exeItem.Length) `
        "دانلود نیمهکاره مانده یا ZIP ناقص است. ZIP را دوباره دانلود کنید و sha256 را با فایل .sha256 کنارش مقایسه کنید:`n  Get-FileHash .\HardwareInventory.Agent-1.63.13-win-x64.zip -Algorithm SHA256"
}

# ---------------------------------------------------------------------------
#  2. حذف (اختیاری)
# ---------------------------------------------------------------------------
if ($Uninstall) {
    Head 'حذف Agent'
    $un = Join-Path $root 'uninstall.ps1'
    if (-not (Test-Path -LiteralPath $un)) {
        Stop-Here 'فایل uninstall.ps1 پیدا نشد.' 'ZIP را کامل استخراج کنید.'
    }
    Say 'Removing the service (offline queue and token are kept)...'
    & powershell.exe -NoProfile -ExecutionPolicy Bypass -File $un
    Say 'حذف شد. برای نصب دوباره همین START-HERE.cmd را اجرا کنید.' 'Green'
    Pause-Close
    exit 0
}

# ---------------------------------------------------------------------------
#  3. نشانی سامانه
# ---------------------------------------------------------------------------
if ([string]::IsNullOrWhiteSpace($ServerUrl)) {
    Head 'نشانی سامانه'
    Write-Host ' نشانی سامانهٔ تیکت را وارد کنید و Enter بزنید.' -ForegroundColor White
    Write-Host ' Enter the Ticket address and press Enter.' -ForegroundColor White
    Write-Host ''
    Write-Host '  یعنی همان آدرسی که در مرورگر باز میکنید، بدون /hardware-inventory.php' -ForegroundColor DarkGray
    Write-Host '  مثال: https://ticket.example.local/ticket' -ForegroundColor DarkGray
    Write-Host ''
    $ServerUrl = Read-Host ' نشانی / Address'
}
$ServerUrl = ([string]$ServerUrl).Trim().Trim('"')
$serverUri = $null
if (-not [Uri]::TryCreate($ServerUrl, [UriKind]::Absolute, [ref]$serverUri)) {
    Stop-Here 'نشانی سامانه معتبر نیست.' 'یک نشانی HTTPS کامل وارد کنید؛ نمونه: https://ticket.example.local/ticket'
}
if ($serverUri.Scheme -ne [Uri]::UriSchemeHttps) {
    Stop-Here 'Agent فقط HTTPS را می‌پذیرد؛ HTTP و انتقال بدون رمزنگاری پشتیبانی نمی‌شوند.' 'برای سامانه گواهی TLS معتبر و مورد اعتماد Windows نصب کنید؛ سپس نشانی https:// را وارد کنید.'
}
if ($serverUri.IsLoopback) {
    Stop-Here 'نشانی localhost یا loopback برای مقصد Agent پذیرفته نیست.' 'از نام DNS سرور استفاده کنید که در گواهی HTTPS آن درج شده باشد؛ اعتبارسنجی گواهی را خاموش نکنید.'
}
if (-not [string]::IsNullOrEmpty($serverUri.UserInfo) -or -not [string]::IsNullOrEmpty($serverUri.Query) -or -not [string]::IsNullOrEmpty($serverUri.Fragment)) {
    Stop-Here 'نشانی سامانه نباید نام کاربری، رمز، query یا fragment داشته باشد.' 'فقط نشانی پایه HTTPS را وارد کنید؛ مسیر hardware-inventory.php را اضافه نکنید.'
}
if ($serverUri.AbsolutePath -match '(?i)/(?:api/)?hardware-inventory\.php/?$') {
    Stop-Here 'نشانی پایه وارد کنید؛ مسیر API یا hardware-inventory.php را اضافه نکنید.' 'نمونه: https://ticket.example.local/ticket'
}
$ServerUrl = $serverUri.GetLeftPart([UriPartial]::Path).TrimEnd('/')
try {
    # Windows PowerShell 5.1 may not enable TLS 1.2 by default. This adds TLS 1.2
    # without replacing normal certificate-chain or hostname validation.
    [Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12
} catch {
    Stop-Here 'تنظیم TLS 1.2 در PowerShell ممکن نشد.' 'Windows PowerShell را به‌روز کنید؛ از HTTP یا غیرفعال‌کردن بررسی گواهی استفاده نکنید.'
}
Say "HTTPS Ticket: $ServerUrl"
Save-Config

# Reachability is checked before touching the service. Invoke-WebRequest keeps
# normal TLS certificate and hostname validation; certificate errors are fatal.
Write-Host ''
Write-Host 'بررسی دسترسی به سامانه...' -ForegroundColor DarkGray
$reachable = $false
$probeNote = ''
try {
    $probe = Invoke-WebRequest -Uri $ServerUrl -UseBasicParsing -TimeoutSec 20 `
        -MaximumRedirection 0 -ErrorAction Stop
    $reachable = $true
    $probeNote = "HTTP $([int]$probe.StatusCode)"
} catch {
    $status = $null
    if ($_.Exception.Response) { $status = [int]$_.Exception.Response.StatusCode }
    if ($status -and $status -gt 0) {
        $reachable = $true
        $probeNote = "HTTP $status"
    } else {
        $probeNote = $_.Exception.Message
    }
}
if (-not $reachable) {
    if ($probeNote -match '(?i)SSL|trust|certificate|TLS|secure channel') {
        Stop-Here "اعتبارسنجی TLS یا گواهی سرور شکست خورد:`n  $probeNote" `
            'گواهی معتبر و زنجیرهٔ CA را روی Windows نصب کنید و مطمئن شوید نام DNS در گواهی منطبق است. اعتبارسنجی TLS را خاموش نکنید.'
    }
    Stop-Here "سامانه از این رایانه پاسخ نداد:`n  $ServerUrl`n  خطا: $probeNote" `
        "۱) نام DNS و مسیر سامانه را بررسی کنید.`n  ۲) دسترسی شبکه و فایروال را بررسی کنید.`n  ۳) اگر نشانی را اشتباه وارد کرده‌اید، start-here.json را اصلاح کنید و دوباره اجرا کنید."
}
Say "دسترسی برقرار است ($probeNote)" 'Green'

# ---------------------------------------------------------------------------
#  4. گرفتن شناسه و توکن
# ---------------------------------------------------------------------------
# The Agent cannot start without an identity, and only the server can issue one.
# Best case: this machine IS the server, so PHP is present and we enroll locally.
# Otherwise we give the exact URL to open, and accept the values by paste.
if ([string]::IsNullOrWhiteSpace($AgentId) -or [string]::IsNullOrWhiteSpace($Token)) {
    if ([string]::IsNullOrWhiteSpace($PhpPath)) {
        $candidates = @(
            'C:\xampp\php\php.exe', 'D:\xampp\php\php.exe', 'C:\php\php.exe',
            'C:\wamp64\bin\php\php.exe', 'C:\laragon\bin\php\php.exe',
            (Join-Path $root 'php\php.exe')
        )
        foreach ($candidate in $candidates) {
            if (Test-Path -LiteralPath $candidate -PathType Leaf) { $PhpPath = $candidate; break }
        }
        if ([string]::IsNullOrWhiteSpace($PhpPath)) {
            $onPath = Get-Command php.exe -ErrorAction SilentlyContinue
            if ($onPath) { $PhpPath = $onPath.Source }
        }
    }

    # Find Prepare-Agent.php by walking UP from this folder and also by looking at
    # the server root we were given. The old code guessed exactly two levels up,
    # which is wrong from modules\hardware-inventory\agent (it needs three).
    $prepare = ''
    $prepareRel = 'tools\hardware-inventory\Prepare-Agent.php'
    $probe = $root
    for ($depth = 0; $depth -lt 6 -and $prepare -eq ''; $depth++) {
        $candidate = Join-Path $probe $prepareRel
        if (Test-Path -LiteralPath $candidate -PathType Leaf) { $prepare = $candidate; break }
        $parent = Split-Path -Parent $probe
        if ([string]::IsNullOrWhiteSpace($parent) -or $parent -eq $probe) { break }
        $probe = $parent
    }
    if ($prepare -eq '') {
        # Last resort: the server root typed by the operator (only valid if this is that machine).
        $candidate = Join-Path $root $prepareRel
        if (Test-Path -LiteralPath $candidate -PathType Leaf) { $prepare = $candidate }
    }
    if ($prepare -ne '') { Write-Log "Prepare-Agent found: $prepare" }

    if (-not [string]::IsNullOrWhiteSpace($PhpPath) -and (Test-Path -LiteralPath $prepare)) {
        Say "PHP پیدا شد: $PhpPath"
        Say 'ثبت این رایانه در سامانه...'
        # Pass the endpoint explicitly: Prepare-Agent falls back to guessing the
        # local host name otherwise, which produces a wrong URL on any machine
        # whose browser uses a different name than the server's own hostname.
        $enrollEndpoint = "$ServerUrl/api/hardware-inventory.php"
        $prevEap = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
        $out = (& $PhpPath $prepare "--enroll=$env:COMPUTERNAME" "--endpoint=$enrollEndpoint" 2>&1 | Out-String)
        $ErrorActionPreference = $prevEap
        Write-Log "Prepare-Agent: $out"
        $s = $out.IndexOf('{'); $e = $out.LastIndexOf('}')
        if ($s -ge 0 -and $e -gt $s) {
            try {
                $enrolled = $out.Substring($s, $e - $s + 1) | ConvertFrom-Json
                if ($enrolled.ok) {
                    $AgentId = [string]$enrolled.agent_uuid
                    $Token   = [string]$enrolled.token
                    Say "ثبت شد: $env:COMPUTERNAME  (id $AgentId)" 'Green'
                    Save-Config
                } else {
                    Say "ثبت خودکار ممکن نشد: $($enrolled.error)" 'Yellow'
                }
            } catch { Say "پاسخ Prepare-Agent خوانده نشد: $out" 'Yellow' }
        } else {
            Say "ثبت خودکار ممکن نشد: $out" 'Yellow'
        }
    }
}

if ([string]::IsNullOrWhiteSpace($AgentId) -or [string]::IsNullOrWhiteSpace($Token)) {
    Head 'یک قدم دستی لازم است'
    Write-Host ' Agent برای اتصال، یک "شناسه" و یک "توکن" میخواهد و این دو را' -ForegroundColor White
    Write-Host ' فقط خود سامانه میسازد. هر دو را همینجا میچسبانید.' -ForegroundColor White
    Write-Host ''
    Write-Host ' قدم ۱ -- این نشانی را در مرورگر باز کنید:' -ForegroundColor Yellow
    Write-Host "   $ServerUrl/hardware-inventory.php?view=computers" -ForegroundColor Cyan
    Write-Host ''
    Write-Host ' قدم ۲ -- دکمهٔ "Agent جدید" (یا "ساخت Agent") را بزنید.' -ForegroundColor Yellow
    Write-Host '   سامانه "شناسه" و "توکن" را یکبار نشان میدهد. کپی کنید.' -ForegroundColor DarkGray
    Write-Host ''
    Write-Host ' قدم ۳ -- اینجا بچسبانید:' -ForegroundColor Yellow
    Write-Host ''
    $AgentId = (Read-Host '   شناسه / AgentId').Trim().Trim('"')
    $Token   = (Read-Host '   توکن / Token').Trim().Trim('"')

    if ([string]::IsNullOrWhiteSpace($AgentId) -or [string]::IsNullOrWhiteSpace($Token)) {
        Stop-Here 'شناسه یا توکن Agent وارد نشد؛ نصب سرویس انجام نشد.' `
            "برای Agent، شناسه و توکن یک‌باره را از مدیر سامانه بگیرید. برای Collector قدیمی فقط فرمان HTTPS کوتاه‌عمر صفحهٔ تنظیمات را اجرا کنید؛ START-HERE مجوز Collector صادر یا دور نمی‌زند."
    }
    Save-Config
}

# ---------------------------------------------------------------------------
#  5. نصب سرویس Agent
# ---------------------------------------------------------------------------
$endpoint = "$ServerUrl/api/hardware-inventory.php"
Head 'نصب سرویس Agent'
Say "Endpoint: $endpoint"

$serviceArguments = @{
    AgentId               = $AgentId
    Endpoint              = $endpoint
    PublishPath           = (Split-Path -Parent $exe)
    ExpectedPackageSha256 = $exeHash
}
if ($Token) { $serviceArguments['TokenSecureString'] = (ConvertTo-SecureString $Token -AsPlainText -Force) }

if ($WhatIf) {
    Say 'WhatIf روشن است -- چیزی نصب نمیشود. پارامترها:' 'Yellow'
    foreach ($key in ($serviceArguments.Keys | Sort-Object)) {
        $value = $serviceArguments[$key]
        if ($key -eq 'TokenSecureString') { $value = '***' }
        Write-Host ("   -{0} {1}" -f $key, $value)
    }
    Pause-Close
    exit 0
}

try {
    & $installer @serviceArguments
} catch {
    $message = $_.Exception.Message
    Write-Log "install.ps1 failed: $message"
    $hint = "۱) مطمئن شوید پنجره Administrator است.`n  ۲) نشانی API باید HTTPS باشد و گواهی آن روی Windows معتبر بماند.`n  ۳) اعتبارسنجی TLS را خاموش نکنید؛ خطا و گواهی را در START-HERE.log بررسی کنید."
    if ($message -match 'HTTPS endpoint|valid HTTPS') {
        $hint = 'HTTP پذیرفته نمی‌شود. گواهی معتبر سرور، زنجیرهٔ CA و تطابق نام DNS را بررسی کنید؛ هیچ راهی برای نادیده‌گرفتن گواهی TLS وجود ندارد.'
    }
    if ($message -match 'Publish output not found|not found at') {
        $hint = "فایل exe پیدا نشد. ZIP را کامل استخراج کنید؛ پوشهٔ publish\win\x64 باید کنار START-HERE.cmd باشد.`n  مسیری که این اسکریپت گشت: $(Split-Path -Parent $exe)"
    }
    Stop-Here "نصب سرویس شکست خورد:`n  $message" $hint
}

# ---------------------------------------------------------------------------
#  7. بررسی نهایی -- واقعاً کار میکند؟
# ---------------------------------------------------------------------------
Head 'بررسی نتیجه'
Start-Sleep -Seconds 3
$service = Get-Service -Name 'TicketHardwareInventory' -ErrorAction SilentlyContinue
if (-not $service) {
    Stop-Here 'نصب تمام شد اما سرویس TicketHardwareInventory پیدا نشد.' `
        "فایل START-HERE.log را بفرستید.`n  در Event Viewer <- Windows Logs <- Application دنبال خطای TicketHardwareInventory بگردید."
}
$color = 'Yellow'
if ($service.Status -eq 'Running') { $color = 'Green' }
Say ("سرویس: {0} -- وضعیت: {1}" -f $service.Name, $service.Status) $color

if ($service.Status -ne 'Running') {
    Say 'تلاش برای راهاندازی...' 'Yellow'
    try { Start-Service -Name $service.Name -ErrorAction Stop; Start-Sleep -Seconds 2 } catch { }
    $service.Refresh()
    Say ("وضعیت بعد از تلاش: {0}" -f $service.Status) 'Yellow'
}

$dataDir = 'C:\ProgramData\TicketHardwareInventory'
if (Test-Path -LiteralPath $dataDir) {
    $count = @(Get-ChildItem -LiteralPath $dataDir -File -ErrorAction SilentlyContinue).Count
    Say ("پوشهٔ داده: {0}  ({1} فایل)" -f $dataDir, $count)
}

Head 'پایان'
Write-Host ' نسخهٔ ۱.۶۳.۱۳ نصب شد.' -ForegroundColor Green
Write-Host ''
Write-Host ' در سامانه این صفحه را باز کنید:' -ForegroundColor White
Write-Host "   $ServerUrl/hardware-inventory.php?view=computers" -ForegroundColor Cyan
Write-Host ''
Write-Host ' اگر رایانه هنوز در فهرست نبود، برای برداشت فوری:' -ForegroundColor DarkGray
Write-Host '   Restart-Service TicketHardwareInventory' -ForegroundColor DarkGray
Write-Host ''
Write-Host " گزارش: $logPath" -ForegroundColor DarkGray
Write-Host ''
Pause-Close
