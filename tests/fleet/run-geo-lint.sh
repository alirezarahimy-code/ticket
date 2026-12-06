#!/usr/bin/env bash
set -Eeuo pipefail
ROOT="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"
command -v bash >/dev/null 2>&1 || { echo "bash is required" >&2; exit 2; }
command -v python3 >/dev/null 2>&1 || { echo "python3 is required" >&2; exit 2; }
command -v node >/dev/null 2>&1 || { echo "node is required" >&2; exit 2; }

bash -n geo-service/import/import-osm-tehran-alborz.sh
bash -n geo-service/import/build-valhalla-graph.sh
bash -n scripts/vendor-maplibre.sh
bash -n scripts/vendor-map-fonts.sh
bash -n tests/fleet/run-geo-staging-check.sh
python3 - <<'PY'
import ast
from pathlib import Path
ast.parse(Path("geo-service/import/extract-tehran-alborz-boundary.py").read_text(encoding="utf-8"))
print("Python syntax: PASS")
PY
node --input-type=module --check < assets/fleet-map.js
echo "Fleet geo shell/Python/JavaScript syntax checks: PASS"
