<?php
declare(strict_types=1);

if (!defined('FLEET_GEO_ENTRY')) {
    define('FLEET_GEO_ENTRY', true);
}

/*
 * Private Fleet Geo API. Configure the web server document root to this
 * directory and expose it only on the organization's private network.
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

function reply(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function env_local_map(): array
{
    static $map = null;
    if (is_array($map)) return $map;
    $map = [];
    $localFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env.local.php';
    if (is_file($localFile) && is_readable($localFile)) {
        $loaded = @include $localFile;
        if (is_array($loaded)) {
            $map = $loaded;
        }
    }
    return $map;
}

function env_value(string $key, string $default = ''): string
{
    $value = getenv($key);
    if ($value !== false && trim((string) $value) !== '') {
        return trim((string) $value);
    }
    $local = env_local_map();
    if (array_key_exists($key, $local) && is_scalar($local[$key])) {
        $lv = trim((string) $local[$key]);
        if ($lv !== '') return $lv;
    }
    return $default;
}

function header_value(string $name): string
{
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    foreach ($headers as $key => $value) {
        if (strcasecmp((string) $key, $name) === 0) return trim((string) $value);
    }
    $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    return trim((string) ($_SERVER[$serverKey] ?? ''));
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $dsn = env_value('FLEET_GEO_PG_DSN');
    $user = env_value('FLEET_GEO_PG_USER');
    $password = env_value('FLEET_GEO_PG_PASSWORD');
    if ($dsn === '' || $user === '' || !extension_loaded('pdo_pgsql')) {
        throw new RuntimeException('Geo database is not configured.');
    }
    $pdo = new PDO($dsn, $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

function request_body(): string
{
    $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($length > 16384) reply(413, ['error' => 'request_too_large']);
    $body = file_get_contents('php://input', false, null, 0, 16385);
    if (!is_string($body) || strlen($body) > 16384) reply(413, ['error' => 'request_too_large']);
    return $body;
}

function authenticate(PDO $pdo, string $body, bool $isTileRequest = false): void
{
    $secret = env_value('FLEET_GEO_HMAC_SECRET');
    if (strlen($secret) < 32) throw new RuntimeException('Geo HMAC secret is not configured.');
    $timestamp = header_value('X-Fleet-Timestamp');
    $nonce = strtolower(header_value('X-Fleet-Nonce'));
    $signature = strtolower(header_value('X-Fleet-Signature'));
    if (!ctype_digit($timestamp) || preg_match('/^[a-f0-9]{32}$/', $nonce) !== 1
        || preg_match('/^[a-f0-9]{64}$/', $signature) !== 1) {
        reply(401, ['error' => 'invalid_authentication']);
    }
    $skew = max(15, min(300, (int) env_value('FLEET_GEO_MAX_CLOCK_SKEW', '60')));
    if (abs(time() - (int) $timestamp) > $skew) reply(401, ['error' => 'timestamp_out_of_window']);

    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $target = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    if ($target === '' || $target[0] !== '/' || str_contains($target, '#')) {
        reply(400, ['error' => 'invalid_request_target']);
    }
    $canonical = implode("\n", [$timestamp, $nonce, $method, $target, hash('sha256', $body)]);
    $expected = hash_hmac('sha256', $canonical, $secret);
    if (!hash_equals($expected, $signature)) reply(401, ['error' => 'invalid_signature']);

    try {
        $insert = $pdo->prepare('INSERT INTO fleet_geo_nonces (nonce) VALUES (?) ON CONFLICT (nonce) DO NOTHING');
        $insert->execute([$nonce]);
        if ($insert->rowCount() !== 1) reply(401, ['error' => 'replayed_request']);
    } catch (PDOException $e) {
        throw new RuntimeException('Geo replay protection storage failed.', 0, $e);
    }

    $clientHash = hash('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    $bucketKey = ($isTileRequest ? 'tile:' : 'api:') . $clientHash;
    $minute = (int) floor(time() / 60) * 60;
    $limit = $isTileRequest
        ? max(60, min(1800, (int) env_value('FLEET_GEO_TILE_RATE_LIMIT', '900')))
        : max(10, min(600, (int) env_value('FLEET_GEO_RATE_LIMIT', '120')));
    $rate = $pdo->prepare(
        'INSERT INTO fleet_geo_rate_limits (bucket_key, window_started_at, request_count)
         VALUES (?, to_timestamp(?), 1)
         ON CONFLICT (bucket_key, window_started_at)
         DO UPDATE SET request_count = fleet_geo_rate_limits.request_count + 1
         RETURNING request_count'
    );
    $rate->execute([$bucketKey, $minute]);
    if ((int) $rate->fetchColumn() > $limit) reply(429, ['error' => 'rate_limit_exceeded']);

    // Opportunistic bounded cleanup; old replay/rate records are not needed.
    if (((int) $timestamp % 97) === 0) {
        $pdo->exec("DELETE FROM fleet_geo_nonces WHERE received_at < now() - interval '10 minutes'");
        $pdo->exec("DELETE FROM fleet_geo_rate_limits WHERE window_started_at < now() - interval '2 hours'");
    }
}

function reply_mvt(string $tile): never
{
    if (strlen($tile) > 2000000) reply(413, ['error' => 'tile_too_large']);
    http_response_code(200);
    header('Content-Type: application/vnd.mapbox-vector-tile');
    header('Cache-Control: private, max-age=300');
    header('Content-Length: ' . strlen($tile));
    echo $tile;
    exit;
}

function decode_json_body(string $body): array
{
    try {
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        reply(400, ['error' => 'invalid_json']);
    }
    if (!is_array($data)) reply(400, ['error' => 'invalid_json_object']);
    return $data;
}

function validate_refs(mixed $value, int $max = 12): array
{
    if (!is_array($value) || count($value) < 1 || count($value) > $max) {
        reply(422, ['error' => 'invalid_geo_refs']);
    }
    $refs = [];
    foreach ($value as $ref) {
        if (!is_string($ref) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', trim($ref)) !== 1) {
            reply(422, ['error' => 'invalid_geo_ref']);
        }
        $refs[] = strtolower(trim($ref));
    }
    return $refs;
}

function resolve_places(PDO $pdo, array $refs): array
{
    $unique = array_values(array_unique($refs));
    $marks = implode(',', array_fill(0, count($unique), '?'));
    $q = $pdo->prepare("SELECT p.geo_ref::text AS geo_ref, ST_Y(p.geom) AS latitude, ST_X(p.geom) AS longitude, p.label
        FROM fleet_geo_places p
        WHERE p.is_active = TRUE AND p.geo_ref IN ($marks)
          AND EXISTS (
              SELECT 1 FROM fleet_geo_coverage c
              WHERE c.coverage_code = 'tehran-alborz-v1'
                AND c.is_active = TRUE
                AND ST_Covers(c.geom, p.geom)
          )");
    $q->execute($unique);
    $found = [];
    foreach ($q->fetchAll() as $row) $found[strtolower($row['geo_ref'])] = $row;
    if (count($found) !== count($unique)) reply(422, ['error' => 'unknown_or_inactive_geo_ref']);
    $ordered = [];
    foreach ($refs as $ref) $ordered[] = $found[$ref];
    return $ordered;
}

function valhalla_route(array $places, string $profile): array
{
    $base = rtrim(env_value('FLEET_GEO_VALHALLA_URL', 'http://127.0.0.1:8002'), '/');
    $parts = parse_url($base);
    if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
        || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
        throw new RuntimeException('Valhalla URL is invalid.');
    }
    $costing = ['auto' => 'auto', 'bus' => 'bus', 'truck' => 'truck'][$profile] ?? null;
    if ($costing === null) reply(422, ['error' => 'invalid_vehicle_profile']);
    $locations = [];
    foreach ($places as $place) {
        $locations[] = [
            'lat' => (float) $place['latitude'],
            'lon' => (float) $place['longitude'],
            'type' => 'break',
        ];
    }
    $payload = json_encode([
        'locations' => $locations,
        'costing' => $costing,
        'units' => 'kilometers',
        'directions_type' => 'maneuvers',
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

    $ch = curl_init($base . '/route');
    if ($ch === false) throw new RuntimeException('Unable to initialize Valhalla request.');
    $raw = '';
    $tooLarge = false;
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$raw, &$tooLarge): int {
            if (strlen($raw) + strlen($chunk) > 2000000) {
                $tooLarge = true;
                return 0;
            }
            $raw .= $chunk;
            return strlen($chunk);
        },
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    ]);
    $transferOk = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_errno($ch);
    curl_close($ch);
    if ($tooLarge || $transferOk === false || $err !== 0 || strlen($raw) > 2000000) {
        throw new RuntimeException('Valhalla is unavailable or returned an oversized response.');
    }
    if ($status < 200 || $status >= 300) reply(422, ['error' => 'route_not_found']);
    try {
        $data = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new RuntimeException('Valhalla returned invalid JSON.');
    }
    $trip = $data['trip'] ?? null;
    $summary = is_array($trip) ? ($trip['summary'] ?? null) : null;
    $legs = is_array($trip) ? ($trip['legs'] ?? null) : null;
    if (!is_array($summary) || !is_array($legs) || count($legs) !== count($places) - 1
        || !isset($summary['length'], $summary['time'])
        || !is_numeric($summary['length']) || !is_numeric($summary['time'])
        || (float) $summary['length'] <= 0 || (float) $summary['time'] <= 0) {
        reply(422, ['error' => 'route_not_found']);
    }
    $normalizedLegs = [];
    foreach ($legs as $leg) {
        $legSummary = $leg['summary'] ?? null;
        if (!is_array($legSummary) || !isset($legSummary['length'], $legSummary['time'], $leg['shape'])
            || !is_numeric($legSummary['length']) || !is_numeric($legSummary['time'])
            || (float) $legSummary['length'] < 0 || (float) $legSummary['time'] < 0
            || !is_string($leg['shape']) || $leg['shape'] === '') {
            reply(502, ['error' => 'invalid_route_response']);
        }
        $normalizedLegs[] = [
            'distance_m' => (int) round((float) $legSummary['length'] * 1000),
            'duration_s' => (int) round((float) $legSummary['time']),
            'shape' => $leg['shape'],
            'maneuvers' => is_array($leg['maneuvers'] ?? null) ? $leg['maneuvers'] : [],
        ];
    }
    $totalDistanceM = (int) round((float) $summary['length'] * 1000);
    $totalDurationS = (int) round((float) $summary['time']);
    return [
        'status' => 'ok',
        'distance_m' => $totalDistanceM,
        'distance_km' => round($totalDistanceM / 1000, 2),
        'duration_s' => $totalDurationS,
        'duration_min' => (int) round($totalDurationS / 60),
        'legs' => $normalizedLegs,
        'data_version' => env_value('FLEET_GEO_DATA_VERSION', 'unversioned'),
        'traffic_live' => false,
        'routing_engine' => 'valhalla',
        'estimated' => false,
    ];
}

/**
 * Encode [lat, lon] pairs as precision-6 Google Polyline (matches decodePolyline6 in assets/fleet-map.js).
 * @param array<int, array{0: float, 1: float}> $latLngs
 */
