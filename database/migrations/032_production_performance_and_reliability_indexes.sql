-- ==============================================================================
-- Monk IT X AI Chatbot SaaS — Migration 032
-- Production Performance & Reliability Indexes
-- ==============================================================================

-- 1. Automation Queue Optimization & Idempotency Enforcement
ALTER TABLE automation_queue DROP INDEX idx_queue_event_id;
ALTER TABLE automation_queue ADD CONSTRAINT uq_queue_org_event UNIQUE (organization_id, event_id);
ALTER TABLE automation_queue ADD INDEX idx_queue_poll (status, locked_at, next_retry_at);

-- 2. Conversations: Fast SLA audits & high-volume tenant inbox filtering
ALTER TABLE conversations ADD INDEX idx_conv_status_first_resp (status, first_response_at);
ALTER TABLE conversations ADD INDEX idx_conv_bot_status_created (bot_id, status, created_at);

-- 3. Documents: High-performance knowledge document filtering
ALTER TABLE documents ADD INDEX idx_docs_bot_status (bot_id, status);

-- 4. SLA Breaches: Rapid dashboard SLA queries and audits
ALTER TABLE sla_breaches ADD INDEX idx_breaches_org_breached (organization_id, breached_at);

-- 5. Leads: High-performance lead qualification and funnel aggregation
ALTER TABLE leads ADD INDEX idx_leads_bot_score (bot_id, status, lead_score);
