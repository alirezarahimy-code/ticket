# مشخصات دقیق DDL ماژول مدیریت ناوگان

وضعیت: مشخصات DDL پیاده‌سازی‌شده در Migration 043؛ پذیرش موتور واقعی باز است  
شاخه: `arena/fleet-management`  
پایه: سامانه 1.63.12  
Migration آزمایشی: `migrations/043-fleet-core.sql` (ساخته شده؛ هنوز روی موتور واقعی اجرا/پذیرفته نشده)

> این سند قرارداد طراحی ستون‌ها و روابط است؛ SQL اجرایی نیست و هیچ دیتابیسی را تغییر نمی‌دهد. نوع‌ها با MySQL 5.7 و MariaDB 10.4+ سازگار انتخاب شده‌اند. همه زمان‌ها `DATETIME` و بر مبنای timezone عملیاتی `Asia/Tehran` هستند.

## 1. قراردادهای مشترک

- Engine: InnoDB؛ charset/collation: utf8mb4 / utf8mb4_unicode_ci.
- کف سازگاری DDL: MySQL 5.7 و MariaDB 10.4 مطابق مستندات سامانه؛ از قابلیت‌های جدیدتر وابسته به نسخه استفاده نمی‌شود. صحت CHECK هرگز به DB واگذار نمی‌شود و تمام قیود منطقی در PHP enforce می‌شوند. JSON فقط در ستون‌های metadata/snapshot و پس از آزمون موتور مقصد استفاده می‌شود.
- PK جداول عملیاتی: `BIGINT UNSIGNED AUTO_INCREMENT`؛ جدول‌های تعریفی کوچک نیز همین نوع را می‌گیرند تا FK داخلی هم‌نوع بماند.
- FK به `users.id` و `org_units.id`: دقیقاً `INT UNSIGNED`.
- تمام FKهای داخلی ناوگان: `BIGINT UNSIGNED`.
- جدول‌های رخداد و تاریخچه append-only هستند؛ ویرایش/حذف فیزیکی سوابق ممنوع.
- حذف کاربر/واحد از هسته نباید تاریخچه ناوگان را حذف کند؛ FKهای actor و user با `ON DELETE SET NULL`، و هویت‌های ضروری با soft-disable مدیریت می‌شوند.
- برای موجودیت‌های مرجع (راننده، خودرو، مقصد، سرویس) حذف فیزیکی پس از استفاده ممنوع؛ فقط `is_active=0`.
- هیچ FK بین MariaDB و PostGIS وجود ندارد. `geo_ref CHAR(36)` شناسه opaque تولیدشده توسط سرویس مکانی است؛ مختصات در MariaDB ذخیره نمی‌شود.
- وضعیت‌ها VARCHAR هستند و در PHP با allowlist اعتبارسنجی می‌شوند؛ مقدار ناشناخته باید fail-closed شود.
- زمان‌بازه‌ها نیمه‌باز `[starts_at, ends_at)` هستند؛ شرط overlap: `existing.starts_at < new.ends_at AND existing.ends_at > new.starts_at`.
- MySQL/MariaDB تضمین عدم overlap ندارد؛ رزرو/تخصیص باید در transaction، ابتدا ردیف راننده/خودرو را `SELECT ... FOR UPDATE` کند و سپس تعارض را بررسی کند.
- برای جلوگیری از دور زدن قفل، هر راننده و خودرو باید ردیف مرجع پایدار داشته باشد؛ قفل روی همان ردیف مرجع انجام شود.
- Snapshot اولویت و نام/واحد/عنوان لازم برای گزارش تاریخی در زمان ثبت نگهداری می‌شود؛ گزارش تاریخی نباید به نام جاری کاربر وابسته باشد.

## 2. جداول و ستون‌ها

### 2.1 راننده، خودرو و ظرفیت

**fleet_drivers**
- `id BIGINT UNSIGNED PK`
- `user_id INT UNSIGNED NOT NULL UNIQUE FK users(id) ON DELETE RESTRICT`
- `default_vehicle_id BIGINT UNSIGNED NULL FK fleet_vehicles(id) ON DELETE RESTRICT` (پس از ایجاد هر دو جدول افزوده شود؛ UNIQUE تا هر خودرو فقط خودروی ثابت یک راننده باشد)
- `is_active TINYINT(1) NOT NULL DEFAULT 1`
- `operational_note VARCHAR(1000) NULL`
- `created_by INT UNSIGNED NULL FK users(id) ON DELETE SET NULL`
- `created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`
- `updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP`
- Index: `(is_active,user_id)`, `(default_vehicle_id)`.

**fleet_vehicles**
- `id BIGINT UNSIGNED PK`
- `vehicle_code VARCHAR(40) NOT NULL UNIQUE`
- `plate_number VARCHAR(40) NOT NULL`; unique index روی مقدار نرمال‌شده پلاک در PHP و ستون `plate_number_key VARCHAR(40) NOT NULL UNIQUE`
- `vehicle_type VARCHAR(40) NOT NULL`, `make VARCHAR(100) NULL`, `model VARCHAR(100) NULL`, `model_year SMALLINT UNSIGNED NULL`
- `seat_capacity SMALLINT UNSIGNED NOT NULL`, `operational_capacity SMALLINT UNSIGNED NOT NULL` (باید 1..seat_capacity باشد)
- `status VARCHAR(24) NOT NULL DEFAULT 'active'`؛ مقادیر: active, maintenance, inactive, retired.
- `notes VARCHAR(1000) NULL`, `is_active TINYINT(1) NOT NULL DEFAULT 1`
- `created_by INT UNSIGNED NULL FK users SET NULL`, timestamps.
- Index: `(status,is_active)`, `(vehicle_type,is_active)`.
- نرمال‌سازی `plate_number_key` در PHP: تبدیل ارقام فارسی/عربی به لاتین، تبدیل ي/ك عربی به ی/ک فارسی، حذف فاصله و جداکننده‌های ظاهری، uppercase حروف لاتین؛ مقدار نرمال‌شده unique است و مقدار نمایشی `plate_number` دست‌نخورده حفظ می‌شود.

