<?php
declare(strict_types=1);

/**
 * Administrator-invoked SNMP refresh for authorized switches. The panel never
 * launches it. Read-only credentials must be configured server-side; there are
 * no implicit communities. An explicit host list does not expand to a subnet.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__) . '/modules/hardware-inventory/SwitchSnmp.php';

$root = dirname(__DIR__);
$logsDir = $root . '/storage/logs';
$lockFile = $logsDir . '/hwi-switch-scan.lock';
if (is_file($lockFile) && time() - (int) @filemtime($lockFile) < 900) {
    echo "another switch scan is running\n";
    exit(0);
}
@file_put_contents($lockFile, (string) getmypid());

$options = [];
$asJson = false;
foreach (array_slice($argv ?? [], 1) as $argument) {
    if ($argument === '--discover') $options['discover'] = true;
    elseif ($argument === '--json') $asJson = true;
    elseif (str_starts_with($argument, '--ip=')) $options['hosts'][] = substr($argument, 5);
    elseif (str_starts_with($argument, '--prefix=')) $options['prefixes'][] = substr($argument, 9);
    elseif (str_starts_with($argument, '--community=')) {
        $community = substr($argument, 12);
        if ($community !== '') $options['communities'][] = $community;
    }
}

$exitCode = 0;
try {
    $pdo = db();
    $stats = hwi_switch_scan($pdo, $options);
    $line = date('Y-m-d H:i:s') . ' switches=' . $stats['switches']
        . ' links=' . $stats['links'] . ' computers=' . $stats['computers']
        . ($stats['switch_names'] !== [] ? ' found=' . implode(',', $stats['switch_names']) : ' found=-');
    echo $line . "\n";
    if ($asJson) echo json_encode($stats, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    if (is_dir($logsDir)) @file_put_contents($logsDir . '/hwi-switch-scan.log', $line . "\n", FILE_APPEND);
} catch (Throwable $error) {
    fwrite(STDERR, date('Y-m-d H:i:s') . ' switch scan failed: ' . $error->getMessage() . "\n");
    if (is_dir($logsDir)) @file_put_contents($logsDir . '/hwi-switch-scan.log', date('Y-m-d H:i:s') . ' error: ' . $error->getMessage() . "\n", FILE_APPEND);
    $exitCode = 1;
} finally {
    @unlink($lockFile);
}
exit($exitCode);
