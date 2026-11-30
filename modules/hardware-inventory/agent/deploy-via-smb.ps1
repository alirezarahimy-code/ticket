[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][string]$ComputerName,
    [Parameter(Mandatory=$true)][string]$AgentId,
    [Parameter(Mandatory=$true)][string]$Endpoint
)
$ErrorActionPreference = "Stop"
$utf8 = [Text.UTF8Encoding]::new($false)
[Console]::OutputEncoding = $utf8
function Fail([string]$Code,[string]$Message) { throw ($Code + ': ' + $Message) }
if ($ComputerName -notmatch '^[A-Za-z0-9._-]{1,190}$') { Fail 'BAD_HOST' 'Invalid hostname.' }
try { [void][Guid]::Parse($AgentId) } catch { Fail 'BAD_AGENT_ID' 'Invalid Agent UUID.' }
$uri = $null
if (-not [Uri]::TryCreate($Endpoint,[UriKind]::Absolute,[ref]$uri) -or $uri.Scheme -ne 'https') { Fail 'BAD_ENDPOINT' 'HTTPS API endpoint is required.' }
$user = [string]$env:ITSM_SCAN_USER
$pass = [string]$env:ITSM_SCAN_PASS
$token = [string]$env:ITSM_HWI_TOKEN
if ([string]::IsNullOrWhiteSpace($user) -or [string]::IsNullOrEmpty($pass)) { Fail 'NO_CREDENTIALS' 'Remote deployment credentials are missing.' }
if ([string]::IsNullOrWhiteSpace($token)) { Fail 'NO_AGENT_TOKEN' 'Agent enrollment token is missing.' }
if ($ComputerName -ieq $env:COMPUTERNAME) { Fail 'LOCAL_HOST' 'Refusing remote deployment to the application server itself.' }
$securePassword = ConvertTo-SecureString $pass -AsPlainText -Force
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
$nonce = [Guid]::NewGuid().ToString('N')
$taskName = "TicketHwiDeploy_$nonce"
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

    $tokenFileShare = Join-Path $remoteRoot 'enrollment.token'
    $configFileShare = Join-Path $remoteRoot 'deploy.json'
    $bootstrapFile = Join-Path $remoteRoot 'bootstrap.ps1'
    $resultFile = Join-Path $remoteRoot 'result.json'
    $tokenFilePath = Join-Path $remoteRootPath 'enrollment.token'
    $configFilePath = Join-Path $remoteRootPath 'deploy.json'
    $resultFilePath = Join-Path $remoteRootPath 'result.json'
    [IO.File]::WriteAllText($tokenFileShare,$token,$utf8)
    $config = @{ AgentId=$AgentId; Endpoint=$Endpoint; TokenFile=$tokenFilePath; PublishPath=$remotePublishPath; InstallerPath=(Join-Path $remoteRootPath 'install.ps1'); ResultFile=$resultFilePath }
    [IO.File]::WriteAllText($configFileShare,($config | ConvertTo-Json -Compress),$utf8)

    $bootstrap = @'
$ErrorActionPreference = "Stop"
$utf8 = [Text.UTF8Encoding]::new($false)
$config = Get-Content -LiteralPath "__CONFIG__" -Raw | ConvertFrom-Json
$result = @{ ok=$false; error="" }
try {
    $plain = Get-Content -LiteralPath $config.TokenFile -Raw
    $secure = ConvertTo-SecureString $plain -AsPlainText -Force
    $plain = $null
    & $config.InstallerPath -AgentId $config.AgentId -Endpoint $config.Endpoint -PublishPath $config.PublishPath -TokenSecureString $secure
    $result.ok = $true
} catch {
    $result.error = $_.Exception.Message
} finally {
    if ($secure) { $secure.Dispose() }
    Remove-Item -LiteralPath $config.TokenFile -Force -ErrorAction SilentlyContinue
    [IO.File]::WriteAllText($config.ResultFile,($result | ConvertTo-Json -Compress),$utf8)
}
if (-not $result.ok) { exit 1 }
'@
    $bootstrap = $bootstrap.Replace('__CONFIG__',$configFilePath)
    [IO.File]::WriteAllText($bootstrapFile,$bootstrap,$utf8)

    $systemSid = [Security.Principal.SecurityIdentifier]::new('S-1-5-18')
    $adminsSid = [Security.Principal.SecurityIdentifier]::new('S-1-5-32-544')
    $acl = Get-Acl -LiteralPath $remoteRoot
    $acl.SetAccessRuleProtection($true,$false)
    foreach ($rule in @($acl.Access)) { $acl.RemoveAccessRuleAll($rule) }
    $inherit = [Security.AccessControl.InheritanceFlags]::ContainerInherit -bor [Security.AccessControl.InheritanceFlags]::ObjectInherit
    $acl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new($systemSid,'FullControl',$inherit,'None','Allow'))
    $acl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new($adminsSid,'FullControl',$inherit,'None','Allow'))
    Set-Acl -LiteralPath $remoteRoot -AclObject $acl

    $taskPath = Join-Path $remoteRootPath 'bootstrap.ps1'
    $taskCommand = 'powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' + $taskPath + '"'
    $taskPath = "C:\$remoteRelative\bootstrap.ps1"
    $taskSession = New-CimSession -ComputerName $ComputerName -Credential $credential -ErrorAction Stop
    try {
        $action = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument ('-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' + $taskPath + '"')
        $principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
        $settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -ExecutionTimeLimit (New-TimeSpan -Minutes 5)
        $definition = New-ScheduledTask -Action $action -Principal $principal -Settings $settings
        Register-ScheduledTask -CimSession $taskSession -TaskName $taskName -InputObject $definition -Force -ErrorAction Stop | Out-Null
        Start-ScheduledTask -CimSession $taskSession -TaskName $taskName -ErrorAction Stop
    } catch {
        Fail 'TASK_START_FAILED' ("Remote SYSTEM task could not be created or started through authenticated CIM: " + $_.Exception.Message)
    }

    $deadline = [DateTime]::UtcNow.AddMinutes(4)
    $result = $null
    while ([DateTime]::UtcNow -lt $deadline) {
        if (Test-Path -LiteralPath $resultFile) {
            $result = Get-Content -LiteralPath $resultFile -Raw | ConvertFrom-Json
            break
        }
        Start-Sleep -Seconds 2
    }
    if ($null -eq $result) { Fail 'INSTALL_TIMEOUT' 'Remote installer did not return a result within four minutes.' }
    if (-not $result.ok) { Fail 'INSTALL_FAILED' ([string]$result.error) }
    [pscustomobject]@{ hostname=$ComputerName; ok=$true; agent_id=$AgentId; message='Agent installed and service started.' } | ConvertTo-Json -Compress
} catch {
    [Console]::Error.WriteLine($_.Exception.Message)
    exit 1
} finally {
    if ($taskSession) {
        Unregister-ScheduledTask -CimSession $taskSession -TaskName $taskName -Confirm:$false -ErrorAction SilentlyContinue
        Remove-CimSession -CimSession $taskSession -ErrorAction SilentlyContinue
    }
    if ($remoteRoot -and (Test-Path -LiteralPath $remoteRoot)) {
        Remove-Item -LiteralPath $remoteRoot -Recurse -Force -ErrorAction SilentlyContinue
    }
    if ($drive) { Remove-PSDrive -Name $driveName -Force -ErrorAction SilentlyContinue }
}
