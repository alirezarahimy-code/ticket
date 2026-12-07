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
    if (strlen($tile) > 4000000) reply(413, ['error' => 'tile_too_large']);
    http_response_code(200);
    header('Content-Type: application/vnd.mapbox-vector-tile');
    header('Cache-Control: private, max-age=86400');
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

function normalize_fa_text(string $text): string
{
    $mapped = strtr($text, [
        'ك' => 'ک', 'ي' => 'ی', 'ى' => 'ی', 'ة' => 'ه', 'ۀ' => 'ه',
        'ؤ' => 'و', 'إ' => 'ا', 'أ' => 'ا', 'آ' => 'ا',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
    ]);
    $stripped = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]+/u', '', $mapped);
    if (is_string($stripped)) $mapped = $stripped;
    $spaced = preg_replace('/[\x{200C}\x{200D}\x{00A0}\s]+/u', ' ', $mapped);
    if (is_string($spaced)) $mapped = $spaced;
    return mb_strtolower(trim($mapped), 'UTF-8');
}

function normalize_fa_compact(string $text): string
{
    return str_replace(' ', '', normalize_fa_text($text));
}

function point_in_coverage(PDO $pdo, float $lat, float $lng): bool
{
    if (!is_finite($lat) || !is_finite($lng) || $lat < 24.0 || $lat > 41.0 || $lng < 44.0 || $lng > 64.0) {
        return false;
    }
    $stmt = $pdo->prepare(
        "SELECT 1 FROM fleet_geo_coverage
         WHERE coverage_code = 'tehran-alborz-v1'
           AND is_active = TRUE
           AND ST_Covers(geom, ST_SetSRID(ST_MakePoint(?::double precision, ?::double precision), 4326))
         LIMIT 1"
    );
    $stmt->execute([$lng, $lat]);
    return (bool) $stmt->fetchColumn();
}

function build_region_label(?string $city, ?string $district, ?string $neighbourhood): string
{
    $parts = [];
    $seen = [];
    foreach ([$city, $district, $neighbourhood] as $raw) {
        $val = trim((string) $raw);
        if ($val === '') continue;
        $key = normalize_fa_compact($val);
        if ($key === '' || isset($seen[$key])) continue;
        $seen[$key] = true;
        $parts[] = $val;
    }
    return implode('، ', $parts);
}

function enrich_search_regions(PDO $pdo, array $items): array
{
    if ($items === []) return $items;
    try {
        $hasPoly = (bool) $pdo->query("SELECT to_regclass('public.fleet_osm_polygon') IS NOT NULL")->fetchColumn();
        if (!$hasPoly) return $items;
        $pts = [];
        foreach ($items as $idx => $it) {
            if (!isset($it['latitude'], $it['longitude'])) continue;
            $pts[] = [
                'idx' => (int) $idx,
                'lng' => (float) $it['longitude'],
                'lat' => (float) $it['latitude'],
            ];
        }
        if ($pts === []) return $items;
        $json = json_encode($pts, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $stmt = $pdo->prepare(
            "WITH pts AS (
                SELECT idx, ST_Transform(ST_SetSRID(ST_MakePoint(lng, lat), 4326), 3857) AS g
                FROM jsonb_to_recordset(CAST(:points_json AS jsonb)) AS r(idx integer, lng double precision, lat double precision)
            )
            SELECT
                pts.idx,
                (
                    SELECT btrim(COALESCE(NULLIF(a.tags->'name:fa',''), a.name))
                    FROM fleet_osm_polygon a
                    WHERE a.way && pts.g AND ST_Covers(a.way, pts.g)
                      AND NULLIF(btrim(COALESCE(NULLIF(a.tags->'name:fa',''), a.name)), '') IS NOT NULL
                      AND (a.tags->'admin_level' = '8' OR a.place IN ('city','town'))
                    ORDER BY CASE WHEN a.place = 'city' THEN 0 WHEN a.tags->'admin_level' = '8' THEN 1 ELSE 2 END,
                             ST_Area(a.way) ASC
                    LIMIT 1
                ) AS city_name,
                (
                    SELECT btrim(COALESCE(NULLIF(a.tags->'name:fa',''), a.name))
                    FROM fleet_osm_polygon a
                    WHERE a.way && pts.g AND ST_Covers(a.way, pts.g)
                      AND NULLIF(btrim(COALESCE(NULLIF(a.tags->'name:fa',''), a.name)), '') IS NOT NULL
                      AND (a.tags->'admin_level' = '9' OR a.place = 'district')
                    ORDER BY ST_Area(a.way) ASC
                    LIMIT 1
                ) AS district_name,
                (
                    SELECT btrim(COALESCE(NULLIF(a.tags->'name:fa',''), a.name))
                    FROM fleet_osm_polygon a
                    WHERE a.way && pts.g AND ST_Covers(a.way, pts.g)
                      AND NULLIF(btrim(COALESCE(NULLIF(a.tags->'name:fa',''), a.name)), '') IS NOT NULL
                      AND (a.tags->'admin_level' IN ('10','11') OR a.place IN ('neighbourhood','suburb','quarter'))
                    ORDER BY CASE WHEN a.tags->'admin_level' = '11' OR a.place = 'neighbourhood' THEN 0 ELSE 1 END,
                             ST_Area(a.way) ASC
                    LIMIT 1
                ) AS neigh_name
            FROM pts"
        );
        $stmt->bindValue(':points_json', $json, PDO::PARAM_STR);
        $stmt->execute();
        $map = [];
        foreach ($stmt->fetchAll() as $row) {
            $map[(int) $row['idx']] = build_region_label(
                $row['city_name'] ?? null,
                $row['district_name'] ?? null,
                $row['neigh_name'] ?? null
            );
        }
        foreach ($items as $idx => &$it) {
            $it['region_label'] = $map[(int) $idx] ?? '';
        }
        unset($it);
    } catch (Throwable) {
        // Keep search resilient even if polygon table or optional admin columns differ.
    }
    return $items;
}

function search_kind_bonus(string $kind, bool $isOrg, string $normLabel): float
{
    if ($isOrg) return 55.0;
    $bonus = match ($kind) {
        'city', 'town', 'suburb', 'quarter', 'neighbourhood', 'district', 'square' => 34.0,
        'station', 'subway_entrance', 'halt', 'tram_stop', 'bus_station', 'terminal', 'aerodrome' => 30.0,
        'hospital', 'clinic', 'university', 'college', 'townhall', 'courthouse', 'embassy',
        'government', 'ministry', 'police', 'fire_station', 'military' => 26.0,
        'park', 'garden', 'stadium', 'marketplace', 'bank', 'pharmacy', 'hotel', 'museum', 'library' => 18.0,
        'street' => 12.0,
        'bus_stop' => 6.0,
        default => 14.0,
    };
    if (str_starts_with($normLabel, 'میدان ') || str_starts_with($normLabel, 'فلکه ')) {
        $bonus += 16.0;
    } elseif (str_starts_with($normLabel, 'ایستگاه مترو') || str_starts_with($normLabel, 'مترو ')) {
        $bonus += 14.0;
    } elseif (str_starts_with($normLabel, 'بزرگراه ') || str_starts_with($normLabel, 'آزادراه ') || str_starts_with($normLabel, 'ازادراه ')) {
        $bonus += 8.0;
    }
    return $bonus;
}

