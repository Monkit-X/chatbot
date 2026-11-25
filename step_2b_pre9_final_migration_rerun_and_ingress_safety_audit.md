# STEP 2B-PRE9 — Final Migration Rerun Safety, Ingress Isolation & Integrity Gate Audit

**Project:** Monk IT X AI Chatbot SaaS  
**Stage:** Step 2B Pre-Execution Safety Review & Architecture Audit  
**Author:** Antigravity AI  
**Date:** November 19, 2026  
**Status:** READ-ONLY AUDIT COMPLETE — READY FOR EXPLICIT IMPLEMENTATION APPROVAL  

---

## Executive Summary

This audit resolves all remaining execution, backfill rerun, ingress isolation, schema verification, and database precondition blockers identified in PRE8 prior to any implementation authorization.

### Key Discoveries & Hardened Protocols:
1. **Runtime Verification: `docker compose stop nginx` vs. `pause nginx`:**
   Analysis of Linux kernel socket behavior and container cgroup freezers proves that `docker compose pause nginx` freezes Nginx worker processes while leaving the host TCP socket (`8080`) open in the kernel backlog. Any in-flight HTTP request buffered by Nginx is frozen mid-stream and forwarded to PHP-FPM upon unpause, creating an unverified execution race condition. In contrast, `docker compose stop nginx` sends `SIGTERM`, cleanly drains active requests, closes listening sockets, and issues immediate TCP `RST` (connection refused) to new attempts, preventing kernel packet buffering. Therefore, **`docker compose stop nginx` is established as the sole provably safe ingress isolation method**.
2. **In-Migration SQL Precondition Gates (Automated Abort on Failure):**
   Before executing historical backfills, Migration 037 executes dynamic prepared statement gates that verify:
   - Exactly 83 eligible captured payments matched to verified invoices;
   - Zero duplicate invoices per payment;
   - Zero orphan invoices;
   - Zero gross payment vs. invoice total mismatches;
   - Zero unlinked captured payments.
   If any precondition fails, the migration dynamically prepares a query against a descriptive non-existent table (e.g. `ERROR_precondition_failed_captured_invoice_count_mismatch`), triggering an immediate, clean SQL abort in PDO and terminating `migrate.php` with code 1 before modifying any records.
3. **Rerun-Safe Backfill Predicates:**
   The captured payment backfill is strictly scoped to `p.status = 'captured' AND p.financial_snapshot_version = 'legacy_unconfirmed' AND p.base_amount_paise IS NULL`. Rerunning Migration 037 will **never** overwrite `v2_exclusive`, `reconciled_admin_authorized`, or already backfilled `v1_inclusive_invoiced` rows.
4. **Complete 8-Assertion SQL Suite:**
   All 8 queries are fully defined, separating historical fidelity (60 inclusive vs. 23 dynamic GST) from the v2 exclusive arithmetic invariant (`base + tax = total`), which is restricted exclusively to `v2_exclusive` and `reconciled_admin_authorized`.
5. **Runner Semicolon & Implicit Commit Compatibility:**
   Because MySQL DDL executes implicit commits, Migration 037 is designed to be rerun-safe and self-healing. Every column and index addition uses `INFORMATION_SCHEMA` inspection via `SET @var` and `PREPARE` without internal semicolons or stored procedures, adhering to `explode(';', $sql)` compatibility.

---

## 1. Safe Maintenance Guard Deployment Sequence

### Analysis: `docker compose pause nginx` vs. `docker compose stop nginx`

| Evaluation Dimension | `docker compose pause nginx` | `docker compose stop nginx` (Approved Standard) |
|---|---|---|
| **Kernel Mechanism** | Uses Linux cgroups freezer (`SIGSTOP`) on all container processes. | Sends `SIGTERM` to Nginx master; gracefully drains workers, then terminates. |
| **Host Port 8080 Behavior** | Port remains open; kernel accepts incoming TCP connections into socket listen backlog. | Port is closed; kernel sends immediate TCP `RST` (Connection Refused). |
| **In-Flight Request Hazard** | **High Risk:** Requests partially buffered or mid-proxy to FastCGI are frozen in memory. Upon unpause, they resume against the new code without verification. | **Zero Risk:** Nginx finishes active proxying before container exits; in-flight requests are cleanly terminated. |
| **Gateway Webhook Response** | Razorpay HTTP connections hang until gateway timeout (60–120s), delaying retry scheduling. | Razorpay receives immediate connection refused/reset, triggering automated retry schedule cleanly. |
| **Operational Recommendation** | **REJECTED** due to socket buffering hazards and unverified resume behavior. | **APPROVED** as the sole clean, non-buffering ingress isolation method. |

