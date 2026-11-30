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
$find = db()->prepare('SELECT id FROM hardware_inventory_agents WHERE agent_uuid=? LIMIT 1');
$find->execute([$uuid]);
$agent = $find->fetch(PDO::FETCH_ASSOC);
if (!$agent) { fwrite(STDERR, "Agent not found.\n"); exit(3); }
if ($action === 'revoke') {
    db()->prepare('UPDATE hardware_inventory_agents SET is_enabled=0 WHERE id=?')->execute([(int) $agent['id']]);
    echo "Agent revoked: {$uuid}\n";
    exit(0);
}
$token = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
db()->prepare('UPDATE hardware_inventory_agents SET token_hash=?, is_enabled=1, last_seen_at=NULL WHERE id=?')
    ->execute([hash('sha256', $token), (int) $agent['id']]);
echo "Token rotated. Previous token is invalid. Store the new token securely; it cannot be displayed again.\n";
echo "AgentId: {$uuid}\nToken: {$token}\n";
