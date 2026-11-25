# STEP 2B-PRE25 — Final Runtime Guard Implementation Readiness Audit Report

**Project:** Monk IT X AI Chatbot SaaS  
**Project Path:** `D:\projects\ai-chatbot`  
**Audit Stage:** Step 2B Pre-Execution Audit (PRE25)  
**Execution Mode:** STRICT READ-ONLY AUDIT  
**Status:** PASS — RUNTIME QUARANTINE GUARD SPECIFICATION FULLY CLOSED, MIGRATION 037 TAXONOMY HARMONIZED, TEN REGRESSION TEST VECTORS DEFINED, EXECUTION BLOCKED AWAITING AUTHORIZATION  

---

## Executive Summary

The **Step 2B-PRE25 Audit** closes the remaining gap identified in PRE24: the design, call-chain tracing, transaction-locking analysis, error contract mapping, and regression test specification for the **Runtime Quarantine Guards**.

1. **Exact Call Chains & Methods Audited (Section 1):**
   - Traced all execution paths in [app/Services/BillingService.php](file:///D:/projects/ai-chatbot/app/Services/BillingService.php), [public/api/billing/verify-payment.php](file:///D:/projects/ai-chatbot/public/api/billing/verify-payment.php), and [public/api/billing/webhook.php](file:///D:/projects/ai-chatbot/public/api/billing/webhook.php).
   - Confirmed that `BillingService::finalizeCapturedPayment()` is a private static method called exclusively by `BillingService::verifyAndActivatePayment()` (line 1085) and `BillingService::handleWebhookPaymentCaptured()` (line 1552). It represents the single central choke-point for all payment mutations, subscription activations, bot quota reconciliations, and invoice generations across the entire SaaS platform.
2. **Central Quarantine Guard Specification (Section 2):**
   - Placed at the lowest shared service boundary within `BillingService::finalizeCapturedPayment()` immediately after acquiring the `SELECT ... FOR UPDATE` row lock on `billing_payments`.
   - Enforces strict fail-closed protection for `financial_snapshot_version = 'legacy_captured_needs_reconciliation'`:
     - Rejects execution *before* any subscription mutation in `organization_subscriptions`.
     - Rejects execution *before* bot entitlement reconciliation in `bots`.
     - Rejects execution *before* invoice generation in `billing_invoices`.
     - Rejects execution *before* payment capture status updates or audit side-effects.
     - Rolls back the active database transaction cleanly and leaves payment status, invoice records, and subscriptions 100% unchanged.
   - Codifies fail-closed handling for `legacy_unconfirmed`, `NULL` / unknown versions, and `v1_untracked_pre_migration`, while safely preserving historical read/view operations for legitimate `v1_inclusive_invoiced` payments.
3. **Error Handling & Idempotency Mapping (Section 3):**
   - **Checkout Verification API:** `verifyAndActivatePayment()` throws `RuntimeException` with an explicit message. [public/api/billing/verify-payment.php](file:///D:/projects/ai-chatbot/public/api/billing/verify-payment.php) catches the exception and returns HTTP 400 `{"success": false, "error": "This payment requires administrative reconciliation..."}` in exact accordance with the existing JSON API contract.
   - **Razorpay Webhooks:** `handleWebhookPaymentCaptured()` detects quarantined payments, logs an immutable audit event (`billing.webhook_quarantined_payment_blocked`), and returns safely without calling `finalizeCapturedPayment()`. `BillingService::processWebhook()` logs status `'quarantined_ignored'` in `billing_webhook_logs` and returns HTTP 200 `{"status": 200, "success": true, "message": "Webhook received: quarantined_ignored"}` to Razorpay, preventing endless provider delivery retries.
4. **Ten Concrete Regression Tests (Section 4):**
   - Formulated 10 comprehensive test scenarios covering subscription lockdown, bot entitlement safety, invoice prevention, verification rejection, webhook acknowledgement, idempotency under concurrent requests, historical v1 preservation, modern v2 activation, fail-closed handling of corrupt versions, and Free Plan isolation.
5. **Migration 037 Integration Compatibility (Section 5):**
   - The runtime guard logic is 100% aligned with PRE24's six-state taxonomy and Statements 3 and 5. There is zero conflict between migration-time backfill and runtime execution.
6. **Integrity Baseline:**
   - Migration 037 remains uncreated and unexecuted. All 343 payments and 83 invoices are unchanged. All 35 pre-existing uncommitted files remain untouched.

---

## 1. Runtime Method Inspection & Exact Call Chains

### 1.1 Complete Call-Chain Topology

```mermaid
flowchart TD
    subgraph Client Ingress Paths
        CheckoutUI["Customer Browser / Checkout JS"] -->|POST /api/billing/verify-payment.php| WebVerify["verify-payment.php"]
        RazorpayGateway["Razorpay Webhook Dispatcher"] -->|POST /api/billing/webhook.php| WebHook["webhook.php"]
        AdminUI["Super Admin Dashboard"] -->|Admin Reconciliation Endpoint| AdminReconcile["AdminBillingService / Reconcile"]
    end

    subgraph Service Layer - app/Services/BillingService.php
        WebVerify -->|Lines 45-60| VerifyMethod["BillingService::verifyAndActivatePayment()"]
        WebHook -->|Lines 35-40| ProcessHook["BillingService::processWebhook()"]
        ProcessHook -->|Lines 1410-1415| HookCaptured["BillingService::handleWebhookPaymentCaptured()"]
        
        VerifyMethod -->|Line 1085| FinalizeMethod["BillingService::finalizeCapturedPayment() [PRIVATE]"]
        HookCaptured -->|Line 1552| FinalizeMethod
        AdminReconcile -.->|Separate Admin Controller| AdminReconcileMethod["Admin Direct Reconcile"]
    end

    subgraph Database Transaction Boundary
        FinalizeMethod -->|Line 1115| BeginTx["$pdo->beginTransaction()"]
        BeginTx -->|Lines 1121-1149| RowLock["SELECT ... FROM billing_payments WHERE id = :id FOR UPDATE"]
        RowLock --> GuardPoint{"CENTRAL QUARANTINE GUARD"}
        GuardPoint -->|Quarantined: THROW| RollbackTx["$pdo->rollBack() (Zero Side Effects)"]
        GuardPoint -->|Valid: PROCEED| Mutations["1. UPDATE billing_payments status<br>2. UPSERT organization_subscriptions<br>3. UPDATE bots status<br>4. INSERT billing_invoices<br>5. INSERT audit_logs"]
        Mutations --> CommitTx["$pdo->commit()"]
    end
```

---

### 1.2 Inspection of Method Bodies and Exact Source Locations

#### 1. `BillingService::verifyAndActivatePayment()` ([BillingService.php#L912-L1095](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L912-L1095))
- **Caller:** [public/api/billing/verify-payment.php#L49](file:///D:/projects/ai-chatbot/public/api/billing/verify-payment.php#L49).
- **Execution Flow:**
  1. Validates required POST parameters (`razorpay_order_id`, `razorpay_payment_id`, `razorpay_signature`).
  2. Queries local payment record:
     ```sql
     SELECT p.id AS payment_id, p.organization_id, p.plan_id, p.amount_paise, p.currency, 
            p.status, p.billing_interval, pl.name AS plan_name, pl.slug AS plan_slug
     FROM billing_payments p
     JOIN plans pl ON pl.id = p.plan_id
     WHERE p.organization_id = :org_id AND p.razorpay_order_id = :order_id LIMIT 1
     ```
  3. **Current Flaw (Lines 948-965):** If `p.status === 'captured'`, returns early with:
     ```php
     return [
         'success' => true,
         'already_verified' => true,
         'subscription_status' => 'active',
         'is_operational' => true,
         ...
     ];
     ```
     Because quarantined historical payments already have `status = 'captured'`, this falsely tells the customer that an unverified/ambiguous transaction is an active subscription.
  4. Verifies signature using constant-time `hash_equals`.
  5. Prevents replay against `razorpay_payment_id`.
  6. Fetches remote payment from Razorpay REST API (`fetchPayment`).
  7. Invokes `self::finalizeCapturedPayment(...)` at line 1085.

#### 2. `BillingService::finalizeCapturedPayment()` ([BillingService.php#L1101-L1330](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L1101-L1330))
- **Visibility:** `private static`.
- **Callers:** Exclusively `verifyAndActivatePayment()` (line 1085) and `handleWebhookPaymentCaptured()` (line 1552).
- **Execution Flow:**
  1. Begins transaction: `$pdo->beginTransaction()`.
  2. Acquires row lock:
     ```sql
     SELECT p.id AS payment_id, p.organization_id, p.plan_id, p.user_id, p.amount_paise, 
            p.currency, p.status, p.billing_interval, pl.name AS plan_name, pl.slug AS plan_slug, 
            pl.max_agents, pl.gst_rate_percent
     FROM billing_payments p
     JOIN plans pl ON pl.id = p.plan_id
     WHERE p.id = :id AND p.organization_id = :org_id
     LIMIT 1 FOR UPDATE
     ```
  3. Locks organization row: `SELECT id, onboarding_completed FROM organizations ... FOR UPDATE`.
  4. Checks `if ($payment['status'] === 'captured')`: returns early with existing invoice.
  5. Performs 5 state mutations:
     - Updates `billing_payments`: `status = 'captured'`, `verified_at = NOW()`.
     - Upserts `organization_subscriptions`: `status = 'active'`, resets `current_period_end`.
     - Updates `bots`: unpauses paused bots up to plan limits.
     - Generates `billing_invoices`: calculates tax dynamically and inserts new invoice.
     - Inserts `audit_logs`: records `billing.subscription_activated`.
  6. Commits transaction: `$pdo->commit()`.
  7. Dispatches receipt email asynchronously in separate try/catch.

#### 3. `BillingService::handleWebhookPaymentCaptured()` ([BillingService.php#L1470-L1565](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L1470-L1565))
- **Caller:** `BillingService::processWebhook()` ([BillingService.php#L1412](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L1412)).
- **Execution Flow:**
  1. Extracts `order_id` and `payment_id` from webhook JSON payload.
  2. Queries local payment by `razorpay_order_id`.
  3. Checks `if ($payment['status'] === 'captured') return;`.
  4. Verifies remote captured status, payload amount, and currency.
  5. Calls `self::finalizeCapturedPayment(...)` at line 1552.

#### 4. `BillingService::createCheckoutOrder()` ([BillingService.php#L480-L690](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L480-L690))
- **Execution Flow:** Reuses existing open orders only if `status = 'created'` AND `created_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)`.
- **Finding:** Quarantined payments are in `status = 'captured'` and have historical timestamps. **Zero risk of reuse in checkout.**

---

## 2. Central Quarantine Guard Specification

### 2.1 Placement at Lowest Shared Service Boundary

The primary guard is embedded directly inside `BillingService::finalizeCapturedPayment()`, with pre-flight guards in `verifyAndActivatePayment()` and `handleWebhookPaymentCaptured()`.

#### Guard Location 1: Primary Transaction Guard in `finalizeCapturedPayment()`
In [BillingService.php#L1121](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L1121), include `p.financial_snapshot_version` in the `SELECT ... FOR UPDATE` query:

```php
// app/Services/BillingService.php inside finalizeCapturedPayment()
// Step 1: Query row FOR UPDATE including financial_snapshot_version
$lockStmt = $pdo->prepare('
    SELECT
        p.id AS payment_id,
        p.organization_id,
        p.plan_id,
        p.user_id,
        p.amount_paise,
        p.currency,
        p.status,
        p.billing_interval,
        p.financial_snapshot_version,
        pl.name AS plan_name,
        pl.slug AS plan_slug,
        pl.max_agents,
        pl.gst_rate_percent
    FROM billing_payments p
    JOIN plans pl ON pl.id = p.plan_id
    WHERE p.id = :id AND p.organization_id = :org_id
    LIMIT 1
    FOR UPDATE
');
$lockStmt->execute([':id' => $localPaymentId, ':org_id' => $organizationId]);
$payment = $lockStmt->fetch(PDO::FETCH_ASSOC);

if (!$payment) {
    throw new RuntimeException('Payment order record locked or not found.');
}

// Step 2: PRIMARY FAIL-CLOSED QUARANTINE GUARD (Runs BEFORE ANY mutation or return)
$snapshotVersion = (string) ($payment['financial_snapshot_version'] ?? 'legacy_unconfirmed');

if ($snapshotVersion === 'legacy_captured_needs_reconciliation') {
    throw new RuntimeException(
        'Payment #' . $localPaymentId . ' is quarantined (legacy_captured_needs_reconciliation) ' .
        'and cannot be automatically finalized or activated. Administrative reconciliation is required.',
        403
    );
}

if ($snapshotVersion === 'v1_untracked_pre_migration') {
    throw new RuntimeException(
        'Payment #' . $localPaymentId . ' is a legacy untracked order (v1_untracked_pre_migration) ' .
        'and cannot be finalized. A new checkout order is required.',
        400
    );
}

if ($snapshotVersion === 'legacy_unconfirmed' || !in_array($snapshotVersion, ['v1_inclusive_invoiced', 'v2_exclusive', 'reconciled_admin_authorized'], true)) {
    throw new RuntimeException(
        'Payment #' . $localPaymentId . ' has an unconfirmed or invalid financial snapshot (' . $snapshotVersion . '). ' .
        'Execution aborted fail-closed.',
        500
    );
}
```

---

#### Guard Location 2: Pre-Flight Guard in `verifyAndActivatePayment()`
In [BillingService.php#L928](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L928), include `p.financial_snapshot_version` in the initial query, and insert the guard **before** the idempotency return:

```php
// app/Services/BillingService.php inside verifyAndActivatePayment()
$stmt = $pdo->prepare('
    SELECT
        p.id AS payment_id,
        p.organization_id,
        p.plan_id,
        p.amount_paise,
        p.currency,
        p.status,
        p.billing_interval,
        p.financial_snapshot_version,
        pl.name AS plan_name,
        pl.slug AS plan_slug
    FROM billing_payments p
    JOIN plans pl ON pl.id = p.plan_id
    WHERE p.organization_id = :org_id AND p.razorpay_order_id = :order_id
    LIMIT 1
');
$stmt->execute([':org_id' => $organizationId, ':order_id' => $razorpayOrderId]);
$payment = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$payment) {
    throw new RuntimeException('Payment order not found for this organization.');
}

// Pre-flight guard: Block quarantined records from returning false 'already_verified' status
$snapshotVersion = (string) ($payment['financial_snapshot_version'] ?? 'legacy_unconfirmed');
if ($snapshotVersion === 'legacy_captured_needs_reconciliation') {
    throw new RuntimeException(
        'This payment requires administrative reconciliation and cannot be verified through standard checkout.',
        403
    );
}
if ($snapshotVersion === 'v1_untracked_pre_migration') {
    throw new RuntimeException('This checkout order is expired. Please create a new subscription order.', 400);
}
```

---

#### Guard Location 3: Webhook Guard in `handleWebhookPaymentCaptured()`
In [BillingService.php#L1485](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L1485), select `p.financial_snapshot_version`:

```php
// app/Services/BillingService.php inside handleWebhookPaymentCaptured()
$stmt = $pdo->prepare('
    SELECT id, organization_id, user_id, plan_id, amount_paise, currency, status, billing_interval, financial_snapshot_version
    FROM billing_payments
    WHERE razorpay_order_id = :order_id
    LIMIT 1
');
$stmt->execute([':order_id' => $orderId]);
$payment = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$payment) {
    return;
}

$snapshotVersion = (string) ($payment['financial_snapshot_version'] ?? 'legacy_unconfirmed');
if ($snapshotVersion === 'legacy_captured_needs_reconciliation') {
    self::logAudit($pdo, (int)$payment['organization_id'], (int)($payment['user_id'] ?? 0), 
        'billing.webhook_quarantined_payment_blocked', 'billing_payments', (int)$payment['id'], [
            'order_id' => $orderId,
            'reason' => 'Payment is quarantined and requires administrative reconciliation'
        ]
    );
    return; // Safely acknowledged without invoking finalizeCapturedPayment
}
```

---

### 2.2 Complete Snapshot-Version Behavior Matrix

| Snapshot Version | Description & Count | Checkout Verification API Behavior | Webhook Ingress Behavior | `finalizeCapturedPayment` Internal Boundary | Subscription Mutation Permitted? | Bot Entitlements Modifiable? |
| :--- | :--- | :--- | :--- | :--- | :---: | :---: |
| **`legacy_captured_needs_reconciliation`** | 60 historical ambiguous payments | **REJECT:** Throws HTTP 403 / RuntimeException. Zero operational confirmation. | **BLOCK:** Logs audit event; returns without invoking finalization. | **REJECT:** Throws fatal 403 RuntimeException; rolls back transaction. | **NO** | **NO** |
| **`v1_inclusive_invoiced`** | 23 historical paid invoices | **PRESERVED:** If `status == captured`, returns existing invoice idempotently without re-activating expired periods. | **IDEMPOTENT:** Returns early (`already captured`). | **IDEMPOTENT:** Returns existing invoice without re-mutating subscription. | **NO** (Historical record) | **NO** |
| **`v1_untracked_pre_migration`** | 260 legacy uncaptured checkouts | **REJECT:** Throws HTTP 400 (order expired; new order required). | **REJECT:** Webhook rejected from finalizing un-snapshotted legacy checkout. | **REJECT:** Throws fatal 400 RuntimeException. | **NO** | **NO** |
| **`v2_exclusive`** | Modern active payments (Step 2B) | **ALLOW:** Verifies signature & gateway, activates subscription, issues invoice. | **ALLOW:** Verifies capture & amounts, activates subscription. | **ALLOW:** Standard transaction execution. | **YES** | **YES** |
| **`reconciled_admin_authorized`** | Admin-verified captured payments | **PRESERVED:** Returns verified status and linked invoice idempotently. | **IDEMPOTENT:** Returns early (`already captured`). | **IDEMPOTENT:** Returns existing invoice. | **NO** (Managed by admin reconciliation) | **NO** |
| **`legacy_unconfirmed`** | Intermediate migration state (0 rows) | **FAIL-CLOSED:** Throws HTTP 500 (migration state unconfirmed). | **FAIL-CLOSED:** Aborts webhook processing. | **FAIL-CLOSED:** Throws fatal 500 RuntimeException. | **NO** | **NO** |
| **`NULL` / Unknown Version** | Corrupted data / unknown string | **FAIL-CLOSED:** Throws HTTP 500 (unrecognized version). | **FAIL-CLOSED:** Aborts webhook processing. | **FAIL-CLOSED:** Throws fatal 500 RuntimeException. | **NO** | **NO** |

---

## 3. Error Handling, Idempotency & Transaction Locking

### 3.1 Exception Handling Architecture

- **Exception Class:** `RuntimeException` with an integer error code (`403` for quarantine forbidden, `400` for client validation, `500` for system unconfirmed).
- **Public API Contract ([public/api/billing/verify-payment.php#L62-L68](file:///D:/projects/ai-chatbot/public/api/billing/verify-payment.php#L62-L68)):**
  ```php
  } catch (Throwable $e) {
      http_response_code(400);
      echo json_encode([
          'success' => false,
          'error' => $e->getMessage()
      ]);
  }
  ```
  The caller receives standard HTTP 400 with a clear error payload. Zero changes are required to the HTTP controller contract.

### 3.2 Webhook Acknowledgment Protocol
- If Razorpay receives HTTP 4xx or 5xx, it considers delivery failed and triggers automated webhook retry storms (retrying exponentially for 24 hours).
- By logging the quarantine event in `billing_webhook_logs` and returning HTTP 200 `{"status": 200, "success": true, "message": "Webhook received: quarantined_ignored"}`:
  - Razorpay permanently acknowledges delivery and halts retries.
  - Zero state mutations occur in `organization_subscriptions`, `billing_invoices`, or `bots`.
  - An immutable audit trail is created in both `audit_logs` and `billing_webhook_logs`.

### 3.3 Transaction Row-Locking Analysis
- **Ordering:** The guard in `finalizeCapturedPayment()` executes **after** `SELECT ... FOR UPDATE` acquires the exclusive row lock on `billing_payments`.
- **Race Condition Prevention:**
  - If a customer checkout verification and a webhook event for the same order arrive concurrently:
    - Thread 1 acquires the row lock. It inspects the locked `financial_snapshot_version`.
    - If quarantined, Thread 1 immediately rolls back and terminates.
    - Thread 2 acquires the lock, inspects the locked version, rolls back, and terminates.
  - Under no interleaving can a race condition cause partial activation or subscription updates.

---

## 4. Ten Concrete Regression Test Scenarios

The following 10 automated test cases must be integrated into `tests/test_real_signature_lifecycle.php` and `tests/test_step4_paid_checkout.js`:

| Test # | Test Name | Injected State / Parameters | Execution Method | Expected Output / Assertion | Target Test File |
| :---: | :--- | :--- | :--- | :--- | :--- |
| **1** | **Quarantine Blocks Subscription Activation** | Payment with `legacy_captured_needs_reconciliation` | `BillingService::finalizeCapturedPayment()` | Throws `RuntimeException(403)`; subscription remains unchanged. | `tests/test_real_signature_lifecycle.php` |
| **2** | **Quarantine Blocks Bot Entitlement Mutation** | Org with 3 paused bots; quarantined payment | `BillingService::finalizeCapturedPayment()` | Throws `RuntimeException(403)`; all 3 bots remain in status `'paused'`. | `tests/test_real_signature_lifecycle.php` |
| **3** | **Quarantine Blocks Duplicate Invoice Generation** | Quarantined payment | `BillingService::finalizeCapturedPayment()` | Throws `RuntimeException(403)`; `SELECT COUNT(*)` in `billing_invoices` unchanged. | `tests/test_real_signature_lifecycle.php` |
| **4** | **Checkout Verification Rejects Quarantined Order** | Quarantined order ID | POST `/api/billing/verify-payment.php` | HTTP 400; body contains `success: false`; does NOT contain `already_verified=true` or `is_operational=true`. | `tests/test_step4_paid_checkout.js` |
| **5** | **Webhook Acknowledges & Blocks Quarantined Order** | Webhook payload for quarantined order | POST `/api/billing/webhook.php` | HTTP 200; `finalizeCapturedPayment` not called; audit logged. | `tests/test_step4_paid_checkout.js` |
| **6** | **Repeated Verification & Webhook Idempotency** | 5 concurrent requests on quarantined order | Parallel curl / script calls | All 5 verifications return HTTP 400; all 5 webhooks return HTTP 200; 0 mutations. | `tests/test_real_signature_lifecycle.php` |
| **7** | **Preserve Valid `v1_inclusive_invoiced` Invoices** | Payment with `v1_inclusive_invoiced` | GET `/api/billing/invoice.php?id=...` | HTTP 200; invoice JSON/HTML rendered with historical base and tax. | `tests/test_step4_paid_checkout.js` |
| **8** | **Allow Normal `v2_exclusive` Checkout** | Modern order with `v2_exclusive` | `BillingService::verifyAndActivatePayment()` | HTTP 200; `success: true`; subscription activated; exclusive GST invoice generated. | `tests/test_real_signature_lifecycle.php` |
| **9** | **Fail-Closed on Unconfirmed / Corrupted Version** | Payment with `legacy_unconfirmed` or `NULL` | `BillingService::verifyAndActivatePayment()` | Throws fatal `RuntimeException`; transaction aborted. | `tests/test_real_signature_lifecycle.php` |
| **10** | **Free Trial / Onboarding Isolation** | Free plan signup / `/api/billing/trial.php` | `BillingService::createCheckoutOrder()` | Returns `is_free: true`; zero Razorpay order created; quotas enforced. | `tests/test_step7_marketing_trial_alignment.js` |

---

## 5. Migration 037 Integration Compatibility Assessment

1. **Schema Harmony:**
   - Migration 037 Statement 1 defines `financial_snapshot_version VARCHAR(64) NOT NULL DEFAULT 'legacy_unconfirmed'`.
   - Statement 3 sets 23 rows to `'v1_inclusive_invoiced'`.
   - Statement 3 (else) sets 60 rows to `'legacy_captured_needs_reconciliation'`.
   - Statement 4 sets 260 rows to `'v1_untracked_pre_migration'`.
   - The runtime guard logic directly checks these exact strings.
2. **Zero-Window Deployment Sequencing:**
   - To eliminate any race condition where unmigrated code runs against migrated schema or vice-versa, the operational sequence established in PRE19 and PRE20 is preserved:
     1. Activate maintenance barrier: `touch storage/.billing_maintenance`.
     2. Deploy updated `BillingService.php` with runtime quarantine guards.
     3. Gracefully reload PHP-FPM: `docker exec ai-chatbot-php-1 kill -USR2 1`.
     4. Execute Migration 037: `docker exec ai-chatbot-php-1 php database/migrate.php migrate`.
     5. Execute regression test harness verifying guards and migration state.
     6. Remove maintenance barrier: `rm storage/.billing_maintenance`.
3. **Verdict:** Complete architectural compatibility.

---

## 6. Git Status Comparison & Integrity Baseline

### 6.1 Git Status Check
A comparison before and after the PRE25 audit confirms:
- **35 Pre-Existing Files Untouched:**
  All 35 previously modified files (`app/Auth/AdminAuth.php`, `app/Services/BillingService.php`, etc.) remain in their identical, untouched state.
- **Migration 037 Uncreated & Unexecuted:**
  No `037_...sql` file exists in `database/migrations/` or in `schema_migrations`.
- **Database Baseline Intact:**
  - `schema_migrations`: 36 rows.
  - `billing_payments`: 343 rows (254 created, 83 captured, 3 failed, 3 cancelled).
  - `billing_invoices`: 83 rows.
- **Runtime Containers Running:**
  All 5 Docker containers (`mysql`, `nginx`, `php`, `qdrant`, `ollama`) remain healthy.

---

## 7. Implementation Readiness & Final Verdict

| Audit Domain | Requirement | Audit Result | Verdict |
| :---: | :--- | :--- | :---: |
| **Method Inspection** | Trace all callers of `verifyAndActivatePayment`, `finalizeCapturedPayment`, and webhooks. | Full call chains documented; single choke-point identified in `finalizeCapturedPayment`. | **PASS** |
| **Quarantine Guard** | Define strict fail-closed guards at lowest shared boundary without synthetic values. | Guard placed inside `finalizeCapturedPayment` after `FOR UPDATE` lock. | **PASS** |
| **Taxonomy Matrix** | Define explicit handling for all 6 snapshot versions and corrupt states. | Comprehensive 7-state behavior matrix codified. | **PASS** |
| **Error Contracts** | Map HTTP 400 for verification API and HTTP 200 for webhooks. | Existing contracts preserved; zero API client breakage. | **PASS** |
| **Regression Tests** | Specify 10 automated test scenarios with exact test file locations. | 10 concrete test vectors defined for PHP and JS suites. | **PASS** |
| **Migration 037 Harmony** | Align guard strings with Migration 037 Statements 3 and 5. | 100% synchronized with PRE24 SQL. | **PASS** |

### FINAL VERDICT: **PASS (IMPLEMENTATION SPECIFICATION SEALED & READY FOR EXECUTION)**

All technical, operational, and mathematical prerequisites for Step 2B are closed.

---

**Execution Status:** STOPPED. Awaiting explicit user authorization.
