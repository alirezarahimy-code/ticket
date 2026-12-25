#!/usr/bin/env python3
"""Build the R7 HWI updater using only the pinned R6 and clean r25 archives."""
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
NAME='ticket-update-1.63.13-hardware-inventory-r25-cutover-r8-20261206.zip'
REPORT='CHANGE-REPORT-FA-1.63.13-hwi-r25-cutover-r8.md'
H='modules/hardware-inventory/'
WF='.github/workflows/hardware-inventory-agent-release.yml'


def pinned(path, digest):
    data=path.read_bytes()
    assert sha256(data).hexdigest()==digest, path
    return ZipFile(BytesIO(data))


def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--php',default='php')
    parser.add_argument('--inputs',type=Path,default=DL,help='Directory with original R7 and r25 full ZIPs')
    args=parser.parse_args()
    z=pinned(args.inputs/NAME.replace('cutover-r8','cutover-r7'),'dc43306ac3fe762972efcc1a061cf8c54c9a54ff2f23b63a9758389ea526bc0f')
    base=pinned(args.inputs/'ticket-full-1.63.12-r25-fresh-install-20261206.zip','3f6cb8573048ed138e829b4566391c9fb8e95b9ac6ca14f015deb5c3506dceff')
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

    p=H+'Ingest.php'
    old=next(l for l in get(p).splitlines() if "elseif (preg_match('/^[A-Za-z]:" in l)
    change(p,old,r"    } elseif (strlen($dir) < 3 || !ctype_alpha($dir[0]) || !preg_match('/^[A-Za-z]$/D', $dir[0]) || substr($dir, 1, 2) !== ':\\') {")
    # Drive-prefix validation uses string comparison; the letter check has no escaped delimiter.
    change(p,' || !ctype_alpha($dir[0])','')
    change(p,"        if ($segment === '..') return '';", "        if ($segment !== '' && (rtrim($segment, ' .') === '' || $segment !== rtrim($segment, ' .'))) return '';")
    marker='function hwi_inbox_clean_path(string $dir): string'
    s=get(p); pos=s.index('\n}',s.index(marker))+2
    s=s[:pos]+'''

/** Validate all submitted options before storing any of them. */
function hwi_save_inbox_policy(string $enabled, string $requireAdHost, ?string $submittedDir): bool
{
    if ($submittedDir !== null) {
        $dir = trim($submittedDir);
        $cleaned = hwi_inbox_clean_path($dir);
        if ($dir !== '' && $cleaned === '') return false;
        save_setting('hwi_inbox_dir', $cleaned);
    }
    save_setting('hwi_inbox_enabled', $enabled);
    save_setting('hwi_inbox_require_ad_host', $requireAdHost);
    return true;
}
'''+s[pos:]
    put(p,s)
    p=H+'Page.php';s=get(p)
    a=s.index("            if (array_key_exists('inbox_dir', $_POST))");b=s.index("            if ($enabled !== '1')",a)
    err=next(l.strip() for l in s[a:b].splitlines() if "flash('error'" in l)
    put(p,s[:a]+'''            $submittedDir = array_key_exists('inbox_dir', $_POST) ? ($_POST['inbox_dir'] ?? '') : null;
            if (($submittedDir !== null && !is_string($submittedDir)) || !hwi_save_inbox_policy($enabled, $requireAdHost, $submittedDir)) {
                '''+err+'''
                header('Location: hardware-inventory.php?view=settings', true, 303);
                exit;
            }
'''+s[b:])
    p=H+'Profile.php'
    change(p,'SELECT u.username, u.full_name FROM', 'SELECT u.username, u.full_name, u.first_name, u.last_name FROM')
    # Reuse the profile JSON lookup in reports and dashboard; no extra query per row.
    marker='function hwi_profile_last_editor('
    s=get(p);a=s.index(marker)
    put(p,s[:a]+'''/** Read saved profile and editor together for reports; a missing editor remains unknown. */
function hwi_profile_report_statement(PDO $pdo): PDOStatement
{
    return $pdo->prepare('SELECT p.profile_json, u.username, u.full_name, u.first_name, u.last_name
        FROM hardware_inventory_profiles p LEFT JOIN users u ON u.id=p.updated_by
        WHERE p.agent_id=? LIMIT 1');
}

'''+s[a:])
    for p, anchor in [(H+'Views.php','function hwi_report_profiles'),(H+'Dashboard.php','function hwi_dashboard_data'),(H+'Dashboard.php','function hwi_report_incomplete')]:
        s=get(p);a=s.index(anchor); b=s.index('\n}\n',a)+3; section=s[a:b]
        section,n=re.subn(r"\$pdo->prepare\('SELECT profile_json FROM hardware_inventory_profiles WHERE agent_id\s*=\s*\? LIMIT 1'\)", 'hwi_profile_report_statement($pdo)',section)
        assert n==1,(p,anchor,n)
        auto="            $auto = "+("is_array($payload) ? hwi_profile_auto_values($payload) : [];" if anchor=='function hwi_dashboard_data' else "hwi_profile_auto_values($row['payload']);")
        assert section.count(auto)==1,(p,anchor)
        section=section.replace(auto+'\n','')
        orig=next(l for l in section.splitlines() if '$manualRaw = ' in l)
        out=auto.replace('hwi_profile_auto_values($payload)', 'hwi_profile_auto_values($payload, $profile)').replace("hwi_profile_auto_values($row['payload'])", "hwi_profile_auto_values($row['payload'], $profile)")
        section=section.replace(orig,"            $profile = $manualStmt->fetch(PDO::FETCH_ASSOC) ?: null;\n            $manualRaw = (string) ($profile['profile_json'] ?? '{}');\n"+out)
        put(p,s[:a]+section+s[b:])
    p='tests/test_hardware_inventory_api.php';s=get(p)
    # Declare the environment helper only in the parent and generated bootstrap,
    # which run in separate processes; router merely delegates to the bootstrap.
    a=s.index('function hwi_fixture_env',s.index("<<<'ROUTER'"));b=s.index("$_SERVER['HTTPS']",a)
    put(p,s[:a]+s[b:])
    p='tests/test_hardware_inventory_page_smoke.php'
    change(p,'function cfg(string $key, mixed $default = null): mixed { return $default; }','function cfg(string $key, mixed $default = null): mixed { return $default; }\nfunction setting(string $key, mixed $default = null): mixed { return $default; }')
    f['tests/test_hwi_r8_runtime.php']=(ROOT/'tools/hwi_cutover/test_hwi_r8_runtime.php').read_bytes()
    for p in ('AGENTS.md','README.md','docs/SYSTEM-MAP-FA.md','docs/HANDOFF-FA.md','docs/SESSION-BOOT-FA.md','docs/DOWNLOAD-PUBLISHING-POLICY-FA.md','downloads/RELEASE-DOWNLOAD-POLICY-fa.md','docs/HARDWARE-INVENTORY-1.63.13-RELEASE-FA.md','docs/hardware-inventory/RELEASE-ACCEPTANCE-1.63.13-FA.md','00-INSTALL-1.63.13-FA.txt','lib/release-notes.php'):
        put(p,get(p).replace('R7','R8').replace('cutover-r7','cutover-r8'))
    f[WF]=(ROOT/WF).read_bytes()
    f['tools/hwi_cutover/verify_hwi_r8.py']=(ROOT/'tools/hwi_cutover/verify_hwi_r8.py').read_bytes()
    # Historical verifiers remain usable for their historical ZIPs.
    p='tests/test_release_1_63_13_hardware_inventory_cumulative.py'
    put(p,get(p).replace('verify_hwi_r7','verify_hwi_r8').replace('cutover-r7-','cutover-r8-'))
    change('tests/test_hardware_inventory_contract.php',"'verify_hwi_r7.py'", "'verify_hwi_r8.py'")
    f['downloads/'+REPORT]=(DL/REPORT).read_bytes()
    del f['downloads/'+REPORT.replace('cutover-r8','cutover-r7')]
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
        # The R6 scope has no allowlist; enumerate the clean overlay once.
        (stage/'docs/system-map/INSTALLATION-SCOPE.json').write_text('{}')
        inventory = subprocess.check_output(['python3','-B','-c','import tools.build_system_map as m; import json; print(json.dumps([str(p) for p in m.iter_files()]))'],cwd=stage)
        paths = [p for p in json.loads(inventory) if Path(p).suffix in {'.php','.js','.css','.sql','.py'}]
        # docs/history contains archive text only; reports/downloads are not source paths.
        scope = {'profile':'r25-hwi-installed-overlay','catalog_included':False,'source_files':json.loads(inventory),'code_files':paths}
        f['docs/system-map/INSTALLATION-SCOPE.json']=(json.dumps(scope,ensure_ascii=False,indent=2)+'\n').encode()
        (stage/'docs/system-map/INSTALLATION-SCOPE.json').write_bytes(f['docs/system-map/INSTALLATION-SCOPE.json'])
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
    m.update(name=NAME[:-4],revision='r25-cutover-r8',files=sorted(f),sha256={p:sha256(f[p]).hexdigest() for p in sorted(f)},description='R8 fixes local Inbox settings and consistent stored profile-editor attribution.')
    output=DL/NAME
    with ZipFile(output,'w') as out:
        files={'manifest.json':(json.dumps(m,ensure_ascii=False,indent=2)+'\n').encode(),**{'files/'+p:v for p,v in f.items()},**{'migrations/'+p:v for p,v in sql.items()}}
        for p,v in sorted(files.items()):
            info=ZipInfo(p,(2026,12,6,0,0,0));info.external_attr=0o644<<16
            out.writestr(info,v,compress_type=ZIP_DEFLATED,compresslevel=6)
    output.with_suffix('.zip.sha256').write_text(f'{sha256(output.read_bytes()).hexdigest()}  {NAME}\n')

if __name__=='__main__': main()
