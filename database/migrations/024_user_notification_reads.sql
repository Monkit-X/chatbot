-- ==============================================================================
-- Migration: 024_user_notification_reads.sql
-- Description: Tracks read state and last read timestamp per user and organization
-- ==============================================================================

CREATE TABLE IF NOT EXISTS user_notification_reads (
    user_id BIGINT UNSIGNED NOT NULL,
    organization_id BIGINT UNSIGNED NOT NULL,
    last_read_at TIMESTAMP NULL,
    read_ids JSON NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, organization_id)
);

