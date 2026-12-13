#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""سازندهٔ «سورس کامل نصبی ۱٫۶۳٫۱۲» — برای **نصب از صفر**.

پایهٔ ساخت
===========
`BASE_COMMIT` = آخرین کامیتی که `VERSION` در آن دقیقاً `1.63.12` است و هنوز
لایهٔ ۱٫۶۳٫۱۳ (ماژول Hardware Inventory) روی آن ننشسته است. این درخت **بایت‌به‌بایت**
با محتوای بستهٔ منتشرشدهٔ `ticket-update-1.63.12-r7-cumulative-non-hwi-20261204.zip`
بررسی شده است: ۹۱ فایل از ۹۱ فایل manifest برابرند (صفر انحراف). یعنی این بستهٔ کامل،
همان «نسخهٔ تأییدشدهٔ ۱٫۶۳٫۱۲» است، فقط به‌صورت درخت کامل نصبی — نه دلتا.

چرا این بررسی لازم بود؟ چون اصلاحات ۱٫۶۳٫۱۱ و ۱٫۶۳٫۱۲ به‌صورت **بسته** تحویل شده‌اند
و همه‌شان روی `main` ادغام نشده‌اند؛ اگر از `main` ساخته می‌شد، سورس کامل با اصلاحات
۱٫۶۳٫۱۲ (دامنهٔ مدیر چارت، غایبین ناهار، دسترسی سوپروایزر) منتشر نمی‌شد. سازنده
در پایان هم یک دروازهٔ محتوایی دارد: وجود تابع `food_ticket_absent_global_viewer`
و تیکت‌اسکوپِ سوپروایزر ۱۴۰۵/۰۹/۱۲ (`ticket_user_can_view`).

فایل‌های خارج از بسته
=====================
`downloads/`، `updates/`، `preview/`، `docs/system-map/` و ... خروجی ابزار یا
تاریخ انتشارند نه سورس برنامه؛ ضمناً `downloads/` صدها ZIP چند‌مگابایتی دارد که
بسته را بی‌دلیل باد می‌کند. `.github/`, `node_modules/`, `vendor/` هم نیستند.
`config.php` و `storage/` (دادهٔ واقعی) هم عمداً نیامده‌اند.

فایل‌های خروجی
==============
  downloads/ticket-full-1.63.12-20261205.zip
  downloads/ticket-full-1.63.12-20261205.zip.sha256
  downloads/GUIDE-FA-install-full-1.63.12.md   (راهنمای نصب از صفر — جدا هم کپی می‌شود)

اجرا
====
  python3 tools/build_full_1_63_12.py
