ALTER TABLE inventory_directory_computers
  ADD COLUMN last_sync_uuid CHAR(36) NULL,
  ADD KEY ix_inventory_directory_last_sync (last_sync_uuid);

ALTER TABLE inventory_directory_sync_runs
  ADD COLUMN sync_uuid CHAR(36) NULL,
  ADD COLUMN agent_id BIGINT UNSIGNED NULL,
  ADD COLUMN payload_sha256 CHAR(64) NULL,
  ADD KEY ix_inventory_directory_sync_uuid (sync_uuid),
  ADD KEY ix_inventory_directory_agent (agent_id),
  ADD CONSTRAINT fk_inventory_directory_run_agent FOREIGN KEY (agent_id) REFERENCES inventory_agents(id) ON DELETE SET NULL;
