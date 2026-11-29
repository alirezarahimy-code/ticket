<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__) . '/modules/hardware-inventory/src/AgentAuthenticator.php';
require_once dirname(__DIR__) . '/modules/hardware-inventory/src/DirectorySyncService.php';

use Ticket\HardwareInventory\AgentAuthenticator;
use Ticket\HardwareInventory\DirectorySyncService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
    http_response_code(426);
    echo json_encode(['ok' => false, 'error' => 'همگام‌سازی Active Directory فقط از طریق HTTPS مجاز است.'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function hardware_inventory_directory_reply(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    hardware_inventory_directory_reply(405, ['ok' => false, 'error' => 'فقط POST مجاز است.']);
}
$length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($length <= 0 || $length > 4 * 1024 * 1024) {
    hardware_inventory_directory_reply(413, ['ok' => false, 'error' => 'حجم گزارش باید بین ۱ بایت تا ۴ مگابایت باشد.']);
}
$auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
if (!preg_match('/^Bearer\s+([a-f0-9]{64})$/i', $auth, $match)) {
    hardware_inventory_directory_reply(401, ['ok' => false, 'error' => 'توکن عامل ارسال نشده است.']);
}
try {
    $pdo = db();
    $agent = AgentAuthenticator::authenticate($pdo, $match[1]);
    if (!$agent) hardware_inventory_directory_reply(401, ['ok' => false, 'error' => 'توکن عامل نامعتبر یا لغوشده است.']);
    if ((int) ($agent['can_directory_sync'] ?? 0) !== 1) hardware_inventory_directory_reply(403, ['ok' => false, 'error' => 'این عامل مجوز همگام‌سازی Active Directory ندارد.']);
    if (function_exists('check_api_rate_limit')) {
        check_api_rate_limit('hardware_inventory_directory_' . (int) $agent['id'], 300, 60);
    }
    $raw = file_get_contents('php://input');
    $report = json_decode(is_string($raw) ? $raw : '', true);
    if (!is_array($report)) hardware_inventory_directory_reply(400, ['ok' => false, 'error' => 'بدنه JSON معتبر نیست.']);
    $result = DirectorySyncService::ingest($pdo, $agent, $report);
    hardware_inventory_directory_reply(200, ['ok' => true] + $result);
} catch (\PDOException $e) {
    if (function_exists('system_log')) system_log('error', 'hardware_inventory_directory_db', $e->getMessage());
    hardware_inventory_directory_reply(500, ['ok' => false, 'error' => 'خطای پایگاه داده هنگام همگام‌سازی دایرکتوری رخ داد.']);
} catch (\InvalidArgumentException | \RuntimeException $e) {
    hardware_inventory_directory_reply(422, ['ok' => false, 'error' => $e->getMessage()]);
} catch (\Throwable $e) {
    if (function_exists('system_log')) {
        system_log('error', 'hardware_inventory_directory_api', $e->getMessage(), ['agent' => $agent['agent_uuid'] ?? null]);
    }
    hardware_inventory_directory_reply(500, ['ok' => false, 'error' => 'همگام‌سازی دایرکتوری با خطای داخلی روبه‌رو شد.']);
}
