<?php
declare(strict_types=1);

/**
 * Hardware Inventory — pre-flight check (read only).
 *
 * Run this on the server BEFORE and AFTER a deployment. It answers one question:
 * "will extraction work here, or what is missing?"
 *
 *   php tools/hardware-inventory/Test-InventoryReadiness.php
 *   php tools/hardware-inventory/Test-InventoryReadiness.php --json
 *
 * It writes nothing to the database and prints no secrets. Exit codes:
 *   0 = all required checks pass
 *   1 = at least one required check fails
 *   2 = warning only (the module works, but something is not ready)
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__, 2) . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/modules/hardware-inventory/Diagnostics.php';
require_once dirname(__DIR__, 2) . '/modules/hardware-inventory/Ingest.php';
$transportHelpers = dirname(__DIR__, 2) . '/modules/hardware-inventory/DomainIntegration.php';
if (is_file($transportHelpers)) require_once $transportHelpers;

$asJson = in_array('--json', array_slice($argv, 1), true);
$rows = [];
$fails = 0;
$warns = 0;

/**
 * @param 'ok'|'warn'|'fail'|'disabled' $state
 */
function hwi_preflight_add(string $group, string $check, string $state, string $detail): void
{
    global $rows, $fails, $warns;
    $rows[] = ['group' => $group, 'check' => $check, 'state' => $state, 'detail' => $detail];
    if ($state === 'fail') $fails++;
    if ($state === 'warn') $warns++;
}

function hwi_preflight_disabled_functions(): array
{
    $raw = (string) ini_get('disable_functions');
    return array_values(array_filter(array_map('trim', explode(',', $raw))));
}

// ---------------------------------------------------------------- runtime
$group = 'سرور و PHP';
hwi_preflight_add($group, 'نسخهٔ PHP', version_compare(PHP_VERSION, '8.1.0', '>=') ? 'ok' : 'fail', PHP_VERSION);

foreach (['pdo_mysql' => 'اتصال دیتابیس', 'openssl' => 'HTTPS و امضای توکن', 'json' => 'سند شناسنامه', 'curl' => 'بررسی آنلاین‌بودن'] as $ext => $why) {
    hwi_preflight_add($group, 'افزونهٔ ' . $ext, extension_loaded($ext) ? 'ok' : 'fail', $why);
}

$disabled = hwi_preflight_disabled_functions();
$execOk = function_exists('exec') && !in_array('exec', $disabled, true);
hwi_preflight_add($group, 'تابع exec (ping)', $execOk ? 'ok' : 'warn', $execOk ? 'ستون «وضعیت شبکه» کار می‌کند' : 'exec بسته است؛ آنلاین/آفلاین بررسی نمی‌شود');

// LDAP is only needed for domain discovery (list of AD computers + AD attributes).
$ldapOk = extension_loaded('ldap');
hwi_preflight_add($group, 'افزونهٔ ldap (کشف دامنه)', $ldapOk ? 'ok' : 'fail', $ldapOk ? 'فهرست رایانه‌های دامنه خوانده می‌شود' : 'بدون ldap فهرست دامنه و فیلدهای AD خالی می‌مانند؛ Collector/Agent مستقل از آن کار می‌کند');

$versionFile = dirname(__DIR__, 2) . '/VERSION';
$version = is_file($versionFile) ? trim((string) file_get_contents($versionFile)) : '';
hwi_preflight_add($group, 'نسخهٔ سامانه', $version !== '' ? 'ok' : 'warn', $version !== '' ? $version : 'فایل VERSION خوانده نشد');

// ---------------------------------------------------------------- database
$group = 'دیتابیس و ساختار';
$pdo = null;
try {
    $pdo = db();
    $pdo->query('SELECT 1');
    hwi_preflight_add($group, 'اتصال دیتابیس', 'ok', 'برقرار است');
} catch (Throwable $e) {
    hwi_preflight_add($group, 'اتصال دیتابیس', 'fail', 'اتصال برقرار نشد؛ تا این رفع نشود هیچ بررسی دیگری معنا ندارد');
}

