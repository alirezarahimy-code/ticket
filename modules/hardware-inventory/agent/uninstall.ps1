[CmdletBinding()]
param(
    [string]$ServiceName = "TicketHardwareInventory",
    [string]$InstallPath = "$env:ProgramFiles\TicketHardwareInventory",
    [string]$DataDirectory = "$env:ProgramData\TicketHardwareInventory",
    [switch]$PurgeData
)
$ErrorActionPreference = "Stop"
$identity = [Security.Principal.WindowsIdentity]::GetCurrent()
$principal = [Security.Principal.WindowsPrincipal]::new($identity)
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    throw "Run this uninstaller from an elevated PowerShell session (Run as Administrator)."
}
$service = Get-Service -Name $ServiceName -ErrorAction SilentlyContinue
if ($service) {
    if ($service.Status -ne "Stopped") { Stop-Service -Name $ServiceName -Force }
    $service.WaitForStatus([System.ServiceProcess.ServiceControllerStatus]::Stopped, [TimeSpan]::FromSeconds(30))
    sc.exe delete $ServiceName | Out-Null
    Start-Sleep -Seconds 2
}
if (Test-Path $InstallPath) { Remove-Item -Path $InstallPath -Recurse -Force }
if ($PurgeData -and (Test-Path $DataDirectory)) {
    Remove-Item -Path $DataDirectory -Recurse -Force
    Write-Host "Agent data and encrypted offline outbox removed."
} else {
    Write-Host "Agent service removed. Local inventory queue and DPAPI token retained at $DataDirectory."
}
