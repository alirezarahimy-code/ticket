-- Hardware Inventory hardening: token grace, request rate limits and searchable snapshots.
CREATE TABLE IF NOT EXISTS hardware_inventory_previous_tokens (
    agent_id BIGINT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (agent_id,token_hash),
    KEY idx_hwi_previous_token_expiry (expires_at),
    KEY idx_hwi_previous_agent_expiry (agent_id,expires_at),
    CONSTRAINT fk_hwi_previous_token_agent FOREIGN KEY (agent_id) REFERENCES hardware_inventory_agents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hardware_inventory_rate_limits (
    scope_type VARCHAR(8) NOT NULL,
    scope_key CHAR(64) NOT NULL,
    window_started_at DATETIME NOT NULL,
    request_count INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (scope_type,scope_key),
    KEY idx_hwi_rate_window (window_started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
