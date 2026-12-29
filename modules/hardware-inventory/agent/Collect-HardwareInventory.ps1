<#
.SYNOPSIS
  Local hardware/software inventory collector for the Ticket "Hardware Inventory" module.

.DESCRIPTION
  Runs ON the computer (as SYSTEM from a scheduled task, or by hand), reads WMI/CIM and the
  registry locally and writes ONE JSON document (schema_version 1) that the Ticket server
  imports. No remote DCOM/WinRM session, no password and no HTTPS endpoint are involved.
  Works on Windows PowerShell 3.0+ (Windows 7 SP1 / Server 2008 R2 and newer).

  Delivery: the document is first written to a local outbox and then copied to the shared
  inbox (-InboxPath). If the server is unreachable it stays in the outbox and is retried on
  the next run (offline outbox).

  Derived work notice
  -------------------
  The disk selection and serial rules (MSFT_PhysicalDisk before Win32_DiskDrive, AdapterSerialNumber
  then SerialNumber, first token, VirtualBox hex serial decoding) are ported from GLPI Agent,
  lib/GLPI/Agent/Task/Inventory/Win32/Storages.pm, commit 012b1ff,
  https://github.com/glpi-project/glpi-agent  (GNU GPL v2). This file is therefore distributed
  under GPL v2 as well; see THIRD-PARTY-NOTICES.md.

.PARAMETER InboxPath   Shared folder that receives the JSON (e.g. \\SERVER\hwi-inbox$). Default: config.json next to this script.
.PARAMETER OutFile     Write the JSON to this file only (manual test); nothing is sent.
.PARAMETER PrintOnly   Print the JSON to the console only.
.PARAMETER JitterSeconds  Random delay before collecting (spreads the load of many PCs). Default: config.json or 0.
#>
[CmdletBinding()]
param(
  [string]$InboxPath = '',
  [string]$OutFile = '',
  [switch]$PrintOnly,
  [int]$JitterSeconds = -1
)

$ErrorActionPreference = 'Continue'
# %ProgramData% is not always C:\ProgramData; Path.Combine never validates the drive (Join-Path does).
$programData = $env:ProgramData
if ([string]::IsNullOrWhiteSpace($programData)) { $programData = [System.IO.Path]::GetTempPath() }
$script:BaseDir = [System.IO.Path]::Combine($programData, 'TicketHardwareInventory')
$script:OutboxDir = [System.IO.Path]::Combine($script:BaseDir, 'outbox')
$script:LogFile = [System.IO.Path]::Combine($script:BaseDir, 'collector.log')
$script:Status = [ordered]@{}
$script:CollectorVersion = '1.63.13'

function Write-Log([string]$Message) {
  try {
    if (-not (Test-Path -LiteralPath $script:BaseDir)) { New-Item -ItemType Directory -Path $script:BaseDir -Force | Out-Null }
    if ((Test-Path -LiteralPath $script:LogFile) -and ((Get-Item -LiteralPath $script:LogFile).Length -gt 1048576)) {
      Move-Item -LiteralPath $script:LogFile -Destination ($script:LogFile + '.old') -Force
    }
    Add-Content -LiteralPath $script:LogFile -Value ((Get-Date).ToString('yyyy-MM-dd HH:mm:ss') + ' ' + $Message)
  } catch { }
  if ($PrintOnly -or $OutFile) { Write-Host $Message }
}

function Get-IsoNow { (Get-Date).ToUniversalTime().ToString("yyyy-MM-dd'T'HH:mm:ss'Z'") }

# Keep scalars as scalars and arrays as arrays (a single-element array must stay an array in JSON).
function ConvertTo-Plain($Value) {
  if ($null -eq $Value) { return $null }
  if ($Value -is [string]) { return $Value }
  if ($Value -is [bool]) { return $Value }
  if ($Value -is [datetime]) { return $Value.ToString("yyyy-MM-dd'T'HH:mm:ss") }
  if ($Value -is [array]) {
    $items = New-Object System.Collections.ArrayList
    foreach ($x in $Value) { if ($null -eq $x) { [void]$items.Add($null) } else { [void]$items.Add([string]$x) } }
    return ,@($items.ToArray())
  }
  if ($Value.GetType().IsPrimitive) { return $Value }
  return [string]$Value
}

# One CIM class -> array of ordered rows; the outcome is recorded in collection_status (same keys as the Windows Agent).
function Invoke-Inventory {
  param([string]$Key, [string]$Class, [string[]]$Props, [string]$Namespace = 'root/cimv2', [string]$Filter = '')
  $attempt = Get-IsoNow
  $rows = New-Object System.Collections.ArrayList
  try {
    $q = @{ ClassName = $Class; Namespace = $Namespace; ErrorAction = 'Stop' }
    if ($Filter) { $q['Filter'] = $Filter }
    $items = @(Get-CimInstance @q)
    foreach ($item in $items) {
      $row = [ordered]@{}
      foreach ($p in $Props) {
        $v = $null
        try { $v = $item.$p } catch { $v = $null }
        $row[$p] = ConvertTo-Plain $v
      }
      [void]$rows.Add($row)
    }
    $script:Status[$Key] = [ordered]@{ attempted = $true; ok = $true; count = $rows.Count; last_attempt_at = $attempt; last_success_at = (Get-IsoNow); error = $null }
  } catch {
    $script:Status[$Key] = [ordered]@{ attempted = $true; ok = $false; count = 0; last_attempt_at = $attempt; last_success_at = $null; error = $_.Exception.GetType().Name }
    Write-Log ("WMI query failed: " + $Key + ' - ' + $_.Exception.Message)
  }
  return ,@($rows.ToArray())
}

function Get-First($Rows) {
  $list = @($Rows)
  if ($list.Count -gt 0) { return $list[0] }
  return [ordered]@{}
}

function Get-Text($Row, [string]$Key) {
  if ($null -eq $Row) { return '' }
  $v = $Row[$Key]
  if ($null -eq $v) { return '' }
  return ([string]$v).Trim()
}

