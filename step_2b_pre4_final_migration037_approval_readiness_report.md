# STEP 2B-PRE4 — Final Snapshot Schema, Reconciliation Assertions & Refund Persistence Audit Report

**Project:** Monk IT X AI Chatbot SaaS  
**Date:** November 19, 2026  
**Status:** READ-ONLY AUDIT & DESIGN CORRECTION ONLY (Zero Database or Code Changes Applied — Awaiting Approval)

---

## 1. Resolution of All Approval Blockers

### Blocker 1: Critical Snapshot Version Column Length
- **The Issue in PRE3:** The proposed column definition was `financial_snapshot_version VARCHAR(32)`. However, the proposed reconciliation version string:
  `legacy_captured_needs_reconciliation`
  is **36 characters long** (`strlen === 36`). Attempting to insert this value into `VARCHAR(32)` would trigger MySQL strict error `ERROR 1406 (22001): Data too long for column 'financial_snapshot_version' at row 1`, crashing payment capture and webhook handling.
- **Enumeration of All Snapshot Version Strings:**
  1. `v1_inclusive_invoiced` — 21 chars
  2. `legacy_unconfirmed` — 18 chars
  3. `legacy_captured_needs_reconciliation` — **36 chars (Current Maximum)**
  4. `reconciled_admin_authorized` — 27 chars
  5. `legacy_captured_refunded` — 24 chars
  6. `v2_exclusive` — 12 chars
  7. *Future headroom string (e.g., `v2_exclusive_reconciled_admin_authorized`)* — up to 42 chars
- **Corrected Column Definition:**
  `financial_snapshot_version VARCHAR(64) NOT NULL DEFAULT 'legacy_unconfirmed'`
- **Headroom & Performance Analysis:**
  - 64 characters safely accommodates the 36-character maximum with 28 characters of future namespace headroom.
  - In MySQL InnoDB (`utf8mb4`), a `VARCHAR(64)` uses a single 1-byte length prefix ($< 255$ bytes) and allocates only the exact bytes required for each string.
  - The composite index `(financial_snapshot_version, status)` consumes at most 257 bytes ($64 \times 4 + 1$), remaining far below InnoDB’s 3,072-byte limit.
- **Compatibility Audit:**
  A scan across `app/`, `public/`, and `database/` confirmed that `financial_snapshot_version` does not exist anywhere in legacy PHP code, database tables, or ENUM definitions. Setting it to `VARCHAR(64)` introduces zero conflicts.

---

### Blocker 2: Correct Captured-Payment Invoice Assertions
- **The Issue in PRE3:** The query:
  `WHERE p.status = 'captured' AND i.id IS NULL`
  incorrectly flagged payments in `legacy_captured_needs_reconciliation` as violations. In this state, the customer's funds were captured by Razorpay, but the payment is intentionally held in a review queue without an invoice to prevent generating unconfirmed financial records.
- **Invoice Requirement Rules Across Payment Versions:**
  | Version / Status | Payment Status | Invoice Expected? | Rationale |
  |---|---|---|---|
  | `v1_inclusive_invoiced` | `captured` | **YES** | Historical invoiced payments (must equal baseline 83). |
  | `v2_exclusive` (finalized) | `captured` | **YES** | Modern exclusive checkouts completed via callback/webhook. |
  | `reconciled_admin_authorized` | `captured` | **YES** | Admin manually resolved and authorized plan activation. |
  | `legacy_captured_needs_reconciliation` | `captured` | **NO** | Held in queue; subscription not active; no invoice issued. |
  | `legacy_unconfirmed` | `created` / `failed` | **NO** | Abandoned/failed checkouts; no capture; no invoice. |
  | `legacy_captured_refunded` | `refunded` | **NO** | Pre-activation refund; no invoice was ever issued. |
- **Decoupled Assertions:** Missing invoices on finalized payments and premature invoices on held payments are now audited via independent, mutually exclusive queries.

