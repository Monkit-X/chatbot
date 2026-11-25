# STEP 2B-PRE3 — Migration 037 Final Idempotency & Refund Safety Audit Report

**Project:** Monk IT X AI Chatbot SaaS  
**Date:** November 19, 2026  
**Status:** AUDIT AND DESIGN CORRECTION ONLY (Zero Database or Code Changes Applied — Awaiting Approval)

---

## 1. Findings for All Four Approval Blockers

### Blocker 1: Safe Rerun Protection & Overwrite Prevention on Uncaptured Backfill
- **The Issue:** In PRE2, Step 7 executed:
  `UPDATE billing_payments SET base_amount_paise = NULL, ... WHERE status != 'captured';`
  If Migration 037 is ever rerun after deployment, any newly created `v2_exclusive` checkout order (`status = 'created'`), or an order in `legacy_captured_needs_reconciliation`, or an admin-reconciled order would have its valid financial snapshot silently destroyed and overwritten with NULLs!
- **The Resolution:** 
  1. Step 6 (Captured Backfill) is strictly scoped to unmigrated legacy records:
     `WHERE p.status = 'captured' AND p.financial_snapshot_version = 'legacy_unconfirmed' AND p.base_amount_paise IS NULL`.
  2. Step 7 (Uncaptured Scoping) is strictly restricted to records where `financial_snapshot_version = 'legacy_unconfirmed'` and snapshot fields are unexpectedly non-null.
  3. Valid records (`v2_exclusive`, `legacy_captured_needs_reconciliation`, `reconciled_admin_authorized`, `v1_inclusive_invoiced`, `legacy_captured_refunded`) are 100% immune to modification on subsequent runs.

---

### Blocker 2: Exact Column Definition Validation
- **The Issue:** PRE2 checked only `COLUMN_TYPE` and `IS_NULLABLE`. It failed to verify:
  1. Explicit `COLUMN_DEFAULT IS NULL` on nullable columns (`base_amount_paise`, `tax_paise`, `gst_rate_percent`).
  2. `COLUMN_DEFAULT = 'legacy_unconfirmed'` on `financial_snapshot_version`.
  3. `EXTRA = ''` (verifying no unwanted auto-increment, generated, or hidden properties).
- **The Resolution:** Every column addition verifies all 4 schema attributes in `information_schema.COLUMNS`:
  - `COLUMN_TYPE`
  - `IS_NULLABLE`
  - `COLUMN_DEFAULT`
  - `EXTRA`
  If any column exists with ANY mismatch in any of these 4 attributes, execution immediately halts with `ERROR 1146: Table 'ERROR_column_definition_mismatch_<col>' doesn't exist`.

---

### Blocker 3: Exact Index Definition Validation
- **The Issue:** PRE2 only verified that columns 1 and 2 matched by name, but omitted index uniqueness, btree type, prefix length, and column order strictly.
- **The Resolution:** Inspection of `information_schema.STATISTICS` verifies:
  1. `INDEX_NAME = 'idx_billing_payments_snapshot_status'`
  2. Exact column count: `COUNT(*) === 2`
  3. `NON_UNIQUE = 1` (non-unique btree index)
  4. `INDEX_TYPE = 'BTREE'`
  5. `IS_VISIBLE = 'YES'`
  6. `SUB_PART IS NULL` (no prefix length truncation)
  7. Exact sequence: Column 1 = `financial_snapshot_version`, Column 2 = `status`.
  If an index exists with identical name but different attributes, execution halts immediately with `ERROR 1146: Table 'ERROR_index_definition_mismatch_idx_billing_payments_snapshot_status' doesn't exist`.

---

### Blocker 4: Razorpay Refund Lifecycle Safety & Existing Integration Audit
- **Audit of Existing Codebase & Schema:**
  - `billing_payments`: `status` ENUM includes `'refunded'`. However, there is **no `razorpay_refund_id` column** and **no refund status tracking column**.
  - `app/Services/RazorpayClient.php`: Currently provides only `createOrder()`, `fetchOrder()`, `fetchPayment()`, `verifyCheckoutSignature()`, and `verifyWebhookSignature()`. **No refund API methods (`createRefund`, `fetchRefund`) exist.**
  - `BillingService::processWebhook()`: Currently handles `payment.*`, `order.paid`, and `subscription.*`. **All `refund.*` webhook events are unhandled and ignored** (`default: outcomeStatus = 'ignored'`).
- **The Hazard Identified:**
  - A successful HTTP 200 from Razorpay's `POST /v1/payments/{id}/refund` only creates a refund request; it **does not** mean the money has settled back into the customer's account. Razorpay returns `status = "pending"` or `status = "processed"`.
  - Marking `status = 'refunded'` immediately upon HTTP 200 without waiting for `refund.processed` creates false accounting if the banking rail rejects the refund (`refund.failed`).
