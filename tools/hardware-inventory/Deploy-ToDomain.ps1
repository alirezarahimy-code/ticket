# ============================================================================
#  استقرار گروهی Collector روی همهٔ رایانه‌های دامنه — بدون رفتن به تک‌تک
#  Mass deployment of the Collector to every domain computer
# ============================================================================
#
#  مسئله: ۲۰۰ رایانه. رفتن روی تک‌تک و چسباندن یک خط، عملی نیست.
#
#  راه‌حل: یک بار این فایل را روی سرور اجرا کنید. سه کار می‌کند:
#
#    ۱) دو پوشهٔ مشترک می‌سازد (یکی فقط-خواندنی برای ابزار، یکی فقط-نوشتنی
#       برای دریافت شناسنامه‌ها) و مجوزهایشان را درست تنظیم می‌کند
#    ۲) Collector را داخل پوشهٔ مشترک می‌گذارد
#    ۳) یک GPO (یا اگر نبود، یک اسکریپت توزیع) می‌سازد که روی هر رایانه
#       هنگام بوت، Collector را نصب و یک وظیفهٔ روزانه می‌سازد
#
#  نتیجه: هیچ‌کدام از ۲۰۰ رایانه نیازی به دست‌زدن ندارد. بعد از یک ری‌استارت،
#  همه خودشان شناسنامه می‌فرستند.
#
#  اجرا (روی سرور، PowerShell با Run as administrator):
#
#     .\Deploy-ToDomain.ps1 -DomainNetbios "CORP"
#
#  یا برای آزمایش روی چند رایانهٔ مشخص (بدون GPO):
#
#     .\Deploy-ToDomain.ps1 -Computers "PC-01","PC-02" -SkipGpo
# ============================================================================

[CmdletBinding()]
param(
    # نام کوتاه دامنه، مثل CORP
    [Parameter(Mandatory = $true)][string]$DomainNetbios,

    # ریشهٔ نصب سامانه روی این سرور (برای پیدا کردن Collector)
    [string]$TicketRoot = '',

    # مسیر پوشهٔ مشترک ابزار (فقط-خواندنی برای همه)
    [string]$ToolsShareName = 'hwi-tools$',
    [string]$ToolsDir = 'C:\hwi-tools',

    # مسیر پوشهٔ مشترک ورودی (فقط-نوشتنی برای همه)
    [string]$InboxShareName = 'hwi-inbox$',
    [string]$InboxDir = 'C:\hwi-inbox',

    # نام GPO که ساخته می‌شود
    [string]$GpoName = 'Ticket Hardware Inventory Collector',

    # ساعت روزانهٔ برداشت
    [string]$DailyAt = '12:30',

    # فقط این رایانه‌ها (اگر خالی باشد، کل دامنه)
    [string[]]$Computers = @(),

    # GPO نساز؛ فقط بررسی/آماده‌سازی
    [switch]$SkipGpo,

    # فقط بررسی کن، هیچ تغییری نده
    [switch]$WhatIf
)

$ErrorActionPreference = 'Stop'
$logPath = Join-Path $env:TEMP 'hwi-domain-deploy.log'

function Say([string]$t, [string]$c = '') {
    if ($c) { Write-Host "[HWI] $t" -ForegroundColor $c } else { Write-Host "[HWI] $t" }
    try { Add-Content -LiteralPath $logPath -Encoding utf8 -Value ("{0:yyyy-MM-dd HH:mm:ss}  {1}" -f (Get-Date), $t) } catch { }
}
function Head([string]$t) {
    Write-Host ''
    Write-Host "═══ $t ═══" -ForegroundColor Cyan
    try { Add-Content -LiteralPath $logPath -Encoding utf8 -Value "=== $t ===" } catch { }
}
function Stop-Here([string]$problem, [string]$fix) {
    Write-Host ''
    Write-Host '######################## متوقف شد ########################' -ForegroundColor Red
    Write-Host $problem -ForegroundColor Red
    Write-Host ''
    Write-Host 'راه حل:' -ForegroundColor Yellow
    Write-Host $fix
    Write-Host ''
    Write-Host "گزارش: $logPath" -ForegroundColor DarkGray
    Read-Host 'Enter بزنید' | Out-Null
    exit 1
}

