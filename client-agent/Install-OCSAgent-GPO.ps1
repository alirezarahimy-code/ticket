#requires -Version 2.0
[CmdletBinding()]
param(
    [string]$AdapterEndpoint = $env:HWI_OCS_ADAPTER_ENDPOINT,
    [string]$InventoryEndpoint = $env:HWI_AGENT_ENDPOINT,
    [string]$CredentialRoot = $env:HWI_OCS_CREDENTIAL_ROOT
)
$ErrorActionPreference = 'Stop'
$scriptRoot = Split-Path -Parent $MyInvocation.MyCommand.Path
$root = Join-Path $env:ProgramData 'Ticket-HardwareInventory'
$logs = Join-Path $root 'logs'
New-Item -ItemType Directory -Force -Path $logs | Out-Null
$log = Join-Path $logs 'gpo-install.log'
function Log([string]$Message) { [IO.File]::AppendAllText($log, '[' + [DateTime]::UtcNow.ToString('s') + 'Z] ' + $Message + [Environment]::NewLine, [Text.Encoding]::UTF8) }

try {
    if ([string]::IsNullOrWhiteSpace($CredentialRoot)) { throw 'متغیر HWI_OCS_CREDENTIAL_ROOT تنظیم نشده است.' }
    if ([string]::IsNullOrWhiteSpace($AdapterEndpoint) -or [string]::IsNullOrWhiteSpace($InventoryEndpoint)) { throw 'Endpointهای OCS و Hardware Inventory تنظیم نشده‌اند.' }
    if (-not $AdapterEndpoint.StartsWith('https://',[StringComparison]::OrdinalIgnoreCase) -or -not $InventoryEndpoint.StartsWith('https://',[StringComparison]::OrdinalIgnoreCase)) { throw 'Endpointها باید HTTPS باشند.' }
    $credentialSource = Join-Path $CredentialRoot ($env:COMPUTERNAME + '.ini')
    if (-not (Test-Path -LiteralPath $credentialSource -PathType Leaf)) {
        Log 'No per-computer credential file; this computer is outside the OCS rollout scope.'
        exit 0
    }

    $is64 = ($env:PROCESSOR_ARCHITECTURE -eq 'AMD64') -or ($env:PROCESSOR_ARCHITEW6432 -eq 'AMD64')
    if ($is64) {
        $setup = Join-Path $scriptRoot 'x64\OCS-NG-Windows-Agent-Setup.exe'
        $ocsExe = Join-Path $env:ProgramFiles 'OCS Inventory Agent\OCSInventory.exe'
    } else {
        $setup = Join-Path $PSScriptRoot 'x86\OCS-NG-Windows-Agent-Setup.exe'
        $ocsExe = Join-Path $env:ProgramFiles 'OCS Inventory Agent\OCSInventory.exe'
    }
    if (-not (Test-Path -LiteralPath $setup -PathType Leaf)) { throw ('نصب‌کننده OCS برای معماری این رایانه پیدا نشد: ' + $setup) }

    $installedVersion = ''
    if (Test-Path -LiteralPath $ocsExe -PathType Leaf) {
        $installedVersion = [Diagnostics.FileVersionInfo]::GetVersionInfo($ocsExe).ProductVersion
    }
    if ($installedVersion -notmatch '^2\.11\.0\.1') {
        Log ('Installing/upgrading official OCS Agent 2.11.0.1; current=' + $installedVersion)
        $install = Start-Process -FilePath $setup -ArgumentList '/S /NOSPLASH /NO_SYSTRAY /NOTAG /NO_SERVICE' -Wait -PassThru -WindowStyle Hidden
        if ($install.ExitCode -ne 0) { throw ('OCS Setup failed with exit code ' + $install.ExitCode) }
        if (-not (Test-Path -LiteralPath $ocsExe -PathType Leaf)) { throw 'OCSInventory.exe پس از نصب پیدا نشد.' }
        $installedVersion = [Diagnostics.FileVersionInfo]::GetVersionInfo($ocsExe).ProductVersion
        if ($installedVersion -notmatch '^2\.11\.0\.1') { throw ('نسخه نصب‌شده OCS مورد انتظار نیست: ' + $installedVersion) }
    }

    $provision = Join-Path $PSScriptRoot 'Provision-OCSCredentials.ps1'
    $configure = Join-Path $PSScriptRoot 'Configure-OCSInventory-Task.ps1'
    $collector = Join-Path $PSScriptRoot 'Collect-OCSInventory.ps1'
    foreach ($file in @($provision,$configure,$collector)) { if (-not (Test-Path -LiteralPath $file -PathType Leaf)) { throw ('فایل لازم پیدا نشد: ' + $file) } }
    $ps = Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
    & $ps -NoProfile -NonInteractive -ExecutionPolicy Bypass -File $provision -SourcePath $credentialSource
    if ($LASTEXITCODE -ne 0) { throw 'Provision اعتبارنامه ناموفق بود.' }
    & $ps -NoProfile -NonInteractive -ExecutionPolicy Bypass -File $configure -CollectorSource $collector -OcsExecutable $ocsExe -AdapterEndpoint $AdapterEndpoint -InventoryEndpoint $InventoryEndpoint
    if ($LASTEXITCODE -ne 0) { throw 'ساخت Scheduled Task ناموفق بود.' }
    Log ('OCS 2.11.0.1 ready; scheduled task configured. Legacy Ticket Agent was not removed.')
} catch {
    Log ('ERROR: ' + $_.Exception.Message)
    throw
}
