<?php
declare(strict_types=1);

require_once __DIR__ . '/SwitchSnmp.php';

/**
 * Hardware Inventory profile catalog.
 * Field names, labels, groups and manual/automatic classification are aligned
 * with the existing asset-profile.php definition, without depending on its tables.
 */
function hwi_profile_sections(): array
{
    static $sections = null;
    if ($sections === null) {
        $sections = json_decode(<<<'HWI_PROFILE_JSON'
[{"key":"g_plaque","title":"پلاک‌ها و پلمپ","fields":[{"key":"plaque_number","label":"شماره پلاک کیس","type":"text","auto":false,"full":false},{"key":"plaque_monitor","label":"شماره پلاک مانیتور","type":"text","auto":false,"full":false},{"key":"plaque_printer","label":"شماره پلاک پرینتر","type":"text","auto":false,"full":false},{"key":"plaque_printer2","label":"شماره پلاک پرینتر ۲ (در صورت لزوم)","type":"text","auto":false,"full":false},{"key":"plaque_scanner","label":"شماره پلاک اسکنر","type":"text","auto":false,"full":false},{"key":"case_seal","label":"شماره پلمپ‌های کیس","type":"textarea","auto":false,"full":true}]},{"key":"meta","title":"مشخصات ثبت","fields":[{"key":"record_number","label":"شناسهٔ شناسنامه (نام رایانه)","type":"text","auto":false,"full":false},{"key":"registrar_name","label":"آخرین ویرایشگر شناسنامه","type":"text","auto":false,"full":false},{"key":"registry_date","label":"تاریخ آخرین برداشت","type":"text","auto":false,"full":false}]},{"key":"a_user","title":"مشخصات محیط کاری و کاربر رایانه","fields":[{"key":"unit_name","label":"نام واحد","type":"text","auto":false,"full":false},{"key":"computer_type","label":"نوع رایانه","type":"text","auto":true,"full":false},{"key":"user_login","label":"نام کاربری","type":"text","auto":true,"full":false},{"key":"owner_full_name","label":"نام و نام خانوادگی","type":"text","auto":false,"full":false},{"key":"education","label":"رشته تحصیلی","type":"text","auto":false,"full":false},{"key":"phone","label":"شماره تماس","type":"text","auto":false,"full":false},{"key":"degree","label":"مدرک تحصیلی","type":"select","auto":false,"full":false,"options":["","زیر دیپلم","دیپلم","کاردانی","کارشناسی","کارشناسی ارشد","دکتری","سایر"]},{"key":"skill_level","label":"تسلط کاربر","type":"select","auto":false,"full":false,"options":["","مبتدی","متوسط","خوب","حرفه‌ای","نامشخص"]},{"key":"personnel_number","label":"شماره پرسنلی","type":"text","auto":false,"full":false},{"key":"training_skills","label":"دوره‌ها و مهارت‌های گذرانده‌شده کاربر در زمینه IT (ICDL، …) و دیگر مهارت‌ها","type":"textarea","auto":false,"full":true},{"key":"secure_info","label":"در صورتی که اطلاعات مهم و محرمانه روی رایانه ذخیره می‌شود، توضیح مختصری دهید","type":"textarea","auto":false,"full":true},{"key":"unit_software","label":"نرم‌افزارهای مرتبط با کل واحد (عنوان نرم‌افزار - کاربرد - شرکت سازنده)","type":"textarea","auto":false,"full":true}]},{"key":"b_os","title":"مشخصات سیستم‌عامل","fields":[{"key":"os_name","label":"سیستم‌عامل","type":"text","auto":true,"full":false},{"key":"hostname","label":"نام کامپیوتر","type":"text","auto":true,"full":false},{"key":"machine_serial","label":"سریال دستگاه (BIOS)","type":"text","auto":true,"full":false},{"key":"machine_model","label":"مدل دستگاه","type":"text","auto":true,"full":false},{"key":"windows_serial","label":"شناسه ویندوز (SerialNumber؛ نه کلید محصول)","type":"text","auto":true,"full":false},{"key":"os_version","label":"نسخه","type":"text","auto":true,"full":false},{"key":"os_install_path","label":"محل نصب","type":"text","auto":true,"full":false},{"key":"user_count","label":"تعداد پروفایل‌های کاربری","type":"text","auto":true,"full":false},{"key":"os_install_date","label":"تاریخ نصب","type":"date","auto":true,"full":false}]},{"key":"c_hw","title":"سخت‌افزار","fields":[{"key":"disk1_model","label":"هارد دیسک ۱","type":"text","auto":true,"full":false},{"key":"disk1_capacity","label":"ظرفیت هارد ۱","type":"text","auto":true,"full":false},{"key":"disk1_serial","label":"سریال هارد ۱","type":"text","auto":true,"full":false},{"key":"disk2_model","label":"هارد دیسک ۲","type":"text","auto":true,"full":false},{"key":"disk2_capacity","label":"ظرفیت هارد ۲","type":"text","auto":true,"full":false},{"key":"disk2_serial","label":"سریال هارد ۲","type":"text","auto":true,"full":false},{"key":"motherboard_model","label":"سازنده مادربرد","type":"text","auto":true,"full":false},{"key":"motherboard_product","label":"مدل مادربرد","type":"text","auto":true,"full":false},{"key":"motherboard_serial","label":"سریال مادربرد","type":"text","auto":true,"full":false},{"key":"cpu_model","label":"CPU","type":"text","auto":true,"full":false},{"key":"cpu_serial","label":"شناسه پردازنده (ProcessorId)","type":"text","auto":true,"full":false},{"key":"cpu_cores","label":"هسته","type":"text","auto":true,"full":false},{"key":"ram1","label":"RAM ۱","type":"text","auto":true,"full":false},{"key":"ram2","label":"RAM ۲","type":"text","auto":true,"full":false},{"key":"ram_total","label":"ظرفیت کل RAM","type":"text","auto":true,"full":false},{"key":"gpu1_model","label":"کارت گرافیک ۱","type":"text","auto":true,"full":false},{"key":"gpu1_memory","label":"حافظه گرافیک ۱","type":"text","auto":true,"full":false},{"key":"gpu2_model","label":"کارت گرافیک ۲","type":"text","auto":true,"full":false},{"key":"gpu2_memory","label":"حافظه گرافیک ۲","type":"text","auto":true,"full":false},{"key":"audio","label":"کارت صدا","type":"text","auto":true,"full":false}]},{"key":"d_net","title":"شبکه و مکان استقرار","fields":[{"key":"ip_address","label":"IP","type":"text","auto":true,"full":false},{"key":"mac_address","label":"مک آدرس","type":"text","auto":true,"full":false},{"key":"netcard","label":"کارت شبکه","type":"text","auto":true,"full":false},{"key":"net_node","label":"شماره نود شبکه","type":"text","auto":false,"full":false},{"key":"connected_internet","label":"متصل به اینترنت","type":"bool","auto":false,"full":false},{"key":"connected_network","label":"متصل به شبکه","type":"bool","auto":true,"full":false},{"key":"lock_usb","label":"قفل شده USB","type":"bool","auto":false,"full":false},{"key":"lock_case","label":"پلمپ شده کیس","type":"bool","auto":false,"full":false},{"key":"lock_cd_dvd","label":"قفل CD-DVD R/W","type":"bool","auto":false,"full":false}]},{"key":"e_peripheral","title":"تجهیزات جانبی","fields":[{"key":"monitor_model","label":"مدل مانیتور","type":"text","auto":true,"full":false},{"key":"printer_model","label":"مدل پرینتر","type":"text","auto":true,"full":false},{"key":"scanner_model","label":"مدل اسکنر","type":"text","auto":true,"full":false},{"key":"keyboard_model","label":"مدل صفحه‌کلید","type":"text","auto":true,"full":false},{"key":"mouse_model","label":"مدل ماوس","type":"text","auto":true,"full":false},{"key":"barcode_reader","label":"بارکدخوان","type":"text","auto":true,"full":false}]},{"key":"f_case","title":"کیس، پاور و آنتی‌ویروس","fields":[{"key":"antivirus","label":"آنتی‌ویروس","type":"text","auto":true,"full":false},{"key":"power_model","label":"مدل پاور","type":"text","auto":false,"full":false},{"key":"case_model","label":"مدل کیس","type":"text","auto":true,"full":false}]},{"key":"h_ad","title":"اطلاعات دامنه (Active Directory)","fields":[{"key":"ad_dn","label":"مسیر در دامنه (DN / OU)","type":"text","auto":true,"full":true},{"key":"ad_os","label":"سیستم‌عامل طبق دامنه","type":"text","auto":true,"full":false},{"key":"ad_os_version","label":"نسخه طبق دامنه","type":"text","auto":true,"full":false},{"key":"ad_last_logon","label":"آخرین ورود در دامنه","type":"date","auto":true,"full":false},{"key":"ad_last_seen","label":"آخرین مشاهدهٔ آنلاین","type":"date","auto":true,"full":false},{"key":"ad_scanned_at","label":"آخرین بررسی شبکه","type":"date","auto":true,"full":false},{"key":"ad_online","label":"در شبکه آنلاین است","type":"bool","auto":true,"full":false},{"key":"ad_description","label":"توضیحات دامنه","type":"text","auto":true,"full":true}]}]
HWI_PROFILE_JSON, true, 512, JSON_THROW_ON_ERROR);
    }
    return $sections;
}

