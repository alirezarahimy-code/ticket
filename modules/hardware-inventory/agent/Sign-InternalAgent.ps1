# Offline, explicit operator action. Writes only to a new output directory.
[CmdletBinding()]
param(
    [string]$AgentExe,
    [string]$ManifestPath,
    [string]$OutputDir,
    [string]$ExistingThumbprint,
    [switch]$MachineStore
)
$ErrorActionPreference = 'Stop'
if (!$AgentExe -or !$ManifestPath -or !$OutputDir -or $ExistingThumbprint -notmatch '^[A-Fa-f0-9]{40}$') {
    throw 'Provide AgentExe, ManifestPath, a new OutputDir, and the trusted organizational signing certificate thumbprint.'
}
if (Test-Path -LiteralPath $OutputDir) { throw 'Output directory must not already exist.' }
$source = (Resolve-Path -LiteralPath $AgentExe).Path
$item = Get-Item -LiteralPath $source
if ($item.Length -lt 20MB -or $item.Name -ne 'HardwareInventory.Agent.exe') { throw 'Unexpected Agent executable.' }
$stream = [IO.File]::OpenRead($source)
try { if ($stream.ReadByte() -ne 77 -or $stream.ReadByte() -ne 90) { throw 'Executable is missing the MZ header.' } }
finally { $stream.Dispose() }
$manifest = Get-Content -LiteralPath $ManifestPath -Raw | ConvertFrom-Json
if ((Get-FileHash -LiteralPath $source -Algorithm SHA256).Hash -ne $manifest.exe_sha256) { throw 'Input executable does not match its manifest.' }
$config = Join-Path (Split-Path -Parent $source) 'appsettings.json'
$configEntry = @($manifest.files | Where-Object { $_.name -eq 'appsettings.json' })
$entry = @($manifest.files | Where-Object { $_.name -eq 'HardwareInventory.Agent.exe' })
if ($entry.Count -ne 1 -or $configEntry.Count -ne 1 -or (Get-FileHash -LiteralPath $config -Algorithm SHA256).Hash -ne $configEntry[0].sha256) { throw 'Invalid Agent publish manifest entries.' }
$location = if ($MachineStore) { 'LocalMachine' } else { 'CurrentUser' }
$certificate = Get-Item -LiteralPath "Cert:\$location\My\$ExistingThumbprint"
if (!$certificate.HasPrivateKey -or $certificate.NotBefore -gt (Get-Date) -or $certificate.NotAfter -lt (Get-Date).AddDays(30) -or
    '1.3.6.1.5.5.7.3.3' -notin @($certificate.EnhancedKeyUsageList | ForEach-Object { $_.ObjectId })) {
    throw 'The certificate must have its private key available, the Code Signing EKU, and at least 30 days remaining.'
}
$destination = $ExecutionContext.SessionState.Path.GetUnresolvedProviderPathFromPSPath($OutputDir)
$parent = Split-Path -Parent $destination
$stage = Join-Path $parent ('.hwi-sign-' + [Guid]::NewGuid().ToString('N'))
$null = New-Item -ItemType Directory -Path $stage
try {
    $exe = Join-Path $stage 'HardwareInventory.Agent.exe'
    Copy-Item -LiteralPath $source -Destination $exe
    Copy-Item -LiteralPath $config -Destination $stage
    $null = Set-AuthenticodeSignature -LiteralPath $exe -Certificate $certificate -HashAlgorithm SHA256
    $verified = Get-AuthenticodeSignature -LiteralPath $exe
    if ($verified.Status -ne 'Valid' -or $verified.SignerCertificate.Thumbprint -ne $certificate.Thumbprint) {
        throw 'Windows did not validate the organizational signature. Trust must be provisioned separately by the organization.'
    }
    $digest = (Get-FileHash -LiteralPath $exe -Algorithm SHA256).Hash.ToLowerInvariant()
    $attributes = @{ signed = $true; signer_thumbprint = $certificate.Thumbprint; signer_subject = $certificate.Subject;
        signed_at = [DateTime]::UtcNow.ToString('o'); timestamped = $false; exe_sha256 = $digest }
    foreach ($attribute in $attributes.GetEnumerator()) { $manifest | Add-Member -NotePropertyName $attribute.Key -NotePropertyValue $attribute.Value -Force }
    $entry[0].bytes = (Get-Item -LiteralPath $exe).Length
    $entry[0].sha256 = $digest
    [IO.File]::WriteAllText((Join-Path $stage 'agent-manifest.json'), ($manifest | ConvertTo-Json -Depth 10), [Text.UTF8Encoding]::new($false))
    [IO.File]::WriteAllBytes((Join-Path $stage 'agent-code-signing.cer'), $certificate.Export([Security.Cryptography.X509Certificates.X509ContentType]::Cert))
    [IO.Directory]::Move($stage, $destination)
    @{ok=$true; thumbprint=$certificate.Thumbprint; exe_sha256=$digest; timestamped=$false} | ConvertTo-Json -Compress
} finally {
    if (Test-Path -LiteralPath $stage) { Remove-Item -LiteralPath $stage -Recurse -Force }
}
