#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""نگهبان بازسازی r3 بستهٔ ۱٫۶۳٫۱۳ — «ترو شد، بعد فالس شد» هرگز برنگردد.

ریشهٔ رخداد (۲۰۲۶-۱۲-۱۴):
    در گام ۳ مستند، کاربر `Test-Path "$ROOT\\tools\\hardware-inventory\\…"` را زد و True
    گرفت، بعد در یک پنجرهٔ تازهٔ PowerShell `Test-PowerShellFiles.ps1 -Root "$ROOT"` را
    زد و به‌جای اجرا فقط `Root:` دید. `$ROOT` در آن پنجره تعریف نشده بود و پارامتر
    `$Root` اجباری بود، پس PowerShell منتظر مقدار ماند.

این تست چهار چیز را ماشینی قفل می‌کند:
  ۱) `Test-PowerShellFiles.ps1` پارامتر اجباری ندارد و مسیر پیش‌فرض را از محل خودش
     پیدا می‌کند؛ خروجی موفقش خط `0 problems` دارد.
  ۲) دامنهٔ پیش‌فرض فقط فایل‌های ماژول است (تا روی سامانهٔ زنده خروجی «۰ problems» بدهد)
     و `-All` برای کل سامانه هست.
  ۳) سه فایل درون دامنهٔ ماژول انکودینگ/خط‌پایان درست دارند (BOM برای .ps1 فارسی،
     CRLF برای .cmd).
  ۴) مستندها عدد کهنهٔ حجم/هش ندارند و هر بلوک دارای `$ROOT` خودش آن را تعریف می‌کند.