if ($pdo instanceof PDO) {
    try {
        $status = hwi_installation_status($pdo);
        hwi_preflight_add($group, 'جدول‌ها و ستون‌های ماژول', $status['ok'] ? 'ok' : 'fail', $status['ok'] ? 'همهٔ جدول‌ها و ستون‌های لازم موجود است' : implode('؛ ', $status['reasons']));
        if ($status['unrecorded'] !== []) {
            hwi_preflight_add($group, 'مهاجرت‌های ثبت‌نشده', 'warn', 'در schema_updates نیست: ' . implode(', ', $status['unrecorded']));
        } else {
            hwi_preflight_add($group, 'مهاجرت‌های ثبت‌نشده', 'ok', 'مهاجرت‌های ۰۴۳ تا ۰۵۰ و ۰۵۲ ثبت شده‌اند');
        }
    } catch (Throwable $e) {
        hwi_preflight_add($group, 'جدول‌ها و ستون‌های ماژول', 'fail', 'بررسی ساختار شکست خورد');
    }

    try {
        $counts = [];
        foreach (['hardware_inventory_agents', 'hardware_inventory_snapshots', 'hardware_inventory_profiles'] as $table) {
            $counts[$table] = (int) $pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
        }
        hwi_preflight_add($group, 'دادهٔ موجود', 'ok', 'Agent: ' . $counts['hardware_inventory_agents'] . ' | شناسنامه: ' . $counts['hardware_inventory_snapshots'] . ' | پروفایل: ' . $counts['hardware_inventory_profiles']);

        $noIndex = (int) $pdo->query("SELECT COUNT(*) FROM hardware_inventory_snapshots WHERE COALESCE(search_text,'') = ''")->fetchColumn();
        hwi_preflight_add($group, 'ایندکس جست‌وجو', $noIndex === 0 ? 'ok' : 'warn', $noIndex === 0 ? 'همهٔ شناسنامه‌ها ایندکس دارند' : $noIndex . ' شناسنامه بدون ایندکس؛ php tools/maintain-hardware-inventory.php --backfill-search --execute');

        $dupHosts = (int) $pdo->query("SELECT COUNT(*) FROM (SELECT hostname FROM hardware_inventory_agents WHERE hostname IS NOT NULL AND hostname <> '' GROUP BY hostname HAVING COUNT(*) > 1) d")->fetchColumn();
        hwi_preflight_add($group, 'میزبان تکراری', $dupHosts === 0 ? 'ok' : 'warn', $dupHosts === 0 ? 'هر میزبان یک Agent دارد' : $dupHosts . ' میزبان از بیش از یک Agent شناسنامه دارند');
    } catch (Throwable $e) {
        hwi_preflight_add($group, 'خواندن داده', 'warn', 'پرس‌وجوی آماری اجرا نشد (جدول خالی یا ساختار ناقص)');
    }
}

// ---------------------------------------------------------------- agent package
$group = 'بستهٔ Agent';
$agentExe = dirname(__DIR__, 2) . '/modules/hardware-inventory/agent/publish/win-x64/HardwareInventory.Agent.exe';
$manifestPath = dirname($agentExe) . '/agent-manifest.json';
hwi_preflight_add($group, 'فایل اجرایی', is_file($agentExe) ? 'ok' : 'fail', is_file($agentExe) ? 'HardwareInventory.Agent.exe موجود است' : 'غایب؛ با build-agent.ps1 بسازید و در publish/win-x64 بگذارید');

