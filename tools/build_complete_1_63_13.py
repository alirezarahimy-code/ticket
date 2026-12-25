#!/usr/bin/env python3
"""Assemble the verified HWI R8 updater and final Request Center/sidebar overlay."""
import hashlib
import io
import json
from pathlib import Path
import sys
import zipfile

ROOT = Path(__file__).resolve().parents[1]
NAME = 'ticket-update-1.63.13-complete-20261206.zip'
BASE = '64d86d9d6ccfb20e1da19ba05d5239348b9bf9b3a002c80a4682a5a8d72c5ed7'
OVERLAY = '11208c0e3ecc98363989589b8838972c01039b29eac66dd71f87965c70c75223'


def sha(data):
    return hashlib.sha256(data).hexdigest()


def load(path, expected):
    raw = Path(path).read_bytes()
    if sha(raw) != expected:
        raise ValueError(f'Unexpected source archive: {path}')
    with zipfile.ZipFile(io.BytesIO(raw)) as z:
        manifest = json.loads(z.read('manifest.json'))
        files = {name: z.read('files/' + name) for name in manifest['files']}
        sql = {name: z.read('migrations/' + name) for name in manifest['migrations']}
        names = ['manifest.json', *('files/' + p for p in files), *('migrations/' + p for p in sql)]
        if sorted(names) != sorted(z.namelist()) or manifest['sha256'] != {p: sha(data) for p, data in files.items()}:
            raise ValueError(f'Manifest mismatch: {path}')
        for name, data in sql.items():
            if files.get('migrations/' + name) != data:
                raise ValueError(f'Migration copy mismatch: {name}')
    return manifest, files, sql


def build(base, overlay):
    manifest, files, sql = load(base, BASE)
    overlay_manifest, extra, overlay_sql = load(overlay, OVERLAY)
    if manifest['version'] != overlay_manifest['version'] or overlay_sql:
        raise ValueError('Overlay must target the same version and contain no SQL')
    expected = {'VERSION', 'actions/settings-actions.php', 'index.php', 'lib/render.php',
                'modules/request-center/Pages/detail.php', 'modules/request-center/RequestCenterRepository.php'}
    if files.keys() & extra.keys() != expected or files['VERSION'] != extra['VERSION']:
        raise ValueError('Unexpected replacement set')
    files.update(extra)
    guide = 'docs/releases/INSTALL-1.63.13-COMPLETE-FA.md'
    files[guide] = (ROOT / guide).read_bytes()
    manifest.update(name=NAME[:-4], revision='complete',
                    title='به‌روزرسانی تجمیعی کامل ۱٫۶۳٫۱۳',
                    description='HWI R8 for the official 1.63.12 R25 baseline plus final sidebar and Request Center fixes.',
                    files=sorted(files), sha256={p: sha(data) for p,data in files.items()})
    items = {'manifest.json': json.dumps(manifest, ensure_ascii=False, indent=2).encode(),
             **{'files/' + p: data for p, data in files.items()},
             **{'migrations/' + p: data for p, data in sql.items()}}
    output = ROOT / 'downloads' / NAME
    with zipfile.ZipFile(output, 'w') as z:
        for p, data in sorted(items.items()):
            z.writestr(zipfile.ZipInfo(p, (2026, 12, 6, 0, 0, 0)), data, compress_type=zipfile.ZIP_DEFLATED, compresslevel=6)
    output.with_suffix('.zip.sha256').write_text(f'{sha(output.read_bytes())}  {NAME}\n')


if __name__ == '__main__':
    build(*sys.argv[1:])
