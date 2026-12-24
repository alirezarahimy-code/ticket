-- Hardware Inventory: schema only for switch metadata and MAC-to-port links.
-- Match the R6 runtime definitions without modifying existing tables.
CREATE TABLE IF NOT EXISTS hardware_inventory_switch_links (
    mac VARCHAR(12) NOT NULL,
    ip VARCHAR(45) NOT NULL DEFAULT '',
    switch_name VARCHAR(255) NOT NULL DEFAULT '',
    switch_ip VARCHAR(45) NOT NULL DEFAULT '',
    switch_port VARCHAR(255) NOT NULL DEFAULT '',
    switch_port_desc VARCHAR(255) NOT NULL DEFAULT '',
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (mac),
    KEY idx_hwi_switch_links_switch (switch_ip)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hardware_inventory_switches (
    switch_ip VARCHAR(45) NOT NULL,
    community VARCHAR(128) NOT NULL DEFAULT '',
    version TINYINT UNSIGNED NOT NULL DEFAULT 1,
    system_name VARCHAR(255) NOT NULL DEFAULT '',
    system_description VARCHAR(512) NOT NULL DEFAULT '',
    last_seen_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (switch_ip)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
