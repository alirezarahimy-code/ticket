#!/usr/bin/env python3
"""Dashboard, extra reports and the hand-over form (1.63.13).

Locks the three additions of this round: the dashboard view, the three new Excel
reports and the printable hand-over form (with its stored record). Fails if a view is
unreachable from the tabs, if a report stops producing xlsx, or if the print layout
loses the signatures that make the paper form valid.

Run: python3 tests/test_hardware_inventory_dashboard_handover_static.py
"""
from __future__ import annotations

import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
VIEWS = ROOT / "modules/hardware-inventory/Views.php"
PAGE = ROOT / "modules/hardware-inventory/Page.php"
DASHBOARD = ROOT / "modules/hardware-inventory/Dashboard.php"
HANDOVER = ROOT / "modules/hardware-inventory/Handover.php"
MIGRATION = ROOT / "migrations/050-hardware-inventory-handovers.sql"
SCHEMA = ROOT / "schema.sql"

checks = 0
failures: list[str] = []


def check(condition: bool, message: str) -> None:
    global checks
    checks += 1
    if not condition:
        failures.append(message)


def read(path: Path) -> str:
    return path.read_text(encoding="utf-8")


views = read(VIEWS)
page = read(PAGE)
dashboard = read(DASHBOARD) if DASHBOARD.is_file() else ""
handover = read(HANDOVER) if HANDOVER.is_file() else ""

# ---- tabs and dispatch
check("'dashboard' => 'داشبورد'" in views, "the dashboard tab is missing")
check("'handover' => 'فرم تحویل'" in views, "the hand-over tab is missing")
check("'dashboard' => hwi_view_dashboard($pdo)" in views, "the dashboard view is not rendered")
check("'handover' => hwi_view_handover($pdo, $viewer, $canManage)" in views, "the hand-over view is not rendered")
check("'dashboard', 'guide', 'software', 'reports', 'audit', 'settings', 'handover'" in page,
      "the new views are not reachable after the computer list")
check("hwi_view_handover($pdo, $viewer, $canManage)" in views and "view=handover&amp;print=" in handover,
      "the hand-over form cannot be reprinted")

# ---- dashboard content
for needle, label in (
    ("کل رایانه‌ها", "total computers"),
    ("هرگز وصل نشده", "never-connected computers"),
    ("برداشت‌های ذخیره‌شده", "stored snapshots"),
    ("میانگین کامل‌بودن", "average completeness"),
    ("سیستم‌عامل‌ها", "operating system breakdown"),
    ("مدل دستگاه‌ها", "device model breakdown"),
):
    check(needle in dashboard, f"the dashboard lost its {label} card")
check(dashboard.count("try {") >= 5, "dashboard queries are not individually guarded")
# Distributions must come from the profile extractor, not a raw JSON path, so the
# dashboard and the identification sheet can never disagree about a computer.
check("hwi_profile_auto_values($payload)" in dashboard,
      "the dashboard no longer uses the profile extractor for its distributions")
check("JSON_EXTRACT" not in dashboard,
      "a dashboard distribution went back to a raw JSON path (drifts from the sheet)")
check("$data['model_top'] = $distribute(" in dashboard, "the device-model card is not built")
check("$data['os_top'] = $distribute(" in dashboard, "the operating-system card is not built")
check("$data['manufacturer_top'] = $distribute(" in dashboard, "the manufacturer card is not built")
check("preg_replace('/^Microsoft\\s+/i'" in dashboard,
      "the OS card no longer merges «Microsoft Windows …» with «Windows …»")
check("hwi_dashboard_styles()" in dashboard, "dashboard styles are missing")

# The three distributions must be three separate cards, not two squeezed columns,
# and the Collector intake must sit under them as one full-width strip.
check(dashboard.count("class=\"hwi-card hwi-dist-card ") >= 1 and "hwi-dist-grid" in dashboard,
      "the three distributions are not rendered as three separate cards")
check("'hwi-dist-os'" in dashboard and "'hwi-dist-model'" in dashboard and "'hwi-dist-vendor'" in dashboard,
      "the three distribution cards do not have their own classes")
check("hwi-collector-strip" in dashboard, "the Collector intake is not a landscape strip under the cards")
check("hwi-strip-grid" in dashboard and dashboard.count("hwi-strip-cell") >= 4,
      "the Collector strip does not lay its figures out horizontally")
check(".hwi-dist-grid{display:grid;grid-template-columns:repeat(3" in dashboard,
      "the three cards are not laid out side by side")

# Opening the module must land on the dashboard, not on a blank identification form.
check("if ($hwiView === '' && $selectedId === 0 && !$hwiHasAction)" in page
      and "$hwiView = 'dashboard';" in page,
      "opening hardware-inventory.php does not land on the dashboard")

