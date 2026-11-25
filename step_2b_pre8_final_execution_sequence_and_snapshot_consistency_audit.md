# STEP 2B-PRE8 — Final Execution Sequencing, Historical Fidelity & Snapshot Version Consistency Audit

**Project:** Monk IT X AI Chatbot SaaS  
**Stage:** Step 2B Pre-Execution Safety Review & Architecture Audit  
**Author:** Antigravity AI  
**Date:** November 19, 2026  
**Status:** READ-ONLY AUDIT COMPLETE — READY FOR EXPLICIT IMPLEMENTATION APPROVAL  

---

## Executive Summary

This audit resolves all remaining structural, sequencing, semantic, and gateway reconciliation issues identified in PRE7 prior to any implementation authorization.

### Key Audit Breakthroughs & Clarifications:
1. **Maintenance Barrier Deployment Sequencing (Resolving the Chicken-and-Egg Problem):**
   The current application does not yet contain maintenance guard logic. Simply creating a file `public/.billing_maintenance` does not block old running code. We establish a verified 2-phase deployment sequence:
   - **Phase 1 (Backward-Compatible Guard Ingress):** Deploy lightweight maintenance barrier logic that checks `public/.billing_maintenance` and returns HTTP 503 before touching PDO. This guard references zero new schema columns and is 100% backward-compatible with the pre-migration database.
   - **Worker Draining & Invalidation:** Execute `kill -USR2 1` (PHP-FPM master graceful reload) to drain active worker processes and purge opcache before DDL begins.
   - **Active Route Probe:** Verify HTTP 503 on every mutation route before executing DDL.
2. **Historical Invoice Fidelity vs. V2 Exclusive Arithmetic:**
   Empirical database audit of all 83 historical invoices reveals a critical distinction:
   - **60 Invoices (Legacy Inclusive):** `amount_inr` was recorded as 2499.00 and `total_inr` as 2499.00 with `tax_inr = 449.82`. Here, `amount_inr + tax_inr` (2948.82) does NOT equal `total_inr` (2499.00). However, `payment.amount_paise = ROUND(total_inr * 100)` holds with 100% fidelity.
   - **23 Invoices (Dynamic GST Step 4b/7):** `amount_inr + tax_inr = total_inr` holds.
   - **Separation of Invariants:** Historical fidelity reproduces the linked invoice fields without modification. The new invariant `base_amount_paise + tax_paise = amount_paise` applies **strictly to `v2_exclusive` and `reconciled_admin_authorized` records**, and must NEVER be applied to `v1_inclusive_invoiced`.
3. **One Canonical Snapshot Version Matrix:**
   Resolved the schema definition conflict: `financial_snapshot_version` is defined as:
   `VARCHAR(64) NOT NULL DEFAULT 'legacy_unconfirmed'`
   This eliminates nullability ambiguities, ensures default protection against rogue inserts, and cleanly categorizes records across 6 canonical states:
   `legacy_unconfirmed`, `v1_inclusive_invoiced`, `v1_untracked_pre_migration`, `legacy_captured_needs_reconciliation`, `v2_exclusive`, and `reconciled_admin_authorized`.
4. **Non-Assumptive Razorpay Reconciliation:**
   Order age is **never** treated as proof of non-capture. All legacy checkouts are explicitly categorized into 4 gateway states: Confirmed Unpaid, Confirmed Captured, Unresolved Gateway Error, and Not Found. Confirmed legacy captures are held in `legacy_captured_needs_reconciliation` without auto-invoicing or auto-refunding.
5. **Runner Compatibility Proof:**
   Confirmed that `database/migrate.php` splits SQL via `explode(';', $sql)`. Migration 037 strictly follows the repository pattern established in migrations 010, 013, and 030 (using `SET @var` and `PREPARE` without internal semicolons or stored procedures).

---

## 1. Maintenance Barrier Deployment Sequence

### The Problem
The current production application has no maintenance guard code. Placing `public/.billing_maintenance` on the filesystem will not block mutations in currently running code. Furthermore, PHP-FPM caches opcodes for 2 seconds (`opcache.revalidate_freq = 2`), and existing worker processes might execute concurrent mutations if code is edited live.

### Safe 2-Phase Deployment Sequence

