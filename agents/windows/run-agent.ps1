[CmdletBinding()]
param(
    [switch]$SyncDirectory
)

$ErrorActionPreference = "Stop"
$agentExe = Join-Path $PSScriptRoot "Ticket.HardwareInventory.Agent.exe"
if (-not (Test-Path -LiteralPath $agentExe -PathType Leaf)) {
    throw "Agent executable not found: $agentExe"
}

$logDirectory = Join-Path $env:LOCALAPPDATA "Ticket\HardwareInventory\logs"
New-Item -ItemType Directory -Path $logDirectory -Force | Out-Null
Get-ChildItem -LiteralPath $logDirectory -Filter "*.log" -File -ErrorAction SilentlyContinue |
    Where-Object { $_.LastWriteTime -lt (Get-Date).AddDays(-30) } |
    Remove-Item -Force -ErrorAction SilentlyContinue

$logFile = Join-Path $logDirectory ((Get-Date).ToString("yyyy-MM-dd") + ".log")
"[$(Get-Date -Format o)] Starting inventory run. DirectorySync=$($SyncDirectory.IsPresent)" *>> $logFile

if ($SyncDirectory) {
    & $agentExe --sync-ad *>> $logFile
} else {
    & $agentExe *>> $logFile
}
$exitCode = $LASTEXITCODE
"[$(Get-Date -Format o)] Agent exit code: $exitCode" *>> $logFile
exit $exitCode
