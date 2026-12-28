#!/usr/bin/env python3
"""Static guard for the Hardware Inventory profile extraction (1.63.13).

The module promises a complete identification sheet ("شناسنامه"): 79 fields of
which 57 are collected automatically (3 of them — the switch triple — may be
corrected by the operator) and 22 are filled by the administrator.
These checks fail if an automatic field silently loses its producer, if the two
collectors drift apart, or if a field-specific extraction fix is reverted.

Run: python3 tests/test_hardware_inventory_extraction_static.py
"""
import json
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
PROFILE = ROOT / "modules/hardware-inventory/Profile.php"
PAGE = ROOT / "modules/hardware-inventory/Page.php"
PS1 = ROOT / "modules/hardware-inventory/agent/Collect-HardwareInventory.ps1"
CS_COLLECTOR = ROOT / "modules/hardware-inventory/agent/HardwareInventory.Agent/InventoryCollector.cs"
CS_ENRICH = ROOT / "modules/hardware-inventory/agent/HardwareInventory.Agent/InventoryEnrichment.cs"
CS_TRANSPORT = ROOT / "modules/hardware-inventory/agent/HardwareInventory.Agent/InventoryTransport.cs"
API = ROOT / "api/hardware-inventory.php"

checks = 0
failures = []


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        failures.append(message)


def read(path):
    return path.read_text(encoding="utf-8")


profile_src = read(PROFILE)
page_src = read(PAGE)
ps1_src = read(PS1)
cs_src = read(CS_COLLECTOR)
enrich_src = read(CS_ENRICH)
transport_src = read(CS_TRANSPORT)
api_src = read(API)

# ---------------------------------------------------------------- catalog
match = re.search(r"hwi_profile_sections\(\): array.*?json_decode\(<<<'HWI_PROFILE_JSON'\s*(.*?)\s*HWI_PROFILE_JSON", profile_src, re.S)
check(match is not None, "catalog JSON not found in Profile.php")
sections = json.loads(match.group(1)) if match else []

auto_fields = [f["key"] for s in sections for f in s["fields"] if f.get("auto")]
manual_fields = [f["key"] for s in sections for f in s["fields"] if not f.get("auto")]
all_fields = auto_fields + manual_fields

check(len(all_fields) == 79, f"expected 79 profile fields, found {len(all_fields)}")
check(len(auto_fields) == 57, f"expected 57 automatic fields, found {len(auto_fields)}")
check(len(manual_fields) == 22, f"expected 22 manual fields, found {len(manual_fields)}")
editable_fields = [f["key"] for s2 in sections for f in s2["fields"] if f.get("editable")]
check(editable_fields == ["switch_name", "switch_ip", "switch_port"],
      f"the switch triple must be the only correctable automatic fields, found {editable_fields}")
check(len(set(all_fields)) == len(all_fields), "duplicate field key in the profile catalog")

# ------------------------------------------------- automatic value producer
values_block = re.search(r"\$values = \[(.*?)\n    \];", profile_src, re.S)
check(values_block is not None, "$values array not found in hwi_profile_auto_values()")
written = set(re.findall(r"'([a-z0-9_]+)' =>", values_block.group(1))) if values_block else set()
missing_writer = [k for k in auto_fields if k not in written]
check(not missing_writer, f"automatic fields with no producer: {missing_writer}")
extra_writer = [k for k in written if k not in auto_fields]
check(not extra_writer, f"non-catalog keys written by the collector: {extra_writer}")

# ------------------------------------------------------ provenance coverage
queries_block = re.search(r"\$fieldQueries = \[(.*?)\n    \];", profile_src, re.S)
check(queries_block is not None, "$fieldQueries absent")
covered = set(re.findall(r"'([a-z0-9_]+)'", queries_block.group(1))) if queries_block else set()
covered |= {item.strip("'") for item in re.findall(r"'ad_[a-z_]+'", profile_src)}
uncovered = [k for k in auto_fields if k not in covered]
check(not uncovered, f"automatic fields without provenance/status source: {uncovered}")

