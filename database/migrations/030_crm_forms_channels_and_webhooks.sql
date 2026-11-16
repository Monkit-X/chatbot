-- Migration: 030_crm_forms_channels_and_webhooks.sql
-- Description: Schema extensions for CRM Contact notes, Lead notes, Dynamic Form builder & versioning, Multi-channel conversations, and Webhook retry tracking

-- 1. Extend conversations table for Multi-Channel Unified Inbox
SET @dbname = DATABASE();

SET @preparedStatement = (SELECT IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @dbname AND TABLE_NAME = 'conversations' AND COLUMN_NAME = 'channel') > 0,
  'SELECT 1',
  'ALTER TABLE conversations ADD COLUMN channel ENUM(''website'', ''whatsapp'', ''telegram'') NOT NULL DEFAULT ''website'' AFTER bot_id, ADD INDEX idx_conversations_channel (channel)'
));
PREPARE alterIfNotExists FROM @preparedStatement;
EXECUTE alterIfNotExists;
DEALLOCATE PREPARE alterIfNotExists;

SET @preparedStatement = (SELECT IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @dbname AND TABLE_NAME = 'conversations' AND COLUMN_NAME = 'external_chat_id') > 0,
  'SELECT 1',
  'ALTER TABLE conversations ADD COLUMN external_chat_id VARCHAR(255) NULL AFTER session_id, ADD INDEX idx_conversations_external_chat_id (external_chat_id)'
));
PREPARE alterIfNotExists FROM @preparedStatement;
EXECUTE alterIfNotExists;
DEALLOCATE PREPARE alterIfNotExists;

SET @preparedStatement = (SELECT IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @dbname AND TABLE_NAME = 'conversations' AND COLUMN_NAME = 'contact_id') > 0,
  'SELECT 1',
  'ALTER TABLE conversations ADD COLUMN contact_id BIGINT UNSIGNED NULL AFTER external_chat_id, ADD INDEX idx_conversations_contact_id (contact_id), ADD CONSTRAINT fk_conversations_contact FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE SET NULL'
));
PREPARE alterIfNotExists FROM @preparedStatement;
EXECUTE alterIfNotExists;
DEALLOCATE PREPARE alterIfNotExists;

-- 2. Extend contacts table for CRM Company, Tags, and Custom Fields
SET @preparedStatement = (SELECT IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @dbname AND TABLE_NAME = 'contacts' AND COLUMN_NAME = 'company') > 0,
  'SELECT 1',
  'ALTER TABLE contacts ADD COLUMN company VARCHAR(255) NULL AFTER phone, ADD INDEX idx_contacts_org_company (organization_id, company)'
));
PREPARE alterIfNotExists FROM @preparedStatement;
EXECUTE alterIfNotExists;
DEALLOCATE PREPARE alterIfNotExists;

SET @preparedStatement = (SELECT IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @dbname AND TABLE_NAME = 'contacts' AND COLUMN_NAME = 'tags') > 0,
  'SELECT 1',
  'ALTER TABLE contacts ADD COLUMN tags JSON NULL AFTER source'
));
PREPARE alterIfNotExists FROM @preparedStatement;
EXECUTE alterIfNotExists;
DEALLOCATE PREPARE alterIfNotExists;

SET @preparedStatement = (SELECT IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @dbname AND TABLE_NAME = 'contacts' AND COLUMN_NAME = 'custom_fields') > 0,
  'SELECT 1',
  'ALTER TABLE contacts ADD COLUMN custom_fields JSON NULL AFTER metadata'
));
PREPARE alterIfNotExists FROM @preparedStatement;
EXECUTE alterIfNotExists;
DEALLOCATE PREPARE alterIfNotExists;

