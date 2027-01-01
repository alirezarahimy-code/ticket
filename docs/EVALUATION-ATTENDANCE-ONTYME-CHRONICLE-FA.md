# گزارش ارزیابیٔ فنی: OnTyme و Chronicle برای حضور و غیاب

> تاریخ: ۲۰۲۷-۰۱-۰۱ · شاخهٔ فعال: `arena/b903e88f-ticket` · نسخهٔ سامانهٔ موجود: `1.63.12`
> منشأ: «دستور بررسی» ارائه‌شدهٔ کاربر (ارزیابی دو سامانهٔ حضور و غیاب برای یکپارچه‌سازی با سامانهٔ PHP موجود)
> روش بررسی: دانلود و بازبینیٔ واقعی مخازن از GitHub (نه فقط مستندات) + پاسخ‌های GitHub API + بازبینی schema و کد منبع.

---

## ۰. خلاصهٔ اجرایی

- **Chronicle** (منشأ واقعی: `AradFarab/Chronicle`، GPLv3) از نظر نیازمندی‌های سخت (اتصال مستقیم ZKTeco، شیفت‌های چرخشی، مرخصی ساعتی، مأموریت ساعتی، قانون کار ۱۳۶۹، تعطیلی یک روز) **پوشش بیشتری** می‌دهد و بازنویسی/تطبیق از نظر مجوز مجاز است.
- **OnTyme** (`AshkaanGiveki/hozoor`) در انعطاف‌پذیری سیاست‌های کاری (رمضان، تغییر ساعت یک روز) و ماژول حقوق/فیش قوی است، اما **مجوز خصوصی** دارد (بازنویسی ممنوع مگر با اجازهٔ کتبی مالک) و **اتصال مستقیم به دستگاه ندارد**؛ شیفت چرخشی خودکار هم ندارد.
- تصحیح مهم: نشانی `vaseghiit/Chronicle` یک **فورک عقب‌افتاده** است، نه پروژهٔ اصلی؛ ماژول‌های پیامک و فیش حقوقی در آن وجود ندارد.
- **تصمیم پیشنهادی:** موتور اصلی حضور و غیاب = **Chronicle (upstream)**، سامانهٔ PHP موجود = **هماهنگ‌کننده (Orchestrator)**، و AD/LDAP در لایهٔ PHP باقی بماند. OnTyme فقط در صورت اجازهٔ کتبی مالک و برای تکمیل سیاست‌ها/حقوق قابل توصیه است.
- **ریسک اصلی:** هر دو پروژه **بسیار جوان، تک‌نگهدارنده و پیش‌از بلوغ** هستند (۰ ستاره/۰ فورک). تصمیم نهایی باید پس از PoC عملی گرفته شود.

---

## ۱. آنچه در «دستور بررسی» نیاز به تصحیح/تکمیل دارد

این فهرست بر اساس بازبینی کد منبع است، نه گمان.

