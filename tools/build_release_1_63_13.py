#!/usr/bin/env python3
"""Build the 1.63.13 Hardware Inventory cumulative update (r6) on the 1.63.12 r7 payload.

The package the vendor agent produced was a delta against 1.63.10, so installing it on a
1.63.12 system silently reverted the 1.63.11/1.63.12 fixes (release notes, supervisor grant,
README/version). This builder takes the verified r7 payload as the base, keeps every 1.63.11
and 1.63.12 file, and adds the reviewed 1.63.13 differences plus the current hardware-inventory fixes.
"""
from __future__ import annotations

import argparse
import hashlib
import json
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
VERSION = "1.63.13"
REQUIRES = "1.63.10"
DATE = (2026, 12, 4, 12, 0, 0)
SLUG = "hardware-inventory-cumulative"
PACKAGE_DATE = "20261204-r6"
PREPARATION_PACKAGE_DATE = "20261204-r6-windows-prep"
REVISION = "r6"
AGENT_EXE = "modules/hardware-inventory/agent/publish/win-x64/HardwareInventory.Agent.exe"
MIGRATIONS = (
    "043-hardware-inventory-core.sql",
    "044-hardware-inventory-notes-and-tags.sql",
    "045-hardware-inventory-profiles.sql",
    "046-hardware-inventory-security-hardening.sql",
    "047-hardware-inventory-independent-permissions.sql",
    "048-hardware-inventory-view-permission-dependency.sql",
    "049-hardware-inventory-search-index.sql",
    "050-hardware-inventory-handovers.sql",
)
BASE_PACKAGE = ROOT / "downloads/ticket-update-1.63.12-r7-cumulative-non-hwi-20261204.zip"
REPORT = "downloads/CHANGE-REPORT-FA-1.63.13-hardware-inventory-cumulative.md"

# فایل‌هایی که عمداً از بسته حذف می‌شوند: نسخهٔ کپی‌شدهٔ مهاجرت‌های ماژول غذا زیر
# files/migrations/ است. کپی یک فایل SQL هیچ کاری انجام نمی‌دهد (اجرای مهاجرت فقط از
# فهرست manifest انجام می‌شود) و همین الگو باعث شد در نصب‌ها فایل‌های SQL غریبه در
# پوشهٔ migrations/ برنامه باقی بمانند. اجرای مهاجرت‌ها دست‌نخورده است.
REMOVED = {
    "migrations/041-food-monthly-prices-and-leftover-allocations.sql",
    "migrations/042-food-invoice-finalization-state.sql",
}