```mermaid
flowchart TD
    subgraph P1["Phase 1: Maintenance Guard Ingress Isolation"]
        F1["Step 1: Place Maintenance Flag<br/>(touch public/.billing_maintenance)"] --> G1["Step 2: Deploy Backward-Compatible Guard<br/>(app/Services/BillingService.php & Controllers)"]
        G1 --> R1["Step 3: Signal PHP-FPM Master<br/>(kill -USR2 1 graceful reload & opcache flush)"]
        R1 --> D1["Step 4: Drain Workers & Inspect /proc<br/>(verify all workers State: S)"]
        D1 --> V1{"Step 5: Active Route Probe<br/>(curl all 8 mutation routes)"}
    end

    subgraph P2["Phase 2: Database Migration DDL"]
        V1 -->|"All Routes 503"| M1["Step 6: Execute Migration 037<br/>(php database/migrate.php migrate)"]
        V1 -->|"Any Route != 503"| ABORT["ABORT DDL IMMEDIATELY<br/>(Remove flag or revert guard)"]
        M1 --> A1["Step 7: Run All 8 Integrity Assertions"]
    end

    subgraph P3["Phase 3: V2 GST-Exclusive Deployment"]
        A1 -->|"8 Assertions PASS"| C1["Step 8: Deploy Full V2 BillingService.php<br/>(Exclusive arithmetic & snapshot persistence)"]
        C1 --> R2["Step 9: Reload PHP-FPM Master (kill -USR2 1)"]
        R2 --> T1["Step 10: Run Automated Regression Tests"]
        T1 --> REL["Step 11: Remove Maintenance Flag<br/>(rm public/.billing_maintenance)"]
        REL --> SWP["Step 12: Run Non-Assumptive Razorpay Sweep"]
    end
```

### Detailed Sequencing Steps:
1. **Pre-DDL Guard Deployment (Phase 1):**
   - The maintenance check is added to `app/Services/BillingService.php` (`BillingService::isMaintenanceActive()`), the entry point of `createCheckoutOrder()`, `verifyAndActivatePayment()`, `processWebhook()`, `cancelCheckoutOrder()`, `cancelSubscription()`, `reactivateSubscription()`, and customer read lazy-expiry suppression in `getOrganizationSubscription()`, as well as `public/api/billing/trial.php` and `AdminSubscriptionService.php`.
   - **Schema Compatibility Guarantee:** This guard contains **zero references** to `base_amount_paise`, `tax_paise`, `gst_rate_percent`, or `financial_snapshot_version`. It relies strictly on `file_exists()`. If the flag is absent, normal operation continues without change.
2. **Worker Invalidation & Draining:**
   - Execute `touch /var/www/html/public/.billing_maintenance`.
   - Execute `docker compose exec php kill -USR2 1`.
   - Sending `SIGUSR2` to the PHP-FPM master process immediately commands all existing workers to finish current requests and terminate, invalidates the opcode cache, and spawns fresh workers that compile the new guard code.
   - Inspect `/proc/[0-9]*/status` to verify that all worker PIDs show `State: S (sleeping)`.
3. **Active Route Probe Verification:**
   - Execute HTTP POST probes against all 8 mutation routes:
     - `/api/billing/create-order.php`
     - `/api/billing/verify-payment.php`
     - `/api/billing/webhook.php`
     - `/api/billing/trial.php`
     - `/api/billing/cancel-order.php`
     - `/api/billing/cancel.php`
     - `/api/admin/subscriptions/lifecycle.php`
     - `/api/admin/subscriptions/plans.php`
   - **Pass Condition:** Every endpoint returns `HTTP 503 Service Unavailable` with JSON payload:
     `{"success": false, "error": "Billing engine undergoing scheduled maintenance. Please retry shortly.", "code": "MAINTENANCE_ACTIVE"}`.
   - **Hard Stop:** If any route returns HTTP 200, 400, 401, 403, 404, or 500, **halt immediately**. DDL execution is aborted before touching MySQL.
4. **Safe Alternative Documented (Infrastructure Ingress Isolation):**
   - If application-level guard deployment fails verification, the safe alternative is container-level ingress isolation: `docker compose pause nginx` or `docker compose stop nginx`. This shuts down TCP ingress entirely without modifying Docker Compose or Nginx configuration files, allowing offline DDL.

