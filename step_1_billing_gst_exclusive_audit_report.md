# STEP 1: BILLING & GST EXCLUSIVE PRICING — COMPLETE AUDIT REPORT

**Project:** Monk IT X AI Chatbot SaaS  
**Repository Directory:** `D:\projects\ai-chatbot`  
**Date:** November 19, 2026  
**Audit Type:** Pre-Implementation Architectural & Financial Audit (Read-Only)  
**Lead Auditor:** Antigravity Engineering Agent  
**Status:** Audit Complete — Awaiting Approval Before Implementation  

---

## Executive Summary

This audit establishes the baseline and identifies all technical dependencies, calculation formulas, database structures, APIs, and frontend interfaces that must be updated to transition the Monk IT X AI Chatbot SaaS platform from **GST-inclusive pricing** to **GST-exclusive pricing**.

### The Transition Mandate
- **Current Model (GST-Inclusive):**
  The database plan price (`plans.price_inr`) represents the **Gross Total Payable ($T$)**. The base price ($B$) is reverse-calculated via $B = \frac{T}{1 + R/100}$ and tax $G = T - B$.
  - *Example (Pro Plan at 18% GST):* Gross Total = ₹2,499.00 $\rightarrow$ Base = ₹2,117.80, GST = ₹381.20, Razorpay Order = 249,900 paise (₹2,499.00).
- **New Business Requirement (GST-Exclusive):**
  The database plan price (`plans.price_inr`) becomes the **Fixed Base Price ($B$)**. The GST is calculated forward on top of the base price and added to determine the Total Payable ($T$):
  $$\text{GST Amount } (G) = \text{Base Price } (B) \times \frac{\text{GST Rate } (R)}{100}$$
  $$\text{Total Payable } (T) = \text{Base Price } (B) + \text{GST Amount } (G)$$
  - *Example (Pro Plan at 18% GST):* Base Price ($B$) = ₹2,499.00 $\rightarrow$ GST Amount ($G$) = $2499 \times 0.18 = ₹449.82$ $\rightarrow$ Total Payable ($T$) = ₹2,948.82 $\rightarrow$ Razorpay Order = 294,882 paise (₹2,948.82).

---

## 1. Existing Billing Calculation Flow

The current payment and subscription lifecycle operates across four stages:

```mermaid
sequenceDiagram
    autonumber
    actor Customer as Customer / Admin
    participant UI as Checkout UI (billing.js)
    participant API as /api/billing/create-order.php
    participant Svc as BillingService.php
    participant RZP as Razorpay Gateway
    participant Webhook as /api/billing/verify-payment.php
    participant DB as MySQL (billing_invoices & payments)

    Customer->>UI: Selects Plan & Cycle (e.g. Pro Monthly)
    UI->>UI: Reverse-calculates Base & GST (B = T / 1.18)
    Customer->>UI: Clicks "Proceed to Razorpay Checkout"
    UI->>API: POST /api/billing/create-order.php (plan_id, cycle)
    API->>Svc: createCheckoutOrder(pdo, orgId, userId, planId, cycle)
    Svc->>Svc: Reads plan.price_paise (e.g. 249900 paise = ₹2499)
    Svc->>RZP: Orders->create(amount: 249900, currency: INR)
    RZP-->>Svc: razorpay_order_id
    Svc->>DB: INSERT INTO billing_payments (status: 'created', amount_paise: 249900)
    Svc-->>UI: Returns { order_id, amount_paise: 249900, amount_inr: 2499 }
    UI->>RZP: Opens Razorpay Modal (Charges ₹2,499.00)
    RZP-->>UI: Payment Success (razorpay_payment_id, signature)
    UI->>Webhook: POST /api/billing/verify-payment.php (signatures)
    Webhook->>Svc: verifyAndActivatePayment() -> finalizeCapturedPayment()
    Svc->>Svc: Reverse-calculates: baseInr = 2499 / 1.18 = 2117.80, taxInr = 381.20
    Svc->>DB: INSERT INTO billing_invoices (amount_inr: 2117.80, tax_inr: 381.20, total_inr: 2499.00)
    Svc->>DB: UPDATE organization_subscriptions (status: 'active')
    Svc-->>UI: Payment Verified -> Redirects to Dashboard
```

