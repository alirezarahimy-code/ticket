#requires -Version 2.0
[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][string]$OcsExecutable,
    [Parameter(Mandatory=$true)][uri]$AdapterEndpoint,
    [Parameter(Mandatory=$true)][uri]$InventoryEndpoint
)
$ErrorActionPreference = 'Stop'

function Write-HwiLog([string]$Message) {
    $line = '[' + [DateTime]::UtcNow.ToString('s') + 'Z] ' + $Message
    $log = Join-Path $root 'logs\ocs-collector.log'
    [IO.File]::AppendAllText($log, $line + [Environment]::NewLine, [Text.Encoding]::UTF8)
}

function New-HwiSignature([string]$DeviceToken, [string]$BodyText) {
    $timestamp = [string][int][double](([DateTime]::UtcNow - [datetime]'1970-01-01').TotalSeconds)
    $nonce = [Guid]::NewGuid().ToString('D').ToLowerInvariant()
    $canonical = $timestamp + [char]10 + $nonce + [char]10 + $BodyText
    $key = [Text.Encoding]::UTF8.GetBytes($DeviceToken)
    $hmac = New-Object Security.Cryptography.HMACSHA256(,$key)
    try { $signature = ([BitConverter]::ToString($hmac.ComputeHash([Text.Encoding]::UTF8.GetBytes($canonical)))).Replace('-', '').ToLowerInvariant() }
    finally { $hmac.Dispose(); [Array]::Clear($key, 0, $key.Length) }
    return @{ Timestamp=$timestamp; Nonce=$nonce; Signature=$signature }
}

function Invoke-HwiPost {
    param([uri]$Uri, [string]$ContentType, [byte[]]$Body, [hashtable]$Headers)
    $request = [Net.HttpWebRequest]::Create($Uri)
    $request.Method = 'POST'
    $request.ContentType = $ContentType
    $request.Timeout = 180000
    $request.ReadWriteTimeout = 180000
    $request.AllowAutoRedirect = $false
    foreach ($header in $Headers.Keys) { $request.Headers[$header] = [string]$Headers[$header] }
    $request.ContentLength = $Body.Length
    $stream = $request.GetRequestStream()
    try { $stream.Write($Body, 0, $Body.Length) } finally { $stream.Close() }
    try {
        $response = $request.GetResponse()
        try {
            $reader = New-Object IO.StreamReader($response.GetResponseStream(), [Text.Encoding]::UTF8)
            try { return $reader.ReadToEnd() } finally { $reader.Close() }
        } finally { $response.Close() }
    } catch [Net.WebException] {
        $message = $_.Exception.Message
        if ($_.Exception.Response) {
            try {
                $reader = New-Object IO.StreamReader($_.Exception.Response.GetResponseStream(), [Text.Encoding]::UTF8)
                try { $message += ' | ' + $reader.ReadToEnd() } finally { $reader.Close() }
            } catch {}
        }
        throw $message
    }
}

$root = Join-Path $env:ProgramData 'Ticket-HardwareInventory'
$credentialPath = Join-Path $root 'device-credentials.ini'
$outbox = Join-Path $root 'OCS\outbox'
$logs = Join-Path $root 'logs'
New-Item -ItemType Directory -Force -Path $outbox | Out-Null
New-Item -ItemType Directory -Force -Path $logs | Out-Null

