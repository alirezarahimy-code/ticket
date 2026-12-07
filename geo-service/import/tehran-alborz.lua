-- osm2pgsql 2.x Flex Lua import profile for Fleet Management offline map
-- Geographic scope: Tehran Province & Alborz Province ONLY (50.0..53.4E, 34.7..36.5N)
--
-- Goals:
--   1. Drop non-Tehran/Alborz objects during PBF streaming via object:get_bbox()
--      so importing full iran-latest.osm.pbf needs ~70-80% less PostgreSQL disk space.
--   2. Preserve 100% schema compatibility with legacy --prefix fleet_osm tables
--      (002-import-osm-places.sql, 003-derive-coverage-from-osm.sql,
--       004-build-pgrouting-network.sql, geo-service/public/index.php).
--   3. Keep complete accurate road network (motorways, *_link ramps, roundabouts,
--      arterials, streets, alleys, bridges/tunnels/oneway/layer), rail/subway,
--      water, parks, hospitals, civic/military landuse, buildings (with height/levels),
--      municipal district boundaries (admin_level 4..11), and official Tehran
--      restricted traffic zones (limited_traffic_zone & low_emission_zone).
--   4. Keep ONLY the 5 curated public POI categories (metro, bus/taxi/transit,
--      medical/hospitals, governmental/civic, military/police) + place labels.
--      Drop small private shops, supermarkets, cafes, and house-number clutter.

local BBOX_MIN_LON = 50.00
local BBOX_MAX_LON = 53.40
local BBOX_MIN_LAT = 34.70
local BBOX_MAX_LAT = 36.50

local function in_bbox(object)
    local xmin, ymin, xmax, ymax = object:get_bbox()
    if xmin == nil then
        return false
    end
    return xmax >= BBOX_MIN_LON and xmin <= BBOX_MAX_LON
       and ymax >= BBOX_MIN_LAT and ymin <= BBOX_MAX_LAT
end

local function make_set(list)
    local s = {}
    for _, v in ipairs(list) do
        s[v] = true
    end
    return s
end

-- Compact tag whitelist kept inside the hstore `tags` column (replaces --hstore-all bloat)
local KEEP_TAGS = make_set({
    'name:fa', 'name:en', 'alt_name', 'official_name', 'short_name',
    'ref', 'int_ref', 'route_ref', 'local_ref',
    'boundary', 'admin_level', 'border_type',
    'oneway', 'junction', 'bridge', 'tunnel', 'layer', 'lanes', 'maxspeed',
    'access', 'motor_vehicle', 'vehicle', 'motorcar', 'service', 'area',
    'station', 'subway', 'colour', 'color', 'network', 'operator',
    'bus', 'taxi', 'train', 'light_rail', 'tram', 'shelter',
    'healthcare', 'healthcare:speciality', 'emergency',
    'military', 'government', 'diplomatic', 'police',
    'aeroway', 'water', 'sport', 'population', 'place',
    'building:levels', 'height', 'min_height',
    'addr:street', 'addr:suburb', 'addr:district', 'addr:city',
})

local function filter_tags(tags)
    local out = {}
    for k, v in pairs(tags) do
        if KEEP_TAGS[k] then
            out[k] = v
        end
    end
    return out
end

local HIGHWAY_LINES = make_set({
    'motorway', 'motorway_link',
    'trunk', 'trunk_link',
    'primary', 'primary_link',
    'secondary', 'secondary_link',
    'tertiary', 'tertiary_link',
    'unclassified', 'residential', 'living_street',
    'service', 'pedestrian', 'footway', 'cycleway',
    'path', 'track', 'steps',
    'busway', 'bus_guideway', 'road', 'construction',
})

local RAILWAY_LINES = make_set({
    'subway', 'light_rail', 'rail', 'tram', 'monorail',
})

local WATERWAY_LINES = make_set({
    'river', 'canal', 'stream', 'drain', 'riverbank',
})

local ADMIN_LEVELS = make_set({
    '4', '5', '6', '7', '8', '9', '10', '11',
})

local TRAFFIC_ZONE_BOUNDARIES = make_set({
    'limited_traffic_zone',
    'low_emission_zone',
})

local PLACE_VALUES = make_set({
    'province', 'state', 'county', 'city', 'town', 'village',
    'suburb', 'quarter', 'neighbourhood', 'district', 'borough',
    'square', 'hamlet', 'locality', 'isolated_dwelling',
})

local LANDUSE_AREAS = make_set({
    'forest', 'grass', 'meadow', 'orchard', 'vineyard', 'greenfield',
    'recreation_ground', 'village_green', 'park', 'flowerbed', 'allotments',
    'cemetery', 'military', 'industrial', 'commercial', 'retail',
    'residential', 'construction', 'brownfield', 'farmland', 'quarry',
    'reservoir', 'basin', 'railway', 'education', 'institutional', 'civic',
})

local LEISURE_AREAS = make_set({
    'park', 'garden', 'nature_reserve', 'stadium', 'pitch', 'sports_centre',
    'playground', 'swimming_pool', 'golf_course', 'track', 'recreation_ground',
    'dog_park', 'common', 'fitness_station',
})

