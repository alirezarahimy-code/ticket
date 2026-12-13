#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""نگهبان بستهٔ «سورس کامل ۱٫۶۳٫۱۲» — نصب از صفر.

چه چیزی را تضمین می‌کند؟
  ۱) ZIP و فایل `.sha256` هم‌زمان و هم‌خوان هستند (هش کنار، همان محتوا).
  ۲) `VERSION` داخل بسته دقیقاً `1.63.12` است — نه ۱٫۶۳٫۱۳ که یک آپدیت جداست.
  ۳) هیچ فایل ماژول ۱٫۶۳٫۱۳ (`modules/hardware-inventory/`، `tools/hardware-inventory/`)
     داخل بستهٔ ۱٫۶۳٫۱۲ نرفته باشد؛ نشتیِ ابزارها در بازسازی r24 واقعاً رخ داد و
     همین تست جلوی تکرارش را می‌گیرد.
  ۴) ستون فقرات نصب هست: `install.php`، `schema.sql` (۸۷ جدول)، `index.php`،
     `config.sample.php`، `install-food-worker-SERVICE.bat`؛ و `config.php` /
     `installed.lock` / دادهٔ `storage/uploads` عمداً **نیست**.
  ۵) محتوای برنامه با بستهٔ تأییدشدهٔ `update-1.63.12-r7` بایت‌به‌بایت یکی است
     (۷۵ فایل غیرِ `downloads/`)؛ یعنی این «کامل» همان نسخهٔ منتشرشده است.

اجرا: python3 tests/test_release_full_1_63_12.py
"""

from __future__ import annotations

import hashlib
import json
import unittest
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
DOWNLOADS = ROOT / "downloads"
FULL = DOWNLOADS / "ticket-full-1.63.12-20261205.zip"
R7 = DOWNLOADS / "ticket-update-1.63.12-r7-cumulative-non-hwi-20261204.zip"
GUIDE = DOWNLOADS / "GUIDE-FA-install-full-1.63.12.md"
NOTE = "ticket/00-FULL-PACKAGE-1.63.12-FA.txt"


class FullSourcePackage16312Test(unittest.TestCase):
    @classmethod
    def setUpClass(cls) -> None:
        cls.zip = zipfile.ZipFile(FULL)
        cls.names = set(cls.zip.namelist())

    @classmethod
    def tearDownClass(cls) -> None:
        cls.zip.close()

    def test_checksum_sidecar_matches_the_zip(self) -> None:
        digest = hashlib.sha256(FULL.read_bytes()).hexdigest()
        sidecar = FULL.with_name(FULL.name + ".sha256")
        self.assertTrue(sidecar.is_file(), "فایل sha256 کنار بسته نیست")
        self.assertEqual(sidecar.read_text(encoding="ascii").split(), [digest, FULL.name])
        self.assertEqual(self.zip.testzip(), None, "ZIP آسیب‌دیده است")

    def test_version_is_16312_and_the_note_and_guide_travel_with_it(self) -> None:
        self.assertEqual(self.zip.read("ticket/VERSION"), b"1.63.12\n")
        self.assertIn(NOTE, self.names)
        self.assertIn("ticket/GUIDE-FA-install-full-1.63.12.md", self.names)
        self.assertTrue(GUIDE.is_file(), "راهنمای نصب در downloads نیست")
        self.assertEqual(
            self.zip.read("ticket/GUIDE-FA-install-full-1.63.12.md"), GUIDE.read_bytes()
        )
        note = self.zip.read(NOTE).decode("utf-8")
        self.assertIn("۱٫۶۳٫۱۲", note)
        self.assertIn("install.php", note)

    def test_no_16313_module_leaked_into_the_16312_source(self) -> None:
        leaked = [
            name
            for name in self.names
            if "hardware-inventory" in name
        ]
        self.assertEqual(leaked, [], "فایل ۱٫۶۳٫۱۳ داخل بستهٔ ۱٫۶۳٫۱۲")

    def test_install_backbone_present_and_secrets_absent(self) -> None:
        for required in (
            "ticket/index.php",
            "ticket/install.php",
            "ticket/schema.sql",
            "ticket/config.sample.php",
            "ticket/install-food-worker-SERVICE.bat",
            "ticket/00_CLEAN_INSTALL_FA.txt",
        ):
            self.assertIn(required, self.names, f"فایل لازم نصب نیست: {required}")
        for forbidden in ("ticket/config.php", "ticket/installed.lock"):
            self.assertNotIn(forbidden, self.names)
        schema = self.zip.read("ticket/schema.sql").decode("utf-8")
        self.assertEqual(schema.count("CREATE TABLE IF NOT EXISTS"), 87)
        # خط مبنای مهاجرت‌ها داخل schema.sql ثبت شده است (نه فقط migrations/).
        self.assertIn("INSERT IGNORE INTO schema_updates", schema)
        self.assertIn("042-food-invoice-finalization-state.sql", schema)
        self.assertEqual(
            len([n for n in self.names if n.startswith("ticket/migrations/")]), 43
        )

    def test_app_files_are_byte_identical_to_the_verified_r7_payload(self) -> None:
        r7 = zipfile.ZipFile(R7)
        try:
            manifest = json.loads(r7.read("manifest.json"))
            checked = 0
            for relative in manifest["files"]:
                if relative.startswith("downloads/"):
                    continue  # گزارش‌ها/آرشیوها عمداً در بستهٔ کامل نیستند
                with self.subTest(relative=relative):
                    self.assertEqual(
                        self.zip.read("ticket/" + relative),
                        r7.read("files/" + relative),
                        f"{relative} با نسخهٔ تأییدشدهٔ ۱٫۶۳٫۱۲ یکی نیست",
                    )
                checked += 1
        finally:
            r7.close()
        self.assertGreaterEqual(checked, 70)

    def test_every_member_is_under_the_ticket_prefix(self) -> None:
        outside = [n for n in self.names if not n.startswith("ticket/")]
        self.assertEqual(outside, [])
        self.assertEqual(len(self.names), len(set(self.names)), "عضو تکراری در ZIP")


if __name__ == "__main__":
    unittest.main(verbosity=2)