---

### Blocker 3: Complete Refund Persistence Design
- **Audit of Existing Infrastructure:**
  - `billing_payments`: `status` ENUM has `'refunded'`, but lacks `razorpay_refund_id` and has no fields to track refund lifecycle stages.
  - `RazorpayClient.php`: Contains no refund methods (`createRefund`, `fetchRefund`).
  - `BillingService::processWebhook()`: Ignores all `refund.*` events (`default: outcomeStatus = 'ignored'`).
- **Hazard:** Razorpay’s `POST /v1/payments/{id}/refund` returns HTTP 200 with status `"pending"` or `"processed"`. Treating HTTP 200 as an immediate confirmation marks the payment as refunded before the banking rail settles the funds. If the refund subsequently fails (`refund.failed`), platform accounting will permanently diverge from bank reality.
- **Architectural Decision (Table vs. Column):**
  - **Selected Pattern:** Add `razorpay_refund_id VARCHAR(100) NULL DEFAULT NULL` to `billing_payments` in Migration 037 as the authoritative confirmed refund identifier.
  - When the Super Admin refund workflow is implemented (future step), track the multi-stage lifecycle using a dedicated `billing_refunds` audit table or dedicated status fields, ensuring that `billing_payments.status` transitions to `'refunded'` **only upon authoritative settlement confirmation** (`status === 'processed'` or `refund.processed` webhook).

---

### Blocker 4: Deployment and Migration Race Safety
- **Race Condition Analyzed:** A customer opens checkout at $T_0$, enters credit card details at $T_1$ while Migration 037 executes, and Razorpay captures funds at $T_2$.
- **Mitigation Architecture:**
  - Order at $T_0$ was initialized as `legacy_unconfirmed`.
  - When capture arrives at $T_2$, the backend detects `financial_snapshot_version !== 'v2_exclusive'`.
  - Rather than discarding the payment or marking it failed, the backend records `razorpay_payment_id`, sets `status = 'captured'`, and sets `financial_snapshot_version = 'legacy_captured_needs_reconciliation'`.
  - Because our corrected invoice assertions exclude `legacy_captured_needs_reconciliation`, this race condition does not cause false invoice violation alerts or break migration assertions.

---

## 2. Complete Proposed Migration 037 SQL

