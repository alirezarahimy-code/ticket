<?php
declare(strict_types=1);

/**
 * Server-side automation used by the settings page: Windows Firewall for the
 * HTTPS endpoint, a local TLS certificate for Apache/XAMPP, and optional
 * internal Agent code signing. Every helper runs a fixed, reviewed PowerShell
 * script from this module; no user input is ever placed in a shell command.
 */

function hwi_server_setup_script_path(string $name): string
{
    return __DIR__ . '/agent/' . $name;
}

/**
 * Run one reviewed server script and decode its single JSON result object.
 *
 * @param string[] $args
 * @return array<string, mixed>
 */
function hwi_server_setup_run(string $script, array $args = [], int $timeoutSeconds = 180): array
{
    if (PHP_OS_FAMILY !== 'Windows') {
        throw new RuntimeException('این عملیات فقط روی سرور ویندوزی (همان میزبان سامانه) قابل اجرا است.');
    }
    $path = hwi_server_setup_script_path($script);
    if (!is_file($path)) {
        throw new RuntimeException('اسکریپت راه‌اندازی سرور پیدا نشد: ' . $script);
    }
    if (!function_exists('proc_open')) {
        throw new RuntimeException('تابع proc_open در PHP فعال نیست؛ راه‌اندازی خودکار سرور ممکن نیست.');
    }
    $root = (string) (getenv('SystemRoot') ?: getenv('windir') ?: 'C:\\Windows');
    $powershell = rtrim($root, "\\/") . '\\System32\\WindowsPowerShell\\v1.0\\powershell.exe';
    if (!is_file($powershell)) $powershell = 'powershell.exe';
    $command = array_merge(
        [$powershell, '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $path],
        array_values(array_map('strval', $args))
    );
    $outFile = tempnam(sys_get_temp_dir(), 'hwi-server-out-');
    $errFile = tempnam(sys_get_temp_dir(), 'hwi-server-err-');
    if ($outFile === false || $errFile === false) {
        if (is_string($outFile)) @unlink($outFile);
        if (is_string($errFile)) @unlink($errFile);
        throw new RuntimeException('ساخت فایل موقت برای اجرای اسکریپت ممکن نشد.');
    }
    $pipes = [];
    $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $errFile, 'w']], $pipes, dirname(__DIR__, 2));
    if (!is_resource($process)) {
        @unlink($outFile);
        @unlink($errFile);
        throw new RuntimeException('اجرای اسکریپت راه‌اندازی سرور ممکن نشد.');
    }
    if (isset($pipes[0]) && is_resource($pipes[0])) fclose($pipes[0]);
    $deadline = microtime(true) + max(10, $timeoutSeconds);
    $exitCode = -1;
    $timedOut = false;
    while (true) {
        $status = proc_get_status($process);
        if (empty($status['running'])) {
            $exitCode = (int) ($status['exitcode'] ?? -1);
            break;
        }
        if (microtime(true) > $deadline) {
            $timedOut = true;
            $pid = (int) ($status['pid'] ?? 0);
            if ($pid > 0) @exec('taskkill /F /T /PID ' . $pid . ' 2>NUL');
            @proc_terminate($process, 9);
            break;
        }
        usleep(120000);
    }
    @proc_close($process);
    $stdout = (string) @file_get_contents($outFile);
    $stderr = (string) @file_get_contents($errFile);
    @unlink($outFile);
    @unlink($errFile);

    $decoded = null;
    $start = strpos($stdout, '{');
    $end = strrpos($stdout, '}');
    if ($start !== false && $end !== false && $end > $start) {
        $decoded = json_decode(substr($stdout, $start, $end - $start + 1), true);
    }
    if (!is_array($decoded)) {
        $detail = trim($stderr) !== '' ? trim($stderr) : trim($stdout);
        $detail = preg_replace('/\s+/', ' ', $detail) ?? $detail;
        if (strlen($detail) > 600) $detail = substr($detail, 0, 600) . '…';
        throw new RuntimeException($timedOut
            ? 'مهلت اجرای اسکریپت راه‌اندازی سرور تمام شد.'
            : 'پاسخ معتبر از اسکریپت راه‌اندازی سرور دریافت نشد' . ($detail !== '' ? ': ' . $detail : '.'));
    }
    if (empty($decoded['ok'])) {
        throw new RuntimeException((string) ($decoded['message'] ?? 'اسکریپت راه‌اندازی سرور عملیات را رد کرد.'));
    }
    return $decoded;
}

