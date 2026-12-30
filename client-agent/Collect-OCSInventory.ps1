#requires -Version 2.0
[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][string]$OcsExecutable,
    [Parameter(Mandatory=$true)][uri]$AdapterEndpoint,
    [Parameter(Mandatory=$true)][uri]$InventoryEndpoint,
    [switch]$AllowInsecureHttp
)
$ErrorActionPreference = 'Stop'
try {
    $tls12 = [Enum]::Parse([Net.SecurityProtocolType], 'Tls12')
    [Net.ServicePointManager]::SecurityProtocol = $tls12
} catch {
    throw 'برای HTTPS امن به .NET Framework دارای TLS 1.2 (حداقل 4.5) و به‌روزرسانی‌های لازم Windows 7 نیاز است.'
}
if (($AdapterEndpoint.Scheme -ne 'https' -or $InventoryEndpoint.Scheme -ne 'https') -and -not $AllowInsecureHttp) {
    throw 'ارسال اطلاعات فقط از طریق HTTPS مجاز است.'
}
if (-not (Test-Path -LiteralPath $OcsExecutable -PathType Leaf)) { throw 'فایل OCSInventory.exe پیدا نشد.' }
$credentialPath = Join-Path $env:ProgramData 'Ticket-HardwareInventory\device-credentials.ini'
if (-not (Test-Path -LiteralPath $credentialPath -PathType Leaf)) {
    throw 'فایل اعتبارنامه محافظت‌شده دستگاه پیدا نشد؛ Provision-OCSCredentials.ps1 را اجرا کنید.'
}
$credentialText = [IO.File]::ReadAllText($credentialPath)
$credentials = ConvertFrom-StringData $credentialText
$deviceId = [string]$credentials['device_id']
$deviceSecret = [string]$credentials['device_secret']
$inventoryToken = [string]$credentials['inventory_token']
if ([string]::IsNullOrWhiteSpace($deviceId) -or [string]::IsNullOrWhiteSpace($deviceSecret) -or [string]::IsNullOrWhiteSpace($inventoryToken)) {
    throw 'مقادیر فایل اعتبارنامه دستگاه ناقص است.'
}

$work = Join-Path $env:ProgramData 'Ticket-HardwareInventory\OCS'
$out = Join-Path $work 'outbox'
New-Item -ItemType Directory -Force -Path $out | Out-Null
Get-ChildItem -LiteralPath $out -ErrorAction SilentlyContinue | Where-Object { -not $_.PSIsContainer -and @('.xml','.ocs') -contains $_.Extension.ToLowerInvariant() } | Remove-Item -Force -ErrorAction SilentlyContinue
$arguments = @('/xml="' + $out + '"', '/local="' + $out + '"')
$process = Start-Process -FilePath $OcsExecutable -ArgumentList $arguments -Wait -PassThru -WindowStyle Hidden
if ($process.ExitCode -ne 0) { throw ('OCS Agent failed with exit code ' + $process.ExitCode) }
$files = @(Get-ChildItem -LiteralPath $out -Filter '*.xml' | Where-Object { -not $_.PSIsContainer } | Sort-Object LastWriteTimeUtc -Descending)
if ($files.Count -eq 0) { throw 'OCS هیچ فایل XML تولید نکرد.' }
$latest = $files[0]
if ($latest.Length -le 0 -or $latest.Length -gt 5MB) { throw 'حجم XML خارج از محدوده مجاز است.' }
$bytes = [IO.File]::ReadAllBytes($latest.FullName)
$timestamp = [int][double](([DateTime]::UtcNow - [datetime]'1970-01-01').TotalSeconds)
$nonceBytes = New-Object byte[] 16
$rng = [Security.Cryptography.RandomNumberGenerator]::Create()
try { $rng.GetBytes($nonceBytes) } finally { $rng.Dispose() }
$nonce = ([BitConverter]::ToString($nonceBytes)).Replace('-', '').ToLowerInvariant()
$sha = [Security.Cryptography.SHA256]::Create()
try { $bodyHash = [BitConverter]::ToString($sha.ComputeHash($bytes)).Replace('-', '').ToLowerInvariant() } finally { $sha.Dispose() }
$canonical = $deviceId + "`n" + $timestamp + "`n" + $nonce + "`n" + $bodyHash
$key = [Text.Encoding]::UTF8.GetBytes($deviceSecret)
$hmac = New-Object Security.Cryptography.HMACSHA256(,$key)
try { $signature = [BitConverter]::ToString($hmac.ComputeHash([Text.Encoding]::UTF8.GetBytes($canonical))).Replace('-', '').ToLowerInvariant() }
finally { $hmac.Dispose(); [Array]::Clear($key, 0, $key.Length); $deviceSecret = '' }