function encode_polyline6(array $latLngs): string
{
    $out = '';
    $prevLat = 0;
    $prevLng = 0;
    foreach ($latLngs as $pair) {
        $lat = (int) round(((float) $pair[0]) * 1e6);
        $lng = (int) round(((float) $pair[1]) * 1e6);
        foreach ([$lat - $prevLat, $lng - $prevLng] as $delta) {
            $v = $delta < 0 ? ~($delta << 1) : ($delta << 1);
            while ($v >= 0x20) {
                $out .= chr((0x20 | ($v & 0x1f)) + 63);
                $v >>= 5;
            }
            $out .= chr($v + 63);
        }
        $prevLat = $lat;
        $prevLng = $lng;
    }
    return $out;
}

function haversine_meters(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $r = 6371000.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * (sin($dLon / 2) ** 2);
    return 2.0 * $r * asin(min(1.0, sqrt($a)));
}

/**
 * Native PostgreSQL + pgRouting shortest/fastest road route (NO Docker, NO Valhalla).
 * Returns null if fleet_geo_road_edges is not built yet.
 */
function pgrouting_route(PDO $pdo, array $places, string $profile): ?array
{
    $hasGraph = (bool) $pdo->query(
        "SELECT to_regclass('public.fleet_geo_road_edges') IS NOT NULL
            AND to_regclass('public.fleet_geo_road_vertices') IS NOT NULL
            AND EXISTS (SELECT 1 FROM pg_extension WHERE extname = 'pgrouting')"
    )->fetchColumn();
    if (!$hasGraph) return null;

    $speedFactor = ['auto' => 1.0, 'bus' => 1.28, 'truck' => 1.38][$profile] ?? 1.0;
    $nearStmt = $pdo->prepare(
        "SELECT id,
                ST_Y(geom) AS lat,
                ST_X(geom) AS lon,
                ST_Distance(geom::geography, ST_SetSRID(ST_MakePoint(?::double precision, ?::double precision), 4326)::geography) AS dist_m
         FROM fleet_geo_road_vertices
         ORDER BY geom <-> ST_SetSRID(ST_MakePoint(?::double precision, ?::double precision), 4326)
         LIMIT 1"
    );

    $snapped = [];
    foreach ($places as $p) {
        $lon = (float) $p['longitude'];
        $lat = (float) $p['latitude'];
        $nearStmt->execute([$lon, $lat, $lon, $lat]);
        $row = $nearStmt->fetch();
        if (!$row || (float) $row['dist_m'] > 3500.0) {
            return null;
        }
        $snapped[] = [
            'vid' => (int) $row['id'],
            'lat' => (float) $row['lat'],
            'lon' => (float) $row['lon'],
            'orig_lat' => $lat,
            'orig_lon' => $lon,
            'snap_m' => (float) $row['dist_m'],
        ];
    }

    $legs = [];
    $totalM = 0;
    $totalS = 0;
    for ($i = 0, $n = count($snapped) - 1; $i < $n; $i++) {
        $a = $snapped[$i];
        $b = $snapped[$i + 1];
        if ($a['vid'] === $b['vid']) {
            $dM = (int) round(haversine_meters($a['orig_lat'], $a['orig_lon'], $b['orig_lat'], $b['orig_lon']));
            $dS = $dM > 0 ? max(1, (int) round($dM / (25.0 / 3.6))) : 0;
            $legs[] = [
                'distance_m' => $dM,
                'duration_s' => $dS,
                'shape' => encode_polyline6([[$a['orig_lat'], $a['orig_lon']], [$b['orig_lat'], $b['orig_lon']]]),
                'maneuvers' => [],
            ];
            $totalM += $dM;
            $totalS += $dS;
            continue;
        }
        $pad = max(0.06, min(0.65, max(abs($a['lon'] - $b['lon']), abs($a['lat'] - $b['lat'])) * 0.6));
        $minLon = sprintf('%.6F', min($a['lon'], $b['lon']) - $pad);
        $minLat = sprintf('%.6F', min($a['lat'], $b['lat']) - $pad);
        $maxLon = sprintf('%.6F', max($a['lon'], $b['lon']) + $pad);
        $maxLat = sprintf('%.6F', max($a['lat'], $b['lat']) + $pad);
        $edgeSql = "SELECT id, source, target, cost_s AS cost, reverse_cost_s AS reverse_cost "
            . "FROM fleet_geo_road_edges "
            . "WHERE geom && ST_MakeEnvelope({$minLon}, {$minLat}, {$maxLon}, {$maxLat}, 4326)";
        $q = $pdo->prepare(
            "SELECT d.seq, d.node, d.edge, e.source, e.length_m, e.cost_s, e.reverse_cost_s,
                    ST_Y(ST_StartPoint(e.geom)) AS sy, ST_X(ST_StartPoint(e.geom)) AS sx,
                    ST_Y(ST_EndPoint(e.geom)) AS ey, ST_X(ST_EndPoint(e.geom)) AS ex
             FROM pgr_dijkstra(?, ?::bigint, ?::bigint, TRUE) d
             JOIN fleet_geo_road_edges e ON e.id = d.edge
             WHERE d.edge > 0
             ORDER BY d.seq ASC"
        );
        $q->execute([$edgeSql, $a['vid'], $b['vid']]);
        $rows = $q->fetchAll();
        if (!$rows) {
            return null;
        }
        $pts = [[$a['orig_lat'], $a['orig_lon']]];
        $legM = $a['snap_m'] + $b['snap_m'];
        $legS = ($a['snap_m'] + $b['snap_m']) / (20.0 / 3.6);
        foreach ($rows as $r) {
            $forward = ((int) $r['node'] === (int) $r['source']);
            $p1 = $forward ? [(float) $r['sy'], (float) $r['sx']] : [(float) $r['ey'], (float) $r['ex']];
            $p2 = $forward ? [(float) $r['ey'], (float) $r['ex']] : [(float) $r['sy'], (float) $r['sx']];
            $last = $pts[count($pts) - 1];
            if (abs($last[0] - $p1[0]) > 1e-6 || abs($last[1] - $p1[1]) > 1e-6) {
                $pts[] = $p1;
            }
            $pts[] = $p2;
            $legM += (float) $r['length_m'];
            $edgeCost = $forward ? (float) $r['cost_s'] : (float) $r['reverse_cost_s'];
            $legS += max(0.05, $edgeCost) * $speedFactor;
        }
        $pts[] = [$b['orig_lat'], $b['orig_lon']];
        $legMInt = max(1, (int) round($legM));
        $legSInt = max(1, (int) round($legS));
        $legs[] = [
            'distance_m' => $legMInt,
            'duration_s' => $legSInt,
            'shape' => encode_polyline6($pts),
            'maneuvers' => [],
        ];
        $totalM += $legMInt;
        $totalS += $legSInt;
    }

    if ($totalM <= 0 || $totalS <= 0) {
        return null;
    }
    return [
        'status' => 'ok',
        'distance_m' => $totalM,
        'distance_km' => round($totalM / 1000, 2),
        'duration_s' => $totalS,
        'duration_min' => max(1, (int) round($totalS / 60)),
        'legs' => $legs,
        'data_version' => env_value('FLEET_GEO_DATA_VERSION', 'unversioned'),
        'traffic_live' => false,
        'routing_engine' => 'pgrouting',
        'estimated' => false,
    ];
}

