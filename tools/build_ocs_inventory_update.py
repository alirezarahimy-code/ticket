#!/usr/bin/env python3
from __future__ import annotations
import hashlib, json, sys, zipfile
from pathlib import Path, PurePosixPath

ROOT = Path(__file__).resolve().parents[1]
VERSION = "1.63.12"
DATE = "2026-12-30"
BRANCH = "arena/ocs-hardware-inventory-delivery"
PACKAGE = "ticket-update-1.63.12-ocs-hardware-inventory-20261230.zip"
REPORT = "OCS-HARDWARE-INVENTORY-UPDATE-REPORT-FA-1.63.12.md"
NOTE = "OCS-HARDWARE-INVENTORY-INSTALL-FA-1.63.12.md"
PAGE = "ocs-hardware-inventory-1.63.12.html"
RAW = "https://github.com/alirezarahimy-code/ticket/raw/refs/heads/" + BRANCH + "/downloads/"
UPSTREAM = {
    "x86": ("OCS-Windows-Agent-2.11.0.1_x86.zip", "c665f2a9f2f1ed29744b80c950af6f64eb6608f7af05016b22d34bb45a6234b6"),
    "x64": ("OCS-Windows-Agent-2.11.0.1_x64.zip", "50273e19eddd63eb235dfba9114411e16a38ea6f5fdb96cec151a3769c449d01"),
}
SOURCES = [
    "VERSION", "config.sample.php", "adapters/ocs-adapter.php",
    "api/ocs-adapter.php", "api/inventory.php",
    "client-agent/Collect-OCSInventory.ps1",
    "client-agent/Install-OCSAgent-GPO.bat",
    "client-agent/Configure-OCSInventory-Task.ps1",
    "client-agent/Provision-OCSCredentials.ps1",
    "docs/hardware-inventory/OCS-INTEGRATION.md",
]

