#!/usr/bin/env python3
"""Verify the independent 1.63.13 R8 updater, not the historical Agent r6 ZIP."""
import hashlib
import json
import sys
import zipfile
from pathlib import Path


def verify(path):
    path = Path(path)
    digest = lambda data: hashlib.sha256(data).hexdigest()
    expected = path.with_suffix('.zip.sha256').read_text().split()
    assert expected == [digest(path.read_bytes()), path.name], 'ZIP checksum mismatch'
    with zipfile.ZipFile(path) as z:
        names = z.namelist()
        m = json.loads(z.read('manifest.json'))
        assert len(set(names)) == len(names) and z.testzip() is None
        assert (m['version'], m['requires_version'], m['revision']) == ('1.63.13','1.63.12','complete-hwi-r21')
        ids = ['053','044','045','046','047','048','049','050','052']
        assert [f[:3] for f in m['migrations']] == ids
        assert m['files'] == sorted(m['sha256'])
        assert set(names) == {'manifest.json'} | {'migrations/'+m for m in m['migrations']} | {'files/'+f for f in m['files']}
        for f, expected in m['sha256'].items():
            assert digest(z.read('files/'+f)) == expected, f
        assert {f for f in m['files'] if f.startswith('migrations/')} == {'migrations/'+f for f in m['migrations']}
        assert all(z.read('migrations/'+f) == z.read('files/migrations/'+f) for f in m['migrations'])
        assert z.read('files/VERSION').strip() == b'1.63.13'
        file_list = z.read('files/tools/release-1.63.13-files.txt').decode().splitlines()
        assert [line for line in file_list if line and not line.startswith('#')] == m['files']
        active = z.read('files/.github/workflows/hardware-inventory-agent-release.yml').decode()
        assert 'permissions: read-all' in active and 'gh release' not in active and 'build_release_1_63_13.py' not in active
        for f in ('api/hardware-inventory.php', 'modules/hardware-inventory/RateLimit.php', 'modules/hardware-inventory/Views.php', 'modules/hardware-inventory/SwitchSnmp.php'):
            assert f in z.read('files/docs/system-map/FILES.tsv').decode(), f
            assert f in {row['path'] for row in json.loads(z.read('files/docs/system-map/BLOCKS.json'))['files']}, f
    print(f'PASS — {path.name}: checksum, {len(m["files"])} files, nine matching HWI SQL pairs, payload index and verification-only workflow.')


if __name__ == '__main__':
    verify(sys.argv[1])
