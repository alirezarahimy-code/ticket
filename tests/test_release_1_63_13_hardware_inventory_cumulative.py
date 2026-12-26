#!/usr/bin/env python3
"""Keep the frozen R8 verifier; verify follow-up against its pinned R12 parent."""
import hashlib
import json
import os
from pathlib import Path
import sys
import zipfile

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'tools/hwi_cutover'))


def verify_followup(path, baseline):
    digest = lambda data: hashlib.sha256(data).hexdigest()
    assert digest(baseline.read_bytes()) == 'f52c94e0ef40a9d3d466e2feb795cbec9bdc14b0f5338f0530e2183a685a1be6'
    assert path.with_suffix('.zip.sha256').read_text().split() == [digest(path.read_bytes()), path.name]
    with zipfile.ZipFile(path) as z, zipfile.ZipFile(baseline) as original:
        manifest = json.loads(z.read('manifest.json'))
        prior = json.loads(original.read('manifest.json'))
        assert manifest['version'] == '1.63.13' and manifest['requires_version'] == '1.63.12'
        assert manifest['release_status'] in z.read('files/00-READ-ME-FIRST-1.63.13-FA.txt').decode()
        assert manifest['files'] == sorted(manifest['sha256'])
        assert len(z.namelist()) == len(set(z.namelist()))
        assert z.testzip() is None
        assert set(z.namelist()) == {'manifest.json'} | {'files/'+p for p in manifest['files']} | {'migrations/'+p for p in manifest['migrations']}
        assert manifest['migrations'] == prior['migrations']
        for p in manifest['migrations']:
            assert z.read('migrations/'+p) == original.read('migrations/'+p) == z.read('files/migrations/'+p)
        allowed = {'00-INSTALL-1.63.13-FA.txt','00-READ-ME-FIRST-1.63.13-FA.txt',
                   'modules/hardware-inventory/Handover.php','modules/hardware-inventory/README-FA.md',
                   'tests/hardware-inventory-agent-smoke/Program.cs',
                   'tests/hardware-inventory-agent-smoke/Hwi.Agent.Smoke.csproj',
                   'tests/hardware-inventory-agent-smoke/RedirectSmoke.cs'} | {
                    'tests/'+name for name in ['test_hwi_collector_security_static.py', 'test_hwi_tab_routing_static.py',
                     'test_hardware_inventory_entry_points_static.py', 'test_hwi_release_r3_static.py',
                     'test_release_1_63_13_hardware_inventory_cumulative.py']}
        changed = {p for p in set(prior['files']) | set(manifest['files']) if prior['sha256'].get(p) != manifest['sha256'].get(p)}
        assert changed == allowed, changed ^ allowed
        for p, expected in manifest['sha256'].items():
            assert digest(z.read('files/'+p)) == expected, p
        print(f'PASS: {len(manifest["files"])} payload hashes, unchanged non-HWI payload, Agent, and {len(manifest["migrations"])} migrations')


if __name__ == '__main__':
    default = ROOT / 'downloads/ticket-update-1.63.13-hardware-inventory-r25-cutover-r8-20261206.zip'
    package = Path(sys.argv[1] if len(sys.argv) > 1 else os.environ.get('HWI_RELEASE_ZIP', default))
    with zipfile.ZipFile(package) as z:
        revision = json.loads(z.read('manifest.json'))['revision']
    if revision in {'complete-hwi-r12-followup', 'complete-hwi-r13'}:
        verify_followup(package, Path(os.environ.get('HWI_BASELINE_R12_ZIP', package.with_name('ticket-update-1.63.13-complete-hwi-r12.zip'))))
    else:
        from verify_hwi_r8 import verify
        verify(package)
