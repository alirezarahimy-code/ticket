-- Performance partial GiST indexes for fast PostGIS MVT vector tile serving.
-- Idempotent and safe on BOTH Flex Lua imports (tehran-alborz.lua) and legacy --output=pgsql imports.
-- Eliminates full-table scans on buildings & minor alleys when serving low/mid zoom tiles (z7..z12).

DO $fleet_tile_idx$
BEGIN
    IF to_regclass('public.fleet_osm_line') IS NOT NULL THEN
        EXECUTE 'CREATE INDEX IF NOT EXISTS fleet_osm_line_way_gix ON fleet_osm_line USING GIST (way)';
        EXECUTE $q$
            CREATE INDEX IF NOT EXISTS fleet_osm_line_major_gix
            ON fleet_osm_line USING GIST (way)
            WHERE highway IN (
                'motorway','motorway_link','trunk','trunk_link',
                'primary','primary_link','secondary','secondary_link',
                'tertiary','tertiary_link','busway'
            )
        $q$;
        EXECUTE $q$
            CREATE INDEX IF NOT EXISTS fleet_osm_line_rail_gix
            ON fleet_osm_line USING GIST (way)
            WHERE railway IN ('subway','light_rail','rail','tram','monorail')
        $q$;
        EXECUTE $q$
            CREATE INDEX IF NOT EXISTS fleet_osm_line_water_gix
            ON fleet_osm_line USING GIST (way)
            WHERE waterway IN ('river','canal','stream','drain')
        $q$;
        EXECUTE $q$
            CREATE INDEX IF NOT EXISTS fleet_osm_line_zones_gix
            ON fleet_osm_line USING GIST (way)
            WHERE (tags->'boundary') IN ('limited_traffic_zone','low_emission_zone')
        $q$;
    END IF;

    IF to_regclass('public.fleet_osm_polygon') IS NOT NULL THEN
        EXECUTE 'CREATE INDEX IF NOT EXISTS fleet_osm_polygon_way_gix ON fleet_osm_polygon USING GIST (way)';
        EXECUTE $q$
            CREATE INDEX IF NOT EXISTS fleet_osm_polygon_boundaries_gix
            ON fleet_osm_polygon USING GIST (way)
            WHERE (tags->'boundary') IN ('administrative','limited_traffic_zone','low_emission_zone')
        $q$;
        EXECUTE $q$
            CREATE INDEX IF NOT EXISTS fleet_osm_polygon_landuse_gix
            ON fleet_osm_polygon USING GIST (way)
            WHERE building IS NULL
              AND (landuse IS NOT NULL OR leisure IS NOT NULL OR "natural" IS NOT NULL
                   OR amenity IS NOT NULL OR office IS NOT NULL OR (tags ? 'aeroway')
                   OR (tags ? 'military') OR (tags ? 'healthcare'))
        $q$;
        EXECUTE $q$
            CREATE INDEX IF NOT EXISTS fleet_osm_polygon_buildings_gix
            ON fleet_osm_polygon USING GIST (way)
            WHERE building IS NOT NULL AND building <> 'no'
        $q$;
    END IF;

    IF to_regclass('public.fleet_osm_point') IS NOT NULL THEN
        EXECUTE 'CREATE INDEX IF NOT EXISTS fleet_osm_point_way_gix ON fleet_osm_point USING GIST (way)';
        EXECUTE $q$
            CREATE INDEX IF NOT EXISTS fleet_osm_point_places_gix
            ON fleet_osm_point USING GIST (way)
            WHERE place IS NOT NULL
        $q$;
        EXECUTE $q$
            CREATE INDEX IF NOT EXISTS fleet_osm_point_curated_poi_gix
            ON fleet_osm_point USING GIST (way)
            WHERE amenity IN (
                'hospital','clinic','doctors','pharmacy','dentist',
                'townhall','courthouse','embassy','public_building','post_office',
                'fire_station','university','college','library','community_centre',
                'register_office','customs','consulate','police','prison',
                'bus_station','taxi','ferry_terminal'
            )
            OR office IN ('government','diplomatic','administrative','tax','notary','military','police','educational_institution')
            OR railway IN ('station','subway_entrance','halt','tram_stop')
            OR highway = 'bus_stop'
            OR public_transport IN ('station','stop_position','platform')
            OR (tags ? 'healthcare')
            OR (tags ? 'military')
            OR (tags->'station') = 'subway'
            OR (tags->'subway') = 'yes'
        $q$;
    END IF;
END;
$fleet_tile_idx$;

ANALYZE fleet_geo_coverage;
ANALYZE fleet_osm_line;
ANALYZE fleet_osm_polygon;
ANALYZE fleet_osm_point;
