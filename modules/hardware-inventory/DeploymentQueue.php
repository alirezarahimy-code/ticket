<?php
declare(strict_types=1);

require_once __DIR__ . '/DomainIntegration.php';

/**
 * Deployment credentials and per-agent tokens are encrypted at rest with a
 * server-side 32-byte key. The key must be supplied through the process
 * environment and must never be committed to the repository or database.
 */
function hwi_deployment_env(string $name, string $default = ''): string
{
    $value = getenv($name);
    if (is_string($value) && trim($value) !== '') return trim($value);
    if (isset($_ENV[$name]) && trim((string)$_ENV[$name]) !== '') return trim((string)$_ENV[$name]);
    if (isset($_SERVER[$name]) && trim((string)$_SERVER[$name]) !== '') return trim((string)$_SERVER[$name]);
    return $default;
}

function hwi_deployment_key(): string
{
    $encoded = '';
    $keyFile = hwi_deployment_env('HWI_DEPLOYMENT_ENCRYPTION_KEY_FILE');
    if ($keyFile !== '') {
        if (!is_file($keyFile) || !is_readable($keyFile)) throw new RuntimeException('فایل کلید رمزنگاری صف نصب در دسترس Worker/PHP نیست.');
        $encoded = trim((string)file_get_contents($keyFile));
        $realKeyPath = realpath($keyFile);
        $appRoot = defined('APP_ROOT') ? realpath((string)APP_ROOT) : false;
        if ($appRoot && $realKeyPath) {
            $rootPrefix = rtrim($appRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if (strncasecmp($realKeyPath, $rootPrefix, strlen($rootPrefix)) === 0) {
                throw new RuntimeException('فایل کلید صف نصب باید خارج از ریشه وب سامانه نگهداری شود.');
            }
        }
    } else {
        if (strtolower(hwi_deployment_env('APP_ENV','production')) === 'production') {
            throw new RuntimeException('در محیط Production فقط فایل کلید ACL-protected با HWI_DEPLOYMENT_ENCRYPTION_KEY_FILE مجاز است.');
        }
        $encoded = hwi_deployment_env('HWI_DEPLOYMENT_ENCRYPTION_KEY');
    }
    if (!function_exists('openssl_encrypt') || !function_exists('openssl_decrypt')) {
        throw new RuntimeException('افزونه OpenSSL برای صف نصب رمز‌شده فعال نیست.');
    }
    $key = base64_decode($encoded, true);
    if (!is_string($key) || strlen($key) !== 32) {
        throw new RuntimeException('کلید رمزنگاری صف نصب تنظیم نشده است. متغیر HWI_DEPLOYMENT_ENCRYPTION_KEY_FILE باید به فایل Base64 حاوی کلید تصادفی ۳۲ بایتی اشاره کند.');
    }
    return $key;
}

function hwi_deployment_encrypt(array $payload): string
{
    $iv = random_bytes(12);
    $tag = '';
    $plain = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($plain)) throw new RuntimeException('ساخت داده امن صف نصب ناموفق بود.');
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', hwi_deployment_key(), OPENSSL_RAW_DATA, $iv, $tag, 'ticket-hwi-deployment-v1', 16);
    if (!is_string($cipher) || strlen($tag) !== 16) throw new RuntimeException('رمزنگاری اطلاعات صف نصب ناموفق بود.');
    return base64_encode($iv . $tag . $cipher);
}

function hwi_deployment_decrypt(string $encoded): array
{
    $raw = base64_decode($encoded, true);
    if (!is_string($raw) || strlen($raw) < 29) throw new RuntimeException('داده رمز‌شده صف نصب خراب است.');
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', hwi_deployment_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), 'ticket-hwi-deployment-v1');
    $data = is_string($plain) ? json_decode($plain, true) : null;
    if (!is_array($data)) throw new RuntimeException('رمزگشایی اطلاعات صف نصب ناموفق بود؛ کلید سرور را بررسی کنید.');
    return $data;
}

function hwi_deployment_uuid(): string
{
    return sprintf('%04x%04x-%04x-4%03x-%04x-%04x%04x%04x', random_int(0,65535), random_int(0,65535), random_int(0,65535), random_int(0,4095), random_int(0,16383) | 32768, random_int(0,65535), random_int(0,65535), random_int(0,65535));
}