function resolve_route_stops(PDO $pdo, array $input): array
{
    if (isset($input['stops']) && is_array($input['stops'])) {
        $rawStops = $input['stops'];
        if (count($rawStops) < 2 || count($rawStops) > 12) {
            reply(422, ['error' => 'at_least_two_stops_required']);
        }
        $uuidPattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';
        $refsToResolve = [];
        $parsed = [];
        foreach ($rawStops as $entry) {
            if (!is_array($entry)) {
                reply(422, ['error' => 'invalid_route_stop']);
            }
            if (isset($entry['geo_ref']) && is_string($entry['geo_ref']) && trim($entry['geo_ref']) !== '') {
                $ref = strtolower(trim($entry['geo_ref']));
                if (preg_match($uuidPattern, $ref) !== 1) {
                    reply(422, ['error' => 'invalid_geo_ref']);
                }
                $refsToResolve[] = $ref;
                $parsed[] = ['type' => 'ref', 'geo_ref' => $ref];
                continue;
            }
            $lat = filter_var($entry['latitude'] ?? null, FILTER_VALIDATE_FLOAT);
            $lng = filter_var($entry['longitude'] ?? null, FILTER_VALIDATE_FLOAT);
            if ($lat === false || $lng === false
                || !is_finite((float) $lat) || !is_finite((float) $lng)
                || (float) $lat < -90.0 || (float) $lat > 90.0
                || (float) $lng < -180.0 || (float) $lng > 180.0) {
                reply(422, ['error' => 'invalid_stop_coordinates']);
            }
            $label = isset($entry['label']) && is_string($entry['label'])
                ? mb_substr(trim($entry['label']), 0, 190, 'UTF-8')
                : sprintf('%.5f, %.5f', (float) $lat, (float) $lng);
            $parsed[] = [
                'type' => 'coord',
                'latitude' => (float) $lat,
                'longitude' => (float) $lng,
                'label' => $label !== '' ? $label : sprintf('%.5f, %.5f', (float) $lat, (float) $lng),
            ];
        }
        $resolvedMap = [];
        if ($refsToResolve !== []) {
            foreach (resolve_places($pdo, $refsToResolve) as $row) {
                $resolvedMap[strtolower((string) $row['geo_ref'])] = $row;
            }
        }
        $places = [];
        foreach ($parsed as $st) {
            if ($st['type'] === 'ref') {
                $places[] = $resolvedMap[$st['geo_ref']];
            } else {
                if (!point_in_coverage($pdo, $st['latitude'], $st['longitude'])) {
                    reply(422, ['error' => 'stop_outside_coverage']);
                }
                $places[] = [
                    'geo_ref' => null,
                    'latitude' => $st['latitude'],
                    'longitude' => $st['longitude'],
                    'label' => $st['label'],
                ];
            }
        }
        return $places;
    }

    $refs = validate_refs($input['geo_refs'] ?? null, 12);
    if (count($refs) < 2) reply(422, ['error' => 'at_least_two_stops_required']);
    return resolve_places($pdo, $refs);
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
            // Retry snapping endpoints to the nearest main/non-service road vertex (avoids isolated parking/courtyard ways)
            $mainStmt = $pdo->prepare(
                "SELECT v.id,
                        ST_Y(v.geom) AS lat,
                        ST_X(v.geom) AS lon,
                        ST_Distance(v.geom::geography, ST_SetSRID(ST_MakePoint(?::double precision, ?::double precision), 4326)::geography) AS dist_m
                 FROM fleet_geo_road_vertices v
                 WHERE EXISTS (
                     SELECT 1 FROM fleet_geo_road_edges e
                     WHERE (e.source = v.id OR e.target = v.id)
                       AND e.highway NOT IN ('service', 'living_street')
                 )
                 ORDER BY v.geom <-> ST_SetSRID(ST_MakePoint(?::double precision, ?::double precision), 4326)
                 LIMIT 1"
            );
            $mainStmt->execute([$a['orig_lon'], $a['orig_lat'], $a['orig_lon'], $a['orig_lat']]);
            $ma = $mainStmt->fetch();
            $mainStmt->execute([$b['orig_lon'], $b['orig_lat'], $b['orig_lon'], $b['orig_lat']]);
            $mb = $mainStmt->fetch();
            if ($ma && $mb && (float) $ma['dist_m'] <= 3500.0 && (float) $mb['dist_m'] <= 3500.0) {
                $aVid = (int) $ma['id'];
                $bVid = (int) $mb['id'];
                $a['snap_m'] = (float) $ma['dist_m'];
                $b['snap_m'] = (float) $mb['dist_m'];
                if ($aVid === $bVid) {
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
                $widePad = max($pad, 0.28);
                $wMinLon = sprintf('%.6F', min((float) $ma['lon'], (float) $mb['lon']) - $widePad);
                $wMinLat = sprintf('%.6F', min((float) $ma['lat'], (float) $mb['lat']) - $widePad);
                $wMaxLon = sprintf('%.6F', max((float) $ma['lon'], (float) $mb['lon']) + $widePad);
                $wMaxLat = sprintf('%.6F', max((float) $ma['lat'], (float) $mb['lat']) + $widePad);
                $wideEdgeSql = "SELECT id, source, target, cost_s AS cost, reverse_cost_s AS reverse_cost "
                    . "FROM fleet_geo_road_edges "
                    . "WHERE geom && ST_MakeEnvelope({$wMinLon}, {$wMinLat}, {$wMaxLon}, {$wMaxLat}, 4326)";
                $q->execute([$wideEdgeSql, $aVid, $bVid]);
                $rows = $q->fetchAll();
            }
        }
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

    if ($method === 'GET' && $path === '/internal/fleet/v1/zones') {
        $coverageReady = (bool) $pdo->query(
            "SELECT EXISTS (
                SELECT 1 FROM fleet_geo_coverage
                WHERE coverage_code = 'tehran-alborz-v1' AND is_active = TRUE
            )"
        )->fetchColumn();
        if (!$coverageReady) reply(503, ['error' => 'coverage_not_ready']);

        $zonesSql = "
            WITH cov AS (
                SELECT ST_Transform(geom, 3857) AS geom
                FROM fleet_geo_coverage
                WHERE coverage_code = 'tehran-alborz-v1' AND is_active = TRUE
            ),
            raw_zones AS (
                SELECT
                    CASE (a.tags->'boundary')
                        WHEN 'limited_traffic_zone' THEN 'traffic'
                        ELSE 'pollution'
                    END AS zone_type,
                    btrim(COALESCE(NULLIF(a.tags->'name:fa', ''), NULLIF(a.name, ''))) AS raw_name,
                    ST_CollectionExtract(ST_MakeValid(a.way), 3) AS g
                FROM fleet_osm_polygon a CROSS JOIN cov c
                WHERE a.way && c.geom
                  AND (a.tags->'boundary') IN ('limited_traffic_zone', 'low_emission_zone')
                UNION ALL
                SELECT
                    CASE (l.tags->'boundary')
                        WHEN 'limited_traffic_zone' THEN 'traffic'
                        ELSE 'pollution'
                    END AS zone_type,
                    btrim(COALESCE(NULLIF(l.tags->'name:fa', ''), NULLIF(l.name, ''))) AS raw_name,
                    ST_CollectionExtract(ST_MakeValid(ST_MakePolygon(l.way)), 3) AS g
                FROM fleet_osm_line l CROSS JOIN cov c
                WHERE l.way && c.geom
                  AND (l.tags->'boundary') IN ('limited_traffic_zone', 'low_emission_zone')
                  AND ST_IsClosed(l.way)
                  AND ST_NPoints(l.way) >= 4
            ),
            merged AS (
                SELECT
                    zone_type,
                    COALESCE(
                        NULLIF(MAX(raw_name), ''),
                        CASE zone_type
                            WHEN 'traffic' THEN 'محدوده طرح ترافیک تهران'
                            ELSE 'محدوده طرح کنترل آلودگی هوای تهران'
                        END
                    ) AS label,
                    ST_Transform(ST_SimplifyPreserveTopology(ST_Union(g), 8.0), 4326) AS geom_4326
                FROM raw_zones
                WHERE g IS NOT NULL AND NOT ST_IsEmpty(g)
                GROUP BY zone_type
            )
            SELECT zone_type, label, ST_AsGeoJSON(geom_4326, 5) AS geojson
            FROM merged
            WHERE geom_4326 IS NOT NULL AND NOT ST_IsEmpty(geom_4326)
        ";
        $features = [];
        foreach ($pdo->query($zonesSql)->fetchAll() as $row) {
            $geom = json_decode((string) ($row['geojson'] ?? ''), true);
            if (!is_array($geom)) continue;
            $zt = (string) $row['zone_type'];
            $features[] = [
                'type' => 'Feature',
                'properties' => [
                    'zone_type' => $zt,
                    'label' => (string) $row['label'],
                    'source' => 'osm',
                    'hours' => $zt === 'traffic'
                        ? 'شنبه تا چهارشنبه ۶:۳۰ تا ۱۸:۰۰ (پنجشنبه، جمعه و تعطیلات آزاد)'
                        : 'شنبه تا چهارشنبه ۶:۳۰ تا ۱۸:۰۰ · پنجشنبه ۶:۳۰ تا ۱۳:۰۰ (جمعه و تعطیلات آزاد)',
                    'note' => 'معابر و بزرگراه‌های مرزی خارج از محدوده طرح هستند.',
                ],
                'geometry' => $geom,
            ];
        }
        reply(200, [
            'type' => 'FeatureCollection',
            'source' => count($features) > 0 ? 'osm' : 'none',
            'data_version' => env_value('FLEET_GEO_DATA_VERSION', 'unversioned'),
            'features' => $features,
        ]);
    }

    if ($method === 'GET' && preg_match('#^/internal/fleet/v1/tiles/([0-9]+)/([0-9]+)/([0-9]+)\\.pbf$#', $path, $tileMatch) === 1) {
        $z = (int) $tileMatch[1];
        $x = (int) $tileMatch[2];
        $y = (int) $tileMatch[3];
        if ($z < 0 || $z > 18 || $x < 0 || $y < 0 || $x >= (1 << $z) || $y >= (1 << $z)) {
            reply(404, ['error' => 'tile_out_of_range']);
        }
        $covCheck = $pdo->prepare(
            "SELECT
                EXISTS (
                    SELECT 1 FROM fleet_geo_coverage
                    WHERE coverage_code = 'tehran-alborz-v1' AND is_active = TRUE
                ) AS ready,
                EXISTS (
                    SELECT 1 FROM fleet_geo_coverage
                    WHERE coverage_code = 'tehran-alborz-v1' AND is_active = TRUE
                      AND ST_Transform(geom, 3857) && ST_TileEnvelope(CAST(:z AS integer), CAST(:x AS integer), CAST(:y AS integer))
                ) AS hits"
        );
        $covCheck->execute(['z' => $z, 'x' => $x, 'y' => $y]);
        $covRow = $covCheck->fetch();
        if (empty($covRow['ready'])) reply(503, ['error' => 'coverage_not_ready']);
        if (empty($covRow['hits'])) reply_mvt('');

        // Keep native PDO prepared statements free of any bare '?' (use exist(hstore, key) and {0,1} quantifiers).
        $faName = static fn(string $alias): string =>
            "translate(btrim(COALESCE(NULLIF({$alias}.tags->'name:fa',''), NULLIF({$alias}.name,''))), '0123456789', '۰۱۲۳۴۵۶۷۸۹')";

        $tolRoad = $z <= 8 ? 160.0 : ($z <= 10 ? 35.0 : ($z <= 11 ? 12.0 : ($z <= 12 ? 4.0 : 0.0)));
        $tolArea = $z <= 8 ? 220.0 : ($z <= 10 ? 45.0 : ($z <= 12 ? 10.0 : 0.0));
        $tolBnd  = $z <= 8 ? 180.0 : ($z <= 10 ? 35.0 : ($z <= 12 ? 8.0 : 0.0));
        $minArea = $z <= 8 ? 2500000.0 : ($z <= 9 ? 600000.0 : ($z <= 10 ? 150000.0 : ($z <= 11 ? 25000.0 : ($z <= 12 ? 3500.0 : 0.0))));

        $roadFilter = match (true) {
            $z <= 8  => "l.highway IN ('motorway','trunk','primary')",
            $z <= 10 => "l.highway IN ('motorway','motorway_link','trunk','trunk_link','primary','secondary')",
            $z === 11 => "l.highway IN ('motorway','motorway_link','trunk','trunk_link','primary','primary_link','secondary','tertiary')",
            $z === 12 => "l.highway IN ('motorway','motorway_link','trunk','trunk_link','primary','primary_link','secondary','secondary_link','tertiary','tertiary_link','unclassified','busway') OR (l.highway = 'residential' AND (NULLIF(l.name,'') IS NOT NULL OR NULLIF(l.tags->'name:fa','') IS NOT NULL))",
            $z === 13 => "l.highway IN ('motorway','motorway_link','trunk','trunk_link','primary','primary_link','secondary','secondary_link','tertiary','tertiary_link','unclassified','residential','living_street','busway','bus_guideway','pedestrian','road','construction') OR (l.highway = 'service' AND COALESCE(l.tags->'service','') NOT IN ('parking_aisle','driveway'))",
            default   => "l.highway IS NOT NULL",
        };

        $landuseFilter = $z <= 10
            ? "(a.landuse IN ('forest','park','grass','meadow','orchard','recreation_ground','military','industrial','residential','reservoir','basin') OR a.leisure IN ('park','nature_reserve','garden') OR a.\"natural\" IN ('water','wood') OR (a.tags->'aeroway') IN ('aerodrome','runway'))"
            : "(a.landuse IN ('forest','park','grass','meadow','orchard','vineyard','greenfield','recreation_ground','village_green','flowerbed','allotments','cemetery','military','industrial','commercial','retail','residential','construction','brownfield','farmland','reservoir','basin','railway','education','institutional','civic') OR a.leisure IN ('park','garden','nature_reserve','stadium','pitch','sports_centre','playground','swimming_pool','golf_course','track','recreation_ground','common') OR a.\"natural\" IN ('water','wood','scrub','grassland','wetland','park') OR a.amenity IN ('hospital','clinic','university','college','townhall','courthouse','embassy','public_building','police','prison','bus_station','fire_station') OR a.office IN ('government','diplomatic','administrative','military','police') OR exist(a.tags, 'aeroway') OR exist(a.tags, 'military') OR exist(a.tags, 'healthcare'))";

        $bndLevels = $z <= 8 ? "('4','6')" : ($z <= 10 ? "('4','6','8','9')" : "('4','6','7','8','9','10')");
        $placeLevels = match (true) {
            $z <= 8  => "p.place IN ('province','state','city')",
            $z <= 10 => "p.place IN ('province','city','town')",
            $z === 11 => "p.place IN ('city','town','suburb','district')",
            $z === 12 => "p.place IN ('city','town','suburb','district','quarter','neighbourhood','village')",
            default   => "p.place IN ('city','town','suburb','district','quarter','neighbourhood','village','square','hamlet','locality')",
        };

        $tileParams = ['z' => $z, 'x' => $x, 'y' => $y];

        $roadGeom = $tolRoad > 0
            ? "ST_Simplify(l.way, CAST(:tol_road AS double precision))"
            : "l.way";
        if ($tolRoad > 0) $tileParams['tol_road'] = $tolRoad;

        $landuseGeom = $tolArea > 0
            ? "ST_SimplifyPreserveTopology(a.way, CAST(:tol_area AS double precision))"
            : "a.way";
        if ($tolArea > 0) $tileParams['tol_area'] = $tolArea;

        $bndGeom = $tolBnd > 0
            ? "ST_SimplifyPreserveTopology(a.way, CAST(:tol_bnd AS double precision))"
            : "a.way";
        if ($tolBnd > 0) $tileParams['tol_bnd'] = $tolBnd;

        $zoneGeom = ($z >= 9 && $tolBnd > 0)
            ? "ST_SimplifyPreserveTopology(a.way, CAST(:tol_zone AS double precision))"
            : "a.way";
        if ($z >= 9 && $tolBnd > 0) $tileParams['tol_zone'] = $tolBnd;

        $railGeom = ($z >= 10 && $tolRoad > 0)
            ? "ST_Simplify(l.way, CAST(:tol_rail AS double precision))"
            : "l.way";
        if ($z >= 10 && $tolRoad > 0) $tileParams['tol_rail'] = $tolRoad;

        $waterGeom = ($z >= 10 && $tolRoad > 0)
            ? "ST_Simplify(l.way, CAST(:tol_water AS double precision))"
            : "l.way";
        if ($z >= 10 && $tolRoad > 0) $tileParams['tol_water'] = $tolRoad;

        $areaCond = '';
        if ($minArea > 0) {
            $areaCond = " AND ST_Area(a.way) >= CAST(:min_area AS double precision)";
            $tileParams['min_area'] = $minArea;
        }

        $ctes = [];
        $selectParts = [];

        $ctes[] = "bounds AS (SELECT ST_TileEnvelope(CAST(:z AS integer), CAST(:x AS integer), CAST(:y AS integer)) AS geom)";
        $ctes[] = "coverage AS (SELECT ST_Transform(geom, 3857) AS geom FROM fleet_geo_coverage WHERE coverage_code = 'tehran-alborz-v1' AND is_active = TRUE)";

        // 1. Landuse & campuses (ordered by kind for clean z-stacking without buildings)
        $aLbl = $faName('a');
        $ctes[] = "landuse AS (
            SELECT
                a.osm_id,
                CASE
                    WHEN a.\"natural\" = 'water' OR a.landuse IN ('reservoir','basin') OR exist(a.tags, 'water') THEN 'water'
                    WHEN a.amenity IN ('hospital','clinic') OR exist(a.tags, 'healthcare') THEN 'medical'
                    WHEN a.landuse = 'military' OR exist(a.tags, 'military') OR a.amenity IN ('police','prison') OR a.office IN ('military','police') THEN 'military'
                    WHEN a.amenity IN ('university','college','townhall','courthouse','embassy','public_building','fire_station') OR a.office IN ('government','diplomatic','administrative') OR a.landuse IN ('education','institutional','civic') THEN 'civic'
                    WHEN (a.tags->'aeroway') IN ('aerodrome','apron','terminal','runway','taxiway') THEN 'aeroway'
                    WHEN a.leisure IN ('pitch','stadium','sports_centre','track','golf_course','swimming_pool') THEN 'sport'
                    WHEN a.leisure IN ('park','garden','nature_reserve','playground','recreation_ground','common') OR a.landuse IN ('park','forest','grass','meadow','orchard','vineyard','greenfield','recreation_ground','village_green','flowerbed','allotments') OR a.\"natural\" IN ('wood','scrub','grassland','wetland','park') THEN 'park'
                    WHEN a.landuse = 'cemetery' THEN 'cemetery'
                    WHEN a.landuse IN ('industrial','commercial','retail','railway','construction','brownfield') THEN 'industrial'
                    ELSE 'residential'
                END AS kind,
                CASE WHEN $z >= 12 THEN NULLIF($aLbl, '') ELSE NULL END AS label,
                ST_AsMVTGeom($landuseGeom, b.geom, 4096, 64, TRUE) AS geom
            FROM fleet_osm_polygon a CROSS JOIN bounds b CROSS JOIN coverage c
            WHERE a.way && b.geom AND a.way && c.geom
              AND a.building IS NULL
              AND COALESCE(a.tags->'boundary', '') = ''
              AND ($landuseFilter)
              $areaCond
        )";
        $selectParts[] = "COALESCE((SELECT ST_AsMVT(landuse, 'landuse', 4096, 'geom') FROM landuse WHERE geom IS NOT NULL), ''::bytea)";

        // 2. Buildings (z >= 13; height estimated safely for optional 3D extrusion)
        if ($z >= 13) {
            $bldgGeom = $z === 13 ? "ST_Simplify(a.way, 1.5)" : "a.way";
            $bldgMinArea = $z === 13 ? " AND ST_Area(a.way) >= 45.0" : "";
            $ctes[] = "buildings AS (
                SELECT
                    a.osm_id,
                    CASE
                        WHEN a.amenity IN ('hospital','clinic') OR exist(a.tags, 'healthcare') THEN 'medical'
                        WHEN a.amenity IN ('university','college','townhall','courthouse','embassy','public_building','fire_station') OR a.office IN ('government','diplomatic','administrative') THEN 'civic'
                        WHEN a.building = 'military' OR a.amenity IN ('police','prison') OR exist(a.tags, 'military') THEN 'military'
                        ELSE 'default'
                    END AS kind,
                    CASE
                        WHEN COALESCE(a.tags->'height', '') ~ '^[0-9]+(\\.[0-9]+){0,1}$'
                            THEN LEAST(160.0, GREATEST(3.5, (a.tags->'height')::double precision))
                        WHEN COALESCE(a.tags->'building:levels', '') ~ '^[0-9]+(\\.[0-9]+){0,1}$'
                            THEN LEAST(160.0, GREATEST(3.5, (a.tags->'building:levels')::double precision * 3.3))
                        ELSE 9.0
                    END AS height,
                    ST_AsMVTGeom($bldgGeom, b.geom, 4096, 32, TRUE) AS geom
                FROM fleet_osm_polygon a CROSS JOIN bounds b CROSS JOIN coverage c
                WHERE a.way && b.geom AND a.way && c.geom
                  AND a.building IS NOT NULL AND a.building <> 'no'
                  $bldgMinArea
            )";
            $selectParts[] = "COALESCE((SELECT ST_AsMVT(buildings, 'buildings', 4096, 'geom') FROM buildings WHERE geom IS NOT NULL), ''::bytea)";
        }

        // 3. Waterways (separated from roads so rivers never render as white streets)
        $lLbl = $faName('l');
        if ($z >= 10) {
            $wFilter = $z <= 12 ? "l.waterway IN ('river','canal')" : "l.waterway IN ('river','canal','stream','drain')";
            $ctes[] = "waterways AS (
                SELECT l.osm_id, l.waterway AS kind,
                       CASE WHEN $z >= 12 THEN NULLIF($lLbl, '') ELSE NULL END AS label,
                       ST_AsMVTGeom($waterGeom, b.geom, 4096, 64, TRUE) AS geom
                FROM fleet_osm_line l CROSS JOIN bounds b CROSS JOIN coverage c
                WHERE l.way && b.geom AND l.way && c.geom
                  AND $wFilter
            )";
            $selectParts[] = "COALESCE((SELECT ST_AsMVT(waterways, 'waterways', 4096, 'geom') FROM waterways WHERE geom IS NOT NULL), ''::bytea)";
        }

        // 4. Railways & Tehran Metro / Subway lines
        if ($z >= 10) {
            $rFilter = $z <= 11 ? "l.railway IN ('subway','light_rail','rail')" : "l.railway IN ('subway','light_rail','rail','tram','monorail')";
            $ctes[] = "railways AS (
                SELECT l.osm_id, l.railway AS kind,
                       CASE WHEN COALESCE(lower(l.tags->'tunnel'), '') IN ('yes','true','1','building_passage') THEN 1 ELSE 0 END AS tunnel,
                       COALESCE(
                           NULLIF(l.tags->'colour', ''),
                           NULLIF(l.tags->'color', ''),
                           CASE
                               WHEN l.railway = 'subway' AND COALESCE(l.tags->'ref', l.name, '') ~ '(^|[^0-9])(1|۱)([^0-9]|$)' THEN '#e11d48'
                               WHEN l.railway = 'subway' AND COALESCE(l.tags->'ref', l.name, '') ~ '(^|[^0-9])(2|۲)([^0-9]|$)' THEN '#2563eb'
                               WHEN l.railway = 'subway' AND COALESCE(l.tags->'ref', l.name, '') ~ '(^|[^0-9])(3|۳)([^0-9]|$)' THEN '#0284c7'
                               WHEN l.railway = 'subway' AND COALESCE(l.tags->'ref', l.name, '') ~ '(^|[^0-9])(4|۴)([^0-9]|$)' THEN '#ca8a04'
                               WHEN l.railway = 'subway' AND COALESCE(l.tags->'ref', l.name, '') ~ '(^|[^0-9])(5|۵)([^0-9]|$)' THEN '#16a34a'
                               WHEN l.railway = 'subway' AND COALESCE(l.tags->'ref', l.name, '') ~ '(^|[^0-9])(6|۶)([^0-9]|$)' THEN '#db2777'
                               WHEN l.railway = 'subway' AND COALESCE(l.tags->'ref', l.name, '') ~ '(^|[^0-9])(7|۷)([^0-9]|$)' THEN '#7c3aed'
                               WHEN l.railway = 'subway' THEN '#0f766e'
                               ELSE '#64748b'
                           END
                       ) AS colour,
                       NULLIF($lLbl, '') AS label,
                       ST_AsMVTGeom($railGeom, b.geom, 4096, 64, TRUE) AS geom
                FROM fleet_osm_line l CROSS JOIN bounds b CROSS JOIN coverage c
                WHERE l.way && b.geom AND l.way && c.geom
                  AND $rFilter
            )";
            $selectParts[] = "COALESCE((SELECT ST_AsMVT(railways, 'railways', 4096, 'geom') FROM railways WHERE geom IS NOT NULL), ''::bytea)";
        }

        // 5. Full accurate road network (expressways, *_link ramps, roundabouts, arterials, alleys)
        $ctes[] = "roads AS (
            SELECT
                l.osm_id,
                l.highway,
                CASE
                    WHEN l.highway IN ('motorway','motorway_link','trunk','trunk_link','primary','primary_link','secondary','secondary_link','tertiary','tertiary_link','unclassified','residential','living_street','service','pedestrian','busway','construction') THEN l.highway
                    WHEN l.highway = 'bus_guideway' THEN 'busway'
                    WHEN l.highway IN ('footway','cycleway','path','track','steps') THEN 'path'
                    ELSE 'unclassified'
                END AS cls,
                CASE
                    WHEN lower(COALESCE(l.tags->'oneway','')) IN ('yes','true','1') THEN 1
                    WHEN lower(COALESCE(l.tags->'oneway','')) = '-1' THEN -1
                    ELSE 0
                END AS oneway,
                CASE WHEN lower(COALESCE(l.tags->'bridge','')) NOT IN ('','no','false','0') THEN 1 ELSE 0 END AS bridge,
                CASE WHEN lower(COALESCE(l.tags->'tunnel','')) NOT IN ('','no','false','0') THEN 1 ELSE 0 END AS tunnel,
                CASE WHEN lower(COALESCE(l.tags->'junction','')) IN ('roundabout','circular') THEN 1 ELSE 0 END AS roundabout,
                NULLIF(translate(btrim(COALESCE(l.tags->'ref','')), '0123456789', '۰۱۲۳۴۵۶۷۸۹'), '') AS ref,
                NULLIF($lLbl, '') AS label,
                ST_AsMVTGeom($roadGeom, b.geom, 4096, 64, TRUE) AS geom
            FROM fleet_osm_line l CROSS JOIN bounds b CROSS JOIN coverage c
            WHERE l.way && b.geom AND l.way && c.geom
              AND ($roadFilter)
        )";
        $selectParts[] = "COALESCE((SELECT ST_AsMVT(roads, 'roads', 4096, 'geom') FROM roads WHERE geom IS NOT NULL), ''::bytea)";

        // 6. Administrative & Municipal District boundaries (incl. Tehran 22 districts & Karaj districts)
        $ctes[] = "boundaries AS (
            SELECT
                a.osm_id,
                a.tags->'admin_level' AS admin_level,
                NULLIF($aLbl, '') AS label,
                ST_AsMVTGeom(ST_Boundary($bndGeom), b.geom, 4096, 64, TRUE) AS geom
            FROM fleet_osm_polygon a CROSS JOIN bounds b CROSS JOIN coverage c
            WHERE a.way && b.geom AND a.way && c.geom
              AND (a.tags->'boundary') = 'administrative'
              AND (a.tags->'admin_level') IN $bndLevels
        )";
        $selectParts[] = "COALESCE((SELECT ST_AsMVT(boundaries, 'boundaries', 4096, 'geom') FROM boundaries WHERE geom IS NOT NULL), ''::bytea)";

        // 7. District label points (z >= 10)
        if ($z >= 10) {
            $ctes[] = "district_labels AS (
                SELECT
                    a.osm_id,
                    a.tags->'admin_level' AS admin_level,
                    NULLIF($aLbl, '') AS label,
                    ST_AsMVTGeom(ST_PointOnSurface(a.way), b.geom, 4096, 64, TRUE) AS geom
                FROM fleet_osm_polygon a CROSS JOIN bounds b CROSS JOIN coverage c
                WHERE a.way && b.geom AND a.way && c.geom
                  AND (a.tags->'boundary') = 'administrative'
                  AND (a.tags->'admin_level') IN ('8','9')
                  AND NULLIF($aLbl, '') IS NOT NULL
            )";
            $selectParts[] = "COALESCE((SELECT ST_AsMVT(district_labels, 'district_labels', 4096, 'geom') FROM district_labels WHERE geom IS NOT NULL), ''::bytea)";
        }

        // 8. Official Tehran Traffic & Air Pollution Control zones (from OSM polygons or closed ways)
        if ($z >= 9) {
            $ctes[] = "traffic_zones AS (
                SELECT
                    CASE (a.tags->'boundary') WHEN 'limited_traffic_zone' THEN 'traffic' ELSE 'pollution' END AS zone_type,
                    COALESCE(NULLIF($aLbl, ''), CASE (a.tags->'boundary') WHEN 'limited_traffic_zone' THEN 'محدوده طرح ترافیک' ELSE 'محدوده کنترل آلودگی هوا' END) AS label,
                    ST_AsMVTGeom($zoneGeom, b.geom, 4096, 64, TRUE) AS geom
                FROM fleet_osm_polygon a CROSS JOIN bounds b CROSS JOIN coverage c
                WHERE a.way && b.geom AND a.way && c.geom
                  AND (a.tags->'boundary') IN ('limited_traffic_zone','low_emission_zone')
                UNION ALL
                SELECT
                    CASE (l.tags->'boundary') WHEN 'limited_traffic_zone' THEN 'traffic' ELSE 'pollution' END AS zone_type,
                    COALESCE(NULLIF($lLbl, ''), CASE (l.tags->'boundary') WHEN 'limited_traffic_zone' THEN 'محدوده طرح ترافیک' ELSE 'محدوده کنترل آلودگی هوا' END) AS label,
                    ST_AsMVTGeom(ST_MakePolygon(l.way), b.geom, 4096, 64, TRUE) AS geom
                FROM fleet_osm_line l CROSS JOIN bounds b CROSS JOIN coverage c
                WHERE l.way && b.geom AND l.way && c.geom
                  AND (l.tags->'boundary') IN ('limited_traffic_zone','low_emission_zone')
                  AND ST_IsClosed(l.way) AND ST_NPoints(l.way) >= 4
            )";
            $selectParts[] = "COALESCE((SELECT ST_AsMVT(traffic_zones, 'traffic_zones', 4096, 'geom') FROM traffic_zones WHERE geom IS NOT NULL), ''::bytea)";
        }

        // 9. Place & neighbourhood labels (incl. OSMIran admin_level=11 mahalle centroids at z >= 12)
        $pLbl = $faName('p');
        $mahalleUnion = $z >= 12
            ? "UNION ALL
               SELECT a.osm_id, 'neighbourhood' AS cls, NULLIF($aLbl, '') AS label,
                      ST_AsMVTGeom(ST_PointOnSurface(a.way), b.geom, 4096, 64, TRUE) AS geom
               FROM fleet_osm_polygon a CROSS JOIN bounds b CROSS JOIN coverage c
               WHERE a.way && b.geom AND a.way && c.geom
                 AND (a.tags->'boundary') = 'administrative'
                 AND (a.tags->'admin_level') = '11'
                 AND NULLIF($aLbl, '') IS NOT NULL"
            : "";
        $ctes[] = "place_labels AS (
            SELECT p.osm_id, p.place AS cls, NULLIF($pLbl, '') AS label,
                   ST_AsMVTGeom(p.way, b.geom, 4096, 64, TRUE) AS geom
            FROM fleet_osm_point p CROSS JOIN bounds b CROSS JOIN coverage c
            WHERE p.way && b.geom AND p.way && c.geom
              AND ($placeLevels)
              AND NULLIF($pLbl, '') IS NOT NULL
            $mahalleUnion
        )";
        $selectParts[] = "COALESCE((SELECT ST_AsMVT(place_labels, 'place_labels', 4096, 'geom') FROM place_labels WHERE geom IS NOT NULL), ''::bytea)";

        // 10. Strictly curated 5 public POI categories (NO shops / supermarkets / private business clutter)
        if ($z >= 11) {
            $poiCase = static fn(string $al): string => "
                CASE
                    WHEN {$al}.railway IN ('station','halt','tram_stop','subway_entrance') OR ({$al}.tags->'station') = 'subway' OR ({$al}.tags->'subway') = 'yes' THEN 'metro'
                    WHEN {$al}.amenity IN ('hospital','clinic','doctors','pharmacy','dentist') OR exist({$al}.tags, 'healthcare') THEN 'medical'
                    WHEN {$al}.amenity IN ('police','prison') OR exist({$al}.tags, 'military') OR {$al}.office IN ('military','police') THEN 'military'
                    WHEN {$al}.office IN ('government','diplomatic','administrative','tax','notary','educational_institution')
                      OR {$al}.amenity IN ('townhall','courthouse','embassy','public_building','post_office','fire_station','university','college','library','community_centre','register_office','customs','consulate') THEN 'government'
                    WHEN {$al}.highway = 'bus_stop' OR {$al}.amenity IN ('bus_station','taxi','ferry_terminal') OR {$al}.public_transport IN ('station','stop_position','platform') THEN 'transit'
                    ELSE NULL
                END
            ";
            $poiSub = static fn(string $al): string => "
                CASE
                    WHEN {$al}.railway = 'subway_entrance' THEN 'entrance'
                    WHEN {$al}.railway IN ('station','halt','tram_stop') OR ({$al}.tags->'station') = 'subway' OR ({$al}.tags->'subway') = 'yes' THEN 'metro'
                    WHEN {$al}.amenity = 'hospital' OR ({$al}.tags->'healthcare') = 'hospital' THEN 'hospital'
                    WHEN {$al}.amenity = 'pharmacy' OR ({$al}.tags->'healthcare') = 'pharmacy' THEN 'pharmacy'
                    WHEN {$al}.amenity IN ('clinic','doctors','dentist') OR exist({$al}.tags, 'healthcare') THEN 'clinic'
                    WHEN {$al}.amenity IN ('police','prison') OR {$al}.office = 'police' THEN 'police'
                    WHEN exist({$al}.tags, 'military') OR {$al}.office = 'military' THEN 'military'
                    WHEN {$al}.amenity = 'fire_station' THEN 'fire'
                    WHEN {$al}.amenity = 'post_office' THEN 'post'
                    WHEN {$al}.amenity IN ('university','college','library') OR {$al}.office = 'educational_institution' THEN 'edu'
                    WHEN {$al}.office IN ('government','diplomatic','administrative','tax','notary') OR {$al}.amenity IN ('townhall','courthouse','embassy','public_building','community_centre','register_office','customs','consulate') THEN 'gov'
                    WHEN {$al}.amenity = 'taxi' THEN 'taxi'
                    WHEN {$al}.amenity IN ('bus_station','ferry_terminal') OR {$al}.public_transport = 'station' THEN 'terminal'
                    ELSE 'bus'
                END
            ";
            $ptPoiZoom = match (true) {
                $z === 11 => "(p.railway = 'station' OR (p.tags->'station') = 'subway' OR p.amenity IN ('hospital','bus_station','university','townhall'))",
                $z === 12 => "(p.railway IN ('station','halt') OR (p.tags->'station') = 'subway' OR p.amenity IN ('hospital','clinic','bus_station','university','townhall','courthouse','embassy','police','fire_station') OR p.office IN ('government','diplomatic','military','police') OR exist(p.tags, 'military'))",
                $z === 13 => "(p.railway IN ('station','halt','tram_stop','subway_entrance') OR (p.tags->'station') = 'subway' OR (p.tags->'subway') = 'yes' OR p.amenity IN ('hospital','clinic','bus_station','taxi','university','college','townhall','courthouse','embassy','public_building','post_office','fire_station','police','prison','library') OR p.office IN ('government','diplomatic','administrative','military','police','educational_institution') OR exist(p.tags, 'military') OR p.highway = 'bus_stop')",
                default   => "(p.railway IN ('station','halt','tram_stop','subway_entrance') OR (p.tags->'station') = 'subway' OR (p.tags->'subway') = 'yes' OR p.amenity IN ('hospital','clinic','doctors','pharmacy','dentist','bus_station','taxi','ferry_terminal','university','college','townhall','courthouse','embassy','public_building','post_office','fire_station','police','prison','library','community_centre','register_office','customs','consulate') OR p.office IN ('government','diplomatic','administrative','tax','notary','military','police','educational_institution') OR exist(p.tags, 'healthcare') OR exist(p.tags, 'military') OR p.highway = 'bus_stop' OR p.public_transport IN ('station','stop_position','platform'))",
            };
            $polyPoiCase = "
                CASE
                    WHEN a.railway IN ('station','halt','tram_stop') OR (a.tags->'station') = 'subway' OR (a.tags->'subway') = 'yes' THEN 'metro'
                    WHEN a.amenity IN ('hospital','clinic') OR (a.tags->'healthcare') IN ('hospital','clinic') THEN 'medical'
                    WHEN a.amenity IN ('police','prison') OR a.landuse = 'military' OR a.building = 'military' OR exist(a.tags, 'military') OR a.office IN ('military','police') THEN 'military'
                    WHEN a.office IN ('government','diplomatic','administrative')
                      OR a.amenity IN ('townhall','courthouse','embassy','public_building','post_office','fire_station','university','college','library','customs','consulate') THEN 'government'
                    WHEN a.amenity IN ('bus_station','taxi') OR a.public_transport = 'station' THEN 'transit'
                    ELSE NULL
                END
            ";
            $polyPoiSub = "
                CASE
                    WHEN a.railway IN ('station','halt','tram_stop') OR (a.tags->'station') = 'subway' OR (a.tags->'subway') = 'yes' THEN 'metro'
                    WHEN a.amenity = 'hospital' OR (a.tags->'healthcare') = 'hospital' THEN 'hospital'
                    WHEN a.amenity = 'clinic' OR (a.tags->'healthcare') = 'clinic' THEN 'clinic'
                    WHEN a.amenity IN ('police','prison') OR a.office = 'police' THEN 'police'
                    WHEN a.landuse = 'military' OR a.building = 'military' OR exist(a.tags, 'military') OR a.office = 'military' THEN 'military'
                    WHEN a.amenity = 'fire_station' THEN 'fire'
                    WHEN a.amenity = 'post_office' THEN 'post'
                    WHEN a.amenity IN ('university','college','library') THEN 'edu'
                    WHEN a.office IN ('government','diplomatic','administrative') OR a.amenity IN ('townhall','courthouse','embassy','public_building','customs','consulate') THEN 'gov'
                    WHEN a.amenity = 'taxi' THEN 'taxi'
                    ELSE 'terminal'
                END
            ";
            $polyPoiZoom = $z === 11
                ? "(a.amenity IN ('hospital','university','bus_station','townhall') OR a.railway = 'station')"
                : "(a.amenity IN ('hospital','clinic','university','college','townhall','courthouse','embassy','public_building','post_office','fire_station','police','prison','bus_station','taxi','library','customs','consulate') OR a.office IN ('government','diplomatic','administrative','military','police') OR a.landuse = 'military' OR a.building = 'military' OR exist(a.tags, 'military') OR a.railway IN ('station','halt') OR (a.tags->'station') = 'subway')";

            $ctes[] = "pois AS (
                SELECT p.osm_id, {$poiCase('p')} AS cat, {$poiSub('p')} AS sub,
                       NULLIF(COALESCE(p.tags->'colour', p.tags->'color', ''), '') AS colour,
                       NULLIF($pLbl, '') AS label,
                       ST_AsMVTGeom(p.way, b.geom, 4096, 64, TRUE) AS geom
                FROM fleet_osm_point p CROSS JOIN bounds b CROSS JOIN coverage c
                WHERE p.way && b.geom AND p.way && c.geom
                  AND ($ptPoiZoom)
                  AND {$poiCase('p')} IS NOT NULL
                UNION ALL
                SELECT a.osm_id, $polyPoiCase AS cat, $polyPoiSub AS sub,
                       NULLIF(COALESCE(a.tags->'colour', a.tags->'color', ''), '') AS colour,
                       NULLIF($aLbl, '') AS label,
                       ST_AsMVTGeom(ST_PointOnSurface(a.way), b.geom, 4096, 64, TRUE) AS geom
                FROM fleet_osm_polygon a CROSS JOIN bounds b CROSS JOIN coverage c
                WHERE a.way && b.geom AND a.way && c.geom
                  AND ($polyPoiZoom)
                  AND NULLIF($aLbl, '') IS NOT NULL
                  AND $polyPoiCase IS NOT NULL
            )";
            $selectParts[] = "COALESCE((SELECT ST_AsMVT(pois, 'pois', 4096, 'geom') FROM pois WHERE geom IS NOT NULL), ''::bytea)";
        }

        // Park area label centroids at z >= 12
        if ($z >= 12) {
            $parkMin = $z === 12 ? 35000.0 : ($z === 13 ? 8000.0 : 1200.0);
            $tileParams['park_min'] = $parkMin;
            $ctes[] = "park_labels AS (
                SELECT a.osm_id, NULLIF($aLbl, '') AS label,
                       ST_AsMVTGeom(ST_PointOnSurface(a.way), b.geom, 4096, 64, TRUE) AS geom
                FROM fleet_osm_polygon a CROSS JOIN bounds b CROSS JOIN coverage c
                WHERE a.way && b.geom AND a.way && c.geom
                  AND (a.leisure IN ('park','garden','nature_reserve') OR a.landuse IN ('park','forest','recreation_ground'))
                  AND NULLIF($aLbl, '') IS NOT NULL
                  AND ST_Area(a.way) >= CAST(:park_min AS double precision)
            )";
            $selectParts[] = "COALESCE((SELECT ST_AsMVT(park_labels, 'park_labels', 4096, 'geom') FROM park_labels WHERE geom IS NOT NULL), ''::bytea)";
        }

        $sql = "WITH " . implode(",\n", $ctes) . "\nSELECT " . implode(" ||\n", $selectParts);
        $tileQuery = $pdo->prepare($sql);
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
        $limit = max(1, min(100, (int) ($_GET['limit'] ?? 40)));
        if ($query === '' || mb_strlen($query, 'UTF-8') > 160) reply(422, ['error' => 'invalid_search_query']);

        $qNorm = normalize_fa_text($query);
        $qCompact = normalize_fa_compact($query);
        if ($qNorm === '') reply(422, ['error' => 'invalid_search_query']);

        // Split on spaces & ZWNJ (normalized above) so e.g. «میدان انقلاب» or «ولی‌عصر» uses the GIN trigram index cleanly.
        $tokens = array_values(array_filter(
            preg_split('/\s+/u', $qNorm) ?: [],
            static fn(string $t): bool => $t !== ''
        ));
        $tokens = array_slice($tokens, 0, 5);
        if ($tokens === []) $tokens = [$qNorm];

        $tokenClauses = [];
        $tokenParams = [];
        $asciiToFaDigits = ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹'];
        foreach ($tokens as $ti => $tok) {
            $ph = ':pat_' . $ti;
            $tokFa = strtr($tok, $asciiToFaDigits);
            if ($tokFa !== $tok) {
                $phFa = ':pat_fa_' . $ti;
                $tokenClauses[] = "(fleet_geo_normalize_fa(p.label || ' ' || p.display_address || ' ' || p.search_text) ILIKE {$ph} OR fleet_geo_normalize_fa(p.label || ' ' || p.display_address || ' ' || p.search_text) ILIKE {$phFa})";
                $tokenParams[$ph] = '%' . addcslashes($tok, '%_\\') . '%';
                $tokenParams[$phFa] = '%' . addcslashes($tokFa, '%_\\') . '%';
            } else {
                $tokenClauses[] = "fleet_geo_normalize_fa(p.label || ' ' || p.display_address || ' ' || p.search_text) ILIKE {$ph}";
                $tokenParams[$ph] = '%' . addcslashes($tok, '%_\\') . '%';
            }
        }
        $tokenWhere = implode("\n               AND ", $tokenClauses);
        $poolLimit = max(200, min(600, $limit * 8));

        // Collapse duplicate split street segments per ~1.1 km grid cell inside SQL so a single avenue
        // (e.g. خیابان انقلاب اسلامی) cannot crowd out squares, metro stations, hospitals, or Karaj results.
        $sql = "WITH raw_hits AS (
                SELECT DISTINCT ON (
                    fleet_geo_normalize_fa(p.label),
                    CASE WHEN p.kind = 'street' THEN 'street' ELSE p.kind END,
                    CASE WHEN p.kind = 'street' THEN round(ST_Y(p.geom)::numeric, 2) ELSE round(ST_Y(p.geom)::numeric, 3) END,
                    CASE WHEN p.kind = 'street' THEN round(ST_X(p.geom)::numeric, 2) ELSE round(ST_X(p.geom)::numeric, 3) END
                )
                    p.geo_ref::text AS geo_ref,
                    p.label,
                    p.kind,
                    p.display_address,
                    CASE WHEN p.source_id LIKE 'osm:%' THEN 1 ELSE 0 END AS is_public_osm,
                    ST_Y(p.geom) AS latitude,
                    ST_X(p.geom) AS longitude,
                    similarity(fleet_geo_normalize_fa(p.label), :q_sim) AS label_sim,
                    CASE
                        WHEN p.source_id LIKE 'org:destination:%' THEN 0
                        WHEN p.kind IN ('city','town','suburb','quarter','neighbourhood','district','square') THEN 1
                        WHEN p.kind IN ('station','subway_entrance','halt','tram_stop','bus_station','terminal','aerodrome') THEN 2
                        WHEN p.kind IN ('hospital','clinic','university','college','townhall','courthouse','embassy','government','ministry','police','fire_station','military') THEN 3
                        WHEN p.kind <> 'street' AND p.kind <> 'bus_stop' THEN 4
                        WHEN p.kind = 'street' THEN 5
                        ELSE 6
                    END AS tier
                FROM fleet_geo_places p
                WHERE p.is_active = TRUE
                  AND p.visibility = 'public'
                  AND (p.source_id LIKE 'osm:%' OR p.source_id LIKE 'org:destination:%')
                  AND EXISTS (
                      SELECT 1 FROM fleet_geo_coverage c
                      WHERE c.coverage_code = 'tehran-alborz-v1'
                        AND c.is_active = TRUE
                        AND ST_Covers(c.geom, p.geom)
                  )
                  AND {$tokenWhere}
                ORDER BY
                    fleet_geo_normalize_fa(p.label),
                    CASE WHEN p.kind = 'street' THEN 'street' ELSE p.kind END,
                    CASE WHEN p.kind = 'street' THEN round(ST_Y(p.geom)::numeric, 2) ELSE round(ST_Y(p.geom)::numeric, 3) END,
                    CASE WHEN p.kind = 'street' THEN round(ST_X(p.geom)::numeric, 2) ELSE round(ST_X(p.geom)::numeric, 3) END,
                    CASE WHEN p.source_id LIKE 'org:destination:%' THEN 0 ELSE 1 END,
                    length(p.display_address) DESC
            )
            SELECT geo_ref, label, kind, display_address, is_public_osm, latitude, longitude, label_sim
            FROM raw_hits
            ORDER BY
                tier ASC,
                CASE
                    WHEN fleet_geo_normalize_fa(label) = :q_exact THEN 0
                    WHEN fleet_geo_normalize_fa(label) LIKE :q_prefix THEN 1
                    WHEN fleet_geo_normalize_fa(label) LIKE :q_sub THEN 2
                    ELSE 3
                END ASC,
                label_sim DESC,
                length(label) ASC,
                label ASC
            LIMIT :pool_limit";

        $stmt = $pdo->prepare($sql);
        foreach ($tokenParams as $ph => $val) {
            $stmt->bindValue($ph, $val, PDO::PARAM_STR);
        }
        $escapedFull = addcslashes($qNorm, '%_\\');
        $stmt->bindValue(':q_sim', $qNorm, PDO::PARAM_STR);
        $stmt->bindValue(':q_exact', $qNorm, PDO::PARAM_STR);
        $stmt->bindValue(':q_prefix', $escapedFull . '%', PDO::PARAM_STR);
        $stmt->bindValue(':q_sub', '%' . $escapedFull . '%', PDO::PARAM_STR);
        $stmt->bindValue(':pool_limit', $poolLimit, PDO::PARAM_INT);
        $stmt->execute();
        $rawRows = $stmt->fetchAll();

        // Fallback for ZWNJ / Persian-digit mismatches (e.g. searching «ولیعصر» when OSM stores «ولی‌عصر»)
        if ($rawRows === [] && mb_strlen($qCompact, 'UTF-8') >= 2) {
            $fbStmt = $pdo->prepare(
                "SELECT p.geo_ref::text AS geo_ref, p.label, p.kind, p.display_address,
                        CASE WHEN p.source_id LIKE 'osm:%' THEN 1 ELSE 0 END AS is_public_osm,
                        ST_Y(p.geom) AS latitude, ST_X(p.geom) AS longitude,
                        0.25::double precision AS label_sim
                 FROM fleet_geo_places p
                 WHERE p.is_active = TRUE
                   AND p.visibility = 'public'
                   AND (p.source_id LIKE 'osm:%' OR p.source_id LIKE 'org:destination:%')
                   AND EXISTS (
                       SELECT 1 FROM fleet_geo_coverage c
                       WHERE c.coverage_code = 'tehran-alborz-v1'
                         AND c.is_active = TRUE
                         AND ST_Covers(c.geom, p.geom)
                   )
                   AND replace(
                       replace(
                           translate(fleet_geo_normalize_fa(p.label || ' ' || p.display_address || ' ' || p.search_text), '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩', '01234567890123456789'),
                           chr(8204), ''
                       ),
                       ' ', ''
                   ) ILIKE :pat_compact
                 LIMIT :pool_limit"
            );
            $fbStmt->bindValue(':pat_compact', '%' . addcslashes($qCompact, '%_\\') . '%', PDO::PARAM_STR);
            $fbStmt->bindValue(':pool_limit', 250, PDO::PARAM_INT);
            $fbStmt->execute();
            $rawRows = $fbStmt->fetchAll();
        }

        // Composite Persian relevance scoring
        $scored = [];
        foreach ($rawRows as $r) {
            $label = trim((string) ($r['label'] ?? ''));
            if ($label === '') continue;
            $kind = (string) ($r['kind'] ?? 'place');
            $isPublicOsm = (int) ($r['is_public_osm'] ?? 0) === 1 ? 1 : 0;
            $isOrg = $isPublicOsm === 0;
            $normLabel = normalize_fa_text($label);
            $compactLabel = str_replace(' ', '', $normLabel);
            $lat = round((float) $r['latitude'], 6);
            $lng = round((float) $r['longitude'], 6);
            $sim = (float) ($r['label_sim'] ?? 0.0);

            $score = search_kind_bonus($kind, $isOrg, $normLabel) + ($sim * 25.0);
            if ($normLabel === $qNorm || $compactLabel === $qCompact) {
                $score += 120.0;
            } elseif (str_starts_with($normLabel, $qNorm) || str_starts_with($compactLabel, $qCompact)) {
                $score += 72.0;
            } elseif (str_contains(' ' . $normLabel . ' ', ' ' . $qNorm . ' ')) {
                $score += 58.0;
            } elseif (str_contains($normLabel, $qNorm) || str_contains($compactLabel, $qCompact)) {
                $score += 42.0;
            } else {
                $tokHits = 0;
                foreach ($tokens as $tok) {
                    if (str_contains($normLabel, $tok)) $tokHits++;
                }
                $score += $tokHits > 0 ? (18.0 + ($tokHits * 8.0)) : 8.0;
            }
            // Slight preference for rows with explicit address tags and concise labels
            $dispAddr = trim((string) ($r['display_address'] ?? ''));
            if ($dispAddr !== '') $score += 4.0;
            $score -= min(10.0, mb_strlen($label, 'UTF-8') * 0.12);

            $scored[] = [
                'geo_ref' => strtolower((string) $r['geo_ref']),
                'label' => $label,
                'kind' => $kind,
                'display_address' => $dispAddr,
                'region_label' => '',
                'is_public_osm' => $isPublicOsm,
                'latitude' => $lat,
                'longitude' => $lng,
                '_norm_key' => $compactLabel . '|' . ($kind === 'street' ? 'street' : $kind),
                '_score' => $score,
            ];
        }

        usort($scored, static function (array $a, array $b): int {
            if ($a['_score'] !== $b['_score']) {
                return $b['_score'] <=> $a['_score'];
            }
            $la = mb_strlen($a['label'], 'UTF-8');
            $lb = mb_strlen($b['label'], 'UTF-8');
            if ($la !== $lb) return $la <=> $lb;
            return strcmp($a['label'], $b['label']);
        });

        // Spatial deduplication: keep distinct cities/districts of same-named streets (>= 1800 m apart, max 8),
        // and collapse duplicate node+polygon copies of identical POI names within 180 m.
        $keptByKey = [];
        $deduped = [];
        foreach ($scored as $row) {
            $key = $row['_norm_key'];
            $isStreet = ($row['kind'] === 'street');
            $minDistM = $isStreet ? 1800.0 : 180.0;
            $maxCopies = $isStreet ? 8 : 12;
            $existing = $keptByKey[$key] ?? [];
            if (count($existing) >= $maxCopies) continue;
            $tooClose = false;
            foreach ($existing as $pt) {
                if (haversine_meters($row['latitude'], $row['longitude'], $pt[0], $pt[1]) < $minDistM) {
                    $tooClose = true;
                    break;
                }
            }
            if ($tooClose) continue;
            $keptByKey[$key][] = [$row['latitude'], $row['longitude']];
            unset($row['_norm_key'], $row['_score']);
            $deduped[] = $row;
        }

        $totalMatched = count($deduped);
        $finalItems = array_slice($deduped, 0, $limit);
        $finalItems = enrich_search_regions($pdo, $finalItems);

        reply(200, [
            'items' => $finalItems,
            'total_matched' => $totalMatched,
            'data_version' => env_value('FLEET_GEO_DATA_VERSION', 'unversioned'),
        ]);
    }

    if ($method === 'GET' && $path === '/internal/fleet/v1/places/reverse') {
        $lat = filter_var($_GET['lat'] ?? null, FILTER_VALIDATE_FLOAT);
        $lng = filter_var($_GET['lng'] ?? null, FILTER_VALIDATE_FLOAT);
        if ($lat === false || $lng === false
            || !is_finite((float) $lat) || !is_finite((float) $lng)
            || (float) $lat < -90.0 || (float) $lat > 90.0
            || (float) $lng < -180.0 || (float) $lng > 180.0) {
            reply(422, ['error' => 'invalid_coordinates']);
        }
        $latF = round((float) $lat, 6);
        $lngF = round((float) $lng, 6);
        $coordLabel = sprintf('%.5f, %.5f', $latF, $lngF);

        if (!point_in_coverage($pdo, $latF, $lngF)) {
            reply(200, [
                'in_coverage' => false,
                'latitude' => $latF,
                'longitude' => $lngF,
                'label' => $coordLabel,
                'street' => '',
                'place_name' => '',
                'region_label' => '',
                'display_address' => '',
                'data_version' => env_value('FLEET_GEO_DATA_VERSION', 'unversioned'),
            ]);
        }

        $cityName = '';
        $districtName = '';
        $neighName = '';
        $streetName = '';
        $placeName = '';
        $placeDistM = 999999.0;
        $placeAddr = '';

        try {
            $hasPoly = (bool) $pdo->query("SELECT to_regclass('public.fleet_osm_polygon') IS NOT NULL")->fetchColumn();
            if ($hasPoly) {
                $admStmt = $pdo->prepare(
                    "WITH pt AS (
                        SELECT ST_Transform(ST_SetSRID(ST_MakePoint(?::double precision, ?::double precision), 4326), 3857) AS g
                    )
                    SELECT
                        (SELECT btrim(COALESCE(NULLIF(a.tags->'name:fa',''), a.name))
                         FROM fleet_osm_polygon a, pt
                         WHERE a.way && pt.g AND ST_Covers(a.way, pt.g)
                           AND NULLIF(btrim(COALESCE(NULLIF(a.tags->'name:fa',''), a.name)), '') IS NOT NULL
                           AND (a.tags->'admin_level' = '8' OR a.place IN ('city','town'))
                         ORDER BY CASE WHEN a.place = 'city' THEN 0 WHEN a.tags->'admin_level' = '8' THEN 1 ELSE 2 END,
                                  ST_Area(a.way) ASC
                         LIMIT 1) AS city_name,
                        (SELECT btrim(COALESCE(NULLIF(a.tags->'name:fa',''), a.name))
                         FROM fleet_osm_polygon a, pt
                         WHERE a.way && pt.g AND ST_Covers(a.way, pt.g)
                           AND NULLIF(btrim(COALESCE(NULLIF(a.tags->'name:fa',''), a.name)), '') IS NOT NULL
                           AND (a.tags->'admin_level' = '9' OR a.place = 'district')
                         ORDER BY ST_Area(a.way) ASC
                         LIMIT 1) AS district_name,
                        (SELECT btrim(COALESCE(NULLIF(a.tags->'name:fa',''), a.name))
                         FROM fleet_osm_polygon a, pt
                         WHERE a.way && pt.g AND ST_Covers(a.way, pt.g)
                           AND NULLIF(btrim(COALESCE(NULLIF(a.tags->'name:fa',''), a.name)), '') IS NOT NULL
                           AND (a.tags->'admin_level' IN ('10','11') OR a.place IN ('neighbourhood','suburb','quarter'))
                         ORDER BY CASE WHEN a.tags->'admin_level' = '11' OR a.place = 'neighbourhood' THEN 0 ELSE 1 END,
                                  ST_Area(a.way) ASC
                         LIMIT 1) AS neigh_name"
                );
                $admStmt->execute([$lngF, $latF]);
                $adm = $admStmt->fetch();
                if (is_array($adm)) {
                    $cityName = trim((string) ($adm['city_name'] ?? ''));
                    $districtName = trim((string) ($adm['district_name'] ?? ''));
                    $neighName = trim((string) ($adm['neigh_name'] ?? ''));
                }
            }
        } catch (Throwable) {
        }

        try {
            $hasLine = (bool) $pdo->query("SELECT to_regclass('public.fleet_osm_line') IS NOT NULL")->fetchColumn();
            if ($hasLine) {
                $rdStmt = $pdo->prepare(
                    "WITH pt AS (
                        SELECT ST_SetSRID(ST_MakePoint(?::double precision, ?::double precision), 4326) AS g4326,
                               ST_Transform(ST_SetSRID(ST_MakePoint(?::double precision, ?::double precision), 4326), 3857) AS g3857
                    )
                    SELECT btrim(COALESCE(NULLIF(l.tags->'name:fa',''), l.name)) AS rd_name,
                           ST_Distance(ST_Transform(l.way, 4326)::geography, pt.g4326::geography) AS dist_m
                    FROM fleet_osm_line l, pt
                    WHERE l.highway IS NOT NULL
                      AND NULLIF(btrim(COALESCE(NULLIF(l.tags->'name:fa',''), l.name)), '') IS NOT NULL
                      AND l.way && ST_Expand(pt.g3857, 450)
                    ORDER BY l.way <-> pt.g3857
                    LIMIT 1"
                );
                $rdStmt->execute([$lngF, $latF, $lngF, $latF]);
                $rd = $rdStmt->fetch();
                if (is_array($rd) && (float) ($rd['dist_m'] ?? 9999) <= 350.0) {
                    $streetName = trim((string) ($rd['rd_name'] ?? ''));
                }
            }
        } catch (Throwable) {
        }

        // Nearest strictly-PUBLIC place (NEVER returns private executive home pins!)
        try {
            $plStmt = $pdo->prepare(
                "WITH pt AS (
                    SELECT ST_SetSRID(ST_MakePoint(?::double precision, ?::double precision), 4326) AS g
                )
                SELECT p.label, p.kind, p.display_address,
                       ST_Distance(p.geom::geography, pt.g::geography) AS dist_m
                FROM fleet_geo_places p, pt
                WHERE p.is_active = TRUE
                  AND p.visibility = 'public'
                  AND (p.source_id LIKE 'osm:%' OR p.source_id LIKE 'org:destination:%')
                  AND p.kind <> 'street'
                  AND p.geom && ST_Expand(pt.g, 0.002)
                ORDER BY p.geom <-> pt.g
                LIMIT 1"
            );
            $plStmt->execute([$lngF, $latF]);
            $pl = $plStmt->fetch();
            if (is_array($pl) && (float) ($pl['dist_m'] ?? 9999) <= 120.0) {
                $placeName = trim((string) ($pl['label'] ?? ''));
                $placeDistM = (float) $pl['dist_m'];
                $placeAddr = trim((string) ($pl['display_address'] ?? ''));
            }
        } catch (Throwable) {
        }

        $regionLabel = build_region_label($cityName, $districtName, $neighName);
        if ($placeName !== '' && ($placeDistM <= 55.0 || $streetName === '')) {
            $label = $placeName;
        } elseif ($streetName !== '') {
            $label = $streetName;
        } elseif ($neighName !== '') {
            $label = $neighName;
        } elseif ($districtName !== '') {
            $label = $districtName;
        } elseif ($cityName !== '') {
            $label = $cityName;
        } else {
            $label = $coordLabel;
        }

        $addrParts = [];
        $seenAddr = [];
        foreach ([$regionLabel, ($streetName !== '' && $streetName !== $label) ? $streetName : '', $placeAddr] as $seg) {
            $s = trim((string) $seg);
            if ($s === '') continue;
            $k = normalize_fa_compact($s);
            if ($k === '' || isset($seenAddr[$k])) continue;
            $seenAddr[$k] = true;
            $addrParts[] = $s;
        }
        $displayAddress = implode('، ', $addrParts);

        reply(200, [
            'in_coverage' => true,
            'latitude' => $latF,
            'longitude' => $lngF,
            'label' => mb_substr($label, 0, 190, 'UTF-8'),
            'street' => mb_substr($streetName, 0, 190, 'UTF-8'),
            'place_name' => mb_substr($placeName, 0, 190, 'UTF-8'),
            'region_label' => mb_substr($regionLabel, 0, 240, 'UTF-8'),
            'display_address' => mb_substr($displayAddress, 0, 500, 'UTF-8'),
            'data_version' => env_value('FLEET_GEO_DATA_VERSION', 'unversioned'),
        ]);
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
        $profile = (string) ($input['profile'] ?? 'auto');
        if (!in_array($profile, ['auto', 'bus', 'truck'], true)) reply(422, ['error' => 'invalid_vehicle_profile']);
        $places = resolve_route_stops($pdo, $input);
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