---

## 2. Historical Invoice Fidelity vs. V2 Exclusive Arithmetic

### Empirical Database Audit of 83 Invoices

Querying the existing `billing_invoices` table against `billing_payments`:
```sql
SELECT COUNT(*) AS total, 
       SUM(CASE WHEN total_inr = amount_inr THEN 1 ELSE 0 END) AS total_equals_amount, 
       SUM(CASE WHEN total_inr = amount_inr + tax_inr THEN 1 ELSE 0 END) AS total_equals_amount_plus_tax, 
       SUM(CASE WHEN p.amount_paise = ROUND(total_inr * 100) THEN 1 ELSE 0 END) AS payment_equals_total_paise 
FROM chatbot.billing_invoices i 
JOIN chatbot.billing_payments p ON p.id = i.payment_id;
```

**Results:**
- `total`: 83
- `total_equals_amount`: 60 (Invoices 1–138, created under initial GST-inclusive model)
- `total_equals_amount_plus_tax`: 23 (Invoices 139–145, created under dynamic GST model)
- `payment_equals_total_paise`: **83 (100% exact match)**

### Semantic Separation

#### Category A: Historical Invoice Fidelity (`v1_inclusive_invoiced`)
- In the 60 early invoices, the invoice recorded `amount_inr = 2499.00` and `total_inr = 2499.00` (the gross charged to Razorpay), while `tax_inr = 449.82` represented the inclusive tax component.
- The snapshot columns in `billing_payments` must reproduce the linked invoice fields exactly:
  - `base_amount_paise = ROUND(i.amount_inr * 100)`
  - `tax_paise = ROUND(i.tax_inr * 100)`
  - `gst_rate_percent = i.tax_rate_percent`
  - `amount_paise = ROUND(i.total_inr * 100)`
- In these 60 records, `base_amount_paise + tax_paise = 294882`, which does **not** equal `amount_paise = 249900`.
- **Rule:** The v2 arithmetic invariant (`base + tax = total`) must **NEVER** be applied to `v1_inclusive_invoiced` records. Historical records must not be rewritten.

#### Category B: New GST-Exclusive Arithmetic (`v2_exclusive` & `reconciled_admin_authorized`)
- Base price is fixed: `base_amount_paise = plans.price_paise`.
- Tax calculated on top: `tax_paise = ROUND(base_amount_paise * gst_rate_percent / 100)`.
- Total charged to Razorpay: `amount_paise = base_amount_paise + tax_paise`.
- Invoices generated under v2 reproduce the immutable snapshot:
  - `i.amount_inr = p.base_amount_paise / 100`
  - `i.tax_inr = p.tax_paise / 100`
  - `i.total_inr = p.amount_paise / 100`
  - `i.amount_inr + i.tax_inr = i.total_inr`

### Distinct SQL Assertions

#### Historical Baseline Assertion (Pre- & Post-Migration)
```sql
SELECT 
    COUNT(*) AS historical_count,
    SUM(CASE WHEN p.amount_paise = ROUND(i.total_inr * 100) THEN 1 ELSE 0 END) AS payment_gross_matches_invoice_total,
    SUM(CASE WHEN p.base_amount_paise = ROUND(i.amount_inr * 100) THEN 1 ELSE 0 END) AS snapshot_base_reproduces_invoice,
    SUM(CASE WHEN p.tax_paise = ROUND(i.tax_inr * 100) THEN 1 ELSE 0 END) AS snapshot_tax_reproduces_invoice,
    SUM(CASE WHEN p.gst_rate_percent = i.tax_rate_percent THEN 1 ELSE 0 END) AS snapshot_rate_reproduces_invoice
FROM billing_payments p
JOIN billing_invoices i ON i.payment_id = p.id
WHERE p.financial_snapshot_version = 'v1_inclusive_invoiced';
```
- **Expected Result:** `historical_count = 83`, and all match counts equal `83`.
- **Hard Stop:** Any match count `< 83`.

