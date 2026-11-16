-- ============================================================================
-- Migration 029: Visitor Tracking, Human Handover, Support Tickets & Translation
-- Monk IT X AI Chatbot SaaS — Phase 5
-- ============================================================================

-- 1. Create visitor_sessions table for Real-Time Visitor Analytics
CREATE TABLE IF NOT EXISTS `visitor_sessions` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `organization_id` BIGINT UNSIGNED NOT NULL,
  `bot_id` BIGINT UNSIGNED NOT NULL,
  `session_id` VARCHAR(255) NOT NULL,
  `current_url` VARCHAR(2048) NULL,
  `referrer` VARCHAR(2048) NULL,
  `ip_address` VARCHAR(45) NULL,
  `user_agent` VARCHAR(512) NULL,
  `first_seen_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `last_seen_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `uq_bot_session` (`bot_id`, `session_id`),
  INDEX `idx_org_last_seen` (`organization_id`, `last_seen_at`),
  INDEX `idx_last_seen` (`last_seen_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 2. Extend conversations table with 'human' status and handover timestamps
ALTER TABLE `conversations`
  MODIFY COLUMN `status` ENUM('open', 'human', 'resolved') NOT NULL DEFAULT 'open';

ALTER TABLE `conversations`
  ADD COLUMN `human_handover_at` TIMESTAMP NULL DEFAULT NULL AFTER `assigned_user_id`,
  ADD COLUMN `human_handover_by` BIGINT UNSIGNED NULL DEFAULT NULL AFTER `human_handover_at`,
  ADD COLUMN `preferred_language` VARCHAR(10) NULL DEFAULT NULL AFTER `title`;

-- 3. Extend messages table with 'agent' role, author_user_id, and is_human flag
ALTER TABLE `messages`
  MODIFY COLUMN `role` ENUM('system', 'user', 'assistant', 'agent') NOT NULL;

ALTER TABLE `messages`
  ADD COLUMN `author_user_id` BIGINT UNSIGNED NULL DEFAULT NULL AFTER `token_count`,
  ADD COLUMN `is_human` TINYINT(1) NOT NULL DEFAULT 0 AFTER `author_user_id`;

-- 4. Create message_translations table for Automatic Chat Translation
CREATE TABLE IF NOT EXISTS `message_translations` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `message_id` BIGINT UNSIGNED NOT NULL,
  `conversation_id` BIGINT UNSIGNED NOT NULL,
  `source_language` VARCHAR(10) NOT NULL,
  `target_language` VARCHAR(10) NOT NULL,
  `translated_content` LONGTEXT NOT NULL,
  `provider` VARCHAR(50) NOT NULL DEFAULT 'ollama',
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uq_msg_target_lang` (`message_id`, `target_language`),
  INDEX `idx_trans_conversation` (`conversation_id`),
  CONSTRAINT `fk_trans_message` FOREIGN KEY (`message_id`) REFERENCES `messages` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 5. Extend support_tickets status enum with 'waiting_on_customer'
ALTER TABLE `support_tickets`
  MODIFY COLUMN `status` ENUM('open', 'in_progress', 'waiting_on_customer', 'resolved', 'closed') NOT NULL DEFAULT 'open';
