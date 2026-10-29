-- Migration 023: Extend Agents (Bots) Table for Redesigned AI Agents Dashboard
-- Adds rich agent properties: type, icons, indexed stats, resolution rates, processing progress, and user attribution

ALTER TABLE `bots`
    ADD COLUMN `description` TEXT NULL AFTER `name`,
    ADD COLUMN `avatar_url` VARCHAR(500) NULL AFTER `description`,
    ADD COLUMN `icon` VARCHAR(50) NOT NULL DEFAULT 'bot' AFTER `avatar_url`,
    ADD COLUMN `icon_color` VARCHAR(50) NOT NULL DEFAULT 'indigo' AFTER `icon`,
    ADD COLUMN `type` VARCHAR(50) NOT NULL DEFAULT 'Website Chat' AFTER `icon_color`,
    ADD COLUMN `source_count` INT NOT NULL DEFAULT 1 AFTER `type`,
    MODIFY COLUMN `status` ENUM('active','inactive','paused','processing') NOT NULL DEFAULT 'active',
    ADD COLUMN `processing_progress` INT NOT NULL DEFAULT 100 AFTER `status`,
    ADD COLUMN `indexed_count` INT NOT NULL DEFAULT 0 AFTER `processing_progress`,
    ADD COLUMN `indexed_unit` VARCHAR(50) NOT NULL DEFAULT 'chunks' AFTER `indexed_count`,
    ADD COLUMN `total_conversations` INT NOT NULL DEFAULT 0 AFTER `indexed_unit`,
    ADD COLUMN `resolution_rate` INT NOT NULL DEFAULT 85 AFTER `total_conversations`,
    ADD COLUMN `avg_response_time` INT NOT NULL DEFAULT 12 AFTER `resolution_rate`,
    ADD COLUMN `user_id` BIGINT UNSIGNED NULL AFTER `organization_id`;

CREATE OR REPLACE VIEW `agents` AS SELECT * FROM `bots`;

