<?php
declare(strict_types=1);

/**
 * Optional administrator-invoked SNMP v1/v2c lookup for MAC-to-port links.
 * No automatic panel execution and no default communities. Use explicit
 * server-side configuration and only authorized read-only switch credentials.
 */

const HWI_SNMP_OID_SYSDESCR = '1.3.6.1.2.1.1.1.0';
const HWI_SNMP_OID_SYSNAME = '1.3.6.1.2.1.1.5.0';
const HWI_SNMP_OID_SYSOBJECTID = '1.3.6.1.2.1.1.2.0';
const HWI_SNMP_OID_SYSSERVICES = '1.3.6.1.2.1.1.7.0';
const HWI_SNMP_OID_BASE_MAC = '1.3.6.1.2.1.17.1.1.0';
const HWI_SNMP_OID_FDB_PORT = '1.3.6.1.2.1.17.4.3.1.2';
const HWI_SNMP_OID_QBRIDGE_FDB_PORT = '1.3.6.1.2.1.17.7.1.2.2.1.2';
const HWI_SNMP_OID_BASE_PORT_IFINDEX = '1.3.6.1.2.1.17.1.4.1.2';
const HWI_SNMP_OID_IFNAME = '1.3.6.1.2.1.31.1.1.1.1';
const HWI_SNMP_OID_IFALIAS = '1.3.6.1.2.1.31.1.1.1.18';
const HWI_SNMP_OID_IFDESCR = '1.3.6.1.2.1.2.2.1.2';

/* ---------------------------------------------------------------------------
 * BER / SNMP encoding
 * ------------------------------------------------------------------------- */

function hwi_snmp_length(int $length): string
{
    if ($length < 0x80) return chr($length);
    $bytes = '';
    while ($length > 0) {
        $bytes = chr($length & 0xFF) . $bytes;
        $length >>= 8;
    }
    return chr(0x80 | strlen($bytes)) . $bytes;
}

function hwi_snmp_tlv(int $tag, string $value): string
{
    return chr($tag) . hwi_snmp_length(strlen($value)) . $value;
}

function hwi_snmp_uint(int $number): string
{
    if ($number <= 0) return "\x00";
    $bytes = '';
    while ($number > 0) {
        $bytes = chr($number & 0xFF) . $bytes;
        $number >>= 8;
    }
    if ((ord($bytes[0]) & 0x80) !== 0) $bytes = "\x00" . $bytes;
    return $bytes;
}

function hwi_snmp_oid_encode(string $oid): string
{
    $parts = array_map('intval', explode('.', trim($oid, '.')));
    if (count($parts) < 2) return '';
    $out = chr(min(255, $parts[0] * 40 + $parts[1]));
    for ($i = 2, $n = count($parts); $i < $n; $i++) {
        $value = $parts[$i];
        $buffer = chr($value & 0x7F);
        $value >>= 7;
        while ($value > 0) {
            $buffer = chr(($value & 0x7F) | 0x80) . $buffer;
            $value >>= 7;
        }
        $out .= $buffer;
    }
    return $out;
}

function hwi_snmp_oid_decode(string $raw): string
{
    if ($raw === '') return '';
    $first = ord($raw[0]);
    $arcs = [intdiv($first, 40), $first % 40];
    $value = 0;
    for ($i = 1, $n = strlen($raw); $i < $n; $i++) {
        $byte = ord($raw[$i]);
        $value = ($value << 7) | ($byte & 0x7F);
        if (($byte & 0x80) !== 0) continue;
        $arcs[] = $value;
        $value = 0;
    }
    return implode('.', $arcs);
}

function hwi_snmp_int_value(string $raw): int
{
    $value = 0;
    for ($i = 0, $n = strlen($raw); $i < $n; $i++) $value = ($value << 8) | ord($raw[$i]);
    return $value;
}

