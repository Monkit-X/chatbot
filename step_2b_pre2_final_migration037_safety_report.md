# STEP 2B-PRE2 — Migration 037 Final Financial Safety Corrections Report

**Project:** Monk IT X AI Chatbot SaaS  
**Date:** November 19, 2026  
**Status:** DESIGN CORRECTION & AUDIT COMPLETED (Zero Database or Code Changes Applied — Awaiting Approval)

---

## Executive Summary

This report resolves the critical financial and runtime safety concerns identified during the review of the initial Migration 037 redesign:
1. **Financial Protection on Captured Legacy Payments:** Rather than rejecting captured legacy orders as "failed" (which would strand customer funds without an audit trail), a dedicated **Reconciliation Required** state is established to preserve the captured money record, store Razorpay payment identifiers, and prevent duplicate activation or refunds.
2. **Historical Invoice Snapshot Fidelity:** Clarifies that `financial_snapshot_version = 'v1_inclusive_invoiced'` signifies strict fidelity to the invoice issued to the customer (including 60 pre-Step 4B invoices where `amount_inr` equals `total_inr` with informative tax), and does not assert modern GST-exclusive arithmetic.
3. **Robust Idempotent DDL & Strict Failure Stop:** Migration 037 is upgraded to verify exact column and index definitions (not just existence). If an object exists with an unexpected type or definition, the migration explicitly halts immediately rather than silently proceeding.
4. **Forward-Fix Recovery Strategy:** Eliminates the unsafe destructive rollback (`DROP COLUMN`). If a partial failure occurs, a forward-fix recovery strategy is defined without risking data loss on active or historical records.

---

## 1. Legacy Razorpay Captured Payment Handling

A thorough re-audit of the execution paths in `BillingService.php`:
- `BillingService::verifyAndActivatePayment()` (Customer checkout redirect / callback)
- `BillingService::handleWebhookPaymentCaptured()` (Asynchronous Razorpay webhook)
- `BillingService::finalizeCapturedPayment()` (Internal activation & invoicing transaction)

### The Three Distinct Legacy Scenarios

```
                                  [ Legacy Order (status = 'created', version = 'legacy_unconfirmed') ]
                                                                |
                                             Has Razorpay Captured the Customer's Funds?
                                            /                                           \
                                          NO                                            YES
                                          /                                               \
                         [ Case A: No Capture ]                         [ Case B: Money Captured at Gateway ]
                                  |                                                       |
                    - Abort activation                              - NEVER mark payment as failed
                    - Transition status -> 'cancelled'              - Save razorpay_payment_id & verified_at
                    - Set error_code = 'CHECKOUT_EXPIRED'           - Set status -> 'captured'
                    - Return HTTP 410                               - Set version -> 'legacy_captured_needs_reconciliation'
                    - Prompt customer for fresh checkout            - Set error_code = 'MANUAL_RECONCILIATION_REQUIRED'
                                                                    - DO NOT auto-activate subscription
                                                                    - DO NOT generate invalid invoice
                                                                    - Hold for Super Admin Resolution / Refund
```

---

### Case A: Legacy Order With No Payment Captured at Razorpay
- **Trigger:** A customer visits a stale checkout session, cancels the modal, or the gateway reports payment authorization failed/cancelled.
- **Handling:**
  1. Reject subscription activation immediately.
  2. Transition local payment from `created` to `cancelled`:
     - `error_code = 'CHECKOUT_EXPIRED_PRICING_UPDATE'`
     - `error_description = 'Checkout session expired due to pricing update. No funds were captured. Please initiate a fresh checkout.'`
  3. Respond to the browser with HTTP 410 (Gone):
     ```json
     {
       "success": false,
       "error": "This checkout session has expired. No charge was made. Please start a fresh checkout to view current pricing."
     }
     ```
  4. The customer is guided back to the billing page where a fresh `v2_exclusive` order is generated.

---

### Case B: Legacy Order With Payment Already Captured at Razorpay
- **Trigger:** A customer completed authorization on a legacy order, and Razorpay captured the funds (`remotePayment['status'] === 'captured'`), but the order lacks an authoritative base/tax financial snapshot.
- **Safety Imperatives:**
  1. **Never Silently Fail:** The customer paid real money; marking the order `failed` or discarding the record creates an immediate accounting and customer-support failure.
  2. **Never Blindly Auto-Activate:** Activating with an unconfirmed snapshot would either generate an invalid invoice or calculate tax against current plan pricing, violating snapshot immutability.
