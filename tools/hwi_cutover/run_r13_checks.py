#!/usr/bin/env python3
"""Record actual command output and exit status, without stopping at first failure."""
import os
from pathlib import Path
import subprocess
import sys

root = Path.cwd()
app = root / 'r13-overlay/ticket'
zip_path = root / 'downloads/ticket-update-1.63.13-complete-hwi-r16.zip'
report = root / 'docs/releases/HWI-R16-transport-checks.txt'
report.parent.mkdir(parents=True, exist_ok=True)
failed = []


def run(command, cwd=root, env=None):
    header = f'\n$ {subprocess.list2cmdline(command)}\nworking directory: {cwd.relative_to(root)}\n'
    try:
        result = subprocess.run(command, cwd=cwd, env=env, capture_output=True, encoding='utf-8', errors='replace')
        output = result.stdout + result.stderr
        code = result.returncode
    except OSError as error:
        output, code = str(error), 127
    text = f'{header}{output}\nexit={code}\n'
    print(text, end='')
    with report.open('a', encoding='utf-8') as f:
        f.write(text)
    if code:
        failed.append(command)
    return code


required = [run(['php', 'tests/test_hwi_release_package.php', str(zip_path)], app),
            run([sys.executable, 'tests/test_release_1_63_13_hardware_inventory_cumulative.py', str(zip_path)]),
            run([sys.executable, 'tests/test_release_1_63_12_cumulative_non_hwi.py'])]
paths = set((app/'tests').glob('test_hwi_*.py')) | set((app/'tests').glob('test_hardware_inventory_*.py'))
for p in sorted(paths):
    runner = ['-m', 'pytest', '-q'] if p.name == 'test_hwi_domain_integration_static.py' else []
    required.append(run([sys.executable, *runner, str(p.relative_to(app))], app))
run([sys.executable, 'tests/test_food_orders_static.py'], app)
required.append(run(['php', 'tests/test_hwi_agent_transport_runtime.php'], app))
for name in ('modules/hardware-inventory/DomainIntegration.php', 'modules/hardware-inventory/Page.php',
             'modules/hardware-inventory/Views.php', 'modules/hardware-inventory/CollectorAccess.php',
             'tools/hardware-inventory/Prepare-Agent.php', 'tools/hardware-inventory/Test-InventoryReadiness.php'):
    required.append(run(['php', '-l', name], app))
required.append(run(['php', '-l', 'tools/code_index.php'], app))
run(['php', 'tools/hardware-inventory/Test-InventoryReadiness.php'], app)
if not (app / 'config.php').is_file():
    with report.open('a', encoding='utf-8') as f:
        f.write('NOT VERIFIED: no configured installation; bootstrap exits before emitting readiness checks.\n')
run(['powershell', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', 'tools/hardware-inventory/Test-PowerShellFiles.ps1'], app)
required.append(run(['php', '-l', 'modules/hardware-inventory/Handover.php'], app))
print(f'Command failures: {len(failed)}; mandatory package command failures: {sum(bool(x) for x in required)}')
raise SystemExit(int(any(required)))
