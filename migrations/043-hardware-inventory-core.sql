-- Hardware Inventory owns these tables. Existing assets/inventory tables are not altered.
-- Apply only after taking a database backup.
CREATE TABLE IF NOT EXISTS inventory_assets (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  asset_uuid CHAR(36) NOT NULL,
  hostname VARCHAR(190) NOT NULL,
  fqdn VARCHAR(255) NULL,
  domain_name VARCHAR(190) NULL,
  manufacturer VARCHAR(190) NULL,
  model VARCHAR(190) NULL,
  os_name VARCHAR(190) NULL,
  os_version VARCHAR(100) NULL,
  os_architecture VARCHAR(40) NULL,
  system_serial VARCHAR(190) NULL,
  smbios_uuid VARCHAR(100) NULL,
  lifecycle_status VARCHAR(20) NOT NULL DEFAULT 'active',
  first_seen_at DATETIME NOT NULL,
  last_reported_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_inventory_asset_uuid (asset_uuid),
  KEY ix_inventory_asset_hostname (hostname),
  KEY ix_inventory_asset_serial (system_serial),
  KEY ix_inventory_asset_last_reported (last_reported_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS inventory_agents (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  agent_uuid CHAR(36) NOT NULL,
  asset_id BIGINT UNSIGNED NULL,
  label VARCHAR(190) NOT NULL,
  token_hash CHAR(64) NOT NULL,
  token_prefix VARCHAR(12) NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'active',
  platform VARCHAR(40) NOT NULL DEFAULT 'windows',
  agent_version VARCHAR(40) NULL,
  last_seen_at DATETIME NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  revoked_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_inventory_agent_uuid (agent_uuid),
  UNIQUE KEY uq_inventory_agent_token_hash (token_hash),
  KEY ix_inventory_agent_asset (asset_id),
  KEY ix_inventory_agent_status (status),
  CONSTRAINT fk_inventory_agent_asset FOREIGN KEY (asset_id) REFERENCES inventory_assets(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS inventory_asset_identifiers (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  asset_id BIGINT UNSIGNED NOT NULL,
  identifier_type VARCHAR(32) NOT NULL,
  identifier_value VARCHAR(255) NOT NULL,
  identifier_hash CHAR(64) NOT NULL,
  confidence VARCHAR(16) NOT NULL DEFAULT 'strong',
  source VARCHAR(32) NOT NULL DEFAULT 'agent',
  first_seen_at DATETIME NOT NULL,
  last_seen_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_inventory_identifier (identifier_type, identifier_hash),
  KEY ix_inventory_identifier_asset (asset_id),
  CONSTRAINT fk_inventory_identifier_asset FOREIGN KEY (asset_id) REFERENCES inventory_assets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS inventory_scan_runs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  report_uuid CHAR(36) NOT NULL,
  agent_id BIGINT UNSIGNED NOT NULL,
  asset_id BIGINT UNSIGNED NOT NULL,
  schema_version VARCHAR(20) NOT NULL,
  status VARCHAR(20) NOT NULL,
  payload_sha256 CHAR(64) NOT NULL,
  started_at DATETIME NULL,
  completed_at DATETIME NULL,
  received_at DATETIME NOT NULL,
  payload_json LONGTEXT NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_inventory_report_uuid (report_uuid),
  KEY ix_inventory_scan_asset_time (asset_id, received_at),
  KEY ix_inventory_scan_agent_time (agent_id, received_at),
  CONSTRAINT fk_inventory_scan_agent FOREIGN KEY (agent_id) REFERENCES inventory_agents(id),
  CONSTRAINT fk_inventory_scan_asset FOREIGN KEY (asset_id) REFERENCES inventory_assets(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS inventory_components (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  asset_id BIGINT UNSIGNED NOT NULL,
  category VARCHAR(60) NOT NULL,
  component_key VARCHAR(190) NOT NULL,
  component_type VARCHAR(80) NOT NULL,
  payload_json LONGTEXT NOT NULL,
  is_present TINYINT(1) NOT NULL DEFAULT 1,
  first_seen_at DATETIME NOT NULL,
  last_seen_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_inventory_component (asset_id, category, component_key),
  KEY ix_inventory_component_category (asset_id, category, is_present),
  CONSTRAINT fk_inventory_component_asset FOREIGN KEY (asset_id) REFERENCES inventory_assets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS inventory_changes (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  asset_id BIGINT UNSIGNED NOT NULL,
  scan_run_id BIGINT UNSIGNED NOT NULL,
  category VARCHAR(60) NOT NULL,
  component_key VARCHAR(190) NOT NULL,
  change_type VARCHAR(16) NOT NULL,
  before_json LONGTEXT NULL,
  after_json LONGTEXT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY ix_inventory_change_asset_time (asset_id, created_at),
  KEY ix_inventory_change_scan (scan_run_id),
  CONSTRAINT fk_inventory_change_asset FOREIGN KEY (asset_id) REFERENCES inventory_assets(id) ON DELETE CASCADE,
  CONSTRAINT fk_inventory_change_scan FOREIGN KEY (scan_run_id) REFERENCES inventory_scan_runs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS inventory_collection_errors (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  scan_run_id BIGINT UNSIGNED NOT NULL,
  category VARCHAR(60) NOT NULL,
  collector VARCHAR(100) NULL,
  error_code VARCHAR(80) NULL,
  message VARCHAR(1000) NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY ix_inventory_error_scan (scan_run_id),
  CONSTRAINT fk_inventory_error_scan FOREIGN KEY (scan_run_id) REFERENCES inventory_scan_runs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS inventory_directory_links (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  asset_id BIGINT UNSIGNED NOT NULL,
  directory_guid VARCHAR(64) NOT NULL,
  distinguished_name VARCHAR(1000) NULL,
  sam_account_name VARCHAR(190) NULL,
  dns_hostname VARCHAR(255) NULL,
  ou_path VARCHAR(1000) NULL,
  enabled TINYINT(1) NULL,
  operating_system VARCHAR(190) NULL,
  operating_system_version VARCHAR(100) NULL,
  last_logon_at DATETIME NULL,
  sync_status VARCHAR(20) NOT NULL DEFAULT 'current',
  synced_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_inventory_directory_guid (directory_guid),
  KEY ix_inventory_directory_asset (asset_id),
  CONSTRAINT fk_inventory_directory_asset FOREIGN KEY (asset_id) REFERENCES inventory_assets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS inventory_asset_notes (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  asset_id BIGINT UNSIGNED NOT NULL,
  field_key VARCHAR(80) NOT NULL,
  field_value TEXT NULL,
  updated_by INT UNSIGNED NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_inventory_note_field (asset_id, field_key),
  CONSTRAINT fk_inventory_note_asset FOREIGN KEY (asset_id) REFERENCES inventory_assets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
