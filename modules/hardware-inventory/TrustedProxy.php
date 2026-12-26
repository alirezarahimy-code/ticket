<?php
declare(strict_types=1);

/** Parse exact addresses and CIDRs; a malformed configuration grants no trust. */
function hwi_proxy_policy_parse(string $value): array
{
    if (strlen($value) > 4096) throw new InvalidArgumentException('فهرست پراکسی‌ها بیش از حد طولانی است.');
    if (trim($value) === '') return [];
    $result = [];
    foreach (explode(',', $value) as $entry) {
        $parts = explode('/', trim($entry), 2);
        $address = filter_var($parts[0], FILTER_VALIDATE_IP) !== false ? inet_pton($parts[0]) : false;
        $width = $address === false ? 0 : strlen($address) * 8;
        $prefix = $parts[1] ?? (string) $width;
        if ($address === false || !preg_match('/^[1-9][0-9]{0,2}$/D', $prefix) || (int) $prefix > $width) {
            throw new InvalidArgumentException('نشانی یا CIDR پراکسی نامعتبر است. فهرست را با ویرگول جدا کنید؛ مجازکردن همهٔ آدرس‌ها پشتیبانی نمی‌شود.');
        }
        $label = inet_ntop($address) . (isset($parts[1]) ? '/' . (int) $prefix : '');
        $result[$label] = [$address, (int) $prefix];
    }
    return $result;
}

function hwi_proxy_policy_value(): string
{
    $stored = function_exists('setting') ? trim((string) setting('hwi_trusted_proxies', '')) : '';
    return $stored !== '' ? $stored : trim((string) (getenv('HWI_TRUSTED_PROXY_IPS') ?: ''));
}

function hwi_proxy_peer_trusted(string $peer, string $policy): bool
{
    $address = filter_var($peer, FILTER_VALIDATE_IP) !== false ? inet_pton($peer) : false;
    if ($address === false) return false;
    try {
        $parsed = hwi_proxy_policy_parse($policy);
    } catch (InvalidArgumentException $error) {
        return false;
    }
    foreach ($parsed as [$network, $prefix]) {
        if (strlen($address) !== strlen($network)) continue;
        $bytes = intdiv($prefix, 8);
        if (substr($address, 0, $bytes) !== substr($network, 0, $bytes)) continue;
        $bits = $prefix % 8;
        if ($bits === 0 || ((ord($address[$bytes]) ^ ord($network[$bytes])) >> (8 - $bits)) === 0) return true;
    }
    return false;
}

function hwi_proxy_request_is_https(array $server): bool
{
    if (in_array(strtolower((string) ($server['HTTPS'] ?? '')), ['on', '1', 'https'], true)) return true;
    if (strtolower((string) ($server['REQUEST_SCHEME'] ?? '')) === 'https') return true;
    // The trusted proxy must overwrite, not append, this header.
    return strtolower(trim((string) ($server['HTTP_X_FORWARDED_PROTO'] ?? ''))) === 'https'
        && hwi_proxy_peer_trusted((string) ($server['REMOTE_ADDR'] ?? ''), hwi_proxy_policy_value());
}

function hwi_proxy_client_ip(array $server): string
{
    $peer = (string) ($server['REMOTE_ADDR'] ?? '');
    $forwarded = trim((string) ($server['HTTP_X_REAL_IP'] ?? ''));
    if (filter_var($forwarded, FILTER_VALIDATE_IP) !== false && hwi_proxy_peer_trusted($peer, hwi_proxy_policy_value())) {
        return (string) inet_ntop(inet_pton($forwarded));
    }
    return filter_var($peer, FILTER_VALIDATE_IP) !== false ? (string) inet_ntop(inet_pton($peer)) : 'unknown';
}
