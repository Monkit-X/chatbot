-- ============================================================================
-- Migration 047: Qwen3 Token Optimization & Persistent Conversation Summaries
-- Idempotent migration (safe on fresh or existing databases).
-- 1. Stores rolling conversation summaries in MySQL (persistent source of truth).
-- 2. Extends usage_logs with nullable component-level token attribution,
--    cache hit telemetry, and estimated token savings (preserving legacy rows).
-- ============================================================================

SET @has_conv_summary := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'conversations' AND COLUMN_NAME = 'context_summary'
);
SET @sql_conv := IF(
    @has_conv_summary = 0,
    'ALTER TABLE conversations ADD COLUMN context_summary TEXT NULL DEFAULT NULL AFTER negative_feedback_count, ADD COLUMN summarized_until_message_id BIGINT UNSIGNED NULL DEFAULT NULL AFTER context_summary, ADD COLUMN summary_updated_at TIMESTAMP NULL DEFAULT NULL AFTER summarized_until_message_id',
    'SELECT 1'
);
PREPARE stmt_conv FROM @sql_conv;
EXECUTE stmt_conv;
DEALLOCATE PREPARE stmt_conv;

SET @has_usage_sys := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usage_logs' AND COLUMN_NAME = 'system_tokens'
);
SET @sql_usage := IF(
    @has_usage_sys = 0,
    'ALTER TABLE usage_logs ADD COLUMN system_tokens INT NULL DEFAULT NULL AFTER tokens_estimated, ADD COLUMN history_tokens INT NULL DEFAULT NULL AFTER system_tokens, ADD COLUMN summary_tokens INT NULL DEFAULT NULL AFTER history_tokens, ADD COLUMN rag_tokens INT NULL DEFAULT NULL AFTER summary_tokens, ADD COLUMN user_tokens INT NULL DEFAULT NULL AFTER rag_tokens, ADD COLUMN cache_hit TINYINT(1) NOT NULL DEFAULT 0 AFTER user_tokens, ADD COLUMN cache_layer VARCHAR(32) NULL DEFAULT NULL AFTER cache_hit, ADD COLUMN estimated_tokens_saved INT NOT NULL DEFAULT 0 AFTER cache_layer, ADD COLUMN component_tokens_estimated TINYINT(1) NOT NULL DEFAULT 1 AFTER estimated_tokens_saved',
    'SELECT 1'
);
PREPARE stmt_usage FROM @sql_usage;
EXECUTE stmt_usage;
DEALLOCATE PREPARE stmt_usage;
