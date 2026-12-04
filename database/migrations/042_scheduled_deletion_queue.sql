-- ============================================================================
-- Migration 042: Scheduled Permanent Deletion Queue & Status Sync Support
-- Supports 48-72 hour temporary deletion queue for organizations, users, and
-- AI agents, plus consistent inactive/deleted status columns.
-- ============================================================================

ALTER TABLE organizations
    MODIFY COLUMN status ENUM('active', 'suspended', 'inactive', 'trial', 'deleted') DEFAULT 'active';

ALTER TABLE users
    MODIFY COLUMN status ENUM('active', 'inactive', 'suspended', 'deleted') DEFAULT 'active',
    ADD COLUMN deleted_at TIMESTAMP NULL DEFAULT NULL;

ALTER TABLE bots
    MODIFY COLUMN status ENUM('active', 'paused', 'inactive', 'deleted') DEFAULT 'active',
    ADD COLUMN deleted_at TIMESTAMP NULL DEFAULT NULL;

CREATE TABLE IF NOT EXISTS scheduled_deletion_queue (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    entity_type ENUM('organization', 'user', 'agent') NOT NULL,
    entity_id BIGINT UNSIGNED NOT NULL,
    organization_id BIGINT UNSIGNED NULL DEFAULT NULL,
    entity_name VARCHAR(255) NOT NULL,
    entity_meta_json JSON NULL,
    previous_status VARCHAR(32) NULL DEFAULT NULL,
    status ENUM('queued', 'purged', 'cancelled') NOT NULL DEFAULT 'queued',
    retention_hours INT UNSIGNED NOT NULL DEFAULT 72,
    queued_by_admin_id BIGINT UNSIGNED NULL DEFAULT NULL,
    queued_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    purge_after TIMESTAMP NOT NULL,
    purged_at TIMESTAMP NULL DEFAULT NULL,
    cancelled_at TIMESTAMP NULL DEFAULT NULL,
    reason TEXT NULL,
    purge_summary_json JSON NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_sched_del_status_purge (status, purge_after),
    KEY idx_sched_del_entity (entity_type, entity_id, status),
    KEY idx_sched_del_org (organization_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