```sql
-- Migration 037: Add financial snapshot and refund columns to billing_payments (Hardened & Idempotent)
-- Monk IT X AI Chatbot SaaS

-- ============================================================================
-- 1. Conditionally add base_amount_paise with exact definition check
-- ============================================================================
SET @col_count = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments' AND COLUMN_NAME = 'base_amount_paise');
SET @col_match = (
    SELECT COUNT(*) FROM information_schema.COLUMNS 
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments' AND COLUMN_NAME = 'base_amount_paise'
      AND COLUMN_TYPE = 'bigint unsigned' AND IS_NULLABLE = 'YES' AND COLUMN_DEFAULT IS NULL AND EXTRA = ''
);
SET @ddl = CASE 
    WHEN @col_count = 0 THEN 'ALTER TABLE billing_payments ADD COLUMN base_amount_paise BIGINT UNSIGNED NULL DEFAULT NULL AFTER amount_paise'
    WHEN @col_count = 1 AND @col_match = 1 THEN 'SELECT 1'
    ELSE 'SELECT * FROM ERROR_column_definition_mismatch_base_amount_paise'
END;
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================================
-- 2. Conditionally add tax_paise with exact definition check
-- ============================================================================
SET @col_count = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments' AND COLUMN_NAME = 'tax_paise');
SET @col_match = (
    SELECT COUNT(*) FROM information_schema.COLUMNS 
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments' AND COLUMN_NAME = 'tax_paise'
      AND COLUMN_TYPE = 'bigint unsigned' AND IS_NULLABLE = 'YES' AND COLUMN_DEFAULT IS NULL AND EXTRA = ''
);
SET @ddl = CASE 
    WHEN @col_count = 0 THEN 'ALTER TABLE billing_payments ADD COLUMN tax_paise BIGINT UNSIGNED NULL DEFAULT NULL AFTER base_amount_paise'
    WHEN @col_count = 1 AND @col_match = 1 THEN 'SELECT 1'
    ELSE 'SELECT * FROM ERROR_column_definition_mismatch_tax_paise'
END;
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================================
-- 3. Conditionally add gst_rate_percent with exact definition check
-- ============================================================================
SET @col_count = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments' AND COLUMN_NAME = 'gst_rate_percent');
SET @col_match = (
    SELECT COUNT(*) FROM information_schema.COLUMNS 
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments' AND COLUMN_NAME = 'gst_rate_percent'
      AND COLUMN_TYPE = 'decimal(5,2)' AND IS_NULLABLE = 'YES' AND COLUMN_DEFAULT IS NULL AND EXTRA = ''
);
SET @ddl = CASE 
    WHEN @col_count = 0 THEN 'ALTER TABLE billing_payments ADD COLUMN gst_rate_percent DECIMAL(5,2) NULL DEFAULT NULL AFTER tax_paise'
    WHEN @col_count = 1 AND @col_match = 1 THEN 'SELECT 1'
    ELSE 'SELECT * FROM ERROR_column_definition_mismatch_gst_rate_percent'
END;
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================================
-- 4. Conditionally add financial_snapshot_version with exact definition check (VARCHAR(64))
-- ============================================================================
SET @col_count = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments' AND COLUMN_NAME = 'financial_snapshot_version');
SET @col_match = (
    SELECT COUNT(*) FROM information_schema.COLUMNS 
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments' AND COLUMN_NAME = 'financial_snapshot_version'
      AND COLUMN_TYPE = 'varchar(64)' AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT = 'legacy_unconfirmed' AND EXTRA = ''
);
SET @ddl = CASE 
    WHEN @col_count = 0 THEN 'ALTER TABLE billing_payments ADD COLUMN financial_snapshot_version VARCHAR(64) NOT NULL DEFAULT ''legacy_unconfirmed'' AFTER gst_rate_percent'
    WHEN @col_count = 1 AND @col_match = 1 THEN 'SELECT 1'
    ELSE 'SELECT * FROM ERROR_column_definition_mismatch_financial_snapshot_version'
END;
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================================
-- 5. Conditionally add razorpay_refund_id with exact definition check
-- ============================================================================
SET @col_count = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments' AND COLUMN_NAME = 'razorpay_refund_id');
SET @col_match = (
    SELECT COUNT(*) FROM information_schema.COLUMNS 
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments' AND COLUMN_NAME = 'razorpay_refund_id'
      AND COLUMN_TYPE = 'varchar(100)' AND IS_NULLABLE = 'YES' AND COLUMN_DEFAULT IS NULL AND EXTRA = ''
);
SET @ddl = CASE 
    WHEN @col_count = 0 THEN 'ALTER TABLE billing_payments ADD COLUMN razorpay_refund_id VARCHAR(100) NULL DEFAULT NULL AFTER financial_snapshot_version'
    WHEN @col_count = 1 AND @col_match = 1 THEN 'SELECT 1'
    ELSE 'SELECT * FROM ERROR_column_definition_mismatch_razorpay_refund_id'
END;
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================================
-- 6. Conditionally add safety index with exact definition check
-- ============================================================================
SET @idx_count = (SELECT COUNT(DISTINCT INDEX_NAME) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments' AND INDEX_NAME = 'idx_billing_payments_snapshot_status');
SET @idx_match = (
    SELECT COUNT(*) FROM information_schema.STATISTICS 
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments' AND INDEX_NAME = 'idx_billing_payments_snapshot_status'
      AND NON_UNIQUE = 1
      AND INDEX_TYPE = 'BTREE'
      AND IS_VISIBLE = 'YES'
      AND SUB_PART IS NULL
      AND (
          (SEQ_IN_INDEX = 1 AND COLUMN_NAME = 'financial_snapshot_version')
          OR
          (SEQ_IN_INDEX = 2 AND COLUMN_NAME = 'status')
      )
);
SET @idx_cols = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments' AND INDEX_NAME = 'idx_billing_payments_snapshot_status');
SET @ddl = CASE 
    WHEN @idx_count = 0 THEN 'ALTER TABLE billing_payments ADD INDEX idx_billing_payments_snapshot_status (financial_snapshot_version, status)'
    WHEN @idx_count = 1 AND @idx_match = 2 AND @idx_cols = 2 THEN 'SELECT 1'
    ELSE 'SELECT * FROM ERROR_index_definition_mismatch_idx_billing_payments_snapshot_status'
END;
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================================
-- 7. Backfill historical captured payments strictly from verified invoices (83 records)
-- Strictly scoped to unmigrated legacy captured records
-- ============================================================================
UPDATE billing_payments p
JOIN billing_invoices i ON i.payment_id = p.id
SET 
    p.base_amount_paise = ROUND(i.amount_inr * 100),
    p.tax_paise = ROUND(i.tax_inr * 100),
    p.gst_rate_percent = i.tax_rate_percent,
    p.financial_snapshot_version = 'v1_inclusive_invoiced'
WHERE p.status = 'captured'
  AND p.financial_snapshot_version = 'legacy_unconfirmed'
  AND p.base_amount_paise IS NULL
  AND i.id IS NOT NULL
  AND ROUND(i.total_inr * 100) = p.amount_paise;

-- ============================================================================
-- 8. Clean unmigrated non-captured records
-- Strictly scoped to unmigrated legacy records; never touches v2_exclusive or reconciled rows
-- ============================================================================
UPDATE billing_payments
SET 
    base_amount_paise = NULL,
    tax_paise = NULL,
    gst_rate_percent = NULL,
    financial_snapshot_version = 'legacy_unconfirmed'
WHERE status != 'captured'
  AND financial_snapshot_version = 'legacy_unconfirmed'
  AND (base_amount_paise IS NOT NULL OR tax_paise IS NOT NULL OR gst_rate_percent IS NOT NULL);

-- ============================================================================
-- 9. Assertion A: verify exactly 83 captured payments have v1_inclusive_invoiced version
-- ============================================================================
SET @val_captured = (SELECT COUNT(*) FROM billing_payments WHERE status = 'captured' AND financial_snapshot_version = 'v1_inclusive_invoiced');
SET @val_chk = IF(@val_captured = 83, 'SELECT 1', 'SELECT * FROM ERROR_backfill_captured_payments_count_mismatch');
PREPARE stmt FROM @val_chk; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================================
-- 10. Assertion B: verify longest snapshot string fits VARCHAR(64) without truncation
-- ============================================================================
SET @longest_len = (SELECT MAX(LENGTH(financial_snapshot_version)) FROM billing_payments);
SET @val_chk_len = IF(@longest_len <= 64, 'SELECT 1', 'SELECT * FROM ERROR_financial_snapshot_version_length_exceeded');
PREPARE stmt FROM @val_chk_len; EXECUTE stmt; DEALLOCATE PREPARE stmt;
```

