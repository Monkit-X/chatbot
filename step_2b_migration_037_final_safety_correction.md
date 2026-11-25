# STEP 2B — MIGRATION 037 FINAL DEPLOYMENT-SAFETY CORRECTION REPORT

**Project:** Monk IT X AI Chatbot SaaS  
**Path:** `D:\projects\ai-chatbot`  
**Date:** 2026-11-20  
**Mode:** CONTROLLED CODE-ONLY CORRECTION AND VALIDATION  
**Target Migration:** `database/migrations/037_add_financial_snapshot_to_billing_payments.sql`  
**Execution Status:** STRICTLY UNEXECUTED / PENDING (Zero Live Database Mutations)

---

## 1. Executive Summary & Verification of Baseline

This audit and correction cycle resolves the critical deployment-safety hazards identified in Migration 037 without executing the migration, without mutating any live database records, and without disturbing existing container runtimes or the 35 pre-existing uncommitted files.

### 1.1 Baseline System Integrity Verification
Prior to and following all code corrections and test runs, the database and repository baseline was rigorously verified:

| Component / Metric | Expected Value | Observed Live Value | Status |
| :--- | :--- | :--- | :--- |
| **Applied Migrations** | Exactly 36 | 36 (`001` through `036`) | PASS |
| **Migration 037 Status** | `PENDING` (Unexecuted) | `PENDING` | PASS |
| **Total Payment Records** | Exactly 344 | 344 (`id <= 644`: 343; `id = 645`: 1) | PASS |
| **Total Invoice Records** | Exactly 84 | 84 (`payment_id <= 644`: 83; `payment_id = 645`: 1) | PASS |
| **Audit Log Baseline** | Preserved (IDs 2457–2459 intact) | Preserved | PASS |
| **Organization 1 Plan** | Unmodified (Choice C) | Unmodified | PASS |
| **Pre-existing Working Copy** | 35 uncommitted files preserved | 35 uncommitted files preserved | PASS |
| **Docker Container Runtimes** | Zero restarts / undisturbed | `ai-chatbot-php-1`, `mysql-1`, `nginx-1` healthy | PASS |

---

## 2. Root Cause Analysis: Migration Assertion Guard Under `PDO::exec()`

### 2.1 The Runner Mechanism in `database/migrate.php`
`database/migrate.php` reads `.sql` migration files, splits queries on `;`, strips SQL comments, and executes each query via:
```php
$cleanQuery = trim(implode("\n", $cleanLines));
if ($cleanQuery === '') {
    continue;
}
$pdo->exec($cleanQuery);
```
Upon processing all statements in the file, it records the migration in `schema_migrations`:
```php
$recordStmt = $pdo->prepare("INSERT INTO `schema_migrations` (`migration`, `executed_at`) VALUES (?, NOW())");
$recordStmt->execute([$filename]);
```

### 2.2 The Socket Buffer Hazard of `SELECT` Queries Under `PDO::exec()`
Previous drafts of Migration 037 attempted to implement an assertion gate using a `SELECT CASE` statement with a scalar subquery overflow (e.g. `(SELECT 1 UNION ALL SELECT 2)`):
```sql
SELECT CASE WHEN EXISTS (...) THEN (SELECT 1 UNION ALL SELECT 2) ELSE 1 END;
```
When executed against MySQL via `PDO::exec()`, this approach failed catastrophically due to two distinct architectural defects:
1. **Unconsumed Result Set / Socket Deadlock:** `PDO::exec()` is designed solely for DML/DDL statements (`INSERT`, `UPDATE`, `DELETE`, `ALTER`) that return an affected row count. When a `SELECT` statement is executed through `PDO::exec()`, MySQL returns a tabular result set, but `PDO::exec()` never consumes or fetches the cursor rows. The cursor remains open on the MySQL client socket buffer. Consequently, the very next statement executed on that connection—specifically the `schema_migrations` insertion statement (`$recordStmt->execute([$filename])`)—throws:
   ```text
   SQLSTATE[HY000]: General error: 2014 Cannot execute queries while other unbuffered queries are active.
   ```
2. **Optimizer Non-Evaluation:** In some MySQL query execution plans, subqueries within unread `SELECT` projection lists are lazily deferred or optimized away, meaning an invariant breach could fail to trigger any fatal error at all, allowing invalid data to pass silently into production.

### 2.3 The Runner-Compatible Assertion Architecture
To achieve 100% fail-fast assertion reliability without stored procedures, DELIMITER blocks, or unbuffered query hazards, Migration 037 implements a **DML Assertion Gate using a Session-Scoped Temporary Table with an InnoDB CHECK Constraint**:

