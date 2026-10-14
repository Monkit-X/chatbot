-- Migration: 011_integrations_module.sql
-- Description: Creates webhooks, webhook_deliveries, and tenant_api_tokens tables for the Integrations module

-- 1. Webhooks configuration table
CREATE TABLE IF NOT EXISTS `webhooks` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `organization_id` BIGINT UNSIGNED NOT NULL,
    `name` VARCHAR(150) NOT NULL,
    `url` VARCHAR(2048) NOT NULL,
    `secret` VARCHAR(255) NOT NULL,
    `events` JSON NOT NULL,
    `status` ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `fk_webhooks_organization`
        FOREIGN KEY (`organization_id`)
        REFERENCES `organizations` (`id`)
        ON DELETE CASCADE,
    INDEX `idx_webhooks_org_status` (`organization_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Webhook Deliveries log table
CREATE TABLE IF NOT EXISTS `webhook_deliveries` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `webhook_id` BIGINT UNSIGNED NOT NULL,
    `organization_id` BIGINT UNSIGNED NOT NULL,
    `event_type` VARCHAR(100) NOT NULL,
    `event_id` VARCHAR(100) NOT NULL,
    `payload` JSON NOT NULL,
    `response_code` INT NULL,
    `response_body` TEXT NULL,
    `error_message` TEXT NULL,
    `duration_ms` INT NULL,
    `status` ENUM('success', 'failed', 'pending') NOT NULL DEFAULT 'pending',
    `delivered_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_webhook_deliveries_webhook`
        FOREIGN KEY (`webhook_id`)
        REFERENCES `webhooks` (`id`)
        ON DELETE CASCADE,
    CONSTRAINT `fk_webhook_deliveries_organization`
        FOREIGN KEY (`organization_id`)
        REFERENCES `organizations` (`id`)
        ON DELETE CASCADE,
    INDEX `idx_webhook_deliveries_webhook` (`webhook_id`, `delivered_at`),
    INDEX `idx_webhook_deliveries_org` (`organization_id`, `delivered_at`),
    INDEX `idx_webhook_deliveries_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Tenant REST API Tokens table
CREATE TABLE IF NOT EXISTS `tenant_api_tokens` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `organization_id` BIGINT UNSIGNED NOT NULL,
    `name` VARCHAR(150) NOT NULL,
    `token_prefix` VARCHAR(24) NOT NULL,
    `token_hash` VARCHAR(255) NOT NULL,
    `scopes` JSON NOT NULL,
    `status` ENUM('active', 'revoked') NOT NULL DEFAULT 'active',
    `last_used_at` TIMESTAMP NULL,
    `expires_at` TIMESTAMP NULL,
    `created_by` BIGINT UNSIGNED NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `fk_tenant_api_tokens_org`
        FOREIGN KEY (`organization_id`)
        REFERENCES `organizations` (`id`)
        ON DELETE CASCADE,
    CONSTRAINT `fk_tenant_api_tokens_user`
        FOREIGN KEY (`created_by`)
        REFERENCES `users` (`id`)
        ON DELETE SET NULL,
    INDEX `idx_tokens_org` (`organization_id`, `status`),
    INDEX `idx_tokens_hash` (`token_hash`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Ensure Manager (role_id 3) also has integrations.manage permission
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT 3, id FROM `permissions` WHERE `permission_key` = 'integrations.manage';

-- 5. Ensure Agent (4) and Viewer (5) have integrations.view permission
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT 4, id FROM `permissions` WHERE `permission_key` = 'integrations.view';

INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT 5, id FROM `permissions` WHERE `permission_key` = 'integrations.view';
