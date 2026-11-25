# STEP 2C — CUSTOMER BILLING UI INTEGRATION READINESS AUDIT

**Project:** Monk IT X AI Chatbot SaaS  
**Path:** `D:\projects\ai-chatbot`  
**Date:** 2026-11-20  
**Mode:** STRICT READ-ONLY AUDIT  
**Milestone:** Step 2C — Customer Billing UI Integration  
**Audit Decision:** **PASS — READY FOR IMPLEMENTATION** (Small, Targeted Scope Defined)

---

## 1. Executive Summary

With the backend GST-exclusive billing system and Migration 037 successfully deployed to production, this audit assesses the customer-facing billing interface for complete alignment with the Step 2C requirements.

### Key Audit Findings
1. **Extensive Step 2B Pre-Implementation:** The majority of Step 2C requirements (8 out of 10) were already pre-engineered during Step 2B:
   - Dynamic plan pricing exposes GST-exclusive base prices.
   - The primary pricing grid discloses `+ 18% GST` subtext.
   - The checkout confirmation modal breaks down Base Amount, Applicable Taxes (% and ₹), and Total Payable Amount.
   - Razorpay Checkout receives the exact backend-calculated integer paise amount ($base + tax$).
   - The frontend possesses zero price authority; server-side validation is strictly enforced.
   - Invoices conditionally render tax labels as exclusive vs. inclusive based on `financial_snapshot_version`.
   - Subscription lifecycle states (active, trialing, expired, canceled) correctly control workspace locking and quota display.
2. **Defects & Functional Gaps Identified for Step 2C:**
   - **Quarantined Payment Misrepresentation (Requirement 9):** In `BillingService::getPaymentHistory()`, the SQL query does not select `p.financial_snapshot_version`. In `public/dashboard/billing/js/billing.js` (`loadPaymentHistory()` and `loadMandatoryInvoices()`), all payments with `payment_status = 'captured'` are rendered with a green "Paid" badge. Consequently, the 60 quarantined historical records (`legacy_captured_needs_reconciliation`) appear indistinguishable from successfully reconciled billing records.
   - **Mandatory Modal GST Disclosure Gap (Requirement 2):** While the main pricing grid (`renderPlanCards()`) displays `+ 18% GST`, the mandatory billing modal (`renderMandatoryPlanCards()`), which appears when a workspace subscription is expired or locked, displays base prices without the GST disclosure subtext.
   - **Current Subscription Summary Card:** Displays base price `₹2,499 / month` without explicitly stating that it is exclusive of GST.
3. **Execution Readiness:** No database migrations or architectural redesigns are required. The changes for Step 2C are strictly confined to:
   - Adding `p.financial_snapshot_version` to `BillingService::getPaymentHistory()`.
   - Updating `billing.js` to render quarantined payment badges and display GST disclosures in the mandatory modal.
   - Authoring a non-mutating automated verification test.

---

## 2. Evaluation Against Step 2C Requirements