# ---- Disks: ported from GLPI Agent Win32/Storages.pm (see notice above) ----
$script:BusTypes = @{ 0 = 'UNKNOWN'; 1 = 'SCSI'; 2 = 'ATAPI'; 3 = 'ATA'; 4 = '1394'; 5 = 'SSA'; 6 = 'Fibre Channel'; 7 = 'USB'; 8 = 'RAID'; 9 = 'iSCSI'; 10 = 'SAS'; 11 = 'SATA'; 12 = 'SD'; 13 = 'MMC'; 15 = 'File-Backed Virtual'; 16 = 'Storage Spaces'; 17 = 'NVMe' }
$script:MediaTypes = @{ '3' = 'HDD'; '4' = 'SSD'; '5' = 'SCM' }

function Get-FirstToken([string]$Value) {
  $t = $Value.Trim()
  if ($t -match '^\S+') { return $Matches[0] }
  return ''
}

# GLPI _decodeSerialNumber: hex words, pair-swapped characters, trailing spaces removed (VirtualBox only).
function ConvertFrom-HexSerial([string]$Serial) {
  if ($Serial -notmatch '^[0-9a-f]+$' -or ($Serial.Length % 4) -ne 0) { return $Serial }
  $chars = New-Object System.Collections.ArrayList
  for ($i = 0; $i -lt $Serial.Length; $i += 2) { [void]$chars.Add([char][Convert]::ToInt32($Serial.Substring($i, 2), 16)) }
  $sb = New-Object System.Text.StringBuilder
  for ($i = 0; ($i + 1) -lt $chars.Count; $i += 2) { [void]$sb.Append($chars[$i + 1]); [void]$sb.Append($chars[$i]) }
  return $sb.ToString().TrimEnd(' ')
}

function Build-Disks($Storage, $Legacy) {
  $storageRows = @($Storage)
  $source = $storageRows
  $sourceName = 'MSFT_PhysicalDisk'
  if ($storageRows.Count -eq 0) { $source = @($Legacy); $sourceName = 'Win32_DiskDrive' }
  $out = New-Object System.Collections.ArrayList
  foreach ($d in $source) {
    $model = Get-Text $d 'Model'
    if ($model -eq '') { $model = Get-Text $d 'Caption' }
    if ($model -eq '') { $model = Get-Text $d 'FriendlyName' }
    $serial = Get-Text $d 'AdapterSerialNumber'
    if ($serial -eq '') { $serial = Get-Text $d 'SerialNumber' }
    $serial = Get-FirstToken $serial
    if ($serial -ne '' -and $model.Contains('VBOX HARDDISK ATA')) { $serial = ConvertFrom-HexSerial $serial }
    $iface = Get-Text $d 'InterfaceType'
    if ($iface -eq '') {
      $bus = 0
      if ([int]::TryParse((Get-Text $d 'BusType'), [ref]$bus)) {
        if ($script:BusTypes.ContainsKey($bus)) { $iface = $script:BusTypes[$bus] } else { $iface = $script:BusTypes[0] }
      }
    }
    $media = Get-Text $d 'MediaType'
    if ($script:MediaTypes.ContainsKey($media)) { $media = $script:MediaTypes[$media] }
    $firmware = Get-Text $d 'FirmwareVersion'
    if ($firmware -eq '') { $firmware = Get-Text $d 'FirmwareRevision' }
    $index = Get-Text $d 'DeviceId'
    if ($index -eq '') { $index = Get-Text $d 'Index' }
    [void]$out.Add([ordered]@{
      Index = $index; Model = $model; SerialNumber = $serial; InterfaceType = $iface; MediaType = $media
      Size = $d['Size']; FirmwareRevision = $firmware; Source = $sourceName
    })
  }
  $sorted = @($out | Sort-Object -Property @{ Expression = { $n = 0; if ([int]::TryParse([string]$_['Index'], [ref]$n)) { $n } else { 2147483647 } } })
  return ,$sorted
}

function Get-ComputerType($Enclosure) {
  $codes = @($Enclosure['ChassisTypes'])
  $portable = @(8, 9, 10, 11, 12, 14, 18, 21, 30, 31, 32)
  $fixed = @(3, 4, 5, 6, 7, 15, 16)
  foreach ($c in $codes) {
    $n = 0
    if ([int]::TryParse([string]$c, [ref]$n) -and ($portable -contains $n)) { return [regex]::Unescape('\u0644\u067e\u200c\u062a\u0627\u067e / \u0642\u0627\u0628\u0644\u200c\u062d\u0645\u0644') }
  }
  foreach ($c in $codes) {
    $n = 0
    if ([int]::TryParse([string]$c, [ref]$n) -and ($fixed -contains $n)) { return [regex]::Unescape('\u0631\u0627\u06cc\u0627\u0646\u0647 \u0631\u0648\u0645\u06cc\u0632\u06cc') }
  }
  return [regex]::Unescape('\u0646\u0627\u0645\u0634\u062e\u0635')
}

