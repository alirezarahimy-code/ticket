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
if ($AdapterEndpoint.Scheme -ne 'https' -or $InventoryEndpoint.Scheme -ne 'https') { throw 'هر دو Endpoint باید HTTPS باشند.' }
if (-not (Test-Path -LiteralPath $CollectorSource -PathType Leaf)) { throw 'فایل Collector پیدا نشد.' }
if (-not (Test-Path -LiteralPath $OcsExecutable -PathType Leaf)) { throw 'فایل اجرایی OCS پیدا نشد.' }

if ([string]::IsNullOrWhiteSpace($TaskTime)) {
    $hostBytes = [Text.Encoding]::UTF8.GetBytes($env:COMPUTERNAME)
    $sha256 = [Security.Cryptography.SHA256]::Create()
    try { $hostHash = $sha256.ComputeHash($hostBytes) } finally { $sha256.Dispose() }
    $minuteOfDay = 60 + ([BitConverter]::ToUInt32($hostHash, 0) % 240)
    $TaskTime = ([TimeSpan]::FromMinutes($minuteOfDay)).ToString('hh\:mm')
}
if ($TaskTime -notmatch '^([01][0-9]|2[0-3]):[0-5][0-9]$') { throw 'TaskTime باید در قالب HH:mm باشد.' }

$root = Join-Path $env:ProgramData 'Ticket-HardwareInventory'
$logs = Join-Path $root 'logs'
New-Item -ItemType Directory -Force -Path $logs | Out-Null
$collector = Join-Path $root 'Collect-OCSInventory.ps1'
$runner = Join-Path $root 'Run-OCSInventory.cmd'
Copy-Item -LiteralPath $CollectorSource -Destination $collector -Force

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
& schtasks.exe /Create /TN $taskName /SC DAILY /ST $TaskTime /RU SYSTEM /RL HIGHEST /TR ('"' + $runner + '"') /F | Out-Null
if ($LASTEXITCODE -ne 0) { throw ('ساخت Scheduled Task ناموفق بود؛ کد خروج: ' + $LASTEXITCODE) }
& schtasks.exe /Run /TN $taskName | Out-Null
Write-Output ('Scheduled Task آماده شد: ' + $taskName + ' / ' + $TaskTime)
