#!/usr/bin/env bash
set -Eeuo pipefail
ROOT="$(cd -- "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
PHP_BIN="${PHP_BIN:-php}"
command -v "$PHP_BIN" >/dev/null 2>&1 || { echo "PHP CLI is required ($PHP_BIN not found)." >&2; exit 1; }
FILES=(
  "fleet.php"
  "fleet-map.php"
  "fleet-map-api.php"
  "modules/fleet/FleetHelpers.php"
  "modules/fleet/FleetGeoClient.php"
  "modules/fleet/FleetOfflineInstaller.php"
  "modules/fleet/FleetService.php"
  "geo-service/public/index.php"
  "geo-service/import/import-organization-places.php"
  "tests/fleet/geo-client-smoke.php"
  "tests/fleet/offline-installer-smoke.php"
  "tests/fleet/run-fleet-integration.php"
  "tests/fleet/run-fleet-http-smoke.php"
  "tests/fleet/run-geo-integration.php"
  "docker/fleet/config.docker.php"
  "config.sample.php"
  "permissions.php"
  "lib/render.php"
  "install.php"
)
for file in "${FILES[@]}"; do
  "$PHP_BIN" -l "$ROOT/$file" >/dev/null
  echo "OK  $file"
done
echo "All ${#FILES[@]} fleet PHP files passed syntax lint."
