-- Hardware Inventory: preserve the 76-field legacy equipment profile independently per managed endpoint.
CREATE TABLE IF NOT EXISTS hardware_inventory_profiles (
    agent_id BIGINT UNSIGNED NOT NULL,
    profile_json LONGTEXT NOT NULL,
    updated_by INT UNSIGNED NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (agent_id),
    KEY idx_hwi_profile_updated (updated_at),
    CONSTRAINT fk_hwi_profile_agent FOREIGN KEY (agent_id) REFERENCES hardware_inventory_agents(id) ON DELETE CASCADE,
    CONSTRAINT fk_hwi_profile_user FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