if (is_file($agentExe) && is_file($manifestPath)) {
    $manifest = json_decode((string) file_get_contents($manifestPath), true);
    if (!is_array($manifest)) {
        hwi_preflight_add($group, 'agent-manifest.json', 'fail', 'فایل قابل خواندن نیست؛ پاک‌سازی و build دوباره لازم است');
    } else {
        $declared = (string) ($manifest['version'] ?? '');
        hwi_preflight_add($group, 'نسخهٔ بسته', $version === '' || $declared === $version ? 'ok' : 'warn', 'بسته: ' . $declared . ' | سامانه: ' . ($version ?: 'نامشخص'));

        $expected = strtolower((string) ($manifest['exe_sha256'] ?? ''));
        $actual = strtolower((string) hash_file('sha256', $agentExe));
        hwi_preflight_add($group, 'هش اجرایی', $expected !== '' && hash_equals($expected, $actual) ? 'ok' : 'fail', $expected === $actual ? substr($actual, 0, 16) . '…' : 'اجرایی با manifest نمی‌خواند؛ دوباره build کنید');

        hwi_preflight_add($group, 'امضای دیجیتال', empty($manifest['signed']) ? 'warn' : 'ok', empty($manifest['signed']) ? 'بدون گواهی؛ نصب‌کننده هش را مقایسه می‌کند' : 'امضا شده');
    }
}

$endpoint = '';
if (function_exists('hwi_agent_endpoint_configured') && function_exists('hwi_agent_endpoint_normalize')) {
    try {
        $endpoint = hwi_agent_endpoint_configured();
        if ($endpoint === '') {
            hwi_preflight_add($group, 'نشانی API', 'warn', 'در تنظیمات ماژول ← Agent، HTTPS و گواهی وارد کنید.');
        } else {
            hwi_preflight_add($group, 'نشانی API', 'ok', hwi_agent_endpoint_normalize($endpoint));
        }
    } catch (Throwable $error) {
        hwi_preflight_add($group, 'نشانی API', 'fail', 'نشانی HTTPS نامعتبر است؛ در تنظیمات ماژول ← Agent، HTTPS و گواهی اصلاح کنید.');
    }
}
if (function_exists('hwi_agent_host_configured')) {
    try {
        $host = hwi_agent_host_configured();
        hwi_preflight_add($group, 'نام میزبان', $host === '' ? 'warn' : 'ok', $host ?: 'نام میزبان قابل استخراج نیست.');
    } catch (Throwable $error) {
        hwi_preflight_add($group, 'نام میزبان', 'warn', 'میزبان نامعتبر یا localhost است؛ نام یا IP قابل دسترس رایانه‌ها را وارد کنید.');
    }
}
if (function_exists('hwi_agent_root_ca_path')) {
    $rootPath = hwi_agent_root_ca_path();
    if ($rootPath !== '') hwi_preflight_add($group, 'گواهی ریشه HTTPS', 'ok', $rootPath);
    elseif ($endpoint !== '') hwi_preflight_add($group, 'گواهی ریشه HTTPS', 'warn', 'گواهی ریشه را در تنظیمات بارگذاری کنید.');
}
hwi_preflight_add($group, 'سیاست حمل‌ونقل', 'ok', 'فقط HTTPS اجباری؛ HTTP پشتیبانی نمی‌شود و اعتبارسنجی گواهی خاموش نمی‌شود');

$proxyHelpers = dirname(__DIR__, 2) . '/modules/hardware-inventory/TrustedProxy.php';
if (is_file($proxyHelpers)) {
    require_once $proxyHelpers;
    $group = 'پراکسی و TLS';
    try {
        $proxyPolicy = hwi_proxy_policy_parse(hwi_proxy_policy_value());
        $forwarded = isset($_SERVER['HTTP_X_FORWARDED_FOR']) || isset($_SERVER['HTTP_X_FORWARDED_PROTO']);
        $peerTrusted = hwi_proxy_peer_trusted((string) ($_SERVER['REMOTE_ADDR'] ?? ''), hwi_proxy_policy_value());
        hwi_preflight_add($group, 'پراکسی مورداعتماد', $forwarded && !$peerTrusted ? 'warn' : 'ok',
            $forwarded && !$peerTrusted ? 'هدر پراکسی از همتای مورداعتماد نیامده و نادیده گرفته می‌شود.'
                : count($proxyPolicy) . ' ورودی معتبر؛ بررسی فقط محلی است.');
    } catch (Throwable $error) {
        hwi_preflight_add($group, 'پراکسی مورداعتماد', 'warn', 'فهرست پراکسی نامعتبر است و پذیرفته نمی‌شود.');
    }
}

