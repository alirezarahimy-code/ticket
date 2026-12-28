<?php
declare(strict_types=1);

/**
 * Stable Hardware Inventory entry point.
 *
 * The module owns its page, like request-center.php and food-ticket.php do:
 * the ticket system is used for authentication, permissions and the shared
 * layout only. Legacy `index.php?page=hardware-inventory…` links are redirected
 * here by the front controller, so old bookmarks and links keep working.
 */
if (!defined('HARDWARE_INVENTORY_INDEPENDENT_ENTRY')) {
    define('HARDWARE_INVENTORY_INDEPENDENT_ENTRY', true);
}

$hwiModuleDir = __DIR__ . '/modules/hardware-inventory';

/**
 * Renders a module-owned failure page instead of the generic tracking-code screen.
 * Administrators see the real exception (class, message, file:line and the first
 * frames); other users get a short message. Everything is also written to
 * storage/logs/hardware-inventory-entry.log so nothing is lost.
 */
function hwi_entry_failure(Throwable $error): void
{
    $logFile = __DIR__ . '/storage/logs/hardware-inventory-entry.log';
    $trace = $error->getMessage() . "\n" . $error->getFile() . ':' . $error->getLine() . "\n" . $error->getTraceAsString() . "\n";
    if (is_dir(dirname($logFile)) && is_writable(dirname($logFile))) {
        @file_put_contents($logFile, '[' . date('Y-m-d H:i:s') . '] ' . get_class($error) . ': ' . $trace . "\n", FILE_APPEND);
    }
    error_log('[hardware-inventory] ' . get_class($error) . ': ' . $error->getMessage() . ' @ ' . $error->getFile() . ':' . $error->getLine());

    $admin = false;
    if (function_exists('current_user') && function_exists('user_is_primary_admin')) {
        try {
            $who = current_user();
            $admin = is_array($who) && user_is_primary_admin($who);
        } catch (Throwable) {
            $admin = false;
        }
    }

    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=utf-8');
    }
    $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8">'
        . '<title>خطای ماژول موجودی سخت‌افزار</title>'
        . '<body style="font-family:Tahoma,sans-serif;padding:32px;line-height:2;background:#fafafa">'
        . '<div style="max-width:900px;margin:auto;background:#fff;border:1px solid #e3e9e5;border-radius:14px;padding:24px">'
        . '<h1 style="margin:0 0 10px;font-size:20px">اجرای این صفحه کامل نشد</h1>';
    if ($admin) {
        echo '<p style="color:#b42318"><strong>' . $escape(get_class($error)) . '</strong>: ' . $escape($error->getMessage()) . '</p>'
            . '<p dir="ltr" style="background:#f6f8f7;border-radius:10px;padding:12px;font-family:monospace;font-size:12px;overflow:auto">'
            . $escape($error->getFile()) . ':' . $error->getLine() . '</p>';
        $frames = array_slice($error->getTrace(), 0, 6);
        if ($frames !== []) {
            echo '<ol dir="ltr" style="font-family:monospace;font-size:12px;color:#444">';
            foreach ($frames as $frame) {
                echo '<li>' . $escape((string) ($frame['file'] ?? '?')) . ':' . (int) ($frame['line'] ?? 0)
                    . ' — ' . $escape((string) ($frame['function'] ?? '')) . '</li>';
            }
            echo '</ol>';
        }
        echo '<p class="muted" style="color:#5b6b63">همین متن در <code>storage/logs/hardware-inventory-entry.log</code> هم ثبت شد.</p>'
            . '<p style="color:#5b6b63">اگر فایل‌های نصب قدیمی مانده باشند، نشانی <code>hardware-inventory.php?hwi_selftest=1</code> '
            . 'تاریخ فایل‌ها و وضعیت توابع و جدول‌ها را نشان می‌دهد.</p>';
    } else {
        echo '<p>یک خطای غیرمنتظره رخ داد. اگر تکرار شد، همین نشانی و زمان آن را به مدیر سامانه بگویید.</p>';
    }
    echo '<p><a href="hardware-inventory.php?view=computers">بازگشت به صفحهٔ موجودی سخت‌افزار</a> · <a href="index.php">صفحهٔ اصلی</a></p>'
        . '</div></body></html>';
}

