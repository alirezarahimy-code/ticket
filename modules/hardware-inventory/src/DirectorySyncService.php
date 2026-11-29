<?php
declare(strict_types=1);

namespace Ticket\HardwareInventory;

use PDO;
use RuntimeException;

final class DirectorySyncService
{
    public static function ingest(PDO $pdo, array $agent, array $report): array
    {
        self::validate($report);
        self::assertAgentScope($agent, $report);
        $reportId = strtolower((string) $report['report_id']);
        $syncId = strtolower((string) $report['sync_id']);
        $domain = self::text($report['domain_name'], 190);
        $searchBase = self::text($report['search_base_dn'] ?? '', 1000);
        $payload = self::json($report);
        $payloadHash = hash('sha256', $payload);
        $final = ($report['is_final'] ?? false) === true;
        $complete = ($report['is_complete'] ?? false) === true;
        $status = strtolower((string) $report['status']);
        $computers = $report['computers'];

        $pdo->prepare('INSERT IGNORE INTO inventory_directory_sync_mutex (domain_name) VALUES (?)')->execute([$domain]);
        $pdo->beginTransaction();
        try {
            $domainLock = $pdo->prepare('SELECT domain_name FROM inventory_directory_sync_mutex WHERE domain_name = ? FOR UPDATE');
            $domainLock->execute([$domain]);
            $domainLock->fetchColumn();
            $existing = $pdo->prepare('SELECT id, agent_id, payload_sha256 FROM inventory_directory_sync_runs WHERE run_uuid = ? LIMIT 1');
            $existing->execute([$reportId]);
            $seen = $existing->fetch(PDO::FETCH_ASSOC);
            if ($seen) {
                if ((int) ($seen['agent_id'] ?? 0) !== (int) $agent['id'] || !hash_equals((string) ($seen['payload_sha256'] ?? ''), $payloadHash)) {
                    throw new RuntimeException('شناسه دسته همگام‌سازی قبلاً با محتوای دیگری ثبت شده است.');
                }
                $pdo->commit();
                return ['accepted' => true, 'duplicate' => true, 'sync_id' => $syncId, 'run_id' => (int) $seen['id']];
            }

            $runStatus = $status === 'success' ? ($final && $complete ? 'success' : 'partial') : $status;
            $stmt = $pdo->prepare(
                'INSERT INTO inventory_directory_sync_runs
                 (run_uuid, sync_uuid, agent_id, payload_sha256, domain_name, search_base_dn, status, is_complete,
                  objects_seen, started_at, completed_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $reportId, $syncId, (int) $agent['id'], $payloadHash, $domain,
                $searchBase, $runStatus,
                ($final && $complete && $status === 'success') ? 1 : 0,
                count($computers), self::dateOrNow($report['started_at'] ?? null),
                $final ? self::dateOrNow($report['completed_at'] ?? null) : null
            ]);
            $runId = (int) $pdo->lastInsertId();
            $created = 0;
            $updated = 0;

            $upsert = $pdo->prepare(
                'INSERT INTO inventory_directory_computers
                 (directory_guid, domain_name, distinguished_name, description, hostname, dns_hostname, ou_path, site_name,
                  object_sid, user_account_control, enabled, operating_system, operating_system_version,
                  when_created, when_changed, last_logon_timestamp, usn_changed, sync_run_id, last_sync_uuid,
                  last_seen_at, stale_since)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NULL)
                 ON DUPLICATE KEY UPDATE
                  domain_name = VALUES(domain_name), distinguished_name = VALUES(distinguished_name), description = VALUES(description),
                  hostname = VALUES(hostname), dns_hostname = VALUES(dns_hostname), ou_path = VALUES(ou_path),
                  site_name = VALUES(site_name), object_sid = VALUES(object_sid),
                  user_account_control = VALUES(user_account_control), enabled = VALUES(enabled),
                  operating_system = VALUES(operating_system), operating_system_version = VALUES(operating_system_version),
                  when_created = VALUES(when_created), when_changed = VALUES(when_changed),
                  last_logon_timestamp = VALUES(last_logon_timestamp), usn_changed = VALUES(usn_changed),
                  sync_run_id = VALUES(sync_run_id), last_sync_uuid = VALUES(last_sync_uuid),
                  last_seen_at = NOW(), stale_since = NULL'
            );

            $guidList = array_map(static fn(array $computer): string => strtolower((string) $computer['directory_guid']), $computers);
            $existingGuids = [];
            if ($guidList !== []) {
                $marks = implode(',', array_fill(0, count($guidList), '?'));
                $lookup = $pdo->prepare('SELECT directory_guid FROM inventory_directory_computers WHERE directory_guid IN (' . $marks . ')');
                $lookup->execute($guidList);
                foreach ($lookup->fetchAll(PDO::FETCH_COLUMN) as $existingGuid) $existingGuids[strtolower((string) $existingGuid)] = true;
            }
            foreach ($computers as $computer) {
                $guid = strtolower(self::text($computer['directory_guid'], 36));
                $dn = self::text($computer['distinguished_name'], 1000);
                if (!self::isUuid($guid) || $dn === '') continue;
                $wasExisting = isset($existingGuids[$guid]);
                $uac = isset($computer['user_account_control']) ? max(0, (int) $computer['user_account_control']) : null;
                $enabled = isset($computer['enabled']) ? ((bool) $computer['enabled'] ? 1 : 0) : (is_int($uac) ? (($uac & 2) === 0 ? 1 : 0) : null);
                $upsert->execute([
                    $guid, $domain, $dn, self::text($computer['description'] ?? '', 2000), self::text($computer['hostname'] ?? '', 190),
                    self::text($computer['dns_hostname'] ?? '', 255),
                    self::text($computer['ou_path'] ?? self::deriveOu($dn), 1000),
                    self::text($computer['site_name'] ?? '', 190),
                    self::text($computer['object_sid'] ?? '', 190), $uac, $enabled,
                    self::text($computer['operating_system'] ?? '', 190),
                    self::text($computer['operating_system_version'] ?? '', 100),
                    self::dateOrNull($computer['when_created'] ?? null),
                    self::dateOrNull($computer['when_changed'] ?? null),
                    self::dateOrNull($computer['last_logon_timestamp'] ?? null),
                    isset($computer['usn_changed']) ? max(0, (int) $computer['usn_changed']) : null,
                    $runId, $syncId
                ]);
                if ($wasExisting) $updated++; else $created++;
            }

            $stale = 0;
            if ($final && $complete && $status === 'success') {
                $scopeSuffix = ',' . $searchBase;
                $mark = $pdo->prepare(
                    "UPDATE inventory_directory_computers
                     SET stale_since = COALESCE(stale_since, NOW())
                     WHERE domain_name = ?
                       AND (last_sync_uuid IS NULL OR last_sync_uuid <> ?)
                       AND (distinguished_name = ? OR RIGHT(distinguished_name, CHAR_LENGTH(?)) = ?)"
                );
                $mark->execute([$domain, $syncId, $searchBase, $scopeSuffix, $scopeSuffix]);
                $stale = $mark->rowCount();
            }

            $pdo->prepare(
                'UPDATE inventory_directory_sync_runs SET objects_created = ?, objects_updated = ?, objects_stale = ?, conflicts = 0, error_count = ? WHERE id = ?'
            )->execute([$created, $updated, $stale, count($report['errors'] ?? []), $runId]);
            $pdo->prepare('UPDATE inventory_agents SET last_seen_at = NOW() WHERE id = ?')->execute([(int) $agent['id']]);
            $pdo->commit();

            return [
                'accepted' => true, 'duplicate' => false, 'sync_id' => $syncId, 'run_id' => $runId,
                'created' => $created, 'updated' => $updated, 'marked_stale' => $stale,
                'finalized' => $final && $complete && $status === 'success'
            ];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    private static function assertAgentScope(array $agent, array $report): void
    {
        if ((int) ($agent['can_directory_sync'] ?? 0) !== 1) {
            throw new RuntimeException('این عامل مجوز همگام‌سازی Active Directory ندارد.');
        }
        $allowedDomain = trim((string) ($agent['directory_domain'] ?? ''));
        $allowedBase = trim((string) ($agent['directory_search_base_dn'] ?? ''));
        $reportedDomain = trim((string) ($report['domain_name'] ?? ''));
        $reportedBase = trim((string) ($report['search_base_dn'] ?? ''));
        if ($allowedDomain === '' || $allowedBase === ''
            || strcasecmp($allowedDomain, $reportedDomain) !== 0
            || strcasecmp($allowedBase, $reportedBase) !== 0) {
            throw new RuntimeException('دامنه یا Search Base DN گزارش با محدوده مجاز تعریف‌شده برای این عامل مطابقت ندارد.');
        }
    }

    private static function validate(array $report): void
    {
        if (($report['schema_version'] ?? '') !== '1.0') throw new RuntimeException('نسخه قرارداد AD پشتیبانی نمی‌شود.');
        if (!is_string($report['report_id'] ?? null) || !self::isUuid(strtolower($report['report_id']))
            || !is_string($report['sync_id'] ?? null) || !self::isUuid(strtolower($report['sync_id']))) {
            throw new RuntimeException('شناسه همگام‌سازی معتبر نیست.');
        }
        if (!is_string($report['domain_name'] ?? null) || trim($report['domain_name']) === '') {
            throw new RuntimeException('نام دامنه الزامی است.');
        }
        if (!is_string($report['search_base_dn'] ?? null) || trim($report['search_base_dn']) === '') {
            throw new RuntimeException('Search Base DN الزامی است.');
        }
        if (!in_array(strtolower((string) ($report['status'] ?? '')), ['success', 'partial', 'failed'], true)) {
            throw new RuntimeException('وضعیت همگام‌سازی معتبر نیست.');
        }
        if (!is_array($report['computers'] ?? null) || count($report['computers']) > 1000) {
            throw new RuntimeException('تعداد یا ساختار رایانه‌های گزارش معتبر نیست.');
        }
        $seenGuids = [];
        $domain = trim((string) $report['domain_name']);
        $base = trim((string) $report['search_base_dn']);
        foreach ($report['computers'] as $computer) {
            if (!is_array($computer)
                || !is_string($computer['directory_guid'] ?? null)
                || !self::isUuid(strtolower($computer['directory_guid']))
                || !is_string($computer['distinguished_name'] ?? null)
                || trim($computer['distinguished_name']) === ''
                || !is_string($computer['domain_name'] ?? null)
                || strcasecmp(trim($computer['domain_name']), $domain) !== 0) {
                throw new RuntimeException('هر رکورد AD باید GUID، دامنه و Distinguished Name معتبر و هم‌دامنه داشته باشد.');
            }
            $guid = strtolower($computer['directory_guid']);
            if (isset($seenGuids[$guid])) throw new RuntimeException('یک GUID تکراری در یک دسته همگام‌سازی دریافت شد.');
            $seenGuids[$guid] = true;
            $dn = trim($computer['distinguished_name']);
            if (strcasecmp($dn, $base) !== 0 && !str_ends_with(strtolower($dn), ',' . strtolower($base))) {
                throw new RuntimeException('رکورد رایانه خارج از Search Base مجاز قرار دارد.');
            }
            foreach (['description', 'hostname', 'dns_hostname', 'ou_path', 'site_name', 'object_sid', 'operating_system', 'operating_system_version', 'when_created', 'when_changed', 'last_logon_timestamp'] as $field) {
                if (isset($computer[$field]) && !is_string($computer[$field])) {
                    throw new RuntimeException('فیلد متنی رکورد AD معتبر نیست.');
                }
            }
            foreach (['user_account_control', 'usn_changed'] as $field) {
                if (isset($computer[$field]) && !is_numeric($computer[$field])) {
                    throw new RuntimeException('فیلد عددی رکورد AD معتبر نیست.');
                }
            }
            if (isset($computer['enabled']) && !is_bool($computer['enabled']) && !in_array($computer['enabled'], [0, 1, '0', '1'], true)) {
                throw new RuntimeException('وضعیت فعال‌بودن رایانه AD معتبر نیست.');
            }
        }
        if (isset($report['errors']) && !is_array($report['errors'])) {
            throw new RuntimeException('ساختار خطاهای همگام‌سازی معتبر نیست.');
        }
        foreach (['is_final', 'is_complete'] as $flag) {
            if (isset($report[$flag]) && !is_bool($report[$flag])) throw new RuntimeException('پرچم نهایی‌بودن گزارش معتبر نیست.');
        }
        if (($report['is_complete'] ?? false) === true && (($report['is_final'] ?? false) !== true || strtolower((string) ($report['status'] ?? '')) !== 'success')) {
            throw new RuntimeException('فقط دسته نهایی موفق می‌تواند همگام‌سازی کامل را اعلام کند.');
        }
    }

    private static function isUuid(string $value): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) === 1;
    }

    private static function deriveOu(string $dn): string
    {
        $escaped = false;
        $length = strlen($dn);
        for ($index = 0; $index < $length; $index++) {
            $character = $dn[$index];
            if ($escaped) { $escaped = false; continue; }
            if ($character === '\\\\') { $escaped = true; continue; }
            if ($character !== ',') continue;
            $suffix = trim(substr($dn, $index + 1));
            return preg_match('/^(OU|DC)=/i', $suffix) ? $suffix : '';
        }
        return '';
    }

    private static function dateOrNow(mixed $value): string
    {
        return self::dateOrNull($value) ?? date('Y-m-d H:i:s');
    }

    private static function dateOrNull(mixed $value): ?string
    {
        if (!is_string($value) || trim($value) === '') return null;
        $time = strtotime($value);
        return $time === false ? null : date('Y-m-d H:i:s', $time);
    }

    private static function text(mixed $value, int $max): string
    {
        $value = trim((string) $value);
        return function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max);
    }

    private static function json(array $value): string
    {
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($json)) throw new RuntimeException('تبدیل گزارش AD به JSON ناموفق بود.');
        return $json;
    }
}
