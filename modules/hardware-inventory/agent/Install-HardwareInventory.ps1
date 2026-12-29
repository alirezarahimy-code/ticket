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
    foreach ($t in @($taskDaily, $taskBoot)) {
        $prevEap = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
        & schtasks.exe /Delete /TN $t /F 2>$null | Out-Null
        $ErrorActionPreference = $prevEap
    }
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

# SIG # Begin signature block
# MIIHcgYJKoZIhvcNAQcCoIIHYzCCB18CAQExDzANBglghkgBZQMEAgEFADB5Bgor
# BgEEAYI3AgEEoGswaTA0BgorBgEEAYI3AgEeMCYCAwEAAAQQH8w7YFlLCE63JNLG
# KX7zUQIBAAIBAAIBAAIBAAIBADAxMA0GCWCGSAFlAwQCAQUABCAH/bqFUOsKCPb5
# 2/glpz62QLXfhlouZejkgGZfCABzMaCCBEgwggREMIICrKADAgECAhBdznLAWSzk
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
# AQsxDjAMBgorBgEEAYI3AgEVMC8GCSqGSIb3DQEJBDEiBCBEbGXmw5CgC0XPWpwO
# IORaLoJ3L5Ym+P0mznH3VsCq2DANBgkqhkiG9w0BAQEFAASCAYC4DU5s0kENoGyv
# pa6OHE9gl04miR9B1QhrltPtuBU6H+Mgx+54tNY3u/bSU5Fek5nJnHY1sD1cGCKN
# 9eePp2nLcm2yRt7AHR0AjXR8HnkJmnoYxRqvMZwIq8BtXC2kXbkVv6Oe1W4pqn85
# p+QfjU22ST/9Pj+h2jEh5izeM9bZah2Qu6smkApXFBE9DY4OebWW7rg+Jni9g/w4
# 35KkZRws/gwgRY+3Bi28JfgJoRCUsCxd8f4mhH12mLzsQzkCrpKrd70o3RfN0giy
# 41t9Hw8y/R4icDX1HY/1eWvLzB1PuS6ZgOUt13HwPAdssNRDPGCDZ0D+XUsitMwy
# Y0XyQUaOuErN8e7IqqcAoLehpFvfpJZWIg5TKB96JJLIyyYLYVXibQ137FE5Lpl/
# kIUs/QLJlNs6K6W8J8b0RmJ1ZGZgy/qIw+di4VY0SuuYOiAoXwLQvhhfMaS2K640
# AZ+3aoqEeWBzo8j8g2ff2sl08RGn3mPWryeC8DbaGF2DTSm78go=
# SIG # End signature block