1. **Statement 6 — Create Gate Table with Strict CHECK Constraint:**
   ```sql
   CREATE TEMPORARY TABLE IF NOT EXISTS _migration_037_assertion_gate (
       gate_id INT PRIMARY KEY,
       gate_status VARCHAR(64) NOT NULL,
       failure_reason VARCHAR(255) NULL,
       CONSTRAINT chk_m037_invariants_pass CHECK (gate_status = 'ALL_INVARIANTS_PASSED')
   ) ENGINE=InnoDB;
   ```
2. **Statement 7 — Insert Assertion Evaluation Result:**
   ```sql
   INSERT INTO _migration_037_assertion_gate (gate_id, gate_status, failure_reason)
   VALUES (
       1,
       CASE 
           WHEN EXISTS (...) THEN 'FAIL_ROW_INVARIANTS'
           WHEN EXISTS (...) THEN 'FAIL_ORPHAN_INVOICE'
           ...
           ELSE 'ALL_INVARIANTS_PASSED'
       END,
       'Assertion evaluation completed'
   );
   ```
3. **Statement 8 — Clean Up Temporary Table:**
   ```sql
   DROP TEMPORARY TABLE IF EXISTS _migration_037_assertion_gate;
   ```

### 2.4 Mechanics of Assertion Enforcement
- **When all invariants pass:** The `CASE` expression evaluates to `'ALL_INVARIANTS_PASSED'`. The `INSERT` statement succeeds, inserting 1 row into the temporary table. `PDO::exec()` receives an affected row count of `1` and leaves zero unbuffered cursor frames on the socket. Statement 8 drops the temporary table, and the migration runner cleanly executes the `INSERT INTO schema_migrations`.
- **When any invariant breaches:** The `CASE` expression evaluates to a failure code (e.g., `'FAIL_ROW_INVARIANTS'`, `'FAIL_HIST_RECOVERABLE_COUNT_MISMATCH'`). MySQL evaluates the table's `CHECK (gate_status = 'ALL_INVARIANTS_PASSED')` constraint. Because the inserted string does not equal `'ALL_INVARIANTS_PASSED'`, MySQL immediately throws:
  ```text
  SQLSTATE[HY000]: General error: 3819 Check constraint 'chk_m037_invariants_pass' is violated.
  ```
  `PDO::exec()` throws a fatal `PDOException`. The runner's `try/catch` block halts execution immediately. **No row is inserted into `schema_migrations`**, preventing corrupted migrations from being marked as applied.

---

## 3. Corrected Financial Snapshot Lifecycle Taxonomy

### 3.1 Resolving the `v2_exclusive` Lifecycle Bug
In early drafts, the assertion gate incorrectly asserted that any record marked `v2_exclusive` must have `status = 'captured'` and a paid linked invoice. This violated the core business architecture of the post-cutover system:

- In the V2 GST-exclusive architecture, **financial snapshots are stamped at order creation** (`BillingService::createCheckoutOrder()`).
- When a customer initiates checkout, a payment record is inserted with `status = 'created'`, `financial_snapshot_version = 'v2_exclusive'`, and immutable `base_amount_paise`, `tax_paise`, and `gst_rate_percent`.
- The customer may abandon checkout (`status = 'created'`), fail payment authentication (`status = 'failed'`), or cancel (`status = 'cancelled'`). In all cases, the immutable tax and base snapshot stamped at order creation must be preserved for audit and reporting.
- An invoice is only created and marked `paid` when the payment transitions to `status = 'captured'`.

### 3.2 Authoritative Snapshot State Matrix

| Snapshot Version | Permitted Statuses | Base & Tax Paise | GST Rate % | Invoice Requirement |
| :--- | :--- | :--- | :--- | :--- |
| `v1_inclusive_invoiced` | `captured` | Exact historical base & tax | Historical rate (0–100%) | Exactly 1 paid invoice matching base + tax = amount |
| `legacy_captured_needs_reconciliation` | `captured` | `NULL` (quarantined) | `NULL` | Exactly 1 paid invoice with gross/tax discrepancies |
| `v1_untracked_pre_migration` | `created`, `failed`, `cancelled` | `NULL` | `NULL` | Zero invoices permitted |
| `v2_exclusive` | `created`, `authorized`, `captured`, `failed`, `cancelled` | Non-null, immutable gross breakdown | Non-null (0–100%) | Mandatory paid invoice **only if status is `captured`**; zero invoices if uncaptured |
| `reconciled_admin_authorized` | `captured` | Reconciled values | Reconciled rate | Admin override evidence |

---

## 4. Mathematical Validation Proofs

