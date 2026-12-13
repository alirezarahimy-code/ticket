#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""نگهبان بستهٔ آپدیت ۱٫۶۳٫۱۴ — رفع باگ «تب رایانه‌ها و شناسنامه».

تضمین می‌کند:
  ۱) ZIP و `.sha256` هم‌خوان‌اند و آرشیو سالم است.
  ۲) `VERSION` داخل بسته `1.63.14` و پیش‌نیاز `1.63.13` است و **هیچ مهاجرت تازه‌ای**
     ندارد (این نسخه فقط نمایش/مسیر را عوض می‌کند).
  ۳) همهٔ ۱۸۹ فایل بستهٔ ۱٫۶۳٫۱۳ در بسته مانده‌اند (هیچ فایلی حذف نشده) و فقط
     فایل‌های عمدیِ DRIFT با مخزن فرق دارند.
  ۴) خودِ اصلاح داخل بسته است: نشانی صریح تب‌ها و مسیر `computers`.
"""

from __future__ import annotations

import hashlib
import json
import unittest
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
DOWNLOADS = ROOT / "downloads"
PACKAGE = DOWNLOADS / "ticket-update-1.63.14-hardware-inventory-tabs-20261205.zip"
BASE = DOWNLOADS / "ticket-update-1.63.13-hardware-inventory-cumulative-20261205.zip"
REPORT = "downloads/CHANGE-REPORT-FA-1.63.14-hardware-inventory-tabs.md"

# تنها فایل‌هایی که اجازهٔ تفاوت با ۱٫۶۳٫۱۳ دارند.
EXPECTED_DRIFT = {
    "README.md",
    "VERSION",
    "hardware-inventory.php",
    "index.php",
    "lib/release-notes.php",
    "modules/hardware-inventory/Dashboard.php",
    "modules/hardware-inventory/Page.php",
    "modules/hardware-inventory/Views.php",
}


class Package16314Test(unittest.TestCase):
    @classmethod
    def setUpClass(cls) -> None:
        cls.zip = zipfile.ZipFile(PACKAGE)
        cls.manifest = json.loads(cls.zip.read("manifest.json"))

    @classmethod
    def tearDownClass(cls) -> None:
        cls.zip.close()

    def test_checksum_sidecar_matches(self) -> None:
        digest = hashlib.sha256(PACKAGE.read_bytes()).hexdigest()
        sidecar = PACKAGE.with_name(PACKAGE.name + ".sha256")
        self.assertEqual(sidecar.read_text(encoding="ascii").split(), [digest, PACKAGE.name])
        self.assertIsNone(self.zip.testzip())

    def test_version_requires_and_no_new_migrations(self) -> None:
        self.assertEqual(self.manifest["version"], "1.63.14")
        self.assertEqual(self.manifest["requires_version"], "1.63.13")
        self.assertEqual(self.zip.read("files/VERSION"), b"1.63.14\n")
        with zipfile.ZipFile(BASE) as base:
            base_manifest = json.loads(base.read("manifest.json"))
        self.assertEqual(
            self.manifest["migrations"],
            base_manifest["migrations"],
            "۱.۶۳.۱۴ نباید مهاجرت تازه داشته باشد",
        )
        self.assertEqual(len(base_manifest["migrations"]), 8)

    def test_all_16313_files_survive_and_only_expected_files_drift(self) -> None:
        with zipfile.ZipFile(BASE) as base:
            base_manifest = json.loads(base.read("manifest.json"))
            self.assertLessEqual(
                set(base_manifest["files"]), set(self.manifest["files"]), "فایلی از ۱.۶۳.۱۳ حذف شده"
            )
            changed = {
                name
                for name in base_manifest["files"]
                if base.read(f"files/{name}") != self.zip.read(f"files/{name}")
            }
        self.assertEqual(changed, EXPECTED_DRIFT, "تغییر خارج از فهرست بررسی‌شده")

    def test_the_tab_fix_is_actually_inside_the_package(self) -> None:
        views = self.zip.read("files/modules/hardware-inventory/Views.php").decode("utf-8")
        self.assertIn("$href = 'hardware-inventory.php?view=' . $key", views)
        self.assertNotIn("$key === 'computers' ? 'hardware-inventory.php'", views)
        page = self.zip.read("files/modules/hardware-inventory/Page.php").decode("utf-8")
        self.assertIn("if ($hwiView === 'computers') {", page)
        self.assertIn("Cache-Control: no-store", page)
        dashboard = self.zip.read("files/modules/hardware-inventory/Dashboard.php").decode("utf-8")
        self.assertIn('href="hardware-inventory.php?view=computers"', dashboard)
        index = self.zip.read("files/index.php").decode("utf-8")
        self.assertIn("hardware-inventory.php?view=computers", index)
        self.assertIn(REPORT, self.manifest["files"])
        self.assertIn("tests/test_hwi_tab_routing_static.py", self.manifest["files"])

    def test_payload_matches_the_repository(self) -> None:
        for name in self.manifest["files"]:
            # گزارش تغییرات هم داخل مخزن و هم در بسته است و باید یکی باشد.
            self.assertEqual(
                self.zip.read(f"files/{name}"),
                (ROOT / name).read_bytes(),
                f"{name} با مخزن یکی نیست",
            )


if __name__ == "__main__":
    unittest.main(verbosity=2)