---

## 2. Exact Files and Functions Involved

The following table inventories every file, method, and UI component containing billing, pricing, or GST logic:

| Layer | File Path | Function / Component | Current Responsibility |
| :--- | :--- | :--- | :--- |
| **Backend Core** | `app/Services/BillingService.php` | `getPlans()` (lines 21–88) | Reads `plans` table, typesets `price_inr`, `price_paise`, `yearly_price_inr`, `gst_rate_percent`. |
| **Backend Core** | `app/Services/BillingService.php` | `createCheckoutOrder()` (lines 479–620) | Calculates `$amountPaise` for Razorpay order; currently sets `$amountPaise = $plan['price_paise']`. |
| **Backend Core** | `app/Services/BillingService.php` | `finalizeCapturedPayment()` (lines 1101–1310) | Captures payment and reverse-calculates `$baseInr = $grossInr / (1 + $gstRate/100)`, `$taxInr = $grossInr - $baseInr`. |
| **Backend Core** | `app/Services/AdminSubscriptionService.php` | `changeTenantPlan()` (lines 1144–1150) | Computes financial breakdown for Super Admin plan changes using inclusive reverse formula. |
| **Backend Core** | `app/Services/AdminSubscriptionService.php` | `updatePlanConfiguration()` (lines 559–655) | Super Admin plan management; updates `price_inr`, `yearly_price_inr`, and `gst_rate_percent`. |
| **API Layer** | `public/api/billing/create-order.php` | Request Handler | Receives `plan_id` and `interval`, calls `createCheckoutOrder()`. |
| **API Layer** | `public/api/billing/verify-payment.php` | Request Handler | Validates Razorpay HMAC signature, calls `verifyAndActivatePayment()`. |
| **API Layer** | `public/api/billing/webhook.php` | Request Handler | Handles asynchronous Razorpay webhooks (`payment.captured`), calls `finalizeCapturedPayment()`. |
| **API Layer** | `public/api/billing/plans.php` | Request Handler | Returns active plans, quotas, features, and `gst_rate_percent`. |
| **API Layer** | `public/api/billing/invoice.php` | Invoice Renderer (lines 135–165) | Renders printable invoice HTML with line items and labels: `GST (18% inclusive):`. |
| **API Layer** | `public/api/admin/billing/invoice-detail.php` | Invoice Modal Renderer | Renders Super Admin invoice detail: `Amount`, `Tax (Recorded)`, `Total`. |
| **Customer UI** | `public/dashboard/billing/js/billing.js` | `renderPlanCards()` (lines 640–710) | Renders dashboard plan cards with badge `(incl. 18% GST)`. |
| **Customer UI** | `public/dashboard/billing/js/billing.js` | `openCheckoutModal()` (lines 923–965) | Displays checkout confirmation modal; reverse-calculates Base and Tax using `gross / (1 + rate/100)`. |
| **Customer UI** | `public/dashboard/billing/js/billing.js` | `renderMandatoryModal()` (lines 375–420) | Renders mandatory subscription selector modal for expired/no-plan tenants. |
| **Marketing UI**| `public/marketing/js/marketing.js` | `renderDynamicPricing()` (lines 200–265) | Dynamically renders plan pricing cards with `(incl. 18% GST)` badge. |
| **Marketing UI**| `public/pricing/index.html` | Static HTML (lines 95–175) | Pre-rendered static fallback pricing cards with `(incl. 18% GST)` and disclaimer footnote. |
| **Marketing UI**| `public/index.html` | Static HTML (lines 215–290) | Home page static fallback pricing cards with `(incl. 18% GST)` and disclaimer footnote. |
| **Super Admin** | `public/admin/tenants/js/tenants.js` | `renderPlanFinancialBreakdown()` (lines 600–645) | Renders financial breakdown in tenant plan change modal using reverse GST math. |
| **Super Admin** | `public/admin/tenants/js/detail.js` | `renderPlanFinancialBreakdown()` (lines 570–615) | Renders financial breakdown in tenant detail plan change modal using reverse GST math. |
| **Super Admin** | `public/admin/subscriptions/js/subscriptions.js` | `renderPlans()` & Form (lines 224, 384, 419) | Renders plan pricing in Admin table and handles `cfgPlanGstRate` configuration. |

