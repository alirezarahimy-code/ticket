# آزمون محلی Migration ناوگان 043

این آزمون فقط برای **clone آزمایشی نسخه 1.63.12 پیش از Migration 043** است. به‌هیچ‌وجه آن را روی دیتابیس زنده یا دیتابیسی که داده عملیاتی دارد اجرا نکنید.

## پیش‌نیازها

- Windows PowerShell 7 یا جدیدتر
- کلاینت خط فرمان `mysql` یا `mariadb` متناسب با سرور
- یک clone/restore مستقل از دیتابیس نسخه 1.63.12 که جدول‌های `users`، `org_units` و `schema_updates` را دارد، Migration شماره 042 در `schema_updates` ثبت شده و هنوز هیچ جدول `fleet_*` ندارد
- دسترسی کاربر دیتابیس به خواندن metadata و ایجاد جدول، index و foreign key
- فایل option امن MySQL؛ رمز عبور را در خط فرمان، متغیر قابل چاپ یا گزارش قرار ندهید
- هر فرمان کلاینت به‌صورت پیش‌فرض پس از ۱۸۰ ثانیه timeout می‌شود؛ با `-CommandTimeoutSeconds` می‌توان آن را بین ۱۰ تا ۳۶۰۰ ثانیه تنظیم کرد

نمونه فایل option (مقادیر را در سیستم خودتان وارد کنید):

```ini
[client]
host=127.0.0.1
port=3306
user=fleet_migration_test
password=SET_LOCALLY
```

فایل را فقط برای حساب کاربری مجاز قابل خواندن کنید. مسیر آن به اسکریپت داده می‌شود؛ محتویاتش چاپ یا در گزارش ذخیره نمی‌شود.

## اجرای آزمون

1. از دیتابیس 1.63.12 یک clone مستقل بسازید و آن را با نامی که دقیقاً به `_fleet_test` ختم می‌شود ایجاد/restore کنید؛ مثلاً `ticket_16312_fleet_test`.
2. مطمئن شوید clone شامل جدول‌های `users` و `org_units` است و هیچ جدول `fleet_*` ندارد.
3. از ریشه مخزن اجرا کنید:

```powershell
pwsh -File .\tests\fleet\run-migration-043.ps1 `
  -Database "ticket_16312_fleet_test" `
  -DefaultsFile "C:\secure\fleet-test.cnf" `
  -MysqlPath "C:\mysql\bin\mysql.exe" `
  -ReportPath ".\fleet-migration-test-report.json"
```

اگر کلاینت در PATH باشد، مقدار `-MysqlPath mysql` کافی است.

## معیار قبولی

اسکریپت:
- نسخه سرور را می‌خواند و فقط MySQL 5.7+ یا MariaDB 10.4+ را می‌پذیرد.
- پیش از اجرا وجود `users`، `org_units` و `schema_updates`، ثبت Migration 042، ثبت‌نشدن Migration 043 و نبود جدول‌های ناوگان را کنترل می‌کند.
- Migration 043 را با همان کلاینت خط فرمان اجرا می‌کند.
- وجود دقیقاً همان ۳۲ نام جدول مصوب، نام دقیق هر ۸۵ قید foreign key طبق manifest استخراج‌شده از DDL، InnoDB بودن تمام جدول‌ها و collation دقیق `utf8mb4_unicode_ci` را بررسی می‌کند.
- وجود ستون generated `active_request_id` و unique index متناظر را کنترل می‌کند تا یک درخواست نتواند در دو مأموریت با وضعیت active ثبت شود.
- تشخیص جدول‌ها و شمارش foreign keyها را با `LEFT(table_name, 6) = 'fleet_'` انجام می‌دهد تا به escapeهای `LIKE` و تفاوت SQL mode وابسته نباشد.
- نام جدول‌ها را بین اجرای اول و دوم مقایسه می‌کند.
- همان Migration را بار دوم اجرا و ثابت‌ماندن شمارش‌ها و نام جدول‌ها را کنترل می‌کند.
- گزارش JSON با نتیجه PASS/FAIL و نسخه موتور تولید می‌کند.

## محدودیت آزمون

PASS فقط اجرای 043 و اجرای مجدد آن را روی همان clone تأیید می‌کند. این آزمون به‌تنهایی موارد زیر را تأیید نمی‌کند:
- اجرای کامل `system-update.php` و ثبت `schema_updates`
- نصب تازه از `schema.sql` یا `install-empty-db.sql`
- تطبیق کامل schema نصب تازه با مسیر ارتقا
- rollback، بازیابی backup یا شکست تزریقی در میانه اجرای DDL
- رفتار برنامه PHP، مجوزها، تراکنش‌های تخصیص و مسیرهای واقعی ماژول

در صورت FAIL، اسکریپت هیچ DROP، DELETE یا restore خودکاری انجام نمی‌دهد. چون DDL در MySQL/MariaDB ممکن است implicit commit داشته باشد، clone آزمایشی را از snapshot اولیه بازگردانید و سپس علت را بررسی کنید. برای آزمون شکست نیمه‌کاره نیز از clone جداگانه و قابل دورریختن استفاده کنید.

**هشدار:** اسکریپت عمداً نام دیتابیس را محدود می‌کند و تنها روی نامی که به `_fleet_test` ختم شود اجرا می‌شود؛ این کنترل جایگزین تهیه clone و snapshot نیست.


## بررسی syntax فایل‌های PHP

این آزمون مستقل از دیتابیس است و فقط syntax چهار فایل اصلی/یکپارچه‌سازی ماژول را بررسی می‌کند:

Windows PowerShell:

```powershell
pwsh -File .\\tests\\fleet\\run-php-lint.ps1
```

Linux:

```bash
bash ./tests/fleet/run-php-lint.sh
```

این runner فقط وقتی PASS می‌دهد که PHP CLI در PATH باشد و هر چهار فایل از `php -l` عبور کنند. این آزمون، اجرای برنامه، اتصال DB، مجوزها یا رفتار تراکنش‌ها را تأیید نمی‌کند.
