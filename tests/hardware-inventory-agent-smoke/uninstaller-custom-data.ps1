$ErrorActionPreference = "Stop"
$repoRoot = (Resolve-Path (Join-Path $PSScriptRoot "../..")).Path
$uninstaller = Join-Path $repoRoot "modules/hardware-inventory/agent/uninstall.ps1"
$tempRoot = Join-Path $env:TEMP ("hwi-uninstall-custom-path-" + [Guid]::NewGuid().ToString("N"))
$install = Join-Path $tempRoot "install"
$data = Join-Path $tempRoot "custom-agent-data"
New-Item -ItemType Directory -Force -Path $install, $data | Out-Null
Set-Content -LiteralPath (Join-Path $install "agent.exe") -Value "test"
$config = @{ Inventory = @{ DataDirectory = $data } } | ConvertTo-Json -Depth 4
Set-Content -LiteralPath (Join-Path $install "appsettings.json") -Value $config
Set-Content -LiteralPath (Join-Path $data "queue.sqlite") -Value "preserve-me"
try {
    & $uninstaller -ServiceName ("HwiUninstallNoService-" + [Guid]::NewGuid().ToString("N")) -InstallPath $install
    if (Test-Path -LiteralPath $install) { throw "Uninstaller left its executable directory behind." }
    if (-not (Test-Path -LiteralPath (Join-Path $data "queue.sqlite"))) { throw "Uninstaller deleted custom data without -PurgeData." }

    New-Item -ItemType Directory -Force -Path $install | Out-Null
    Set-Content -LiteralPath (Join-Path $install "appsettings.json") -Value $config
    & $uninstaller -ServiceName ("HwiUninstallPurge-" + [Guid]::NewGuid().ToString("N")) -InstallPath $install -PurgeData
    if (Test-Path -LiteralPath $data) { throw "Uninstaller did not purge the configured custom DataDirectory." }
    Write-Host "Custom DataDirectory uninstall tests passed: preserve by default, purge only when explicitly requested."
}
finally {
    Remove-Item -LiteralPath $tempRoot -Recurse -Force -ErrorAction SilentlyContinue
}