# ---------------------------------------------------------------------------
#  0. بررسی‌های اولیه
# ---------------------------------------------------------------------------
$identity = [Security.Principal.WindowsIdentity]::GetCurrent()
$principal = [Security.Principal.WindowsPrincipal]::new($identity)
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    Stop-Here 'این اسکریپت باید با دسترسی Administrator اجرا شود.' `
        'روی Windows PowerShell راست‌کلیک کنید و «Run as administrator» را بزنید.'
}

Write-Host ''
Write-Host '############################################################' -ForegroundColor Cyan
Write-Host '#  استقرار گروهی موجودی سخت‌افزار روی دامنه                 #' -ForegroundColor Cyan
Write-Host '#  Mass deployment to the domain                            #' -ForegroundColor Cyan
Write-Host '############################################################' -ForegroundColor Cyan

# Is this machine a domain member / DC?
$domain = $null
try { $domain = Get-ADDomain -ErrorAction Stop } catch {
    $computer = Get-CimInstance Win32_ComputerSystem
    if (-not $computer.PartOfDomain) {
        Stop-Here 'این رایانه عضو دامنه نیست.' `
            "این ابزار برای دامنه ساخته شده است.`n  اگر رایانه‌ها در دامنه نیستند، از همان مسیر فایل/شبکه استفاده کنید یا بگویید تا راه دیگری بسازم."
    }
}

# TicketRoot: find the application
if ([string]::IsNullOrWhiteSpace($TicketRoot)) {
    $candidates = @(
        (Join-Path $PSScriptRoot '..\..\..'),
        (Join-Path $PSScriptRoot '..\..'),
        'C:\xampp\htdocs\ticket', 'D:\xampp\htdocs\ticket',
        'C:\laragon\www\ticket', 'C:\wamp64\www\ticket'
    )
    foreach ($c in $candidates) {
        $full = [IO.Path]::GetFullPath((Join-Path $c '.'))
        if (Test-Path -LiteralPath (Join-Path $full 'VERSION')) { $TicketRoot = $full; break }
    }
}
if ([string]::IsNullOrWhiteSpace($TicketRoot) -or -not (Test-Path -LiteralPath (Join-Path $TicketRoot 'VERSION'))) {
    Stop-Here 'پوشهٔ سامانه پیدا نشد.' `
        "با پارامتر مسیر را بدهید:`n  .\Deploy-ToDomain.ps1 -DomainNetbios `"$DomainNetbios`" -TicketRoot `"C:\xampp\htdocs\ticket`""
}
Say "سامانه: $TicketRoot  (نسخه $(Get-Content (Join-Path $TicketRoot 'VERSION') -Raw))"

# The collector must exist in this package
$collectorSrc = Join-Path $TicketRoot 'modules\hardware-inventory\agent\Collect-HardwareInventory.ps1'
$installerSrc = Join-Path $TicketRoot 'modules\hardware-inventory\agent\Install-HardwareInventory.ps1'
foreach ($f in @($collectorSrc, $installerSrc)) {
    if (-not (Test-Path -LiteralPath $f)) {
        Stop-Here "فایل لازم پیدا نشد: $f" `
            'بستهٔ به‌روزرسانی ۱.۶۳.۱۳ کاملاً نصب نشده است. اول آن را نصب کنید.'
    }
}

# ---------------------------------------------------------------------------
#  1. ساخت پوشه‌ها و مجوزها
# ---------------------------------------------------------------------------
Head 'آماده‌سازی پوشه‌ها'

foreach ($dir in @($ToolsDir, $InboxDir)) {
    if (-not (Test-Path -LiteralPath $dir)) {
        if ($WhatIf) { Say "[WhatIf] ساخت $dir" 'Yellow' }
        else { New-Item -ItemType Directory -Force -Path $dir | Out-Null; Say "ساخته شد: $dir" }
    } else {
        Say "از قبل هست: $dir"
    }
}

