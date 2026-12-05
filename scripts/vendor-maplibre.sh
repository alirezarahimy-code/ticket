#!/usr/bin/env bash
set -euo pipefail

VERSION="6.20.0"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
DEST="$ROOT/assets/vendor/maplibre-gl"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

command -v npm >/dev/null 2>&1 || { echo "npm is required to vendor MapLibre GL JS." >&2; exit 1; }
mkdir -p "$DEST"
(
  cd "$TMP"
  npm pack "maplibre-gl@${VERSION}" --silent
)
ARCHIVE="$TMP/maplibre-gl-${VERSION}.tgz"
test -s "$ARCHIVE" || { echo "Pinned MapLibre archive was not produced." >&2; exit 1; }
tar -xzf "$ARCHIVE" -C "$TMP"
DIST="$TMP/package/dist"
for file in maplibre-gl.mjs maplibre-gl-worker.mjs maplibre-gl-shared.mjs maplibre-gl.css; do
  test -s "$DIST/$file" || { echo "Missing required MapLibre asset: $file" >&2; exit 1; }
  install -m 0644 "$DIST/$file" "$DEST/$file"
done
if test -s "$TMP/package/LICENSE.txt"; then
  install -m 0644 "$TMP/package/LICENSE.txt" "$DEST/LICENSE.txt"
elif test -s "$TMP/package/LICENSE"; then
  install -m 0644 "$TMP/package/LICENSE" "$DEST/LICENSE.txt"
else
  echo "MapLibre license file missing from npm package." >&2
  exit 1
fi
(
  cd "$DEST"
  sha256sum maplibre-gl.mjs maplibre-gl-worker.mjs maplibre-gl-shared.mjs maplibre-gl.css LICENSE.txt > SHA256SUMS
)
echo "MapLibre GL JS ${VERSION} vendored into assets/vendor/maplibre-gl"