function hwi_profile_path(array $source, string $path): mixed
{
    $value = $source;
    foreach (explode('.', $path) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) return null;
        $value = $value[$part];
    }
    return $value;
}

function hwi_profile_text(mixed $value): string
{
    if (is_array($value)) return implode('، ', array_filter(array_map('hwi_profile_text', $value), static fn(string $v): bool => $v !== ''));
    if (is_bool($value)) return $value ? 'بله' : 'خیر';
    if ($value === null) return '';
    return trim((string) $value);
}

/** Convert the snapshot's own capture date to Jalali; never substitute today's date. */
function hwi_profile_jalali_date(string $sourceDate): string
{
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ].*)?$/', trim($sourceDate), $m) !== 1
        || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return '';
    $gy = (int) $m[1];
    $gm = (int) $m[2];
    $gd = (int) $m[3];
    if (function_exists('gregorian_to_jalali')) {
        try {
            [$jy, $jm, $jd] = gregorian_to_jalali($gy, $gm, $gd);
            return sprintf('%04d/%02d/%02d', (int) $jy, (int) $jm, (int) $jd);
        } catch (Throwable) {
            // Fall back to the validated capture date, not the current date.
        }
    }
    return sprintf('%04d-%02d-%02d', $gy, $gm, $gd);
}

/**
 * Serial numbers reported by firmware are often placeholders. Treating them as
 * real values makes distinct computers look identical, so they are blanked.
 * Placeholder list follows common OEM defaults (also filtered by inventory agents such as GLPI/OCS).
 */
function hwi_profile_serial(mixed $value): string
{
    $v = hwi_profile_text($value);
    if ($v === '') return '';
    $norm = trim(strtolower(preg_replace('/[\s_\-.]+/', ' ', $v)));
    $placeholders = ['to be filled by o e m', 'to be filled by oem', 'default string', 'system serial number',
        'chassis serial number', 'serial number', 'not specified', 'not applicable', 'n a', 'n/a', 'na', 'none',
        'unknown', 'invalid', 'null', 'o e m', 'oem', 'empty', 'base board serial number', 'type2 board serial number',
        'xxxxxxxx', 'xxxxxxxxxxxx'];
    if (in_array($norm, $placeholders, true)) return '';
    if (preg_match('/^(0+|f+|x+)$/i', str_replace(' ', '', $norm))) return '';
    return $v;
}

/**
 * Windows reports Version "10.0.19045" and BuildNumber "19045" — the legacy
 * profile concatenated both and printed the build number twice
 * ("10.0.19045 19045"). Append the build only when it is new information.
 */
function hwi_profile_os_version(array $os): string
{
    $version = trim((string) ($os['Version'] ?? ''));
    $build = trim((string) ($os['BuildNumber'] ?? ''));
    if ($build === '') return $version;
    if ($version === '') return $build;
    if (preg_match('/(^|[.\-\s(])' . preg_quote($build, '/') . '$/', $version) === 1) return $version;
    return $version . ' (Build ' . $build . ')';
}