function hwi_snmp_message(int $version, string $community, int $pduType, int $requestId, array $oids, int $nonRepeaters = 0, int $maxRepetitions = 20): string
{
    $varbinds = '';
    foreach ($oids as $oid) {
        $varbinds .= hwi_snmp_tlv(0x30, hwi_snmp_tlv(0x06, hwi_snmp_oid_encode((string) $oid)) . hwi_snmp_tlv(0x05, ''));
    }
    $pduContent = hwi_snmp_tlv(0x02, hwi_snmp_uint($requestId))
        . hwi_snmp_tlv(0x02, "\x00")
        . hwi_snmp_tlv(0x02, "\x00");
    if ($pduType === 0xA5) {
        $pduContent .= hwi_snmp_tlv(0x02, hwi_snmp_uint($nonRepeaters))
            . hwi_snmp_tlv(0x02, hwi_snmp_uint($maxRepetitions));
    }
    $pduContent .= hwi_snmp_tlv(0x30, $varbinds);
    $message = hwi_snmp_tlv(0x02, hwi_snmp_uint($version))
        . hwi_snmp_tlv(0x04, $community)
        . hwi_snmp_tlv($pduType, $pduContent);
    return hwi_snmp_tlv(0x30, $message);
}

/** @return array{tag:int,value:string}|null */
function hwi_snmp_read_tlv(string $buffer, int &$offset): ?array
{
    $total = strlen($buffer);
    if ($offset + 2 > $total) return null;
    $tag = ord($buffer[$offset++]);
    $length = ord($buffer[$offset++]);
    if (($length & 0x80) !== 0) {
        $count = $length & 0x7F;
        if ($count === 0 || $count > 4 || $offset + $count > $total) return null;
        $length = 0;
        for ($i = 0; $i < $count; $i++) $length = ($length << 8) | ord($buffer[$offset++]);
    }
    if ($offset + $length > $total) return null;
    $value = substr($buffer, $offset, $length);
    $offset += $length;
    return ['tag' => $tag, 'value' => $value];
}

function hwi_snmp_parse(string $buffer): ?array
{
    $offset = 0;
    $sequence = hwi_snmp_read_tlv($buffer, $offset);
    if (!$sequence || $sequence['tag'] !== 0x30) return null;
    $body = $sequence['value'];
    $offset = 0;
    $version = hwi_snmp_read_tlv($body, $offset);
    $community = hwi_snmp_read_tlv($body, $offset);
    $pdu = hwi_snmp_read_tlv($body, $offset);
    if (!$version || $version['tag'] !== 0x02 || !$community || !$pdu || ($pdu['tag'] & 0xE0) !== 0xA0) return null;
    $inner = $pdu['value'];
    $offset = 0;
    $rid = hwi_snmp_read_tlv($inner, $offset);
    $status = hwi_snmp_read_tlv($inner, $offset);
    $index = hwi_snmp_read_tlv($inner, $offset);
    $list = hwi_snmp_read_tlv($inner, $offset);
    if (!$rid || !$status || !$index || !$list || $list['tag'] !== 0x30) return null;
    $varbinds = [];
    $listBody = $list['value'];
    $offset = 0;
    while ($offset < strlen($listBody)) {
        $vb = hwi_snmp_read_tlv($listBody, $offset);
        if (!$vb || $vb['tag'] !== 0x30) break;
        $pos = 0;
        $oid = hwi_snmp_read_tlv($vb['value'], $pos);
        if (!$oid || $oid['tag'] !== 0x06) break;
        $value = hwi_snmp_read_tlv($vb['value'], $pos);
        if (!$value) break;
        $varbinds[] = ['oid' => hwi_snmp_oid_decode($oid['value']), 'type' => $value['tag'], 'raw' => $value['value']];
    }
    return [
        'version' => hwi_snmp_int_value($version['value']),
        'request_id' => hwi_snmp_int_value($rid['value']),
        'error_status' => hwi_snmp_int_value($status['value']),
        'varbinds' => $varbinds,
    ];
}

/** Convert one varbind to a PHP value; null for noSuchObject/noSuchInstance/endOfMibView. */
function hwi_snmp_value(array $varbind): mixed
{
    $type = (int) $varbind['type'];
    $raw = (string) $varbind['raw'];
    if (in_array($type, [0x80, 0x81, 0x82], true)) return null;
    if ($type === 0x02) return hwi_snmp_int_value($raw);
    if (in_array($type, [0x41, 0x42, 0x43], true)) return hwi_snmp_int_value($raw);
    if ($type === 0x46) {
        $value = 0;
        for ($i = 0, $n = strlen($raw); $i < $n; $i++) $value = ($value << 8) | ord($raw[$i]);
        return $value;
    }
    if ($type === 0x04) return $raw;
    if ($type === 0x06) return hwi_snmp_oid_decode($raw);
    if ($type === 0x40 && strlen($raw) === 4) return inet_ntop($raw) ?: '';
    return $raw;
}

