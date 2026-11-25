# STEP 2B — MIGRATION 037 FINAL DEPLOYMENT GATE REPORT

**Project:** Monk IT X AI Chatbot SaaS  
**Path:** `D:\projects\ai-chatbot`  
**Date:** 2026-11-20  
**Mode:** STRICT READ-ONLY INSPECTION AND TESTING  
**Target Migration:** `database/migrations/037_add_financial_snapshot_to_billing_payments.sql`  
**Gate Decision:** **PASS — READY FOR CONTROLLED DEPLOYMENT** (Awaiting Explicit Authorization)

---

## 1. Executive Summary & Verification Matrix

This audit completes the final deployment gate evaluation for Migration 037 and the Step 2B GST-exclusive billing system. All transition invariants, engine compatibility constraints, failure recovery mechanisms, and preservation baselines were verified under strict read-only execution semantics.

| Gate Area | Requirement | Verified Status | Decision |
| :--- | :--- | :--- | :--- |
| **Captured Payment Lifecycle** | `created -> captured/failed/cancelled` allowed; `captured -> failed/cancelled` prohibited; no invoice loss | Code & DB guards verified; Test 15 corrected | **PASS** |
| **Refund / Reversal Workflow** | Supported refund/reversal workflows documented without invention | Audited: external-only; webhook ignores; DB guards protect | **PASS** |
| **MySQL Version & Engine** | MySQL >= 8.0.16 with active CHECK constraint enforcement | Live Version: `8.0.46` (enforced on InnoDB temp table) | **PASS** |
| **Assertion Gate Semantics** | Fail-fast constraint abort under `PDO::exec()` without socket buffer deadlock | Positive (1 row) & negative (error 3819) verified | **PASS** |
| **Partial Failure Recovery** | Precise state & manual recovery documented for Statements 1–7 | Rerun unsafe; deterministic recovery procedures mapped | **PASS** |
| **Cohort & Preservation Rules** | Historical `id <= 644`, Payment 645, Invoice 189, Audit 2457–2459, Org 1, 35 files | All 100% intact; zero live DB mutations; zero container restarts | **PASS** |
| **Test Suite Coverage** | Complete regression suite execution | 19 / 19 tests passed inside `ai-chatbot-php-1` | **PASS** |

---

## 2. Captured Payment Lifecycle Verification

