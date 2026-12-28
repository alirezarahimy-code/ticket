param(
    [Parameter(Mandatory=$true)][string]$AgentExe,
    [Parameter(Mandatory=$true)][string]$PfxPath,
    [Parameter(Mandatory=$true)][securestring]$PfxPassword,
    [string]$SignTool = "signtool.exe",
    [string]$TimestampUrl = "https://timestamp.digicert.com",
    [string]$ExpectedSubject
)
$ErrorActionPreference = "Stop"
if(-not (Test-Path -LiteralPath $AgentExe)) { throw "Agent path not found: $AgentExe" }
if(-not (Test-Path -LiteralPath $PfxPath -PathType Leaf)) { throw "PFX file not found: $PfxPath" }
if(-not (Get-Command $SignTool -ErrorAction SilentlyContinue)) { throw "signtool.exe not found. Install Windows SDK SignTool." }
$timestampUri = $null
if(-not [Uri]::TryCreate($TimestampUrl,[UriKind]::Absolute,[ref]$timestampUri) -or $timestampUri.Scheme -ne "https") { throw "An HTTPS RFC3161 timestamp URL is required." }

$targets = @()
if(Test-Path -LiteralPath $AgentExe -PathType Container) {
    $targets = @(Get-ChildItem -LiteralPath $AgentExe -Recurse -File |
        Where-Object { $_.Extension -in @(".exe",".dll",".msi",".cat") } |
        Sort-Object FullName)
} else {
    $targets = @(Get-Item -LiteralPath $AgentExe)
}
if($targets.Count -eq 0) { throw "No signable Agent binaries found." }

$storePath = "Cert:\CurrentUser\My"
$imported = $null
$report = [System.Collections.Generic.List[object]]::new()
try {
    $imported = Import-PfxCertificate -FilePath $PfxPath -CertStoreLocation $storePath -Password $PfxPassword -ErrorAction Stop
    if(-not $imported) { throw "PFX import returned no certificate." }
    $cert = Get-Item -LiteralPath "$storePath\$($imported.Thumbprint)" -ErrorAction Stop
    if(-not $cert.HasPrivateKey) { throw "The signing certificate has no private key." }
    if($cert.NotBefore -gt (Get-Date) -or $cert.NotAfter -lt (Get-Date)) { throw "The signing certificate is not currently valid." }
    if($ExpectedSubject -and $cert.Subject -notlike "*$ExpectedSubject*") { throw "Certificate subject mismatch: $($cert.Subject)" }
    $eku = @($cert.EnhancedKeyUsageList | Where-Object {$_.ObjectId.Value -eq "1.3.6.1.5.5.7.3.3"})
    if($eku.Count -eq 0) { throw "Certificate must explicitly contain Code Signing EKU (1.3.6.1.5.5.7.3.3)." }

    foreach($file in $targets) {
        & $SignTool sign /sha1 $cert.Thumbprint /s My /fd SHA256 /tr $TimestampUrl /td SHA256 $file.FullName
        if($LASTEXITCODE -ne 0) { throw "SignTool failed for $($file.FullName), exit code $LASTEXITCODE" }
        & $SignTool verify /pa /all /v $file.FullName
        if($LASTEXITCODE -ne 0) { throw "Authenticode verification failed for $($file.FullName)" }
        $sig = Get-AuthenticodeSignature -FilePath $file.FullName
        if($sig.Status -ne "Valid") { throw "Signature status for $($file.Name) is $($sig.Status)" }
        $hash = (Get-FileHash -LiteralPath $file.FullName -Algorithm SHA256).Hash
        $report.Add([pscustomobject]@{
            File=$file.FullName; SHA256=$hash; Status=$sig.Status
            Subject=$sig.SignerCertificate.Subject
            Thumbprint=$sig.SignerCertificate.Thumbprint
            CertificateNotAfter=$sig.SignerCertificate.NotAfter.ToString("o")
            TimestampSubject=if($sig.TimeStamperCertificate){$sig.TimeStamperCertificate.Subject}else{$null}
        })
    }
    $report | Format-Table -AutoSize
} finally {
    if($imported) { Remove-Item -LiteralPath "$storePath\$($imported.Thumbprint)" -Force -ErrorAction SilentlyContinue }
}