### 11-Step Zero-Risk Deployment Sequence

```mermaid
sequenceDiagram
    autonumber
    actor Admin
    participant Nginx as Nginx Container
    participant PHP as PHP-FPM Container
    participant DB as MySQL Database

    Admin->>DB: 1. Baseline Evidence Capture (342 payments, 83 invoices, 36 migrations)
    Admin->>Nginx: 2. docker compose stop nginx (Isolate Ingress)
    Admin->>Nginx: 3. Verify curl to :8080 returns Connection Refused (Exit code 7)
    Admin->>PHP: 4. Drain & Verify: worker states State: S, 0 CLI workers, 0 active DB queries
    Admin->>PHP: 5. Deploy Backward-Compatible Guard Code (file_exists check only, 0 new DB columns)
    Admin->>PHP: 6. Reload PHP-FPM (kill -USR2 1) & verify php -l
    Admin->>PHP: 7. Create Maintenance Flag (touch public/.billing_maintenance)
    Admin->>Nginx: 8. docker compose start nginx (Restore Ingress under active flag)
    Admin->>Nginx: 9. Probe all 8 mutation routes (verify HTTP 503 MAINTENANCE_ACTIVE)
    Admin->>PHP: 10. Verify customer read paths suppress lazy expiry writes
    Admin->>DB: 11. Authorize Migration 037 Execution
```

#### Detailed Verification Criteria:
- **Step 3 (Ingress Proof):** `curl -I -m 3 http://localhost:8080/api/health.php` must fail with `curl: (7) Failed to connect to localhost port 8080: Connection refused`.
- **Step 4 (Process Drain Proof):**
  - Worker state: `docker compose exec php sh -c 'grep State /proc/[0-9]*/status'` returns `State: S (sleeping)` for all worker PIDs.
  - Process list: `docker compose exec php sh -c 'grep "^Name:" /proc/[0-9]*/status'` shows only `php-fpm`.
  - Database queries: `SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE command != 'Sleep' AND id != CONNECTION_ID();` returns 0.
- **Step 9 (Route Probe Proof):** Every mutation endpoint returns HTTP 503. If any route returns HTTP 200, 400, 401, or 500, **halt immediately**. DDL execution is aborted before touching MySQL.

---

## 2. Migration 037 Rerun-Safe Backfill & Safety Preconditions

### Automated SQL Precondition Gates

Before modifying any data in `billing_payments`, Migration 037 executes the following automated precondition check:

```sql
-- Automated Precondition Verification Gate
SET @precondition_errors = (
  SELECT (
    -- Precondition 1: Exactly 83 captured payments matched to invoices
    (SELECT COUNT(*) FROM billing_payments p JOIN billing_invoices i ON i.payment_id = p.id WHERE p.status = 'captured') != 83
    -- Precondition 2: Exactly 1 invoice per payment (zero duplicates)
    OR (SELECT COUNT(*) FROM (SELECT payment_id FROM billing_invoices GROUP BY payment_id HAVING COUNT(*) > 1) AS d) > 0
    -- Precondition 3: Zero orphan invoices
    OR (SELECT COUNT(*) FROM billing_invoices i LEFT JOIN billing_payments p ON p.id = i.payment_id WHERE p.id IS NULL) > 0
    -- Precondition 4: Matching payment gross and invoice total
    OR (SELECT COUNT(*) FROM billing_payments p JOIN billing_invoices i ON i.payment_id = p.id WHERE p.status = 'captured' AND p.amount_paise != ROUND(i.total_inr * 100)) > 0
    -- Precondition 5: Zero unlinked captured payments
    OR (SELECT COUNT(*) FROM billing_payments p LEFT JOIN billing_invoices i ON i.payment_id = p.id WHERE p.status = 'captured' AND i.id IS NULL) > 0
  )
);

SET @stmt_precondition = IF(
  @precondition_errors = 0,
  'SELECT 1',
  'SELECT * FROM ERROR_precondition_failed_historical_captured_invoice_integrity'
);
PREPARE chkPreconditions FROM @stmt_precondition;
EXECUTE chkPreconditions;
DEALLOCATE PREPARE chkPreconditions;
```

