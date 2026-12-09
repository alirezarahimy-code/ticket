#!/usr/bin/env python3
"""Build the non-HWI cumulative 1.63.12 update (r7) from the verified 1.63.11 package."""
from __future__ import annotations

import hashlib
import json
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
VERSION = "1.63.12"
REQUIRES = "1.63.7"
DATE = (2026, 12, 4, 15, 0, 0)
SLUG = "r7-cumulative-non-hwi"
PACKAGE_DATE = "20261204"
MIGRATIONS = ("042-food-invoice-finalization-state.sql",)
BASE_PACKAGE = ROOT / "downloads/ticket-update-1.63.11-r1-leftover-people-completeness-20261119.zip"
REPORT_R1 = "downloads/CHANGE-REPORT-FA-1.63.12-r1-cumulative-non-hwi.md"
REPORT_R2 = "downloads/CHANGE-REPORT-FA-1.63.12-r2-cumulative-non-hwi.md"
REPORT_R3 = "downloads/CHANGE-REPORT-FA-1.63.12-r3-cumulative-non-hwi.md"
REPORT_R4 = "downloads/CHANGE-REPORT-FA-1.63.12-r4-cumulative-non-hwi.md"
REPORT_R5 = "downloads/CHANGE-REPORT-FA-1.63.12-r5-cumulative-non-hwi.md"
REPORT_R6 = "downloads/CHANGE-REPORT-FA-1.63.12-r6-cumulative-non-hwi.md"
REPORT_R7 = "downloads/CHANGE-REPORT-FA-1.63.12-r7-cumulative-non-hwi.md"
TEST_RELEASE = "tests/test_release_1_63_12_cumulative_non_hwi.py"
TEST_RC_CLIENT_ASSET = "tests/test_request_center_it_client_asset_static.py"
TEST_ROUTE_SEC = "tests/test_route_security_static.py"
TEST_PRINT_FONT = "tests/test_food_print_font_and_worker_task_static.py"
ADDITIONS = (
    "README.md",
    "VERSION",
    "asset-names.php",
    "chatbot.php",
    "help-guide.php",
    "lib/release-notes.php",
    "lib/render.php",
    "modules/request-center/Actions/service-actions.php",
    "modules/request-center/Actions/ticket-actions.php",
    "modules/request-center/Assets/request-center.js",
    "modules/request-center/Pages/create.php",
    "modules/request-center/Pages/detail.php",
    "modules/request-center/Pages/services.php",
    "modules/request-center/RequestCenterRepository.php",
    "modules/request-center/lib/client-assets.php",
    "modules/request-center/lib/functions.php",
    "modules/request-center/lib/http-errors.php",
    "modules/request-center/post-handler.php",
    "organization.php",
    "request-center.php",
    REPORT_R1,
    REPORT_R2,
    REPORT_R3,
    REPORT_R4,
    REPORT_R5,
    REPORT_R6,
    REPORT_R7,
    "lib/auth-scope.php",
    "tools/test_key_roles_composition_offline.php",
    "tools/test_supervisor_grant_runtime.php",
    "tests/test_supervisor_manager_scope_static.py",
    TEST_RELEASE,
    TEST_RC_CLIENT_ASSET,
    TEST_ROUTE_SEC,
    TEST_PRINT_FONT,
    "assets/fonts/Vazirmatn-Bold.ttf",
    "assets/fonts/Vazirmatn-Regular.ttf",
    "assets/fonts/README.md",
    "food-ticket-selftest.php",
    "food-ticket-netprint.php",
    "food-ticket-runtime.php",
    "food-ticket-templates.php",
    "food-ticket-web/assets/food-designer.js",
    "cron/food_ticket_worker.php",
    "run-food-worker-service.cmd",
    "tools/prewindow_check.php",
    "tools/build_release_1_63_12.py",
    "tools/diagnose_food_full.php",
    "tools/diagnose_food_worker.php",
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
    if (ROOT / "VERSION").read_text(encoding="ascii").strip() != VERSION:
        raise SystemExit(f"Root VERSION must be {VERSION}")
    if not BASE_PACKAGE.is_file():
        raise SystemExit(f"Cumulative 1.63.11 base package missing: {BASE_PACKAGE.name}")

    with zipfile.ZipFile(BASE_PACKAGE) as base:
        base_manifest = json.loads(base.read("manifest.json"))
    names = set(base_manifest["files"]) | set(ADDITIONS)
    files: dict[str, bytes] = {}
    for name in sorted(names):
        path = ROOT / name
        if not path.is_file():
            raise SystemExit(f"Required release file missing: {name}")
        files[name] = path.read_bytes()
    files["VERSION"] = f"{VERSION}\n".encode("ascii")
    migrations = {name: (ROOT / "migrations" / name).read_bytes() for name in MIGRATIONS}
    forbidden = [name for name in files if "hardware-inventory" in name.lower()]
    if forbidden:
        raise SystemExit("Standalone Hardware Inventory files must not ship in this release: " + ", ".join(forbidden))

    manifest = {
        "name": f"ticket-update-{VERSION}-{SLUG}",
        "version": VERSION,
        "requires_version": REQUIRES,
        "date": "2026-12-04",
        "title": "انتشار تجمیعی رسمی ۱٫۶۳٫۱۲ (ویرایش هفتم: دامنهٔ معاونت‌محور غایبین ناهار برای مدیران چارت، دسترسی کامل سوپروایزری برای مدیر، فونت چاپ فیش و رفع هشدار قفل Worker)",
        "migrations": list(MIGRATIONS),
        "release_status": "RELEASE",
        "files": sorted(files),
        "sha256": {name: digest(files[name]) for name in sorted(files)},
        "description": "Cumulative non-HWI 1.63.12 (r7) release. r7 scopes the absent-lunch report to the manager's own deputy/independent-management/independent-unit subtree (chart managers are no longer treated as global support managers) and makes the granted supervisor role actually see and manage every request even when the user is an organisation-chart manager (global ticket scope, decide/reopen/queue grants, supervisor notifications), on top of r6/r5/r4/r3/r2. GDI+ (Windows spooler) printing now loads storage/fonts and assets/fonts privately (PrivateFontCollection) so paper uses the bundled font instead of silent Tahoma, last raster sent to the printer is saved and shown in the self-test, on top of r5 (false stale-lock warning) and r4: Bundles Persian TTF fonts and makes receipt printing use the designed template renderer and the same font the server can actually load (no silent Tahoma substitution), logs every print-path fallback, fixes the false 'food-ticket-worker task not found' self-test warning by resolving the real FoodTicket-Worker task name, and retains all r3 fixes (client-assets.php db_column_present/ldap_cfg signatures, Service Catalog cross-domain category self-healing, official searchable IT system directory, client Computer Name auto-detection) plus the full 1.63.11 cumulative payload and idempotent migration 042.",
    }
    entries = {"manifest.json": (json.dumps(manifest, ensure_ascii=False, indent=2) + "\n").encode("utf-8")}
    entries.update({f"files/{name}": value for name, value in files.items()})
    entries.update({f"migrations/{name}": value for name, value in migrations.items()})
    output = ROOT / "downloads" / f"ticket-update-{VERSION}-{SLUG}-{PACKAGE_DATE}.zip"
    sha = write_zip(output, entries)
    print(f"UPDATE {output.name} files={len(files)} bytes={output.stat().st_size} sha256={sha}")


if __name__ == "__main__":
    main()