function hwi_deployment_audit(PDO $pdo, int $agentId, string $type, array $details = [], ?int $actorId = null): void
{
    $json = json_encode(['actor_id'=>$actorId, 'details'=>$details], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $pdo->prepare('INSERT INTO hardware_inventory_events (agent_id,event_uuid,event_type,occurred_at,payload_json) VALUES (?,?,?,?,?)')
        ->execute([$agentId, hwi_deployment_uuid(), $type, date('Y-m-d H:i:s'), is_string($json) ? $json : '{}']);
}

/** Queue one durable job per selected AD computer; no remote process runs in the web request. */
/**
 * The deployment queue is an optional, opt-in add-on: its two tables are not part
 * of the 1.63.13 migrations, so nothing in the page includes this file. Every entry
 * point below refuses with a plain Persian message instead of failing on a missing
 * table, and the normal (synchronous) install path in DomainIntegration.php keeps
 * working untouched.
 */
function hwi_deployment_queue_ready(PDO $pdo): bool
{
    try {
        foreach (['hardware_inventory_deployment_batches', 'hardware_inventory_deployment_jobs'] as $table) {
            $check = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
            $check->execute([$table]);
            if ((int) $check->fetchColumn() === 0) return false;
        }
    } catch (Throwable) {
        return false;
    }
    return true;
}

function hwi_deployment_queue_require(PDO $pdo): void
{
    if (hwi_deployment_queue_ready($pdo)) return;
    throw new RuntimeException('صف نصب از راه دور در این نصب فعال نیست (جدول‌های صف نصب وجود ندارند). نصب معمولی از صفحهٔ «دریافت فهرست از Active Directory» انجام می‌شود و نیازی به صف ندارد.');
}

function hwi_domain_enqueue_selected(array $selectedHosts, array $credentials, array $user): array
{
    $secureRequest = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || strtolower((string) ($_SERVER['REQUEST_SCHEME'] ?? '')) === 'https';
    if (!$secureRequest) throw new RuntimeException('ارسال رمز حساب نصب فقط از صفحه HTTPS مجاز است.');
    if ($selectedHosts === [] || count($selectedHosts) > 5000) throw new RuntimeException('تعداد رایانه‌های انتخاب‌شده معتبر نیست؛ حداکثر ۵۰۰۰ رایانه مجاز است.');
    if (PHP_OS_FAMILY !== 'Windows') throw new RuntimeException('Worker نصب راه دور باید روی سرور ویندوزی سامانه اجرا شود.');
    $username = trim((string) ($credentials['username'] ?? ''));
    $password = (string) ($credentials['password'] ?? '');
    if ($username === '' || $password === '') throw new RuntimeException('حساب دامنه و رمز دارای دسترسی Administrator مقصدها الزامی است.');
    hwi_deployment_key(); // Fail before registering/rotating any Agent token.
    $script = __DIR__ . '/agent/deploy-via-smb.ps1';
    $publish = __DIR__ . '/agent/publish/win-x64';
    if (!is_file($script) || !is_file($publish . DIRECTORY_SEPARATOR . 'HardwareInventory.Agent.exe')) {
        throw new RuntimeException('بسته Agent ویندوز x64 در مسیر modules/hardware-inventory/agent/publish/win-x64 نصب نشده است.');
    }
    $endpoint = hwi_domain_agent_endpoint();
    if (!preg_match('#^https://#i', $endpoint)) throw new RuntimeException('نشانی API Agent باید HTTPS باشد.');
    $thumbprint = strtoupper(preg_replace('/\\s+/', '', hwi_deployment_env('HWI_AGENT_SIGNER_THUMBPRINT')));
    if (!preg_match('/^[A-F0-9]{40}$/', $thumbprint)) throw new RuntimeException('اثر انگشت ۴۰ رقمی گواهی Code Signing سازمان در HWI_AGENT_SIGNER_THUMBPRINT تنظیم نشده است.');

    $cleanHosts = [];
    foreach ($selectedHosts as $host) {
        $host = trim((string)$host);
        if ($host !== '' && preg_match('/^[A-Za-z0-9._-]{1,190}$/', $host)) $cleanHosts[strtolower($host)] = $host;
    }
    if ($cleanHosts === []) throw new RuntimeException('هیچ نام رایانه معتبری برای صف نصب وجود ندارد.');
    hwi_deployment_queue_require(db());

    // Resolve AD before opening the database transaction; the selected list is
    // revalidated by hwi_domain_register_selected against this same snapshot.
    $directorySnapshot = hwi_ldap_domain_computers(10000);
    $pdo = db();
    hwi_domain_registration_lock($pdo);
    try {
        $pdo->beginTransaction();
        try {
            // Recheck active jobs while holding the shared enrollment lock. This
            // prevents concurrent web requests from rotating a token twice or
            // enqueueing duplicate installs for the same hostname.
            $active = [];
            $hostList = array_values($cleanHosts);
            foreach (array_chunk($hostList, 400) as $chunk) {
                $marks = implode(',', array_fill(0, count($chunk), '?'));
                $q = $pdo->prepare("SELECT DISTINCT LOWER(hostname) FROM hardware_inventory_deployment_jobs WHERE status IN ('queued','running') AND hostname IN ({$marks})");
                $q->execute($chunk);
                foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $name) $active[(string)$name] = true;
            }
            $eligible = [];
            $preErrors = [];
            foreach ($cleanHosts as $key=>$host) {
                if (isset($active[$key])) $preErrors[] = ['hostname'=>$host,'message'=>'برای این رایانه یک عملیات نصب در صف یا در حال اجرا وجود دارد؛ ابتدا همان عملیات را تکمیل یا لغو کنید.'];
                else $eligible[] = $host;
            }
            if ($eligible === []) {
                $pdo->commit();
                return ['batch_id'=>0,'batch_uuid'=>'','queued'=>0,'errors'=>$preErrors];
            }

            // Agent identity/token changes and deployment jobs share one DB
            // transaction: an insert/encryption failure cannot strand a rotated
            // token that was never returned to the operator.
            $registration = hwi_domain_register_selected($eligible, $user, true, false, true, $directorySnapshot, $pdo);
            $tokens = (array) ($registration['tokens'] ?? []);
            $registrationErrors = array_merge($preErrors, (array)($registration['errors'] ?? []));
            if ($tokens === []) {
                $pdo->commit();
                return ['batch_id'=>0, 'batch_uuid'=>'', 'queued'=>0, 'errors'=>$registrationErrors];
            }

            $domain = trim((string) ldap_cfg('domain_suffix', ''));
            $qualifiedUsername = $username;
            if (strpos($qualifiedUsername, '\\') === false && strpos($qualifiedUsername, '@') === false && $domain !== '') {
                $qualifiedUsername = $domain . '\\' . $qualifiedUsername;
            }

            $batchUuid = hwi_deployment_uuid();
            $pdo->prepare("INSERT INTO hardware_inventory_deployment_batches (batch_uuid,created_by,status,total_jobs) VALUES (?,?, 'queued', ?)")
                ->execute([$batchUuid, (int)($user['id'] ?? 0) ?: null, count($tokens)]);
            $batchId = (int) $pdo->lastInsertId();
            $insert = $pdo->prepare("INSERT INTO hardware_inventory_deployment_jobs (batch_id,agent_id,hostname,status,secret_ciphertext) VALUES (?,?,?,'queued',?)");
            foreach ($tokens as $row) {
                $secret = hwi_deployment_encrypt([
                    'username'=>$qualifiedUsername, 'password'=>$password, 'token'=>(string)$row['token'],
                    'agent_uuid'=>(string)$row['uuid'], 'endpoint'=>$endpoint, 'thumbprint'=>$thumbprint,
                ]);
                $insert->execute([$batchId, (int)$row['id'], (string)$row['hostname'], $secret]);
                hwi_deployment_audit($pdo, (int)$row['id'], 'agent_remote_deployment_queued', ['hostname'=>(string)$row['hostname'],'batch_uuid'=>$batchUuid], (int)($user['id'] ?? 0) ?: null);
            }
            foreach ($registrationErrors as $error) {
                if (!empty($error['id'])) hwi_deployment_audit($pdo, (int)$error['id'], 'agent_remote_deployment_blocked', ['hostname'=>(string)($error['hostname'] ?? ''),'reason'=>(string)($error['message'] ?? 'registration_blocked')], (int)($user['id'] ?? 0) ?: null);
            }
            $pdo->commit();
            return ['batch_id'=>$batchId, 'batch_uuid'=>$batchUuid, 'queued'=>count($tokens), 'errors'=>$registrationErrors];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    } finally {
        hwi_domain_registration_unlock($pdo);
    }
}

function hwi_deployment_cancel_batch(int $batchId, int $actorId): void
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT id FROM hardware_inventory_deployment_batches WHERE id=? FOR UPDATE');
        $q->execute([$batchId]);
        if (!$q->fetchColumn()) throw new RuntimeException('دسته نصب پیدا نشد.');
        $pdo->prepare("UPDATE hardware_inventory_deployment_batches SET cancel_requested=1,status='cancelling' WHERE id=? AND status IN ('queued','running','cancelling')")->execute([$batchId]);
        $agents = $pdo->prepare('SELECT agent_id,hostname FROM hardware_inventory_deployment_jobs WHERE batch_id=?');
        $agents->execute([$batchId]);
        foreach ($agents->fetchAll(PDO::FETCH_ASSOC) as $agentRow) {
            hwi_deployment_audit($pdo,(int)$agentRow['agent_id'],'agent_remote_deployment_cancel_requested',['hostname'=>(string)$agentRow['hostname'],'batch_id'=>$batchId],$actorId ?: null);
        }
        $pdo->prepare("UPDATE hardware_inventory_deployment_jobs SET status='cancelled',secret_ciphertext=NULL,completed_at=NOW(),lease_token=NULL,lease_until=NULL WHERE batch_id=? AND status='queued'")->execute([$batchId]);
        $counts = $pdo->prepare("SELECT SUM(status IN ('queued','running')) AS pending,SUM(status='succeeded') AS succeeded,SUM(status='failed') AS failed,SUM(status='offline') AS offline,SUM(status='cancelled') AS cancelled FROM hardware_inventory_deployment_jobs WHERE batch_id=?");
        $counts->execute([$batchId]);
        $c = $counts->fetch(PDO::FETCH_ASSOC) ?: [];
        if ((int)($c['pending'] ?? 0) === 0) {
            $final = 'cancelled';
            $pdo->prepare("UPDATE hardware_inventory_deployment_batches SET status=?,succeeded_jobs=?,failed_jobs=?,offline_jobs=?,cancelled_jobs=?,completed_at=NOW() WHERE id=?")
                ->execute([$final,(int)($c['succeeded']??0),(int)($c['failed']??0),(int)($c['offline']??0),(int)($c['cancelled']??0),$batchId]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** Claim one job atomically. Multiple Windows Task Scheduler workers can run concurrently. */
function hwi_deployment_claim(PDO $pdo, string $workerId): ?array
{
    $pdo->beginTransaction();
    try {
        $sql = "SELECT j.*,b.cancel_requested FROM hardware_inventory_deployment_jobs j
                INNER JOIN hardware_inventory_deployment_batches b ON b.id=j.batch_id
                WHERE ((j.status='queued' AND j.next_attempt_at<=NOW()) OR (j.status='running' AND j.lease_until<NOW()))
                ORDER BY j.id ASC LIMIT 1 FOR UPDATE";
        $row = $pdo->query($sql)->fetch(PDO::FETCH_ASSOC);
        if (!$row) { $pdo->commit(); return null; }
        if ((int)$row['cancel_requested'] === 1) {
            $lease = hwi_deployment_uuid();
            $pdo->prepare("UPDATE hardware_inventory_deployment_jobs SET status='running',lease_token=?,lease_until=DATE_ADD(NOW(),INTERVAL 1 MINUTE) WHERE id=?")->execute([$lease,(int)$row['id']]);
            $row['lease_token']=$lease;
            $pdo->commit();
            hwi_deployment_finish($pdo,$row,'cancelled','عملیات دسته‌ای لغو شده بود؛ نصب اجرا نشد.');
            return ['cancelled'=>true, 'batch_id'=>(int)$row['batch_id']];
        }
        $lease = hwi_deployment_uuid();
        $pdo->prepare("UPDATE hardware_inventory_deployment_jobs SET status='running',attempt_count=attempt_count+1,lease_token=?,lease_until=DATE_ADD(NOW(),INTERVAL 10 MINUTE),started_at=COALESCE(started_at,NOW()) WHERE id=?")
            ->execute([$lease, (int)$row['id']]);
        $pdo->prepare("UPDATE hardware_inventory_deployment_batches SET status='running',started_at=COALESCE(started_at,NOW()) WHERE id=?")->execute([(int)$row['batch_id']]);
        $row['lease_token']=$lease;
        $row['attempt_count']=(int)$row['attempt_count']+1;
        $pdo->commit();
        return $row;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function hwi_deployment_finish(PDO $pdo, array $job, string $status, string $message = '', int $retryAfter = 0): void
{
    $terminal = in_array($status, ['succeeded','failed','offline','cancelled'], true);
    $secretSql = $terminal ? ',secret_ciphertext=NULL' : '';
    $completedSql = $terminal ? ',completed_at=NOW()' : ',next_attempt_at=DATE_ADD(NOW(),INTERVAL ' . max(1,$retryAfter) . ' SECOND)';
    $q = $pdo->prepare("UPDATE hardware_inventory_deployment_jobs SET status=?,last_error=?,lease_token=NULL,lease_until=NULL{$secretSql}{$completedSql} WHERE id=? AND lease_token=?");
    $q->execute([$status, $message !== '' ? substr($message,0,4000) : null, (int)$job['id'], (string)$job['lease_token']]);
    $batchId = (int)$job['batch_id'];
    $counts = $pdo->prepare("SELECT
        SUM(status IN ('queued','running')) AS pending,
        SUM(status='succeeded') AS succeeded,
        SUM(status='failed') AS failed,
        SUM(status='offline') AS offline,
        SUM(status='cancelled') AS cancelled
        FROM hardware_inventory_deployment_jobs WHERE batch_id=?");
    $counts->execute([$batchId]);
    $c = $counts->fetch(PDO::FETCH_ASSOC) ?: [];
    $pending = (int)($c['pending'] ?? 0);
    $cancelCheck = $pdo->prepare('SELECT cancel_requested FROM hardware_inventory_deployment_batches WHERE id=?');
    $cancelCheck->execute([$batchId]);
    $cancelRequested = (int)$cancelCheck->fetchColumn() === 1;
    $finalStatus = $pending > 0 ? 'running' : ($cancelRequested ? 'cancelled' : (((int)($c['succeeded'] ?? 0) > 0 && ((int)($c['failed'] ?? 0) + (int)($c['offline'] ?? 0)) > 0) ? 'completed_with_errors' : (((int)($c['succeeded'] ?? 0) === 0 && ((int)($c['failed'] ?? 0) + (int)($c['offline'] ?? 0)) > 0) ? 'failed' : (((int)($c['cancelled'] ?? 0) > 0) ? 'cancelled' : 'completed'))));
    $pdo->prepare('UPDATE hardware_inventory_deployment_batches SET status=?,succeeded_jobs=?,failed_jobs=?,offline_jobs=?,cancelled_jobs=?,completed_at=IF(? IN (\'completed\',\'completed_with_errors\',\'failed\',\'cancelled\'),NOW(),NULL) WHERE id=?')
        ->execute([$finalStatus,(int)($c['succeeded']??0),(int)($c['failed']??0),(int)($c['offline']??0),(int)($c['cancelled']??0),$finalStatus,$batchId]);
}

function hwi_deployment_run_one(PDO $pdo, string $workerId): bool
{
    $job = hwi_deployment_claim($pdo, $workerId);
    if (!$job) return false;
    if (!empty($job['cancelled'])) return true;
    try {
        $secret = hwi_deployment_decrypt((string)$job['secret_ciphertext']);
        $guard = $pdo->prepare('SELECT b.cancel_requested,a.is_enabled FROM hardware_inventory_deployment_batches b INNER JOIN hardware_inventory_agents a ON a.id=? WHERE b.id=? LIMIT 1');
        $guard->execute([(int)$job['agent_id'],(int)$job['batch_id']]);
        $guardRow = $guard->fetch(PDO::FETCH_ASSOC) ?: [];
        if ((int)($guardRow['cancel_requested'] ?? 0) === 1 || (int)($guardRow['is_enabled'] ?? 0) !== 1) {
            hwi_deployment_finish($pdo,$job,'cancelled',(int)($guardRow['is_enabled'] ?? 0) !== 1 ? 'Agent در سامانه غیرفعال شده است؛ نصب متوقف شد.' : 'عملیات پیش از شروع نصب لغو شد.');
            return true;
        }
        $host = (string)$job['hostname'];
        $probe = hwi_domain_ping_hosts([$host]);
        $key = strtolower($host);
        if (empty($probe[$key])) {
            $attempt = (int)$job['attempt_count'];
            $final = $attempt >= (int)$job['max_attempts'];
            hwi_deployment_finish($pdo,$job,$final?'offline':'queued','رایانه در حال حاضر از شبکه قابل دسترسی نیست؛ تلاش مجدد زمان‌بندی شد.',min(3600,60*(2 ** max(0,$attempt-1))));
            return true;
        }
        $script = __DIR__ . '/agent/deploy-via-smb.ps1';
        $root = (string)(getenv('SystemRoot') ?: getenv('windir') ?: 'C:\\Windows');
        $powershell = rtrim($root,'\\/') . '\\System32\\WindowsPowerShell\\v1.0\\powershell.exe';
        if (!is_file($powershell)) $powershell='powershell.exe';
        $cmd = [$powershell,'-NoProfile','-NonInteractive','-ExecutionPolicy','Bypass','-File',$script,
            '-ComputerName',$host,'-AgentId',(string)$secret['agent_uuid'],'-Endpoint',(string)$secret['endpoint'],
            '-ExpectedSignerThumbprint',(string)$secret['thumbprint']];
        $result = hwi_domain_run_processes(['job'=>['cmd'=>$cmd,'env'=>[
            'ITSM_SCAN_USER'=>(string)$secret['username'],'ITSM_SCAN_PASS'=>(string)$secret['password'],'ITSM_HWI_TOKEN'=>(string)$secret['token']
        ]]],1,300)['job'] ?? ['code'=>-1,'out'=>'','err'=>'Worker process did not start.','timed_out'=>false];
        $output = preg_replace('/^\xEF\xBB\xBF/','',trim((string)$result['out'])) ?? '';
        $start = strpos($output,'{'); $end = strrpos($output,'}');
        $decoded = ($start!==false && $end!==false && $end >= $start) ? json_decode(substr($output,$start,$end-$start+1),true) : null;
        $ok = empty($result['timed_out']) && (int)$result['code']===0 && is_array($decoded) && !empty($decoded['ok']);
        if ($ok) {
            hwi_deployment_finish($pdo,$job,'succeeded','');
            hwi_deployment_audit($pdo,(int)$job['agent_id'],'agent_remote_deployment_succeeded',['hostname'=>$host,'transport'=>'smb-winrm','batch_id'=>(int)$job['batch_id']]);
            return true;
        }
        $detail = trim((string)($result['err'] ?? ''));
        if (!empty($result['timed_out'])) $detail='مهلت نصب Agent به پایان رسید.';
        if ($detail==='' && is_array($decoded)) $detail=(string)($decoded['error'] ?? 'نصب Agent موفق نبود.');
        if ($detail==='') $detail='نصب Agent موفق نبود؛ SMB، WinRM و مجوز Administrator مقصد را بررسی کنید.';
        $permanent = preg_match('/signature|thumbprint|not signed|certificate|امضا|گواهی/i',$detail)===1;
        $attempt=(int)$job['attempt_count'];
        $final = $permanent || $attempt >= (int)$job['max_attempts'];
        $delay = min(3600,60*(2 ** max(0,$attempt-1)));
        hwi_deployment_finish($pdo,$job,$final?'failed':'queued',$detail,$delay);
        hwi_deployment_audit($pdo,(int)$job['agent_id'],'agent_remote_deployment_failed',['hostname'=>$host,'batch_id'=>(int)$job['batch_id'],'attempt'=>$attempt,'retry_scheduled'=>!$final,'error'=>$detail]);
        return true;
    } catch (Throwable $e) {
        $attempt=(int)$job['attempt_count'];
        $final=$attempt >= (int)$job['max_attempts'];
        hwi_deployment_finish($pdo,$job,$final?'failed':'queued',$e->getMessage(),min(3600,60*(2 ** max(0,$attempt-1))));
        hwi_deployment_audit($pdo,(int)$job['agent_id'],'agent_remote_deployment_failed',['hostname'=>(string)$job['hostname'],'batch_id'=>(int)$job['batch_id'],'attempt'=>$attempt,'error'=>$e->getMessage()]);
        return true;
    }
}

function hwi_deployment_worker_run(int $maxJobs = 10, int $idleSeconds = 2): int
{
    if (PHP_SAPI !== 'cli') throw new RuntimeException('Deployment worker is CLI-only.');
    if (PHP_OS_FAMILY !== 'Windows') throw new RuntimeException('Deployment worker requires a Windows server with SMB/WinRM tooling.');
    $pdo = db();
    hwi_deployment_queue_require($pdo);
    hwi_deployment_key();
    $workerId = gethostname() . ':' . getmypid();
    $processed=0;
    for($i=0;$i<max(1,$maxJobs);$i++) {
        if (!hwi_deployment_run_one($pdo,$workerId)) break;
        $processed++;
        if ($idleSeconds>0) usleep(min(10,$idleSeconds)*1000000);
    }
    return $processed;
}
