#requires -Version 2.0
[CmdletBinding()]
param([switch]$PurgeData)
$ErrorActionPreference = 'Stop'
$serviceName = 'TicketHardwareInventory'
$service = Get-Service -Name $serviceName -ErrorAction SilentlyContinue
if ($service) {
    if ($service.Status -ne 'Stopped') { Stop-Service -Name $serviceName -Force -ErrorAction Stop }
    & sc.exe delete $serviceName | Out-Null
    if ($LASTEXITCODE -ne 0) { throw 'حذف سرویس قدیمی TicketHardwareInventory ناموفق بود.' }
}
$installPath = Join-Path $env:ProgramFiles 'TicketHardwareInventory'
if (Test-Path -LiteralPath $installPath) { Remove-Item -LiteralPath $installPath -Recurse -Force }
if ($PurgeData) {
    $dataPath = Join-Path $env:ProgramData 'TicketHardwareInventory'
    if (Test-Path -LiteralPath $dataPath) { Remove-Item -LiteralPath $dataPath -Recurse -Force }
}
Write-Output 'Agent اختصاصی قدیمی Ticket حذف شد. داده‌ها حفظ شدند مگر آنکه -PurgeData مشخص شده باشد.'