# --------------------------------------------- collector payload key parity
expected_sections = [
    "computer", "operating_system", "bios", "directory", "processors", "motherboards",
    "memory_modules", "physical_disks", "logical_disks", "network_adapters",
    "graphics_adapters", "monitors", "display_monitors", "printers", "pnp_devices",
    "audio_devices", "antivirus_products", "user_profile_count", "network_interfaces",
    "installed_software", "collection_status",
]
for key in expected_sections:
    check(key in ps1_src, f"PowerShell collector does not emit '{key}'")
    check(key in cs_src, f"C# collector does not emit '{key}'")

# ------------------------------------------------- extractor specific fixes
check("hwi_profile_os_version" in profile_src, "os_version de-duplication helper missing")
check("(Build ' . $build . ')" in profile_src, "os_version must not repeat the build number")
check("MemoryBytes" in profile_src, "profile no longer prefers registry GPU memory")
check("$value === 4294967295.0" in profile_src, "GPU AdapterRAM sentinel must be exact (0xFFFFFFFF), not a >= comparison")
check("function hwi_profile_last_editor" in profile_src and "u.id=p.updated_by" in profile_src
      and "current_user()" not in profile_src,
      "profile editor must come from stored attribution, not the viewing operator")
check("hwi_profile_jalali_date" in profile_src and "registry_date" in profile_src
      and "captured_at" in profile_src,
      "the automatic registration date must derive from the snapshot capture date")
check("function hwi_profile_auto_overrides" in profile_src and "function hwi_profile_apply_overrides" in profile_src,
      "the operator corrections on the switch triple have no storage path")
check("function hwi_profile_counts" in profile_src, "the field counters are not derived from the catalog")
page_src_extra = read(ROOT / "modules/hardware-inventory/Page.php")
check("name=\"profile_editable[" in page_src_extra and "'editable'" in page_src_extra,
      "the switch triple is not rendered as an editable automatic field")
check("hwi_profile_apply_overrides($autoValues, $profileAutoOverrides)" in page_src_extra,
      "the saved switch corrections are not applied to the identification sheet")
check("hwi_profile_apply_overrides($exportAutoValues, $exportOverrides)" in page_src_extra,
      "the Excel export ignores the saved switch corrections")
check("HardwareInformation.qwMemorySize" in ps1_src, "PowerShell GPU memory registry lookup missing")
check("HardwareInformation.qwMemorySize" in enrich_src, "Agent GPU memory registry lookup missing")
check("InventoryEnrichment.ApplyGpuMemory(gpu);" in cs_src, "Agent does not apply GPU memory enrichment")
check("Merge-AntivirusFallback" in ps1_src, "PowerShell Defender fallback missing")
check("InventoryEnrichment.DefenderFallback" in cs_src, "Agent Defender fallback missing")
check("'monitor' ) === false" in profile_src or "stripos((string) ($device['PNPClass'] ?? ''), 'monitor')" in profile_src,
      "PnP monitor fallback missing")
check("_field_notes" in profile_src, "per-field blank reasons are not reported")
check("hwi_profile_completeness" in profile_src, "profile completeness counter missing")
check("hwi_profile_completeness" in page_src, "profile page does not show the completeness counter")

# ------------------------------------------------------- transport contract
check('Guid.NewGuid().ToString("D")' in transport_src, "Agent nonce must be a canonical UUID (D format)")
check('ToString("N")' not in transport_src, "Agent nonce still uses the 32-char bare-hex format")
nonce_pattern = re.search(r"preg_match\('(/[^']*4\[0-9a-f\]\{3\}[^']*)'", api_src)
check(nonce_pattern is not None, "API nonce validation pattern not found")
check("agent_credentials_missing" in api_src, "API nonce rejection code changed")