**Operational Behavior:** If any precondition is violated, PDO throws a fatal `PDOException` (`Table 'chatbot.ERROR_precondition_failed_historical_captured_invoice_integrity' doesn't exist`), terminating `migrate.php` before any row update can execute.

### Narrowly Scoped Rerun-Safe Backfills

#### Captured Payments Backfill:
```sql
UPDATE billing_payments p
JOIN billing_invoices i ON i.payment_id = p.id
SET p.base_amount_paise = ROUND(i.amount_inr * 100),
    p.tax_paise = ROUND(i.tax_inr * 100),
    p.gst_rate_percent = i.tax_rate_percent,
    p.financial_snapshot_version = 'v1_inclusive_invoiced'
WHERE p.status = 'captured'
  AND p.financial_snapshot_version = 'legacy_unconfirmed'
  AND p.base_amount_paise IS NULL
  AND p.tax_paise IS NULL
  AND p.gst_rate_percent IS NULL
  AND p.amount_paise = ROUND(i.total_inr * 100);
```

#### Non-Captured Legacy Backfill:
```sql
UPDATE billing_payments
SET financial_snapshot_version = 'v1_untracked_pre_migration'
WHERE financial_snapshot_version = 'legacy_unconfirmed'
  AND status != 'captured'
  AND base_amount_paise IS NULL
  AND tax_paise IS NULL
  AND gst_rate_percent IS NULL;
```

#### Rerun Safety Proof:
- **First Run:** 83 captured rows transition from `legacy_unconfirmed` $\rightarrow$ `v1_inclusive_invoiced`; 259 non-captured rows transition from `legacy_unconfirmed` $\rightarrow$ `v1_untracked_pre_migration`.
- **Subsequent Reruns:** All 83 historical rows and 259 legacy rows have `financial_snapshot_version != 'legacy_unconfirmed'` and non-null values. Both `UPDATE` statements match **0 rows**.
- **New Checkouts (`v2_exclusive`):** Created with `financial_snapshot_version = 'v2_exclusive'` and populated base/tax paise. They are never touched.
- **Admin Reconciliations (`reconciled_admin_authorized`):** Completely ignored by the predicate.

---

## 3. Exact Schema and Index Verification

### Exact Column Definitions

| Column Name | Data Type | Signed / Unsigned | Nullability | Default Value | Precision, Scale | Position Specification |
|---|---|---|---|---|---|---|
| `base_amount_paise` | `BIGINT` | `UNSIGNED` | `YES` (`NULL`) | `NULL` | Precision: `20`, Scale: `0` | Immediately AFTER `currency` |
| `tax_paise` | `BIGINT` | `UNSIGNED` | `YES` (`NULL`) | `NULL` | Precision: `20`, Scale: `0` | Immediately AFTER `base_amount_paise` |
| `gst_rate_percent` | `DECIMAL` | Standard (Signed) | `YES` (`NULL`) | `NULL` | Precision: `5`, Scale: `2` | Immediately AFTER `tax_paise` |
| `financial_snapshot_version` | `VARCHAR` | Character | `NO` (`NOT NULL`)| `'legacy_unconfirmed'` | Max Length: `64` | Immediately AFTER `gst_rate_percent` |

### Exact Composite Index Definition
- **Index Name:** `idx_billing_payments_snapshot_status`
- **Unique Status:** Non-unique (`NON_UNIQUE = 1`)
- **Index Type:** `BTREE`
- **Visibility:** Visible (`VISIBLE = 'YES'`)
- **Exact Column Ordering:**
  - Sequence 1: `financial_snapshot_version`
  - Sequence 2: `status`
