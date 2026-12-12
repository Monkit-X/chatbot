-- ============================================================================
-- Migration 050: Stage 2 Instagram Direct & Plan External Channel Entitlements
-- Idempotent, additive migration (safe on fresh or existing databases).
--
-- Scope:
--   1. Adds external-channel entitlement columns (`max_external_channels`,
--      `allowed_channels`) to `plans` and configures defaults by plan slug:
--        - free:       0  (Website only)
--        - starter:    1  (1 external channel)
--        - pro/growth: -1 (unlimited external channels)
--        - enterprise: -1 (customizable per plan / allowed_channels JSON)
--   2. Adds lookup index for 24-hour messaging window (`window_expires_at`)
--      on `conversations` and lookup index on `channel_webhook_events`.
-- ============================================================================

-- 1A. Add max_external_channels & allowed_channels to plans idempotently
SET @has_plan_ext_ch := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'plans'
      AND COLUMN_NAME = 'max_external_channels'
);
SET @sql_plan_ext := IF(
    @has_plan_ext_ch = 0,
    'ALTER TABLE plans
        ADD COLUMN max_external_channels INT NOT NULL DEFAULT 0 AFTER max_agents,
        ADD COLUMN allowed_channels JSON NULL DEFAULT NULL AFTER max_external_channels',
    'SELECT 1'
);
PREPARE stmt_plan_ext FROM @sql_plan_ext;
EXECUTE stmt_plan_ext;
DEALLOCATE PREPARE stmt_plan_ext;

-- 1B. Backfill default channel tier limits when column was freshly added
SET @sql_plan_seed := IF(
    @has_plan_ext_ch = 0,
    "UPDATE plans SET max_external_channels = CASE
        WHEN LOWER(slug) = 'free' THEN 0
        WHEN LOWER(slug) = 'starter' THEN 1
        WHEN LOWER(slug) IN ('pro', 'growth', 'enterprise') THEN -1
        ELSE 0
     END",
    'SELECT 1'
);
PREPARE stmt_plan_seed FROM @sql_plan_seed;
EXECUTE stmt_plan_seed;
DEALLOCATE PREPARE stmt_plan_seed;

-- 2. Add 24-hour window lookup index on conversations
SET @has_idx_conv_win := (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'conversations'
      AND INDEX_NAME = 'idx_conv_window_exp'
);
SET @sql_idx_conv_win := IF(
    @has_idx_conv_win = 0,
    'ALTER TABLE conversations ADD KEY idx_conv_window_exp (channel, window_expires_at)',
    'SELECT 1'
);
PREPARE stmt_idx_conv_win FROM @sql_idx_conv_win;
EXECUTE stmt_idx_conv_win;
DEALLOCATE PREPARE stmt_idx_conv_win;

-- 3. Add provider event lookup index on channel_webhook_events
SET @has_idx_cwe_ext := (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'channel_webhook_events'
      AND INDEX_NAME = 'idx_cwe_ext_lookup'
);
SET @sql_idx_cwe_ext := IF(
    @has_idx_cwe_ext = 0,
    'ALTER TABLE channel_webhook_events ADD KEY idx_cwe_ext_lookup (channel_type, provider_event_id(100))',
    'SELECT 1'
);
PREPARE stmt_idx_cwe_ext FROM @sql_idx_cwe_ext;
EXECUTE stmt_idx_cwe_ext;
DEALLOCATE PREPARE stmt_idx_cwe_ext;
