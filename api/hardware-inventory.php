<?php
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function hwi_reply(int $status, array $data): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    header('Allow: POST'); hwi_reply(405, ['ok'=>false,'error'=>'method_not_allowed']);
}
$length=(int)($_SERVER['CONTENT_LENGTH']??0);
if($length<2||$length>8*1024*1024) hwi_reply(413,['ok'=>false,'error'=>'payload_size_invalid']);
$raw=file_get_contents('php://input');
if(!is_string($raw)||$raw==='') hwi_reply(400,['ok'=>false,'error'=>'empty_body']);
if(strlen($raw)>8*1024*1024) hwi_reply(413,['ok'=>false,'error'=>'payload_size_invalid']);
$payload=json_decode($raw,true);
if(!is_array($payload)||json_last_error()!==JSON_ERROR_NONE) hwi_reply(400,['ok'=>false,'error'=>'invalid_json']);

$agentUuid=trim((string)($_SERVER['HTTP_X_AGENT_ID']??''));
$token=trim((string)($_SERVER['HTTP_X_AGENT_TOKEN']??''));
$timestamp=trim((string)($_SERVER['HTTP_X_AGENT_TIMESTAMP']??''));
$nonce=trim((string)($_SERVER['HTTP_X_AGENT_NONCE']??''));
if(!preg_match('/^[0-9a-fA-F-]{36}$/',$agentUuid)||!preg_match('/^[A-Za-z0-9_-]{32,160}$/',$token)
 ||!preg_match('/^\d{10}$/',$timestamp)||!preg_match('/^[0-9a-fA-F-]{36}$/',$nonce))
 hwi_reply(401,['ok'=>false,'error'=>'agent_credentials_missing']);
if(abs(time()-(int)$timestamp)>300) hwi_reply(401,['ok'=>false,'error'=>'request_expired']);

try {
 $pdo=db();
 $find=$pdo->prepare('SELECT id,token_hash,is_enabled FROM hardware_inventory_agents WHERE agent_uuid=? LIMIT 1');
 $find->execute([$agentUuid]); $agent=$find->fetch(PDO::FETCH_ASSOC);
 if(!$agent||(int)$agent['is_enabled']!==1||!hash_equals((string)$agent['token_hash'],hash('sha256',$token)))
  hwi_reply(401,['ok'=>false,'error'=>'agent_unauthorized']);
 $agentId=(int)$agent['id'];
 $capturedRaw=trim((string)($payload['captured_at']??''));
 $captured=$capturedRaw!==''?date('Y-m-d H:i:s',strtotime($capturedRaw)?:time()):date('Y-m-d H:i:s');
 $payloadHash=hash('sha256',$raw);
 $hostname=trim((string)($payload['computer']['hostname']??$payload['hostname']??''));
 $hostname=function_exists('mb_substr')?mb_substr($hostname,0,190):substr($hostname,0,190);
 $machineGuid=trim((string)($payload['computer']['machine_guid']??''));
 $pdo->beginTransaction();
 try {
  $n=$pdo->prepare('INSERT INTO hardware_inventory_nonces(agent_id,nonce,seen_at) VALUES(?,?,NOW())');
  $n->execute([$agentId,$nonce]);
  $s=$pdo->prepare('INSERT INTO hardware_inventory_snapshots(agent_id,captured_at,payload_sha256,payload_json) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)');
  $s->execute([$agentId,$captured,$payloadHash,$raw]); $snapshotId=(int)$pdo->lastInsertId();
  $u=$pdo->prepare("UPDATE hardware_inventory_agents SET hostname=NULLIF(?,''),machine_guid=NULLIF(?,''),last_seen_at=NOW() WHERE id=?");
  $u->execute([$hostname,$machineGuid,$agentId]);
  $pdo->prepare('DELETE FROM hardware_inventory_nonces WHERE seen_at < NOW() - INTERVAL 1 DAY')->execute();
  $pdo->commit();
 } catch(Throwable $e) {
  if($pdo->inTransaction()) $pdo->rollBack();
  if($e instanceof PDOException&&(string)$e->getCode()==='23000') hwi_reply(409,['ok'=>false,'error'=>'nonce_replayed']);
  throw $e;
 }
 hwi_reply(200,['ok'=>true,'acknowledged'=>true,'snapshot_id'=>$snapshotId,'payload_sha256'=>$payloadHash]);
} catch(Throwable $e) {
 if(function_exists('app_error_log')) app_error_log('[hardware-inventory] ingest failed: '.$e->getMessage());
 hwi_reply(500,['ok'=>false,'error'=>'ingest_failed']);
}