# --------------------------------------------- import policy is independent of AD
views_src = read(ROOT / "modules/hardware-inventory/Views.php")
check("hwi_inbox_require_ad_host" in page_src, "inbox AD policy is not read from settings")
check("hwi_inbox_require_ad_host" in views_src, "settings page does not show the inbox AD policy")
check("save_inbox_policy" in page_src and "save_inbox_policy" in views_src, "inbox AD policy cannot be changed from the UI")
check("$adHosts === [] ? null" in page_src or "hwi_inbox_import(db(), $adChecked ? $adHosts : null" in page_src,
      "inbox import must not hard-fail when the directory is unavailable")
check("hwi_inbox_import(db(), $adChecked ? $adHosts : null" in page_src, "import still passes an empty host set")
check("hardware_inventory_previous_tokens SET expires_at=GREATEST" in (ROOT / "modules/hardware-inventory/DomainIntegration.php").read_text(encoding="utf-8"),
      "failed deployment does not extend the previous-token grace window")

# ------------------------------------------------ search index and API parity
ingest_src = read(ROOT / "modules/hardware-inventory/Ingest.php")
check("search_text" in ingest_src, "snapshots are stored without a search index")
check("MATCH(sx.search_text)" in page_src, "list search still scans the JSON payload")
check("ft_hwi_snapshot_search" in read(ROOT / "migrations/049-hardware-inventory-search-index.sql"),
      "migration 049 does not create the search index")
check("049-hardware-inventory-search-index.sql" in read(ROOT / "schema.sql"),
      "schema.sql does not stamp migration 049")
check("--backfill-search" in read(ROOT / "tools/maintain-hardware-inventory.php"),
      "existing snapshots cannot be backfilled")

api_sections = set(re.findall(r"'([a-z_]+)'", re.search(r"\$arraySections = \[(.*?)\];", api_src, re.S).group(1)))
ingest_sections = set(re.findall(r"'([a-z_]+)'", re.search(r"\$arraySections = \[(.*?)\];", ingest_src, re.S).group(1)))
check(api_sections == ingest_sections,
      f"API and ingest validate different array sections: {sorted(api_sections ^ ingest_sections)}")

# -------------------------------------------------------- operational guards
check("hwi_module_throttle" in ingest_src, "heavy actions have no throttle")
check("$hwiRequireActionBudget" in page_src, "heavy actions do not use the throttle")
check("hwi_domain_session_rows" in page_src, "the full LDAP list is still parked in the session")
views = read(ROOT / "modules/hardware-inventory/Views.php")
check("hwi_cache_dir" not in views and "foreach (hwi_latest_snapshots($pdo)" in views,
      "software aggregate must read current snapshots without a cross-request cache")
check("taskkill /F /T /PID" in (ROOT / "modules/hardware-inventory/DomainIntegration.php").read_text(encoding="utf-8"),
      "timed-out PowerShell children are not killed")
check("hwi_sa_config" not in ingest_src, "dead standalone-config hook is still referenced")
entry_src = read(ROOT / "hardware-inventory.php")
check("/Page.php" in entry_src and "hardware_inventory_render_page()" in entry_src,
      "the module has no independent entry point")
index_src = read(ROOT / "index.php")
bridge_src = read(ROOT / "modules/hardware-inventory/LegacyRoutes.php")
check("hwi_redirect_retired_route();" in index_src and "function hwi_retired_destination" in bridge_src
      and "hardware-inventory.php" in bridge_src,
      "the legacy page=hardware-inventory links are no longer redirected")
check('href="hardware-inventory.php' in page_src or "hardware-inventory.php?" in page_src,
      "module links still point at index.php")
check((ROOT / "modules/hardware-inventory/.htaccess").is_file(), "module folder has no direct-access guard")
_conflicts = []
for _path in sorted((ROOT / "modules" / "hardware-inventory").glob("*.php")) + [
        ROOT / "hardware-inventory.php", ROOT / "index.php", ROOT / "lib" / "render.php",
        ROOT / "api" / "hardware-inventory.php"]:
    _text = _path.read_text(encoding="utf-8", errors="ignore")
    for _marker in ("<<<<<<<", ">>>>>>>", "\n=======\n"):
        if _marker in _text:
            _conflicts.append(str(_path.relative_to(ROOT)))
            break
