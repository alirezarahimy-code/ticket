<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/modules/fleet/FleetService.php';
require_once __DIR__ . '/modules/fleet/FleetGeoClient.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

function fleet_map_api_reply(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$user = current_user();
if (!$user || empty($user['id'])) {
    fleet_map_api_reply(401, ['ok' => false, 'error' => 'نشست کاربری معتبر نیست؛ لطفاً دوباره وارد شوید.']);
}
$allowed = user_can_any($user, [
    'fleet.request.create',
    'fleet.destination.view',
    'fleet.destination.manage',
    'fleet.dispatch.view',
    'fleet.mission.view',
    'fleet.executive_service.view',
    'fleet.executive_service.manage',
]);
if (!$allowed) {
    security_log_access_denied($user, 'fleet.geo.search|resolve|route', 'fleet-map-api');
    fleet_map_api_reply(403, ['ok' => false, 'error' => 'دسترسی به سرویس مکانی مجاز نیست.']);
}

function fleet_map_cache_root(): string
{
    return rtrim(APP_ROOT, "/\\") . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'fleet-offline' . DIRECTORY_SEPARATOR . 'tile-cache';
}

function fleet_map_cache_version(): string
{
    $verFile = fleet_map_cache_root() . DIRECTORY_SEPARATOR . '.version';
    $raw = is_file($verFile) ? trim((string) @file_get_contents($verFile)) : '';
    $clean = preg_replace('/[^a-zA-Z0-9_-]/', '', $raw) ?? '';
    return ($clean !== '' && strlen($clean) <= 32) ? $clean : 'v1';
}

function fleet_map_bump_cache_version(): string
{
    $root = fleet_map_cache_root();
    if (!is_dir($root)) {
        @mkdir($root, 0750, true);
    }
    $newVer = 'v' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(3));
    @file_put_contents($root . DIRECTORY_SEPARATOR . '.version', $newVer . "\n", LOCK_EX);
    // Clean up older version directories best-effort so disk space stays compact
    $entries = @scandir($root);
    if (is_array($entries)) {
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === '.version' || $entry === $newVer) {
                continue;
            }
            $oldDir = $root . DIRECTORY_SEPARATOR . $entry;
            if (!is_dir($oldDir) || is_link($oldDir)) {
                continue;
            }
            try {
                $it = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($oldDir, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::CHILD_FIRST
                );
                foreach ($it as $item) {
                    if ($item->isDir() && !$item->isLink()) {
                        @rmdir($item->getPathname());
                    } else {
                        @unlink($item->getPathname());
                    }
                }
                @rmdir($oldDir);
            } catch (Throwable) {
            }
        }
    }
    return $newVer;
}

function fleet_map_client_accepts_gzip(): bool
{
    $ae = strtolower((string) ($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''));
    return str_contains($ae, 'gzip');
}

function fleet_map_emit_mvt_bytes(string $payload, bool $isGzip, string $etag, string $cacheStatus): never
{
    $ifNoneMatch = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
    header('Content-Type: application/vnd.mapbox-vector-tile');
    header('Cache-Control: private, max-age=86400');
    header('ETag: ' . $etag);
    header('Vary: Accept-Encoding');
    header('X-Fleet-Tile-Cache: ' . $cacheStatus);
    if ($ifNoneMatch !== '' && ($ifNoneMatch === $etag || $ifNoneMatch === 'W/' . $etag)) {
        http_response_code(304);
        exit;
    }
    if ($isGzip) {
        header('Content-Encoding: gzip');
    }
    header('Content-Length: ' . strlen($payload));
    echo $payload;
    exit;
}

