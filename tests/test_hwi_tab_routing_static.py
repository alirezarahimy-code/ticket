#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""نگهبان مسیر تب‌های ماژول موجودی سخت‌افزار — باگ ۱.۶۳.۱۴.

رخداد واقعی (۲۰۲۶-۱۲-۰۵، سامانهٔ زنده با Active Directory):
هر کلیک روی تب «رایانه‌ها و شناسنامه» دوباره داشبورد را نشان می‌داد. علت یک
خطِ ساده بود: در `hwi_tabs()`، تب `computers` به `hardware-inventory.php`
(بدون پارامتر) لینک می‌شد، و چون صفحه بر پایهٔ پیش‌فرض `view=dashboard` را
می‌بیند، همان داشبورد دوباره رندر می‌شد. میان‌بر جستجوی سراسری هم به
`?view=computers` می‌رفت و در بعضی مسیرها به داشبورد می‌افتاد.

این تست سه چیز را قفل می‌کند:
  ۱) همهٔ تب‌ها نشانی صریح `?view=<key>` داشته باشند (هیچ تبی بی‌پارامتر نباشد).
  ۲) مسیر `computers` در `Page.php` واقعاً به فهرست برسد و به داشبورد بازنویسی نشود.
  ۳) بازگشت‌ها و ریدایرکت‌های داخل ماژول و `index.php` به فهرست بروند.
"""

from __future__ import annotations

import re
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
VIEWS = ROOT / "modules" / "hardware-inventory" / "Views.php"
PAGE = ROOT / "modules" / "hardware-inventory" / "Page.php"
DASHBOARD = ROOT / "modules" / "hardware-inventory" / "Dashboard.php"
ENTRY = ROOT / "hardware-inventory.php"
INDEX = ROOT / "index.php"


class TabRoutingTest(unittest.TestCase):
    def test_every_tab_links_to_an_explicit_view(self) -> None:
        source = VIEWS.read_text(encoding="utf-8")
        start = source.index("function hwi_tabs(")
        body = source[start : source.index("\n}", start)]
        # هیچ تبی نباید به نشانی بی‌پارامتر برود.
        self.assertNotIn(
            "'hardware-inventory.php'",
            body,
            "تبی به hardware-inventory.php بدون ?view= لینک شده؛ کلیک روی آن داشبورد را "
            "دوباره نشان می‌دهد (باگ ۱.۶۳.۱۴).",
        )
        self.assertIn("hardware-inventory.php?view=", body)
        # کلید «کامپیوترها» باید صریح باشد، نه استثنا.
        self.assertIn("$href = 'hardware-inventory.php?view=' . $key", body)
        self.assertNotIn("$key === 'computers' ?", body)
        # هایلایت تب فعال حفظ شود.
        self.assertIn("$on = $key === $active", body)
        self.assertIn("aria-current", body)

    def test_computer_list_route_renders_the_list_not_the_dashboard(self) -> None:
        page = PAGE.read_text(encoding="utf-8")
        # فهرست مجاز viewها شامل computers است.
        self.assertRegex(
            page,
            r"in_array\(\$hwiView, \['dashboard', 'computers'",
            "مسیر view=computers در فهرست viewهای مجاز Page.php نیست.",
        )
        # computers به hwi_render_view نرود (خودِ فهرست پایین‌تر رندر می‌شود).
        guard = re.search(r"if \(\$hwiView === 'computers'\) \{\n\s*\$hwiView = '';", page)
        self.assertIsNotNone(guard, "computers باید به رندر فهرست برگردد، نه به hwi_render_view")
        # داشبورد فقط برای درخواست بدون پارامتر پیش‌فرض شود.
        self.assertIn("if ($hwiView === '' && $selectedId === 0 && !$hwiHasAction)", page)

    def test_dashboard_offers_a_direct_link_to_the_list(self) -> None:
        dashboard = DASHBOARD.read_text(encoding="utf-8")
        self.assertIn(
            'href="hardware-inventory.php?view=computers"',
            dashboard,
            "داشبورد لینک مستقیم به فهرست رایانه‌ها ندارد.",
        )

    def test_returns_and_redirects_land_on_the_list(self) -> None:
        page = PAGE.read_text(encoding="utf-8")
        # هیچ ریدایرکتی نباید به نشانی بی‌پارامتر برگردد.
        self.assertNotIn(
            "header('Location: hardware-inventory.php'",
            page,
            "ریدایرکت بی‌پارامتر وجود دارد؛ بعد از عمل، کاربر به داشبورد می‌افتد نه فهرست.",
        )
        self.assertIn("header('Location: hardware-inventory.php?view=computers'", page)
        # لینک‌های بازگشت در صفحه.
        self.assertNotIn('href="hardware-inventory.php"', page)

        entry = ENTRY.read_text(encoding="utf-8")
        self.assertNotIn('href="hardware-inventory.php"', entry)
        self.assertIn('href="hardware-inventory.php?view=computers"', entry)

        index = INDEX.read_text(encoding="utf-8")
        legacy = (PAGE.parent / 'LegacyRoutes.php').read_text(encoding='utf-8')
        self.assertIn('hwi_redirect_retired_route();', index)
        self.assertIn("return 'hardware-inventory.php?view=computers'", legacy)
        self.assertIn("header('Location: ' . $destination, true, 303);", legacy)
        self.assertIn("if (!in_array($method, ['GET','HEAD'], true)) return '';", legacy)
        self.assertIn('http_response_code(405)', legacy)

    def test_module_pages_are_not_cached(self) -> None:
        page = PAGE.read_text(encoding="utf-8")
        self.assertIn("Cache-Control: no-store", page, "ماژول هدر no-store ندارد")


if __name__ == "__main__":
    unittest.main(verbosity=2)
