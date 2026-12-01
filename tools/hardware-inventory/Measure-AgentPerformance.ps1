[CmdletBinding()]
param(
    [ValidateRange(30,7200)][int]$DurationSeconds = 600,
    [ValidateRange(1,30)][int]$SampleIntervalSeconds = 1,
    [string]$ServiceName = 'TicketHardwareInventory',
    [string]$OutputCsv = "$env:ProgramData\Ticket\Diagnostics\hwi-agent-performance.csv",
    [switch]$RestartService
)
$ErrorActionPreference = 'Stop'
$service = Get-Service -Name $ServiceName -ErrorAction Stop
if ($RestartService) {
    if ($service.Status -eq 'Running') { Restart-Service -Name $ServiceName -Force -ErrorAction Stop }
    else { Start-Service -Name $ServiceName -ErrorAction Stop }
} elseif ($service.Status -ne 'Running') {
    throw "Service $ServiceName is not running. Start it or pass -RestartService."
}
$deadline = (Get-Date).AddSeconds($DurationSeconds)
$cores = [Environment]::ProcessorCount
$samples = [System.Collections.Generic.List[object]]::new()
$previousCpu = $null
$previousTime = $null
$previousPid = 0
while ((Get-Date) -lt $deadline) {
    $serviceInfo = Get-CimInstance Win32_Service -Filter ("Name='{0}'" -f $ServiceName)
    $process = if ($serviceInfo -and [int]$serviceInfo.ProcessId -gt 0) { Get-Process -Id ([int]$serviceInfo.ProcessId) -ErrorAction SilentlyContinue } else { $null }
    if ($process) {
        $now = Get-Date
        $cpu = $process.TotalProcessorTime.TotalSeconds
        $cpuPercent = $null
        if ($previousPid -ne $process.Id) { $previousCpu = $null; $previousTime = $null; $previousPid = $process.Id }
        if ($null -ne $previousCpu -and $null -ne $previousTime) {
            $elapsed = ($now - $previousTime).TotalSeconds
            if ($elapsed -gt 0) { $cpuPercent = [Math]::Round((($cpu - $previousCpu) / $elapsed / $cores) * 100,2) }
        }
        $samples.Add([pscustomobject]@{
            Timestamp = $now.ToString('o')
            ProcessId = $process.Id
            CpuPercent = $cpuPercent
            WorkingSetMB = [Math]::Round($process.WorkingSet64 / 1MB,2)
            PrivateMemoryMB = [Math]::Round($process.PrivateMemorySize64 / 1MB,2)
            Handles = $process.HandleCount
            Threads = $process.Threads.Count
            ReadMB = [Math]::Round($process.IOReadBytes / 1MB,2)
            WriteMB = [Math]::Round($process.IOWriteBytes / 1MB,2)
        })
        $previousCpu = $cpu
        $previousTime = $now
    } else {
        $previousCpu = $null
        $previousTime = $null
        $previousPid = 0
        $samples.Add([pscustomobject]@{Timestamp=(Get-Date).ToString('o');ProcessId=0;CpuPercent=$null;WorkingSetMB=$null;PrivateMemoryMB=$null;Handles=$null;Threads=$null;ReadMB=$null;WriteMB=$null})
    }
    Start-Sleep -Seconds $SampleIntervalSeconds
}
$directory = Split-Path -Parent $OutputCsv
if (-not (Test-Path -LiteralPath $directory)) { New-Item -ItemType Directory -Path $directory -Force | Out-Null }
$samples | Export-Csv -LiteralPath $OutputCsv -NoTypeInformation -Encoding UTF8
$cpuValues = @($samples | Where-Object { $null -ne $_.CpuPercent } | ForEach-Object { [double]$_.CpuPercent } | Sort-Object)
$memoryValues = @($samples | Where-Object { $null -ne $_.WorkingSetMB } | ForEach-Object { [double]$_.WorkingSetMB } | Sort-Object)
$p95Index = if ($cpuValues.Count -gt 0) { [Math]::Min($cpuValues.Count-1,[Math]::Ceiling($cpuValues.Count*0.95)-1) } else { 0 }
$summary = [pscustomobject]@{
    ServiceName=$ServiceName
    DurationSeconds=$DurationSeconds
    SampleIntervalSeconds=$SampleIntervalSeconds
    SampleCount=$samples.Count
    LogicalProcessors=$cores
    AverageCpuPercent=if($cpuValues.Count){[Math]::Round(($cpuValues | Measure-Object -Average).Average,2)}else{$null}
    P95CpuPercent=if($cpuValues.Count){$cpuValues[$p95Index]}else{$null}
    MaxCpuPercent=if($cpuValues.Count){$cpuValues[-1]}else{$null}
    MaxWorkingSetMB=if($memoryValues.Count){$memoryValues[-1]}else{$null}
    OutputCsv=$OutputCsv
}
$summaryPath = [IO.Path]::ChangeExtension($OutputCsv,'.summary.json')
$summary | ConvertTo-Json -Depth 4 | Set-Content -LiteralPath $summaryPath -Encoding UTF8
$summary | Format-List
Write-Host "Performance samples: $OutputCsv"
Write-Host "Summary: $summaryPath"
