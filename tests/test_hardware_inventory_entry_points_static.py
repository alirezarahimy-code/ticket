#!/usr/bin/env python3
"""Single entry point for the identification sheet (1.63.13).

The legacy «شناسنامه‌های فنی» screens (list, editor, history, per-asset detail and the
old extractor diagnostics) were replaced by the Hardware Inventory module. This guard
fails if a legacy page starts rendering again, if a menu/search entry points at one, or
if the module stops being the only surface that owns the sheet.

Run: python3 tests/test_hardware_inventory_entry_points_static.py
"""
from __future__ import annotations

import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
INDEX = ROOT / "index.php"
SEARCH = ROOT / "global-search.php"
MODULE = ROOT / "hardware-inventory.php"
PAGE = ROOT / "modules" / "hardware-inventory" / "Page.php"

checks = 0
failures: list[str] = []


def check(condition: bool, message: str) -> None:
    global checks
    checks += 1
    if not condition:
        failures.append(message)


def read(path: Path) -> str:
    return path.read_text(encoding="utf-8")


index_src = read(INDEX)
search_src = read(SEARCH)
module_src = read(MODULE)
page_src = read(PAGE)

# 1) Every legacy route that rendered a second identification sheet is redirected.
routes = read(PAGE.parent / 'LegacyRoutes.php')
legacy_list = re.search(r"\$retired = \[([^\]]+)\]", routes)
redirected = set(re.findall(r"'([^']+)'", legacy_list.group(1))) if legacy_list else set()
for legacy in ("assets", "asset", "inventory", "asset-history", "inventory-diagnostics", "domain-scan"):
    check(legacy in redirected, f"legacy route not retired: {legacy}")
check("hwi_redirect_retired_route();" in index_src and "header('Location: ' . $destination, true, 303)" in routes, "legacy redirect not wired")
check("if (!in_array($method, ['GET','HEAD'], true)) return '';" in routes and 'http_response_code(405)' in routes, "legacy writes must not replay")
check("SELECT hostname FROM assets WHERE id = ?" in routes and "$stmt->execute([$id])" in routes, "old ID is not resolved safely")
check("'&q=' . rawurlencode($hostname)" in routes and "'&id='" not in routes, "no old ID forwarded as HWI ID")
check("require_permission('hardware_inventory.view')" in routes and "!user_can($viewer, 'assets.view')" in routes and "!is_global_ticket_role" in routes,
      "old hostnames must only be disclosed to authorized viewers")
check("index.php?page=assets" not in search_src and "'url' => 'index.php?page=inventory'" not in search_src, "legacy search destination")
hwi = next((line for line in search_src.splitlines() if "'special' => 'hardware_inventory'" in line), '')
check("'url' => 'hardware-inventory.php'" in hwi, "wrong inventory search destination")
check("if ($special === 'hardware_inventory') return hwi_route_allowed($searchUser);" in index_src and
      "user_can($user, 'hardware_inventory.view')" in routes, "search path bypasses inventory permission")

# 3) The module stays the only shell that renders the profile.
check("hardware_inventory.view" in page_src, "the module page no longer checks hardware_inventory.view")
check("hwi_profile_sections()" in page_src or "hwi_profile_sections()" in read(ROOT / "modules/hardware-inventory/Views.php"),
      "the module no longer renders the profile catalog")

# 4) The legacy tables are not dropped by anything the package ships.
migration_text = "\n".join(p.read_text(encoding="utf-8") for p in sorted((ROOT / "migrations").glob("*.sql")))
for table in ("assets", "asset_profiles", "asset_history_events", "asset_relations"):
    check(f"DROP TABLE `{table}`" not in migration_text and f"DROP TABLE {table}" not in migration_text,
          f"a migration drops the legacy table {table}")

# 5) The Request Center keeps its computer list (bridge exists and is wired).
bridge = ROOT / "modules" / "hardware-inventory" / "AssetBridge.php"
check(bridge.is_file(), "the assets bridge is missing")
check("hwi_assets_sync_payload($pdo, $payload)" in read(ROOT / "api/hardware-inventory.php"),
      "agent ingest no longer feeds the Request Center computer list")

# 6) The audit tool for legacy tables ships and never drops anything itself.
audit = ROOT / "tools" / "legacy-asset-tables-audit.php"
check(audit.is_file(), "the legacy-table audit tool is missing")
if audit.is_file():
    audit_src = read(audit)
    check("--sql" in audit_src and "RENAME TABLE" in audit_src, "the audit tool cannot print the rename/drop script")
    check("DROP TABLE assets" in audit_src and "هرگز" in audit_src,
          "the audit tool does not warn that assets must never be dropped")

if failures:
    print(f"FAIL — {len(failures)} of {checks} checks failed")
    for item in failures:
        print("  -", item)
    sys.exit(1)

print(f"PASS — {checks} checks: one entry point for the identification sheet, legacy pages redirected, "
      "search and menu clean, Request Center list still fed.")
