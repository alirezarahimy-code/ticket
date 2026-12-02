<?php
declare(strict_types=1);

require_once __DIR__ . '/Profile.php';

/** Append-only module audit trail; never include tokens or raw inventory payloads. */
function hwi_record_event(PDO $pdo, int $agentId, string $eventType, array $details = [], ?int $actorId = null): void
{
    $uuid = sprintf('%04x%04x-%04x-4%03x-%04x-%04x%04x%04x', random_int(0,65535), random_int(0,65535), random_int(0,65535), random_int(0,4095), random_int(0,16383) | 32768, random_int(0,65535), random_int(0,65535), random_int(0,65535));
    $json = json_encode(['actor_id'=>$actorId, 'details'=>$details], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $pdo->prepare('INSERT INTO hardware_inventory_events (agent_id,event_uuid,event_type,occurred_at,payload_json) VALUES (?,?,?,?,?)')
        ->execute([$agentId, $uuid, $eventType, date('Y-m-d H:i:s'), is_string($json) ? $json : '{}']);
}

require_once __DIR__ . '/DomainIntegration.php';
require_once __DIR__ . '/DeploymentQueue.php';

/** Independent Hardware Inventory workspace; all device data is read from module-owned tables. */
function hardware_inventory_render_page(array $user): never
{
    $viewer = require_permission('hardware_inventory.view');
    $canManage = user_can($viewer, 'hardware_inventory.manage');
    $canExport = user_can($viewer, 'hardware_inventory.export');
    if (!is_global_ticket_role((string) ($viewer['role'] ?? '')) && user_service_group($viewer) !== 'it') {
        security_log_access_denied($viewer, 'hardware_inventory.scope.it', 'hardware-inventory');
        http_response_code(403);
        exit('این بخش فقط برای مدیران سامانه و کاربران مجاز حوزه IT قابل دسترسی است.');
    }

    if (session_status() === PHP_SESSION_NONE) session_start();
    $selectedId = max(0, (int) ($_GET['id'] ?? 0));
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST' && $selectedId === 0) {
        require_csrf();
        $hwiAction = (string) ($_POST['hwi_action'] ?? '');
        if ($hwiAction === 'discover_domain') {
            require_permission('hardware_inventory.manage');
            $found = hwi_domain_discover(10000);
            $_SESSION['hwi_domain_computers'] = $found;
            $_SESSION['hwi_domain_selected'] = [];
            flash('success', count($found) . ' رایانه از Active Directory دریافت شد. هنوز هیچ بررسی شبکه‌ای اجرا نشده است.');
            header('Location: index.php?page=hardware-inventory', true, 303);
            exit;
        }
        if ($hwiAction === 'probe_domain_selected') {
            require_permission('hardware_inventory.manage');
            $selectedHosts = hwi_domain_selected_from_discovery((array) ($_POST['domain_hosts'] ?? []), (array) ($_SESSION['hwi_domain_computers'] ?? []));
            $probeResults = hwi_domain_probe_selected($selectedHosts);
            $computers = is_array($_SESSION['hwi_domain_computers'] ?? null) ? $_SESSION['hwi_domain_computers'] : [];
            $_SESSION['hwi_domain_selected'] = array_values(array_map(static fn(array $r): string => $r['hostname'], $probeResults));
            foreach ($computers as &$pc) {
                $key = strtolower((string) ($pc['hostname'] ?? ''));
                if (isset($probeResults[$key])) {
                    $pc['online'] = $probeResults[$key]['online'];
                    $pc['scanned_at'] = $probeResults[$key]['scanned_at'];
                }
            }
            unset($pc);
            $_SESSION['hwi_domain_computers'] = $computers;
            $onlineCount = count(array_filter($probeResults, static fn(array $r): bool => $r['online']));
            flash('success', count($probeResults) . ' رایانه انتخاب‌شده بررسی شد؛ ' . $onlineCount . ' آنلاین و ' . (count($probeResults) - $onlineCount) . ' آفلاین/غیرقابل‌دسترسی.');
            header('Location: index.php?page=hardware-inventory', true, 303);
            exit;
        }
        if ($hwiAction === 'deploy_domain_selected') {
            require_permission('hardware_inventory.manage');
            $deployment = hwi_domain_enqueue_selected(
                hwi_domain_selected_from_discovery((array) ($_POST['domain_hosts'] ?? []), (array) ($_SESSION['hwi_domain_computers'] ?? [])),
                ['username'=>(string)($_POST['domain_username'] ?? ''),'password'=>(string)($_POST['domain_password'] ?? '')],
                $viewer
            );
            $_SESSION['hwi_domain_registration_errors_once'] = $deployment['errors'] ?? [];
            if ((int)($deployment['queued'] ?? 0) > 0) {
                flash('success', (int)$deployment['queued'] . ' رایانه در صف پایدار نصب Agent ثبت شد. می‌توانید صفحه را ببندید؛ Worker نصب را در پس‌زمینه ادامه می‌دهد. شناسه عملیات: ' . (string)$deployment['batch_uuid']);
            } else {
                flash('warning', 'هیچ رایانه‌ای وارد صف نصب نشد؛ موارد ردشده را بررسی کنید.');
            }
            header('Location: index.php?page=hardware-inventory', true, 303);
            exit;
        }
        if ($hwiAction === 'cancel_deployment_batch') {
            require_permission('hardware_inventory.manage');
            hwi_deployment_cancel_batch(max(0,(int)($_POST['batch_id'] ?? 0)), (int)($viewer['id'] ?? 0));
            flash('warning', 'درخواست لغو ثبت شد؛ کارهای در صف متوقف می‌شوند و نصب‌هایی که همین حالا در حال اجرا هستند اجازه دارند ایمن تمام شوند.');
            header('Location: index.php?page=hardware-inventory', true, 303);
            exit;
        }
        if ($hwiAction === 'register_domain_selected') {
            require_permission('hardware_inventory.manage');
            $result = hwi_domain_register_selected(hwi_domain_selected_from_discovery((array)($_POST['domain_hosts'] ?? []), (array) ($_SESSION['hwi_domain_computers'] ?? [])), $viewer);
            $_SESSION['hwi_agent_tokens_once'] = $result['tokens'];
            $_SESSION['hwi_domain_registration_result'] = $result['devices'];
            $_SESSION['hwi_domain_registration_errors_once'] = $result['errors'] ?? [];
            $registrationErrors = count((array) ($result['errors'] ?? []));
            flash($registrationErrors > 0 ? 'warning' : 'success', count($result['devices']) . ' رایانه در ماژول مستقل ثبت/شناسایی شد؛ ' . $registrationErrors . ' مورد به دلیل غیرفعال بودن Agent رد شد. توکن موارد جدید فقط همین یک‌بار نمایش داده می‌شود.');
            header('Location: index.php?page=hardware-inventory', true, 303);
            exit;
        }
        if ((string) ($_POST['hwi_action'] ?? '') === 'create_agent') {
            require_permission('hardware_inventory.manage');
            $label = trim((string) ($_POST['token_label'] ?? 'agent'));
            $label = function_exists('mb_substr') ? mb_substr($label, 0, 120) : substr($label, 0, 120);
            $uuid = sprintf('%04x%04x-%04x-4%03x-%04x-%04x%04x%04x', random_int(0,65535), random_int(0,65535), random_int(0,65535), random_int(0,4095), random_int(0,16383) | 32768, random_int(0,65535), random_int(0,65535), random_int(0,65535));
            $token = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
            $pdo = db();
            $pdo->beginTransaction();
            try {
                $pdo->prepare('INSERT INTO hardware_inventory_agents (agent_uuid,token_hash,token_label,is_enabled) VALUES (?,?,?,1)')
                    ->execute([$uuid, hash('sha256', $token), $label !== '' ? $label : 'agent']);
                $newAgentId = (int) $pdo->lastInsertId();
                hwi_record_event($pdo, $newAgentId, 'agent_created', ['label'=>$label], (int) ($viewer['id'] ?? 0) ?: null);
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
            $_SESSION['hwi_agent_token_once'] = ['uuid' => $uuid, 'token' => $token, 'operation' => 'created'];
            flash('success', 'Agent جدید ثبت شد. توکن فقط همین یک‌بار نمایش داده می‌شود.');
        }
        header('Location: index.php?page=hardware-inventory', true, 303);
        exit;
    }
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST' && $selectedId > 0) {
        require_csrf();
        $action = (string) ($_POST['hwi_action'] ?? '');
        require_permission('hardware_inventory.manage');
        $exists = db()->prepare('SELECT id FROM hardware_inventory_agents WHERE id=? LIMIT 1');
        $exists->execute([$selectedId]);
        if ($exists->fetchColumn()) {
            if ($action === 'save_note') {
                $note = trim((string) ($_POST['note'] ?? ''));
                $category = (string) ($_POST['category'] ?? 'general');
                $category = in_array($category, ['general','maintenance','purchase','warranty','incident'], true) ? $category : 'general';
                $note = function_exists('mb_substr') ? mb_substr($note, 0, 8000) : substr($note, 0, 8000);
                if ($note !== '') {
                    db()->prepare('INSERT INTO hardware_inventory_notes (agent_id,category,note,created_by) VALUES (?,?,?,?)')
                        ->execute([$selectedId, $category, $note, (int) ($viewer['id'] ?? 0) ?: null]);
                    hwi_record_event(db(), $selectedId, 'note_created', ['category'=>$category], (int) ($viewer['id'] ?? 0) ?: null);
                    flash('success', 'یادداشت دستگاه ثبت شد.');
                }
            } elseif ($action === 'add_tag') {
                $tag = trim((string) ($_POST['tag'] ?? ''));
                $tag = function_exists('mb_substr') ? mb_substr($tag, 0, 100) : substr($tag, 0, 100);
                if ($tag !== '') {
                    $tagInsert = db()->prepare('INSERT IGNORE INTO hardware_inventory_tags (agent_id,tag,created_by) VALUES (?,?,?)');
                    $tagInsert->execute([$selectedId, $tag, (int) ($viewer['id'] ?? 0) ?: null]);
                    if ($tagInsert->rowCount() > 0) hwi_record_event(db(), $selectedId, 'tag_added', ['tag'=>$tag], (int) ($viewer['id'] ?? 0) ?: null);
                    flash('success', $tagInsert->rowCount() > 0 ? 'برچسب دستگاه ثبت شد.' : 'این برچسب از قبل ثبت شده است.');
                }
            } elseif ($action === 'set_asset_tag') {
                $assetTag = trim((string) ($_POST['asset_tag'] ?? ''));
                $assetTag = function_exists('mb_substr') ? mb_substr($assetTag, 0, 100) : substr($assetTag, 0, 100);
                $assetUpdate = db()->prepare('UPDATE hardware_inventory_agents SET asset_tag=NULLIF(?, \'\') WHERE id=?');
                $assetUpdate->execute([$assetTag, $selectedId]);
                if ($assetUpdate->rowCount() > 0) hwi_record_event(db(), $selectedId, 'asset_tag_updated', ['has_asset_tag'=>$assetTag !== ''], (int) ($viewer['id'] ?? 0) ?: null);
                flash('success', 'Asset Tag دستگاه به‌روزرسانی شد.');
            } elseif ($action === 'save_profile') {
                $manual = [];
                foreach (hwi_profile_sections() as $section) {
                    foreach ($section['fields'] as $field) {
                        if (!empty($field['auto'])) continue;
                        $key = (string) $field['key'];
                        $value = trim((string) ($_POST['profile'][$key] ?? ''));
                        $limit = ($field['type'] ?? '') === 'textarea' ? 12000 : 1000;
                        $value = function_exists('mb_substr') ? mb_substr($value, 0, $limit) : substr($value, 0, $limit);
                        if (($field['type'] ?? '') === 'date' && $value !== '' && !preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $value)) {
                            $value = '';
                        }
                        if (($field['type'] ?? '') === 'bool' && !in_array($value, ['', '0', '1'], true)) $value = '';
                        $manual[$key] = $value;
                    }
                }
                $json = json_encode($manual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (is_string($json)) {
                    $profileSave = db()->prepare('INSERT INTO hardware_inventory_profiles (agent_id,profile_json,updated_by) VALUES (?,?,?) ON DUPLICATE KEY UPDATE profile_json=VALUES(profile_json),updated_by=VALUES(updated_by)');
                    $profileSave->execute([$selectedId, $json, (int) ($viewer['id'] ?? 0) ?: null]);
                    if ($profileSave->rowCount() > 0) hwi_record_event(db(), $selectedId, 'manual_profile_updated', ['field_count'=>count($manual)], (int) ($viewer['id'] ?? 0) ?: null);
                    flash('success', 'فیلدهای دستی شناسنامه ذخیره شد.');
                }
            } elseif ($action === 'rotate_agent_token') {
                $token = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
                $pdo = db();
                $pdo->beginTransaction();
                try {
                    $locked = $pdo->prepare('SELECT token_hash FROM hardware_inventory_agents WHERE id=? FOR UPDATE');
                    $locked->execute([$selectedId]);
                    $oldHash = $locked->fetchColumn();
                    if (!is_string($oldHash)) throw new RuntimeException('Agent no longer exists.');
                    $pdo->prepare('INSERT INTO hardware_inventory_previous_tokens (agent_id,token_hash,expires_at) VALUES (?,?,DATE_ADD(NOW(), INTERVAL 7 DAY)) ON DUPLICATE KEY UPDATE token_hash=VALUES(token_hash),expires_at=VALUES(expires_at)')
                        ->execute([$selectedId, $oldHash]);
                    $pdo->prepare('UPDATE hardware_inventory_agents SET token_hash=?,is_enabled=1,last_seen_at=NULL WHERE id=?')
                        ->execute([hash('sha256', $token), $selectedId]);
                    hwi_record_event($pdo, $selectedId, 'agent_token_rotated', ['previous_token_grace_days'=>7], (int) ($viewer['id'] ?? 0) ?: null);
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $e;
                }
                $_SESSION['hwi_agent_token_once'] = ['uuid' => (string) ($_POST['agent_uuid'] ?? ''), 'token' => $token, 'operation' => 'rotated'];
                flash('success', 'توکن جدید صادر شد؛ توکن قبلی تا ۷ روز برای امکان rollback معتبر می‌ماند.');
            } elseif ($action === 'revoke_agent') {
                $pdo = db();
                $pdo->beginTransaction();
                try {
                    $revoke = $pdo->prepare('UPDATE hardware_inventory_agents SET is_enabled=0 WHERE id=? AND is_enabled=1');
                    $revoke->execute([$selectedId]);
                    if ($revoke->rowCount() > 0) hwi_record_event($pdo, $selectedId, 'agent_revoked', [], (int) ($viewer['id'] ?? 0) ?: null);
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $e;
                }
                flash('success', 'Agent غیرفعال شد و دیگر امکان ارسال اطلاعات ندارد.');
            } elseif ($action === 'remove_tag') {
                $tagDelete = db()->prepare('DELETE FROM hardware_inventory_tags WHERE id=? AND agent_id=?');
                $tagDelete->execute([max(0, (int) ($_POST['tag_id'] ?? 0)), $selectedId]);
                if ($tagDelete->rowCount() > 0) hwi_record_event(db(), $selectedId, 'tag_removed', [], (int) ($viewer['id'] ?? 0) ?: null);
                flash('success', $tagDelete->rowCount() > 0 ? 'برچسب حذف شد.' : 'برچسبی برای حذف پیدا نشد.');
            }
        }
        header('Location: index.php?page=hardware-inventory&id=' . $selectedId, true, 303);
        exit;
    }

    $agents = [];
    $notes = [];
    $tags = [];
    $selected = null;
    $snapshot = null;
    $snapshotHistory = [];
    $eventHistory = [];
    $agentPage = max(1, (int) ($_GET['page_no'] ?? 1));
    $pageSize = 50;
    $agentTotal = 0;
    $profileManual = [];
    $autoValues = [];
    $schemaReady = true;
    $dashboard = ['total' => 0, 'enabled' => 0, 'disabled' => 0, 'stale' => 0, 'latest_snapshot_at' => null];
    $search = trim((string) ($_GET['q'] ?? ''));
    try {
        $dashboardQuery = db()->query("SELECT
            COUNT(*) AS total,
            COALESCE(SUM(is_enabled = 1), 0) AS enabled,
            COALESCE(SUM(is_enabled = 0), 0) AS disabled,
            COALESCE(SUM(is_enabled = 1 AND (last_seen_at IS NULL OR last_seen_at < NOW() - INTERVAL 48 HOUR)), 0) AS stale,
            (SELECT MAX(captured_at) FROM hardware_inventory_snapshots) AS latest_snapshot_at
            FROM hardware_inventory_agents");
        $dashboard = $dashboardQuery->fetch(PDO::FETCH_ASSOC) ?: $dashboard;
        $where = '';
        $params = [];
        if ($search !== '') {
            $like = addcslashes($search, "\\\\%_") . '%';
            $terms = preg_split('/\\s+/u', preg_replace('/[^\\pL\\pN_]+/u', ' ', $search), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $booleanSearch = implode(' ', array_map(static fn(string $term): string => '+' . $term . '*', array_filter($terms, static fn(string $term): bool => strlen($term) >= 3)));
            $matchedIds = 'SELECT a0.id AS agent_id FROM hardware_inventory_agents a0
                WHERE a0.hostname LIKE ? OR a0.agent_uuid LIKE ? OR a0.asset_tag LIKE ?';
            $params = [$like, $like, $like];
            if ($booleanSearch !== '') {
                $matchedIds .= ' UNION SELECT sx.agent_id FROM hardware_inventory_snapshots sx WHERE MATCH(sx.payload_json) AGAINST (? IN BOOLEAN MODE)
                    UNION SELECT tx.agent_id FROM hardware_inventory_tags tx WHERE MATCH(tx.tag) AGAINST (? IN BOOLEAN MODE)
                    UNION SELECT nx.agent_id FROM hardware_inventory_notes nx WHERE MATCH(nx.note) AGAINST (? IN BOOLEAN MODE)';
                array_push($params, $booleanSearch, $booleanSearch, $booleanSearch);
            }
            $where = ' WHERE a.id IN (SELECT matched.agent_id FROM (' . $matchedIds . ') matched)';
        }
        $count = db()->prepare('SELECT COUNT(*) FROM hardware_inventory_agents a' . $where);
        $count->execute($params);
        $agentTotal = (int) $count->fetchColumn();
        $pageCount = max(1, (int) ceil($agentTotal / $pageSize));
        $agentPage = min($agentPage, $pageCount);
        $offset = ($agentPage - 1) * $pageSize;
        $sql = 'SELECT a.*, (SELECT COUNT(*) FROM hardware_inventory_snapshots s WHERE s.agent_id=a.id) AS snapshot_count,
                (SELECT MAX(s.captured_at) FROM hardware_inventory_snapshots s WHERE s.agent_id=a.id) AS last_snapshot_at
                FROM hardware_inventory_agents a' . $where . ' ORDER BY a.hostname, a.agent_uuid LIMIT ' . $pageSize . ' OFFSET ' . $offset;
        $q = db()->prepare($sql);
        $q->execute($params);
        $agents = $q->fetchAll(PDO::FETCH_ASSOC);

        if ($selectedId > 0) {
            $q = db()->prepare('SELECT * FROM hardware_inventory_agents WHERE id=? LIMIT 1');
            $q->execute([$selectedId]);
            $selected = $q->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($selected) {
                $snapshotId = max(0, (int) ($_GET['snapshot'] ?? 0));
                if ($snapshotId > 0) {
                    $s = db()->prepare('SELECT * FROM hardware_inventory_snapshots WHERE agent_id=? AND id=? LIMIT 1');
                    $s->execute([$selectedId, $snapshotId]);
                } else {
                    $s = db()->prepare('SELECT * FROM hardware_inventory_snapshots WHERE agent_id=? ORDER BY captured_at DESC,id DESC LIMIT 1');
                    $s->execute([$selectedId]);
                }
                $snapshot = $s->fetch(PDO::FETCH_ASSOC) ?: null;
                $history = db()->prepare('SELECT id,captured_at,received_at FROM hardware_inventory_snapshots WHERE agent_id=? ORDER BY captured_at DESC,id DESC LIMIT 50');
                $history->execute([$selectedId]);
                $snapshotHistory = $history->fetchAll(PDO::FETCH_ASSOC);
                $p = db()->prepare('SELECT profile_json FROM hardware_inventory_profiles WHERE agent_id=? LIMIT 1');
                $p->execute([$selectedId]);
                $profileDecoded = json_decode((string) ($p->fetchColumn() ?: '{}'), true);
                $profileManual = is_array($profileDecoded) ? $profileDecoded : [];
                $n = db()->prepare('SELECT n.*, u.full_name AS author FROM hardware_inventory_notes n LEFT JOIN users u ON u.id=n.created_by WHERE n.agent_id=? ORDER BY n.created_at DESC LIMIT 100');
                $n->execute([$selectedId]);
                $notes = $n->fetchAll(PDO::FETCH_ASSOC);
                $t = db()->prepare('SELECT id,tag,created_at FROM hardware_inventory_tags WHERE agent_id=? ORDER BY tag');
                $t->execute([$selectedId]);
                $tags = $t->fetchAll(PDO::FETCH_ASSOC);
                $ev = db()->prepare('SELECT event_type,occurred_at,payload_json FROM hardware_inventory_events WHERE agent_id=? ORDER BY occurred_at DESC,id DESC LIMIT 50');
                $ev->execute([$selectedId]);
                $eventHistory = $ev->fetchAll(PDO::FETCH_ASSOC);
                if ((string) ($_GET['export'] ?? '') !== 'excel') {
                    hwi_record_event(db(), $selectedId, 'device_profile_viewed', ['snapshot_id'=>(int) ($snapshot['id'] ?? 0)], (int) ($viewer['id'] ?? 0) ?: null);
                }
            }
        }
    } catch (PDOException $e) {
        $schemaReady = false;
    }

    if ($selected && (string) ($_GET['export'] ?? '') === 'excel' && function_exists('excel_download')) {
        require_permission('hardware_inventory.export');
        $exportPayload = $snapshot ? json_decode((string) $snapshot['payload_json'], true) : [];
        $exportPayload = is_array($exportPayload) ? $exportPayload : [];
        $exportAutoValues = hwi_profile_auto_values($exportPayload);
        $exportRows = [['مشخصات دستگاه', 'شماره اموال', hwi_profile_text((string) ($selected['asset_tag'] ?? '')), 'ثبت دستی', '']];
        foreach (hwi_profile_sections() as $section) foreach ($section['fields'] as $field) {
            $isAuto = !empty($field['auto']);
            $value = $isAuto ? ($exportAutoValues[$field['key']] ?? '') : ($profileManual[$field['key']] ?? '');
            $fieldStatus = $isAuto ? hwi_profile_field_status($exportAutoValues, (string) $field['key']) : '';
            $exportRows[] = [(string) $section['title'], (string) $field['label'], hwi_profile_text($value), $isAuto ? 'خودکار' : 'دستی', $fieldStatus];
        }
        hwi_record_event(db(), $selectedId, 'profile_exported', ['snapshot_id'=>(int) ($snapshot['id'] ?? 0)], (int) ($viewer['id'] ?? 0) ?: null);
        excel_download('hardware-profile-' . $selectedId . '.xlsx', 'شناسنامه سخت‌افزاری', ['بخش', 'عنوان فیلد', 'مقدار', 'روش تکمیل', 'وضعیت برداشت'], $exportRows);
    }

    render_header('Inventory مستقل', $viewer);
    $domainTokens = $_SESSION['hwi_agent_tokens_once'] ?? [];
    unset($_SESSION['hwi_agent_tokens_once']);
    $registrationErrorsOnce = $_SESSION['hwi_domain_registration_errors_once'] ?? [];
    unset($_SESSION['hwi_domain_registration_errors_once']);
    if (is_array($registrationErrorsOnce) && $registrationErrorsOnce !== []) {
        echo '<section class="card" style="padding:18px;margin:14px 0"><h2>موارد ردشده در ثبت Agent</h2><ul>';
        foreach ($registrationErrorsOnce as $registrationError) {
            if (!is_array($registrationError)) continue;
            echo '<li>' . e((string)($registrationError['hostname'] ?? '')) . ' — ' . e((string)($registrationError['message'] ?? '')) . '</li>';
        }
        echo '</ul></section>';
    }
    if ($canManage && $schemaReady) {
        try {
            $batches = db()->query("SELECT id,batch_uuid,status,total_jobs,succeeded_jobs,failed_jobs,offline_jobs,cancelled_jobs,created_at FROM hardware_inventory_deployment_batches ORDER BY id DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
            $jobs = [];
            $selectedBatchId = $batches !== [] ? (int)$batches[0]['id'] : 0;
            $requestedBatchId = max(0,(int)($_GET['deployment_batch_id'] ?? 0));
            foreach ($batches as $candidateBatch) {
                if ((int)$candidateBatch['id'] === $requestedBatchId) { $selectedBatchId = $requestedBatchId; break; }
            }
            $jobPage = max(0,(int)($_GET['deployment_page'] ?? 0));
            $jobPageSize = 100;
            $jobTotal = 0;
            if ($selectedBatchId > 0) {
                $countJobs = db()->prepare('SELECT COUNT(*) FROM hardware_inventory_deployment_jobs WHERE batch_id=?');
                $countJobs->execute([$selectedBatchId]);
                $jobTotal = (int)$countJobs->fetchColumn();
                $maxJobPage = max(0,(int)ceil($jobTotal / $jobPageSize) - 1);
                $jobPage = min($jobPage,$maxJobPage);
                $jobQuery = db()->prepare("SELECT j.hostname,j.status,j.attempt_count,j.last_error,j.updated_at,b.batch_uuid FROM hardware_inventory_deployment_jobs j INNER JOIN hardware_inventory_deployment_batches b ON b.id=j.batch_id WHERE j.batch_id=? ORDER BY j.id ASC LIMIT {$jobPageSize} OFFSET " . ($jobPage * $jobPageSize));
                $jobQuery->execute([$selectedBatchId]);
                $jobs = $jobQuery->fetchAll(PDO::FETCH_ASSOC);
            }
            if ($batches !== []) {
                echo '<section class="card" style="padding:18px;margin:14px 0"><h2>صف پایدار نصب Agent</h2><p>نصب‌ها مستقل از درخواست مرورگر اجرا می‌شوند. هر رایانه وضعیت، شمار تلاش و نتیجه مستقل دارد؛ پس از قطع Worker، کارهای منقضی‌شده دوباره قابل دریافت‌اند.</p><div class="table-scroll"><table class="data-table"><thead><tr><th>شناسه عملیات</th><th>وضعیت</th><th>کل</th><th>موفق</th><th>ناموفق</th><th>آفلاین</th><th>لغوشده</th><th>ایجاد</th><th>عملیات</th></tr></thead><tbody>';
                foreach ($batches as $batch) {
                    $statusLabels = ['queued'=>'در صف','running'=>'در حال اجرا','cancelling'=>'در حال لغو','completed'=>'تکمیل‌شده','completed_with_errors'=>'تکمیل با خطا','failed'=>'ناموفق','cancelled'=>'لغوشده'];
                    echo '<tr><td><code>' . e((string)$batch['batch_uuid']) . '</code></td><td>' . e($statusLabels[(string)$batch['status']] ?? (string)$batch['status']) . '</td><td>' . (int)$batch['total_jobs'] . '</td><td>' . (int)$batch['succeeded_jobs'] . '</td><td>' . (int)$batch['failed_jobs'] . '</td><td>' . (int)$batch['offline_jobs'] . '</td><td>' . (int)$batch['cancelled_jobs'] . '</td><td>' . e((string)$batch['created_at']) . '</td><td>';
                    echo '<a href="index.php?page=hardware-inventory&deployment_batch_id=' . (int)$batch['id'] . '">نمایش رایانه‌ها</a> ';
                    if (in_array((string)$batch['status'], ['queued','running','cancelling'], true)) {
                        echo '<form method="post" action="index.php?page=hardware-inventory" onsubmit="return confirm(\'کارهای در صف این عملیات لغو شوند؟\')">' . csrf_field() . '<input type="hidden" name="hwi_action" value="cancel_deployment_batch"><input type="hidden" name="batch_id" value="' . (int)$batch['id'] . '"><button class="btn btn-secondary" type="submit">لغو کارهای در صف</button></form>';
                    }
                    echo '</td></tr>';
                }
                echo '</tbody></table></div>';
                if ($jobs !== []) {
                    echo '<h3 style="margin-top:18px">وضعیت رایانه‌های عملیات انتخاب‌شده</h3><p>نمایش ' . ($jobTotal === 0 ? 0 : ($jobPage * $jobPageSize + 1)) . ' تا ' . min($jobTotal,($jobPage + 1) * $jobPageSize) . ' از ' . $jobTotal . ' رایانه</p><div class="table-scroll"><table class="data-table"><thead><tr><th>رایانه</th><th>شناسه عملیات</th><th>وضعیت</th><th>تلاش</th><th>جزئیات آخرین خطا</th><th>آخرین تغییر</th></tr></thead><tbody>';
                    $jobLabels = ['queued'=>'در صف','running'=>'در حال نصب','succeeded'=>'موفق','failed'=>'ناموفق','offline'=>'آفلاین','cancelled'=>'لغوشده'];
                    foreach ($jobs as $job) {
                        echo '<tr><td>' . e((string)$job['hostname']) . '</td><td><code>' . e((string)$job['batch_uuid']) . '</code></td><td>' . e($jobLabels[(string)$job['status']] ?? (string)$job['status']) . '</td><td>' . (int)$job['attempt_count'] . '</td><td>' . e((string)($job['last_error'] ?? '')) . '</td><td>' . e((string)$job['updated_at']) . '</td></tr>';
                    }
                    echo '</tbody></table></div>';
                    if ($jobTotal > $jobPageSize) {
                        $pageBase = 'index.php?page=hardware-inventory&deployment_batch_id=' . $selectedBatchId . '&deployment_page=';
                        echo '<nav style="display:flex;gap:12px;margin-top:12px">';
                        if ($jobPage > 0) echo '<a href="' . e($pageBase . ($jobPage - 1)) . '">صفحه قبل</a>';
                        if (($jobPage + 1) * $jobPageSize < $jobTotal) echo '<a href="' . e($pageBase . ($jobPage + 1)) . '">صفحه بعد</a>';
                        echo '</nav>';
                    }
                }
                echo '</section>';
            }
        } catch (Throwable $queueError) {
            echo '<section class="card" style="padding:14px;margin:14px 0"><p>صف نصب هنوز آماده نیست؛ migration 049 و تنظیم کلید رمزنگاری سرور را بررسی کنید.</p></section>';
        }
    }
    if (is_array($domainTokens) && $domainTokens !== []) {
        echo '<section class="card" style="padding:18px;margin:14px 0"><h2>توکن‌های Agent ایجادشده از دامنه</h2><p>هر توکن فقط یک‌بار نمایش داده می‌شود. آن را برای نصب Agent همان رایانه نگهداری کنید.</p><div class="table-scroll"><table class="data-table"><thead><tr><th>رایانه</th><th>Agent UUID</th><th>توکن یک‌بارمصرف</th></tr></thead><tbody>';
        foreach ($domainTokens as $entry) {
            echo '<tr><td>' . e((string)($entry['hostname'] ?? '')) . '</td><td><code>' . e((string)($entry['uuid'] ?? '')) . '</code></td><td><input readonly type="text" value="' . e((string)($entry['token'] ?? '')) . '" style="min-width:320px" onclick="this.select()"></td></tr>';
        }
        echo '</tbody></table></div></section>';
    }
    $domainComputers = is_array($_SESSION['hwi_domain_computers'] ?? null) ? $_SESSION['hwi_domain_computers'] : [];
    if ($canManage) {
        echo '<section class="card" style="padding:18px;margin:14px 0"><h2>اتصال به Active Directory و انتخاب رایانه‌ها</h2><p>فهرست فقط از LDAP دریافت می‌شود. بررسی آنلاین‌بودن و هر عملیات بعدی صرفاً روی رایانه‌هایی اجرا می‌شود که تیک آن‌ها را انتخاب کرده‌اید.</p><form method="post" action="index.php?page=hardware-inventory" style="margin-bottom:14px">' . csrf_field() . '<input type="hidden" name="hwi_action" value="discover_domain"><button class="btn btn-secondary" type="submit">دریافت / تازه‌سازی فهرست دامنه</button></form>';
        if ($domainComputers !== []) {
            $hwiSecurePage = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
                || strtolower((string) ($_SERVER['REQUEST_SCHEME'] ?? '')) === 'https';
            echo '<form method="post" action="index.php?page=hardware-inventory">' . csrf_field();
            if ($hwiSecurePage) {
                echo '<div class="form-row" style="gap:10px;margin:10px 0"><label>حساب مجاز نصب Agent <input type="text" name="domain_username" autocomplete="username" placeholder="DOMAIN\\username"></label><label>رمز عبور <input type="password" name="domain_password" autocomplete="off" placeholder="به‌صورت رمز‌شده تا پایان صف نگهداری می‌شود"></label></div>';
            } else {
                echo '<p class="muted">برای جلوگیری از ارسال رمز به‌صورت ناامن، فیلدهای نصب Agent فقط در اتصال HTTPS نمایش داده می‌شوند.</p>';
            }
            echo '<div class="table-scroll"><table class="data-table"><thead><tr><th><input type="checkbox" onclick="document.querySelectorAll(`.hwi-domain-pc`).forEach(x=>x.checked=this.checked)"></th><th>نام رایانه</th><th>سیستم‌عامل</th><th>حساب AD</th><th>وضعیت شبکه</th><th>OU / مسیر دامنه</th></tr></thead><tbody>';
            foreach ($domainComputers as $pc) {
                if (!is_array($pc)) continue;
                $host = (string)($pc['hostname'] ?? '');
                $checked = in_array($host, (array) ($_SESSION['hwi_domain_selected'] ?? []), true);
                $online = $pc['online'] ?? null;
                $enabled = array_key_exists('enabled', $pc) ? (bool)$pc['enabled'] : null;
                $adBadge = $enabled === true ? '<span class="badge success">فعال</span>' : ($enabled === false ? '<span class="badge">غیرفعال</span>' : '<span class="badge">نامشخص</span>');
                $networkBadge = $online === true ? '<span class="badge success">آنلاین</span>' : ($online === false ? '<span class="badge">آفلاین / غیرقابل‌دسترسی</span>' : '<span class="badge">بررسی‌نشده</span>');
                echo '<tr><td><input class="hwi-domain-pc" type="checkbox" name="domain_hosts[]" value="' . e($host) . '"' . ($checked ? ' checked' : '') . '></td><td>' . e($host) . '</td><td>' . e((string)($pc['os'] ?? '')) . ' ' . e((string)($pc['os_version'] ?? '')) . '</td><td>' . $adBadge . '</td><td>' . $networkBadge . '</td><td dir="ltr">' . e((string)($pc['dn'] ?? '')) . '</td></tr>';
            }
            echo '</tbody></table></div><div class="form-row" style="margin-top:12px;gap:8px"><button class="btn btn-secondary" type="submit" name="hwi_action" value="probe_domain_selected">بررسی آنلاین / آفلاین فقط رایانه‌های انتخاب‌شده</button>';
            if ($hwiSecurePage) {
                echo '<button class="btn btn-primary" type="submit" name="hwi_action" value="deploy_domain_selected">نصب خودکار Agent و استخراج فقط رایانه‌های انتخاب‌شده</button>';
            } else {
                echo '<button class="btn btn-primary" type="button" disabled>نصب خودکار فقط در HTTPS فعال است</button>';
            }
            echo '<button class="btn btn-secondary" type="submit" name="hwi_action" value="register_domain_selected">فقط ثبت هویت Agent</button></div><p class="muted">نصب خودکار از طریق SMB و PowerShell Remoting با اعتبارنامه مدیر محلی انجام می‌شود؛ سرویس Agent پس از نصب با هویت SYSTEM اجرا خواهد شد. فقط میزبان‌های تیک‌خورده و آنلاین پردازش می‌شوند؛ رمز و توکن فقط به‌صورت رمز‌شده در صف پایدار نگهداری می‌شوند و در فایل موقت یا خط فرمان قرار نمی‌گیرند.</p></form>';
        } else {
            echo '<p class="muted">برای نمایش رایانه‌های دامنه، دکمه دریافت فهرست را اجرا کنید.</p>';
        }
        echo '</section>';
    }
    $oneTimeToken = $_SESSION['hwi_agent_token_once'] ?? null;
    unset($_SESSION['hwi_agent_token_once']);
    if (is_array($oneTimeToken) && !empty($oneTimeToken['token'])) {
        echo '<section class="card" style="padding:18px;margin:14px 0;border:1px solid var(--border,#ddd)"><h2>توکن Agent — فقط همین یک‌بار</h2><p>شناسه Agent: <code>' . e((string) ($oneTimeToken['uuid'] ?? '')) . '</code></p><p>توکن را در نصب Agent وارد و در محل امن نگهداری کنید؛ بعد از بستن این صفحه قابل بازیابی نیست.</p><div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap"><input id="hwi-agent-token-once" type="text" readonly value="' . e((string) $oneTimeToken['token']) . '" style="min-width:min(100%,520px);flex:1"><button class="btn btn-secondary" type="button" onclick="navigator.clipboard.writeText(document.getElementById(\'hwi-agent-token-once\').value)">کپی توکن</button></div></section>';
    }
    echo '<section class="page-heading"><div><span class="eyebrow">HARDWARE INVENTORY</span><h1>شناسنامه سخت‌افزاری مستقل</h1><p>مدیریت Agentهای ویندوز، مشخصات سخت‌افزار و نرم‌افزار و تاریخچه برداشت آفلاین.</p></div></section>';
    if (!$schemaReady) {
        echo '<section class="card" style="padding:20px"><h2>ساختار ماژول هنوز نصب نشده است</h2><p>بستهٔ رسمی ارتقای سامانه را نصب کنید؛ updater به‌صورت خودکار migrationهای 043 تا 047 را به‌ترتیب اجرا می‌کند. اجرای دستی SQL در نصب معمول توصیه نمی‌شود. این ماژول جداول مستقل دارد و جدول قدیمی assets را تغییر نمی‌دهد.</p></section>';
    } else {
        $snapshotsQuery = db()->query('SELECT COUNT(*) FROM hardware_inventory_snapshots');
        $snapshotTotal = (int) $snapshotsQuery->fetchColumn();
        echo '<section class="stats-grid"><article class="stat-card"><span>کل دستگاه‌ها</span><strong>' . (int) ($dashboard['total'] ?? 0) . '</strong></article><article class="stat-card"><span>Agent فعال</span><strong>' . (int) ($dashboard['enabled'] ?? 0) . '</strong></article><article class="stat-card"><span>Agent غیرفعال</span><strong>' . (int) ($dashboard['disabled'] ?? 0) . '</strong></article><article class="stat-card"><span>نیازمند بررسی ارتباط (بیش از ۴۸ ساعت)</span><strong>' . (int) ($dashboard['stale'] ?? 0) . '</strong></article><article class="stat-card"><span>کل برداشت‌ها</span><strong>' . $snapshotTotal . '</strong><small>آخرین دریافت: ' . e((string) ($dashboard['latest_snapshot_at'] ?? 'ثبت نشده')) . '</small></article></section>';
        echo '<form method="get" class="card" style="padding:14px;margin:14px 0"><input type="hidden" name="page" value="hardware-inventory"><div class="form-row"><input type="search" name="q" value="' . e($search) . '" placeholder="جستجو: نام، UUID، Asset Tag، شماره سریال، نرم‌افزار، برچسب یا یادداشت"><button class="btn btn-primary" type="submit">جستجو</button><a class="btn btn-secondary" href="index.php?page=hardware-inventory">پاک‌کردن</a></div></form>';
        echo '<section class="card ticket-table"><div class="table-header"><span>نام دستگاه</span><span>شناسه / برچسب</span><span>وضعیت</span><span>آخرین دریافت</span><span>برداشت‌ها</span></div>';
        foreach ($agents as $agent) {
            $label = trim((string) ($agent['hostname'] ?? '')) ?: (string) $agent['agent_uuid'];
            echo '<a class="table-row" href="index.php?page=hardware-inventory&id=' . (int) $agent['id'] . '"><span class="ticket-title"><b>' . e($label) . '</b><small>' . e((string) $agent['token_label']) . '</small></span><span><code>' . e((string) $agent['agent_uuid']) . '</code><small style="display:block">شماره اموال: ' . e(trim((string) ($agent['asset_tag'] ?? '')) !== '' ? (string) $agent['asset_tag'] : 'ثبت نشده') . '</small></span><span>' . ((int) $agent['is_enabled'] === 1 ? 'فعال' : 'غیرفعال') . '</span><span>' . e((string) ($agent['last_snapshot_at'] ?? 'هنوز دریافت نشده')) . '</span><span>' . (int) $agent['snapshot_count'] . '</span></a>';
        }
        if ($agents === []) echo '<div class="empty-state">Agent منطبقی پیدا نشد. برای ثبت دستگاه جدید، ابتدا ابزار CLI ساخت Agent را اجرا کنید.</div>';
        echo '</section>';
        if ($agentTotal > $pageSize) {
            echo '<nav class="form-row" aria-label="صفحه‌بندی دستگاه‌ها" style="justify-content:center;margin:14px 0">';
            for ($p = 1; $p <= (int) ceil($agentTotal / $pageSize); $p++) {
                if ($p === $agentPage) echo '<strong class="btn btn-primary" aria-current="page">' . $p . '</strong>';
                else echo '<a class="btn btn-secondary" href="index.php?page=hardware-inventory&amp;q=' . rawurlencode($search) . '&amp;page_no=' . $p . '">' . $p . '</a>';
            }
            echo '</nav>';
        }

        if ($selected) {
            $data = $snapshot ? json_decode((string) $snapshot['payload_json'], true) : [];
            $data = is_array($data) ? $data : [];
            $autoValues = hwi_profile_auto_values($data);
            $computer = is_array($data['computer'] ?? null) ? $data['computer'] : [];
            $os = is_array($data['operating_system'] ?? null) ? $data['operating_system'] : [];
            $directory = is_array($data['directory'] ?? null) ? $data['directory'] : [];
            $cpuRows = is_array($data['processors'] ?? null) ? $data['processors'] : [];
            $ramRows = is_array($data['memory_modules'] ?? null) ? $data['memory_modules'] : [];
            $ramBytes = array_sum(array_map(static fn($r): int => is_array($r) ? (int) ($r['Capacity'] ?? 0) : 0, $ramRows));
            $cpuNames = array_values(array_filter(array_map(static fn($r): string => is_array($r) ? (string) ($r['Name'] ?? '') : '', $cpuRows)));
            $cpuLabel = $cpuNames !== [] ? implode(' · ', array_unique($cpuNames)) : 'نامشخص';
            echo '<section class="card" style="padding:20px;margin-top:18px"><h2>شناسنامه: ' . e((string) ($computer['hostname'] ?? $selected['hostname'] ?? $selected['agent_uuid'])) . '</h2><p>زمان برداشت: ' . e((string) ($snapshot['captured_at'] ?? 'بدون داده')) . ' · آخرین ارتباط: ' . e((string) ($selected['last_seen_at'] ?? 'نامشخص')) . '</p>';
            if ($snapshot) {
                echo '<div class="stats-grid"><article class="stat-card"><span>سازنده / مدل</span><strong>' . e(trim((string) ($computer['manufacturer'] ?? '') . ' ' . (string) ($computer['model'] ?? '')) ?: 'نامشخص') . '</strong></article><article class="stat-card"><span>پردازنده</span><strong>' . e($cpuLabel) . '</strong></article><article class="stat-card"><span>حافظه RAM</span><strong>' . ($ramBytes > 0 ? number_format($ramBytes / 1073741824, 1) . ' GB' : 'نامشخص') . '</strong></article><article class="stat-card"><span>سیستم‌عامل</span><strong>' . e((string) ($os['Caption'] ?? 'نامشخص')) . '</strong><small>' . e((string) ($os['Version'] ?? '')) . '</small></article></div>';
                echo '<p>دامنه: ' . e((string) ($computer['domain'] ?? '—')) . ' · OU: ' . e((string) ($directory['organizational_unit'] ?? 'ثبت‌نشده')) . ' · وضعیت AD: ' . e((string) ($directory['status'] ?? 'نامشخص')) . ' · کاربر جاری: ' . e((string) ($computer['current_user'] ?? '—')) . ' · Machine ID: <code>' . e((string) ($computer['machine_id'] ?? '—')) . '</code></p>';
                $gpos = is_array($directory['applied_gpos'] ?? null) ? $directory['applied_gpos'] : [];
                if ($gpos !== []) { echo '<h3>Group Policyهای اعمال‌شده</h3><ul>'; foreach ($gpos as $gpo) if (is_array($gpo)) echo '<li>' . e((string) ($gpo['name'] ?? $gpo['guid'] ?? 'GPO')) . '</li>'; echo '</ul>'; }
                $sections = [
                    'motherboards' => ['برد اصلی', ['Manufacturer','Product','SerialNumber','Version']],
                    'memory_modules' => ['ماژول‌های RAM', ['Manufacturer','PartNumber','Capacity','Speed','SerialNumber']],
                    'physical_disks' => ['دیسک‌های فیزیکی', ['Model','SerialNumber','InterfaceType','MediaType','Size']],
                    'logical_disks' => ['درایوها', ['DeviceID','VolumeName','FileSystem','Size','FreeSpace']],
                    'network_adapters' => ['کارت‌های شبکه', ['Description','MACAddress','IPAddress','DefaultIPGateway']],
                    'graphics_adapters' => ['پردازنده‌های گرافیکی', ['Name','VideoProcessor','DriverVersion','AdapterRAM']],
                    'monitors' => ['نمایشگرها', ['InstanceName','ManufacturerName','ProductCodeID','SerialNumberID']],
                    'printers' => ['چاپگرها', ['Name','DriverName','PortName','Default']],
                ];
                foreach ($sections as $key => [$title, $fields]) {
                    $rows = is_array($data[$key] ?? null) ? $data[$key] : [];
                    if ($rows === []) continue;
                    echo '<h3 style="margin-top:22px">' . e($title) . '</h3><div class="table-scroll"><table class="data-table"><thead><tr>';
                    foreach ($fields as $field) echo '<th>' . e($field) . '</th>';
                    echo '</tr></thead><tbody>';
                    foreach ($rows as $row) {
                        if (!is_array($row)) continue;
                        echo '<tr>';
                        foreach ($fields as $field) {
                            $value = $row[$field] ?? '';
                            if (is_array($value)) $value = implode(', ', array_map('strval', $value));
                            echo '<td>' . e((string) $value) . '</td>';
                        }
                        echo '</tr>';
                    }
                    echo '</tbody></table></div>';
                }
                $software = is_array($data['installed_software'] ?? null) ? $data['installed_software'] : [];
                echo '<h3 style="margin-top:22px">نرم‌افزارهای نصب‌شده (' . count($software) . ')</h3><div class="table-scroll"><table class="data-table"><thead><tr><th>نرم‌افزار</th><th>نسخه</th><th>ناشر</th><th>شناسه رجیستری</th></tr></thead><tbody>';
                foreach (array_slice($software, 0, 250) as $app) {
                    if (!is_array($app)) continue;
                    echo '<tr><td>' . e((string) ($app['name'] ?? '')) . '</td><td>' . e((string) ($app['version'] ?? '')) . '</td><td>' . e((string) ($app['publisher'] ?? '')) . '</td><td>' . e((string) ($app['registry_key'] ?? '')) . '</td></tr>';
                }
                echo '</tbody></table></div><details style="margin-top:18px"><summary>مشاهده JSON خام برداشت</summary><pre dir="ltr" style="white-space:pre-wrap;overflow:auto;max-height:620px;background:var(--surface-2,#f4f4f4);padding:16px;border-radius:10px">' . e(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}') . '</pre></details>';
            } else {
                echo '<p>هنوز هیچ برداشت سخت‌افزاری از این Agent دریافت نشده است.</p>';
            }
            echo '</section>';
            echo '<section class="card" style="padding:18px;margin-top:18px"><h3>تاریخچه برداشت‌های دستگاه (آخرین ۵۰ مورد)</h3>';
            if ($snapshotHistory === []) {
                echo '<p class="muted">هنوز برداشتی برای این دستگاه ثبت نشده است.</p>';
            } else {
                echo '<div class="table-scroll"><table class="data-table"><thead><tr><th>زمان برداشت</th><th>زمان دریافت در سامانه</th><th>وضعیت نمایش</th></tr></thead><tbody>';
                foreach ($snapshotHistory as $historyRow) {
                    $historyId = (int) $historyRow['id'];
                    $isSelectedSnapshot = $snapshot && $historyId === (int) $snapshot['id'];
                    $historyUrl = 'index.php?page=hardware-inventory&id=' . $selectedId . '&snapshot=' . $historyId;
                    echo '<tr><td><a href="' . e($historyUrl) . '">' . e((string) $historyRow['captured_at']) . '</a></td><td>' . e((string) $historyRow['received_at']) . '</td><td>' . ($isSelectedSnapshot ? '<strong>در حال نمایش</strong>' : '<a href="' . e($historyUrl) . '">مشاهده این برداشت</a>') . '</td></tr>';
                }
                echo '</tbody></table></div>';
            }
            if ($snapshot && (int) $snapshot['id'] !== (int) ($snapshotHistory[0]['id'] ?? 0)) {
                echo '<p><a class="btn btn-secondary" href="index.php?page=hardware-inventory&id=' . $selectedId . '">بازگشت به آخرین شناسنامه</a></p>';
            }
            echo '</section>';
            echo '<style>@media print{body *{visibility:hidden!important}#hardware-profile,#hardware-profile *{visibility:visible!important}#hardware-profile{position:absolute;left:0;top:0;width:100%;border:0!important;box-shadow:none!important}#hardware-profile button,#hardware-profile a{display:none!important}}</style><section class="card" style="padding:20px;margin-top:18px" id="hardware-profile"><div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap"><div><h2>شناسنامه کامل دستگاه</h2><p class="muted">ساختار فیلدها مطابق شناسنامه فعلی سامانه؛ مقادیر خودکار از برداشت انتخاب‌شده و مقادیر دستی از فرم مستقل ذخیره می‌شوند.</p></div><div style="display:flex;gap:8px;flex-wrap:wrap">' . ($canExport ? '<button class="btn btn-secondary" type="button" onclick="window.print()">چاپ / ذخیره PDF</button><a class="btn btn-secondary" href="index.php?page=hardware-inventory&id=' . $selectedId . '&export=excel' . ($snapshot ? '&snapshot=' . (int) $snapshot['id'] : '') . '">خروجی Excel</a>' : '') . '</div></div>';
            echo '<div class="form-grid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:12px;margin-top:16px"><div class="form-group"><label>شماره اموال / Asset Tag</label><div class="form-control" style="min-height:38px;padding:9px 11px;overflow-wrap:anywhere">' . e(trim((string) ($selected['asset_tag'] ?? '')) !== '' ? (string) $selected['asset_tag'] : 'ثبت نشده') . '</div></div></div>';
            if ($canManage) echo '<form method="post" action="index.php?page=hardware-inventory&id=' . $selectedId . '">' . csrf_field() . '<input type="hidden" name="hwi_action" value="save_profile">';
            foreach (hwi_profile_sections() as $section) {
                echo '<h3 style="margin:22px 0 12px">' . e((string) $section['title']) . '</h3><div class="form-grid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:12px">';
                foreach ($section['fields'] as $field) {
                    $key = (string) $field['key'];
                    $label = (string) $field['label'];
                    $value = !empty($field['auto']) ? hwi_profile_text($autoValues[$key] ?? '') : (string) ($profileManual[$key] ?? '');
                    echo '<div class="form-group" style="min-width:0"><label for="hwi-profile-' . e($key) . '">' . e($label) . (!empty($field['auto']) ? ' <small class="muted">(خودکار)</small>' : ' <small class="muted">(دستی)</small>') . '</label>';
                    if (!empty($field['auto'])) {
                        echo '<div id="hwi-profile-' . e($key) . '" class="form-control" style="min-height:38px;background:var(--surface-2,#f5f5f5);padding:9px 11px;border-radius:8px;overflow-wrap:anywhere">' . e($value !== '' ? $value : 'در برداشت موجود نیست') . '</div>';
                        $fieldStatus = hwi_profile_field_status($autoValues, $key);
                        if ($fieldStatus !== '') echo '<small class="muted" style="display:block;margin-top:5px">' . e($fieldStatus) . '</small>';
                    } elseif (!$canManage) {
                        echo '<div class="form-control" style="min-height:38px;padding:9px 11px;white-space:pre-wrap;overflow-wrap:anywhere">' . e($value !== '' ? $value : 'ثبت نشده') . '</div>';
                    } elseif (($field['type'] ?? '') === 'textarea') {
                        echo '<textarea id="hwi-profile-' . e($key) . '" name="profile[' . e($key) . ']" rows="3" maxlength="12000">' . e($value) . '</textarea>';
                    } elseif (($field['type'] ?? '') === 'select') {
                        echo '<select id="hwi-profile-' . e($key) . '" name="profile[' . e($key) . ']">';
                        foreach (($field['options'] ?? []) as $option) echo '<option value="' . e((string) $option) . '"' . ((string) $option === $value ? ' selected' : '') . '>' . e((string) ($option !== '' ? $option : '— انتخاب نشده —')) . '</option>';
                        echo '</select>';
                    } elseif (($field['type'] ?? '') === 'bool') {
                        echo '<select id="hwi-profile-' . e($key) . '" name="profile[' . e($key) . ']"><option value=""' . ($value === '' ? ' selected' : '') . '>نامشخص</option><option value="1"' . ($value === '1' ? ' selected' : '') . '>بله</option><option value="0"' . ($value === '0' ? ' selected' : '') . '>خیر</option></select>';
                    } else {
                        $type = ($field['type'] ?? '') === 'date' ? 'date' : 'text';
                        echo '<input id="hwi-profile-' . e($key) . '" type="' . $type . '" name="profile[' . e($key) . ']" value="' . e($value) . '" maxlength="1000">';
                    }
                    echo '</div>';
                }
                echo '</div>';
            }
            if ($canManage) echo '<div style="margin-top:18px"><button class="btn btn-primary" type="submit">ذخیره اطلاعات دستی شناسنامه</button></div></form>';
            echo '</section>';
            echo '<section class="card" style="padding:18px;margin-top:18px"><h3>رخدادهای ممیزی ماژول (آخرین ۵۰ مورد)</h3>';
            if ($eventHistory === []) echo '<p class="muted">رخدادی ثبت نشده است.</p>';
            else { echo '<div class="table-scroll"><table class="data-table"><thead><tr><th>عملیات</th><th>زمان</th><th>جزئیات</th></tr></thead><tbody>';
                foreach ($eventHistory as $eventRow) echo '<tr><td>' . e((string) $eventRow['event_type']) . '</td><td>' . e((string) $eventRow['occurred_at']) . '</td><td><code>' . e((string) $eventRow['payload_json']) . '</code></td></tr>';
                echo '</tbody></table></div>';
            }
            echo '</section>';
            if ($canManage) echo '<section class="card" style="padding:18px;margin-top:18px"><h3>مدیریت Agent این دستگاه</h3><p>برای تعویض توکن، نسخه جدید را در نصب Agent جایگزین کنید. غیرفعال‌سازی، ارسال‌های بعدی را رد می‌کند.</p><div style="display:flex;gap:10px;flex-wrap:wrap"><form method="post" action="index.php?page=hardware-inventory&id=' . $selectedId . '">' . csrf_field() . '<input type="hidden" name="hwi_action" value="rotate_agent_token"><input type="hidden" name="agent_uuid" value="' . e((string) $selected['agent_uuid']) . '"><button class="btn btn-secondary" type="submit">صدور توکن جدید</button></form>';
            if ($canManage && (int) $selected['is_enabled'] === 1) echo '<form method="post" action="index.php?page=hardware-inventory&id=' . $selectedId . '">' . csrf_field() . '<input type="hidden" name="hwi_action" value="revoke_agent"><button class="btn btn-danger" type="submit" onclick="return confirm(\'Agent غیرفعال شود؟\')">غیرفعال‌سازی Agent</button></form>';
            if ($canManage) echo '</div></section>';
            echo '<section class="card" style="padding:20px;margin-top:18px"><h3>شناسه اموال</h3>';
            if ($canManage) echo '<form method="post" action="index.php?page=hardware-inventory&id=' . $selectedId . '" class="form-row">' . csrf_field() . '<input type="hidden" name="hwi_action" value="set_asset_tag"><input type="text" name="asset_tag" maxlength="100" value="' . e((string) ($selected['asset_tag'] ?? '')) . '" placeholder="Asset Tag / شماره اموال"><button class="btn btn-secondary" type="submit">ذخیره شناسه</button></form>';
            else echo '<p>' . e((string) ($selected['asset_tag'] ?? 'ثبت نشده')) . '</p>';
            echo '<h3 style="margin-top:20px">برچسب‌ها و یادداشت‌های دستگاه</h3><div style="display:flex;gap:8px;flex-wrap:wrap">';
            foreach ($tags as $tagRow) {
                echo '<span class="badge">' . e((string) $tagRow['tag']) . '</span>';
                if ($canManage) echo '<form method="post" action="index.php?page=hardware-inventory&id=' . $selectedId . '" style="display:inline">' . csrf_field() . '<input type="hidden" name="hwi_action" value="remove_tag"><input type="hidden" name="tag_id" value="' . (int) $tagRow['id'] . '"><button class="btn btn-secondary" type="submit" aria-label="حذف برچسب">×</button></form>';
            }
            echo '</div>';
            if ($canManage) {
                echo '<form method="post" action="index.php?page=hardware-inventory&id=' . $selectedId . '" class="form-row" style="margin-top:12px">' . csrf_field() . '<input type="hidden" name="hwi_action" value="add_tag"><input type="text" name="tag" maxlength="100" placeholder="برچسب جدید"><button class="btn btn-secondary" type="submit">افزودن برچسب</button></form>';
                echo '<form method="post" action="index.php?page=hardware-inventory&id=' . $selectedId . '" style="margin-top:18px">' . csrf_field() . '<input type="hidden" name="hwi_action" value="save_note"><div class="form-row"><select name="category"><option value="general">عمومی</option><option value="maintenance">تعمیر و نگهداری</option><option value="purchase">خرید</option><option value="warranty">گارانتی</option><option value="incident">خرابی / رخداد</option></select></div><textarea name="note" rows="3" maxlength="8000" required placeholder="یادداشت یا توضیح مربوط به این دستگاه"></textarea><button class="btn btn-primary" type="submit">ثبت یادداشت</button></form>';
            }
            echo '<h4 style="margin-top:20px">سوابق یادداشت</h4>';
            if ($notes === []) echo '<p class="muted">برای این دستگاه یادداشتی ثبت نشده است.</p>';
            foreach ($notes as $noteRow) echo '<article class="card" style="padding:12px;margin:8px 0"><p>' . nl2br(e((string) $noteRow['note'])) . '</p><small>' . e((string) $noteRow['category']) . ' · ' . e((string) ($noteRow['author'] ?? 'کاربر غیرفعال')) . ' · ' . e((string) $noteRow['created_at']) . '</small></article>';
            echo '</section>';
        }
    }
    if ($canManage) echo '<section class="card" style="padding:18px;margin-top:18px"><h2>ثبت Agent جدید</h2><p>برای هر کامپیوتر یک Agent ثبت کنید. توکن پس از ایجاد فقط یک‌بار نمایش داده می‌شود.</p><form method="post" action="index.php?page=hardware-inventory" class="form-row">' . csrf_field() . '<input type="hidden" name="hwi_action" value="create_agent"><input type="text" name="token_label" maxlength="120" placeholder="عنوان Agent / نام دستگاه (اختیاری)"><button class="btn btn-primary" type="submit">ایجاد Agent و صدور توکن</button></form></section>';
    render_footer();
    exit;
}
