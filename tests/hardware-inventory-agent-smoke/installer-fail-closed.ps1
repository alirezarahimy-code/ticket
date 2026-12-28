$ErrorActionPreference = "Stop"
$repoRoot = (Resolve-Path (Join-Path $PSScriptRoot "../..")).Path
$installer = Join-Path $repoRoot "modules/hardware-inventory/agent/install.ps1"
$tempRoot = Join-Path $env:TEMP ("hwi-installer-failclosed-" + [Guid]::NewGuid().ToString("N"))
$publish = Join-Path $tempRoot "publish"
$existing = Join-Path $tempRoot "existing-install"
New-Item -ItemType Directory -Force -Path $publish, $existing | Out-Null
$trustedWindowsBinary = Join-Path $env:SystemRoot "System32\whoami.exe"
if (-not (Test-Path -LiteralPath $trustedWindowsBinary -PathType Leaf)) { throw "Windows test runner does not provide the signed whoami.exe fixture." }
Copy-Item -LiteralPath $trustedWindowsBinary -Destination (Join-Path $publish "HardwareInventory.Agent.exe") -Force
$fixtureSignature = Get-AuthenticodeSignature -FilePath (Join-Path $publish "HardwareInventory.Agent.exe")
if ($fixtureSignature.Status -ne "Valid") { throw "The signed Windows fixture is not Authenticode-valid: $($fixtureSignature.Status)" }
try {
    try {
        & $installer -AgentId "11111111-2222-4333-8444-555555555555" -Endpoint "https://localhost/api/hardware-inventory.php" -PublishPath $publish -InstallPath $existing -ServiceName "HwiInstallerFailClosedTest"
        throw "Installer unexpectedly accepted an existing installation without appsettings.json."
    }
    catch {
        if ($_.Exception.Message -notmatch "existing Agent installation has no appsettings.json") { throw }
    }
    if (Get-ChildItem -LiteralPath $tempRoot -Directory -Filter "existing.stage.*") { throw "Installer created a stage folder before refusing the unsafe upgrade." }

    # A valid old config without its protected DPAPI token must also fail before
    # prompting for a new token or touching the service.
    $data = Join-Path $tempRoot "agent-data"
    New-Item -ItemType Directory -Force -Path $data | Out-Null
    $config = @{
        Inventory = @{
            AgentId = "11111111-2222-4333-8444-555555555555"
            DataDirectory = $data
            CredentialFile = "agent.token.dpapi"
        }
    } | ConvertTo-Json -Depth 4
    Set-Content -LiteralPath (Join-Path $existing "appsettings.json") -Value $config
    try {
        & $installer -AgentId "11111111-2222-4333-8444-555555555555" -Endpoint "https://localhost/api/hardware-inventory.php" -PublishPath $publish -InstallPath $existing -ServiceName "HwiInstallerFailClosedTest"
        throw "Installer unexpectedly accepted an existing installation without its protected token."
    }
    catch {
        if ($_.Exception.Message -notmatch "no protected token file") { throw }
    }
    if (Get-ChildItem -LiteralPath $tempRoot -Directory -Filter "existing.stage.*") { throw "Installer staged files before refusing the missing token." }

    # A mismatched identity must be rejected even if a token file exists.
    Set-Content -LiteralPath (Join-Path $data "agent.token.dpapi") -Value "protected-token-stub"
    try {
        & $installer -AgentId "22222222-3333-4444-8555-666666666666" -Endpoint "https://localhost/api/hardware-inventory.php" -PublishPath $publish -InstallPath $existing -ServiceName "HwiInstallerFailClosedTest"
        throw "Installer unexpectedly accepted a different AgentId for an existing queue."
    }
    catch {
        if ($_.Exception.Message -notmatch "AgentId mismatch") { throw }
    }
    Write-Host "Installer fail-closed tests passed: missing config, missing protected token and AgentId mismatch are rejected before staging or service changes."
}
finally {
    Remove-Item -LiteralPath $tempRoot -Recurse -Force -ErrorAction SilentlyContinue
}
