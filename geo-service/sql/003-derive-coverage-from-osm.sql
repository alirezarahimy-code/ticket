-- Derive active tehran-alborz-v1 MultiPolygon coverage directly inside PostGIS
-- from osm2pgsql's fleet_osm_polygon table (NO Docker, NO osmium, NO ogr2ogr, NO Python).
--
-- Optional psql setting before running:
--   SET fleet.pbf_sha256 = '<64-hex-sha256>';
--   SET fleet.prune_outside = 'true';   -- default true; deletes non-Tehran/Alborz OSM rows to keep DB small & fast

DO $fleet_derive_coverage$
DECLARE
    v_sha TEXT := COALESCE(NULLIF(btrim(current_setting('fleet.pbf_sha256', true)), ''), repeat('0', 64));
    v_prune TEXT := lower(COALESCE(NULLIF(btrim(current_setting('fleet.prune_outside', true)), ''), 'true'));
    v_union geometry;
    v_area_km2 double precision := 0;
    v_source TEXT := 'osm_admin_level_4';
    v_cov geometry(MultiPolygon, 4326);
    v_cov_3857 geometry;
    v_match_count integer := 0;
BEGIN
    IF length(v_sha) <> 64 OR v_sha !~ '^[0-9a-fA-F]{64}$' THEN
        v_sha := repeat('0', 64);
    END IF;
    v_sha := lower(v_sha);

    IF to_regclass('public.fleet_osm_polygon') IS NULL THEN
        RAISE EXCEPTION 'fleet_osm_polygon does not exist; run osm2pgsql with --prefix fleet_osm first.';
    END IF;

    -- Match Tehran & Alborz province boundaries (admin_level = 4)
    WITH matched AS (
        SELECT ST_MakeValid(ST_Transform(a.way, 4326)) AS g
        FROM fleet_osm_polygon a
        WHERE a.tags->'boundary' = 'administrative'
          AND a.tags->'admin_level' = '4'
          AND (
              fleet_geo_normalize_fa(COALESCE(a.tags->'name:fa', a.name, '')) LIKE '%تهران%'
              OR fleet_geo_normalize_fa(COALESCE(a.tags->'name:fa', a.name, '')) LIKE '%البرز%'
              OR lower(COALESCE(a.tags->'name:en', a.name, '')) LIKE '%tehran%'
              OR lower(COALESCE(a.tags->'name:en', a.name, '')) LIKE '%alborz%'
          )
          AND ST_Intersects(
              ST_Transform(a.way, 4326),
              ST_MakeEnvelope(50.0, 34.7, 53.4, 36.5, 4326)
          )
    )
    SELECT count(*), ST_Union(g)
    INTO v_match_count, v_union
    FROM matched;

    IF v_union IS NOT NULL AND NOT ST_IsEmpty(v_union) THEN
        v_area_km2 := ST_Area(v_union::geography) / 1000000.0;
    END IF;

    -- Sanity range: Tehran (~13,692 km2) + Alborz (~5,122 km2) ~= 18,800 km2
    IF v_union IS NOT NULL AND v_area_km2 BETWEEN 14000 AND 28000 THEN
        v_cov := ST_Multi(
            ST_CollectionExtract(
                ST_MakeValid(ST_Buffer(v_union::geography, 2000)::geometry),
                3
            )
        )::geometry(MultiPolygon, 4326);
        v_source := 'osm_admin_level_4_plus_2km_buffer';
    ELSE
        -- Fallback when PBF was pre-clipped without complete admin_level=4 relations
        v_cov := ST_Multi(ST_MakeEnvelope(50.15, 34.85, 53.25, 36.35, 4326))::geometry(MultiPolygon, 4326);
        v_area_km2 := ST_Area(v_cov::geography) / 1000000.0;
        v_source := 'tehran_alborz_bbox_fallback';
    END IF;

    INSERT INTO fleet_geo_coverage
        (coverage_code, geom, source_pbf_sha256, metadata_json, is_active, updated_at)
    VALUES (
        'tehran-alborz-v1',
        v_cov,
        v_sha,
        jsonb_build_object(
            'source', v_source,
            'matched_polygons', v_match_count,
            'area_km2', round(v_area_km2::numeric, 1),
            'buffer_m', CASE WHEN v_source = 'osm_admin_level_4_plus_2km_buffer' THEN 2000 ELSE 0 END,
            'derived_at', now()
        ),
        TRUE,
        now()
    )
    ON CONFLICT (coverage_code) DO UPDATE SET
        geom = EXCLUDED.geom,
        source_pbf_sha256 = EXCLUDED.source_pbf_sha256,
        metadata_json = EXCLUDED.metadata_json,
        is_active = TRUE,
        updated_at = now();

    RAISE NOTICE 'Coverage tehran-alborz-v1 ready (source=%, area_km2=%)', v_source, round(v_area_km2::numeric, 1);

    -- Remove OSM rows far outside Tehran & Alborz to save disk space and speed up vector tile generation
    IF v_prune IN ('true', '1', 'yes', 'on') THEN
        v_cov_3857 := ST_Expand(ST_Transform(v_cov, 3857), 5000);
        IF to_regclass('public.fleet_osm_point') IS NOT NULL THEN
            DELETE FROM fleet_osm_point WHERE NOT (way && v_cov_3857);
        END IF;
        IF to_regclass('public.fleet_osm_line') IS NOT NULL THEN
            DELETE FROM fleet_osm_line WHERE NOT (way && v_cov_3857);
        END IF;
        IF to_regclass('public.fleet_osm_polygon') IS NOT NULL THEN
            DELETE FROM fleet_osm_polygon WHERE NOT (way && v_cov_3857);
        END IF;
        IF to_regclass('public.fleet_osm_roads') IS NOT NULL THEN
            DELETE FROM fleet_osm_roads WHERE NOT (way && v_cov_3857);
        END IF;
        RAISE NOTICE 'Pruned OSM rows outside Tehran/Alborz + 5 km envelope.';
    END IF;
END;
$fleet_derive_coverage$;

ANALYZE fleet_geo_coverage;
ANALYZE fleet_osm_point;
ANALYZE fleet_osm_line;
ANALYZE fleet_osm_polygon;
