param(
    [Parameter(Mandatory=$true)][string]$DomainController,
    [Parameter(Mandatory=$true)][string[]]$Clients,
    [string]$SmbSharePath,
    [string]$OutputCsv = ".\\hwi-network-acceptance.csv",
    [switch]$TestDynamicRpc
)
$ErrorActionPreference = "Continue"
$results = [System.Collections.Generic.List[object]]::new()
function Add-Result([string]$Target,[string]$Test,[bool]$Passed,[string]$Detail) {
    $results.Add([pscustomobject]@{
        Timestamp=(Get-Date).ToString("o"); Computer=$env:COMPUTERNAME
        Target=$Target; Test=$Test; Passed=$Passed; Detail=$Detail
    })
}
function Test-Tcp([string]$Target,[int]$Port,[string]$Name) {
    try {
        $ok = Test-NetConnection -ComputerName $Target -Port $Port -InformationLevel Quiet -WarningAction SilentlyContinue
        Add-Result $Target "$Name/TCP-$Port" ([bool]$ok) $(if($ok){"Connected"}else{"Connection failed"})
    } catch { Add-Result $Target "$Name/TCP-$Port" $false $_.Exception.Message }
}
# DC services used by domain discovery/authentication and Windows remote management.
$dcPorts = @(
    @{p=53;n="DNS"}, @{p=88;n="Kerberos"}, @{p=135;n="RPC-Endpoint-Mapper"},
    @{p=389;n="LDAP"}, @{p=445;n="SMB"}, @{p=464;n="Kerberos-Password"},
    @{p=636;n="LDAPS"}, @{p=3268;n="Global-Catalog"}, @{p=3269;n="Global-Catalog-SSL"},
    @{p=5985;n="WinRM-HTTP"}, @{p=5986;n="WinRM-HTTPS"}
)
foreach($entry in $dcPorts) { Test-Tcp $DomainController $entry.p $entry.n }
if($TestDynamicRpc) {
    # Diagnostic only: dynamic RPC range is policy-dependent and may be restricted.
    foreach($port in @(49152,49153,50000,55000,60000,65535)) {
        Test-Tcp $DomainController $port "Dynamic-RPC-sample"
    }
}
try {
    $null = Resolve-DnsName -Name $DomainController -ErrorAction Stop
    Add-Result $DomainController "DNS-resolution" $true "Name resolved"
} catch { Add-Result $DomainController "DNS-resolution" $false $_.Exception.Message }
try {
    $null = [System.DirectoryServices.ActiveDirectory.Domain]::GetCurrentDomain()
    Add-Result $DomainController "Domain-membership" $true "Current domain: $($null)"
} catch { Add-Result $DomainController "Domain-membership" $false $_.Exception.Message }
try {
    $wsman = Test-WSMan -ComputerName $DomainController -ErrorAction Stop
    Add-Result $DomainController "WinRM-handshake" $true "WSMan identity: $($wsman.ProductVersion)"
} catch { Add-Result $DomainController "WinRM-handshake" $false $_.Exception.Message }
if($SmbSharePath) {
    try {
        $item = Get-Item -LiteralPath $SmbSharePath -ErrorAction Stop
        Add-Result $SmbSharePath "SMB-share-read" $true "Accessible: $($item.FullName)"
    } catch { Add-Result $SmbSharePath "SMB-share-read" $false $_.Exception.Message }
}
foreach($client in $Clients) {
    foreach($entry in @(@{p=445;n="SMB"},@{p=5985;n="WinRM-HTTP"},@{p=5986;n="WinRM-HTTPS"},@{p=135;n="RPC"})) {
        Test-Tcp $client $entry.p $entry.n
    }
    try {
        $null = Test-WSMan -ComputerName $client -ErrorAction Stop
        Add-Result $client "WinRM-handshake" $true "WSMan handshake succeeded"
    } catch { Add-Result $client "WinRM-handshake" $false $_.Exception.Message }
}
$results | Export-Csv -NoTypeInformation -Encoding UTF8 -Path $OutputCsv
$failed = @($results | Where-Object { -not $_.Passed }).Count
Write-Host "Results: $OutputCsv | Passed: $($results.Count-$failed) | Failed: $failed"
if($failed -gt 0) { exit 2 } else { exit 0 }
