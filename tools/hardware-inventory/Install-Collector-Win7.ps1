# ============================================================================
#  راه‌انداز یک‌جای Collector برای Windows 7
#  One-shot Collector starter for Windows 7 (installs WMF 5.1 first, then the Collector)
#
#  اجرا روی رایانهٔ هدف در PowerShell با Run as administrator:
#    \\SERVER\hwi-tools$\Install-Collector-Win7.ps1 -Server SERVER
#  یا:
#    \\SERVER\hwi-tools$\Install-Collector-Win7.ps1 -ToolsShare \\SERVER\hwi-tools$ -InboxPath \\SERVER\hwi-inbox$
#
#  مراحل:
#    ۱) اگر PowerShell 5.1 (WMF 5.1) نصب نیست، فایل MSU کنار اسکریپت را نصب می‌کند
#       (در صورت نیاز از طریق وظیفهٔ SYSTEM؛ در محیط تست‌شده WUSA معمولی خطای 5 داد).
#    ۲) بعد از ری‌استارت، همین اسکریپت دوباره اجرا می‌شود و Collector را با
#       Install-HardwareInventory.ps1 نصب، زمان‌بندی و همان لحظه اجرا می‌کند.
#
#  این فایل باید با Windows PowerShell 2.0 هم تجزیه و اجرا شود؛ پس از نحو PS3+
#  در آن استفاده نشده است.
# ============================================================================

param(
    [string]$ToolsShare = '',
    [string]$InboxPath = '',
    [string]$Server = '',
    [string]$DailyAt = '12:30',
    [switch]$Reboot,
    [switch]$Phase2
)

$ErrorActionPreference = 'Stop'
$scriptDir = Split-Path -Parent $MyInvocation.MyCommand.Definition

function Say([string]$Text, [string]$Color = '') {
    if ($Color -ne '') { Write-Host ("[HWI] " + $Text) -ForegroundColor $Color }
    else { Write-Host ("[HWI] " + $Text) }
}
function Stop-Here([string]$Text) {
    Write-Host ("[HWI] STOP: " + $Text) -ForegroundColor Red
    exit 1
}

# ---- ۰) دسترسی Administrator ------------------------------------------------
$identity = [Security.Principal.WindowsIdentity]::GetCurrent()
$principal = New-Object Security.Principal.WindowsPrincipal($identity)
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    Stop-Here 'PowerShell را با Run as administrator باز کنید و همین فرمان را دوباره اجرا کنید.'
}

