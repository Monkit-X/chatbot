-- ============================================================================
-- Migration 049: Stage 1 Shared Multi-Channel Integration Foundation
-- Idempotent, additive migration (safe on fresh or existing databases).
--
-- Scope:
--   1. Generalizes channel_integrations for multi-channel, multi-bot,
--      external_account_id lookup, OAuth token lifecycle, and health metadata.
--   2. Generalizes conversations & messages with channel_integration_id,
--      external_thread_id, external_message_id, delivery tracking, and metadata.
--   3. Creates channel_webhook_events (tenant-scoped idempotency ledger).
--   4. Creates channel_oauth_states (single-use expiring CSRF/PKCE OAuth states).
--   5. Creates channel_jobs (durable MySQL queue fallback & retry/DLQ tracking).
--
-- Safety:
--   - Preserves all existing website, whatsapp, telegram, and Qdrant records.
--   - Replaces ENUMs on channel columns with VARCHAR(32) cleanly.
-- ============================================================================

-- 1A. Convert channel_integrations.channel_type from ENUM to VARCHAR(32) if still ENUM
SET @ci_col_type := (
    SELECT DATA_TYPE
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'channel_integrations'
      AND COLUMN_NAME = 'channel_type'
    LIMIT 1
);
SET @sql_ci_type := IF(
    @ci_col_type = 'enum',
    'ALTER TABLE channel_integrations MODIFY COLUMN channel_type VARCHAR(32) NOT NULL',
    'SELECT 1'
);
PREPARE stmt_ci_type FROM @sql_ci_type;
EXECUTE stmt_ci_type;
DEALLOCATE PREPARE stmt_ci_type;

-- 1B. Convert channel_integrations.status from ENUM to VARCHAR(32) if still ENUM
SET @ci_status_type := (
    SELECT DATA_TYPE
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'channel_integrations'
      AND COLUMN_NAME = 'status'
    LIMIT 1
);
SET @sql_ci_status := IF(
    @ci_status_type = 'enum',
    "ALTER TABLE channel_integrations MODIFY COLUMN status VARCHAR(32) NOT NULL DEFAULT 'active'",
    'SELECT 1'
);
PREPARE stmt_ci_status FROM @sql_ci_status;
EXECUTE stmt_ci_status;
DEALLOCATE PREPARE stmt_ci_status;

-- 1C. Add external_account_id and lifecycle/health columns to channel_integrations
SET @has_ci_ext_acct := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'channel_integrations'
      AND COLUMN_NAME = 'external_account_id'
);
SET @sql_ci_cols := IF(
    @has_ci_ext_acct = 0,
    "ALTER TABLE channel_integrations
        ADD COLUMN external_account_id VARCHAR(255) NULL DEFAULT NULL AFTER channel_type,
        ADD COLUMN external_account_name VARCHAR(255) NULL DEFAULT NULL AFTER external_account_id,
        ADD COLUMN auth_type VARCHAR(32) NOT NULL DEFAULT 'token' AFTER status,
        ADD COLUMN config JSON NULL DEFAULT NULL AFTER webhook_secret,
        ADD COLUMN scopes JSON NULL DEFAULT NULL AFTER config,
        ADD COLUMN token_expires_at DATETIME NULL DEFAULT NULL AFTER scopes,
        ADD COLUMN refresh_after_at DATETIME NULL DEFAULT NULL AFTER token_expires_at,
        ADD COLUMN health_status VARCHAR(32) NOT NULL DEFAULT 'healthy' AFTER refresh_after_at,
        ADD COLUMN last_error VARCHAR(1000) NULL DEFAULT NULL AFTER health_status,
        ADD COLUMN last_health_check_at DATETIME NULL DEFAULT NULL AFTER last_error,
        ADD COLUMN last_event_at DATETIME NULL DEFAULT NULL AFTER last_health_check_at",
    'SELECT 1'
);
PREPARE stmt_ci_cols FROM @sql_ci_cols;
EXECUTE stmt_ci_cols;
DEALLOCATE PREPARE stmt_ci_cols;

-- 1D. Backfill external_account_id for existing WhatsApp rows safely (no-op if already set)
UPDATE channel_integrations
SET external_account_id = NULLIF(TRIM(JSON_UNQUOTE(JSON_EXTRACT(credentials, '$.phone_number_id'))), '')
WHERE channel_type = 'whatsapp'
  AND external_account_id IS NULL
  AND JSON_EXTRACT(credentials, '$.phone_number_id') IS NOT NULL;

