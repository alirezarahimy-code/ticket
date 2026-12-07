CREATE EXTENSION IF NOT EXISTS postgis;
CREATE EXTENSION IF NOT EXISTS pgcrypto;
CREATE EXTENSION IF NOT EXISTS pg_trgm;
CREATE EXTENSION IF NOT EXISTS hstore;

CREATE OR REPLACE FUNCTION fleet_geo_normalize_fa(input_text TEXT)
RETURNS TEXT
LANGUAGE SQL
IMMUTABLE
PARALLEL SAFE
AS $fleet_normalize$
    SELECT lower(translate(COALESCE(input_text, ''), 'كيىةۀؤإأآ', 'کییههوااا'));
$fleet_normalize$;

CREATE TABLE IF NOT EXISTS fleet_geo_places (
    geo_ref UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    source_id TEXT NULL,
    kind VARCHAR(40) NOT NULL DEFAULT 'place',
    label VARCHAR(190) NOT NULL,
    display_address VARCHAR(500) NOT NULL DEFAULT '',
    search_text TEXT NOT NULL DEFAULT '',
    geom geometry(Point, 4326) NOT NULL,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    visibility VARCHAR(16) NOT NULL DEFAULT 'public',
    source_tags JSONB NOT NULL DEFAULT '{}'::jsonb,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    CONSTRAINT fleet_geo_places_label_nonempty CHECK (length(btrim(label)) > 0),
    CONSTRAINT fleet_geo_places_visibility_check CHECK (visibility IN ('public', 'private')),
    CONSTRAINT fleet_geo_places_geom_bounds CHECK (
        ST_X(geom) BETWEEN 44 AND 64 AND ST_Y(geom) BETWEEN 24 AND 41
    )
);

ALTER TABLE fleet_geo_places ADD COLUMN IF NOT EXISTS visibility VARCHAR(16) NOT NULL DEFAULT 'public';
DO $fleet_visibility$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint
        WHERE conname = 'fleet_geo_places_visibility_check'
          AND conrelid = 'fleet_geo_places'::regclass
    ) THEN
        ALTER TABLE fleet_geo_places
            ADD CONSTRAINT fleet_geo_places_visibility_check
            CHECK (visibility IN ('public', 'private'));
    END IF;
END;
$fleet_visibility$;

CREATE UNIQUE INDEX IF NOT EXISTS fleet_geo_places_source_id_uq
    ON fleet_geo_places(source_id) WHERE source_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS fleet_geo_places_geom_gix
    ON fleet_geo_places USING GIST(geom);
CREATE INDEX IF NOT EXISTS fleet_geo_places_search_trgm_gin
    ON fleet_geo_places USING GIN (
        (fleet_geo_normalize_fa(label || ' ' || display_address || ' ' || search_text)) gin_trgm_ops
    );
CREATE INDEX IF NOT EXISTS fleet_geo_places_active_idx
    ON fleet_geo_places(visibility, is_active, kind);

CREATE TABLE IF NOT EXISTS fleet_geo_nonces (
    nonce CHAR(32) PRIMARY KEY,
    received_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS fleet_geo_nonces_received_idx
    ON fleet_geo_nonces(received_at);

CREATE TABLE IF NOT EXISTS fleet_geo_rate_limits (
    bucket_key VARCHAR(160) NOT NULL,
    window_started_at TIMESTAMPTZ NOT NULL,
    request_count INTEGER NOT NULL,
    PRIMARY KEY (bucket_key, window_started_at)
);


CREATE TABLE IF NOT EXISTS fleet_geo_coverage (
    coverage_code VARCHAR(64) PRIMARY KEY,
    geom geometry(MultiPolygon, 4326) NOT NULL,
    source_pbf_sha256 CHAR(64) NOT NULL,
    metadata_json JSONB NOT NULL DEFAULT '{}'::jsonb,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    CONSTRAINT fleet_geo_coverage_geom_valid CHECK (ST_IsValid(geom))
);
CREATE INDEX IF NOT EXISTS fleet_geo_coverage_geom_gix
    ON fleet_geo_coverage USING GIST(geom);
