-- ==============================================================================
-- Migration 037: Add Financial Snapshot to Billing Payments
-- ==============================================================================
-- Schema versioning & scoped cohort financial snapshot classification:
-- 1. ADD financial snapshot columns (base_amount_paise, tax_paise, gst_rate_percent, financial_snapshot_version)
-- 2. CREATE composite index on (financial_snapshot_version, status)
-- 3. CLASSIFY historical 83 captured payments (id <= 644) via linked billing_invoices:
--    - 23 mathematically consistent Convention 2 invoices -> 'v1_inclusive_invoiced'
--    - 60 mathematically contradictory Convention 1 invoices -> 'legacy_captured_needs_reconciliation'
-- 4. CLASSIFY historical 260 legacy uncaptured checkouts (id <= 644) -> 'v1_untracked_pre_migration'
-- 5. CLASSIFY post-cutover captured payments (id > 644) with verified exclusive evidence -> 'v2_exclusive'
-- 6. CREATE temporary assertion table with strict CHECK constraint (Runner-compatible fail-fast gate)
-- 7. EVALUATE and INSERT invariant verification result (triggers fatal CHECK violation on breach)
-- 8. DROP temporary assertion table
-- ==============================================================================

-- Statement 1: Schema extension for immutable financial snapshots
ALTER TABLE billing_payments
ADD COLUMN base_amount_paise BIGINT UNSIGNED NULL DEFAULT NULL AFTER currency,
ADD COLUMN tax_paise BIGINT UNSIGNED NULL DEFAULT NULL AFTER base_amount_paise,
ADD COLUMN gst_rate_percent DECIMAL(5,2) NULL DEFAULT NULL AFTER tax_paise,
ADD COLUMN financial_snapshot_version VARCHAR(64) NOT NULL DEFAULT 'legacy_unconfirmed' AFTER gst_rate_percent;

-- Statement 2: Composite index for snapshot-aware queries and state guards
CREATE INDEX idx_billing_payments_snapshot_status ON billing_payments (financial_snapshot_version, status);

-- Statement 3: Classify all 83 historical captured payments (id <= 644) linked to historical paid invoices
UPDATE billing_payments bp
JOIN billing_invoices bi ON bi.payment_id = bp.id
SET 
    bp.financial_snapshot_version = CASE
        WHEN CAST(ROUND(bi.amount_inr * 100) AS UNSIGNED) + CAST(ROUND(bi.tax_inr * 100) AS UNSIGNED) = bp.amount_paise
         AND CAST(ROUND(bi.total_inr * 100) AS UNSIGNED) = bp.amount_paise
         AND ABS((bi.amount_inr + bi.tax_inr) - bi.total_inr) < 0.01
        THEN 'v1_inclusive_invoiced'
        ELSE 'legacy_captured_needs_reconciliation'
    END,
    bp.base_amount_paise = CASE
        WHEN CAST(ROUND(bi.amount_inr * 100) AS UNSIGNED) + CAST(ROUND(bi.tax_inr * 100) AS UNSIGNED) = bp.amount_paise
         AND CAST(ROUND(bi.total_inr * 100) AS UNSIGNED) = bp.amount_paise
         AND ABS((bi.amount_inr + bi.tax_inr) - bi.total_inr) < 0.01
        THEN CAST(ROUND(bi.amount_inr * 100) AS UNSIGNED)
        ELSE NULL
    END,
    bp.tax_paise = CASE
        WHEN CAST(ROUND(bi.amount_inr * 100) AS UNSIGNED) + CAST(ROUND(bi.tax_inr * 100) AS UNSIGNED) = bp.amount_paise
         AND CAST(ROUND(bi.total_inr * 100) AS UNSIGNED) = bp.amount_paise
         AND ABS((bi.amount_inr + bi.tax_inr) - bi.total_inr) < 0.01
        THEN CAST(ROUND(bi.tax_inr * 100) AS UNSIGNED)
        ELSE NULL
    END,
    bp.gst_rate_percent = CASE
        WHEN bi.tax_rate_percent IS NOT NULL AND bi.tax_rate_percent >= 0
        THEN bi.tax_rate_percent
        ELSE NULL
    END
WHERE bp.id <= 644
  AND bp.status = 'captured';

-- Statement 4: Classify all historical uncaptured checkouts (id <= 644)
UPDATE billing_payments
SET financial_snapshot_version = 'v1_untracked_pre_migration',
    base_amount_paise = NULL,
    tax_paise = NULL,
    gst_rate_percent = NULL
WHERE id <= 644
  AND status IN ('created', 'failed', 'cancelled')
  AND financial_snapshot_version = 'legacy_unconfirmed';