check(_conflicts == [], "unresolved merge-conflict markers shipped in: " + ", ".join(_conflicts))
check("/lib/render.php" in entry_src and "xlsx-writer.php" in entry_src,
      "the module entry does not load the shared layout and Excel writer")
check("excel_download(" not in page_src.replace("hwi_excel_download(", ""),
      "the module still calls index.php's excel_download()")
check((ROOT / "modules/hardware-inventory/Export.php").is_file()
      and "hwi_excel_download" in read(ROOT / "modules/hardware-inventory/Export.php"),
      "module-local Excel export is missing")
views_src = read(ROOT / "modules/hardware-inventory/Views.php")
check("hwi_stream_csv('hardware-" not in views_src, "a report still streams CSV instead of Excel")
check(views_src.count("hwi_excel_download('hardware-") >= 4, "the four reports must all export xlsx")
check(":has(" not in page_src.split("@supports selector(:has(*))")[0].split(".hwi-cards>section:has")[0].replace(":has(*)", "")
      or "@supports selector(:has(*))" in page_src,
      ":has() must stay inside its own @supports block")
diag_src = read(ROOT / "modules/hardware-inventory/Diagnostics.php")
check("profiles', 'field_key" not in diag_src,
      "diagnostics still checks a column that hardware_inventory_profiles does not have")
check("reasons" in diag_src and "reasons" in page_src,
      "the blocked page no longer explains which check failed")
check("hwi_installation_status(db())" in page_src,
      "a partial installation would still crash instead of explaining itself")
check("assets.view" not in read(ROOT / "lib/render.php").split("$supportLinks = [];")[1][:400],
      "the retired شناسنامه‌های فنی menu entry is still rendered")

# -------------------------------- HTTPS-only deployment + certificate-free code signing
install_src = read(ROOT / "modules/hardware-inventory/agent/install.ps1")
deploy_src = read(ROOT / "modules/hardware-inventory/agent/deploy-via-smb.ps1")
domain_src = read(ROOT / "modules/hardware-inventory/DomainIntegration.php")
options_src = read(ROOT / "modules/hardware-inventory/agent/HardwareInventory.Agent/AgentOptions.cs")
program_src = read(ROOT / "modules/hardware-inventory/agent/HardwareInventory.Agent/Program.cs")
build_src = read(ROOT / "modules/hardware-inventory/agent/build-agent.ps1")

check("ExpectedPackageSha256" in install_src, "installer cannot verify a pinned package hash")
check("Get-FileHash -LiteralPath $sourceExe" in install_src, "installer does not hash the executable before installing")
check("Uri]::UriSchemeHttps" in install_src and "Plain HTTP is not supported" in install_src,
      "installer does not fail closed on non-HTTPS endpoints")
check("ValidatePattern(\"^[A-Fa-f0-9]{40}$\")" not in deploy_src, "deployment still mandates a signer certificate")
check("ExpectedPackageSha256" in deploy_src, "deployment does not pass the package hash")
check("Uri]::UriSchemeHttps" in deploy_src, "remote deployment does not require HTTPS")
check("Code Signing" not in domain_src, "deployment still demands a Code Signing certificate")
check("hwi_agent_allow_http" not in domain_src + api_src, "legacy HTTP policy can still enable Agent traffic")
check("AllowInsecureHttp" not in options_src + transport_src + install_src + deploy_src,
      "Agent still exposes a plaintext-HTTP escape hatch")
check("Uri.UriSchemeHttps" in transport_src, "Agent transport does not require HTTPS")
check("--print-payload" in program_src, "Agent has no standalone payload verification mode")
check("agent-manifest.json" in build_src, "build kit does not emit a manifest")