/** Self-test page: proves which files are actually installed and what is missing. */
function hwi_entry_selftest(string $moduleDir): void
{
    $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
    }
    echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><title>خودآزمون ماژول</title>'
        . '<body style="font-family:Tahoma,sans-serif;padding:24px;line-height:1.9">'
        . '<h1>خودآزمون ماژول موجودی سخت‌افزار</h1>'
        . '<p>PHP: <code dir="ltr">' . $escape(PHP_VERSION) . '</code> — '
        . 'افزونه‌ها: ZipArchive ' . (class_exists('ZipArchive') ? '✓' : '✗') . '، '
        . 'PDO ' . (class_exists('PDO') ? '✓' : '✗') . '، '
        . 'ldap ' . (function_exists('ldap_connect') ? '✓' : '✗') . '، '
        . 'mbstring ' . (function_exists('mb_substr') ? '✓' : '✗') . '</p>';

    echo '<h2>فایل‌های ماژول (تاریخ تغییر = فایل واقعاً نصب‌شده)</h2><table border="1" cellpadding="6" cellspacing="0">'
        . '<tr><th>فایل</th><th>وضعیت</th><th>تاریخ</th><th>حجم</th></tr>';
    foreach (['Page.php', 'Views.php', 'Ingest.php', 'Profile.php', 'DomainIntegration.php', 'AssetBridge.php', 'Export.php', 'Diagnostics.php', 'RateLimit.php', 'Handover.php', 'Dashboard.php', 'SwitchSnmp.php', 'LegacyRoutes.php', 'CollectorAccess.php', 'DeploymentQueue.php', '.htaccess'] as $name) {
        $path = $moduleDir . '/' . $name;
        $ok = is_file($path);
        echo '<tr><td dir="ltr">' . $escape($name) . '</td><td>' . ($ok ? '✓' : '<strong style="color:#b42318">✗</strong>') . '</td>'
            . '<td dir="ltr">' . ($ok ? $escape(date('Y-m-d H:i', (int) filemtime($path))) : '—') . '</td>'
            . '<td dir="ltr">' . ($ok ? number_format((int) filesize($path)) : '—') . '</td></tr>';
    }
    echo '</table>';

    echo '<h2>توابع کلیدی</h2><table border="1" cellpadding="6" cellspacing="0"><tr><th>تابع</th><th>وجود</th></tr>';
    foreach (['render_header', 'render_footer', 'csrf_field', 'require_permission', 'hwi_styles', 'hwi_excel_download',
                 'hwi_installation_status', 'hwi_inbox_dir', 'hwi_inbox_pending', 'hwi_behavior_script', 'xlsx_build'] as $fn) {
        echo '<tr><td dir="ltr">' . $escape($fn) . '</td><td>' . (function_exists($fn) ? '✓' : '<strong style="color:#b42318">✗</strong>') . '</td></tr>';
    }
    echo '</table>';

    if (function_exists('hwi_installation_status') && function_exists('db')) {
        try {
            $status = hwi_installation_status(db());
            echo '<h2>وضعیت نصب</h2><p>' . ($status['ok'] ? '✓ سالم' : '✗ ' . $escape(implode('؛ ', (array) $status['reasons']))) . '</p>';
        } catch (Throwable $e) {
            echo '<p>بررسی نصب ممکن نشد: ' . $escape($e->getMessage()) . '</p>';
        }
    }
    echo '<p><a href="hardware-inventory.php?view=computers">بازگشت</a></p></body></html>';
}

require_once __DIR__ . '/bootstrap.php';

// Registered after bootstrap so it wins over the global handler: a failure inside
// the module must show its real cause, not only a tracking code.
set_exception_handler(static function (Throwable $error): void {
    hwi_entry_failure($error);
});

// Shared chrome only: the layout, the Excel writer and the optional UI widgets.
// Authentication, permissions, settings and the activity log come from bootstrap;
// nothing else of the ticket system is needed to render this module.
$page = 'hardware-inventory'; // keeps the shared menu highlighting on this module
require_once __DIR__ . '/lib/render.php';
require_once __DIR__ . '/xlsx-writer.php';
foreach (['admin-layout-design.php', 'lib/system-alarms.php', 'chatbot.php'] as $hwiOptionalLib) {
    $hwiOptionalPath = __DIR__ . '/' . $hwiOptionalLib;
    if (is_file($hwiOptionalPath) && is_readable($hwiOptionalPath)) {
        require_once $hwiOptionalPath;
    }
}

require_once $hwiModuleDir . '/Diagnostics.php';
require_once $hwiModuleDir . '/Page.php';

