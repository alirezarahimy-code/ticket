<?php
declare(strict_types=1);

/**
 * Hardware Inventory-owned Active Directory discovery and network reachability.
 * Only shared application configuration/database adapters are consumed; no
 * legacy domain-scan page, queue, or asset table is required.
 */
function hwi_domain_timeout_ms(): int
{
    $value = (int) setting('hwi_domain_timeout', '2500');
    return $value >= 500 && $value <= 30000 ? $value : 2500;
}

function hwi_domain_run_processes(array $jobs, int $concurrency, int $timeoutSec): array
{
    $results = [];
    $running = [];
    $queue = array_keys($jobs);
    $tmpDir = sys_get_temp_dir();
    $concurrency = max(1, $concurrency);
    $timeoutSec = max(1, $timeoutSec);
    $baseEnv = null;
    if (!function_exists('proc_open')) {
        foreach ($queue as $key) {
            $results[$key] = ['code' => -1, 'out' => '', 'err' => 'proc_open is disabled in PHP', 'timed_out' => false, 'started' => false];
        }
        return $results;
    }
    while ($queue !== [] || $running !== []) {
        while ($queue !== [] && count($running) < $concurrency) {
            $key = array_shift($queue);
            $job = $jobs[$key];
            $out = tempnam($tmpDir, 'itsm');
            $err = tempnam($tmpDir, 'itsm');
            if ($out === false || $err === false) {
                if (is_string($out)) @unlink($out);
                if (is_string($err)) @unlink($err);
                $results[$key] = ['code' => -1, 'out' => '', 'err' => 'temp file creation failed', 'timed_out' => false, 'started' => false];
                continue;
            }
            $env = null;
            if (!empty($job['env'])) {
                if ($baseEnv === null) {
                    $baseEnv = getenv();
                }
                $env = array_merge(is_array($baseEnv) ? $baseEnv : [], $job['env']);
            }
            $pipes = [];
            $proc = @proc_open($job['cmd'], [0 => ['pipe', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']], $pipes, null, $env);
            if (!is_resource($proc)) {
                @unlink($out);
                @unlink($err);
                $results[$key] = ['code' => -1, 'out' => '', 'err' => 'proc_open failed', 'timed_out' => false, 'started' => false];
                continue;
            }
            if (isset($pipes[0]) && is_resource($pipes[0])) {
                fclose($pipes[0]);
            }
            $running[$key] = ['proc' => $proc, 'out' => $out, 'err' => $err, 'deadline' => microtime(true) + $timeoutSec];
        }
        foreach ($running as $key => $info) {
            $status = proc_get_status($info['proc']);
            $timedOut = false;
            if (!empty($status['running'])) {
                if (microtime(true) <= $info['deadline']) {
                    continue;
                }
                // proc_terminate only signals the direct child; the PowerShell child
                // processes it spawned (Invoke-Command, robocopy) would keep running.
                $pid = (int) ($status['pid'] ?? 0);
                if ($pid > 0 && PHP_OS_FAMILY === 'Windows') {
                    @exec('taskkill /F /T /PID ' . $pid . ' 2>NUL');
                }
                @proc_terminate($info['proc'], 9);
                $timedOut = true;
            }
            $code = $timedOut ? -1 : (int) ($status['exitcode'] ?? -1);
            @proc_close($info['proc']);
            $outText = (string) @file_get_contents($info['out']);
            $errText = (string) @file_get_contents($info['err']);
            @unlink($info['out']);
            @unlink($info['err']);
            $results[$key] = ['code' => $code, 'out' => $outText, 'err' => $errText, 'timed_out' => $timedOut, 'started' => true];
            unset($running[$key]);
        }
        if ($running !== []) {
            usleep(40000);
        }
    }
    return $results;
}

function hwi_domain_resolve_ipv4(string $host): string
{
    if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return $host;
    }
    $ip = @gethostbyname($host);
    return ($ip !== $host && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) ? $ip : '';
}

function hwi_domain_ping_command(string $target, int $timeoutMs): array
{
    if (PHP_OS_FAMILY === 'Windows') {
        return ['ping', '-4', '-n', '1', '-w', (string) $timeoutMs, $target];
    }
    return ['ping', '-4', '-c', '1', '-W', (string) max(1, (int) ceil($timeoutMs / 1000)), $target];
}

function hwi_domain_icmp_round(array $targets, int $timeoutMs): array
{
    $jobs = [];
    foreach ($targets as $key => $target) {
        $jobs[$key] = ['cmd' => hwi_domain_ping_command($target, $timeoutMs)];
    }
    $results = hwi_domain_run_processes($jobs, 48, max(8, (int) ceil($timeoutMs / 1000) + 8));
    $answer = [];
    foreach ($targets as $key => $_target) {
        $row = $results[$key] ?? null;
        $answer[$key] = $row !== null && $row['started'] && !$row['timed_out'] && preg_match('/ttl\s*=/i', $row['out']) === 1;
    }
    return $answer;
}

function hwi_domain_tcp_probe(array $targets, array $ports, int $timeoutMs): array
{
    $up = [];
    // Windows select() commonly has a 64-socket FD_SET limit. Four ports per
    // host therefore means at most 12 hosts (48 sockets) per select batch.
    // The old implementation opened every socket for every selected computer
    // at once, which could make stream_select fail and mark healthy hosts offline.
    $hostBatches = array_chunk($targets, 12, true);
    if ($hostBatches === []) return $up;
    $perBatchSeconds = max(0.10, min($timeoutMs / 1000, 20.0 / count($hostBatches)));

    foreach ($hostBatches as $batch) {
        $pending = [];
        $seq = 0;
        try {
            foreach ($batch as $key => $ip) {
                foreach ($ports as $port) {
                    $errno = 0;
                    $error = '';
                    $socket = @stream_socket_client(
                        'tcp://' . $ip . ':' . (int) $port,
                        $errno,
                        $error,
                        0,
                        STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT
                    );
                    if ($socket) {
                        stream_set_blocking($socket, false);
                        $pending[$seq++] = ['key' => $key, 'socket' => $socket];
                    }
                }
            }

            $deadline = microtime(true) + $perBatchSeconds;
            while ($pending !== [] && microtime(true) < $deadline) {
                $read = null;
                $write = [];
                $except = [];
                foreach ($pending as $id => $row) {
                    if (isset($up[$row['key']])) {
                        fclose($row['socket']);
                        unset($pending[$id]);
                        continue;
                    }
                    $write[$id] = $row['socket'];
                    $except[$id] = $row['socket'];
                }
                if ($write === []) break;

                $left = max(0.0, $deadline - microtime(true));
                $ready = @stream_select($read, $write, $except, 0, (int) min(100000, $left * 1000000));
                if ($ready === false) {
                    // A failed select must not poison the whole device batch.
                    // Close this small batch and let ICMP/other ports decide.
                    break;
                }
                foreach ($except as $id => $_socket) {
                    if (isset($pending[$id])) {
                        fclose($pending[$id]['socket']);
                        unset($pending[$id]);
                    }
                }
                foreach ($write as $id => $socket) {
                    if (!isset($pending[$id])) continue;
                    $peer = @stream_socket_get_name($socket, true);
                    if ($peer !== false && $peer !== '') $up[$pending[$id]['key']] = true;
                    fclose($socket);
                    unset($pending[$id]);
                }
            }
        } catch (Throwable $exception) {
            app_error_log('[domain-scan] tcp probe batch: ' . $exception->getMessage());
        }

        foreach ($pending as $row) {
            if (is_resource($row['socket'])) @fclose($row['socket']);
        }
    }

    return $up;
}

function hwi_domain_ping_hosts(array $hosts, array $fallbackIps = []): array
{
    $clean = [];
    foreach ($hosts as $host) {
        $host = trim((string) $host);
        if ($host !== '' && preg_match('/^[A-Za-z0-9._-]+$/', $host)) {
            $clean[strtolower($host)] = $host;
        }
    }
    if ($clean === []) {
        return [];
    }
    if (function_exists('set_time_limit')) {
        @set_time_limit(300);
    }
    $timeout = hwi_domain_timeout_ms();
    $results = array_fill_keys(array_keys($clean), false);

    foreach (hwi_domain_icmp_round($clean, $timeout) as $key => $ok) {
        if ($ok) {
            $results[$key] = true;
        }
    }

    // سیستم‌های بی‌پاسخ: IP واقعی را پیدا کن (DNS، و اگر نام حل نشد IP ثبت‌شده در شناسنامه)
    $budgetEnd = microtime(true) + 20.0;
    $ipTargets = [];
    $viaFallback = [];
    foreach ($clean as $key => $host) {
        if ($results[$key] || microtime(true) > $budgetEnd) {
            continue;
        }
        $ip = hwi_domain_resolve_ipv4($host);
        if ($ip === '') {
            $stored = trim((string) ($fallbackIps[$key] ?? ''));
            if ($stored !== '' && filter_var($stored, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $ip = $stored;
                $viaFallback[$key] = $stored;
            }
        }
        if ($ip !== '') {
            $ipTargets[$key] = $ip;
        }
    }
    if ($viaFallback !== []) {
        foreach (hwi_domain_icmp_round($viaFallback, $timeout) as $key => $ok) {
            if ($ok) {
                $results[$key] = true;
                unset($ipTargets[$key]);
            }
        }
    }
    $tcpTargets = [];
    foreach ($ipTargets as $key => $ip) {
        if (!$results[$key]) {
            $tcpTargets[$key] = $ip;
        }
    }
    if ($tcpTargets !== []) {
        foreach (hwi_domain_tcp_probe($tcpTargets, [445, 135, 3389, 5985], min(2500, max(800, $timeout))) as $key => $_up) {
            $results[$key] = true;
        }
    }
    return $results;
}

function hwi_domain_ad_time(string $value): ?string
{
    $value = trim($value);
    if ($value === '' || !ctype_digit($value)) {
        return null;
    }
    $filetime = (float) $value;
    if ($filetime <= 0.0) {
        return null;
    }
    $unix = ($filetime / 10000000.0) - 11644473600.0;
    if ($unix <= 0.0 || $unix > 4102444800.0) {
        return null;
    }
    return date('Y-m-d H:i:s', (int) $unix);
}

function hwi_ldap_domain_computers(int $limit = 0): array
{
    if (!function_exists('ldap_connect')) {
        throw new RuntimeException('افزونهٔ LDAP در PHP فعال نیست.');
    }
    $host = trim((string) ldap_cfg('host', ''));
    $baseDn = trim((string) ldap_cfg('base_dn', ''));
    if ($host === '' || $baseDn === '') {
        throw new RuntimeException('آدرس کنترلر و Base DN دامین را در تنظیمات وارد کنید.');
    }
    $ssl = (bool) ldap_cfg('ssl', false);
    $port = (int) ldap_cfg('port', $ssl ? 636 : 389);
    if ($port < 1 || $port > 65535) $port = $ssl ? 636 : 389;
    // PHP ignores the separate $port argument when a URI is given, so the port must be inside the URI.
    $connection = @ldap_connect(($ssl ? 'ldaps://' : 'ldap://') . $host . ':' . $port);
    if (!$connection) {
        throw new RuntimeException('اتصال به کنترلر دامین برقرار نشد.');
    }
    ldap_set_option($connection, LDAP_OPT_PROTOCOL_VERSION, 3);
    ldap_set_option($connection, LDAP_OPT_REFERRALS, 0);
    if (defined('LDAP_OPT_NETWORK_TIMEOUT')) { @ldap_set_option($connection, LDAP_OPT_NETWORK_TIMEOUT, 10); }
    if (defined('LDAP_OPT_TIMELIMIT')) { @ldap_set_option($connection, LDAP_OPT_TIMELIMIT, 10); }
    $bindDn = (string) ldap_cfg('bind_dn', '');
    if ($bindDn !== '' && !@ldap_bind($connection, $bindDn, (string) ldap_cfg('bind_password', ''))) {
        throw new RuntimeException('ورود حساب سرویس LDAP ناموفق بود.');
    }
    $filter = '(&(objectCategory=computer)(objectClass=computer))';
    $attributes = ['dNSHostName', 'name', 'operatingSystem', 'operatingSystemVersion', 'distinguishedName', 'description', 'lastLogonTimestamp', 'userAccountControl'];
    $modernPaging = defined('LDAP_CONTROL_PAGEDRESULTS') && function_exists('ldap_parse_result');
    $legacyPaging = function_exists('ldap_control_paged_result') && function_exists('ldap_control_paged_result_response');
    if (!$modernPaging && !$legacyPaging) {
        ldap_unbind($connection);
        throw new RuntimeException('نسخهٔ PHP/LDAP از صفحه‌بندی استاندارد Active Directory پشتیبانی نمی‌کند؛ برای جلوگیری از نمایش فهرست ناقص، دریافت متوقف شد.');
    }
    $computers = [];
    $cookie = '';
    do {
        if ($modernPaging) {
            $controls = [['oid' => LDAP_CONTROL_PAGEDRESULTS, 'iscritical' => true, 'value' => ['size' => 500, 'cookie' => $cookie]]];
            $search = @ldap_search($connection, $baseDn, $filter, $attributes, 0, 0, 0, LDAP_DEREF_NEVER, $controls);
        } else {
            if (!@ldap_control_paged_result($connection, 500, false, $cookie)) {
                ldap_unbind($connection);
                throw new RuntimeException('درخواست صفحه‌بندی Active Directory ناموفق بود؛ فهرست ناقص نمایش داده نمی‌شود.');
            }
            $search = @ldap_search($connection, $baseDn, $filter, $attributes);
        }
        if (!$search) {
            ldap_unbind($connection);
            throw new RuntimeException('جست‌وجوی کامپیوترهای دامین ناموفق بود.');
        }
        $entries = ldap_get_entries($connection, $search);
        for ($index = 0; $index < (int) ($entries['count'] ?? 0); $index++) {
            $entry = $entries[$index];
            $hostname = trim((string) ($entry['dnshostname'][0] ?? ''));
            if ($hostname === '') {
                $hostname = trim((string) ($entry['name'][0] ?? ''));
            }
            if ($hostname === '') {
                continue;
            }
            $computers[] = [
                'hostname' => $hostname,
                'name' => trim((string) ($entry['name'][0] ?? $hostname)),
                'dn' => (string) ($entry['distinguishedname'][0] ?? ''),
                'os' => (string) ($entry['operatingsystem'][0] ?? ''),
                'os_version' => (string) ($entry['operatingsystemversion'][0] ?? ''),
                'description' => (string) ($entry['description'][0] ?? ''),
                'last_logon' => hwi_domain_ad_time((string) ($entry['lastlogontimestamp'][0] ?? '')),
                'enabled' => (((int) ($entry['useraccountcontrol'][0] ?? 0)) & 2) !== 2,
            ];
            if ($limit > 0 && count($computers) >= $limit) {
                break 2;
            }
        }
        if ($modernPaging) {
            $errorCode = 0; $matchedDn = ''; $errorMessage = ''; $referrals = []; $responseControls = [];
            if (!@ldap_parse_result($connection, $search, $errorCode, $matchedDn, $errorMessage, $referrals, $responseControls) || $errorCode !== 0) {
                ldap_unbind($connection);
                throw new RuntimeException('دریافت صفحهٔ بعدی Active Directory ناموفق بود؛ فهرست ناقص نمایش داده نمی‌شود.');
            }
            $cookie = (string) ($responseControls[LDAP_CONTROL_PAGEDRESULTS]['value']['cookie'] ?? '');
        } else {
            $estimated = 0;
            if (!@ldap_control_paged_result_response($connection, $search, $cookie, $estimated)) {
                ldap_unbind($connection);
                throw new RuntimeException('دریافت صفحهٔ بعدی Active Directory ناموفق بود؛ فهرست ناقص نمایش داده نمی‌شود.');
            }
        }
    } while ($cookie !== '');
    ldap_unbind($connection);
    usort($computers, static fn (array $a, array $b): int => strcasecmp($a['hostname'], $b['hostname']));
    return $computers;
}

/** Restrict POSTed checkboxes to the exact AD rows rendered in this user's current session. */
function hwi_domain_selected_from_discovery(array $postedHosts, array $discoveredComputers): array
{
    $available = [];
    foreach ($discoveredComputers as $computer) {
        if (!is_array($computer)) continue;
        $host = trim((string) ($computer['hostname'] ?? ''));
        if ($host !== '' && preg_match('/^[A-Za-z0-9._-]{1,190}$/', $host)) {
            $available[strtolower($host)] = $host;
        }
    }
    $selected = [];
    foreach ($postedHosts as $host) {
        $key = strtolower(trim((string) $host));
        if ($key === '') continue;
        if (!isset($available[$key])) {
            throw new RuntimeException('انتخاب ارسالی در فهرست دامنهٔ همین نشست وجود ندارد؛ فهرست را تازه‌سازی و دوباره انتخاب کنید.');
        }
        $selected[$key] = $available[$key];
    }
    if ($selected === []) throw new RuntimeException('ابتدا حداقل یک رایانه را تیک بزنید.');
    return array_values($selected);
}

function hwi_domain_discover(int $limit = 10000): array
{
    $limit = max(1, min(10000, $limit));
    $computers = hwi_ldap_domain_computers($limit);
    // Discovery is LDAP-only. Network probes must never run for every AD computer;
    // they are dispatched explicitly for the user's checked selection.
    foreach ($computers as &$pc) {
        $pc['online'] = null;
        $pc['scanned_at'] = null;
    }
    unset($pc);
    return $computers;
}

/** Reuse the module's last known device IP when AD DNS cannot resolve a selected host. */
function hwi_domain_last_known_ips(array $hosts): array
{
    $clean = array_values(array_unique(array_filter(array_map(
        static fn($host): string => strtolower(trim((string) $host)),
        $hosts
    ), static fn(string $host): bool => $host !== '')));
    if ($clean === []) return [];
    $pdo = db();
    $placeholders = implode(',', array_fill(0, count($clean), '?'));
    $sql = 'SELECT a.hostname, s.payload_json
        FROM hardware_inventory_agents a
        JOIN hardware_inventory_snapshots s ON s.id = (
            SELECT s2.id FROM hardware_inventory_snapshots s2
            WHERE s2.agent_id = a.id ORDER BY s2.captured_at DESC, s2.id DESC LIMIT 1
        )
        WHERE LOWER(a.hostname) IN (' . $placeholders . ')';
    $query = $pdo->prepare($sql);
    $query->execute($clean);
    $fallback = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $payload = json_decode((string) ($row['payload_json'] ?? ''), true);
        if (!is_array($payload)) continue;
        $adapters = is_array($payload['network_adapters'] ?? null) ? $payload['network_adapters'] : [];
        $candidates = [];
        foreach ($adapters as $adapter) {
            if (!is_array($adapter)) continue;
            $ips = array_values(array_filter(array_map(
                static fn($ip): string => trim((string) $ip),
                (array) ($adapter['IPAddress'] ?? [])
            ), static fn(string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                && strncmp($ip, '169.254.', 8) !== 0
                && !str_starts_with($ip, '127.')));
            foreach ($ips as $ip) $candidates[] = ['ip' => $ip, 'gateway' => !empty($adapter['DefaultIPGateway'])];
        }
        usort($candidates, static fn(array $a, array $b): int => (int) $b['gateway'] <=> (int) $a['gateway']);
        if ($candidates !== []) $fallback[strtolower((string) $row['hostname'])] = $candidates[0]['ip'];
    }
    return $fallback;
}

/** Probe only checked AD computers, after revalidating them against the live directory. */
function hwi_domain_probe_selected(array $selectedHosts): array
{
    $selected = [];
    foreach ($selectedHosts as $host) {
        $host = trim((string) $host);
        if ($host !== '' && preg_match('/^[A-Za-z0-9._-]{1,190}$/', $host)) {
            $selected[strtolower($host)] = $host;
        }
    }
    if ($selected === []) {
        throw new RuntimeException('ابتدا حداقل یک رایانه را برای بررسی وضعیت شبکه انتخاب کنید.');
    }
    if (count($selected) > 5000) {
        throw new RuntimeException('برای هر نوبت حداکثر ۵۰۰۰ رایانه را انتخاب کنید.');
    }

    $verified = [];
    foreach (hwi_ldap_domain_computers(10000) as $pc) {
        $key = strtolower((string) ($pc['hostname'] ?? ''));
        if ($key !== '' && isset($selected[$key])) $verified[$key] = (string) $pc['hostname'];
    }
    if (count($verified) !== count($selected)) {
        throw new RuntimeException('فهرست Active Directory تغییر کرده است؛ فهرست را تازه‌سازی و دوباره انتخاب کنید.');
    }

    // Critical contract: only the verified checked hosts are passed to the network probe.
    $fallbackIps = hwi_domain_last_known_ips(array_values($verified));
    $reachability = hwi_domain_ping_hosts(array_values($verified), $fallbackIps);
    $scannedAt = date('Y-m-d H:i:s');
    $results = [];
    foreach ($verified as $key => $hostname) {
        $results[$key] = [
            'hostname' => $hostname,
            'online' => (bool) ($reachability[$key] ?? false),
            'scanned_at' => $scannedAt,
        ];
    }
    return $results;
}

/** Build the HTTPS API URL used by the remotely installed Windows Agent. */
/** Absolute path of the published Agent executable, or '' when the build is not deployed. */
function hwi_agent_package_path(): string
{
    return __DIR__ . DIRECTORY_SEPARATOR . 'agent' . DIRECTORY_SEPARATOR . 'publish'
        . DIRECTORY_SEPARATOR . 'win-x64' . DIRECTORY_SEPARATOR . 'HardwareInventory.Agent.exe';
}

/** True when a usable Agent package sits next to the module (needed for remote install). */
function hwi_agent_package_ready(): bool
{
    $path = hwi_agent_package_path();
    return is_file($path) && is_readable($path);
}

function hwi_domain_agent_endpoint(): string
{
    $configured = trim((string) setting('hwi_agent_endpoint', ''));
    if ($configured !== '') {
        $parts = parse_url($configured);
        if (!is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || trim((string) ($parts['host'] ?? '')) === ''
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || !str_ends_with(strtolower((string) ($parts['path'] ?? '')), '/api/hardware-inventory.php')) {
            throw new RuntimeException('نشانی API ذخیره‌شده باید HTTPS معتبر و با مسیر /api/hardware-inventory.php باشد.');
        }
        return $configured;
    }

    $https = function_exists('hwi_is_https') ? hwi_is_https()
        : (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off');
    if (!$https) {
        throw new RuntimeException('برای ثبت هویت Agent و ساخت نشانی API، صفحه را با HTTPS معتبر باز کنید.');
    }
    $host = trim((string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? ''));
    if (preg_match('/^(?:[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?|\[[0-9A-Fa-f:.]+\])(?::([0-9]{1,5}))?$/D', $host, $m) !== 1
        || (!str_starts_with($host, '[') && str_contains($host, '..'))
        || (isset($m[1]) && ((int) $m[1] < 1 || (int) $m[1] > 65535))) {
        throw new RuntimeException('نام میزبان HTTPS سامانه معتبر نیست؛ مقدار hwi_agent_endpoint را در تنظیمات وارد کنید.');
    }
    $hostOnly = strtolower(trim((string) (parse_url('https://' . $host, PHP_URL_HOST) ?? '')));
    if (in_array($hostOnly, ['localhost', '127.0.0.1', '::1', '[::1]'], true)) {
        throw new RuntimeException('نشانی localhost برای Agentهای دیگر مناسب نیست؛ از نام DNS استفاده کنید که گواهی HTTPS آن معتبر باشد.');
    }
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/hardware-inventory.php'));
    if ($script === '' || $script[0] !== '/' || preg_match('#^/[A-Za-z0-9._/-]+$#D', $script) !== 1
        || basename($script) !== 'hardware-inventory.php' || in_array('..', explode('/', $script), true)) {
        throw new RuntimeException('مسیر عمومی سامانه نامعتبر است؛ hwi_agent_endpoint را در تنظیمات وارد کنید.');
    }
    $base = dirname($script);
    $base = $base === '.' || $base === '/' ? '' : rtrim($base, '/');
    return 'https://' . $host . $base . '/api/hardware-inventory.php';
}

/** Deploy and start the persistent Agent only on checked, verified, reachable hosts. */
function hwi_domain_deploy_selected(array $selectedHosts, array $credentials, array $user): array
{
    $secureRequest = function_exists('hwi_is_https')
        ? hwi_is_https()
        : ((!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || strtolower((string) ($_SERVER['REQUEST_SCHEME'] ?? '')) === 'https');
    if (!$secureRequest) throw new RuntimeException('ورود رمز حساب نصب فقط از صفحهٔ HTTPS مجاز است.');
    if (count($selectedHosts) > 900) throw new RuntimeException('برای هر نوبت حداکثر ۹۰۰ رایانه را انتخاب کنید.');
    if (PHP_OS_FAMILY !== 'Windows') {
        throw new RuntimeException('استقرار خودکار SMB روی میزبان PHP ویندوزی اجرا می‌شود؛ روی Linux باید Agent با بستهٔ نصب ویندوزی روی مقصد نصب شود.');
    }
    $username = trim((string) ($credentials['username'] ?? ''));
    $password = (string) ($credentials['password'] ?? '');
    if ($username === '' || $password === '') throw new RuntimeException('برای نصب Agent، حساب دامنه دارای دسترسی Administrator روی رایانه‌های انتخاب‌شده لازم است.');
    $script = __DIR__ . '/agent/deploy-via-smb.ps1';
    $publish = __DIR__ . '/agent/publish/win-x64';
    if (!is_file($script) || !hwi_agent_package_ready()) {
        throw new RuntimeException('بستهٔ Agent ویندوز x64 روی سرور سامانه نصب نشده است؛ پوشهٔ publish/win-x64 را از بستهٔ کامل در modules/hardware-inventory/agent قرار دهید.');
    }
    $endpoint = hwi_domain_agent_endpoint();
    if (!preg_match('#^https://#i', $endpoint)) {
        throw new RuntimeException('نشانی API برای Agent باید HTTPS معتبر باشد؛ گواهی TLS را نصب و اعتماد CA را پیکربندی کنید.');
    }
    // A code-signing certificate is optional: when it is absent the deployment pins the
    // SHA-256 of the published executable and the installer verifies it before touching
    // the service. Both paths are recorded in the audit trail.
    $signerThumbprint = strtoupper(preg_replace('/\\s+/', '', (string) (getenv('HWI_AGENT_SIGNER_THUMBPRINT') ?: '')));
    $useSignature = (bool) preg_match('/^[A-F0-9]{40}$/', $signerThumbprint);
    if (!$useSignature) $signerThumbprint = '';
    $packageSha256 = (string) @hash_file('sha256', $publish . DIRECTORY_SEPARATOR . 'HardwareInventory.Agent.exe');
    if (!$useSignature && !preg_match('/^[a-f0-9]{64}$/', $packageSha256)) {
        throw new RuntimeException('بستهٔ Agent روی سرور قابل خواندن نیست؛ فایل HardwareInventory.Agent.exe در publish/win-x64 را بررسی کنید.');
    }

    $probe = hwi_domain_probe_selected($selectedHosts);
    $onlineHosts = [];
    $offline = [];
    foreach ($probe as $row) {
        if (!empty($row['online'])) $onlineHosts[] = (string) $row['hostname'];
        else $offline[] = ['hostname'=>(string)$row['hostname'],'status'=>'offline','message'=>'در شبکه پاسخ نداد؛ نصب و استخراج اجرا نشد.'];
    }
    if ($onlineHosts === []) return ['results'=>$offline,'tokens'=>[],'online'=>0,'offline'=>count($offline)];

    $registration = hwi_domain_register_selected($onlineHosts, $user, true);
    $tokensByHost = [];
    foreach ($registration['tokens'] as $tokenRow) $tokensByHost[strtolower((string)$tokenRow['hostname'])] = $tokenRow;
    $results = $offline;
    foreach ((array) ($registration['errors'] ?? []) as $registrationError) {
        $results[] = ['hostname'=>(string)($registrationError['hostname'] ?? ''),'status'=>'failed','message'=>(string)($registrationError['message'] ?? 'Agent enrollment was blocked.')];
    }
    $eventPdo = db();
    foreach ((array) ($registration['errors'] ?? []) as $registrationError) {
        if (!empty($registrationError['id'])) {
            hwi_record_event($eventPdo, (int)$registrationError['id'], 'agent_remote_deployment_blocked', ['hostname'=>(string)($registrationError['hostname'] ?? ''),'reason'=>'agent_disabled'], (int)($user['id'] ?? 0) ?: null);
        }
    }
    if ($tokensByHost === []) return ['results'=>$results,'tokens'=>[],'online'=>count($onlineHosts),'offline'=>count($offline)];
    $powershellRoot = (string) (getenv('SystemRoot') ?: getenv('windir') ?: 'C:\\Windows');
    $powershell = rtrim($powershellRoot, '\\/') . '\\System32\\WindowsPowerShell\\v1.0\\powershell.exe';
    if (!is_file($powershell)) $powershell = 'powershell.exe';
    $domain = trim((string) ldap_cfg('domain_suffix', ''));
    $login = $username;
    if (strpos($login, '\\') === false && strpos($login, '@') === false && $domain !== '') $login = $domain . '\\' . $login;
    $jobs = [];
    foreach ($tokensByHost as $key => $tokenRow) {
        $jobs[$key] = [
            'cmd'=>array_values(array_filter([
                $powershell,'-NoProfile','-NonInteractive','-ExecutionPolicy','Bypass','-File',$script,
                '-ComputerName',(string)$tokenRow['hostname'],'-AgentId',(string)$tokenRow['uuid'],'-Endpoint',$endpoint,
                '-ExpectedPackageSha256',$packageSha256,
                $useSignature ? '-ExpectedSignerThumbprint' : null,
                $useSignature ? $signerThumbprint : null,
            ], static fn($part): bool => $part !== null && $part !== '')),
            'env'=>['ITSM_SCAN_USER'=>$login,'ITSM_SCAN_PASS'=>$password,'ITSM_HWI_TOKEN'=>(string)$tokenRow['token']],
        ];
    }
    $processResults = hwi_domain_run_processes($jobs, 3, 300);
    $retryTokens = [];
    foreach ($tokensByHost as $key => $tokenRow) {
        $process = $processResults[$key] ?? ['code'=>-1,'out'=>'','err'=>'Agent deployment process did not start.','timed_out'=>false];
        $output = trim((string) $process['out']);
        $output = preg_replace('/^\\xEF\\xBB\\xBF/', '', $output) ?? $output;
        $start = strpos($output, '{');
        $end = strrpos($output, '}');
        $decoded = ($start !== false && $end !== false && $end >= $start)
            ? json_decode(substr($output, $start, $end - $start + 1), true)
            : null;
        $ok = !$process['timed_out'] && (int)$process['code'] === 0 && is_array($decoded) && !empty($decoded['ok']);
        if ($ok) {
            $results[] = ['hostname'=>$tokenRow['hostname'],'status'=>'deployed','message'=>'Agent نصب و سرویس ویندوز راه‌اندازی شد؛ منتظر دریافت اولین شناسنامه باشید.'];
            hwi_record_event($eventPdo, (int)$tokenRow['id'], 'agent_remote_deployment_succeeded', ['hostname'=>(string)$tokenRow['hostname'],'transport'=>stripos($endpoint, 'https://') === 0 ? 'smb-winrm+https' : 'smb-winrm+http','integrity'=>$useSignature ? 'authenticode' : 'sha256','package_sha256'=>$packageSha256,'service_status'=>(string)($decoded['service_status'] ?? 'Running')], (int)($user['id'] ?? 0) ?: null);
        } else {
            $detail = trim((string)($process['err'] ?? ''));
            if ($process['timed_out']) $detail = 'مهلت پنج دقیقه‌ای نصب Agent تمام شد.';
            if ($detail === '') $detail = is_array($decoded) ? (string)($decoded['error'] ?? '') : 'نصب Agent موفق نبود؛ دسترسی SMB، WinRM و عضویت حساب در Administrators محلی مقصد را بررسی کنید.';
            // The token was rotated before the installer ran. If the install fails, the
            // machine is still running the old token, so keep that fallback valid for 30
            // days instead of 7 and say so in the result — a failed deployment must not
            // silently cut a reporting computer off the module.
            $graceExtended = false;
            try {
                $grace = $eventPdo->prepare('UPDATE hardware_inventory_previous_tokens SET expires_at=GREATEST(expires_at, DATE_ADD(NOW(), INTERVAL 30 DAY)) WHERE agent_id=?');
                $grace->execute([(int) $tokenRow['id']]);
                $graceExtended = $grace->rowCount() > 0;
            } catch (Throwable $graceError) {
                if (function_exists('app_error_log')) app_error_log('[hardware-inventory] token grace extension failed (' . get_class($graceError) . ').');
            }
            if ($graceExtended) $detail .= ' — توکن قبلی این دستگاه ۳۰ روز معتبر ماند تا Agent فعلی تا تلاش دوباره از کار نیفتد.';
            $results[] = ['hostname'=>$tokenRow['hostname'],'status'=>'failed','message'=>function_exists('mb_substr')?mb_substr($detail,0,1200):substr($detail,0,1200)];
            hwi_record_event($eventPdo, (int)$tokenRow['id'], 'agent_remote_deployment_failed', ['hostname'=>(string)$tokenRow['hostname'],'transport'=>'smb-winrm','timed_out'=>(bool)$process['timed_out'],'token_grace_extended'=>$graceExtended,'error'=>$detail], (int)($user['id'] ?? 0) ?: null);
            $retryTokens[] = $tokenRow;
        }
    }
    return ['results'=>$results,'tokens'=>$retryTokens,'online'=>count($onlineHosts),'offline'=>count($offline)];
}

/**
 * Keep only what the discovery table renders when the list is parked in $_SESSION.
 * Ten thousand full LDAP rows bloated the session file; these seven keys are the
 * whole contract between the discovery form and the view.
 */
function hwi_domain_session_rows(array $rows): array
{
    $keys = array_flip(['hostname', 'name', 'enabled', 'dn', 'os', 'os_version', 'online', 'scanned_at']);
    $compact = [];
    foreach ($rows as $row) {
        if (!is_array($row)) continue;
        $compact[] = array_intersect_key($row, $keys);
    }
    return $compact;
}

/** Create module-owned Agent identities for selected, freshly verified AD computers. */
function hwi_domain_register_selected(array $selectedHosts, array $user, bool $rotateExisting = false): array
{
    $selected = [];
    foreach ($selectedHosts as $host) {
        $host = trim((string) $host);
        if ($host !== '' && preg_match('/^[A-Za-z0-9._-]{1,190}$/', $host)) {
            $selected[strtolower($host)] = $host;
        }
    }
    if ($selected === []) throw new RuntimeException('حداقل یک رایانه معتبر انتخاب کنید.');

    $directory = [];
    foreach (hwi_ldap_domain_computers(10000) as $pc) {
        $key = strtolower((string) ($pc['hostname'] ?? ''));
        if ($key !== '' && isset($selected[$key])) $directory[$key] = $pc;
    }
    if (count($directory) !== count($selected)) {
        throw new RuntimeException('فهرست دامنه تغییر کرده است؛ صفحه را تازه‌سازی و رایانه‌ها را دوباره انتخاب کنید.');
    }

    $pdo = db();
    $created = [];
    $tokens = [];
    $errors = [];
    $pdo->beginTransaction();
    try {
        foreach ($directory as $key => $pc) {
            $hostname = (string) $pc['hostname'];
            $find = $pdo->prepare('SELECT id,agent_uuid,token_hash,is_enabled FROM hardware_inventory_agents WHERE hostname=? LIMIT 1 FOR UPDATE');
            $find->execute([$hostname]);
            $existing = $find->fetch(PDO::FETCH_ASSOC);
            if (empty($pc['enabled'])) {
                $errors[] = ['id'=>(int)($existing['id'] ?? 0),'hostname'=>$hostname,'message'=>'حساب رایانه در Active Directory غیرفعال است؛ نصب Agent انجام نشد.'];
                continue;
            }
            $token = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
            $label = 'AD: ' . (string)($pc['name'] ?? $hostname);
            if ($existing) {
                $id = (int) $existing['id'];
                if ((int) ($existing['is_enabled'] ?? 0) !== 1) {
                    $errors[] = ['id'=>$id,'hostname'=>$hostname,'message'=>'Agent این رایانه غیرفعال/لغوشده است؛ برای جلوگیری از فعال‌سازی ناخواسته، نصب رد شد.'];
                    continue;
                }
                if (!$rotateExisting) {
                    $created[] = ['id'=>$id,'hostname'=>$hostname,'existing'=>true];
                    continue;
                }
                $oldHash = (string) ($existing['token_hash'] ?? '');
                if (preg_match('/^[a-f0-9]{64}$/i', $oldHash)) {
                    $pdo->prepare('INSERT INTO hardware_inventory_previous_tokens (agent_id,token_hash,expires_at) VALUES (?,?,DATE_ADD(NOW(), INTERVAL 7 DAY)) ON DUPLICATE KEY UPDATE expires_at=VALUES(expires_at)')
                        ->execute([$id, $oldHash]);
                }
                $pdo->prepare('UPDATE hardware_inventory_agents SET token_hash=?,token_label=? WHERE id=?')
                    ->execute([hash('sha256',$token), function_exists('mb_substr')?mb_substr($label,0,120):substr($label,0,120), $id]);
                hwi_record_event($pdo,$id,'agent_token_rotated_from_ad',['hostname'=>$hostname,'rollback_grace_days'=>7],(int)($user['id']??0)?:null);
                $created[] = ['id'=>$id,'hostname'=>$hostname,'existing'=>true];
                $tokens[] = ['id'=>$id,'uuid'=>(string)$existing['agent_uuid'],'hostname'=>$hostname,'token'=>$token];
                continue;
            }
            $uuid = sprintf('%04x%04x-%04x-4%03x-%04x-%04x%04x%04x', random_int(0,65535), random_int(0,65535), random_int(0,65535), random_int(0,4095), random_int(0,16383)|32768, random_int(0,65535), random_int(0,65535), random_int(0,65535));
            $pdo->prepare('INSERT INTO hardware_inventory_agents (agent_uuid,hostname,token_hash,token_label,is_enabled) VALUES (?,?,?,?,1)')
                ->execute([$uuid,$hostname,hash('sha256',$token),function_exists('mb_substr')?mb_substr($label,0,120):substr($label,0,120)]);
            $id = (int)$pdo->lastInsertId();
            hwi_record_event($pdo,$id,'agent_created_from_ad',['hostname'=>$hostname,'distinguished_name'=>(string)($pc['dn']??'')],(int)($user['id']??0)?:null);
            $created[] = ['id'=>$id,'hostname'=>$hostname,'existing'=>false];
            $tokens[] = ['id'=>$id,'uuid'=>$uuid,'hostname'=>$hostname,'token'=>$token];
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return ['devices'=>$created,'tokens'=>$tokens,'errors'=>$errors];
}