---

## 3. Corrected Data-Integrity Assertions

The following assertions decouple held reconciliation payments from finalized payments, ensuring exact validation without false violations:

### Assertion 1: Finalized Captured Payments Missing Invoices
*Checks that all fully finalized captured payments have an associated invoice:*
```sql
SELECT 
    COUNT(*) AS violations,
    'Finalized captured payment missing an invoice' AS assertion
FROM billing_payments p
LEFT JOIN billing_invoices i ON i.payment_id = p.id
WHERE p.status = 'captured'
  AND p.financial_snapshot_version IN ('v1_inclusive_invoiced', 'v2_exclusive', 'reconciled_admin_authorized')
  AND i.id IS NULL;
```
**Expected Violations:** `0`. *(Held reconciliation payments `legacy_captured_needs_reconciliation` are correctly excluded).*

---

### Assertion 2: Premature or Invalid Invoices on Held or Unfinalized Records
*Asserts that no invoice exists for uncaptured or review-held payments:*
```sql
SELECT 
    COUNT(*) AS violations,
    'Premature invoice exists for unfinalized or held payment' AS assertion
FROM billing_payments p
JOIN billing_invoices i ON i.payment_id = p.id
WHERE p.financial_snapshot_version IN ('legacy_captured_needs_reconciliation', 'legacy_unconfirmed')
   OR p.status IN ('created', 'failed', 'cancelled', 'authorized');
```
**Expected Violations:** `0`.

