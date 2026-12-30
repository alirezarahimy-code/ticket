#requires -Version 2.0
[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][string]$CollectorSource,
    [Parameter(Mandatory=$true)][string]$OcsExecutable,
    [Parameter(Mandatory=$true)][uri]$AdapterEndpoint,
    [Parameter(Mandatory=$true)][uri]$InventoryEndpoint,
    [string]$TaskTime = ''
)

$ErrorActionPreference = 'Stop'
if ($AdapterEndpoint.Scheme -ne 'https' -or $InventoryEndpoint.Scheme -ne 'https') {
    throw 'هر دو Endpoint باید HTTPS باشند.'
}
if ([string]::IsNullOrWhiteSpace($TaskTime)) {
    # Stable per-host spread across 01:00-04:59 avoids a 600-client thundering herd.
    $hostBytes = [Text.Encoding]::UTF8.GetBytes($env:COMPUTERNAME)
    $sha256 = [Security.Cryptography.SHA256]::Create()
    try { $hostHash = $sha256.ComputeHash($hostBytes) } finally { $sha256.Dispose() }
    $minuteOfDay = 60 + ([BitConverter]::ToUInt32($hostHash, 0) % 240)
    $TaskTime = ([TimeSpan]::FromMinutes($minuteOfDay)).ToString('hh\\:mm')
}
if ($TaskTime -notmatch '^([01][0-9]|2[0-3]):[0-5][0-9]
if (-not (Test-Path -LiteralPath $CollectorSource -PathType Leaf)) {
    throw 'فایل Collector پیدا نشد.'
}
if (-not (Test-Path -LiteralPath $OcsExecutable -PathType Leaf)) {
    throw 'فایل اجرایی OCS پیدا نشد.'
}

$root = Join-Path $env:ProgramData 'Ticket-HardwareInventory'
$logs = Join-Path $root 'logs'
$collector = Join-Path $root 'Collect-OCSInventory.ps1'
$runner = Join-Path $root 'Run-OCSInventory.cmd'
New-Item -ItemType Directory -Force -Path $logs | Out-Null
Copy-Item -LiteralPath $CollectorSource -Destination $collector -Force

# URLs are configuration, not credentials. Device secrets remain machine-scoped
# environment variables provisioned independently by the domain administrator.
$ps = Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
$log = Join-Path $logs 'collector.log'
$runnerLines = @(
    '@echo off',
    'setlocal',
    '"' + $ps + '" -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' + $collector + '" -OcsExecutable "' + $OcsExecutable + '" -AdapterEndpoint "' + $AdapterEndpoint.AbsoluteUri + '" -InventoryEndpoint "' + $InventoryEndpoint.AbsoluteUri + '" >> "' + $log + '" 2>&1',
    'exit /b %errorlevel%'
)
[IO.File]::WriteAllLines($runner, $runnerLines, [Text.Encoding]::ASCII)

# The deterministic host-specific time spreads a large AD fleet across the quiet window.
$taskName = 'Ticket OCS Hardware Inventory'
$taskAction = '"' + $runner + '"'
& schtasks.exe /Create /TN $taskName /SC DAILY /ST $TaskTime /RU SYSTEM /RL HIGHEST /TR $taskAction /F | Out-Null
if ($LASTEXITCODE -ne 0) {
    throw ('ساخت Scheduled Task ناموفق بود؛ کد خروج: ' + $LASTEXITCODE)
}
Write-Output ('Scheduled Task آماده شد: ' + $taskName + ' / ' + $TaskTime)
) {
    throw 'TaskTime باید در قالب HH:mm باشد.'
}
if (-not (Test-Path -LiteralPath $CollectorSource -PathType Leaf)) {
    throw 'فایل Collector پیدا نشد.'
}
if (-not (Test-Path -LiteralPath $OcsExecutable -PathType Leaf)) {
    throw 'فایل اجرایی OCS پیدا نشد.'
}

$root = Join-Path $env:ProgramData 'Ticket-HardwareInventory'
$logs = Join-Path $root 'logs'
$collector = Join-Path $root 'Collect-OCSInventory.ps1'
$runner = Join-Path $root 'Run-OCSInventory.cmd'
New-Item -ItemType Directory -Force -Path $logs | Out-Null
Copy-Item -LiteralPath $CollectorSource -Destination $collector -Force

# URLs are configuration, not credentials. Device secrets remain machine-scoped
# environment variables provisioned independently by the domain administrator.
$ps = Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
$log = Join-Path $logs 'collector.log'
$runnerLines = @(
    '@echo off',
    'setlocal',
    '"' + $ps + '" -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' + $collector + '" -OcsExecutable "' + $OcsExecutable + '" -AdapterEndpoint "' + $AdapterEndpoint.AbsoluteUri + '" -InventoryEndpoint "' + $InventoryEndpoint.AbsoluteUri + '" >> "' + $log + '" 2>&1',
    'exit /b %errorlevel%'
)
[IO.File]::WriteAllLines($runner, $runnerLines, [Text.Encoding]::ASCII)

$taskName = 'Ticket OCS Hardware Inventory'
$taskAction = '"' + $runner + '"'
& schtasks.exe /Create /TN $taskName /SC DAILY /ST $TaskTime /RU SYSTEM /RL HIGHEST /TR $taskAction /F | Out-Null
if ($LASTEXITCODE -ne 0) {
    throw ('ساخت Scheduled Task ناموفق بود؛ کد خروج: ' + $LASTEXITCODE)
}
Write-Output ('Scheduled Task آماده شد: ' + $taskName + ' / ' + $TaskTime)
