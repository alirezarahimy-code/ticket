<?php
declare(strict_types=1);

/**
 * Short-lived capabilities for the one-line Collector bootstrap.
 *
 * The capability is deliberately not a general login token: it can only read the
 * Collector setup response or download the single Collector script, and expires
 * after 15 minutes. A strong installation-specific app.key is mandatory.
 */
const HWI_COLLECTOR_CAPABILITY_TTL = 900;

function hwi_collector_public_url(?string $host = null): ?string
{
    $host = trim($host ?? (string) ($_SERVER['HTTP_HOST'] ?? ''));
    if (preg_match('/^(?:[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?|\[[0-9A-Fa-f:.]+\])(?::([0-9]{1,5}))?$/D', $host, $m) !== 1) return null;
    if (!str_starts_with($host, '[') && str_contains($host, '..')) return null;
    if (isset($m[1]) && ((int) $m[1] < 1 || (int) $m[1] > 65535)) return null;

    $scriptName = str_replace('\\', '/', trim((string) ($_SERVER['SCRIPT_NAME'] ?? '/hardware-inventory.php')));
    if ($scriptName === '' || $scriptName[0] !== '/' || preg_match('#^/[A-Za-z0-9._/-]+$#D', $scriptName) !== 1) return null;
    foreach (explode('/', $scriptName) as $segment) if ($segment === '..') return null;
    if (basename($scriptName) !== 'hardware-inventory.php') return null;
    $base = dirname($scriptName);
    if ($base === '.' || $base === '/') $base = '';
    else $base = rtrim($base, '/');
    return 'https://' . $host . $base . '/hardware-inventory.php';
}

function hwi_collector_access_secret(): ?string
{
    if (!function_exists('cfg')) return null;
    try {
        $value = cfg('app.key', null);
    } catch (Throwable) {
        return null;
    }
    if (!is_string($value)) return null;
    $secret = trim($value);
    if ($secret === '' || strlen($secret) < 32 || hash_equals('itsm-rate-key', $secret)) return null;
    return $secret;
}

/** @param 'setup'|'collector-download' $scope */
function hwi_collector_capability_token(string $scope, int $issuedAt): string
{
    if (!in_array($scope, ['setup', 'collector-download'], true)) {
        throw new InvalidArgumentException('Unsupported Collector capability scope.');
    }
    $secret = hwi_collector_access_secret();
    if ($secret === null) {
        throw new RuntimeException('A strong, non-default app.key is required for Collector setup links.');
    }
    return hash_hmac('sha256', 'hwi-setup-v2|' . $scope . '|' . $issuedAt, $secret);
}

/** Verify a short-lived, action-scoped capability without revealing why it failed. */
function hwi_collector_capability_valid(string $scope, int $issuedAt, string $token, ?int $now = null): bool
{
    $now ??= time();
    if (!in_array($scope, ['setup', 'collector-download'], true)
        || $issuedAt <= 0
        || $issuedAt < $now - HWI_COLLECTOR_CAPABILITY_TTL
        || $issuedAt > $now + 60
        || preg_match('/^[a-f0-9]{64}$/iD', $token) !== 1) {
        return false;
    }
    try {
        $expected = hwi_collector_capability_token($scope, $issuedAt);
    } catch (Throwable) {
        return false;
    }
    return hash_equals($expected, strtolower($token));
}
