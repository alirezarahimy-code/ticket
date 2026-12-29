<?php
declare(strict_types=1);
function setting(string $key, string $default): string { return $GLOBALS['settings'][$key] ?? $default; }
require dirname(__DIR__) . '/modules/hardware-inventory/DomainIntegration.php';
require_once dirname(__DIR__) . '/modules/hardware-inventory/AgentSigning.php';
require dirname(__DIR__) . '/modules/hardware-inventory/ExtractionReadiness.php';
function check(bool $ok, string $label): void { if (!$ok) throw new RuntimeException($label); echo "PASS: $label\n"; }
$settings = [];
check(hwi_agent_https_port() === 443, 'default HTTPS port');
$settings['hwi_agent_endpoint'] = 'https://example.invalid:7443/ticket';
check(hwi_agent_https_port() === 7443, 'configured port without a network request');
$dir = sys_get_temp_dir() . '/hwi-status-' . bin2hex(random_bytes(7));
mkdir($dir, 0700);
try {
    file_put_contents($dir . '/HardwareInventory.Agent.exe', 'not a real executable');
    $digest = hash_file('sha256', $dir . '/HardwareInventory.Agent.exe');
    file_put_contents($dir . '/agent-manifest.json', json_encode(['signed' => true,
        'signer_thumbprint' => str_repeat('A', 40), 'exe_sha256' => $digest]));
    $result = hwi_agent_signature_status($dir);
    check($result['signed'] && $result['manifest_matches'], 'matching metadata is reported without Authenticode verification');
    file_put_contents($dir . '/HardwareInventory.Agent.exe', 'different bytes');
    check(!hwi_agent_signature_status($dir)['manifest_matches'], 'modified bytes rejected');
    file_put_contents($dir . '/agent-manifest.json', '{}');
    $result = hwi_agent_signature_status($dir);
    check(!$result['signed'] && !$result['manifest_matches'], 'missing metadata fails closed');
} finally {
    foreach (glob($dir.'/*') as $file) unlink($file);
    rmdir($dir);
}
check(!hwi_agent_signing_configured(), 'no configured organization signer');