function Invoke-HttpBytes {
    param([uri]$Uri, [string]$Method, [string]$ContentType, [byte[]]$Body, [hashtable]$Headers)
    $request = [Net.HttpWebRequest]::Create($Uri)
    $request.Method = $Method
    $request.ContentType = $ContentType
    $request.Timeout = 120000
    $request.ReadWriteTimeout = 120000
    $request.AllowAutoRedirect = $false
    foreach ($header in $Headers.Keys) { $request.Headers[$header] = [string]$Headers[$header] }
    $request.ContentLength = $Body.Length
    $stream = $request.GetRequestStream()
    try { $stream.Write($Body, 0, $Body.Length) } finally { $stream.Close() }
    $response = $request.GetResponse()
    try {
        $reader = New-Object IO.StreamReader($response.GetResponseStream(), [Text.Encoding]::UTF8)
        try { return $reader.ReadToEnd() } finally { $reader.Close() }
    } finally { $response.Close() }
}

Add-Type -AssemblyName System.Web.Extensions
$adapterHeaders = @{
    'X-OCS-Device' = $deviceId
    'X-OCS-Timestamp' = [string]$timestamp
    'X-OCS-Nonce' = $nonce
    'X-OCS-Signature' = $signature
}
try {
    $adapterResponseText = Invoke-HttpBytes -Uri $AdapterEndpoint -Method 'POST' -ContentType 'application/xml; charset=utf-8' -Body $bytes -Headers $adapterHeaders
    $serializer = New-Object System.Web.Script.Serialization.JavaScriptSerializer
    $serializer.MaxJsonLength = 5242880
    $adapterResponse = $serializer.DeserializeObject($adapterResponseText)
    if (-not $adapterResponse['ok'] -or -not $adapterResponse['payload']) { throw 'سرور XML را به Snapshot تبدیل نکرد.' }
    $payloadJson = $serializer.Serialize($adapterResponse['payload'])
    $payloadBytes = [Text.Encoding]::UTF8.GetBytes($payloadJson)
    $inventoryHeaders = @{ 'X-Inventory-Token' = $inventoryToken }
    $inventoryResponseText = Invoke-HttpBytes -Uri $InventoryEndpoint -Method 'POST' -ContentType 'application/json; charset=utf-8' -Body $payloadBytes -Headers $inventoryHeaders
    $inventoryResponse = $serializer.DeserializeObject($inventoryResponseText)
    if (-not $inventoryResponse['ok']) { throw 'API موجود Inventory درخواست را نپذیرفت.' }
    Write-Output ('ثبت Inventory انجام شد: ' + $inventoryResponse['asset_tag'])
} finally {
    $adapterHeaders = $null
    $inventoryHeaders = $null
    $signature = ''
    $inventoryToken = ''
    $deviceSecret = ''
    Remove-Item -LiteralPath $latest.FullName -Force -ErrorAction SilentlyContinue
    Get-ChildItem -LiteralPath $out -ErrorAction SilentlyContinue | Where-Object { -not $_.PSIsContainer -and @('.xml','.ocs') -contains $_.Extension.ToLowerInvariant() } | Remove-Item -Force -ErrorAction SilentlyContinue
}
