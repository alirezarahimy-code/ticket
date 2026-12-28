-- A role or access group that can manage or export Hardware Inventory
-- must also be able to open the workspace and read the records it acts on.
-- This is additive: it preserves all existing grants and never broadens access
-- beyond principals that already have a Hardware Inventory manage/export grant.
INSERT IGNORE INTO role_permissions (role, permission)
SELECT DISTINCT role, 'hardware_inventory.view'
FROM role_permissions
WHERE permission IN ('hardware_inventory.manage', 'hardware_inventory.export');

INSERT IGNORE INTO user_access_group_permissions (group_id, permission_code, assigned_by)
SELECT group_id, 'hardware_inventory.view', MAX(assigned_by)
FROM user_access_group_permissions
WHERE permission_code IN ('hardware_inventory.manage', 'hardware_inventory.export')
GROUP BY group_id;