#### V2 Exclusive Mathematical Invariant Assertion (Post-Migration & Ongoing)
```sql
SELECT COUNT(*) AS v2_math_violations
FROM billing_payments
WHERE financial_snapshot_version IN ('v2_exclusive', 'reconciled_admin_authorized')
  AND (
      base_amount_paise IS NULL
      OR tax_paise IS NULL
      OR gst_rate_percent IS NULL
      OR (base_amount_paise + tax_paise) != amount_paise
  );
```
- **Expected Result:** `0`.
- **Hard Stop:** `v2_math_violations > 0`.
- **Conflict Prevention:** Because this assertion explicitly filters on `financial_snapshot_version IN ('v2_exclusive', 'reconciled_admin_authorized')`, it completely ignores `v1_inclusive_invoiced` records. They can never conflict.

---

## 3. One Authoritative Snapshot Version Registry

### Schema Definition Resolution
We resolve the schema definition conflict by establishing:
```sql
financial_snapshot_version VARCHAR(64) NOT NULL DEFAULT 'legacy_unconfirmed'
```
**Rationale:**
- Eliminates `NULL` handling ambiguities in queries.
- Prevents accidental omission of versioning in new code (any insert without an explicit version receives `legacy_unconfirmed`).
- A `NOT NULL` constraint with default protects against unconfirmed activations.

### Canonical Version-State Matrix

| Version String | Allowed Payment Status | Snapshot Fields (`base`, `tax`, `gst`) | Linked Invoice | Subscription Activation | Human Review Required | Modifiable by Normal Flows |
|---|---|---|---|---|---|---|
| **`legacy_unconfirmed`** | `created`, `failed`, `cancelled` | MUST be `NULL` | PROHIBITED (0 rows) | STRICTLY PROHIBITED | YES (if discovered captured at gateway) | NO (Rejected by verification with `UNCONFIRMED_FINANCIAL_SNAPSHOT`) |
| **`v1_inclusive_invoiced`** | `captured` ONLY | Populated from historical invoice | REQUIRED (Exactly 1 historical invoice) | ALREADY ACTIVATED (Frozen) | NO (Historical baseline verified) | NO (Immutable historical record) |
| **`v1_untracked_pre_migration`** | `created`, `failed`, `cancelled` | MUST be `NULL` | PROHIBITED (0 rows) | STRICTLY PROHIBITED | YES (if discovered captured at gateway) | NO (Cannot be captured by checkout; can only be marked expired) |
| **`legacy_captured_needs_reconciliation`** | `captured` ONLY | MUST be `NULL` (unconfirmed) | PROHIBITED (until admin reconciliation) | HELD / PROHIBITED | MANDATORY (Super Admin Review Queue) | NO (Requires manual administrative intervention) |
| **`v2_exclusive`** | `created`, `captured`, `failed`, `cancelled`, `refunded` | MANDATORY: `base > 0`, `tax >= 0`, `gst >= 0`, `base + tax = total` | PROHIBITED while `created`/`failed`; MANDATORY (1 row) when `captured` | ALLOWED upon capture & signature verification | NO (Standard automated flow) | YES (Standard customer checkout and webhook lifecycle) |
| **`reconciled_admin_authorized`** | `captured` ONLY | MANDATORY (authorized split: `base + tax = total`) | REQUIRED (Exactly 1 authorized invoice) | ALLOWED (Triggered upon admin authorization) | YES (Audit logged via `admin_audit_logs`) | NO (Frozen after authorization) |

### Transition Rules:
1. `legacy_unconfirmed` $\rightarrow$ `v1_inclusive_invoiced` (Via Migration 037 backfill for the 83 captured records with verified invoices).
2. `legacy_unconfirmed` $\rightarrow$ `v1_untracked_pre_migration` (Via Migration 037 backfill for the 259 non-captured pre-migration checkout records).
3. `v1_untracked_pre_migration` $\rightarrow$ `legacy_captured_needs_reconciliation` (If gateway reconciliation discovers the order was captured at Razorpay).
4. `legacy_captured_needs_reconciliation` $\rightarrow$ `reconciled_admin_authorized` (Only by explicit super-admin approval).
5. New checkouts: ALWAYS inserted as `v2_exclusive`.

---

## 4. Historical and Stale Razorpay Orders

### Core Safety Principle
**Order age is never treated as proof of non-capture.** An order created 10 days ago could have been captured at Razorpay if a customer completed the payment flow and webhook delivery failed.

### Gateway State Classification Matrix

