-- Migration 034: Step 4 Payment Lifecycle, Replay & Duplicate Invoice Protection

ALTER TABLE `billing_payments`
    MODIFY COLUMN `status` ENUM('created', 'authorized', 'captured', 'failed', 'cancelled', 'refunded')
    NOT NULL DEFAULT 'created';

ALTER TABLE `billing_payments`
    ADD UNIQUE KEY `uq_billing_payments_razorpay_payment` (`razorpay_payment_id`),
    ADD INDEX `idx_payments_org_plan_status` (`organization_id`, `plan_id`, `billing_interval`, `status`, `created_at`);

ALTER TABLE `billing_invoices`
    ADD UNIQUE KEY `uq_billing_invoices_payment_id` (`payment_id`);