| # | Step 2C Requirement | Current Codebase Implementation | Status |
| :-: | :--- | :--- | :---: |
| **1** | Plan prices displayed as GST-exclusive base prices | `BillingService::getPlans()` returns base `price_inr` and `yearly_price_inr`. Rendered in `billing.js:647` as `plan.price_inr`. | **PASS** |
| **2** | Applicable GST rate and tax amount clearly disclosed | `renderPlanCards()` (L692–L695) renders `+ ${gstRate}% GST`. Checkout modal (L953–L960) discloses `% GST` and `₹ taxAmount`.<br>*Gap:* `renderMandatoryPlanCards()` (L412) omits `+ GST` text. | **PARTIAL**<br>(Minor Gap) |
| **3** | Checkout displays base price, GST %, GST ₹, and total payable | `openCheckoutModal()` (L941–L961) populates `checkoutAmountVal`, `checkoutTaxLabel`, `checkoutTaxVal`, and `checkoutTotalVal`. | **PASS** |
| **4** | Razorpay receives exact final payable amount from backend | `createCheckoutOrder()` calculates $total = base + tax$; Razorpay SDK initialized with `amount: orderRes.amount_paise` (L1052). | **PASS** |
| **5** | Frontend never determines or overrides authoritative pricing or tax | `create-order.php` accepts only `{plan_id, interval}`. All calculations execute exclusively on backend. | **PASS** |
| **6** | Success, failure, cancellation, and pending states displayed correctly | Verified across `billing.js`: `showPaymentStatusBanner()` handles success, declined (`payment.failed`), user cancel (`ondismiss`), and pending. | **PASS** |
| **7** | Historical invoices remain accessible with historical inclusive tax | `invoice.php` (L155–L161) checks `financial_snapshot_version`. Historical invoices display `GST (18% inclusive): ₹...`. | **PASS** |
| **8** | New invoices display GST-exclusive base, GST, and final total | Post-cutover invoices have `v2_exclusive`. `invoice.php` renders Subtotal (base), `GST (18%):`, and Total Paid. | **PASS** |
| **9** | Quarantined payments do NOT appear as successfully reconciled | **DEFECT:** `getPaymentHistory()` omits snapshot version; `billing.js:1315` marks all captured rows as "Paid". Quarantined payments look identical to reconciled payments. | **FAIL**<br>(Action Req.) |
| **10** | Expired/suspended subscriptions show correct entitlement/billing state | `evaluateSubscriptionLock()` displays lock banner and mandatory modal; sidebar is locked; quotas reflect active status. | **PASS** |

---

## 3. Deep-Dive Gap & Defect Analysis