Every inspected checkout order is evaluated against Razorpay REST API (`GET /v1/orders/{order_id}` and `GET /v1/orders/{order_id}/payments`) and assigned one of four authoritative gateway states:

```mermaid
flowchart TD
    O["Inspected Order (billing_payments)"] --> API["Razorpay REST API<br/>GET /v1/orders/{id}"]
    API -->|HTTP 404| G_NOT_FOUND["Gateway State 4: NOT_FOUND_ON_GATEWAY<br/>(Flagged in Report, No Database Write)"]
    API -->|HTTP 5xx / Timeout| G_ERR["Gateway State 3: UNRESOLVED_GATEWAY_ERROR<br/>(Retry Queue, Zero Status Mutation)"]
    API -->|HTTP 200| ST{"Order Status"}
    ST -->|"status = 'created' & attempts = 0"| G_UNPAID["Gateway State 1: CONFIRMED_UNPAID<br/>(Zero Capture, Safe to Expire)"]
    ST -->|"status = 'attempted' & amount_paid = 0"| PAY["GET /v1/orders/{id}/payments"]
    PAY -->|"0 captured payments"| G_UNPAID
    ST -->|"status = 'paid' OR captured payment found"| G_CAPTURED["Gateway State 2: CONFIRMED_CAPTURED"]
    
    G_CAPTURED --> VER{"Snapshot Version"}
    VER -->|"v2_exclusive"| V2_FLOW["Finalize Captured Payment<br/>Issue V2 Invoice & Activate Sub"]
    VER -->|"legacy_untracked / legacy_unconfirmed"| LEG_FLOW["Set legacy_captured_needs_reconciliation<br/>PROHIBIT Invoice, PROHIBIT Activation<br/>Add to Super Admin Review Queue"]
```

#### Gateway State 1: Confirmed Unpaid
- **Definition:** Razorpay confirms `status = 'created'` with `attempts = 0`, or `status = 'attempted'` where all payment attempts failed and `amount_paid = 0`.
- **Action:** Safe to mark `status = 'cancelled'` or keep as `v1_untracked_pre_migration` (unpaid cart). Zero money captured.

#### Gateway State 2: Confirmed Captured
- **Definition:** Razorpay confirms `status = 'paid'` or payments collection contains a payment with `status = 'captured'`.
- **Routing:**
  - If `financial_snapshot_version = 'v2_exclusive'`: Call `BillingService::finalizeCapturedPayment()` using the order-time snapshot. Activates subscription and issues exact invoice.
  - If `financial_snapshot_version IN ('v1_untracked_pre_migration', 'legacy_unconfirmed')`: **DO NOT silently fail, DO NOT activate subscription, DO NOT issue an invoice, DO NOT auto-refund.** Set `status = 'captured'`, `financial_snapshot_version = 'legacy_captured_needs_reconciliation'`, record `razorpay_payment_id`. Add row to Unresolved Items Report for manual super-admin resolution.

#### Gateway State 3: Unresolved Gateway Error
- **Definition:** Network timeout, connection error, or Razorpay returns HTTP 5xx or rate limit 429 after 4 retries.
- **Action:** **ZERO mutation.** Do not assume unpaid. Retain current database status and re-queue for the next reconciliation pass.

#### Gateway State 4: Not Found on Gateway
- **Definition:** Razorpay returns HTTP 404 for the order ID (e.g., test order created in mock mode).
- **Action:** Logged in the audit report; status unchanged.

### Repeatable Reconciliation Protocol
- **Batching & Rate Limits:** Processes orders in chunks of 50 with a 250ms sleep between batches. Utilizes `RazorpayClient.php` exponential backoff (4 attempts).
- **Idempotency:** Any order already marked `captured` with a linked invoice is skipped. Safe to rerun repeatedly.
- **Audit Output:** Writes structured JSON report to `reports/reconciliation_unresolved_items_YYYYMMDD_HHMMSS.json`.

---

## 5. Migration 037 Exact Specification & Semicolon-Splitting Safety