# ---- ۱) مسیرهای پیش‌فرض -------------------------------------------------------
if ($ToolsShare -eq '') {
    if ($scriptDir.StartsWith('\\')) { $ToolsShare = $scriptDir }
    elseif ($Server -ne '') { $ToolsShare = '\\' + $Server + '\hwi-tools$' }
}
if ($InboxPath -eq '' -and $Server -ne '') { $InboxPath = '\\' + $Server + '\hwi-inbox$' }
if ($ToolsShare -eq '' -or $InboxPath -eq '') {
    Stop-Here 'مسیر اشتراک‌ها مشخص نیست. نمونه:  .\Install-Collector-Win7.ps1 -ToolsShare \\SERVER\hwi-tools$ -InboxPath \\SERVER\hwi-inbox$   یا   -Server SERVER'
}
$ToolsShare = $ToolsShare.TrimEnd('\')
$InboxPath = $InboxPath.TrimEnd('\')
Say ("اشتراک ابزار: " + $ToolsShare)
Say ("پوشهٔ ورودی: " + $InboxPath)

# ---- ۲) فاز ۲: نصب Collector با PowerShell 5.1 ------------------------------
if ($Phase2) {
    if ($PSVersionTable.PSVersion.Major -lt 5) {
        Stop-Here 'هنوز Windows PowerShell 5.1 فعال نشده است؛ ویندوز را ری‌استارت کنید و همین فرمان را دوباره اجرا کنید.'
    }
    $installer = Join-Path $ToolsShare 'Install-HardwareInventory.ps1'
    if (-not (Test-Path -LiteralPath $installer)) {
        Stop-Here ("فایل نصب‌کننده پیدا نشد: " + $installer + " — وجود اشتراک hwi-tools$ و دسترسی خواندن را بررسی کنید.")
    }
    Say ("نصب Collector با PowerShell " + $PSVersionTable.PSVersion.ToString() + " ...")
    & "$env:SystemRoot\System32\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -ExecutionPolicy Bypass -File $installer -ToolsShare $ToolsShare -InboxPath $InboxPath -DailyAt $DailyAt -RunNow
    $code = $LASTEXITCODE
    if ($code -ne 0) {
        Stop-Here ("نصب Collector ناموفق بود (کد " + $code + "). اگر پیام Access is denied بود، عضویت رایانه در گروه HWI-Collectors و ری‌استارت پس از افزودن عضو را بررسی کنید.")
    }
    Say 'تمام شد. Collector نصب شد و یک برداشت همین حالا اجرا شد.' 'Green'
    Say 'در سامانه: موجودی سخت‌افزار ← رایانه‌ها و شناسنامه ← «دریافت و پردازش شناسنامه‌ها».' 'Green'
    exit 0
}

# ---- ۳) فاز ۱: نصب WMF 5.1 در صورت نیاز ------------------------------------
$currentMajor = $PSVersionTable.PSVersion.Major
if ($currentMajor -ge 5) {
    Say ("PowerShell " + $PSVersionTable.PSVersion.ToString() + " از قبل نصب است؛ مرحلهٔ WMF لازم نیست.")
    & "$env:SystemRoot\System32\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -ExecutionPolicy Bypass -File $MyInvocation.MyCommand.Definition -Phase2 -ToolsShare $ToolsShare -InboxPath $InboxPath -DailyAt $DailyAt
    exit $LASTEXITCODE
}

$msuName = 'Win7AndW2K8R2-KB3191566-x64.msu'
$msuCandidates = @(
    (Join-Path $ToolsShare ('WMF51\' + $msuName)),
    (Join-Path $scriptDir ('WMF51\' + $msuName)),
    (Join-Path $scriptDir $msuName)
)
$msuSource = ''
foreach ($candidate in $msuCandidates) {
    if (Test-Path -LiteralPath $candidate) { $msuSource = $candidate; break }
}
if ($msuSource -eq '') {
    Stop-Here ("فایل WMF 5.1 پیدا نشد: " + $msuName + " — آن را در " + $ToolsShare + "\WMF51 قرار دهید (یا با -ToolsShare مسیر درست را بدهید).")
}

Say ("PowerShell فعلی " + $PSVersionTable.PSVersion.ToString() + " است؛ WMF 5.1 نصب می‌شود...")
$localMsu = Join-Path $env:TEMP 'Win7AndW2K8R2-KB3191566-x64.msu'
Copy-Item -LiteralPath $msuSource -Destination $localMsu -Force

$wusaExit = -1

# روش اول: اجرای مستقیم WUSA با توکن Administrator ارتقایافته
$wusa = Join-Path $env:SystemRoot 'System32\wusa.exe'
$proc = Start-Process -FilePath $wusa -ArgumentList ('"' + $localMsu + '" /quiet /norestart') -Wait -PassThru
$wusaExit = $proc.ExitCode
Say ("خروجی WUSA (اجرای مستقیم): " + $wusaExit)

# روش دوم: اگر WUSA در نشست Administrator خطای دسترسی (5) داد، همان کاری که در
# محیط واقعی جواب داد: یک وظیفهٔ موقت SYSTEM که WUSA را اجرا و کد خروج را می‌نویسد.
if ($wusaExit -eq 5 -or $wusaExit -eq -2147024891) {
    Say 'اجرای مستقیم WUSA دسترسی نداشت؛ نصب از طریق وظیفهٔ SYSTEM انجام می‌شود (چند دقیقه طول می‌کشد).' 'Yellow'
    $cmdPath = Join-Path $env:TEMP 'hwi-wmf51.cmd'
    $outPath = Join-Path $env:TEMP 'hwi-wmf51-exit.txt'
    if (Test-Path -LiteralPath $outPath) { Remove-Item -LiteralPath $outPath -Force }
    $cmdLines = @(
        '@echo off',
        ('"' + $wusa + '" "' + $localMsu + '" /quiet /norestart'),
        ('echo WUSA_EXIT=%ERRORLEVEL% > "' + $outPath + '"')
    )
    Set-Content -LiteralPath $cmdPath -Value $cmdLines -Encoding ASCII
    & schtasks.exe /Create /TN 'HWI-WMF51' /TR ('"' + $cmdPath + '"') /SC ONCE /ST 00:00 /RU SYSTEM /RL HIGHEST /F | Out-Null
    & schtasks.exe /Run /TN 'HWI-WMF51' | Out-Null
    $waited = 0
    $done = $false
    while ($waited -lt 2400) {
        Start-Sleep -Seconds 10
        $waited = $waited + 10
        if (Test-Path -LiteralPath $outPath) {
            $line = Get-Content -LiteralPath $outPath -ErrorAction SilentlyContinue | Select-Object -First 1
            if ($line -match 'WUSA_EXIT=(-?\d+)') { $wusaExit = [int]$Matches[1]; $done = $true; break }
        }
    }
    & schtasks.exe /Delete /TN 'HWI-WMF51' /F 2>$null | Out-Null
    if (-not $done) {
        Stop-Here 'مهلت نصب WMF 5.1 (۴۰ دقیقه) تمام شد. لاگ C:\Windows\Logs\CBS\CBS.log را بررسی کنید و همین فرمان را دوباره اجرا کنید.'
    }
    Say ("خروجی WUSA (وظیفهٔ SYSTEM): " + $wusaExit)
}

if ($wusaExit -ne 0 -and $wusaExit -ne 3010) {
    Stop-Here ("نصب WMF 5.1 ناموفق بود (کد " + $wusaExit + "). لاگ C:\Windows\Logs\CBS\CBS.log را بررسی کنید.")
}

# نسخهٔ PowerShell بعد از نصب: اگر هنوز 2.0 است یا خروجی 3010 بود، ری‌استارت لازم است.
$newMajor = $PSVersionTable.PSVersion.Major
$regPath = 'HKLM:\SOFTWARE\Microsoft\PowerShell\3\PowerShellEngine'
if ($wusaExit -eq 0 -and (Test-Path $regPath)) {
    Say 'WMF 5.1 نصب شد؛ Collector در PowerShell 5.1 راه‌اندازی می‌شود...'
    & "$env:SystemRoot\System32\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -ExecutionPolicy Bypass -File $MyInvocation.MyCommand.Definition -Phase2 -ToolsShare $ToolsShare -InboxPath $InboxPath -DailyAt $DailyAt
    exit $LASTEXITCODE
}

if ($Reboot) {
    Say 'ویندوز برای تکمیل نصب WMF 5.1 در ۱۰ ثانیه ری‌استارت می‌شود؛ بعد از بالا آمدن، همین فرمان را دوباره اجرا کنید.' 'Yellow'
    & shutdown.exe /r /t 10 /f /d p:4:1
    exit 3010
}
Say 'WMF 5.1 نصب شد و برای تکمیل کار یک ری‌استارت لازم است.' 'Yellow'
Say 'ویندوز را ری‌استارت کنید و همین فرمان را دوباره اجرا کنید (یا همین فرمان را با -Reboot اجرا کنید تا خودش ری‌استارت کند).' 'Yellow'
exit 3010

# SIG # Begin signature block
# MIIHcgYJKoZIhvcNAQcCoIIHYzCCB18CAQExDzANBglghkgBZQMEAgEFADB5Bgor
# BgEEAYI3AgEEoGswaTA0BgorBgEEAYI3AgEeMCYCAwEAAAQQH8w7YFlLCE63JNLG
# KX7zUQIBAAIBAAIBAAIBAAIBADAxMA0GCWCGSAFlAwQCAQUABCCg7m6N0iBuLmok
# ZLpxIiwAl+gAXS4zoI3npz/P9vrALaCCBEgwggREMIICrKADAgECAhBdznLAWSzk
# pUlsESxbElBtMA0GCSqGSIb3DQEBCwUAMDoxODA2BgNVBAMML1RpY2tldCBIYXJk
# d2FyZSBJbnZlbnRvcnkgSW50ZXJuYWwgQ29kZSBTaWduaW5nMB4XDTI2MTIyNzA5
# MjEwM1oXDTMxMTIyNzA5MzEwM1owOjE4MDYGA1UEAwwvVGlja2V0IEhhcmR3YXJl
# IEludmVudG9yeSBJbnRlcm5hbCBDb2RlIFNpZ25pbmcwggGiMA0GCSqGSIb3DQEB
# AQUAA4IBjwAwggGKAoIBgQDdNa6ag8FyZX/WH+GWA0VkhkFJfSukEFiufhqy6zRm
# nDL2AhZcWXt7yQwXkI/Y8JBHP//LZ7wtOL/WVQudCpzYxq2qSNXDEYX4/DvnI9e5
# PZIztSVdpwXmguqrmMYeajv08CB86iSMz2wsC9MTBBRWd7s4H848SA8oj/8kIOqa
# Pw6s7c0+PzdL92uA7LWEYPWRyN+fNVlvQm2GfT4O9rAMO2cGUiS8WM680DVOyo7p
# M15E4oKHczHONtoT79RI2zlaluUuDGiDHXj12XVl/8QtyP2dFuH6Q89GJUvxeef0
# OxW1dlQQVF4csRWqQn/8WacGnmO0SoicPmFzGY2OWUJxUx64K7oa6DZm8oGXQaxu
# Ee/DtiI30T3TEgC1uzLKKUqW8klswoVPABU6P3us2olohXkVN8IukYajqzcHg2vw
# U72qQcRN15QlI1cGPGoKgnuk4HD9H4i4hksbwN2Hqxz8e1EGrpj8mJoYz7wLFh+4
# Kz5UjT4+EYShImQy/kQFaTkCAwEAAaNGMEQwDgYDVR0PAQH/BAQDAgeAMBMGA1Ud
# JQQMMAoGCCsGAQUFBwMDMB0GA1UdDgQWBBSPEeiskUSTxKMkoNwZOPOGtO7aFjAN
# BgkqhkiG9w0BAQsFAAOCAYEAEwuUz2LNT8EwI9ppPLBEbw34HnC0r1muLDaE37m5
# eQvWXNqOECmKDwSSB1/1kxpIe0fb1d1nYtxFWulEAT+TuWaeYzOEV/q3NAAunEdp
# 9wcTV9EREGxtxK5a+F8elxDbEclw3Vwl/5tQsOB6G3ljd/P5FN21I+kZ5qGU8tSL
# 9E3FVs6b4jOjyi54ujCMeqLgLRXSbSYsaFEEcYyhFecgYXk3y7NIuhHWBgwkls6k
# CZP0M6v3jnZEWDBN64mgoP093AHZ19kljqVJmEF2Z7lwAAs/6lWC/4SUMaHFYPJJ
# qsgj3M/r6J6KtgneAPPM698eE/GC6Jn36hVsm8Bo+gYcJrmbfdqHi5NVG8hVwPD/
# bq2z+ijs3tja0tH/mFL/e2iIekLZ7mofPYkqT3LOpaTE1cwxTSIhj4JWhe7bCPxZ
# 45XLfHYrb8uAPgA75G5J9b47sQ296FPHO7iWt9820TPBvdNtV3V6nfKZ//hjmDg8
# 5q/wdMlPJRgBmdE6UrO2Mu20MYICgDCCAnwCAQEwTjA6MTgwNgYDVQQDDC9UaWNr
# ZXQgSGFyZHdhcmUgSW52ZW50b3J5IEludGVybmFsIENvZGUgU2lnbmluZwIQXc5y
# wFks5KVJbBEsWxJQbTANBglghkgBZQMEAgEFAKCBhDAYBgorBgEEAYI3AgEMMQow
# CKACgAChAoAAMBkGCSqGSIb3DQEJAzEMBgorBgEEAYI3AgEEMBwGCisGAQQBgjcC
# AQsxDjAMBgorBgEEAYI3AgEVMC8GCSqGSIb3DQEJBDEiBCCb84WYDBDzQjgXrZO+
# Ef9Yggebj+1z1qUchASWUx1zqTANBgkqhkiG9w0BAQEFAASCAYCj7nybWpfGvguo
# /VAvsIfbj26ovhu7f0yMegOX2oVdotNcUJq//qqIoF/eh8XJZlS/CjOmJxKbbe3E
# 3NbxbXtqYBxG2ZxvREJDRxEjjGXKG88Ibkd2OL82ocrxeQJE9tj2L7h6mE97LQfQ
# RLCrKCjhPD/N12PGuN5oY6NjBUGc/CaF2zTgdKj9tBDdfNkfMZCOZ7Jbg/faYtYW
# DRGB5K368zFFXqCW1Cdr436y9T6j51n0TXSQy9l7lMFu/RJ3EHnzI5uzWYDew539
# OOqZKGkAvkwvUxgJSuFLIUdCc+zmmPnGLhzur+3XbfO1cslrOAbaDE/T3qefkLwW
# +D+qUYGEZqLeFqkGUVDhIiDo/IdCMKXh+b1fRwkOmZE63iDu5nCO0+op62gytHGu
# D21bN8BsLa6vGzxJM5DDx+x0rwarLyOiv/adzv+myeo8zD/pxfbUWnPcpQ/lK58L
# cXPtQ8LUipt38w7ubiuAilmteiK/dqYth4GnVAAFMOiV5dykL1w=
# SIG # End signature block
