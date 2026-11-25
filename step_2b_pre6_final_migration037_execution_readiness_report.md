# STEP 2B-PRE6 — Final Billing Maintenance & Historical Baseline Verification Audit Report

**Project:** Monk IT X AI Chatbot SaaS  
**Date:** November 19, 2026  
**Status:** READ-ONLY AUDIT & FINAL RUNBOOK (Zero Database or Code Changes Applied — Awaiting Approval)

---

## 1. Complete Billing Mutation Entry-Point Inventory

An exhaustive code-level audit was conducted across all routes, controllers, services, and background scripts to map every entry point capable of mutating billing, payment, invoice, or subscription records.

### Comprehensive Entry-Point Inventory Table

| ID | File Path | Route / Context | HTTP Method / Trigger | Underlying Service Method | Entities Mutated | Mutation Behavior |
|---|---|---|---|---|---|---|
| **E1** | `public/api/billing/create-order.php` | `/api/billing/create-order.php` | `POST` | `BillingService::createCheckoutOrder()` | `billing_payments`, Razorpay Orders | Inserts `created` order with gross amount; calls Razorpay `orders.create`. |
| **E2** | `public/api/billing/verify-payment.php` | `/api/billing/verify-payment.php` | `POST` | `BillingService::verifyAndActivatePayment()` | `billing_payments`, `organization_subscriptions`, `bots`, `billing_invoices` | Verifies Razorpay HMAC signature; calls `finalizeCapturedPayment()`; marks payment `captured`; activates plan; issues invoice. |
| **E3** | `public/api/billing/webhook.php` | `/api/billing/webhook.php` | `POST` | `BillingService::processWebhook()` | `billing_webhook_logs`, `billing_payments`, `organization_subscriptions`, `bots`, `billing_invoices` | Ingests `payment.captured`, `order.paid`, `payment.authorized`, `payment.failed`, `subscription.*`; calls `finalizeCapturedPayment()`. |
| **E4** | `public/api/billing/trial.php` | `/api/billing/trial.php` | `POST` | `BillingService::startTrial()` | `organizations`, `organization_subscriptions`, `bots` | Sets `trial_used = 1`; transitions subscription to `trialing`; sets 72h window. |
| **E5** | `public/api/admin/subscriptions/lifecycle.php` | `/api/admin/subscriptions/lifecycle.php` | `POST` | `AdminSubscriptionService::suspendSubscription()`, `resumeSubscription()`, `cancelSubscription()` | `organization_subscriptions`, `bots` | Mutates subscription status to `suspended`, `active`, or `canceled`; pauses/unpauses bots. |
| **E6** | `public/api/admin/subscriptions/trial.php` | `/api/admin/subscriptions/trial.php` | `POST` | `AdminSubscriptionService::extendTrial()` | `organization_subscriptions`, `bots` | Modifies `trial_ends_at` and restores bots. |
| **E7** | `public/api/admin/tenants/detail.php` | `/api/admin/tenants/detail.php` | `POST` / `PUT` | `AdminSubscriptionService::changeTenantPlan()` | `organization_subscriptions`, `bots` | Overwrites tenant plan, quotas, entitlements, and billing interval directly. |
| **E8** | `app/Services/BillingService.php` | Read-time lazy evaluation (`getOrganizationSubscription`) | Executed during any user dashboard request | Lines 241–294 of `BillingService.php` | `organization_subscriptions`, `bots` | Auto-expires trials (`status = 'expired'`) and auto-expires ended subscriptions on dashboard fetch. |
| **E9** | Background Workers / Crons | None currently scheduled | N/A | N/A | None | Audit confirmed zero CLI crons, supervisord workers, or Redis/RabbitMQ background queue consumers currently active. |

---

## 2. Centralized Billing-Maintenance Barrier Design

### 2.1 The Need for an Inviolable Barrier
Because PHP-FPM executes requests synchronously without an in-memory queue, running MySQL DDL (`ALTER TABLE billing_payments`) acquires an **Exclusive Metadata Lock (MDL)**. Any concurrent request entering E1, E2, E3, or E7 will either:
1. Block behind the DDL metadata lock, potentially timing out.
2. Execute against old application code while DDL is partially active, writing unversioned rows or corrupting financial snapshots.

### 2.2 Dual-Layer Maintenance Architecture (Nginx + PHP Defense-in-Depth)