- **The Resolution:**
  - Propose adding `razorpay_refund_id VARCHAR(100) NULL DEFAULT NULL` in Migration 037.
  - Define an authoritative 5-stage refund lifecycle (`none`, `refund_requested`, `refund_pending`, `refund_processed`, `refund_failed`).
  - Require authoritative confirmation from Razorpay before transitioning `billing_payments.status` to `'refunded'`.
  - Enforce full idempotency using Razorpay receipt keys and database row locks.

---

## 2. Exact Corrected Migration 037 SQL

This corrected script satisfies all strict requirements:
- **Verified column attributes:** `COLUMN_TYPE`, `IS_NULLABLE`, `COLUMN_DEFAULT`, `EXTRA`.
- **Verified index attributes:** name, sequence, column count, `NON_UNIQUE`, `INDEX_TYPE`, `SUB_PART`, `IS_VISIBLE`.
- **Doubled single quotes** (`''legacy_unconfirmed''`) compatible with semicolon splitting.
- **Rerun-safe backfills** that never touch `v2_exclusive`, reconciliation, or admin-authorized records.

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
-- 4. Conditionally add financial_snapshot_version with exact definition check
-- ============================================================================
SET @col_count = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments' AND COLUMN_NAME = 'financial_snapshot_version');
SET @col_match = (
    SELECT COUNT(*) FROM information_schema.COLUMNS 
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments' AND COLUMN_NAME = 'financial_snapshot_version'
      AND COLUMN_TYPE = 'varchar(32)' AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT = 'legacy_unconfirmed' AND EXTRA = ''
);
SET @ddl = CASE 
    WHEN @col_count = 0 THEN 'ALTER TABLE billing_payments ADD COLUMN financial_snapshot_version VARCHAR(32) NOT NULL DEFAULT ''legacy_unconfirmed'' AFTER gst_rate_percent'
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
-- 9. Assertion: verify exactly 83 captured payments have v1_inclusive_invoiced version
-- ============================================================================
SET @val_captured = (SELECT COUNT(*) FROM billing_payments WHERE status = 'captured' AND financial_snapshot_version = 'v1_inclusive_invoiced');
SET @val_chk = IF(@val_captured = 83, 'SELECT 1', 'SELECT * FROM ERROR_backfill_captured_payments_count_mismatch');
PREPARE stmt FROM @val_chk; EXECUTE stmt; DEALLOCATE PREPARE stmt;
```

---

## 3. Safe Rerun Scenario Analysis

The following matrix proves how representative records across all 6 snapshot versions behave during an initial migration run and subsequent reruns:

| Record Version | Sample State Before Rerun | Step 7 Action (Captured Backfill) | Step 8 Action (Uncaptured Scoping) | State After Rerun | Integrity Guaranteed? |
|---|---|---|---|---|---|
| **1. Historical Invoiced** (`v1_inclusive_invoiced`) | `status='captured'`, `version='v1_inclusive_invoiced'`, Base=199900, Tax=35982 | Skipped (`version != 'legacy_unconfirmed'`) | Skipped (`status == 'captured'`) | **Untouched** (Base=199900, Tax=35982) | **YES** |
| **2. Legacy Uncaptured** (`legacy_unconfirmed`) | `status='created'`, `version='legacy_unconfirmed'`, Base=NULL, Tax=NULL | Skipped (`status != 'captured'`) | Skipped (Base and Tax already NULL) | **Untouched** (Base=NULL, Tax=NULL) | **YES** |
| **3. Legacy Captured In Review** (`legacy_captured_needs_reconciliation`) | `status='captured'`, `version='legacy_captured_needs_reconciliation'`, Base=NULL | Skipped (`version != 'legacy_unconfirmed'`) | Skipped (`status == 'captured'`) | **Untouched** (Awaits Admin Review) | **YES** |
| **4. Admin Reconciled Order** (`reconciled_admin_authorized`) | `status='captured'`, `version='reconciled_admin_authorized'`, Base=211780, Tax=38120 | Skipped (`version != 'legacy_unconfirmed'`) | Skipped (`status == 'captured'`) | **Untouched** (Base=211780, Tax=38120) | **YES** |
| **5. Refunded Order** (`legacy_captured_refunded`) | `status='refunded'`, `version='legacy_captured_refunded'` | Skipped (`status != 'captured'`) | Skipped (`version != 'legacy_unconfirmed'`) | **Untouched** (Locked permanently) | **YES** |
| **6. New GST-Exclusive Order** (`v2_exclusive`) | `status='created'` or `'captured'`, `version='v2_exclusive'`, Base=249900, Tax=44982 | Skipped (`version != 'legacy_unconfirmed'`) | Skipped (`version != 'legacy_unconfirmed'`) | **Untouched** (Base=249900, Tax=44982) | **YES (Overwriting Prevented!)** |

---

## 4. Razorpay Refund Lifecycle Design (Based on Actual Existing Integration)

### 4.1 Required Infrastructure Additions
1. **Database Schema:**  
   `billing_payments.razorpay_refund_id VARCHAR(100) NULL DEFAULT NULL` (included in Migration 037).
2. **`RazorpayClient` Extensions:**
   ```php
   public function createRefund(string $paymentId, array $params = []): array
   {
       return $this->request('POST', '/payments/' . urlencode($paymentId) . '/refund', $params);
   }

   public function fetchRefund(string $refundId): array
   {
       return $this->request('GET', '/refunds/' . urlencode($refundId));
   }
   ```

### 4.2 Authoritative 5-Stage Refund State Machine

```
   [ Admin Submits Refund Request ]
                 |
                 v
      [ Stage 1: refund_requested ]  -->  Acquires row lock (FOR UPDATE), logs audit trail
                 |
                 v
      [ Call Razorpay API: POST /payments/{id}/refund with unique receipt ]
                 |
        +--------+--------+
        |                 |
  HTTP 200 (pending)   HTTP 200 (processed)
        |                 |
        v                 v
