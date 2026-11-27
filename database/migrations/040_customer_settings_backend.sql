-- Migration 040: Customer Settings Step 2 Backend Foundation
-- Additive, backward-compatible schema migration for:
--   1. Complete 7-role RBAC hierarchy (Owner, Admin, Manager, Developer, Agent, Analyst, Viewer) + new permissions
--   2. Extended workspace & user profile columns + upload paths + pending email/phone fields
--   3. Per-member bot/agent assignment table & member suspension status
--   4. User+Org scoped notification preferences table
--   5. Active session tracking (user_sessions) & login telemetry (login_history)
--   6. Data export requests & customer account/workspace deletion request queues
--   7. Activity log composite index for tenant-scoped queries

-- ---------------------------------------------------------------------
-- 1. RBAC Hierarchy & 7-Role Matrix (Owner, Admin, Manager, Developer, Agent, Analyst, Viewer)
-- ---------------------------------------------------------------------
ALTER TABLE `roles`
    ADD COLUMN `hierarchy_rank` INT UNSIGNED NOT NULL DEFAULT 10 AFTER `description`;

UPDATE `roles` SET `hierarchy_rank` = 100 WHERE LOWER(`name`) = 'owner';
UPDATE `roles` SET `hierarchy_rank` = 80  WHERE LOWER(`name`) = 'admin';
UPDATE `roles` SET `hierarchy_rank` = 60  WHERE LOWER(`name`) = 'manager';
UPDATE `roles` SET `hierarchy_rank` = 40  WHERE LOWER(`name`) = 'agent';
UPDATE `roles` SET `hierarchy_rank` = 10  WHERE LOWER(`name`) = 'viewer';

INSERT INTO `roles` (`name`, `description`, `hierarchy_rank`)
VALUES
    ('Developer', 'Manage AI agents, knowledge base, API tokens, webhooks, channels, and automations', 50),
    ('Analyst', 'Read-only access to analytics, reporting exports, conversations, leads, and customer activity logs', 30)
ON DUPLICATE KEY UPDATE
    `description` = VALUES(`description`),
    `hierarchy_rank` = VALUES(`hierarchy_rank`);

INSERT IGNORE INTO `permissions` (`permission_key`, `description`)
VALUES
    ('activity.view', 'View organization customer activity and security audit logs'),
    ('privacy.manage', 'Request workspace data exports and manage privacy requests');

-- Grant new permissions to Owner & Admin; grant activity.view to Manager
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id
FROM `roles` r
JOIN `permissions` p ON p.permission_key IN ('activity.view', 'privacy.manage')
WHERE LOWER(r.name) IN ('owner', 'admin');

INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id
FROM `roles` r
JOIN `permissions` p ON p.permission_key IN ('activity.view', 'team.view')
WHERE LOWER(r.name) = 'manager';

-- Grant Developer role permissions
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id
FROM `roles` r
JOIN `permissions` p ON p.permission_key IN (
    'dashboard.view',
    'agents.view', 'agents.create', 'agents.update',
    'knowledge.view', 'knowledge.create', 'knowledge.update',
    'integrations.view', 'integrations.manage',
    'channels.view', 'channels.manage',
    'automation.view', 'automation.manage',
    'analytics.view',
    'settings.view',
    'activity.view'
)
WHERE LOWER(r.name) = 'developer';

-- Grant Analyst role permissions (strictly read-only + analytics export)
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id
FROM `roles` r
JOIN `permissions` p ON p.permission_key IN (
    'dashboard.view',
    'agents.view',
    'knowledge.view',
    'conversations.view',
    'leads.view',
    'analytics.view', 'analytics.export',
    'activity.view'
)
WHERE LOWER(r.name) = 'analyst';

-- ---------------------------------------------------------------------
-- 2. Organization Member Status & Per-Member Bot Assignments
-- ---------------------------------------------------------------------
ALTER TABLE `organization_members`
    ADD COLUMN `member_status` ENUM('active', 'suspended', 'inactive') NOT NULL DEFAULT 'active' AFTER `role_id`;

UPDATE `organization_members` om
INNER JOIN `users` u ON u.id = om.user_id
SET om.member_status = CASE
    WHEN u.status = 'suspended' THEN 'suspended'
    WHEN u.status = 'inactive' THEN 'inactive'
    ELSE 'active'
