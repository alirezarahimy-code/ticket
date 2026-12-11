-- Hardware Inventory: drop the legacy FULLTEXT index on payload_json.
--
-- Migration 043 created FULLTEXT(payload_json) so the computer list could MATCH the
-- whole document. Migration 049 moved search to the dedicated `search_text` column and
-- created ft_hwi_snapshot_search; the old index is now dead weight (it indexes megabytes
-- of JSON per row and doubles the write cost of every snapshot).
--
-- Idempotent: it only drops the index when it still exists.

SET @db := DATABASE();

SET @has_index := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = @db
      AND TABLE_NAME = 'hardware_inventory_snapshots'
      AND INDEX_NAME = 'ft_hwi_snapshot_payload'
);

SET @sql := IF(@has_index > 0,
    'ALTER TABLE hardware_inventory_snapshots DROP INDEX ft_hwi_snapshot_payload',
    'DO 0');

PREPARE hwi_stmt FROM @sql;
EXECUTE hwi_stmt;
DEALLOCATE PREPARE hwi_stmt;