-- Statement 5: Classify post-cutover captured checkouts (id > 644) with verified exclusive snapshot evidence
UPDATE billing_payments bp
JOIN billing_invoices bi ON bi.payment_id = bp.id
SET 
    bp.financial_snapshot_version = 'v2_exclusive',
    bp.base_amount_paise = CAST(ROUND(bi.amount_inr * 100) AS UNSIGNED),
    bp.tax_paise = CAST(ROUND(bi.tax_inr * 100) AS UNSIGNED),
    bp.gst_rate_percent = bi.tax_rate_percent
WHERE bp.id > 644
  AND bp.status = 'captured'
  AND bi.status = 'paid'
  AND bi.tax_rate_percent IS NOT NULL
  AND bi.tax_rate_percent >= 0.00
  AND bi.tax_rate_percent <= 100.00
  AND CAST(ROUND(bi.amount_inr * 100) AS UNSIGNED) + CAST(ROUND(bi.tax_inr * 100) AS UNSIGNED) = bp.amount_paise
  AND CAST(ROUND(bi.total_inr * 100) AS UNSIGNED) = bp.amount_paise
  AND ABS((bi.amount_inr + bi.tax_inr) - bi.total_inr) < 0.01;

-- Statement 6: Create session-scoped assertion table with strict check constraint (Runner-compatible fail-fast gate)
CREATE TEMPORARY TABLE IF NOT EXISTS _migration_037_assertion_gate (
    gate_id INT PRIMARY KEY,
    gate_status VARCHAR(64) NOT NULL,
    failure_reason VARCHAR(255) NULL,
    CONSTRAINT chk_m037_invariants_pass CHECK (gate_status = 'ALL_INVARIANTS_PASSED')
) ENGINE=InnoDB;