try {
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $action = trim((string) ($_GET['action'] ?? ''));
    $allowedActions = ['tile', 'zones', 'clear_tile_cache', 'destinations', 'search', 'reverse', 'republish', 'pin', 'pin_home', 'resolve', 'route'];
    if (!in_array($action, $allowedActions, true)) {
        fleet_map_api_reply(400, ['ok' => false, 'error' => 'عملیات درخواستی معتبر نیست.']);
    }
    $rateLimit = $action === 'tile' ? 1800 : (in_array($action, ['search', 'reverse'], true) ? 180 : 60);
    check_api_rate_limit('fleet_geo_' . $action, $rateLimit, 60);

    // Release PHP file session lock immediately on read-only actions so parallel map tiles never serialize.
    if ($method === 'GET' && in_array($action, ['tile', 'zones', 'destinations', 'search', 'reverse'], true) && session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    if ($method === 'GET' && $action === 'tile') {
        $z = filter_var($_GET['z'] ?? null, FILTER_VALIDATE_INT);
        $x = filter_var($_GET['x'] ?? null, FILTER_VALIDATE_INT);
        $y = filter_var($_GET['y'] ?? null, FILTER_VALIDATE_INT);
        if ($z === false || $x === false || $y === false || $z < 0 || $z > 18 || $x < 0 || $y < 0 || $x >= (1 << $z) || $y >= (1 << $z)) {
            fleet_map_api_reply(400, ['ok' => false, 'error' => 'مختصات کاشی معتبر نیست.']);
        }
        $z = (int) $z;
        $x = (int) $x;
        $y = (int) $y;
        $ver = fleet_map_cache_version();
        $cacheEnabled = $z <= 16 && function_exists('gzencode') && function_exists('gzdecode');
        $cacheDir = fleet_map_cache_root() . DIRECTORY_SEPARATOR . $ver . DIRECTORY_SEPARATOR . $z . DIRECTORY_SEPARATOR . $x;
        $cacheFile = $cacheDir . DIRECTORY_SEPARATOR . $y . '.pbf.gz';
        $acceptGzip = fleet_map_client_accepts_gzip();

        if ($cacheEnabled && is_file($cacheFile) && is_readable($cacheFile)) {
            $gzBytes = @file_get_contents($cacheFile);
            if (is_string($gzBytes) && strlen($gzBytes) >= 2 && $gzBytes[0] === "\x1f" && $gzBytes[1] === "\x8b") {
                $etag = sprintf('"ft-%s-%d-%d-%d-%x"', $ver, $z, $x, $y, strlen($gzBytes));
                if ($acceptGzip) {
                    fleet_map_emit_mvt_bytes($gzBytes, true, $etag, 'HIT');
                }
                $decoded = @gzdecode($gzBytes);
                if (is_string($decoded)) {
                    fleet_map_emit_mvt_bytes($decoded, false, $etag, 'HIT');
                }
            }
        }

        try {
            $tile = fleet_geo_tile($z, $x, $y);
        } catch (RuntimeException $e) {
            http_response_code(str_contains($e->getMessage(), 'هنوز در تنظیمات') ? 503 : 502);
            echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($cacheEnabled) {
            $gz = @gzencode($tile, 6);
            if (is_string($gz)) {
                if (!is_dir($cacheDir)) {
                    @mkdir($cacheDir, 0750, true);
                }
                if (is_dir($cacheDir) && is_writable($cacheDir)) {
                    $tmp = $cacheFile . '.tmp.' . getmypid() . '.' . mt_rand(1000, 9999);
                    if (@file_put_contents($tmp, $gz) !== false) {
                        if (!@rename($tmp, $cacheFile)) {
                            @unlink($tmp);
                        }
                    }
                }
                $etag = sprintf('"ft-%s-%d-%d-%d-%x"', $ver, $z, $x, $y, strlen($gz));
                if ($acceptGzip) {
                    fleet_map_emit_mvt_bytes($gz, true, $etag, 'MISS');
                }
                fleet_map_emit_mvt_bytes($tile, false, $etag, 'MISS');
            }
        }

        $etag = sprintf('"ft-%s-%d-%d-%d-%x"', $ver, $z, $x, $y, strlen($tile));
        fleet_map_emit_mvt_bytes($tile, false, $etag, 'BYPASS');
    }

    if ($method === 'GET' && $action === 'zones') {
        $ver = fleet_map_cache_version();
        $zDir = fleet_map_cache_root() . DIRECTORY_SEPARATOR . $ver;
        $zFile = $zDir . DIRECTORY_SEPARATOR . 'zones.geojson.gz';
        if (function_exists('gzdecode') && is_file($zFile) && is_readable($zFile)) {
            $gz = @file_get_contents($zFile);
            if (is_string($gz)) {
                $raw = @gzdecode($gz);
                if (is_string($raw) && $raw !== '') {
                    header('Cache-Control: private, max-age=3600');
                    header('X-Fleet-Zone-Cache: HIT');
                    echo json_encode(['ok' => true, 'result' => json_decode($raw, true)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    exit;
                }
            }
        }
        if (!fleet_geo_configured()) {
            fleet_map_api_reply(200, ['ok' => true, 'result' => ['type' => 'FeatureCollection', 'source' => 'none', 'features' => []]]);
        }
        try {
            $zones = fleet_geo_zones();
        } catch (RuntimeException) {
            fleet_map_api_reply(200, ['ok' => true, 'result' => ['type' => 'FeatureCollection', 'source' => 'none', 'features' => []]]);
        }
        if (function_exists('gzencode') && !empty($zones['features'])) {
            $encoded = json_encode($zones, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (is_string($encoded)) {
                if (!is_dir($zDir)) {
                    @mkdir($zDir, 0750, true);
                }
                $gz = @gzencode($encoded, 6);
                if (is_string($gz) && is_dir($zDir) && is_writable($zDir)) {
                    @file_put_contents($zFile, $gz, LOCK_EX);
                }
            }
        }
        header('Cache-Control: private, max-age=3600');
        fleet_map_api_reply(200, ['ok' => true, 'result' => $zones]);
    }

    if ($method === 'POST' && $action === 'clear_tile_cache') {
        if (!user_can($user, 'fleet.settings.manage')) {
            security_log_access_denied($user, 'fleet.settings.manage', 'fleet-map-api-clear-cache');
            fleet_map_api_reply(403, ['ok' => false, 'error' => 'مجوز پاک‌سازی کش نقشه را ندارید.']);
        }
        require_csrf(false);
        $newVer = fleet_map_bump_cache_version();
        fleet_map_api_reply(200, ['ok' => true, 'result' => ['version' => $newVer]]);
    }

    fleet_require_schema();

    if ($method === 'GET' && $action === 'destinations') {
        $rows = db()->query(
            'SELECT id, destination_code, title, destination_type, geo_ref, address_snapshot, is_restricted
             FROM fleet_destinations
             WHERE is_active = 1
             ORDER BY destination_type = \'office\' DESC, title ASC
             LIMIT 300'
        )->fetchAll(PDO::FETCH_ASSOC);
        $items = array_map(static fn(array $r): array => [
            'id' => (int) $r['id'],
            'destination_code' => (string) $r['destination_code'],
            'title' => (string) $r['title'],
            'label' => (string) $r['title'],
            'destination_type' => (string) $r['destination_type'],
            'geo_ref' => strtolower((string) $r['geo_ref']),
            'display_address' => (string) ($r['address_snapshot'] ?? ''),
            'is_restricted' => (int) $r['is_restricted'] === 1,
            'is_org_destination' => true,
        ], $rows);
        fleet_map_api_reply(200, [
            'ok' => true,
            'geo_enabled' => fleet_geo_configured(),
            'result' => ['items' => $items],
        ]);
    }

    if ($method === 'GET' && $action === 'search') {
        $result = fleet_geo_search((string) ($_GET['q'] ?? ''), (int) ($_GET['limit'] ?? 60));
        if (!isset($result['items']) || !is_array($result['items'])) {
            fleet_map_api_reply(502, ['ok' => false, 'error' => 'ساختار پاسخ جست‌وجوی مکان معتبر نیست.']);
        }
        $allowedRefs = array_fill_keys(array_map(static fn ($ref): string => strtolower((string) $ref), db()->query('SELECT geo_ref FROM fleet_destinations WHERE is_active = 1')->fetchAll(PDO::FETCH_COLUMN)), true);
        $beforeCount = count($result['items']);
        $result['items'] = array_values(array_filter($result['items'], static function ($item) use ($allowedRefs): bool {
            return is_array($item) && isset($item['geo_ref'])
                && ((int) ($item['is_public_osm'] ?? 0) === 1 || isset($allowedRefs[strtolower((string) $item['geo_ref'])]));
        }));
        $removedCount = max(0, $beforeCount - count($result['items']));
        $result['total_matched'] = max(count($result['items']), (int) ($result['total_matched'] ?? count($result['items'])) - $removedCount);
        fleet_map_api_reply(200, ['ok' => true, 'result' => $result]);
    }

    if ($method === 'GET' && $action === 'reverse') {
        $lat = filter_var($_GET['lat'] ?? null, FILTER_VALIDATE_FLOAT);
        $lng = filter_var($_GET['lng'] ?? null, FILTER_VALIDATE_FLOAT);
        if ($lat === false || $lng === false
            || !is_finite((float) $lat) || !is_finite((float) $lng)
            || (float) $lat < -90.0 || (float) $lat > 90.0
            || (float) $lng < -180.0 || (float) $lng > 180.0) {
            fleet_map_api_reply(422, ['ok' => false, 'error' => 'مختصات نقطه معتبر نیست.']);
        }
        $result = fleet_geo_reverse((float) $lat, (float) $lng);
        fleet_map_api_reply(200, ['ok' => true, 'result' => $result]);
    }

    if ($method === 'POST' && $action === 'republish') {
        if (!user_can($user, 'fleet.destination.manage')) {
            security_log_access_denied($user, 'fleet.destination.manage', 'fleet-map-api-republish');
            fleet_map_api_reply(403, ['ok' => false, 'error' => 'مجوز انتشار مقصد را ندارید.']);
        }
        require_csrf(false);
        $contentType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
        if ($contentType !== 'application/json') fleet_map_api_reply(415, ['ok' => false, 'error' => 'نوع محتوای درخواست باید JSON باشد.']);
        $raw = file_get_contents('php://input', false, null, 0, 16385);
        if (!is_string($raw) || strlen($raw) > 16384) fleet_map_api_reply(413, ['ok' => false, 'error' => 'اندازه درخواست از حد مجاز بیشتر است.']);
        try { $input = json_decode($raw, true, 32, JSON_THROW_ON_ERROR); }
        catch (JsonException) { fleet_map_api_reply(400, ['ok' => false, 'error' => 'بدنه JSON معتبر نیست.']); }
        if (!is_array($input)) fleet_map_api_reply(400, ['ok' => false, 'error' => 'ساختار درخواست معتبر نیست.']);
        $refs = fleet_geo_validate_refs([$input['geo_ref'] ?? null], 1);
        $active = db()->prepare('SELECT id FROM fleet_destinations WHERE geo_ref = ? AND is_active = 1 LIMIT 1');
        $active->execute([$refs[0]]);
        $destinationId = (int) ($active->fetchColumn() ?: 0);
        if ($destinationId <= 0) fleet_map_api_reply(404, ['ok' => false, 'error' => 'مقصد فعال پیدا نشد.']);
        fleet_geo_publish_pin($refs[0]);
        fleet_map_api_reply(200, ['ok' => true, 'result' => ['destination_id' => $destinationId, 'geo_ref' => $refs[0], 'published' => true]]);
    }

    if ($method === 'POST' && $action === 'pin_home') {
        if (!user_can($user, 'fleet.executive_service.manage')) {
            security_log_access_denied($user, 'fleet.executive_service.manage', 'fleet-map-api-pin-home');
            fleet_map_api_reply(403, ['ok' => false, 'error' => 'مجوز ثبت نقطه محرمانه منزل مدیران را ندارید.']);
        }
        require_csrf(false);
        $contentType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
        if ($contentType !== 'application/json') fleet_map_api_reply(415, ['ok' => false, 'error' => 'نوع محتوای درخواست باید JSON باشد.']);
        $raw = file_get_contents('php://input', false, null, 0, 16385);
        if (!is_string($raw) || strlen($raw) > 16384) fleet_map_api_reply(413, ['ok' => false, 'error' => 'اندازه درخواست از حد مجاز بیشتر است.']);
        try { $input = json_decode($raw, true, 32, JSON_THROW_ON_ERROR); }
        catch (JsonException) { fleet_map_api_reply(400, ['ok' => false, 'error' => 'بدنه JSON معتبر نیست.']); }
        if (!is_array($input)) fleet_map_api_reply(400, ['ok' => false, 'error' => 'ساختار درخواست معتبر نیست.']);
        $label = trim((string) ($input['label'] ?? ''));
        $address = trim((string) ($input['address_snapshot'] ?? ''));
        $latitude = filter_var($input['latitude'] ?? null, FILTER_VALIDATE_FLOAT);
        $longitude = filter_var($input['longitude'] ?? null, FILTER_VALIDATE_FLOAT);
        if ($latitude === false || $longitude === false
            || !is_finite((float) $latitude) || !is_finite((float) $longitude)) {
            fleet_map_api_reply(422, ['ok' => false, 'error' => 'مختصات نقطه منزل معتبر نیست.']);
        }
        $pin = fleet_geo_create_home_pin((float) $latitude, (float) $longitude, $label !== '' ? $label : 'منزل عضو سرویس مدیران', $address);
        try {
            fleet_audit(
                db(),
                (int) $user['id'],
                'executive_home_pin',
                0,
                'executive_home_pin_created',
                ['geo_ref' => $pin['geo_ref'], 'coverage_code' => $pin['coverage_code'], 'visibility' => 'private'],
                'ثبت نقطه محرمانه منزل بدون انتشار در جست‌وجوی عمومی'
            );
        } catch (Throwable $auditErr) {
            error_log('[fleet-map] failed to audit executive home pin: ' . $auditErr->getMessage());
        }
        fleet_map_api_reply(201, ['ok' => true, 'result' => ['geo_ref' => $pin['geo_ref'], 'coverage_code' => $pin['coverage_code'], 'visibility' => 'private']]);
    }

    if ($method === 'POST' && $action === 'pin') {
        if (!user_can($user, 'fleet.destination.manage')) {
            security_log_access_denied($user, 'fleet.destination.manage', 'fleet-map-api-pin');
            fleet_map_api_reply(403, ['ok' => false, 'error' => 'مجوز ثبت نقطه مقصد را ندارید.']);
        }
        require_csrf(false);
        $contentType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
        if ($contentType !== 'application/json') fleet_map_api_reply(415, ['ok' => false, 'error' => 'نوع محتوای درخواست باید JSON باشد.']);
        $raw = file_get_contents('php://input', false, null, 0, 16385);
        if (!is_string($raw) || strlen($raw) > 16384) fleet_map_api_reply(413, ['ok' => false, 'error' => 'اندازه درخواست از حد مجاز بیشتر است.']);
        try { $input = json_decode($raw, true, 32, JSON_THROW_ON_ERROR); }
        catch (JsonException) { fleet_map_api_reply(400, ['ok' => false, 'error' => 'بدنه JSON معتبر نیست.']); }
        if (!is_array($input)) fleet_map_api_reply(400, ['ok' => false, 'error' => 'ساختار درخواست معتبر نیست.']);
        $code = strtoupper(trim(fleet_normalize_digits((string) ($input['destination_code'] ?? ''))));
        $title = trim((string) ($input['title'] ?? ''));
        $type = trim((string) ($input['destination_type'] ?? 'other'));
        $address = trim((string) ($input['address_snapshot'] ?? ''));
        $notes = trim((string) ($input['notes'] ?? ''));
        $latitude = filter_var($input['latitude'] ?? null, FILTER_VALIDATE_FLOAT);
        $longitude = filter_var($input['longitude'] ?? null, FILTER_VALIDATE_FLOAT);
        if (!preg_match('/^[A-Z0-9_-]{2,40}$/', $code) || $title === ''
            || $latitude === false || $longitude === false
            || !is_finite((float) $latitude) || !is_finite((float) $longitude)) {
            fleet_map_api_reply(422, ['ok' => false, 'error' => 'کد، عنوان یا مختصات مقصد معتبر نیست.']);
        }
        $duplicate = db()->prepare('SELECT id FROM fleet_destinations WHERE destination_code = ? LIMIT 1');
        $duplicate->execute([$code]);
        if ($duplicate->fetchColumn()) fleet_map_api_reply(409, ['ok' => false, 'error' => 'کد مقصد قبلاً ثبت شده است.']);
        $pin = fleet_geo_create_pin((float) $latitude, (float) $longitude, $title, $address);
        $destinationInput = [
            'destination_code' => $code,
            'title' => $title,
            'destination_type' => $type,
            'geo_ref' => $pin['geo_ref'],
            'address_snapshot' => $address,
            'notes' => $notes,
            'is_restricted' => !empty($input['is_restricted']) ? 1 : 0,
        ];
        try {
            $destinationId = fleet_save_destination($user, $destinationInput, true);
        } catch (Throwable $saveError) {
            try { fleet_geo_discard_pin($pin['geo_ref']); }
            catch (Throwable $discardError) { error_log('[fleet-map] pending pin cleanup failed: ' . $discardError->getMessage()); }
            throw $saveError;
        }
        $published = true;
        try {
            fleet_geo_publish_pin($pin['geo_ref']);
        } catch (Throwable $publishError) {
            $published = false;
            error_log('[fleet-map] destination saved but public pin publish failed: ' . $publishError->getMessage());
        }
        fleet_map_api_reply(201, [
            'ok' => true,
            'result' => ['destination_id' => $destinationId, 'geo_ref' => $pin['geo_ref'], 'published' => $published],
            'warning' => $published ? null : 'مقصد ثبت شد اما انتشار نقطه برای جست‌وجوی عمومی کامل نشد؛ برای اصلاح، سرویس مکانی را بررسی کنید.',
        ]);
    }

    if ($method === 'POST' && $action === 'resolve') {
        require_csrf(false);
        $contentType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
        if ($contentType !== 'application/json') fleet_map_api_reply(415, ['ok' => false, 'error' => 'نوع محتوای درخواست باید JSON باشد.']);
        $raw = file_get_contents('php://input', false, null, 0, 16385);
        if (!is_string($raw) || strlen($raw) > 16384) fleet_map_api_reply(413, ['ok' => false, 'error' => 'اندازه درخواست از حد مجاز بیشتر است.']);
        try { $input = json_decode($raw, true, 32, JSON_THROW_ON_ERROR); }
        catch (JsonException) { fleet_map_api_reply(400, ['ok' => false, 'error' => 'بدنه JSON معتبر نیست.']); }
        if (!is_array($input) || !is_array($input['geo_refs'] ?? null)) fleet_map_api_reply(422, ['ok' => false, 'error' => 'فهرست نقاط مکانی معتبر نیست.']);
        $refs = fleet_geo_validate_refs($input['geo_refs'], 1);
        $knownQuery = db()->prepare('SELECT geo_ref FROM fleet_destinations WHERE is_active = 1 AND geo_ref = ?');
        $knownQuery->execute([$refs[0]]);
        $isActiveDestination = (bool) $knownQuery->fetchColumn();
        if (!$isActiveDestination) {
            try {
                $public = fleet_geo_resolve_public($refs);
            } catch (RuntimeException $resolveErr) {
                $msg = $resolveErr->getMessage();
                if (str_contains($msg, 'در سرویس نقشه یافت نشد') || str_contains($msg, 'وضعیت HTTP: 422') || str_contains($msg, 'شناسه نقطه مکانی')) {
                    fleet_map_api_reply(403, ['ok' => false, 'error' => 'این نقطه عمومی یا مقصد فعال ناوگان نیست.']);
                }
                throw $resolveErr;
            }
            if (empty($public['items'])) fleet_map_api_reply(403, ['ok' => false, 'error' => 'این نقطه عمومی یا مقصد فعال ناوگان نیست.']);
            fleet_map_api_reply(200, ['ok' => true, 'result' => $public]);
        }
        try {
            $result = fleet_geo_resolve($refs);
        } catch (RuntimeException $resolveErr) {
            $msg = $resolveErr->getMessage();
            if (str_contains($msg, 'در سرویس نقشه یافت نشد') || str_contains($msg, 'همه نقاط درخواستی را resolve نکرد')) {
                fleet_map_api_reply(404, ['ok' => false, 'error' => 'مختصات این مقصد سازمانی هنوز در سرویس نقشه ثبت نشده است.']);
            }
            throw $resolveErr;
        }
        fleet_map_api_reply(200, ['ok' => true, 'result' => $result]);
    }

    if ($method !== 'POST' || $action !== 'route') {
        fleet_map_api_reply(405, ['ok' => false, 'error' => 'روش یا عملیات درخواست پشتیبانی نمی‌شود.']);
    }
    if (!user_can_any($user, ['fleet.request.create', 'fleet.dispatch.view', 'fleet.mission.view', 'fleet.executive_service.view', 'fleet.executive_service.manage'])) {
        security_log_access_denied($user, 'fleet.geo.route', 'fleet-map-api');
        fleet_map_api_reply(403, ['ok' => false, 'error' => 'مجوز محاسبه مسیر ناوگان را ندارید.']);
    }

    require_csrf(false);
    $contentType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
    if ($contentType !== 'application/json') {
        fleet_map_api_reply(415, ['ok' => false, 'error' => 'نوع محتوای درخواست باید JSON باشد.']);
    }
    $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($contentLength > 16384) {
        fleet_map_api_reply(413, ['ok' => false, 'error' => 'اندازه درخواست از حد مجاز بیشتر است.']);
    }
    $raw = file_get_contents('php://input', false, null, 0, 16385);
    if (!is_string($raw) || strlen($raw) > 16384) {
        fleet_map_api_reply(413, ['ok' => false, 'error' => 'اندازه درخواست از حد مجاز بیشتر است.']);
    }
    try {
        $input = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        fleet_map_api_reply(400, ['ok' => false, 'error' => 'بدنه JSON معتبر نیست.']);
    }
    if (!is_array($input)) {
        fleet_map_api_reply(400, ['ok' => false, 'error' => 'ساختار درخواست معتبر نیست.']);
    }

    $useMixedStops = isset($input['stops']) && is_array($input['stops']);
    $normalizedStops = [];
    $geoRefs = [];
    $hasCoordStops = false;

    if ($useMixedStops) {
        $rawStops = $input['stops'];
        if (count($rawStops) < 2 || count($rawStops) > 12) {
            fleet_map_api_reply(422, ['ok' => false, 'error' => 'برای محاسبه مسیر بین ۲ تا ۱۲ نقطه لازم است.']);
        }
        $uuidPattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';
        foreach ($rawStops as $st) {
            if (!is_array($st)) {
                fleet_map_api_reply(422, ['ok' => false, 'error' => 'ساختار یکی از نقاط مسیر معتبر نیست.']);
            }
            if (isset($st['geo_ref']) && is_string($st['geo_ref']) && trim($st['geo_ref']) !== '') {
                $ref = strtolower(trim($st['geo_ref']));
                if (preg_match($uuidPattern, $ref) !== 1) {
                    fleet_map_api_reply(422, ['ok' => false, 'error' => 'شناسه مکانی یکی از نقاط مسیر معتبر نیست.']);
                }
                $geoRefs[] = $ref;
                $normalizedStops[] = ['geo_ref' => $ref];
                continue;
            }
            $lat = filter_var($st['latitude'] ?? null, FILTER_VALIDATE_FLOAT);
            $lng = filter_var($st['longitude'] ?? null, FILTER_VALIDATE_FLOAT);
            if ($lat === false || $lng === false
                || !is_finite((float) $lat) || !is_finite((float) $lng)
                || (float) $lat < -90.0 || (float) $lat > 90.0
                || (float) $lng < -180.0 || (float) $lng > 180.0) {
                fleet_map_api_reply(422, ['ok' => false, 'error' => 'مختصات یکی از نقاط مسیر معتبر نیست.']);
            }
            $hasCoordStops = true;
            $label = isset($st['label']) && is_string($st['label'])
                ? mb_substr(trim($st['label']), 0, 190, 'UTF-8')
                : '';
            $normalizedStops[] = [
                'latitude' => round((float) $lat, 6),
                'longitude' => round((float) $lng, 6),
                'label' => $label !== '' ? $label : sprintf('%.5f, %.5f', (float) $lat, (float) $lng),
            ];
        }
    } else {
        $rawRefs = $input['geo_refs'] ?? null;
        if (!is_array($rawRefs)) {
            fleet_map_api_reply(422, ['ok' => false, 'error' => 'فهرست شناسه‌ها یا نقاط مکانی ارسال نشده است.']);
        }
        $geoRefs = fleet_geo_validate_refs($rawRefs, 12);
        if (count($geoRefs) < 2) {
            fleet_map_api_reply(422, ['ok' => false, 'error' => 'برای محاسبه مسیر حداقل دو نقطه لازم است.']);
        }
        foreach ($geoRefs as $ref) {
            $normalizedStops[] = ['geo_ref' => $ref];
        }
    }

    $requestedHomeRefs = [];
    $serviceId = false;
    if ($geoRefs !== []) {
        $uniqueRefs = array_values(array_unique($geoRefs));
        $marks = implode(',', array_fill(0, count($uniqueRefs), '?'));
        $query = db()->prepare("SELECT geo_ref FROM fleet_destinations WHERE is_active = 1 AND geo_ref IN ($marks)");
        $query->execute($uniqueRefs);
        $knownRefs = array_fill_keys(array_map(static fn ($ref): string => strtolower((string) $ref), $query->fetchAll(PDO::FETCH_COLUMN)), true);

        // Executive-service home points are valid routing stops, but must never
        // become generally searchable destinations. Only users already allowed
        // to view executive services may route through active member home refs.
        $unresolvedRefs = array_values(array_filter($uniqueRefs, static function (string $ref) use ($knownRefs): bool {
            return !isset($knownRefs[$ref]);
        }));
        if ($unresolvedRefs !== []) {
            try {
                $publicPlaces = fleet_geo_resolve_public($unresolvedRefs);
                foreach (($publicPlaces['items'] ?? []) as $publicPlace) {
                    if (isset($publicPlace['geo_ref'])) $knownRefs[strtolower((string) $publicPlace['geo_ref'])] = true;
                }
            } catch (RuntimeException $resolveErr) {
                $msg = $resolveErr->getMessage();
                if (!str_contains($msg, 'در سرویس نقشه یافت نشد') && !str_contains($msg, 'وضعیت HTTP: 422')) {
                    throw $resolveErr;
                }
            }
        }
        $requestedHomeRefs = array_values(array_filter($uniqueRefs, static function (string $ref) use ($knownRefs): bool {
            return !isset($knownRefs[$ref]);
        }));
        if ($requestedHomeRefs !== []) {
            if (!user_can_any($user, ['fleet.executive_service.view', 'fleet.executive_service.manage'])) {
                fleet_map_api_reply(403, ['ok' => false, 'error' => 'یکی از نقاط مسیر در فهرست مقصدهای مجاز ناوگان نیست.']);
            }
            $homeMarks = implode(',', array_fill(0, count($requestedHomeRefs), '?'));
            $anyHomeQuery = db()->prepare(
                "SELECT DISTINCT sm.home_geo_ref
                 FROM fleet_executive_service_members sm
                 JOIN fleet_executive_services es ON es.id = sm.service_id
                 WHERE sm.is_active = 1
                   AND es.is_active = 1
                   AND sm.valid_from <= CURRENT_DATE()
                   AND (sm.valid_until IS NULL OR sm.valid_until >= CURRENT_DATE())
                   AND sm.home_geo_ref IN ($homeMarks)"
            );
            $anyHomeQuery->execute($requestedHomeRefs);
            if (!$anyHomeQuery->fetchColumn()) {
                fleet_map_api_reply(403, ['ok' => false, 'error' => 'یکی از نقاط مسیر در فهرست مقصدهای مجاز ناوگان یا سرویس مدیران نیست.']);
            }
            // Prevent distance-trilateration against confidential home coordinates via arbitrary map coords.
            if ($hasCoordStops) {
                fleet_map_api_reply(403, ['ok' => false, 'error' => 'برای حفظ حریم خصوصی نقاط منزل سرویس مدیران، ترکیب آن‌ها با مختصات دلخواه نقشه مجاز نیست.']);
            }
            $serviceId = filter_var($input['service_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($serviceId === false) {
                fleet_map_api_reply(422, ['ok' => false, 'error' => 'شناسه سرویس مدیران برای مسیر دارای نقاط منزل الزامی است.']);
            }
            $homeQuery = db()->prepare(
                "SELECT DISTINCT sm.home_geo_ref
                 FROM fleet_executive_service_members sm
                 JOIN fleet_executive_services es ON es.id = sm.service_id
                 WHERE sm.service_id = ?
                   AND sm.is_active = 1
                   AND es.is_active = 1
                   AND sm.valid_from <= CURRENT_DATE()
                   AND (sm.valid_until IS NULL OR sm.valid_until >= CURRENT_DATE())
                   AND sm.home_geo_ref IN ($homeMarks)"
            );
            $homeQuery->execute(array_merge([$serviceId], $requestedHomeRefs));
            foreach ($homeQuery->fetchAll(PDO::FETCH_COLUMN) as $homeRef) {
                $knownRefs[strtolower((string) $homeRef)] = true;
            }
        }

        foreach ($geoRefs as $geoRef) {
            if (!isset($knownRefs[$geoRef])) {
                fleet_map_api_reply(403, ['ok' => false, 'error' => 'یکی از نقاط مسیر در فهرست مقصدهای مجاز ناوگان یا سرویس مدیران نیست.']);
            }
        }
    }

    $profile = (string) ($input['profile'] ?? 'auto');
    $preference = strtolower(trim((string) ($input['preference'] ?? 'shortest')));
    if (!in_array($preference, ['shortest', 'fastest'], true)) {
        fleet_map_api_reply(422, ['ok' => false, 'error' => 'اولویت مسیریابی معتبر نیست.']);
    }
    $result = $hasCoordStops
        ? fleet_geo_route_stops($normalizedStops, $profile, $preference)
        : fleet_geo_route_vehicle($geoRefs, $profile, $preference);
    $distM = (int) round((float) ($result['distance_m'] ?? 0));
    $durS = (int) round((float) ($result['duration_s'] ?? 0));
    $result['distance_m'] = $distM;
    $result['distance_km'] = round($distM / 1000, 2);
    $result['duration_s'] = $durS;
    $result['duration_min'] = (int) round($durS / 60);
    $result['privacy_masked'] = false;

    if ($requestedHomeRefs !== []) {
        // Privacy protection: never expose exact residential polyline/turn-by-turn geometry
        // when calculating routes involving executive home_geo_ref points.
        $maskedLegs = [];
        foreach (($result['legs'] ?? []) as $leg) {
            if (!is_array($leg)) continue;
            $maskedLegs[] = [
                'distance_m' => (int) round((float) ($leg['distance_m'] ?? 0)),
                'duration_s' => (int) round((float) ($leg['duration_s'] ?? 0)),
            ];
        }
        $result['legs'] = $maskedLegs;
        $result['privacy_masked'] = true;
        try {
            fleet_audit(
                db(),
                (int) $user['id'],
                'executive_service',
                (int) ($serviceId ?? 0),
                'executive_home_route_calculated',
                [
                    'stop_count' => count($geoRefs),
                    'home_ref_count' => count($requestedHomeRefs),
                    'distance_m' => $distM,
                    'duration_s' => $durS,
                    'geometry_masked' => true,
                ],
                'محاسبه خلاصه مسافت/زمان سرویس مدیران با حذف هندسه منزل'
            );
        } catch (Throwable $auditErr) {
            error_log('[fleet-map] failed to audit executive home route: ' . $auditErr->getMessage());
        }
    }
    fleet_map_api_reply(200, ['ok' => true, 'result' => $result]);
} catch (RuntimeException $e) {
    $message = $e->getMessage();
    $status = str_contains($message, 'ساختار ماژول ناوگان کامل نیست') || str_contains($message, 'هنوز در تنظیمات') || str_contains($message, 'فعال نیست') || str_contains($message, 'cURL') ? 503 : ((str_contains($message, 'ارتباط با سرویس مکانی') || str_contains($message, 'پاسخ سرویس مکانی') || str_contains($message, 'سرویس مکانی درخواست را نپذیرفت')) ? 502 : 422);
    fleet_map_api_reply($status, ['ok' => false, 'error' => $message]);
} catch (Throwable $e) {
    try {
        system_log('error', 'خطای سرویس مکانی ناوگان', 'درخواست سرویس مکانی با خطای داخلی روبه‌رو شد.', [
            'cause' => get_class($e),
            'action' => (string) ($_GET['action'] ?? ''),
        ]);
    } catch (Throwable) {
    }
    fleet_map_api_reply(502, ['ok' => false, 'error' => 'سرویس مکانی موقتاً در دسترس نیست.']);
}
