-- Migration 036: Add dynamic GST configuration to plans and preserve historical tax rate in billing_invoices
-- Monk IT X AI Chatbot SaaS

-- 1. Add gst_rate_percent to plans table
ALTER TABLE plans
    ADD COLUMN gst_rate_percent DECIMAL(5,2) NOT NULL DEFAULT 18.00 AFTER yearly_price_paise;

-- 2. Add tax_rate_percent to billing_invoices table to record the tax rate charged at invoice creation
ALTER TABLE billing_invoices
    ADD COLUMN tax_rate_percent DECIMAL(5,2) NOT NULL DEFAULT 18.00 AFTER amount_inr;

-- 3. Set default GST rate on paid plans (18.00) and Free plan (0.00)
UPDATE plans SET gst_rate_percent = 18.00 WHERE slug IN ('starter', 'pro', 'enterprise');
UPDATE plans SET gst_rate_percent = 0.00 WHERE slug = 'free';

-- 4. Ensure existing historical invoices have tax_rate_percent = 18.00
UPDATE billing_invoices SET tax_rate_percent = 18.00 WHERE tax_rate_percent IS NULL;
