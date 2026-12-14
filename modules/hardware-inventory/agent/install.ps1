[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][string]$AgentId,
    [string]$PublishPath=(Join-Path $PSScriptRoot "publish\win-x64"),
    [Parameter(Mandatory=$true)][string]$Endpoint,
    [string]$ServiceName="TicketHardwareInventory",
    [string]$InstallPath="$env:ProgramFiles\TicketHardwareInventory",
    [Security.SecureString]$TokenSecureString=$null,
    [string]$ExpectedSignerThumbprint,
    [string]$ExpectedPackageSha256,
    [switch]$RequireSignedAgent
)
$ErrorActionPreference = "Stop"

$identity = [Security.Principal.WindowsIdentity]::GetCurrent()
$principal = [Security.Principal.WindowsPrincipal]::new($identity)
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    throw "Run this installer from an elevated PowerShell session (Run as Administrator)."
}
$endpointUri = $null
if (-not [Uri]::TryCreate($Endpoint, [UriKind]::Absolute, [ref]$endpointUri) -or $endpointUri.Scheme -ne [Uri]::UriSchemeHttps) {
    throw "A valid HTTPS endpoint is required. Plain HTTP is not supported and TLS certificate validation must remain enabled."
}

function Set-HwiRestrictedAcl([string]$Path,[bool]$Directory) {
    $acl = Get-Acl -LiteralPath $Path
    $acl.SetAccessRuleProtection($true,$false)
    foreach ($existingRule in @($acl.Access)) { $acl.RemoveAccessRuleAll($existingRule) }

    $systemSid = [Security.Principal.SecurityIdentifier]::new("S-1-5-18")
    $administratorsSid = [Security.Principal.SecurityIdentifier]::new("S-1-5-32-544")
    $acl.SetOwner($administratorsSid)
    $inheritance = [Security.AccessControl.InheritanceFlags]::None
    if ($Directory) {
        $inheritance = [Security.AccessControl.InheritanceFlags]::ContainerInherit -bor [Security.AccessControl.InheritanceFlags]::ObjectInherit
    }
    $fullControl = [Security.AccessControl.FileSystemRights]::FullControl
    $allow = [Security.AccessControl.AccessControlType]::Allow
    $acl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new($systemSid,$fullControl,$inheritance,[Security.AccessControl.PropagationFlags]::None,$allow))
    $acl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new($administratorsSid,$fullControl,$inheritance,[Security.AccessControl.PropagationFlags]::None,$allow))
    Set-Acl -LiteralPath $Path -AclObject $acl

    $verified = Get-Acl -LiteralPath $Path
    if (-not $verified.AreAccessRulesProtected) { throw "ACL inheritance remains enabled for $Path." }
    foreach ($rule in @($verified.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier]))) {
        if ($rule.IdentityReference.Value -notin @("S-1-5-18","S-1-5-32-544") -or $rule.AccessControlType -ne $allow) {
            throw "Unexpected ACL principal or deny rule remains on $Path."
        }
    }
}
function Protect-HwiCredentialFile([string]$Path) {
    Set-HwiRestrictedAcl -Path $Path -Directory $false
}
function Protect-HwiDataDirectory([string]$Path) {
    Set-HwiRestrictedAcl -Path $Path -Directory $true
    $children = @(Get-ChildItem -LiteralPath $Path -Force -Recurse -ErrorAction Stop | Sort-Object { $_.FullName.Length })
    foreach ($item in $children) {
        if (($item.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0) {
            throw "Reparse points are not allowed inside the Agent data directory ($($item.FullName))."
        }
        Set-HwiRestrictedAcl -Path $item.FullName -Directory ([bool]$item.PSIsContainer)
    }
}
try { [void][Guid]::Parse($AgentId) } catch { throw "AgentId must be a valid UUID." }

$exeName = "HardwareInventory.Agent.exe"
if (-not (Test-Path (Join-Path $PublishPath $exeName)) -and (Test-Path (Join-Path $PSScriptRoot $exeName))) {
    $PublishPath = $PSScriptRoot
}
$sourceExe = Join-Path $PublishPath $exeName
if (-not (Test-Path $sourceExe)) { throw "Publish output not found at $PublishPath" }
# Integrity policy: a matching Authenticode signer, or a SHA-256 pinned in the
# deployment manifest, or an explicit -AllowUnsigned. A code-signing certificate is
# not available in every organisation, so the hash is the portable guarantee.
if (-not [string]::IsNullOrWhiteSpace($ExpectedPackageSha256)) {
    $expectedHash = ($ExpectedPackageSha256 -replace '\s','').ToLowerInvariant()
    $actualHash = (Get-FileHash -LiteralPath $sourceExe -Algorithm SHA256).Hash.ToLowerInvariant()
    if ($actualHash -ne $expectedHash) {
        throw "Agent executable hash does not match the deployment manifest; refusing to install."
    }
}
# Verify Authenticode before touching an existing service, token or installation.
$signature = Get-AuthenticodeSignature -FilePath $sourceExe
if ($signature.Status -notin @("Valid", "NotSigned")) {
    throw "Agent executable has an invalid or untrusted Authenticode signature: $($signature.Status)."
}
if ($RequireSignedAgent -and $signature.Status -ne "Valid") {
    throw "A valid Authenticode signature is required by installation policy."
}
if (-not [string]::IsNullOrWhiteSpace($ExpectedSignerThumbprint)) {
    $expected = ($ExpectedSignerThumbprint -replace '\s','').ToUpperInvariant()
    if ($signature.Status -ne "Valid" -or $signature.SignerCertificate.Thumbprint.ToUpperInvariant() -ne $expected) {
        throw "Agent signer thumbprint does not match the configured trusted publisher."
    }
}

$installParent = Split-Path -Parent $InstallPath
New-Item -ItemType Directory -Force -Path $installParent | Out-Null
$nonce = [Guid]::NewGuid().ToString("N")
$stagePath = "$InstallPath.stage.$nonce"
$backupPath = "$InstallPath.backup.$nonce"
$data = Join-Path $env:ProgramData "TicketHardwareInventory"
$credentialFile = "agent.token.dpapi"
$previousInstallExists = Test-Path $InstallPath
if ($previousInstallExists) {
    $oldConfigPath = Join-Path $InstallPath "appsettings.json"
    if (-not (Test-Path -LiteralPath $oldConfigPath -PathType Leaf)) {
        throw "An existing Agent installation has no appsettings.json. Refusing upgrade because the offline queue identity cannot be verified. Restore the original config or perform an explicitly documented clean reinstall after exporting the queue."
    }
    try {
        $oldConfig = Get-Content -LiteralPath $oldConfigPath -Raw | ConvertFrom-Json
        $oldInventory = $oldConfig.Inventory
        $oldAgentId = [string]($oldInventory.AgentId)
        if ([string]::IsNullOrWhiteSpace($oldAgentId)) {
            throw "Previous Agent configuration has no AgentId; refusing to reuse an unverified offline queue."
        }
        if (-not [string]::Equals($oldAgentId, $AgentId, [StringComparison]::OrdinalIgnoreCase)) {
            throw "AgentId mismatch. Refusing to move an offline queue to a different device identity."
        }
        $oldDataDirectory = [string]($oldInventory.DataDirectory)
        if ($oldDataDirectory) {
            if (-not [IO.Path]::IsPathRooted($oldDataDirectory)) { throw "Previous Agent DataDirectory is not an absolute path." }
            $data = $oldDataDirectory
        }
        $oldCredentialFile = [string]($oldInventory.CredentialFile)
        if ($oldCredentialFile) {
            if ([IO.Path]::GetFileName($oldCredentialFile) -ne $oldCredentialFile) { throw "Previous credential filename is invalid." }
            $credentialFile = $oldCredentialFile
        }
    }
    catch {
        throw "Cannot safely upgrade the existing Agent configuration: $($_.Exception.Message)"
    }
}
$tokenPath = Join-Path $data $credentialFile
if ($previousInstallExists -and -not (Test-Path -LiteralPath $tokenPath -PathType Leaf)) {
    throw "An existing Agent installation has no protected token file at $tokenPath. Refusing upgrade because rollback cannot restore the previous Agent credentials."
}
$secure = $TokenSecureString
$disposeSecure = $false
if ($null -eq $secure) {
    $secure = Read-Host "Agent token (input hidden)" -AsSecureString
    $disposeSecure = $true
}
$bstr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
try { $Token = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($bstr) }
finally {
    [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr)
    if ($disposeSecure) { $secure.Dispose() }
}
if ([string]::IsNullOrWhiteSpace($Token)) { throw "Agent token cannot be empty." }

$tokenBackup = Join-Path $data ".agent-token-$nonce.bak" # Keep rollback credentials inside the ACL-protected ProgramData directory.
$previousService = Get-Service -Name $ServiceName -ErrorAction SilentlyContinue
$previousServiceExists = $null -ne $previousService
$previousServiceStopped = $false
$previousServiceDeleted = $false
$previousInstallMoved = $false
$newInstallPlaced = $false
$tokenReplaced = $false
$previousTokenExists = Test-Path $tokenPath
$newServiceCreated = $false
$rollbackFailed = $false

try {
    # Stage and validate all files before touching a running installation.
    New-Item -ItemType Directory -Force -Path $stagePath | Out-Null
    Copy-Item -Path (Join-Path $PublishPath "*") -Destination $stagePath -Recurse -Force
    if (-not (Test-Path (Join-Path $stagePath $exeName))) { throw "Staged Agent executable is missing." }

    New-Item -ItemType Directory -Force -Path $data | Out-Null
    Protect-HwiDataDirectory -Path $data
    if ($previousTokenExists) {
        Copy-Item -LiteralPath $tokenPath -Destination $tokenBackup -Force
        Protect-HwiCredentialFile $tokenBackup
    }

    $entropy = [Text.Encoding]::UTF8.GetBytes("Ticket-Hardware-Inventory:" + $AgentId)
    $clear = [Text.Encoding]::UTF8.GetBytes($Token)
    try {
        $protected = [Security.Cryptography.ProtectedData]::Protect($clear, $entropy, [Security.Cryptography.DataProtectionScope]::LocalMachine)
    }
    finally {
        [Array]::Clear($clear, 0, $clear.Length)
        $Token = $null
    }

    $config = @{
        Inventory = @{
            Endpoint = $Endpoint
            AgentId = $AgentId
            IntervalMinutes = 1440
            MaxQueuedSnapshots = 10000
            DataDirectory = $data
            CredentialFile = $credentialFile
        }
        Logging = @{ LogLevel = @{ Default = "Information"; "Microsoft.Hosting.Lifetime" = "Information" } }
    } | ConvertTo-Json -Depth 6
    [IO.File]::WriteAllText((Join-Path $stagePath "appsettings.json"), $config, [Text.UTF8Encoding]::new($false))

    if ($previousServiceExists) {
        if ($previousService.Status -ne "Stopped") { Stop-Service -Name $ServiceName -Force }
        (Get-Service -Name $ServiceName).WaitForStatus([System.ServiceProcess.ServiceControllerStatus]::Stopped, [TimeSpan]::FromSeconds(30))
        $previousServiceStopped = $true
        & sc.exe delete $ServiceName | Out-Null
        if ($LASTEXITCODE -ne 0) { throw "Could not remove the previous Windows service (sc.exe exit $LASTEXITCODE)." }
        $previousServiceDeleted = $true
        $previousService = $null
        for ($i = 0; $i -lt 30 -and (Get-Service -Name $ServiceName -ErrorAction SilentlyContinue); $i++) { Start-Sleep -Seconds 1 }
        if (Get-Service -Name $ServiceName -ErrorAction SilentlyContinue) { throw "Previous service is still pending deletion; refusing to replace the installation." }
    }

    if ($previousInstallExists) {
        Move-Item -LiteralPath $InstallPath -Destination $backupPath
        $previousInstallMoved = $true
    }
    Move-Item -LiteralPath $stagePath -Destination $InstallPath
    $newInstallPlaced = $true
    # Arm rollback before writing: even a partial write or subsequent ACL failure must restore the prior credential.
    $tokenReplaced = $true
    [IO.File]::WriteAllBytes($tokenPath, $protected)
    Protect-HwiCredentialFile $tokenPath

    $exe = Join-Path $InstallPath $exeName
    & sc.exe create $ServiceName binPath= "`"$exe`"" start= auto DisplayName= "Ticket Hardware Inventory Agent" | Out-Null
    if ($LASTEXITCODE -ne 0) { throw "Windows service creation failed (sc.exe exit $LASTEXITCODE)." }
    $newServiceCreated = $true
    & sc.exe description $ServiceName "Collects hardware inventory and syncs via offline queue." | Out-Null
    if ($LASTEXITCODE -ne 0) { throw "Could not set Windows service description." }
    Start-Service -Name $ServiceName
    (Get-Service -Name $ServiceName).WaitForStatus([System.ServiceProcess.ServiceControllerStatus]::Running, [TimeSpan]::FromSeconds(30))

    if (Test-Path $backupPath) { Remove-Item -LiteralPath $backupPath -Recurse -Force -ErrorAction SilentlyContinue }
    if (Test-Path $tokenBackup) { Remove-Item -LiteralPath $tokenBackup -Force -ErrorAction SilentlyContinue }
    Write-Host "Installed and running. Existing offline queue and data directory were preserved; token is protected with machine DPAPI."
    Write-Host "If the server token was rotated before this upgrade, the previous token remains accepted during the configured 7-day rollback grace period."
}
catch {
    $installError = $_.Exception.Message
    try {
        if ($newServiceCreated) {
            $newService = Get-Service -Name $ServiceName -ErrorAction SilentlyContinue
            if ($newService -and $newService.Status -ne "Stopped") { Stop-Service -Name $ServiceName -Force -ErrorAction SilentlyContinue }
            & sc.exe delete $ServiceName | Out-Null
            Start-Sleep -Seconds 2
        }
        if ($newInstallPlaced -and (Test-Path $InstallPath)) { Remove-Item -LiteralPath $InstallPath -Recurse -Force }
        if ($previousInstallMoved -and (Test-Path $backupPath)) { Move-Item -LiteralPath $backupPath -Destination $InstallPath }
        if ($tokenReplaced) {
            if ($previousTokenExists -and (Test-Path $tokenBackup)) {
                Copy-Item -LiteralPath $tokenBackup -Destination $tokenPath -Force
                Protect-HwiCredentialFile $tokenPath
            }
            elseif (-not $previousTokenExists -and (Test-Path $tokenPath)) { Remove-Item -LiteralPath $tokenPath -Force }
        }
        if ($previousServiceExists) {
            if ($previousServiceDeleted) {
                $oldExe = Join-Path $InstallPath $exeName
                & sc.exe create $ServiceName binPath= "`"$oldExe`"" start= auto DisplayName= "Ticket Hardware Inventory Agent" | Out-Null
                if ($LASTEXITCODE -ne 0) { throw "Could not restore the previous Windows service." }
                & sc.exe description $ServiceName "Collects hardware inventory and syncs via offline queue." | Out-Null
            }
            $restoredService = Get-Service -Name $ServiceName -ErrorAction SilentlyContinue
            if ($restoredService -and $restoredService.Status -ne "Running") { Start-Service -Name $ServiceName }
        }
    }
    catch {
        $rollbackFailed = $true
        throw "Agent installation failed: $installError. Automatic rollback also failed: $($_.Exception.Message). Keep backup folder $backupPath and token backup $tokenBackup; inspect Windows Service Control Manager."
    }
    throw "Agent installation failed and the previous installation was restored: $installError"
}
finally {
    if (Test-Path $stagePath) { Remove-Item -LiteralPath $stagePath -Recurse -Force -ErrorAction SilentlyContinue }
    if (-not $rollbackFailed -and (Test-Path $tokenBackup)) { Remove-Item -LiteralPath $tokenBackup -Force -ErrorAction SilentlyContinue }
}