"""

from __future__ import annotations

import hashlib
import subprocess
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent

# آخرین کامیت خالص ۱٫۶۳٫۱۲ (پس از r7، پیش از لایهٔ ۱٫۶۳٫۱۳).
BASE_COMMIT = "14291fa452c66b65eadf07de402d4ecd7bc4327b"

RELEASE_VERSION = "1.63.12"
PACKAGE_NAME = "ticket-full-1.63.12-20261205.zip"
NOTE_NAME = "00-FULL-PACKAGE-1.63.12-FA.txt"
GUIDE_NAME = "GUIDE-FA-install-full-1.63.12.md"
ZIP_DATE = (2026, 12, 5, 9, 0, 0)
PREFIX = "ticket/"

EXCLUDED_PREFIXES = (
    "downloads/", "updates/", "patches/", "preview/",
    "docs/system-map/", "ci-diagnostics/", "benchmark-results/",
    ".github/", "node_modules/", "vendor/", "download-r34/",
)
EXCLUDED_SUFFIXES = (".zip", ".sha256", ".pyc")

# ماژول ۱٫۶۳٫۱۳ نباید داخل بستهٔ ۱٫۶۳٫۱۲ سر از جا دربیاورد.
FORBIDDEN_MARKERS = (
    "modules/hardware-inventory/",
    "tools/hardware-inventory/",
)

# تنها فایل‌هایی که از working tree روی درخت پایه می‌نشینند: خودِ سازندهٔ همین بسته.
# بقیهٔ tests/ و tools/ همان نسخهٔ BASE_COMMIT می‌مانند؛ اگر از HEAD برداشته شوند،
# ابزارهای ۱٫۶۳٫۱۳ (tools/hardware-inventory/) به بستهٔ ۱٫۶۳٫۱۲ نشت می‌کنند.
WORKTREE_OVERLAY = ("tools/build_full_1_63_12.py",)


def sha256_file(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()


def git(*args: str) -> bytes:
    return subprocess.run(["git", *args], cwd=ROOT, check=True, capture_output=True).stdout


def excluded(name: str) -> bool:
    if name.endswith(EXCLUDED_SUFFIXES):
        return True
    if "__pycache__" in name:
        return True
    return any(name.startswith(prefix) for prefix in EXCLUDED_PREFIXES)


def collect() -> dict[str, bytes]:
    """درخت کامل BASE_COMMIT، سپس ابزارها/آزمون‌های همین HEAD روی آن."""
    listing = git("ls-tree", "-r", "-z", "--name-only", BASE_COMMIT).split(b"\0")
    content: dict[str, bytes] = {}
    for raw in listing:
        name = raw.decode("utf-8")
        if not name or excluded(name):
            continue
        content[name] = git("show", f"{BASE_COMMIT}:{name}")

    # فقط سازندهٔ همین بسته از working tree (تا در بسته باشد)؛ بقیهٔ tools/ و tests/
    # از BASE_COMMIT آمده‌اند تا هیچ فایل ۱٫۶۳٫۱۳ داخل بستهٔ ۱٫۶۳٫۱۲ نرود.
    for rel in WORKTREE_OVERLAY:
        content[rel] = (ROOT / rel).read_bytes()
    return content


def build() -> Path:
    content = collect()

    if "install.php" not in content or "schema.sql" not in content:
        raise SystemExit("ستون فقرات نصب (install.php / schema.sql) در درخت نیست.")
    for rel in content:
        if rel.startswith(FORBIDDEN_MARKERS) or "/hardware-inventory/" in rel:
            raise SystemExit(f"فایل ۱٫۶۳٫۱۳ در بستهٔ ۱٫۶۳٫۱۲: {rel}")

    # ── دروازهٔ محتوایی: اصلاحات ۱٫۶۳٫۱۱/۱٫۶۳٫۱۲ واقعاً داخل سورس باشند.
    guards = {
        "food-ticket.php": "food_ticket_absent_global_viewer",
        "lib/auth-scope.php": "user_is_key_role($user, 'supervisor')",
        "permissions.php": "supervisor.panel",
    }
    for rel, needle in guards.items():
        if needle.encode("utf-8") not in content.get(rel, b""):
            raise SystemExit(f"اصلاح ۱٫۶۳٫۱۲ در {rel} نیست ({needle}).")

    content["VERSION"] = (RELEASE_VERSION + "\n").encode("utf-8")
    content[NOTE_NAME] = note().encode("utf-8")
    guide = (ROOT / "docs" / GUIDE_NAME).read_bytes()
    content[GUIDE_NAME] = guide

    out_dir = ROOT / "downloads"
    out_dir.mkdir(exist_ok=True)
    package_path = out_dir / PACKAGE_NAME
    tmp_path = out_dir / (PACKAGE_NAME + ".building")

    with zipfile.ZipFile(tmp_path, "w", zipfile.ZIP_DEFLATED) as zf:
        for name in sorted(content):
            info = zipfile.ZipInfo(PREFIX + name, date_time=ZIP_DATE)
            info.compress_type = zipfile.ZIP_DEFLATED
            info.external_attr = 0o644 << 16
            zf.writestr(info, content[name])

    checksum = sha256_file(tmp_path)
    size = tmp_path.stat().st_size
    tmp_path.replace(package_path)
    (out_dir / (PACKAGE_NAME + ".sha256")).write_text(
        f"{checksum}  {PACKAGE_NAME}\n", encoding="ascii"
    )
    (out_dir / GUIDE_NAME).write_bytes(guide)

    print(f"OK {PACKAGE_NAME}")
    print(f"Base commit: {BASE_COMMIT[:7]} | VERSION: {RELEASE_VERSION}")
    print(f"Files: {len(content)} | bytes: {size:,}")
    print(f"SHA-256: {checksum}")
    return package_path


def note() -> str:
    return """بستهٔ سورس کامل ۱٫۶۳٫۱۲ — نصب از صفر (Install from scratch)
