$ErrorActionPreference = "Stop"
$repoRoot = (Resolve-Path (Join-Path $PSScriptRoot "../..")).Path
$installer = Join-Path $repoRoot "modules/hardware-inventory/agent/install.ps1"
$publishedAgent = Join-Path $repoRoot "artifacts/hardware-inventory/win-x64/HardwareInventory.Agent.exe"
$mockProject = Join-Path $PSScriptRoot "MockHttpsServer/MockHttpsServer.csproj"
$smokeProject = Join-Path $PSScriptRoot "Hwi.Agent.Smoke.csproj"
$mockDll = Join-Path $PSScriptRoot "MockHttpsServer/bin/Release/net10.0/MockHttpsServer.dll"
if (-not (Test-Path $publishedAgent)) { throw "Published Windows Agent executable is required for rollback integration test." }
if (-not (Test-Path $mockDll)) { throw "Built Mock HTTPS server assembly is missing at $mockDll." }

$tempRoot = Join-Path $env:TEMP ("hwi-installer-rollback-" + [Guid]::NewGuid().ToString("N"))
$oldProgramData = $env:ProgramData
$oldServiceName = "TicketHardwareInventory"
$agentId = "11111111-2222-4333-8444-555555555555"
$oldTokenText = "old-agent-token-for-rollback-test"
$newTokenText = "new-agent-token-for-rollback-test"
$installPath = Join-Path $tempRoot "Program Files\Ticket Hardware Inventory"
$dataPath = Join-Path $tempRoot "ProgramData\TicketHardwareInventory"
$publishPath = Join-Path $tempRoot "bad-publish"
$tokenPath = Join-Path $dataPath "agent.token.dpapi"
$oldConfigPath = Join-Path $installPath "appsettings.json"
$portProbe = [Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback,0)
$portProbe.Start()
$port = ([Net.IPEndPoint]$portProbe.LocalEndpoint).Port
$portProbe.Stop()
$pfxPath = Join-Path $tempRoot "mock-server.pfx"
$cerPath = Join-Path $tempRoot "mock-server.cer"
$serverLog = Join-Path $tempRoot "mock-server.log"
$serverStdout = Join-Path $tempRoot "mock-server.stdout.log"
$serverStderr = Join-Path $tempRoot "mock-server.stderr.log"
$serverProcess = $null
$certificate = $null
$rootCertificate = $null
$rootSigningCertificate = $null
New-Item -ItemType Directory -Force -Path $installPath,$dataPath,$publishPath | Out-Null

function Start-HwiTestService([string]$Name) {
    $startedAt = Get-Date
    try {
        Start-Service -Name $Name
        (Get-Service -Name $Name).WaitForStatus([System.ServiceProcess.ServiceControllerStatus]::Running,[TimeSpan]::FromSeconds(30))
    }
    catch {
        $serviceQuery = (& sc.exe queryex $Name 2>&1 | Out-String).Trim()
        $serviceConfig = (& sc.exe qc $Name 2>&1 | Out-String).Trim()
        $events = @()
        try {
            $events = @(Get-WinEvent -FilterHashtable @{ LogName='Application'; StartTime=$startedAt } -MaxEvents 20 -ErrorAction Stop |
                Where-Object { $_.ProviderName -in @('.NET Runtime','Application Error','Windows Error Reporting') } |
                Select-Object -First 8 |
                ForEach-Object {
                    $message = [string]$_.Message
                    $message = $message -replace '(?i)(token|password|secret|authorization)(\s*[:=]\s*)[^\s;]+','$1$2[REDACTED]'
                    "[$($_.TimeCreated.ToString('o'))] $($_.ProviderName) EventId=$($_.Id): $message"
                })
        } catch { $events = @("Application event log query unavailable: $($_.Exception.GetType().Name)") }
        $eventText = if ($events.Count) { $events -join "`n" } else { "No matching application crash events." }
        throw "Windows Agent service failed to reach Running state. Start error: $($_.Exception.Message). sc query: $serviceQuery. sc qc: $serviceConfig. Application diagnostics: $eventText"
    }
}

