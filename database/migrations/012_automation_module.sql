-- Migration 012: Automation Module (Rules, Executions, Business Hours, State Tracker)

CREATE TABLE IF NOT EXISTS `automation_rules` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `organization_id` BIGINT UNSIGNED NOT NULL,
    `name` VARCHAR(255) NOT NULL,
    `description` TEXT NULL,
    `trigger_type` VARCHAR(100) NOT NULL,
    `conditions` JSON NOT NULL,
    `actions` JSON NOT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `priority` INT NOT NULL DEFAULT 0,
    `execution_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `last_executed_at` TIMESTAMP NULL DEFAULT NULL,
    `created_by` BIGINT UNSIGNED NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    INDEX `idx_auto_org_active` (`organization_id`, `is_active`),
    INDEX `idx_auto_org_trigger` (`organization_id`, `trigger_type`),
    CONSTRAINT `fk_auto_rules_org` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_auto_rules_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `automation_executions` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `organization_id` BIGINT UNSIGNED NOT NULL,
    `rule_id` BIGINT UNSIGNED NULL,
    `trigger_event` VARCHAR(100) NOT NULL,
    `entity_type` VARCHAR(50) NOT NULL,
    `entity_id` BIGINT UNSIGNED NULL,
    `status` ENUM('success', 'failed', 'skipped') NOT NULL DEFAULT 'success',
    `matched_conditions` JSON NULL,
    `actions_taken` JSON NULL,
    `error_message` TEXT NULL,
    `latency_ms` INT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    INDEX `idx_auto_exec_org_created` (`organization_id`, `created_at`),
    INDEX `idx_auto_exec_rule` (`rule_id`),
    INDEX `idx_auto_exec_org_status` (`organization_id`, `status`),
    CONSTRAINT `fk_auto_exec_org` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_auto_exec_rule` FOREIGN KEY (`rule_id`) REFERENCES `automation_rules` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `business_hours` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `organization_id` BIGINT UNSIGNED NOT NULL UNIQUE,
    `timezone` VARCHAR(100) NOT NULL DEFAULT 'UTC',
    `is_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `schedule` JSON NOT NULL,
    `after_hours_message` TEXT NULL,
    `holidays` JSON NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_biz_hours_org` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `automation_state` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `organization_id` BIGINT UNSIGNED NOT NULL,
    `key_name` VARCHAR(150) NOT NULL,
    `state_value` JSON NOT NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_org_key` (`organization_id`, `key_name`),
    CONSTRAINT `fk_auto_state_org` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed Automation Permissions
INSERT IGNORE INTO `permissions` (`permission_key`, `description`) VALUES
('automation.view', 'View automation rules and execution logs'),
('automation.manage', 'Create, update, duplicate, and delete automation rules and business hours');

-- Assign permissions to roles
-- Owner (1)
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT 1, id FROM `permissions` WHERE `permission_key` IN ('automation.view', 'automation.manage');

-- Admin (2)
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT 2, id FROM `permissions` WHERE `permission_key` IN ('automation.view', 'automation.manage');

-- Manager (3)
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT 3, id FROM `permissions` WHERE `permission_key` IN ('automation.view', 'automation.manage');

-- Agent (4)
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT 4, id FROM `permissions` WHERE `permission_key` IN ('automation.view');

-- Viewer (5)
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT 5, id FROM `permissions` WHERE `permission_key` IN ('automation.view');
