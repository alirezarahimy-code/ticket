#!/usr/bin/env python3
"""Build the 1.63.13 HWI update from the verified r6 and r25 artifacts."""
import argparse
import hashlib
import json
from pathlib import Path
import re
import subprocess
import tempfile
import zipfile

ROOT = Path(__file__).resolve().parents[1]
NAME = 'ticket-update-1.63.13-hardware-inventory-r25-cutover-r2-20261206.zip'
R25 = 'ticket-update-1.63.12-r25-cumulative-non-hwi-food-warning-styling-20261206.zip'
REPORT = 'downloads/CHANGE-REPORT-FA-1.63.13-hwi-r25-cutover-r2.md'
SWITCH = '052-hardware-inventory-switches.sql'
AGENT = 'modules/hardware-inventory/agent/publish/win-x64/HardwareInventory.Agent.exe'


def sha(value):
    return hashlib.sha256(value).hexdigest()


def load(path, checksum):
    raw = path.read_bytes()
    if sha(raw) != checksum:
        raise ValueError(f'Unexpected input hash: {path}')
    with zipfile.ZipFile(path) as archive:
        data = {name: archive.read(name) for name in archive.namelist() if not name.endswith('/')}
    m = json.loads(data['manifest.json'])
    assert set(m['sha256']) == set(m['files'])
    for f, digest in m['sha256'].items():
        assert sha(data['files/' + f]) == digest, f
    return data, m


def merge(ours, base, theirs):
    with tempfile.TemporaryDirectory() as directory:
        paths = [Path(directory) / name for name in ('r25', 'base', 'hwi')]
        for path, value in zip(paths, (ours, base, theirs)):
            path.write_bytes(value)
        return subprocess.check_output(['git', 'merge-file', '-p', *paths])


def replace_once(s, before, after):
    if s.count(before) != 1:
        raise ValueError(f'Unexpected source marker: {before}')
    return s.replace(before, after, 1)


