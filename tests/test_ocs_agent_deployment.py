from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


def read(path):
    return (ROOT / path).read_text(encoding="utf-8")


gpo = read("client-agent/Install-OCSAgent-GPO.bat")
task = read("client-agent/Configure-OCSInventory-Task.ps1")
collector = read("client-agent/Collect-OCSInventory.ps1")
builder = read("tools/build_ocs_inventory_update.py")
docs = read("docs/hardware-inventory/OCS-INTEGRATION.md")

checks = {
    "GPO uses standalone mode and installs no OCS service": "/NO_SERVICE" in gpo,
    "GPO configures the collector task after Agent installation": "Configure-OCSInventory-Task.ps1" in gpo,
    "GPO requires non-secret HTTPS endpoint configuration": "ITSM_OCS_ADAPTER_ENDPOINT" in gpo and "ITSM_INVENTORY_ENDPOINT" in gpo,
    "task installer rejects non-HTTPS endpoints": "$AdapterEndpoint.Scheme -ne 'https'" in task and "$InventoryEndpoint.Scheme -ne 'https'" in task,
    "task runs as Local SYSTEM": "/RU SYSTEM" in task and "/RL HIGHEST" in task,
    "task is daily and logs collector output": "/SC DAILY" in task and "collector.log" in task,
    "client schedule is deterministically spread across off-peak hours": "ToUInt32($hostHash, 0) % 240" in task,
    "collector requires per-device machine credentials": "ITSM_OCS_DEVICE_SECRET" in collector and "ITSM_OCS_DEVICE_ID" in collector,
    "collector defaults to HTTPS": "ارسال اطلاعات فقط از طریق HTTPS مجاز است" in collector,
    "update builder includes task provisioning script": '"client-agent/Configure-OCSInventory-Task.ps1"' in builder,
    "integration guide documents scheduled deployment": "Scheduled Task" in docs,
}

failed = False
for name, ok in checks.items():
    print(("[PASS] " if ok else "[FAIL] ") + name)
    failed = failed or not ok

raise SystemExit(1 if failed else 0)