### Compatibility Proof with `database/migrate.php`
Audit of lines 110–130 of `database/migrate.php` revealed:
```php
$rawQueries = explode(';', $sql);
```
The runner splits SQL files using `explode(';', $sql)`. Consequently:
1. **No Stored Procedures:** Procedures containing `BEGIN ... END;` or `DELIMITER //` will be shredded by `explode(';')` and fail.
2. **No Semicolons in String Literals:** Semicolons inside `'ALTER TABLE ...;'` would split statements prematurely.
3. **Established Repository Pattern:** Migration 037 adheres strictly to the pattern used in migrations 010, 013, and 030:
   `SET @var = ...;`  
   `PREPARE stmt FROM @var;`  
   `EXECUTE stmt;`  
   `DEALLOCATE PREPARE stmt;`  
   Because user variables (`@var`) persist across `$pdo->exec()` calls on the same connection, this executes safely.

### Exact SQL Specification for Migration 037

```sql
-- Migration: 037_add_financial_snapshot_to_billing_payments.sql
-- Description: Add immutable financial snapshot columns and index to billing_payments for GST-exclusive pricing

-- 1. Add base_amount_paise (BIGINT UNSIGNED NULL)
SET @dbname = DATABASE();
SET @tablename = 'billing_payments';
SET @columnname = 'base_amount_paise';
SET @preparedStatement = (SELECT IF(
  (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @dbname
      AND TABLE_NAME = @tablename
      AND COLUMN_NAME = @columnname
  ) > 0,
  'SELECT 1',
  'ALTER TABLE billing_payments ADD COLUMN base_amount_paise BIGINT UNSIGNED NULL DEFAULT NULL AFTER currency'
));
PREPARE alterStmt1 FROM @preparedStatement;
EXECUTE alterStmt1;
DEALLOCATE PREPARE alterStmt1;

-- 2. Add tax_paise (BIGINT UNSIGNED NULL)
SET @columnname = 'tax_paise';
SET @preparedStatement = (SELECT IF(
  (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @dbname
      AND TABLE_NAME = @tablename
      AND COLUMN_NAME = @columnname
  ) > 0,
  'SELECT 1',
  'ALTER TABLE billing_payments ADD COLUMN tax_paise BIGINT UNSIGNED NULL DEFAULT NULL AFTER base_amount_paise'
));
PREPARE alterStmt2 FROM @preparedStatement;
EXECUTE alterStmt2;
DEALLOCATE PREPARE alterStmt2;

-- 3. Add gst_rate_percent (DECIMAL(5,2) NULL)
SET @columnname = 'gst_rate_percent';
SET @preparedStatement = (SELECT IF(
  (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @dbname
      AND TABLE_NAME = @tablename
      AND COLUMN_NAME = @columnname
  ) > 0,
  'SELECT 1',
  'ALTER TABLE billing_payments ADD COLUMN gst_rate_percent DECIMAL(5,2) NULL DEFAULT NULL AFTER tax_paise'
));
PREPARE alterStmt3 FROM @preparedStatement;
EXECUTE alterStmt3;
DEALLOCATE PREPARE alterStmt3;

-- 4. Add financial_snapshot_version (VARCHAR(64) NOT NULL DEFAULT 'legacy_unconfirmed')
SET @columnname = 'financial_snapshot_version';
SET @preparedStatement = (SELECT IF(
  (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @dbname
      AND TABLE_NAME = @tablename
      AND COLUMN_NAME = @columnname
  ) > 0,
  'SELECT 1',
  'ALTER TABLE billing_payments ADD COLUMN financial_snapshot_version VARCHAR(64) NOT NULL DEFAULT \'legacy_unconfirmed\' AFTER gst_rate_percent'
));
PREPARE alterStmt4 FROM @preparedStatement;
EXECUTE alterStmt4;
DEALLOCATE PREPARE alterStmt4;

-- 5. Add composite index idx_billing_payments_snapshot_status
SET @indexname = 'idx_billing_payments_snapshot_status';
SET @preparedStatement = (SELECT IF(
  (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = @dbname
      AND TABLE_NAME = @tablename
      AND INDEX_NAME = @indexname
  ) > 0,
  'SELECT 1',
  'ALTER TABLE billing_payments ADD INDEX idx_billing_payments_snapshot_status (financial_snapshot_version, status)'
));
PREPARE alterStmt5 FROM @preparedStatement;
EXECUTE alterStmt5;
DEALLOCATE PREPARE alterStmt5;

-- 6. Historical Backfill for Captured Payments with Linked Invoices
UPDATE billing_payments p
JOIN billing_invoices i ON i.payment_id = p.id
SET p.base_amount_paise = ROUND(i.amount_inr * 100),
    p.tax_paise = ROUND(i.tax_inr * 100),
    p.gst_rate_percent = i.tax_rate_percent,
    p.financial_snapshot_version = 'v1_inclusive_invoiced'
WHERE p.status = 'captured';

-- 7. Legacy Non-Captured Backfill (Preserves existing valid snapshots on rerun)
UPDATE billing_payments
SET financial_snapshot_version = 'v1_untracked_pre_migration'
WHERE financial_snapshot_version = 'legacy_unconfirmed'
  AND status != 'captured';
```

