[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][string]$ComputerName,
    [Parameter(Mandatory=$true)][string]$AgentId,
    [Parameter(Mandatory=$true)][string]$Endpoint,
    [string]$ExpectedSignerThumbprint = "",
    [string]$ExpectedPackageSha256 = "",
    [switch]$AllowInsecureHttp
)
$ErrorActionPreference = "Stop"
$utf8 = [Text.UTF8Encoding]::new($false)
[Console]::OutputEncoding = $utf8
function Fail([string]$Code,[string]$Message) { throw ($Code + ': ' + $Message) }

if ($ComputerName -notmatch '^[A-Za-z0-9._-]{1,190}$') { Fail 'BAD_HOST' 'Invalid hostname.' }
try { [void][Guid]::Parse($AgentId) } catch { Fail 'BAD_AGENT_ID' 'Invalid Agent UUID.' }
$uri = $null
if (-not [Uri]::TryCreate($Endpoint,[UriKind]::Absolute,[ref]$uri) -or $uri.Scheme -notin @('https','http')) { Fail 'BAD_ENDPOINT' 'A valid http(s) API endpoint is required.' }
if ($uri.Scheme -ne 'https' -and -not $AllowInsecureHttp) { Fail 'BAD_ENDPOINT' 'HTTPS API endpoint is required (enable the plain-HTTP policy in the module settings to allow http).' }
$signedDeployment = -not [string]::IsNullOrWhiteSpace($ExpectedSignerThumbprint)
if ($signedDeployment -and $ExpectedSignerThumbprint -notmatch '^[A-Fa-f0-9]{40}$') { Fail 'BAD_THUMBPRINT' 'The signer thumbprint must be 40 hexadecimal characters.' }

$user = [string]$env:ITSM_SCAN_USER
$pass = [string]$env:ITSM_SCAN_PASS
$token = [string]$env:ITSM_HWI_TOKEN
if ([string]::IsNullOrWhiteSpace($user) -or [string]::IsNullOrEmpty($pass)) { Fail 'NO_CREDENTIALS' 'Remote deployment credentials are missing.' }
if ([string]::IsNullOrWhiteSpace($token)) { Fail 'NO_AGENT_TOKEN' 'Agent enrollment token is missing.' }
$localNames = @([string]$env:COMPUTERNAME)
try { $localNames += [Net.Dns]::GetHostEntry($env:COMPUTERNAME).HostName } catch {}
if ($localNames -contains $ComputerName) { Fail 'LOCAL_HOST' 'Refusing remote deployment to the application server itself.' }

$securePassword = ConvertTo-SecureString $pass -AsPlainText -Force
$pass = $null
Remove-Item Env:ITSM_SCAN_PASS -ErrorAction SilentlyContinue
$credential = [Management.Automation.PSCredential]::new($user,$securePassword)
$tcp = [Net.Sockets.TcpClient]::new()
try {
    $async = $tcp.BeginConnect($ComputerName,445,$null,$null)
    if (-not $async.AsyncWaitHandle.WaitOne(5000) -or -not $tcp.Connected) { Fail 'SMB_UNREACHABLE' 'TCP 445 is not reachable.' }
} finally { $tcp.Close() }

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
        $drive = New-PSDrive -Name $driveName -PSProvider FileSystem -Root "\\$ComputerName\C$" -Credential $credential -ErrorAction Stop
    } catch {
        $message = $_.Exception.Message
        if ($message -match 'logon failure|unknown user name|bad password|0x8007052e|1326') { Fail 'BAD_CREDENTIALS' "The supplied account could not log on to $ComputerName." }
        if ($message -match '0x80070005|access is denied|error 5') { Fail 'NOT_LOCAL_ADMIN' "The account must be a local administrator on $ComputerName." }
        Fail 'ADMIN_SHARE_FAILED' $message
    }

    $remoteRoot = Join-Path "$($drive.Name):\" $remoteRelative
    $remoteRootPath = "C:\$remoteRelative"
    $remotePublishShare = Join-Path $remoteRoot 'publish'
    $remotePublishPath = Join-Path $remoteRootPath 'publish'
    New-Item -ItemType Directory -Path $remotePublishShare -Force | Out-Null
    Copy-Item -Path (Join-Path $publishPath '*') -Destination $remotePublishShare -Recurse -Force
    Copy-Item -LiteralPath $installerPath -Destination (Join-Path $remoteRoot 'install.ps1') -Force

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
    $session = New-PSSession -ComputerName $ComputerName -Credential $credential -Authentication Negotiate -ErrorAction Stop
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
            [bool]$RequireSignature,
            [bool]$AllowInsecureHttp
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
        if ($AllowInsecureHttp) { $installArgs['AllowInsecureHttp'] = $true }
        $null = & $InstallerPath @installArgs
        $service = Get-Service -Name 'TicketHardwareInventory' -ErrorAction Stop
        if ($service.Status -ne 'Running') { throw 'Agent service did not reach Running state.' }
        [pscustomobject]@{ HwiDeployOk=$true; ServiceStatus=$service.Status.ToString() }
    } -ArgumentList @($remoteInstallerPath,$AgentId,$Endpoint,$remotePublishPath,$secureToken,$ExpectedSignerThumbprint,$ExpectedPackageSha256,$signedDeployment,$AllowInsecureHttp.IsPresent)

    $marker = @($remoteResult | Where-Object { $_.PSObject.Properties['HwiDeployOk'] -and $_.HwiDeployOk }) | Select-Object -Last 1
    if ($null -eq $marker) { Fail 'INSTALL_FAILED' 'Remote installer did not confirm that the Agent service is running.' }
    [pscustomobject]@{ hostname=$ComputerName; ok=$true; agent_id=$AgentId; service_status=$marker.ServiceStatus; message='Agent installed and service is running.' } | ConvertTo-Json -Compress
} catch {
    [Console]::Error.WriteLine($_.Exception.Message)
    exit 1
} finally {
    if ($secureToken) { $secureToken.Dispose() }
    if ($securePassword) { $securePassword.Dispose() }
    if ($session) { Remove-PSSession -Session $session -ErrorAction SilentlyContinue }
    if ($remoteRoot -and (Test-Path -LiteralPath $remoteRoot)) {
        Remove-Item -LiteralPath $remoteRoot -Recurse -Force -ErrorAction SilentlyContinue
    }
    if ($drive) { Remove-PSDrive -Name $driveName -Force -ErrorAction SilentlyContinue }
}