# فایل‌هایی که نسبت به payload r7 اضافه/به‌روز شده‌اند (۱٫۶۳٫۱۳).
ADDITIONS = (
    ".env.example",
    "README.md",
    "VERSION",
    "api/hardware-inventory.php",
    # 1.63.13: the fresh-install schema now carries the module tables (043-050) and
    # rebuild-final drops them, so a clean install and a rebuild behave like an
    # upgraded install. Deliberate change, hence listed here.
    "install-empty-db.sql",
    "docs/architecture/rebuild-final.sql",
    "00-INSTALL-1.63.13-FA.txt",
    "docs/HARDWARE-INVENTORY-1.63.13-AD-FA.md",
    "docs/HARDWARE-INVENTORY-1.63.13-AGENT-FA.md",
    "docs/HARDWARE-INVENTORY-1.63.13-EXTERNAL-SOURCES-FA.md",
    "docs/HARDWARE-INVENTORY-1.63.13-END-TO-END-FA.md",
    "docs/HARDWARE-INVENTORY-1.63.13-INSTALL-GUIDE-FA.md",
    "docs/HARDWARE-INVENTORY-1.63.13-LOCAL-COLLECTOR-FA.md",
    "docs/HARDWARE-INVENTORY-1.63.13-QUICKSTART-FA.md",
    "docs/HARDWARE-INVENTORY-1.63.13-RELEASE-FA.md",
    "docs/HARDWARE-INVENTORY-1.63.13-ROLLBACK-FA.md",
    "docs/hardware-inventory/LEGACY-ASSET-TABLES-FA.md",
    "docs/hardware-inventory/RELEASE-ACCEPTANCE-1.63.13-FA.md",
    "docs/hardware-inventory/preview/computers.html",
    "docs/hardware-inventory/preview/handover.html",
    "docs/hardware-inventory/preview/index.html",
    "docs/hardware-inventory/preview/reports.html",
    "docs/hardware-inventory/preview/shared.css",
    "hardware-inventory.php",
    "index.php",
    "lib/release-notes.php",
    "lib/render.php",
    "modules/hardware-inventory/.htaccess",
    "modules/hardware-inventory/AssetBridge.php",
    "modules/hardware-inventory/CollectorAccess.php",
    "modules/hardware-inventory/Dashboard.php",
    "modules/hardware-inventory/Handover.php",
    "modules/hardware-inventory/Diagnostics.php",
    "modules/hardware-inventory/Export.php",
    "modules/hardware-inventory/DomainIntegration.php",
    "modules/hardware-inventory/Ingest.php",
    "modules/hardware-inventory/Page.php",
    "modules/hardware-inventory/Profile.php",
    "modules/hardware-inventory/README-FA.md",
    "modules/hardware-inventory/THIRD-PARTY-NOTICES.md",
    "modules/hardware-inventory/Views.php",
    "modules/hardware-inventory/agent/Collect-HardwareInventory.ps1",
    "modules/hardware-inventory/agent/HardwareInventory.Agent/AgentOptions.cs",
    "modules/hardware-inventory/agent/HardwareInventory.Agent/CredentialStore.cs",
    "modules/hardware-inventory/agent/HardwareInventory.Agent/DirectoryCollector.cs",
    "modules/hardware-inventory/agent/HardwareInventory.Agent/DiskInventory.cs",
    "modules/hardware-inventory/agent/HardwareInventory.Agent/HardwareInventory.Agent.csproj",
    "modules/hardware-inventory/agent/HardwareInventory.Agent/InventoryCollector.cs",
    "modules/hardware-inventory/agent/HardwareInventory.Agent/InventoryEnrichment.cs",
    "modules/hardware-inventory/agent/HardwareInventory.Agent/InventoryTransport.cs",
    "modules/hardware-inventory/agent/HardwareInventory.Agent/InventoryWorker.cs",
    "modules/hardware-inventory/agent/HardwareInventory.Agent/OutboxStore.cs",
    "modules/hardware-inventory/agent/HardwareInventory.Agent/Program.cs",
    "modules/hardware-inventory/agent/HardwareInventory.Agent/appsettings.json",
    # CI publishes this exact Windows binary; deployment code enables itself only when it is present.
    "modules/hardware-inventory/agent/publish/win-x64/HardwareInventory.Agent.exe",
    "modules/hardware-inventory/agent/build-agent.ps1",
    "modules/hardware-inventory/agent/Install-HardwareInventory.ps1",
    "modules/hardware-inventory/agent/README-FA.md",
    "modules/hardware-inventory/agent/deploy-via-smb.ps1",
    "modules/hardware-inventory/agent/install.ps1",
    "modules/hardware-inventory/agent/publish-win-x64.ps1",
    "modules/hardware-inventory/agent/uninstall.ps1",
    "permissions.php",
    "schema.sql",
    "system-update.php",
    "tests/test_release_1_63_12_cumulative_non_hwi.py",
    "tests/test_hardware_inventory_dashboard_handover_static.py",
    "tests/test_hardware_inventory_entry_points_static.py",
    "tests/test_hardware_inventory_extraction_static.py",
    "tools/create-hardware-inventory-agent.php",
    "tools/hardware-inventory/Explain-Profile.php",
    "tools/hardware-inventory/Sign-Agent.ps1",
    "INSTALL-INVENTORY.cmd",
    "Install-Inventory.ps1",
    "modules/hardware-inventory/DeploymentQueue.php",
    "tests/test_hardware_inventory_api.php",
    "tests/test_hardware_inventory_contract.php",
    "tests/test_hardware_inventory_full_app_smoke.php",
    "tests/test_hardware_inventory_migrations.php",
    "tests/test_hardware_inventory_page_smoke.php",
    "tests/test_hardware_inventory_doc_counts_static.py",
    "tests/test_hwi_handover_print_runtime.php",
    "tests/test_hwi_tab_routing_static.py",
    "tests/test_hwi_one_line_collector_static.py",
    "tests/test_hwi_collector_security_static.py",
    "tests/test_hwi_release_r3_static.py",
    "tools/hardware-inventory/one-line-collector.ps1",
    "tools/publish-agent-release.py",
    "tools/publish-agent-release.ps1",
    "downloads/AGENT-RELEASE-NOTES-FA.md",
    "docs/HARDWARE-INVENTORY-SIMPLE-FA.md",
    "docs/HARDWARE-INVENTORY-STEP-BY-STEP-FA.md",
    "docs/HARDWARE-INVENTORY-MASS-DEPLOY-FA.md",
    "docs/HARDWARE-INVENTORY-EXACT-STEPS-FA.md",
    "tools/hardware-inventory/Test-PowerShellFiles.ps1",
    "tools/hardware-inventory/Deploy-ToDomain.ps1",
    "modules/hardware-inventory/agent/START-HERE.ps1",
    "modules/hardware-inventory/agent/START-HERE.cmd",
    "modules/hardware-inventory/agent/HowToInstall-FA.txt",
    ".github/workflows/hardware-inventory-agent-release.yml",
    "tests/test_hwi_domain_integration_static.py",
    "tests/test_hwi_release_package.php",
    "tests/test_hwi_updater_1_63_13_apply.php",
    "tests/test_hwi_updater_apply.php",
    "tests/test_hwi_updater_base_apply.php",
    "tests/test_hwi_updater_rollback.php",
    "tests/hardware-inventory-agent-smoke/Hwi.Agent.Smoke.csproj",
    "tests/hardware-inventory-agent-smoke/Program.cs",
    "tests/hardware-inventory-agent-smoke/installer-fail-closed.ps1",
    "tests/hardware-inventory-agent-smoke/installer-rollback.ps1",
    "tests/hardware-inventory-agent-smoke/uninstaller-custom-data.ps1",
    "tests/hardware-inventory-agent-smoke/MockHttpsServer/MockHttpsServer.csproj",
    "tests/hardware-inventory-agent-smoke/MockHttpsServer/Program.cs",
    "tools/hardware-inventory/Prepare-Agent.php",
    "tools/hardware-inventory/Test-InventoryReadiness.php",
    "tools/hardware-inventory/Initialize-DeploymentQueueKey.ps1",
    "tools/hardware-inventory/Register-Deployment-WorkerTask.ps1",
    "tools/hardware-inventory/Initialize-InternalCodeSigning.ps1",
    "tools/hardware-inventory/Install-InternalCodeSigningTrust.ps1",
    "tools/hardware-inventory/Measure-AgentPerformance.ps1",
    "tools/hardware-inventory/Update-DocFieldCounts.ps1",
    "tools/run-hardware-inventory-deployment-worker.php",
    "tools/hardware-inventory/Test-NetworkAcceptance.ps1",
    "tools/legacy-asset-tables-audit.php",
    "tools/maintain-hardware-inventory.php",
    "tools/manage-hardware-inventory-agent.php",
    "xlsx-writer.php",
    REPORT,
)


