<?php
declare(strict_types=1);

/**
 * Hardware Inventory — ingestion of locally collected inventory files.
 *
 * Method (same idea as GLPI Agent's "local inventory"): the collector runs ON the target
 * computer, reads its own WMI/registry locally and writes one JSON document. No remote
 * DCOM/WinRM session, no typed password and no HTTPS endpoint are needed. The Ticket server
 * only validates the documents that arrive in a shared inbox folder (or are uploaded by hand)
 * and stores them as snapshots; the profile page maps the newest snapshot to the 76 fields.
 *
 * The payload contract is the same one api/hardware-inventory.php enforces (schema_version 1).
 * Validation rules are intentionally duplicated here instead of refactoring the live API.
 */

const HWI_INGEST_MAX_BYTES = 8 * 1024 * 1024;
const HWI_INBOX_SETTLE_SECONDS = 60;

function hwi_ingest_tree_error(mixed $value, int $depth, int &$nodes): ?string
{
    if ($depth > 32) return 'payload_nesting_too_deep';
    $nodes++;
    if ($nodes > 50000) return 'payload_too_complex';
    if (is_string($value)) {
        if (strlen($value) > 65536) return 'payload_string_too_long';
        if (str_contains($value, "\0")) return 'payload_string_contains_nul';
        return null;
    }
    if (is_float($value) && !is_finite($value)) return 'payload_number_invalid';
    if (is_array($value)) {
        if (count($value) > 10000) return 'payload_collection_too_large';
        foreach ($value as $key => $child) {
            if (is_string($key) && (strlen($key) > 128 || preg_match('/[\x00-\x1f\x7f]/', $key))) return 'payload_key_invalid';
            $error = hwi_ingest_tree_error($child, $depth + 1, $nodes);
            if ($error !== null) return $error;
        }
    }
    return null;
}

/** Validate one inventory document. Returns ['ok'=>true,...parsed fields] or ['ok'=>false,'error'=>code]. */
function hwi_ingest_validate(string $raw): array
{
    $fail = static fn(string $code): array => ['ok' => false, 'error' => $code];
    if (strlen($raw) < 2 || strlen($raw) > HWI_INGEST_MAX_BYTES) return $fail('payload_size_invalid');
    if (str_starts_with($raw, "\xEF\xBB\xBF")) $raw = substr($raw, 3); // tolerate a UTF-8 BOM from Windows editors
    try {
        $document = json_decode($raw, false, 64, JSON_THROW_ON_ERROR);
        $payload = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return $fail('json_invalid');
    }
    if (!$document instanceof stdClass || !is_array($payload)) return $fail('json_object_required');
    $nodes = 0;
    $treeError = hwi_ingest_tree_error($payload, 0, $nodes);
    if ($treeError !== null) return $fail($treeError);
    if (!isset($payload['schema_version']) || !is_int($payload['schema_version']) || $payload['schema_version'] !== 1) return $fail('unsupported_schema_version');
    $computerObject = $document->computer ?? null;
    $computer = $payload['computer'] ?? null;
    if (!($computerObject instanceof stdClass) || !is_array($computer)) return $fail('computer_object_required');
    if (!isset($computer['hostname']) || !is_string($computer['hostname'])) return $fail('hostname_required');
    foreach (['operating_system', 'bios', 'directory'] as $section) {
        if (!(($document->{$section} ?? null) instanceof stdClass)) return $fail($section . '_object_required');
    }
    $arraySections = [
        'processors', 'motherboards', 'memory_modules', 'physical_disks', 'logical_disks',
        'network_adapters', 'graphics_adapters', 'monitors', 'display_monitors', 'printers',
        'pnp_devices', 'audio_devices', 'antivirus_products', 'network_interfaces', 'installed_software',
    ];
    foreach ($arraySections as $section) {
        if (!isset($payload[$section]) || !is_array($payload[$section]) || !array_is_list($payload[$section])) return $fail($section . '_array_required');
        if (count($payload[$section]) > 10000) return $fail($section . '_too_many_items');
        foreach ($payload[$section] as $row) {
            if (!is_array($row) || array_is_list($row) || count($row) > 256) return $fail($section . '_items_must_be_objects');
        }
    }
    if (!isset($payload['user_profile_count']) || !is_int($payload['user_profile_count']) || $payload['user_profile_count'] < 0) return $fail('user_profile_count_invalid');
    $hostname = trim($computer['hostname']);
    if ($hostname === '' || strlen($hostname) > 190 || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $hostname) !== 1) return $fail('hostname_invalid');
    $capturedRaw = $payload['captured_at'] ?? null;
    if (!is_string($capturedRaw) || $capturedRaw === '') return $fail('captured_at_required');
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d{1,7})?(Z|[+-](?:(?:0\d|1[0-3]):[0-5]\d|14:00))$/D', $capturedRaw, $parts)
        || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
        || (int) $parts[4] > 23 || (int) $parts[5] > 59 || (int) $parts[6] > 59) {
        return $fail('captured_at_invalid');
    }
    try {
        $capturedDate = new DateTimeImmutable($capturedRaw);
    } catch (Throwable) {
        return $fail('captured_at_invalid');
    }
    $unix = $capturedDate->getTimestamp();
    if ($unix < time() - (90 * 86400) || $unix > time() + 300) return $fail('captured_at_out_of_range');
    $machineGuid = $computer['machine_guid'] ?? '';
    if ($machineGuid !== null && !is_string($machineGuid)) return $fail('machine_guid_invalid');
    $machineGuid = trim((string) ($machineGuid ?? ''));
    if (strlen($machineGuid) > 100) return $fail('machine_guid_too_long');

    return [
        'ok' => true,
        'payload' => $payload,
        'raw' => $raw,
        'hostname' => $hostname,
        'captured' => $capturedDate->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s'),
        'machine_guid' => $machineGuid,
    ];
}

