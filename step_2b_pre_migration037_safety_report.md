# STEP 2B-PRE — Migration 037 Financial Snapshot: Safety Redesign Report

**Project:** Monk IT X AI Chatbot SaaS  
**Date:** November 19, 2026  
**Status:** PROPOSED & AUDITED (Zero DB/Code Modifications Executed — Awaiting User Approval)

---

## Executive Summary

Following the initial Step 2B pre-implementation finding that `billing_payments` lacked financial snapshot columns, this safety redesign report resolves all historical and runtime safety concerns before any migration or code change is executed.

### Core Audit Discoveries
1. **Captured Payments vs. Invoices:**
   - There are **83 captured payments** in `billing_payments`.
   - All 83 have an exact 1-to-1 matching invoice in `billing_invoices`.
   - **0 missing invoices**, **0 orphaned invoices**, and **0 duplicate invoices** (enforced by `UNIQUE KEY payment_id`).
   - In 100% of these 83 captured payments, `ROUND(i.total_inr * 100) === p.amount_paise`.
   - Historical invoices reflect diverse past billing rules (some with inclusive base `1999.00`, some with reverse-computed base `1694.07`, and some with dynamic 12% GST `2231.25`).
2. **Uncaptured Payments:**
   - There are **259 uncaptured payments** in `billing_payments` (254 `created`, 3 `failed`, 2 `cancelled`).
   - None of these have an invoice or authoritative financial snapshot.
   - All 254 `created` orders were initiated during prior testing (oldest: 2026-10-10, newest: 2026-11-18 12:50:36) and are already past the 10-minute order reuse window.
   - **Critical Safety Rule:** We must not fabricate, guess, or reverse-calculate base/tax breakdowns for these legacy uncaptured records against current plan pricing.
3. **MySQL Engine & Migration Runner Behavior:**
   - The environment runs **MySQL 8.0.46** with InnoDB.
   - In MySQL, DDL statements (`ALTER TABLE`) trigger **implicit commits** and cannot be rolled back in a transaction.
   - `database/migrate.php` splits migration files by `;` and does not support `DELIMITER` stored procedures.
   - MySQL 8.0 does not support `ALTER TABLE ... ADD COLUMN IF NOT EXISTS`.
   - To prevent duplicate column errors (`ERROR 1060`) if a migration is interrupted and re-run, DDL statements must be wrapped in dynamic SQL prepared statements conditioned on `information_schema.COLUMNS`.

---

## 1. Revised Schema Proposal

The proposed schema modification for `billing_payments` introduces nullable snapshot columns and an explicit `financial_snapshot_version` status to distinguish legacy records from new GST-exclusive orders.

### Schema Additions to `billing_payments`

```sql
ALTER TABLE billing_payments
    ADD COLUMN base_amount_paise BIGINT UNSIGNED NULL DEFAULT NULL AFTER amount_paise,
    ADD COLUMN tax_paise BIGINT UNSIGNED NULL DEFAULT NULL AFTER base_amount_paise,
    ADD COLUMN gst_rate_percent DECIMAL(5,2) NULL DEFAULT NULL AFTER tax_paise,
    ADD COLUMN financial_snapshot_version VARCHAR(32) NOT NULL DEFAULT 'legacy_unconfirmed' AFTER gst_rate_percent,
    ADD INDEX idx_billing_payments_snapshot_status (financial_snapshot_version, status);
```

### Detailed Column Specifications

| Column Name | Type | Nullable | Default | Purpose |
|---|---|---|---|---|
| `amount_paise` | `BIGINT UNSIGNED` | `NO` | *(Existing)* | The actual gross amount charged to Razorpay (Base + GST for new orders; original charged amount for historical records). |
| `base_amount_paise` | `BIGINT UNSIGNED` | `YES` | `NULL` | Fixed base plan price in paise before tax. `NULL` for legacy uncaptured orders. |
| `tax_paise` | `BIGINT UNSIGNED` | `YES` | `NULL` | Calculated GST amount in paise. `NULL` for legacy uncaptured orders. |
| `gst_rate_percent` | `DECIMAL(5,2)` | `YES` | `NULL` | Exact plan GST rate percentage locked at checkout. `NULL` for legacy uncaptured orders. |
| `financial_snapshot_version` | `VARCHAR(32)` | `NO` | `'legacy_unconfirmed'` | Explicit versioning/status indicator separating historical and modern calculation models. |

### Financial Snapshot Version Values

