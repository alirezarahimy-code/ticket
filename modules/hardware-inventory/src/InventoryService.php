<?php
declare(strict_types=1);

namespace Ticket\HardwareInventory;

use PDO;
use RuntimeException;

final class InventoryService
{
    private const STRONG_IDENTIFIERS = ['smbios_uuid', 'system_serial', 'board_serial', 'bios_serial'];

    public static function ingest(PDO $pdo, array $agent, array $report): array
    {
        self::validate($report);
        $reportUuid = strtolower((string) $report['report_id']);
        $existingRun = $pdo->prepare('SELECT id, asset_id, agent_id, payload_sha256 FROM inventory_scan_runs WHERE report_uuid = ? LIMIT 1');
        $existingRun->execute([$reportUuid]);
        $seen = $existingRun->fetch(PDO::FETCH_ASSOC);
        if ($seen) {
            $incomingHash = hash('sha256', self::json($report));
            if ((int) $seen['agent_id'] !== (int) $agent['id'] || !hash_equals((string) $seen['payload_sha256'], $incomingHash)) {
                throw new RuntimeException('شناسه گزارش قبلاً با عامل یا محتوای دیگری ثبت شده است.');
            }
            return ['accepted' => true, 'duplicate' => true, 'asset_id' => (int) $seen['asset_id'], 'scan_id' => (int) $seen['id']];
        }

        $pdo->beginTransaction();
        try {
            $assetId = self::resolveAsset($pdo, $agent, $report);
            self::saveAsset($pdo, $assetId, $report);
            $payloadJson = self::json($report);
            $stmt = $pdo->prepare(
                'INSERT INTO inventory_scan_runs (report_uuid, agent_id, asset_id, schema_version, status, payload_sha256, started_at, completed_at, received_at, payload_json)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)'
            );
            $stmt->execute([
                $reportUuid, (int) $agent['id'], $assetId, (string) $report['schema_version'],
                strtolower((string) $report['status']), hash('sha256', $payloadJson),
                self::dateOrNull($report['started_at'] ?? null), self::dateOrNull($report['completed_at'] ?? null), $payloadJson
            ]);
            $scanId = (int) $pdo->lastInsertId();

            $statuses = is_array($report['collection_status'] ?? null) ? $report['collection_status'] : [];
            $components = is_array($report['components'] ?? null) ? $report['components'] : [];
            foreach ($components as $category => $rows) {
                if (!is_string($category) || !preg_match('/^[a-z][a-z0-9_]{0,59}$/', $category) || !self::categoryComplete($statuses[$category] ?? null)) {
                    continue;
                }
                self::syncCategory($pdo, $assetId, $scanId, $category, is_array($rows) ? $rows : []);
            }

            foreach (($report['errors'] ?? []) as $error) {
                if (!is_array($error)) continue;
                $pdo->prepare(
                    'INSERT INTO inventory_collection_errors (scan_run_id, category, collector, error_code, message, created_at) VALUES (?, ?, ?, ?, ?, NOW())'
                )->execute([
                    $scanId,
                    self::text($error['category'] ?? 'general', 60),
                    self::text($error['collector'] ?? '', 100),
                    self::text($error['code'] ?? '', 80),
                    self::text($error['message'] ?? 'خطای نامشخص', 1000)
                ]);
            }
            $pdo->prepare('UPDATE inventory_agents SET asset_id = ?, agent_version = ?, last_seen_at = NOW() WHERE id = ?')
                ->execute([$assetId, self::text($report['agent_version'] ?? '', 40), (int) $agent['id']]);
            $pdo->commit();
            return ['accepted' => true, 'duplicate' => false, 'asset_id' => $assetId, 'scan_id' => $scanId];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    private static function validate(array $report): void
    {
        if (($report['schema_version'] ?? '') !== '1.0') throw new RuntimeException('نسخه قرارداد گزارش پشتیبانی نمی‌شود.');
        if (!is_string($report['report_id'] ?? null)
            || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $report['report_id'])) {
            throw new RuntimeException('شناسه گزارش معتبر نیست.');
        }
        if (!is_string($report['hostname'] ?? null) || trim($report['hostname']) === '') {
            throw new RuntimeException('نام رایانه الزامی است.');
        }
        if (!is_string($report['status'] ?? null) || !in_array(strtolower($report['status']), ['success', 'partial', 'failed'], true)) {
            throw new RuntimeException('وضعیت گزارش معتبر نیست.');
        }
        if (!is_array($report['identifiers'] ?? null) || !is_array($report['collection_status'] ?? null) || !is_array($report['components'] ?? null)) {
            throw new RuntimeException('ساختار شناسه‌ها، وضعیت جمع‌آوری یا قطعات معتبر نیست.');
        }
        foreach ($report['identifiers'] as $value) {
            if ($value !== null && !is_scalar($value)) throw new RuntimeException('مقدار شناسه سخت‌افزاری معتبر نیست.');
        }
        foreach ($report['components'] as $category => $rows) {
            if (!is_string($category) || !preg_match('/^[a-z][a-z0-9_]{0,59}$/', $category) || !is_array($rows) || count($rows) > 2000) {
                throw new RuntimeException('ساختار دسته قطعات معتبر نیست.');
            }
            foreach ($rows as $row) if (!is_array($row)) throw new RuntimeException('ساختار یکی از قطعات معتبر نیست.');
        }
        if (isset($report['errors']) && !is_array($report['errors'])) throw new RuntimeException('ساختار خطاهای جمع‌آوری معتبر نیست.');
    }

    private static function resolveAsset(PDO $pdo, array $agent, array $report): int
    {
        $bound = (int) ($agent['asset_id'] ?? 0);
        $identifiers = $report['identifiers'];
        $matches = [];
        foreach (self::STRONG_IDENTIFIERS as $type) {
            $value = self::text($identifiers[$type] ?? '', 255);
            if ($value === '' || self::placeholder($value)) continue;
            $hash = hash('sha256', strtolower(trim($value)));
            $q = $pdo->prepare('SELECT asset_id FROM inventory_asset_identifiers WHERE identifier_type = ? AND identifier_hash = ? LIMIT 1');
            $q->execute([$type, $hash]);
            $found = (int) $q->fetchColumn();
            if ($found > 0) $matches[$found] = true;
        }
        if (count($matches) > 1 || ($bound > 0 && $matches !== [] && !isset($matches[$bound]))) {
            throw new RuntimeException('تعارض هویت سخت‌افزاری شناسایی شد؛ گزارش برای ادغام خودکار پذیرفته نشد.');
        }
        if ($bound > 0) return $bound;
        if ($matches !== []) return (int) array_key_first($matches);

        $assetUuid = self::uuid();
        $pdo->prepare(
            "INSERT INTO inventory_assets (asset_uuid, hostname, fqdn, domain_name, manufacturer, model, os_name, os_version, os_architecture, system_serial, smbios_uuid, first_seen_at, last_reported_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())"
        )->execute([
            $assetUuid, self::text($report['hostname'], 190), self::text($report['fqdn'] ?? '', 255),
            self::text($report['domain_name'] ?? '', 190), self::text($report['manufacturer'] ?? '', 190),
            self::text($report['model'] ?? '', 190), self::text($report['os_name'] ?? '', 190),
            self::text($report['os_version'] ?? '', 100), self::text($report['os_architecture'] ?? '', 40),
            self::text($identifiers['system_serial'] ?? '', 190), self::text($identifiers['smbios_uuid'] ?? '', 100)
        ]);
        return (int) $pdo->lastInsertId();
    }

    private static function saveAsset(PDO $pdo, int $assetId, array $report): void
    {
        $ids = $report['identifiers'];
        $pdo->prepare(
            "UPDATE inventory_assets SET hostname = ?, fqdn = COALESCE(NULLIF(?, ''), fqdn), domain_name = COALESCE(NULLIF(?, ''), domain_name), manufacturer = COALESCE(NULLIF(?, ''), manufacturer), model = COALESCE(NULLIF(?, ''), model), os_name = COALESCE(NULLIF(?, ''), os_name), os_version = COALESCE(NULLIF(?, ''), os_version), os_architecture = COALESCE(NULLIF(?, ''), os_architecture), system_serial = COALESCE(NULLIF(?, ''), system_serial), smbios_uuid = COALESCE(NULLIF(?, ''), smbios_uuid), last_reported_at = NOW() WHERE id = ?"
        )->execute([
            self::text($report['hostname'], 190), self::text($report['fqdn'] ?? '', 255),
            self::text($report['domain_name'] ?? '', 190), self::text($report['manufacturer'] ?? '', 190),
            self::text($report['model'] ?? '', 190), self::text($report['os_name'] ?? '', 190),
            self::text($report['os_version'] ?? '', 100), self::text($report['os_architecture'] ?? '', 40),
            self::text($ids['system_serial'] ?? '', 190), self::text($ids['smbios_uuid'] ?? '', 100), $assetId
        ]);
        foreach ($ids as $type => $value) {
            if (!is_string($type) || !preg_match('/^[a-z][a-z0-9_]{0,31}$/', $type)) continue;
            $value = self::text($value, 255);
            if ($value === '' || self::placeholder($value)) continue;
            $hash = hash('sha256', strtolower(trim($value)));
            $confidence = in_array($type, self::STRONG_IDENTIFIERS, true) ? 'strong' : (in_array($type, ['mac_address', 'hostname'], true) ? 'weak' : 'medium');
            $q = $pdo->prepare(
                "INSERT INTO inventory_asset_identifiers (asset_id, identifier_type, identifier_value, identifier_hash, confidence, source, first_seen_at, last_seen_at)
                 VALUES (?, ?, ?, ?, ?, 'agent', NOW(), NOW())
                 ON DUPLICATE KEY UPDATE last_seen_at = IF(asset_id = VALUES(asset_id), NOW(), last_seen_at)"
            );
            $q->execute([$assetId, $type, $value, $hash, $confidence]);
            $check = $pdo->prepare('SELECT asset_id FROM inventory_asset_identifiers WHERE identifier_type = ? AND identifier_hash = ?');
            $check->execute([$type, $hash]);
            if ((int) $check->fetchColumn() !== $assetId && in_array($type, self::STRONG_IDENTIFIERS, true)) {
                throw new RuntimeException('شناسه سخت‌افزاری قبلاً به دارایی دیگری متصل شده است.');
            }
        }
    }

    private static function syncCategory(PDO $pdo, int $assetId, int $scanId, string $category, array $rows): void
    {
        $q = $pdo->prepare('SELECT component_key, payload_json FROM inventory_components WHERE asset_id = ? AND category = ? AND is_present = 1');
        $q->execute([$assetId, $category]);
        $old = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) $old[(string) $row['component_key']] = (string) $row['payload_json'];
        $seen = [];
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $key = self::componentKey($row);
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $json = self::json($row);
            if (!array_key_exists($key, $old)) {
                $pdo->prepare(
                    'INSERT INTO inventory_components (asset_id, category, component_key, component_type, payload_json, is_present, first_seen_at, last_seen_at)
                     VALUES (?, ?, ?, ?, ?, 1, NOW(), NOW())
                     ON DUPLICATE KEY UPDATE component_type = VALUES(component_type), payload_json = VALUES(payload_json), is_present = 1, last_seen_at = NOW()'
                )->execute([$assetId, $category, $key, self::text($row['type'] ?? $category, 80), $json]);
                self::change($pdo, $assetId, $scanId, $category, $key, 'added', null, $json);
            } else {
                $changed = self::comparisonJson($old[$key]) !== self::comparisonJson($json);
                $pdo->prepare('UPDATE inventory_components SET payload_json = ?, is_present = 1, last_seen_at = NOW() WHERE asset_id = ? AND category = ? AND component_key = ?')
                    ->execute([$json, $assetId, $category, $key]);
                if ($changed) {
                    self::change($pdo, $assetId, $scanId, $category, $key, 'updated', $old[$key], $json);
                }
            }
        }
        foreach ($old as $key => $before) {
            if (isset($seen[$key])) continue;
            $pdo->prepare('UPDATE inventory_components SET is_present = 0, last_seen_at = NOW() WHERE asset_id = ? AND category = ? AND component_key = ?')
                ->execute([$assetId, $category, $key]);
            self::change($pdo, $assetId, $scanId, $category, $key, 'removed', $before, null);
        }
    }

    private static function comparisonJson(string $json): string
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) return $json;
        // Operational telemetry changes frequently and is not a hardware replacement/change event.
        $volatile = array_fill_keys([
            'temperature_c', 'smart_temperature_c', 'wear_percent', 'power_on_hours',
            'smart_predict_failure', 'health_status', 'status', 'speed',
            'estimatedchargeremaining', 'batterystatus', 'printerstatus', 'workoffline',
            'videomodedescription'
        ], true);
        $stable = [];
        foreach ($decoded as $key => $value) {
            if (!isset($volatile[strtolower((string) $key)])) $stable[$key] = $value;
        }
        return self::json($stable);
    }

    private static function categoryComplete(mixed $status): bool
    {
        if (is_string($status)) return strtolower($status) === 'complete';
        return is_array($status) && strtolower((string) ($status['status'] ?? '')) === 'success' && (($status['complete'] ?? false) === true);
    }

    private static function change(PDO $pdo, int $assetId, int $scanId, string $category, string $key, string $type, ?string $before, ?string $after): void
    {
        $pdo->prepare(
            'INSERT INTO inventory_changes (asset_id, scan_run_id, category, component_key, change_type, before_json, after_json, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW())'
        )->execute([$assetId, $scanId, $category, $key, $type, $before, $after]);
    }

    private static function componentKey(array $row): string
    {
        foreach (['component_key', 'serial_number', 'serial', 'uuid', 'device_id', 'slot', 'name'] as $field) {
            $value = trim((string) ($row[$field] ?? ''));
            if ($value !== '' && !self::placeholder($value)) return substr(strtolower($value), 0, 190);
        }
        return 'sha256-' . substr(hash('sha256', self::json($row)), 0, 48);
    }

    private static function placeholder(string $value): bool
    {
        return in_array(strtolower(trim($value)), ['', 'none', 'unknown', 'not available', 'not specified', 'not applicable', 'system serial number', 'n/a', 'default string', 'to be filled by o.e.m.'], true)
            || preg_match('/^(0{4,}(-0{2,})*|f{8}-f{4}-f{4}-f{4}-f{12})$/i', trim($value)) === 1;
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
        if (!is_string($json)) throw new RuntimeException('تبدیل داده به JSON ناموفق بود.');
        return $json;
    }

    private static function uuid(): string
    {
        $b = random_bytes(16); $b[6] = chr((ord($b[6]) & 15) | 64); $b[8] = chr((ord($b[8]) & 63) | 128);
        $h = bin2hex($b);
        return substr($h,0,8).'-'.substr($h,8,4).'-'.substr($h,12,4).'-'.substr($h,16,4).'-'.substr($h,20);
    }
}
