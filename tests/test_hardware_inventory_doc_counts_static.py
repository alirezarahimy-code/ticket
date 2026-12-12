#!/usr/bin/env python3
"""The Persian documents must quote the same field counts as Profile.php.

The identification sheet is a contract (79 fields). Three of them are the switch
triple: they are collected automatically and may be corrected by the operator.
Typing those numbers by hand is what made the docs say 51/28 while the code said
57/22, so this guard reads the catalog and compares it with every sentence that
quotes a count.

Run: python3 tests/test_hardware_inventory_doc_counts_static.py
"""
import json
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
PROFILE = ROOT / "modules/hardware-inventory/Profile.php"

PERSIAN = "۰۱۲۳۴۵۶۷۸۹"


def persian(value: int) -> str:
    return "".join(PERSIAN[int(d)] for d in str(value))


def counts() -> tuple[int, int, int]:
    source = PROFILE.read_text(encoding="utf-8")
    match = re.search(r"<<<'HWI_PROFILE_JSON'\s*(.*?)\s*HWI_PROFILE_JSON", source, re.S)
    if match is None:
        raise SystemExit("catalog JSON not found in Profile.php")
    sections = json.loads(match.group(1))
    fields = [f for s in sections for f in s["fields"]]
    auto = [f for f in fields if f.get("auto")]
    manual = [f for f in fields if not f.get("auto")]
    return len(fields), len(auto), len(manual)


def main() -> int:
    total, auto, manual = counts()
    failures: list[str] = []
    if total != 79:
        failures.append(f"the catalog has {total} fields, the contract is 79")
    if auto + manual != total:
        failures.append("the automatic and manual halves do not add up")

    documents = sorted((ROOT / "docs").rglob("*.md")) + [ROOT / "modules/hardware-inventory/README-FA.md"]
    checked = 0
    for path in documents:
        text = path.read_text(encoding="utf-8")
        for pattern, expected in (
            (r"۷۹ فیلد = (\d+) خودکار \+ (\d+) دستی", (auto, manual)),
            (r"(\d+) فیلد خودکار و (\d+) فیلد دستی", (auto, manual)),
        ):
            for match in re.finditer(pattern, text):
                checked += 1
                found = tuple(int("".join(str(PERSIAN.index(ch)) for ch in group)) for group in match.groups())
                if found != expected:
                    failures.append(
                        f"{path.relative_to(ROOT)}: says {found[0]}/{found[1]}, the catalog says {expected[0]}/{expected[1]}"
                    )
        # Any stray sentence that still quotes the retired pair is a defect as well.
        for stale in ("۵۱ خودکار", "۲۸ دستی", "۵۱ فیلد خودکار"):
            if stale in text and path.name != "REVIEW-FA-1.63.13-CODE-AUDIT.md":
                failures.append(f"{path.relative_to(ROOT)}: still quotes the retired count «{stale}»")

    if failures:
        print(f"FAIL — {len(failures)} issues")
        for item in failures:
            print("  -", item)
        return 1
    print(f"PASS — 79 profile fields ({auto} automatic / {manual} manual) are quoted consistently in {checked} sentences.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
