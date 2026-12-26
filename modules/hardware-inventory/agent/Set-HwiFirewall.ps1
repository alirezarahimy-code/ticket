# Local inventory only. This script never creates, removes, or enables rules.
[CmdletBinding()]
param([ValidateSet('Server','Target')][string]$Role = 'Server', [switch]$Check)
$result = [ordered]@{ok=$false; role=$Role; rules=@(); warnings=@()}
try {
    if (!$Check) { throw 'This tool is read-only. Use -Check to inspect local firewall rules.' }
    $rules = Get-NetFirewallRule -PolicyStore ActiveStore -ErrorAction Stop
    $result.rules = @($rules | Where-Object { $_.DisplayName -like "ITSM HWI $Role *" } | ForEach-Object {
        [ordered]@{name=$_.DisplayName; enabled=$_.Enabled.ToString(); direction=$_.Direction.ToString(); action=$_.Action.ToString()}
    })
    if (!$result.rules.Count) { $result.warnings += 'No matching HWI policy rule found. This does not establish reachability.' }
    $result.ok = $true
} catch {
    $result.warnings += $_.Exception.Message
}
$result | ConvertTo-Json -Depth 5 -Compress
if (!$result.ok) { exit 2 }
