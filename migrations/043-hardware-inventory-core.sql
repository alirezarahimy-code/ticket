-- Hardware Inventory مستقل؛ مالک داده: ماژول hardware-inventory
-- فقط جداول جدید؛ هیچ تغییری در assets یا tickets انجام نمی‌شود.
CREATE TABLE IF NOT EXISTS hardware_inventory_agents (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, agent_uuid CHAR(36) NOT NULL,
 asset_tag VARCHAR(100) NULL, hostname VARCHAR(190) NULL, machine_guid VARCHAR(100) NULL,
 token_hash CHAR(64) NOT NULL, token_label VARCHAR(120) NOT NULL DEFAULT 'agent',
 is_enabled TINYINT(1) NOT NULL DEFAULT 1, last_seen_at DATETIME NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY (id), UNIQUE KEY uq_hwi_agent_uuid (agent_uuid),
 KEY idx_hwi_agent_enabled_seen (is_enabled,last_seen_at), KEY idx_hwi_agent_hostname (hostname), KEY idx_hwi_agent_asset_tag (asset_tag)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS hardware_inventory_snapshots (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, agent_id BIGINT UNSIGNED NOT NULL,
 captured_at DATETIME NOT NULL, received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 payload_sha256 CHAR(64) NOT NULL, payload_json MEDIUMTEXT NOT NULL,
 PRIMARY KEY (id), UNIQUE KEY uq_hwi_snapshot_dedupe (agent_id,payload_sha256),
 KEY idx_hwi_snapshot_agent_time (agent_id,captured_at),
 FULLTEXT KEY ft_hwi_snapshot_payload (payload_json),
 CONSTRAINT fk_hwi_snapshot_agent FOREIGN KEY (agent_id) REFERENCES hardware_inventory_agents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS hardware_inventory_events (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, agent_id BIGINT UNSIGNED NOT NULL,
 event_uuid CHAR(36) NOT NULL, event_type VARCHAR(80) NOT NULL,
 occurred_at DATETIME NOT NULL, received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 payload_json TEXT NOT NULL, PRIMARY KEY (id), UNIQUE KEY uq_hwi_event_uuid (event_uuid),
 KEY idx_hwi_event_agent_time (agent_id,occurred_at),
 CONSTRAINT fk_hwi_event_agent FOREIGN KEY (agent_id) REFERENCES hardware_inventory_agents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS hardware_inventory_nonces (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, agent_id BIGINT UNSIGNED NOT NULL,
 nonce CHAR(36) NOT NULL, seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (id), UNIQUE KEY uq_hwi_nonce_agent (agent_id,nonce), KEY idx_hwi_nonce_seen (seen_at),
 CONSTRAINT fk_hwi_nonce_agent FOREIGN KEY (agent_id) REFERENCES hardware_inventory_agents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
