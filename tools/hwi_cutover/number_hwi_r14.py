#!/usr/bin/env python3
"""Renumber the exact verified HWI R13 candidate without rebuilding its Agent."""
import hashlib
import json
from pathlib import Path
import sys
import zipfile

BASE = 'baf38bcf2b5e1ecf52855c9eab190a75c39f83c1757d522787616733bcc3b947'
NAME = 'ticket-update-1.63.13-complete-hwi-r14.zip'


def digest(data):
    return hashlib.sha256(data).hexdigest()


def build(source, out):
    if digest(source.read_bytes()) != BASE:
        raise ValueError('Expected the verified rebuilt-Agent R13 ZIP')
    with zipfile.ZipFile(source) as src:
        manifest = json.loads(src.read('manifest.json'))
        entries = {p: src.read(p) for p in src.namelist() if p != 'manifest.json'}
    if any(digest(entries['files/'+p]) != h for p, h in manifest['sha256'].items()):
        raise ValueError('Invalid source payload')
    for p in ('00-INSTALL-1.63.13-FA.txt', '00-READ-ME-FIRST-1.63.13-FA.txt', 'tools/build_release_1_63_13.py'):
        key = 'files/' + p
        entries[key] = entries[key].replace(b'R13', b'R14').replace(b"REVISION = 'r13'", b"REVISION = 'r14'")
    key = 'files/tests/test_release_1_63_13_hardware_inventory_cumulative.py'
    entries[key] = entries[key].replace(b"'complete-hwi-r13'}", b"'complete-hwi-r13', 'complete-hwi-r14'}").replace(b'complete-hwi-r13.zip', b'complete-hwi-r14.zip')
    manifest.update(name=NAME[:-4], revision='complete-hwi-r14',
                    title=manifest['title'].replace('R13', 'R14'),
                    description='Complete HWI R14; byte-identical Windows x64 Agent from the verified R13 SDK 10 rebuild. No new migrations.',
                    sha256={p: digest(entries['files/'+p]) for p in manifest['files']})
    entries['manifest.json'] = json.dumps(manifest, ensure_ascii=False, indent=2).encode()
    with zipfile.ZipFile(out, 'w') as dst:
        for p, data in sorted(entries.items()):
            dst.writestr(zipfile.ZipInfo(p, (2026,12,6,0,0,0)), data, compress_type=zipfile.ZIP_DEFLATED, compresslevel=6)
    with zipfile.ZipFile(out) as dst:
        if dst.testzip() is not None or any(dst.read(p) != data for p, data in entries.items()):
            raise ValueError('Output verification failed')
    out.with_suffix('.zip.sha256').write_text(f'{digest(out.read_bytes())}  {out.name}\n', encoding='ascii')


if __name__ == '__main__':
    build(Path(sys.argv[1]), Path(sys.argv[2]) / NAME)
