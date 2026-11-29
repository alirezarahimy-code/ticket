<?php
declare(strict_types=1);

namespace Ticket\HardwareInventory;

use PDO;

final class AgentAuthenticator
{
    public static function issue(PDO $pdo, string $label, ?int $createdBy = null, bool $canDirectorySync = false): array
    {
        $label = trim($label);
        if ($label === '') {
            throw new \InvalidArgumentException('نام عامل الزامی است.');
        }
        $agentUuid = self::uuid();
        $token = bin2hex(random_bytes(32));
        $stmt = $pdo->prepare(
            "INSERT INTO inventory_agents (agent_uuid, label, token_hash, token_prefix, status, platform, can_directory_sync, created_by, created_at)
             VALUES (?, ?, ?, ?, 'active', 'windows', ?, ?, NOW())"
        );
        $stmt->execute([$agentUuid, $label, hash('sha256', $token), substr($token, 0, 10), $canDirectorySync ? 1 : 0, $createdBy]);
        return ['agent_uuid' => $agentUuid, 'token' => $token, 'agent_id' => (int) $pdo->lastInsertId()];
    }

    public static function authenticate(PDO $pdo, string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/i', $token)) {
            return null;
        }
        $hash = hash('sha256', strtolower($token));
        $stmt = $pdo->prepare("SELECT id, agent_uuid, asset_id, label, platform, status, token_hash, can_directory_sync FROM inventory_agents WHERE token_hash = ? AND status = 'active' AND revoked_at IS NULL LIMIT 1");
        $stmt->execute([$hash]);
        $agent = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($agent) || !hash_equals($hash, (string) $agent['token_hash'])) {
            return null;
        }
        $pdo->prepare('UPDATE inventory_agents SET last_seen_at = NOW() WHERE id = ?')->execute([(int) $agent['id']]);
        return $agent;
    }

    public static function revoke(PDO $pdo, int $agentId): void
    {
        $pdo->prepare("UPDATE inventory_agents SET status = 'revoked', revoked_at = NOW() WHERE id = ?")->execute([$agentId]);
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
