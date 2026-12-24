<?php
declare(strict_types=1);
// Test the real accounting helper with a transactional fixture, no network or credentials.
require dirname(__DIR__).'/modules/hardware-inventory/RateLimit.php';
final class HwiRateFixture extends PDO
{
    public int $persisted = 297;
    public ?int $pending = null;
    public bool $failRead = false;
    public function __construct() {}
    public function beginTransaction(): bool { $this->pending = $this->persisted; return true; }
    public function inTransaction(): bool { return $this->pending !== null; }
    public function commit(): bool { $this->persisted = $this->pending; $this->pending = null; return true; }
    public function rollBack(): bool { $this->pending = null; return true; }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new HwiRateFixtureStatement($this, str_starts_with($query, 'INSERT'));
    }
}
final class HwiRateFixtureStatement extends PDOStatement
{
    public function __construct(private HwiRateFixture $db, private bool $write) {}
    public function execute(?array $params = null): bool
    {
        if (($params[0] ?? '') !== 'ip' || !$this->db->inTransaction()) throw new LogicException('Fixture expected IP accounting in a transaction.');
        if ($this->write) $this->db->pending++;
        return true;
    }
    public function fetchColumn(int $column = 0): mixed
    {
        if ($this->db->failRead) throw new RuntimeException('simulated read error');
        return $this->db->pending;
    }
}
$db = new HwiRateFixture();
for ($expected = 298; $expected <= 300; $expected++) {
    if (!hwi_count_ip_attempt($db, '192.0.2.8')) throw new RuntimeException('Fixture unexpectedly limited.');
    $db->beginTransaction();
    // Simulate a later rejected ingest request.
    $db->rollBack();
    if ($db->persisted !== $expected) throw new RuntimeException('Ingest rollback erased an IP charge.');
}
if (hwi_count_ip_attempt($db,'192.0.2.8') || $db->persisted !== 301) throw new RuntimeException('Limit was not reached or persisted.');
$db->failRead = true;
try { hwi_count_ip_attempt($db,'192.0.2.8'); throw new LogicException('Expected fixture error.'); }
catch (RuntimeException $error) {
    if ($db->inTransaction() || $db->persisted !== 301) throw new LogicException('Accounting failure left a partial transaction.');
}
echo "PASS: IP accounting survives later rollback and enforces the limit in a transactional fixture.\n";