| # | ادعای سند دستور | یافتهٔ واقعی | شاهد |
|---|---|---|---|
| ۱ | `vaseghiit/Chronicle` = «Chronicle» | این یک **فورک** از `AradFarab/Chronicle` است (`fork: true`) و **عقب‌افتاده**: ماژول‌های پیامک و فیش حقوقی (`migrations 0004/0005`، `routes/sms.py`، `routes/payslips.py`، `models/sms.py`، `models/payslips.py`، `services/sms*.py`، صفحات `Sms*.vue`، `Payslip*.vue`) فقط در upstream هستند. | GitHub API → `parent`/`source` = `AradFarab/Chronicle`؛ `diff -rq` بین دو سورس |
| ۲ | مأموریت ساعتی در Chronicle «مشخص نیست» | **پشتیبانی می‌شود:** `MissionRequest` با `unit = daily/hourly` و `from_time/to_time` و قید `(unit='hourly') = (from_time IS NOT NULL AND to_time IS NOT NULL)`. | `backend/chronicle/db/models/requests.py` |
| ۳ | شیفت در OnTyme «مشخص نیست (فقط Attendance groups)» | OnTyme **برنامهٔ کاری و شیفت دارد**: `WorkScheduleTemplate` + `ShiftTemplate` (چند شیفت، `overnight`) + `ScheduleAssignment` با `startDate/endDate`. **اما چرخهٔ چرخشی خودکار (rotating) ندارد** (جست‌وجوی `cycle`/`rotating` بی‌نتیجه). | `prisma/schema.prisma`؛ `src/app/(dashboard)/schedules/page.tsx` |
| ۴ | OnTyme ZKTeco «فقط ورود فایل» | علاوه بر ایمپورت فایل، `POST /api/v1/device-sync` با توکن `x-device-sync-token` برای دریافت رویداد از یک پل واسط وجود دارد. اتصال مستقیم پروتکل دستگاه هم وجود ندارد (SECURITY.md: «اتصال مستقیم دستگاه در این نسخه وجود ندارد»). | `src/app/api/v1/device-sync/route.ts`؛ `docs/api.md`؛ `SECURITY.md` |
| ۵ | (خاموش بماند) | **هیچ‌کدام** LDAP/AD ندارند (جست‌وجوی `ldap`/`saml`/`oauth` بی‌نتیجه). AD فقط در سامانهٔ PHP موجود است (`lib/ldap.php`، `cron/ldap_sync.php`). | جست‌وجو در هر دو سورس؛ سامانهٔ فعلی |
| ۶ | «از طریق API» برای هر دو | در واقع هر دو API را با **نشست/cookie + CSRF** محافظت می‌کنند، نه توکن سروربه‌سرور. استثنائات: OnTyme `x-device-sync-token`/`CRON_SECRET`/وب‌هوک؛ Chronicle فقط cookie نشست. | `docs/api.md`؛ `backend/chronicle/api/deps.py` |
| ۷ | (خاموش بماند) | **ریسک بلوغ:** هر دو نسخهٔ اولیه و تک‌نگهدارنده‌اند (جزئیات در بند ۴). | GitHub API + `CHANGELOG.md` |
| ۸ | «ادغام (Merge)» از طریق API | ادغام کد بین TypeScript/Python/PHP عملی نیست؛ اما **ادغام باirical GPLv3** اگر کد Chronicle را در سامانهٔ اختصاصی PHP ادغام کنید، copyleft کل را تحت GPLv3 می‌کشد. فقط اجرای **سرویس جداگانه با اتصال API** ایمن است. | `LICENSE` هر دو؛ `LICENSE` سامانهٔ موجود متخص |

---

## ۲. مشخصات تأییدشده (از کد منبع)

### OnTyme (`AshkaanGiveki/hozoor`)
| مورد | مقدار | شاهد |
|---|---|---|
| زبان/پشته | Next.js 15 · React 19 · TypeScript · Prisma · PostgreSQL | `package.json` |
| نسخه | `1.0.0`، `private: true` | `package.json` |
| مجوز | **هیچ فایل LICENSE در ریشه نیست**؛ GitHub API → `license: null`؛ README: «maintained as a **private product codebase**» | فهرست ریشه؛ README |
| نصب | Docker (app+postgres) / توسعهٔ محلی | `docker-compose.yml` |
| API | `/api/v1` با cookie نشست؛ `x-device-sync-token` برای ورود رویداد دستگاه؛ `CRON_SECRET`؛ وب‌هوک اعلان | `docs/api.md` |
| نقش‌ها | `ADMIN` · `HR_ADMIN` · `MANAGER` · `EMPLOYEE` · `AUDITOR` | `prisma/schema.prisma` |
| مرخصی | روزانه و **ساعتی** (`LeaveUnit.DAY/HOUR`، `PARTIAL_LEAVE` = «مرخصی ساعتی») | schema + `dashboard/page.tsx` |
| مأموریت | فقط `DayStatus.MISSION`؛ **نوع درخواست مأموریت وجود ندارد** | `RequestKind` = LEAVE, OFF_TIME, CORRECTION, LATE_PERMISSION, EARLY_DEPARTURE |
| سیاست کاری | `AttendancePolicy` نسخه‌دار با `effectiveFrom/effectiveTo` + `DailyWorkRule` هر روز هفته | `docs/attendance-policy.md`؛ schema |
| شیفت | `WorkScheduleTemplate`/`ShiftTemplate`/`ScheduleAssignment` (بدون چرخهٔ چرخشی) | schema |
| تعطیلی | `Holiday` (company-scoped، `isOfficial`) | schema |
| افزودنی | ماژول حقوق و دستمزد + فیش حقوقی | `docs/api.md` (پایان) |
| بلوغ | ساخته ۲۰۲۶-۰۸-۰۳ · آخرین push ۲۰۲۶-۱۰-۲۷ · ۰ ستاره/۰ فورک · ۷ فایل تست | GitHub API؛ `tests/` |

