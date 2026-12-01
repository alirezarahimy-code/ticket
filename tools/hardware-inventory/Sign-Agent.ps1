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
$storePath = "Cert:\CurrentUser\My"
$imported = $null
try {
    # Import via SecureString; never put the PFX password in a process argument.
    $imported = Import-PfxCertificate -FilePath $PfxPath -CertStoreLocation $storePath -Password $PfxPassword -ErrorAction Stop
    if(-not $imported) { throw "PFX import returned no certificate." }
    $cert = Get-Item -LiteralPath "$storePath\$($imported.Thumbprint)" -ErrorAction Stop
    if(-not $cert.HasPrivateKey) { throw "The signing certificate has no private key." }
    if($cert.NotBefore -gt (Get-Date) -or $cert.NotAfter -lt (Get-Date)) { throw "The signing certificate is not currently valid." }
    if($ExpectedSubject -and $cert.Subject -notlike "*$ExpectedSubject*") { throw "Certificate subject mismatch: $($cert.Subject)" }
    $eku = $cert.EnhancedKeyUsageList
    if($eku -and -not ($eku | Where-Object {$_.ObjectId.Value -eq "1.3.6.1.5.5.7.3.3"})) {
        throw "Certificate does not include Code Signing EKU."
    }
    & $SignTool sign /sha1 $cert.Thumbprint /s My /fd SHA256 /tr $TimestampUrl /td SHA256 $AgentExe
    if($LASTEXITCODE -ne 0) { throw "signtool sign failed with exit code $LASTEXITCODE" }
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
        TimestampSubject=if($sig.TimeStamperCertificate){$sig.TimeStamperCertificate.Subject}else{$null}
    } | Format-List
} finally {
    # Remove only the certificate imported by this invocation; source PFX remains untouched.
    if($imported) { Remove-Item -LiteralPath "$storePath\$($imported.Thumbprint)" -Force -ErrorAction SilentlyContinue }
}
