-- Hardware Inventory: dedicated search index.
--
-- Before this migration the computer list searched MATCH(payload_json), so every
-- JSON document key ("Name", "Size", "Caption", …) matched a search and the
-- FULLTEXT index covered megabytes of payload per row. The searchable values are
-- now extracted into search_text while the document is stored, and only that
-- column is indexed.
--
-- Existing rows are backfilled by:
--   php tools/maintain-hardware-inventory.php --backfill-search --execute
-- (bounded batches, safe to run repeatedly).

SET @db := DATABASE();

SET @has_column := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'hardware_inventory_snapshots' AND COLUMN_NAME = 'search_text'
);
SET @sql := IF(@has_column = 0,
    'ALTER TABLE hardware_inventory_snapshots ADD COLUMN search_text MEDIUMTEXT NULL AFTER payload_json',
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_search := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'hardware_inventory_snapshots' AND INDEX_NAME = 'ft_hwi_snapshot_search'
);
SET @sql := IF(@has_search = 0,
    'ALTER TABLE hardware_inventory_snapshots ADD FULLTEXT KEY ft_hwi_snapshot_search (search_text)',
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Drop the payload-wide index; searching it produced false matches and dominated
-- insert cost. Guarded because a fresh schema.sql install never creates it.
SET @has_payload := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'hardware_inventory_snapshots' AND INDEX_NAME = 'ft_hwi_snapshot_payload'
);
SET @sql := IF(@has_payload = 1,
    'ALTER TABLE hardware_inventory_snapshots DROP INDEX ft_hwi_snapshot_payload',
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