**fleet_driver_vehicle_history**
- `id BIGINT UNSIGNED PK`, `driver_id BIGINT UNSIGNED NOT NULL FK fleet_drivers RESTRICT`, `vehicle_id BIGINT UNSIGNED NOT NULL FK fleet_vehicles RESTRICT`
- `starts_at DATETIME NOT NULL`, `ends_at DATETIME NULL`, `change_reason VARCHAR(500) NULL`
- `approved_by INT UNSIGNED NULL FK users SET NULL`, `created_by INT UNSIGNED NULL FK users SET NULL`, `created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`
- Index: `(driver_id,starts_at,ends_at)`, `(vehicle_id,starts_at,ends_at)`.
- قاعده: برای هر راننده و هر خودرو فقط یک رابطه جاری (ends_at IS NULL)؛ به دلیل محدودیت partial unique index در MySQL، با transaction و قفل هم‌زمان ردیف راننده و خودرو کنترل شود.

**fleet_vehicle_status_history**
- `id BIGINT UNSIGNED PK`, `vehicle_id BIGINT UNSIGNED NOT NULL FK fleet_vehicles RESTRICT`
- `status VARCHAR(24) NOT NULL`, `started_at DATETIME NOT NULL`, `ended_at DATETIME NULL`
- `note VARCHAR(500) NULL`, `changed_by INT UNSIGNED NULL FK users SET NULL`, `created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`
- Index: `(vehicle_id,started_at,ended_at)`.

**fleet_driver_presence**
- `id BIGINT UNSIGNED PK`, `driver_id BIGINT UNSIGNED NOT NULL FK fleet_drivers RESTRICT`
- `work_date DATE NOT NULL`, `status VARCHAR(16) NOT NULL` (present, absent)
- `reported_at DATETIME NOT NULL`, `reported_by INT UNSIGNED NULL FK users SET NULL`, `note VARCHAR(500) NULL`
- `created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`, `updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP`
- Unique: `(driver_id,work_date)`; Index: `(work_date,status)`.

**fleet_driver_status_events**
- `id BIGINT UNSIGNED PK`, `driver_id BIGINT UNSIGNED NOT NULL FK fleet_drivers RESTRICT`
- `status VARCHAR(32) NOT NULL` (morning_service, available, assigned, on_mission, waiting_return, evening_service, unavailable, off_duty)
- `started_at DATETIME NOT NULL`, `ended_at DATETIME NULL`, `source_type VARCHAR(32) NOT NULL`, `source_id BIGINT UNSIGNED NULL`
- `reason VARCHAR(500) NULL`, `actor_user_id INT UNSIGNED NULL FK users SET NULL`, `created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`
- Index: `(driver_id,started_at,ended_at)`, `(status,started_at)`, `(source_type,source_id)`.

### 2.2 رزرو منابع

**fleet_driver_reservations**
- `id BIGINT UNSIGNED PK`, `driver_id BIGINT UNSIGNED NOT NULL FK fleet_drivers RESTRICT`
- `starts_at DATETIME NOT NULL`, `ends_at DATETIME NOT NULL`
- `reservation_type VARCHAR(24) NOT NULL` (mission, executive_service, unavailable, manual)
- `status VARCHAR(20) NOT NULL DEFAULT 'active'` (active, released, completed, cancelled)
- `source_type VARCHAR(32) NULL`, `source_id BIGINT UNSIGNED NULL`
- `note VARCHAR(500) NULL`, `created_by INT UNSIGNED NULL FK users SET NULL`, `created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`, `updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP`
- Check در PHP: ends_at > starts_at؛ Unique: `(id,driver_id,starts_at,ends_at)` برای FK مرکب assignment/run؛ Index: `(driver_id,status,starts_at,ends_at)`, `(source_type,source_id)`.

**fleet_vehicle_reservations**
- همان قرارداد بازه‌ای راننده با `vehicle_id BIGINT UNSIGNED NOT NULL FK fleet_vehicles RESTRICT` به‌جای driver_id؛ Unique: `(id,vehicle_id,starts_at,ends_at)` برای FK مرکب assignment/run؛ Index: `(vehicle_id,status,starts_at,ends_at)`.
- رزرو راننده و خودرو باید در یک transaction ایجاد/لغو شوند؛ اگر یکی شکست خورد، هیچ‌کدام commit نشوند.

### 2.3 درخواست، مسافر و توقف

