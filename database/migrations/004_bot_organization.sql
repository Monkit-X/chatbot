ALTER TABLE bots
    ADD COLUMN organization_id BIGINT UNSIGNED NULL AFTER id;

UPDATE bots
SET organization_id = 1
WHERE id = 1;

ALTER TABLE bots
    MODIFY COLUMN organization_id BIGINT UNSIGNED NOT NULL;

ALTER TABLE bots
    ADD INDEX idx_bots_organization_id (organization_id);

ALTER TABLE bots
    ADD CONSTRAINT fk_bots_organization
        FOREIGN KEY (organization_id)
        REFERENCES organizations(id)
        ON DELETE CASCADE;
