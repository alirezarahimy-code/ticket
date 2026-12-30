#requires -Version 2.0
[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][string]$OcsExecutable,
    [Parameter(Mandatory=$true)][uri]$UploadEndpoint,
    [Parameter(Mandatory=$true)][string]$DeviceId,
    [Parameter(Mandatory=$true)][string]$DeviceSecret,
    [switch]$AllowInsecureHttp
)
$ErrorActionPreference = 'Stop'
if ($UploadEndpoint.Scheme -ne 'https' -and -not $AllowInsecureHttp) {
    throw 'ارسال XML فقط از طریق HTTPS مجاز است.'
}
if (-not (Test-Path -LiteralPath $OcsExecutable -PathType Leaf)) {
    throw 'فایل OCSInventory.exe پیدا نشد.'
}
$work = Join-Path $env:ProgramData 'Ticket-HardwareInventory\OCS'
$out = Join-Path $work 'outbox'
New-Item -ItemType Directory -Force -Path $out | Out-Null
$stamp = Get-Date -Format 'yyyyMMdd-HHmmss-fff'
$xmlPath = Join-Path $out ($env:COMPUTERNAME + '-' + $stamp + '.xml')
# /local prevents communication with an OCS Communication Server; /xml requests
# the uncompressed XML representation. Both are intentionally specified.
$arguments = @('/xml="' + $out + '"', '/local="' + $out + '"')
$process = Start-Process -FilePath $OcsExecutable -ArgumentList $arguments -Wait -PassThru -WindowStyle Hidden
if ($process.ExitCode -ne 0) { throw ('OCS Agent failed with exit code ' + $process.ExitCode) }
$files = @(Get-ChildItem -LiteralPath $out -Filter '*.xml' -File | Sort-Object LastWriteTimeUtc -Descending)
if ($files.Count -eq 0) { throw 'OCS هیچ فایل XML تولید نکرد.' }
$latest = $files[0]
if ($latest.Length -le 0 -or $latest.Length -gt 5MB) { throw 'حجم XML خارج از محدوده مجاز است.' }
$bytes = [IO.File]::ReadAllBytes($latest.FullName)
$timestamp = [DateTimeOffset]::UtcNow.ToUnixTimeSeconds()
$nonceBytes = New-Object byte[] 16
$rng = [Security.Cryptography.RandomNumberGenerator]::Create()
try { $rng.GetBytes($nonceBytes) } finally { $rng.Dispose() }
$nonce = ([BitConverter]::ToString($nonceBytes)).Replace('-', '').ToLowerInvariant()
$bodyHash = [BitConverter]::ToString([Security.Cryptography.SHA256]::Create().ComputeHash($bytes)).Replace('-', '').ToLowerInvariant()
$canonical = $DeviceId + "`n" + $timestamp + "`n" + $nonce + "`n" + $bodyHash
$key = [Text.Encoding]::UTF8.GetBytes($DeviceSecret)
$hmac = New-Object Security.Cryptography.HMACSHA256(,$key)
try {
    $signature = [BitConverter]::ToString($hmac.ComputeHash([Text.Encoding]::UTF8.GetBytes($canonical))).Replace('-', '').ToLowerInvariant()
} finally {
    $hmac.Dispose()
    [Array]::Clear($key, 0, $key.Length)
    $DeviceSecret = ''
}
$headers = @{
    'X-OCS-Device' = $DeviceId
    'X-OCS-Timestamp' = [string]$timestamp
    'X-OCS-Nonce' = $nonce
    'X-OCS-Signature' = $signature
}
try {
    $response = Invoke-RestMethod -Uri $UploadEndpoint -Method Post -Headers $headers -ContentType 'application/xml; charset=utf-8' -InFile $latest.FullName
    if (-not $response.ok) { throw 'سرور XML را نپذیرفت.' }
    Write-Output ('OCS inventory accepted for ' + $response.hostname)
} finally {
    $headers = $null
    $signature = ''
    Remove-Item -LiteralPath $latest.FullName -Force -ErrorAction SilentlyContinue
}