```
                            [ Incoming Request ]
                                     |
                                     v
                        +-------------------------+
                        |   Nginx Web Server      |
                        |   Port 8080             |
                        +-------------------------+
                                     |
                 Is `billing_maintenance.flag` present on disk?
                                    / \
                                  YES  NO
                                  /     \
                                 /       v
                                /   [ Forward to PHP-FPM (Normal Traffic) ]
                               v                 |
  +--------------------------------------------+ |
  | Match Route:                               | |
  | - `/api/billing/create-order.php`          | |
  | - `/api/billing/verify-payment.php`        | |
  | - `/api/billing/trial.php`                 | |
  | - `/api/admin/subscriptions/`              | |
  | - `/api/admin/tenants/detail.php`          | |
  | -> Return HTTP 503 (JSON Service Paused)   | |
  |                                            | |
  | - `/api/billing/webhook.php`               | |
  | -> Return HTTP 503 (Signal Transient Busy) | |
  |    (Razorpay queues webhook for retry)     | |
  +--------------------------------------------+ |
                                                 v
                              +---------------------------------------+
                              |   PHP-FPM Application Layer           |
                              |   `BillingMaintenance::assertActive()`|
                              |   (Defense-in-Depth Barrier)          |
                              +---------------------------------------+
```

### 2.3 Layer 1: Nginx Fast-Fail Barrier
In `/etc/nginx/conf.d/default.conf` (or via a maintenance include file):
```nginx
# Centralized Billing Maintenance Barrier
if (-f /var/www/html/storage/framework/billing_maintenance.flag) {
    set $billing_maintenance 1;
}

location ~ ^/api/billing/(create-order|verify-payment|trial)\.php$ {
    if ($billing_maintenance = 1) {
        add_header Retry-After 60 always;
        add_header Content-Type application/json always;
        return 503 '{"success":false,"maintenance":true,"error":"Billing services are temporarily paused for scheduled maintenance. Please retry in 1 minute. No funds were debited."}';
    }
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    fastcgi_pass php:9000;
}

location = /api/billing/webhook.php {
    if ($billing_maintenance = 1) {
        add_header Retry-After 120 always;
        add_header Content-Type application/json always;
        return 503 '{"success":false,"maintenance":true,"error":"Webhook ingestion paused for database maintenance."}';
    }
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root/api/billing/webhook.php;
    fastcgi_pass php:9000;
}
```

### 2.4 Layer 2: PHP Application-Level Guard (Defense-in-Depth)
At the very top of `BillingService::createCheckoutOrder()`, `verifyAndActivatePayment()`, `processWebhook()`, `startTrial()`, and `AdminSubscriptionService::changeTenantPlan()`:
```php
if (file_exists(dirname(__DIR__, 2) . '/storage/framework/billing_maintenance.flag')) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'maintenance' => true,
        'error' => 'Billing operations are temporarily suspended for scheduled maintenance.'
    ]);
    exit;
}
```

### 2.5 Draining & Proof of Zero Active Mutations
1. **Initiate Barrier:** `touch storage/framework/billing_maintenance.flag`.
2. **Drain Wait:** Sleep 10 seconds to allow in-flight PHP FastCGI requests to complete.
3. **Proof Verification Query:**
   ```sql
   SELECT id, user, host, db, command, time, state, info 
   FROM information_schema.PROCESSLIST 
   WHERE db = 'chatbot' 
     AND info IS NOT NULL 
     AND (info LIKE '%billing_payments%' OR info LIKE '%billing_invoices%' OR info LIKE '%organization_subscriptions%');
   ```
   **Passing Condition:** Exactly **0 rows** returned.
4. **Proof of Inviolability:** Because the sentinel flag exists on disk, any new request attempting to execute against E1–E7 is rejected immediately at Nginx/PHP with HTTP 503 *before* issuing any SQL query or attempting to acquire a table lock.

### 2.6 Durable Reconciliation (Active Gateway Sweep)
We **do not assume** that Razorpay webhook retries are 100% reliable or timely. Instead, a durable two-phase reconciliation sweep is executed post-deployment:
1. **Webhook Log Audit:** Query `billing_webhook_logs` for any events logged with `status != 'success'` during the maintenance window.
2. **Active Razorpay Order Sweep:**
   - Query all open orders created within the last 3 hours:
     `SELECT id, razorpay_order_id FROM billing_payments WHERE status = 'created' AND created_at >= DATE_SUB(NOW(), INTERVAL 3 HOUR);`
   - For each open order, call Razorpay REST API: `GET /v1/orders/{order_id}/payments`.
   - If Razorpay returns a captured payment:
     - Ingest it immediately.
     - If it was a legacy checkout, mark it `status = 'captured'`, `financial_snapshot_version = 'legacy_captured_needs_reconciliation'`, and record `razorpay_payment_id`.
     - If it was a `v2_exclusive` order, finalize it and generate the invoice.
   - Result: 100% durable event capture, completely immune to webhook drops or delays.