def main():
    args = argparse.ArgumentParser(description=__doc__)
    args.add_argument('--hwi', type=Path, required=True, help='Joined r6 ZIP (zip -s 0)')
    args.add_argument('--base', type=Path, required=True, help='Historical base of r6, not the food r7')
    args = args.parse_args()
    h, hm = load(args.hwi, 'a598e6aeb340754cc29886838fef129a3748428cd860724b7d376613c5373c8b')
    b, _ = load(args.base, 'c8d58d729f6029e5517fb5b842a5badfab7fcfc9cfb10184de0b6fecec6750cc')
    r, rm = load(ROOT / 'downloads' / R25, '60ad3bfa03ea0bf6a4a11d0f068ecb66bbbf5e5c6c44db62aca11e54a2b51351')
    f = {p: h['files/' + p] for p in hm['files']}
    special = {'VERSION','index.php','lib/release-notes.php','permissions.php','schema.sql','install-empty-db.sql'}
    # Every ordinary shared file that changed only in r25 comes from r25.
    # A previously unseen overlap is a build failure, never a silent overwrite.
    for p in rm['files']:
        if p in special:
            continue
        k = 'files/' + p
        if p not in f or f[p] == r[k] or f[p] == b.get(k):
            f[p] = r[k]
        elif r[k] != b.get(k):
            if p != 'tests/test_release_1_63_12_cumulative_non_hwi.py':
                raise ValueError(f'Unreviewed shared file: {p}')
            f[p] = r[k]
    for p in ('schema.sql','install-empty-db.sql','permissions.php'):
        k = 'files/' + p
        f[p] = merge(r[k], b[k], h[k])
    sql = (ROOT / 'migrations' / SWITCH).read_bytes()
    for p in ('schema.sql','install-empty-db.sql'):
        assert b'food_absence_excuse_events' not in f[p]
        assert b'hardware_inventory_switch_links' not in f[p]
        f[p] = (f[p].rstrip() + b'\n\n' + r['migrations/051-food-absence-excuses.sql'].rstrip()
                + b'\n\n' + sql.rstrip() + b"\n\nINSERT IGNORE INTO schema_updates (version, migration) VALUES\n"
                b" ('1.63.12', '051-food-absence-excuses.sql'),\n ('1.63.13', '052-hardware-inventory-switches.sql');\n")
    # Retire the old web surfaces; keep their SQL tables and shared ticket helpers.
    old = r['files/index.php'].decode()
    marker = "require_once __DIR__ . '/modules/request-center/WorkflowService.php';"
    bridge = "require_once __DIR__ . '/modules/hardware-inventory/LegacyRoutes.php';\nhwi_redirect_retired_route();\n\n"
    old = replace_once(old, marker, bridge + marker)
    old = replace_once(old, "require __DIR__ . '/asset-inventory-page.php';\n", '')
    old = replace_once(old, "        require __DIR__ . '/actions/asset-actions.php';\n", '')
    a = old.index("if (($_GET['action'] ?? '') === 'export_assets')")
    end = old.index("if (($_GET['action'] ?? '') === 'export_cd_dvd')", a)
    old = old[:a] + old[end:]
    a = old.index("if ($page === 'inventory') {")
    end = old.index("if ($page === 'organization') {", a)
    old = old[:a] + old[end:]
    a = old.index('        [$assetSearchScope, $assetSearchParams]')
    end = old.index('        $articleGroups=', a)
    old = old[:a] + old[end:]
    old = ''.join(line for line in old.splitlines(keepends=True) if 'if($assetRows)' not in line and not re.search(r"^    '(assets|asset|asset-history|inventory|inventory-diagnostics|domain-scan)' =>", line))
    old = old.replace(' || $assetRows', '')
    guard = "hwi_route_allowed($user)"
    old = re.sub(r"if \(user_can\(\$user, 'assets.view'\)\) \{\n    \$quickLinks\[\] = .*?\n\}", "if (" + guard + ") {\n    $quickLinks[] = ['hardware-inventory.php', 'موجودی سخت‌افزار و نرم‌افزار', 'شناسنامهٔ رایانه‌ها و تاریخچهٔ برداشت'];\n}", old, count=1)
    assert 'page=assets' not in old and '$assetRows' not in old
    old = replace_once(old, "            if ($special === 'food') {", "            if ($special === 'hardware_inventory') return hwi_route_allowed($searchUser);\n            if ($special === 'food') {")
    f['index.php'] = old.encode()
    nav = r.get('files/lib/render.php', b['files/lib/render.php']).decode()
    nav = replace_once(nav, "        if (user_can($user, 'assets.view')) {\n            $supportLinks[] = $submenuLink('index.php?page=assets', 'شناسنامه‌های فنی');\n        }\n", '')
    nav = replace_once(nav, "        // «شناسنامه‌های فنی» چون صفحهٔ ماژولی ندارد فعلاً اینجا می‌ماند.\n        $supportLinks = [];\n", '')
    nav = replace_once(nav, "        $menuItems[] = $submenu('menu-support', 'پشتیبانی', 'support', $supportLinks);\n", '')
    mark = "        if ($isRequestCenterEntry) {"
    nav = replace_once(nav, mark, "        require_once dirname(__DIR__) . '/modules/hardware-inventory/LegacyRoutes.php';\n        if (hwi_route_allowed($user)) {\n            echo '<li>' . $menuLink('hardware-inventory.php', 'موجودی سخت‌افزار و نرم‌افزار', 'support') . '</li>';\n        }\n" + mark)
    f['lib/render.php'] = nav.encode()
    f['modules/hardware-inventory/LegacyRoutes.php'] = (ROOT / 'tools/hwi_cutover/LegacyRoutes.php').read_bytes()
    search = subprocess.check_output(['git', 'show', '8e5c0eb8c8f21f1e84bb6753344e6bdf457cf49b:global-search.php']).decode()
    lines = search.splitlines(keepends=True)
    removed = [i for i,line in enumerate(lines) if re.search(r"'key' => '(assets|asset|inventory|inventory-diagnostics|domain-scan)'", line)]
    assert len(removed) == 5 and removed == list(range(removed[0], removed[-1]+1))
    lines[removed[0]:removed[-1]+1] = ["        ['key' => 'hardware-inventory', 'title' => 'موجودی سخت‌افزار و شناسنامهٔ رایانه‌ها', 'url' => 'hardware-inventory.php', 'keywords' => ['شناسنامه', 'دستگاه', 'دارایی', 'استخراج', 'اسکن دامنه', 'Inventory'], 'special' => 'hardware_inventory'],\n"]
    f['global-search.php'] = ''.join(lines).encode()
    mark = '    return [\n'
    note = '''        '1.63.13' => [
            'rev' => 'r25-cutover-r2', 'label' => 'نسخهٔ ۱.۶۳.۱۳', 'date_fa' => 'آذر ۱۴۰۵',
            'title' => 'ماژول مستقل استخراج شناسنامه‌های سخت‌افزار',
            'lead' => 'موجودی سخت‌افزار بر پایهٔ نسخهٔ ۱٫۶۳٫۱۲ r25، بدون ماژول ناوگان.',
            'items' => [
                ['icon' => '◆', 'text' => 'ماژول با مسیر و مجوزهای مستقل جایگزین صفحه‌های قبلی شناسنامه می‌شود؛ داده‌های قبلی حذف نمی‌شوند.'],
                ['icon' => '◆', 'text' => 'مهاجرت ۰۵۲ فقط ساختار جداول سوئیچ و نگاشت MAC به پورت را آماده می‌کند.'],
            ],
            'footnote' => 'پیش از ارتقا از فایل‌ها و پایگاه‌داده پشتیبان بگیرید.',
        ],
'''
    s = r['files/lib/release-notes.php'].decode()
    index = s.index(mark, s.index('function release_notes_all()')) + len(mark)
    f['lib/release-notes.php'] = (s[:index] + note + s[index:]).encode()
    # Keep the exact r6 Agent bytes and fail closed if the installed copy differs.
    p = 'Install-Inventory.ps1'
    s = f[p].decode('utf-8-sig').replace('\r\n','\n')
    a = s.index('# The Agent program is not inside')
    c = s.index('Say "Agent package: OK', a)
    s = (s[:a] + '''# Use only the Agent embedded in this release. Never replace it with a sidecar ZIP.
if (-not (Test-Path -LiteralPath $agentExe -PathType Leaf)) {
    Stop-WithMessage 'Embedded Agent not found. Reapply the verified update package.'
}
$agentHash = (Get-FileHash -LiteralPath $agentExe -Algorithm SHA256).Hash.ToLowerInvariant()
''' + f"if ($agentHash -ne '{sha(f[AGENT])}') {{\n    Stop-WithMessage 'Embedded Agent SHA-256 mismatch. Reapply the verified update package.'\n}}\n" + s[c:])
    f[p] = s.replace('\n','\r\n').encode('utf-8-sig')
    # Do not start network activity by opening a view; no implicit community values.
    p = 'modules/hardware-inventory/Page.php'
    f[p] = replace_once(f[p].decode(), "    if (function_exists('hwi_switch_auto_refresh')) hwi_switch_auto_refresh();\n", '').encode()
    p = 'modules/hardware-inventory/SwitchSnmp.php'
    s = replace_once(f[p].decode(), "    if ($list === []) $list = ['public', 'private'];\n", '')
    s = replace_once(s, "    if ($communities === []) $communities = ['public'];", "    if ($communities === []) throw new RuntimeException('SNMP credentials are not configured.');")
    f[p] = s.encode()
    p = 'modules/hardware-inventory/Dashboard.php'
    s = replace_once(f[p].decode(), 'WHERE is_enabled = 1 LIMIT 400', 'WHERE is_enabled = 1 ORDER BY id LIMIT 400')
    s = s.replace('میانگین کامل‌بودن', 'میانگین کامل‌بودن (حداکثر ۴۰۰ رایانهٔ فعال)')
    f[p] = s.encode()
    f['README.md'] = r['files/README.md'].rstrip() + ('\n\nراهنمای ارتقای ماژول موجودی سخت‌افزار: [نصب ۱٫۶۳٫۱۳](00-INSTALL-1.63.13-FA.txt).\n').encode()
    f['00-INSTALL-1.63.13-FA.txt'] = (ROOT / REPORT).read_bytes()
    f[REPORT] = f['00-INSTALL-1.63.13-FA.txt']
    f['tests/test_hwi_r25_compatibility.php'] = (ROOT / 'tests/php/test_hwi_r25_compatibility.php').read_bytes()
    assert f['VERSION'].strip() == b'1.63.13'
    assert not any(re.search(r'(^|/)(?:fleet[^/]*|04[3-9]-fleet[^/]*)(?:/|$)',p,re.I) for p in f)
    assert sha(f[AGENT]) == hm['sha256'][AGENT]
    migrations = sorted(set(hm['migrations']) | set(rm['migrations']) | {SWITCH})
    entries = {'files/' + p: v for p,v in f.items()}
    for p in migrations:
        k = 'migrations/' + p
        entries[k] = sql if p == SWITCH else (h[k] if k in h else r[k])
    m = dict(hm, name=NAME.removesuffix('.zip'), requires_version='1.63.12', revision='r25-cutover-r2',
             release_status='STAGING_CANDIDATE', date='2026-12-06',
             title='به‌روزرسانی ۱٫۶۳٫۱۳ موجودی سخت‌افزار، سازگار با ۱٫۶۳٫۱۲ r25',
             description='Independent HWI cutover; retires legacy identity screens without dropping their data. Verified r6 Agent, cumulative r25 food fixes, schema-only migration 052. No fleet module.',
             files=sorted(f), sha256={p:sha(v) for p,v in sorted(f.items())}, migrations=migrations)
    entries['manifest.json'] = (json.dumps(m, ensure_ascii=False, indent=2) + '\n').encode()
    output = ROOT / 'downloads' / NAME
    with zipfile.ZipFile(output, 'w', zipfile.ZIP_DEFLATED, compresslevel=6) as z:
        for p,v in sorted(entries.items()):
            info = zipfile.ZipInfo(p, (2026,12,6,0,0,0))
            info.external_attr = 0o644 << 16
            z.writestr(info,v,compress_type=zipfile.ZIP_DEFLATED,compresslevel=6)
    checksum = sha(output.read_bytes())
    output.with_suffix('.zip.sha256').write_text(f'{checksum}  {NAME}\n', encoding='ascii')
    print(output, len(f), migrations, checksum)


if __name__ == '__main__':
    main()