---

## 3. Current Inclusive-GST Formulas Identified

The reverse GST calculation formula exists identically in four separate files:

### A. In `app/Services/BillingService.php` (Line 1244):
```php
$gstRate = isset($payment['gst_rate_percent']) ? (float) $payment['gst_rate_percent'] : 18.00;
$baseInr = $gstRate > 0 ? round($grossInr / (1 + ($gstRate / 100)), 2) : $grossInr;
$taxInr = round($grossInr - $baseInr, 2);
```

### B. In `app/Services/AdminSubscriptionService.php` (Line 1147):
```php
$grossValue = ($cycle === 'yearly') ? (float)$plan['yearly_price_inr'] : (float)$plan['price_inr'];
$gstRate = isset($plan['gst_rate_percent']) ? (float)$plan['gst_rate_percent'] : 18.00;
$baseAmount = $gstRate > 0 ? round($grossValue / (1 + ($gstRate / 100)), 2) : $grossValue;
$gstAmount = round($grossValue - $baseAmount, 2);
$totalValue = round($baseAmount + $gstAmount, 2);
```

### C. In `public/dashboard/billing/js/billing.js` (Line 942):
```javascript
const gstRate = plan.gst_rate_percent !== undefined && plan.gst_rate_percent !== null ? parseFloat(plan.gst_rate_percent) : 18.0;
const baseAmount = gstRate > 0 ? +(grossAmount / (1 + (gstRate / 100))).toFixed(2) : grossAmount;
const taxAmount = +(grossAmount - baseAmount).toFixed(2);
```

### D. In `public/admin/tenants/js/tenants.js` (Line 613) & `public/admin/tenants/js/detail.js` (Line 582):
```javascript
const rate = p.gst_rate_percent !== undefined && p.gst_rate_percent !== null ? parseFloat(p.gst_rate_percent) : 18.0;
const base = rate > 0 ? +(gross / (1 + (rate / 100))).toFixed(2) : gross;
const tax = +(gross - base).toFixed(2);
const total = +(base + tax).toFixed(2);
```

---

## 4. Razorpay Amount and Verification Flow

### 4.1 Order Creation
In `BillingService::createCheckoutOrder()` (lines 531–547):
- For Monthly: `$amountPaise = (int) $plan['price_paise']` (currently 199900, 249900, 799900).
- For Yearly: `$amountPaise = (int) $plan['yearly_price_paise']` (currently 1999000, 2499000, 7999000).
- Razorpay order is created with `amount = $amountPaise`.

**In the GST-exclusive model:**
- `plan['price_paise']` is the **Base Amount in paise** ($B_{\text{paise}}$).
- The tax amount in paise must be calculated:
  $$\text{Tax Paise } (G_{\text{paise}}) = \text{round}\left(B_{\text{paise}} \times \frac{\text{GST Rate}}{100}\right)$$
