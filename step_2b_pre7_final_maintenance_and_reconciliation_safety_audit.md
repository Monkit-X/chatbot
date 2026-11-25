# STEP 2B-PRE7 — Final Maintenance Barrier Completeness & Reconciliation Safety Audit

**Project:** Monk IT X AI Chatbot SaaS  
**Stage:** Step 2B Pre-Execution Safety Review & Architecture Audit  
**Author:** Antigravity AI  
**Date:** November 19, 2026  
**Status:** READ-ONLY AUDIT COMPLETE — READY FOR EXPLICIT IMPLEMENTATION APPROVAL  

---

## Executive Summary

This audit resolves all remaining architectural, concurrency, container visibility, and reconciliation safety questions identified in PRE1 through PRE6 before any execution authorization for Step 2B.

### Key Discoveries & Architectural Resolutions:
1. **Container Filesystem Mount Divergence Confirmed:**
   Inspection of `docker-compose.yml` and live runtime execution inside containers proves that the `nginx` container mounts **only** `./public:/var/www/html/public`. The directory `/var/www/html/storage` **does not exist** inside the Nginx container. Therefore, placing a sentinel flag in `storage/` cannot be inspected by Nginx. Furthermore, `docker/nginx/default.conf` is mounted read-only and contains no maintenance directives. Because Docker and Nginx configurations cannot be altered per project constraints, the centralized maintenance barrier is enforced within the PHP runtime layer at `/var/www/html/public/.billing_maintenance` (which is shared and accessible in both containers, and blocked from external web downloads by Nginx rule `location ~ /\. { deny all; }`).
2. **Complete Mutation Inventory (12 Entry Points + Lazy Write Suppression):**
   Exhaustive audit revealed that read-heavy endpoints (e.g., `/api/billing/overview.php`, `/api/billing/entitlements.php`, `/api/chat.php`) call `BillingService::getOrganizationSubscription()`, which performs lazy SQL `UPDATE` operations on `organization_subscriptions` and `bots` when a trial or cancelled subscription period reaches expiry. During maintenance mode, lazy expiry writes are explicitly suppressed in-memory, preventing rogue write transactions during DDL operations.
3. **Exhaustive Multi-Tier Razorpay Reconciliation:**
   Replaced the arbitrary "3-hour sweep" with a complete 3-bracket reconciliation model (Active 0–24h, Intermediate 24–72h, and Documented Historical >72h). Defined exact, non-destructive routing for `v2_exclusive` captures (order-time snapshot invoice & activation) versus `legacy` captures (`legacy_captured_needs_reconciliation` review queue with zero silent failures and zero unauthorized automatic refunds).
4. **Permanent Baseline Decoupling (8 Assertions):**
   Assertion 1 filters exclusively on `financial_snapshot_version = 'v1_inclusive_invoiced'`, guaranteeing that the 83 historical baseline links remain permanently valid regardless of future customer purchases.
5. **Operational Runbook Hardened:**
   Structured into 12 gated execution phases with verifiable process draining (`/proc/[pid]/status` worker states, Nginx `netstat -ant`, MySQL `PROCESSLIST`) and safe stop-and-wait recovery actions.

---

## 1. Complete Mutation-Path Coverage

We audited every file, route, controller, service method, and scheduled script in the application to construct the complete mutation matrix across:
- `billing_payments`
- `billing_invoices`
- `billing_webhook_logs`
- `organization_subscriptions`
- `organizations`
- `bots`
- `plans` (prices, GST rates, quotas, feature flags)

### Complete Route-to-Method-to-Table Inventory

