param(
    [Parameter(Mandatory=$true)][string]$DomainController,
    [Parameter(Mandatory=$true)][string[]]$Clients,
    [string]$SmbSharePath,
    [string]$OutputCsv = ".\hwi-network-acceptance.csv",
    [int]$MaxAdComputers = 10000,
    [switch]$UseWinRMSSL,
    [switch]$TestDynamicRpc
)
$ErrorActionPreference = "Continue"
$results = [System.Collections.Generic.List[object]]::new()
function Add-Result([string]$Target,[string]$Test,[bool]$Passed,[string]$Detail) {
    $results.Add([pscustomobject]@{
        Timestamp=(Get-Date).ToString("o"); Source=$env:COMPUTERNAME
        Target=$Target; Test=$Test; Passed=$Passed; Detail=$Detail
    })
}
function Test-Tcp([string]$Target,[int]$Port,[string]$Name) {
    try {
        $ok = Test-NetConnection -ComputerName $Target -Port $Port -InformationLevel Quiet -WarningAction SilentlyContinue
        Add-Result $Target "$Name/TCP-$Port" ([bool]$ok) $(if($ok){"Connected"}else{"Connection failed"})
    } catch { Add-Result $Target "$Name/TCP-$Port" $false $_.Exception.Message }
}
$dcPorts = @(
    @{p=53;n="DNS"}, @{p=88;n="Kerberos"}, @{p=135;n="RPC-Endpoint-Mapper"},
    @{p=389;n="LDAP"}, @{p=445;n="SMB"}, @{p=464;n="Kerberos-Password"},
    @{p=636;n="LDAPS"}, @{p=3268;n="Global-Catalog"}, @{p=3269;n="Global-Catalog-SSL"},
    @{p=5985;n="WinRM-HTTP"}, @{p=5986;n="WinRM-HTTPS"}
)
foreach($entry in $dcPorts) { Test-Tcp $DomainController $entry.p $entry.n }
if($TestDynamicRpc) {
    foreach($port in @(49152,49153,50000,55000,60000,65535)) {
        Test-Tcp $DomainController $port "Dynamic-RPC-sample"
    }
}
try {
    $dc = Resolve-DnsName -Name $DomainController -ErrorAction Stop | Select-Object -First 1
    Add-Result $DomainController "DNS-resolution" $true "Resolved to $($dc.IPAddress)"
} catch { Add-Result $DomainController "DNS-resolution" $false $_.Exception.Message }

try {
    $domain = [System.DirectoryServices.ActiveDirectory.Domain]::GetCurrentDomain()
    Add-Result $DomainController "Domain-membership" $true "Joined domain: $($domain.Name)"
} catch { Add-Result $DomainController "Domain-membership" $false $_.Exception.Message }

# Real LDAP RootDSE bind and paged computer-object search (integrated credentials).
try {
    $rootDse = New-Object System.DirectoryServices.DirectoryEntry("LDAP://$DomainController/RootDSE")
    $defaultNc = [string]$rootDse.Properties["defaultNamingContext"][0]
    if([string]::IsNullOrWhiteSpace($defaultNc)) { throw "RootDSE returned no defaultNamingContext." }
    Add-Result $DomainController "LDAP-RootDSE" $true "Default naming context obtained"
    $searchRoot = New-Object System.DirectoryServices.DirectoryEntry("LDAP://$DomainController/$defaultNc")
    $searcher = New-Object System.DirectoryServices.DirectorySearcher($searchRoot)
    $searcher.Filter = "(&(objectCategory=computer)(objectClass=computer))"
    $searcher.PageSize = 500
    $searcher.SizeLimit = $MaxAdComputers
    $searcher.ClientTimeout = [TimeSpan]::FromSeconds(60)
    @("name","dNSHostName","distinguishedName","operatingSystem","userAccountControl","lastLogonTimestamp") |
        ForEach-Object { [void]$searcher.PropertiesToLoad.Add($_) }
    $found = $searcher.FindAll()
    $count = $found.Count
    $found.Dispose()
    $searcher.Dispose()
    $searchRoot.Dispose()
    $rootDse.Dispose()
    Add-Result $DomainController "LDAP-Computer-Search" ($count -gt 0) "Computer objects returned: $count; configured cap: $MaxAdComputers"
} catch { Add-Result $DomainController "LDAP-Computer-Search" $false $_.Exception.Message }

try {
    $wsman = if($UseWinRMSSL) { Test-WSMan -ComputerName $DomainController -UseSSL -ErrorAction Stop } else { Test-WSMan -ComputerName $DomainController -ErrorAction Stop }
    Add-Result $DomainController "WinRM-handshake" $true "WSMan handshake succeeded"
} catch { Add-Result $DomainController "WinRM-handshake" $false $_.Exception.Message }

if($SmbSharePath) {
    try {
        $item = Get-Item -LiteralPath $SmbSharePath -ErrorAction Stop
        Add-Result $SmbSharePath "SMB-share-read" $true "Read access confirmed: $($item.FullName)"
    } catch { Add-Result $SmbSharePath "SMB-share-read" $false $_.Exception.Message }
}
foreach($client in $Clients) {
    foreach($entry in @(@{p=445;n="SMB"},@{p=5985;n="WinRM-HTTP"},@{p=5986;n="WinRM-HTTPS"},@{p=135;n="RPC"})) {
        Test-Tcp $client $entry.p $entry.n
    }
    try {
        $sessionOption = if($UseWinRMSSL) { New-CimSessionOption -UseSsl } else { New-CimSessionOption }
        $session = New-CimSession -ComputerName $client -SessionOption $sessionOption -ErrorAction Stop
        try {
            $os = Get-CimInstance -CimSession $session -ClassName Win32_OperatingSystem -ErrorAction Stop
            Add-Result $client "CIM-Win32_OperatingSystem" $true "Remote CIM query succeeded; caption=$($os.Caption)"
            try {
                $profiles = Get-CimInstance -CimSession $session -Namespace root/standardcimv2 -ClassName MSFT_NetFirewallProfile -ErrorAction Stop
                $enabled = @($profiles | Where-Object {$_.Enabled}).Count
                Add-Result $client "Firewall-Profile-Query" $true "Profiles returned: $($profiles.Count); enabled: $enabled"
            } catch { Add-Result $client "Firewall-Profile-Query" $false $_.Exception.Message }
        } finally { Remove-CimSession -CimSession $session -ErrorAction SilentlyContinue }
    } catch { Add-Result $client "CIM-Remote-Query" $false $_.Exception.Message }
}
$parent = Split-Path -Parent $OutputCsv
if($parent -and -not (Test-Path -LiteralPath $parent)) { New-Item -ItemType Directory -Path $parent -Force | Out-Null }
$results | Export-Csv -NoTypeInformation -Encoding UTF8 -Path $OutputCsv
$failed = @($results | Where-Object { -not $_.Passed }).Count
Write-Host "Results: $OutputCsv | Passed: $($results.Count-$failed) | Failed: $failed"
if($failed -gt 0) { exit 2 } else { exit 0 }
