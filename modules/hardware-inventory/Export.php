<?php
declare(strict_types=1);

/**
 * Excel export owned by the Hardware Inventory module.
 *
 * The ticket system's excel_download() lives inside index.php and relies on
 * activity-log helpers defined there, so the module cannot use it from its own
 * page (hardware-inventory.php). This helper only needs xlsx-writer.php plus the
 * Jalali converter from lib/tickets-sla.php, both loaded by bootstrap.
 */
function hwi_excel_download(string $filename, string $title, array $headers, iterable $rows, array $rawColumns = [], int $maxRows = 50000): never
{
    if (!function_exists('xlsx_build') || !function_exists('xlsx_send')) {
        throw new RuntimeException('کتابخانهٔ ساخت فایل Excel در دسترس نیست.');
    }

    $jalaliLabel = static function (string $value): string {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        $digits = strtr($value, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
        if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})$/', $digits, $parts) !== 1) {
            return $value;
        }
        $year = (int) $parts[1];
        $month = (int) $parts[2];
        $day = (int) $parts[3];
        if ($year >= 1300 && $year <= 1600) {
            return sprintf('%04d/%02d/%02d', $year, $month, $day);
        }
        if ($year >= 1900 && $year <= 2200 && function_exists('gregorian_to_jalali')) {
            try {
                [$jy, $jm, $jd] = gregorian_to_jalali($year, $month, $day);
                return sprintf('%04d/%02d/%02d', $jy, $jm, $jd);
            } catch (Throwable) {
                return $value;
            }
        }
        return $value;
    };

    $columnCount = max(2, count($headers));
    $sheetRows = [];
    $sheetRows[] = [['v' => $title, 's' => 'title']];
    $sheetRows[] = [['v' => 'تاریخ تولید گزارش', 's' => 'header'], ['v' => $jalaliLabel(date('Y-m-d')), 's' => 'body']];
    $sheetRows[] = array_map(
        static fn ($header): array => ['v' => (string) $header, 's' => 'header'],
        array_values($headers)
    );
    $written = 0;
    foreach ($rows as $row) {
        if ($written >= $maxRows) {
            break;
        }
        $written++;
        $cells = [];
        foreach (array_values((array) $row) as $columnIndex => $value) {
            // Latin digits keep serial numbers and model names readable.
            $cell = ['v' => is_scalar($value) ? (string) $value : '', 's' => 'body'];
            if (in_array($columnIndex, $rawColumns, true)) {
                $cell['raw'] = true;
            }
            $cells[] = $cell;
        }
        $sheetRows[] = $cells;
    }

    $bytes = xlsx_build([[
        'name' => 'شناسنامه',
        'rows' => $sheetRows,
        'merges' => ['A1:' . xlsx_col_name($columnCount - 1) . '1'],
    ]]);
    xlsx_send($filename, $bytes);
}