# ------------------------------------------------ regressions reported by the audit (1.63.13)
page_full = read(ROOT / "modules/hardware-inventory/Page.php")
ingest_full = read(ROOT / "modules/hardware-inventory/Ingest.php")
domain_full = read(ROOT / "modules/hardware-inventory/DomainIntegration.php")
entry_full = read(ROOT / "hardware-inventory.php")

check("$inboxResults = $_SESSION['hwi_inbox_results_once']" in page_full,
      "the inbox result card reads an undefined variable")
check("function_exists('excel_download')" not in page_full,
      "the device export still depends on index.php's excel_download()")
check("hwi_agent_package_ready()" in page_full and "function hwi_agent_package_ready" in domain_full,
      "the remote install button is not gated on a real Agent package")
check("mkdir($dir, 0775, true)" in ingest_full, "the collector inbox is never created")
check("hwi_is_https()" in page_full and "hwi_is_https()" in domain_full,
      "HTTPS detection is not centralised")
check("require_permission('hardware_inventory.manage')" in entry_full,
      "the self-test page does not require the manage permission")
check("hwi_stream_csv" not in read(ROOT / "modules/hardware-inventory/Views.php"),
      "the dead CSV streamer is still shipped")
migration_050 = sorted((ROOT / "migrations").glob("050-*.sql"))
check(migration_050 == [ROOT / "migrations/050-hardware-inventory-handovers.sql"],
      "migration 050 must be the hand-over table and nothing else")
check(all("DROP INDEX" not in item.read_text(encoding="utf-8") for item in migration_050),
      "migration 050 duplicates the index-drop that 049 already performs")
check("DROP INDEX ft_hwi_snapshot_payload" in
      read(ROOT / "migrations/049-hardware-inventory-search-index.sql"),
      "the legacy payload FULLTEXT is no longer dropped by any migration")
check("setting('hwi_snapshot_max', '0')" in ingest_full and "if ($cap > 0)" in ingest_full,
      "snapshots are still deleted without an explicit administrator choice")
check("save_retention" in page_full and "save_retention" in read(ROOT / "modules/hardware-inventory/Views.php"),
      "the retention policy has no UI")
check("captured_at=VALUES(captured_at)" in read(ROOT / "api/hardware-inventory.php"),
      "a repeated API payload does not refresh captured_at")
check("'unrecorded'" in read(ROOT / "modules/hardware-inventory/Diagnostics.php"),
      "diagnostics cannot distinguish an unrecorded-but-working migration")

# ------------------------------------- switch attachment fields (79-field sheet)
profile_json = json.loads(profile_src.split("<<<'HWI_PROFILE_JSON'\n", 1)[1].split("\nHWI_PROFILE_JSON", 1)[0])
section_titles = {sec["key"]: sec["title"] for sec in profile_json}
all_field_map = {f["key"]: f for sec in profile_json for f in sec["fields"]}
for switch_key, switch_label in (("switch_name", "نام سوییچ"), ("switch_ip", "آی‌پی سوییچ"), ("switch_port", "پورت متصل به سوییچ")):
    check(switch_key in all_field_map, f"the profile lost the field {switch_key}")
    check(all_field_map.get(switch_key, {}).get("label") == switch_label, f"{switch_key} label changed")
    check(all_field_map.get(switch_key, {}).get("auto") is True, f"{switch_key} must be filled from the collection")
    check(all_field_map.get(switch_key, {}).get("editable") is True, f"{switch_key} must stay correctable by the operator")
check("d_switch" in section_titles and section_titles.get("d_switch") == "اتصال به سوییچ",
      "the switch fields are not grouped in their own section")
check("ReadSwitchInfo" in cs_src and "switch=switchInfo" in cs_src,
      "the Windows Agent no longer sends the switch block the sheet reads")
check("MSFT_NetLldpData" in cs_src and "MSFT_NetLldpData" in ps1_src,
      "the two collectors disagree about where the switch data comes from")
