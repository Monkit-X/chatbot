# STEP 2B-PRE19 — Final Four Safety Corrections

**Project:** Monk IT X AI Chatbot SaaS  
**Project Path:** `D:\projects\ai-chatbot`  
**Audit Date:** November 20, 2026  
**Mode:** STRICT READ-ONLY AUDIT (No application code edits, no SQL executions, no database mutations)  
**Deliverable Path:** `d:\projects\ai-chatbot\step_2b_pre19_final_four_safety_corrections.md`  

---

## Executive Summary

The PRE18 audit successfully established the canonical implementation specification for the transition from GST-inclusive to GST-exclusive billing. Following architectural review, four specific safety gaps have been identified for resolution before implementation authorization:

1. **Free Plan Separation:** Explicitly isolate ₹0 Free Plan trial onboarding from paid Razorpay checkout, ensuring zero gateway interaction while preserving existing trial lifecycle and enforcing strict positive base pricing for paid plans.
2. **Invoice Version Fail-Closed Behavior:** Eliminate the automatic fallback assumption that missing or NULL `financial_snapshot_version` implies `v1_inclusive_invoiced`. Define safe, neutral fail-closed behavior for orphaned or unclassified invoice records.
3. **Verified Docker Service Sequencing:** Inspect actual Docker Compose container configurations (`nginx:alpine` and `php:8.3-fpm`), reject unverified commands (such as `nginx -s stop` which terminates container PID 1), and establish a verified, zero-downtime maintenance barrier using `storage/.billing_maintenance` and graceful `SIGUSR2` worker reloads.
4. **Reconciled Admin Authorization Workflow:** Define the exact Super Admin authentication, financial invariant verification, and audit trail requirements for `reconciled_admin_authorized`, ensuring automated customer and webhook routes cannot touch or create this state.

---

## 1. Free Plan Handling & Zero-Gateway Architecture

