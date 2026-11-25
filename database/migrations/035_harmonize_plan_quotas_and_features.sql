-- ==============================================================================
-- Migration: 035_harmonize_plan_quotas_and_features.sql
-- Description: Harmonize Subscription Plan Quotas and Features
-- 
-- Fixes:
-- 1. Free: 1 Agent, 200 Msgs, 1 Team Member, 1 MB Knowledge Base Storage
-- 2. Starter: 2 Agents, 5,000 Msgs, 3 Team Members, 25 MB Knowledge Base Storage
-- 3. Pro: 10 Agents, 25,000 Msgs, 15 Team Members, 250 MB Knowledge Base Storage
-- 4. Enterprise: 50 Agents, 50,000 Msgs, Unlimited Team Members (-1), 1 GB (1024 MB) Storage
-- ==============================================================================

-- 1. Free Plan (3-day / 72-hour trial)
UPDATE `plans` SET
    `max_agents` = 1,
    `monthly_messages_quota` = 200,
    `max_team_members` = 1,
    `kb_storage_limit_mb` = 1,
    `features` = '["1 AI Chatbot Agent", "200 AI Messages/month", "1 Team Member", "1 MB Knowledge Base Storage", "Standard Website Widget", "Community Support"]',
    `updated_at` = NOW()
WHERE `slug` = 'free';

-- 2. Starter Plan
UPDATE `plans` SET
    `max_agents` = 2,
    `monthly_messages_quota` = 5000,
    `max_team_members` = 3,
    `kb_storage_limit_mb` = 25,
    `features` = '["2 AI Chatbot Agents", "5,000 AI Messages/month", "3 Team Members", "25 MB Knowledge Base Storage", "Custom Branding & Widget", "Webhook Integrations", "Standard Support"]',
    `updated_at` = NOW()
WHERE `slug` = 'starter';

-- 3. Pro Plan
UPDATE `plans` SET
    `max_agents` = 10,
    `monthly_messages_quota` = 25000,
    `max_team_members` = 15,
    `kb_storage_limit_mb` = 250,
    `features` = '["10 AI Chatbot Agents", "25,000 AI Messages/month", "15 Team Members", "250 MB Knowledge Base Storage", "Automation Engine & Triggers", "Advanced Analytics & Exports", "Priority Email Support"]',
    `updated_at` = NOW()
WHERE `slug` = 'pro';

-- 4. Enterprise Plan
UPDATE `plans` SET
    `max_agents` = 50,
    `monthly_messages_quota` = 50000,
    `max_team_members` = -1,
    `kb_storage_limit_mb` = 1024,
    `features` = '["50 AI Chatbot Agents", "50,000 AI Messages/month", "Unlimited Team Members", "1 GB Knowledge Base Storage", "Automation Engine & Triggers", "Custom Integrations & REST API", "Business Hours Routing", "24/7 Priority SLA Support"]',
    `updated_at` = NOW()
WHERE `slug` = 'enterprise';
