#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""انتشار immutable بسته‌های Windows Agent و updater تجمیعی r6 روی GitHub Release.

هر دو ZIP و sidecarهای معتبرشان باید روی همین رایانه باشند. این ابزار از فایل ناشناس
دانلود نمی‌کند، Release/Tag موجود را overwrite نمی‌کند و دارایی‌ها را با یک gh release
create به همان Release نسخه‌دار می‌فرستد.
"""
from __future__ import annotations

import argparse
import hashlib
import json
import re
import shutil
import subprocess
import sys
import tempfile
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
REPO = "alirezarahimy-code/ticket"
TAG = "agent-1.63.13-win-x64-r6"
TITLE = "Hardware Inventory 1.63.13 r6 — Agent + updater"
NOTES_FILE = ROOT / "downloads" / "AGENT-RELEASE-NOTES-FA.md"
AGENT_NAME = "HardwareInventory.Agent-1.63.13-win-x64.zip"
UPDATE_NAME = "ticket-update-1.63.13-hardware-inventory-cumulative-20261204-r6.zip"
UPDATE_PATH = ROOT / "downloads" / UPDATE_NAME
AGENT_EXE = "modules/hardware-inventory/agent/publish/win-x64/HardwareInventory.Agent.exe"
MIN_BYTES = 20 * 1024 * 1024


def sha256_bytes(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()


def sha256_file(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()


def check_sidecar(path: Path) -> str:
    sidecar = path.with_suffix(path.suffix + ".sha256")
    if not sidecar.is_file():
        raise SystemExit(f"فایل SHA-256 کنار ZIP نیست: {sidecar.name}")
    parts = sidecar.read_text(encoding="ascii").split()
    actual = sha256_file(path)
    if len(parts) < 2 or parts[0].lower() != actual or parts[1] != path.name:
        raise SystemExit(f"sidecar با ZIP نمی‌خواند: {path.name}")
    return actual


def hash_zip_entry(archive: zipfile.ZipFile, entry_name: str) -> str:
    digest = hashlib.sha256()
    with archive.open(entry_name) as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()


def validate_agent_zip(path: Path) -> tuple[list[str], int, str]:
    if not zipfile.is_zipfile(path):
        raise SystemExit("ZIP Agent معتبر نیست.")
    with zipfile.ZipFile(path) as archive:
        bad = archive.testzip()
        if bad is not None:
            raise SystemExit(f"عضو خراب در ZIP Agent: {bad}")
        names = archive.namelist()
        exes = [n for n in names if Path(n).name.lower() == "hardwareinventory.agent.exe"]
        if len(exes) != 1:
            raise SystemExit("ZIP باید دقیقاً یک HardwareInventory.Agent.exe داشته باشد.")
        exe_bytes = archive.getinfo(exes[0]).file_size
        exe_digest = hash_zip_entry(archive, exes[0])
    if path.stat().st_size < MIN_BYTES or exe_bytes < MIN_BYTES:
        raise SystemExit("ZIP یا EXE Agent از ۲۰ MiB کوچک‌تر است؛ انتشار متوقف شد.")
    return names, exe_bytes, exe_digest


def validate_update_zip(path: Path) -> tuple[dict[str, object], str]:
    if not zipfile.is_zipfile(path):
        raise SystemExit("ZIP updater معتبر نیست.")
    with zipfile.ZipFile(path) as archive:
        bad = archive.testzip()
        if bad is not None:
            raise SystemExit(f"عضو خراب در ZIP updater: {bad}")
        try:
            manifest = json.loads(archive.read("manifest.json"))
        except (KeyError, json.JSONDecodeError) as exc:
            raise SystemExit(f"manifest.json updater معتبر نیست: {exc}") from exc
        if (manifest.get("version") != "1.63.13" or manifest.get("revision") != "r6"
                or manifest.get("release_status") != "RELEASE"):
            raise SystemExit("updater باید نسخهٔ 1.63.13 r6 با release_status=RELEASE باشد.")
        files = manifest.get("files", [])
        if AGENT_EXE not in files:
            raise SystemExit("updater نهایی فایل اجرایی Agent را در manifest ندارد.")
        entry_name = f"files/{AGENT_EXE}"
        try:
            entry = archive.getinfo(entry_name)
        except KeyError as exc:
            raise SystemExit("فایل اجرایی Agent داخل updater نیست.") from exc
        if entry.file_size < MIN_BYTES:
            raise SystemExit("فایل اجرایی Agent داخل updater از ۲۰ MiB کوچک‌تر است.")
        expected = str(manifest.get("sha256", {}).get(AGENT_EXE, "")).lower()
        actual = hash_zip_entry(archive, entry_name)
        if not re.fullmatch(r"[a-f0-9]{64}", expected) or expected != actual:
            raise SystemExit("SHA-256 اجرایی داخل updater با manifest نمی‌خواند.")
    if path.stat().st_size < 500_000:
        raise SystemExit("ZIP updater غیرمنتظره کوچک است؛ انتشار متوقف شد.")
    return manifest, actual


def check_gh() -> None:
    if shutil.which("gh") is None:
        raise SystemExit("GitHub CLI gh نصب نیست.")
    result = subprocess.run(["gh", "auth", "status"], capture_output=True, text=True)
    if result.returncode != 0:
        raise SystemExit("اتصال GitHub در دسترس نیست؛ اتصال GitHub را در Arena بررسی کنید.")


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--file", required=True, type=Path, help="مسیر ZIP Agent ساخته‌شده روی همین رایانه")
    parser.add_argument("--dry-run", action="store_true", help="اعتبارسنجی هر دو ZIP، بدون انتشار")
    args = parser.parse_args()

    agent_path: Path = args.file
    if not agent_path.is_file():
        raise SystemExit(f"فایل ZIP Agent نیست: {agent_path}")
    if agent_path.name != AGENT_NAME:
        raise SystemExit(f"نام ZIP Agent باید دقیقاً {AGENT_NAME} باشد.")
    if not UPDATE_PATH.is_file():
        raise SystemExit(f"ZIP نهایی updater ساخته نشده است: {UPDATE_PATH}")

    agent_names, exe_bytes, agent_exe_digest = validate_agent_zip(agent_path)
    agent_digest = sha256_file(agent_path)
    update_manifest, updater_exe_digest = validate_update_zip(UPDATE_PATH)
    if updater_exe_digest != agent_exe_digest:
        raise SystemExit("EXE مستقل Agent با فایل اجرایی توکار updater یکسان نیست؛ انتشار متوقف شد.")
    update_digest = check_sidecar(UPDATE_PATH)
    update_size = UPDATE_PATH.stat().st_size

    print(f"Agent ZIP  : {agent_path.name} — {agent_path.stat().st_size:,} bytes — sha256 {agent_digest}")
    print(f"Agent EXE  : {exe_bytes:,} bytes; sha256 {agent_exe_digest}; {len(agent_names)} entries")
    print(f"Updater ZIP: {UPDATE_NAME} — {update_size:,} bytes — sha256 {update_digest}")
    print(f"Manifest   : version={update_manifest['version']} revision={update_manifest['revision']} status={update_manifest['release_status']}")
    if args.dry_run:
        print("dry-run: هر دو ZIP بررسی شدند؛ هیچ Release ساخته نشد.")
        return 0

    if not NOTES_FILE.is_file():
        raise SystemExit(f"یادداشت انتشار نیست: {NOTES_FILE.relative_to(ROOT)}")
    notes = NOTES_FILE.read_text(encoding="utf-8")
    notes = notes.replace("__SHA256__", agent_digest).replace("__BYTES__", f"{agent_path.stat().st_size:,}")
    notes = notes.replace("__EXEBYTES__", f"{exe_bytes:,}")
    notes = notes.replace("__UPDATESHA256__", update_digest).replace("__UPDATEBYTES__", f"{update_size:,}")
    if re.search(r"__[A-Z0-9]+__", notes):
        raise SystemExit("یادداشت انتشار هنوز جای‌نگهدار دارد.")

    check_gh()
    existing = subprocess.run(
        ["gh", "release", "view", TAG, "--repo", REPO, "--json", "assets,tagName"],
        capture_output=True, text=True, cwd=ROOT,
    )
    if existing.returncode == 0:
        assets = [a["name"] for a in json.loads(existing.stdout).get("assets", [])]
        raise SystemExit(f"Release immutable «{TAG}» از قبل با {assets} وجود دارد؛ هیچ‌چیز جایگزین نشد.")
    error_output = (existing.stderr or "") + "\n" + (existing.stdout or "")
    if "release not found" not in error_output.lower() and "http 404" not in error_output.lower():
        raise SystemExit("وجود Release قابل‌بررسی نیست؛ انتشار متوقف شد. " + error_output.strip())

    tag_ref = subprocess.run(
        ["gh", "api", f"repos/{REPO}/git/ref/tags/{TAG}"], capture_output=True, text=True, cwd=ROOT,
    )
    if tag_ref.returncode == 0:
        raise SystemExit(f"Git tag immutable «{TAG}» از قبل وجود دارد؛ هیچ‌چیز منتشر نشد.")
    tag_output = (tag_ref.stderr or "") + "\n" + (tag_ref.stdout or "")
    if "not found" not in tag_output.lower() and "http 404" not in tag_output.lower():
        raise SystemExit("نبود Git tag قابل‌بررسی نیست؛ انتشار متوقف شد. " + tag_output.strip())

    commit = subprocess.run(["git", "rev-parse", "HEAD"], capture_output=True, text=True, cwd=ROOT, check=True).stdout.strip()
    with tempfile.TemporaryDirectory(prefix="hwi-r6-release-") as tmp:
        tmp_path = Path(tmp)
        agent_sidecar = tmp_path / (AGENT_NAME + ".sha256")
        agent_sidecar.write_text(f"{agent_digest}  {AGENT_NAME}\n", encoding="ascii")
        temp_notes = tmp_path / "release-notes.md"
        temp_notes.write_text(notes, encoding="utf-8")
        subprocess.run(
            ["gh", "release", "create", TAG, str(agent_path), str(agent_sidecar),
             str(UPDATE_PATH), str(UPDATE_PATH.with_suffix(UPDATE_PATH.suffix + ".sha256")),
             "--repo", REPO, "--target", commit, "--title", TITLE, "--notes-file", str(temp_notes)],
            check=True, cwd=ROOT,
        )

    info = subprocess.run(
        ["gh", "release", "view", TAG, "--repo", REPO, "--json", "assets,url"],
        capture_output=True, text=True, cwd=ROOT, check=True,
    ).stdout
    data = json.loads(info)
    print("release:", data.get("url"))
    print("لینک‌های Release immutable:")
    for asset in data.get("assets", []):
        print(f"  https://github.com/{REPO}/releases/download/{TAG}/{asset['name']}  ({asset['size']:,} bytes)")
    return 0


if __name__ == "__main__":
    sys.exit(main())
