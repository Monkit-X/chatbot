-- Migration 015: Billing & Subscription Module with Razorpay Gateway Support

-- 1. Subscription Plans Table
CREATE TABLE IF NOT EXISTS `plans` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `slug` VARCHAR(50) NOT NULL UNIQUE,
    `description` TEXT NULL,
    `price_inr` DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    `price_paise` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `billing_interval` ENUM('monthly', 'yearly') NOT NULL DEFAULT 'monthly',
    `max_agents` INT NOT NULL DEFAULT 1, -- -1 for unlimited
    `monthly_messages_quota` INT NOT NULL DEFAULT 500, -- -1 for unlimited
    `max_team_members` INT NOT NULL DEFAULT 2, -- -1 for unlimited
    `kb_storage_limit_mb` INT NOT NULL DEFAULT 10, -- in megabytes, -1 for unlimited
    `features` JSON NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `sort_order` INT NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    INDEX `idx_plans_slug` (`slug`),
    INDEX `idx_plans_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Organization Subscriptions Table
CREATE TABLE IF NOT EXISTS `organization_subscriptions` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `organization_id` BIGINT UNSIGNED NOT NULL,
    `plan_id` BIGINT UNSIGNED NOT NULL,
    `status` ENUM('active', 'past_due', 'canceled', 'incomplete', 'trialing') NOT NULL DEFAULT 'active',
    `current_period_start` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `current_period_end` TIMESTAMP NOT NULL,
    `cancel_at_period_end` TINYINT(1) NOT NULL DEFAULT 0,
    `razorpay_subscription_id` VARCHAR(100) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    UNIQUE KEY `uq_org_subscription` (`organization_id`),
    INDEX `idx_org_subs_status` (`status`),
    INDEX `idx_org_subs_period_end` (`current_period_end`),

    CONSTRAINT `fk_org_subs_organization`
        FOREIGN KEY (`organization_id`)
        REFERENCES `organizations` (`id`)
        ON DELETE CASCADE,

    CONSTRAINT `fk_org_subs_plan`
        FOREIGN KEY (`plan_id`)
        REFERENCES `plans` (`id`)
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Billing Payments / Orders Table
CREATE TABLE IF NOT EXISTS `billing_payments` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `organization_id` BIGINT UNSIGNED NOT NULL,
    `plan_id` BIGINT UNSIGNED NOT NULL,
    `user_id` BIGINT UNSIGNED NULL,
    `razorpay_order_id` VARCHAR(100) NULL,
    `razorpay_payment_id` VARCHAR(100) NULL,
    `razorpay_signature` VARCHAR(255) NULL,
    `amount_paise` BIGINT UNSIGNED NOT NULL,
    `currency` VARCHAR(3) NOT NULL DEFAULT 'INR',
    `status` ENUM('created', 'authorized', 'captured', 'failed', 'refunded') NOT NULL DEFAULT 'created',
    `billing_interval` ENUM('monthly', 'yearly') NOT NULL DEFAULT 'monthly',
    `error_code` VARCHAR(100) NULL,
    `error_description` TEXT NULL,
    `verified_at` TIMESTAMP NULL DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    INDEX `idx_payments_org` (`organization_id`),
    INDEX `idx_payments_plan` (`plan_id`),
    UNIQUE KEY `uq_payments_razorpay_order` (`razorpay_order_id`),
    INDEX `idx_payments_razorpay_payment` (`razorpay_payment_id`),
    INDEX `idx_payments_status` (`status`),

    CONSTRAINT `fk_payments_organization`
        FOREIGN KEY (`organization_id`)
        REFERENCES `organizations` (`id`)
        ON DELETE CASCADE,

    CONSTRAINT `fk_payments_plan`
        FOREIGN KEY (`plan_id`)
        REFERENCES `plans` (`id`)
        ON DELETE RESTRICT,

    CONSTRAINT `fk_payments_user`
        FOREIGN KEY (`user_id`)
        REFERENCES `users` (`id`)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Billing Invoices Table
CREATE TABLE IF NOT EXISTS `billing_invoices` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `organization_id` BIGINT UNSIGNED NOT NULL,
    `payment_id` BIGINT UNSIGNED NULL,
    `invoice_number` VARCHAR(100) NOT NULL UNIQUE,
    `plan_name` VARCHAR(100) NOT NULL,
    `amount_inr` DECIMAL(10, 2) NOT NULL,
    `tax_inr` DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    `total_inr` DECIMAL(10, 2) NOT NULL,
    `currency` VARCHAR(3) NOT NULL DEFAULT 'INR',
    `status` ENUM('paid', 'pending', 'void') NOT NULL DEFAULT 'paid',
    `billing_period_start` TIMESTAMP NULL DEFAULT NULL,
    `billing_period_end` TIMESTAMP NULL DEFAULT NULL,
    `pdf_url` VARCHAR(255) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    INDEX `idx_invoices_org` (`organization_id`),
    INDEX `idx_invoices_payment` (`payment_id`),
    INDEX `idx_invoices_number` (`invoice_number`),

    CONSTRAINT `fk_invoices_organization`
        FOREIGN KEY (`organization_id`)
        REFERENCES `organizations` (`id`)
        ON DELETE CASCADE,

    CONSTRAINT `fk_invoices_payment`
        FOREIGN KEY (`payment_id`)
        REFERENCES `billing_payments` (`id`)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Webhook Logs & Idempotency Table
CREATE TABLE IF NOT EXISTS `billing_webhook_logs` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `event_id` VARCHAR(100) NOT NULL UNIQUE,
    `event_type` VARCHAR(100) NOT NULL,
    `payload` JSON NOT NULL,
    `signature` VARCHAR(255) NULL,
    `status` ENUM('processed', 'ignored', 'failed') NOT NULL DEFAULT 'processed',
    `error_message` TEXT NULL,
    `processed_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    INDEX `idx_billing_webhooks_type` (`event_type`),
    INDEX `idx_billing_webhooks_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Insert Default Subscription Plans
INSERT INTO `plans`
    (`id`, `name`, `slug`, `description`, `price_inr`, `price_paise`, `billing_interval`, `max_agents`, `monthly_messages_quota`, `max_team_members`, `kb_storage_limit_mb`, `features`, `is_active`, `sort_order`)
VALUES
    (1, 'Free', 'free', 'Ideal for testing and single agent deployment', 0.00, 0, 'monthly', 1, 500, 2, 10,
     '["1 AI Chatbot Agent", "500 AI Messages/month", "2 Team Members", "10 MB Knowledge Base Storage", "Standard Website Widget", "Community Support"]', 1, 1),

    (2, 'Starter', 'starter', 'Essential tools for growing teams and startups', 999.00, 99900, 'monthly', 3, 5000, 5, 50,
     '["3 AI Chatbot Agents", "5,000 AI Messages/month", "5 Team Members", "50 MB Knowledge Base Storage", "Custom Branding & Widget", "Webhook Integrations", "Standard Support"]', 1, 2),

    (3, 'Pro', 'pro', 'Advanced AI workflows, automation, and deep analytics', 2499.00, 249900, 'monthly', 10, 25000, 15, 250,
     '["10 AI Chatbot Agents", "25,000 AI Messages/month", "15 Team Members", "250 MB Knowledge Base Storage", "Automation Engine & Triggers", "Advanced Analytics & Exports", "Priority Email Support"]', 1, 3),

    (4, 'Enterprise', 'enterprise', 'Unlimited scale, custom security, and dedicated API capacity', 7999.00, 799900, 'monthly', -1, 100000, -1, 1024,
     '["Unlimited AI Agents", "100,000 AI Messages/month", "Unlimited Team Members", "1 GB Knowledge Base Storage", "Custom Integrations & REST API", "Business Hours Routing", "24/7 Priority SLA Support"]', 1, 4)
ON DUPLICATE KEY UPDATE
    `name` = VALUES(`name`),
    `description` = VALUES(`description`),
    `price_inr` = VALUES(`price_inr`),
    `price_paise` = VALUES(`price_paise`),
    `max_agents` = VALUES(`max_agents`),
    `monthly_messages_quota` = VALUES(`monthly_messages_quota`),
    `max_team_members` = VALUES(`max_team_members`),
    `kb_storage_limit_mb` = VALUES(`kb_storage_limit_mb`),
    `features` = VALUES(`features`),
    `is_active` = VALUES(`is_active`),
    `sort_order` = VALUES(`sort_order`);

-- 7. Backfill Existing Organizations with Active Free Plan Subscriptions (1 Year Validity)
INSERT INTO `organization_subscriptions` (`organization_id`, `plan_id`, `status`, `current_period_start`, `current_period_end`, `cancel_at_period_end`)
SELECT
    o.id,
    1,
    'active',
    NOW(),
    DATE_ADD(NOW(), INTERVAL 1 YEAR),
    0
FROM `organizations` o
WHERE NOT EXISTS (
    SELECT 1 FROM `organization_subscriptions` os WHERE os.organization_id = o.id
);
