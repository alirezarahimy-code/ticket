#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""آزمون‌های استاتیک و معماری انتخاب و تشخیص خودکار «سیستم مرتبط» در ثبت درخواست IT."""

from __future__ import annotations

import re
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


def read(rel: str) -> str:
    return (ROOT / rel).read_text(encoding="utf-8")


class RequestCenterItClientAssetStaticTests(unittest.TestCase):
    def test_client_assets_helper_is_zero_ddl_and_strict_official_only(self) -> None:
        helper = read("modules/request-center/lib/client-assets.php")
        # قرارداد T04: هیچ دستور DDL نباید در مسیر مرکز درخواست‌ها اجرا شود.
        ddl_pattern = re.compile(r"\b(CREATE\s+TABLE|ALTER\s+TABLE|DROP\s+TABLE|TRUNCATE\s+TABLE|RENAME\s+TABLE)\b", re.I)
        for line in helper.splitlines():
            stripped = line.strip()
            if stripped.startswith(("//", "*", "/*")):
                continue
            self.assertIsNone(ddl_pattern.search(stripped), f"DDL statement forbidden in RC helper: {stripped}")

        # فقط سیستم‌های فعال و دارای نام واقعی (بدون رکورد موقت CLIENT-<ip>) قابل انتخاب هستند.
        self.assertIn("function request_center_asset_is_selectable(", helper)
        self.assertIn("['retired', 'disposed']", helper)
        self.assertIn("asset_display_name((string) ($row['hostname'] ?? '')) !== ''", helper)

        # همگام‌سازی سبک کامپیوترهای Active Directory بدون باز کردن امکان ثبت آزاد نام غیررسمی.
        self.assertIn("function request_center_sync_ad_computers_if_stale(", helper)
        self.assertIn("(objectCategory=computer)(objectClass=computer)", helper)
        self.assertIn("rc_ad_computers_sync.json", helper)

        # تشخیص زنده از شبکهٔ داخلی با NetBIOS UDP 137، nbtstat ایمن بدون شل و Reverse DNS.
        self.assertIn("function request_center_netbios_nbstat_hostname(", helper)
        self.assertIn("udp://' . $ip . ':137'", helper)
        self.assertIn("CKAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA", helper)
        self.assertIn("['nbtstat', '-A', $ip]", helper)
        self.assertIn("'bypass_shell' => true", helper)
        self.assertIn("gethostbyaddr($ip)", helper)
        self.assertIn("function request_center_ip_is_probable_lan_client(", helper)

    def test_request_center_exposes_authenticated_detect_client_asset_endpoint(self) -> None:
        rc = read("request-center.php")
        self.assertIn("($_GET['action'] ?? '') === 'detect_client_asset'", rc)
        idx = rc.index("($_GET['action'] ?? '') === 'detect_client_asset'")
        snippet = rc[idx:idx + 450]
        self.assertIn("require_login()", snippet)
        self.assertIn("request_center_detect_client_asset_endpoint(", snippet)

        helper = read("modules/request-center/lib/client-assets.php")
        self.assertIn("user_can($user, 'ticket.create')", helper)

    def test_create_page_exposes_full_searchable_list_and_auto_detect_for_all_users(self) -> None:
        create_page = read("modules/request-center/Pages/create.php")
        self.assertIn("request_center_selectable_assets(", create_page)
        self.assertIn("request_center_detect_client_computer(", create_page)
        # قفل قدیمی محدودکنندهٔ فهرست به owner_user_id یا asset_scope در فرم ثبت درخواست نباید باقی بماند.
        self.assertNotIn("asset_scope($user, 'a')", create_page)
        self.assertNotIn(".slice(0,40)", create_page)
        # هم‌ترازی کامل اعتبارسنجی کلاینت و سرور برای همهٔ خدمات IT.
        self.assertIn('var requiresAsset=g==="it";', create_page)
        self.assertIn('var requires=group()==="it";', create_page)
        # حفظ دقیق برچسب گزینه طبق قرارداد test_asset_identity_ui_static.py.
        self.assertIn("e(asset_name_or($asset['hostname'])) . '</option>'", create_page)
        self.assertNotIn("asset_tag_label", create_page)
        self.assertNotIn("(سیستم فعلی)", create_page)
        # فراخوانی غیرمسدودکنندهٔ تشخیص کلاینت و همگام‌سازی AD.
        self.assertIn('request-center.php?action=detect_client_asset', create_page)

    def test_ticket_actions_accepts_any_official_selectable_asset_and_blocks_free_text(self) -> None:
        actions = read("modules/request-center/Actions/ticket-actions.php")
        self.assertIn("request_center_find_selectable_asset_by_id($assetId)", actions)
        self.assertIn("request_center_find_selectable_asset_by_exact_name($typedAssetName)", actions)
        self.assertNotIn("سیستم انتخاب‌شده برای این حساب قابل استفاده نیست.", actions)

    def test_docs_chatbot_and_release_notes_are_updated(self) -> None:
        guide = read("help-guide.php")
        self.assertIn("Active Directory", guide)
        self.assertIn("NetBIOS/DNS", guide)

        chatbot = read("chatbot.php")
        self.assertIn("'انفورماتیک' => ['کامپیوتری', 'سیستم مرتبط']", chatbot)
        self.assertIn("'computer' => ['سیستم مرتبط']", chatbot)

        notes = read("lib/release-notes.php")
        self.assertIn("'rev' => '20261204-r2'", notes)
        self.assertIn("NetBIOS UDP 137", notes)


if __name__ == "__main__":
    unittest.main(verbosity=2)