END;

CREATE TABLE IF NOT EXISTS `organization_member_bot_assignments` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `organization_id` BIGINT UNSIGNED NOT NULL,
    `bot_id` BIGINT UNSIGNED NOT NULL,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `can_manage` TINYINT(1) NOT NULL DEFAULT 0,
    `assigned_by_user_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_bot_member_assignment` (`bot_id`, `user_id`),
    KEY `idx_omba_org_user` (`organization_id`, `user_id`),
    KEY `idx_omba_org_bot` (`organization_id`, `bot_id`),
    CONSTRAINT `fk_omba_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_omba_bot` FOREIGN KEY (`bot_id`) REFERENCES `bots` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_omba_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_omba_assigned_by` FOREIGN KEY (`assigned_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ---------------------------------------------------------------------
-- 3. Extended Workspace Settings & User Profile Columns
-- ---------------------------------------------------------------------
ALTER TABLE `organization_settings`
    ADD COLUMN `billing_email` VARCHAR(255) NULL DEFAULT NULL AFTER `support_email`,
    ADD COLUMN `logo_path` VARCHAR(255) NULL DEFAULT NULL AFTER `website`,
    ADD COLUMN `logo_mime` VARCHAR(100) NULL DEFAULT NULL AFTER `logo_path`,
    ADD COLUMN `industry` VARCHAR(100) NULL DEFAULT NULL AFTER `logo_mime`,
    ADD COLUMN `company_size` VARCHAR(50) NULL DEFAULT NULL AFTER `industry`,
    ADD COLUMN `locale` VARCHAR(20) NOT NULL DEFAULT 'en-US' AFTER `timezone`,
    ADD COLUMN `currency` VARCHAR(10) NOT NULL DEFAULT 'USD' AFTER `locale`,
    ADD COLUMN `brand_primary_color` VARCHAR(20) NULL DEFAULT NULL AFTER `currency`,
    ADD COLUMN `business_description` VARCHAR(500) NULL DEFAULT NULL AFTER `brand_primary_color`;

ALTER TABLE `users`
    ADD COLUMN `phone` VARCHAR(30) NULL DEFAULT NULL AFTER `email`,
    ADD COLUMN `phone_verified_at` TIMESTAMP NULL DEFAULT NULL AFTER `email_verified_at`,
    ADD COLUMN `pending_email` VARCHAR(255) NULL DEFAULT NULL AFTER `phone_verified_at`,
    ADD COLUMN `pending_phone` VARCHAR(30) NULL DEFAULT NULL AFTER `pending_email`,
    ADD COLUMN `avatar_path` VARCHAR(255) NULL DEFAULT NULL AFTER `avatar_url`,
    ADD COLUMN `job_title` VARCHAR(100) NULL DEFAULT NULL AFTER `avatar_path`,
    ADD COLUMN `bio` VARCHAR(500) NULL DEFAULT NULL AFTER `job_title`,
    ADD COLUMN `preferred_language` VARCHAR(20) NOT NULL DEFAULT 'en' AFTER `bio`,
    ADD COLUMN `preferred_timezone` VARCHAR(100) NULL DEFAULT NULL AFTER `preferred_language`;

-- Extend email_verifications for email/phone verification workflows
ALTER TABLE `email_verifications`
    ADD COLUMN `target_value` VARCHAR(255) NULL DEFAULT NULL AFTER `email`,
    MODIFY COLUMN `type` ENUM('signup_otp', 'email_verify', 'password_reset', 'email_change', 'phone_change') COLLATE utf8mb4_unicode_ci NOT NULL;

