#!/usr/bin/env python3
"""Build HWI R16 from pinned Complete R12, optionally with a Windows SDK 10 publish."""
import argparse
import hashlib
import json
from pathlib import Path
import re
import tempfile
import zipfile

ROOT = Path(__file__).resolve().parents[1]
PREFIX = 'modules/hardware-inventory/'
PUBLISH = PREFIX + 'agent/publish/win-x64/'
EXE = 'HardwareInventory.Agent.exe'


def sha(data):
    return hashlib.sha256(data).hexdigest()


def replace_once(text, old, new):
    if text.count(old) != 1:
        raise ValueError(f'Unexpected patch anchor: {old[:80]}')
    return text.replace(old, new, 1)

BASE = 'f52c94e0ef40a9d3d466e2feb795cbec9bdc14b0f5338f0530e2183a685a1be6'
REVISION = 'r16'
NAME = f'ticket-update-1.63.13-complete-hwi-{REVISION}.zip'
STATUS = 'STAGING_CANDIDATE'
TESTS = ['test_hwi_collector_security_static.py', 'test_hwi_tab_routing_static.py',
         'test_hardware_inventory_entry_points_static.py', 'test_hwi_release_r3_static.py',
         'test_hwi_one_line_collector_static.py',
         'test_release_1_63_13_hardware_inventory_cumulative.py']
SMOKE = 'tests/hardware-inventory-agent-smoke/'