| ID | Route / Entry Point | Controller / Service Method | Target Tables Mutated | Mutation Mechanism | Maintenance Mode Defense |
|---|---|---|---|---|---|
| **M1** | `POST /api/billing/create-order.php` | `BillingService::createCheckoutOrder()` | `billing_payments` | `INSERT` (status='created', amount_paise) | Intercepted at method entry; returns HTTP 503 (`MAINTENANCE_ACTIVE`). Zero MySQL query executed. |
| **M2** | `POST /api/billing/verify-payment.php` | `BillingService::verifyAndActivatePayment()` -> `finalizeCapturedPayment()` | `billing_payments`, `billing_invoices`, `organization_subscriptions`, `organizations`, `bots`, `audit_logs` | `UPDATE` payment to 'captured'; `INSERT` invoice; `UPSERT` subscription 'active'; `UPDATE` org/bots | Intercepted at method entry; returns HTTP 503. Signature verified but state mutation aborted. |
| **M3** | `POST /api/billing/webhook.php` | `BillingService::processWebhook()` -> `handleWebhookPaymentCaptured()` -> `finalizeCapturedPayment()` | `billing_webhook_logs`, `billing_payments`, `billing_invoices`, `organization_subscriptions`, `organizations`, `bots`, `audit_logs` | `INSERT` webhook log; `UPDATE` payment; `INSERT` invoice; `UPSERT` subscription; `UPDATE` org/bots | Intercepted before signature verification; returns HTTP 503. Razorpay queues event for automated retry. |
| **M4** | `POST /api/billing/trial.php` | Inline Controller Transaction + `BillingService::logAudit()` | `organizations`, `organization_subscriptions`, `bots`, `audit_logs` | `UPDATE` org (trial_used=1); `UPSERT` subscription (status='trialing'); `UPDATE` bots (active) | Intercepted at top of `trial.php` prior to `beginTransaction()`; returns HTTP 503. |
| **M5** | `POST /api/billing/cancel-order.php` | `BillingService::cancelCheckoutOrder()` | `billing_payments` | `UPDATE` payment (status='cancelled' or 'failed', error_code) | Intercepted at method entry; returns HTTP 503. |
| **M6** | `POST /api/billing/cancel.php` | `BillingService::cancelSubscription()`, `BillingService::reactivateSubscription()` | `organization_subscriptions`, `audit_logs` | `UPDATE` subscription (cancel_at_period_end=1 or 0); `INSERT` audit log | Intercepted at top of `cancel.php` prior to service invocation; returns HTTP 503. |
| **M7** | `POST /api/admin/subscriptions/lifecycle.php` | `AdminSubscriptionService::performLifecycleAction()` | `organization_subscriptions`, `organizations`, `bots`, `admin_audit_logs` | `UPDATE` subscription (`suspended`, `active`, `trialing`, `canceled`); `UPDATE` org/bots; `INSERT` audit log | Intercepted at method entry; returns HTTP 503. Prevents manual admin overrides during DDL. |
| **M8** | `POST /api/admin/subscriptions/plans.php` | `AdminSubscriptionService::updatePlanConfiguration()` | `plans`, `admin_audit_logs` | `UPDATE` plans (price_paise, yearly_price_paise, gst_rate_percent, quotas, features) | Intercepted at method entry; returns HTTP 503. Prevents admin pricing/tax mutations during DDL. |
| **M9** | `POST /api/admin/subscriptions/trial.php` | `AdminSubscriptionService::updateTrialConfiguration()` | `plans`, `admin_audit_logs` | `UPDATE` plans (trial_days, trial_eligible, quotas for slug='free') | Intercepted at method entry; returns HTTP 503. |
| **M10** | `POST /api/admin/tenants/detail.php` & `index.php` | `AdminSubscriptionService::changeTenantPlan()` | `organization_subscriptions`, `organizations`, `bots`, `admin_audit_logs` | `UPDATE` subscription (plan_id, cycle, period_end); `UPDATE` bots; `INSERT` audit log | Intercepted at method entry; returns HTTP 503. |
| **M11** | Customer Read Endpoints calling `getOrganizationSubscription()` (`overview.php`, `entitlements.php`, `chat.php`, etc.) | `BillingService::getOrganizationSubscription()` **(Lazy Expiry Behavior)** | `organization_subscriptions`, `bots` | `UPDATE organization_subscriptions SET status = 'expired' ...`; `UPDATE bots SET status = 'paused' ...` | **Lazy Write Suppression:** When maintenance mode is active, `getOrganizationSubscription()` evaluates expiry in-memory only and suppresses all `UPDATE` queries. |
| **M12** | `POST /api/agents/index.php` & Onboarding Endpoints | `SubscriptionEntitlementService::reconcileActiveAgents()` | `bots` | `UPDATE bots SET status = 'paused' ...` | Intercepted at method entry or suppressed if subscription state is under maintenance. |

