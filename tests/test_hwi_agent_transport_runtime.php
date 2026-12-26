<?php
declare(strict_types=1);

$settings = [];
function setting(string $key, string $default): string { return $GLOBALS['settings'][$key] ?? $default; }
require dirname(__DIR__) . '/modules/hardware-inventory/DomainIntegration.php';

$count = 0;
function verify(bool $pass, string $label): void {
    if (!$pass) throw new RuntimeException($label);
    ++$GLOBALS['count'];
    echo "PASS: $label\n";
}
function rejects(callable $run, string $label): void {
    try { $run(); } catch (RuntimeException $e) { verify(true, $label); return; }
    verify(false, $label);
}
verify(hwi_agent_endpoint_normalize('https://example.invalid/ticket') === 'https://example.invalid/ticket/api/hardware-inventory.php', 'append API path');
verify(hwi_agent_endpoint_normalize('https://[2001:db8::1]:444/api/hardware-inventory.php') === 'https://[2001:db8::1]:444/api/hardware-inventory.php', 'preserve bracketed IPv6 and API path');
foreach (['http://example.invalid','https://user:pass@example.invalid','https://example.invalid/?q=1','https://example.invalid/#x','https://127.0.0.2','https://[::1]','https://localhost.','https://[::ffff:127.0.0.1]','https://example.invalid/%2e%2e','https://example.invalid:0','https://[invalid]'] as $i => $url) {
    rejects(fn()=>hwi_agent_endpoint_normalize($url), 'reject invalid endpoint #' . ($i + 1));
}
$_SERVER['HTTP_HOST'] = 'request.example.invalid';
$_SERVER['SCRIPT_NAME'] = '/ticket/hardware-inventory.php';
$_SERVER['HTTPS'] = 'on';
verify(hwi_domain_agent_endpoint() === 'https://request.example.invalid/ticket/api/hardware-inventory.php' && !$settings, 'HTTPS preview does not persist settings');
$_SERVER['HTTPS'] = 'off';
rejects(fn()=>hwi_domain_agent_endpoint(), 'reject HTTP preview');
verify(hwi_agent_host_configured() === 'request.example.invalid', 'request host fallback');
$settings['hwi_agent_endpoint'] = 'https://api.example.invalid:8443';
verify(hwi_agent_host_configured() === 'api.example.invalid:8443', 'endpoint host and port fallback');
$settings['hwi_agent_host'] = 'HOST.example.invalid';
verify(hwi_agent_host_configured() === 'host.example.invalid', 'explicit host takes precedence');
$cert = __DIR__ . '/fixtures/hwi-agent-transport-test-ca.pem';
$der = hwi_agent_root_ca_der(file_get_contents($cert));
verify(hwi_agent_root_ca_der($der) === $der, 'validate both PEM and DER');
rejects(fn()=>hwi_agent_root_ca_der('not a cert'), 'reject invalid certificate');
rejects(fn()=>hwi_agent_root_ca_der(str_repeat('a', 65537)), 'reject oversized certificate');
putenv('HWI_AGENT_ROOT_CA_PATH=' . $cert);
verify(hwi_agent_root_ca_path() === realpath($cert), 'use environment CA when setting empty');
$settings['hwi_agent_root_ca'] = 'tests/fixtures/hwi-agent-transport-test-ca.pem';
putenv('HWI_AGENT_ROOT_CA_PATH=missing.cer');
verify(hwi_agent_root_ca_path() === realpath($cert), 'use safe relative stored CA before environment');
$settings['hwi_agent_root_ca'] = '../unsafe.cer';
verify(hwi_agent_root_ca_path() === '', 'reject relative traversal');
putenv('HWI_AGENT_ROOT_CA_PATH');
echo "PASS: $count checks\n";