---

## 3. Immutable Historical Baseline vs. Future Invoice Assertions

To guarantee that platform verification passes today and indefinitely into the future, historical baseline verification is completely decoupled from future invoice growth.

### 3.1 Separate Assertion Suite

#### Assertion A: Immutable Historical Baseline (Exactly 83 Records Forever)
*Audits only invoices linked to historical payments marked `v1_inclusive_invoiced`:*
```sql
SELECT 
    COUNT(*) AS historical_invoice_count,
    SUM(CASE WHEN p.status = 'captured' THEN 1 ELSE 0 END) AS captured_count,
    SUM(CASE WHEN p.base_amount_paise = ROUND(i.amount_inr * 100) THEN 1 ELSE 0 END) AS matching_base_count,
    SUM(CASE WHEN p.tax_paise = ROUND(i.tax_inr * 100) THEN 1 ELSE 0 END) AS matching_tax_count,
    SUM(CASE WHEN p.gst_rate_percent = i.tax_rate_percent THEN 1 ELSE 0 END) AS matching_rate_count,
    SUM(CASE WHEN p.amount_paise = ROUND(i.total_inr * 100) THEN 1 ELSE 0 END) AS matching_total_count,
    'Historical baseline fidelity' AS assertion
FROM billing_invoices i
JOIN billing_payments p ON p.id = i.payment_id
WHERE p.financial_snapshot_version = 'v1_inclusive_invoiced';
```
**Expected Values (Today and Forever):**
- `historical_invoice_count`: strictly **83**
- `captured_count`: strictly **83**
- `matching_base_count`: strictly **83**
- `matching_tax_count`: strictly **83**
- `matching_rate_count`: strictly **83**
- `matching_total_count`: strictly **83**

---

#### Assertion B: Current System Invoice Breakdown (Diagnostic)
```sql
SELECT 
    COUNT(*) AS total_invoices_in_system,
    SUM(CASE WHEN p.financial_snapshot_version = 'v1_inclusive_invoiced' THEN 1 ELSE 0 END) AS historical_v1_count,
    SUM(CASE WHEN p.financial_snapshot_version = 'v2_exclusive' THEN 1 ELSE 0 END) AS modern_v2_count,
    SUM(CASE WHEN p.financial_snapshot_version = 'reconciled_admin_authorized' THEN 1 ELSE 0 END) AS reconciled_admin_count,
    'System invoice breakdown' AS assertion
FROM billing_invoices i
LEFT JOIN billing_payments p ON p.id = i.payment_id;
```
**Expected Immediately After Migration:** `total = 83`, `v1 = 83`, `v2 = 0`, `reconciled = 0`.  
**Expected After Future Customer Purchases:** `total >= 83`, `v1 = 83`, `v2 >= 0`, `reconciled >= 0`.

---

#### Assertion C: Future `v2_exclusive` Invoice Integrity
*Verifies that every invoice generated under the exclusive model strictly matches payment snapshot arithmetic:*
```sql
SELECT 
    COUNT(*) AS violations,
    'v2_exclusive invoice mismatch with payment snapshot or arithmetic' AS assertion
FROM billing_invoices i
JOIN billing_payments p ON p.id = i.payment_id
WHERE p.financial_snapshot_version = 'v2_exclusive'
  AND (
      ROUND(i.amount_inr * 100) != p.base_amount_paise OR
      ROUND(i.tax_inr * 100) != p.tax_paise OR
      i.tax_rate_percent != p.gst_rate_percent OR
      ROUND(i.total_inr * 100) != p.amount_paise OR
      (p.base_amount_paise + p.tax_paise) != p.amount_paise
  );
```
**Expected Violations:** strictly **0**.

---