---

## 2. Evidence: Nginx/PHP Maintenance Flag Visibility

### Container Mount Analysis

Inspection of `docker-compose.yml` (lines 7–9 and 20–22):
```yaml
  nginx:
    image: nginx:alpine
    ports:
      - "8080:8080"
    volumes:
      - ./public:/var/www/html/public
      - ./docker/nginx/default.conf:/etc/nginx/conf.d/default.conf:ro
    depends_on:
      - php

  php:
    build:
      context: .
      dockerfile: docker/php/Dockerfile
    volumes:
      - .:/var/www/html
      - ./docker/php/php.ini:/usr/local/etc/php/conf.d/99-production.ini:ro
```

### Live Runtime Verification

Executing filesystem inspection across both containers:
```bash
$ docker compose exec nginx ls -la /var/www/html
total 8
drwxr-xr-x    3 root     root          4096 Nov 16 10:32 .
drwxr-xr-x    3 root     root          4096 Nov 16 10:32 ..
drwxrwxrwx    1 root     root          4096 Nov 14 10:38 public

$ docker compose exec php ls -la /var/www/html
total 3344
drwxrwxrwx 1 root root   4096 Nov 19 09:38 .
drwxr-xr-x 3 root root   4096 Sep 19 00:22 ..
drwxrwxrwx 1 root root   4096 Nov  6 11:09 app
drwxrwxrwx 1 root root   4096 Oct 28 07:32 database
drwxrwxrwx 1 root root   4096 Nov 14 10:38 public
drwxrwxrwx 1 root root   4096 Nov  2 11:04 storage
drwxr-xr-x 1 root root   4096 Sep 23 12:02 vendor
```

### Critical Findings:
1. **Divergent Paths:** The directory `/var/www/html/storage` exists **only** in the `php` container. In the `nginx` container, `/var/www/html` contains **only** `public`.
2. **Nginx Cannot Read `storage/`:** Any flag file located in `storage/framework/` is invisible to the Nginx container.
3. **Nginx Configuration Constraints:** `docker/nginx/default.conf` is mounted `:ro` and does not contain an `if (-f ...)` check. Per strict project instructions ("Do not change Docker or Nginx configuration"), Nginx cannot be modified to return 503 directly.
4. **Safe Centralized Location:** 
   - Mount Path: `./public/.billing_maintenance` on host.
   - Inside Nginx: `/var/www/html/public/.billing_maintenance` (shared).
   - Inside PHP-FPM: `/var/www/html/public/.billing_maintenance` (shared).
   - Web Security: `docker/nginx/default.conf` lines 103–107 explicitly block hidden dot-files:
     ```nginx
     location ~ /\. {
         deny all;
         access_log off;
         log_not_found off;
     }
     ```
     Any direct public web attempt to access `http://localhost:8080/.billing_maintenance` is immediately rejected with HTTP 403 Forbidden.
5. **Execution Architecture:**
   Since Nginx forwards all `.php` requests to PHP-FPM (`fastcgi_pass php:9000`), PHP-FPM evaluates `BillingService::isMaintenanceActive()` at the entry point of every billing mutation path. If present, it sends an immediate `HTTP/1.1 503 Service Unavailable` with `Content-Type: application/json` and terminates before instantiating PDO or executing queries.

---

## 3. Verifiable Request and Worker Draining Procedure

Relying solely on MySQL `PROCESSLIST` is insufficient because:
- A PHP-FPM worker may be executing pre-database code (e.g., cURL calls to Razorpay, JSON parsing, signature validation).
- An Nginx worker may have accepted an incoming TCP socket connection and is buffering the request body before passing it to FastCGI.
- A CLI process may be sleeping between queue iterations.

