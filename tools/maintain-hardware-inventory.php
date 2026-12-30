<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/bootstrap.php';

$options = ['execute' => false, 'backfill-search' => false, 'snapshots-days' => 365, 'events-days' => 90, 'nonces-days' => 1, 'notes-days' => 0, 'tags-days' => 0, 'profiles-days' => 0, 'keep-latest' => 3, 'batch-size' => 1000];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--execute') { $options['execute'] = true; continue; }
    if ($arg === '--backfill-search') { $options['backfill-search'] = true; continue; }
    if (preg_match('/^--(snapshots-days|events-days|nonces-days|notes-days|tags-days|profiles-days|keep-latest|batch-size)=(\d+)$/', $arg, $match)) {
        $options[$match[1]] = (int) $match[2];
        continue;
    }
    fwrite(STDERR, "Unknown option: {$arg}\n");
    exit(2);
}
foreach (['snapshots-days' => [1, 36500], 'events-days' => [1, 36500], 'nonces-days' => [1, 30], 'notes-days' => [0, 36500], 'tags-days' => [0, 36500], 'profiles-days' => [0, 36500], 'keep-latest' => [1, 100], 'batch-size' => [100, 10000]] as $key => [$min, $max]) {
    if ($options[$key] < $min || $options[$key] > $max) {
        fwrite(STDERR, "Invalid --{$key}; allowed range is {$min}..{$max}.\n");
        exit(2);
    }
}

$pdo = db();

// Rebuild the dedicated search index in bounded ID-cursor batches. This also
// refreshes non-empty rows so newly indexed switch fields reach old snapshots.
if ($options['backfill-search']) {
    $total = (int) $pdo->query('SELECT COUNT(*) FROM hardware_inventory_snapshots')->fetchColumn();
    echo "Snapshots to scan for search-index refresh: {$total}\n";
    if (!$options['execute']) {
        echo "Dry run. Re-run with --backfill-search --execute to refresh stale index values.\n";
        exit(0);
    }
    $done = 0;
    $afterId = 0;
    while (($batch = hwi_ingest_backfill_search($pdo, 500, $afterId)) > 0) {
        $done += $batch;
        if ($batch < 500) break;
    }
    echo "Search index checked for {$done} snapshot(s); only stale values were rewritten.\n";
    exit(0);
}

$snapshotCutoff = date('Y-m-d H:i:s', time() - $options['snapshots-days'] * 86400);
$eventCutoff = date('Y-m-d H:i:s', time() - $options['events-days'] * 86400);
$nonceCutoff = date('Y-m-d H:i:s', time() - $options['nonces-days'] * 86400);
$noteCutoff = $options['notes-days'] > 0 ? date('Y-m-d H:i:s', time() - $options['notes-days'] * 86400) : null;
$tagCutoff = $options['tags-days'] > 0 ? date('Y-m-d H:i:s', time() - $options['tags-days'] * 86400) : null;
$profileCutoff = $options['profiles-days'] > 0 ? date('Y-m-d H:i:s', time() - $options['profiles-days'] * 86400) : null;

