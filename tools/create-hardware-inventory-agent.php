<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/bootstrap.php';
$label='agent';
foreach(array_slice($argv,1) as $arg) if(str_starts_with($arg,'--label=')) $label=trim(substr($arg,8));
$label=function_exists('mb_substr')?mb_substr($label,0,120):substr($label,0,120);
$uuid=sprintf('%04x%04x-%04x-4%03x-%04x-%04x%04x%04x',random_int(0,65535),random_int(0,65535),random_int(0,65535),random_int(0,4095),random_int(0,16383)|32768,random_int(0,65535),random_int(0,65535),random_int(0,65535));
$token=rtrim(strtr(base64_encode(random_bytes(48)),'+/','-_'),'=');
$pdo=db();
$pdo->beginTransaction();
try {
    $q=$pdo->prepare('INSERT INTO hardware_inventory_agents(agent_uuid,token_hash,token_label,is_enabled) VALUES(?,?,?,1)');
    $q->execute([$uuid,hash('sha256',$token),$label]);
    $agentId=(int)$pdo->lastInsertId();
    $eventUuid=sprintf('%04x%04x-%04x-4%03x-%04x-%04x%04x%04x',random_int(0,65535),random_int(0,65535),random_int(0,65535),random_int(0,4095),random_int(0,16383)|32768,random_int(0,65535),random_int(0,65535),random_int(0,65535));
    $pdo->prepare('INSERT INTO hardware_inventory_events(agent_id,event_uuid,event_type,occurred_at,payload_json) VALUES(?,?,?,?,?)')->execute([$agentId,$eventUuid,'agent_created_cli',date('Y-m-d H:i:s'),json_encode(['label'=>$label],JSON_UNESCAPED_UNICODE)]);
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
}
echo "Agent created. Store this token securely; it cannot be displayed again.\nAgentId: {$uuid}\nToken: {$token}\n";
