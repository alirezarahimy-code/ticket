<?php
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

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
        'fleet_driver_destination_permissions', 'fleet_assignment_candidates',
        'fleet_approvals', 'fleet_audit_logs', 'fleet_mission_stops', 'fleet_passenger_itinerary', 'fleet_passenger_transfers',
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

function fleet_validate_request_stop_sequence(array $stops, bool $returnRequired): void
{
    if (count($stops) < ($returnRequired ? 4 : 2) || count($stops) > 12) throw new RuntimeException('تعداد توقف‌های درخواست خارج از محدوده مجاز است.');
    $types = [];
    $geoRefs = [];
    foreach (array_values($stops) as $index => $stop) {
        $sequence = (int) ($stop['sequence_no'] ?? 0);
        $type = (string) ($stop['stop_type'] ?? '');
        $geoRef = trim((string) ($stop['geo_ref'] ?? ''));
        if ($sequence !== $index + 1 || !in_array($type, ['pickup', 'dropoff', 'waypoint'], true) || $geoRef === '') {
            throw new RuntimeException('ترتیب یا نوع یکی از توقف‌های درخواست معتبر نیست.');
        }
        $types[] = $type;
        $geoRefs[] = $geoRef;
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
        if ($geoRefs[$dropoffIndexes[0]] !== $geoRefs[$pickupIndexes[1]] || $geoRefs[$pickupIndexes[0]] !== $geoRefs[$dropoffIndexes[1]]) {
            throw new RuntimeException('مبدأ/مقصد مسیر بازگشت با مسیر رفت یکسان نیست.');
        }
        for ($i = 1; $i < $dropoffIndexes[0]; $i++) if ($types[$i] !== 'waypoint') throw new RuntimeException('بین مبدأ و مقصد رفت فقط توقف میانی مجاز است.');
        for ($i = $pickupIndexes[1] + 1; $i < count($types) - 1; $i++) if ($types[$i] !== 'waypoint') throw new RuntimeException('بین شروع بازگشت و مقصد نهایی فقط توقف میانی مجاز است.');
    }
}