---

### Assertion 3: Duplicate Invoice Relationships
*Detects any duplicate invoice numbers or duplicate payment-to-invoice mappings:*
```sql
SELECT 
    (SELECT COUNT(*) FROM (SELECT payment_id FROM billing_invoices WHERE payment_id IS NOT NULL GROUP BY payment_id HAVING COUNT(*) > 1) d1) +
    (SELECT COUNT(*) FROM (SELECT invoice_number FROM billing_invoices GROUP BY invoice_number HAVING COUNT(*) > 1) d2) AS violations,
    'Duplicate payment or invoice number relationships' AS assertion;
```
**Expected Violations:** `0`.

---

### Assertion 4: Historical Invoice Baseline & Snapshot Fidelity
*Asserts that all 83 historical invoices remain intact and match payment snapshot values:*
```sql
SELECT 
    COUNT(*) AS total_historical_invoices,
    SUM(CASE WHEN p.status = 'captured' AND p.financial_snapshot_version = 'v1_inclusive_invoiced' THEN 1 ELSE 0 END) AS valid_historical_links,
    SUM(CASE WHEN p.base_amount_paise != ROUND(i.amount_inr * 100) OR p.tax_paise != ROUND(i.tax_inr * 100) OR p.gst_rate_percent != i.tax_rate_percent THEN 1 ELSE 0 END) AS fidelity_mismatches,
    SUM(CASE WHEN ROUND(i.total_inr * 100) != p.amount_paise THEN 1 ELSE 0 END) AS gross_mismatches
FROM billing_invoices i
JOIN billing_payments p ON p.id = i.payment_id;
```
**Expected Values:**
- `total_historical_invoices`: **83**
- `valid_historical_links`: **83**
- `fidelity_mismatches`: **0**
- `gross_mismatches`: **0**

---

### Assertion 5: Overwrite Protection for `v2_exclusive` Orders
*Verifies that modern exclusive checkouts preserve their snapshot and arithmetic equality:*
```sql
SELECT 
    COUNT(*) AS violations,
    'v2_exclusive record has nulls or violates arithmetic equality' AS assertion
FROM billing_payments
WHERE financial_snapshot_version = 'v2_exclusive'
  AND (
      base_amount_paise IS NULL OR
      tax_paise IS NULL OR
      gst_rate_percent IS NULL OR
      (base_amount_paise + tax_paise) != amount_paise
  );
```
**Expected Violations:** `0`.

---

## 4. Refund Persistence and Idempotency Design

