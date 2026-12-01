param(
    [Parameter(Mandatory=$true)][string]$AgentExe,
    [Parameter(Mandatory=$true)][string]$PfxPath,
    [Parameter(Mandatory=$true)][securestring]$PfxPassword,
    [string]$SignTool = "signtool.exe",
    [string]$TimestampUrl = "http://timestamp.digicert.com",
    [string]$ExpectedSubject
)
$ErrorActionPreference = "Stop"
if(-not (Test-Path -LiteralPath $AgentExe)) { throw "Agent binary not found: $AgentExe" }
if(-not (Test-Path -LiteralPath $PfxPath)) { throw "PFX file not found: $PfxPath" }
if(-not (Get-Command $SignTool -ErrorAction SilentlyContinue)) { throw "signtool.exe not found. Install Windows SDK SignTool." }
$cert = New-Object System.Security.Cryptography.X509Certificates.X509Certificate2(
    $PfxPath, $PfxPassword,
    [System.Security.Cryptography.X509Certificates.X509KeyStorageFlags]::EphemeralKeySet
)
if(-not $cert.HasPrivateKey) { throw "The signing certificate has no private key." }
if($cert.NotBefore -gt (Get-Date) -or $cert.NotAfter -lt (Get-Date)) { throw "The signing certificate is not currently valid." }
if($ExpectedSubject -and $cert.Subject -notlike "*$ExpectedSubject*") { throw "Certificate subject mismatch: $($cert.Subject)" }
if($cert.EnhancedKeyUsageList -and -not ($cert.EnhancedKeyUsageList | Where-Object {$_.ObjectId.Value -eq "1.3.6.1.5.5.7.3.3"})) {
    throw "Certificate does not include Code Signing EKU."
}
# SHA-256 file digest and RFC3161 timestamp. Password is passed through a secure prompt,
# never embedded in source, command-line text, CI logs, or repository files.
$plain = [Runtime.InteropServices.Marshal]::PtrToStringBSTR([Runtime.InteropServices.Marshal]::SecureStringToBSTR($PfxPassword))
try {
    & $SignTool sign /fd SHA256 /f $PfxPath /p $plain /tr $TimestampUrl /td SHA256 $AgentExe
    if($LASTEXITCODE -ne 0) { throw "signtool sign failed with exit code $LASTEXITCODE" }
} finally { $plain = $null }
& $SignTool verify /pa /all /v $AgentExe
if($LASTEXITCODE -ne 0) { throw "Authenticode verification failed." }
$sig = Get-AuthenticodeSignature -FilePath $AgentExe
if($sig.Status -ne "Valid") { throw "Signature status is $($sig.Status)" }
[pscustomobject]@{
    File=(Resolve-Path $AgentExe).Path
    Status=$sig.Status
    Subject=$sig.SignerCertificate.Subject
    Thumbprint=$sig.SignerCertificate.Thumbprint
    NotAfter=$sig.SignerCertificate.NotAfter.ToString("o")
    TimestampStatus=$sig.TimeStamperCertificate.Subject
} | Format-List
