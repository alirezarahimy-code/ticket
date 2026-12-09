<?php
declare(strict_types=1);

/**
 * food-ticket-selftest.php — آزمون خودکار «کارگر، چاپ و مدیریت سامانه».
 *
 * یک کتابخانهٔ مشترک: هم پنل (بخش «اتصال پایگاه‌ها») و هم ابزار خط فرمان
 * (tools/prewindow_check.php) از همین نتیجه استفاده می‌کنند تا حکمِ پنل و
 * حکمِ CLI هرگز با هم اختلاف پیدا نکنند.
 *
 * قواعد طراحی:
 *   • فقط‌خواندنی: هیچ INSERT/UPDATE/DELETE، هیچ تغییر تنظیمی، هیچ بایت به چاپگر.
 *   • هر بررسی یک «وضعیت» دارد: ok | warn | fail | info | skip
 *   • «درست بیکار» از «خراب» جدا می‌شود: بیرون از پنجرهٔ کاری، خالی بودن صف
 *     و قدیمی بودن heartbeat طبیعی است و نباید FAIL بدهد.
 */

if (!function_exists('food_ticket_selftest_sections')) {

/**
 * اجرای کامل آزمون و برگرداندن ساختار بخش‌ها/بررسی‌ها.
 *
 * @param array $opts  [
 *   'config'   => array   تنظیمات (اگر ندهید خودش می‌خواند)
 *   'at'       => ?DateTimeImmutable  زمان مرجع (پیش‌فرض: اکنون)
 *   'dry_print'=> bool    آزمون خشک رندر فیش (پیش‌فرض true)
 *   'source'   => string  'panel' | 'cli' (فقط برای عنوان گزارش)
 * ]
 * @return array{sections: array<int,array>, verdict: array, generated_at: string, elapsed_ms: int, source: string}
 */
function food_ticket_selftest_run(array $opts = []): array
{
    $startedAt = microtime(true);

    $config = $opts['config'] ?? null;
    if (!is_array($config)) {
        $config = function_exists('food_ticket_config') ? (array) food_ticket_config(true) : [];
    }

    $tz = function_exists('food_ticket_window_timezone')
        ? food_ticket_window_timezone()
        : new DateTimeZone('Asia/Tehran');
    $now = $opts['at'] ?? new DateTimeImmutable('now', $tz);
    if (!$now instanceof DateTimeImmutable) {
        $now = new DateTimeImmutable('now', $tz);
    }
    $now = $now->setTimezone($tz);

    $dryPrint = (bool) ($opts['dry_print'] ?? true);
    $source = (string) ($opts['source'] ?? 'panel');

    $sections = [];

    // ── ۱) تنظیمات پایه ────────────────────────────────────────────────
    $s = food_ticket_selftest_section('config', 'تنظیمات پایه و نصب');
    $processorEnabled = (int) ($config['enabled'] ?? 0) === 1;
    $s['checks'][] = food_ticket_selftest_check(
        'پردازشگر فیش غذا',
        $processorEnabled ? 'ok' : 'fail',
        $processorEnabled
            ? 'فعال است؛ Worker اجازهٔ ساخت فیش دارد.'
            : 'غیرفعال است؛ در این حالت هیچ فیشی ساخته یا چاپ نمی‌شود.',
        $processorEnabled ? '' : 'از همین صفحه (تنظیمات اتصال) پردازشگر را فعال کنید.'
    );

    $installed = function_exists('food_ticket_installed') ? (bool) food_ticket_installed() : null;
    if ($installed === null) {
        // بدون تابع نصب (مثلاً اجرای مستقل کتابخانه) نمی‌توان حکم داد؛ FAIL نادرست ممنوع.
        $s['checks'][] = food_ticket_selftest_check(
            'نصب جداول داخلی',
            'skip',
            'تابع food_ticket_installed در دسترس نیست (food-ticket.php بارگذاری نشده).',
            ''
        );
    } else {
        $s['checks'][] = food_ticket_selftest_check(
            'نصب جداول داخلی',
            $installed ? 'ok' : 'fail',
            $installed
                ? 'جداول food_ticket_config و food_ticket_events موجودند.'
                : 'جداول اصلی فیش غذا در پایگاه‌داده پیدا نشد.',
            $installed ? '' : 'مهاجرت upgrade-1.9-food-ticket.sql اجرا نشده است.'
        );
    }

    $appKeyOk = (string) cfg('app.key', '') !== '';
    $s['checks'][] = food_ticket_selftest_check(
        'کلید رمزنگاری (app.key)',
        $appKeyOk ? 'ok' : 'warn',
        $appKeyOk
            ? 'کلید برنامه تنظیم شده است؛ رمز Access قابل ذخیره/بازخوانی است.'
            : 'app.key خالی است؛ رمز Access ذخیره نمی‌شود و اتصال تردد شکست می‌خورد.',
        $appKeyOk ? '' : 'مقدار app.key را در config.php تنظیم کنید.'
    );

    // پنجرهٔ کاری: فقط اگر «فعال» باشد معنا دارد.
    if (function_exists('food_ticket_window_state')) {
        try {
            $ws = food_ticket_window_state($config, $now);
            $winEnabled = (bool) ($ws['enabled'] ?? false);
            $winOpen = (bool) ($ws['open'] ?? false);
            $range = trim((string) ($ws['start'] ?? '') . '–' . (string) ($ws['end'] ?? ''), '–');
            if (!$winEnabled) {
                $s['checks'][] = food_ticket_selftest_check(
                    'پنجرهٔ کاری تردد',
                    'warn',
                    'پنجره غیرفعال است؛ Worker شبانه‌روز (۲۴/۷) کار می‌کند نه فقط ۱۱ تا ۱۴.',
                    'اگر می‌خواهید فقط در بازهٔ تردد کار کند، پنجره را فعال و 11:00–14:00 تنظیم کنید.'
                );
            } else {
                $s['checks'][] = food_ticket_selftest_check(
                    'پنجرهٔ کاری تردد',
                    'ok',
                    'فعال است؛ بازه ' . ($range !== '' ? $range : '—')
                        . ' — همین حالا ' . ($winOpen ? 'باز' : 'بسته')
                        . (($ws['next_open_label'] ?? '') !== '' ? ' | باز شدن بعدی: ' . $ws['next_open_label'] : ''),
                    ''
                );
            }
        } catch (Throwable $e) {
            $s['checks'][] = food_ticket_selftest_check('پنجرهٔ کاری تردد', 'warn', 'محاسبه نشد: ' . $e->getMessage(), '');
        }
    } else {
        $s['checks'][] = food_ticket_selftest_check('پنجرهٔ کاری تردد', 'skip', 'فایل food-ticket-window.php بارگذاری نشده است.', '');
    }
    $sections[] = $s;

    // ── ۲) Worker: زنده است یا فقط بیکار؟ ──────────────────────────────
    $s = food_ticket_selftest_section('worker', 'Worker — زنده‌بودن و درستی بیکاری');
    $windowOpenNow = false;
    $windowEnabledNow = false;
    if (function_exists('food_ticket_window_state')) {
        try {
            $wsNow = food_ticket_window_state($config, $now);
            $windowOpenNow = (bool) ($wsNow['open'] ?? false);
            $windowEnabledNow = (bool) ($wsNow['enabled'] ?? false);
        } catch (Throwable) {
        }
    }
    // «درست بیکار»: پنجره فعال است، بسته است، و ردیف واجد شرایطی هم نمانده.
    $legitimatelyIdle = $windowEnabledNow && !$windowOpenNow;

    $workerScript = APP_ROOT . '/cron/food_ticket_worker.php';
    $s['checks'][] = food_ticket_selftest_check(
        'فایل Worker',
        is_file($workerScript) ? 'ok' : 'fail',
        is_file($workerScript) ? 'cron/food_ticket_worker.php موجود است.' : 'cron/food_ticket_worker.php پیدا نشد.',
        is_file($workerScript) ? '' : 'بستهٔ به‌روزرسانی ناقص کپی شده؛ فایل Worker را بازگردانید.'
    );

    // heartbeat فایل (Worker هر چرخه می‌نویسد)
    $hbFile = APP_ROOT . '/storage/food_worker.heartbeat';
    if (is_file($hbFile)) {
        $age = max(0, time() - (int) @filemtime($hbFile));
        $ageLabel = food_ticket_selftest_age_label($age);
        if ($age < 180) {
            $status = 'ok';
            $msg = 'Worker زنده است (آخرین چرخه ' . $ageLabel . ' پیش).';
        } elseif ($age < 900) {
            $status = $legitimatelyIdle ? 'ok' : 'warn';
            $msg = 'آخرین چرخه ' . $ageLabel . ' پیش بود'
                . ($legitimatelyIdle ? ' — بیرون از پنجره طبیعی است.' : '؛ دیرتر از حد معمول.');
        } else {
            $status = $legitimatelyIdle ? 'warn' : 'fail';
            $msg = 'Worker ' . $ageLabel . ' است که اثری ننوشته'
                . ($legitimatelyIdle ? ' (پنجره بسته است، ولی heartbeat هم باید باقی بماند).' : '.');
        }
        $s['checks'][] = food_ticket_selftest_check('ضربان Worker (فایل)', $status, $msg,
            $status === 'ok' ? '' : 'Task Scheduler را باز کنید و آخرین نتیجهٔ اجرای تسک FoodTicket-Worker را ببینید (status-food-worker-SERVICE.bat گزارش می‌دهد).');
    } else {
        $s['checks'][] = food_ticket_selftest_check(
            'ضربان Worker (فایل)',
            $legitimatelyIdle ? 'warn' : 'fail',
            'فایل storage/food_worker.heartbeat نیست؛ Worker حداقل یک‌بار هم اجرا نشده.',
            'زمان‌بند (Task Scheduler) را بررسی کنید؛ این فایل با هر چرخه ساخته می‌شود.'
        );
    }

    // لاگ راه‌انداز Worker (run-food-worker-service.cmd) — پس از جابه‌جایی سرور
    // معمولاً همین‌جا معلوم می‌شود که مسیر قدیمی یا php.exe پیدا نشده است.
    $logDir = APP_ROOT . '/storage/food_ticket_logs';
    $latestLog = '';
    $latestLogTime = 0;
    foreach ((array) @glob($logDir . '/worker-*.log') as $logCandidate) {
        $logCandidate = (string) $logCandidate;
        $logTime = (int) @filemtime($logCandidate);
        if ($logTime > $latestLogTime) {
            $latestLogTime = $logTime;
            $latestLog = $logCandidate;
        }
    }
    if ($latestLog !== '') {
        $logLines = array_values(array_filter(array_map('trim', (array) @file($latestLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES))));
        $logTail = (string) ($logLines ? end($logLines) : '');
        $logBad = preg_match('/FATAL|php\.exe not found|config not found|PHP Fatal|Parse error/i', $logTail) === 1;
        $s['checks'][] = food_ticket_selftest_check(
            'لاگ راه‌انداز Worker',
            $logBad ? 'fail' : 'ok',
            'آخرین خط ' . basename($latestLog) . ': ' . mb_substr($logTail, 0, 200),
            $logBad
                ? 'مسیرهای داخل run-food-worker-service.cmd (پوشهٔ برنامه و php.exe) با سرور فعلی نمی‌خواند. install-food-worker-SERVICE.bat را با دسترسی Administrator دوباره اجرا کنید یا FOOD_PHP را تنظیم کنید.'
                : ''
        );
    }

    // heartbeat پایگاه‌داده
    try {
        if (db_table_exists('food_ticket_worker_status')) {
            $row = db()->query('SELECT host_name, process_id, last_seen, status, last_message, processed_count, printed_count, error_count FROM food_ticket_worker_status WHERE id = 1')->fetch();
            if ($row) {
                $lastSeenTs = strtotime((string) $row['last_seen']);
                $dbAge = $lastSeenTs !== false ? max(0, time() - $lastSeenTs) : PHP_INT_MAX;
                $st = (string) ($row['status'] ?? '');
                $status = $st === 'error' ? 'fail' : ($dbAge < 300 ? 'ok' : ($legitimatelyIdle ? 'warn' : 'fail'));
                if ($st === 'error') {
                    $status = 'fail';
                }
                $s['checks'][] = food_ticket_selftest_check(
                    'ضربان Worker (پایگاه‌داده)',
                    $status,
                    'آخرین ثبت: ' . (string) $row['last_seen'] . ' | وضعیت: ' . ($st !== '' ? $st : '—')
                        . ' | پرینت: ' . (int) ($row['printed_count'] ?? 0) . ' | خطا: ' . (int) ($row['error_count'] ?? 0)
                        . ' | ' . mb_substr(trim((string) ($row['last_message'] ?? '')), 0, 160),
                    $status === 'ok' ? '' : 'پیام خطای Worker را در ستون last_message و لاگ storage ببینید.'
                );
            } else {
                $s['checks'][] = food_ticket_selftest_check(
                    'ضربان Worker (پایگاه‌داده)',
                    $legitimatelyIdle ? 'warn' : 'fail',
                    'جدول وضعیت Worker خالی است؛ Worker هرگز موفق به ثبت وضعیت نشده.',
                    'یک‌بار Worker را دستی اجرا کنید: php cron\\food_ticket_worker.php'
                );
            }
        } else {
            $s['checks'][] = food_ticket_selftest_check(
                'ضربان Worker (پایگاه‌داده)',
                'skip',
                'جدول food_ticket_worker_status نیست (مهاجرت ۰۳۱ اجرا نشده).',
                ''
            );
        }
    } catch (Throwable $e) {
        $s['checks'][] = food_ticket_selftest_check('ضربان Worker (پایگاه‌داده)', 'warn', 'خواندن وضعیت: ' . $e->getMessage(), '');
    }

    // قفل فایل نمونهٔ Worker (storage/food-worker-process.lock)
    //
    // درس این بخش (گزارش کاربر: «هشدار قفل کهنه در حالی که Worker روشن است و
    // چاپ می‌کند»): ملاک، قدمت فایل نیست؛ ملاک این است که قفل flock در اختیار
    // فرآیندی زنده باشد یا نه. فایل قفل باقی‌ماندهٔ بدون قفل هیچ‌وقت مانع اجرای
    // Worker نمی‌شود (worker دوباره flock می‌گیرد)، پس نباید هشدار ترسناک بدهد.
    $lockRel = 'storage/food-worker-process.lock';
    $lockPath = APP_ROOT . '/' . $lockRel;
    if (is_file($lockPath)) {
        $lockAge = max(0, time() - (int) @filemtime($lockPath));
        $lockHeld = food_ticket_selftest_lock_is_held($lockPath);
        if ($lockHeld === true) {
            $s['checks'][] = food_ticket_selftest_check(
                'قفل فرآیند Worker',
                'ok',
                'قفل فرآیند در اختیار Worker زنده است (قدمت فایل ' . food_ticket_selftest_age_label($lockAge) . ' — قدمت فایل ملاک نیست).',
                ''
            );
        } elseif ($lockHeld === false) {
            $s['checks'][] = food_ticket_selftest_check(
                'قفل فرآیند Worker',
                $lockAge > 600 ? 'info' : 'ok',
                'فایل ' . $lockRel . ' هست ولی قفل روی آن آزاد است؛ یعنی فرآیند زنده‌ای آن را نگه نداشته است (قدمت فایل: '
                    . food_ticket_selftest_age_label($lockAge) . ').',
                'این فایل به‌خودی‌خود مانع اجرای Worker نیست و حذفش هم لازم نیست؛ فقط اگر می‌خواهید پاک شود، وقتی مطمئن‌اید هیچ فرآیند php با worker در حال اجرا نیست، حذفش بی‌خطر است.'
            );
        } else {
            $s['checks'][] = food_ticket_selftest_check(
                'قفل فرآیند Worker',
                'info',
                'وضعیت قفل ' . $lockRel . ' قابل خواندن نبود (مجوز فایل).',
                'مجوز پوشهٔ storage را بررسی کنید؛ اجرای چاپ به این فایل وابسته نیست.'
            );
        }
    }
    $s['checks'][] = food_ticket_selftest_check(
        'وضعیت بیکاری',
        'info',
        $legitimatelyIdle
            ? 'خارج از پنجرهٔ کاری: Worker باید عمداً بیکار باشد — این «کارکرد درست» است، نه خرابی.'
            : ($windowEnabledNow
                ? 'داخل پنجرهٔ کاری: Worker باید فعال باشد و ترددها را بخواند.'
                : 'پنجره غیرفعال است: Worker شبانه‌روز فعال است.'),
        ''
    );
    $sections[] = $s;

    // ── ۳) صف چاپ ─────────────────────────────────────────────────────
    $s = food_ticket_selftest_section('queue', 'صف چاپ — کارهای مانده و گیرکرده');
    $queueDue = null;
    try {
        db()->query('SELECT 1');
        $s['checks'][] = food_ticket_selftest_check('اتصال پایگاه‌دادهٔ داخلی', 'ok', 'اتصال برقرار است.', '');

        if (db_table_exists('food_ticket_events')) {
            // همان شرط انتخابِ Worker — تا عددِ گزارش، همان عددِ واقعی باشد که Worker می‌گیرد.
            $claimable = "(print_status IN ('pending','print_error','failed') OR (print_status = 'printing' AND updated_at < DATE_SUB(NOW(), INTERVAL 30 MINUTE)))"
                . ' AND (next_retry_at IS NULL OR next_retry_at <= NOW())';
            $queueDue = (int) db()->query('SELECT COUNT(*) FROM food_ticket_events WHERE ' . $claimable)->fetchColumn();

            if ($queueDue > 0) {
                // اگر پنجره بسته است و Worker هم بیکار، این‌ها طبیعی‌اند و باید صبر کنند.
                $status = $windowOpenNow ? 'fail' : 'warn';
                $s['checks'][] = food_ticket_selftest_check(
                    'ردیف‌های واجد شرایط چاپ',
                    $status,
                    $queueDue . ' ردیف آمادهٔ چاپ مانده است'
                        . ($windowOpenNow ? ' — با Worker زنده یعنی چاپ گیر کرده.' : ' — پنجره بسته است، پس در بازهٔ کاری چاپ می‌شوند.'),
                    $windowOpenNow ? 'چاپگر و مسیر چاپ را بررسی کنید؛ سپس دکمهٔ «چاپ مجدد» صف را تخلیه می‌کند.' : ''
                );
            } else {
                $s['checks'][] = food_ticket_selftest_check('ردیف‌های واجد شرایط چاپ', 'ok', 'هیچ ردیف واجد شرایطی نمانده؛ صف تمیز است.', '');
            }

            $printing = (int) db()->query("SELECT COUNT(*) FROM food_ticket_events WHERE print_status = 'printing'")->fetchColumn();
            if ($printing > 0) {
                $oldest = (string) db()->query("SELECT MIN(updated_at) FROM food_ticket_events WHERE print_status = 'printing'")->fetchColumn();
                $stuckMinutes = 0;
                $ts = strtotime($oldest);
                if ($ts !== false) {
                    $stuckMinutes = (int) max(0, (time() - $ts) / 60);
                }
                $s['checks'][] = food_ticket_selftest_check(
                    'ردیف‌های گیرکرده در وضعیت printing',
                    $stuckMinutes > 30 ? 'fail' : 'warn',
                    $printing . ' ردیف در وضعیت «در حال چاپ» است؛ قدیمی‌ترین از ' . $oldest . ' (' . $stuckMinutes . ' دقیقه پیش).',
                    'ردیف بیش از ۳۰ دقیقه در چاپ گیرکرده، صف را قفل می‌کند؛ وضعیت آن را اصلاح کنید.'
                );
            } else {
                $s['checks'][] = food_ticket_selftest_check('ردیف‌های گیرکرده در وضعیت printing', 'ok', 'هیچ ردیف گیرکرده‌ای نیست.', '');
            }

            // توزیع تلاش مجدد
            try {
                $retryRows = db()->query("SELECT retry_count, COUNT(*) AS n FROM food_ticket_events WHERE print_status IN ('failed','print_error') GROUP BY retry_count ORDER BY retry_count DESC LIMIT 5")->fetchAll();
                $retryTotal = (int) db()->query("SELECT COUNT(*) FROM food_ticket_events WHERE print_status IN ('failed','print_error')")->fetchColumn();
                if ($retryTotal > 0) {
                    $parts = [];
                    foreach ($retryRows as $r) {
                        $parts[] = 'تلاش ' . (int) $r['retry_count'] . ': ' . (int) $r['n'];
                    }
                    $maxRetry = (int) db()->query("SELECT COALESCE(MAX(retry_count),0) FROM food_ticket_events WHERE print_status IN ('failed','print_error')")->fetchColumn();
                    $s['checks'][] = food_ticket_selftest_check(
                        'فیش‌های ناموفق و تلاش مجدد',
                        $maxRetry >= 3 ? 'warn' : 'info',
                        $retryTotal . ' فیش در وضعیت ناموفق (' . implode(' | ', $parts) . ')'
                            . ($maxRetry >= 3 ? ' — بعضی به سقف تلاش رسیده‌اند.' : ''),
                        $maxRetry >= 3 ? 'علت را در last_print_error ببینید؛ اگر چاپگر بود، پس از اصلاح «چاپ مجدد» بزنید.' : ''
                    );
                } else {
                    $s['checks'][] = food_ticket_selftest_check('فیش‌های ناموفق و تلاش مجدد', 'ok', 'هیچ فیش ناموفقی در صف نیست.', '');
                }
            } catch (Throwable $e) {
                $s['checks'][] = food_ticket_selftest_check('فیش‌های ناموفق و تلاش مجدد', 'info', 'خوانده نشد: ' . $e->getMessage(), '');
            }

            // امروز: مقایسهٔ ساده
            try {
                $todayRows = (int) db()->query("SELECT COUNT(*) FROM food_ticket_events WHERE punch_date = CURDATE()")->fetchColumn();
                $todayPrinted = (int) db()->query("SELECT COUNT(*) FROM food_ticket_events WHERE punch_date = CURDATE() AND print_status = 'printed'")->fetchColumn();
                $s['checks'][] = food_ticket_selftest_check(
                    'عملکرد امروز',
                    'info',
                    'امروز ' . $todayRows . ' رخداد ثبت و ' . $todayPrinted . ' فیش چاپ شده است'
                        . ($todayRows === 0 && $windowOpenNow ? ' — در پنجرهٔ باز، صفر بودن یعنی ترددی خوانده نشده.' : '.'),
                    ''
                );
            } catch (Throwable) {
            }
        } else {
            $s['checks'][] = food_ticket_selftest_check('جدول رخدادها', 'fail', 'جدول food_ticket_events نیست.', 'مهاجرت پایه را اجرا کنید.');
        }
    } catch (Throwable $e) {
        $s['checks'][] = food_ticket_selftest_check('اتصال پایگاه‌دادهٔ داخلی', 'fail', 'اتصال برقرار نشد: ' . $e->getMessage(), 'config.php و سرویس MySQL را بررسی کنید.');
    }
    $sections[] = $s;

    // ── ۴) منبع تردد (Access) ─────────────────────────────────────────
    $s = food_ticket_selftest_section('attendance', 'منبع تردد — Access');
    $attendancePath = trim((string) ($config['attendance_path'] ?? ''));
    if ($attendancePath === '') {
        $s['checks'][] = food_ticket_selftest_check(
            'مسیر فایل تردد',
            'fail',
            'مسیر فایل تردد در تنظیمات خالی است.',
            'از همین صفحه مسیر فایل Access را وارد و ذخیره کنید.'
        );
    } else {
        $s['checks'][] = food_ticket_selftest_check(
            'مسیر فایل تردد',
            'ok',
            'مسیر تنظیم شده: ' . $attendancePath,
            ''
        );
        // اگر مسیر روی همین سرور است، وجود فایل را بسنج (بدون باز کردن قفل Access).
        if (preg_match('/^[A-Za-z]:[\\\\\\/]/', $attendancePath) === 1 || str_starts_with($attendancePath, '\\\\')) {
            $s['checks'][] = food_ticket_selftest_check(
                'دسترسی به فایل Access از این سرور',
                is_file($attendancePath) ? 'ok' : 'warn',
                is_file($attendancePath) ? 'فایل روی همین سرور دیده می‌شود.' : 'فایل از این سرور دیده نشد (اگر سرور دیگری است، طبیعی است).',
                ''
            );
        }

        $srcDb = null;
        try {
            if (!function_exists('food_ticket_odbc')) {
                throw new RuntimeException('food-ticket-netprint.php بارگذاری نشده است.');
            }
            $srcDb = food_ticket_odbc($attendancePath, food_ticket_attendance_password($config));
            $rows = food_ticket_access_rows($srcDb, food_ticket_source_table(), 3);
            $count = is_array($rows) ? count($rows) : 0;
            $s['checks'][] = food_ticket_selftest_check(
                'اتصال و خواندن از Access',
                'ok',
                'اتصال برقرار شد و ' . $count . ' ردیف نمونه خوانده شد.',
                ''
            );
        } catch (Throwable $e) {
            $s['checks'][] = food_ticket_selftest_check(
                'اتصال و خواندن از Access',
                'fail',
                'اتصال ناموفق: ' . mb_substr($e->getMessage(), 0, 200),
                'مسیر، رمز، درایور ODBC Access و دسترسی پوشه را بررسی کنید.'
            );
        } finally {
            if (function_exists('food_ticket_access_close')) {
                food_ticket_access_close($srcDb);
            }
        }
    }
    $s['checks'][] = food_ticket_selftest_check(
        'حذف ردیف منبع پس از چاپ',
        !empty($config['cut_source_rows']) ? 'info' : 'ok',
        !empty($config['cut_source_rows'])
            ? 'فعال است: ردیف SOURCE_TABLE پس از ثبت حذف می‌شود (قابل بازگشت نیست).'
            : 'غیرفعال است: ردیف‌های منبع دست‌نخورده می‌مانند.',
        ''
    );
    $sections[] = $s;

    // ── ۵) چاپگر و مسیر چاپ ───────────────────────────────────────────
    $s = food_ticket_selftest_section('printer', 'چاپگر و مسیر چاپ');
    $mode = function_exists('food_ticket_normalize_printer_mode')
        ? food_ticket_normalize_printer_mode($config['printer_mode'] ?? 'tcp_raw')
        : (string) ($config['printer_mode'] ?? 'tcp_raw');
    $host = trim((string) ($config['printer_host'] ?? ''));
    $port = (int) ($config['printer_port'] ?? 9100);
    $share = trim((string) ($config['printer_share'] ?? ''));

    if ($mode === 'tcp_raw') {
        if ($host === '') {
            $s['checks'][] = food_ticket_selftest_check(
                'آدرس چاپگر شبکه',
                'fail',
                'حالت چاپ «شبکه (IP:9100)» است ولی IP چاپگر خالی است.',
                'در همین صفحه IP چاپگر را وارد و ذخیره کنید.'
            );
        } else {
            $s['checks'][] = food_ticket_selftest_check('آدرس چاپگر شبکه', 'ok', 'چاپگر: ' . $host . ':' . $port, '');
            $errNo = 0;
            $errStr = '';
            $sock = @fsockopen($host, $port > 0 ? $port : 9100, $errNo, $errStr, 3.0);
            if (is_resource($sock)) {
                fclose($sock);
                $s['checks'][] = food_ticket_selftest_check(
                    'اتصال TCP به چاپگر',
                    'ok',
                    'اتصال به ' . $host . ':' . ($port > 0 ? $port : 9100) . ' برقرار شد (هیچ بایتی ارسال نشد).',
                    ''
                );
            } else {
                $s['checks'][] = food_ticket_selftest_check(
                    'اتصال TCP به چاپگر',
                    'fail',
                    'به ' . $host . ':' . ($port > 0 ? $port : 9100) . ' وصل نشد (' . ($errStr !== '' ? $errStr : 'خطا ' . $errNo) . ').',
                    'روشن بودن چاپگر، کابل/شبکه و باز بودن پورت ۹۱۰۰ را بررسی کنید.'
                );
            }
        }
    } else {
        if ($share === '' && $host === '') {
            $s['checks'][] = food_ticket_selftest_check(
                'نام چاپگر ویندوز',
                'fail',
                'حالت چاپ «صف ویندوز» است ولی نام چاپگر تنظیم نشده.',
                'از فهرست چاپگرهای نصب‌شده یکی را انتخاب و ذخیره کنید.'
            );
        } else {
            $name = $share !== '' ? $share : $host;
            $isWindows = stripos(PHP_OS, 'WIN') === 0;
            $exists = false;
            if ($isWindows) {
                $out = [];
                $code = 0;
                @exec('powershell -NoProfile -Command "Get-Printer -Name ' . str_replace('\'', "''", $name) . ' | Select-Object -ExpandProperty Name" 2>&1', $out, $code);
                $exists = $code === 0 && trim(implode('', $out)) !== '';
            }
            $s['checks'][] = food_ticket_selftest_check(
                'چاپگر ویندوز',
                !$isWindows ? 'info' : ($exists ? 'ok' : 'fail'),
                !$isWindows
                    ? 'بررسی چاپگر ویندوز فقط روی سرور ویندوز معنا دارد (این سرور ' . PHP_OS . ' است).'
                    : ($exists ? 'چاپگر «' . $name . '» روی سرور نصب است.' : 'چاپگر «' . $name . '» در فهرست چاپگرهای ویندوز پیدا نشد.'),
                $exists ? '' : 'روی سرور ویندوز درایور چاپگر را نصب کنید یا به حالت IP:9100 بروید.'
            );
        }
    }

    // آزمون خشک مسیر رندر: همان تابعی که فیش واقعی را می‌سازد.
    if (!$dryPrint) {
        $s['checks'][] = food_ticket_selftest_check('آزمون خشک رندر فیش', 'skip', 'با تنظیمات غیرفعال شده است.', '');
    } elseif (!function_exists('food_ticket_render_from_template') && !function_exists('food_ticket_text')) {
        $s['checks'][] = food_ticket_selftest_check('آزمون خشک رندر فیش', 'warn', 'توابع رندر فیش بارگذاری نشده‌اند.', '');
    } else {
        try {
            $sample = [
                'full_name' => 'آزمون داخلی سیستم',
                'national_code' => '0000000000',
                'personnel_code' => 'TEST',
                'food_type' => 'چلوکباب کوبیده (آزمون)',
                'punch_date' => $now->format('Y-m-d'),
                'punch_time' => $now->format('H:i:s'),
                'event_type' => 'printed',
            ];
            $text = '';
            if (function_exists('food_ticket_render_from_template')) {
                $tpl = function_exists('food_ticket_template') ? food_ticket_template() : null;
                $text = (string) food_ticket_render_from_template($sample, $tpl);
            } elseif (function_exists('food_ticket_text')) {
                $text = (string) food_ticket_text($sample);
            }
            $bytes = strlen($text);
            if ($bytes > 40) {
                $s['checks'][] = food_ticket_selftest_check(
                    'آزمون خشک رندر فیش',
                    'ok',
                    'فیش نمونه ساخته شد (' . $bytes . ' بایت) — قالب و مسیر رندر سالم است. هیچ بایتی به چاپگر نرفت.',
                    ''
                );
            } else {
                $s['checks'][] = food_ticket_selftest_check(
                    'آزمون خشک رندر فیش',
                    'fail',
                    'فیش نمونه خالی یا ناقص ساخته شد (' . $bytes . ' بایت).',
                    'قالب فیش (storage/food_ticket_template.json) یا فایل‌های رندر را بررسی کنید.'
                );
            }
        } catch (Throwable $e) {
            $s['checks'][] = food_ticket_selftest_check('آزمون خشک رندر فیش', 'fail', 'رندر ناموفق: ' . mb_substr($e->getMessage(), 0, 200), '');
        }
    }

    // ── فونت و موتور رندر: چاپ باید همان چیزی باشد که در «پیش‌نمایش واقعی» دیده می‌شود ──
    // دلیل افزودن این بخش (گزارش کاربر پس از جابه‌جایی سرور): فونت قالب روی سرور جدید
    // نصب نبود و GD بی‌صدا به Tahoma می‌افتاد؛ فیش چاپ‌شده درشت و بی‌تناسب می‌شد،
    // در حالی که پیش‌نمایش طراحی سالم بود. اکنون جانشینی فونت این‌جا صریح گزارش می‌شود.
    if (!function_exists('imagettftext') || !function_exists('imagecreatetruecolor')) {
        $s['checks'][] = food_ticket_selftest_check(
            'افزونهٔ GD با FreeType',
            'fail',
            'تصویر فیش ساخته نمی‌شود؛ imagettftext در دسترس نیست.',
            'در php.ini خط extension=gd را فعال و سرویس وب/Worker را ری‌استارت کنید.'
        );
    } else {
        $s['checks'][] = food_ticket_selftest_check('افزونهٔ GD با FreeType', 'ok', 'رسم تصویر فیش (imagettftext) در دسترس است.', '');
    }

    if (!function_exists('food_ticket_tpl_print_network')) {
        $s['checks'][] = food_ticket_selftest_check(
            'موتور رندر قالب طراحی',
            'fail',
            'food-ticket-templates.php بارگذاری نشده است؛ چاپ شبکه به رندرر قدیمی (متن ساده، فونت/اندازهٔ ثابت) می‌افتد.',
            'فایل food-ticket-templates.php را در ریشهٔ برنامه بازگردانید (از بستهٔ به‌روزرسانی).'
        );
    } else {
        $s['checks'][] = food_ticket_selftest_check('موتور رندر قالب طراحی', 'ok', 'چاپ شبکه از همان قالب طراحی و پیش‌نمایش استفاده می‌کند.', '');
    }

    // حالت چاپ واقعی: «کاغذ» از کدام موتور می‌آید؟ (منبع اختلاف فونت کاغذ و پیش‌نمایش)
    $printMode = function_exists('food_ticket_normalize_printer_mode')
        ? (string) food_ticket_normalize_printer_mode((string) ($config['printer_mode'] ?? 'tcp_raw'))
        : (string) ($config['printer_mode'] ?? 'tcp_raw');
    $printModeLabel = $printMode === 'tcp_raw'
        ? 'چاپگر شبکه (TCP/RAW): تصویر GD همان بایت‌هایی است که به چاپگر می‌رود، پس فونت کاغذ باید دقیقاً فونت پیش‌نمایش باشد.'
        : 'صف ویندوز (GDI+): از r6 فونت‌های storage/fonts و assets/fonts به‌صورت خصوصی داخل اسکریپت بارگذاری می‌شوند (PrivateFontCollection) و نیازی به نصب فونت در ویندوز نیست.';
    $s['checks'][] = food_ticket_selftest_check(
        'حالت چاپ و منبع تصویر کاغذ',
        'ok',
        'حالت: ' . $printMode . ' — ' . $printModeLabel,
        ''
    );

    // فونت‌های قابل بارگذاری برای هر دو موتور
    $winFontFiles = function_exists('food_ticket_tpl_windows_font_files') ? food_ticket_tpl_windows_font_files() : [];
    $s['checks'][] = food_ticket_selftest_check(
        'فونت‌های قابل استفاده در چاپ',
        $winFontFiles ? 'ok' : 'fail',
        $winFontFiles
            ? count($winFontFiles) . ' فایل TTF/OTF: ' . implode(' · ', array_map('basename', array_slice($winFontFiles, 0, 6)))
            : 'هیچ فایل TTF/OTF در assets/fonts یا storage/fonts نیست؛ چاپ به فونت ویندوز (احتمالاً Tahoma) می‌افتد.',
        $winFontFiles ? '' : 'فایل‌های assets/fonts/Vazirmatn-Regular.ttf و Vazirmatn-Bold.ttf را از بستهٔ به‌روزرسانی بازگردانید.'
    );

    // آخرین تصویر ارسالی به چاپگر (همان بایت‌های raster، مستقل از پیش‌نمایش طراحی)
    $lastPrintFile = APP_ROOT . '/storage/food_ticket_prints/LAST_PRINT.txt';
    if (is_file($lastPrintFile)) {
        $lastLine = trim((string) @file_get_contents($lastPrintFile));
        $lastPath = trim((string) strtok($lastLine, ' '));
        if ($lastPath !== '' && is_file($lastPath)) {
            $s['checks'][] = food_ticket_selftest_check(
                'آخرین تصویر ارسالی به چاپگر',
                'ok',
                basename($lastPath) . ' — ' . food_ticket_selftest_age_label(max(0, time() - (int) @filemtime($lastPath))) . ' پیش · '
                    . number_format((int) @filesize($lastPath)) . ' بایت. اگر این تصویر فونت درست دارد ولی کاغذ نه، ایراد از چاپگر/درایور است نه رندر فیش.',
                ''
            );
        } else {
            $s['checks'][] = food_ticket_selftest_check('آخرین تصویر ارسالی به چاپگر', 'warn', 'فایل ثبت‌شده در LAST_PRINT.txt پیدا نشد.', 'پوشهٔ storage/food_ticket_prints را بررسی کنید.');
        }
    }

    $netCfg = function_exists('food_ticket_tpl_net_cfg') ? food_ticket_tpl_net_cfg() : [];
    if ($netCfg) {
        $dpm = (float) ($netCfg['dots_per_mm'] ?? 8.0);
        $head = function_exists('food_ticket_tpl_head_dots') ? food_ticket_tpl_head_dots(80.0, $netCfg) : 0;
        $s['checks'][] = food_ticket_selftest_check(
            'تراکم و عرض سرِ چاپ',
            'ok',
            sprintf('%.1f نقطه بر میلی‌متر · عرض سرِ چاپ ۸۰ میلی‌متری: %d نقطه (%d میلی‌متر).', $dpm, $head, (int) round($head / max(0.1, $dpm))),
            ''
        );
        $legacyFontFile = trim((string) ($netCfg['font_file'] ?? ''));
        if ($legacyFontFile !== '' && !is_file($legacyFontFile)) {
            $s['checks'][] = food_ticket_selftest_check(
                'فایل فونت دستی چاپ',
                'warn',
                'مسیر فونت تنظیم‌شده وجود ندارد: ' . $legacyFontFile,
                'مسیر را در storage/food_ticket_netprint.json (کلید font_file) اصلاح کنید یا خالی بگذارید تا فونت همراه سامانه استفاده شود.'
            );
        }
    }

    if (function_exists('food_ticket_tpl_active') && function_exists('food_ticket_tpl_find_font')) {
        try {
            $activeTemplate = food_ticket_tpl_active();
            $families = [];
            foreach ((array) ($activeTemplate['template']['elements'] ?? []) as $element) {
                if (!is_array($element) || empty($element['enabled'])) {
                    continue;
                }
                $familyName = trim((string) ($element['font_family'] ?? ''));
                if ($familyName !== '') {
                    $families[$familyName] = true;
                }
            }
            if (!$families) {
                $families['Vazirmatn'] = true;
            }
            if (function_exists('food_ticket_tpl_font_substitutions')) {
                food_ticket_tpl_font_substitutions([]);
            }
            $fontLines = [];
            $substituted = [];
            foreach (array_keys($families) as $familyName) {
                $familyName = (string) $familyName;
                try {
                    $resolvedFont = food_ticket_tpl_find_font($familyName, false);
                } catch (Throwable $fontError) {
                    $fontLines[] = $familyName . ' → پیدا نشد';
                    $substituted[] = $familyName;
                    continue;
                }
                $fontLines[] = $familyName . ' → ' . $resolvedFont[2] . ' [' . basename($resolvedFont[0]) . ']' . (!empty($resolvedFont[1]) ? ' +bold' : '');
                if (strcasecmp($familyName, (string) $resolvedFont[2]) !== 0) {
                    $substituted[] = $familyName . ' → ' . $resolvedFont[2];
                }
            }
            $s['checks'][] = food_ticket_selftest_check(
                'قالب فعال چاپ',
                'ok',
                'قالب #' . (int) ($activeTemplate['id'] ?? 0) . ' «' . (string) ($activeTemplate['name'] ?? '') . '»',
                ''
            );
            $s['checks'][] = food_ticket_selftest_check(
                'فونت‌های چاپ قالب',
                $substituted ? 'warn' : 'ok',
                implode(' · ', $fontLines),
                $substituted
                    ? ('این فونت‌ها روی سرور نصب نیستند و با فونت همراه سامانه جانشین شدند: ' . implode('، ', $substituted)
                        . '. اگر ظاهر دقیق همان فونت قبلی را می‌خواهید، فایل TTF آن را در storage/fonts کپی کنید یا در طراحی فونت را Vazirmatn بگذارید.')
                    : ''
            );
        } catch (Throwable $fontCheckError) {
            $s['checks'][] = food_ticket_selftest_check(
                'فونت‌های چاپ قالب',
                'warn',
                'بررسی فونت قالب انجام نشد: ' . mb_substr($fontCheckError->getMessage(), 0, 160),
                ''
            );
        }
    }

    // توان نوشتن در پوشهٔ آرشیو چاپ
    $printDir = APP_ROOT . '/storage/food_ticket_prints';
    $s['checks'][] = food_ticket_selftest_check(
        'قابل‌نوشتن بودن پوشهٔ آرشیو چاپ',
        is_dir($printDir) ? (is_writable($printDir) ? 'ok' : 'fail') : 'warn',
        is_dir($printDir)
            ? (is_writable($printDir) ? 'پوشهٔ storage/food_ticket_prints قابل نوشتن است.' : 'پوشهٔ آرشیو چاپ قابل نوشتن نیست؛ چاپ ویندوز شکست می‌خورد.')
            : 'پوشهٔ storage/food_ticket_prints هنوز ساخته نشده (اولین چاپ می‌سازد).',
        ''
    );
    $sections[] = $s;

    // ── ۶) زمان‌بند و مدیریت سامانه ────────────────────────────────────
    $s = food_ticket_selftest_section('management', 'مدیریت سامانه — زمان‌بند، لاگ و مجوز');
    $cronScripts = [
        'cron/food_ticket_worker.php' => 'Worker چاپ فیش',
        'cron/food_ticket_worker_status.php' => 'گزارش وضعیت Worker',
    ];
    foreach ($cronScripts as $rel => $label) {
        $p = APP_ROOT . '/' . $rel;
        if (is_file($p)) {
            $s['checks'][] = food_ticket_selftest_check($label, 'ok', $rel . ' موجود است.', '');
        }
    }

    // زمان‌بند ویندوز: وجود تسک
    //
    // درس این بخش (گزارش کاربر پس از جابه‌جایی سرور): نصب‌کنندهٔ رسمی تسک را با نام
    // «FoodTicket-Worker» می‌سازد، اما این آزمون نام «food-ticket-worker» را می‌پرسید؛
    // پس حتی وقتی Worker سالم نصب شده بود، هشدار «تسک پیدا نشد» نمایش داده می‌شد.
    // اکنون نام رسمی + نام‌های قدیمی جست‌وجو می‌شوند و اگر هیچ‌کدام نبود، تسک‌های
    // مشابه (food/ticket/worker) فهرست می‌شوند تا کاربر تسک خودش را ببیند.
    if (stripos(PHP_OS, 'WIN') === 0) {
        $canonical = ['FoodTicket-Worker', 'Food Ticket PHP Worker'];
        // نام قدیمی که به‌صورت base64 در نصب‌کننده‌ها نگه داشته شده است
        $legacyEncoded = (string) base64_decode('VU5JUy1Gb29kVGlja2V0LVdvcmtlcg==');
        if ($legacyEncoded !== '') {
            $canonical[] = $legacyEncoded;
        }

        // ۱) پرس‌وجوی مستقیم نام‌های شناخته‌شده (کم‌هزینه و مستقل از دسترسی به فهرست کامل)
        $matched = '';
        foreach ($canonical as $want) {
            $probeOut = [];
            $probeCode = 0;
            @exec('schtasks /Query /TN "' . str_replace('"', '', $want) . '" /FO LIST 2>&1', $probeOut, $probeCode);
            if ($probeCode === 0) {
                $matched = $want;
                break;
            }
        }

        // ۲) اگر هیچ‌کدام نبود، فهرست تسک‌ها برای پیدا کردن نام واقعی و تسک‌های مشابه
        $taskNames = [];
        $listOut = [];
        $listCode = 0;
        @exec('schtasks /Query /FO CSV /NH 2>&1', $listOut, $listCode);
        foreach ($listOut as $line) {
            $line = trim((string) $line);
            if ($line === '' || stripos($line, 'INFO:') === 0) {
                continue;
            }
            if (preg_match('/^"([^"]+)"/', $line, $m) === 1) {
                $taskNames[] = (string) $m[1];
                continue;
            }
            $parts = explode(',', $line);
            if ($parts) {
                $taskNames[] = trim((string) $parts[0], " \t\"");
            }
        }
        $taskNames = array_values(array_unique(array_filter(array_map('strval', $taskNames))));
        if ($matched === '') {
            foreach ($taskNames as $taskName) {
                $bare = ltrim((string) $taskName, '\\');
                foreach ($canonical as $want) {
                    if ($bare !== '' && strcasecmp($bare, $want) === 0) {
                        $matched = $bare;
                        break 2;
                    }
                }
            }
        }

        $similar = [];
        if ($matched === '') {
            foreach ($taskNames as $taskName) {
                if (preg_match('/food|ticket|ticket[-_ ]?worker|fish|فیش/iu', $taskName) === 1) {
                    $similar[] = $taskName;
                }
            }
        }

        if ($matched !== '') {
            $s['checks'][] = food_ticket_selftest_check(
                'زمان‌بند ویندوز (Task Scheduler)',
                'ok',
                'تسک «' . $matched . '» در Task Scheduler ثبت شده است.',
                ''
            );
        } elseif ($similar) {
            $s['checks'][] = food_ticket_selftest_check(
                'زمان‌بند ویندوز (Task Scheduler)',
                'warn',
                'تسک با نام رسمی «FoodTicket-Worker» پیدا نشد؛ اما این تسک‌های مشابه نصب هستند: ' . implode(' ، ', array_slice($similar, 0, 6)),
                'اگر Worker با یکی از این نام‌ها اجرا می‌شود، همین‌طور بمانید. برای نام استاندارد، install-food-worker-SERVICE.bat را با دسترسی Administrator اجرا کنید.'
            );
        } else {
            $listText = strtolower(implode(' ', $listOut));
            $accessDenied = $listCode !== 0
                && (str_contains($listText, 'access is denied') || str_contains($listText, 'دسترسی') || str_contains($listText, 'zugriff'));
            $s['checks'][] = food_ticket_selftest_check(
                'زمان‌بند ویندوز (Task Scheduler)',
                $accessDenied ? 'info' : 'warn',
                $accessDenied
                    ? 'حساب اجرای وب‌سایت اجازهٔ خواندن فهرست Task Scheduler را ندارد؛ در این حالت «پیدا نشد» به معنی «نصب نشده» نیست.'
                    : 'هیچ تسکی برای Worker پیدا نشد (نام‌های بررسی‌شده: FoodTicket-Worker و نام‌های قدیمی).',
                'روی سرور با دسترسی Administrator دستور schtasks /Query /TN "FoodTicket-Worker" /V را اجرا کنید؛ برای نصب/ترمیم، install-food-worker-SERVICE.bat و سپس status-food-worker-SERVICE.bat را ببینید.'
            );
        }

        // فایل اجرایی Worker و مسیر PHP هم بررسی می‌شود تا علت «تسک هست ولی چاپ نمی‌کند» روشن شود.
        foreach (['cron/food_ticket_worker.php' => 'اسکریپت Worker', 'run-food-worker-service.cmd' => 'فایل راه‌انداز Worker'] as $relFile => $relLabel) {
            $absFile = APP_ROOT . '/' . $relFile;
            $s['checks'][] = food_ticket_selftest_check(
                $relLabel,
                is_file($absFile) ? 'ok' : 'fail',
                is_file($absFile) ? $relFile . ' موجود است.' : $relFile . ' پیدا نشد؛ تسک زمان‌بند نمی‌تواند Worker را اجرا کند.',
                is_file($absFile) ? '' : 'فایل را از بستهٔ کامل/به‌روزرسانی در ریشهٔ برنامه بازگردانید.'
            );
        }
    } else {
        $s['checks'][] = food_ticket_selftest_check(
            'زمان‌بند ویندوز (Task Scheduler)',
            'info',
            'این سرور ویندوز نیست (' . PHP_OS . ')؛ بررسی زمان‌بند انجام نشد.',
            ''
        );
    }

    // مجوز پوشه‌های حساس
    foreach (['storage', 'storage/food_ticket_logs'] as $rel) {
        $p = APP_ROOT . '/' . $rel;
        if (!is_dir($p)) {
            continue;
        }
        $writable = is_writable($p);
        $s['checks'][] = food_ticket_selftest_check(
            'دسترسی نوشتن: ' . $rel,
            $writable ? 'ok' : 'fail',
            $writable ? 'قابل نوشتن است.' : 'قابل نوشتن نیست؛ Worker نمی‌تواند heartbeat/لاگ بنویسد.',
            $writable ? '' : 'مجوز نوشتن کاربر سرویس وب و کاربر Worker را روی این پوشه بدهید.'
        );
    }

    // لاگ‌های اخیر با خطا
    try {
        $logDir = APP_ROOT . '/storage/food_ticket_logs';
        $recentErrors = 0;
        if (is_dir($logDir)) {
            $files = glob($logDir . '/*.log') ?: [];
            usort($files, static fn (string $a, string $b): int => (int) @filemtime($b) <=> (int) @filemtime($a));
            foreach (array_slice($files, 0, 3) as $f) {
                $tail = (string) @file_get_contents($f, false, null, 0, 262144);
                $recentErrors += preg_match_all('/\b(Fatal|Uncaught|SQLSTATE|Exception)\b/i', $tail);
            }
            $s['checks'][] = food_ticket_selftest_check(
                'خطاهای اخیر در لاگ‌ها',
                $recentErrors > 0 ? 'warn' : 'ok',
                $recentErrors > 0
                    ? $recentErrors . ' نشانهٔ خطا در سه لاگ آخر پیدا شد.'
                    : 'در سه لاگ آخر خطای جدی پیدا نشد.',
                $recentErrors > 0 ? 'متن خطا را در storage/food_ticket_logs ببینید.' : ''
            );
        }
    } catch (Throwable) {
    }

    // مجوز کاربر جاری
    $viewAllowed = !function_exists('user_can') || user_can($GLOBALS['user'] ?? [], 'food.db');
    $s['checks'][] = food_ticket_selftest_check(
        'مجوز مشاهدهٔ این بخش',
        'info',
        $viewAllowed ? 'کاربر جاری اجازهٔ «اتصال پایگاه‌ها» دارد.' : 'کاربر جاری اجازهٔ «اتصال پایگاه‌ها» را ندارد.',
        ''
    );
    $sections[] = $s;

    // ── ۷) آمادگی بازهٔ کاری بعدی ──────────────────────────────────────
    $s = food_ticket_selftest_section('readiness', 'آمادگی بازهٔ کاری بعدی');
    if (function_exists('food_ticket_window_state')) {
        $baseDay = $now->setTime(0, 0);
        $probes = [];
        for ($d = 0; $d <= 7; $d++) {
            $day = $baseDay->modify('+' . $d . ' day');
            try {
                $ws = food_ticket_window_state($config, $day->setTime(11, 0));
                $enabled = (bool) ($ws['enabled'] ?? false);
                $open = (bool) ($ws['open'] ?? false);
                $probes[] = [
                    'date' => $day->format('Y-m-d'),
                    'dow' => $day->format('D'),
                    'enabled' => $enabled,
                    'open' => $open,
                    'reason' => (string) ($ws['reason'] ?? ''),
                ];
            } catch (Throwable) {
            }
        }
        $nextOpen = null;
        foreach ($probes as $p) {
            if ($p['open']) {
                $nextOpen = $p;
                break;
            }
        }
        if ($nextOpen !== null) {
            $s['checks'][] = food_ticket_selftest_check(
                'روز کاری بعدی با پنجرهٔ باز',
                'ok',
                'اولین روز باز در ساعت ۱۱:۰۰: ' . $nextOpen['date'] . ' (' . $nextOpen['dow'] . ')',
                ''
            );
        } else {
            $s['checks'][] = food_ticket_selftest_check(
                'روز کاری بعدی با پنجرهٔ باز',
                'fail',
                'در ۷ روز آینده هیچ روزی ساعت ۱۱:۰۰ باز نیست — یعنی یک هفتهٔ کامل چاپ تعطیل است.',
                'تنظیمات روزهای هفته (window_days) و تعطیلات را بررسی کنید.'
            );
        }
        $holidayProbes = array_values(array_filter($probes, static fn (array $p): bool => $p['enabled'] && !$p['open']));
        if ($holidayProbes !== []) {
            $labels = array_map(static fn (array $p): string => $p['date'] . '(' . $p['dow'] . ')', array_slice($holidayProbes, 0, 4));
            $s['checks'][] = food_ticket_selftest_check(
                'روزهای بسته در ۷ روز آینده',
                'info',
                'این روزها ساعت ۱۱ بسته‌اند: ' . implode('، ', $labels),
                ''
            );
        }
    } else {
        $s['checks'][] = food_ticket_selftest_check('پیش‌بینی روزهای آینده', 'skip', 'ماژول پنجرهٔ کاری بارگذاری نشده.', '');
    }
    $sections[] = $s;

    // ── جمع‌بندی ──────────────────────────────────────────────────────
    $counts = ['ok' => 0, 'warn' => 0, 'fail' => 0, 'info' => 0, 'skip' => 0];
    foreach ($sections as $section) {
        foreach ($section['checks'] as $check) {
            $st = (string) ($check['status'] ?? 'info');
            $counts[$st] = ($counts[$st] ?? 0) + 1;
        }
    }
    if ($counts['fail'] > 0) {
        $level = 'fail';
        $headline = $counts['fail'] . ' ایراد مسدودکننده — چاپ کار نمی‌کند.';
    } elseif ($counts['warn'] > 0) {
        $level = 'warn';
        $headline = 'کار می‌کند ولی ' . $counts['warn'] . ' هشدار دارد.';
    } else {
        $level = 'ok';
        $headline = 'همهٔ بررسی‌ها سالم است.';
    }

    return [
        'sections' => $sections,
        'verdict' => ['level' => $level, 'headline' => $headline, 'counts' => $counts],
        'generated_at' => $now->format('Y-m-d H:i:s'),
        'elapsed_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        'source' => $source,
        'window' => ['enabled' => $windowEnabledNow, 'open' => $windowOpenNow],
        'queue_due' => $queueDue,
    ];
}

/**
 * ساخت یک بخش خالی.
 *
 * @return array{key: string, title: string, checks: array<int,array>}
 */
function food_ticket_selftest_section(string $key, string $title): array
{
    return ['key' => $key, 'title' => $title, 'checks' => []];
}

/**
 * ساخت یک بررسی.
 *
 * @param string $status ok | warn | fail | info | skip
 * @return array{name: string, status: string, message: string, fix: string}
 */
function food_ticket_selftest_check(string $name, string $status, string $message, string $fix = ''): array
{
    if (!in_array($status, ['ok', 'warn', 'fail', 'info', 'skip'], true)) {
        $status = 'info';
    }
    return ['name' => $name, 'status' => $status, 'message' => $message, 'fix' => $fix];
}

/**
 * برچسب فارسی سن.
 */
function food_ticket_selftest_age_label(int $seconds): string
{
    if ($seconds < 90) {
        return $seconds . ' ثانیه';
    }
    if ($seconds < 5400) {
        return (int) round($seconds / 60) . ' دقیقه';
    }
    if ($seconds < 172800) {
        return (string) round($seconds / 3600, 1) . ' ساعت';
    }
    return (int) round($seconds / 86400) . ' روز';
}

/**
 * آیا فایل قفل واقعاً در اختیار یک فرآیند زنده است؟
 *
 * چرا لازم شد (گزارش کاربر روی سرور ۲): آزمون سلامت قدمت فایل
 * storage/food-worker-process.lock را ملاک می‌گرفت و بعد از ۱۰ دقیقه هشدار
 * «قفل کهنه مانده، فایل را حذف کنید» می‌داد، در حالی که Worker همان لحظه
 * مشغول چاپ فیش بود. قفل با flock گرفته می‌شود و تا زنده‌بودن فرآیند معتبر است؛
 * mtime فایل هیچ معنایی دربارهٔ کهنه‌بودن ندارد. پس به‌جای حدس، همان قفل
 * را غیرمسدودکننده امتحان می‌کنیم:
 *   true  = قفل در اختیار فرآیند دیگری است (Worker زنده)
 *   false = قفل آزاد است (فایل باقی‌مانده) → این‌جا قدمت معنا پیدا می‌کند
 *   null  = فایل باز نشد (مجوز/نبود فایل)
 *
 * نکته: قفل بلافاصله آزاد می‌شود تا آزمون هیچ اثری روی Worker نگذارد.
 */
function food_ticket_selftest_lock_is_held(string $path): ?bool
{
    if (!is_file($path) || !function_exists('flock')) {
        return null;
    }
    $handle = @fopen($path, 'c');
    if ($handle === false) {
        return null;
    }
    $held = !@flock($handle, LOCK_EX | LOCK_NB);
    if (!$held) {
        @flock($handle, LOCK_UN);
    }
    @fclose($handle);
    return $held;
}

/**
 * متن خوانا (برای کپی/دانلود گزارش از پنل و خروجی CLI).
 */
function food_ticket_selftest_text(array $result): string
{
    $labels = ['ok' => '[OK]', 'warn' => '[WARN]', 'fail' => '[FAIL]', 'info' => '[i]', 'skip' => '[--]'];
    $lines = [];
    $lines[] = 'آزمون جامع Worker / چاپ / مدیریت سامانه';
    $lines[] = 'زمان اجرا: ' . (string) ($result['generated_at'] ?? '') . ' | مدت: ' . (int) ($result['elapsed_ms'] ?? 0) . 'ms';
    $lines[] = str_repeat('=', 66);
    foreach ((array) ($result['sections'] ?? []) as $i => $section) {
        $lines[] = '';
        $lines[] = (string) ($i + 1) . ') ' . (string) ($section['title'] ?? '');
        foreach ((array) ($section['checks'] ?? []) as $check) {
            $st = (string) ($check['status'] ?? 'info');
            $lines[] = '  ' . str_pad($labels[$st] ?? '[i]', 7) . ' ' . (string) ($check['name'] ?? '') . ': ' . (string) ($check['message'] ?? '');
            if (($check['fix'] ?? '') !== '') {
                $lines[] = '          ↳ ' . (string) $check['fix'];
            }
        }
    }
    $lines[] = '';
    $lines[] = str_repeat('=', 66);
    $c = (array) ($result['verdict']['counts'] ?? []);
    $lines[] = 'حکم: ' . (string) ($result['verdict']['headline'] ?? '');
    $lines[] = 'OK=' . (int) ($c['ok'] ?? 0)
        . ' | WARN=' . (int) ($c['warn'] ?? 0)
        . ' | FAIL=' . (int) ($c['fail'] ?? 0)
        . ' | INFO=' . (int) ($c['info'] ?? 0)
        . ' | SKIP=' . (int) ($c['skip'] ?? 0);
    return implode(PHP_EOL, $lines);
}

} // function_exists guard