$snapshotCandidates = $pdo->prepare("SELECT COUNT(*) FROM hardware_inventory_snapshots
    WHERE captured_at < :cutoff
      AND id NOT IN (
        SELECT id FROM (
          SELECT s1.id
          FROM hardware_inventory_snapshots s1
          WHERE (
            SELECT COUNT(*) FROM hardware_inventory_snapshots s2
            WHERE s2.agent_id=s1.agent_id
              AND (s2.captured_at>s1.captured_at OR (s2.captured_at=s1.captured_at AND s2.id>s1.id))
          ) < :keep
        ) retained
      )");
$snapshotCandidates->execute([':cutoff' => $snapshotCutoff, ':keep' => $options['keep-latest']]);
$eventCandidates = $pdo->prepare('SELECT COUNT(*) FROM hardware_inventory_events WHERE received_at < ?');
$eventCandidates->execute([$eventCutoff]);
$nonceCandidates = $pdo->prepare('SELECT COUNT(*) FROM hardware_inventory_nonces WHERE seen_at < ?');
$nonceCandidates->execute([$nonceCutoff]);
$previousTokenCandidates = $pdo->query('SELECT COUNT(*) FROM hardware_inventory_previous_tokens WHERE expires_at < NOW()');
$ocsPreviousTable = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='hardware_inventory_ocs_previous_tokens'")->fetchColumn() > 0;
$ocsPreviousTokenCandidates = $ocsPreviousTable ? $pdo->query('SELECT COUNT(*) FROM hardware_inventory_ocs_previous_tokens WHERE expires_at < NOW()') : null;
$rateLimitCandidates = $pdo->query('SELECT COUNT(*) FROM hardware_inventory_rate_limits WHERE window_started_at < NOW() - INTERVAL 1 DAY');
$noteCandidates = $noteCutoff !== null ? $pdo->prepare('SELECT COUNT(*) FROM hardware_inventory_notes WHERE created_at < ?') : null;
if ($noteCandidates) $noteCandidates->execute([$noteCutoff]);
$tagCandidates = $tagCutoff !== null ? $pdo->prepare('SELECT COUNT(*) FROM hardware_inventory_tags WHERE created_at < ?') : null;
if ($tagCandidates) $tagCandidates->execute([$tagCutoff]);
$profileCandidates = $profileCutoff !== null ? $pdo->prepare('SELECT COUNT(*) FROM hardware_inventory_profiles WHERE updated_at < ?') : null;
if ($profileCandidates) $profileCandidates->execute([$profileCutoff]);

$counts = [
    'snapshots' => (int) $snapshotCandidates->fetchColumn(),
    'events' => (int) $eventCandidates->fetchColumn(),
    'nonces' => (int) $nonceCandidates->fetchColumn(),
    'previous_tokens' => (int) $previousTokenCandidates->fetchColumn(),
    'ocs_previous_tokens' => $ocsPreviousTokenCandidates ? (int) $ocsPreviousTokenCandidates->fetchColumn() : 0,
    'rate_limits' => (int) $rateLimitCandidates->fetchColumn(),
    'notes' => $noteCandidates ? (int) $noteCandidates->fetchColumn() : 0,
    'tags' => $tagCandidates ? (int) $tagCandidates->fetchColumn() : 0,
    'profiles' => $profileCandidates ? (int) $profileCandidates->fetchColumn() : 0,
];
echo "Hardware Inventory retention plan\n";
echo "Snapshots older than {$options['snapshots-days']} days (preserve latest {$options['keep-latest']} per device): {$counts['snapshots']}\n";
echo "Events older than {$options['events-days']} days: {$counts['events']}\n";
echo "Nonces older than {$options['nonces-days']} days: {$counts['nonces']}\n";
echo "Expired previous Ticket Agent tokens: {$counts['previous_tokens']}\n";
echo "Expired previous OCS tokens: {$counts['ocs_previous_tokens']}\n";
echo "Rate-limit windows older than 1 day: {$counts['rate_limits']}\n";
echo "Old notes (0=preserve): {$counts['notes']}\n";
echo "Old tags (0=preserve): {$counts['tags']}\n";
echo "Old manual profiles (0=preserve): {$counts['profiles']}\n";
echo "Expired previous tokens and stale rate-limit windows are cleaned automatically. Notes, tags and manual profiles are preserved by default; deletion requires an explicit --*-days option plus --execute.\n";
if (!$options['execute']) {
    echo "DRY RUN ONLY. Repeat with --execute to perform deletion.\n";
    exit(0);
}

$deleted = ['snapshots' => 0, 'events' => 0, 'nonces' => 0, 'previous_tokens' => 0, 'ocs_previous_tokens' => 0, 'rate_limits' => 0, 'notes' => 0, 'tags' => 0, 'profiles' => 0];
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
          SELECT s1.id
          FROM hardware_inventory_snapshots s1
          WHERE (
            SELECT COUNT(*) FROM hardware_inventory_snapshots s2
            WHERE s2.agent_id=s1.agent_id
              AND (s2.captured_at>s1.captured_at OR (s2.captured_at=s1.captured_at AND s2.id>s1.id))
          ) < :keep
        ) retained
      )
    LIMIT {$options['batch-size']}";
$deleteBatches($pdo, $snapshotDelete, [':cutoff' => $snapshotCutoff, ':keep' => $options['keep-latest']], 'snapshots');
$deleteBatches($pdo, "DELETE FROM hardware_inventory_events WHERE received_at < ? LIMIT {$options['batch-size']}", [$eventCutoff], 'events');
$deleteBatches($pdo, "DELETE FROM hardware_inventory_nonces WHERE seen_at < ? LIMIT {$options['batch-size']}", [$nonceCutoff], 'nonces');
$deleteBatches($pdo, "DELETE FROM hardware_inventory_previous_tokens WHERE expires_at < NOW() LIMIT {$options['batch-size']}", [], 'previous_tokens');
if ($ocsPreviousTable) $deleteBatches($pdo, "DELETE FROM hardware_inventory_ocs_previous_tokens WHERE expires_at < NOW() LIMIT {$options['batch-size']}", [], 'ocs_previous_tokens');
$deleteBatches($pdo, "DELETE FROM hardware_inventory_rate_limits WHERE window_started_at < NOW() - INTERVAL 1 DAY LIMIT {$options['batch-size']}", [], 'rate_limits');
if ($noteCutoff !== null) $deleteBatches($pdo, "DELETE FROM hardware_inventory_notes WHERE created_at < ? LIMIT {$options['batch-size']}", [$noteCutoff], 'notes');
if ($tagCutoff !== null) $deleteBatches($pdo, "DELETE FROM hardware_inventory_tags WHERE created_at < ? LIMIT {$options['batch-size']}", [$tagCutoff], 'tags');
if ($profileCutoff !== null) $deleteBatches($pdo, "DELETE FROM hardware_inventory_profiles WHERE updated_at < ? LIMIT {$options['batch-size']}", [$profileCutoff], 'profiles');

echo "Deleted: snapshots={$deleted['snapshots']}, events={$deleted['events']}, nonces={$deleted['nonces']}, previous_tokens={$deleted['previous_tokens']}, ocs_previous_tokens={$deleted['ocs_previous_tokens']}, rate_limits={$deleted['rate_limits']}, notes={$deleted['notes']}, tags={$deleted['tags']}, profiles={$deleted['profiles']}\n";
