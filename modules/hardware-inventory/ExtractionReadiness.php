<?php
declare(strict_types=1);

/** Read-only decomposition of the configured address. Does not contact a host. */
function hwi_agent_https_port(): int
{
    $endpoint = hwi_agent_endpoint_configured();
    if ($endpoint === '') return 443;
    return (int) (parse_url(hwi_agent_endpoint_normalize($endpoint), PHP_URL_PORT) ?? 443);
}

function hwi_extraction_readiness(): array
{
    $endpoint = hwi_agent_endpoint_configured();
    $checks = [];
    try {
        $checks[] = ['نشانی HTTPS', $endpoint === '' ? 'warn' : 'ok', $endpoint === ''
            ? 'نشانی API در تنظیمات ماژول وارد نشده است.' : hwi_agent_endpoint_normalize($endpoint)];
        $checks[] = ['پورت HTTPS', $endpoint === '' ? 'warn' : 'ok', (string) hwi_agent_https_port()];
    } catch (RuntimeException) {
        $checks[] = ['نشانی HTTPS', 'fail', 'نشانی API تنظیم‌شده معتبر نیست.'];
    }
    $checks[] = ['آزمون مسیر شبکه', 'warn', 'پورت و DNS باید از شبکهٔ مقصد بررسی شوند؛ این ابزار اتصال شبکه یا تغییر فایروال انجام نمی‌دهد.'];
    $status = hwi_agent_signature_status();
    $metadataMatches = $status['signed'] && $status['manifest_matches'] && hwi_agent_signing_configured()
        && hash_equals(hwi_agent_signer_thumbprint(), $status['thumbprint']);
    $checks[] = ['امضای Agent', 'warn', $metadataMatches
        ? 'هش، گواهی عمومی و اطلاعات مانیفست مطابق‌اند؛ معتبر بودن Authenticode باید روی ویندوز بررسی شود.'
        : 'امضا یا تطابق هش و گواهی عمومی تأیید نشده است؛ بسته را آفلاین بررسی کنید.'];
    return $checks;
}
