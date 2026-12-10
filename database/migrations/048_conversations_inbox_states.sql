-- ============================================================================
-- Migration 048: Conversations Inbox Read/Unread & Safe Soft-Delete States
-- Idempotent migration (safe on fresh or existing databases).
-- Preserves all historical conversations, contacts, leads, and messages.
-- ============================================================================

SET @has_is_read := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'conversations' AND COLUMN_NAME = 'is_read'
);
SET @sql_conv_inbox := IF(
    @has_is_read = 0,
    'ALTER TABLE conversations ADD COLUMN is_read TINYINT(1) NOT NULL DEFAULT 1 AFTER status, ADD COLUMN deleted_at TIMESTAMP NULL DEFAULT NULL AFTER summary_updated_at, ADD COLUMN deleted_by BIGINT UNSIGNED NULL DEFAULT NULL AFTER deleted_at, ADD KEY idx_conversations_deleted_at (deleted_at), ADD KEY idx_conversations_is_read (is_read)',
    'SELECT 1'
);
PREPARE stmt_conv_inbox FROM @sql_conv_inbox;
EXECUTE stmt_conv_inbox;
DEALLOCATE PREPARE stmt_conv_inbox;
