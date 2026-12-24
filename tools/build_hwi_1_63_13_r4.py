#!/usr/bin/env python3
"""Build R4 from the exact R3 artifact; no files from the local application tree."""
import hashlib
import io
import json
from pathlib import Path
import re
import zipfile

ROOT = Path(__file__).resolve().parents[1]
DOWNLOAD = ROOT / 'downloads'
R3 = DOWNLOAD / 'ticket-update-1.63.13-hardware-inventory-r25-cutover-r3-20261206.zip'
R4 = DOWNLOAD / R3.name.replace('cutover-r3', 'cutover-r4')
HWI = 'modules/hardware-inventory/'
SWITCH = '052-hardware-inventory-switches.sql'

def sha(data):
    return hashlib.sha256(data).hexdigest()


def main():
    source = R3.read_bytes()
    assert sha(source) == '633117d28c37c8db5f291c0d29852d9f854f15c6b360615a80aea4a88b7ee74e'
    with zipfile.ZipFile(io.BytesIO(source)) as archive:
        data = {name: archive.read(name) for name in archive.namelist()}
    m = json.loads(data.pop('manifest.json'))
    for f, h in m['sha256'].items():
        assert sha(data['files/' + f]) == h

    def get(path):
        return data['files/' + path].decode('utf-8-sig').replace('\r\n', '\n')

    def put(path, text):
        data['files/' + path] = text.encode()

    def change(path, before, after):
        s = get(path)
        if s.count(before) != 1:
            raise ValueError((path, before, s.count(before)))
        put(path, s.replace(before, after, 1))

    # IP throttling commits independently of validation and the ingest transaction.
    api = 'api/hardware-inventory.php'
    s = get(api)
    a = s.index('    /* Apply an IP-level limit')
    b = s.index('    /* Lock the Agent row', a)
    s = s[:a] + s[b:]
    a = s.index('$length = (int)')
    s = s[:a] + '''// Count HTTPS POST attempts before reading the body. There is deliberately no
// shared ingest transaction: a validation or authentication failure cannot undo it.
try {
    $pdo = db();
    $ip = hwi_client_ip();
    $pdo->beginTransaction();
    $requestAllowed = hwi_rate_limit($pdo, 'ip', hash('sha256', $ip), 300) !== 0;
    $pdo->commit();
} catch (Throwable $error) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    hwi_security_log('agent_ip_rate_limit_unavailable');
    hwi_reply(503, ['ok'=>false,'error'=>'rate_limit_unavailable']);
}
if (!$requestAllowed) {
    hwi_security_log('agent_ip_rate_limited');
    hwi_reply(429, ['ok'=>false,'error'=>'rate_limit_exceeded']);
}

''' + s[a:]
    put(api, s)

    migrations = []
    for name in m['migrations']:
        key = 'migrations/' + name
        if name.startswith(('042-', '051-')):
            del data[key]
            data.pop("files/" + key, None)
            continue
        assert (43 <= int(name[:3]) <= 50) or name == SWITCH
        data['files/' + key] = data[key]
        migrations.append(name)
    assert len(migrations) == 9
    p = HWI + 'Diagnostics.php'
    change(p, "        '050-hardware-inventory-handovers.sql',", "        '050-hardware-inventory-handovers.sql',\n        '" + SWITCH + "',")
    change(p, "        'hardware_inventory_rate_limits',", "        'hardware_inventory_rate_limits',\n        'hardware_inventory_switches',\n        'hardware_inventory_switch_links',")
    change(p, "        ['hardware_inventory_profiles', 'profile_json'],", "        ['hardware_inventory_profiles', 'profile_json'],\n" + ''.join(f"        ['{table}', '{column}'],\n" for table, columns in [('hardware_inventory_switch_links', ['mac','ip','switch_ip','switch_name','switch_port','switch_port_desc','updated_at']), ('hardware_inventory_switches',['switch_ip','community','version','system_name','system_description','last_seen_at','created_at'])] for column in columns).rstrip())
    p = 'tools/hardware-inventory/Test-InventoryReadiness.php'
    change(p, 'همهٔ مهاجرت‌های ۰۴۳ تا ۰۵۰ ثبت شده‌اند', 'مهاجرت‌های ۰۴۳ تا ۰۵۰ و ۰۵۲ ثبت شده‌اند')
    p = HWI + 'Page.php'
    change(p, 'مهاجرت‌های 043 تا 050 را', 'مهاجرت‌های 043 تا 050 و 052 را')
    change(p, 'این ماژول جداول مستقل دارد و جدول قدیمی assets را تغییر نمی‌دهد.', 'شناسنامه‌ها در جداول مستقل ذخیره می‌شوند. پل اختیاری «سیستم مرتبط» می‌تواند فهرست قدیمی assets را به‌روز کند.')
    change(p, 'ثبت فرم تحویل ناموفق بود؛ جدول فرم‌ها را بررسی کنید.', 'فرم تحویل ثبت نشد. دوباره تلاش کنید؛ اگر خطا ادامه داشت، گزارش سامانه را بررسی کنید.')
    for p, old, new in [
        (HWI+'README-FA.md', 'هیچ ستون یا رکوردی از جدول قدیمی assets را تغییر نمی‌دهند.', 'پل «سیستم مرتبط» که پیش‌فرض روشن است، می‌تواند رکورد دستگاه را در assets ایجاد کند و اطلاعات شبکهٔ آن را به‌روز کند؛ شناسنامه در جداول مستقل می‌ماند.'),
        ('docs/HARDWARE-INVENTORY-1.63.13-ROLLBACK-FA.md', 'ماژول فقط جدول‌های `hardware_inventory_*` را می‌سازد و **هیچ جدول قدیمی (assets، tickets، …) را تغییر نمی‌دهد**. بازگشت کامل، بدون خطر برای داده‌های قدیمی انجام می‌شود. این مراحل روی یک نصب واقعی (با فرم «به‌روزرسانی» تیک) اجرا و آزمایش شده‌اند.', 'مهاجرت‌های ماژول جداول `hardware_inventory_*` و مجوزهای آن را آماده می‌کنند. پل فهرست سیستم مرتبط می‌تواند `assets` را به‌روز کند. بازگردانی فایل‌ها، تغییرات دیتابیس را برنمی‌گرداند؛ برای بازگردانی کامل از پشتیبان معتبر دیتابیس استفاده کنید.')]:
        change(p,old,new)

    # Keep SNMP explicit. An explicitly supplied host list never infers a subnet sweep.
    p = HWI + 'SwitchSnmp.php'
    s = get(p)
    a = s.index('function hwi_switch_auto_refresh(): void')
    s = s[:a] + '''function hwi_switch_auto_refresh(): void
{
    // Retained for callers from previous releases; viewing pages never schedules SNMP.
}
'''
    s = s.replace("    $needSubnetScan = !empty($options['discover']) || $known === [];\n    if (($options['discover'] ?? false) || $known === []) {", "    if (!empty($options['discover']) && empty($options['hosts'])) {")
    s = re.sub(r'^    \$needSubnetScan = \$needSubnetScan;.*\n', '', s, flags=re.M)
    anchor = 'function hwi_switch_clean_text(string $value): string'
    s = s.replace(anchor, '''function hwi_switch_truncate(string $value, int $length): string
{
    if (function_exists('mb_substr')) return mb_substr($value, 0, $length, 'UTF-8');
    if (preg_match('/^.{0,' . $length . '}/us', $value, $match) === 1) return $match[0];
    return '';
}

''' + anchor)
    s = re.sub(r"mb_substr\(([^\n]+?), 0, (255|512), 'UTF-8'\)", r'hwi_switch_truncate(\1, \2)', s)
    s = s.replace("if (function_exists('mb_substr')) return hwi_switch_truncate($value, 512);\n    return substr($value, 0, 512);", "return hwi_switch_truncate($value, 512);")
    s = s.replace("    $probeHosts = array_values(array_unique($probeHosts));", "    if (!empty($options['hosts'])) {\n        $probeHosts = array_map('strval', (array) $options['hosts']);\n        $known = array_intersect_key($known, array_fill_keys($probeHosts, true));\n    }\n    $probeHosts = array_values(array_unique($probeHosts));")
    put(p,s)

    # The unfinished queue is retired, not activated. The existing manual workflow stays intact.
    put(HWI+'DeploymentQueue.php', '''<?php
// The experimental asynchronous queue is not part of the installed module.
declare(strict_types=1);
''')
    put('tools/run-hardware-inventory-deployment-worker.php', '''<?php
// Compatibility entry point for schedules left by older packages.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
fwrite(STDERR, "The experimental deployment queue is disabled. Use the documented Agent installer.\\n");
exit(2);
''')

    p = HWI+'Handover.php'
    change(p, "'record_number' => trim((string) ($manual['record_number'] ?? '')),", "'record_number' => $value('record_number') ?: (string) $row['hostname'],")
    change(p, "$row('نام کامپیوتر', (string) ($handover['hostname'] ?? ''))", "$row('نام کامپیوتر', (string) ($handover['hostname'] ?? ''))\n        . $row('شناسهٔ شناسنامه', $value('record_number') ?: (string) ($handover['hostname'] ?? ''))")
    s = get(p)
    a = s.index('    $formNumber = hwi_handover_next_number($pdo);')
    b = s.index('\n}\n', a)
    block = s[a:b]
    block = block[:block.index('    } catch (Throwable) {')] + '''    } catch (Throwable $error) {
        // Only a duplicate unique key is eligible for a fresh-number retry.
        if ($error instanceof PDOException && (int) ($error->errorInfo[1] ?? 0) === 1062) continue;
        if (function_exists('app_error_log')) app_error_log('[hardware-inventory] handover insert failed.');
        return 0;
    }'''
    s = s[:a] + '    for ($attempt = 0; $attempt < 5; $attempt++) {\n' + ''.join('    '+line+'\n' for line in block.splitlines()) + "    }\n    if (function_exists('app_error_log')) app_error_log('[hardware-inventory] handover number contention.');\n    return 0;" + s[b:]
    put(p,s)
    p = 'tools/manage-hardware-inventory-agent.php'
    put(p,get(p).replace(r'\\n',r'\n'))
    # Compute from the current snapshots, including records replaced in place.
    p = HWI+'Views.php'
    s = get(p)
    a = s.index('    $stamp = ', s.index('function hwi_software_aggregate'))
    b = s.index('    $items = [];',a)
    s = s[:a] + s[b:]
    a = s.index('    @file_put_contents($cacheFile,')
    b = s.index('    return $result;',a)
    s = s[:a] + s[b:]
    marker = "    $dir = hwi_inbox_dir();"
    a = s.index(marker,s.index('function hwi_view_settings'))
    s = s[:a] + "    if ($canManage) {\n        $snmpConfigured = function_exists('hwi_switch_communities') && hwi_switch_communities() !== [];\n        echo '<section class=\"card\" style=\"padding:16px\"><h3>وضعیت سوییچ</h3><p>اسکن خودکار غیرفعال است. تنظیمات SNMP فقط سمت سرور نگهداری می‌شوند.</p><p>' . ($snmpConfigured ? 'تنظیمات تعریف شده‌اند.' : 'تنظیمات تعریف نشده‌اند.') . '</p></section>';\n    }\n" + s[a:]
    put(p,s)

    p='tests/test_hardware_inventory_contract.php'
    s=get(p)
    s=s.replace('str_contains($read(\'lib/render.php\'), "user_can(\\$user, \'hardware_inventory.view\')")', 'str_contains($read(\'lib/render.php\'), \'hwi_route_allowed($user)\') && str_contains($read(\'modules/hardware-inventory/LegacyRoutes.php\'), "\'hardware_inventory.view\'")')
    s=s.replace('str_contains($read(\'index.php\'), "=== \'hardware-inventory\'") && str_contains($read(\'index.php\'), \'Location: hardware-inventory.php\')', 'str_contains($read(\'index.php\'), \'hwi_redirect_retired_route();\') && str_contains($read(\'modules/hardware-inventory/LegacyRoutes.php\'), \'Location: \' )')
    a=s.index("$check('module does not write to legacy assets table'")
    b=s.index('\n',a)
    s=s[:a]+"$check('optional assets writes are delegated to the bridge after ingest commit', str_contains($api, 'AssetBridge.php') && strpos($api, '$pdo->commit();', strpos($api, 'INSERT INTO hardware_inventory_nonces')) < strpos($api, 'hwi_assets_sync_payload($pdo, $payload)') && str_contains($read('modules/hardware-inventory/AssetBridge.php'), 'hwi_assets_sync_enabled'));"+s[b:]
    put(p,s)
    p='tests/test_hwi_handover_print_runtime.php'
    s=get(p).replace('final class HwiRuntimeStmt\n','final class HwiRuntimeStmt extends PDOStatement\n').replace('final class HwiRuntimePdo\n','final class HwiRuntimePdo extends PDO\n').replace('execute(array $params = [])','execute(?array $params = null)').replace('fetch(int $mode = 0)','fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0)').replace('fetchAll(int $mode = 0)','fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args)').replace('prepare(string $sql)','prepare(string $sql, array $options = [])').replace('query(string $sql)','query(string $sql, ?int $fetchMode = null, mixed ...$fetchModeArgs)')
    a = s.index('if ($failures !== []) {')
    fixture = (ROOT / 'tools/hwi_cutover/r4-runtime-checks.fragment').read_text()
    put(p,s[:a] + fixture + '\n' + s[a:])
    p='tests/test_hwi_r25_compatibility.php'
    change(p,"count($package['migrations']) === 11", "count($package['migrations']) === 9")
    s=get(p) + '''
foreach ($package['migrations'] as $migration) {
    check_hwi(!in_array('migrations', SYSTEM_UPDATE_PROTECTED, true) && hash_file('sha256', $unpacked.'/files/migrations/'.$migration) === hash_file('sha256', $unpacked.'/migrations/'.$migration), 'recovery copy matches '.$migration);
}
'''
    # Run copy verification before temporary extraction cleanup.
    a=s.index('foreach (new RecursiveIteratorIterator')
    b=s.index('rmdir($stage);',a)+len('rmdir($stage);')
    cleanup=s[a:b]
    put(p,s[:a]+s[b:]+'\n'+cleanup+'\n')
    change('lib/release-notes.php','r25-cutover-r3','r25-cutover-r4')
    report = 'CHANGE-REPORT-FA-1.63.13-hwi-r25-cutover-r4.md'
    doc = (DOWNLOAD / report).read_text()
    put('downloads/'+report,doc)
    put('00-INSTALL-1.63.13-FA.txt',doc)
    data.pop('files/downloads/'+report.replace('cutover-r4','cutover-r3'))
    m.update(name=R4.stem,revision='r25-cutover-r4',migrations=migrations,
             description='Independent HWI fixes; requires the finalized 1.63.12 r25 base. Only HWI SQL migrations are executed.')
    m['files']=sorted(k[6:] for k in data if k.startswith('files/'))
    m['sha256']={f:sha(data['files/'+f]) for f in m['files']}
    data['manifest.json']=(json.dumps(m,ensure_ascii=False,indent=2)+'\n').encode()
    with zipfile.ZipFile(R4,'w') as z:
        for name,value in sorted(data.items()):
            info=zipfile.ZipInfo(name,(2026,12,6,0,0,0))
            info.external_attr=0o644<<16
            z.writestr(info,value,compress_type=zipfile.ZIP_DEFLATED,compresslevel=6)
    digest=sha(R4.read_bytes())
    R4.with_suffix('.zip.sha256').write_text(f'{digest}  {R4.name}\n')
    print(R4.name, len(m['files']), migrations, digest)

if __name__ == '__main__':
    main()