[ Stage 2: refund_pending ]  [ Stage 3: refund_processed ]
  - Save razorpay_refund_id    - Save razorpay_refund_id
  - Keep status = 'captured'   - Set status = 'refunded'
  - Do NOT mark refunded yet   - Set version = 'legacy_captured_refunded'
  - Await Webhook              - Lock permanently against activation
        |
        +-------> [ Asynchronous Webhook: refund.processed ] -------> Transition to Stage 3
        |
        +-------> [ Asynchronous Webhook: refund.failed ] ----------> [ Stage 4: refund_failed ]
                                                                        - Alert Admin
                                                                        - Payment remains captured
```

### 4.3 Detailed Lifecycle Rules
1. **Stage 1 (Refund Requested):**
   - Admin triggers refund in Super Admin portal.
   - Lock payment row with `SELECT ... FOR UPDATE`.
   - Idempotency guard: If `razorpay_refund_id IS NOT NULL` or `status === 'refunded'`, reject immediately.
   - Generate unique receipt: `rfnd_rcpt_{payment_id}_{random_hex}`.
2. **Stage 2 (Refund Pending):**
   - Razorpay returns HTTP 200 with payload `{"id": "rfnd_xxx", "status": "pending"}`.
   - **Crucial Rule:** Do **not** mark `billing_payments.status = 'refunded'`.
   - Update `billing_payments`:
     - `razorpay_refund_id = 'rfnd_xxx'`
     - `error_code = 'REFUND_PENDING_BANK'`
     - `error_description = 'Refund initiated at Razorpay; awaiting banking partner settlement.'`
   - Payment remains in `status = 'captured'` (or `reconciliation_required`), holding funds securely.
3. **Stage 3 (Refund Processed / Confirmed):**
   - Triggered either immediately if Razorpay returns `status = "processed"`, OR asynchronously via `refund.processed` webhook.
   - Verified payload contains `payment_id`, `id` (`rfnd_xxx`), and `status = 'processed'`.
   - **Only now** does the payment transition to:
     - `status = 'refunded'`
     - `financial_snapshot_version = 'legacy_captured_refunded'`
     - `error_code = 'REFUNDED_CONFIRMED'`
     - `error_description = 'Refund settled by banking rail.'`
   - Log audit `billing.refund_settled`.
4. **Stage 4 (Refund Failed):**
   - Triggered if Razorpay webhook `refund.failed` arrives.
   - Update `billing_payments`:
     - `error_code = 'REFUND_FAILED_BANK'`
     - `error_description = 'Razorpay refund failed at banking rails: ' . $payload['error_description']`
   - Notify Super Admin for manual bank transfer or customer outreach.
5. **Stage 5 (Subscription Activation Guard):**
   - `BillingService::finalizeCapturedPayment()` asserts:
     ```php
     if ($payment['status'] === 'refunded' || !empty($payment['razorpay_refund_id'])) {
         throw new RuntimeException("Cannot activate subscription for a refunded or refund-pending transaction.");
     }
     ```

---

## 5. Updated Data-Integrity Assertion Suite

The following 6 authoritative assertions must be executed immediately post-migration. Every query has a binary pass/fail condition:

### Assertion 1: Captured Payments Missing Invoices
*Detects any captured payment lacking an authoritative invoice:*
```sql
SELECT 
    COUNT(*) AS violations,
    'Captured payment without matching invoice' AS assertion
