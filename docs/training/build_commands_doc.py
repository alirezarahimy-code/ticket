# -*- coding: utf-8 -*-
"""
ساخت فایل دستورها از همان منبع کلیپ.

کلیپ و این فایل هر دو از scenes.py ساخته می‌شوند، پس دستورها همیشه یکی است.
"""
import os
import re
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)
import build_slides as B
from scenes import SECTIONS, SERVER, ROOT

OUT = os.path.join(HERE, "COMMANDS-FA.md")

HEADER = """# فهرست دستورهای کلیپ — عیناً به ترتیب

همهٔ دستورها همان‌هایی هستند که در کلیپ آموزشی گفته و نشان داده شده‌اند،
به همان ترتیب. هیچ دستوری خلاصه نشده است.

**سرور:** `{server}`
**مسیر سامانه:** `{root}`

> هر دستور را عیناً در PowerShell (Run as administrator) بزنید.
> دستورهای داخل کادر، یک واحد هستند و باید با هم اجرا شوند.

---

"""


def is_note(line):
    s = line.strip()
    return bool(re.match(r"^(«.+»|یا |دقت|سپس|اول |بعد |اگر |# )", s)) or s.endswith(":")


# در کلیپ، بررسی اشتراک‌ها به اسلاید اجرای واقعی چسبیده است تا صدا و اسلاید
# با هم بخوانند. در این سند، آن را گام جدا می‌کنیم تا شماره‌ها پشت سر هم باشد.
SPLIT = {
    # sid: (عنوان گام دوم, نشانگر شروع, شمارهٔ گام دوم)
    "07-realrun": ("بازبینی دو اشتراک و فایل‌ها", "بررسی اشتراک‌ها:", "۷"),
}


def render_section(si, sec):
    out = []
    for sl in sec["slides"]:
        sid, title, lines = sl
        if sid in SPLIT:
            sub_title, marker, sub_num = SPLIT[sid]
            head = list(lines[:lines.index(marker)]) if marker in lines else list(lines)
            tail = list(lines[lines.index(marker):]) if marker in lines else []
            out.append("## %s" % title)
            out.append("")
            out.extend(render_lines(head))
            out.append("## گام %s — %s" % (sub_num, sub_title))
            out.append("")
            # نشانگر تکراری است؛ از عنوان گام حذفش می‌کنیم
            out.extend(render_lines(tail[1:] if tail else []))
            continue
        out.append("## %s" % title)
        out.append("")
        out.extend(render_lines(lines))
    return out


def render_lines(lines):
    out = []
    block = []

    def flush():
        nonlocal block
        if block:
            out.append("```powershell")
            out.extend(block)
            out.append("```")
            out.append("")
            block = []

    if True:
        for raw in lines:
            if B.is_command(raw):
                block.append(raw)
                continue
            flush()
            if not raw.strip():
                continue
            s = raw.strip()
            if s.startswith("✅"):
                body = s.lstrip("✅ ").strip()
                # «✅ بررسی:» فقط یک سرتیتر است، نه یک انتظار
                if body.endswith(":"):
                    out.append("**" + body + "**")
                else:
                    out.append("**انتظار:** " + body)
            elif s.startswith("⚠") or s.startswith("❌"):
                out.append("**هشدار:** " + s.lstrip("⚠❌ ").strip())
            elif re.match(r"^[\u06F1-\u06F9]\.", s) or re.match(r"^[0-9]+\.", s):
                out.append(s)
            else:
                out.append(s)
            out.append("")
        flush()
    return out


def main():
    parts = [HEADER.format(server=SERVER, root=ROOT)]
    for si, sec in enumerate(SECTIONS, start=1):
        parts.extend(render_section(si, sec))
        parts.append("---")
        parts.append("")
    text = "\n".join(parts).rstrip() + "\n"
    # خطوط خالی پشت سر هم را یکی کن
    text = re.sub(r"\n{3,}", "\n\n", text)

    with open(OUT, "w", encoding="utf-8") as fh:
        fh.write(text)

    cmds = sum(1 for sec in SECTIONS for sl in sec["slides"]
               for l in sl[2] if B.is_command(l))
    print("wrote %s" % OUT)
    print("commands: %d   slides: %d" % (cmds, sum(len(s["slides"]) for s in SECTIONS)))


if __name__ == "__main__":
    main()