اجرا: python3 tests/test_hwi_release_r3_static.py
"""

from __future__ import annotations

import re
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
CHECKER = ROOT / "tools/hardware-inventory/Test-PowerShellFiles.ps1"
EXACT = ROOT / "docs/HARDWARE-INVENTORY-EXACT-STEPS-FA.md"
STEP = ROOT / "docs/HARDWARE-INVENTORY-STEP-BY-STEP-FA.md"
INSTALL_NOTE = ROOT / "00-INSTALL-1.63.13-FA.txt"

# اعداد کهنه‌ای که در r2 داخل مستندهای بسته بود (حجم/هش ساخت قبلی).
STALE_NUMBERS = ("1562161", "ff75a92f4c7db64b5a85f3644b774b976f9613ebe4a7d9ffe515009884a061bb", "39894316")


class CheckerScriptContractTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls) -> None:
        cls.raw = CHECKER.read_bytes()
        cls.text = cls.raw.decode("utf-8-sig")

    def test_the_root_parameter_is_not_mandatory(self) -> None:
        # This is the exact defect: Mandatory made PowerShell prompt "Root:".
        self.assertNotIn("Mandatory = $true", self.text)
        self.assertNotIn("Mandatory=$true", self.text)
        self.assertIn("[string]$Root = ''", self.text)

    def test_root_defaults_to_the_app_root_two_levels_up(self) -> None:
        self.assertIn("$PSScriptRoot", self.text)
        self.assertIn("Split-Path -Parent (Split-Path -Parent $PSScriptRoot)", self.text)

    def test_default_scope_is_the_module_and_all_is_available(self) -> None:
        self.assertIn("[switch]$All", self.text)
        self.assertIn("tools\\hardware-inventory", self.text)
        self.assertIn("modules\\hardware-inventory", self.text)
        self.assertIn("tools\\publish-agent-release.ps1", self.text)
        self.assertIn("INSTALL-INVENTORY.cmd", self.text)
        # the publish\win-x64 copy of the agent package must not pollute the default run
        self.assertIn("-notmatch '\\\\publish\\\\'", self.text)

    def test_success_line_says_zero_problems(self) -> None:
        self.assertIn("'0 problems'", self.text)
        self.assertIn("exit 0", self.text)
        self.assertIn("exit 1", self.text)

    def test_file_is_utf8_bom_and_crlf_only(self) -> None:
        self.assertTrue(self.raw.startswith(b"\xef\xbb\xbf"))
        self.assertEqual(self.raw.count(b"\r\n"), self.raw.count(b"\n"))

    def test_no_fancy_punctuation_that_breaks_ansi_consoles(self) -> None:
        for ch in ("\u2014", "\u00ab", "\u00bb", "\u2190", "\u2192"):
            self.assertNotIn(ch, self.text)


DEPLOY = ROOT / "tools/hardware-inventory/Deploy-ToDomain.ps1"


class DeployWithoutGroupPolicyModuleTests(unittest.TestCase):
    """r4 — `Get-GPO is not recognized` روی سرور بدون RSAT نباید اجرا را قطع کند.

    بازخورد کارفرما (گام ۵): پوشه‌ها و اشتراک‌ها ساخته شدند، بعد اسکریپت با
    «The term 'Get-GPO' is not recognized» تمام شد و `gpmc.msc` هم روی آن سرور نبود.
    """

    @classmethod
    def setUpClass(cls) -> None:
        cls.raw = DEPLOY.read_bytes()
        cls.text = cls.raw.decode("utf-8-sig")

    def test_group_policy_module_is_checked_before_use(self) -> None:
        self.assertIn("Get-Module -ListAvailable -Name GroupPolicy", self.text)
        # the module is imported only when it exists
        self.assertRegex(self.text, r"if \(\$hasGpoModule\) \{\s+Import-Module GroupPolicy")

    def test_get_gpo_only_runs_inside_the_try_block_after_the_guard(self) -> None:
        guard = self.text.index("$hasGpoModule")
        get_gpo = self.text.index("Get-GPO -Name $GpoName")
        self.assertGreater(get_gpo, guard)
        # every Get-GPO/New-GPO call sits in a try/catch so it can never be fatal
        before = self.text[:get_gpo]
        self.assertIn("try {", before[before.rindex("else {"):])

    def test_missing_module_prints_the_install_commands(self) -> None:
        self.assertIn("Rsat.GroupPolicy.Management.Tools~~~~0.0.1.0", self.text)
        self.assertIn("Install-WindowsFeature GPMC", self.text)

    def test_manual_gpmc_steps_stay_available(self) -> None:
        self.assertIn("gpmc.msc", self.text)
        self.assertIn("Group Policy Objects <- New", self.text)

    def test_config_hint_is_valid_php(self) -> None:
        # '\\SERVER\hwi-inbox$' in PHP single quotes is ONE backslash + server:
        # the script must double the backslashes for the printed config.php line.
        self.assertIn("$uncInboxPhp = $uncInbox.Replace('\\', '\\\\')", self.text)
        self.assertIn("inbox_dir' => '$uncInboxPhp'", self.text)
        # the old broken output printed a single-backslash path
        self.assertNotIn("'inbox_dir' => '$uncInbox'", self.text)

    def test_version_line_is_trimmed(self) -> None:
        self.assertIn(".Trim()", self.text)
        self.assertNotIn("(Join-Path $TicketRoot 'VERSION') -Raw))", self.text)

    def test_file_is_utf8_bom_and_crlf_only(self) -> None:
        self.assertTrue(self.raw.startswith(b"\xef\xbb\xbf"))
        self.assertEqual(self.raw.count(b"\r\n"), self.raw.count(b"\n"))

    def test_exact_steps_are_agent_first_and_do_not_prescribe_collector_gpo(self) -> None:
        text = EXACT.read_text(encoding="utf-8")
        self.assertIn("TicketHardwareInventory", text)
        self.assertIn("HTTPS", text)
        self.assertIn("۳ تا ۵ رایانه", text)
        self.assertIn("Inbox پیش‌فرض خاموش", text)
        self.assertNotIn("Group Policy Objects <- New", text)
        self.assertNotIn("Everyone", text.split("## ج) گسترش دامنه", 1)[-1])

    def test_docs_do_not_present_http_or_public_collector_write_as_the_main_route(self) -> None:
        for path in (EXACT, STEP, ROOT / "docs/HARDWARE-INVENTORY-MASS-DEPLOY-FA.md"):
            text = path.read_text(encoding="utf-8")
            self.assertNotIn("http://SERVER/", text)
            self.assertNotIn("Domain Computers: Change", text)
        full = (ROOT / "docs/HARDWARE-INVENTORY-1.63.13-END-TO-END-FA.md").read_text(encoding="utf-8")
        self.assertIn("HTTPS با گواهی معتبر", full)
        self.assertIn("توکن اختصاصی هر رایانه", full)


class InScopeEncodingTests(unittest.TestCase):
    def test_install_cmd_is_crlf_only(self) -> None:
        raw = (ROOT / "INSTALL-INVENTORY.cmd").read_bytes()
        self.assertEqual(raw.count(b"\r\n"), raw.count(b"\n"), "INSTALL-INVENTORY.cmd must be CRLF")

    def test_persian_tools_have_a_bom_and_crlf(self) -> None:
        for rel in (
            "tools/publish-agent-release.ps1",
            "tools/hardware-inventory/Update-DocFieldCounts.ps1",
        ):
            raw = (ROOT / rel).read_bytes()
            self.assertTrue(raw.startswith(b"\xef\xbb\xbf"), f"{rel} needs a UTF-8 BOM")
            self.assertEqual(raw.count(b"\r\n"), raw.count(b"\n"), f"{rel} must be CRLF")


class DocTruthTests(unittest.TestCase):
    def test_no_stale_size_or_hash_in_the_guides(self) -> None:
        for path in (EXACT, STEP, INSTALL_NOTE):
            text = path.read_text(encoding="utf-8")
            for number in STALE_NUMBERS:
                self.assertNotIn(number, text, f"{path.name} still quotes {number}")

    def test_hash_is_verified_against_the_sidecar_not_a_baked_constant(self) -> None:
        for path in (EXACT, STEP):
            text = path.read_text(encoding="utf-8")
            self.assertIn(".sha256", text, f"{path.name} must point at the .sha256 sidecar")
            # A 64-char hex literal inside the doc would go stale on the next rebuild.
            self.assertNotRegex(text, r"\b[0-9a-f]{64}\b", f"{path.name} embeds a package hash")

    def test_every_code_block_that_uses_root_defines_it(self) -> None:
        for path in (EXACT, STEP):
            text = path.read_text(encoding="utf-8")
            blocks = re.findall(r"```(?:powershell)?\n(.*?)```", text, re.S)
            for block in blocks:
                if "$ROOT" in block and not re.search(r"\$ROOT\s*=", block.split("\n")[0]):
                    # allowed only when the same block (or its first line) defines it
                    self.assertRegex(
                        block,
                        r"\$ROOT\s*=",
                        f"{path.name}: a block uses $ROOT without defining it:\n{block[:120]}",
                    )

    def test_exact_steps_runs_the_health_checker_and_expects_zero_problems(self) -> None:
        text = EXACT.read_text(encoding="utf-8")
        self.assertIn("Test-PowerShellFiles.ps1", text)
        self.assertIn("0 problems", text)

    def test_step_by_step_doc_tracks_r6_install_path_and_transport_policy(self) -> None:
        text = STEP.read_text(encoding="utf-8")
        self.assertIn("20261204-r6", text)
        self.assertIn("START-HERE.cmd", text)
        self.assertIn("HTTPS معتبر", text)
        self.assertIn("Inbox", text)
        self.assertNotIn("39894309", text)
        self.assertNotIn("http://SERVER/", text)

    def test_install_note_names_both_release_assets_and_tls_requirement(self) -> None:
        text = INSTALL_NOTE.read_text(encoding="utf-8")
        self.assertIn("ticket-update-1.63.13-hardware-inventory-cumulative-20261204-r6.zip", text)
        self.assertIn("HardwareInventory.Agent-1.63.13-win-x64.zip", text)
        self.assertIn(".sha256", text)
        self.assertIn("HTTPS معتبر", text)
        self.assertNotIn("بدون گواهی", text)

    def test_exact_steps_summary_table_has_no_ellipsis(self) -> None:
        text = EXACT.read_text(encoding="utf-8")
        start = text.index("# خلاصهٔ یک‌صفحه‌ای")
        summary = text[start:]
        self.assertNotIn("...", summary.replace("Updating policy...", ""))
        self.assertNotIn("…", summary)


if __name__ == "__main__":
    unittest.main(verbosity=2)
