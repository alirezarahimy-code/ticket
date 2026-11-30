<?php
declare(strict_types=1);

/**
 * Adapts the proven legacy AD discovery/reachability services to the
 * Hardware Inventory module's own tables. No legacy assets are created.
 */
require_once dirname(__DIR__, 2) . '/domain-scan.php';

function hwi_domain_discover(int $limit = 1000): array
{
    $limit = max(1, min(2000, $limit));
    $computers = ldap_domain_computers($limit);
    $hosts = array_values(array_map(static fn(array $pc): string => (string) $pc['hostname'], $computers));
    $reachability = domain_scan_ping_hosts($hosts);
    foreach ($computers as &$pc) {
        $key = strtolower((string) $pc['hostname']);
        $pc['online'] = (bool) ($reachability[$key] ?? false);
    }
    unset($pc);
    return $computers;
}

/** Create module-owned Agent identities for selected, freshly verified AD computers. */
function hwi_domain_register_selected(array $selectedHosts, array $user): array
{
    $selected = [];
    foreach ($selectedHosts as $host) {
        $host = trim((string) $host);
        if ($host !== '' && preg_match('/^[A-Za-z0-9._-]{1,190}$/', $host)) {
            $selected[strtolower($host)] = $host;
        }
    }
    if ($selected === []) throw new RuntimeException('حداقل یک رایانه معتبر انتخاب کنید.');

    $directory = [];
    foreach (ldap_domain_computers(2000) as $pc) {
        $key = strtolower((string) ($pc['hostname'] ?? ''));
        if ($key !== '' && isset($selected[$key])) $directory[$key] = $pc;
    }
    if (count($directory) !== count($selected)) {
        throw new RuntimeException('فهرست دامنه تغییر کرده است؛ صفحه را تازه‌سازی و رایانه‌ها را دوباره انتخاب کنید.');
    }

    $pdo = db();
    $created = [];
    $tokens = [];
    $pdo->beginTransaction();
    try {
        foreach ($directory as $key => $pc) {
            $hostname = (string) $pc['hostname'];
            $find = $pdo->prepare('SELECT id,agent_uuid FROM hardware_inventory_agents WHERE hostname=? LIMIT 1 FOR UPDATE');
            $find->execute([$hostname]);
            $existing = $find->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                $created[] = ['id'=>(int)$existing['id'],'hostname'=>$hostname,'existing'=>true];
                continue;
            }
            $uuid = sprintf('%04x%04x-%04x-4%03x-%04x-%04x%04x%04x', random_int(0,65535), random_int(0,65535), random_int(0,65535), random_int(0,4095), random_int(0,16383)|32768, random_int(0,65535), random_int(0,65535), random_int(0,65535));
            $token = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
            $label = 'AD: ' . (string)($pc['name'] ?? $hostname);
            $pdo->prepare('INSERT INTO hardware_inventory_agents (agent_uuid,hostname,token_hash,token_label,is_enabled) VALUES (?,?,?,?,1)')
                ->execute([$uuid,$hostname,hash('sha256',$token),function_exists('mb_substr')?mb_substr($label,0,120):substr($label,0,120)]);
            $id = (int)$pdo->lastInsertId();
            hwi_record_event($pdo,$id,'agent_created_from_ad',['hostname'=>$hostname,'distinguished_name'=>(string)($pc['dn']??'')],(int)($user['id']??0)?:null);
            $created[] = ['id'=>$id,'hostname'=>$hostname,'existing'=>false];
            $tokens[] = ['id'=>$id,'uuid'=>$uuid,'hostname'=>$hostname,'token'=>$token];
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return ['devices'=>$created,'tokens'=>$tokens];
}
