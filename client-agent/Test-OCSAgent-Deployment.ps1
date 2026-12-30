#requires -Version 2.0
[CmdletBinding()]
param()
$root = Join-Path $env:ProgramData 'Ticket-HardwareInventory'
$ocsExe = Join-Path $env:ProgramFiles 'OCS Inventory Agent\OCSInventory.exe'
$credential = Join-Path $root 'device-credentials.ini'
$task = 'Ticket OCS Hardware Inventory'
$checks = @()
$checks += [pscustomobject]@{ Check='OCS executable'; Passed=(Test-Path -LiteralPath $ocsExe -PathType Leaf); Detail=$ocsExe }
if (Test-Path -LiteralPath $ocsExe -PathType Leaf) {
    $version = [Diagnostics.FileVersionInfo]::GetVersionInfo($ocsExe).ProductVersion
    $checks += [pscustomobject]@{ Check='OCS version 2.11.0.1'; Passed=($version -match '^2\.11\.0\.1'); Detail=$version }
}
$checks += [pscustomobject]@{ Check='Protected credentials'; Passed=(Test-Path -LiteralPath $credential -PathType Leaf); Detail=$credential }
$taskResult = & schtasks.exe /Query /TN $task 2>&1
$checks += [pscustomobject]@{ Check='Scheduled Task'; Passed=($LASTEXITCODE -eq 0); Detail=($taskResult -join ' ') }
$log = Join-Path $root 'logs\ocs-collector.log'
$checks += [pscustomobject]@{ Check='Collector log exists'; Passed=(Test-Path -LiteralPath $log -PathType Leaf); Detail=$log }
$checks | Format-Table -AutoSize
if (@($checks | Where-Object { -not $_.Passed }).Count -gt 0) { exit 1 }
exit 0
