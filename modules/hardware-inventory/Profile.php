<?php
declare(strict_types=1);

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
[{"key":"g_plaque","title":"پلاک‌ها و پلمپ","fields":[{"key":"plaque_number","label":"شماره پلاک کیس","type":"text","auto":false,"full":false},{"key":"plaque_monitor","label":"شماره پلاک مانیتور","type":"text","auto":false,"full":false},{"key":"plaque_printer","label":"شماره پلاک پرینتر","type":"text","auto":false,"full":false},{"key":"plaque_printer2","label":"شماره پلاک پرینتر ۲ (در صورت لزوم)","type":"text","auto":false,"full":false},{"key":"plaque_scanner","label":"شماره پلاک اسکنر","type":"text","auto":false,"full":false},{"key":"case_seal","label":"شماره پلمپ‌های کیس","type":"textarea","auto":false,"full":true}]},{"key":"meta","title":"مشخصات ثبت","fields":[{"key":"record_number","label":"شماره شناسنامه","type":"text","auto":false,"full":false},{"key":"registrar_name","label":"نام کاربر (ثبت‌کننده)","type":"text","auto":false,"full":false},{"key":"registry_date","label":"تاریخ ثبت","type":"date","auto":false,"full":false}]},{"key":"a_user","title":"مشخصات محیط کاری و کاربر رایانه","fields":[{"key":"unit_name","label":"نام واحد","type":"text","auto":false,"full":false},{"key":"computer_type","label":"نوع رایانه","type":"text","auto":true,"full":false},{"key":"user_login","label":"نام کاربری","type":"text","auto":true,"full":false},{"key":"owner_full_name","label":"نام و نام خانوادگی","type":"text","auto":false,"full":false},{"key":"education","label":"رشته تحصیلی","type":"text","auto":false,"full":false},{"key":"phone","label":"شماره تماس","type":"text","auto":false,"full":false},{"key":"degree","label":"مدرک تحصیلی","type":"select","auto":false,"full":false,"options":["","زیر دیپلم","دیپلم","کاردانی","کارشناسی","کارشناسی ارشد","دکتری","سایر"]},{"key":"skill_level","label":"تسلط کاربر","type":"select","auto":false,"full":false,"options":["","مبتدی","متوسط","خوب","حرفه‌ای","نامشخص"]},{"key":"personnel_number","label":"شماره پرسنلی","type":"text","auto":false,"full":false},{"key":"training_skills","label":"دوره‌ها و مهارت‌های گذرانده‌شده کاربر در زمینه IT (ICDL، …) و دیگر مهارت‌ها","type":"textarea","auto":false,"full":true},{"key":"secure_info","label":"در صورتی که اطلاعات مهم و محرمانه روی رایانه ذخیره می‌شود، توضیح مختصری دهید","type":"textarea","auto":false,"full":true},{"key":"unit_software","label":"نرم‌افزارهای مرتبط با کل واحد (عنوان نرم‌افزار - کاربرد - شرکت سازنده)","type":"textarea","auto":false,"full":true}]},{"key":"b_os","title":"مشخصات سیستم‌عامل","fields":[{"key":"os_name","label":"سیستم‌عامل","type":"text","auto":true,"full":false},{"key":"hostname","label":"نام کامپیوتر","type":"text","auto":true,"full":false},{"key":"machine_serial","label":"سریال دستگاه (BIOS)","type":"text","auto":true,"full":false},{"key":"machine_model","label":"مدل دستگاه","type":"text","auto":true,"full":false},{"key":"windows_serial","label":"شناسه ویندوز (SerialNumber؛ نه کلید محصول)","type":"text","auto":true,"full":false},{"key":"os_version","label":"نسخه","type":"text","auto":true,"full":false},{"key":"os_install_path","label":"محل نصب","type":"text","auto":true,"full":false},{"key":"user_count","label":"تعداد پروفایل‌های کاربری","type":"text","auto":true,"full":false},{"key":"os_install_date","label":"تاریخ نصب","type":"date","auto":true,"full":false}]},{"key":"c_hw","title":"سخت‌افزار","fields":[{"key":"disk1_model","label":"هارد دیسک ۱","type":"text","auto":true,"full":false},{"key":"disk1_capacity","label":"ظرفیت هارد ۱","type":"text","auto":true,"full":false},{"key":"disk1_serial","label":"سریال هارد ۱","type":"text","auto":true,"full":false},{"key":"disk2_model","label":"هارد دیسک ۲","type":"text","auto":true,"full":false},{"key":"disk2_capacity","label":"ظرفیت هارد ۲","type":"text","auto":true,"full":false},{"key":"disk2_serial","label":"سریال هارد ۲","type":"text","auto":true,"full":false},{"key":"motherboard_model","label":"سازنده مادربرد","type":"text","auto":true,"full":false},{"key":"motherboard_product","label":"مدل مادربرد","type":"text","auto":true,"full":false},{"key":"motherboard_serial","label":"سریال مادربرد","type":"text","auto":true,"full":false},{"key":"cpu_model","label":"CPU","type":"text","auto":true,"full":false},{"key":"cpu_serial","label":"شناسه پردازنده (ProcessorId)","type":"text","auto":true,"full":false},{"key":"cpu_cores","label":"هسته","type":"text","auto":true,"full":false},{"key":"ram1","label":"RAM ۱","type":"text","auto":true,"full":false},{"key":"ram2","label":"RAM ۲","type":"text","auto":true,"full":false},{"key":"ram_total","label":"ظرفیت کل RAM","type":"text","auto":true,"full":false},{"key":"gpu1_model","label":"کارت گرافیک ۱","type":"text","auto":true,"full":false},{"key":"gpu1_memory","label":"حافظه گرافیک ۱","type":"text","auto":true,"full":false},{"key":"gpu2_model","label":"کارت گرافیک ۲","type":"text","auto":true,"full":false},{"key":"gpu2_memory","label":"حافظه گرافیک ۲","type":"text","auto":true,"full":false},{"key":"audio","label":"کارت صدا","type":"text","auto":true,"full":false}]},{"key":"d_net","title":"شبکه و مکان استقرار","fields":[{"key":"ip_address","label":"IP","type":"text","auto":true,"full":false},{"key":"mac_address","label":"مک آدرس","type":"text","auto":true,"full":false},{"key":"netcard","label":"کارت شبکه","type":"text","auto":true,"full":false},{"key":"net_node","label":"شماره نود شبکه","type":"text","auto":false,"full":false},{"key":"connected_internet","label":"متصل به اینترنت","type":"bool","auto":false,"full":false},{"key":"connected_network","label":"متصل به شبکه","type":"bool","auto":true,"full":false},{"key":"lock_usb","label":"قفل شده USB","type":"bool","auto":false,"full":false},{"key":"lock_case","label":"پلمپ شده کیس","type":"bool","auto":false,"full":false},{"key":"lock_cd_dvd","label":"قفل CD-DVD R/W","type":"bool","auto":false,"full":false}]},{"key":"e_peripheral","title":"تجهیزات جانبی","fields":[{"key":"monitor_model","label":"مدل مانیتور","type":"text","auto":true,"full":false},{"key":"printer_model","label":"مدل پرینتر","type":"text","auto":true,"full":false},{"key":"scanner_model","label":"مدل اسکنر","type":"text","auto":true,"full":false},{"key":"keyboard_model","label":"مدل صفحه‌کلید","type":"text","auto":true,"full":false},{"key":"mouse_model","label":"مدل ماوس","type":"text","auto":true,"full":false},{"key":"barcode_reader","label":"بارکدخوان","type":"text","auto":true,"full":false}]},{"key":"f_case","title":"کیس، پاور و آنتی‌ویروس","fields":[{"key":"antivirus","label":"آنتی‌ویروس","type":"text","auto":true,"full":false},{"key":"power_model","label":"مدل پاور","type":"text","auto":false,"full":false},{"key":"case_model","label":"مدل کیس","type":"text","auto":true,"full":false}]},{"key":"h_ad","title":"اطلاعات دامنه (Active Directory)","fields":[{"key":"ad_dn","label":"مسیر در دامنه (DN / OU)","type":"text","auto":true,"full":true},{"key":"ad_os","label":"سیستم‌عامل طبق دامنه","type":"text","auto":true,"full":false},{"key":"ad_os_version","label":"نسخه طبق دامنه","type":"text","auto":true,"full":false},{"key":"ad_last_logon","label":"آخرین ورود در دامنه","type":"date","auto":true,"full":false},{"key":"ad_last_seen","label":"آخرین مشاهدهٔ آنلاین","type":"date","auto":true,"full":false},{"key":"ad_scanned_at","label":"آخرین بررسی شبکه","type":"date","auto":true,"full":false},{"key":"ad_online","label":"در شبکه آنلاین است","type":"bool","auto":true,"full":false},{"key":"ad_description","label":"توضیحات دامنه","type":"text","auto":true,"full":true}]}]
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

