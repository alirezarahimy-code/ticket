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
                @proc_terminate($info['proc']);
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
    $connection = @ldap_connect(($ssl ? 'ldaps://' : 'ldap://') . $host, (int) ldap_cfg('port', $ssl ? 636 : 389));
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
    if (!function_exists('ldap_control_paged_result') || !function_exists('ldap_control_paged_result_response')) {
        ldap_unbind($connection);
        throw new RuntimeException('نسخهٔ PHP/LDAP از صفحه‌بندی استاندارد Active Directory پشتیبانی نمی‌کند؛ برای جلوگیری از نمایش فهرست ناقص، دریافت متوقف شد.');
    }
    $computers = [];
    $cookie = '';
    do {
        if (!@ldap_control_paged_result($connection, 500, false, $cookie)) {
            ldap_unbind($connection);
            throw new RuntimeException('درخواست صفحه‌بندی Active Directory ناموفق بود؛ فهرست ناقص نمایش داده نمی‌شود.');
        }
        $search = @ldap_search($connection, $baseDn, $filter, $attributes);
        if (!$search) {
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
        $estimated = 0;
        if (!@ldap_control_paged_result_response($connection, $search, $cookie, $estimated)) {
            ldap_unbind($connection);
            throw new RuntimeException('دریافت صفحهٔ بعدی Active Directory ناموفق بود؛ فهرست ناقص نمایش داده نمی‌شود.');
        }
    } while ($cookie !== '');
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
function hwi_domain_agent_endpoint(): string
{
    $configured = trim((string) setting('hwi_agent_endpoint', ''));
    if ($configured !== '') return $configured;
    $host = trim((string) ($_SERVER['SERVER_NAME'] ?? ''));
    $port = (int) ($_SERVER['SERVER_PORT'] ?? 443);
    if ($port > 0 && $port !== 443 && !str_contains($host, ':')) $host .= ':' . $port;
    if ($host === '' || in_array(strtolower($host), ['localhost','127.0.0.1'], true) || !preg_match('/^[A-Za-z0-9.-]+(?::[0-9]{1,5})?$/', $host)) {
        throw new RuntimeException('نشانی HTTPS سامانه مشخص نیست؛ مقدار hwi_agent_endpoint را در تنظیمات وارد کنید.');
    }
    $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || strtolower((string) ($_SERVER['REQUEST_SCHEME'] ?? '')) === 'https';
    if (!$https) throw new RuntimeException('برای نصب Agent از راه دور، نشانی HTTPS سامانه الزامی است.');
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    $base = rtrim(str_replace('\\', '/', dirname($script)), '/.');
    return 'https://' . $host . ($base !== '' ? $base : '') . '/api/hardware-inventory.php';
}

/** Serialize Agent enrollment and deployment registration across web requests. */
function hwi_domain_registration_lock(PDO $pdo): void
{
    $lock = $pdo->query("SELECT GET_LOCK('ticket_hwi_registration_v1', 15)")->fetchColumn();
    if ((int) $lock !== 1) {
        throw new RuntimeException('ثبت هم‌زمان Agentها مشغول است؛ چند لحظه بعد دوباره تلاش کنید.');
    }
}

function hwi_domain_registration_unlock(PDO $pdo): void
{
    try {
        $pdo->query("SELECT RELEASE_LOCK('ticket_hwi_registration_v1')");
    } catch (Throwable) {
        // Connection teardown also releases MySQL advisory locks.
    }
}

/** Create module-owned Agent identities for selected, freshly verified AD computers. */
function hwi_domain_register_selected(
    array $selectedHosts,
    array $user,
    bool $rotateExisting = false,
    bool $manageTransaction = true,
    bool $lockAlreadyHeld = false,
    ?array $directorySnapshot = null,
    ?PDO $pdoOverride = null
): array {
    $selected = [];
    foreach ($selectedHosts as $host) {
        $host = trim((string) $host);
        if ($host !== '' && preg_match('/^[A-Za-z0-9._-]{1,190}$/', $host)) {
            $selected[strtolower($host)] = $host;
        }
    }
    if ($selected === []) throw new RuntimeException('حداقل یک رایانه معتبر انتخاب کنید.');

    $directory = [];
    $directorySnapshot ??= hwi_ldap_domain_computers(10000);
    foreach ($directorySnapshot as $pc) {
        if (!is_array($pc)) continue;
        $key = strtolower((string) ($pc['hostname'] ?? ''));
        if ($key !== '' && isset($selected[$key])) $directory[$key] = $pc;
    }
    if (count($directory) !== count($selected)) {
        throw new RuntimeException('فهرست دامنه تغییر کرده است؛ صفحه را تازه‌سازی و رایانه‌ها را دوباره انتخاب کنید.');
    }

    $pdo = $pdoOverride ?? db();
    $created = [];
    $tokens = [];
    $errors = [];
    $lockAcquired = false;
    if (!$lockAlreadyHeld) {
        hwi_domain_registration_lock($pdo);
        $lockAcquired = true;
    }
    try {
        if ($manageTransaction) {
            $pdo->beginTransaction();
        } elseif (!$pdo->inTransaction()) {
            throw new RuntimeException('ثبت Agent باید داخل تراکنش فراخواننده انجام شود.');
        }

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
        if ($manageTransaction) $pdo->commit();
    } catch (Throwable $e) {
        if ($manageTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    } finally {
        if ($lockAcquired) hwi_domain_registration_unlock($pdo);
    }
    return ['devices'=>$created,'tokens'=>$tokens,'errors'=>$errors];
}