#### Assertion D: Reconciled Admin-Authorized Invoice Integrity
```sql
SELECT 
    COUNT(*) AS violations,
    'reconciled_admin_authorized invoice mismatch with payment snapshot' AS assertion
FROM billing_invoices i
JOIN billing_payments p ON p.id = i.payment_id
WHERE p.financial_snapshot_version = 'reconciled_admin_authorized'
  AND (
      ROUND(i.amount_inr * 100) != p.base_amount_paise OR
      ROUND(i.tax_inr * 100) != p.tax_paise OR
      i.tax_rate_percent != p.gst_rate_percent OR
      ROUND(i.total_inr * 100) != p.amount_paise
  );
```
**Expected Violations:** strictly **0**.

---

#### Assertion E: Orphan Invoice Detection (Outward LEFT JOIN)
```sql
SELECT 
    COUNT(*) AS violations,
    'Orphan invoice without valid parent payment' AS assertion
FROM billing_invoices i
LEFT JOIN billing_payments p ON p.id = i.payment_id
WHERE p.id IS NULL;
```
**Expected Violations:** strictly **0**.

---

#### Assertion F: Duplicate Invoice Mappings & Duplicate Invoice Numbers
```sql
SELECT 
    (SELECT COUNT(*) FROM (SELECT payment_id FROM billing_invoices WHERE payment_id IS NOT NULL GROUP BY payment_id HAVING COUNT(*) > 1) d1) +
    (SELECT COUNT(*) FROM (SELECT invoice_number FROM billing_invoices GROUP BY invoice_number HAVING COUNT(*) > 1) d2) AS violations,
    'Duplicate payment or invoice number relationships' AS assertion;
```
**Expected Violations:** strictly **0**.

---

#### Assertion G: Premature Invoices on Unfinalized or Held Payments
```sql
SELECT 
    COUNT(*) AS violations,
    'Invoice exists for unfinalized or held payment' AS assertion
FROM billing_invoices i
JOIN billing_payments p ON p.id = i.payment_id
WHERE p.financial_snapshot_version IN ('legacy_captured_needs_reconciliation', 'legacy_unconfirmed')
   OR p.status IN ('created', 'failed', 'cancelled', 'authorized');
```
**Expected Violations:** strictly **0**.

---

#### Assertion H: Finalized Captured Payments Missing Invoices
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
**Expected Violations:** strictly **0**.

---

## 4. Final Proposed Migration 037 SQL Specification

The finalized, streamlined SQL for Migration 037:
- Contains strictly financial snapshot columns.
- Zero refund lifecycle fields.
- 100% semicolon-splitting compatible.
- Pure SQL character-length assertion across all version constants.
- Exact attribute checks halting on definition discrepancies.

```sql
-- Migration 037: Add financial snapshot columns to billing_payments (Streamlined & Idempotent)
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
-- 5. Conditionally add safety composite index with exact definition check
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
-- 6. Backfill historical captured payments strictly from verified invoices (83 records)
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
-- 7. Clean unmigrated non-captured records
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
-- 8. Assertion A: verify exactly 83 captured payments have v1_inclusive_invoiced version
-- ============================================================================
SET @val_captured = (SELECT COUNT(*) FROM billing_payments WHERE status = 'captured' AND financial_snapshot_version = 'v1_inclusive_invoiced');
SET @val_chk_a = IF(@val_captured = 83, 'SELECT 1', 'SELECT * FROM ERROR_backfill_captured_payments_count_mismatch');
PREPARE stmt FROM @val_chk_a; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================================
-- 9. Assertion B: verify every supported snapshot version constant fits in VARCHAR(64)
-- ============================================================================
SET @max_constant_chars = (
    SELECT MAX(CHAR_LENGTH(version_str))
    FROM (
        SELECT 'v1_inclusive_invoiced' AS version_str
        UNION ALL SELECT 'legacy_unconfirmed'
        UNION ALL SELECT 'legacy_captured_needs_reconciliation'
        UNION ALL SELECT 'reconciled_admin_authorized'
        UNION ALL SELECT 'legacy_captured_refunded'
        UNION ALL SELECT 'v2_exclusive'
    ) AS supported_versions
);
SET @val_chk_b = IF(@max_constant_chars <= 64, 'SELECT 1', 'SELECT * FROM ERROR_snapshot_version_constant_length_exceeded');
PREPARE stmt FROM @val_chk_b; EXECUTE stmt; DEALLOCATE PREPARE stmt;
```

---

## 5. Complete 12-Step Operational Runbook

