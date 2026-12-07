-- ============================================================================
-- Migration 046: Centralized AI Usage & Cost Telemetry Schema
-- Extends usage_logs with request attribution, model type, status, error
-- categories, token estimation flags, cost attribution, and query indexes.
-- ============================================================================

ALTER TABLE usage_logs
    ADD COLUMN request_id VARCHAR(64) NULL DEFAULT NULL AFTER id,
    ADD COLUMN organization_id BIGINT UNSIGNED NULL DEFAULT NULL AFTER request_id,
    ADD COLUMN user_id BIGINT UNSIGNED NULL DEFAULT NULL AFTER organization_id,
    ADD COLUMN provider VARCHAR(50) NOT NULL DEFAULT 'ollama' AFTER conversation_id,
    ADD COLUMN model_type ENUM('chat', 'embedding') NOT NULL DEFAULT 'chat' AFTER model,
    ADD COLUMN request_source VARCHAR(64) NOT NULL DEFAULT 'api' AFTER model_type,
    ADD COLUMN total_tokens INT NOT NULL DEFAULT 0 AFTER completion_tokens,
    ADD COLUMN tokens_estimated TINYINT(1) NOT NULL DEFAULT 0 AFTER total_tokens,
    ADD COLUMN status ENUM('success', 'failed') NOT NULL DEFAULT 'success' AFTER response_time_ms,
    ADD COLUMN error_category VARCHAR(64) NULL DEFAULT NULL AFTER status,
    ADD COLUMN cost_usd DECIMAL(12, 6) NULL DEFAULT NULL AFTER error_category,
    ADD COLUMN cost_type ENUM('not_configured', 'estimated_infra', 'actual_billed') NOT NULL DEFAULT 'not_configured' AFTER cost_usd,
    ADD UNIQUE KEY uniq_usage_request_id (request_id),
    ADD KEY idx_usage_created_status (created_at, status),
    ADD KEY idx_usage_org_created (organization_id, created_at),
    ADD KEY idx_usage_model_type (model, model_type, created_at);
