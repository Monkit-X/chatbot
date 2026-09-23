CREATE TABLE IF NOT EXISTS admin_bots (
    admin_id BIGINT UNSIGNED NOT NULL,
    bot_id BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (admin_id, bot_id),

    INDEX idx_admin_bots_bot_id (bot_id),

    FOREIGN KEY (admin_id)
        REFERENCES admins(id)
        ON DELETE CASCADE,

    FOREIGN KEY (bot_id)
        REFERENCES bots(id)
        ON DELETE CASCADE
);
