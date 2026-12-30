-- Hardware Inventory: bind directory-capable Agents to an approved domain/Search Base.
-- Compatibility: prefer the current hardware_inventory_agents table; fall back to
-- inventory_agents only for installations that still use the legacy Agent schema.
-- The dynamic statements are idempotent on MySQL 5.7 and MariaDB and do not create
-- a legacy table when neither Agent table exists.
SET @hwi050_agent_table = CASE
  WHEN EXISTS (
    SELECT 1 FROM information_schema.tables
    WHERE table_schema = DATABASE() AND table_name = 'hardware_inventory_agents'
  ) THEN 'hardware_inventory_agents'
  WHEN EXISTS (
    SELECT 1 FROM information_schema.tables
    WHERE table_schema = DATABASE() AND table_name = 'inventory_agents'
  ) THEN 'inventory_agents'
  ELSE NULL
END;

SET @hwi050_add_domain_sql = CASE
  WHEN @hwi050_agent_table IS NULL THEN 'SET @hwi050_noop = 1'
  WHEN EXISTS (
    SELECT 1 FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = @hwi050_agent_table
      AND column_name = 'directory_domain'
  ) THEN 'SET @hwi050_noop = 1'
  ELSE CONCAT('ALTER TABLE `', @hwi050_agent_table, '` ADD COLUMN directory_domain VARCHAR(190) NULL')
END;
PREPARE hwi050_add_domain_stmt FROM @hwi050_add_domain_sql;
EXECUTE hwi050_add_domain_stmt;
DEALLOCATE PREPARE hwi050_add_domain_stmt;

SET @hwi050_add_search_base_sql = CASE
  WHEN @hwi050_agent_table IS NULL THEN 'SET @hwi050_noop = 1'
  WHEN EXISTS (
    SELECT 1 FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = @hwi050_agent_table
      AND column_name = 'directory_search_base_dn'
  ) THEN 'SET @hwi050_noop = 1'
  ELSE CONCAT('ALTER TABLE `', @hwi050_agent_table, '` ADD COLUMN directory_search_base_dn VARCHAR(1000) NULL')
END;
PREPARE hwi050_add_search_base_stmt FROM @hwi050_add_search_base_sql;
EXECUTE hwi050_add_search_base_stmt;
DEALLOCATE PREPARE hwi050_add_search_base_stmt;
