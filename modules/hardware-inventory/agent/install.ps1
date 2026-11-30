[CmdletBinding()]
param([Parameter(Mandatory=$true)][string]$AgentId,[Parameter(Mandatory=$true)][string]$Token,[Parameter(Mandatory=$true)][string]$Endpoint,[string]$ServiceName="TicketHardwareInventory",[string]$InstallPath="$env:ProgramFiles\TicketHardwareInventory")
$ErrorActionPreference="Stop"
if(-not $Endpoint.StartsWith("https://",[StringComparison]::OrdinalIgnoreCase)){throw "HTTPS endpoint is required."}
if($AgentId -notmatch '^[0-9a-fA-F-]{36}$'){throw "AgentId must be a UUID."}
$exe=Join-Path $InstallPath "HardwareInventory.Agent.exe";if(-not(Test-Path $exe)){throw "Publish win-x64 agent into $InstallPath before install."}
$data=Join-Path $env:ProgramData "TicketHardwareInventory";New-Item -ItemType Directory -Force -Path $data|Out-Null
$entropy=[Text.Encoding]::UTF8.GetBytes("Ticket-Hardware-Inventory:"+$AgentId);$clear=[Text.Encoding]::UTF8.GetBytes($Token)
$protected=[Security.Cryptography.ProtectedData]::Protect($clear,$entropy,[Security.Cryptography.DataProtectionScope]::LocalMachine)
[IO.File]::WriteAllBytes((Join-Path $data "agent.token.dpapi"),$protected);[Array]::Clear($clear,0,$clear.Length)
$config=@{Inventory=@{Endpoint=$Endpoint;AgentId=$AgentId;IntervalMinutes=1440;DataDirectory=$data;CredentialFile="agent.token.dpapi"};Logging=@{LogLevel=@{Default="Information";"Microsoft.Hosting.Lifetime"="Information"}}}|ConvertTo-Json -Depth 6
[IO.File]::WriteAllText((Join-Path $InstallPath "appsettings.json"),$config,[Text.UTF8Encoding]::new($false))
if(Get-Service -Name $ServiceName -ErrorAction SilentlyContinue){Stop-Service -Name $ServiceName -Force;sc.exe delete $ServiceName|Out-Null;Start-Sleep -Seconds 2}
sc.exe create $ServiceName binPath= "`"$exe`"" start= auto DisplayName= "Ticket Hardware Inventory Agent"|Out-Null
sc.exe description $ServiceName "Collects hardware inventory and syncs via offline queue."|Out-Null
Start-Service -Name $ServiceName
Write-Host "Installed. Token protected with machine DPAPI."
