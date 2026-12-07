<?php
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

/**
 * Shared Persian labels, formatting helpers, allowlisted settings access,
 * and formula-injection-safe CSV export utilities for the Fleet module.
 */

function fleet_uuid_pattern(): string
{
    return '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';
}

function fleet_is_valid_uuid(string $value): bool
{
    return preg_match(fleet_uuid_pattern(), trim($value)) === 1;
}

function fleet_normalize_uuid(string $value): string
{
    return strtolower(trim($value));
}

function fleet_label_status(string $status): string
{
    return match ($status) {
        'submitted' => 'ثبت‌شده (در انتظار)',
        'approved' => 'تأییدشده',
        'assigned' => 'تخصیص‌یافته',
        'in_progress' => 'در حال انجام',
        'started' => 'شروع‌شده',
        'completed' => 'تکمیل‌شده',
        'cancelled' => 'لغوشده',
        'rejected' => 'ردشده',
        'planning' => 'در حال پیشنهاد',
        'planned' => 'برنامه‌ریزی‌شده',
        'pending' => 'در انتظار بررسی',
        'accepted' => 'پذیرفته‌شده',
        'confirmed' => 'قطعی‌شده',
        'active' => 'فعال',
        'inactive' => 'غیرفعال',
        'maintenance' => 'در تعمیرات',
        'boarded' => 'سوارشده',
        'alighted' => 'پیاده‌شده',
        'no_show' => 'عدم حضور (غایب)',
        'skipped' => 'ردشده / غایب',
        'reassigned' => 'جایگزین‌شده (سابقه)',
        'present' => 'حاضر',
        'absent' => 'غایب',
        'available' => 'آماده مأموریت',
        'on_mission', 'mission' => 'در مأموریت',
        'executive_service' => 'در سرویس مدیران',
        'superseded' => 'منسوخ / جایگزین‌شده',
        'detached' => 'جداشده (بازگشت به صف)',
        'proposed' => 'پیشنهادشده',
        'manual_address' => 'نشانی دستی',
        default => $status,
    };
}

function fleet_status_pill_class(string $status): string
{
    return match ($status) {
        'cancelled', 'rejected', 'absent', 'no_show', 'inactive' => 'bad',
        'pending', 'planning', 'submitted', 'maintenance', 'reassigned', 'skipped', 'superseded', 'detached', 'proposed' => 'warn',
        'on_mission', 'mission', 'executive_service', 'in_progress', 'started' => 'info',
        default => '',
    };
}

function fleet_label_urgency(string $urgency): string
{
    return match ($urgency) {
        'normal' => 'عادی',
        'urgent' => 'فوری',
        'critical' => 'بحرانی',
        default => $urgency,
    };
}

function fleet_label_stop_type(string $type): string
{
    return match ($type) {
        'pickup' => 'مبدأ / سوارکردن',
        'dropoff' => 'مقصد / پیاده‌کردن',
        'waypoint' => 'توقف میانی',
        default => $type,
    };
}

function fleet_label_destination_type(string $type): string
{
    return match ($type) {
        'office' => 'اداری / سازمانی',
        'city' => 'شهری',
        'restricted' => 'محدود',
        'other' => 'سایر',
        default => $type,
    };
}

function fleet_label_reservation_type(string $type): string
{
    return match ($type) {
        'mission' => 'مأموریت',
        'executive_service' => 'سرویس مدیران',
        'unavailable' => 'عدم دسترسی دستی',
        'manual' => 'رزرو دستی',
        'maintenance' => 'تعمیرات',
        default => $type,
    };
}

function fleet_label_rejection(string $code): string
{
    if (str_starts_with($code, 'restricted_destination:')) {
        $id = substr($code, strlen('restricted_destination:'));
        return 'فاقد مجوز مقصد محدود (#' . $id . ')';
    }
    return match ($code) {
        'capacity' => 'ظرفیت خودرو کافی نیست',
        'not_present_today' => 'حضور امروز راننده ثبت نشده',
        'driver_reserved' => 'تداخل رزرو راننده',
        'vehicle_reserved' => 'تداخل رزرو خودرو',
        'route_point_unresolved_or_unregistered' => 'نقطه مکانی ثبت یا تأیید نشده',
        'route_feasibility_unverified' => 'سرویس مسیریابی در دسترس نیست (حالت سخت‌گیرانه)',
        'route_duration_exceeds_window' => 'مدت رانندگی بیش از پنجره زمانی مأموریت است',
        default => $code,
    };
}

