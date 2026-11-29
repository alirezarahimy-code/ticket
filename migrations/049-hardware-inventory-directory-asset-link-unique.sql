ALTER TABLE inventory_directory_computers
  DROP INDEX ix_inventory_directory_computer_asset,
  ADD UNIQUE KEY uq_inventory_directory_asset_link (linked_asset_id);
