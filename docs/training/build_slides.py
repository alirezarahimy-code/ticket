# -*- coding: utf-8 -*-
"""
ساخت اسلایدهای کلیپ آموزشی — نسخهٔ ۲.

Pillow در این محیط libraqm ندارد، پس متن فارسی باید pre-shape شود
(arabic_reshaper) و بعد bidi-reorder شود. هر عرضی که اندازه می‌گیریم، روی
همان رشتهٔ shaped گرفته می‌شود تا تراز و شکستن خط با آنچه واقعاً کشیده
می‌شود یکی باشد.

بلوک کد: هر چیزی بین دو خط ``` یک بلوک است و داخل یک کادر تیرهٔ پیوسته
کشیده می‌شود. خط‌های بلند فقط سر فاصله می‌شکنند (هیچ کاراکتری حذف نمی‌شود)
و خط دوم به بعد با چهار فاصله تو می‌رود تا معلوم باشد ادامهٔ همان خط است.
"""
import os
import re
import sys

from PIL import Image, ImageDraw, ImageFont
import arabic_reshaper
from bidi.algorithm import get_display

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from scenes import SCENES

HERE = os.path.dirname(os.path.abspath(__file__))
W, H = 1600, 900
BG = (15, 23, 32)
PANEL = (22, 32, 44)
ACCENT = (56, 189, 168)
ACCENT_DIM = (38, 120, 110)
TEXT = (232, 240, 245)
MUTED = (140, 160, 175)
TERM = (10, 16, 23)
CODE_FG = (183, 234, 222)
OK = (74, 222, 128)
WARN = (251, 191, 36)

F_REG = os.path.join(HERE, "Vazirmatn-Regular.ttf")
F_BOLD = os.path.join(HERE, "Vazirmatn-Bold.ttf")
F_MONO = os.path.join(HERE, "DejaVuSansMono.ttf")

RTL = re.compile(r"[\u0590-\u08FF]")
PERSIAN = re.compile(r"[\u0600-\u06FF]")
CMDLET = re.compile(r"\b(Get|Set|New|Install|Add|Remove|Invoke|Test|Import|Export|"
                    r"Start|Stop|Restart|Enable|Disable|Join|Sync|Update|"
                    r"Select|Where|Format|Out)-[A-Z]")
FENCE = "```"


def shape(text):
    if not text:
        return ""
    if not RTL.search(text):
        return text
    return get_display(arabic_reshaper.reshape(text))


def has_rtl(text):
    return bool(RTL.search(text))


CODE_START = re.compile(
    r"^(\$|\.\\|cd |C:\\|Get-|Test-|Install-|Add-|New-|Invoke-|Start-|"
    r"Select-|Where-|Format-|gpmc)"
)
CODE_ANY = re.compile(
    r"\b(Get|Set|New|Install|Add|Remove|Invoke|Test|Import|Export|Start|Stop|"
    r"Restart|Enable|Disable|Select|Where|Format|Out|Join)-[A-Z]"
    r"|\$ROOT|\$zip|\$pcs|\$sent|\$all|\\\\(srv|SERVER|server)"
    r"|powershell\.exe|^\s*-[A-Z][A-Za-z]+ "
)


def is_command(line):
    """True وقتی خط یک دستور/مسیر است و باید در کادر کد بیاید."""
    s = line.strip()
    if not s:
        return False
    if PERSIAN.search(s):
        return False
    if s.startswith(("✅", "⚠", "❌", "•")):
        return False
    # یک مسیر تنها (مثل C:\xampp\htdocs\ticket) کد نیست؛ متن است.
    if re.match(r"^[A-Za-z]:\\[^\s]*$", s) or re.match(r"^\\\\[^\s]+$", s):
        return False
    if CODE_START.search(s):
        return True
    return bool(CODE_ANY.search(s))


def text_h(font, sample="آب"):
    b = font.getbbox(sample)
    return b[3] - b[1]


# Vazirmatn فلش و چند نماد را ندارد ولی DejaVu دارد. ترتیب را با bidi روی کل خط
# درست می‌کنیم و بعد فقط موقع کشیدن، قطعه‌های نماد را با فونت دوم می‌کشیم.
SYMBOL_RE = re.compile(r"([\u2190-\u21FF\u25B6-\u25C9\u2022])")


def visual_runs(text):
    """(رشته،是否是نماد) روی رشتهٔ نهاییِ آمادهٔ کشیدن."""
    shaped = shape(text)
    out = []
    for piece in SYMBOL_RE.split(shaped):
        if piece:
            out.append((piece, bool(SYMBOL_RE.fullmatch(piece))))
    return out