function fleet_label_route_status(string $status): string
{
    return match ($status) {
        'ok' => 'محاسبه‌شده با Valhalla',
        'not_configured' => 'ظرفیت‌محور (سرویس نقشه خاموش)',
        'unavailable' => 'ظرفیت‌محور (سرویس نقشه موقتاً خارج از دسترس)',
        'unresolved' => 'نقطه مکانی نامعتبر',
        default => $status,
    };
}

function fleet_format_distance(?int $meters): string
{
    if ($meters === null || $meters < 0) return '—';
    if ($meters < 1000) return $meters . ' متر';
    return number_format($meters / 1000, 1) . ' کیلومتر';
}

function fleet_format_duration(?int $seconds): string
{
    if ($seconds === null || $seconds < 0) return '—';
    $minutes = (int) round($seconds / 60);
    if ($minutes < 60) return max(1, $minutes) . ' دقیقه';
    $hours = intdiv($minutes, 60);
    $rem = $minutes % 60;
    return $rem > 0 ? ($hours . ' ساعت و ' . $rem . ' دقیقه') : ($hours . ' ساعت');
}

function fleet_label_event_code(string $code): string
{
    return match ($code) {
        'request_submitted' => 'ثبت درخواست',
        'request_updated' => 'ویرایش درخواست',
        'request_assigned' => 'تخصیص مأموریت',
        'request_started' => 'شروع مأموریت',
        'request_completed' => 'اتمام درخواست',
        'request_cancelled' => 'لغو درخواست',
        'assignment_driver_replaced' => 'جایگزینی راننده و خودرو',
        'driver_issue', 'driver_issue_reported' => 'گزارش مشکل/تأخیر راننده',
        'mission_cancelled', 'mission_cancelled_returned_to_queue' => 'لغو مأموریت و بازگشت به صف',
        'candidate_rejected' => 'رد پیشنهاد تخصیص',
        'waypoint_completed' => 'تکمیل توقف میانی',
        'passenger_boarded' => 'سوارشدن مسافر',
        'passenger_alighted' => 'پیاده‌شدن مسافر',
        'transfer_created' => 'ثبت درخواست تحویل مسافر',
        'transfer_confirmed' => 'تأیید نهایی تحویل مسافر',
        'transfer_cancelled' => 'لغو تحویل معلق',
        default => $code,
    };
}

function fleet_csv_cell(mixed $value): string
{
    $text = str_replace(["\r\n", "\r", "\n"], ' ', (string) ($value ?? ''));
    if ($text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t"], true)) {
        $text = "'" . $text;
    }
    return $text;
}

function fleet_send_csv(string $filename, array $headers, array $rows): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) ?: 'fleet-report.csv';
    http_response_code(200);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $safeName . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('X-Content-Type-Options: nosniff');
    $out = fopen('php://output', 'wb');
    if ($out === false) {
        exit(1);
    }
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_map('fleet_csv_cell', $headers));
    foreach ($rows as $row) {
        fputcsv($out, array_map('fleet_csv_cell', array_values($row)));
    }
    fclose($out);
    exit;
}

function fleet_setting_get(string $key, mixed $default = null): mixed
{
    $allowed = ['strict_routing', 'default_trip_minutes'];
    if (!in_array($key, $allowed, true)) return $default;
    try {
        $q = db()->prepare('SELECT setting_value, value_type FROM fleet_settings WHERE setting_key = ? LIMIT 1');
        $q->execute([$key]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) return $default;
        return match ((string) $row['value_type']) {
            'bool' => in_array(strtolower((string) $row['setting_value']), ['1', 'true', 'yes'], true),
            'int' => (int) $row['setting_value'],
            'float' => (float) $row['setting_value'],
            default => (string) $row['setting_value'],
        };
    } catch (Throwable) {
        return $default;
    }
}

