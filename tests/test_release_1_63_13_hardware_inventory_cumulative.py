#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""نگهبان بستهٔ ۱٫۶۳٫۱۳ (Hardware Inventory) — بسته باید روی payload ۱٫۶۳٫۱۲ r7 ساخته شده باشد.

ریشهٔ اشکال: بستهٔ ایجنت از سورس ۱٫۶۳٫۱۰ ساخته شده بود و نصب آن، اصلاحات ۱٫۶۳٫۱۱ و ۱٫۶۳٫۱۲
را بی‌صدا برمی‌گرداند (یادداشت‌های نسخه، اعطای سوپروایز، README/VERSION). این آزمون سه چیز را
ماشینی قفل می‌کند:

1. manifest درست است (نسخه، پیش‌نیاز، مهاجرت‌ها، وضعیت انتشار).
2. هیچ فایلی از payload ۱٫۶۳٫۱۲ r7 در بسته گم یا تغییرنکرده نشده است — مگر فایل‌هایی که
   صریحاً در `REVIEWED_DRIFT` آمده‌اند.
3. اصلاحات ۱۱/۱۲ در کد مخزن هنوز سر جای خود هستند (یادداشت نسخه، اعطای ۶‑مجوزی سوپروایز)
   و برچسب مهاجرت‌ها ۱٫۶۳٫۱۳ است.