/**
 * Pure urban-detour estimate fallback used in native non-Docker setups before pgRouting/Valhalla is built.
 */
function estimate_route(array $places, string $profile): array
{
    $speedKmh = ['auto' => 34.0, 'bus' => 26.0, 'truck' => 24.0][$profile] ?? 34.0;
    $detour = 1.32;
    $legs = [];
    $totalM = 0;
    $totalS = 0;
    for ($i = 0, $n = count($places) - 1; $i < $n; $i++) {
        $lat1 = (float) $places[$i]['latitude'];
        $lon1 = (float) $places[$i]['longitude'];
        $lat2 = (float) $places[$i + 1]['latitude'];
        $lon2 = (float) $places[$i + 1]['longitude'];
        $straight = haversine_meters($lat1, $lon1, $lat2, $lon2);
        $dM = $straight < 1.0 ? 0 : (int) round($straight * $detour);
        $dS = $dM === 0 ? 0 : max(60, (int) round($dM / ($speedKmh / 3.6)));
        $legs[] = [
            'distance_m' => $dM,
            'duration_s' => $dS,
            'shape' => encode_polyline6([[$lat1, $lon1], [$lat2, $lon2]]),
            'maneuvers' => [],
        ];
        $totalM += $dM;
        $totalS += $dS;
    }
    if ($totalM <= 0) {
        reply(422, ['error' => 'route_not_found']);
    }
    return [
        'status' => 'ok',
        'distance_m' => $totalM,
        'distance_km' => round($totalM / 1000, 2),
        'duration_s' => $totalS,
        'duration_min' => max(1, (int) round($totalS / 60)),
        'legs' => $legs,
        'data_version' => env_value('FLEET_GEO_DATA_VERSION', 'unversioned'),
        'traffic_live' => false,
        'routing_engine' => 'estimate',
        'estimated' => true,
    ];
}

