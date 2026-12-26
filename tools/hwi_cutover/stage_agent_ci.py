#!/usr/bin/env python3
"""Stage pinned Windows Agent sources for CI; never extract or reuse old EXEs."""
from pathlib import Path
import sys
import zipfile

from prepare_complete_hwi_r12 import PREFIX, prepare, replace_once

archive, root = map(Path, sys.argv[1:])
changes = prepare(archive, root / 'source-fixes')
agent = PREFIX + 'agent/'
smoke = 'tests/hardware-inventory-agent-smoke/'
with zipfile.ZipFile(archive) as z:
    for name in z.namelist():
        if not name.startswith('files/'):
            continue
        relative = name.removeprefix('files/')
        if not (relative.startswith(agent + 'HardwareInventory.Agent/') or relative == agent + 'build-agent.ps1'
                or relative.startswith(smoke) and relative.endswith(('.csproj', '.cs'))):
            continue
        target = root / relative
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_bytes(changes[relative].encode() if relative in changes else z.read(name))
    for filename in ['THIRD-PARTY-NOTICES.md', 'README-FA.md']:
        (root / (PREFIX + filename)).write_text(changes[PREFIX + filename], encoding='utf-8')
project = root / smoke / 'Hwi.Agent.Smoke.csproj'
anchor = '    <Compile Include="../../modules/hardware-inventory/agent/HardwareInventory.Agent/InventoryCollector.cs" Link="InventoryCollector.cs" />'
new = '\n'.join(f'    <Compile Include="../../{agent}HardwareInventory.Agent/{name}.cs" Link="{name}.cs" />'
                for name in ['DiskInventory', 'InventoryEnrichment'])
project.write_text(replace_once(project.read_text(encoding='utf-8'), anchor, anchor + '\n' + new), encoding='utf-8')
