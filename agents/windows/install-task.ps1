[CmdletBinding()]
param(
    [Parameter(Mandatory = $false)]
    [string]$AgentExe = (Join-Path $PSScriptRoot "Ticket.HardwareInventory.Agent.exe"),
    [switch]$IncludeDirectorySync
)
$ErrorActionPreference = "Stop"
if (-not (Test-Path -LiteralPath $AgentExe -PathType Leaf)) { throw "Agent executable not found: $AgentExe" }
function Get-ConfiguredValue([string]$Name) {
    foreach ($scope in @("User", "Machine", "Process")) {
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
    foreach ($name in @("TICKET_INVENTORY_DIRECTORY_URL", "TICKET_AD_SERVER", "TICKET_AD_BASE_DN", "TICKET_AD_DOMAIN")) {
        if ([string]::IsNullOrWhiteSpace((Get-ConfiguredValue $name))) { throw "Directory sync requested but $name is not configured." }
    }
}
$identity = [System.Security.Principal.WindowsIdentity]::GetCurrent().Name
$principal = New-ScheduledTaskPrincipal -UserId $identity -LogonType Interactive -RunLevel Highest
$trigger = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(2) -RepetitionInterval (New-TimeSpan -Hours 6) -RepetitionDuration (New-TimeSpan -Days 3650)
$settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -ExecutionTimeLimit (New-TimeSpan -Hours 2) -MultipleInstances IgnoreNew -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
$inventoryAction = New-ScheduledTaskAction -Execute $AgentExe
Register-ScheduledTask -TaskName "Ticket Hardware Inventory" -Description "Collect and upload hardware inventory every six hours." -Action $inventoryAction -Trigger $trigger -Principal $principal -Settings $settings -Force | Out-Null
if ($IncludeDirectorySync) {
    $directoryAction = New-ScheduledTaskAction -Execute $AgentExe -Argument "--sync-ad"
    Register-ScheduledTask -TaskName "Ticket Hardware Inventory - Active Directory" -Description "Synchronize Active Directory computer objects every six hours." -Action $directoryAction -Trigger $trigger -Principal $principal -Settings $settings -Force | Out-Null
}
Write-Host "Scheduled task installed for $identity. It runs every six hours when this user is logged on."
Write-Host "The agent stores pending hardware reports in the current user's LocalAppData outbox."
