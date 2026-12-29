#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""Static security and release-contract checks for Hardware Inventory setup paths."""
from __future__ import annotations

import re
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
SCRIPT = ROOT / "tools/hardware-inventory/one-line-collector.ps1"
ENTRY = ROOT / "hardware-inventory.php"
ACCESS = ROOT / "modules/hardware-inventory/CollectorAccess.php"
PAGE = ROOT / "modules/hardware-inventory/Page.php"
VIEWS = ROOT / "modules/hardware-inventory/Views.php"
AGENT = ROOT / "modules/hardware-inventory/agent"
WORKFLOW = ROOT / "docs/hardware-inventory/history/hardware-inventory-agent-release-r6.yml.txt"  # historical Agent publisher contract
BUILDER = ROOT / "docs/hardware-inventory/history/build-release-1.63.13-r6.py.txt"
R13_BUILDER = ROOT / "tools/build_release_1_63_13.py"
TOOLS_HTACCESS = ROOT / "tools/.htaccess"


def read(path: Path) -> str:
    return path.read_text(encoding="utf-8-sig")


class CollectorBootstrapSecurityTests(unittest.TestCase):
    def test_legacy_collector_requires_short_lived_https_capability_and_server_path(self) -> None:
        source = read(SCRIPT)
        self.assertIn("$SetupStamp -le 0", source)
        self.assertRegex(source, r"\$SetupKey\s+-notmatch\s+'\^\[0-9a-fA-F\]\{64\}\$'")
        self.assertIn("hwi_collector_setup=1", source)
        self.assertIn("$InboxPath = [string]$probe.inbox_path", source)
        self.assertIn("$probe.inbox_usable", source)
        self.assertRegex(source, r"-notmatch '\^\(\?:\\\\\\\\\|//\)")
        self.assertIn("MaximumRedirection 0", source)
        self.assertIn("[Uri]::UriSchemeHttps", source)
        self.assertNotRegex(source, r"(?im)^\s*\[string\]\$InboxPath")
        self.assertNotIn("if ($SetupKey)", source)
        self.assertNotIn("elseif (-not $InboxPath)", source)
        self.assertNotIn("localCopy", source)
        self.assertNotIn("http://ticket.local", source)
        self.assertNotIn("ServerCertificateValidationCallback", source)
        self.assertNotIn("AcceptAllCert", source)
        self.assertIn("Register-ScheduledTask", source)
        self.assertIn("New-ScheduledTaskPrincipal -UserId 'SYSTEM'", source)

    def test_script_has_no_agent_credentials_and_is_served_through_the_protected_module(self) -> None:
        source = read(SCRIPT)
        executable_code = "\n".join(
            line for line in source.splitlines()
            if not line.lstrip().startswith("#") and line.strip()
        )
        self.assertNotIn("Mandatory=$true", executable_code)
        for forbidden in ("AgentId", "TokenSecureString", "RequireSignedAgent", "ExpectedPackageSha256"):
            self.assertNotIn(forbidden, executable_code)
        self.assertIn("$SetupStamp", executable_code)
        self.assertIn("$SetupKey", executable_code)

        views = read(VIEWS)
        self.assertIn("'oneliner' =>", views)
        self.assertIn("one-line-collector.ps1", views)
        self.assertIn("Require all denied", read(TOOLS_HTACCESS))
        page = read(PAGE)
        self.assertIn("hwi_collector_bootstrap", page)
        self.assertIn('data-hwi-copy="hwi-one-line"', page)
        self.assertIn('data-fa-digits="off"', page)
        self.assertIn("faDigitsToLatin", page)

    def test_setup_response_is_minimal_and_not_a_login_or_device_identity(self) -> None:
        entry = read(ENTRY)
        start = entry.index("if (isset($_GET['hwi_collector_setup']))")
        body = entry[start : start + 3800]
        self.assertIn("hwi_collector_capability_valid('setup'", body)
        self.assertIn("hwi_is_https()", body)
        self.assertIn("collector_url", body)
        self.assertIn("inbox_path", body)
        self.assertIn("403", body)
        for forbidden in ("require_login", "hardware_inventory_agents", "SELECT ", "agent_uuid"):
            self.assertNotIn(forbidden, body)

    def test_capability_is_action_scoped_expiring_and_fail_closed(self) -> None:
        access = read(ACCESS)
        self.assertIn("HWI_COLLECTOR_CAPABILITY_TTL = 900", access)
        self.assertIn("hwi-setup-v2|", access)
        self.assertIn("hash_hmac('sha256'", access)
        self.assertIn("hash_equals", access)
        self.assertIn("strlen($secret) < 32", access)
        self.assertIn("$issuedAt < $now - HWI_COLLECTOR_CAPABILITY_TTL", access)
        self.assertIn("$issuedAt > $now + 60", access)
        self.assertIn("['setup', 'collector-download']", access)

    def test_setup_and_download_http_routes_require_https_enabled_inbox_and_capability(self) -> None:
        entry = read(ENTRY)
        for flag, scope in (
            ("hwi_collector_bootstrap", "setup"),
            ("hwi_collector_setup", "setup"),
            ("hwi_collector_download", "collector-download"),
        ):
            start = entry.index(f"if (isset($_GET['{flag}']))")
            body = entry[start : start + 3800]
            self.assertIn("hwi_is_https()", body, flag)
            self.assertIn("$enabled", body, flag)
            self.assertIn(f"hwi_collector_capability_valid('{scope}'", body, flag)
            self.assertIn("403", body, flag)
        self.assertIn("hwi_serve_download('oneliner')", entry)
        self.assertIn("hwi_serve_download('collector')", entry)
        setup = entry[entry.index("if (isset($_GET['hwi_collector_setup']))") :]
        self.assertIn("$usable = $inbox !== '' && (str_starts_with($inbox,", setup)
        self.assertNotIn("preg_match('#^[A-Za-z]:", setup)

    def test_inbox_is_opt_in_for_generation_import_and_processing(self) -> None:
        page = read(PAGE)
        entry = read(ENTRY)
        self.assertIn("setting('hwi_inbox_enabled', '0') === '1'", page)
        self.assertIn("Inbox ناامنِ بدون امضای دستگاه به‌طور پیش‌فرض خاموش است", page)
        self.assertIn("$hwiAction === 'save_inbox_policy'", page)
        self.assertIn("require_permission('hardware_inventory.manage')", page)
        import_start = page.index("if ($hwiAction === 'import_inbox')")
        self.assertIn("setting('hwi_inbox_enabled', '0') !== '1'", page[import_start : import_start + 1100])
        for start in ("hwi_collector_bootstrap", "hwi_collector_setup", "hwi_collector_download"):
            idx = entry.index(f"if (isset($_GET['{start}']))")
            self.assertIn("setting('hwi_inbox_enabled', '0') === '1'", entry[idx : idx + 1800])
        self.assertIn("hwi_inbox_require_ad_host", page)
        self.assertIn("hostname", page)
        self.assertIn("-MaximumRedirection 0", page)
        self.assertIn("authenticate the SMB writer", page)
        self.assertNotIn("hwi_agent_allow_http", page)
        action = page.split("if ($hwiAction === 'save_agent_transport')", 1)[1].split("if ($hwiAction === 'save_inbox_policy')", 1)[0]
        self.assertIn("require_permission('hardware_inventory.manage');", action)
        self.assertIn("hwi_agent_endpoint_normalize", action)
        self.assertIn("hwi_agent_root_ca_upload", action)
        self.assertIn("hwi_agent_root_ca_der", action)
        self.assertIn("require_csrf();\n        $hwiAction", page)
        self.assertEqual(set(re.findall(r"save_setting\('([^']+)'", action)),
                         {'hwi_agent_endpoint', 'hwi_agent_host', 'hwi_agent_root_ca'})

    def test_agent_transport_is_https_only_with_normal_certificate_validation(self) -> None:
        api = read(ROOT / "api/hardware-inventory.php")
        transport = read(AGENT / "HardwareInventory.Agent/InventoryTransport.cs")
        options = read(AGENT / "HardwareInventory.Agent/AgentOptions.cs")
        installer = read(AGENT / "install.ps1")
        deploy = read(AGENT / "deploy-via-smb.ps1")
        prepare = read(ROOT / "tools/hardware-inventory/Prepare-Agent.php")
        self.assertIn("if (!hwi_request_is_https())", api)
        self.assertIn("https_required", api)
        self.assertIn("agent_transport_insecure_rejected", api)
        self.assertIn("uri.Scheme != Uri.UriSchemeHttps", transport)
        self.assertIn("plaintext HTTP is not supported", transport)
        self.assertNotIn("AllowInsecureHttp", transport + options + installer + deploy)
        self.assertIn("Uri]::UriSchemeHttps", installer)
        self.assertIn("Uri]::UriSchemeHttps", deploy)
        policy = read(ROOT / "modules/hardware-inventory/DomainIntegration.php")
        normalized = prepare.index("hwi_agent_endpoint_normalize($explicit !== '' ? $explicit : $stored)")
        self.assertLess(normalized, prepare.index("$pdo->beginTransaction()"))
        self.assertIn("strtolower($parts['scheme'] ?? '') !== 'https'", policy)
        self.assertIn("isset($parts['user']) || isset($parts['pass'])", policy)
        self.assertNotIn("http://SERVER", prepare)
        self.assertNotIn("hwi_agent_allow_http", api + prepare)
        for forbidden in (
            "ServerCertificateCustomValidationCallback",
            "DangerousAcceptAnyServerCertificateValidator",
            "ServicePointManager.ServerCertificateValidationCallback",
        ):
            self.assertNotIn(forbidden, transport + installer + deploy)

    def test_agent_tokens_are_never_issued_or_rendered_over_http(self) -> None:
        page = read(PAGE)
        self.assertIn("if (!hwi_is_https())", page)
        self.assertIn("صدور یا نمایش توکن Agent فقط از اتصال HTTPS", page)
        self.assertIn("$hwiCanShowSecrets = hwi_is_https()", page)
        self.assertIn("$domainTokens = $hwiCanShowSecrets ?", page)
        self.assertIn("$oneTimeToken = $hwiCanShowSecrets ?", page)
        self.assertIn("register_domain_selected", page)
        self.assertIn("rotate_agent_token", page)
        deploy_start = page.index("if ($hwiAction === 'deploy_domain_selected')")
        self.assertIn("if (!hwi_is_https())", page[deploy_start : deploy_start + 600])
        self.assertIn("استقرار Agent و ارسال اعتبارنامهٔ مدیر فقط از اتصال HTTPS", page)

    def test_the_agent_method_is_first_and_collector_is_visibly_legacy(self) -> None:
        page = read(PAGE)
        section = page[page.index("echo '<section class=\"hwi-start\"") : page.index("echo '</section>';", page.index("echo '<section class=\"hwi-start\""))]
        self.assertLess(section.index("is-agent"), section.index("is-directory"))
        self.assertLess(section.index("is-directory"), section.index("is-collector"))
        self.assertIn("روش پیشنهادی و احرازشده", section)
        self.assertIn("خاموش به‌طور پیش‌فرض", section)
        preview = read(ROOT / "docs/hardware-inventory/preview/computers.html")
        self.assertLess(preview.index("is-agent"), preview.index("is-directory"))
        self.assertLess(preview.index("is-directory"), preview.index("is-collector"))
        self.assertIn("در انتظار build و آزمون CI", preview)
        self.assertNotIn("Collector خودش هویت می‌سازد", preview)
        self.assertNotIn("HTTPS یا HTTP داخلی", read(ROOT / "docs/hardware-inventory/preview/index.html"))