- The gross payable amount in paise sent to Razorpay must be:
  $$\text{Total Payable Paise } (T_{\text{paise}}) = B_{\text{paise}} + G_{\text{paise}}$$
  - *Example (Starter Monthly, ₹1,999 Base + 18% GST):*
    $B_{\text{paise}} = 199900$
    $G_{\text{paise}} = \text{round}(199900 \times 0.18) = 35982$ (₹359.82)
    $T_{\text{paise}} = 199900 + 35982 = 235882$ (₹2,358.82)
  - *Example (Pro Monthly, ₹2,499 Base + 18% GST):*
    $B_{\text{paise}} = 249900$
    $G_{\text{paise}} = \text{round}(249900 \times 0.18) = 44982$ (₹449.82)
    $T_{\text{paise}} = 249900 + 44982 = 294882$ (₹2,948.82)
  - *Example (Enterprise Monthly, ₹7,999 Base + 18% GST):*
    $B_{\text{paise}} = 799900$
    $G_{\text{paise}} = \text{round}(799900 \times 0.18) = 143982$ (₹1,439.82)
    $T_{\text{paise}} = 799900 + 143982 = 943882$ (₹9,438.82)

### 4.2 Payment Verification & Webhook
- Client submits `razorpay_order_id`, `razorpay_payment_id`, and `razorpay_signature`.
- `BillingService::verifyAndActivatePayment()` verifies the HMAC-SHA256 signature against `RAZORPAY_KEY_SECRET`.
- When valid, `finalizeCapturedPayment()` retrieves the locked row from `billing_payments` where `amount_paise` equals the gross charged amount ($T_{\text{paise}}$).

---

## 5. Invoice Storage and Rendering

### 5.1 Database Schema of `billing_invoices`
Inspection of `billing_invoices` confirms that the table already contains discrete financial columns:
- `amount_inr` (DECIMAL 10,2): Stores the net base amount.
- `tax_rate_percent` (DECIMAL 5,2): Stores the tax rate applied at invoice creation.
- `tax_inr` (DECIMAL 10,2): Stores the tax amount.
- `total_inr` (DECIMAL 10,2): Stores the gross amount paid.
- `currency` (VARCHAR 3): `INR`.
- `status` (ENUM): `paid`.

### 5.2 Historical Invoice Integrity
- In historical invoices created under the GST-inclusive model:
  $$\text{amount\_inr (₹2,117.80)} + \text{tax\_inr (₹381.20)} = \text{total\_inr (₹2,499.00)}$$
- In future invoices created under the GST-exclusive model:
  $$\text{amount\_inr (₹2,499.00)} + \text{tax\_inr (₹449.82)} = \text{total\_inr (₹2,948.82)}$$
- **Critical Finding:** Because the invoice table structure stores both base and tax explicitly, **no database migration or schema modification is required for `billing_invoices`**. Historical invoices remain 100% accurate and mathematically consistent.

### 5.3 Invoice Template Rendering ([public/api/billing/invoice.php](file:///D:/projects/ai-chatbot/public/api/billing/invoice.php#L151-L165))
- Line 155 currently hardcodes the word `inclusive`:
  ```php
  $taxRowLabel = $taxRate > 0 ? "GST ({$taxRateFormatted}% inclusive):" : "GST (0% inclusive):";
  ```
- Under the exclusive model, this label must be updated to:
  ```php
  $taxRowLabel = $taxRate > 0 ? "GST ({$taxRateFormatted}%):" : "GST (0%):";
  ```

---

## 6. Marketing and Checkout Pricing Display