FROM billing_payments p
LEFT JOIN billing_invoices i ON i.payment_id = p.id
WHERE p.status = 'captured' AND i.id IS NULL;
```
**Passing Condition:** `violations = 0`.

---

### Assertion 2: Duplicate Invoice / Payment Relationships
*Detects duplicate invoice numbers or duplicate payment-to-invoice mappings:*
```sql
SELECT 
    (SELECT COUNT(*) FROM (SELECT payment_id FROM billing_invoices GROUP BY payment_id HAVING COUNT(*) > 1) d1) +
    (SELECT COUNT(*) FROM (SELECT invoice_number FROM billing_invoices GROUP BY invoice_number HAVING COUNT(*) > 1) d2) AS violations,
    'Duplicate payment or invoice number relationships' AS assertion;
```
**Passing Condition:** `violations = 0`.

---

### Assertion 3: Captured Payment Gross Amount Mismatch
*Detects any discrepancy between invoice total and charged amount:*
```sql
SELECT 
    COUNT(*) AS violations,
    'Invoice total does not match payment amount_paise' AS assertion
FROM billing_payments p
JOIN billing_invoices i ON i.payment_id = p.id
WHERE p.status = 'captured' AND ROUND(i.total_inr * 100) != p.amount_paise;
```
**Passing Condition:** `violations = 0`.

---

### Assertion 4: Historical Invoice Snapshot Fidelity
*Detects any mismatch between historical invoice values and backfilled snapshot fields:*
```sql
SELECT 
    COUNT(*) AS violations,
    'Snapshot fields do not match historical invoice values' AS assertion
FROM billing_payments p
JOIN billing_invoices i ON i.payment_id = p.id
WHERE p.status = 'captured' 
  AND p.financial_snapshot_version = 'v1_inclusive_invoiced'
  AND (
      p.base_amount_paise != ROUND(i.amount_inr * 100) OR
      p.tax_paise != ROUND(i.tax_inr * 100) OR
      p.gst_rate_percent != i.tax_rate_percent
  );
```
**Passing Condition:** `violations = 0`.

---

### Assertion 5: Accidental Modification of Existing Snapshot Versions
*Detects any record with an invalid, blank, or corrupted version string:*
```sql
SELECT 
    COUNT(*) AS violations,
    'Invalid or corrupted snapshot version detected' AS assertion
FROM billing_payments
WHERE financial_snapshot_version NOT IN (
    'v1_inclusive_invoiced',
    'legacy_unconfirmed',
    'legacy_captured_needs_reconciliation',
    'reconciled_admin_authorized',
    'legacy_captured_refunded',
    'v2_exclusive'
);
```
**Passing Condition:** `violations = 0`.

---

### Assertion 6: Overwrite Protection for `v2_exclusive` Orders
*Verifies that modern exclusive orders preserve their arithmetic and are never blanked out:*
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
**Passing Condition:** `violations = 0`.

---

## 6. Remaining Risks and Unresolved Decisions

| Risk / Observation | Impact | Proposed Mitigation | User Decision Required |
|---|---|---|---|
| **Adding `razorpay_refund_id` in Migration 037** | Expands Migration 037 to include 5 columns rather than 4. | Recommended to provide an immediate schema anchor for refund lifecycle tracking. | Approve adding `razorpay_refund_id` in Migration 037. |
| **Handling Webhook Out-of-Order Delivery (`refund.processed` before `refund.created`)** | Razorpay webhooks can arrive out of sequence. | `handleWebhookRefundProcessed` will upsert the refund ID and mark `status = 'refunded'` regardless of whether `refund.created` was received. | Confirm approval of out-of-order webhook handling logic. |
| **Historical Invoices Count (83 records)** | Exact baseline of 83 historical invoices must remain 100% immutable. | Assertion 1, 3, and 4 verify all 83 records; zero modifications are made to `billing_invoices`. | Confirm approval of baseline assertions. |

---

## 7. Confirmation Statement

> **EXPLICIT CONFIRMATION:**  
> During this audit and design review, **zero database migrations were executed**, **zero database records were altered**, and **zero application source-code files (PHP, JS, CSS, HTML) were modified**. All existing plan pricing, GST configurations, payments, and subscriptions remain 100% in their approved baseline state.

---

**Execution is stopped. Awaiting your explicit approval to create and execute Migration 037.**
