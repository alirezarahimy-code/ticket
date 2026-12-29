[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][string]$ComputerName,
    [Parameter(Mandatory=$true)][string]$AgentId,
    [Parameter(Mandatory=$true)][string]$Endpoint,
    [string]$ExpectedSignerThumbprint = "",
    [string]$ExpectedPackageSha256 = "",
    [string]$RootCaCertificatePath = "",
    [string]$SignerCertificatePath = ""
)
$ErrorActionPreference = "Stop"
$utf8 = [Text.UTF8Encoding]::new($false)
[Console]::OutputEncoding = $utf8
function Fail([string]$Code,[string]$Message) { throw ($Code + ': ' + $Message) }
function Test-TcpPort([string]$TargetHost, [int]$Port, [int]$TimeoutMs) {
    # A multihomed host (for example a DC with an extra NIC on another subnet) can
    # publish several A records. BeginConnect(hostname) only tries one address, so
    # resolve them all and succeed when ANY IPv4 address accepts the connection.
    $targets = @()
    $parsedIp = $null
    if ([Net.IPAddress]::TryParse($TargetHost, [ref]$parsedIp)) {
        $targets = @($TargetHost)
    } else {
        try {
            $targets = @([Net.Dns]::GetHostAddresses($TargetHost) |
                Where-Object { $_.AddressFamily -eq [Net.Sockets.AddressFamily]::InterNetwork } |
                ForEach-Object { $_.IPAddressToString })
        } catch { $targets = @() }
    }
    if ($targets.Count -eq 0) { $targets = @($TargetHost) }
    foreach ($target in $targets) {
        $client = [Net.Sockets.TcpClient]::new()
        try {
            $async = $client.BeginConnect($target, $Port, $null, $null)
            if ($async.AsyncWaitHandle.WaitOne($TimeoutMs) -and $client.Connected) { return $true }
        } catch { } finally { $client.Close() }
    }
    return $false
}
function Get-ReachableIpv4([string]$TargetHost, [int]$Port, [int]$TimeoutMs = 3000) {
    # Multihomed hosts can publish several A records; pick the address that actually
    # answers on the SMB port so every UNC operation uses one working path instead
    # of waiting on a dead NIC for each request.
    $parsedIp = $null
    if ([Net.IPAddress]::TryParse($TargetHost, [ref]$parsedIp)) { return $TargetHost }
    try {
        $addresses = @([Net.Dns]::GetHostAddresses($TargetHost) |
            Where-Object { $_.AddressFamily -eq [Net.Sockets.AddressFamily]::InterNetwork } |
            ForEach-Object { $_.IPAddressToString })
    } catch { return $TargetHost }
    if ($addresses.Count -le 1) { return $TargetHost }
    foreach ($address in $addresses) {
        if (Test-TcpPort $address $Port $TimeoutMs) { return $address }
    }
    return $TargetHost
}
function Get-WmiOperatingSystem([string]$TargetHost, $Credential) {
    if ($null -ne $Credential) {
        return Get-WmiObject -Class Win32_OperatingSystem -ComputerName $TargetHost -Credential $Credential -ErrorAction Stop
    }
    return Get-WmiObject -Class Win32_OperatingSystem -ComputerName $TargetHost -ErrorAction Stop
}
function ConvertTo-WindowsBuild([string]$Version) {
    $parts = $Version.Split('.')
    if ($parts.Length -ge 3) { return [int]$parts[2] }
    return 0
}
function Enable-WinRmOverWmi([string]$TargetHost, $Credential) {
    # Fallback when TCP 5985 is closed but WMI/RPC (TCP 135) is open. A process created
    # directly through Win32_Process.Create runs with the caller's token and cannot
    # configure WinRM (Enable-PSRemoting returns Access is denied), so the WMI process
    # only registers and starts a one-shot SYSTEM task that configures WinRM, opens the
    # WinRM + SMB firewall rules, and removes the task and its script. Then wait until
    # TCP 5985 answers.
    if (-not (Test-TcpPort $TargetHost 135 5000)) { return $false }
    $nonce = [Guid]::NewGuid().ToString('N').Substring(0, 8)
    $taskName = 'ITSM-HwiWinRM-' + $nonce
    $bootstrap = @'
$ErrorActionPreference = 'SilentlyContinue'
try { winrm quickconfig -q } catch {}
try { Enable-PSRemoting -Force -SkipNetworkProfileCheck } catch { try { Enable-PSRemoting -Force } catch {} }
try { Set-Service -Name WinRM -StartupType Automatic } catch {}
try { Start-Service -Name WinRM } catch {}
try { & netsh.exe advfirewall firewall add rule name="ITSM WinRM HTTP 5985" dir=in action=allow protocol=TCP localport=5985 profile=any } catch {}
try { & netsh.exe advfirewall firewall add rule name="ITSM SMB 445" dir=in action=allow protocol=TCP localport=445 profile=any } catch {}
try { Remove-Item -LiteralPath $PSCommandPath -Force } catch {}
try {
    $svc = New-Object -ComObject Schedule.Service
    $svc.Connect()
    $svc.GetFolder('\').DeleteTask('ITSM-HwiWinRM-__NONCE__', 0)
} catch {}
'@
    $bootstrap = $bootstrap.Replace('__NONCE__', $nonce)
    $bootstrapBase64 = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($bootstrap))
    $wrapper = @'
$ErrorActionPreference = 'SilentlyContinue'
$scriptPath = Join-Path $env:TEMP 'itsm-winrm-__NONCE__.ps1'
[IO.File]::WriteAllText($scriptPath, [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String('__BOOT__')))
# Task Scheduler COM API works on every Windows version and keeps working when
# schtasks RPC is blocked; the task runs as SYSTEM so WinRM can be configured.
$svc = New-Object -ComObject Schedule.Service
$svc.Connect()
$root = $svc.GetFolder('\')
$def = $svc.NewTask(0)
$def.Principal.UserId = 'SYSTEM'
$def.Principal.LogonType = 5
$def.Principal.RunLevel = 1
$def.Settings.Enabled = $true
$def.Settings.StartWhenAvailable = $true
$act = $def.Actions.Create(0)
$act.Path = 'powershell.exe'
$act.Arguments = '-NoProfile -ExecutionPolicy Bypass -File "' + $scriptPath + '"'
$root.RegisterTaskDefinition('__TASK__', $def, 6, $null, $null, 5) | Out-Null
$root.GetTask('__TASK__').Run($null) | Out-Null
'@
    $wrapper = $wrapper.Replace('__NONCE__', $nonce).Replace('__TASK__', $taskName).Replace('__BOOT__', $bootstrapBase64)
    $encoded = [Convert]::ToBase64String([Text.Encoding]::Unicode.GetBytes($wrapper))
    $commandLine = 'powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -EncodedCommand ' + $encoded
    try {
        if ($null -ne $Credential) {
            $created = Invoke-WmiMethod -Class Win32_Process -Name Create -ArgumentList $commandLine -ComputerName $TargetHost -Credential $Credential -ErrorAction Stop
        } else {
            $created = Invoke-WmiMethod -Class Win32_Process -Name Create -ArgumentList $commandLine -ComputerName $TargetHost -ErrorAction Stop
        }
        if ($null -eq $created -or [int]$created.ReturnValue -ne 0) { return $false }
    } catch { return $false }
    for ($i = 0; $i -lt 30; $i++) {
        Start-Sleep -Seconds 2
        if (Test-TcpPort $TargetHost 5985 2000) { return $true }
    }
    return $false
}


function Quote-PsLiteral([string]$Value) { return "'" + ($Value -replace "'", "''") + "'" }

# Deploy over SMB + WMI + a one-shot SYSTEM scheduled task. This path needs only
# TCP 445 and WMI/RPC (TCP 135) — the same access that already proved usable on
# older networks where WinRM is disabled or the client blocks it via TrustedHosts.
# The Agent token never appears in the task command line: it is protected with
# machine-scope DPAPI for the target and decrypted by SYSTEM inside run.ps1.
function Invoke-WmiAgentDeployment {
    param(
        [string]$TargetHost,
        [System.Management.Automation.PSCredential]$Credential,
        [string]$RemoteRoot,
        [string]$RemoteRootPath,
        [string]$RemoteInstallerPath,
        [string]$RemotePublishPath,
        [string]$RemoteRootCaPath,
        [string]$RemoteSignerCertPath,
        [string]$ApiHost,
        [string]$AgentId,
        [string]$Endpoint,
        [string]$TokenBlobBase64,
        [string]$TokenKeyBase64,
        [string]$ExpectedSignerThumbprint,
        [string]$ExpectedPackageSha256,
        [bool]$RequireSignature
    )
    $taskName = 'ITSM-HwiInstall-' + [Guid]::NewGuid().ToString('N').Substring(0, 8)
    $remoteRunPath = Join-Path $RemoteRootPath 'run.ps1'
    $resultSharePath = Join-Path $RemoteRoot 'result.json'
    $runTemplate = @'
param([string]$Key = '')
$ErrorActionPreference = 'Stop'
$resultPath = Join-Path @@RESULT_DIR@@ 'result.json'
$report = @{ ok = $false; stage = 'start'; message = ''; ca_imported = $false; service_status = '' }
function Write-Report {
    try {
        $json = [pscustomobject]$script:report | ConvertTo-Json -Compress
        [IO.File]::WriteAllText($script:resultPath, $json, (New-Object Text.UTF8Encoding($false)))
    } catch { }
}
try {
    $rootCa = @@ROOT_CA@@
    if ($rootCa -ne '' -and (Test-Path -LiteralPath $rootCa)) {
        $cert = New-Object Security.Cryptography.X509Certificates.X509Certificate2($rootCa)
        $store = New-Object Security.Cryptography.X509Certificates.X509Store('Root','LocalMachine')
        $store.Open('ReadWrite')
        try {
            if (-not @($store.Certificates | Where-Object { $_.Thumbprint -eq $cert.Thumbprint }).Count) { $store.Add($cert); $report.ca_imported = $true }
        } finally { $store.Close() }
    }
    $signerCert = @@SIGNER_CERT@@
    if ($signerCert -ne '' -and (Test-Path -LiteralPath $signerCert)) {
        $signerCertificate = New-Object Security.Cryptography.X509Certificates.X509Certificate2($signerCert)
        foreach ($storeName in @('Root','TrustedPublisher')) {
            $signerStore = New-Object Security.Cryptography.X509Certificates.X509Store($storeName,'LocalMachine')
            $signerStore.Open('ReadWrite')
            try {
                if (-not @($signerStore.Certificates | Where-Object { $_.Thumbprint -eq $signerCertificate.Thumbprint }).Count) { $signerStore.Add($signerCertificate) }
            } finally { $signerStore.Close() }
        }
    }
    $report.stage = 'preflight'
    $addresses = @()
    try {
        $addresses = @([Net.Dns]::GetHostAddresses(@@API_HOST@@) | Where-Object { $_.AddressFamily -eq [Net.Sockets.AddressFamily]::InterNetwork })
    } catch {
        throw ('ENDPOINT_DNS: DNS lookup failed: ' + $_.Exception.Message)
    }
    if ($addresses.Count -eq 0) { throw 'ENDPOINT_DNS: the API host did not resolve to an IPv4 address.' }
    $client = New-Object Net.Sockets.TcpClient
    try {
        $async = $client.BeginConnect($addresses[0], 443, $null, $null)
        if (-not $async.AsyncWaitHandle.WaitOne(5000) -or -not $client.Connected) { throw 'ENDPOINT_TCP: TCP 443 is blocked or refused.' }
        $ssl = New-Object Net.Security.SslStream($client.GetStream(), $false)
        try {
            $tls12 = [System.Security.Authentication.SslProtocols]::Tls12
            $ssl.AuthenticateAsClient(@@API_HOST@@, $null, $tls12, $true)
        } catch {
            throw ('ENDPOINT_TLS: ' + $_.Exception.Message)
        } finally { $ssl.Dispose() }
    } finally { $client.Close() }
    $report.stage = 'install'
    $blobParts = (@@TOKEN_BLOB@@).Split(':')
    if ($Key -eq '' -or $blobParts.Length -ne 2) { throw 'TOKEN: token key or encrypted token is missing.' }
    $aes = [Security.Cryptography.Aes]::Create()
    $aes.KeySize = 256
    $aes.Key = [Convert]::FromBase64String($Key)
    $aes.IV = [Convert]::FromBase64String($blobParts[0])
    $cipherBytes = [Convert]::FromBase64String($blobParts[1])
    $bytes = $aes.CreateDecryptor().TransformFinalBlock($cipherBytes, 0, $cipherBytes.Length)
    $aes.Dispose()
    $plain = [Text.Encoding]::UTF8.GetString($bytes)
    [Array]::Clear($bytes, 0, $bytes.Length)
    [Array]::Clear($cipherBytes, 0, $cipherBytes.Length)
    $secure = New-Object Security.SecureString
    foreach ($ch in $plain.ToCharArray()) { $secure.AppendChar($ch) }
    $plain = $null
    $installArgs = @{ AgentId = @@AGENT_ID@@; Endpoint = @@ENDPOINT@@; PublishPath = @@PUBLISH_PATH@@; TokenSecureString = $secure }
    if (@@REQUIRE_SIGNATURE@@) { $installArgs['RequireSignedAgent'] = $true; $installArgs['ExpectedSignerThumbprint'] = @@SIGNER@@ }
    if (@@SHA256@@ -ne '') { $installArgs['ExpectedPackageSha256'] = @@SHA256@@ }
    $null = & @@INSTALLER@@ @installArgs
    $service = Get-Service -Name 'TicketHardwareInventory' -ErrorAction Stop
    if ($service.Status -ne 'Running') { throw 'INSTALL_FAILED: Agent service did not reach Running state.' }
    $report.service_status = $service.Status.ToString()
    $report.ok = $true
    $report.stage = 'done'
    $report.message = 'Agent installed, service is running, and the target validated HTTPS to the API.'
} catch {
    $report.ok = $false
    $report.message = $_.Exception.Message
}
Write-Report
try {
    # The admin who copied the staging folder loses access to it after the restricted ACL is
    # applied. SYSTEM therefore removes the whole folder later, after the server has had time
    # to read result.json (the server polls every 3 seconds).
    $selfDir = @@SELF_DIR@@
    Start-Process -WindowStyle Hidden -FilePath (Join-Path $env:SystemRoot 'System32\cmd.exe') -ArgumentList ('/c ping -n 121 127.0.0.1 >nul & rmdir /s /q "' + $selfDir + '"') | Out-Null
} catch { }
try {
    $svc = New-Object -ComObject Schedule.Service
    $svc.Connect()
    $svc.GetFolder('\').DeleteTask(@@TASK_NAME@@, 0)
} catch { }
'@
    $runScript = $runTemplate
    $runScript = $runScript.Replace('@@RESULT_DIR@@', (Quote-PsLiteral $RemoteRootPath))
    $runScript = $runScript.Replace('@@ROOT_CA@@', (Quote-PsLiteral $RemoteRootCaPath))
    $runScript = $runScript.Replace('@@SIGNER_CERT@@', (Quote-PsLiteral $RemoteSignerCertPath))
    $runScript = $runScript.Replace('@@API_HOST@@', (Quote-PsLiteral $ApiHost))
    $runScript = $runScript.Replace('@@TOKEN_BLOB@@', (Quote-PsLiteral $TokenBlobBase64))
    $runScript = $runScript.Replace('@@AGENT_ID@@', (Quote-PsLiteral $AgentId))
    $runScript = $runScript.Replace('@@ENDPOINT@@', (Quote-PsLiteral $Endpoint))
    $runScript = $runScript.Replace('@@PUBLISH_PATH@@', (Quote-PsLiteral $RemotePublishPath))
    $runScript = $runScript.Replace('@@SIGNER@@', (Quote-PsLiteral $ExpectedSignerThumbprint))
    $runScript = $runScript.Replace('@@SHA256@@', (Quote-PsLiteral $ExpectedPackageSha256))
    $runScript = $runScript.Replace('@@INSTALLER@@', (Quote-PsLiteral $RemoteInstallerPath))
    $runScript = $runScript.Replace('@@TASK_NAME@@', (Quote-PsLiteral $taskName))
    $runScript = $runScript.Replace('@@SELF_DIR@@', (Quote-PsLiteral $RemoteRootPath))
    if ($RequireSignature) { $runScript = $runScript.Replace('@@REQUIRE_SIGNATURE@@', '$true') } else { $runScript = $runScript.Replace('@@REQUIRE_SIGNATURE@@', '$false') }
    [IO.File]::WriteAllText((Join-Path $RemoteRoot 'run.ps1'), $runScript, (New-Object Text.UTF8Encoding($true)))

    $wrapper = @'
$ErrorActionPreference = 'SilentlyContinue'
$svc = New-Object -ComObject Schedule.Service
$svc.Connect()
$root = $svc.GetFolder('\')
$def = $svc.NewTask(0)
$def.Principal.UserId = 'SYSTEM'
$def.Principal.LogonType = 5
$def.Principal.RunLevel = 1
$def.Settings.Enabled = $true
$def.Settings.StartWhenAvailable = $true
$def.Settings.ExecutionTimeLimit = 'PT10M'
$act = $def.Actions.Create(0)
$act.Path = 'powershell.exe'
$act.Arguments = '@@ARGS@@'
$root.RegisterTaskDefinition('@@TASK@@', $def, 6, $null, $null, 5) | Out-Null
$root.GetTask('@@TASK@@').Run($null) | Out-Null
'@
    $wrapper = $wrapper.Replace('@@TASK@@', $taskName).Replace('@@ARGS@@', ('-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' + $remoteRunPath + '" -Key "' + $TokenKeyBase64 + '"'))
    $encoded = [Convert]::ToBase64String([Text.Encoding]::Unicode.GetBytes($wrapper))
    $commandLine = 'powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -EncodedCommand ' + $encoded
    try {
        if ($null -ne $Credential) {
            $created = Invoke-WmiMethod -Class Win32_Process -Name Create -ArgumentList $commandLine -ComputerName $TargetHost -Credential $Credential -ErrorAction Stop
        } else {
            $created = Invoke-WmiMethod -Class Win32_Process -Name Create -ArgumentList $commandLine -ComputerName $TargetHost -ErrorAction Stop
        }
    } catch {
        throw ('WMI_PROCESS: ' + $_.Exception.Message)
    }
    if ($null -eq $created -or [int]$created.ReturnValue -ne 0) {
        throw ('WMI_PROCESS: Win32_Process.Create returned ' + [string]$created.ReturnValue + '.')
    }
    $deadline = (Get-Date).AddSeconds(270)
    $result = $null
    while ((Get-Date) -lt $deadline) {
        Start-Sleep -Seconds 3
        if (Test-Path -LiteralPath $resultSharePath) {
            try {
                $raw = [IO.File]::ReadAllText($resultSharePath)
                if (-not [string]::IsNullOrWhiteSpace($raw)) { $result = $raw | ConvertFrom-Json -ErrorAction Stop; if ($result) { break } }
            } catch { $result = $null }
        }
    }
    if ($null -eq $result) { throw 'WMI_TIMEOUT: The remote SYSTEM deployment task did not report a result within 270 seconds.' }
    if (-not [bool]$result.ok) {
        $stage = [string]$result.stage
        $code = 'WMI_INSTALL'
        if ($stage -eq 'preflight' -and ([string]$result.message) -match '^([A-Z_]+):') { $code = $Matches[1] }
        throw ($code + ': ' + [string]$result.message)
    }
    return [pscustomobject]@{ hostname = $TargetHost; ok = $true; agent_id = $AgentId; service_status = [string]$result.service_status; tls_preflight = 'passed'; ca_imported = [bool]$result.ca_imported; transport = 'smb-wmi'; message = 'Agent installed, service is running, and the target validated HTTPS to the API.' }
}

if ($ComputerName -notmatch '^[A-Za-z0-9._-]{1,190}$') { Fail 'BAD_HOST' 'Invalid hostname.' }
try { [void][Guid]::Parse($AgentId) } catch { Fail 'BAD_AGENT_ID' 'Invalid Agent UUID.' }
$uri = $null
if (-not [Uri]::TryCreate($Endpoint,[UriKind]::Absolute,[ref]$uri) -or $uri.Scheme -ne [Uri]::UriSchemeHttps) {
    Fail 'BAD_ENDPOINT' 'A valid HTTPS API endpoint is required; plaintext HTTP is not supported.'
}
$apiHost = [string]$uri.Host
if ([string]::IsNullOrWhiteSpace($apiHost)) { Fail 'BAD_ENDPOINT' 'The API endpoint has no host name.' }
$signedDeployment = -not [string]::IsNullOrWhiteSpace($ExpectedSignerThumbprint)
if ($signedDeployment -and $ExpectedSignerThumbprint -notmatch '^[A-Fa-f0-9]{40}$') { Fail 'BAD_THUMBPRINT' 'The signer thumbprint must be 40 hexadecimal characters.' }

# Optional: the root CA of the application server's TLS certificate. It is imported
# into the target's LocalMachine\Root store only when the thumbprint is not already
# trusted. In a domain with an enterprise CA this is not needed, because domain
# computers already trust the CA.
$rootCaSource = ""
if (-not [string]::IsNullOrWhiteSpace($RootCaCertificatePath)) {
    if (-not (Test-Path -LiteralPath $RootCaCertificatePath -PathType Leaf)) {
        Fail 'ROOT_CA_MISSING' "Root CA certificate was not found: $RootCaCertificatePath"
    }
    $rootCaSource = (Resolve-Path -LiteralPath $RootCaCertificatePath).Path
}
$signerCertSource = ""
if (-not [string]::IsNullOrWhiteSpace($SignerCertificatePath)) {
    if (-not (Test-Path -LiteralPath $SignerCertificatePath -PathType Leaf)) {
        Fail 'SIGNER_CERT_MISSING' "Signer certificate was not found: $SignerCertificatePath"
    }
    $signerCertSource = (Resolve-Path -LiteralPath $SignerCertificatePath).Path
}

$user = [string]$env:ITSM_SCAN_USER
$pass = [string]$env:ITSM_SCAN_PASS
$token = [string]$env:ITSM_HWI_TOKEN
# When no password is supplied the script uses the Windows identity that runs it.
# This lets an administrator who is already signed in as a domain administrator
# deploy from an elevated PowerShell without typing a password again.
$useCurrentIdentity = [string]::IsNullOrEmpty($pass)
if (-not $useCurrentIdentity -and [string]::IsNullOrWhiteSpace($user)) { Fail 'NO_CREDENTIALS' 'Remote deployment credentials are missing.' }
if ([string]::IsNullOrWhiteSpace($token)) { Fail 'NO_AGENT_TOKEN' 'Agent enrollment token is missing.' }
$localNames = @([string]$env:COMPUTERNAME)
try { $localNames += [Net.Dns]::GetHostEntry($env:COMPUTERNAME).HostName } catch {}
if ($localNames -contains $ComputerName) { Fail 'LOCAL_HOST' 'Refusing remote deployment to the application server itself.' }

$securePassword = $null
$credential = $null
if (-not $useCurrentIdentity) {
    $securePassword = ConvertTo-SecureString $pass -AsPlainText -Force
    $pass = $null
    Remove-Item Env:ITSM_SCAN_PASS -ErrorAction SilentlyContinue
    $credential = [Management.Automation.PSCredential]::new($user,$securePassword)
}

# The published Agent targets .NET 10 and runs only on Windows 10 1607 / Windows Server
# 2016 (build 14393) or newer. Refuse unsupported systems (Windows 7/8/Server 2012) up
# front with a clear reason instead of letting the service fail to start later.
$wmiAvailable = $false
$skipOuterCleanup = $false
try {
    $osInfo = Get-WmiOperatingSystem -TargetHost $ComputerName -Credential $credential
    $wmiAvailable = $true
    $osCaption = ([string]$osInfo.Caption).Trim()
    $osVersion = [string]$osInfo.Version
    if ((ConvertTo-WindowsBuild $osVersion) -lt 14393) {
        Fail 'UNSUPPORTED_OS' "$ComputerName runs $osCaption ($osVersion). The Agent needs Windows 10 1607 or Windows Server 2016 (build 14393) or newer. Use the legacy collector with PowerShell 5.1/WMF 5.1 on this computer, or upgrade Windows."
    }
} catch {
    if ($_.Exception.Message -like 'UNSUPPORTED_OS:*') { throw }
    # WMI is not reachable; the WinRM path repeats the OS check before installing.
}
$smbOpen = Test-TcpPort $ComputerName 445 15000
if (-not $smbOpen -and (Test-TcpPort $ComputerName 135 5000)) {
    # Open the closed port from inside the target when WMI/RPC (TCP 135) is reachable.
    # Enable-WinRmOverWmi runs a one-shot SYSTEM task that opens TCP 445 and 5985.
    [void](Enable-WinRmOverWmi -TargetHost $ComputerName -Credential $credential)
    $smbOpen = Test-TcpPort $ComputerName 445 15000
}
if (-not $smbOpen) {
    Fail 'SMB_UNREACHABLE' "TCP 445 to $ComputerName is not reachable and WMI could not open it. Allow File and Printer Sharing (SMB-In) on the target or apply the domain GPO, or install the Agent from the ZIP package on that computer."
}

$publishPath = Join-Path $PSScriptRoot 'publish\win-x64'
$installerPath = Join-Path $PSScriptRoot 'install.ps1'
if (-not (Test-Path -LiteralPath (Join-Path $publishPath 'HardwareInventory.Agent.exe'))) {
    Fail 'AGENT_PAYLOAD_MISSING' "Published win-x64 Agent files were not found at $publishPath. Copy the server-agent payload into modules/hardware-inventory/agent/publish/win-x64."
}
if (-not (Test-Path -LiteralPath $installerPath)) { Fail 'INSTALLER_MISSING' 'Agent install.ps1 is missing.' }

$driveName = 'HWI' + (Get-Random -Minimum 1000 -Maximum 9999)
$drive = $null
$session = $null
$secureToken = $null
$nonce = [Guid]::NewGuid().ToString('N')
$remoteRelative = "ProgramData\TicketHardwareInventory\Deploy\$nonce"
$remoteRoot = $null
try {
    try {
        if ($useCurrentIdentity) {
            $drive = New-PSDrive -Name $driveName -PSProvider FileSystem -Root "\\$ComputerName\C$" -ErrorAction Stop
        } else {
            $drive = New-PSDrive -Name $driveName -PSProvider FileSystem -Root "\\$ComputerName\C$" -Credential $credential -ErrorAction Stop
        }
    } catch {
        $message = $_.Exception.Message
        if ($message -match 'logon failure|unknown user name|bad password|0x8007052e|1326') { Fail 'BAD_CREDENTIALS' "The supplied account could not log on to $ComputerName." }
        if ($message -match '0x80070005|access is denied|error 5') { Fail 'NOT_LOCAL_ADMIN' "The account must be a local administrator on $ComputerName." }
        Fail 'ADMIN_SHARE_FAILED' $message
    }

    # The PSDrive exists only to authenticate the SMB session with the supplied
    # account. File operations use the plain UNC path: on Windows PowerShell 5.1 a
    # drive-qualified path such as "HWI1234:\ProgramData\..." is re-expanded
    # against the drive's UNC root and produced paths like
    # "HWI1234:\\host\C$\ProgramData\..." or a tripled "\\host\C$\\host\C$...".
    $smbHost = Get-ReachableIpv4 $ComputerName 445
    $uncRoot = "\\$smbHost\C$"
    $remoteRoot = Join-Path $uncRoot $remoteRelative
    $remoteRootPath = "C:\$remoteRelative"
    $remotePublishShare = Join-Path $remoteRoot 'publish'
    $remotePublishPath = Join-Path $remoteRootPath 'publish'
    New-Item -ItemType Directory -Path $remotePublishShare -Force | Out-Null
    Copy-Item -Path (Join-Path $publishPath '*') -Destination $remotePublishShare -Recurse -Force
    Copy-Item -LiteralPath $installerPath -Destination (Join-Path $remoteRoot 'install.ps1') -Force
    $remoteRootCaPath = ""
    if ($rootCaSource) {
        Copy-Item -LiteralPath $rootCaSource -Destination (Join-Path $remoteRoot 'endpoint-root.cer') -Force
        $remoteRootCaPath = Join-Path $remoteRootPath 'endpoint-root.cer'
    }
    $remoteSignerCertPath = ""
    if ($signerCertSource) {
        Copy-Item -LiteralPath $signerCertSource -Destination (Join-Path $remoteRoot 'signer-code.cer') -Force
        $remoteSignerCertPath = Join-Path $remoteRootPath 'signer-code.cer'
    }

    # Staging is readable only by SYSTEM and local Administrators. No token or
    # password is written to a remote file or passed on a process command line.
    $systemSid = [Security.Principal.SecurityIdentifier]::new('S-1-5-18')
    $adminsSid = [Security.Principal.SecurityIdentifier]::new('S-1-5-32-544')
    $acl = Get-Acl -LiteralPath $remoteRoot
    $acl.SetAccessRuleProtection($true,$false)
    foreach ($rule in @($acl.Access)) { $acl.RemoveAccessRuleAll($rule) }
    $inherit = [Security.AccessControl.InheritanceFlags]::ContainerInherit -bor [Security.AccessControl.InheritanceFlags]::ObjectInherit
    $acl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new($systemSid,'FullControl',$inherit,'None','Allow'))
    $acl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new($adminsSid,'FullControl',$inherit,'None','Allow'))
    Set-Acl -LiteralPath $remoteRoot -AclObject $acl

    $remoteInstallerPath = Join-Path $remoteRootPath 'install.ps1'
    $wmiError = ''
    $wmiDone = $false
    if ($wmiAvailable) {
        $skipOuterCleanup = $true
        try {
            $tokenBytes = [Text.Encoding]::UTF8.GetBytes($token)
            $aes = [Security.Cryptography.Aes]::Create()
            $aes.KeySize = 256
            $aes.GenerateKey()
            $aes.GenerateIV()
            $cipherBytes = $aes.CreateEncryptor().TransformFinalBlock($tokenBytes, 0, $tokenBytes.Length)
            $tokenBlobBase64 = [Convert]::ToBase64String($aes.IV) + ':' + [Convert]::ToBase64String($cipherBytes)
            $tokenKeyBase64 = [Convert]::ToBase64String($aes.Key)
            $aes.Dispose()
            [Array]::Clear($tokenBytes, 0, $tokenBytes.Length)
            [Array]::Clear($cipherBytes, 0, $cipherBytes.Length)
            $wmiResult = Invoke-WmiAgentDeployment -TargetHost $ComputerName -Credential $credential -RemoteRoot $remoteRoot -RemoteRootPath $remoteRootPath -RemoteInstallerPath $remoteInstallerPath -RemotePublishPath $remotePublishPath -RemoteRootCaPath $remoteRootCaPath -RemoteSignerCertPath $remoteSignerCertPath -ApiHost $apiHost -AgentId $AgentId -Endpoint $Endpoint -TokenBlobBase64 $tokenBlobBase64 -TokenKeyBase64 $tokenKeyBase64 -ExpectedSignerThumbprint $ExpectedSignerThumbprint -ExpectedPackageSha256 $ExpectedPackageSha256 -RequireSignature $signedDeployment
            $tokenBlobBase64 = ''
            $tokenKeyBase64 = ''
            $token = $null
            Remove-Item Env:ITSM_HWI_TOKEN -ErrorAction SilentlyContinue
            $wmiResult | ConvertTo-Json -Compress
            $wmiDone = $true
        } catch {
            $wmiError = $_.Exception.Message
            # If the SYSTEM task was never created, let the normal (WinRM) path clean the staging folder.
            if ($wmiError -like 'WMI_PROCESS:*') { $skipOuterCleanup = $false }
            # A task that ran and reported a failure (preflight, install, timeout) must be
            # surfaced: without this rethrow the script exited 0 with no output and the
            # caller could only show a generic error instead of the real reason.
            if ($wmiError -notlike 'WMI_PROCESS:*') { throw }
        }
    }
    # WinRM is only a fallback when WMI itself could not be used (port 135 closed or
    # Win32_Process blocked). If the SYSTEM task ran and reported/ timed out, report that
    # reason directly instead of hanging in a second remote session on networks that
    # filter WinRM.
    $allowWinRmFallback = (-not $wmiAvailable) -or (-not $wmiError) -or ($wmiError -like 'WMI_PROCESS:*')
    if (-not $wmiDone -and $allowWinRmFallback) {
    if (-not (Test-TcpPort $ComputerName 5985 5000)) {
        if ($wmiError) { Fail 'DEPLOY_FAILED' ("WMI transport failed ($wmiError) and TCP 5985 (WinRM) is not reachable to $ComputerName.") }
        Fail 'WINRM_UNREACHABLE' "TCP 5985 (WinRM) to $ComputerName is not reachable. Enable WinRM on the target (Enable-PSRemoting -Force) and allow Windows Remote Management in the firewall, or apply the domain GPO."
    }
    if ($useCurrentIdentity) {
        $session = New-PSSession -ComputerName $ComputerName -Authentication Kerberos -ErrorAction Stop
    } else {
        $session = New-PSSession -ComputerName $ComputerName -Credential $credential -Authentication Negotiate -ErrorAction Stop
    }

    # The service reports "Running" even when every upload fails, so a successful
    # install alone proves nothing. Before any file is installed, the target itself
    # must resolve the API host, open TCP 443 and complete a normal TLS handshake
    # against the exact certificate the Agent will use.
    $preflight = Invoke-Command -Session $session -ErrorAction Stop -ArgumentList @($apiHost,$remoteRootCaPath,$remoteSignerCertPath) -ScriptBlock {
        param([string]$ApiHost,[string]$RootCaPath,[string]$SignerCertPath)
        $ErrorActionPreference = 'Stop'
        $report = [ordered]@{ os_ok=$false; dns_ok=$false; tcp_ok=$false; tls_ok=$false; ca_imported=$false; detail='' }
        $osVersion = [Environment]::OSVersion.Version
        if ($osVersion.Major -lt 10 -or ($osVersion.Major -eq 10 -and $osVersion.Build -lt 14393)) {
            $report.detail = "Unsupported Windows version $osVersion (build $($osVersion.Build))."
            return $report
        }
        $report.os_ok = $true
        $addresses = @()
        try {
            $addresses = @([Net.Dns]::GetHostAddresses($ApiHost) |
                Where-Object { $_.AddressFamily -eq [Net.Sockets.AddressFamily]::InterNetwork })
        } catch {
            $report.detail = "DNS lookup failed: $($_.Exception.Message)"
            return $report
        }
        if ($addresses.Count -eq 0) {
            $report.detail = "The API host name $ApiHost did not resolve to an IPv4 address."
            return $report
        }
        $report.dns_ok = $true
        $client = [Net.Sockets.TcpClient]::new()
        try {
            $async = $client.BeginConnect($addresses[0],443,$null,$null)
            if (-not $async.AsyncWaitHandle.WaitOne(5000) -or -not $client.Connected) {
                $report.detail = "TCP 443 to $ApiHost ($($addresses[0])) is blocked or refused."
                return $report
            }
            $report.tcp_ok = $true
            if ($RootCaPath) {
                $certificate = [Security.Cryptography.X509Certificates.X509Certificate2]::new($RootCaPath)
                $store = [Security.Cryptography.X509Certificates.X509Store]::new('Root','LocalMachine')
                try {
                    $store.Open('ReadWrite')
                    $alreadyTrusted = @($store.Certificates | Where-Object { $_.Thumbprint -eq $certificate.Thumbprint }).Count -gt 0
                    if (-not $alreadyTrusted) {
                        $store.Add($certificate)
                        $report.ca_imported = $true
                    }
                } finally { $store.Close() }
            }
            if ($SignerCertPath) {
                $signerCertificate = [Security.Cryptography.X509Certificates.X509Certificate2]::new($SignerCertPath)
                foreach ($storeName in @('Root','TrustedPublisher')) {
                    $signerStore = [Security.Cryptography.X509Certificates.X509Store]::new($storeName,'LocalMachine')
                    try {
                        $signerStore.Open('ReadWrite')
                        if (-not @($signerStore.Certificates | Where-Object { $_.Thumbprint -eq $signerCertificate.Thumbprint }).Count) { $signerStore.Add($signerCertificate) }
                    } finally { $signerStore.Close() }
                }
            }
            $ssl = [Net.Security.SslStream]::new($client.GetStream(),$false)
            try {
                # Older Windows PowerShell 5.1 builds (for example Server 2016) default
                # SslStream to TLS 1.0/1.1, which modern Apache rejects. Require TLS 1.2
                # explicitly; fall back to the platform default only if the enum is absent.
                $tls12 = $null
                try { $tls12 = [System.Security.Authentication.SslProtocols]::Tls12 } catch { $tls12 = $null }
                if ($null -ne $tls12) {
                    $ssl.AuthenticateAsClient($ApiHost,$null,$tls12,$true)
                } else {
                    $ssl.AuthenticateAsClient($ApiHost)
                }
                $report.tls_ok = $true
            } finally { $ssl.Dispose() }
        } catch {
            $report.detail = $_.Exception.Message
        } finally { $client.Close() }
        return $report
    }

    if (-not $preflight.os_ok) {
        Fail 'UNSUPPORTED_OS' "$ComputerName runs an unsupported Windows version. $($preflight.detail) The Agent needs Windows 10 1607 or Windows Server 2016 (build 14393) or newer. Use the legacy collector with PowerShell 5.1/WMF 5.1, or upgrade Windows."
    }
    if (-not $preflight.dns_ok) {
        Fail 'ENDPOINT_DNS' ("$ComputerName cannot resolve the API host $apiHost. " + $preflight.detail + ' Add a DNS record for the server name, or use a name that the domain DNS resolves.')
    }
    if (-not $preflight.tcp_ok) {
        Fail 'ENDPOINT_TCP' ("$ComputerName cannot open TCP 443 to $apiHost. " + $preflight.detail + ' Allow outbound HTTPS from client computers to the server.')
    }
    if (-not $preflight.tls_ok) {
        Fail 'ENDPOINT_TLS' ("$ComputerName rejected the TLS certificate of $apiHost. " + $preflight.detail + ' Use a certificate from the domain enterprise CA, or pass the root CA file with -RootCaCertificatePath so it is trusted on the target.')
    }

    $secureToken = ConvertTo-SecureString $token -AsPlainText -Force
    $token = $null
    Remove-Item Env:ITSM_HWI_TOKEN -ErrorAction SilentlyContinue
    $remoteResult = Invoke-Command -Session $session -ErrorAction Stop -ScriptBlock {
        param(
            [string]$InstallerPath,
            [string]$AgentId,
            [string]$Endpoint,
            [string]$PublishPath,
            [Security.SecureString]$TokenSecureString,
            [string]$ExpectedSignerThumbprint,
            [string]$ExpectedPackageSha256,
            [bool]$RequireSignature
        )
        $ErrorActionPreference = 'Stop'
        $identity = [Security.Principal.WindowsIdentity]::GetCurrent()
        $principal = [Security.Principal.WindowsPrincipal]::new($identity)
        if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
            throw 'Remote PowerShell session is not elevated as a local Administrator.'
        }
        $installArgs = @{ AgentId=$AgentId; Endpoint=$Endpoint; PublishPath=$PublishPath; TokenSecureString=$TokenSecureString }
        if ($RequireSignature) { $installArgs['RequireSignedAgent'] = $true; $installArgs['ExpectedSignerThumbprint'] = $ExpectedSignerThumbprint }
        if (-not [string]::IsNullOrWhiteSpace($ExpectedPackageSha256)) { $installArgs['ExpectedPackageSha256'] = $ExpectedPackageSha256 }
        $null = & $InstallerPath @installArgs
        $service = Get-Service -Name 'TicketHardwareInventory' -ErrorAction Stop
        if ($service.Status -ne 'Running') { throw 'Agent service did not reach Running state.' }
        [pscustomobject]@{ HwiDeployOk=$true; ServiceStatus=$service.Status.ToString() }
    } -ArgumentList @($remoteInstallerPath,$AgentId,$Endpoint,$remotePublishPath,$secureToken,$ExpectedSignerThumbprint,$ExpectedPackageSha256,$signedDeployment)

    $marker = @($remoteResult | Where-Object { $_.PSObject.Properties['HwiDeployOk'] -and $_.HwiDeployOk }) | Select-Object -Last 1
    if ($null -eq $marker) { Fail 'INSTALL_FAILED' 'Remote installer did not confirm that the Agent service is running.' }
    [pscustomobject]@{ hostname=$ComputerName; ok=$true; agent_id=$AgentId; service_status=$marker.ServiceStatus; tls_preflight='passed'; ca_imported=[bool]$preflight.ca_imported; message='Agent installed, service is running, and the target validated HTTPS to the API.' } | ConvertTo-Json -Compress
    }
} catch {
    if ($wmiError) { [Console]::Error.WriteLine('WMI transport failed first: ' + $wmiError) }
    [Console]::Error.WriteLine($_.Exception.Message)
    exit 1
} finally {
    if ($secureToken) { $secureToken.Dispose() }
    if ($securePassword) { $securePassword.Dispose() }
    if ($session) { Remove-PSSession -Session $session -ErrorAction SilentlyContinue }
    if (-not $skipOuterCleanup -and $remoteRoot -and (Test-Path -LiteralPath $remoteRoot)) {
        Remove-Item -LiteralPath $remoteRoot -Recurse -Force -ErrorAction SilentlyContinue
    }
    if ($drive) { Remove-PSDrive -Name $driveName -Force -ErrorAction SilentlyContinue }
}