-- Statement 7: Fail-Fast Fatal Assertion Guard (Violates CHECK constraint if any invariant fails)
INSERT INTO _migration_037_assertion_gate (gate_id, gate_status, failure_reason)
VALUES (
    1,
    CASE 
        -- 1. Global taxonomy, status consistency, and row-level mathematical invariants
        WHEN EXISTS (
            SELECT 1 FROM billing_payments bp
            WHERE bp.financial_snapshot_version IS NULL
               OR bp.financial_snapshot_version = 'legacy_unconfirmed'
               OR bp.financial_snapshot_version NOT IN ('v1_inclusive_invoiced', 'legacy_captured_needs_reconciliation', 'v1_untracked_pre_migration', 'v2_exclusive', 'reconciled_admin_authorized')
               -- Historical uncaptured must be v1_untracked_pre_migration with NULL base/tax/rate
               OR (bp.id <= 644 AND bp.status IN ('created', 'failed', 'cancelled') AND (bp.financial_snapshot_version != 'v1_untracked_pre_migration' OR bp.base_amount_paise IS NOT NULL OR bp.tax_paise IS NOT NULL OR bp.gst_rate_percent IS NOT NULL))
               -- Historical captured must be v1_inclusive_invoiced or legacy_captured_needs_reconciliation
               OR (bp.id <= 644 AND bp.status = 'captured' AND bp.financial_snapshot_version NOT IN ('v1_inclusive_invoiced', 'legacy_captured_needs_reconciliation'))
               -- Historical quarantine must have NULL base/tax
               OR (bp.financial_snapshot_version = 'legacy_captured_needs_reconciliation' AND (bp.base_amount_paise IS NOT NULL OR bp.tax_paise IS NOT NULL))
               -- v1_inclusive_invoiced must be captured and have valid math base + tax = amount
               OR (bp.financial_snapshot_version = 'v1_inclusive_invoiced' AND (bp.status != 'captured' OR bp.base_amount_paise IS NULL OR bp.tax_paise IS NULL OR bp.gst_rate_percent IS NULL OR (bp.base_amount_paise + bp.tax_paise) != bp.amount_paise OR bp.tax_paise != CAST(ROUND(bp.base_amount_paise * (bp.gst_rate_percent / 100.0)) AS UNSIGNED)))
               -- v2_exclusive: valid across all lifecycle statuses (created, captured, failed, cancelled) with immutable non-null base/tax/rate
               OR (bp.financial_snapshot_version = 'v2_exclusive' AND (bp.base_amount_paise IS NULL OR bp.tax_paise IS NULL OR bp.gst_rate_percent IS NULL OR (bp.base_amount_paise + bp.tax_paise) != bp.amount_paise OR bp.tax_paise != CAST(ROUND(bp.base_amount_paise * (bp.gst_rate_percent / 100.0)) AS UNSIGNED)))
               -- GST rate bounds (where populated)
               OR (bp.gst_rate_percent IS NOT NULL AND (bp.gst_rate_percent < 0.00 OR bp.gst_rate_percent > 100.00))
        ) THEN 'FAIL_ROW_INVARIANTS'

        -- 2. Invoice Relationship Integrity
        WHEN EXISTS (
            SELECT 1 FROM billing_invoices bi
            LEFT JOIN billing_payments bp ON bp.id = bi.payment_id
            WHERE bp.id IS NULL OR bp.status != 'captured'
        ) THEN 'FAIL_ORPHAN_INVOICE'
        WHEN EXISTS (
            SELECT payment_id FROM billing_invoices GROUP BY payment_id HAVING COUNT(*) > 1
        ) THEN 'FAIL_DUPLICATE_INVOICE'
        WHEN EXISTS (
            SELECT 1 FROM billing_invoices WHERE amount_inr < 0 OR tax_inr < 0 OR total_inr < 0
        ) THEN 'FAIL_NEGATIVE_INVOICE_AMOUNT'

        -- 3. Historical Cohort Bounds (id <= 644)
        WHEN (SELECT COUNT(*) FROM billing_payments WHERE id <= 644) != 343 THEN 'FAIL_HIST_PAYMENT_COUNT_MISMATCH'
        WHEN (SELECT COUNT(*) FROM billing_invoices WHERE payment_id <= 644) != 83 THEN 'FAIL_HIST_INVOICE_COUNT_MISMATCH'
        WHEN (SELECT COUNT(*) FROM billing_payments WHERE id <= 644 AND financial_snapshot_version = 'v1_inclusive_invoiced') != 23 THEN 'FAIL_HIST_RECOVERABLE_COUNT_MISMATCH'
        WHEN (SELECT COUNT(*) FROM billing_payments WHERE id <= 644 AND financial_snapshot_version = 'legacy_captured_needs_reconciliation') != 60 THEN 'FAIL_HIST_RECONCILE_COUNT_MISMATCH'
        WHEN (SELECT COUNT(*) FROM billing_payments WHERE id <= 644 AND financial_snapshot_version = 'v1_untracked_pre_migration') != 260 THEN 'FAIL_HIST_UNTRACKED_COUNT_MISMATCH'

        -- 4. Post-Cutover Cohort Bounds (id > 644)
        WHEN (SELECT COUNT(*) FROM billing_payments WHERE id > 644) != 1 THEN 'FAIL_POST_PAYMENT_COUNT_MISMATCH'
        WHEN (SELECT COUNT(*) FROM billing_invoices WHERE payment_id > 644) != 1 THEN 'FAIL_POST_INVOICE_COUNT_MISMATCH'
        WHEN (SELECT COUNT(*) FROM billing_payments WHERE id > 644 AND financial_snapshot_version = 'v2_exclusive') != 1 THEN 'FAIL_POST_V2_COUNT_MISMATCH'
        WHEN NOT EXISTS (
            SELECT 1 FROM billing_payments bp 
            WHERE bp.id = 645 
              AND bp.financial_snapshot_version = 'v2_exclusive' 
              AND bp.status = 'captured' 
              AND bp.amount_paise = 294882 
              AND bp.base_amount_paise = 249900 
              AND bp.tax_paise = 44982 
              AND bp.gst_rate_percent = 18.00
        ) THEN 'FAIL_PAYMENT_645_SANITY_CHECK'

        -- 5. Captured v2 Invoice Agreement
        WHEN EXISTS (
            SELECT 1 FROM billing_payments bp
            JOIN billing_invoices bi ON bi.payment_id = bp.id
            WHERE bp.financial_snapshot_version = 'v2_exclusive'
              AND bp.status = 'captured'
              AND (
                  bi.status != 'paid'
                  OR CAST(ROUND(bi.amount_inr * 100) AS UNSIGNED) != bp.base_amount_paise
                  OR CAST(ROUND(bi.tax_inr * 100) AS UNSIGNED) != bp.tax_paise
                  OR CAST(ROUND(bi.total_inr * 100) AS UNSIGNED) != bp.amount_paise
                  OR bi.tax_rate_percent != bp.gst_rate_percent
              )
        ) THEN 'FAIL_V2_INVOICE_DISAGREEMENT'

        -- All invariants verified successfully
        ELSE 'ALL_INVARIANTS_PASSED'
    END,
    'Assertion evaluation completed'
);

-- Statement 8: Drop temporary assertion gate
DROP TEMPORARY TABLE IF EXISTS _migration_037_assertion_gate;