1. `'v1_inclusive_invoiced'`:
   - Assigned **strictly** to the 83 historical captured payments whose snapshots are verified against `billing_invoices`.
   - `base_amount_paise = ROUND(i.amount_inr * 100)`
   - `tax_paise = ROUND(i.tax_inr * 100)`
   - `gst_rate_percent = i.tax_rate_percent`
2. `'legacy_unconfirmed'`:
   - Assigned to all 259 historical uncaptured payments (`status IN ('created', 'failed', 'cancelled')`).
   - `base_amount_paise = NULL`
   - `tax_paise = NULL`
   - `gst_rate_percent = NULL`
   - Represents an unverified historical checkout attempt. Cannot be activated or finalized.
3. `'v2_exclusive'`:
   - Assigned to all new orders created under the Step 2B backend billing engine.
   - Base = Plan base price (`price_paise` or `yearly_price_paise`).
   - GST = `ROUND(Base × gst_rate_percent / 100)`.
   - Total = Base + GST (`amount_paise` sent to Razorpay).

---

## 2. Historical Captured-Payment Backfill Strategy

### Read-Only Audit Findings (Database Evidence)
```
Database: chatbot | Table: billing_payments & billing_invoices
Total captured payments:          83
Matching invoices found:          83
Missing invoices:                  0
Orphaned invoices:                 0
Duplicate invoices:                0
Gross amount mismatches (p vs i):  0
```

### Backfill Execution Rule
Only payments with `status = 'captured'` and an exact, verified invoice match where `ROUND(i.total_inr * 100) = p.amount_paise` are backfilled.

### SQL Implementation
```sql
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
```

### Safety Guarantees
- Historical invoices (`billing_invoices`) are **strictly read-only**; not a single invoice field or row is altered.
- Historical captured payment gross amounts (`amount_paise`) remain untouched.
- Every backfilled field is sourced directly from the authoritative invoice issued to the customer.

---

## 3. Historical Uncaptured-Payment Handling

### Read-Only Audit Findings
```
Status: 'created'    ->  254 records (Oldest: 2026-10-10 06:11:52, Newest: 2026-11-18 12:50:36)
Status: 'failed'     ->    3 records
Status: 'cancelled'  ->    2 records
Total Uncaptured:        259 records
```

### Handling Rules
1. **Preserve Raw Data:** The original `amount_paise`, `status`, `created_at`, `plan_id`, and `billing_interval` are 100% preserved.
2. **Zero Fabrication:** We do **not** reverse-calculate base or tax amounts against the current `plans` table. Doing so would fabricate a financial history that never existed and risks using plan prices or tax rates that were edited long after the checkout attempt.
3. **Explicit Legacy Status:**
   - `base_amount_paise` = `NULL`
   - `tax_paise` = `NULL`
   - `gst_rate_percent` = `NULL`
   - `financial_snapshot_version` = `'legacy_unconfirmed'`
4. **Permanent Guard:** A payment with `financial_snapshot_version = 'legacy_unconfirmed'` or `base_amount_paise IS NULL` can **never** be finalized into an active subscription or converted into an invoice.

---

## 4. Legacy Checkout Expiry & Rejection Strategy

To ensure legacy checkouts can never be finalized with stale or missing data:

### 4.1 Order Reuse Guard in `BillingService::createCheckoutOrder`
Currently, `BillingService::createCheckoutOrder()` reuses open orders only if:
```sql
status = 'created' AND created_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)
```
All 254 existing `created` orders are already older than 10 minutes (newest is from November 18, 2026).  
To provide absolute architectural safety, the reuse query will also enforce:
```sql
AND financial_snapshot_version = 'v2_exclusive'
```
**Result:** No legacy checkout order will ever be reused for a new purchase. A customer clicking "Upgrade" or "Checkout" will always receive a fresh `v2_exclusive` order.

### 4.2 Checkout Callback Guard in `BillingService::verifyAndActivatePayment`
When Razorpay checkout completes and the frontend posts verification parameters (`order_id`, `payment_id`, `signature`):
```php
if (($payment['financial_snapshot_version'] ?? '') !== 'v2_exclusive') {
    // Fail immediately and prevent capture
    $pdo->prepare('
        UPDATE billing_payments
        SET status = "failed",
            error_code = "LEGACY_ORDER_EXPIRED",
            error_description = "Checkout session expired due to pricing engine update. Please initiate a fresh checkout."
        WHERE id = :id AND status = "created"
    ')->execute([':id' => $payment['payment_id']]);

    throw new RuntimeException(
        'This checkout session has expired due to a pricing update. Please return to billing and initiate a fresh checkout.',
        410
    );
}
```

