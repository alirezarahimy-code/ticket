# آنچه در این مخزن ساخته شده — مرحلهٔ ۱ موتور حضور و غیاب

> تاریخ: ۲۰۲۷-۰۱-۰۱ · پایه: کپی کامل Chronicle 0.3.0 از commit `1b93b13` (GPLv3) با ذکر منبع در
> [`../SOURCE.md`](../SOURCE.md) · تغییرات محلی فقط برای نیازهای سازمان است. هیچ کد OnTyme کپی نشده است.

## ۱. دستگاه‌ها: اولویت قطعی با ZKTeco

- **ZKTeco منبع اصلی تردد است.** در `backend/chronicle/devices/base.py` برای هر adapter یک `priority`
  تعریف شده و `zkteco` برابر **0** است؛ `due_devices` در `services/devices.py` دستگاه‌ها را بر اساس
  همین اولویت مرتب می‌کند، بنابراین دستگاه‌های ZKTeco پیش از هر منبع دیگر خوانده می‌شوند.
- ادapters فقط **خواندنی**‌اند: لاگ دستگاه هرگز پاک یا تغییر داده نمی‌شود (تنها `set_time` با درخواست
  صریح مدیر مجاز است).
- **Virdi** از راه فایل CSV وارد می‌شود: قالب تازهٔ `virdi_csv` در `devices/file_import.py`
  - جداکننده را از روی فایل تشخیص می‌دهد (`,` `;` `|` `tab`)؛
  - عنوان‌های فارسی و انگلیسی رایج Virdi را خودش می‌شناسد (کد پرسنلی، تاریخ، ساعت، وضعیت…) و اگر
    ستونی در قالب خالی باشد همان را انتخاب می‌کند؛
  - تقویم را از روی سال تاریخ تشخیص می‌دهد (۱۳xx/۱۴xx = جلالی، وگرنه میلادی) و ارقام فارسی را
    به انگلیسی تبدیل می‌کند؛
  - ردیف‌های خراب را در `errors` گزارش می‌کند، نه اینکه کل واردات را متوقف کند.
- برای فعال‌کردن Virdi: در PWA → دستگاه‌ها → قالب واردات تازه با `file_format = virdi_csv` بسازید،
  فایل خروجی Virdi را پیش‌نمایش کنید، سپس واردات را اجرا کنید. مایگریشن **0007** شرط `file_format`
  را به‌روز می‌کند.

## ۲. سیاست کاری نسخه‌دار (رمضان و تغییر ساعت)

### مسئله
ویرایش یک شیفت، معنای روزهای گذشته را هم عوض می‌کند. راه‌حل: **نسخه** با بازهٔ اجرا.

### مدل داده (مایگریشن 0006، افزایشی)
| جدول | نقش |
| --- | --- |
| `work_policy` | خانوادهٔ برنامهٔ کاری با نام (مثلاً «کارکرد ۱۴۰۵») |
| `work_policy_version` | قواعد هفتگی + `effective_from`/`effective_to` جلالی + `weekly_rest_day` + وضعیت `draft`/`active`/`archived` + `version_no` |
| `work_policy_day` | شیفت هر روز هفته (بدون ردیف = آن روز شیفت ندارد) |
| `work_policy_assignment` | دادن نسخه به کارمند/سمت/دپارتمان/شرکت با بازهٔ `valid_from`/`valid_to` |
| `daily_attendance.policy_version_id` | ثبت نسخه‌ای که روز محاسبه را ساخته (قابل‌ردیابی تاریخچه) |

### اولویت حل برنامه برای هر (کارمند، روز)
1. `shift_override` (تغییر شیفت یک‌روزه) — بالاترین اولویت، بدون تغییر؛
2. بهترین `work_policy_assignment` که نسخه‌اش `active` و در بازهٔ اجرا باشد:
   کارمند ← سمت ← دپارتمان ← شرکت؛ درون هر سطح جدیدترین `valid_from` (و سپس id) برنده است؛
3. `work_pattern` / `work_pattern_assignment` قدیمی؛
4. بدون برنامه.

### کد
- `backend/chronicle/services/policy.py` — **خالص‌پایتون**، بدون دیتابیس و وب؛ قابل‌تست کامل.
- `backend/chronicle/services/policy_store.py` — adapter دیتابیسی + انتشار/بایگانی با حسابرسی.
- `backend/chronicle/services/schedules.py` — `ScheduleResolver` یک `PolicyStore` مشترک می‌پذیرد یا
  برای callerهای موجود یکی می‌سازد؛ نسخه را پس از override و پیش از الگوی قدیمی حل می‌کند و
  `policy_version_id` را برمی‌گرداند.
- `backend/chronicle/services/attendance.py` — `Calculator` همان `PolicyStore` را به resolver می‌دهد
  و `policy_version_id` را در ردیف `daily_attendance` می‌نویسد.
- `backend/chronicle/services/policy_store.py` — فقط نسخه‌های `active` متعلق به سیاست‌های والد
  `active` بارگذاری می‌شوند؛ انتشار نسخه نیز اعتبار بازه و روزهای هفته را بررسی می‌کند.

