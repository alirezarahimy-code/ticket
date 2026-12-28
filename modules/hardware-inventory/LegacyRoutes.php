<?php
declare(strict_types=1);

function hwi_route_allowed(array $user): bool
{
    return user_can($user, 'hardware_inventory.view')
        && (is_global_ticket_role((string) ($user['role'] ?? '')) || user_service_group($user) === 'it');
}

/** Route old bookmarks without forwarding their IDs as HWI IDs or replaying writes. */
function hwi_retired_destination(array $query, string $method, callable $hostnameForAsset): ?string
{
    $page = $query['page'] ?? null;
    $action = $query['action'] ?? null;
    $retired = ['assets','asset','asset-history','inventory','inventory-diagnostics','domain-scan'];
    if ($page !== 'hardware-inventory' && $action !== 'export_assets' && !in_array($page, $retired, true)) return null;
    if (!in_array($method, ['GET','HEAD'], true)) return '';
    if ($page === 'hardware-inventory' && $action !== 'export_assets') {
        unset($query['page']);
        return 'hardware-inventory.php' . ($query === [] ? '' : '?' . http_build_query($query));
    }
    if ($action === 'export_assets') return 'hardware-inventory.php?view=reports';
    if ($page === 'domain-scan') return 'hardware-inventory.php?view=settings';
    if ($page === 'inventory-diagnostics') return 'hardware-inventory.php?view=guide';
    $id = filter_var($query['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $hostname = (in_array($page, ['asset','asset-history','inventory'], true) && $id !== false) ? $hostnameForAsset($id) : '';
    return 'hardware-inventory.php?view=computers' . ($hostname !== '' ? '&q=' . rawurlencode($hostname) : '');
}

function hwi_redirect_retired_route(): void
{
    $destination = hwi_retired_destination($_GET, strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')), static function (int $id): string {
        $viewer = require_permission('hardware_inventory.view');
        // Do not disclose old record names to accounts lacking access to the old data.
        if (!hwi_route_allowed($viewer) || !user_can($viewer, 'assets.view')
            || !is_global_ticket_role((string) ($viewer['role'] ?? ''))) return '';
        try {
            $stmt = db()->prepare('SELECT hostname FROM assets WHERE id = ? LIMIT 1');
            $stmt->execute([$id]);
            return trim((string) $stmt->fetchColumn());
        } catch (Throwable) {
            return '';
        }
    });
    if ($destination === null) return;
    if ($destination === '') {
        header('Allow: GET, HEAD');
        http_response_code(405);
        exit('این مسیر بازنشسته شده است. عملیات را از ماژول موجودی سخت‌افزار انجام دهید.');
    }
    header('Cache-Control: no-store');
    header('Location: ' . $destination, true, 303);
    exit;
}
