#!/usr/bin/env python3
"""Build the deterministic 1.63.12 -> 1.64.0 Fleet Management update ZIP + .sha256 sidecar.

Usage:
    python3 tools/build_release_1_64_0.py [--out-dir downloads]
"""
from __future__ import annotations

import argparse
import hashlib
import json
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
VERSION = "1.64.0"
REQUIRES = "1.63.12"
DATE = (2026, 12, 6, 12, 0, 0)
DATE_STR = "2026-12-06"
NAME = "ticket-update-1.63.12-to-1.64.0-r1-fleet-management"
ZIP_FILENAME = f"{NAME}-20261206.zip"
MIGRATIONS = ("043-fleet-core.sql",)

RUNTIME_FILES = (
    "VERSION",
    "README.md",
    "config.sample.php",
    "install.php",
    "schema.sql",
    "install-empty-db.sql",
    "permissions.php",
    "lib/render.php",
    "lib/release-notes.php",
    "fleet.php",
    "fleet-map.php",
    "fleet-map-api.php",
    "assets/topbar-chrome.css",
    "assets/fleet.css",
    "assets/fleet.js",
    "assets/fleet-map.css",
    "assets/fleet-map.js",
    "assets/vendor/maplibre-gl/.htaccess",
    "assets/vendor/maplibre-gl/README.md",
    "assets/fonts/README.md",
    "modules/fleet/.htaccess",
    "modules/fleet/README.md",
    "modules/fleet/FleetHelpers.php",
    "modules/fleet/FleetGeoClient.php",
    "modules/fleet/FleetOfflineInstaller.php",
    "modules/fleet/FleetService.php",
    "geo-service/.htaccess",
    "geo-service/README.md",
    "geo-service/public/.htaccess",
    "geo-service/public/index.php",
    "geo-service/sql/001-fleet-geo.sql",
    "geo-service/sql/002-import-osm-places.sql",
    "geo-service/sql/003-derive-coverage-from-osm.sql",
    "geo-service/sql/004-build-pgrouting-network.sql",
    "geo-service/sql/005-map-tile-indexes.sql",
    "geo-service/import/build-valhalla-graph.sh",
    "geo-service/import/extract-tehran-alborz-boundary.py",
    "geo-service/import/import-organization-places.php",
    "geo-service/import/import-osm-tehran-alborz.sh",
    "geo-service/import/organization-places.template.csv",
    "geo-service/import/tehran-alborz.lua",
    "geo-service/import/warm-tile-cache.php",
    "scripts/.htaccess",
    "scripts/vendor-maplibre.sh",
    "scripts/vendor-maplibre.ps1",
    "scripts/vendor-map-fonts.sh",
    "scripts/vendor-map-fonts.ps1",
    "migrations/043-fleet-core.sql",
    "docs/architecture/rebuild-final.sql",
    "docs/architecture/FLEET-DECISIONS-AND-PLAN.md",
    "docs/FLEET-UAT-CHECKLIST-FA.md",
    "downloads/CHANGE-REPORT-FA-1.64.0-r1-fleet-management.md",
    "downloads/GUIDE-FA-1.64.0-fleet-setup.html",
)


def sha256_bytes(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()


def build_package(out_dir: Path) -> Path:
    root_version = (ROOT / "VERSION").read_text(encoding="ascii").strip()
    if root_version != VERSION:
        raise SystemExit(f"Root VERSION must be {VERSION}, found {root_version!r}")

    entries: dict[str, bytes] = {}
    file_hashes: dict[str, str] = {}

    for rel in sorted(set(RUNTIME_FILES)):
        src = ROOT / rel
        if not src.is_file():
            raise SystemExit(f"Required release file missing: {rel}")
        raw = src.read_bytes()
        entries[f"files/{rel}"] = raw
        file_hashes[rel] = sha256_bytes(raw)

    for mig in MIGRATIONS:
        msrc = ROOT / "migrations" / mig
        if not msrc.is_file():
            raise SystemExit(f"Required migration missing: migrations/{mig}")
        entries[f"migrations/{mig}"] = msrc.read_bytes()

    manifest = {
        "name": NAME,
        "version": VERSION,
        "requires_version": REQUIRES,
        "date": DATE_STR,
        "title": "انتشار ۱٫۶۴٫۰ — افزودن ماژول مستقل مدیریت ناوگان و نقشهٔ آفلاین تهران و البرز",
        "migrations": list(MIGRATIONS),
        "release_status": "RELEASE",
        "files": sorted(file_hashes.keys()),
        "sha256": {k: file_hashes[k] for k in sorted(file_hashes.keys())},
        "description": (
            "Adds the standalone Fleet Management module (32 isolated fleet_* InnoDB tables via "
            "idempotent migration 043-fleet-core.sql), dual-graceful capacity-based dispatch fallback, "
            "offline Tehran/Alborz map proxy & UI, Jalali date display, executive services with home-route "
            "privacy masking, audit logs, and formula-safe CSV exports."
        ),
    }
    entries["manifest.json"] = (json.dumps(manifest, ensure_ascii=False, indent=2) + "\n").encode("utf-8")

    out_dir.mkdir(parents=True, exist_ok=True)
    zip_path = out_dir / ZIP_FILENAME
    with zipfile.ZipFile(zip_path, "w", zipfile.ZIP_DEFLATED, compresslevel=9) as archive:
        for name, content in sorted(entries.items()):
            info = zipfile.ZipInfo(name, DATE)
            info.compress_type = zipfile.ZIP_DEFLATED
            info.external_attr = 0o644 << 16
            archive.writestr(info, content)

    digest = sha256_bytes(zip_path.read_bytes())
    sidecar = zip_path.with_suffix(zip_path.suffix + ".sha256")
    sidecar.write_text(f"{digest}  {zip_path.name}\n", encoding="ascii")
    return zip_path


def main() -> None:
    parser = argparse.ArgumentParser(description="Build 1.64.0 Fleet Management update package.")
    parser.add_argument("--out-dir", default=str(ROOT / "downloads"), help="Output directory for ZIP and .sha256")
    args = parser.parse_args()
    out = build_package(Path(args.out_dir))
    print(f"Built {out} ({out.stat().st_size} bytes)")


if __name__ == "__main__":
    main()
