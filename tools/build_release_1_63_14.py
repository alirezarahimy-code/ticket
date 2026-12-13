#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""سازندهٔ بستهٔ آپدیت ۱٫۶۳٫۱۴ — رفع باگ تب «رایانه‌ها و شناسنامه».

پایه: بستهٔ تجمیعی ۱٫۶۳٫۱۳ (که خودش روی payload تأییدشدهٔ ۱٫۶۳٫۱۲ r7 ساخته شد).
این نسخه **هیچ مهاجرت دیتابیسی ندارد** و فقط لایهٔ نمایش/مسیر ماژول موجودی
سخت‌افزار را عوض می‌کند. همهٔ ۱۸۹ فایل بستهٔ ۱٫۶۳٫۱۳ در بسته می‌مانند؛ فقط
فایل‌های DRIFT با محتوای تازهٔ مخزن جایگزین می‌شوند و هر تغییرِ خارج از این
فهرست، ساخت را متوقف می‌کند تا برگشتِ ناخواسته (همان باگ r7 روی ۱.۶۳.۱۰) تکرار نشود.

خروجی:
  downloads/ticket-update-1.63.14-hardware-inventory-tabs-20261205.zip
  downloads/ticket-update-1.63.14-hardware-inventory-tabs-20261205.zip.sha256
"""

from __future__ import annotations

import hashlib
import json
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
VERSION = "1.63.14"
REQUIRES = "1.63.13"
DATE = (2026, 12, 5, 16, 0, 0)
SLUG = "hardware-inventory-tabs"
PACKAGE_DATE = "20261205"
BASE_PACKAGE = ROOT / "downloads/ticket-update-1.63.13-hardware-inventory-cumulative-20261205.zip"
REPORT = "downloads/CHANGE-REPORT-FA-1.63.14-hardware-inventory-tabs.md"

# فایل‌هایی که در این نسخه واقعاً عوض شده‌اند (تغییر عمدی و بررسی‌شده).
DRIFT = (
    "VERSION",
    "README.md",
    "hardware-inventory.php",
    "index.php",
    "lib/release-notes.php",
    "modules/hardware-inventory/Dashboard.php",
    "modules/hardware-inventory/Page.php",
    "modules/hardware-inventory/Views.php",
    REPORT,
    "tests/test_hwi_tab_routing_static.py",
    "tests/test_hardware_inventory_dashboard_handover_static.py",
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
        raise SystemExit(f"1.63.13 base package missing: {BASE_PACKAGE.name}")

    with zipfile.ZipFile(BASE_PACKAGE) as base:
        base_manifest = json.loads(base.read("manifest.json"))
        if base_manifest["version"] != "1.63.13":
            raise SystemExit("Base package is not 1.63.13")
        base_files = {name: base.read(f"files/{name}") for name in base_manifest["files"]}
        base_migrations = {name: base.read(f"migrations/{name}") for name in base_manifest["migrations"]}

    # هیچ فایلی از بستهٔ پایه حذف نمی‌شود؛ فقط DRIFT محتوای تازه می‌گیرد.
    dropped = sorted(set(DRIFT) - set(base_files))
    if dropped != [REPORT, "tests/test_hwi_tab_routing_static.py"]:
        raise SystemExit(f"unexpected new files in DRIFT: {dropped}")

    files: dict[str, bytes] = {}
    for name, content in base_files.items():
        files[name] = content
    for name in DRIFT:
        path = ROOT / name
        if not path.is_file():
            raise SystemExit(f"changed file missing from the repository: {name}")
        files[name] = path.read_bytes()

    # محافظ: هر فایل دیگری که با پایه فرق کند، تغییر بررسی‌نشده است.
    for name, content in base_files.items():
        current = (ROOT / name)
        if name in DRIFT:
            continue
        if current.is_file() and current.read_bytes() != content:
            raise SystemExit(f"1.63.13 file drifted without review: {name}")

    files["VERSION"] = f"{VERSION}\n".encode("ascii")

    # دروازهٔ باگ‌محور: نشانی تب‌ها و مسیر computers باید درست باشند.
    views = files["modules/hardware-inventory/Views.php"].decode("utf-8")
    if "$href = 'hardware-inventory.php?view=' . $key" not in views:
        raise SystemExit("tab links are not explicit ?view=…")
    page = files["modules/hardware-inventory/Page.php"].decode("utf-8")
    if "if ($hwiView === 'computers') {" not in page:
        raise SystemExit("the computers route is missing from Page.php")

    manifest = {
        "name": f"ticket-update-{VERSION}-{SLUG}",
        "version": VERSION,
        "requires_version": REQUIRES,
        "date": "2026-12-05",
        "title": "به‌روزرسانی ۱٫۶۳٫۱۴: رفع باگ تب «رایانه‌ها و شناسنامه» و میان‌بر جستجوی سراسری در موجودی سخت‌افزار",
        "migrations": list(base_manifest["migrations"]),  # بدون مهاجرت تازه
        "release_status": "RELEASE",
        "files": sorted(files),
        "sha256": {name: digest(files[name]) for name in sorted(files)},
        "description": (
            "Fixes the tab that never opened: in 1.63.13 the «رایانه‌ها و شناسنامه» tab linked to "
            "hardware-inventory.php with no query string, and because the page lands on the dashboard "
            "by default, every click re-rendered the dashboard. Every tab now carries an explicit "
            "?view=<key> link, view=computers is an accepted route that renders the list, the dashboard "
            "gained a direct button to the list, all post-action redirects and the legacy "
            "index.php?page=assets|inventory redirects land on the list, and module responses are sent "
            "with Cache-Control: no-store so a browser back-navigation cannot replay a stale dashboard. "
            "No database migrations; all 189 files of the 1.63.13 payload are preserved."
        ),
    }

    entries = {"manifest.json": (json.dumps(manifest, ensure_ascii=False, indent=2) + "\n").encode("utf-8")}
    entries.update({f"files/{name}": value for name, value in files.items()})
    entries.update({f"migrations/{name}": value for name, value in base_migrations.items()})

    output = ROOT / "downloads" / f"ticket-update-{VERSION}-{SLUG}-{PACKAGE_DATE}.zip"
    sha = write_zip(output, entries)
    print(f"UPDATE {output.name} files={len(files)} migrations={len(base_migrations)} "
          f"bytes={output.stat().st_size} sha256={sha}")


if __name__ == "__main__":
    main()
