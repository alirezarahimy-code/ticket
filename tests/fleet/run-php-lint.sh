#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
command -v php >/dev/null 2>&1 || { echo "php CLI is required" >&2; exit 2; }
FILES=(
  "fleet.php"
  "fleet-map.php"
  "modules/fleet/FleetService.php"
  "modules/fleet/FleetGeoClient.php"
  "fleet-map-api.php"
  "geo-service/public/index.php"
  "geo-service/import/import-organization-places.php"
  "tests/fleet/geo-client-smoke.php"
  "permissions.php"
  "lib/render.php"
)
bash -n "$ROOT/geo-service/import/import-osm-tehran-alborz.sh"
bash -n "$ROOT/geo-service/import/build-valhalla-graph.sh"
for file in "${FILES[@]}"; do
  test -f "$ROOT/$file" || { echo "Missing file: $file" >&2; exit 2; }
  php -l "$ROOT/$file"
done
echo "PASS: all fleet-related PHP files passed php -l."