### Chronicle (`AradFarab/Chronicle`، GPLv3)
| مورد | مقدار | شاهد |
|---|---|---|
| زبان/پشته | Python (FastAPI) · PostgreSQL · PWA (Vue) | README؛ `backend/`، `frontend/` |
| نسخه | `0.3.0` (phase 1 MVP) | `CHANGELOG.md` |
| مجوز | **GPLv3** (فایل `LICENSE` موجود)؛ کد پورت‌شده از Frappe HR با attribution | `LICENSE`؛ README |
| ZKTeco | **اتصال مستقیم** TCP/UDP 4370 با `pyzk`؛ `comm_key`؛ فقط دستورهای خواندن (guard)؛ `set_time` فقط با درخواست صریح؛ لاگ دستگاه پاک نمی‌شود | `backend/chronicle/devices/zkteco.py` |
| شیفت چرخشی | `WorkPattern` با `pattern_type = weekly/rotating`، `cycle_start_date`، `WorkPatternDay.cycle_day`، `WorkPatternAssignment.cycle_offset_days` | `db/models/schedules.py` |
| تغییر یک روز | `ShiftOverride` (یک روز، یک نفر؛ `shift_id = NULL` یعنی تعطیل) | `db/models/schedules.py` |
| مرخصی | `daily_leave` و `hourly_leave` (`LeaveType.allow_hourly`) | `db/models/leave.py`، `requests.py` |
| مأموریت | `daily` و `hourly` (`MissionRequest.unit` + `from_time/to_time`) | `db/models/requests.py` |
| ساعت کاری/الگو | `Shift` (fixed/flexible، `latest_start_time`، `required_minutes`)، بازه‌های break/overtime، تخصیص با `valid_from/valid_to` | `db/models/schedules.py` |
| تعطیلی | بهروزرسانی سالانه از `time.ir` + تعطیلات قابل‌ویرایش | README |
| نقش‌ها | کارمند · مدیر (زیرمجموعهٔ سمت) · مدیر سیستم؛ ۳ فرآیند تأیید + واگذاری | README؛ `CHANGELOG.md` |
| قانون کار | `attendance-software-iran-labor-law-rules.md` + `engine/data/labor_law_1369.json` | فایل‌های پروژه |
| API | FastAPI تحت `/api`، cookie نشست + `csrf_guard` | `api/app.py`، `api/deps.py` |
| بلوغ | ساخته ۲۰۲۶-۱۰-۰۶ · آخرین push ۲۰۲۶-۱۰-۲۱ · ۰ ستاره/۰ فورک · ۳۹ فایل تست backend | GitHub API؛ `backend/tests/` |

---

## ۳. ماتریس تطابق تصحیحشده (۱۲ نیازمندی)

رمز: ✅ پوشش بومی · ⚠️ پوشش ناقص/نیازمند توسعهٔ خودمان · ❌ ندارد

