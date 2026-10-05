ALTER TABLE leads
    ADD COLUMN assigned_user_id BIGINT UNSIGNED NULL AFTER status,
    ADD INDEX idx_leads_assigned_user_id (assigned_user_id),
    ADD CONSTRAINT fk_leads_assigned_user
        FOREIGN KEY (assigned_user_id)
        REFERENCES users(id)
        ON DELETE SET NULL;