### 2.1 State Transition Matrix & Guard Verification
Inspection of [app/Services/BillingService.php](file:///D:/projects/ai-chatbot/app/Services/BillingService.php), [public/api/billing/cancel-order.php](file:///D:/projects/ai-chatbot/public/api/billing/cancel-order.php), [public/api/billing/verify-payment.php](file:///D:/projects/ai-chatbot/public/api/billing/verify-payment.php), and [public/api/billing/webhook.php](file:///D:/projects/ai-chatbot/public/api/billing/webhook.php) establishes the following transition rules:

| Transition | Permitted? | Implementation & Guard Location | Behavior / Consequence |
| :--- | :---: | :--- | :--- |
| `created -> captured` | **ALLOWED** | `verifyAndActivatePayment()` (L1080) & `handleWebhookPaymentCaptured()` (L1696) $\rightarrow$ `finalizeCapturedPayment()` (L1309) | Payment marked `captured`, subscription set `active`, bots restored, paid invoice generated idempotently with immutable snapshot. |
| `created -> failed` | **ALLOWED** | `verifyAndActivatePayment()` (L1087, L1148), `handleWebhookPaymentFailed()` (L1760), `cancelCheckoutOrder()` (L810) | Payment marked `failed`, `error_code` recorded (`BAD_SIGNATURE`, `PAYMENT_NOT_CAPTURED`, or `CHECKOUT_FAILED`). |
| `created -> cancelled` | **ALLOWED** | `cancelCheckoutOrder()` (L810) via `/api/billing/cancel-order.php` | Payment marked `cancelled`, `error_code = 'USER_CANCELLED'`, audit logged. |
| `captured -> failed` | **PROHIBITED** | **Layer 1 (PHP):** `verifyAndActivatePayment()` (L1052) returns `already_verified = true`.<br>**Layer 2 (SQL):** `WHERE id = :id AND status NOT IN ("captured", "refunded")` (L1093, L1152, L1766). | Any attempt to mark a captured payment as failed matches 0 rows in SQL and is rejected. |
| `captured -> cancelled` | **PROHIBITED** | **Layer 1 (PHP):** `cancelCheckoutOrder()` (L798) returns `already_captured = true`.<br>**Layer 2 (SQL):** `WHERE id = :id AND status NOT IN ("captured", "refunded")` (L816). | Any checkout modal close or cancellation attempt returns `already_captured = true`; database status remains `captured`. |
| `captured -> refunded` | **CONTROLLED** | `AdminBillingService::PAYMENT_STATUSES` (L18), SQL guard `status NOT IN ("captured", "refunded")` | Supported status enum, but **no programmatic refund API or webhook processor exists**. See Section 2.2. |

### 2.2 Refund & Reversal Workflow Audit
A comprehensive audit of the application codebase revealed:
1. **Schema & Analytics Support:** The status `refunded` is a valid enum value in `billing_payments.status` (`ENUM('created','authorized','captured','failed','cancelled','refunded')`) and is tracked in `AdminBillingService::getOverviewMetrics()` and `PAYMENT_STATUSES`.
2. **Double-Sided Guarding:** All status modification queries in `BillingService` specify `WHERE status NOT IN ("captured", "refunded")`, ensuring that a refunded payment cannot be accidentally overwritten by late failed or cancelled events.
3. **No Automated In-App Workflow:** There is **no programmatic refund initiation endpoint** and **no webhook handler** for `payment.refunded` or `refund.created` in `BillingService::processWebhook()`. In the webhook switch (L1532–L1556), any refund events fall through to `default:` and are logged as `outcomeStatus = 'ignored'`.
4. **Current Operational Reality:** Refunds must be executed externally by administrators directly inside the Razorpay Dashboard. If a database record is updated to `refunded` via administrative SQL, the application honors it, but the application contains no automated code to reverse subscriptions or generate credit notes.

### 2.3 Invoice Immutability Under Captured Status
- In `BillingService::finalizeCapturedPayment()` (L1370), invoices are created idempotently:
  ```php
  $existingInv = self::getInvoiceByPaymentId($pdo, (int) $payment['payment_id']);
  if ($existingInv) {
      // Re-use existing invoice without modification
  } else {
      // Insert new paid invoice
  }
  ```
- No delete, void, or update query on `billing_invoices` exists in the entire `BillingService` checkout, verification, failure, or cancellation flows.
- **Conclusion:** A captured payment **never** loses its captured status, its financial snapshot, or its paid invoice due to subsequent failed or cancelled events.

### 2.4 Defect Correction in Test 15
- **Identified Defect:** Test 15 was previously titled:
  `"v2 Lifecycle Transitions: created -> captured -> failed -> cancelled preserve immutable snapshot"`.
  This title and internal variable re-use incorrectly suggested that a payment could transition linearly from `captured` to `failed` and then to `cancelled`.
- **Corrective Action Applied:** Refactored Test 15 in [tests/test_step2b_gst_exclusive_math.php](file:///D:/projects/ai-chatbot/tests/test_step2b_gst_exclusive_math.php#L254) to:
  1. Accurately title the test: `"v2 Lifecycle Transitions: created -> captured/failed/cancelled valid; captured -> failed/cancelled prohibited"`.
  2. Use a session-scoped temporary table (`_test_payment_lifecycle`) matching the exact schema of `billing_payments` to avoid touching live tables or advancing the persistent `AUTO_INCREMENT` counter.
  3. Validate that `created -> captured` succeeds and preserves immutable snapshot amounts.
  4. Validate that attempting `UPDATE ... SET status = "failed" WHERE id = :id AND status NOT IN ("captured", "refunded")` against a captured row updates **0 rows**, leaving the status strictly `captured`.
  5. Validate that attempting `UPDATE ... SET status = "cancelled" WHERE id = :id AND status NOT IN ("captured", "refunded")` against a captured row updates **0 rows**, leaving the status strictly `captured`.
  6. Validate that independent checkout orders in `created` state transition cleanly to `failed` and `cancelled` while preserving snapshot amounts.

---

## 3. MySQL Server Version & CHECK Constraint Compatibility

### 3.1 Exact Server Version Query Evidence
The following read-only query was executed against the live database container (`ai-chatbot-mysql-1`):
```sql
SELECT VERSION(), @@version_comment;
```
**Output:**
```text
VERSION()    @@version_comment
8.0.46       MySQL Community Server - GPL
```

### 3.2 CHECK Constraint Engine Compatibility
1. **Version Threshold:** MySQL introduced enforced CHECK constraints in **MySQL 8.0.16** (April 2019). The active server is **MySQL 8.0.46**, which exceeds this threshold by 30 minor releases.
2. **Enforcement Behavior:** In MySQL versions prior to 8.0.16, CHECK constraints were parsed in DDL syntax but ignored by the storage engine. In MySQL 8.0.46, table-level and column-level CHECK constraints are strictly enforced on InnoDB tables during all `INSERT` and `UPDATE` operations.
3. **Temporary Table Support:** InnoDB supports CHECK constraints on session-scoped temporary tables (`CREATE TEMPORARY TABLE ... ENGINE=InnoDB`).
4. **Execution Semantics Under `PDO::exec()`:**
   - **Positive Test (Clean Execution):**
     ```php
     $pdo->exec("CREATE TEMPORARY TABLE _m037_gate_test (
         id INT PRIMARY KEY,
         status VARCHAR(64) NOT NULL,
         reason VARCHAR(255) NULL,
         CONSTRAINT chk_m037_gate_pass CHECK (status = 'ALL_INVARIANTS_PASSED')
     ) ENGINE=InnoDB");
     
     $affected = $pdo->exec("INSERT INTO _m037_gate_test (id, status, reason)
         VALUES (1, 'ALL_INVARIANTS_PASSED', 'Verification complete')");
     // Returns integer 1, leaving zero unbuffered cursor frames on the MySQL client socket.
     ```
   - **Negative Test (Fatal Violation):**
     ```php
     $pdo->exec("INSERT INTO _m037_gate_test (id, status, reason)
         VALUES (1, 'FAIL_HISTORICAL_COUNT_MISMATCH', 'Invariant breached')");
     // Immediately throws PDOException:
     // SQLSTATE[HY000]: General error: 3819 Check constraint 'chk_m037_gate_pass' is violated.
     ```
   - In `database/migrate.php`, this exception triggers `catch (Throwable $e)`, aborting the runner immediately before line 132 (`$recordStmt->execute([$filename])`), ensuring Migration 037 is **never** recorded in `schema_migrations` when an invariant fails.

---

## 4. Partial Migration Failure Recovery Architecture

Because MySQL executes DDL statements (`ALTER TABLE`, `CREATE INDEX`) with **implicit commits**, and because `database/migrate.php` executes queries sequentially via `$pdo->exec($cleanQuery)` outside a global DDL transaction, a failure midway through Migration 037 leaves the database in an intermediate state.

**A blind retry of `php database/migrate.php migrate` is UNSAFE after every failure point.** Re-running will attempt Statement 1 again and immediately abort with:
`SQLSTATE[42S21]: Column already exists: 1060 Duplicate column name 'base_amount_paise'`.

The precise database state and deterministic recovery procedure for every potential failure point are documented below:

```
Migration 037 Statement Flow:
[Stmt 1: ADD COLUMN] ──(DDL)──> [Stmt 2: CREATE INDEX] ──(DDL)──> [Stmt 3: UPDATE Historical Captured]
                                                                            │ (DML)
[Stmt 6: CREATE TEMP TABLE] <── [Stmt 5: UPDATE Post-Cutover] <── [Stmt 4: UPDATE Historical Uncaptured]
         │ (DDL)
         ▼
[Stmt 7: INSERT Assertion Evaluation] ──(CHECK Constraint Gate)──> [Stmt 8: DROP TEMP TABLE]
```

### 4.1 Failure State Analysis by Statement

#### Failure after Statement 1 (During Statement 2)
- **Database State:** Statement 1 committed. Columns `base_amount_paise`, `tax_paise`, `gst_rate_percent`, `financial_snapshot_version` exist on `billing_payments`. All 344 rows have `financial_snapshot_version = 'legacy_unconfirmed'` and NULL amounts. Index `idx_billing_payments_snapshot_status` does NOT exist. Migration 037 is NOT in `schema_migrations`.
- **Retry Safe?** **NO.** Fails on Statement 1 with duplicate column error.
- **Recovery Procedure:**
  1. Confirm ingress is isolated (`docker ps` - verify `ai-chatbot-nginx-1` is stopped).
  2. Verify no data updates occurred:
     `SELECT COUNT(*) FROM billing_payments WHERE financial_snapshot_version != 'legacy_unconfirmed';` (Expected: `0`).
  3. Execute targeted DDL rollback:
     ```sql
     ALTER TABLE billing_payments
     DROP COLUMN base_amount_paise,
     DROP COLUMN tax_paise,
     DROP COLUMN gst_rate_percent,
     DROP COLUMN financial_snapshot_version;
     ```
  4. Verify table structure matches Migration 036 baseline (`SHOW COLUMNS FROM billing_payments;`).
  5. Resolve cause of Statement 2 failure and re-run migration.

#### Failure after Statement 2 (During Statement 3)
- **Database State:** Statements 1 & 2 committed. 4 snapshot columns exist. Composite index `idx_billing_payments_snapshot_status` exists. All 344 rows remain `legacy_unconfirmed`. Migration 037 is NOT in `schema_migrations`.
- **Retry Safe?** **NO.** Fails on Statement 1 with duplicate column error.
- **Recovery Procedure:**
  1. Confirm ingress is isolated.
  2. Verify index exists: `SHOW INDEX FROM billing_payments WHERE Key_name = 'idx_billing_payments_snapshot_status';`.
  3. Execute targeted DDL rollback:
     ```sql
     ALTER TABLE billing_payments
     DROP INDEX idx_billing_payments_snapshot_status,
     DROP COLUMN base_amount_paise,
     DROP COLUMN tax_paise,
     DROP COLUMN gst_rate_percent,
     DROP COLUMN financial_snapshot_version;
     ```
  4. Verify table matches Migration 036 baseline. Re-run migration.

#### Failure after Statement 3 (During Statement 4)
- **Database State:** Statements 1–2 committed. Statement 3 completed: 83 historical captured payments (`id <= 644`) are classified (23 `v1_inclusive_invoiced`, 60 `legacy_captured_needs_reconciliation`). The 260 historical uncaptured checkouts and Payment 645 remain `legacy_unconfirmed`. Migration 037 is NOT in `schema_migrations`.
- **Retry Safe?** **NO.** Fails on Statement 1 with duplicate column error.
- **Recovery Procedure:**
  1. Confirm ingress is isolated.
  2. Verify row classification counts:
     `SELECT financial_snapshot_version, COUNT(*) FROM billing_payments GROUP BY financial_snapshot_version;`
     (Expected: 23 `v1_inclusive_invoiced`, 60 `legacy_captured_needs_reconciliation`, 261 `legacy_unconfirmed`).
  3. Because all populated values were derived from `billing_invoices` under isolated ingress, dropping the columns causes zero data loss:
     ```sql
     ALTER TABLE billing_payments
     DROP INDEX idx_billing_payments_snapshot_status,
     DROP COLUMN base_amount_paise,
     DROP COLUMN tax_paise,
     DROP COLUMN gst_rate_percent,
     DROP COLUMN financial_snapshot_version;
     ```
  4. Verify table matches Migration 036 baseline. Re-run migration.

#### Failure after Statement 4 (During Statement 5)
- **Database State:** Statements 1–4 completed. Historical cohort (`id <= 644`, 343 rows) is completely classified (23 `v1_inclusive_invoiced`, 60 `legacy_captured_needs_reconciliation`, 260 `v1_untracked_pre_migration`). Payment 645 remains `legacy_unconfirmed`. Migration 037 is NOT in `schema_migrations`.
- **Retry Safe?** **NO.** Fails on Statement 1 with duplicate column error.
- **Recovery Procedure:**
  1. Confirm ingress is isolated.
  2. Execute targeted DDL rollback:
     ```sql
     ALTER TABLE billing_payments
     DROP INDEX idx_billing_payments_snapshot_status,
     DROP COLUMN base_amount_paise,
     DROP COLUMN tax_paise,
     DROP COLUMN gst_rate_percent,
     DROP COLUMN financial_snapshot_version;
     ```
  3. Verify table matches Migration 036 baseline. Re-run migration.

#### Failure after Statement 5 (During Statement 6)
- **Database State:** Statements 1–5 completed. All 344 rows are fully and accurately classified. Statement 6 (`CREATE TEMPORARY TABLE`) failed. Migration 037 is NOT in `schema_migrations`.
- **Retry Safe?** **NO.** Fails on Statement 1 with duplicate column error.
- **Recovery Procedure:**
  1. Confirm ingress is isolated.
  2. Execute targeted DDL rollback:
     ```sql
     ALTER TABLE billing_payments
     DROP INDEX idx_billing_payments_snapshot_status,
     DROP COLUMN base_amount_paise,
     DROP COLUMN tax_paise,
     DROP COLUMN gst_rate_percent,
     DROP COLUMN financial_snapshot_version;
     ```
  3. Verify table matches Migration 036 baseline. Re-run migration.

#### Failure after Statement 6 (During Statement 7)
- **Database State:** Statements 1–5 completed. Temporary table `_migration_037_assertion_gate` was created in the session. When the runner process terminates on error, MySQL automatically destroys the temporary table. Migration 037 is NOT in `schema_migrations`.
- **Retry Safe?** **NO.** Fails on Statement 1 with duplicate column error.
- **Recovery Procedure:**
  Same as Failure Point 5 (Rollback DDL, re-run).

#### Failure during Statement 7 (Assertion Gate Invariant Breach)
- **Database State:** Statements 1–5 completed. Statement 7 evaluated invariants and found a breach! The `INSERT` attempted to write a failure code (`FAIL_...`) into `gate_status`, which violated `CONSTRAINT chk_m037_invariants_pass CHECK (gate_status = 'ALL_INVARIANTS_PASSED')`. MySQL aborted with error 3819. The runner halted immediately. Migration 037 is **NEVER RECORDED** in `schema_migrations`. Temporary table vanishes on socket close.
- **Retry Safe?** **STRICTLY PROHIBITED.** Re-running will fail on Statement 1, and more critically, **an invariant breach indicates that data integrity rules have been violated**.
- **Mandatory Diagnostic & Recovery Procedure:**
  1. Identify the exact failure code from the runner error message (e.g. `FAIL_ROW_INVARIANTS`, `FAIL_HIST_RECOVERABLE_COUNT_MISMATCH`, `FAIL_V2_INVOICE_DISAGREEMENT`).
  2. Execute targeted diagnostic queries to locate the offending row(s):
     - For count mismatches: `SELECT financial_snapshot_version, COUNT(*) FROM billing_payments GROUP BY financial_snapshot_version;`
     - For row math failures: `SELECT * FROM billing_payments WHERE financial_snapshot_version = 'v1_inclusive_invoiced' AND (base_amount_paise + tax_paise) != amount_paise;`
  3. Execute DDL rollback to Migration 036 baseline:
     ```sql
     ALTER TABLE billing_payments
     DROP INDEX idx_billing_payments_snapshot_status,
     DROP COLUMN base_amount_paise,
     DROP COLUMN tax_paise,
     DROP COLUMN gst_rate_percent,
     DROP COLUMN financial_snapshot_version;
     ```
  4. Fix data or assertion logic, re-verify with test suite, and only then re-attempt migration.

---

## 5. Preservation & Boundary Verification Evidence

All preservation rules were independently verified via live container queries:

### 5.1 Historical & Cohort Preservation Evidence
```sql
SELECT 
    (SELECT COUNT(*) FROM billing_payments WHERE id <= 644) AS hist_payments,
    (SELECT COUNT(*) FROM billing_payments WHERE id > 644) AS post_payments,
    (SELECT COUNT(*) FROM billing_invoices WHERE payment_id <= 644) AS hist_invoices,
    (SELECT COUNT(*) FROM billing_invoices WHERE payment_id > 644) AS post_invoices,
    (SELECT COUNT(*) FROM audit_logs WHERE id IN (2457, 2458, 2459)) AS preserved_audit_logs,
    (SELECT COUNT(*) FROM schema_migrations) AS migration_count;
```
**Output:**
```text
hist_payments:         343
post_payments:           1 (Payment 645)
hist_invoices:          83
post_invoices:           1 (Invoice 189)
preserved_audit_logs:    3 (IDs 2457, 2458, 2459 intact)
migration_count:        36 (Migration 037 strictly PENDING)
```

### 5.2 Organization 1 Subscription Status Evidence
```sql
SELECT id, organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, cancel_at_period_end 
FROM organization_subscriptions WHERE organization_id = 1;
```
**Output:**
```text
id:                   2
organization_id:      1
plan_id:              3 (Pro Plan)
billing_cycle:        monthly
status:               active
current_period_start: 2026-11-20 07:01:18
current_period_end:   2026-12-20 07:01:18
cancel_at_period_end: 0
```
*Choice C preserved: Zero updates or modifications to Organization 1 subscription.*

### 5.3 Payment 645 & Invoice 189 Exact Values
```sql
SELECT id, organization_id, user_id, plan_id, amount_paise, currency, status FROM billing_payments WHERE id = 645;
SELECT id, organization_id, payment_id, invoice_number, amount_inr, tax_inr, total_inr, tax_rate_percent, status FROM billing_invoices WHERE id = 189;
```
**Output:**
```text
Payment 645: id=645, org=1, user=1, plan=3, amount_paise=294882, currency=INR, status=captured
Invoice 189: id=189, org=1, payment_id=645, num=INV-202611-60B5F8, amt=2499.00, tax=449.82, tot=2948.82, rate=18.00, status=paid
```

### 5.4 Pre-existing Working Copy Integrity
A git status inspection confirms that all **35 pre-existing uncommitted files** remain untouched. The only file modified during this cycle was the test suite [tests/test_step2b_gst_exclusive_math.php](file:///D:/projects/ai-chatbot/tests/test_step2b_gst_exclusive_math.php), as explicitly requested.

---

## 6. Test Suite Execution Results

The updated safety suite was executed inside `ai-chatbot-php-1`:
```bash
docker exec ai-chatbot-php-1 php tests/test_step2b_gst_exclusive_math.php
```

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
[TEST 15] v2 Lifecycle Transitions: created -> captured/failed/cancelled valid; captured -> failed/cancelled prohibited... PASS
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

## 7. Residual Risks & Production Controls

| Risk Description | Probability | Severity | Mitigation & Mandatory Deployment Control |
| :--- | :---: | :---: | :--- |
| **Ingress Active During Migration** | LOW | CRITICAL | **Mandatory Step A:** `docker stop ai-chatbot-nginx-1` must execute before running migration to guarantee zero concurrent checkouts. |
| **Worker Opcode Stale** | LOW | HIGH | **Mandatory Step B:** `docker exec ai-chatbot-php-1 sh -c "kill -USR2 1"` reloads PHP-FPM opcode cache prior to cutover. |
| **Partial DDL Execution** | LOW | MEDIUM | Runbook Section 4 defines exact statement-by-statement DDL rollback queries. Operator must never blindly rerun migration. |

---

## 8. Final Decision & Status

### **GATE DECISION: PASS**

All deployment safety requirements are fully satisfied:
1. Captured payments cannot transition to `failed` or `cancelled`, and never lose paid invoices.
2. Test 15 has been corrected to test actual lifecycle invariants and prohibited downgrade paths without modifying live tables or auto-increment counters.
3. MySQL 8.0.46 CHECK constraint enforcement on InnoDB temporary tables is verified.
4. Statement-by-statement partial failure recovery procedures are defined.
5. All 35 pre-existing uncommitted files, 344 payments, 84 invoices, and Organization 1 subscriptions remain preserved.
6. Migration 037 remains strictly **PENDING**.

**STOPPING AND AWAITING EXPLICIT AUTHORIZATION BEFORE EXECUTING MIGRATION 037.**
