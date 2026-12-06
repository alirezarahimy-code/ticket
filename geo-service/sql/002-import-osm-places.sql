DO $fleet_osm_import_preflight$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM fleet_geo_coverage
        WHERE coverage_code = 'tehran-alborz-v1'
          AND is_active = TRUE
          AND ST_IsValid(geom)
    ) THEN
        RAISE EXCEPTION 'Active valid tehran-alborz-v1 coverage is required before importing OSM places';
    END IF;
END;
$fleet_osm_import_preflight$;

-- Run after osm2pgsql imports the clipped PBF with --prefix fleet_osm --hstore-all.
-- Focused on named roads, landmarks, neighborhoods, and POIs for origin/destination
-- picking and vehicle routing (excludes unnamed house-number clutter).
-- Uses DISTINCT ON (source_id) so duplicate osm_id rows from multipolygons or
-- split ways never abort ON CONFLICT DO UPDATE.

WITH source_places AS (
    SELECT
        'osm:node:' || p.osm_id::text AS source_id,
        COALESCE(
            NULLIF(p.amenity,''), NULLIF(p.office,''), NULLIF(p.railway,''),
            NULLIF(p.public_transport,''), NULLIF(p.place,''), NULLIF(p.tourism,''),
            NULLIF(p.leisure,''), NULLIF(p.shop,''),
            CASE WHEN p.highway = 'bus_stop' THEN 'bus_stop' END,
            'place'
        ) AS kind,
        btrim(COALESCE(NULLIF(p.tags->'name:fa',''), p.name)) AS label,
        concat_ws('، ',
            NULLIF(p.tags->'addr:street',''),
            NULLIF(p.tags->'addr:suburb',''),
            NULLIF(p.tags->'addr:district',''),
            NULLIF(p.tags->'addr:city','')
        ) AS display_address,
        concat_ws(' ', p.name, p.tags->'name:fa', p.tags->'alt_name', p.tags->'official_name',
            p.tags->'name:en', p.tags->'ref', p.tags->'addr:street', p.tags->'addr:suburb',
            p.tags->'addr:district', p.tags->'addr:city') AS search_text,
        ST_Transform(p.way, 4326) AS geom,
        hstore_to_jsonb(p.tags) AS source_tags
    FROM fleet_osm_point p
    WHERE NULLIF(btrim(COALESCE(NULLIF(p.tags->'name:fa',''), p.name)), '') IS NOT NULL
      AND (p.amenity IS NOT NULL OR p.office IS NOT NULL OR p.railway IS NOT NULL
           OR p.public_transport IS NOT NULL OR p.place IS NOT NULL OR p.tourism IS NOT NULL
           OR p.leisure IS NOT NULL OR p.shop IS NOT NULL OR p.highway = 'bus_stop')

    UNION ALL

    SELECT
        'osm:area:' || a.osm_id::text,
        COALESCE(
            NULLIF(a.amenity,''), NULLIF(a.office,''), NULLIF(a.railway,''),
            NULLIF(a.public_transport,''), NULLIF(a.place,''), NULLIF(a.tourism,''),
            NULLIF(a.leisure,''), NULLIF(a.shop,''), NULLIF(a.landuse,''),
            NULLIF(a.building,''), NULLIF(a."natural",''), 'place'
        ),
        btrim(COALESCE(NULLIF(a.tags->'name:fa',''), a.name)),
        concat_ws('، ',
            NULLIF(a.tags->'addr:street',''),
            NULLIF(a.tags->'addr:suburb',''),
            NULLIF(a.tags->'addr:district',''),
            NULLIF(a.tags->'addr:city','')
        ),
        concat_ws(' ', a.name, a.tags->'name:fa', a.tags->'alt_name', a.tags->'official_name',
            a.tags->'name:en', a.tags->'ref', a.tags->'addr:street', a.tags->'addr:suburb',
            a.tags->'addr:district', a.tags->'addr:city'),
        ST_PointOnSurface(ST_Transform(a.way, 4326)),
        hstore_to_jsonb(a.tags)
    FROM fleet_osm_polygon a
    WHERE NULLIF(btrim(COALESCE(NULLIF(a.tags->'name:fa',''), a.name)), '') IS NOT NULL
      AND (a.amenity IS NOT NULL OR a.office IS NOT NULL OR a.railway IS NOT NULL
           OR a.public_transport IS NOT NULL OR a.place IS NOT NULL OR a.tourism IS NOT NULL
           OR a.leisure IS NOT NULL OR a.landuse IS NOT NULL OR a.building IS NOT NULL)

    UNION ALL

    SELECT
        'osm:street:' || l.osm_id::text,
        'street',
        btrim(COALESCE(NULLIF(l.tags->'name:fa',''), l.name)),
        concat_ws('، ', NULLIF(l.tags->'addr:suburb',''), NULLIF(l.tags->'addr:city','')),
        concat_ws(' ', l.name, l.tags->'name:fa', l.tags->'alt_name', l.tags->'official_name',
            l.tags->'name:en', l.tags->'ref'),
        ST_PointOnSurface(ST_Transform(l.way, 4326)),
        hstore_to_jsonb(l.tags)
    FROM fleet_osm_line l
    WHERE l.highway IS NOT NULL
      AND NULLIF(btrim(COALESCE(NULLIF(l.tags->'name:fa',''), l.name)), '') IS NOT NULL
),
deduplicated AS (
    SELECT DISTINCT ON (source_id)
        source_id,
        -- Stable RFC 4122 UUID v5-shaped identifier derived from the OSM object key.
        (substr(md5(source_id),1,8) || '-' ||
         substr(md5(source_id),9,4) || '-5' ||
         substr(md5(source_id),14,3) || '-a' ||
         substr(md5(source_id),18,3) || '-' ||
         substr(md5(source_id),21,12))::uuid AS geo_ref,
        left(kind, 40) AS kind,
        left(label, 190) AS label,
        left(COALESCE(display_address,''), 500) AS display_address,
        left(COALESCE(search_text,''), 2000) AS search_text,
        geom,
        COALESCE(source_tags, '{}'::jsonb) AS source_tags
    FROM source_places
    WHERE geom IS NOT NULL
      AND label <> ''
      AND ST_X(geom) BETWEEN 44 AND 64
      AND ST_Y(geom) BETWEEN 24 AND 41
      AND EXISTS (
          SELECT 1
          FROM fleet_geo_coverage coverage
          WHERE coverage.coverage_code = 'tehran-alborz-v1'
            AND coverage.is_active = TRUE
            AND ST_Covers(coverage.geom, source_places.geom)
      )
    ORDER BY source_id, length(search_text) DESC, length(display_address) DESC
)
INSERT INTO fleet_geo_places
    (geo_ref, source_id, kind, label, display_address, search_text, geom, is_active, visibility, source_tags, updated_at)
SELECT geo_ref, source_id, kind, label, display_address, search_text, geom, TRUE, 'public', source_tags, now()
FROM deduplicated
ON CONFLICT (source_id) WHERE source_id IS NOT NULL
DO UPDATE SET
    kind = EXCLUDED.kind,
    label = EXCLUDED.label,
    display_address = EXCLUDED.display_address,
    search_text = EXCLUDED.search_text,
    geom = EXCLUDED.geom,
    is_active = TRUE,
    visibility = CASE WHEN fleet_geo_places.visibility = 'private' THEN 'private' ELSE 'public' END,
    source_tags = EXCLUDED.source_tags,
    updated_at = now();

ANALYZE fleet_geo_places;
