# -*- coding: utf-8 -*-
"""
ساخت کلیپ آموزشی — نسخهٔ ۲.

هر بخش یک فایل صوتی دارد و می‌تواند چند اسلاید داشته باشد؛ صدای بخش بین
اسلایدهایش تقسیم می‌شود (بر اساس تعداد خطوط هر اسلاید، با حداقل ۴ ثانیه).
"""
import json
import os
import subprocess
import sys

import imageio_ffmpeg

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)
from scenes import SECTIONS, all_slides

FFMPEG = imageio_ffmpeg.get_ffmpeg_exe()
SLIDES = os.path.join(HERE, "slides")
AUDIO = os.path.join(HERE, "audio2")
PARTS = os.path.join(HERE, "parts")
OUT = os.path.join(HERE, "hardware-inventory-training-fa.mp4")
MIN_SLIDE = 6.0
TAIL = 0.45


def run(args):
    p = subprocess.run(args, capture_output=True, text=True)
    if p.returncode != 0:
        sys.stderr.write(p.stderr[-4000:])
        raise SystemExit("ffmpeg failed")


def duration(path):
    p = subprocess.run([FFMPEG, "-i", path], capture_output=True, text=True)
    t = None
    for line in p.stderr.splitlines():
        if "Duration:" in line:
            t = line.split("Duration:")[1].split(",")[0].strip()
    if not t:
        raise SystemExit("no duration: " + path)
    h, m, s = t.split(":")
    return int(h) * 3600 + int(m) * 60 + float(s)


def split_time(total, weights):
    """زمان هر اسلاید، با تضمین حداقل MIN_SLIDE.

    الگوریتم: سهم نسبی حساب می‌شود؛ اگر اسلایدی کمتر از کف باشد، کف می‌گیرد
    و بقیهٔ زمان بین بقیه به نسبت وزن‌شان پخش می‌شود. تکرار تا وقتی همه بالای کف
    باشند یا زمان تمام شود.
    """
    n = len(weights)
    if n == 1:
        return [total]
    floor = min(MIN_SLIDE, total / n)
    fixed = [None] * n
    while True:
        free = [i for i in range(n) if fixed[i] is None]
        remaining = total - sum(fixed[i] for i in range(n) if fixed[i] is not None)
        wsum = sum(weights[i] for i in free)
        changed = False
        for i in free:
            share = remaining * weights[i] / wsum
            if share < floor:
                fixed[i] = floor
                changed = True
        if not changed or not free:
            break
        if remaining <= floor * len(free):
            for i in free:
                fixed[i] = remaining / len(free)
            break
    free = [i for i in range(n) if fixed[i] is None]
    if free:
        remaining = total - sum(x for x in fixed if x is not None)
        wsum = sum(weights[i] for i in free)
        for i in free:
            fixed[i] = remaining * weights[i] / wsum
    return fixed


def main():
    os.makedirs(PARTS, exist_ok=True)
    plan = []
    for i, sec in enumerate(SECTIONS, start=1):
        clip = os.path.join(AUDIO, "%02d.mp3" % i)
        if not os.path.exists(clip):
            raise SystemExit("missing audio: " + clip)
        dur = duration(clip)
        # وزن = مجموع کاراکترهای اسلاید (خطوط کد سنگین‌ترند)
        def weight(lines):
            # تعداد خطوط مهم‌تر از طول است: هر خط باید خوانده شود
            return max(len(lines) * 1.0 + sum(len(x) for x in lines) / 260.0, 6.0)
        weights = [weight(sl[2]) for sl in sec["slides"]]
        spans = split_time(dur, weights)
        for j, (sl) in enumerate(sec["slides"]):
            sid = sl[0]
            plan.append({
                "clip": clip, "slide": os.path.join(SLIDES, sid + ".png"),
                "sid": sid, "start": sum(spans[:j]), "len": spans[j],
            })
    plan[-1]["len"] += TAIL

    # هر اسلاید یک قطعهٔ ویدیویی، صدا از موقعیت خودش بریده می‌شود
    parts, total = [], 0.0
    for k, item in enumerate(plan, start=1):
        out = os.path.join(PARTS, "%03d.mp4" % k)
        run([
            FFMPEG, "-y",
            "-loop", "1", "-framerate", "25", "-i", item["slide"],
            "-ss", "%.3f" % item["start"], "-i", item["clip"],
            "-af", "apad=pad_dur=1.0",
            "-c:v", "libx264", "-preset", "medium", "-crf", "20",
            "-pix_fmt", "yuv420p", "-r", "25",
            "-c:a", "aac", "-b:a", "160k", "-ar", "44100", "-ac", "2",
            "-t", "%.3f" % item["len"], out,
        ])
        total += item["len"]
        parts.append(out)
        print("  %-13s %6.2fs  (from %.1fs)" % (item["sid"], item["len"], item["start"]))

    lst = os.path.join(PARTS, "list.txt")
    with open(lst, "w", encoding="utf-8") as fh:
        for p in parts:
            fh.write("file '%s'\n" % p.replace("\\", "/"))
    run([FFMPEG, "-y", "-f", "concat", "-safe", "0", "-i", lst,
         "-c", "copy", "-movflags", "+faststart", OUT])

    got = duration(OUT)
    print("\nout : %s" % OUT)
    print("size: %.1f MB" % (os.path.getsize(OUT) / 1048576))
    print("plan: %.1fs = %d:%02d   file: %.1fs" % (total, int(total) // 60, int(total) % 60, got))
    if abs(got - total) > 1.5:
        print("WARNING: duration mismatch")
    json.dump(plan, open(os.path.join(PARTS, "plan.json"), "w"), indent=2, ensure_ascii=False)


if __name__ == "__main__":
    main()