### 6.1 Marketing Pricing Cards
- **Dynamic JavaScript ([public/marketing/js/marketing.js](file:///D:/projects/ai-chatbot/public/marketing/js/marketing.js#L253-L256)):**
  Currently renders:
  ```javascript
  const gstSubtext = isFree
      ? '<span class="price-gst-subtext">(0% GST)</span>'
      : `<span class="price-gst-subtext">(incl. ${gstRateVal}% GST)</span>`;
  ```
  Must be updated to:
  ```javascript
  const gstSubtext = isFree
      ? '<span class="price-gst-subtext">(0% GST)</span>'
      : `<span class="price-gst-subtext">(+ ${gstRateVal}% GST)</span>`;
  ```
- **Static Fallbacks (`public/index.html` & `public/pricing/index.html`):**
  - Card subtext: Change `(incl. 18% GST)` to `(+ 18% GST)` (or `excl. 18% GST`).
  - Footnote disclaimer: Update footnote from:
    `* All plan prices are in INR. Applicable GST is calculated at checkout based on the configured plan tax rate.`
    To:
    `* All plan prices are in INR (exclusive of GST). Applicable GST is calculated and added at checkout based on the configured plan tax rate.`

### 6.2 Customer Checkout Modal ([public/dashboard/billing/js/billing.js](file:///D:/projects/ai-chatbot/public/dashboard/billing/js/billing.js#L941-L961))
Currently, `openCheckoutModal` displays:
- Base Amount: ₹2,117.80
- Tax Label: `Applicable Taxes (18% GST incl.):`
- Tax Amount: ₹381.20
- Total Payable: ₹2,499.00

Must be updated to display:
- Base Amount: ₹2,499.00
- Tax Label: `Applicable Taxes (18% GST):`
- Tax Amount: ₹449.82
- Total Payable: ₹2,948.82

---

## 7. Super Admin Pricing & GST Configuration

1. **Plan Configuration Interface ([public/admin/subscriptions/js/subscriptions.js](file:///D:/projects/ai-chatbot/public/admin/subscriptions/js/subscriptions.js)):**
   - The Super Admin can configure `price_inr`, `yearly_price_inr`, and `gst_rate_percent`.
   - The form input `cfgPlanGstRate` (0% to 100%) is already fully functional and updates `plans.gst_rate_percent`.
   - Label in plan list table (line 224) should change from `${rate}% GST` to `+ ${rate}% GST`.
2. **Tenant Plan Change Financial Breakdown ([tenants.js](file:///D:/projects/ai-chatbot/public/admin/tenants/js/tenants.js#L612-L615) & [detail.js](file:///D:/projects/ai-chatbot/public/admin/tenants/js/detail.js#L581-L584)):**
   - Currently shows: Base ₹2,117.80 + GST ₹381.20 = Total Plan Value ₹2,499.00.
   - Must be updated to: Base ₹2,499.00 + GST ₹449.82 = Total Plan Value ₹2,948.82.
3. **Backend Service (`AdminSubscriptionService::changeTenantPlan`):**
   - Updates `financial_breakdown` in `audit_logs` and API response to record forward GST calculation.

---

## 8. Migration Registry Warning & Safe Correction Plan

### 8.1 Findings from Step 8B
- `schema_migrations` contains 34 recorded migrations (`001` to `034`).
- Migration files `035_harmonize_plan_quotas_and_features.sql` and `036_add_dynamic_gst_configuration.sql` are present in the repository and their schema modifications are active in MySQL.
- They are **unregistered** in `schema_migrations`.
- If `php database/migrate.php migrate` is run, it will attempt to execute `036` and fail with:
  `ERROR 1060 (42S21): Duplicate column name 'gst_rate_percent'`.

### 8.2 Safe Correction Plan (To Be Approved in Step 2)
Before introducing any new migration or running the migration runner:
1. Register 035 and 036 directly into `schema_migrations`:
   ```sql
   INSERT INTO `schema_migrations` (`migration`, `executed_at`) VALUES
   ('035_harmonize_plan_quotas_and_features.sql', NOW()),
   ('036_add_dynamic_gst_configuration.sql', NOW());
   ```
2. Verify registry alignment via `php database/migrate.php status` (verifying 36 / 36 APPLIED).
3. Any new migrations created in the future will be `037+` and will run cleanly without colliding with existing columns.

---

## 9. Risks and Technical Dependencies

1. **Razorpay Amount Synchronization:**
   If `createCheckoutOrder` generates a Razorpay order for ₹2,948.82 (294,882 paise), but the checkout modal displays ₹2,499.00, or vice versa, the checkout experience will be inconsistent. Both the client modal and server order creation must use the exact same rounding:
   `tax_paise = round(base_paise * (gst_rate / 100))`
   `total_paise = base_paise + tax_paise`
2. **Yearly Plan Pricing:**
   Yearly base prices from DB: Starter ₹19,990, Pro ₹24,990, Enterprise ₹79,990.
   Under 18% GST:
   - Starter Yearly: Base ₹19,990.00 + GST ₹3,598.20 = ₹23,588.20 (2,358,820 paise).
   - Pro Yearly: Base ₹24,990.00 + GST ₹4,498.20 = ₹29,488.20 (2,948,820 paise).
   - Enterprise Yearly: Base ₹79,990.00 + GST ₹14,398.20 = ₹94,388.20 (9,438,820 paise).
3. **Automated Test Assertions:**
   The test suites (`test_step4b_dynamic_gst.js`, `test_step5_admin_plan_change.js`, `test_step7b_financial_consistency.js`, `test_step8_platform_integration_e2e.js`) currently assert the inclusive numbers (₹1,694.07, ₹2,117.80, ₹6,778.81). They will fail after the transition unless updated to assert the exclusive formulas ($B \times R / 100$ and $B + G$).

---

## 10. Recommended Implementation Sequence for Step 2

When approved to begin implementation, execute the transition in this strict order:

```mermaid
flowchart TD
    S1["1. Register Migrations 035 & 036 in schema_migrations"] --> S2
    S2["2. Update Backend Core (BillingService.php & AdminSubscriptionService.php)"] --> S3
    S3["3. Update Invoice Rendering (invoice.php label to GST (%):)"] --> S4
    S4["4. Update Frontend UI (billing.js checkout modal & plan cards)"] --> S5
    S5["5. Update Marketing Copy & Fallbacks (marketing.js, pricing/index.html, index.html)"] --> S6
    S6["6. Update Super Admin UI (tenants.js, detail.js, subscriptions.js)"] --> S7
    S7["7. Update & Run Automated Test Suites (Step 4B, 5, 7B, 8 E2E)"]
```

1. **Step 2A — Registry Closure:** Insert registration records for 035 and 036 into `schema_migrations`.
2. **Step 2B — Backend Calculation Engine:** Update `BillingService::createCheckoutOrder()` and `finalizeCapturedPayment()` to forward-calculate GST ($G = B \times R / 100$, $T = B + G$) and pass gross paise to Razorpay.
3. **Step 2C — Admin Subscription Service:** Update `AdminSubscriptionService::changeTenantPlan()` to calculate forward GST.
4. **Step 2D — Invoice Template:** Update `public/api/billing/invoice.php` tax label.
5. **Step 2E — Customer Checkout Modal & Cards:** Update `public/dashboard/billing/js/billing.js`.
6. **Step 2F — Marketing & Pricing Pages:** Update `marketing.js`, `pricing/index.html`, and `index.html` badges to `(+ 18% GST)` and update disclaimer note.
7. **Step 2G — Super Admin Financial Modals:** Update `tenants.js`, `detail.js`, and `subscriptions.js`.
8. **Step 2H — Test Suite Updates & End-to-End Verification:** Update assertions in dedicated test suites and verify all 22 suites pass.

---

## 11. Explicit Confirmation of Read-Only Audit

In strict adherence to the project constraints:
- **Zero source code files were modified.**
- **Zero database rows were modified, added, or deleted.**
- **Zero migrations were executed or registered.**
- **Zero payments or real Razorpay transactions were initiated.**
- **The existing GST-inclusive calculations remain completely intact and active.**

---

> [!IMPORTANT]
> **STOP CONDITION REACHED:** Step 1 audit is complete. Antigravity has halted all operations. No modifications will be made until you review this report and provide explicit approval to proceed with implementation.
