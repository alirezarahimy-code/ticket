<?php
declare(strict_types=1);

/**
 * Hardware Inventory → legacy `assets` list (one-way bridge).
 *
 * Request Center fills its «سیستم مرتبط» picker from the `assets` table, which was
 * written by the old «شناسنامه‌های فنی» / «اسکن دامنه» screens. Those screens are no
 * longer part of the menu, so without this bridge the picker would keep showing a
 * frozen list and new computers would never become selectable.
 *
 * The bridge is deliberately narrow:
 *   - it only ever adds a hostname that is missing, or refreshes network identity
 *     (IP/MAC) of an existing row;
 *   - it never deletes a row, never changes asset_tag of an existing row and never
 *     overwrites a field an operator filled in by hand (plaque, owner, unit, …);
 *   - it runs after the inventory transaction committed, and every failure is
 *     swallowed: a broken assets table must not lose an inventory snapshot.
 */

/** Whether the bridge is active (setting `hwi_assets_sync`, default on). */
function hwi_assets_sync_enabled(): bool
{
    return (string) setting('hwi_assets_sync', '1') === '1';
}

/**
 * Identity of a hostname, identical to asset_identity_key() when the app loaded it,
 * so the bridge lands on the same row the Request Center already lists.
 */
function hwi_assets_sync_key(string $hostname): string
{
    $hostname = trim($hostname);
    if ($hostname === '') return '';
    if (function_exists('asset_identity_key')) return (string) asset_identity_key($hostname);
    $short = strtolower(explode('.', $hostname)[0]);
    return trim($short);
}

/**
 * Add or refresh one computer in `assets`.
 *
 * @param array{hostname?:string,ip_address?:string,mac_address?:string,operating_system?:string,computer_type?:string,domain_username?:string} $host
 * @return array{status:string,id:int}
 */