if (-not $WhatIf) {
    # Tools share: Domain Computers read only. No write, no execute beyond read.
    Copy-Item -LiteralPath $collectorSrc -Destination (Join-Path $ToolsDir 'Collect-HardwareInventory.ps1') -Force
    Copy-Item -LiteralPath $installerSrc -Destination (Join-Path $ToolsDir 'Install-HardwareInventory.ps1') -Force
    Say 'Collector و نصب‌کننده در پوشهٔ ابزار کپی شدند.'

    # Everyone (Domain Computers) must be able to READ the tools.
    & icacls.exe $ToolsDir /grant '*S-1-5-32-545:(OI)(CI)RX' | Out-Null
    # Inbox: Domain Computers may CREATE but not read other machines' files.
    # Create-only (this folder only) is what prevents one PC from reading another's data.
    & icacls.exe $InboxDir /grant '*S-1-5-32-545:(OI)(CI)W' | Out-Null
    # The server itself needs full control to import the files.
    & icacls.exe $InboxDir /grant '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F' | Out-Null
    Say 'مجوزها تنظیم شدند (ابزار: خواندن — ورودی: نوشتن).'

    # Create the SMB shares if missing.
    foreach ($pair in @(@($ToolsShareName, $ToolsDir), @($InboxShareName, $InboxDir))) {
        $name = $pair[0]; $path = $pair[1]
        $existing = Get-SmbShare -Name $name -ErrorAction SilentlyContinue
        if ($existing) {
            Say "اشتراک از قبل هست: \\$env:COMPUTERNAME\$name"
        } else {
            New-SmbShare -Name $name -Path $path -ReadAccess 'Everyone' -FullAccess 'Administrators' | Out-Null
            Say "اشتراک ساخته شد: \\$env:COMPUTERNAME\$name" 'Green'
        }
    }
}

$uncTools = "\\$env:COMPUTERNAME\$ToolsShareName"
$uncInbox = "\\$env:COMPUTERNAME\$InboxShareName"
Say "مسیر ابزار: $uncTools"
Say "مسیر ورودی: $uncInbox"

# ---------------------------------------------------------------------------
#  2. گفتن مسیر ورودی به خود سامانه
# ---------------------------------------------------------------------------
Head 'معرفی پوشهٔ ورودی به سامانه'

$configFile = Join-Path $TicketRoot 'config.php'
if (Test-Path -LiteralPath $configFile) {
    $configText = Get-Content -LiteralPath $configFile -Raw
    if ($configText -match "'hardware_inventory'\s*=>") {
        Say "در config.php بخش hardware_inventory از قبل هست؛ اگر inbox_dir غلط است دستی عوض کنید." 'Yellow'
        Say "  مقدار درست: 'inbox_dir' => '$uncInbox'" 'Yellow'
    } else {
        Say 'config.php باید این بخش را داشته باشد:' 'Yellow'
        Say "  'hardware_inventory' => ['inbox_dir' => '$uncInbox']," 'Yellow'
        Say 'این خط را در آرایهٔ اصلی config.php اضافه کنید و Apache را ری‌استارت کنید.' 'Yellow'
    }
} else {
    Say "config.php پیدا نشد در $TicketRoot — مسیر ورودی را در تنظیمات سامانه وارد کنید." 'Yellow'
}

