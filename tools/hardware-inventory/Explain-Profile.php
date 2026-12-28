<?php
declare(strict_types=1);

/**
 * Hardware Inventory — explain one extracted profile (CLI only).
 *
 * Runs the same extraction the page uses against a stored payload and prints
 * exactly what each of the automatic fields received (and why a field is empty).
 * It never writes to the database.
 *
 *   php tools/hardware-inventory/Explain-Profile.php --payload=tests/fixtures/hardware-inventory/payload-windows-client.json
 *   php tools/hardware-inventory/Explain-Profile.php --snapshot=1234      (needs the app bootstrap)
 *
 * Exit codes: 0 = every applicable automatic field filled, 2 = some field is
 * empty (the report tells which collector to check), 1 = usage/runtime error.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 2);
require_once $root . '/modules/hardware-inventory/Profile.php';

$options = ['payload' => null, 'snapshot' => null, 'json' => false];
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--payload=')) $options['payload'] = substr($arg, 10);
    elseif (str_starts_with($arg, '--snapshot=')) $options['snapshot'] = substr($arg, 11);
    elseif ($arg === '--json') $options['json'] = true;
    elseif ($arg === '--help' || $arg === '-h') $options['payload'] = $options['payload'] ?? 'HELP';
    else {
        fwrite(STDERR, "آرگومان ناشناخته: {$arg}\n");
        exit(1);
    }
}

if ($options['payload'] === 'HELP') {
    fwrite(STDOUT, "php tools/hardware-inventory/Explain-Profile.php --payload=<file.json> [--json]\n");
    exit(0);
}

$raw = null;
$sourceLabel = '';
if (is_string($options['payload'])) {
    if (!is_file($options['payload'])) {
        fwrite(STDERR, "فایل پیدا نشد: {$options['payload']}\n");
        exit(1);
    }
    $raw = (string) file_get_contents($options['payload']);
    $sourceLabel = $options['payload'];
} elseif (is_string($options['snapshot'])) {
    require_once $root . '/bootstrap.php';
    $stmt = db()->prepare('SELECT payload_json FROM hardware_inventory_snapshots WHERE id=?');
    $stmt->execute([(int) $options['snapshot']]);
    $raw = (string) ($stmt->fetchColumn() ?: '');
    $sourceLabel = 'snapshot#' . $options['snapshot'];
    if ($raw === '') {
        fwrite(STDERR, "Snapshot یافت نشد.\n");
        exit(1);
    }
} else {
    fwrite(STDERR, "یکی از --payload یا --snapshot لازم است.\n");
    exit(1);
}

try {
    $payload = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    fwrite(STDERR, 'JSON نامعتبر: ' . $e->getMessage() . "\n");
    exit(1);
}
if (!is_array($payload)) {
    fwrite(STDERR, "Payload باید یک شیء JSON باشد.\n");
    exit(1);
}

$auto = hwi_profile_auto_values($payload);
$completeness = hwi_profile_completeness($auto, []);

$rows = [];
foreach (hwi_profile_sections() as $section) {
    foreach ($section['fields'] as $field) {
        if (empty($field['auto'])) continue;
        $key = (string) $field['key'];
        $value = hwi_profile_text($auto[$key] ?? '');
        $rows[] = [
            'section' => (string) $section['title'],
            'key' => $key,
            'label' => (string) $field['label'],
            'value' => $value,
            'filled' => $value !== '',
            'status' => hwi_profile_field_status($auto, $key, $value !== ''),
        ];
    }
}

if ($options['json']) {
    echo json_encode([
        'source' => $sourceLabel,
        'hostname' => (string) ($payload['computer']['hostname'] ?? ''),
        'captured_at' => (string) ($payload['captured_at'] ?? ''),
        'completeness' => $completeness,
        'fields' => $rows,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
    exit($completeness['auto_filled'] === $completeness['auto_total'] ? 0 : 2);
}

$missing = array_values(array_filter($rows, static fn(array $row): bool => !$row['filled']));
printf("منبع: %s\nرایانه: %s\nزمان برداشت: %s\n\n", $sourceLabel, (string) ($payload['computer']['hostname'] ?? '—'), (string) ($payload['captured_at'] ?? '—'));
printf("فیلدهای خودکار: %d از %d پرشده (٪%d)\n", $completeness['auto_filled'], $completeness['auto_total'], $completeness['auto_percent']);
printf("فیلدهای دستی: %d (در این اجرا خالی، چون از فرم می‌آیند)\n\n", $completeness['manual_total']);

$currentSection = '';
foreach ($rows as $row) {
    if ($row['section'] !== $currentSection) {
        $currentSection = $row['section'];
        echo "\n== {$currentSection}\n";
    }
    printf("  %-22s %s%s\n", $row['key'], $row['filled'] ? $row['value'] : '—', $row['status'] !== '' ? '  [' . $row['status'] . ']' : '');
}

if ($missing !== []) {
    echo "\n\nفیلدهای خالی و علت:\n";
    foreach ($missing as $row) printf("  - %s (%s): %s\n", $row['label'], $row['key'], $row['status'] !== '' ? $row['status'] : 'منبع مقداری برنگرداند');
}
echo "\n";
exit($missing === [] ? 0 : 2);
