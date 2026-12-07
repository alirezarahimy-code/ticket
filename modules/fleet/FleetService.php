<?php
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/FleetHelpers.php';

/**
 * Fleet Management service layer.
 * No schema creation is performed here. Migration 043 is the sole schema owner.
 */

function fleet_require_schema(): void
{
    static $checked = false;
    if ($checked) return;
    $required = [
        'fleet_vehicles', 'fleet_drivers', 'fleet_driver_vehicle_history',
        'fleet_driver_presence', 'fleet_driver_status_events', 'fleet_driver_reservations', 'fleet_vehicle_reservations', 'fleet_vehicle_status_history',
        'fleet_requests', 'fleet_request_passengers', 'fleet_request_stops',
        'fleet_request_events', 'fleet_priority_rules', 'fleet_missions', 'fleet_mission_requests',
        'fleet_mission_legs', 'fleet_assignments', 'fleet_destinations',
        'fleet_driver_destination_permissions', 'fleet_destination_exceptions', 'fleet_assignment_candidates',
        'fleet_approvals', 'fleet_audit_logs', 'fleet_settings', 'fleet_mission_stops', 'fleet_passenger_itinerary', 'fleet_passenger_transfers',
        'fleet_executive_services', 'fleet_executive_service_members', 'fleet_executive_service_stops',
        'fleet_executive_service_runs', 'fleet_executive_run_events',
    ];
    $marks = implode(',', array_fill(0, count($required), '?'));
    $q = db()->prepare("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' AND table_name IN ($marks)");
    $q->execute($required);
    $found = $q->fetchAll(PDO::FETCH_COLUMN);
    $missing = array_values(array_diff($required, array_map('strval', $found)));
    if ($missing) {
        throw new RuntimeException('ساختار ماژول ناوگان کامل نیست. ابتدا Migration شماره 043 را روی نسخه پشتیبان‌شده اجرا کنید. جداول مفقود: ' . implode('، ', $missing));
    }
    $checked = true;
}

function fleet_now(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone(date_default_timezone_get())))->format('Y-m-d H:i:s');
}

function fleet_is_valid_date(string $value): bool
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) return false;
    return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
}

function fleet_stop_identity_key(array $stop): string
{
    $geoRef = strtolower(trim((string) ($stop['geo_ref'] ?? '')));
    if ($geoRef !== '') {
        return 'geo:' . $geoRef;
    }
    $notes = trim((string) ($stop['notes'] ?? ''));
    $norm = preg_replace('/\s+/u', ' ', mb_strtolower($notes, 'UTF-8')) ?? mb_strtolower($notes, 'UTF-8');
    return $norm !== '' ? ('txt:' . $norm) : '';
}

function fleet_validate_request_stop_sequence(array $stops, bool $returnRequired): void
{
    if (count($stops) < ($returnRequired ? 4 : 2) || count($stops) > 12) throw new RuntimeException('تعداد توقف‌های درخواست خارج از محدوده مجاز است.');
    $types = [];
    $keys = [];
    foreach (array_values($stops) as $index => $stop) {
        $sequence = (int) ($stop['sequence_no'] ?? 0);
        $type = (string) ($stop['stop_type'] ?? '');
        $key = fleet_stop_identity_key($stop);
        if ($sequence !== $index + 1 || !in_array($type, ['pickup', 'dropoff', 'waypoint'], true) || $key === '') {
            throw new RuntimeException('ترتیب، نوع یا نشانی یکی از توقف‌های درخواست معتبر نیست.');
        }
        $types[] = $type;
        $keys[] = $key;
    }
    if ($types[0] !== 'pickup' || $types[count($types) - 1] !== 'dropoff') throw new RuntimeException('اولین توقف باید مبدأ و آخرین توقف باید مقصد نهایی باشد.');
    $pickupIndexes = array_keys($types, 'pickup', true);
    $dropoffIndexes = array_keys($types, 'dropoff', true);
    if (!$returnRequired) {
        if (count($pickupIndexes) !== 1 || count($dropoffIndexes) !== 1) throw new RuntimeException('درخواست یک‌طرفه باید یک مبدأ و یک مقصد نهایی داشته باشد.');
        for ($i = 1; $i < count($types) - 1; $i++) if ($types[$i] !== 'waypoint') throw new RuntimeException('بین مبدأ و مقصد فقط توقف میانی مجاز است.');
    } else {
        if (count($pickupIndexes) !== 2 || count($dropoffIndexes) !== 2 || $pickupIndexes[0] !== 0 || $dropoffIndexes[1] !== count($types) - 1 || $pickupIndexes[1] !== $dropoffIndexes[0] + 1) {
            throw new RuntimeException('ساختار رفت‌وبرگشت باید شامل مبدأ، توقف‌های میانی رفت، مقصد، شروع بازگشت و مقصد نهایی بازگشت باشد.');
        }
        if ($keys[$dropoffIndexes[0]] !== $keys[$pickupIndexes[1]] || $keys[$pickupIndexes[0]] !== $keys[$dropoffIndexes[1]]) {
            throw new RuntimeException('مبدأ/مقصد مسیر بازگشت با مسیر رفت یکسان نیست.');
        }
        for ($i = 1; $i < $dropoffIndexes[0]; $i++) if ($types[$i] !== 'waypoint') throw new RuntimeException('بین مبدأ و مقصد رفت فقط توقف میانی مجاز است.');
        for ($i = $pickupIndexes[1] + 1; $i < count($types) - 1; $i++) if ($types[$i] !== 'waypoint') throw new RuntimeException('بین شروع بازگشت و مقصد نهایی فقط توقف میانی مجاز است.');
    }
}

function fleet_datetime(string $value, string $label): string
{
    $value = trim(fleet_normalize_digits($value));
    if ($value === '') {
        throw new RuntimeException($label . ' معتبر نیست.');
    }
    foreach (['Y-m-d\\TH:i', 'Y-m-d\\TH:i:s', 'Y-m-d H:i:s', 'Y-m-d H:i'] as $format) {
        $date = DateTimeImmutable::createFromFormat($format, $value);
        $errors = DateTimeImmutable::getLastErrors();
        if ($date && ($errors === false || ((int) $errors['warning_count'] === 0 && (int) $errors['error_count'] === 0))
            && $date->format($format) === $value) {
            return $date->format('Y-m-d H:i:s');
        }
    }
    // Support Persian Jalali datetime input (e.g. 1405/09/15 14:30 or 1405-09-15T14:30:00)
    if (preg_match('/^(\d{4}[\/\-]\d{1,2}[\/\-]\d{1,2})[\sT]+(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $value, $jm)) {
        $gDate = fleet_date_input($jm[1]);
        $hh = (int) $jm[2];
        $mm = (int) $jm[3];
        $ss = isset($jm[4]) && $jm[4] !== '' ? (int) $jm[4] : 0;
        if ($gDate !== null && $hh >= 0 && $hh <= 23 && $mm >= 0 && $mm <= 59 && $ss >= 0 && $ss <= 59) {
            return sprintf('%s %02d:%02d:%02d', $gDate, $hh, $mm, $ss);
        }
    }
    throw new RuntimeException($label . ' معتبر نیست.');
}

function fleet_uuid(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    $h = bin2hex($b);
    return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20);
}

function fleet_audit(PDO $pdo, int $actorId, string $entityType, int $entityId, string $action, array $after = [], string $reason = '', array $before = []): void
{
    $q = $pdo->prepare('INSERT INTO fleet_audit_logs (event_uuid, entity_type, entity_id, action_code, actor_user_id, result, before_json, after_json, reason, ip_address, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $q->execute([
        fleet_uuid(), $entityType, $entityId, $action, $actorId > 0 ? $actorId : null, 'success',
        $before ? json_encode($before, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : null,
        $after ? json_encode($after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : null,
        $reason !== '' ? mb_substr($reason, 0, 1000, 'UTF-8') : null,
        substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64) ?: null,
        fleet_now(),
    ]);
}

/**
 * Translates raw PDOException / SQLSTATE errors into safe Persian RuntimeException
 * messages so internal constraint, column, and table names never reach end users.
 */
function fleet_friendly_db_exception(PDOException $e, string $fallback = 'خطا در ذخیره‌سازی اطلاعات رخ داد؛ لطفاً دوباره تلاش کنید.'): RuntimeException
{
    error_log('[fleet-db] ' . $e->getMessage());
    $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
    $driverCode = (int) ($e->errorInfo[1] ?? 0);
    $raw = strtolower($e->getMessage());

    if ($driverCode === 1062 || ($sqlState === '23000' && str_contains($raw, 'duplicate entry'))) {
        $keyMap = [
            'uq_fleet_vehicles_code' => 'کد خودرو تکراری است؛ این کد قبلاً ثبت شده است.',
            'uq_fleet_vehicles_plate_key' => 'شماره پلاک خودرو تکراری است؛ این پلاک قبلاً ثبت شده است.',
            'plate_number' => 'شماره پلاک خودرو تکراری است؛ این پلاک قبلاً ثبت شده است.',
            'uq_fleet_drivers_user' => 'این کاربر قبلاً به‌عنوان راننده ثبت شده است.',
            'uq_fleet_drivers_default_vehicle' => 'این خودرو قبلاً به‌عنوان خودروی ثابت راننده دیگری ثبت شده است.',
            'uq_fleet_presence_driver_date' => 'وضعیت حضور این راننده برای این تاریخ قبلاً ثبت شده است.',
            'uq_fleet_requests_number' => 'شماره درخواست تکراری است؛ لطفاً دوباره تلاش کنید.',
            'uq_fleet_missions_number' => 'شماره مأموریت تکراری است؛ لطفاً دوباره تلاش کنید.',
            'uq_fleet_mission_request_active' => 'این درخواست هم‌اکنون به مأموریت فعال دیگری متصل است.',
            'uq_fleet_mission_request' => 'این درخواست قبلاً به این مأموریت متصل شده است.',
            'uq_fleet_destination_code' => 'کد مقصد تکراری است؛ این کد قبلاً ثبت شده است.',
            'uq_fleet_destination_geo' => 'این شناسه مکانی (geo_ref) قبلاً برای مقصد دیگری ثبت شده است.',
            'uq_fleet_exec_service_code' => 'کد سرویس مدیران تکراری است؛ این کد قبلاً ثبت شده است.',
            'uq_fleet_exec_run_no' => 'نوبت اجرای سرویس مدیران برای این تاریخ قبلاً ثبت شده است.',
            'uq_fleet_priority_rule_version' => 'شماره نسخه قانون اولویت تکراری است.',
        ];
        foreach ($keyMap as $needle => $msg) {
            if (str_contains($raw, $needle)) {
                return new RuntimeException($msg);
            }
        }
        return new RuntimeException('اطلاعات واردشده تکراری است و قبلاً ثبت شده است.');
    }
    if (in_array($driverCode, [1451, 1452], true)) {
        return new RuntimeException('به‌دلیل وابستگی با اطلاعات مرتبط در سامانه، انجام این عملیات ممکن نیست.');
    }
    if ($driverCode === 1406 || $sqlState === '22001') {
        return new RuntimeException('طول یکی از مقادیر واردشده بیش از حد مجاز است.');
    }
    if (in_array($driverCode, [1213, 1205], true) || $sqlState === '40001') {
        return new RuntimeException('تداخل موقت به‌دلیل ثبت هم‌زمان رخ داد؛ لطفاً یک‌بار دیگر تلاش کنید.');
    }
    return new RuntimeException($fallback);
}

function fleet_like_escape(string $text): string
{
    return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $text);
}

function fleet_normalize_search_text(string $text): string
{
    $mapped = strtr(fleet_normalize_digits(trim($text)), [
        'ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'ة' => 'ه', 'ۀ' => 'ه',
    ]);
    return preg_replace('/\s+/u', ' ', $mapped) ?? $mapped;
}

/**
 * Parses up to 3 unique outbound/return waypoint slots (geo_ref and/or manual text).
 *
 * @return array<int, array{geo_ref: ?string, label: ?string, key: string}>
 */
function fleet_parse_waypoints_input(array $input, string $geoKey, string $textKey): array
{
    $uuidPattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';
    $rawGeos = $input[$geoKey] ?? [];
    $rawTexts = $input[$textKey] ?? [];
    if (!is_array($rawGeos) || !is_array($rawTexts)) {
        throw new RuntimeException('فهرست توقف‌های میانی معتبر نیست.');
    }
    $slotCount = max(count($rawGeos), count($rawTexts));
    $items = [];
    $seenKeys = [];
    for ($i = 0; $i < $slotCount; $i++) {
        $gRaw = $rawGeos[$i] ?? '';
        $tRaw = $rawTexts[$i] ?? '';
        if (!is_scalar($gRaw) || !is_scalar($tRaw)) {
            throw new RuntimeException('مقدار یکی از توقف‌های میانی معتبر نیست.');
        }
        $g = strtolower(trim(fleet_normalize_digits((string) $gRaw)));
        $t = trim((string) $tRaw);
        if ($g === '' && $t === '') continue;
        if ($g !== '') {
            if (!preg_match($uuidPattern, $g)) {
                throw new RuntimeException('شناسهٔ یکی از توقف‌های میانی معتبر نیست.');
            }
            $idKey = 'geo:' . $g;
        } else {
            $tNorm = preg_replace('/\s+/u', ' ', mb_strtolower($t, 'UTF-8')) ?? mb_strtolower($t, 'UTF-8');
            $idKey = 'txt:' . $tNorm;
        }
        if (isset($seenKeys[$idKey])) {
            throw new RuntimeException('توقف‌های میانی هر مسیر باید یکتا باشند.');
        }
        $seenKeys[$idKey] = true;
        $items[] = [
            'geo_ref' => $g !== '' ? $g : null,
            'label' => $t !== '' ? mb_substr($t, 0, 500, 'UTF-8') : null,
            'key' => $idKey,
        ];
    }
    if (count($items) > 3) {
        throw new RuntimeException('برای هر مسیر حداکثر سه توقف میانی مجاز است.');
    }
    return $items;
}

/**
 * Cancels stale open 'planning' missions whose proposed request set matches $requestIds
 * exactly, keeping fleet_approvals consistent for auto-rejected pending candidates.
 *
 * @param int[] $requestIds
 */
function fleet_supersede_planning_missions(PDO $pdo, array $requestIds, int $actorId, string $reason): void
{
    $target = array_values(array_unique(array_map('intval', $requestIds)));
    sort($target, SORT_NUMERIC);
    if (!$target) return;
    $targetSig = implode(',', $target);
    $marks = implode(',', array_fill(0, count($target), '?'));
    $candMissions = $pdo->prepare(
        "SELECT m.id
         FROM fleet_missions m
         JOIN fleet_mission_requests mr ON mr.mission_id = m.id AND mr.status = 'proposed'
         WHERE m.status = 'planning' AND mr.request_id IN ($marks)
         GROUP BY m.id
         ORDER BY m.id ASC"
    );
    $candMissions->execute($target);
    $now = fleet_now();
    $cleanReason = mb_substr($reason, 0, 1000, 'UTF-8');
    $setQ = $pdo->prepare("SELECT request_id FROM fleet_mission_requests WHERE mission_id = ? AND status = 'proposed' ORDER BY request_id ASC");
    $pendingCandQ = $pdo->prepare("SELECT id, driver_id, vehicle_id FROM fleet_assignment_candidates WHERE mission_id = ? AND decision_status = 'pending' ORDER BY id ASC FOR UPDATE");
    $approvalIns = $pdo->prepare("INSERT INTO fleet_approvals (entity_type, entity_id, approval_type, decision, decided_by, decided_at, reason, metadata_json) VALUES ('candidate', ?, 'dispatch', 'rejected', ?, ?, ?, ?)");

    foreach ($candMissions->fetchAll(PDO::FETCH_COLUMN) as $midRaw) {
        $mid = (int) $midRaw;
        $lockQ = $pdo->prepare('SELECT status FROM fleet_missions WHERE id = ? FOR UPDATE');
        $lockQ->execute([$mid]);
        if ((string) $lockQ->fetchColumn() !== 'planning') continue;
        $setQ->execute([$mid]);
        $linked = array_values(array_unique(array_map('intval', $setQ->fetchAll(PDO::FETCH_COLUMN))));
        sort($linked, SORT_NUMERIC);
        if (implode(',', $linked) !== $targetSig) continue;

        $pendingCandQ->execute([$mid]);
        $pendingRows = $pendingCandQ->fetchAll(PDO::FETCH_ASSOC);
        if ($pendingRows) {
            $pdo->prepare("UPDATE fleet_assignment_candidates SET decision_status = 'rejected', decided_by = ?, decided_at = ? WHERE mission_id = ? AND decision_status = 'pending'")
                ->execute([$actorId, $now, $mid]);
            foreach ($pendingRows as $pc) {
                $approvalIns->execute([
                    (int) $pc['id'],
                    $actorId,
                    $now,
                    $cleanReason,
                    json_encode([
                        'mission_id' => $mid,
                        'driver_id' => (int) $pc['driver_id'],
                        'vehicle_id' => (int) $pc['vehicle_id'],
                        'superseded' => true,
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]);
            }
        }
        $pdo->prepare("UPDATE fleet_mission_requests SET status = 'superseded', detached_at = ?, decision_reason = ? WHERE mission_id = ? AND status = 'proposed'")
            ->execute([$now, mb_substr($cleanReason, 0, 500, 'UTF-8'), $mid]);
        $pdo->prepare("UPDATE fleet_mission_legs SET status = 'cancelled' WHERE mission_id = ? AND status = 'planned'")
            ->execute([$mid]);
        $pdo->prepare("UPDATE fleet_missions SET status = 'cancelled' WHERE id = ? AND status = 'planning'")
            ->execute([$mid]);
        fleet_audit($pdo, $actorId, 'mission', $mid, 'planning_mission_superseded', ['status' => 'cancelled', 'request_ids' => $target, 'rejected_candidates' => count($pendingRows)], $cleanReason, ['status' => 'planning']);
    }
}

/**
 * Updates fleet_request_passengers.status once all itinerary rows of a passenger reach
 * a terminal state (alighted, no_show, or cancelled).
 */
function fleet_sync_passenger_terminal_status(PDO $pdo, int $passengerId): void
{
    $activeQ = $pdo->prepare("SELECT COUNT(*) FROM fleet_passenger_itinerary WHERE passenger_id = ? AND status IN ('planned','boarded')");
    $activeQ->execute([$passengerId]);
    if ((int) $activeQ->fetchColumn() > 0) return;

    $statQ = $pdo->prepare(
        "SELECT
            SUM(CASE WHEN status = 'alighted' THEN 1 ELSE 0 END) AS alighted_cnt,
            SUM(CASE WHEN status = 'no_show' THEN 1 ELSE 0 END) AS noshow_cnt
         FROM fleet_passenger_itinerary
         WHERE passenger_id = ?"
    );
    $statQ->execute([$passengerId]);
    $counts = $statQ->fetch(PDO::FETCH_ASSOC) ?: [];
    $finalStatus = ((int) ($counts['alighted_cnt'] ?? 0) > 0)
        ? 'alighted'
        : (((int) ($counts['noshow_cnt'] ?? 0) > 0) ? 'no_show' : 'cancelled');
    $pdo->prepare('UPDATE fleet_request_passengers SET status = ? WHERE id = ?')->execute([$finalStatus, $passengerId]);
}

/**
 * Reconciles pickup, dropoff, and leg stops when an itinerary row transitions to
 * no_show or cancelled so drivers are never deadlocked at empty stops.
 */
function fleet_reconcile_stops_after_itinerary_drop(PDO $pdo, int $missionLegId, int $pickupStopId, int $dropoffStopId): void
{
    // 1. Reconcile pickup stop
    $pRem = $pdo->prepare("SELECT COUNT(*) FROM fleet_passenger_itinerary WHERE pickup_mission_stop_id = ? AND status = 'planned'");
    $pRem->execute([$pickupStopId]);
    if ((int) $pRem->fetchColumn() === 0) {
        $pUsed = $pdo->prepare("SELECT COUNT(*) FROM fleet_passenger_itinerary WHERE pickup_mission_stop_id = ? AND status IN ('boarded','alighted')");
        $pUsed->execute([$pickupStopId]);
        $pNew = (int) $pUsed->fetchColumn() > 0 ? 'completed' : 'skipped';
        $pdo->prepare("UPDATE fleet_mission_stops SET status = ?, actual_arrival = COALESCE(actual_arrival, NOW()), actual_departure = COALESCE(actual_departure, NOW()) WHERE id = ? AND status NOT IN ('completed','skipped')")
            ->execute([$pNew, $pickupStopId]);
    }

    // 2. Reconcile dropoff stop
    $dRem = $pdo->prepare("SELECT COUNT(*) FROM fleet_passenger_itinerary WHERE dropoff_mission_stop_id = ? AND status IN ('planned','boarded')");
    $dRem->execute([$dropoffStopId]);
    if ((int) $dRem->fetchColumn() === 0) {
        $dUsed = $pdo->prepare("SELECT COUNT(*) FROM fleet_passenger_itinerary WHERE dropoff_mission_stop_id = ? AND status = 'alighted'");
        $dUsed->execute([$dropoffStopId]);
        $dNew = (int) $dUsed->fetchColumn() > 0 ? 'completed' : 'skipped';
        $pdo->prepare("UPDATE fleet_mission_stops SET status = ?, actual_arrival = COALESCE(actual_arrival, NOW()), actual_departure = COALESCE(actual_departure, NOW()) WHERE id = ? AND status NOT IN ('completed','skipped')")
            ->execute([$dNew, $dropoffStopId]);
    }

    // 3. If no active passengers remain on the entire leg, skip any remaining open stops (including intermediate waypoints)
    $legRem = $pdo->prepare("SELECT COUNT(*) FROM fleet_passenger_itinerary WHERE mission_leg_id = ? AND status IN ('planned','boarded')");
    $legRem->execute([$missionLegId]);
    if ((int) $legRem->fetchColumn() === 0) {
        $pdo->prepare("UPDATE fleet_mission_stops SET status = 'skipped', actual_arrival = COALESCE(actual_arrival, NOW()), actual_departure = COALESCE(actual_departure, NOW()) WHERE mission_leg_id = ? AND status NOT IN ('completed','skipped')")
            ->execute([$missionLegId]);
    }
}

function fleet_driver_has_restricted_access(PDO $pdo, int $driverId, int $destinationId, string $start, string $end, ?int $missionId = null): bool
{
    $perm = $pdo->prepare(
        'SELECT 1 FROM fleet_driver_destination_permissions
         WHERE driver_id = ? AND destination_id = ? AND is_active = 1
           AND valid_from <= ? AND (valid_until IS NULL OR valid_until >= ?)
         LIMIT 1'
    );
    $perm->execute([$driverId, $destinationId, $start, $end]);
    if ($perm->fetchColumn()) return true;

    $excSql = 'SELECT 1 FROM fleet_destination_exceptions
               WHERE driver_id = ? AND destination_id = ? AND revoked_at IS NULL
                 AND valid_from <= ? AND valid_until >= ?';
    $params = [$driverId, $destinationId, $start, $end];
    if ($missionId !== null && $missionId > 0) {
        $excSql .= ' AND (mission_id IS NULL OR mission_id = ?)';
        $params[] = $missionId;
    } else {
        $excSql .= ' AND mission_id IS NULL';
    }
    $excSql .= ' LIMIT 1';
    $exc = $pdo->prepare($excSql);
    $exc->execute($params);
    return (bool) $exc->fetchColumn();
}

/**
 * Run vehicle routing HTTP call strictly OUTSIDE any InnoDB FOR UPDATE transaction.
 */
function fleet_evaluate_route_feasibility(array $geoRefs, bool $geoRefsResolved, string $logContext = '', string $profile = 'auto', bool $hasManualStops = false): array
{
    if (!$geoRefsResolved) {
        return ['route_status' => 'unresolved', 'route_result' => null, 'route_mode' => 'unresolved', 'warning' => 'یک یا چند مکان ثبت‌شده در مسیر دیگر معتبر یا فعال نیست.'];
    }
    if ($hasManualStops || count($geoRefs) < 2) {
        return [
            'route_status' => 'manual_address',
            'route_result' => null,
            'route_mode' => 'capacity_fallback',
            'warning' => 'یک یا چند نقطهٔ مسیر به‌صورت دستی وارد شده است؛ بررسی بر اساس ظرفیت خودرو، حضور راننده، رزرو و مجوز انجام شد.',
        ];
    }
    if (!function_exists('fleet_geo_configured') || !fleet_geo_configured() || !function_exists('fleet_geo_route_vehicle')) {
        return [
            'route_status' => 'not_configured',
            'route_result' => null,
            'route_mode' => 'capacity_fallback',
            'warning' => 'سرویس نقشه و مسیریابی آفلاین فعال نیست؛ بررسی بر اساس ظرفیت، حضور، رزرو و مجوز انجام شد.',
        ];
    }
    try {
        $routeResult = fleet_geo_route_vehicle($geoRefs, $profile);
        return [
            'route_status' => 'ok',
            'route_result' => $routeResult,
            'route_mode' => 'valhalla',
            'warning' => null,
        ];
    } catch (Throwable $routeError) {
        error_log('[fleet] route feasibility unavailable' . ($logContext !== '' ? ' (' . $logContext . ')' : '') . ': ' . $routeError->getMessage());
        return [
            'route_status' => 'unavailable',
            'route_result' => null,
            'route_mode' => 'capacity_fallback',
            'warning' => 'سرویس مسیریابی Valhalla موقتاً پاسخ نداد؛ بررسی به‌صورت ظرفیت‌محور با هشدار ثبت شد.',
        ];
    }
}

function fleet_stops_signature(array $stops): string
{
    $normalized = [];
    foreach ($stops as $stop) {
        $notes = trim((string) ($stop['notes'] ?? ''));
        $notesNorm = preg_replace('/\s+/u', ' ', mb_strtolower($notes, 'UTF-8')) ?? mb_strtolower($notes, 'UTF-8');
        $normalized[] = [
            (int) ($stop['sequence_no'] ?? 0),
            (string) ($stop['stop_type'] ?? ''),
            strtolower(trim((string) ($stop['geo_ref'] ?? ''))),
            $notesNorm,
        ];
    }
    return hash('sha256', json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
}

function fleet_request_event(PDO $pdo, int $requestId, int $actorId, string $code, ?string $from, ?string $to, string $reason = '', array $meta = []): void
{
    $q = $pdo->prepare('INSERT INTO fleet_request_events (request_id, event_code, from_status, to_status, actor_user_id, reason, metadata_json) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $q->execute([
        $requestId, $code, $from, $to, $actorId,
        $reason !== '' ? mb_substr($reason, 0, 1000, 'UTF-8') : null,
        $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : null,
    ]);
}

function fleet_priority_snapshot(?int $orgUnitId, string $urgency): array
{
    $q = db()->query("SELECT rule_version, organization_weight, urgency_weight, config_json FROM fleet_priority_rules WHERE is_active = 1 AND effective_from <= NOW() AND (effective_until IS NULL OR effective_until > NOW()) ORDER BY rule_version DESC LIMIT 1");
    $rule = $q->fetch(PDO::FETCH_ASSOC) ?: null;
    $version = $rule ? (int) $rule['rule_version'] : 1;
    $config = $rule ? (json_decode((string) $rule['config_json'], true) ?: []) : [];
    $orgRanks = is_array($config['org_unit_rank'] ?? null) ? $config['org_unit_rank'] : [];
    $orgRank = $orgUnitId && isset($orgRanks[(string) $orgUnitId]) ? (int) $orgRanks[(string) $orgUnitId] : 1000;
    $urgencyRank = match ($urgency) { 'critical' => 1, 'urgent' => 2, default => 3 };
    $orgWeight = $rule ? (int) $rule['organization_weight'] : 1000;
    $urgencyWeight = $rule ? (int) $rule['urgency_weight'] : 100;
    return [max(1, min(2147483000, ($orgRank * max(1, $orgWeight)) + ($urgencyRank * max(1, $urgencyWeight)))), $version];
}

function fleet_create_request(array $user, array $input): int
{
    if (!user_can($user, 'fleet.request.create')) throw new RuntimeException('مجوز ثبت درخواست خودرو را ندارید.');
    $requiredAt = fleet_datetime((string) ($input['required_at'] ?? ''), 'زمان موردنیاز');
    $returnRequired = !empty($input['return_required']) ? 1 : 0;
    $returnAt = $returnRequired ? fleet_datetime((string) ($input['return_at'] ?? ''), 'زمان بازگشت') : null;
    if ($returnAt !== null && $returnAt <= $requiredAt) throw new RuntimeException('زمان بازگشت باید بعد از زمان رفت باشد.');
    if ($requiredAt < fleet_now()) throw new RuntimeException('زمان موردنیاز نمی‌تواند در گذشته باشد.');
    $requestedUrgency = (string) ($input['urgency'] ?? 'normal');
    $urgency = user_can($user, 'fleet.request.urgency_override') && in_array($requestedUrgency, ['normal', 'urgent', 'critical'], true)
        ? $requestedUrgency
        : 'normal';
    $passengerLines = preg_split('/\\R/u', trim((string) ($input['passengers'] ?? ''))) ?: [];
    $passengerNames = [];
    foreach ($passengerLines as $line) {
        $line = trim($line);
        if ($line !== '') $passengerNames[] = mb_substr($line, 0, 190, 'UTF-8');
    }
    if (count($passengerNames) > 30) throw new RuntimeException('حداکثر ۳۰ مسافر در هر درخواست مجاز است.');
    if (!$passengerNames) $passengerNames[] = trim((string) ($user['full_name'] ?? $user['username'] ?? 'درخواست‌کننده'));
    $purpose = trim((string) ($input['purpose'] ?? ''));
    $origin = trim((string) ($input['origin'] ?? ''));
    $destination = trim((string) ($input['destination'] ?? ''));
    if ($purpose === '' || $origin === '' || $destination === '') throw new RuntimeException('علت سفر، مبدأ و مقصد الزامی هستند.');
    $purpose = mb_substr($purpose, 0, 500, 'UTF-8');
    $origin = mb_substr($origin, 0, 500, 'UTF-8');
    $destination = mb_substr($destination, 0, 500, 'UTF-8');
    $originGeoRaw = strtolower(trim(fleet_normalize_digits((string) ($input['origin_geo_ref'] ?? ''))));
    $destGeoRaw = strtolower(trim(fleet_normalize_digits((string) ($input['destination_geo_ref'] ?? ''))));
    $uuidPattern = '/^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/';
    $originGeo = null;
    if ($originGeoRaw !== '') {
        if (!preg_match($uuidPattern, $originGeoRaw)) {
            throw new RuntimeException('شناسهٔ مکان انتخاب‌شده برای مبدأ معتبر نیست.');
        }
        $originGeo = $originGeoRaw;
    }
    $destGeo = null;
    if ($destGeoRaw !== '') {
        if (!preg_match($uuidPattern, $destGeoRaw)) {
            throw new RuntimeException('شناسهٔ مکان انتخاب‌شده برای مقصد معتبر نیست.');
        }
        $destGeo = $destGeoRaw;
    }
    $normOrigin = preg_replace('/\s+/u', ' ', mb_strtolower($origin, 'UTF-8')) ?? mb_strtolower($origin, 'UTF-8');
    $normDest = preg_replace('/\s+/u', ' ', mb_strtolower($destination, 'UTF-8')) ?? mb_strtolower($destination, 'UTF-8');
    if (($originGeo !== null && $destGeo !== null && $originGeo === $destGeo)
        || (($originGeo === null || $destGeo === null) && $normOrigin === $normDest)) {
        throw new RuntimeException('مبدأ و مقصد نمی‌توانند یکسان باشند.');
    }
    $outboundWaypoints = fleet_parse_waypoints_input($input, 'outbound_waypoints', 'outbound_waypoint_texts');
    $returnWaypoints = $returnRequired ? fleet_parse_waypoints_input($input, 'return_waypoints', 'return_waypoint_texts') : [];
    $originKey = $originGeo !== null ? ('geo:' . $originGeo) : ('txt:' . $normOrigin);
    $destKey = $destGeo !== null ? ('geo:' . $destGeo) : ('txt:' . $normDest);
    $allWaypointGeos = [];
    foreach (array_merge($outboundWaypoints, $returnWaypoints) as $wp) {
        if ($wp['key'] === $originKey || $wp['key'] === $destKey) {
            throw new RuntimeException('توقف میانی نباید با مبدأ یا مقصد نهایی یکسان باشد.');
        }
        if ($wp['geo_ref'] !== null) $allWaypointGeos[] = $wp['geo_ref'];
    }
    $allWaypointGeos = array_values(array_unique($allWaypointGeos));
    $pdo = db();
    // Resolve any public OSM waypoint labels OUTSIDE the database transaction.
    $waypointTitles = $allWaypointGeos ? fleet_request_geo_labels($pdo, $allWaypointGeos) : [];
    $orgId = (int) ($user['org_unit_id'] ?? 0);
    if ($orgId <= 0) {
        $userOrg = $pdo->prepare('SELECT org_unit_id FROM users WHERE id = ? AND is_active = 1 LIMIT 1');
        $userOrg->execute([(int) $user['id']]);
        $orgId = (int) ($userOrg->fetchColumn() ?: 0);
    }
    $orgId = $orgId > 0 ? $orgId : null;
    $orgName = null;
    if ($orgId) {
        $oq = $pdo->prepare('SELECT name FROM org_units WHERE id = ? AND is_active = 1 LIMIT 1');
        $oq->execute([$orgId]);
        $orgName = $oq->fetchColumn() ?: null;
    }
    [$priority, $ruleVersion] = fleet_priority_snapshot($orgId, $urgency);
    $pdo->beginTransaction();
    try {
        if ($destGeo !== null) {
            $destCheck = $pdo->prepare('SELECT id FROM fleet_destinations WHERE geo_ref = ? AND is_active = 1 LIMIT 1');
            $destCheck->execute([$destGeo]);
            if (!$destCheck->fetchColumn()) throw new RuntimeException('مقصد انتخاب‌شده فعال یا ثبت‌شده نیست.');
        }
        if ($originGeo !== null) {
            $originCheck = $pdo->prepare('SELECT id FROM fleet_destinations WHERE geo_ref = ? AND is_active = 1 LIMIT 1');
            $originCheck->execute([$originGeo]);
            if (!$originCheck->fetchColumn()) throw new RuntimeException('مبدأ انتخاب‌شده در فهرست مکان‌های سازمانی فعال ثبت نشده است.');
        }
        $requestNo = 'FL-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
        $q = $pdo->prepare('INSERT INTO fleet_requests (request_no, requester_user_id, requester_name_snapshot, org_unit_id, org_unit_name_snapshot, priority_snapshot, priority_rule_version, urgency, required_at, return_required, return_at, purpose, passenger_count, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $q->execute([$requestNo, (int) $user['id'], (string) ($user['full_name'] ?? $user['username']), $orgId, $orgName, $priority, $ruleVersion, $urgency, $requiredAt, $returnRequired, $returnAt, $purpose, count($passengerNames), 'submitted']);
        $requestId = (int) $pdo->lastInsertId();
        $stopRows = [];
        $sequence = 1;
        $stopRows[] = ['sequence_no' => $sequence++, 'stop_type' => 'pickup', 'geo_ref' => $originGeo, 'target_at' => $requiredAt, 'notes' => $origin];
        foreach ($outboundWaypoints as $wp) {
            $wpLabel = $wp['label'] ?? ($wp['geo_ref'] !== null ? ($waypointTitles[$wp['geo_ref']] ?? 'توقف میانی') : 'توقف میانی');
            $stopRows[] = ['sequence_no' => $sequence++, 'stop_type' => 'waypoint', 'geo_ref' => $wp['geo_ref'], 'target_at' => null, 'notes' => $wpLabel];
        }
        $stopRows[] = ['sequence_no' => $sequence++, 'stop_type' => 'dropoff', 'geo_ref' => $destGeo, 'target_at' => null, 'notes' => $destination];
        if ($returnRequired) {
            $stopRows[] = ['sequence_no' => $sequence++, 'stop_type' => 'pickup', 'geo_ref' => $destGeo, 'target_at' => $returnAt, 'notes' => $destination];
            foreach ($returnWaypoints as $wp) {
                $wpLabel = $wp['label'] ?? ($wp['geo_ref'] !== null ? ($waypointTitles[$wp['geo_ref']] ?? 'توقف میانی') : 'توقف میانی');
                $stopRows[] = ['sequence_no' => $sequence++, 'stop_type' => 'waypoint', 'geo_ref' => $wp['geo_ref'], 'target_at' => null, 'notes' => $wpLabel];
            }
            $stopRows[] = ['sequence_no' => $sequence++, 'stop_type' => 'dropoff', 'geo_ref' => $originGeo, 'target_at' => null, 'notes' => $origin];
        }
        fleet_validate_request_stop_sequence($stopRows, (bool) $returnRequired);
        $sq = $pdo->prepare('INSERT INTO fleet_request_stops (request_id, sequence_no, stop_type, geo_ref, target_at, notes) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($stopRows as $stopRow) {
            $sq->execute([$requestId, (int) $stopRow['sequence_no'], (string) $stopRow['stop_type'], $stopRow['geo_ref'], $stopRow['target_at'], (string) $stopRow['notes']]);
        }
        $pq = $pdo->prepare('INSERT INTO fleet_request_passengers (request_id, user_id, full_name_snapshot, passenger_kind, status) VALUES (?, ?, ?, ?, ?)');
        foreach ($passengerNames as $i => $name) {
            $pq->execute([$requestId, $i === 0 && mb_strtolower($name, 'UTF-8') === mb_strtolower((string) ($user['full_name'] ?? ''), 'UTF-8') ? (int) $user['id'] : null, $name, 'employee', 'planned']);
        }
        fleet_request_event($pdo, $requestId, (int) $user['id'], 'request_submitted', null, 'submitted');
        fleet_audit($pdo, (int) $user['id'], 'request', $requestId, 'request_submitted', ['request_no' => $requestNo, 'passengers' => count($passengerNames), 'urgency' => $urgency]);
        $pdo->commit();
        return $requestId;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_save_vehicle(array $user, array $input): int
{
    if (!user_can($user, 'fleet.vehicle.manage')) throw new RuntimeException('مجوز مدیریت خودروها را ندارید.');
    $code = strtoupper(trim(fleet_normalize_digits((string) ($input['vehicle_code'] ?? ''))));
    $plate = trim((string) ($input['plate_number'] ?? ''));
    $type = trim((string) ($input['vehicle_type'] ?? ''));
    $rawSeat = (int) ($input['seat_capacity'] ?? 0);
    $rawOperational = array_key_exists('operational_capacity', $input) && trim((string) $input['operational_capacity']) !== ''
        ? (int) $input['operational_capacity']
        : $rawSeat;
    if ($rawSeat < 1 || $rawSeat > 60) throw new RuntimeException('ظرفیت صندلی خودرو باید بین ۱ تا ۶۰ نفر باشد.');
    if ($rawOperational < 1 || $rawOperational > $rawSeat) throw new RuntimeException('ظرفیت عملیاتی خودرو باید بین ۱ و حداکثر برابر ظرفیت صندلی باشد.');
    $seat = $rawSeat;
    $operational = $rawOperational;
    $rawYear = trim(fleet_normalize_digits((string) ($input['model_year'] ?? '')));
    $modelYear = null;
    if ($rawYear !== '') {
        if (!ctype_digit($rawYear) || (int) $rawYear < 1350 || (int) $rawYear > 2100) {
            throw new RuntimeException('سال ساخت خودرو معتبر نیست (بازه مجاز ۱۳۵۰ تا ۲۱۰۰).');
        }
        $modelYear = (int) $rawYear;
    }
    if (!preg_match('/^[A-Z0-9_-]{2,40}$/', $code) || $plate === '' || $type === '') throw new RuntimeException('کد خودرو، پلاک و نوع خودرو الزامی است.');
    $plateKey = mb_strtoupper(preg_replace('/\\s+/u', '', $plate) ?? $plate, 'UTF-8');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $dupCode = $pdo->prepare('SELECT id FROM fleet_vehicles WHERE vehicle_code = ? LIMIT 1 FOR UPDATE');
        $dupCode->execute([$code]);
        if ($dupCode->fetchColumn()) {
            throw new RuntimeException('کد خودرو «' . $code . '» قبلاً ثبت شده است.');
        }
        $dupPlate = $pdo->prepare('SELECT vehicle_code FROM fleet_vehicles WHERE plate_number_key = ? LIMIT 1 FOR UPDATE');
        $dupPlate->execute([mb_substr($plateKey, 0, 40, 'UTF-8')]);
        $dupPlateCode = $dupPlate->fetchColumn();
        if ($dupPlateCode !== false) {
            throw new RuntimeException('شماره پلاک «' . $plate . '» قبلاً برای خودروی ' . $dupPlateCode . ' ثبت شده است.');
        }
        $q = $pdo->prepare('INSERT INTO fleet_vehicles (vehicle_code, plate_number, plate_number_key, vehicle_type, make, model, model_year, seat_capacity, operational_capacity, status, notes, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $q->execute([$code, mb_substr($plate, 0, 40, 'UTF-8'), mb_substr($plateKey, 0, 40, 'UTF-8'), mb_substr($type, 0, 40, 'UTF-8'), mb_substr(trim((string) ($input['make'] ?? '')), 0, 100, 'UTF-8') ?: null, mb_substr(trim((string) ($input['model'] ?? '')), 0, 100, 'UTF-8') ?: null, $modelYear, $seat, $operational, 'active', mb_substr(trim((string) ($input['notes'] ?? '')), 0, 1000, 'UTF-8') ?: null, (int) $user['id']]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO fleet_vehicle_status_history (vehicle_id, status, started_at, note, changed_by) VALUES (?, 'active', NOW(), 'ثبت اولیه خودرو', ?)")->execute([$id, (int) $user['id']]);
        fleet_audit($pdo, (int) $user['id'], 'vehicle', $id, 'vehicle_created', ['vehicle_code' => $code, 'plate_number' => $plate, 'operational_capacity' => $operational]);
        $pdo->commit();
        return $id;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw fleet_friendly_db_exception($e, 'ثبت خودرو به‌دلیل خطای پایگاه‌داده انجام نشد.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_set_vehicle_status(array $user, int $vehicleId, string $status, string $reason): void
{
    if (!user_can($user, 'fleet.vehicle.manage')) throw new RuntimeException('مجوز تغییر وضعیت خودرو را ندارید.');
    if (!in_array($status, ['active', 'maintenance', 'inactive'], true) || trim($reason) === '') throw new RuntimeException('وضعیت جدید و علت تغییر الزامی است.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT status, is_active, vehicle_code FROM fleet_vehicles WHERE id = ? FOR UPDATE');
        $q->execute([$vehicleId]);
        $vehicle = $q->fetch(PDO::FETCH_ASSOC);
        if (!$vehicle || (int) $vehicle['is_active'] !== 1) throw new RuntimeException('خودروی فعال پیدا نشد.');
        if ((string) $vehicle['status'] === $status) throw new RuntimeException('وضعیت خودرو از قبل همین مقدار است.');
        if ($status !== 'active') {
            $reservation = $pdo->prepare("SELECT id FROM fleet_vehicle_reservations WHERE vehicle_id = ? AND status IN ('active','confirmed') AND ends_at > NOW() LIMIT 1 FOR UPDATE");
            $reservation->execute([$vehicleId]);
            if ($reservation->fetchColumn()) throw new RuntimeException('برای این خودرو رزرو جاری یا آینده وجود دارد؛ ابتدا مأموریت/سرویس و رزروهای آن را تعیین تکلیف کنید.');
        }
        $pdo->prepare('UPDATE fleet_vehicle_status_history SET ended_at = NOW() WHERE vehicle_id = ? AND ended_at IS NULL')->execute([$vehicleId]);
        $pdo->prepare('UPDATE fleet_vehicles SET status = ? WHERE id = ?')->execute([$status, $vehicleId]);
        $pdo->prepare('INSERT INTO fleet_vehicle_status_history (vehicle_id, status, started_at, note, changed_by) VALUES (?, ?, NOW(), ?, ?)')->execute([$vehicleId, $status, mb_substr(trim($reason), 0, 500, 'UTF-8'), (int) $user['id']]);
        fleet_audit($pdo, (int) $user['id'], 'vehicle', $vehicleId, 'vehicle_status_changed', ['from' => (string) $vehicle['status'], 'to' => $status], $reason);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_save_driver(array $user, array $input): int
{
    if (!user_can($user, 'fleet.driver.manage')) throw new RuntimeException('مجوز مدیریت رانندگان را ندارید.');
    $userId = (int) ($input['user_id'] ?? 0);
    $vehicleId = (int) ($input['vehicle_id'] ?? 0);
    if ($userId <= 0 || $vehicleId <= 0) throw new RuntimeException('انتخاب کاربر و خودروی ثابت الزامی است.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $uq = $pdo->prepare('SELECT id, full_name, username FROM users WHERE id = ? AND is_active = 1 FOR UPDATE');
        $uq->execute([$userId]);
        if (!$uq->fetch(PDO::FETCH_ASSOC)) throw new RuntimeException('کاربر انتخاب‌شده فعال نیست.');
        $vq = $pdo->prepare("SELECT id, vehicle_code FROM fleet_vehicles WHERE id = ? AND is_active = 1 AND status = 'active' FOR UPDATE");
        $vq->execute([$vehicleId]);
        if (!$vq->fetch(PDO::FETCH_ASSOC)) throw new RuntimeException('خودروی انتخاب‌شده فعال نیست.');
        $dq = $pdo->prepare('SELECT id FROM fleet_drivers WHERE user_id = ? LIMIT 1');
        $dq->execute([$userId]);
        if ($dq->fetchColumn()) throw new RuntimeException('این کاربر قبلاً به‌عنوان راننده ثبت شده است.');
        $other = $pdo->prepare('SELECT id FROM fleet_drivers WHERE default_vehicle_id = ? LIMIT 1');
        $other->execute([$vehicleId]);
        if ($other->fetchColumn()) throw new RuntimeException('این خودرو قبلاً خودروی ثابت راننده دیگری است.');
        $q = $pdo->prepare('INSERT INTO fleet_drivers (user_id, default_vehicle_id, is_active, created_by) VALUES (?, ?, 1, ?)');
        $q->execute([$userId, $vehicleId, (int) $user['id']]);
        $id = (int) $pdo->lastInsertId();
        $h = $pdo->prepare('INSERT INTO fleet_driver_vehicle_history (driver_id, vehicle_id, starts_at, change_reason, approved_by, created_by) VALUES (?, ?, ?, ?, ?, ?)');
        $h->execute([$id, $vehicleId, fleet_now(), 'خودروی ثابت اولیه', (int) $user['id'], (int) $user['id']]);
        fleet_audit($pdo, (int) $user['id'], 'driver', $id, 'driver_created', ['user_id' => $userId, 'vehicle_id' => $vehicleId]);
        $pdo->commit();
        return $id;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw fleet_friendly_db_exception($e, 'ثبت راننده به‌دلیل خطای پایگاه‌داده انجام نشد.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_change_driver_vehicle(array $user, int $driverId, int $vehicleId, string $reason): void
{
    if (!user_can($user, 'fleet.driver.manage')) throw new RuntimeException('مجوز تغییر خودروی ثابت راننده را ندارید.');
    if ($driverId <= 0 || $vehicleId <= 0 || trim($reason) === '') throw new RuntimeException('راننده، خودروی جدید و علت تغییر الزامی است.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $driverQ = $pdo->prepare('SELECT d.default_vehicle_id, d.is_active, u.is_active AS user_active FROM fleet_drivers d JOIN users u ON u.id=d.user_id WHERE d.id=? FOR UPDATE');
        $driverQ->execute([$driverId]);
        $driver = $driverQ->fetch(PDO::FETCH_ASSOC);
        if (!$driver || (int) $driver['is_active'] !== 1 || (int) $driver['user_active'] !== 1) throw new RuntimeException('راننده یا حساب کاربری او فعال نیست.');
        if ((int) $driver['default_vehicle_id'] === $vehicleId) throw new RuntimeException('خودروی انتخاب‌شده از قبل خودروی ثابت همین راننده است.');
        $vehicleQ = $pdo->prepare("SELECT id FROM fleet_vehicles WHERE id=? AND is_active=1 AND status='active' FOR UPDATE");
        $vehicleQ->execute([$vehicleId]);
        if (!$vehicleQ->fetchColumn()) throw new RuntimeException('خودروی جدید فعال و آماده تخصیص نیست.');
        $ownerQ = $pdo->prepare('SELECT id FROM fleet_drivers WHERE default_vehicle_id=? AND id<>? LIMIT 1 FOR UPDATE');
        $ownerQ->execute([$vehicleId, $driverId]);
        if ($ownerQ->fetchColumn()) throw new RuntimeException('خودروی جدید خودروی ثابت راننده دیگری است.');
        foreach ([['fleet_driver_reservations', 'driver_id', $driverId], ['fleet_vehicle_reservations', 'vehicle_id', $vehicleId], ['fleet_vehicle_reservations', 'vehicle_id', (int) $driver['default_vehicle_id']]] as [$table, $column, $id]) {
            $reservation = $pdo->prepare("SELECT id FROM $table WHERE $column=? AND status IN ('active','confirmed') AND ends_at>NOW() LIMIT 1 FOR UPDATE");
            $reservation->execute([$id]);
            if ($reservation->fetchColumn()) throw new RuntimeException('راننده یا یکی از خودروها رزرو جاری/آینده دارد؛ ابتدا برنامه منابع را تعیین تکلیف کنید.');
        }
        $pdo->prepare('UPDATE fleet_driver_vehicle_history SET ends_at=? WHERE driver_id=? AND ends_at IS NULL')->execute([fleet_now(), $driverId]);
        $pdo->prepare('INSERT INTO fleet_driver_vehicle_history (driver_id, vehicle_id, starts_at, change_reason, approved_by, created_by) VALUES (?, ?, ?, ?, ?, ?)')->execute([$driverId, $vehicleId, fleet_now(), mb_substr(trim($reason), 0, 500, 'UTF-8'), (int) $user['id'], (int) $user['id']]);
        $pdo->prepare('UPDATE fleet_drivers SET default_vehicle_id=? WHERE id=?')->execute([$vehicleId, $driverId]);
        fleet_audit($pdo, (int) $user['id'], 'driver', $driverId, 'default_vehicle_changed', ['from_vehicle_id' => (int) $driver['default_vehicle_id'], 'to_vehicle_id' => $vehicleId], $reason);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_assignment_replacement_candidates(array $user, int $assignmentId): array
{
    if (!user_can($user, 'fleet.dispatch.assign') || !user_can($user, 'fleet.dispatch.approve')) throw new RuntimeException('مجوز مشاهده پیشنهاد جایگزین راننده را ندارید.');
    $pdo = db();
    $q = $pdo->prepare("SELECT a.id, a.driver_id, a.vehicle_id, a.starts_at, a.ends_at, l.id AS mission_leg_id, l.mission_id FROM fleet_assignments a JOIN fleet_mission_legs l ON l.id=a.mission_leg_id JOIN fleet_missions m ON m.id=l.mission_id WHERE a.id=? AND a.status='approved' AND m.status IN ('assigned','in_progress')");
    $q->execute([$assignmentId]);
    $assignment = $q->fetch(PDO::FETCH_ASSOC);
    if (!$assignment) return [];
    $startsAt = (string) $assignment['starts_at'];
    $endsAt = (string) $assignment['ends_at'];
    $missionId = (int) $assignment['mission_id'];
    $passengerQ = $pdo->prepare("SELECT COUNT(*) FROM fleet_passenger_itinerary WHERE mission_leg_id=? AND status IN ('planned','boarded')");
    $passengerQ->execute([(int) $assignment['mission_leg_id']]);
    $passengerCount = (int) $passengerQ->fetchColumn();
    $restrictedQ = $pdo->prepare("SELECT DISTINCT d.id FROM fleet_mission_stops s JOIN fleet_destinations d ON d.geo_ref=s.geo_ref WHERE s.mission_leg_id=? AND d.is_active=1 AND d.is_restricted=1");
    $restrictedQ->execute([(int) $assignment['mission_leg_id']]);
    $restrictedIds = array_map('intval', $restrictedQ->fetchAll(PDO::FETCH_COLUMN));

    $requirePresence = substr($startsAt, 0, 10) === date('Y-m-d');
    $sql = "SELECT d.id AS driver_id, d.default_vehicle_id AS vehicle_id, u.full_name, v.vehicle_code, v.plate_number, v.operational_capacity
            FROM fleet_drivers d
            JOIN users u ON u.id = d.user_id
            JOIN fleet_vehicles v ON v.id = d.default_vehicle_id
            WHERE d.is_active = 1 AND u.is_active = 1 AND v.is_active = 1 AND v.status = 'active'
              AND v.operational_capacity >= ?
              AND d.id <> ?
              AND NOT EXISTS (
                  SELECT 1 FROM fleet_driver_reservations dr
                  WHERE dr.driver_id = d.id AND dr.status IN ('active','confirmed') AND dr.starts_at < ? AND dr.ends_at > ?
              )
              AND NOT EXISTS (
                  SELECT 1 FROM fleet_vehicle_reservations vr
                  WHERE vr.vehicle_id = v.id AND vr.status IN ('active','confirmed') AND vr.starts_at < ? AND vr.ends_at > ?
              )";
    $params = [$passengerCount, (int) $assignment['driver_id'], $endsAt, $startsAt, $endsAt, $startsAt];
    if ($requirePresence) {
        $sql .= " AND EXISTS (SELECT 1 FROM fleet_driver_presence pr WHERE pr.driver_id = d.id AND pr.work_date = DATE(?) AND pr.status = 'present')";
        $params[] = $startsAt;
    }
    $sql .= ' ORDER BY v.operational_capacity ASC, u.full_name ASC LIMIT 60';
    $driversQ = $pdo->prepare($sql);
    $driversQ->execute($params);
    $rows = $driversQ->fetchAll(PDO::FETCH_ASSOC);
    if (!$restrictedIds) return array_slice($rows, 0, 10);

    $candidates = [];
    foreach ($rows as $candidate) {
        $allowed = true;
        foreach ($restrictedIds as $destinationId) {
            if (!fleet_driver_has_restricted_access($pdo, (int) $candidate['driver_id'], $destinationId, $startsAt, $endsAt, $missionId)) {
                $allowed = false;
                break;
            }
        }
        if ($allowed) $candidates[] = $candidate;
        if (count($candidates) >= 10) break;
    }
    return $candidates;
}

function fleet_batch_replacement_candidates(array $user, array $assignmentIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $assignmentIds), static fn(int $id): bool => $id > 0)));
    if (!$ids) return [];
    $result = [];
    foreach ($ids as $id) {
        $result[$id] = fleet_assignment_replacement_candidates($user, $id);
    }
    return $result;
}

function fleet_reassign_assignment(array $user, int $assignmentId, int $driverId, string $reason): int
{
    if (!user_can($user, 'fleet.dispatch.assign') || !user_can($user, 'fleet.dispatch.approve')) throw new RuntimeException('مجوز تغییر تخصیص راننده را ندارید.');
    $reason = trim($reason);
    if ($assignmentId <= 0 || $driverId <= 0 || $reason === '') throw new RuntimeException('تخصیص، راننده جایگزین و علت تغییر الزامی است.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $assignmentQ = $pdo->prepare("SELECT a.*, l.mission_id FROM fleet_assignments a JOIN fleet_mission_legs l ON l.id=a.mission_leg_id JOIN fleet_missions m ON m.id=l.mission_id WHERE a.id=? AND m.status IN ('assigned','in_progress') FOR UPDATE");
        $assignmentQ->execute([$assignmentId]);
        $assignment = $assignmentQ->fetch(PDO::FETCH_ASSOC);
        if (!$assignment || $assignment['status'] !== 'approved') throw new RuntimeException('فقط تخصیص تأییدشده‌ای که هنوز شروع نشده قابل جایگزینی است.');
        if ((int) $assignment['driver_id'] === $driverId) throw new RuntimeException('راننده انتخاب‌شده همان راننده فعلی است.');
        $missionId = (int) $assignment['mission_id'];
        $missionLegId = (int) $assignment['mission_leg_id'];
        $startsAt = (string) $assignment['starts_at'];
        $endsAt = (string) $assignment['ends_at'];

        $driverQ = $pdo->prepare('SELECT d.default_vehicle_id, d.is_active, u.is_active AS user_active FROM fleet_drivers d JOIN users u ON u.id=d.user_id WHERE d.id=? FOR UPDATE');
        $driverQ->execute([$driverId]);
        $driver = $driverQ->fetch(PDO::FETCH_ASSOC);
        if (!$driver || (int) $driver['is_active'] !== 1 || (int) $driver['user_active'] !== 1) throw new RuntimeException('راننده جایگزین فعال نیست.');
        $vehicleId = (int) $driver['default_vehicle_id'];
        $vehicleQ = $pdo->prepare("SELECT operational_capacity FROM fleet_vehicles WHERE id=? AND is_active=1 AND status='active' FOR UPDATE");
        $vehicleQ->execute([$vehicleId]);
        $capacity = $vehicleQ->fetchColumn();
        $passengerQ = $pdo->prepare("SELECT COUNT(*) FROM fleet_passenger_itinerary WHERE mission_leg_id=? AND status IN ('planned','boarded')");
        $passengerQ->execute([$missionLegId]);
        $passengerCount = (int) $passengerQ->fetchColumn();
        if ($capacity === false || (int) $capacity < $passengerCount) throw new RuntimeException('خودروی ثابت راننده جایگزین ظرفیت کافی یا وضعیت فعال ندارد.');
        if (substr($startsAt, 0, 10) === date('Y-m-d')) {
            $presence = $pdo->prepare("SELECT status FROM fleet_driver_presence WHERE driver_id=? AND work_date=DATE(?) FOR UPDATE");
            $presence->execute([$driverId, $startsAt]);
            if ($presence->fetchColumn() !== 'present') throw new RuntimeException('راننده جایگزین برای امروز حاضر ثبت نشده است.');
        }
        foreach ([['fleet_driver_reservations','driver_id',$driverId],['fleet_vehicle_reservations','vehicle_id',$vehicleId]] as [$table,$column,$id]) {
            $conflict = $pdo->prepare("SELECT id FROM $table WHERE $column=? AND status IN ('active','confirmed') AND starts_at<? AND ends_at>? LIMIT 1 FOR UPDATE");
            $conflict->execute([$id, $endsAt, $startsAt]);
            if ($conflict->fetchColumn()) throw new RuntimeException('راننده یا خودروی جایگزین رزرو متعارض دارد.');
        }
        $restrictedQ = $pdo->prepare("SELECT DISTINCT d.id FROM fleet_mission_stops s JOIN fleet_destinations d ON d.geo_ref=s.geo_ref WHERE s.mission_leg_id=? AND d.is_active=1 AND d.is_restricted=1");
        $restrictedQ->execute([$missionLegId]);
        foreach (array_map('intval', $restrictedQ->fetchAll(PDO::FETCH_COLUMN)) as $destinationId) {
            if (!fleet_driver_has_restricted_access($pdo, $driverId, $destinationId, $startsAt, $endsAt, $missionId)) {
                throw new RuntimeException('راننده جایگزین مجوز یکی از مقصدهای محدود مأموریت را ندارد.');
            }
        }
        $oldDriverReservation = (int) $assignment['driver_reservation_id'];
        $oldVehicleReservation = (int) $assignment['vehicle_reservation_id'];
        $driverReservation = $pdo->prepare("INSERT INTO fleet_driver_reservations (driver_id, starts_at, ends_at, reservation_type, status, source_type, source_id, note, created_by) VALUES (?, ?, ?, 'mission', 'active', 'mission', ?, ?, ?)");
        $driverReservation->execute([$driverId, $startsAt, $endsAt, $missionId, 'جایگزینی راننده تخصیص ' . $assignmentId, (int) $user['id']]);
        $newDriverReservationId = (int) $pdo->lastInsertId();
        $vehicleReservation = $pdo->prepare("INSERT INTO fleet_vehicle_reservations (vehicle_id, starts_at, ends_at, reservation_type, status, source_type, source_id, note, created_by) VALUES (?, ?, ?, 'mission', 'active', 'mission', ?, ?, ?)");
        $vehicleReservation->execute([$vehicleId, $startsAt, $endsAt, $missionId, 'جایگزینی خودرو تخصیص ' . $assignmentId, (int) $user['id']]);
        $newVehicleReservationId = (int) $pdo->lastInsertId();

        // Preserve assignment history: mark the superseded assignment row as 'reassigned'
        // and create a brand-new active assignment linked to the new reservations.
        $pdo->prepare("UPDATE fleet_assignments SET status='reassigned' WHERE id=? AND status='approved'")->execute([$assignmentId]);
        $newAssign = $pdo->prepare("INSERT INTO fleet_assignments (mission_leg_id, driver_id, vehicle_id, driver_reservation_id, vehicle_reservation_id, status, starts_at, ends_at, approved_by, approved_at, created_by) VALUES (?, ?, ?, ?, ?, 'approved', ?, ?, ?, NOW(), ?)");
        $newAssign->execute([$missionLegId, $driverId, $vehicleId, $newDriverReservationId, $newVehicleReservationId, $startsAt, $endsAt, (int) $user['id'], (int) $user['id']]);
        $newAssignmentId = (int) $pdo->lastInsertId();

        // Re-point any pending passenger transfers targeting the superseded assignment on the same leg.
        $pdo->prepare("UPDATE fleet_passenger_transfers SET to_assignment_id = ?, to_driver_confirmed_at = NULL WHERE to_assignment_id = ? AND to_mission_leg_id = ? AND status = 'pending'")
            ->execute([$newAssignmentId, $assignmentId, $missionLegId]);

        $noteReason = mb_substr($reason, 0, 400, 'UTF-8');
        $pdo->prepare("UPDATE fleet_driver_reservations SET status='cancelled', note=LEFT(CONCAT(COALESCE(note,''), ' | جایگزینی: ', ?), 500) WHERE id=?")->execute([$noteReason, $oldDriverReservation]);
        $pdo->prepare("UPDATE fleet_vehicle_reservations SET status='cancelled', note=LEFT(CONCAT(COALESCE(note,''), ' | جایگزینی: ', ?), 500) WHERE id=?")->execute([$noteReason, $oldVehicleReservation]);

        fleet_audit(
            $pdo,
            (int) $user['id'],
            'assignment',
            $newAssignmentId,
            'assignment_driver_replaced',
            ['assignment_id' => $newAssignmentId, 'replaced_assignment_id' => $assignmentId, 'driver_id' => $driverId, 'vehicle_id' => $vehicleId],
            $reason,
            ['assignment_id' => $assignmentId, 'driver_id' => (int) $assignment['driver_id'], 'vehicle_id' => (int) $assignment['vehicle_id'], 'status' => 'approved']
        );
        $requests = $pdo->prepare("SELECT request_id FROM fleet_mission_requests WHERE mission_id=? AND status='active' ORDER BY request_id");
        $requests->execute([$missionId]);
        foreach ($requests->fetchAll(PDO::FETCH_COLUMN) as $requestId) {
            $statusQ = $pdo->prepare('SELECT status FROM fleet_requests WHERE id=?');
            $statusQ->execute([(int) $requestId]);
            $status = (string) ($statusQ->fetchColumn() ?: 'assigned');
            fleet_request_event($pdo, (int) $requestId, (int) $user['id'], 'assignment_driver_replaced', $status, $status, 'راننده/خودروی تخصیص‌یافته با تأیید مسئول ناوگان جایگزین شد.', ['old_assignment_id' => $assignmentId, 'new_assignment_id' => $newAssignmentId, 'driver_id' => $driverId, 'vehicle_id' => $vehicleId]);
        }
        $pdo->commit();
        return $newAssignmentId;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_set_presence(array $user, int $driverId, string $status, string $note = ''): void
{
    if (!user_can($user, 'fleet.driver.presence')) throw new RuntimeException('مجوز ثبت حضور رانندگان را ندارید.');
    if (!in_array($status, ['present', 'absent'], true)) throw new RuntimeException('وضعیت حضور معتبر نیست.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $driverCheck = $pdo->prepare('SELECT d.id FROM fleet_drivers d JOIN users u ON u.id = d.user_id WHERE d.id = ? AND d.is_active = 1 AND u.is_active = 1 FOR UPDATE');
        $driverCheck->execute([$driverId]);
        if (!$driverCheck->fetchColumn()) throw new RuntimeException('راننده فعال پیدا نشد.');
        $q = $pdo->prepare('INSERT INTO fleet_driver_presence (driver_id, work_date, status, reported_at, reported_by, note) VALUES (?, CURRENT_DATE(), ?, NOW(), ?, ?) ON DUPLICATE KEY UPDATE status = VALUES(status), reported_at = VALUES(reported_at), reported_by = VALUES(reported_by), note = VALUES(note)');
        $q->execute([$driverId, $status, (int) $user['id'], mb_substr($note, 0, 500, 'UTF-8') ?: null]);
        fleet_audit($pdo, (int) $user['id'], 'driver', $driverId, 'driver_presence_' . $status, ['status' => $status], $note);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_request_rows(array $user, string $view = 'own', string $status = '', string $search = '', int $limit = 250): array
{
    $ownOnly = !user_can_any($user, ['fleet.request.view_all', 'fleet.request.manage', 'fleet.dispatch.view']);
    $boundLimit = max(1, min(500, $limit));
    $sql = 'SELECT r.*, (SELECT COUNT(*) FROM fleet_request_passengers p WHERE p.request_id = r.id) AS passenger_total, (SELECT s.notes FROM fleet_request_stops s WHERE s.request_id = r.id AND s.stop_type = \'pickup\' ORDER BY s.sequence_no ASC LIMIT 1) AS origin_snapshot, (SELECT s.notes FROM fleet_request_stops s WHERE s.request_id = r.id AND s.stop_type = \'dropoff\' ORDER BY s.sequence_no ASC LIMIT 1) AS destination_snapshot FROM fleet_requests r';
    $where = [];
    $params = [];
    if ($ownOnly || $view === 'own') {
        $where[] = 'r.requester_user_id = ?';
        $params[] = (int) $user['id'];
    }
    $cleanStatus = trim($status);
    if ($cleanStatus !== '') {
        $where[] = 'r.status = ?';
        $params[] = $cleanStatus;
    }
    $cleanSearch = fleet_normalize_search_text($search);
    if ($cleanSearch !== '') {
        $rawSearch = trim($search);
        $likeNorm = '%' . fleet_like_escape($cleanSearch) . '%';
        $terms = [$likeNorm];
        if ($rawSearch !== '' && $rawSearch !== $cleanSearch) {
            $terms[] = '%' . fleet_like_escape($rawSearch) . '%';
        }
        $orParts = [];
        foreach ($terms as $like) {
            $orParts[] = "(r.request_no LIKE ? ESCAPE '\\\\' OR r.requester_name_snapshot LIKE ? ESCAPE '\\\\' OR r.org_unit_name_snapshot LIKE ? ESCAPE '\\\\' OR r.purpose LIKE ? ESCAPE '\\\\' OR EXISTS (SELECT 1 FROM fleet_request_stops s WHERE s.request_id = r.id AND s.notes LIKE ? ESCAPE '\\\\'))";
            array_push($params, $like, $like, $like, $like, $like);
        }
        $where[] = '(' . implode(' OR ', $orParts) . ')';
    }
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY r.priority_snapshot ASC, r.created_at ASC, r.required_at ASC LIMIT ' . $boundLimit;
    $q = db()->prepare($sql);
    $q->execute($params);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Loads mission rows with status/search filtering executed inside SQL BEFORE LIMIT
 * so older matching missions are never hidden by truncation.
 *
 * @return array<int, array<string, mixed>>
 */
function fleet_mission_rows(string $status = '', string $search = '', int $limit = 200): array
{
    $boundLimit = max(1, min(500, $limit));
    $sql = "SELECT m.id, m.mission_no, m.status, m.planned_start, m.planned_end, reqs.request_no, reqs.purpose, u.full_name AS driver_name, v.vehicle_code, v.plate_number,
                (SELECT COUNT(*) FROM fleet_mission_legs l2 WHERE l2.mission_id = m.id AND l2.status <> 'cancelled') AS leg_count
            FROM fleet_missions m
            LEFT JOIN (
                SELECT mr.mission_id,
                       GROUP_CONCAT(DISTINCT r.request_no ORDER BY r.request_no SEPARATOR ', ') AS request_no,
                       GROUP_CONCAT(DISTINCT r.purpose ORDER BY r.purpose SEPARATOR ' / ') AS purpose
                FROM fleet_mission_requests mr
                JOIN fleet_requests r ON r.id = mr.request_id
                GROUP BY mr.mission_id
            ) reqs ON reqs.mission_id = m.id
            LEFT JOIN (
                SELECT mission_id, MAX(sequence_no) AS sequence_no
                FROM fleet_mission_legs
                WHERE status <> 'cancelled'
                GROUP BY mission_id
            ) latest_leg ON latest_leg.mission_id = m.id
            LEFT JOIN fleet_mission_legs l ON l.mission_id = latest_leg.mission_id AND l.sequence_no = latest_leg.sequence_no
            LEFT JOIN fleet_assignments a ON a.mission_leg_id = l.id AND a.status IN ('approved','started','completed','cancelled')
            LEFT JOIN fleet_drivers d ON d.id = a.driver_id
            LEFT JOIN users u ON u.id = d.user_id
            LEFT JOIN fleet_vehicles v ON v.id = a.vehicle_id";
    $where = [];
    $params = [];
    $cleanStatus = trim($status);
    if ($cleanStatus !== '') {
        $where[] = 'm.status = ?';
        $params[] = $cleanStatus;
    }
    $cleanSearch = fleet_normalize_search_text($search);
    if ($cleanSearch !== '') {
        $rawSearch = trim($search);
        $terms = ['%' . fleet_like_escape($cleanSearch) . '%'];
        if ($rawSearch !== '' && $rawSearch !== $cleanSearch) {
            $terms[] = '%' . fleet_like_escape($rawSearch) . '%';
        }
        $orParts = [];
        foreach ($terms as $like) {
            $orParts[] = "(m.mission_no LIKE ? ESCAPE '\\\\' OR reqs.request_no LIKE ? ESCAPE '\\\\' OR reqs.purpose LIKE ? ESCAPE '\\\\' OR u.full_name LIKE ? ESCAPE '\\\\' OR v.vehicle_code LIKE ? ESCAPE '\\\\' OR v.plate_number LIKE ? ESCAPE '\\\\')";
            array_push($params, $like, $like, $like, $like, $like, $like);
        }
        $where[] = '(' . implode(' OR ', $orParts) . ')';
    }
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY m.planned_start DESC, m.id DESC LIMIT ' . $boundLimit;
    $q = db()->prepare($sql);
    $q->execute($params);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Validate request stops against active fleet destinations or public OSM places.
 * Private home points are intentionally excluded from ordinary request routing.
 */
function fleet_request_geo_refs_resolved(PDO $pdo, array $geoRefs, bool $allowManual = false): bool
{
    $refs = array_values(array_unique(array_filter(array_map(
        static fn($ref): string => strtolower(trim((string) $ref)),
        $geoRefs
    ), static fn(string $ref): bool => $ref !== '')));
    if ($allowManual) {
        if ($refs === []) return true;
    } elseif (count($refs) < 2) {
        return false;
    }

    $marks = implode(',', array_fill(0, count($refs), '?'));
    $query = $pdo->prepare("SELECT geo_ref FROM fleet_destinations WHERE is_active = 1 AND geo_ref IN ($marks)");
    $query->execute($refs);
    $known = array_fill_keys(array_map(
        static fn($ref): string => strtolower((string) $ref),
        $query->fetchAll(PDO::FETCH_COLUMN)
    ), true);

    $unresolved = array_values(array_filter($refs, static fn(string $ref): bool => !isset($known[$ref])));
    if ($unresolved !== []) {
        if (!function_exists('fleet_geo_configured') || !fleet_geo_configured()
            || !function_exists('fleet_geo_resolve_public')) {
            return false;
        }
        try {
            $public = fleet_geo_resolve_public($unresolved);
        } catch (Throwable $e) {
            error_log('[fleet] public route-stop validation unavailable: ' . $e->getMessage());
            return false;
        }
        foreach (($public['items'] ?? []) as $item) {
            if (is_array($item) && isset($item['geo_ref'])) {
                $known[strtolower((string) $item['geo_ref'])] = true;
            }
        }
    }

    foreach ($refs as $ref) {
        if (!isset($known[$ref])) return false;
    }
    return true;
}

function fleet_request_geo_labels(PDO $pdo, array $geoRefs): array
{
    $refs = array_values(array_unique(array_filter(array_map(
        static fn($ref): string => strtolower(trim((string) $ref)),
        $geoRefs
    ), static fn(string $ref): bool => $ref !== '')));
    if (!$refs) return [];
    $marks = implode(',', array_fill(0, count($refs), '?'));
    $query = $pdo->prepare("SELECT geo_ref, title FROM fleet_destinations WHERE is_active = 1 AND geo_ref IN ($marks)");
    $query->execute($refs);
    $labels = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $labels[strtolower((string) $row['geo_ref'])] = mb_substr((string) $row['title'], 0, 190, 'UTF-8');
    }
    $missing = array_values(array_filter($refs, static fn(string $ref): bool => !isset($labels[$ref])));
    if ($missing !== []) {
        if (!function_exists('fleet_geo_configured') || !fleet_geo_configured()
            || !function_exists('fleet_geo_resolve_public')) {
            throw new RuntimeException('یکی از توقف‌های میانی در مقصدهای ناوگان ثبت نشده و سرویس مکان عمومی نیز در دسترس نیست.');
        }
        try {
            $public = fleet_geo_resolve_public($missing);
        } catch (Throwable $e) {
            error_log('[fleet] public waypoint label resolution failed: ' . $e->getMessage());
            throw new RuntimeException('اعتبارسنجی یکی از توقف‌های میانی روی نقشه انجام نشد.');
        }
        foreach (($public['items'] ?? []) as $item) {
            if (is_array($item) && isset($item['geo_ref']) && isset($item['label'])) {
                $ref = strtolower((string) $item['geo_ref']);
                if (in_array($ref, $missing, true) && trim((string) $item['label']) !== '') {
                    $labels[$ref] = mb_substr(trim((string) $item['label']), 0, 190, 'UTF-8');
                }
            }
        }
    }
    foreach ($refs as $ref) {
        if (!isset($labels[$ref]) || $labels[$ref] === '') {
            throw new RuntimeException('یکی از توقف‌های میانی مکان عمومی معتبر یا مقصد فعال ناوگان نیست.');
        }
    }
    return $labels;
}

function fleet_suggest_for_request(array $user, int $requestId): int
{
    if (!user_can($user, 'fleet.dispatch.assign')) throw new RuntimeException('مجوز پیشنهاد تخصیص ندارید.');
    $pdo = db();
    // Phase 1 (outside InnoDB FOR UPDATE transaction): pre-read stops and execute any Geo/Valhalla HTTP calls.
    $preReqQ = $pdo->prepare('SELECT id, status, return_required FROM fleet_requests WHERE id = ? LIMIT 1');
    $preReqQ->execute([$requestId]);
    $preReq = $preReqQ->fetch(PDO::FETCH_ASSOC);
    if (!$preReq || !in_array($preReq['status'], ['submitted', 'approved'], true)) {
        throw new RuntimeException('درخواست برای تخصیص آماده نیست.');
    }
    $preStopsQ = $pdo->prepare('SELECT sequence_no, stop_type, geo_ref, notes FROM fleet_request_stops WHERE request_id = ? ORDER BY sequence_no');
    $preStopsQ->execute([$requestId]);
    $preStops = $preStopsQ->fetchAll(PDO::FETCH_ASSOC);
    fleet_validate_request_stop_sequence($preStops, (bool) $preReq['return_required']);
    $preSignature = fleet_stops_signature($preStops);
    $preHasManual = false;
    $preGeoRefs = [];
    foreach ($preStops as $stop) {
        $g = strtolower(trim((string) ($stop['geo_ref'] ?? '')));
        if ($g === '') $preHasManual = true;
        else $preGeoRefs[] = $g;
    }
    $geoRefsResolved = fleet_request_geo_refs_resolved($pdo, $preGeoRefs, $preHasManual);
    $routeEval = fleet_evaluate_route_feasibility($preGeoRefs, $geoRefsResolved, 'request ' . $requestId, 'auto', $preHasManual);
    $routeStatus = $routeEval['route_status'];
    $routeResult = $routeEval['route_result'];
    $strictRouting = fleet_is_strict_routing();
    $defaultMinutes = fleet_default_trip_minutes();

    // Phase 2: short atomic transaction without external HTTP I/O.
    $pdo->beginTransaction();
    try {
        $rq = $pdo->prepare('SELECT * FROM fleet_requests WHERE id = ? FOR UPDATE');
        $rq->execute([$requestId]);
        $request = $rq->fetch(PDO::FETCH_ASSOC);
        if (!$request || !in_array($request['status'], ['submitted', 'approved'], true)) throw new RuntimeException('درخواست برای تخصیص آماده نیست.');
        $start = (string) $request['required_at'];
        if ($start <= fleet_now()) throw new RuntimeException('زمان درخواست گذشته است؛ زمان درخواست را اصلاح کنید.');
        $end = $request['return_required'] && !empty($request['return_at'])
            ? (string) $request['return_at']
            : date('Y-m-d H:i:s', strtotime($start . ' + ' . $defaultMinutes . ' minutes'));
        if ($end <= $start) $end = date('Y-m-d H:i:s', strtotime($start . ' + ' . $defaultMinutes . ' minutes'));
        $passengers = (int) $request['passenger_count'];
        $stopsQ = $pdo->prepare('SELECT sequence_no, stop_type, geo_ref, notes FROM fleet_request_stops WHERE request_id = ? ORDER BY sequence_no');
        $stopsQ->execute([$requestId]);
        $requestStops = $stopsQ->fetchAll(PDO::FETCH_ASSOC);
        fleet_validate_request_stop_sequence($requestStops, (bool) $request['return_required']);
        if (fleet_stops_signature($requestStops) !== $preSignature) {
            throw new RuntimeException('مسیر درخواست هم‌زمان ویرایش شد؛ لطفاً دوباره پیشنهاد تخصیص بگیرید.');
        }
        $geoRefs = array_values(array_filter(array_map(static fn(array $stop): string => strtolower(trim((string) ($stop['geo_ref'] ?? ''))), $requestStops)));
        $driversQ = $pdo->query("SELECT d.id AS driver_id, d.user_id, d.default_vehicle_id, v.vehicle_code, v.plate_number, v.seat_capacity, v.operational_capacity, u.full_name FROM fleet_drivers d JOIN fleet_vehicles v ON v.id = d.default_vehicle_id JOIN users u ON u.id = d.user_id WHERE d.is_active = 1 AND v.is_active = 1 AND v.status = 'active' AND u.is_active = 1 ORDER BY d.id");
        $drivers = $driversQ->fetchAll(PDO::FETCH_ASSOC);
        fleet_supersede_planning_missions($pdo, [$requestId], (int) $user['id'], 'جایگزینی خودکار با پیشنهاد تخصیص جدید');
        $missionNo = 'FM-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
        $mq = $pdo->prepare("INSERT INTO fleet_missions (mission_no, status, planned_start, planned_end, created_by, dispatcher_note) VALUES (?, 'planning', ?, ?, ?, ?)");
        $mq->execute([$missionNo, $start, $end, (int) $user['id'], 'پیشنهاد تخصیص برای درخواست ' . $request['request_no']]);
        $missionId = (int) $pdo->lastInsertId();
        $linkProposal = $pdo->prepare("INSERT INTO fleet_mission_requests (mission_id, request_id, status) VALUES (?, ?, 'proposed')");
        $linkProposal->execute([$missionId, $requestId]);
        $lq = $pdo->prepare("INSERT INTO fleet_mission_legs (mission_id, sequence_no, status, planned_start, planned_end) VALUES (?, 1, 'planned', ?, ?)");
        $lq->execute([$missionId, $start, $end]);
        $restrictedIds = [];
        if ($geoRefs) {
            $marks = implode(',', array_fill(0, count($geoRefs), '?'));
            $destQ = $pdo->prepare("SELECT id FROM fleet_destinations WHERE geo_ref IN ($marks) AND is_restricted = 1 AND is_active = 1");
            $destQ->execute($geoRefs);
            $restrictedIds = array_map('intval', $destQ->fetchAll(PDO::FETCH_COLUMN));
        }
        $insert = $pdo->prepare('INSERT INTO fleet_assignment_candidates (mission_id, driver_id, vehicle_id, score, algorithm_version, eligible, rejection_codes_json, explanation_json, generated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($drivers as $driver) {
            $reasons = [];
            if (!$geoRefsResolved) {
                $reasons[] = 'route_point_unresolved_or_unregistered';
            } elseif ($routeStatus === 'ok') {
                if ((float) ($routeResult['duration_s'] ?? 0) > max(0, strtotime($end) - strtotime($start))) {
                    $reasons[] = 'route_duration_exceeds_window';
                }
            } elseif ($strictRouting) {
                $reasons[] = 'route_feasibility_unverified';
            }
            if ((int) $driver['operational_capacity'] < $passengers) $reasons[] = 'capacity';
            $presenceRequired = substr($start, 0, 10) === date('Y-m-d');
            if ($presenceRequired) {
                $pq = $pdo->prepare('SELECT status FROM fleet_driver_presence WHERE driver_id = ? AND work_date = CURRENT_DATE() LIMIT 1');
                $pq->execute([(int) $driver['driver_id']]);
                if ($pq->fetchColumn() !== 'present') $reasons[] = 'not_present_today';
            }
            $dr = $pdo->prepare("SELECT COUNT(*) FROM fleet_driver_reservations WHERE driver_id = ? AND status IN ('active','confirmed') AND starts_at < ? AND ends_at > ?");
            $dr->execute([(int) $driver['driver_id'], $end, $start]);
            if ((int) $dr->fetchColumn() > 0) $reasons[] = 'driver_reserved';
            $vr = $pdo->prepare("SELECT COUNT(*) FROM fleet_vehicle_reservations WHERE vehicle_id = ? AND status IN ('active','confirmed') AND starts_at < ? AND ends_at > ?");
            $vr->execute([(int) $driver['default_vehicle_id'], $end, $start]);
            if ((int) $vr->fetchColumn() > 0) $reasons[] = 'vehicle_reserved';
            foreach ($restrictedIds as $destId) {
                if (!fleet_driver_has_restricted_access($pdo, (int) $driver['driver_id'], $destId, $start, $end, $missionId)) {
                    $reasons[] = 'restricted_destination:' . $destId;
                }
            }
            $score = max(0, ((int) $driver['operational_capacity'] - $passengers) * 1000 + ((int) $driver['seat_capacity'] - (int) $driver['operational_capacity']) * 10);
            $explanation = [
                'capacity_fit' => $score,
                'passenger_count' => $passengers,
                'start' => $start,
                'end' => $end,
                'route_status' => $routeStatus,
                'route_mode' => $routeEval['route_mode'],
                'strict_routing' => $strictRouting,
                'route_distance_m' => $routeResult['distance_m'] ?? null,
                'route_duration_s' => $routeResult['duration_s'] ?? null,
                'route_warning' => $routeEval['warning'],
                'route_score' => null,
                'note' => $routeStatus === 'ok'
                    ? 'مسافت و زمان رانندگی با موتور آفلاین Valhalla محاسبه شد.'
                    : ($routeStatus === 'manual_address'
                        ? ($strictRouting
                            ? 'نشانی دستی دارد و حالت مسیریابی سخت‌گیرانه فعال است؛ گزینه غیرقابل‌تأیید علامت‌گذاری شد.'
                            : 'نشانی دستی: پیشنهاد بر اساس ظرفیت خودرو، حضور راننده، عدم تداخل رزرو و مجوزها بررسی شده است.')
                        : ($strictRouting
                            ? 'سرویس مسیر در دسترس نیست و حالت مسیریابی سخت‌گیرانه فعال است؛ گزینه غیرقابل‌تأیید علامت‌گذاری شد.'
                            : 'بدون نقشه آفلاین: پیشنهاد بر اساس ظرفیت خودرو، حضور راننده، عدم تداخل رزرو و مجوزها بررسی شده است.'))
            ];
            $algoVersion = $routeStatus === 'ok' ? 'fleet-v3-valhalla' : 'fleet-v3-capacity-fallback';
            $insert->execute([$missionId, (int) $driver['driver_id'], (int) $driver['default_vehicle_id'], $score, $algoVersion, $reasons ? 0 : 1, $reasons ? json_encode(array_values(array_unique($reasons)), JSON_UNESCAPED_UNICODE) : null, json_encode($explanation, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), fleet_now()]);
        }
        fleet_audit($pdo, (int) $user['id'], 'mission', $missionId, 'assignment_candidates_generated', [
            'request_id' => $requestId,
            'candidate_count' => count($drivers),
            'route_status' => $routeStatus,
            'route_mode' => $routeEval['route_mode'],
            'strict_routing' => $strictRouting,
        ]);
        $pdo->commit();
        return $missionId;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_suggest_grouped_requests(array $user, array $rawRequestIds): int
{
    if (!user_can($user, 'fleet.dispatch.assign')) throw new RuntimeException('مجوز پیشنهاد تجمیع درخواست‌ها را ندارید.');
    $requestIds = array_values(array_unique(array_filter(array_map('intval', $rawRequestIds), static fn(int $id): bool => $id > 0)));
    sort($requestIds, SORT_NUMERIC);
    if (count($requestIds) < 2 || count($requestIds) > 10) throw new RuntimeException('برای تجمیع باید بین ۲ تا ۱۰ درخواست انتخاب کنید.');
    $pdo = db();
    // Pre-read first request stops and execute external Geo/Valhalla checks OUTSIDE the transaction.
    $preFirstStopsQ = $pdo->prepare('SELECT sequence_no, stop_type, geo_ref, notes FROM fleet_request_stops WHERE request_id = ? ORDER BY sequence_no');
    $preFirstStopsQ->execute([$requestIds[0]]);
    $preFirstStops = $preFirstStopsQ->fetchAll(PDO::FETCH_ASSOC);
    $preSignature = fleet_stops_signature($preFirstStops);
    $preHasManual = false;
    $preRouteRefs = [];
    foreach ($preFirstStops as $s) {
        $g = strtolower(trim((string) ($s['geo_ref'] ?? '')));
        if ($g === '') $preHasManual = true;
        else $preRouteRefs[] = $g;
    }
    if (!fleet_request_geo_refs_resolved($pdo, $preRouteRefs, $preHasManual)) {
        throw new RuntimeException('یکی از مکان‌های ثبت‌شدهٔ مسیر گروه دیگر فعال یا معتبر نیست.');
    }
    $routeEval = fleet_evaluate_route_feasibility($preRouteRefs, true, 'grouped requests ' . implode(',', $requestIds), 'auto', $preHasManual);
    $routeStatus = $routeEval['route_status'];
    $routeResult = $routeEval['route_result'];
    $strictRouting = fleet_is_strict_routing();
    $defaultMinutes = fleet_default_trip_minutes();

    $pdo->beginTransaction();
    try {
        $requests = [];
        $requestQuery = $pdo->prepare('SELECT * FROM fleet_requests WHERE id = ? FOR UPDATE');
        $stopQuery = $pdo->prepare('SELECT sequence_no, stop_type, geo_ref, notes FROM fleet_request_stops WHERE request_id = ? ORDER BY sequence_no');
        foreach ($requestIds as $requestId) {
            $requestQuery->execute([$requestId]);
            $request = $requestQuery->fetch(PDO::FETCH_ASSOC);
            if (!$request || !in_array($request['status'], ['submitted', 'approved'], true)) throw new RuntimeException('یکی از درخواست‌های انتخاب‌شده دیگر در وضعیت قابل تخصیص نیست.');
            $stopQuery->execute([$requestId]);
            $stops = $stopQuery->fetchAll(PDO::FETCH_ASSOC);
            fleet_validate_request_stop_sequence($stops, (bool) $request['return_required']);
            $request['_stops'] = $stops;
            if ($requests) {
                $baseline = $requests[0];
                if ((int) $request['priority_snapshot'] !== (int) $baseline['priority_snapshot']
                    || (int) $request['priority_rule_version'] !== (int) $baseline['priority_rule_version']
                    || (int) ($request['org_unit_id'] ?? 0) !== (int) ($baseline['org_unit_id'] ?? 0)
                    || (string) $request['urgency'] !== (string) $baseline['urgency']) {
                    throw new RuntimeException('درخواست‌هایی با اولویت یا نسخه قواعد اولویت متفاوت نباید در یک مأموریت مشترک ادغام شوند؛ حق درخواست با اولویت بالاتر باید محفوظ بماند.');
                }
            }
            $requests[] = $request;
        }
        $first = $requests[0];
        $firstStops = $first['_stops'];
        if (fleet_stops_signature($firstStops) !== $preSignature) {
            throw new RuntimeException('مسیر یکی از درخواست‌ها هم‌زمان ویرایش شد؛ لطفاً دوباره تجمیع را اجرا کنید.');
        }
        $start = (string) $first['required_at'];
        if ($start <= fleet_now()) throw new RuntimeException('زمان درخواست‌های انتخاب‌شده گذشته است.');
        $returnRequired = (int) $first['return_required'];
        $returnAt = $first['return_at'] ?: null;
        fleet_validate_request_stop_sequence($firstStops, (bool) $returnRequired);
        $expectedStopCount = count($firstStops);
        $passengerTotal = 0;
        $allGeoRefs = [];
        $dropoffGeoRefs = [];
        foreach ($requests as $request) {
            $stops = $request['_stops'];
            if ((string) $request['required_at'] !== $start
                || (int) $request['return_required'] !== $returnRequired
                || (($request['return_at'] ?: null) !== $returnAt)
                || count($stops) !== $expectedStopCount) {
                throw new RuntimeException('این درخواست‌ها از نظر زمان یا برنامه بازگشت سازگار نیستند.');
            }
            foreach ($firstStops as $index => $firstStop) {
                $stop = $stops[$index];
                if ((int) $stop['sequence_no'] !== (int) $firstStop['sequence_no']
                    || (string) $stop['stop_type'] !== (string) $firstStop['stop_type']
                    || strtolower((string) ($stop['geo_ref'] ?? '')) !== strtolower((string) ($firstStop['geo_ref'] ?? ''))
                    || trim((string) $stop['notes']) !== trim((string) $firstStop['notes'])) {
                    throw new RuntimeException('مبدأ، مقصد یا ترتیب توقف‌های درخواست‌ها یکسان نیست؛ تجمیع ایمن انجام نشد.');
                }
            }
            foreach ($stops as $stop) {
                if (!empty($stop['geo_ref'])) $allGeoRefs[] = strtolower(trim((string) $stop['geo_ref']));
                if ($stop['stop_type'] === 'dropoff') $dropoffGeoRefs[] = strtolower(trim((string) ($stop['geo_ref'] ?? '')));
            }
            $passengerTotal += (int) $request['passenger_count'];
        }
        if ($passengerTotal > 60) throw new RuntimeException('تعداد مسافران گروه از سقف ظرفیت قابل پشتیبانی ناوگان بیشتر است.');
        $destCheck = $pdo->prepare('SELECT id FROM fleet_destinations WHERE geo_ref = ? AND is_active = 1 LIMIT 1');
        foreach ($dropoffGeoRefs as $dropoffGeo) {
            if ($dropoffGeo === '') continue;
            $destCheck->execute([$dropoffGeo]);
            if (!$destCheck->fetchColumn()) throw new RuntimeException('یکی از مقصدهای ثبت‌شدهٔ گروه دیگر در فهرست مکان‌های فعال نیست.');
        }
        $end = $returnRequired && $returnAt
            ? (string) $returnAt
            : date('Y-m-d H:i:s', strtotime($start . ' + ' . $defaultMinutes . ' minutes'));
        if ($end <= $start) throw new RuntimeException('بازه زمانی مأموریت گروه معتبر نیست.');
        $allGeoRefs = array_values(array_unique($allGeoRefs));
        $drivers = $pdo->query("SELECT d.id AS driver_id, d.default_vehicle_id, v.vehicle_code, v.plate_number, v.seat_capacity, v.operational_capacity, u.full_name FROM fleet_drivers d JOIN fleet_vehicles v ON v.id = d.default_vehicle_id JOIN users u ON u.id = d.user_id WHERE d.is_active = 1 AND v.is_active = 1 AND v.status = 'active' AND u.is_active = 1 ORDER BY d.id")->fetchAll(PDO::FETCH_ASSOC);
        fleet_supersede_planning_missions($pdo, $requestIds, (int) $user['id'], 'جایگزینی خودکار با پیشنهاد تجمیع جدید');
        $missionNo = 'FM-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
        $mq = $pdo->prepare("INSERT INTO fleet_missions (mission_no, status, planned_start, planned_end, created_by, dispatcher_note) VALUES (?, 'planning', ?, ?, ?, ?)");
        $mq->execute([$missionNo, $start, $end, (int) $user['id'], 'پیشنهاد تجمیع درخواست‌ها: ' . implode(',', $requestIds)]);
        $missionId = (int) $pdo->lastInsertId();
        $link = $pdo->prepare("INSERT INTO fleet_mission_requests (mission_id, request_id, status) VALUES (?, ?, 'proposed')");
        foreach ($requestIds as $requestId) $link->execute([$missionId, $requestId]);
        $leg = $pdo->prepare("INSERT INTO fleet_mission_legs (mission_id, sequence_no, status, planned_start, planned_end) VALUES (?, 1, 'planned', ?, ?)");
        $leg->execute([$missionId, $start, $end]);
        $restrictedIds = [];
        if ($allGeoRefs) {
            $marks = implode(',', array_fill(0, count($allGeoRefs), '?'));
            $destinations = $pdo->prepare("SELECT id FROM fleet_destinations WHERE geo_ref IN ($marks) AND is_restricted = 1 AND is_active = 1");
            $destinations->execute($allGeoRefs);
            $restrictedIds = array_map('intval', $destinations->fetchAll(PDO::FETCH_COLUMN));
        }
        $candidateInsert = $pdo->prepare('INSERT INTO fleet_assignment_candidates (mission_id, driver_id, vehicle_id, score, algorithm_version, eligible, rejection_codes_json, explanation_json, generated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($drivers as $driver) {
            $reasons = [];
            if ((int) $driver['operational_capacity'] < $passengerTotal) $reasons[] = 'capacity';
            if ($routeStatus === 'ok') {
                if ((float) ($routeResult['duration_s'] ?? 0) > max(0, strtotime($end) - strtotime($start))) {
                    $reasons[] = 'route_duration_exceeds_window';
                }
            } elseif ($strictRouting) {
                $reasons[] = 'route_feasibility_unverified';
            }
            if (substr($start, 0, 10) === date('Y-m-d')) {
                $presence = $pdo->prepare('SELECT status FROM fleet_driver_presence WHERE driver_id = ? AND work_date = CURRENT_DATE()');
                $presence->execute([(int) $driver['driver_id']]);
                if ($presence->fetchColumn() !== 'present') $reasons[] = 'not_present_today';
            }
            $dr = $pdo->prepare("SELECT COUNT(*) FROM fleet_driver_reservations WHERE driver_id = ? AND status IN ('active','confirmed') AND starts_at < ? AND ends_at > ?");
            $dr->execute([(int) $driver['driver_id'], $end, $start]);
            if ((int) $dr->fetchColumn() > 0) $reasons[] = 'driver_reserved';
            $vr = $pdo->prepare("SELECT COUNT(*) FROM fleet_vehicle_reservations WHERE vehicle_id = ? AND status IN ('active','confirmed') AND starts_at < ? AND ends_at > ?");
            $vr->execute([(int) $driver['default_vehicle_id'], $end, $start]);
            if ((int) $vr->fetchColumn() > 0) $reasons[] = 'vehicle_reserved';
            foreach ($restrictedIds as $destinationId) {
                if (!fleet_driver_has_restricted_access($pdo, (int) $driver['driver_id'], $destinationId, $start, $end, $missionId)) {
                    $reasons[] = 'restricted_destination:' . $destinationId;
                }
            }
            $score = max(0, ((int) $driver['operational_capacity'] - $passengerTotal) * 1000 + ((int) $driver['seat_capacity'] - (int) $driver['operational_capacity']) * 10);
            $explanation = [
                'capacity_fit' => $score,
                'request_count' => count($requests),
                'passenger_count' => $passengerTotal,
                'start' => $start,
                'end' => $end,
                'route_status' => $routeStatus,
                'route_mode' => $routeEval['route_mode'],
                'strict_routing' => $strictRouting,
                'route_distance_m' => $routeResult['distance_m'] ?? null,
                'route_duration_s' => $routeResult['duration_s'] ?? null,
                'route_warning' => $routeEval['warning'],
                'route_score' => null,
                'note' => $routeStatus === 'ok'
                    ? 'مسافت و زمان رانندگی مسیر مشترک با موتور آفلاین Valhalla محاسبه شد.'
                    : ($strictRouting
                        ? 'سرویس مسیر در دسترس نیست و حالت سخت‌گیرانه فعال است؛ گزینه غیرقابل‌تأیید است.'
                        : 'هشدار: سرویس مسیر آفلاین فعال/در دسترس نیست؛ پیشنهاد مشترک بر اساس ظرفیت، حضور، رزرو و مجوز مقصد ایجاد شده است.')
            ];
            $algoVersion = $routeStatus === 'ok' ? 'fleet-v3-shared-valhalla' : 'fleet-v3-shared-capacity-fallback';
            $candidateInsert->execute([$missionId, (int) $driver['driver_id'], (int) $driver['default_vehicle_id'], $score, $algoVersion, $reasons ? 0 : 1, $reasons ? json_encode(array_values(array_unique($reasons)), JSON_UNESCAPED_UNICODE) : null, json_encode($explanation, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), fleet_now()]);
        }
        fleet_audit($pdo, (int) $user['id'], 'mission', $missionId, 'shared_assignment_candidates_generated', [
            'request_ids' => $requestIds,
            'passenger_count' => $passengerTotal,
            'candidate_count' => count($drivers),
            'route_status' => $routeStatus,
            'route_mode' => $routeEval['route_mode'],
            'strict_routing' => $strictRouting,
        ]);
        $pdo->commit();
        return $missionId;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_approve_candidate(array $user, int $candidateId, string $reason = ''): int
{
    if (!user_can($user, 'fleet.dispatch.approve')) throw new RuntimeException('مجوز تأیید تخصیص ندارید.');
    $reason = trim($reason);
    if ($reason === '') throw new RuntimeException('ثبت دلیل تأیید تخصیص الزامی است.');
    $pdo = db();

    // Phase 1 (outside InnoDB FOR UPDATE transaction): inspect stops & execute external Geo/Valhalla check.
    $preCandQ = $pdo->prepare('SELECT id, mission_id, eligible, decision_status FROM fleet_assignment_candidates WHERE id = ? LIMIT 1');
    $preCandQ->execute([$candidateId]);
    $preCand = $preCandQ->fetch(PDO::FETCH_ASSOC);
    if (!$preCand || (int) $preCand['eligible'] !== 1 || $preCand['decision_status'] !== 'pending') {
        throw new RuntimeException('پیشنهاد انتخاب‌شده معتبر یا قابل تأیید نیست.');
    }
    $preMissionId = (int) $preCand['mission_id'];
    $preReqIdsQ = $pdo->prepare("SELECT request_id FROM fleet_mission_requests WHERE mission_id = ? AND status = 'proposed' ORDER BY request_id ASC");
    $preReqIdsQ->execute([$preMissionId]);
    $preReqIds = array_map('intval', $preReqIdsQ->fetchAll(PDO::FETCH_COLUMN));
    if (!$preReqIds) {
        throw new RuntimeException('درخواست‌های مرتبط با پیشنهاد پیدا نشدند.');
    }
    $preStopsQ = $pdo->prepare('SELECT id, sequence_no, stop_type, geo_ref, notes FROM fleet_request_stops WHERE request_id = ? ORDER BY sequence_no ASC');
    $preStopsQ->execute([$preReqIds[0]]);
    $preStops = $preStopsQ->fetchAll(PDO::FETCH_ASSOC);
    $preSignature = fleet_stops_signature($preStops);
    $preHasManual = false;
    $preRouteRefs = [];
    foreach ($preStops as $s) {
        $g = strtolower(trim((string) ($s['geo_ref'] ?? '')));
        if ($g === '') $preHasManual = true;
        else $preRouteRefs[] = $g;
    }
    $preAllGeoRefs = array_values(array_unique($preRouteRefs));
    $geoRefsResolved = fleet_request_geo_refs_resolved($pdo, $preAllGeoRefs, $preHasManual);
    if (!$geoRefsResolved) {
        throw new RuntimeException('یکی از مکان‌های ثبت‌شدهٔ مسیر دیگر فعال یا معتبر نیست.');
    }
    $routeEval = fleet_evaluate_route_feasibility($preRouteRefs, true, 'approval mission ' . $preMissionId, 'auto', $preHasManual);
    $routeStatus = $routeEval['route_status'];
    $approvalRoute = $routeEval['route_result'];
    $strictRouting = fleet_is_strict_routing();
    if ($routeStatus !== 'ok' && $strictRouting) {
        throw new RuntimeException('موتور مسیریابی خودرو در حالت سخت‌گیرانه در دسترس نیست؛ تأیید تخصیص تا دسترس‌پذیری مجدد سرویس متوقف شد.');
    }

    // Phase 2: atomic transaction with deterministic lock ordering
    // (fleet_requests ASC -> fleet_missions/candidates -> fleet_drivers -> fleet_vehicles)
    // to prevent AB-BA deadlocks with fleet_cancel_request and concurrent approvals.
    $pdo->beginTransaction();
    try {
        $reqMarks = implode(',', array_fill(0, count($preReqIds), '?'));
        $lockReqs = $pdo->prepare("SELECT id FROM fleet_requests WHERE id IN ($reqMarks) ORDER BY id ASC FOR UPDATE");
        $lockReqs->execute($preReqIds);

        $cq = $pdo->prepare('SELECT c.*, m.mission_no, m.planned_start, m.planned_end, l.id AS leg_id FROM fleet_assignment_candidates c JOIN fleet_missions m ON m.id = c.mission_id JOIN fleet_mission_legs l ON l.mission_id = m.id AND l.sequence_no = 1 WHERE c.id = ? FOR UPDATE');
        $cq->execute([$candidateId]);
        $candidate = $cq->fetch(PDO::FETCH_ASSOC);
        if (!$candidate || (int) $candidate['eligible'] !== 1 || $candidate['decision_status'] !== 'pending') throw new RuntimeException('پیشنهاد انتخاب‌شده معتبر یا قابل تأیید نیست.');
        $missionId = (int) $candidate['mission_id'];
        $requestQuery = $pdo->prepare("SELECT r.* FROM fleet_requests r JOIN fleet_mission_requests mr ON mr.request_id = r.id WHERE mr.mission_id = ? AND mr.status = 'proposed' ORDER BY r.id ASC FOR UPDATE");
        $requestQuery->execute([$missionId]);
        $requests = $requestQuery->fetchAll(PDO::FETCH_ASSOC);
        if (!$requests) throw new RuntimeException('درخواست‌های مرتبط با پیشنهاد پیدا نشدند.');
        $requestIds = [];
        $passengerTotal = 0;
        $baselineRequest = $requests[0];
        $baselineStops = null;
        foreach ($requests as $request) {
            if (!in_array($request['status'], ['submitted', 'approved'], true)) throw new RuntimeException('یکی از درخواست‌های گروه دیگر در وضعیت قابل تخصیص نیست.');
            if ((string) $request['required_at'] !== (string) $candidate['planned_start']
                || (int) $request['return_required'] !== (int) $baselineRequest['return_required']
                || (($request['return_at'] ?: null) !== ($baselineRequest['return_at'] ?: null))
                || (int) $request['priority_snapshot'] !== (int) $baselineRequest['priority_snapshot']
                || (int) $request['priority_rule_version'] !== (int) $baselineRequest['priority_rule_version']
                || (int) ($request['org_unit_id'] ?? 0) !== (int) ($baselineRequest['org_unit_id'] ?? 0)
                || (string) $request['urgency'] !== (string) $baselineRequest['urgency']) {
                throw new RuntimeException('زمان، برنامه بازگشت یا اولویت درخواست‌های گروه از زمان پیشنهاد تغییر کرده است؛ پیشنهاد جدید بسازید.');
            }
            $requestIds[] = (int) $request['id'];
            $passengerTotal += (int) $request['passenger_count'];
        }
        $start = (string) $candidate['planned_start'];
        $end = (string) $candidate['planned_end'];
        if ($start <= fleet_now()) throw new RuntimeException('زمان شروع پیشنهاد گذشته است؛ پیشنهاد تازه بسازید.');
        if ($routeStatus === 'ok') {
            if (!isset($approvalRoute['duration_s']) || !is_numeric($approvalRoute['duration_s'])
                || (float) $approvalRoute['duration_s'] < 0
                || (float) $approvalRoute['duration_s'] > max(0, strtotime($end) - strtotime($start))) {
                throw new RuntimeException('مسیر خودرو در زمان تأیید معتبر نیست یا در پنجره زمانی مأموریت جا نمی‌شود.');
            }
        }
        $driverId = (int) $candidate['driver_id'];
        $vehicleId = (int) $candidate['vehicle_id'];
        $dq = $pdo->prepare('SELECT d.default_vehicle_id, d.is_active, u.is_active AS user_active FROM fleet_drivers d JOIN users u ON u.id = d.user_id WHERE d.id = ? FOR UPDATE');
        $dq->execute([$driverId]);
        $driverRow = $dq->fetch(PDO::FETCH_ASSOC);
        if (!$driverRow || (int) $driverRow['is_active'] !== 1 || (int) $driverRow['user_active'] !== 1 || (int) $driverRow['default_vehicle_id'] !== $vehicleId) throw new RuntimeException('راننده یا خودروی ثابت او تغییر کرده است؛ پیشنهاد جدید بسازید.');
        $vq = $pdo->prepare('SELECT is_active, status, operational_capacity FROM fleet_vehicles WHERE id = ? FOR UPDATE');
        $vq->execute([$vehicleId]);
        $vehicle = $vq->fetch(PDO::FETCH_ASSOC);
        if (!$vehicle || (int) $vehicle['is_active'] !== 1 || $vehicle['status'] !== 'active' || (int) $vehicle['operational_capacity'] < $passengerTotal) throw new RuntimeException('خودرو دیگر شرایط ظرفیت/فعالیت گروه را ندارد.');
        if (substr($start, 0, 10) === date('Y-m-d')) {
            $presence = $pdo->prepare('SELECT status FROM fleet_driver_presence WHERE driver_id = ? AND work_date = CURRENT_DATE() FOR UPDATE');
            $presence->execute([$driverId]);
            if ($presence->fetchColumn() !== 'present') throw new RuntimeException('راننده برای امروز حاضر ثبت نشده است.');
        }
        foreach ([['fleet_driver_reservations', 'driver_id', $driverId], ['fleet_vehicle_reservations', 'vehicle_id', $vehicleId]] as [$table, $column, $id]) {
            $check = $pdo->prepare("SELECT id FROM $table WHERE $column = ? AND status IN ('active','confirmed') AND starts_at < ? AND ends_at > ? LIMIT 1 FOR UPDATE");
            $check->execute([$id, $end, $start]);
            if ($check->fetchColumn()) throw new RuntimeException('در زمان تأیید، برای راننده یا خودرو رزرو متعارض ایجاد شده است.');
        }
        $allGeoRefs = [];
        $requestStopIdsByRequest = [];
        $stopsStmt = $pdo->prepare('SELECT id, sequence_no, stop_type, geo_ref, notes FROM fleet_request_stops WHERE request_id = ? ORDER BY sequence_no ASC');
        $destCheck = $pdo->prepare('SELECT id FROM fleet_destinations WHERE geo_ref = ? AND is_active = 1 LIMIT 1');
        foreach ($requests as $request) {
            $reqId = (int) $request['id'];
            $stopsStmt->execute([$reqId]);
            $rows = $stopsStmt->fetchAll(PDO::FETCH_ASSOC);
            fleet_validate_request_stop_sequence($rows, (bool) $request['return_required']);
            if ($baselineStops === null) {
                $baselineStops = $rows;
                if (fleet_stops_signature($baselineStops) !== $preSignature) {
                    throw new RuntimeException('مسیر درخواست هم‌زمان تغییر کرد؛ لطفاً دوباره تأیید کنید یا پیشنهاد تازه بسازید.');
                }
            } else {
                if (count($rows) !== count($baselineStops)) throw new RuntimeException('ساختار توقف‌های یکی از درخواست‌های گروه پس از پیشنهاد تغییر کرده است؛ پیشنهاد جدید بسازید.');
                foreach ($baselineStops as $stopIndex => $baselineStop) {
                    $currentStop = $rows[$stopIndex];
                    if ((int) $currentStop['sequence_no'] !== (int) $baselineStop['sequence_no']
                        || (string) $currentStop['stop_type'] !== (string) $baselineStop['stop_type']
                        || fleet_stop_identity_key($currentStop) !== fleet_stop_identity_key($baselineStop)) {
                        throw new RuntimeException('مسیر درخواست‌های گروه پس از پیشنهاد یکسان نمانده است؛ پیشنهاد جدید بسازید.');
                    }
                }
            }
            $pickupReqStopId = null;
            $dropoffReqStopId = null;
            $dropoffGeos = [];
            foreach ($rows as $stop) {
                $stopGeo = strtolower(trim((string) ($stop['geo_ref'] ?? '')));
                if ($stopGeo === '' && trim((string) ($stop['notes'] ?? '')) === '') {
                    throw new RuntimeException('یکی از توقف‌های درخواست بدون نشانی و مکان است.');
                }
                if ($stopGeo !== '') {
                    $allGeoRefs[] = $stopGeo;
                }
                if ($stop['stop_type'] === 'pickup' && $pickupReqStopId === null) {
                    $pickupReqStopId = (int) $stop['id'];
                }
                if ($stop['stop_type'] === 'dropoff') {
                    if ($dropoffReqStopId === null) $dropoffReqStopId = (int) $stop['id'];
                    if ($stopGeo !== '') $dropoffGeos[] = $stopGeo;
                }
            }
            if ($pickupReqStopId === null || $dropoffReqStopId === null) {
                throw new RuntimeException('مبدأ یا مقصد یکی از درخواست‌ها کامل نیست.');
            }
            $requestStopIdsByRequest[$reqId] = [
                'pickup_id' => $pickupReqStopId,
                'dropoff_id' => $dropoffReqStopId,
            ];
            foreach ($dropoffGeos as $dropoffGeo) {
                $destCheck->execute([$dropoffGeo]);
                if (!$destCheck->fetchColumn()) throw new RuntimeException('یکی از مقصدهای ثبت‌شدهٔ درخواست دیگر فعال نیست.');
            }
        }
        $allGeoRefs = array_values(array_unique($allGeoRefs));
        foreach ($allGeoRefs as $geoRef) {
            $destQ = $pdo->prepare('SELECT id FROM fleet_destinations WHERE geo_ref = ? AND is_restricted = 1 AND is_active = 1');
            $destQ->execute([$geoRef]);
            foreach ($destQ->fetchAll(PDO::FETCH_COLUMN) as $destinationId) {
                if (!fleet_driver_has_restricted_access($pdo, $driverId, (int) $destinationId, $start, $end, $missionId)) {
                    throw new RuntimeException('راننده مجوز ورود به یکی از مقصدهای محدود را ندارد.');
                }
            }
        }
        $driverReservation = $pdo->prepare("INSERT INTO fleet_driver_reservations (driver_id, starts_at, ends_at, reservation_type, status, source_type, source_id, note, created_by) VALUES (?, ?, ?, 'mission', 'active', 'mission', ?, ?, ?)");
        $driverReservation->execute([$driverId, $start, $end, $missionId, 'تخصیص مأموریت ' . $candidate['mission_no'], (int) $user['id']]);
        $driverReservationId = (int) $pdo->lastInsertId();
        $vehicleReservation = $pdo->prepare("INSERT INTO fleet_vehicle_reservations (vehicle_id, starts_at, ends_at, reservation_type, status, source_type, source_id, note, created_by) VALUES (?, ?, ?, 'mission', 'active', 'mission', ?, ?, ?)");
        $vehicleReservation->execute([$vehicleId, $start, $end, $missionId, 'تخصیص مأموریت ' . $candidate['mission_no'], (int) $user['id']]);
        $vehicleReservationId = (int) $pdo->lastInsertId();
        $assignmentInsert = $pdo->prepare("INSERT INTO fleet_assignments (mission_leg_id, driver_id, vehicle_id, driver_reservation_id, vehicle_reservation_id, status, starts_at, ends_at, approved_by, approved_at, created_by) VALUES (?, ?, ?, ?, ?, 'approved', ?, ?, ?, NOW(), ?)");
        $assignmentInsert->execute([(int) $candidate['leg_id'], $driverId, $vehicleId, $driverReservationId, $vehicleReservationId, $start, $end, (int) $user['id'], (int) $user['id']]);
        $assignmentId = (int) $pdo->lastInsertId();
        $activateLinks = $pdo->prepare("UPDATE fleet_mission_requests SET status = 'active' WHERE mission_id = ? AND status = 'proposed'");
        $activateLinks->execute([$missionId]);
        if ($activateLinks->rowCount() !== count($requests)) throw new RuntimeException('تعداد پیوندهای درخواست با پیشنهاد تخصیص سازگار نیست.');
        foreach ($requestIds as $requestId) {
            $otherMissionQuery = $pdo->prepare("SELECT DISTINCT mission_id FROM fleet_mission_requests WHERE request_id = ? AND mission_id <> ? AND status = 'proposed' ORDER BY mission_id ASC");
            $otherMissionQuery->execute([$requestId, $missionId]);
            foreach ($otherMissionQuery->fetchAll(PDO::FETCH_COLUMN) as $otherMissionId) {
                $pdo->prepare("UPDATE fleet_mission_requests SET status = 'rejected', detached_at = NOW(), decision_reason = 'یکی از درخواست‌های گروه در مأموریت دیگری تخصیص یافت' WHERE mission_id = ? AND status = 'proposed'")->execute([(int) $otherMissionId]);
                $pdo->prepare("UPDATE fleet_missions SET status = 'cancelled' WHERE id = ? AND status = 'planning'")->execute([(int) $otherMissionId]);
                $pdo->prepare("UPDATE fleet_assignment_candidates SET decision_status = 'rejected', decided_by = ?, decided_at = NOW() WHERE mission_id = ? AND decision_status = 'pending'")->execute([(int) $user['id'], (int) $otherMissionId]);
            }
        }
        $firstRequestId = (int) $requests[0]['id'];
        $stopQuery = $pdo->prepare('SELECT sequence_no, stop_type, geo_ref, target_at, notes FROM fleet_request_stops WHERE request_id = ? ORDER BY sequence_no ASC');
        $stopQuery->execute([$firstRequestId]);
        $requestStopRows = $stopQuery->fetchAll(PDO::FETCH_ASSOC);
        fleet_validate_request_stop_sequence($requestStopRows, (bool) $requests[0]['return_required']);
        $missionStopIds = [];
        $firstDropoffSequence = null;
        $returnPickupSequence = null;
        $lastDropoffSequence = null;
        $insertStop = $pdo->prepare('INSERT INTO fleet_mission_stops (mission_leg_id, sequence_no, stop_type, geo_ref, planned_arrival, note) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($requestStopRows as $stop) {
            $sequenceNo = (int) $stop['sequence_no'];
            $stopGeo = strtolower(trim((string) ($stop['geo_ref'] ?? '')));
            $insertStop->execute([(int) $candidate['leg_id'], $sequenceNo, (string) $stop['stop_type'], $stopGeo !== '' ? $stopGeo : null, $stop['target_at'], $stop['notes']]);
            $missionStopIds[$sequenceNo] = (int) $pdo->lastInsertId();
            if ($stop['stop_type'] === 'dropoff') {
                if ($firstDropoffSequence === null) $firstDropoffSequence = $sequenceNo;
                $lastDropoffSequence = $sequenceNo;
            } elseif ($stop['stop_type'] === 'pickup' && $sequenceNo > 1) {
                $returnPickupSequence = $sequenceNo;
            }
        }
        if ($firstDropoffSequence === null || !isset($missionStopIds[1], $missionStopIds[$firstDropoffSequence])) throw new RuntimeException('مبدأ و مقصد رفت مأموریت کامل نیست.');
        $hasReturn = (int) $requests[0]['return_required'] === 1;
        if ($hasReturn && ($returnPickupSequence === null || $lastDropoffSequence === null || !isset($missionStopIds[$returnPickupSequence], $missionStopIds[$lastDropoffSequence]))) {
            throw new RuntimeException('توقف‌های مسیر بازگشت کامل نیستند.');
        }
        $firstStopGeo = strtolower((string) ($requestStopRows[0]['geo_ref'] ?? ''));
        $lastStopGeo = strtolower((string) ($requestStopRows[count($requestStopRows) - 1]['geo_ref'] ?? ''));
        $passengerQuery = $pdo->prepare('SELECT id FROM fleet_request_passengers WHERE request_id = ? ORDER BY id');
        $updatePassenger = $pdo->prepare('UPDATE fleet_request_passengers SET pickup_stop_id = ?, dropoff_stop_id = ? WHERE id = ? AND request_id = ?');
        $insertItinerary = $pdo->prepare("INSERT INTO fleet_passenger_itinerary (passenger_id, request_id, mission_id, mission_leg_id, pickup_mission_stop_id, dropoff_mission_stop_id, sequence_no, status) VALUES (?, ?, ?, ?, ?, ?, ?, 'planned')");
        foreach ($requests as $request) {
            $requestId = (int) $request['id'];
            $reqStopPair = $requestStopIdsByRequest[$requestId];
            $passengerQuery->execute([$requestId]);
            foreach ($passengerQuery->fetchAll(PDO::FETCH_COLUMN) as $passengerId) {
                // FK fleet_request_passengers.{pickup,dropoff}_stop_id references fleet_request_stops(id),
                // whereas fleet_passenger_itinerary references fleet_mission_stops(id).
                $updatePassenger->execute([(int) $reqStopPair['pickup_id'], (int) $reqStopPair['dropoff_id'], (int) $passengerId, $requestId]);
                $insertItinerary->execute([(int) $passengerId, $requestId, $missionId, (int) $candidate['leg_id'], (int) $missionStopIds[1], (int) $missionStopIds[$firstDropoffSequence], 1]);
                if ($hasReturn) {
                    $insertItinerary->execute([(int) $passengerId, $requestId, $missionId, (int) $candidate['leg_id'], (int) $missionStopIds[$returnPickupSequence], (int) $missionStopIds[$lastDropoffSequence], 2]);
                }
            }
            $oldStatus = (string) $request['status'];
            $pdo->prepare("UPDATE fleet_requests SET status = 'assigned' WHERE id = ?")->execute([$requestId]);
            fleet_request_event($pdo, $requestId, (int) $user['id'], 'request_assigned', $oldStatus, 'assigned', $reason, [
                'mission_id' => $missionId,
                'assignment_id' => $assignmentId,
                'shared_request_count' => count($requests),
                'route_mode' => $routeEval['route_mode'],
                'route_status' => $routeStatus,
                'route_distance_m' => $approvalRoute['distance_m'] ?? null,
                'route_duration_s' => $approvalRoute['duration_s'] ?? null,
            ]);
        }
        $decidedNow = fleet_now();
        $siblingsQ = $pdo->prepare("SELECT id, driver_id, vehicle_id FROM fleet_assignment_candidates WHERE mission_id = ? AND decision_status = 'pending' AND id <> ? ORDER BY id ASC FOR UPDATE");
        $siblingsQ->execute([$missionId, $candidateId]);
        $siblingCandidates = $siblingsQ->fetchAll(PDO::FETCH_ASSOC);

        $pdo->prepare("UPDATE fleet_missions SET status = 'assigned' WHERE id = ?")->execute([$missionId]);
        $pdo->prepare("UPDATE fleet_mission_legs SET status = 'assigned', start_geo_ref = COALESCE(start_geo_ref, ?), end_geo_ref = COALESCE(end_geo_ref, ?) WHERE id = ?")
            ->execute([$firstStopGeo ?: null, $lastStopGeo ?: null, (int) $candidate['leg_id']]);
        $pdo->prepare("UPDATE fleet_assignment_candidates SET decision_status = CASE WHEN id = ? THEN 'accepted' ELSE 'rejected' END, decided_by = ?, decided_at = ? WHERE mission_id = ? AND decision_status = 'pending'")->execute([$candidateId, (int) $user['id'], $decidedNow, $missionId]);
        if ($siblingCandidates) {
            $rejApproval = $pdo->prepare("INSERT INTO fleet_approvals (entity_type, entity_id, approval_type, decision, decided_by, decided_at, reason, metadata_json) VALUES ('candidate', ?, 'dispatch', 'rejected', ?, ?, ?, ?)");
            foreach ($siblingCandidates as $sib) {
                $rejApproval->execute([
                    (int) $sib['id'],
                    (int) $user['id'],
                    $decidedNow,
                    'رد خودکار به‌دلیل تأیید گزینه دیگر در همین مأموریت',
                    json_encode([
                        'mission_id' => $missionId,
                        'accepted_candidate_id' => $candidateId,
                        'assignment_id' => $assignmentId,
                        'driver_id' => (int) $sib['driver_id'],
                        'vehicle_id' => (int) $sib['vehicle_id'],
                        'auto_rejected' => true,
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]);
            }
        }
        $approvalMeta = [
            'mission_id' => $missionId,
            'request_ids' => $requestIds,
            'route_status' => $routeStatus,
            'route_mode' => $routeEval['route_mode'],
            'route_distance_m' => $approvalRoute['distance_m'] ?? null,
            'route_duration_s' => $approvalRoute['duration_s'] ?? null,
            'route_warning' => $routeEval['warning'],
            'auto_rejected_candidates' => count($siblingCandidates),
        ];
        $approval = $pdo->prepare("INSERT INTO fleet_approvals (entity_type, entity_id, approval_type, decision, decided_by, decided_at, reason, metadata_json) VALUES ('assignment', ?, 'dispatch', 'approved', ?, ?, ?, ?)");
        $approval->execute([$assignmentId, (int) $user['id'], $decidedNow, mb_substr($reason, 0, 1000, 'UTF-8'), json_encode($approvalMeta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        fleet_audit(
            $pdo,
            (int) $user['id'],
            'assignment',
            $assignmentId,
            'assignment_approved',
            ['mission_id' => $missionId, 'driver_id' => $driverId, 'vehicle_id' => $vehicleId, 'request_ids' => $requestIds, 'route_mode' => $routeEval['route_mode'], 'route_status' => $routeStatus, 'route_distance_m' => $approvalRoute['distance_m'] ?? null, 'route_duration_s' => $approvalRoute['duration_s'] ?? null],
            $routeEval['warning'] ? ($reason . ' | ' . $routeEval['warning']) : $reason,
            ['candidate_id' => $candidateId, 'decision_status' => 'pending']
        );
        $pdo->commit();
        return $assignmentId;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_cancel_request(array $user, int $requestId, string $reason): void
{
    if (!user_can_any($user, ['fleet.request.cancel_own', 'fleet.request.manage'])) throw new RuntimeException('مجوز لغو درخواست را ندارید.');
    $reason = trim($reason);
    if ($reason === '') throw new RuntimeException('علت لغو الزامی است.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT * FROM fleet_requests WHERE id = ? FOR UPDATE');
        $q->execute([$requestId]);
        $request = $q->fetch(PDO::FETCH_ASSOC);
        if (!$request) throw new RuntimeException('درخواست پیدا نشد.');
        if ((int) $request['requester_user_id'] !== (int) $user['id'] && !user_can($user, 'fleet.request.manage')) throw new RuntimeException('فقط درخواست‌کننده یا مسئول مجاز می‌تواند درخواست را لغو کند.');
        if (!in_array($request['status'], ['submitted', 'approved'], true)) throw new RuntimeException('این درخواست در وضعیت فعلی قابل لغو نیست.');
        $oldStatus = (string) $request['status'];
        $pdo->prepare("UPDATE fleet_requests SET status = 'cancelled', cancel_reason = ? WHERE id = ?")->execute([mb_substr($reason, 0, 500, 'UTF-8'), $requestId]);
        $proposalMissions = $pdo->prepare("SELECT DISTINCT mission_id FROM fleet_mission_requests WHERE request_id = ? AND status = 'proposed' ORDER BY mission_id ASC");
        $proposalMissions->execute([$requestId]);
        foreach ($proposalMissions->fetchAll(PDO::FETCH_COLUMN) as $proposalMissionId) {
            $mid = (int) $proposalMissionId;
            $pdo->prepare('SELECT id FROM fleet_missions WHERE id = ? FOR UPDATE')->execute([$mid]);
            $pdo->prepare("UPDATE fleet_mission_requests SET status = 'rejected', detached_at = NOW(), decision_reason = 'درخواست مرتبط لغو شد' WHERE mission_id = ? AND status = 'proposed'")->execute([$mid]);
            $pdo->prepare("UPDATE fleet_missions SET status = 'cancelled' WHERE id = ? AND status = 'planning'")->execute([$mid]);
            $pdo->prepare("UPDATE fleet_assignment_candidates SET decision_status = 'rejected', decided_by = ?, decided_at = NOW() WHERE mission_id = ? AND decision_status = 'pending'")->execute([(int) $user['id'], $mid]);
        }
        fleet_request_event($pdo, $requestId, (int) $user['id'], 'request_cancelled', $oldStatus, 'cancelled', $reason);
        fleet_audit($pdo, (int) $user['id'], 'request', $requestId, 'request_cancelled', ['status' => 'cancelled'], $reason, ['status' => $oldStatus]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}


function fleet_save_destination(array $user, array $input, bool $allowPendingPin = false): int
{
    if (!user_can($user, 'fleet.destination.manage')) throw new RuntimeException('مجوز مدیریت مقصدها را ندارید.');
    $code = strtoupper(trim(fleet_normalize_digits((string) ($input['destination_code'] ?? ''))));
    $title = trim((string) ($input['title'] ?? ''));
    $type = trim((string) ($input['destination_type'] ?? 'other'));
    if (!in_array($type, ['office', 'city', 'restricted', 'other'], true)) {
        $type = 'other';
    }
    $geoRef = strtolower(trim(fleet_normalize_digits((string) ($input['geo_ref'] ?? ''))));
    $geoConfigured = function_exists('fleet_geo_configured') && fleet_geo_configured();
    if ($geoRef === '' && !$geoConfigured && !$allowPendingPin) {
        $geoRef = fleet_uuid();
    }
    if (!preg_match('/^[A-Z0-9_-]{2,40}$/', $code) || $title === '' || !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $geoRef)) {
        throw new RuntimeException('کد (حروف/اعداد انگلیسی)، عنوان و شناسه مکانی معتبر مقصد الزامی است.');
    }
    $geoVerified = false;
    $geoWarning = '';
    if (!$allowPendingPin) {
        if ($geoConfigured && function_exists('fleet_geo_resolve_public')) {
            try {
                $publicPlace = fleet_geo_resolve_public([$geoRef]);
                $publicItems = $publicPlace['items'] ?? [];
                if (!is_array($publicItems) || count($publicItems) !== 1
                    || strtolower((string) ($publicItems[0]['geo_ref'] ?? '')) !== $geoRef) {
                    throw new RuntimeException('نقطه انتخاب‌شده در نقشه عمومی نیست یا در محدوده مجاز قرار ندارد.');
                }
                $geoVerified = true;
            } catch (RuntimeException $e) {
                if (str_contains($e->getMessage(), 'در نقشه عمومی نیست') || str_contains($e->getMessage(), 'نقطه مکانی')) {
                    throw $e;
                }
                if (fleet_is_strict_routing()) {
                    error_log('[fleet] destination public-visibility validation failed (strict): ' . $e->getMessage());
                    throw new RuntimeException('عمومی‌بودن نقطه انتخاب‌شده قابل تأیید نیست؛ نقاط منزل خصوصی را نمی‌توان مقصد عمومی ثبت کرد.');
                }
                error_log('[fleet] destination public-visibility validation skipped (fallback): ' . $e->getMessage());
                $geoWarning = 'ثبت بدون تأیید آنلاین سرویس مکانی (حالت fallback)';
            } catch (Throwable $e) {
                error_log('[fleet] destination public-visibility validation failed: ' . $e->getMessage());
                if (fleet_is_strict_routing()) {
                    throw new RuntimeException('عمومی‌بودن نقطه انتخاب‌شده قابل تأیید نیست؛ نقاط منزل خصوصی را نمی‌توان مقصد عمومی ثبت کرد.');
                }
                $geoWarning = 'ثبت بدون تأیید آنلاین سرویس مکانی (حالت fallback)';
            }
        } elseif (fleet_is_strict_routing()) {
            throw new RuntimeException('در حالت مسیریابی سخت‌گیرانه، برای ثبت مقصد عمومی باید سرویس مکانی فعال باشد.');
        } else {
            $geoWarning = 'ثبت مقصد در حالت خاموش بودن سرویس نقشه (ظرفیت‌محور)';
        }
    } else {
        $geoVerified = true;
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $dupCode = $pdo->prepare('SELECT id FROM fleet_destinations WHERE destination_code = ? LIMIT 1 FOR UPDATE');
        $dupCode->execute([$code]);
        if ($dupCode->fetchColumn()) {
            throw new RuntimeException('کد مقصد «' . $code . '» قبلاً ثبت شده است.');
        }
        $dupGeo = $pdo->prepare('SELECT destination_code, title FROM fleet_destinations WHERE geo_ref = ? LIMIT 1 FOR UPDATE');
        $dupGeo->execute([$geoRef]);
        $dupGeoRow = $dupGeo->fetch(PDO::FETCH_ASSOC);
        if ($dupGeoRow) {
            throw new RuntimeException('این شناسه مکانی (geo_ref) قبلاً برای مقصد «' . (string) $dupGeoRow['title'] . '» (' . (string) $dupGeoRow['destination_code'] . ') ثبت شده است.');
        }
        $q = $pdo->prepare('INSERT INTO fleet_destinations (destination_code, title, destination_type, geo_ref, address_snapshot, notes, is_restricted, is_active, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?)');
        $q->execute([$code, mb_substr($title, 0, 190, 'UTF-8'), $type, $geoRef, mb_substr(trim((string) ($input['address_snapshot'] ?? '')), 0, 500, 'UTF-8') ?: null, mb_substr(trim((string) ($input['notes'] ?? '')), 0, 2000, 'UTF-8') ?: null, !empty($input['is_restricted']) ? 1 : 0, (int) $user['id']]);
        $id = (int) $pdo->lastInsertId();
        fleet_audit($pdo, (int) $user['id'], 'destination', $id, 'destination_created', [
            'code' => $code,
            'geo_ref' => $geoRef,
            'restricted' => !empty($input['is_restricted']),
            'geo_verified' => $geoVerified,
            'pending_pin' => $allowPendingPin,
        ], $geoWarning);
        $pdo->commit();
        return $id;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw fleet_friendly_db_exception($e, 'ثبت مقصد به‌دلیل خطای پایگاه‌داده انجام نشد.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_grant_destination_permission(array $user, array $input): void
{
    if (!user_can($user, 'fleet.destination.manage')) throw new RuntimeException('مجوز اعطای مجوز مقصد را ندارید.');
    $driverId = (int) ($input['driver_id'] ?? 0);
    $destinationId = (int) ($input['destination_id'] ?? 0);
    $from = fleet_datetime((string) ($input['valid_from'] ?? ''), 'شروع اعتبار مجوز');
    $untilRaw = trim((string) ($input['valid_until'] ?? ''));
    $until = $untilRaw !== '' ? fleet_datetime($untilRaw, 'پایان اعتبار مجوز') : null;
    if ($driverId <= 0 || $destinationId <= 0 || ($until !== null && $until < $from)) throw new RuntimeException('راننده، مقصد یا بازه اعتبار مجوز معتبر نیست.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $driverCheck = $pdo->prepare('SELECT d.id FROM fleet_drivers d JOIN users u ON u.id=d.user_id WHERE d.id=? AND d.is_active=1 AND u.is_active=1 FOR UPDATE');
        $driverCheck->execute([$driverId]);
        if (!$driverCheck->fetchColumn()) throw new RuntimeException('راننده فعال پیدا نشد.');
        $destinationCheck = $pdo->prepare('SELECT id FROM fleet_destinations WHERE id=? AND is_active=1 AND is_restricted=1 FOR UPDATE');
        $destinationCheck->execute([$destinationId]);
        if (!$destinationCheck->fetchColumn()) throw new RuntimeException('مقصد انتخاب‌شده فعال یا محدود نیست.');
        $q = $pdo->prepare('INSERT INTO fleet_driver_destination_permissions (driver_id, destination_id, valid_from, valid_until, is_active, granted_by, reason) VALUES (?, ?, ?, ?, 1, ?, ?)');
        $reason = mb_substr(trim((string) ($input['reason'] ?? '')), 0, 500, 'UTF-8');
        $q->execute([$driverId, $destinationId, $from, $until, (int) $user['id'], $reason ?: null]);
        fleet_audit($pdo, (int) $user['id'], 'driver_destination_permission', (int) $pdo->lastInsertId(), 'destination_permission_granted', ['driver_id' => $driverId, 'destination_id' => $destinationId, 'valid_from' => $from, 'valid_until' => $until], $reason);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}


function fleet_current_driver_id(array $user): int
{
    $q = db()->prepare('SELECT id FROM fleet_drivers WHERE user_id = ? AND is_active = 1 LIMIT 1');
    $q->execute([(int) ($user['id'] ?? 0)]);
    return (int) ($q->fetchColumn() ?: 0);
}

function fleet_driver_assignment_row(PDO $pdo, int $driverId, int $assignmentId): array
{
    $q = $pdo->prepare('SELECT a.*, l.mission_id, l.status AS leg_status, m.mission_no FROM fleet_assignments a JOIN fleet_mission_legs l ON l.id = a.mission_leg_id JOIN fleet_missions m ON m.id = l.mission_id WHERE a.id = ? AND a.driver_id = ? FOR UPDATE');
    $q->execute([$assignmentId, $driverId]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new RuntimeException('این مأموریت به حساب راننده فعلی تخصیص داده نشده است.');
    return $row;
}

function fleet_create_transfer_leg(array $user, array $input): int
{
    if (!user_can($user, 'fleet.dispatch.assign') || !user_can($user, 'fleet.dispatch.approve')) throw new RuntimeException('برای برنامه‌ریزی تحویل مسافر، مجوز تخصیص و تأیید ناوگان لازم است.');
    $rawIds = $input['from_itinerary_ids'] ?? [];
    if (!is_array($rawIds)) throw new RuntimeException('فهرست مسافران برای تحویل معتبر نیست.');
    $itineraryIds = array_values(array_unique(array_filter(array_map('intval', $rawIds), static fn(int $id): bool => $id > 0)));
    sort($itineraryIds, SORT_NUMERIC);
    if (!$itineraryIds || count($itineraryIds) > 10) throw new RuntimeException('برای تحویل گروهی باید بین ۱ تا ۱۰ مسافر انتخاب شوند.');
    $missionId = (int) ($input['mission_id'] ?? 0);
    $driverId = (int) ($input['driver_id'] ?? 0);
    $vehicleId = (int) ($input['vehicle_id'] ?? 0);
    $handoverStopId = (int) ($input['handover_stop_id'] ?? 0);
    $handoverGeo = strtolower(trim((string) ($input['handover_geo_ref'] ?? '')));
    $destinationGeo = strtolower(trim((string) ($input['destination_geo_ref'] ?? '')));
    $transferAt = fleet_datetime((string) ($input['transfer_at'] ?? ''), 'زمان تحویل مسافر');
    $plannedEnd = fleet_datetime((string) ($input['planned_end'] ?? ''), 'پایان مرحله جدید');
    $reason = trim((string) ($input['reason'] ?? ''));
    $condition = trim((string) ($input['passenger_condition'] ?? ''));
    if ($missionId <= 0 || $driverId <= 0 || $vehicleId <= 0 || $handoverStopId <= 0 || $reason === '' || $plannedEnd <= $transferAt || $transferAt < fleet_now()
        || !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[1-5][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $handoverGeo)
        || !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[1-5][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $destinationGeo)
        || $handoverGeo === $destinationGeo) {
        throw new RuntimeException('اطلاعات مرحله جدید، زمان تحویل، علت یا نقاط مکانی معتبر نیست.');
    }
    $pdo = db();
    if (!fleet_request_geo_refs_resolved($pdo, [$handoverGeo, $destinationGeo])) {
        throw new RuntimeException('محل تحویل باید یک مقصد فعال ناوگان یا مکان عمومی معتبر روی نقشه باشد.');
    }
    $pdo->beginTransaction();
    try {
        $destinationCheck = $pdo->prepare('SELECT id FROM fleet_destinations WHERE geo_ref = ? AND is_active = 1 LIMIT 1');
        $destinationCheck->execute([$destinationGeo]);
        if (!$destinationCheck->fetchColumn()) {
            throw new RuntimeException('مقصد نهایی مرحله جدید باید در فهرست مقصدهای فعال ناوگان ثبت شده باشد.');
        }
        $missionLock = $pdo->prepare('SELECT id, status FROM fleet_missions WHERE id = ? FOR UPDATE');
        $missionLock->execute([$missionId]);
        $mission = $missionLock->fetch(PDO::FETCH_ASSOC);
        if (!$mission || !in_array($mission['status'], ['assigned', 'in_progress'], true)) throw new RuntimeException('مأموریت برای ایجاد مرحله جدید فعال نیست.');
        $itineraryQuery = $pdo->prepare("SELECT i.*, l.mission_id, l.sequence_no AS from_leg_sequence, l.start_geo_ref AS from_leg_start_geo_ref, a.id AS from_assignment_id, a.driver_id AS from_driver_id, a.status AS from_assignment_status, a.starts_at AS from_start, a.ends_at AS from_end FROM fleet_passenger_itinerary i JOIN fleet_mission_legs l ON l.id = i.mission_leg_id JOIN fleet_assignments a ON a.mission_leg_id = l.id WHERE i.id = ? AND i.mission_id = ? AND i.status = 'boarded' AND a.status = 'started' FOR UPDATE");
        $fromRows = [];
        $fromAssignmentId = 0;
        $fromDriverId = 0;
        $fromLegId = 0;
        $remainingRouteGeoRefs = null;
        foreach ($itineraryIds as $itineraryId) {
            $itineraryQuery->execute([$itineraryId, $missionId]);
            $row = $itineraryQuery->fetch(PDO::FETCH_ASSOC);
            if (!$row) throw new RuntimeException('یکی از مسافران انتخاب‌شده در مرحله جاری سوار نشده یا در مأموریت دیگری است.');
            $futureItinerary = $pdo->prepare("SELECT COUNT(*) FROM fleet_passenger_itinerary WHERE passenger_id = ? AND sequence_no > ? AND status IN ('planned','boarded')");
            $futureItinerary->execute([(int) $row['passenger_id'], (int) $row['sequence_no']]);
            if ((int) $futureItinerary->fetchColumn() > 0) throw new RuntimeException('برای این مسافر هنوز بخش سفر بعدی در برنامه فعلی باقی مانده است؛ انتقال فقط از آخرین بخش تعیین‌تکلیف‌نشده مجاز است.');
            $segmentStopsQ = $pdo->prepare('SELECT p.sequence_no AS p_seq, p.geo_ref AS p_geo, d.sequence_no AS d_seq, d.geo_ref AS d_geo FROM fleet_mission_stops p JOIN fleet_mission_stops d ON d.id = ? WHERE p.id = ? AND p.mission_leg_id = ? AND d.mission_leg_id = ? LIMIT 1');
            $segmentStopsQ->execute([(int) $row['dropoff_mission_stop_id'], (int) $row['pickup_mission_stop_id'], (int) $row['mission_leg_id'], (int) $row['mission_leg_id']]);
            $segmentStops = $segmentStopsQ->fetch(PDO::FETCH_ASSOC);
            if (!$segmentStops || strtolower((string) $segmentStops['d_geo']) !== $destinationGeo) {
                throw new RuntimeException('مقصد مرحله جایگزین باید با مقصد همین بخش از itinerary مسافر یکسان باشد.');
            }
            $requestStopsQ = $pdo->prepare('SELECT sequence_no, stop_type, geo_ref FROM fleet_request_stops WHERE request_id = ? ORDER BY sequence_no');
            $requestStopsQ->execute([(int) $row['request_id']]);
            $requestStopRows = $requestStopsQ->fetchAll(PDO::FETCH_ASSOC);
            $startRequestSequence = 0;
            $destinationRequestSequence = 0;
            $legStartGeo = strtolower(trim((string) ($row['from_leg_start_geo_ref'] ?? '')));
            $segPickupGeo = strtolower(trim((string) $segmentStops['p_geo']));
            $segPickupSeq = (int) $segmentStops['p_seq'];
            $segDropoffSeq = (int) $segmentStops['d_seq'];
            if ((int) $row['from_leg_sequence'] === 1) {
                // On initial leg 1, mission_stop sequence_no mirrors request_stop sequence_no directly
                // (works accurately for both outbound and return segments even when start_geo_ref is NULL).
                foreach ($requestStopRows as $requestStopRow) {
                    $rs = (int) $requestStopRow['sequence_no'];
                    if ($rs === $segPickupSeq && strtolower((string) $requestStopRow['geo_ref']) === $segPickupGeo) {
                        $startRequestSequence = $rs;
                    }
                    if ($rs === $segDropoffSeq && strtolower((string) $requestStopRow['geo_ref']) === $destinationGeo) {
                        $destinationRequestSequence = $rs;
                    }
                }
            }
            if ($startRequestSequence <= 0 || $destinationRequestSequence <= $startRequestSequence) {
                $effectiveStartGeo = $legStartGeo !== '' ? $legStartGeo : $segPickupGeo;
                foreach ($requestStopRows as $requestStopRow) {
                    $requestSequence = (int) $requestStopRow['sequence_no'];
                    if ($effectiveStartGeo !== ''
                        && strtolower((string) $requestStopRow['geo_ref']) === $effectiveStartGeo
                        && in_array($requestStopRow['stop_type'], ['pickup', 'waypoint'], true)) {
                        $startRequestSequence = max($startRequestSequence, $requestSequence);
                    }
                    if ($requestSequence > $startRequestSequence
                        && $startRequestSequence > 0
                        && $requestStopRow['stop_type'] === 'dropoff'
                        && strtolower((string) $requestStopRow['geo_ref']) === $destinationGeo) {
                        $destinationRequestSequence = $requestSequence;
                        break;
                    }
                }
            }
            if ($startRequestSequence <= 0 || $destinationRequestSequence <= $startRequestSequence) {
                throw new RuntimeException('بازه مسیر درخواست برای مرحله جاری قابل تشخیص نیست.');
            }
            $handoverRequestSequence = 0;
            foreach ($requestStopRows as $requestStopRow) {
                $sequence = (int) $requestStopRow['sequence_no'];
                if ($sequence > $startRequestSequence && $sequence < $destinationRequestSequence
                    && $requestStopRow['stop_type'] === 'waypoint'
                    && (string) $requestStopRow['geo_ref'] === $handoverGeo) {
                    $handoverRequestSequence = $sequence;
                    break;
                }
            }
            if ($handoverRequestSequence <= 0) throw new RuntimeException('محل تحویل باید یکی از توقف‌های میانی باقی‌مانده مسیر همین مسافر باشد.');
            $passengerRouteTail = [];
            $foundPassengerDestination = false;
            foreach ($requestStopRows as $remainingStop) {
                $sequence = (int) $remainingStop['sequence_no'];
                if ($sequence <= $handoverRequestSequence || $sequence > $destinationRequestSequence) continue;
                if ($remainingStop['stop_type'] === 'waypoint') {
                    $passengerRouteTail[] = (string) $remainingStop['geo_ref'];
                    continue;
                }
                if ($remainingStop['stop_type'] === 'dropoff' && $sequence === $destinationRequestSequence
                    && (string) $remainingStop['geo_ref'] === $destinationGeo) {
                    $passengerRouteTail[] = (string) $remainingStop['geo_ref'];
                    $foundPassengerDestination = true;
                    break;
                }
            }
            if (!$foundPassengerDestination || !$passengerRouteTail) throw new RuntimeException('مسیر باقی‌مانده مسافر تا مقصد نهایی کامل نیست.');
            if ($remainingRouteGeoRefs === null) {
                $remainingRouteGeoRefs = $passengerRouteTail;
            } elseif ($remainingRouteGeoRefs !== $passengerRouteTail) {
                throw new RuntimeException('مسافران انتخاب‌شده مسیر باقی‌مانده یکسانی ندارند؛ برای حفظ ترتیب توقف‌ها باید انتقال جداگانه برنامه‌ریزی شود.');
            }
            if ($fromAssignmentId && ((int) $row['from_assignment_id'] !== $fromAssignmentId || (int) $row['mission_leg_id'] !== $fromLegId)) {
                throw new RuntimeException('همه مسافران یک نوبت تحویل باید از یک راننده و یک مرحله جاری باشند.');
            }
            $fromAssignmentId = (int) $row['from_assignment_id'];
            $fromDriverId = (int) $row['from_driver_id'];
            $fromLegId = (int) $row['mission_leg_id'];
            if ($transferAt < (string) $row['from_start'] || $transferAt > (string) $row['from_end']) throw new RuntimeException('زمان تحویل خارج از بازه مأموریت راننده فعلی است.');
            $already = $pdo->prepare("SELECT id FROM fleet_passenger_transfers WHERE from_itinerary_id = ? AND status IN ('pending','confirmed') LIMIT 1");
            $already->execute([$itineraryId]);
            if ($already->fetchColumn()) throw new RuntimeException('برای یکی از مسافران قبلاً انتقال ثبت شده است.');
            $fromRows[] = $row;
        }
        if ($driverId === $fromDriverId) throw new RuntimeException('راننده مرحله بعد باید با راننده فعلی متفاوت باشد.');
        $handoverStopQuery = $pdo->prepare("SELECT id, geo_ref, sequence_no, status FROM fleet_mission_stops WHERE id = ? AND mission_leg_id = ? AND stop_type = 'waypoint' FOR UPDATE");
        $handoverStopQuery->execute([$handoverStopId, $fromLegId]);
        $handoverStop = $handoverStopQuery->fetch(PDO::FETCH_ASSOC);
        if (!$handoverStop || (string) $handoverStop['geo_ref'] !== $handoverGeo
            || in_array((string) $handoverStop['status'], ['completed', 'skipped'], true)) {
            throw new RuntimeException('محل تحویل باید یک توقف میانی معتبر و تکمیل‌نشده در مرحله راننده فعلی باشد.');
        }
        $sequenceCheck = $pdo->prepare('SELECT p.sequence_no AS pickup_sequence, d.sequence_no AS dropoff_sequence FROM fleet_mission_stops p JOIN fleet_mission_stops d ON d.id = ? WHERE p.id = ? AND p.mission_leg_id = ? AND d.mission_leg_id = ?');
        foreach ($fromRows as $fromRow) {
            $sequenceCheck->execute([(int) $fromRow['dropoff_mission_stop_id'], (int) $fromRow['pickup_mission_stop_id'], $fromLegId, $fromLegId]);
            $segment = $sequenceCheck->fetch(PDO::FETCH_ASSOC);
            if (!$segment || (int) $handoverStop['sequence_no'] <= (int) $segment['pickup_sequence'] || (int) $handoverStop['sequence_no'] >= (int) $segment['dropoff_sequence']) {
                throw new RuntimeException('توقف تحویل باید بین مبدأ و مقصد همین بخش سفر مسافر قرار داشته باشد.');
            }
        }
        $driverLock = $pdo->prepare('SELECT d.default_vehicle_id, d.is_active, u.is_active AS user_active FROM fleet_drivers d JOIN users u ON u.id = d.user_id WHERE d.id = ? FOR UPDATE');
        $driverLock->execute([$driverId]);
        $driver = $driverLock->fetch(PDO::FETCH_ASSOC);
        if (!$driver || (int) $driver['is_active'] !== 1 || (int) $driver['user_active'] !== 1 || (int) $driver['default_vehicle_id'] !== $vehicleId) throw new RuntimeException('راننده جایگزین و خودروی ثابت او معتبر نیستند.');
        $vehicleLock = $pdo->prepare("SELECT is_active, status, operational_capacity FROM fleet_vehicles WHERE id = ? FOR UPDATE");
        $vehicleLock->execute([$vehicleId]);
        $vehicle = $vehicleLock->fetch(PDO::FETCH_ASSOC);
        if (!$vehicle || (int) $vehicle['is_active'] !== 1 || $vehicle['status'] !== 'active' || (int) $vehicle['operational_capacity'] < count($fromRows)) throw new RuntimeException('خودروی راننده جایگزین فعال نیست یا ظرفیت کافی ندارد.');
        $transferCheckGeos = array_values(array_unique(array_merge([$handoverGeo], $remainingRouteGeoRefs ?? [$destinationGeo])));
        foreach ($transferCheckGeos as $transferGeo) {
            $restricted = $pdo->prepare('SELECT id FROM fleet_destinations WHERE geo_ref = ? AND is_restricted = 1 AND is_active = 1');
            $restricted->execute([strtolower((string) $transferGeo)]);
            foreach ($restricted->fetchAll(PDO::FETCH_COLUMN) as $destinationId) {
                if (!fleet_driver_has_restricted_access($pdo, $driverId, (int) $destinationId, $transferAt, $plannedEnd, $missionId)) {
                    throw new RuntimeException('راننده جایگزین مجوز لازم برای یکی از نقاط محدود مرحله جدید (شامل توقف‌های میانی) را ندارد.');
                }
            }
        }
        if (substr($transferAt, 0, 10) === date('Y-m-d')) {
            $presence = $pdo->prepare('SELECT status FROM fleet_driver_presence WHERE driver_id = ? AND work_date = CURRENT_DATE() FOR UPDATE');
            $presence->execute([$driverId]);
            if ($presence->fetchColumn() !== 'present') throw new RuntimeException('راننده جایگزین برای امروز حاضر ثبت نشده است.');
        }
        foreach ([['fleet_driver_reservations', 'driver_id', $driverId], ['fleet_vehicle_reservations', 'vehicle_id', $vehicleId]] as [$table, $column, $id]) {
            $conflict = $pdo->prepare("SELECT id FROM $table WHERE $column = ? AND status IN ('active','confirmed') AND starts_at < ? AND ends_at > ? LIMIT 1 FOR UPDATE");
            $conflict->execute([$id, $plannedEnd, $transferAt]);
            if ($conflict->fetchColumn()) throw new RuntimeException('راننده یا خودروی جایگزین در بازه مرحله جدید رزرو متعارض دارد.');
        }
        $nextLeg = $pdo->prepare('SELECT COALESCE(MAX(sequence_no), 0) + 1 FROM fleet_mission_legs WHERE mission_id = ?');
        $nextLeg->execute([$missionId]);
        $legSequence = (int) $nextLeg->fetchColumn();
        $legInsert = $pdo->prepare("INSERT INTO fleet_mission_legs (mission_id, sequence_no, status, planned_start, planned_end, start_geo_ref, end_geo_ref) VALUES (?, ?, 'planned', ?, ?, ?, ?)");
        $legInsert->execute([$missionId, $legSequence, $transferAt, $plannedEnd, $handoverGeo, $destinationGeo]);
        $newLegId = (int) $pdo->lastInsertId();
        $stopInsert = $pdo->prepare('INSERT INTO fleet_mission_stops (mission_leg_id, sequence_no, stop_type, geo_ref, planned_arrival, note) VALUES (?, ?, ?, ?, ?, ?)');
        $stopSequence = 1;
        $stopInsert->execute([$newLegId, $stopSequence++, 'pickup', $handoverGeo, $transferAt, 'محل تحویل رسمی مسافر']);
        $pickupStopId = (int) $pdo->lastInsertId();
        $dropoffStopId = 0;
        $tailCount = count($remainingRouteGeoRefs ?? []);
        foreach (($remainingRouteGeoRefs ?? []) as $tailIndex => $tailGeoRef) {
            $isFinalStop = $tailIndex === $tailCount - 1;
            $stopInsert->execute([
                $newLegId,
                $stopSequence++,
                $isFinalStop ? 'dropoff' : 'waypoint',
                $tailGeoRef,
                $isFinalStop ? $plannedEnd : null,
                $isFinalStop ? 'مقصد نهایی ادامه سفر' : 'توقف میانی مسیر باقی‌مانده'
            ]);
            if ($isFinalStop) $dropoffStopId = (int) $pdo->lastInsertId();
        }
        if ($dropoffStopId <= 0) throw new RuntimeException('ساخت توقف مقصد نهایی مرحله جدید ناموفق بود.');
        $driverReservation = $pdo->prepare("INSERT INTO fleet_driver_reservations (driver_id, starts_at, ends_at, reservation_type, status, source_type, source_id, note, created_by) VALUES (?, ?, ?, 'mission', 'active', 'mission', ?, ?, ?)");
        $driverReservation->execute([$driverId, $transferAt, $plannedEnd, $missionId, 'مرحله جایگزین مأموریت ' . $missionId, (int) $user['id']]);
        $driverReservationId = (int) $pdo->lastInsertId();
        $vehicleReservation = $pdo->prepare("INSERT INTO fleet_vehicle_reservations (vehicle_id, starts_at, ends_at, reservation_type, status, source_type, source_id, note, created_by) VALUES (?, ?, ?, 'mission', 'active', 'mission', ?, ?, ?)");
        $vehicleReservation->execute([$vehicleId, $transferAt, $plannedEnd, $missionId, 'مرحله جایگزین مأموریت ' . $missionId, (int) $user['id']]);
        $vehicleReservationId = (int) $pdo->lastInsertId();
        $assignmentInsert = $pdo->prepare("INSERT INTO fleet_assignments (mission_leg_id, driver_id, vehicle_id, driver_reservation_id, vehicle_reservation_id, status, starts_at, ends_at, approved_by, approved_at, created_by) VALUES (?, ?, ?, ?, ?, 'approved', ?, ?, ?, NOW(), ?)");
        $assignmentInsert->execute([$newLegId, $driverId, $vehicleId, $driverReservationId, $vehicleReservationId, $transferAt, $plannedEnd, (int) $user['id'], (int) $user['id']]);
        $newAssignmentId = (int) $pdo->lastInsertId();
        $pdo->prepare('UPDATE fleet_driver_reservations SET source_id = ? WHERE id = ?')->execute([$missionId, $driverReservationId]);
        $pdo->prepare('UPDATE fleet_vehicle_reservations SET source_id = ? WHERE id = ?')->execute([$missionId, $vehicleReservationId]);
        $pdo->prepare("UPDATE fleet_mission_legs SET status = 'assigned' WHERE id = ?")->execute([$newLegId]);
        $pdo->prepare("UPDATE fleet_missions SET status = 'in_progress' WHERE id = ?")->execute([$missionId]);
        $toItineraryInsert = $pdo->prepare("INSERT INTO fleet_passenger_itinerary (passenger_id, request_id, mission_id, mission_leg_id, pickup_mission_stop_id, dropoff_mission_stop_id, sequence_no, status) VALUES (?, ?, ?, ?, ?, ?, ?, 'planned')");
        $transferInsert = $pdo->prepare("INSERT INTO fleet_passenger_transfers (passenger_id, from_itinerary_id, to_itinerary_id, from_mission_leg_id, to_mission_leg_id, from_assignment_id, to_assignment_id, geo_ref, transferred_at, reason, passenger_condition, approved_by, approved_at, status, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), 'pending', ?)");
        foreach ($fromRows as $fromRow) {
            $originalDropoffStopId = (int) $fromRow['dropoff_mission_stop_id'];
            $pdo->prepare('UPDATE fleet_passenger_itinerary SET dropoff_mission_stop_id = ? WHERE id = ? AND status = \'boarded\'')->execute([$handoverStopId, (int) $fromRow['id']]);
            $seqQ = $pdo->prepare('SELECT COALESCE(MAX(sequence_no), 0) + 1 FROM fleet_passenger_itinerary WHERE passenger_id = ?');
            $seqQ->execute([(int) $fromRow['passenger_id']]);
            $itinerarySequence = (int) $seqQ->fetchColumn();
            $toItineraryInsert->execute([(int) $fromRow['passenger_id'], (int) $fromRow['request_id'], $missionId, $newLegId, $pickupStopId, $dropoffStopId, $itinerarySequence]);
            $toItineraryId = (int) $pdo->lastInsertId();
            $transferInsert->execute([(int) $fromRow['passenger_id'], (int) $fromRow['id'], $toItineraryId, $fromLegId, $newLegId, $fromAssignmentId, $newAssignmentId, $handoverGeo, $transferAt, mb_substr($reason, 0, 500, 'UTF-8'), mb_substr($condition, 0, 500, 'UTF-8') ?: null, (int) $user['id'], (int) $user['id']]);
            $transferId = (int) $pdo->lastInsertId();
            fleet_audit(
                $pdo,
                (int) $user['id'],
                'passenger_transfer',
                $transferId,
                'passenger_transfer_approved_pending_driver_confirmation',
                [
                    'mission_id' => $missionId,
                    'passenger_id' => (int) $fromRow['passenger_id'],
                    'from_itinerary_id' => (int) $fromRow['id'],
                    'from_assignment_id' => $fromAssignmentId,
                    'to_assignment_id' => $newAssignmentId,
                    'handover_stop_id' => $handoverStopId,
                    'original_dropoff_mission_stop_id' => $originalDropoffStopId,
                ],
                $reason,
                ['dropoff_mission_stop_id' => $originalDropoffStopId]
            );
        }
        $approval = $pdo->prepare("INSERT INTO fleet_approvals (entity_type, entity_id, approval_type, decision, decided_by, decided_at, reason, metadata_json) VALUES ('passenger_transfer_batch', ?, 'dispatch', 'approved', ?, NOW(), ?, ?)");
        $approval->execute([$newAssignmentId, (int) $user['id'], mb_substr($reason, 0, 1000, 'UTF-8'), json_encode(['mission_id' => $missionId, 'from_assignment_id' => $fromAssignmentId, 'passenger_count' => count($fromRows)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        $pdo->commit();
        return $newAssignmentId;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_driver_confirm_transfer(array $user, int $transferId, string $side): void
{
    $driverId = fleet_current_driver_id($user);
    if ($driverId <= 0) throw new RuntimeException('حساب شما به‌عنوان راننده فعال ناوگان ثبت نشده است.');
    if (!in_array($side, ['from', 'to'], true)) throw new RuntimeException('نوع تأیید تحویل معتبر نیست.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT t.*, fa.driver_id AS from_driver_id, fa.status AS from_assignment_status, ta.driver_id AS to_driver_id, ta.status AS to_assignment_status, ta.starts_at AS to_assignment_start, ta.ends_at AS to_assignment_end FROM fleet_passenger_transfers t JOIN fleet_assignments fa ON fa.id = t.from_assignment_id JOIN fleet_assignments ta ON ta.id = t.to_assignment_id WHERE t.id = ? FOR UPDATE');
        $q->execute([$transferId]);
        $transfer = $q->fetch(PDO::FETCH_ASSOC);
        if (!$transfer || $transfer['status'] !== 'pending') throw new RuntimeException('درخواست تحویل در وضعیت انتظار تأیید نیست.');
        $confirmNow = fleet_now();
        if (strtotime($confirmNow) < strtotime((string) $transfer['transferred_at']) - 900 || strtotime($confirmNow) >= strtotime((string) $transfer['to_assignment_end'])) {
            throw new RuntimeException('تأیید تحویل فقط از ۱۵ دقیقه پیش از زمان برنامه‌ریزی‌شده تا پایان مرحله جایگزین مجاز است.');
        }
        if ($side === 'from') {
            if ((int) $transfer['from_driver_id'] !== $driverId || $transfer['from_assignment_status'] !== 'started') throw new RuntimeException('فقط راننده فعلیِ در حال اجرای مأموریت می‌تواند تحویل را تأیید کند.');
            $pdo->prepare('UPDATE fleet_passenger_transfers SET from_driver_confirmed_at = COALESCE(from_driver_confirmed_at, NOW()) WHERE id = ?')->execute([$transferId]);
        } else {
            if ((int) $transfer['to_driver_id'] !== $driverId || !in_array($transfer['to_assignment_status'], ['approved', 'started'], true)) throw new RuntimeException('فقط راننده جایگزینِ تخصیص‌یافته می‌تواند دریافت مسافر را تأیید کند.');
            $pdo->prepare('UPDATE fleet_passenger_transfers SET to_driver_confirmed_at = COALESCE(to_driver_confirmed_at, NOW()) WHERE id = ?')->execute([$transferId]);
        }
        $check = $pdo->prepare('SELECT from_driver_confirmed_at, to_driver_confirmed_at FROM fleet_passenger_transfers WHERE id = ? FOR UPDATE');
        $check->execute([$transferId]);
        $confirmations = $check->fetch(PDO::FETCH_ASSOC);
        if (!empty($confirmations['from_driver_confirmed_at']) && !empty($confirmations['to_driver_confirmed_at'])) {
            $pdo->prepare("UPDATE fleet_passenger_transfers SET status = 'confirmed', transferred_at = NOW() WHERE id = ? AND status = 'pending'")->execute([$transferId]);
            $itinerary = $pdo->prepare("SELECT i.request_id, i.dropoff_mission_stop_id FROM fleet_passenger_itinerary i WHERE i.id = ? AND i.status = 'boarded' FOR UPDATE");
            $itinerary->execute([(int) $transfer['from_itinerary_id']]);
            $fromItinerary = $itinerary->fetch(PDO::FETCH_ASSOC);
            if (!$fromItinerary) throw new RuntimeException('برنامه مسافر در مرحله قبلی دیگر در وضعیت سوارشده نیست.');
            $handoverOrder = $pdo->prepare('SELECT sequence_no FROM fleet_mission_stops WHERE id = ? AND mission_leg_id = ?');
            $handoverOrder->execute([(int) $fromItinerary['dropoff_mission_stop_id'], (int) $transfer['from_mission_leg_id']]);
            $handoverSequence = $handoverOrder->fetchColumn();
            if ($handoverSequence === false) throw new RuntimeException('توقف تحویل در مرحله قبلی پیدا نشد.');
            $priorStops = $pdo->prepare("SELECT COUNT(*) FROM fleet_mission_stops WHERE mission_leg_id = ? AND sequence_no < ? AND status NOT IN ('completed','skipped')");
            $priorStops->execute([(int) $transfer['from_mission_leg_id'], (int) $handoverSequence]);
            if ((int) $priorStops->fetchColumn() > 0) throw new RuntimeException('تا تکمیل توقف‌های قبل از محل تحویل، تأیید نهایی تحویل مجاز نیست.');
            $pdo->prepare("UPDATE fleet_passenger_itinerary SET status = 'alighted', alighted_at = NOW() WHERE id = ?")->execute([(int) $transfer['from_itinerary_id']]);
            $remainingAtStop = $pdo->prepare("SELECT COUNT(*) FROM fleet_passenger_itinerary WHERE dropoff_mission_stop_id = ? AND status IN ('planned','boarded')");
            $remainingAtStop->execute([(int) $fromItinerary['dropoff_mission_stop_id']]);
            if ((int) $remainingAtStop->fetchColumn() === 0) {
                $pdo->prepare("UPDATE fleet_mission_stops SET status = 'completed', actual_arrival = COALESCE(actual_arrival, NOW()), actual_departure = COALESCE(actual_departure, NOW()) WHERE id = ?")->execute([(int) $fromItinerary['dropoff_mission_stop_id']]);
            } else {
                $pdo->prepare("UPDATE fleet_mission_stops SET status = 'arrived', actual_arrival = COALESCE(actual_arrival, NOW()) WHERE id = ?")->execute([(int) $fromItinerary['dropoff_mission_stop_id']]);
            }
            $handoverSequenceQ = $pdo->prepare('SELECT sequence_no FROM fleet_mission_stops WHERE id = ?');
            $handoverSequenceQ->execute([(int) $fromItinerary['dropoff_mission_stop_id']]);
            $handoverSequence = (int) $handoverSequenceQ->fetchColumn();
            $remainingLegItineraries = $pdo->prepare("SELECT COUNT(*) FROM fleet_passenger_itinerary WHERE mission_leg_id = ? AND status IN ('planned','boarded')");
            $remainingLegItineraries->execute([(int) $transfer['from_mission_leg_id']]);
            if ((int) $remainingLegItineraries->fetchColumn() === 0) {
                $pdo->prepare("UPDATE fleet_mission_stops SET status = 'skipped' WHERE mission_leg_id = ? AND sequence_no > ? AND status NOT IN ('completed','skipped')")->execute([(int) $transfer['from_mission_leg_id'], $handoverSequence]);
            }
            fleet_request_event($pdo, (int) $fromItinerary['request_id'], (int) $user['id'], 'passenger_transfer_confirmed', 'assigned', 'assigned', 'تحویل مسافر توسط هر دو راننده تأیید شد.', ['transfer_id' => $transferId, 'to_assignment_id' => (int) $transfer['to_assignment_id']]);
            fleet_audit($pdo, (int) $user['id'], 'passenger_transfer', $transferId, 'passenger_transfer_confirmed', ['from_driver_id' => (int) $transfer['from_driver_id'], 'to_driver_id' => (int) $transfer['to_driver_id']]);
        } else {
            fleet_audit($pdo, (int) $user['id'], 'passenger_transfer', $transferId, 'passenger_transfer_driver_confirmed', ['side' => $side, 'driver_id' => $driverId]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_driver_start_assignment(array $user, int $assignmentId): void
{
    $driverId = fleet_current_driver_id($user);
    if ($driverId <= 0) throw new RuntimeException('حساب شما به‌عنوان راننده فعال ناوگان ثبت نشده است.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $assignment = fleet_driver_assignment_row($pdo, $driverId, $assignmentId);
        if (!$assignment || $assignment['status'] !== 'approved') throw new RuntimeException('این مأموریت در وضعیت قابل شروع نیست.');
        $now = fleet_now();
        if (strtotime($now) < strtotime((string) $assignment['starts_at']) - 1800) throw new RuntimeException('شروع مأموریت زودتر از ۳۰ دقیقه مانده به زمان برنامه‌ریزی‌شده مجاز نیست.');
        if (strtotime($now) >= strtotime((string) $assignment['ends_at'])) throw new RuntimeException('بازه برنامه‌ریزی‌شده مأموریت پایان یافته است؛ مسئول ناوگان باید زمان را بازبینی کند.');
        if (substr((string) $assignment['starts_at'], 0, 10) === date('Y-m-d')) {
            $presence = $pdo->prepare('SELECT status FROM fleet_driver_presence WHERE driver_id = ? AND work_date = CURRENT_DATE() FOR UPDATE');
            $presence->execute([$driverId]);
            if ($presence->fetchColumn() !== 'present') throw new RuntimeException('برای شروع مأموریت باید حضور امروز شما ثبت شده باشد.');
        }
        $pdo->prepare("UPDATE fleet_assignments SET status = 'started', started_at = NOW() WHERE id = ? AND status = 'approved'")->execute([$assignmentId]);
        $pdo->prepare("UPDATE fleet_mission_legs SET status = 'in_progress', actual_start = NOW() WHERE id = ?")->execute([(int) $assignment['mission_leg_id']]);
        $pdo->prepare("UPDATE fleet_missions SET status = 'in_progress', actual_start = COALESCE(actual_start, NOW()) WHERE id = ?")->execute([(int) $assignment['mission_id']]);
        $pdo->prepare('UPDATE fleet_driver_status_events SET ended_at = NOW() WHERE driver_id = ? AND ended_at IS NULL')->execute([$driverId]);
        $event = $pdo->prepare("INSERT INTO fleet_driver_status_events (driver_id, status, started_at, source_type, source_id, reason, actor_user_id) VALUES (?, 'mission', NOW(), 'assignment', ?, ?, ?)");
        $event->execute([$driverId, $assignmentId, 'شروع مأموریت ' . $assignment['mission_no'], (int) $user['id']]);
        fleet_audit($pdo, (int) $user['id'], 'assignment', $assignmentId, 'driver_mission_started', ['driver_id' => $driverId, 'mission_id' => (int) $assignment['mission_id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_driver_passenger_event(array $user, int $assignmentId, int $itineraryId, string $eventCode, string $reason = ''): void
{
    $driverId = fleet_current_driver_id($user);
    if ($driverId <= 0) throw new RuntimeException('حساب شما به‌عنوان راننده فعال ناوگان ثبت نشده است.');
    if (!in_array($eventCode, ['board', 'alight', 'no_show'], true)) throw new RuntimeException('رویداد مسافر معتبر نیست.');
    $cleanReason = mb_substr(trim($reason), 0, 500, 'UTF-8');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $assignment = fleet_driver_assignment_row($pdo, $driverId, $assignmentId);
        if (!$assignment || $assignment['status'] !== 'started') throw new RuntimeException('ثبت وضعیت مسافر فقط هنگام اجرای مأموریت ممکن است.');
        $iq = $pdo->prepare('SELECT i.*, p.full_name_snapshot FROM fleet_passenger_itinerary i JOIN fleet_request_passengers p ON p.id = i.passenger_id AND p.request_id = i.request_id WHERE i.id = ? AND i.mission_leg_id = ? AND i.mission_id = ? FOR UPDATE');
        $iq->execute([$itineraryId, (int) $assignment['mission_leg_id'], (int) $assignment['mission_id']]);
        $itinerary = $iq->fetch(PDO::FETCH_ASSOC);
        if (!$itinerary) throw new RuntimeException('مسافر در برنامه همین مأموریت پیدا نشد.');
        $targetStopId = $eventCode === 'alight' ? (int) $itinerary['dropoff_mission_stop_id'] : (int) $itinerary['pickup_mission_stop_id'];
        $targetStopQ = $pdo->prepare('SELECT sequence_no FROM fleet_mission_stops WHERE id = ? AND mission_leg_id = ?');
        $targetStopQ->execute([$targetStopId, (int) $assignment['mission_leg_id']]);
        $targetSequence = $targetStopQ->fetchColumn();
        if ($targetSequence === false) throw new RuntimeException('توقف مرتبط با مسافر در مرحله جاری پیدا نشد.');
        $priorStopQ = $pdo->prepare("SELECT COUNT(*) FROM fleet_mission_stops WHERE mission_leg_id = ? AND sequence_no < ? AND status NOT IN ('completed','skipped')");
        $priorStopQ->execute([(int) $assignment['mission_leg_id'], (int) $targetSequence]);
        if ((int) $priorStopQ->fetchColumn() > 0) throw new RuntimeException('ابتدا باید توقف‌های قبلی مسیر تکمیل شوند.');
        if ($eventCode === 'board') {
            $incomingTransfer = $pdo->prepare("SELECT status FROM fleet_passenger_transfers WHERE to_itinerary_id = ? ORDER BY id DESC LIMIT 1");
            $incomingTransfer->execute([$itineraryId]);
            $transferStatus = $incomingTransfer->fetchColumn();
            if ($transferStatus !== false && $transferStatus !== 'confirmed') throw new RuntimeException('سوارشدن در مرحله جایگزین تا تأیید تحویل توسط هر دو راننده مجاز نیست.');
            if ($itinerary['status'] !== 'planned') throw new RuntimeException('وضعیت فعلی مسافر اجازه ثبت سوارشدن را نمی‌دهد.');
            $pdo->prepare("UPDATE fleet_passenger_itinerary SET status = 'boarded', boarded_at = NOW() WHERE id = ?")->execute([$itineraryId]);
            $pdo->prepare("UPDATE fleet_request_passengers SET status = 'boarded' WHERE id = ?")->execute([(int) $itinerary['passenger_id']]);
            $stopId = (int) $itinerary['pickup_mission_stop_id'];
            $pdo->prepare("UPDATE fleet_mission_stops SET status = 'arrived', actual_arrival = COALESCE(actual_arrival, NOW()) WHERE id = ?")->execute([$stopId]);
            $remaining = $pdo->prepare("SELECT COUNT(*) FROM fleet_passenger_itinerary WHERE pickup_mission_stop_id = ? AND status = 'planned'");
            $remaining->execute([$stopId]);
            if ((int) $remaining->fetchColumn() === 0) $pdo->prepare("UPDATE fleet_mission_stops SET actual_departure = COALESCE(actual_departure, NOW()), status = 'completed' WHERE id = ?")->execute([$stopId]);
            $reqEventCode = 'passenger_boarded';
            $reqEventNote = 'ثبت سوارشدن مسافر';
            $auditAction = 'passenger_board';
        } elseif ($eventCode === 'no_show') {
            $incomingTransfer = $pdo->prepare("SELECT status FROM fleet_passenger_transfers WHERE to_itinerary_id = ? ORDER BY id DESC LIMIT 1");
            $incomingTransfer->execute([$itineraryId]);
            $transferStatus = $incomingTransfer->fetchColumn();
            if ($transferStatus === 'pending') {
                throw new RuntimeException('این مسافر در انتظار تأیید تحویل است؛ ابتدا تحویل باید تأیید یا توسط دیسپچر لغو شود.');
            }
            if ($itinerary['status'] !== 'planned') {
                throw new RuntimeException('ثبت عدم حضور فقط برای مسافری که هنوز سوار نشده ممکن است.');
            }
            $pdo->prepare("UPDATE fleet_passenger_itinerary SET status = 'no_show' WHERE id = ?")->execute([$itineraryId]);
            fleet_reconcile_stops_after_itinerary_drop(
                $pdo,
                (int) $assignment['mission_leg_id'],
                (int) $itinerary['pickup_mission_stop_id'],
                (int) $itinerary['dropoff_mission_stop_id']
            );
            fleet_sync_passenger_terminal_status($pdo, (int) $itinerary['passenger_id']);
            $reqEventCode = 'passenger_no_show';
            $reqEventNote = $cleanReason !== '' ? ('ثبت عدم حضور مسافر: ' . $cleanReason) : 'ثبت عدم حضور مسافر توسط راننده';
            $auditAction = 'passenger_no_show';
        } else {
            $pendingTransfer = $pdo->prepare("SELECT status FROM fleet_passenger_transfers WHERE from_itinerary_id = ? ORDER BY id DESC LIMIT 1");
            $pendingTransfer->execute([$itineraryId]);
            $outgoingTransferStatus = $pendingTransfer->fetchColumn();
            if ($outgoingTransferStatus === 'pending') throw new RuntimeException('پیاده‌شدن در محل تحویل تا تأیید دریافت توسط راننده جایگزین مجاز نیست.');
            if ($itinerary['status'] !== 'boarded') throw new RuntimeException('مسافر باید پیش از پیاده‌شدن سوار شده باشد.');
            $pdo->prepare("UPDATE fleet_passenger_itinerary SET status = 'alighted', alighted_at = NOW() WHERE id = ?")->execute([$itineraryId]);
            $stopId = (int) $itinerary['dropoff_mission_stop_id'];
            $pdo->prepare("UPDATE fleet_mission_stops SET status = 'arrived', actual_arrival = COALESCE(actual_arrival, NOW()) WHERE id = ?")->execute([$stopId]);
            $remainingAtStop = $pdo->prepare("SELECT COUNT(*) FROM fleet_passenger_itinerary WHERE dropoff_mission_stop_id = ? AND status IN ('planned','boarded')");
            $remainingAtStop->execute([$stopId]);
            if ((int) $remainingAtStop->fetchColumn() === 0) $pdo->prepare("UPDATE fleet_mission_stops SET actual_departure = COALESCE(actual_departure, NOW()), status = 'completed' WHERE id = ?")->execute([$stopId]);
            fleet_sync_passenger_terminal_status($pdo, (int) $itinerary['passenger_id']);
            $reqEventCode = 'passenger_alighted';
            $reqEventNote = 'ثبت پیاده‌شدن مسافر';
            $auditAction = 'passenger_alight';
        }
        $requestStatusQ = $pdo->prepare('SELECT status FROM fleet_requests WHERE id = ?');
        $requestStatusQ->execute([(int) $itinerary['request_id']]);
        $requestStatus = (string) ($requestStatusQ->fetchColumn() ?: 'assigned');
        fleet_request_event($pdo, (int) $itinerary['request_id'], (int) $user['id'], $reqEventCode, $requestStatus, $requestStatus, $reqEventNote, ['assignment_id' => $assignmentId, 'itinerary_id' => $itineraryId, 'passenger_id' => (int) $itinerary['passenger_id']]);
        fleet_audit($pdo, (int) $user['id'], 'passenger_itinerary', $itineraryId, $auditAction, ['assignment_id' => $assignmentId, 'passenger_id' => (int) $itinerary['passenger_id'], 'passenger_name' => (string) $itinerary['full_name_snapshot'], 'status' => $eventCode === 'board' ? 'boarded' : ($eventCode === 'no_show' ? 'no_show' : 'alighted')], $cleanReason, ['status' => (string) $itinerary['status']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/**
 * Allows dispatchers to cancel a single unboarded passenger itinerary row from an
 * assigned or in-progress mission without cancelling the entire mission.
 */
function fleet_cancel_passenger_itinerary(array $user, int $itineraryId, string $reason): int
{
    if (!user_can_any($user, ['fleet.dispatch.assign', 'fleet.dispatch.approve'])) {
        throw new RuntimeException('مجوز لغو مسافر در مأموریت را ندارید.');
    }
    $cleanReason = mb_substr(trim($reason), 0, 500, 'UTF-8');
    if ($itineraryId <= 0 || $cleanReason === '') {
        throw new RuntimeException('شناسه برنامه سفر مسافر و علت لغو الزامی است.');
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $iq = $pdo->prepare(
            "SELECT i.*, p.full_name_snapshot, m.status AS mission_status
             FROM fleet_passenger_itinerary i
             JOIN fleet_request_passengers p ON p.id = i.passenger_id AND p.request_id = i.request_id
             JOIN fleet_missions m ON m.id = i.mission_id
             WHERE i.id = ?
             FOR UPDATE"
        );
        $iq->execute([$itineraryId]);
        $itinerary = $iq->fetch(PDO::FETCH_ASSOC);
        if (!$itinerary) {
            throw new RuntimeException('ردیف برنامه سفر مسافر پیدا نشد.');
        }
        $missionId = (int) $itinerary['mission_id'];
        if (!in_array((string) $itinerary['mission_status'], ['assigned', 'in_progress'], true)) {
            throw new RuntimeException('لغو مسافر فقط در مأموریت‌های تخصیص‌یافته یا در حال اجرا ممکن است.');
        }
        if ((string) $itinerary['status'] !== 'planned') {
            throw new RuntimeException('فقط مسافری که هنوز سوار نشده (در وضعیت برنامه‌ریزی‌شده) قابل لغو است.');
        }
        $pendingIncoming = $pdo->prepare("SELECT id FROM fleet_passenger_transfers WHERE to_itinerary_id = ? AND status = 'pending' LIMIT 1");
        $pendingIncoming->execute([$itineraryId]);
        if ($pendingIncoming->fetchColumn()) {
            throw new RuntimeException('این ردیف مقصد یک تحویل در انتظار تأیید است؛ ابتدا از بخش لغو تحویل اقدام کنید.');
        }
        $pdo->prepare("UPDATE fleet_passenger_itinerary SET status = 'cancelled' WHERE id = ?")->execute([$itineraryId]);
        fleet_reconcile_stops_after_itinerary_drop(
            $pdo,
            (int) $itinerary['mission_leg_id'],
            (int) $itinerary['pickup_mission_stop_id'],
            (int) $itinerary['dropoff_mission_stop_id']
        );
        fleet_sync_passenger_terminal_status($pdo, (int) $itinerary['passenger_id']);
        $reqStatusQ = $pdo->prepare('SELECT status FROM fleet_requests WHERE id = ?');
        $reqStatusQ->execute([(int) $itinerary['request_id']]);
        $reqStatus = (string) ($reqStatusQ->fetchColumn() ?: 'assigned');
        fleet_request_event(
            $pdo,
            (int) $itinerary['request_id'],
            (int) $user['id'],
            'passenger_cancelled',
            $reqStatus,
            $reqStatus,
            'لغو مسافر توسط دیسپچر: ' . $cleanReason,
            ['mission_id' => $missionId, 'itinerary_id' => $itineraryId, 'passenger_id' => (int) $itinerary['passenger_id']]
        );
        fleet_audit(
            $pdo,
            (int) $user['id'],
            'passenger_itinerary',
            $itineraryId,
            'passenger_itinerary_cancelled',
            ['mission_id' => $missionId, 'passenger_id' => (int) $itinerary['passenger_id'], 'passenger_name' => (string) $itinerary['full_name_snapshot'], 'status' => 'cancelled'],
            $cleanReason,
            ['status' => 'planned']
        );
        $pdo->commit();
        return $missionId;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_driver_complete_mission_stop(array $user, int $assignmentId, int $stopId): void
{
    $driverId = fleet_current_driver_id($user);
    if ($driverId <= 0) throw new RuntimeException('حساب شما به‌عنوان راننده فعال ناوگان ثبت نشده است.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $assignment = fleet_driver_assignment_row($pdo, $driverId, $assignmentId);
        if (!$assignment || $assignment['status'] !== 'started') throw new RuntimeException('برای ثبت توقف باید مأموریت در حال اجرا باشد.');
        $stopQuery = $pdo->prepare("SELECT id, stop_type, status, geo_ref, sequence_no FROM fleet_mission_stops WHERE id = ? AND mission_leg_id = ? AND stop_type = 'waypoint' FOR UPDATE");
        $stopQuery->execute([$stopId, (int) $assignment['mission_leg_id']]);
        $stop = $stopQuery->fetch(PDO::FETCH_ASSOC);
        if (!$stop || in_array($stop['status'], ['completed', 'skipped'], true)) throw new RuntimeException('توقف میانی برای ثبت یا تکمیل در دسترس نیست.');
        $priorStops = $pdo->prepare("SELECT COUNT(*) FROM fleet_mission_stops WHERE mission_leg_id = ? AND sequence_no < ? AND status NOT IN ('completed','skipped')");
        $priorStops->execute([(int) $assignment['mission_leg_id'], (int) $stop['sequence_no']]);
        if ((int) $priorStops->fetchColumn() > 0) throw new RuntimeException('ابتدا باید توقف‌های قبلی مسیر تکمیل شوند.');
        $pendingTransfer = $pdo->prepare("SELECT t.id FROM fleet_passenger_transfers t JOIN fleet_passenger_itinerary i ON i.id = t.from_itinerary_id WHERE t.from_mission_leg_id = ? AND i.dropoff_mission_stop_id = ? AND t.status = 'pending' LIMIT 1");
        $pendingTransfer->execute([(int) $assignment['mission_leg_id'], $stopId]);
        if ($pendingTransfer->fetchColumn()) throw new RuntimeException('این توقف محل تحویل مسافر است؛ ابتدا تأیید هر دو راننده باید کامل شود.');
        $pdo->prepare("UPDATE fleet_mission_stops SET status = 'completed', actual_arrival = COALESCE(actual_arrival, NOW()), actual_departure = NOW() WHERE id = ?")->execute([$stopId]);
        $requests = $pdo->prepare("SELECT request_id FROM fleet_mission_requests WHERE mission_id = ? AND status = 'active' ORDER BY request_id");
        $requests->execute([(int) $assignment['mission_id']]);
        foreach ($requests->fetchAll(PDO::FETCH_COLUMN) as $requestId) {
            fleet_request_event($pdo, (int) $requestId, (int) $user['id'], 'mission_waypoint_completed', 'assigned', 'assigned', 'توقف میانی توسط راننده تکمیل شد.', ['assignment_id' => $assignmentId, 'mission_stop_id' => $stopId, 'sequence_no' => (int) $stop['sequence_no']]);
        }
        fleet_audit($pdo, (int) $user['id'], 'mission_stop', $stopId, 'waypoint_completed', ['assignment_id' => $assignmentId, 'mission_id' => (int) $assignment['mission_id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_driver_complete_assignment(array $user, int $assignmentId): void
{
    $driverId = fleet_current_driver_id($user);
    if ($driverId <= 0) throw new RuntimeException('حساب شما به‌عنوان راننده فعال ناوگان ثبت نشده است.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $assignment = fleet_driver_assignment_row($pdo, $driverId, $assignmentId);
        if (!$assignment || $assignment['status'] !== 'started') throw new RuntimeException('این مأموریت در وضعیت قابل خاتمه نیست.');
        $remaining = $pdo->prepare("SELECT COUNT(*) FROM fleet_passenger_itinerary WHERE mission_leg_id = ? AND status IN ('planned','boarded')");
        $remaining->execute([(int) $assignment['mission_leg_id']]);
        if ((int) $remaining->fetchColumn() > 0) throw new RuntimeException('تا تعیین تکلیف همه مسافران (پیاده‌شدن، عدم حضور یا لغو)، خاتمه مأموریت مجاز نیست.');
        $remainingStops = $pdo->prepare("SELECT COUNT(*) FROM fleet_mission_stops WHERE mission_leg_id = ? AND status NOT IN ('completed','skipped')");
        $remainingStops->execute([(int) $assignment['mission_leg_id']]);
        if ((int) $remainingStops->fetchColumn() > 0) throw new RuntimeException('تا تکمیل همه توقف‌های مسیر، خاتمه این مرحله مجاز نیست.');
        $pdo->prepare("UPDATE fleet_assignments SET status = 'completed', completed_at = NOW() WHERE id = ?")->execute([$assignmentId]);
        $pdo->prepare("UPDATE fleet_mission_legs SET status = 'completed', actual_end = NOW() WHERE id = ?")->execute([(int) $assignment['mission_leg_id']]);
        $pdo->prepare("UPDATE fleet_driver_reservations SET status = 'completed' WHERE id = ?")->execute([(int) $assignment['driver_reservation_id']]);
        $pdo->prepare("UPDATE fleet_vehicle_reservations SET status = 'completed' WHERE id = ?")->execute([(int) $assignment['vehicle_reservation_id']]);
        $open = $pdo->prepare("SELECT COUNT(*) FROM fleet_assignments WHERE mission_leg_id IN (SELECT id FROM fleet_mission_legs WHERE mission_id = ?) AND status IN ('approved','started')");
        $open->execute([(int) $assignment['mission_id']]);
        if ((int) $open->fetchColumn() === 0) {
            $pdo->prepare("UPDATE fleet_missions SET status = 'completed', actual_end = NOW() WHERE id = ?")->execute([(int) $assignment['mission_id']]);
            $requestLinks = $pdo->prepare("SELECT request_id FROM fleet_mission_requests WHERE mission_id = ? AND status = 'active'");
            $requestLinks->execute([(int) $assignment['mission_id']]);
            foreach ($requestLinks->fetchAll(PDO::FETCH_COLUMN) as $completedRequestId) {
                $statusQ = $pdo->prepare('SELECT status FROM fleet_requests WHERE id = ? FOR UPDATE');
                $statusQ->execute([(int) $completedRequestId]);
                $oldStatus = (string) ($statusQ->fetchColumn() ?: '');
                if ($oldStatus === 'assigned') {
                    $paxSumQ = $pdo->prepare(
                        "SELECT
                            SUM(CASE WHEN status = 'alighted' THEN 1 ELSE 0 END) AS alighted_cnt,
                            SUM(CASE WHEN status = 'no_show' THEN 1 ELSE 0 END) AS noshow_cnt,
                            SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled_cnt
                         FROM fleet_passenger_itinerary
                         WHERE mission_id = ? AND request_id = ?"
                    );
                    $paxSumQ->execute([(int) $assignment['mission_id'], (int) $completedRequestId]);
                    $paxSum = $paxSumQ->fetch(PDO::FETCH_ASSOC) ?: [];
                    $nsCnt = (int) ($paxSum['noshow_cnt'] ?? 0);
                    $cnCnt = (int) ($paxSum['cancelled_cnt'] ?? 0);
                    $doneNote = ($nsCnt > 0 || $cnCnt > 0)
                        ? sprintf('مأموریت خاتمه یافت (پیاده‌شده: %d، عدم حضور: %d، لغوشده: %d).', (int) ($paxSum['alighted_cnt'] ?? 0), $nsCnt, $cnCnt)
                        : 'تمام مسافران مأموریت پیاده شدند.';
                    $pdo->prepare("UPDATE fleet_requests SET status = 'completed' WHERE id = ?")->execute([(int) $completedRequestId]);
                    fleet_request_event($pdo, (int) $completedRequestId, (int) $user['id'], 'request_completed', 'assigned', 'completed', $doneNote, [
                        'alighted' => (int) ($paxSum['alighted_cnt'] ?? 0),
                        'no_show' => $nsCnt,
                        'cancelled' => $cnCnt,
                    ]);
                }
            }
        }
        $pdo->prepare('UPDATE fleet_driver_status_events SET ended_at = NOW() WHERE driver_id = ? AND ended_at IS NULL')->execute([$driverId]);
        $event = $pdo->prepare("INSERT INTO fleet_driver_status_events (driver_id, status, started_at, source_type, source_id, reason, actor_user_id) VALUES (?, 'available', NOW(), 'assignment', ?, 'پایان مأموریت', ?)");
        $event->execute([$driverId, $assignmentId, (int) $user['id']]);
        fleet_audit($pdo, (int) $user['id'], 'assignment', $assignmentId, 'driver_mission_completed', ['driver_id' => $driverId, 'mission_id' => (int) $assignment['mission_id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_driver_report_issue(array $user, int $assignmentId, string $reason): void
{
    $driverId = fleet_current_driver_id($user);
    if ($driverId <= 0) throw new RuntimeException('حساب شما به‌عنوان راننده فعال ناوگان ثبت نشده است.');
    $reason = trim($reason);
    if ($reason === '') throw new RuntimeException('شرح مشکل یا تأخیر الزامی است.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $assignment = fleet_driver_assignment_row($pdo, $driverId, $assignmentId);
        if (!$assignment || !in_array($assignment['status'], ['approved', 'started'], true)) throw new RuntimeException('برای این مأموریت امکان ثبت مشکل وجود ندارد.');
        $rq = $pdo->prepare("SELECT request_id FROM fleet_mission_requests WHERE mission_id = ? AND status = 'active' ORDER BY request_id");
        $rq->execute([(int) $assignment['mission_id']]);
        $requestIds = array_map('intval', $rq->fetchAll(PDO::FETCH_COLUMN));
        if (!$requestIds) throw new RuntimeException('درخواست مرتبط با مأموریت پیدا نشد.');
        foreach ($requestIds as $requestId) {
            fleet_request_event($pdo, $requestId, (int) $user['id'], 'driver_issue', (string) $assignment['status'], (string) $assignment['status'], $reason, ['assignment_id' => $assignmentId, 'driver_id' => $driverId]);
        }
        fleet_audit($pdo, (int) $user['id'], 'assignment', $assignmentId, 'driver_issue_reported', ['mission_id' => (int) $assignment['mission_id'], 'request_ids' => $requestIds], $reason);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}


function fleet_save_executive_service(array $user, array $input): int
{
    if (!user_can($user, 'fleet.executive_service.manage')) throw new RuntimeException('مجوز مدیریت سرویس مدیران را ندارید.');
    $code = strtoupper(trim(fleet_normalize_digits((string) ($input['service_code'] ?? ''))));
    $title = trim((string) ($input['title'] ?? ''));
    $period = (string) ($input['service_period'] ?? '');
    $targetTime = trim(fleet_normalize_digits((string) ($input['target_time'] ?? '')));
    if (!preg_match('/^[A-Z0-9_-]{2,32}$/', $code) || $title === '' || !in_array($period, ['morning', 'evening'], true) || !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/', $targetTime)) {
        throw new RuntimeException('کد، عنوان، نوع سرویس و ساعت هدف معتبر نیست.');
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('INSERT INTO fleet_executive_services (service_code, title, service_period, target_time, window_before_minutes, window_after_minutes, is_active, created_by) VALUES (?, ?, ?, ?, ?, ?, 1, ?)');
        $q->execute([$code, mb_substr($title, 0, 190, 'UTF-8'), $period, $targetTime . ':00', max(0, min(240, (int) ($input['window_before_minutes'] ?? 30))), max(0, min(240, (int) ($input['window_after_minutes'] ?? 60))), (int) $user['id']]);
        $id = (int) $pdo->lastInsertId();
        fleet_audit($pdo, (int) $user['id'], 'executive_service', $id, 'executive_service_created', ['code' => $code, 'period' => $period, 'target_time' => $targetTime]);
        $pdo->commit();
        return $id;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw fleet_friendly_db_exception($e, 'ثبت سرویس مدیران به‌دلیل خطای پایگاه‌داده انجام نشد.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_add_executive_member(array $user, array $input): int
{
    if (!user_can($user, 'fleet.executive_service.manage')) throw new RuntimeException('مجوز مدیریت اعضای سرویس مدیران را ندارید.');
    $serviceId = (int) ($input['service_id'] ?? 0);
    $userId = (int) ($input['user_id'] ?? 0);
    $homeGeoRef = strtolower(trim((string) ($input['home_geo_ref'] ?? '')));
    if ($homeGeoRef === '' && function_exists('fleet_geo_configured') && !fleet_geo_configured()) {
        $homeGeoRef = fleet_uuid();
    }
    $rawValidFrom = trim((string) ($input['valid_from'] ?? ''));
    $rawValidUntil = trim((string) ($input['valid_until'] ?? ''));
    $validFrom = fleet_date_input($rawValidFrom) ?? '';
    $validUntil = $rawValidUntil !== '' ? (fleet_date_input($rawValidUntil) ?? 'INVALID') : '';
    $sequence = max(1, min(999, (int) ($input['pickup_sequence'] ?? 1)));
    if ($serviceId <= 0 || $userId <= 0 || !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[1-5][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $homeGeoRef)
        || !fleet_is_valid_date($validFrom)
        || ($validUntil !== '' && (!fleet_is_valid_date($validUntil) || $validUntil < $validFrom))) {
        throw new RuntimeException('کاربر، شناسه مکانی منزل یا بازه اعتبار عضویت معتبر نیست.');
    }
    $pdo = db();
    $userQuery = $pdo->prepare('SELECT full_name FROM users WHERE id = ? AND is_active = 1 LIMIT 1');
    $userQuery->execute([$userId]);
    $name = $userQuery->fetchColumn();
    if (!$name) throw new RuntimeException('کاربر انتخاب‌شده فعال نیست.');
    $pdo->beginTransaction();
    try {
        $serviceQuery = $pdo->prepare('SELECT id, service_period FROM fleet_executive_services WHERE id = ? AND is_active = 1 FOR UPDATE');
        $serviceQuery->execute([$serviceId]);
        $service = $serviceQuery->fetch(PDO::FETCH_ASSOC);
        if (!$service) throw new RuntimeException('سرویس انتخاب‌شده فعال نیست.');
        // In evening runs the organization pickup is stop 1; member home drop-offs
        // follow it. pickup_sequence remains the manager's order (1..N), while the
        // physical stop sequence is shifted by one.
        $stopSequence = $service['service_period'] === 'evening' ? $sequence + 1 : $sequence;
        if ($stopSequence > 999) throw new RuntimeException('ترتیب توقف منزل از محدوده مجاز خارج است؛ برای سرویس عصر حداکثر ۹۹۸ وارد کنید.');
        if ($service['service_period'] === 'morning') {
            $officeSeqQ = $pdo->prepare('SELECT MIN(sequence_no) FROM fleet_executive_service_stops WHERE service_id = ? AND member_id IS NULL AND is_active = 1 FOR UPDATE');
            $officeSeqQ->execute([$serviceId]);
            $officeSeq = $officeSeqQ->fetchColumn();
            if ($officeSeq !== false && $officeSeq !== null && $stopSequence >= (int) $officeSeq) {
                throw new RuntimeException('در سرویس صبح، ترتیب منزل مدیر باید پیش از توقف سازمانی (شماره ' . (int) $officeSeq . ') باشد.');
            }
        }
        $sequenceCheck = $pdo->prepare('SELECT id FROM fleet_executive_service_stops WHERE service_id = ? AND sequence_no = ? LIMIT 1 FOR UPDATE');
        $sequenceCheck->execute([$serviceId, $stopSequence]);
        if ($sequenceCheck->fetchColumn()) throw new RuntimeException('این شماره ترتیب قبلاً برای توقف دیگری استفاده شده است؛ ترتیب اعضا را اصلاح کنید.');
        $duplicate = $pdo->prepare('SELECT id FROM fleet_executive_service_members WHERE service_id = ? AND user_id = ? AND is_active = 1 AND (valid_until IS NULL OR valid_until >= ?) AND (? IS NULL OR valid_from <= ?) LIMIT 1 FOR UPDATE');
        $duplicate->execute([$serviceId, $userId, $validFrom, $validUntil !== '' ? $validUntil : null, $validUntil !== '' ? $validUntil : '9999-12-31']);
        if ($duplicate->fetchColumn()) throw new RuntimeException('این کاربر در بازه انتخاب‌شده از قبل عضو فعال همین سرویس است.');
        $insert = $pdo->prepare('INSERT INTO fleet_executive_service_members (service_id, user_id, member_name_snapshot, home_geo_ref, valid_from, valid_until, pickup_sequence, is_active, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?)');
        $insert->execute([$serviceId, $userId, mb_substr((string) $name, 0, 190, 'UTF-8'), $homeGeoRef, $validFrom, $validUntil !== '' ? $validUntil : null, $sequence, (int) $user['id']]);
        $id = (int) $pdo->lastInsertId();
        $homeStopType = $service['service_period'] === 'morning' ? 'pickup' : 'dropoff';
        $stopInsert = $pdo->prepare('INSERT INTO fleet_executive_service_stops (service_id, sequence_no, member_id, stop_type, geo_ref, is_active) VALUES (?, ?, ?, ?, ?, 1)');
        $stopInsert->execute([$serviceId, $stopSequence, $id, $homeStopType, $homeGeoRef]);
        fleet_audit($pdo, (int) $user['id'], 'executive_service_member', $id, 'executive_service_member_added', ['service_id' => $serviceId, 'user_id' => $userId, 'pickup_sequence' => $sequence, 'home_stop_type' => $homeStopType]);
        $pdo->commit();
        return $id;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_add_executive_stop(array $user, array $input): int
{
    if (!user_can($user, 'fleet.executive_service.manage')) throw new RuntimeException('مجوز مدیریت توقف‌های سرویس مدیران را ندارید.');
    $serviceId = (int) ($input['service_id'] ?? 0);
    $sequence = max(1, min(999, (int) ($input['sequence_no'] ?? 0)));
    $memberId = (int) ($input['member_id'] ?? 0) ?: null;
    $stopType = (string) ($input['stop_type'] ?? '');
    $geoRef = strtolower(trim((string) ($input['geo_ref'] ?? '')));
    if ($serviceId <= 0 || !in_array($stopType, ['pickup', 'dropoff'], true)
        || !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[1-5][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $geoRef)) {
        throw new RuntimeException('سرویس، نوع توقف یا شناسه مکانی معتبر نیست.');
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        // Serialize stop edits with member additions and daily-run snapshots.
        $service = $pdo->prepare('SELECT id, service_period FROM fleet_executive_services WHERE id = ? AND is_active = 1 FOR UPDATE');
        $service->execute([$serviceId]);
        $serviceRow = $service->fetch(PDO::FETCH_ASSOC);
        if (!$serviceRow) throw new RuntimeException('سرویس فعال پیدا نشد.');
        if ($memberId !== null) {
            $member = $pdo->prepare('SELECT id, home_geo_ref, pickup_sequence FROM fleet_executive_service_members WHERE id = ? AND service_id = ? AND is_active = 1 LIMIT 1 FOR UPDATE');
            $member->execute([$memberId, $serviceId]);
            $memberRow = $member->fetch(PDO::FETCH_ASSOC);
            $expectedHomeType = $serviceRow['service_period'] === 'morning' ? 'pickup' : 'dropoff';
            $expectedSequence = (int) ($memberRow['pickup_sequence'] ?? 0) + ($serviceRow['service_period'] === 'evening' ? 1 : 0);
            if (!$memberRow || (string) $memberRow['home_geo_ref'] !== $geoRef || $stopType !== $expectedHomeType || $sequence !== $expectedSequence) {
                throw new RuntimeException('توقف عضو باید با منزل، جهت سرویس و ترتیب ثبت‌شده همان عضو مطابقت داشته باشد؛ توقف منزل هنگام افزودن عضو خودکار ایجاد می‌شود.');
            }
        } else {
            $expectedOfficeType = $serviceRow['service_period'] === 'morning' ? 'dropoff' : 'pickup';
            if ($stopType !== $expectedOfficeType) throw new RuntimeException('نوع توقف سازمانی با جهت سرویس صبح/عصر سازگار نیست.');
            $place = $pdo->prepare('SELECT id FROM fleet_destinations WHERE geo_ref = ? AND is_active = 1 LIMIT 1');
            $place->execute([$geoRef]);
            if (!$place->fetchColumn()) throw new RuntimeException('توقف سازمانی باید به یک نقطه مکانی فعال در فهرست مقصدها متصل باشد.');
            $officeCount = $pdo->prepare('SELECT COUNT(*) FROM fleet_executive_service_stops WHERE service_id = ? AND member_id IS NULL AND is_active = 1');
            $officeCount->execute([$serviceId]);
            if ((int) $officeCount->fetchColumn() > 0) throw new RuntimeException('برای هر سرویس فقط یک توقف سازمانی فعال مجاز است.');
            $memberBounds = $pdo->prepare('SELECT COALESCE(MIN(sequence_no), 0), COALESCE(MAX(sequence_no), 0) FROM fleet_executive_service_stops WHERE service_id = ? AND member_id IS NOT NULL AND is_active = 1');
            $memberBounds->execute([$serviceId]);
            [$minMemberSequence, $maxMemberSequence] = $memberBounds->fetch(PDO::FETCH_NUM);
            if ($serviceRow['service_period'] === 'evening' && ($sequence !== 1 || ((int) $minMemberSequence > 0 && (int) $minMemberSequence <= 1))) {
                throw new RuntimeException('توقف سازمان در سرویس عصر باید توقف شماره ۱ و پیش از منزل مدیران باشد.');
            }
            if ($serviceRow['service_period'] === 'morning' && $sequence <= (int) $maxMemberSequence) {
                throw new RuntimeException('توقف سازمان در سرویس صبح باید پس از تمام توقف‌های منزل مدیران قرار گیرد.');
            }
        }
        $sequenceCheck = $pdo->prepare('SELECT id FROM fleet_executive_service_stops WHERE service_id = ? AND sequence_no = ? LIMIT 1 FOR UPDATE');
        $sequenceCheck->execute([$serviceId, $sequence]);
        if ($sequenceCheck->fetchColumn()) throw new RuntimeException('این شماره ترتیب قبلاً برای توقف دیگری استفاده شده است.');
        $insert = $pdo->prepare('INSERT INTO fleet_executive_service_stops (service_id, sequence_no, member_id, stop_type, geo_ref, is_active) VALUES (?, ?, ?, ?, ?, 1)');
        $insert->execute([$serviceId, $sequence, $memberId, $stopType, $geoRef]);
        $id = (int) $pdo->lastInsertId();
        fleet_audit($pdo, (int) $user['id'], 'executive_service_stop', $id, 'executive_service_stop_added', ['service_id' => $serviceId, 'sequence_no' => $sequence, 'stop_type' => $stopType]);
        $pdo->commit();
        return $id;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_create_executive_run(array $user, array $input): int
{
    if (!user_can($user, 'fleet.executive_service.manage')) throw new RuntimeException('مجوز برنامه‌ریزی سرویس مدیران را ندارید.');
    $serviceId = (int) ($input['service_id'] ?? 0);
    $driverId = (int) ($input['driver_id'] ?? 0);
    $vehicleId = (int) ($input['vehicle_id'] ?? 0);
    $serviceDate = fleet_date_input((string) ($input['service_date'] ?? '')) ?? '';
    $runNo = max(1, min(999, (int) ($input['run_no'] ?? 1)));
    if ($serviceId <= 0 || $driverId <= 0 || $vehicleId <= 0 || !fleet_is_valid_date($serviceDate)) throw new RuntimeException('سرویس، تاریخ، راننده یا خودرو معتبر نیست.');
    $start = fleet_datetime((string) ($input['planned_start'] ?? ''), 'شروع سرویس');
    $end = fleet_datetime((string) ($input['planned_end'] ?? ''), 'پایان سرویس');
    if ($end <= $start || substr($start, 0, 10) !== $serviceDate || substr($end, 0, 10) !== $serviceDate || $start <= fleet_now()) throw new RuntimeException('بازه اجرای سرویس باید در همان تاریخ و در آینده باشد.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $serviceQ = $pdo->prepare('SELECT id, service_period, target_time, window_before_minutes, window_after_minutes FROM fleet_executive_services WHERE id = ? AND is_active = 1 FOR UPDATE');
        $serviceQ->execute([$serviceId]);
        $service = $serviceQ->fetch(PDO::FETCH_ASSOC);
        if (!$service) throw new RuntimeException('سرویس انتخاب‌شده فعال نیست.');
        $targetTimestamp = strtotime($serviceDate . ' ' . (string) $service['target_time']);
        $anchorTimestamp = $service['service_period'] === 'morning' ? strtotime($end) : strtotime($start);
        $earliestTarget = $targetTimestamp - ((int) $service['window_before_minutes'] * 60);
        $latestTarget = $targetTimestamp + ((int) $service['window_after_minutes'] * 60);
        if ($anchorTimestamp < $earliestTarget || $anchorTimestamp > $latestTarget) throw new RuntimeException('زمان اجرای سرویس با بازه هدف تعریف‌شده برای سرویس سازگار نیست.');
        $stopsQ = $pdo->prepare('SELECT s.id, s.sequence_no, s.member_id, s.stop_type, s.geo_ref, m.member_name_snapshot, m.home_geo_ref, m.pickup_sequence, m.is_active AS member_active, m.valid_from, m.valid_until FROM fleet_executive_service_stops s LEFT JOIN fleet_executive_service_members m ON m.id = s.member_id WHERE s.service_id = ? AND s.is_active = 1 ORDER BY s.sequence_no');
        $stopsQ->execute([$serviceId]);
        $stops = $stopsQ->fetchAll(PDO::FETCH_ASSOC);
        if (!$stops) throw new RuntimeException('پیش از برنامه‌ریزی اجرا، حداقل یک توقف فعال برای سرویس تعریف کنید.');
        $homeStopType = $service['service_period'] === 'morning' ? 'pickup' : 'dropoff';
        $expectedOfficeType = $service['service_period'] === 'morning' ? 'dropoff' : 'pickup';
        $officeStops = [];
        $seenMembers = [];
        foreach ($stops as $index => $stop) {
            if ((int) $stop['sequence_no'] !== $index + 1) {
                throw new RuntimeException('شماره توقف‌های سرویس باید پیوسته و بدون فاصله باشد؛ ترتیب را اصلاح کنید.');
            }
            if ($stop['member_id'] !== null) {
                $memberIdInStop = (int) $stop['member_id'];
                if (isset($seenMembers[$memberIdInStop])) throw new RuntimeException('برای یک عضو بیش از یک توقف فعال تعریف شده است.');
                $seenMembers[$memberIdInStop] = true;
                $expectedMemberSequence = (int) ($stop['pickup_sequence'] ?? $stop['sequence_no']) + ($service['service_period'] === 'evening' ? 1 : 0);
                if ((int) ($stop['member_active'] ?? 0) !== 1 || (string) $stop['valid_from'] > $serviceDate || (!empty($stop['valid_until']) && (string) $stop['valid_until'] < $serviceDate)) {
                    throw new RuntimeException('یکی از اعضای متصل به توقف در تاریخ اجرای سرویس معتبر نیست.');
                }
                if ($stop['stop_type'] !== $homeStopType || (string) $stop['geo_ref'] !== (string) $stop['home_geo_ref'] || (int) $stop['sequence_no'] !== $expectedMemberSequence) {
                    throw new RuntimeException('نوع، ترتیب یا شناسه مکانی توقف منزل با اطلاعات عضو سرویس مطابقت ندارد.');
                }
            } else {
                $officeStops[] = $stop;
                if ($stop['stop_type'] !== $expectedOfficeType) throw new RuntimeException('نوع توقف سازمانی با جهت سرویس صبح/عصر سازگار نیست.');
                $place = $pdo->prepare('SELECT id FROM fleet_destinations WHERE geo_ref = ? AND is_active = 1 LIMIT 1');
                $place->execute([(string) $stop['geo_ref']]);
                if (!$place->fetchColumn()) throw new RuntimeException('توقف سازمانی اجرای سرویس دیگر در فهرست نقاط مکانی فعال نیست.');
            }
        }
        if (count($officeStops) !== 1) throw new RuntimeException('هر اجرای سرویس باید دقیقاً یک توقف سازمانی داشته باشد.');
        $officeStop = $officeStops[0];
        $expectedOfficeSequence = $service['service_period'] === 'morning' ? count($stops) : 1;
        if ((int) $officeStop['sequence_no'] !== $expectedOfficeSequence) {
            throw new RuntimeException('توقف سازمانی باید در انتهای سرویس صبحگاهی یا ابتدای سرویس عصرگاهی قرار گیرد.');
        }
        $driverQ = $pdo->prepare('SELECT d.default_vehicle_id, d.is_active, u.is_active AS user_active FROM fleet_drivers d JOIN users u ON u.id = d.user_id WHERE d.id = ? FOR UPDATE');
        $driverQ->execute([$driverId]);
        $driver = $driverQ->fetch(PDO::FETCH_ASSOC);
        if (!$driver || (int) $driver['is_active'] !== 1 || (int) $driver['user_active'] !== 1 || (int) $driver['default_vehicle_id'] !== $vehicleId) throw new RuntimeException('راننده و خودروی انتخاب‌شده با خودروی ثابت راننده سازگار نیستند.');
        $vehicleQ = $pdo->prepare("SELECT is_active, status, operational_capacity FROM fleet_vehicles WHERE id = ? FOR UPDATE");
        $vehicleQ->execute([$vehicleId]);
        $vehicle = $vehicleQ->fetch(PDO::FETCH_ASSOC);
        if (!$vehicle || (int) $vehicle['is_active'] !== 1 || $vehicle['status'] !== 'active') throw new RuntimeException('خودرو فعال و آماده نیست.');
        $memberIds = array_values(array_unique(array_filter(array_map(static fn(array $stop): int => (int) ($stop['member_id'] ?? 0), $stops))));
        if (count($memberIds) > (int) $vehicle['operational_capacity']) throw new RuntimeException('ظرفیت عملیاتی خودرو برای تعداد مدیران این سرویس کافی نیست.');
        if ($serviceDate === date('Y-m-d')) {
            $presence = $pdo->prepare('SELECT status FROM fleet_driver_presence WHERE driver_id = ? AND work_date = CURRENT_DATE() FOR UPDATE');
            $presence->execute([$driverId]);
            if ($presence->fetchColumn() !== 'present') throw new RuntimeException('برای سرویس امروز، حضور راننده باید ثبت شده باشد.');
        }
        foreach ([['fleet_driver_reservations', 'driver_id', $driverId], ['fleet_vehicle_reservations', 'vehicle_id', $vehicleId]] as [$table, $column, $id]) {
            $check = $pdo->prepare("SELECT id FROM $table WHERE $column = ? AND status IN ('active','confirmed') AND starts_at < ? AND ends_at > ? LIMIT 1 FOR UPDATE");
            $check->execute([$id, $end, $start]);
            if ($check->fetchColumn()) throw new RuntimeException('راننده یا خودرو در این بازه رزرو متعارض دارد.');
        }
        $driverReservation = $pdo->prepare("INSERT INTO fleet_driver_reservations (driver_id, starts_at, ends_at, reservation_type, status, source_type, note, created_by) VALUES (?, ?, ?, 'executive_service', 'active', 'executive_run', ?, ?)");
        $driverReservation->execute([$driverId, $start, $end, 'سرویس مدیران ' . $serviceDate, (int) $user['id']]);
        $driverReservationId = (int) $pdo->lastInsertId();
        $vehicleReservation = $pdo->prepare("INSERT INTO fleet_vehicle_reservations (vehicle_id, starts_at, ends_at, reservation_type, status, source_type, note, created_by) VALUES (?, ?, ?, 'executive_service', 'active', 'executive_run', ?, ?)");
        $vehicleReservation->execute([$vehicleId, $start, $end, 'سرویس مدیران ' . $serviceDate, (int) $user['id']]);
        $vehicleReservationId = (int) $pdo->lastInsertId();
        $run = $pdo->prepare("INSERT INTO fleet_executive_service_runs (service_id, service_date, run_no, driver_id, vehicle_id, driver_reservation_id, vehicle_reservation_id, status, planned_start, planned_end, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, 'planned', ?, ?, ?)");
        $run->execute([$serviceId, $serviceDate, $runNo, $driverId, $vehicleId, $driverReservationId, $vehicleReservationId, $start, $end, (int) $user['id']]);
        $runId = (int) $pdo->lastInsertId();
        $pdo->prepare('UPDATE fleet_driver_reservations SET source_id = ? WHERE id = ?')->execute([$runId, $driverReservationId]);
        $pdo->prepare('UPDATE fleet_vehicle_reservations SET source_id = ? WHERE id = ?')->execute([$runId, $vehicleReservationId]);
        $snapshot = ['service_id' => $serviceId, 'service_period' => $service['service_period'], 'service_date' => $serviceDate, 'run_no' => $runNo, 'stops' => $stops];
        $event = $pdo->prepare("INSERT INTO fleet_executive_run_events (run_id, service_stop_id, event_code, event_at, actor_user_id, reason, metadata_json) VALUES (?, NULL, 'plan_snapshot', NOW(), ?, 'Snapshot برنامه سرویس هنگام ایجاد اجرا', ?)");
        $event->execute([$runId, (int) $user['id'], json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
        fleet_audit($pdo, (int) $user['id'], 'executive_run', $runId, 'executive_run_created', ['service_id' => $serviceId, 'driver_id' => $driverId, 'vehicle_id' => $vehicleId, 'service_date' => $serviceDate, 'run_no' => $runNo]);
        $pdo->commit();
        return $runId;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_driver_start_executive_run(array $user, int $runId): void
{
    $driverId = fleet_current_driver_id($user);
    if ($driverId <= 0) throw new RuntimeException('حساب شما به‌عنوان راننده فعال ناوگان ثبت نشده است.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT * FROM fleet_executive_service_runs WHERE id = ? AND driver_id = ? FOR UPDATE');
        $q->execute([$runId, $driverId]);
        $run = $q->fetch(PDO::FETCH_ASSOC);
        if (!$run || $run['status'] !== 'planned') throw new RuntimeException('اجرای سرویس برای شروع در دسترس نیست.');
        $now = fleet_now();
        if (strtotime($now) < strtotime((string) $run['planned_start']) - 1800 || strtotime($now) >= strtotime((string) $run['planned_end'])) throw new RuntimeException('زمان فعلی خارج از بازه شروع سرویس است.');
        if ((string) $run['service_date'] === date('Y-m-d')) {
            $presence = $pdo->prepare('SELECT status FROM fleet_driver_presence WHERE driver_id = ? AND work_date = CURRENT_DATE() FOR UPDATE');
            $presence->execute([$driverId]);
            if ($presence->fetchColumn() !== 'present') throw new RuntimeException('برای شروع سرویس امروز باید حضور شما ثبت شده باشد.');
        }
        $pdo->prepare("UPDATE fleet_executive_service_runs SET status = 'in_progress', actual_start = NOW() WHERE id = ?")->execute([$runId]);
        $pdo->prepare('UPDATE fleet_driver_status_events SET ended_at = NOW() WHERE driver_id = ? AND ended_at IS NULL')->execute([$driverId]);
        $status = $pdo->prepare("INSERT INTO fleet_driver_status_events (driver_id, status, started_at, source_type, source_id, reason, actor_user_id) VALUES (?, 'executive_service', NOW(), 'executive_run', ?, 'شروع سرویس مدیران', ?)");
        $status->execute([$driverId, $runId, (int) $user['id']]);
        $event = $pdo->prepare("INSERT INTO fleet_executive_run_events (run_id, event_code, event_at, actor_user_id, reason) VALUES (?, 'run_started', NOW(), ?, 'راننده شروع سرویس را ثبت کرد')");
        $event->execute([$runId, (int) $user['id']]);
        fleet_audit($pdo, (int) $user['id'], 'executive_run', $runId, 'executive_run_started', ['driver_id' => $driverId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_driver_complete_executive_stop(array $user, int $runId, int $stopId): void
{
    $driverId = fleet_current_driver_id($user);
    if ($driverId <= 0) throw new RuntimeException('حساب شما به‌عنوان راننده فعال ناوگان ثبت نشده است.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $runQ = $pdo->prepare('SELECT * FROM fleet_executive_service_runs WHERE id = ? AND driver_id = ? FOR UPDATE');
        $runQ->execute([$runId, $driverId]);
        $run = $runQ->fetch(PDO::FETCH_ASSOC);
        if (!$run || $run['status'] !== 'in_progress') throw new RuntimeException('ثبت توقف فقط هنگام اجرای سرویس ممکن است.');
        $snapshotQ = $pdo->prepare("SELECT metadata_json FROM fleet_executive_run_events WHERE run_id = ? AND event_code = 'plan_snapshot' ORDER BY id ASC LIMIT 1");
        $snapshotQ->execute([$runId]);
        $snapshot = json_decode((string) $snapshotQ->fetchColumn(), true) ?: [];
        $snapshotStops = is_array($snapshot['stops'] ?? null) ? $snapshot['stops'] : [];
        $snapshotStops = array_values(array_filter($snapshotStops, 'is_array'));
        usort($snapshotStops, static fn(array $a, array $b): int => ((int) ($a['sequence_no'] ?? 0)) <=> ((int) ($b['sequence_no'] ?? 0)));
        $selectedStop = null;
        $nextStop = null;
        foreach ($snapshotStops as $snapshotStop) {
            $snapshotStopId = (int) ($snapshotStop['id'] ?? 0);
            if ($snapshotStopId <= 0) throw new RuntimeException('Snapshot شامل شناسه توقف نامعتبر است.');
            $exists = $pdo->prepare("SELECT COUNT(*) FROM fleet_executive_run_events WHERE run_id = ? AND service_stop_id = ? AND event_code IN ('stop_completed','stop_skipped')");
            $exists->execute([$runId, $snapshotStopId]);
            if ((int) $exists->fetchColumn() === 0) {
                $nextStop = $snapshotStop;
                break;
            }
        }
        foreach ($snapshotStops as $snapshotStop) {
            if ((int) ($snapshotStop['id'] ?? 0) === $stopId) {
                $selectedStop = $snapshotStop;
                break;
            }
        }
        if (!$selectedStop) throw new RuntimeException('این توقف در Snapshot اجرای فعلی وجود ندارد.');
        if (!$nextStop || (int) ($nextStop['id'] ?? 0) !== $stopId) {
            throw new RuntimeException('توقف‌ها باید به‌ترتیب برنامه ثبت شوند؛ ابتدا توقف بعدی مسیر را تکمیل کنید.');
        }
        $stopSequence = (int) ($selectedStop['sequence_no'] ?? 0);
        $stopType = (string) ($selectedStop['stop_type'] ?? '');
        if ($stopSequence <= 0 || !in_array($stopType, ['pickup', 'dropoff'], true)) {
            throw new RuntimeException('اطلاعات توقف در Snapshot معتبر نیست.');
        }
        $event = $pdo->prepare("INSERT INTO fleet_executive_run_events (run_id, service_stop_id, event_code, event_at, actor_user_id, reason, metadata_json) VALUES (?, ?, 'stop_completed', NOW(), ?, ?, ?)");
        $event->execute([$runId, $stopId, (int) $user['id'], 'توقف توسط راننده تکمیل شد', json_encode(['sequence_no' => $stopSequence, 'stop_type' => $stopType], JSON_UNESCAPED_UNICODE)]);
        fleet_audit($pdo, (int) $user['id'], 'executive_run', $runId, 'executive_stop_completed', ['service_stop_id' => $stopId, 'sequence_no' => $stopSequence]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_driver_complete_executive_run(array $user, int $runId): void
{
    $driverId = fleet_current_driver_id($user);
    if ($driverId <= 0) throw new RuntimeException('حساب شما به‌عنوان راننده فعال ناوگان ثبت نشده است.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT * FROM fleet_executive_service_runs WHERE id = ? AND driver_id = ? FOR UPDATE');
        $q->execute([$runId, $driverId]);
        $run = $q->fetch(PDO::FETCH_ASSOC);
        if (!$run || $run['status'] !== 'in_progress') throw new RuntimeException('اجرای سرویس در وضعیت قابل خاتمه نیست.');
        $snapshotQ = $pdo->prepare("SELECT metadata_json FROM fleet_executive_run_events WHERE run_id = ? AND event_code = 'plan_snapshot' ORDER BY id ASC LIMIT 1");
        $snapshotQ->execute([$runId]);
        $snapshot = json_decode((string) $snapshotQ->fetchColumn(), true) ?: [];
        $snapshotStops = is_array($snapshot['stops'] ?? null) ? $snapshot['stops'] : [];
        if (!$snapshotStops) throw new RuntimeException('Snapshot توقف‌های اجرای سرویس موجود نیست.');
        $completedQ = $pdo->prepare("SELECT COUNT(*) FROM fleet_executive_run_events WHERE run_id = ? AND service_stop_id = ? AND event_code IN ('stop_completed','stop_skipped')");
        foreach ($snapshotStops as $snapshotStop) {
            $snapshotStopId = (int) ($snapshotStop['id'] ?? 0);
            if ($snapshotStopId <= 0) throw new RuntimeException('شناسه یکی از توقف‌های Snapshot معتبر نیست.');
            $completedQ->execute([$runId, $snapshotStopId]);
            if ((int) $completedQ->fetchColumn() === 0) throw new RuntimeException('تا ثبت تکمیل یا غیبت/رد همه توقف‌های Snapshot، پایان اجرا مجاز نیست.');
        }
        $pdo->prepare("UPDATE fleet_executive_service_runs SET status = 'completed', actual_end = NOW() WHERE id = ?")->execute([$runId]);
        $pdo->prepare("UPDATE fleet_driver_reservations SET status = 'completed' WHERE id = ?")->execute([(int) $run['driver_reservation_id']]);
        $pdo->prepare("UPDATE fleet_vehicle_reservations SET status = 'completed' WHERE id = ?")->execute([(int) $run['vehicle_reservation_id']]);
        $pdo->prepare('UPDATE fleet_driver_status_events SET ended_at = NOW() WHERE driver_id = ? AND ended_at IS NULL')->execute([$driverId]);
        $status = $pdo->prepare("INSERT INTO fleet_driver_status_events (driver_id, status, started_at, source_type, source_id, reason, actor_user_id) VALUES (?, 'available', NOW(), 'executive_run', ?, 'پایان سرویس مدیران', ?)");
        $status->execute([$driverId, $runId, (int) $user['id']]);
        $event = $pdo->prepare("INSERT INTO fleet_executive_run_events (run_id, event_code, event_at, actor_user_id, reason) VALUES (?, 'run_completed', NOW(), ?, 'راننده پایان سرویس را ثبت کرد')");
        $event->execute([$runId, (int) $user['id']]);
        fleet_audit($pdo, (int) $user['id'], 'executive_run', $runId, 'executive_run_completed', ['driver_id' => $driverId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}


function fleet_save_priority_rule(array $user, array $input): int
{
    if (!user_can($user, 'fleet.settings.manage')) throw new RuntimeException('مجوز تنظیم اولویت ناوگان را ندارید.');
    $orgWeight = max(1, min(100000, (int) ($input['organization_weight'] ?? 1000)));
    $urgencyWeight = max(1, min(10000, (int) ($input['urgency_weight'] ?? 100)));
    if ($orgWeight < 3 * $urgencyWeight) throw new RuntimeException('وزن جایگاه سازمانی باید دست‌کم سه برابر وزن فوریت باشد تا فوریت نتواند اولویت سازمانی را جابه‌جا کند.');
    $rawRanks = $input['org_unit_rank'] ?? [];
    if (!is_array($rawRanks)) throw new RuntimeException('فهرست رتبه واحدهای سازمانی معتبر نیست.');
    $ranks = [];
    foreach ($rawRanks as $orgId => $rank) {
        $orgId = (int) $orgId;
        $rank = (int) $rank;
        if ($orgId > 0 && $rank >= 1 && $rank <= 9999) $ranks[(string) $orgId] = $rank;
    }
    $pdo = db();
    $orgs = $pdo->query('SELECT id FROM org_units WHERE is_active = 1')->fetchAll(PDO::FETCH_COLUMN);
    $allowedOrgIds = array_fill_keys(array_map(static fn($id): string => (string) (int) $id, $orgs), true);
    foreach ($ranks as $orgId => $rank) {
        if (!isset($allowedOrgIds[(string) $orgId])) throw new RuntimeException('رتبه برای واحد سازمانی نامعتبر ارسال شده است.');
    }
    foreach ($orgs as $orgId) {
        if (!isset($ranks[(string) (int) $orgId])) throw new RuntimeException('برای تمام واحدهای سازمانی فعال باید رتبه تعیین شود.');
    }
    $pdo->beginTransaction();
    try {
        $lastVersion = $pdo->query('SELECT rule_version FROM fleet_priority_rules ORDER BY rule_version DESC LIMIT 1 FOR UPDATE')->fetchColumn();
        $version = (int) ($lastVersion ?: 0) + 1;
        $pdo->exec('UPDATE fleet_priority_rules SET is_active = 0, effective_until = NOW() WHERE is_active = 1');
        $config = json_encode(['org_unit_rank' => $ranks, 'rank_direction' => 'lower_is_higher'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $insert = $pdo->prepare('INSERT INTO fleet_priority_rules (rule_version, title, is_active, organization_weight, urgency_weight, effective_from, effective_until, config_json, created_by) VALUES (?, ?, 1, ?, ?, NOW(), NULL, ?, ?)');
        $insert->execute([$version, mb_substr(trim((string) ($input['title'] ?? 'اولویت سازمانی ناوگان')), 0, 190, 'UTF-8'), $orgWeight, $urgencyWeight, $config, (int) $user['id']]);
        $id = (int) $pdo->lastInsertId();
        fleet_audit($pdo, (int) $user['id'], 'priority_rule', $id, 'fleet_priority_rule_activated', ['version' => $version, 'organization_weight' => $orgWeight, 'urgency_weight' => $urgencyWeight, 'org_unit_count' => count($ranks)]);
        $pdo->commit();
        return $version;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/* =========================================================================
 * Phase 2 operational CRUD, exceptions, manual reservations, transfers,
 * executive absence/driver-swap, settings & audit queries
 * ========================================================================= */

function fleet_request_detail(array $user, int $requestId): ?array
{
    if ($requestId <= 0) return null;
    $pdo = db();
    $q = $pdo->prepare('SELECT * FROM fleet_requests WHERE id = ? LIMIT 1');
    $q->execute([$requestId]);
    $req = $q->fetch(PDO::FETCH_ASSOC);
    if (!$req) return null;
    $isOwner = (int) $req['requester_user_id'] === (int) ($user['id'] ?? 0);
    if (!$isOwner && !user_can_any($user, ['fleet.request.view_all', 'fleet.request.manage', 'fleet.dispatch.view', 'fleet.audit.view'])) {
        throw new RuntimeException('مجوز مشاهده جزئیات این درخواست را ندارید.');
    }
    $stops = $pdo->prepare('SELECT id, sequence_no, stop_type, geo_ref, target_at, notes FROM fleet_request_stops WHERE request_id = ? ORDER BY sequence_no ASC');
    $stops->execute([$requestId]);
    $passengers = $pdo->prepare('SELECT id, full_name_snapshot, passenger_kind, status, pickup_stop_id, dropoff_stop_id FROM fleet_request_passengers WHERE request_id = ? ORDER BY id ASC');
    $passengers->execute([$requestId]);
    $events = $pdo->prepare('SELECT e.*, u.full_name AS actor_name FROM fleet_request_events e LEFT JOIN users u ON u.id = e.actor_user_id WHERE e.request_id = ? ORDER BY e.id DESC LIMIT 100');
    $events->execute([$requestId]);
    $missions = $pdo->prepare(
        "SELECT m.id, m.mission_no, m.status AS mission_status, mr.status AS link_status, m.planned_start, m.planned_end,
                a.id AS assignment_id, a.status AS assignment_status, u.full_name AS driver_name, v.vehicle_code, v.plate_number
         FROM fleet_mission_requests mr
         JOIN fleet_missions m ON m.id = mr.mission_id
         LEFT JOIN fleet_mission_legs l ON l.mission_id = m.id
         LEFT JOIN fleet_assignments a ON a.mission_leg_id = l.id
         LEFT JOIN fleet_drivers d ON d.id = a.driver_id
         LEFT JOIN users u ON u.id = d.user_id
         LEFT JOIN fleet_vehicles v ON v.id = a.vehicle_id
         WHERE mr.request_id = ?
         ORDER BY m.id DESC, l.sequence_no ASC, a.id ASC"
    );
    $missions->execute([$requestId]);
    return [
        'request' => $req,
        'stops' => $stops->fetchAll(PDO::FETCH_ASSOC),
        'passengers' => $passengers->fetchAll(PDO::FETCH_ASSOC),
        'events' => $events->fetchAll(PDO::FETCH_ASSOC),
        'missions' => $missions->fetchAll(PDO::FETCH_ASSOC),
    ];
}

function fleet_update_request(array $user, int $requestId, array $input): void
{
    if ($requestId <= 0) throw new RuntimeException('شناسه درخواست معتبر نیست.');
    $requiredAt = fleet_datetime((string) ($input['required_at'] ?? ''), 'زمان موردنیاز');
    $returnRequired = !empty($input['return_required']) ? 1 : 0;
    $returnAt = $returnRequired ? fleet_datetime((string) ($input['return_at'] ?? ''), 'زمان بازگشت') : null;
    if ($returnAt !== null && $returnAt <= $requiredAt) throw new RuntimeException('زمان بازگشت باید بعد از زمان رفت باشد.');
    if ($requiredAt < fleet_now()) throw new RuntimeException('زمان موردنیاز نمی‌تواند در گذشته باشد.');
    $purpose = trim((string) ($input['purpose'] ?? ''));
    $origin = trim((string) ($input['origin'] ?? ''));
    $destination = trim((string) ($input['destination'] ?? ''));
    if ($purpose === '' || $origin === '' || $destination === '') throw new RuntimeException('علت سفر، مبدأ و مقصد الزامی هستند.');
    $originGeoRaw = strtolower(trim(fleet_normalize_digits((string) ($input['origin_geo_ref'] ?? ''))));
    $destGeoRaw = strtolower(trim(fleet_normalize_digits((string) ($input['destination_geo_ref'] ?? ''))));
    $originGeo = null;
    if ($originGeoRaw !== '') {
        if (!fleet_is_valid_uuid($originGeoRaw)) throw new RuntimeException('شناسهٔ مکان انتخاب‌شده برای مبدأ معتبر نیست.');
        $originGeo = $originGeoRaw;
    }
    $destGeo = null;
    if ($destGeoRaw !== '') {
        if (!fleet_is_valid_uuid($destGeoRaw)) throw new RuntimeException('شناسهٔ مکان انتخاب‌شده برای مقصد معتبر نیست.');
        $destGeo = $destGeoRaw;
    }
    $normOrigin = preg_replace('/\s+/u', ' ', mb_strtolower($origin, 'UTF-8')) ?? mb_strtolower($origin, 'UTF-8');
    $normDest = preg_replace('/\s+/u', ' ', mb_strtolower($destination, 'UTF-8')) ?? mb_strtolower($destination, 'UTF-8');
    if (($originGeo !== null && $destGeo !== null && $originGeo === $destGeo)
        || (($originGeo === null || $destGeo === null) && $normOrigin === $normDest)) {
        throw new RuntimeException('مبدأ و مقصد نمی‌توانند یکسان باشند.');
    }
    $passengerLines = preg_split('/\R/u', trim((string) ($input['passengers'] ?? ''))) ?: [];
    $passengerNames = [];
    foreach ($passengerLines as $line) {
        $line = trim($line);
        if ($line !== '') $passengerNames[] = mb_substr($line, 0, 190, 'UTF-8');
    }
    if (count($passengerNames) > 30) throw new RuntimeException('حداکثر ۳۰ مسافر در هر درخواست مجاز است.');
    if (!$passengerNames) $passengerNames[] = trim((string) ($user['full_name'] ?? $user['username'] ?? 'درخواست‌کننده'));
    $reason = mb_substr(trim((string) ($input['edit_reason'] ?? 'ویرایش درخواست پیش از تخصیص')), 0, 500, 'UTF-8');

    $waypointsExplicit = !empty($input['waypoints_submitted'])
        || array_key_exists('outbound_waypoints', $input)
        || array_key_exists('outbound_waypoint_texts', $input)
        || array_key_exists('return_waypoints', $input)
        || array_key_exists('return_waypoint_texts', $input);
    $originKey = $originGeo !== null ? ('geo:' . $originGeo) : ('txt:' . $normOrigin);
    $destKey = $destGeo !== null ? ('geo:' . $destGeo) : ('txt:' . $normDest);
    $outboundWaypoints = [];
    $returnWaypoints = [];
    $waypointTitles = [];
    $pdo = db();
    if ($waypointsExplicit) {
        $outboundWaypoints = fleet_parse_waypoints_input($input, 'outbound_waypoints', 'outbound_waypoint_texts');
        $returnWaypoints = $returnRequired ? fleet_parse_waypoints_input($input, 'return_waypoints', 'return_waypoint_texts') : [];
        $allWaypointGeos = [];
        foreach (array_merge($outboundWaypoints, $returnWaypoints) as $wp) {
            if ($wp['key'] === $originKey || $wp['key'] === $destKey) {
                throw new RuntimeException('توقف میانی نباید با مبدأ یا مقصد نهایی یکسان باشد.');
            }
            if ($wp['geo_ref'] !== null) $allWaypointGeos[] = $wp['geo_ref'];
        }
        $allWaypointGeos = array_values(array_unique($allWaypointGeos));
        // Keep labels of unchanged waypoint geo_refs already attached to this request so
        // editing other fields while fleet_geo is offline never drops an existing OSM waypoint.
        $existingWpLabels = [];
        if ($allWaypointGeos) {
            $exWpQ = $pdo->prepare("SELECT geo_ref, notes FROM fleet_request_stops WHERE request_id = ? AND stop_type = 'waypoint' AND geo_ref IS NOT NULL");
            $exWpQ->execute([$requestId]);
            foreach ($exWpQ->fetchAll(PDO::FETCH_ASSOC) as $exRow) {
                $eg = strtolower(trim((string) ($exRow['geo_ref'] ?? '')));
                if ($eg !== '') $existingWpLabels[$eg] = trim((string) ($exRow['notes'] ?? '')) ?: 'توقف میانی';
            }
            $geosToResolve = array_values(array_filter($allWaypointGeos, static fn(string $g): bool => !isset($existingWpLabels[$g])));
            // Resolve any newly added public OSM waypoint labels OUTSIDE the database transaction.
            $waypointTitles = $existingWpLabels + ($geosToResolve ? fleet_request_geo_labels($pdo, $geosToResolve) : []);
        }
    }

    $pdo->beginTransaction();
    try {
        $rq = $pdo->prepare('SELECT * FROM fleet_requests WHERE id = ? FOR UPDATE');
        $rq->execute([$requestId]);
        $existing = $rq->fetch(PDO::FETCH_ASSOC);
        if (!$existing) throw new RuntimeException('درخواست پیدا نشد.');
        $isOwner = (int) $existing['requester_user_id'] === (int) $user['id'];
        if (!($isOwner && user_can($user, 'fleet.request.create')) && !user_can($user, 'fleet.request.manage')) {
            throw new RuntimeException('مجوز ویرایش این درخواست را ندارید.');
        }
        if (!in_array((string) $existing['status'], ['submitted', 'approved'], true)) {
            throw new RuntimeException('فقط درخواست‌های ثبت‌شده یا تأییدشده (پیش از تخصیص) قابل ویرایش هستند.');
        }
        foreach (array_filter([$originGeo, $destGeo]) as $g) {
            $dc = $pdo->prepare('SELECT id FROM fleet_destinations WHERE geo_ref = ? AND is_active = 1 LIMIT 1');
            $dc->execute([$g]);
            if (!$dc->fetchColumn()) throw new RuntimeException('مکان انتخاب‌شده در فهرست مکان‌های سازمانی فعال نیست.');
        }
        if ($waypointsExplicit) {
            foreach (array_merge($outboundWaypoints, $returnWaypoints) as $wp) {
                if ($wp['geo_ref'] !== null && !isset($waypointTitles[$wp['geo_ref']])) {
                    throw new RuntimeException('یکی از توقف‌های میانی در فهرست مکان‌های فعال یا عمومی یافت نشد.');
                }
            }
        } else {
            // Preserve existing intermediate waypoints when the caller updates other fields without submitting waypoint inputs.
            $oldStopsQ = $pdo->prepare('SELECT sequence_no, stop_type, geo_ref, notes FROM fleet_request_stops WHERE request_id = ? ORDER BY sequence_no ASC');
            $oldStopsQ->execute([$requestId]);
            $inReturnLeg = false;
            foreach ($oldStopsQ->fetchAll(PDO::FETCH_ASSOC) as $os) {
                $stType = (string) $os['stop_type'];
                if ($stType === 'dropoff' && !$inReturnLeg) {
                    $inReturnLeg = true;
                    continue;
                }
                if ($stType !== 'waypoint') continue;
                if ($inReturnLeg && !$returnRequired) continue;
                $wpGeo = !empty($os['geo_ref']) ? strtolower(trim((string) $os['geo_ref'])) : null;
                $wpNote = trim((string) ($os['notes'] ?? ''));
                $wpKey = $wpGeo !== null
                    ? ('geo:' . $wpGeo)
                    : ('txt:' . (preg_replace('/\s+/u', ' ', mb_strtolower($wpNote, 'UTF-8')) ?? mb_strtolower($wpNote, 'UTF-8')));
                if ($wpKey === $originKey || $wpKey === $destKey) continue;
                $entry = ['geo_ref' => $wpGeo, 'label' => $wpNote !== '' ? mb_substr($wpNote, 0, 500, 'UTF-8') : null, 'key' => $wpKey];
                if ($inReturnLeg) {
                    if (count($returnWaypoints) < 3) $returnWaypoints[] = $entry;
                } else {
                    if (count($outboundWaypoints) < 3) $outboundWaypoints[] = $entry;
                }
            }
        }
        $requestedUrgency = (string) ($input['urgency'] ?? $existing['urgency']);
        $urgency = user_can($user, 'fleet.request.urgency_override') && in_array($requestedUrgency, ['normal', 'urgent', 'critical'], true)
            ? $requestedUrgency
            : (string) $existing['urgency'];
        $orgId = !empty($existing['org_unit_id']) ? (int) $existing['org_unit_id'] : null;
        [$priority, $ruleVersion] = $urgency !== (string) $existing['urgency']
            ? fleet_priority_snapshot($orgId, $urgency)
            : [(int) $existing['priority_snapshot'], (int) $existing['priority_rule_version']];

        $pdo->prepare('UPDATE fleet_requests SET urgency=?, priority_snapshot=?, priority_rule_version=?, required_at=?, return_required=?, return_at=?, purpose=?, passenger_count=? WHERE id=?')
            ->execute([$urgency, $priority, $ruleVersion, $requiredAt, $returnRequired, $returnAt, mb_substr($purpose, 0, 500, 'UTF-8'), count($passengerNames), $requestId]);

        $pdo->prepare('UPDATE fleet_request_passengers SET pickup_stop_id = NULL, dropoff_stop_id = NULL WHERE request_id = ?')->execute([$requestId]);
        $pdo->prepare('DELETE FROM fleet_request_stops WHERE request_id = ?')->execute([$requestId]);
        $pdo->prepare('DELETE FROM fleet_request_passengers WHERE request_id = ?')->execute([$requestId]);

        $sq = $pdo->prepare('INSERT INTO fleet_request_stops (request_id, sequence_no, stop_type, geo_ref, target_at, notes) VALUES (?, ?, ?, ?, ?, ?)');
        $seq = 1;
        $sq->execute([$requestId, $seq++, 'pickup', $originGeo, $requiredAt, mb_substr($origin, 0, 500, 'UTF-8')]);
        foreach ($outboundWaypoints as $wp) {
            $wpNote = $wp['label'] ?? ($wp['geo_ref'] !== null ? ($waypointTitles[$wp['geo_ref']] ?? 'توقف میانی') : 'توقف میانی');
            $sq->execute([$requestId, $seq++, 'waypoint', $wp['geo_ref'], null, mb_substr((string) $wpNote, 0, 500, 'UTF-8')]);
        }
        $sq->execute([$requestId, $seq++, 'dropoff', $destGeo, null, mb_substr($destination, 0, 500, 'UTF-8')]);
        if ($returnRequired) {
            $sq->execute([$requestId, $seq++, 'pickup', $destGeo, $returnAt, mb_substr($destination, 0, 500, 'UTF-8')]);
            foreach ($returnWaypoints as $wp) {
                $wpNote = $wp['label'] ?? ($wp['geo_ref'] !== null ? ($waypointTitles[$wp['geo_ref']] ?? 'توقف میانی برگشت') : 'توقف میانی برگشت');
                $sq->execute([$requestId, $seq++, 'waypoint', $wp['geo_ref'], null, mb_substr((string) $wpNote, 0, 500, 'UTF-8')]);
            }
            $sq->execute([$requestId, $seq++, 'dropoff', $originGeo, null, mb_substr($origin, 0, 500, 'UTF-8')]);
        }
        $pq = $pdo->prepare('INSERT INTO fleet_request_passengers (request_id, user_id, full_name_snapshot, passenger_kind, status) VALUES (?, ?, ?, ?, ?)');
        foreach ($passengerNames as $i => $name) {
            $pq->execute([$requestId, $i === 0 && $isOwner ? (int) $user['id'] : null, $name, 'employee', 'planned']);
        }

        // Reject any open planning proposals for this request since timing/stops/passengers may have changed.
        $propQ = $pdo->prepare("SELECT DISTINCT mission_id FROM fleet_mission_requests WHERE request_id = ? AND status = 'proposed' ORDER BY mission_id ASC");
        $propQ->execute([$requestId]);
        $editNow = fleet_now();
        $pendQ = $pdo->prepare("SELECT id, driver_id, vehicle_id FROM fleet_assignment_candidates WHERE mission_id = ? AND decision_status = 'pending' ORDER BY id ASC FOR UPDATE");
        $appIns = $pdo->prepare("INSERT INTO fleet_approvals (entity_type, entity_id, approval_type, decision, decided_by, decided_at, reason, metadata_json) VALUES ('candidate', ?, 'dispatch', 'rejected', ?, ?, 'درخواست ویرایش شد', ?)");
        foreach ($propQ->fetchAll(PDO::FETCH_COLUMN) as $mid) {
            $mid = (int) $mid;
            $pdo->prepare('SELECT id FROM fleet_missions WHERE id = ? FOR UPDATE')->execute([$mid]);
            $pendQ->execute([$mid]);
            $pendRows = $pendQ->fetchAll(PDO::FETCH_ASSOC);
            $pdo->prepare("UPDATE fleet_mission_requests SET status = 'rejected', detached_at = ?, decision_reason = 'درخواست ویرایش شد' WHERE mission_id = ? AND status = 'proposed'")->execute([$editNow, $mid]);
            $pdo->prepare("UPDATE fleet_mission_legs SET status = 'cancelled' WHERE mission_id = ? AND status = 'planned'")->execute([$mid]);
            $pdo->prepare("UPDATE fleet_missions SET status = 'cancelled' WHERE id = ? AND status = 'planning'")->execute([$mid]);
            if ($pendRows) {
                $pdo->prepare("UPDATE fleet_assignment_candidates SET decision_status = 'rejected', decided_by = ?, decided_at = ? WHERE mission_id = ? AND decision_status = 'pending'")->execute([(int) $user['id'], $editNow, $mid]);
                foreach ($pendRows as $pc) {
                    $appIns->execute([
                        (int) $pc['id'],
                        (int) $user['id'],
                        $editNow,
                        json_encode(['mission_id' => $mid, 'request_id' => $requestId, 'driver_id' => (int) $pc['driver_id'], 'vehicle_id' => (int) $pc['vehicle_id'], 'auto_rejected_on_edit' => true], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ]);
                }
            }
        }

        fleet_request_event($pdo, $requestId, (int) $user['id'], 'request_updated', (string) $existing['status'], (string) $existing['status'], $reason, [
            'outbound_waypoints' => count($outboundWaypoints),
            'return_waypoints' => count($returnWaypoints),
        ]);
        fleet_audit(
            $pdo,
            (int) $user['id'],
            'request',
            $requestId,
            'request_updated',
            [
                'required_at' => $requiredAt,
                'return_required' => $returnRequired,
                'return_at' => $returnAt,
                'urgency' => $urgency,
                'passenger_count' => count($passengerNames),
                'outbound_waypoints' => count($outboundWaypoints),
                'return_waypoints' => count($returnWaypoints),
            ],
            $reason,
            ['required_at' => $existing['required_at'], 'return_required' => (int) $existing['return_required'], 'return_at' => $existing['return_at'], 'urgency' => $existing['urgency'], 'passenger_count' => (int) $existing['passenger_count']]
        );
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw fleet_friendly_db_exception($e, 'ویرایش درخواست به‌دلیل خطای پایگاه‌داده انجام نشد.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_update_vehicle(array $user, int $vehicleId, array $input): void
{
    if (!user_can($user, 'fleet.vehicle.manage')) throw new RuntimeException('مجوز مدیریت خودروها را ندارید.');
    if ($vehicleId <= 0) throw new RuntimeException('خودرو معتبر نیست.');
    $plate = trim((string) ($input['plate_number'] ?? ''));
    $type = trim((string) ($input['vehicle_type'] ?? ''));
    $seat = (int) ($input['seat_capacity'] ?? 0);
    $operational = (int) ($input['operational_capacity'] ?? 0);
    if ($plate === '' || $type === '') throw new RuntimeException('پلاک و نوع خودرو الزامی است.');
    if ($seat < 1 || $seat > 60) throw new RuntimeException('ظرفیت صندلی باید بین ۱ تا ۶۰ باشد.');
    if ($operational < 1 || $operational > $seat) throw new RuntimeException('ظرفیت عملیاتی باید بین ۱ تا ظرفیت صندلی باشد.');
    $rawYear = trim((string) ($input['model_year'] ?? ''));
    $modelYear = null;
    if ($rawYear !== '') {
        if (!ctype_digit($rawYear) || (int) $rawYear < 1350 || (int) $rawYear > 2100) {
            throw new RuntimeException('سال ساخت خودرو معتبر نیست (۱۳۵۰ تا ۲۱۰۰).');
        }
        $modelYear = (int) $rawYear;
    }
    $plateKey = mb_strtoupper(preg_replace('/\s+/u', '', $plate) ?? $plate, 'UTF-8');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT * FROM fleet_vehicles WHERE id = ? FOR UPDATE');
        $q->execute([$vehicleId]);
        $before = $q->fetch(PDO::FETCH_ASSOC);
        if (!$before) throw new RuntimeException('خودرو پیدا نشد.');
        $dupPlate = $pdo->prepare('SELECT vehicle_code FROM fleet_vehicles WHERE plate_number_key = ? AND id <> ? LIMIT 1 FOR UPDATE');
        $dupPlate->execute([mb_substr($plateKey, 0, 40, 'UTF-8'), $vehicleId]);
        $dupPlateCode = $dupPlate->fetchColumn();
        if ($dupPlateCode !== false) {
            throw new RuntimeException('شماره پلاک «' . $plate . '» قبلاً برای خودروی ' . $dupPlateCode . ' ثبت شده است.');
        }
        if ($operational < (int) $before['operational_capacity']) {
            $maxPassQ = $pdo->prepare(
                "SELECT COALESCE(MAX(cnt), 0) FROM (
                    SELECT COUNT(*) AS cnt FROM fleet_assignments a
                    JOIN fleet_passenger_itinerary i ON i.mission_leg_id = a.mission_leg_id AND i.status IN ('planned','boarded')
                    WHERE a.vehicle_id = ? AND a.status IN ('approved','started')
                    GROUP BY a.id
                ) t"
            );
            $maxPassQ->execute([$vehicleId]);
            if ((int) $maxPassQ->fetchColumn() > $operational) {
                throw new RuntimeException('امکان کاهش ظرفیت عملیاتی کمتر از مسافران مأموریت‌های فعال/تأییدشده این خودرو وجود ندارد.');
            }
        }
        $pdo->prepare('UPDATE fleet_vehicles SET plate_number=?, plate_number_key=?, vehicle_type=?, make=?, model=?, model_year=?, seat_capacity=?, operational_capacity=?, notes=? WHERE id=?')
            ->execute([
                mb_substr($plate, 0, 40, 'UTF-8'),
                mb_substr($plateKey, 0, 40, 'UTF-8'),
                mb_substr($type, 0, 40, 'UTF-8'),
                mb_substr(trim((string) ($input['make'] ?? '')), 0, 100, 'UTF-8') ?: null,
                mb_substr(trim((string) ($input['model'] ?? '')), 0, 100, 'UTF-8') ?: null,
                $modelYear,
                $seat,
                $operational,
                mb_substr(trim((string) ($input['notes'] ?? '')), 0, 1000, 'UTF-8') ?: null,
                $vehicleId,
            ]);
        fleet_audit(
            $pdo,
            (int) $user['id'],
            'vehicle',
            $vehicleId,
            'vehicle_updated',
            ['plate_number' => $plate, 'vehicle_type' => $type, 'seat_capacity' => $seat, 'operational_capacity' => $operational, 'model_year' => $modelYear],
            mb_substr(trim((string) ($input['reason'] ?? '')), 0, 500, 'UTF-8'),
            ['plate_number' => $before['plate_number'], 'vehicle_type' => $before['vehicle_type'], 'seat_capacity' => (int) $before['seat_capacity'], 'operational_capacity' => (int) $before['operational_capacity'], 'model_year' => $before['model_year']]
        );
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw fleet_friendly_db_exception($e, 'ویرایش مشخصات خودرو به‌دلیل خطای پایگاه‌داده انجام نشد.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_deactivate_driver(array $user, int $driverId, string $reason): void
{
    if (!user_can($user, 'fleet.driver.manage')) throw new RuntimeException('مجوز مدیریت رانندگان را ندارید.');
    $reason = trim($reason);
    if ($driverId <= 0 || $reason === '') throw new RuntimeException('راننده و علت غیرفعال‌سازی الزامی است.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $dq = $pdo->prepare('SELECT * FROM fleet_drivers WHERE id = ? FOR UPDATE');
        $dq->execute([$driverId]);
        $driver = $dq->fetch(PDO::FETCH_ASSOC);
        if (!$driver || (int) $driver['is_active'] !== 1) throw new RuntimeException('راننده فعال پیدا نشد.');
        $resCheck = $pdo->prepare("SELECT id FROM fleet_driver_reservations WHERE driver_id = ? AND status IN ('active','confirmed') AND ends_at > NOW() LIMIT 1 FOR UPDATE");
        $resCheck->execute([$driverId]);
        if ($resCheck->fetchColumn()) {
            throw new RuntimeException('این راننده رزرو جاری یا آینده دارد؛ ابتدا مأموریت‌ها یا سرویس‌های او را جایگزین یا لغو کنید.');
        }
        $pdo->prepare('UPDATE fleet_drivers SET is_active = 0, default_vehicle_id = NULL WHERE id = ?')->execute([$driverId]);
        $pdo->prepare('UPDATE fleet_driver_vehicle_history SET ends_at = NOW() WHERE driver_id = ? AND ends_at IS NULL')->execute([$driverId]);
        fleet_audit(
            $pdo,
            (int) $user['id'],
            'driver',
            $driverId,
            'driver_deactivated',
            ['is_active' => 0],
            $reason,
            ['is_active' => 1, 'default_vehicle_id' => $driver['default_vehicle_id']]
        );
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_update_destination(array $user, int $destinationId, array $input): void
{
    if (!user_can($user, 'fleet.destination.manage')) throw new RuntimeException('مجوز مدیریت مقصدها را ندارید.');
    $title = trim((string) ($input['title'] ?? ''));
    $type = trim((string) ($input['destination_type'] ?? 'other'));
    if (!in_array($type, ['office', 'city', 'restricted', 'other'], true)) $type = 'other';
    if ($destinationId <= 0 || $title === '') throw new RuntimeException('شناسه و عنوان مقصد الزامی است.');
    $restricted = !empty($input['is_restricted']) ? 1 : 0;
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT * FROM fleet_destinations WHERE id = ? FOR UPDATE');
        $q->execute([$destinationId]);
        $before = $q->fetch(PDO::FETCH_ASSOC);
        if (!$before) throw new RuntimeException('مقصد پیدا نشد.');
        $pdo->prepare('UPDATE fleet_destinations SET title=?, destination_type=?, address_snapshot=?, notes=?, is_restricted=? WHERE id=?')
            ->execute([
                mb_substr($title, 0, 190, 'UTF-8'),
                $type,
                mb_substr(trim((string) ($input['address_snapshot'] ?? '')), 0, 500, 'UTF-8') ?: null,
                mb_substr(trim((string) ($input['notes'] ?? '')), 0, 2000, 'UTF-8') ?: null,
                $restricted,
                $destinationId,
            ]);
        fleet_audit(
            $pdo,
            (int) $user['id'],
            'destination',
            $destinationId,
            'destination_updated',
            ['title' => $title, 'destination_type' => $type, 'is_restricted' => $restricted],
            mb_substr(trim((string) ($input['reason'] ?? '')), 0, 500, 'UTF-8'),
            ['title' => $before['title'], 'destination_type' => $before['destination_type'], 'is_restricted' => (int) $before['is_restricted']]
        );
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw fleet_friendly_db_exception($e, 'ویرایش مقصد به‌دلیل خطای پایگاه‌داده انجام نشد.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_set_destination_active(array $user, int $destinationId, bool $active, string $reason = ''): void
{
    if (!user_can($user, 'fleet.destination.manage')) throw new RuntimeException('مجوز مدیریت مقصدها را ندارید.');
    if ($destinationId <= 0) throw new RuntimeException('مقصد معتبر نیست.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT * FROM fleet_destinations WHERE id = ? FOR UPDATE');
        $q->execute([$destinationId]);
        $before = $q->fetch(PDO::FETCH_ASSOC);
        if (!$before) throw new RuntimeException('مقصد پیدا نشد.');
        $newVal = $active ? 1 : 0;
        if ((int) $before['is_active'] === $newVal) throw new RuntimeException('وضعیت مقصد از قبل همین مقدار است.');
        if (!$active) {
            $open = $pdo->prepare("SELECT r.id FROM fleet_request_stops s JOIN fleet_requests r ON r.id = s.request_id WHERE s.geo_ref = ? AND r.status IN ('submitted','approved','assigned','in_progress') LIMIT 1");
            $open->execute([(string) $before['geo_ref']]);
            if ($open->fetchColumn()) {
                throw new RuntimeException('برای این مقصد درخواست یا مأموریت باز وجود دارد؛ امکان غیرفعال‌سازی فعلاً نیست.');
            }
        }
        $pdo->prepare('UPDATE fleet_destinations SET is_active = ? WHERE id = ?')->execute([$newVal, $destinationId]);
        fleet_audit($pdo, (int) $user['id'], 'destination', $destinationId, $active ? 'destination_activated' : 'destination_deactivated', ['is_active' => $newVal], $reason, ['is_active' => (int) $before['is_active']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_revoke_destination_permission(array $user, int $permissionId, string $reason): void
{
    if (!user_can($user, 'fleet.destination.manage')) throw new RuntimeException('مجوز لغو مجوز مقصد را ندارید.');
    $reason = trim($reason);
    if ($permissionId <= 0 || $reason === '') throw new RuntimeException('شناسه مجوز و علت لغو الزامی است.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT * FROM fleet_driver_destination_permissions WHERE id = ? FOR UPDATE');
        $q->execute([$permissionId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int) $row['is_active'] !== 1) throw new RuntimeException('مجوز فعال پیدا نشد.');
        $pdo->prepare('UPDATE fleet_driver_destination_permissions SET is_active = 0, valid_until = LEAST(COALESCE(valid_until, NOW()), NOW()) WHERE id = ?')->execute([$permissionId]);
        fleet_audit($pdo, (int) $user['id'], 'driver_destination_permission', $permissionId, 'destination_permission_revoked', ['is_active' => 0], $reason, ['driver_id' => (int) $row['driver_id'], 'destination_id' => (int) $row['destination_id'], 'is_active' => 1]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_grant_destination_exception(array $user, array $input): int
{
    if (!user_can($user, 'fleet.destination.exception')) throw new RuntimeException('مجوز ثبت استثنای مقصد محدود را ندارید.');
    $driverId = (int) ($input['driver_id'] ?? 0);
    $destinationId = (int) ($input['destination_id'] ?? 0);
    $missionId = (int) ($input['mission_id'] ?? 0) ?: null;
    $from = fleet_datetime((string) ($input['valid_from'] ?? ''), 'شروع اعتبار استثنا');
    $until = fleet_datetime((string) ($input['valid_until'] ?? ''), 'پایان اعتبار استثنا');
    $reason = trim((string) ($input['reason'] ?? ''));
    if ($driverId <= 0 || $destinationId <= 0 || $until <= $from || $reason === '') {
        throw new RuntimeException('راننده، مقصد محدود، بازه زمانی معتبر و دلیل استثنا الزامی هستند.');
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $dc = $pdo->prepare('SELECT d.id FROM fleet_drivers d JOIN users u ON u.id=d.user_id WHERE d.id=? AND d.is_active=1 AND u.is_active=1 FOR UPDATE');
        $dc->execute([$driverId]);
        if (!$dc->fetchColumn()) throw new RuntimeException('راننده فعال پیدا نشد.');
        $dst = $pdo->prepare('SELECT id FROM fleet_destinations WHERE id=? AND is_active=1 AND is_restricted=1 FOR UPDATE');
        $dst->execute([$destinationId]);
        if (!$dst->fetchColumn()) throw new RuntimeException('مقصد محدود فعال پیدا نشد.');
        if ($missionId !== null) {
            $mc = $pdo->prepare('SELECT id FROM fleet_missions WHERE id=? LIMIT 1');
            $mc->execute([$missionId]);
            if (!$mc->fetchColumn()) throw new RuntimeException('مأموریت انتخاب‌شده پیدا نشد.');
        }
        $ins = $pdo->prepare('INSERT INTO fleet_destination_exceptions (driver_id, destination_id, mission_id, valid_from, valid_until, reason, approved_by, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $ins->execute([$driverId, $destinationId, $missionId, $from, $until, mb_substr($reason, 0, 1000, 'UTF-8'), (int) $user['id'], (int) $user['id']]);
        $id = (int) $pdo->lastInsertId();
        fleet_audit($pdo, (int) $user['id'], 'destination_exception', $id, 'destination_exception_granted', ['driver_id' => $driverId, 'destination_id' => $destinationId, 'mission_id' => $missionId, 'valid_from' => $from, 'valid_until' => $until], $reason);
        $pdo->commit();
        return $id;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_revoke_destination_exception(array $user, int $exceptionId, string $reason): void
{
    if (!user_can($user, 'fleet.destination.exception')) throw new RuntimeException('مجوز لغو استثنای مقصد محدود را ندارید.');
    $reason = trim($reason);
    if ($exceptionId <= 0 || $reason === '') throw new RuntimeException('شناسه استثنا و علت لغو الزامی است.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT * FROM fleet_destination_exceptions WHERE id = ? FOR UPDATE');
        $q->execute([$exceptionId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['revoked_at'] !== null) throw new RuntimeException('استثنای فعال پیدا نشد.');
        $pdo->prepare('UPDATE fleet_destination_exceptions SET revoked_at = NOW() WHERE id = ?')->execute([$exceptionId]);
        fleet_audit($pdo, (int) $user['id'], 'destination_exception', $exceptionId, 'destination_exception_revoked', ['revoked' => true], $reason, ['driver_id' => (int) $row['driver_id'], 'destination_id' => (int) $row['destination_id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_create_manual_reservation(array $user, string $targetType, int $targetId, string $startsAtRaw, string $endsAtRaw, string $reservationType, string $note): int
{
    if ($targetType === 'driver') {
        if (!user_can_any($user, ['fleet.driver.manage', 'fleet.dispatch.assign'])) throw new RuntimeException('مجوز ثبت رزرو دستی راننده را ندارید.');
    } elseif ($targetType === 'vehicle') {
        if (!user_can_any($user, ['fleet.vehicle.manage', 'fleet.dispatch.assign'])) throw new RuntimeException('مجوز ثبت رزرو دستی خودرو را ندارید.');
    } else {
        throw new RuntimeException('نوع منبع رزرو معتبر نیست.');
    }
    if (!in_array($reservationType, ['unavailable', 'manual', 'maintenance'], true)) {
        $reservationType = 'unavailable';
    }
    $startsAt = fleet_datetime($startsAtRaw, 'شروع بازه');
    $endsAt = fleet_datetime($endsAtRaw, 'پایان بازه');
    $note = trim($note);
    if ($targetId <= 0 || $endsAt <= $startsAt || $note === '') {
        throw new RuntimeException('منبع، بازه زمانی معتبر و توضیح/علت الزامی هستند.');
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        if ($targetType === 'driver') {
            $chk = $pdo->prepare('SELECT id FROM fleet_drivers WHERE id = ? AND is_active = 1 FOR UPDATE');
            $chk->execute([$targetId]);
            if (!$chk->fetchColumn()) throw new RuntimeException('راننده فعال پیدا نشد.');
            $ov = $pdo->prepare("SELECT id FROM fleet_driver_reservations WHERE driver_id = ? AND status IN ('active','confirmed') AND starts_at < ? AND ends_at > ? LIMIT 1 FOR UPDATE");
            $ov->execute([$targetId, $endsAt, $startsAt]);
            if ($ov->fetchColumn()) throw new RuntimeException('این راننده در بازه انتخاب‌شده رزرو متعارض دارد.');
            $ins = $pdo->prepare("INSERT INTO fleet_driver_reservations (driver_id, starts_at, ends_at, reservation_type, status, source_type, note, created_by) VALUES (?, ?, ?, ?, 'active', 'manual', ?, ?)");
            $ins->execute([$targetId, $startsAt, $endsAt, $reservationType, mb_substr($note, 0, 500, 'UTF-8'), (int) $user['id']]);
            $id = (int) $pdo->lastInsertId();
            fleet_audit($pdo, (int) $user['id'], 'driver_reservation', $id, 'manual_reservation_created', ['driver_id' => $targetId, 'starts_at' => $startsAt, 'ends_at' => $endsAt, 'type' => $reservationType], $note);
        } else {
            $chk = $pdo->prepare('SELECT id FROM fleet_vehicles WHERE id = ? AND is_active = 1 FOR UPDATE');
            $chk->execute([$targetId]);
            if (!$chk->fetchColumn()) throw new RuntimeException('خودرو فعال پیدا نشد.');
            $ov = $pdo->prepare("SELECT id FROM fleet_vehicle_reservations WHERE vehicle_id = ? AND status IN ('active','confirmed') AND starts_at < ? AND ends_at > ? LIMIT 1 FOR UPDATE");
            $ov->execute([$targetId, $endsAt, $startsAt]);
            if ($ov->fetchColumn()) throw new RuntimeException('این خودرو در بازه انتخاب‌شده رزرو متعارض دارد.');
            $ins = $pdo->prepare("INSERT INTO fleet_vehicle_reservations (vehicle_id, starts_at, ends_at, reservation_type, status, source_type, note, created_by) VALUES (?, ?, ?, ?, 'active', 'manual', ?, ?)");
            $ins->execute([$targetId, $startsAt, $endsAt, $reservationType, mb_substr($note, 0, 500, 'UTF-8'), (int) $user['id']]);
            $id = (int) $pdo->lastInsertId();
            fleet_audit($pdo, (int) $user['id'], 'vehicle_reservation', $id, 'manual_reservation_created', ['vehicle_id' => $targetId, 'starts_at' => $startsAt, 'ends_at' => $endsAt, 'type' => $reservationType], $note);
        }
        $pdo->commit();
        return $id;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_cancel_manual_reservation(array $user, string $targetType, int $reservationId, string $reason): void
{
    $reason = trim($reason);
    if ($reservationId <= 0 || $reason === '') throw new RuntimeException('شناسه رزرو و علت لغو الزامی است.');
    if ($targetType === 'driver') {
        if (!user_can_any($user, ['fleet.driver.manage', 'fleet.dispatch.assign'])) throw new RuntimeException('مجوز لغو رزرو دستی راننده را ندارید.');
        $table = 'fleet_driver_reservations';
        $entity = 'driver_reservation';
    } elseif ($targetType === 'vehicle') {
        if (!user_can_any($user, ['fleet.vehicle.manage', 'fleet.dispatch.assign'])) throw new RuntimeException('مجوز لغو رزرو دستی خودرو را ندارید.');
        $table = 'fleet_vehicle_reservations';
        $entity = 'vehicle_reservation';
    } else {
        throw new RuntimeException('نوع رزرو معتبر نیست.');
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare("SELECT * FROM $table WHERE id = ? FOR UPDATE");
        $q->execute([$reservationId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row || (string) ($row['source_type'] ?? '') !== 'manual' || !in_array((string) $row['status'], ['active', 'confirmed'], true)) {
            throw new RuntimeException('فقط رزروهای دستی فعال از این بخش قابل لغو هستند.');
        }
        $pdo->prepare("UPDATE $table SET status = 'cancelled', note = LEFT(CONCAT(COALESCE(note,''), ' | لغو: ', ?), 500) WHERE id = ?")
            ->execute([mb_substr($reason, 0, 400, 'UTF-8'), $reservationId]);
        fleet_audit($pdo, (int) $user['id'], $entity, $reservationId, 'manual_reservation_cancelled', ['status' => 'cancelled'], $reason, ['status' => $row['status']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_cancel_transfer(array $user, int $transferId, string $reason): void
{
    if (!user_can($user, 'fleet.dispatch.assign') || !user_can($user, 'fleet.dispatch.approve')) {
        throw new RuntimeException('مجوز لغو تحویل مسافر را ندارید.');
    }
    $reason = trim($reason);
    if ($transferId <= 0 || $reason === '') throw new RuntimeException('شناسه تحویل و علت لغو الزامی است.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $tq = $pdo->prepare('SELECT * FROM fleet_passenger_transfers WHERE id = ? FOR UPDATE');
        $tq->execute([$transferId]);
        $transfer = $tq->fetch(PDO::FETCH_ASSOC);
        if (!$transfer || (string) $transfer['status'] !== 'pending') {
            throw new RuntimeException('فقط تحویل‌های در انتظار تأیید قابل لغو هستند.');
        }
        $toLegId = (int) $transfer['to_mission_leg_id'];
        $toAssignId = (int) $transfer['to_assignment_id'];
        $fromLegId = (int) $transfer['from_mission_leg_id'];
        $fromItinId = (int) $transfer['from_itinerary_id'];
        $toItinId = (int) $transfer['to_itinerary_id'];

        $fromItinQ = $pdo->prepare('SELECT id, request_id, dropoff_mission_stop_id, status FROM fleet_passenger_itinerary WHERE id = ? FOR UPDATE');
        $fromItinQ->execute([$fromItinId]);
        $fromItin = $fromItinQ->fetch(PDO::FETCH_ASSOC);

        // Determine the original dropoff_mission_stop_id saved when the transfer was created
        // (with a safe structural fallback for pending transfers created before r10).
        $restoredDropoffStopId = 0;
        $prevDropoffStopId = (int) ($fromItin['dropoff_mission_stop_id'] ?? 0);
        if ($fromItin && (string) $fromItin['status'] === 'boarded') {
            $auditStopQ = $pdo->prepare(
                "SELECT before_json, after_json FROM fleet_audit_logs
                 WHERE entity_type = 'passenger_transfer' AND entity_id = ?
                   AND action_code = 'passenger_transfer_approved_pending_driver_confirmation'
                 ORDER BY id ASC LIMIT 1"
            );
            $auditStopQ->execute([$transferId]);
            $auditStopRow = $auditStopQ->fetch(PDO::FETCH_ASSOC);
            if ($auditStopRow) {
                $bJson = json_decode((string) ($auditStopRow['before_json'] ?? ''), true);
                $aJson = json_decode((string) ($auditStopRow['after_json'] ?? ''), true);
                $candidateStopId = (int) ($bJson['dropoff_mission_stop_id'] ?? $aJson['original_dropoff_mission_stop_id'] ?? 0);
                if ($candidateStopId > 0) {
                    $chkStop = $pdo->prepare("SELECT id FROM fleet_mission_stops WHERE id = ? AND mission_leg_id = ? AND stop_type = 'dropoff' LIMIT 1");
                    $chkStop->execute([$candidateStopId, $fromLegId]);
                    if ($chkStop->fetchColumn()) {
                        $restoredDropoffStopId = $candidateStopId;
                    }
                }
            }
            if ($restoredDropoffStopId === 0 && $prevDropoffStopId > 0) {
                $curSeqQ = $pdo->prepare('SELECT sequence_no FROM fleet_mission_stops WHERE id = ? AND mission_leg_id = ? LIMIT 1');
                $curSeqQ->execute([$prevDropoffStopId, $fromLegId]);
                $curSeq = $curSeqQ->fetchColumn();
                $toGeoQ = $pdo->prepare(
                    'SELECT s.geo_ref FROM fleet_passenger_itinerary ti
                     JOIN fleet_mission_stops s ON s.id = ti.dropoff_mission_stop_id
                     WHERE ti.id = ? LIMIT 1'
                );
                $toGeoQ->execute([$toItinId]);
                $toDropGeo = strtolower(trim((string) ($toGeoQ->fetchColumn() ?: '')));
                if ($curSeq !== false) {
                    if ($toDropGeo !== '') {
                        $fbQ = $pdo->prepare(
                            "SELECT id FROM fleet_mission_stops
                             WHERE mission_leg_id = ? AND sequence_no > ? AND stop_type = 'dropoff' AND LOWER(COALESCE(geo_ref,'')) = ?
                             ORDER BY sequence_no ASC LIMIT 1"
                        );
                        $fbQ->execute([$fromLegId, (int) $curSeq, $toDropGeo]);
                        $restoredDropoffStopId = (int) ($fbQ->fetchColumn() ?: 0);
                    }
                    if ($restoredDropoffStopId === 0) {
                        $fbAny = $pdo->prepare(
                            "SELECT id FROM fleet_mission_stops
                             WHERE mission_leg_id = ? AND sequence_no > ? AND stop_type = 'dropoff'
                             ORDER BY sequence_no ASC LIMIT 1"
                        );
                        $fbAny->execute([$fromLegId, (int) $curSeq]);
                        $restoredDropoffStopId = (int) ($fbAny->fetchColumn() ?: 0);
                    }
                }
            }
        }

        $pdo->prepare("UPDATE fleet_passenger_transfers SET status = 'cancelled' WHERE id = ?")->execute([$transferId]);
        $pdo->prepare("UPDATE fleet_passenger_itinerary SET status = 'cancelled' WHERE id = ? AND status = 'planned'")->execute([$toItinId]);
        if ($restoredDropoffStopId > 0 && $restoredDropoffStopId !== $prevDropoffStopId) {
            $pdo->prepare("UPDATE fleet_passenger_itinerary SET dropoff_mission_stop_id = ? WHERE id = ? AND status = 'boarded'")
                ->execute([$restoredDropoffStopId, $fromItinId]);
        }

        $remaining = $pdo->prepare("SELECT COUNT(*) FROM fleet_passenger_transfers WHERE to_mission_leg_id = ? AND status IN ('pending','confirmed')");
        $remaining->execute([$toLegId]);
        if ((int) $remaining->fetchColumn() === 0) {
            $aq = $pdo->prepare('SELECT id, driver_reservation_id, vehicle_reservation_id, status FROM fleet_assignments WHERE id = ? FOR UPDATE');
            $aq->execute([$toAssignId]);
            $assign = $aq->fetch(PDO::FETCH_ASSOC);
            if ($assign && (string) $assign['status'] === 'approved') {
                $pdo->prepare("UPDATE fleet_assignments SET status = 'cancelled' WHERE id = ?")->execute([$toAssignId]);
                $pdo->prepare("UPDATE fleet_mission_legs SET status = 'cancelled' WHERE id = ?")->execute([$toLegId]);
                if (!empty($assign['driver_reservation_id'])) {
                    $pdo->prepare("UPDATE fleet_driver_reservations SET status = 'cancelled', note = LEFT(CONCAT(COALESCE(note,''), ' | لغو تحویل: ', ?), 500) WHERE id = ?")
                        ->execute([mb_substr($reason, 0, 350, 'UTF-8'), (int) $assign['driver_reservation_id']]);
                }
                if (!empty($assign['vehicle_reservation_id'])) {
                    $pdo->prepare("UPDATE fleet_vehicle_reservations SET status = 'cancelled', note = LEFT(CONCAT(COALESCE(note,''), ' | لغو تحویل: ', ?), 500) WHERE id = ?")
                        ->execute([mb_substr($reason, 0, 350, 'UTF-8'), (int) $assign['vehicle_reservation_id']]);
                }
            }
        }
        $reqId = (int) ($fromItin['request_id'] ?? 0);
        if ($reqId > 0) {
            $reqStatusQ = $pdo->prepare('SELECT status FROM fleet_requests WHERE id = ? LIMIT 1');
            $reqStatusQ->execute([$reqId]);
            $reqStatus = (string) ($reqStatusQ->fetchColumn() ?: 'assigned');
            fleet_request_event($pdo, $reqId, (int) $user['id'], 'transfer_cancelled', $reqStatus, $reqStatus, $reason, [
                'transfer_id' => $transferId,
                'restored_dropoff_mission_stop_id' => $restoredDropoffStopId > 0 ? $restoredDropoffStopId : null,
            ]);
        }
        fleet_audit(
            $pdo,
            (int) $user['id'],
            'passenger_transfer',
            $transferId,
            'transfer_cancelled',
            [
                'status' => 'cancelled',
                'restored_dropoff_mission_stop_id' => $restoredDropoffStopId > 0 ? $restoredDropoffStopId : $prevDropoffStopId,
            ],
            $reason,
            [
                'status' => 'pending',
                'to_mission_leg_id' => $toLegId,
                'dropoff_mission_stop_id' => $prevDropoffStopId,
            ]
        );
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_deactivate_executive_member(array $user, int $memberId, string $reason): void
{
    if (!user_can($user, 'fleet.executive_service.manage')) throw new RuntimeException('مجوز مدیریت اعضای سرویس مدیران را ندارید.');
    $reason = trim($reason);
    if ($memberId <= 0 || $reason === '') throw new RuntimeException('شناسه عضو و علت غیرفعال‌سازی الزامی است.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT * FROM fleet_executive_service_members WHERE id = ? FOR UPDATE');
        $q->execute([$memberId]);
        $member = $q->fetch(PDO::FETCH_ASSOC);
        if (!$member || (int) $member['is_active'] !== 1) throw new RuntimeException('عضو فعال پیدا نشد.');
        $pdo->prepare('UPDATE fleet_executive_service_members SET is_active = 0, valid_until = LEAST(COALESCE(valid_until, CURRENT_DATE()), CURRENT_DATE()) WHERE id = ?')->execute([$memberId]);
        $stopsToArchive = $pdo->prepare('SELECT id FROM fleet_executive_service_stops WHERE member_id = ? AND is_active = 1 FOR UPDATE');
        $stopsToArchive->execute([$memberId]);
        $archiveIds = array_map('intval', $stopsToArchive->fetchAll(PDO::FETCH_COLUMN));
        if ($archiveIds) {
            $maxSeqQ = $pdo->prepare('SELECT COALESCE(MAX(sequence_no), 1000) FROM fleet_executive_service_stops WHERE service_id = ? FOR UPDATE');
            $maxSeqQ->execute([(int) $member['service_id']]);
            $nextArchiveSeq = max(1000, (int) $maxSeqQ->fetchColumn()) + 1;
            $archStmt = $pdo->prepare('UPDATE fleet_executive_service_stops SET is_active = 0, sequence_no = ? WHERE id = ?');
            foreach ($archiveIds as $sid) {
                $archStmt->execute([$nextArchiveSeq++, $sid]);
            }
        }
        $svcPeriodQ = $pdo->prepare('SELECT service_period FROM fleet_executive_services WHERE id = ? FOR UPDATE');
        $svcPeriodQ->execute([(int) $member['service_id']]);
        $svcPeriod = (string) ($svcPeriodQ->fetchColumn() ?: 'morning');
        fleet_resequence_executive_stops($pdo, (int) $member['service_id'], $svcPeriod);
        fleet_audit($pdo, (int) $user['id'], 'executive_service_member', $memberId, 'executive_member_deactivated', ['is_active' => 0], $reason, ['service_id' => (int) $member['service_id'], 'user_id' => (int) $member['user_id'], 'is_active' => 1]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_driver_skip_executive_stop(array $user, int $runId, int $stopId, string $reason): void
{
    $reason = trim($reason);
    if ($reason === '') throw new RuntimeException('ثبت علت غیبت یا رد کردن توقف الزامی است.');
    $driverId = fleet_current_driver_id($user);
    $isManager = user_can($user, 'fleet.executive_service.manage');
    if ($driverId <= 0 && !$isManager) {
        throw new RuntimeException('مجوز ثبت غیبت/رد توقف سرویس مدیران را ندارید.');
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $runQ = $isManager
            ? $pdo->prepare('SELECT * FROM fleet_executive_service_runs WHERE id = ? FOR UPDATE')
            : $pdo->prepare('SELECT * FROM fleet_executive_service_runs WHERE id = ? AND driver_id = ? FOR UPDATE');
        $runQ->execute($isManager ? [$runId] : [$runId, $driverId]);
        $run = $runQ->fetch(PDO::FETCH_ASSOC);
        if (!$run || !in_array((string) $run['status'], ['planned', 'in_progress'], true)) {
            throw new RuntimeException('ثبت غیبت فقط برای اجرای برنامه‌ریزی‌شده یا در حال انجام ممکن است.');
        }
        $snapshotQ = $pdo->prepare("SELECT metadata_json FROM fleet_executive_run_events WHERE run_id = ? AND event_code = 'plan_snapshot' ORDER BY id ASC LIMIT 1");
        $snapshotQ->execute([$runId]);
        $snapshot = json_decode((string) $snapshotQ->fetchColumn(), true) ?: [];
        $snapshotStops = array_values(array_filter(is_array($snapshot['stops'] ?? null) ? $snapshot['stops'] : [], 'is_array'));
        $selected = null;
        foreach ($snapshotStops as $s) {
            if ((int) ($s['id'] ?? 0) === $stopId) { $selected = $s; break; }
        }
        if (!$selected) throw new RuntimeException('این توقف در Snapshot اجرای فعلی وجود ندارد.');
        if (empty($selected['member_id'])) {
            throw new RuntimeException('توقف سازمانی قابل رد کردن نیست؛ فقط توقف منزل مدیر غایب را می‌توان رد کرد.');
        }
        $already = $pdo->prepare("SELECT COUNT(*) FROM fleet_executive_run_events WHERE run_id = ? AND service_stop_id = ? AND event_code IN ('stop_completed','stop_skipped')");
        $already->execute([$runId, $stopId]);
        if ((int) $already->fetchColumn() > 0) {
            throw new RuntimeException('وضعیت این توقف قبلاً ثبت شده است.');
        }
        $pdo->prepare("INSERT INTO fleet_executive_run_events (run_id, service_stop_id, event_code, event_at, actor_user_id, reason, metadata_json) VALUES (?, ?, 'stop_skipped', NOW(), ?, ?, ?)")
            ->execute([$runId, $stopId, (int) $user['id'], mb_substr($reason, 0, 500, 'UTF-8'), json_encode(['sequence_no' => (int) ($selected['sequence_no'] ?? 0), 'member_id' => (int) $selected['member_id']], JSON_UNESCAPED_UNICODE)]);
        fleet_audit($pdo, (int) $user['id'], 'executive_run', $runId, 'executive_stop_skipped', ['service_stop_id' => $stopId, 'member_id' => (int) $selected['member_id']], $reason);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_swap_executive_run_driver(array $user, int $runId, int $newDriverId, string $reason): void
{
    if (!user_can($user, 'fleet.executive_service.manage')) throw new RuntimeException('مجوز جایگزینی راننده سرویس مدیران را ندارید.');
    $reason = trim($reason);
    if ($runId <= 0 || $newDriverId <= 0 || $reason === '') throw new RuntimeException('اجرا، راننده جایگزین و علت تغییر الزامی هستند.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $rq = $pdo->prepare('SELECT * FROM fleet_executive_service_runs WHERE id = ? FOR UPDATE');
        $rq->execute([$runId]);
        $run = $rq->fetch(PDO::FETCH_ASSOC);
        if (!$run || (string) $run['status'] !== 'planned') {
            throw new RuntimeException('فقط اجرای برنامه‌ریزی‌شده (شروع‌نشده) سرویس مدیران قابل جایگزینی راننده است.');
        }
        if ((int) $run['driver_id'] === $newDriverId) throw new RuntimeException('راننده انتخاب‌شده همان راننده فعلی است.');
        $dq = $pdo->prepare('SELECT d.default_vehicle_id, d.is_active, u.is_active AS user_active FROM fleet_drivers d JOIN users u ON u.id=d.user_id WHERE d.id=? FOR UPDATE');
        $dq->execute([$newDriverId]);
        $driver = $dq->fetch(PDO::FETCH_ASSOC);
        if (!$driver || (int) $driver['is_active'] !== 1 || (int) $driver['user_active'] !== 1 || empty($driver['default_vehicle_id'])) {
            throw new RuntimeException('راننده جایگزین یا خودروی ثابت او فعال نیست.');
        }
        $newVehicleId = (int) $driver['default_vehicle_id'];
        $vq = $pdo->prepare("SELECT is_active, status, operational_capacity FROM fleet_vehicles WHERE id = ? FOR UPDATE");
        $vq->execute([$newVehicleId]);
        $vehicle = $vq->fetch(PDO::FETCH_ASSOC);
        if (!$vehicle || (int) $vehicle['is_active'] !== 1 || (string) $vehicle['status'] !== 'active') {
            throw new RuntimeException('خودروی ثابت راننده جایگزین فعال نیست.');
        }
        $snapQ = $pdo->prepare("SELECT metadata_json FROM fleet_executive_run_events WHERE run_id = ? AND event_code = 'plan_snapshot' ORDER BY id ASC LIMIT 1");
        $snapQ->execute([$runId]);
        $snap = json_decode((string) $snapQ->fetchColumn(), true) ?: [];
        $stops = is_array($snap['stops'] ?? null) ? $snap['stops'] : [];
        $memberCount = count(array_unique(array_filter(array_map(static fn($s): int => (int) ($s['member_id'] ?? 0), $stops))));
        if ((int) $vehicle['operational_capacity'] < $memberCount) {
            throw new RuntimeException('ظرفیت خودروی ثابت راننده جایگزین برای تعداد مدیران این سرویس کافی نیست.');
        }
        $start = (string) $run['planned_start'];
        $end = (string) $run['planned_end'];
        if ((string) $run['service_date'] === date('Y-m-d')) {
            $pr = $pdo->prepare('SELECT status FROM fleet_driver_presence WHERE driver_id = ? AND work_date = CURRENT_DATE() FOR UPDATE');
            $pr->execute([$newDriverId]);
            if ($pr->fetchColumn() !== 'present') throw new RuntimeException('راننده جایگزین برای امروز حاضر ثبت نشده است.');
        }
        foreach ([['fleet_driver_reservations', 'driver_id', $newDriverId], ['fleet_vehicle_reservations', 'vehicle_id', $newVehicleId]] as [$table, $col, $id]) {
            $ov = $pdo->prepare("SELECT id FROM $table WHERE $col = ? AND status IN ('active','confirmed') AND starts_at < ? AND ends_at > ? LIMIT 1 FOR UPDATE");
            $ov->execute([$id, $end, $start]);
            if ($ov->fetchColumn()) throw new RuntimeException('راننده یا خودروی جایگزین در این بازه رزرو متعارض دارد.');
        }
        $drIns = $pdo->prepare("INSERT INTO fleet_driver_reservations (driver_id, starts_at, ends_at, reservation_type, status, source_type, source_id, note, created_by) VALUES (?, ?, ?, 'executive_service', 'active', 'executive_run', ?, ?, ?)");
        $drIns->execute([$newDriverId, $start, $end, $runId, 'جایگزینی سرویس مدیران ' . $run['service_date'], (int) $user['id']]);
        $newDrId = (int) $pdo->lastInsertId();
        $vrIns = $pdo->prepare("INSERT INTO fleet_vehicle_reservations (vehicle_id, starts_at, ends_at, reservation_type, status, source_type, source_id, note, created_by) VALUES (?, ?, ?, 'executive_service', 'active', 'executive_run', ?, ?, ?)");
        $vrIns->execute([$newVehicleId, $start, $end, $runId, 'جایگزینی سرویس مدیران ' . $run['service_date'], (int) $user['id']]);
        $newVrId = (int) $pdo->lastInsertId();

        $oldDrId = (int) $run['driver_reservation_id'];
        $oldVrId = (int) $run['vehicle_reservation_id'];
        $pdo->prepare('UPDATE fleet_executive_service_runs SET driver_id = ?, vehicle_id = ?, driver_reservation_id = ?, vehicle_reservation_id = ? WHERE id = ?')
            ->execute([$newDriverId, $newVehicleId, $newDrId, $newVrId, $runId]);
        $noteReason = mb_substr($reason, 0, 380, 'UTF-8');
        $pdo->prepare("UPDATE fleet_driver_reservations SET status = 'cancelled', note = LEFT(CONCAT(COALESCE(note,''), ' | جایگزینی: ', ?), 500) WHERE id = ?")->execute([$noteReason, $oldDrId]);
        $pdo->prepare("UPDATE fleet_vehicle_reservations SET status = 'cancelled', note = LEFT(CONCAT(COALESCE(note,''), ' | جایگزینی: ', ?), 500) WHERE id = ?")->execute([$noteReason, $oldVrId]);
        $pdo->prepare("INSERT INTO fleet_executive_run_events (run_id, event_code, event_at, actor_user_id, reason, metadata_json) VALUES (?, 'driver_replaced', NOW(), ?, ?, ?)")
            ->execute([$runId, (int) $user['id'], mb_substr($reason, 0, 500, 'UTF-8'), json_encode(['from_driver_id' => (int) $run['driver_id'], 'to_driver_id' => $newDriverId, 'from_vehicle_id' => (int) $run['vehicle_id'], 'to_vehicle_id' => $newVehicleId], JSON_UNESCAPED_UNICODE)]);
        fleet_audit($pdo, (int) $user['id'], 'executive_run', $runId, 'executive_run_driver_replaced', ['driver_id' => $newDriverId, 'vehicle_id' => $newVehicleId], $reason, ['driver_id' => (int) $run['driver_id'], 'vehicle_id' => (int) $run['vehicle_id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_cancel_executive_run(array $user, int $runId, string $reason): void
{
    if (!user_can($user, 'fleet.executive_service.manage')) throw new RuntimeException('مجوز لغو اجرای سرویس مدیران را ندارید.');
    $reason = trim($reason);
    if ($runId <= 0 || $reason === '') throw new RuntimeException('شناسه اجرا و علت لغو الزامی است.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $rq = $pdo->prepare('SELECT * FROM fleet_executive_service_runs WHERE id = ? FOR UPDATE');
        $rq->execute([$runId]);
        $run = $rq->fetch(PDO::FETCH_ASSOC);
        if (!$run || (string) $run['status'] !== 'planned') throw new RuntimeException('فقط اجرای برنامه‌ریزی‌شده قابل لغو است.');
        $pdo->prepare("UPDATE fleet_executive_service_runs SET status = 'cancelled' WHERE id = ?")->execute([$runId]);
        $noteReason = mb_substr($reason, 0, 380, 'UTF-8');
        $pdo->prepare("UPDATE fleet_driver_reservations SET status = 'cancelled', note = LEFT(CONCAT(COALESCE(note,''), ' | لغو: ', ?), 500) WHERE id = ?")->execute([$noteReason, (int) $run['driver_reservation_id']]);
        $pdo->prepare("UPDATE fleet_vehicle_reservations SET status = 'cancelled', note = LEFT(CONCAT(COALESCE(note,''), ' | لغو: ', ?), 500) WHERE id = ?")->execute([$noteReason, (int) $run['vehicle_reservation_id']]);
        $pdo->prepare("INSERT INTO fleet_executive_run_events (run_id, event_code, event_at, actor_user_id, reason) VALUES (?, 'run_cancelled', NOW(), ?, ?)")
            ->execute([$runId, (int) $user['id'], mb_substr($reason, 0, 500, 'UTF-8')]);
        fleet_audit($pdo, (int) $user['id'], 'executive_run', $runId, 'executive_run_cancelled', ['status' => 'cancelled'], $reason, ['status' => 'planned']);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_save_settings(array $user, array $input): void
{
    if (!user_can($user, 'fleet.settings.manage')) throw new RuntimeException('مجوز تغییر تنظیمات ناوگان را ندارید.');
    $strict = !empty($input['strict_routing']);
    $defaultMin = (int) ($input['default_trip_minutes'] ?? 120);
    if ($defaultMin < 15 || $defaultMin > 1440) {
        throw new RuntimeException('مدت پیش‌فرض سفر یک‌طرفه باید بین ۱۵ تا ۱۴۴۰ دقیقه باشد.');
    }
    $pdo = db();
    $before = ['strict_routing' => fleet_is_strict_routing(), 'default_trip_minutes' => fleet_default_trip_minutes()];
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('INSERT INTO fleet_settings (setting_key, setting_value, value_type, updated_by, updated_at) VALUES (?, ?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), value_type = VALUES(value_type), updated_by = VALUES(updated_by), updated_at = NOW()');
        $stmt->execute(['strict_routing', $strict ? '1' : '0', 'bool', (int) $user['id']]);
        $stmt->execute(['default_trip_minutes', (string) $defaultMin, 'int', (int) $user['id']]);
        fleet_audit($pdo, (int) $user['id'], 'settings', 1, 'fleet_settings_updated', ['strict_routing' => $strict, 'default_trip_minutes' => $defaultMin], '', $before);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_audit_rows(array $user, array $filters = []): array
{
    if (!user_can($user, 'fleet.audit.view')) throw new RuntimeException('مجوز مشاهده گزارش ممیزی ناوگان را ندارید.');
    $where = [];
    $params = [];
    $entity = trim((string) ($filters['entity_type'] ?? ''));
    if ($entity !== '' && preg_match('/^[a-z0-9_]{1,40}$/', $entity)) {
        $where[] = 'l.entity_type = ?';
        $params[] = $entity;
    }
    $action = trim((string) ($filters['action_code'] ?? ''));
    if ($action !== '' && preg_match('/^[a-z0-9_]{1,80}$/', $action)) {
        $where[] = 'l.action_code = ?';
        $params[] = $action;
    }
    $from = fleet_date_input((string) ($filters['from'] ?? '')) ?? '';
    if ($from !== '' && fleet_is_valid_date($from)) {
        $where[] = 'l.created_at >= ?';
        $params[] = $from . ' 00:00:00';
    }
    $to = fleet_date_input((string) ($filters['to'] ?? '')) ?? '';
    if ($to !== '' && fleet_is_valid_date($to)) {
        $where[] = 'l.created_at < ?';
        $params[] = date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00';
    }
    $limit = max(1, min(500, (int) ($filters['limit'] ?? 200)));
    $sql = 'SELECT l.*, u.full_name AS actor_name, u.username AS actor_username
            FROM fleet_audit_logs l
            LEFT JOIN users u ON u.id = l.actor_user_id'
         . ($where ? (' WHERE ' . implode(' AND ', $where)) : '')
         . ' ORDER BY l.id DESC LIMIT ' . $limit;
    $q = db()->prepare($sql);
    $q->execute($params);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Rejects / dismisses a pending assignment candidate and records both
 * fleet_approvals (decision='rejected') and immutable fleet_audit_logs.
 */
function fleet_reject_candidate(array $user, int $candidateId, string $reason = ''): void
{
    if (!user_can($user, 'fleet.dispatch.approve')) {
        throw new RuntimeException('مجوز رد پیشنهاد تخصیص را ندارید.');
    }
    $reason = trim($reason);
    if ($candidateId <= 0 || $reason === '') {
        throw new RuntimeException('شناسه پیشنهاد و دلیل رد الزامی است.');
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT id, mission_id, driver_id, vehicle_id, decision_status FROM fleet_assignment_candidates WHERE id = ? FOR UPDATE');
        $q->execute([$candidateId]);
        $cand = $q->fetch(PDO::FETCH_ASSOC);
        if (!$cand) {
            throw new RuntimeException('پیشنهاد تخصیص یافت نشد.');
        }
        if ((string) $cand['decision_status'] !== 'pending') {
            throw new RuntimeException('این پیشنهاد قبلاً تعیین تکلیف شده است.');
        }
        $missionId = (int) $cand['mission_id'];
        $missionQ = $pdo->prepare('SELECT status FROM fleet_missions WHERE id = ? FOR UPDATE');
        $missionQ->execute([$missionId]);
        $missionStatus = (string) ($missionQ->fetchColumn() ?: '');

        $now = fleet_now();
        $pdo->prepare("UPDATE fleet_assignment_candidates SET decision_status = 'rejected', decided_by = ?, decided_at = ? WHERE id = ?")
            ->execute([(int) $user['id'], $now, $candidateId]);
        $pdo->prepare("INSERT INTO fleet_approvals (entity_type, entity_id, approval_type, decision, decided_by, decided_at, reason, metadata_json) VALUES ('candidate', ?, 'dispatch', 'rejected', ?, ?, ?, ?)")
            ->execute([
                $candidateId,
                (int) $user['id'],
                $now,
                mb_substr($reason, 0, 1000, 'UTF-8'),
                json_encode(['mission_id' => $missionId, 'driver_id' => (int) $cand['driver_id'], 'vehicle_id' => (int) $cand['vehicle_id']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
        fleet_audit(
            $pdo,
            (int) $user['id'],
            'assignment_candidate',
            $candidateId,
            'candidate_rejected',
            ['decision_status' => 'rejected', 'mission_id' => $missionId],
            $reason,
            ['decision_status' => 'pending']
        );

        // If no pending or accepted candidates remain on a planning mission, auto-cancel it to avoid orphan planning records.
        if ($missionStatus === 'planning') {
            $openCandQ = $pdo->prepare("SELECT COUNT(*) FROM fleet_assignment_candidates WHERE mission_id = ? AND decision_status IN ('pending','accepted')");
            $openCandQ->execute([$missionId]);
            if ((int) $openCandQ->fetchColumn() === 0) {
                $pdo->prepare("UPDATE fleet_mission_requests SET status = 'rejected', detached_at = ?, decision_reason = ? WHERE mission_id = ? AND status = 'proposed'")
                    ->execute([$now, mb_substr('رد تمامی پیشنهادهای مأموریت: ' . $reason, 0, 500, 'UTF-8'), $missionId]);
                $pdo->prepare("UPDATE fleet_mission_legs SET status = 'cancelled' WHERE mission_id = ? AND status = 'planned'")
                    ->execute([$missionId]);
                $pdo->prepare("UPDATE fleet_missions SET status = 'cancelled' WHERE id = ? AND status = 'planning'")
                    ->execute([$missionId]);
                fleet_audit(
                    $pdo,
                    (int) $user['id'],
                    'mission',
                    $missionId,
                    'mission_auto_cancelled_all_candidates_rejected',
                    ['status' => 'cancelled', 'last_rejected_candidate_id' => $candidateId],
                    $reason,
                    ['status' => 'planning']
                );
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/**
 * Loads full details of a mission for the mission-detail view & printable trip voucher.
 */
function fleet_mission_detail(array $user, int $missionId): ?array
{
    if (!user_can_any($user, ['fleet.mission.view', 'fleet.dispatch.view', 'fleet.dispatch.approve', 'fleet.audit.view'])) {
        throw new RuntimeException('مجوز مشاهده جزئیات مأموریت را ندارید.');
    }
    if ($missionId <= 0) return null;
    $pdo = db();
    $mq = $pdo->prepare('SELECT m.*, u.full_name AS creator_name FROM fleet_missions m LEFT JOIN users u ON u.id = m.created_by WHERE m.id = ? LIMIT 1');
    $mq->execute([$missionId]);
    $mission = $mq->fetch(PDO::FETCH_ASSOC);
    if (!$mission) return null;

    $reqQ = $pdo->prepare(
        "SELECT mr.status AS link_status, mr.attached_at, mr.detached_at, mr.decision_reason,
                r.id, r.request_no, r.requester_name_snapshot, r.org_unit_name_snapshot,
                r.urgency, r.priority_snapshot, r.status, r.passenger_count, r.required_at, r.return_required, r.return_at, r.purpose
         FROM fleet_mission_requests mr
         JOIN fleet_requests r ON r.id = mr.request_id
         WHERE mr.mission_id = ?
         ORDER BY mr.id ASC"
    );
    $reqQ->execute([$missionId]);

    $legQ = $pdo->prepare(
        "SELECT l.*, a.id AS assignment_id, a.status AS assignment_status, a.starts_at, a.ends_at,
                a.driver_id, a.vehicle_id, u.full_name AS driver_name,
                v.vehicle_code, v.plate_number, v.make, v.model,
                ap.full_name AS approver_name
         FROM fleet_mission_legs l
         LEFT JOIN fleet_assignments a ON a.mission_leg_id = l.id
         LEFT JOIN fleet_drivers d ON d.id = a.driver_id
         LEFT JOIN users u ON u.id = d.user_id
         LEFT JOIN fleet_vehicles v ON v.id = a.vehicle_id
         LEFT JOIN users ap ON ap.id = a.approved_by
         WHERE l.mission_id = ?
         ORDER BY l.sequence_no ASC, a.id ASC"
    );
    $legQ->execute([$missionId]);

    $stopQ = $pdo->prepare(
        "SELECT s.*, l.sequence_no AS leg_seq, d.title AS dest_title, d.destination_code, d.address_snapshot
         FROM fleet_mission_stops s
         JOIN fleet_mission_legs l ON l.id = s.mission_leg_id
         LEFT JOIN fleet_destinations d ON LOWER(d.geo_ref) = LOWER(s.geo_ref) AND d.is_active = 1
         WHERE l.mission_id = ?
         ORDER BY l.sequence_no ASC, s.sequence_no ASC"
    );
    $stopQ->execute([$missionId]);

    $paxQ = $pdo->prepare(
        "SELECT pi.*, p.full_name_snapshot, p.passenger_kind, r.request_no, l.sequence_no AS leg_seq,
                ps.sequence_no AS pickup_seq, ds.sequence_no AS dropoff_seq
         FROM fleet_passenger_itinerary pi
         JOIN fleet_request_passengers p ON p.id = pi.passenger_id
         JOIN fleet_requests r ON r.id = pi.request_id
         JOIN fleet_mission_legs l ON l.id = pi.mission_leg_id
         JOIN fleet_mission_stops ps ON ps.id = pi.pickup_mission_stop_id
         JOIN fleet_mission_stops ds ON ds.id = pi.dropoff_mission_stop_id
         WHERE pi.mission_id = ?
         ORDER BY l.sequence_no ASC, pi.sequence_no ASC, pi.id ASC"
    );
    $paxQ->execute([$missionId]);

    $trQ = $pdo->prepare(
        "SELECT t.*, p.full_name_snapshot, fu.full_name AS from_driver_name, tu.full_name AS to_driver_name
         FROM fleet_passenger_transfers t
         JOIN fleet_request_passengers p ON p.id = t.passenger_id
         JOIN fleet_mission_legs fl ON fl.id = t.from_mission_leg_id
         JOIN fleet_assignments fa ON fa.id = t.from_assignment_id
         JOIN fleet_drivers fd ON fd.id = fa.driver_id
         JOIN users fu ON fu.id = fd.user_id
         JOIN fleet_assignments ta ON ta.id = t.to_assignment_id
         JOIN fleet_drivers td ON td.id = ta.driver_id
         JOIN users tu ON tu.id = td.user_id
         WHERE fl.mission_id = ?
         ORDER BY t.id DESC"
    );
    $trQ->execute([$missionId]);

    $audQ = $pdo->prepare(
        "SELECT l.*, u.full_name AS actor_name
         FROM fleet_audit_logs l
         LEFT JOIN users u ON u.id = l.actor_user_id
         WHERE (l.entity_type = 'mission' AND l.entity_id = ?)
            OR (l.entity_type = 'assignment' AND l.entity_id IN (
                SELECT a.id FROM fleet_assignments a JOIN fleet_mission_legs ml ON ml.id = a.mission_leg_id WHERE ml.mission_id = ?
            ))
         ORDER BY l.id DESC LIMIT 60"
    );
    $audQ->execute([$missionId, $missionId]);

    return [
        'mission' => $mission,
        'requests' => $reqQ->fetchAll(PDO::FETCH_ASSOC),
        'legs' => $legQ->fetchAll(PDO::FETCH_ASSOC),
        'stops' => $stopQ->fetchAll(PDO::FETCH_ASSOC),
        'passengers' => $paxQ->fetchAll(PDO::FETCH_ASSOC),
        'transfers' => $trQ->fetchAll(PDO::FETCH_ASSOC),
        'audits' => $audQ->fetchAll(PDO::FETCH_ASSOC),
    ];
}

/**
 * Safely cancels a planning/assigned mission before execution, releases driver & vehicle
 * reservations, cancels pending candidates, and returns linked requests back to 'submitted'.
 */
function fleet_cancel_mission(array $user, int $missionId, string $reason): void
{
    if (!user_can($user, 'fleet.dispatch.approve')) {
        throw new RuntimeException('مجوز لغو مأموریت را ندارید.');
    }
    $reason = trim($reason);
    if ($missionId <= 0 || $reason === '') {
        throw new RuntimeException('شناسه مأموریت و علت لغو الزامی است.');
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $mq = $pdo->prepare('SELECT * FROM fleet_missions WHERE id = ? FOR UPDATE');
        $mq->execute([$missionId]);
        $mission = $mq->fetch(PDO::FETCH_ASSOC);
        if (!$mission) {
            throw new RuntimeException('مأموریت یافت نشد.');
        }
        $oldStatus = (string) $mission['status'];
        if (!in_array($oldStatus, ['planning', 'assigned'], true)) {
            throw new RuntimeException('فقط مأموریت‌های در حال برنامه‌ریزی یا تخصیص‌یافته (پیش از شروع) قابل لغو هستند.');
        }
        $boardedQ = $pdo->prepare("SELECT id FROM fleet_passenger_itinerary WHERE mission_id = ? AND status = 'boarded' LIMIT 1 FOR UPDATE");
        $boardedQ->execute([$missionId]);
        if ($boardedQ->fetchColumn()) {
            throw new RuntimeException('مسافر سوارشده در این مأموریت وجود دارد و لغو مستقیم مجاز نیست.');
        }

        $now = fleet_now();
        $asgQ = $pdo->prepare(
            "SELECT a.id, a.driver_reservation_id, a.vehicle_reservation_id, a.status
             FROM fleet_assignments a
             JOIN fleet_mission_legs l ON l.id = a.mission_leg_id
             WHERE l.mission_id = ? FOR UPDATE"
        );
        $asgQ->execute([$missionId]);
        $assignments = $asgQ->fetchAll(PDO::FETCH_ASSOC);
        foreach ($assignments as $a) {
            if ((string) $a['status'] === 'started') {
                throw new RuntimeException('یکی از تخصیص‌های این مأموریت توسط راننده شروع شده است و قابل لغو نیست.');
            }
            if (!empty($a['driver_reservation_id'])) {
                $pdo->prepare("UPDATE fleet_driver_reservations SET status = 'cancelled', note = CONCAT(COALESCE(note,''), ' | لغو مأموریت') WHERE id = ? AND status IN ('active','confirmed')")
                    ->execute([(int) $a['driver_reservation_id']]);
            }
            if (!empty($a['vehicle_reservation_id'])) {
                $pdo->prepare("UPDATE fleet_vehicle_reservations SET status = 'cancelled', note = CONCAT(COALESCE(note,''), ' | لغو مأموریت') WHERE id = ? AND status IN ('active','confirmed')")
                    ->execute([(int) $a['vehicle_reservation_id']]);
            }
            $pdo->prepare("UPDATE fleet_assignments SET status = 'cancelled' WHERE id = ? AND status IN ('proposed','approved')")
                ->execute([(int) $a['id']]);
        }

        $pdo->prepare("UPDATE fleet_mission_legs SET status = 'cancelled' WHERE mission_id = ? AND status NOT IN ('completed','cancelled')")
            ->execute([$missionId]);
        $pdo->prepare("UPDATE fleet_mission_stops s JOIN fleet_mission_legs l ON l.id = s.mission_leg_id SET s.status = 'cancelled' WHERE l.mission_id = ? AND s.status = 'planned'")
            ->execute([$missionId]);
        $pdo->prepare("UPDATE fleet_passenger_itinerary SET status = 'cancelled' WHERE mission_id = ? AND status = 'planned'")
            ->execute([$missionId]);
        $pdo->prepare("UPDATE fleet_assignment_candidates SET decision_status = 'superseded', decided_by = ?, decided_at = ? WHERE mission_id = ? AND decision_status = 'pending'")
            ->execute([(int) $user['id'], $now, $missionId]);

        $mrQ = $pdo->prepare("SELECT mr.id, mr.request_id, r.status AS req_status FROM fleet_mission_requests mr JOIN fleet_requests r ON r.id = mr.request_id WHERE mr.mission_id = ? AND mr.status IN ('active','proposed') FOR UPDATE");
        $mrQ->execute([$missionId]);
        $linkedReqs = $mrQ->fetchAll(PDO::FETCH_ASSOC);
        $restoredIds = [];
        foreach ($linkedReqs as $lr) {
            $pdo->prepare("UPDATE fleet_mission_requests SET status = 'detached', detached_at = ?, decision_reason = ? WHERE id = ?")
                ->execute([$now, mb_substr($reason, 0, 500, 'UTF-8'), (int) $lr['id']]);
            if (in_array((string) $lr['req_status'], ['assigned', 'approved'], true)) {
                $pdo->prepare("UPDATE fleet_requests SET status = 'submitted' WHERE id = ?")
                    ->execute([(int) $lr['request_id']]);
                fleet_request_event($pdo, (int) $lr['request_id'], (int) $user['id'], 'mission_cancelled_returned_to_queue', (string) $lr['req_status'], 'submitted', $reason, ['mission_id' => $missionId, 'mission_no' => $mission['mission_no']]);
                $restoredIds[] = (int) $lr['request_id'];
            }
        }

        $pdo->prepare("UPDATE fleet_missions SET status = 'cancelled', dispatcher_note = CONCAT(COALESCE(dispatcher_note,''), CASE WHEN COALESCE(dispatcher_note,'')='' THEN '' ELSE ' | ' END, 'لغو: ', ?) WHERE id = ?")
            ->execute([mb_substr($reason, 0, 400, 'UTF-8'), $missionId]);
        $pdo->prepare("INSERT INTO fleet_approvals (entity_type, entity_id, approval_type, decision, decided_by, decided_at, reason, metadata_json) VALUES ('mission', ?, 'cancel', 'cancelled', ?, ?, ?, ?)")
            ->execute([
                $missionId,
                (int) $user['id'],
                $now,
                mb_substr($reason, 0, 1000, 'UTF-8'),
                json_encode(['mission_no' => $mission['mission_no'], 'restored_request_ids' => $restoredIds], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
        fleet_audit(
            $pdo,
            (int) $user['id'],
            'mission',
            $missionId,
            'mission_cancelled',
            ['status' => 'cancelled', 'restored_request_ids' => $restoredIds],
            $reason,
            ['status' => $oldStatus]
        );
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/**
 * Packs active executive service stops into contiguous 1..N sequences respecting
 * morning (members 1..M, then office stops) and evening (office stops first, then members).
 * Uses a temporary high offset to avoid colliding with uq_fleet_exec_stop_sequence.
 */
function fleet_resequence_executive_stops(PDO $pdo, int $serviceId, string $period): void
{
    $activeStopsQ = $pdo->prepare(
        "SELECT s.id, s.member_id, s.sequence_no, m.pickup_sequence
         FROM fleet_executive_service_stops s
         LEFT JOIN fleet_executive_service_members m ON m.id = s.member_id
         WHERE s.service_id = ? AND s.is_active = 1
         ORDER BY s.sequence_no ASC, s.id ASC FOR UPDATE"
    );
    $activeStopsQ->execute([$serviceId]);
    $stops = $activeStopsQ->fetchAll(PDO::FETCH_ASSOC);
    if (!$stops) return;

    $office = [];
    $members = [];
    foreach ($stops as $st) {
        if ($st['member_id'] === null) {
            $office[] = $st;
        } else {
            $members[] = $st;
        }
    }
    usort($members, static function (array $a, array $b): int {
        $pa = (int) ($a['pickup_sequence'] ?? $a['sequence_no']);
        $pb = (int) ($b['pickup_sequence'] ?? $b['sequence_no']);
        return $pa !== $pb ? ($pa <=> $pb) : ((int) $a['id'] <=> (int) $b['id']);
    });

    // Normalize member pickup_sequence to 1..M
    $updMem = $pdo->prepare('UPDATE fleet_executive_service_members SET pickup_sequence = ? WHERE id = ?');
    foreach ($members as $i => $ms) {
        $updMem->execute([$i + 1, (int) $ms['member_id']]);
    }

    $ordered = $period === 'evening' ? array_merge($office, $members) : array_merge($members, $office);

    $maxSeqQ = $pdo->prepare('SELECT COALESCE(MAX(sequence_no), 0) FROM fleet_executive_service_stops WHERE service_id = ? FOR UPDATE');
    $maxSeqQ->execute([$serviceId]);
    $tempBase = max(20000, (int) $maxSeqQ->fetchColumn() + 10);
    $updStop = $pdo->prepare('UPDATE fleet_executive_service_stops SET sequence_no = ? WHERE id = ?');
    foreach ($ordered as $i => $st) {
        $updStop->execute([$tempBase + $i, (int) $st['id']]);
    }
    foreach ($ordered as $i => $st) {
        $updStop->execute([$i + 1, (int) $st['id']]);
    }
}

function fleet_update_executive_service(array $user, int $serviceId, array $input): void
{
    if (!user_can($user, 'fleet.executive_service.manage')) {
        throw new RuntimeException('مجوز ویرایش سرویس مدیران را ندارید.');
    }
    $title = trim((string) ($input['title'] ?? ''));
    $targetTime = trim(fleet_normalize_digits((string) ($input['target_time'] ?? '')));
    if (preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]$/', $targetTime)) {
        $targetTime = substr($targetTime, 0, 5);
    }
    if ($serviceId <= 0 || $title === '' || !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/', $targetTime)) {
        throw new RuntimeException('عنوان یا ساعت هدف سرویس معتبر نیست.');
    }
    $beforeWin = max(0, min(240, (int) ($input['window_before_minutes'] ?? 30)));
    $afterWin = max(0, min(240, (int) ($input['window_after_minutes'] ?? 60)));
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT * FROM fleet_executive_services WHERE id = ? FOR UPDATE');
        $q->execute([$serviceId]);
        $old = $q->fetch(PDO::FETCH_ASSOC);
        if (!$old) {
            throw new RuntimeException('سرویس موردنظر یافت نشد.');
        }
        $pdo->prepare('UPDATE fleet_executive_services SET title = ?, target_time = ?, window_before_minutes = ?, window_after_minutes = ? WHERE id = ?')
            ->execute([mb_substr($title, 0, 190, 'UTF-8'), $targetTime . ':00', $beforeWin, $afterWin, $serviceId]);
        fleet_audit(
            $pdo,
            (int) $user['id'],
            'executive_service',
            $serviceId,
            'executive_service_updated',
            ['title' => $title, 'target_time' => $targetTime, 'window_before_minutes' => $beforeWin, 'window_after_minutes' => $afterWin],
            trim((string) ($input['reason'] ?? '')),
            ['title' => $old['title'], 'target_time' => $old['target_time'], 'window_before_minutes' => (int) $old['window_before_minutes'], 'window_after_minutes' => (int) $old['window_after_minutes']]
        );
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_toggle_executive_service(array $user, int $serviceId, bool $active, string $reason = ''): void
{
    if (!user_can($user, 'fleet.executive_service.manage')) {
        throw new RuntimeException('مجوز تغییر وضعیت سرویس مدیران را ندارید.');
    }
    if ($serviceId <= 0) {
        throw new RuntimeException('شناسه سرویس معتبر نیست.');
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT id, service_code, is_active FROM fleet_executive_services WHERE id = ? FOR UPDATE');
        $q->execute([$serviceId]);
        $old = $q->fetch(PDO::FETCH_ASSOC);
        if (!$old) {
            throw new RuntimeException('سرویس یافت نشد.');
        }
        if (!$active) {
            $openRun = $pdo->prepare("SELECT id FROM fleet_executive_service_runs WHERE service_id = ? AND status IN ('planned','in_progress') LIMIT 1 FOR UPDATE");
            $openRun->execute([$serviceId]);
            if ($openRun->fetchColumn()) {
                throw new RuntimeException('این سرویس دارای اجرای فعال/برنامه‌ریزی‌شده است؛ ابتدا آن را لغو یا تکمیل کنید.');
            }
        }
        $pdo->prepare('UPDATE fleet_executive_services SET is_active = ? WHERE id = ?')->execute([$active ? 1 : 0, $serviceId]);
        fleet_audit(
            $pdo,
            (int) $user['id'],
            'executive_service',
            $serviceId,
            $active ? 'executive_service_activated' : 'executive_service_deactivated',
            ['is_active' => $active ? 1 : 0],
            trim($reason),
            ['is_active' => (int) $old['is_active']]
        );
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_remove_executive_stop(array $user, int $stopId, string $reason = ''): void
{
    if (!user_can($user, 'fleet.executive_service.manage')) {
        throw new RuntimeException('مجوز حذف توقف سرویس مدیران را ندارید.');
    }
    if ($stopId <= 0) {
        throw new RuntimeException('شناسه توقف معتبر نیست.');
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT s.*, sv.service_period FROM fleet_executive_service_stops s JOIN fleet_executive_services sv ON sv.id = s.service_id WHERE s.id = ? FOR UPDATE');
        $q->execute([$stopId]);
        $stop = $q->fetch(PDO::FETCH_ASSOC);
        if (!$stop || (int) $stop['is_active'] !== 1) {
            throw new RuntimeException('توقف فعال یافت نشد.');
        }
        if ($stop['member_id'] !== null) {
            throw new RuntimeException('توقف منزل عضو را از طریق غیرفعال‌سازی همان عضو حذف کنید.');
        }
        $maxSeqQ = $pdo->prepare('SELECT COALESCE(MAX(sequence_no), 1000) FROM fleet_executive_service_stops WHERE service_id = ? FOR UPDATE');
        $maxSeqQ->execute([(int) $stop['service_id']]);
        $archiveSeq = max(1000, (int) $maxSeqQ->fetchColumn()) + 1;
        $pdo->prepare('UPDATE fleet_executive_service_stops SET is_active = 0, sequence_no = ? WHERE id = ?')
            ->execute([$archiveSeq, $stopId]);
        fleet_resequence_executive_stops($pdo, (int) $stop['service_id'], (string) $stop['service_period']);
        fleet_audit(
            $pdo,
            (int) $user['id'],
            'executive_service_stop',
            $stopId,
            'executive_stop_removed',
            ['is_active' => 0],
            trim($reason),
            ['service_id' => (int) $stop['service_id'], 'sequence_no' => (int) $stop['sequence_no'], 'stop_type' => $stop['stop_type']]
        );
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_reorder_executive_member(array $user, int $memberId, int $newSequence): void
{
    if (!user_can($user, 'fleet.executive_service.manage')) {
        throw new RuntimeException('مجوز تغییر ترتیب اعضای سرویس مدیران را ندارید.');
    }
    if ($memberId <= 0 || $newSequence < 1 || $newSequence > 998) {
        throw new RuntimeException('شناسه عضو یا ترتیب جدید معتبر نیست.');
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT m.*, sv.service_period FROM fleet_executive_service_members m JOIN fleet_executive_services sv ON sv.id = m.service_id WHERE m.id = ? FOR UPDATE');
        $q->execute([$memberId]);
        $member = $q->fetch(PDO::FETCH_ASSOC);
        if (!$member || (int) $member['is_active'] !== 1) {
            throw new RuntimeException('عضو فعال یافت نشد.');
        }
        $serviceId = (int) $member['service_id'];
        $allQ = $pdo->prepare('SELECT id FROM fleet_executive_service_members WHERE service_id = ? AND is_active = 1 ORDER BY pickup_sequence ASC, id ASC FOR UPDATE');
        $allQ->execute([$serviceId]);
        $ids = array_values(array_map('intval', $allQ->fetchAll(PDO::FETCH_COLUMN)));
        $others = array_values(array_filter($ids, static fn(int $x): bool => $x !== $memberId));
        $targetIdx = max(0, min(count($others), $newSequence - 1));
        array_splice($others, $targetIdx, 0, [$memberId]);
        $upd = $pdo->prepare('UPDATE fleet_executive_service_members SET pickup_sequence = ? WHERE id = ?');
        foreach ($others as $idx => $mid) {
            $upd->execute([$idx + 1, $mid]);
        }
        fleet_resequence_executive_stops($pdo, $serviceId, (string) $member['service_period']);
        fleet_audit(
            $pdo,
            (int) $user['id'],
            'executive_service_member',
            $memberId,
            'executive_member_reordered',
            ['pickup_sequence' => $targetIdx + 1, 'service_id' => $serviceId],
            '',
            ['pickup_sequence' => (int) $member['pickup_sequence']]
        );
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_driver_vehicle_history_rows(array $user, int $limit = 60): array
{
    if (!user_can_any($user, ['fleet.driver.view', 'fleet.driver.manage', 'fleet.audit.view'])) {
        return [];
    }
    $lim = max(1, min(200, $limit));
    return db()->query(
        "SELECT h.*, du.full_name AS driver_name, v.vehicle_code, v.plate_number, au.full_name AS actor_name
         FROM fleet_driver_vehicle_history h
         JOIN fleet_drivers d ON d.id = h.driver_id
         JOIN users du ON du.id = d.user_id
         JOIN fleet_vehicles v ON v.id = h.vehicle_id
         LEFT JOIN users au ON au.id = COALESCE(h.approved_by, h.created_by)
         ORDER BY h.id DESC LIMIT {$lim}"
    )->fetchAll(PDO::FETCH_ASSOC);
}

function fleet_driver_status_event_rows(array $user, int $limit = 60): array
{
    if (!user_can_any($user, ['fleet.driver.view', 'fleet.driver.manage', 'fleet.audit.view'])) {
        return [];
    }
    $lim = max(1, min(200, $limit));
    return db()->query(
        "SELECT e.*, du.full_name AS driver_name, au.full_name AS actor_name
         FROM fleet_driver_status_events e
         JOIN fleet_drivers d ON d.id = e.driver_id
         JOIN users du ON du.id = d.user_id
         LEFT JOIN users au ON au.id = e.actor_user_id
         ORDER BY e.id DESC LIMIT {$lim}"
    )->fetchAll(PDO::FETCH_ASSOC);
}

function fleet_vehicle_status_history_rows(array $user, int $limit = 60): array
{
    if (!user_can_any($user, ['fleet.vehicle.view', 'fleet.vehicle.manage', 'fleet.audit.view'])) {
        return [];
    }
    $lim = max(1, min(200, $limit));
    return db()->query(
        "SELECT h.*, v.vehicle_code, v.plate_number, au.full_name AS actor_name
         FROM fleet_vehicle_status_history h
         JOIN fleet_vehicles v ON v.id = h.vehicle_id
         LEFT JOIN users au ON au.id = h.changed_by
         ORDER BY h.id DESC LIMIT {$lim}"
    )->fetchAll(PDO::FETCH_ASSOC);
}

function fleet_approval_rows(array $user, int $limit = 80): array
{
    if (!user_can_any($user, ['fleet.audit.view', 'fleet.dispatch.approve'])) {
        return [];
    }
    $lim = max(1, min(200, $limit));
    return db()->query(
        "SELECT a.*, u.full_name AS actor_name, u.username AS actor_username
         FROM fleet_approvals a
         LEFT JOIN users u ON u.id = a.decided_by
         ORDER BY a.id DESC LIMIT {$lim}"
    )->fetchAll(PDO::FETCH_ASSOC);
}
