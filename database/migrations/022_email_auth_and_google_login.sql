-- Migration 022: Email Authentication (OTP & Password Reset) and Google/Firebase Auth

-- 1. Add email verification and Google profile fields to users table
ALTER TABLE `users`
    ADD COLUMN `email_verified_at` TIMESTAMP NULL DEFAULT NULL AFTER `status`,
    ADD COLUMN `google_id` VARCHAR(255) NULL DEFAULT NULL AFTER `email_verified_at`,
    ADD COLUMN `avatar_url` VARCHAR(500) NULL DEFAULT NULL AFTER `google_id`,
    ADD INDEX `idx_users_google_id` (`google_id`);

-- 2. Create email_verifications table for OTP codes and password reset tokens
CREATE TABLE IF NOT EXISTS `email_verifications` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` BIGINT UNSIGNED NULL,
    `email` VARCHAR(255) NOT NULL,
    `otp_code` VARCHAR(10) NULL,
    `token` VARCHAR(64) NULL,
    `type` ENUM('signup_otp', 'email_verify', 'password_reset') NOT NULL,
    `attempts` INT UNSIGNED NOT NULL DEFAULT 0,
    `max_attempts` INT UNSIGNED NOT NULL DEFAULT 5,
    `resend_available_at` TIMESTAMP NULL DEFAULT NULL,
    `expires_at` TIMESTAMP NOT NULL,
    `used_at` TIMESTAMP NULL DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_email_type` (`email`, `type`),
    INDEX `idx_token` (`token`),
    INDEX `idx_user_id` (`user_id`),
    INDEX `idx_expires_at` (`expires_at`),
    CONSTRAINT `fk_email_verif_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Backfill existing active users as verified so existing accounts are not locked out
UPDATE `users` SET `email_verified_at` = CURRENT_TIMESTAMP WHERE `status` = 'active' AND `email_verified_at` IS NULL;