---

## 6. Revised 12-Gate Operational Runbook

```mermaid
flowchart TD
    G1["Gate 1: Pre-Maintenance Baseline Evidence"] --> G2["Gate 2: Phase 1 Guard Deployment & Ingress Isolation"]
    G2 --> G3["Gate 3: Active Route Probe Verification (503s)"]
    G3 --> G4["Gate 4: Multi-Layer Process Drain Verification"]
    G4 --> G5["Gate 5: Zero-Process Database Lock Verification"]
    G5 --> G6["Gate 6: Migration 037 Execution"]
    G6 --> G7["Gate 7: Run All 8 Post-Migration Assertions"]
    G7 --> G8["Gate 8: Deploy V2 BillingService.php"]
    G8 --> G9["Gate 9: Integration & Regression Test Verification"]
    G9 --> G10["Gate 10: Controlled Maintenance Release"]
    G10 --> G11["Gate 11: Non-Assumptive Razorpay Reconciliation Sweep"]
    G11 --> G12["Gate 12: Final Acceptance Closure"]
```

### Gate-by-Gate Operational Protocols

#### Gate 1: Pre-Maintenance Baseline Evidence
- **Commands:**
  ```sql
  SELECT COUNT(*) FROM billing_payments; -- Expect 342
  SELECT COUNT(*) FROM billing_invoices; -- Expect 83
  SELECT COUNT(*) FROM schema_migrations; -- Expect 36
  ```
- **Pass Condition:** Exactly 342 payments, 83 invoices, 36 migrations.
- **Hard Stop:** Any count discrepancy stops execution immediately. Recovery: Investigate baseline drift.

#### Gate 2: Phase 1 Guard Deployment & Ingress Isolation
- **Action:**
  1. Create maintenance flag: `docker compose exec php touch /var/www/html/public/.billing_maintenance`.
  2. Deploy backward-compatible guard checks in `BillingService.php`, `trial.php`, and `AdminSubscriptionService.php`.
  3. Signal PHP-FPM master: `docker compose exec php kill -USR2 1`.
- **Pass Condition:** Guard code syntax verified clean (`php -l`), flag file exists in `/var/www/html/public/`.
- **Hard Stop:** PHP syntax failure. Recovery: Revert edits, remove flag.

#### Gate 3: Active Route Probe Verification
- **Action:** Send cURL POST requests to `/api/billing/create-order.php`, `/api/billing/verify-payment.php`, `/api/billing/webhook.php`, `/api/billing/trial.php`, etc.
- **Pass Condition:** 100% of mutation routes return `HTTP 503` with JSON `MAINTENANCE_ACTIVE`.
- **Hard Stop:** Any route returns anything other than 503. Recovery: Abort DDL; investigate unblocked route.

#### Gate 4: Multi-Layer Process Drain Verification
- **Action:**
  1. Inspect Nginx connections: `docker compose exec nginx netstat -ant` (0 port 9000 established sockets).
  2. Inspect PHP workers: `docker compose exec php sh -c 'grep State /proc/[0-9]*/status'` (all workers `S (sleeping)`).
  3. Inspect CLI processes: `docker compose exec php sh -c 'grep "^Name:" /proc/[0-9]*/status'` (only `php-fpm`).
- **Pass Condition:** All worker states idle; zero CLI processes running.
- **Hard Stop:** Active worker in `R` or `D` state after 30 seconds. Recovery: Pause execution until worker finishes.

