[CmdletBinding()]
param(
    [string]$ServiceName = "TicketHardwareInventory",
    [string]$MarkerPath = "$env:ProgramData\TicketHardwareInventory\lldp-restart.marker"
)
$ErrorActionPreference = "SilentlyContinue"

# Installed automatically by install.ps1 and run as SYSTEM by Task Scheduler at
# startup and every 20 minutes. It keeps LLDP capture enabled when adapters come
# up later or when the Data Center Bridging feature was pending a reboot, and it
# restarts the Agent once when LLDP neighbor data becomes available so the real
# switch name, management IP and port are collected without waiting 24 hours or
# any manual action. It never stops the service and never changes credentials.

if (-not (Get-Command -Name Enable-NetLldpAgent -ErrorAction SilentlyContinue)) {
    $dism = Join-Path $env:SystemRoot "System32\dism.exe"
    if (Test-Path -LiteralPath $dism) {
        & $dism /online /enable-feature /FeatureName:DataCenterBridging /All /NoRestart /Quiet 2>&1 | Out-Null
        & $dism /online /add-capability /CapabilityName:Rsat.LLDP.Tools~~~~0.0.1.0 /NoRestart /Quiet 2>&1 | Out-Null
        & $dism /online /enable-feature /FeatureName:RSAT-DataCenterBridging-LLDP-Tools /All /NoRestart /Quiet 2>&1 | Out-Null
    }
}
if (Get-Command -Name Enable-NetLldpAgent -ErrorAction SilentlyContinue) {
    $adapters = @(Get-NetAdapter -Physical -ErrorAction SilentlyContinue | Where-Object { $_.Status -eq "Up" })
    if ($adapters.Count -eq 0) { $adapters = @(Get-NetAdapter -ErrorAction SilentlyContinue | Where-Object { $_.Status -eq "Up" }) }
    foreach ($adapter in $adapters) {
        try { Enable-NetLldpAgent -NetAdapterName $adapter.Name -ErrorAction Stop | Out-Null } catch { }
    }
}
foreach ($ruleName in @("LLDP-In", "LLDP-Out")) {
    if (Get-NetFirewallRule -Name $ruleName -ErrorAction SilentlyContinue) {
        Enable-NetFirewallRule -Name $ruleName -ErrorAction SilentlyContinue
    }
}

$rows = @()
try { $rows = @(Get-CimInstance -Namespace "root/StandardCimv2" -ClassName "MSFT_NetLldpData" -ErrorAction Stop) } catch { $rows = @() }
if ($rows.Count -gt 0) {
    $needsRestart = $true
    if (Test-Path -LiteralPath $MarkerPath) {
        try {
            $age = [DateTime]::UtcNow - (Get-Item -LiteralPath $MarkerPath).LastWriteTimeUtc
            if ($age.TotalHours -lt 20) { $needsRestart = $false }
        } catch { }
    }
    if ($needsRestart) {
        $service = Get-Service -Name $ServiceName -ErrorAction SilentlyContinue
        if ($null -ne $service -and $service.Status -eq "Running") {
            try {
                Restart-Service -Name $ServiceName -Force
                $service.WaitForStatus([System.ServiceProcess.ServiceControllerStatus]::Running, [TimeSpan]::FromSeconds(30))
                $dir = Split-Path -Parent $MarkerPath
                if ($dir -and -not (Test-Path -LiteralPath $dir)) { New-Item -ItemType Directory -Force -Path $dir | Out-Null }
                [IO.File]::WriteAllText($MarkerPath, [DateTime]::UtcNow.ToString("o"))
            } catch { }
        }
    }
}