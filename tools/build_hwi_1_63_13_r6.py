#!/usr/bin/env python3
"""R6 documentation and validation refresh, built from pinned R5 and r25 fresh."""
import argparse
from hashlib import sha256
from io import BytesIO
import json
from pathlib import Path
import re
import subprocess
import tempfile
from zipfile import ZipFile, ZipInfo, ZIP_DEFLATED

ROOT=Path(__file__).resolve().parents[1]
DL=ROOT/'downloads'
NAME='ticket-update-1.63.13-hardware-inventory-r25-cutover-r6-20261206.zip'
REPORT='CHANGE-REPORT-FA-1.63.13-hwi-r25-cutover-r6.md'
H='modules/hardware-inventory/'
WF='.github/workflows/hardware-inventory-agent-release.yml'


def pinned(path, digest):
    data=path.read_bytes()
    assert sha256(data).hexdigest()==digest, path
    return ZipFile(BytesIO(data))


def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--php',default='php',help='CLI path (native PHP or php-wasm-cli)')
    args=parser.parse_args()
    z=pinned(DL/NAME.replace('cutover-r6','cutover-r5'),'74aae8178dfd7f9669911dd2913c776dfdd7fa3f83601532b6e230ed0c6dadd3')
    base=pinned(DL/'ticket-full-1.63.12-r25-fresh-install-20261206.zip','3f6cb8573048ed138e829b4566391c9fb8e95b9ac6ca14f015deb5c3506dceff')
    m=json.loads(z.read('manifest.json'))
    f={p:z.read('files/'+p) for p in m['files']}
    assert all(sha256(v).hexdigest()==m['sha256'][p] for p,v in f.items())
    sql={p:z.read('migrations/'+p) for p in m['migrations']}
    def get(p): return f[p].decode('utf-8-sig').replace('\r\n','\n')
    def put(p,s): f[p]=s.encode()
    def change(p,old,new):
        s=get(p)
        assert s.count(old)==1,(p,old,s.count(old))
        put(p,s.replace(old,new,1))
    p='tests/test_hardware_inventory_extraction_static.py'
    change(p,'check("hwi_cache_dir" in read(ROOT / "modules/hardware-inventory/Views.php"),\n      "software aggregate still caches in the system temp directory")','views = read(ROOT / "modules/hardware-inventory/Views.php")\ncheck("hwi_cache_dir" not in views and "foreach (hwi_latest_snapshots($pdo)" in views,\n      "software aggregate must read current snapshots without a cross-request cache")')
    change(p,'check("legacyHardwareInventoryPage" in index_src and "hardware-inventory.php" in index_src,','bridge_src = read(ROOT / "modules/hardware-inventory/LegacyRoutes.php")\ncheck("hwi_redirect_retired_route();" in index_src and "function hwi_retired_destination" in bridge_src\n      and "hardware-inventory.php" in bridge_src,')
    p='tests/test_hardware_inventory_contract.php'
    s=get(p); old=next(l for l in s.splitlines() if "unauthenticated API attempts are IP-rate-limited" in l)
    new='''$ipCharge = strpos($api, 'hwi_count_ip_attempt($pdo, hwi_client_ip())');
$bodyRead = strpos($api, "file_get_contents('php://input')");
$agentLookup = strpos($api, 'SELECT id,token_hash,is_enabled FROM hardware_inventory_agents');
$check('unauthenticated API attempts are IP-rate-limited before body parsing and Agent lookup',
    $ipCharge !== false && $bodyRead !== false && $agentLookup !== false
    && $ipCharge < $bodyRead && $bodyRead < $agentLookup && str_contains($api, 'agent_ip_rate_limited'));'''
    change(p,old,new)
    old=next(l for l in get(p).splitlines() if "current Agent release workflow supports" in l)
    change(p,old,"$check('current workflow verifies the immutable updater without publishing', str_contains($agentWorkflow, 'workflow_dispatch:') && str_contains($agentWorkflow, 'verify_hwi_r6.py') && !str_contains($agentWorkflow, 'gh release') && !str_contains($agentWorkflow, 'dotnet publish'));" )
    old=next(l for l in get(p).splitlines() if "release acceptance runbook exists" in l)
    change(p,old,old.replace("'# Hardware Inventory 1.63.13'", "'[تاریخی] Hardware Inventory 1.63.13'"))
    # Preserve historical evidence without shipping an active legacy publisher.
    archive='docs/hardware-inventory/history/'
    f[archive+'hardware-inventory-agent-release-r6.yml.txt']=f[WF]
    f[archive+'test_release_1_63_13_hardware_inventory_cumulative.py.txt']=f['tests/test_release_1_63_13_hardware_inventory_cumulative.py']
    f[WF]=(ROOT/WF).read_bytes()
    f['tools/hwi_cutover/verify_hwi_r6.py']=(ROOT/'tools/hwi_cutover/verify_hwi_r6.py').read_bytes()
    p='tools/build_release_1_63_13.py'
    change(p,'    args = parser.parse_args()', '''    parser.add_argument("--historical-r6", action="store_true", help="explicitly rebuild the old Agent r6 package from its original source")
    args = parser.parse_args()
    if not args.historical_r6:
        parser.error("Historical Agent r6 only; for the r25-compatible updater use build_hwi_1_63_13_r6.py in the release repository.")''')
    p='tests/test_hwi_one_line_collector_static.py'
    change(p,'WORKFLOW = ROOT / ".github/workflows/hardware-inventory-agent-release.yml"','WORKFLOW = ROOT / "docs/hardware-inventory/history/hardware-inventory-agent-release-r6.yml.txt"  # historical Agent publisher contract')
    put('tests/test_release_1_63_13_hardware_inventory_cumulative.py','''#!/usr/bin/env python3
"""Verify current updater; old Agent r6 assertions are preserved in docs/history."""
import os
from pathlib import Path
import sys

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "tools/hwi_cutover"))
from verify_hwi_r6 import verify

if __name__ == "__main__":
    default = ROOT / "downloads" / "'''+NAME+'''"
    verify(Path(sys.argv[1] if len(sys.argv) > 1 else os.environ.get("HWI_RELEASE_ZIP", default)))
''')
    p=H+'README-FA.md'; s=get(p)
    s=s.replace('- api/hardware-inventory.php:', '- migrations/048؛ وابستگی مجوز مشاهده، 049؛ جست‌وجوی `search_text`، 050؛ فرم تحویل، 052؛ جدول‌های سوئیچ و نگاشت MAC به پورت.\n- `RateLimit.php`: ثبت مستقل سهمیهٔ آی‌پی پیش از خواندن بدنهٔ API.\n- api/hardware-inventory.php:',1)
    rule='فقط مهاجرت‌های ثبت‌نشده از میان 043 تا 050 و 052 اجرا می‌شوند. نصب تمیز پایهٔ `1.63.12-r25` این مهاجرت‌های ماژول را ندارد.'
    lines=s.splitlines()
    for i,l in enumerate(lines):
        if l.startswith('2. برای ارتقا از'): lines[i]='2. از بخش به‌روزرسانی سامانه، ZIP سازگار با `1.63.12-r25` را نصب کنید. '+rule+' SQL را دستی اجرا نکنید.'
        elif '043 تا 047' in l and ('ارتقا' in l or 'ارتقای' in l): lines[i]='- '+rule
        elif 'جست‌وجوی payload از FULLTEXT' in l: lines[i]='- فهرست دستگاه‌ها صفحه‌بندی دارد و جست‌وجوی برداشت از ستون `search_text` استفاده می‌کند که مهاجرت 049 آن را آماده می‌کند.'
        elif l.startswith('- **کش:**'): lines[i]='- **موجودی نرم‌افزار:** آمار از آخرین برداشت‌ها در هر نمایش محاسبه می‌شود؛ کش مشترک ندارد.'
        elif l.startswith('- **بارگذاری تنبل:**'): lines[i]='- **ورودی مستقل:** `hardware-inventory.php`؛ مسیر قدیمی صرفاً به آن هدایت می‌شود.'
    put(p,'\n'.join(lines)+'\n')
    change('docs/HARDWARE-INVENTORY-1.63.13-LOCAL-COLLECTOR-FA.md','آمار تا ۱۵ دقیقه در حافظهٔ موقت می‌ماند و با هر برداشت جدید خودکار تازه می‌شود.','آمار در هر بار نمایش از آخرین برداشت‌های موجود محاسبه می‌شود و کش ۱۵ دقیقه‌ای ندارد.')
    for p in ['docs/HARDWARE-INVENTORY-1.63.13-RELEASE-FA.md','docs/hardware-inventory/RELEASE-ACCEPTANCE-1.63.13-FA.md']:
        s=get(p)
        s=re.sub(r'(?m)^(#{1,6}\s+)(?!\[تاریخی\])',r'\1[تاریخی] ',s)
        s=s.replace('r25.** برای', 'r25.** بخش‌های زیر عمداً متن تاریخی‌اند و معیار نصب بستهٔ جاری نیستند. برای').replace('cutover-r5.md','cutover-r6.md')
        put(p,s)
    change('README.md','(R5)،','(R6)،')
    change('README.md','cutover-r5.md','cutover-r6.md')
    change('lib/release-notes.php','r25-cutover-r5','r25-cutover-r6')
    status='\n> **دامنهٔ این نصب:** ماژول مستقل Hardware Inventory نسخهٔ `1.63.13` است (R6 روی پایهٔ `1.63.12-r25`). «نسخهٔ کامل تأییدشده» در متن زیر به بستهٔ پایه اشاره دارد؛ این ZIP به معنی انتشار نسخهٔ کامل جدید یا ادغام در main نیست.\n'
    for p in ('AGENTS.md','docs/SYSTEM-MAP-FA.md','docs/HANDOFF-FA.md','docs/SESSION-BOOT-FA.md','docs/DOWNLOAD-PUBLISHING-POLICY-FA.md','downloads/RELEASE-DOWNLOAD-POLICY-fa.md'):
        if p not in f:
            try: f[p]=base.read('ticket/'+p)
            except KeyError:
                assert p=='downloads/RELEASE-DOWNLOAD-POLICY-fa.md'
                f[p]=(ROOT/'tools/hwi_cutover/RELEASE-DOWNLOAD-POLICY-fa.md').read_bytes()
        s=get(p); at=s.index('\n')+1
        put(p,s[:at]+status+s[at:])
    p='docs/SYSTEM-MAP-FA.md'
    put(p,get(p)+'''\n## ماژول مستقل موجودی سخت‌افزار و نرم‌افزار\n\n- ورودی `hardware-inventory.php` و اتصال قدیمی در `modules/hardware-inventory/LegacyRoutes.php`.\n- دریافت برداشت: `api/hardware-inventory.php`؛ سهمیهٔ IP: `modules/hardware-inventory/RateLimit.php`.\n- نماها و شناسنامه: `modules/hardware-inventory/Views.php` و `Profile.php`؛ نگاشت سوئیچ: `SwitchSnmp.php`.\n- مهاجرت‌های ماژول: 043 تا 050 و 052. نقشهٔ ماشینی همراه بسته از نصب کامل r25 به‌علاوهٔ همین payload ساخته شده است.\n''')
    p='tools/build_system_map.py'
    if p not in f: f[p]=base.read('ticket/'+p)
    s=get(p); a=s.index('FEATURES:'); b=s.index('\n',a)
    put(p,s[:b]+'''\n    ("hardware-inventory;شناسنامه;سوئیچ", "ماژول مستقل موجودی سخت‌افزار", "hardware-inventory.php;api/hardware-inventory.php;modules/hardware-inventory/", "hardware_inventory_agents;hardware_inventory_snapshots;hardware_inventory_switch_links", "صفحات مستقل، ورود برداشت، شناسنامه و نگاشت سوئیچ"),'''+s[b:])
    # Installation maps do not claim to index the repository's historical download catalog.
    f['docs/system-map/INSTALLATION-SCOPE.json']=b'{"profile":"r25-hwi-installed-overlay","catalog_included":false}\n'
    for p in ('tests/test_system_map_static.py','tests/test_version_source_of_truth_static.py','tests/test_system_map_blocks.py'):
        if p not in f: f[p]=base.read('ticket/'+p)
    p='tests/test_system_map_static.py'
    s=get(p)
    s=s.replace('    paths = {row["path"] for row in files}', '    installed = (MAP / "INSTALLATION-SCOPE.json").is_file()\n    paths = {row["path"] for row in files}')
    s=s.replace('        ".github/workflows/ci.yml", "VERSION",', '        (".github/workflows/hardware-inventory-agent-release.yml" if installed else ".github/workflows/ci.yml"), "VERSION",')
    s=s.replace('    check(len(updates) >= 110, f"تعداد بستههای آپدیت کم است: {len(updates)}")', '    if not installed:\n        check(len(updates) >= 110, f"تعداد بستههای آپدیت کم است: {len(updates)}")\n    else:\n        for path in ("api/hardware-inventory.php", "modules/hardware-inventory/RateLimit.php", "modules/hardware-inventory/Views.php"):\n            check(path in paths, f"فایل ماژول در ایندکس نصب نیست: {path}")')
    put(p,s)
    p='tests/test_version_source_of_truth_static.py'; s=get(p)
    for name in ('test_repo_version_is_not_behind_the_newest_published_package','test_repo_matches_the_newest_package_of_the_current_version'):
        marker='    def '+name+'('
        s=s.replace(marker,'    @unittest.skipIf((ROOT / "docs/system-map/INSTALLATION-SCOPE.json").is_file() and not (ROOT / "downloads/index.html").is_file(), "repository download catalogue is not part of the installation")\n'+marker)
    put(p,s)
    p='tests/test_system_map_blocks.py'; s=get(p)
    marker='def _tracked_production_files() -> list[str]:\n'
    s=s.replace(marker, marker + '''    if (ROOT / "docs/system-map/INSTALLATION-SCOPE.json").is_file():
        extensions = {".php", ".js", ".css", ".sql", ".py"}
        return sorted(
            p.relative_to(ROOT).as_posix() for p in ROOT.rglob("*")
            if p.is_file() and p.suffix in extensions
            and not p.relative_to(ROOT).as_posix().startswith(EXCLUDED_PREFIXES)
        )
''')
    put(p,s)
    report=(DL/REPORT).read_bytes(); f['00-INSTALL-1.63.13-FA.txt']=report
    f['downloads/'+REPORT]=report
    del f['downloads/'+REPORT.replace('cutover-r6','cutover-r5')]
    # Generate maps from a clean, pinned installation overlay, never from the
    # Arena branch (which has other work and is not the installed product).
    map_names=['BLOCKS.json','TOPICS.json','REVIEW-MAP-FA.md','FILES.tsv','SYMBOLS.tsv','ROUTES.tsv','TABLES.tsv','UPDATES.tsv','FEATURES.tsv','summary.json']
    for p in map_names: f['docs/system-map/'+p]=b''
    p='tools/release-1.63.13-files.txt'
    put(p,'# Exact install payload. The disabled queue scripts are deliberately INCLUDED as compatibility replacements.\n'+'\n'.join(sorted(f))+'\n')
    with tempfile.TemporaryDirectory() as td:
        base.extractall(td); stage=Path(td)/'ticket'
        for p,v in f.items():
            target=stage/p; target.parent.mkdir(parents=True,exist_ok=True); target.write_bytes(v)
        paths=sorted(str(p.relative_to(stage)) for p in stage.rglob('*') if p.is_file() and p.suffix in {'.php','.js','.css','.sql','.py'} and p.relative_to(stage).parts[0] not in {'updates','downloads','vendor'})
        path_json=Path(td)/'paths.json'; path_json.write_text(json.dumps(paths))
        runner=Path(td)/'build-blocks.php'
        runner.write_text('''<?php
require $argv[1] . '/tools/code_index.php';
$paths = json_decode(file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR);
$out = ['generated_by'=>'tools/code_index.php','schema'=>1,'files'=>ci_build($paths,$argv[1])];
file_put_contents($argv[1].'/docs/system-map/BLOCKS.json',json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\\n");
''')
        subprocess.run([args.php,str(runner),str(stage),str(path_json)],cwd=stage,check=True)
        assert 'api/hardware-inventory.php' in {row['path'] for row in json.loads((stage/'docs/system-map/BLOCKS.json').read_bytes())['files']}
        for tool in ('topic_index.py','render_code_map.py','build_system_map.py'):
            subprocess.run(['python3','tools/'+tool],cwd=stage,check=True)
        subprocess.run(['python3','tools/build_system_map.py','--check'],cwd=stage,check=True)
        for p in map_names: f['docs/system-map/'+p]=(stage/'docs/system-map'/p).read_bytes()
    m.update(name=NAME[:-4],revision='r25-cutover-r6',files=sorted(f),sha256={p:sha256(f[p]).hexdigest() for p in sorted(f)},description='R6 maintenance: documentation, maps, package verification and updated regression tests; runtime and SQL unchanged from R5.')
    output=DL/NAME
    with ZipFile(output,'w') as out:
        files={'manifest.json':(json.dumps(m,ensure_ascii=False,indent=2)+'\n').encode(),**{'files/'+p:v for p,v in f.items()},**{'migrations/'+p:v for p,v in sql.items()}}
        for p,v in sorted(files.items()):
            info=ZipInfo(p,(2026,12,6,0,0,0));info.external_attr=0o644<<16
            out.writestr(info,v,compress_type=ZIP_DEFLATED,compresslevel=6)
    output.with_suffix('.zip.sha256').write_text(f'{sha256(output.read_bytes()).hexdigest()}  {NAME}\n')


if __name__=='__main__': main()
