#!/usr/bin/env python3
"""Build a buffered Tehran+Alborz .poly from the same Iran OSM PBF used for import."""
from __future__ import annotations
import argparse, hashlib, json, os, subprocess, sys, tempfile, shutil
from datetime import datetime, timezone
from pathlib import Path

try:
    from pyproj import Transformer
    from shapely.geometry import GeometryCollection, MultiPolygon, Polygon, mapping, shape
    from shapely.ops import transform, unary_union
    try:
        from shapely import make_valid
    except ImportError:
        make_valid = lambda geometry: geometry.buffer(0)
except ImportError as exc:
    raise SystemExit("Missing Python packages. Install shapely and pyproj.") from exc

ALIASES = {
    "tehran": {"tehran", "tehran province", "استان تهران", "تهران"},
    "alborz": {"alborz", "alborz province", "استان البرز", "البرز"},
}
BUFFER_METERS = 2000
MIN_AREA_M2 = 5_000_000_000
MAX_AREA_M2 = 50_000_000_000

def normalize_name(value: str) -> str:
    value = value.strip().lower().replace("ي", "ی").replace("ك", "ک")
    return " ".join(value.split())

def feature_names(properties: dict) -> set[str]:
    names = set()
    for key, value in properties.items():
        key_text = str(key).lower()
        if (key_text == "name" or key_text.startswith("name:")
                or key_text in {"official_name", "short_name", "alt_name"}):
            if isinstance(value, str) and value.strip():
                names.add(normalize_name(value))
    return names

def polygon_parts(geometry):
    if isinstance(geometry, Polygon):
        return [geometry]
    if isinstance(geometry, MultiPolygon):
        return list(geometry.geoms)
    if isinstance(geometry, GeometryCollection):
        result = []
        for item in geometry.geoms:
            result.extend(polygon_parts(item))
        return result
    return []

def write_ring(handle, ring) -> None:
    for x, y in ring.coords:
        handle.write(f"  {x:.7f} {y:.7f}\n")
    handle.write("END\n")

def write_poly(path: Path, geometry) -> None:
    parts = polygon_parts(geometry)
    if not parts:
        raise RuntimeError("Buffered boundary contains no polygon geometry.")
    with path.open("w", encoding="ascii", newline="\n") as handle:
        handle.write("tehran-alborz-buffered-osm\n")
        hole_index = 0
        for index, polygon in enumerate(parts, start=1):
            handle.write(f"{index}\n")
            write_ring(handle, polygon.exterior)
            for interior in polygon.interiors:
                hole_index += 1
                handle.write(f"!{hole_index}\n")
                write_ring(handle, interior)
        handle.write("END\n")

