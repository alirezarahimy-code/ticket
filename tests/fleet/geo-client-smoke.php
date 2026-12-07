<?php
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__, 2));

$testConfig = [
    'fleet_geo' => [
        'enabled' => true,
        'base_url' => 'https://fleet-geo.test',
        'hmac_secret' => str_repeat('k', 64),
        'connect_timeout' => 2,
        'timeout' => 8,
    ],
];

function cfg(string $path, mixed $default = null): mixed
{
    global $testConfig;
    $value = $testConfig;
    foreach (explode('.', $path) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) return $default;
        $value = $value[$part];
    }
    return $value;
}

require_once APP_ROOT . '/modules/fleet/FleetGeoClient.php';

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException('FAIL: ' . $message);
    echo "PASS: " . $message . PHP_EOL;
}

$valid = '550e8400-e29b-41d4-a716-446655440000';
$refs = fleet_geo_validate_refs([$valid]);
check($refs === [$valid], 'valid geo_ref is normalized and accepted');

$repeated = fleet_geo_validate_refs([$valid, $valid]);
check(count($repeated) === 2, 'repeated geo_ref values remain valid for return routes and revisited stops');

$rejected = false;
try { fleet_geo_validate_refs(['not-a-uuid']); } catch (RuntimeException) { $rejected = true; }
check($rejected, 'malformed geo_ref values are rejected');

$rejected = false;
try { fleet_geo_validate_refs([]); } catch (RuntimeException) { $rejected = true; }
check($rejected, 'empty geo_ref lists are rejected');

$rejected = false;
try { fleet_geo_search(str_repeat('x', 161)); } catch (RuntimeException) { $rejected = true; }
check($rejected, 'overlong search terms are rejected before network access');

$rejected = false;
try { fleet_geo_route_vehicle([$valid], 'walking'); } catch (RuntimeException) { $rejected = true; }
check($rejected, 'unsupported route profiles are rejected');

$rejected = false;
try { fleet_geo_route_vehicle([$valid], 'auto'); } catch (RuntimeException) { $rejected = true; }
check($rejected, 'routes with fewer than two points are rejected');

$rejected = false;
try { fleet_geo_tile(19, 0, 0); } catch (RuntimeException) { $rejected = true; }
check($rejected, 'tiles above zoom 18 are rejected before network access');

$rejected = false;
try { fleet_geo_tile(2, 4, 0); } catch (RuntimeException) { $rejected = true; }
check($rejected, 'tile x outside the zoom matrix is rejected');

$rejected = false;
try { fleet_geo_tile(2, 0, 4); } catch (RuntimeException) { $rejected = true; }
check($rejected, 'tile y outside the zoom matrix is rejected');

$tileHeaders = fleet_geo_signed_headers('GET', '/internal/fleet/v1/tiles/12/2200/1500.pbf', '', 'application/vnd.mapbox-vector-tile');
check(in_array('Accept: application/vnd.mapbox-vector-tile', $tileHeaders, true), 'MVT requests use the vector tile accept header');

$originalBase = $testConfig['fleet_geo']['base_url'];
$testConfig['fleet_geo']['base_url'] = 'http://fleet-geo.test';
$rejected = false;
try { fleet_geo_base_url(); } catch (RuntimeException) { $rejected = true; }
check($rejected, 'non-HTTPS Geo service URLs are rejected');
$testConfig['fleet_geo']['base_url'] = $originalBase;

$headers = fleet_geo_signed_headers('POST', '/internal/fleet/v1/places/resolve', '{"geo_refs":["' . $valid . '"]}');
$map = [];
foreach ($headers as $header) {
    $parts = explode(': ', $header, 2);
    $map[$parts[0]] = $parts[1] ?? '';
}
$canonical = implode("\n", [
    $map['X-Fleet-Timestamp'],
    $map['X-Fleet-Nonce'],
    'POST',
    '/internal/fleet/v1/places/resolve',
    hash('sha256', '{"geo_refs":["' . $valid . '"]}'),
]);
$expected = hash_hmac('sha256', $canonical, str_repeat('k', 64));
check(hash_equals($expected, $map['X-Fleet-Signature']), 'HMAC signature matches the documented canonical request');
check(preg_match('/^[a-f0-9]{32}$/', $map['X-Fleet-Nonce']) === 1, 'nonce contains 128 random bits');

$rejected = false;
try { fleet_geo_reverse(95.0, 51.4); } catch (RuntimeException) { $rejected = true; }
check($rejected, 'fleet_geo_reverse rejects out-of-range latitude before network access');

$rejected = false;
try { fleet_geo_reverse(35.7, 200.0); } catch (RuntimeException) { $rejected = true; }
check($rejected, 'fleet_geo_reverse rejects out-of-range longitude before network access');

$rejected = false;
try { fleet_geo_route_stops([['latitude' => 35.7, 'longitude' => 51.4]], 'auto'); } catch (RuntimeException) { $rejected = true; }
check($rejected, 'fleet_geo_route_stops rejects fewer than two stops');

$rejected = false;
try { fleet_geo_route_stops([['geo_ref' => 'bad-uuid'], ['latitude' => 35.7, 'longitude' => 51.4]], 'auto'); } catch (RuntimeException) { $rejected = true; }
check($rejected, 'fleet_geo_route_stops rejects malformed geo_ref in mixed stops');

$rejected = false;
try { fleet_geo_route_stops([['latitude' => 999.0, 'longitude' => 51.4], ['latitude' => 35.7, 'longitude' => 51.4]], 'auto'); } catch (RuntimeException) { $rejected = true; }
check($rejected, 'fleet_geo_route_stops rejects out-of-range coordinates');

$rejected = false;
try { fleet_geo_route_stops([['latitude' => 35.7, 'longitude' => 51.4], ['latitude' => 35.72, 'longitude' => 51.42]], 'bicycle'); } catch (RuntimeException) { $rejected = true; }
check($rejected, 'fleet_geo_route_stops rejects unsupported vehicle profiles');

$rejected = false;
try { fleet_geo_route_vehicle([$valid, $valid], 'auto', 'scenic'); } catch (RuntimeException) { $rejected = true; }
check($rejected, 'fleet_geo_route_vehicle rejects unsupported route preference');

$rejected = false;
try { fleet_geo_route_stops([['latitude' => 35.7, 'longitude' => 51.4], ['latitude' => 35.72, 'longitude' => 51.42]], 'auto', 'straight_line'); } catch (RuntimeException) { $rejected = true; }
check($rejected, 'fleet_geo_route_stops rejects unsupported route preference');

echo "All Fleet Geo client smoke tests passed." . PHP_EOL;
