<?php
declare(strict_types=1);

/**
 * OCS Inventory NG 2.x XML adapter.
 *
 * This file only translates untrusted OCS XML into the existing inventory
 * collector contract. It does not write to the database or alter profile data.
 */
defined('APP_ROOT') || exit;

function ocs_inventory_text(?DOMNode $node, array $names, string $default = ''): string
{
    if (!$node instanceof DOMNode) {
        return $default;
    }
    foreach ($names as $name) {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && strcasecmp($child->tagName, $name) === 0) {
                return trim((string) $child->textContent);
            }
        }
    }
    return $default;
}

function ocs_inventory_nodes(DOMXPath $xpath, string $tag): array
{
    $nodes = $xpath->query('//*[translate(local-name(), "abcdefghijklmnopqrstuvwxyz", "ABCDEFGHIJKLMNOPQRSTUVWXYZ")="' . strtoupper($tag) . '"]');
    if (!$nodes) {
        return [];
    }
    $rows = [];
    foreach ($nodes as $node) {
        if (!$node instanceof DOMElement) {
            continue;
        }
        $row = [];
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $row[strtoupper($child->tagName)] = trim((string) $child->textContent);
            }
        }
        if ($row !== []) {
            $rows[] = $row;
        }
    }
    return $rows;
}

