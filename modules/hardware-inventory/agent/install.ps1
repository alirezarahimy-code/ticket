[CmdletBinding()]
param([Parameter(Mandatory=$true)][string]$AgentId,[string]$PublishPath=(Join-Path $PSScriptRoot "publish\\win-x64"),[Parameter(Mandatory=$true)][string]$Endpoint,[string]$ServiceName="TicketHardwareInventory",[string]$InstallPath="$env:ProgramFiles\TicketHardwareInventory")
if(-not(Test-Path (Join-Path $PublishPath "HardwareInventory.Agent.exe")) -and (Test-Path (Join-Path $PSScriptRoot "HardwareInventory.Agent.exe"))){$PublishPath=$PSScriptRoot}
$ErrorActionPreference="Stop"
if(-not $Endpoint.StartsWith("https://",[StringComparison]::OrdinalIgnoreCase)){throw "HTTPS endpoint is required."}
if($AgentId -notmatch '^[0-9a-fA-F-]{36}$'){throw "AgentId must be a UUID."}
$ErrorActionPreference="Stop"
$Token=$null
New-Item -ItemType Directory -Force -Path $InstallPath | Out-Null
if(-not(Test-Path (Join-Path $PublishPath "HardwareInventory.Agent.exe"))){throw "Publish output not found at $PublishPath"}
Copy-Item -Path (Join-Path $PublishPath "*") -Destination $InstallPath -Recurse -Force
$exe=Join-Path $InstallPath "HardwareInventory.Agent.exe"
if([string]::IsNullOrWhiteSpace($Token)){
 $secure=Read-Host "Agent token (input hidden)" -AsSecureString
 $bstr=[Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
 try{$Token=[Runtime.InteropServices.Marshal]::PtrToStringBSTR($bstr)}finally{[Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr)}
}
$data=Join-Path $env:ProgramData "TicketHardwareInventory";New-Item -ItemType Directory -Force -Path $data|Out-Null
icacls $data /inheritance:r /grant:r "*S-1-5-18:(OI)(CI)F" "*S-1-5-32-544:(OI)(CI)F" | Out-Null
$entropy=[Text.Encoding]::UTF8.GetBytes("Ticket-Hardware-Inventory:"+$AgentId);$clear=[Text.Encoding]::UTF8.GetBytes($Token)
$protected=[Security.Cryptography.ProtectedData]::Protect($clear,$entropy,[Security.Cryptography.DataProtectionScope]::LocalMachine)
[IO.File]::WriteAllBytes((Join-Path $data "agent.token.dpapi"),$protected);[Array]::Clear($clear,0,$clear.Length)
$config=@{Inventory=@{Endpoint=$Endpoint;AgentId=$AgentId;IntervalMinutes=1440;DataDirectory=$data;CredentialFile="agent.token.dpapi"};Logging=@{LogLevel=@{Default="Information";"Microsoft.Hosting.Lifetime"="Information"}}}|ConvertTo-Json -Depth 6
[IO.File]::WriteAllText((Join-Path $InstallPath "appsettings.json"),$config,[Text.UTF8Encoding]::new($false))
if(Get-Service -Name $ServiceName -ErrorAction SilentlyContinue){Stop-Service -Name $ServiceName -Force;sc.exe delete $ServiceName|Out-Null;Start-Sleep -Seconds 2}
sc.exe create $ServiceName binPath= "`"$exe`"" start= auto DisplayName= "Ticket Hardware Inventory Agent"|Out-Null
sc.exe description $ServiceName "Collects hardware inventory and syncs via offline queue."|Out-Null
Start-Service -Name $ServiceName
Write-Host "Installed. Token protected with machine DPAPI; token is not stored in appsettings."
