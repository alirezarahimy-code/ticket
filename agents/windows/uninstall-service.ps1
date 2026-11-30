[CmdletBinding()]
param()
$ErrorActionPreference = 'Stop'
$ServiceName = 'TicketHardwareInventory'
$principal = [Security.Principal.WindowsPrincipal]::new([Security.Principal.WindowsIdentity]::GetCurrent())
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) { throw 'Run this script from an elevated PowerShell session.' }
$service = Get-Service -Name $ServiceName -ErrorAction SilentlyContinue
if ($null -eq $service) { Write-Host 'Ticket Hardware Inventory service is not installed.'; return }
if ($service.Status -ne 'Stopped') { Stop-Service -Name $ServiceName -Force -ErrorAction Stop; $service.WaitForStatus('Stopped', [TimeSpan]::FromSeconds(30)) }
& sc.exe delete $ServiceName | Out-Null
if ($LASTEXITCODE -ne 0) { throw "Unable to delete service. sc.exe exit code: $LASTEXITCODE" }
Write-Host 'Ticket Hardware Inventory service removed. Local hardware and AD outboxes were preserved.'