function ocs_inventory_first(array $rows, array $keys, string $default = ''): string
{
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        foreach ($keys as $key) {
            $value = trim((string) ($row[strtoupper($key)] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }
    }
    return $default;
}

function ocs_inventory_number(string $value): int
{
    $value = trim(str_replace([',', ' '], '', $value));
    if ($value === '' || preg_match('/^-?\\d+(?:\\.\\d+)?$/', $value) !== 1) {
        return 0;
    }
    $number = (float) $value;
    if (!is_finite($number) || $number > PHP_INT_MAX || $number < PHP_INT_MIN) {
        return 0;
    }
    return (int) round($number);
}

/**
 * Parse a single OCS inventory XML document.
 *
 * DTD/entity declarations are rejected before parsing. LIBXML_NONET prevents
 * network access. No entity substitution or DTD loading is enabled.
 */
function ocs_inventory_parse_xml(string $xml, int $maxBytes = 5_242_880): array
{
    if ($xml === '' || strlen($xml) > $maxBytes) {
        throw new RuntimeException('حجم XML خالی یا بیش از حد مجاز است.');
    }
    if (preg_match('/<!\s*(DOCTYPE|ENTITY)\b/i', $xml) === 1) {
        throw new RuntimeException('DTD و Entity در XML مجاز نیستند.');
    }
    if (!class_exists(DOMDocument::class)) {
        throw new RuntimeException('افزونه DOM در PHP فعال نیست.');
    }

    $previous = libxml_use_internal_errors(true);
    try {
        $document = new DOMDocument('1.0', 'UTF-8');
        $document->resolveExternals = false;
        $document->substituteEntities = false;
        $loaded = $document->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT);
        if (!$loaded || !$document->documentElement) {
            throw new RuntimeException('ساختار XML معتبر نیست.');
        }
        $xpath = new DOMXPath($document);
        $hardwareRows = ocs_inventory_nodes($xpath, 'HARDWARE');
        if ($hardwareRows === []) {
            throw new RuntimeException('عنصر HARDWARE در XML موجود نیست.');
        }

        $hardwareNode = $xpath->query('//*[translate(local-name(), "abcdefghijklmnopqrstuvwxyz", "ABCDEFGHIJKLMNOPQRSTUVWXYZ")="HARDWARE"]')->item(0);
        if (!$hardwareNode instanceof DOMElement) {
            throw new RuntimeException('اطلاعات HARDWARE قابل خواندن نیست.');
        }
        $hardware = [];
        foreach ($hardwareNode->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $hardware[strtoupper($child->tagName)] = trim((string) $child->textContent);
            }
        }

        $biosRows = ocs_inventory_nodes($xpath, 'BIOS');
        $processorRows = ocs_inventory_nodes($xpath, 'PROCESSORS');
        $memoryRows = ocs_inventory_nodes($xpath, 'MEMORIES');
        $storageRows = ocs_inventory_nodes($xpath, 'STORAGES');
        $videoRows = ocs_inventory_nodes($xpath, 'VIDEOS');
        $networkRows = ocs_inventory_nodes($xpath, 'NETWORKS');
        $softwareRows = ocs_inventory_nodes($xpath, 'SOFTWARES');
        $soundRows = ocs_inventory_nodes($xpath, 'SOUNDS');
        $monitorRows = ocs_inventory_nodes($xpath, 'MONITORS');
        $printerRows = ocs_inventory_nodes($xpath, 'PRINTERS');
        $inputRows = ocs_inventory_nodes($xpath, 'INPUTS');

        $computerName = trim((string) ($hardware['NAME'] ?? ''));
        if ($computerName === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,62}$/', $computerName) !== 1) {
            throw new RuntimeException('نام سیستم در XML معتبر نیست.');
        }

        $cpu = ocs_inventory_first($processorRows, ['DESCRIPTION', 'NAME'], (string) ($hardware['PROCESSORT'] ?? ''));
        $cpuCores = ocs_inventory_number(ocs_inventory_first($processorRows, ['CORES']));
        $cpuThreads = ocs_inventory_number(ocs_inventory_first($processorRows, ['THREAD']));
        $cpuId = ocs_inventory_first($processorRows, ['SERIALNUMBER', 'ID']);
        $memoryMb = ocs_inventory_number((string) ($hardware['MEMORY'] ?? ''));
        $loggedUser = (string) ($hardware['USERNAME'] ?? $hardware['USERID'] ?? '');
        $diskRows = [];
        foreach ($storageRows as $storage) {
            $sizeMb = ocs_inventory_number((string) ($storage['DISKSIZE'] ?? ''));
            $diskRows[] = [
                'Index' => count($diskRows),
                'Model' => (string) ($storage['MODEL'] ?? $storage['NAME'] ?? ''),
                // OCS DISKSIZE is reported in MB; downstream collector contract expects bytes.
                'Size' => $sizeMb > 0 ? $sizeMb * 1048576 : 0,
                'SerialNumber' => (string) ($storage['SERIALNUMBER'] ?? ''),
                'MediaType' => (string) ($storage['TYPE'] ?? ''),
                'InterfaceType' => (string) ($storage['DESCRIPTION'] ?? ''),
            ];
        }

        $memoryModules = [];
        foreach ($memoryRows as $memory) {
            $capacity = ocs_inventory_number((string) ($memory['CAPACITY'] ?? ''));
            // OCS Windows MEMORIES/CAPACITY is expressed in MB (e.g. 8192 for an 8 GiB DIMM).
            $capacityBytes = $capacity > 0 ? $capacity * 1048576 : 0;
            $memoryModules[] = [
                'BankLabel' => (string) ($memory['NAME'] ?? $memory['CAPTION'] ?? ''),
                'Capacity' => $capacityBytes,
                'Manufacturer' => (string) ($memory['MANUFACTURER'] ?? ''),
                'PartNumber' => (string) ($memory['DESCRIPTION'] ?? ''),
                'SerialNumber' => (string) ($memory['SERIALNUMBER'] ?? ''),
                'Speed' => ocs_inventory_number((string) ($memory['SPEED'] ?? '')),
            ];
        }
        if ($memoryMb <= 0 && $memoryModules !== []) {
            $totalBytes = array_sum(array_map(static fn (array $row): int => (int) $row['Capacity'], $memoryModules));
            $memoryMb = (int) round($totalBytes / 1048576);
        }

        $networks = [];
        foreach ($networkRows as $network) {
            $ip = trim((string) ($network['IPADDRESS'] ?? $network['IPADDR'] ?? ''));
            $mac = trim((string) ($network['MACADDR'] ?? ''));
            $networks[] = [
                'Description' => (string) ($network['DESCRIPTION'] ?? ''),
                'MACAddress' => $mac,
                'IPAddress' => $ip !== '' ? preg_split('/[,;\s]+/', $ip, -1, PREG_SPLIT_NO_EMPTY) : [],
                'IPSubnet' => [],
                'DefaultIPGateway' => [],
                'DNSDomain' => (string) ($network['WORKGROUP'] ?? ''),
            ];
        }
        $primaryNetwork = $networks[0] ?? [];
        $ipList = is_array($primaryNetwork['IPAddress'] ?? null) ? $primaryNetwork['IPAddress'] : [];
        $ipAddress = trim((string) ($hardware['IPADDR'] ?? ''));
        foreach ($ipList as $candidate) {
            if (filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && !str_starts_with($candidate, '169.254.')) {
                $ipAddress = $candidate;
                break;
            }
        }
        $macAddress = (string) ($primaryNetwork['MACAddress'] ?? '');

        $software = [];
        foreach ($softwareRows as $item) {
            $name = trim((string) ($item['NAME'] ?? ''));
            if ($name !== '') {
                $software[] = [
                    'name' => $name,
                    'version' => (string) ($item['VERSION'] ?? ''),
                    'publisher' => (string) ($item['PUBLISHER'] ?? ''),
                ];
            }
        }

        $totalPhysicalMemory = $memoryMb > 0 ? $memoryMb * 1048576 : 0;
        $collectionStatus = [];
        $statusMap = [
            'root/cimv2|Win32_ComputerSystem' => 1,
            'root/cimv2|Win32_BIOS' => count($biosRows),
            'root/cimv2|Win32_Processor' => count($processorRows),
            'root/cimv2|Win32_OperatingSystem' => !empty($hardware['OSNAME']) ? 1 : 0,
            'root/cimv2|Win32_PhysicalMemory' => count($memoryRows),
            'root/cimv2|Win32_DiskDrive' => count($storageRows),
            'root/cimv2|Win32_VideoController' => count($videoRows),
            'root/cimv2|Win32_NetworkAdapterConfiguration' => count($networkRows),
            'root/cimv2|Win32_Printer' => count($printerRows),
            'root/cimv2|Win32_SoundDevice' => count($soundRows),
            'root/cimv2|Win32_DesktopMonitor' => count($monitorRows),
            'root/cimv2|Win32_PnPEntity' => null,
            'root/wmi|WmiMonitorID' => null,
            'root/SecurityCenter2|AntiVirusProduct' => null,
        ];
        foreach ($statusMap as $key => $count) {
            // OCS XML has no per-WMI-query success metadata. An absent section is
            // therefore unknown, not proof that the hardware category is empty.
            $hasRows = $count !== null && $count > 0;
            $collectionStatus[$key] = [
                'ok' => $count === null ? null : $hasRows,
                'count' => $count === null ? null : (int) $count,
                'attempted' => $hasRows,
                'last_attempt_source' => 'ocs-2.x',
            ];
        }

        $data = [
            'collection_status' => $collectionStatus,
            'computer' => [[
                'Name' => $computerName,
                'Manufacturer' => (string) ($hardware['SMANUFACTURER'] ?? ''),
                'Model' => (string) ($hardware['SMODEL'] ?? ''),
                'UserName' => (string) ($hardware['USERDOMAIN'] ?? '') . ($loggedUser !== '' ? '\\' . $loggedUser : ''),
                'TotalPhysicalMemory' => $totalPhysicalMemory,
                'Domain' => (string) ($hardware['WORKGROUP'] ?? ''),
            ]],
            'bios' => [[
                'SerialNumber' => ocs_inventory_first($biosRows, ['SSN', 'SERIALNUMBER']),
                'Manufacturer' => ocs_inventory_first($biosRows, ['SMANUFACTURER', 'MANUFACTURER']),
                'SMBIOSBIOSVersion' => ocs_inventory_first($biosRows, ['BVERSION', 'VERSION', 'SMODEL']),
                'ReleaseDate' => ocs_inventory_first($biosRows, ['BDATE', 'DATE']),
            ]],
            'processor' => [[
                'Name' => $cpu,
                'NumberOfCores' => $cpuCores,
                'NumberOfLogicalProcessors' => $cpuThreads,
                'ProcessorId' => $cpuId,
                'Manufacturer' => ocs_inventory_first($processorRows, ['MANUFACTURER']),
            ]],
            'os' => [[
                'Caption' => (string) ($hardware['OSNAME'] ?? ''),
                'Version' => (string) ($hardware['OSVERSION'] ?? ''),
                'OSArchitecture' => (string) ($hardware['ARCH'] ?? ''),
                'SerialNumber' => (string) ($hardware['WINPRODID'] ?? ''),
                'InstallDate' => (string) ($hardware['OSINSTALLDATE'] ?? ''),
                'WindowsDirectory' => (string) ($hardware['WINPATH'] ?? ''),
            ]],
            'motherboard' => [[
                'Manufacturer' => (string) ($hardware['BMANUFACTURER'] ?? ocs_inventory_first($biosRows, ['BMANUFACTURER']) ),
                'Product' => (string) ($hardware['BMODEL'] ?? ocs_inventory_first($biosRows, ['BVERSION']) ),
                'SerialNumber' => (string) ($hardware['BSN'] ?? ocs_inventory_first($biosRows, ['BSN']) ),
            ]],
            'memory_modules' => $memoryModules,
            'physical_disks' => $diskRows,
            'graphics' => array_map(static fn (array $row): array => [
                'Name' => (string) ($row['NAME'] ?? $row['CHIPSET'] ?? ''),
                'AdapterRAM' => ocs_inventory_number((string) ($row['MEMORY'] ?? '')) * 1048576,
                'DriverVersion' => (string) ($row['DRIVERVERSION'] ?? ''),
            ], $videoRows),
            'sound' => array_map(static fn (array $row): array => ['Name' => (string) ($row['NAME'] ?? $row['DESCRIPTION'] ?? '')], $soundRows),
            'network_adapters' => array_map(static fn (array $row): array => [
                'Name' => (string) ($row['DESCRIPTION'] ?? ''),
                'MACAddress' => (string) ($row['MACADDR'] ?? ''),
            ], $networkRows),
            'network' => $networks,
            'disks' => [],
            'printers' => array_map(static fn (array $row): array => [
                'Name' => (string) ($row['NAME'] ?? ''),
                'DriverName' => (string) ($row['DRIVER'] ?? ''),
                'PortName' => (string) ($row['PORT'] ?? ''),
            ], $printerRows),
            'scanners' => array_values(array_filter(array_map(static fn (array $row): array => ['Name' => (string) ($row['DESCRIPTION'] ?? $row['NAME'] ?? '')], $inputRows), static fn (array $row): bool => stripos((string) $row['Name'], 'scanner') !== false)),
            'monitors' => array_map(static fn (array $row): array => ['Name' => (string) ($row['NAME'] ?? $row['DESCRIPTION'] ?? '')], $monitorRows),
            'keyboards' => array_values(array_filter(array_map(static fn (array $row): array => ['Name' => (string) ($row['DESCRIPTION'] ?? $row['NAME'] ?? '')], $inputRows), static fn (array $row): bool => stripos((string) $row['Name'], 'keyboard') !== false)),
            'mice' => array_values(array_filter(array_map(static fn (array $row): array => ['Name' => (string) ($row['DESCRIPTION'] ?? $row['NAME'] ?? '')], $inputRows), static fn (array $row): bool => stripos((string) $row['Name'], 'mouse') !== false)),
            'antivirus' => [],
            'software' => $software,
            'os_users' => [],
            'system_product' => [],
            'enclosure' => [],
            'memory_arrays' => [],
            'pnp_devices' => [],
            'signed_drivers' => [],
            'services' => [],
            'processes' => [],
            'startup_items' => [],
            'shares' => [],
            'user_accounts' => [],
            'windows_updates' => [],
            'environment_names' => [],
            'firewall_products' => [],
            'antispyware_products' => [],
            'firewall_profiles' => [],
            'storage_devices' => [],
            'storage_reliability' => [],
            'smart_status' => [],
            'monitor_ids' => [],
        ];

        $inventory = inventory_apply_powershell_data(inventory_base_inventory(), $data);
        $inventory['reported_hostname'] = $computerName;
        $inventory['hostname'] = $computerName;
        $inventory['computer_type'] = 'Windows client';
        $inventory['serial_number'] = (string) ($data['bios'][0]['SerialNumber'] ?? '');
        $inventory['ip_address'] = $ipAddress;
        $inventory['mac_address'] = $macAddress;
        $inventory['collected_at'] = date('c');
        $inventory['collector'] = 'ocs-inventory-ng-2.x';
        return [
            'inventory' => $inventory,
            'metadata' => [
                'collector' => 'ocs-inventory-ng-2.x',
                'hostname' => $computerName,
                'ocs_device_id' => (string) ($hardware['UUID'] ?? ''),
                'software_count' => count($software),
                'disk_count' => count($diskRows),
                'memory_module_count' => count($memoryModules),
                'collected_at' => $inventory['collected_at'],
            ],
        ];
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
}