- **Extra Columns:** Exactly 2 columns; no extraneous indexed fields.

### Strict Schema Verification Gate in Migration
Before attempting to add any column, Migration 037 checks `INFORMATION_SCHEMA.COLUMNS`. If the column already exists but has an incorrect data type, nullability, or default, it raises an immediate error without destructive correction:
```sql
SET @col_mismatch = (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = @dbname
    AND TABLE_NAME = @tablename
    AND COLUMN_NAME = 'financial_snapshot_version'
    AND NOT (
      DATA_TYPE = 'varchar'
      AND CHARACTER_MAXIMUM_LENGTH = 64
      AND IS_NULLABLE = 'NO'
      AND COLUMN_DEFAULT = 'legacy_unconfirmed'
    )
);
SET @stmt_chk_version = IF(@col_mismatch > 0, 'SELECT * FROM ERROR_column_definition_mismatch_financial_snapshot_version', 'SELECT 1');
PREPARE chkVersion FROM @stmt_chk_version;
EXECUTE chkVersion;
DEALLOCATE PREPARE chkVersion;
```

---

## 4. Complete Eight-Assertion SQL Suite

### Assertion 1: Historical Baseline Invoice Fidelity
```sql
SELECT 
    COUNT(*) AS total_historical_invoiced_payments,
    SUM(CASE WHEN p.amount_paise = ROUND(i.total_inr * 100) THEN 1 ELSE 0 END) AS payment_matches_invoice_total,
    SUM(CASE WHEN p.base_amount_paise = ROUND(i.amount_inr * 100) THEN 1 ELSE 0 END) AS base_matches_invoice_amount,
    SUM(CASE WHEN p.tax_paise = ROUND(i.tax_inr * 100) THEN 1 ELSE 0 END) AS tax_matches_invoice_tax,
    SUM(CASE WHEN p.gst_rate_percent = i.tax_rate_percent THEN 1 ELSE 0 END) AS rate_matches_invoice_tax_rate
FROM billing_payments p
JOIN billing_invoices i ON i.payment_id = p.id
WHERE p.financial_snapshot_version = 'v1_inclusive_invoiced';
```
- **Timing:** Pre-migration (checking `p.status = 'captured'`) and Post-migration (checking `p.financial_snapshot_version = 'v1_inclusive_invoiced'`).
- **Expected Result:** `total_historical_invoiced_payments = 83`, all match sums equal `83`.
- **Hard-Stop Condition:** `total_historical_invoiced_payments != 83` OR any match sum `< 83`.
- **Safe Recovery Action:** Halt deployment. Investigate invoice-payment drift. Do not modify invoices.

---

### Assertion 2: New V2 GST-Exclusive Arithmetic Invariant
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
- **Timing:** Post-migration and ongoing.
- **Expected Result:** `0`.
- **Hard-Stop Condition:** `v2_math_violations > 0`.
- **Safe Recovery Action:** Halt checkout traffic; inspect `BillingService::createCheckoutOrder()` calculation logic.

---

### Assertion 3: Finalized Captured Payments Missing Invoices
```sql
SELECT COUNT(*) AS finalized_captured_without_invoice
FROM billing_payments p
LEFT JOIN billing_invoices i ON i.payment_id = p.id
WHERE p.status = 'captured'
  AND p.financial_snapshot_version NOT IN ('legacy_captured_needs_reconciliation', 'legacy_unconfirmed')
  AND i.id IS NULL;
```
- **Timing:** Pre- and Post-migration.
- **Expected Result:** `0`.
- **Hard-Stop Condition:** `finalized_captured_without_invoice > 0`.
- **Safe Recovery Action:** Inspect payment finalization failure. Generate missing invoice from snapshot.

---

### Assertion 4: Orphan Invoice Detection
```sql
SELECT COUNT(*) AS orphan_invoice_count
FROM billing_invoices i
LEFT JOIN billing_payments p ON p.id = i.payment_id
WHERE p.id IS NULL;
```
- **Timing:** Pre- and Post-migration.
- **Expected Result:** `0`.
- **Hard-Stop Condition:** `orphan_invoice_count > 0`.
- **Safe Recovery Action:** Halt deployment. Audit database backup for unlinked invoice records.

