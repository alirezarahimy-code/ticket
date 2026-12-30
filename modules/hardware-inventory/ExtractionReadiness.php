<?php
declare(strict_types=1);

/** Read-only decomposition of the configured address. Does not contact a host. */
function hwi_agent_https_port(): int
{
    $endpoint = function_exists('hwi_agent_endpoint_configured') ? hwi_agent_endpoint_configured() : '';
    if ($endpoint === '') return 443;
    try {
        return (int) (parse_url(hwi_agent_endpoint_normalize($endpoint), PHP_URL_PORT) ?? 443);
    } catch (Throwable) {
        return 443;
    }
}

/**
 * Pre-flight checks for hardware inventory extraction.
 *
 * Each entry is [label, status, message, action] where:
 *  - status: 'ok' | 'warn' | 'fail'
 *  - action: a Page.php hwi_action that fixes this item with one click, or
 *            'link:URL' to send the administrator to the page where it is fixed,
 *            or '' when the fix needs manual input.
 * The fourth element is optional; callers that destructure three values still work.
 *
 * @return array<int, array{0:string,1:string,2:string,3?:string}>
 */
function hwi_extraction_readiness(): array
{
    $checks = [];

    // --- HTTPS / endpoint ---
    $endpoint = '';
    try {
        $endpoint = function_exists('hwi_agent_endpoint_configured') ? hwi_agent_endpoint_configured() : '';
    } catch (Throwable) {
        $endpoint = '';
    }
    if ($endpoint === '') {
        $checks[] = ['نشانی HTTPS API', 'fail', 'نشانی API در تنظیمات ماژول ← Agent و HTTPS وارد نشده است.', ''];
    } else {
        try {
            $normalized = hwi_agent_endpoint_normalize($endpoint);
            $checks[] = ['نشانی HTTPS API', 'ok', $normalized, ''];
        } catch (RuntimeException $e) {
            $checks[] = ['نشانی HTTPS API', 'fail', 'نشانی HTTPS نامعتبر است؛ در تنظیمات ماژول ← Agent و HTTPS اصلاح کنید.', ''];
        }
    }

    $checks[] = ['پورت HTTPS (شماره)', 'ok', (string) hwi_agent_https_port(), ''];

    // --- agent host ---
    $host = '';
    try {
        $host = function_exists('hwi_agent_host_configured') ? hwi_agent_host_configured() : '';
    } catch (RuntimeException $e) {
        $host = '';
    }
    $checks[] = ['نام میزبان برای رایانه‌ها', $host === '' ? 'warn' : 'ok',
        $host === '' ? 'نام میزبان قابل استخراج نیست؛ در تنظیمات ماژول ← Agent و HTTPS وارد کنید.' : $host, ''];

    // --- root CA ---
    $rootPath = function_exists('hwi_agent_root_ca_path') ? hwi_agent_root_ca_path() : '';
    $checks[] = ['گواهی ریشه HTTPS', $rootPath === '' ? 'warn' : 'ok',
        $rootPath === '' ? 'گواهی ریشه را بارگذاری کنید یا «ساخت و نصب گواهی TLS» را اجرا کنید.' : $rootPath,
        $rootPath === '' ? 'server_install_tls' : ''];

    // --- current page HTTPS (only meaningful in a web request) ---
    if (PHP_SAPI !== 'cli') {
        $https = false;
        if (function_exists('hwi_is_https')) {
            try { $https = hwi_is_https(); } catch (Throwable) { $https = !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off'; }
        } else {
            $https = !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off';
        }
        if ($https) {
            $checks[] = ['اتصال HTTPS این صفحه', 'ok', 'اتصال HTTPS برقرار است.', ''];
        } else {
            $checks[] = ['اتصال HTTPS این صفحه', 'warn',
                'این صفحه با HTTP باز شده است؛ برای استفاده از HTTPS، نشانی https:// را باز کنید یا گواهی TLS را نصب کنید (دکمهٔ فعال‌سازی).',
                'server_install_tls'];
        }
    }

    // --- port 443 listening on this server (inbound on server) ---
    $portOpen = false;
    $socket = @stream_socket_client('tcp://127.0.0.1:443', $errno, $error, 1);
    if (is_resource($socket)) {
        $portOpen = true;
        @fclose($socket);
    }
    $checks[] = ['پورت ۴۴۳ روی این سرور (ورودی)', $portOpen ? 'ok' : 'warn',
        $portOpen ? 'پورت ۴۴۳ روی این سرور پاسخ می‌دهد.' : 'پورت ۴۴۳ پاسخ نمی‌دهد؛ قانون فایروال و گواهی TLS را بررسی کنید.',
        $portOpen ? '' : 'server_open_https_port'];

    // --- TLS cert / Apache bind ---
    $tlsOk = ($rootPath !== '' && $portOpen);
    $checks[] = ['گواهی TLS سرور', $tlsOk ? 'ok' : 'warn',
        $tlsOk ? 'گواهی TLS نصب و قابل اعتماد است.' : 'گواهی TLS را بسازید و در Apache نصب کنید؛ پس از آن رایانه‌ها آن را می‌پذیرند.',
        $tlsOk ? '' : 'server_install_tls'];

    // --- agent signing ---
    $signed = false;
    if (function_exists('hwi_agent_signing_configured')) {
        try { $signed = hwi_agent_signing_configured(); } catch (Throwable) { $signed = false; }
    }
    $checks[] = ['امضای Agent', $signed ? 'ok' : 'warn',
        $signed ? 'Agent با گواهی داخلی امضا شده است.' : 'Agent بدون گواهی امضا شده است؛ نصب‌کننده هش فایل را مقایسه می‌کند. برای اعتماد خودکار، «امضای Agent» را اجرا کنید.',
        $signed ? '' : 'server_sign_agent'];

    // --- agent package ---
    $packageReady = false;
    if (function_exists('hwi_agent_package_ready')) {
        try { $packageReady = hwi_agent_package_ready(); } catch (Throwable) { $packageReady = false; }
    }
    $checks[] = ['بستهٔ Agent', $packageReady ? 'ok' : 'fail',
        $packageReady ? 'HardwareInventory.Agent.exe روی سرور موجود است.' : 'بستهٔ Agent روی سرور نیست؛ پوشهٔ publish/win-x64 را از بستهٔ کامل قرار دهید.',
        ''];

    // --- Agent → server outbound 443 (from targets) ---
    $checks[] = ['پورت ۴۴۳ خروجی از مقصد به سرور', 'warn',
        'رایانه‌های مقصد باید بتوانند به پورت TCP 443 سرور متصل شوند (معمولاً outbound پیش‌فرض باز است). اگر شبکه outbound را محدود می‌کند، از صفحهٔ «رایانه‌ها» ← آماده‌سازی قانون فایروال مقصد→سرور:443 را باز کنید.',
        'link:hardware-inventory.php?view=computers'];

    // --- WinRM on targets (inbound on targets, TCP 5985) ---
    $checks[] = ['WinRM روی رایانه‌های مقصد (TCP 5985)', 'warn',
        'پورت TCP 5985 باید روی هر رایانه باز و WinRM فعال باشد. دکمهٔ «فعال‌سازی» صفحهٔ آماده‌سازی را باز می‌کند تا WinRM را از راه دور روی مقصدها فعال کنید.',
        'link:hardware-inventory.php?view=computers'];

    // --- SMB on targets (inbound on targets, TCP 445) ---
    $checks[] = ['SMB روی رایانه‌های مقصد (TCP 445)', 'warn',
        'پورت TCP 445 برای کپی Agent روی C$ مقصد لازم است (روش SMB fallback). فایروال File and Printer Sharing و سرویس Server روی مقصد باید فعال باشند. برای باز کردن از راه دور از صفحهٔ «رایانه‌ها» ← آماده‌سازی استفاده کنید.',
        'link:hardware-inventory.php?view=computers'];

    // --- RPC on targets (inbound on targets, TCP 135) ---
    $checks[] = ['RPC روی رایانه‌های مقصد (TCP 135)', 'warn',
        'پورت TCP 135 (RPC endpoint mapper) برای WMI/DCOM لازم است. قاعدهٔ فایروال «Windows Management Instrumentation (WMI-In)» و «Remote Service Management» روی مقصد باید فعال باشد.',
        'link:hardware-inventory.php?view=computers'];

    // --- Dynamic RPC range on targets (optional, for DCOM) ---
    $checks[] = ['محدودهٔ Dynamic RPC روی مقصد (۴۹۱۵۲–۶۵۵۳۵)', 'warn',
        'در صورت استفاده از DCOM، محدودهٔ Dynamic RPC باید از IP سرور مجاز باشد (پیش‌فرض ویندوز ۴۹۱۵۲–۶۵۵۳۵). اگر فقط WinRM استفاده می‌کنید، این مورد لازم نیست. آماده‌سازی از صفحهٔ «رایانه‌ها» انجام می‌شود.',
        'link:hardware-inventory.php?view=computers'];

    // --- TLS cert trust on targets ---
    $checks[] = ['اعتماد به گواهی روی مقصد', 'warn',
        'در استقرار خودکار، گواهی ریشه سرور روی مقصد توزیع می‌شود؛ برای فعال‌سازی راه‌دور از صفحهٔ «رایانه‌ها» ← آماده‌سازی استفاده کنید.',
        'link:hardware-inventory.php?view=computers'];

    // --- LDAP / AD connectivity (server → DC) ---
    $ldapHost = '';
    $ldapPort = 0;
    $ldapSsl = false;
    if (function_exists('ldap_cfg')) {
        try {
            $ldapHost = trim((string) ldap_cfg('host', ''));
            $ldapSsl = (bool) ldap_cfg('ssl', false);
            $defaultPort = $ldapSsl ? 636 : 389;
            $configuredPort = ldap_cfg('port', $defaultPort);
            $ldapPort = is_numeric($configuredPort) ? (int) $configuredPort : $defaultPort;
            if ($ldapPort < 1 || $ldapPort > 65535) $ldapPort = $defaultPort;
        } catch (Throwable) {
            $ldapHost = '';
            $ldapPort = 0;
        }
    }
    $ldapEnabled = false;
    if (function_exists('ldap_cfg')) {
        try { $ldapEnabled = (bool) ldap_cfg('enabled', false); } catch (Throwable) { $ldapEnabled = false; }
    }
    if ($ldapHost === '') {
        $checks[] = ['اتصال LDAP به کنترلر دامنه', $ldapEnabled ? 'fail' : 'warn',
            'کنترلر دامنه در تنظیمات LDAP وارد نشده است. برای دریافت فهرست رایانه‌ها، آدرس DC، Base DN و حساب سرویس را در تنظیمات سامانه وارد کنید.',
            'link:index.php?page=settings#ldap-sync'];
    } else {
        $ldapOpen = false;
        $ls = @stream_socket_client('tcp://' . $ldapHost . ':' . $ldapPort, $le, $ler, 2);
        if (is_resource($ls)) {
            $ldapOpen = true;
            @fclose($ls);
        }
        $checks[] = ['اتصال LDAP به کنترلر دامنه (TCP ' . $ldapPort . ')', $ldapOpen ? 'ok' : 'fail',
            $ldapOpen
                ? 'پورت ' . $ldapPort . ' روی ' . $ldapHost . ' پاسخ می‌دهد.'
                : 'پورت ' . $ldapPort . ' روی ' . $ldapHost . ' پاسخ نمی‌دهد؛ فایروال/شبکهٔ بین سرور و DC را بررسی کنید.',
            'link:index.php?page=settings#ldap-sync'];
    }

    return $checks;
}