def sha256_file(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()

def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("iran_pbf", type=Path)
    parser.add_argument("output_poly", type=Path)
    parser.add_argument("--force", action="store_true")
    args = parser.parse_args()
    pbf, output = args.iran_pbf.resolve(), args.output_poly.resolve()
    metadata_path = Path(str(output) + ".metadata.json")
    if not pbf.is_file() or pbf.stat().st_size == 0:
        raise SystemExit(f"OSM PBF not found or empty: {pbf}")
    if output.exists() and not args.force:
        raise SystemExit(f"Refusing to overwrite existing polygon: {output}")
    if not shutil.which("ogr2ogr") or not shutil.which("osmium"):
        raise SystemExit("GDAL ogr2ogr and osmium-tool are required to extract province boundaries.")

    with tempfile.TemporaryDirectory(prefix="fleet-boundary-") as temp_dir:
        filtered_pbf = Path(temp_dir) / "iran-administrative-boundaries.osm.pbf"
        raw_geojson = Path(temp_dir) / "iran-administrative-boundaries.geojson"
        geojson = Path(temp_dir) / "iran-admin-level-4-projected.geojson"
        filter_run = subprocess.run(
            ["osmium", "tags-filter", "-o", str(filtered_pbf), str(pbf), "r/boundary=administrative"],
            capture_output=True, text=True,
        )
        if filter_run.returncode != 0:
            raise RuntimeError("osmium tags-filter failed: " + (filter_run.stderr.strip()[-1800:] or str(filter_run.returncode)))
        export_run = subprocess.run(
            ["osmium", "export", str(filtered_pbf), "-o", str(raw_geojson), "--attributes=id,type"],
            capture_output=True, text=True,
        )
        if export_run.returncode != 0:
            raise RuntimeError("osmium export failed: " + (export_run.stderr.strip()[-1800:] or str(export_run.returncode)))
        if not raw_geojson.is_file() or raw_geojson.stat().st_size == 0:
            raise RuntimeError("No administrative boundary areas were exported.")
        command = [
            "ogr2ogr", "-f", "GeoJSON", "-t_srs", "EPSG:32639", "-makevalid",
            "-where", "boundary = 'administrative' AND admin_level = '4'",
            str(geojson), str(raw_geojson),
        ]
        run = subprocess.run(command, capture_output=True, text=True)
        if run.returncode != 0:
            raise RuntimeError("ogr2ogr reprojection/filter failed: " + (run.stderr.strip()[-1800:] or str(run.returncode)))
        if not geojson.is_file() or geojson.stat().st_size == 0:
            raise RuntimeError("No admin_level=4 province boundaries were exported.")

        collection = json.loads(geojson.read_text(encoding="utf-8"))
        selected = {"tehran": [], "alborz": []}
        candidates = []
        for feature in collection.get("features", []):
            properties = feature.get("properties") or {}
            names = feature_names(properties)
            candidates.extend(sorted(names))
            for province, aliases in ALIASES.items():
                if names.intersection(aliases):
                    geometry = shape(feature["geometry"])
                    if not geometry.is_valid:
                        geometry = make_valid(geometry)
                    parts = polygon_parts(geometry)
                    if parts:
                        selected[province].append({
                            "geometry": unary_union(parts),
                            "osm_id": properties.get("@id", properties.get("osm_id", properties.get("id"))),
                            "osm_type": properties.get("@type", "relation"),
                            "names": sorted(names),
                        })

        for province in ("tehran", "alborz"):
            if len(selected[province]) != 1:
                preview = ", ".join(sorted(set(candidates))[:80])
                raise RuntimeError(
                    f"Expected exactly one {province} province boundary, found "
                    f"{len(selected[province])}. Available names: {preview}"
                )

        combined = unary_union([selected["tehran"][0]["geometry"], selected["alborz"][0]["geometry"]])
        area_m2 = float(combined.area)
        if not (MIN_AREA_M2 <= area_m2 <= MAX_AREA_M2):
            raise RuntimeError(f"Combined province area is implausible ({area_m2 / 1e6:.0f} km2).")
        buffered = combined.buffer(BUFFER_METERS)
        if not buffered.is_valid:
            buffered = make_valid(buffered)
        to_wgs84 = Transformer.from_crs("EPSG:32639", "EPSG:4326", always_xy=True)
        buffered_wgs84 = transform(to_wgs84.transform, buffered)

        output.parent.mkdir(parents=True, exist_ok=True)
        temp_poly, temp_meta = Path(str(output) + ".part"), Path(str(metadata_path) + ".part")
        write_poly(temp_poly, buffered_wgs84)
        metadata = {
            "generated_at_utc": datetime.now(timezone.utc).isoformat(),
            "source": "OpenStreetMap Iran Geofabrik PBF; boundary=administrative, admin_level=4",
            "license": "ODbL-1.0; attribution: © OpenStreetMap contributors",
            "source_pbf": pbf.name,
            "source_pbf_sha256": sha256_file(pbf),
            "source_crs": "EPSG:32639",
            "output_crs": "EPSG:4326",
            "buffer_meters": BUFFER_METERS,
            "unbuffered_area_km2": round(area_m2 / 1_000_000, 3),
            "provinces": {
                key: {"osm_id": selected[key][0]["osm_id"], "osm_type": selected[key][0]["osm_type"], "matched_names": selected[key][0]["names"]}
                for key in ("tehran", "alborz")
            },
        }
        temp_meta.write_text(json.dumps(metadata, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
        geojson_output = output.with_suffix(".geojson")
        temp_geojson = Path(str(geojson_output) + ".part")
        geojson_document = {
            "type": "FeatureCollection",
            "features": [{
                "type": "Feature",
                "properties": {
                    "coverage_code": "tehran-alborz-v1",
                    "source_pbf_sha256": metadata["source_pbf_sha256"],
                    "metadata_json": json.dumps(metadata, ensure_ascii=False, separators=(",", ":")),
                },
                "geometry": mapping(buffered_wgs84),
            }],
        }
        temp_geojson.write_text(json.dumps(geojson_document, ensure_ascii=False), encoding="utf-8")
        os.replace(temp_poly, output)
        os.replace(temp_meta, metadata_path)
        os.replace(temp_geojson, geojson_output)
        print(json.dumps(metadata, ensure_ascii=False, indent=2))
    return 0

if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except (RuntimeError, ValueError, OSError, json.JSONDecodeError) as error:
        print(f"boundary extraction failed: {error}", file=sys.stderr)
        raise SystemExit(2)
