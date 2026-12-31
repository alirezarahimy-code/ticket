from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]

def read(path):
    return (ROOT / path).read_text(encoding="utf-8")

collector = read("client-agent/Collect-OCSInventory.ps1")
installer = read("client-agent/Install-OCSAgent-GPO.ps1")
provision = read("client-agent/Provision-OCSCredentials.ps1")
task = read("client-agent/Configure-OCSInventory-Task.ps1")
uninstall = read("client-agent/Uninstall-OCSAgent.ps1")
adapter = read("api/ocs-adapter.php")
provisioner = read("tools/provision-ocs-gpo.php")

assert "#requires -Version 2.0" in collector
assert "OCSInventory.exe" in collector or "OcsExecutable" in collector
assert "/local=" in collector and "/xml=" in collector
assert "X-Agent-ID" in collector and "X-Agent-Signature" in collector
assert "HMACSHA256" in collector
assert "acknowledged" in collector
assert "outbox" in collector.lower()
assert "Filter '*.ocs'" in collector
assert collector.index("$remainingXml.Count -eq 0") < collector.index("Filter '*.ocs'")
assert "Remove-Item -LiteralPath $xmlFile.FullName" in collector
assert collector.index("acknowledged") < collector.index("Remove-Item -LiteralPath $xmlFile.FullName")
assert "Tls12" in collector
assert "function Add-HwiSupplementalInventory" in collector
assert "Win32_SystemEnclosure" in collector
assert "Win32_UserProfile" in collector
assert "SecurityCenter2" in collector
assert "HWI_EXTENSIONS" in collector
assert "https" in collector.lower()
assert collector.count("function New-HwiSignature") == 1
assert collector.count("function Invoke-HwiPost") == 1
assert collector.count("$runId = [Guid]::NewGuid()") == 1
assert "ConvertFrom-StringData" in collector
assert "agentToken -notmatch" in collector
assert "Tls12" in collector
assert "\n        -or $agentToken -notmatch" not in collector
assert "Only after every XML" not in collector
assert "$maxOutboxFiles = 500" in collector
assert "$maxOutboxBytes = 1073741824" in collector
assert "defer new OCS scan without deleting queued files" in collector

assert "#requires -Version 2.0" in installer
assert "$PSScriptRoot" not in installer
assert "$scriptRoot = Split-Path -Parent $MyInvocation.MyCommand.Path" in installer
assert "2.11.0.1" in installer
assert "/NO_SERVICE" in installer
assert "/NOTAG" not in installer and "/notag" not in collector
assert "HWI_OCS_CREDENTIAL_ROOT" in installer
assert "Install-OCSAgent-GPO.ps1" not in installer
assert "Legacy Ticket Agent was not removed" in installer

assert "icacls.exe" in provision
assert "S-1-5-18" in provision and "S-1-5-32-544" in provision
assert "agent_id=" in provision and "agent_token=" in provision

assert "schtasks.exe /Create" in task
assert "/RU SYSTEM" in task
assert "DAILY" in task

assert "PurgeData" in uninstall
assert "hardware_inventory_ocs_previous_tokens" in adapter
assert "hardware_inventory_ocs_credentials" in adapter
assert "hardware_inventory_ocs_credentials" in provisioner
assert "hardware_inventory_ocs_previous_tokens" in provisioner
assert "UPDATE hardware_inventory_agents SET token_hash" not in provisioner
assert "agent_hostname_binding_mismatch" in adapter
assert "hwi_ocs_parse_xml" in adapter

print("OCS deployment script contract passed.")
