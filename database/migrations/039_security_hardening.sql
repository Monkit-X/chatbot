-- Migration 039: Step 1 Security Hardening & Secret Management Foundation
-- Adds admin session invalidation tracking, last_login_at telemetry, and encrypted flag for system_settings.

ALTER TABLE `admins`
    ADD COLUMN `session_version` INT UNSIGNED NOT NULL DEFAULT 1 AFTER `status`,
    ADD COLUMN `last_login_at` TIMESTAMP NULL DEFAULT NULL AFTER `session_version`;

ALTER TABLE `system_settings`
    ADD COLUMN `is_encrypted` TINYINT(1) NOT NULL DEFAULT 0 AFTER `setting_value`;
