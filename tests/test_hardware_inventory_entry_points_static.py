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
legacy_list = re.search(r"in_array\(\$legacyHardwareInventoryPage, \[([^\]]+)\]", index_src)
redirected = {item.strip().strip("'\"") for item in legacy_list.group(1).split(",")} if legacy_list else set()
for legacy in ("inventory", "asset", "asset-history", "inventory-diagnostics"):
    check(legacy in redirected, f"legacy page «{legacy}» is not redirected to the module")
check("$legacyHardwareInventoryPage === 'assets'" in index_src,
      "the legacy assets page is not redirected to the module")
check("header('Location: hardware-inventory.php'" in index_src,
      "the legacy identification pages no longer redirect to hardware-inventory.php")
check("in_array($legacyHardwareInventoryPage, ['inventory', 'asset', 'asset-history', 'inventory-diagnostics'], true)"
      in index_src, "the redirect list for legacy pages changed unexpectedly")
check("SELECT hostname FROM assets WHERE id = ?" in index_src,
      "the legacy asset id is no longer mapped to a hostname before redirecting")
check("SELECT id FROM hardware_inventory_agents" in index_src,
      "the redirect no longer maps the hostname to an inventory agent")

# 2) No menu / search entry may point at a legacy sheet or a legacy list.
check("index.php?page=assets" not in search_src, "global search still links to the removed asset page")
check("'url' => 'index.php?page=inventory'" not in search_src, "global search still links to the legacy inventory list")
check("hardware-inventory.php?view=computers" in search_src, "global search has no entry for the module's computer list")
check("'perm' => 'hardware_inventory.view'" in search_src,
      "the search entry requires a legacy permission instead of hardware_inventory.view")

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
