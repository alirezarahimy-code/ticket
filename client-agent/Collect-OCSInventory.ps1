#requires -Version 2.0
[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][string]$OcsExecutable,
    [Parameter(Mandatory=$true)][uri]$AdapterEndpoint,
    [Parameter(Mandatory=$true)][uri]$InventoryEndpoint
)
$ErrorActionPreference = 'Stop'

$root = Join-Path $env:ProgramData 'Ticket-HardwareInventory'
$credentialPath = Join-Path $root 'device-credentials.ini'
$outbox = Join-Path $root 'OCS\outbox'
$logs = Join-Path $root 'logs'
$log = Join-Path $logs 'ocs-collector.log'
$maxOutboxFiles = 500
$maxOutboxBytes = 1073741824
New-Item -ItemType Directory -Force -Path $outbox | Out-Null
New-Item -ItemType Directory -Force -Path $logs | Out-Null

function Write-HwiLog([string]$Message) {
    $line = '[' + [DateTime]::UtcNow.ToString('s') + 'Z] ' + $Message
    [IO.File]::AppendAllText($log, $line + [Environment]::NewLine, [Text.Encoding]::UTF8)
}

function New-HwiSignature([string]$DeviceToken, [string]$BodyText) {
    $timestamp = [string][int][double](([DateTime]::UtcNow - [datetime]'1970-01-01').TotalSeconds)
    $nonce = [Guid]::NewGuid().ToString('D').ToLowerInvariant()
    $canonical = $timestamp + [char]10 + $nonce + [char]10 + $BodyText
    $key = [Text.Encoding]::UTF8.GetBytes($DeviceToken)
    $hmac = New-Object Security.Cryptography.HMACSHA256(,$key)
    try {
        $signature = ([BitConverter]::ToString($hmac.ComputeHash([Text.Encoding]::UTF8.GetBytes($canonical)))).Replace('-', '').ToLowerInvariant()
    } finally {
        $hmac.Dispose()
        [Array]::Clear($key, 0, $key.Length)
    }
    return @{ Timestamp=$timestamp; Nonce=$nonce; Signature=$signature }
}

function Add-HwiSupplementalInventory([string]$XmlPath) {
    # OCS supplies the standard hardware/software inventory. These additional
    # WMI fields preserve the existing Ticket 51-field automatic profile.
    [xml]$doc = [IO.File]::ReadAllText($XmlPath, [Text.Encoding]::UTF8)
    $root = $doc.DocumentElement
    if ($null -eq $root -or $root.LocalName -ne 'REQUEST') { throw 'ساختار XML خروجی OCS معتبر نیست.' }
    $ext = $doc.CreateElement('HWI_EXTENSIONS')
    $osNode = $doc.CreateElement('OPERATING_SYSTEM')
    try {
        $os = Get-WmiObject -Class Win32_OperatingSystem -Namespace root\cimv2 -ErrorAction Stop
        foreach ($property in @('SerialNumber','WindowsDirectory','SystemDrive','InstallDate')) {
            $osNode.SetAttribute($property, [string]$os.$property)
        }
        $osNode.SetAttribute('STATUS', 'ok')
    } catch { $osNode.SetAttribute('STATUS', 'failed') }
    [void]$ext.AppendChild($osNode)

    $computerNode = $doc.CreateElement('COMPUTER_SYSTEM')
    try {
        $cs = Get-WmiObject -Class Win32_ComputerSystem -Namespace root\cimv2 -ErrorAction Stop
        $computerNode.SetAttribute('PCSystemType', [string]$cs.PCSystemType)
        $computerNode.SetAttribute('STATUS', 'ok')
    } catch { $computerNode.SetAttribute('STATUS', 'failed') }
    [void]$ext.AppendChild($computerNode)

    $caseNode = $doc.CreateElement('SYSTEM_ENCLOSURE')
    try {
        $case = Get-WmiObject -Class Win32_SystemEnclosure -Namespace root\cimv2 -ErrorAction Stop | Select-Object -First 1
        if ($null -ne $case) {
            foreach ($property in @('Manufacturer','Model','SerialNumber')) {
                $caseNode.SetAttribute($property, [string]$case.$property)
            }
            $caseNode.SetAttribute('STATUS', 'ok')
        } else { $caseNode.SetAttribute('STATUS', 'empty') }
    } catch { $caseNode.SetAttribute('STATUS', 'failed') }
    [void]$ext.AppendChild($caseNode)

    $profileNode = $doc.CreateElement('USER_PROFILES')
    try {
        $profiles = @(Get-WmiObject -Class Win32_UserProfile -Namespace root\cimv2 -ErrorAction Stop | Where-Object { -not $_.Special })
        $profileNode.SetAttribute('COUNT', [string]$profiles.Count)
        $profileNode.SetAttribute('STATUS', 'ok')
    } catch { $profileNode.SetAttribute('STATUS', 'failed') }
    [void]$ext.AppendChild($profileNode)

    $avNode = $doc.CreateElement('ANTIVIRUS_PRODUCTS')
    try {
        $products = @(Get-WmiObject -Class AntiVirusProduct -Namespace root\SecurityCenter2 -ErrorAction Stop)
        foreach ($product in $products) {
            $item = $doc.CreateElement('PRODUCT')
            $item.SetAttribute('DISPLAY_NAME', [string]$product.displayName)
            [void]$avNode.AppendChild($item)
        }
        $avNode.SetAttribute('STATUS', 'ok')
    } catch { $avNode.SetAttribute('STATUS', 'unavailable') }
    [void]$ext.AppendChild($avNode)
    [void]$root.AppendChild($ext)
    $doc.Save($XmlPath)
}

