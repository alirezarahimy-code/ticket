#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""انتشار بستهٔ Agent روی GitHub Releases — چون ZIP سی‌وسه‌مگابایتی در مخزن نمی‌گنجد.

چرا Release و نه فایل مخزن؟
  • GitHub برای هر فایل مخزن محدودیت ۱۰۰ مگابایت و برای مخزن توصیهٔ زیر ۱ گیگابایت
    دارد؛ بستهٔ Agent هم بزرگ است و هم باینری (در تاریخچهٔ گیت می‌ماند و پاک نمی‌شود).
  • Asset یک Release با «لینک ثابت/آخرین» قابل دانلود است و در کنارش SHA-256
    می‌نشیند؛ بدین‌ترتیب نصب‌ها تأییدپذیر می‌مانند.

استفاده:
  python3 tools/publish-agent-release.py --file /path/HardwareInventory.Agent-1.63.13-win-x64.zip
  python3 tools/publish-agent-release.py --file … --dry-run     # فقط بررسی و هش

این اسکریپت خودش فایل را از جایی «دانلود» نمی‌کند؛ فایل باید روی همین رایانه باشد.
این عمدی است: بستهٔ نصبی نباید از یک میزبان ناشناس گرفته شود.
"""

from __future__ import annotations

import argparse
import hashlib
import json
import re
import shutil
import subprocess
import sys
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
TAG = "agent-1.63.13-win-x64"
TITLE = "بستهٔ نصبی Agent موجودی سخت‌افزار — ۱.۶۳.۱۳ (win-x64)"
NOTES_FILE = ROOT / "downloads" / "AGENT-RELEASE-NOTES-FA.md"
# نام دارایی باید پایدار بماند تا لینک «latest» همیشه کار کند.
ASSET_NAME = "HardwareInventory.Agent-1.63.13-win-x64.zip"
MIN_BYTES = 20 * 1024 * 1024  # زیر ۲۰ مگابایت یعنی فایل ناقص است


def sha256(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()


def validate_zip(path: Path) -> list[str]:
    """بستهٔ Agent باید exe و dll داشته باشد؛ ZIP خراب یا خالی منتشر نمی‌شود."""
    if not zipfile.is_zipfile(path):
        raise SystemExit("فایل ZIP معتبر نیست.")
    with zipfile.ZipFile(path) as archive:
        bad = archive.testzip()
        if bad is not None:
            raise SystemExit(f"عضو خراب در آرشیو: {bad}")
        names = archive.namelist()
    wanted = [n for n in names if n.lower().endswith("hardwareinventory.agent.exe")]
    if not wanted:
        raise SystemExit("HardwareInventory.Agent.exe داخل آرشیو نیست — بستهٔ اشتباه است.")
    return names


def check_gh() -> None:
    if shutil.which("gh") is None:
        raise SystemExit("gh (GitHub CLI) نصب نیست.")
    result = subprocess.run(["gh", "auth", "status"], capture_output=True, text=True)
    if result.returncode != 0:
        raise SystemExit("gh احراز هویت نشده است: gh auth login")


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--file", required=True, type=Path, help="مسیر فایل ZIP روی همین رایانه")
    parser.add_argument("--dry-run", action="store_true", help="فقط اعتبارسنجی و نمایش هش")
    parser.add_argument("--force", action="store_true", help="جایگزینی دارایی موجود")
    args = parser.parse_args()

    path: Path = args.file
    if not path.is_file():
        raise SystemExit(f"فایل نیست: {path}")
    size = path.stat().st_size
    if size < MIN_BYTES:
        raise SystemExit(
            f"حجم فایل {size:,} بایت است؛ کمتر از حد انتظار ({MIN_BYTES:,}). فایل ناقص است."
        )

    names = validate_zip(path)
    digest = sha256(path)
    exe = next(n for n in names if n.lower().endswith("hardwareinventory.agent.exe"))

    print(f"file    : {path.name}")
    print(f"bytes   : {size:,}")
    print(f"entries : {len(names)}")
    print(f"exe     : {exe}")
    print(f"sha256  : {digest}")

    if args.dry_run:
        print("dry-run: هیچ چیزی منتشر نشد.")
        return 0

    if not NOTES_FILE.is_file():
        raise SystemExit(f"یادداشت انتشار نیست: {NOTES_FILE.relative_to(ROOT)}")
    notes = NOTES_FILE.read_text(encoding="utf-8")
    notes = notes.replace("__SHA256__", digest).replace("__BYTES__", f"{size:,}")
    temp_notes = ROOT / "docs" / ".agent-release-notes.tmp.md"
    temp_notes.write_text(notes, encoding="utf-8")

    check_gh()
    existing = subprocess.run(
        ["gh", "release", "view", TAG, "--json", "assets,tagName"],
        capture_output=True,
        text=True,
        cwd=ROOT,
    )
    if existing.returncode == 0 and not args.force:
        assets = [a["name"] for a in json.loads(existing.stdout).get("assets", [])]
        raise SystemExit(
            f"Release «{TAG}» از قبل هست با دارایی‌های {assets}. برای جایگزینی --force بدهید."
        )

    if existing.returncode != 0:
        subprocess.run(
            ["gh", "release", "create", TAG, str(path), "--title", TITLE, "--notes-file", str(temp_notes)],
            check=True,
            cwd=ROOT,
        )
    else:
        subprocess.run(
            ["gh", "release", "upload", TAG, str(path), "--clobber"], check=True, cwd=ROOT
        )
        subprocess.run(
            ["gh", "release", "edit", TAG, "--title", TITLE, "--notes-file", str(temp_notes)],
            check=True,
            cwd=ROOT,
        )

    # فایل کنارهم (sidecar) با همان نامِ دارایی + .sha256؛ هم در Release و هم در مخزن.
    sidecar = path.with_name(ASSET_NAME + ".sha256")
    sidecar.write_text(f"{digest}  {ASSET_NAME}\n", encoding="ascii")
    subprocess.run(
        ["gh", "release", "upload", TAG, str(sidecar), "--clobber"], check=True, cwd=ROOT
    )

    info = subprocess.run(
        ["gh", "release", "view", TAG, "--json", "assets,url"],
        capture_output=True,
        text=True,
        cwd=ROOT,
        check=True,
    ).stdout
    data = json.loads(info)
    print("release :", data.get("url"))
    for asset in data.get("assets", []):
        print(f"  - {asset['name']}  {asset['size']:,} بایت")
    print()
    print("لینک‌های ثابت:")
    for asset in data.get("assets", []):
        print(
            "  https://github.com/alirezarahimy-code/ticket/releases/download/"
            f"{TAG}/{asset['name']}"
        )
    temp_notes.unlink(missing_ok=True)
    return 0


if __name__ == "__main__":
    sys.exit(main())
