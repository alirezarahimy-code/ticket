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
        if 'agent_provenance' in manifest:
            allowed |= {'tools/build_release_1_63_13.py', 'tests/test_hwi_one_line_collector_static.py',
                        'docs/hardware-inventory/history/build-release-1.63.13-r6.py.txt'}
        if manifest['revision'] == 'complete-hwi-r16':
            addressed = {'.github/copilot-instructions.md', '.cursor/rules/arena-boot.mdc',
                         'tools/build_system_map.py', 'tools/code_index.php',
                         'tests/test_system_map_static.py', 'tests/test_session_boot_static.py',
                         'tests/test_cache_pin_consistency_static.py', 'tests/test_food_orders_static.py',
                         'food-ticket-web/assets/food-order.css'}
            assert addressed <= set(manifest['files'])
            assert z.read('files/food-ticket-web/assets/food-order.css') == z.read('files/assets/food-order.css')
            for path in ('.github/copilot-instructions.md', '.cursor/rules/arena-boot.mdc'):
                text = z.read('files/'+path).decode()
                assert all(x in text for x in ('AGENTS.md', 'python3 tools/session-boot.py', 'به‌روز شو', 'بوت کن'))
            allowed |= addressed
        if manifest.get('agent_transport_settings') is True:
            assert manifest['revision'] == 'complete-hwi-r16'
            allowed |= {
                'modules/hardware-inventory/DomainIntegration.php', 'modules/hardware-inventory/Page.php',
                'modules/hardware-inventory/Views.php', 'modules/hardware-inventory/CollectorAccess.php',
                'tools/hardware-inventory/Prepare-Agent.php', 'tools/hardware-inventory/Test-InventoryReadiness.php',
                'tests/test_hwi_agent_transport_settings_static.py', 'tests/test_hwi_agent_transport_runtime.php',
                'tests/fixtures/hwi-agent-transport-test-ca.pem',
            }
        required = allowed.copy()
        if manifest['revision'] == 'complete-hwi-r16':
            required -= addressed & {p for p in addressed if prior['sha256'].get(p) == manifest['sha256'][p]}
        prefix = 'modules/hardware-inventory/agent/publish/win-x64/'
        agent = json.loads(z.read('files/'+prefix+'agent-manifest.json'))
        exe = z.read('files/'+prefix+'HardwareInventory.Agent.exe')
        assert agent['exe_sha256'] == digest(exe)
        assert agent['version'] == manifest['version'] and agent['runtime'] == 'win-x64'
        assert agent['dotnet_sdk'].startswith('10.0.')
        assert agent['exe_sha256'].encode() in z.read('files/Install-Inventory.ps1')
        if manifest.get('agent_provenance') == 'rebuilt-sdk10':
            allowed |= {'Install-Inventory.ps1'} | {prefix+p for p in ('agent-manifest.json','HardwareInventory.Agent.exe','appsettings.json')}
            for item in agent['files']:
                data = z.read('files/'+prefix+item['name'])
                assert (len(data), digest(data)) == (item['bytes'], item['sha256'])
        else:
            assert manifest.get('agent_provenance', 'reused-r12') == 'reused-r12'
        assert required <= changed <= allowed, (required - changed, changed - allowed)
        for p, expected in manifest['sha256'].items():
            assert digest(z.read('files/'+p)) == expected, p
        scope = 'approved R16 changes only' if manifest['revision'] == 'complete-hwi-r16' else 'unchanged non-HWI payload'
        print(f'PASS: {len(manifest["files"])} payload hashes, {scope}, Agent hash and provenance checked, and {len(manifest["migrations"])} migrations')


if __name__ == '__main__':
    default = ROOT / 'downloads/ticket-update-1.63.13-complete-hwi-r16.zip'
    package = Path(sys.argv[1] if len(sys.argv) > 1 else os.environ.get('HWI_RELEASE_ZIP', default))
    with zipfile.ZipFile(package) as z:
        revision = json.loads(z.read('manifest.json'))['revision']
    if revision in {'complete-hwi-r12-followup', 'complete-hwi-r13', 'complete-hwi-r14', 'complete-hwi-r15', 'complete-hwi-r16'}:
        verify_followup(package, Path(os.environ.get('HWI_BASELINE_R12_ZIP', package.with_name('ticket-update-1.63.13-complete-hwi-r12.zip'))))
    else:
        from verify_hwi_r8 import verify
        verify(package)