/* ---------------------------------------------------------------------------
 * UDP transport (stream sockets; PHP's sockets/snmp extensions are not required)
 * ------------------------------------------------------------------------- */

function hwi_snmp_port(): int
{
    $port = (int) (getenv('HWI_SNMP_PORT') ?: ($GLOBALS['hwi_snmp_port'] ?? 161));
    return ($port > 0 && $port <= 65535) ? $port : 161;
}

function hwi_snmp_exchange(string $host, string $community, int $version, int $pduType, array $oids, int $timeoutMs = 900, int $maxRepetitions = 25): ?array
{
    $requestId = random_int(1, 0x7FFFFFFF);
    $packet = hwi_snmp_message($version, $community, $pduType, $requestId, $oids, 0, $maxRepetitions);
    $socket = @stream_socket_client('udp://' . $host . ':' . hwi_snmp_port(), $errno, $errstr, 1, STREAM_CLIENT_CONNECT);
    if (!$socket) return null;
    stream_set_blocking($socket, false);
    if (@fwrite($socket, $packet) === false) {
        @fclose($socket);
        return null;
    }
    $deadline = microtime(true) + max(0.05, $timeoutMs / 1000);
    $result = null;
    while (($left = $deadline - microtime(true)) > 0) {
        $read = [$socket];
        $write = null;
        $except = null;
        $seconds = (int) floor($left);
        $micro = (int) (($left - $seconds) * 1000000);
        $ready = @stream_select($read, $write, $except, $seconds, $micro);
        if ($ready === false || $ready === 0) break;
        $data = @fread($socket, 65535);
        if ($data === false) break;
        if ($data === '') continue;
        $parsed = hwi_snmp_parse($data);
        if ($parsed && $parsed['request_id'] === $requestId) {
            $result = $parsed;
            break;
        }
    }
    @fclose($socket);
    return $result;
}

function hwi_snmp_walk(string $host, string $community, int $version, string $rootOid, int $maxRows = 4000, int $timeoutMs = 1200): array
{
    $rows = [];
    $prefix = rtrim($rootOid, '.') . '.';
    $current = rtrim($rootOid, '.');
    $bulk = $version === 1;
    while (count($rows) < $maxRows) {
        if ($bulk) {
            $response = hwi_snmp_exchange($host, $community, 1, 0xA5, [$current], $timeoutMs, min(25, $maxRows - count($rows)));
        } else {
            $response = hwi_snmp_exchange($host, $community, 0, 0xA1, [$current], $timeoutMs);
        }
        if (!$response || $response['error_status'] !== 0 || $response['varbinds'] === []) break;
        $progress = false;
        foreach ($response['varbinds'] as $varbind) {
            if (in_array($varbind['type'], [0x80, 0x81, 0x82], true)) return $rows;
            $oid = (string) $varbind['oid'];
            if (!str_starts_with($oid . '.', $prefix)) return $rows;
            if ($oid === $current && !$progress && isset($rows[$oid])) return $rows;
            if (isset($rows[$oid])) { $current = $oid; continue; }
            $rows[$oid] = hwi_snmp_value($varbind);
            $current = $oid;
            $progress = true;
        }
        if (!$progress) break;
    }
    return $rows;
}

/* ---------------------------------------------------------------------------
 * Discovery and collection
 * ------------------------------------------------------------------------- */

function hwi_switch_truncate(string $value, int $length): string
{
    if (function_exists('mb_substr')) return mb_substr($value, 0, $length, 'UTF-8');
    if (preg_match('/^.{0,' . $length . '}/us', $value, $match) === 1) return $match[0];
    return '';
}

function hwi_switch_clean_text(string $value): string
{
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', ' ', $value) ?? '';
    $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    return hwi_switch_truncate($value, 512);
}

function hwi_switch_norm_mac(string $mac): string
{
    $hex = strtolower(preg_replace('/[^0-9a-f]/i', '', $mac) ?? '');
    if (strlen($hex) !== 12) return '';
    if ($hex === '000000000000' || $hex === 'ffffffffffff') return '';
    return $hex;
}

function hwi_switch_raw_mac(mixed $raw): string
{
    if (!is_string($raw) || strlen($raw) !== 6) return '';
    $hex = strtolower(bin2hex($raw));
    return ($hex === '000000000000' || $hex === 'ffffffffffff') ? '' : $hex;
}