def digest(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()

def safe(path: str) -> bool:
    p = PurePosixPath(path)
    return bool(path) and not p.is_absolute() and "\\" not in path and not path.startswith("/") and all(x not in ("", ".", "..") for x in p.parts)

def main() -> None:
    if (ROOT / "VERSION").read_text(encoding="ascii").strip() != VERSION:
        raise SystemExit("Source VERSION is not 1.63.12")
    agent_dir = Path(sys.argv[1])
    out_dir = ROOT / "downloads"
    payload = {}
    for rel in SOURCES:
        source = ROOT / rel
        if not source.is_file():
            raise SystemExit("Required source missing: " + rel)
        payload[rel] = source.read_bytes()
    if payload["VERSION"].decode("ascii").strip() != VERSION:
        raise SystemExit("Payload VERSION mismatch")

    agent_meta = []
    staging = ROOT / "build" / "ocs-agent-extracted"
    for arch, (archive_name, expected_archive_hash) in UPSTREAM.items():
        archive_path = agent_dir / archive_name
        if not archive_path.is_file():
            raise SystemExit("Official upstream archive missing: " + str(archive_path))
        raw = archive_path.read_bytes()
        actual_archive_hash = digest(raw)
        if actual_archive_hash != expected_archive_hash:
            raise SystemExit("Upstream archive SHA-256 mismatch for " + archive_name + ": " + actual_archive_hash)
        with zipfile.ZipFile(archive_path) as z:
            bad = z.testzip()
            if bad:
                raise SystemExit("OCS archive CRC error: " + bad)
            matches = [n for n in z.namelist() if not n.endswith("/") and n.lower().endswith(".exe") and "setup" in Path(n).name.lower()]
            if len(matches) != 1:
                raise SystemExit("Expected one Setup EXE in " + archive_name + "; got " + repr(matches))
            member = matches[0]
            binary = z.read(member)
        if not binary.startswith(b"MZ"):
            raise SystemExit("Extracted Setup file is not a Windows executable: " + member)
        rel = "client-agent/" + arch + "/OCS-NG-Windows-Agent-Setup.exe"
        payload[rel] = binary
        agent_meta.append((arch, archive_name, expected_archive_hash, member, digest(binary), rel))

    note = """راهنمای نصب بسته OCS شناسنامه‌های فنی — سامانه 1.63.12

نوع بسته: به‌روزرسانی همان نسخه؛ فقط برای نسخه نصب‌شده دقیقاً 1.63.12؛ بدون مهاجرت دیتابیس.
این ZIP را از پنل مدیر اصلی ← به‌روزرسانی و پشتیبان‌گیری بارگذاری کنید.
پیش از نصب، از دیتابیس و پوشه کد پشتیبان بگیرید و بازیابی را روی Staging بیازمایید.

محتویات Agent:
- OCS Inventory NG Windows Agent 2.11.0.1 برای x86 و x64.
- فایل‌های اجرایی Setup در client-agent/x86 و client-agent/x64 قرار دارند.
- نصب‌کننده‌ها از ZIP رسمی انتشار OCS استخراج شده‌اند؛ هش آرشیو بالادستی پیش از بسته‌بندی بررسی شده است.

مراحل پس از نصب:
1. وجود api/ocs-adapter.php، adapters/ocs-adapter.php و پوشه client-agent را بررسی کنید.
2. پوشه client-agent را برای GPO به یک Share امن منتقل کنید؛ فایل‌های BAT و PS1 و پوشه‌های x86 و x64 باید کنار هم بمانند.
3. متغیرهای غیرمحرمانه ITSM_OCS_ADAPTER_ENDPOINT، ITSM_INVENTORY_ENDPOINT و ITSM_OCS_CREDENTIAL_ROOT را در سطح Computer تعریف کنید؛ دو Endpoint باید HTTPS باشند.
4. برای هر رایانه یک فایل با نام دقیق COMPUTERNAME.ini در Share امن بسازید که فقط حساب Computer همان دستگاه اجازه خواندن آن را داشته باشد. قالب فایل: device_id=... ، device_secret=... (حداقل 64 رقم Hex) و inventory_token=... . فایل را در SYSVOL عمومی یا Git قرار ندهید.
5. در config.php سرور، security.ocs_device_secrets و security.ocs_device_bindings را برای هر دستگاه تنظیم کنید. asset_tag باید از قبل در شناسنامه‌های موجود باشد و hostname و serial_number یا mac_address با همان رکورد تطبیق کند. config.php داخل بسته نیست و بازنویسی نمی‌شود.
6. اسکریپت GPO اعتبارنامه را در ProgramData نصب و ACL آن را به SYSTEM و Administrators محدود می‌کند؛ سپس Scheduled Task روزانه را در ساعت ثابت اختصاصی هر کلاینت بین 01:00 تا 04:59 می‌سازد.
7. ابتدا فقط یک Windows 10 x64 و یک Windows 7 SP1 x86 را آزمایش کنید. پس از دو برداشت، عدم تغییر 25 فیلد دستی را بررسی کنید.

محدودیت‌های مهم:
- نصب Agent روی کلاینت‌ها توسط آپدیت وب به‌صورت خودکار انجام نمی‌شود؛ توزیع کلاینتی از طریق GPO/Task Scheduler جداگانه است.
- Windows 7 برای HTTPS به .NET Framework و به‌روزرسانی‌های TLS 1.2 نیاز دارد.
- نبود یک بخش در XML به معنی نبود قطعه نیست؛ مقدار قبلی حفظ می‌شود.
- عدم تطبیق هویت باید باعث رد درخواست شود، نه ساخت/تغییر رکورد دیگر.
- تا پایان تست واقعی Windows 7/10 و آزمون دو برداشت، نصب سراسری توصیه نمی‌شود.
"""
    report = """گزارش ساخت بسته OCS Hardware Inventory — نسخه 1.63.12

شاخه: arena/ocs-hardware-inventory-delivery
نسخه و پیش‌نیاز: 1.63.12 / 1.63.12
نوع: بسته Update برای System Update؛ نصب مجدد همان نسخه
مهاجرت دیتابیس: ندارد
Agent: OCS Inventory NG Windows Agent 2.11.0.1، x86 و x64

فایل‌های اجرایی همراه:
""" + "\n".join(
        "- " + rel + " | SHA-256 EXE: " + exe_hash + " | آرشیو رسمی: " + archive + " | SHA-256 ZIP: " + archive_hash + " | عضو ZIP: " + member
        for arch, archive, archive_hash, member, exe_hash, rel in agent_meta
    ) + """

کنترل‌ها:
- SHA-256 آرشیو رسمی x86/x64 پیش از استخراج.
- CRC آرشیوهای رسمی و ZIP نهایی.
- کنترل MZ برای فایل‌های Setup.
- manifest شامل فهرست دقیق فایل‌ها و SHA-256 تک‌تک فایل‌ها.
- payload شامل GPO installer، Collector، ساخت Scheduled Task و provision اعتبارنامه محافظت‌شده per-device است.
- API در برداشت مجدد فقط فیلدهای خودکار allowlist‌شده را refresh می‌کند؛ 25 فیلد دستی از mapper خودکار خارج‌اند.
- عدم وجود config.php، .env، storage، uploads و migration.
- فایل VERSION در payload همان 1.63.12 است؛ مهاجرت دیتابیس تعریف نشده است.

وضعیت پذیرش:
تست ایستا جایگزین اجرای واقعی Windows 7/10، HTTPS/TLS، GPO، و آزمون دو برداشت برای اثبات عدم تغییر 25 فیلد دستی نیست. تا پذیرش این موارد، نصب سراسری توصیه نمی‌شود.
"""
    payload["docs/hardware-inventory/" + NOTE] = note.encode("utf-8")
    payload["docs/hardware-inventory/" + REPORT] = report.encode("utf-8")

    for rel in payload:
        if not safe(rel) or rel == "config.php" or rel == ".env" or rel.startswith(("storage/", "uploads/")):
            raise SystemExit("Unsafe or protected payload path: " + rel)
    if len(payload) > 5000 or sum(map(len, payload.values())) > 512 * 1024 * 1024:
        raise SystemExit("Payload exceeds updater limits")
    files = sorted(payload)
    manifest = {
        "name": "ocs-hardware-inventory",
        "version": VERSION,
        "date": DATE,
        "title": "شناسنامه‌های فنی — OCS Agent 2.11.0.1",
        "requires_version": VERSION,
        "migrations": [],
        "files": files,
        "sha256": {p: digest(payload[p]) for p in files},
        "description": "OCS Windows Agent x86/x64 and signed adapter for existing 76-field profile; no database migration.",
        "release_status": "BRANCH_CANDIDATE_NOT_FOR_PRODUCTION",
    }
    out_dir.mkdir(parents=True, exist_ok=True)
    package = out_dir / PACKAGE
    with zipfile.ZipFile(package, "w", compression=zipfile.ZIP_DEFLATED, compresslevel=9) as z:
        z.writestr("manifest.json", json.dumps(manifest, ensure_ascii=False, indent=2) + "\n")
        for rel in files:
            z.writestr("files/" + rel, payload[rel])
    with zipfile.ZipFile(package) as z:
        if z.testzip() is not None:
            raise SystemExit("Final ZIP CRC validation failed")
        got = json.loads(z.read("manifest.json"))
        actual_files = {n[6:] for n in z.namelist() if n.startswith("files/")}
        if actual_files != set(got["files"]):
            raise SystemExit("ZIP entries do not match manifest.files")
        for rel, expected in got["sha256"].items():
            if digest(z.read("files/" + rel)) != expected:
                raise SystemExit("Payload hash mismatch: " + rel)
    package_hash = digest(package.read_bytes())
    (out_dir / (PACKAGE + ".sha256")).write_text(package_hash + "  " + PACKAGE + "\n", encoding="ascii")
    (out_dir / REPORT).write_text(report, encoding="utf-8")
    (out_dir / NOTE).write_text(note, encoding="utf-8")
    page = (
        '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8">'
        '<meta name="viewport" content="width=device-width,initial-scale=1">'
        '<title>بسته OCS شناسنامه‌های فنی</title>'
        '<body style="font:16px/2 Tahoma,sans-serif;max-width:900px;margin:40px auto;padding:20px">'
        '<h1>بسته به‌روزرسانی OCS شناسنامه‌های فنی — 1.63.12</h1>'
        '<p>فقط برای نصب دقیقاً روی نسخه 1.63.12؛ بدون migration؛ شامل فایل اجرایی Agent 2.11.0.1 برای x86 و x64.</p>'
        '<p><a href="' + RAW + PACKAGE + '">دانلود ZIP</a></p>'
        '<p><a href="' + RAW + PACKAGE + '.sha256">SHA-256</a></p>'
        '<p><a href="' + RAW + REPORT + '">گزارش ساخت</a></p>'
        '<p><a href="' + RAW + NOTE + '">راهنمای نصب</a></p>'
        '<p>Candidate شاخه مستقل؛ ابتدا در Staging آزمایش شود.</p></body></html>'
    )
    (out_dir / PAGE).write_text(page, encoding="utf-8")
    print(json.dumps({
        "package": str(package), "bytes": package.stat().st_size,
        "sha256": package_hash, "payload_files": len(files),
        "agent": [{"arch": a, "archive": b, "archive_sha256": c, "member": d, "exe_sha256": e, "payload_path": f} for a,b,c,d,e,f in agent_meta],
        "version": VERSION, "requires_version": VERSION, "migrations": [],
    }, ensure_ascii=False, indent=2))

if __name__ == "__main__":
    main()