### 4.3 Webhook Capture Guard in `BillingService::handleWebhookPaymentCaptured`
If an asynchronous `payment.captured` or `order.paid` webhook arrives for a legacy `razorpay_order_id`:
```php
if (($payment['financial_snapshot_version'] ?? '') !== 'v2_exclusive') {
    self::logAudit(
        $pdo,
        (int) $payment['organization_id'],
        (int) ($payment['user_id'] ?? 0),
        'billing.legacy_webhook_capture_blocked',
        'billing_payments',
        (int) $payment['id'],
        ['razorpay_order_id' => $orderId, 'version' => $payment['financial_snapshot_version']]
    );
    throw new RuntimeException("Webhook rejected: Cannot capture payment on legacy order without financial snapshot.");
}
```

### 4.4 In-Flight Checkout Expiry Behavior
If an end user had an active checkout modal open during the exact minute of deployment:
- Razorpay order verification will safely reject the stale order with HTTP 410.
- The UI will prompt the user to start a fresh checkout.
- A fresh checkout creates a `v2_exclusive` order with the correct base and GST calculation.

---

## 5. Migration Execution and Recovery Sequence

### 5.1 Environment Realities & Failure Modes
- **MySQL Engine:** MySQL 8.0.46 does not support transactional DDL. `ALTER TABLE` performs an implicit commit. If a script fails after `ALTER TABLE`, the columns remain in the table.
- **Migration Runner:** `database/migrate.php` splits scripts by `;` using `explode(';', $sql)`. It does not support `DELIMITER` blocks.
- **Duplicate Column Hazard:** Standard `ALTER TABLE billing_payments ADD COLUMN ...;` will fail with `ERROR 1060 (42S21): Duplicate column name` if re-executed after a partial failure.

### 5.2 Idempotent DDL Strategy via Prepared Statements
To make DDL operations 100% idempotent and fully compatible with `migrate.php`'s semicolon splitter, each column is added conditionally using a dynamic SQL prepared statement:

```sql
-- Pattern for each column (compatible with explode(';', $sql)):
SET @col_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments' AND COLUMN_NAME = 'base_amount_paise');
SET @ddl = IF(@col_exists = 0, 'ALTER TABLE billing_payments ADD COLUMN base_amount_paise BIGINT UNSIGNED NULL DEFAULT NULL AFTER amount_paise', 'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
```

### 5.3 Complete Proposed Migration Script: `037_add_financial_snapshot_to_billing_payments.sql`

```sql
-- Migration 037: Add financial snapshot columns to billing_payments (Idempotent & Safe)
-- Monk IT X AI Chatbot SaaS

-- 1. Conditionally add base_amount_paise
SET @col_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments' AND COLUMN_NAME = 'base_amount_paise');
SET @ddl = IF(@col_exists = 0, 'ALTER TABLE billing_payments ADD COLUMN base_amount_paise BIGINT UNSIGNED NULL DEFAULT NULL AFTER amount_paise', 'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2. Conditionally add tax_paise
SET @col_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments' AND COLUMN_NAME = 'tax_paise');
SET @ddl = IF(@col_exists = 0, 'ALTER TABLE billing_payments ADD COLUMN tax_paise BIGINT UNSIGNED NULL DEFAULT NULL AFTER base_amount_paise', 'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 3. Conditionally add gst_rate_percent
SET @col_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments' AND COLUMN_NAME = 'gst_rate_percent');
SET @ddl = IF(@col_exists = 0, 'ALTER TABLE billing_payments ADD COLUMN gst_rate_percent DECIMAL(5,2) NULL DEFAULT NULL AFTER tax_paise', 'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 4. Conditionally add financial_snapshot_version
SET @col_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments' AND COLUMN_NAME = 'financial_snapshot_version');
SET @ddl = IF(@col_exists = 0, 'ALTER TABLE billing_payments ADD COLUMN financial_snapshot_version VARCHAR(32) NOT NULL DEFAULT \'legacy_unconfirmed\' AFTER gst_rate_percent', 'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 5. Conditionally add safety index
SET @idx_exists = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments' AND INDEX_NAME = 'idx_billing_payments_snapshot_status');
SET @ddl = IF(@idx_exists = 0, 'ALTER TABLE billing_payments ADD INDEX idx_billing_payments_snapshot_status (financial_snapshot_version, status)', 'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 6. Backfill historical captured payments strictly from verified invoices (83 records)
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

-- 7. Ensure all uncaptured records remain marked as legacy_unconfirmed with NULL snapshots
UPDATE billing_payments
SET 
    base_amount_paise = NULL,
    tax_paise = NULL,
    gst_rate_percent = NULL,
    financial_snapshot_version = 'legacy_unconfirmed'
WHERE status != 'captured';
```