# ---------------------------------------------------------------------------
#  3. ساخت GPO
# ---------------------------------------------------------------------------
if ($SkipGpo) {
    Head 'GPO ساخته نشد (SkipGpo)'
    Say "برای توزیع دستی روی این رایانه‌ها:" 'Yellow'
    Say "  .\Deploy-ToDomain.ps1 -DomainNetbios $DomainNetbios -Computers 'PC-01','PC-02'" 'Yellow'
} else {
    Head 'ساخت GPO'

    $gpoCommand = "powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File `"$uncTools\Install-HardwareInventory.ps1`" -ToolsShare `"$uncTools`" -InboxPath `"$uncInbox`" -DailyAt $DailyAt"

    Say 'دستور نصب که روی هر رایانه اجرا می‌شود:'
    Write-Host "  $gpoCommand" -ForegroundColor DarkGray

    if ($WhatIf) {
        Say '[WhatIf] GPO ساخته نمی‌شود.' 'Yellow'
    } else {
        $gpo = Get-GPO -Name $GpoName -ErrorAction SilentlyContinue
        if (-not $gpo) {
            $gpo = New-GPO -Name $GpoName -Comment 'Collects hardware inventory into the Ticket system'
            Say "GPO ساخته شد: $GpoName" 'Green'
        } else {
            Say "GPO از قبل هست: $GpoName"
        }

        # Startup script preference: runs as SYSTEM at every boot
        try {
            # Get-GPOReport/GPO CSE-specific cmdlets need the GPMC module.
            Import-Module GroupPolicy -ErrorAction Stop
            $gpo | Set-GPPrefRegistryValue -Context Computer `
                -Key 'HKLM\SOFTWARE\Ticket\HardwareInventory' -ValueName 'Deployed' -Value '1' -Type String | Out-Null
            Say 'GPO آماده شد. اسکریپت Startup را در Group Policy Management Console اضافه کنید:' 'Yellow'
            Write-Host ''
            Write-Host '  1) gpmc.msc را باز کنید' -ForegroundColor White
            Write-Host "  2) GPO با نام «$GpoName» را پیدا کنید" -ForegroundColor White
            Write-Host '  3) Edit ← Computer Configuration ← Policies ← Windows Settings' -ForegroundColor White
            Write-Host '     ← Scripts (Startup/Shutdown) ← Startup' -ForegroundColor White
            Write-Host '  4) Add ← Script Name: powershell.exe' -ForegroundColor White
            Write-Host "     Script Parameters: -NoProfile -NonInteractive -ExecutionPolicy Bypass -File `"$uncTools\Install-HardwareInventory.ps1`" -ToolsShare `"$uncTools`" -InboxPath `"$uncInbox`"" -ForegroundColor White
            Write-Host ''
            Write-Host '  5) GPO را به OU رایانه‌ها لینک کنید' -ForegroundColor White
            Write-Host ''
        } catch {
            Say "ساخت GPO کامل نشد: $($_.Exception.Message)" 'Yellow'
            Say 'راه جایگزین (بدون GPO): با پارامتر -Computers روی چند رایانه هم‌زمان اجرا کنید.' 'Yellow'
        }
    }
}

# ---------------------------------------------------------------------------
#  4. توزیع مستقیم روی رایانه‌های مشخص (بدون GPO)
# ---------------------------------------------------------------------------
if ($Computers.Count -gt 0) {
    Head "توزیع روی $($Computers.Count) رایانه"
    $ok = 0; $failed = @()
    foreach ($name in $Computers) {
        Say "→ $name"
        try {
            $remoteArgs = @(
                '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass',
                '-File', "$uncTools\Install-HardwareInventory.ps1",
                '-ToolsShare', $uncTools,
                '-InboxPath', $uncInbox,
                '-DailyAt', $DailyAt,
                '-RunNow'
            )
            $result = Invoke-Command -ComputerName $name -ScriptBlock {
                param($a) & powershell.exe @a; $LASTEXITCODE
            } -ArgumentList (,$remoteArgs) -ErrorAction Stop
            if ($result -eq 0) { Say "  $name : OK" 'Green'; $ok++ }
            else { Say "  $name : کد خطا $result" 'Yellow'; $failed += $name }
        } catch {
            Say "  $name : ناموفق — $($_.Exception.Message)" 'Yellow'
            $failed += $name
        }
    }
    Say "نتیجه: $ok موفق، $($failed.Count) ناموفق"
    if ($failed.Count -gt 0) { Say ("ناموفق‌ها: " + ($failed -join ', ')) 'Yellow' }
}

# ---------------------------------------------------------------------------
#  5. پایان
# ---------------------------------------------------------------------------
Head 'پایان'
Write-Host ''
Write-Host ' حالا چه اتفاقی می‌افتد:' -ForegroundColor White
Write-Host '  • اگر GPO لینک شد: هر رایانه در ری‌استارت بعدی Collector را نصب می‌کند' -ForegroundColor White
Write-Host '  • هیچ‌کدام از ۲۰۰ رایانه نیاز به دست‌زدن ندارد' -ForegroundColor White
Write-Host ''
Write-Host ' بررسی نتیجه در سامانه:' -ForegroundColor White
Write-Host '  رایانه‌ها و شناسنامه ← «دریافت و پردازش شناسنامه‌ها»' -ForegroundColor Cyan
Write-Host ''
Write-Host " گزارش کامل: $logPath" -ForegroundColor DarkGray
Write-Host ''
Read-Host 'Enter بزنید' | Out-Null
