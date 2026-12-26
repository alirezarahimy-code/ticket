#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""Static security checks for the legacy Collector flow (1.63.13 r6).

Locks the properties that make the unauthenticated Collector Inbox acceptable:
- a short-lived, action-scoped HTTPS capability (HMAC-SHA256, 15 minutes);
- an opt-in Inbox with a UNC path, group-scoped ACL (create-only) and AD hostname filter;
- HTTPS-only transport with normal certificate validation (no bypass);
- no Agent credentials or secrets in the one-line installer.

Run: python3 tests/test_hwi_collector_security_static.py
"""
from __future__ import annotations

import re
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
ACCESS = ROOT / "modules/hardware-inventory/CollectorAccess.php"
ONE_LINE = ROOT / "tools/hardware-inventory/one-line-collector.ps1"
PAGE = ROOT / "modules/hardware-inventory/Page.php"
VIEWS = ROOT / "modules/hardware-inventory/Views.php"
INGEST = ROOT / "modules/hardware-inventory/Ingest.php"
DEPLOY = ROOT / "tools/hardware-inventory/Deploy-ToDomain.ps1"
WIN7 = ROOT / "tools/hardware-inventory/Install-Collector-Win7.ps1"
ENTRY = ROOT / "hardware-inventory.php"


def read(path: Path) -> str:
    return path.read_text(encoding="utf-8-sig")


class CollectorCapabilityTests(unittest.TestCase):
    def test_capability_is_short_lived_action_scoped_and_constant_time(self) -> None:
        access = read(ACCESS)
        self.assertIn("const HWI_COLLECTOR_CAPABILITY_TTL = 900;", access)
        self.assertIn("hash_hmac('sha256', 'hwi-setup-v2|' . $action . '|' . $stamp", access)
        self.assertIn("in_array($action, ['setup', 'collector-download'], true)", access)
        self.assertIn("hash_equals($expected, strtolower($token))", access)
        self.assertIn("strlen($secret) < 32", access)
        self.assertIn("$issuedAt < $now - HWI_COLLECTOR_CAPABILITY_TTL", access)
        self.assertIn("$issuedAt > $now + 60", access)
        self.assertIn("'itsm-rate-key'", access)

    def test_public_url_is_https_only(self) -> None:
        access = read(ACCESS)
        self.assertIn("strtolower((string) ($parts['scheme'] ?? '')) !== 'https'", access)
        self.assertIn("return 'https://' . $host", access)


class OneLineInstallerTests(unittest.TestCase):
    def test_installer_requires_valid_capability_and_https(self) -> None:
        script = read(ONE_LINE)
        self.assertIn("$SetupStamp -le 0", script)
        self.assertIn("$SetupKey -notmatch '^[0-9a-fA-F]{64}$'", script)
        self.assertIn("$serverUri.Scheme -ne [Uri]::UriSchemeHttps", script)
        self.assertIn("$collectorUri.Scheme -ne [Uri]::UriSchemeHttps", script)
        self.assertIn("$collectorUri.Host -ine $serverUri.Host", script)
        self.assertIn("MaximumRedirection 0", script)
        self.assertIn("$probe.inbox_usable", script)
        self.assertIn("$InboxPath = [string]$probe.inbox_path", script)
        self.assertIn("New-ScheduledTaskPrincipal -UserId 'SYSTEM'", script)
        self.assertIn("Register-ScheduledTask", script)
        self.assertIn("[Net.ServicePointManager]::SecurityProtocol", script)

    def test_installer_registers_the_task_on_windows_7_through_the_task_scheduler_com_api(self) -> None:
        script = read(ONE_LINE)
        self.assertIn("if (Get-Command Register-ScheduledTask -ErrorAction SilentlyContinue)", script)
        self.assertIn("New-Object -ComObject 'Schedule.Service'", script)
        self.assertIn("RegisterTaskDefinition($TaskName, $taskDef, 6, 'SYSTEM', $null, 5)", script)
        self.assertIn("Triggers.Create(2)", script)
        self.assertIn("Triggers.Create(8)", script)
        self.assertIn("[Globalization.CultureInfo]::InvariantCulture", script)

    def test_bom_is_stripped_before_the_downloaded_bootstrap_is_compiled(self) -> None:
        views = read(VIEWS)
        self.assertIn("str_starts_with($body, \"\\xEF\\xBB\\xBF\")", views)
        self.assertIn("$body = substr($body, 3);", views)
        page = read(PAGE)
        self.assertIn("TrimStart([char]0xFEFF)", page)
        self.assertIn("$hwiSrc=irm -UseBasicParsing -Uri ", page)
        self.assertIn("[Text.Encoding]::UTF8.GetString($hwiSrc)", page)

    def test_installer_never_disables_tls_or_carries_agent_credentials(self) -> None:
        script = read(ONE_LINE)
        code = "\n".join(line for line in script.splitlines() if not line.lstrip().startswith("#"))
        for forbidden in (
            "ServerCertificateValidationCallback",
            "AcceptAllCert",
            "AllowInsecureHttp",
            "AgentId",
            "TokenSecureString",
            "RequireSignedAgent",
            "ExpectedPackageSha256",
        ):
            self.assertNotIn(forbidden, code)
        self.assertIn("$InboxPath -notmatch", code)

    def test_entry_point_requires_https_enabled_inbox_and_capability(self) -> None:
        entry = read(ENTRY)
        for flag, scope in (
            ("hwi_collector_bootstrap", "setup"),
            ("hwi_collector_setup", "setup"),
            ("hwi_collector_download", "collector-download"),
        ):
            start = entry.index(f"if (isset($_GET['{flag}']))")
            body = entry[start : start + 2400]
            self.assertIn("hwi_is_https()", body, flag)
            self.assertIn("setting('hwi_inbox_enabled', '0') === '1'", body, flag)
            self.assertIn(f"hwi_collector_capability_valid('{scope}'", body, flag)
            self.assertIn("403", body, flag)
        self.assertIn("hwi_collector_bootstrap=1&t=", read(PAGE))


class InboxPolicyTests(unittest.TestCase):
    def test_inbox_is_opt_in_with_ad_host_filter_and_validated_path(self) -> None:
        page = read(PAGE)
        self.assertIn("$hwiAction === 'save_inbox_policy'", page)
        self.assertIn("$requireAdHost = (string) ($_POST['require_ad_host'] ?? '1') === '1' ? '1' : '0';", page)
        self.assertIn("!hwi_save_inbox_policy($enabled, $requireAdHost, $submittedDir)", page)
        policy = read(INGEST).split('function hwi_save_inbox_policy(', 1)[1].split('\n}', 1)[0]
        self.assertIn("hwi_inbox_clean_path($dir)", policy)
        self.assertLess(policy.index("if ($dir !== '' && $cleaned === '') return false;"), policy.index("save_setting("))
        self.assertIn("save_setting('hwi_inbox_require_ad_host', $requireAdHost);", policy)
        self.assertIn("تطبیق Active Directory فقط فیلتر نام میزبان است", page)
        self.assertIn("trim((string) setting('hwi_inbox_require_ad_host', '1')) === '1'", page)
        self.assertIn("hwi_inbox_import(db(), $adChecked ? $adHosts : null", page)
        self.assertIn("setting('hwi_inbox_enabled', '0') !== '1'", page)
        views = read(VIEWS)
        self.assertIn('name="require_ad_host"', views)
        self.assertIn("name=\"inbox_dir\"", views)

    def test_inbox_dir_precedence_is_env_then_setting_then_config(self) -> None:
        ingest = read(INGEST)
        self.assertIn("function hwi_inbox_clean_path(string $dir): string", ingest)
        self.assertIn("function hwi_inbox_dir(): string", ingest)
        env_pos = ingest.index("getenv('HWI_INBOX_DIR')")
        setting_pos = ingest.index("setting('hwi_inbox_dir', '')")
        config_pos = ingest.index("$config['hardware_inventory']['inbox_dir']")
        self.assertLess(env_pos, setting_pos)
        self.assertLess(setting_pos, config_pos)

    def test_acl_is_group_scoped_and_inbox_is_create_only(self) -> None:
        deploy = read(DEPLOY)
        self.assertIn("'hwi-inbox$'", deploy)
        self.assertIn("'hwi-tools$'", deploy)
        self.assertIn("$inboxAces = @($systemAce, $adminsAce)", deploy)
        self.assertIn("(X,WD)", deploy)
        self.assertIn("Set-HwiShareAcl $InboxShareName $InboxDir $CollectorGroup 'Change'", deploy)
        self.assertIn("Set-HwiShareAcl $ToolsShareName $ToolsDir $CollectorGroup 'Read'", deploy)
        self.assertIn("Revoke-SmbShareAccess", deploy)
        self.assertNotRegex(deploy, r"(?im)icacls\.exe\s+\$InboxDir[^\n]*Everyone")

    def test_win7_launcher_is_bom_crlf_and_idempotent(self) -> None:
        raw = WIN7.read_bytes()
        self.assertTrue(raw.startswith(b"\xef\xbb\xbf"), "Install-Collector-Win7.ps1 needs UTF-8 BOM")
        self.assertEqual(raw.count(b"\r\n"), raw.count(b"\n"), "Install-Collector-Win7.ps1 must use CRLF")
        text = raw.decode("utf-8-sig")
        for token in (
            "[string]$ToolsShare = ''",
            "[string]$InboxPath = ''",
            "[string]$Server = ''",
            "[string]$DailyAt = '12:30'",
            "[switch]$Reboot",
            "[switch]$Phase2",
            "Win7AndW2K8R2-KB3191566-x64.msu",
            "-RunNow",
            "WindowsBuiltInRole]::Administrator",
        ):
            self.assertIn(token, text)


if __name__ == "__main__":
    unittest.main(verbosity=2)