تاریخ ساخت: ۲۰۲۶-۱۲-۰۵ (آذر ۱۴۰۵)

این بسته **درخت کامل برنامه** است، نه بستهٔ آپدیت. برای نصب اولیه روی
ویندوز/XAMPP ساخته شده و همهٔ اصلاحات تا نسخهٔ ۱٫۶۳٫۱۲ را داخل خود دارد:

  • اصلاحات ۱٫۶۳٫۱۱ — کامل‌شدن فهرست «افراد باقی‌مانده» (leftover people)
  • اصلاحات ۱٫۶۳٫۱۲ (r7) — دامنهٔ مدیر چارت در غایبین ناهار، دیدن/مدیریت
    درخواست‌ها برای عضو فهرست سوپروایزر، دسترسی کارشناس IT/پشتیبانی در
    تیکت‌اسکوپ، و رفع رگرسیون‌های مرکز درخواست‌ها
  • پنل ۱٫۳۷٫۶۲ · schema.sql کامل (۸۷ جدول) — هیچ فایل upgrade-*.sql لازم نیست
  • ۴۳ فایل مهاجرت در migrations/ (برای مهاجرت از نسخه‌های قدیمی‌تر؛ نصب تازه
    به آن‌ها نیاز ندارد)

نسخهٔ ۱٫۶۳٫۱۳ (ماژول موجودی سخت‌افزار و نرم‌افزار) **در این بسته نیست**؛ آن
یک بستهٔ آپدیت جداگانه است که بعد از ۱٫۶۳٫۱۲ نصب می‌شود.

نصب (خلاصه — راهنمای کامل در GUIDE-FA-install-full-1.63.12.md):
  ۱) پوشهٔ قبلی C:\\xampp\\htdocs\\ticket را حذف یا به ticket_old تغییر نام دهید.
  ۲) این ZIP را داخل C:\\xampp\\htdocs\\ استخراج کنید تا مسیر ticket\\index.php ساخته شود.
  ۳) Apache و MySQL را روشن کنید و از روی خود سرور باز کنید:
     http://localhost/ticket/install.php
  ۴) LDAP/AD و مدیر سامانه را تنظیم کنید، سپس «همگام‌سازی همه کاربران دامین».
  ۵) تنظیمات ← اتصال چاپگر tcp_raw (آی‌پی:9100) و مسیر فایل‌های تردد/سفارش.
  ۶) install-food-worker-SERVICE.bat را با Run as administrator یک بار اجرا کنید.
  ۷) Ctrl+F5 بزنید (کش مرورگر).

نکته‌ها:
  • config.php و installed.lock عمداً در بسته نیستند (اسرار نصب).
  • storage/uploads و assets/uploads دادهٔ واقعی‌اند و در بسته نیستند.
  • درخت دقیقاً از کامیت 14291fa ساخته شده (۹۱/۹۱ فایل برابر با بستهٔ تأییدشدهٔ
    update-1.63.12-r7) — یعنی سورس، همان نسخهٔ منتشرشده است.
  • فایل‌های tests/ و tools/ همراه بسته‌اند؛ برای اجرا به Python 3 نیاز دارند.
"""


if __name__ == "__main__":
    build()
