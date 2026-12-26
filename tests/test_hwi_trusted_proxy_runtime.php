<?php
declare(strict_types=1);
$setting = '';
function setting(string $key, string $fallback): string { return $GLOBALS['setting'] ?: $fallback; }
require dirname(__DIR__) . '/modules/hardware-inventory/TrustedProxy.php';

function expect(bool $condition, string $label): void {
    if (!$condition) throw new RuntimeException($label);
    echo "PASS: $label\n";
}
putenv('HWI_TRUSTED_PROXY_IPS=192.0.2.4');
$request = ['REMOTE_ADDR' => '192.0.2.4', 'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_X_REAL_IP' => '203.0.113.5'];
expect(hwi_proxy_request_is_https($request), 'legacy environment exact match');
expect(hwi_proxy_client_ip($request) === '203.0.113.5', 'valid IP from trusted peer');
$setting = '198.51.100.0/25,2001:db8:abcd::/53';
expect(!hwi_proxy_request_is_https($request), 'stored policy takes precedence');
expect(hwi_proxy_client_ip($request) === '192.0.2.4', 'ignore client header from untrusted peer');
expect(hwi_proxy_peer_trusted('198.51.100.127', $setting), 'IPv4 CIDR upper boundary');
expect(!hwi_proxy_peer_trusted('198.51.100.128', $setting), 'IPv4 outside CIDR');
expect(hwi_proxy_peer_trusted('2001:db8:abcd:7ff::1', $setting), 'IPv6 bit-level prefix');
expect(!hwi_proxy_peer_trusted('2001:db8:abcd:800::1', $setting), 'IPv6 outside prefix');
$request['REMOTE_ADDR'] = '198.51.100.5';
expect(hwi_proxy_request_is_https($request), 'trusted proxy with a single HTTPS assertion');
$request['HTTP_X_FORWARDED_PROTO'] = 'https,http';
expect(!hwi_proxy_request_is_https($request), 'reject ambiguous chain');
$request['HTTP_X_FORWARDED_PROTO'] = 'http';
expect(!hwi_proxy_request_is_https($request), 'reject HTTP assertion');
$request['HTTP_X_REAL_IP'] = '203.0.113.5, 192.0.2.4';
expect(hwi_proxy_client_ip($request) === '198.51.100.5', 'reject ambiguous client identity');
expect(hwi_proxy_request_is_https(['HTTPS' => 'on']), 'direct HTTPS is independent of proxy policy');
expect(!hwi_proxy_peer_trusted('198.51.100.5', '198.51.100.0/25,invalid'), 'invalid policy fails closed');
expect(!hwi_proxy_peer_trusted('198.51.100.5', '198.51.100.0/0'), 'reject trust-all prefix');
