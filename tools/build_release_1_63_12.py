#!/usr/bin/env python3
"""Build the non-HWI cumulative 1.63.12 update from the verified 1.63.11 package."""
from __future__ import annotations

import hashlib
import json
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
VERSION = "1.63.12"
REQUIRES = "1.63.7"
DATE = (2026, 11, 19, 12, 0, 0)
SLUG = "r1-cumulative-non-hwi"
MIGRATIONS = ("042-food-invoice-finalization-state.sql",)
BASE_PACKAGE = ROOT / "downloads/ticket-update-1.63.11-r1-leftover-people-completeness-20261119.zip"
REPORT = "downloads/CHANGE-REPORT-FA-1.63.12-r1-cumulative-non-hwi.md"
TEST = "tests/test_release_1_63_12_cumulative_non_hwi.py"
ADDITIONS = (
    "README.md",
    "VERSION",
    "lib/release-notes.php",
    REPORT,
    TEST,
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
        "date": "2026-11-19",
        "title": "انتشار تجمیعی رسمی ۱٫۶۳٫۱۲ بدون ماژول مستقل شناسنامه‌های فنی",
        "migrations": list(MIGRATIONS),
        "release_status": "RELEASE",
        "files": sorted(files),
        "sha256": {name: digest(files[name]) for name in sorted(files)},
        "description": "Cumulative non-HWI release. Carries the verified 1.63.11 payload, including all active-account leftover-food distribution fixes and prior cumulative corrections, under the official 1.63.12 version marker. Re-applies migration 042 idempotently to ensure the food invoice finalization column and index; no Hardware Inventory module is included.",
    }
    entries = {"manifest.json": (json.dumps(manifest, ensure_ascii=False, indent=2) + "\n").encode("utf-8")}
    entries.update({f"files/{name}": value for name, value in files.items()})
    entries.update({f"migrations/{name}": value for name, value in migrations.items()})
    output = ROOT / "downloads" / f"ticket-update-{VERSION}-{SLUG}-20261119.zip"
    sha = write_zip(output, entries)
    print(f"UPDATE {output.name} files={len(files)} bytes={output.stat().st_size} sha256={sha}")


if __name__ == "__main__":
    main()
