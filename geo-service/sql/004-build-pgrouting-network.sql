-- Optional native street-network routing graph built directly inside PostGIS + pgRouting.
-- Compatible with pgRouting 3.x AND 4.0.x (does NOT use deprecated pgr_createTopology).
-- Requires NO Docker and NO Valhalla.

CREATE EXTENSION IF NOT EXISTS pgrouting;

DO $fleet_pgr_preflight$
BEGIN
    IF to_regclass('public.fleet_osm_line') IS NULL THEN
        RAISE EXCEPTION 'fleet_osm_line is missing; import OSM data with osm2pgsql first.';
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM fleet_geo_coverage
        WHERE coverage_code = 'tehran-alborz-v1' AND is_active = TRUE
    ) THEN
        RAISE EXCEPTION 'Active tehran-alborz-v1 coverage is required first.';
    END IF;
END;
$fleet_pgr_preflight$;

DROP TABLE IF EXISTS fleet_geo_road_edges;
DROP TABLE IF EXISTS fleet_geo_road_vertices;

CREATE TABLE fleet_geo_road_edges (
    id BIGSERIAL PRIMARY KEY,
    source BIGINT NOT NULL DEFAULT 0,
    target BIGINT NOT NULL DEFAULT 0,
    osm_id BIGINT,
    highway VARCHAR(40),
    length_m DOUBLE PRECISION NOT NULL,
    cost_s DOUBLE PRECISION NOT NULL,
    reverse_cost_s DOUBLE PRECISION NOT NULL,
    geom geometry(LineString, 4326) NOT NULL,
    geom_3857 geometry(LineString, 3857) NOT NULL
);

WITH cov AS (
    SELECT ST_Transform(geom, 3857) AS g
    FROM fleet_geo_coverage
    WHERE coverage_code = 'tehran-alborz-v1' AND is_active = TRUE
),
drivable AS (
    SELECT
        l.osm_id,
        l.highway,
        lower(COALESCE(l.tags->'oneway', '')) AS oneway,
        lower(COALESCE(l.tags->'junction', '')) AS junction,
        CASE l.highway
            WHEN 'motorway' THEN 85.0
            WHEN 'motorway_link' THEN 45.0
            WHEN 'trunk' THEN 70.0
            WHEN 'trunk_link' THEN 40.0
            WHEN 'primary' THEN 50.0
            WHEN 'primary_link' THEN 35.0
            WHEN 'secondary' THEN 42.0
            WHEN 'secondary_link' THEN 30.0
            WHEN 'tertiary' THEN 35.0
            WHEN 'tertiary_link' THEN 25.0
            WHEN 'unclassified' THEN 28.0
            WHEN 'residential' THEN 24.0
            WHEN 'living_street' THEN 15.0
            WHEN 'service' THEN 15.0
            ELSE 25.0
        END AS speed_kmh,
        (ST_DumpSegments(l.way)).geom AS seg_3857
    FROM fleet_osm_line l
    CROSS JOIN cov
    WHERE l.way && cov.g
      AND ST_Intersects(l.way, cov.g)
      AND l.highway IN (
          'motorway','motorway_link','trunk','trunk_link',
          'primary','primary_link','secondary','secondary_link',
          'tertiary','tertiary_link','unclassified','residential',
          'living_street','service'
      )
      AND COALESCE(lower(l.tags->'access'), '') NOT IN ('private', 'no')
      AND COALESCE(lower(l.tags->'motor_vehicle'), '') NOT IN ('private', 'no')
),
measured AS (
    SELECT
        osm_id,
        highway,
        oneway,
        junction,
        speed_kmh,
        seg_3857,
        ST_Transform(seg_3857, 4326) AS seg_4326,
        GREATEST(0.5, ST_Length(ST_Transform(seg_3857, 4326)::geography)) AS len_m
    FROM drivable
    WHERE ST_NPoints(seg_3857) = 2
      AND NOT ST_Equals(ST_StartPoint(seg_3857), ST_EndPoint(seg_3857))
)
INSERT INTO fleet_geo_road_edges (osm_id, highway, length_m, cost_s, reverse_cost_s, geom, geom_3857)
SELECT
    osm_id,
    left(highway, 40),
    len_m,
    CASE
        WHEN oneway = '-1' THEN -1.0
        ELSE len_m / (speed_kmh / 3.6)
    END AS cost_s,
    CASE
        WHEN oneway IN ('yes', 'true', '1') OR junction = 'roundabout' OR highway IN ('motorway', 'motorway_link') THEN -1.0
        ELSE len_m / (speed_kmh / 3.6)
    END AS reverse_cost_s,
    seg_4326,
    seg_3857
FROM measured;

-- Snap endpoints to a 0.5-meter grid in EPSG:3857 to build clean intersection vertex IDs
CREATE TABLE fleet_geo_road_vertices (
    id BIGSERIAL PRIMARY KEY,
    key_pt geometry(Point, 3857) NOT NULL UNIQUE,
    geom geometry(Point, 4326) NOT NULL
);

INSERT INTO fleet_geo_road_vertices (key_pt, geom)
SELECT DISTINCT pt, ST_Transform(pt, 4326)
FROM (
    SELECT ST_SnapToGrid(ST_StartPoint(geom_3857), 0.5) AS pt FROM fleet_geo_road_edges
    UNION
    SELECT ST_SnapToGrid(ST_EndPoint(geom_3857), 0.5) AS pt FROM fleet_geo_road_edges
) pts;

UPDATE fleet_geo_road_edges e
SET source = v.id
FROM fleet_geo_road_vertices v
WHERE v.key_pt = ST_SnapToGrid(ST_StartPoint(e.geom_3857), 0.5);

UPDATE fleet_geo_road_edges e
SET target = v.id
FROM fleet_geo_road_vertices v
WHERE v.key_pt = ST_SnapToGrid(ST_EndPoint(e.geom_3857), 0.5);

-- Drop degenerate self-loops after snapping
DELETE FROM fleet_geo_road_edges WHERE source = target OR source = 0 OR target = 0;

CREATE INDEX fleet_geo_road_edges_source_idx ON fleet_geo_road_edges(source);
CREATE INDEX fleet_geo_road_edges_target_idx ON fleet_geo_road_edges(target);
CREATE INDEX fleet_geo_road_edges_geom_gix ON fleet_geo_road_edges USING GIST(geom);
CREATE INDEX fleet_geo_road_vertices_geom_gix ON fleet_geo_road_vertices USING GIST(geom);

ANALYZE fleet_geo_road_vertices;
ANALYZE fleet_geo_road_edges;