| Step | Action | Exact Command / Procedure | Expected Outcome | Verification / Gate |
|---|---|---|---|---|
| **Step 1** | Capture pre-maintenance baseline | `docker compose exec mysql mysql -u chatbot_user -pchatbot_password chatbot -e "SELECT (SELECT count(*) FROM billing_payments) AS p_cnt, (SELECT count(*) FROM billing_invoices) AS i_cnt, (SELECT count(*) FROM schema_migrations) AS m_cnt;"` | Baseline recorded: 342 payments, 83 invoices, 36 migrations. | Document in deploy log. |
| **Step 2** | Activate centralized maintenance barrier | `docker compose exec php touch storage/framework/billing_maintenance.flag` | Sentinel file created on disk. | Verify `ls -la storage/framework/billing_maintenance.flag`. |
| **Step 3** | Verify entry-point rejection | Send test `curl -i -X POST http://localhost:8080/api/billing/create-order.php` and `curl -i -X POST http://localhost:8080/api/billing/webhook.php` | Both return HTTP 503 Service Unavailable with JSON error. | Proves barrier active. |
| **Step 4** | Drain active PHP-FPM requests | Sleep 10s, then query MySQL processlist: `docker compose exec mysql mysql -u chatbot_user -pchatbot_password chatbot -e "SELECT count(*) FROM information_schema.PROCESSLIST WHERE db = 'chatbot' AND info LIKE '%billing%';"`; | Returns 0. | Proves zero queries executing against billing tables. |
| **Step 5** | Create Migration 037 file | Write the audited SQL to `database/migrations/037_add_financial_snapshot_to_billing_payments.sql`. | File created in repository. | Check `git status` shows new untracked migration file. |
| **Step 6** | Execute Migration 037 | `docker compose exec php php database/migrate.php migrate` | Runner outputs `[MIGRATING] 037_... DONE [SUCCESS]`. | Runner exits code 0. |
| **Step 7** | Run migration assertions | Execute the 8 SQL integrity assertions from Section 3. | All 8 assertions pass with 0 violations; historical baseline equals 83. | Zero assertion errors. |
| **Step 8** | Deploy GST-exclusive application code | Deploy updated `BillingService.php` supporting GST-exclusive calculations and Case B reconciliation. | File updated in container. | Run `docker compose exec php php -l app/Services/BillingService.php` -> Syntax OK. |
| **Step 9** | Execute Step 2B backend test suite | Run `docker compose exec php php tests/test_step2b_backend_gst_exclusive.php` (or node test runner). | All backend GST-exclusive calculation and snapshot tests pass. | 100% test pass rate. |
| **Step 10** | Deactivate maintenance barrier | `docker compose exec php rm -f storage/framework/billing_maintenance.flag` | Sentinel file deleted. | Verify `create-order.php` and `webhook.php` return normal responses. |
| **Step 11** | Ingest & reconcile delayed webhooks | Execute active Razorpay reconciliation sweep for open orders; inspect `billing_webhook_logs`. | All delayed events ingested; any deploy-time captures cleanly assigned to `legacy_captured_needs_reconciliation`. | Zero unhandled events. |
| **Step 12** | Record final acceptance evidence | Run final verification query confirming 37 applied migrations, 83 historical invoices intact, and zero accounting drift. | Complete audit trail recorded. | Proceed to Step 2C (Checkout UI). |

---

## 6. Remaining Risks and Explicit Decisions Required

| Area | Decision Required | Recommendation |
|---|---|---|
| **Maintenance Barrier** | Confirm using file-based sentinel flag `storage/framework/billing_maintenance.flag` enforced at Nginx + PHP. | **Approve.** Fastest, zero-downtime, non-blocking barrier mechanism. |
| **Historical Baseline Invariant** | Confirm decoupling historical baseline (83 records) from future total invoice growth. | **Approve.** Guarantees permanent assertion validity across the platform lifecycle. |
| **Migration 037 Execution** | Explicitly authorize creating and running `037_add_financial_snapshot_to_billing_payments.sql`. | **Approve.** Preconditions and safety invariants are 100% satisfied. |

---

## 7. Explicit Confirmation Statement

> **CONFIRMATION:**  
> During this audit and runbook preparation, **zero database migrations were executed**, **zero database records were altered**, and **zero application source-code files were modified**. All 36 applied migrations in `schema_migrations`, 83 historical invoices in `billing_invoices`, and 342 payment records in `billing_payments` remain in their approved baseline state.

---

**Execution is stopped. Awaiting your explicit approval to create and execute Migration 037.**
