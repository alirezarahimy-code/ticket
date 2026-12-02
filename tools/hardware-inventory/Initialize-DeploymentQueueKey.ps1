[CmdletBinding()]
param(
    [string]$KeyPath = 'C:\ProgramData\Ticket\Secrets\hwi-deployment.key',
    [string]$WebServiceIdentity = 'NT AUTHORITY\SYSTEM'
)
$ErrorActionPreference = 'Stop'
$fullPath = [IO.Path]::GetFullPath($KeyPath)
$programData = [IO.Path]::GetFullPath($env:ProgramData).TrimEnd([IO.Path]::DirectorySeparatorChar) + [IO.Path]::DirectorySeparatorChar
if (-not $fullPath.StartsWith($programData,[StringComparison]::OrdinalIgnoreCase)) {
    throw 'The deployment key must be stored below ProgramData and outside the Ticket web root.'
}
$directory = Split-Path -Parent $fullPath
New-Item -ItemType Directory -Path $directory -Force | Out-Null
$webDirectoryGrant = "$($WebServiceIdentity):(OI)(CI)(RX)"
& icacls.exe $directory /inheritance:r /grant:r 'NT AUTHORITY\SYSTEM:(OI)(CI)(F)' 'BUILTIN\Administrators:(OI)(CI)(F)' $webDirectoryGrant | Out-Null
if ($LASTEXITCODE -ne 0) { throw 'Could not apply the restricted secrets-directory ACL.' }
if (Test-Path -LiteralPath $fullPath) {
    throw "Key file already exists; refusing to replace it: $fullPath"
}
$bytes = New-Object byte[] 32
$rng = [Security.Cryptography.RandomNumberGenerator]::Create()
try { $rng.GetBytes($bytes) } finally { $rng.Dispose() }
$encoded = [Convert]::ToBase64String($bytes)
[IO.File]::WriteAllText($fullPath,$encoded,[Text.Encoding]::ASCII)
$webGrant = "$($WebServiceIdentity):(R)"
& icacls.exe $fullPath /inheritance:r /grant:r 'NT AUTHORITY\SYSTEM:(R)' 'BUILTIN\Administrators:(F)' $webGrant | Out-Null
if ($LASTEXITCODE -ne 0) { Remove-Item -LiteralPath $fullPath -Force; throw 'Could not apply the restricted key-file ACL.' }
[Environment]::SetEnvironmentVariable('HWI_DEPLOYMENT_ENCRYPTION_KEY_FILE',$fullPath,'Machine')
Write-Host "Created protected deployment queue key: $fullPath"
Write-Host "Read access granted to SYSTEM and $WebServiceIdentity; Administrators retain Full Control."
Write-Host 'Restart the Ticket web-server service so PHP receives HWI_DEPLOYMENT_ENCRYPTION_KEY_FILE.'
Write-Host 'Back up this key securely. Losing it makes queued credentials impossible to decrypt; never copy it into Git or the Ticket web root.'
