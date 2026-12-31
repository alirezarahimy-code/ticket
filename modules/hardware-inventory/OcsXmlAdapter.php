<?php
declare(strict_types=1);

/**
 * OCS Inventory NG Windows Agent XML -> Hardware Inventory snapshot schema.
 * XML is untrusted: DTD/entity declarations are rejected and network access is disabled.
 */
function hwi_ocs_text(?DOMElement $node, array $names, string $default = ''): string
{
    if (!$node) return $default;
    foreach ($names as $name) {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && strcasecmp($child->tagName, $name) === 0) {
                return trim((string) $child->textContent);
            }
        }
    }
    return $default;
}

function hwi_ocs_map_node(DOMElement $node): array
{
    $row = [];
    foreach ($node->childNodes as $child) {
        if ($child instanceof DOMElement) $row[strtoupper($child->tagName)] = trim((string) $child->textContent);
    }
    return $row;
}

function hwi_ocs_rows(DOMXPath $xpath, array $tags): array
{
    $rows = [];
    foreach ($tags as $tag) {
        $query = '//*[translate(local-name(), "abcdefghijklmnopqrstuvwxyz", "ABCDEFGHIJKLMNOPQRSTUVWXYZ")="' . strtoupper($tag) . '"]';
        $nodes = $xpath->query($query);
        if (!$nodes) continue;
        foreach ($nodes as $node) {
            if ($node instanceof DOMElement) {
                $row = hwi_ocs_map_node($node);
                if ($row !== []) $rows[] = $row;
            }
        }
        if ($rows !== []) break;
    }
    return $rows;
}

function hwi_ocs_number(mixed $value): int
{
    $raw = trim(str_replace([',', ' '], '', (string) $value));
    if ($raw === '' || preg_match('/^-?\d+(?:\.\d+)?$/', $raw) !== 1) return 0;
    $number = (float) $raw;
    if (!is_finite($number) || $number <= 0 || $number > PHP_INT_MAX) return 0;
    return (int) round($number);
}

function hwi_ocs_mb_bytes(mixed $value): int
{
    $mb = hwi_ocs_number($value);
    return $mb > 0 && $mb <= intdiv(PHP_INT_MAX, 1048576) ? $mb * 1048576 : 0;
}