| نیازمندی | OnTyme | Chronicle | یادداشت |
|---|---|---|---|
| ۱ مرخصی روزانه | ✅ | ✅ | هر دو |
| ۲ مرخصی ساعتی | ✅ | ✅ | هر دو (`LeaveUnit.HOUR` / `hourly_leave`) |
| ۳ مأموریت روزانه | ⚠️ فقط وضعیت روز، بدون درخواست/تأیید | ✅ | Chronicle کامل‌تر |
| ۴ مأموریت ساعتی | ❌ | ✅ | **Chronicle برتر** (تصحیح سند) |
| ۵ شیفت‌های چرخشی | ⚠️ شیفت ثابت/چندشیفته، بدون چرخهٔ خودکار | ✅ rotating + cycle_offset | **Chronicle برتر** |
| ۶ ساعت کاری متفاوت (رمضان) | ✅ policy نسخه‌دار با تاریخ اجرا | ✅ از طریق Shift/WorkPattern/Override | هر دو |
| ۷ تغییر ساعت یک روز خاص | ✅ نسخهٔ جدید policy در بازهٔ تاریخ | ✅ `ShiftOverride` | هر دو |
| ۸ تعطیل کردن یک روز خاص | ✅ `Holiday` | ✅ تعطیلات + `ShiftOverride` | هر دو |
| ۹ اجرا در شبکه/دامین + AD | ⚠️ شبکه/داکر بله؛ **AD نه** | ⚠️ شبکه/داکر بله؛ **AD نه** | هر دو نیازمند لایهٔ PHP (`lib/ldap.php`) |
| ۱۰ نقش‌ها و سطوح دسترسی | ✅ ۵ نقش | ✅ کارمند/مدیر/مدیر سیستم | هر دو |
| ۱۱ پشتیبانی ZKTeco | ⚠️ ایمپورت فایل + `device-sync` (پل واسط) | ✅ اتصال مستقیم TCP 4370 | **Chronicle برتر** |
| ۱۲ یکپارچگی با PHP | ⚠️ API نشست‌محور | ⚠️ API نشست‌محور | هر دو نیازمند حساب سرویس + مدیریت cookie/CSRF |
| ۱۳ بازنویسی (Rewrite) | ❌ خصوصی، ممنوع بدون اجازه | ✅ GPLv3 | **Chronicle برتر** |
| ۱۴ ادغام (Merge) | ⚠️ فقط از طریق API | ⚠️ فقط از طریق API (copyleft اگر کد ادغام شود) | معماری سرویس‌گرا |

> نکته: در سند دستور ۱۲ نیازمندی بود؛ در اینجا ۱۴ ردیف شد چون «قانون کار ایران» و «یکپارچگی PHP» جدا شمرده شدند.

---

## ۴. ریسک‌ها و خلأ‌های مشترک

1. **بلوغ پروژه‌ها (بالا).** هر دو نسخهٔ اولیه‌اند: OnTyme ۱.۰.۰ (۳ ماهه)، Chronicle ۰.۳.۰ (حدود ۳ ماهه)، هر دو تک‌نگهدارنده و بدون استفادهٔ شناخته‌شده. هیچ‌کدام «نسخهٔ پایدار تولیدی» نیستند.
2. **AD/LDAP.** هیچ‌کدام یکپارچگی دامین/AD ندارد. راه‌حل: سامانهٔ PHP موجود (که `lib/ldap.php` و `cron/ldap_sync.php` دارد) نقش منبع کاربران و احراز هویت دامین را نگه دارد و  accountهای سرویس/کاربران را برای سرویس حضور و غیاب همگام کند.
3. **احراز هویت سروربه‌سرور.** هر دو API بر پایهٔ cookie نشست + CSRF است. برای فراخوانی از PHP باید یک حساب سرویس ساخته و نشست نگه داشته شود، یا یک توکن/API-key در خود سرویس اضافه شود (توسعهٔ کوچک در هر دو ممکن است).
4. **GPLv3 و ادغام کد.** اگر هدف «ادغام کد» باشد، اثر مشتق کل سامانهٔ اختصاصی را تحت GPLv3 می‌کشد. راه‌حل ایمن: اجرای Chronicle به‌صورت **سرویس مستقل** و اتصال از طریق API.
5. **مجوز OnTyme.** بدون اجازهٔ کتبی مالک: استفادهٔ تجاری، بازنویسی، توزیع ممنوع. تا زمان اجازه، خط قرمز.
6. **نیازمندی‌های تأییدنشدهٔ عملی.** در محیط اینجا PHP/MySQL/Docker وجود ندارد؛ بنابراین **هیچ PoC اجرا نشد**. ادعاهای باقی‌مانده در بند ۶ فهرست شده‌اند.

---

## ۵. تصمیم پیشنهادی

**سناریوی پیشنهادی: Chronicle (upstream) به‌عنوان موتور حضور و غیاب + PHP به‌عنوان هماهنگ‌کننده.**

دلیل: پوشش بیشتر نیازمندی‌های سخت (ZKTeco مستقیم، شیفت چرخشی، مأموریت ساعتی، قانون کار، تعطیلی یک روز) + مجوز بازنویسی‌پذیر + معماری سرویس‌گرا.