function hwi_assets_sync_host(PDO $pdo, array $host, bool $createMissing = true): array
{
    if (!hwi_assets_sync_enabled()) return ['status' => 'disabled', 'id' => 0];
    $hostname = trim((string) ($host['hostname'] ?? ''));
    $key = hwi_assets_sync_key($hostname);
    if ($hostname === '' || $key === '') return ['status' => 'invalid', 'id' => 0];

    $ip = trim((string) ($host['ip_address'] ?? ''));
    $mac = trim((string) ($host['mac_address'] ?? ''));
    $os = trim((string) ($host['operating_system'] ?? ''));
    $username = trim((string) ($host['domain_username'] ?? ''));
    $type = trim((string) ($host['computer_type'] ?? ''));
    $ip = filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';

    try {
        $find = $pdo->prepare('SELECT id FROM assets WHERE hostname_key=? LIMIT 1');
        $find->execute([$key]);
        $assetId = (int) ($find->fetchColumn() ?: 0);
        if ($assetId <= 0) {
            // Older rows may predate hostname_key.
            $find->closeCursor();
            $find2 = $pdo->prepare('SELECT id FROM assets WHERE LOWER(TRIM(hostname))=? LIMIT 1');
            $find2->execute([strtolower($hostname)]);
            $assetId = (int) ($find2->fetchColumn() ?: 0);
        }

        if ($assetId > 0) {
            // Only network identity is refreshed; every descriptive field stays as the
            // operator (or the previous scan) left it.
            $pdo->prepare('UPDATE assets SET
                    ip_address = COALESCE(NULLIF(?, \'\'), ip_address),
                    mac_address = COALESCE(NULLIF(?, \'\'), mac_address),
                    operating_system = COALESCE(NULLIF(operating_system, \'\'), NULLIF(?, \'\')),
                    domain_username = COALESCE(NULLIF(?, \'\'), domain_username),
                    last_inventory_at = NOW(),
                    updated_at = NOW()
                WHERE id = ?')
                ->execute([$ip, $mac, $os, $username, $assetId]);
            return ['status' => 'updated', 'id' => $assetId];
        }

        if (!$createMissing) return ['status' => 'missing', 'id' => 0];

        // asset_tag is unique and NOT NULL; use a stable inventory prefix and fall back
        // to a suffix only when another row already claimed it.
        $base = 'HWI-' . strtoupper((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', explode('.', $hostname)[0]));
        $base = function_exists('mb_substr') ? mb_substr($base, 0, 90) : substr($base, 0, 90);
        $tag = $base;
        for ($attempt = 1; $attempt <= 20; $attempt++) {
            try {
                $pdo->prepare('INSERT INTO assets (asset_tag, hostname, hostname_key, computer_type, operating_system, ip_address, mac_address, domain_username, source, last_inventory_at)
                        VALUES (?,?,?,?,?,?,?,?,?, NOW())')
                    ->execute([$tag, $hostname, $key, $type, $os, $ip, $mac, $username, 'agent']);
                return ['status' => 'inserted', 'id' => (int) $pdo->lastInsertId()];
            } catch (PDOException $insertError) {
                if ((string) $insertError->getCode() !== '23000' || $attempt >= 20) throw $insertError;
                $tag = $base . '-' . ($attempt + 1);
            }
        }
    } catch (Throwable $bridgeError) {
        if (function_exists('hwi_record_event') && isset($assetId) && $assetId > 0) {
            // Best effort: the reason is visible in the module event list.
            try {
                hwi_record_event($pdo, 0, 'assets_bridge_failed', ['hostname' => $hostname, 'error' => $bridgeError->getMessage()]);
            } catch (Throwable) {
            }
        }
        return ['status' => 'error', 'id' => 0];
    }
    return ['status' => 'error', 'id' => 0];
}

/**
 * Convenience wrapper for the ingest paths: derives the network identity from a
 * raw payload, so neither the API nor the collector import needs Profile.php.
 */
function hwi_assets_sync_payload(PDO $pdo, array $payload): array
{
    if (!hwi_assets_sync_enabled()) return ['status' => 'disabled', 'id' => 0];
    $computer = is_array($payload['computer'] ?? null) ? $payload['computer'] : [];
    $os = is_array($payload['operating_system'] ?? null) ? $payload['operating_system'] : [];
    $hostname = trim((string) ($computer['hostname'] ?? ''));
    if ($hostname === '') return ['status' => 'invalid', 'id' => 0];
    $ip = '';
    $mac = '';
    foreach ((array) ($payload['network_adapters'] ?? []) as $adapter) {
        if (!is_array($adapter)) continue;
        $candidates = array_filter(array_map('strval', (array) ($adapter['IPAddress'] ?? [])));
        $usable = array_values(array_filter($candidates, static function (string $candidate): bool {
            if (!filter_var($candidate, FILTER_VALIDATE_IP)) return false;
            return !in_array($candidate, ['0.0.0.0', '::', '127.0.0.1', '::1'], true)
                && !str_starts_with($candidate, '169.254.') && stripos($candidate, 'fe80:') !== 0;
        }));
        if ($usable === []) continue;
        $ip = $usable[0];
        $mac = trim((string) ($adapter['MACAddress'] ?? ''));
        break;
    }
    return hwi_assets_sync_host($pdo, [
        'hostname' => $hostname,
        'ip_address' => $ip,
        'mac_address' => $mac,
        'operating_system' => (string) ($os['Caption'] ?? ''),
        'computer_type' => (string) ($computer['computer_type'] ?? ''),
        'domain_username' => (string) ($computer['current_user'] ?? ''),
    ]);
}

/**
 * Push every known inventory host into `assets` (menu action and first run).
 *
 * @return array{inserted:int,updated:int,skipped:int,error:int,disabled:bool}
 */
function hwi_assets_sync_all(PDO $pdo, int $limit = 5000): array
{
    $result = ['inserted' => 0, 'updated' => 0, 'skipped' => 0, 'error' => 0, 'disabled' => false];
    if (!hwi_assets_sync_enabled()) {
        $result['disabled'] = true;
        return $result;
    }
    $limit = max(1, min(20000, $limit));
    $sql = 'SELECT a.hostname, s.payload_json
        FROM hardware_inventory_agents a
        LEFT JOIN hardware_inventory_snapshots s ON s.id = (
            SELECT s2.id FROM hardware_inventory_snapshots s2
            WHERE s2.agent_id = a.id ORDER BY s2.captured_at DESC, s2.id DESC LIMIT 1
        )
        WHERE a.is_enabled = 1 AND COALESCE(TRIM(a.hostname), \'\') <> \'\'
        ORDER BY a.id LIMIT ' . $limit;
    foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $payload = json_decode((string) ($row['payload_json'] ?? ''), true);
        $payload = is_array($payload) ? $payload : [];
        $auto = function_exists('hwi_profile_auto_values') ? hwi_profile_auto_values($payload) : [];
        $status = hwi_assets_sync_host($pdo, [
            'hostname' => (string) $row['hostname'],
            'ip_address' => (string) ($auto['ip_address'] ?? ($payload['network_adapters'][0]['IPAddress'][0] ?? '')),
            'mac_address' => (string) ($auto['mac_address'] ?? ''),
            'operating_system' => (string) ($auto['os_name'] ?? ''),
            'computer_type' => (string) ($auto['computer_type'] ?? ''),
            'domain_username' => (string) ($auto['user_login'] ?? ''),
        ]);
        if (isset($result[$status['status']])) $result[$status['status']]++;
        elseif ($status['status'] === 'error') $result['error']++;
    }
    return $result;
}
