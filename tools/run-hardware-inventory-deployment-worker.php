<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__, 2) . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/modules/hardware-inventory/DeploymentQueue.php';

$maxJobs = 10;
$idleSeconds = 2;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--max-jobs=')) $maxJobs = max(1, min(500, (int)substr($arg, 11)));
    if (str_starts_with($arg, '--idle-seconds=')) $idleSeconds = max(0, min(10, (int)substr($arg, 15)));
}
try {
    $processed = hwi_deployment_worker_run($maxJobs, $idleSeconds);
    echo "Processed deployment jobs: {$processed}\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, "Deployment worker failed: " . $e->getMessage() . "\n");
    exit(1);
}
