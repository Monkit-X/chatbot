-- 021_omnichannel_channels.sql: Add channel integrations table for WhatsApp and Telegram

CREATE TABLE IF NOT EXISTS `channel_integrations` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `organization_id` BIGINT UNSIGNED NOT NULL,
    `bot_id` BIGINT UNSIGNED NOT NULL,
    `channel_type` ENUM('whatsapp', 'telegram') NOT NULL,
    `status` ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
    `credentials` JSON NOT NULL,
    `webhook_secret` VARCHAR(255) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `idx_org_channel` (`organization_id`, `channel_type`),
    KEY `idx_bot_channel` (`bot_id`, `channel_type`),
    CONSTRAINT `fk_channel_org` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_channel_bot` FOREIGN KEY (`bot_id`) REFERENCES `bots` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
