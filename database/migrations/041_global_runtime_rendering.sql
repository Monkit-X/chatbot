-- ============================================================================
-- Migration 041: Global Runtime Rendering System (Cloudflare R2 + MySQL)
-- Stores R2 asset metadata/object keys and global/organization theme configs.
-- ============================================================================

CREATE TABLE IF NOT EXISTS runtime_assets (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NULL DEFAULT NULL,
    uploaded_by_user_id BIGINT UNSIGNED NULL DEFAULT NULL,
    uploaded_by_admin_id BIGINT UNSIGNED NULL DEFAULT NULL,
    asset_type VARCHAR(48) NOT NULL,
    original_filename VARCHAR(255) NOT NULL,
    object_key VARCHAR(512) NOT NULL,
    mime_type VARCHAR(120) NOT NULL,
    size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
    sha256_hash CHAR(64) NOT NULL,
    storage_provider VARCHAR(32) NOT NULL DEFAULT 'cloudflare_r2',
    visibility ENUM('public', 'organization') NOT NULL DEFAULT 'organization',
    status ENUM('active', 'deleted') NOT NULL DEFAULT 'active',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_runtime_assets_object_key (object_key),
    KEY idx_runtime_assets_org_type_status (organization_id, asset_type, status),
    KEY idx_runtime_assets_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS runtime_themes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NULL DEFAULT NULL,
    theme_name VARCHAR(120) NOT NULL DEFAULT 'Default Theme',
    primary_color VARCHAR(16) NOT NULL DEFAULT '#5B3DF5',
    secondary_color VARCHAR(16) NOT NULL DEFAULT '#A78BFA',
    accent_color VARCHAR(16) NOT NULL DEFAULT '#EC4899',
    background_color VARCHAR(16) NOT NULL DEFAULT '#F8FAFC',
    surface_color VARCHAR(16) NOT NULL DEFAULT '#FFFFFF',
    text_color VARCHAR(16) NOT NULL DEFAULT '#0F172A',
    font_family VARCHAR(160) NOT NULL DEFAULT 'Inter, system-ui, -apple-system, sans-serif',
    font_url VARCHAR(512) NULL DEFAULT NULL,
    logo_asset_id BIGINT UNSIGNED NULL DEFAULT NULL,
    favicon_asset_id BIGINT UNSIGNED NULL DEFAULT NULL,
    background_asset_id BIGINT UNSIGNED NULL DEFAULT NULL,
    custom_css MEDIUMTEXT NULL,
    sanitized_html_header MEDIUMTEXT NULL,
    sanitized_html_footer MEDIUMTEXT NULL,
    sanitized_html_banner MEDIUMTEXT NULL,
    is_published TINYINT(1) NOT NULL DEFAULT 1,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    updated_by_admin_id BIGINT UNSIGNED NULL DEFAULT NULL,
    updated_by_user_id BIGINT UNSIGNED NULL DEFAULT NULL,
    published_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_runtime_themes_org (organization_id),
    KEY idx_runtime_themes_published (is_published)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed default global theme row (organization_id IS NULL) if not already present
INSERT INTO runtime_themes (
    organization_id, theme_name, primary_color, secondary_color, accent_color,
    background_color, surface_color, text_color, font_family, is_published, version
)
SELECT NULL, 'Monk IT X Global Theme', '#5B3DF5', '#A78BFA', '#EC4899',
       '#F8FAFC', '#FFFFFF', '#0F172A', 'Inter, system-ui, -apple-system, sans-serif', 1, 1
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM runtime_themes WHERE organization_id IS NULL
);