function fleet_is_strict_routing(): bool
{
    $stored = fleet_setting_get('strict_routing', null);
    if (is_bool($stored)) return $stored;
    if (function_exists('fleet_geo_strict_routing')) return fleet_geo_strict_routing();
    return (bool) cfg('fleet_geo.strict_routing', false);
}

function fleet_default_trip_minutes(): int
{
    $stored = fleet_setting_get('default_trip_minutes', null);
    $minutes = is_int($stored) ? $stored : 120;
    return max(15, min(1440, $minutes));
}

function fleet_normalize_digits(string $value): string
{
    return strtr($value, [
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
    ]);
}

/**
 * Parses either a Gregorian date (YYYY-MM-DD) or a Jalali date (1405/09/15 or 1405-09-15,
 * with ASCII, Persian, or Arabic-Indic digits) and returns canonical Gregorian YYYY-MM-DD.
 */
function fleet_date_input(string $value): ?string
{
    $norm = trim(fleet_normalize_digits($value));
    if ($norm === '') {
        return null;
    }
    $slash = str_replace('-', '/', $norm);
    if (!preg_match('/^(\d{4})\/(\d{1,2})\/(\d{1,2})$/', $slash, $m)) {
        return null;
    }
    $year = (int) $m[1];
    $month = (int) $m[2];
    $day = (int) $m[3];
    if ($year >= 1300 && $year <= 1599 && function_exists('jalali_input_to_gregorian')) {
        $g = jalali_input_to_gregorian($slash, false);
        return $g !== null ? substr($g, 0, 10) : null;
    }
    if ($year >= 1900 && $year <= 2200 && checkdate($month, $day, $year)) {
        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }
    return null;
}

function fleet_fmt_dt(?string $value, bool $withTime = true): string
{
    $raw = trim((string) ($value ?? ''));
    if ($raw === '' || str_starts_with($raw, '0000-00-00')) {
        return '—';
    }
    if (function_exists('jalali_date')) {
        $formatted = jalali_date($raw, $withTime);
        if ($formatted !== '') {
            return $formatted;
        }
    }
    $ts = strtotime($raw);
    if ($ts === false) {
        return $raw;
    }
    return $withTime ? date('Y-m-d H:i', $ts) : date('Y-m-d', $ts);
}

function fleet_fmt_date(?string $value): string
{
    return fleet_fmt_dt($value, false);
}

/**
 * Formats a MySQL DATE/DATETIME (or Jalali string) as ASCII Jalali for form input values.
 */
function fleet_jalali_input_value(?string $value, bool $withTime = false): string
{
    $raw = trim((string) ($value ?? ''));
    if ($raw === '' || str_starts_with($raw, '0000-00-00')) {
        return '';
    }
    $formatted = fleet_fmt_dt($raw, $withTime);
    return $formatted === '—' ? '' : fleet_normalize_digits($formatted);
}

/**
 * Renders a CSP-safe Jalali datetime input auto-enhanced by assets/fleet.js into a
 * paired Jalali calendar picker + HH:MM time selector. Accepts both Jalali and ISO
 * Gregorian values server-side via fleet_datetime().
 */
function fleet_dt_picker_html(string $name, ?string $defaultMysqlDt = null, bool $required = false, string $id = '', string $extraClass = ''): string
{
    $val = fleet_jalali_input_value($defaultMysqlDt, true);
    $attrs = 'type="text" name="' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '"'
        . ' value="' . htmlspecialchars($val, ENT_QUOTES, 'UTF-8') . '"'
        . ' data-fleet-dt="1"'
        . ' autocomplete="off"'
        . ' dir="ltr"'
        . ' placeholder="1405/09/15 08:30"';
    if ($id !== '') {
        $attrs .= ' id="' . htmlspecialchars($id, ENT_QUOTES, 'UTF-8') . '"';
    }
    if ($extraClass !== '') {
        $attrs .= ' class="' . htmlspecialchars($extraClass, ENT_QUOTES, 'UTF-8') . '"';
    }
    if ($required) {
        $attrs .= ' required';
    }
    return '<input ' . $attrs . '>';
}