- **Handling Sequence:**
  1. **Record the Capture Record:**
     - Save `razorpay_payment_id` and `razorpay_signature`.
     - Record `verified_at = NOW()`.
     - Set `status = 'captured'`.
     - Set `financial_snapshot_version = 'legacy_captured_needs_reconciliation'`.
     - Set `error_code = 'MANUAL_RECONCILIATION_REQUIRED'`.
     - Set `error_description = 'Payment captured by Razorpay on legacy order without financial snapshot. Held in reconciliation queue for administrator review.'`.
  2. **Do Not Activate or Invoice:**
     - Do not update `organization_subscriptions`.
     - Do not unpause bots.
     - Do not create a row in `billing_invoices`.
  3. **Preserve Idempotency Across Webhooks and Callbacks:**
     - Both `verifyAndActivatePayment` and `handleWebhookPaymentCaptured` execute under `SELECT ... FOR UPDATE` row locks.
     - Whichever handler executes first transitions the row to `legacy_captured_needs_reconciliation` and logs an audit record `billing.legacy_captured_held_for_reconciliation`.
     - If the second handler (or a webhook retry) executes later, it detects `financial_snapshot_version === 'legacy_captured_needs_reconciliation'`:
       - It acknowledges the event with HTTP 200 (so Razorpay ceases retries).
       - It does not overwrite the record, execute activation, or duplicate actions.
  4. **Customer Feedback (Browser Callback):**
     ```json
     {
       "success": false,
       "reconciliation_required": true,
       "message": "Your payment was captured successfully, but activation is awaiting administrative review due to a billing system transition. Reference ID: pay_xxxxxxxx.",
       "payment_id": "pay_xxxxxxxx",
       "status": "pending_reconciliation"
     }
     ```

---

### Case C: Payment Captured Immediately Before or During Deployment (Race Condition)
- **The Scenario:**
  - T0: Customer opens Razorpay checkout on legacy plan pricing (e.g., ₹2,499).
  - T1: Migration 037 executes and new code is deployed.
  - T2: Customer completes card entry in Razorpay widget.
  - T3: Razorpay captures ₹2,499 and issues callback/webhook.
- **Resolution:**
  - Case B handles this transition smoothly.
  - The payment row was marked `legacy_unconfirmed` during Migration 037.
  - When the capture notification arrives at T3, the engine recognizes that money was collected, records the transaction under `legacy_captured_needs_reconciliation`, preserves every identifier, and alerts the Super Admin.
  - No funds are lost, no corrupt invoices are generated, and the platform remains in 100% financial compliance.

---

## 2. Refund and Manual Reconciliation Requirements

When an order enters `legacy_captured_needs_reconciliation`, it must follow an explicit human-authorized resolution path in the Super Admin portal:

### Path 1: Manual Plan Activation & Retroactive Invoicing
- **When used:** Super Admin confirms that the customer's payment should be honored (e.g. under legacy inclusive terms or agreed concession).
- **Workflow:**
  1. Super Admin navigates to **Admin > Billing > Reconciliation Queue**.
  2. Admin reviews the payment: Organization, User, Plan, Amount Paid (₹2,499), Razorpay Payment ID.
  3. Admin clicks **Authorize & Activate Plan**:
     - System prompts Admin to confirm the tax breakdown (e.g., Base ₹2,117.80 + 18% GST ₹381.20 = ₹2,499.00).
     - System transactionally updates `billing_payments`:
       - `base_amount_paise = 211780`
       - `tax_paise = 38120`
       - `gst_rate_percent = 18.00`
       - `financial_snapshot_version = 'reconciled_admin_authorized'`
       - `error_code = NULL`, `error_description = NULL`
     - Activates `organization_subscriptions` and generates the corresponding `billing_invoices` record.
     - Logs audit record `billing.manual_reconciliation_activated`.

### Path 2: Full Refund via Razorpay API
- **When used:** Super Admin or Customer decides to refund the transaction and have the customer check out fresh under the new model.
- **Workflow:**
  1. Admin clicks **Issue Full Refund**:
     - System calls official Razorpay Refund API:
       `POST /v1/payments/{razorpay_payment_id}/refund` with payload `{"amount": 249900}`.
     - Upon HTTP 200 response from Razorpay:
       - Update `billing_payments`:
         - `status = 'refunded'`
         - `financial_snapshot_version = 'legacy_captured_refunded'`
         - `error_code = 'REFUNDED_AFTER_RECONCILIATION'`
         - `error_description = 'Payment refunded via Razorpay refund API.'`
     - Logs audit record `billing.manual_reconciliation_refunded`.