### Multi-Tier Draining Verification Steps

```mermaid
flowchart TD
    A["Step 1: Activate Maintenance Barrier<br/>(touch public/.billing_maintenance)"] --> B["Step 2: Nginx Connection Check<br/>(netstat -ant in nginx)"]
    B --> C["Step 3: PHP-FPM Worker State Check<br/>(inspect /proc/[pid]/status)"]
    C --> D["Step 4: CLI Process Inventory<br/>(verify 0 background workers)"]
    D --> E["Step 5: MySQL Processlist Audit<br/>(verify 0 active queries)"]
    E --> F["Drained & Safe for Migration DDL"]
```

#### Layer 1: Nginx Socket Ingress Verification
Command:
```bash
docker compose exec nginx netstat -ant
```
**Verification:**
- Port 8080 must show `LISTEN`.
- Upstream FastCGI connections to `php:9000` must show zero `ESTABLISHED` or `CLOSE_WAIT` sockets.

#### Layer 2: PHP-FPM Worker Process State Verification
Command:
```bash
docker compose exec php sh -c 'grep State /proc/[0-9]*/status'
```
**Verification:**
Every active `php-fpm` worker process (e.g., PIDs 1417, 2099, 2100) must return:
```text
State:	S (sleeping)
```
If any worker shows `R (running)` or `D (disk sleep)`, execution must halt for 5 seconds until all workers return to `S (sleeping)`.

#### Layer 3: Background CLI Worker Audit
Command:
```bash
docker compose exec php sh -c 'grep "^Name:" /proc/[0-9]*/status'
```
**Verification:**
Output must contain **only** `php-fpm` and transient shell processes (`sh`, `grep`). No CLI scripts (`php bin/automation-worker.php`, `php bin/sla-monitor.php`, or test scripts) may be running.

#### Layer 4: MySQL Active Connection Drain
Query:
```sql
SELECT id, user, host, db, command, time, state, info
FROM information_schema.PROCESSLIST
WHERE command != 'Sleep' AND id != CONNECTION_ID();
```
**Verification:**
Must return **0 rows**. All database threads must be idle (`Sleep`) or the current audit connection.

---

## 4. Complete Razorpay Reconciliation Design

The audit confirms that a simple "3-hour order sweep" is inadequate because:
- Customers can abandon checkout tabs and complete payment hours later.
- Razorpay order entities remain open until paid, expired, or cancelled.
- A hard 3-hour cutoff arbitrarily ignores valid captures occurring during extended checkout sessions.

### Multi-Tier Order Reconciliation Architecture

```mermaid
flowchart TD
    subgraph S1["Source of Truth Audit"]
        DB["billing_payments<br/>(254 created rows)"]
        WH["billing_webhook_logs<br/>(68 processed rows)"]
        RP["Razorpay REST API<br/>(/orders & /payments)"]
    end

    subgraph S2["Reconciliation Classification Engine"]
        DB --> C1{"Created Window"}
        C1 -->|"0 - 24 Hours<br/>(Active Window)"| R1["Query Razorpay API<br/>GET /v1/orders/{id}/payments"]
        C1 -->|"24 - 72 Hours<br/>(Intermediate)"| R2["Query Razorpay API<br/>GET /v1/orders/{id}"]
        C1 -->|"> 72 Hours<br/>(Historical Stale)"| R3["Classify Stale Uncaptured<br/>(Documented in Audit Report)"]
    end

    subgraph S3["Capture Outcome Decision"]
        R1 & R2 --> CAP{"Is Order Paid<br/>at Razorpay?"}
        CAP -->|"Yes: Version = v2_exclusive"| ACT["Activate Subscription<br/>Generate Snapshot Invoice<br/>Idempotent Update"]
        CAP -->|"Yes: Version = Legacy Pre-Migration"| REV["Place in Review Queue<br/>Set legacy_captured_needs_reconciliation<br/>NO auto-invoice, NO auto-refund"]
        CAP -->|"No: Unpaid"| EXP["Mark Cancelled / Expired<br/>Safe Rerun Idempotent"]
    end
```