function Get-RealUserProfileCount($Profiles) {
  $seen = @{}
  $skip = @('public', 'default', 'default user', 'all users', 'defaultuser0', 'systemprofile', 'localservice', 'networkservice')
  foreach ($p in @($Profiles)) {
    if ((Get-Text $p 'Special') -eq 'True') { continue }
    $path = (Get-Text $p 'LocalPath').TrimEnd('\', '/')
    $name = ''
    if ($path -ne '') { $name = Split-Path -Leaf $path }
    if ($name -eq '' -or $name.EndsWith('$') -or ($skip -contains $name.ToLowerInvariant())) { continue }
    $sid = Get-Text $p 'SID'
    if ($sid -eq '') { $sid = $name }
    $seen[$sid] = $true
  }
  return [int]$seen.Count
}

function Get-MachineGuid {
  try {
    $base = [Microsoft.Win32.RegistryKey]::OpenBaseKey('LocalMachine', 'Registry64')
    $key = $base.OpenSubKey('SOFTWARE\Microsoft\Cryptography')
    if ($key) { return [string]$key.GetValue('MachineGuid') }
  } catch { }
  return ''
}

function Get-StableId([string[]]$Parts) {
  $s = (@($Parts | Where-Object { $_ -and $_.Trim() -ne '' } | ForEach-Object { $_.Trim() }) -join '|')
  $sha = [System.Security.Cryptography.SHA256]::Create()
  $bytes = $sha.ComputeHash([System.Text.Encoding]::UTF8.GetBytes($s))
  return (($bytes | ForEach-Object { $_.ToString('x2') }) -join '')
}

function Read-UninstallBranch([string]$Hive, [string]$View, [string]$SubKey, [string]$Scope, $UserSid, $Rows, $Seen) {
  try {
    $root = [Microsoft.Win32.RegistryKey]::OpenBaseKey($Hive, $View)
    $uninstall = $root.OpenSubKey($SubKey)
    if ($null -eq $uninstall) { return }
    foreach ($name in $uninstall.GetSubKeyNames()) {
      try {
        $app = $uninstall.OpenSubKey($name)
        if ($null -eq $app) { continue }
        $display = [string]$app.GetValue('DisplayName')
        if ([string]::IsNullOrWhiteSpace($display)) { $app.Close(); continue }
        $display = $display.Trim()
        $version = $app.GetValue('DisplayVersion'); $publisher = $app.GetValue('Publisher'); $installDate = $app.GetValue('InstallDate')
        $identity = ($Scope + '|' + [string]$UserSid + '|' + $display + '|' + [string]$publisher + '|' + [string]$version + '|' + $name)
        if (-not $Seen.ContainsKey($identity)) {
          $Seen[$identity] = $true
          [void]$Rows.Add([ordered]@{
            name = $display; registry_key = $name
            version = $(if ($null -ne $version) { [string]$version } else { $null })
            publisher = $(if ($null -ne $publisher) { [string]$publisher } else { $null })
            install_date = $(if ($null -ne $installDate) { [string]$installDate } else { $null })
            scope = $Scope; user_sid = $UserSid; registry_view = $View
          })
        }
        $app.Close()
      } catch { }
    }
  } catch { }
}

function Get-InstalledSoftware {
  $rows = New-Object System.Collections.ArrayList
  $seen = @{}
  foreach ($view in @('Registry64', 'Registry32')) {
    Read-UninstallBranch 'LocalMachine' $view 'SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall' 'machine' $null $rows $seen
    try {
      $users = [Microsoft.Win32.RegistryKey]::OpenBaseKey('Users', $view)
      foreach ($sid in $users.GetSubKeyNames()) {
        if ($sid -notmatch '^S-1-(?:5-21-(?:\d+-){3}\d+|12-1-(?:\d+-){3}\d+)$') { continue }
        Read-UninstallBranch 'Users' $view ($sid + '\Software\Microsoft\Windows\CurrentVersion\Uninstall') 'user' $sid $rows $seen
      }
    } catch { }
  }
  if ($rows.Count -gt 5000) { $rows.RemoveRange(5000, $rows.Count - 5000) }
  return ,@($rows.ToArray())
}

function Get-DirectoryInfo($Computer) {
  $joined = ((Get-Text $Computer 'PartOfDomain') -eq 'True')
  $domain = Get-Text $Computer 'Domain'
  if (-not $joined -or $domain -eq '') {
    return [ordered]@{ status = 'not_domain_joined'; domain = $null; distinguished_name = $null; organizational_unit = $null; object_guid = $null }
  }
  try {
    $name = Get-Text $Computer 'Name'
    $searcher = New-Object System.DirectoryServices.DirectorySearcher
    $searcher.Filter = '(&(objectCategory=computer)(sAMAccountName=' + $name + '$))'
    $searcher.ClientTimeout = New-Object TimeSpan(0, 0, 15)
    $searcher.ServerTimeLimit = New-Object TimeSpan(0, 0, 10)
    foreach ($p in @('distinguishedname', 'description', 'operatingsystem', 'operatingsystemversion', 'whenchanged', 'lastlogontimestamp', 'memberof')) { [void]$searcher.PropertiesToLoad.Add($p) }
    $result = $searcher.FindOne()
    if ($null -eq $result) {
      return [ordered]@{ status = 'connected_computer_object_not_found'; domain = $domain; distinguished_name = $null; organizational_unit = $null; object_guid = $null }
    }
    $dn = ''
    if ($result.Properties['distinguishedname'].Count -gt 0) { $dn = [string]$result.Properties['distinguishedname'][0] }
    $ou = (($dn -split ',(?=[A-Za-z]+=)') | Where-Object { $_ -like 'OU=*' }) -join ','
    $first = { param($n) if ($result.Properties[$n].Count -gt 0) { [string]$result.Properties[$n][0] } else { '' } }
    $lastLogon = ''
    if ($result.Properties['lastlogontimestamp'].Count -gt 0) {
      try { $lastLogon = [DateTime]::FromFileTimeUtc([int64]$result.Properties['lastlogontimestamp'][0]).ToString("yyyy-MM-dd'T'HH:mm:ss'Z'") } catch { }
    }
    $groups = New-Object System.Collections.ArrayList
    foreach ($g in $result.Properties['memberof']) { [void]$groups.Add([string]$g) }
    $now = Get-IsoNow
    return [ordered]@{
      status = 'synchronized'; domain = $domain; distinguished_name = $dn; organizational_unit = $ou
      operating_system = (& $first 'operatingsystem'); operating_system_version = (& $first 'operatingsystemversion')
      last_changed = (& $first 'whenchanged'); last_logon = $lastLogon; description = (& $first 'description')
      last_seen = $now; scanned_at = $now; online = $true; member_of = @($groups.ToArray())
    }
  } catch {
    Write-Log ('Directory lookup failed: ' + $_.Exception.Message)
    return [ordered]@{ status = 'ad_query_failed'; domain = $domain; distinguished_name = $null; organizational_unit = $null; object_guid = $null; error = $_.Exception.GetType().Name }
  }
}

function Get-NetworkInterfaces {
  $rows = New-Object System.Collections.ArrayList
  try {
    foreach ($n in [System.Net.NetworkInformation.NetworkInterface]::GetAllNetworkInterfaces()) {
      [void]$rows.Add([ordered]@{ Name = $n.Name; description = $n.Description; type = $n.NetworkInterfaceType.ToString(); status = $n.OperationalStatus.ToString(); mac = $n.GetPhysicalAddress().ToString() })
    }
  } catch { Write-Log ('Network interface enumeration failed: ' + $_.Exception.Message) }
  return ,@($rows.ToArray())
}

# Win32_VideoController.AdapterRAM is a uint32 and reports 0xFFFFFFFF for cards
# larger than 4 GiB. The real size lives in the display adapter class key
# (HardwareInformation.qwMemorySize); it is attached per adapter as MemoryBytes,
# which the profile prefers over the truncated WMI value.
function Add-GpuMemoryBytes($Gpus) {
  try {
    $root = 'HKLM:\SYSTEM\CurrentControlSet\Control\Class\{4d36e968-e325-11ce-bfc1-08002be10318}'
    $sizes = @{}
    foreach ($sub in @(Get-ChildItem -LiteralPath $root -ErrorAction Stop)) {
      try {
        $props = Get-ItemProperty -LiteralPath $sub.PSPath -ErrorAction Stop
        $desc = [string]$props.DriverDesc
        $bytes = $props.'HardwareInformation.qwMemorySize'
        if ($desc -ne '' -and $null -ne $bytes -and [double]$bytes -gt 0) { $sizes[$desc.ToLowerInvariant()] = [double]$bytes }
      } catch { }
    }
    if ($sizes.Count -eq 0) { return }
    foreach ($row in $Gpus) {
      $name = ([string]$row['Name']).Trim().ToLowerInvariant()
      if ($name -eq '') { continue }
      if ($sizes.ContainsKey($name)) { $row['MemoryBytes'] = $sizes[$name]; continue }
      foreach ($key in @($sizes.Keys)) {
        if ($key.Contains($name) -or $name.Contains($key)) { $row['MemoryBytes'] = $sizes[$key]; break }
      }
    }
  } catch { Write-Log ('GPU memory lookup failed: ' + $_.Exception.Message) }
}

# SecurityCenter2 does not exist on Windows Server (or when the WMI provider is
# broken), which left every protected server recorded without an antivirus.
# Fall back to the Defender provider so the field reflects the real state.
function Merge-AntivirusFallback($Rows) {
  if (@($Rows).Count -gt 0) { return ,@($Rows) }
  try {
    $state = Get-CimInstance -Namespace 'root/Microsoft/Windows/Defender' -ClassName 'MSFT_MpComputerStatus' -ErrorAction Stop
    if ($null -eq $state) { return ,@() }
    if (-not (($state.AntivirusEnabled -eq $true) -or ($state.RealTimeProtectionEnabled -eq $true))) { return ,@() }
    $script:Status['root/SecurityCenter2|AntiVirusProduct'] = [ordered]@{ attempted = $true; ok = $true; count = 1; last_attempt_at = (Get-IsoNow); last_success_at = (Get-IsoNow); error = $null; source = 'defender' }
    return ,@([ordered]@{ displayName = 'Microsoft Defender Antivirus'; productState = $null; pathToSignedProductExe = $null; source = 'defender' })
  } catch {
    return ,@()
  }
}

# ---------------------------------------------------------------- switch / port
# The switch and the switch port that the computer is plugged into come from LLDP:
# the switch advertises its system name, its management address and the port the
# frame arrived on. Windows exposes received LLDP frames through the NetLldpAgent
# component (MSFT_NetLldpData in root/StandardCimv2). When that component is not
# installed, the default gateway is recorded as the switch address and the port
# stays empty - the profile then says why instead of showing a fake value.
function Get-LldpValue($Row, [string[]]$Names) {
  foreach ($name in $Names) {
    $value = $null
    try { $value = $Row.$name } catch { }
    if ($null -eq $value) { continue }
    $text = (($value | ForEach-Object { [string]$_ }) -join ' ').Trim()
    if ($text -ne '') { return $text }
  }
  return ''
}

function Get-LldpInterfaceIndex($Row) {
  foreach ($name in @('InterfaceIndex', 'ifIndex')) {
    $value = $null
    try { $value = $Row.$name } catch { }
    $parsed = 0
    if ($null -ne $value -and [int]::TryParse([string]$value, [ref]$parsed)) { return $parsed }
  }
  return 0
}

function Enable-LldpCapture {
  # Windows keeps LLDP disabled by default. Try once to enable the Data Center
  # Bridging feature and the LLDP agent on active physical adapters so real switch
  # name, management IP and port arrive through MSFT_NetLldpData. Non-fatal.
  if ($script:LldpCaptureChecked) { return }
  $script:LldpCaptureChecked = $true
  try {
    $agents = @(Get-NetLldpAgent -ErrorAction SilentlyContinue)
    if ($agents.Count -eq 0) {
      try {
        $dism = Join-Path $env:SystemRoot 'System32\dism.exe'
        if (Test-Path -LiteralPath $dism) {
          & $dism /online /enable-feature /FeatureName:DataCenterBridging /All /NoRestart /Quiet 2>&1 | Out-Null
          & $dism /online /add-capability /CapabilityName:Rsat.LLDP.Tools~~~~0.0.1.0 /NoRestart /Quiet 2>&1 | Out-Null
          & $dism /online /enable-feature /FeatureName:RSAT-DataCenterBridging-LLDP-Tools /All /NoRestart /Quiet 2>&1 | Out-Null
        }
      } catch { }
      if (Get-Command -Name Enable-NetLldpAgent -ErrorAction SilentlyContinue) {
        $adapters = @(Get-NetAdapter -Physical -ErrorAction SilentlyContinue | Where-Object { $_.Status -eq 'Up' })
        if ($adapters.Count -eq 0) { $adapters = @(Get-NetAdapter -ErrorAction SilentlyContinue | Where-Object { $_.Status -eq 'Up' }) }
        foreach ($adapter in $adapters) {
          try { Enable-NetLldpAgent -NetAdapterName $adapter.Name -ErrorAction Stop | Out-Null } catch { }
        }
      }
    }
  } catch { }
  try {
    foreach ($ruleName in @('LLDP-In','LLDP-Out')) {
      if (Get-NetFirewallRule -Name $ruleName -ErrorAction SilentlyContinue) {
        Enable-NetFirewallRule -Name $ruleName -ErrorAction SilentlyContinue
      }
    }
  } catch { }
}

function Get-SwitchInfo {
  $info = [ordered]@{ system_name = ''; management_ip = ''; port_id = ''; port_description = ''; system_description = ''; gateway_ip = ''; gateway_mac = ''; source = '' }
  try { Enable-LldpCapture } catch { }
  $adapterMac = ''
  $route = $null
  $routeInterfaceIndex = 0
  try {
    $route = Get-NetRoute -AddressFamily IPv4 -DestinationPrefix '0.0.0.0/0' -ErrorAction Stop |
      Where-Object { [string]$_.NextHop -ne '' -and [string]$_.NextHop -ne '0.0.0.0' } |
      Sort-Object -Property RouteMetric, InterfaceMetric | Select-Object -First 1
    if ($null -ne $route) {
      $info.gateway_ip = [string]$route.NextHop
      $parsedRouteIndex = 0
      if ([int]::TryParse([string]$route.ifIndex, [ref]$parsedRouteIndex)) { $routeInterfaceIndex = $parsedRouteIndex }
      try {
        $neighbor = Get-NetNeighbor -AddressFamily IPv4 -IPAddress $route.NextHop -ErrorAction Stop | Select-Object -First 1
        if ($null -ne $neighbor) { $info.gateway_mac = ([string]$neighbor.LinkLayerAddress).ToUpperInvariant() }
      } catch { }
      try {
        $adapter = Get-NetAdapter -InterfaceIndex $route.ifIndex -ErrorAction Stop
        if ($null -ne $adapter) { $adapterMac = ([string]$adapter.MacAddress) -replace '[^0-9A-Fa-f]', '' }
      } catch { }
    }
  } catch { Write-Log ('Modern gateway lookup failed: ' + $_.Exception.Message) }
  if ($null -eq $route) {
    # Get-NetRoute is unavailable on Windows 7 / Server 2008 R2. The legacy
    # route table supplies the next hop without requiring the NetTCPIP module.
    try {
      $legacyRoute = Get-WmiObject -Class Win32_IP4RouteTable -Filter "Destination='0.0.0.0'" -ErrorAction Stop |
        Where-Object { [string]$_.NextHop -ne '' -and [string]$_.NextHop -ne '0.0.0.0' } |
        Sort-Object -Property Metric1, InterfaceIndex | Select-Object -First 1
      if ($null -ne $legacyRoute) {
        $info.gateway_ip = [string]$legacyRoute.NextHop
        $parsedRouteIndex = 0
        if ([int]::TryParse([string]$legacyRoute.InterfaceIndex, [ref]$parsedRouteIndex)) { $routeInterfaceIndex = $parsedRouteIndex }
      }
    } catch { Write-Log ('Legacy gateway lookup failed: ' + $_.Exception.Message) }
  }
  $rows = @()
  $lldpAvailable = (Get-Command -Name Get-NetLldpNeighborInformation -ErrorAction SilentlyContinue) -or (Get-Command -Name Get-CimInstance -ErrorAction SilentlyContinue)
  if (-not $lldpAvailable) {
    $script:Status['lldp|MSFT_NetLldpData'] = [ordered]@{ attempted = $false; ok = $null; count = 0; last_attempt_at = $null; last_success_at = $null; error = 'LLDP cmdlets are not available on this computer.'; selected_neighbor = $false; selection_reason = 'lldp_unavailable'; selected_interface_index = $routeInterfaceIndex }
    if ($info.gateway_ip -ne '') {
      $info.management_ip = $info.gateway_ip
      $info.source = 'gateway'
    }
    return $info
  }
  try {
    if (Get-Command -Name Get-NetLldpNeighborInformation -ErrorAction SilentlyContinue) {
      $rows = @(Get-NetLldpAgent -ErrorAction Stop | Get-NetLldpNeighborInformation -ErrorAction Stop)
    } else {
      $rows = @(Get-CimInstance -Namespace 'root/StandardCimv2' -ClassName 'MSFT_NetLldpData' -ErrorAction Stop)
    }
    $script:Status['lldp|MSFT_NetLldpData'] = [ordered]@{ attempted = $true; ok = $true; count = @($rows).Count; last_attempt_at = (Get-IsoNow); last_success_at = (Get-IsoNow); error = $null }
  } catch {
    $rows = @()
    $script:Status['lldp|MSFT_NetLldpData'] = [ordered]@{ attempted = $true; ok = $false; count = 0; last_attempt_at = (Get-IsoNow); last_success_at = $null; error = $_.Exception.Message }
  }

  $best = $null
  $selectionReason = ''
  if ($routeInterfaceIndex -gt 0) {
    $interfaceMatches = @($rows | Where-Object { (Get-LldpInterfaceIndex $_) -eq $routeInterfaceIndex })
    if ($interfaceMatches.Count -eq 1) {
      $best = $interfaceMatches[0]
      $selectionReason = 'matched_default_interface'
    } elseif ($interfaceMatches.Count -gt 1) {
      $selectionReason = 'multiple_neighbors_for_default_interface'
    }
  }
  if ($null -eq $best -and $selectionReason -eq '') {
    # Keep the previously approved PowerShell chassis-MAC comparison unchanged.
    foreach ($row in @($rows)) {
      if ($null -eq $row) { continue }
      $chassis = ((Get-LldpValue $row @('ChassisId', 'ChassisID')) -replace '[^0-9A-Fa-f]', '').ToUpperInvariant()
      if ($adapterMac -ne '' -and $chassis -ne '' -and $chassis -eq $adapterMac) { $best = $row; break }
      if ($info.gateway_mac -ne '' -and $chassis -ne '' -and $chassis -eq (($info.gateway_mac) -replace '[^0-9A-Fa-f]', '').ToUpperInvariant()) { $best = $row; break }
    }
    if ($null -ne $best) { $selectionReason = 'matched_chassis_mac' }
  }
  if ($null -eq $best -and $selectionReason -eq '') {
    if (@($rows).Count -eq 0) {
      $selectionReason = if ($script:Status['lldp|MSFT_NetLldpData'].ok -eq $false) { 'lldp_query_failed' } else { 'no_neighbors' }
    } elseif (@($rows).Count -eq 1) {
      # A sole row can be used without guessing, but record why no interface or
      # valid chassis-MAC match was available.
      $best = @($rows)[0]
      $selectionReason = 'single_neighbor_no_interface_or_mac_match'
    } else {
      $selectionReason = 'multiple_neighbors_no_interface_or_mac_match'
    }
  }
  $lldpStatus = $script:Status['lldp|MSFT_NetLldpData']
  if ($null -ne $lldpStatus) {
    $lldpStatus['selected_neighbor'] = ($null -ne $best)
    $lldpStatus['selection_reason'] = $selectionReason
    $lldpStatus['selected_interface_index'] = $routeInterfaceIndex
  }
  if ($null -ne $best) {
    $info.system_name = Get-LldpValue $best @('SystemName')
    $info.system_description = Get-LldpValue $best @('SystemDescription')
    $info.port_id = Get-LldpValue $best @('PortId', 'PortID')
    $info.port_description = Get-LldpValue $best @('PortDescription')
    $management = Get-LldpValue $best @('ManagementAddress', 'ManagementAddresses')
    $ipMatch = [regex]::Match($management, '\b\d{1,3}(?:\.\d{1,3}){3}\b')
    if ($ipMatch.Success) { $info.management_ip = $ipMatch.Value }
    if ($info.system_name -ne '' -or $info.port_id -ne '' -or $info.management_ip -ne '') { $info.source = 'lldp' }
  }
  if ($info.management_ip -eq '' -and $info.gateway_ip -ne '') {
    $info.management_ip = $info.gateway_ip
    $info.source = 'gateway'
  }
  return $info
}

# ---------------------------------------------------------------- collect
function Invoke-Collect {
  $computer = Get-First (Invoke-Inventory 'root/cimv2|Win32_ComputerSystem' 'Win32_ComputerSystem' @('Name', 'Domain', 'Manufacturer', 'Model', 'UserName', 'PartOfDomain', 'DNSHostName'))
  $enclosure = Get-First (Invoke-Inventory 'root/cimv2|Win32_SystemEnclosure' 'Win32_SystemEnclosure' @('Manufacturer', 'Model', 'ChassisTypes', 'SerialNumber', 'SMBIOSAssetTag'))
  $bios = Get-First (Invoke-Inventory 'root/cimv2|Win32_BIOS' 'Win32_BIOS' @('Manufacturer', 'SMBIOSBIOSVersion', 'SerialNumber', 'ReleaseDate'))
  $os = Get-First (Invoke-Inventory 'root/cimv2|Win32_OperatingSystem' 'Win32_OperatingSystem' @('Caption', 'Version', 'BuildNumber', 'OSArchitecture', 'InstallDate', 'SerialNumber', 'LastBootUpTime', 'WindowsDirectory'))
  $profiles = Invoke-Inventory 'root/cimv2|Win32_UserProfile' 'Win32_UserProfile' @('SID', 'LocalPath', 'Loaded', 'Special')
  $audio = Invoke-Inventory 'root/cimv2|Win32_SoundDevice' 'Win32_SoundDevice' @('Name', 'Manufacturer', 'ProductName', 'Status')
  $antivirus = Invoke-Inventory 'root/SecurityCenter2|AntiVirusProduct' 'AntiVirusProduct' @('displayName', 'productState', 'pathToSignedProductExe') 'root/SecurityCenter2'
  $antivirus = Merge-AntivirusFallback $antivirus
  $cpu = Invoke-Inventory 'root/cimv2|Win32_Processor' 'Win32_Processor' @('Name', 'Manufacturer', 'NumberOfCores', 'NumberOfLogicalProcessors', 'MaxClockSpeed', 'ProcessorId')
  $boards = Invoke-Inventory 'root/cimv2|Win32_BaseBoard' 'Win32_BaseBoard' @('Manufacturer', 'Product', 'SerialNumber', 'Version')
  $memory = Invoke-Inventory 'root/cimv2|Win32_PhysicalMemory' 'Win32_PhysicalMemory' @('Capacity', 'Manufacturer', 'PartNumber', 'SerialNumber', 'Speed', 'SMBIOSMemoryType', 'DeviceLocator', 'BankLabel')
  $storageDisks = Invoke-Inventory 'root/microsoft/windows/storage|MSFT_PhysicalDisk' 'MSFT_PhysicalDisk' @('DeviceId', 'FriendlyName', 'Model', 'SerialNumber', 'AdapterSerialNumber', 'MediaType', 'BusType', 'Size', 'FirmwareVersion') 'root/Microsoft/Windows/Storage'
  $legacyDisks = Invoke-Inventory 'root/cimv2|Win32_DiskDrive' 'Win32_DiskDrive' @('Index', 'Model', 'Caption', 'SerialNumber', 'InterfaceType', 'MediaType', 'Size', 'FirmwareRevision')
  $disks = Build-Disks $storageDisks $legacyDisks
  $network = Invoke-Inventory 'root/cimv2|Win32_NetworkAdapterConfiguration' 'Win32_NetworkAdapterConfiguration' @('Description', 'MACAddress', 'IPAddress', 'IPSubnet', 'DefaultIPGateway', 'DHCPEnabled') 'root/cimv2' 'IPEnabled=True'
  $gpu = Invoke-Inventory 'root/cimv2|Win32_VideoController' 'Win32_VideoController' @('Name', 'AdapterRAM', 'DriverVersion', 'VideoProcessor')
  Add-GpuMemoryBytes $gpu
  $monitors = Invoke-Inventory 'root/wmi|WmiMonitorID' 'WmiMonitorID' @('InstanceName', 'ManufacturerName', 'ProductCodeID', 'SerialNumberID', 'UserFriendlyName') 'root/wmi'
  $displayMonitors = Invoke-Inventory 'root/cimv2|Win32_DesktopMonitor' 'Win32_DesktopMonitor' @('Name', 'MonitorManufacturer', 'MonitorType', 'PNPDeviceID')
  $logicalDisks = Invoke-Inventory 'root/cimv2|Win32_LogicalDisk' 'Win32_LogicalDisk' @('DeviceID', 'VolumeName', 'FileSystem', 'Size', 'FreeSpace', 'DriveType') 'root/cimv2' 'DriveType=3'
  $printers = Invoke-Inventory 'root/cimv2|Win32_Printer' 'Win32_Printer' @('Name', 'DriverName', 'PortName', 'Default', 'Network')
  $pnp = Invoke-Inventory 'root/cimv2|Win32_PnPEntity' 'Win32_PnPEntity' @('Name', 'Manufacturer', 'PNPClass', 'PNPDeviceID', 'Status') 'root/cimv2' 'ConfigManagerErrorCode=0'

  $machineGuid = Get-MachineGuid
  $directory = Get-DirectoryInfo $computer
  $switchInfo = Get-SwitchInfo
  $hostName = (Get-Text $computer 'DNSHostName').TrimEnd('.')
  if ($hostName -eq '') { $hostName = Get-Text $computer 'Name' }
  if ($hostName -eq '') { $hostName = $env:COMPUTERNAME }
  $domainName = (Get-Text $computer 'Domain').Trim('.')
  if ((Get-Text $computer 'PartOfDomain') -eq 'True' -and $hostName -ne '' -and -not $hostName.Contains('.') -and $domainName -ne '') {
    $hostName = $hostName + '.' + $domainName
  }

  $payload = [ordered]@{
    schema_version = 1
    captured_at = (Get-IsoNow)
    collector = [ordered]@{ name = 'Collect-HardwareInventory.ps1'; version = $script:CollectorVersion; mode = 'local' }
    computer = [ordered]@{
      hostname = $hostName; domain = $computer['Domain']; manufacturer = $computer['Manufacturer']; model = $computer['Model']
      computer_type = (Get-ComputerType $enclosure); case_model = $enclosure['Model']; case_manufacturer = $enclosure['Manufacturer']
      enclosure_serial = $enclosure['SerialNumber']; current_user = $computer['UserName']; part_of_domain = $computer['PartOfDomain']
      machine_guid = $machineGuid
      machine_id = (Get-StableId @($machineGuid, (Get-Text $bios 'SerialNumber'), (Get-Text $computer 'Name')))
    }
    operating_system = $os
    bios = $bios
    directory = $directory
    processors = $cpu
    motherboards = $boards
    memory_modules = $memory
    physical_disks = $disks
    logical_disks = $logicalDisks
    network_adapters = $network
    graphics_adapters = $gpu
    monitors = $monitors
    display_monitors = $displayMonitors
    printers = $printers
    pnp_devices = $pnp
    audio_devices = $audio
    antivirus_products = $antivirus
    user_profile_count = (Get-RealUserProfileCount $profiles)
    network_interfaces = (Get-NetworkInterfaces)
    installed_software = (Get-InstalledSoftware)
    switch = $switchInfo
    collection_status = $script:Status
  }
  return $payload
}

function Write-Utf8NoBom([string]$Path, [string]$Text) {
  [System.IO.File]::WriteAllText($Path, $Text, (New-Object System.Text.UTF8Encoding($false)))
}

# Copy to the inbox with CreateNew only: the share gives computers create/write rights but no read/list/delete rights.
function Send-ToInbox([string]$File, [string]$Inbox) {
  $target = [System.IO.Path]::Combine($Inbox, [System.IO.Path]::GetFileName($File))
  $bytes = [System.IO.File]::ReadAllBytes($File)
  $stream = New-Object System.IO.FileStream($target, [System.IO.FileMode]::CreateNew, [System.IO.FileAccess]::Write, [System.IO.FileShare]::None)
  try { $stream.Write($bytes, 0, $bytes.Length) } finally { $stream.Dispose() }
}

# ---------------------------------------------------------------- main
try {
  $configPath = [System.IO.Path]::Combine($PSScriptRoot, 'config.json')
  $config = $null
  if (Test-Path -LiteralPath $configPath) { try { $config = Get-Content -LiteralPath $configPath -Raw | ConvertFrom-Json } catch { Write-Log ('config.json unreadable: ' + $_.Exception.Message) } }
  if (-not $InboxPath -and $config -and $config.InboxPath) { $InboxPath = [string]$config.InboxPath }
  if ($JitterSeconds -lt 0) { $JitterSeconds = 0; if ($config -and $config.JitterSeconds) { $JitterSeconds = [int]$config.JitterSeconds } }
  if ($JitterSeconds -gt 0 -and -not $OutFile -and -not $PrintOnly) { Start-Sleep -Seconds (Get-Random -Minimum 0 -Maximum ($JitterSeconds + 1)) }

  $payload = Invoke-Collect
  $json = ConvertTo-Json -InputObject $payload -Depth 8 -Compress
  if ([string]::IsNullOrWhiteSpace($json)) { throw 'Empty JSON produced.' }
  $failed = @($script:Status.Values | Where-Object { -not $_.ok }).Count
  Write-Log ('Collected ' + $payload.computer.hostname + ': ' + $script:Status.Count + ' sources, ' + $failed + ' failed, ' + [int]($json.Length / 1024) + ' KB.')

  if ($PrintOnly) { Write-Output $json; exit 0 }
  if ($OutFile) { Write-Utf8NoBom $OutFile $json; Write-Log ('Written to ' + $OutFile); exit 0 }

  if (-not (Test-Path -LiteralPath $script:OutboxDir)) { New-Item -ItemType Directory -Path $script:OutboxDir -Force | Out-Null }
  $safeHost = ($payload.computer.hostname -replace '[^A-Za-z0-9._-]', '_')
  $name = $safeHost + '-' + (Get-Date).ToUniversalTime().ToString('yyyyMMddHHmmss') + '.json'
  $queuedBefore = @(Get-ChildItem -LiteralPath $script:OutboxDir -Filter '*.json' -ErrorAction SilentlyContinue).Count
  if ($queuedBefore -ge 5) {
    Write-Log 'Local outbox reached its safety limit (5); this collection was not queued and no older snapshot was deleted.'
    exit 1
  }
  Write-Utf8NoBom ([System.IO.Path]::Combine($script:OutboxDir, $name)) $json

  if (-not $InboxPath) { Write-Log 'No InboxPath configured: document kept in the local outbox.'; exit 0 }
  $sent = 0
  foreach ($f in @(Get-ChildItem -LiteralPath $script:OutboxDir -Filter '*.json' -ErrorAction SilentlyContinue | Sort-Object Name)) {
    try {
      Send-ToInbox $f.FullName $InboxPath
      Remove-Item -LiteralPath $f.FullName -Force
      $sent++
    } catch {
      Write-Log ('Delivery to inbox failed (will retry next run): ' + $_.Exception.Message)
      break
    }
  }
  # Retain every unacknowledged file. At five queued snapshots, a future
  # collection is deferred instead of deleting the oldest document.
  $left = @(Get-ChildItem -LiteralPath $script:OutboxDir -Filter '*.json' -ErrorAction SilentlyContinue)
  Write-Log ('Delivered ' + $sent + ' document(s); ' + $left.Count + ' waiting in outbox (limit 5; nothing auto-deleted).')
  exit 0
} catch {
  Write-Log ('FATAL: ' + $_.Exception.Message)
  exit 1
}

# SIG # Begin signature block
# MIIHcgYJKoZIhvcNAQcCoIIHYzCCB18CAQExDzANBglghkgBZQMEAgEFADB5Bgor
# BgEEAYI3AgEEoGswaTA0BgorBgEEAYI3AgEeMCYCAwEAAAQQH8w7YFlLCE63JNLG
# KX7zUQIBAAIBAAIBAAIBAAIBADAxMA0GCWCGSAFlAwQCAQUABCA2IkQ5iogqkjsh
# NJCXTkvESs4M6l8qu1xtKjdRzigsHqCCBEgwggREMIICrKADAgECAhBdznLAWSzk
# pUlsESxbElBtMA0GCSqGSIb3DQEBCwUAMDoxODA2BgNVBAMML1RpY2tldCBIYXJk
# d2FyZSBJbnZlbnRvcnkgSW50ZXJuYWwgQ29kZSBTaWduaW5nMB4XDTI2MTIyNzA5
# MjEwM1oXDTMxMTIyNzA5MzEwM1owOjE4MDYGA1UEAwwvVGlja2V0IEhhcmR3YXJl
# IEludmVudG9yeSBJbnRlcm5hbCBDb2RlIFNpZ25pbmcwggGiMA0GCSqGSIb3DQEB
# AQUAA4IBjwAwggGKAoIBgQDdNa6ag8FyZX/WH+GWA0VkhkFJfSukEFiufhqy6zRm
# nDL2AhZcWXt7yQwXkI/Y8JBHP//LZ7wtOL/WVQudCpzYxq2qSNXDEYX4/DvnI9e5
# PZIztSVdpwXmguqrmMYeajv08CB86iSMz2wsC9MTBBRWd7s4H848SA8oj/8kIOqa
# Pw6s7c0+PzdL92uA7LWEYPWRyN+fNVlvQm2GfT4O9rAMO2cGUiS8WM680DVOyo7p
# M15E4oKHczHONtoT79RI2zlaluUuDGiDHXj12XVl/8QtyP2dFuH6Q89GJUvxeef0
# OxW1dlQQVF4csRWqQn/8WacGnmO0SoicPmFzGY2OWUJxUx64K7oa6DZm8oGXQaxu
# Ee/DtiI30T3TEgC1uzLKKUqW8klswoVPABU6P3us2olohXkVN8IukYajqzcHg2vw
# U72qQcRN15QlI1cGPGoKgnuk4HD9H4i4hksbwN2Hqxz8e1EGrpj8mJoYz7wLFh+4
# Kz5UjT4+EYShImQy/kQFaTkCAwEAAaNGMEQwDgYDVR0PAQH/BAQDAgeAMBMGA1Ud
# JQQMMAoGCCsGAQUFBwMDMB0GA1UdDgQWBBSPEeiskUSTxKMkoNwZOPOGtO7aFjAN
# BgkqhkiG9w0BAQsFAAOCAYEAEwuUz2LNT8EwI9ppPLBEbw34HnC0r1muLDaE37m5
# eQvWXNqOECmKDwSSB1/1kxpIe0fb1d1nYtxFWulEAT+TuWaeYzOEV/q3NAAunEdp
# 9wcTV9EREGxtxK5a+F8elxDbEclw3Vwl/5tQsOB6G3ljd/P5FN21I+kZ5qGU8tSL
# 9E3FVs6b4jOjyi54ujCMeqLgLRXSbSYsaFEEcYyhFecgYXk3y7NIuhHWBgwkls6k
# CZP0M6v3jnZEWDBN64mgoP093AHZ19kljqVJmEF2Z7lwAAs/6lWC/4SUMaHFYPJJ
# qsgj3M/r6J6KtgneAPPM698eE/GC6Jn36hVsm8Bo+gYcJrmbfdqHi5NVG8hVwPD/
# bq2z+ijs3tja0tH/mFL/e2iIekLZ7mofPYkqT3LOpaTE1cwxTSIhj4JWhe7bCPxZ
# 45XLfHYrb8uAPgA75G5J9b47sQ296FPHO7iWt9820TPBvdNtV3V6nfKZ//hjmDg8
# 5q/wdMlPJRgBmdE6UrO2Mu20MYICgDCCAnwCAQEwTjA6MTgwNgYDVQQDDC9UaWNr
# ZXQgSGFyZHdhcmUgSW52ZW50b3J5IEludGVybmFsIENvZGUgU2lnbmluZwIQXc5y
# wFks5KVJbBEsWxJQbTANBglghkgBZQMEAgEFAKCBhDAYBgorBgEEAYI3AgEMMQow
# CKACgAChAoAAMBkGCSqGSIb3DQEJAzEMBgorBgEEAYI3AgEEMBwGCisGAQQBgjcC
# AQsxDjAMBgorBgEEAYI3AgEVMC8GCSqGSIb3DQEJBDEiBCDnkkswMSJIKLuXxzN+
# FcNMFAvU16Ipu2hwyzBL9JgVOTANBgkqhkiG9w0BAQEFAASCAYBLhpgFek5xXWkh
# WfD7b8t3o/0sUc2xs1uIQI//wDvRmuJec1vskDfAdIhBDKPk1TpvOgDnyzlmcyqZ
# s3s9nd8ptEXQ8R0F8znCzP7hnFlXnD44a2LK1Zw08wZLtJwWOo+JfPhMWs2ZuDPs
# KM4gPcYHKj5IrmOOBHfVzRWEsySV4q/CeNEbwRY8zue9dgLLW1trNXa1T3msON2P
# ZmpbhN16Vg2ZF7P+59vyB/rRymmAfYDN1s/ZIddjyAvE1TFdHxtvKtX/tkp2BUR8
# uu1cQGvllfeOtX88gN1NksDn67BqwGyU0ghQQWlSm/G1MsWU0gd8u8qyCukkx4g9
# +gBs5+Eo1tuTGHh/9hP/U8L25E0S8ACzkTVwIvHx5w1wZeZMIOybiHIHYW8pnAXh
# JRppOlBTgFCvFOxMwk0oTGKKSGLBeE5kCybBFyscoiwM103GQJcReQqhKHAJZmfg
# Jhk4ZDfoLGAty9tdKJodwGTC6Rr/c13j/37stuqBWl3eC/UkoM8=
# SIG # End signature block
