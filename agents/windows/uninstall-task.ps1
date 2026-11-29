[CmdletBinding()]
param()
$ErrorActionPreference = "Stop"
foreach ($name in @("Ticket Hardware Inventory", "Ticket Hardware Inventory - Active Directory")) {
    $task = Get-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue
    if ($null -ne $task) {
        Unregister-ScheduledTask -TaskName $name -Confirm:$false
        Write-Host "Removed scheduled task: $name"
    }
}
Write-Host "Local pending reports were not deleted."