function hwi_ocs_list(string $value): array
{
    $items = preg_split('/[,;\s]+/', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    return array_values(array_unique(array_filter(array_map('trim', $items), static fn(string $v): bool => $v !== '')));
}

function hwi_ocs_status(bool $present, int $count): array
{
    return $present ? ['attempted'=>true, 'ok'=>true, 'count'=>max(0, $count)] : ['attempted'=>false, 'ok'=>null, 'count'=>null];
}

function hwi_ocs_captured_at(string $raw): string
{
    $raw = trim($raw);
    if ($raw !== '') {
        try {
            $date = new DateTimeImmutable($raw);
            return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        } catch (Throwable) {
            if (preg_match('/^(\d{4})(\d{2})(\d{2})/', $raw, $m) === 1
                && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return $m[1] . '-' . $m[2] . '-' . $m[3] . 'T00:00:00Z';
            }
        }
    }
    return gmdate('Y-m-d\TH:i:s\Z');
}

/**
 * Preserve fields that standard OCS XML does not report by carrying forward the
 * last trusted snapshot. Provenance remains "not attempted" for these fields.
 */
function hwi_ocs_merge_previous_payload(array $incoming, array $previous): array
{
    foreach (['computer','operating_system','bios'] as $objectKey) {
        if (!is_array($incoming[$objectKey] ?? null) || !is_array($previous[$objectKey] ?? null)) continue;
        foreach ($previous[$objectKey] as $fieldKey => $oldValue) {
            $newValue = $incoming[$objectKey][$fieldKey] ?? null;
            if ($newValue === null || $newValue === '') $incoming[$objectKey][$fieldKey] = $oldValue;
        }
    }
    $arrayStatus = [
        'processors'=>'root/cimv2|Win32_Processor',
        'memory_modules'=>'root/cimv2|Win32_PhysicalMemory',
        'physical_disks'=>'root/cimv2|Win32_DiskDrive',
        'network_adapters'=>'root/cimv2|Win32_NetworkAdapterConfiguration',
        'graphics_adapters'=>'root/cimv2|Win32_VideoController',
        'monitors'=>'root/wmi|WmiMonitorID',
        'display_monitors'=>'root/cimv2|Win32_DesktopMonitor',
        'printers'=>'root/cimv2|Win32_Printer',
        'pnp_devices'=>'root/cimv2|Win32_PnPEntity',
        'audio_devices'=>'root/cimv2|Win32_SoundDevice',
        'antivirus_products'=>'root/SecurityCenter2|AntiVirusProduct',
        'network_interfaces'=>'root/cimv2|Win32_NetworkAdapterConfiguration',
        'installed_software'=>'ocs|SOFTWARES',
        'logical_disks'=>'ocs|DRIVES',
        'motherboards'=>'ocs|MOTHERBOARD',
    ];
    foreach ($arrayStatus as $arrayKey => $statusKey) {
        $status = $incoming['collection_status'][$statusKey] ?? null;
        $authoritative = is_array($status) && !empty($status['attempted']) && !empty($status['ok']);
        if (!$authoritative && ($incoming[$arrayKey] ?? []) === [] && is_array($previous[$arrayKey] ?? null)) {
            $incoming[$arrayKey] = $previous[$arrayKey];
        }
    }
    $profileStatus = $incoming['collection_status']['root/cimv2|Win32_UserProfile'] ?? null;
    $profileCountAuthoritative = is_array($profileStatus) && !empty($profileStatus['attempted']) && !empty($profileStatus['ok']);
    if (!$profileCountAuthoritative && (int)($incoming['user_profile_count'] ?? 0) === 0 && isset($previous['user_profile_count'])) {
        $incoming['user_profile_count'] = max(0, (int)$previous['user_profile_count']);
    }
    if (($incoming['directory']['status'] ?? '') === 'not_attempted' && is_array($previous['directory'] ?? null)) {
        $incoming['directory'] = $previous['directory'];
        $incoming['directory']['status'] = '';
    }
    return $incoming;
}

/**
 * Convert a genuine OCS REQUEST/CONTENT inventory into the existing HWI JSON contract.
 * No database writes occur here. Unsupported OCS sections are marked not-attempted.
 */
function hwi_ocs_parse_xml(string $xml, int $maxBytes = 8_388_608): array
{
    if ($xml === '' || strlen($xml) > $maxBytes) throw new RuntimeException('ocs_xml_size_invalid');
    if (preg_match('/<!\s*(DOCTYPE|ENTITY)\b/i', $xml) === 1) throw new RuntimeException('ocs_xml_dtd_forbidden');
    if (!class_exists(DOMDocument::class)) throw new RuntimeException('php_dom_extension_required');

    $previous = libxml_use_internal_errors(true);
    try {
        $document = new DOMDocument('1.0', 'UTF-8');
        $document->resolveExternals = false;
        $document->substituteEntities = false;
        if (!$document->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT) || !$document->documentElement) {
            throw new RuntimeException('ocs_xml_invalid');
        }
        $xpath = new DOMXPath($document);
        $hardwareNode = $xpath->query('//*[translate(local-name(), "abcdefghijklmnopqrstuvwxyz", "ABCDEFGHIJKLMNOPQRSTUVWXYZ")="HARDWARE"]')->item(0);
        if (!$hardwareNode instanceof DOMElement) throw new RuntimeException('ocs_hardware_section_missing');
        $hardware = hwi_ocs_map_node($hardwareNode);
        $biosRows = hwi_ocs_rows($xpath, ['BIOS']);
        $bios = $biosRows[0] ?? [];
        $cpuRowsRaw = hwi_ocs_rows($xpath, ['CPUS', 'PROCESSORS']);
        $memoryRowsRaw = hwi_ocs_rows($xpath, ['MEMORIES']);
        $storageRowsRaw = hwi_ocs_rows($xpath, ['STORAGES']);
        $videoRowsRaw = hwi_ocs_rows($xpath, ['VIDEOS']);
        $networkRowsRaw = hwi_ocs_rows($xpath, ['NETWORKS']);
        $monitorRowsRaw = hwi_ocs_rows($xpath, ['MONITORS']);
        $printerRowsRaw = hwi_ocs_rows($xpath, ['PRINTERS']);
        $soundRowsRaw = hwi_ocs_rows($xpath, ['SOUNDS']);
        $inputRowsRaw = hwi_ocs_rows($xpath, ['INPUTS']);
        $deviceRowsRaw = hwi_ocs_rows($xpath, ['DEVICES']);
        $softwareRowsRaw = hwi_ocs_rows($xpath, ['SOFTWARES']);
        $driveRowsRaw = hwi_ocs_rows($xpath, ['DRIVES']);

        $extensionNode = $xpath->query('//*[translate(local-name(), "abcdefghijklmnopqrstuvwxyz", "ABCDEFGHIJKLMNOPQRSTUVWXYZ")="HWI_EXTENSIONS"]')->item(0);
        $extensionChildren = [];
        if ($extensionNode instanceof DOMElement) {
            foreach ($extensionNode->childNodes as $extensionChild) {
                if ($extensionChild instanceof DOMElement) $extensionChildren[strtoupper($extensionChild->tagName)] = $extensionChild;
            }
        }
        $extensionValue = static function (string $section, string $attribute) use ($extensionChildren): string {
            $node = $extensionChildren[strtoupper($section)] ?? null;
            return $node instanceof DOMElement ? trim((string) $node->getAttribute($attribute)) : '';
        };
        $extensionStatus = static function (string $section) use ($extensionValue): array {
            $status = strtolower($extensionValue($section, 'STATUS'));
            return ['attempted'=>$status !== '', 'ok'=>$status === 'ok', 'count'=>null];
        };
        $extensionAntivirus = [];
        $avNode = $extensionChildren['ANTIVIRUS_PRODUCTS'] ?? null;
        if ($avNode instanceof DOMElement) {
            foreach ($avNode->childNodes as $avProduct) {
                if (!$avProduct instanceof DOMElement || strtoupper($avProduct->tagName) !== 'PRODUCT') continue;
                $displayName = trim((string) $avProduct->getAttribute('DISPLAY_NAME'));
                if ($displayName !== '') $extensionAntivirus[] = ['displayName'=>$displayName];
            }
        }

        $hostname = trim((string) ($hardware['NAME'] ?? ''));
        if ($hostname === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,189}$/D', $hostname) !== 1) {
            throw new RuntimeException('ocs_hostname_invalid');
        }

        $processors = [];
        foreach ($cpuRowsRaw as $row) {
            $processors[] = [
                'Name' => (string) ($row['TYPE'] ?? $row['PROCESSORT'] ?? $row['DESCRIPTION'] ?? $row['NAME'] ?? ''),
                'Manufacturer' => (string) ($row['MANUFACTURER'] ?? ''),
                'ProcessorId' => (string) ($row['SERIALNUMBER'] ?? $row['PROCESSORID'] ?? ''),
                'NumberOfCores' => hwi_ocs_number($row['CORES'] ?? $row['PROCESSORN'] ?? ''),
                'NumberOfLogicalProcessors' => hwi_ocs_number($row['THREADS'] ?? $row['LOGICAL_CPUS'] ?? ''),
                'MaxClockSpeed' => hwi_ocs_number($row['SPEED'] ?? $row['CURRENT_SPEED'] ?? ''),
            ];
        }

        $memoryModules = [];
        foreach ($memoryRowsRaw as $row) {
            $memoryModules[] = [
                'DeviceLocator' => (string) ($row['NAME'] ?? $row['NUMSLOTS'] ?? $row['DESCRIPTION'] ?? ''),
                'BankLabel' => (string) ($row['CAPTION'] ?? $row['DESCRIPTION'] ?? ''),
                'Manufacturer' => (string) ($row['MANUFACTURER'] ?? ''),
                'PartNumber' => (string) ($row['PARTNUMBER'] ?? $row['DESCRIPTION'] ?? ''),
                'SerialNumber' => (string) ($row['SERIALNUMBER'] ?? ''),
                'Capacity' => hwi_ocs_mb_bytes($row['CAPACITY'] ?? ''),
                'Speed' => hwi_ocs_number($row['SPEED'] ?? ''),
            ];
        }

        $physicalDisks = [];
        foreach ($storageRowsRaw as $index => $row) {
            $physicalDisks[] = [
                'Index' => $index,
                'Model' => (string) ($row['MODEL'] ?? $row['NAME'] ?? ''),
                'Manufacturer' => (string) ($row['MANUFACTURER'] ?? ''),
                'Size' => hwi_ocs_mb_bytes($row['DISKSIZE'] ?? ''),
                'SerialNumber' => (string) ($row['SERIALNUMBER'] ?? ''),
                'MediaType' => (string) ($row['TYPE'] ?? ''),
                'InterfaceType' => (string) ($row['DESCRIPTION'] ?? ''),
                'FirmwareRevision' => (string) ($row['FIRMWARE'] ?? ''),
            ];
        }

        $networkAdapters = [];
        foreach ($networkRowsRaw as $row) {
            $networkAdapters[] = [
                'Description' => (string) ($row['DESCRIPTION'] ?? $row['NAME'] ?? ''),
                'MACAddress' => (string) ($row['MACADDR'] ?? $row['MACADDRESS'] ?? ''),
                'IPAddress' => hwi_ocs_list((string) ($row['IPADDRESS'] ?? $row['IPADDR'] ?? '')),
                'IPSubnet' => hwi_ocs_list((string) ($row['IPMASK'] ?? $row['IPSUBNET'] ?? '')),
                'DefaultIPGateway' => hwi_ocs_list((string) ($row['IPGATEWAY'] ?? $row['GATEWAY'] ?? '')),
                'DNSServerSearchOrder' => hwi_ocs_list((string) ($row['DNS'] ?? '')),
                'DNSDomain' => (string) ($row['WORKGROUP'] ?? $hardware['WORKGROUP'] ?? ''),
                'NetConnectionStatus' => (string) ($row['STATUS'] ?? ''),
            ];
        }
        if ($networkAdapters === [] && !empty($hardware['IPADDR'])) {
            $networkAdapters[] = [
                'Description'=>'OCS primary network', 'MACAddress'=>(string)($hardware['MACADDR'] ?? ''),
                'IPAddress'=>hwi_ocs_list((string)$hardware['IPADDR']), 'IPSubnet'=>[],
                'DefaultIPGateway'=>[], 'DNSServerSearchOrder'=>[], 'DNSDomain'=>(string)($hardware['WORKGROUP'] ?? ''),
                'NetConnectionStatus'=>'',
            ];
        }

        $graphics = [];
        foreach ($videoRowsRaw as $row) {
            $graphics[] = [
                'Name' => (string) ($row['NAME'] ?? $row['DESCRIPTION'] ?? ''),
                'AdapterRAM' => hwi_ocs_mb_bytes($row['MEMORY'] ?? $row['ADAPTERRAM'] ?? ''),
                'DriverVersion' => (string) ($row['DRIVER'] ?? $row['DRIVERVERSION'] ?? ''),
                'VideoProcessor' => (string) ($row['CHIPSET'] ?? ''),
            ];
        }

        $monitors = [];
        foreach ($monitorRowsRaw as $row) {
            $monitors[] = [
                'Name' => (string) ($row['NAME'] ?? $row['CAPTION'] ?? ''),
                'UserFriendlyName' => (string) ($row['NAME'] ?? $row['CAPTION'] ?? ''),
                'SerialNumber' => (string) ($row['SERIAL'] ?? $row['SERIALNUMBER'] ?? ''),
                'Manufacturer' => (string) ($row['MANUFACTURER'] ?? ''),
                'MonitorType' => (string) ($row['TYPE'] ?? ''),
            ];
        }

        $printers = [];
        foreach ($printerRowsRaw as $row) {
            $printers[] = [
                'Name' => (string) ($row['NAME'] ?? $row['DESCRIPTION'] ?? ''),
                'DriverName' => (string) ($row['DRIVER'] ?? $row['DRIVERNAME'] ?? ''),
                'PortName' => (string) ($row['PORT'] ?? $row['PORTNAME'] ?? ''),
                'Network' => !empty($row['NETWORK']),
            ];
        }

        $pnpDevices = [];
        foreach (array_merge($inputRowsRaw, $deviceRowsRaw) as $row) {
            $name = (string) ($row['DESCRIPTION'] ?? $row['NAME'] ?? $row['CAPTION'] ?? '');
            if ($name === '') continue;
            $type = strtoupper((string) ($row['TYPE'] ?? $row['CLASS'] ?? ''));
            $class = $type === 'KEYBOARD' ? 'Keyboard' : ($type === 'MOUSE' ? 'Mouse' : ($type === 'SCANNER' ? 'Image' : $type));
            $pnpDevices[] = ['Name'=>$name, 'PNPClass'=>$class, 'DeviceID'=>(string)($row['ID'] ?? '')];
        }

        $audioDevices = [];
        foreach ($soundRowsRaw as $row) {
            $name = (string) ($row['NAME'] ?? $row['DESCRIPTION'] ?? '');
            if ($name !== '') $audioDevices[] = ['Name'=>$name, 'Manufacturer'=>(string)($row['MANUFACTURER'] ?? '')];
        }

        $installedSoftware = [];
        foreach ($softwareRowsRaw as $row) {
            $name = trim((string) ($row['NAME'] ?? ''));
            if ($name !== '') $installedSoftware[] = [
                'name'=>$name, 'version'=>(string)($row['VERSION'] ?? ''), 'publisher'=>(string)($row['PUBLISHER'] ?? ''),
            ];
        }

        $motherboardManufacturer = (string) ($hardware['BMANUFACTURER'] ?? $bios['MMANUFACTURER'] ?? '');
        $motherboardProduct = (string) ($hardware['BMODEL'] ?? $bios['MMODEL'] ?? '');
        $motherboardSerial = (string) ($hardware['BSN'] ?? $bios['MSN'] ?? '');
        $motherboards = ($motherboardManufacturer !== '' || $motherboardProduct !== '' || $motherboardSerial !== '')
            ? [['Manufacturer'=>$motherboardManufacturer, 'Product'=>$motherboardProduct, 'SerialNumber'=>$motherboardSerial]]
            : [];

        $drives = [];
        foreach ($driveRowsRaw as $row) {
            $drives[] = [
                'DeviceID'=>(string)($row['LETTER'] ?? $row['NAME'] ?? ''),
                'FileSystem'=>(string)($row['FILESYSTEM'] ?? ''),
                'Size'=>hwi_ocs_mb_bytes($row['TOTAL'] ?? ''),
                'FreeSpace'=>hwi_ocs_mb_bytes($row['FREE'] ?? ''),
                'VolumeName'=>(string)($row['VOLUMN'] ?? $row['VOLUME'] ?? ''),
            ];
        }

        $directory = [
            'status'=>'not_attempted', 'distinguished_name'=>'', 'operating_system'=>'',
            'operating_system_version'=>'', 'last_logon'=>'', 'last_seen'=>'', 'scanned_at'=>'',
            'online'=>null, 'description'=>'',
        ];

        $osVersion = (string) ($hardware['OSVERSION'] ?? '');
        $build = '';
        if (preg_match('/\b(\d{5})\b/', $osVersion, $buildMatch) === 1) $build = $buildMatch[1];

        $payload = [
            'schema_version'=>1,
            'captured_at'=>hwi_ocs_captured_at((string)($hardware['LASTDATE'] ?? '')),
            'computer'=>[
                'hostname'=>$hostname,
                'machine_guid'=>(string)($hardware['UUID'] ?? ''),
                'asset_tag'=>(string)($bios['ASSETTAG'] ?? $hardware['ASSETTAG'] ?? ''),
                'manufacturer'=>(string)($hardware['SMANUFACTURER'] ?? $bios['SMANUFACTURER'] ?? ''),
                'model'=>(string)($hardware['SMODEL'] ?? $bios['SMODEL'] ?? ''),
                'case_manufacturer'=>$extensionValue('SYSTEM_ENCLOSURE', 'MANUFACTURER'), 'case_model'=>$extensionValue('SYSTEM_ENCLOSURE', 'MODEL'),
                'enclosure_serial'=>$extensionValue('SYSTEM_ENCLOSURE', 'SERIALNUMBER'),
                'current_user'=>trim((string)($hardware['USERDOMAIN'] ?? '') . '\\' . (string)($hardware['USERID'] ?? ''), '\\'),
                'computer_type'=>'',
            ],
            'operating_system'=>[
                'Caption'=>(string)($hardware['OSNAME'] ?? ''),
                'Version'=>$osVersion, 'BuildNumber'=>$build,
                'WindowsDirectory'=>$extensionValue('OPERATING_SYSTEM', 'WINDOWSDIRECTORY'),
                'SystemDrive'=>$extensionValue('OPERATING_SYSTEM', 'SYSTEMDRIVE'),
                'SerialNumber'=>$extensionValue('OPERATING_SYSTEM', 'SERIALNUMBER'),
                'InstallDate'=>$extensionValue('OPERATING_SYSTEM', 'INSTALLDATE'),
            ],
            'bios'=>[
                'SerialNumber'=>(string)($bios['SSN'] ?? ''),
                'Manufacturer'=>(string)($bios['SMANUFACTURER'] ?? ''),
                'Version'=>(string)($bios['BVERSION'] ?? $bios['VERSION'] ?? ''),
                'ReleaseDate'=>(string)($bios['BDATE'] ?? ''),
            ],
            'directory'=>$directory,
            'processors'=>$processors,
            'motherboards'=>$motherboards,
            'memory_modules'=>$memoryModules,
            'physical_disks'=>$physicalDisks,
            'logical_disks'=>$drives,
            'network_adapters'=>$networkAdapters,
            'graphics_adapters'=>$graphics,
            'monitors'=>$monitors,
            'display_monitors'=>[],
            'printers'=>$printers,
            'pnp_devices'=>$pnpDevices,
            'audio_devices'=>$audioDevices,
            'antivirus_products'=>$extensionAntivirus,
            'network_interfaces'=>$networkAdapters,
            'installed_software'=>$installedSoftware,
            'user_profile_count'=>hwi_ocs_number($extensionValue('USER_PROFILES', 'COUNT')),
            'collection_status'=>[
                'root/cimv2|Win32_ComputerSystem'=>hwi_ocs_status(true,1),
                'root/cimv2|Win32_BIOS'=>hwi_ocs_status($biosRows!==[],count($biosRows)),
                'root/cimv2|Win32_Processor'=>hwi_ocs_status($cpuRowsRaw!==[],count($cpuRowsRaw)),
                'root/cimv2|Win32_OperatingSystem'=>hwi_ocs_status(!empty($hardware['OSNAME']),!empty($hardware['OSNAME'])?1:0),
                'root/cimv2|Win32_PhysicalMemory'=>hwi_ocs_status($memoryRowsRaw!==[],count($memoryRowsRaw)),
                'root/cimv2|Win32_DiskDrive'=>hwi_ocs_status($storageRowsRaw!==[],count($storageRowsRaw)),
                'root/cimv2|Win32_VideoController'=>hwi_ocs_status($videoRowsRaw!==[],count($videoRowsRaw)),
                'root/cimv2|Win32_NetworkAdapterConfiguration'=>hwi_ocs_status($networkRowsRaw!==[],count($networkRowsRaw)),
                'root/cimv2|Win32_SoundDevice'=>hwi_ocs_status($soundRowsRaw!==[],count($soundRowsRaw)),
                'root/wmi|WmiMonitorID'=>hwi_ocs_status($monitorRowsRaw!==[],count($monitorRowsRaw)),
                'root/cimv2|Win32_DesktopMonitor'=>hwi_ocs_status($monitorRowsRaw!==[],count($monitorRowsRaw)),
                'root/cimv2|Win32_Printer'=>hwi_ocs_status($printerRowsRaw!==[],count($printerRowsRaw)),
                'root/cimv2|Win32_PnPEntity'=>hwi_ocs_status($inputRowsRaw!==[]||$deviceRowsRaw!==[],count($pnpDevices)),
                'root/cimv2|Win32_SystemEnclosure'=>$extensionStatus('SYSTEM_ENCLOSURE'),
                'root/cimv2|Win32_UserProfile'=>$extensionStatus('USER_PROFILES'),
                'root/cimv2|Win32_OperatingSystem|extended'=>$extensionStatus('OPERATING_SYSTEM'),
                'root/SecurityCenter2|AntiVirusProduct'=>[
                    'attempted'=>strtolower($extensionValue('ANTIVIRUS_PRODUCTS', 'STATUS')) !== '',
                    'ok'=>strtolower($extensionValue('ANTIVIRUS_PRODUCTS', 'STATUS')) === 'ok',
                    'count'=>count($extensionAntivirus),
                ],
                'ocs|SOFTWARES'=>hwi_ocs_status($softwareRowsRaw!==[],count($installedSoftware)),
                'ocs|DRIVES'=>hwi_ocs_status($driveRowsRaw!==[],count($drives)),
                'ocs|MOTHERBOARD'=>hwi_ocs_status($motherboards!==[],count($motherboards)),
            ],
        ];
        return $payload;
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
}
