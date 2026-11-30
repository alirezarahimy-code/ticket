[CmdletBinding()]
param()
$ErrorActionPreference = 'Stop'
$ServiceName = 'TicketHardwareInventory'
$AgentExe = Join-Path $PSScriptRoot 'Ticket.HardwareInventory.Agent.exe'
$principal = [Security.Principal.WindowsPrincipal]::new([Security.Principal.WindowsIdentity]::GetCurrent())
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) { throw 'Run this script from an elevated PowerShell session.' }
if (-not (Get-Service -Name $ServiceName -ErrorAction SilentlyContinue)) { throw 'Ticket Hardware Inventory service is not installed.' }
if (-not (Test-Path -LiteralPath $AgentExe -PathType Leaf)) { throw "Agent executable not found: $AgentExe" }
$token = [Environment]::GetEnvironmentVariable('TICKET_INVENTORY_TOKEN', 'Machine')
if ([string]::IsNullOrWhiteSpace($token) -or $token -notmatch '^[0-9a-fA-F]{64}
& $AgentExe --protect-token
if ($LASTEXITCODE -ne 0) { throw "Unable to protect the new token. Agent exit code: $LASTEXITCODE." }
[Environment]::SetEnvironmentVariable('TICKET_INVENTORY_TOKEN', $null, 'Machine')
Remove-Item Env:\TICKET_INVENTORY_TOKEN -ErrorAction SilentlyContinue
Restart-Service -Name $ServiceName -Force
Write-Host 'Agent token was DPAPI-protected, the plaintext Machine variable was cleared, and the service was restarted.'
) { throw 'Set the new 64-character token in the Machine TICKET_INVENTORY_TOKEN variable first.' }
$env:TICKET_INVENTORY_TOKEN = $token
& $AgentExe --protect-token
if ($LASTEXITCODE -ne 0) { throw "Unable to protect the new token. Agent exit code: $LASTEXITCODE." }
[Environment]::SetEnvironmentVariable('TICKET_INVENTORY_TOKEN', $null, 'Machine')
Restart-Service -Name $ServiceName -Force
Write-Host 'Agent token was DPAPI-protected, the plaintext Machine variable was cleared, and the service was restarted.'