local NATURAL_AREAS = make_set({
    'water', 'wood', 'scrub', 'grassland', 'heath', 'wetland', 'sand', 'scree',
    'bare_rock', 'glacier', 'fell', 'park',
})

local AEROWAY_AREAS = make_set({
    'aerodrome', 'runway', 'taxiway', 'apron', 'terminal', 'helipad',
})

-- 5 curated public POI categories (strictly excludes private shops/supermarkets)
local MEDICAL_AMENITIES = make_set({
    'hospital', 'clinic', 'doctors', 'pharmacy', 'dentist',
})

local GOV_AMENITIES = make_set({
    'townhall', 'courthouse', 'embassy', 'public_building', 'post_office',
    'fire_station', 'social_facility', 'community_centre', 'register_office',
    'customs', 'university', 'college', 'library', 'consulate',
})

local GOV_OFFICES = make_set({
    'government', 'diplomatic', 'administrative', 'tax', 'notary',
    'educational_institution', 'forestry', 'water_utility', 'energy_supplier',
})

local MILITARY_AMENITIES = make_set({
    'police', 'prison', 'ranger_station',
})

local METRO_RAILWAYS = make_set({
    'station', 'subway_entrance', 'halt', 'tram_stop',
})

local TRANSIT_AMENITIES = make_set({
    'bus_station', 'taxi', 'ferry_terminal',
})

local TRANSIT_PT = make_set({
    'station', 'stop_position', 'platform', 'stop_area',
})

local function is_curated_poi(tags)
    local a = tags.amenity
    local o = tags.office
    local r = tags.railway
    local pt = tags.public_transport
    if a and (MEDICAL_AMENITIES[a] or GOV_AMENITIES[a] or MILITARY_AMENITIES[a] or TRANSIT_AMENITIES[a]) then
        return true
    end
    if tags.healthcare and tags.healthcare ~= '' and tags.healthcare ~= 'no' then
        return true
    end
    if o and (GOV_OFFICES[o] or o == 'military' or o == 'police') then
        return true
    end
    if tags.military and tags.military ~= '' and tags.military ~= 'no' then
        return true
    end
    if tags.landuse == 'military' or tags.building == 'military' then
        return true
    end
    if r and METRO_RAILWAYS[r] then
        return true
    end
    if tags.station == 'subway' or tags.subway == 'yes' then
        return true
    end
    if tags.highway == 'bus_stop' or (pt and TRANSIT_PT[pt]) then
        return true
    end
    if tags.aeroway == 'aerodrome' or tags.aeroway == 'terminal' then
        return true
    end
    return false
end

local function is_kept_boundary(tags)
    local b = tags.boundary
    if not b then
        return false
    end
    if TRAFFIC_ZONE_BOUNDARIES[b] then
        return true
    end
    if b == 'administrative' and ADMIN_LEVELS[tags.admin_level] then
        return true
    end
    return false
end

local function is_kept_polygon(tags)
    if is_kept_boundary(tags) then
        return true
    end
    if tags.building and tags.building ~= 'no' then
        return true
    end
    if tags.landuse and LANDUSE_AREAS[tags.landuse] then
        return true
    end
    if tags.leisure and LEISURE_AREAS[tags.leisure] then
        return true
    end
    if tags.natural and NATURAL_AREAS[tags.natural] then
        return true
    end
    if tags.water and tags.water ~= '' then
        return true
    end
    if tags.waterway == 'riverbank' or tags.waterway == 'dock' then
        return true
    end
    if tags.aeroway and AEROWAY_AREAS[tags.aeroway] then
        return true
    end
    if tags.place == 'square' or tags.highway == 'pedestrian' and tags.area == 'yes' then
        return true
    end
    if is_curated_poi(tags) then
        return true
    end
    return false
end

-- Exact column compatibility with fleet_osm_{point,line,polygon}
local tables = {}

tables.point = osm2pgsql.define_table({
    name = 'fleet_osm_point',
    ids = { type = 'node', id_column = 'osm_id' },
    columns = {
        { column = 'name', type = 'text' },
        { column = 'amenity', type = 'text' },
        { column = 'office', type = 'text' },
        { column = 'railway', type = 'text' },
        { column = 'public_transport', type = 'text' },
        { column = 'place', type = 'text' },
        { column = 'tourism', type = 'text' },
        { column = 'leisure', type = 'text' },
        { column = 'shop', type = 'text' },
        { column = 'highway', type = 'text' },
        { column = 'tags', type = 'hstore' },
        { column = 'way', type = 'point', projection = 3857, not_null = true },
    },
})

tables.line = osm2pgsql.define_table({
    name = 'fleet_osm_line',
    ids = { type = 'way', id_column = 'osm_id' },
    columns = {
        { column = 'name', type = 'text' },
        { column = 'highway', type = 'text' },
        { column = 'waterway', type = 'text' },
        { column = 'railway', type = 'text' },
        { column = 'tags', type = 'hstore' },
        { column = 'way', type = 'linestring', projection = 3857, not_null = true },
    },
})