class AgentReleaseGateTests(unittest.TestCase):
    def test_signed_setup_url_has_one_query_and_is_not_digit_rewritten(self) -> None:
        page = read(PAGE)
        self.assertIn("$hwiPublicUrl . '?hwi_collector_bootstrap=1&t='", page)
        self.assertIn("&k=' . $hwiSetupKey", page)
        self.assertNotIn("$hwiSetupUrl . '?t='", page)
        self.assertIn('data-fa-digits="off"', page)
        self.assertIn("faDigitsToLatin", page)

    def test_agent_package_build_preserves_the_entry_point_and_embeds_a_compressed_executable(self) -> None:
        workflow = read(WORKFLOW)
        self.assertIn("PublishSingleFile=true", workflow)
        self.assertIn("EnableCompressionInSingleFile=true", workflow)
        self.assertIn("DebugType=none", workflow)
        self.assertIn("debug symbols leaked", workflow)
        self.assertIn("START-HERE.cmd is missing", workflow)
        self.assertIn("START-HERE.cmd", read(AGENT / "README-FA.md"))
        self.assertIn("%TEMP%", read(AGENT / "README-FA.md"))
        self.assertIn("self-contained", read(AGENT / "README-FA.md"))

    def test_agent_csharp_keeps_the_switch_json_key_escaped(self) -> None:
        source = read(AGENT / "HardwareInventory.Agent/InventoryCollector.cs")
        lines = [line.strip() for line in source.splitlines() if "switch=switchInfo" in line and "@switch" not in line]
        self.assertEqual([], lines)
        self.assertIn("@switch=switchInfo", source)
        self.assertIn("$payload['switch']", read(ROOT / "modules/hardware-inventory/Profile.php"))

    def test_release_notes_recommend_the_authenticated_agent_first(self) -> None:
        notes = read(ROOT / "downloads/AGENT-RELEASE-NOTES-FA.md")
        self.assertIn("Windows Agent روش پیشنهادی", notes)
        self.assertIn("HMAC و HTTPS معتبر", notes)
        self.assertIn("Collector محلی فقط مسیر جایگزینِ Legacy", notes)
        self.assertIn("به‌طور پیش‌فرض فقط CI/artifact", notes)
        self.assertIn("publish_release", notes)
        self.assertIn("Release و Git tag موجود را رد می‌کند", notes)
        self.assertNotIn("ساده‌ترین راه: یک خط روی هر رایانه", notes)

    def test_release_publishers_are_revisioned_and_never_clobber(self) -> None:
        py = read(ROOT / "tools/publish-agent-release.py")
        ps = read(ROOT / "tools/publish-agent-release.ps1")
        self.assertIn('TAG = "agent-1.63.13-win-x64-r6"', py)
        self.assertIn("agent-1.63.13-win-x64-r6", ps)
        self.assertIn("immutable", py.lower())
        self.assertIn("immutable", ps.lower())
        self.assertIn("HardwareInventory.Agent.exe", py)
        self.assertIn("exe_bytes < MIN_BYTES", py)
        self.assertIn("$exeBytes -lt $minBytes", ps)
        self.assertIn("raise SystemExit", py)
        self.assertIn('["gh", "release", "create"', py)
        self.assertIn("git/ref/tags/{TAG}", py)
        self.assertIn("tag_ref.returncode == 0", py)
        self.assertIn("Git tag immutable", py)
        self.assertNotIn('["gh", "release", "edit"', py)
        self.assertNotIn('["gh", "release", "upload"', py)
        self.assertNotIn('"--clobber"', py)
        self.assertRegex(ps, r"(?im)^\s*gh release create\b")
        self.assertIn("git/ref/tags/$Tag", ps)
        self.assertIn("Not Found|HTTP 404", ps)
        self.assertNotRegex(ps, r"(?im)^\s*gh release edit\b")
        self.assertNotRegex(ps, r"(?im)^\s*gh release upload\b.*--clobber")
        self.assertIn("__EXEBYTES__", read(ROOT / "downloads/AGENT-RELEASE-NOTES-FA.md"))

    def test_workflow_fails_closed_before_creating_an_immutable_release(self) -> None:
        workflow = read(WORKFLOW)
        self.assertIn("runs-on: windows-latest", workflow)
        self.assertIn("dotnet publish", workflow)
        self.assertIn("PublishSingleFile=true", workflow)
        self.assertIn("agent-1.63.13-win-x64-r6", workflow)
        self.assertIn("HardwareInventory.Agent.exe was not produced", workflow)
        self.assertIn("Test-PowerShellFiles.ps1", workflow)
        self.assertIn("embedded Windows Agent executable is missing or smaller", read(BUILDER))
        self.assertIn("r6: ship only the HTTPS/HMAC Agent", read(BUILDER))
        self.assertIn("test_hwi_collector_security_static.py", workflow)
        self.assertIn("test_release_1_63_13_hardware_inventory_cumulative.py", workflow)
        self.assertIn("RELEASE_TAG", workflow)
        self.assertIn("publish_release:", workflow)
        self.assertRegex(workflow, r"(?m)^        default: false$")
        self.assertIn("inputs.publish_release", workflow)
        self.assertIn("github.event_name == 'workflow_dispatch' && inputs.publish_release", workflow)
        self.assertIn('Release tag must be a fresh revision', workflow)
        self.assertIn('Release $tag already exists', workflow)
        self.assertIn('Git tag $tag already exists', workflow)
        self.assertIn("gh release create $tag $zip $side", workflow)
        self.assertIn("SHA-256 sidecar does not match the exact ZIP being released", workflow)
        self.assertNotIn("gh release upload", workflow)
        self.assertNotIn("gh release edit", workflow)
        self.assertIn("Unable to confirm that Release $tag is absent", workflow)
        self.assertNotIn("test_hardware_inventory_contract_static.py", workflow)

    def test_cumulative_builder_writes_r6_and_refuses_existing_artifacts(self) -> None:
        builder = read(BUILDER)
        self.assertIn('PACKAGE_DATE = "20261204-r6"', builder)
        self.assertIn('REVISION = "r6"', builder)
        self.assertIn("Refusing to overwrite an existing package artifact", builder)
        self.assertIn("publish/win-x64/HardwareInventory.Agent.exe", builder)
        self.assertIn("20 * 1024 * 1024", builder)
        self.assertIn("--prepare-without-windows-agent", builder)
        self.assertIn("BUILD_PENDING", builder)
        self.assertIn("PREPARATION ONLY", builder)
        self.assertIn("20261204-r6-windows-prep", builder)
        self.assertNotIn("20261204-r5.zip\"\nPACKAGE_DATE", builder)

    def test_r13_builder_pins_baseline_and_fails_closed_on_corrupt_agent(self) -> None:
        import runpy
        import tempfile
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            invalid = root / 'invalid.zip'
            invalid.write_bytes(b'not an approved baseline')
            build = runpy.run_path(str(R13_BUILDER))['build']
            with self.assertRaisesRegex(ValueError, 'Expected verified R16 ZIP'):
                build(invalid, root / 'output', root / 'stage')
            self.assertFalse((root / 'output').exists())
        builder = read(R13_BUILDER)
        self.assertIn("REVISION = 'r20'", builder)
        self.assertIn("STATUS = 'FINAL'", builder)
        self.assertIn("sha(payloads[EXE]) != new['exe_sha256']", builder)
        self.assertIn("Windows publish manifest mismatch", builder)
        self.assertIn('provisional.replace(path)', builder)

    def test_entry_installer_refuses_missing_or_tiny_agent_and_no_collector_fallback(self) -> None:
        script = read(AGENT / "START-HERE.ps1")
        self.assertIn("START-HERE.log", script)
        self.assertIn("-Verb RunAs", script)
        self.assertIn("WindowsBuiltInRole]::Administrator", script)
        self.assertIn("20MB", script)
        self.assertIn("$serverUri.Scheme -ne [Uri]::UriSchemeHttps", script)
        self.assertNotIn("UseCollector", script)
        self.assertNotIn("AllowInsecureHttp", script)
        self.assertNotIn("اجازهٔ HTTP", script)
        self.assertNotIn("ServerCertificateValidationCallback", script)
        self.assertIn("START-HERE.cmd", read(AGENT / "HowToInstall-FA.txt"))

    def test_windows_bootstrap_scripts_keep_bom_and_crlf(self) -> None:
        for path in (
            SCRIPT,
            ROOT / "tools/hardware-inventory/Deploy-ToDomain.ps1",
            AGENT / "START-HERE.ps1",
            AGENT / "install.ps1",
            AGENT / "deploy-via-smb.ps1",
        ):
            raw = path.read_bytes()
            self.assertTrue(raw.startswith(b"\xef\xbb\xbf"), f"{path.name} needs UTF-8 BOM")
            self.assertEqual(raw.count(b"\n") - raw.count(b"\r\n"), 0, f"{path.name} must use CRLF")
        batch = (AGENT / "START-HERE.cmd").read_bytes()
        self.assertEqual(batch.count(b"\n") - batch.count(b"\r\n"), 0, "START-HERE.cmd must use CRLF")

    def test_domain_collector_acl_is_group_scoped_and_create_only_on_inbox(self) -> None:
        source = read(ROOT / "tools/hardware-inventory/Deploy-ToDomain.ps1")
        for token in ("$CollectorGroup", "GroupCategory", "GroupScope", "Get-ADGroupMember", "(X,WD)", "Set-HwiShareAcl", "Get-SmbShareAccess", "Revoke-SmbShareAccess"):
            self.assertIn(token, source)
        self.assertIn("Set-HwiShareAcl $InboxShareName $InboxDir $CollectorGroup 'Change'", source)
        self.assertIn("Set-HwiShareAcl $ToolsShareName $ToolsDir $CollectorGroup 'Read'", source)
        self.assertIn("-AccessRight $Right", source)
        self.assertIn("$inboxAces = @($systemAce, $adminsAce)", source)
        self.assertNotRegex(source, r"(?im)icacls\.exe\s+\$InboxDir[^\n]*Everyone")


if __name__ == "__main__":
    unittest.main(verbosity=2)