function hwi_ingest_error_text(string $code): string
{
    static $texts = [
        'payload_size_invalid' => 'اندازهٔ فایل نامعتبر است (خالی یا بیش از ۸ مگابایت).',
        'json_invalid' => 'فایل JSON معتبر نیست؛ احتمالاً هنگام نوشتن ناقص مانده یا با ویرایشگر دست‌کاری شده است.',
        'json_object_required' => 'ساختار فایل شناسنامه نیست (باید یک شیء JSON باشد).',
        'unsupported_schema_version' => 'نسخهٔ ساختار فایل پشتیبانی نمی‌شود (schema_version باید ۱ باشد).',
        'hostname_invalid' => 'نام رایانه در فایل نامعتبر است.',
        'captured_at_out_of_range' => 'زمان برداشت فایل بیش از ۹۰ روز قدیمی یا در آینده است؛ ساعت رایانهٔ مبدأ را بررسی کنید.',
        'captured_at_invalid' => 'زمان برداشت فایل نامعتبر است.',
        'not_in_active_directory' => 'این رایانه در فهرست Active Directory (حساب فعال) پیدا نشد؛ فایل پذیرفته نشد.',
        'agent_disabled' => 'هویت این رایانه در ماژول لغو شده است؛ فایل پذیرفته نشد.',
    ];
    return $texts[$code] ?? ('فایل رد شد: ' . $code);
}

function hwi_ingest_uuid(): string
{
    return sprintf('%04x%04x-%04x-4%03x-%04x-%04x%04x%04x', random_int(0, 65535), random_int(0, 65535), random_int(0, 65535), random_int(0, 4095), random_int(0, 16383) | 32768, random_int(0, 65535), random_int(0, 65535), random_int(0, 65535));
}

/**
 * Fingerprint of everything that matters for the inventory history (hardware, software, serials, network, AD data)
 * with the values that change on every run removed (timestamps, free disk space, logged-in user, interface state).
 * Two documents with the same fingerprint describe the same machine state.
 */
