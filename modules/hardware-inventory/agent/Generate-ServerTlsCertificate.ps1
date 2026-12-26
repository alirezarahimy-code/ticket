# Generate local TLS material only. Does not bind IIS/Apache or install trust.
[CmdletBinding()]
param([string]$SubjectHost, [string[]]$AdditionalNames = @(), [ValidateRange(1,5)][int]$ValidityYears = 1, [string]$OutputDir)
$ErrorActionPreference = 'Stop'
if (!$SubjectHost -or !$OutputDir) { throw 'Specify the DNS host name and an existing protected directory outside the web root.' }
$identity = [Security.Principal.WindowsIdentity]::GetCurrent()
if (!(New-Object Security.Principal.WindowsPrincipal($identity)).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) { throw 'Run locally with Administrator rights.' }
$entries = foreach ($name in (@($SubjectHost) + $AdditionalNames | Select-Object -Unique)) {
    $ip = $null
    if ([Net.IPAddress]::TryParse($name, [ref]$ip)) {
        if ([Net.IPAddress]::IsLoopback($ip) -or $ip.IsIPv6LinkLocal -or $ip.Equals([Net.IPAddress]::Any) -or $ip.Equals([Net.IPAddress]::IPv6Any)) { throw 'Use a routable SAN address.' }
        "IPAddress=$ip"
    } elseif ($name.Length -le 253 -and $name -match '^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$' -and $name -notmatch '\.localhost$') {
        "DNS=$name"
    } else { throw 'Supply a valid DNS name or non-loopback IP for each SAN.' }
}
$directory = Get-Item -LiteralPath $OutputDir
if (!$directory.PSIsContainer -or $directory.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'OutputDir must be an existing local directory, not a reparse point.' }
$public = Join-Path $directory.FullName 'agent-endpoint-root.cer'
$private = Join-Path $directory.FullName 'server-tls.pfx'
if ((Test-Path -LiteralPath $public) -or (Test-Path -LiteralPath $private)) { throw 'Certificate output already exists; refusing to overwrite.' }
$password = Read-Host -Prompt 'Enter a strong PFX export password (not recorded or displayed)' -AsSecureString
if ($password.Length -lt 16) { throw 'Use a password with at least 16 characters.' }
$cert = New-SelfSignedCertificate -Type Custom -Subject "CN=$SubjectHost" -CertStoreLocation 'Cert:\LocalMachine\My' `
    -KeyExportPolicy Exportable -KeyUsage DigitalSignature,KeyEncipherment -KeyAlgorithm RSA -KeyLength 3072 -HashAlgorithm SHA256 `
    -NotAfter (Get-Date).AddYears($ValidityYears) -TextExtension @('2.5.29.37={text}1.3.6.1.5.5.7.3.1', ('2.5.29.17={text}' + ($entries -join '&')))
$null = Export-Certificate -Cert $cert -FilePath $public -Type CERT -NoClobber
$null = Export-PfxCertificate -Cert $cert -FilePath $private -Password $password -NoClobber
[ordered]@{ok=$true; thumbprint=$cert.Thumbprint; public_certificate=$public; protected_pfx=$private; trust_or_binding_changed=$false} | ConvertTo-Json -Compress
