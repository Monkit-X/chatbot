-- ============================================================================
-- Migration 051: Stage 3.2 Email AI Assistant (Gmail + Microsoft 365 Ready)
-- Idempotent, additive migration (zero alterations to conversations/messages)
--
-- Rollback instructions (reverse dependency order):
--   DROP TABLE IF EXISTS channel_email_messages
--   DROP TABLE IF EXISTS channel_email_mailboxes
-- ============================================================================

CREATE TABLE IF NOT EXISTS `channel_email_mailboxes` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `organization_id` BIGINT UNSIGNED NOT NULL,
    `channel_integration_id` BIGINT UNSIGNED NOT NULL,
    `bot_id` BIGINT UNSIGNED NOT NULL,
    `channel_type` VARCHAR(32) NOT NULL,
    `provider` VARCHAR(32) NOT NULL,
    `mailbox_email` VARCHAR(255) NOT NULL,
    `provider_user_id` VARCHAR(255) NOT NULL,
    `tenant_id` VARCHAR(128) NULL DEFAULT NULL,
    `history_id` VARCHAR(128) NULL DEFAULT NULL,
    `delta_link` TEXT NULL,
    `watch_expires_at` DATETIME NULL DEFAULT NULL,
    `subscription_id` VARCHAR(255) NULL DEFAULT NULL,
    `subscription_expires_at` DATETIME NULL DEFAULT NULL,
    `client_state_hash` CHAR(64) NULL DEFAULT NULL,
    `initial_sync_completed` TINYINT(1) NOT NULL DEFAULT 0,
    `last_sync_at` DATETIME NULL DEFAULT NULL,
    `last_sync_error` VARCHAR(1000) NULL DEFAULT NULL,
    `sync_lock_until` DATETIME NULL DEFAULT NULL,
    `sync_lock_owner` VARCHAR(64) NULL DEFAULT NULL,
    `status` VARCHAR(32) NOT NULL DEFAULT 'active',
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_cem_integration` (`channel_integration_id`),
    UNIQUE KEY `uq_cem_provider_uid` (`provider`, `provider_user_id`(120)),
    KEY `idx_cem_org_email` (`organization_id`, `mailbox_email`(191), `status`),
    KEY `idx_cem_sub` (`provider`, `subscription_id`(120)),
    KEY `idx_cem_watch_exp` (`status`, `watch_expires_at`),
    KEY `idx_cem_sub_exp` (`status`, `subscription_expires_at`),
    KEY `idx_cem_sync_lock` (`status`, `sync_lock_until`),
    CONSTRAINT `fk_cem_org` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_cem_ci` FOREIGN KEY (`channel_integration_id`) REFERENCES `channel_integrations` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_cem_bot` FOREIGN KEY (`bot_id`) REFERENCES `bots` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `channel_email_messages` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `organization_id` BIGINT UNSIGNED NOT NULL,
    `channel_integration_id` BIGINT UNSIGNED NOT NULL,
    `conversation_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `message_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `direction` VARCHAR(16) NOT NULL DEFAULT 'inbound',
    `provider_message_id` VARCHAR(255) NOT NULL,
    `provider_thread_id` VARCHAR(255) NULL DEFAULT NULL,
    `internet_message_id` VARCHAR(255) NULL DEFAULT NULL,
    `in_reply_to` VARCHAR(255) NULL DEFAULT NULL,
    `references_json` JSON NULL DEFAULT NULL,
    `from_email` VARCHAR(255) NOT NULL DEFAULT '',
    `to_emails_json` JSON NULL DEFAULT NULL,
    `cc_emails_json` JSON NULL DEFAULT NULL,
    `subject` VARCHAR(500) NULL DEFAULT NULL,
    `sanitized_html` MEDIUMTEXT NULL,
    `attachments_meta_json` JSON NULL DEFAULT NULL,
    `delivery_status` VARCHAR(32) NOT NULL DEFAULT 'processed',
    `auto_reply_suppressed_reason` VARCHAR(128) NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_cemsg_int_prov` (`channel_integration_id`, `provider_message_id`(191)),
    KEY `idx_cemsg_org_rfc` (`organization_id`, `internet_message_id`(191)),
    KEY `idx_cemsg_org_thread` (`organization_id`, `channel_integration_id`, `provider_thread_id`(120)),
    KEY `idx_cemsg_convo` (`conversation_id`, `created_at`),
    CONSTRAINT `fk_cemsg_org` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_cemsg_ci` FOREIGN KEY (`channel_integration_id`) REFERENCES `channel_integrations` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_cemsg_convo` FOREIGN KEY (`conversation_id`) REFERENCES `conversations` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_cemsg_msg` FOREIGN KEY (`message_id`) REFERENCES `messages` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
