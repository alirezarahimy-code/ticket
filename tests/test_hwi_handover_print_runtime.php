<?php
declare(strict_types=1);

/**
 * Runtime guard for the three defects reported after 1.63.13:
 *
 *  1. The printed hand-over form showed «نام سوییچ / آی‌پی سوییچ / پورت متصل به سوییچ»
 *     empty even though the values existed. Cause: hwi_handover_context() read that
 *     triple from the *manual* profile only, while the triple is collected
 *     automatically. Machines filled by the Collector printed blanks.
 *  2. The «چاپ فرم تحویل» button did nothing. Cause: the print page emitted an inline
 *     <script> and an onclick="" without the CSP nonce, and the site CSP is
 *     `script-src 'self' 'nonce-…'`, so the browser dropped both.
 *  3. Opening the module landed on a blank identification form instead of the dashboard.
 *
 * This test exercises the real functions with a stand-in PDO (no MySQL needed) and
 * fails if any of the three comes back. Run: php tests/test_hwi_handover_print_runtime.php
 */

function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
/** The site hands the print page its per-request nonce through this function. */
function csp_nonce(): string { return 'runtime-nonce-value'; }
/** Persian date helper from the site; a fixed value keeps the form deterministic. */
function persian_date(string $value): string { return '1403/09/14'; }
require_once __DIR__ . '/../modules/hardware-inventory/Profile.php';
require_once __DIR__ . '/../modules/hardware-inventory/Handover.php';

/** One prepared statement whose single row is fixed; enough for these helpers. */
final class HwiRuntimeStmt extends PDOStatement
{
    /** @param list<mixed> $row */
    public function __construct(private array $row) {}
    public function execute(?array $params = null): bool { return true; }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed { return $this->row[0] ?? false; }
    public function fetchColumn(int $column = 0): mixed { return $this->row[0] ?? false; }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return $this->row; }
}

/** Maps a query fragment to the row it returns, so no database is required. */
final class HwiRuntimePdo extends PDO
{
    /** @param array<string,list<mixed>> $map */
    public function __construct(private array $map) {}
    public function prepare(string $sql, array $options = []): HwiRuntimeStmt
    {
        foreach ($this->map as $needle => $row) {
            if (str_contains($sql, (string) $needle)) return new HwiRuntimeStmt($row);
        }
        return new HwiRuntimeStmt([]);
    }
    public function query(string $sql, ?int $fetchMode = null, mixed ...$fetchModeArgs): HwiRuntimeStmt { return new HwiRuntimeStmt([]); }
}

$failures = [];
$checks = 0;
$check = static function (bool $ok, string $message) use (&$failures, &$checks): void {
    $checks++;
    if (!$ok) $failures[] = $message;
};