def draw_rtl(d, text, font, fill, right, y, sym_font=None):
    sym_font = sym_font or font
    runs = visual_runs(text)
    widths = [d.textlength(s, font=(sym_font if sym else font)) for s, sym in runs]
    x = right - sum(widths)
    for (s, sym), w in zip(runs, widths):
        d.text((x, y), s, font=(sym_font if sym else font), fill=fill)
        x += w


def width_of(d, text, font, sym_font):
    return sum(d.textlength(s, font=(sym_font if sym else font))
               for s, sym in visual_runs(text))


def draw_ltr(d, text, font, fill, left, y):
    d.text((left, y), text, font=font, fill=fill)


def width_of(d, text, font, sym_font):
    return sum(d.textlength(s, font=(sym_font if sym else font))
               for s, sym in visual_runs(text))


def wrap(d, text, font, max_w, indent="    ", measure=True, sym_font=None):
    """شکستن روی مرز فاصله؛ عرض روی همان چیزی سنجیده می‌شود که کشیده می‌شود."""
    words = text.split(" ")
    out, cur = [], ""
    for w in words:
        trial = (cur + " " + w).strip()
        if sym_font is not None:
            wid = width_of(d, trial, font, sym_font)
        else:
            wid = d.textlength(shape(trial) if measure else trial, font=font)
        if wid <= max_w or not cur:
            cur = trial
        else:
            out.append(cur)
            cur = indent + w
    if cur:
        out.append(cur)
    return out


# ---------------------------------------------------------------- layout ---
# هر خط به یک یا چند op تبدیل می‌شود. op = (kind, payload, height)
# kind: "code" (بلوک کد)، "text", "gap"
FA_DIGITS = "۰۱۲۳۴۵۶۷۸۹"


def renumber(lines):
    """شمارهٔ خطوطی که با «۱.» شروع می‌شوند را پشت سر هم می‌چیند."""
    out, n = [], None
    for raw in lines:
        m = re.match(r"^([\u06F1-\u06F9]|[1-9])\.(\s+)(?=\S)", raw)
        if m:
            n = 1 if n is None else n + 1
            digits = "".join(FA_DIGITS[int(ch)] for ch in str(n))
            raw = digits + "." + m.group(2) + raw[m.end():]
        out.append(raw)
    return out


def layout(d, lines, f_body, f_code, avail, f_sym=None):
    lines = renumber(lines)
    """خط‌ها را به عملیات قابل کشیدن تبدیل می‌کند.

    خروجی: لیست دیکشنری‌ها با کلیدهای y و h، به‌علاوهٔ ارتفاع کل.
    """
    ops = []
    y = 0
    in_code = False
    block = {"rows": [], "y": None, "h": 0}

    def flush_block():
        nonlocal y, block
        if not block["rows"]:
            block = {"rows": [], "y": None, "h": 0}
            return
        pad = 18
        top = block["y"]
        h = block["h"] + pad * 2
        ops.append({"kind": "codebox", "y": top, "h": h,
                    "rows": block["rows"]})
        y = top + h + 18
        block = {"rows": [], "y": None, "h": 0}

    for raw in lines:
        if raw.strip() == FENCE:
            if in_code:
                flush_block()
                in_code = False
            else:
                in_code = True
                block["y"] = y
            continue

        if in_code:
            for part in wrap(d, raw if raw else "", f_code, avail - 44,
                             indent="    ", measure=False):
                h = text_h(f_code) + 10
                block["rows"].append((part, block["h"]))
                block["h"] += h
            if not raw:
                block["rows"].append(("", block["h"]))
                block["h"] += text_h(f_code) // 2 + 6
            continue

        # تشخیص خودکار دستور: خط‌های دستور پشت سر هم یک کادر پیوسته می‌شوند
        if is_command(raw):
            if block["y"] is None:
                block["y"] = y
            for part in wrap(d, raw, f_code, avail - 44,
                             indent="    ", measure=False):
                h = text_h(f_code) + 12
                block["rows"].append((part, block["h"]))
                block["h"] += h
            continue
        if block["rows"]:
            flush_block()

        if not raw.strip():
            if block["rows"]:
                flush_block()
            # فاصلهٔ خالی در سنجش ارتفاع هم حساب می‌شود، وگرنه اسلاید سرریز می‌کند
            ops.append({"kind": "gap", "y": y, "h": 16})
            y += 16
            continue

        for part in wrap(d, raw, f_body, avail, sym_font=f_sym):
            ops.append({"kind": "text", "y": y, "h": text_h(f_body) + 14,
                        "text": part})
            y += text_h(f_body) + 14

    if block["rows"]:
        flush_block()
    return ops, y