/** Convert the Agent's normalized payload to the legacy 51 automatic fields. */
function hwi_profile_auto_values(array $payload): array
{
    $computer = is_array($payload['computer'] ?? null) ? $payload['computer'] : [];
    $os = is_array($payload['operating_system'] ?? null) ? $payload['operating_system'] : [];
    $bios = is_array($payload['bios'] ?? null) ? $payload['bios'] : [];
    $directory = is_array($payload['directory'] ?? null) ? $payload['directory'] : [];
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
    $networks = $rows('network_adapters');
    $interfaces = $rows('network_interfaces');
    $pnp = $rows('pnp_devices');
    $audio = $rows('audio_devices');
    $antivirus = $rows('antivirus_products');
    // Match the legacy shenasname: count real user profiles, not merely all
    // Win32_UserProfile rows (Public/Default/system profiles are not users).
    $userProfiles = $rows('user_profiles');
    $profileKeys = [];
    foreach ($userProfiles as $userProfile) {
        $path = trim((string) ($userProfile['LocalPath'] ?? ''));
        $name = trim((string) ($userProfile['Name'] ?? ''));
        if ($name === '' && $path !== '') $name = basename(str_replace('\\', '/', $path));
        if ($name === '' || preg_match('/\$/', $name)
            || in_array(strtolower($name), ['public','default','default user','all users','defaultuser0','systemprofile','localservice','networkservice'], true)) continue;
        $sid = trim((string) ($userProfile['SID'] ?? ''));
        $profileKeys[$sid !== '' ? $sid : strtolower($name)] = true;
    }
    $profileCount = $userProfiles !== [] ? count($profileKeys) : max(0, (int) ($payload['user_profile_count'] ?? 0));

    $first = static function (array $items, string $key): string {
        foreach ($items as $item) {
            $value = trim((string) ($item[$key] ?? ''));
            if ($value !== '') return $value;
        }
        return '';
    };
    $bytes = static function (mixed $value): string {
        $size = (int) $value;
        if ($size <= 0) return '';
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $power = min((int) floor(log($size, 1024)), count($units) - 1);
        return number_format($size / (1024 ** $power), 1) . ' ' . $units[$power];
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
    $printerIsVirtual = static function (array $printer) use ($printerKind): bool {
        $name = strtolower(trim((string) ($printer['Name'] ?? '')));
        $driver = strtolower(trim((string) ($printer['DriverName'] ?? '')));
        $port = strtolower(trim((string) ($printer['PortName'] ?? '')));
        foreach (['portprompt:', 'nul:', 'shrfa', 'file:', 'microsoft', 'pdf', 'xps', 'fax', 'virtual', 'redirected'] as $needle) {
            if ($port !== '' && str_contains($port, $needle)) return true;
        }
        $physical = $port !== '' && (
            str_starts_with($port, 'lpt') || str_starts_with($port, 'com')
            || str_starts_with($port, 'usb') || str_starts_with($port, 'dot4')
            || str_starts_with($port, 'wsd') || str_starts_with($port, 'ip_')
            || str_starts_with($port, 'tcp') || str_starts_with($port, 'npi')
            || str_starts_with($port, '\\\\')
            || preg_match('/^\\d{1,3}(\\.\\d{1,3}){3}/', $port)
        );
        if ($physical) return false;
        $haystack = trim($name . ' ' . $driver);
        foreach (['onenote','evernote','print to','print-to','microsoft print','print to pdf','pdf','xps','fax','document writer','universal document','paperless','pdfcreator','cutepdf','adobe pdf','acrobat','foxit','nitro','pdf24','bullzip','dopdf','primopdf','novapdf','pdf-xchange','pdf995','pdfactory','snagit','amyuni','webex','skype','virtual','redirected','image writer','microsoft xps','microsoft shared fax','root document printer','notes writer'] as $needle) {
            if ($haystack !== '' && str_contains($haystack, $needle)) return true;
        }
        return str_contains($driver, 'microsoft') || str_contains($name, 'microsoft');
    };
    $printerRows = array_values(array_filter($printerRows, static fn(array $printer): bool =>
        trim((string) ($printer['Name'] ?? '')) !== '' && !$printerIsVirtual($printer)
    ));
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

    return [
        'computer_type' => $computerType,
        'user_login' => $currentUser,
        'os_name' => $os['Caption'] ?? '',
        'hostname' => $computer['hostname'] ?? '',
        'machine_serial' => $bios['SerialNumber'] ?? '',
        'machine_model' => $computerModel,
        'windows_serial' => $os['SerialNumber'] ?? '',
        'os_version' => trim((string) ($os['Version'] ?? '') . ' ' . (string) ($os['BuildNumber'] ?? '')),
        'os_install_path' => $os['WindowsDirectory'] ?? $os['SystemDrive'] ?? '',
        'user_count' => $profileCount > 0 ? (string) $profileCount : '',
        'os_install_date' => $installDate,
        'disk1_model' => $disks[0]['Model'] ?? '',
        'disk1_capacity' => isset($disks[0]['Size']) ? $bytes($disks[0]['Size']) : '',
        'disk1_serial' => $disks[0]['SerialNumber'] ?? '',
        'disk2_model' => $disks[1]['Model'] ?? '',
        'disk2_capacity' => isset($disks[1]['Size']) ? $bytes($disks[1]['Size']) : '',
        'disk2_serial' => $disks[1]['SerialNumber'] ?? '',
        'motherboard_model' => $first($rows('motherboards'), 'Manufacturer'),
        'motherboard_product' => $first($rows('motherboards'), 'Product'),
        'motherboard_serial' => $first($rows('motherboards'), 'SerialNumber'),
        'cpu_model' => $first($rows('processors'), 'Name'),
        'cpu_serial' => $first($rows('processors'), 'ProcessorId'),
        'cpu_cores' => $first($rows('processors'), 'NumberOfCores'),
        'ram1' => isset($rams[0]) ? trim((string) ($rams[0]['Manufacturer'] ?? '') . ' ' . (string) ($rams[0]['PartNumber'] ?? '') . ' ' . $bytes($rams[0]['Capacity'] ?? 0)) : '',
        'ram2' => isset($rams[1]) ? trim((string) ($rams[1]['Manufacturer'] ?? '') . ' ' . (string) ($rams[1]['PartNumber'] ?? '') . ' ' . $bytes($rams[1]['Capacity'] ?? 0)) : '',
        'ram_total' => array_sum(array_map(static fn(array $r): int => (int) ($r['Capacity'] ?? 0), $rams)) > 0
            ? $bytes(array_sum(array_map(static fn(array $r): int => (int) ($r['Capacity'] ?? 0), $rams))) : '',
        'gpu1_model' => $gpus[0]['Name'] ?? '',
        'gpu1_memory' => isset($gpus[0]['AdapterRAM']) ? $bytes($gpus[0]['AdapterRAM']) : '',
        'gpu2_model' => $gpus[1]['Name'] ?? '',
        'gpu2_memory' => isset($gpus[1]['AdapterRAM']) ? $bytes($gpus[1]['AdapterRAM']) : '',
        'audio' => implode('، ', array_values(array_unique(array_filter(array_map(static fn(array $r): string => (string) ($r['Name'] ?? ''), $audio))))),
        'ip_address' => $ip,
        'mac_address' => $mac,
        'netcard' => $netcard,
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
}