**fleet_requests**
- `id BIGINT UNSIGNED PK`, `request_no VARCHAR(32) NOT NULL UNIQUE`
- `requester_user_id INT UNSIGNED NULL FK users SET NULL`, `requester_name_snapshot VARCHAR(190) NOT NULL`
- `org_unit_id INT UNSIGNED NULL FK org_units SET NULL`, `org_unit_name_snapshot VARCHAR(190) NULL`
- `priority_snapshot INT NOT NULL`, `priority_rule_version INT UNSIGNED NOT NULL DEFAULT 1`
- `urgency VARCHAR(16) NOT NULL DEFAULT 'normal'` (low, normal, high, critical)
- `required_at DATETIME NOT NULL`, `return_required TINYINT(1) NOT NULL DEFAULT 0`, `return_at DATETIME NULL`
- `purpose VARCHAR(500) NOT NULL`, `passenger_count SMALLINT UNSIGNED NOT NULL`
- `status VARCHAR(24) NOT NULL DEFAULT 'submitted'` (draft, submitted, under_review, approved, scheduled, in_progress, completed, rejected, cancelled)
- `cancel_reason VARCHAR(500) NULL`, `created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`, `updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP`
- Index: `(status,required_at)`, `(priority_snapshot,urgency,created_at)`, `(requester_user_id,created_at)`, `(org_unit_id,required_at)`.
- `request_no` با ULID تصادفی رمزنگارانه در PHP تولید می‌شود و با پیشوند `FR-` ذخیره می‌شود؛ unique index مرجع نهایی یکتایی است و شمارنده مشترک/قفل‌شونده لازم نیست.

**fleet_request_passengers**
- `id BIGINT UNSIGNED PK`, `request_id BIGINT UNSIGNED NOT NULL FK fleet_requests RESTRICT`
- `user_id INT UNSIGNED NULL FK users SET NULL`, `full_name_snapshot VARCHAR(190) NOT NULL`
- `passenger_kind VARCHAR(16) NOT NULL DEFAULT 'employee'` (employee, guest)
- `pickup_stop_id BIGINT UNSIGNED NULL`, `dropoff_stop_id BIGINT UNSIGNED NULL`؛ FKهای مرکب `(pickup_stop_id,request_id)` و `(dropoff_stop_id,request_id)` به `fleet_request_stops(id,request_id)` پس از ایجاد هر دو جدول افزوده شوند.
- `status VARCHAR(20) NOT NULL DEFAULT 'planned'` (planned, onboard, dropped, transferred, cancelled)
- `special_note VARCHAR(500) NULL`, `created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`
- Unique: `(id,request_id)` برای FKهای مرکب pickup/dropoff و itinerary؛ Index: `(request_id,status)`, `(user_id)`, `(pickup_stop_id,request_id)`, `(dropoff_stop_id,request_id)`.

**fleet_request_stops**
- `id BIGINT UNSIGNED PK`, `request_id BIGINT UNSIGNED NOT NULL FK fleet_requests RESTRICT`
- `sequence_no SMALLINT UNSIGNED NOT NULL`, `stop_type VARCHAR(16) NOT NULL` (pickup, dropoff, waypoint)
- `geo_ref CHAR(36) NULL`
- `target_at DATETIME NULL`, `dwell_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 0`, `notes VARCHAR(500) NULL`
- `created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`
- Unique: `(request_id,sequence_no)`, `(id,request_id)` برای FK مرکب passenger؛ Index: `(geo_ref)`.
- FKهای مرکب pickup/dropoff در passenger به `(fleet_request_stops.id,request_id)` تضمین می‌کنند هر دو توقف متعلق به همان درخواست باشند؛ ترتیب pickup پیش از dropoff و وجود هر دو در زمان submit با service validator کنترل می‌شود.

**fleet_request_events**
- `id BIGINT UNSIGNED PK`, `request_id BIGINT UNSIGNED NOT NULL FK fleet_requests RESTRICT`
- `event_code VARCHAR(48) NOT NULL`, `from_status VARCHAR(24) NULL`, `to_status VARCHAR(24) NULL`
- `actor_user_id INT UNSIGNED NULL FK users SET NULL`, `reason VARCHAR(1000) NULL`, `metadata_json JSON NULL`
- `created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`
- Index: `(request_id,created_at)`, `(event_code,created_at)`, `(actor_user_id,created_at)`.

### 2.4 مأموریت، مراحل، تخصیص و مسیر مسافر

**fleet_missions**
- `id BIGINT UNSIGNED PK`, `mission_no VARCHAR(32) NOT NULL UNIQUE`
- `status VARCHAR(24) NOT NULL DEFAULT 'planning'` (planning, approved, assigned, in_progress, partially_completed, completed, cancelled)
- `planned_start DATETIME NOT NULL`, `planned_end DATETIME NULL`, `actual_start DATETIME NULL`, `actual_end DATETIME NULL`
- `created_by INT UNSIGNED NULL FK users SET NULL`, `dispatcher_note VARCHAR(1000) NULL`, timestamps.
- Index: `(status,planned_start)`, `(planned_end)`.
- `mission_no` با ULID تصادفی رمزنگارانه در PHP و پیشوند `MS-` تولید می‌شود؛ unique index مرجع نهایی یکتایی است.

**fleet_mission_requests**
- `id BIGINT UNSIGNED PK`, `mission_id BIGINT UNSIGNED NOT NULL FK fleet_missions RESTRICT`, `request_id BIGINT UNSIGNED NOT NULL FK fleet_requests RESTRICT`
- `status VARCHAR(20) NOT NULL DEFAULT 'active'`, `attached_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`, `detached_at DATETIME NULL`, `decision_reason VARCHAR(500) NULL`
- Unique: `(mission_id,request_id)` و unique generated `active_request_id`؛ Index: `(request_id,status)`. ستون `active_request_id` فقط وقتی `status='active'` است مقدار `request_id` می‌گیرد و در سایر وضعیت‌ها NULL است؛ بنابراین unique index فقط یک اتصال active برای هر request را در سطح DB مجاز می‌کند. قفل ردیف request و بررسی مجدد در transaction نیز اجباری است.
- درخواست در یک زمان فقط به یک مأموریت فعال متصل می‌شود؛ در transaction و قفل درخواست کنترل شود. `UNIQUE(mission_id,request_id)` مانع اتصال تکراری همان درخواست به همان مأموریت است.