check("Get-SwitchInfo" in ps1_src and "switch = $switchInfo" in ps1_src,
      "the PowerShell collector no longer sends the switch block")

# --------------------------------------------- 32-bit safe sizes (real run fix)
check("(float) $value" in profile_src and "(int) $value" not in profile_src.split("$bytes = static function")[1][:400],
      "the byte formatter casts to int again; 2 TB disks and 16 GB RAM overflow on 32-bit PHP")
check("$ramTotalBytes += (float) $ramRow['Capacity']" in profile_src and "'ram_total' => $ramTotalBytes > 0" in profile_src,
      "total RAM is summed as an integer and overflows")
check("barcode|bar code|بارکد" in profile_src.split("scannerNames[] = $name")[0][-400:],
      "a barcode reader is listed as a scanner as well")

# ---------------------------------------------------- migration/schema parity
core_sql = read(ROOT / "migrations/043-hardware-inventory-core.sql")
check("ft_hwi_snapshot_payload" not in core_sql,
      "migration 043 still creates the payload FULLTEXT index that 049/050 have to drop")
schema_sql = read(ROOT / "schema.sql")
check("search_text MEDIUMTEXT NULL" in schema_sql and "ft_hwi_snapshot_search" in schema_sql,
      "schema.sql and the migration path disagree about the search index")
check("ALTER TABLE hardware_inventory_snapshots ADD COLUMN search_text" in
      read(ROOT / "migrations/049-hardware-inventory-search-index.sql"),
      "migration 049 no longer adds the search column")
check("return $text === '' ? ' ' : $text;" in read(ROOT / "modules/hardware-inventory/Ingest.php"),
      "an empty payload stays pending in the search backfill forever")

# ------------------------------------ Request Center «سیستم مرتبط» stays fed
bridge = ROOT / "modules/hardware-inventory/AssetBridge.php"
check(bridge.is_file(), "the assets bridge (Request Center computer list) is missing")
bridge_src = read(bridge) if bridge.is_file() else ""
check("function hwi_assets_sync_enabled" in bridge_src and "setting('hwi_assets_sync', '1')" in bridge_src,
      "the assets bridge has no on/off setting")
check("DELETE FROM assets" not in bridge_src and "UPDATE assets SET asset_tag" not in bridge_src,
      "the assets bridge may delete or rename an existing system row")
check("hwi_assets_sync_payload($pdo, $payload)" in read(ROOT / "api/hardware-inventory.php"),
      "the agent ingest path no longer feeds the Request Center list")
check("hwi_assets_sync_payload($pdo, (array) ($valid['payload']" in read(ROOT / "modules/hardware-inventory/Ingest.php"),
      "the collector import path no longer feeds the Request Center list")
check("hwi_assets_sync_all" in read(ROOT / "modules/hardware-inventory/Page.php")
      and "save_assets_bridge" in read(ROOT / "modules/hardware-inventory/Views.php"),
      "the bridge has no UI (toggle / sync now)")

# -------------------------------------------------------- LLDP route selection and date normalization
check(r"root\StandardCimv2" in cs_src and 'QueryIn(@"\\\\.\\root\\StandardCimv2"' in cs_src,
      "Windows Agent must query MSFT_NetLldpData from root/StandardCimv2")
check('ManagementAddresses' in cs_src and 'ManagementAddressNeighbor' not in cs_src and 'LldpManagementAddress' not in cs_src
      and 'FirstIpv4' in cs_src and 'AddressFamily.InterNetwork' in cs_src,
      "Windows Agent must parse IPv4 from the actual ManagementAddresses array")
check('SELECT NextHop,InterfaceIndex,Metric1 FROM Win32_IP4RouteTable' in cs_src
      and 'SELECT InterfaceIndex,MACAddress FROM Win32_NetworkAdapterConfiguration' in cs_src
      and 'adapterIndex!=defaultInterfaceIndex.Value' in cs_src,
      "Windows Agent must get the route interface and MAC from that same interface")