function Get-AcceptedMarkerCount([string]$Path,[string]$Marker) {
    if (-not (Test-Path -LiteralPath $Path)) { return 0 }
    return @((Get-Content -LiteralPath $Path | Where-Object { $_ -match (" accepted " + [regex]::Escape($Marker) + "$") })).Count
}
function Wait-ForAcceptedMarker([string]$Path,[string]$Marker,[int]$PreviousCount,[int]$TimeoutSeconds) {
    $deadline = (Get-Date).AddSeconds($TimeoutSeconds)
    do {
        $count = Get-AcceptedMarkerCount $Path $Marker
        if ($count -gt $PreviousCount) { return $count }
        Start-Sleep -Seconds 2
    } while ((Get-Date) -lt $deadline)
    $tail = if (Test-Path $Path) { (Get-Content $Path -Tail 10) -join '; ' } else { 'no requests logged' }
    throw "Agent did not ACK the preserved offline rollback probe. Last server log: $tail"
}
function Seed-HwiRollbackQueue {
    & dotnet run --project $smokeProject -c Release --no-build -- --seed-outbox $dataPath $agentId
    if ($LASTEXITCODE -ne 0) { throw "Could not seed the DPAPI-protected SQLite rollback probe (dotnet exit $LASTEXITCODE)." }
}
function Assert-HwiRestrictedAcl([string]$Path) {
    $acl = Get-Acl -LiteralPath $Path
    if (($Path -eq $dataPath -or $Path -eq $tokenPath) -and -not $acl.AreAccessRulesProtected) { throw "ACL inheritance is still enabled for protected root or token path $Path." }
    $ownerSid = [Security.Principal.NTAccount]::new($acl.Owner).Translate([Security.Principal.SecurityIdentifier]).Value
    if ($ownerSid -notin @("S-1-5-32-544","S-1-5-18")) { throw "ACL owner is neither SYSTEM nor BUILTIN\\Administrators for $Path ($ownerSid)." }
    $allowed = @("S-1-5-18","S-1-5-32-544")
    $rules = @($acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier]))
    $seen = @{}
    foreach ($rule in $rules) {
        $sid = $rule.IdentityReference.Value
        if ($sid -notin $allowed -or $rule.AccessControlType -ne [Security.AccessControl.AccessControlType]::Allow) {
            throw "Unexpected ACL principal or deny rule on $Path ($sid)."
        }
        if (($rule.FileSystemRights -band [Security.AccessControl.FileSystemRights]::FullControl) -ne [Security.AccessControl.FileSystemRights]::FullControl) {
            throw "SYSTEM/Administrators do not have FullControl on $Path."
        }
        $seen[$sid] = $true
    }
    foreach ($sid in $allowed) { if (-not $seen.ContainsKey($sid)) { throw "Required ACL principal $sid is missing from $Path." } }
}

function Get-AcceptedRequestCount([string]$Path) {
    if (-not (Test-Path -LiteralPath $Path)) { return 0 }
    return @((Get-Content -LiteralPath $Path | Where-Object { $_ -match ' accepted$' })).Count
}
function Wait-ForAcceptedRequest([string]$Path,[int]$PreviousCount,[int]$TimeoutSeconds) {
    $deadline = (Get-Date).AddSeconds($TimeoutSeconds)
    do {
        $count = Get-AcceptedRequestCount $Path
        if ($count -gt $PreviousCount) { return $count }
        Start-Sleep -Seconds 5
    } while ((Get-Date) -lt $deadline)
    $tail = if (Test-Path $Path) { (Get-Content $Path -Tail 10) -join '; ' } else { 'no requests logged' }
    throw "Agent did not receive an ACK from the token-validating HTTPS test endpoint. Last server log: $tail"
}

