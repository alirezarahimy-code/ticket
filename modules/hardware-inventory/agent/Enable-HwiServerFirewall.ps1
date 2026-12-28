# Adds inbound Windows Firewall rules for the HTTPS API of this server.
# Idempotent: an existing rule with the same name is left unchanged; rules are never removed.
[CmdletBinding()]
param([int[]]$Ports = @(443))
$ErrorActionPreference = 'Stop'
$result = [ordered]@{ ok = $false; ports = @(); created = @(); existing = @(); elevated = $false; message = '' }
try {
    $identity = [Security.Principal.WindowsIdentity]::GetCurrent()
    $isAdmin = (New-Object Security.Principal.WindowsPrincipal($identity)).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
    $result.elevated = $isAdmin
    if (-not $isAdmin) { throw 'Administrator rights are required to change Windows Firewall. Start the web server as Administrator and retry.' }
    foreach ($port in @($Ports)) {
        if ($port -lt 1 -or $port -gt 65535) { throw "Invalid port: $port" }
        $name = "ITSM HWI Server HTTPS $port"
        $existing = @(Get-NetFirewallRule -DisplayName $name -ErrorAction SilentlyContinue)
        if ($existing.Count -gt 0) {
            $valid = @($existing | Where-Object {
                $_.Enabled.ToString() -eq 'True' -and $_.Direction.ToString() -eq 'Inbound' -and $_.Action.ToString() -eq 'Allow'
            })
            if ($valid.Count -eq 0) { throw "Firewall rule '$name' exists but is not an enabled inbound allow rule; fix it manually." }
            $result.existing += $port
        } else {
            $null = New-NetFirewallRule -DisplayName $name -Direction Inbound -Action Allow -Protocol TCP -LocalPort $port -Profile Any -Enabled True
            $result.created += $port
        }
        $result.ports += $port
    }
    $result.ok = $true
    $result.message = 'Inbound firewall rule for TCP ' + (@($Ports) -join ', ') + ' is active.'
} catch {
    $result.message = $_.Exception.Message
}
$result | ConvertTo-Json -Depth 5 -Compress
if (-not $result.ok) { exit 2 }
