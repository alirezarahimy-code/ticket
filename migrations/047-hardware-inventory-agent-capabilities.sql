ALTER TABLE inventory_agents
  ADD COLUMN can_directory_sync TINYINT(1) NOT NULL DEFAULT 0 AFTER platform,
  ADD KEY ix_inventory_agent_directory_sync (can_directory_sync, status);
