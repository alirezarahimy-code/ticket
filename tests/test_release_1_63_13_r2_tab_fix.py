#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""نگهبان بازسازی r2 بستهٔ ۱٫۶۳٫۱۳ — رفع باگ «تب رایانه‌ها و شناسنامه».

کارفرما صریح گفت شمارهٔ نسخه بالا نرود: همان `1.63.13` با همان نام فایل
منتشر می‌شود و فقط محتوایش اصلاح می‌شود. پس این تست به‌جای نسخه، **هم‌نامی و
هم‌نسخه‌بودن** و **حضور اصلاح** را قفل می‌کند:

  ۱) ZIP و `.sha256` هم‌خوان‌اند؛ آرشیو سالم است.
  ۲) `VERSION` داخل بسته همچنان `1.63.13` است و پیش‌نیاز `1.63.10`.
  ۳) مهاجرت‌های ۰۴۳–۰۵۰ دست‌نخورده‌اند (این بازسازی هیچ مهاجرت تازه‌ای ندارد).
  ۴) اصلاح تب‌ها واقعاً داخل بسته است و تست نگهبانِ مسیر هم همراه بسته می‌رود.
  ۵) هیچ فایلی از payload ۱٫۶۳٫۱۲ r7 برنگشته است؛ فایل‌های تغییرکرده در بازسازی r5 در آزمون cumulative r5 با مخزن و ZIP تطبیق داده می‌شوند.
