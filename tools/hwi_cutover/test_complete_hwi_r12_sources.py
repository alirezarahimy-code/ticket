#!/usr/bin/env python3
"""Static source checks only; not a substitute for Agent and PHP runtime suites."""
from pathlib import Path
import sys
import tempfile
import zipfile

from prepare_complete_hwi_r12 import PREFIX, prepare

with tempfile.TemporaryDirectory() as tmp, zipfile.ZipFile(sys.argv[1]) as z:
    changed = prepare(sys.argv[1], Path(tmp) / 'sources')
    def original(path):
        return z.read('files/' + PREFIX + path).decode()

    program = changed[PREFIX + 'agent/HardwareInventory.Agent/Program.cs']
    assert 'ConfigurePrimaryHttpMessageHandler(() => new HttpClientHandler { AllowAutoRedirect = false })' in program
    assert not any(p.endswith(('.exe', '.csproj', 'agent-manifest.json')) for p in changed)
    print('PASS typed Agent client disables redirects; target framework and artifacts unchanged')

    handover = changed[PREFIX + 'Handover.php']
    start = 'function hwi_view_handover('
    assert handover.split(start, 1)[0] == original('Handover.php').split(start, 1)[0]
    assert '1062' in handover
    block = handover.split(". ($canManage\n                ? $input('recipient_personnel_number'", 1)[1].split("\n                : '')", 1)[0]
    assert "$input('recipient_phone'" in block
    page = original('Page.php')
    assert "if ($hwiAction === 'save_handover') {\n            require_permission('hardware_inventory.manage');" in page
    assert "require_permission('hardware_inventory.manage');\n        $handoverRow" in page
    print('PASS personnel fields gated; existing save/print authorization and duplicate handling retained')

    assert 'function hwi_save_inbox_policy(' in original('Ingest.php')
    assert 'hwi_save_inbox_policy(' in page
    assert 'function hwi_is_https()' in page and 'HWI_TRUSTED_PROXY_IPS' in page
    assert 'function hwi_retired_destination(' in original('LegacyRoutes.php')
    assert "'special' => 'hardware_inventory'" in z.read('files/global-search.php').decode()
    print('PASS packaged Inbox, proxy, legacy-route and search entry points are in their current locations')

    assert 'GLPI Agent' in changed[PREFIX + 'README-FA.md']
    assert 'DiskInventory.cs' in changed[PREFIX + 'THIRD-PARTY-NOTICES.md']
    assert '00-READ-ME-FIRST-1.63.13-FA.txt' in changed
    print('PASS licensing references and source-status guide')
