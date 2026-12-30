#!/usr/bin/env python3
"""Build HWI R26 (final delivery, portable) from pinned R16, optionally with a Windows SDK 10 publish."""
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

BASE = '2197aebbc07686152f39273631c2c0349f41bc903e0c538c9ec06a0be767c628'
REVISION = 'r26'
NAME = f'ticket-update-1.63.13-complete-hwi-{REVISION}.zip'
STATUS = 'FINAL'
TESTS = ['test_hwi_collector_security_static.py', 'test_hwi_tab_routing_static.py',
         'test_hardware_inventory_entry_points_static.py', 'test_hwi_release_r3_static.py',
         'test_hwi_one_line_collector_static.py',
         'test_hwi_server_automation_static.py',
         'test_release_1_63_13_hardware_inventory_cumulative.py',
         'test_hwi_trusted_proxy_runtime.php', 'test_hwi_agent_offline_status.php',
         'test_cd_dvd_exit_sheet_required_static.py', 'test_cd_dvd_reusable_serial_and_history_separator.py',
         'test_release_1_63_3_day_close_guest_actuals_static.py']
SMOKE = 'tests/hardware-inventory-agent-smoke/'


def build(base, out, stage, agent_publish=None):
    if sha(Path(base).read_bytes()) != BASE:
        raise ValueError('Expected verified R16 ZIP')
    with zipfile.ZipFile(base) as z:
        manifest = json.loads(z.read('manifest.json'))
        files = {p: z.read('files/' + p) for p in manifest['files']}
        sql = {p: z.read('migrations/' + p) for p in manifest['migrations']}
    if manifest['sha256'] != {p: sha(v) for p, v in files.items()}:
        raise ValueError('Baseline payload mismatch')
    old_migration = '043-hardware-inventory-core.sql'
    new_migration = '053-hardware-inventory-core.sql'
    if old_migration in manifest['migrations']:
        def migrate_text(path, data):
            if path.startswith('docs/hardware-inventory/history/'):
                return data
            return data.replace(old_migration.encode(), new_migration.encode())
        files = {('migrations/' + new_migration if p == 'migrations/' + old_migration else p): migrate_text(p, v)
                 for p, v in files.items()}
        sql = {(new_migration if p == old_migration else p): v.replace(old_migration.encode(), new_migration.encode())
               for p, v in sql.items()}
        manifest['migrations'] = [new_migration if m == old_migration else m for m in manifest['migrations']]
    agent = json.loads(files[PUBLISH + 'agent-manifest.json'])
    if sha(files[PUBLISH + EXE]) != agent['exe_sha256'] or not agent['dotnet_sdk'].startswith('10.0.'):
        raise ValueError('Baseline Agent provenance or hash mismatch')
    source = 'reused-r16'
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
    agent_note = ('این بسته شامل Agent ویندوز x64 امضاشده با Authenticode است؛ کالکتورهای PowerShell هم امضا شده‌اند.' if source == 'rebuilt-sdk10' else
                  'باینری تأییدشدهٔ Agent ویندوز x64 از R16 بدون ساخت مجدد استفاده شده است.')
    def patch(path, old, new):
        files[path] = replace_once(files[path].decode(), old, new).encode()
    files['00-INSTALL-1.63.13-FA.txt'] = (
        'راهنمای نصب سریع — Hardware Inventory 1.63.13 — بستهٔ R26\n\n'
        'راهنمای کامل ۰ تا ۱۰۰ نصب و استفاده در فایل 00-INSTALL-GUIDE-FA.md (ریشهٔ بسته) و\n'
        'docs/HARDWARE-INVENTORY-1.63.13-INSTALL-GUIDE-FA.md قرار دارد. این بسته به هیچ دامنه یا شبکهٔ خاصی وابسته نیست.\n\n'
        '۱. از فایل‌ها و پایگاه‌داده پشتیبان بگیرید و ابتدا روی محیط آزمایشی بررسی کنید.\n'
        '۲. SHA-256 فایل ZIP را با فایل .sha256 کنارش تطبیق دهید.\n'
        '۳. ZIP را باز نکنید؛ آن را در «مدیریت ← به‌روزرسانی و پشتیبان‌گیری» بارگذاری کنید.\n'
        '   مهاجرت‌ها: 053 و 044 تا 050 و 052 (فقط ثبت‌نشده‌ها). SQLهای داخل آن را دستی اجرا نکنید.\n'
        '۴. «موجودی سخت‌افزار و نرم‌افزار» را باز کنید؛ گزارش سلامت: hardware-inventory.php?hwi_selftest=1\n'
        '۵. در «تنظیمات و امنیت ← Agent، HTTPS و گواهی» نام میزبان/IP سرور، گواهی TLS، گواهی ریشه و نشانی HTTPS را تنظیم کنید.\n'
        '۶. فهرست دامنه را دریافت کنید، رایانه‌ها را تیک بزنید و Agent را نصب کنید (یا نصب دستی با START-HERE.cmd).\n'
        '۷. شناسنامه ۷۹ فیلدی، فیلدهای دستی، خروجی Excel و فرم تحویل را بررسی کنید.\n'
        '۸. جزئیات کامل، امنیت، عیب‌یابی و محدودیت‌ها در راهنمای کامل آمده است.\n').encode('utf-8')
    files['00-READ-ME-FIRST-1.63.13-FA.txt'] = (f'۱٫۶۳٫۱۳ — بازبینی {REVISION.upper()} (تحویل نهایی)\nوضعیت: {STATUS}\n'
        f'{agent_note}\n'
        'فهرست دامنه، ساخت گواهی TLS و امضای Agent، نصب خودکار روی رایانه‌های انتخاب‌شده، شناسنامه ۷۹ فیلدی با ۲۲ فیلد دستی و فرم تحویل در این بسته کامل است.\n'
        'این بسته و مستندات آن به هیچ دامنه، شبکه یا سرور مشخصی وابسته نیستند و روی هر دامنه، شبکه یا محیط Workgroup قابل نصب‌اند.\n'
        'همهٔ ضمیمه‌ها همراه بسته است: Agent اجرایی امضاشده و اسکریپت‌های نصب/استقرار/کالکتور در modules/hardware-inventory/agent/publish/win-x64 و tools/hardware-inventory.\n'
        'نشانی API، میزبان و گواهی ریشه را در تنظیمات و امنیت ← Agent، HTTPS و گواهی مدیریت کنید.\n'
        'راهنمای کامل ۰ تا ۱۰۰: 00-INSTALL-GUIDE-FA.md و docs/HARDWARE-INVENTORY-1.63.13-INSTALL-GUIDE-FA.md\n').encode('utf-8')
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
        'api/hardware-inventory.php',
        PREFIX + 'TrustedProxy.php', PREFIX + 'RateLimit.php',
        PREFIX + 'AgentSigning.php', PREFIX + 'ExtractionReadiness.php',
        PREFIX + 'ServerSetup.php',
        PREFIX + 'agent/Enable-HwiServerFirewall.ps1',
        PREFIX + 'agent/Install-HwiServerTls.ps1',
        PREFIX + 'agent/Sign-HwiAgentServer.ps1',
        PREFIX + 'agent/Set-HwiFirewall.ps1', PREFIX + 'agent/Sign-InternalAgent.ps1',
        PREFIX + 'agent/Generate-ServerTlsCertificate.ps1',
        PREFIX + 'agent/Collect-HardwareInventory.ps1', PREFIX + 'agent/Install-HardwareInventory.ps1',
        PREFIX + 'agent/deploy-via-smb.ps1',
        PREFIX + 'agent/Prepare-HwiTarget.ps1',
        PREFIX + 'agent/publish/win-x64/Collect-HardwareInventory.ps1',
        PREFIX + 'agent/publish/win-x64/Install-HardwareInventory.ps1',
        'tools/hardware-inventory/Install-Collector-Win7.ps1', 'tools/hardware-inventory/one-line-collector.ps1',
        'modules/hardware-inventory/DomainIntegration.php', 'modules/hardware-inventory/Page.php',
        'modules/hardware-inventory/Views.php', 'modules/hardware-inventory/CollectorAccess.php',
        'tools/hardware-inventory/Prepare-Agent.php', 'tools/hardware-inventory/Test-InventoryReadiness.php',
        'tests/test_hwi_agent_transport_settings_static.py', 'tests/test_hwi_agent_transport_runtime.php',
        'tests/fixtures/hwi-agent-transport-test-ca.pem',
        'docs/HARDWARE-INVENTORY-1.63.13-RELEASE-FA.md', 'docs/hardware-inventory/RELEASE-ACCEPTANCE-1.63.13-FA.md',
        'docs/hardware-inventory/AGENT-HANDOFF-1.63.13-FA.md',
        PREFIX + 'README-FA.md',
        'docs/HARDWARE-INVENTORY-1.63.13-INSTALL-GUIDE-FA.md',
        'docs/HARDWARE-INVENTORY-1.63.13-AGENT-FA.md',
        'docs/HARDWARE-INVENTORY-1.63.13-QUICKSTART-FA.md',
        'docs/HARDWARE-INVENTORY-EXACT-STEPS-FA.md',
        'docs/HARDWARE-INVENTORY-SIMPLE-FA.md',
        'docs/releases/INSTALL-1.63.13-COMPLETE-FA.md',
        'downloads/CHANGE-REPORT-FA-1.63.13-hardware-inventory-cumulative.md',
    ):
        files[path] = (ROOT / path).read_bytes()
    files['00-INSTALL-GUIDE-FA.md'] = files['docs/HARDWARE-INVENTORY-1.63.13-INSTALL-GUIDE-FA.md']
    if files['food-ticket-web/assets/food-order.css'] != files['assets/food-order.css']:
        raise ValueError('Food order CSS mirror differs from package stylesheet')
    files['tools/build_release_1_63_13.py'] = Path(__file__).read_bytes()
    release_header = files['tools/release-1.63.13-files.txt'].decode('utf-8').splitlines()[0]
    nl = chr(10)
    files['tools/release-1.63.13-files.txt'] = (release_header + nl + nl.join(sorted(files)) + nl).encode('utf-8')
    manifest.update(name=NAME[:-4], revision=f'complete-hwi-{REVISION}', release_status=STATUS,
                    description=(f'Complete HWI {REVISION.upper()}; ' + ('includes the Windows x64 Agent rebuilt from source with .NET SDK 10 and a valid Authenticode signature (no timestamp).' if source == 'rebuilt-sdk10' else 'includes the verified R16 Windows x64 Agent without rebuilding it (no Authenticode signature).') + ' Final delivery R26: one-click readiness activation — the WinRM/SMB/RPC readiness buttons now run Prepare-HwiTarget.ps1 against the target computers over WMI/RPC and really open TCP 5985/445/135; target-side links land on the real #prepare-targets section; preparation results show only the error code and message (no PowerShell stack trace or server path); when WinRM is already open, TCP 445/135 are checked and their firewall rules are added over WinRM; plus R25: XAMPP detection under Apache module + robust root-CA store on Windows; restored in-app admin server automation (TCP 443 firewall, TLS certificate install, Agent signing) with all required files included; fixed TLS install when invoked from running Apache (AP_PARENT_PID); portable for any domain or network (no test-environment identifiers in code, tests, docs or previews), signed Agent and collectors, in-app TLS certificate and Agent signing, selected-host deployment, 79-field profiles, handover form, complete 0-to-100 install/usage guide and all attachments. No new migrations.'),
                    agent_provenance=source, agent_transport_settings=True,
                    title='به‌روزرسانی تجمیعی ۱٫۶۳٫۱۳ — تحویل نهایی HWI R26',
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
    parser.add_argument('base', nargs='?', default=ROOT / 'downloads/ticket-update-1.63.13-complete-hwi-r16.zip')
    parser.add_argument('output', nargs='?', default=ROOT / 'downloads')
    parser.add_argument('stage', type=Path)
    parser.add_argument('--agent-publish', type=Path)
    args = parser.parse_args()
    build(args.base, args.output, args.stage, args.agent_publish)


if __name__ == '__main__':
    main()
