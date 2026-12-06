#!/usr/bin/env bash
set -Eeuo pipefail
VERSION="5.3.0"
ROOT="$(cd -- "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DEST="$ROOT/assets/fonts"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
command -v npm >/dev/null 2>&1 || { echo "npm is required for build-time font acquisition." >&2; exit 1; }
mkdir -p "$DEST"
npm pack "@fontsource/noto-sans-arabic@${VERSION}" --pack-destination "$TMP" --silent >/dev/null
ARCHIVE="$(find "$TMP" -maxdepth 1 -name '*.tgz' -print -quit)"
test -s "$ARCHIVE" || { echo "Pinned Noto Sans Arabic package was not produced." >&2; exit 1; }
tar -xzf "$ARCHIVE" -C "$TMP"
FILES=(
  noto-sans-arabic-arabic-400-normal.woff2
  noto-sans-arabic-arabic-700-normal.woff2
  noto-sans-arabic-latin-400-normal.woff2
  noto-sans-arabic-latin-700-normal.woff2
)
for file in "${FILES[@]}"; do
  source="$TMP/package/files/$file"
  test -s "$source" || { echo "Missing font asset: $file" >&2; exit 1; }
  install -m 0644 "$source" "$DEST/$file"
done
if test -s "$TMP/package/LICENSE"; then
  install -m 0644 "$TMP/package/LICENSE" "$DEST/OFL-1.1.txt"
elif test -s "$TMP/package/LICENSE.txt"; then
  install -m 0644 "$TMP/package/LICENSE.txt" "$DEST/OFL-1.1.txt"
else
  echo "OFL license missing from font package." >&2
  exit 1
fi
(cd "$DEST" && sha256sum "${FILES[@]}" OFL-1.1.txt > NOTO-SANS-ARABIC-SHA256SUMS)
echo "Noto Sans Arabic 5.3.0 vendored into assets/fonts"
