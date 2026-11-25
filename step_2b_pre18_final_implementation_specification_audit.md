# STEP 2B-PRE18 — Final Implementation Specification & Safety Gap Closure Audit

**Project:** Monk IT X AI Chatbot SaaS  
**Project Path:** `D:\projects\ai-chatbot`  
**Audit Date:** November 19, 2026  
**Mode:** STRICT READ-ONLY AUDIT (No application code edits, no SQL executions, no database mutations)  
**Deliverable Path:** `d:\projects\ai-chatbot\step_2b_pre18_final_implementation_specification_audit.md`  

---

## 1. Executive Summary & Gap Closure Matrix

The PRE17 audit conclusively demonstrated that the live billing platform suffers from a systemic architectural mismatch: plan prices are treated as **GST-inclusive** across order creation, payment capture, and invoicing, when business requirements strictly demand **GST-exclusive** pricing.

This PRE18 audit resolves all remaining specification gaps identified in PRE17 prior to any implementation authorization:

| Gap / Issue | PRE17 Status | PRE18 Specification & Resolution |
|---|---|---|
| **1. Legacy Payment Handling** | Identified 6 states conceptually; lacked phase-by-phase operational guards. | Fully defined behavior across verification, capture, webhook, and invoicing for all 6 states. Explicit prohibition on automatic invoicing of unconfirmed/reconciliation rows. |
| **2. Invoice Version Identification** | Proposed reading `$invoice['snapshot_version']`. | Verified database schema: `billing_invoices` has NO such column. Proved authoritative resolution via existing `LEFT JOIN billing_payments p ON p.id = i.payment_id` (`p.financial_snapshot_version`). Zero invoice migration required. |
| **3. GST Configuration Validation** | Loose fallback to 0.00% if missing; lingering 18% fallbacks. | Strict validation: `0.00%` is valid; missing/null/out-of-range GST fails checkout with HTTP 400; zero hardcoded 18% fallbacks; integer paise precision math enforced. |
| **4. Admin API & UI Coverage** | Partial coverage; omitted legacy admin billing endpoint. | Full coverage: audited [public/api/admin/billing/index.php](file:///D:/projects/ai-chatbot/public/api/admin/billing/index.php), [public/admin/billing/js/billing.js](file:///D:/projects/ai-chatbot/public/admin/billing/js/billing.js), [public/admin/billing/index.html](file:///D:/projects/ai-chatbot/public/admin/billing/index.html), [AdminSubscriptionService.php](file:///D:/projects/ai-chatbot/app/Services/AdminSubscriptionService.php), and tenant detail UIs. |
| **5. Implementation Inventory** | Fragmented across report sections. | Canonical, unified 15-file implementation inventory with exact lines, dependencies, test coverage, and execution sequence. |

---

## 2. Legacy Payment Safety & State Matrix (All Six States)

The database currently contains **343 rows** in `billing_payments`:
- **83 rows** with `status = 'captured'`, all linked 1:1 to paid invoices in `billing_invoices`.
- **260 rows** with `status IN ('created', 'failed', 'cancelled')` (254 created, 3 failed, 3 cancelled), none linked to invoices.

Under Migration 037, `billing_payments` receives `financial_snapshot_version VARCHAR(64) NOT NULL DEFAULT 'legacy_unconfirmed'`. The following state machine governs runtime safety:

```
                          ┌───────────────────────────┐
                          │   ALTER TABLE ADD DDL     │
                          └─────────────┬─────────────┘
                                        │
                                        ▼
                         [ legacy_unconfirmed (343) ]
                                        │
                   ┌────────────────────┴────────────────────┐
                   ▼                                         ▼
   [ v1_untracked_pre_migration (260) ]      [ v1_inclusive_invoiced (83) ]
   (status IN created, failed, cancelled)    (status = captured AND has invoice)
                   │                                         │
                   │ (If un-invoiced captured                │ (Immutable historical record;
                   │  is ever discovered)                    │  never recomputed)
                   ▼                                         │
   [ legacy_captured_needs_reconciliation ]                  │
                   │                                         │
                   │ (Admin manual audit only)               │
                   ▼                                         │
   [ reconciled_admin_authorized ]                           │
                                                             │
   ──────────────────────────────────────────────────────────┼─────────────────────
   POST-STEP 2B NEW ORDERS:                                  │
                                                             ▼
   [ v2_exclusive ] ─────────────────────────────────────────┘
   (All new checkouts: base_amount_paise + tax_paise = amount_paise)
```

### Operational Behavior Matrix Across All System Phases

| Financial Snapshot State | Order Creation (`createCheckoutOrder`) | Payment Verification (`verifyAndActivatePayment`) | Webhook Processing (`handleWebhookPaymentCaptured`) | Invoice Generation & View (`invoice.php`) |
|---|---|---|---|---|
| **1. `legacy_unconfirmed`** | **Blocked:** Never written by new code. New orders write `v2_exclusive`. Existing rows transition via backfill statements. | **Rejected:** If encountered, rejects verification and logs `billing.legacy_unconfirmed_blocked`. | **Ignored / Failed:** Throws exception to prevent activation under undefined tax rules. | **Fallback View:** If invoice exists, render using invoice table's stored `amount_inr` and `tax_inr`. |
| **2. `v1_untracked_pre_migration`** | **Never Reused:** Order reuse query explicitly requires `financial_snapshot_version = 'v2_exclusive'`. | **Rejected:** Old pre-migration orders (`status IN ('created','failed','cancelled')`) cannot be verified under new code. Throws `RuntimeException`. | **Rejected:** Webhook rejects activation for pre-migration untracked orders; requires user to initiate a fresh checkout. | **No Invoice:** Invoices never exist for this state. Attempted lookup returns HTTP 404. |
| **3. `v1_inclusive_invoiced`** (The 83 historical invoices) | **N/A:** Existing captured rows are never checkout targets. | **Idempotent Return:** Matches `status === 'captured'`. Returns existing invoice and active status immediately without re-activating or modifying data. | **Idempotent Return:** Idempotently returns HTTP 200 without duplicate invoice insertion or quota mutation. | **Immutable View:** Renders exact historical values (`amount_inr`, `tax_inr`, `total_inr`). Displays label: `GST (X% inclusive):`. |
| **4. `legacy_captured_needs_reconciliation`** | **N/A:** Historical anomaly only (currently 0 rows in DB). | **STRICT HARD STOP:** Throws `RuntimeException("Payment requires administrative reconciliation before activation.")`. | **STRICT HARD STOP:** Rejects webhook. Logs critical audit alert: `billing.legacy_reconciliation_required`. | **Blocked:** Invoice generation prohibited until administrative authorization. |
| **5. `v2_exclusive`** (All new Step 2B orders) | **Active Creation:** Writes `base_amount_paise`, `tax_paise`, `gst_rate_percent`, and total `amount_paise = base + tax`. | **Active Verification:** Verifies gateway captured `amount === amount_paise`. Finalizes with exact snapshot data. | **Active Capture:** Verifies amount and currency against snapshot; invokes `finalizeCapturedPayment` safely. | **Active Exclusive View:** Itemizes Subtotal: `base_amount_paise / 100`, `GST (X%): tax_paise / 100`, Total: `amount_paise / 100`. |
| **6. `reconciled_admin_authorized`** | **N/A:** Cannot be created via customer checkout. | **Admin Authorized:** Finalized only if explicit admin authorization token and audit log entry exist. | **N/A:** Gateway webhooks do not target manually reconciled historical entries. | **Authorized View:** Displays audited values with note: `Reconciled by Administration on YYYY-MM-DD`. |

### Mandatory Safety Invariants
1. **Never Reverse-Calculate:** The system must NEVER query `plans.gst_rate_percent` or `plans.price_inr` to infer historical tax for already-captured payments. All tax data must derive from the payment's immutable snapshot.
2. **Never Invoice Reconciliation Rows:** Any payment flagged with `legacy_captured_needs_reconciliation` will immediately fail automated capture and invoice generation.
3. **Exact Preservation of 83 Historical Invoices:** Zero database UPDATE or DELETE operations will be executed on `billing_invoices`.

---

## 3. Invoice Version Identification Architecture

### Schema Verification
An inspection of the MySQL `chatbot` database via read-only introspection confirmed:
```sql
DESCRIBE billing_invoices;
```
**Result Columns:** `id`, `organization_id`, `payment_id`, `invoice_number`, `plan_name`, `amount_inr`, `tax_rate_percent`, `tax_inr`, `total_inr`, `currency`, `status`, `billing_period_start`, `billing_period_end`, `pdf_url`, `created_at`, `updated_at`.

> [!IMPORTANT]
> The table `billing_invoices` **does NOT possess** a `snapshot_version` column. PRE17's reference to `$invoice['snapshot_version']` was an invalid assumption.

### Approved Non-Destructive Solution: JOIN Authoritative Payment Snapshot
Because `billing_invoices.payment_id` has a strict 1:1 relationship with `billing_payments.id` (verified: 83 out of 83 historical invoices link directly to a `billing_payments` row), the version is resolved by including `p.financial_snapshot_version` in existing service queries:

#### 1. In [BillingService::getInvoiceDetails()](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L1730-L1748):
```php
        $stmt = $pdo->prepare('
            SELECT
                i.*,
                o.name AS organization_name,
                o.slug AS organization_slug,
                p.razorpay_order_id,
                p.razorpay_payment_id,
                p.billing_interval,
                p.financial_snapshot_version
            FROM billing_invoices i
            JOIN organizations o ON o.id = i.organization_id
            LEFT JOIN billing_payments p ON p.id = i.payment_id
            WHERE i.id = :id AND i.organization_id = :org_id
            LIMIT 1
        ');
```

#### 2. In [BillingService::getInvoiceByPaymentId()](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L1713-L1725):
```php
        $stmt = $pdo->prepare('
            SELECT i.*, p.financial_snapshot_version
            FROM billing_invoices i
            LEFT JOIN billing_payments p ON p.id = i.payment_id
            WHERE i.payment_id = :payment_id
            LIMIT 1
        ');
```

#### 3. In [public/api/billing/invoice.php](file:///D:/projects/ai-chatbot/public/api/billing/invoice.php#L151-L163):
```php
        <?php
            $snapshotVersion = (string) ($invoice['financial_snapshot_version'] ?? 'v1_inclusive_invoiced');
            $taxRate = (float) ($invoice['tax_rate_percent'] ?? 0.0);
            $taxRateFormatted = rtrim(rtrim(number_format($taxRate, 2, '.', ''), '0'), '.');
            
            if ($taxRate <= 0.0) {
                $taxRowLabel = 'GST (0% Exempt):';
            } elseif ($snapshotVersion === 'v1_inclusive_invoiced') {
                $taxRowLabel = "GST ({$taxRateFormatted}% inclusive):";
            } else {
                $taxRowLabel = "GST ({$taxRateFormatted}%):";
            }
        ?>
        <div class="totals-row">
            <span>Subtotal:</span>
            <span>₹<?= number_format((float) $invoice['amount_inr'], 2) ?></span>
        </div>
        <div class="totals-row">
            <span><?= htmlspecialchars($taxRowLabel) ?></span>
            <span>₹<?= number_format((float) $invoice['tax_inr'], 2) ?></span>
        </div>
        <div class="totals-row grand">
            <span>Total Paid:</span>
            <span>₹<?= number_format((float) $invoice['total_inr'], 2) ?></span>
        </div>
```

**Justification for Omitting Invoice Migration:**
- Eliminates unnecessary DDL schema churn on `billing_invoices`.
- Avoids dual-table synchronization hazards.
- Relies on single authoritative source of truth: `billing_payments.financial_snapshot_version`.
- 100% backward-compatible with all historical and future invoices.

---

## 4. GST Configuration Validation & Integer Paise Precision

### Validation Invariants
The billing service must enforce strict server-side validation during order creation:

1. **Explicit 0.00% is Valid:** Free plans and tax-exempt accounts legitimately have `gst_rate_percent = 0.00`. This must compute `tax_paise = 0` without throwing errors.
2. **Missing / NULL Rate is Fatal:** If `gst_rate_percent` is `NULL`, unset, or non-numeric, the order creation MUST throw an exception:
   ```php
   throw new RuntimeException("Tax configuration error: GST rate is not configured for plan '{$plan['name']}'. Please contact support.", 400);
   ```
3. **Out-of-Range Rate is Fatal:** If `gst_rate_percent < 0.00` or `gst_rate_percent > 100.00`, order creation MUST throw an exception:
   ```php
   throw new RuntimeException("Tax configuration error: GST rate ({$gstRate}%) is out of legal bounds (0-100%).", 400);
   ```
4. **Zero Hardcoded 18% Fallbacks:** Any code path containing `: 18.00`, `?? 18.0`, or `18.00` as a default when values are missing is strictly prohibited and must be eliminated.

### Integer Paise Calculation Logic for Monthly & Yearly Billing
To prevent IEEE-754 floating-point rounding discrepancies between PHP, MySQL, and Razorpay:

```php
// 1. Resolve base price in paise directly from database configuration
if ($interval === 'yearly') {
    $basePaise = (int) ($plan['yearly_price_paise'] ?? 0);
    if ($basePaise <= 0 && (float) ($plan['yearly_price_inr'] ?? 0) > 0) {
        $basePaise = (int) round(((float) $plan['yearly_price_inr']) * 100);
    }
    if ($basePaise <= 0) {
        throw new InvalidArgumentException("Annual billing is not configured for the {$plan['name']} plan. Please select monthly billing.");
    }
} else {
    $basePaise = (int) ($plan['price_paise'] ?? 0);
}

if ($basePaise <= 0) {
    throw new RuntimeException('Invalid plan pricing configuration: base amount must be greater than zero.');
}

// 2. Strict GST Validation
if (!isset($plan['gst_rate_percent']) || !is_numeric($plan['gst_rate_percent'])) {
    throw new RuntimeException("Tax configuration error: GST rate is unconfigured for plan '{$plan['name']}'.", 400);
}
$gstRate = (float) $plan['gst_rate_percent'];
if ($gstRate < 0.00 || $gstRate > 100.00) {
    throw new RuntimeException("Tax configuration error: GST rate ({$gstRate}%) is out of legal bounds (0-100%).", 400);
}

// 3. Integer Paise Precision Math (GST-Exclusive)
$taxPaise = ($gstRate > 0.0) ? (int) round($basePaise * ($gstRate / 100.0)) : 0;
$totalPayablePaise = $basePaise + $taxPaise;
$amountPaise = $totalPayablePaise;
```

---

## 5. Complete Admin API & UI Coverage

A full audit of all administrative endpoints and interfaces was conducted to eliminate lingering inclusive math and unvalidated GST updates:

### 5.1 [public/api/admin/billing/index.php](file:///D:/projects/ai-chatbot/public/api/admin/billing/index.php)
- **Current Defect:** Lines 207–255 execute `UPDATE plans` without `gst_rate_percent`. Admin edits on the billing screen drop or freeze GST rates.
- **Correction:**
  1. Add GST rate parsing and validation in `action === 'update_plan'`:
     ```php
     if (!isset($input['gst_rate_percent']) || !is_numeric($input['gst_rate_percent'])) {
         http_response_code(400);
         echo json_encode(['success' => false, 'error' => 'Valid GST rate percentage is required (0-100%)']);
         exit;
     }
     $gstRate = round((float) $input['gst_rate_percent'], 2);
     if ($gstRate < 0.00 || $gstRate > 100.00) {
         http_response_code(400);
         echo json_encode(['success' => false, 'error' => 'GST rate must be between 0.00% and 100.00%']);
         exit;
     }
     ```
  2. Include `gst_rate_percent = ?` in the `UPDATE plans` query (line 228) and bind `$gstRate`.

### 5.2 [public/admin/billing/js/billing.js](file:///D:/projects/ai-chatbot/public/admin/billing/js/billing.js) & [public/admin/billing/index.html](file:///D:/projects/ai-chatbot/public/admin/billing/index.html)
- **Current Defect:** The plan edit modal does not display or submit `gst_rate_percent`.
- **Correction:**
  1. In `public/admin/billing/index.html` (after line 508), add:
     ```html
     <div class="admin-form-group">
         <label class="admin-form-label">GST Rate (%) *</label>
         <input type="number" id="editPlanGstRate" class="admin-form-input" min="0" max="100" step="0.01" required placeholder="e.g. 18.00">
     </div>
     ```
  2. In `public/admin/billing/js/billing.js`:
     - Line 699: Populate `document.getElementById('editPlanGstRate').value = plan.gst_rate_percent ?? 0;`
     - Line 812: Include `gst_rate_percent: parseFloat(document.getElementById('editPlanGstRate').value)` in payload.

### 5.3 [app/Services/AdminSubscriptionService.php](file:///D:/projects/ai-chatbot/app/Services/AdminSubscriptionService.php)
- **Current Defect:** Lines 1144–1150 execute `// Compute authoritative financial breakdown (inclusive pricing)`.
- **Correction:** Replace with exclusive computation:
  ```php
  $baseAmount = ($cycle === 'yearly') ? (float) $plan['yearly_price_inr'] : (float) $plan['price_inr'];
  if (!isset($plan['gst_rate_percent']) || !is_numeric($plan['gst_rate_percent'])) {
      throw new InvalidArgumentException("GST rate is not configured for plan '{$plan['name']}'.");
  }
  $gstRate = (float) $plan['gst_rate_percent'];
  if ($gstRate < 0.00 || $gstRate > 100.00) {
      throw new InvalidArgumentException("GST rate ({$gstRate}%) is out of legal bounds.");
  }
  $gstAmount = ($gstRate > 0.0) ? round($baseAmount * ($gstRate / 100.0), 2) : 0.00;
  $totalValue = round($baseAmount + $gstAmount, 2);
  ```

### 5.4 [public/admin/tenants/js/detail.js](file:///D:/projects/ai-chatbot/public/admin/tenants/js/detail.js) & [public/admin/tenants/js/tenants.js](file:///D:/projects/ai-chatbot/public/admin/tenants/js/tenants.js)
- **Current Defect:** `detail.js` (lines 581–584) and `tenants.js` (lines 612–615) compute `base = gross / (1 + rate/100)`.
- **Correction:** Update to exclusive:
  ```javascript
  const base = gross; // Base amount is configured plan price
  if (p.gst_rate_percent === undefined || p.gst_rate_percent === null || isNaN(parseFloat(p.gst_rate_percent))) {
      content.innerHTML = '<div style="color:var(--admin-danger);">Error: Plan GST rate is unconfigured.</div>';
      return;
  }
  const rate = parseFloat(p.gst_rate_percent);
  const tax = +(base * (rate / 100)).toFixed(2);
  const total = +(base + tax).toFixed(2);
  ```

### 5.5 [public/admin/subscriptions/js/subscriptions.js](file:///D:/projects/ai-chatbot/public/admin/subscriptions/js/subscriptions.js)
- **Current Defect:** Lines 224 and 384 use fallback `'18.00'` or `18`.
- **Correction:** Replace with strict `p.gst_rate_percent ?? 0.0`.

---

## 6. Complete Implementation Inventory & Sequencing

The canonical inventory of all affected components across the codebase:

| # | File Path | Scope / Component | Current Behavior | Required Correction | Target Snapshot |
|---|---|---|---|---|---|
| **1** | [app/Services/BillingService.php](file:///D:/projects/ai-chatbot/app/Services/BillingService.php) | Backend Service (`createCheckoutOrder`, `verifyAndActivatePayment`, `finalizeCapturedPayment`, `getInvoiceDetails`) | Charges base price without tax; back-calculates tax out of captured gross. | Compute exclusive tax in paise; store `v2_exclusive` snapshot columns; finalize invoice directly from snapshot. | `v2_exclusive` |
| **2** | [public/api/billing/invoice.php](file:///D:/projects/ai-chatbot/public/api/billing/invoice.php) | Customer Invoice Endpoint | Labels tax as "inclusive"; fallback 18%. | Source snapshot version via payment JOIN; label as `GST (X%):` for V2; preserve `GST (X% inclusive):` for V1. | `v1` and `v2` |
| **3** | [public/dashboard/billing/js/billing.js](file:///D:/projects/ai-chatbot/public/dashboard/billing/js/billing.js) | Customer Billing UI | Cards show `(incl. 18% GST)`; modal divides by 1.18. | Cards show `+ X% GST`; modal computes `base * (rate/100)` and totals `base + tax`. | Client |
| **4** | [public/dashboard/billing/index.html](file:///D:/projects/ai-chatbot/public/dashboard/billing/index.html) | Customer Checkout Modal HTML | Static tax label implies inclusive. | Adjust labels to represent explicit exclusive tax calculation. | Client |
| **5** | [public/pricing/index.html](file:///D:/projects/ai-chatbot/public/pricing/index.html) | Public Pricing Static HTML | Cards show `(incl. 18% GST)`. | Change cards to `+ 18% GST`; update footnote to state exclusive of GST. | Public |
| **6** | [public/pricing/index.php](file:///D:/projects/ai-chatbot/public/pricing/index.php) | Public Pricing Dynamic Generator | Omits GST subtext. | Inject dynamic `+ X% GST` badge into price tag. | Public |
| **7** | [public/index.html](file:///D:/projects/ai-chatbot/public/index.html) | Marketing Landing Page | Footnote states inclusive. | Update pricing footnote to state GST-exclusive. | Public |
| **8** | [public/marketing/js/marketing.js](file:///D:/projects/ai-chatbot/public/marketing/js/marketing.js) | Landing Page Dynamic JS | Renders `(incl. ${gstRateVal}% GST)`. | Render `+ ${gstRateVal}% GST`. | Public |
| **9** | [app/Services/AdminSubscriptionService.php](file:///D:/projects/ai-chatbot/app/Services/AdminSubscriptionService.php) | Super Admin Subscription Service | `changeTenantPlan` executes inclusive math. | Change `changeTenantPlan` to compute exclusive GST; eliminate 18% fallback in `updatePlanConfiguration`. | Admin |
| **10**| [public/api/admin/billing/index.php](file:///D:/projects/ai-chatbot/public/api/admin/billing/index.php) | Legacy Admin Billing API | `UPDATE plans` completely omits `gst_rate_percent`. | Add `gst_rate_percent` validation and update to plan mutation query. | Admin |
| **11**| [public/admin/billing/index.html](file:///D:/projects/ai-chatbot/public/admin/billing/index.html) | Legacy Admin Billing HTML | Modal lacks GST rate input. | Add `editPlanGstRate` input. | Admin |
| **12**| [public/admin/billing/js/billing.js](file:///D:/projects/ai-chatbot/public/admin/billing/js/billing.js) | Legacy Admin Billing JS | Modal payload ignores GST. | Bind and submit `editPlanGstRate`. | Admin |
| **13**| [public/admin/subscriptions/js/subscriptions.js](file:///D:/projects/ai-chatbot/public/admin/subscriptions/js/subscriptions.js) | Subscriptions Admin UI | Fallback `18.00` in inputs and labels. | Remove `18.00` fallback; use explicit DB value. | Admin |
| **14**| [public/admin/tenants/js/detail.js](file:///D:/projects/ai-chatbot/public/admin/tenants/js/detail.js) | Admin Tenant Detail UI | Modal computes `base = gross / (1+rate)`. | Compute `tax = base * (rate/100)`, `total = base + tax`. | Admin |
| **15**| [public/admin/tenants/js/tenants.js](file:///D:/projects/ai-chatbot/public/admin/tenants/js/tenants.js) | Admin Tenant List UI | Modal computes `base = gross / (1+rate)`. | Compute `tax = base * (rate/100)`, `total = base + tax`. | Admin |
| **16**| `database/migrations/037_add_financial_snapshot_to_billing_payments.sql` | Migration SQL | Uncreated. | Create Migration 037 with Statement 1-5 (ADD columns, index, backfills). | DDL |
| **17**| [tests/test_step4_paid_checkout.js](file:///D:/projects/ai-chatbot/tests/test_step4_paid_checkout.js) | Existing Test Suite | Asserts `amount_paise === price_paise`. | Update expected `amount_paise` to `base + tax` (e.g. 294882 for Pro). | Tests |
| **18**| `tests/test_step2b_gst_exclusive_math.php` | New Verification Test | Uncreated. | Test integer paise math, 0% GST, invalid tax failure, invoice JOIN, and historical immutability. | Tests |

---

### Strict Implementation Execution Sequence

```
[Phase 1: Pre-Flight Baseline & Artifact Verification]
- Verify MySQL database connectivity, current git working tree, and 83 invoice baseline.
- Create automated backup directory: storage/step2b_preflight_backup/.

[Phase 2: Ingress Drain & Mutation Guard Activation]
1. Stop Nginx ingress: docker exec ai-chatbot-nginx-1 nginx -s stop
2. Verify ingress is down (curl http://localhost:8080/ returns connection refused).
3. Confirm active PHP-FPM processes drained.
4. Deploy .billing_maintenance barrier.

[Phase 3: Migration 037 Creation & Execution]
1. Author database/migrations/037_add_financial_snapshot_to_billing_payments.sql.
2. Execute migration runner: php database/migrate.php.
3. Verify schema_migrations contains 037.
4. Verify billing_payments column addition and index idx_billing_payments_snapshot_status.
5. Verify backfill counts:
   - 260 rows -> v1_untracked_pre_migration
   - 83 rows -> v1_inclusive_invoiced
   - 0 rows remaining in legacy_unconfirmed.

[Phase 4: Backend Service & API Deployment]
1. Deploy BillingService.php (Exclusive calculation + snapshot persistence).
2. Deploy AdminSubscriptionService.php (Exclusive tenant plan changes).
3. Deploy public/api/billing/invoice.php (JOIN payment snapshot version).
4. Deploy public/api/admin/billing/index.php (GST rate persistence).

[Phase 5: Frontend UI & Client Script Deployment]
1. Deploy public/dashboard/billing/js/billing.js & index.html.
2. Deploy public/pricing/index.html & index.php.
3. Deploy public/index.html & public/marketing/js/marketing.js.
4. Deploy public/admin/billing/index.html & js/billing.js.
5. Deploy public/admin/tenants/js/detail.js & tenants.js.
6. Deploy public/admin/subscriptions/js/subscriptions.js.

[Phase 6: Ingress Release & Post-Deployment Verification]
1. Remove .billing_maintenance flag.
2. Reload PHP-FPM: docker exec ai-chatbot-php-1 kill -USR2 1.
3. Start Nginx: docker exec ai-chatbot-nginx-1 nginx.
4. Run tests/test_step2b_gst_exclusive_math.php.
5. Run tests/test_step4_paid_checkout.js.
6. Verify 83 historical invoices remain 100% identical.
```

---

## 7. Verification & Test Matrix

The following test suite must be fully executed and passing before sign-off:

| Test Case | Target Component | Input / Scenario | Expected Assertion |
|---|---|---|---|
| **TC-01** | `BillingService::createCheckoutOrder` | Pro Monthly (price ₹2,499, GST 18%) | `amount_paise === 294882` (Base 249900 + Tax 44982); `financial_snapshot_version === 'v2_exclusive'`. |
| **TC-02** | `BillingService::createCheckoutOrder` | Starter Yearly (price ₹19,990, GST 18%) | `amount_paise === 2358820` (Base 1999000 + Tax 359820); `base_amount_paise === 1999000`. |
| **TC-03** | `BillingService::createCheckoutOrder` | Free Plan (price ₹0, GST 0%) | Switch to free executes without gateway; 0 tax. |
| **TC-04** | `BillingService::createCheckoutOrder` | Plan with `gst_rate_percent = NULL` | Throws `RuntimeException` (HTTP 400); checkout blocked. |
| **TC-05** | `BillingService::createCheckoutOrder` | Plan with `gst_rate_percent = 150.00` | Throws `RuntimeException` (HTTP 400); checkout blocked. |
| **TC-06** | `verifyAndActivatePayment` | Razorpay returns ₹2,499 for Pro order (tampered/underpaid) | Remote amount mismatch; verification fails; order marked failed. |
| **TC-07** | `finalizeCapturedPayment` | Capture of ₹2,948.82 Pro order | `billing_invoices` row inserted: `amount_inr = 2499.00`, `tax_inr = 449.82`, `total_inr = 2948.82`. |
| **TC-08** | `invoice.php` | Historical invoice #187 (`v1_inclusive_invoiced`) | Displays `Subtotal: ₹1,694.07`, `GST (18% inclusive): ₹304.93`, `Total Paid: ₹1,999.00`. |
| **TC-09** | `invoice.php` | New invoice (`v2_exclusive`) | Displays `Subtotal: ₹2,499.00`, `GST (18%): ₹449.82`, `Total Paid: ₹2,948.82`. |
| **TC-10** | `AdminSubscriptionService::changeTenantPlan` | Admin switches tenant to Pro Monthly | Audit log and return array reflect `base_amount = 2499.00`, `tax_amount = 449.82`, `total_value = 2948.82`. |
| **TC-11** | Historical Integrity Gate | All 83 rows in `billing_invoices` | SHA-256 checksum of historical records matches pre-maintenance baseline exactly. |

---

## 8. Final Audit Verdict & Implementation Readiness

### AUDIT VERDICT: FULLY SPECIFIED & READY FOR AUTHORIZATION
1. All mathematical, architectural, and presentation defects from PRE17 have been resolved.
2. The 6-state taxonomy handling is fully defined and protects all 83 historical invoices.
3. Sourcing the snapshot version via the existing payment join eliminates the need for an invoice table migration.
4. Server-side validation rules strictly enforce integer paise precision and block unconfigured/invalid GST rates.
5. All administrative endpoints and interfaces have been brought into complete alignment.

### STRICT STOP & USER AUTHORIZATION GATE
In compliance with instructions:
- **NO code modifications have been made.**
- **NO SQL files or migrations have been created or executed.**
- **NO database records have been modified.**
- **NO runtime services have been stopped or restarted.**
- **All 35 uncommitted files in the git working tree remain completely preserved.**

**The implementation specification is complete. Awaiting user authorization to execute Step 2B.**