**fleet_mission_legs**
- `id BIGINT UNSIGNED PK`, `mission_id BIGINT UNSIGNED NOT NULL FK fleet_missions RESTRICT`
- `sequence_no SMALLINT UNSIGNED NOT NULL`, `status VARCHAR(20) NOT NULL DEFAULT 'planned'`
- `planned_start DATETIME NOT NULL`, `planned_end DATETIME NULL`, `actual_start DATETIME NULL`, `actual_end DATETIME NULL`
- `start_geo_ref CHAR(36) NULL`, `end_geo_ref CHAR(36) NULL`, `created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`
- Unique: `(mission_id,sequence_no)`, و نیز `UNIQUE(id,mission_id)` برای FK مرکب itinerary؛ Index: `(status,planned_start)`.

**fleet_assignments**
- `id BIGINT UNSIGNED PK`, `mission_leg_id BIGINT UNSIGNED NOT NULL FK fleet_mission_legs RESTRICT`
- `driver_id BIGINT UNSIGNED NOT NULL FK fleet_drivers RESTRICT`, `vehicle_id BIGINT UNSIGNED NOT NULL FK fleet_vehicles RESTRICT`
- `driver_reservation_id BIGINT UNSIGNED NULL`, `vehicle_reservation_id BIGINT UNSIGNED NULL`؛ FKهای مرکب `(driver_reservation_id,driver_id,starts_at,ends_at)` و `(vehicle_reservation_id,vehicle_id,starts_at,ends_at)` به reservationهای متناظر، تطبیق دقیق منبع و بازه را در DB enforce می‌کنند.
- `status VARCHAR(20) NOT NULL DEFAULT 'proposed'` (proposed, approved, active, completed, cancelled, replaced)
- `starts_at DATETIME NOT NULL`, `ends_at DATETIME NOT NULL`
- `approved_by INT UNSIGNED NULL FK users SET NULL`, `approved_at DATETIME NULL`, `started_at DATETIME NULL`, `completed_at DATETIME NULL`
- `created_by INT UNSIGNED NULL FK users SET NULL`, `created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`
- Unique: `(id,mission_leg_id)` برای FKهای مرکب انتقال مسافر. Index: `(driver_id,status,starts_at,ends_at)`, `(vehicle_id,status,starts_at,ends_at)`, `(mission_leg_id,status)`, `(driver_reservation_id,driver_id,starts_at,ends_at)`, `(vehicle_reservation_id,vehicle_id,starts_at,ends_at)`, `UNIQUE(driver_reservation_id)`, `UNIQUE(vehicle_reservation_id)`؛ هر reservation فقط به یک assignment متصل می‌شود.
- برای assignment تأییدشده/فعال، هر دو شناسه رزرو باید غیر NULL باشند؛ FKهای مرکب تطبیق دقیق driver_id/vehicle_id و بازه را در DB enforce می‌کنند. ساخت رزرو و assignment همچنان باید در یک transaction با قفل ردیف منبع انجام شود.
- تغییر راننده/خودرو با UPDATE روی assignment قبلی ممنوع؛ assignment قبلی replaced و رکورد جدید درج می‌شود. رزروهای assignment قبلی نیز released می‌شوند.

**fleet_mission_stops**
- `id BIGINT UNSIGNED PK`, `mission_leg_id BIGINT UNSIGNED NOT NULL FK fleet_mission_legs RESTRICT`
- `sequence_no SMALLINT UNSIGNED NOT NULL`, `stop_type VARCHAR(16) NOT NULL`
- `geo_ref CHAR(36) NULL`
- `planned_arrival DATETIME NULL`, `actual_arrival DATETIME NULL`, `actual_departure DATETIME NULL`
- `status VARCHAR(20) NOT NULL DEFAULT 'planned'`, `note VARCHAR(500) NULL`
- Unique: `(mission_leg_id,sequence_no)`, و نیز `UNIQUE(id,mission_leg_id)` برای اثبات تعلق توقف به همان leg؛ Index: `(geo_ref)`.

**fleet_passenger_itinerary**
- `id BIGINT UNSIGNED PK`, `passenger_id BIGINT UNSIGNED NOT NULL`, `request_id BIGINT UNSIGNED NOT NULL`, `mission_id BIGINT UNSIGNED NOT NULL`, `mission_leg_id BIGINT UNSIGNED NOT NULL`.
- `pickup_mission_stop_id BIGINT UNSIGNED NOT NULL`, `dropoff_mission_stop_id BIGINT UNSIGNED NOT NULL`; FKهای مرکب تضمین می‌کنند passenger و request به هم، request به mission فعال، leg به همان mission و هر دو stop به همان leg تعلق دارند.
- `sequence_no SMALLINT UNSIGNED NOT NULL`, `status VARCHAR(20) NOT NULL DEFAULT 'planned'` (planned, onboard, completed, cancelled).
- `boarded_at DATETIME NULL`, `alighted_at DATETIME NULL`, `created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`.
- Unique: `(passenger_id,sequence_no)`, `(id,passenger_id)`, `(id,mission_leg_id)`؛ Index: `(passenger_id,request_id)`, `(mission_id,request_id)`, `(mission_leg_id,mission_id)`, `(pickup_mission_stop_id,mission_leg_id)`, `(dropoff_mission_stop_id,mission_leg_id)`.
- FKهای مرکب لازم: `(passenger_id,request_id)` به passenger `(id,request_id)`؛ `(mission_id,request_id)` به mission_request `(mission_id,request_id)`؛ `(mission_leg_id,mission_id)` به leg `(id,mission_id)`؛ pickup و dropoff هر دو به stop `(id,mission_leg_id)`. active بودن mission_request با قفل request و service validator در همان transaction کنترل می‌شود.