def build(base, out, stage, agent_publish=None):
    if sha(Path(base).read_bytes()) != BASE:
        raise ValueError('Expected original verified R12 ZIP')
    with zipfile.ZipFile(base) as z:
        manifest = json.loads(z.read('manifest.json'))
        files = {p: z.read('files/' + p) for p in manifest['files']}
        sql = {p: z.read('migrations/' + p) for p in manifest['migrations']}
    if manifest['sha256'] != {p: sha(v) for p, v in files.items()}:
        raise ValueError('Baseline payload mismatch')
    agent = json.loads(files[PUBLISH + 'agent-manifest.json'])
    if sha(files[PUBLISH + EXE]) != agent['exe_sha256'] or not agent['dotnet_sdk'].startswith('10.0.'):
        raise ValueError('Baseline Agent provenance or hash mismatch')
    source = 'reused-r12'
    if agent_publish is not None:
        directory = Path(agent_publish)
        payloads = {p.name: p.read_bytes() for p in directory.iterdir() if p.is_file()}
        if set(payloads) != {EXE, 'appsettings.json', 'agent-manifest.json'}:
            raise ValueError('Unexpected Windows publish payload')
        new = json.loads(payloads['agent-manifest.json'])
        if (not re.fullmatch(r'10\.0\.\d+', new['dotnet_sdk']) or new['version'] != '1.63.13'
                or new['runtime'] != 'win-x64' or not new['built_at']
                or len(payloads[EXE]) < 20 * 1024 * 1024 or not payloads[EXE].startswith(b'MZ') or sha(payloads[EXE]) != new['exe_sha256']):
            raise ValueError('Invalid Windows SDK 10 publish')
        entries = {item['name']: (item['sha256'], item['bytes']) for item in new['files']}
        if entries != {name: (sha(payloads[name]), len(payloads[name])) for name in (EXE, 'appsettings.json')}:
            raise ValueError('Windows publish manifest mismatch')
        files['Install-Inventory.ps1'] = replace_once(files['Install-Inventory.ps1'], agent['exe_sha256'].encode(), new['exe_sha256'].encode())
        files.update({PUBLISH + p: data for p, data in payloads.items()})
        agent = new
        source = 'rebuilt-sdk10'
    agent_note = ('این بسته شامل Agent ویندوز x64 است که از کد منبع با SDK 10 بازساخته شده؛ همان خروجی تأییدشده بدون تغییر باینری بسته‌بندی شده است.' if source == 'rebuilt-sdk10' else
                  'باینری تأییدشدهٔ Agent ویندوز x64 از R12 بدون ساخت مجدد استفاده شده است.')
    def patch(path, old, new):
        files[path] = replace_once(files[path].decode(), old, new).encode()
    patch(PREFIX+'Handover.php', '''            . '<td><a class="button secondary" target="_blank" rel="noopener" href="hardware-inventory.php?view=handover&amp;print=' . (int) $form['id'] . '">چاپ مجدد</a></td></tr>';''', '''            . '<td>' . ($canManage ? '<a class="button secondary" target="_blank" rel="noopener" href="hardware-inventory.php?view=handover&amp;print=' . (int) $form['id'] . '">چاپ مجدد</a>' : '—') . '</td></tr>';''')
    patch(PREFIX+'README-FA.md', 'پیاده‌سازی این ماژول مستقل و تازه‌نویسی شده است؛ از این پروژه‌ها فقط برای مقایسهٔ قابلیت‌ها و الگوهای معماری استفاده شده و کد آن‌ها در این شاخه کپی یا vendored نشده است:', 'پیاده‌سازی ماژول مستقل است، به‌جز بخش‌های مشتق‌شده‌ای که در `THIRD-PARTY-NOTICES.md` مشخص شده‌اند. سایر پروژه‌های زیر مراجع مقایسهٔ قابلیت‌ها و معماری‌اند:')
    patch(PREFIX+'README-FA.md', 'فایل مجوز Agent وابستگی‌های ثالث همراه را جداگانه مشمول مجوزهای خودشان می‌داند.', 'وابستگی‌های ثالث همراه این Agent تابع مجوزهای جداگانهٔ خود هستند.')
    patch('00-INSTALL-1.63.13-FA.txt', 'Hardware Inventory 1.63.13 R8', 'Hardware Inventory 1.63.13 — بازبینی R16')
    files['00-READ-ME-FIRST-1.63.13-FA.txt'] = (f'۱٫۶۳٫۱۳ — بازبینی {REVISION.upper()}\nوضعیت: {STATUS}؛ تأیید کامل انتشار انجام نشده است.\n'
        f'{agent_note} امضای Authenticode ندارد.\n'
        'نشانی API، میزبان و گواهی ریشه را در تنظیمات و امنیت ← Agent، HTTPS و گواهی مدیریت کنید.\n'
        'نمایش چاپ مجدد محدود به مدیر ماژول است. SQL جدید ندارد. راهنمای 00-INSTALL-1.63.13-FA.txt را بخوانید.\n').encode()
    for test in TESTS:
        files['tests/' + test] = (ROOT / 'tests' / test).read_bytes()
    files[SMOKE + 'RedirectSmoke.cs'] = (ROOT / SMOKE / 'RedirectSmoke.cs').read_bytes()
    history = 'docs/hardware-inventory/history/build-release-1.63.13-r6.py.txt'
    files[history] = (ROOT / history).read_bytes()
    for path in (
        '.github/copilot-instructions.md', '.cursor/rules/arena-boot.mdc',
        'tools/build_system_map.py', 'tools/code_index.php',
        'tests/test_system_map_static.py', 'tests/test_session_boot_static.py',
        'tests/test_cache_pin_consistency_static.py', 'tests/test_food_orders_static.py',
        'food-ticket-web/assets/food-order.css',
        'modules/hardware-inventory/DomainIntegration.php', 'modules/hardware-inventory/Page.php',
        'modules/hardware-inventory/Views.php', 'modules/hardware-inventory/CollectorAccess.php',
        'tools/hardware-inventory/Prepare-Agent.php', 'tools/hardware-inventory/Test-InventoryReadiness.php',
        'tests/test_hwi_agent_transport_settings_static.py', 'tests/test_hwi_agent_transport_runtime.php',
        'tests/fixtures/hwi-agent-transport-test-ca.pem',
    ):
        files[path] = (ROOT / path).read_bytes()
    if files['food-ticket-web/assets/food-order.css'] != files['assets/food-order.css']:
        raise ValueError('Food order CSS mirror differs from package stylesheet')
    files['tools/build_release_1_63_13.py'] = Path(__file__).read_bytes()
    # Exercise the exact production handler policy in the smoke project.
    production = files[PREFIX+'agent/HardwareInventory.Agent/Program.cs'].decode()
    expr = re.search(r'ConfigurePrimaryHttpMessageHandler\(\(\) => (new HttpClientHandler \{ AllowAutoRedirect = false \})\);', production)
    if not expr:
        raise ValueError('Production redirect policy not found')
    patch(SMOKE+'Program.cs', 'SQLitePCL.Batteries_V2.Init();', f'SQLitePCL.Batteries_V2.Init();\nawait RedirectSmoke.RunAsync({expr[1]});')
    proj = SMOKE + 'Hwi.Agent.Smoke.csproj'
    anchor = '    <Compile Include="../../modules/hardware-inventory/agent/HardwareInventory.Agent/InventoryCollector.cs" Link="InventoryCollector.cs" />'
    patch(proj, anchor, anchor + '\n' + '\n'.join(f'    <Compile Include="../../{PREFIX}agent/HardwareInventory.Agent/{n}.cs" Link="{n}.cs" />' for n in ('DiskInventory','InventoryEnrichment')))
    manifest.update(name=NAME[:-4], revision=f'complete-hwi-{REVISION}', release_status=STATUS,
                    description=(f'Complete HWI {REVISION.upper()}; ' + ('includes the Windows x64 Agent rebuilt from source with .NET SDK 10 (no Authenticode signature).' if source == 'rebuilt-sdk10' else 'includes the verified R12 Windows x64 Agent without rebuilding it (no Authenticode signature).') + ' Admin settings for Agent HTTPS endpoint, host and root CA; Windows path/encoding and system-map fixes. No new migrations.'),
                    agent_provenance=source, agent_transport_settings=True,
                    title='به‌روزرسانی تجمیعی ۱٫۶۳٫۱۳ — بازبینی HWI R16',
                    files=sorted(files), sha256={p: sha(v) for p,v in files.items()})
    stage = Path(stage)
    for p, data in files.items():
        file = stage / p
        file.parent.mkdir(parents=True, exist_ok=True)
        file.write_bytes(data)
    path = Path(out) / NAME
    path.parent.mkdir(parents=True, exist_ok=True)
    with tempfile.TemporaryDirectory(dir=path.parent) as tmp:
        provisional = Path(tmp) / NAME
        write_zip(provisional, manifest, files, sql)
        with zipfile.ZipFile(provisional) as z:
            if z.testzip() is not None or any(sha(z.read('files/'+p)) != h for p,h in manifest['sha256'].items()):
                raise ValueError('ZIP failed integrity checks')
            if any(z.read('migrations/'+p) != z.read('files/migrations/'+p) for p in sql):
                raise ValueError('Migration parity failed')
        provisional.replace(path)
    path.with_suffix('.zip.sha256').write_text(f'{sha(path.read_bytes())}  {NAME}\n', encoding='ascii')
    print(f'{len(files)} files; Agent {source}: {agent["exe_sha256"]}; SDK {agent["dotnet_sdk"]}')


def write_zip(path, manifest, files, sql):
    with zipfile.ZipFile(path, 'w') as z:
        entries = {'manifest.json':json.dumps(manifest, ensure_ascii=False, indent=2).encode(), **{'files/'+p:v for p,v in files.items()}, **{'migrations/'+p:v for p,v in sql.items()}}
        for p,v in sorted(entries.items()):
            z.writestr(zipfile.ZipInfo(p,(2026,12,6,0,0,0)), v, compress_type=zipfile.ZIP_DEFLATED, compresslevel=6)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('base', nargs='?', default=ROOT / 'downloads/ticket-update-1.63.13-complete-hwi-r12.zip')
    parser.add_argument('output', nargs='?', default=ROOT / 'downloads')
    parser.add_argument('stage', type=Path)
    parser.add_argument('--agent-publish', type=Path)
    args = parser.parse_args()
    build(args.base, args.output, args.stage, args.agent_publish)


if __name__ == '__main__':
    main()
