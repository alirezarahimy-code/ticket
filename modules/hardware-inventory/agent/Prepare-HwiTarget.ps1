[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][string]$ComputerName
)
# Open the ports the Hardware Inventory Agent needs on one target computer.
# The only remote channel this script relies on is WMI/RPC (TCP 135) with a local
# Administrator account: it asks WMI to start a one-shot SYSTEM task that enables
# WinRM, starts the WinRM service and opens the firewall rules (5985, 445, 135).
# If WinRM (TCP 5985) is already reachable the script reports success without
# touching the target. No credential is written to a remote file.
$ErrorActionPreference = "Stop"
$utf8 = [Text.UTF8Encoding]::new($false)
[Console]::OutputEncoding = $utf8
function Fail([string]$Code,[string]$Message) { throw ($Code + ': ' + $Message) }
function Test-TcpPort([string]$TargetHost, [int]$Port, [int]$TimeoutMs) {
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

if ($ComputerName -notmatch '^[A-Za-z0-9._-]{1,190}$') { Fail 'BAD_HOST' "Invalid hostname." }

$user = [string]$env:ITSM_SCAN_USER
$pass = [string]$env:ITSM_SCAN_PASS
$useCurrentIdentity = [string]::IsNullOrEmpty($pass)
if (-not $useCurrentIdentity -and [string]::IsNullOrWhiteSpace($user)) { Fail 'NO_CREDENTIALS' "Remote credentials are missing." }
$localNames = @([string]$env:COMPUTERNAME)
try { $localNames += [Net.Dns]::GetHostEntry($env:COMPUTERNAME).HostName } catch {}
if ($localNames -contains $ComputerName) { Fail 'LOCAL_HOST' "Refusing to prepare the application server itself." }

$credential = $null
$securePassword = $null
try {
    if (-not $useCurrentIdentity) {
        $securePassword = ConvertTo-SecureString $pass -AsPlainText -Force
        $pass = $null
        Remove-Item Env:ITSM_SCAN_PASS -ErrorAction SilentlyContinue
        $credential = [Management.Automation.PSCredential]::new($user, $securePassword)
    }

    $result = [ordered]@{ ok = $false; hostname = $ComputerName; winrm_open = $false; opened = @(); message = '' }

    # WinRM is already open: use it to make sure the SMB/RPC firewall rules exist,
    # then report which of the three ports really answer. A failure here never
    # downgrades the already-open WinRM result.
    if (Test-TcpPort $ComputerName 5985 4000) {
        $adjusted = $false
        if (-not (Test-TcpPort $ComputerName 445 2500)) {
            $rules = @'
$ErrorActionPreference = 'SilentlyContinue'
foreach ($p in @(5985, 445, 135)) {
    & netsh.exe advfirewall firewall add rule name="ITSM HWI Target $p" dir=in action=allow protocol=TCP localport=$p profile=any | Out-Null
}
'@
            try {
                if ($null -ne $credential) {
                    Invoke-Command -ComputerName $ComputerName -Credential $credential -ScriptBlock { param($code) & ([ScriptBlock]::Create($code)) } -ArgumentList $rules -ErrorAction Stop | Out-Null
                } else {
                    Invoke-Command -ComputerName $ComputerName -ScriptBlock { param($code) & ([ScriptBlock]::Create($code)) } -ArgumentList $rules -ErrorAction Stop | Out-Null
                }
                $adjusted = $true
            } catch { }
        }
        $openNow = @()
        foreach ($p in @(5985, 445, 135)) {
            if (Test-TcpPort $ComputerName $p 2500) { $openNow += [string]$p }
        }
        $result.ok = $true
        $result.winrm_open = $true
        $result.opened = $openNow
        $result.message = "WinRM (TCP 5985) was already reachable; open ports: " + ($openNow -join ', ') + "."
        if ($adjusted -and ($openNow -contains '445')) { $result.message += " Firewall rules for TCP 5985/445/135 were added over WinRM." }
        $result | ConvertTo-Json -Depth 5 -Compress
        exit 0
    }

    if (-not (Test-TcpPort $ComputerName 135 5000)) {
        Fail 'RPC_UNREACHABLE' "TCP 135 (WMI/RPC) to $ComputerName is not reachable, so the port cannot be opened remotely. Enable WMI-In / Remote Service Management on the target, or run the preparation script locally on that computer."
    }

    $nonce = [Guid]::NewGuid().ToString('N').Substring(0, 8)
    $taskName = 'ITSM-HwiPrep-' + $nonce
    $bootstrap = @'
$ErrorActionPreference = 'SilentlyContinue'
try { winrm quickconfig -q } catch {}
try { Enable-PSRemoting -Force -SkipNetworkProfileCheck } catch { try { Enable-PSRemoting -Force } catch {} }
try { Set-Service -Name WinRM -StartupType Automatic } catch {}
try { Start-Service -Name WinRM } catch {}
foreach ($p in @(5985, 445, 135)) {
    try { & netsh.exe advfirewall firewall add rule name="ITSM HWI Target $p" dir=in action=allow protocol=TCP localport=$p profile=any } catch {}
}
try { & netsh.exe advfirewall firewall add rule name="ITSM HWI Target WMI" dir=in action=allow program="%SystemRoot%\System32\svchost.exe" service="Winmgmt" profile=any } catch {}
try { Remove-Item -LiteralPath $PSCommandPath -Force } catch {}
try {
    $svc = New-Object -ComObject Schedule.Service
    $svc.Connect()
    $svc.GetFolder('\').DeleteTask('ITSM-HwiPrep-__NONCE__', 0)
} catch {}
'@
    $bootstrap = $bootstrap.Replace('__NONCE__', $nonce)
    $bootstrapBase64 = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($bootstrap))
    $wrapper = @'
$ErrorActionPreference = 'SilentlyContinue'
$scriptPath = Join-Path $env:TEMP 'itsm-prep-__NONCE__.ps1'
[IO.File]::WriteAllText($scriptPath, [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String('__BOOT__')))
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
        if ($null -ne $credential) {
            $created = Invoke-WmiMethod -Class Win32_Process -Name Create -ArgumentList $commandLine -ComputerName $ComputerName -Credential $credential -ErrorAction Stop
        } else {
            $created = Invoke-WmiMethod -Class Win32_Process -Name Create -ArgumentList $commandLine -ComputerName $ComputerName -ErrorAction Stop
        }
    } catch {
        $msg = $_.Exception.Message
        if ($msg -match 'logon failure|unknown user name|bad password|0x8007052e|1326') { Fail 'BAD_CREDENTIALS' "The supplied account could not log on to $ComputerName." }
        if ($msg -match '0x80070005|access is denied|error 5') { Fail 'NOT_LOCAL_ADMIN' "The account must be a local administrator on $ComputerName." }
        Fail 'WMI_PROCESS' $msg
    }
    if ($null -eq $created -or [int]$created.ReturnValue -ne 0) {
        Fail 'WMI_PROCESS' ("Win32_Process.Create returned " + [string]$created.ReturnValue + ".")
    }

    for ($i = 0; $i -lt 45; $i++) {
        Start-Sleep -Seconds 2
        if (Test-TcpPort $ComputerName 5985 2000) {
            $openNow = @()
            foreach ($p in @(5985, 445, 135)) {
                if (Test-TcpPort $ComputerName $p 2000) { $openNow += [string]$p }
            }
            $result.ok = $true
            $result.winrm_open = $true
            $result.opened = $openNow
            $result.message = "WinRM and firewall rules were enabled on $ComputerName; open ports: " + ($openNow -join ', ') + "."
            $result | ConvertTo-Json -Depth 5 -Compress
            exit 0
        }
    }
    Fail 'TIMEOUT' "The preparation task ran but TCP 5985 did not open within 90 seconds."
} finally {
    if ($securePassword) { $securePassword.Dispose() }
}
