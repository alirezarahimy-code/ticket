[CmdletBinding()]
param()
$ErrorActionPreference = 'Stop'
$ServiceName = 'TicketHardwareInventory'
$principal = [Security.Principal.WindowsPrincipal]::new([Security.Principal.WindowsIdentity]::GetCurrent())
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) { throw 'Run this script from an elevated PowerShell session.' }
$service = Get-Service -Name $ServiceName -ErrorAction SilentlyContinue
if ($null -ne $service) {
    if ($service.Status -ne 'Stopped') {
        Stop-Service -Name $ServiceName -Force -ErrorAction Stop
        $service.WaitForStatus('Stopped', [TimeSpan]::FromSeconds(30))
    }
    & sc.exe delete $ServiceName | Out-Null
    if ($LASTEXITCODE -ne 0) { throw "Unable to delete service. sc.exe exit code: $LASTEXITCODE" }
}
$tokenPath = Join-Path $env:ProgramData 'Ticket\HardwareInventory\agent-token.dpapi'
foreach ($path in @($tokenPath, ($tokenPath + '.tmp'))) {
    if (Test-Path -LiteralPath $path -PathType Leaf) { Remove-Item -LiteralPath $path -Force }
}
Write-Host 'Ticket Hardware Inventory service removed (if it was installed).'
Write-Host 'The DPAPI token file was removed. Hardware and AD outboxes were preserved.'
