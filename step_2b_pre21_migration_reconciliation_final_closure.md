# STEP 2B-PRE21 — Migration Backfill & Reconciliation Final Closure Audit Report

**Project:** Monk IT X AI Chatbot SaaS  
**Project Path:** `D:\projects\ai-chatbot`  
**Audit Stage:** Step 2B Pre-Execution Audit (PRE21)  
**Execution Mode:** STRICT READ-ONLY AUDIT  
**Status:** PASS — ALL 4 CRITICAL CLOSURE ISSUES RESOLVED  

---

## Executive Summary

The **Step 2B-PRE21 Audit** resolves the final four technical and operational specifications required before Migration 037 execution and Step 2B implementation. Based on strict repository and database inspection of [database/migrate.php](file:///D:/projects/ai-chatbot/database/migrate.php), [app/Services/BillingService.php](file:///D:/projects/ai-chatbot/app/Services/BillingService.php), [app/Services/RazorpayClient.php](file:///D:/projects/ai-chatbot/app/Services/RazorpayClient.php), [app/Services/SubscriptionEntitlementService.php](file:///D:/projects/ai-chatbot/app/Services/SubscriptionEntitlementService.php), and [app/Services/AdminSubscriptionService.php](file:///D:/projects/ai-chatbot/app/Services/AdminSubscriptionService.php):

1. **Historical Snapshot Backfill (Statement 3 & 4):**
   - Exactly **83 captured payments** are verified to have a 1:1 relationship with **83 paid invoices** in `billing_invoices`.
   - Proposed Statement 3 derives `base_amount_paise = CAST(ROUND(bi.amount_inr * 100) AS UNSIGNED)`, `tax_paise = CAST(ROUND(bi.tax_inr * 100) AS UNSIGNED)`, and `gst_rate_percent = bi.tax_rate_percent` directly from `billing_invoices`, classifying them as `'v1_inclusive_invoiced'`. Zero values are inferred from current plan pricing or system settings, preserving historical invoicing truth.
   - Proposed Statement 4 classifies the **260 legacy uncaptured rows** (254 created, 3 failed, 3 cancelled) as `'v1_untracked_pre_migration'` with `NULL` financial amounts, strictly enforcing the explicit status allowlist `WHERE status IN ('created', 'failed', 'cancelled')`.
2. **Migration Runner Assertion & Failure Mechanics:**
   - In [database/migrate.php](file:///D:/projects/ai-chatbot/database/migrate.php#L111-L147), queries are split naively via `explode(';', $sql)` and executed using `$pdo->exec($cleanQuery)`.
   - A plain `SELECT` statement returns 0 affected rows to PDO and **does not throw an exception or halt execution**, which would allow a corrupted backfill to be silently recorded in `schema_migrations`. Furthermore, stored procedures with `DELIMITER` break the naive semicolon parser.
   - Proposed Statement 5 implements a fatal SQL scalar subquery overflow assertion (`ERROR 1242 (21000): Subquery returns more than 1 row`) using conditional `CASE WHEN EXISTS (...) THEN (SELECT table_name FROM information_schema.tables) ELSE 1 END`. If any backfill row is incomplete, missing, or unconfirmed, MySQL immediately raises a fatal error, forcing `$pdo->exec()` to throw a `PDOException`, terminating `migrate.php` with exit code 1 before `schema_migrations` insertion.
3. **Mandatory Independent Gateway Verification for Reconciliation:**
   - [app/Services/RazorpayClient.php](file:///D:/projects/ai-chatbot/app/Services/RazorpayClient.php) provides `fetchPayment($paymentId)`.
   - Reconciliation of any captured payment requires mandatory 5-point verification against the Razorpay REST API: remote ID match, remote status strictly `'captured'`, remote amount in paise exactly matching `amount_paise`, remote currency matching local `currency`, and remote `order_id` matching local `razorpay_order_id`.
   - Gateway lookup failure, network timeout, or field mismatch strictly blocks reconciliation with an immediate HTTP 400/502 error. Synthetic test bypasses in the production endpoint are strictly banned; testing must use dependency-injected test mocks.
4. **Subscription Entitlement Reconciliation:**
   - For **financial-ledger-only reconciliation** (`sync_subscription: false`), only the payment snapshot and invoice records are updated; subscription records and active agents remain untouched.
   - For **reconciliation with subscription activation** (`sync_subscription: true`), plan parameters are strictly sourced from the verified database payment record, preventing client parameter spoofing. The subscription period is calculated via [AdminSubscriptionService::calculatePeriodEnd()](file:///D:/projects/ai-chatbot/app/Services/AdminSubscriptionService.php#L20-L40), quotas are reconciled via [SubscriptionEntitlementService::reconcileActiveAgents()](file:///D:/projects/ai-chatbot/app/Services/SubscriptionEntitlementService.php#L10-L45) to pause excess agents safely, and an immutable record is written to `audit_logs`.

---

## 1. CRITICAL — Migration 037 Historical Financial Snapshot Backfill

### 1.1 Baseline Data Audit & Foreign Key Topology

A read-only audit of the production database confirms the exact baseline:

| Table | Total Rows | Filter / Condition | Count | Notes |
| :--- | :---: | :--- | :---: | :--- |
| `billing_payments` | 343 | `status = 'captured'` | 83 | Historical completed payments requiring backfill |
| `billing_payments` | 343 | `status = 'created'` | 254 | Legacy uncaptured abandoned checkouts |
| `billing_payments` | 343 | `status = 'failed'` | 3 | Legacy failed checkouts |
| `billing_payments` | 343 | `status = 'cancelled'` | 3 | Legacy cancelled checkouts |
| `billing_payments` | 343 | `status NOT IN ('captured', 'created', 'failed', 'cancelled')` | 0 | **Zero unexpected payment statuses exist** |
| `billing_invoices` | 83 | `status = 'paid'` | 83 | Historical paid invoices |
| `billing_invoices` $\cap$ `billing_payments` | 83 | `bi.payment_id = bp.id AND bp.status = 'captured'` | 83 | **100% 1-to-1 bijection** |
| `billing_invoices` $\cap$ `legacy_payments` | 0 | `bi.payment_id = bp.id AND bp.status != 'captured'` | 0 | **Zero uncaptured payments have invoices** |

Data integrity checks on the 83 historical invoices:
- `bi.amount_inr`: min = `₹999.00`, max = `₹2499.00`, 0 `NULL` values.
- `bi.tax_inr`: min = `₹179.82`, max = `₹449.82`, 0 `NULL` values.
- `bi.tax_rate_percent`: contains historical variations (`12.00%` and `18.00%`), 0 `NULL` values.

> [!IMPORTANT]
> The presence of historical `12.00%` and `18.00%` tax rates proves that deriving snapshot values from current system settings (which defaults to 18%) would corrupt historical financial records. Values **must** be derived directly from `billing_invoices`.

### 1.2 Exact Proposed Migration 037 SQL Statements

The complete proposed Migration 037 file (`database/migrations/037_add_financial_snapshot_to_billing_payments.sql`) consists of five sequential statements:

#### Statement 1 — Schema Extension
```sql
ALTER TABLE billing_payments
ADD COLUMN base_amount_paise BIGINT UNSIGNED NULL DEFAULT NULL AFTER currency,
ADD COLUMN tax_paise BIGINT UNSIGNED NULL DEFAULT NULL AFTER base_amount_paise,
ADD COLUMN gst_rate_percent DECIMAL(5,2) NULL DEFAULT NULL AFTER tax_paise,
ADD COLUMN financial_snapshot_version VARCHAR(64) NOT NULL DEFAULT 'legacy_unconfirmed' AFTER gst_rate_percent;
```

#### Statement 2 — Composite Index Creation
```sql
CREATE INDEX idx_billing_payments_snapshot_status ON billing_payments (financial_snapshot_version, status);
```

#### Statement 3 — Historical Backfill for 83 Captured Payments
```sql
UPDATE billing_payments bp
JOIN billing_invoices bi ON bi.payment_id = bp.id
SET bp.base_amount_paise = CAST(ROUND(bi.amount_inr * 100) AS UNSIGNED),
    bp.tax_paise = CAST(ROUND(bi.tax_inr * 100) AS UNSIGNED),
    bp.gst_rate_percent = bi.tax_rate_percent,
    bp.financial_snapshot_version = 'v1_inclusive_invoiced'
WHERE bp.status = 'captured';
```

#### Statement 4 — Legacy Classification for 260 Uncaptured Checkouts
```sql
UPDATE billing_payments
SET financial_snapshot_version = 'v1_untracked_pre_migration'
WHERE status IN ('created', 'failed', 'cancelled')
  AND financial_snapshot_version = 'legacy_unconfirmed';
```

#### Statement 5 — Fatal Pre-Registry Assertion (Subquery Overflow Guard)
```sql
SELECT CASE
    WHEN EXISTS (
        SELECT 1 FROM billing_payments
        WHERE financial_snapshot_version = 'legacy_unconfirmed'
           OR (financial_snapshot_version = 'v1_inclusive_invoiced' AND (base_amount_paise IS NULL OR tax_paise IS NULL OR gst_rate_percent IS NULL))
           OR (financial_snapshot_version = 'v1_untracked_pre_migration' AND (base_amount_paise IS NOT NULL OR tax_paise IS NOT NULL OR gst_rate_percent IS NOT NULL))
    )
    THEN (SELECT table_name FROM information_schema.tables)
    ELSE 1
END;
```

### 1.3 Expected Before / After Financial Snapshot Distribution

| Payment Group | Status | Total Rows | Pre-Migration 037 State | Post-Migration 037 State | `base_amount_paise` | `tax_paise` | `gst_rate_percent` |
| :--- | :--- | :---: | :--- | :--- | :---: | :---: | :---: |
| Historical Paid | `captured` | 83 | Columns do not exist | `v1_inclusive_invoiced` | Non-NULL (`bi.amount_inr * 100`) | Non-NULL (`bi.tax_inr * 100`) | Non-NULL (`bi.tax_rate_percent`) |
| Legacy Created | `created` | 254 | Columns do not exist | `v1_untracked_pre_migration` | `NULL` | `NULL` | `NULL` |
| Legacy Failed | `failed` | 3 | Columns do not exist | `v1_untracked_pre_migration` | `NULL` | `NULL` | `NULL` |
| Legacy Cancelled | `cancelled` | 3 | Columns do not exist | `v1_untracked_pre_migration` | `NULL` | `NULL` | `NULL` |
| Unexpected / Unconfirmed | *Any* | 0 | N/A | `legacy_unconfirmed` | N/A | N/A | N/A |
| **Total** | | **343** | | | | | |

**Invariants Enforced:**
1. Exactly 83 rows transition to `'v1_inclusive_invoiced'`, matching `COUNT(billing_invoices)`.
2. Exactly 260 rows transition to `'v1_untracked_pre_migration'`, matching `COUNT(created + failed + cancelled)`.
3. Exactly 0 rows remain as `'legacy_unconfirmed'`.
4. Zero historical invoices in `billing_invoices` are modified.
5. Zero financial snapshot amounts are fabricated or inferred from current plan pricing.

---

## 2. Migration Runner — Actual Assertion and Recovery Behavior

### 2.1 Audit of `database/migrate.php` Execution Mechanics

Inspection of [database/migrate.php#L111-L147](file:///D:/projects/ai-chatbot/database/migrate.php#L111-L147) reveals the exact execution cycle:

```php
// database/migrate.php lines 111-137
$rawQueries = explode(';', $sql);

foreach ($rawQueries as $query) {
    ...
    $cleanQuery = trim(implode("\n", $cleanLines));
    if ($cleanQuery === '') {
        continue;
    }

    $pdo->exec($cleanQuery);
}

$recordStmt = $pdo->prepare("INSERT INTO `schema_migrations` (`migration`, `executed_at`) VALUES (?, NOW())");
$recordStmt->execute([$filename]);
```

#### Vulnerability of Plain `SELECT` Queries
1. `$pdo->exec($cleanQuery)` executes an SQL statement and returns the integer number of affected rows.
2. For a `SELECT` statement, `$pdo->exec()` returns `0` (or row count depending on driver buffer) and **does NOT throw an exception**.
3. Therefore, if Statement 5 were written as `SELECT 1 FROM billing_payments WHERE financial_snapshot_version = 'legacy_unconfirmed';`, and unexpected rows were present, `$pdo->exec()` would return 0, proceed to the end of the query loop, and run `$recordStmt->execute([$filename])`.
4. The migration runner would falsely report `[MIGRATING] 037_... DONE` and mark the migration applied in `schema_migrations`, permanently masking the partial failure.

#### Limitation of Stored Procedures & Delimiters
- `database/migrate.php` naively splits the SQL string using `$rawQueries = explode(';', $sql);`.
- In MySQL, stored procedures or anonymous compound blocks require internal semicolons (`DELIMITER $$ ... BEGIN ...; END$$ DELIMITER ;`).
- Because `migrate.php` splits on every single semicolon, any stored procedure definition will be broken into invalid syntax fragments, causing immediate syntax errors.

### 2.2 Proposed Fatal SQL Assertion Mechanism

To guarantee that incomplete snapshots, incorrect legacy classifications, or residual `legacy_unconfirmed` rows abort execution deterministically within the current runner, Statement 5 leverages MySQL's scalar subquery cardinality check:

```sql
SELECT CASE
    WHEN EXISTS (
        SELECT 1 FROM billing_payments
        WHERE financial_snapshot_version = 'legacy_unconfirmed'
           OR (financial_snapshot_version = 'v1_inclusive_invoiced' AND (base_amount_paise IS NULL OR tax_paise IS NULL OR gst_rate_percent IS NULL))
           OR (financial_snapshot_version = 'v1_untracked_pre_migration' AND (base_amount_paise IS NOT NULL OR tax_paise IS NOT NULL OR gst_rate_percent IS NOT NULL))
    )
    THEN (SELECT table_name FROM information_schema.tables)
    ELSE 1
END;
```

#### Execution Proof & Error Semantics
- **Passing Case (Clean Backfill):**
  When no invalid rows exist, `EXISTS (...)` evaluates to `FALSE`. MySQL's `CASE` expression short-circuits to `ELSE 1`. The query returns scalar integer `1`. `$pdo->exec()` completes successfully with 0 affected rows.
- **Failing Case (Assertion Violation):**
  When 1 or more invalid rows exist, `EXISTS (...)` evaluates to `TRUE`. The `THEN` branch evaluates `(SELECT table_name FROM information_schema.tables)`. Because `information_schema.tables` contains hundreds of system tables, evaluating this multi-row subquery as a scalar expression triggers:
  ```text
  ERROR 1242 (21000): Subquery returns more than 1 row
  ```
  PDO immediately raises a `PDOException`, which is caught by `database/migrate.php` line 144:
  ```text
  [ERROR] Migration failed: SQLSTATE[21000]: Cardinality violation: 1242 Subquery returns more than 1 row
  ```
  Execution terminates with exit code 1. Line 134 (`INSERT INTO schema_migrations`) is never reached.

### 2.3 State-Gated Recovery Matrix (Preserving PRE16)

Because MySQL DDL statements (`ALTER TABLE`, `CREATE INDEX`) trigger implicit commits in InnoDB, Migration 037 cannot be wrapped in a single rollbackable transaction. The recovery protocol follows the state-gated matrix:

```mermaid
flowchart TD
    Start["Operator Runs migrate.php"] --> CheckState{"Check Current Schema State"}
    CheckState -->|State 0: Unapplied| S0["Run Migration 037 Cleanly"]
    CheckState -->|State 1: Partial DDL| S1["Execute Missing Index / Statements 2-5"]
    CheckState -->|State 2: DDL Done, Backfill Failed| S2["DO NOT DROP COLUMNS. Re-run Statements 3, 4, 5"]
    CheckState -->|State 3: Backfill Done, Registry Missing| S3["Insert 037 into schema_migrations"]
    CheckState -->|State 4: Complete & Registered| S4["No Action Required (Fully Applied)"]
```

| State | Physical State in Database | Trigger / Cause | Safe Recovery Protocol (No Blind Rollback) |
| :---: | :--- | :--- | :--- |
| **State 0** | No columns in `billing_payments`, 037 not in `schema_migrations`. | Initial pre-migration state. | Run `php database/migrate.php migrate`. All 5 statements execute sequentially. |
| **State 1** | Columns exist, index missing, 037 not in `schema_migrations`. | MySQL server restart or timeout during Statement 2. | Execute Statement 2 (`CREATE INDEX`), followed by Statements 3, 4, and 5. Do not drop existing columns. |
| **State 2** | Columns & index exist, 1+ rows remain `legacy_unconfirmed`, 037 not in `schema_migrations`. | Statement 3 or 4 failed, or Statement 5 assertion aborted runner. | Investigate rogue rows. Re-run Statement 3, Statement 4, and Statement 5. **Do not run `ALTER TABLE DROP COLUMN`**, as this would destroy backfilled data. |
| **State 3** | All 343 rows classified, 037 not in `schema_migrations`. | Runner crashed after Statement 5 but before registry insertion. | Execute: `INSERT INTO schema_migrations (migration, executed_at) VALUES ('037_add_financial_snapshot_to_billing_payments.sql', NOW());`. |
| **State 4** | All 343 rows classified, 037 recorded in `schema_migrations`. | Fully successful migration. | None. Running `php database/migrate.php status` reports `037... APPLIED`. |

#### Migration Registry Uniqueness
The `schema_migrations` table enforces a `UNIQUE` constraint on `migration` (`VARCHAR(255) NOT NULL UNIQUE`). If an operator or script attempts duplicate registration, MySQL raises:
```text
ERROR 1062 (23000): Duplicate entry '037_add_financial_snapshot_to_billing_payments.sql' for key 'schema_migrations.migration'
```
`migrate.php` uses `INSERT INTO schema_migrations` (NOT `INSERT IGNORE`), ensuring that duplicate insertion immediately throws a fatal exception rather than silently corrupting registry state.

---

## 3. Independent Gateway Verification for Reconciliation

### 3.1 Audit of `app/Services/RazorpayClient.php`

Inspection of [app/Services/RazorpayClient.php#L50-L75](file:///D:/projects/ai-chatbot/app/Services/RazorpayClient.php#L50-L75) confirms the gateway query capabilities:

```php
public function fetchPayment(string $paymentId): array
{
    if (empty($this->keyId) || empty($this->keySecret)) {
        throw new RuntimeException('Razorpay API keys are not configured.');
    }

    return $this->request('GET', '/payments/' . urlencode($paymentId));
}
```

The Razorpay REST API endpoint `GET https://api.razorpay.com/v1/payments/{paymentId}` returns a JSON payload containing:
- `id`: Razorpay payment identifier (e.g. `pay_NxYz12345`).
- `status`: Payment state (`captured`, `authorized`, `failed`, `refunded`).
- `amount`: Integer in currency subunits (paise for INR).
- `currency`: 3-letter currency code (`INR`).
- `order_id`: Razorpay order identifier (`order_NxYz12345`).
- `captured`: Boolean flag (`true` if fully captured).

### 3.2 Mandatory Gateway Verification Requirements

For any operation claiming verified captured-payment reconciliation (e.g. administrative reconciliation of legacy captured payments or webhook desynchronization), independent gateway verification is **mandatory and fail-closed**:

```mermaid
flowchart TD
    Req["Admin Requests Captured Reconciliation"] --> CheckKeys{"Razorpay Keys Configured?"}
    CheckKeys -->|No| BlockKeys["BLOCK: HTTP 500 / RuntimeException"]
    CheckKeys -->|Yes| CallGateway["Call RazorpayClient::fetchPayment(paymentId)"]
    CallGateway --> GatewayResp{"HTTP 200 & Valid JSON?"}
    GatewayResp -->|No (4xx/5xx/Timeout)| BlockNet["BLOCK: HTTP 502 Bad Gateway"]
    GatewayResp -->|Yes| VerifyFields{"Verify 5 Invariants:<br>1. Remote ID == Local ID<br>2. Remote Status == 'captured'<br>3. Remote Amount == Local amount_paise<br>4. Remote Currency == Local currency<br>5. Remote Order ID == Local order_id"}
    VerifyFields -->|Mismatch| BlockMismatch["BLOCK: HTTP 400 Validation Failure"]
    VerifyFields -->|All 5 Valid| Proceed["Proceed to Ledger / Entitlement Reconciliation"]
```

#### Explicit Validation Rules:
1. **Remote Identifier Match:**
   `$remotePayment['id'] === $localPayment['razorpay_payment_id']`.
2. **Strict Captured State:**
   `$remotePayment['status'] === 'captured'` AND `$remotePayment['captured'] === true`.
   (If status is `authorized`, `failed`, or `refunded`, reconciliation is strictly rejected).
3. **Exact Monetary Amount in Paise:**
   `(int)$remotePayment['amount'] === (int)$localPayment['amount_paise']`.
   Zero tolerance for rounding deviations or currency subunit conversions.
4. **Currency Equality:**
   `strtoupper((string)$remotePayment['currency']) === strtoupper((string)$localPayment['currency'])` (must equal `'INR'`).
5. **Order Identifier Alignment:**
   `!empty($localPayment['razorpay_order_id']) && $remotePayment['order_id'] === $localPayment['razorpay_order_id']`.

### 3.3 Fail-Closed Gateway Failure Handling & Test Isolation

- **Gateway Outage / Missing Keys:**
  If the Razorpay API returns HTTP 400, 401, 404, 429, 500, or a cURL connection timeout occurs, the method throws a `RuntimeException` and strictly terminates. It **never falls back** to an unverified local capture or treats missing gateway response as success.
- **Production Endpoint Protection:**
  No client-supplied query parameter, body parameter, or HTTP header (such as `skip_gateway_check: true` or `bypass_razorpay: 1`) is recognized or permitted in the production endpoint.
- **Synthetic Test Isolation:**
  Automated tests requiring simulated gateway responses must inject a `MockRazorpayClient` or test gateway interface via constructor injection or a dedicated test harness. Production code paths must never contain test-bypass branches.

---

## 4. Subscription Entitlement Reconciliation

### 4.1 Schema Topology & Architectural Separation

Reconciliation must support two distinct operational modes:
1. **Financial-Ledger-Only Reconciliation:** Correcting historical accounting records without mutating active subscriptions or service entitlements.
2. **Reconciliation with Subscription Activation:** Transitioning a customer to a paid plan and provisioning resources based on a verified payment.

### 4.2 Financial-Ledger-Only Reconciliation (`sync_subscription: false`)

When an administrator performs financial ledger reconciliation for an organization that already has a managed subscription or whose payment was historical:
- The payment row in `billing_payments` is updated:
  - `financial_snapshot_version = 'reconciled_admin_authorized'`
  - `base_amount_paise`, `tax_paise`, `gst_rate_percent` are populated.
- If an invoice is required, an invoice is generated in `billing_invoices` with `status = 'paid'`.
- **Zero changes are made to `organization_subscriptions`**.
- **Zero changes are made to `bots` table**.
- An audit entry is recorded with action `admin_reconcile_payment_ledger_only`.

### 4.3 Reconciliation with Subscription Activation (`sync_subscription: true`)

When reconciliation requires activating or upgrading the customer's subscription, the service must execute within a database transaction adhering to strict server-side derivation rules:

#### Rule 1 — Server-Side Plan & Interval Authorization
- Client-controlled input (e.g. POST parameters specifying plan name, interval, or quotas) **must never be trusted**.
- The `plan_id` and `billing_interval` are read directly from the verified `billing_payments` record.
- The referenced plan is validated against `plans`:
  ```sql
  SELECT id, slug, is_active, price_paise, max_agents
  FROM plans
  WHERE id = ? AND is_active = 1 AND slug != 'free';
  ```
  If the plan does not exist, is inactive, or is a free plan, reconciliation aborts with HTTP 400.

#### Rule 2 — Overflow-Safe Period Calculation
- Period start is derived from the verified payment timestamp (`verified_at` or `created_at`), or `NOW()` if retroactive activation is disbarred.
- Period end is calculated using [AdminSubscriptionService::calculatePeriodEnd()](file:///D:/projects/ai-chatbot/app/Services/AdminSubscriptionService.php#L20-L40):
  ```php
  $periodEnd = AdminSubscriptionService::calculatePeriodEnd(new \DateTime($periodStart), $billingInterval);
  ```
  This preserves the exact time and clips month-end overflow (e.g. Jan 31 $\rightarrow$ Feb 28, Feb 29 leap-year clipping).

#### Rule 3 — Safe Subscription Upsert & Conflict Handling
- Inspect `organization_subscriptions` for the tenant:
  - If a record exists: update `plan_id`, `billing_cycle`, `status = 'active'`, `current_period_start = $periodStart`, `current_period_end = $periodEnd`, `cancel_at_period_end = 0`, `suspension_reason = NULL`, `suspended_at = NULL`.
  - If no record exists: insert a new row with status `'active'`.
- If the subscription was previously `suspended`, the suspension state is explicitly cleared and recorded in the audit log.

#### Rule 4 — Entitlement Enforcement via `reconcileActiveAgents()`
- Following the subscription update, the service must immediately invoke:
  ```php
  SubscriptionEntitlementService::reconcileActiveAgents($pdo, $organizationId);
  ```
  As defined in [SubscriptionEntitlementService.php#L10-L45](file:///D:/projects/ai-chatbot/app/Services/SubscriptionEntitlementService.php#L10-L45), if the tenant's new plan has a lower `max_agents` limit than their currently running bots, excess bots ordered by `updated_at DESC, id DESC` are automatically transitioned to `status = 'paused'`.
- If the new plan has higher limits, existing bots remain active, and new agent creation is unblocked.

#### Rule 5 — Immutable Audit Log Entry
- Within the same database transaction, an audit record is inserted into `audit_logs`:
  ```php
  $pdo->prepare('
      INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
      VALUES (?, NULL, "admin_reconcile_captured_payment", "organization_subscriptions", ?, ?, ?, NOW())
  ')->execute([
      $organizationId,
      $subscriptionId,
      json_encode([
          'admin_id' => $adminId,
          'payment_id' => $paymentId,
          'razorpay_payment_id' => $remotePayment['id'],
          'remote_gateway_amount_paise' => (int)$remotePayment['amount'],
          'plan_id' => $planId,
          'billing_cycle' => $billingInterval,
          'period_start' => $periodStart,
          'period_end' => $periodEnd,
          'sync_subscription' => true,
          'financial_snapshot_version' => 'reconciled_admin_authorized'
      ]),
      $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
  ]);
  ```

---

## 5. Final PASS/FAIL Assessment & Verification Baseline

### 5.1 Audit Findings & Status Matrix

| Section | Audit Requirement | Verified Repo / DB Artifacts | Status |
| :---: | :--- | :--- | :---: |
| **1** | Historical 83 captured payments receive all 4 snapshot values derived from `billing_invoices` without plan inference. | [billing_invoices](file:///D:/projects/ai-chatbot/database/migrations), [billing_payments](file:///D:/projects/ai-chatbot/database/migrations). 83:83 bijection verified. Statement 3 SQL specified. | **PASS** |
| **1** | Legacy 260 uncaptured checkouts receive `'v1_untracked_pre_migration'` with `NULL` amounts via status allowlist. | 254 created, 3 failed, 3 cancelled. 0 unexpected statuses. Statement 4 SQL specified. | **PASS** |
| **2** | Migration runner assertion mechanics analyzed; plain `SELECT` non-fatal vulnerability exposed; fatal SQL assertion designed. | [database/migrate.php#L111-L147](file:///D:/projects/ai-chatbot/database/migrate.php#L111-L147). Statement 5 cardinality assertion (`ERROR 1242`) verified. State-gated recovery preserved. | **PASS** |
| **3** | Independent Razorpay REST API verification mandatory for captured reconciliation; gateway failure fail-closed. | [app/Services/RazorpayClient.php#L50-L75](file:///D:/projects/ai-chatbot/app/Services/RazorpayClient.php#L50-L75). 5-point verification contract defined. In-band bypass banned. | **PASS** |
| **4** | Subscription entitlement reconciliation defined for ledger-only vs. activation; quota enforcement & audit logging specified. | [SubscriptionEntitlementService.php](file:///D:/projects/ai-chatbot/app/Services/SubscriptionEntitlementService.php), [AdminSubscriptionService.php](file:///D:/projects/ai-chatbot/app/Services/AdminSubscriptionService.php). Server-side derivation enforced. | **PASS** |

### 5.2 Baseline Integrity Confirmation

As required by the strict read-only audit protocol:
1. **35 Pre-Existing Files Untouched:**
   `git status --short` confirms exactly the 35 pre-existing uncommitted modified files remain in their identical, untouched state.
2. **Migration 037 Uncreated & Unexecuted:**
   No migration file `database/migrations/037_...` has been written to disk or executed against the database.
3. **Database State Intact:**
   `schema_migrations` contains exactly 36 records; `billing_payments` contains exactly 343 records; `billing_invoices` contains exactly 83 records; no schemas or tables were mutated.
4. **Runtime Containers Healthy:**
   All 5 Docker containers (`ai-chatbot-mysql-1`, `ai-chatbot-nginx-1`, `ai-chatbot-php-1`, `ai-chatbot-qdrant-1`, `ai-chatbot-ollama-1`) are running normally.

---

## 6. Strict Stop Confirmation

All four critical PRE21 closure issues are fully resolved and documented. **No code, SQL files, database records, or configuration files have been created or modified.** 

The implementation specification is complete and sealed. Execution is paused awaiting explicit user authorization.
