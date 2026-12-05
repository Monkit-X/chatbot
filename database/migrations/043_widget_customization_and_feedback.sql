-- ============================================================================
-- Migration 043: AI Chat Widget Customization & Response Feedback
-- Adds message-level thumbs up/down feedback, conversation negative-feedback
-- flags, and widget_feedback audit table.
-- ============================================================================

ALTER TABLE messages
    ADD COLUMN feedback ENUM('up', 'down') NULL DEFAULT NULL,
    ADD COLUMN feedback_at TIMESTAMP NULL DEFAULT NULL,
    ADD COLUMN feedback_note VARCHAR(500) NULL DEFAULT NULL;

ALTER TABLE conversations
    ADD COLUMN has_negative_feedback TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN negative_feedback_count INT UNSIGNED NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS widget_feedback (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    bot_id BIGINT UNSIGNED NOT NULL,
    conversation_id BIGINT UNSIGNED NOT NULL,
    message_id BIGINT UNSIGNED NOT NULL,
    session_id VARCHAR(128) NOT NULL,
    rating ENUM('up', 'down') NOT NULL,
    comment VARCHAR(500) NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_widget_feedback_msg (message_id),
    KEY idx_widget_feedback_org_rating (organization_id, rating, created_at),
    KEY idx_widget_feedback_bot (bot_id, rating)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