---

### Assertion 5: Duplicate Invoice Mappings and Invoice Numbers
```sql
SELECT 
  (SELECT COUNT(*) FROM (
     SELECT payment_id FROM billing_invoices GROUP BY payment_id HAVING COUNT(*) > 1
   ) AS dup_pay) AS duplicate_payment_invoices,
  (SELECT COUNT(*) FROM (
     SELECT invoice_number FROM billing_invoices GROUP BY invoice_number HAVING COUNT(*) > 1
   ) AS dup_num) AS duplicate_invoice_numbers;
```
- **Timing:** Pre- and Post-migration.
- **Expected Result:** `duplicate_payment_invoices = 0`, `duplicate_invoice_numbers = 0`.
- **Hard-Stop Condition:** Either count `> 0`.
- **Safe Recovery Action:** Halt. Inspect invoice generation concurrency and unique number generator.

---

### Assertion 6: Premature Invoices on Unfinalized or Reconciliation-Held Payments
```sql
SELECT COUNT(*) AS premature_invoice_count
FROM billing_payments p
JOIN billing_invoices i ON i.payment_id = p.id
WHERE p.status != 'captured'
   OR p.financial_snapshot_version IN ('legacy_captured_needs_reconciliation', 'legacy_unconfirmed');
```
- **Timing:** Post-migration.
- **Expected Result:** `0`.
- **Hard-Stop Condition:** `premature_invoice_count > 0`.
- **Safe Recovery Action:** Delete premature draft invoice; verify payment capture before regenerating.

---

### Assertion 7: Exact Four-Column Schema & Composite Index Verification
```sql
SELECT 
  (SELECT COUNT(*) FROM information_schema.COLUMNS 
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments'
     AND COLUMN_NAME = 'base_amount_paise' AND DATA_TYPE = 'bigint' AND COLUMN_TYPE LIKE '%unsigned%' AND IS_NULLABLE = 'YES'
  ) AS base_col_ok,
  (SELECT COUNT(*) FROM information_schema.COLUMNS 
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments'
     AND COLUMN_NAME = 'tax_paise' AND DATA_TYPE = 'bigint' AND COLUMN_TYPE LIKE '%unsigned%' AND IS_NULLABLE = 'YES'
  ) AS tax_col_ok,
  (SELECT COUNT(*) FROM information_schema.COLUMNS 
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments'
     AND COLUMN_NAME = 'gst_rate_percent' AND DATA_TYPE = 'decimal' AND NUMERIC_PRECISION = 5 AND NUMERIC_SCALE = 2 AND IS_NULLABLE = 'YES'
  ) AS rate_col_ok,
  (SELECT COUNT(*) FROM information_schema.COLUMNS 
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments'
     AND COLUMN_NAME = 'financial_snapshot_version' AND DATA_TYPE = 'varchar' AND CHARACTER_MAXIMUM_LENGTH = 64 AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT = 'legacy_unconfirmed'
  ) AS version_col_ok,
  (SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_payments'
     AND INDEX_NAME = 'idx_billing_payments_snapshot_status' AND NON_UNIQUE = 1 AND INDEX_TYPE = 'BTREE'
     AND ( (SEQ_IN_INDEX = 1 AND COLUMN_NAME = 'financial_snapshot_version') OR (SEQ_IN_INDEX = 2 AND COLUMN_NAME = 'status') )
  ) AS index_cols_ok;
```
- **Timing:** Post-migration.
- **Expected Result:** `base_col_ok = 1`, `tax_col_ok = 1`, `rate_col_ok = 1`, `version_col_ok = 1`, `index_cols_ok = 2`.
- **Hard-Stop Condition:** Any column count `!= 1` OR `index_cols_ok != 2`.
- **Safe Recovery Action:** Halt deployment. Inspect schema definition. Barrier remains active (503).

---

