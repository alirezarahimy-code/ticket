[CmdletBinding()]
param(
    [switch]$IncludeDirectorySync,
    [string]$ServiceAccount
)
$ErrorActionPreference = "Stop"
$AgentExe = Join-Path $PSScriptRoot "Ticket.HardwareInventory.Agent.exe"
$RunnerScript = Join-Path $PSScriptRoot "run-agent.ps1"
if (-not (Test-Path -LiteralPath $AgentExe -PathType Leaf)) { throw "Agent executable not found: $AgentExe" }
if (-not (Test-Path -LiteralPath $RunnerScript -PathType Leaf)) { throw "Agent runner script not found: $RunnerScript" }
$UseServiceAccount = -not [string]::IsNullOrWhiteSpace($ServiceAccount)
if ($UseServiceAccount -and ($ServiceAccount -notmatch '^[^\\]+\\[^\\]+\$')) {
    throw "ServiceAccount must be a group Managed Service Account in DOMAIN\name$ format."
}
function Get-ConfiguredValue([string]$Name) {
    $scopes = if ($UseServiceAccount) { @("Machine") } else { @("User", "Machine", "Process") }
    foreach ($scope in $scopes) {
        $value = [Environment]::GetEnvironmentVariable($Name, $scope)
        if (-not [string]::IsNullOrWhiteSpace($value)) { return $value.Trim() }
    }
    return $null
}
$inventoryUrl = Get-ConfiguredValue "TICKET_INVENTORY_URL"
$token = Get-ConfiguredValue "TICKET_INVENTORY_TOKEN"
if ([string]::IsNullOrWhiteSpace($inventoryUrl) -or [string]::IsNullOrWhiteSpace($token)) {
    throw "Configure TICKET_INVENTORY_URL and TICKET_INVENTORY_TOKEN as User or Machine environment variables before installing the task."
}
if ($inventoryUrl -notmatch '^https://') { throw "TICKET_INVENTORY_URL must use HTTPS." }
if ($token -notmatch '^[0-9a-fA-F]{64}$') { throw "TICKET_INVENTORY_TOKEN must be 64 hexadecimal characters." }
if ($IncludeDirectorySync) {
    $directoryUrl = Get-ConfiguredValue "TICKET_INVENTORY_DIRECTORY_URL"
    if ([string]::IsNullOrWhiteSpace($directoryUrl) -or $directoryUrl -notmatch '^https://') {
        throw "TICKET_INVENTORY_DIRECTORY_URL must be configured and use HTTPS."
    }
    foreach ($name in @("TICKET_AD_SERVER", "TICKET_AD_BASE_DN", "TICKET_AD_DOMAIN")) {
        if ([string]::IsNullOrWhiteSpace((Get-ConfiguredValue $name))) { throw "Directory sync requested but $name is not configured." }
    }
}
if ($UseServiceAccount) {
    $identity = $ServiceAccount
    $principal = New-ScheduledTaskPrincipal -UserId $identity -LogonType ServiceAccount -RunLevel Highest
} else {
    $identity = [System.Security.Principal.WindowsIdentity]::GetCurrent().Name
    $principal = New-ScheduledTaskPrincipal -UserId $identity -LogonType Interactive -RunLevel Highest
}
$trigger = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(2) -RepetitionInterval (New-TimeSpan -Hours 6) -RepetitionDuration (New-TimeSpan -Days 3650)
$settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -ExecutionTimeLimit (New-TimeSpan -Hours 2) -MultipleInstances IgnoreNew -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
$powerShellExe = (Get-Command powershell.exe -ErrorAction Stop).Source
$inventoryArguments = "-NoProfile -NonInteractive -ExecutionPolicy Bypass -File `"$RunnerScript`""
$inventoryAction = New-ScheduledTaskAction -Execute $powerShellExe -Argument $inventoryArguments
Register-ScheduledTask -TaskName "Ticket Hardware Inventory" -Description "Collect and upload hardware inventory every six hours." -Action $inventoryAction -Trigger $trigger -Principal $principal -Settings $settings -Force | Out-Null
if ($IncludeDirectorySync) {
    $directoryArguments = "-NoProfile -NonInteractive -ExecutionPolicy Bypass -File `"$RunnerScript`" -SyncDirectory"
    $directoryAction = New-ScheduledTaskAction -Execute $powerShellExe -Argument $directoryArguments
    Register-ScheduledTask -TaskName "Ticket Hardware Inventory - Active Directory" -Description "Synchronize Active Directory computer objects every six hours." -Action $directoryAction -Trigger $trigger -Principal $principal -Settings $settings -Force | Out-Null
}
if ($UseServiceAccount) {
    Write-Host "Scheduled task installed for gMSA $identity. It can run without an interactive user session."
    Write-Host "All TICKET_* configuration values were read from Machine environment scope."
} else {
    Write-Host "Scheduled task installed for $identity. It runs every six hours when this user is logged on."
}
Write-Host "The agent stores pending hardware reports in the current user's LocalAppData outbox."