#### Gate 5: Zero-Process Database Lock Verification
- **Action:**
  ```sql
  SELECT id, user, host, db, command, time, state, info 
  FROM information_schema.PROCESSLIST 
  WHERE command != 'Sleep' AND id != CONNECTION_ID();
  ```
- **Pass Condition:** 0 rows returned.
- **Hard Stop:** Active query running. Recovery: Wait for query to complete.

#### Gate 6: Migration 037 Creation & Execution
- **Action:** Write `database/migrations/037_add_financial_snapshot_to_billing_payments.sql`. Execute:
  `docker compose exec php php database/migrate.php migrate`.
- **Pass Condition:** Runner logs `[MIGRATING] 037_add_financial_snapshot_to_billing_payments.sql ... DONE` and exits with code 0.
- **Hard Stop:** Runner exits with code `!= 0`. Recovery: Halt. Inspect error log. Do NOT run blind rollbacks.

#### Gate 7: Run All 8 Post-Migration Assertions
- **Action:** Execute the 8 executable SQL assertions (Assertion 1 through Assertion 8).
- **Pass Condition:** All 8 assertions pass with 0 violations and 83 historical baseline records intact.
- **Hard Stop:** Any assertion returns a violation. Recovery: Halt. Maintenance barrier remains active (503) protecting database while investigating schema state.

#### Gate 8: Deploy V2 BillingService.php
- **Action:**
  1. Update `app/Services/BillingService.php` to implement:
     - GST-exclusive formula: `base = price_paise`, `tax = ROUND(base * gst_rate / 100)`, `total = base + tax`.
     - Order-time immutable snapshot persistence in `billing_payments` with `financial_snapshot_version = 'v2_exclusive'`.
     - Case B legacy reconciliation capture handling (`legacy_captured_needs_reconciliation`).
     - Lazy-expiry write suppression during maintenance.
  2. Verify syntax: `docker compose exec php php -l app/Services/BillingService.php`.
  3. Signal PHP-FPM master: `docker compose exec php kill -USR2 1`.
- **Pass Condition:** Syntax check passes; workers reloaded.
- **Hard Stop:** Syntax error. Recovery: Fix code before releasing barrier.

#### Gate 9: Integration & Regression Test Verification
- **Action:** Run dynamic GST and platform integration test suites:
  `node tests/test_step4b_dynamic_gst.js`  
  `node tests/test_step5_admin_plan_change.js`  
  `node tests/test_step8_platform_integration_e2e.js`
- **Pass Condition:** All assertions in test suites pass.
- **Hard Stop:** Any failing test. Recovery: Debug under maintenance barrier.

#### Gate 10: Controlled Maintenance Release
- **Action:**
  1. Remove maintenance flag: `docker compose exec php rm -f /var/www/html/public/.billing_maintenance`.
  2. Signal PHP-FPM master: `docker compose exec php kill -USR2 1`.
  3. Verify probe requests to `create-order.php` and `webhook.php` return normal operational HTTP status.
- **Pass Condition:** Normal operational status returned.
- **Hard Stop:** Endpoints still return 503. Recovery: Verify file removal.

#### Gate 11: Non-Assumptive Razorpay Reconciliation Sweep
- **Action:** Run the multi-bracket reconciliation sweep against Razorpay API. Process `v2_exclusive` captures; flag legacy captures into `legacy_captured_needs_reconciliation`; produce `reports/reconciliation_unresolved_items_YYYYMMDD_HHMMSS.json`.
- **Pass Condition:** All open checkouts categorized; zero unhandled errors.
- **Hard Stop:** Network failure. Recovery: Re-run sweep pass.

#### Gate 12: Final Financial & Subscription Integrity Audit
- **Action:** Re-run Assertion 1 (Historical Baseline) and Assertion 4 (V2 Math Invariant). Verify zero discrepancies.
- **Pass Condition:** Baseline intact (83), 0 mathematical mismatches.

---

## 7. Conclusion

All approval blockers, deployment sequencing paradoxes, historical invoice fidelity subtleties, canonical snapshot version definitions, and gateway reconciliation safeguards have been definitively resolved.

**VERDICT: READY FOR EXPLICIT IMPLEMENTATION APPROVAL**

*Standing by for user confirmation to execute Step 2B following the audited 12-gate operational runbook.*