**fleet_passenger_transfers**
- `id BIGINT UNSIGNED PK`, `passenger_id BIGINT UNSIGNED NOT NULL FK fleet_request_passengers RESTRICT`
- `from_itinerary_id BIGINT UNSIGNED NOT NULL`, `to_itinerary_id BIGINT UNSIGNED NOT NULL`؛ FKهای مرکب `(from_itinerary_id,passenger_id)` و `(to_itinerary_id,passenger_id)` به itinerary `(id,passenger_id)` هر دو segment را به همان passenger متصل می‌کنند.
- `from_mission_leg_id BIGINT UNSIGNED NOT NULL`, `to_mission_leg_id BIGINT UNSIGNED NOT NULL`, `from_assignment_id BIGINT UNSIGNED NOT NULL`, `to_assignment_id BIGINT UNSIGNED NOT NULL`؛ FKهای مرکب itinerary `(itinerary_id,mission_leg_id)` و assignment `(assignment_id,mission_leg_id)` برای هر دو سمت، تضمین می‌کنند assignment همان leg مربوط به segment را اجرا می‌کند.
- `geo_ref CHAR(36) NULL`, `transferred_at DATETIME NOT NULL`
- `reason VARCHAR(500) NOT NULL`, `passenger_condition VARCHAR(500) NULL`
- `from_driver_confirmed_at DATETIME NULL`, `to_driver_confirmed_at DATETIME NULL`, `approved_by INT UNSIGNED NULL FK users SET NULL`, `approved_at DATETIME NULL`
- `status VARCHAR(20) NOT NULL DEFAULT 'pending'`, `created_by INT UNSIGNED NULL FK users SET NULL`, `created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`
- Index: `(passenger_id,transferred_at)`, `(from_assignment_id,from_mission_leg_id)`, `(to_assignment_id,to_mission_leg_id)`, `(from_itinerary_id,passenger_id)`, `(to_itinerary_id,passenger_id)`. validator باید متفاوت بودن legهای مبدا/مقصد، ترتیب زمانی، دو تأیید راننده و approval مسئول را پیش از status=completed enforce کند.

### 2.5 سرویس ثابت مدیران

**fleet_executive_services**
- `id BIGINT UNSIGNED PK`, `service_code VARCHAR(32) NOT NULL UNIQUE`, `title VARCHAR(190) NOT NULL`
- `service_period VARCHAR(12) NOT NULL` (morning, evening), `target_time TIME NOT NULL`
- `window_before_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 30`, `window_after_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 60`
- `is_active TINYINT(1) NOT NULL DEFAULT 1`, `created_by INT UNSIGNED NULL FK users SET NULL`, timestamps.
- Index: `(service_period,is_active)`.

**fleet_executive_service_members**
- `id BIGINT UNSIGNED PK`, `service_id BIGINT UNSIGNED NOT NULL FK fleet_executive_services RESTRICT`
- `user_id INT UNSIGNED NULL FK users SET NULL`, `member_name_snapshot VARCHAR(190) NOT NULL`
- `home_geo_ref CHAR(36) NOT NULL`
- `valid_from DATE NOT NULL`, `valid_until DATE NULL`, `pickup_sequence SMALLINT UNSIGNED NOT NULL DEFAULT 0`
- `is_active TINYINT(1) NOT NULL DEFAULT 1`, `created_by INT UNSIGNED NULL FK users SET NULL`, `created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`
- Index: `(service_id,is_active,pickup_sequence)`, `(user_id,valid_from,valid_until)`. پس از استفاده در run، تغییر آدرس مکانی با UPDATE ممنوع است؛ عضو قبلی با valid_until بسته و نسخه جدید درج می‌شود.

**fleet_executive_service_stops**
- `id BIGINT UNSIGNED PK`, `service_id BIGINT UNSIGNED NOT NULL FK fleet_executive_services RESTRICT`
- `sequence_no SMALLINT UNSIGNED NOT NULL`, `member_id BIGINT UNSIGNED NULL FK fleet_executive_service_members SET NULL`
- `stop_type VARCHAR(16) NOT NULL`, `geo_ref CHAR(36) NOT NULL`
- `is_active TINYINT(1) NOT NULL DEFAULT 1`, Unique: `(service_id,sequence_no)`. پس از ارجاع در run/event، geo_ref و ترتیب این ردیف immutable است؛ تغییر مسیر با غیرفعال‌سازی ردیف قبلی و درج ردیف جدید انجام می‌شود.