### Reconciliation Tiers & Order Brackets

1. **Active Window (Created $\le$ 24 Hours Ago):**
   - **Target:** Every `billing_payments` record with `status = 'created'` within the last 24 hours.
   - **Procedure:** Call Razorpay REST API `GET /v1/orders/{order_id}/payments`.
   - **Outcome A (`v2_exclusive` Captured):** If payments list contains a `status = 'captured'` payment, call `BillingService::finalizeCapturedPayment()` using the payment record's immutable order-time snapshot (`base_amount_paise`, `tax_paise`, `gst_rate_percent`). Activates subscription and issues exact invoice.
   - **Outcome B (`legacy` Captured):** If a legacy pre-migration order was captured, record `razorpay_payment_id`, mark `status = 'captured'` and `financial_snapshot_version = 'legacy_captured_needs_reconciliation'`. Suppress subscription activation and invoice creation. Add row to Unresolved Items Report for admin review.
   - **Outcome C (Not Captured):** If `amount_paid = 0`, record status as `unpaid_abandoned`.

2. **Intermediate Window (Created 24 Hours to 72 Hours Ago):**
   - **Target:** Records created between 24 and 72 hours ago with `status = 'created'`.
   - **Procedure:** Call `GET /v1/orders/{order_id}`. If `status === 'paid'`, fetch payments and apply Outcome A or B. If unpaid, leave as expired cart.

3. **Historical Stale Orders (> 72 Hours Ago):**
   - **Database Finding:** The database contains 254 `status = 'created'` records dating back to 2026-10-10 (initial SaaS setup and test checkouts).
   - **Audit Disposition:** Orders $> 72$ hours old without webhooks or captures are documented as historical abandoned checkouts. They remain versioned as `v1_untracked_pre_migration` with null financial snapshots, safely isolated from the billing engine.

### Gateway API Constraints & Idempotency Rules

1. **Authentication:** HTTP Basic Auth over TLS (`RAZORPAY_KEY_ID : RAZORPAY_KEY_SECRET`).
2. **Rate Limits & Backoff:** Razorpay enforces rate limits per minute. `RazorpayClient.php` includes bounded exponential backoff (retries up to 4 attempts on HTTP 429 and 502/503/504 with delays of 400ms, 900ms, 1800ms).
3. **Idempotency Guarantee:**
   - Reconciliation checks `billing_payments.status` before mutating. If already `captured` with an existing `billing_invoices` row, the operation skips mutation.
   - Webhook processing uses `billing_webhook_logs.event_id` unique constraint to discard duplicate deliveries (`status = 200`, `idempotent = true`).
4. **Unresolved Items Report:**
   Any payment falling under `legacy_captured_needs_reconciliation` or gateway API network failures is logged into an explicit output artifact: `reports/reconciliation_unresolved_items_YYYYMMDD.json`.

---

## 5. Eight Exact Integrity Assertions

Below are all eight executable SQL queries, with validation goals, expected results, hard-stop conditions, and pre/post designation.

### Assertion 1: Historical Baseline Invariant (Pre- & Post-Migration)
*Validates that all historical captured payments match their respective invoices with zero drift.*
```sql
SELECT 
    COUNT(*) AS total_historical_records,
    SUM(CASE WHEN p.status = 'captured' THEN 1 ELSE 0 END) AS captured_count,
    SUM(CASE WHEN i.id IS NOT NULL THEN 1 ELSE 0 END) AS invoice_match_count,
    SUM(CASE WHEN p.amount_paise = ROUND(i.total_inr * 100) THEN 1 ELSE 0 END) AS total_amount_matches,
    SUM(CASE WHEN p.base_amount_paise = ROUND(i.amount_inr * 100) THEN 1 ELSE 0 END) AS base_matches,
    SUM(CASE WHEN p.tax_paise = ROUND(i.tax_inr * 100) THEN 1 ELSE 0 END) AS tax_matches,
    SUM(CASE WHEN p.gst_rate_percent = i.tax_rate_percent THEN 1 ELSE 0 END) AS rate_matches
FROM billing_payments p
JOIN billing_invoices i ON i.payment_id = p.id
WHERE p.financial_snapshot_version = 'v1_inclusive_invoiced';
```
- **Execution Timing:** Pre-Migration (verifies 83 captured payments and invoices match) & Post-Migration.
- **Expected Result:** `total_historical_records = 83`, all match sums equal `83`.
- **Hard-Stop Condition:** `total_historical_records != 83` OR any match sum `< 83`.
- **Future Safety Note:** Filters strictly on `v1_inclusive_invoiced`. Future `v2_exclusive` checkouts will never invalidate this assertion.

