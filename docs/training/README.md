# کلیپ آموزشی استخراج شناسنامه — ۱.۶۳.۱۳

`hardware-inventory-training-fa.mp4` — ۱۳ اسلاید، ۹ دقیقه و ۵۳ ثانیه، صدا فارسی.

## سرور و مسیرهای این کلیپ
- سرور: `srv-ticket`
- سامانه: `C:\xampp\htdocs\ticket`

## ساخت مجدد
```
python3 build_slides.py        # ۱۳ تصویر در slides/
python3 build_commands_doc.py  # COMMANDS-FA.md از همان منبع
python3 build_video.py         # mp4 با صدا از audio2/
```

## فایل‌ها
| مسیر | توضیح |
|---|---|
| `scenes.py` | متن هر اسلاید + روایت هر بخش (منبع یگانه) |
| `build_slides.py` | رندر اسلاید؛ pre-shape فارسی با arabic_reshaper + bidi |
| `build_video.py` | چسباندن اسلایدها به صدا و ساخت mp4 |
| `audio2/01..10.mp3` | روایت بخش‌ها |
| `slides/*.png` | ۱۳ اسلاید ۱۶۰۰×۹۰۰ |
| `COMMANDS-FA.md` | فهرست دستورها، عیناً به ترتیب (خودکار از `scenes.py`) |
| `build_commands_doc.py` | ساخت `COMMANDS-FA.md` از همان منبع کلیپ |
| `Vazirmatn-Regular.ttf`, `Vazirmatn-Bold.ttf` | فونت فارسی |
| `DejaVuSansMono.ttf` | فونت دستورها و فلش‌ها |

## نکتهٔ فنی
Pillow در این محیط `libraqm` ندارد، پس هر خط فارسی باید pre-shape و bidi شود
و **عرض روی رشتهٔ shaped** سنجیده شود. فلش‌ها (←) در Vazirmatn نیستند؛ بعد از
bidi، فقط هنگام کشیدن با DejaVu کشیده می‌شوند تا ترتیب جمله به‌هم نریزد.
