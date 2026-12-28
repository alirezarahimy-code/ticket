# Signs the published Agent with an internal code-signing certificate.
# Reuses the manifest signer certificate when its private key still exists; otherwise
# creates a non-exportable self-signed Code Signing certificate in LocalMachine\My.
# Exports only the public certificate, trusts it on this server for validation,
# updates agent-manifest.json, and refreshes the hash pin in Install-Inventory.ps1.
[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][string]$PublishDir,
    [Parameter(Mandatory=$true)][string]$StorageCertsDir,
    [string]$InstallInventoryPath = '',
    [string]$BackupDir = ''
)
$ErrorActionPreference = 'Stop'
$result = [ordered]@{
    ok = $false; already_signed = $false; thumbprint = ''; exe_sha256 = '';
    certificate = ''; message = ''
}
$stage = ''
try {
    $identity = [Security.Principal.WindowsIdentity]::GetCurrent()
    $isAdmin = (New-Object Security.Principal.WindowsPrincipal($identity)).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
    if (-not $isAdmin) { throw 'Administrator rights are required to create a code-signing certificate and trust it for validation.' }

    $exePath = Join-Path $PublishDir 'HardwareInventory.Agent.exe'
    $manifestPath = Join-Path $PublishDir 'agent-manifest.json'
    $configPath = Join-Path $PublishDir 'appsettings.json'
    foreach ($file in @($exePath, $manifestPath, $configPath)) {
        if (-not (Test-Path -LiteralPath $file -PathType Leaf)) { throw "Missing Agent publish file: $file" }
    }
    $manifest = Get-Content -LiteralPath $manifestPath -Raw | ConvertFrom-Json
    $oldHash = (Get-FileHash -LiteralPath $exePath -Algorithm SHA256).Hash.ToLowerInvariant()
    if ($oldHash -ne ([string]$manifest.exe_sha256).ToLowerInvariant()) {
        throw 'The published Agent executable does not match its manifest; rebuild the package first.'
    }
    if (-not (Test-Path -LiteralPath $StorageCertsDir -PathType Container)) {
        $null = New-Item -ItemType Directory -Path $StorageCertsDir -Force
    }
    $certDir = (Resolve-Path -LiteralPath $StorageCertsDir).Path
    $publicPath = Join-Path $certDir 'agent-code-signing.cer'
    $existingThumb = ([string]$manifest.signer_thumbprint).Trim().ToUpperInvariant()
    $cert = $null
    if ($manifest.signed -eq $true -and $existingThumb -match '^[A-F0-9]{40}$') {
        $candidate = Get-Item -LiteralPath "Cert:\LocalMachine\My\$existingThumb" -ErrorAction SilentlyContinue
        if ($candidate -and $candidate.HasPrivateKey -and (Test-Path -LiteralPath $publicPath)) {
            $cert = $candidate
        }
    }
    if ($cert) {
        $result.ok = $true
        $result.already_signed = $true
        $result.thumbprint = $cert.Thumbprint
        $result.exe_sha256 = $oldHash
        $result.certificate = $publicPath
        $result.message = 'The Agent is already signed with the configured certificate.'
    } else {
        $cert = New-SelfSignedCertificate -Type CodeSigningCert -Subject 'CN=Ticket Hardware Inventory Internal Code Signing' `
            -CertStoreLocation 'Cert:\LocalMachine\My' -KeyAlgorithm RSA -KeyLength 3072 -HashAlgorithm SHA256 `
            -KeyExportPolicy NonExportable -NotAfter (Get-Date).AddYears(5) -Provider 'Microsoft Software Key Storage Provider'
        $stamp = (Get-Date).ToString('yyyyMMdd-HHmmss')
        if (Test-Path -LiteralPath $publicPath) {
            Copy-Item -LiteralPath $publicPath -Destination (Join-Path $certDir "agent-code-signing.$stamp.bak.cer") -Force
        }
        Export-Certificate -Cert $cert -FilePath $publicPath -Type CERT -Force | Out-Null
        $publicCert = New-Object Security.Cryptography.X509Certificates.X509Certificate2($publicPath)
        foreach ($storeName in @('Root', 'TrustedPublisher')) {
            $store = New-Object Security.Cryptography.X509Certificates.X509Store($storeName, 'LocalMachine')
            $store.Open('ReadWrite')
            try {
                if (-not @($store.Certificates | Where-Object { $_.Thumbprint -eq $publicCert.Thumbprint }).Count) {
                    $store.Add($publicCert)
                }
            } finally { $store.Close() }
        }

        $stage = Join-Path ([IO.Path]::GetTempPath()) ('hwi-sign-' + [Guid]::NewGuid().ToString('N'))
        $null = New-Item -ItemType Directory -Path $stage
        $stageExe = Join-Path $stage 'HardwareInventory.Agent.exe'
        Copy-Item -LiteralPath $exePath -Destination $stageExe
        $signature = Set-AuthenticodeSignature -LiteralPath $stageExe -Certificate $cert -HashAlgorithm SHA256
        if ($signature.Status -ne 'Valid') {
            throw "Windows did not accept the signature: $($signature.Status) $($signature.StatusMessage)"
        }
        $verified = Get-AuthenticodeSignature -LiteralPath $stageExe
        if ($verified.Status -ne 'Valid' -or $verified.SignerCertificate.Thumbprint.ToUpperInvariant() -ne $cert.Thumbprint.ToUpperInvariant()) {
            throw 'Signature verification failed after signing.'
        }
        $newHash = (Get-FileHash -LiteralPath $stageExe -Algorithm SHA256).Hash.ToLowerInvariant()
        $newSize = (Get-Item -LiteralPath $stageExe).Length
        $manifest | Add-Member -NotePropertyName signed -NotePropertyValue $true -Force
        $manifest | Add-Member -NotePropertyName signer_thumbprint -NotePropertyValue $cert.Thumbprint -Force
        $manifest | Add-Member -NotePropertyName signer_subject -NotePropertyValue $cert.Subject -Force
        $manifest | Add-Member -NotePropertyName signed_at -NotePropertyValue ([DateTime]::UtcNow.ToString('o')) -Force
        $manifest | Add-Member -NotePropertyName timestamped -NotePropertyValue $false -Force
        $manifest | Add-Member -NotePropertyName exe_sha256 -NotePropertyValue $newHash -Force
        $found = $false
        foreach ($entry in @($manifest.files)) {
            if ($entry.name -eq 'HardwareInventory.Agent.exe') {
                $entry.bytes = $newSize
                $entry.sha256 = $newHash
                $found = $true
            }
        }
        if (-not $found) { throw 'agent-manifest.json has no HardwareInventory.Agent.exe entry.' }
        if ($BackupDir) {
            $backupStamp = Join-Path $BackupDir $stamp
            $null = New-Item -ItemType Directory -Path $backupStamp -Force
            Copy-Item -LiteralPath $exePath -Destination (Join-Path $backupStamp 'HardwareInventory.Agent.exe') -Force
            Copy-Item -LiteralPath $manifestPath -Destination (Join-Path $backupStamp 'agent-manifest.json') -Force
        }
        Copy-Item -LiteralPath $stageExe -Destination $exePath -Force
        [IO.File]::WriteAllText($manifestPath, ($manifest | ConvertTo-Json -Depth 10), [Text.UTF8Encoding]::new($false))
        if ($InstallInventoryPath -and (Test-Path -LiteralPath $InstallInventoryPath -PathType Leaf)) {
            $text = [IO.File]::ReadAllText($InstallInventoryPath)
            if ($text.IndexOf($oldHash, [StringComparison]::OrdinalIgnoreCase) -lt 0) {
                throw 'Install-Inventory.ps1 does not contain the previous Agent hash; refusing to leave a stale pin.'
            }
            $updated = [regex]::Replace($text, [regex]::Escape($oldHash), $newHash, [Text.RegularExpressions.RegexOptions]::IgnoreCase)
            $raw = [IO.File]::ReadAllBytes($InstallInventoryPath)
            $hasBom = ($raw.Length -ge 3 -and $raw[0] -eq 0xEF -and $raw[1] -eq 0xBB -and $raw[2] -eq 0xBF)
            [IO.File]::WriteAllText($InstallInventoryPath, $updated, [Text.UTF8Encoding]::new($hasBom))
        }
        $result.ok = $true
        $result.thumbprint = $cert.Thumbprint
        $result.exe_sha256 = $newHash
        $result.certificate = $publicPath
        $result.message = 'Agent signed with the internal code-signing certificate.'
    }
} catch {
    $result.message = $_.Exception.Message
} finally {
    if ($stage -and (Test-Path -LiteralPath $stage)) {
        Remove-Item -LiteralPath $stage -Recurse -Force -ErrorAction SilentlyContinue
    }
}
$result | ConvertTo-Json -Depth 5 -Compress
if (-not $result.ok) { exit 2 }
