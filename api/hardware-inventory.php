<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__) . '/modules/hardware-inventory/src/AgentAuthenticator.php';
require_once dirname(__DIR__) . '/modules/hardware-inventory/src/InventoryService.php';

use Ticket\HardwareInventory\AgentAuthenticator;
use Ticket\HardwareInventory\InventoryService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function hardware_inventory_reply(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
    hardware_inventory_reply(426, ['ok' => false, 'error' => 'ارسال گزارش عامل فقط از طریق HTTPS مجاز است.']);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    hardware_inventory_reply(405, ['ok' => false, 'error' => 'فقط POST مجاز است.']);
}
$length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($length <= 0 || $length > 4 * 1024 * 1024) {
    hardware_inventory_reply(413, ['ok' => false, 'error' => 'حجم گزارش باید بین ۱ بایت تا ۴ مگابایت باشد.']);
}
$auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
if (!preg_match('/^Bearer\s+([a-f0-9]{64})$/i', $auth, $match)) {
    hardware_inventory_reply(401, ['ok' => false, 'error' => 'توکن عامل ارسال نشده است.']);
}
try {
    $pdo = db();
    $agent = AgentAuthenticator::authenticate($pdo, $match[1]);
    if (!$agent) hardware_inventory_reply(401, ['ok' => false, 'error' => 'توکن عامل نامعتبر یا لغوشده است.']);
    if (function_exists('check_api_rate_limit')) {
        check_api_rate_limit('hardware_inventory_agent_' . (int) $agent['id'], 120, 60);
    }
    $raw = file_get_contents('php://input');
    $report = json_decode(is_string($raw) ? $raw : '', true);
    if (!is_array($report)) hardware_inventory_reply(400, ['ok' => false, 'error' => 'بدنه JSON معتبر نیست.']);
    $result = InventoryService::ingest($pdo, $agent, $report);
    hardware_inventory_reply(200, ['ok' => true] + $result);
} catch (\PDOException $e) {
    if (function_exists('system_log')) system_log('error', 'hardware_inventory_db', $e->getMessage());
    hardware_inventory_reply(500, ['ok' => false, 'error' => 'خطای پایگاه داده هنگام ثبت گزارش رخ داد.']);
} catch (\InvalidArgumentException | \RuntimeException $e) {
    hardware_inventory_reply(422, ['ok' => false, 'error' => $e->getMessage()]);
} catch (\Throwable $e) {
    if (function_exists('system_log')) {
        system_log('error', 'hardware_inventory_api', $e->getMessage(), ['agent' => $agent['agent_uuid'] ?? null]);
    }
    hardware_inventory_reply(500, ['ok' => false, 'error' => 'ثبت گزارش با خطای داخلی روبه‌رو شد. شناسه عامل را به مدیر سامانه اعلام کنید.']);
}
