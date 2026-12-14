# One-click setup of the Hardware Inventory module (1.63.13).
#
# What it does, in order:
#   1. Restarts itself with Administrator rights.
#   2. Finds PHP and checks that this folder is version 1.63.13.
#   3. Makes sure the Agent package (HardwareInventory.Agent.exe) exists.
#   4. Saves the API address automatically and enrolls this computer.
#   5. Installs and starts the Agent service on this computer.
#   6. If hosts.txt exists next to this file, deploys the Agent to every
#      computer named there. It asks once for a Windows admin account.
#   7. Runs the readiness check and writes a Persian report.
#
# Run it by double-clicking INSTALL-INVENTORY.cmd. No arguments are needed.

[CmdletBinding()]
param(
    [string]$PhpPath = '',
    [string]$Endpoint = '',
    [string]$HostsFile = '',
    [string]$AdminUser = ''
)

$ErrorActionPreference = 'Stop'
$root = $PSScriptRoot
if ([string]::IsNullOrWhiteSpace($root)) { $root = (Get-Location).Path }

function Say([string]$text) { Write-Host "[Inventory] $text" }
# The window waits for Enter only when a person runs it; automation sets this variable.
function Wait-Close { if (-not $env:INVENTORY_NONINTERACTIVE) { Read-Host 'Press Enter to close this window' | Out-Null } }
function Stop-WithMessage([string]$text) {
    Write-Host ''
    Write-Host "STOPPED: $text" -ForegroundColor Red
    Write-Host 'Fix this line and run INSTALL-INVENTORY.cmd again.'
    Write-Host ''
    Wait-Close
    exit 1
}