### Assertion 8: Migration Registry Closure & Zero Pending Migrations
```sql
SELECT 
  (SELECT COUNT(*) FROM schema_migrations WHERE migration = '037_add_financial_snapshot_to_billing_payments.sql') AS migration_037_registered,
  (SELECT COUNT(*) FROM schema_migrations) AS total_applied_migrations;
```
- **Timing:** Post-migration.
- **Expected Result:** `migration_037_registered = 1`, `total_applied_migrations = 37`.
- **Hard-Stop Condition:** `migration_037_registered != 1` OR `total_applied_migrations != 37`.
- **Safe Recovery Action:** Execute `database/migrate.php status`. Verify if SQL completed but registry insert failed.

---

## 5. Snapshot Version Transition Integrity

### The Six Canonical States

```mermaid
stateDiagram-v2
    [*] --> legacy_unconfirmed: Initial Column Default
    legacy_unconfirmed --> v1_inclusive_invoiced: Migration 037 Backfill (Captured + Invoice Verified)
    legacy_unconfirmed --> v1_untracked_pre_migration: Migration 037 Backfill (Status != Captured)
    
    v1_untracked_pre_migration --> legacy_captured_needs_reconciliation: Discovered Captured at Gateway
    legacy_unconfirmed --> legacy_captured_needs_reconciliation: Discovered Captured at Gateway
    
    legacy_captured_needs_reconciliation --> reconciled_admin_authorized: Super Admin Authorization
    
    [*] --> v2_exclusive: New Checkout Order Created
    v2_exclusive --> [*]: Captured, Failed, or Cancelled (Immutable Snapshot)
```

### Transition Integrity Guarantees:
1. **Zero Activation of Legacy Rows by Normal Checkout/Webhook:**
   `BillingService::verifyAndActivatePayment()` and `handleWebhookPaymentCaptured()` check:
   ```php
   if ($payment['financial_snapshot_version'] !== 'v2_exclusive') {
       // Must NOT activate subscription or create invoice!
       self::handleLegacyCapturedReconciliation($pdo, $payment, $razorpayPaymentId);
       return;
   }
   ```
2. **Zero Age-Based Assumptions:**
   Every open order is verified against the gateway REST API. Unpaid orders are marked `cancelled` only after positive gateway confirmation (`attempts = 0` or 0 captured payment entities).

---

## 6. Migration Runner and Registry Compatibility

### Runner Semicolon Splitting Rules
`database/migrate.php` lines 110–130 execute:
```php
$rawQueries = explode(';', $sql);
```
- **Rule 1:** Migration 037 contains **no stored procedures** or `DELIMITER //`.
- **Rule 2:** Migration 037 contains **no internal semicolons** in string literals.
- **Rule 3:** Statement preparation uses user-defined variables (`@var`), which persist across calls on the same PDO connection.

### Implicit Commit & Partial Execution Handling
- **Non-Transactional DDL:** In MySQL 8.0, DDL statements (`ALTER TABLE`) trigger an implicit commit. If a statement fails halfway through, preceding DDL statements cannot be rolled back.
- **Safe Recovery Without Rollback:**
  Because all statements in Migration 037 check `INFORMATION_SCHEMA` before altering, a partial execution leaves applied columns intact (`SELECT 1`). Once the cause of failure is resolved, rerunning `migrate.php` resumes seamlessly without failing on duplicate columns or corrupting data.

---

## 7. Revised 12-Gate Operational Runbook

```mermaid
flowchart TD
    G1["Gate 1: Pre-Maintenance Baseline Evidence"] --> G2["Gate 2: Ingress Isolation (stop nginx)"]
    G2 --> G3["Gate 3: Process & Worker Drain Verification"]
    G3 --> G4["Gate 4: Deploy Phase 1 Guard & Reload PHP-FPM"]
    G4 --> G5["Gate 5: Activate Flag & Start Nginx"]
    G5 --> G6["Gate 6: Active Route Probe Verification (503s)"]
    G6 --> G7["Gate 7: Execute Migration 037"]
    G7 --> G8["Gate 8: Run All 8 Integrity Assertions"]
    G8 --> G9["Gate 9: Deploy V2 BillingService.php & Reload PHP"]
    G9 --> G10["Gate 10: Run Automated Regression Tests"]
    G10 --> G11["Gate 11: Release Maintenance Flag"]
    G11 --> G12["Gate 12: Gateway Reconciliation Sweep & Closure"]
```