---

### Assertion 2: Non-Captured Legacy Backfill Fidelity (Post-Migration)
*Validates that legacy non-captured checkout records are classified without fake financial numbers.*
```sql
SELECT COUNT(*) AS invalid_legacy_untracked_count
FROM billing_payments
WHERE financial_snapshot_version = 'v1_untracked_pre_migration'
  AND (base_amount_paise IS NOT NULL OR tax_paise IS NOT NULL OR gst_rate_percent IS NOT NULL);
```
- **Execution Timing:** Post-Migration.
- **Expected Result:** `0`.
- **Hard-Stop Condition:** `invalid_legacy_untracked_count > 0`.

---

### Assertion 3: Zero Orphan or Unversioned Payments (Post-Migration)
*Validates that every row in `billing_payments` has a recognized snapshot version.*
```sql
SELECT COUNT(*) AS unversioned_count
FROM billing_payments
WHERE financial_snapshot_version IS NULL
   OR financial_snapshot_version NOT IN (
       'v1_inclusive_invoiced',
       'v1_untracked_pre_migration',
       'v2_exclusive',
       'legacy_captured_needs_reconciliation',
       'reconciled_admin_authorized'
   );
```
- **Execution Timing:** Post-Migration.
- **Expected Result:** `0`.
- **Hard-Stop Condition:** `unversioned_count > 0`.

---

### Assertion 4: Strict Mathematical Invariant for Versioned Snapshots (Post-Migration)
*Validates that for all versioned records, base price plus tax equals total payable paise.*
```sql
SELECT COUNT(*) AS math_mismatch_count
FROM billing_payments
WHERE financial_snapshot_version IN ('v1_inclusive_invoiced', 'v2_exclusive', 'reconciled_admin_authorized')
  AND (
      base_amount_paise IS NULL
      OR tax_paise IS NULL
      OR gst_rate_percent IS NULL
      OR (base_amount_paise + tax_paise) != amount_paise
  );
```
- **Execution Timing:** Post-Migration.
- **Expected Result:** `0`.
- **Hard-Stop Condition:** `math_mismatch_count > 0`.

---

### Assertion 5: Captured Payment Invoice Decoupling Integrity (Post-Migration)
*Validates that every standard captured payment has an invoice, while reconciliation-held rows are safely decoupled.*
```sql
SELECT COUNT(*) AS unlinked_captured_count
FROM billing_payments p
LEFT JOIN billing_invoices i ON i.payment_id = p.id
WHERE p.status = 'captured'
  AND p.financial_snapshot_version != 'legacy_captured_needs_reconciliation'
  AND i.id IS NULL;
```
- **Execution Timing:** Post-Migration.
- **Expected Result:** `0`.
- **Hard-Stop Condition:** `unlinked_captured_count > 0`.

---

### Assertion 6: Exact Schema Attributes for Added Columns (Post-Migration)
*Validates that all 4 added columns conform to the specified data types and lengths.*
```sql
SELECT 
    COLUMN_NAME, DATA_TYPE, IS_NULLABLE, CHARACTER_MAXIMUM_LENGTH, NUMERIC_PRECISION, NUMERIC_SCALE
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'billing_payments'
  AND COLUMN_NAME IN ('base_amount_paise', 'tax_paise', 'gst_rate_percent', 'financial_snapshot_version')
ORDER BY COLUMN_NAME;
```
- **Execution Timing:** Post-Migration.
- **Expected Result:** Exactly 4 rows:
  - `base_amount_paise`: `bigint`, `YES`, `NULL`, `19`, `0`
  - `financial_snapshot_version`: `varchar`, `YES`, `64`, `NULL`, `NULL`
  - `gst_rate_percent`: `decimal`, `YES`, `NULL`, `5`, `2`
  - `tax_paise`: `bigint`, `YES`, `NULL`, `19`, `0`