def digest(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()


def write_zip(path: Path, entries: dict[str, bytes]) -> str:
    path.parent.mkdir(parents=True, exist_ok=True)
    with zipfile.ZipFile(path, "w", zipfile.ZIP_DEFLATED, compresslevel=9) as archive:
        for name, content in sorted(entries.items()):
            info = zipfile.ZipInfo(name, DATE)
            info.compress_type = zipfile.ZIP_DEFLATED
            info.external_attr = 0o644 << 16
            archive.writestr(info, content)
    sha = digest(path.read_bytes())
    path.with_suffix(path.suffix + ".sha256").write_text(f"{sha}  {path.name}\n", encoding="ascii")
    return sha


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument(
        "--prepare-without-windows-agent",
        action="store_true",
        help=(
            "Build a clearly marked, non-release updater package without the Windows Agent EXE "
            "so the server/module update can be tested before the Windows build is ready."
        ),
    )
    args = parser.parse_args()
    preparation_only = args.prepare_without_windows_agent
    additions = tuple(name for name in ADDITIONS if name != AGENT_EXE) if preparation_only else ADDITIONS
    preparation_exclusions = {AGENT_EXE} if preparation_only else set()

    if (ROOT / "VERSION").read_text(encoding="ascii").strip() != VERSION:
        raise SystemExit(f"Root VERSION must be {VERSION}")
    if not BASE_PACKAGE.is_file():
        raise SystemExit(f"Cumulative 1.63.12 r7 base package missing: {BASE_PACKAGE.name}")

    with zipfile.ZipFile(BASE_PACKAGE) as base:
        base_manifest = json.loads(base.read("manifest.json"))
    if base_manifest["version"] != "1.63.12":
        raise SystemExit("Base package is not the 1.63.12 release")

    names = (set(base_manifest["files"]) | set(additions)) - REMOVED - preparation_exclusions
    files: dict[str, bytes] = {}
    for name in sorted(names):
        path = ROOT / name
        if not path.is_file():
            raise SystemExit(f"Required release file missing: {name}")
        files[name] = path.read_bytes()
    files["VERSION"] = f"{VERSION}\n".encode("ascii")

    # هر فایل ۱٫۶۳٫۱۱/۱٫۶۳٫۱۲ که در بستهٔ r7 بود باید با همان محتوای مخزن در بسته بماند؛
    # فقط فایل‌های ADDITIONS اجازهٔ تفاوت با payload r7 را دارند.
    allowed_drift = set(additions) | {"VERSION"}
    with zipfile.ZipFile(BASE_PACKAGE) as base:
        for name in base_manifest["files"]:
            if name in ("VERSION",) or name in allowed_drift or name in REMOVED or name in preparation_exclusions:
                continue
            if base.read(f"files/{name}") != files[name]:
                raise SystemExit(f"1.63.12 payload drifted without review: {name}")

    # ── دروازهٔ r2: اصلاح تب‌ها باید داخل خود بسته باشد. اگر این دو شرط نباشند،
    # بسته‌ای ساخته می‌شود که دوباره همان باگ «همیشه داشبورد» را دارد.
    views_src = files["modules/hardware-inventory/Views.php"].decode("utf-8")
    if "$href = 'hardware-inventory.php?view=' . $key" not in views_src:
        raise SystemExit("tab links are not explicit ?view=… (1.63.13 r2 fix missing)")
    page_src = files["modules/hardware-inventory/Page.php"].decode("utf-8")
    if "if ($hwiView === 'computers') {" not in page_src:
        raise SystemExit("the computers route is missing from Page.php (1.63.13 r2 fix missing)")
    if "tests/test_hwi_one_line_collector_static.py" not in files:
        raise SystemExit("the one-line collector test is missing from the package")
    if "tools/hardware-inventory/one-line-collector.ps1" not in files:
        raise SystemExit("the zero-config collector script is missing from the package")

    # ── r5: the current Hardware Inventory fixes must be in the actual ZIP.
    collector_src = files["modules/hardware-inventory/agent/HardwareInventory.Agent/InventoryCollector.cs"].decode("utf-8")
    if "selected_chassis_id_matches_target_mac" not in collector_src or 'NormalizeMac(Get(row,"ChassisId")?.ToString())==targetMac' not in collector_src:
        raise SystemExit("r5 LLDP ChassisId-to-route-interface-MAC comparison is missing")
    ps_src = files["modules/hardware-inventory/agent/Collect-HardwareInventory.ps1"].decode("utf-8")
    if "Get-WmiObject -Class Win32_IP4RouteTable" not in ps_src or "multiple_neighbors_no_interface_or_mac_match" not in ps_src:
        raise SystemExit("r5 PowerShell Windows 7 route fallback / explicit LLDP selection status is missing")
    if "function Normalize-HwiMac" in ps_src or "if ($info.management_ip -eq '' -and $info.gateway_ip -ne '')" not in ps_src:
        raise SystemExit("r5 must preserve the approved PowerShell MAC logic and independent gateway fallback")
    profile_src = files["modules/hardware-inventory/Profile.php"].decode("utf-8")
    if "?: $usableIp($switch['gateway_ip'] ?? '')" not in profile_src:
        raise SystemExit("r5 switch_ip payload-gateway fallback is missing")
    if "'snapshot_id' => $snapshotId" not in page_src or "$withoutSnapshot" not in page_src or "$withoutData" not in page_src:
        raise SystemExit("r5 snapshot-backed profile extraction and separate no-data counts are missing")
    ingest_src = files["modules/hardware-inventory/Ingest.php"].decode("utf-8")
    if "['system_name', 'management_ip', 'gateway_ip', 'port_id', 'port_description']" not in ingest_src:
        raise SystemExit("r5 switch fields are missing from snapshot search")

    # r6: ship only the HTTPS/HMAC Agent and the capability-gated legacy bootstrap.
    api_src = files["api/hardware-inventory.php"].decode("utf-8")
    transport_src = files["modules/hardware-inventory/agent/HardwareInventory.Agent/InventoryTransport.cs"].decode("utf-8")
    installer_src = files["modules/hardware-inventory/agent/install.ps1"].decode("utf-8-sig")
    start_src = files["modules/hardware-inventory/agent/START-HERE.ps1"].decode("utf-8-sig")
    deploy_src = files["modules/hardware-inventory/agent/deploy-via-smb.ps1"].decode("utf-8-sig")
    entry_src = files["hardware-inventory.php"].decode("utf-8")
    capability_src = files["modules/hardware-inventory/CollectorAccess.php"].decode("utf-8")
    collector_src = files["tools/hardware-inventory/one-line-collector.ps1"].decode("utf-8-sig")
    if "if (!hwi_request_is_https())" not in api_src or "https_required" not in api_src:
        raise SystemExit("r6 Agent API no longer fails closed on non-HTTPS requests")
    if "uri.Scheme != Uri.UriSchemeHttps" not in transport_src or "AllowInsecureHttp" in transport_src:
        raise SystemExit("r6 Agent transport must enforce HTTPS with normal certificate validation")
    for name, source in (("installer", installer_src), ("START-HERE", start_src), ("domain deployer", deploy_src)):
        if "AllowInsecureHttp" in source or "Uri]::UriSchemeHttps" not in source:
            raise SystemExit(f"r6 {name} must require HTTPS and expose no insecure-HTTP bypass")
    if "HWI_COLLECTOR_CAPABILITY_TTL = 900" not in capability_src or "hash_equals" not in capability_src:
        raise SystemExit("r6 short-lived, timing-safe Collector capability validation is missing")
    if "hwi_collector_capability_valid('setup'" not in entry_src or "hwi_collector_capability_valid('collector-download'" not in entry_src:
        raise SystemExit("r6 Collector setup and download routes must use separate scoped capabilities")
    if "setting('hwi_inbox_enabled', '0') === '1'" not in entry_src:
        raise SystemExit("r6 Collector setup must remain disabled until an administrator opts in")
    if "MaximumRedirection 0" not in collector_src or "[Uri]::UriSchemeHttps" not in collector_src:
        raise SystemExit("r6 one-line Collector bootstrap must require HTTPS and reject redirects")
    if "ServerCertificateValidationCallback" in collector_src or "http://" in collector_src.lower():
        raise SystemExit("r6 one-line Collector bootstrap contains an insecure transport bypass")
    if "-MaximumRedirection 0" not in page_src:
        raise SystemExit("r6 one-line bootstrap download must reject redirects before executing the script")
    if "hwi_agent_allow_http" in files["modules/hardware-inventory/Page.php"].decode("utf-8"):
        raise SystemExit("r6 settings still expose a legacy Agent HTTP policy")
    if "tests/test_hwi_collector_security_static.py" not in files:
        raise SystemExit("r6 Collector security regression test is missing from the package")

    migrations = {name: (ROOT / "migrations" / name).read_bytes() for name in MIGRATIONS}
    module_files = [name for name in files if name.startswith(("modules/hardware-inventory/", "api/hardware-inventory.php"))]
    if not module_files:
        raise SystemExit("Hardware Inventory module files are missing from the package")

    if preparation_only:
        if AGENT_EXE in files:
            raise SystemExit("preparation package must not carry a stale or unverified Windows Agent executable")
    else:
        if AGENT_EXE not in files or len(files[AGENT_EXE]) < 20 * 1024 * 1024:
            raise SystemExit("embedded Windows Agent executable is missing or smaller than the minimum safety threshold")

    manifest = {
        "name": f"ticket-update-{VERSION}-{SLUG}",
        "version": VERSION,
        "requires_version": REQUIRES,
        "date": "2026-12-04",
        "revision": REVISION + "-windows-prep" if preparation_only else REVISION,
        "title": (
            "آماده‌سازی غیراِنتشاری ۱٫۶۳٫۱۳ r6 برای تکمیل Agent در Windows"
            if preparation_only else
            "به‌روزرسانی تجمیعی ۱٫۶۳٫۱۳ (بازسازی r6): موجودی سخت‌افزار و Agent اجرایی ویندوز روی پایهٔ ۱٫۶۳٫۱۲ r7"
        ),
        "migrations": list(MIGRATIONS),
        "release_status": "BUILD_PENDING" if preparation_only else "RELEASE",
        "files": sorted(files),
        "sha256": {name: digest(files[name]) for name in sorted(files)},
        "description": (
            "Cumulative 1.63.13 built on the verified 1.63.12 r7 payload (not on 1.63.10 as the vendor delta was), "
            "so the 1.63.11 and 1.63.12 fixes are preserved: release notes for 1.63.11/1.63.12, the six-code "
            "supervisor grant (panel/decide/reopen/queue/ticket.edit/ticket.view_all), the chart-manager absent-lunch "
            "subtree scope, the receipt-print font/worker-task fixes and the request-center IT client asset fix. "
            "Adds the standalone Hardware Inventory module (page under hardware_inventory.view/manage/export, "
            "HMAC-signed HTTPS ingest API, opt-in legacy Collector inbox, domain LDAP discovery and Windows Agent sources), "
            "migrations 043-050 (additive tables and indexes only; assets/tickets untouched), the raw-column XLSX writer, "
            "the package's own one-click installer (INSTALL-INVENTORY.cmd), the optional deployment queue (inactive until its tables exist), and a rollback-safe system updater that writes VERSION last. "
            + (
                "PREPARATION ONLY: the Windows Agent executable is intentionally omitted. Build it from the included source on Windows, then run the strict final builder and tests before production release. "
                if preparation_only else
                "Revision r6 includes the embedded runnable Windows Agent built from this commit, fail-closed Collector capability/TLS and Inbox policy, corrected dashboard counts/latest-snapshot ordering, trusted switch overrides and management-IP validation, and queue-retention fixes."
            )
        ),
    }
    entries = {"manifest.json": (json.dumps(manifest, ensure_ascii=False, indent=2) + "\n").encode("utf-8")}
    entries.update({f"files/{name}": value for name, value in files.items()})
    entries.update({f"migrations/{name}": value for name, value in migrations.items()})
    package_date = PREPARATION_PACKAGE_DATE if preparation_only else PACKAGE_DATE
    output = ROOT / "downloads" / f"ticket-update-{VERSION}-{SLUG}-{package_date}.zip"
    if output.exists() or output.with_suffix(output.suffix + ".sha256").exists():
        raise SystemExit(f"Refusing to overwrite an existing package artifact: {output.name}")
    sha = write_zip(output, entries)
    status = "BUILD_PENDING (no Windows Agent EXE; not for public release)" if preparation_only else "RELEASE"
    print(f"UPDATE {output.name} status={status} files={len(files)} migrations={len(migrations)} bytes={output.stat().st_size} sha256={sha}")


if __name__ == "__main__":
    main()
