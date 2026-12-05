#!/usr/bin/env bash
set -Eeuo pipefail

# Initial/staging import only. Never run this against a live geo database.
# Required: osmium-tool, osm2pgsql, GDAL/ogr2ogr, Python 3 + shapely/pyproj, psql, sha256sum. curl is needed only if the PBF is not pre-staged.
# The boundary polygon is derived from admin_level=4 relations in the same OSM PBF.

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
DATA_DIR="${FLEET_GEO_DATA_DIR:-$SCRIPT_DIR/../data}"
PBF_URL="${FLEET_GEO_PBF_URL:-https://download.geofabrik.de/asia/iran-latest.osm.pbf}"
POLY_FILE="${FLEET_GEO_BOUNDARY_POLY:-$DATA_DIR/tehran-alborz-buffer.poly}"
PBF_FILE="${FLEET_GEO_PBF_FILE:-$DATA_DIR/iran-latest.osm.pbf}"
CLIPPED_FILE="${FLEET_GEO_CLIPPED_PBF:-$DATA_DIR/tehran-alborz.osm.pbf}"
CACHE_MB="${OSM2PGSQL_CACHE_MB:-2048}"
PROCESSES="${OSM2PGSQL_PROCESSES:-4}"

for cmd in osmium osm2pgsql ogr2ogr python3 psql sha256sum; do
  command -v "$cmd" >/dev/null 2>&1 || { echo "Missing required command: $cmd" >&2; exit 2; }
done
: "${PGDATABASE:?Set PGDATABASE to a dedicated staging database}"
: "${PGHOST:?Set PGHOST}"
: "${PGUSER:?Set PGUSER}"
: "${PGPORT:=5432}"
[[ "$PGDATABASE" == *_fleet_geo_stage ]] || { echo "Refusing import: PGDATABASE must end with _fleet_geo_stage." >&2; exit 3; }
mkdir -p "$DATA_DIR"

# Never import into a database which already has this osm2pgsql prefix.
EXISTING="$(psql -XAtqc "SELECT to_regclass('public.fleet_osm_point') IS NOT NULL OR to_regclass('public.fleet_osm_line') IS NOT NULL OR to_regclass('public.fleet_osm_polygon') IS NOT NULL" )"
[[ "$EXISTING" == "f" ]] || { echo "fleet_osm_* tables already exist. Use a fresh staging database for a clean import." >&2; exit 3; }

if [[ ! -s "$PBF_FILE" ]]; then
  command -v curl >/dev/null 2>&1 || { echo "Iran PBF is missing and curl is unavailable; copy a verified PBF to $PBF_FILE or install curl on a connected staging host." >&2; exit 2; }
  TMP="$PBF_FILE.part"
  rm -f "$TMP"
  curl --fail --location --retry 3 --connect-timeout 20 --output "$TMP" "$PBF_URL"
  [[ -s "$TMP" ]] || { echo "Downloaded PBF is empty." >&2; exit 4; }
  mv "$TMP" "$PBF_FILE"
else
  echo "Using pre-staged offline PBF: $PBF_FILE"
fi

sha256sum "$PBF_FILE" | tee "$DATA_DIR/iran-latest.osm.pbf.sha256"
osmium fileinfo --extended "$PBF_FILE" > "$DATA_DIR/iran-pbf-fileinfo.txt"

# Generate a real, versioned province polygon from this exact PBF.
python3 "$SCRIPT_DIR/extract-tehran-alborz-boundary.py" "$PBF_FILE" "$POLY_FILE" --force
[[ -s "$POLY_FILE" && -s "${POLY_FILE}.metadata.json" ]] || { echo "Boundary polygon or provenance metadata is missing." >&2; exit 4; }
sha256sum "$POLY_FILE" | tee "$DATA_DIR/tehran-alborz-boundary.poly.sha256"
GEOJSON_FILE="${POLY_FILE%.poly}.geojson"
[[ -s "$GEOJSON_FILE" ]] || { echo "Boundary GeoJSON is missing: $GEOJSON_FILE" >&2; exit 4; }

# Load the exact buffered polygon into the PostGIS coverage table. The import
# table is staging-only and replaced on each clean staging import.
PG_CONN="PG:dbname=$PGDATABASE host=$PGHOST port=$PGPORT user=$PGUSER"
ogr2ogr -f PostgreSQL "$PG_CONN" "$GEOJSON_FILE" \
  -nln fleet_geo_coverage_import -overwrite -lco GEOMETRY_NAME=geom -nlt PROMOTE_TO_MULTI
psql -X --set=ON_ERROR_STOP=1 <<'SQL'
INSERT INTO fleet_geo_coverage
    (coverage_code, geom, source_pbf_sha256, metadata_json, is_active, updated_at)
SELECT coverage_code,
       ST_Multi(ST_CollectionExtract(ST_MakeValid(geom), 3))::geometry(MultiPolygon, 4326),
       source_pbf_sha256,
       metadata_json::jsonb,
       TRUE,
       now()
FROM fleet_geo_coverage_import
WHERE coverage_code = 'tehran-alborz-v1'
ON CONFLICT (coverage_code) DO UPDATE SET
    geom = EXCLUDED.geom,
    source_pbf_sha256 = EXCLUDED.source_pbf_sha256,
    metadata_json = EXCLUDED.metadata_json,
    is_active = TRUE,
    updated_at = now();
DROP TABLE fleet_geo_coverage_import;
SQL

TMP_CLIPPED="$CLIPPED_FILE.part"
rm -f "$TMP_CLIPPED"
osmium extract --polygon="$POLY_FILE" --strategy=smart -S types=multipolygon,boundary -S tags=boundary=administrative --output="$TMP_CLIPPED" "$PBF_FILE"
[[ -s "$TMP_CLIPPED" ]] || { echo "Clipped PBF is empty." >&2; exit 5; }
mv "$TMP_CLIPPED" "$CLIPPED_FILE"
sha256sum "$CLIPPED_FILE" | tee "$DATA_DIR/tehran-alborz.osm.pbf.sha256"
osmium fileinfo --extended "$CLIPPED_FILE" > "$DATA_DIR/tehran-alborz-pbf-fileinfo.txt"

# .pgpass or another libpq credential mechanism must be configured.
# Use a dedicated empty staging database; do not put DB passwords on this command line.
osm2pgsql \
  --create --slim --hstore-all --output=pgsql \
  --prefix fleet_osm \
  --database "$PGDATABASE" --host "$PGHOST" --port "$PGPORT" --username "$PGUSER" \
  --cache "$CACHE_MB" --number-processes "$PROCESSES" \
  "$CLIPPED_FILE"

psql -X --set=ON_ERROR_STOP=1 --file "$SCRIPT_DIR/../sql/002-import-osm-places.sql"

echo "OSM import completed. PBF checksums and file metadata are in $DATA_DIR."
echo "This imports search places/streets into PostGIS; Valhalla graph generation remains a separate build step."