**fleet_executive_service_runs**
- `id BIGINT UNSIGNED PK`, `service_id BIGINT UNSIGNED NOT NULL FK fleet_executive_services RESTRICT`
- `service_date DATE NOT NULL`, `run_no SMALLINT UNSIGNED NOT NULL DEFAULT 1`, `driver_id BIGINT UNSIGNED NOT NULL FK fleet_drivers RESTRICT`, `vehicle_id BIGINT UNSIGNED NOT NULL FK fleet_vehicles RESTRICT`
- `driver_reservation_id BIGINT UNSIGNED NOT NULL`, `vehicle_reservation_id BIGINT UNSIGNED NOT NULL`؛ FKهای مرکب `(driver_reservation_id,driver_id,planned_start,planned_end)` و `(vehicle_reservation_id,vehicle_id,planned_start,planned_end)` به رزروهای متناظر، تطبیق دقیق منبع و بازه را enforce می‌کنند.
- `status VARCHAR(20) NOT NULL DEFAULT 'planned'`, `planned_start DATETIME NOT NULL`, `planned_end DATETIME NOT NULL`, `actual_start DATETIME NULL`, `actual_end DATETIME NULL`
- `created_by INT UNSIGNED NULL FK users SET NULL`, `created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`, `updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP`
- Unique: `(service_id,service_date,run_no)`؛ چند اجرای مستقل در روز پشتیبانی می‌شود و run_no برای هر سرویس/روز از 1 افزایشی است. Index: `(driver_id,service_date,status)`, `(vehicle_id,service_date,status)`, `(driver_reservation_id,driver_id,planned_start,planned_end)`, `(vehicle_reservation_id,vehicle_id,planned_start,planned_end)`, `UNIQUE(driver_reservation_id)`, `UNIQUE(vehicle_reservation_id)`؛ هر reservation فقط به یک run متصل می‌شود.
- هر اجرای سرویس باید رزروهای راننده و خودرو را در همان transaction بسازد؛ FKهای مرکب، راننده/خودرو و بازه دقیق رزرو را با run تطبیق می‌دهند و رزروها با assignment مأموریت اصلی هم‌پوشانی ندارند.

**fleet_executive_run_events**
- `id BIGINT UNSIGNED PK`, `run_id BIGINT UNSIGNED NOT NULL FK fleet_executive_service_runs RESTRICT`
- `service_stop_id BIGINT UNSIGNED NULL FK fleet_executive_service_stops SET NULL`
- `event_code VARCHAR(40) NOT NULL`, `event_at DATETIME NOT NULL`, `actor_user_id INT UNSIGNED NULL FK users SET NULL`
- `reason VARCHAR(500) NULL`, `metadata_json JSON NULL`, `created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`
- Index: `(run_id,event_at)`, `(event_code,event_at)`.

### 2.6 مقصدها، مجوزها و قواعد

**fleet_destinations**
- `id BIGINT UNSIGNED PK`, `destination_code VARCHAR(40) NOT NULL UNIQUE`, `title VARCHAR(190) NOT NULL`
- `destination_type VARCHAR(24) NOT NULL` (frequent, restricted, zone, custom)
- `geo_ref CHAR(36) NOT NULL`, `address_snapshot VARCHAR(500) NULL
notes TEXT NULL`
- `is_restricted TINYINT(1) NOT NULL DEFAULT 0`, `is_active TINYINT(1) NOT NULL DEFAULT 1`
- `created_by INT UNSIGNED NULL FK users SET NULL`, timestamps.
- Index: `(destination_type,is_active)`, `(is_restricted,is_active)`, `(geo_ref)`.

**fleet_driver_destination_permissions**
- `id BIGINT UNSIGNED PK`, `driver_id BIGINT UNSIGNED NOT NULL FK fleet_drivers RESTRICT`, `destination_id BIGINT UNSIGNED NOT NULL FK fleet_destinations RESTRICT`
- `valid_from DATETIME NOT NULL`, `valid_until DATETIME NULL`, `is_active TINYINT(1) NOT NULL DEFAULT 1`
- `granted_by INT UNSIGNED NULL FK users SET NULL`, `reason VARCHAR(500) NULL`, `created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`
- Index: `(driver_id,destination_id,is_active,valid_from,valid_until)`.

**fleet_destination_exceptions**
- `id BIGINT UNSIGNED PK`, `driver_id BIGINT UNSIGNED NOT NULL FK fleet_drivers RESTRICT`, `destination_id BIGINT UNSIGNED NOT NULL FK fleet_destinations RESTRICT`
- `mission_id BIGINT UNSIGNED NULL FK fleet_missions RESTRICT`, `valid_from DATETIME NOT NULL`, `valid_until DATETIME NOT NULL`
- `reason VARCHAR(1000) NOT NULL`, `approved_by INT UNSIGNED NOT NULL FK users RESTRICT`, `created_by INT UNSIGNED NULL FK users SET NULL`
- `created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`, `revoked_at DATETIME NULL`, Index: `(driver_id,destination_id,valid_from,valid_until)`.

**fleet_priority_rules**
- `id BIGINT UNSIGNED PK`, `rule_version INT UNSIGNED NOT NULL UNIQUE`, `title VARCHAR(190) NOT NULL`
- `is_active TINYINT(1) NOT NULL DEFAULT 0`, `organization_weight INT NOT NULL DEFAULT 1000`, `urgency_weight INT NOT NULL DEFAULT 100`
- `effective_from DATETIME NOT NULL`, `effective_until DATETIME NULL`, `config_json JSON NOT NULL`
- `created_by INT UNSIGNED NULL FK users SET NULL`, `created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`
- Index: `(is_active,effective_from,effective_until)`.
- تنها یک rule فعال در هر لحظه مجاز است؛ تغییر با transaction و قفل ردیف ثابت `fleet_settings.setting_key='active_priority_rule'` انجام شود.

### 2.7 تأیید، audit، تنظیمات و پیشنهادها

**fleet_approvals**
- `id BIGINT UNSIGNED PK`, `entity_type VARCHAR(32) NOT NULL`, `entity_id BIGINT UNSIGNED NOT NULL`
- `approval_type VARCHAR(32) NOT NULL` (mission_grouping, assignment, destination_exception, cancellation, driver_vehicle_change)
- `decision VARCHAR(16) NOT NULL` (approved, rejected)
- `decided_by INT UNSIGNED NOT NULL FK users RESTRICT`, `decided_at DATETIME NOT NULL`
- `reason VARCHAR(1000) NULL`, `metadata_json JSON NULL`, `created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`
- Index: `(entity_type,entity_id,created_at)`, `(decided_by,decided_at)`.

