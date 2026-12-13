# -*- coding: utf-8 -*-
"""
ساخت کلیپ آموزشی: هر اسلاید به اندازهٔ صدای همان بخش روی صفحه می‌ماند،
بعد همهٔ بخش‌ها پشت سر هم به یک mp4 تبدیل می‌شوند.
"""
import json
import os
import subprocess
import sys

import imageio_ffmpeg

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)
from scenes import SCENES

FFMPEG = imageio_ffmpeg.get_ffmpeg_exe()
SLIDES = os.path.join(HERE, "slides")
AUDIO = os.path.join(HERE, "audio")
PARTS = os.path.join(HERE, "parts")
OUT = os.path.join(HERE, "hardware-inventory-training-fa.mp4")


def run(args):
    p = subprocess.run(args, capture_output=True, text=True)
    if p.returncode != 0:
        sys.stderr.write(p.stderr[-4000:])
        raise SystemExit("ffmpeg failed: %s" % " ".join(args[:6]))


def duration(path):
    p = subprocess.run([FFMPEG, "-i", path], capture_output=True, text=True)
    for line in p.stderr.splitlines():
        if "Duration:" in line:
            t = line.split("Duration:")[1].split(",")[0].strip()
    h, m, s = t.split(":")
    return int(h) * 3600 + int(m) * 60 + float(s)


def main():
    os.makedirs(PARTS, exist_ok=True)
    parts, total = [], 0.0
    for i, (sid, _title, _lines, _speech) in enumerate(SCENES, start=1):
        slide = os.path.join(SLIDES, "%s.png" % sid)
        clip = os.path.join(AUDIO, "%02d.mp3" % i)
        for f in (slide, clip):
            if not os.path.exists(f):
                raise SystemExit("missing: " + f)
        dur = duration(clip)
        # A touch of tail padding so the last word is not cut off.
        hold = round(dur + 0.35, 3)
        total += hold
        part = os.path.join(PARTS, "%02d.mp4" % i)
        run([
            FFMPEG, "-y",
            "-loop", "1", "-framerate", "25", "-i", slide,
            "-i", clip,
            "-af", "apad=pad_dur=0.35",
            "-c:v", "libx264", "-preset", "medium", "-crf", "20",
            "-pix_fmt", "yuv420p", "-r", "25",
            "-c:a", "aac", "-b:a", "160k", "-ar", "44100", "-ac", "2",
            "-t", str(hold), "-shortest", part,
        ])
        parts.append(part)
        print("part %02d  %-12s %6.2fs" % (i, sid, hold))

    lst = os.path.join(PARTS, "list.txt")
    with open(lst, "w", encoding="utf-8") as fh:
        for p in parts:
            fh.write("file '%s'\n" % p.replace("\\", "/"))
    run([FFMPEG, "-y", "-f", "concat", "-safe", "0", "-i", lst,
         "-c", "copy", "-movflags", "+faststart", OUT])

    got = duration(OUT)
    print("\nout : %s" % OUT)
    print("size: %.1f MB" % (os.path.getsize(OUT) / 1048576))
    print("plan: %.1fs   file: %.1fs" % (total, got))
    if abs(got - total) > 1.5:
        print("WARNING: duration mismatch")
    json.dump({"planned": total, "actual": got},
              open(os.path.join(PARTS, "timing.json"), "w"), indent=2)


if __name__ == "__main__":
    main()
