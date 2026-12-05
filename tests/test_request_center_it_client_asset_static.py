#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""آزمون‌های استاتیک و معماری انتخاب و تشخیص خودکار «سیستم مرتبط» و هماهنگی کاتالوگ خدمات."""

from __future__ import annotations

import re
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]

PHP_BUILTINS_AND_CONSTRUCTS = {
    "if", "elseif", "for", "foreach", "while", "switch", "match", "catch", "try", "return",
    "echo", "print", "isset", "empty", "unset", "list", "array", "fn", "function", "use",
    "require", "require_once", "include", "include_once", "exit", "die", "declare",
    "defined", "define", "function_exists", "class_exists", "method_exists", "is_array",
    "is_string", "is_int", "is_numeric", "is_file", "is_dir", "is_writable", "is_resource",
    "is_object", "is_scalar", "in_array", "array_key_exists", "array_keys", "array_values",
    "array_filter", "array_map", "array_unique", "array_slice", "array_merge", "array_column",
    "array_fill", "array_fill_keys", "array_flip", "array_push", "count", "implode", "explode",
    "trim", "ltrim", "rtrim", "str_replace", "strtr", "substr", "strlen", "strtolower",
    "strtoupper", "strcasecmp", "strcmp", "strnatcasecmp", "strpos", "stripos", "str_contains",
    "str_starts_with", "str_ends_with", "sprintf", "preg_match", "preg_match_all",
    "preg_replace", "preg_split", "mb_strtolower", "mb_substr", "mb_strlen", "json_encode",
    "json_decode", "file_get_contents", "file_put_contents", "dirname", "basename", "pathinfo",
    "realpath", "mkdir", "unlink", "copy", "filesize", "readfile", "fopen", "fread", "fwrite",
    "fclose", "finfo_open", "finfo_file", "finfo_close", "stream_socket_client",
    "stream_set_timeout", "stream_set_blocking", "stream_get_contents", "proc_open",
    "proc_get_status", "proc_terminate", "proc_close", "usleep", "microtime", "time", "date",
    "strtotime", "floor", "round", "max", "min", "abs", "ord", "chr", "bin2hex", "random_bytes",
    "hash_file", "hash_equals", "htmlspecialchars", "rawurlencode", "parse_str", "filter_var",
    "ip2long", "gethostbyaddr", "header", "headers_sent", "http_response_code", "session_status",
    "session_destroy", "session_get_cookie_params", "session_name", "setcookie", "ini_get",
    "set_exception_handler", "error_log", "get_class", "usort", "asort", "sort", "end", "range",
    "ldap_connect", "ldap_set_option", "ldap_start_tls", "ldap_bind", "ldap_unbind",
    "ldap_search", "ldap_get_entries", "ldap_control_paged_result",
    "ldap_control_paged_result_response",
}


def read(rel: str) -> str:
    return (ROOT / rel).read_text(encoding="utf-8")


def strip_php_comments_and_strings(txt: str) -> str:
    i, n = 0, len(txt)
    out: list[str] = []
    while i < n:
        if txt.startswith("//", i):
            nl = txt.find("\n", i)
            i = n if nl == -1 else nl
        elif txt.startswith("/*", i):
            end = txt.find("*/", i + 2)
            i = n if end == -1 else end + 2
        elif txt[i] in ("'", '"'):
            q = txt[i]
            out.append('""')
            i += 1
            while i < n:
                if txt[i] == "\\":
                    i += 2
                    continue
                if txt[i] == q:
                    i += 1
                    break
                i += 1
        else:
            out.append(txt[i])
            i += 1
    return "".join(out)


