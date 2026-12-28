# Builds the Windows Agent without requiring a code-signing certificate.
#
#   powershell -ExecutionPolicy Bypass -File build-agent.ps1
#   powershell -ExecutionPolicy Bypass -File build-agent.ps1 -SignThumbprint <40 hex chars>
#
# Output:
#   publish/win-x64/HardwareInventory.Agent.exe     (self-contained, single file)
#   publish/win-x64/agent-manifest.json             (version + SHA-256 of every file)
#
# The manifest records what was built; deployment passes the hash of the executable
# to install.ps1, which verifies the copy on the target before touching the service. Signing is optional and only adds Authenticode
# verification on top.
[CmdletBinding()]
param(
    [string]$Configuration = "Release",
    [string]$Runtime = "win-x64",
    [string]$SignThumbprint = "",
    [switch]$NoManifest
)
$ErrorActionPreference = "Stop"
$root = $PSScriptRoot
$project = Join-Path $root "HardwareInventory.Agent\HardwareInventory.Agent.csproj"
$target = Join-Path $root "publish\$Runtime"

if (-not (Get-Command dotnet -ErrorAction SilentlyContinue)) {
    throw "The .NET SDK (10.0 or newer) is required. Install it from https://dotnet.microsoft.com/download and run this script again."
}
$sdk = (& dotnet --version).Trim()
if ([version]($sdk.Split('-')[0]) -lt [version]"10.0.0") {
    throw "The .NET SDK 10.0 or newer is required; found $sdk."
}

Write-Host "Publishing $Runtime ($Configuration) with SDK $sdk ..."
# No trimming: System.Management resolves WMI types through reflection and breaks
# under PublishTrimmed, which is a silent failure at run time only.
# EnableCompressionInSingleFile keeps the bundle near 34 MB instead of ~79 MB and
# matches the flags used by .github/workflows/hardware-inventory-agent-release.yml,
# so a local build and the released package are the same artifact.
dotnet publish $project -c $Configuration -r $Runtime --self-contained true `
    -p:PublishSingleFile=true -p:IncludeNativeLibrariesForSelfExtract=true `
    -p:EnableCompressionInSingleFile=true `
    -p:PublishTrimmed=false -p:DebugType=None -p:DebugSymbols=false -o $target
if ($LASTEXITCODE -ne 0) { throw "dotnet publish failed with exit code $LASTEXITCODE." }

$exe = Join-Path $target "HardwareInventory.Agent.exe"
if (-not (Test-Path -LiteralPath $exe)) { throw "publish did not produce HardwareInventory.Agent.exe." }
$pdbs = @(Get-ChildItem -LiteralPath $target -Filter *.pdb -Recurse -ErrorAction SilentlyContinue)
if ($pdbs.Count -gt 0) { throw "debug symbols leaked into the publish folder: $($pdbs.Name -join ', ')" }

if (-not [string]::IsNullOrWhiteSpace($SignThumbprint)) {
    $thumb = ($SignThumbprint -replace '\s', '').ToUpperInvariant()
    if ($thumb -notmatch '^[A-F0-9]{40}$') { throw "SignThumbprint must be 40 hexadecimal characters." }
    $cert = Get-ChildItem Cert:\CurrentUser\My, Cert:\LocalMachine\My -ErrorAction SilentlyContinue |
        Where-Object { $_.Thumbprint -eq $thumb -and $_.HasPrivateKey } | Select-Object -First 1
    if (-not $cert) { throw "No code-signing certificate with private key found for thumbprint $thumb." }
    $signtool = Get-Command signtool.exe -ErrorAction SilentlyContinue
    if (-not $signtool) { throw "signtool.exe (Windows SDK) is required to sign the Agent." }
    & $signtool.Source sign /sha1 $thumb /fd SHA256 /tr https://timestamp.digicert.com /td SHA256 $exe | Out-Host
    if ($LASTEXITCODE -ne 0) { throw "signtool failed with exit code $LASTEXITCODE." }
}

$files = @()
foreach ($file in Get-ChildItem -LiteralPath $target -File | Where-Object { $_.Name -ne "agent-manifest.json" }) {
    $files += [ordered]@{
        name   = $file.Name
        bytes  = $file.Length
        sha256 = (Get-FileHash -LiteralPath $file.FullName -Algorithm SHA256).Hash.ToLowerInvariant()
    }
}
$manifestPath = Join-Path $target "agent-manifest.json"
if (-not $NoManifest) {
    $manifest = [ordered]@{
        product     = "Ticket Hardware Inventory Agent"
        version     = "1.63.13"
        runtime     = $Runtime
        built_at    = (Get-Date).ToUniversalTime().ToString("yyyy-MM-ddTHH:mm:ssZ")
        dotnet_sdk  = $sdk
        signed      = (-not [string]::IsNullOrWhiteSpace($SignThumbprint))
        exe_sha256  = ($files | Where-Object { $_.name -eq "HardwareInventory.Agent.exe" }).sha256
        files       = $files
    }
    [IO.File]::WriteAllText($manifestPath, ($manifest | ConvertTo-Json -Depth 5), [Text.UTF8Encoding]::new($false))
    Write-Host "Manifest: $manifestPath"
}

Write-Host ""
Write-Host "Executable : $exe"
Write-Host "SHA-256    : $((Get-FileHash -LiteralPath $exe -Algorithm SHA256).Hash.ToLowerInvariant())"
Write-Host "Next       : copy publish\$Runtime into modules/hardware-inventory/agent/publish/$Runtime and deploy."
