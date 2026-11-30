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
    // Discovery is LDAP-only. Network probes must never run for every AD computer;
    // they are dispatched explicitly for the user's checked selection.
    foreach ($computers as &$pc) {
        $pc['online'] = null;
        $pc['scanned_at'] = null;
    }
    unset($pc);
    return $computers;
}

/** Probe only checked AD computers, after revalidating them against the live directory. */
function hwi_domain_probe_selected(array $selectedHosts): array
{
    $selected = [];
    foreach ($selectedHosts as $host) {
        $host = trim((string) $host);
        if ($host !== '' && preg_match('/^[A-Za-z0-9._-]{1,190}$/', $host)) {
            $selected[strtolower($host)] = $host;
        }
    }
    if ($selected === []) {
        throw new RuntimeException('ابتدا حداقل یک رایانه را برای بررسی وضعیت شبکه انتخاب کنید.');
    }
    if (count($selected) > 5000) {
        throw new RuntimeException('برای هر نوبت حداکثر ۵۰۰۰ رایانه را انتخاب کنید.');
    }

    $verified = [];
    foreach (ldap_domain_computers(2000) as $pc) {
        $key = strtolower((string) ($pc['hostname'] ?? ''));
        if ($key !== '' && isset($selected[$key])) $verified[$key] = (string) $pc['hostname'];
    }
    if (count($verified) !== count($selected)) {
        throw new RuntimeException('فهرست Active Directory تغییر کرده است؛ فهرست را تازه‌سازی و دوباره انتخاب کنید.');
    }

    // Critical contract: only the verified checked hosts are passed to the network probe.
    $reachability = domain_scan_ping_hosts(array_values($verified));
    $scannedAt = date('Y-m-d H:i:s');
    $results = [];
    foreach ($verified as $key => $hostname) {
        $results[$key] = [
            'hostname' => $hostname,
            'online' => (bool) ($reachability[$key] ?? false),
            'scanned_at' => $scannedAt,
        ];
    }
    return $results;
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