def build(index, scene, total):
    sid, title, lines = scene
    img = Image.new("RGB", (W, H), BG)
    d = ImageDraw.Draw(img)

    LEFT, RIGHT = 60, W - 60
    PAD = 46

    d.rectangle([0, 0, 9, H], fill=ACCENT)
    f_step = ImageFont.truetype(F_BOLD, 26)
    d.text((LEFT, 30), "%02d / %02d" % (index + 1, total), font=f_step, fill=ACCENT)

    # ---- title
    f_title = ImageFont.truetype(F_BOLD, 46)
    ty = 76
    for ln in wrap(d, title, f_title, RIGHT - LEFT):
        if has_rtl(ln):
            draw_rtl(d, ln, f_title, TEXT, RIGHT, ty)
        else:
            draw_ltr(d, ln, f_title, TEXT, LEFT, ty)
        ty += text_h(f_title) + 12
    d.line([(LEFT, ty + 6), (RIGHT, ty + 6)], fill=ACCENT_DIM, width=2)

    panel_top = ty + 26
    panel_bot = H - 96
    d.rounded_rectangle([LEFT - 12, panel_top, RIGHT + 12, panel_bot],
                        radius=18, fill=PANEL)

    inner_l = LEFT + PAD
    inner_r = RIGHT - PAD
    avail = inner_r - inner_l
    room = (panel_bot - panel_top) - 60

    ops = None
    for bsize, msize in ((30, 21), (28, 20), (26, 18), (24, 17), (22, 16), (20, 15), (18, 14)):
        f_body = ImageFont.truetype(F_REG, bsize)
        f_code = ImageFont.truetype(F_MONO, msize)
        f_sym = ImageFont.truetype(F_MONO, bsize)
        cand, height = layout(d, lines, f_body, f_code, avail, f_sym)
        if height <= room:
            ops = cand
            break
    if ops is None:
        print("  !! %s still overflows at the smallest size (%d > %d)" % (sid, height, room))
        f_body = ImageFont.truetype(F_REG, 20)
        f_code = ImageFont.truetype(F_MONO, 15)
        f_sym = ImageFont.truetype(F_MONO, 20)
        ops, height = layout(d, lines, f_body, f_code, avail, f_sym)

    top = panel_top + 40
    for op in ops:
        y = top + op["y"]
        if op["kind"] == "gap":
            continue

        if op["kind"] == "codebox":
            d.rounded_rectangle([inner_l - 14, y, inner_r + 8, y + op["h"]],
                                radius=10, fill=TERM)
            d.rectangle([inner_l - 14, y, inner_l - 10, y + op["h"]], fill=ACCENT_DIM)
            for text, dy in op["rows"]:
                if text:
                    draw_ltr(d, text, f_code, CODE_FG, inner_l, y + 18 + dy)
            continue

        s = op["text"]
        col = TEXT
        if s.startswith("✅"):
            col = OK
        elif s.startswith("⚠") or s.startswith("❌"):
            col = WARN
        elif s.startswith("•"):
            col = MUTED

        if has_rtl(s):
            draw_rtl(d, s, f_body, col, inner_r, y, sym_font=f_sym)
        else:
            draw_ltr(d, s, f_body, col, inner_l, y)

    # ---- footer
    f_foot = ImageFont.truetype(F_REG, 20)
    d.line([(LEFT, H - 78), (RIGHT, H - 78)], fill=(40, 55, 70), width=1)
    d.text((LEFT, H - 62), "Hardware Inventory", font=f_foot, fill=MUTED)
    draw_rtl(d, "موجودی سخت‌افزار ۱.۶۳.۱۳", f_foot, MUTED, RIGHT, H - 64)
    d.rectangle([LEFT, H - 20, RIGHT, H - 14], fill=(35, 48, 60))
    done = (RIGHT - LEFT) * (index + 1) // total
    d.rectangle([LEFT, H - 20, LEFT + done, H - 14], fill=ACCENT)

    os.makedirs(os.path.join(HERE, "slides"), exist_ok=True)
    out = os.path.join(HERE, "slides", "%s.png" % sid)
    img.save(out, "PNG")
    return out


if __name__ == "__main__":
    total = len(SCENES)
    for i, (sid, title, lines) in enumerate(SCENES):
        p = build(i, (sid, title, lines), total)
        print("wrote", os.path.basename(p))
    print("done:", total, "slides")