### 3.1 Defect 1: Quarantined Payment Misrepresentation in Billing History
- **Location:** [app/Services/BillingService.php](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L1850) & [public/dashboard/billing/js/billing.js](file:///D:/projects/ai-chatbot/public/dashboard/billing/js/billing.js#L1312)
- **Root Cause:**
  1. `BillingService::getPaymentHistory()` runs:
     ```sql
     SELECT p.id AS payment_id, p.amount_paise, p.status AS payment_status, ...
     FROM billing_payments p ...
     ```
     It does not query `p.financial_snapshot_version`.
  2. `loadPaymentHistory()` in `billing.js` evaluates:
     ```javascript
     const statusPillClass = row.payment_status === 'captured' ? 'pill-paid' : ...;
     const statusLabel = row.payment_status === 'captured' ? 'Paid' : ...;
     ```
- **Consequence:** A customer with a quarantined historical payment (`legacy_captured_needs_reconciliation`) sees a green "Paid" badge and a standard invoice download link, concealing the fact that the transaction is quarantined pending administrative reconciliation.
- **Required Fix:**
  1. Update `getPaymentHistory()` to include `p.financial_snapshot_version` in the select query.
  2. In `billing.js`, detect `row.financial_snapshot_version === 'legacy_captured_needs_reconciliation'`.
  3. Render `statusPillClass = 'pill-warning'` (or `pill-quarantine`) and `statusLabel = 'Under Reconciliation'` (or `'Quarantined'`).
  4. Display a contextual tooltip or warning informing the customer that historical invoice reconciliation is underway.

### 3.2 Defect 2: Mandatory Plan Cards Missing GST Disclosure
- **Location:** [public/dashboard/billing/js/billing.js](file:///D:/projects/ai-chatbot/public/dashboard/billing/js/billing.js#L375-L432) (`renderMandatoryPlanCards()`)
- **Root Cause:** In the primary pricing grid (`renderPlanCards()`), lines 692–695 inject:
  ```javascript
  const gstRate = plan.gst_rate_percent !== undefined ? parseFloat(plan.gst_rate_percent) : 18.0;
  const gstSubtext = `<span class="plan-gst-text">+ ${gstRate}% GST</span>`;
  ```
  In `renderMandatoryPlanCards()`, this logic was omitted. The mandatory modal displays:
  ```html
  <div class="mandatory-plan-price">
      <span class="mandatory-price-curr">₹</span>
      <span class="mandatory-price-amt">${Number(displayPrice).toLocaleString('en-IN')}</span>
      <span class="mandatory-price-cycle">${cycleText}</span>
  </div>
  ```
- **Consequence:** When a user is locked out due to subscription expiration, the mandatory modal displays base prices without stating that 18% GST will be added at checkout, causing potential surprise when the checkout confirmation opens.
- **Required Fix:** Port the `+ ${gstRate}% GST` subtext into `renderMandatoryPlanCards()`.

---

## 4. Security & Consistency Analysis

| Security Vector | Assessment | Evidence |
| :--- | :--- | :--- |
| **Tenant Isolation** | **VERIFIED SECURE** | All customer billing queries (`getOverview`, `getPaymentHistory`, `getInvoiceDetails`, `createCheckoutOrder`) strictly parameterize `organization_id = :org_id`. |
| **Cross-Tenant Invoice Access** | **VERIFIED SECURE** | In `public/api/billing/invoice.php`, line 33 calls `BillingService::getInvoiceDetails($pdo, $organizationId, $invoiceId)`. A query with a mismatched organization ID returns `404 Not Found`. |
| **Price Tampering Protection** | **VERIFIED SECURE** | `public/api/billing/create-order.php` accepts only `{plan_id, interval}`. No price or tax arguments are accepted or processed from the client payload. |
| **CSRF Defense** | **VERIFIED SECURE** | All state-mutating billing endpoints (`create-order.php`, `verify-payment.php`, `cancel-order.php`, `cancel.php`) enforce `SaaSAuth::requireCsrfToken()`. |
| **Replay & Concurrency Guards** | **VERIFIED SECURE** | Replay prevention rejects duplicate `razorpay_payment_id` values. In `finalizeCapturedPayment()`, `SELECT ... FOR UPDATE` row locks prevent race conditions across concurrent checkout callbacks and webhooks. |

---

## 5. API Dependencies & Data Contracts

### 5.1 `GET /api/billing/overview.php`
- **Auth:** Session cookie + `billing.view` permission.
- **Returns:**
  ```json
  {
    "success": true,
    "data": {
      "subscription": { "plan_id": 3, "plan_name": "Pro", "status": "active", "is_operational": true, "billing_cycle": "monthly", "current_period_end": "2026-12-20 07:01:18" },
      "usage": { "active_agents": 0, "monthly_messages": 0, "team_members": 1, "kb_storage_mb": 0.0 },
      "quotas": { "agents": { "used": 0, "limit": 10 }, "messages": { "used": 0, "limit": 25000 } },
      "plans": [ { "id": 2, "name": "Starter", "price_inr": 1999, "gst_rate_percent": 18.0 }, { "id": 3, "name": "Pro", "price_inr": 2499, "gst_rate_percent": 18.0 } ],
      "gateway": { "enabled": true, "mode": "test", "key_id": "rzp_test_..." }
    }
  }
  ```

### 5.2 `POST /api/billing/create-order.php`
- **Auth:** Session cookie + `X-CSRF-Token` + `billing.manage` permission.
- **Payload:** `{"plan_id": 3, "interval": "monthly"}`
- **Returns:**
  ```json
  {
    "success": true,
    "order_id": "order_...",
    "amount_paise": 294882,
    "amount_inr": 2948.82,
    "base_amount_paise": 249900,
    "base_amount_inr": 2499.00,
    "tax_paise": 44982,
    "tax_inr": 449.82,
    "gst_rate_percent": 18.00,
    "currency": "INR",
    "key_id": "rzp_test_..."
  }
  ```

### 5.3 `GET /api/billing/history.php` (Targeted for Step 2C Extension)
- **Auth:** Session cookie + `billing.view` permission.
- **Current Response Row:**
  ```json
  {
    "payment_id": 645,
    "amount_inr": 2948.82,
    "payment_status": "captured",
    "plan_name": "Pro",
    "invoice_id": 189,
    "invoice_number": "INV-202611-60B5F8"
  }
  ```
- **Proposed Extended Row (Step 2C):**
  ```json
  {
    "payment_id": 645,
    "amount_inr": 2948.82,
    "payment_status": "captured",
    "financial_snapshot_version": "v2_exclusive",
    "plan_name": "Pro",
    "invoice_id": 189,
    "invoice_number": "INV-202611-60B5F8"
  }
  ```

### 5.4 `GET /api/billing/invoice.php?id={id}&format=html`
- **Auth:** Session cookie + `billing.view` permission.
- **Behavior:** Renders printable invoice HTML with dynamic GST line item:
  - If `financial_snapshot_version === 'v2_exclusive'`: `GST (18%): ₹449.82` (exclusive).
  - If `financial_snapshot_version !== 'v2_exclusive'`: `GST (18% inclusive): ₹449.82`.

---

## 6. Exact Files Involved in Step 2C

| File Path | Role in Step 2C | Planned Modification |
| :--- | :--- | :--- |
| `app/Services/BillingService.php` | Backend Service | Add `p.financial_snapshot_version` to `getPaymentHistory()` select query. |
| `public/dashboard/billing/js/billing.js` | Frontend Controller | 1. In `loadPaymentHistory()`, render quarantined payments with warning badge (`Under Reconciliation`).<br>2. In `loadMandatoryInvoices()`, render quarantined payments with warning badge.<br>3. In `renderMandatoryPlanCards()`, add `+ ${gstRate}% GST` subtext.<br>4. In `renderCurrentSubscription()`, clarify exclusive GST. |
| `public/dashboard/billing/billing.css` | Stylesheet | Add styling for `.pill-quarantine` / `.pill-warning` in payment history table. |
| `tests/test_step2c_customer_billing_ui.php` | Test Suite | New non-mutating test asserting history snapshot exposure, tenant isolation, and invoice rendering contracts. |

---

## 7. Test Coverage & Gap Analysis

### 7.1 Existing Tests
- `tests/test_step2b_gst_exclusive_math.php`: Backend GST math, dynamic rates, assertion gate, lifecycle transitions.
- `tests/test_step2b_post_migration_verification.php`: Live schema, snapshot distribution, and mathematical invariants.
- `tests/test_step3_mandatory_billing_popup.js`: Workspace lock modal UI behavior.

### 7.2 Missing Test Coverage for Step 2C
1. Verification that `GET /api/billing/history.php` returns `financial_snapshot_version` for all payment rows.
2. Verification that a quarantined payment record (`legacy_captured_needs_reconciliation`) is distinguishable from a reconciled payment in the history API payload.
3. Verification that `/api/billing/invoice.php` returns `404` when an invoice is requested by a different organization.
4. Verification that `/api/billing/create-order.php` payload includes all 4 checkout line items (`base_amount_paise`, `tax_paise`, `amount_paise`, `gst_rate_percent`).

---

## 8. Recommended Step 2C Implementation Plan

Execution of Step 2C should proceed in four controlled, approval-gated steps:

```
[Phase 1: Backend History Extension]
  └─ Update BillingService::getPaymentHistory() to select p.financial_snapshot_version.
[Phase 2: Frontend UI Enhancements]
  ├─ Update billing.js to flag quarantined payments in history tables.
  ├─ Add "+ 18% GST" subtext to renderMandatoryPlanCards().
  └─ Add CSS styling for quarantine badge in billing.css.
[Phase 3: Automated Verification Suite]
  └─ Implement tests/test_step2c_customer_billing_ui.php (100% non-mutating).
[Phase 4: Manual/Browser Verification & Final Acceptance]
  └─ Validate live rendering across customer billing views.
```

---

## 9. Final Audit Decision

### **AUDIT DECISION: PASS — READY FOR IMPLEMENTATION**

The customer billing architecture is in an exceptionally strong state following Step 2B. All critical pricing authority, checkout mathematics, and invoice formatting requirements are already operational. The remaining scope for Step 2C is narrow, surgical, and completely free of database migration or container disruption risks.

🛑 **STOPPING AS DIRECTED. Awaiting explicit user approval before beginning Step 2C implementation.**