// --- 1) the switch triple must survive with no manual profile at all ------------
$payload = [
    'schema_version' => 1,
    'captured_at' => '2026-12-05T06:00:00Z',
    'computer' => ['hostname' => 'HWI-RT-01', 'manufacturer' => 'Dell Inc.', 'model' => 'OptiPlex 3080', 'current_user' => 'ORG\\qc'],
    'bios' => ['SerialNumber' => 'ENC-5521'],
    'operating_system' => ['Caption' => 'Microsoft Windows 11 Pro'],
    'processors' => [['Name' => 'Intel Core i5-10400']],
    'memory_modules' => [['Capacity' => '8589934592']],
    'physical_disks' => [['Index' => 0, 'Model' => 'Samsung SSD', 'Size' => '512110190592']],
    'network_adapters' => [[
        'Description' => 'Intel(R) Ethernet Connection',
        'MACAddress' => 'AA:BB:CC:DD:EE:FF',
        'IPAddress' => ['10.0.0.55'],
        'DefaultIPGateway' => ['10.0.0.1'],
        'IPEnabled' => true,
    ]],
    'switch' => ['source' => 'lldp', 'system_name' => 'SW-CORE-1', 'management_ip' => '10.0.0.2', 'port_id' => 'Gi1/0/24'],
];
$agentRow = ['id' => 7, 'hostname' => 'HWI-RT-01', 'asset_tag' => 'A-100', 'agent_uuid' => 'uuid-1'];
$profileWithoutManual = new HwiRuntimePdo([
    'SELECT id, hostname, asset_tag, agent_uuid' => [$agentRow],
    'SELECT payload_json, captured_at' => [['payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE), 'captured_at' => '2026-12-05 06:00:00']],
    'SELECT profile_json' => [],
]);
$context = hwi_handover_context($profileWithoutManual, 7);
$fields = is_array($context) ? (array) ($context['fields'] ?? []) : [];
$check(($fields['switch_name'] ?? '') === 'SW-CORE-1', 'the collected switch name is lost when no manual profile exists');
$check(($fields['switch_ip'] ?? '') === '10.0.0.2', 'the collected switch IP is lost when no manual profile exists');
$check(($fields['switch_port'] ?? '') === 'Gi1/0/24', 'the collected switch port is lost when no manual profile exists');
$check(($fields['device_model'] ?? '') !== '', 'the device model is lost when no manual profile exists');

// --- 1b) an operator correction still wins over the collection ------------------
$manualJson = json_encode(['_auto_overrides' => ['switch_ip' => '10.0.0.99'], 'plaque_number' => 'P-1'], JSON_UNESCAPED_UNICODE);
$profileWithCorrection = new HwiRuntimePdo([
    'SELECT id, hostname, asset_tag, agent_uuid' => [$agentRow],
    'SELECT payload_json, captured_at' => [['payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE), 'captured_at' => '2026-12-05 06:00:00']],
    'SELECT profile_json' => [$manualJson],
    'SELECT u.username, u.full_name' => [['username'=>'editor-fixture','full_name'=>'Stored Editor']],
]);
$corrected = hwi_handover_context($profileWithCorrection, 7);
$correctedFields = is_array($corrected) ? (array) ($corrected['fields'] ?? []) : [];
$check(($correctedFields['switch_ip'] ?? '') === '10.0.0.99', 'the operator correction on the switch IP is ignored');
$check(($correctedFields['switch_name'] ?? '') === 'SW-CORE-1', 'a correction on one field wipes the collected value of another');
$check(($correctedFields['plaque_number'] ?? '') === 'P-1', 'manual plaque fields stopped reaching the form');
$check(!isset($correctedFields['_auto_overrides']), 'the internal override key leaked into the printed device data');
$check(($fields['registrar_name'] ?? null) === '', 'an unknown editor must not be inferred');
$check(($correctedFields['registrar_name'] ?? '') === 'editor-fixture - Stored Editor', 'stored editor did not reach handover');

// --- 2) the printed page must be printable under the site CSP -------------------
$handover = [
    'form_number' => 'HWI-1403-0007',
    'printed_at' => '2026-12-05 10:00:00',
    'printed_by_name' => 'مدیر',
    'recipient_name' => 'علی رضایی',
    'recipient_unit' => 'واحد فناوری',
    'recipient_personnel_number' => '1234',
    'recipient_phone' => '02100000000',
    'hostname' => 'HWI-RT-01',
    'asset_tag' => 'A-100',
    'device_json' => json_encode($fields, JSON_UNESCAPED_UNICODE),
];
$nonce = 'runtime-nonce-value';
$printed = '';
ob_start();
hwi_handover_print_document(new HwiRuntimePdo([]), $handover, true, false);
$printed = (string) ob_get_clean();
$check($printed !== '', 'the printed form produced no HTML');
$check(str_contains($printed, 'nonce="' . $nonce . '"'), 'the print script carries no CSP nonce (the browser drops it)');
$check(!str_contains($printed, 'onclick="'), 'the print button still relies on an onclick attribute (blocked by the CSP)');
$check(str_contains($printed, 'id="hwi-handover-print"'), 'the print button has no id');
$check(str_contains($printed, 'window.print()'), 'the print page never calls window.print()');
$check(str_contains($printed, 'document.fonts.ready'), 'the print page does not wait for its webfonts');
$check(str_contains($printed, 'SW-CORE-1'), 'the printed form does not show the switch name');
$check(str_contains($printed, '10.0.0.2'), 'the printed form does not show the switch IP');
$check(str_contains($printed, 'Gi1/0/24'), 'the printed form does not show the switch port');
$check(str_contains($printed, '"B Titr"'), 'the printed headings are not in B Titr');
$check(str_contains($printed, '"B Nazanin"'), 'the printed body is not in B Nazanin');
$check(str_contains($printed, 'assets/fonts/Samim-Regular.woff2'), 'the print page has no bundled fallback font');
$check(substr_count($printed, '@page{size:A4') === 1, 'the print page declares @page more than once');

// --- 3) opening the module lands on the dashboard ------------------------------
$pageSource = (string) file_get_contents(__DIR__ . '/../modules/hardware-inventory/Page.php');
$check(
    str_contains($pageSource, "if (\$hwiView === '' && \$selectedId === 0 && !\$hwiHasAction)")
    && str_contains($pageSource, "\$hwiView = 'dashboard';"),
    'opening hardware-inventory.php does not land on the dashboard'
);
$check(str_contains($pageSource, "isset(\$_GET['q'])"), 'a search link would be swallowed by the dashboard redirect');

$check(($fields['record_number'] ?? '') === 'HWI-RT-01', 'automatic record identifier is missing');
$check(str_contains($printed, 'شناسهٔ شناسنامه'), 'printed record identifier row is missing');

final class HwiRetryStmt extends PDOStatement
{
    public function __construct(private HwiRetryPdo $db, private bool $isInsert) {}
    public function execute(?array $params = null): bool
    {
        if (!$this->isInsert) return true;
        $this->db->attempts[] = $params[1];
        if (count($this->db->attempts) === 1) {
            $e = new PDOException('Synthetic duplicate key');
            $e->errorInfo = ['23000', 1062, 'duplicate'];
            throw $e;
        }
        return true;
    }
    public function fetchColumn(int $column = 0): mixed
    {
        return $this->db->attempts[0] ?? false;
    }
}
final class HwiRetryPdo extends PDO
{
    public array $attempts = [];
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new HwiRetryStmt($this, str_starts_with($query, 'INSERT'));
    }
    public function lastInsertId(?string $name = null): string|false { return '41'; }
}
$retry = new HwiRetryPdo();
$check(hwi_handover_record($retry, ['agent_id'=>7,'recipient_name'=>'Fixture']) === 41
    && count($retry->attempts) === 2 && $retry->attempts[0] !== $retry->attempts[1], 'handover duplicate key did not retry with a fresh number');

$apiSource = file_get_contents(__DIR__.'/../api/hardware-inventory.php');
$ipWrite = strpos($apiSource, '$requestAllowed = hwi_count_ip_attempt(');
$bodyRead = strpos($apiSource, "file_get_contents('php://input')");
$ingestStart = strpos($apiSource, '$pdo->beginTransaction();');
$check($ipWrite !== false && $bodyRead !== false && $ingestStart !== false && $ipWrite < $bodyRead && $bodyRead < $ingestStart,
    'IP attempt must commit before body validation and outside the ingest transaction');

if ($failures !== []) {
    fwrite(STDERR, "FAIL — {$checks} runtime checks, " . count($failures) . " failed:\n  - " . implode("\n  - ", $failures) . "\n");
    exit(1);
}
echo "PASS — {$checks} runtime checks: the printed hand-over form shows the collected switch values, "
    . "prints under the CSP (nonce, no onclick, webfont-aware) with B Titr/B Nazanin, and the module opens on the dashboard.\n";