/** Communities to try, in order. Override with config hardware_inventory.snmp_communities (array). */
function hwi_switch_communities(): array
{
    $list = [];
    $config = $GLOBALS['config'] ?? null;
    if (is_array($config)) {
        $configured = $config['hardware_inventory']['snmp_communities'] ?? null;
        if (is_array($configured)) {
            foreach ($configured as $community) {
                $community = trim((string) $community);
                if ($community !== '') $list[] = $community;
            }
        }
    }
    return array_values(array_unique($list));
}

function hwi_switch_is_ipv4(string $ip): bool
{
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) return false;
    return !str_starts_with($ip, '127.') && !str_starts_with($ip, '169.254.') && $ip !== '0.0.0.0';
}

/**
 * Probe many hosts in parallel (chunks of 24) for SNMP agents. Returns
 * ip => [community, version, sys_descr, sys_name, sys_object_id, sys_services, bridge_mac].
 */
function hwi_snmp_probe_hosts(array $hosts, array $communities, float $timeoutSeconds = 0.4): array
{
    $hosts = array_values(array_unique(array_filter(array_map('strval', $hosts), 'hwi_switch_is_ipv4')));
    $found = [];
    $oids = [HWI_SNMP_OID_SYSDESCR, HWI_SNMP_OID_SYSNAME, HWI_SNMP_OID_SYSOBJECTID, HWI_SNMP_OID_SYSSERVICES, HWI_SNMP_OID_BASE_MAC];
    $port = hwi_snmp_port();
    foreach ($communities as $community) {
        if ($hosts === []) break;
        foreach (array_chunk($hosts, 24) as $chunk) {
            $sockets = [];
            foreach ($chunk as $ip) {
                $requestId = random_int(1, 0x7FFFFFFF);
                $packet = hwi_snmp_message(1, $community, 0xA0, $requestId, $oids);
                $socket = @stream_socket_client('udp://' . $ip . ':' . $port, $errno, $errstr, 1, STREAM_CLIENT_CONNECT);
                if (!$socket) continue;
                stream_set_blocking($socket, false);
                if (@fwrite($socket, $packet) === false) {
                    @fclose($socket);
                    continue;
                }
                $sockets[(int) $socket] = ['socket' => $socket, 'ip' => $ip, 'request_id' => $requestId];
            }
            $deadline = microtime(true) + $timeoutSeconds;
            while ($sockets !== [] && ($left = $deadline - microtime(true)) > 0) {
                $read = [];
                foreach ($sockets as $entry) $read[] = $entry['socket'];
                $write = null;
                $except = null;
                $seconds = (int) floor($left);
                $micro = (int) (($left - $seconds) * 1000000);
                $ready = @stream_select($read, $write, $except, $seconds, $micro);
                if ($ready === false || $ready === 0) break;
                foreach ($read as $socket) {
                    $id = (int) $socket;
                    if (!isset($sockets[$id])) continue;
                    $data = @fread($socket, 65535);
                    if ($data === false || $data === '') continue;
                    $parsed = hwi_snmp_parse($data);
                    if (!$parsed || $parsed['request_id'] !== $sockets[$id]['request_id']) continue;
                    $values = [];
                    foreach ($parsed['varbinds'] as $varbind) $values[$varbind['oid']] = hwi_snmp_value($varbind);
                    $found[$sockets[$id]['ip']] = [
                        'community' => $community,
                        'version' => 1,
                        'sys_descr' => hwi_switch_clean_text((string) ($values[HWI_SNMP_OID_SYSDESCR] ?? '')),
                        'sys_name' => hwi_switch_clean_text((string) ($values[HWI_SNMP_OID_SYSNAME] ?? '')),
                        'sys_object_id' => (string) ($values[HWI_SNMP_OID_SYSOBJECTID] ?? ''),
                        'sys_services' => (int) ($values[HWI_SNMP_OID_SYSSERVICES] ?? 0),
                        'bridge_mac' => hwi_switch_raw_mac($values[HWI_SNMP_OID_BASE_MAC] ?? null),
                    ];
                    @fclose($socket);
                    unset($sockets[$id]);
                }
            }
            foreach ($sockets as $entry) @fclose($entry['socket']);
        }
        $hosts = array_values(array_diff($hosts, array_keys($found)));
    }
    return $found;
}

