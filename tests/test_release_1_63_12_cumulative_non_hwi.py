from __future__ import annotations

import hashlib
import json
import zipfile
from pathlib import Path
import unittest

ROOT = Path(__file__).resolve().parents[1]
PACKAGE = ROOT / "downloads/ticket-update-1.63.12-r7-cumulative-non-hwi-20261204.zip"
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
    "downloads/CHANGE-REPORT-FA-1.63.12-r7-cumulative-non-hwi.md",
    "lib/auth-scope.php",
    "tools/test_key_roles_composition_offline.php",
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


# فایل‌هایی که پس از انتشار بستهٔ r7 عمداً در مخزن جلوتر رفته‌اند (کار ۱.۶۳.۱۳:
# ماژول Hardware Inventory و هم‌ترازی نسخه). بستهٔ منتشرشدهٔ r7 دست‌نخورده می‌ماند؛
# فقط مقایسهٔ بایت‌به‌بایت برای همین فایل‌ها انجام نمی‌شود.
POST_RELEASE_16313_WORKTREE_CHANGES = {
    ".env.example",
    "README.md",
    # 1.63.13 adds the module tables to the fresh-install schema (043-050 baseline),
    # so the frozen 1.63.12 ZIP intentionally differs from the current worktree here.
    "install-empty-db.sql",
    "index.php",
    "lib/release-notes.php",
    "lib/render.php",
    "permissions.php",
    "schema.sql",
    "system-update.php",
    "tests/test_release_1_63_12_cumulative_non_hwi.py",
    "xlsx-writer.php",
}


class Release16312CumulativeNonHwiTests(unittest.TestCase):
    def test_package_manifest_version_base_and_scope(self):
        self.assertTrue(PACKAGE.is_file(), f"release ZIP missing: {PACKAGE.name}")
        with zipfile.ZipFile(PACKAGE) as archive:
            manifest = json.loads(archive.read("manifest.json"))
            self.assertEqual(manifest["version"], "1.63.12")
            self.assertEqual(manifest["requires_version"], "1.63.7")
            self.assertEqual(manifest["migrations"], ["042-food-invoice-finalization-state.sql"])
            self.assertIn("migrations/042-food-invoice-finalization-state.sql", archive.namelist())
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
                relative = Path(name)
                source = ROOT / relative
                if not source.is_file() and relative.parts and relative.parts[0] == "downloads":
                    source = ROOT / "downloads" / relative.name
                self.assertTrue(source.is_file(), f"source file missing: {name}")
                if name != "VERSION" and name not in POST_RELEASE_16313_WORKTREE_CHANGES:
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
