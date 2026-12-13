#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""نگهبان «نصب یک‌خطی Collector» — ساده‌کردن استخراج.

کارفرما گفت «خیلی پیچیده شده استخراج» و «هر کسی هم باید بتواند کار کند». راه
حل: Collector محلی به هیچ توکن و گواهی و سرویسی نیاز ندارد؛ تنها ورودی‌اش مسیر
پوشهٔ ورودی است و همان را می‌شود از خود سامانه پرسید.

این تست قفل می‌کند:
  ۱) اسکریپت یک‌خطی وجود دارد و «صفر پیکربندی» است (هیچ AgentId/توکن/گواهی).
  ۲) مسیر پیکربندی را از سامانه می‌پرسد، Collector را از سامانه می‌گیرد،
     وظیفهٔ زمان‌بندی می‌سازد و یک‌بار همین حالا اجرا می‌کند.
  ۳) سامانه یک نقطهٔ پایانی کوچک برای همین پرسش دارد و **فقط** با مجوز مدیریت.
  ۴) اسکریپت از مسیر ماژول دانلود می‌شود، نه از `tools/` (که Apache بسته است).
  ۵) کارت «ساده‌ترین راه» با فرمان کپی‌شدنی در فهرست رایانه‌ها هست.
"""

from __future__ import annotations

import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
SCRIPT = ROOT / "tools" / "hardware-inventory" / "one-line-collector.ps1"
ENTRY = ROOT / "hardware-inventory.php"
VIEWS = ROOT / "modules" / "hardware-inventory" / "Views.php"
PAGE = ROOT / "modules" / "hardware-inventory" / "Page.php"
TOOLS_HTACCESS = ROOT / "tools" / ".htaccess"


class OneLineCollectorTest(unittest.TestCase):
    def test_script_exists_and_needs_no_credentials(self) -> None:
        self.assertTrue(SCRIPT.is_file(), "اسکریپت یک‌خطی نیست")
        body = SCRIPT.read_text(encoding="utf-8")
        # «صفر پیکربندی»: پارامتر اجباری امنیتی نباید وجود داشته باشد.
        self.assertNotIn("Mandatory=$true", body, "اسکریپت نباید ورودی اجباری بخواهد")
        # فقط خطوط کد بررسی می‌شوند؛ در توضیحات عمداً نوشته‌ایم که این‌ها لازم نیستند.
        code = "\n".join(
            line for line in body.splitlines() if not line.lstrip().startswith("#") and line.strip()
        )
        for needle in ("AgentId", "TokenSecureString", "RequireSignedAgent"):
            self.assertNotIn(needle, code, f"اسکریپت به {needle} وابسته شده است")
        # مسیر از سامانه پرسیده می‌شود.
        self.assertIn("hwi_collector_setup=1", body)
        self.assertIn("inbox_path", body)
        # Collector از سامانه گرفته می‌شود (نه فایل دستی).
        self.assertIn("download=collector", body)
        # وظیفهٔ زمان‌بندی + اجرای فوری + پیام روشن.
        self.assertIn("Register-ScheduledTask", body)
        self.assertIn("Unregister-ScheduledTask", body)  # دستور حذف هم داده می‌شود
        self.assertIn("SYSTEM", body)
        # $args یک متغیر خودکار PowerShell است؛ استفاده از آن سکوت‌آمیز خراب می‌شود.
        self.assertNotIn("$args =", body, "متغیر خودکار $args بازنویسی شده است")
        self.assertIn("$psArgs", body)

    def test_server_endpoint_is_minimal_and_permission_gated(self) -> None:
        entry = ENTRY.read_text(encoding="utf-8")
        self.assertIn("hwi_collector_setup", entry)
        start = entry.index("if (isset($_GET['hwi_collector_setup']))")
        body = entry[start : start + 4200]  # the token branch made the block longer
        # بدون مجوز مدیریت اجرا نشود.
        self.assertIn("require_permission('hardware_inventory.manage')", body)
        # هیچ داده‌ای از ناوگان لو نرود؛ فقط مسیر و نسخه.
        for leaked in ("hardware_inventory_agents", "hostname", "SELECT"):
            self.assertNotIn(leaked, body, f"نقطهٔ پایانی دادهٔ اضافه لو می‌دهد: {leaked}")
        self.assertIn("inbox_path", body)
        self.assertIn("collector_url", body)
        self.assertIn("application/json", body)

    def test_script_is_served_by_the_module_not_by_tools(self) -> None:
        views = VIEWS.read_text(encoding="utf-8")
        self.assertIn("'oneliner' =>", views)
        self.assertIn("one-line-collector.ps1", views)
        # tools/ عمداً بسته است؛ اگر باز شود، کل ابزارها عمومی می‌شوند.
        self.assertIn("Require all denied", TOOLS_HTACCESS.read_text(encoding="utf-8"))
        page = PAGE.read_text(encoding="utf-8")
        self.assertIn("download=oneliner", page)
        self.assertIn("data-hwi-copy=\"hwi-one-line\"", page)

    def test_the_easy_way_is_visible_on_the_computers_tab(self) -> None:
        page = PAGE.read_text(encoding="utf-8")
        self.assertIn("ساده‌ترین راه: یک خط روی هر رایانه", page)
        self.assertIn("irm \"", page)
        # راه‌ها مقایسه شده‌اند تا کاربر بداند کدام را انتخاب کند.
        for way in ("یک خط (بالا)", "بارگذاری دستی JSON", "Agent ویندوز"):
            self.assertIn(way, page, f"مقایسهٔ راه‌ها بدون «{way}»")
        # پیام روشن وقتی پوشهٔ ورودی مسیر محلی است (رایانه‌های دیگر نمی‌توانند بنویسند).
        self.assertIn("پوشهٔ مشترک (UNC)", page)


class AgentReleaseToolingTest(unittest.TestCase):
    """بستهٔ ۳۳ مگابایتی Agent در مخزن نمی‌گنجد؛ باید Release شود و تأییدپذیر باشد."""

    def test_publishers_exist_and_refuse_bad_input(self) -> None:
        py = ROOT / "tools" / "publish-agent-release.py"
        ps = ROOT / "tools" / "publish-agent-release.ps1"
        self.assertTrue(py.is_file())
        self.assertTrue(ps.is_file())
        py_src = py.read_text(encoding="utf-8")
        ps_src = ps.read_text(encoding="utf-8")
        # هر دو باید اندازهٔ غیرمنتظره/بستهٔ اشتباه را رد کنند و هش بسازند.
        for src, label in ((py_src, "py"), (ps_src, "ps1")):
            self.assertIn("sha256", src.lower(), label)
        self.assertIn("MIN_BYTES", py_src)
        self.assertIn("minBytes", ps_src)
        self.assertIn("HardwareInventory.Agent.exe", py_src)
        self.assertIn("HardwareInventory.Agent.exe", ps_src)
        # تگ پایدار تا لینک ثابت بماند.
        self.assertIn("agent-1.63.13-win-x64", py_src)
        self.assertIn("agent-1.63.13-win-x64", ps_src)
        # یادداشت انتشار با جای‌نگهدار هش.
        notes = (ROOT / "downloads" / "AGENT-RELEASE-NOTES-FA.md").read_text(encoding="utf-8")
        self.assertIn("__SHA256__", notes)
        self.assertIn("Collector", notes)

    def test_a_client_pc_can_learn_the_inbox_without_a_login_cookie(self) -> None:
        # require_login() redirects to the login page, and a client PC has no
        # session. The one-liner therefore never worked off-server. A signed,
        # expiring token is the fix, and it must be verified, not trusted.
        entry = ENTRY.read_text(encoding="utf-8")
        start = entry.index("if (isset($_GET['hwi_collector_setup']))")
        body = entry[start : start + 3200]
        self.assertIn("hwi-setup|", body)                  # domain separation
        self.assertIn("hash_hmac('sha256'", body)
        self.assertIn("hash_equals", body)                 # timing-safe compare
        self.assertIn("7 * 24 * 3600", body)               # bounded lifetime
        # A bad token must be refused before any data is produced.
        self.assertIn("403", body)

        page = (ROOT / "modules" / "hardware-inventory" / "Page.php").read_text(encoding="utf-8")
        self.assertIn("hwi-setup|", page, "کارت صفحه توکن امضا نمی‌سازد")
        self.assertIn("?t=", page)

        script = (ROOT / "tools" / "hardware-inventory" / "one-line-collector.ps1").read_text(encoding="utf-8")
        self.assertIn("$SetupKey", script)
        self.assertIn("Get-CimInstance Win32_Process", script)  # recover URL from the invoking command line
        self.assertIn("مجوز نصب", script)                        # explains the 403/302 case

    def test_the_agent_package_has_one_entry_point_that_needs_no_arguments(self) -> None:
        agent = ROOT / "modules" / "hardware-inventory" / "agent"
        cmd = agent / "START-HERE.cmd"
        ps1 = agent / "START-HERE.ps1"
        self.assertTrue(cmd.is_file(), "START-HERE.cmd نیست")
        self.assertTrue(ps1.is_file(), "START-HERE.ps1 نیست")
        self.assertTrue((agent / "HowToInstall-FA.txt").is_file(), "راهنمای ساده نیست")

        batch = cmd.read_text(encoding="utf-8")
        self.assertIn("START-HERE.ps1", batch)
        self.assertIn("chcp 65001", batch)  # Persian text must not become mojibake
        self.assertIn("pause", batch)       # a double-clicked window must not vanish

        script = ps1.read_text(encoding="utf-8")
        # The whole point: no mandatory parameter, the server address is asked for.
        self.assertIn("Read-Host", script)
        self.assertNotIn("[Parameter(Mandatory=$true)]", script)
        # It must take Administrator rights by itself.
        self.assertIn("-Verb RunAs", script)
        self.assertIn("WindowsBuiltInRole]::Administrator", script)
        # And it must fail with an explanation, never with a raw stack trace.
        self.assertIn("Stop-Here", script)
        self.assertIn("START-HERE.log", script)
        # The truncated-download case (the 25 MB upload cap trap) is caught early.
        self.assertIn("20MB", script)
        # Collector fallback exists, because the Agent needs a token and not everyone has one.
        self.assertIn("UseCollector", script)
        # $args is automatic in PowerShell; overwriting it breaks silently.
        self.assertNotIn("$args =", script)
        self.assertNotIn("$args ", script)

    def test_the_readme_states_the_measured_exe_size_not_a_guess(self) -> None:
        # A wrong number here is how the user ended up with a 79 MB exe after being
        # told it was a 34 MB single file. The measured size comes from CI.
        readme = (ROOT / "modules" / "hardware-inventory" / "agent" / "README-FA.md").read_text(encoding="utf-8")
        self.assertIn("۳۹٬۸۹۴٬۳۱۱", readme)
        self.assertNotIn("تک‌فایل و خودکفا", readme)

    def test_the_signed_url_does_not_produce_a_double_question_mark(self) -> None:
        # ?view=settings&download=oneliner already opened the query. Appending
        # "?t=.." produced ".../oneliner?t=..&k=..", which Apache treats as a
        # filename, so the endpoint never ran and the user got HTML.
        page = (ROOT / "modules" / "hardware-inventory" / "Page.php").read_text(encoding="utf-8")
        self.assertIn("$hwiSetupSep", page)
        self.assertIn("str_contains($hwiSetupScript, '?')", page)
        # and no line may concatenate the script with a literal '?' any more
        self.assertNotIn("$hwiSetupScript . '?t='", page)

    def test_powershell_commands_are_never_shown_in_persian_digits(self) -> None:
        # fa_digits_text() rewrote t=1797193279 into t=۱۷۹7193279 in the copied
        # command, and PowerShell cannot parse Persian digits.
        fa = (ROOT / "lib" / "fa-digits.php").read_text(encoding="utf-8")
        self.assertIn("irm", fa)
        self.assertIn("Invoke-", fa)
        self.assertIn("powershell", fa)
        # the exemption must be narrow: it needs a command-shaped line
        self.assertIn("https?:", fa)

    def test_domain_deployment_supports_hundreds_of_computers(self) -> None:
        # 200 PCs cannot be installed by hand. There must be a mass path.
        script = ROOT / "tools" / "hardware-inventory" / "Deploy-ToDomain.ps1"
        self.assertTrue(script.is_file(), "اسکریپت استقرار گروهی نیست")
        body = script.read_text(encoding="utf-8")
        self.assertIn("New-SmbShare", body)          # creates the shares
        self.assertIn("Install-HardwareInventory.ps1", body)
        self.assertIn("-ToolsShare", body)
        self.assertIn("icacls", body)                # permissions are set explicitly
        self.assertIn("Computers", body)             # direct push without GPO
        self.assertIn("WhatIf", body)                # dry run before touching 200 PCs
        self.assertNotIn("$args =", body, "$args خودکار است")
        # CRLF, like every Windows script in this package
        raw = script.read_bytes()
        self.assertEqual(raw.count(b"\n") - raw.count(b"\r\n"), 0)

    def test_windows_scripts_use_crlf_line_endings(self) -> None:
        # cmd.exe reads an LF-only .cmd unreliably (labels and blocks fail), and
        # PowerShell shows a stray character in some consoles. A double-clicked
        # installer must not depend on the editor that produced it.
        for name in ("START-HERE.cmd", "START-HERE.ps1"):
            path = ROOT / "modules" / "hardware-inventory" / "agent" / name
            raw = path.read_bytes()
            bare_lf = raw.count(b"\n") - raw.count(b"\r\n")
            self.assertEqual(bare_lf, 0, f"{name} must use CRLF, found {bare_lf} bare LF")

    def test_persian_powershell_files_start_with_a_utf8_bom(self) -> None:
        # This is what actually broke Deploy-ToDomain.ps1 on the operator's
        # machine: Windows PowerShell 5.1 assumes ANSI without a BOM, so the
        # Persian text became mojibake and the parser reported
        # "Missing closing '}'" at unrelated lines.
        targets = [
            ROOT / "tools" / "hardware-inventory" / "Deploy-ToDomain.ps1",
            ROOT / "tools" / "hardware-inventory" / "one-line-collector.ps1",
            ROOT / "modules" / "hardware-inventory" / "agent" / "START-HERE.ps1",
        ]
        for path in targets:
            raw = path.read_bytes()
            has_persian = any(0x0600 <= b <= 0x06FF for b in raw.decode("utf-8", "ignore").encode("utf-8"))
            self.assertTrue(raw.startswith(b"\xef\xbb\xbf"), f"{path.name} needs a UTF-8 BOM")
            # And no em-dash or guillemets: they render as garbage on an ANSI console
            # and have broken the parser before.
            text = raw.decode("utf-8-sig")
            for ch in ("\u2014", "\u00ab", "\u00bb", "\u2190", "\u2192"):
                self.assertNotIn(ch, text, f"{path.name} contains {ch!r} which breaks ANSI consoles")

    def test_the_one_line_input_opts_out_of_browser_digit_conversion(self) -> None:
        # assets/fa-digits.js rewrites every text input after load. Without the
        # opt-out the copied command carried Persian digits even though the
        # server-side exemption was correct. Both defences must exist.
        page = (ROOT / "modules" / "hardware-inventory" / "Page.php").read_text(encoding="utf-8")
        line = [l for l in page.splitlines() if "hwi-one-line" in l and "value=" in l][0]
        self.assertIn('data-fa-digits="off"', line)
        # and the copy handler re-normalises as a second net
        self.assertIn("faDigitsToLatin", page)

    def test_the_agent_package_ships_no_debug_symbols_and_is_compressed(self) -> None:
        workflow = ROOT / ".github" / "workflows" / "hardware-inventory-agent-release.yml"
        src = workflow.read_text(encoding="utf-8")
        # The 79 MB unpacked executable was the real cause of the "34 MB zip" surprise.
        self.assertIn("EnableCompressionInSingleFile=true", src)
        self.assertIn("DebugType=none", src)
        self.assertIn("debug symbols leaked", src)
        self.assertIn("START-HERE.cmd is missing", src)

    def test_the_readme_does_not_claim_the_exe_is_a_plain_single_file(self) -> None:
        readme = (ROOT / "modules" / "hardware-inventory" / "agent" / "README-FA.md").read_text(encoding="utf-8")
        # It used to say "تک‌فایل و خودکفا", which is what confused the user.
        self.assertIn("self-contained", readme)
        self.assertIn("%TEMP%", readme)
        self.assertIn("START-HERE.cmd", readme)

    def test_the_agent_source_uses_no_reserved_keyword_as_a_json_key(self) -> None:
        # «switch» is a C# keyword; as an anonymous-object member it fails to
        # compile unless escaped with @, and the JSON key must stay "switch"
        # because Profile.php reads $payload['switch'].
        collector = (ROOT / "modules" / "hardware-inventory" / "agent"
                     / "HardwareInventory.Agent" / "InventoryCollector.cs")
        src = collector.read_text(encoding="utf-8")
        bare = [line.strip() for line in src.splitlines()
                if "switch=switchInfo" in line and "@switch" not in line]
        self.assertEqual(bare, [], "کلید switch بدون @ در C# کامپایل نمی‌شود")
        self.assertIn("@switch=switchInfo", src, "کلید JSON باید همان switch بماند")
        profile = (ROOT / "modules" / "hardware-inventory" / "Profile.php").read_text(encoding="utf-8")
        self.assertIn("$payload['switch']", profile)

    def test_a_github_workflow_builds_the_agent_without_a_local_machine(self) -> None:
        workflow = ROOT / ".github" / "workflows" / "hardware-inventory-agent-release.yml"
        self.assertTrue(workflow.is_file(), "workflow ساخت Agent نیست")
        src = workflow.read_text(encoding="utf-8")
        # باید روی runner ویندوزی و با dotnet publish بسازد، نه با آپلود دستی.
        self.assertIn("runs-on: windows-latest", src)
        self.assertIn("dotnet publish", src)
        self.assertIn("PublishSingleFile=true", src)
        # و به همان تگ پایدار بچسباند + هش کنارش بگذارد.
        self.assertIn("agent-1.63.13-win-x64", src)
        self.assertIn("gh release upload", src)
        self.assertIn(".sha256", src)
        # اگر ساخت شکست خورد، بستهٔ ناقص منتشر نشود.
        self.assertIn("too small", src)
        # متن Release باید از هشِ واقعی ساخته شود، نه placeholder دستی.
        self.assertIn("__SHA256__", src)
        self.assertIn("gh release edit", src)

    def test_the_release_notes_send_people_to_the_simple_way_first(self) -> None:
        notes = (ROOT / "downloads" / "AGENT-RELEASE-NOTES-FA.md").read_text(encoding="utf-8")
        self.assertIn("ساده‌ترین راه", notes)
        self.assertIn("بدون توکن", notes)


if __name__ == "__main__":
    unittest.main(verbosity=2)
