#!/usr/bin/env bash
set -Eeuo pipefail

# Build a private Valhalla graph from the exact same clipped PBF used by PostGIS.
# Build admins from the full Iran extract so province/country boundaries are present.
# Run only in a fresh versioned data directory; never overwrite a graph in service.

DATA_DIR="${FLEET_GEO_DATA_DIR:-$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../data" && pwd)}"
IRAN_PBF="${FLEET_GEO_PBF_FILE:-$DATA_DIR/iran-latest.osm.pbf}"
CLIPPED_PBF="${FLEET_GEO_CLIPPED_PBF:-$DATA_DIR/tehran-alborz.osm.pbf}"
BUILD_ROOT="${FLEET_VALHALLA_BUILD_ROOT:-$DATA_DIR/valhalla-build}"
TILE_DIR="$BUILD_ROOT/tiles"
TILE_EXTRACT="$BUILD_ROOT/valhalla_tiles.tar"
TIMEZONE_DB="$BUILD_ROOT/timezones.sqlite"
ADMIN_DB="$BUILD_ROOT/admins.sqlite"
CONFIG="$BUILD_ROOT/valhalla.json"

for cmd in valhalla_build_config valhalla_build_timezones valhalla_build_admins valhalla_build_tiles valhalla_build_extract; do
  command -v "$cmd" >/dev/null 2>&1 || { echo "Missing Valhalla tool: $cmd" >&2; exit 2; }
done
[[ -s "$IRAN_PBF" ]] || { echo "Full Iran PBF is missing: $IRAN_PBF" >&2; exit 2; }
[[ -s "$CLIPPED_PBF" ]] || { echo "Clipped Tehran/Alborz PBF is missing: $CLIPPED_PBF" >&2; exit 2; }
if [[ -e "$BUILD_ROOT" ]]; then
  echo "Build directory already exists. Choose a new versioned FLEET_VALHALLA_BUILD_ROOT; existing graph will not be overwritten." >&2
  exit 3
fi
mkdir -p "$TILE_DIR"

valhalla_build_config \
  --mjolnir-tile-dir "$TILE_DIR" \
  --mjolnir-tile-extract "$TILE_EXTRACT" \
  --mjolnir-timezone "$TIMEZONE_DB" \
  --mjolnir-admin "$ADMIN_DB" > "$CONFIG"

# Country/province admin boundaries and time zones are built from the full Iran extract.
valhalla_build_timezones > "$TIMEZONE_DB"
valhalla_build_admins -c "$CONFIG" "$IRAN_PBF"

# Routing graph is built from the exact clipped extract used by the PostGIS importer.
valhalla_build_tiles -c "$CONFIG" "$CLIPPED_PBF"
valhalla_build_extract -c "$CONFIG" -v

[[ -s "$TILE_EXTRACT" ]] || { echo "Valhalla tile extract was not created." >&2; exit 4; }
[[ -s "$CONFIG" ]] || { echo "Valhalla configuration was not created." >&2; exit 4; }
sha256sum "$IRAN_PBF" "$CLIPPED_PBF" "$TILE_EXTRACT" "$CONFIG" > "$BUILD_ROOT/build.sha256"

echo "Valhalla graph build completed in $BUILD_ROOT."
echo "Configure FLEET_GEO_VALHALLA_URL to a private valhalla_service endpoint using this config."
echo "Keep the previous graph until route acceptance tests pass against this new version."