tables.polygon = osm2pgsql.define_table({
    name = 'fleet_osm_polygon',
    ids = { type = 'area', id_column = 'osm_id' },
    columns = {
        { column = 'name', type = 'text' },
        { column = 'amenity', type = 'text' },
        { column = 'office', type = 'text' },
        { column = 'railway', type = 'text' },
        { column = 'public_transport', type = 'text' },
        { column = 'place', type = 'text' },
        { column = 'tourism', type = 'text' },
        { column = 'leisure', type = 'text' },
        { column = 'shop', type = 'text' },
        { column = 'landuse', type = 'text' },
        { column = 'building', type = 'text' },
        { column = 'natural', type = 'text' },
        { column = 'tags', type = 'hstore' },
        { column = 'way', type = 'geometry', projection = 3857, not_null = true },
    },
})

function osm2pgsql.process_node(object)
    local tags = object.tags
    if next(tags) == nil then
        return
    end
    local keep_place = tags.place and PLACE_VALUES[tags.place]
    local keep_peak = tags.natural == 'peak' and (tags['name:fa'] or tags.name)
    local keep_poi = is_curated_poi(tags)
    local keep_park_label = (tags.leisure == 'park' or tags.leisure == 'garden') and (tags['name:fa'] or tags.name)
    if not (keep_place or keep_peak or keep_poi or keep_park_label) then
        return
    end
    if not in_bbox(object) then
        return
    end
    tables.point:insert({
        name = tags.name,
        amenity = tags.amenity,
        office = tags.office,
        railway = tags.railway,
        public_transport = tags.public_transport,
        place = tags.place,
        tourism = nil,
        leisure = tags.leisure,
        shop = nil,
        highway = (tags.highway == 'bus_stop') and 'bus_stop' or nil,
        tags = filter_tags(tags),
        way = object:as_point(),
    })
end

function osm2pgsql.process_way(object)
    local tags = object.tags
    if next(tags) == nil then
        return
    end

    local is_line = (tags.highway and HIGHWAY_LINES[tags.highway] and tags.area ~= 'yes')
                 or (tags.railway and RAILWAY_LINES[tags.railway])
                 or (tags.waterway and WATERWAY_LINES[tags.waterway] and tags.waterway ~= 'riverbank')
    local is_poly = object.is_closed and is_kept_polygon(tags) and tags.area ~= 'no'

    if not is_line and not is_poly then
        return
    end
    if not in_bbox(object) then
        return
    end

    local kept = filter_tags(tags)

    if is_line then
        tables.line:insert({
            name = tags.name,
            highway = (tags.highway and HIGHWAY_LINES[tags.highway]) and tags.highway or nil,
            waterway = (tags.waterway and WATERWAY_LINES[tags.waterway]) and tags.waterway or nil,
            railway = (tags.railway and RAILWAY_LINES[tags.railway]) and tags.railway or nil,
            tags = kept,
            way = object:as_linestring(),
        })
    end

    if is_poly then
        local nat = tags.natural
        if (not nat) and (tags.water or tags.waterway == 'riverbank' or tags.waterway == 'dock') then
            nat = 'water'
        end
        tables.polygon:insert({
            name = tags.name,
            amenity = tags.amenity,
            office = tags.office,
            railway = tags.railway,
            public_transport = tags.public_transport,
            place = tags.place,
            tourism = nil,
            leisure = tags.leisure,
            shop = nil,
            landuse = tags.landuse,
            building = (tags.building and tags.building ~= 'no') and tags.building or nil,
            natural = nat,
            tags = kept,
            way = object:as_polygon(),
        })
    end
end

function osm2pgsql.process_relation(object)
    local tags = object.tags
    local rtype = tags.type
    if rtype ~= 'multipolygon' and rtype ~= 'boundary' then
        return
    end
    if not is_kept_polygon(tags) then
        return
    end
    -- Note: get_bbox() works on non-nested relations; check bbox after confirming tags
    local xmin, ymin, xmax, ymax = object:get_bbox()
    if xmin ~= nil then
        if not (xmax >= BBOX_MIN_LON and xmin <= BBOX_MAX_LON and ymax >= BBOX_MIN_LAT and ymin <= BBOX_MAX_LAT) then
            return
        end
    end

    local geom = object:as_multipolygon()
    if geom:is_null() then
        return
    end

    local kept = filter_tags(tags)
    local nat = tags.natural
    if (not nat) and (tags.water or tags.waterway == 'riverbank' or tags.waterway == 'dock') then
        nat = 'water'
    end

    for sgeom in geom:geometries() do
        tables.polygon:insert({
            name = tags.name,
            amenity = tags.amenity,
            office = tags.office,
            railway = tags.railway,
            public_transport = tags.public_transport,
            place = tags.place,
            tourism = nil,
            leisure = tags.leisure,
            shop = nil,
            landuse = tags.landuse,
            building = (tags.building and tags.building ~= 'no') and tags.building or nil,
            natural = nat,
            tags = kept,
            way = sgeom,
        })
    end
end
