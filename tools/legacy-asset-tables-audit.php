<?php
declare(strict_types=1);

/**
 * Legacy «شناسنامه‌های فنی» tables — read-only audit (CLI only).
 *
 * The technical-identity screens were replaced by the Hardware Inventory module.
 * Their tables are still in the database; this tool says, for every one of them,
 * whether the running system still writes to it, how much space it takes and what
 * would happen if it were dropped. It never changes anything.
 *
 *   php tools/legacy-asset-tables-audit.php
 *   php tools/legacy-asset-tables-audit.php --sql      (also prints the drop script)
 *
 * Exit code 0 always; this is a report, not a test.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/bootstrap.php';

$showSql = in_array('--sql', $argv, true);

/** table => [status, who writes it now, what breaks if it is dropped] */
$tables = [
    'assets' => [
        'status' => 'فعال — حذف نکنید',
        'writer' => 'پل موجودی سخت‌افزار (AssetBridge)، اسکن دامنه، شناسایی سیستم در اولین ورود',
        'reader' => 'مرکز درخواست (فیلد «سیستم مرتبط»)، تیکت‌ها (FK با ON DELETE SET NULL)، داشبورد، جست‌وجوی سراسری',
        'risk' => 'حذف آن شناسهٔ تیکت‌های موجود را NULL می‌کند و فهرست «سیستم مرتبط» خالی می‌شود',
    ],
    'asset_history_events' => [
        'status' => 'فعال — حذف نکنید',
        'writer' => 'SLA تیکت و اکشن‌های مرکز درخواست',
        'reader' => 'تاریخچهٔ سیستم در تیکت‌ها',
        'risk' => 'رویدادهای تیکت روی سیستم از دست می‌رود',
    ],
    'asset_profiles' => [
        'status' => 'نیمه‌فعال',
        'writer' => 'اسکن دامنه (domain-scan)، API قدیمی inventory',
        'reader' => 'صفحه‌های شناسنامهٔ قدیمی (به ماژول ریدایرکت شده‌اند)',
        'risk' => 'فقط جزئیات برداشت قدیمی از دست می‌رود؛ داشبورد و تیکت به آن وابسته نیست',
    ],
    'asset_inventory_history' => [
        'status' => 'غیرفعال',
        'writer' => 'اسکن دامنه/API قدیمی (تاریخچهٔ برداشت)',
        'reader' => 'هیچ صفحهٔ فعالی',
        'risk' => 'تاریخچهٔ برداشت‌های قدیمی از دست می‌رود',
    ],
    'asset_memory_modules' => ['status' => 'غیرفعال', 'writer' => 'inventory قدیمی', 'reader' => 'هیچ', 'risk' => 'جزئیات رم قدیمی'],
    'asset_storage_devices' => ['status' => 'غیرفعال', 'writer' => 'inventory قدیمی', 'reader' => 'هیچ', 'risk' => 'جزئیات دیسک قدیمی'],
    'asset_graphics_adapters' => ['status' => 'غیرفعال', 'writer' => 'inventory قدیمی', 'reader' => 'هیچ', 'risk' => 'جزئیات گرافیک قدیمی'],
    'asset_peripherals' => ['status' => 'غیرفعال', 'writer' => 'inventory قدیمی', 'reader' => 'هیچ', 'risk' => 'جزئیات تجهیزات جانبی قدیمی'],
    'asset_relations' => ['status' => 'غیرفعال', 'writer' => 'اکشن قدیمی مرکز درخواست (بدون رابط کاربری)', 'reader' => 'هیچ', 'risk' => 'ارتباط بین سیستم‌ها'],
];

$pdo = db();
$existing = [];
try {
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $name) $existing[strtolower((string) $name)] = true;
} catch (Throwable $e) {
    fwrite(STDERR, 'خواندن فهرست جدول‌ها ناموفق بود: ' . $e->getMessage() . "\n");
    exit(1);
}

printf("%-30s %-10s %-12s %s\n", 'جدول', 'ردیف', 'حجم', 'وضعیت');
echo str_repeat('-', 96), "\n";
$totalBytes = 0;
foreach ($tables as $table => $meta) {
    if (!isset($existing[$table])) {
        printf("%-30s %-10s %-12s %s\n", $table, '—', '—', 'در این نصب نیست');
        continue;
    }
    $rows = 0;
    $bytes = 0;
    try { $rows = (int) $pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn(); } catch (Throwable) {}
    try {
        $size = $pdo->prepare('SELECT COALESCE(data_length + index_length, 0) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $size->execute([$table]);
        $bytes = (int) ($size->fetchColumn() ?: 0);
    } catch (Throwable) {}
    $totalBytes += $bytes;
    printf("%-30s %-10s %-12s %s\n", $table, number_format($rows), number_format($bytes / 1024, 0) . ' KB', $meta['status']);
}

echo "\nجمع کل: ", number_format($totalBytes / 1024 / 1024, 2), " مگابایت\n\n";
foreach ($tables as $table => $meta) {
    if (!isset($existing[$table])) continue;
    echo "• {$table}\n";
    echo "    نویسنده: {$meta['writer']}\n";
    echo "    خواننده: {$meta['reader']}\n";
    echo "    اگر حذف شود: {$meta['risk']}\n";
}

echo "\nنتیجه: جدول‌های «فعال» و «نیمه‌فعال» را نگه دارید. جدول‌های غیرفعال را فقط بعد از\n"
    . "پشتیبان‌گیری کامل می‌توان حذف کرد؛ سود عملی ندارند و حذف، دادهٔ تاریخی را برمی‌گرداند.\n"
    . "اگر روزی تصمیم گرفتید، اول آن‌ها را تغییر نام دهید تا حذف قابل بازگشت باشد.\n";

if ($showSql) {
    echo "\n-- فقط بعد از پشتیبان‌گیری کامل. ترتیب: تغییر نام (قابل بازگشت)، سپس حذف.\n";
    foreach (['asset_inventory_history', 'asset_memory_modules', 'asset_storage_devices', 'asset_graphics_adapters', 'asset_peripherals', 'asset_relations', 'asset_profiles'] as $table) {
        if (!isset($existing[$table])) continue;
        echo "RENAME TABLE `{$table}` TO `legacy_{$table}_unused`;\n";
    }
    echo "-- اگر چند هفته همه‌چیز درست بود:\n";
    foreach (['asset_inventory_history', 'asset_memory_modules', 'asset_storage_devices', 'asset_graphics_adapters', 'asset_peripherals', 'asset_relations', 'asset_profiles'] as $table) {
        if (!isset($existing[$table])) continue;
        echo "DROP TABLE `legacy_{$table}_unused`;\n";
    }
    echo "-- هرگز: DROP TABLE assets; یا DROP TABLE asset_history_events;\n";
}
