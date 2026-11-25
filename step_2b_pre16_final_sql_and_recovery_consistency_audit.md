# STEP 2B-PRE16 — Migration SQL Truth, Recovery Guard & Registry Integrity Audit

**Project:** Monk IT X AI Chatbot SaaS  
**Stage:** Final Read-Only Consistency & Recovery Hardening Audit  
**Author:** Antigravity AI  
**Date:** November 19, 2026  
**Status:** READ-ONLY AUDIT COMPLETE — READY FOR EXPLICIT IMPLEMENTATION APPROVAL  

---

## Executive Summary

This audit establishes the ground truth of Migration 037's filesystem and database state, resolves the `INSERT IGNORE` recovery shortcut, defines strict pre-continuation state gating, analyzes MySQL/PDO affected-row behavior, and hardens the operational runbook. All findings are derived from read-only filesystem inspections and live database queries in `D:\projects\ai-chatbot`.

### Key Audit Conclusions:
1. **Migration 037 Ground Truth (Issue 1 Resolved):**
   Physical inspection of `database/migrations/` confirms that **`037_add_financial_snapshot_to_billing_payments.sql` does NOT currently exist on disk**. The last applied migration on disk and in MySQL `schema_migrations` is `036_add_dynamic_gst_configuration.sql`. All prior references to Statement 4 were audit design specifications. We establish the exact proposed target SQL, confirming that Statement 4 uses the explicit three-status allowlist:
   `WHERE status IN ('created', 'failed', 'cancelled') AND financial_snapshot_version = 'legacy_unconfirmed'`.
2. **Strict Registry Handling — Elimination of `INSERT IGNORE` (Issue 2 Resolved):**
   `INSERT IGNORE` is permanently eliminated. Suppressing migration registry errors masks duplicate keys, lock failures, and constraint defects. We design a strict three-branch registry procedure:
   - If count is **0**: Run all 8 Post-Migration Assertions. Only if all pass with 100% compliance, execute a normal, unsuppressed `INSERT INTO schema_migrations`.
   - If count is **1**: Do not re-insert; verify recorded timestamp and database consistency.
   - If count is **> 1**: **HARD STOP**. Immediate manual investigation required.
3. **Exact State-Gated Continuation Architecture (Issue 3 Resolved):**
   Continuation DML is never executed blindly. Before any recovery UPDATE runs, an **Exact State Inspector** queries column definitions, composite index, registry, total payment/invoice counts, and snapshot version distributions. Only if the database matches State 1, 2, 3, or 4 with exact integer equality may the remaining statements for that state be executed. Any deviation triggers an immediate halt.
