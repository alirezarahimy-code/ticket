#!/usr/bin/env python3
"""Build the cumulative Request Center tables overlay from the pinned polish ZIP."""
import io
import json
from pathlib import Path
import sys
import zipfile

from build_request_center_polish import ROOT, sha

NAME = 'ticket-update-1.63.13-request-center-tables-20261206.zip'
PATHS = [f'modules/request-center/{p}' for p in (
    'Assets/ticket-list.css', 'lib/ticket-table.php', 'lib/governance.php',
    'Pages/index.php', 'Pages/detail.php', 'Pages/workspace-metric.php',
    'Pages/supervisor-workspace.php', 'Pages/calendar.php', 'Pages/governance.php', 'Pages/unit.php',
)]


def build(base):
    raw = Path(base).read_bytes()
    if sha(raw) != 'fc02602bc3c6c2a464ab59c507a9879db781d6964a99e30361ed72b4402bad18':
        raise ValueError('Expected the original Request Center polish ZIP')
    with zipfile.ZipFile(io.BytesIO(raw)) as z:
        manifest = json.loads(z.read('manifest.json'))
        files = {p: z.read('files/' + p) for p in manifest['files']}
    files.update({p: (ROOT / p).read_bytes() for p in PATHS})
    manifest.update(name=NAME[:-4], revision='request-center-tables-1',
                    title='جدول شاخص‌ها و نمایش تاریخ شمسی مرکز درخواست‌ها',
                    description='Request Center ticket tables and localized dates; preserves sidebar R13, no migrations.',
                    files=sorted(files), sha256={p: sha(v) for p, v in files.items()})
    output = ROOT / 'downloads' / NAME
    entries = {'manifest.json': json.dumps(manifest, ensure_ascii=False, indent=2).encode(),
               **{'files/' + p: v for p, v in files.items()}}
    with zipfile.ZipFile(output, 'w') as z:
        for path, data in sorted(entries.items()):
            z.writestr(zipfile.ZipInfo(path, (2026, 12, 6, 0, 0, 0)), data, compress_type=zipfile.ZIP_DEFLATED)
    output.with_suffix('.zip.sha256').write_text(f'{sha(output.read_bytes())}  {NAME}\n')


if __name__ == '__main__':
    build(sys.argv[1])
