[CmdletBinding()]
param([string]$ServiceAccount = 'LocalSystem')
$ErrorActionPreference = 'Stop'
$ServiceName = 'TicketHardwareInventory'
$DisplayName = 'Ticket Hardware Inventory'
$AgentExe = Join-Path $PSScriptRoot 'Ticket.HardwareInventory.Agent.exe'
if (-not (Test-Path -LiteralPath $AgentExe -PathType Leaf)) { throw "Agent executable not found: $AgentExe" }
$principal = [Security.Principal.WindowsPrincipal]::new([Security.Principal.WindowsIdentity]::GetCurrent())
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) { throw 'Run this installer from an elevated PowerShell session.' }
function Get-MachineValue([string]$Name) { [Environment]::GetEnvironmentVariable($Name, 'Machine') }
$inventoryUrl = Get-MachineValue 'TICKET_INVENTORY_URL'
$token = Get-MachineValue 'TICKET_INVENTORY_TOKEN'
if ([string]::IsNullOrWhiteSpace($inventoryUrl) -or $inventoryUrl -notmatch '^https://') { throw 'Set machine-level TICKET_INVENTORY_URL to an HTTPS endpoint.' }
if ([string]::IsNullOrWhiteSpace($token) -or $token -notmatch '^[0-9a-fA-F]{64}
$adValues = @('TICKET_INVENTORY_DIRECTORY_URL', 'TICKET_AD_SERVER', 'TICKET_AD_DOMAIN', 'TICKET_AD_BASE_DN') | ForEach-Object { Get-MachineValue $_ }
$adConfigured = @($adValues | Where-Object { -not [string]::IsNullOrWhiteSpace($_) }).Count -gt 0
if ($adConfigured) {
    if ($adValues.Where({ [string]::IsNullOrWhiteSpace($_) }).Count -gt 0) { throw 'AD service configuration is partial. Set directory URL, server, domain and base DN at Machine scope.' }
    if ($adValues[0] -notmatch '^https://') { throw 'TICKET_INVENTORY_DIRECTORY_URL must use HTTPS.' }
}
$account = $ServiceAccount.Trim()
if ($account -ne 'LocalSystem') {
    if ($account -notmatch '^[^\\]+\\[^\\]+\$$') { throw 'ServiceAccount must be LocalSystem or a gMSA in DOMAIN\name$ format.' }
    Import-Module ActiveDirectory -ErrorAction Stop
    $gmsaName = ($account -split '\\')[-1].TrimEnd('$')
    if (-not (Test-ADServiceAccount -Identity $gmsaName)) {
        Install-ADServiceAccount -Identity $gmsaName -ErrorAction Stop
        if (-not (Test-ADServiceAccount -Identity $gmsaName)) { throw "The host cannot retrieve the managed password for $account." }
    }
}
if (Get-Service -Name $ServiceName -ErrorAction SilentlyContinue) { throw "Service $ServiceName already exists. Run uninstall-service.ps1 first." }

$dataDirectory = Join-Path $env:ProgramData 'Ticket\HardwareInventory'
New-Item -ItemType Directory -Path $dataDirectory -Force | Out-Null
$directoryAcl = New-Object System.Security.AccessControl.DirectorySecurity
$directoryAcl.SetAccessRuleProtection($true, $false)
$directoryAcl.SetOwner([System.Security.Principal.NTAccount]::new('BUILTIN\Administrators'))
$accessEntries = @(
    [pscustomobject]@{ Identity = 'NT AUTHORITY\SYSTEM'; Rights = [System.Security.AccessControl.FileSystemRights]::FullControl },
    [pscustomobject]@{ Identity = 'BUILTIN\Administrators'; Rights = [System.Security.AccessControl.FileSystemRights]::FullControl }
)
if ($account -ne 'LocalSystem') {
    $accessEntries += [pscustomobject]@{ Identity = $account; Rights = [System.Security.AccessControl.FileSystemRights]::ReadAndExecute }
}
foreach ($entry in $accessEntries) {
    $rule = [System.Security.AccessControl.FileSystemAccessRule]::new(
        $entry.Identity,
        $entry.Rights,
        [System.Security.AccessControl.InheritanceFlags]::ContainerInherit -bor [System.Security.AccessControl.InheritanceFlags]::ObjectInherit,
        [System.Security.AccessControl.PropagationFlags]::None,
        [System.Security.AccessControl.AccessControlType]::Allow
    )
    $directoryAcl.AddAccessRule($rule)
}
Set-Acl -LiteralPath $dataDirectory -AclObject $directoryAcl

$serviceDataDirectory = Join-Path $dataDirectory 'service-data'
New-Item -ItemType Directory -Path $serviceDataDirectory -Force | Out-Null
$serviceDataAcl = New-Object System.Security.AccessControl.DirectorySecurity
$serviceDataAcl.SetAccessRuleProtection($true, $false)
$serviceDataAcl.SetOwner([System.Security.Principal.NTAccount]::new('BUILTIN\Administrators'))
$serviceDataEntries = @(
    [pscustomobject]@{ Identity = 'NT AUTHORITY\SYSTEM'; Rights = [System.Security.AccessControl.FileSystemRights]::FullControl },
    [pscustomobject]@{ Identity = 'BUILTIN\Administrators'; Rights = [System.Security.AccessControl.FileSystemRights]::FullControl }
)
if ($account -ne 'LocalSystem') {
    $serviceDataEntries += [pscustomobject]@{ Identity = $account; Rights = [System.Security.AccessControl.FileSystemRights]::Modify }
}
foreach ($entry in $serviceDataEntries) {
    $rule = [System.Security.AccessControl.FileSystemAccessRule]::new(
        $entry.Identity,
        $entry.Rights,
        [System.Security.AccessControl.InheritanceFlags]::ContainerInherit -bor [System.Security.AccessControl.InheritanceFlags]::ObjectInherit,
        [System.Security.AccessControl.PropagationFlags]::None,
        [System.Security.AccessControl.AccessControlType]::Allow
    )
    $serviceDataAcl.AddAccessRule($rule)
}
Set-Acl -LiteralPath $serviceDataDirectory -AclObject $serviceDataAcl
& $AgentExe --protect-token
if ($LASTEXITCODE -ne 0) { throw "Unable to protect the service token. Agent exit code: $LASTEXITCODE." }
if (-not [System.Diagnostics.EventLog]::SourceExists($DisplayName)) { New-EventLog -LogName Application -Source $DisplayName }
$binaryPath = '"' + $AgentExe + '" --service'
$createArgs = @('create', $ServiceName, 'binPath=', $binaryPath, 'start=', 'auto', 'obj=', $account, 'password=', '')
& sc.exe @createArgs | Out-Null
if ($LASTEXITCODE -ne 0) { throw "Windows service creation failed with sc.exe exit code $LASTEXITCODE." }
& sc.exe description $ServiceName 'Collect hardware inventory and synchronize configured Active Directory scopes.' | Out-Null
if ($LASTEXITCODE -ne 0) { throw 'Unable to set service description.' }
& sc.exe config $ServiceName start= delayed-auto | Out-Null
& sc.exe failure $ServiceName reset= 86400 actions= restart/60000/restart/60000/restart/300000 | Out-Null
& sc.exe failureflag $ServiceName 1 | Out-Null
Start-Service -Name $ServiceName
[Environment]::SetEnvironmentVariable('TICKET_INVENTORY_TOKEN', $null, 'Machine')
Remove-Item Env:\TICKET_INVENTORY_TOKEN -ErrorAction SilentlyContinue
Write-Host "Installed and started $DisplayName as $account."
Write-Host "The plaintext machine token variable was cleared; the service now reads its DPAPI-protected token from $dataDirectory."
Write-Host 'The service reads TICKET_* configuration from Machine environment variables and records operational messages in the Windows Application event log.'
) { throw 'Set machine-level TICKET_INVENTORY_TOKEN to a 64-character hexadecimal agent token.' }
$env:TICKET_INVENTORY_TOKEN = $token
$adValues = @('TICKET_INVENTORY_DIRECTORY_URL', 'TICKET_AD_SERVER', 'TICKET_AD_DOMAIN', 'TICKET_AD_BASE_DN') | ForEach-Object { Get-MachineValue $_ }
$adConfigured = @($adValues | Where-Object { -not [string]::IsNullOrWhiteSpace($_) }).Count -gt 0
if ($adConfigured) {
    if ($adValues.Where({ [string]::IsNullOrWhiteSpace($_) }).Count -gt 0) { throw 'AD service configuration is partial. Set directory URL, server, domain and base DN at Machine scope.' }
    if ($adValues[0] -notmatch '^https://') { throw 'TICKET_INVENTORY_DIRECTORY_URL must use HTTPS.' }
}
$account = $ServiceAccount.Trim()
if ($account -ne 'LocalSystem') {
    if ($account -notmatch '^[^\\]+\\[^\\]+\$$') { throw 'ServiceAccount must be LocalSystem or a gMSA in DOMAIN\name$ format.' }
    Import-Module ActiveDirectory -ErrorAction Stop
    $gmsaName = ($account -split '\\')[-1].TrimEnd('$')
    if (-not (Test-ADServiceAccount -Identity $gmsaName)) {
        Install-ADServiceAccount -Identity $gmsaName -ErrorAction Stop
        if (-not (Test-ADServiceAccount -Identity $gmsaName)) { throw "The host cannot retrieve the managed password for $account." }
    }
}
if (Get-Service -Name $ServiceName -ErrorAction SilentlyContinue) { throw "Service $ServiceName already exists. Run uninstall-service.ps1 first." }

