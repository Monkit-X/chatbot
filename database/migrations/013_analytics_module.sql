-- Migration 013: Analytics Module (Permissions & Performance Indexes)

INSERT IGNORE INTO permissions (permission_key, description)
VALUES ('analytics.export', 'Export analytics reports to CSV');

-- Grant analytics.export to Owner, Admin, Manager, Viewer
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
CROSS JOIN permissions p
WHERE r.name IN ('Owner', 'Admin', 'Manager', 'Viewer')
  AND p.permission_key = 'analytics.export';

-- Add composite indexes for time-series analytics aggregation if not exist
SET @dbname = DATABASE();

-- Index on conversations (bot_id, created_at, status)
SET @tablename = "conversations";
SET @indexname = "idx_conv_bot_created_status";
SET @preparedStatement = (SELECT IF(
  (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE table_schema = @dbname
      AND table_name = @tablename
      AND index_name = @indexname
  ) > 0,
  "SELECT 1",
  CONCAT("CREATE INDEX ", @indexname, " ON ", @tablename, " (bot_id, created_at, status)")
));
PREPARE stmt FROM @preparedStatement;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Index on messages (conversation_id, role, created_at)
SET @tablename = "messages";
SET @indexname = "idx_msg_conv_role_created";
SET @preparedStatement = (SELECT IF(
  (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE table_schema = @dbname
      AND table_name = @tablename
      AND index_name = @indexname
  ) > 0,
  "SELECT 1",
  CONCAT("CREATE INDEX ", @indexname, " ON ", @tablename, " (conversation_id, role, created_at)")
));
PREPARE stmt FROM @preparedStatement;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Index on leads (bot_id, created_at, status)
SET @tablename = "leads";
SET @indexname = "idx_leads_bot_created_status";
SET @preparedStatement = (SELECT IF(
  (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE table_schema = @dbname
      AND table_name = @tablename
      AND index_name = @indexname
  ) > 0,
  "SELECT 1",
  CONCAT("CREATE INDEX ", @indexname, " ON ", @tablename, " (bot_id, created_at, status)")
));
PREPARE stmt FROM @preparedStatement;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Index on contacts (organization_id, created_at)
SET @tablename = "contacts";
SET @indexname = "idx_contacts_org_created";
SET @preparedStatement = (SELECT IF(
  (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE table_schema = @dbname
      AND table_name = @tablename
      AND index_name = @indexname
  ) > 0,
  "SELECT 1",
  CONCAT("CREATE INDEX ", @indexname, " ON ", @tablename, " (organization_id, created_at)")
));
PREPARE stmt FROM @preparedStatement;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Index on usage_logs (bot_id, created_at)
SET @tablename = "usage_logs";
SET @indexname = "idx_usage_bot_created";
SET @preparedStatement = (SELECT IF(
  (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE table_schema = @dbname
      AND table_name = @tablename
      AND index_name = @indexname
  ) > 0,
  "SELECT 1",
  CONCAT("CREATE INDEX ", @indexname, " ON ", @tablename, " (bot_id, created_at)")
));
PREPARE stmt FROM @preparedStatement;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