/** Convert the Agent's normalized payload to the legacy 51 automatic fields. */
function hwi_printer_port_is_network(string $port): bool
{
    $port = strtolower(trim($port));
    if ($port === '') return false;
    return str_starts_with($port, '\\\\')
        || str_starts_with($port, 'ip_') || str_starts_with($port, 'tcp')
        || str_starts_with($port, 'wsd') || str_starts_with($port, 'npi')
        || preg_match('/^\d{1,3}(\.\d{1,3}){3}/', $port) === 1;
}

function hwi_printer_kind(array $printer): string
{
    return (!empty($printer['Network']) || hwi_printer_port_is_network((string) ($printer['PortName'] ?? '')))
        ? 'network' : 'local';
}

/** True for OS-internal/virtual printers that must never appear as hardware. */
function hwi_printer_is_virtual(array $printer): bool
{
    $name = strtolower(trim((string) ($printer['Name'] ?? '')));
    $driver = strtolower(trim((string) ($printer['DriverName'] ?? '')));
    $port = strtolower(trim((string) ($printer['PortName'] ?? '')));
    foreach (['portprompt:', 'nul:', 'shrfa', 'file:', 'microsoft', 'pdf', 'xps', 'fax', 'virtual', 'redirected'] as $needle) {
        if ($port !== '' && str_contains($port, $needle)) return true;
    }
    $physical = hwi_printer_port_is_network($port)
        || str_starts_with($port, 'lpt') || str_starts_with($port, 'com')
        || str_starts_with($port, 'usb') || str_starts_with($port, 'dot4') || str_starts_with($port, 'dof4');
    if ($physical) return false;
    $haystack = trim($name . ' ' . $driver);
    foreach (['onenote', 'evernote', 'print to', 'print-to', 'microsoft print', 'pdf', 'xps', 'fax', 'document writer', 'universal document', 'paperless', 'pdfcreator', 'cutepdf', 'adobe pdf', 'acrobat', 'foxit', 'nitro', 'pdf24', 'bullzip', 'dopdf', 'primopdf', 'novapdf', 'pdf-xchange', 'pdf995', 'pdfactory', 'snagit', 'amyuni', 'webex', 'skype', 'virtual', 'redirected', 'image writer', 'notes writer', 'root document printer'] as $needle) {
        if ($haystack !== '' && str_contains($haystack, $needle)) return true;
    }
    return $haystack === '' || str_contains($driver, 'microsoft') || str_contains($name, 'microsoft');
}

function hwi_printer_kind_label(array $printer): string
{
    return hwi_printer_kind($printer) === 'network' ? 'شبکه/اشتراکی' : 'فیزیکی (USB/LPT)';
}

/** Physical printers first, then the shared/network one; virtual printers dropped. */
function hwi_printers_visible(array $printers): array
{
    $rows = [];
    foreach ($printers as $printer) {
        if (!is_array($printer)) continue;
        if (trim((string) ($printer['Name'] ?? '')) === '') continue;
        if (hwi_printer_is_virtual($printer)) continue;
        $rows[] = $printer;
    }
    usort($rows, static fn(array $a, array $b): int =>
        (hwi_printer_kind($a) === 'network' ? 1 : 0) <=> (hwi_printer_kind($b) === 'network' ? 1 : 0));
    return $rows;
}

/** Build a safe editor projection across Ticket installations with different users-table columns. */
function hwi_profile_editor_columns(PDO $pdo): string
{
    $available = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users'")
        ->fetchAll(PDO::FETCH_COLUMN);
    $have = array_flip(array_map('strtolower', $available));
    $columns = ['username'];
    foreach (['full_name','first_name','last_name'] as $optional) {
        if (isset($have[$optional])) $columns[] = $optional;
    }
    return implode(', ', array_map(static fn(string $column): string => 'u.' . $column, $columns));
}

