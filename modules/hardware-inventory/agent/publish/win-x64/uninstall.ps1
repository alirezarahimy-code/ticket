[CmdletBinding()]
param(
    [string]$ServiceName = "TicketHardwareInventory",
    [string]$InstallPath = "$env:ProgramFiles\TicketHardwareInventory",
    [string]$DataDirectory,
    [switch]$PurgeData
)
$ErrorActionPreference = "Stop"

$identity = [Security.Principal.WindowsIdentity]::GetCurrent()
$principal = [Security.Principal.WindowsPrincipal]::new($identity)
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    throw "Run this uninstaller from an elevated PowerShell session (Run as Administrator)."
}

# If the caller did not explicitly supply a data path, read the exact path used
# by the installed service before deleting its configuration.
if ([string]::IsNullOrWhiteSpace($DataDirectory)) {
    $configPath = Join-Path $InstallPath "appsettings.json"
    if (Test-Path -LiteralPath $configPath -PathType Leaf) {
        try {
            $config = Get-Content -LiteralPath $configPath -Raw | ConvertFrom-Json
            $configuredPath = [string]$config.Inventory.DataDirectory
            if (-not [string]::IsNullOrWhiteSpace($configuredPath)) {
                if (-not [IO.Path]::IsPathRooted($configuredPath)) {
                    throw "Configured Agent DataDirectory is not an absolute path."
                }
                $DataDirectory = $configuredPath
            }
        }
        catch {
            throw "Cannot safely determine the Agent data directory; no files were removed. $($_.Exception.Message)"
        }
    }
}
if ([string]::IsNullOrWhiteSpace($DataDirectory)) {
    $DataDirectory = Join-Path $env:ProgramData "TicketHardwareInventory"
}

$resolvedData = [IO.Path]::GetFullPath($DataDirectory).TrimEnd('\')
$root = [IO.Path]::GetPathRoot($resolvedData).TrimEnd('\')
if ($resolvedData -eq $root -or $resolvedData -eq [IO.Path]::GetFullPath($env:WINDIR).TrimEnd('\')) {
    throw "Refusing to use a drive root or Windows directory as the Agent data directory."
}
$installFull = [IO.Path]::GetFullPath($InstallPath).TrimEnd('\')
if ($resolvedData.Equals($installFull,[StringComparison]::OrdinalIgnoreCase)) {
    throw "Agent DataDirectory must not be the executable installation directory."
}

$service = Get-Service -Name $ServiceName -ErrorAction SilentlyContinue
if ($service) {
    if ($service.Status -ne "Stopped") { Stop-Service -Name $ServiceName -Force }
    $service.WaitForStatus([System.ServiceProcess.ServiceControllerStatus]::Stopped, [TimeSpan]::FromSeconds(30))
    & sc.exe delete $ServiceName | Out-Null
    if ($LASTEXITCODE -ne 0) { throw "Windows could not remove service $ServiceName (sc.exe exit $LASTEXITCODE)." }
    for ($i = 0; $i -lt 30 -and (Get-Service -Name $ServiceName -ErrorAction SilentlyContinue); $i++) {
        Start-Sleep -Seconds 1
    }
    if (Get-Service -Name $ServiceName -ErrorAction SilentlyContinue) {
        throw "Service $ServiceName is pending deletion. Data and installation files were retained."
    }
}

try { Unregister-ScheduledTask -TaskName ("HwiEnsureLldp-" + $ServiceName) -Confirm:$false -ErrorAction Stop } catch { }

if (Test-Path -LiteralPath $InstallPath) {
    Remove-Item -LiteralPath $InstallPath -Recurse -Force
}
if ($PurgeData) {
    if (Test-Path -LiteralPath $resolvedData) {
        $item = Get-Item -LiteralPath $resolvedData -Force
        if (($item.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0) {
            throw "Refusing to purge a reparse-point data directory."
        }
        Remove-Item -LiteralPath $resolvedData -Recurse -Force
    }
    Write-Host "Agent data and encrypted offline outbox removed from $resolvedData."
}
else {
    Write-Host "Agent service removed. Local inventory queue and DPAPI token retained at $resolvedData."
}