-- 3. Create contact_notes table
CREATE TABLE IF NOT EXISTS contact_notes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    contact_id BIGINT UNSIGNED NOT NULL,
    organization_id BIGINT UNSIGNED NOT NULL,
    author_user_id BIGINT UNSIGNED NULL,
    note TEXT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_contact_notes_contact (contact_id),
    INDEX idx_contact_notes_org (organization_id),
    CONSTRAINT fk_contact_notes_contact FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE CASCADE,
    CONSTRAINT fk_contact_notes_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
    CONSTRAINT fk_contact_notes_user FOREIGN KEY (author_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 4. Create lead_notes table
CREATE TABLE IF NOT EXISTS lead_notes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    lead_id BIGINT UNSIGNED NOT NULL,
    organization_id BIGINT UNSIGNED NOT NULL,
    author_user_id BIGINT UNSIGNED NULL,
    note TEXT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_lead_notes_lead (lead_id),
    INDEX idx_lead_notes_org (organization_id),
    CONSTRAINT fk_lead_notes_lead FOREIGN KEY (lead_id) REFERENCES leads(id) ON DELETE CASCADE,
    CONSTRAINT fk_lead_notes_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
    CONSTRAINT fk_lead_notes_user FOREIGN KEY (author_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 5. Create lead_forms table (Dynamic Form Builder)
CREATE TABLE IF NOT EXISTS lead_forms (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    organization_id BIGINT UNSIGNED NOT NULL,
    bot_id BIGINT UNSIGNED NOT NULL,
    title VARCHAR(255) NOT NULL DEFAULT 'Contact Us',
    description TEXT NULL,
    submit_button_text VARCHAR(100) NOT NULL DEFAULT 'Submit',
    success_message VARCHAR(1000) NOT NULL DEFAULT 'Thank you! We will get in touch shortly.',
    fields JSON NOT NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    status ENUM('draft', 'published', 'archived') NOT NULL DEFAULT 'published',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY idx_bot_lead_form (bot_id),
    INDEX idx_lead_forms_org (organization_id),
    CONSTRAINT fk_lead_forms_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
    CONSTRAINT fk_lead_forms_bot FOREIGN KEY (bot_id) REFERENCES bots(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 6. Create lead_form_versions table (Form Versioning & Schema Preservation)
CREATE TABLE IF NOT EXISTS lead_form_versions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    form_id BIGINT UNSIGNED NOT NULL,
    version INT UNSIGNED NOT NULL,
    fields_schema JSON NOT NULL,
    submit_button_text VARCHAR(100) NOT NULL,
    success_message VARCHAR(1000) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY idx_form_version (form_id, version),
    INDEX idx_form_versions_form (form_id),
    CONSTRAINT fk_form_versions_form FOREIGN KEY (form_id) REFERENCES lead_forms(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 7. Create lead_form_submissions table
CREATE TABLE IF NOT EXISTS lead_form_submissions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    form_id BIGINT UNSIGNED NOT NULL,
    form_version INT UNSIGNED NOT NULL,
    organization_id BIGINT UNSIGNED NOT NULL,
    bot_id BIGINT UNSIGNED NOT NULL,
    contact_id BIGINT UNSIGNED NULL,
    lead_id BIGINT UNSIGNED NULL,
    conversation_id BIGINT UNSIGNED NULL,
    submission_data JSON NOT NULL,
    ip_address VARCHAR(45) NULL,
    user_agent TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_submissions_form (form_id),
    INDEX idx_submissions_org (organization_id),
    INDEX idx_submissions_bot (bot_id),
    INDEX idx_submissions_contact (contact_id),
    INDEX idx_submissions_lead (lead_id),
    INDEX idx_submissions_convo (conversation_id),
    CONSTRAINT fk_submissions_form FOREIGN KEY (form_id) REFERENCES lead_forms(id) ON DELETE CASCADE,
    CONSTRAINT fk_submissions_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
    CONSTRAINT fk_submissions_bot FOREIGN KEY (bot_id) REFERENCES bots(id) ON DELETE CASCADE,
    CONSTRAINT fk_submissions_contact FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE SET NULL,
    CONSTRAINT fk_submissions_lead FOREIGN KEY (lead_id) REFERENCES leads(id) ON DELETE SET NULL,
    CONSTRAINT fk_submissions_convo FOREIGN KEY (conversation_id) REFERENCES conversations(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 8. Extend webhook_deliveries for retry policy tracking
SET @preparedStatement = (SELECT IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @dbname AND TABLE_NAME = 'webhook_deliveries' AND COLUMN_NAME = 'attempts') > 0,
  'SELECT 1',
  'ALTER TABLE webhook_deliveries ADD COLUMN attempts INT UNSIGNED NOT NULL DEFAULT 1 AFTER duration_ms'
));
PREPARE alterIfNotExists FROM @preparedStatement;
EXECUTE alterIfNotExists;
DEALLOCATE PREPARE alterIfNotExists;

SET @preparedStatement = (SELECT IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @dbname AND TABLE_NAME = 'webhook_deliveries' AND COLUMN_NAME = 'next_retry_at') > 0,
  'SELECT 1',
  'ALTER TABLE webhook_deliveries ADD COLUMN next_retry_at TIMESTAMP NULL AFTER attempts, ADD INDEX idx_webhook_deliveries_retry (status, next_retry_at)'
));
PREPARE alterIfNotExists FROM @preparedStatement;
EXECUTE alterIfNotExists;
DEALLOCATE PREPARE alterIfNotExists;
