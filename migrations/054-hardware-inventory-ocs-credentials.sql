-- Separate OCS credentials from the existing .NET Ticket Agent token.
-- This lets OCS replace the legacy local Collector without rotating or disabling
-- the established x64 Agent credentials on the same computer.
CREATE TABLE IF NOT EXISTS hardware_inventory_ocs_credentials (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 agent_id BIGINT UNSIGNED NOT NULL,
 token_hash CHAR(64) NOT NULL,
 token_label VARCHAR(120) NOT NULL DEFAULT 'OCS Agent',
 is_enabled TINYINT(1) NOT NULL DEFAULT 1,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 rotated_at DATETIME NULL,
 last_seen_at DATETIME NULL,
 PRIMARY KEY (id),
 UNIQUE KEY uq_hwi_ocs_agent (agent_id),
 UNIQUE KEY uq_hwi_ocs_token (token_hash),
 KEY idx_hwi_ocs_enabled_seen (is_enabled,last_seen_at),
 CONSTRAINT fk_hwi_ocs_credential_agent FOREIGN KEY (agent_id) REFERENCES hardware_inventory_agents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hardware_inventory_ocs_previous_tokens (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 agent_id BIGINT UNSIGNED NOT NULL,
 token_hash CHAR(64) NOT NULL,
 expires_at DATETIME NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 UNIQUE KEY uq_hwi_ocs_previous (agent_id,token_hash),
 KEY idx_hwi_ocs_previous_expiry (agent_id,expires_at),
 CONSTRAINT fk_hwi_ocs_previous_agent FOREIGN KEY (agent_id) REFERENCES hardware_inventory_agents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Repair installations where the earlier r27 OCS provisioner temporarily reused
-- hardware_inventory_agents.token_hash. Preserve that raw-token hash as OCS auth,
-- then restore the pre-OCS Ticket Agent hash from the 7-day rotation grace row.
INSERT INTO hardware_inventory_ocs_credentials
    (agent_id,token_hash,token_label,is_enabled,created_at,rotated_at)
SELECT
    a.id,
    a.token_hash,
    COALESCE(NULLIF(a.token_label,''),'OCS Agent'),
    a.is_enabled,
    NOW(),
    NOW()
FROM hardware_inventory_agents a
WHERE a.token_label LIKE 'OCS GPO:%'
ON DUPLICATE KEY UPDATE
    token_hash=VALUES(token_hash),
    token_label=VALUES(token_label),
    is_enabled=VALUES(is_enabled),
    rotated_at=NOW();

UPDATE hardware_inventory_agents a
SET
    a.token_hash = (
        SELECT p.token_hash
        FROM hardware_inventory_previous_tokens p
        WHERE p.agent_id=a.id AND p.expires_at>NOW()
        ORDER BY p.created_at DESC
        LIMIT 1
    ),
    a.token_label = 'Ticket Agent (restored from pre-OCS token)'
WHERE a.token_label LIKE 'OCS GPO:%'
  AND EXISTS (
      SELECT 1
      FROM hardware_inventory_previous_tokens p
      WHERE p.agent_id=a.id AND p.expires_at>NOW()
  );

UPDATE hardware_inventory_agents a
SET a.token_hash = SHA2(CONCAT(UUID(), RAND(), NOW()), 256),
    a.token_label = 'Ticket Agent token requires reissue'
WHERE a.token_label LIKE 'OCS GPO:%'
  AND NOT EXISTS (
      SELECT 1
      FROM hardware_inventory_previous_tokens p
      WHERE p.agent_id=a.id AND p.expires_at>NOW()
  );

-- The restored current Ticket Agent hash no longer needs a grace copy. Remove
-- stale hashes from the shared legacy table so an old OCS token cannot bypass
-- the separate OCS credential enable/disable switch through the main API.
DELETE p
FROM hardware_inventory_previous_tokens p
INNER JOIN hardware_inventory_agents a ON a.id=p.agent_id
WHERE a.token_label='Ticket Agent (restored from pre-OCS token)';