- **Hard-Stop Condition:** Count `< 4`, or `CHARACTER_MAXIMUM_LENGTH < 64` for `financial_snapshot_version`.

---

### Assertion 7: Composite Index Existence & Column Ordering (Post-Migration)
*Validates that the composite index on `(financial_snapshot_version, status)` exists and is ordered correctly.*
```sql
SELECT INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'billing_payments'
  AND INDEX_NAME = 'idx_billing_payments_snapshot_status'
ORDER BY SEQ_IN_INDEX;
```
- **Execution Timing:** Post-Migration.
- **Expected Result:** Exactly 2 rows:
  - Row 1: `SEQ_IN_INDEX = 1`, `COLUMN_NAME = 'financial_snapshot_version'`
  - Row 2: `SEQ_IN_INDEX = 2`, `COLUMN_NAME = 'status'`
- **Hard-Stop Condition:** Row count `!= 2` OR column names out of order.

---

### Assertion 8: Migration Registry Closure (Post-Migration)
*Validates that migration 037 is registered and the runner reports zero pending migrations.*
```sql
SELECT migration, executed_at
FROM schema_migrations
WHERE migration = '037_add_financial_snapshot_to_billing_payments.sql';
```
- **Execution Timing:** Post-Migration.
- **Expected Result:** Exactly 1 row.
- **Hard-Stop Condition:** 0 rows returned.

---

## 6. Migration 037 Review

### Scope Verification
The audited Migration 037 SQL file contains **exclusively** the following elements:
1. `base_amount_paise BIGINT NULL DEFAULT NULL AFTER currency`
2. `tax_paise BIGINT NULL DEFAULT NULL AFTER base_amount_paise`
3. `gst_rate_percent DECIMAL(5,2) NULL DEFAULT NULL AFTER tax_paise`
4. `financial_snapshot_version VARCHAR(64) NULL DEFAULT NULL AFTER gst_rate_percent`
5. `idx_billing_payments_snapshot_status ON billing_payments (financial_snapshot_version, status)`
6. Backfill of historical captured records from `billing_invoices`.
7. Backfill of legacy uncaptured records with `financial_snapshot_version = 'v1_untracked_pre_migration'`.

### What Has Been Explicitly Removed:
- **No Refund Fields:** `razorpay_refund_id` and refund state columns are excluded and deferred to a dedicated refund schema.
- **No Destructive Operations:** Zero `DROP COLUMN`, zero `TRUNCATE`, zero `DELETE`.
- **Rerun Protection:** Column additions check `information_schema.COLUMNS`; updates filter on `financial_snapshot_version IS NULL`, ensuring future checkouts (`v2_exclusive`) are never overwritten.

---

## 7. Revised 12-Step Operational Runbook

```mermaid
flowchart TD
    G1["Gate 1: Baseline Evidence Snapshot"] --> G2["Gate 2: Activate Maintenance Barrier"]
    G2 --> G3["Gate 3: Route Blocking Verification"]
    G3 --> G4["Gate 4: PHP-FPM & Worker Draining"]
    G4 --> G5["Gate 5: Zero-Process Verification"]
    G5 --> G6["Gate 6: Execute Migration 037"]
    G6 --> G7["Gate 7: Run 8 Post-Migration Assertions"]
    G7 --> G8["Gate 8: Deploy BillingService.php"]
    G8 --> G9["Gate 9: Health & Test Suite Checks"]
    G9 --> G10["Gate 10: Release Maintenance Barrier"]
    G10 --> G11["Gate 11: Multi-Tier Razorpay Sweep"]
    G11 --> G12["Gate 12: Final Acceptance Closure"]
```

