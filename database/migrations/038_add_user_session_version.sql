-- Migration 038: Add session_version to users for cross-session invalidation on password reset

ALTER TABLE `users`
    ADD COLUMN `session_version` INT UNSIGNED NOT NULL DEFAULT 1 AFTER `password_hash`;
