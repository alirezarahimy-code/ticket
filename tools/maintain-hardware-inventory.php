<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/bootstrap.php';

$options = ['execute' => false, 'snapshots-days' => 365, 'events-days' => 90, 'nonces-days' => 1, 'keep-latest' => 3, 'batch-size' => 1000];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--execute') { $options['execute'] = true; continue; }
    if (preg_match('/^--(snapshots-days|events-days|nonces-days|keep-latest|batch-size)=(\d+)$/', $arg, $match)) {
        $options[$match[1]] = (int) $match[2];
        continue;
    }
    fwrite(STDERR, "Unknown option: {$arg}\n");
    exit(2);
}
foreach (['snapshots-days' => [1, 36500], 'events-days' => [1, 36500], 'nonces-days' => [1, 30], 'keep-latest' => [1, 100], 'batch-size' => [100, 10000]] as $key => [$min, $max]) {
    if ($options[$key] < $min || $options[$key] > $max) {
        fwrite(STDERR, "Invalid --{$key}; allowed range is {$min}..{$max}.\n");
        exit(2);
    }
}

$pdo = db();
$snapshotCutoff = date('Y-m-d H:i:s', time() - $options['snapshots-days'] * 86400);
$eventCutoff = date('Y-m-d H:i:s', time() - $options['events-days'] * 86400);
$nonceCutoff = date('Y-m-d H:i:s', time() - $options['nonces-days'] * 86400);

$snapshotCandidates = $pdo->prepare("SELECT COUNT(*) FROM hardware_inventory_snapshots
    WHERE captured_at < :cutoff
      AND id NOT IN (
        SELECT id FROM (
          SELECT id FROM (
            SELECT id, ROW_NUMBER() OVER (PARTITION BY agent_id ORDER BY captured_at DESC, id DESC) AS rn
            FROM hardware_inventory_snapshots
          ) ranked WHERE rn <= :keep
        ) retained
      )");
$snapshotCandidates->execute([':cutoff' => $snapshotCutoff, ':keep' => $options['keep-latest']]);
$eventCandidates = $pdo->prepare('SELECT COUNT(*) FROM hardware_inventory_events WHERE received_at < ?');
$eventCandidates->execute([$eventCutoff]);
$nonceCandidates = $pdo->prepare('SELECT COUNT(*) FROM hardware_inventory_nonces WHERE seen_at < ?');
$nonceCandidates->execute([$nonceCutoff]);

$counts = [
    'snapshots' => (int) $snapshotCandidates->fetchColumn(),
    'events' => (int) $eventCandidates->fetchColumn(),
    'nonces' => (int) $nonceCandidates->fetchColumn(),
];
echo "Hardware Inventory retention plan\n";
echo "Snapshots older than {$options['snapshots-days']} days (preserve latest {$options['keep-latest']} per device): {$counts['snapshots']}\n";
echo "Events older than {$options['events-days']} days: {$counts['events']}\n";
echo "Nonces older than {$options['nonces-days']} days: {$counts['nonces']}\n";
echo "Notes, tags, device records and manual profile fields are never deleted by this tool.\n";
if (!$options['execute']) {
    echo "DRY RUN ONLY. Repeat with --execute to perform deletion.\n";
    exit(0);
}

$deleted = ['snapshots' => 0, 'events' => 0, 'nonces' => 0];
$deleteBatches = static function (PDO $pdo, string $sql, array $params, string $key) use (&$deleted, $options): void {
    do {
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $affected = $stmt->rowCount();
            $pdo->commit();
            $deleted[$key] += $affected;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    } while ($affected === $options['batch-size']);
};

$snapshotDelete = "DELETE FROM hardware_inventory_snapshots
    WHERE captured_at < :cutoff
      AND id NOT IN (
        SELECT id FROM (
          SELECT id FROM (
            SELECT id, ROW_NUMBER() OVER (PARTITION BY agent_id ORDER BY captured_at DESC, id DESC) AS rn
            FROM hardware_inventory_snapshots
          ) ranked WHERE rn <= :keep
        ) retained
      )
    LIMIT {$options['batch-size']}";
$deleteBatches($pdo, $snapshotDelete, [':cutoff' => $snapshotCutoff, ':keep' => $options['keep-latest']], 'snapshots');
$deleteBatches($pdo, "DELETE FROM hardware_inventory_events WHERE received_at < ? LIMIT {$options['batch-size']}", [$eventCutoff], 'events');
$deleteBatches($pdo, "DELETE FROM hardware_inventory_nonces WHERE seen_at < ? LIMIT {$options['batch-size']}", [$nonceCutoff], 'nonces');

echo "Deleted: snapshots={$deleted['snapshots']}, events={$deleted['events']}, nonces={$deleted['nonces']}\n";