/** Read saved profile and editor together for reports; a missing editor remains unknown. */
function hwi_profile_report_statement(PDO $pdo): PDOStatement
{
    return $pdo->prepare('SELECT p.profile_json, ' . hwi_profile_editor_columns($pdo) . '
        FROM hardware_inventory_profiles p LEFT JOIN users u ON u.id=p.updated_by
        WHERE p.agent_id=? LIMIT 1');
}

function hwi_profile_last_editor(PDO $pdo, int $agentId): ?array
{
    if ($agentId <= 0) return null;
    $q = $pdo->prepare('SELECT ' . hwi_profile_editor_columns($pdo) . ' FROM hardware_inventory_profiles p
        JOIN users u ON u.id=p.updated_by WHERE p.agent_id=? LIMIT 1');
    $q->execute([$agentId]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

function hwi_profile_auto_values(array $payload, ?array $profileEditor = null): array
{
    $computer = is_array($payload['computer'] ?? null) ? $payload['computer'] : [];
    $os = is_array($payload['operating_system'] ?? null) ? $payload['operating_system'] : [];
    $bios = is_array($payload['bios'] ?? null) ? $payload['bios'] : [];
    $directory = is_array($payload['directory'] ?? null) ? $payload['directory'] : [];
    // Switch data is optional: the Collector fills it from LLDP, older payloads have none.
    $switch = is_array($payload['switch'] ?? null) ? $payload['switch'] : [];
    $rows = static function (string $key) use ($payload): array {
        $value = $payload[$key] ?? [];
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    };
    $disks = $rows('physical_disks');
    usort($disks, static function (array $a, array $b): int {
        $ai = (int) ($a['Index'] ?? PHP_INT_MAX);
        $bi = (int) ($b['Index'] ?? PHP_INT_MAX);
        return ($ai <=> $bi) ?: strcasecmp((string) ($a['Model'] ?? ''), (string) ($b['Model'] ?? ''));
    });
    $rams = $rows('memory_modules');
    usort($rams, static function (array $a, array $b): int {
        $ak = (string) ($a['DeviceLocator'] ?? $a['BankLabel'] ?? $a['PartNumber'] ?? '');
        $bk = (string) ($b['DeviceLocator'] ?? $b['BankLabel'] ?? $b['PartNumber'] ?? '');
        return strcasecmp($ak, $bk);
    });
    $gpus = $rows('graphics_adapters');
    usort($gpus, static fn(array $a, array $b): int => strcasecmp((string) ($a['Name'] ?? ''), (string) ($b['Name'] ?? '')));
    $cpuCoreCount = array_sum(array_map(static fn(array $row): int => max(0, (int) ($row['NumberOfCores'] ?? 0)), $rows('processors')));
    $networks = $rows('network_adapters');
    $interfaces = $rows('network_interfaces');
    $pnp = $rows('pnp_devices');
    $audio = $rows('audio_devices');
    $antivirus = $rows('antivirus_products');
    // Agent filters public/default/system/service profiles locally and sends only this count.
    $profileCount = max(0, (int) ($payload['user_profile_count'] ?? 0));

    $first = static function (array $items, string $key): string {
        foreach ($items as $item) {
            $value = trim((string) ($item[$key] ?? ''));
            if ($value !== '') return $value;
        }
        return '';
    };
    $bytes = static function (mixed $value): string {
        if (!is_numeric($value)) return '';
        $size = (float) $value;
        if (!is_finite($size) || $size <= 0) return '';
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $power = min((int) floor(log($size, 1024)), count($units) - 1);
        return number_format($size / (1024 ** $power), 1) . ' ' . $units[$power];
    };

    // Win32_VideoController.AdapterRAM is uint32; exactly 0xFFFFFFFF is the common
    // overflow sentinel for GPUs above 4 GiB. Agents that can read the display class
    // registry key send the real size in MemoryBytes, which wins over the truncated
    // WMI value — otherwise every 6/8/12/24 GB card was recorded with no memory.
    $gpuBytes = static function (array $gpu) use ($bytes): string {
        foreach (['MemoryBytes', 'memory_bytes'] as $exactKey) {
            if (isset($gpu[$exactKey]) && is_numeric($gpu[$exactKey]) && (float) $gpu[$exactKey] > 0) {
                return $bytes($gpu[$exactKey]);
            }
        }
        $raw = $gpu['AdapterRAM'] ?? null;
        if (!is_numeric($raw)) return '';
        $value = (float) $raw;
        if ($value <= 0 || $value === 4294967295.0) return '';
        return $bytes($value);
    };
    $usableIp = static function (mixed $candidate): string {
        $ip = trim((string) $candidate);
        if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) return '';
        if (in_array(strtolower($ip), ['0.0.0.0', '::', '127.0.0.1', '::1'], true)) return '';
        if (strncmp($ip, '169.254.', 8) === 0 || stripos($ip, 'fe80:') === 0) return '';
        return $ip;
    };

    // Match the legacy profile's primary-NIC selection: prefer an adapter with
    // a usable address and default gateway, rather than concatenating loopback,
    // virtual, disconnected and APIPA addresses from every adapter.
    $networkCandidates = [];
    foreach ($networks as $adapter) {
        $ips = array_values(array_filter(array_map($usableIp, (array) ($adapter['IPAddress'] ?? []))));
        if ($ips === []) continue;
        $gateways = array_values(array_filter(array_map($usableIp, (array) ($adapter['DefaultIPGateway'] ?? []))));
        foreach ($ips as $ip) $networkCandidates[] = ['ip' => $ip, 'adapter' => $adapter, 'gateway' => $gateways !== []];
    }
    usort($networkCandidates, static fn(array $a, array $b): int => (int) $b['gateway'] <=> (int) $a['gateway']);
    $primaryNetwork = $networkCandidates[0]['adapter'] ?? [];
    $ip = (string) ($networkCandidates[0]['ip'] ?? '');
    $mac = trim((string) ($primaryNetwork['MACAddress'] ?? ''));
    if ($mac === '') $mac = $first($networks, 'MACAddress');
    $netcard = trim((string) ($primaryNetwork['Description'] ?? ''));
    if ($netcard === '') $netcard = $first($networks, 'Description');
    // The default gateway is the nearest switch address when LLDP reports none.
    $gatewayIp = '';
    foreach ((array) ($primaryNetwork['DefaultIPGateway'] ?? []) as $gatewayCandidate) {
        $gatewayIp = $usableIp($gatewayCandidate);
        if ($gatewayIp !== '') break;
    }
    // A source of "gateway" means no LLDP neighbor was received: the address is the
    // default gateway, not a confirmed switch management IP, so it is left blank
    // instead of showing a wrong switch IP.
    $switchSource = trim((string) ($switch['source'] ?? ''));
    $switchIp = '';
    if ($switchSource !== 'gateway') {
        $switchIp = $usableIp($switch['management_ip'] ?? '')
            ?: $gatewayIp
            ?: $usableIp($switch['gateway_ip'] ?? '');
    }
    // SNMP fallback: when no LLDP neighbor answered, the switch locator reads the
    // switch MAC table directly and fills name/IP/port from the computer's MAC.
    $switchName = trim((string) ($switch['system_name'] ?? ''));
    $switchPort = trim((string) ($switch['port_id'] ?? '')) ?: trim((string) ($switch['port_description'] ?? ''));
    if ($switchPort === '' && function_exists('hwi_switch_link_for_mac')) {
        $switchLink = hwi_switch_link_for_mac($mac);
        if (is_array($switchLink)) {
            $switchName = $switchName !== '' ? $switchName : trim((string) ($switchLink['switch_name'] ?? ''));
            $switchPort = trim((string) ($switchLink['switch_port'] ?? '')) ?: trim((string) ($switchLink['switch_port_desc'] ?? ''));
            $switchIp = $usableIp($switchLink['switch_ip'] ?? '') ?: $switchIp;
        }
    }

    // Summed in floating point for the same 32-bit reason as $bytes(): sixteen
    // gigabytes of RAM otherwise overflows and «ظرفیت کل RAM» stays blank.
    $ramTotalBytes = 0.0;
    foreach ($rams as $ramRow) {
        if (isset($ramRow['Capacity']) && is_numeric($ramRow['Capacity'])) $ramTotalBytes += (float) $ramRow['Capacity'];
    }

    $computerModel = trim((string) ($computer['manufacturer'] ?? '') . ' ' . (string) ($computer['model'] ?? ''));
    $caseModel = trim((string) ($computer['case_manufacturer'] ?? '') . ' ' . (string) ($computer['case_model'] ?? ''));
    if ($caseModel === '') $caseModel = trim((string) ($computer['model'] ?? ''));
    $osName = trim((string) ($os['Caption'] ?? ''));
    $givenComputerType = trim((string) ($computer['computer_type'] ?? ''));
    $computerType = stripos($osName, 'windows') !== false
        ? (stripos($osName, 'server') !== false ? 'Windows Server' : 'Windows client')
        : ($givenComputerType !== '' ? $givenComputerType : $osName);

    $monitorNames = [];
    foreach ($rows('monitors') as $monitor) {
        $friendly = $monitor['UserFriendlyName'] ?? null;
        if (is_array($friendly)) {
            $codes = array_values(array_filter(array_map('intval', $friendly), static fn(int $v): bool => $v > 0 && $v <= 65535));
            if ($codes !== []) {
                $packed = pack('v*', ...$codes);
                if (function_exists('iconv')) $friendly = @iconv('UTF-16LE', 'UTF-8//IGNORE', $packed);
                else $friendly = implode('', array_map(static fn(int $v): string => $v <= 127 ? chr($v) : '', $codes));
            }
        }
        $name = trim(str_replace("\0", '', (string) ($friendly ?? '')));
        if ($name === '') $name = trim((string) ($monitor['Name'] ?? $monitor['MonitorType'] ?? $monitor['InstanceName'] ?? ''));
        if ($name !== '') $monitorNames[] = $name;
    }
    if ($monitorNames === []) {
        foreach ($rows('display_monitors') as $monitor) {
            $name = trim((string) ($monitor['Name'] ?? $monitor['MonitorType'] ?? ''));
            if ($name !== '') $monitorNames[] = $name;
        }
    }
    // WmiMonitorID is unavailable on many VMs and over RDP, and Win32_DesktopMonitor
    // often reports only "Desktop Monitor"; the PnP monitor class still carries the
    // real panel name, so it is the last (not the first) fallback.
    if ($monitorNames === []) {
        foreach ($pnp as $device) {
            if (stripos((string) ($device['PNPClass'] ?? ''), 'monitor') === false) continue;
            $name = trim((string) ($device['Name'] ?? ''));
            if ($name !== '') $monitorNames[] = $name;
        }
    }

    $printerRows = $rows('printers');
    $printerKind = static function (array $printer): string {
        $port = strtolower(trim((string) ($printer['PortName'] ?? '')));
        $network = !empty($printer['Network'])
            || str_starts_with($port, '\\\\')
            || str_starts_with($port, 'ip_') || str_starts_with($port, 'tcp')
            || str_starts_with($port, 'wsd') || str_starts_with($port, 'npi')
            || preg_match('/^\\d{1,3}(\\.\\d{1,3}){3}/', $port);
        return $network ? 'network' : 'local';
    };
    // The virtual-printer rejection lives in one place (hwi_printers_visible) so the
    // device card and the profile can never disagree about what a real printer is.
    $printerRows = hwi_printers_visible($rows('printers'));
    usort($printerRows, static fn(array $a, array $b): int =>
        ($printerKind($a) === 'network' ? 1 : 0) <=> ($printerKind($b) === 'network' ? 1 : 0)
    );
    $printerNames = [];
    if (isset($printerRows[0])) {
        $printerNames[] = trim((string) $printerRows[0]['Name'])
            . ($printerKind($printerRows[0]) === 'network' ? ' (پرینتر شبکه/اشتراکی)' : ' (پرینتر فیزیکی)');
    }
    $scannerNames = [];
    $keyboardNames = [];
    $mouseNames = [];
    $barcodeNames = [];
    foreach ($pnp as $device) {
        $name = trim((string) ($device['Name'] ?? ''));
        $class = trim((string) ($device['PNPClass'] ?? ''));
        if ($name === '') continue;
        if (preg_match('/barcode|bar code|بارکد/i', $name)) $barcodeNames[] = $name;
        if (preg_match('/scanner|image/i', $class . ' ' . $name) && !preg_match('/camera|webcam|دوربین/i', $name)) $scannerNames[] = $name;
        if (stripos($class, 'keyboard') !== false || stripos($name, 'keyboard') !== false) $keyboardNames[] = $name;
        if (stripos($class, 'mouse') !== false || stripos($name, 'mouse') !== false) $mouseNames[] = $name;
    }
    // The legacy profile treats a usable target address as connected; an
    // adapter's "Up" state alone can be a disconnected/virtual interface.
    $networkUp = $ip !== '';

    $rawInstall = trim((string) ($os['InstallDate'] ?? ''));
    $installDate = '';
    if (preg_match('/^(\d{4})-?(\d{2})-?(\d{2})/', $rawInstall, $m)
        && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        $installDate = $m[1] . '-' . $m[2] . '-' . $m[3];
    }
    $currentUser = trim((string) ($computer['current_user'] ?? ''));
    $currentUser = trim((string) preg_replace('/^.*\\\\/', '', $currentUser));

    $registrarName = '';
    if (is_array($profileEditor)) {
        $registrarUsername = trim((string) ($profileEditor['username'] ?? ''));
        $registrarFullName = trim((string) ($profileEditor['full_name'] ?? ''));
        if ($registrarFullName === '') {
            $registrarFullName = trim((string) ($profileEditor['first_name'] ?? '') . ' ' . (string) ($profileEditor['last_name'] ?? ''));
        }
        if ($registrarUsername !== '' && $registrarFullName !== '') {
            $registrarName = $registrarUsername . ' - ' . $registrarFullName;
        } elseif ($registrarUsername !== '') {
            $registrarName = $registrarUsername;
        } else {
            $registrarName = $registrarFullName;
        }
    }

    $values = [
        'computer_type' => $computerType,
        'user_login' => $currentUser,
        'os_name' => $os['Caption'] ?? '',
        'hostname' => $computer['hostname'] ?? '',
        'machine_serial' => hwi_profile_serial($bios['SerialNumber'] ?? '')
            ?: hwi_profile_serial($computer['enclosure_serial'] ?? '')
            ?: hwi_profile_serial($first($rows('motherboards'), 'SerialNumber')),
        'machine_model' => $computerModel,
        'windows_serial' => $os['SerialNumber'] ?? '',
        'os_version' => hwi_profile_os_version($os),
        'os_install_path' => $os['WindowsDirectory'] ?? $os['SystemDrive'] ?? '',
        'user_count' => $profileCount > 0 ? (string) $profileCount : '',
        'os_install_date' => $installDate,
        'disk1_model' => $disks[0]['Model'] ?? '',
        'disk1_capacity' => isset($disks[0]['Size']) ? $bytes($disks[0]['Size']) : '',
        'disk1_serial' => hwi_profile_serial($disks[0]['SerialNumber'] ?? ''),
        'disk2_model' => $disks[1]['Model'] ?? '',
        'disk2_capacity' => isset($disks[1]['Size']) ? $bytes($disks[1]['Size']) : '',
        'disk2_serial' => hwi_profile_serial($disks[1]['SerialNumber'] ?? ''),
        'motherboard_model' => $first($rows('motherboards'), 'Manufacturer'),
        'motherboard_product' => $first($rows('motherboards'), 'Product'),
        'motherboard_serial' => hwi_profile_serial($first($rows('motherboards'), 'SerialNumber')),
        'cpu_model' => $first($rows('processors'), 'Name'),
        'cpu_serial' => $first($rows('processors'), 'ProcessorId'),
        'cpu_cores' => $cpuCoreCount > 0 ? (string) $cpuCoreCount : '',
        'ram1' => isset($rams[0]) ? trim((string) ($rams[0]['Manufacturer'] ?? '') . ' ' . (string) ($rams[0]['PartNumber'] ?? '') . ' ' . $bytes($rams[0]['Capacity'] ?? 0)) : '',
        'ram2' => isset($rams[1]) ? trim((string) ($rams[1]['Manufacturer'] ?? '') . ' ' . (string) ($rams[1]['PartNumber'] ?? '') . ' ' . $bytes($rams[1]['Capacity'] ?? 0)) : '',
        'ram_total' => $ramTotalBytes > 0 ? $bytes($ramTotalBytes) : '',
        'gpu1_model' => $gpus[0]['Name'] ?? '',
        'gpu1_memory' => isset($gpus[0]) ? $gpuBytes($gpus[0]) : '',
        'gpu2_model' => $gpus[1]['Name'] ?? '',
        'gpu2_memory' => isset($gpus[1]) ? $gpuBytes($gpus[1]) : '',
        'audio' => implode('، ', array_values(array_unique(array_filter(array_map(static fn(array $r): string => (string) ($r['Name'] ?? ''), $audio))))),
        'ip_address' => $ip,
        'mac_address' => $mac,
        'netcard' => $netcard,
        'switch_name' => $switchName,
        'switch_ip' => $switchIp,
        'switch_port' => $switchPort,
        'connected_network' => $networkUp,
        'monitor_model' => implode('، ', array_values(array_unique($monitorNames))),
        'printer_model' => implode('، ', array_values(array_unique($printerNames))),
        'scanner_model' => implode('، ', array_values(array_unique($scannerNames))),
        'keyboard_model' => implode('، ', array_values(array_unique($keyboardNames))),
        'mouse_model' => implode('، ', array_values(array_unique($mouseNames))),
        'barcode_reader' => implode('، ', array_values(array_unique($barcodeNames))),
        'antivirus' => implode('، ', array_filter(array_map(static fn(array $r): string => (string) ($r['displayName'] ?? $r['productName'] ?? $r['Name'] ?? ''), $antivirus))),
        'case_model' => $caseModel,
        'ad_dn' => $directory['distinguished_name'] ?? '',
        'ad_os' => $directory['operating_system'] ?? '',
        'ad_os_version' => $directory['operating_system_version'] ?? '',
        'ad_last_logon' => $directory['last_logon'] ?? '',
        'ad_last_seen' => $directory['last_seen'] ?? '',
        'ad_scanned_at' => $directory['scanned_at'] ?? ($payload['captured_at'] ?? ''),
        'ad_online' => array_key_exists('online', $directory) ? (bool) $directory['online'] : '',
        'ad_description' => $directory['description'] ?? '',
    ];

    // A blank field and a field the device refused to fill look identical in the
    // profile, so the reason travels with the value. Serial numbers are the main
    // case: firmware reports OEM placeholders ("To be filled by O.E.M.") that are
    // deliberately discarded, and the operator must see why the cell is empty.
    $notes = [];
    $serialSources = [
        'machine_serial' => [$bios['SerialNumber'] ?? '', $computer['enclosure_serial'] ?? '', $first($rows('motherboards'), 'SerialNumber')],
        'motherboard_serial' => [$first($rows('motherboards'), 'SerialNumber')],
        'disk1_serial' => [$disks[0]['SerialNumber'] ?? ''],
        'disk2_serial' => [$disks[1]['SerialNumber'] ?? ''],
    ];
    foreach ($serialSources as $noteKey => $noteCandidates) {
        if (trim((string) ($values[$noteKey] ?? '')) !== '') continue;
        foreach ($noteCandidates as $noteCandidate) {
            if (trim((string) $noteCandidate) === '') continue;
            $notes[$noteKey] = 'دستگاه مقدار سریال داد ولی مقدار پیش‌فرض کارخانه (OEM) بود و معتبر شمرده نشد';
            break;
        }
    }

    if (trim((string) ($values['switch_port'] ?? '')) === '') {
        $notes['switch_port'] = 'سوییچ پورت را معرفی نکرد؛ LLDP روی سوییچ یا NetLldpAgent روی رایانه فعال نیست';
    }
    if ($switchSource === 'gateway' && trim((string) ($values['switch_ip'] ?? '')) === '') {
        $notes['switch_ip'] = 'آی‌پی سوییچ از LLDP دریافت نشد؛ آدرس دروازهٔ پیش‌فرض به‌جای آی‌پی سوییچ نمایش داده نمی‌شود.';
    }
    $collectionStatus = is_array($payload['collection_status'] ?? null) ? $payload['collection_status'] : [];
    $lldpStatus = is_array($collectionStatus['lldp|MSFT_NetLldpData'] ?? null) ? $collectionStatus['lldp|MSFT_NetLldpData'] : [];
    $selectionReason = (string) ($lldpStatus['selection_reason'] ?? '');
    $selectionNotes = [
        'matched_default_interface' => 'وضعیت LLDP: همسایهٔ متصل به اینترفیس مسیر پیش‌فرض انتخاب شد؛ فیلد خالی از پاسخ سوییچ دریافت نشده است.',
        'matched_chassis_mac' => 'وضعیت LLDP: همسایه با MAC معتبر انتخاب شد؛ فیلد خالی از پاسخ سوییچ دریافت نشده است.',
        'single_neighbor_no_interface_match' => 'وضعیت LLDP: فقط یک همسایه موجود بود و با وجود نبود تطبیق اینترفیس انتخاب شد.',
        'single_neighbor_no_default_interface' => 'وضعیت LLDP: فقط یک همسایه موجود بود؛ اینترفیس مسیر پیش‌فرض شناسایی نشد.',
        'single_neighbor_no_interface_or_mac_match' => 'وضعیت LLDP: فقط یک همسایه موجود بود؛ تطبیق اینترفیس یا MAC در دسترس نبود.',
        'multiple_neighbors_for_default_interface' => 'وضعیت LLDP: چند ردیف برای اینترفیس مسیر پیش‌فرض وجود دارد؛ برای جلوگیری از انتخاب اشتباه، ردیفی انتخاب نشد.',
        'multiple_neighbors_match_chassis_mac' => 'وضعیت LLDP: چند ردیف MAC منطبق دارند؛ برای جلوگیری از انتخاب اشتباه، ردیفی انتخاب نشد.',
        'multiple_neighbors_no_interface_match' => 'وضعیت LLDP: چند همسایه وجود دارد ولی تطبیق اینترفیس مشخص نیست؛ ردیفی انتخاب نشد.',
        'multiple_neighbors_no_interface_or_mac_match' => 'وضعیت LLDP: چند همسایه وجود دارد ولی تطبیق اینترفیس یا MAC مشخص نیست؛ ردیفی انتخاب نشد.',
        'no_neighbors' => 'وضعیت LLDP: هیچ همسایه‌ای برنگشت.',
        'lldp_unavailable' => 'وضعیت LLDP: قابلیت NetLldpAgent در این رایانه در دسترس نیست.',
        'lldp_query_failed' => 'وضعیت LLDP: پرس‌وجوی همسایه ناموفق بود؛ جزئیات در collection_status ثبت شده است.',
    ];
    $selectionNote = $selectionNotes[$selectionReason] ?? '';
    if ($selectionNote !== '') {
        foreach (['switch_name', 'switch_ip', 'switch_port'] as $switchField) {
            if (trim((string) ($values[$switchField] ?? '')) === '') $notes[$switchField] = $selectionNote;
        }
    }

    // Keep per-field source health beside the value. A blank caused by a failed
    // WMI query must not look identical to a successful query that found no device.
    $fieldQueries = [
        'root/cimv2|Win32_ComputerSystem' => ['computer_type','user_login','machine_model','hostname'],
        'root/cimv2|Win32_SystemEnclosure' => ['computer_type','case_model','machine_serial'],
        'root/cimv2|Win32_BIOS' => ['machine_serial'],
        'root/microsoft/windows/storage|MSFT_PhysicalDisk' => ['disk1_model','disk1_capacity','disk1_serial','disk2_model','disk2_capacity','disk2_serial'],
        'root/cimv2|Win32_OperatingSystem' => ['os_name','windows_serial','os_version','os_install_path','os_install_date'],
        'root/cimv2|Win32_UserProfile' => ['user_count'],
        'root/cimv2|Win32_PhysicalMemory' => ['ram1','ram2','ram_total'],
        'root/cimv2|Win32_DiskDrive' => ['disk1_model','disk1_capacity','disk1_serial','disk2_model','disk2_capacity','disk2_serial'],
        'root/cimv2|Win32_BaseBoard' => ['motherboard_model','motherboard_product','motherboard_serial','machine_serial'],
        'root/cimv2|Win32_Processor' => ['cpu_model','cpu_serial','cpu_cores'],
        'root/cimv2|Win32_VideoController' => ['gpu1_model','gpu1_memory','gpu2_model','gpu2_memory'],
        'root/cimv2|Win32_NetworkAdapterConfiguration' => ['ip_address','mac_address','netcard','connected_network','switch_ip'],
        'lldp|MSFT_NetLldpData' => ['switch_name','switch_ip','switch_port'],
        'root/cimv2|Win32_SoundDevice' => ['audio'],
        'root/wmi|WmiMonitorID' => ['monitor_model'],
        'root/cimv2|Win32_DesktopMonitor' => ['monitor_model'],
        'root/cimv2|Win32_Printer' => ['printer_model'],
        'root/cimv2|Win32_PnPEntity' => ['scanner_model','keyboard_model','mouse_model','barcode_reader'],
        'root/SecurityCenter2|AntiVirusProduct' => ['antivirus'],
    ];
    $provenance = [];
    foreach ($fieldQueries as $queryKey => $fieldKeys) {
        $queryStatus = is_array($collectionStatus[$queryKey] ?? null) ? $collectionStatus[$queryKey] : null;
        $state = $queryStatus === null || ($queryStatus['attempted'] ?? true) === false || !array_key_exists('ok', $queryStatus) || $queryStatus['ok'] === null
            ? 'not_attempted'
            : (($queryStatus['ok'] ?? false) === true ? ((int) ($queryStatus['count'] ?? 0) === 0 ? 'empty' : 'success') : 'failed');
        $entry = [
            'collector' => $queryKey,
            'state' => $state,
            'count' => isset($queryStatus['count']) ? (int) $queryStatus['count'] : null,
            'error' => (string) ($queryStatus['error'] ?? ''),
            'last_attempt_at' => (string) ($queryStatus['last_attempt_at'] ?? ''),
            'last_success_at' => (string) ($queryStatus['last_success_at'] ?? ''),
        ];
        foreach ($fieldKeys as $fieldKey) $provenance[$fieldKey][] = $entry;
    }
    $directoryStatus = (string) ($directory['status'] ?? '');
    $directoryState = $directoryStatus === 'synchronized' ? 'success'
        : ($directoryStatus === 'not_domain_joined' ? 'not_applicable'
        : ($directoryStatus === '' ? 'not_attempted' : 'failed'));
    foreach (['ad_dn','ad_os','ad_os_version','ad_last_logon','ad_last_seen','ad_scanned_at','ad_online','ad_description'] as $fieldKey) {
        $provenance[$fieldKey][] = ['collector'=>'Active Directory','state'=>$directoryState,'count'=>null,'error'=>(string)($directory['error'] ?? '')];
    }
    $values['_field_provenance'] = $provenance;
    $values['_field_notes'] = $notes;
    return $values;
}

/**
 * Filled/applicable counters for the automatic and manual halves of the profile.
 * Fields that do not apply to the device (the eight AD fields on a workgroup PC)
 * are excluded from the automatic denominator instead of looking "missing".
 */
/**
 * Values the operator typed into an automatic-but-correctable field (the switch
 * triple). They are kept next to the manual form so a new snapshot fills the
 * field again, while a non-empty correction always wins over the collection.
 */
function hwi_profile_auto_overrides(?string $profileJson): array
{
    if ($profileJson === null || trim($profileJson) === '') return [];
    $decoded = json_decode($profileJson, true);
    if (!is_array($decoded)) return [];
    $overrides = $decoded['_auto_overrides'] ?? [];
    if (!is_array($overrides)) return [];

    $clean = [];
    foreach ($overrides as $key => $value) {
        if (!is_string($key) || !is_scalar($value)) continue;
        $text = trim((string) $value);
        if ($text !== '') $clean[$key] = $text;
    }
    return $clean;
}

/**
 * Apply the operator corrections on top of the collected values so every reader
 * (page, dashboard, handover, reports, Excel) sees the same final value.
 */
function hwi_profile_apply_overrides(array $values, array $overrides): array
{
    foreach ($overrides as $key => $value) {
        $values[$key] = $value;
    }
    return $values;
}

/**
 * Field counters shown in the guide and the reports. They are derived from the
 * catalog instead of being typed into sentences, so a field can never be counted
 * twice and the numbers can never drift away from the actual sheet again.
 *
 * @return array{total:int, auto:int, manual:int, editable:int}
 */
function hwi_profile_counts(): array
{
    $counts = ['total' => 0, 'auto' => 0, 'manual' => 0, 'editable' => 0];
    foreach (hwi_profile_sections() as $section) {
        foreach ($section['fields'] as $field) {
            $counts['total']++;
            if (!empty($field['auto'])) {
                $counts['auto']++;
                if (!empty($field['editable'])) $counts['editable']++;
            } else {
                $counts['manual']++;
            }
        }
    }
    return $counts;
}

function hwi_profile_completeness(array $autoValues, array $manual): array
{
    $autoFilled = 0;
    $autoApplicable = 0;
    $autoMissing = [];
    $manualFilled = 0;
    $manualTotal = 0;
    $manualMissing = [];
    foreach (hwi_profile_sections() as $section) {
        foreach ($section['fields'] as $field) {
            $key = (string) $field['key'];
            if (!empty($field['auto'])) {
                $applicable = true;
                foreach (($autoValues['_field_provenance'][$key] ?? []) as $source) {
                    if (is_array($source) && ($source['state'] ?? '') === 'not_applicable') $applicable = false;
                }
                if (!$applicable) continue;
                $autoApplicable++;
                if (trim(hwi_profile_text($autoValues[$key] ?? '')) !== '') $autoFilled++;
                else $autoMissing[] = $key;
                continue;
            }
            $manualTotal++;
            if (trim((string) ($manual[$key] ?? '')) !== '') $manualFilled++;
            else $manualMissing[] = $key;
        }
    }
    return [
        'auto_filled' => $autoFilled,
        'auto_total' => $autoApplicable,
        'auto_percent' => $autoApplicable > 0 ? (int) round($autoFilled * 100 / $autoApplicable) : 0,
        'manual_filled' => $manualFilled,
        'manual_total' => $manualTotal,
        'auto_missing' => $autoMissing,
        'manual_missing' => $manualMissing,
    ];
}

/**
 * Human-readable collection status for an automatic profile field.
 * $filled tells whether the cell ended up with a value: a query that succeeded
 * while the device returned no property value (a blank ProcessorId, a missing
 * AdapterRAM) must not be reported as a healthy automatic field.
 */
function hwi_profile_field_status(array $autoValues, string $fieldKey, bool $filled = true): string
{
    $sources = $autoValues['_field_provenance'][$fieldKey] ?? [];
    if (!is_array($sources) || $sources === []) return '';
    if (!$filled) {
        $note = (string) ($autoValues['_field_notes'][$fieldKey] ?? '');
        if ($note !== '') return $note;
        $states = array_values(array_unique(array_map(static fn(array $source): string => (string) ($source['state'] ?? 'not_attempted'), array_filter($sources, 'is_array'))));
        if (in_array('success', $states, true)) return 'برداشت انجام شد ولی دستگاه برای این فیلد مقداری برنگرداند';
        if (in_array('failed', $states, true)) {
            $errors = array_values(array_unique(array_filter(array_map(static fn(array $source): string => (string) ($source['error'] ?? ''), array_filter($sources, 'is_array')))));
            return 'بررسی ناموفق' . ($errors !== [] ? ' (' . implode('، ', $errors) . ')' : '');
        }
        if (in_array('not_applicable', $states, true)) return 'این رایانه عضو دامنه نیست';
        return 'این بخش در این برداشت بررسی نشده است';
    }
    $states = array_values(array_unique(array_map(static fn(array $source): string => (string)($source['state'] ?? 'not_attempted'), array_filter($sources, 'is_array'))));
    // Fields with redundant sources (GLPI-style fallbacks): one working source is enough.
    $redundant = preg_match('/^(disk[12]_(model|capacity|serial)|machine_serial)$/', $fieldKey) === 1;
    if ($redundant && in_array('success', $states, true)) return '';
    if (in_array('failed', $states, true)) {
        $errors = array_values(array_unique(array_filter(array_map(static fn(array $source): string => (string)($source['error'] ?? ''), array_filter($sources, 'is_array')))));
        return 'بررسی ناموفق' . ($errors !== [] ? ' (' . implode('، ', $errors) . ')' : '');
    }
    if (in_array('success', $states, true)) return '';
    if (in_array('empty', $states, true)) return 'پرس‌وجو موفق بود؛ موردی برای این فیلد پیدا نشد';
    if (in_array('not_applicable', $states, true)) return 'این رایانه عضو دامنه نیست';
    return 'این بخش در این برداشت بررسی نشده است';
}

