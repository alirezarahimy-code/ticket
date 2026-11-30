-- Split Hardware Inventory access from the legacy Assets permission family.
-- Existing grants are copied once so users retain their current effective access;
-- administrators can then manage the three Inventory capabilities independently.
-- Manage/export grants also receive view, including access-group-only grants.
INSERT IGNORE INTO role_permissions (role, permission)
SELECT DISTINCT role, 'hardware_inventory.view'
FROM role_permissions
WHERE permission IN ('assets.view','asset.edit','asset.extract');

INSERT IGNORE INTO user_access_group_permissions (group_id, permission_code, assigned_by)
SELECT DISTINCT group_id, 'hardware_inventory.view', assigned_by
FROM user_access_group_permissions
WHERE permission_code IN ('assets.view','asset.edit','asset.extract');

INSERT IGNORE INTO role_permissions (role, permission)
SELECT role,
       CASE permission
           WHEN 'assets.view' THEN 'hardware_inventory.view'
           WHEN 'asset.edit' THEN 'hardware_inventory.manage'
           WHEN 'asset.extract' THEN 'hardware_inventory.export'
       END
FROM role_permissions
WHERE permission IN ('assets.view','asset.edit','asset.extract');

INSERT IGNORE INTO user_access_group_permissions (group_id, permission_code, assigned_by)
SELECT group_id,
       CASE permission_code
           WHEN 'assets.view' THEN 'hardware_inventory.view'
           WHEN 'asset.edit' THEN 'hardware_inventory.manage'
           WHEN 'asset.extract' THEN 'hardware_inventory.export'
       END,
       assigned_by
FROM user_access_group_permissions
WHERE permission_code IN ('assets.view','asset.edit','asset.extract');