# ---- new reports: xlsx only, listed in the UI
for report in ("network", "incomplete", "events"):
    check(f"'{report}' => hwi_report_" in views, f"report «{report}» is not dispatched")
    check(re.search(rf"\['{report}', '[^']+'", views) is not None, f"report «{report}» is not listed in the reports tab")
check("hwi_excel_download(" in dashboard, "the new reports do not produce xlsx files")
check("hwi_csv" not in dashboard and "text/csv" not in dashboard, "a new report still produces CSV")
check("'network', 'incomplete', 'events'" in views, "the report download whitelist does not accept the new reports")

# ---- hand-over form: record + print
check(MIGRATION.is_file(), "migration 050 (hand-over forms) is missing")
migration_src = read(MIGRATION) if MIGRATION.is_file() else ""
check("CREATE TABLE IF NOT EXISTS hardware_inventory_handovers" in migration_src,
      "the hand-over table is not created")
check("UNIQUE KEY uq_hwi_handover_form (form_number)" in migration_src, "form numbers are not unique")
check("ON DELETE CASCADE" in migration_src, "hand-over rows are not tied to their computer")
check("hardware_inventory_handovers" in read(SCHEMA), "schema.sql does not create the hand-over table")
check("'050-hardware-inventory-handovers.sql'" in read(ROOT / "modules/hardware-inventory/Diagnostics.php"),
      "the installation status does not know migration 050")

for fn in ("hwi_handover_context", "hwi_handover_record", "hwi_handover_list", "hwi_handover_get", "hwi_handover_print_document", "hwi_view_handover"):
    check(f"function {fn}(" in handover, f"{fn}() is missing")
check("@page{size:A4" in handover, "the printed form is not A4")
check(handover.count("تحویل‌گیرنده</b>") == 1 and "تحویل‌دهنده / واحد فناوری اطلاعات" in handover,
      "the printed form lost its signature boxes")
check("window.print()" in handover, "the printed form has no print trigger")
# CSP: script-src 'self' 'nonce-…' drops an inline script or onclick without the nonce,
# which is why the print button did nothing on a real install.
check("csp_nonce()" in handover and "nonce=\"" in handover,
      "the print page does not take the CSP nonce (its script would be blocked)")
# Any real attribute is `onclick="`, never inside the explanatory comment.
check('onclick="' not in handover,
      "the print button still uses an onclick attribute (blocked by the CSP)")
check('id="hwi-handover-print"' in handover, "the print button has no id for its nonce'd handler")
check("document.fonts.ready" in handover, "the form prints before its webfonts are ready")
# B Titr for headings, B Nazanin for body text, with bundled fallbacks.
check('"B Titr"' in handover, "the printed headings are not set in B Titr")
check('"B Nazanin"' in handover, "the printed body text is not set in B Nazanin")
check("assets/fonts/Samim-Regular.woff2" in handover and "assets/fonts/Shabnam-Regular.woff2" in handover,
      "the print page has no bundled fallback font")
# The switch triple is auto-collected and correctable: it must not be read from the
# manual profile only, or the printed form stays blank on every collector-filled machine.
for key in ("switch_name", "switch_ip", "switch_port"):
    check(f"'{key}' => $value('{key}')" in handover,
          f"the printed form still reads {key} from the manual profile only (blank when collected)")
check(handover.count("@page{size:A4") == 1, "the print page declares @page more than once")
check("@media print" in handover, "the printed form has no print stylesheet")
check("شمارهٔ فرم" in handover, "the printed form has no form number")
check("تعهد تحویل‌گیرنده" in handover, "the printed form lost the recipient commitment text")
check("recipient_name" in handover and "recipient_personnel_number" in handover and "device_serial" in handover,
      "the form does not show the recipient and device details")

# ---- wiring in the page (POST + permission)
check("hwi_action\" value=\"save_handover\"" in handover, "the hand-over form does not post its data")
check("$hwiAction === 'save_handover'" in page, "the save action is not handled")
check("require_permission('hardware_inventory.manage')" in page.split("$hwiAction === 'save_handover'")[1][:200],
      "printing a form does not require the manage permission")
check("hwi_record_event(db(), $handoverAgentId, 'handover_printed'" in page,
      "printing a hand-over is not recorded in the event history")
check("persian_date" in handover, "the form date is not rendered in the Persian calendar")

# ---- printers: only real devices, shared one allowed
profile_src = read(ROOT / "modules/hardware-inventory/Profile.php")
for fn in ("hwi_printer_port_is_network", "hwi_printer_kind", "hwi_printer_is_virtual", "hwi_printer_kind_label", "hwi_printers_visible"):
    check(f"function {fn}(" in profile_src, f"{fn}() is missing from the printer filtering")
