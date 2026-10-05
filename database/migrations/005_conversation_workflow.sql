ALTER TABLE conversations
    ADD COLUMN status ENUM('open', 'resolved')
        NOT NULL DEFAULT 'open'
        AFTER title,

    ADD COLUMN assigned_user_id BIGINT UNSIGNED NULL
        AFTER status,

    ADD COLUMN resolved_at TIMESTAMP NULL
        AFTER assigned_user_id,

    ADD COLUMN resolved_by BIGINT UNSIGNED NULL
        AFTER resolved_at;

ALTER TABLE conversations
    ADD INDEX idx_conversations_status (status);

ALTER TABLE conversations
    ADD INDEX idx_conversations_assigned_user_id (assigned_user_id);

ALTER TABLE conversations
    ADD CONSTRAINT fk_conversations_assigned_user
        FOREIGN KEY (assigned_user_id)
        REFERENCES users(id)
        ON DELETE SET NULL;

ALTER TABLE conversations
    ADD CONSTRAINT fk_conversations_resolved_by
        FOREIGN KEY (resolved_by)
        REFERENCES users(id)
        ON DELETE SET NULL;