function fleet_datetime(string $value, string $label): string
{
    $value = trim($value);
    foreach (['Y-m-d\\TH:i', 'Y-m-d H:i:s', 'Y-m-d H:i'] as $format) {
        $date = DateTimeImmutable::createFromFormat($format, $value);
        $errors = DateTimeImmutable::getLastErrors();
        if ($date && ($errors === false || ((int) $errors['warning_count'] === 0 && (int) $errors['error_count'] === 0))
            && $date->format($format) === $value) {
            return $date->format('Y-m-d H:i:s');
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

function fleet_audit(PDO $pdo, int $actorId, string $entityType, int $entityId, string $action, array $after = [], string $reason = ''): void
{
    $q = $pdo->prepare('INSERT INTO fleet_audit_logs (event_uuid, entity_type, entity_id, action_code, actor_user_id, result, after_json, reason, ip_address, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $q->execute([
        fleet_uuid(), $entityType, $entityId, $action, $actorId, 'success',
        $after ? json_encode($after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : null,
        $reason !== '' ? mb_substr($reason, 0, 1000, 'UTF-8') : null,
        substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64) ?: null,
        fleet_now(),
    ]);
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
    if (count($passengerNames) > 30) throw new RuntimeException('حداکثر ۳۰ مسافر در هر درخواست مجاز است.');
    $purpose = trim((string) ($input['purpose'] ?? ''));
    $origin = trim((string) ($input['origin'] ?? ''));
    $destination = trim((string) ($input['destination'] ?? ''));
    if ($purpose === '' || $origin === '' || $destination === '') throw new RuntimeException('علت سفر، مبدأ و مقصد الزامی هستند.');
    $purpose = mb_substr($purpose, 0, 500, 'UTF-8');
    $origin = mb_substr($origin, 0, 500, 'UTF-8');
    $destination = mb_substr($destination, 0, 500, 'UTF-8');
    $orgId = (int) ($user['org_unit_id'] ?? 0);
    if ($orgId <= 0) {
        $userOrg = db()->prepare('SELECT org_unit_id FROM users WHERE id = ? AND is_active = 1 LIMIT 1');
        $userOrg->execute([(int) $user['id']]);
        $orgId = (int) ($userOrg->fetchColumn() ?: 0);
    }
    $orgId = $orgId > 0 ? $orgId : null;
    $orgName = null;
    if ($orgId) {
        $oq = db()->prepare('SELECT name FROM org_units WHERE id = ? AND is_active = 1 LIMIT 1');
        $oq->execute([$orgId]);
        $orgName = $oq->fetchColumn() ?: null;
    }
    [$priority, $ruleVersion] = fleet_priority_snapshot($orgId, $urgency);
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $requestNo = 'FL-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
        $q = $pdo->prepare('INSERT INTO fleet_requests (request_no, requester_user_id, requester_name_snapshot, org_unit_id, org_unit_name_snapshot, priority_snapshot, priority_rule_version, urgency, required_at, return_required, return_at, purpose, passenger_count, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $q->execute([$requestNo, (int) $user['id'], (string) ($user['full_name'] ?? $user['username']), $orgId, $orgName, $priority, $ruleVersion, $urgency, $requiredAt, $returnRequired, $returnAt, $purpose, count($passengerNames), 'submitted']);
        $requestId = (int) $pdo->lastInsertId();
        $originGeo = trim((string) ($input['origin_geo_ref'] ?? ''));
        $destGeo = trim((string) ($input['destination_geo_ref'] ?? ''));
        if ($destGeo === '' || !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[1-5][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i', $destGeo)) {
            throw new RuntimeException('برای ثبت درخواست، مقصد باید از فهرست مقصدهای ثبت‌شده انتخاب شود.');
        }
        $destCheck = $pdo->prepare('SELECT id FROM fleet_destinations WHERE geo_ref = ? AND is_active = 1 LIMIT 1');
        $destCheck->execute([$destGeo]);
        if (!$destCheck->fetchColumn()) throw new RuntimeException('مقصد انتخاب‌شده فعال یا ثبت‌شده نیست.');
        if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[1-5][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i', $originGeo)) {
            throw new RuntimeException('مبدأ باید از فهرست نقاط مکانی ثبت‌شده انتخاب شود.');
        }
        if ($originGeo === $destGeo) throw new RuntimeException('مبدأ و مقصد نمی‌توانند یک نقطه مکانی باشند.');
        $originCheck = $pdo->prepare('SELECT id FROM fleet_destinations WHERE geo_ref = ? AND is_active = 1 LIMIT 1');
        $originCheck->execute([$originGeo]);
        if (!$originCheck->fetchColumn()) throw new RuntimeException('مبدأ انتخاب‌شده در فهرست نقاط مکانی فعال ثبت نشده است.');
        $readWaypoints = static function (string $key) use ($input): array {
            $raw = $input[$key] ?? [];
            if (!is_array($raw)) throw new RuntimeException('فهرست توقف‌های میانی معتبر نیست.');
            $values = [];
            foreach ($raw as $rawValue) {
                if (!is_scalar($rawValue)) throw new RuntimeException('مقدار یکی از توقف‌های میانی معتبر نیست.');
                $value = strtolower(trim((string) $rawValue));
                if ($value !== '') $values[] = $value;
            }
            if (count($values) > 3 || count($values) !== count(array_unique($values))) throw new RuntimeException('برای هر مسیر حداکثر سه توقف میانی یکتا مجاز است.');
            foreach ($values as $value) {
                if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[1-5][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $value)) throw new RuntimeException('شناسه یکی از توقف‌های میانی معتبر نیست.');
            }
            return $values;
        };
        $outboundWaypoints = $readWaypoints('outbound_waypoints');
        $returnWaypoints = $returnRequired ? $readWaypoints('return_waypoints') : [];
        $allWaypoints = array_merge($outboundWaypoints, $returnWaypoints);
        if (in_array($originGeo, $allWaypoints, true) || in_array($destGeo, $allWaypoints, true)) {
            throw new RuntimeException('توقف میانی نباید با مبدأ یا مقصد نهایی یکسان باشد.');
        }
        $waypointTitles = fleet_request_geo_labels($pdo, $allWaypoints);
        $stopRows = [];
        $sequence = 1;
        $stopRows[] = ['sequence_no' => $sequence++, 'stop_type' => 'pickup', 'geo_ref' => $originGeo, 'target_at' => $requiredAt, 'notes' => $origin];
        foreach ($outboundWaypoints as $waypointGeo) {
            $stopRows[] = ['sequence_no' => $sequence++, 'stop_type' => 'waypoint', 'geo_ref' => $waypointGeo, 'target_at' => null, 'notes' => $waypointTitles[$waypointGeo]];
        }
        $stopRows[] = ['sequence_no' => $sequence++, 'stop_type' => 'dropoff', 'geo_ref' => $destGeo, 'target_at' => null, 'notes' => $destination];
        if ($returnRequired) {
            $stopRows[] = ['sequence_no' => $sequence++, 'stop_type' => 'pickup', 'geo_ref' => $destGeo, 'target_at' => $returnAt, 'notes' => $destination];
            foreach ($returnWaypoints as $waypointGeo) {
                $stopRows[] = ['sequence_no' => $sequence++, 'stop_type' => 'waypoint', 'geo_ref' => $waypointGeo, 'target_at' => null, 'notes' => $waypointTitles[$waypointGeo]];
            }
            $stopRows[] = ['sequence_no' => $sequence++, 'stop_type' => 'dropoff', 'geo_ref' => $originGeo, 'target_at' => null, 'notes' => $origin];
        }
        fleet_validate_request_stop_sequence($stopRows, (bool) $returnRequired);
        $sq = $pdo->prepare('INSERT INTO fleet_request_stops (request_id, sequence_no, stop_type, geo_ref, target_at, notes) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($stopRows as $stopRow) {
            $sq->execute([$requestId, (int) $stopRow['sequence_no'], (string) $stopRow['stop_type'], (string) $stopRow['geo_ref'], $stopRow['target_at'], (string) $stopRow['notes']]);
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
    $code = strtoupper(trim((string) ($input['vehicle_code'] ?? '')));
    $plate = trim((string) ($input['plate_number'] ?? ''));
    $type = trim((string) ($input['vehicle_type'] ?? ''));
    $seat = max(1, min(60, (int) ($input['seat_capacity'] ?? 0)));
    $operational = max(1, min($seat, (int) ($input['operational_capacity'] ?? $seat)));
    if (!preg_match('/^[A-Z0-9_-]{2,40}$/', $code) || $plate === '' || $type === '') throw new RuntimeException('کد خودرو، پلاک و نوع خودرو الزامی است.');
    $plateKey = mb_strtoupper(preg_replace('/\\s+/u', '', $plate) ?? $plate, 'UTF-8');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('INSERT INTO fleet_vehicles (vehicle_code, plate_number, plate_number_key, vehicle_type, make, model, model_year, seat_capacity, operational_capacity, status, notes, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $q->execute([$code, mb_substr($plate, 0, 40, 'UTF-8'), mb_substr($plateKey, 0, 40, 'UTF-8'), mb_substr($type, 0, 40, 'UTF-8'), mb_substr(trim((string) ($input['make'] ?? '')), 0, 100, 'UTF-8') ?: null, mb_substr(trim((string) ($input['model'] ?? '')), 0, 100, 'UTF-8') ?: null, (int) ($input['model_year'] ?? 0) ?: null, $seat, $operational, 'active', mb_substr(trim((string) ($input['notes'] ?? '')), 0, 1000, 'UTF-8') ?: null, (int) $user['id']]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO fleet_vehicle_status_history (vehicle_id, status, started_at, note, changed_by) VALUES (?, 'active', NOW(), 'ثبت اولیه خودرو', ?)")->execute([$id, (int) $user['id']]);
        fleet_audit($pdo, (int) $user['id'], 'vehicle', $id, 'vehicle_created', ['vehicle_code' => $code, 'plate_number' => $plate, 'operational_capacity' => $operational]);
        $pdo->commit();
        return $id;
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
    $passengerQ = $pdo->prepare("SELECT COUNT(*) FROM fleet_passenger_itinerary WHERE mission_leg_id=? AND status<>'alighted'");
    $passengerQ->execute([(int) $assignment['mission_leg_id']]);
    $passengerCount = (int) $passengerQ->fetchColumn();
    $restrictedQ = $pdo->prepare("SELECT DISTINCT d.id FROM fleet_mission_stops s JOIN fleet_destinations d ON d.geo_ref=s.geo_ref WHERE s.mission_leg_id=? AND d.is_active=1 AND d.is_restricted=1");
    $restrictedQ->execute([(int) $assignment['mission_leg_id']]);
    $restrictedIds = array_map('intval', $restrictedQ->fetchAll(PDO::FETCH_COLUMN));
    $driversQ = $pdo->prepare("SELECT d.id AS driver_id, d.default_vehicle_id AS vehicle_id, u.full_name, v.vehicle_code, v.plate_number, v.operational_capacity FROM fleet_drivers d JOIN users u ON u.id=d.user_id JOIN fleet_vehicles v ON v.id=d.default_vehicle_id WHERE d.is_active=1 AND u.is_active=1 AND v.is_active=1 AND v.status='active' AND v.operational_capacity>=? AND d.id<>? ORDER BY u.full_name LIMIT 100");
    $driversQ->execute([$passengerCount, (int) $assignment['driver_id']]);
    $candidates = [];
    foreach ($driversQ->fetchAll(PDO::FETCH_ASSOC) as $candidate) {
        if (substr((string) $assignment['starts_at'], 0, 10) === date('Y-m-d')) {
            $presence = $pdo->prepare("SELECT status FROM fleet_driver_presence WHERE driver_id=? AND work_date=DATE(?)");
            $presence->execute([(int) $candidate['driver_id'], $assignment['starts_at']]);
            if ($presence->fetchColumn() !== 'present') continue;
        }
        $driverConflict = $pdo->prepare("SELECT id FROM fleet_driver_reservations WHERE driver_id=? AND status IN ('active','confirmed') AND starts_at<? AND ends_at>? LIMIT 1");
        $driverConflict->execute([(int) $candidate['driver_id'], $assignment['ends_at'], $assignment['starts_at']]);
        if ($driverConflict->fetchColumn()) continue;
        $vehicleConflict = $pdo->prepare("SELECT id FROM fleet_vehicle_reservations WHERE vehicle_id=? AND status IN ('active','confirmed') AND starts_at<? AND ends_at>? LIMIT 1");
        $vehicleConflict->execute([(int) $candidate['vehicle_id'], $assignment['ends_at'], $assignment['starts_at']]);
        if ($vehicleConflict->fetchColumn()) continue;
        $allowed = true;
        foreach ($restrictedIds as $destinationId) {
            $permission = $pdo->prepare('SELECT COUNT(*) FROM fleet_driver_destination_permissions WHERE driver_id=? AND destination_id=? AND is_active=1 AND valid_from<=? AND (valid_until IS NULL OR valid_until>=?)');
            $permission->execute([(int) $candidate['driver_id'], $destinationId, $assignment['starts_at'], $assignment['ends_at']]);
            if ((int) $permission->fetchColumn() === 0) { $allowed = false; break; }
        }
        if ($allowed) $candidates[] = $candidate;
        if (count($candidates) >= 10) break;
    }
    return $candidates;
}

function fleet_reassign_assignment(array $user, int $assignmentId, int $driverId, string $reason): void
{
    if (!user_can($user, 'fleet.dispatch.assign') || !user_can($user, 'fleet.dispatch.approve')) throw new RuntimeException('مجوز تغییر تخصیص راننده را ندارید.');
    if ($assignmentId <= 0 || $driverId <= 0 || trim($reason) === '') throw new RuntimeException('تخصیص، راننده جایگزین و علت تغییر الزامی است.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $assignmentQ = $pdo->prepare("SELECT a.*, l.mission_id FROM fleet_assignments a JOIN fleet_mission_legs l ON l.id=a.mission_leg_id JOIN fleet_missions m ON m.id=l.mission_id WHERE a.id=? AND m.status IN ('assigned','in_progress') FOR UPDATE");
        $assignmentQ->execute([$assignmentId]);
        $assignment = $assignmentQ->fetch(PDO::FETCH_ASSOC);
        if (!$assignment || $assignment['status'] !== 'approved') throw new RuntimeException('فقط تخصیص تأییدشده‌ای که هنوز شروع نشده قابل جایگزینی است.');
        if ((int) $assignment['driver_id'] === $driverId) throw new RuntimeException('راننده انتخاب‌شده همان راننده فعلی است.');
        $driverQ = $pdo->prepare('SELECT d.default_vehicle_id, d.is_active, u.is_active AS user_active FROM fleet_drivers d JOIN users u ON u.id=d.user_id WHERE d.id=? FOR UPDATE');
        $driverQ->execute([$driverId]);
        $driver = $driverQ->fetch(PDO::FETCH_ASSOC);
        if (!$driver || (int) $driver['is_active'] !== 1 || (int) $driver['user_active'] !== 1) throw new RuntimeException('راننده جایگزین فعال نیست.');
        $vehicleId = (int) $driver['default_vehicle_id'];
        $vehicleQ = $pdo->prepare("SELECT operational_capacity FROM fleet_vehicles WHERE id=? AND is_active=1 AND status='active' FOR UPDATE");
        $vehicleQ->execute([$vehicleId]);
        $capacity = $vehicleQ->fetchColumn();
        $passengerQ = $pdo->prepare("SELECT COUNT(*) FROM fleet_passenger_itinerary WHERE mission_leg_id=? AND status<>'alighted'");
        $passengerQ->execute([(int) $assignment['mission_leg_id']]);
        $passengerCount = (int) $passengerQ->fetchColumn();
        if ($capacity === false || (int) $capacity < $passengerCount) throw new RuntimeException('خودروی ثابت راننده جایگزین ظرفیت کافی یا وضعیت فعال ندارد.');
        if (substr((string) $assignment['starts_at'], 0, 10) === date('Y-m-d')) {
            $presence = $pdo->prepare("SELECT status FROM fleet_driver_presence WHERE driver_id=? AND work_date=DATE(?) FOR UPDATE");
            $presence->execute([$driverId, $assignment['starts_at']]);
            if ($presence->fetchColumn() !== 'present') throw new RuntimeException('راننده جایگزین برای امروز حاضر ثبت نشده است.');
        }
        foreach ([['fleet_driver_reservations','driver_id',$driverId],['fleet_vehicle_reservations','vehicle_id',$vehicleId]] as [$table,$column,$id]) {
            $conflict = $pdo->prepare("SELECT id FROM $table WHERE $column=? AND status IN ('active','confirmed') AND starts_at<? AND ends_at>? LIMIT 1 FOR UPDATE");
            $conflict->execute([$id, $assignment['ends_at'], $assignment['starts_at']]);
            if ($conflict->fetchColumn()) throw new RuntimeException('راننده یا خودروی جایگزین رزرو متعارض دارد.');
        }
        $restrictedQ = $pdo->prepare("SELECT DISTINCT d.id FROM fleet_mission_stops s JOIN fleet_destinations d ON d.geo_ref=s.geo_ref WHERE s.mission_leg_id=? AND d.is_active=1 AND d.is_restricted=1");
        $restrictedQ->execute([(int) $assignment['mission_leg_id']]);
        foreach (array_map('intval', $restrictedQ->fetchAll(PDO::FETCH_COLUMN)) as $destinationId) {
            $permission = $pdo->prepare('SELECT COUNT(*) FROM fleet_driver_destination_permissions WHERE driver_id=? AND destination_id=? AND is_active=1 AND valid_from<=? AND (valid_until IS NULL OR valid_until>=?)');
            $permission->execute([$driverId, $destinationId, $assignment['starts_at'], $assignment['ends_at']]);
            if ((int) $permission->fetchColumn() === 0) throw new RuntimeException('راننده جایگزین مجوز یکی از مقصدهای محدود مأموریت را ندارد.');
        }
        $oldDriverReservation = (int) $assignment['driver_reservation_id'];
        $oldVehicleReservation = (int) $assignment['vehicle_reservation_id'];
        $driverReservation = $pdo->prepare("INSERT INTO fleet_driver_reservations (driver_id, starts_at, ends_at, reservation_type, status, source_type, source_id, note, created_by) VALUES (?, ?, ?, 'mission', 'active', 'mission', ?, ?, ?)");
        $driverReservation->execute([$driverId, $assignment['starts_at'], $assignment['ends_at'], (int) $assignment['mission_id'], 'جایگزینی راننده تخصیص ' . $assignmentId, (int) $user['id']]);
        $newDriverReservationId = (int) $pdo->lastInsertId();
        $vehicleReservation = $pdo->prepare("INSERT INTO fleet_vehicle_reservations (vehicle_id, starts_at, ends_at, reservation_type, status, source_type, source_id, note, created_by) VALUES (?, ?, ?, 'mission', 'active', 'mission', ?, ?, ?)");
        $vehicleReservation->execute([$vehicleId, $assignment['starts_at'], $assignment['ends_at'], (int) $assignment['mission_id'], 'جایگزینی خودرو تخصیص ' . $assignmentId, (int) $user['id']]);
        $newVehicleReservationId = (int) $pdo->lastInsertId();
        $pdo->prepare('UPDATE fleet_assignments SET driver_id=?, vehicle_id=?, driver_reservation_id=?, vehicle_reservation_id=?, approved_by=?, approved_at=NOW() WHERE id=?')->execute([$driverId, $vehicleId, $newDriverReservationId, $newVehicleReservationId, (int) $user['id'], $assignmentId]);
        $pdo->prepare("UPDATE fleet_driver_reservations SET status='cancelled', note=LEFT(CONCAT(COALESCE(note,''), ' | جایگزینی: ', ?), 500) WHERE id=?")->execute([mb_substr(trim($reason),0,450,'UTF-8'), $oldDriverReservation]);
        $pdo->prepare("UPDATE fleet_vehicle_reservations SET status='cancelled', note=CONCAT(COALESCE(note,''), ' | جایگزینی: ', ?) WHERE id=?")->execute([mb_substr(trim($reason),0,450,'UTF-8'), $oldVehicleReservation]);
        fleet_audit($pdo, (int) $user['id'], 'assignment', $assignmentId, 'assignment_driver_replaced', ['from_driver_id' => (int) $assignment['driver_id'], 'to_driver_id' => $driverId, 'from_vehicle_id' => (int) $assignment['vehicle_id'], 'to_vehicle_id' => $vehicleId], $reason);
        $requests = $pdo->prepare("SELECT request_id FROM fleet_mission_requests WHERE mission_id=? AND status='active' ORDER BY request_id");
        $requests->execute([(int) $assignment['mission_id']]);
        foreach ($requests->fetchAll(PDO::FETCH_COLUMN) as $requestId) {
            $statusQ = $pdo->prepare('SELECT status FROM fleet_requests WHERE id=?');
            $statusQ->execute([(int) $requestId]);
            $status = (string) ($statusQ->fetchColumn() ?: 'assigned');
            fleet_request_event($pdo, (int) $requestId, (int) $user['id'], 'assignment_driver_replaced', $status, $status, 'راننده/خودروی تخصیص‌یافته با تأیید مسئول ناوگان تغییر کرد.', ['assignment_id' => $assignmentId, 'driver_id' => $driverId, 'vehicle_id' => $vehicleId]);
        }
        $pdo->commit();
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

function fleet_request_rows(array $user, string $view = 'own'): array
{
    $ownOnly = !user_can_any($user, ['fleet.request.view_all', 'fleet.dispatch.view']);
    $sql = 'SELECT r.*, (SELECT COUNT(*) FROM fleet_request_passengers p WHERE p.request_id = r.id) AS passenger_total, (SELECT s.notes FROM fleet_request_stops s WHERE s.request_id = r.id AND s.stop_type = \'pickup\' ORDER BY s.sequence_no ASC LIMIT 1) AS origin_snapshot, (SELECT s.notes FROM fleet_request_stops s WHERE s.request_id = r.id AND s.stop_type = \'dropoff\' ORDER BY s.sequence_no ASC LIMIT 1) AS destination_snapshot FROM fleet_requests r';
    $params = [];
    if ($ownOnly || $view === 'own') {
        $sql .= ' WHERE r.requester_user_id = ?';
        $params[] = (int) $user['id'];
    }
    $sql .= ' ORDER BY r.priority_snapshot ASC, r.created_at ASC, r.required_at ASC LIMIT 250';
    $q = db()->prepare($sql);
    $q->execute($params);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Validate request stops against active fleet destinations or public OSM places.
 * Private home points are intentionally excluded from ordinary request routing.
 */
function fleet_request_geo_refs_resolved(PDO $pdo, array $geoRefs): bool
{
    $refs = array_values(array_unique(array_filter(array_map(
        static fn($ref): string => strtolower(trim((string) $ref)),
        $geoRefs
    ), static fn(string $ref): bool => $ref !== '')));
    if (count($refs) < 2) return false;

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
    $pdo->beginTransaction();
    try {
    $rq = $pdo->prepare('SELECT * FROM fleet_requests WHERE id = ? FOR UPDATE');
    $rq->execute([$requestId]);
    $request = $rq->fetch(PDO::FETCH_ASSOC);
    if (!$request || !in_array($request['status'], ['submitted', 'approved'], true)) throw new RuntimeException('درخواست برای تخصیص آماده نیست.');
    $start = (string) $request['required_at'];
    if ($start <= fleet_now()) throw new RuntimeException('زمان درخواست گذشته است؛ زمان درخواست را اصلاح کنید.');
    $end = $request['return_required'] && !empty($request['return_at']) ? (string) $request['return_at'] : date('Y-m-d H:i:s', strtotime($start . ' + 120 minutes'));
    if ($end <= $start) $end = date('Y-m-d H:i:s', strtotime($start . ' + 120 minutes'));
    $passengers = (int) $request['passenger_count'];
    $stopsQ = $pdo->prepare('SELECT sequence_no, stop_type, geo_ref, notes FROM fleet_request_stops WHERE request_id = ? ORDER BY sequence_no');
    $stopsQ->execute([$requestId]);
    $requestStops = $stopsQ->fetchAll(PDO::FETCH_ASSOC);
    fleet_validate_request_stop_sequence($requestStops, (bool) $request['return_required']);
    $geoRefs = array_values(array_filter(array_map(static fn(array $stop): string => (string) $stop['geo_ref'], $requestStops)));
    $geoRefsResolved = fleet_request_geo_refs_resolved($pdo, $geoRefs);
    $routeResult = null;
    $routeStatus = 'unresolved';
    if ($geoRefsResolved && count($geoRefs) >= 2) {
        $routeStatus = 'not_configured';
        if (function_exists('fleet_geo_configured') && fleet_geo_configured()) {
            try {
                $routeResult = fleet_geo_route_vehicle($geoRefs, 'auto');
                $routeStatus = 'ok';
            } catch (Throwable $routeError) {
                $routeStatus = 'unavailable';
                error_log('[fleet] route feasibility unavailable for request ' . $requestId . ': ' . $routeError->getMessage());
            }
        }
    }
    $driversQ = $pdo->query("SELECT d.id AS driver_id, d.user_id, d.default_vehicle_id, v.vehicle_code, v.plate_number, v.seat_capacity, v.operational_capacity, u.full_name FROM fleet_drivers d JOIN fleet_vehicles v ON v.id = d.default_vehicle_id JOIN users u ON u.id = d.user_id WHERE d.is_active = 1 AND v.is_active = 1 AND v.status = 'active' AND u.is_active = 1 ORDER BY d.id");
    $drivers = $driversQ->fetchAll(PDO::FETCH_ASSOC);
    $missionNo = 'FM-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
        $mq = $pdo->prepare("INSERT INTO fleet_missions (mission_no, status, planned_start, planned_end, created_by, dispatcher_note) VALUES (?, 'planning', ?, ?, ?, ?)");
        $mq->execute([$missionNo, $start, $end, (int) $user['id'], 'پیشنهاد تخصیص برای درخواست ' . $request['request_no']]);
        $missionId = (int) $pdo->lastInsertId();
        $linkProposal = $pdo->prepare("INSERT INTO fleet_mission_requests (mission_id, request_id, status) VALUES (?, ?, 'proposed')");
        $linkProposal->execute([$missionId, $requestId]);
        $lq = $pdo->prepare("INSERT INTO fleet_mission_legs (mission_id, sequence_no, status, planned_start, planned_end) VALUES (?, 1, 'planned', ?, ?)");
        $lq->execute([$missionId, $start, $end]);
        $legId = (int) $pdo->lastInsertId();
        $insert = $pdo->prepare('INSERT INTO fleet_assignment_candidates (mission_id, driver_id, vehicle_id, score, algorithm_version, eligible, rejection_codes_json, explanation_json, generated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($drivers as $driver) {
            $reasons = [];
            if (!$geoRefsResolved) {
                $reasons[] = 'route_point_unresolved_or_unregistered';
            }
            if ($routeStatus !== 'ok') {
                // A vehicle assignment must never be marked eligible without a
                // successful route calculation. Capacity-only fallback is not safe.
                $reasons[] = 'route_feasibility_unverified';
            } elseif ((float) ($routeResult['duration_s'] ?? 0) > max(0, strtotime($end) - strtotime($start))) {
                $reasons[] = 'route_duration_exceeds_window';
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
            if ($geoRefs) {
                $marks = implode(',', array_fill(0, count($geoRefs), '?'));
                $destQ = $pdo->prepare("SELECT id, title FROM fleet_destinations WHERE geo_ref IN ($marks) AND is_restricted = 1 AND is_active = 1");
                $destQ->execute($geoRefs);
                foreach ($destQ->fetchAll(PDO::FETCH_ASSOC) as $dest) {
                    $perm = $pdo->prepare('SELECT COUNT(*) FROM fleet_driver_destination_permissions WHERE driver_id = ? AND destination_id = ? AND is_active = 1 AND valid_from <= ? AND (valid_until IS NULL OR valid_until >= ?)');
                    $perm->execute([(int) $driver['driver_id'], (int) $dest['id'], $start, $end]);
                    if ((int) $perm->fetchColumn() === 0) $reasons[] = 'restricted_destination:' . (int) $dest['id'];
                }
            }
            $score = max(0, ((int) $driver['operational_capacity'] - $passengers) * 1000 + ((int) $driver['seat_capacity'] - (int) $driver['operational_capacity']) * 10);
            $explanation = [
                'capacity_fit' => $score,
                'passenger_count' => $passengers,
                'start' => $start,
                'end' => $end,
                'route_status' => $routeStatus,
                'route_distance_m' => $routeResult['distance_m'] ?? null,
                'route_duration_s' => $routeResult['duration_s'] ?? null,
                'route_score' => null,
                'note' => $routeStatus === 'ok'
                    ? 'زمان رانندگی مسیر با موتور خودرو محاسبه و فقط در صورت عبور از پنجره زمانی رد می‌شود؛ توقف و زمان سوار/پیاده‌شدن جداگانه در این برآورد نیست و رتبه‌بندی راننده هنوز به موقعیت زنده خودرو وابسته است.'
                    : 'سرویس مسیر در دسترس یا پیکربندی نیست؛ این گزینه به‌دلیل نامشخص‌بودن امکان‌پذیری مسیر غیرقابل‌تأیید است.'
            ];
            $insert->execute([$missionId, (int) $driver['driver_id'], (int) $driver['default_vehicle_id'], $score, 'fleet-v2-route-feasibility', $reasons ? 0 : 1, $reasons ? json_encode($reasons, JSON_UNESCAPED_UNICODE) : null, json_encode($explanation, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), fleet_now()]);
        }
        fleet_audit($pdo, (int) $user['id'], 'mission', $missionId, 'assignment_candidates_generated', ['request_id' => $requestId, 'candidate_count' => count($drivers)]);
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
                    || (string) ($stop['geo_ref'] ?? '') !== (string) ($firstStop['geo_ref'] ?? '')
                    || trim((string) $stop['notes']) !== trim((string) $firstStop['notes'])) {
                    throw new RuntimeException('مبدأ، مقصد یا ترتیب توقف‌های درخواست‌ها یکسان نیست؛ تجمیع ایمن انجام نشد.');
                }
            }
            foreach ($stops as $stop) {
                if (!empty($stop['geo_ref'])) $allGeoRefs[] = (string) $stop['geo_ref'];
                if ($stop['stop_type'] === 'dropoff') $dropoffGeoRefs[] = trim((string) ($stop['geo_ref'] ?? ''));
            }
            $passengerTotal += (int) $request['passenger_count'];
        }
        if ($passengerTotal > 60) throw new RuntimeException('تعداد مسافران گروه از سقف ظرفیت قابل پشتیبانی ناوگان بیشتر است.');
        $destCheck = $pdo->prepare('SELECT id FROM fleet_destinations WHERE geo_ref = ? AND is_active = 1 LIMIT 1');
        foreach ($dropoffGeoRefs as $dropoffGeo) {
            if ($dropoffGeo === '') throw new RuntimeException('یکی از توقف‌های مقصد گروه شناسه مکانی ندارد.');
            $destCheck->execute([$dropoffGeo]);
            if (!$destCheck->fetchColumn()) throw new RuntimeException('یکی از مقصدهای گروه در فهرست مقصدهای فعال ثبت نشده است.');
        }
        $end = $returnRequired && $returnAt ? (string) $returnAt : date('Y-m-d H:i:s', strtotime($start . ' + 120 minutes'));
        if ($end <= $start) throw new RuntimeException('بازه زمانی مأموریت گروه معتبر نیست.');
        $allGeoRefs = array_values(array_unique($allGeoRefs));
        if (!fleet_request_geo_refs_resolved($pdo, $allGeoRefs)) {
            throw new RuntimeException('یکی از نقاط مسیر گروه در مقصدهای فعال ناوگان یا مکان‌های عمومی نقشه ثبت نشده است.');
        }
        $routeGeoRefs = array_values(array_filter(array_map(
            static fn(array $stop): string => (string) $stop['geo_ref'],
            $firstStops
        )));
        $routeResult = null;
        $routeStatus = 'unresolved';
        if (count($routeGeoRefs) >= 2) {
            $routeStatus = 'not_configured';
            if (function_exists('fleet_geo_configured') && fleet_geo_configured()) {
                try {
                    $routeResult = fleet_geo_route_vehicle($routeGeoRefs, 'auto');
                    $routeStatus = 'ok';
                } catch (Throwable $routeError) {
                    $routeStatus = 'unavailable';
                    error_log('[fleet] route feasibility unavailable for grouped requests ' . implode(',', $requestIds) . ': ' . $routeError->getMessage());
                }
            }
        }
        $drivers = $pdo->query("SELECT d.id AS driver_id, d.default_vehicle_id, v.vehicle_code, v.plate_number, v.seat_capacity, v.operational_capacity, u.full_name FROM fleet_drivers d JOIN fleet_vehicles v ON v.id = d.default_vehicle_id JOIN users u ON u.id = d.user_id WHERE d.is_active = 1 AND v.is_active = 1 AND v.status = 'active' AND u.is_active = 1 ORDER BY d.id")->fetchAll(PDO::FETCH_ASSOC);
        $missionNo = 'FM-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
        $mq = $pdo->prepare("INSERT INTO fleet_missions (mission_no, status, planned_start, planned_end, created_by, dispatcher_note) VALUES (?, 'planning', ?, ?, ?, ?)");
        $mq->execute([$missionNo, $start, $end, (int) $user['id'], 'پیشنهاد تجمیع درخواست‌ها: ' . implode(',', $requestIds)]);
        $missionId = (int) $pdo->lastInsertId();
        $link = $pdo->prepare("INSERT INTO fleet_mission_requests (mission_id, request_id, status) VALUES (?, ?, 'proposed')");
        foreach ($requestIds as $requestId) $link->execute([$missionId, $requestId]);
        $leg = $pdo->prepare("INSERT INTO fleet_mission_legs (mission_id, sequence_no, status, planned_start, planned_end) VALUES (?, 1, 'planned', ?, ?)");
        $leg->execute([$missionId, $start, $end]);
        $candidateInsert = $pdo->prepare('INSERT INTO fleet_assignment_candidates (mission_id, driver_id, vehicle_id, score, algorithm_version, eligible, rejection_codes_json, explanation_json, generated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($drivers as $driver) {
            $reasons = [];
            if ((int) $driver['operational_capacity'] < $passengerTotal) $reasons[] = 'capacity';
            if ($routeStatus !== 'ok') {
                // Shared-route dispatch must fail closed: without a successful
                // vehicle-routing result, route feasibility cannot be asserted.
                $reasons[] = 'route_feasibility_unverified';
            } elseif ((float) ($routeResult['duration_s'] ?? 0) > max(0, strtotime($end) - strtotime($start))) {
                $reasons[] = 'route_duration_exceeds_window';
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
            if ($allGeoRefs) {
                $marks = implode(',', array_fill(0, count($allGeoRefs), '?'));
                $destinations = $pdo->prepare("SELECT id FROM fleet_destinations WHERE geo_ref IN ($marks) AND is_restricted = 1 AND is_active = 1");
                $destinations->execute($allGeoRefs);
                foreach ($destinations->fetchAll(PDO::FETCH_COLUMN) as $destinationId) {
                    $permission = $pdo->prepare('SELECT COUNT(*) FROM fleet_driver_destination_permissions WHERE driver_id = ? AND destination_id = ? AND is_active = 1 AND valid_from <= ? AND (valid_until IS NULL OR valid_until >= ?)');
                    $permission->execute([(int) $driver['driver_id'], (int) $destinationId, $start, $end]);
                    if ((int) $permission->fetchColumn() === 0) $reasons[] = 'restricted_destination:' . (int) $destinationId;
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
                'route_distance_m' => $routeResult['distance_m'] ?? null,
                'route_duration_s' => $routeResult['duration_s'] ?? null,
                'route_score' => null,
                'note' => $routeStatus === 'ok'
                    ? 'زمان رانندگی مسیر مشترک با موتور خودرو محاسبه و فقط در صورت عبور از پنجره زمانی رد می‌شود؛ زمان توقف و سوار/پیاده‌شدن جداگانه در این برآورد نیست و رتبه‌بندی راننده هنوز به موقعیت زنده خودرو وابسته است.'
                    : 'سرویس مسیر در دسترس یا پیکربندی نیست؛ پیشنهاد فعلی فقط بر ظرفیت و رزرو منابع تکیه دارد.'
            ];
            $candidateInsert->execute([$missionId, (int) $driver['driver_id'], (int) $driver['default_vehicle_id'], $score, 'fleet-v2-shared-route-feasibility', $reasons ? 0 : 1, $reasons ? json_encode(array_values(array_unique($reasons)), JSON_UNESCAPED_UNICODE) : null, json_encode($explanation, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), fleet_now()]);
        }
        fleet_audit($pdo, (int) $user['id'], 'mission', $missionId, 'shared_assignment_candidates_generated', ['request_ids' => $requestIds, 'passenger_count' => $passengerTotal, 'candidate_count' => count($drivers)]);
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
    $pdo->beginTransaction();
    try {
        $cq = $pdo->prepare('SELECT c.*, m.mission_no, m.planned_start, m.planned_end, l.id AS leg_id FROM fleet_assignment_candidates c JOIN fleet_missions m ON m.id = c.mission_id JOIN fleet_mission_legs l ON l.mission_id = m.id AND l.sequence_no = 1 WHERE c.id = ? FOR UPDATE');
        $cq->execute([$candidateId]);
        $candidate = $cq->fetch(PDO::FETCH_ASSOC);
        if (!$candidate || (int) $candidate['eligible'] !== 1 || $candidate['decision_status'] !== 'pending') throw new RuntimeException('پیشنهاد انتخاب‌شده معتبر یا قابل تأیید نیست.');
        $missionId = (int) $candidate['mission_id'];
        $requestQuery = $pdo->prepare("SELECT r.* FROM fleet_requests r JOIN fleet_mission_requests mr ON mr.request_id = r.id WHERE mr.mission_id = ? AND mr.status = 'proposed' ORDER BY r.id FOR UPDATE");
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
        foreach ($requests as $request) {
            $stops = $pdo->prepare('SELECT stop_type, geo_ref FROM fleet_request_stops WHERE request_id = ? ORDER BY sequence_no');
            $stops->execute([(int) $request['id']]);
            $rows = $stops->fetchAll(PDO::FETCH_ASSOC);
            fleet_validate_request_stop_sequence($rows, (bool) $request['return_required']);
            if ($baselineStops === null) {
                $baselineStops = $rows;
            } else {
                if (count($rows) !== count($baselineStops)) throw new RuntimeException('ساختار توقف‌های یکی از درخواست‌های گروه پس از پیشنهاد تغییر کرده است؛ پیشنهاد جدید بسازید.');
                foreach ($baselineStops as $stopIndex => $baselineStop) {
                    $currentStop = $rows[$stopIndex];
                    if ((int) $currentStop['sequence_no'] !== (int) $baselineStop['sequence_no']
                        || (string) $currentStop['stop_type'] !== (string) $baselineStop['stop_type']
                        || (string) ($currentStop['geo_ref'] ?? '') !== (string) ($baselineStop['geo_ref'] ?? '')) {
                        throw new RuntimeException('مسیر درخواست‌های گروه پس از پیشنهاد یکسان نمانده است؛ پیشنهاد جدید بسازید.');
                    }
                }
            }
            $dropoffGeos = [];
            foreach ($rows as $stop) {
                $stopGeo = trim((string) ($stop['geo_ref'] ?? ''));
                if ($stopGeo === '') throw new RuntimeException('یکی از توقف‌های درخواست شناسه مکانی ندارد.');
                $allGeoRefs[] = $stopGeo;
                if ($stop['stop_type'] === 'dropoff') $dropoffGeos[] = $stopGeo;
            }
            if (!$dropoffGeos) throw new RuntimeException('مقصد یکی از درخواست‌ها شناسه مکانی ندارد.');
            $destCheck = $pdo->prepare('SELECT id FROM fleet_destinations WHERE geo_ref = ? AND is_active = 1 LIMIT 1');
            foreach ($dropoffGeos as $dropoffGeo) {
                if ($dropoffGeo === '') throw new RuntimeException('یکی از توقف‌های مقصد شناسه مکانی ندارد.');
                $destCheck->execute([$dropoffGeo]);
                if (!$destCheck->fetchColumn()) throw new RuntimeException('یکی از مقصدهای درخواست در فهرست مقصدهای فعال نیست.');
            }
        }
        $allGeoRefs = array_values(array_unique($allGeoRefs));
        if (!fleet_request_geo_refs_resolved($pdo, $allGeoRefs)) {
            throw new RuntimeException('یکی از نقاط مسیر در مقصدهای فعال ناوگان یا مکان‌های عمومی نقشه ثبت نشده است.');
        }
        // Re-run the vehicle route at approval time. A candidate may have been
        // generated before the routing service became unavailable or before its
        // route graph/configuration changed; never approve from a stale snapshot.
        $approvalRouteGeoRefs = array_values(array_filter(array_map(
            static fn(array $stop): string => trim((string) ($stop['geo_ref'] ?? '')),
            $baselineStops ?? []
        )));
        if (count($approvalRouteGeoRefs) < 2 || !function_exists('fleet_geo_configured') || !fleet_geo_configured()) {
            throw new RuntimeException('موتور مسیریابی خودرو برای تأیید نهایی در دسترس یا پیکربندی نیست؛ پیشنهاد جدید را پس از رفع مشکل مسیر ایجاد کنید.');
        }
        try {
            $approvalRoute = fleet_geo_route_vehicle($approvalRouteGeoRefs, 'auto');
        } catch (Throwable $routeError) {
            error_log('[fleet] route feasibility unavailable during approval for mission ' . $missionId . ': ' . $routeError->getMessage());
            throw new RuntimeException('محاسبه مسیر خودرو هنگام تأیید ناموفق بود؛ تخصیص تا دسترس‌پذیری مجدد سرویس متوقف شد.');
        }
        if (!isset($approvalRoute['duration_s']) || !is_numeric($approvalRoute['duration_s'])
            || (float) $approvalRoute['duration_s'] < 0
            || (float) $approvalRoute['duration_s'] > max(0, strtotime($end) - strtotime($start))) {
            throw new RuntimeException('مسیر خودرو در زمان تأیید معتبر نیست یا در پنجره زمانی مأموریت جا نمی‌شود.');
        }
        foreach ($allGeoRefs as $geoRef) {
            $destQ = $pdo->prepare('SELECT id FROM fleet_destinations WHERE geo_ref = ? AND is_restricted = 1 AND is_active = 1');
            $destQ->execute([$geoRef]);
            foreach ($destQ->fetchAll(PDO::FETCH_COLUMN) as $destinationId) {
                $permission = $pdo->prepare('SELECT COUNT(*) FROM fleet_driver_destination_permissions WHERE driver_id = ? AND destination_id = ? AND is_active = 1 AND valid_from <= ? AND (valid_until IS NULL OR valid_until >= ?)');
                $permission->execute([$driverId, (int) $destinationId, $start, $end]);
                if ((int) $permission->fetchColumn() === 0) throw new RuntimeException('راننده مجوز ورود به یکی از مقصدهای محدود را ندارد.');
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
            $otherMissionQuery = $pdo->prepare("SELECT DISTINCT mission_id FROM fleet_mission_requests WHERE request_id = ? AND mission_id <> ? AND status = 'proposed'");
            $otherMissionQuery->execute([$requestId, $missionId]);
            foreach ($otherMissionQuery->fetchAll(PDO::FETCH_COLUMN) as $otherMissionId) {
                $pdo->prepare("UPDATE fleet_mission_requests SET status = 'rejected', detached_at = NOW(), decision_reason = 'یکی از درخواست‌های گروه در مأموریت دیگری تخصیص یافت' WHERE mission_id = ? AND status = 'proposed'")->execute([(int) $otherMissionId]);
                $pdo->prepare("UPDATE fleet_missions SET status = 'cancelled' WHERE id = ? AND status = 'planning'")->execute([(int) $otherMissionId]);
                $pdo->prepare("UPDATE fleet_assignment_candidates SET decision_status = 'rejected', decided_by = ?, decided_at = NOW() WHERE mission_id = ? AND decision_status = 'pending'")->execute([(int) $user['id'], (int) $otherMissionId]);
            }
        }
        $firstRequestId = (int) $requests[0]['id'];
        $stopQuery = $pdo->prepare('SELECT sequence_no, stop_type, geo_ref, target_at, notes FROM fleet_request_stops WHERE request_id = ? ORDER BY sequence_no');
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
            $insertStop->execute([(int) $candidate['leg_id'], $sequenceNo, (string) $stop['stop_type'], $stop['geo_ref'], $stop['target_at'], $stop['notes']]);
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
        $passengerQuery = $pdo->prepare('SELECT id FROM fleet_request_passengers WHERE request_id = ? ORDER BY id');
        $updatePassenger = $pdo->prepare('UPDATE fleet_request_passengers SET pickup_stop_id = ?, dropoff_stop_id = ? WHERE id = ? AND request_id = ?');
        $insertItinerary = $pdo->prepare("INSERT INTO fleet_passenger_itinerary (passenger_id, request_id, mission_id, mission_leg_id, pickup_mission_stop_id, dropoff_mission_stop_id, sequence_no, status) VALUES (?, ?, ?, ?, ?, ?, ?, 'planned')");
        foreach ($requests as $request) {
            $requestId = (int) $request['id'];
            $passengerQuery->execute([$requestId]);
            foreach ($passengerQuery->fetchAll(PDO::FETCH_COLUMN) as $passengerId) {
                $updatePassenger->execute([(int) $missionStopIds[1], (int) $missionStopIds[$firstDropoffSequence], (int) $passengerId, $requestId]);
                $insertItinerary->execute([(int) $passengerId, $requestId, $missionId, (int) $candidate['leg_id'], (int) $missionStopIds[1], (int) $missionStopIds[$firstDropoffSequence], 1]);
                if ($hasReturn) {
                    $insertItinerary->execute([(int) $passengerId, $requestId, $missionId, (int) $candidate['leg_id'], (int) $missionStopIds[$returnPickupSequence], (int) $missionStopIds[$lastDropoffSequence], 2]);
                }
            }
            $oldStatus = (string) $request['status'];
            $pdo->prepare("UPDATE fleet_requests SET status = 'assigned' WHERE id = ?")->execute([$requestId]);
            fleet_request_event($pdo, $requestId, (int) $user['id'], 'request_assigned', $oldStatus, 'assigned', $reason, ['mission_id' => $missionId, 'assignment_id' => $assignmentId, 'shared_request_count' => count($requests)]);
        }
        $pdo->prepare("UPDATE fleet_missions SET status = 'assigned' WHERE id = ?")->execute([$missionId]);
        $pdo->prepare("UPDATE fleet_mission_legs SET status = 'assigned' WHERE id = ?")->execute([(int) $candidate['leg_id']]);
        $pdo->prepare("UPDATE fleet_assignment_candidates SET decision_status = CASE WHEN id = ? THEN 'accepted' ELSE 'rejected' END, decided_by = ?, decided_at = NOW() WHERE mission_id = ? AND decision_status = 'pending'")->execute([$candidateId, (int) $user['id'], $missionId]);
        $approval = $pdo->prepare("INSERT INTO fleet_approvals (entity_type, entity_id, approval_type, decision, decided_by, decided_at, reason, metadata_json) VALUES ('assignment', ?, 'dispatch', 'approved', ?, ?, ?, ?)");
        $approval->execute([$assignmentId, (int) $user['id'], fleet_now(), mb_substr($reason, 0, 1000, 'UTF-8'), json_encode(['mission_id' => $missionId, 'request_ids' => $requestIds], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        fleet_audit($pdo, (int) $user['id'], 'assignment', $assignmentId, 'assignment_approved', ['mission_id' => $missionId, 'driver_id' => $driverId, 'vehicle_id' => $vehicleId, 'request_ids' => $requestIds], $reason);
        $pdo->commit();
        return $assignmentId;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function fleet_cancel_request(array $user, int $requestId, string $reason): void
{
    if (!user_can($user, 'fleet.request.cancel_own')) throw new RuntimeException('مجوز لغو درخواست را ندارید.');
    if (trim($reason) === '') throw new RuntimeException('علت لغو الزامی است.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT * FROM fleet_requests WHERE id = ? FOR UPDATE');
        $q->execute([$requestId]);
        $request = $q->fetch(PDO::FETCH_ASSOC);
        if (!$request) throw new RuntimeException('درخواست پیدا نشد.');
        if ((int) $request['requester_user_id'] !== (int) $user['id'] && !user_can($user, 'fleet.request.manage')) throw new RuntimeException('فقط درخواست‌کننده یا مسئول مجاز می‌تواند درخواست را لغو کند.');
        if (!in_array($request['status'], ['submitted', 'approved'], true)) throw new RuntimeException('این درخواست در وضعیت فعلی قابل لغو نیست.');
        $pdo->prepare("UPDATE fleet_requests SET status = 'cancelled', cancel_reason = ? WHERE id = ?")->execute([mb_substr($reason, 0, 500, 'UTF-8'), $requestId]);
        $proposalMissions = $pdo->prepare("SELECT DISTINCT mission_id FROM fleet_mission_requests WHERE request_id = ? AND status = 'proposed'");
        $proposalMissions->execute([$requestId]);
        foreach ($proposalMissions->fetchAll(PDO::FETCH_COLUMN) as $proposalMissionId) {
            $pdo->prepare("UPDATE fleet_mission_requests SET status = 'rejected', detached_at = NOW(), decision_reason = 'درخواست مرتبط لغو شد' WHERE mission_id = ? AND status = 'proposed'")->execute([(int) $proposalMissionId]);
            $pdo->prepare("UPDATE fleet_missions SET status = 'cancelled' WHERE id = ? AND status = 'planning'")->execute([(int) $proposalMissionId]);
            $pdo->prepare("UPDATE fleet_assignment_candidates SET decision_status = 'rejected', decided_by = ?, decided_at = NOW() WHERE mission_id = ? AND decision_status = 'pending'")->execute([(int) $user['id'], (int) $proposalMissionId]);
        }
        fleet_request_event($pdo, $requestId, (int) $user['id'], 'request_cancelled', (string) $request['status'], 'cancelled', $reason);
        fleet_audit($pdo, (int) $user['id'], 'request', $requestId, 'request_cancelled', ['status' => 'cancelled'], $reason);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}


function fleet_save_destination(array $user, array $input): int
{
    if (!user_can($user, 'fleet.destination.manage')) throw new RuntimeException('مجوز مدیریت مقصدها را ندارید.');
    $code = strtoupper(trim((string) ($input['destination_code'] ?? '')));
    $title = trim((string) ($input['title'] ?? ''));
    $type = trim((string) ($input['destination_type'] ?? 'other'));
    $geoRef = strtolower(trim((string) ($input['geo_ref'] ?? '')));
    if (!preg_match('/^[A-Z0-9_-]{2,40}$/', $code) || $title === '' || !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[1-5][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $geoRef)) {
        throw new RuntimeException('کد، عنوان و شناسه مکانی معتبر مقصد الزامی است.');
    }
    if (!function_exists('fleet_geo_configured') || !fleet_geo_configured()
        || !function_exists('fleet_geo_resolve_public')) {
        throw new RuntimeException('برای ثبت مقصد عمومی، سرویس مکانی باید در دسترس باشد.');
    }
    try {
        $publicPlace = fleet_geo_resolve_public([$geoRef]);
    } catch (Throwable $e) {
        error_log('[fleet] destination public-visibility validation failed: ' . $e->getMessage());
        throw new RuntimeException('عمومی‌بودن نقطه انتخاب‌شده قابل تأیید نیست؛ نقاط منزل خصوصی را نمی‌توان مقصد عمومی ثبت کرد.');
    }
    $publicItems = $publicPlace['items'] ?? [];
    if (!is_array($publicItems) || count($publicItems) !== 1
        || strtolower((string) ($publicItems[0]['geo_ref'] ?? '')) !== $geoRef) {
        throw new RuntimeException('نقطه انتخاب‌شده در نقشه عمومی نیست یا در محدوده مجاز قرار ندارد.');
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('INSERT INTO fleet_destinations (destination_code, title, destination_type, geo_ref, address_snapshot, notes, is_restricted, is_active, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?)');
        $q->execute([$code, mb_substr($title, 0, 190, 'UTF-8'), mb_substr($type, 0, 24, 'UTF-8'), $geoRef, mb_substr(trim((string) ($input['address_snapshot'] ?? '')), 0, 500, 'UTF-8') ?: null, mb_substr(trim((string) ($input['notes'] ?? '')), 0, 2000, 'UTF-8') ?: null, !empty($input['is_restricted']) ? 1 : 0, (int) $user['id']]);
        $id = (int) $pdo->lastInsertId();
        fleet_audit($pdo, (int) $user['id'], 'destination', $id, 'destination_created', ['code' => $code, 'restricted' => !empty($input['is_restricted'])]);
        $pdo->commit();
        return $id;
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
    $pdo->beginTransaction();
    try {
        $destinationCheck = $pdo->prepare('SELECT id FROM fleet_destinations WHERE geo_ref = ? AND is_active = 1 LIMIT 1');
        $destinationCheck->execute([$destinationGeo]);
        if (!$destinationCheck->fetchColumn()) {
            throw new RuntimeException('مقصد نهایی مرحله جدید باید در فهرست مقصدهای فعال ناوگان ثبت شده باشد.');
        }
        if (!fleet_request_geo_refs_resolved($pdo, [$handoverGeo, $destinationGeo])) {
            throw new RuntimeException('محل تحویل باید یک مقصد فعال ناوگان یا مکان عمومی معتبر روی نقشه باشد.');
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
            $futureItinerary = $pdo->prepare("SELECT COUNT(*) FROM fleet_passenger_itinerary WHERE passenger_id = ? AND sequence_no > ? AND status <> 'alighted'");
            $futureItinerary->execute([(int) $row['passenger_id'], (int) $row['sequence_no']]);
            if ((int) $futureItinerary->fetchColumn() > 0) throw new RuntimeException('برای این مسافر هنوز بخش سفر بعدی در برنامه فعلی باقی مانده است؛ انتقال فقط از آخرین بخش تعیین‌تکلیف‌نشده مجاز است.');
            $finalDestinationQ = $pdo->prepare('SELECT geo_ref FROM fleet_mission_stops WHERE id = ? AND mission_leg_id = ? LIMIT 1');
            $finalDestinationQ->execute([(int) $row['dropoff_mission_stop_id'], (int) $row['mission_leg_id']]);
            if ((string) $finalDestinationQ->fetchColumn() !== $destinationGeo) throw new RuntimeException('مقصد مرحله جایگزین باید با مقصد همین بخش از itinerary مسافر یکسان باشد.');
            $requestStopsQ = $pdo->prepare('SELECT sequence_no, stop_type, geo_ref FROM fleet_request_stops WHERE request_id = ? ORDER BY sequence_no');
            $requestStopsQ->execute([(int) $row['request_id']]);
            $requestStopRows = $requestStopsQ->fetchAll(PDO::FETCH_ASSOC);
            $startRequestSequence = 0;
            $destinationRequestSequence = 0;
            $legStartGeo = trim((string) ($row['from_leg_start_geo_ref'] ?? ''));
            foreach ($requestStopRows as $requestStopRow) {
                $requestSequence = (int) $requestStopRow['sequence_no'];
                if ($legStartGeo !== ''
                    && (string) $requestStopRow['geo_ref'] === $legStartGeo
                    && in_array($requestStopRow['stop_type'], ['pickup', 'waypoint'], true)) {
                    $startRequestSequence = max($startRequestSequence, $requestSequence);
                } elseif ($legStartGeo === '' && $startRequestSequence === 0 && $requestStopRow['stop_type'] === 'pickup') {
                    $startRequestSequence = $requestSequence;
                }
                if ($requestSequence > $startRequestSequence
                    && $requestStopRow['stop_type'] === 'dropoff'
                    && (string) $requestStopRow['geo_ref'] === $destinationGeo) {
                    $destinationRequestSequence = $requestSequence;
                    break;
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
        foreach ([$handoverGeo, $destinationGeo] as $transferGeo) {
            $restricted = $pdo->prepare('SELECT id FROM fleet_destinations WHERE geo_ref = ? AND is_restricted = 1 AND is_active = 1');
            $restricted->execute([$transferGeo]);
            foreach ($restricted->fetchAll(PDO::FETCH_COLUMN) as $destinationId) {
                $permission = $pdo->prepare('SELECT COUNT(*) FROM fleet_driver_destination_permissions WHERE driver_id = ? AND destination_id = ? AND is_active = 1 AND valid_from <= ? AND (valid_until IS NULL OR valid_until >= ?)');
                $permission->execute([$driverId, (int) $destinationId, $transferAt, $plannedEnd]);
                if ((int) $permission->fetchColumn() === 0) throw new RuntimeException('راننده جایگزین مجوز لازم برای یکی از نقاط محدود مرحله جدید را ندارد.');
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
            $pdo->prepare('UPDATE fleet_passenger_itinerary SET dropoff_mission_stop_id = ? WHERE id = ? AND status = \'boarded\'')->execute([$handoverStopId, (int) $fromRow['id']]);
            $seqQ = $pdo->prepare('SELECT COALESCE(MAX(sequence_no), 0) + 1 FROM fleet_passenger_itinerary WHERE passenger_id = ?');
            $seqQ->execute([(int) $fromRow['passenger_id']]);
            $itinerarySequence = (int) $seqQ->fetchColumn();
            $toItineraryInsert->execute([(int) $fromRow['passenger_id'], (int) $fromRow['request_id'], $missionId, $newLegId, $pickupStopId, $dropoffStopId, $itinerarySequence]);
            $toItineraryId = (int) $pdo->lastInsertId();
            $transferInsert->execute([(int) $fromRow['passenger_id'], (int) $fromRow['id'], $toItineraryId, $fromLegId, $newLegId, $fromAssignmentId, $newAssignmentId, $handoverGeo, $transferAt, mb_substr($reason, 0, 500, 'UTF-8'), mb_substr($condition, 0, 500, 'UTF-8') ?: null, (int) $user['id'], (int) $user['id']]);
            $transferId = (int) $pdo->lastInsertId();
            fleet_audit($pdo, (int) $user['id'], 'passenger_transfer', $transferId, 'passenger_transfer_approved_pending_driver_confirmation', ['mission_id' => $missionId, 'passenger_id' => (int) $fromRow['passenger_id'], 'from_assignment_id' => $fromAssignmentId, 'to_assignment_id' => $newAssignmentId], $reason);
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
            $remainingAtStop = $pdo->prepare("SELECT COUNT(*) FROM fleet_passenger_itinerary WHERE dropoff_mission_stop_id = ? AND status <> 'alighted'");
            $remainingAtStop->execute([(int) $fromItinerary['dropoff_mission_stop_id']]);
            if ((int) $remainingAtStop->fetchColumn() === 0) {
                $pdo->prepare("UPDATE fleet_mission_stops SET status = 'completed', actual_arrival = COALESCE(actual_arrival, NOW()), actual_departure = COALESCE(actual_departure, NOW()) WHERE id = ?")->execute([(int) $fromItinerary['dropoff_mission_stop_id']]);
            } else {
                $pdo->prepare("UPDATE fleet_mission_stops SET status = 'arrived', actual_arrival = COALESCE(actual_arrival, NOW()) WHERE id = ?")->execute([(int) $fromItinerary['dropoff_mission_stop_id']]);
            }
            $handoverSequenceQ = $pdo->prepare('SELECT sequence_no FROM fleet_mission_stops WHERE id = ?');
            $handoverSequenceQ->execute([(int) $fromItinerary['dropoff_mission_stop_id']]);
            $handoverSequence = (int) $handoverSequenceQ->fetchColumn();
            $remainingLegItineraries = $pdo->prepare("SELECT COUNT(*) FROM fleet_passenger_itinerary WHERE mission_leg_id = ? AND status <> 'alighted'");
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

function fleet_driver_passenger_event(array $user, int $assignmentId, int $itineraryId, string $eventCode): void
{
    $driverId = fleet_current_driver_id($user);
    if ($driverId <= 0) throw new RuntimeException('حساب شما به‌عنوان راننده فعال ناوگان ثبت نشده است.');
    if (!in_array($eventCode, ['board', 'alight'], true)) throw new RuntimeException('رویداد مسافر معتبر نیست.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $assignment = fleet_driver_assignment_row($pdo, $driverId, $assignmentId);
        if (!$assignment || $assignment['status'] !== 'started') throw new RuntimeException('ثبت سوار یا پیاده‌شدن فقط هنگام اجرای مأموریت ممکن است.');
        $iq = $pdo->prepare('SELECT i.*, p.full_name_snapshot FROM fleet_passenger_itinerary i JOIN fleet_request_passengers p ON p.id = i.passenger_id AND p.request_id = i.request_id WHERE i.id = ? AND i.mission_leg_id = ? AND i.mission_id = ? FOR UPDATE');
        $iq->execute([$itineraryId, (int) $assignment['mission_leg_id'], (int) $assignment['mission_id']]);
        $itinerary = $iq->fetch(PDO::FETCH_ASSOC);
        if (!$itinerary) throw new RuntimeException('مسافر در برنامه همین مأموریت پیدا نشد.');
        $targetStopId = $eventCode === 'board' ? (int) $itinerary['pickup_mission_stop_id'] : (int) $itinerary['dropoff_mission_stop_id'];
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
        } else {
            $pendingTransfer = $pdo->prepare("SELECT status FROM fleet_passenger_transfers WHERE from_itinerary_id = ? ORDER BY id DESC LIMIT 1");
            $pendingTransfer->execute([$itineraryId]);
            $outgoingTransferStatus = $pendingTransfer->fetchColumn();
            if ($outgoingTransferStatus === 'pending') throw new RuntimeException('پیاده‌شدن در محل تحویل تا تأیید دریافت توسط راننده جایگزین مجاز نیست.');
            if ($itinerary['status'] !== 'boarded') throw new RuntimeException('مسافر باید پیش از پیاده‌شدن سوار شده باشد.');
            $pdo->prepare("UPDATE fleet_passenger_itinerary SET status = 'alighted', alighted_at = NOW() WHERE id = ?")->execute([$itineraryId]);
            $stopId = (int) $itinerary['dropoff_mission_stop_id'];
            $pdo->prepare("UPDATE fleet_mission_stops SET status = 'arrived', actual_arrival = COALESCE(actual_arrival, NOW()) WHERE id = ?")->execute([$stopId]);
            $remainingAtStop = $pdo->prepare("SELECT COUNT(*) FROM fleet_passenger_itinerary WHERE dropoff_mission_stop_id = ? AND status <> 'alighted'");
            $remainingAtStop->execute([$stopId]);
            if ((int) $remainingAtStop->fetchColumn() === 0) $pdo->prepare("UPDATE fleet_mission_stops SET actual_departure = COALESCE(actual_departure, NOW()), status = 'completed' WHERE id = ?")->execute([$stopId]);
            $remainingForPassenger = $pdo->prepare("SELECT COUNT(*) FROM fleet_passenger_itinerary WHERE passenger_id = ? AND status <> 'alighted'");
            $remainingForPassenger->execute([(int) $itinerary['passenger_id']]);
            if ((int) $remainingForPassenger->fetchColumn() === 0) $pdo->prepare("UPDATE fleet_request_passengers SET status = 'alighted' WHERE id = ?")->execute([(int) $itinerary['passenger_id']]);
        }
        $requestStatusQ = $pdo->prepare('SELECT status FROM fleet_requests WHERE id = ?');
        $requestStatusQ->execute([(int) $itinerary['request_id']]);
        $requestStatus = (string) ($requestStatusQ->fetchColumn() ?: 'assigned');
        fleet_request_event($pdo, (int) $itinerary['request_id'], (int) $user['id'], 'passenger_' . $eventCode . 'ed', $requestStatus, $requestStatus, $eventCode === 'board' ? 'ثبت سوارشدن مسافر' : 'ثبت پیاده‌شدن مسافر', ['assignment_id' => $assignmentId, 'itinerary_id' => $itineraryId, 'passenger_id' => (int) $itinerary['passenger_id']]);
        fleet_audit($pdo, (int) $user['id'], 'passenger_itinerary', $itineraryId, 'passenger_' . $eventCode, ['assignment_id' => $assignmentId, 'passenger_id' => (int) $itinerary['passenger_id'], 'passenger_name' => (string) $itinerary['full_name_snapshot']]);
        $pdo->commit();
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
        $remaining = $pdo->prepare("SELECT COUNT(*) FROM fleet_passenger_itinerary WHERE mission_leg_id = ? AND status <> 'alighted'");
        $remaining->execute([(int) $assignment['mission_leg_id']]);
        if ((int) $remaining->fetchColumn() > 0) throw new RuntimeException('تا تعیین تکلیف پیاده‌شدن همه مسافران، خاتمه مأموریت مجاز نیست.');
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
                    $pdo->prepare("UPDATE fleet_requests SET status = 'completed' WHERE id = ?")->execute([(int) $completedRequestId]);
                    fleet_request_event($pdo, (int) $completedRequestId, (int) $user['id'], 'request_completed', 'assigned', 'completed', 'تمام مسافران مأموریت پیاده شدند.');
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
    $code = strtoupper(trim((string) ($input['service_code'] ?? '')));
    $title = trim((string) ($input['title'] ?? ''));
    $period = (string) ($input['service_period'] ?? '');
    $targetTime = trim((string) ($input['target_time'] ?? ''));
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
    $validFrom = trim((string) ($input['valid_from'] ?? ''));
    $validUntil = trim((string) ($input['valid_until'] ?? ''));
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
            $memberBounds = $pdo->prepare('SELECT COUNT(*), COALESCE(MAX(sequence_no), 0) FROM fleet_executive_service_stops WHERE service_id = ? AND member_id IS NOT NULL AND is_active = 1');
            $memberBounds->execute([$serviceId]);
            [$memberStopCount, $maxMemberSequence] = $memberBounds->fetch(PDO::FETCH_NUM);
            if ($serviceRow['service_period'] === 'evening' && ($sequence !== 1 || (int) $memberStopCount > 0)) {
                throw new RuntimeException('توقف سازمان در سرویس عصر باید اولین توقف و پیش از منزل مدیران باشد.');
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
    $serviceDate = trim((string) ($input['service_date'] ?? ''));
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
            $exists = $pdo->prepare("SELECT COUNT(*) FROM fleet_executive_run_events WHERE run_id = ? AND service_stop_id = ? AND event_code = 'stop_completed'");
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
        $completedQ = $pdo->prepare("SELECT COUNT(*) FROM fleet_executive_run_events WHERE run_id = ? AND service_stop_id = ? AND event_code = 'stop_completed'");
        foreach ($snapshotStops as $snapshotStop) {
            $snapshotStopId = (int) ($snapshotStop['id'] ?? 0);
            if ($snapshotStopId <= 0) throw new RuntimeException('شناسه یکی از توقف‌های Snapshot معتبر نیست.');
            $completedQ->execute([$runId, $snapshotStopId]);
            if ((int) $completedQ->fetchColumn() === 0) throw new RuntimeException('تا ثبت تکمیل همه توقف‌های Snapshot، پایان اجرا مجاز نیست.');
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
