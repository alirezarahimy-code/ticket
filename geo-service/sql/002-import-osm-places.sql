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
-- The PBF must already be clipped by the approved Tehran/Alborz boundary polygon.
-- osm2pgsql's default pgsql output stores geometry in EPSG:3857.

WITH source_places AS (
    SELECT
        'osm:node:' || p.osm_id::text AS source_id,
        COALESCE(NULLIF(p.amenity,''), NULLIF(p.shop,''), NULLIF(p.office,''), NULLIF(p.railway,''), NULLIF(p.public_transport,''), NULLIF(p.tourism,''), NULLIF(p.leisure,''), NULLIF(p.place,''), 'place') AS kind,
        btrim(p.name) AS label,
        concat_ws('، ',
            NULLIF(concat_ws(' ', p.tags->'addr:street', p.tags->'addr:housenumber'), ''),
            NULLIF(p.tags->'addr:suburb',''),
            NULLIF(p.tags->'addr:city','')
        ) AS display_address,
        concat_ws(' ', p.name, p.tags->'name:fa', p.tags->'alt_name', p.tags->'official_name', p.tags->'name:en', p.tags->'ref') AS search_text,
        ST_Transform(p.way, 4326) AS geom,
        hstore_to_jsonb(p.tags) AS source_tags
    FROM fleet_osm_point p
    WHERE p.name IS NOT NULL AND btrim(p.name) <> ''

    UNION ALL

    SELECT
        'osm:area:' || a.osm_id::text,
        COALESCE(NULLIF(a.amenity,''), NULLIF(a.shop,''), NULLIF(a.office,''), NULLIF(a.railway,''), NULLIF(a.public_transport,''), NULLIF(a.tourism,''), NULLIF(a.leisure,''), NULLIF(a.place,''), NULLIF(a.landuse,''), 'place'),
        btrim(a.name),
        concat_ws('، ',
            NULLIF(concat_ws(' ', a.tags->'addr:street', a.tags->'addr:housenumber'), ''),
            NULLIF(a.tags->'addr:suburb',''),
            NULLIF(a.tags->'addr:city','')
        ),
        concat_ws(' ', a.name, a.tags->'name:fa', a.tags->'alt_name', a.tags->'official_name', a.tags->'name:en', a.tags->'ref'),
        ST_PointOnSurface(ST_Transform(a.way, 4326)),
        hstore_to_jsonb(a.tags)
    FROM fleet_osm_polygon a
    WHERE a.name IS NOT NULL AND btrim(a.name) <> ''

    UNION ALL

    SELECT
        'osm:street:' || l.osm_id::text,
        'street',
        btrim(l.name),
        concat_ws('، ', NULLIF(l.tags->'addr:suburb',''), NULLIF(l.tags->'addr:city','')),
        concat_ws(' ', l.name, l.tags->'name:fa', l.tags->'alt_name', l.tags->'official_name', l.tags->'name:en', l.tags->'ref'),
        ST_PointOnSurface(ST_Transform(l.way, 4326)),
        hstore_to_jsonb(l.tags)
    FROM fleet_osm_line l
    WHERE l.highway IS NOT NULL
      AND l.name IS NOT NULL
      AND btrim(l.name) <> ''
),
normalized AS (
    SELECT
        source_id,
        -- Stable UUID with RFC 4122 version/variant bits, derived from the OSM object key.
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
      AND ST_X(geom) BETWEEN 44 AND 64
      AND ST_Y(geom) BETWEEN 24 AND 41
      AND EXISTS (
          SELECT 1
          FROM fleet_geo_coverage coverage
          WHERE coverage.coverage_code = 'tehran-alborz-v1'
            AND coverage.is_active = TRUE
            AND ST_Covers(coverage.geom, source_places.geom)
      )
)
INSERT INTO fleet_geo_places
    (geo_ref, source_id, kind, label, display_address, search_text, geom, is_active, visibility, source_tags, updated_at)
SELECT geo_ref, source_id, kind, label, display_address, search_text, geom, TRUE, 'public', source_tags, now()
FROM normalized
WHERE label <> ''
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
