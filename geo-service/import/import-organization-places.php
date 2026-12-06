<?php
declare(strict_types=1);

/**
 * Import organization-owned destinations and executive home points into PostGIS.
 * CSV columns: geo_ref,label,latitude,longitude,display_address,kind,search_text
 *
 * Usage: php import-organization-places.php /secure/places.csv
 * Credentials are read from FLEET_GEO_PG_* environment variables.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function fail(string $message, int $code = 1): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit($code);
}

$csvPath = $argv[1] ?? '';
if ($csvPath === '' || !is_file($csvPath) || !is_readable($csvPath)) {
    fail('Usage: php import-organization-places.php /path/to/places.csv', 2);
}

$dsn = trim((string) getenv('FLEET_GEO_PG_DSN'));
$user = trim((string) getenv('FLEET_GEO_PG_USER'));
$password = (string) getenv('FLEET_GEO_PG_PASSWORD');
if ($dsn === '' || $user === '' || !extension_loaded('pdo_pgsql')) {
    fail('FLEET_GEO_PG_DSN, FLEET_GEO_PG_USER and PDO_PGSQL are required.', 2);
}
if (preg_match('/(?:^|;)dbname=([^;]+)/', $dsn, $dbMatch) !== 1 || !str_ends_with(trim($dbMatch[1]), '_fleet_geo_stage')) {
    fail('Refusing import: PostgreSQL database name must end with _fleet_geo_stage.', 2);
}

$handle = fopen($csvPath, 'rb');
if ($handle === false) fail('Unable to open CSV.', 2);
$header = fgetcsv($handle, 0, ',', '"', '');
if (!is_array($header)) fail('CSV header is missing.', 2);
$header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
$expected = ['geo_ref', 'label', 'latitude', 'longitude', 'display_address', 'kind', 'search_text'];
if ($header !== $expected) {
    fail('CSV header must be exactly: ' . implode(',', $expected), 2);
}

try {
    $pdo = new PDO($dsn, $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $coverageReady = $pdo->query(
        "SELECT EXISTS (
            SELECT 1 FROM fleet_geo_coverage
            WHERE coverage_code = 'tehran-alborz-v1'
              AND is_active = TRUE
              AND ST_IsValid(geom)
        )"
    )->fetchColumn();
    if (!$coverageReady) {
        throw new RuntimeException('Active Tehran/Alborz coverage is not installed.');
    }
    $coverageCheck = $pdo->prepare(
        "SELECT EXISTS (
            SELECT 1 FROM fleet_geo_coverage
            WHERE coverage_code = 'tehran-alborz-v1'
              AND is_active = TRUE
              AND ST_Covers(geom, ST_SetSRID(ST_MakePoint(?::double precision, ?::double precision), 4326))
        )"
    );

    $stmt = $pdo->prepare(
        "INSERT INTO fleet_geo_places
            (geo_ref, source_id, kind, label, display_address, search_text, geom, is_active, visibility, source_tags, updated_at)
         VALUES
            (?::uuid, ?, ?, ?, ?, ?, ST_SetSRID(ST_MakePoint(?::double precision, ?::double precision), 4326), TRUE, ?, ?::jsonb, now())
         ON CONFLICT (geo_ref) DO UPDATE SET
            source_id = EXCLUDED.source_id,
            visibility = CASE WHEN fleet_geo_places.visibility = 'private' OR EXCLUDED.visibility = 'private' THEN 'private' ELSE 'public' END,
            kind = EXCLUDED.kind,
            label = EXCLUDED.label,
            display_address = EXCLUDED.display_address,
            search_text = EXCLUDED.search_text,
            geom = EXCLUDED.geom,
            is_active = TRUE,
            source_tags = EXCLUDED.source_tags,
            updated_at = now()
         WHERE fleet_geo_places.source_id LIKE 'org:%' OR fleet_geo_places.source_id IS NULL"
    );

    $line = 1;
    $imported = 0;
    $seen = [];
    $pdo->beginTransaction();
    while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
        $line++;
        if ($row === [null] || $row === []) continue;
        if (count($row) !== count($expected)) fail("Invalid column count at CSV line $line.");
        [$ref, $label, $latRaw, $lonRaw, $address, $kind, $search] = array_map(
            static fn ($value): string => trim((string) $value),
            $row
        );
        $ref = strtolower($ref);
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $ref) !== 1) {
            fail("Invalid geo_ref at CSV line $line.");
        }
        if (isset($seen[$ref])) fail("Duplicate geo_ref at CSV line $line.");
        $seen[$ref] = true;
        if ($label === '' || mb_strlen($label, 'UTF-8') > 190) fail("Invalid label at CSV line $line.");
        if (!in_array($kind, ['destination', 'home'], true)) fail("kind must be destination or home at CSV line $line.");
        if (!is_numeric($latRaw) || !is_numeric($lonRaw)) fail("Invalid coordinates at CSV line $line.");
        $lat = (float) $latRaw;
        $lon = (float) $lonRaw;
        if (!is_finite($lat) || !is_finite($lon) || $lat < 24 || $lat > 41 || $lon < 44 || $lon > 64) {
            fail("Coordinates outside supported Iran bounds at CSV line $line.");
        }
        if (mb_strlen($address, 'UTF-8') > 500 || mb_strlen($kind, 'UTF-8') > 40 || mb_strlen($search, 'UTF-8') > 2000) {
            fail("A text field exceeds its maximum length at CSV line $line.");
        }
        $coverageCheck->execute([$lon, $lat]);
        if (!$coverageCheck->fetchColumn()) {
            fail("Coordinates outside the active Tehran/Alborz coverage at CSV line $line.");
        }
        $sourceTags = json_encode(['source' => 'organization_csv', 'purpose' => $kind], JSON_THROW_ON_ERROR);
        $visibility = $kind === 'home' ? 'private' : 'public';
        $stmt->execute([
            $ref,
            'org:' . $kind . ':' . $ref,
            $kind !== '' ? $kind : 'organization',
            $label,
            $address,
            trim($label . ' ' . $search),
            $lon,
            $lat,
            $visibility,
            $sourceTags,
        ]);
        $imported++;
    }
    $pdo->commit();
    fclose($handle);
    fwrite(STDOUT, "Imported or updated $imported organization places.\n");
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    fclose($handle);
    fail('Import failed: ' . get_class($e) . '. No database credentials or row values were printed.');
}