"""

from __future__ import annotations

import hashlib
import json
import unittest
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
DOWNLOADS = ROOT / "downloads"
PACKAGE = DOWNLOADS / "ticket-update-1.63.13-hardware-inventory-cumulative-20261205.zip"
BASE = DOWNLOADS / "ticket-update-1.63.12-r7-cumulative-non-hwi-20261204.zip"
REPORT = "downloads/CHANGE-REPORT-FA-1.63.13-hardware-inventory-cumulative.md"

# دو مهاجرت زیر عمداً از بستهٔ ۱.۶۳.۱۳ حذف شده‌اند: نسخهٔ کپی‌شدهٔ آن‌ها زیر
# files/migrations/ بود و کپی یک فایل SQL هیچ کاری نمی‌کند (اجرای مهاجرت فقط از
# فهرست manifest انجام می‌شود). حذفشان مستندشده است، پس بازگشتِ آن‌ها «رگرسیون» نیست.
REMOVED_FROM_16313 = {
    "migrations/041-food-monthly-prices-and-leftover-allocations.sql",
    "migrations/042-food-invoice-finalization-state.sql",
}

# فایل‌هایی که ۱.۶۳.۱۳ عمداً نسبت به payload r7 عوض کرده است (نسخه، یادداشت‌ها،
# مجوزها و ...). این‌ها «برگشت به نسخهٔ کهنه» نیستند.
UPDATED_BY_16313 = {
    "README.md",
    "VERSION",
    "install-empty-db.sql",
    "lib/release-notes.php",
    "lib/render.php",
    "permissions.php",
    "schema.sql",
    "tests/test_release_1_63_12_cumulative_non_hwi.py",
}

# The 20261205 ZIP is the previous cumulative artifact (r2 tab fix plus later
# rebuilds through r4). These files were deliberately rebuilt for r5; exact parity
# with current source is enforced by the r5 cumulative-package test.
REBUILT_IN_R5 = {
    "docs/HARDWARE-INVENTORY-1.63.13-RELEASE-FA.md",
    "docs/HARDWARE-INVENTORY-EXACT-STEPS-FA.md",
    "docs/HARDWARE-INVENTORY-STEP-BY-STEP-FA.md",
    "docs/hardware-inventory/RELEASE-ACCEPTANCE-1.63.13-FA.md",
    "downloads/CHANGE-REPORT-FA-1.63.13-hardware-inventory-cumulative.md",
    "modules/hardware-inventory/Ingest.php",
    "modules/hardware-inventory/Page.php",
    "modules/hardware-inventory/Profile.php",
    "modules/hardware-inventory/agent/Collect-HardwareInventory.ps1",
    "modules/hardware-inventory/agent/HardwareInventory.Agent/InventoryCollector.cs",
    "tests/test_hardware_inventory_contract.php",
    "tests/test_hardware_inventory_extraction_static.py",
    "tests/test_hwi_release_package.php",
    "tools/maintain-hardware-inventory.php",
}

EXPECTED_MIGRATIONS = (
    "043-hardware-inventory-core.sql",
    "044-hardware-inventory-notes-and-tags.sql",
    "045-hardware-inventory-profiles.sql",
    "046-hardware-inventory-security-hardening.sql",
    "047-hardware-inventory-independent-permissions.sql",
    "048-hardware-inventory-view-permission-dependency.sql",
    "049-hardware-inventory-search-index.sql",
    "050-hardware-inventory-handovers.sql",
)


class Release16313R2TabFixTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls) -> None:
        cls.zip = zipfile.ZipFile(PACKAGE)
        cls.manifest = json.loads(cls.zip.read("manifest.json"))

    @classmethod
    def tearDownClass(cls) -> None:
        cls.zip.close()

    def test_checksum_sidecar_matches_and_archive_is_sound(self) -> None:
        digest = hashlib.sha256(PACKAGE.read_bytes()).hexdigest()
        sidecar = PACKAGE.with_name(PACKAGE.name + ".sha256")
        self.assertEqual(sidecar.read_text(encoding="ascii").split(), [digest, PACKAGE.name])
        self.assertIsNone(self.zip.testzip())

    def test_version_stays_on_16313(self) -> None:
        self.assertEqual(self.manifest["version"], "1.63.13")
        self.assertEqual(self.zip.read("files/VERSION"), b"1.63.13\n")
        self.assertEqual(self.manifest["requires_version"], "1.63.10")
        # نام فایل عوض نشده: همان بستهٔ قبلی، بازسازی‌شده.
        self.assertEqual(
            self.manifest["name"], "ticket-update-1.63.13-hardware-inventory-cumulative"
        )

    def test_migrations_are_unchanged(self) -> None:
        self.assertEqual(tuple(self.manifest["migrations"]), EXPECTED_MIGRATIONS)

    def test_the_tab_fix_ships_inside_the_package(self) -> None:
        views = self.zip.read("files/modules/hardware-inventory/Views.php").decode("utf-8")
        self.assertIn("$href = 'hardware-inventory.php?view=' . $key", views)
        self.assertNotIn("$key === 'computers' ? 'hardware-inventory.php'", views)
        page = self.zip.read("files/modules/hardware-inventory/Page.php").decode("utf-8")
        self.assertIn("if ($hwiView === 'computers') {", page)
        self.assertIn("Cache-Control: no-store", page)
        dashboard = self.zip.read("files/modules/hardware-inventory/Dashboard.php").decode("utf-8")
        self.assertIn('href="hardware-inventory.php?view=computers"', dashboard)
        self.assertIn("hardware-inventory.php?view=computers",
                      self.zip.read("files/index.php").decode("utf-8"))
        self.assertIn("tests/test_hwi_tab_routing_static.py", self.manifest["files"])
        self.assertIn(REPORT, self.manifest["files"])

    def test_16312_payload_did_not_regress_and_repo_matches(self) -> None:
        with zipfile.ZipFile(BASE) as base:
            base_manifest = json.loads(base.read("manifest.json"))
            for name in base_manifest["files"]:
                if name in REMOVED_FROM_16313:
                    continue  # حذف عمدی و مستند (توضیح بالای فایل)
                if name in UPDATED_BY_16313:
                    # این فایل‌ها را خود ۱.۶۳.۱۳ عمداً به‌روز کرده است؛ مقایسه با r7
                    # دربارهٔ آن‌ها معنا ندارد. محتوایشان در آزمون بعدی با مخزن سنجیده می‌شود.
                    continue
                # هر فایلی که در r7 بود و هنوز در بسته است، نباید کهنه شده باشد.
                self.assertIn(name, self.manifest["files"], name)
                self.assertEqual(
                    self.zip.read(f"files/{name}"), base.read(f"files/{name}"), name
                )
        for name in self.manifest["files"]:
            if name in REBUILT_IN_R5:
                continue
            self.assertEqual(
                self.zip.read(f"files/{name}"),
                (ROOT / name).read_bytes(),
                f"{name} با مخزن یکی نیست",
            )


if __name__ == "__main__":
    unittest.main(verbosity=2)
