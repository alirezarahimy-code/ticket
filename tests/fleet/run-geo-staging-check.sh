#!/usr/bin/env bash
set -Eeuo pipefail

# Read-only post-import acceptance check. It never writes to the database.
: "${PGDATABASE:?Set PGDATABASE to a dedicated staging database}"
: "${PGHOST:?Set PGHOST}"
: "${PGUSER:?Set PGUSER}"
: "${PGPORT:=5432}"
[[ "$PGDATABASE" == *_fleet_geo_stage ]] || {
  echo "Refusing check: PGDATABASE must end with _fleet_geo_stage." >&2
  exit 3
}
command -v psql >/dev/null 2>&1 || { echo "psql is required." >&2; exit 2; }

psql -X --set=ON_ERROR_STOP=1 <<'SQL'
DO $fleet_geo_staging_check$
DECLARE
    v_area_km2 DOUBLE PRECISION;
    v_count BIGINT;
    v_table TEXT;
    v_tables TEXT[] := ARRAY[
        'fleet_geo_places',
        'fleet_geo_coverage',
        'fleet_osm_point',
        'fleet_osm_line',
        'fleet_osm_polygon'
    ];
    v_mvt_bytes INTEGER;
BEGIN
    FOREACH v_table IN ARRAY v_tables LOOP
        IF to_regclass('public.' || v_table) IS NULL THEN
            RAISE EXCEPTION 'Required staging table is missing: %', v_table;
        END IF;
    END LOOP;

    SELECT ST_Area(geom::geography) / 1000000.0
      INTO v_area_km2
      FROM fleet_geo_coverage
     WHERE coverage_code = 'tehran-alborz-v1'
       AND is_active = TRUE
       AND ST_IsValid(geom);

    IF v_area_km2 IS NULL OR v_area_km2 < 5000 OR v_area_km2 > 50000 THEN
        RAISE EXCEPTION 'Active Tehran/Alborz coverage is missing, invalid, or implausible (area km2=%).', v_area_km2;
    END IF;

    SELECT count(*) INTO v_count
      FROM fleet_osm_polygon
     WHERE tags->'boundary' = 'administrative'
       AND tags->'admin_level' = '4';
    IF v_count < 1 THEN
        RAISE EXCEPTION 'No admin_level=4 administrative boundary polygons were imported.';
    END IF;

    SELECT count(*) INTO v_count
      FROM fleet_geo_places p
     WHERE p.is_active = TRUE
       AND p.visibility = 'public'
       AND (p.source_id LIKE 'osm:%' OR p.source_id LIKE 'org:destination:%')
       AND NOT EXISTS (
           SELECT 1 FROM fleet_geo_coverage c
            WHERE c.coverage_code = 'tehran-alborz-v1'
              AND c.is_active = TRUE
              AND ST_Covers(c.geom, p.geom)
       );
    IF v_count > 0 THEN
        RAISE EXCEPTION 'There are % public OSM or organization destination places outside active operational coverage.', v_count;
    END IF;

    SELECT count(*) INTO v_count
      FROM fleet_geo_places
     WHERE is_active = TRUE
       AND source_id LIKE 'org:home:%'
       AND visibility = 'public';
    IF v_count > 0 THEN
        RAISE EXCEPTION 'There are % executive home points marked public.', v_count;
    END IF;

    SELECT count(*) INTO v_count
      FROM fleet_geo_places
     WHERE is_active = TRUE
       AND visibility = 'public'
       AND source_id LIKE 'osm:%';
    IF v_count < 1 THEN
        RAISE EXCEPTION 'No public OSM places were imported.';
    END IF;

    WITH center AS (
        SELECT ST_Transform(ST_PointOnSurface(geom), 3857) AS geom
          FROM fleet_geo_coverage
         WHERE coverage_code = 'tehran-alborz-v1'
           AND is_active = TRUE
    ),
    tile AS (
        SELECT
            ST_TileEnvelope(
                6,
                floor((ST_X(center.geom) + 20037508.3427892) / 40075016.6855784 * 64)::integer,
                floor((20037508.3427892 - ST_Y(center.geom)) / 40075016.6855784 * 64)::integer
            ) AS bounds,
            center.geom AS point_geom
          FROM center
    )
    SELECT octet_length(ST_AsMVT(smoke, 'fleet_smoke', 4096, 'geom'))
      INTO v_mvt_bytes
      FROM (
          SELECT ST_AsMVTGeom(tile.point_geom, tile.bounds, 4096, 64, TRUE) AS geom
            FROM tile
      ) AS smoke;
    IF COALESCE(v_mvt_bytes, 0) <= 0 THEN
        RAISE EXCEPTION 'PostGIS MVT smoke test returned an empty tile.';
    END IF;

    RAISE NOTICE 'PASS: coverage area %.1f km2; admin-level-4 polygons %; public OSM places %; MVT bytes %.',
        v_area_km2,
        (SELECT count(*) FROM fleet_osm_polygon WHERE tags->'boundary'='administrative' AND tags->'admin_level'='4'),
        (SELECT count(*) FROM fleet_geo_places WHERE is_active=TRUE AND visibility='public' AND source_id LIKE 'osm:%'),
        v_mvt_bytes;
END;
$fleet_geo_staging_check$;

SELECT PostGIS_Full_Version() AS postgis_version;
SQL