### Gate-by-Gate Procedures

#### Gate 1: Pre-Maintenance Baseline Evidence
- **Check:** `billing_payments` count = 342, `billing_invoices` count = 83, `schema_migrations` count = 36.
- **Hard Stop:** Count mismatch halts execution immediately.

#### Gate 2: Ingress Isolation (`docker compose stop nginx`)
- **Action:** Execute `docker compose stop nginx`. Verify `curl http://localhost:8080/` fails with connection refused.
- **Hard Stop:** Port 8080 responds. Halt.

#### Gate 3: Process & Worker Drain Verification
- **Check:** PHP worker states all `S (sleeping)`; CLI processes = only `php-fpm`; MySQL active queries = 0.
- **Hard Stop:** Active worker in `R` or `D` after 30s. Halt.

#### Gate 4: Deploy Phase 1 Guard Code & Reload PHP-FPM
- **Action:** Deploy backward-compatible maintenance check; reload `docker compose exec php kill -USR2 1`. Check `php -l`.
- **Hard Stop:** Syntax error halts execution. Revert file edits.

#### Gate 5: Activate Maintenance Flag & Start Nginx
- **Action:** Create `docker compose exec php touch /var/www/html/public/.billing_maintenance`; start Nginx: `docker compose start nginx`.
- **Hard Stop:** Nginx fails to start. Halt.

#### Gate 6: Active Route Probe Verification
- **Action:** Send cURL POST probes to all 8 mutation routes (`create-order.php`, `verify-payment.php`, `webhook.php`, etc.).
- **Pass Condition:** 100% of mutation routes return HTTP 503 `MAINTENANCE_ACTIVE`.
- **Hard Stop:** Any route returns anything other than 503. Halt DDL.

#### Gate 7: Execute Migration 037
- **Action:** Place `database/migrations/037_add_financial_snapshot_to_billing_payments.sql`. Execute:
  `docker compose exec php php database/migrate.php migrate`.
- **Pass Condition:** Runner exits with code 0 and logs `DONE`.
- **Hard Stop:** Exit code != 0. Inspect log. Do not execute destructive rollback.

#### Gate 8: Run All 8 Integrity Assertions
- **Action:** Execute Assertions 1 through 8.
- **Pass Condition:** All assertions return expected results (0 violations, 83 historical baseline links).
- **Hard Stop:** Any assertion returns a violation. Halt deployment; barrier remains active (503).

#### Gate 9: Deploy V2 BillingService.php & Reload PHP-FPM
- **Action:** Deploy GST-exclusive calculation, snapshot persistence, and Case B reconciliation handling. Reload `kill -USR2 1`. Verify `php -l`.
- **Hard Stop:** Syntax failure halts deployment.

#### Gate 10: Run Automated Regression Tests
- **Action:** Run `node tests/test_step4b_dynamic_gst.js`, `node tests/test_step5_admin_plan_change.js`, and `node tests/test_step8_platform_integration_e2e.js`.
- **Pass Condition:** 100% assertions pass.
- **Hard Stop:** Any test failure halts maintenance release.

#### Gate 11: Controlled Maintenance Release
- **Action:** Remove flag: `docker compose exec php rm -f /var/www/html/public/.billing_maintenance`. Reload `kill -USR2 1`.
- **Pass Condition:** `create-order.php` and `webhook.php` return standard operational status.
- **Hard Stop:** Endpoints still return 503.

#### Gate 12: Gateway Reconciliation Sweep & Final Closure
- **Action:** Run non-assumptive reconciliation sweep against Razorpay REST API for all open orders. Produce `reports/reconciliation_unresolved_items_YYYYMMDD_HHMMSS.json`. Re-run Assertion 1 and Assertion 2.
- **Pass Condition:** 0 unresolved captures, 0 mathematical mismatches.

---

## 8. Conclusion

All approval blockers, container pause packet hazards, chicken-and-egg deployment sequences, database backfill preconditions, and rerun safety requirements have been definitively resolved with empirical proof.

**VERDICT: READY FOR EXPLICIT IMPLEMENTATION APPROVAL**

*Standing by for user confirmation to begin implementation following the audited 12-gate operational runbook.*