### 5.4 Recovery Runbook
- **Midway Failure at Step 1–5:** If network or container drops during DDL, re-running `php database/migrate.php migrate` will safely evaluate `@col_exists`, skip already-added columns, and proceed.
- **Midway Failure at Step 6–7:** Steps 6 and 7 are fully idempotent `UPDATE` queries. Re-running will apply them cleanly.
- **Rollback Procedure (if manual rollback is ever required):**
  ```sql
  ALTER TABLE billing_payments
      DROP INDEX idx_billing_payments_snapshot_status,
      DROP COLUMN financial_snapshot_version,
      DROP COLUMN gst_rate_percent,
      DROP COLUMN tax_paise,
      DROP COLUMN base_amount_paise;
  DELETE FROM schema_migrations WHERE migration = '037_add_financial_snapshot_to_billing_payments.sql';
  ```

---

## 6. Data-Integrity Validation Queries

The following queries must be executed immediately following migration execution to guarantee zero data corruption:

### Validation Query 1: Captured Payments Integrity
Verify that all 83 captured payments have verified invoice snapshots and zero nulls:
```sql
SELECT 
    COUNT(*) AS total_captured,
    SUM(CASE WHEN financial_snapshot_version = 'v1_inclusive_invoiced' THEN 1 ELSE 0 END) AS invoiced_version_count,
    SUM(CASE WHEN base_amount_paise IS NULL OR tax_paise IS NULL OR gst_rate_percent IS NULL THEN 1 ELSE 0 END) AS null_snapshot_count,
    SUM(CASE WHEN ROUND(i.total_inr * 100) != p.amount_paise THEN 1 ELSE 0 END) AS amount_mismatch_count
FROM billing_payments p
JOIN billing_invoices i ON i.payment_id = p.id
WHERE p.status = 'captured';
```
*Expected Result:*
- `total_captured`: **83**
- `invoiced_version_count`: **83**
- `null_snapshot_count`: **0**
- `amount_mismatch_count`: **0**

### Validation Query 2: Uncaptured Payments Integrity
Verify that all 259 uncaptured payments have NULL snapshots and `'legacy_unconfirmed'` version:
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

### Validation Query 3: Invoice Table Immutability
Verify that `billing_invoices` has not been altered:
```sql
SELECT COUNT(*) AS total_invoices FROM billing_invoices;
```
*Expected Result:* **83** (identical to pre-migration baseline).

### Validation Query 4: Migration Registry Status
Verify that Migration 037 is registered:
```sql
SELECT migration, executed_at FROM schema_migrations WHERE migration = '037_add_financial_snapshot_to_billing_payments.sql';
```
*Expected Result:* 1 row returned.

---

## 7. Risks and Unresolved Decisions

| Risk / Observation | Impact | Proposed Mitigation |
|---|---|---|
| **In-Flight Checkout During Deploy** | A user who opened a checkout modal prior to code deployment might submit a legacy order ID. | Guard in `verifyAndActivatePayment` catches non-`v2_exclusive` orders, rejects with HTTP 410, and prompts user to initiate a fresh checkout. |
| **Historical Invoice Base/Tax Sum Differences** | 60 historical invoices recorded prior to Step 4B stored `amount_inr` equal to `total_inr` and `tax_inr` as informative (e.g., base ₹1,999 + tax ₹359.82 = total ₹1,999). | Sourcing `base_amount_paise` and `tax_paise` directly from `amount_inr` and `tax_inr` faithfully reflects the historical document issued to the customer. No invoice is retroactively rewritten. |
| **Non-Atomic DDL in MySQL 8.0** | DDL cannot be rolled back if an error occurs. | The dynamic SQL conditional checks guarantee complete idempotency; running the migration multiple times produces identical, clean results without crashing. |

---

## Summary & Next Step

This redesign strictly adheres to all safety rules:
1. Historical invoices are untouched.
2. Historical captured payments reflect their verified invoice snapshot.
3. Historical uncaptured payments have zero fabricated values.
4. Legacy checkouts are safely expired and cannot be activated.
5. Migration 037 is idempotent and protected against partial execution failures.

**STATUS:** All code and database alterations remain completely paused. Awaiting explicit user approval before creating `037_add_financial_snapshot_to_billing_payments.sql` or running `php database/migrate.php migrate`.
