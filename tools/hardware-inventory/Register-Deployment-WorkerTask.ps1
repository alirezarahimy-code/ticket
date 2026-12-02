[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][string]$TicketRoot,
    [Parameter(Mandatory=$true)][string]$PhpPath,
    [string]$TaskName = 'Ticket-HardwareInventory-DeploymentWorker',
    [ValidateRange(1,8)][int]$WorkerCount = 3
)
$ErrorActionPreference = 'Stop'
$root = (Resolve-Path -LiteralPath $TicketRoot).Path
$php = (Resolve-Path -LiteralPath $PhpPath).Path
$worker = Join-Path $root 'tools\run-hardware-inventory-deployment-worker.php'
$agentExe = Join-Path $root 'modules\hardware-inventory\agent\publish\win-x64\HardwareInventory.Agent.exe'
if (-not (Test-Path -LiteralPath $worker -PathType Leaf)) { throw "Worker script not found: $worker" }
if (-not (Test-Path -LiteralPath $agentExe -PathType Leaf)) { throw "Agent executable not found: $agentExe" }

$keyFile = [Environment]::GetEnvironmentVariable('HWI_DEPLOYMENT_ENCRYPTION_KEY_FILE','Machine')
if ([string]::IsNullOrWhiteSpace($keyFile) -or -not (Test-Path -LiteralPath $keyFile -PathType Leaf)) {
    throw 'Set machine environment variable HWI_DEPLOYMENT_ENCRYPTION_KEY_FILE to an ACL-protected Base64 key file before registering the task.'
}
$keyText = [IO.File]::ReadAllText($keyFile).Trim()
try {
    $keyBytes = [Convert]::FromBase64String($keyText)
    if ($keyBytes.Length -ne 32) { throw 'key must be 32 bytes' }
} catch {
    throw 'Deployment encryption key file must contain Base64 for exactly 32 random bytes.'
}

$thumb = [string][Environment]::GetEnvironmentVariable('HWI_AGENT_SIGNER_THUMBPRINT','Machine')
$thumb = ($thumb -replace '\s','').ToUpperInvariant()
if ([string]::IsNullOrWhiteSpace($thumb) -or $thumb -notmatch '^[A-F0-9]{40}$') {
    throw 'Set machine environment variable HWI_AGENT_SIGNER_THUMBPRINT to the trusted code-signing certificate thumbprint.'
}
$agentSignature = Get-AuthenticodeSignature -FilePath $agentExe
if ($agentSignature.Status -ne 'Valid') {
    throw "Agent Authenticode status is $($agentSignature.Status); sign and trust the Agent before starting deployment workers."
}
if ($agentSignature.SignerCertificate.Thumbprint.ToUpperInvariant() -ne $thumb) {
    throw 'Agent signer thumbprint does not match HWI_AGENT_SIGNER_THUMBPRINT.'
}

$action = New-ScheduledTaskAction -Execute $php -Argument ('"{0}" --max-jobs=10 --idle-seconds=2' -f $worker) -WorkingDirectory $root
$trigger = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(1) -RepetitionInterval (New-TimeSpan -Minutes 1)
$principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
$settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -MultipleInstances IgnoreNew -ExecutionTimeLimit ([TimeSpan]::Zero) -RestartCount 3 -RestartInterval (New-TimeSpan -Minutes 1)
for ($i = 1; $i -le $WorkerCount; $i++) {
    if ($WorkerCount -eq 1) { $name = $TaskName }
    else { $name = '{0}-{1:D2}' -f $TaskName,$i }
    Register-ScheduledTask -TaskName $name -Action $action -Trigger $trigger -Principal $principal -Settings $settings -Description 'Resumable background deployment of Ticket Hardware Inventory Windows Agents' -Force | Out-Null
    Write-Host "Registered scheduled task: $name"
}
Write-Host "Registered $WorkerCount independent workers. Each runs as SYSTEM and processes up to 10 queued device jobs per invocation."
Write-Host 'Ensure the key file ACL grants read access only to SYSTEM and the Ticket web-server service identity.'