- **Safety Boundaries:**
  - The application **never** triggers automatic refunds without explicit human Super Admin action.
  - Once `status = 'refunded'`, the row is locked permanently and cannot be re-activated or re-refunded.

---

## 3. Historical Invoice Snapshot Semantics

Our read-only audit of the 83 historical invoices revealed two distinct invoice generation periods:
1. **Dynamic / Reverse GST Period (23 invoices):**
   - Base + Tax strictly equals Total.
   - Example: Base ₹1,694.07 + Tax ₹304.93 = Total ₹1,999.00.
   - Example: Base ₹2,231.25 + Tax ₹267.75 = Total ₹2,499.00 (12% GST).
2. **Early Legacy Inclusive Period (60 invoices):**
   - Base was recorded equal to Gross, while Tax was recorded informatively as an 18% calculation.
   - Example: Base ₹1,999.00, Tax ₹359.82, Total ₹1,999.00 (`1999.00 + 359.82 != 1999.00`).

### Explicit Semantic Rules
- **Classification, Not Arithmetic Guarantee:** The tag `financial_snapshot_version = 'v1_inclusive_invoiced'` is a **historical record classification**. It certifies that `base_amount_paise`, `tax_paise`, and `gst_rate_percent` represent the exact historical values printed on that customer's invoice. It does **not** assert that `base + tax == total`.
- **Zero Retroactive Normalization:** We must not rewrite or "fix" historical invoices or captured payments to force arithmetic equality. Historical invoices are legally issued financial documents.
- **Modern GST-Exclusive Guarantee:** Only records marked `financial_snapshot_version = 'v2_exclusive'` are subject to the strict forward arithmetic assertion:
  $$\text{base\_amount\_paise} + \text{tax\_paise} \equiv \text{amount\_paise}$$

---

## 4. Corrected Migration 037 SQL

This corrected script satisfies all strict requirements:
1. **Verifies exact column definitions** (`COLUMN_TYPE`, `IS_NULLABLE`, `COLUMN_DEFAULT`), not just column existence.
2. **Verifies exact index definitions** (name, columns in order, column count).
3. **Halts execution immediately** if an existing object has an unexpected definition.
4. **Compatible with `explode(';', $sql)`**; every query is terminated with `;` and contains zero semicolons in string literals.
5. **Standard SQL doubled single quotes** (`''legacy_unconfirmed''`) for prepared-statement string literals.
6. **Built-in assertion** verifying captured backfill count before completion.

### `database/migrations/037_add_financial_snapshot_to_billing_payments.sql`