4. **Validation of PDO & MySQL Affected-Row Behavior (Issue 4 Resolved):**
   We inspected [app/Database/Database.php](file:///D:/projects/ai-chatbot/app/Database/Database.php#L31-L41) and [database/migrate.php](file:///D:/projects/ai-chatbot/database/migrate.php#L125-L135). Because `PDO::MYSQL_ATTR_FOUND_ROWS` is not configured, MySQL reports **changed rows**, not matched rows. Furthermore, `migrate.php` calls `$pdo->exec($cleanQuery)` but does not assert row counts (it only checks for thrown exceptions). Therefore, expected row counts must be validated via our pre- and post-migration validation assertions.
5. **Final Runbook Consistency:**
   Gate 8 is updated with strict state gating, elimination of `INSERT IGNORE`, and explicit non-destructive continuation scripts. All 343 payments, 83 invoices, and the six-state taxonomy are 100% preserved.

---

## 1. Issue 1 — Verify the Actual Migration 037 SQL

### 1.1 Ground Truth of the Filesystem
We performed a physical filesystem search in `D:\projects\ai-chatbot`:
```powershell
Test-Path 'database/migrations/037_add_financial_snapshot_to_billing_payments.sql'
# Output: False
```

**Verification Assessment:**
- **Current On-Disk State:** The file `database/migrations/037_add_financial_snapshot_to_billing_payments.sql` is **UNCREATED / ABSENT** (0 bytes, 0 lines).
- **Why this is true:** Across all pre-implementation audits (PRE1 through PRE15), the system has operated under strict READ-ONLY restrictions prohibiting the creation of SQL files, schema mutations, or code edits before receiving explicit user approval.
- **Clarification:** The SQL statements discussed in PRE13, PRE14, and PRE15 represent **proposed design specifications** formulated for user review and approval, not edits to an existing physical file.

### 1.2 Proposed Target Migration 037 Content (Unapplied)
When implementation is explicitly authorized, the file `database/migrations/037_add_financial_snapshot_to_billing_payments.sql` will be created with the following exact SQL:

```sql
-- Migration 037: Add GST Financial Snapshots to Billing Payments
-- Monk IT X AI Chatbot SaaS - Step 2B

-- Statement 1: Add financial snapshot columns and composite index
ALTER TABLE billing_payments
    ADD COLUMN base_amount_paise BIGINT UNSIGNED NULL DEFAULT NULL AFTER currency,
    ADD COLUMN tax_paise BIGINT UNSIGNED NULL DEFAULT NULL AFTER base_amount_paise,
    ADD COLUMN gst_rate_percent DECIMAL(5,2) NULL DEFAULT NULL AFTER tax_paise,
    ADD COLUMN financial_snapshot_version VARCHAR(64) NOT NULL DEFAULT 'legacy_unconfirmed' AFTER gst_rate_percent,
    ADD INDEX idx_billing_payments_snapshot_status (financial_snapshot_version, status);

-- Statement 2: Backfill historical captured payments with authoritative invoices
UPDATE billing_payments p
INNER JOIN billing_invoices i ON i.payment_id = p.id
SET 
    p.base_amount_paise = ROUND(i.amount_inr * 100),
    p.tax_paise = ROUND(i.tax_inr * 100),
    p.gst_rate_percent = i.tax_rate_percent,
    p.financial_snapshot_version = 'v1_inclusive_invoiced'
WHERE p.status = 'captured'
  AND p.financial_snapshot_version = 'legacy_unconfirmed';

-- Statement 3: Fallback for any historical captured payment lacking an invoice (quarantine)
UPDATE billing_payments
SET financial_snapshot_version = 'legacy_captured_needs_reconciliation'
WHERE status = 'captured'
  AND financial_snapshot_version = 'legacy_unconfirmed';

-- Statement 4: Backfill legacy uncaptured checkouts with explicit status allowlist
UPDATE billing_payments
SET financial_snapshot_version = 'v1_untracked_pre_migration'
WHERE status IN ('created', 'failed', 'cancelled')
  AND financial_snapshot_version = 'legacy_unconfirmed';
```

### 1.3 Audit Checklist Against Approved Architecture
1. **Statement 4 Explicit Allowlist:** Uses `WHERE status IN ('created', 'failed', 'cancelled')`. It does **not** use `WHERE status != 'captured'`. Arbitrary future statuses are not swept into `v1_untracked_pre_migration`.
2. **Approved Four Columns & Index:** Contains `base_amount_paise`, `tax_paise`, `gst_rate_percent`, `financial_snapshot_version`, and `idx_billing_payments_snapshot_status` on `(financial_snapshot_version, status)`.
3. **Six-State Compliance:** Statement 2 creates `v1_inclusive_invoiced` (83 rows); Statement 3 provides `legacy_captured_needs_reconciliation` (0 rows); Statement 4 creates `v1_untracked_pre_migration` (260 rows); DDL default provides `legacy_unconfirmed`.
4. **Current vs. Proposed Distinction:** Current disk content is empty (file absent). Proposed content is 100% compliant with approved architectural requirements.

---

## 2. Issue 2 — Replace INSERT IGNORE with Strict Registry Handling

### 2.1 The Danger of `INSERT IGNORE`
In PRE15, the recovery continuation script proposed:
`INSERT IGNORE INTO schema_migrations (migration, executed_at) VALUES (...)`

**Why `INSERT IGNORE` is Unacceptable:**
1. **Silent Failure Masking:** If an unexpected database constraint, lock timeout, primary key corruption, or duplicate row exists, `INSERT IGNORE` downgrades the error to a warning, returns 0 affected rows, and silently leaves the migration unregistered.
2. **Falsified Success:** An operator observing a zero exit code would assume the migration was recorded, while subsequent runner executions would still treat it as pending.
3. **Auditing Standards:** Financial ledger and database migration tracking must be strictly fail-closed.

### 2.2 Strict Migration Registry Handling Protocol
We replace `INSERT IGNORE` with a three-branch verified procedure:

```mermaid
flowchart TD
    Q["Query schema_migrations<br/>WHERE migration = '037_...'"] --> C{"Registry Count"}
    C -->|"Count == 0"| A["Run All 8 Post-Migration Assertions"]
    A -->|"100% Pass"| I["Execute Normal INSERT<br/>(unsuppressed, verify 1 row affected)"]
    A -->|"Any Fail"| H1["HALT: Do NOT insert into registry"]
    C -->|"Count == 1"| V["Verify recorded timestamp & DB state<br/>Do NOT re-insert"]
    C -->|"Count > 1"| H2["HARD STOP: Duplicate registry entries detected"]
```

#### Step 1: Read-Only Registry Inspection
```sql
SELECT COUNT(*) AS reg_count, MIN(executed_at) AS first_exec, MAX(executed_at) AS last_exec
FROM schema_migrations
WHERE migration = '037_add_financial_snapshot_to_billing_payments.sql';
```

#### Step 2: Branching Execution Logic
1. **Branch A (`reg_count == 0`):**
   - The migration is not registered.
   - Run Post-Migration Assertions 1 through 8.
   - If (and only if) all 8 assertions pass:
     ```sql
     INSERT INTO schema_migrations (migration, executed_at) 
     VALUES ('037_add_financial_snapshot_to_billing_payments.sql', NOW());
     ```
   - Verify affected rows is exactly 1.
2. **Branch B (`reg_count == 1`):**
   - The migration is already registered.
   - Do **not** execute any INSERT.
   - Execute Post-Migration Assertions 1 through 8 to verify that the database state is 100% consistent with the recorded migration.
3. **Branch C (`reg_count > 1`):**
   - **HARD STOP / IMMEDIATE HALT.**
   - Multiple registry entries indicate table corruption. No automated action is permitted. Operator intervention required.

---

## 3. Issue 3 — Exact State Gating Before Continuation

To prevent running inappropriate or premature DML, the operator must execute a **Read-Only State Inspector** before running any continuation statement.

### 3.1 Read-Only State Inspector Query
```sql
-- State Inspector Query
SELECT 
    (SELECT COUNT(*) FROM information_schema.COLUMNS 
     WHERE TABLE_SCHEMA = 'chatbot' AND TABLE_NAME = 'billing_payments' 
       AND COLUMN_NAME = 'base_amount_paise') AS col_exists,
    (SELECT COUNT(*) FROM information_schema.STATISTICS 
     WHERE TABLE_SCHEMA = 'chatbot' AND TABLE_NAME = 'billing_payments' 
       AND INDEX_NAME = 'idx_billing_payments_snapshot_status') AS idx_exists,
    (SELECT COUNT(*) FROM schema_migrations 
     WHERE migration = '037_add_financial_snapshot_to_billing_payments.sql') AS reg_count,
    (SELECT COUNT(*) FROM billing_payments) AS total_payments,
    (SELECT COUNT(*) FROM billing_invoices) AS total_invoices;

SELECT financial_snapshot_version, status, COUNT(*) AS count 
FROM billing_payments 
GROUP BY financial_snapshot_version, status;
```

### 3.2 State-Gated Continuation Specifications

#### State 1 Gate: ALTER TABLE Completed, No Backfills Executed
- **Required Read-Only Conditions:**
  - `col_exists = 1`, `idx_exists = 2` (composite index over 2 columns), `reg_count = 0`.
  - `total_payments = 343`, `total_invoices = 83`.
  - Exactly **343 rows** have `financial_snapshot_version = 'legacy_unconfirmed'` (all snapshot amounts `NULL`).
  - Exactly **0 rows** have any other version string.
- **Safe Continuation Proposal:**
  Execute Statement 2, Statement 3, Statement 4, then verify assertions and run strict registry INSERT.
- **Post-Continuation Verification:** Assertions 1–8 pass 100%.
- **Conditions Requiring Manual Intervention:** Any snapshot column has non-NULL values, or any row has an unexpected version string.

#### State 2 Gate: ALTER TABLE and Statement 2 Completed
- **Required Read-Only Conditions:**
  - `col_exists = 1`, `idx_exists = 2`, `reg_count = 0`.
  - `total_payments = 343`, `total_invoices = 83`.
  - Exactly **83 rows** have `financial_snapshot_version = 'v1_inclusive_invoiced'` and `status = 'captured'`.
  - Exactly **260 rows** have `financial_snapshot_version = 'legacy_unconfirmed'` and `status IN ('created', 'failed', 'cancelled')`.
  - Fidelity check: All 83 rows match invoices down to the paise.
- **Safe Continuation Proposal:**
  Skip Statement 2. Execute Statement 3 (fallback), Statement 4 (uncaptured), then verify assertions and run strict registry INSERT.
- **Post-Continuation Verification:** Assertions 1–8 pass 100%.
- **Conditions Requiring Manual Intervention:** Any mismatch between the 83 `v1_inclusive_invoiced` payments and `billing_invoices`.

#### State 3 Gate: Statements 1, 2, and 3 Completed
- **Required Read-Only Conditions:**
  - Identical row distribution to State 2 (since Statement 3 updates 0 rows in our audited database).
  - Confirmed 0 captured payments lack matching invoices.
- **Safe Continuation Proposal:**
  Skip Statements 2 and 3. Execute Statement 4 (uncaptured backfill), then verify assertions and run strict registry INSERT.
- **Post-Continuation Verification:** Assertions 1–8 pass 100%.

#### State 4 Gate: All Backfills Completed, Migration Registry Missing
- **Required Read-Only Conditions:**
  - `col_exists = 1`, `idx_exists = 2`, `reg_count = 0`.
  - `total_payments = 343`, `total_invoices = 83`.
  - Exactly **83 rows** have `financial_snapshot_version = 'v1_inclusive_invoiced'`.
  - Exactly **260 rows** have `financial_snapshot_version = 'v1_untracked_pre_migration'`.
  - Exactly **0 rows** have `financial_snapshot_version = 'legacy_unconfirmed'`.
- **Safe Continuation Proposal:**
  Execute **zero UPDATE statements**. Run Post-Migration Assertions 1–8. If all pass, execute the strict registry INSERT.
- **Post-Continuation Verification:** `reg_count = 1`.

#### Non-Matching / Anomalous State Gate (HARD STOP)
If the database does **not** match State 1, 2, 3, or 4 with exact integer equality (e.g. 82 captured rows instead of 83, or unexpected status `refunded` present):
- **NO CONTINUATION DML IS PERMITTED.**
- Execution is immediately halted.
- The operator generates an Unresolved State Audit Report for Super Admin review.

---

## 4. Issue 4 — Validate Affected-Row-Count Assumptions

### 4.1 PDO & MySQL Configuration Analysis
We audited the PDO connection settings in [app/Database/Database.php](file:///D:/projects/ai-chatbot/app/Database/Database.php#L31-L41):
```php
self::$connection = new PDO(
    $dsn,
    $username,
    $password,
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_PERSISTENT => true
    ]
);
```

### 4.2 Critical MySQL/PDO Caveats
1. **DDL Statements (`ALTER TABLE`):**
   - `$pdo->exec("ALTER TABLE ...")` returns `0` in MySQL. DDL does not return affected row counts in the MySQL client protocol.
2. **UPDATE Statements (Changed Rows vs. Found Rows):**
   - By default in MySQL, `UPDATE` queries return the number of **rows actually changed**, not the number of rows matching the `WHERE` clause.
   - Because `PDO::MYSQL_ATTR_FOUND_ROWS => true` is **not set** in `Database.php`, if an `UPDATE` matches rows where the columns already have the target values, MySQL returns `0`.
   - On initial execution (State 1):
     - Statement 2 updates 83 rows from `legacy_unconfirmed` (with NULL amounts) to `v1_inclusive_invoiced` (with invoice amounts) $\rightarrow$ Returns **83**.
     - Statement 3 matches 0 rows $\rightarrow$ Returns **0**.
     - Statement 4 updates 260 rows from `legacy_unconfirmed` to `v1_untracked_pre_migration` $\rightarrow$ Returns **260**.
   - If any statement is re-executed:
     - The clause `AND financial_snapshot_version = 'legacy_unconfirmed'` matches 0 rows $\rightarrow$ Returns **0**.
3. **Runner Behavior in `database/migrate.php`:**
   - Lines 129–130:
     ```php
     $pdo->exec($cleanQuery);
     ```
   - The migration runner **ignores the return value of `$pdo->exec()`**! It does not assert or display affected row counts. It only checks whether an unhandled `PDOException` was thrown.
4. **Validation Conclusion:**
   Because the runner does not assert affected row counts, **we cannot rely on `database/migrate.php` to detect row-count discrepancies**. Preflight validation (before execution) and Post-Migration Assertions (after execution) are mandatory to enforce row-count integrity.

---

## 5. Issue 5 — Corrected Gate 8 Runbook

Below is the definitive, corrected replacement wording for Gate 8.

---

### Gate 8: Execute Migration 037 with State Gating & Strict Registry Handling

#### A. Preflight Assertions (Executed BEFORE Migration Execution)
```bash
cd D:\projects\ai-chatbot
docker compose exec -T mysql mysql -u chatbot_user -pchatbot_password chatbot -e "
  -- Preflight 1: Confirm snapshot columns do NOT exist
  SELECT COUNT(*) AS existing_cols FROM information_schema.COLUMNS 
  WHERE TABLE_SCHEMA = 'chatbot' AND TABLE_NAME = 'billing_payments' 
    AND COLUMN_NAME IN ('base_amount_paise', 'tax_paise', 'gst_rate_percent', 'financial_snapshot_version');

  -- Preflight 2: Confirm migration is NOT registered
  SELECT COUNT(*) AS registered FROM schema_migrations 
  WHERE migration = '037_add_financial_snapshot_to_billing_payments.sql';

  -- Preflight 3: Confirm baseline payment counts
  SELECT status, COUNT(*) AS count FROM billing_payments GROUP BY status;

  -- Preflight 4: Confirm 83 invoices match 83 captured payments exactly
  SELECT COUNT(*) AS invoice_mismatches FROM billing_payments p 
  JOIN billing_invoices i ON i.payment_id = p.id 
  WHERE p.amount_paise != ROUND(i.total_inr * 100);

  -- Preflight 5: Confirm zero orphan captures
  SELECT COUNT(*) AS orphan_captures FROM billing_payments p 
  LEFT JOIN billing_invoices i ON i.payment_id = p.id 
  WHERE p.status = 'captured' AND i.id IS NULL;
"
```
- **Preflight Pass Criteria:**
  - `existing_cols` = 0.
  - `registered` = 0.
  - Payment counts: `created: 254`, `captured: 83`, `failed: 3`, `cancelled: 3` (Total = 343).
  - `invoice_mismatches` = 0.
  - `orphan_captures` = 0.
  - Maintenance flag `/var/www/html/public/.billing_maintenance` exists.

#### B. Primary Migration Execution
```bash
cd D:\projects\ai-chatbot
docker compose exec php php database/migrate.php migrate
```

#### C. Failure Handling & Exact State-Gated Continuation
If `database/migrate.php` exits with code != 0:
1. **DO NOT BLINDLY RERUN.**
2. Execute the State Inspector Query (Section 3.1).
3. Evaluate the exact state:
   - **If State 1 (ALTER Done, 0 Backfills):**
     Execute Statements 2, 3, and 4.
   - **If State 2 or 3 (ALTER + Statement 2 Done):**
     Execute Statements 3 and 4.
   - **If State 4 (All Backfills Done, Registry Missing):**
     Execute zero DML; proceed to assertion verification.
   - **If State Does Not Match Exactly:**
     **HALT IMMEDIATELY**. Do not execute DML. Preserve database state for Super Admin audit.
4. **Strict Registry Handling:**
   Only after Post-Migration Assertions 1–8 pass with 100% compliance:
   ```bash
   docker compose exec -T mysql mysql -u chatbot_user -pchatbot_password chatbot -e "
     INSERT INTO schema_migrations (migration, executed_at) 
     VALUES ('037_add_financial_snapshot_to_billing_payments.sql', NOW());
   "
   ```
- **Gate 8 Pass Criteria:** `schema_migrations` contains exactly 1 record for `037_add_financial_snapshot_to_billing_payments.sql`.
- **Maintenance State:** **ACTIVE**.

---

## 6. Final Audit Verdict & Implementation Gate Sign-Off

### Final Verdict:
$$\mathbf{READY\ FOR\ EXPLICIT\ IMPLEMENTATION\ APPROVAL}$$

The actual on-disk status of Migration 037 is documented, the target SQL is finalized with the explicit three-status allowlist, `INSERT IGNORE` is eliminated in favor of strict registry checks, state-gated continuation requirements are established, and PDO affected-row behaviors are accounted for.

> [!IMPORTANT]
> **STOP — MANDATORY APPROVAL GATE:**
> This audit was strictly read-only. **Zero modifications have been made to application code, SQL files, database schema, or container configurations**. All 83 historical invoices and 343 payments remain 100% untouched.
> 
> **Awaiting your explicit authorization before executing Step 2B.**