-- 1E. Add multi-bot unique constraint uq_ci_org_bot_channel BEFORE dropping idx_org_channel
SET @has_uq_ci_org_bot := (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'channel_integrations'
      AND INDEX_NAME = 'uq_ci_org_bot_channel'
);
SET @sql_uq_ci_org_bot := IF(
    @has_uq_ci_org_bot = 0,
    'ALTER TABLE channel_integrations ADD UNIQUE KEY uq_ci_org_bot_channel (organization_id, bot_id, channel_type)',
    'SELECT 1'
);
PREPARE stmt_uq_ci_org_bot FROM @sql_uq_ci_org_bot;
EXECUTE stmt_uq_ci_org_bot;
DEALLOCATE PREPARE stmt_uq_ci_org_bot;

-- 1F. Drop restrictive idx_org_channel (1 bot per org per channel) if still present
SET @has_idx_org_channel := (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'channel_integrations'
      AND INDEX_NAME = 'idx_org_channel'
);
SET @sql_drop_idx_org_channel := IF(
    @has_idx_org_channel > 0,
    'ALTER TABLE channel_integrations DROP INDEX idx_org_channel',
    'SELECT 1'
);
PREPARE stmt_drop_idx_org_channel FROM @sql_drop_idx_org_channel;
EXECUTE stmt_drop_idx_org_channel;
DEALLOCATE PREPARE stmt_drop_idx_org_channel;

-- 1G. Add non-unique external_account_id lookup & refresh indexes
SET @has_idx_ci_ext := (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'channel_integrations'
      AND INDEX_NAME = 'idx_ci_ext_lookup'
);
SET @sql_idx_ci_ext := IF(
    @has_idx_ci_ext = 0,
    'ALTER TABLE channel_integrations
        ADD KEY idx_ci_ext_lookup (channel_type, external_account_id(100), status),
        ADD KEY idx_ci_token_refresh (status, refresh_after_at, token_expires_at),
        ADD KEY idx_ci_org_channel_status (organization_id, channel_type, status)',
    'SELECT 1'
);
PREPARE stmt_idx_ci_ext FROM @sql_idx_ci_ext;
EXECUTE stmt_idx_ci_ext;
DEALLOCATE PREPARE stmt_idx_ci_ext;

-- 2A. Convert conversations.channel from ENUM to VARCHAR(32) if still ENUM
SET @conv_ch_type := (
    SELECT DATA_TYPE
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'conversations'
      AND COLUMN_NAME = 'channel'
    LIMIT 1
);
SET @sql_conv_ch := IF(
    @conv_ch_type = 'enum',
    "ALTER TABLE conversations MODIFY COLUMN channel VARCHAR(32) NOT NULL DEFAULT 'website'",
    'SELECT 1'
);
PREPARE stmt_conv_ch FROM @sql_conv_ch;
EXECUTE stmt_conv_ch;
DEALLOCATE PREPARE stmt_conv_ch;

-- 2B. Add omnichannel/threading columns to conversations
SET @has_conv_ci_id := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'conversations'
      AND COLUMN_NAME = 'channel_integration_id'
);
SET @sql_conv_cols := IF(
    @has_conv_ci_id = 0,
    'ALTER TABLE conversations
        ADD COLUMN channel_integration_id BIGINT UNSIGNED NULL DEFAULT NULL AFTER channel,
        ADD COLUMN external_thread_id VARCHAR(255) NULL DEFAULT NULL AFTER external_chat_id,
        ADD COLUMN subject VARCHAR(500) NULL DEFAULT NULL AFTER title,
        ADD COLUMN window_expires_at DATETIME NULL DEFAULT NULL AFTER deleted_by,
        ADD COLUMN channel_metadata JSON NULL DEFAULT NULL AFTER window_expires_at,
        ADD KEY idx_conv_channel_int (channel_integration_id),
        ADD KEY idx_conv_ext_thread (bot_id, channel, external_chat_id(100), external_thread_id(100))',
    'SELECT 1'
);
PREPARE stmt_conv_cols FROM @sql_conv_cols;
EXECUTE stmt_conv_cols;
DEALLOCATE PREPARE stmt_conv_cols;

