[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][string]$TicketRoot,
    [Parameter(Mandatory=$true)][string]$PhpPath,
    [string]$TaskName = 'Ticket-HardwareInventory-DeploymentWorker'
)
$ErrorActionPreference = 'Stop'
$root = (Resolve-Path -LiteralPath $TicketRoot).Path
$php = (Resolve-Path -LiteralPath $PhpPath).Path
$worker = Join-Path $root 'tools\run-hardware-inventory-deployment-worker.php'
if (-not (Test-Path -LiteralPath $worker -PathType Leaf)) { throw "Worker script not found: $worker" }
$keyFile = [Environment]::GetEnvironmentVariable('HWI_DEPLOYMENT_ENCRYPTION_KEY_FILE','Machine')
$thumb = [Environment]::GetEnvironmentVariable('HWI_AGENT_SIGNER_THUMBPRINT','Machine')
if ([string]::IsNullOrWhiteSpace($keyFile) -or -not (Test-Path -LiteralPath $keyFile -PathType Leaf)) {
    throw 'Set machine environment variable HWI_DEPLOYMENT_ENCRYPTION_KEY_FILE to an ACL-protected Base64 key file before registering the task.'
}
if ([string]::IsNullOrWhiteSpace($thumb) -or $thumb -notmatch '^[A-Fa-f0-9]{40}$') {
    throw 'Set machine environment variable HWI_AGENT_SIGNER_THUMBPRINT to the trusted organization code-signing certificate thumbprint.'
}
$key = [IO.File]::ReadAllText($keyFile).Trim()
try {
    $raw = [Convert]::FromBase64String($key)
    if ($raw.Length -ne 32) { throw 'key must be 32 bytes' }
} catch { throw 'Deployment encryption key file must contain Base64 for exactly 32 random bytes.' }
$action = New-ScheduledTaskAction -Execute $php -Argument ('"{0}" --max-jobs=10 --idle-seconds=2' -f $worker) -WorkingDirectory $root
$trigger = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(1) -RepetitionInterval (New-TimeSpan -Minutes 1)
$principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
$settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -MultipleInstances IgnoreNew -ExecutionTimeLimit ([TimeSpan]::Zero) -RestartCount 3 -RestartInterval (New-TimeSpan -Minutes 1)
Register-ScheduledTask -TaskName $TaskName -Action $action -Trigger $trigger -Principal $principal -Settings $settings -Description 'Resumable background deployment of Ticket Hardware Inventory Windows Agents' -Force | Out-Null
Write-Host "Registered scheduled task: $TaskName"
Write-Host "It runs as SYSTEM every minute and processes up to 10 queued device jobs per invocation."
Write-Host "Ensure the key file ACL grants read access only to SYSTEM and the Ticket web-server service identity."
