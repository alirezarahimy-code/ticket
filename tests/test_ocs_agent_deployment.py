from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


def read(path):
    return (ROOT / path).read_text(encoding="utf-8")


gpo = read("client-agent/Install-OCSAgent-GPO.bat")
task = read("client-agent/Configure-OCSInventory-Task.ps1")
collector = read("client-agent/Collect-OCSInventory.ps1")
provision = read("client-agent/Provision-OCSCredentials.ps1")
builder = read("tools/build_ocs_inventory_update.py")
docs = read("docs/hardware-inventory/OCS-INTEGRATION.md")

checks = {
    "GPO uses standalone mode and installs no OCS service": "/NO_SERVICE" in gpo,
    "GPO configures the collector task after Agent installation": "Configure-OCSInventory-Task.ps1" in gpo,
    "GPO requires non-secret HTTPS endpoint configuration": "ITSM_OCS_ADAPTER_ENDPOINT" in gpo and "ITSM_INVENTORY_ENDPOINT" in gpo,
    "task installer rejects non-HTTPS endpoints": "$AdapterEndpoint.Scheme -ne 'https'" in task and "$InventoryEndpoint.Scheme -ne 'https'" in task,
    "task time validation block is complete and unique": "if ($TaskTime -notmatch '^([01][0-9]|2[0-3]):[0-5][0-9]
    "task runs as Local SYSTEM": "/RU SYSTEM" in task and "/RL HIGHEST" in task,
    "task is daily and logs collector output": "/SC DAILY" in task and "collector.log" in task,
    "client schedule is deterministically spread across off-peak hours": "ToUInt32($hostHash, 0) % 240" in task,
    "collector reads credentials from a protected local file": "device-credentials.ini" in collector and "ITSM_OCS_DEVICE_SECRET" not in collector,
    "credential provisioner restricts file ACL to SYSTEM and Administrators": "S-1-5-18:(F)" in provision and "S-1-5-32-544:(F)" in provision,
    "GPO provisions per-computer credentials from a protected share": "ITSM_OCS_CREDENTIAL_ROOT" in gpo and "Provision-OCSCredentials.ps1" in gpo,
    "collector defaults to HTTPS": "ارسال اطلاعات فقط از طریق HTTPS مجاز است" in collector,
    "update builder includes task provisioning script": '"client-agent/Configure-OCSInventory-Task.ps1"' in builder,
    "update builder includes protected credential provisioner": '"client-agent/Provision-OCSCredentials.ps1"' in builder,
    "integration guide documents scheduled deployment": "Scheduled Task" in docs,
}

failed = False
for name, ok in checks.items():
    print(("[PASS] " if ok else "[FAIL] ") + name)
    failed = failed or not ok

raise SystemExit(1 if failed else 0)
) {" in task,
    "task installer contains one copy and one registration path": task.count("Copy-Item -LiteralPath $CollectorSource") == 1 and task.count("$taskName =") == 1 and task.count("Write-Output ('Scheduled Task") == 1,
    "task runs as Local SYSTEM": "/RU SYSTEM" in task and "/RL HIGHEST" in task,
    "task is daily and logs collector output": "/SC DAILY" in task and "collector.log" in task,
    "client schedule is deterministically spread across off-peak hours": "ToUInt32($hostHash, 0) % 240" in task,
    "collector reads credentials from a protected local file": "device-credentials.ini" in collector and "ITSM_OCS_DEVICE_SECRET" not in collector,
    "credential provisioner restricts file ACL to SYSTEM and Administrators": "S-1-5-18:(F)" in provision and "S-1-5-32-544:(F)" in provision,
    "GPO provisions per-computer credentials from a protected share": "ITSM_OCS_CREDENTIAL_ROOT" in gpo and "Provision-OCSCredentials.ps1" in gpo,
    "collector defaults to HTTPS": "ارسال اطلاعات فقط از طریق HTTPS مجاز است" in collector,
    "update builder includes task provisioning script": '"client-agent/Configure-OCSInventory-Task.ps1"' in builder,
    "update builder includes protected credential provisioner": '"client-agent/Provision-OCSCredentials.ps1"' in builder,
    "integration guide documents scheduled deployment": "Scheduled Task" in docs,
}

failed = False
for name, ok in checks.items():
    print(("[PASS] " if ok else "[FAIL] ") + name)
    failed = failed or not ok

raise SystemExit(1 if failed else 0)
