# Creates a self-signed TLS certificate for the configured host or IP, stores the
# public certificate as the Agent root CA, and binds it to Apache/XAMPP when that
# web server is present. Existing certificate files are backed up; the Apache
# configuration is tested before a delayed restart. No client/browser trust is changed.
[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][string]$SubjectHost,
    [Parameter(Mandatory=$true)][string]$StorageCertsDir,
    [string]$XamppRoot = '',
    [switch]$NoRestart
)
$ErrorActionPreference = 'Stop'
# When invoked from a running Apache/mod_php process, this inherited variable makes
# a child httpd believe it is an Apache worker and fail with AH02965.
Remove-Item Env:AP_PARENT_PID -ErrorAction SilentlyContinue
$result = [ordered]@{
    ok = $false; thumbprint = ''; public_certificate = ''; bound = $false;
    restart_scheduled = $false; message = ''
}
try {
    $identity = [Security.Principal.WindowsIdentity]::GetCurrent()
    $isAdmin = (New-Object Security.Principal.WindowsPrincipal($identity)).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
    if (-not $isAdmin) { throw 'Administrator rights are required to create a machine certificate and update the web server.' }

    $name = $SubjectHost.Trim()
    $ip = $null
    $isIp = [Net.IPAddress]::TryParse($name, [ref]$ip)
    if ($isIp) {
        if ([Net.IPAddress]::IsLoopback($ip) -or $ip.IsIPv6LinkLocal -or $ip.Equals([Net.IPAddress]::Any) -or $ip.Equals([Net.IPAddress]::IPv6Any)) {
            throw 'Use a routable DNS name or IP address, not a loopback or wildcard address.'
        }
        $san = 'IPAddress=' + $ip
    } elseif ($name.Length -le 253 -and $name -match '^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$' -and $name -notmatch '\.localhost$') {
        $san = 'DNS=' + $name
    } else {
        throw 'Supply a valid DNS name or routable IP address.'
    }

    if (-not (Test-Path -LiteralPath $StorageCertsDir -PathType Container)) {
        $null = New-Item -ItemType Directory -Path $StorageCertsDir -Force
    }
    $certDir = (Resolve-Path -LiteralPath $StorageCertsDir).Path
    $publicPath = Join-Path $certDir 'agent-endpoint-root.cer'
    $stamp = (Get-Date).ToString('yyyyMMdd-HHmmss')
    if (Test-Path -LiteralPath $publicPath) {
        Copy-Item -LiteralPath $publicPath -Destination (Join-Path $certDir "agent-endpoint-root.$stamp.bak.cer") -Force
    }

    $cert = New-SelfSignedCertificate -Type Custom -Subject "CN=$name" -CertStoreLocation 'Cert:\LocalMachine\My' `
        -KeyExportPolicy Exportable -KeyUsage DigitalSignature,KeyEncipherment -KeyAlgorithm RSA -KeyLength 3072 -HashAlgorithm SHA256 `
        -NotAfter (Get-Date).AddYears(5) -TextExtension @('2.5.29.37={text}1.3.6.1.5.5.7.3.1', ('2.5.29.17={text}' + $san))
    Export-Certificate -Cert $cert -FilePath $publicPath -Type CERT -Force | Out-Null
    $result.thumbprint = $cert.Thumbprint
    $result.public_certificate = $publicPath

    $xampp = $XamppRoot.Trim()
    $apacheDir = if ($xampp -ne '') { Join-Path $xampp 'apache' } else { '' }
    $httpd = if ($apacheDir -ne '') { Join-Path $apacheDir 'bin\httpd.exe' } else { '' }
    $openssl = if ($apacheDir -ne '') { Join-Path $apacheDir 'bin\openssl.exe' } else { '' }
    $sslConf = if ($apacheDir -ne '') { Join-Path $apacheDir 'conf\extra\httpd-ssl.conf' } else { '' }
    $hasApache = $apacheDir -ne '' -and (Test-Path -LiteralPath $httpd) -and (Test-Path -LiteralPath $openssl) -and (Test-Path -LiteralPath $sslConf)
    if ($hasApache) {
        $confText = [IO.File]::ReadAllText($sslConf)
        $certMatch = [regex]::Match($confText, '(?m)^\s*SSLCertificateFile\s+"?([^"\r\n]+)"?')
        $keyMatch = [regex]::Match($confText, '(?m)^\s*SSLCertificateKeyFile\s+"?([^"\r\n]+)"?')
        if (-not $certMatch.Success -or -not $keyMatch.Success) {
            throw 'Apache SSL configuration has no active SSLCertificateFile/SSLCertificateKeyFile lines.'
        }
        $apacheFull = (Resolve-Path -LiteralPath $apacheDir).Path
        $certTarget = [IO.Path]::GetFullPath((Join-Path $apacheFull $certMatch.Groups[1].Value.Trim()))
        $keyTarget = [IO.Path]::GetFullPath((Join-Path $apacheFull $keyMatch.Groups[1].Value.Trim()))
        foreach ($target in @($certTarget, $keyTarget)) {
            if (-not $target.StartsWith($apacheFull, [StringComparison]::OrdinalIgnoreCase)) {
                throw 'Apache certificate paths must stay inside the Apache directory.'
            }
        }

        $pfx = Join-Path $certDir ("server-tls-$stamp.pfx")
        $keyPem = Join-Path $certDir ("server-tls-$stamp.key")
        $certPem = Join-Path $certDir ("server-tls-$stamp.crt")
        $randomBytes = New-Object byte[] 24
        [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($randomBytes)
        $passwordPlain = [Convert]::ToBase64String($randomBytes)
        $passwordSecure = ConvertTo-SecureString $passwordPlain -AsPlainText -Force
        Export-PfxCertificate -Cert $cert -FilePath $pfx -Password $passwordSecure -Force | Out-Null
        try {
            $env:HWI_PFX_PASS = $passwordPlain
            & $openssl pkcs12 -in $pfx -nocerts -nodes -passin env:HWI_PFX_PASS -out $keyPem 2>$null | Out-Null
            if ($LASTEXITCODE -ne 0) { throw 'OpenSSL could not extract the private key from the PFX.' }
            & $openssl pkcs12 -in $pfx -clcerts -nokeys -passin env:HWI_PFX_PASS -out $certPem 2>$null | Out-Null
            if ($LASTEXITCODE -ne 0) { throw 'OpenSSL could not extract the certificate from the PFX.' }
        } finally {
            Remove-Item Env:HWI_PFX_PASS -ErrorAction SilentlyContinue
        }

        $certBackup = $certTarget + '.hwi-backup-' + $stamp
        $keyBackup = $keyTarget + '.hwi-backup-' + $stamp
        $hadCert = Test-Path -LiteralPath $certTarget
        $hadKey = Test-Path -LiteralPath $keyTarget
        if ($hadCert) { Copy-Item -LiteralPath $certTarget -Destination $certBackup -Force }
        if ($hadKey) { Copy-Item -LiteralPath $keyTarget -Destination $keyBackup -Force }
        Copy-Item -LiteralPath $certPem -Destination $certTarget -Force
        Copy-Item -LiteralPath $keyPem -Destination $keyTarget -Force
        Push-Location -LiteralPath $apacheDir
        try {
            $prevEap = $ErrorActionPreference
            $ErrorActionPreference = 'Continue'
            # Clearing AP_PARENT_PID above lets a normal `httpd -t` run without
            # being mistaken for an Apache worker (AH02965).
            $httpdTestOutput = & $httpd -t -f conf/httpd.conf 2>&1
            $testCode = $LASTEXITCODE
            $ErrorActionPreference = $prevEap
        } finally {
            Pop-Location
        }
        if ($testCode -ne 0) {
            if ($hadCert) { Copy-Item -LiteralPath $certBackup -Destination $certTarget -Force } else { Remove-Item -LiteralPath $certTarget -Force -ErrorAction SilentlyContinue }
            if ($hadKey) { Copy-Item -LiteralPath $keyBackup -Destination $keyTarget -Force } else { Remove-Item -LiteralPath $keyTarget -Force -ErrorAction SilentlyContinue }
            $detail = ($httpdTestOutput | ForEach-Object { $_.ToString() }) -join ' '
            $detail = ($detail -replace '\s+', ' ').Trim()
            if ($detail -ne '') { throw ('Apache configuration test failed with the new certificate; the previous certificate was restored. ' + $detail) }
            throw 'Apache configuration test failed with the new certificate; the previous certificate was restored.'
        }
        Remove-Item -LiteralPath $pfx -Force -ErrorAction SilentlyContinue
        Remove-Item -LiteralPath $keyPem -Force -ErrorAction SilentlyContinue
        Remove-Item -LiteralPath $certPem -Force -ErrorAction SilentlyContinue
        $result.bound = $true
        if (-not $NoRestart) {
            $log = Join-Path $certDir 'server-tls-install.log'
            $httpdQuoted = $httpd.Replace("'", "''")
            $apacheQuoted = $apacheDir.Replace("'", "''")
            $logQuoted = $log.Replace("'", "''")
            $restartScript = @"
Start-Sleep -Seconds 3
try {
    Get-Process -Name httpd -ErrorAction SilentlyContinue | Stop-Process -Force
    Start-Sleep -Seconds 1
    Start-Process -FilePath '$httpdQuoted' -ArgumentList '-f','conf/httpd.conf' -WorkingDirectory '$apacheQuoted' -WindowStyle Hidden
    Add-Content -LiteralPath '$logQuoted' -Value ("{0:yyyy-MM-dd HH:mm:ss} Apache restarted with the new TLS certificate." -f (Get-Date)) -Encoding utf8
} catch {
    Add-Content -LiteralPath '$logQuoted' -Value ("{0:yyyy-MM-dd HH:mm:ss} Restart failed: " -f (Get-Date)) -Encoding utf8
}
"@
            $encoded = [Convert]::ToBase64String([Text.Encoding]::Unicode.GetBytes($restartScript))
            Start-Process -WindowStyle Hidden -FilePath 'powershell.exe' -ArgumentList @('-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-EncodedCommand', $encoded)
            $result.restart_scheduled = $true
        }
        $result.message = 'TLS certificate installed for ' + $name + '; Apache will restart in a few seconds.'
    } else {
        $result.message = 'Certificate created for ' + $name + '. Apache/XAMPP was not detected; configure the web server with the public certificate.'
    }
    $result.ok = $true
} catch {
    $result.message = $_.Exception.Message
}
$result | ConvertTo-Json -Depth 5 -Compress
if (-not $result.ok) { exit 2 }