$identity = [Security.Principal.WindowsIdentity]::GetCurrent()
$principal = [Security.Principal.WindowsPrincipal]::new($identity)
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    Say 'Asking for Administrator rights...'
    Start-Process -FilePath 'powershell.exe' -Verb RunAs -ArgumentList @(
        '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', "`"$PSCommandPath`""
    ) | Out-Null
    exit
}

$version = ''
$versionFile = Join-Path $root 'VERSION'
if (Test-Path -LiteralPath $versionFile) { $version = ((Get-Content -LiteralPath $versionFile -Raw) -replace '^[\uFEFF\s]+|[\uFEFF\s]+$', '') }
if ($version -ne '1.63.13') {
    Stop-WithMessage "This folder is version '$version'. Install the 1.63.13 update first."
}

$php = ''
foreach ($candidate in @(
    $PhpPath,
    'C:\xampp\php\php.exe',
    'D:\xampp\php\php.exe',
    'C:\php\php.exe',
    'C:\wamp64\bin\php\php*\php.exe',
    'C:\laragon\bin\php\php*\php.exe',
    (Join-Path $root 'php\php.exe')
)) {
    if ([string]::IsNullOrWhiteSpace($candidate)) { continue }
    $match = @(Get-Item -Path $candidate -ErrorAction SilentlyContinue | Where-Object { -not $_.PSIsContainer })
    if ($match.Count -gt 0) { $php = $match[0].FullName; break }
}
if ($php -eq '') {
    $command = Get-Command php.exe -ErrorAction SilentlyContinue
    if ($command) { $php = $command.Source }
}
if ($php -eq '') { Stop-WithMessage 'PHP was not found. Expected C:\xampp\php\php.exe.' }
Say "PHP: $php"

# Active Directory import needs the PHP LDAP extension. Without it the domain list
# cannot be read at all. Turn it on once, keep a backup of php.ini, and say what to restart.
$ldapLoaded = $false
try { $ldapLoaded = [bool](& $php -m 2>$null | Select-String -Pattern '^ldap$' -Quiet) } catch { }
if (-not $ldapLoaded) {
    $iniPath = ''
    foreach ($line in @(& $php --ini 2>$null)) {
        if ($line -match 'Loaded Configuration File:\s*(.+\.ini)\s*$') { $iniPath = $Matches[1]; break }
    }
    if ($iniPath -ne '' -and (Test-Path -LiteralPath $iniPath -PathType Leaf)) {
        $iniText = [IO.File]::ReadAllText($iniPath)
        $newText = [regex]::Replace($iniText, '(?im)^\s*;\s*extension\s*=\s*ldap\s*$', 'extension=ldap')
        if ($newText -eq $iniText) {
            $newText = [regex]::Replace($iniText, '(?im)^\s*extension\s*=\s*php_ldap\.dll\s*$', 'extension=ldap')
        }
        if ($newText -ne $iniText) {
            $backupIni = $iniPath + '.hwi-backup-' + (Get-Date -Format 'yyyyMMdd-HHmmss')
            Copy-Item -LiteralPath $iniPath -Destination $backupIni -Force
            [IO.File]::WriteAllText($iniPath, $newText, [Text.UTF8Encoding]::new($false))
            Say "LDAP turned on in $iniPath (backup kept: $backupIni)."
        }
    }
    $ldapLoaded = $false
    try { $ldapLoaded = [bool](& $php -m 2>$null | Select-String -Pattern '^ldap$' -Quiet) } catch { }
    if ($ldapLoaded) { Say 'LDAP is now on. Restart Apache once in the XAMPP Control Panel.' }
    else { Say 'LDAP is still off. Open php.ini, remove the ; before extension=ldap, save, and restart Apache.' }
}

$agentDir = Join-Path $root 'modules\hardware-inventory\agent'
$publishDir = Join-Path $agentDir 'publish\win-x64'
$agentExe = Join-Path $publishDir 'HardwareInventory.Agent.exe'
$installer = Join-Path $agentDir 'install.ps1'
$prepare = Join-Path $root 'tools\hardware-inventory\Prepare-Agent.php'
$readiness = Join-Path $root 'tools\hardware-inventory\Test-InventoryReadiness.php'
foreach ($needed in @($installer, $prepare, $readiness)) {
    if (-not (Test-Path -LiteralPath $needed -PathType Leaf)) { Stop-WithMessage "Missing file: $needed" }
}

# The Agent program is not inside the update ZIP (too big for GitHub). Take it from
# the file copied next to this script, or from the Agent ZIP, or build it here.
function Use-AgentZip([string]$zipPath) {
    $temp = Join-Path $env:TEMP ('hwi-agent-' + [Guid]::NewGuid().ToString('N'))
    New-Item -ItemType Directory -Force -Path $temp | Out-Null
    try {
        Expand-Archive -LiteralPath $zipPath -DestinationPath $temp -Force
        $found = @(Get-ChildItem -LiteralPath $temp -Filter 'HardwareInventory.Agent.exe' -File -Recurse)
        if ($found.Count -eq 0) { return $false }
        New-Item -ItemType Directory -Force -Path $publishDir | Out-Null
        foreach ($file in @($found[0].Directory.GetFiles())) {
            Copy-Item -LiteralPath $file.FullName -Destination $publishDir -Force
        }
        return $true
    } catch {
        return $false
    } finally {
        Remove-Item -LiteralPath $temp -Recurse -Force -ErrorAction SilentlyContinue
    }
}

# The Agent ZIP always wins: it is the build that was tested with this version.
foreach ($agentZip in @(Get-ChildItem -LiteralPath $root -Filter 'HardwareInventory.Agent-*.zip' -File -ErrorAction SilentlyContinue)) {
    Say "Unpacking the Agent file: $($agentZip.Name)"
    if (Use-AgentZip $agentZip.FullName) { break }
}
if (-not (Test-Path -LiteralPath $agentExe -PathType Leaf)) {
    $sideExe = Join-Path $root 'HardwareInventory.Agent.exe'
    if (Test-Path -LiteralPath $sideExe -PathType Leaf) {
        New-Item -ItemType Directory -Force -Path $publishDir | Out-Null
        Copy-Item -LiteralPath $sideExe -Destination $agentExe -Force
        Say 'Agent program copied from this folder.'
    }
}
if (-not (Test-Path -LiteralPath $agentExe -PathType Leaf)) {
    $dotnet = Get-Command dotnet.exe -ErrorAction SilentlyContinue
    if (-not $dotnet) {
        Stop-WithMessage 'The Agent program is missing. Copy HardwareInventory.Agent.exe (or HardwareInventory.Agent-1.63.13-win-x64.zip) next to INSTALL-INVENTORY.cmd and run it again.'
    }
    Say 'Building the Agent program. This can take a few minutes...'
    & (Join-Path $agentDir 'build-agent.ps1')
    if (-not (Test-Path -LiteralPath $agentExe -PathType Leaf)) { Stop-WithMessage 'The Agent build did not produce HardwareInventory.Agent.exe.' }
}
$agentHash = (Get-FileHash -LiteralPath $agentExe -Algorithm SHA256).Hash.ToLowerInvariant()
Say "Agent package: OK ($($agentHash.Substring(0,12))...)"

function Invoke-Prepare([string[]]$PhpArguments) {
    $output = (& $php $prepare @PhpArguments 2>&1 | Out-String)
    $start = $output.IndexOf('{')
    $end = $output.LastIndexOf('}')
    if ($start -lt 0 -or $end -le $start) { throw "Prepare-Agent returned an unexpected answer: $output" }
    $data = $output.Substring($start, $end - $start + 1) | ConvertFrom-Json
    if (-not $data.ok) { throw [string]$data.error }
    return $data
}

function Invoke-Enroll([string]$HostName, [string]$ApiEndpoint) {
    $arguments = @("--enroll=$HostName")
    if (-not [string]::IsNullOrWhiteSpace($ApiEndpoint)) { $arguments += "--endpoint=$ApiEndpoint" }
    return Invoke-Prepare -PhpArguments $arguments
}

$local = Invoke-Enroll -HostName $env:COMPUTERNAME -ApiEndpoint $Endpoint
$apiEndpoint = [string]$local.endpoint
$apiUri = $null
if (-not [Uri]::TryCreate($apiEndpoint,[UriKind]::Absolute,[ref]$apiUri) -or $apiUri.Scheme -ne [Uri]::UriSchemeHttps) {
    Stop-WithMessage 'The Agent API endpoint must use HTTPS with normal certificate validation. Configure a trusted HTTPS endpoint; HTTP is not supported.'
}
Say "HTTPS API address: $apiEndpoint"

Say 'Installing the Agent service on this computer...'
$secure = ConvertTo-SecureString ([string]$local.token) -AsPlainText -Force
$installArguments = @{
    AgentId               = [string]$local.agent_uuid
    Endpoint              = $apiEndpoint
    PublishPath           = $publishDir
    TokenSecureString     = $secure
    ExpectedPackageSha256 = $agentHash
}
& $installer @installArguments
$secure.Dispose()
$local = $null

$hostsPath = $HostsFile
if ([string]::IsNullOrWhiteSpace($hostsPath)) { $hostsPath = Join-Path $root 'hosts.txt' }
$remoteHosts = @()
if (Test-Path -LiteralPath $hostsPath -PathType Leaf) {
    $remoteHosts = @(Get-Content -LiteralPath $hostsPath |
        ForEach-Object { $_.Trim() } |
        Where-Object { $_ -ne '' -and -not $_.StartsWith('#') -and $_ -ne $env:COMPUTERNAME })
}

if ($remoteHosts.Count -gt 0) {
    Say "$($remoteHosts.Count) other computer(s) found in hosts.txt."
    $user = $AdminUser
    if ([string]::IsNullOrWhiteSpace($user)) { $user = Read-Host 'Windows Administrator user name for those computers' }
    $passwordSecure = Read-Host 'Password for that account (input is hidden)' -AsSecureString
    $bstr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($passwordSecure)
    try { $password = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($bstr) }
    finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr); $passwordSecure.Dispose() }
    $env:ITSM_SCAN_USER = $user
    $env:ITSM_SCAN_PASS = $password
    $deployScript = Join-Path $agentDir 'deploy-via-smb.ps1'
    $deployed = 0
    $failed = @()
    foreach ($hostName in $remoteHosts) {
        try {
            Say "Enrolling $hostName ..."
            $enrolled = Invoke-Enroll -HostName $hostName -ApiEndpoint $apiEndpoint
            $env:ITSM_HWI_TOKEN = [string]$enrolled.token
            $deployArguments = @(
                '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $deployScript,
                '-ComputerName', $hostName,
                '-AgentId', [string]$enrolled.agent_uuid,
                '-Endpoint', $apiEndpoint,
                '-ExpectedPackageSha256', $agentHash
            )
            $deployOutput = (& 'powershell.exe' @deployArguments 2>&1 | Out-String)
            if ($LASTEXITCODE -ne 0) { throw $deployOutput.Trim() }
            $deployed++
            Say "  $hostName : OK"
        } catch {
            $failed += [pscustomobject]@{ hostname = $hostName; reason = $_.Exception.Message }
            Write-Host "  $hostName : FAILED" -ForegroundColor Yellow
        } finally {
            Remove-Item Env:ITSM_HWI_TOKEN -ErrorAction SilentlyContinue
        }
    }
    Remove-Item Env:ITSM_SCAN_USER -ErrorAction SilentlyContinue
    Remove-Item Env:ITSM_SCAN_PASS -ErrorAction SilentlyContinue
    Say "Remote result: $deployed installed, $($failed.Count) failed."
    foreach ($row in $failed) { Write-Host "  $($row.hostname): $($row.reason)" -ForegroundColor Yellow }
}

Say 'Running the readiness check...'
$reportPath = Join-Path $root 'storage\hardware-inventory-readiness.txt'
$report = (& $php $readiness 2>&1 | Out-String)
try { [IO.File]::WriteAllText($reportPath, $report, [Text.UTF8Encoding]::new($true)) } catch { }

$summary = $null
try {
    $jsonOutput = (& $php $readiness --json 2>&1 | Out-String)
    $jsonStart = $jsonOutput.IndexOf('{')
    $jsonEnd = $jsonOutput.LastIndexOf('}')
    if ($jsonStart -ge 0 -and $jsonEnd -gt $jsonStart) {
        $summary = $jsonOutput.Substring($jsonStart, $jsonEnd - $jsonStart + 1) | ConvertFrom-Json
    }
} catch { }

Write-Host ''
Write-Host '================ RESULT ================' -ForegroundColor Cyan
$service = Get-Service -Name 'TicketHardwareInventory' -ErrorAction SilentlyContinue
if ($service) { Write-Host "Agent service on this computer: $($service.Status)" }
else { Write-Host 'Agent service on this computer: NOT INSTALLED' -ForegroundColor Yellow }
if ($summary) {
    Write-Host "Checks: $($summary.checks.Count) total, $($summary.fail) failed, $($summary.warn) warning."
    foreach ($row in @($summary.checks | Where-Object { $_.state -eq 'fail' })) {
        Write-Host "  FAIL: $($row.check)" -ForegroundColor Red
    }
}
Write-Host "Full report: $reportPath"
Write-Host 'Open the Inventory page in the panel. Each computer appears after its first snapshot.'
Write-Host '=======================================' -ForegroundColor Cyan
Write-Host ''
Wait-Close
