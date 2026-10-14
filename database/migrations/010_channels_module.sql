-- Migration: 010_channels_module.sql
-- Description: Add widget_settings column to bots and seed channel permissions

-- 1. Add widget_settings JSON column to bots table if not present
SET @dbname = DATABASE();
SET @tablename = 'bots';
SET @columnname = 'widget_settings';
SET @preparedStatement = (SELECT IF(
  (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE
      TABLE_SCHEMA = @dbname
      AND TABLE_NAME = @tablename
      AND COLUMN_NAME = @columnname
  ) > 0,
  'SELECT 1',
  'ALTER TABLE bots ADD COLUMN widget_settings JSON NULL AFTER welcome_message'
));
PREPARE alterIfNotExists FROM @preparedStatement;
EXECUTE alterIfNotExists;
DEALLOCATE PREPARE alterIfNotExists;

-- 2. Seed Channels permissions
INSERT IGNORE INTO permissions (permission_key, description)
VALUES
    ('channels.view', 'View communication channels'),
    ('channels.manage', 'Manage communication channels and widget settings');

-- 3. Assign permissions to roles
-- Owner gets all permissions
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
CROSS JOIN permissions p
WHERE r.name = 'Owner'
  AND p.permission_key IN ('channels.view', 'channels.manage');

-- Admin gets channels.view and channels.manage
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
CROSS JOIN permissions p
WHERE r.name = 'Admin'
  AND p.permission_key IN ('channels.view', 'channels.manage');

-- Manager gets channels.view and channels.manage
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
CROSS JOIN permissions p
WHERE r.name = 'Manager'
  AND p.permission_key IN ('channels.view', 'channels.manage');

-- Agent gets channels.view
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
CROSS JOIN permissions p
WHERE r.name = 'Agent'
  AND p.permission_key = 'channels.view';

-- Viewer gets channels.view
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
CROSS JOIN permissions p
WHERE r.name = 'Viewer'
  AND p.permission_key = 'channels.view';
