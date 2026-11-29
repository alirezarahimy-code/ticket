-- Bind each AD-capable agent to an administrator-approved domain and Search Base.
-- This prevents an agent payload from widening the stale-marking scope.
ALTER TABLE inventory_agents
  ADD COLUMN directory_domain VARCHAR(190) NULL AFTER can_directory_sync,
  ADD COLUMN directory_search_base_dn VARCHAR(1000) NULL AFTER directory_domain;
