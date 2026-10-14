CREATE TABLE IF NOT EXISTS contacts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    organization_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(255) NULL,
    email VARCHAR(255) NULL,
    phone VARCHAR(50) NULL,
    normalized_email VARCHAR(255) NULL,
    normalized_phone VARCHAR(50) NULL,
    source VARCHAR(255) NULL,
    first_seen_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    last_seen_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    metadata JSON NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    INDEX idx_contacts_organization_id (organization_id),
    INDEX idx_contacts_org_normalized_email (organization_id, normalized_email),
    INDEX idx_contacts_org_normalized_phone (organization_id, normalized_phone),

    CONSTRAINT fk_contacts_organization
        FOREIGN KEY (organization_id)
        REFERENCES organizations(id)
        ON DELETE CASCADE
);

ALTER TABLE leads
    ADD COLUMN contact_id BIGINT UNSIGNED NULL AFTER bot_id;

ALTER TABLE leads
    ADD INDEX idx_leads_contact_id (contact_id);

ALTER TABLE leads
    ADD CONSTRAINT fk_leads_contact
        FOREIGN KEY (contact_id)
        REFERENCES contacts(id)
        ON DELETE SET NULL;