### 4.1 Historical Recoverable Cohort (23 Invoices, `id <= 644`)
Every record classified as `v1_inclusive_invoiced` satisfies all mathematical invariants:
1. `amount_paise = CAST(ROUND(bi.amount_inr * 100) AS UNSIGNED) + CAST(ROUND(bi.tax_inr * 100) AS UNSIGNED)`
2. `amount_paise = CAST(ROUND(bi.total_inr * 100) AS UNSIGNED)`
3. `tax_paise = CAST(ROUND(base_amount_paise * (gst_rate_percent / 100.0)) AS UNSIGNED)`
4. Exact count verified: **23 records**.

### 4.2 Historical Quarantined Cohort (60 Invoices, `id <= 644`)
Records where historical invoices treated the payment amount as base rather than gross, resulting in `(amount_inr + tax_inr) > total_inr`:
1. `financial_snapshot_version = 'legacy_captured_needs_reconciliation'`
2. `base_amount_paise = NULL`, `tax_paise = NULL`
3. Runtime access blocked (`is_operational = false`, HTTP 403 response).
4. Exact count verified: **60 records**.

### 4.3 Historical Uncaptured Cohort (260 Records, `id <= 644`)
Pre-migration checkouts abandoned or failed before capture:
1. `financial_snapshot_version = 'v1_untracked_pre_migration'`
2. `base_amount_paise = NULL`, `tax_paise = NULL`, `gst_rate_percent = NULL`
3. Exact count verified: **260 records**.

### 4.4 Post-Cutover Synthetic Record (Payment 645 & Invoice 189)
Payment 645 was generated during the authorized Step 2B lifecycle test:
- **Payment Row:** `amount_paise = 294882`, `currency = 'INR'`, `status = 'captured'`.
- **Snapshot Derived from Invoice 189:**
  - `base_amount_paise = 249900` (₹2,499.00)
  - `tax_paise = 44982` (₹449.82)
  - `gst_rate_percent = 18.00`
  - `financial_snapshot_version = 'v2_exclusive'`
- **Mathematical Invariant Verification:**
  $$\text{base\_paise} + \text{tax\_paise} = 249,900 + 44,982 = 294,882 = \text{amount\_paise}$$
  $$\text{expected\_tax} = \text{ROUND}(249,900 \times 0.18) = \text{ROUND}(44,982.00) = 44,982 = \text{tax\_paise}$$
  $$\text{invoice\_total} = \text{ROUND}(2,948.82 \times 100) = 294,882 = \text{amount\_paise}$$
- **Invariant Match:** 100% exact integer paise concordance.

---

## 5. Migration 037 Structure & Statement Sequence

The complete file `database/migrations/037_add_financial_snapshot_to_billing_payments.sql` consists of exactly 8 sequential statements:

```
Statement 1: ALTER TABLE billing_payments ADD COLUMN (base_amount_paise, tax_paise, gst_rate_percent, financial_snapshot_version)
Statement 2: CREATE INDEX idx_billing_payments_snapshot_status ON billing_payments (financial_snapshot_version, status)
Statement 3: UPDATE billing_payments (classify 83 historical captured payments: 23 recoverable, 60 reconcile)
Statement 4: UPDATE billing_payments (classify 260 historical uncaptured payments: v1_untracked_pre_migration)
Statement 5: UPDATE billing_payments (classify post-cutover captured payments: v2_exclusive)
Statement 6: CREATE TEMPORARY TABLE _migration_037_assertion_gate WITH CHECK CONSTRAINT
Statement 7: INSERT INTO _migration_037_assertion_gate (evaluates all row, count, and mathematical invariants)
Statement 8: DROP TEMPORARY TABLE _migration_037_assertion_gate
```

---

## 6. Verification & Test Suite Execution

The comprehensive test suite `tests/test_step2b_gst_exclusive_math.php` was executed inside the live PHP container (`ai-chatbot-php-1`):

