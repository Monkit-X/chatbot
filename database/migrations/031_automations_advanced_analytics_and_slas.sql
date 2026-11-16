-- Migration 031: Automations, Advanced Analytics, SLAs & Intelligent Assignment
-- Monk IT X AI Chatbot SaaS

-- 1. Extend conversations for SLA, Sentiment and First Response Tracking
ALTER TABLE `conversations`
    ADD COLUMN `first_response_at` TIMESTAMP NULL AFTER `assigned_user_id`,
    ADD COLUMN `sentiment` ENUM('positive', 'neutral', 'negative', 'urgent') NULL AFTER `preferred_language`,
    ADD COLUMN `sentiment_score` DECIMAL(3, 2) NULL AFTER `sentiment`,
    ADD COLUMN `sla_status` ENUM('normal', 'warning', 'breached') NOT NULL DEFAULT 'normal' AFTER `status`,
    ADD COLUMN `sla_breached_at` TIMESTAMP NULL AFTER `sla_status`,
    ADD INDEX `idx_conv_sla_status` (`sla_status`),
    ADD INDEX `idx_conv_sentiment` (`sentiment`);

-- 2. Extend organization_members for Language and Availability routing
ALTER TABLE `organization_members`
    ADD COLUMN `languages` JSON NULL AFTER `role_id`,
    ADD COLUMN `is_available` TINYINT(1) NOT NULL DEFAULT 1 AFTER `languages`,
    ADD COLUMN `max_active_chats` INT NOT NULL DEFAULT 10 AFTER `is_available`,
    ADD INDEX `idx_om_avail` (`organization_id`, `is_available`);

-- 3. Extend automation_executions for Async States, Idempotency and Retries
ALTER TABLE `automation_executions`
    ADD COLUMN `event_id` VARCHAR(64) NULL AFTER `trigger_event`,
    ADD COLUMN `execution_status` ENUM('pending', 'running', 'completed', 'failed', 'cancelled', 'retrying') NOT NULL DEFAULT 'completed' AFTER `status`,
    ADD COLUMN `attempts` INT UNSIGNED NOT NULL DEFAULT 1 AFTER `execution_status`,
    ADD COLUMN `next_retry_at` DATETIME NULL AFTER `attempts`,
    ADD COLUMN `locked_at` DATETIME NULL AFTER `next_retry_at`,
    ADD COLUMN `workflow_trace` JSON NULL AFTER `actions_taken`,
    ADD INDEX `idx_ae_org_status` (`organization_id`, `execution_status`),
    ADD INDEX `idx_ae_event_id` (`event_id`);

-- 4. Create automation_queue for Reliable Asynchronous Event Processing
CREATE TABLE IF NOT EXISTS `automation_queue` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `organization_id` BIGINT UNSIGNED NOT NULL,
    `rule_id` BIGINT UNSIGNED NULL,
    `trigger_event` VARCHAR(100) NOT NULL,
    `event_id` VARCHAR(64) NOT NULL,
    `entity_type` VARCHAR(50) NOT NULL,
    `entity_id` BIGINT UNSIGNED NULL,
    `payload` JSON NOT NULL,
    `status` ENUM('pending', 'running', 'completed', 'failed', 'cancelled', 'retrying') NOT NULL DEFAULT 'pending',
    `attempts` INT UNSIGNED NOT NULL DEFAULT 0,
    `max_attempts` INT UNSIGNED NOT NULL DEFAULT 3,
    `next_retry_at` DATETIME NULL,
    `locked_at` DATETIME NULL,
    `error_message` TEXT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_queue_org_status` (`organization_id`, `status`),
    INDEX `idx_queue_next_retry` (`status`, `next_retry_at`),
    INDEX `idx_queue_event_id` (`event_id`),
    CONSTRAINT `fk_aq_org` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 5. Create organization_slas for SLA Policies
CREATE TABLE IF NOT EXISTS `organization_slas` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `organization_id` BIGINT UNSIGNED NOT NULL,
    `name` VARCHAR(255) NOT NULL DEFAULT 'Default SLA Policy',
    `first_response_target_minutes` INT UNSIGNED NOT NULL DEFAULT 15,
    `resolution_target_minutes` INT UNSIGNED NOT NULL DEFAULT 240,
    `use_business_hours` TINYINT(1) NOT NULL DEFAULT 1,
    `business_hours_schedule` JSON NULL,
    `alert_threshold_percent` INT UNSIGNED NOT NULL DEFAULT 80,
    `escalation_action` JSON NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_sla_org` (`organization_id`),
    CONSTRAINT `fk_osla_org` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 6. Create sla_breaches for Tracking SLA Violations
CREATE TABLE IF NOT EXISTS `sla_breaches` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `organization_id` BIGINT UNSIGNED NOT NULL,
    `sla_id` BIGINT UNSIGNED NOT NULL,
    `conversation_id` BIGINT UNSIGNED NOT NULL,
    `breach_type` ENUM('first_response', 'resolution') NOT NULL,
    `target_minutes` INT UNSIGNED NOT NULL,
    `elapsed_minutes` INT UNSIGNED NOT NULL,
    `breached_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `acknowledged_at` TIMESTAMP NULL,
    `acknowledged_by` BIGINT UNSIGNED NULL,
    INDEX `idx_breach_org_convo` (`organization_id`, `conversation_id`),
    INDEX `idx_breach_type` (`breach_type`),
    CONSTRAINT `fk_sb_org` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_sb_conv` FOREIGN KEY (`conversation_id`) REFERENCES `conversations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 7. Create lead_scoring_rules for Intelligent Lead Qualification
CREATE TABLE IF NOT EXISTS `lead_scoring_rules` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `organization_id` BIGINT UNSIGNED NOT NULL,
    `name` VARCHAR(255) NOT NULL,
    `condition_field` VARCHAR(100) NOT NULL,
    `operator` VARCHAR(50) NOT NULL,
    `condition_value` VARCHAR(255) NOT NULL,
    `score_delta` INT NOT NULL DEFAULT 10,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_lead_scoring_org` (`organization_id`, `is_active`),
    CONSTRAINT `fk_lsr_org` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