```sql
-- Migration 037: Add financial snapshot columns to billing_payments (Hardened & Idempotent)
-- Monk IT X AI Chatbot SaaS

-- ============================================================================
-- 1. Conditionally add base_amount_paise with exact definition check
-- ============================================================================
SET @col_count = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments' AND COLUMN_NAME = 'base_amount_paise');
SET @col_match = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments' AND COLUMN_NAME = 'base_amount_paise' AND COLUMN_TYPE = 'bigint unsigned' AND IS_NULLABLE = 'YES');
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
SET @col_match = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments' AND COLUMN_NAME = 'tax_paise' AND COLUMN_TYPE = 'bigint unsigned' AND IS_NULLABLE = 'YES');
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
SET @col_match = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments' AND COLUMN_NAME = 'gst_rate_percent' AND COLUMN_TYPE = 'decimal(5,2)' AND IS_NULLABLE = 'YES');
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
SET @col_match = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments' AND COLUMN_NAME = 'financial_snapshot_version' AND COLUMN_TYPE = 'varchar(32)' AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT = 'legacy_unconfirmed');
SET @ddl = CASE 
    WHEN @col_count = 0 THEN 'ALTER TABLE billing_payments ADD COLUMN financial_snapshot_version VARCHAR(32) NOT NULL DEFAULT ''legacy_unconfirmed'' AFTER gst_rate_percent'
    WHEN @col_count = 1 AND @col_match = 1 THEN 'SELECT 1'
    ELSE 'SELECT * FROM ERROR_column_definition_mismatch_financial_snapshot_version'
END;
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================================
-- 5. Conditionally add safety index with exact definition check
-- ============================================================================
SET @idx_count = (SELECT COUNT(DISTINCT INDEX_NAME) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments' AND INDEX_NAME = 'idx_billing_payments_snapshot_status');
SET @idx_match = (
    SELECT COUNT(*) FROM information_schema.STATISTICS 
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments' AND INDEX_NAME = 'idx_billing_payments_snapshot_status'
      AND ((SEQ_IN_INDEX = 1 AND COLUMN_NAME = 'financial_snapshot_version') OR (SEQ_IN_INDEX = 2 AND COLUMN_NAME = 'status'))
);
SET @idx_cols = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments' AND INDEX_NAME = 'idx_billing_payments_snapshot_status');
SET @ddl = CASE 
    WHEN @idx_count = 0 THEN 'ALTER TABLE billing_payments ADD INDEX idx_billing_payments_snapshot_status (financial_snapshot_version, status)'
    WHEN @idx_count = 1 AND @idx_match = 2 AND @idx_cols = 2 THEN 'SELECT 1'
    ELSE 'SELECT * FROM ERROR_index_definition_mismatch_idx_billing_payments_snapshot_status'
END;
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================================
-- 6. Backfill historical captured payments strictly from verified invoices (83 records)
-- ============================================================================
UPDATE billing_payments p
JOIN billing_invoices i ON i.payment_id = p.id
SET 
    p.base_amount_paise = ROUND(i.amount_inr * 100),
    p.tax_paise = ROUND(i.tax_inr * 100),
    p.gst_rate_percent = i.tax_rate_percent,
    p.financial_snapshot_version = 'v1_inclusive_invoiced'
WHERE p.status = 'captured'
  AND i.id IS NOT NULL
  AND ROUND(i.total_inr * 100) = p.amount_paise;

-- ============================================================================
-- 7. Ensure uncaptured records remain marked as legacy_unconfirmed with NULL snapshots
-- ============================================================================
UPDATE billing_payments
SET 
    base_amount_paise = NULL,
    tax_paise = NULL,
    gst_rate_percent = NULL,
    financial_snapshot_version = 'legacy_unconfirmed'
WHERE status != 'captured';

-- ============================================================================
-- 8. Assertion: verify exactly 83 captured payments have v1_inclusive_invoiced version
-- ============================================================================
SET @val_captured = (SELECT COUNT(*) FROM billing_payments WHERE status = 'captured' AND financial_snapshot_version = 'v1_inclusive_invoiced');
SET @val_chk = IF(@val_captured = 83, 'SELECT 1', 'SELECT * FROM ERROR_backfill_captured_payments_count_mismatch');
PREPARE stmt FROM @val_chk; EXECUTE stmt; DEALLOCATE PREPARE stmt;
```

---

## 5. Partial-Failure Recovery and Migration Registry Behavior

### 5.1 No Transactional DDL in MySQL 8.0
MySQL 8.0 causes an implicit commit for every `ALTER TABLE` statement. Therefore, a multi-query migration script cannot be rolled back via an `InnoDB` transaction.

### 5.2 Safe Forward-Fix Recovery Strategy
- **Removal of Destructive Rollback:** The previous proposed rollback (`ALTER TABLE DROP COLUMN ...`) has been completely removed. Once a migration begins touching financial tables, dropping columns risks permanent data loss of active transactions.
- **Forward-Fix Mechanism:**
  - If a DDL statement or backfill step fails (e.g., due to container crash or network blip), the script can simply be re-run:
    `php database/migrate.php migrate`
  - Because each DDL step verifies exact column definitions and skips matching definitions, already-executed steps execute as `SELECT 1` without errors.
  - If a definition mismatch was encountered (`ERROR 1146: Table 'ERROR_column_definition_mismatch_...' doesn't exist`), the engineer inspects the database to resolve the conflicting column definition, and re-executes `migrate.php`.
- **Destructive Rollback Boundary:** Any manual column dropping is strictly an emergency out-of-band operation requiring explicit Super Admin authorization, platform maintenance mode, and a verified physical/logical database backup.

### 5.3 Migration Registry Insertion
In `database/migrate.php`:
1. Line 110 splits the `.sql` file by `;`.
2. Each statement is executed sequentially.
3. Only after the final statement (the Step 8 Assertion `SELECT 1`) succeeds without error does `migrate.php` reach line 132:
   ```php
   $recordStmt = $pdo->prepare("INSERT INTO `schema_migrations` (`migration`, `executed_at`) VALUES (?, NOW())");
   $recordStmt->execute([$filename]);
   ```
4. If ANY statement throws an exception or fails an assertion, `schema_migrations` is **never updated**, preventing false registration.

---

## 6. Data-Integrity Validation Queries

Following migration execution, these four queries provide definitive proof of database integrity:

### Query 1: Captured Payments Historical Fidelity
```sql
SELECT 
    COUNT(*) AS total_captured,
    SUM(CASE WHEN financial_snapshot_version = 'v1_inclusive_invoiced' THEN 1 ELSE 0 END) AS invoiced_version_count,
    SUM(CASE WHEN base_amount_paise IS NULL OR tax_paise IS NULL OR gst_rate_percent IS NULL THEN 1 ELSE 0 END) AS null_snapshot_count,
    SUM(CASE WHEN base_amount_paise != ROUND(i.amount_inr * 100) THEN 1 ELSE 0 END) AS base_inr_mismatch_count,
    SUM(CASE WHEN tax_paise != ROUND(i.tax_inr * 100) THEN 1 ELSE 0 END) AS tax_inr_mismatch_count,
    SUM(CASE WHEN ROUND(i.total_inr * 100) != p.amount_paise THEN 1 ELSE 0 END) AS total_mismatch_count
FROM billing_payments p
JOIN billing_invoices i ON i.payment_id = p.id
WHERE p.status = 'captured';
```
*Expected Result:*
- `total_captured`: **83**
- `invoiced_version_count`: **83**
- `null_snapshot_count`: **0**
- `base_inr_mismatch_count`: **0**
- `tax_inr_mismatch_count`: **0**
- `total_mismatch_count`: **0**

### Query 2: Uncaptured Legacy Payments Status
```sql
SELECT 
    status,
    COUNT(*) AS count,
    SUM(CASE WHEN financial_snapshot_version = 'legacy_unconfirmed' THEN 1 ELSE 0 END) AS unconfirmed_count,
    SUM(CASE WHEN base_amount_paise IS NOT NULL OR tax_paise IS NOT NULL OR gst_rate_percent IS NOT NULL THEN 1 ELSE 0 END) AS fabricated_snapshot_count
FROM billing_payments
WHERE status != 'captured'
GROUP BY status;
```
*Expected Result:*
- `created`: 254 (`unconfirmed_count`: 254, `fabricated_snapshot_count`: **0**)
- `failed`: 3 (`unconfirmed_count`: 3, `fabricated_snapshot_count`: **0**)
- `cancelled`: 2 (`unconfirmed_count`: 2, `fabricated_snapshot_count`: **0**)

### Query 3: Future GST-Exclusive Arithmetic Guard (Applicable to v2 Orders Only)
```sql
SELECT 
    COUNT(*) AS v2_order_count,
    SUM(CASE WHEN (base_amount_paise + tax_paise) != amount_paise THEN 1 ELSE 0 END) AS v2_arithmetic_violations
FROM billing_payments
WHERE financial_snapshot_version = 'v2_exclusive';
```
*Expected Result (immediately post-migration):*
- `v2_order_count`: **0**
- `v2_arithmetic_violations`: **0**

### Query 4: Invoice Table Immutability
```sql
SELECT COUNT(*) AS total_invoices FROM billing_invoices;
```
*Expected Result:* **83** (identical to pre-migration baseline; zero invoice records touched).

---

## 7. Remaining Risks and Explicit Decisions Requiring User Approval

| Risk / Observation | Impact | Proposed Mitigation | Decision Needed |
|---|---|---|---|
| **Legacy Razorpay Payment Captured During Deploy** | Customer pays for an old order right when the new code deploys. | Payment is saved as `status = 'captured'`, `version = 'legacy_captured_needs_reconciliation'`, holding for Admin resolution/refund without activating or failing. | Confirm approval of this reconciliation workflow. |
| **Historical Invoice Base + Tax Differences (60 Rows)** | 60 historical invoices have Base = Total with informative tax. | Treated as historical invoice fidelity snapshots under `v1_inclusive_invoiced` without rewriting past numbers. | Confirm approval of historical fidelity semantics. |
| **Migration 037 Execution** | Adds 4 columns + 1 index to `billing_payments`. | Script is idempotent, forward-fixing, and protected by exact-definition checks. | Explicit authorization to create and run Migration 037. |

---

## Conclusion & Approval Request

With these corrections:
1. Captured customer money is **never lost or falsely marked failed**.
2. Legacy unconfirmed checkouts **cannot be activated with fabricated calculations**.
3. Historical invoices remain **100% immutable and faithful to what was issued**.
4. The migration script is **idempotent, safe, and halts immediately on schema anomalies**.

**STATUS:** All source code and database alterations remain completely paused. Awaiting your explicit approval to create and execute Migration 037.