-- ---------------------------------------------------------------------
-- 4. User + Tenant Notification Preferences
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `user_notification_preferences` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `organization_id` BIGINT UNSIGNED NOT NULL,
    `preferences` JSON NOT NULL,
    `channel_preferences` JSON NULL DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_user_org_notif_pref` (`user_id`, `organization_id`),
    KEY `idx_unp_org` (`organization_id`),
    CONSTRAINT `fk_unp_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_unp_org` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 5. Active User Sessions & Login History
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `user_sessions` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `organization_id` BIGINT UNSIGNED NOT NULL,
    `session_id_hash` CHAR(64) NOT NULL,
    `session_version` INT UNSIGNED NOT NULL DEFAULT 1,
    `ip_address` VARCHAR(45) NULL DEFAULT NULL,
    `user_agent` TEXT NULL,
    `device_label` VARCHAR(150) NULL DEFAULT NULL,
    `is_revoked` TINYINT(1) NOT NULL DEFAULT 0,
    `revoked_at` TIMESTAMP NULL DEFAULT NULL,
    `last_active_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `expires_at` TIMESTAMP NULL DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_user_sessions_hash` (`session_id_hash`),
    KEY `idx_us_user_org_revoked` (`user_id`, `organization_id`, `is_revoked`),
    KEY `idx_us_last_active` (`last_active_at`),
    CONSTRAINT `fk_us_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_us_org` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `login_history` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `organization_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `email_attempted` VARCHAR(255) NULL DEFAULT NULL,
    `status` ENUM('success', 'failed', 'blocked') NOT NULL,
    `failure_reason` VARCHAR(255) NULL DEFAULT NULL,
    `auth_method` ENUM('password', 'google', 'otp', 'invite') NOT NULL DEFAULT 'password',
    `ip_address` VARCHAR(45) NULL DEFAULT NULL,
    `user_agent` TEXT NULL,
    `device_label` VARCHAR(150) NULL DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_lh_user_created` (`user_id`, `created_at`),
    KEY `idx_lh_org_created` (`organization_id`, `created_at`),
    CONSTRAINT `fk_lh_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_lh_org` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 6. Privacy Compliance: Data Export Requests & Deletion Requests
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `data_export_requests` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `organization_id` BIGINT UNSIGNED NOT NULL,
    `requested_by_user_id` BIGINT UNSIGNED NOT NULL,
    `scope` ENUM('personal', 'workspace') NOT NULL DEFAULT 'personal',
    `format` ENUM('json') NOT NULL DEFAULT 'json',
    `include_sections` JSON NULL DEFAULT NULL,
    `status` ENUM('pending', 'processing', 'completed', 'failed', 'expired') NOT NULL DEFAULT 'pending',
    `file_path` VARCHAR(500) NULL DEFAULT NULL,
    `file_size_bytes` BIGINT UNSIGNED NULL DEFAULT NULL,
    `checksum_sha256` CHAR(64) NULL DEFAULT NULL,
    `error_message` TEXT NULL,
    `expires_at` TIMESTAMP NULL DEFAULT NULL,
    `downloaded_at` TIMESTAMP NULL DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY `idx_der_org_user` (`organization_id`, `requested_by_user_id`),
    KEY `idx_der_status` (`status`),
    CONSTRAINT `fk_der_org` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_der_user` FOREIGN KEY (`requested_by_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `account_deletion_requests` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `organization_id` BIGINT UNSIGNED NOT NULL,
    `requested_by_user_id` BIGINT UNSIGNED NOT NULL,
    `scope` ENUM('user_account', 'organization_workspace') NOT NULL DEFAULT 'user_account',
    `target_user_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `status` ENUM('pending', 'under_review', 'approved', 'rejected', 'cancelled') NOT NULL DEFAULT 'pending',
    `reason` TEXT NULL,
    `confirmation_verified` TINYINT(1) NOT NULL DEFAULT 0,
    `cooling_off_ends_at` TIMESTAMP NULL DEFAULT NULL,
    `reviewed_by_admin_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `reviewed_at` TIMESTAMP NULL DEFAULT NULL,
    `review_notes` TEXT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY `idx_adr_org_status` (`organization_id`, `status`),
    KEY `idx_adr_user_status` (`requested_by_user_id`, `status`),
    CONSTRAINT `fk_adr_org` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_adr_user` FOREIGN KEY (`requested_by_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_adr_target_user` FOREIGN KEY (`target_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 7. Activity Log Composite Index for Scoped Filtering
-- ---------------------------------------------------------------------
ALTER TABLE `audit_logs`
    ADD INDEX `idx_audit_org_action_created` (`organization_id`, `action`, `created_at`);