class RequestCenterItClientAssetStaticTests(unittest.TestCase):
    def test_client_assets_helper_is_zero_ddl_and_strict_official_only(self) -> None:
        helper = read("modules/request-center/lib/client-assets.php")
        ddl_pattern = re.compile(r"\b(CREATE\s+TABLE|ALTER\s+TABLE|DROP\s+TABLE|TRUNCATE\s+TABLE|RENAME\s+TABLE)\b", re.I)
        for line in helper.splitlines():
            stripped = line.strip()
            if stripped.startswith(("//", "*", "/*")):
                continue
            self.assertIsNone(ddl_pattern.search(stripped), f"DDL statement forbidden in RC helper: {stripped}")

        # اطمینان از استفاده از توابع واقعی هسته (نه نام ناموجود یا فراخوانی بدون آرگومان ldap_cfg)
        self.assertNotIn("db_has_column", helper)
        self.assertIn("db_column_present('assets',", helper)
        self.assertNotIn("ldap_cfg()", helper)
        self.assertIn("ldap_cfg('enabled', false)", helper)

        self.assertIn("function request_center_asset_is_selectable(", helper)
        self.assertIn("['retired', 'disposed']", helper)
        self.assertIn("asset_display_name((string) ($row['hostname'] ?? '')) !== ''", helper)

        self.assertIn("function request_center_sync_ad_computers_if_stale(", helper)
        self.assertIn("(objectCategory=computer)(objectClass=computer)", helper)
        self.assertIn("rc_ad_computers_sync.json", helper)

        self.assertIn("function request_center_netbios_nbstat_hostname(", helper)
        self.assertIn("udp://' . $ip . ':137'", helper)
        self.assertIn("CKAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA", helper)
        self.assertIn("['nbtstat', '-A', $ip]", helper)
        self.assertIn("'bypass_shell' => true", helper)
        self.assertIn("gethostbyaddr($ip)", helper)
        self.assertIn("function request_center_ip_is_probable_lan_client(", helper)

    def test_all_modified_php_files_call_only_defined_functions(self) -> None:
        repo_symbols: set[str] = set()
        for line in read("docs/system-map/SYMBOLS.tsv").splitlines()[1:]:
            parts = line.split("\t")
            if len(parts) >= 2:
                repo_symbols.add(parts[0].strip().lower())
        # همچنین نمادهای جدید خودِ فایل client-assets.php را اضافه کن
        for m in re.finditer(r"function\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(", read("modules/request-center/lib/client-assets.php")):
            repo_symbols.add(m.group(1).lower())

        target_files = [
            "modules/request-center/lib/client-assets.php",
            "modules/request-center/Pages/create.php",
            "modules/request-center/Actions/ticket-actions.php",
            "modules/request-center/Actions/service-actions.php",
            "request-center.php",
        ]
        for rel in target_files:
            code = strip_php_comments_and_strings(read(rel))
            for m in re.finditer(r"(?<![->:$A-Za-z0-9_])([A-Za-z_][A-Za-z0-9_]*)\s*\(", code):
                fn = m.group(1)
                prefix = code[max(0, m.start() - 12):m.start()]
                if re.search(r"\b(function|new)\s+$", prefix):
                    continue
                self.assertTrue(
                    fn.lower() in PHP_BUILTINS_AND_CONSTRUCTS or fn.lower() in repo_symbols,
                    f"Undefined PHP function call '{fn}()' in {rel}",
                )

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
        self.assertNotIn("asset_scope($user, 'a')", create_page)
        self.assertNotIn(".slice(0,40)", create_page)
        self.assertIn('var requiresAsset=g==="it";', create_page)
        self.assertIn('var requires=group()==="it";', create_page)
        self.assertIn("e(asset_name_or($asset['hostname'])) . '</option>'", create_page)
        self.assertNotIn("asset_tag_label", create_page)
        self.assertNotIn("(سیستم فعلی)", create_page)
        self.assertIn('request-center.php?action=detect_client_asset', create_page)

    def test_service_catalog_prevents_and_self_heals_cross_group_category_mismatch(self) -> None:
        services_page = read("modules/request-center/Pages/services.php")
        self.assertIn("data-category-group=", services_page)
        self.assertIn("data-unit-code=", services_page)
        self.assertIn("data-service-definition-grid", services_page)
        self.assertIn("syncServiceGroup", services_page)

        service_actions = read("modules/request-center/Actions/service-actions.php")
        self.assertGreaterEqual(
            service_actions.count("دسته‌بندی انتخاب‌شده با حوزه خدمت سازگار نیست؛ دسته‌بندی هم‌حوزه یا «بدون دسته» را انتخاب کنید."),
            2,
        )

        ticket_actions = read("modules/request-center/Actions/ticket-actions.php")
        self.assertIn("UPDATE service_catalog SET category_id = ? WHERE id = ?", ticket_actions)
        self.assertIn("دسته‌بندی انتخاب‌شده با حوزه خدمت سازگار نیست.", ticket_actions)

    def test_docs_chatbot_and_release_notes_are_updated(self) -> None:
        guide = read("help-guide.php")
        self.assertIn("Active Directory", guide)
        self.assertIn("NetBIOS/DNS", guide)

        chatbot = read("chatbot.php")
        self.assertIn("'انفورماتیک' => ['کامپیوتری', 'سیستم مرتبط']", chatbot)
        self.assertIn("'computer' => ['سیستم مرتبط']", chatbot)

        notes = read("lib/release-notes.php")
        self.assertIn("'rev' => '20261204-r3'", notes)
        self.assertIn("NetBIOS UDP 137", notes)


if __name__ == "__main__":
    unittest.main(verbosity=2)
