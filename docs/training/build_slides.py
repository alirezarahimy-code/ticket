# -*- coding: utf-8 -*-
"""
ساخت اسلایدهای کلیپ آموزشی با Pillow.

Pillow here has no libraqm, so it cannot do complex text layout itself. Persian
must be shaped (letters joined) and reordered right-to-left before drawing.
Both steps are applied to every string, and every width is measured on the
shaped string so alignment and wrapping agree with what is actually painted.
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
CODE_BG = (12, 18, 26)
CODE_FG = (176, 232, 220)
OK = (74, 222, 128)
WARN = (251, 191, 36)

F_REG = os.path.join(HERE, "Vazirmatn-Regular.ttf")
F_BOLD = os.path.join(HERE, "Vazirmatn-Bold.ttf")
F_MONO = os.path.join(HERE, "DejaVuSansMono.ttf")

RTL = re.compile(r"[\u0590-\u08FF]")
CODE_HINT = re.compile(
    r"^\s*(\$|\.\\|cd |php |icacls|gpmc|Get-|Set-|Test-|New-|Invoke-|Import-|Install-|"
    r"Add-|Unregister-|Register-|Start-|Restart-|Stop-|\||-NoProfile)"
)
PERSIAN = re.compile(r"[\u0600-\u06FF]")


def shape(text):
    """Shape and reorder a logical line for painting."""
    if not text:
        return ""
    if not RTL.search(text):
        return text
    return get_display(arabic_reshaper.reshape(text))


def has_rtl(text):
    return bool(RTL.search(text))


def split_runs(text):
    """Split a mixed line into consecutive Persian / non-Persian runs.

    Pillow here has no libraqm, so bidi on a mixed line moves the ASCII parts to
    the wrong side. Painting each run separately, from the right edge, reproduces
    what a real RTL layout engine does for these instruction lines.
    """
    runs, cur, cur_is_fa = [], "", None
    for ch in text:
        is_fa = bool(PERSIAN.match(ch))
        if cur_is_fa is None or is_fa == cur_is_fa:
            cur += ch
            cur_is_fa = is_fa
        else:
            runs.append((cur, cur_is_fa))
            cur, cur_is_fa = ch, is_fa
    if cur:
        runs.append((cur, cur_is_fa))
    return runs


def majority_latin(text):
    """True when a line reads as English/code and must NOT be bidi-reordered.

    Lines like "1. Group Policy Objects   Ticket Hardware Inventory Collector"
    contain a Persian digit but are really Latin. Running bidi on them moves the
    number to the wrong end and reverses the segments.
    """
    lat = sum(1 for c in text if c.isascii() and c.isalpha())
    per = len(PERSIAN.findall(text))
    return lat > per


CMDLET = re.compile(r"\b(Get|Set|New|Install|Add|Remove|Invoke|Test|Import|Export|"
                   r"Start|Stop|Restart|Enable|Disable|Join|Sync|Update)-[A-Z]")


def is_code(line):
    s = line.strip()
    if not s:
        return False
    if CODE_HINT.search(s):
        return True
    if CMDLET.search(s) and not PERSIAN.search(s):
        return True
    syms = sum(1 for c in s if c in '\\/:?=$\'"|<>[]{}()')
    pers = len(PERSIAN.findall(s))
    return syms >= 4 and pers <= 3


def is_step(line):
    """A numbered instruction: starts with ۱. or 1. and mixes Persian with names."""
    return bool(re.match(r"^\s*[0-9\u06F0-\u06F9]+\.", line))


def text_h(font, sample="آب"):
    b = font.getbbox(sample)
    return b[3] - b[1]


def draw_rtl(d, text, font, fill, right, y):
    """Paint a shaped line so that it ends exactly at `right`."""
    s = shape(text)
    w = d.textlength(s, font=font)
    d.text((right - w, y), s, font=font, fill=fill)
    return w


def draw_ltr(d, text, font, fill, left, y):
    d.text((left, y), text, font=font, fill=fill)
    return d.textlength(text, font=font)


def wrap(d, text, font, max_w):
    """Wrap on word boundaries, measuring the SHAPED width each time."""
    words = text.split(" ")
    out, cur = [], ""
    for w in words:
        trial = (cur + " " + w).strip()
        if d.textlength(shape(trial), font=font) <= max_w or not cur:
            cur = trial
        else:
            out.append(cur)
            cur = w
    if cur:
        out.append(cur)
    return out


def wrap_plain(d, text, font, max_w):
    words = text.split(" ")
    out, cur = [], ""
    for w in words:
        trial = (cur + " " + w).strip()
        if d.textlength(trial, font=font) <= max_w or not cur:
            cur = trial
        else:
            out.append(cur)
            cur = w
    if cur:
        out.append(cur)
    return out


def measure_height(d, lines, f_body, f_code, avail, start_y):
    """Predict the painted height of the body so the slide can auto-shrink."""
    y = start_y
    for raw in lines:
        if not raw.strip():
            y += 16
            continue
        if is_code(raw):
            chunks, cur = [], ""
            for w in raw.split(" "):
                trial = (cur + " " + w).strip()
                if d.textlength(trial, font=f_code) <= avail - 40 or not cur:
                    cur = trial
                else:
                    chunks.append(cur)
                    cur = "    " + w
            if cur:
                chunks.append(cur)
            for ch in chunks:
                y += text_h(f_code, ch) + 26
        else:
            for part in wrap(d, raw, f_body, avail):
                y += text_h(f_body) + 12
    return y - start_y


def build(index, scene, total):
    sid, title, lines, _speech = scene
    img = Image.new("RGB", (W, H), BG)
    d = ImageDraw.Draw(img)

    f_title = ImageFont.truetype(F_BOLD, 50)
    f_step = ImageFont.truetype(F_BOLD, 28)
    f_body = ImageFont.truetype(F_REG, 31)
    f_code = ImageFont.truetype(F_MONO, 25)
    f_foot = ImageFont.truetype(F_REG, 20)

    LEFT = 60
    RIGHT = W - 60
    PAD = 60

    # accent bar
    d.rectangle([0, 0, 9, H], fill=ACCENT)

    # header
    d.text((LEFT, 30), "%02d / %02d" % (index + 1, total), font=f_step, fill=ACCENT)
    ty = 82
    for ln in wrap(d, title, f_title, RIGHT - LEFT):
        if has_rtl(ln):
            draw_rtl(d, ln, f_title, TEXT, RIGHT, ty)
        else:
            draw_ltr(d, ln, f_title, TEXT, LEFT, ty)
        ty += text_h(f_title) + 16
    d.line([(LEFT, ty + 8), (RIGHT, ty + 8)], fill=ACCENT_DIM, width=2)

    # body panel
    panel_top = ty + 34
    panel_bot = H - 86
    d.rounded_rectangle([LEFT - 10, panel_top, RIGHT + 10, panel_bot],
                        radius=18, fill=PANEL)

    inner_l = LEFT + PAD
    inner_r = RIGHT - PAD
    avail = inner_r - inner_l
    # Auto-fit: pick the largest body size whose content still fits the panel.
    for size in (31, 29, 27, 25, 23, 21, 19):
        f_body = ImageFont.truetype(F_REG, size)
        f_code = ImageFont.truetype(F_MONO, max(size - 5, 15))
        if measure_height(d, lines, f_body, f_code, avail, panel_top + 26) <= (panel_bot - panel_top - 110):
            break
    y = panel_top + 26

    def emit_code(raw):
        nonlocal y
        font = f_code
        # Split a long command at spaces and paint it as several stacked boxes,
        # so nothing is ever clipped by the panel edge.
        chunks, cur = [], ""
        for w in raw.split(" "):
            trial = (cur + " " + w).strip()
            if d.textlength(trial, font=font) <= avail - 40 or not cur:
                cur = trial
            else:
                chunks.append(cur)
                cur = "    " + w  # indent continuation
        if cur:
            chunks.append(cur)
        for ch in chunks:
            tw = d.textlength(ch, font=font)
            h = text_h(font, ch)
            d.rounded_rectangle([inner_l, y - 7, min(inner_l + tw + 26, inner_r), y + h + 15],
                                radius=9, fill=CODE_BG)
            d.text((inner_l + 13, y), ch, font=font, fill=CODE_FG)
            y += h + 26

    for raw in lines:
        if not raw.strip():
            y += 16
            continue
        if is_code(raw):
            emit_code(raw)
            continue

        font = f_body
        col = TEXT
        s = raw.strip()
        if s.startswith("✅"):
            col = OK
        elif s.startswith("⚠") or s.startswith("❌"):
            col = WARN
        elif s.startswith("•") or s.startswith("←"):
            col = MUTED

        # A step line is mostly Latin names with a Persian verb: bidi would shuffle
        # the numbered list, so it is drawn as plain left-to-right and the Persian
        # words inside it are still shaped correctly by the font.
        # Latin-only line (a path, a name): draw left to right, never reversed.
        if not has_rtl(s):
            for part in wrap_plain(d, s, font, avail):
                draw_ltr(d, part, font, col, inner_l, y)
                y += text_h(font) + 12
            continue

        for part in wrap(d, raw, font, avail):
            if has_rtl(part):
                draw_rtl(d, part, font, col, inner_r, y)
            else:
                draw_ltr(d, part, font, col, inner_l, y)
            y += text_h(font) + 12

        if y > panel_bot - 40:
            break

    # footer — text baseline is kept clear of the progress bar
    d.line([(LEFT, H - 78), (RIGHT, H - 78)], fill=(40, 55, 70), width=1)
    d.text((LEFT, H - 62), "Hardware Inventory", font=f_foot, fill=MUTED)
    draw_rtl(d, "موجودی سخت‌افزار ۱.۶۳.۱۳", f_foot, MUTED, RIGHT, H - 64)
    # progress
    d.rectangle([LEFT, H - 20, RIGHT, H - 14], fill=(35, 48, 60))
    done = (RIGHT - LEFT) * (index + 1) // total
    d.rectangle([LEFT, H - 20, LEFT + done, H - 14], fill=ACCENT)

    os.makedirs(os.path.join(HERE, "slides"), exist_ok=True)
    out = os.path.join(HERE, "slides", "%s.png" % sid)
    img.save(out, "PNG")
    return out


if __name__ == "__main__":
    total = len(SCENES)
    for i, sc in enumerate(SCENES):
        print("wrote", build(i, sc, total))
    print("done:", total, "slides")
