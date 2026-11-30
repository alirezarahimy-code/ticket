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
    $disks = is_array($payload['physical_disks'] ?? null) ? array_values($payload['physical_disks']) : [];
    $cpus = is_array($payload['processors'] ?? null) ? array_values($payload['processors']) : [];
    $rams = is_array($payload['memory_modules'] ?? null) ? array_values($payload['memory_modules']) : [];
    $gpus = is_array($payload['graphics_adapters'] ?? null) ? array_values($payload['graphics_adapters']) : [];
    $networks = is_array($payload['network_adapters'] ?? null) ? array_values($payload['network_adapters']) : [];
    $interfaces = is_array($payload['network_interfaces'] ?? null) ? array_values($payload['network_interfaces']) : [];
    $monitors = is_array($payload['display_monitors'] ?? null) ? array_values($payload['display_monitors']) : (is_array($payload['monitors'] ?? null) ? array_values($payload['monitors']) : []);
    $printers = is_array($payload['printers'] ?? null) ? array_values($payload['printers']) : [];
    $pnp = is_array($payload['pnp_devices'] ?? null) ? array_values($payload['pnp_devices']) : [];
    $audio = is_array($payload['audio_devices'] ?? null) ? array_values($payload['audio_devices']) : [];
    $antivirus = is_array($payload['antivirus_products'] ?? null) ? array_values($payload['antivirus_products']) : [];
    $profileCount = max(0, (int) ($payload['user_profile_count'] ?? 0));
    $sumRam = 0;
    foreach ($rams as $row) if (is_array($row)) $sumRam += (int) ($row['Capacity'] ?? 0);
    $first = static fn(array $rows, string $key): mixed => isset($rows[0]) && is_array($rows[0]) ? ($rows[0][$key] ?? null) : null;
    $formatRam = static function (mixed $row): string {
        if (!is_array($row)) return '';
        $bytes = (int) ($row['Capacity'] ?? 0);
        $size = $bytes > 0 ? number_format($bytes / 1073741824, 1) . ' GB' : '';
        return trim($size . ' ' . (string) ($row['Manufacturer'] ?? '') . ' ' . (string) ($row['PartNumber'] ?? ''));
    };
    $ips = []; $macs = []; $cards = [];
    foreach ($networks as $row) if (is_array($row)) {
        $ips = array_merge($ips, (array) ($row['IPAddress'] ?? []));
        if (!empty($row['MACAddress'])) $macs[] = (string) $row['MACAddress'];
        if (!empty($row['Description'])) $cards[] = (string) $row['Description'];
    }
    $pnpByClass = static function (array $rows, array $needles): string {
        $found = [];
        foreach ($rows as $row) if (is_array($row)) {
            $name = (string) ($row['Name'] ?? '');
            $class = (string) ($row['PNPClass'] ?? '');
            foreach ($needles as $needle) if (stripos($name, $needle) !== false || stripos($class, $needle) !== false) { $found[] = $name; break; }
        }
        return implode('، ', array_unique(array_filter($found)));
    };
    $networkUp = false;
    foreach ($interfaces as $row) if (is_array($row) && strtolower((string) ($row['status'] ?? '')) === 'up') $networkUp = true;
    $monitorNames = [];
    foreach ($monitors as $row) if (is_array($row)) $monitorNames[] = hwi_profile_text($row['Name'] ?? $row['UserFriendlyName'] ?? '') ?: hwi_profile_text($row['MonitorType'] ?? $row['InstanceName'] ?? '');
    $printerNames = [];
    foreach ($printers as $row) if (is_array($row)) $printerNames[] = (string) ($row['Name'] ?? '');
    $gpuMemory = static function (mixed $v): string {
        $bytes = (int) $v;
        return $bytes > 0 ? number_format($bytes / 1073741824, 1) . ' GB' : '';
    };
    $adStatus = (string) ($directory['status'] ?? '');
    return [
        'computer_type' => $computer['computer_type'] ?? '',
        'user_login' => $computer['current_user'] ?? '',
        'os_name' => $os['Caption'] ?? '',
        'hostname' => $computer['hostname'] ?? '',
        'machine_serial' => $bios['SerialNumber'] ?? '',
        'machine_model' => $computer['model'] ?? '',
        'windows_serial' => $os['SerialNumber'] ?? '',
        'os_version' => trim((string) ($os['Version'] ?? '') . ' ' . (string) ($os['BuildNumber'] ?? '')),
        'os_install_path' => $os['WindowsDirectory'] ?? '',
        'user_count' => $profileCount,
        'os_install_date' => $os['InstallDate'] ?? '',
        'disk1_model' => $first($disks, 'Model'),
        'disk1_capacity' => isset($disks[0]['Size']) ? number_format((float) $disks[0]['Size'] / 1073741824, 1) . ' GB' : '',
        'disk1_serial' => $first($disks, 'SerialNumber'),
        'disk2_model' => $disks[1]['Model'] ?? '',
        'disk2_capacity' => isset($disks[1]['Size']) ? number_format((float) $disks[1]['Size'] / 1073741824, 1) . ' GB' : '',
        'disk2_serial' => $disks[1]['SerialNumber'] ?? '',
        'motherboard_model' => $first(is_array($payload['motherboards'] ?? null) ? $payload['motherboards'] : [], 'Manufacturer'),
        'motherboard_product' => $first(is_array($payload['motherboards'] ?? null) ? $payload['motherboards'] : [], 'Product'),
        'motherboard_serial' => $first(is_array($payload['motherboards'] ?? null) ? $payload['motherboards'] : [], 'SerialNumber'),
        'cpu_model' => $first($cpus, 'Name'),
        'cpu_serial' => $first($cpus, 'ProcessorId'),
        'cpu_cores' => $first($cpus, 'NumberOfCores'),
        'ram1' => $formatRam($rams[0] ?? null),
        'ram2' => $formatRam($rams[1] ?? null),
        'ram_total' => $sumRam > 0 ? number_format($sumRam / 1073741824, 1) . ' GB' : '',
        'gpu1_model' => $first($gpus, 'Name'),
        'gpu1_memory' => $gpuMemory($first($gpus, 'AdapterRAM')),
        'gpu2_model' => $gpus[1]['Name'] ?? '',
        'gpu2_memory' => isset($gpus[1]['AdapterRAM']) ? $gpuMemory($gpus[1]['AdapterRAM']) : '',
        'audio' => implode('، ', array_filter(array_map(static fn($r): string => is_array($r) ? (string) ($r['Name'] ?? '') : '', $audio))),
        'ip_address' => implode('، ', array_unique(array_filter(array_map('trim', $ips)))),
        'mac_address' => implode('، ', array_unique($macs)),
        'netcard' => implode('، ', array_unique($cards)),
        'connected_network' => $networkUp,
        'monitor_model' => implode('، ', array_unique(array_filter($monitorNames))),
        'printer_model' => implode('، ', array_unique(array_filter($printerNames))),
        'scanner_model' => $pnpByClass($pnp, ['scanner','image']),
        'keyboard_model' => $pnpByClass($pnp, ['keyboard']),
        'mouse_model' => $pnpByClass($pnp, ['mouse']),
        'barcode_reader' => $pnpByClass($pnp, ['barcode','bar code','reader']),
        'antivirus' => implode('، ', array_filter(array_map(static fn($r): string => is_array($r) ? (string) ($r['displayName'] ?? $r['productName'] ?? $r['Name'] ?? '') : '', $antivirus))),
        'case_model' => $computer['case_model'] ?? '',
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
