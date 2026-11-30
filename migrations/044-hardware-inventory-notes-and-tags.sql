-- Hardware Inventory: operator-managed tags and append-only notes.
CREATE TABLE IF NOT EXISTS hardware_inventory_notes (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 agent_id BIGINT UNSIGNED NOT NULL,
 category VARCHAR(80) NOT NULL DEFAULT 'general',
 note TEXT NOT NULL,
 created_by INT UNSIGNED NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 KEY idx_hwi_notes_agent_time (agent_id,created_at),
 FULLTEXT KEY ft_hwi_notes_note (note),
 CONSTRAINT fk_hwi_note_agent FOREIGN KEY (agent_id) REFERENCES hardware_inventory_agents(id) ON DELETE CASCADE,
 CONSTRAINT fk_hwi_note_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hardware_inventory_tags (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 agent_id BIGINT UNSIGNED NOT NULL,
 tag VARCHAR(100) NOT NULL,
 created_by INT UNSIGNED NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 UNIQUE KEY uq_hwi_agent_tag (agent_id,tag),
 FULLTEXT KEY ft_hwi_tags_tag (tag),
 CONSTRAINT fk_hwi_tag_agent FOREIGN KEY (agent_id) REFERENCES hardware_inventory_agents(id) ON DELETE CASCADE,
 CONSTRAINT fk_hwi_tag_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
