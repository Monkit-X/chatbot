-- Migration 025: Admin Notification Reads Tracking
-- Allows super_admin and sub_admin to mark individual or all admin notifications as read.

CREATE TABLE IF NOT EXISTS admin_notification_reads (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    admin_id BIGINT UNSIGNED NOT NULL,
    last_read_at TIMESTAMP NULL DEFAULT NULL,
    read_ids JSON NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_admin_reads (admin_id),
    CONSTRAINT fk_admin_notif_admin FOREIGN KEY (admin_id) REFERENCES admins (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

