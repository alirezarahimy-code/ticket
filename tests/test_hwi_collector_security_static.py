#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""Fail-closed static checks for the legacy unsigned Collector and its SMB Inbox."""
from __future__ import annotations

import re
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


def text(relative: str) -> str:
    return (ROOT / relative).read_text(encoding="utf-8-sig")


class CollectorSecurityContractTests(unittest.TestCase):
    def test_inbox_is_off_by_default_and_every_processing_route_checks_opt_in(self) -> None:
        page = text("modules/hardware-inventory/Page.php")
        entry = text("hardware-inventory.php")
        views = text("modules/hardware-inventory/Views.php")
        self.assertIn("setting('hwi_inbox_enabled', '0') === '1'", page)
        self.assertIn("setting('hwi_inbox_enabled', '0') !== '1'", page)
        self.assertIn("Collector Inbox خاموش شد", page)
        self.assertIn("Collector Inbox روشن شد", page)
        self.assertIn("Collector Inbox به‌طور پیش‌فرض خاموش است", page)
        for flag, expected in (
            ("hwi_collector_bootstrap", "!$enabled"),
            ("hwi_collector_setup", "!$hwiInboxEnabled"),
            ("hwi_collector_download", "!$enabled"),
        ):
            start = entry.index(f"if (isset($_GET['{flag}']))")
            body = entry[start : start + 2300]
            self.assertIn(expected, body, flag)
            self.assertIn("hwi_is_https()", body, flag)
            self.assertIn("hwi_collector_capability_valid", body, flag)
        self.assertIn("خاموش (پیش‌فرض امن)", views)

    def test_unsigned_json_and_hostname_filter_are_never_called_device_authentication(self) -> None:
        page = text("modules/hardware-inventory/Page.php")
        entry = text("hardware-inventory.php")
        views = text("modules/hardware-inventory/Views.php")
        self.assertIn("JSON فایل Inbox امضای دستگاه ندارد", page)
        self.assertIn("hostname قابل جعل است", page)
        self.assertIn("تطبیق Active Directory فقط فیلتر نام میزبان است و هویت ارسال‌کننده را اثبات نمی‌کند", page)
        self.assertIn("authenticate the SMB writer", page)
        self.assertIn("Collector Inbox is unauthenticated", entry)
        self.assertIn("فیلتر Active Directory فقط hostname را تطبیق می‌دهد و اثبات هویت نویسنده نیست", views)
        self.assertIn("فقط پس از فعال‌سازی صریح مدیر", page)
        self.assertNotIn("Collector خودش هویت می‌سازد", page + views)

    def test_capability_has_strong_secret_scope_ttl_and_timing_safe_validation(self) -> None:
        source = text("modules/hardware-inventory/CollectorAccess.php")
        self.assertIn("HWI_COLLECTOR_CAPABILITY_TTL = 900", source)
        self.assertIn("strlen($secret) < 32", source)
        self.assertIn("hwi-setup-v2|", source)
        self.assertIn("hash_hmac('sha256'", source)
        self.assertIn("hash_equals", source)
        self.assertIn("$issuedAt < $now - HWI_COLLECTOR_CAPABILITY_TTL", source)
        self.assertIn("$issuedAt > $now + 60", source)
        self.assertIn("['setup', 'collector-download']", source)
        self.assertIn("hwi_collector_public_url", source)
        self.assertIn("hardware-inventory.php", source)

    def test_one_line_bootstrap_has_no_direct_path_or_http_or_redirect_bypass(self) -> None:
        source = text("tools/hardware-inventory/one-line-collector.ps1")
        param_block = source[source.index("param(") : source.index(")\n", source.index("param("))]
        self.assertNotIn("$InboxPath", param_block)
        self.assertIn("$SetupStamp -le 0", source)
        self.assertIn("$SetupKey -notmatch", source)
        self.assertIn("$InboxPath = [string]$probe.inbox_path", source)
        self.assertIn("MaximumRedirection 0", source)
        self.assertIn("$collectorUri.Host -ine $serverUri.Host", source)
        self.assertIn("$collectorUri.Port -ne $serverUri.Port", source)
        self.assertIn("[Uri]::UriSchemeHttps", source)
        self.assertIn("TLS certificate validation همیشه روشن می‌ماند", source)
        self.assertNotIn("http://", source.lower())
        self.assertNotIn("InboxPath =", param_block)
        self.assertNotIn("ServerCertificateValidationCallback", source)
        self.assertNotIn("localCopy", source)

    def test_domain_deployment_uses_allow_list_group_and_restrictive_ntfs_acl(self) -> None:
        source = text("tools/hardware-inventory/Deploy-ToDomain.ps1")
        for token in (
            "$CollectorGroup",
            "Get-ADGroup -Identity",
            "GroupCategory",
            "GroupScope",
            "Get-ADGroupMember",
            "$collectorGroupSid",
            "Set-HwiShareAcl",
            "Get-SmbShareAccess",
            "Revoke-SmbShareAccess",
            "(X,WD)",
            "-AccessRight $Right",
        ):
            self.assertIn(token, source)
        self.assertIn("$inboxAces = @($systemAce, $adminsAce)", source)
        self.assertIn("$toolsAces = @($systemAce, $adminsAce,", source)
        self.assertIn("Set-HwiShareAcl $InboxShareName $InboxDir $CollectorGroup 'Change'", source)
        self.assertIn("Set-HwiShareAcl $ToolsShareName $ToolsDir $CollectorGroup 'Read'", source)
        self.assertIn("$_.AccountName -notin @('BUILTIN\\Administrators', $Account)", source)
        self.assertNotRegex(source, r"(?im)icacls\.exe\s+\$InboxDir[^\n]*Everyone")
        self.assertIn("the allow-list is a security group", source.lower())

    def test_agent_delivery_is_always_https_and_never_ignores_tls_validation(self) -> None:
        api = text("api/hardware-inventory.php")
        transport = text("modules/hardware-inventory/agent/HardwareInventory.Agent/InventoryTransport.cs")
        options = text("modules/hardware-inventory/agent/HardwareInventory.Agent/AgentOptions.cs")
        installer = text("modules/hardware-inventory/agent/install.ps1")
        domain = text("modules/hardware-inventory/DomainIntegration.php")
        start_here = text("modules/hardware-inventory/agent/START-HERE.ps1")
        for source in (api, transport, options, installer, domain, start_here):
            self.assertNotIn("AllowInsecureHttp", source)
        self.assertIn("if (!hwi_request_is_https())", api)
        self.assertIn("https_required", api)
        self.assertIn("uri.Scheme != Uri.UriSchemeHttps", transport)
        self.assertIn("Uri]::UriSchemeHttps", installer)
        self.assertIn("plaintext HTTP is not supported", transport)
        self.assertIn("return 'https://'", domain)
        for marker in (
            "ServerCertificateValidationCallback",
            "DangerousAcceptAnyServerCertificateValidator",
            "SkipCertificateCheck",
            "-k ",
        ):
            self.assertNotIn(marker, api + transport + installer + start_here)

    def test_release_ci_includes_collector_security_gate(self) -> None:
        workflow = text(".github/workflows/hardware-inventory-agent-release.yml")
        self.assertIn("tests/test_hwi_collector_security_static.py", workflow)
        self.assertIn("tests/test_hwi_one_line_collector_static.py", workflow)
        self.assertIn("test_release_1_63_13_hardware_inventory_cumulative.py", workflow)


if __name__ == "__main__":
    unittest.main(verbosity=2)