**fleet_audit_logs**
- `id BIGINT UNSIGNED PK`, `event_uuid CHAR(36) NOT NULL UNIQUE`
- `entity_type VARCHAR(40) NOT NULL`, `entity_id BIGINT UNSIGNED NOT NULL`, `action_code VARCHAR(80) NOT NULL`
- `actor_user_id INT UNSIGNED NULL FK users SET NULL`, `result VARCHAR(16) NOT NULL`
- `before_json JSON NULL`, `after_json JSON NULL`, `reason VARCHAR(1000) NULL`. فیلدهای تلفن، آدرس منزل، مختصات حساس و هر داده شخصی غیرضروری باید پیش از audit redact شوند؛ ذخیره کامل payload ممنوع است.
- `ip_address VARCHAR(64) NULL`, `created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`
- Index: `(entity_type,entity_id,created_at)`, `(actor_user_id,created_at)`, `(action_code,created_at)`.
- اطلاعات حساس مانند آدرس دقیق منزل فقط در صورت ضرورت و با دسترسی محدود ثبت شوند؛ ترجیحاً geo_ref و تغییرات غیرحساس ثبت شود.

**fleet_settings**
- `setting_key VARCHAR(100) PK`, `setting_value TEXT NOT NULL`, `value_type VARCHAR(16) NOT NULL`
- `updated_by INT UNSIGNED NULL FK users SET NULL`, `updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP`
- کلیدها فقط از allowlist کد پذیرفته شوند؛ این جدول محل ذخیره secret یا credential اتصال PostGIS نیست.

**fleet_assignment_candidates**
- `id BIGINT UNSIGNED PK`, `mission_id BIGINT UNSIGNED NOT NULL FK fleet_missions RESTRICT`
- `driver_id BIGINT UNSIGNED NOT NULL FK fleet_drivers RESTRICT`, `vehicle_id BIGINT UNSIGNED NOT NULL FK fleet_vehicles RESTRICT`
- `score DECIMAL(12,4) NOT NULL`, `algorithm_version VARCHAR(32) NOT NULL`
- `eligible TINYINT(1) NOT NULL`, `rejection_codes_json JSON NULL`, `explanation_json JSON NOT NULL`
- `generated_at DATETIME NOT NULL`, `decision_status VARCHAR(16) NOT NULL DEFAULT 'pending'`
- `decided_by INT UNSIGNED NULL FK users SET NULL`, `decided_at DATETIME NULL`
- Index: `(mission_id,eligible,score)`, `(driver_id,generated_at)`, `(decision_status,generated_at)`.

## 3. ترتیب ساخت و وابستگی FK

برای رفع چرخه FK:
1. `fleet_vehicles`
2. `fleet_drivers` بدون FK اولیه `default_vehicle_id`
3. افزودن FK `fleet_drivers.default_vehicle_id`
4. `fleet_driver_vehicle_history`, `fleet_vehicle_status_history`, `fleet_driver_presence`, `fleet_driver_status_events`
5. رزروهای راننده و خودرو
6. `fleet_requests`, سپس `fleet_request_stops`, سپس `fleet_request_passengers` و در انتها FKهای مرکب pickup/dropoff
7. `fleet_request_events`
8. `fleet_missions`, `fleet_mission_requests`, `fleet_mission_legs`, `fleet_assignments`, `fleet_mission_stops`
9. `fleet_passenger_itinerary`, `fleet_passenger_transfers`
10. سرویس‌های مدیران: services, members, stops, runs, events (پس از ساخت هر دو جدول reservation؛ FKهای رزرو به run اضافه می‌شوند)
11. destinations, permissions, exceptions, priority_rules
12. approvals, audit_logs, settings, assignment_candidates

تمام FKها باید نام یکتا و کوتاه داشته باشند؛ نام constraintها با پیشوند `fk_fleet_` و حداکثر طول امن انتخاب شوند. برای هر FK، index مناسب باید صریح تعریف شود.

## 4. قواعد تمامیت که صرفاً با DDL تضمین نمی‌شوند

1. درخواست باید حداقل یک مسافر و حداقل یک مبدأ و مقصد معتبر داشته باشد.
2. passenger_count باید با تعداد passenger rows همخوان باشد.
3. FKهای مرکب passenger و request_stop تضمین می‌کنند pickup/dropoff متعلق به همان درخواست باشند.
4. itinerary باید از طریق FKهای مرکب به passenger/request، request/mission، mission/leg و هر دو stop همان leg محدود شود.
5. اتصال request به mission فقط در یک زمان active باشد؛ unique generated index در DB و قفل ردیف request با بررسی مجدد داخل transaction هر دو enforce شوند.
6. پایان هر بازه از شروع بزرگ‌تر باشد و همه بازه‌ها نیمه‌باز [start,end) تفسیر شوند.
7. ظرفیت عملیاتی خودرو از ظرفیت صندلی بیشتر نباشد و مجموع مسافران leg از ظرفیت تجاوز نکند.
8. مأموریت مشترک فقط با حفظ درخواست‌های مستقل و تأیید مسئول ناوگان انجام شود.
9. تمام توقف‌های مسیر، از جمله توقف‌های میانی، مشمول کنترل مجوز مقصد هستند.
10. تعویض راننده فقط با assignment جدید، انتقال رسمی itinerary و ثبت تأییدهای لازم انجام شود.
11. انتقال مسافر باید دو itinerary متعلق به همان passenger و assignmentهای منطبق با legها را وصل کند؛ متفاوت بودن legها، ترتیب زمانی، دو تأیید راننده و approval مسئول در service validator کنترل می‌شود.
12. سرویس صبح/عصر مدیران رزرو منابع ایجاد می‌کند و با مأموریت اصلی هم‌پوشانی ندارد.
13. رزرو آینده به وضعیت حضور امروز وابسته نیست؛ حضور در زمان اجرا دوباره بررسی می‌شود.
14. عدم حضور هنگام اجرا باید هشدار و پیشنهاد جایگزین ایجاد کند، نه حذف خودکار رزرو/مأموریت.
15. در نبود PostGIS، ثبت/پیگیری غیرمکانی ادامه می‌یابد؛ انتخاب نقطه و مسیریابی باید به‌صورت کنترل‌شده unavailable اعلام شود.
16. عملیات تغییردهنده وضعیت باید در transaction و همراه با audit انجام شود؛ audit failure برای عملیات حساس موجب rollback می‌شود. bypass مجوز مقصد فقط با استثنای زمان‌دار و تأیید صریح ممکن است.

