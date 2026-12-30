#requires -Version 2.0
[CmdletBinding()]
param([switch]$PurgeData)
$ErrorActionPreference = 'Stop'
$task = 'Ticket OCS Hardware Inventory'
& schtasks.exe /Delete /TN $task /F 2>$null | Out-Null
$uninstallRoots = @(
    'HKLM:\Software\Microsoft\Windows\CurrentVersion\Uninstall\*',
    'HKLM:\Software\Wow6432Node\Microsoft\Windows\CurrentVersion\Uninstall\*'
)
$entry = $null
foreach ($path in $uninstallRoots) {
    $entry = Get-ItemProperty $path -ErrorAction SilentlyContinue | Where-Object { $_.DisplayName -like '*OCS*Inventory*Agent*' } | Select-Object -First 1
    if ($entry) { break }
}
if ($entry -and $entry.UninstallString) {
    $command = [string]$entry.UninstallString
    if ($command -match '^\s*"?([^"]+\.exe)"?\s*(.*)$') {
        $exe = $matches[1]
        $args = $matches[2]
        if ($exe -match 'msiexec\.exe' -and $args -match '\{[0-9A-Fa-f-]{36}\}') {
            $guid = $matches[0]
            $p = Start-Process -FilePath $exe -ArgumentList ('/x ' + $guid + ' /qn /norestart') -Wait -PassThru
        } elseif (Test-Path -LiteralPath $exe -PathType Leaf) {
            $p = Start-Process -FilePath $exe -ArgumentList '/S' -Wait -PassThru
        } else {
            throw 'مسیر Uninstaller ثبت‌شده OCS پیدا نشد؛ حذف خودکار متوقف شد.'
        }
        if ($p.ExitCode -ne 0) { throw ('حذف OCS با کد ' + $p.ExitCode + ' ناموفق بود.') }
    } else {
        throw 'قالب UninstallString شناخته نشد؛ حذف خودکار متوقف شد.'
    }
}
if ($PurgeData) {
    $root = Join-Path $env:ProgramData 'Ticket-HardwareInventory'
    if (Test-Path -LiteralPath $root) { Remove-Item -LiteralPath $root -Recurse -Force }
}
Write-Output 'OCS Agent task and installation removal requested. Data was preserved unless -PurgeData was specified.'