/** Gateways and agent subnets from the newest inventory snapshots plus local interfaces. */
function hwi_switch_network_hints(PDO $pdo): array
{
    $gateways = [];
    $prefixes = [];
    $addPrefix = static function (string $ip) use (&$prefixes): void {
        if (!hwi_switch_is_ipv4($ip)) return;
        $parts = explode('.', $ip);
        $prefixes[$parts[0] . '.' . $parts[1] . '.' . $parts[2]] = true;
    };

    if (function_exists('net_get_interfaces')) {
        foreach ((array) @net_get_interfaces() as $interface) {
            foreach ((array) ($interface['unicast'] ?? []) as $item) {
                $ip = (string) ($item['address'] ?? '');
                if (hwi_switch_is_ipv4($ip)) $addPrefix($ip);
            }
        }
    }

    try {
        $rows = $pdo->query(
            'SELECT s.payload_json FROM hardware_inventory_snapshots s
             JOIN (SELECT agent_id, MAX(id) AS max_id FROM hardware_inventory_snapshots GROUP BY agent_id) latest ON latest.max_id = s.id'
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach ($rows as $json) {
            $payload = json_decode((string) $json, true);
            if (!is_array($payload)) continue;
            foreach ((array) ($payload['network_adapters'] ?? []) as $adapter) {
                if (!is_array($adapter)) continue;
                foreach ((array) ($adapter['IPAddress'] ?? []) as $ip) {
                    $addPrefix((string) $ip);
                }
                foreach ((array) ($adapter['DefaultIPGateway'] ?? []) as $gateway) {
                    $gateway = (string) $gateway;
                    if (!hwi_switch_is_ipv4($gateway)) continue;
                    $gateways[$gateway] = true;
                    $addPrefix($gateway);
                }
            }
            $switchGateway = (string) ($payload['switch']['gateway_ip'] ?? '');
            if (hwi_switch_is_ipv4($switchGateway)) $gateways[$switchGateway] = true;
        }
    } catch (Throwable) {
        // No snapshots or table yet: local interfaces are enough for discovery.
    }

    return ['gateways' => array_keys($gateways), 'prefixes' => array_keys($prefixes)];
}

/**
 * Read one switch: system name plus MAC address -> port table.
 * Returns null when the host is not a bridge/switch or does not answer.
 * @return array{ip:string,name:string,description:string,entries:array<string,array{port:string,desc:string,count:int,bp:int}>}|null
 */
function hwi_switch_read(string $ip, string $community, int $version, ?array $probe = null): ?array
{
    $meta = hwi_snmp_exchange($ip, $community, $version, 0xA0, [HWI_SNMP_OID_SYSDESCR, HWI_SNMP_OID_SYSNAME, HWI_SNMP_OID_BASE_MAC], 1000);
    $sysName = (string) ($probe['sys_name'] ?? '');
    $sysDescr = (string) ($probe['sys_descr'] ?? '');
    $bridgeMac = (string) ($probe['bridge_mac'] ?? '');
    if ($meta && $meta['error_status'] === 0) {
        foreach ($meta['varbinds'] as $varbind) {
            if ($varbind['oid'] === HWI_SNMP_OID_SYSNAME) $sysName = hwi_switch_clean_text((string) (hwi_snmp_value($varbind) ?? ''));
            if ($varbind['oid'] === HWI_SNMP_OID_SYSDESCR) $sysDescr = hwi_switch_clean_text((string) (hwi_snmp_value($varbind) ?? ''));
            if ($varbind['oid'] === HWI_SNMP_OID_BASE_MAC) $bridgeMac = hwi_switch_raw_mac(hwi_snmp_value($varbind));
        }
    }

    $fdbRows = hwi_snmp_walk($ip, $community, $version, HWI_SNMP_OID_FDB_PORT, 3000, 1200);
    $qFdbRows = hwi_snmp_walk($ip, $community, $version, HWI_SNMP_OID_QBRIDGE_FDB_PORT, 6000, 1200);
    if ($fdbRows === [] && $qFdbRows === [] && $bridgeMac === '') return null;

    $byMac = [];
    $collect = static function (array $rows) use (&$byMac): void {
        foreach ($rows as $oid => $value) {
            $arcs = explode('.', (string) $oid);
            if (count($arcs) < 7) continue;
            $hex = '';
            $valid = true;
            foreach (array_slice($arcs, -6) as $arc) {
                $number = (int) $arc;
                if ($number < 0 || $number > 255) { $valid = false; break; }
                $hex .= str_pad(dechex($number), 2, '0', STR_PAD_LEFT);
            }
            if (!$valid) continue;
            $hex = hwi_switch_norm_mac($hex);
            $port = (int) $value;
            if ($hex === '' || $port <= 0) continue;
            if (!isset($byMac[$hex]) || $port < $byMac[$hex]) $byMac[$hex] = $port;
        }
    };
    $collect($fdbRows);
    $collect($qFdbRows);

    $entries = [];
    if ($byMac !== []) {
        $bpToIf = [];
        foreach (hwi_snmp_walk($ip, $community, $version, HWI_SNMP_OID_BASE_PORT_IFINDEX, 2000, 1200) as $oid => $value) {
            $arcs = explode('.', (string) $oid);
            $bpToIf[(int) end($arcs)] = (int) $value;
        }
        $ifNames = [];
        $ifAliases = [];
        $ifIndex = static function (array $rows, bool $numeric): array {
            $out = [];
            foreach ($rows as $oid => $value) {
                $arcs = explode('.', (string) $oid);
                $key = $numeric ? (int) end($arcs) : (string) $oid;
                $out[$key] = (string) $value;
            }
            return $out;
        };
        $ifNameRows = hwi_snmp_walk($ip, $community, $version, HWI_SNMP_OID_IFNAME, 3000, 1200);
        $ifDescrRows = $ifNameRows === [] ? hwi_snmp_walk($ip, $community, $version, HWI_SNMP_OID_IFDESCR, 3000, 1200) : [];
        $ifNames = $ifIndex($ifNameRows !== [] ? $ifNameRows : $ifDescrRows, true);
        $ifAliases = $ifIndex(hwi_snmp_walk($ip, $community, $version, HWI_SNMP_OID_IFALIAS, 3000, 1200), true);

        $portCount = [];
        foreach ($byMac as $mac => $bridgePort) {
            $if = $bpToIf[$bridgePort] ?? 0;
            $label = trim((string) ($ifNames[$if] ?? ''));
            if ($label === '') $label = 'port ' . $bridgePort;
            $desc = trim((string) ($ifAliases[$if] ?? ''));
            $entries[$mac] = ['port' => $label, 'desc' => $desc, 'bp' => $bridgePort, 'count' => 0];
            $portCount[$label] = ($portCount[$label] ?? 0) + 1;
        }
        foreach ($entries as $mac => $entry) $entries[$mac]['count'] = $portCount[$entry['port']] ?? 1;
    }

    return [
        'ip' => $ip,
        'name' => $sysName !== '' ? $sysName : $ip,
        'description' => $sysDescr,
        'entries' => $entries,
    ];
}

function hwi_switch_ensure_tables(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS hardware_inventory_switch_links (
        mac VARCHAR(12) NOT NULL,
        ip VARCHAR(45) NOT NULL DEFAULT '',
        switch_name VARCHAR(255) NOT NULL DEFAULT '',
        switch_ip VARCHAR(45) NOT NULL DEFAULT '',
        switch_port VARCHAR(255) NOT NULL DEFAULT '',
        switch_port_desc VARCHAR(255) NOT NULL DEFAULT '',
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (mac),
        KEY idx_hwi_switch_links_switch (switch_ip)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS hardware_inventory_switches (
        switch_ip VARCHAR(45) NOT NULL,
        community VARCHAR(128) NOT NULL DEFAULT '',
        version TINYINT UNSIGNED NOT NULL DEFAULT 1,
        system_name VARCHAR(255) NOT NULL DEFAULT '',
        system_description VARCHAR(512) NOT NULL DEFAULT '',
        last_seen_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (switch_ip)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/**
 * Discover switches, read their MAC tables and refresh the computer -> switch link map.
 * @return array{switches:int,links:int,computers:int,probed:int,scanned_subnets:int,switch_names:list<string>}
 */
function hwi_switch_scan(PDO $pdo, array $options = []): array
{
    hwi_switch_ensure_tables($pdo);
    $communities = array_values(array_filter(array_map(static fn($v) => trim((string) $v), (array) ($options['communities'] ?? hwi_switch_communities())), static fn($v) => $v !== ''));
    if ($communities === []) throw new RuntimeException('SNMP credentials are not configured.');

    $hints = hwi_switch_network_hints($pdo);
    $knownRows = $pdo->query('SELECT switch_ip, community, version FROM hardware_inventory_switches')->fetchAll(PDO::FETCH_ASSOC);
    $known = [];
    foreach ($knownRows as $row) $known[(string) $row['switch_ip']] = $row;

    $probeHosts = [];
    foreach (array_keys($known) as $ip) $probeHosts[] = $ip;
    foreach ($hints['gateways'] as $ip) $probeHosts[] = $ip;
    foreach ((array) ($options['hosts'] ?? []) as $ip) $probeHosts[] = (string) $ip;
    if (!empty($options['hosts'])) {
        $probeHosts = array_map('strval', (array) $options['hosts']);
        $known = array_intersect_key($known, array_fill_keys($probeHosts, true));
    }
    $probeHosts = array_values(array_unique($probeHosts));
    $probed = hwi_snmp_probe_hosts($probeHosts, $communities, 0.5);

    $scanSubnets = 0;
    if (!empty($options['discover']) && empty($options['hosts'])) {
        $prefixes = $hints['prefixes'];
        if (is_array($options['prefixes'] ?? null)) $prefixes = array_values(array_map('strval', (array) $options['prefixes']));
        $prefixes = array_slice(array_values(array_unique($prefixes)), 0, 4);
        foreach ($prefixes as $prefix) {
            if (!preg_match('/^\d{1,3}\.\d{1,3}\.\d{1,3}$/', $prefix)) continue;
            $scanSubnets++;
            $hosts = [];
            for ($i = 1; $i <= 254; $i++) {
                $ip = $prefix . '.' . $i;
                if (isset($probed[$ip])) continue;
                $hosts[] = $ip;
            }
            $probed += hwi_snmp_probe_hosts($hosts, $communities, 0.35);
        }
    }

    $switches = [];
    foreach ($probed as $ip => $info) {
        $switches[$ip] = ['ip' => (string) $ip] + $info;
    }
    foreach ($known as $ip => $row) {
        if (!isset($switches[$ip])) $switches[$ip] = ['ip' => $ip, 'community' => (string) $row['community'], 'version' => (int) $row['version']];
    }

    $storeSwitch = $pdo->prepare(
        'INSERT INTO hardware_inventory_switches (switch_ip, community, version, system_name, system_description, last_seen_at)
         VALUES (?,?,?,?,?,NOW())
         ON DUPLICATE KEY UPDATE community=VALUES(community), version=VALUES(version),
           system_name=VALUES(system_name), system_description=VALUES(system_description), last_seen_at=NOW()'
    );
    $collectResults = [];
    foreach ($switches as $ip => $info) {
        $community = (string) ($info['community'] ?? '');
        $version = (int) ($info['version'] ?? 1);
        if ($community === '') continue;
        $read = hwi_switch_read((string) $ip, $community, $version, $info);
        if ($read === null) continue;
        $collectResults[] = $read;
        $storeSwitch->execute([
            (string) $ip,
            $community,
            max(0, min(2, $version)),
            hwi_switch_truncate($read['name'], 255),
            hwi_switch_truncate($read['description'], 512),
        ]);
    }

    // Candidate link per MAC; prefer the switch/port with the fewest learned MACs
    // (the access port), and only then the lowest port number.
    $candidates = [];
    foreach ($collectResults as $switch) {
        foreach ($switch['entries'] as $mac => $entry) {
            $candidates[$mac][] = [
                'switch_name' => $switch['name'],
                'switch_ip' => $switch['ip'],
                'switch_port' => $entry['port'],
                'switch_port_desc' => $entry['desc'],
                'count' => (int) $entry['count'],
                'bp' => (int) $entry['bp'],
            ];
        }
    }
    $best = [];
    foreach ($candidates as $mac => $list) {
        usort($list, static function (array $a, array $b): int {
            return ($a['count'] <=> $b['count'])
                ?: ($a['bp'] <=> $b['bp'])
                ?: strcmp($a['switch_ip'], $b['switch_ip']);
        });
        $best[$mac] = $list[0];
    }

    $snapshots = $pdo->query(
        'SELECT s.payload_json FROM hardware_inventory_agents a
         JOIN hardware_inventory_snapshots s ON s.id = (
             SELECT s2.id FROM hardware_inventory_snapshots s2 WHERE s2.agent_id = a.id ORDER BY s2.captured_at DESC, s2.id DESC LIMIT 1
         )'
    )->fetchAll(PDO::FETCH_COLUMN);
    $upsert = $pdo->prepare(
        'INSERT INTO hardware_inventory_switch_links (mac, ip, switch_name, switch_ip, switch_port, switch_port_desc, updated_at)
         VALUES (?,?,?,?,?,?,NOW())
         ON DUPLICATE KEY UPDATE ip=VALUES(ip), switch_name=VALUES(switch_name), switch_ip=VALUES(switch_ip),
           switch_port=VALUES(switch_port), switch_port_desc=VALUES(switch_port_desc), updated_at=NOW()'
    );
    $seenMacs = [];
    $computerMacs = [];
    foreach ($snapshots as $json) {
        $payload = json_decode((string) $json, true);
        if (!is_array($payload)) continue;
        foreach ((array) ($payload['network_adapters'] ?? []) as $adapter) {
            if (!is_array($adapter)) continue;
            $mac = hwi_switch_norm_mac((string) ($adapter['MACAddress'] ?? ''));
            if ($mac === '') continue;
            $ip = '';
            foreach ((array) ($adapter['IPAddress'] ?? []) as $candidate) {
                if (hwi_switch_is_ipv4((string) $candidate)) { $ip = (string) $candidate; break; }
            }
            if ($ip === '') {
                foreach ((array) ($adapter['DefaultIPGateway'] ?? []) as $gateway) {
                    if (hwi_switch_is_ipv4((string) $gateway)) { $ip = (string) $gateway; break; }
                }
            }
            if (isset($best[$mac])) {
                $seenMacs[$mac] = true;
                $computerMacs[$mac] = $ip;
                $link = $best[$mac];
                $upsert->execute([
                    $mac,
                    $ip,
                    hwi_switch_truncate((string) $link['switch_name'], 255),
                    (string) $link['switch_ip'],
                    hwi_switch_truncate((string) $link['switch_port'], 255),
                    hwi_switch_truncate((string) $link['switch_port_desc'], 255),
                ]);
            }
        }
    }
    // Keep rows for MACs that were not in the newest snapshots out of the table after a week.
    $pdo->exec("DELETE FROM hardware_inventory_switch_links WHERE updated_at < NOW() - INTERVAL 7 DAY");

    return [
        'switches' => count($collectResults),
        'links' => count($seenMacs),
        'computers' => count($snapshots),
        'probed' => count($probed),
        'scanned_subnets' => $scanSubnets,
        'switch_names' => array_values(array_unique(array_map(static fn(array $s): string => $s['name'], $collectResults))),
    ];
}

/** Cached lookup for Profile.php: normalized MAC -> link row or null. */
function hwi_switch_link_for_mac(string $mac): ?array
{
    $normalized = hwi_switch_norm_mac($mac);
    if ($normalized === '') return null;
    static $cache = [];
    if (array_key_exists($normalized, $cache)) return $cache[$normalized];
    $cache[$normalized] = null;
    try {
        if (!function_exists('db')) return null;
        $pdo = db();
        $stmt = $pdo->prepare('SELECT switch_name, switch_ip, switch_port, switch_port_desc, updated_at FROM hardware_inventory_switch_links WHERE mac = ? LIMIT 1');
        $stmt->execute([$normalized]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row) && ($row['switch_ip'] ?? '') !== '') $cache[$normalized] = $row;
    } catch (Throwable) {
        return null;
    }
    return $cache[$normalized];
}

function hwi_switch_php_cli(): string
{
    $candidates = [];
    $config = $GLOBALS['config'] ?? null;
    if (is_array($config)) {
        $configured = trim((string) ($config['hardware_inventory']['php_cli'] ?? ''));
        if ($configured !== '') $candidates[] = $configured;
    }
    if (defined('PHP_BINARY') && preg_match('/php(\.exe)?$/i', (string) PHP_BINARY)) $candidates[] = (string) PHP_BINARY;
    foreach (['C:/xampp/php/php.exe', 'D:/xampp/php/php.exe', 'C:/PHP/php.exe', 'C:/php/php.exe'] as $candidate) $candidates[] = $candidate;
    foreach ($candidates as $candidate) {
        if (is_file($candidate)) return str_replace('\\', '/', $candidate);
    }
    return '';
}

/** Compatibility no-op; panel requests do not launch SNMP tasks. */
function hwi_switch_auto_refresh(): void {}
