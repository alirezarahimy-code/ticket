#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""ابزار مشترک تست‌های صفحهٔ دانلود (`downloads/index.html`).

قاعدهٔ پروژه: صفحهٔ دانلود فقط **جدیدترین بستهٔ منتشرشده** را نشان می‌دهد.
پیش از این، هر تست نسخهٔ خودش را به‌صورت رشتهٔ ثابت در همین صفحه بررسی می‌کرد؛
نتیجه این بود که با هر انتشار، ده‌ها تست کهنه می‌شد و صفحهٔ دانلود هم در عمل
روی نسخهٔ ۱.۶۲.۳۶ گیر کرد، در حالی که سامانه روی ۱.۶۲.۵۹ بود.

اکنون همهٔ این تست‌ها یک بررسی مشترک و **نسخه‌آگنوستیک** دارند:
فهرست بسته‌های منتشرشده را از لینک‌های واقعی صفحه می‌خوانند و آرشیوهای تاریخی یا
نامزدهای موجود در `downloads/` را انتشار فرض نمی‌کنند. صفحه باید دقیقاً یک ZIP
معتبر، لینک SHA-256 و گزارش تغییرات داشته باشد.
"""

from __future__ import annotations

import html
import json
import re
from pathlib import Path
from urllib.parse import unquote, urlsplit
import zipfile

ROOT = Path(__file__).resolve().parent.parent
DOWNLOADS = ROOT / "downloads"
PAGE = DOWNLOADS / "index.html"


def version_tuple(value: str) -> tuple[int, ...]:
    parts = re.findall(r"\d+", value or "")
    return tuple(int(p) for p in parts) or (0,)


def update_packages() -> list[dict]:
    """همهٔ ZIPهای دارای manifest معتبر در `downloads/`."""
    packages: list[dict] = []
    for path in sorted(DOWNLOADS.glob("*.zip")):
        try:
            with zipfile.ZipFile(path) as archive:
                manifest = json.loads(archive.read("manifest.json"))
                infos = archive.infolist()
                newest_member = max(
                    (info.date_time for info in infos),
                    default=(0, 0, 0, 0, 0, 0),
                )
                members = {
                    info.filename: info
                    for info in infos
                    if info.filename.startswith("files/") and not info.is_dir()
                }
        except (zipfile.BadZipFile, KeyError, ValueError):
            continue
        version = str(manifest.get("version") or "")
        if not version:
            continue
        packages.append(
            {
                "name": path.name,
                "manifest": manifest,
                "version": version,
                "path": path,
                "newest_member": newest_member,
                "members": members,
            }
        )
    return packages


def _page_asset_hrefs() -> dict[str, str]:
    page = PAGE.read_text(encoding="utf-8")
    hrefs = re.findall(r"<a\b[^>]*\bhref\s*=\s*(['\"])(.*?)\1", page, re.I | re.S)
    assets: dict[str, str] = {}
    for _, raw_href in hrefs:
        href = html.unescape(raw_href.strip())
        name = Path(unquote(urlsplit(href).path)).name
        if name:
            assets.setdefault(name, href)
    return assets


def _release_asset_tag(href: str, expected_name: str) -> str | None:
    parsed = urlsplit(href)
    parts = unquote(parsed.path).split("/")
    if (parsed.scheme != "https" or parsed.netloc.lower() != "github.com"
            or parts[:5] != ["", "alirezarahimy-code", "ticket", "releases", "download"]
            or len(parts) != 7 or parts[-1] != expected_name):
        return None
    return parts[-2]


def published_package_names() -> list[str]:
    """ZIPهای updater که صفحهٔ دانلود به آن‌ها لینک داده است.

    `downloads/` همچنین آرشیوهای تاریخی و بسته‌های نامزدِ انتشار دارد. حضور یک ZIP
    در پوشه به‌تنهایی به معنای انتشار آن نیست؛ لینک صفحهٔ دانلود مرجع عمومی است.
    ZIP مستقل Agent در Release نیز جدا از updater است و در این فهرست شمرده نمی‌شود.
    """
    names: list[str] = []
    for name in _page_asset_hrefs():
        if not name.lower().endswith(".zip") or name in names:
            continue
        # بستهٔ کامل نصب تازه کانال دیگری است؛ ZIP مستقل Agent هم updater نیست.
        if name.startswith(("ticket-full-", "HardwareInventory.Agent-")):
            continue
        names.append(name)
    return names


def published_packages() -> list[dict]:
    """بسته‌های محلی یا assetهای immutable رهاسازی که صفحهٔ دانلود معرفی کرده است."""
    available = {package["name"]: package for package in update_packages()}
    names = published_package_names()
    assets = _page_asset_hrefs()
    packages: list[dict] = []
    for name in names:
        href = assets[name]
        sidecar_href = assets.get(name + ".sha256", "")
        tag = _release_asset_tag(href, name)
        sidecar_tag = _release_asset_tag(sidecar_href, name + ".sha256")
        if tag is not None or sidecar_tag is not None:
            assert tag is not None and tag == sidecar_tag, f"ZIP و sidecar باید از یک Release باشند: {name}"
        if name in available:
            packages.append(available[name])
            continue
        assert tag is not None, f"صفحهٔ دانلود به ZIP محلی ناموجود یا بدون manifest لینک داده است: {name}"
        match = re.match(r"^ticket-update-(\d+\.\d+\.\d+)-", name)
        assert match, f"نسخه از نام updater قابل استخراج نیست: {name}"
        assert sidecar_tag == tag, f"لینک sidecar Release برای {name} پیدا نشد"
        version = match.group(1)
        packages.append({
            "name": name,
            "version": version,
            "path": None,
            "manifest": {"version": version, "release_tag": tag},
            "newest_member": (0, 0, 0, 0, 0, 0),
            "members": {},
            "remote_url": href,
            "release_tag": tag,
        })
    return packages


def latest_package() -> dict:
    """بستهٔ یگانهٔ منتشرشده در صفحهٔ دانلود؛ آرشیوها/نامزدها مبنای انتشار نیستند."""
    packages = published_packages()
    assert packages, "صفحهٔ دانلود هیچ بستهٔ ZIP معتبری را منتشر نکرده است"
    return max(packages, key=lambda p: (version_tuple(p["version"]), p["newest_member"], p["name"]))


def latest_package_name() -> str:
    return latest_package()["name"]


def check_download_page_lists_only_latest_package() -> None:
    """صفحه دقیقاً یک updater و checksum معتبر/هم‌Release و گزارش تغییرات دارد."""
    page = PAGE.read_text(encoding="utf-8")
    names = published_package_names()
    assert len(names) == 1, f"صفحهٔ دانلود باید فقط یک updater جاری داشته باشد؛ لینک‌ها: {names}"
    latest = latest_package()
    name = latest["name"]
    assets = _page_asset_hrefs()
    sidecar_name = name + ".sha256"
    assert sidecar_name in assets, "لینک SHA-256 بستهٔ جاری در صفحه نیست"
    zip_tag = _release_asset_tag(assets[name], name)
    sidecar_tag = _release_asset_tag(assets[sidecar_name], sidecar_name)
    if zip_tag is not None or sidecar_tag is not None:
        assert zip_tag is not None and zip_tag == sidecar_tag, "ZIP و checksum باید از یک Release باشند"
    else:
        checksum = DOWNLOADS / sidecar_name
        assert checksum.is_file(), f"فایل SHA-256 بستهٔ جاری وجود ندارد: {checksum.name}"
    assert "CHANGE-REPORT" in page, "لینک گزارش تغییرات در صفحه نیست"


def read(relative: str) -> str:
    """خواندن فایل مخزن با UTF-8 (سازگار با بقیهٔ تست‌های ایستا)."""
    return (ROOT / relative).read_text(encoding="utf-8")