try {
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $target = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    $path = (string) (parse_url($target, PHP_URL_PATH) ?? '');
    $body = request_body();
    $isTileRequest = preg_match('#^/internal/fleet/v1/tiles/[0-9]+/[0-9]+/[0-9]+\\.pbf$#', $path) === 1;
    $pdo = db();
    authenticate($pdo, $body, $isTileRequest);

    if ($method === 'GET' && preg_match('#^/internal/fleet/v1/tiles/([0-9]+)/([0-9]+)/([0-9]+)\\.pbf$#', $path, $tileMatch) === 1) {
        $z = (int) $tileMatch[1];
        $x = (int) $tileMatch[2];
        $y = (int) $tileMatch[3];
        if ($z < 0 || $z > 18 || $x < 0 || $y < 0 || $x >= (1 << $z) || $y >= (1 << $z)) {
            reply(404, ['error' => 'tile_out_of_range']);
        }
        $coverageReady = (bool) $pdo->query(
            "SELECT EXISTS (
                SELECT 1 FROM fleet_geo_coverage
                WHERE coverage_code = 'tehran-alborz-v1' AND is_active = TRUE
            )"
        )->fetchColumn();
        if (!$coverageReady) reply(503, ['error' => 'coverage_not_ready']);
        $simplifyTolerance = $z <= 8 ? 250.0 : ($z <= 10 ? 60.0 : ($z <= 12 ? 15.0 : 0.0));
        $roadFilter = $z <= 8
            ? "l.highway IN ('motorway','trunk','primary')"
            : ($z <= 11
                ? "l.highway IN ('motorway','trunk','primary','secondary','tertiary','motorway_link','trunk_link','primary_link') OR l.railway IN ('subway','rail')"
                : "(l.highway IS NOT NULL OR l.waterway IS NOT NULL OR l.railway IS NOT NULL)");
        $areaFilter = $z <= 10
            ? "(a.landuse IN ('forest','park','industrial','commercial','residential') OR a.leisure = 'park' OR a.\"natural\" IN ('water','wood'))"
            : ($z <= 12
                ? "(a.landuse IS NOT NULL OR a.leisure IS NOT NULL OR a.\"natural\" IS NOT NULL OR a.amenity IS NOT NULL OR a.office IS NOT NULL OR a.railway IS NOT NULL OR a.public_transport IS NOT NULL)"
                : "(a.landuse IS NOT NULL OR a.leisure IS NOT NULL OR a.amenity IS NOT NULL OR a.building IS NOT NULL OR a.\"natural\" IS NOT NULL OR a.office IS NOT NULL OR a.railway IS NOT NULL OR a.public_transport IS NOT NULL)");
        $pointFilter = $z <= 10
            ? "p.place IN ('city','town','province')"
            : ($z <= 12
                ? "(p.place IN ('city','town','suburb','neighbourhood') OR p.railway IN ('station','subway_entrance') OR p.amenity IN ('bus_station','hospital','university','townhall'))"
                : "(p.amenity IS NOT NULL OR p.shop IS NOT NULL OR p.office IS NOT NULL OR p.railway IS NOT NULL OR p.public_transport IS NOT NULL OR p.tourism IS NOT NULL OR p.leisure IS NOT NULL OR p.place IS NOT NULL OR p.highway = 'bus_stop')");
        $roadGeomExpr = $simplifyTolerance > 0
            ? "ST_SimplifyPreserveTopology(ST_CollectionExtract(ST_Intersection(l.way, c.geom), 2), CAST(:tol_road AS double precision))"
            : "ST_CollectionExtract(ST_Intersection(l.way, c.geom), 2)";
        $areaGeomExpr = $simplifyTolerance > 0
            ? "ST_SimplifyPreserveTopology(ST_CollectionExtract(ST_Intersection(a.way, c.geom), 3), CAST(:tol_area AS double precision))"
            : "ST_CollectionExtract(ST_Intersection(a.way, c.geom), 3)";
        $tileQuery = $pdo->prepare(
            "WITH bounds AS (SELECT ST_TileEnvelope(CAST(:z AS integer), CAST(:x AS integer), CAST(:y AS integer)) AS geom),
             coverage AS (
                SELECT ST_Transform(geom, 3857) AS geom
                FROM fleet_geo_coverage
                WHERE coverage_code = 'tehran-alborz-v1' AND is_active = TRUE
             ),
             roads AS (
                SELECT l.osm_id, l.highway, l.waterway, l.railway, l.name,
                       l.tags->'name:fa' AS name_fa,
                       ST_AsMVTGeom(
                           $roadGeomExpr,
                           b.geom, 4096, 64, TRUE
                       ) AS geom
                FROM fleet_osm_line l CROSS JOIN bounds b CROSS JOIN coverage c
                WHERE l.way && b.geom AND l.way && c.geom
                  AND ST_Intersects(l.way, c.geom)
                  AND ($roadFilter)
             ),
             areas AS (
                SELECT a.osm_id, a.landuse, a.leisure, a.amenity, a.building, a.\"natural\",
                       a.office, a.railway, a.public_transport, a.name,
                       a.tags->'name:fa' AS name_fa,
                       ST_AsMVTGeom(
                           $areaGeomExpr,
                           b.geom, 4096, 64, TRUE
                       ) AS geom
                FROM fleet_osm_polygon a CROSS JOIN bounds b CROSS JOIN coverage c
                WHERE a.way && b.geom AND a.way && c.geom
                  AND ST_Intersects(a.way, c.geom)
                  AND ($areaFilter)
             ),
             boundaries AS (
                SELECT a.osm_id,
                       a.tags->'boundary' AS boundary,
                       a.tags->'admin_level' AS admin_level,
                       a.name,
                       a.tags->'name:fa' AS name_fa,
                       ST_AsMVTGeom(
                           ST_CollectionExtract(ST_Intersection(a.way, c.geom), 3),
                           b.geom, 4096, 64, TRUE
                       ) AS geom
                FROM fleet_osm_polygon a CROSS JOIN bounds b CROSS JOIN coverage c
                WHERE a.way && b.geom AND a.way && c.geom
                  AND ST_Intersects(a.way, c.geom)
                  AND a.tags->'boundary' = 'administrative'
                  AND a.tags->'admin_level' IN ('4', '6', '8')
             ),
             points AS (
                SELECT p.osm_id, p.amenity, p.shop, p.office, p.railway, p.public_transport,
                       p.tourism, p.leisure, p.place, p.highway, p.name,
                       p.tags->'name:fa' AS name_fa,
                       ST_AsMVTGeom(p.way, b.geom, 4096, 64, TRUE) AS geom
                FROM fleet_osm_point p CROSS JOIN bounds b CROSS JOIN coverage c
                WHERE p.way && b.geom AND ST_Covers(c.geom, p.way)
                  AND ($pointFilter)
             )
             SELECT
                COALESCE((SELECT ST_AsMVT(boundaries, 'boundaries', 4096, 'geom') FROM boundaries), ''::bytea) ||
                COALESCE((SELECT ST_AsMVT(areas, 'areas', 4096, 'geom') FROM areas), ''::bytea) ||
                COALESCE((SELECT ST_AsMVT(roads, 'roads', 4096, 'geom') FROM roads), ''::bytea) ||
                COALESCE((SELECT ST_AsMVT(points, 'points', 4096, 'geom') FROM points), ''::bytea)"
        );
        $tileParams = ['z' => $z, 'x' => $x, 'y' => $y];
        if ($simplifyTolerance > 0) {
            $tileParams['tol_road'] = $simplifyTolerance;
            $tileParams['tol_area'] = $simplifyTolerance;
        }
        $tileQuery->execute($tileParams);
        $tile = $tileQuery->fetchColumn();
        if (is_resource($tile)) {
            $tile = stream_get_contents($tile);
        }
        if (!is_string($tile)) throw new RuntimeException('Vector tile query failed.');
        reply_mvt($tile);
    }

    if ($method === 'GET' && $path === '/internal/fleet/v1/places/search') {
        $query = trim((string) ($_GET['q'] ?? ''));
        $limit = max(1, min(25, (int) ($_GET['limit'] ?? 20)));
        if ($query === '' || mb_strlen($query, 'UTF-8') > 160) reply(422, ['error' => 'invalid_search_query']);
        $stmt = $pdo->prepare(
            "SELECT p.geo_ref::text AS geo_ref, p.label, p.kind, p.display_address,
                    CASE WHEN p.source_id LIKE 'osm:%' THEN 1 ELSE 0 END AS is_public_osm
             FROM fleet_geo_places p
             WHERE p.is_active = TRUE AND p.visibility = 'public'
               AND (p.source_id LIKE 'osm:%' OR p.source_id LIKE 'org:destination:%')
               AND EXISTS (
                   SELECT 1 FROM fleet_geo_coverage c
                   WHERE c.coverage_code = 'tehran-alborz-v1'
                     AND c.is_active = TRUE
                     AND ST_Covers(c.geom, p.geom)
               )
               AND fleet_geo_normalize_fa(p.label || ' ' || p.display_address || ' ' || p.search_text) ILIKE :pattern
             ORDER BY similarity(
                 fleet_geo_normalize_fa(label || ' ' || display_address || ' ' || search_text),
                 fleet_geo_normalize_fa(:query)
             ) DESC, label
             LIMIT :limit"
        );
        $normalizedQuery = strtr($query, ['ك' => 'ک', 'ي' => 'ی', 'ى' => 'ی', 'ة' => 'ه', 'ۀ' => 'ه', 'ؤ' => 'و', 'إ' => 'ا', 'أ' => 'ا', 'آ' => 'ا']);
        $pattern = '%' . addcslashes($normalizedQuery, '%_\\\\') . '%';
        $stmt->bindValue(':pattern', $pattern, PDO::PARAM_STR);
        $stmt->bindValue(':query', $normalizedQuery, PDO::PARAM_STR);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        reply(200, ['items' => $stmt->fetchAll(), 'data_version' => env_value('FLEET_GEO_DATA_VERSION', 'unversioned')]);
    }

    if ($method === 'GET' && $path === '/internal/fleet/v1/health') {
        $coverageReady = (bool) $pdo->query(
            "SELECT EXISTS(
                SELECT 1 FROM fleet_geo_coverage
                WHERE coverage_code = 'tehran-alborz-v1' AND is_active = TRUE AND ST_IsValid(geom)
            )"
        )->fetchColumn();
        reply(200, [
            'status' => 'ok',
            'coverage_ready' => $coverageReady,
            'data_version' => env_value('FLEET_GEO_DATA_VERSION', 'unversioned'),
        ]);
    }

    if ($method === 'POST' && $path === '/internal/fleet/v1/places/resolve') {
        $input = decode_json_body($body);
        $refs = validate_refs($input['geo_refs'] ?? null, 25);
        $places = resolve_places($pdo, $refs);
        $uniqueItems = [];
        foreach ($places as $place) {
            $ref = strtolower((string) $place['geo_ref']);
            if (!isset($uniqueItems[$ref])) {
                $uniqueItems[$ref] = [
                    'geo_ref' => $ref,
                    'latitude' => (float) $place['latitude'],
                    'longitude' => (float) $place['longitude'],
                    'label' => (string) $place['label'],
                ];
            }
        }
        reply(200, ['items' => array_values($uniqueItems), 'data_version' => env_value('FLEET_GEO_DATA_VERSION', 'unversioned')]);
    }

    if ($method === 'POST' && $path === '/internal/fleet/v1/places/resolve-public') {
        $input = decode_json_body($body);
        $refs = validate_refs($input['geo_refs'] ?? null, 25);
        $unique = array_values(array_unique($refs));
        $marks = implode(',', array_fill(0, count($unique), '?'));
        $query = $pdo->prepare(
            "SELECT geo_ref::text AS geo_ref, ST_Y(geom) AS latitude, ST_X(geom) AS longitude, label
             FROM fleet_geo_places p
             WHERE p.is_active = TRUE AND p.visibility = 'public'
               AND (p.source_id LIKE 'osm:%' OR p.source_id LIKE 'org:destination:%')
               AND geo_ref IN ($marks)
               AND EXISTS (
                   SELECT 1 FROM fleet_geo_coverage c
                   WHERE c.coverage_code = 'tehran-alborz-v1'
                     AND c.is_active = TRUE
                     AND ST_Covers(c.geom, p.geom)
               )"
        );
        $query->execute($unique);
        reply(200, ['items' => $query->fetchAll(), 'data_version' => env_value('FLEET_GEO_DATA_VERSION', 'unversioned')]);
    }

    if ($method === 'POST' && $path === '/internal/fleet/v1/places/pin') {
        $input = decode_json_body($body);
        $latitude = filter_var($input['latitude'] ?? null, FILTER_VALIDATE_FLOAT);
        $longitude = filter_var($input['longitude'] ?? null, FILTER_VALIDATE_FLOAT);
        $label = trim((string) ($input['label'] ?? ''));
        $address = trim((string) ($input['display_address'] ?? ''));
        if ($latitude === false || $longitude === false
            || !is_finite((float) $latitude) || !is_finite((float) $longitude)
            || $latitude < 24 || $latitude > 41 || $longitude < 44 || $longitude > 64
            || $label === '' || mb_strlen($label, 'UTF-8') > 190
            || mb_strlen($address, 'UTF-8') > 500) {
            reply(422, ['error' => 'invalid_pin']);
        }
        $coverageReady = (bool) $pdo->query("SELECT EXISTS(
            SELECT 1 FROM fleet_geo_coverage
            WHERE coverage_code = 'tehran-alborz-v1' AND is_active = TRUE
        )")->fetchColumn();
        if (!$coverageReady) reply(503, ['error' => 'coverage_not_ready']);
        $coverage = $pdo->prepare(
            "SELECT coverage_code FROM fleet_geo_coverage
             WHERE coverage_code = 'tehran-alborz-v1'
               AND is_active = TRUE
               AND ST_Covers(geom, ST_SetSRID(ST_MakePoint(?::double precision, ?::double precision), 4326))
             LIMIT 1"
        );
        $coverage->execute([(float) $longitude, (float) $latitude]);
        $coverageCode = $coverage->fetchColumn();
        if (!$coverageCode) reply(422, ['error' => 'pin_outside_coverage']);
        $geoRef = strtolower((string) $pdo->query('SELECT gen_random_uuid()::text')->fetchColumn());
        $insert = $pdo->prepare(
            "INSERT INTO fleet_geo_places
                (geo_ref, source_id, kind, label, display_address, search_text, geom, is_active, visibility, source_tags)
             VALUES (?::uuid, ?::text, 'destination', ?::text, ?::text, ?::text,
                     ST_SetSRID(ST_MakePoint(?::double precision, ?::double precision), 4326), TRUE, 'private',
                     jsonb_build_object('coverage_code', ?::text, 'created_by', 'fleet-map'))"
        );
        $insert->execute([
            $geoRef, 'pin:pending:' . $geoRef, $label, $address,
            trim($label . ' ' . $address), (float) $longitude, (float) $latitude, (string) $coverageCode,
        ]);
        reply(201, [
            'geo_ref' => $geoRef,
            'label' => $label,
            'latitude' => (float) $latitude,
            'longitude' => (float) $longitude,
            'coverage_code' => (string) $coverageCode,
            'visibility' => 'private_pending',
        ]);
    }

    if ($method === 'POST' && $path === '/internal/fleet/v1/places/pin-home') {
        $input = decode_json_body($body);
        $latitude = filter_var($input['latitude'] ?? null, FILTER_VALIDATE_FLOAT);
        $longitude = filter_var($input['longitude'] ?? null, FILTER_VALIDATE_FLOAT);
        $label = trim((string) ($input['label'] ?? ''));
        $address = trim((string) ($input['display_address'] ?? ''));
        if ($latitude === false || $longitude === false
            || !is_finite((float) $latitude) || !is_finite((float) $longitude)
            || $latitude < 24 || $latitude > 41 || $longitude < 44 || $longitude > 64
            || $label === '' || mb_strlen($label, 'UTF-8') > 190
            || mb_strlen($address, 'UTF-8') > 500) {
            reply(422, ['error' => 'invalid_pin']);
        }
        $coverageReady = (bool) $pdo->query("SELECT EXISTS(
            SELECT 1 FROM fleet_geo_coverage
            WHERE coverage_code = 'tehran-alborz-v1' AND is_active = TRUE
        )")->fetchColumn();
        if (!$coverageReady) reply(503, ['error' => 'coverage_not_ready']);
        $coverage = $pdo->prepare(
            "SELECT coverage_code FROM fleet_geo_coverage
             WHERE coverage_code = 'tehran-alborz-v1'
               AND is_active = TRUE
               AND ST_Covers(geom, ST_SetSRID(ST_MakePoint(?::double precision, ?::double precision), 4326))
             LIMIT 1"
        );
        $coverage->execute([(float) $longitude, (float) $latitude]);
        $coverageCode = $coverage->fetchColumn();
        if (!$coverageCode) reply(422, ['error' => 'pin_outside_coverage']);
        $geoRef = strtolower((string) $pdo->query('SELECT gen_random_uuid()::text')->fetchColumn());
        $insert = $pdo->prepare(
            "INSERT INTO fleet_geo_places
                (geo_ref, source_id, kind, label, display_address, search_text, geom, is_active, visibility, source_tags)
             VALUES (?::uuid, ?::text, 'home', ?::text, ?::text, '',
                     ST_SetSRID(ST_MakePoint(?::double precision, ?::double precision), 4326), TRUE, 'private',
                     jsonb_build_object('coverage_code', ?::text, 'created_by', 'fleet-map-home', 'confidential', true))"
        );
        $insert->execute([
            $geoRef, 'org:home:' . $geoRef, $label, $address,
            (float) $longitude, (float) $latitude, (string) $coverageCode,
        ]);
        reply(201, [
            'geo_ref' => $geoRef,
            'kind' => 'home',
            'visibility' => 'private',
            'coverage_code' => (string) $coverageCode,
        ]);
    }

    if ($method === 'POST' && $path === '/internal/fleet/v1/places/publish-pin') {
        $input = decode_json_body($body);
        $refs = validate_refs([$input['geo_ref'] ?? null], 1);
        $publish = $pdo->prepare(
            "UPDATE fleet_geo_places
             SET source_id = 'org:destination:' || geo_ref::text,
                 visibility = 'public',
                 updated_at = now()
             WHERE geo_ref = ?::uuid AND source_id = ?
               AND kind = 'destination' AND is_active = TRUE"
        );
        $publish->execute([$refs[0], 'pin:pending:' . $refs[0]]);
        if ($publish->rowCount() !== 1) {
            $check = $pdo->prepare("SELECT 1 FROM fleet_geo_places WHERE geo_ref=?::uuid AND source_id=('org:destination:' || ?::text) AND visibility='public' AND is_active=TRUE");
            $check->execute([$refs[0], $refs[0]]);
            if (!$check->fetchColumn()) reply(404, ['error' => 'pending_pin_not_found']);
        }
        reply(200, ['published' => TRUE, 'geo_ref' => $refs[0]]);
    }

    if ($method === 'POST' && $path === '/internal/fleet/v1/places/discard-pin') {
        $input = decode_json_body($body);
        $refs = validate_refs([$input['geo_ref'] ?? null], 1);
        $discard = $pdo->prepare(
            "UPDATE fleet_geo_places SET is_active=FALSE, visibility='private', updated_at=now()
             WHERE geo_ref=?::uuid AND source_id=? AND visibility='private'"
        );
        $discard->execute([$refs[0], 'pin:pending:' . $refs[0]]);
        reply(200, ['discarded' => $discard->rowCount() === 1]);
    }

    if ($method === 'POST' && $path === '/internal/fleet/v1/route/vehicle') {
        $input = decode_json_body($body);
        $refs = validate_refs($input['geo_refs'] ?? null, 12);
        if (count($refs) < 2) reply(422, ['error' => 'at_least_two_stops_required']);
        $profile = (string) ($input['profile'] ?? 'auto');
        if (!in_array($profile, ['auto', 'bus', 'truck'], true)) reply(422, ['error' => 'invalid_vehicle_profile']);
        $places = resolve_places($pdo, $refs);
        $routeMode = strtolower(env_value('FLEET_GEO_ROUTE_MODE', 'valhalla'));
        if ($routeMode === 'estimate') {
            reply(200, estimate_route($places, $profile));
        }
        if ($routeMode === 'pgrouting') {
            $pgr = pgrouting_route($pdo, $places, $profile);
            if ($pgr === null) reply(422, ['error' => 'route_not_found']);
            reply(200, $pgr);
        }
        if ($routeMode === 'auto') {
            $valUrl = env_value('FLEET_GEO_VALHALLA_URL', '');
            if ($valUrl !== '') {
                try {
                    reply(200, valhalla_route($places, $profile));
                } catch (Throwable) {
                    // Valhalla not running locally; fall through to native pgRouting / estimate
                }
            }
            try {
                $pgr = pgrouting_route($pdo, $places, $profile);
                if ($pgr !== null) reply(200, $pgr);
            } catch (Throwable) {
                // pgRouting extension or road graph not installed yet
            }
            reply(200, estimate_route($places, $profile));
        }
        reply(200, valhalla_route($places, $profile));
    }

    reply(404, ['error' => 'not_found']);
} catch (Throwable $e) {
    error_log('Fleet Geo API failure: ' . get_class($e));
    reply(503, ['error' => 'geo_service_unavailable']);
}