اجرا: python3 tests/test_release_1_63_13_hardware_inventory_cumulative.py
"""

from __future__ import annotations

import hashlib
import json
import re
import unittest
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PACKAGE = ROOT / "downloads/ticket-update-1.63.13-hardware-inventory-cumulative-20261204-r6.zip"
BASE = ROOT / "downloads/ticket-update-1.63.12-r7-cumulative-non-hwi-20261204.zip"
MIGRATIONS = [
    "043-hardware-inventory-core.sql",
    "044-hardware-inventory-notes-and-tags.sql",
    "045-hardware-inventory-profiles.sql",
    "046-hardware-inventory-security-hardening.sql",
    "047-hardware-inventory-independent-permissions.sql",
    "048-hardware-inventory-view-permission-dependency.sql",
    "049-hardware-inventory-search-index.sql",
    "050-hardware-inventory-handovers.sql",
]

# فایل‌هایی که ۱٫۶۳٫۱۳ عمداً تغییر داده است (بقیهٔ payload ۱٫۶۳٫۱۲ باید بایت‌به‌بایت بماند).
REVIEWED_DRIFT = {
    ".env.example",
    "README.md",
    "index.php",
    # 1.63.13 deliberately teaches the fresh-install schema the module tables so a
    # clean install matches an upgraded install (was: module tables only in
    # schema.sql + migrations, so `install-empty-db.sql` produced a broken install).
    "install-empty-db.sql",
    "lib/release-notes.php",
    "lib/render.php",
    "permissions.php",
    "schema.sql",
    "system-update.php",
    "tests/test_release_1_63_12_cumulative_non_hwi.py",
    "xlsx-writer.php",
}


# فایل‌های تکراری که عمداً از بسته حذف شده‌اند (کپی SQL زیر files/migrations/).
REMOVED_FROM_PACKAGE = {
    "migrations/041-food-monthly-prices-and-leftover-allocations.sql",
    "migrations/042-food-invoice-finalization-state.sql",
}


class Release16313HardwareInventoryTests(unittest.TestCase):
    def test_manifest_contract(self):
        self.assertTrue(PACKAGE.is_file(), f"release ZIP missing: {PACKAGE.name}")
        with zipfile.ZipFile(PACKAGE) as archive:
            manifest = json.loads(archive.read("manifest.json"))
            self.assertEqual(manifest["version"], "1.63.13")
            self.assertEqual(manifest["requires_version"], "1.63.10")
            self.assertEqual(manifest["revision"], "r6")
            self.assertEqual(manifest["date"], "2026-12-04")
            self.assertEqual(manifest["migrations"], MIGRATIONS)
            self.assertEqual(manifest["release_status"], "RELEASE")
            self.assertEqual(archive.read("files/VERSION").decode().strip(), "1.63.13")
            for name in MIGRATIONS:
                self.assertIn(f"migrations/{name}", archive.namelist())
            for name, expected in manifest["sha256"].items():
                self.assertEqual(hashlib.sha256(archive.read(f"files/{name}")).hexdigest(), expected, name)
            self.assertFalse(
                any("RELEASE-ACCEPTANCE-1.63.14" in name for name in archive.namelist()),
                "سند نسخهٔ ۱٫۶۳٫۱۴ نباید داخل بستهٔ ۱٫۶۳٫۱۳ باشد",
            )

    def test_1312_payload_is_preserved(self):
        """هستهٔ این تحویل: هیچ فایلی از r7 گم/عقب‌گرد نشود."""
        with zipfile.ZipFile(BASE) as base, zipfile.ZipFile(PACKAGE) as archive:
            base_manifest = json.loads(base.read("manifest.json"))
            names = set(archive.namelist())
            for name in base_manifest["files"]:
                if name == "VERSION" or name in REMOVED_FROM_PACKAGE:
                    continue
                self.assertIn(f"files/{name}", names, f"فایل payload ۱٫۶۳٫۱۲ در بسته نیست: {name}")
                if name in REVIEWED_DRIFT:
                    continue
                self.assertEqual(
                    archive.read(f"files/{name}"),
                    base.read(f"files/{name}"),
                    f"فایل payload ۱٫۶۳٫۱۲ بدون بازبینی تغییر کرده است: {name}",
                )

    def test_module_and_tables_are_present(self):
        with zipfile.ZipFile(PACKAGE) as archive:
            names = set(archive.namelist())
            for required in (
                "files/modules/hardware-inventory/Page.php",
                "files/modules/hardware-inventory/AssetBridge.php",
                "files/modules/hardware-inventory/Ingest.php",
                "files/modules/hardware-inventory/DomainIntegration.php",
                "files/modules/hardware-inventory/Views.php",
                "files/modules/hardware-inventory/Profile.php",
                "files/api/hardware-inventory.php",
                "files/tools/maintain-hardware-inventory.php",
            ):
                self.assertIn(required, names)
            schema = archive.read("files/schema.sql").decode("utf-8")
            for table in ("hardware_inventory_agents", "hardware_inventory_snapshots", "hardware_inventory_events"):
                self.assertIn(table, schema)

    def test_schema_labels_migrations_as_16313(self):
        schema = (ROOT / "schema.sql").read_text(encoding="utf-8")
        for name in MIGRATIONS:
            self.assertRegex(schema, rf"\('1\.63\.13', '{re.escape(name)}'\),?", f"برچسب نسخهٔ مهاجرت: {name}")
        self.assertNotRegex(schema, r"\('1\.63\.12', '04\d-hardware-inventory")

    def test_r6_hardware_inventory_and_transport_fixes_are_in_the_artifact(self):
        reviewed_files = (
            "modules/hardware-inventory/agent/HardwareInventory.Agent/InventoryCollector.cs",
            "modules/hardware-inventory/CollectorAccess.php",
            "hardware-inventory.php",
            "api/hardware-inventory.php",
            "modules/hardware-inventory/agent/HardwareInventory.Agent/InventoryTransport.cs",
            "modules/hardware-inventory/agent/START-HERE.ps1",
            "modules/hardware-inventory/agent/install.ps1",
            "modules/hardware-inventory/agent/deploy-via-smb.ps1",
            "tools/hardware-inventory/one-line-collector.ps1",
            "tests/test_hwi_one_line_collector_static.py",
            "tests/test_hwi_collector_security_static.py",
            "modules/hardware-inventory/agent/Collect-HardwareInventory.ps1",
            "modules/hardware-inventory/Profile.php",
            "modules/hardware-inventory/Page.php",
            "modules/hardware-inventory/Ingest.php",
            "tools/maintain-hardware-inventory.php",
            "tests/test_hardware_inventory_contract.php",
            "tests/test_hardware_inventory_extraction_static.py",
            "tests/test_hwi_release_package.php",
            "docs/HARDWARE-INVENTORY-1.63.13-RELEASE-FA.md",
            "docs/HARDWARE-INVENTORY-EXACT-STEPS-FA.md",
            "docs/HARDWARE-INVENTORY-STEP-BY-STEP-FA.md",
            "docs/hardware-inventory/RELEASE-ACCEPTANCE-1.63.13-FA.md",
            "downloads/CHANGE-REPORT-FA-1.63.13-hardware-inventory-cumulative.md",
        )
        with zipfile.ZipFile(PACKAGE) as archive:
            for relative in reviewed_files:
                self.assertEqual(archive.read(f"files/{relative}"), (ROOT / relative).read_bytes(), relative)
            agent = archive.read("files/modules/hardware-inventory/agent/HardwareInventory.Agent/InventoryCollector.cs").decode("utf-8")
            powershell = archive.read("files/modules/hardware-inventory/agent/Collect-HardwareInventory.ps1").decode("utf-8")
            profile = archive.read("files/modules/hardware-inventory/Profile.php").decode("utf-8")
            page = archive.read("files/modules/hardware-inventory/Page.php").decode("utf-8")
            ingest = archive.read("files/modules/hardware-inventory/Ingest.php").decode("utf-8")
            self.assertIn("selected_chassis_id_matches_target_mac", agent)
            self.assertIn('info["source"]="gateway"', agent)
            self.assertIn("Get-WmiObject -Class Win32_IP4RouteTable", powershell)
            self.assertNotIn("function Normalize-HwiMac", powershell)
            self.assertIn("multiple_neighbors_no_interface_or_mac_match", powershell)
            self.assertIn("?: $usableIp($switch['gateway_ip'] ?? '')", profile)
            self.assertIn("'snapshot_id' => $snapshotId", page)
            self.assertIn("'port_description'", ingest)

            api = archive.read("files/api/hardware-inventory.php").decode("utf-8")
            transport = archive.read("files/modules/hardware-inventory/agent/HardwareInventory.Agent/InventoryTransport.cs").decode("utf-8")
            access = archive.read("files/modules/hardware-inventory/CollectorAccess.php").decode("utf-8")
            entry = archive.read("files/hardware-inventory.php").decode("utf-8")
            collector = archive.read("files/tools/hardware-inventory/one-line-collector.ps1").decode("utf-8-sig")
            self.assertIn("https_required", api)
            self.assertIn("Uri.UriSchemeHttps", transport)
            self.assertNotIn("AllowInsecureHttp", transport)
            self.assertIn("HWI_COLLECTOR_CAPABILITY_TTL = 900", access)
            self.assertIn("hash_equals", access)
            self.assertIn("hwi_collector_capability_valid('collector-download'", entry)
            self.assertIn("hwi_inbox_enabled", entry)
            self.assertIn("MaximumRedirection 0", collector)
            self.assertIn("Uri]::UriSchemeHttps", collector)
            self.assertNotIn("ServerCertificateValidationCallback", collector)

    def test_1112_fixes_survive_the_merge(self):
        notes = (ROOT / "lib/release-notes.php").read_text(encoding="utf-8")
        for version in ("'1.63.13'", "'1.63.12'", "'1.63.11'"):
            self.assertIn(version, notes, f"یادداشت نسخه {version} گم شده است")
        permissions = (ROOT / "permissions.php").read_text(encoding="utf-8")
        start = permissions.index("function user_can_supervisor_grants()")
        block = permissions[start : permissions.index("}", start)]
        for code in ("supervisor.panel", "supervisor.decide", "supervisor.reopen", "queue.view", "ticket.edit", "ticket.view_all"):
            self.assertIn(f"'{code}'", block, f"اعطای سوپروایز باید «{code}» را بدهد")

    def test_package_has_no_merge_conflict_markers(self):
        """A rebase once shipped conflict markers inside PHP files; never again."""
        with zipfile.ZipFile(PACKAGE) as archive:
            offenders = []
            for name in archive.namelist():
                if not name.endswith((".php", ".ps1", ".js", ".css", ".sql")):
                    continue
                body = archive.read(name).decode("utf-8", "ignore")
                if "<<<<<<<" in body or ">>>>>>>" in body or "\n=======\n" in body:
                    offenders.append(name)
        self.assertEqual([], offenders, "conflict markers inside the package")

    def test_updater_accepts_the_package(self):
        """Replays the validation system-update.php performs before it touches a system."""
        with zipfile.ZipFile(PACKAGE) as archive:
            manifest = json.loads(archive.read("manifest.json"))
            names = set(archive.namelist())
            migrations = manifest["migrations"]
            self.assertEqual(len({m.lower() for m in migrations}), len(migrations), "duplicate migration name")
            for migration in migrations:
                self.assertRegex(migration, r"^\d{3}-[a-z0-9-]+\.sql$")
                self.assertIn(f"migrations/{migration}", names, f"migration file missing from the ZIP: {migration}")
            for name in manifest["files"]:
                self.assertFalse(name.startswith("/") or ".." in name.split("/"),
                                 f"unsafe path in manifest: {name}")
                self.assertIn(f"files/{name}", names, f"declared file missing: {name}")
            # The 1.63.12 payload legitimately carries two older food-module SQL files
            # under files/ (they are not in this package's migration list). What must
            # never happen again is shipping *this* module's migrations twice: an old
            # package did that and left a foreign 049 on the target install.
            duplicated = {n[len("files/migrations/"):] for n in names if n.startswith("files/migrations/")}
            self.assertEqual(duplicated & set(migrations), set(),
                             "this release ships its own migrations a second time under files/migrations")
            archived = {n[6:] for n in names if n.startswith("files/") and not n.endswith("/")}
            self.assertEqual(archived, set(manifest["files"]), "manifest files and ZIP content differ")
            self.assertEqual(archive.read("files/VERSION").decode("ascii").strip(), manifest["version"])

    def test_sha256_sidecar_matches_zip(self):
        sidecar = PACKAGE.with_suffix(PACKAGE.suffix + ".sha256")
        self.assertTrue(sidecar.is_file(), f"SHA-256 sidecar missing: {sidecar.name}")
        expected = sidecar.read_text(encoding="ascii").split()[0]
        self.assertEqual(hashlib.sha256(PACKAGE.read_bytes()).hexdigest(), expected)


if __name__ == "__main__":
    unittest.main(verbosity=2)