## 5. موارد باز برای پذیرش Migration

این موارد برای پذیرش نهایی Migration و بستن مرحله پنجم باید بسته یا در آزمون اثبات شوند:
- تعیین نسخه دقیق MySQL/MariaDB هدف و امکان واقعی پشتیبانی از نوع JSON و رفتار CHECK در کمینه نسخه اعلام‌شده.
- قرارداد collation و نرمال‌سازی پلاک مشخص شد: utf8mb4_unicode_ci و الگوریتم نرمال‌سازی plate_number_key در همین سند.
- شماره تماس مسافر در دامنه نسخه اول جمع‌آوری یا ذخیره نمی‌شود؛ در صورت نیاز آتی باید با هدف، دسترسی و مدت نگهداری مصوب به‌صورت تغییر مستقل افزوده شود. داده مکانی منزل فقط در PostGIS و با `home_geo_ref` نگهداری می‌شود و متن آدرس منزل در MariaDB ذخیره نمی‌شود.
- قرارداد حذف درخواست‌کننده مشخص است: FK با SET NULL و snapshot نام برای حفظ سابقه باقی می‌ماند.
- کاتالوگ و ماتریس پیشنهادی مجوزهای ناوگان در سند FLEET-DDL-REVIEW.md تعریف شده است؛ پیاده‌سازی آن در permissions.php بخشی از بسته کد مرحله توسعه خواهد بود و Migration نباید نقش‌های جدول users را تغییر دهد.
- روش تولید شماره‌ها نهایی شد: `FR-` و `MS-` به‌علاوه ULID تولیدشده با منبع تصادفی امن PHP؛ unique index در DB برخورد احتمالی را رد می‌کند و تولیدکننده در صورت duplicate یک بار retry می‌کند.
- پیاده‌سازی و آزمون تراکنش اتمیک برای assignment و executive run؛ رزروها باید در همان transaction ساخته شوند و ردیف مرجع راننده/خودرو قفل شود.
- مدت نگهداری audit باید از سیاست رسمی سازمان تبعیت کند؛ تا تصویب آن هیچ purge خودکاری برای audit فعال نمی‌شود.
- مدل اجرای سرویس نهایی شد: چند run مستقل در روز با run_no و unique(service_id,service_date,run_no) پشتیبانی می‌شود.
- قرارداد reservation و اتصال FK آن به assignment و executive run در بازبینی اصلاح شد.
- تأیید مدل مناطق محدود: مقصد نقطه‌ای در MariaDB و هندسه منطقه در PostGIS با geo_ref.
- تأیید اجرای FKهای مرکب itinerary و transfer در DDL واقعی و تست مسیر چند leg.
- سیاست نگهداری audit باید پیش از فعال‌سازی purge یا زمان‌بندی حذف تصویب شود؛ تا آن زمان هیچ purge خودکاری اجرا نمی‌شود. داده منزل و محل تحویل شخصی فقط با geo_ref نگهداری می‌شود و متن آدرس در snapshotهای MariaDB کپی نمی‌شود.

## 6. وضعیت پذیرش

| کنترل | وضعیت |
|---|---|
| تطبیق نوع شناسه users/org_units با schema | بررسی منبع انجام شد |
| تعیین جداول و ستون‌های پیشنهادی | ۳۲ جدول در Migration و هر دو schema نصب تازه درج شد |
| چرخه FK و ترتیب ایجاد | SQL ساخته و بازبینی ایستا شد؛ آزمون موتور واقعی باقی است |
| ایندکس‌های اصلی | مشخص شد؛ نیازمند بازبینی queryهای واقعی |
| سیاست حذف سوابق | مشخص شد |
| سازگاری اجرایی MySQL 5.7/MariaDB 10.4 | قرارداد سازگاری مشخص؛ آزمون روی موتور واقعی انجام نشده |
| idempotency ساختار CREATE | ۳۲ CREATE TABLE IF NOT EXISTS؛ اجرای مجدد روی موتور واقعی هنوز آزمون نشده |
| نصب تازه | schema.sql و install-empty-db.sql هر دو ۱۱۹ جدول یکتا و ۳۲ جدول ناوگان دارند؛ اجرای واقعی installer هنوز آزمون نشده |
| ارتقا روی clone | هنوز آزمون نشده |
| تست failure halfway و restore | هنوز آزمون نشده |

**نتیجه:** Migration آزمایشی تولید شده است؛ تا اجرای موفق روی MySQL 5.7 و MariaDB 10.4+، آزمون نصب/ارتقا/اجرای مجدد و failure/restore، این فایل برای نصب عملیاتی تأییدشده نیست. مرحله پنجم همچنان باز است.
