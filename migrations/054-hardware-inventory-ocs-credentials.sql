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
