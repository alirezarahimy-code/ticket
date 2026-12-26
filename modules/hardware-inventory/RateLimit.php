<?php
declare(strict_types=1);

function hwi_rate_limit(PDO $pdo, string $scope, string $key, int $limit): int
{
    $sql = "INSERT INTO hardware_inventory_rate_limits (scope_type,scope_key,window_started_at,request_count)
            VALUES (?,?,NOW(),1)
            ON DUPLICATE KEY UPDATE
              request_count=IF(window_started_at < NOW() - INTERVAL 1 MINUTE,1,request_count+1),
              window_started_at=IF(window_started_at < NOW() - INTERVAL 1 MINUTE,NOW(),window_started_at)";
    $pdo->prepare($sql)->execute([$scope, $key]);
    $q = $pdo->prepare('SELECT request_count FROM hardware_inventory_rate_limits WHERE scope_type=? AND scope_key=?');
    $q->execute([$scope, $key]);
    $count = (int) $q->fetchColumn();
    return $count > $limit ? 0 : $count;
}

/** Charge and commit before body validation or any ingest transaction. */
function hwi_count_ip_attempt(PDO $pdo, string $ip): bool
{
    if ($pdo->inTransaction()) throw new LogicException('IP accounting requires an independent transaction.');
    $pdo->beginTransaction();
    try {
        $allowed = hwi_rate_limit($pdo, 'ip', hash('sha256', $ip), 300) !== 0;
        $pdo->commit();
        return $allowed;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}