$dataDirectory = Join-Path $env:ProgramData 'Ticket\HardwareInventory'
New-Item -ItemType Directory -Path $dataDirectory -Force | Out-Null
$directoryAcl = New-Object System.Security.AccessControl.DirectorySecurity
$directoryAcl.SetAccessRuleProtection($true, $false)
$directoryAcl.SetOwner([System.Security.Principal.NTAccount]::new('BUILTIN\Administrators'))
$identities = @('NT AUTHORITY\SYSTEM', 'BUILTIN\Administrators', $account) | Select-Object -Unique
foreach ($identity in $identities) {
    $rule = [System.Security.AccessControl.FileSystemAccessRule]::new(
        $identity,
        [System.Security.AccessControl.FileSystemRights]::FullControl,
        [System.Security.AccessControl.InheritanceFlags]::ContainerInherit -bor [System.Security.AccessControl.InheritanceFlags]::ObjectInherit,
        [System.Security.AccessControl.PropagationFlags]::None,
        [System.Security.AccessControl.AccessControlType]::Allow
    )
    $directoryAcl.AddAccessRule($rule)
}
Set-Acl -LiteralPath $dataDirectory -AclObject $directoryAcl
& $AgentExe --protect-token
if ($LASTEXITCODE -ne 0) { throw "Unable to protect the service token. Agent exit code: $LASTEXITCODE." }
if (-not [System.Diagnostics.EventLog]::SourceExists($DisplayName)) { New-EventLog -LogName Application -Source $DisplayName }
$binaryPath = '"' + $AgentExe + '" --service'
$createArgs = @('create', $ServiceName, 'binPath=', $binaryPath, 'start=', 'auto', 'obj=', $account, 'password=', '')
& sc.exe @createArgs | Out-Null
if ($LASTEXITCODE -ne 0) { throw "Windows service creation failed with sc.exe exit code $LASTEXITCODE." }
& sc.exe description $ServiceName 'Collect hardware inventory and synchronize configured Active Directory scopes.' | Out-Null
if ($LASTEXITCODE -ne 0) { throw 'Unable to set service description.' }
& sc.exe config $ServiceName start= delayed-auto | Out-Null
& sc.exe failure $ServiceName reset= 86400 actions= restart/60000/restart/60000/restart/300000 | Out-Null
& sc.exe failureflag $ServiceName 1 | Out-Null
Start-Service -Name $ServiceName
[Environment]::SetEnvironmentVariable('TICKET_INVENTORY_TOKEN', $null, 'Machine')
Write-Host "Installed and started $DisplayName as $account."
Write-Host "The plaintext machine token variable was cleared; the service now reads its DPAPI-protected token from $dataDirectory."
Write-Host 'The service reads TICKET_* configuration from Machine environment variables and records operational messages in the Windows Application event log.'