check("'portprompt:'" in profile_src and "'nul:'" in profile_src and "'onenote'" in profile_src,
      "the virtual-printer filter lost its port/name markers")
check("hwi_printers_visible($rows('printers'))" in profile_src,
      "the identification sheet does not use the shared printer filter")
check("hwi_printers_visible($rawPrinters)" in page, "the device detail page still lists every OS printer")
check("'printers' => ['چاپگرها'" not in page, "the raw printer table is still rendered unfiltered")
check("چاپگر مجازی سیستم‌عامل" in page, "the detail page does not explain the hidden virtual printers")
check("hwi_printer_kind_label($printer)" in page, "the printer table has no physical/shared column")

# ---- software export: compact by default
check("function hwi_report_software(PDO $pdo): never" in views, "the software report is missing")
software = views.split("function hwi_report_software(PDO $pdo): never")[1].split("function hwi_report_stale")[0]
check("$mode = (string) ($_GET['mode'] ?? 'summary');" in software,
      "the software export does not default to the compact per-computer sheet")
check("['رایانه', 'تعداد نرم‌افزار', 'نرم‌افزارها (نام و نسخه)']" in software,
      "the compact software sheet lost its three columns")
check("'apps'" in software and "'detail'" in software, "the two alternative software exports are missing")
check("SORT_FLAG_CASE" in software and "SORT_NATURAL" in software, "the software list is not sorted naturally")
check("'apps', 'بر اساس نرم‌افزار'" in views and "'detail', 'تفصیلی (هر نرم‌افزار یک ردیف)'" in views,
      "the reports tab does not offer the alternative software exports")
check("e($key) . '&amp;mode=' . e($mode)" in views, "the alternative exports are not reachable from the UI")

# ---- regression: KPI aliases must match the $data keys, and the year must not be a bool
check("AS agents_total" in dashboard and "AS agents_enabled" in dashboard,
      "the dashboard KPI aliases drifted from the $data keys (cards would stay zero)")
check("'agents_total' => 0" in dashboard and "array_key_exists($key, $data)" in dashboard,
      "the dashboard copies query columns by name; aliases and keys must stay identical")
check("AS agents_disabled" in dashboard, "the disabled counter alias is missing")
numbering = handover.split("function hwi_handover_next_number")[1].split("function hwi_handover_record")[0]
check("$year = $jalaliYear !== null && trim($jalaliYear) !== ''" in numbering,
      "the form-number year is overwritten by a boolean")
check("gregorian_to_jalali(" in numbering, "the form-number year no longer comes from the Persian calendar")

# ---- preview mirror: the same layout and no dead asset references -------------
PREVIEW = ROOT / "docs/hardware-inventory/preview"
if PREVIEW.is_dir():
    import os
    index_html = read(PREVIEW / "index.html")
    handover_html = read(PREVIEW / "handover.html")
    check(index_html.count("hwi-dist-card") == 3, "the preview dashboard does not show three separate distribution cards")
    check("hwi-collector-strip" in index_html, "the preview dashboard has no Collector strip")
    check("hwi-two-col" not in index_html, "the preview dashboard still uses the old two-column layout")
    check('id="hwi-preview-handover-print"' in index_html or 'id="hwi-preview-handover-print"' in handover_html,
          "the preview hand-over page has no print button id")
    check("window.print()" in handover_html, "the preview print button does not call window.print()")
    check('"B Titr"' in handover_html and '"B Nazanin"' in handover_html,
          "the preview form is not set in B Titr / B Nazanin")
    # Every relative asset the preview asks for must exist (fonts included); a wrong
    # number of ../ levels silently 404s and the page falls back to a default font.
    dead = []
    for page in (PREVIEW / "index.html", PREVIEW / "handover.html", PREVIEW / "shared.css"):
        text = read(page)
        for match in re.finditer(r'(?:href|src)="([^"#:]+)"', text):
            target = match.group(1)
            if target.startswith(("http", "//")):
                continue
            if not (page.parent / target).exists():
                dead.append(f"{page.name}: {target}")
        for match in re.finditer(r'url\("([^"]+)"\)', text):
            target = match.group(1)
            if target.startswith(("http", "data:", "//")):
                continue
            if not (page.parent / target).exists():
                dead.append(f"{page.name} css: {target}")
    check(not dead, f"the preview references files that do not exist: {dead[:4]}")

if failures:
    print(f"FAIL — {len(failures)} of {checks} checks failed")
    for item in failures:
        print("  -", item)
    sys.exit(1)

print(f"PASS — {checks} checks: dashboard, three new xlsx reports and the printable hand-over form are wired.")
