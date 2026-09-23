ALTER TABLE leads
    ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'NEW' AFTER phone;

CREATE INDEX idx_leads_status
    ON leads(status);
