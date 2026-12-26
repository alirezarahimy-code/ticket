#!/usr/bin/env python3
"""Repack a pinned, verified R12 with PHP/docs/test fixes; retain its Agent bytes."""
import json
from pathlib import Path
import re
import sys
import zipfile

from build_complete_hwi_r12 import PREFIX, PUBLISH, EXE, sha
from prepare_complete_hwi_r12 import replace_once

ROOT = Path(__file__).resolve().parents[2]
BASE = 'f52c94e0ef40a9d3d466e2feb795cbec9bdc14b0f5338f0530e2183a685a1be6'
NAME = 'ticket-update-1.63.13-complete-hwi-r12-followup.zip'
TESTS = ['test_hwi_collector_security_static.py', 'test_hwi_tab_routing_static.py',
         'test_hardware_inventory_entry_points_static.py', 'test_hwi_release_r3_static.py',
         'test_release_1_63_13_hardware_inventory_cumulative.py']
SMOKE = 'tests/hardware-inventory-agent-smoke/'


def build(base, out, stage):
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
    def patch(path, old, new):
        files[path] = replace_once(files[path].decode(), old, new).encode()
    patch(PREFIX+'Handover.php', '''            . '<td><a class="button secondary" target="_blank" rel="noopener" href="hardware-inventory.php?view=handover&amp;print=' . (int) $form['id'] . '">چاپ مجدد</a></td></tr>';''', '''            . '<td>' . ($canManage ? '<a class="button secondary" target="_blank" rel="noopener" href="hardware-inventory.php?view=handover&amp;print=' . (int) $form['id'] . '">چاپ مجدد</a>' : '—') . '</td></tr>';''')
    patch(PREFIX+'README-FA.md', 'پیاده‌سازی این ماژول مستقل و تازه‌نویسی شده است؛ از این پروژه‌ها فقط برای مقایسهٔ قابلیت‌ها و الگوهای معماری استفاده شده و کد آن‌ها در این شاخه کپی یا vendored نشده است:', 'پیاده‌سازی ماژول مستقل است، به‌جز بخش‌های مشتق‌شده‌ای که در `THIRD-PARTY-NOTICES.md` مشخص شده‌اند. سایر پروژه‌های زیر مراجع مقایسهٔ قابلیت‌ها و معماری‌اند:')
    patch(PREFIX+'README-FA.md', 'فایل مجوز Agent وابستگی‌های ثالث همراه را جداگانه مشمول مجوزهای خودشان می‌داند.', 'وابستگی‌های ثالث همراه این Agent تابع مجوزهای جداگانهٔ خود هستند.')
    patch('00-INSTALL-1.63.13-FA.txt', 'Hardware Inventory 1.63.13 R8', 'Hardware Inventory 1.63.13 — بازبینی تکمیلی R12')
    files['00-READ-ME-FIRST-1.63.13-FA.txt'] = ('۱٫۶۳٫۱۳ — بازبینی تکمیلی R12\nوضعیت: STAGING_CANDIDATE؛ نصب روی شبکهٔ اصلی تأیید نشده است.\n'
        'این بسته همان Agent ویندوز x64 ساخته‌شده با SDK 10 را بدون تغییر باینری همراه دارد. امضای Authenticode ندارد.\n'
        'نمایش چاپ مجدد محدود به مدیر ماژول است. SQL جدید ندارد. راهنمای 00-INSTALL-1.63.13-FA.txt را بخوانید.\n').encode()
    for test in TESTS:
        files['tests/' + test] = (ROOT / 'tests' / test).read_bytes()
    files[SMOKE + 'RedirectSmoke.cs'] = (ROOT / SMOKE / 'RedirectSmoke.cs').read_bytes()
    # Exercise the exact production handler expression without rebuilding the released executable.
    production = files[PREFIX+'agent/HardwareInventory.Agent/Program.cs'].decode()
    expr = re.search(r'ConfigurePrimaryHttpMessageHandler\(\(\) => (new HttpClientHandler \{ AllowAutoRedirect = false \})\);', production)
    if not expr:
        raise ValueError('Production redirect policy not found')
    patch(SMOKE+'Program.cs', 'SQLitePCL.Batteries_V2.Init();', f'SQLitePCL.Batteries_V2.Init();\nawait RedirectSmoke.RunAsync({expr[1]});')
    proj = SMOKE + 'Hwi.Agent.Smoke.csproj'
    anchor = '    <Compile Include="../../modules/hardware-inventory/agent/HardwareInventory.Agent/InventoryCollector.cs" Link="InventoryCollector.cs" />'
    patch(proj, anchor, anchor + '\n' + '\n'.join(f'    <Compile Include="../../{PREFIX}agent/HardwareInventory.Agent/{n}.cs" Link="{n}.cs" />' for n in ('DiskInventory','InventoryEnrichment')))
    manifest.update(name=NAME[:-4], revision='complete-hwi-r12-followup', release_status='STAGING_CANDIDATE',
                    title='به‌روزرسانی تجمیعی ۱٫۶۳٫۱۳ — بازبینی تکمیلی HWI R12',
                    files=sorted(files), sha256={p: sha(v) for p,v in files.items()})
    stage = Path(stage)
    for p, data in files.items():
        file = stage / p
        file.parent.mkdir(parents=True, exist_ok=True)
        file.write_bytes(data)
    path = Path(out) / NAME
    with zipfile.ZipFile(path, 'w') as z:
        entries = {'manifest.json':json.dumps(manifest, ensure_ascii=False, indent=2).encode(), **{'files/'+p:v for p,v in files.items()}, **{'migrations/'+p:v for p,v in sql.items()}}
        for p,v in sorted(entries.items()):
            z.writestr(zipfile.ZipInfo(p,(2026,12,6,0,0,0)), v, compress_type=zipfile.ZIP_DEFLATED, compresslevel=6)
    path.with_suffix('.zip.sha256').write_text(f'{sha(path.read_bytes())}  {NAME}\n', encoding='ascii')
    print(f'{len(files)} files, Agent unchanged: {agent["exe_sha256"]}')


if __name__ == '__main__':
    build(*sys.argv[1:])
