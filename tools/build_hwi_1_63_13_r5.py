#!/usr/bin/env python3
"""Build R5 from the verified R4 archive, without overlaying a working tree."""
import hashlib
import io
import json
from pathlib import Path
import re
import zipfile

ROOT = Path(__file__).resolve().parents[1]
DOWNLOAD = ROOT / 'downloads'
STEM = 'ticket-update-1.63.13-hardware-inventory-r25-cutover-'
BASE = DOWNLOAD / (STEM + 'r4-20261206.zip')
TARGET = DOWNLOAD / (STEM + 'r5-20261206.zip')
REPORT = 'CHANGE-REPORT-FA-1.63.13-hwi-r25-cutover-r5.md'
HWI = 'modules/hardware-inventory/'
TOOLS = 'tools/hardware-inventory/'


def sha(data):
    return hashlib.sha256(data).hexdigest()


def main():
    raw = BASE.read_bytes()
    assert sha(raw) == '78ca883fd5021756551d5aa85cc9f109372f4e6c586a53b74df22054f8c61962'
    with zipfile.ZipFile(io.BytesIO(raw)) as z:
        m = json.loads(z.read('manifest.json'))
        f = {p: z.read('files/' + p) for p in m['files']}
        sql = {p: z.read('migrations/' + p) for p in m['migrations']}
    assert all(sha(f[p]) == m['sha256'][p] for p in f)
    assert len(sql) == 9
    assert all(v == f['migrations/' + p] for p,v in sql.items())
    del f['migrations/041-food-monthly-prices-and-leftover-allocations.sql']
    assert {p[11:] for p in f if p.startswith('migrations/')} == set(sql)

    def get(p):
        return f[p].decode('utf-8-sig').replace('\r\n','\n')

    def put(p, s):
        f[p] = s.encode()

    def change(p, old, new):
        s = get(p)
        if s.count(old) != 1:
            raise ValueError((p,old,s.count(old)))
        put(p,s.replace(old,new,1))

    # Replace old script paths instead of omitting them: an install over R4
    # would otherwise keep the previous copies that can register the task/key.
    for p in ['Initialize-DeploymentQueueKey.ps1','Register-Deployment-WorkerTask.ps1']:
        put(TOOLS+p, "# Tombstone for installations that still have the experimental queue tools.\r\n"
            "Write-Error 'The experimental Hardware Inventory deployment queue is disabled. No changes were made.'\r\nexit 2\r\n")
    p=TOOLS+'Test-InventoryReadiness.php'
    s=get(p)
    a=s.index('$worker = dirname(__DIR__, 2)')
    b=s.index('// ---------------------------------------------------------------- output',a)
    put(p,s[:a]+"hwi_preflight_add($group, 'صف آزمایشی استقرار', 'disabled', 'غیرفعال؛ هیچ وظیفهٔ زمان‌بندی‌شده‌ای برای آن نسازید. مسیر نصب معمول Agent مستقل است.');\n\n"+s[b:])
    change(p,"'warn'|'fail' $state", "'warn'|'fail'|'disabled' $state")
    change(p,"'fail' => '[FAIL]'", "'fail' => '[FAIL]', 'disabled' => '[OFF] '")
    change(p,"(count($rows) - $fails - $warns)", "count(array_filter($rows, static fn(array $row): bool => $row['state'] === 'ok'))")

    p='cron/hwi_switch_scan.php'
    s=get(p)
    a=s.index('/**'); b=s.index('*/',a)+2
    put(p,s[:a]+'''/**
 * Administrator-invoked SNMP refresh for authorized switches. The panel never
 * launches it. Read-only credentials must be configured server-side; there are
 * no implicit communities. An explicit host list does not expand to a subnet.
 */'''+s[b:])
    p=HWI+'SwitchSnmp.php'
    s=get(p)
    a=s.index('/**'); b=s.index('*/',a)+2
    s=s[:a]+'''/**
 * Optional administrator-invoked SNMP v1/v2c lookup for MAC-to-port links.
 * No automatic panel execution and no default communities. Use explicit
 * server-side configuration and only authorized read-only switch credentials.
 */'''+s[b:]
    a=s.index('/**\n * Start one background scan')
    put(p,s[:a]+'''/** Compatibility no-op; panel requests do not launch SNMP tasks. */
function hwi_switch_auto_refresh(): void {}
''')

    # Move the already-proven R4 accounting boundary into a testable helper.
    p='api/hardware-inventory.php'
    s=get(p)
    a=s.index('function hwi_rate_limit('); b=s.index('/** Bound the decoded',a)
    rate=s[a:b]
    s=s[:a]+s[b:]
    s=s.replace("header('Content-Type: application/json; charset=utf-8');", "require_once dirname(__DIR__) . '/modules/hardware-inventory/RateLimit.php';\nheader('Content-Type: application/json; charset=utf-8');",1)
    a=s.index('    $ip = hwi_client_ip();'); b=s.index("    hwi_security_log('agent_ip_rate_limit_unavailable');",a)
    s=s[:a]+"    $requestAllowed = hwi_count_ip_attempt($pdo, hwi_client_ip());\n} catch (Throwable $error) {\n"+s[b:]
    put(p,s)
    put(HWI+'RateLimit.php','<?php\ndeclare(strict_types=1);\n\n'+rate+'''/** Charge and commit before body validation or any ingest transaction. */
function hwi_count_ip_attempt(PDO $pdo, string $ip): bool
{
    if ($pdo->inTransaction()) throw new LogicException('IP accounting requires an independent transaction.');
    $pdo->beginTransaction();
    try {
        $allowed = hwi_rate_limit($pdo, 'ip', hash('sha256', $ip), 300) !== 0;
        $pdo->commit();
        return $allowed;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}
''')
    p='tests/test_hardware_inventory_contract.php'
    s=get(p).replace("explode('function hwi_rate_limit', explode('function hwi_security_log'", "explode('function hwi_validate_payload_tree', explode('function hwi_security_log'")
    old=next(line for line in s.splitlines() if "API enforces per-agent and per-IP rate limits" in line)
    put(p,s.replace(old,old.replace("str_contains($api, 'hwi_rate_limit($pdo, \\'ip\\', hash(\\'sha256\\', $ip), 300')", "str_contains($api, 'hwi_count_ip_attempt($pdo, hwi_client_ip())') && str_contains($read('modules/hardware-inventory/RateLimit.php'), \"'ip', hash('sha256', \\$ip), 300\")")))
    p='tests/test_hwi_handover_print_runtime.php'
    change(p,"$ipWrite = strpos($apiSource, '$requestAllowed = hwi_rate_limit(');\n$ipCommit = strpos($apiSource, '$pdo->commit();', $ipWrite);\n$bodyRead = strpos($apiSource, \"file_get_contents('php://input')\");\n$ingestStart = strpos($apiSource, '$pdo->beginTransaction();', $ipCommit);\n$check($ipWrite < $ipCommit && $ipCommit < $bodyRead && $bodyRead < $ingestStart,", "$ipWrite = strpos($apiSource, '$requestAllowed = hwi_count_ip_attempt(');\n$bodyRead = strpos($apiSource, \"file_get_contents('php://input')\");\n$ingestStart = strpos($apiSource, '$pdo->beginTransaction();');\n$check($ipWrite !== false && $bodyRead !== false && $ingestStart !== false && $ipWrite < $bodyRead && $bodyRead < $ingestStart,")

    p='tests/test_hwi_release_package.php'
    s=get(p).replace('1.63.10','1.63.12').replace('1.63.9','1.63.11').replace('eight-migration','nine-migration')
    s=s.replace("    '050-hardware-inventory-handovers.sql',", "    '050-hardware-inventory-handovers.sql',\n    '052-hardware-inventory-switches.sql',")
    s=s.replace("    if (!is_file($stage . '/migrations/' . $migration)) throw new RuntimeException('Updater stage is missing migration ' . $migration);", "    $primary = $stage . '/migrations/' . $migration;\n    $recovery = $stage . '/files/migrations/' . $migration;\n    if (!is_file($primary) || !is_file($recovery) || hash_file('sha256', $primary) !== hash_file('sha256', $recovery)) {\n        throw new RuntimeException('Missing or inconsistent recovery migration ' . $migration);\n    }")
    s=s.replace("$bad->deleteName('migrations/048-hardware-inventory-view-permission-dependency.sql');", "$bad->deleteName('migrations/052-hardware-inventory-switches.sql');")
    put(p,s)
    for p, base, target in [('test_hwi_updater_apply.php','1.63.11','1.63.12'), ('test_hwi_updater_1_63_13_apply.php','1.63.10','1.63.13'), ('test_hwi_updater_base_apply.php','1.63.13','1.63.14')]:
        p='tests/'+p
        s=get(p)
        # Abort before touching a DB on an incompatible modern package.
        index=s.index('$host = getenv(')
        guard='''// Historical regression fixture; this is not the R5 apply test.
$metadataZip = new ZipArchive();
if ($metadataZip->open($zipPath) !== true) throw new RuntimeException('Cannot open ZIP.');
$metadata = json_decode((string) $metadataZip->getFromName('manifest.json'), true);
$metadataZip->close();
if (($metadata['version'] ?? null) !== 'TARGET' || version_compare((string) ($metadata['requires_version'] ?? '0'), 'BASE', '>')) {
    fwrite(STDERR, "Historical BASE -> TARGET fixture; for current ZIPs use tests/test_hwi_r5_apply.php.\\n");
    exit(2);
}
'''.replace('TARGET',target).replace('BASE',base)
        put(p,s[:index]+guard+s[index:])
    for name in ['test_hwi_r5_apply.php','test_hwi_r5_rate_limit.php']:
        f['tests/'+name]=(ROOT/'tools/hwi_cutover'/name).read_bytes()

    p='README.md'
    s=get(p)
    lines=s.splitlines(keepends=True)
    assert lines[2].startswith('نسخه تحویل فعلی: `1.63.12`')
    lines[2]='نسخه تحویل فعلی: `1.63.13` (R5)، ماژول مستقل موجودی سخت‌افزار و نرم‌افزار بر پایهٔ `1.63.12-r25` نهایی. [راهنمای بسته](downloads/'+REPORT+').\n'
    put(p,''.join(lines))
    for p in ['docs/HARDWARE-INVENTORY-1.63.13-RELEASE-FA.md','docs/hardware-inventory/RELEASE-ACCEPTANCE-1.63.13-FA.md']:
        put(p,'> **سند تاریخی r5/r6 اولیه، نه بازبینی R5 سازگار با r25.** برای پیش‌نیاز، مهاجرت‌ها و آزمون‌های بستهٔ جاری به `downloads/'+REPORT+'` مراجعه کنید.\n\n'+get(p))
    p=HWI+'Views.php'
    s=get(p)
    a=s.index('/** Fleet-wide software aggregate. Cached on disk')
    b=s.index('function hwi_software_aggregate',a)
    put(p,s[:a]+'/** Aggregate software from current snapshots; no cross-request cache. */\n'+s[b:])
    change('lib/release-notes.php','r25-cutover-r4','r25-cutover-r5')
    doc=(DOWNLOAD/REPORT).read_bytes()
    f['00-INSTALL-1.63.13-FA.txt']=doc
    f['downloads/'+REPORT]=doc
    del f['downloads/'+REPORT.replace('cutover-r5','cutover-r4')]
    # Actual install file list, explicitly marking disabled compatibility files.
    p='tools/release-1.63.13-files.txt'
    lines=['# R5 install payload. [disabled] = compatibility placeholder; do not schedule.']
    for name in sorted(f):
        disabled=any(name.endswith(x) for x in ('DeploymentQueue.php','Initialize-DeploymentQueueKey.ps1','Register-Deployment-WorkerTask.ps1','run-hardware-inventory-deployment-worker.php'))
        lines.append(('# [disabled] ' if disabled else '')+name)
    put(p,'\n'.join(lines)+'\n')
    m.update(name=TARGET.stem,revision='r25-cutover-r5',files=sorted(f),sha256={p:sha(f[p]) for p in sorted(f)},
             description='Independent HWI update for the finalized 1.63.12 r25 base; R5 operator guidance, regression and apply-fixture updates.')
    files={**{'files/'+p:v for p,v in f.items()}, **{'migrations/'+p:v for p,v in sql.items()}, 'manifest.json':(json.dumps(m,ensure_ascii=False,indent=2)+'\n').encode()}
    with zipfile.ZipFile(TARGET,'w') as z:
        for p,v in sorted(files.items()):
            info=zipfile.ZipInfo(p,(2026,12,6,0,0,0)); info.external_attr=0o644<<16
            z.writestr(info,v,compress_type=zipfile.ZIP_DEFLATED,compresslevel=6)
    h=sha(TARGET.read_bytes())
    TARGET.with_suffix('.zip.sha256').write_text(f'{h}  {TARGET.name}\n')
    print(TARGET.name,len(f),h)

if __name__=='__main__':
    main()
