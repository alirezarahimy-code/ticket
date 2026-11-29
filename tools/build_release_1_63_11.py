#!/usr/bin/env python3
"""Build the cumulative 1.63.11 update package from the current source tree."""
from __future__ import annotations

import hashlib
import json
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
VERSION = '1.63.11'
REQUIRES = '1.63.7'
DATE = (2026, 11, 19, 12, 0, 0)
SLUG = 'r1-leftover-people-completeness'
BASE_PACKAGE = ROOT / 'downloads/ticket-update-1.63.10-r1-leftover-route-compat-20261119.zip'
REPORT = 'downloads/CHANGE-REPORT-FA-1.63.11-r1-leftover-people-completeness.md'
ADDITIONS = (
    'README.md', 'VERSION', 'lib/release-notes.php', 'food-order.php',
    'food-reconciliation.php', 'assets/food-menu.js',
    'food-ticket-web/assets/food-menu.js',
    'tests/test_release_1_63_8_leftover_employee_list.py',
    'tests/test_release_1_63_10_leftover_route_compat.py',
    'tests/test_release_1_63_11_leftover_people_completeness.py',
    'tools/build_release_1_63_11.py', REPORT,
)


def sha256(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()


def write_zip(path: Path, entries: dict[str, bytes]) -> str:
    path.parent.mkdir(parents=True, exist_ok=True)
    with zipfile.ZipFile(path, 'w', zipfile.ZIP_DEFLATED, compresslevel=9) as archive:
        for name, content in sorted(entries.items()):
            info = zipfile.ZipInfo(name, DATE)
            info.compress_type = zipfile.ZIP_DEFLATED
            info.external_attr = 0o644 << 16
            archive.writestr(info, content)
    digest = sha256(path.read_bytes())
    path.with_suffix(path.suffix + '.sha256').write_text(f'{digest}  {path.name}\n', encoding='ascii')
    return digest


def main() -> None:
    if (ROOT / 'VERSION').read_text(encoding='ascii').strip() != VERSION:
        raise SystemExit(f'ROOT VERSION must be {VERSION}')
    if not BASE_PACKAGE.is_file():
        raise SystemExit(f'cumulative base package missing: {BASE_PACKAGE.name}')
    with zipfile.ZipFile(BASE_PACKAGE) as archive:
        base_manifest = json.loads(archive.read('manifest.json'))
    base_files = set(base_manifest['files'])
    files: dict[str, bytes] = {}
    for name in sorted(base_files | set(ADDITIONS)):
        path = ROOT / name
        if not path.is_file():
            raise SystemExit(f'required cumulative update file missing: {name}')
        files[name] = path.read_bytes()
    files['VERSION'] = (VERSION + '\n').encode('ascii')
    if not base_files <= set(files):
        raise SystemExit('1.63.10 cumulative payload was not fully carried forward')

    manifest = {
        'name': f'ticket-update-{VERSION}-{SLUG}',
        'version': VERSION,
        'requires_version': REQUIRES,
        'date': '2026-11-19',
        'title': 'به‌روزرسانی تجمیعی ۱٫۶۳٫۱۱: کامل‌بودن فهرست پرسنل غذای باقیمانده',
        'migrations': [],
        'release_status': 'RELEASE',
        'files': sorted(files),
        'sha256': {name: sha256(files[name]) for name in sorted(files)},
        'description': 'Cumulative update carries forward the 1.63.10 payload. The leftover-staff list now includes every active account in the same company without a role whitelist or 3000-row cap; save-time validation uses the same eligibility rule. Namesakes remain separate accounts and are distinguished by personnel number or account ID. No database migration is required.',
    }
    entries = {'manifest.json': (json.dumps(manifest, ensure_ascii=False, indent=2) + '\n').encode('utf-8')}
    entries.update({f'files/{name}': content for name, content in files.items()})
    path = ROOT / 'downloads' / f'ticket-update-{VERSION}-{SLUG}-20261119.zip'
    digest = write_zip(path, entries)
    print(f'UPDATE {path.name} entries={len(entries)} files={len(files)} bytes={path.stat().st_size} sha256={digest}')


if __name__ == '__main__':
    main()
