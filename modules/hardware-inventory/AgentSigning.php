<?php
declare(strict_types=1);

/** Local package metadata and public certificate only; no key-store or trust changes. */
function hwi_agent_signer_thumbprint(): string
{
    $configured = strtoupper(trim((string) setting('hwi_agent_signer_thumbprint', '')));
    $thumbprint = $configured !== '' ? $configured : strtoupper(trim((string) getenv('HWI_AGENT_SIGNER_THUMBPRINT')));
    return preg_match('/^[0-9A-F]{40}$/D', $thumbprint) ? $thumbprint : '';
}

function hwi_agent_signer_cert_path(): string
{
    $path = dirname(__DIR__, 2) . '/storage/certs/agent-code-signing.cer';
    return is_file($path) && is_readable($path) ? (string) realpath($path) : '';
}

function hwi_agent_signer_cert_thumbprint(): string
{
    $path = hwi_agent_signer_cert_path();
    if ($path === '') return '';
    try {
        $bytes = hwi_agent_root_ca_der((string) @file_get_contents($path, false, null, 0, 65537));
        // Windows Authenticode thumbprints identify certificates by SHA-1; the EXE is pinned with SHA-256.
        return strtoupper(sha1($bytes));
    } catch (RuntimeException) {
        return '';
    }
}

function hwi_agent_signing_configured(): bool
{
    $thumbprint = hwi_agent_signer_thumbprint();
    if ($thumbprint === '') return false;
    return hash_equals($thumbprint, hwi_agent_signer_cert_thumbprint());
}

function hwi_agent_signature_status(?string $publish = null): array
{
    $publish ??= __DIR__ . '/agent/publish/win-x64';
    $exe = $publish . '/HardwareInventory.Agent.exe';
    $raw = @file_get_contents($publish . '/agent-manifest.json', false, null, 0, 65537);
    $manifest = is_string($raw) && strlen($raw) <= 65536 ? json_decode($raw, true) : null;
    $digest = is_file($exe) && is_readable($exe) ? (string) @hash_file('sha256', $exe) : '';
    $expected = is_string($manifest['exe_sha256'] ?? null) ? strtolower($manifest['exe_sha256']) : '';
    $thumbprint = is_string($manifest['signer_thumbprint'] ?? null) ? strtoupper($manifest['signer_thumbprint']) : '';
    $matches = $digest !== '' && preg_match('/^[a-f0-9]{64}$/D', $expected) && hash_equals($expected, $digest);
    return ['signed' => ($manifest['signed'] ?? false) === true && preg_match('/^[0-9A-F]{40}$/D', $thumbprint) === 1,
        'manifest_matches' => $matches, 'thumbprint' => $thumbprint, 'exe_sha256' => $digest,
        'error' => $matches ? '' : 'فایل Agent یا هش مانیفست قابل تأیید نیست.'];
}
