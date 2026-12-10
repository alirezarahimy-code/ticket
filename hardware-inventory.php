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

$hwiEntry = static function (string $file): bool {
    return is_file($file) && is_readable($file);
};

// The module must never render a blank 500 page. If its own files are missing or
// broken, the administrator gets a readable message instead of a white screen.
$hwiModuleDir = __DIR__ . '/modules/hardware-inventory';
if (!$hwiEntry($hwiModuleDir . '/Page.php')) {
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><title>ماژول موجودی سخت‌افزار نصب نشده است</title>'
        . '<body style="font-family:Tahoma,sans-serif;padding:40px;line-height:2">'
        . '<h1>ماژول موجودی سخت‌افزار نصب نشده است</h1>'
        . '<p>پوشهٔ <code dir="ltr">modules/hardware-inventory</code> در ریشهٔ نصب پیدا نشد یا کامل نیست.</p>'
        . '<p>بستهٔ ماژول را دوباره از حالت فشرده خارج کنید و مطمئن شوید همهٔ فایل‌های پوشه کپی شده‌اند.</p>'
        . '</body></html>';
    exit;
}

set_exception_handler(static function (Throwable $exception): void {
    error_log('[hardware-inventory] uncaught ' . get_class($exception) . ': ' . $exception->getMessage()
        . ' @ ' . $exception->getFile() . ':' . $exception->getLine());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=utf-8');
    }
    echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><title>خطای ماژول موجودی سخت‌افزار</title>'
        . '<body style="font-family:Tahoma,sans-serif;padding:40px;line-height:2">'
        . '<h1>عملیات کامل نشد</h1>'
        . '<p>یک خطای غیرمنتظره رخ داد. اگر تکرار شد، نشانی همین صفحه و زمان آن را به مدیر سامانه بگویید.</p>'
        . '<p><a href="hardware-inventory.php">بازگشت به صفحهٔ موجودی سخت‌افزار</a></p>'
        . '</body></html>';
});

require_once __DIR__ . '/bootstrap.php';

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

require_once $hwiModuleDir . '/Page.php';

hardware_inventory_render_page();