### API
- جدول‌های عمومی: `/api/admin/work-policies`، `/api/admin/work-policy-versions`،
  `/api/admin/work-policy-assignments` (ساخت/خواندن/ویرایش/حذف؛ `status` و `version_no` از فرم قابل
  ویرایش نیستند و `version_no` خودکار شماره می‌خورد).
- `POST /api/admin/work-policy-versions/{id}/publish` — فعال‌کردن پیش‌نویس + حسابرسی + صف بازمحاسبه.
- `POST /api/admin/work-policy-versions/{id}/archive` — بیرون‌کشیدن نسخه؛ روزها به الگوی قدیمی برمی‌گردند.
- `GET /api/admin/work-policy-preview?employee_id=…&jdate=…` — فقط برای مدیر سیستم؛ توضیح اینکه
  کدام شیفت و از کجا برای آن روز به کار می‌آید (برای بررسی رمضان قبل از انتشار).

### PWA
- «مدیریت ← برنامهٔ کاری»: سیاست‌ها، نسخه‌ها (با ردیف روزهای هفته) و تخصیص‌ها.
- در فرم نسخه، دکمه‌های **«انتشار»** (برای پیش‌نویس) و **«بایگانی»** (برای فعال).
- همهٔ رشته‌های تازه به فارسی ترجمه شده‌اند (`tools/i18n.py`؛ اکنون ۱۱۴۵/۱۱۴۵ رشته ترجمه شده‌اند).

## ۳. چگونه آزمایش کنیم

```bash
cd backend
python3 -m venv .venv && .venv/bin/pip install -e '.[dev]'
.venv/bin/chronicle db install          # schema + داده‌های مرجع (نیازمند PostgreSQL)
.venv/bin/pytest tests/policy tests/devices/test_virdi_csv.py tests/db/test_work_policy_models.py
```

در محیطی که PostgreSQL نیست، تست‌های خالص‌پایتون (حل‌کننده، محاسبهٔ روز، واردات فایل، مدل‌ها و
پurity) اجرا می‌شوند و تست‌های دیتابیسی به‌صورت skip گزارش می‌شوند. تست‌های رگرسیون
`test_policy_integration.py` همچنین اتصال مشترک `Calculator`/`ScheduleResolver`، اولویت override و
مسیر `work-policy-preview` را بدون دیتابیس بررسی می‌کنند؛ تست PostgreSQL همان مسیر نیز در محیط واقعی
اجرا می‌شود. مایگریشن‌های 0006 و 0007 با `alembic upgrade 0005:0007 --sql` (offline) رندر شده‌اند؛
زنجیرهٔ revisionها 0001→0007 بررسی شده است.
تست‌های کامل دیتابیسی (`tests/db`, `tests/api`, `tests/services`) در محیط واقعی با PostgreSQL اجرا
می‌شوند — **هنوز روی دیتابیس واقعی اجرا نشده‌اند.**

فرانت‌اند:

```bash
cd frontend
npm install
npm run typecheck     # vue-tsc
npm test              # vitest
npm run build         # vite build
```

## ۴. نمونهٔ رمضان (چگونگی استفاده)

1. دو شیفت بسازید: «عادی ۰۸:۰۰–۱۶:۳۰» و «رمضان ۰۸:۰۰–۱۴:۰۰».
2. «سیاست کاری» با نام «کارکرد رمضان» بسازید؛ نسخهٔ اول را با `effective_from` = اول ماه رمضان و
   `effective_to` = آخر همان ماه بسازید و برای روزهای هفته شیفت «رمضان» را بگذارید.
3. نسخه را به دپارتمان یا شرکت تخصیص دهید (`valid_from` = اول رمضان).
4. با `work-policy-preview` یک روز داخل رمضان و یک روز بیرون آن را مقایسه کنید؛ سپس «انتشار».
5. محاسبهٔ روزهای داخل رمضان با ۳۶۰ دقیقه کارکرد انجام می‌شود و روزهای بیرون بازه، همان شیفت عادی
   (۴۷۰ دقیقه) را نگه می‌دارند — این رفتار در `tests/policy/test_policy_calculation.py` تست شده است.

## ۵. باقی‌مانده (مرحلهٔ ۲ و بعد)

- اجرای تست‌های دیتابیسی/API روی PostgreSQL واقعی و PoC با دستگاه‌های ZKTeco و Virdi واقعی.
- پیش‌نمایش گرافیکی «کدام شیفت برای چه روزی» در PWA (فعلاً از طریق API).
- موتور حقوق/فیش (محاسبهٔ خالص، دوره‌ها، پرداخت و معکوس‌سازی، خروجی XLSX) — مرحلهٔ ۲ طرح.
- لایهٔ PHP: همگام‌سازی کاربران از AD/LDAP و تماس امن با API موتور (سرویس مستقل؛ ادغام کد با PHP
  به‌دلیل GPLv3 انجام نمی‌شود).