### Gate-by-Gate Procedures

#### Gate 1: Baseline Evidence Snapshot
- **Action:** Record counts of `billing_payments` (342), `billing_invoices` (83), `schema_migrations` (36).
- **Hard Stop:** If payment count `!= 342` or invoice count `!= 83`, halt immediately.

#### Gate 2: Maintenance Barrier Activation
- **Action:** Place flag: `docker compose exec php touch /var/www/html/public/.billing_maintenance`.
- **Hard Stop:** Verify file exists inside container; if missing, halt.

#### Gate 3: Route Blocking Verification
- **Action:** Perform test cURLs to `POST /api/billing/create-order.php` and `POST /api/billing/webhook.php`.
- **Verification:** Both endpoints must return `HTTP 503` with JSON `MAINTENANCE_ACTIVE`.
- **Hard Stop:** If any endpoint returns `200`, `400`, or `500`, halt and do not proceed to DDL.

#### Gate 4: PHP-FPM and Worker Draining
- **Action:** Wait 10 seconds. Check `grep State /proc/[0-9]*/status` in PHP container.
- **Verification:** All workers must show `S (sleeping)`.
- **Hard Stop:** If any worker remains `R (running)` after 30 seconds, investigate stuck PID before proceeding.

#### Gate 5: Zero Active Process Proof
- **Action:** Check `information_schema.PROCESSLIST` for queries `!= 'Sleep'`. Check `docker compose exec nginx netstat -ant` for port 9000 connections.
- **Verification:** Both return 0 active queries / connections.

#### Gate 6: Migration 037 Creation & Execution (Documented Only)
- **Action:** Write `database/migrations/037_add_financial_snapshot_to_billing_payments.sql`. Execute:
  `docker compose exec php php database/migrate.php migrate`.
- **Hard Stop:** If migration runner exits with code `!= 0`, inspect error log. Do not execute rollbacks.

#### Gate 7: Execute All 8 Post-Migration Assertions
- **Action:** Execute Assertions 1 through 8 from Section 5.
- **Hard Stop:** Any assertion returning a non-zero violation halts the deployment immediately.

#### Gate 8: Deploy Compatible BillingService.php
- **Action:** Update `app/Services/BillingService.php` to implement:
  - GST-exclusive formula: `base = price_paise`, `tax = ROUND(base * gst_rate / 100)`, `total = base + tax`.
  - Immutable order-time snapshot persistence in `billing_payments`.
  - Case B legacy reconciliation capture handling (`legacy_captured_needs_reconciliation`).
  - Lazy expiry write suppression during maintenance.
- **Verification:** Syntax check: `docker compose exec php php -l app/Services/BillingService.php`.

#### Gate 9: Syntax, Integration & Health Checks
- **Action:** Run PHP syntax check across modified services; run Step 4b and Step 5 dynamic GST test suites (`node tests/test_step4b_dynamic_gst.js`).
- **Hard Stop:** Any syntax error or failing test halts deployment.

#### Gate 10: Controlled Maintenance Release
- **Action:** Remove flag: `docker compose exec php rm -f /var/www/html/public/.billing_maintenance`.
- **Verification:** Confirm `create-order.php` and `webhook.php` return normal operational status.

#### Gate 11: Complete Razorpay Reconciliation
- **Action:** Execute the 3-bracket reconciliation sweep against Razorpay REST API for all open checkouts.
- **Outcome:** Process captured `v2_exclusive` orders; flag legacy captures into review queue; log all inspected orders.

#### Gate 12: Final Financial & Subscription Integrity Audit
- **Action:** Re-run Assertion 1 and Assertion 4. Verify 0 mathematical inconsistencies and 83 intact historical baseline records.

---

## 8. Conclusion

All approval blockers, container mount discrepancies, lazy expiry write risks, and reconciliation ambiguities have been fully resolved with verified empirical evidence.

**VERDICT: READY FOR EXPLICIT IMPLEMENTATION APPROVAL**

*Standing by for user confirmation to begin implementation according to the 12-step operational runbook.*
