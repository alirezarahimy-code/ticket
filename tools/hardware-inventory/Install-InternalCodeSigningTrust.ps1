[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][string]$CertificatePath,
    [Parameter(Mandatory=$true)][string]$ExpectedThumbprint
)
$ErrorActionPreference = 'Stop'
if (-not (Test-Path -LiteralPath $CertificatePath -PathType Leaf)) { throw "Certificate file not found: $CertificatePath" }
$cert = [System.Security.Cryptography.X509Certificates.X509Certificate2]::new($CertificatePath)
$expected = ($ExpectedThumbprint -replace '\s','').ToUpperInvariant()
if ($cert.Thumbprint.ToUpperInvariant() -ne $expected) { throw 'Public certificate thumbprint mismatch; refusing trust installation.' }
if (@($cert.EnhancedKeyUsageList | Where-Object { $_.ObjectId.Value -eq '1.3.6.1.5.5.7.3.3' }).Count -eq 0) { throw 'Certificate does not contain Code Signing EKU.' }
Import-Certificate -FilePath $CertificatePath -CertStoreLocation 'Cert:\LocalMachine\Root' | Out-Null
Import-Certificate -FilePath $CertificatePath -CertStoreLocation 'Cert:\LocalMachine\TrustedPublisher' | Out-Null
Write-Host "Trusted internal Ticket Agent signer: $expected"
