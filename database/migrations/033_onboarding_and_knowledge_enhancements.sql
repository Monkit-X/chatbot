-- ==============================================================================
-- Migration: 033_onboarding_and_knowledge_enhancements.sql
-- Description: Step 3 Onboarding Business Info, Bot Language & Document Error Tracking
-- ==============================================================================

-- 1. Extend organization_onboarding with optional Step 1 business details
ALTER TABLE `organization_onboarding`
    ADD COLUMN `business_website` VARCHAR(500) NULL AFTER `business_type_custom`,
    ADD COLUMN `business_description` TEXT NULL AFTER `business_website`,
    ADD COLUMN `business_language` VARCHAR(50) NOT NULL DEFAULT 'English' AFTER `business_description`,
    ADD COLUMN `support_email` VARCHAR(255) NULL AFTER `business_language`;

-- 2. Extend bots table with configured supported language
ALTER TABLE `bots`
    ADD COLUMN `language` VARCHAR(50) NOT NULL DEFAULT 'English' AFTER `model`;

-- 3. Extend documents table to store failure reasons for UI visibility & retries
ALTER TABLE `documents`
    ADD COLUMN `error_message` TEXT NULL AFTER `status`;