if (isset($_GET['hwi_selftest'])) {
    if (function_exists('require_permission')) {
        require_permission('hardware_inventory.manage');
    } else {
        require_login();
    }
    hwi_entry_selftest($hwiModuleDir);
    exit;
}

/**
 * One-click collector setup: the installer script on a client PC asks this endpoint
 * where to deliver the JSON, so nobody has to type a UNC path by hand.
 *
 * Deliberately minimal: it reveals nothing about the fleet (no hostnames, no counts),
 * only the Inbox path, a scoped Collector download URL and a version. It requires a
 * 15-minute HTTPS capability issued by an authenticated manager; the Inbox is opt-in.
 */
if (isset($_GET['hwi_collector_bootstrap'])) {
    $stampRaw = (string) ($_GET['t'] ?? '');
    $token = (string) ($_GET['k'] ?? '');
    $stamp = preg_match('/^[0-9]{1,12}$/D', $stampRaw) === 1 ? (int) $stampRaw : 0;
    $enabled = function_exists('setting') && (string) setting('hwi_inbox_enabled', '0') === '1';
    if (!function_exists('hwi_is_https') || !hwi_is_https() || !$enabled
        || !function_exists('hwi_collector_capability_valid')
        || !hwi_collector_capability_valid('setup', $stamp, $token)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        exit('Collector bootstrap capability expired, invalid, or disabled.');
    }
    hwi_serve_download('oneliner');
}

if (isset($_GET['hwi_collector_setup'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');

    $hwiStampRaw = (string) ($_GET['t'] ?? '');
    $hwiToken = (string) ($_GET['k'] ?? '');
    $hwiStamp = preg_match('/^[0-9]{1,12}$/D', $hwiStampRaw) === 1 ? (int) $hwiStampRaw : 0;
    $hwiInboxEnabled = function_exists('setting') && (string) setting('hwi_inbox_enabled', '0') === '1';
    if (!function_exists('hwi_is_https') || !hwi_is_https()
        || !$hwiInboxEnabled
        || !function_exists('hwi_collector_capability_valid')
        || !hwi_collector_capability_valid('setup', $hwiStamp, $hwiToken)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'collector setup is disabled or the HTTPS capability is expired/invalid'], JSON_UNESCAPED_SLASHES);
        exit;
    }

    $abs = hwi_collector_public_url();
    if ($abs === null) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'invalid public server address'], JSON_UNESCAPED_SLASHES);
        exit;
    }
    $inbox = function_exists('hwi_inbox_dir') ? hwi_inbox_dir() : '';
    $usable = $inbox !== '' && (str_starts_with($inbox, '\\\\') || str_starts_with($inbox, '//'));
    $downloadStamp = time();
    $downloadToken = hwi_collector_capability_token('collector-download', $downloadStamp);
    $collectorUrl = $abs . '?hwi_collector_download=1&t=' . $downloadStamp . '&k=' . $downloadToken;
    $payload = [
        'ok' => true,
        'version' => trim((string) @file_get_contents(__DIR__ . '/VERSION')),
        'inbox_path' => $inbox,
        'inbox_usable' => $usable,
        'inbox_writable' => $inbox !== '' && is_dir($inbox) && is_writable($inbox),
        'collector_url' => $collectorUrl,
        'hint' => $usable
            ? 'Collector Inbox is unauthenticated; only use it with a dedicated restricted share and active-domain-host filtering. Agent is the authenticated option.'
            : 'The Inbox is a local server path; configure a dedicated restricted UNC share for remote Collector systems.',
    ];
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (isset($_GET['hwi_collector_download'])) {
    $stampRaw = (string) ($_GET['t'] ?? '');
    $token = (string) ($_GET['k'] ?? '');
    $stamp = preg_match('/^[0-9]{1,12}$/D', $stampRaw) === 1 ? (int) $stampRaw : 0;
    $enabled = function_exists('setting') && (string) setting('hwi_inbox_enabled', '0') === '1';
    if (!function_exists('hwi_is_https') || !hwi_is_https() || !$enabled
        || !function_exists('hwi_collector_capability_valid')
        || !hwi_collector_capability_valid('collector-download', $stamp, $token)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        exit('Collector download capability expired, invalid, or disabled.');
    }
    hwi_serve_download('collector');
}

$hwiBufferLevel = ob_get_level();
ob_start();
try {
    hardware_inventory_render_page();
} catch (Throwable $error) {
    while (ob_get_level() > $hwiBufferLevel) {
        ob_end_clean();
    }
    hwi_entry_failure($error);
}