/** Open inbound TCP 443 on this Windows server for the HTTPS API. */
function hwi_server_open_https_port(): array
{
    return hwi_server_setup_run('Enable-HwiServerFirewall.ps1', ['-Ports', '443'], 60);
}

/** Strip an optional port and brackets: the TLS certificate needs the host only. */
function hwi_server_tls_host_from_input(string $input): string
{
    $normalized = hwi_agent_host_normalize($input);
    if (str_starts_with($normalized, '[')) {
        $close = strpos($normalized, ']');
        return $close === false ? trim($normalized, '[]') : substr($normalized, 1, $close - 1);
    }
    $first = strpos($normalized, ':');
    return ($first !== false && $first === strrpos($normalized, ':')) ? substr($normalized, 0, $first) : $normalized;
}

/** Detect the local XAMPP root, including when PHP runs as an Apache module. */
function hwi_server_xampp_root(): string
{
    $candidates = [];
    $configured = trim((string) (getenv('HWI_XAMPP_ROOT') ?: ''));
    if ($configured !== '') $candidates[] = $configured;
    foreach ([PHP_BINARY, PHP_BINDIR] as $source) {
        if (!is_string($source) || $source === '') continue;
        $dir = str_replace('\\', '/', $source);
        if (is_file($source)) $dir = dirname($dir);
        // Walk up from common locations: php/, apache/bin/, apache/, bin/.
        for ($i = 0; $i < 4; $i++) {
            $candidates[] = $dir;
            $base = basename($dir);
            if ($base === 'php' || $base === 'bin' || $base === 'apache') {
                $dir = dirname($dir);
            } else {
                break;
            }
        }
    }
    // The project usually lives in <xampp>/htdocs/<app>, so walk up from this module.
    $moduleDir = str_replace('\\', '/', __DIR__);
    $dir = $moduleDir;
    for ($i = 0; $i < 5; $i++) {
        $dir = dirname($dir);
        $candidates[] = $dir;
    }
    $seen = [];
    foreach ($candidates as $candidate) {
        $candidate = rtrim(str_replace('\\', '/', $candidate), '/');
        if ($candidate === '' || isset($seen[$candidate])) continue;
        $seen[$candidate] = true;
        if (is_dir($candidate . '/apache/bin') && is_file($candidate . '/apache/bin/httpd.exe')) {
            return $candidate;
        }
    }
    return '';
}

/** Generate a local TLS certificate and bind it to Apache/XAMPP when present. */
function hwi_server_install_tls(string $host): array
{
    $host = hwi_server_tls_host_from_input($host);
    $certs = dirname(__DIR__, 2) . '/storage/certs';
    $args = ['-SubjectHost', $host, '-StorageCertsDir', $certs];
    $xampp = hwi_server_xampp_root();
    if ($xampp !== '') {
        $args[] = '-XamppRoot';
        $args[] = $xampp;
    }
    return hwi_server_setup_run('Install-HwiServerTls.ps1', $args, 180);
}

/** Create (or reuse) an internal code-signing certificate and sign the Agent. */
function hwi_server_sign_agent(): array
{
    $publish = __DIR__ . '/agent/publish/win-x64';
    $certs = dirname(__DIR__, 2) . '/storage/certs';
    $args = ['-PublishDir', $publish, '-StorageCertsDir', $certs, '-BackupDir', $certs . '/agent-signing-backup'];
    $installInventory = dirname(__DIR__, 2) . '/Install-Inventory.ps1';
    if (is_file($installInventory)) {
        $args[] = '-InstallInventoryPath';
        $args[] = $installInventory;
    }
    return hwi_server_setup_run('Sign-HwiAgentServer.ps1', $args, 180);
}

/** Non-loopback IPv4 addresses of this server, for an IP-based endpoint (no DNS needed). */
function hwi_server_lan_addresses(): array
{
    $ips = [];
    $host = (string) gethostname();
    if ($host !== '') {
        foreach ((array) @gethostbynamel($host) as $ip) {
            if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && !str_starts_with($ip, '127.')) {
                $ips[] = $ip;
            }
        }
    }
    return array_values(array_unique($ips));
}
