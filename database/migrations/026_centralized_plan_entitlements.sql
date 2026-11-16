-- ==============================================================================
-- Migration: 026_centralized_plan_entitlements.sql
-- Description: Centralized Plan Entitlements, Yearly Pricing & 72-Hour Free Trial
-- 
-- Business Rules Enforced:
-- 1. Free Plan: ₹0, 72-hour trial (trial_days=3, trial_eligible=1).
-- 2. Starter, Pro, Enterprise: Direct paid checkout, no trial (trial_days=0, trial_eligible=0).
-- 3. Single-trial enforcement per organization via organizations.trial_used.
-- 4. Subscription status enum extended to include 'expired' and 'suspended'.
-- 5. Six configurable feature permissions on plans table.
-- ==============================================================================

-- 1. Extend `plans` table with yearly pricing, trial rules, and 6 feature flags
ALTER TABLE `plans`
    ADD COLUMN `yearly_price_inr` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `price_inr`,
    ADD COLUMN `yearly_price_paise` BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER `price_paise`,
    ADD COLUMN `trial_days` INT NOT NULL DEFAULT 0 AFTER `billing_interval`,
    ADD COLUMN `trial_eligible` TINYINT(1) NOT NULL DEFAULT 0 AFTER `trial_days`,
    ADD COLUMN `allow_widget_customization` TINYINT(1) NOT NULL DEFAULT 1 AFTER `features`,
    ADD COLUMN `allow_lead_capture` TINYINT(1) NOT NULL DEFAULT 1 AFTER `allow_widget_customization`,
    ADD COLUMN `allow_human_handover` TINYINT(1) NOT NULL DEFAULT 0 AFTER `allow_lead_capture`,
    ADD COLUMN `allow_support_tickets` TINYINT(1) NOT NULL DEFAULT 0 AFTER `allow_human_handover`,
    ADD COLUMN `allow_chat_translation` TINYINT(1) NOT NULL DEFAULT 0 AFTER `allow_support_tickets`,
    ADD COLUMN `allow_advanced_analytics` TINYINT(1) NOT NULL DEFAULT 0 AFTER `allow_chat_translation`;

-- 2. Populate approved business rules and pricing for existing plans
-- Free Plan: 72-hour trial (3 days), trial eligible, essential permissions
UPDATE `plans` SET
    `yearly_price_inr` = 0.00,
    `yearly_price_paise` = 0,
    `trial_days` = 3,
    `trial_eligible` = 1,
    `allow_widget_customization` = 1,
    `allow_lead_capture` = 1,
    `allow_human_handover` = 0,
    `allow_support_tickets` = 0,
    `allow_chat_translation` = 0,
    `allow_advanced_analytics` = 0
WHERE `slug` = 'free';

-- Starter Plan: Direct paid checkout, no trial
UPDATE `plans` SET
    `yearly_price_inr` = 19990.00,
    `yearly_price_paise` = 1999000,
    `trial_days` = 0,
    `trial_eligible` = 0,
    `allow_widget_customization` = 1,
    `allow_lead_capture` = 1,
    `allow_human_handover` = 1,
    `allow_support_tickets` = 0,
    `allow_chat_translation` = 0,
    `allow_advanced_analytics` = 0
WHERE `slug` = 'starter';

-- Pro Plan: Direct paid checkout, no trial
UPDATE `plans` SET
    `yearly_price_inr` = 24990.00,
    `yearly_price_paise` = 2499000,
    `trial_days` = 0,
    `trial_eligible` = 0,
    `allow_widget_customization` = 1,
    `allow_lead_capture` = 1,
    `allow_human_handover` = 1,
    `allow_support_tickets` = 1,
    `allow_chat_translation` = 1,
    `allow_advanced_analytics` = 1
WHERE `slug` = 'pro';

-- Enterprise Plan: Direct paid checkout, no trial
UPDATE `plans` SET
    `yearly_price_inr` = 79990.00,
    `yearly_price_paise` = 7999000,
    `trial_days` = 0,
    `trial_eligible` = 0,
    `allow_widget_customization` = 1,
    `allow_lead_capture` = 1,
    `allow_human_handover` = 1,
    `allow_support_tickets` = 1,
    `allow_chat_translation` = 1,
    `allow_advanced_analytics` = 1
WHERE `slug` = 'enterprise';

-- 3. Extend `organization_subscriptions` table
ALTER TABLE `organization_subscriptions`
    MODIFY COLUMN `status` ENUM('active','past_due','canceled','incomplete','trialing','expired','suspended') NOT NULL DEFAULT 'active',
    ADD COLUMN `billing_cycle` ENUM('monthly', 'yearly') NOT NULL DEFAULT 'monthly' AFTER `plan_id`,
    ADD COLUMN `trial_activated_at` TIMESTAMP NULL DEFAULT NULL AFTER `cancel_at_period_end`,
    ADD COLUMN `trial_ends_at` TIMESTAMP NULL DEFAULT NULL AFTER `trial_activated_at`,
    ADD COLUMN `suspended_at` TIMESTAMP NULL DEFAULT NULL AFTER `trial_ends_at`,
    ADD COLUMN `suspension_reason` VARCHAR(100) NULL DEFAULT NULL AFTER `suspended_at`;

-- 4. Extend `organizations` table for strictly single-trial enforcement
ALTER TABLE `organizations`
    ADD COLUMN `trial_used` TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`,
    ADD COLUMN `trial_activated_at` TIMESTAMP NULL DEFAULT NULL AFTER `trial_used`,
    ADD COLUMN `deletion_requested_at` TIMESTAMP NULL DEFAULT NULL AFTER `trial_activated_at`;

