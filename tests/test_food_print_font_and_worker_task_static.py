#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""آزمون‌های استاتیک «فونت چاپ فیش» و «نام تسک Worker» (انتشار ۱.۶۳.۱۲-r4).

پس‌زمینهٔ باگ‌ها (گزارش کاربر پس از جابه‌جایی سرور از سرور ۱ به سرور ۲):
1) فونت فیش چاپ‌شده Tahoma و درشت بود، در حالی که پیش‌نمایش طراحی سالم بود؛
   چون فونت قالب روی سرور جدید نصب نبود و GD بی‌صدا به Tahoma می‌افتاد و
   پرینت هم می‌توانست بی‌صدا به رندرر قدیمیِ متنی بیفتد.
2) آزمون سلامت می‌گفت «تسک food-ticket-worker پیدا نشد»، در حالی که نصب‌کنندهٔ
   رسمی تسک را با نام FoodTicket-Worker می‌سازد.
"""

from __future__ import annotations

import re
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
TTF_MAGIC = b"\x00\x01\x00\x00\x00"


def read(rel: str) -> str:
    return (ROOT / rel).read_text(encoding="utf-8")


class FoodPrintFontStaticTests(unittest.TestCase):
    def test_bundled_persian_ttf_fonts_exist_and_are_valid(self) -> None:
        for name in ("Vazirmatn-Regular.ttf", "Vazirmatn-Bold.ttf"):
            path = ROOT / "assets/fonts" / name
            self.assertTrue(path.is_file(), f"فونت همراه سامانه موجود نیست: {name}")
            data = path.read_bytes()
            self.assertTrue(data.startswith(TTF_MAGIC), f"فایل {name} یک TTF معتبر نیست")
            self.assertGreater(len(data), 60_000, f"فایل {name} به‌طور غیرمنتظره کوچک است")

    def test_gd_font_resolution_prefers_bundled_font_before_tahoma(self) -> None:
        code = read("food-ticket-templates.php")
        self.assertIn("function food_ticket_tpl_find_font(", code)
        match = re.search(r"foreach \(\[(.*?)\] as \$fam\)", code)
        self.assertIsNotNone(match, "حلقهٔ انتخاب خانوادهٔ فونت پیدا نشد")
        families = [part.strip().strip("'\"") for part in match.group(1).split(",")]
        self.assertIn("Vazirmatn", families)
        self.assertIn("Tahoma", families)
        self.assertLess(
            families.index("Vazirmatn"),
            families.index("Tahoma"),
            "فونت همراه سامانه باید قبل از Tahoma بررسی شود",
        )
        self.assertIn("food_ticket_tpl_font_substitutions", code)
        self.assertIn("food_ticket_tpl_font_dirs", code)
        self.assertIn("food_ticket_tpl_font_inventory", code)

    def test_legacy_netprint_renderer_also_prefers_bundled_font(self) -> None:
        code = read("food-ticket-netprint.php")
        start = code.index("function food_ticket_np_find_font_for(")
        body = code[start:start + 2600]
        self.assertIn("food_ticket_tpl_find_font", body)
        # فونت همراه سامانه باید پیش از زنجیرهٔ جانشین ویندوز (Tahoma/Arial) بررسی شود
        self.assertIn("جایگزین مطمئن ویندوز", body)
        self.assertLess(body.index("assets/fonts/"), body.index("جایگزین مطمئن ویندوز"))

    def test_network_print_never_silently_falls_back_to_legacy_renderer(self) -> None:
        code = read("food-ticket-runtime.php")
        start = code.index("function food_ticket_send_raw_payload(")
        body = code[start:start + 5200]
        self.assertIn("food-ticket-templates.php", body)
        self.assertIn("require_once", body)
        self.assertIn("legacy net renderer used", body)
        self.assertIn("plain-text windows fallback used", body)

    def test_print_log_records_real_fonts(self) -> None:
        code = read("food-ticket-templates.php")
        self.assertIn("function food_ticket_tpl_fonts_label(", code)
        idx = code.index("function food_ticket_tpl_network_payload(")
        payload_body = code[idx:idx + 2600]
        self.assertIn("food_ticket_tpl_fonts_label", payload_body)

    def test_designer_preview_uses_server_resolved_font(self) -> None:
        js = read("food-ticket-web/assets/food-designer.js")
        self.assertIn("fontMap", js)
        self.assertIn("fdCssFont", js)
        self.assertIn("fdUsedFamily", js)
        self.assertIn("PrintVazirmatn", js)
        self.assertNotIn("esc(e.font_family) + '\\',Tahoma,sans-serif", js)
        self.assertNotIn("Tahoma,sans-serif;font-size:", js.replace("chain.push('Tahoma', 'sans-serif')", ""))

    def test_help_chatbot_and_release_notes_document_the_font_fix(self) -> None:
        self.assertIn("storage/fonts", read("help-guide.php"))
        self.assertIn("assets/fonts", read("help-guide.php"))
        self.assertIn("Vazirmatn", read("help-guide.php"))
        chatbot = read("chatbot.php")
        self.assertIn("food_print_font", chatbot)
        self.assertIn("FoodTicket-Worker", chatbot)
        notes = read("lib/release-notes.php")
        self.assertIn("'rev' => '20261204-r7'", notes)
        self.assertIn("FoodTicket-Worker", notes)


class FoodWorkerTaskStaticTests(unittest.TestCase):
    def test_selftest_no_longer_queries_the_wrong_task_name(self) -> None:
        code = read("food-ticket-selftest.php")
        self.assertNotIn('schtasks /Query /TN "food-ticket-worker"', code)
        self.assertIn("FoodTicket-Worker", code)
        self.assertIn("schtasks /Query /FO CSV /NH", code)
        # نام واقعی تسک باید گزارش شود، نه یک پیام ثابت دربارهٔ نام دیگر
        self.assertIn("در Task Scheduler ثبت شده است", code)
        self.assertIn("run-food-worker-service.cmd", code)

    def test_diagnose_tools_query_canonical_task_name(self) -> None:
        for rel in ("tools/diagnose_food_worker.php", "tools/diagnose_food_full.php"):
            code = read(rel)
            self.assertIn("FoodTicket-Worker", code, rel)
            self.assertNotIn("schtasks /Query /TN \"Food Ticket PHP Worker\"", code, rel)

    def test_selftest_reports_font_and_render_diagnostics(self) -> None:
        code = read("food-ticket-selftest.php")
        self.assertIn("فونت‌های چاپ قالب", code)
        self.assertIn("موتور رندر قالب طراحی", code)
        self.assertIn("food_ticket_tpl_find_font", code)
        self.assertIn("food_ticket_tpl_font_substitutions", code)

    def test_worker_wrapper_is_self_locating_after_a_server_move(self) -> None:
        wrapper = read("run-food-worker-service.cmd")
        self.assertIn("%~dp0", wrapper, "مسیر راه‌انداز باید از محل خود فایل گرفته شود")
        self.assertNotIn(
            "xampp\\htdocs",
            wrapper,
            "مسیر مطلق سرور قبلی نباید در راه‌انداز ثابت شده باشد",
        )
        self.assertIn("FOOD_PHP", wrapper)
        self.assertIn("where php.exe", wrapper)
        self.assertIn("storage\\food_ticket_logs", wrapper)
        # شکست باید در لاگ دیده شود، نه بی‌صدا
        self.assertIn("FATAL php.exe not found", wrapper)
        self.assertIn("FATAL config not found", wrapper)

    def test_windows_spooler_loads_bundled_fonts_privately(self) -> None:
        code = read("food-ticket-templates.php")
        self.assertIn("function food_ticket_tpl_windows_font_files(", code)
        self.assertIn("'font_files' => food_ticket_tpl_windows_font_files(),", code)
        script_start = code.index("$installed = @((New-Object System.Drawing.Text.InstalledFontCollection)")
        script = code[script_start:code.index("PS;", script_start)]
        self.assertIn("PrivateFontCollection", script)
        self.assertIn("AddFontFile", script)
        # فونت خصوصی باید قبل از Tahoma بررسی شود
        self.assertLess(script.index("privateNormMap.ContainsKey"), script.index("return @{ name = 'Tahoma'"))
        # ساخت Font باید با FontFamily (نه فقط نام) انجام شود تا GDI+ فونت خصوصی را بردارد
        self.assertIn("New-Object System.Drawing.Font($pick.family", script)
        self.assertIn("font_private", script)
        self.assertIn("font_files_loaded", script)

    def test_last_printed_raster_is_saved_for_comparison(self) -> None:
        code = read("food-ticket-netprint.php")
        self.assertIn("LAST_PRINT.txt", code)
        self.assertIn("function food_ticket_np_prune_print_images(", code)
        selftest = read("food-ticket-selftest.php")
        self.assertIn("آخرین تصویر ارسالی به چاپگر", selftest)
        self.assertIn("حالت چاپ و منبع تصویر کاغذ", selftest)
        self.assertIn("فونت‌های قابل استفاده در چاپ", selftest)
        guide = read("help-guide.php")
        self.assertIn("PrivateFontCollection", guide)
        self.assertIn("LAST_PRINT", guide)
        self.assertIn("food_print_paper_font", read("chatbot.php"))

    def test_worker_process_lock_warning_uses_real_flock_liveness(self) -> None:
        code = read("food-ticket-selftest.php")
        self.assertIn("function food_ticket_selftest_lock_is_held(", code)
        self.assertIn("LOCK_EX | LOCK_NB", code)
        # هشدار باید به «قفل آزاد است» گره خورده باشد، نه فقط به قدمت فایل
        start = code.index("$lockRel = 'storage/food-worker-process.lock';")
        body = code[start:start + 2600]
        self.assertIn("$lockHeld === true", body)
        self.assertIn("$lockHeld === false", body)
        self.assertIn("'ok'", body.split("$lockHeld === true")[1].split("}")[0])
        self.assertNotIn("فایل قفل را حذف کنید", code)
        self.assertIn("قدمت فایل ملاک نیست", code)

    def test_worker_refreshes_the_lock_timestamp_each_cycle(self) -> None:
        worker = read("cron/food_ticket_worker.php")
        self.assertIn("flock($instanceLock, LOCK_EX | LOCK_NB)", worker)
        self.assertIn("touch($storageDir . '/food-worker-process.lock')", worker)
        # قفل فلک نباید در چرخه آزاد شود
        self.assertNotIn("flock($instanceLock, LOCK_UN)", worker)

    def test_prewindow_check_also_probes_the_lock(self) -> None:
        tool = read("tools/prewindow_check.php")
        self.assertIn("flock($lockHandle, LOCK_EX | LOCK_NB)", tool)
        self.assertIn("قفل کهنه", tool)  # قرارداد آزمون آفلاین ابزار
        self.assertIn("این فایل به‌تنهایی مانع Worker نیست", tool)

    def test_selftest_surfaces_the_worker_wrapper_log(self) -> None:
        code = read("food-ticket-selftest.php")
        self.assertIn("لاگ راه‌انداز Worker", code)
        self.assertIn("worker-*.log", code)

    def test_selftest_stays_read_only(self) -> None:
        code = read("food-ticket-selftest.php")
        for forbidden in ("INSERT INTO", "DELETE FROM", "UPDATE food_ticket_events", "UPDATE food_ticket_config"):
            self.assertNotIn(forbidden, code, f"آزمون سلامت باید فقط‌خواندنی بماند: {forbidden}")


if __name__ == "__main__":
    unittest.main(verbosity=2)
