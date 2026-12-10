<#
.SYNOPSIS
  Installs (or updates / removes) the local Hardware Inventory collector on a computer.
  Intended to run as a GPO "Startup" PowerShell script (runs as SYSTEM at every boot), but it
  can also be run by hand from an elevated PowerShell. Safe to run repeatedly.

.EXAMPLE
  powershell -ExecutionPolicy Bypass -File Install-HardwareInventory.ps1 -ToolsShare \\SERVER\hwi-tools$ -InboxPath \\SERVER\hwi-inbox$

.PARAMETER ToolsShare  Read-only share that contains Collect-HardwareInventory.ps1.
.PARAMETER InboxPath   Write-only share where the collector drops its JSON.
.PARAMETER CollectorSha256  Optional SHA-256 (shown in the Ticket page 'Settings and security'). When set, the collector copied from the share is installed only if its hash matches.
.PARAMETER DailyAt     Daily run time (HH:mm). Default 12:30.
.PARAMETER Jitter      Random start delay in seconds written to config.json. Default 300.
.PARAMETER RunNow      Start one collection right after installing.
.PARAMETER Uninstall   Remove the scheduled tasks and the local files.
#>
[CmdletBinding()]
param(
  [string]$ToolsShare = '',
  [string]$InboxPath = '',
  [string]$CollectorSha256 = '',
  [string]$DailyAt = '12:30',
  [int]$Jitter = 300,
  [switch]$RunNow,
  [switch]$Uninstall
)

$ErrorActionPreference = 'Stop'
$programData = $env:ProgramData
if ([string]::IsNullOrWhiteSpace($programData)) { $programData = 'C:\ProgramData' }
$baseDir = [System.IO.Path]::Combine($programData, 'TicketHardwareInventory')
$taskDaily = 'TicketHardwareInventory-Daily'
$taskBoot = 'TicketHardwareInventory-Startup'
$logFile = [System.IO.Path]::Combine($baseDir, 'install.log')

function Write-InstallLog([string]$Message) {
  try {
    if (-not (Test-Path -LiteralPath $baseDir)) { New-Item -ItemType Directory -Path $baseDir -Force | Out-Null }
    Add-Content -LiteralPath $logFile -Value ((Get-Date).ToString('yyyy-MM-dd HH:mm:ss') + ' ' + $Message)
  } catch { }
  Write-Host $Message
}

try {
  if ($Uninstall) {
    foreach ($t in @($taskDaily, $taskBoot)) { & schtasks.exe /Delete /TN $t /F 2>&1 | Out-Null }
    if (Test-Path -LiteralPath $baseDir) { Remove-Item -LiteralPath $baseDir -Recurse -Force }
    Write-Host 'Hardware Inventory collector removed.'
    exit 0
  }
  if (-not $ToolsShare -or -not $InboxPath) { throw 'Both -ToolsShare and -InboxPath are required.' }
  # Both paths end up in a scheduled-task configuration: accept only plain UNC paths (defence against command injection).
  $uncPattern = '^\\\\[A-Za-z0-9._-]+(\\[A-Za-z0-9._$ -]+)+$'
  if ($ToolsShare -notmatch $uncPattern -or $InboxPath -notmatch $uncPattern) { throw 'ToolsShare and InboxPath must be plain UNC paths such as \\SERVER\hwi-tools$.' }
  if ($CollectorSha256 -and $CollectorSha256 -notmatch '^[0-9A-Fa-f]{64}$') { throw 'CollectorSha256 must be 64 hexadecimal characters.' }
  if ($DailyAt -notmatch '^([01]\d|2[0-3]):[0-5]\d$') { throw 'DailyAt must look like 12:30.' }

  if (-not (Test-Path -LiteralPath $baseDir)) { New-Item -ItemType Directory -Path $baseDir -Force | Out-Null }
  # The tasks run this folder's script as SYSTEM, so ordinary users must not be able to change anything in it:
  # only SYSTEM and Administrators (well-known SIDs, language independent) keep access.
  & icacls.exe $baseDir /inheritance:r /grant:r '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F' | Out-Null
  if ($LASTEXITCODE -ne 0) { throw 'Could not restrict permissions on the collector folder.' }
  $source = [System.IO.Path]::Combine($ToolsShare, 'Collect-HardwareInventory.ps1')
  if (-not (Test-Path -LiteralPath $source)) { throw ('Collector not reachable at ' + $source + ' (check the share and its read permission for Domain Computers).') }
  $localScript = [System.IO.Path]::Combine($baseDir, 'Collect-HardwareInventory.ps1')
  $staging = $localScript + '.new'
  Copy-Item -LiteralPath $source -Destination $staging -Force
  if ($CollectorSha256) {
    $sha = [System.Security.Cryptography.SHA256]::Create()
    $stream = [System.IO.File]::OpenRead($staging)
    try { $actual = (($sha.ComputeHash($stream) | ForEach-Object { $_.ToString('x2') }) -join '') } finally { $stream.Dispose() }
    if ($actual -ne $CollectorSha256.ToLowerInvariant()) { Remove-Item -LiteralPath $staging -Force; throw ('Collector hash mismatch (got ' + $actual + '); not installed.') }
  }
  Move-Item -LiteralPath $staging -Destination $localScript -Force

  $config = [ordered]@{ InboxPath = $InboxPath; JitterSeconds = $Jitter }
  [System.IO.File]::WriteAllText(([System.IO.Path]::Combine($baseDir, 'config.json')), (ConvertTo-Json -InputObject $config), (New-Object System.Text.UTF8Encoding($false)))

  $command = 'powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' + $localScript + '"'
  & schtasks.exe /Create /TN $taskDaily /TR $command /SC DAILY /ST $DailyAt /RU SYSTEM /RL HIGHEST /F | Out-Null
  if ($LASTEXITCODE -ne 0) { throw 'schtasks could not create the daily task.' }
  & schtasks.exe /Create /TN $taskBoot /TR $command /SC ONSTART /RU SYSTEM /RL HIGHEST /F | Out-Null
  if ($LASTEXITCODE -ne 0) { throw 'schtasks could not create the startup task.' }
  Write-InstallLog ('Installed collector; daily at ' + $DailyAt + ', inbox ' + $InboxPath)

  if ($RunNow) {
    & schtasks.exe /Run /TN $taskDaily | Out-Null
    Write-InstallLog 'Started one collection now.'
  }
  exit 0
} catch {
  Write-InstallLog ('INSTALL FAILED: ' + $_.Exception.Message)
  exit 1
}
