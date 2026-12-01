[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][string]$AgentExe,
    [Parameter(Mandatory=$true)][string]$PublicCertificatePath,
    [string]$Subject = 'CN=Ticket Hardware Inventory Internal Code Signing',
    [string]$Thumbprint,
    [string]$TimestampServer = 'https://timestamp.digicert.com',
    [switch]$NoTimestamp
)
$ErrorActionPreference = 'Stop'
if (-not (Test-Path -LiteralPath $AgentExe -PathType Leaf)) { throw "Agent executable not found: $AgentExe" }
$cert = $null
if (-not [string]::IsNullOrWhiteSpace($Thumbprint)) {
    $normalized = ($Thumbprint -replace '\s','').ToUpperInvariant()
    $cert = Get-Item -LiteralPath "Cert:\LocalMachine\My\$normalized" -ErrorAction Stop
} else {
    $cert = New-SelfSignedCertificate -Type CodeSigningCert -Subject $Subject -CertStoreLocation 'Cert:\LocalMachine\My' -KeyAlgorithm RSA -KeyLength 3072 -HashAlgorithm SHA256 -KeyExportPolicy NonExportable -NotAfter (Get-Date).AddYears(5) -Provider 'Microsoft Software Key Storage Provider'
}
if (-not $cert.HasPrivateKey) { throw 'The LocalMachine certificate has no private key.' }
if ($cert.NotAfter -le (Get-Date).AddDays(30)) { throw 'The code-signing certificate expires in less than 30 days.' }
 $ekuExtension = $cert.Extensions | Where-Object { $_.Oid.Value -eq '2.5.29.37' } | Select-Object -First 1
if (-not $ekuExtension) { throw 'Certificate does not contain an Enhanced Key Usage extension.' }
$eku = New-Object System.Security.Cryptography.X509Certificates.X509EnhancedKeyUsageExtension($ekuExtension,$false)
if (@($eku.EnhancedKeyUsages | Where-Object { $_.Value -eq '1.3.6.1.5.5.7.3.3' }).Count -eq 0) { throw 'Certificate does not contain the Code Signing EKU.' }
$parent = Split-Path -Parent $PublicCertificatePath
if ($parent -and -not (Test-Path -LiteralPath $parent)) { New-Item -ItemType Directory -Path $parent -Force | Out-Null }
Export-Certificate -Cert $cert -FilePath $PublicCertificatePath -Force | Out-Null
Import-Certificate -FilePath $PublicCertificatePath -CertStoreLocation 'Cert:\LocalMachine\Root' | Out-Null
Import-Certificate -FilePath $PublicCertificatePath -CertStoreLocation 'Cert:\LocalMachine\TrustedPublisher' | Out-Null
if (-not $NoTimestamp) {
    $uri = $null
    if (-not [Uri]::TryCreate($TimestampServer,[UriKind]::Absolute,[ref]$uri) -or $uri.Scheme -ne 'https') { throw 'TimestampServer must be an HTTPS RFC3161 endpoint.' }
    $signature = Set-AuthenticodeSignature -FilePath $AgentExe -Certificate $cert -HashAlgorithm SHA256 -TimestampServer $TimestampServer
} else {
    Write-Warning 'No timestamp was applied. Signatures will require re-signing after the certificate expires.'
    $signature = Set-AuthenticodeSignature -FilePath $AgentExe -Certificate $cert -HashAlgorithm SHA256
}
if ($signature.Status -ne 'Valid') { throw "Agent signature validation failed: $($signature.Status) $($signature.StatusMessage)" }
[Environment]::SetEnvironmentVariable('HWI_AGENT_SIGNER_THUMBPRINT',$cert.Thumbprint,'Machine')
Write-Host "Agent signed and verified."
Write-Host "Thumbprint: $($cert.Thumbprint)"
Write-Host "Public certificate: $PublicCertificatePath"
Write-Host 'Distribute only the public CER to endpoints through Group Policy Trusted Root Certification Authorities and Trusted Publishers.'
Write-Host 'Keep the non-exportable private key on the Ticket server; never copy it to clients or commit it to source control.'