**نقش‌ها:**
- **Chronicle** (سرویس مستقل روی سرور شرکت، شبکهٔ داخلی): دریافت تردد از ZKTeco، شیفت/الگو، درخواست‌ها و محاسبات، PWA کارکنان/مدیران.
- **سامانهٔ PHP موجود**: احراز هویت دامین/AD (`lib/ldap.php`)، همگام‌سازی کاربران، نمایش داداشبورد/گزارش‌ها، و تماس با API سرویس حضور و غیاب.
- **OnTyme**: فقط اگر اجازهٔ کتبی مالک گرفته شود؛ برای تکمیل سیاست‌های پویا و ماژول حقوق/فیش، به‌عنوان سرویس تکمیلی (نه جایگزین).

**اگر اولویت «مرخصی ساعتی + انعطاف سیاست» باشد:** OnTyme قوی‌تر است، اما فقط با رفع مجوز و ساخت پل ZKTeco.

---

## ۶. کارهای تأییدی (PoC) که باید در محیط واقعی اجرا شود

> این محیط ایجنت فاقد PHP/MySQL/Docker است؛ بنابراین هیچ‌کدام از این آزمون‌ها اینجا اجرا نشد. این فهرست، نقشهٔ راه اجرایی تیم فنی است.

1. **راه‌اندازی:**
   - OnTyme: `docker compose up -d --build` → `http://localhost:3000`.
   - Chronicle: `docker compose -f docker/compose.yml --env-file docker/.env up -d --build` → `http://localhost:8000/api`.
2. **ZKTeco:** دستگاه واقعی یا شبیه‌ساز ZK را روی TCP 4370 به Chronicle وصل کنید و `get_attendance` را تأیید کنید. برای OnTyme یک فایل خروجی ZKTeco را ایمپورت کنید و همچنین یک رویداد نمونه را با `POST /api/v1/device-sync` و توکن ارسال کنید.
3. **قابلیت‌های کلیدی:** در Chronicle یک الگوی چرخشی + `ShiftOverride` تعریف کنید؛ در OnTyme یک policy با `effectiveFrom/effectiveTo` و یک مرخصی ساعتی ثبت/تأیید کنید.
4. **یکپارچگی PHP:** یک اسکریپت PHP بنویسید که با حساب سرویس وارد شود (cookie نشست) و `GET /me` (Chronicle) یا `GET /api/v1/employees` (OnTyme) را فراخوانی کند.
5. **حقوقی:** با مالک `AshkaanGiveki/hozoor` مکاتبه شود و مجوز کتبی بگیرد. تا آن زمان از بازنویسی/استفادهٔ تجاری از OnTyme خودداری شود.

---

## ۷. جمع‌بندی

| | OnTyme | Chronicle |
|---|---|---|
| امتیاز کلی تطابق با ۱۴ نیازمندی | متوسط | **بالاتر** |
| ZKTeco مستقیم | ❌ | ✅ |
| شیفت چرخشی | ⚠️ | ✅ |
| مأموریت ساعتی | ❌ | ✅ |
| سیاست پویا (رمضان/تغییر روز) | ✅ قوی | ✅ |
| بازنویسی | ❌ خصوصی | ✅ GPLv3 |
| بلوغ/پایداری | پیش‌از بلوغ | پیش‌از بلوغ |

**توصیهٔ نهایی:** مسیر کم‌ریسک‌تر، انتخاب **Chronicle (upstream `AradFarab/Chronicle`)** به‌عنوان موتور حضور و غیاب با اجرای سرویس‌گرا و نگه‌داشتن PHP به‌عنوان هماهنگ‌کننده است؛ OnTyme را فقط پس از مجوز کتبی و برای تکمیل سیاست/حقوق در نظر بگیرید. هر دو پروژه جوان‌اند؛ پس از PoC عملی و قبل از هر تعهد بلندمدت، یک بستهٔ حمایت/نگهداری یا مسیر توسعهٔ داخلی در نظر گرفته شود.

---

### پیوست: منابع و نسخه‌های بازبینی‌شده
- `https://github.com/AshkaanGiveki/hozoor` (شاخهٔ `main`) — تاریخ بازبینی: ۲۰۲۷-۰۱-۰۱
- `https://github.com/AradFarab/Chronicle` (شاخهٔ `main`) — نسخهٔ ۰.۳.۰
- `https://github.com/vaseghiit/Chronicle` (شاخهٔ `main`) — فورک عقب‌افتاده (فقط برای مقایسه)
- سامانهٔ موجود: `VERSION = 1.63.12`، شاخهٔ `arena/b903e88f-ticket`
