<?php
declare(strict_types=1);

/**
 * Short-lived, action-scoped capability for the legacy Collector setup flow.
 *
 * The legacy Collector has no per-device identity. Its one-line installer therefore
 * receives only a 15-minute signed capability that lets it read the Inbox path and
 * download the Collector script over HTTPS. The capability is an HMAC-SHA256 over
 * the action and timestamp using the installation secret (app.key); it is never a
 * login session and never reveals fleet data.
 */
const HWI_COLLECTOR_CAPABILITY_TTL = 900;

/** Installation secret used to sign Collector capabilities, or null when weak/missing. */
function hwi_collector_access_secret(): ?string
{
    $secret = trim((string) cfg('app.key', ''));
    if (strlen($secret) < 32) {
        return null;
    }
    $weak = [
        'itsm-rate-key',
        'change-me-change-me-change-me-change-me',
        'changeme',
        'secret',
    ];
    if (in_array(strtolower($secret), $weak, true)) {
        return null;
    }
    return $secret;
}

/** HMAC token for an allowed Collector capability action at a given Unix timestamp. */
function hwi_collector_capability_token(string $action, int $stamp): string
{
    $secret = hwi_collector_access_secret();
    if ($secret === null) {
        throw new RuntimeException('app.key is missing or too weak for Collector capabilities.');
    }
    if (!in_array($action, ['setup', 'collector-download'], true)) {
        throw new RuntimeException('Unsupported Collector capability action.');
    }
    return hash_hmac('sha256', 'hwi-setup-v2|' . $action . '|' . $stamp, $secret);
}

/** Constant-time validation of a short-lived, action-scoped Collector capability. */
function hwi_collector_capability_valid(string $action, int $stamp, string $token): bool
{
    if (!in_array($action, ['setup', 'collector-download'], true)) {
        return false;
    }
    $secret = hwi_collector_access_secret();
    if ($secret === null) {
        return false;
    }
    if ($stamp <= 0 || preg_match('/^[0-9a-fA-F]{64}$/D', $token) !== 1) {
        return false;
    }
    $now = time();
    $issuedAt = $stamp;
    if ($issuedAt < $now - HWI_COLLECTOR_CAPABILITY_TTL) {
        return false;
    }
    if ($issuedAt > $now + 60) {
        return false;
    }
    $expected = hash_hmac('sha256', 'hwi-setup-v2|' . $action . '|' . $stamp, $secret);
    return hash_equals($expected, strtolower($token));
}

/**
 * Absolute HTTPS address of the module entry point, or null when the host/path is invalid.
 * The legacy setup flow requires HTTPS, so an HTTP base URL is rejected (fail closed).
 */
function hwi_collector_public_url(?string $host = null): ?string
{
    $path = '';
    $host = $host === null ? null : trim($host);
    $base = trim((string) cfg('app.base_url', ''));
    if ($base !== '') {
        $parts = parse_url($base);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return null;
        }
        $baseHost = (string) ($parts['host'] ?? '');
        if ($baseHost === '') {
            return null;
        }
        if (!empty($parts['port'])) {
            $baseHost .= ':' . (int) $parts['port'];
        }
        if ($host === null || $host === '') {
            $host = $baseHost;
        }
        $path = rtrim((string) ($parts['path'] ?? ''), '/');
    }
    if ($host === null || $host === '') {
        $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
    }
    if (function_exists('hwi_agent_host_normalize')) {
        try {
            $host = hwi_agent_host_normalize($host);
        } catch (RuntimeException $e) {
            return null;
        }
    } elseif ($host === '' || preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?(?::(\d{1,5}))?$/D', $host) !== 1
        || (preg_match('/:(\d{1,5})$/D', $host, $match) === 1 && ((int) $match[1] < 1 || (int) $match[1] > 65535))) {
        return null;
    }
    if ($path === '' && $base === '') {
        $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        $dir = dirname($script);
        $dir = $dir === '/' || $dir === '.' || $dir === '\\' ? '' : rtrim(str_replace('//', '/', $dir), '/');
        if ($dir !== '' && preg_match('#^/[A-Za-z0-9._~!$&\'()*+,;=:@%/-]*$#D', $dir) !== 1) {
            return null;
        }
        $path = $dir;
    }
    if ($path !== '' && preg_match('#^/[A-Za-z0-9._~!$&\'()*+,;=:@%/-]*$#D', $path) !== 1) {
        return null;
    }
    return 'https://' . $host . rtrim($path, '/') . '/hardware-inventory.php';
}