try {
    if ($AdapterEndpoint.Scheme -ne 'https' -or $InventoryEndpoint.Scheme -ne 'https') {
        throw 'هر دو Endpoint باید HTTPS باشند.'
    }
    try {
        $tls12 = [Enum]::Parse([Net.SecurityProtocolType], 'Tls12')
        [Net.ServicePointManager]::SecurityProtocol = $tls12
    } catch {
        throw 'TLS 1.2 در .NET این کلاینت موجود نیست؛ Windows 7 باید به‌روزرسانی TLS و .NET Framework مناسب داشته باشد.'
    }
    if (-not (Test-Path -LiteralPath $OcsExecutable -PathType Leaf)) { throw 'OCSInventory.exe پیدا نشد.' }
    if (-not (Test-Path -LiteralPath $credentialPath -PathType Leaf)) { throw 'اعتبارنامه محافظت‌شده دستگاه پیدا نشد.' }

    $values = ConvertFrom-StringData ([IO.File]::ReadAllText($credentialPath))
    $agentId = [string]$values['agent_id']
    $agentToken = [string]$values['agent_token']
    if (($agentId -notmatch '^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-4[0-9a-fA-F]{3}-[89abAB][0-9a-fA-F]{3}-[0-9a-fA-F]{12}
        throw 'شناسه یا توکن Agent در فایل محلی معتبر نیست.'
    }

    # Each run gets its own folder. Failed XML remains in the durable outbox for retry.
    $runId = [Guid]::NewGuid().ToString('N')
    $runFolder = Join-Path $outbox $runId
    New-Item -ItemType Directory -Force -Path $runFolder | Out-Null
    $arguments = '/local="' + $runFolder + '" /xml="' + $runFolder + '" /notag'
    $process = Start-Process -FilePath $OcsExecutable -ArgumentList $arguments -Wait -PassThru -WindowStyle Hidden
    if ($process.ExitCode -ne 0) { throw ('OCS Agent با کد ' + $process.ExitCode + ' متوقف شد؛ فایل خروجی برای بررسی نگهداری شد.') }
    $generated = @(Get-ChildItem -LiteralPath $runFolder -Filter '*.xml' | Where-Object { -not $_.PSIsContainer })
    if ($generated.Count -eq 0) { throw 'OCS فایل XML تولید نکرد؛ پوشه خروجی برای بررسی حفظ شد.' }

    Add-Type -AssemblyName System.Web.Extensions
    $serializer = New-Object System.Web.Script.Serialization.JavaScriptSerializer
    $serializer.MaxJsonLength = 8388608
    $pending = @(Get-ChildItem -LiteralPath $outbox | Where-Object { $_.PSIsContainer } | Sort-Object LastWriteTimeUtc)
    foreach ($folder in $pending) {
        $xmlFiles = @(Get-ChildItem -LiteralPath $folder.FullName -Filter '*.xml' | Where-Object { -not $_.PSIsContainer } | Sort-Object LastWriteTimeUtc)
        if ($xmlFiles.Count -eq 0) { continue }
        foreach ($xmlFile in $xmlFiles) {
            if ($xmlFile.Length -le 0 -or $xmlFile.Length -gt 8MB) { throw ('اندازه XML نامعتبر است: ' + $xmlFile.Name) }
            $xmlText = [IO.File]::ReadAllText($xmlFile.FullName, [Text.Encoding]::UTF8)
            $xmlAuth = New-HwiSignature -DeviceToken $agentToken -BodyText $xmlText
            $xmlHeaders = @{
                'X-Agent-ID'=$agentId; 'X-Agent-Token'=$agentToken;
                'X-Agent-Timestamp'=$xmlAuth.Timestamp; 'X-Agent-Nonce'=$xmlAuth.Nonce;
                'X-Agent-Signature'=$xmlAuth.Signature
            }
            $adapterText = Invoke-HwiPost -Uri $AdapterEndpoint -ContentType 'application/xml; charset=utf-8' -Body ([Text.Encoding]::UTF8.GetBytes($xmlText)) -Headers $xmlHeaders
            $adapter = $serializer.DeserializeObject($adapterText)
            if (-not $adapter['ok'] -or -not $adapter['payload']) { throw 'Adapter سامانه XML را به Snapshot تبدیل نکرد.' }

            $payloadJson = $serializer.Serialize($adapter['payload'])
            $jsonAuth = New-HwiSignature -DeviceToken $agentToken -BodyText $payloadJson
            $jsonHeaders = @{
                'X-Agent-ID'=$agentId; 'X-Agent-Token'=$agentToken;
                'X-Agent-Timestamp'=$jsonAuth.Timestamp; 'X-Agent-Nonce'=$jsonAuth.Nonce;
                'X-Agent-Signature'=$jsonAuth.Signature
            }
            $inventoryText = Invoke-HwiPost -Uri $InventoryEndpoint -ContentType 'application/json; charset=utf-8' -Body ([Text.Encoding]::UTF8.GetBytes($payloadJson)) -Headers $jsonHeaders
            $inventory = $serializer.DeserializeObject($inventoryText)
            if (-not $inventory['ok'] -or -not $inventory['acknowledged']) {
                throw 'API اصلی Hardware Inventory برداشت را تأیید نکرد؛ XML در صف آفلاین باقی ماند.'
            }
            Remove-Item -LiteralPath $xmlFile.FullName -Force
            Write-HwiLog ('OCS snapshot acknowledged: ' + $inventory['snapshot_id'])
        }
        # OCS may emit both compressed .ocs and plain .xml when /local and /xml are combined.
        # Keep both until every XML in the run folder has been acknowledged.
        $remainingXml = @(Get-ChildItem -LiteralPath $folder.FullName -Filter '*.xml' -Force)
        if ($remainingXml.Count -eq 0) {
            Get-ChildItem -LiteralPath $folder.FullName -Filter '*.ocs' -Force | Remove-Item -Force
            $remaining = @(Get-ChildItem -LiteralPath $folder.FullName -Force)
            if ($remaining.Count -eq 0) { Remove-Item -LiteralPath $folder.FullName -Force }
        }
    }
    Write-HwiLog 'OCS inventory cycle completed.'
} catch {
    try { Write-HwiLog ('ERROR: ' + $_.Exception.Message) } catch {}
    throw
} finally {
    $agentToken = ''
    $values = $null
    $xmlHeaders = $null
    $jsonHeaders = $null
}
) -or ($agentToken -notmatch '^[A-Za-z0-9_-]{32,160}
        throw 'شناسه یا توکن Agent در فایل محلی معتبر نیست.'
    }

    # Each run gets its own folder. Failed XML remains in the durable outbox for retry.
    $runId = [Guid]::NewGuid().ToString('N')
    $runFolder = Join-Path $outbox $runId
    New-Item -ItemType Directory -Force -Path $runFolder | Out-Null
    $arguments = '/local="' + $runFolder + '" /xml="' + $runFolder + '" /notag'
    $process = Start-Process -FilePath $OcsExecutable -ArgumentList $arguments -Wait -PassThru -WindowStyle Hidden
    if ($process.ExitCode -ne 0) { throw ('OCS Agent با کد ' + $process.ExitCode + ' متوقف شد؛ فایل خروجی برای بررسی نگهداری شد.') }
    $generated = @(Get-ChildItem -LiteralPath $runFolder -Filter '*.xml' | Where-Object { -not $_.PSIsContainer })
    if ($generated.Count -eq 0) { throw 'OCS فایل XML تولید نکرد؛ پوشه خروجی برای بررسی حفظ شد.' }

    Add-Type -AssemblyName System.Web.Extensions
    $serializer = New-Object System.Web.Script.Serialization.JavaScriptSerializer
    $serializer.MaxJsonLength = 8388608
    $pending = @(Get-ChildItem -LiteralPath $outbox | Where-Object { $_.PSIsContainer } | Sort-Object LastWriteTimeUtc)
    foreach ($folder in $pending) {
        $xmlFiles = @(Get-ChildItem -LiteralPath $folder.FullName -Filter '*.xml' | Where-Object { -not $_.PSIsContainer } | Sort-Object LastWriteTimeUtc)
        if ($xmlFiles.Count -eq 0) { continue }
        foreach ($xmlFile in $xmlFiles) {
            if ($xmlFile.Length -le 0 -or $xmlFile.Length -gt 8MB) { throw ('اندازه XML نامعتبر است: ' + $xmlFile.Name) }
            $xmlText = [IO.File]::ReadAllText($xmlFile.FullName, [Text.Encoding]::UTF8)
            $xmlAuth = New-HwiSignature -DeviceToken $agentToken -BodyText $xmlText
            $xmlHeaders = @{
                'X-Agent-ID'=$agentId; 'X-Agent-Token'=$agentToken;
                'X-Agent-Timestamp'=$xmlAuth.Timestamp; 'X-Agent-Nonce'=$xmlAuth.Nonce;
                'X-Agent-Signature'=$xmlAuth.Signature
            }
            $adapterText = Invoke-HwiPost -Uri $AdapterEndpoint -ContentType 'application/xml; charset=utf-8' -Body ([Text.Encoding]::UTF8.GetBytes($xmlText)) -Headers $xmlHeaders
            $adapter = $serializer.DeserializeObject($adapterText)
            if (-not $adapter['ok'] -or -not $adapter['payload']) { throw 'Adapter سامانه XML را به Snapshot تبدیل نکرد.' }

            $payloadJson = $serializer.Serialize($adapter['payload'])
            $jsonAuth = New-HwiSignature -DeviceToken $agentToken -BodyText $payloadJson
            $jsonHeaders = @{
                'X-Agent-ID'=$agentId; 'X-Agent-Token'=$agentToken;
                'X-Agent-Timestamp'=$jsonAuth.Timestamp; 'X-Agent-Nonce'=$jsonAuth.Nonce;
                'X-Agent-Signature'=$jsonAuth.Signature
            }
            $inventoryText = Invoke-HwiPost -Uri $InventoryEndpoint -ContentType 'application/json; charset=utf-8' -Body ([Text.Encoding]::UTF8.GetBytes($payloadJson)) -Headers $jsonHeaders
            $inventory = $serializer.DeserializeObject($inventoryText)
            if (-not $inventory['ok'] -or -not $inventory['acknowledged']) {
                throw 'API اصلی Hardware Inventory برداشت را تأیید نکرد؛ XML در صف آفلاین باقی ماند.'
            }
            Remove-Item -LiteralPath $xmlFile.FullName -Force
            Write-HwiLog ('OCS snapshot acknowledged: ' + $inventory['snapshot_id'])
        }
        # OCS may emit both compressed .ocs and plain .xml when /local and /xml are combined.
        # Keep both until every XML in the run folder has been acknowledged.
        $remainingXml = @(Get-ChildItem -LiteralPath $folder.FullName -Filter '*.xml' -Force)
        if ($remainingXml.Count -eq 0) {
            Get-ChildItem -LiteralPath $folder.FullName -Filter '*.ocs' -Force | Remove-Item -Force
            $remaining = @(Get-ChildItem -LiteralPath $folder.FullName -Force)
            if ($remaining.Count -eq 0) { Remove-Item -LiteralPath $folder.FullName -Force }
        }
    }
    Write-HwiLog 'OCS inventory cycle completed.'
} catch {
    try { Write-HwiLog ('ERROR: ' + $_.Exception.Message) } catch {}
    throw
} finally {
    $agentToken = ''
    $values = $null
    $xmlHeaders = $null
    $jsonHeaders = $null
}
)) {
        throw 'شناسه یا توکن Agent در فایل محلی معتبر نیست.'
    }

    # Each run gets its own folder. Failed XML remains in the durable outbox for retry.
    $runId = [Guid]::NewGuid().ToString('N')
    $runFolder = Join-Path $outbox $runId
    New-Item -ItemType Directory -Force -Path $runFolder | Out-Null
    $arguments = '/local="' + $runFolder + '" /xml="' + $runFolder + '" /notag'
    $process = Start-Process -FilePath $OcsExecutable -ArgumentList $arguments -Wait -PassThru -WindowStyle Hidden
    if ($process.ExitCode -ne 0) { throw ('OCS Agent با کد ' + $process.ExitCode + ' متوقف شد؛ فایل خروجی برای بررسی نگهداری شد.') }
    $generated = @(Get-ChildItem -LiteralPath $runFolder -Filter '*.xml' | Where-Object { -not $_.PSIsContainer })
    if ($generated.Count -eq 0) { throw 'OCS فایل XML تولید نکرد؛ پوشه خروجی برای بررسی حفظ شد.' }

    Add-Type -AssemblyName System.Web.Extensions
    $serializer = New-Object System.Web.Script.Serialization.JavaScriptSerializer
    $serializer.MaxJsonLength = 8388608
    $pending = @(Get-ChildItem -LiteralPath $outbox | Where-Object { $_.PSIsContainer } | Sort-Object LastWriteTimeUtc)
    foreach ($folder in $pending) {
        $xmlFiles = @(Get-ChildItem -LiteralPath $folder.FullName -Filter '*.xml' | Where-Object { -not $_.PSIsContainer } | Sort-Object LastWriteTimeUtc)
        if ($xmlFiles.Count -eq 0) { continue }
        foreach ($xmlFile in $xmlFiles) {
            if ($xmlFile.Length -le 0 -or $xmlFile.Length -gt 8MB) { throw ('اندازه XML نامعتبر است: ' + $xmlFile.Name) }
            $xmlText = [IO.File]::ReadAllText($xmlFile.FullName, [Text.Encoding]::UTF8)
            $xmlAuth = New-HwiSignature -DeviceToken $agentToken -BodyText $xmlText
            $xmlHeaders = @{
                'X-Agent-ID'=$agentId; 'X-Agent-Token'=$agentToken;
                'X-Agent-Timestamp'=$xmlAuth.Timestamp; 'X-Agent-Nonce'=$xmlAuth.Nonce;
                'X-Agent-Signature'=$xmlAuth.Signature
            }
            $adapterText = Invoke-HwiPost -Uri $AdapterEndpoint -ContentType 'application/xml; charset=utf-8' -Body ([Text.Encoding]::UTF8.GetBytes($xmlText)) -Headers $xmlHeaders
            $adapter = $serializer.DeserializeObject($adapterText)
            if (-not $adapter['ok'] -or -not $adapter['payload']) { throw 'Adapter سامانه XML را به Snapshot تبدیل نکرد.' }

            $payloadJson = $serializer.Serialize($adapter['payload'])
            $jsonAuth = New-HwiSignature -DeviceToken $agentToken -BodyText $payloadJson
            $jsonHeaders = @{
                'X-Agent-ID'=$agentId; 'X-Agent-Token'=$agentToken;
                'X-Agent-Timestamp'=$jsonAuth.Timestamp; 'X-Agent-Nonce'=$jsonAuth.Nonce;
                'X-Agent-Signature'=$jsonAuth.Signature
            }
            $inventoryText = Invoke-HwiPost -Uri $InventoryEndpoint -ContentType 'application/json; charset=utf-8' -Body ([Text.Encoding]::UTF8.GetBytes($payloadJson)) -Headers $jsonHeaders
            $inventory = $serializer.DeserializeObject($inventoryText)
            if (-not $inventory['ok'] -or -not $inventory['acknowledged']) {
                throw 'API اصلی Hardware Inventory برداشت را تأیید نکرد؛ XML در صف آفلاین باقی ماند.'
            }
            Remove-Item -LiteralPath $xmlFile.FullName -Force
            Write-HwiLog ('OCS snapshot acknowledged: ' + $inventory['snapshot_id'])
        }
        # OCS may emit both compressed .ocs and plain .xml when /local and /xml are combined.
        # Keep both until every XML in the run folder has been acknowledged.
        $remainingXml = @(Get-ChildItem -LiteralPath $folder.FullName -Filter '*.xml' -Force)
        if ($remainingXml.Count -eq 0) {
            Get-ChildItem -LiteralPath $folder.FullName -Filter '*.ocs' -Force | Remove-Item -Force
            $remaining = @(Get-ChildItem -LiteralPath $folder.FullName -Force)
            if ($remaining.Count -eq 0) { Remove-Item -LiteralPath $folder.FullName -Force }
        }
    }
    Write-HwiLog 'OCS inventory cycle completed.'
} catch {
    try { Write-HwiLog ('ERROR: ' + $_.Exception.Message) } catch {}
    throw
} finally {
    $agentToken = ''
    $values = $null
    $xmlHeaders = $null
    $jsonHeaders = $null
}
