-- Hardware Inventory: printable hand-over forms (فرم تحویل دستگاه).
--
-- The form is printed, signed on paper and kept in the physical file. The row here is
-- the searchable/provable copy: who took the device, with which details at that moment,
-- and who printed it. Recipient data is snapshotted, so later edits to the profile do
-- not rewrite history.
CREATE TABLE IF NOT EXISTS hardware_inventory_handovers (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    agent_id BIGINT UNSIGNED NOT NULL,
    form_number VARCHAR(40) NOT NULL,
    hostname VARCHAR(190) NOT NULL,
    asset_tag VARCHAR(100) NULL,
    recipient_name VARCHAR(190) NOT NULL,
    recipient_unit VARCHAR(190) NULL,
    recipient_personnel_number VARCHAR(100) NULL,
    recipient_phone VARCHAR(80) NULL,
    delivered_by VARCHAR(190) NULL,
    device_json MEDIUMTEXT NOT NULL,
    notes TEXT NULL,
    printed_by INT UNSIGNED NULL,
    printed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    signed_at DATE NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_hwi_handover_form (form_number),
    KEY idx_hwi_handover_agent (agent_id, printed_at),
    KEY idx_hwi_handover_date (printed_at),
    CONSTRAINT fk_hwi_handover_agent FOREIGN KEY (agent_id) REFERENCES hardware_inventory_agents(id) ON DELETE CASCADE,
    CONSTRAINT fk_hwi_handover_user FOREIGN KEY (printed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
