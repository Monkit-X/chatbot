CREATE TABLE IF NOT EXISTS organizations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    name VARCHAR(255) NOT NULL,
    slug VARCHAR(255) NOT NULL UNIQUE,

    status ENUM('active','suspended') NOT NULL DEFAULT 'active',

    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    name VARCHAR(255) NOT NULL,
    email VARCHAR(255) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,

    status ENUM('active','inactive','invited')
        NOT NULL DEFAULT 'active',

    last_login_at TIMESTAMP NULL DEFAULT NULL,

    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    INDEX idx_users_status (status)
);


CREATE TABLE IF NOT EXISTS roles (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    name VARCHAR(100) NOT NULL UNIQUE,
    description VARCHAR(255) NULL,

    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS permissions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    permission_key VARCHAR(150) NOT NULL UNIQUE,
    description VARCHAR(255) NULL,

    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS organization_members (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    organization_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    role_id BIGINT UNSIGNED NOT NULL,

    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    UNIQUE KEY uq_organization_user (
        organization_id,
        user_id
    ),

    INDEX idx_members_user (
        user_id
    ),

    INDEX idx_members_role (
        role_id
    ),

    CONSTRAINT fk_members_organization
        FOREIGN KEY (organization_id)
        REFERENCES organizations(id)
        ON DELETE CASCADE,

    CONSTRAINT fk_members_user
        FOREIGN KEY (user_id)
        REFERENCES users(id)
        ON DELETE CASCADE,

    CONSTRAINT fk_members_role
        FOREIGN KEY (role_id)
        REFERENCES roles(id)
        ON DELETE RESTRICT
);


CREATE TABLE IF NOT EXISTS role_permissions (
    role_id BIGINT UNSIGNED NOT NULL,
    permission_id BIGINT UNSIGNED NOT NULL,

    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (
        role_id,
        permission_id
    ),

    CONSTRAINT fk_role_permissions_role
        FOREIGN KEY (role_id)
        REFERENCES roles(id)
        ON DELETE CASCADE,

    CONSTRAINT fk_role_permissions_permission
        FOREIGN KEY (permission_id)
        REFERENCES permissions(id)
        ON DELETE CASCADE
);


CREATE TABLE IF NOT EXISTS audit_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    organization_id BIGINT UNSIGNED NULL,
    user_id BIGINT UNSIGNED NULL,

    action VARCHAR(100) NOT NULL,
    resource_type VARCHAR(100) NULL,
    resource_id BIGINT UNSIGNED NULL,

    metadata JSON NULL,

    ip_address VARCHAR(45) NULL,
    user_agent TEXT NULL,

    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    INDEX idx_audit_organization (
        organization_id
    ),

    INDEX idx_audit_user (
        user_id
    ),

    INDEX idx_audit_action (
        action
    ),

    INDEX idx_audit_created_at (
        created_at
    ),

    CONSTRAINT fk_audit_organization
        FOREIGN KEY (organization_id)
        REFERENCES organizations(id)
        ON DELETE SET NULL,

    CONSTRAINT fk_audit_user
        FOREIGN KEY (user_id)
        REFERENCES users(id)
        ON DELETE SET NULL
);


INSERT IGNORE INTO roles
    (name, description)
VALUES
    ('Owner', 'Full control of the organization'),
    ('Admin', 'Administrative control of the organization'),
    ('Manager', 'Manage operational resources'),
    ('Agent', 'Handle conversations and leads'),
    ('Viewer', 'Read-only access');


INSERT IGNORE INTO permissions
    (permission_key, description)
VALUES
    ('dashboard.view', 'View organization dashboard'),

    ('agents.view', 'View AI agents'),
    ('agents.create', 'Create AI agents'),
    ('agents.update', 'Update AI agents'),
    ('agents.delete', 'Delete AI agents'),

    ('knowledge.view', 'View knowledge base'),
    ('knowledge.create', 'Upload and create knowledge'),
    ('knowledge.update', 'Update knowledge'),
    ('knowledge.delete', 'Delete knowledge'),

    ('conversations.view', 'View conversations'),
    ('conversations.manage', 'Manage conversations'),

    ('leads.view', 'View leads'),
    ('leads.create', 'Create leads'),
    ('leads.update', 'Update leads'),
    ('leads.delete', 'Delete leads'),

    ('team.view', 'View organization team'),
    ('team.manage', 'Manage organization team'),

    ('analytics.view', 'View analytics'),

    ('integrations.view', 'View integrations'),
    ('integrations.manage', 'Manage integrations'),

    ('billing.view', 'View billing'),
    ('billing.manage', 'Manage billing'),

    ('settings.view', 'View organization settings'),
    ('settings.manage', 'Manage organization settings');


INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT
    r.id,
    p.id
FROM roles r
CROSS JOIN permissions p
WHERE r.name = 'Owner';


INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT
    r.id,
    p.id
FROM roles r
JOIN permissions p
WHERE r.name = 'Admin'
AND p.permission_key NOT IN (
    'billing.manage'
);


INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT
    r.id,
    p.id
FROM roles r
JOIN permissions p
WHERE r.name = 'Manager'
AND p.permission_key IN (
    'dashboard.view',
    'agents.view',
    'agents.create',
    'agents.update',
    'knowledge.view',
    'knowledge.create',
    'knowledge.update',
    'conversations.view',
    'conversations.manage',
    'leads.view',
    'leads.create',
    'leads.update',
    'analytics.view',
    'integrations.view'
);


INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT
    r.id,
    p.id
FROM roles r
JOIN permissions p
WHERE r.name = 'Agent'
AND p.permission_key IN (
    'dashboard.view',
    'conversations.view',
    'conversations.manage',
    'leads.view',
    'leads.create',
    'leads.update'
);


INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT
    r.id,
    p.id
FROM roles r
JOIN permissions p
WHERE r.name = 'Viewer'
AND p.permission_key IN (
    'dashboard.view',
    'agents.view',
    'knowledge.view',
    'conversations.view',
    'leads.view',
    'analytics.view'
);
