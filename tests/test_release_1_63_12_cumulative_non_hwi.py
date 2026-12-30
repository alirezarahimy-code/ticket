from __future__ import annotations

import hashlib
import json
import zipfile
from pathlib import Path
import unittest

ROOT = Path(__file__).resolve().parents[1]
PACKAGE = ROOT / "downloads/ticket-update-1.63.12-r25-cumulative-non-hwi-food-warning-styling-20261206.zip"
REQUIRED_RELEASE_FILES = {
    "asset-names.php",
    "chatbot.php",
    "help-guide.php",
    "lib/release-notes.php",
    "lib/render.php",
    "modules/request-center/Actions/service-actions.php",
    "modules/request-center/Actions/ticket-actions.php",
    "modules/request-center/Pages/create.php",
    "modules/request-center/Pages/services.php",
    "modules/request-center/lib/client-assets.php",
    "modules/request-center/lib/functions.php",
    "modules/request-center/lib/http-errors.php",
    "modules/request-center/post-handler.php",
    "organization.php",
    "request-center.php",
    "downloads/CHANGE-REPORT-FA-1.63.12-r3-cumulative-non-hwi.md",
    "downloads/CHANGE-REPORT-FA-1.63.12-r4-cumulative-non-hwi.md",
    "downloads/CHANGE-REPORT-FA-1.63.12-r5-cumulative-non-hwi.md",
    "downloads/CHANGE-REPORT-FA-1.63.12-r6-cumulative-non-hwi.md",
    "tests/test_request_center_it_client_asset_static.py",
    "tests/test_food_print_font_and_worker_task_static.py",
    "assets/fonts/Vazirmatn-Regular.ttf",
    "assets/fonts/Vazirmatn-Bold.ttf",
    "assets/fonts/README.md",
    "food-ticket-templates.php",
    "food-ticket-netprint.php",
    "food-ticket-runtime.php",
    "food-ticket-selftest.php",
    "food-ticket-web/assets/food-designer.js",
    "run-food-worker-service.cmd",
    "cron/food_ticket_worker.php",
    "tools/prewindow_check.php",
    "tools/diagnose_food_worker.php",
    "tools/diagnose_food_full.php",
}

# فایل‌هایی که مخزن عمداً جلوتر از بستهٔ r25 است: یکپارچه‌سازی مهاجرت ۰۵۱ در
# اسکیمای نصب تازه (جدول و ردیف رجیستری) و به‌روزرسانی خودِ این تست به r25.
# بستهٔ r25 این یکپارچه‌سازی را در خود ندارد، پس مقایسهٔ بایت‌به‌بایت روی این
# فایل‌ها معنی ندارد — همان الگوی POST_RELEASE_WORKTREE_CHANGES.
WORKTREE_DIVERGENCE = {
    "schema.sql",
    "install-empty-db.sql",
    "tests/test_release_1_63_12_cumulative_non_hwi.py",
    "tests/test_food_absent_lunch_tab_static.py",  # ویرایش یکپارچه‌سازی: برچسب واحد سازمانی
    "tests/test_release_1_63_8_leftover_employee_list.py",  # ویرایش یکپارچه‌سازی: فراخوانی orders در r25
    "tests/test_food_reconciliation_1_63_4_static.py",  # ویرایش یکپارچه‌سازی: رندر personLabel افراد
}


class Release16312CumulativeNonHwiTests(unittest.TestCase):
    def test_package_manifest_version_base_and_scope(self):
        self.assertTrue(PACKAGE.is_file(), f"release ZIP missing: {PACKAGE.name}")
        with zipfile.ZipFile(PACKAGE) as archive:
            manifest = json.loads(archive.read("manifest.json"))
            self.assertEqual(manifest["version"], "1.63.12")
            self.assertEqual(manifest["requires_version"], "1.63.7")
            self.assertEqual(
                manifest["migrations"],
                ["042-food-invoice-finalization-state.sql", "051-food-absence-excuses.sql"],
            )
            self.assertIn("migrations/042-food-invoice-finalization-state.sql", archive.namelist())
            self.assertIn("migrations/051-food-absence-excuses.sql", archive.namelist())
            self.assertEqual(manifest["release_status"], "RELEASE")
            self.assertFalse(any("hardware-inventory" in name.lower() for name in manifest["files"]))
            self.assertFalse(any("hardware-inventory" in name.lower() for name in archive.namelist()))
            self.assertTrue(REQUIRED_RELEASE_FILES.issubset(set(manifest["files"])))
            self.assertEqual(archive.read("files/VERSION").decode().strip(), "1.63.12")
            for name, expected in manifest["sha256"].items():
                self.assertEqual(hashlib.sha256(archive.read(f"files/{name}")).hexdigest(), expected, name)

    def test_update_payload_matches_release_source_and_keeps_leftover_fix(self):
        with zipfile.ZipFile(PACKAGE) as archive:
            manifest = json.loads(archive.read("manifest.json"))
            for name in manifest["files"]:
                if name in WORKTREE_DIVERGENCE:
                    continue
                relative = Path(name)
                source = ROOT / relative
                if not source.is_file() and relative.parts and relative.parts[0] == "downloads":
                    source = ROOT / "downloads" / relative.name
                self.assertTrue(source.is_file(), f"source file missing: {name}")
                if name != "VERSION":
                    self.assertEqual(archive.read(f"files/{name}"), source.read_bytes(), name)

    def test_042_is_listed_for_execution_and_uses_portable_idempotency_guards(self):
        migration_path = ROOT / "migrations/042-food-invoice-finalization-state.sql"
        with zipfile.ZipFile(PACKAGE) as archive:
            self.assertEqual(archive.read("migrations/042-food-invoice-finalization-state.sql"), migration_path.read_bytes())
        migration = migration_path.read_text(encoding="utf-8")
        self.assertIn("information_schema.columns", migration)
        self.assertIn("information_schema.statistics", migration)
        self.assertIn("PREPARE ticket_042_stmt", migration)
        self.assertIn("DEALLOCATE PREPARE ticket_042_stmt", migration)
        self.assertNotIn("ADD INDEX IF NOT EXISTS", migration.upper())

    def test_sha256_sidecar_matches_zip(self):
        sidecar = PACKAGE.with_suffix(PACKAGE.suffix + ".sha256")
        self.assertTrue(sidecar.is_file(), f"SHA-256 sidecar missing: {sidecar.name}")
        expected = sidecar.read_text(encoding="ascii").split()[0]
        self.assertEqual(hashlib.sha256(PACKAGE.read_bytes()).hexdigest(), expected)


if __name__ == "__main__":
    unittest.main(verbosity=2)
