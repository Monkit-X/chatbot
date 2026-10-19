-- 019_rate_limiting.sql: Rate Limiting storage table for brute-force and abuse protection

CREATE TABLE IF NOT EXISTS `rate_limits` (
    `key` VARCHAR(255) NOT NULL,
    `hits` INT NOT NULL DEFAULT 1,
    `expires_at` TIMESTAMP NOT NULL,
    PRIMARY KEY (`key`),
    INDEX `idx_rate_limits_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
