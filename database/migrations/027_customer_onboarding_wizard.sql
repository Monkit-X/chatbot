-- ==============================================================================
-- Migration: 027_customer_onboarding_wizard.sql
-- Description: Customer Onboarding Wizard Persistence & State Tracking
-- ==============================================================================

-- 1. Create dedicated organization_onboarding table
CREATE TABLE IF NOT EXISTS `organization_onboarding` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `organization_id` BIGINT UNSIGNED NOT NULL UNIQUE,
    `current_step` INT NOT NULL DEFAULT 1,
    `is_completed` TINYINT(1) NOT NULL DEFAULT 0,
    `business_name` VARCHAR(255) NULL,
    `business_type` VARCHAR(100) NULL,
    `business_type_custom` VARCHAR(255) NULL,
    `agent_id` BIGINT UNSIGNED NULL,
    `agent_name` VARCHAR(255) NULL,
    `agent_work_type` VARCHAR(100) NULL,
    `system_prompt` TEXT NULL,
    `website_url` VARCHAR(500) NULL,
    `website_connected` TINYINT(1) NOT NULL DEFAULT 0,
    `website_skipped` TINYINT(1) NOT NULL DEFAULT 0,
    `completed_at` TIMESTAMP NULL DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `fk_org_onboarding_org` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Add onboarding_completed column to organizations table
ALTER TABLE `organizations`
    ADD COLUMN `onboarding_completed` TINYINT(1) NOT NULL DEFAULT 0 AFTER `trial_used`;

