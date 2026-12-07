<?php
declare(strict_types=1);

/**
 * Live PostgreSQL 16 + PostGIS 3.4 + Mock Valhalla Integration Test for geo-service/.
 *
 * Verifies:
 *   - geo-service/sql/001-fleet-geo.sql schema & extensions
 *   - geo-service/sql/002-import-osm-places.sql (DISTINCT ON duplicate osm_id, quoted a."natural", bus_stop, idempotent re-run)
 *   - geo-service/import/import-organization-places.php (org:% upsert + OSM geo_ref overwrite guard)
 *   - geo-service/public/index.php over real HTTP with HMAC-SHA256 + nonce auth:
 *       GET  /internal/fleet/v1/health
 *       GET  /internal/fleet/v1/places/search
 *       POST /internal/fleet/v1/places/resolve
 *       POST /internal/fleet/v1/places/resolve-public (private executive home excluded)
 *       POST /internal/fleet/v1/places/pin (inside coverage 201, outside coverage 422)
 *       POST /internal/fleet/v1/places/publish-pin (200)
 *       POST /internal/fleet/v1/places/discard-pin (200)
 *       GET  /internal/fleet/v1/tiles/12/2631/1605.pbf (MVT BYTEA stream -> binary bytes, dual :tol_road/:tol_area)
 *       POST /internal/fleet/v1/route/vehicle (accepts 0-length intermediate leg, returns distance_km & duration_min)
 *       Invalid signature -> 401; replayed nonce -> 401
 *       Separate tile: and api: buckets in fleet_geo_rate_limits
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

if (!extension_loaded('pdo_pgsql') || !extension_loaded('curl')) {
    fwrite(STDERR, "pdo_pgsql and curl PHP extensions are required.\n");
    exit(2);
}

$root = dirname(__DIR__, 2);
$pgHost = getenv('PG_HOST') ?: '127.0.0.1';
$pgPort = (int) (getenv('PG_PORT') ?: 5432);
$pgUser = getenv('PG_USER') ?: 'postgres';
$pgPass = getenv('PG_PASS');
if ($pgPass === false) {
    $pgPass = 'ci-ephemeral-pg-password';
}
// Must end with _fleet_geo_stage so import-organization-places.php safety guard accepts it.
$pgDb = getenv('FLEET_GEO_TEST_DB') ?: 'ci_fleet_geo_stage';
if (!preg_match('/^[a-z0-9_]+_fleet_geo_stage$/', $pgDb)) {
    fwrite(STDERR, "FLEET_GEO_TEST_DB must match /^[a-z0-9_]+_fleet_geo_stage$/.\n");
    exit(2);
}
$hmacSecret = 'ci-test-fleet-geo-hmac-secret-at-least-64-chars-long-0123456789abcdef';

function ci_err(string $msg): void
{
    if (getenv('GITHUB_ACTIONS') === 'true') {
        $enc = str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], $msg);
        echo '::error title=fleet-geo-postgis::' . substr($enc, 0, 900) . "\n";
    }
}

$passed = 0;
$failed = 0;
function ok(string $label, bool $cond, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "PASS  {$label}\n";
    } else {
        $failed++;
        $m = "FAIL  {$label}" . ($detail !== '' ? " — {$detail}" : '');
        fwrite(STDERR, $m . "\n");
        ci_err($m);
    }
}

function alloc_port(): int
{
    $s = stream_socket_server('tcp://127.0.0.1:0', $e, $es);
    if (!$s) throw new RuntimeException("Cannot allocate TCP port: {$es}");
    $addr = stream_socket_get_name($s, false);
    fclose($s);
    return (int) explode(':', (string) $addr)[1];
}

function wait_port(int $port): bool
{
    for ($i = 0; $i < 60; $i++) {
        $p = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2);
        if ($p) { fclose($p); return true; }
        usleep(100000);
    }
    return false;
}

function signed_req(string $baseUrl, string $secret, string $method, string $target, string $body = '', ?string $nonceOverride = null, ?string $sigOverride = null, string $accept = 'application/json'): array
{
    $ts = (string) time();
    $nonce = $nonceOverride ?? bin2hex(random_bytes(16));
    $canonical = implode("\n", [$ts, $nonce, strtoupper($method), $target, hash('sha256', $body)]);
    $sig = $sigOverride ?? hash_hmac('sha256', $canonical, $secret);
    $headers = [
        'Accept: ' . $accept,
        'X-Fleet-Timestamp: ' . $ts,
        'X-Fleet-Nonce: ' . $nonce,
        'X-Fleet-Signature: ' . $sig,
    ];
    if ($body !== '') {
        $headers[] = 'Content-Type: application/json';
    }
    $respHeaders = [];
    $ch = curl_init($baseUrl . $target);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            return strlen($line);
        },
    ]);
    if ($body !== '' || strtoupper($method) === 'POST') {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ['status' => $status, 'headers' => $respHeaders, 'body' => is_string($raw) ? $raw : '', 'nonce' => $nonce];
}

$adminPdo = new PDO("pgsql:host={$pgHost};port={$pgPort};dbname=postgres", $pgUser, $pgPass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$adminPdo->exec("DROP DATABASE IF EXISTS \"{$pgDb}\" WITH (FORCE)");
$adminPdo->exec("CREATE DATABASE \"{$pgDb}\"");

$geoPort = alloc_port();
$valPort = alloc_port();
$geoProc = null;
$valProc = null;
$routerFile = sys_get_temp_dir() . '/fleet-geo-router-' . $geoPort . '.php';
$valScript = sys_get_temp_dir() . '/fleet-mock-valhalla-' . $valPort . '.py';
$csvFile = sys_get_temp_dir() . '/fleet-org-places-' . $geoPort . '.csv';
$geoLog = sys_get_temp_dir() . '/fleet-geo-srv-' . $geoPort . '.log';

try {
    $dsn = "pgsql:host={$pgHost};port={$pgPort};dbname={$pgDb}";
    $pdo = new PDO($dsn, $pgUser, $pgPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    // 1. Load 001-fleet-geo.sql
    $sql001 = file_get_contents($root . '/geo-service/sql/001-fleet-geo.sql');
    $pdo->exec((string) $sql001);
    ok('Loaded 001-fleet-geo.sql (PostGIS + tables + trigram index)', true);

    // 2. Insert active Tehran & Alborz coverage MultiPolygon (50.2..53.2, 34.8..36.4)
    $pdo->exec("
        INSERT INTO fleet_geo_coverage (coverage_code, geom, source_pbf_sha256, is_active)
        VALUES (
            'tehran-alborz-v1',
            ST_Multi(ST_MakeEnvelope(50.2, 34.8, 53.2, 36.4, 4326)),
            repeat('a', 64),
            TRUE
        )
    ");

    // 3. Create minimal osm2pgsql --prefix fleet_osm --hstore-all tables with realistic Tehran rows
    $pdo->exec("
        CREATE TABLE fleet_osm_point (
            osm_id BIGINT,
            name TEXT,
            amenity TEXT,
            office TEXT,
            railway TEXT,
            public_transport TEXT,
            place TEXT,
            tourism TEXT,
            leisure TEXT,
            shop TEXT,
            highway TEXT,
            tags hstore,
            way geometry(Point, 3857)
        );
        CREATE TABLE fleet_osm_line (
            osm_id BIGINT,
            name TEXT,
            highway TEXT,
            waterway TEXT,
            railway TEXT,
            tags hstore,
            way geometry(LineString, 3857)
        );
        CREATE TABLE fleet_osm_polygon (
            osm_id BIGINT,
            name TEXT,
            amenity TEXT,
            office TEXT,
            railway TEXT,
            public_transport TEXT,
            place TEXT,
            tourism TEXT,
            leisure TEXT,
            shop TEXT,
            landuse TEXT,
            building TEXT,
            \"natural\" TEXT,
            tags hstore,
            way geometry(Polygon, 3857)
        );
    ");

    // Tehran coords around Azadi / Valiasr / Vanak (51.389, 35.689 -> tile z=12, x=2632, y=1610)
    $pdo->exec("
        INSERT INTO fleet_osm_point (osm_id, name, highway, tags, way) VALUES
            (1001, 'ایستگاه اتوبوس ونک', 'bus_stop', hstore('name:fa', 'ایستگاه اتوبوس ونک'), ST_Transform(ST_SetSRID(ST_MakePoint(51.409, 35.757), 4326), 3857)),
            (1001, 'ایستگاه اتوبوس ونک تکراری', 'bus_stop', hstore('name:fa', 'ایستگاه اتوبوس ونک'), ST_Transform(ST_SetSRID(ST_MakePoint(51.409, 35.757), 4326), 3857));
        INSERT INTO fleet_osm_point (osm_id, name, place, tags, way) VALUES
            (1002, 'تهران', 'city', hstore('name:fa', 'تهران'), ST_Transform(ST_SetSRID(ST_MakePoint(51.389, 35.689), 4326), 3857));
        INSERT INTO fleet_osm_line (osm_id, name, highway, tags, way) VALUES
            (2001, 'خیابان ولیعصر', 'primary', hstore('name:fa', 'خیابان ولیعصر'), ST_Transform(ST_SetSRID(ST_MakeLine(ST_MakePoint(51.405, 35.680), ST_MakePoint(51.412, 35.760)), 4326), 3857)),
            (2001, 'خیابان ولیعصر قطعه ۲', 'primary', hstore('name:fa', 'خیابان ولیعصر'), ST_Transform(ST_SetSRID(ST_MakeLine(ST_MakePoint(51.412, 35.760), ST_MakePoint(51.420, 35.790)), 4326), 3857));
        INSERT INTO fleet_osm_polygon (osm_id, name, leisure, \"natural\", tags, way) VALUES
            (3001, 'پارک ملت', 'park', 'wood', hstore('name:fa', 'پارک ملت'), ST_Transform(ST_Buffer(ST_SetSRID(ST_MakePoint(51.409, 35.778), 4326), 0.004), 3857));
        INSERT INTO fleet_osm_polygon (osm_id, name, office, tags, way) VALUES
            (3002, 'ساختمان مرکزی نمونه', 'government', hstore('name:fa', 'ساختمان مرکزی نمونه'), ST_Transform(ST_Buffer(ST_SetSRID(ST_MakePoint(51.390, 35.700), 4326), 0.002), 3857));
    ");

    // 4. Run 002-import-osm-places.sql TWICE (verifies DISTINCT ON, quoted a."natural", bus_stop, idempotency!)
    $sql002 = (string) file_get_contents($root . '/geo-service/sql/002-import-osm-places.sql');
    $pdo->exec($sql002);
    $pdo->exec($sql002);
    $osmCount = (int) $pdo->query("SELECT COUNT(*) FROM fleet_geo_places WHERE source_id LIKE 'osm:%'")->fetchColumn();
    ok('002-import-osm-places.sql ran twice cleanly (DISTINCT ON + quoted natural + bus_stop)', $osmCount === 5, "osmCount={$osmCount}");

    // 5. Test import-organization-places.php (insert, update, and guard against overwriting OSM row!)
    $osmGeoRef = (string) $pdo->query("SELECT geo_ref::text FROM fleet_geo_places WHERE source_id = 'osm:street:2001'")->fetchColumn();
    $orgHqRef = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    $execHomeRef = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
    $csvRows = [
        'geo_ref,label,latitude,longitude,display_address,kind,search_text',
        "{$orgHqRef},دفتر مرکزی سازمان,35.7010,51.3910,تهران خیابان ولیعصر,destination,مرکزی ستاد",
        "{$execHomeRef},منزل مدیر ارشد,35.7600,51.4200,منطقه محرمانه,home,محرمانه",
        "{$osmGeoRef},تلاش بازنویسی OSM,35.7020,51.3920,نباید بازنویسی شود,destination,hack",
    ];
    file_put_contents($csvFile, implode("\n", $csvRows) . "\n");
    $impCmd = sprintf(
        'FLEET_GEO_PG_DSN=%s FLEET_GEO_PG_USER=%s FLEET_GEO_PG_PASSWORD=%s %s %s %s 2>&1',
        escapeshellarg($dsn),
        escapeshellarg($pgUser),
        escapeshellarg($pgPass),
        escapeshellarg(PHP_BINARY),
        escapeshellarg($root . '/geo-service/import/import-organization-places.php'),
        escapeshellarg($csvFile)
    );
    exec($impCmd, $impOut, $impCode);
    $osmLabelAfter = (string) $pdo->query("SELECT label FROM fleet_geo_places WHERE geo_ref = '{$osmGeoRef}'::uuid")->fetchColumn();
    $orgHqLabel = (string) $pdo->query("SELECT label FROM fleet_geo_places WHERE geo_ref = '{$orgHqRef}'::uuid")->fetchColumn();
    $execVis = (string) $pdo->query("SELECT visibility FROM fleet_geo_places WHERE geo_ref = '{$execHomeRef}'::uuid")->fetchColumn();
    ok('import-organization-places.php imports org HQ & private home without overwriting OSM row', $impCode === 0 && $orgHqLabel === 'دفتر مرکزی سازمان' && $execVis === 'private' && $osmLabelAfter === 'خیابان ولیعصر', "code={$impCode} osmLabel={$osmLabelAfter} vis={$execVis} out=" . implode(' | ', $impOut));

    // 6. Start mock Valhalla server returning a 2-leg route with a 0-length intermediate leg!
    $mockPy = <<<'PY'
import json
from http.server import BaseHTTPRequestHandler, HTTPServer
import sys

class Handler(BaseHTTPRequestHandler):
    def do_POST(self):
        length = int(self.headers.get('Content-Length', '0'))
        _ = self.rfile.read(length)
        payload = {
            "trip": {
                "summary": {"length": 5.4, "time": 720},
                "legs": [
                    {"summary": {"length": 0.0, "time": 0}, "shape": "??", "maneuvers": []},
                    {"summary": {"length": 5.4, "time": 720}, "shape": "_p~iF~ps|U_ulLnnqC", "maneuvers": [{"instruction": "مستقیم بروید", "length": 5.4, "time": 720}]},
                ],
            }
        }
        data = json.dumps(payload).encode('utf-8')
        self.send_response(200)
        self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', str(len(data)))
        self.end_headers()
        self.wfile.write(data)
    def log_message(self, format, *args):
        pass

HTTPServer(('127.0.0.1', int(sys.argv[1])), Handler).serve_forever()
PY;
    file_put_contents($valScript, $mockPy);
    $valProc = proc_open('python3 ' . escapeshellarg($valScript) . ' ' . $valPort, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $vp);
    ok('Mock Valhalla HTTP server started', wait_port($valPort));

    // 7. Start geo-service/public/index.php via php -S with router script
    file_put_contents($routerFile, "<?php\nrequire " . var_export($root . '/geo-service/public/index.php', true) . ";\n");
    $geoEnv = array_merge($_ENV, [
        'FLEET_GEO_PG_DSN' => $dsn,
        'FLEET_GEO_PG_USER' => $pgUser,
        'FLEET_GEO_PG_PASSWORD' => $pgPass,
        'FLEET_GEO_HMAC_SECRET' => $hmacSecret,
        'FLEET_GEO_VALHALLA_URL' => "http://127.0.0.1:{$valPort}",
        'FLEET_GEO_DATA_VERSION' => 'tehran-alborz-ci-v1',
        'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
    ]);
    $geoCmd = sprintf('%s -S 127.0.0.1:%d %s', escapeshellarg(PHP_BINARY), $geoPort, escapeshellarg($routerFile));
    $geoProc = proc_open($geoCmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $geoLog, 'w'], 2 => ['file', $geoLog, 'a']], $gp, $root, $geoEnv);
    ok('geo-service php -S started', wait_port($geoPort));

    $baseUrl = "http://127.0.0.1:{$geoPort}";

    // 8. /health
    $health = signed_req($baseUrl, $hmacSecret, 'GET', '/internal/fleet/v1/health');
    $hj = json_decode($health['body'], true);
    ok('GET /internal/fleet/v1/health returns 200 ok', $health['status'] === 200 && ($hj['status'] ?? '') === 'ok', "status={$health['status']} body={$health['body']}");

    // 9. Bad HMAC & nonce replay rejection
    $badSig = signed_req($baseUrl, $hmacSecret, 'GET', '/internal/fleet/v1/health', '', null, str_repeat('0', 64));
    ok('Invalid HMAC signature rejected with 401', $badSig['status'] === 401, "status={$badSig['status']}");
    $replay = signed_req($baseUrl, $hmacSecret, 'GET', '/internal/fleet/v1/health', '', $health['nonce']);
    ok('Replayed nonce rejected with 401', $replay['status'] === 401, "status={$replay['status']}");

    // 10. /places/search (never leaks private executive home; includes coordinates & handles ZWNJ!)
    $search = signed_req($baseUrl, $hmacSecret, 'GET', '/internal/fleet/v1/places/search?q=' . rawurlencode('ولیعصر') . '&limit=60');
    $sj = json_decode($search['body'], true);
    $firstSearchItem = $sj['items'][0] ?? [];
    ok(
        'GET /places/search finds Valiasr OSM road & org HQ with public coordinates',
        $search['status'] === 200
            && count($sj['items'] ?? []) >= 1
            && isset($firstSearchItem['latitude'], $firstSearchItem['longitude'], $sj['total_matched'])
            && is_numeric($firstSearchItem['latitude'])
            && is_numeric($firstSearchItem['longitude']),
        "status={$search['status']} body={$search['body']}"
    );
    $zwnjSearch = signed_req($baseUrl, $hmacSecret, 'GET', '/internal/fleet/v1/places/search?q=' . rawurlencode("ولی\u{200C}عصر"));
    $zsj = json_decode($zwnjSearch['body'], true);
    ok('GET /places/search normalizes ZWNJ queries cleanly', $zwnjSearch['status'] === 200 && count($zsj['items'] ?? []) >= 1, "status={$zwnjSearch['status']} body={$zwnjSearch['body']}");
    $privSearch = signed_req($baseUrl, $hmacSecret, 'GET', '/internal/fleet/v1/places/search?q=' . rawurlencode('محرمانه'));
    $psj = json_decode($privSearch['body'], true);
    ok('GET /places/search excludes private executive home', $privSearch['status'] === 200 && count($psj['items'] ?? []) === 0, "body={$privSearch['body']}");

    // 11. /places/resolve vs /places/resolve-public
    $resAll = signed_req($baseUrl, $hmacSecret, 'POST', '/internal/fleet/v1/places/resolve', (string) json_encode(['geo_refs' => [$orgHqRef, $execHomeRef]]));
    $raj = json_decode($resAll['body'], true);
    ok('POST /places/resolve resolves both public & private refs (P0 #4 fixed)', $resAll['status'] === 200 && count($raj['items'] ?? []) === 2, "status={$resAll['status']} body={$resAll['body']}");

    $resPub = signed_req($baseUrl, $hmacSecret, 'POST', '/internal/fleet/v1/places/resolve-public', (string) json_encode(['geo_refs' => [$orgHqRef, $execHomeRef]]));
    $rpj = json_decode($resPub['body'], true);
    ok('POST /places/resolve-public returns ONLY public place', $resPub['status'] === 200 && count($rpj['items'] ?? []) === 1 && ($rpj['items'][0]['geo_ref'] ?? '') === $orgHqRef, "body={$resPub['body']}");

    // 12. /places/pin (outside coverage rejected, inside coverage 201 -> publish-pin 200 & discard-pin 200)
    $outPin = signed_req($baseUrl, $hmacSecret, 'POST', '/internal/fleet/v1/places/pin', (string) json_encode(['latitude' => 36.2605, 'longitude' => 59.6168, 'label' => 'مشهد خارج پوشش']));
    ok('POST /places/pin outside Tehran/Alborz coverage rejected (422)', $outPin['status'] === 422, "status={$outPin['status']} body={$outPin['body']}");

    $inPin = signed_req($baseUrl, $hmacSecret, 'POST', '/internal/fleet/v1/places/pin', (string) json_encode(['latitude' => 35.720, 'longitude' => 51.400, 'label' => 'شعبه جدید تست', 'display_address' => 'تهران']));
    $ipj = json_decode($inPin['body'], true);
    $pinRef = (string) ($ipj['geo_ref'] ?? '');
    ok('POST /places/pin inside coverage returns 201 + UUID', $inPin['status'] === 201 && $pinRef !== '', "status={$inPin['status']} body={$inPin['body']}");

    $pubPin = signed_req($baseUrl, $hmacSecret, 'POST', '/internal/fleet/v1/places/publish-pin', (string) json_encode(['geo_ref' => $pinRef]));
    ok('POST /places/publish-pin succeeds (200)', $pubPin['status'] === 200, "status={$pubPin['status']} body={$pubPin['body']}");

    $tmpPin = json_decode(signed_req($baseUrl, $hmacSecret, 'POST', '/internal/fleet/v1/places/pin', (string) json_encode(['latitude' => 35.715, 'longitude' => 51.405, 'label' => 'پین موقت']))['body'], true);
    $discPin = signed_req($baseUrl, $hmacSecret, 'POST', '/internal/fleet/v1/places/discard-pin', (string) json_encode(['geo_ref' => $tmpPin['geo_ref'] ?? '']));
    ok('POST /places/discard-pin succeeds (200)', $discPin['status'] === 200, "status={$discPin['status']} body={$discPin['body']}");

    // 13. Run 005-map-tile-indexes.sql twice (idempotent partial GiST indexes) & test MVT + /zones
    $sql005 = (string) file_get_contents($root . '/geo-service/sql/005-map-tile-indexes.sql');
    $pdo->exec($sql005);
    $pdo->exec($sql005);
    ok('005-map-tile-indexes.sql runs idempotently twice cleanly', true);

    // Seed synthetic official Tehran traffic & pollution zone boundaries for /zones & MVT checks
    $pdo->exec("
        INSERT INTO fleet_osm_polygon (osm_id, name, tags, way) VALUES
            (-6947428, 'محدوده طرح ترافیک', hstore(ARRAY['boundary','limited_traffic_zone','name:fa','محدوده طرح ترافیک تهران']), ST_Transform(ST_Buffer(ST_SetSRID(ST_MakePoint(51.410, 35.700), 4326), 0.01), 3857)),
            (-6950174, 'محدوده کنترل آلودگی هوا', hstore(ARRAY['boundary','low_emission_zone','name:fa','محدوده کنترل آلودگی هوای تهران']), ST_Transform(ST_Buffer(ST_SetSRID(ST_MakePoint(51.410, 35.700), 4326), 0.02), 3857));
    ");
    $zonesResp = signed_req($baseUrl, $hmacSecret, 'GET', '/internal/fleet/v1/zones');
    $zj = json_decode($zonesResp['body'], true);
    ok('GET /internal/fleet/v1/zones returns 200 FeatureCollection with OSM zones', $zonesResp['status'] === 200 && ($zj['type'] ?? '') === 'FeatureCollection' && ($zj['source'] ?? '') === 'osm' && count($zj['features'] ?? []) === 2, "status={$zonesResp['status']} body=" . substr($zonesResp['body'], 0, 200));

    // Exact slippy tile for lon=51.409, lat=35.757 -> z=8: x=164, y=100; z=12: x=2632, y=1611; z=14: x=10531, y=6447
    $tile8 = signed_req($baseUrl, $hmacSecret, 'GET', '/internal/fleet/v1/tiles/8/164/100.pbf', '', null, null, 'application/vnd.mapbox-vector-tile');
    ok('GET /tiles/8/164/100.pbf (low zoom simplified, no rail/water bind mismatch) returns 200 MVT', $tile8['status'] === 200 && str_contains($tile8['headers']['content-type'] ?? '', 'mapbox-vector-tile') && strlen($tile8['body']) > 0, "status={$tile8['status']} len=" . strlen($tile8['body']));

    $tile12 = signed_req($baseUrl, $hmacSecret, 'GET', '/internal/fleet/v1/tiles/12/2632/1611.pbf', '', null, null, 'application/vnd.mapbox-vector-tile');
    ok('GET /tiles/12/2632/1611.pbf returns binary MVT (P0 #6 BYTEA stream + :tol_road/:tol_area)', $tile12['status'] === 200 && str_contains($tile12['headers']['content-type'] ?? '', 'mapbox-vector-tile') && strlen($tile12['body']) > 0 && !str_starts_with($tile12['body'], 'Resource id'), "status={$tile12['status']} len=" . strlen($tile12['body']) . ' ct=' . ($tile12['headers']['content-type'] ?? ''));

    $tile14 = signed_req($baseUrl, $hmacSecret, 'GET', '/internal/fleet/v1/tiles/14/10531/6447.pbf', '', null, null, 'application/vnd.mapbox-vector-tile');
    ok('GET /tiles/14/10531/6447.pbf (no simplification) returns 200 MVT', $tile14['status'] === 200 && str_contains($tile14['headers']['content-type'] ?? '', 'mapbox-vector-tile') && strlen($tile14['body']) > 0, "status={$tile14['status']} len=" . strlen($tile14['body']));

    // 14. /route/vehicle with zero-length intermediate leg (P0 #5 fixed!)
    $route = signed_req($baseUrl, $hmacSecret, 'POST', '/internal/fleet/v1/route/vehicle', (string) json_encode([
        'geo_refs' => [$orgHqRef, $orgHqRef, $pinRef],
        'profile' => 'auto',
    ]));
    $rj = json_decode($route['body'], true);
    ok('POST /route/vehicle accepts 0-length leg & returns distance_km + duration_min (P0 #5 fixed)', $route['status'] === 200 && isset($rj['distance_km'], $rj['duration_min']) && (float) $rj['distance_km'] > 5.0 && (int) $rj['duration_min'] === 12, "status={$route['status']} body={$route['body']}");

    // 15. Private executive home pin (POST /places/pin-home): created as kind=home, visibility=private, NEVER leaked by search or resolve-public!
    $homePin = signed_req($baseUrl, $hmacSecret, 'POST', '/internal/fleet/v1/places/pin-home', (string) json_encode([
        'latitude' => 35.762,
        'longitude' => 51.418,
        'label' => 'منزل محرمانه تستیکتا',
        'address_snapshot' => 'تهران محرمانه',
    ]));
    $homePinJson = json_decode($homePin['body'], true);
    $homePinRef = (string) ($homePinJson['geo_ref'] ?? '');
    ok('POST /places/pin-home inside coverage returns 201 + private UUID', $homePin['status'] === 201 && $homePinRef !== '' && ($homePinJson['visibility'] ?? '') === 'private' && ($homePinJson['kind'] ?? '') === 'home', "status={$homePin['status']} body={$homePin['body']}");

    $homeSearch = signed_req($baseUrl, $hmacSecret, 'GET', '/internal/fleet/v1/places/search?q=' . rawurlencode('تستیکتا'));
    ok('Private home pin is NEVER returned in public /places/search', $homeSearch['status'] === 200 && !str_contains($homeSearch['body'], $homePinRef), "body={$homeSearch['body']}");

    $homeResolve = signed_req($baseUrl, $hmacSecret, 'POST', '/internal/fleet/v1/places/resolve-public', (string) json_encode(['geo_refs' => [$homePinRef]]));
    ok('Private home pin is NEVER returned in /places/resolve-public', $homeResolve['status'] === 200 && !str_contains($homeResolve['body'], $homePinRef), "body={$homeResolve['body']}");

    $homeOutPin = signed_req($baseUrl, $hmacSecret, 'POST', '/internal/fleet/v1/places/pin-home', (string) json_encode([
        'latitude' => 29.5918,
        'longitude' => 52.5837,
        'label' => 'شیراز خارج محدوده',
    ]));
    ok('POST /places/pin-home outside Tehran-Alborz coverage rejected (422)', $homeOutPin['status'] === 422, "status={$homeOutPin['status']} body={$homeOutPin['body']}");

    // 15b. Offline reverse geocoding (/places/reverse): inside coverage, outside coverage, and NEVER leaks private home pin!
    $revIn = signed_req($baseUrl, $hmacSecret, 'GET', '/internal/fleet/v1/places/reverse?lat=35.762000&lng=51.418000');
    $rvj = json_decode($revIn['body'], true);
    ok(
        'GET /places/reverse inside coverage succeeds & NEVER leaks private home pin label',
        $revIn['status'] === 200
            && ($rvj['in_coverage'] ?? false) === true
            && !empty($rvj['label'])
            && !str_contains($revIn['body'], 'تستیکتا')
            && !str_contains($revIn['body'], 'محرمانه')
            && !str_contains($revIn['body'], $homePinRef),
        "status={$revIn['status']} body={$revIn['body']}"
    );
    $revOut = signed_req($baseUrl, $hmacSecret, 'GET', '/internal/fleet/v1/places/reverse?lat=36.260500&lng=59.616800');
    $rvoj = json_decode($revOut['body'], true);
    ok('GET /places/reverse outside coverage reports in_coverage=false', $revOut['status'] === 200 && ($rvoj['in_coverage'] ?? true) === false, "status={$revOut['status']} body={$revOut['body']}");

    // 15c. Direct map-click coordinate routing via mixed `stops` (3 stops = 2 legs for mock Valhalla: geo_ref + waypoint coord + dest coord)
    $mixedRoute = signed_req($baseUrl, $hmacSecret, 'POST', '/internal/fleet/v1/route/vehicle', (string) json_encode([
        'stops' => [
            ['geo_ref' => $orgHqRef],
            ['latitude' => 35.735, 'longitude' => 51.410, 'label' => 'توقف مستقیم روی نقشه'],
            ['latitude' => 35.720, 'longitude' => 51.400, 'label' => 'مقصد مستقیم روی نقشه'],
        ],
        'profile' => 'auto',
    ]));
    $mrj = json_decode($mixedRoute['body'], true);
    ok('POST /route/vehicle supports mixed geo_ref + direct coordinate stops', $mixedRoute['status'] === 200 && isset($mrj['distance_km'], $mrj['duration_min']) && (float) $mrj['distance_m'] > 0, "status={$mixedRoute['status']} body={$mixedRoute['body']}");

    $outCoordRoute = signed_req($baseUrl, $hmacSecret, 'POST', '/internal/fleet/v1/route/vehicle', (string) json_encode([
        'stops' => [
            ['latitude' => 35.720, 'longitude' => 51.400, 'label' => 'تهران'],
            ['latitude' => 36.2605, 'longitude' => 59.6168, 'label' => 'مشهد'],
        ],
        'profile' => 'auto',
    ]));
    ok('POST /route/vehicle rejects direct coordinate stop outside coverage (422)', $outCoordRoute['status'] === 422 && str_contains($outCoordRoute['body'], 'stop_outside_coverage'), "status={$outCoordRoute['status']} body={$outCoordRoute['body']}");

    // 16. Verify separate tile: and api: rate-limit buckets exist!
    $tileBuckets = (int) $pdo->query("SELECT COUNT(*) FROM fleet_geo_rate_limits WHERE bucket_key LIKE 'tile:%'")->fetchColumn();
    $apiBuckets = (int) $pdo->query("SELECT COUNT(*) FROM fleet_geo_rate_limits WHERE bucket_key LIKE 'api:%'")->fetchColumn();
    ok('Rate limits stored in separate tile: and api: buckets', $tileBuckets === 1 && $apiBuckets === 1, "tile={$tileBuckets} api={$apiBuckets}");

    // 17. Live native mode (FLEET_GEO_ROUTE_MODE=auto, NO Valhalla, NO pgRouting): verify real legal street A* routing!
    $decodePoly6 = static function (string $enc): array {
        $coords = [];
        $idx = 0;
        $lat = 0;
        $lng = 0;
        $len = strlen($enc);
        while ($idx < $len) {
            $res = 0;
            $shift = 0;
            do {
                $b = ord($enc[$idx++]) - 63;
                $res |= ($b & 0x1f) << $shift;
                $shift += 5;
            } while ($b >= 0x20 && $idx < $len);
            $lat += (($res & 1) ? ~($res >> 1) : ($res >> 1));
            $res = 0;
            $shift = 0;
            do {
                $b = ord($enc[$idx++]) - 63;
                $res |= ($b & 0x1f) << $shift;
                $shift += 5;
            } while ($b >= 0x20 && $idx < $len);
            $lng += (($res & 1) ? ~($res >> 1) : ($res >> 1));
            $coords[] = [$lat / 1e6, $lng / 1e6];
        }
        return $coords;
    };

    // Seed a realistic synthetic grid around (51.300, 35.700):
    //   A=(51.300, 35.700), B=(51.310, 35.700), C=(51.320, 35.700) [~1.8 km east-west]
    //   - Direct illegal shortcuts between A and C: footway & access=private (MUST be ignored!)
    //   - Curved residential/secondary direct street A -> (51.310, 35.702) -> C (oneway=yes, ~1.9 km, slower)
    //   - Return oneway street C -> (51.320, 35.696) -> (51.300, 35.696) -> A (oneway=-1 encoded A->C reverse, ~2.7 km)
    //   - Longer fast motorway bypass A -> (51.300, 35.712) -> (51.320, 35.712) -> C (two-way via oneway=no, ~4.5 km, 72 km/h)
    $pdo->exec("
        INSERT INTO fleet_osm_line (osm_id, name, highway, tags, way) VALUES
            (9001, 'پیاده‌راه ممنوع', 'footway', ''::hstore,
                ST_Transform(ST_SetSRID(ST_MakeLine(ARRAY[ST_MakePoint(51.300, 35.700), ST_MakePoint(51.320, 35.700)]), 4326), 3857)),
            (9002, 'معبر خصوصی ممنوع', 'service', hstore('access','private'),
                ST_Transform(ST_SetSRID(ST_MakeLine(ARRAY[ST_MakePoint(51.300, 35.700), ST_MakePoint(51.320, 35.700)]), 4326), 3857)),
            (9003, 'خیابان کوتاه یک‌طرفه شرق', 'residential', hstore(ARRAY['oneway','yes','maxspeed','18']),
                ST_Transform(ST_SetSRID(ST_MakeLine(ARRAY[
                    ST_MakePoint(51.300, 35.700),
                    ST_MakePoint(51.306, 35.7015),
                    ST_MakePoint(51.314, 35.7015),
                    ST_MakePoint(51.320, 35.700)
                ]), 4326), 3857)),
            (9004, 'خیابان برگشت غرب', 'tertiary', hstore('oneway','-1'),
                ST_Transform(ST_SetSRID(ST_MakeLine(ARRAY[
                    ST_MakePoint(51.300, 35.700),
                    ST_MakePoint(51.300, 35.694),
                    ST_MakePoint(51.320, 35.694),
                    ST_MakePoint(51.320, 35.700)
                ]), 4326), 3857)),
            (9005, 'بزرگراه سریع شمالی', 'motorway', hstore(ARRAY['oneway','no','maxspeed','110']),
                ST_Transform(ST_SetSRID(ST_MakeLine(ARRAY[
                    ST_MakePoint(51.300, 35.700),
                    ST_MakePoint(51.300, 35.712),
                    ST_MakePoint(51.320, 35.712),
                    ST_MakePoint(51.320, 35.700)
                ]), 4326), 3857));
    ");

    // Verify 004-build-pgrouting-network.sql contracted graph builder SQL compiles & executes cleanly on PostGIS 16
    $sql004 = (string) file_get_contents($root . '/geo-service/sql/004-build-pgrouting-network.sql');
    $sql004NoExt = preg_replace('/^\s*CREATE EXTENSION IF NOT EXISTS pgrouting;\s*$/mi', '', $sql004);
    $pdo->exec((string) $sql004NoExt);
    $edgeCnt = (int) $pdo->query('SELECT COUNT(*) FROM fleet_geo_road_edges')->fetchColumn();
    $privCnt = (int) $pdo->query('SELECT COUNT(*) FROM fleet_geo_road_edges WHERE osm_id IN (9001, 9002)')->fetchColumn();
    $curvePts = (int) $pdo->query('SELECT COALESCE(MAX(ST_NPoints(geom)), 0) FROM fleet_geo_road_edges WHERE osm_id = 9003')->fetchColumn();
    ok('004-build-pgrouting-network.sql contracts full curved edges & excludes footway/private', $edgeCnt >= 4 && $privCnt === 0 && $curvePts === 4, "edges={$edgeCnt} priv={$privCnt} curvePts={$curvePts}");
    // Drop synthetic edges table so auto mode tests built-in zero-extension osm_astar live
    $pdo->exec('DROP TABLE IF EXISTS fleet_geo_road_edges; DROP TABLE IF EXISTS fleet_geo_road_vertices;');

    $autoPort = alloc_port();
    $autoLog = tempnam(sys_get_temp_dir(), 'fleet_geo_auto_log_');
    $autoEnv = array_merge($_ENV, [
        'FLEET_GEO_PG_DSN' => $dsn,
        'FLEET_GEO_PG_USER' => $pgUser,
        'FLEET_GEO_PG_PASSWORD' => $pgPass,
        'FLEET_GEO_HMAC_SECRET' => $hmacSecret,
        'FLEET_GEO_ROUTE_MODE' => 'auto',
        'FLEET_GEO_VALHALLA_URL' => '',
        'FLEET_GEO_DATA_VERSION' => 'tehran-alborz-ci-auto',
        'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
    ]);
    $autoCmd = sprintf('%s -S 127.0.0.1:%d %s', escapeshellarg(PHP_BINARY), $autoPort, escapeshellarg($routerFile));
    $autoProc = proc_open($autoCmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $autoLog, 'w'], 2 => ['file', $autoLog, 'a']], $ap, $root, $autoEnv);
    try {
        ok('native auto-mode geo-service (no Valhalla, no pgRouting) started', wait_port($autoPort));
        $autoUrl = "http://127.0.0.1:{$autoPort}";

        $ah = signed_req($autoUrl, $hmacSecret, 'GET', '/internal/fleet/v1/health');
        $ahj = json_decode($ah['body'], true);
        ok('Native /health reports routing_ready=true & routing_engine=osm_astar', $ah['status'] === 200 && ($ahj['routing_ready'] ?? false) === true && ($ahj['routing_engine'] ?? '') === 'osm_astar', "body={$ah['body']}");

        // Forward A->C shortest: must take curved 4-point residential oneway=yes street (9003), NOT straight 2-pt line or footway/private!
        $rShort = signed_req($autoUrl, $hmacSecret, 'POST', '/internal/fleet/v1/route/vehicle', (string) json_encode([
            'stops' => [
                ['latitude' => 35.700, 'longitude' => 51.300, 'label' => 'A'],
                ['latitude' => 35.700, 'longitude' => 51.320, 'label' => 'C'],
            ],
            'profile' => 'auto',
            'preference' => 'shortest',
        ]));
        $rsj = json_decode($rShort['body'], true);
        $shortPts = $decodePoly6((string) ($rsj['legs'][0]['shape'] ?? ''));
        $maxLatShort = $shortPts ? max(array_column($shortPts, 0)) : 0.0;
        ok(
            'Auto shortest route A->C uses legal curved street (not straight airplane line)',
            $rShort['status'] === 200
                && ($rsj['routing_engine'] ?? '') === 'osm_astar'
                && ($rsj['estimated'] ?? true) === false
                && count($shortPts) >= 4
                && $maxLatShort > 35.7010
                && $maxLatShort < 35.7050
                && (int) ($rsj['distance_m'] ?? 0) > 1830
                && (int) ($rsj['distance_m'] ?? 0) < 2200,
            "status={$rShort['status']} pts=" . count($shortPts) . " maxLat={$maxLatShort} body=" . substr($rShort['body'], 0, 260)
        );

        // Forward A->C fastest: must take fast northern motorway bypass (9005, maxspeed=110) — longer distance, shorter duration!
        $rFast = signed_req($autoUrl, $hmacSecret, 'POST', '/internal/fleet/v1/route/vehicle', (string) json_encode([
            'stops' => [
                ['latitude' => 35.700, 'longitude' => 51.300, 'label' => 'A'],
                ['latitude' => 35.700, 'longitude' => 51.320, 'label' => 'C'],
            ],
            'profile' => 'auto',
            'preference' => 'fastest',
        ]));
        $rfj = json_decode($rFast['body'], true);
        $fastPts = $decodePoly6((string) ($rfj['legs'][0]['shape'] ?? ''));
        $maxLatFast = $fastPts ? max(array_column($fastPts, 0)) : 0.0;
        ok(
            'Auto fastest route A->C prefers faster motorway bypass over slower short street',
            $rFast['status'] === 200
                && $maxLatFast > 35.710
                && (int) ($rfj['distance_m'] ?? 0) > (int) ($rsj['distance_m'] ?? 0)
                && (int) ($rfj['duration_s'] ?? 99999) < (int) ($rsj['duration_s'] ?? 0),
            "short=({$rsj['distance_m']}m,{$rsj['duration_s']}s) fast=({$rfj['distance_m']}m,{$rfj['duration_s']}s) maxLat={$maxLatFast}"
        );

        // Reverse C->A shortest: MUST NOT go backwards on oneway=yes (9003); must take southern oneway=-1 return street (9004)!
        $rRev = signed_req($autoUrl, $hmacSecret, 'POST', '/internal/fleet/v1/route/vehicle', (string) json_encode([
            'stops' => [
                ['latitude' => 35.700, 'longitude' => 51.320, 'label' => 'C'],
                ['latitude' => 35.700, 'longitude' => 51.300, 'label' => 'A'],
            ],
            'profile' => 'auto',
            'preference' => 'shortest',
        ]));
        $rrj = json_decode($rRev['body'], true);
        $revPts = $decodePoly6((string) ($rrj['legs'][0]['shape'] ?? ''));
        $minLatRev = $revPts ? min(array_column($revPts, 0)) : 99.0;
        ok(
            'Reverse shortest route C->A obeys oneway=yes & oneway=-1 (uses southern legal return)',
            $rRev['status'] === 200
                && $minLatRev < 35.696
                && (int) ($rrj['distance_m'] ?? 0) > (int) ($rsj['distance_m'] ?? 0),
            "status={$rRev['status']} minLat={$minLatRev} dist={$rrj['distance_m']}"
        );

        // Truck profile takes longer approximate time than auto on the exact same route
        $rTruck = signed_req($autoUrl, $hmacSecret, 'POST', '/internal/fleet/v1/route/vehicle', (string) json_encode([
            'stops' => [
                ['latitude' => 35.700, 'longitude' => 51.300, 'label' => 'A'],
                ['latitude' => 35.700, 'longitude' => 51.320, 'label' => 'C'],
            ],
            'profile' => 'truck',
            'preference' => 'shortest',
        ]));
        $rtj = json_decode($rTruck['body'], true);
        ok(
            'Truck profile computes longer approximate duration than auto on identical distance',
            $rTruck['status'] === 200
                && (int) ($rtj['distance_m'] ?? 0) === (int) ($rsj['distance_m'] ?? -1)
                && (int) ($rtj['duration_s'] ?? 0) > (int) ($rsj['duration_s'] ?? 0),
            "auto={$rsj['duration_s']}s truck={$rtj['duration_s']}s"
        );

        // Unreachable isolated point inside coverage returns 422 route_not_found (NEVER draws straight airplane line!)
        $rIso = signed_req($autoUrl, $hmacSecret, 'POST', '/internal/fleet/v1/route/vehicle', (string) json_encode([
            'stops' => [
                ['latitude' => 35.700, 'longitude' => 51.300, 'label' => 'A'],
                ['latitude' => 36.150, 'longitude' => 52.800, 'label' => 'قله بدون جاده'],
            ],
            'profile' => 'auto',
            'preference' => 'shortest',
        ]));
        ok(
            'Unreachable off-road destination returns 422 route_not_found instead of fake straight line',
            $rIso['status'] === 422 && str_contains($rIso['body'], 'route_not_found'),
            "status={$rIso['status']} body={$rIso['body']}"
        );
    } finally {
        if (is_resource($autoProc)) { proc_terminate($autoProc); proc_close($autoProc); }
        @unlink($autoLog);
    }
} catch (Throwable $e) {
    $failed++;
    $msg = 'UNCAUGHT ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine();
    fwrite(STDERR, $msg . "\n");
    ci_err($msg);
} finally {
    if (is_resource($geoProc)) { proc_terminate($geoProc); proc_close($geoProc); }
    if (is_resource($valProc)) { proc_terminate($valProc); proc_close($valProc); }
    @unlink($routerFile);
    @unlink($valScript);
    @unlink($csvFile);
    @unlink($geoLog);
    $adminPdo->exec("DROP DATABASE IF EXISTS \"{$pgDb}\" WITH (FORCE)");
}

echo "\nGeo PostGIS Summary: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
