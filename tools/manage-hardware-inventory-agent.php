<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/bootstrap.php';

$action = '';
$uuid = '';
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--revoke=')) { $action = 'revoke'; $uuid = trim(substr($arg, 9)); }
    if (str_starts_with($arg, '--rotate=')) { $action = 'rotate'; $uuid = trim(substr($arg, 9)); }
}
if ($action === '' || !preg_match('/^[0-9a-fA-F-]{36}$/', $uuid)) {
    fwrite(STDERR, "Usage:\n  php tools/manage-hardware-inventory-agent.php --revoke=AGENT-UUID\n  php tools/manage-hardware-inventory-agent.php --rotate=AGENT-UUID\n");
    exit(2);
}
$find = db()->prepare('SELECT id,token_hash FROM hardware_inventory_agents WHERE agent_uuid=? LIMIT 1');
$find->execute([$uuid]);
$agent = $find->fetch(PDO::FETCH_ASSOC);
if (!$agent) { fwrite(STDERR, "Agent not found.\n"); exit(3); }
if ($action === 'revoke') {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE hardware_inventory_agents SET is_enabled=0 WHERE id=?')->execute([(int) $agent['id']]);
        $event = $pdo->prepare('INSERT INTO hardware_inventory_events (agent_id,event_uuid,event_type,occurred_at,payload_json) VALUES (?,?,?,?,?)');
        $event->execute([(int) $agent['id'], sprintf('%04x%04x-%04x-4%03x-%04x-%04x%04x%04x', random_int(0,65535), random_int(0,65535), random_int(0,65535), random_int(0,4095), random_int(0,16383)|32768, random_int(0,65535), random_int(0,65535), random_int(0,65535)), 'agent_revoked_cli', date('Y-m-d H:i:s'), '{}']);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    echo "Agent revoked: {$uuid}\n";
    exit(0);
}
$token = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
$pdo = db();
$pdo->beginTransaction();
try {
    $locked = $pdo->prepare('SELECT token_hash FROM hardware_inventory_agents WHERE id=? FOR UPDATE');
    $locked->execute([(int) $agent['id']]);
    $oldHash = $locked->fetchColumn();
    if (!is_string($oldHash)) throw new RuntimeException('Agent no longer exists.');
    $pdo->prepare('INSERT INTO hardware_inventory_previous_tokens (agent_id,token_hash,expires_at) VALUES (?,?,DATE_ADD(NOW(), INTERVAL 7 DAY)) ON DUPLICATE KEY UPDATE token_hash=VALUES(token_hash),expires_at=VALUES(expires_at)')
        ->execute([(int) $agent['id'], $oldHash]);
    $pdo->prepare('UPDATE hardware_inventory_agents SET token_hash=?, is_enabled=1, last_seen_at=NULL WHERE id=?')
        ->execute([hash('sha256', $token), (int) $agent['id']]);
    $event = $pdo->prepare('INSERT INTO hardware_inventory_events (agent_id,event_uuid,event_type,occurred_at,payload_json) VALUES (?,?,?,?,?)');
    $event->execute([(int) $agent['id'], sprintf('%04x%04x-%04x-4%03x-%04x-%04x%04x%04x', random_int(0,65535), random_int(0,65535), random_int(0,65535), random_int(0,4095), random_int(0,16383)|32768, random_int(0,65535), random_int(0,65535), random_int(0,65535)), 'agent_token_rotated_cli', date('Y-m-d H:i:s'), '{"previous_token_grace_days":7}']);
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
}
echo "Token rotated. Previous token remains valid for a 7-day rollback grace period.\\n";
echo "AgentId: {$uuid}\\nToken: {$token}\\n";