function Invoke-HwiPost {
    param([uri]$Uri, [string]$ContentType, [byte[]]$Body, [hashtable]$Headers)
    $request = [Net.HttpWebRequest]::Create($Uri)
    $request.Method = 'POST'
    $request.ContentType = $ContentType
    $request.Timeout = 180000
    $request.ReadWriteTimeout = 180000
    $request.AllowAutoRedirect = $false
    foreach ($header in $Headers.Keys) {
        $request.Headers[$header] = [string]$Headers[$header]
    }
    $request.ContentLength = $Body.Length
    $stream = $request.GetRequestStream()
    try {
        $stream.Write($Body, 0, $Body.Length)
    } finally {
        $stream.Close()
    }
    try {
        $response = $request.GetResponse()
        try {
            $reader = New-Object IO.StreamReader($response.GetResponseStream(), [Text.Encoding]::UTF8)
            try { return $reader.ReadToEnd() } finally { $reader.Close() }
        } finally {
            $response.Close()
        }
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

$agentToken = ''
$values = $null
$scanError = ''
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
    if (($agentId -notmatch '^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-4[0-9a-fA-F]{3}-[89abAB][0-9a-fA-F]{3}-[0-9a-fA-F]{12}$') -or ($agentToken -notmatch '^[A-Za-z0-9_-]{32,160}$')) {
        throw 'شناسه یا توکن Agent در فایل محلی معتبر نیست.'
    }

    # Bound the durable outbox. Never delete unacknowledged XML; defer new scans at capacity.
    $maxOutboxFiles = 500
    $maxOutboxBytes = 1073741824
    $existingOutboxFiles = @(Get-ChildItem -LiteralPath $outbox -Recurse | Where-Object { -not $_.PSIsContainer })
    $existingOutboxBytes = [Int64](($existingOutboxFiles | Measure-Object -Property Length -Sum).Sum)
    $skipScan = ($existingOutboxFiles.Count -ge $maxOutboxFiles) -or ($existingOutboxBytes -ge $maxOutboxBytes)
    if ($skipScan) {
        Write-HwiLog ('Outbox at safety limit; defer new OCS scan without deleting queued files. files=' + $existingOutboxFiles.Count + '; bytes=' + $existingOutboxBytes)
    } else {
        # Keep the local retry queue bounded. Never delete an unacknowledged inventory.
    $queuedFiles = @(Get-ChildItem -LiteralPath $outbox -Recurse | Where-Object { -not $_.PSIsContainer })
    $queuedBytes = [double]0
    foreach ($queuedFile in $queuedFiles) { $queuedBytes += [double]$queuedFile.Length }
    if ($queuedFiles.Count -ge $maxOutboxFiles -or $queuedBytes -ge $maxOutboxBytes) {
        Write-HwiLog 'Outbox at capacity; defer new OCS scan without deleting queued files.'
    } else {
        # Generate a fresh XML bundle, but keep every failed prior XML for retry.
        $runId = [Guid]::NewGuid().ToString('N')
        $runFolder = Join-Path $outbox $runId
        New-Item -ItemType Directory -Force -Path $runFolder | Out-Null
        $arguments = '/local="' + $runFolder + '" /xml="' + $runFolder + '" /notag'
        try {
            $process = Start-Process -FilePath $OcsExecutable -ArgumentList $arguments -Wait -PassThru -WindowStyle Hidden
            if ($process.ExitCode -ne 0) { throw ('OCS Agent با کد ' + $process.ExitCode + ' متوقف شد.') }
            $generated = @(Get-ChildItem -LiteralPath $runFolder -Filter '*.xml' | Where-Object { -not $_.PSIsContainer })
            if ($generated.Count -eq 0) { throw 'OCS فایل XML تولید نکرد.' }
            Write-HwiLog ('OCS generated ' + $generated.Count + ' XML file(s).')
        } catch {
            $scanError = $_.Exception.Message
            Write-HwiLog ('OCS scan failed; older outbox files will still be retried: ' + $scanError)
        }
    }

    Add-Type -AssemblyName System.Web.Extensions
    $serializer = New-Object System.Web.Script.Serialization.JavaScriptSerializer
    $serializer.MaxJsonLength = 8388608
    $pendingFolders = @(Get-ChildItem -LiteralPath $outbox | Where-Object { $_.PSIsContainer } | Sort-Object LastWriteTimeUtc)
    $acknowledged = 0
    foreach ($folder in $pendingFolders) {
        $xmlFiles = @(Get-ChildItem -LiteralPath $folder.FullName -Filter '*.xml' | Where-Object { -not $_.PSIsContainer } | Sort-Object LastWriteTimeUtc)
        if ($xmlFiles.Count -eq 0) { continue }
        foreach ($xmlFile in $xmlFiles) {
            if ($xmlFile.Length -le 0 -or $xmlFile.Length -gt 8MB) {
                throw ('اندازه XML نامعتبر است؛ فایل برای بررسی حفظ شد: ' + $xmlFile.Name)
            }
            $xmlText = [IO.File]::ReadAllText($xmlFile.FullName, [Text.Encoding]::UTF8)
            Add-HwiSupplementalInventory -XmlPath $xmlFile.FullName
            $xmlText = [IO.File]::ReadAllText($xmlFile.FullName, [Text.Encoding]::UTF8)
            $xmlAuth = New-HwiSignature -DeviceToken $agentToken -BodyText $xmlText
            $xmlHeaders = @{
                'X-Agent-ID'=$agentId
                'X-Agent-Token'=$agentToken
                'X-Agent-Timestamp'=$xmlAuth.Timestamp
                'X-Agent-Nonce'=$xmlAuth.Nonce
                'X-Agent-Signature'=$xmlAuth.Signature
            }
            $xmlBody = [Text.Encoding]::UTF8.GetBytes($xmlText)
            $adapterText = Invoke-HwiPost -Uri $AdapterEndpoint -ContentType 'application/xml; charset=utf-8' -Body $xmlBody -Headers $xmlHeaders
            $adapter = $serializer.DeserializeObject($adapterText)
            if (-not $adapter['ok'] -or -not $adapter['payload']) {
                throw 'Adapter سامانه XML را به Snapshot تبدیل نکرد؛ فایل در صف محلی باقی ماند.'
            }

            $payloadJson = $serializer.Serialize($adapter['payload'])
            $jsonAuth = New-HwiSignature -DeviceToken $agentToken -BodyText $payloadJson
            $jsonHeaders = @{
                'X-Agent-ID'=$agentId
                'X-Agent-Token'=$agentToken
                'X-Agent-Timestamp'=$jsonAuth.Timestamp
                'X-Agent-Nonce'=$jsonAuth.Nonce
                'X-Agent-Signature'=$jsonAuth.Signature
            }
            $jsonBody = [Text.Encoding]::UTF8.GetBytes($payloadJson)
            $inventoryText = Invoke-HwiPost -Uri $InventoryEndpoint -ContentType 'application/json; charset=utf-8' -Body $jsonBody -Headers $jsonHeaders
            $inventory = $serializer.DeserializeObject($inventoryText)
            if (-not $inventory['ok'] -or -not $inventory['acknowledged']) {
                throw 'API اصلی Hardware Inventory برداشت را تأیید نکرد؛ XML در صف محلی باقی ماند.'
            }

            Remove-Item -LiteralPath $xmlFile.FullName -Force
            $acknowledged++
            Write-HwiLog ('OCS snapshot acknowledged: ' + $inventory['snapshot_id'])
        }

        # OCS may emit a compressed .ocs file alongside XML. Delete it only after all XML is ACKed.
        $remainingXml = @(Get-ChildItem -LiteralPath $folder.FullName -Filter '*.xml' -Force)
        if ($remainingXml.Count -eq 0) {
            Get-ChildItem -LiteralPath $folder.FullName -Filter '*.ocs' -Force | Remove-Item -Force
            $remaining = @(Get-ChildItem -LiteralPath $folder.FullName -Force)
            if ($remaining.Count -eq 0) { Remove-Item -LiteralPath $folder.FullName -Force }
        }
    }

    if ($scanError -ne '') { throw $scanError }
    if ($acknowledged -eq 0) { Write-HwiLog 'No pending OCS XML files required delivery.' }
    else { Write-HwiLog ('OCS inventory cycle completed; acknowledged=' + $acknowledged) }
} catch {
    try { Write-HwiLog ('ERROR: ' + $_.Exception.Message) } catch {}
    throw
} finally {
    $agentToken = ''
    $values = $null
    $xmlHeaders = $null
    $jsonHeaders = $null
}
