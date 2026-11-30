[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][string]$AgentId,
    [string]$PublishPath=(Join-Path $PSScriptRoot "publish\win-x64"),
    [Parameter(Mandatory=$true)][string]$Endpoint,
    [string]$ServiceName="TicketHardwareInventory",
    [string]$InstallPath="$env:ProgramFiles\TicketHardwareInventory"
)
$ErrorActionPreference = "Stop"

$identity = [Security.Principal.WindowsIdentity]::GetCurrent()
$principal = [Security.Principal.WindowsPrincipal]::new($identity)
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    throw "Run this installer from an elevated PowerShell session (Run as Administrator)."
}
if (-not $Endpoint.StartsWith("https://", [StringComparison]::OrdinalIgnoreCase)) {
    throw "HTTPS endpoint is required."
}
try { [void][Guid]::Parse($AgentId) } catch { throw "AgentId must be a valid UUID." }

$exeName = "HardwareInventory.Agent.exe"
if (-not (Test-Path (Join-Path $PublishPath $exeName)) -and (Test-Path (Join-Path $PSScriptRoot $exeName))) {
    $PublishPath = $PSScriptRoot
}
$sourceExe = Join-Path $PublishPath $exeName
if (-not (Test-Path $sourceExe)) { throw "Publish output not found at $PublishPath" }

$secure = Read-Host "Agent token (input hidden)" -AsSecureString
$bstr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
try { $Token = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($bstr) }
finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr) }
if ([string]::IsNullOrWhiteSpace($Token)) { throw "Agent token cannot be empty." }

$service = Get-Service -Name $ServiceName -ErrorAction SilentlyContinue
if ($service) {
    if ($service.Status -ne "Stopped") { Stop-Service -Name $ServiceName -Force }
    $service.WaitForStatus([System.ServiceProcess.ServiceControllerStatus]::Stopped, [TimeSpan]::FromSeconds(30))
    & sc.exe delete $ServiceName | Out-Null
    if ($LASTEXITCODE -ne 0) { throw "Could not remove the previous Windows service (sc.exe exit $LASTEXITCODE)." }
    Start-Sleep -Seconds 2
}

New-Item -ItemType Directory -Force -Path $InstallPath | Out-Null
Copy-Item -Path (Join-Path $PublishPath "*") -Destination $InstallPath -Recurse -Force
$exe = Join-Path $InstallPath $exeName
$data = Join-Path $env:ProgramData "TicketHardwareInventory"
New-Item -ItemType Directory -Force -Path $data | Out-Null
& icacls $data /inheritance:r /grant:r "*S-1-5-18:(OI)(CI)F" "*S-1-5-32-544:(OI)(CI)F" | Out-Null
if ($LASTEXITCODE -ne 0) { throw "Could not secure the Agent data directory (icacls exit $LASTEXITCODE)." }

$entropy = [Text.Encoding]::UTF8.GetBytes("Ticket-Hardware-Inventory:" + $AgentId)
$clear = [Text.Encoding]::UTF8.GetBytes($Token)
try {
    $protected = [Security.Cryptography.ProtectedData]::Protect($clear, $entropy, [Security.Cryptography.DataProtectionScope]::LocalMachine)
    [IO.File]::WriteAllBytes((Join-Path $data "agent.token.dpapi"), $protected)
}
finally {
    [Array]::Clear($clear, 0, $clear.Length)
    $Token = $null
}

$config = @{
    Inventory = @{
        Endpoint = $Endpoint
        AgentId = $AgentId
        IntervalMinutes = 1440
        MaxQueuedSnapshots = 10000
        DataDirectory = $data
        CredentialFile = "agent.token.dpapi"
    }
    Logging = @{ LogLevel = @{ Default = "Information"; "Microsoft.Hosting.Lifetime" = "Information" } }
} | ConvertTo-Json -Depth 6
[IO.File]::WriteAllText((Join-Path $InstallPath "appsettings.json"), $config, [Text.UTF8Encoding]::new($false))

& sc.exe create $ServiceName binPath= "`"$exe`"" start= auto DisplayName= "Ticket Hardware Inventory Agent" | Out-Null
if ($LASTEXITCODE -ne 0) { throw "Windows service creation failed (sc.exe exit $LASTEXITCODE)." }
& sc.exe description $ServiceName "Collects hardware inventory and syncs via offline queue." | Out-Null
if ($LASTEXITCODE -ne 0) {
    & sc.exe delete $ServiceName | Out-Null
    throw "Could not set Windows service description."
}
try {
    Start-Service -Name $ServiceName
    (Get-Service -Name $ServiceName).WaitForStatus([System.ServiceProcess.ServiceControllerStatus]::Running, [TimeSpan]::FromSeconds(30))
}
catch {
    & sc.exe delete $ServiceName | Out-Null
    throw "Agent service did not start. Check Windows Event Log and configuration. $($_.Exception.Message)"
}
Write-Host "Installed and running. Token protected with machine DPAPI; token is not stored in appsettings."
