#!/usr/bin/env python3
"""Build the non-HWI cumulative 1.63.12 update (r2) from the verified 1.63.11 package."""
from __future__ import annotations

import hashlib
import json
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
VERSION = "1.63.12"
REQUIRES = "1.63.7"
DATE = (2026, 12, 4, 12, 0, 0)
SLUG = "r2-cumulative-non-hwi"
PACKAGE_DATE = "20261204"
MIGRATIONS = ("042-food-invoice-finalization-state.sql",)
BASE_PACKAGE = ROOT / "downloads/ticket-update-1.63.11-r1-leftover-people-completeness-20261119.zip"
REPORT_R1 = "downloads/CHANGE-REPORT-FA-1.63.12-r1-cumulative-non-hwi.md"
REPORT_R2 = "downloads/CHANGE-REPORT-FA-1.63.12-r2-cumulative-non-hwi.md"
TEST_RELEASE = "tests/test_release_1_63_12_cumulative_non_hwi.py"
TEST_RC_CLIENT_ASSET = "tests/test_request_center_it_client_asset_static.py"
TEST_ROUTE_SEC = "tests/test_route_security_static.py"
ADDITIONS = (
    "README.md",
    "VERSION",
    "asset-names.php",
    "chatbot.php",
    "help-guide.php",
    "lib/release-notes.php",
    "modules/request-center/Actions/ticket-actions.php",
    "modules/request-center/Pages/create.php",
    "modules/request-center/lib/client-assets.php",
    "request-center.php",
    REPORT_R1,
    REPORT_R2,
    TEST_RELEASE,
    TEST_RC_CLIENT_ASSET,
    TEST_ROUTE_SEC,
    "tools/build_release_1_63_12.py",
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
        "title": "انتشار تجمیعی رسمی ۱٫۶۳٫۱۲ (ویرایش دوم: فهرست رسمی و تشخیص خودکار سیستم مرتبط در ثبت درخواست IT)",
        "migrations": list(MIGRATIONS),
        "release_status": "RELEASE",
        "files": sorted(files),
        "sha256": {name: digest(files[name]) for name in sorted(files)},
        "description": "Cumulative non-HWI 1.63.12 (r2) release. Retains the full verified 1.63.11 cumulative payload and idempotent migration 042, and resolves the empty IT related-system ('سیستم مرتبط') blocker in Request Center by exposing the official searchable computer directory (cached zero-DDL Active Directory sync + real named assets) to all users alongside automatic client Computer Name detection via NetBIOS UDP 137 / nbtstat / Reverse DNS.",
    }
    entries = {"manifest.json": (json.dumps(manifest, ensure_ascii=False, indent=2) + "\n").encode("utf-8")}
    entries.update({f"files/{name}": value for name, value in files.items()})
    entries.update({f"migrations/{name}": value for name, value in migrations.items()})
    output = ROOT / "downloads" / f"ticket-update-{VERSION}-{SLUG}-{PACKAGE_DATE}.zip"
    sha = write_zip(output, entries)
    print(f"UPDATE {output.name} files={len(files)} bytes={output.stat().st_size} sha256={sha}")


if __name__ == "__main__":
    main()