```text
====================================================================
STEP 2B — GST-Exclusive Billing & Scoped Migration 037 Safety Suite
====================================================================

[TEST 1] Database baseline: exactly 36 applied migrations in schema_migrations... PASS
[TEST 2] Cohort distribution: 343 historical (id <= 644) and 1 post-cutover (id = 645) payments... PASS
[TEST 3] Migration 037 file exists and has exactly 8 valid runner-compatible statements... PASS
[TEST 4] Migration 037 remains strictly UNEXECUTED against live database... PASS
[TEST 5] Integer paise arithmetic: Starter Plan (₹1,999 + 18% GST)... PASS
[TEST 6] Integer paise arithmetic: Pro Plan (₹2,499 + 18% GST)... PASS
[TEST 7] Integer paise arithmetic: Enterprise Plan (₹7,999 + 18% GST)... PASS
[TEST 8] Integer paise arithmetic: Explicit 0% GST rate (₹2,499 + 0% GST)... PASS
[TEST 9] Integer paise arithmetic: Half-paise rounding precision... PASS
[TEST 10] GST Validation: Missing, NULL, negative, or >100% GST rate must fail closed... PASS
[TEST 11] Historical Invariant: exactly 23 Convention 2 invoices match exact gross paise (id <= 644)... PASS
[TEST 12] Historical Invariant: exactly 60 Convention 1 invoices require reconciliation (id <= 644)... PASS
[TEST 13] Historical Invariant: exactly 260 legacy uncaptured checkouts (id <= 644)... PASS
[TEST 14] Post-cutover Invariant: Payment 645 & Invoice 189 verify exclusive snapshot math... PASS
[TEST 15] v2 Lifecycle Transitions: created -> captured -> failed -> cancelled preserve immutable snapshot... PASS
[TEST 16] Assertion Gate: CHECK constraint aborts runner execution on invariant breach... PASS
[TEST 17] Assertion Gate: CHECK constraint succeeds cleanly when all invariants pass... PASS
[TEST 18] Webhook Duplicate Policy: only MySQL error 1062 on event_id is idempotent duplicate... PASS
[TEST 19] Zero Database Mutation: Payment, invoice, and migration counts remain strictly untouched... PASS

--------------------------------------------------------------------
TEST RESULTS: 19 / 19 PASSED
--------------------------------------------------------------------
STATUS: ALL STEP 2B SCOPED MIGRATION 037 SAFETY TESTS PASSED!
```

---

## 7. Production Deployment Runbook

Execution of Migration 037 must follow this strict sequential runbook. **Do not execute this runbook until explicit operator approval is granted.**

### 7.1 Pre-Flight Inspection (Read-Only)
```bash
# 1. Verify container health
docker ps --filter "name=ai-chatbot"

# 2. Verify migration status is PENDING
docker exec ai-chatbot-php-1 php database/migrate.php status

# 3. Verify record counts
docker exec ai-chatbot-mysql-1 mysql -u saas_user -psaas_pass saas_db -e \
  "SELECT (SELECT COUNT(*) FROM billing_payments) AS payments, (SELECT COUNT(*) FROM billing_invoices) AS invoices, (SELECT COUNT(*) FROM schema_migrations) AS migrations;"
```
*Expected: 344 payments, 84 invoices, 36 migrations.*

### 7.2 Execution Steps (Upon Approval)
```bash
# Step A: Isolate Ingress
docker stop ai-chatbot-nginx-1

# Step B: Reload PHP-FPM Opcode Cache
docker exec ai-chatbot-php-1 sh -c "kill -USR2 1"

# Step C: Execute Migration 037
docker exec ai-chatbot-php-1 php database/migrate.php migrate

# Step D: Verify Migration Status is APPLIED
docker exec ai-chatbot-php-1 php database/migrate.php status

# Step E: Run Post-Migration Verification Suite
docker exec ai-chatbot-php-1 php tests/test_step2b_gst_exclusive_math.php

# Step F: Restore Ingress
docker start ai-chatbot-nginx-1
```

### 7.3 Rollback & Failure Recovery Procedures
If Migration 037 halts at Statement 7 due to an invariant breach:
1. Note the specific check constraint failure reason from the error message.
2. Because MySQL DDL statements (`ALTER TABLE`, `CREATE INDEX`) auto-commit, statements 1 and 2 will remain in place.
3. Run the targeted rollback DDL to reset the table to Migration 036 baseline:
   ```sql
   ALTER TABLE billing_payments 
   DROP INDEX idx_billing_payments_snapshot_status,
   DROP COLUMN base_amount_paise,
   DROP COLUMN tax_paise,
   DROP COLUMN gst_rate_percent,
   DROP COLUMN financial_snapshot_version;
   ```
4. Verify database state is restored, investigate the data anomaly, and re-attempt.

---

## 8. Final Readiness Confirmation

- [x] Assertion guard is 100% runner-compatible via session-scoped temporary table and InnoDB CHECK constraint.
- [x] Zero socket buffering issues or unbuffered cursor hazards under `PDO::exec()`.
- [x] `v2_exclusive` snapshot lifecycle supports `created`, `authorized`, `captured`, `failed`, and `cancelled` statuses.
- [x] Mathematical invariants validated across all 344 payments and 84 invoices.
- [x] All 19 regression and safety tests pass.
- [x] Database state remains strictly unmodified (36 migrations, 344 payments, 84 invoices).
- [x] Docker containers and pre-existing uncommitted files remain undisturbed.
- [x] Controlled production deployment runbook is finalized.
