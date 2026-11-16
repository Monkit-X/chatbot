-- Migration 028: Account Deletion Queue & Audit Preservations
-- Super Admin account deletion approval workflow with legal/financial record preservation

-- 1. Extend organizations status enum to support 'deleted' state
ALTER TABLE organizations 
    MODIFY COLUMN status ENUM('active', 'suspended', 'trial', 'deleted') DEFAULT 'active';

-- 2. Add deletion audit columns to organizations
ALTER TABLE organizations
    ADD COLUMN deleted_at TIMESTAMP NULL DEFAULT NULL,
    ADD COLUMN deletion_approved_by BIGINT UNSIGNED NULL DEFAULT NULL;

-- 3. Create organization deletion approval queue table
CREATE TABLE IF NOT EXISTS organization_deletion_requests (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    organization_id BIGINT UNSIGNED NOT NULL,
    organization_name VARCHAR(255) NOT NULL,
    organization_slug VARCHAR(255) NOT NULL,
    status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
    eligibility_reason VARCHAR(255) DEFAULT 'Account suspended for >3 days',
    suspended_at TIMESTAMP NULL,
    eligible_at TIMESTAMP NULL,
    requested_by_admin_id BIGINT UNSIGNED NULL,
    approved_by_admin_id BIGINT UNSIGNED NULL,
    approved_at TIMESTAMP NULL,
    approval_reason TEXT NULL,
    action_taken ENUM('none', 'purged_with_financials_preserved', 'rejected') NOT NULL DEFAULT 'none',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_del_org (organization_id),
    INDEX idx_del_status (status),
    INDEX idx_del_eligible (eligible_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