try {
    $env:ProgramData = Join-Path $tempRoot "ProgramData"
    $certPassword = ConvertTo-SecureString "Hwi-Rollback-Test-Only!" -AsPlainText -Force
    # Create a localhost server-auth certificate and explicitly trust that
    # exact certificate in LocalMachine\\Root for this isolated test process.
    # This avoids ambiguous CA basic-constraints/chain-building behavior on
    # hosted Windows images while preserving normal TLS validation.
    $certificate = New-SelfSignedCertificate -DnsName "localhost" -CertStoreLocation "Cert:\LocalMachine\My" -Type SSLServerAuthentication -KeyAlgorithm RSA -KeyLength 2048 -KeyExportPolicy Exportable -KeyUsage DigitalSignature,KeyEncipherment -NotAfter (Get-Date).AddDays(2)
    $rootCertificate = Import-Certificate -FilePath (Export-Certificate -Cert $certificate -FilePath $cerPath -Force).FullName -CertStoreLocation "Cert:\LocalMachine\Root"
    Export-PfxCertificate -Cert $certificate -FilePath $pfxPath -Password $certPassword | Out-Null
    if (-not $certificate.HasPrivateKey) { throw "Mock HTTPS certificate does not have its private key." }
    $chainCheck = [Security.Cryptography.X509Certificates.X509Chain]::new()
    try {
        if (-not $chainCheck.Build($certificate)) {
            $chainErrors = ($chainCheck.ChainStatus | ForEach-Object { "$($_.Status): $($_.StatusInformation.Trim())" }) -join "; "
            throw "Mock HTTPS certificate chain is not trusted: $chainErrors"
        }
    } finally { $chainCheck.Dispose() }

    $env:HWI_MOCK_CERT = $pfxPath
    $env:HWI_MOCK_CERT_PASSWORD = "Hwi-Rollback-Test-Only!"
    $env:HWI_MOCK_TOKEN = $oldTokenText
    $env:HWI_MOCK_LOG = $serverLog
    $env:HWI_MOCK_PORT = [string]$port
    $env:HWI_MOCK_TLS12_ONLY = "1"
    # Launch the already-built server assembly directly. "dotnet run --no-build"
    # adds an unnecessary project/MSBuild launch layer and can exit before Kestrel
    # becomes reachable on hosted Windows runners.
    $serverProcess = Start-Process -FilePath "dotnet" -ArgumentList @($mockDll) -WorkingDirectory (Split-Path -Parent $mockDll) -WindowStyle Hidden -PassThru -RedirectStandardOutput $serverStdout -RedirectStandardError $serverStderr
    $healthDeadline = (Get-Date).AddSeconds(45)
    $healthy = $false
    $healthError = "health endpoint was not reached"
    do {
        if ($serverProcess.HasExited) { break }
        try {
            # Use the same .NET TLS stack as the Windows Agent and keep normal
            # certificate-chain validation enabled. The test CA is installed in
            # LocalMachine\Root above; no insecure certificate bypass is used.
            $healthResponse = Invoke-RestMethod -Method Get -Uri "https://localhost:$port/health" -TimeoutSec 5
            if ($healthResponse.ok -eq $true) { $healthy = $true; break }
            $healthError = "HTTPS health endpoint returned an unexpected response: $($healthResponse | ConvertTo-Json -Compress)"
        } catch { $healthError = $_.Exception.ToString() }
        Start-Sleep -Seconds 1
    } while ((Get-Date) -lt $healthDeadline)
    if (-not $healthy) {
        $serverError = if (Test-Path $serverStderr) { Get-Content $serverStderr -Raw } else { "no server stderr" }
        $serverOutput = if (Test-Path $serverStdout) { Get-Content $serverStdout -Raw } else { "no server stdout" }
        $exitState = if ($serverProcess.HasExited) { "exit code $($serverProcess.ExitCode)" } else { "process still running" }
        throw "Mock HTTPS server did not become healthy ($exitState). Health error: $healthError. stderr: $serverError. stdout: $serverOutput"
    }

    # The client uses normal Windows/.NET TLS defaults. The endpoint is TLS 1.2-only,
    # so a successful handshake proves TLS 1.2 negotiation without a client-side override.
    $wrongHostRejected = $false
    try { Invoke-RestMethod -Method Get -Uri "https://127.0.0.1:$port/health" -TimeoutSec 5 | Out-Null }
    catch { $wrongHostRejected = $true }
    if (-not $wrongHostRejected) { throw "TLS accepted a certificate whose SAN does not match the requested IP address." }

    $rootThumbprint = $rootCertificate.Thumbprint
    Remove-Item -LiteralPath ("Cert:\LocalMachine\Root\" + $rootThumbprint) -Force
    $untrustedCertificateRejected = $false
    try { Invoke-RestMethod -Method Get -Uri "https://localhost:$port/health" -TimeoutSec 5 | Out-Null }
    catch { $untrustedCertificateRejected = $true }
    finally { $rootCertificate = Import-Certificate -FilePath $cerPath -CertStoreLocation "Cert:\LocalMachine\Root" }
    if (-not $untrustedCertificateRejected) { throw "TLS accepted a server certificate after its trust anchor was removed." }
    $restoredHealth = Invoke-RestMethod -Method Get -Uri "https://localhost:$port/health" -TimeoutSec 5
    if ($restoredHealth.ok -ne $true) { throw "TLS did not recover after restoring the trusted test certificate." }

    $entropy = [Text.Encoding]::UTF8.GetBytes("Ticket-Hardware-Inventory:" + $agentId)
    $clear = [Text.Encoding]::UTF8.GetBytes($oldTokenText)
    try { $protected = [Security.Cryptography.ProtectedData]::Protect($clear,$entropy,[Security.Cryptography.DataProtectionScope]::LocalMachine) }
    finally { [Array]::Clear($clear,0,$clear.Length) }
    [IO.File]::WriteAllBytes($tokenPath,$protected)
    $config = @{
        Inventory = @{
            Endpoint = "https://localhost:$port/api/hardware-inventory.php"
            AgentId = $agentId
            IntervalMinutes = 1440
            MaxQueuedSnapshots = 10000
            DataDirectory = $dataPath
            CredentialFile = "agent.token.dpapi"
        }
        Logging = @{ LogLevel = @{ Default = "Information" } }
    } | ConvertTo-Json -Depth 6
    [IO.File]::WriteAllText($oldConfigPath,$config,[Text.UTF8Encoding]::new($false))
    Copy-Item $publishedAgent (Join-Path $installPath "HardwareInventory.Agent.exe")
    $oldExeHash = (Get-FileHash (Join-Path $installPath "HardwareInventory.Agent.exe") -Algorithm SHA256).Hash
    $oldConfigHash = (Get-FileHash $oldConfigPath -Algorithm SHA256).Hash
    $oldTokenHash = (Get-FileHash $tokenPath -Algorithm SHA256).Hash

    # Seed an encrypted offline snapshot before starting the previous real Windows service.
    Seed-HwiRollbackQueue
    # Start the previous real Windows service and prove its old DPAPI token is accepted by the token-validating HTTPS endpoint while draining the protected queue.
    & sc.exe create $oldServiceName binPath= "`"$(Join-Path $installPath 'HardwareInventory.Agent.exe')`"" start= demand DisplayName= "Ticket Hardware Inventory Rollback Test" | Out-Null
    if ($LASTEXITCODE -ne 0) { throw "Could not create previous test service." }
    Start-HwiTestService $oldServiceName
    $initialMarkerCount = Wait-ForAcceptedMarker $serverLog "hwi-rollback-queue-preservation" 0 60
    Stop-Service -Name $oldServiceName -Force
    (Get-Service -Name $oldServiceName).WaitForStatus([System.ServiceProcess.ServiceControllerStatus]::Stopped,[TimeSpan]::FromSeconds(30))
    Seed-HwiRollbackQueue

    # The replacement is deliberately not a Windows service. Its startup must fail after the old service is stopped and moved.
    $signedNonServiceFixture = Join-Path $env:SystemRoot "System32\whoami.exe"
    if (-not (Test-Path -LiteralPath $signedNonServiceFixture -PathType Leaf)) { throw "Windows test runner does not provide the signed whoami.exe rollback fixture." }
    Copy-Item -LiteralPath $signedNonServiceFixture -Destination (Join-Path $publishPath "HardwareInventory.Agent.exe") -Force
    $replacementSignature = Get-AuthenticodeSignature -FilePath (Join-Path $publishPath "HardwareInventory.Agent.exe")
    if ($replacementSignature.Status -ne "Valid") { throw "The signed rollback fixture is not Authenticode-valid: $($replacementSignature.Status)" }
    $secureToken = ConvertTo-SecureString $newTokenText -AsPlainText -Force
    try {
        & $installer -AgentId $agentId -Endpoint "https://localhost:$port/api/hardware-inventory.php" -PublishPath $publishPath -InstallPath $installPath -ServiceName $oldServiceName -TokenSecureString $secureToken
        throw "Installer unexpectedly accepted the invalid replacement service."
    }
    catch {
        if ($_.Exception.Message -notmatch "previous installation was restored") { throw }
    }
    finally { $secureToken.Dispose() }

    if (-not (Test-Path $oldConfigPath)) { throw "Previous appsettings.json was not restored." }
    if ((Get-FileHash $oldConfigPath -Algorithm SHA256).Hash -ne $oldConfigHash) { throw "Previous Agent configuration changed during rollback." }
    if ((Get-FileHash (Join-Path $installPath "HardwareInventory.Agent.exe") -Algorithm SHA256).Hash -ne $oldExeHash) { throw "Previous Agent executable was not restored." }
    if ((Get-FileHash $tokenPath -Algorithm SHA256).Hash -ne $oldTokenHash) { throw "Previous DPAPI token file was not restored." }
    $restored = Get-Service -Name $oldServiceName -ErrorAction Stop
    $restored.WaitForStatus([System.ServiceProcess.ServiceControllerStatus]::Running,[TimeSpan]::FromSeconds(30))
    $afterRollbackMarkerCount = Wait-ForAcceptedMarker $serverLog "hwi-rollback-queue-preservation" $initialMarkerCount 60
    if ($afterRollbackMarkerCount -le $initialMarkerCount) { throw "The restored Agent did not ACK the SQLite queue item that was present during rollback." }
    Assert-HwiRestrictedAcl $dataPath
    foreach ($dataItem in @(Get-ChildItem -LiteralPath $dataPath -Force -Recurse)) { Assert-HwiRestrictedAcl $dataItem.FullName }
    Assert-HwiRestrictedAcl $tokenPath
    if (Get-ChildItem -LiteralPath (Split-Path -Parent $installPath) -Directory -Filter "Ticket Hardware Inventory.backup.*") { throw "Unexpected leftover installation backup after successful rollback." }
    if (Get-ChildItem -LiteralPath $dataPath -File -Filter ".agent-token-*.bak") { throw "Temporary DPAPI token backup was not removed after successful rollback." }
    Write-Host "Installer rollback integration passed: old files, appsettings, DPAPI token, protected SQLite queue ACK, SYSTEM/Administrators-only ACLs, running Windows service, TLS 1.2 and certificate rejection checks."
}
finally {
    $service = Get-Service -Name $oldServiceName -ErrorAction SilentlyContinue
    if ($service) {
        if ($service.Status -ne "Stopped") { Stop-Service -Name $oldServiceName -Force -ErrorAction SilentlyContinue }
        & sc.exe delete $oldServiceName | Out-Null
        Start-Sleep -Seconds 2
    }
    if ($serverProcess -and -not $serverProcess.HasExited) { Stop-Process -Id $serverProcess.Id -Force -ErrorAction SilentlyContinue }
    if ($rootCertificate) { Remove-Item -LiteralPath ("Cert:\LocalMachine\Root\" + $rootCertificate.Thumbprint) -Force -ErrorAction SilentlyContinue }
    if ($rootSigningCertificate) { Remove-Item -LiteralPath ("Cert:\LocalMachine\My\" + $rootSigningCertificate.Thumbprint) -Force -ErrorAction SilentlyContinue }
    if ($certificate) { Remove-Item -LiteralPath ("Cert:\LocalMachine\My\" + $certificate.Thumbprint) -Force -ErrorAction SilentlyContinue }
    $env:ProgramData = $oldProgramData
    foreach ($name in @("HWI_MOCK_CERT","HWI_MOCK_CERT_PASSWORD","HWI_MOCK_TOKEN","HWI_MOCK_LOG","HWI_MOCK_PORT","HWI_MOCK_TLS12_ONLY")) { Remove-Item "Env:$name" -ErrorAction SilentlyContinue }
    Remove-Item -LiteralPath $tempRoot -Recurse -Force -ErrorAction SilentlyContinue
}