### 4.1 State Machine Specification
```
                 [ Admin Clicks "Issue Full Refund" in Super Admin ]
                                          |
                                          v
      [ Step 1: Idempotency Lock ] Acquire SELECT ... FOR UPDATE on payment row.
                                   If razorpay_refund_id IS NOT NULL or status = 'refunded', REJECT.
                                          |
                                          v
      [ Step 2: Call Razorpay API ] POST /v1/payments/{payment_id}/refund
                                    Include unique receipt key: rfnd_rcpt_{payment_id}_{unique_hex}
                                          |
                   +----------------------+----------------------+
                   |                                             |
             HTTP 200 (pending)                            HTTP 200 (processed)
                   |                                             |
                   v                                             v
      [ Step 3A: Refund Pending ]                   [ Step 3B: Authoritative Confirmation ]
      - Save razorpay_refund_id                     - Save razorpay_refund_id
      - Set error_code = 'REFUND_PENDING'           - Set status = 'refunded'
      - Payment status remains 'captured'           - Set version = 'legacy_captured_refunded'
      - Await asynchronous webhook                  - Subscription locked permanently
                   |
                   +--------> [ Webhook: refund.processed ] -------> Transition to Step 3B
                   |
                   +--------> [ Webhook: refund.failed ] ----------> [ Step 3C: Refund Failed ]
                                                                      - error_code = 'REFUND_FAILED'
                                                                      - Payment remains captured
                                                                      - Admin alerted to retry
```

### 4.2 Key Invariants
1. **No Premature Status Transition:** A payment is marked `status = 'refunded'` **only** when Razorpay confirms settlement (`status === 'processed'` or `refund.processed` webhook).
2. **Idempotency via Receipt Key:** Every refund request carries an immutable receipt identifier (`rfnd_rcpt_pay_{id}_{hash}`). Re-submitting the same receipt key to Razorpay returns the original refund entity rather than creating a duplicate refund.
3. **Activation Barrier:** `BillingService::finalizeCapturedPayment()` asserts:
   ```php
   if ($payment['status'] === 'refunded' || !empty($payment['razorpay_refund_id'])) {
       throw new RuntimeException("Cannot activate subscription for a refunded transaction.");
   }
   ```

---

## 5. Deployment Race Coordination Sequence

```
[ Step A: Zero-Loss Checkout Pre-Coordination ]
  - Brief pause on new checkout initiation (or database row lock during DDL execution).

[ Step B: Migration 037 Execution ]
  - Runs idempotent DDL adding the 5 columns and 1 index.
  - Backfills 83 captured payments to 'v1_inclusive_invoiced'.
  - Marks unmigrated non-captured rows as 'legacy_unconfirmed'.
  - Registers Migration 037 in schema_migrations.

[ Step C: Application Deployment ]
  - Deploys updated BillingService.php supporting GST-exclusive calculations and reconciliation guards.

[ Step D: In-Flight Payment Reconciliation ]
  - If any legacy payment was captured during Steps A-C, webhook/callback ingests it,
    saves razorpay_payment_id, and transitions it to 'legacy_captured_needs_reconciliation'.
  - Zero funds lost, zero invalid invoices generated.
```

---

## 6. Remaining Risks and Explicit Decisions Required

| Area | Decision Required | Recommendation |
|---|---|---|
| **Column Sizing** | Approve `financial_snapshot_version VARCHAR(64)`. | **Approve.** Accommodates 36-char string with 28 chars headroom. |
| **Refund Identifier Column** | Approve adding `razorpay_refund_id VARCHAR(100) NULL` in Migration 037. | **Approve.** Establishes clean schema anchor for refund lifecycle. |
| **Reconciliation Invoice Exclusion** | Approve excluding `legacy_captured_needs_reconciliation` from missing invoice assertion. | **Approve.** Prevents false alarms on legitimately held payments. |
| **Migration Authorization** | Authorize creation and execution of Migration 037. | **Approve.** All safety preconditions and rerun protections are satisfied. |

---

## 7. Explicit Confirmation Statement

> **CONFIRMATION:**  
> During this audit and design review, **zero database migrations were executed**, **zero database records were modified**, and **zero application source-code files were altered**. All 36 applied migrations in `schema_migrations`, 83 historical invoices in `billing_invoices`, and 342 payment records in `billing_payments` remain in their approved baseline state.

---

**Execution is stopped. Awaiting your explicit approval to create and execute Migration 037.**