function hwi_ingest_fingerprint(array $payload): string
{
    unset($payload['captured_at'], $payload['collector'], $payload['collection_status']);
    if (isset($payload['computer']) && is_array($payload['computer'])) unset($payload['computer']['current_user']);
    if (isset($payload['operating_system']) && is_array($payload['operating_system'])) unset($payload['operating_system']['LastBootUpTime']);
    if (isset($payload['directory']) && is_array($payload['directory'])) unset($payload['directory']['last_seen'], $payload['directory']['scanned_at'], $payload['directory']['online']);
    foreach ((array) ($payload['logical_disks'] ?? []) as $i => $disk) if (is_array($disk)) unset($payload['logical_disks'][$i]['FreeSpace']);
    foreach ((array) ($payload['network_interfaces'] ?? []) as $i => $nic) if (is_array($nic)) unset($payload['network_interfaces'][$i]['status']);
    return hash('sha256', (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

/**
 * Full text that the computer list searches. Indexing the whole JSON payload made
 * every document key ("Name", "Size", "Caption" …) match a search and turned the
 * snapshot table into a huge FULLTEXT index. Only the values an operator types are
 * collected here: identity, hardware, network and installed software names.
 */
function hwi_ingest_search_text(array $payload): string
{
    $parts = [];
    $add = static function ($value) use (&$parts): void {
        if (is_array($value)) { foreach ($value as $item) { if (!is_array($item)) { $v = trim((string) $item); if ($v !== '') $parts[] = $v; } } return; }
        if (is_bool($value)) return;
        $v = trim((string) $value);
        if ($v !== '') $parts[] = $v;
    };
    $computer = is_array($payload['computer'] ?? null) ? $payload['computer'] : [];
    foreach (['hostname', 'domain', 'manufacturer', 'model', 'computer_type', 'case_model', 'case_manufacturer', 'enclosure_serial', 'current_user'] as $key) $add($computer[$key] ?? '');
    $switch = is_array($payload['switch'] ?? null) ? $payload['switch'] : [];
    foreach (['system_name', 'management_ip', 'gateway_ip', 'port_id', 'port_description'] as $key) $add($switch[$key] ?? '');
    $os = is_array($payload['operating_system'] ?? null) ? $payload['operating_system'] : [];
    foreach (['Caption', 'Version', 'BuildNumber', 'SerialNumber', 'OSArchitecture'] as $key) $add($os[$key] ?? '');
    foreach (['manufacturer', 'SMBIOSBIOSVersion', 'SerialNumber'] as $key) $add($payload['bios'][$key] ?? '');
    $directory = is_array($payload['directory'] ?? null) ? $payload['directory'] : [];
    foreach (['distinguished_name', 'organizational_unit', 'operating_system', 'description'] as $key) $add($directory[$key] ?? '');
    foreach (['processors' => ['Name', 'Manufacturer', 'ProcessorId'], 'motherboards' => ['Manufacturer', 'Product', 'SerialNumber'],
              'memory_modules' => ['Manufacturer', 'PartNumber', 'SerialNumber', 'DeviceLocator'],
              'physical_disks' => ['Model', 'SerialNumber', 'FriendlyName', 'MediaType'],
              'graphics_adapters' => ['Name', 'DriverVersion'], 'monitors' => ['Name', 'MonitorType', 'InstanceName'],
              'network_adapters' => ['Description', 'MACAddress', 'IPAddress'], 'printers' => ['Name', 'DriverName'],
              'pnp_devices' => ['Name', 'Manufacturer', 'PNPClass'], 'audio_devices' => ['Name', 'Manufacturer'],
              'antivirus_products' => ['displayName', 'productName']] as $section => $keys) {
        foreach ((array) ($payload[$section] ?? []) as $row) {
            if (!is_array($row)) continue;
            foreach ($keys as $key) $add($row[$key] ?? '');
        }
    }
    foreach ((array) ($payload['installed_software'] ?? []) as $app) {
        if (!is_array($app)) continue;
        $add($app['name'] ?? '');
        $add($app['publisher'] ?? '');
    }
    $seen = [];
    $clean = [];
    foreach ($parts as $part) {
        $key = function_exists('mb_strtolower') ? mb_strtolower($part) : strtolower($part);
        if ($key === '' || isset($seen[$key])) continue;
        $seen[$key] = true;
        $clean[] = $part;
        if (count($clean) >= 4000) break;
    }
    $text = implode(' ', $clean);
    $text = function_exists('mb_substr') ? mb_substr($text, 0, 60000) : substr($text, 0, 60000);
    // A payload with nothing searchable (an empty or malformed document) must not
    // stay "pending" forever: both the maintenance tool and the settings card count
    // empty search_text as work left to do, so the row is marked with a single space
    // that matches nothing in BOOLEAN MODE but is not empty.
    return $text === '' ? ' ' : $text;
}

/**
 * Optional cap of stored snapshots per computer (oldest removed first).
 * 0 = keep everything, which is the default: history is never deleted until an
 * administrator explicitly sets a number in the module settings.
 */
function hwi_snapshot_max(): int
{
    $value = 0;
    if (function_exists('setting')) {
        try {
            // Ticket's setting() is strictly typed (?string default): always pass a string.
            $value = (int) setting('hwi_snapshot_max', '0');
        } catch (Throwable) {
            $value = 0;
        }
    }
    if ($value <= 0) {
        return 0;
    }
    return max(5, min(1000, $value));
}

/** An unchanged machine still gets a new history row at least this often (days), so the history shows continuity. */
const HWI_SNAPSHOT_CHECKPOINT_DAYS = 30;

/**
 * Store a validated document. Finds or creates the module-owned identity for the hostname.
 * The identity gets a random token nobody knows: it can only receive snapshots through this
 * server-side path, never through the public Agent API.
 */
function hwi_ingest_store(PDO $pdo, array $valid, string $source, ?int $actorId = null): array
{
    $hostname = (string) $valid['hostname'];
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        // Hostname is not unique in installs created before the module shipped a
        // duplicate check; always pick the oldest row so imports stay deterministic.
        $find = $pdo->prepare('SELECT id,is_enabled,machine_guid FROM hardware_inventory_agents WHERE hostname=? ORDER BY id LIMIT 1 FOR UPDATE');
        $find->execute([$hostname]);
        $agent = $find->fetch(PDO::FETCH_ASSOC);
        if ($agent && (int) $agent['is_enabled'] !== 1) {
            if ($own) $pdo->rollBack();
            return ['ok' => false, 'error' => 'agent_disabled', 'hostname' => $hostname];
        }
        if (!$agent) {
            $label = 'Local inventory: ' . $hostname;
            $label = function_exists('mb_substr') ? mb_substr($label, 0, 120) : substr($label, 0, 120);
            $token = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
            $pdo->prepare('INSERT INTO hardware_inventory_agents (agent_uuid,hostname,token_hash,token_label,is_enabled) VALUES (?,?,?,?,1)')
                ->execute([hwi_ingest_uuid(), $hostname, hash('sha256', $token), $label]);
            $agentId = (int) $pdo->lastInsertId();
            $previousGuid = '';
        } else {
            $agentId = (int) $agent['id'];
            $previousGuid = trim((string) ($agent['machine_guid'] ?? ''));
        }
        $hash = hash('sha256', (string) $valid['raw']);
        $searchText = hwi_ingest_search_text((array) ($valid['payload'] ?? []));
        // Match the table's own unique key (agent_id, payload_sha256). Adding captured_at
        // made a re-imported old file look new and then fail on the unique key, so the
        // file stayed in the inbox and was retried forever.
        $exists = $pdo->prepare('SELECT id FROM hardware_inventory_snapshots WHERE agent_id=? AND payload_sha256=? LIMIT 1');
        $exists->execute([$agentId, $hash]);
        $duplicateId = (int) ($exists->fetchColumn() ?: 0);
        $refreshed = false;
        if ($duplicateId > 0) {
            $snapshotId = $duplicateId;
            $duplicate = true;
        } else {
            $duplicate = false;
            // Unchanged machine: refresh the newest row in place instead of adding one row per run (bounded database growth).
            $latest = $pdo->prepare('SELECT id,captured_at,payload_json FROM hardware_inventory_snapshots WHERE agent_id=? ORDER BY captured_at DESC,id DESC LIMIT 1 FOR UPDATE');
            $latest->execute([$agentId]);
            $newest = $latest->fetch(PDO::FETCH_ASSOC);
            $sameState = false;
            if ($newest && strcmp((string) $valid['captured'], (string) $newest['captured_at']) > 0
                && time() - (int) strtotime((string) $newest['captured_at']) < HWI_SNAPSHOT_CHECKPOINT_DAYS * 86400) {
                $oldPayload = json_decode((string) $newest['payload_json'], true);
                $sameState = is_array($oldPayload) && hwi_ingest_fingerprint($oldPayload) === hwi_ingest_fingerprint($valid['payload']);
            }
            if ($sameState) {
                $pdo->prepare('UPDATE hardware_inventory_snapshots SET captured_at=?, received_at=NOW(), payload_sha256=?, payload_json=?, search_text=? WHERE id=?')
                    ->execute([$valid['captured'], $hash, $valid['raw'], $searchText, (int) $newest['id']]);
                $snapshotId = (int) $newest['id'];
                $refreshed = true;
            } else {
                $pdo->prepare('INSERT INTO hardware_inventory_snapshots(agent_id,captured_at,payload_sha256,payload_json,search_text) VALUES(?,?,?,?,?)')
                    ->execute([$agentId, $valid['captured'], $hash, $valid['raw'], $searchText]);
                $snapshotId = (int) $pdo->lastInsertId();
                $cap = hwi_snapshot_max();
                if ($cap > 0) {
                    // Only runs when an administrator explicitly set a cap.
                    $over = $pdo->prepare('SELECT id FROM hardware_inventory_snapshots WHERE agent_id=? ORDER BY captured_at DESC,id DESC LIMIT 18446744073709551615 OFFSET ' . $cap);
                    $over->execute([$agentId]);
                    foreach ($over->fetchAll(PDO::FETCH_COLUMN) as $oldId) {
                        $pdo->prepare('DELETE FROM hardware_inventory_snapshots WHERE id=?')->execute([(int) $oldId]);
                    }
                }
            }
        }
        $pdo->prepare("UPDATE hardware_inventory_agents SET machine_guid=NULLIF(?,''),last_seen_at=NOW() WHERE id=?")
            ->execute([(string) $valid['machine_guid'], $agentId]);
        if (!$duplicate && !$refreshed) {
            hwi_record_event($pdo, $agentId, 'local_inventory_imported', ['hostname' => $hostname, 'source' => $source, 'snapshot_id' => $snapshotId], $actorId);
            if ($previousGuid !== '' && $valid['machine_guid'] !== '' && strcasecmp($previousGuid, (string) $valid['machine_guid']) !== 0) {
                hwi_record_event($pdo, $agentId, 'machine_guid_changed', ['hostname' => $hostname, 'source' => $source], $actorId);
            }
        }
        if ($own) $pdo->commit();
        // Request Center reads its «سیستم مرتبط» list from `assets`; keep it fed, but a
        // failure there must never lose a snapshot.
        try {
            if (function_exists('hwi_assets_sync_payload')) hwi_assets_sync_payload($pdo, (array) ($valid['payload'] ?? []));
        } catch (Throwable) {
        }
        return ['ok' => true, 'agent_id' => $agentId, 'snapshot_id' => $snapshotId, 'duplicate' => $duplicate, 'refreshed' => $refreshed, 'hostname' => $hostname];
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/**
 * Cheap per-actor throttle for the heavy web actions (directory discovery, network
 * probe, remote deployment, inbox import). They run PowerShell/LDAP work inside a
 * request, so a double click or a repeated refresh must not start a second run.
 * Returns false when the caller is over the limit.
 */
function hwi_module_throttle(PDO $pdo, string $scope, string $key, int $limit, int $windowSeconds = 60): bool
{
    $limit = max(1, $limit);
    $windowSeconds = max(5, $windowSeconds);
    $key = substr(hash('sha256', $key), 0, 64);
    try {
        $pdo->prepare('INSERT INTO hardware_inventory_rate_limits (scope_type,scope_key,window_started_at,request_count)
                VALUES (?,?,NOW(),1)
                ON DUPLICATE KEY UPDATE
                    request_count = IF(window_started_at < NOW() - INTERVAL ? SECOND, 1, request_count + 1),
                    window_started_at = IF(window_started_at < NOW() - INTERVAL ? SECOND, NOW(), window_started_at)')
            ->execute([$scope, $key, $windowSeconds, $windowSeconds]);
        $q = $pdo->prepare('SELECT request_count FROM hardware_inventory_rate_limits WHERE scope_type=? AND scope_key=?');
        $q->execute([$scope, $key]);
        return (int) $q->fetchColumn() <= $limit;
    } catch (Throwable $throttleError) {
        // Never block the workspace because the counter table is missing.
        return true;
    }
}

/**
 * Rebuild search_text for old snapshots, including rows that already had the
 * previous index format. Bounded ID-cursor batches keep the maintenance run from
 * holding a large table lock; unchanged rows are scanned but not rewritten.
 */
function hwi_ingest_backfill_search(PDO $pdo, int $limit = 200, ?int &$afterId = null): int
{
    $limit = max(1, min(2000, $limit));
    $afterId = max(0, (int) ($afterId ?? 0));
    $query = $pdo->prepare('SELECT id,payload_json,search_text FROM hardware_inventory_snapshots WHERE id>? ORDER BY id LIMIT ' . $limit);
    $query->execute([$afterId]);
    $rows = $query->fetchAll(PDO::FETCH_ASSOC);
    if ($rows === []) return 0;
    $update = $pdo->prepare('UPDATE hardware_inventory_snapshots SET search_text=? WHERE id=?');
    $scanned = 0;
    foreach ($rows as $row) {
        $id = (int) $row['id'];
        $afterId = $id;
        $payload = json_decode((string) $row['payload_json'], true);
        if (is_array($payload)) {
            $rebuilt = hwi_ingest_search_text($payload);
            $current = (string) ($row['search_text'] ?? '');
            if ($current !== $rebuilt) $update->execute([$rebuilt, $id]);
        }
        $scanned++;
    }
    return $scanned;
}

/**
 * Normalize an administrator-supplied inbox path (absolute drive path or UNC share).
 * Returns '' when the value is not a safe absolute Windows path. Relative paths and
 * path traversal are rejected so the value can be stored from the settings page.
 */
function hwi_inbox_clean_path(string $dir): string
{
    $dir = trim($dir);
    if ($dir === '' || str_contains($dir, "\0") || preg_match('/[\r\n]/', $dir) === 1) return '';
    $dir = str_replace('/', '\\', $dir);
    if (preg_match('/[*?"<>|]/', $dir) === 1) return '';
    if (str_starts_with($dir, '\\\\')) {
        $parts = explode('\\', substr($dir, 2));
        if (count($parts) < 2 || trim($parts[0]) === '' || trim($parts[1]) === '') return '';
    } elseif (strlen($dir) < 3 || !preg_match('/^[A-Za-z]$/D', $dir[0]) || substr($dir, 1, 2) !== ':\\') {
        return '';
    }
    foreach (explode('\\', $dir) as $segment) {
        if ($segment !== '' && (rtrim($segment, ' .') === '' || $segment !== rtrim($segment, ' .'))) return '';
    }
    $trimmed = rtrim($dir, '\\');
    if (preg_match('/^[A-Za-z]:$/', $trimmed) === 1) $trimmed .= '\\';
    return $trimmed;
}

/** Validate all submitted options before storing any of them. */
function hwi_save_inbox_policy(string $enabled, string $requireAdHost, ?string $submittedDir): bool
{
    if ($submittedDir !== null) {
        $dir = trim($submittedDir);
        $cleaned = hwi_inbox_clean_path($dir);
        if ($dir !== '' && $cleaned === '') return false;
        save_setting('hwi_inbox_dir', $cleaned);
    }
    save_setting('hwi_inbox_enabled', $enabled);
    save_setting('hwi_inbox_require_ad_host', $requireAdHost);
    return true;
}


/**
 * Inbox folder. Resolution order:
 *   1. environment variable HWI_INBOX_DIR (real process environment, e.g. Apache SetEnv) — Ticket never reads .env;
 *   2. setting 'hwi_inbox_dir' saved from the module settings page;
 *   3. config.php  =>  'hardware_inventory' => ['inbox_dir' => 'D:\\hwi-inbox'];
 *   4. <application>/storage/hardware-inventory-inbox.
 * An existing folder gets a deny-all .htaccess so inventory documents can never be served over HTTP.
 */
function hwi_inbox_dir(): string
{
    $dir = trim((string) (getenv('HWI_INBOX_DIR') ?: ($_SERVER['HWI_INBOX_DIR'] ?? '')));
    if ($dir === '' && function_exists('setting')) {
        try {
            $dir = hwi_inbox_clean_path((string) setting('hwi_inbox_dir', ''));
        } catch (Throwable) {
            $dir = '';
        }
    }
    if ($dir === '') {
        $config = $GLOBALS['config'] ?? null;
        if (is_array($config)) $dir = trim((string) ($config['hardware_inventory']['inbox_dir'] ?? ''));
    }
    if ($dir === '') $dir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'hardware-inventory-inbox';
    $dir = rtrim($dir, '\\/');
    // Create the inbox on first use: an empty folder is better than a silent "0 files" result.
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    hwi_inbox_protect($dir);
    return $dir;
}

function hwi_inbox_protect(string $dir): void
{
    $file = $dir . DIRECTORY_SEPARATOR . '.htaccess';
    if (is_dir($dir) && !is_file($file)) {
        @file_put_contents($file, "# Inventory documents are private: never serve them over HTTP.\nRequire all denied\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\nOptions -Indexes\n");
    }
}

/**
 * Number of inbox documents waiting to be imported. A file younger than the settle
 * window (60 s) is still being written, so it is not counted as "ready".
 */
function hwi_inbox_pending(?string $dir = null, ?int $now = null): int
{
    $dir ??= hwi_inbox_dir();
    $files = is_dir($dir) ? glob($dir . DIRECTORY_SEPARATOR . '*.json') : [];
    if (!is_array($files) || $files === []) {
        return 0;
    }
    $now ??= time();
    $settle = 60;
    $ready = 0;
    foreach ($files as $file) {
        $mtime = @filemtime($file);
        if ($mtime !== false && ($now - (int) $mtime) < $settle) {
            continue;
        }
        $ready++;
    }
    return $ready;
}

/** Number of JSON documents in the processed archive (year-month folders). */
function hwi_inbox_processed(?string $dir = null): int
{
    $dir ??= hwi_inbox_dir();
    $archive = $dir . DIRECTORY_SEPARATOR . 'processed';
    if (!is_dir($archive)) return 0;
    $files = glob($archive . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . '*.json');
    return is_array($files) ? count($files) : 0;
}

function hwi_inbox_move(string $from, string $dir, string $folder, string $reason = ''): void
{
    $targetDir = $dir . DIRECTORY_SEPARATOR . $folder . DIRECTORY_SEPARATOR . date('Y-m');
    if (!is_dir($targetDir)) @mkdir($targetDir, 0775, true);
    $target = $targetDir . DIRECTORY_SEPARATOR . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '-' . basename($from);
    if (!@rename($from, $target)) {
        if (@copy($from, $target)) @unlink($from);
    }
    if ($reason !== '' && is_file($target)) @file_put_contents($target . '.reason.txt', $reason);
}

/**
 * Import every settled *.json in the inbox. $adHosts is a lower-case set of enabled AD computer
 * names (FQDN and short names) or null to skip the AD check (tests / explicit override only).
 * @return array{results:list<array>,imported:int,rejected:int,skipped:int}
 */
function hwi_inbox_import(PDO $pdo, ?array $adHosts, ?int $actorId = null, int $limit = 1000, ?string $dir = null, ?int $now = null): array
{
    $dir ??= hwi_inbox_dir();
    $now ??= time();
    $results = [];
    $imported = $rejected = $skipped = 0;
    if (!is_dir($dir)) return compact('results', 'imported', 'rejected', 'skipped');
    hwi_inbox_protect($dir);
    $files = glob($dir . DIRECTORY_SEPARATOR . '*.json') ?: [];
    sort($files);
    foreach (array_slice($files, 0, max(1, $limit)) as $file) {
        $name = basename($file);
        $mtime = @filemtime($file);
        if ($mtime !== false && $now - $mtime < HWI_INBOX_SETTLE_SECONDS) {
            $skipped++;
            $results[] = ['file' => $name, 'status' => 'skipped', 'message' => 'فایل تازه نوشته شده است؛ در پردازش بعدی بررسی می‌شود.'];
            continue;
        }
        $size = @filesize($file);
        if ($size === false || $size < 2 || $size > HWI_INGEST_MAX_BYTES) {
            hwi_inbox_move($file, $dir, 'rejected', 'payload_size_invalid');
            $rejected++;
            $results[] = ['file' => $name, 'status' => 'rejected', 'message' => hwi_ingest_error_text('payload_size_invalid')];
            continue;
        }
        $raw = @file_get_contents($file);
        $valid = is_string($raw) ? hwi_ingest_validate($raw) : ['ok' => false, 'error' => 'json_invalid'];
        if (!$valid['ok']) {
            hwi_inbox_move($file, $dir, 'rejected', (string) $valid['error']);
            $rejected++;
            $results[] = ['file' => $name, 'status' => 'rejected', 'message' => hwi_ingest_error_text((string) $valid['error'])];
            continue;
        }
        $host = strtolower((string) $valid['hostname']);
        $short = strtolower(explode('.', $host)[0]);
        if ($adHosts !== null && !isset($adHosts[$host]) && !isset($adHosts[$short])) {
            hwi_inbox_move($file, $dir, 'rejected', 'not_in_active_directory');
            $rejected++;
            $results[] = ['file' => $name, 'host' => (string) $valid['hostname'], 'status' => 'rejected', 'message' => hwi_ingest_error_text('not_in_active_directory')];
            continue;
        }
        try {
            $stored = hwi_ingest_store($pdo, $valid, 'inbox', $actorId);
        } catch (Throwable $e) {
            // Leave the file in place: a database problem must not lose the document.
            $skipped++;
            $results[] = ['file' => $name, 'host' => (string) $valid['hostname'], 'status' => 'skipped', 'message' => 'ذخیره در پایگاه داده ناموفق بود؛ فایل نگه داشته شد و دوباره تلاش می‌شود.'];
            if (function_exists('app_error_log')) app_error_log('[hardware-inventory] inbox store failed (' . get_class($e) . ').');
            continue;
        }
        if (!$stored['ok']) {
            hwi_inbox_move($file, $dir, 'rejected', (string) $stored['error']);
            $rejected++;
            $results[] = ['file' => $name, 'host' => (string) $valid['hostname'], 'status' => 'rejected', 'message' => hwi_ingest_error_text((string) $stored['error'])];
            continue;
        }
        hwi_inbox_move($file, $dir, 'processed');
        $imported++;
        $results[] = ['file' => $name, 'host' => (string) $valid['hostname'], 'status' => 'imported', 'snapshot_id' => $stored['snapshot_id'], 'duplicate' => $stored['duplicate'],
            'message' => $stored['duplicate'] ? 'همین برداشت قبلاً ذخیره شده بود.' : (!empty($stored['refreshed']) ? 'شناسنامه به‌روز شد (سخت‌افزار و نرم‌افزار تغییری نکرده بود).' : 'شناسنامه دریافت و ذخیره شد (تغییر نسبت به برداشت قبل).')];
    }
    hwi_inbox_cleanup($dir, $now);
    return compact('results', 'imported', 'rejected', 'skipped');
}

/**
 * Archive-folder cleanup is opt-in: files are only removed when an administrator sets
 * hwi_inbox_keep_days > 0 in the module settings. The default keeps everything.
 */
function hwi_inbox_cleanup(string $dir, int $now, ?int $maxDays = null, int $maxDeletes = 500): void
{
    if ($maxDays === null) {
        $maxDays = 0;
        if (function_exists('setting')) {
            try {
                $maxDays = (int) setting('hwi_inbox_keep_days', '0');
            } catch (Throwable) {
                $maxDays = 0;
            }
        }
    }
    if ($maxDays <= 0) {
        return;
    }
    $deleted = 0;
    foreach (['processed', 'rejected'] as $folder) {
        $base = $dir . DIRECTORY_SEPARATOR . $folder;
        if (!is_dir($base)) continue;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY);
        foreach ($it as $f) {
            if ($deleted >= $maxDeletes) return;
            if ($f->isFile() && $now - $f->getMTime() > $maxDays * 86400) {
                @unlink($f->getPathname());
                $deleted++;
            }
        }
    }
}
