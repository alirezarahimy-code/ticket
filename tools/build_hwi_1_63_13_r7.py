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
NAME='ticket-update-1.63.13-hardware-inventory-r25-cutover-r7-20261206.zip'
REPORT='CHANGE-REPORT-FA-1.63.13-hwi-r25-cutover-r7.md'
H='modules/hardware-inventory/'
WF='.github/workflows/hardware-inventory-agent-release.yml'


def pinned(path, digest):
    data=path.read_bytes()
    assert sha256(data).hexdigest()==digest, path
    return ZipFile(BytesIO(data))


def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--php',default='php')
    args=parser.parse_args()
    z=pinned(DL/NAME.replace('cutover-r7','cutover-r6'),'686e304d3bd445547d10d3084378e587a7bf135cb0ef8aa9bbfa50c674767b3f')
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

    p='hardware-inventory.php'
    change(p,"function_exists('current_user') && function_exists('is_global_ticket_role')", "function_exists('current_user') && function_exists('user_is_primary_admin')")
    change(p,"            $role = strtolower((string) ($who['role'] ?? ''));\n            $admin = is_array($who) && in_array($role, ['admin', 'superadmin', 'super_admin'], true);", "            $admin = is_array($who) && user_is_primary_admin($who);")
    change(p,"'Export.php', 'Diagnostics.php', '.htaccess'", "'Export.php', 'Diagnostics.php', 'RateLimit.php', 'Handover.php', 'Dashboard.php', 'SwitchSnmp.php', 'LegacyRoutes.php', 'CollectorAccess.php', 'DeploymentQueue.php', '.htaccess'")
    p=H+'Page.php'
    change(p,"                        $isEditableAuto = !empty($field['auto']) && !empty($field['editable']);\n                        if (!empty($field['auto']) && !$isEditableAuto) continue;", "                        if (!empty($field['auto'])) continue; // editable automatic values live only in _auto_overrides")
    p=H+'Profile.php'
    s=get(p)
    # A viewer is not the profile editor. Do not read session state in a payload formatter.
    s=s.replace('function hwi_profile_auto_values(array $payload, ?array $viewer = null)', 'function hwi_profile_auto_values(array $payload, ?array $profileEditor = null)')
    a=s.index("    if (!is_array($viewer) && function_exists('current_user'))")
    b=s.index('    $values = [',a)
    s=s[:a]+s[a:b][s[a:b].index("    $registrarName = '';"):].replace('$viewer','$profileEditor')+s[b:]
    s=s.replace('نام کاربر (ثبت‌کننده)','آخرین ویرایشگر شناسنامه')
    marker='function hwi_profile_auto_values('
    a=s.index(marker)
    # Keep editor attribution separate from auth/session and Agent-provided payload.
    s=s[:a]+'''function hwi_profile_last_editor(PDO $pdo, int $agentId): ?array
{
    if ($agentId <= 0) return null;
    $q = $pdo->prepare('SELECT u.username, u.full_name FROM hardware_inventory_profiles p
        JOIN users u ON u.id=p.updated_by WHERE p.agent_id=? LIMIT 1');
    $q->execute([$agentId]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

'''+s[a:]
    put(p,s)
    p=H+'Page.php'
    # Bulk preview is not a persisted edit; no viewer attribution is needed.
    change(p,'hwi_profile_auto_values($payload, $viewer)', 'hwi_profile_auto_values($payload)')
    change(p,'hwi_profile_auto_values($exportPayload, $viewer)', 'hwi_profile_auto_values($exportPayload, hwi_profile_last_editor(db(), $selectedId))')
    change(p,'hwi_profile_auto_values($data, $viewer)', 'hwi_profile_auto_values($data, hwi_profile_last_editor(db(), $selectedId))')
    p=H+'Handover.php'
    change(p,'hwi_profile_auto_values($payload) : []', 'hwi_profile_auto_values($payload, hwi_profile_last_editor($pdo, $agentId)) : []')
    change(p,"            'record_number' => $value('record_number') ?: (string) $row['hostname'],", "            'record_number' => $value('record_number') ?: (string) $row['hostname'],\n            'registrar_name' => hwi_profile_text($auto['registrar_name'] ?? ''),")
    change(p,"        . $row('شناسهٔ شناسنامه', $value('record_number') ?: (string) ($handover['hostname'] ?? ''))", "        . $row('شناسهٔ شناسنامه', $value('record_number') ?: (string) ($handover['hostname'] ?? ''))\n        . $row('آخرین ویرایشگر شناسنامه', $value('registrar_name'))")

    # DB-backed fixtures require explicit isolated credentials, including an explicitly empty password.
    fixture_guard='''
function hwi_fixture_env(string $key): string
{
    $value = getenv($key);
    if ($value === false || ($key !== 'HWI_DB_PASSWORD' && $value === '')) {
        throw new RuntimeException('Set '.$key.' explicitly for the disposable HWI test database.');
    }
    if ($key === 'HWI_DB_NAME' && !preg_match('/^hwi_(?:test|updater_test)(?:_[a-zA-Z0-9]+)?$/D', $value)) {
        throw new RuntimeException('Only a disposable hwi_test or hwi_updater_test database is allowed.');
    }
    return $value;
}
'''
    for p in ('test_hardware_inventory_migrations.php','test_hardware_inventory_api.php','test_hardware_inventory_page_smoke.php','test_hwi_updater_rollback.php'):
        p='tests/'+p
        s=get(p)
        # Embedded server bootstrap inherits explicit values from the parent fixture.
        for key in ('HWI_DB_NAME','HWI_DB_USER','HWI_DB_PASSWORD'):
            s=re.sub(r"getenv\('"+key+r"'\) \?: '[^']*'", "hwi_fixture_env('"+key+"')",s)
        s=s.replace('declare(strict_types=1);','declare(strict_types=1);\n'+fixture_guard)
        put(p,s)
    p='tests/test_hardware_inventory_migrations.php'
    change(p,"    'migrations/050-hardware-inventory-handovers.sql',", "    'migrations/050-hardware-inventory-handovers.sql',\n    'migrations/052-hardware-inventory-switches.sql',")
    change(p,"    'hardware_inventory_rate_limits',", "    'hardware_inventory_rate_limits',\n    'hardware_inventory_handovers',\n    'hardware_inventory_switches',\n    'hardware_inventory_switch_links',")
    change(p,"    'hardware_inventory_snapshots' => 'ft_hwi_snapshot_payload',", "    'hardware_inventory_snapshots' => 'ft_hwi_snapshot_search',")
    marker='$pdo->beginTransaction();'
    change(p,marker,'''$columns = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');
foreach (['hardware_inventory_snapshots'=>['search_text'],
    'hardware_inventory_switch_links'=>['mac','ip','switch_name','switch_ip','switch_port','switch_port_desc','updated_at'],
    'hardware_inventory_switches'=>['switch_ip','community','version','system_name','system_description','last_seen_at','created_at']] as $table => $required) {
    foreach ($required as $column) {
        $columns->execute([$table,$column]);
        if ((int)$columns->fetchColumn() !== 1) throw new RuntimeException("Missing {$table}.{$column}");
    }
}
$indexes = $pdo->query("SELECT index_name,column_name FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='hardware_inventory_snapshots'")->fetchAll(PDO::FETCH_KEY_PAIR);
if (($indexes['ft_hwi_snapshot_search'] ?? null) !== 'search_text' || isset($indexes['ft_hwi_snapshot_payload'])) {
    throw new RuntimeException('Migration 049 search index layout is wrong.');
}

'''+marker)
    p='tests/test_hardware_inventory_api.php'
    marker="mkdir($temp . '/api', 0770, true);"
    change(p,marker,marker+'''
mkdir($temp . '/modules/hardware-inventory', 0770, true);
foreach (['AssetBridge.php','Ingest.php','RateLimit.php'] as $module) {
    if (!copy($root.'/modules/hardware-inventory/'.$module, $temp.'/modules/hardware-inventory/'.$module)) {
        throw new RuntimeException('Cannot stage API dependency: '.$module);
    }
}
// Use a distinct test-source bucket per run. The HTTP server is loopback only.
$fixtureIp = '192.0.2.' . random_int(1, 254);
$ipKeys = array_map(static fn($ip) => hash('sha256',$ip), [$fixtureIp,'198.51.100.25']);
$deleteIpBucket = $pdo->prepare("DELETE FROM hardware_inventory_rate_limits WHERE scope_type='ip' AND scope_key=?");
foreach ($ipKeys as $key) $deleteIpBucket->execute([$key]);
''')
    change(p,"if (isset($_SERVER['HTTP_X_HWI_TEST_REMOTE'])) $_SERVER['REMOTE_ADDR'] = (string)$_SERVER['HTTP_X_HWI_TEST_REMOTE'];", "$_SERVER['REMOTE_ADDR'] = (string)($_SERVER['HTTP_X_HWI_TEST_REMOTE'] ?? getenv('HWI_FIXTURE_SOURCE_IP'));\nif (!isset($_SERVER['HTTP_X_HWI_TEST_REMOTE']) && isset($_SERVER['HTTP_X_REAL_IP'])) $_SERVER['REMOTE_ADDR'] = '127.0.0.1';")
    change(p,"$env['HWI_TRUSTED_PROXY_IPS'] = '127.0.0.1';", "$env['HWI_TRUSTED_PROXY_IPS'] = '127.0.0.1';\n$env['HWI_FIXTURE_SOURCE_IP'] = $fixtureIp;")
    change(p,"    foreach ($agentIds as $id) {", "    foreach ($ipKeys as $key) $deleteIpBucket->execute([$key]);\n    foreach ($agentIds as $id) {\n        $pdo->prepare(\"DELETE FROM hardware_inventory_rate_limits WHERE scope_type='agent' AND scope_key=?\")->execute([(string)$id]);")
    p='tests/test_hardware_inventory_page_smoke.php'
    change(p,"function db(): PDO { return $GLOBALS['hwiPagePdo']; }", "function db(): PDO { return $GLOBALS['hwiPagePdo']; }\nfunction cfg(string $key, mixed $default = null): mixed { return $default; }\nfunction ldap_cfg(string $key, mixed $default = null): mixed { return $default; }")
    change(p,"hardware_inventory_render_page($GLOBALS['hwiPageUser']);", "hardware_inventory_render_page();")
    change(p,"$fetch('page=hardware-inventory');", "$fetch('view=computers');")
    change(p,"'شناسنامه سخت‌افزاری مستقل'", "'موجودی سخت‌افزار و نرم‌افزار'")
    change(p,"$fetch('page=hardware-inventory&id=' . $agentId)", "$fetch('id=' . $agentId)")
    p='tests/test_hardware_inventory_full_app_smoke.php'
    change(p,"$dbName = 'hwi_full_app_qc';", "$dbName = 'hwi_full_app_qc_' . bin2hex(random_bytes(5));")
    change(p,"$dbUser = getenv('HWI_DB_USER') ?: 'root';\n$dbPass = getenv('HWI_DB_PASSWORD') ?: 'root';", "$dbUser = getenv('HWI_DB_USER');\n$dbPass = getenv('HWI_DB_PASSWORD');\nif ($dbUser === false || $dbUser === '' || $dbPass === false) throw new RuntimeException('Provide explicit disposable MySQL credentials.');")
    change(p,"if (is_file($configPath)) throw new RuntimeException('Refusing to overwrite an existing config.php in the QC checkout.');", "if (file_exists($configPath) || is_link($configPath)) throw new RuntimeException('Refusing to touch installed config.php; run this fixture from a separate clean QC copy.');")

    change(p,"'ignore_errors'=>true,'timeout'=>30", "'ignore_errors'=>true,'follow_location'=>0,'timeout'=>30")
    change(p,"$status=0; $setCookie='';", "$status=0; $setCookie=''; $location='';")
    change(p,"        return [$status,is_string($body)?$body:'',$setCookie];", "        foreach (($http_response_header ?? []) as $line) {\n            if (stripos($line, 'Location:') === 0) $location = trim(substr($line, 9));\n        }\n        return [$status,is_string($body)?$body:'',$setCookie,$location];")
    change(p,"    [$status,$html] = $request('/index.php?page=hardware-inventory&id=' . $agentId,$cookie);", "    [$redirectStatus,,,$destination] = $request('/index.php?page=hardware-inventory&id=' . $agentId,$cookie);\n    if ($redirectStatus !== 303 || $destination !== 'hardware-inventory.php?id=' . $agentId) throw new RuntimeException('Legacy bookmark did not redirect to the standalone module.');\n    [$status,$html] = $request('/'.$destination,$cookie);")
    change(p,"'شناسنامه سخت‌افزاری مستقل'", "'شناسنامه کامل دستگاه'")
    change(p,'real index.php hardware-inventory route did not render', 'standalone hardware-inventory route did not render')

    # The checked-in installation map lists release-owned files; runtime additions
    # are never enumerated or opened. Repository indexing remains source based.
    p='tools/build_system_map.py'
    change(p,'def iter_files() -> list[Path]:\n    result = []', '''def iter_files() -> list[Path]:
    scope_path = OUT_DIR / "INSTALLATION-SCOPE.json"
    if scope_path.is_file():
        scope = json.loads(scope_path.read_text(encoding="utf-8"))
        if "source_files" in scope:
            files = [Path(p) for p in scope["source_files"]]
            if any(not indexable(p) or p.is_absolute() or ".." in p.parts for p in files):
                raise ValueError("Unsafe installation map inventory")
            missing = [str(p) for p in files if not (ROOT / p).is_file() or (ROOT / p).resolve() != ROOT / p]
            if missing:
                raise ValueError("Missing or redirected installation map sources: " + ", ".join(missing[:12]))
            return sorted(files, key=str)
    result = []''')
    a=get(p).index('def iter_files()');s=get(p);b=s.index('\ndef categorize',a)
    s=s[:a]+'''def indexable(rel: Path) -> bool:
    return bool(rel.parts) and not (
        any(part in EXCLUDE_DIRS for part in rel.parts)
        or rel.parts[0] in HISTORY_DIRS | {"uploads", "vendor"}
        or rel.parts[:2] == ("docs", "system-map")
        or rel.name in {"config.php", ".env", ".freebuff"}
        or rel.name.endswith((".zip", ".sha256", ".woff2", ".png", ".jpg", ".jpeg", ".gif", ".xlsx", ".log"))
    )


'''+s[a:b]+s[b:]
    a=s.index('    result = []',s.index('def iter_files'));b=s.index('\ndef categorize',a)
    s=s[:a]+'''    result = []
    from os import walk
    for directory, dirs, files in walk(ROOT):
        parent = Path(directory).relative_to(ROOT)
        dirs[:] = [name for name in dirs if indexable(parent / name)]
        result.extend(parent / name for name in files if indexable(parent / name))
    return sorted(result, key=str)

'''+s[b:]
    marker='    if str_rel == "index.php"'
    idx=s.index(marker,s.index('def extract_routes'))
    s=s[:idx]+'''    if str_rel == "hardware-inventory.php":
        add("page", "hardware-inventory.php", 0)
    if str_rel == "api/hardware-inventory.php":
        add("api", "api/hardware-inventory.php", 0)
    if str_rel == "modules/hardware-inventory/Page.php":
        for match in re.finditer(r"\\$hwiAction\\s*===\\s*'([a-z0-9_]+)'", text):
            add("action", "hwi_" + match.group(1), match.start())
''' + s[idx:]
    put(p,s)
    p='tests/test_system_map_blocks.py';s=get(p)
    a=s.index('    if (ROOT / "docs/system-map/INSTALLATION-SCOPE.json").is_file():');b=s.index('    out = subprocess.run(',a)
    s=s[:a]+'''    scope_path = ROOT / "docs/system-map/INSTALLATION-SCOPE.json"
    if scope_path.is_file():
        scope = json.loads(scope_path.read_text(encoding="utf-8"))
        files = scope["code_files"]
        assert all((ROOT / p).is_file() and (ROOT / p).resolve() == ROOT / p for p in files)
        return sorted(files)
'''+s[b:]
    put(p,s)
    for p in ('AGENTS.md','README.md','docs/SYSTEM-MAP-FA.md','docs/HANDOFF-FA.md','docs/SESSION-BOOT-FA.md','docs/DOWNLOAD-PUBLISHING-POLICY-FA.md','downloads/RELEASE-DOWNLOAD-POLICY-fa.md'):
        put(p,get(p).replace('R6 روی پایه','R7 روی پایه').replace('(R6)،','(R7)،').replace('cutover-r6.md','cutover-r7.md'))
    p='docs/SYSTEM-MAP-FA.md'
    change(p,'**نسخهٔ سامانه:** `1.63.12` (آخرین نسخهٔ کامل و تأییدشدهٔ منتشرشده طبق تأیید مالک؛ مطابق فایل `VERSION`)','**نسخهٔ این نصب (`VERSION`):** `1.63.13` R7 · **پایهٔ کامل تأییدشده:** `1.63.12-r25`.')
    change(p,'نسخهٔ مرجع `1.63.12` است.','این یادداشت مربوط به نقشهٔ پایهٔ `1.63.12` است؛ نقشهٔ همراه این بسته برای `1.63.13` R7 تولید شده است.')
    for old in ('docs/HARDWARE-INVENTORY-1.63.13-RELEASE-FA.md','docs/hardware-inventory/RELEASE-ACCEPTANCE-1.63.13-FA.md'):
        historical='docs/hardware-inventory/history/'+Path(old).stem+'-original.md'
        f[historical]=f[old]
        put(old,'# Hardware Inventory 1.63.13 — راهنمای جاری R7\n\nبستهٔ مستقل روی `1.63.12-r25` نهایی یا `1.63.13` نصب می‌شود. مهاجرت‌های اجرایی فقط 043 تا 050 و 052 هستند و نسخه‌های بازیابی در `migrations/` نصب می‌شوند.\n\nراهنمای نصب: `00-INSTALL-1.63.13-FA.txt`. گزارش پذیرش: `downloads/'+REPORT+'`.\n\nمتن تاریخی Agent r5/r6 به `'+historical+'` منتقل شده و دستور نصب جاری نیست. احراز پذیرش واقعی MySQL و Windows باید در آزمایشگاه مقصد انجام شود.\n')
    p='tests/test_hardware_inventory_contract.php'
    s=get(p).replace("'[تاریخی] Hardware Inventory 1.63.13'", "'# Hardware Inventory 1.63.13'")
    s=s.replace('verify_hwi_r6.py', 'verify_hwi_r7.py').replace('$exportAutoValues = hwi_profile_auto_values($exportPayload, $viewer)', '$exportAutoValues = hwi_profile_auto_values($exportPayload, hwi_profile_last_editor(db(), $selectedId))')
    put(p,s)
    p='tests/test_hardware_inventory_extraction_static.py'
    change(p, 'check("hwi_profile_auto_values(array $payload, ?array $viewer = null)" in profile_src,\n      "the registrar of an automatic sheet is no longer resolved from the viewing operator")', 'check("function hwi_profile_last_editor" in profile_src and "u.id=p.updated_by" in profile_src\n      and "current_user()" not in profile_src,\n      "profile editor must come from stored attribution, not the viewing operator")')
    p='tests/test_hwi_handover_print_runtime.php'
    change(p,"    'SELECT profile_json' => [$manualJson],", "    'SELECT profile_json' => [$manualJson],\n    'SELECT u.username, u.full_name' => [['username'=>'editor-fixture','full_name'=>'Stored Editor']],")
    change(p,"$check(!isset($correctedFields['_auto_overrides']), 'the internal override key leaked into the printed device data');", "$check(!isset($correctedFields['_auto_overrides']), 'the internal override key leaked into the printed device data');\n$check(($fields['registrar_name'] ?? null) === '', 'an unknown editor must not be inferred');\n$check(($correctedFields['registrar_name'] ?? '') === 'editor-fixture - Stored Editor', 'stored editor did not reach handover');")
    change('lib/release-notes.php','r25-cutover-r6','r25-cutover-r7')
    f[WF]=(ROOT/WF).read_bytes()
    f['tools/hwi_cutover/verify_hwi_r7.py']=(ROOT/'tools/hwi_cutover/verify_hwi_r7.py').read_bytes()
    put('tests/test_release_1_63_13_hardware_inventory_cumulative.py',get('tests/test_release_1_63_13_hardware_inventory_cumulative.py').replace('verify_hwi_r6','verify_hwi_r7').replace('cutover-r6-','cutover-r7-'))
    f['downloads/'+REPORT]=(DL/REPORT).read_bytes()
    f['00-INSTALL-1.63.13-FA.txt']=(ROOT/'tools/hwi_cutover/INSTALL-R7-FA.txt').read_bytes()
    del f['downloads/'+REPORT.replace('cutover-r7','cutover-r6')]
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
    m.update(name=NAME[:-4],revision='r25-cutover-r7',files=sorted(f),sha256={p:sha256(f[p]).hexdigest() for p in sorted(f)},description='R7 HWI isolated DB fixtures, installation-scope map and limited profile/diagnostic fixes.')
    output=DL/NAME
    with ZipFile(output,'w') as out:
        files={'manifest.json':(json.dumps(m,ensure_ascii=False,indent=2)+'\n').encode(),**{'files/'+p:v for p,v in f.items()},**{'migrations/'+p:v for p,v in sql.items()}}
        for p,v in sorted(files.items()):
            info=ZipInfo(p,(2026,12,6,0,0,0));info.external_attr=0o644<<16
            out.writestr(info,v,compress_type=ZIP_DEFLATED,compresslevel=6)
    output.with_suffix('.zip.sha256').write_text(f'{sha256(output.read_bytes()).hexdigest()}  {NAME}\n')

if __name__=='__main__': main()
