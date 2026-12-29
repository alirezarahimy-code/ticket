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

if ($PSVersionTable.PSVersion.Major -lt 5) {
    Bad 'Windows PowerShell 5.1 لازم است؛ روی ویندوز ۷ ابتدا WMF 5.1 را از hwi-tools\WMF51 نصب کنید (wusa Win7AndW2K8R2-KB3191566-x64.msu /quiet /norestart) و پس از ری‌استارت دوباره تلاش کنید.'
}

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
# A line break after ')' ends the condition in PowerShell, so the operator must
# never start a new line; the boolean parts are evaluated one by one instead.
$collectorUriOk = [Uri]::TryCreate($collectorUrl, [UriKind]::Absolute, [ref]$collectorUri)
if (-not $collectorUriOk) {
    Bad 'نشانی دانلود Collector معتبر نیست؛ باید یک نشانی کامل HTTPS باشد.'
}
if ($collectorUri.Scheme -ne [Uri]::UriSchemeHttps) {
    Bad 'نشانی دانلود Collector باید HTTPS باشد.'
}
if ($collectorUri.Host -ine $serverUri.Host) {
    Bad 'نشانی دانلود Collector باید از همان میزبان سامانه باشد.'
}
if ($collectorUri.Port -ne $serverUri.Port) {
    Bad 'نشانی دانلود Collector باید از همان درگاه سامانه باشد.'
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

# Windows 7 / Server 2008 R2 with WMF 5.1 has no ScheduledTasks module, so the
# cmdlets below fail there; fall back to the Task Scheduler COM API.
if (Get-Command Register-ScheduledTask -ErrorAction SilentlyContinue) {
    $existing = Get-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue
    if ($existing) { Unregister-ScheduledTask -TaskName $TaskName -Confirm:$false }
    $action = New-ScheduledTaskAction -Execute $ps -Argument $psArgs
    $trigDaily = New-ScheduledTaskTrigger -Daily -At ([datetime]::Today.AddHours($Hour))
    $trigLogon = New-ScheduledTaskTrigger -AtLogOn
    $principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
    $settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -DontStopIfGoingOnBatteries -AllowStartIfOnBatteries -ExecutionTimeLimit (New-TimeSpan -Minutes 30)
    Register-ScheduledTask -TaskName $TaskName -Action $action -Trigger @($trigDaily, $trigLogon) -Principal $principal -Settings $settings -Description 'Hardware Inventory collector (Ticket)' | Out-Null
} else {
    $svc = New-Object -ComObject 'Schedule.Service'
    $svc.Connect()
    $rootFolder = $svc.GetFolder('')
    try { $rootFolder.DeleteTask($TaskName, 0) } catch { }
    $taskDef = $svc.NewTask(0)
    $taskDef.RegistrationInfo.Description = 'Hardware Inventory collector (Ticket)'
    $taskDef.Principal.UserId = 'SYSTEM'
    $taskDef.Principal.LogonType = 5
    $taskDef.Principal.RunLevel = 1
    $taskDef.Settings.Enabled = $true
    $taskDef.Settings.StartWhenAvailable = $true
    $taskDef.Settings.DisallowStartIfOnBatteries = $false
    $taskDef.Settings.StopIfGoingOnBatteries = $false
    $taskDef.Settings.ExecutionTimeLimit = 'PT30M'
    $trigDaily = $taskDef.Triggers.Create(2)
    $trigDaily.StartBoundary = ([datetime]::Today.AddHours($Hour)).ToString('yyyy-MM-ddTHH:mm:00', [Globalization.CultureInfo]::InvariantCulture)
    $trigDaily.DaysInterval = 1
    $trigDaily.Enabled = $true
    $trigBoot = $taskDef.Triggers.Create(8)
    $trigBoot.Enabled = $true
    $action = $taskDef.Actions.Create(0)
    $action.Path = $ps
    $action.Arguments = $psArgs
    $rootFolder.RegisterTaskDefinition($TaskName, $taskDef, 6, 'SYSTEM', $null, 5) | Out-Null
}
Say "وظیفهٔ "$TaskName" ثبت شد (روزانه ساعت $Hour + زمان ورود/شروع، با SYSTEM)."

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
if (Get-Command Unregister-ScheduledTask -ErrorAction SilentlyContinue) {
    Say "برای حذف:  Unregister-ScheduledTask -TaskName '$TaskName' -Confirm:`$false"
} else {
    Say "برای حذف:  schtasks.exe /Delete /TN '$TaskName' /F"
}

# SIG # Begin signature block
# MIIHcgYJKoZIhvcNAQcCoIIHYzCCB18CAQExDzANBglghkgBZQMEAgEFADB5Bgor
# BgEEAYI3AgEEoGswaTA0BgorBgEEAYI3AgEeMCYCAwEAAAQQH8w7YFlLCE63JNLG
# KX7zUQIBAAIBAAIBAAIBAAIBADAxMA0GCWCGSAFlAwQCAQUABCAFAukfLD7yrYNu
# qfykH1jt9v1zUN2BGRaxPpFbLD7HjaCCBEgwggREMIICrKADAgECAhBdznLAWSzk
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
# AQsxDjAMBgorBgEEAYI3AgEVMC8GCSqGSIb3DQEJBDEiBCA7Id1ul+TXbX+wlWKb
# DfNe9pMBrO9JGKjLqylv33pO7DANBgkqhkiG9w0BAQEFAASCAYBK3L2W748u4W4Y
# OyNG5HRP2iT0sLdZ7xZv7U8UoBhRdPC1Z/3JfBMu9x97ZctSFtp2Q2SG/5HwX9GL
# 1dpmyD9JNoR5lF0MooBFPzmCFR0yav1nYSGJPZpj+IGFZQo9C9IiMaI2XvEhMHxA
# ZCOQFnbpnoA92b6vqD4I2qPOh8G1rmhifakLSkhpzdqF7nlkx/amrbUKtrGPfo+1
# wE/pKJ/AY5P1rJ3f+G6JpU+o7huph9Eqbf56ssSw2bCqpb2hy7T5iUvkXzbR6ovV
# O0xCRNhdbCF5URtzkOEW5TqkqwIwX44TCXK8R82bsvQeDsjDTnRG7byPdmO8jypW
# +gzuqv1VI66630R/wjxfmY81rIxdYEd6tf2ifwepBH4H0y+nZBsKsds2tO3JyWPB
# TqA01zXGUisLOyYZzkCpPTJoCT2YTZUXLF8pGowdcl4rmygKaD28V6n4Ar3R5WTg
# 3IA4Ve/yQqGDmc2BjD2ABdujZrMdV8dYhL3Cg1VH8eA5GDdIRWs=
# SIG # End signature block
