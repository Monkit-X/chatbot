-- Migration 016: Settings Module (Organization Settings & Notification Preferences)
-- Description: Creates organization_settings table for workspace-level preferences, localization, and alerts.

CREATE TABLE IF NOT EXISTS `organization_settings` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `organization_id` BIGINT UNSIGNED NOT NULL,
    `support_email` VARCHAR(255) NULL,
    `website` VARCHAR(255) NULL,
    `timezone` VARCHAR(100) NOT NULL DEFAULT 'UTC',
    `date_format` VARCHAR(50) NOT NULL DEFAULT 'YYYY-MM-DD',
    `notification_preferences` JSON NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    UNIQUE KEY `uq_org_settings_organization` (`organization_id`),

    CONSTRAINT `fk_org_settings_organization`
        FOREIGN KEY (`organization_id`)
        REFERENCES `organizations` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Safely seed default settings for existing organizations (Idempotent: only inserts for orgs lacking settings)
INSERT INTO `organization_settings` (
    `organization_id`,
    `support_email`,
    `website`,
    `timezone`,
    `date_format`,
    `notification_preferences`
)
SELECT
    o.id,
    NULL,
    NULL,
    'UTC',
    'YYYY-MM-DD',
    JSON_OBJECT('lead_alerts', true, 'conversation_alerts', true, 'quota_alerts', true)
FROM `organizations` o
LEFT JOIN `organization_settings` os ON os.organization_id = o.id
WHERE os.id IS NULL;
