-- Migration 014: Team Management & Invitations Module

CREATE TABLE IF NOT EXISTS `organization_invitations` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `organization_id` BIGINT UNSIGNED NOT NULL,
    `email` VARCHAR(255) NOT NULL,
    `role_id` BIGINT UNSIGNED NOT NULL,
    `token_hash` VARCHAR(64) NOT NULL,
    `invited_by_user_id` BIGINT UNSIGNED NOT NULL,
    `status` ENUM('pending', 'accepted', 'revoked', 'expired') NOT NULL DEFAULT 'pending',
    `expires_at` TIMESTAMP NOT NULL,
    `accepted_at` TIMESTAMP NULL DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    INDEX `idx_invitations_org` (`organization_id`),
    INDEX `idx_invitations_email` (`email`),
    INDEX `idx_invitations_token_hash` (`token_hash`),
    INDEX `idx_invitations_status` (`status`),

    CONSTRAINT `fk_invitations_organization`
        FOREIGN KEY (`organization_id`)
        REFERENCES `organizations` (`id`)
        ON DELETE CASCADE,

    CONSTRAINT `fk_invitations_role`
        FOREIGN KEY (`role_id`)
        REFERENCES `roles` (`id`)
        ON DELETE RESTRICT,

    CONSTRAINT `fk_invitations_user`
        FOREIGN KEY (`invited_by_user_id`)
        REFERENCES `users` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