check('matched_default_interface' in cs_src and 'RecordLldpSelection' in cs_src
      and 'NormalizeMac(Get(row,"ChassisId")?.ToString())==targetMac' in cs_src
      and 'selected_chassis_id_matches_target_mac' in cs_src
      and 'single_neighbor_chassis_mac_mismatch' in cs_src
      and 'multiple_neighbors_no_interface_or_chassis_mac_match' in cs_src and 'string Pick(' not in cs_src,
      "Windows Agent must compare a valid ChassisId with the route-interface MAC, use one LLDP row, and report selection/mismatch")
check('info["source"]="gateway"' in cs_src and 'NormalizeWmiDates(os,"InstallDate","LastBootUpTime")' in cs_src
      and 'ManagementDateTimeConverter.ToDateTime' in cs_src and 'yyyy-MM-dd' in cs_src,
      "Windows Agent must label gateway fallback correctly and emit ISO WMI dates")
check('Get-WmiObject -Class Win32_IP4RouteTable' in ps1_src and 'Legacy gateway lookup failed' in ps1_src,
      "PowerShell collector needs a Windows 7-compatible default-route fallback")
check("Get-CimInstance -Namespace 'root/StandardCimv2'" in ps1_src
      and "Get-LldpValue $best @('ManagementAddress', 'ManagementAddresses')" in ps1_src,
      "PowerShell LLDP namespace and ManagementAddresses lookup must remain intact")
# Preserve the PowerShell chassis-MAC matcher that the user already approved;
# selection safety is handled by interface filtering and explicit status, not by
# rewriting the PowerShell MAC normalization/comparison.
check('function Normalize-HwiMac' not in ps1_src and "'matched_chassis_mac'" in ps1_src
      and "$chassis -eq $adapterMac" in ps1_src
      and "$chassis -eq (($info.gateway_mac) -replace '[^0-9A-Fa-f]', '').ToUpperInvariant()" in ps1_src
      and 'multiple_neighbors_no_interface_or_mac_match' in ps1_src
      and 'elseif (@($rows).Count -eq 1)' in ps1_src
      and "if ($null -eq $best -and @($rows).Count -gt 0)" not in ps1_src
      and "if ($info.management_ip -eq '' -and $info.system_name -ne ''" not in ps1_src,
      "PowerShell must preserve its approved MAC logic, avoid silent first-row fallback, and decouple gateway fallback from system_name")
check("?: $usableIp($switch['gateway_ip'] ?? '')" in profile_src,
      "profile switch_ip must fall back to the payload gateway after LLDP and adapter gateway")
extract_start = page_src.find("if ($hwiAction === 'extract_profiles')")
extract_end = page_src.find("if ($hwiAction === 'save_retention')", extract_start if extract_start >= 0 else 0)
extract_src = page_src[extract_start:extract_end] if extract_start >= 0 and extract_end >= 0 else ""
check('hardware_inventory_snapshots' in extract_src and "'snapshot_id' => $snapshotId" in extract_src
      and '$withoutSnapshot' in extract_src and '$withoutData' in extract_src
      and 'INSERT INTO hardware_inventory_profiles' not in extract_src,
      "manual extraction must require usable snapshots, log their IDs, and not create empty profiles")
check("['system_name', 'management_ip', 'gateway_ip', 'port_id', 'port_description']" in ingest_src
      and 'WHERE id>? ORDER BY id LIMIT ' in ingest_src and 'search_text=? WHERE id=?' in ingest_src,
      "switch values must be searchable and the bounded backfill must rebuild existing non-empty rows")

# ---------------------------------------------------------------- reporting
if failures:
    print(f"FAIL — {len(failures)} of {checks} checks failed")
    for item in failures:
        print("  -", item)
    sys.exit(1)

print(f"PASS — {checks} checks: 79 profile fields (57 automatic / 22 manual) all have a producer,"
      " both collectors agree, and the extraction fixes are in place.")