-- 3. Extend messages with external_message_id, delivery tracking, and metadata
SET @has_msg_ext_id := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'messages'
      AND COLUMN_NAME = 'external_message_id'
);
SET @sql_msg_cols := IF(
    @has_msg_ext_id = 0,
    "ALTER TABLE messages
        ADD COLUMN external_message_id VARCHAR(255) NULL DEFAULT NULL AFTER content,
        ADD COLUMN delivery_status VARCHAR(32) NOT NULL DEFAULT 'sent' AFTER external_message_id,
        ADD COLUMN delivery_error VARCHAR(500) NULL DEFAULT NULL AFTER delivery_status,
        ADD COLUMN metadata JSON NULL DEFAULT NULL AFTER feedback_note,
        ADD KEY idx_msg_conv_ext (conversation_id, external_message_id(100)),
        ADD KEY idx_msg_delivery_status (delivery_status)",
    'SELECT 1'
);
PREPARE stmt_msg_cols FROM @sql_msg_cols;
EXECUTE stmt_msg_cols;
DEALLOCATE PREPARE stmt_msg_cols;

-- 4. Tenant-scoped webhook event idempotency ledger
CREATE TABLE IF NOT EXISTS channel_webhook_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    organization_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    channel_integration_id BIGINT UNSIGNED NULL DEFAULT NULL,
    channel_type VARCHAR(32) NOT NULL,
    provider_event_id VARCHAR(255) NOT NULL,
    event_type VARCHAR(100) NOT NULL DEFAULT 'message',
    payload_hash CHAR(64) NOT NULL,
    status VARCHAR(32) NOT NULL DEFAULT 'received',
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    error_message VARCHAR(1000) NULL DEFAULT NULL,
    received_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    processed_at DATETIME NULL DEFAULT NULL,
    UNIQUE KEY uq_cwe_org_channel_event (organization_id, channel_type, provider_event_id),
    KEY idx_cwe_status_received (status, received_at),
    KEY idx_cwe_integration (channel_integration_id),
    KEY idx_cwe_channel_type (channel_type, received_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Single-use, expiring OAuth CSRF/PKCE state store
CREATE TABLE IF NOT EXISTS channel_oauth_states (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    state_token_hash CHAR(64) NOT NULL,
    organization_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    bot_id BIGINT UNSIGNED NOT NULL,
    channel_type VARCHAR(32) NOT NULL,
    code_verifier_enc TEXT NULL DEFAULT NULL,
    redirect_uri VARCHAR(500) NULL DEFAULT NULL,
    metadata JSON NULL DEFAULT NULL,
    expires_at DATETIME NOT NULL,
    consumed_at DATETIME NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_cos_state_hash (state_token_hash),
    KEY idx_cos_org_expires (organization_id, expires_at),
    KEY idx_cos_cleanup (expires_at, consumed_at),
    CONSTRAINT fk_cos_org FOREIGN KEY (organization_id) REFERENCES organizations (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Durable MySQL fallback & retry/dead-letter queue for async channel jobs
CREATE TABLE IF NOT EXISTS channel_jobs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    job_uuid CHAR(36) NOT NULL,
    dedup_key VARCHAR(255) NOT NULL,
    organization_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    channel_integration_id BIGINT UNSIGNED NULL DEFAULT NULL,
    webhook_event_id BIGINT UNSIGNED NULL DEFAULT NULL,
    channel_type VARCHAR(32) NOT NULL,
    job_type VARCHAR(64) NOT NULL DEFAULT 'inbound_message',
    payload JSON NOT NULL,
    status VARCHAR(32) NOT NULL DEFAULT 'pending',
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    max_attempts INT UNSIGNED NOT NULL DEFAULT 3,
    available_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    locked_at DATETIME NULL DEFAULT NULL,
    locked_by VARCHAR(64) NULL DEFAULT NULL,
    completed_at DATETIME NULL DEFAULT NULL,
    error_message VARCHAR(1000) NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_cj_uuid (job_uuid),
    UNIQUE KEY uq_cj_dedup (dedup_key),
    KEY idx_cj_poll (status, available_at, locked_at),
    KEY idx_cj_org_status (organization_id, status),
    KEY idx_cj_webhook_event (webhook_event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