$networkChecks = dirname(__DIR__, 2) . '/modules/hardware-inventory/ExtractionReadiness.php';
$signingChecks = dirname(__DIR__, 2) . '/modules/hardware-inventory/AgentSigning.php';
if (is_file($networkChecks) && is_file($signingChecks) && function_exists('hwi_agent_endpoint_configured')) {
    require_once $signingChecks;
    require_once $networkChecks;
    foreach (hwi_extraction_readiness() as [$label, $status, $message]) {
        hwi_preflight_add('شبکه و استخراج', $label, $status, $message);
    }
}

// ---------------------------------------------------------------- ingest
$group = 'دریافت شناسنامه';
try {
    $inbox = hwi_inbox_dir();
    $writable = is_dir($inbox) && is_writable($inbox);
    hwi_preflight_add($group, 'پوشهٔ ورودی', $writable ? 'ok' : 'fail', $inbox . ($writable ? '' : ' — قابل نوشتن نیست'));
    hwi_preflight_add($group, 'محافظت از پوشه', is_file($inbox . '/.htaccess') ? 'ok' : 'warn', is_file($inbox . '/.htaccess') ? 'فایل‌های JSON از وب سرو نمی‌شوند' : 'فایل محافظ .htaccess ساخته نشد');
    hwi_preflight_add($group, 'فایل در انتظار', 'ok', (string) hwi_inbox_pending($inbox) . ' فایل آمادهٔ پردازش');
} catch (Throwable $e) {
    hwi_preflight_add($group, 'پوشهٔ ورودی', 'warn', 'مسیر پوشهٔ ورودی ساخته یا خوانده نشد');
}

hwi_preflight_add($group, 'صف آزمایشی استقرار', 'disabled', 'غیرفعال؛ هیچ وظیفهٔ زمان‌بندی‌شده‌ای برای آن نسازید. مسیر نصب معمول Agent مستقل است.');

// ---------------------------------------------------------------- output
if ($asJson) {
    echo json_encode(['fail' => $fails, 'warn' => $warns, 'checks' => $rows], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), PHP_EOL;
} else {
    $group = '';
    foreach ($rows as $row) {
        if ($row['group'] !== $group) {
            $group = $row['group'];
            echo PHP_EOL . '== ' . $group . ' ==' . PHP_EOL;
        }
        $mark = ['ok' => '[OK]  ', 'warn' => '[WARN]', 'fail' => '[FAIL]', 'disabled' => '[OFF] '][$row['state']];
        echo $mark . ' ' . $row['check'] . ': ' . $row['detail'] . PHP_EOL;
    }
    echo PHP_EOL . 'خلاصه: ' . count(array_filter($rows, static fn(array $row): bool => $row['state'] === 'ok')) . ' سالم، ' . $warns . ' هشدار، ' . $fails . ' ایراد' . PHP_EOL;
    if ($fails === 0 && $warns === 0) echo 'نتیجه: آمادهٔ استقرار.' . PHP_EOL;
    elseif ($fails === 0) echo 'نتیجه: کار می‌کند؛ هشدارها را ببینید.' . PHP_EOL;
    else echo 'نتیجه: استقرار نکنید تا ایرادها رفع شوند.' . PHP_EOL;
}

exit($fails > 0 ? 1 : ($warns > 0 ? 2 : 0));