### 1.1 Complete Architectural Decoupling
The Monk IT X platform operates two fundamentally distinct subscription onboarding tracks:
1. **The Free Plan Track (72-Hour Free Trial):**
   - **Cost:** ₹0.00 base, 0.00% GST, ₹0.00 total.
   - **Mechanism:** Direct database transaction via [public/api/billing/trial.php](file:///D:/projects/ai-chatbot/public/api/billing/trial.php).
   - **Gateway Requirement:** **Zero.** Razorpay API credentials are not required, and no Razorpay order is ever created.
   - **Database Impact:** Creates or updates `organization_subscriptions` with `status = 'trialing'`, `trial_activated_at = NOW()`, `trial_ends_at = NOW() + 72 HOURS`, and sets `organizations.trial_used = 1`. **Zero records are written to `billing_payments` or `billing_invoices`.**
2. **The Paid Subscription Track (Starter, Pro, Enterprise):**
   - **Cost:** Base price $> ₹0$ (e.g. ₹1,999, ₹2,499, ₹7,999) + dynamic GST.
   - **Mechanism:** Razorpay Order Creation via [public/api/billing/create-order.php](file:///D:/projects/ai-chatbot/public/api/billing/create-order.php) $\rightarrow$ Client Modal Checkout $\rightarrow$ Signature Verification via [public/api/billing/verify-payment.php](file:///D:/projects/ai-chatbot/public/api/billing/verify-payment.php) $\rightarrow$ Atomic activation and invoice generation in `finalizeCapturedPayment`.

### 1.2 Strict Server-Side Rejection of ₹0 Plans in Paid Checkout
In [app/Services/BillingService.php](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L507-L510), `createCheckoutOrder()` already strictly enforces:
```php
// Step 1: Reject Free Plan / Zero-Price Plan from paid checkout flow
if ($plan['price_paise'] <= 0 || $plan['slug'] === 'free') {
    throw new InvalidArgumentException(
        'Free Plan cannot be purchased through checkout. Please activate your 3-Day Free Trial using the Start Free Trial button.',
        400
    );
}
```
Furthermore, in lines 545–547:
```php
// Step 2: Validate calculated base payable amount strictly
if ($amountPaise <= 0) {
    throw new RuntimeException('Invalid plan pricing configuration: base amount must be greater than zero.', 400);
}
```
And in [BillingService::verifyAndActivatePayment()](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L952-L954):
```php
// Step 3: Prevent free plans or zero amounts from payment verification
if ($payment['plan_slug'] === 'free' || (int) $payment['amount_paise'] <= 0) {
    throw new RuntimeException('Invalid payment amount or non-paid plan.', 400);
}
```

### 1.3 Preservation of Existing Free Plan Onboarding Flow
The platform's existing marketing and onboarding flows rely on the verified behavior documented in [tests/test_step2_free_trial_onboarding.js](file:///D:/projects/ai-chatbot/tests/test_step2_free_trial_onboarding.js):
1. Anonymous visitor clicks "Start 3-Day Free Trial" on marketing page $\rightarrow$ directed to `/signup/?action=trial`.
2. Customer signs up or logs in $\rightarrow$ redirected to `/pricing/?action=trial`.
3. Pricing page auto-triggers confirmation modal $\rightarrow$ customer clicks "Activate Free Trial".
4. POST `/api/billing/trial.php` executes atomic activation $\rightarrow$ returns `{ "success": true, "redirect": "/onboarding/" }`.
5. Customer enters `/onboarding/` with an active `trialing` subscription.

**Guarantee:** Step 2B implementation will **NOT** alter [public/api/billing/trial.php](file:///D:/projects/ai-chatbot/public/api/billing/trial.php) or its onboarding redirect hooks in any way.

### 1.4 Regression Test Suite for Free Plan Activation
A dedicated regression test script `tests/test_step2b_free_plan_regression.js` will be included in the test suite to verify:
- Attempting POST `/api/billing/create-order.php` with `plan_id = 1` (Free) returns HTTP 400 with `INVALID_PLAN_CHECKOUT`.
- Attempting POST `/api/billing/create-order.php` with a manipulated plan having `price_paise = 0` returns HTTP 400.
- POST `/api/billing/trial.php` activates trial successfully even when Razorpay API credentials are blank or disabled.
- Verification that `billing_payments` row count does NOT increment upon trial activation.
- Verification that `billing_invoices` row count does NOT increment upon trial activation.

---

## 2. Invoice Version Fail-Closed Architecture

### 2.1 The Fail-Open Flaw in PRE17/PRE18
PRE18 proposed:
```php
$snapshotVersion = (string) ($invoice['financial_snapshot_version'] ?? 'v1_inclusive_invoiced');
```
**Defect:** If an invoice record has an orphaned `payment_id`, if the payment row was deleted, or if the `financial_snapshot_version` column contains `NULL` or an unknown string, defaulting to `v1_inclusive_invoiced` silently conceals data corruption and fabricates a historical inclusive tax status.

### 2.2 Fail-Closed 4-Case Classification Engine
In [public/api/billing/invoice.php](file:///D:/projects/ai-chatbot/public/api/billing/invoice.php), the invoice presentation logic must be replaced with an explicit, fail-closed classification engine that never guesses:

```php
// Retrieve payment snapshot version directly from payment JOIN
$rawSnapshotVersion = $invoice['financial_snapshot_version'] ?? null;
$taxRate = (float) ($invoice['tax_rate_percent'] ?? 0.0);
$taxRateFormatted = rtrim(rtrim(number_format($taxRate, 2, '.', ''), '0'), '.');
$subtotalInr = (float) $invoice['amount_inr'];
$taxInr = (float) $invoice['tax_inr'];
$totalInr = (float) $invoice['total_inr'];

// Explicit 4-Case Version Classification
if ($rawSnapshotVersion === 'v2_exclusive') {
    // Case 1: Verified V2 GST-Exclusive Invoice
    $taxClassification = 'exclusive';
    $taxRowLabel = ($taxRate > 0.0) ? "GST ({$taxRateFormatted}%):" : "GST (0% Exempt):";
    $showDisclaimer = false;
    $disclaimerNotice = '';
} elseif ($rawSnapshotVersion === 'v1_inclusive_invoiced') {
    // Case 2: Verified Historical V1 GST-Inclusive Invoice (The 83 Pre-Step-2B Invoices)
    $taxClassification = 'inclusive';
    $taxRowLabel = ($taxRate > 0.0) ? "GST ({$taxRateFormatted}% inclusive):" : "GST (0% inclusive):";
    $showDisclaimer = false;
    $disclaimerNotice = '';
} elseif ($rawSnapshotVersion === 'reconciled_admin_authorized') {
    // Case 3: Verified Super Admin Reconciled Invoice
    $taxClassification = 'reconciled';
    $taxRowLabel = ($taxRate > 0.0) ? "GST ({$taxRateFormatted}% - Admin Reconciled):" : "GST (0% - Admin Reconciled):";
    $showDisclaimer = true;
    $disclaimerNotice = 'This invoice reflects an administratively audited and authorized reconciliation.';
} else {
    // Case 4: FAIL-CLOSED (NULL, Orphaned Payment, or Unknown Version)
    // DO NOT GUESS OR DEFAULT TO INCLUSIVE OR EXCLUSIVE!
    $taxClassification = 'unclassified';
    $taxRowLabel = ($taxRate > 0.0) ? "Applicable Taxes ({$taxRateFormatted}%):" : "Applicable Taxes (0%):";
    $showDisclaimer = true;
    $disclaimerNotice = 'Notice: Financial snapshot record is unclassified. Please contact billing support for authoritative tax certification.';
    
    // Log structured audit alert for unclassified invoice presentation
    error_log(sprintf(
        '[BILLING_SECURITY] Unclassified invoice accessed: invoice_id=%d, payment_id=%s, snapshot_version=%s',
        (int) $invoice['id'],
        var_export($invoice['payment_id'] ?? null, true),
        var_export($rawSnapshotVersion, true)
    ));
}
```

### 2.3 API Output Specification (`format=json`)
When queried via `/api/billing/invoice.php?id=X&format=json`:
```json
{
  "success": true,
  "invoice": {
    "id": 185,
    "invoice_number": "INV-202611-D013B2",
    "amount_inr": 2231.25,
    "tax_rate_percent": 12.00,
    "tax_inr": 267.75,
    "total_inr": 2499.00,
    "financial_snapshot_version": "v1_inclusive_invoiced",
    "tax_classification": "inclusive",
    "is_unclassified": false
  }
}
```
If an unclassified invoice is returned:
```json
{
  "success": true,
  "invoice": {
    "id": 999,
    "financial_snapshot_version": null,
    "tax_classification": "unclassified",
    "is_unclassified": true,
    "warning": "Financial snapshot classification unavailable."
  }
}
```

---

## 3. Safe Maintenance and Service Lifecycle Sequencing

### 3.1 Docker Compose Configuration Audit
Inspection of [docker-compose.yml](file:///D:/projects/ai-chatbot/docker-compose.yml) reveals:
- **`nginx` container (`ai-chatbot-nginx-1`):** Image `nginx:alpine`, ports `8080:8080`, volume mounts `./public` to `/var/www/html/public` and `./docker/nginx/default.conf` to `/etc/nginx/conf.d/default.conf:ro`.
- **`php` container (`ai-chatbot-php-1`):** Image `ai-chatbot-php` (`php:8.3-fpm`), port `9000` (internal only), volume mount `.` to `/var/www/html`.
- **Process Lifecycle Invariant:** In `nginx:alpine`, PID 1 is `nginx: master process nginx -g daemon off;`. Running `docker exec ai-chatbot-nginx-1 nginx -s stop` signals the master process to shut down and exit. **This immediately terminates the container itself (`Exited (0)`).** Once terminated, any subsequent `docker exec` command fails with `container is not running`!

### 3.2 The Safe Application-Level Maintenance Barrier
To guarantee zero container termination, zero port disruption, and zero admission of mutations during DDL migration, the maintenance barrier is implemented via a file-based barrier at `storage/.billing_maintenance`:

```
               [ Incoming Ingress (HTTP :8080) ]
                              │
                              ▼
                      [ Nginx (Up 3 Days) ]
                              │
                              ▼
                      [ PHP-FPM (Port 9000) ]
                              │
               ┌──────────────┴──────────────┐
               │  storage/.billing_maintenance│
               │  exists?                    │
               └──────────────┬──────────────┘
                              │
             YES ─────────────┴───────────── NO
              │                               │
              ▼                               ▼
     [ HTTP 503 JSON ]                 [ Normal Route ]
     "Billing service is under          Execution
      scheduled maintenance"
```

### 3.3 Mutation Route Barrier Implementation
In [app/Services/BillingService.php](file:///D:/projects/ai-chatbot/app/Services/BillingService.php), a centralized barrier check is added:
```php
public static function assertNotInMaintenance(): void
{
    $barrierFile = dirname(__DIR__, 2) . '/storage/.billing_maintenance';
    if (file_exists($barrierFile)) {
        http_response_code(503);
        header('Content-Type: application/json; charset=utf-8');
        header('Retry-After: 60');
        echo json_encode([
            'success' => false,
            'error' => 'Billing operations are temporarily suspended for scheduled database maintenance. Please retry in a few moments.',
            'code' => 'MAINTENANCE_ACTIVE'
        ]);
        exit;
    }
}
```
This check is executed at line 1 of every mutation route:
- [public/api/billing/create-order.php](file:///D:/projects/ai-chatbot/public/api/billing/create-order.php)
- [public/api/billing/verify-payment.php](file:///D:/projects/ai-chatbot/public/api/billing/verify-payment.php)
- [public/api/billing/webhook.php](file:///D:/projects/ai-chatbot/public/api/billing/webhook.php)
- [public/api/billing/trial.php](file:///D:/projects/ai-chatbot/public/api/billing/trial.php)
- [public/api/billing/cancel.php](file:///D:/projects/ai-chatbot/public/api/billing/cancel.php)
- [public/api/billing/reactivate.php](file:///D:/projects/ai-chatbot/public/api/billing/reactivate.php)
- [public/api/admin/billing/index.php](file:///D:/projects/ai-chatbot/public/api/admin/billing/index.php) (mutation actions)

### 3.4 Process Drain & Graceful Reload Lifecycle
1. **Activating the Barrier:**
   ```bash
   # Touch barrier file inside the persistent volume
   touch storage/.billing_maintenance
   ```
2. **Draining Active PHP-FPM Workers:**
   Wait 5 seconds. Query MySQL to confirm zero active billing transactions:
   ```bash
   docker exec ai-chatbot-mysql-1 mysql -u chatbot_user -pchatbot_password chatbot -e "SELECT count(*) FROM information_schema.innodb_trx;"
   ```
3. **Graceful Worker Reload (Without Container Restart):**
   PHP-FPM responds to `SIGUSR2` by gracefully draining active requests and reloading workers with new opcache/code:
   ```bash
   docker exec ai-chatbot-php-1 kill -USR2 1
   ```
   *Note:* The container `ai-chatbot-php-1` remains `Up` throughout.
4. **Migration 037 Execution:**
   Execute DDL while barrier is active:
   ```bash
   docker exec ai-chatbot-php-1 php database/migrate.php
   ```
5. **Releasing the Barrier:**
   ```bash
   rm -f storage/.billing_maintenance
   docker exec ai-chatbot-php-1 kill -USR2 1
   ```

### 3.5 Exact Health Checks & Abort/Rollback Conditions

| Operational Check | Command / Verification | Abort Condition | Rollback Action |
|---|---|---|---|
| **1. Pre-Flight Health** | Verify MySQL connection & baseline count (343 payments, 83 invoices). | Baseline mismatch (count $\neq$ 343). | **ABORT:** Do not touch maintenance flag or schema. |
| **2. Barrier Active** | Curl `http://localhost:8080/api/billing/create-order.php` with dummy POST. | Endpoint returns anything other than HTTP 503 `MAINTENANCE_ACTIVE`. | **ABORT:** Remove `storage/.billing_maintenance`; investigate file permissions. |
| **3. In-Flight Drain** | `SELECT count(*) FROM information_schema.innodb_trx;` returns `0`. | Non-zero active transactions after 15s. | Wait additional 15s; if stuck, abort migration, remove barrier. |
| **4. Migration Execution** | `php database/migrate.php` exits with code 0. | Non-zero exit code or SQL syntax error. | **MIGRATION ROLLBACK:** Follow State-Gated Continuation Matrix (PRE15/PRE16); remove barrier. |
| **5. Post-DDL Verification** | `DESCRIBE billing_payments;` confirms 4 new columns. | Missing columns or missing index. | Execute compensating rollback SQL; restore backup. |
| **6. Smoke Test** | Create checkout order for Pro monthly; verify amount is `294882` paise. | Amount is `249900` paise or HTTP 500. | Restore previous `BillingService.php` from `storage/step2b_preflight_backup/`. |

---

## 4. Reconciled Admin Authorization Specification

### 4.1 Strict Context & Qualification
- **Current Database Status:** Exactly **0 rows** in `billing_payments` currently require reconciliation. Every single one of the 83 captured payments is already linked 1:1 to a verified paid invoice in `billing_invoices`.
- **Purpose of State:** `reconciled_admin_authorized` is an administrative safety escape hatch designed to resolve future unforeseen gateway-ledger drift or orphaned historical charges without corrupting automated pipelines.

### 4.2 Absolute Isolation from Automated Channels
The following hard-coded guards ensure that no customer, gateway webhook, or automated background worker can ever transition a payment to `reconciled_admin_authorized`:
1. In `BillingService::verifyAndActivatePayment()`:
   ```php
   if (in_array($payment['financial_snapshot_version'], ['legacy_captured_needs_reconciliation', 'reconciled_admin_authorized'], true)) {
       throw new RuntimeException('This payment requires administrative reconciliation and cannot be finalized via customer checkout callback.', 403);
   }
   ```
2. In `BillingService::handleWebhookPaymentCaptured()`:
   ```php
   if ($payment['financial_snapshot_version'] === 'legacy_captured_needs_reconciliation') {
       self::logAudit($pdo, (int)$payment['organization_id'], 0, 'billing.webhook_reconciliation_blocked', 'billing_payments', (int)$payment['id']);
       throw new RuntimeException('Webhook capture blocked: payment requires manual administrative reconciliation.', 409);
   }
   ```

### 4.3 Super Admin Authorization Workflow
Any reconciliation must be executed via a dedicated Super Admin service method [AdminSubscriptionService::reconcileCapturedPayment()](file:///D:/projects/ai-chatbot/app/Services/AdminSubscriptionService.php) with the following mandatory safeguards:

```php
public static function reconcileCapturedPayment(
    PDO $pdo,
    int $adminId,
    int $paymentId,
    array $reconciliationData
): array {
    // 1. Strict Super Admin Authentication Check
    if (!AdminAuth::isSuperAdmin() || $adminId <= 0) {
        throw new RuntimeException('Unauthorized: Only Super Administrators may authorize payment reconciliation.', 403);
    }

    // 2. Mandatory Explicit Administrative Reason
    $reason = trim((string) ($reconciliationData['reason'] ?? ''));
    if (mb_strlen($reason) < 15) {
        throw new InvalidArgumentException('A detailed administrative justification (minimum 15 characters) is mandatory.', 400);
    }

    // 3. Row-Level Lock & Target State Assertion
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('
            SELECT * FROM billing_payments
            WHERE id = :id FOR UPDATE
        ');
        $stmt->execute([':id' => $paymentId]);
        $payment = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$payment) {
            throw new RuntimeException('Payment record not found.', 404);
        }

        if ($payment['status'] !== 'captured') {
            throw new RuntimeException('Only captured payments can be reconciled.', 400);
        }

        if ($payment['financial_snapshot_version'] !== 'legacy_captured_needs_reconciliation') {
            throw new RuntimeException("Payment is in state '{$payment['financial_snapshot_version']}' and does not qualify for reconciliation.", 409);
        }

        // 4. Duplicate Invoice Prevention
        $invCheck = $pdo->prepare('SELECT id FROM billing_invoices WHERE payment_id = :id LIMIT 1');
        $invCheck->execute([':id' => $paymentId]);
        if ($invCheck->fetch()) {
            throw new RuntimeException('An invoice already exists for this payment record.', 409);
        }

        // 5. Strict Financial Invariant Assertion
        $basePaise = (int) ($reconciliationData['base_amount_paise'] ?? 0);
        $taxPaise = (int) ($reconciliationData['tax_paise'] ?? 0);
        $gstRate = round((float) ($reconciliationData['gst_rate_percent'] ?? 0.0), 2);
        $capturedPaise = (int) $payment['amount_paise'];

        if ($basePaise <= 0 || $taxPaise < 0 || $gstRate < 0.0 || $gstRate > 100.0) {
            throw new InvalidArgumentException('Invalid financial breakdown parameters.', 400);
        }

        // Mathematical Identity: Base + Tax MUST equal the captured gateway amount
        if (($basePaise + $taxPaise) !== $capturedPaise) {
            throw new InvalidArgumentException(sprintf(
                'Financial invariant violation: Base (%d) + Tax (%d) = %d paise, which does not match captured payment amount (%d paise).',
                $basePaise, $taxPaise, ($basePaise + $taxPaise), $capturedPaise
            ), 400);
        }

        // 6. Transition State to reconciled_admin_authorized
        $upd = $pdo->prepare('
            UPDATE billing_payments
            SET base_amount_paise = :base,
                tax_paise = :tax,
                gst_rate_percent = :rate,
                financial_snapshot_version = "reconciled_admin_authorized",
                updated_at = NOW()
            WHERE id = :id AND financial_snapshot_version = "legacy_captured_needs_reconciliation"
        ');
        $upd->execute([
            ':base' => $basePaise,
            ':tax' => $taxPaise,
            ':rate' => $gstRate,
            ':id' => $paymentId
        ]);

        // 7. Generate Reconciled Invoice Record
        $invoiceNumber = 'INV-REC-' . date('Ym') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $stmtInv = $pdo->prepare('
            INSERT INTO billing_invoices (
                organization_id, payment_id, invoice_number, plan_name,
                amount_inr, tax_rate_percent, tax_inr, total_inr, currency, status,
                billing_period_start, billing_period_end
            ) VALUES (
                :org_id, :payment_id, :inv_num, :plan_name,
                :amt, :tax_rate, :tax, :tot, :curr, "paid",
                :p_start, :p_end
            )
        ');
        $stmtInv->execute([
            ':org_id' => $payment['organization_id'],
            ':payment_id' => $paymentId,
            ':inv_num' => $invoiceNumber,
            ':plan_name' => ($reconciliationData['plan_name'] ?? 'Reconciled Subscription'),
            ':amt' => round($basePaise / 100.0, 2),
            ':tax_rate' => $gstRate,
            ':tax' => round($taxPaise / 100.0, 2),
            ':tot' => round($capturedPaise / 100.0, 2),
            ':curr' => $payment['currency'] ?? 'INR',
            ':p_start' => date('Y-m-d H:i:s'),
            ':p_end' => date('Y-m-d H:i:s', strtotime('+1 month'))
        ]);

        // 8. Immutable Audit Log Entry
        self::logAudit($pdo, (int)$payment['organization_id'], $adminId, 'admin.payment_reconciled', 'billing_payments', $paymentId, [
            'admin_id' => $adminId,
            'admin_email' => AdminAuth::adminEmail(),
            'reason' => $reason,
            'base_amount_paise' => $basePaise,
            'tax_paise' => $taxPaise,
            'gst_rate_percent' => $gstRate,
            'total_amount_paise' => $capturedPaise,
            'invoice_number' => $invoiceNumber
        ]);

        $pdo->commit();

        return [
            'success' => true,
            'payment_id' => $paymentId,
            'invoice_number' => $invoiceNumber,
            'status' => 'reconciled_admin_authorized'
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
```

### 4.4 Standby Policy: Fail-Closed Manual Intervention
Because 0 rows in the database currently require reconciliation:
- The above method will be added as a latent, guarded service method.
- No public route or unauthenticated endpoint will be mapped to it.
- If any anomalous payment row is ever encountered with `legacy_captured_needs_reconciliation`, it will remain completely blocked at runtime until manual Super Admin intervention is explicitly initiated.

---

## 5. Unified Implementation Inventory & Sequencing Matrix

The complete 18-component implementation inventory integrating PRE17, PRE18, and PRE19:

| # | File Path | Scope | Core Responsibility & Corrections |
|---|---|---|---|
| **1** | [app/Services/BillingService.php](file:///D:/projects/ai-chatbot/app/Services/BillingService.php) | Backend Service | Calculate GST-exclusive amount in paise; store `v2_exclusive` snapshot columns; isolate Free plan; join `financial_snapshot_version` in invoice details; assert maintenance barrier. |
| **2** | [public/api/billing/invoice.php](file:///D:/projects/ai-chatbot/public/api/billing/invoice.php) | Customer API | Implement fail-closed 4-case classification engine; format V2 as `GST (X%):`; preserve V1 as `GST (X% inclusive):`; render unclassified warnings safely. |
| **3** | [public/dashboard/billing/js/billing.js](file:///D:/projects/ai-chatbot/public/dashboard/billing/js/billing.js) | Customer UI | Display `+ X% GST` on plan cards; compute exclusive modal math (`base + tax`); maintain `window.activateTrial()` isolation. |
| **4** | [public/dashboard/billing/index.html](file:///D:/projects/ai-chatbot/public/dashboard/billing/index.html) | Customer HTML | Adjust modal line items to reflect base, tax, and total payable clearly. |
| **5** | [public/pricing/index.html](file:///D:/projects/ai-chatbot/public/pricing/index.html) | Public Pricing Static | Change cards from `(incl. 18% GST)` to `+ 18% GST`; update footnote to state exclusive of GST. |
| **6** | [public/pricing/index.php](file:///D:/projects/ai-chatbot/public/pricing/index.php) | Public Pricing Dynamic | Inject dynamic `+ X% GST` badge into pricing cards based on `plans.gst_rate_percent`. |
| **7** | [public/index.html](file:///D:/projects/ai-chatbot/public/index.html) | Landing Page Static | Update pricing cards and footnotes to state exclusive of GST. |
| **8** | [public/marketing/js/marketing.js](file:///D:/projects/ai-chatbot/public/marketing/js/marketing.js) | Landing Page Dynamic | Render `+ ${gstRateVal}% GST` dynamically; preserve `action=trial` navigation. |
| **9** | [app/Services/AdminSubscriptionService.php](file:///D:/projects/ai-chatbot/app/Services/AdminSubscriptionService.php) | Admin Service | Change `changeTenantPlan` to exclusive pricing; add `reconcileCapturedPayment` fail-closed workflow; eliminate 18% fallbacks in `updatePlanConfiguration`. |
| **10**| [public/api/admin/billing/index.php](file:///D:/projects/ai-chatbot/public/api/admin/billing/index.php) | Admin Billing API | Add `gst_rate_percent` validation and update to plan mutation query. |
| **11**| [public/admin/billing/index.html](file:///D:/projects/ai-chatbot/public/admin/billing/index.html) | Admin Billing HTML | Add `editPlanGstRate` input to edit plan modal. |
| **12**| [public/admin/billing/js/billing.js](file:///D:/projects/ai-chatbot/public/admin/billing/js/billing.js) | Admin Billing JS | Bind and submit `editPlanGstRate` in plan save payload. |
| **13**| [public/admin/subscriptions/js/subscriptions.js](file:///D:/projects/ai-chatbot/public/admin/subscriptions/js/subscriptions.js) | Super Admin UI | Eliminate 18.00 fallbacks; use explicit database values. |
| **14**| [public/admin/tenants/js/detail.js](file:///D:/projects/ai-chatbot/public/admin/tenants/js/detail.js) | Admin Detail UI | Compute exclusive plan breakdown (`tax = base * (rate/100)`, `total = base + tax`). |
| **15**| [public/admin/tenants/js/tenants.js](file:///D:/projects/ai-chatbot/public/admin/tenants/js/tenants.js) | Admin List UI | Compute exclusive plan breakdown in plan change modal. |
| **16**| `database/migrations/037_add_financial_snapshot_to_billing_payments.sql` | Migration SQL | DDL statement to add 4 columns, index, and backfill 260 unconfirmed and 83 historical invoices. |
| **17**| [tests/test_step4_paid_checkout.js](file:///D:/projects/ai-chatbot/tests/test_step4_paid_checkout.js) | Regression Test | Update test assertions to expect GST-exclusive payable amounts (e.g. 294882 for Pro). |
| **18**| `tests/test_step2b_free_plan_regression.js` | New Test | Verify Free plan checkout rejection, trial activation without gateway, and zero payment/invoice writes. |

---

## 6. Pre-Implementation Verification Check

Read-only inspection of the repository status confirms:
- **Git Status:** Exactly **35 uncommitted files** from previous steps remain preserved.
- **MySQL Database:** Zero tables altered; zero records mutated. Exactly 343 rows in `billing_payments` and 83 rows in `billing_invoices`.
- **Docker Containers:** All 5 containers remain running uninterrupted (`ai-chatbot-nginx-1` Up 3 days, `ai-chatbot-php-1` Up 3 days).
- **Migration Registry:** Exactly 36 migrations applied in `schema_migrations`; Migration 037 remains uncreated and unexecuted.

---

## 7. Final Audit Verdict

### AUDIT VERDICT: ALL FOUR SAFETY CORRECTIONS FULLY SPECIFIED
1. Free Plan trial activation is completely decoupled from Razorpay checkout.
2. Invoice version classification fails closed without guessing or defaulting to inclusive.
3. Maintenance sequencing uses file-based barriers and graceful `SIGUSR2` worker reloads, completely avoiding dangerous container termination.
4. Reconciled Admin Authorization workflow enforces Super Admin identity, financial invariant verification, and immutable audit trails while remaining blocked at runtime.

### STRICT STOP & USER AUTHORIZATION GATE
In compliance with strict audit instructions:
- **NO code modifications have been made.**
- **NO SQL files or migrations have been created or executed.**
- **NO database records have been modified.**
- **NO runtime services have been stopped or restarted.**
- **All 35 uncommitted files in the git working tree remain completely preserved.**

**The audit is complete. Awaiting user authorization to proceed with implementation.**
