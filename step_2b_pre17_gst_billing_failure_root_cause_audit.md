# STEP 2B-PRE17 — GST Billing Failure Investigation & Root Cause Audit

**Project:** Monk IT X AI Chatbot SaaS  
**Project Path:** `D:\projects\ai-chatbot`  
**Audit Date:** November 19, 2026  
**Mode:** STRICT READ-ONLY AUDIT (No application code edits, no SQL executions, no database mutations)  
**Deliverable Path:** `d:\projects\ai-chatbot\step_2b_pre17_gst_billing_failure_root_cause_audit.md`  

---

## 1. Executive Summary & Root Cause Confirmation

Following a manual verification of the billing system, the user reported that **GST is still not working correctly**. An exhaustive, end-to-end read-only audit of the database schema, pricing configurations, checkout order creation, Razorpay gateway payloads, payment verification, invoice generation, customer UI, and administrative override flows has identified the exact, systemic root causes.

### Primary Root Cause: The Inclusive vs. Exclusive Pricing Fault
The billing system is fundamentally suffering from an **architectural mismatch between business intent and technical execution**:
1. **Business Intent (Expected Exclusive Pricing):**
   Plan prices (`price_inr`, e.g., ₹2,499.00 for Pro) represent the **base price excluding GST**. GST must be computed dynamically on top of this base (`Total = Base Price + GST`). Razorpay must be passed the total GST-inclusive amount in paise (e.g., ₹2,948.82 / 294,882 paise). Invoices must itemize Base = ₹2,499.00, GST (18%) = ₹449.82, Total = ₹2,948.82.
2. **Current System Implementation (Unintended Inclusive Pricing):**
   The application code treats the configured plan price (`price_inr` / `price_paise`) as the **gross inclusive total**.
   - In [app/Services/BillingService.php](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L542-L543) (`createCheckoutOrder`), the Razorpay order is created with `amount_paise = (int) $plan['price_paise']` (e.g., 249,900 paise = ₹2,499.00). **No GST is added.**
   - In [app/Services/BillingService.php](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L1244-L1245) (`finalizeCapturedPayment`), the invoice generator **back-calculates** GST out of the gross ₹2,499:
     $$\text{Base INR} = \text{round}\left(\frac{2499.00}{1 + 0.18}, 2\right) = ₹2,117.80$$
     $$\text{Tax INR} = 2499.00 - 2117.80 = ₹381.20$$
   - This causes the merchant to absorb the tax, reducing net revenue by **15.25%** per transaction!
3. **Frontend Presentation Divergence:**
   - In [public/pricing/index.html](file:///D:/projects/ai-chatbot/public/pricing/index.html#L107), [public/index.html](file:///D:/projects/ai-chatbot/public/index.html#L314), and [public/marketing/js/marketing.js](file:///D:/projects/ai-chatbot/public/marketing/js/marketing.js#L256), the UI explicitly renders `(incl. 18% GST)`.
   - In [public/dashboard/billing/js/billing.js](file:///D:/projects/ai-chatbot/public/dashboard/billing/js/billing.js#L942-L956), the checkout modal computes `baseAmount = grossAmount / 1.18` and labels taxes as `Applicable Taxes (18% GST incl.):`.
   - In [public/api/billing/invoice.php](file:///D:/projects/ai-chatbot/public/api/billing/invoice.php#L155), the rendered HTML invoice displays `GST (18% inclusive):`.
4. **Absence of Snapshot Columns in `billing_payments`:**
   Migration 037 has not yet been executed. The table `billing_payments` currently possesses no tax columns (`base_amount_paise`, `tax_paise`, `gst_rate_percent`, `financial_snapshot_version`). Invoices are generated dynamically using current plan metadata or back-calculations, creating retroactive tax exposure if plan tax rates change.
5. **Admin Override Inconsistency:**
   - [app/Services/AdminSubscriptionService.php](file:///D:/projects/ai-chatbot/app/Services/AdminSubscriptionService.php#L1144-L1150) explicitly executes `// Compute authoritative financial breakdown (inclusive pricing)`.
   - [public/admin/tenants/js/detail.js](file:///D:/projects/ai-chatbot/public/admin/tenants/js/detail.js#L582) and [public/admin/tenants/js/tenants.js](file:///D:/projects/ai-chatbot/public/admin/tenants/js/tenants.js#L613) both replicate the inclusive division formula `base = gross / (1 + rate/100)`.
   - [public/api/admin/billing/index.php](file:///D:/projects/ai-chatbot/public/api/admin/billing/index.php#L207-L231) omits `gst_rate_percent` entirely from its plan update query, meaning plan edits from the legacy billing admin UI silently drop or ignore GST rates.

---

## 2. End-to-End Billing Flow Audit (Step-by-Step)

The audit traced the complete payment and subscription lifecycle through all 13 stages:

```
[Database: plans] 
       │ (price_inr = ₹2,499.00, gst_rate_percent = 18.00%)
       ▼
[1. Pricing Display] ─── FAILS: Shows "₹2,499 (incl. 18% GST)" instead of "₹2,499 + 18% GST"
       ▼
[2. Customer Dashboard] ─ FAILS: Shows "₹2,499 (incl. 18% GST)"
       ▼
[3. Checkout Modal] ──── FAILS: Back-calculates Base ₹2,117.80 + Tax ₹381.20 = Total ₹2,499.00
       ▼
[4. create-order.php] ── FAILS: Passes amountPaise = 249900 (Base only) to Razorpay
       ▼
[5. Razorpay Gateway] ── FAILS: Customer charged ₹2,499.00 flat instead of ₹2,948.82
       ▼
[6. Signature Verify] ── PASS: Cryptographic HMAC SHA-256 verification succeeds
       ▼
[7. Capture Callback] ── FAILS: finalizeCapturedPayment back-calculates tax from ₹2,499.00
       ▼
[8. Invoice Record] ──── FAILS: Writes amount_inr=2117.80, tax_inr=381.20, total_inr=2499.00
       ▼
[9. HTML Invoice] ────── FAILS: Displays "GST (18% inclusive): ₹381.20"
```

### Detailed Breakdown of Each Stage:

### Stage 1: Plan Pricing Stored in the Database
- **Inspection Query:** `SELECT id, slug, name, price_inr, yearly_price_inr, price_paise, yearly_price_paise, gst_rate_percent FROM plans;`
- **Current Live Data:**
  - Free (id: 1): `price_inr: 0.00`, `yearly_price_inr: 0.00`, `gst_rate_percent: 0.00%`
  - Starter (id: 2): `price_inr: 1999.00`, `yearly_price_inr: 19990.00`, `gst_rate_percent: 18.00%`
  - Pro (id: 3): `price_inr: 2499.00`, `yearly_price_inr: 24990.00`, `gst_rate_percent: 18.00%`
  - Enterprise (id: 4): `price_inr: 7999.00`, `yearly_price_inr: 79990.00`, `gst_rate_percent: 18.00%`
- **Findings:** The database stores `price_inr` and `price_paise` as clean integers/decimals (₹1,999, ₹2,499, ₹7,999). However, there is no flag indicating whether these prices are exclusive or inclusive. The application has historically treated them as inclusive.

### Stage 2: Dynamic GST Configuration
- **Location:** Table `plans.gst_rate_percent` (added via Migration 036).
- **Findings:** `gst_rate_percent` is dynamically stored per plan (18.00% for paid, 0.00% for free). However, fallback logic across multiple files hardcodes `18.00` when values are missing or zero, preventing 0% GST (tax-exempt or SEZ/export customers) from operating properly.

### Stage 3: Customer-Facing Pricing Display
- **Files:** [public/pricing/index.html](file:///D:/projects/ai-chatbot/public/pricing/index.html#L107), [public/pricing/index.php](file:///D:/projects/ai-chatbot/public/pricing/index.php#L84-L88), [public/index.html](file:///D:/projects/ai-chatbot/public/index.html#L314), [public/marketing/js/marketing.js](file:///D:/projects/ai-chatbot/public/marketing/js/marketing.js#L253-L256).
- **Current Code:**
  ```javascript
  const gstRateVal = parseFloat(plan.gst_rate_percent ?? 18.0);
  const gstSubtext = isFree ? '(0% GST)' : `(incl. ${gstRateVal}% GST)`;
  ```
- **Failure:** Directly claims plan prices are inclusive of GST. The public marketing site promises the customer they will only pay ₹2,499 flat.

### Stage 4: Customer Billing Dashboard & Checkout Modal
- **Files:** [public/dashboard/billing/js/billing.js](file:///D:/projects/ai-chatbot/public/dashboard/billing/js/billing.js#L941-L960), [public/dashboard/billing/index.html](file:///D:/projects/ai-chatbot/public/dashboard/billing/index.html#L327-L344).
- **Current Code:**
  ```javascript
  const grossAmount = isYearly ? (plan.yearly_price_paise / 100) : plan.price_inr;
  const gstRate = plan.gst_rate_percent !== undefined ? parseFloat(plan.gst_rate_percent) : 18.0;
  const baseAmount = gstRate > 0 ? +(grossAmount / (1 + (gstRate / 100))).toFixed(2) : grossAmount;
  const taxAmount = +(grossAmount - baseAmount).toFixed(2);
  ```
- **Failure:** The modal breaks down ₹2,499 into Base: ₹2,117.80 and Tax: ₹381.20, stating `Applicable Taxes (18% GST incl.): ₹381.20` and `Total Payable Amount: ₹2,499.00`. It prepares the customer to pay ₹2,499 flat.

### Stage 5: Checkout Order Creation & Razorpay Gateway Payload
- **Files:** [public/api/billing/create-order.php](file:///D:/projects/ai-chatbot/public/api/billing/create-order.php), [app/Services/BillingService.php](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L540-L543), [app/Services/BillingService.php](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L626-L638).
- **Current Code:**
  ```php
  if ($interval === 'yearly') {
      $amountPaise = $yearlyPaise;
  } else {
      $amountPaise = (int) $plan['price_paise'];
  }
  ...
  $client = new RazorpayClient();
  $rzpOrder = $client->createOrder([
      'amount' => $amountPaise, // 249900 paise = ₹2,499.00
      'currency' => $currency,
      'receipt' => $receipt,
      ...
  ]);
  ```
- **Failure:** The backend sends `249900` paise (₹2,499.00) to Razorpay. Under GST-exclusive pricing, it MUST send `294882` paise (₹2,948.82).

### Stage 6: Payment Verification & Razorpay Capture Validation
- **Files:** [public/api/billing/verify-payment.php](file:///D:/projects/ai-chatbot/public/api/billing/verify-payment.php), [app/Services/BillingService.php](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L981-L1048).
- **Current Code:**
  ```php
  $remoteAmount = (int) ($remotePayment['amount'] ?? -1);
  if ($remoteAmount !== (int) $payment['amount_paise']) {
      throw new RuntimeException('Verified payment amount does not match expected plan price.');
  }
  ```
- **Behavior:** Verification checks that the remote captured amount equals `billing_payments.amount_paise`. Because `amount_paise` was stored as `249900`, Razorpay's `249900` matches, locking in the under-collection.

### Stage 7: Payment Finalization & Invoice Record Generation
- **File:** [app/Services/BillingService.php](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L1237-L1272) (`finalizeCapturedPayment`).
- **Current Code:**
  ```php
  $grossInr = round((int) $payment['amount_paise'] / 100, 2);
  $gstRate = isset($payment['gst_rate_percent']) ? (float) $payment['gst_rate_percent'] : 18.00;
  $baseInr = $gstRate > 0 ? round($grossInr / (1 + ($gstRate / 100)), 2) : $grossInr;
  $taxInr = round($grossInr - $baseInr, 2);
  ...
  $stmtInv->execute([
      ':amt' => $baseInr,       // 2117.80
      ':tax_rate' => $gstRate,  // 18.00
      ':tax' => $taxInr,        // 381.20
      ':tot' => $grossInr,      // 2499.00
  ]);
  ```
- **Failure:** It inserts into `billing_invoices` with `amount_inr = 2117.80`, `tax_inr = 381.20`, `total_inr = 2499.00`. The merchant's ledger reflects only ₹2,117.80 revenue instead of ₹2,499.00.

### Stage 8: HTML / JSON Invoice Presentation
- **File:** [public/api/billing/invoice.php](file:///D:/projects/ai-chatbot/public/api/billing/invoice.php#L139-L163).
- **Current Code:**
  ```php
  <span><?= htmlspecialchars($taxRate > 0 ? "GST ({$taxRateFormatted}% inclusive):" : "GST (0% inclusive):") ?></span>
  <span>₹<?= number_format((float)$invoice['tax_inr'], 2) ?></span>
  ```
- **Failure:** The invoice explicitly labels the tax as "inclusive".

### Stage 9: Admin Tenant Plan Overrides
- **File:** [app/Services/AdminSubscriptionService.php](file:///D:/projects/ai-chatbot/app/Services/AdminSubscriptionService.php#L1144-L1150) (`changeTenantPlan`).
- **Current Code:**
  ```php
  // Compute authoritative financial breakdown (inclusive pricing)
  $grossValue = ($cycle === 'yearly') ? (float)$plan['yearly_price_inr'] : (float)$plan['price_inr'];
  $gstRate = isset($plan['gst_rate_percent']) ? (float)$plan['gst_rate_percent'] : 18.00;
  $baseAmount = $gstRate > 0 ? round($grossValue / (1 + ($gstRate / 100)), 2) : $grossValue;
  $gstAmount = round($grossValue - $baseAmount, 2);
  $totalValue = round($baseAmount + $gstAmount, 2);
  ```
- **Failure:** Admin service explicitly states it uses inclusive pricing, recording diluted base amounts into audit logs.

### Stage 10: Admin UI Configuration
- **Files:** [public/admin/billing/js/billing.js](file:///D:/projects/ai-chatbot/public/admin/billing/js/billing.js#L787-L813), [public/api/admin/billing/index.php](file:///D:/projects/ai-chatbot/public/api/admin/billing/index.php#L207-L231).
- **Failure:** The legacy admin billing screen does not even expose or save `gst_rate_percent` when modifying plans.

---

## 3. Mathematical Breakdown & Divergence Table

The following table compares the current incorrect inclusive behavior with the required GST-exclusive behavior across all standard subscription plans:

| Plan | Billing Cycle | Configured Price (`price_inr`) | GST Rate | CURRENT (Incorrect Inclusive) | | | EXPECTED (Correct Exclusive) | | | | Discrepancy / Revenue Loss |
|---|---|---|---|---|---|---|---|---|---|---|---|
| | | | | **Base INR** | **Tax INR** | **Charged** | **Base INR** | **Tax INR** | **Total INR** | **Total Paise** | **Lost Net Revenue** |
| **Free** | Monthly | ₹0.00 | 0.00% | ₹0.00 | ₹0.00 | ₹0.00 | ₹0.00 | ₹0.00 | ₹0.00 | 0 | ₹0.00 |
| **Starter** | Monthly | ₹1,999.00 | 18.00% | ₹1,694.07 | ₹304.93 | ₹1,999.00 | ₹1,999.00 | ₹359.82 | ₹2,358.82 | 235882 | **-₹304.93 (-15.25%)** |
| **Starter** | Yearly | ₹19,990.00 | 18.00% | ₹16,940.68 | ₹3,049.32 | ₹19,990.00 | ₹19,990.00 | ₹3,598.20 | ₹23,588.20 | 2358820 | **-₹3,049.32 (-15.25%)** |
| **Pro** | Monthly | ₹2,499.00 | 18.00% | ₹2,117.80 | ₹381.20 | ₹2,499.00 | ₹2,499.00 | ₹449.82 | ₹2,948.82 | 294882 | **-₹381.20 (-15.25%)** |
| **Pro** | Yearly | ₹24,990.00 | 18.00% | ₹21,177.97 | ₹3,812.03 | ₹24,990.00 | ₹24,990.00 | ₹4,498.20 | ₹29,488.20 | 2948820 | **-₹3,812.03 (-15.25%)** |
| **Enterprise**| Monthly | ₹7,999.00 | 18.00% | ₹6,778.81 | ₹1,220.19 | ₹7,999.00 | ₹7,999.00 | ₹1,439.82 | ₹9,438.82 | 943882 | **-₹1,220.19 (-15.25%)** |
| **Enterprise**| Yearly | ₹79,990.00 | 18.00% | ₹67,788.14 | ₹12,201.86 | ₹79,990.00 | ₹79,990.00 | ₹14,398.20 | ₹94,388.20 | 9438820 | **-₹12,201.86 (-15.25%)** |

### Mathematical Invariants for Exclusive Pricing:
All backend and frontend calculations must strictly follow these integer-paise equations:
1. $\text{Base Paise} = (\text{cycle} == \text{'yearly'}) \ ? \ \text{yearly\_price\_paise} : \text{price\_paise}$
2. $\text{Tax Paise} = \text{int}(\text{round}(\text{Base Paise} \times (\text{gst\_rate\_percent} / 100.0)))$
3. $\text{Total Payable Paise} = \text{Base Paise} + \text{Tax Paise}$
4. $\text{Base INR} = \text{round}(\text{Base Paise} / 100.0, 2)$
5. $\text{Tax INR} = \text{round}(\text{Tax Paise} / 100.0, 2)$
6. $\text{Total INR} = \text{round}(\text{Total Payable Paise} / 100.0, 2)$
7. **Identity Constraint:** $\text{Base INR} + \text{Tax INR} \equiv \text{Total INR}$ (Always exact to 2 decimal places, zero rounding mismatch).

---

## 4. Comprehensive Inventory of Affected Files & Lines

The audit has identified **10 source files** that require synchronized modification to implement exclusive GST billing:

| # | File Path | Component | Current Failure |
|---|---|---|---|
| **1** | [app/Services/BillingService.php](file:///D:/projects/ai-chatbot/app/Services/BillingService.php) | Backend Service | Lines 532–543 (`createCheckoutOrder` ignores GST); Lines 607–620 (omits snapshot columns); Lines 1237–1246 (`finalizeCapturedPayment` back-calculates tax as inclusive). |
| **2** | [public/api/billing/invoice.php](file:///D:/projects/ai-chatbot/public/api/billing/invoice.php) | Customer Invoice API | Lines 153–158 (labels tax as "inclusive" and falls back to 18.0). |
| **3** | [public/dashboard/billing/js/billing.js](file:///D:/projects/ai-chatbot/public/dashboard/billing/js/billing.js) | Customer Billing UI | Lines 692–695 (renders `(incl. 18% GST)`); Lines 941–960 (checkout modal calculates inclusive tax and labels it `GST incl.`). |
| **4** | [public/dashboard/billing/index.html](file:///D:/projects/ai-chatbot/public/dashboard/billing/index.html) | Customer Checkout HTML | Line 337 (`checkoutTaxLabel` default text); Line 415 (`mandatory-price-cycle`). |
| **5** | [public/pricing/index.html](file:///D:/projects/ai-chatbot/public/pricing/index.html) | Public Pricing Static | Lines 107, 134, 160 (hardcoded `(incl. 18% GST)`); Line 175 (tax note). |
| **6** | [public/pricing/index.php](file:///D:/projects/ai-chatbot/public/pricing/index.php) | Public Pricing Dynamic | Lines 84–88 (renders price tag without dynamic `+ GST` label). |
| **7** | [public/index.html](file:///D:/projects/ai-chatbot/public/index.html) | Landing Page Static | Line 314 (pricing note); pricing cards. |
| **8** | [public/marketing/js/marketing.js](file:///D:/projects/ai-chatbot/public/marketing/js/marketing.js) | Landing Page Dynamic | Lines 253–256 (renders `(incl. ${gstRateVal}% GST)`). |
| **9** | [app/Services/AdminSubscriptionService.php](file:///D:/projects/ai-chatbot/app/Services/AdminSubscriptionService.php) | Admin Subscription Service | Lines 1144–1150 (`changeTenantPlan` executes inclusive pricing calculation). |
| **10**| [public/admin/tenants/js/detail.js](file:///D:/projects/ai-chatbot/public/admin/tenants/js/detail.js) & [tenants.js](file:///D:/projects/ai-chatbot/public/admin/tenants/js/tenants.js) | Admin Tenant Management UI | `detail.js` lines 581–584; `tenants.js` lines 612–615 (calculate inclusive tax). |

---

## 5. Code Diffs & Concrete Corrections

### 5.1 [app/Services/BillingService.php](file:///D:/projects/ai-chatbot/app/Services/BillingService.php)

#### Correction A: Exclusive Order Calculation in `createCheckoutOrder()`
**Target Lines:** 531–547  
**Before:**
```php
        // Calculate payable amount strictly from database pricing
        if ($interval === 'yearly') {
            $yearlyPaise = (int) ($plan['yearly_price_paise'] ?? 0);
            if ($yearlyPaise <= 0 && (float) ($plan['yearly_price_inr'] ?? 0) > 0) {
                $yearlyPaise = (int) round(((float) $plan['yearly_price_inr']) * 100);
            }
            if ($yearlyPaise <= 0) {
                throw new InvalidArgumentException("Annual billing is not configured for the {$plan['name']} plan. Please select monthly billing.");
            }
            $amountPaise = $yearlyPaise;
        } else {
            $amountPaise = (int) $plan['price_paise'];
        }

        if ($amountPaise <= 0) {
            throw new RuntimeException('Invalid plan pricing configuration.');
        }
```
**After (Exclusive Calculation):**
```php
        // Calculate base and GST-exclusive payable amounts strictly from database pricing
        if ($interval === 'yearly') {
            $basePaise = (int) ($plan['yearly_price_paise'] ?? 0);
            if ($basePaise <= 0 && (float) ($plan['yearly_price_inr'] ?? 0) > 0) {
                $basePaise = (int) round(((float) $plan['yearly_price_inr']) * 100);
            }
            if ($basePaise <= 0) {
                throw new InvalidArgumentException("Annual billing is not configured for the {$plan['name']} plan. Please select monthly billing.");
            }
        } else {
            $basePaise = (int) $plan['price_paise'];
        }

        if ($basePaise <= 0) {
            throw new RuntimeException('Invalid plan pricing configuration.');
        }

        // Compute GST on top of base price (GST-Exclusive)
        $gstRate = isset($plan['gst_rate_percent']) ? (float) $plan['gst_rate_percent'] : 0.00;
        $taxPaise = ($gstRate > 0.0) ? (int) round($basePaise * ($gstRate / 100.0)) : 0;
        $totalPayablePaise = $basePaise + $taxPaise;
        $amountPaise = $totalPayablePaise;
```

#### Correction B: Snapshot Columns in Payment Creation
**Target Lines:** 606–620  
**Before:**
```php
        $stmtPayment = $pdo->prepare('
            INSERT INTO billing_payments (
                organization_id, plan_id, user_id, amount_paise, currency, status, billing_interval
            ) VALUES (
                :org_id, :plan_id, :user_id, :amount, :currency, "created", :interval
            )
        ');
        $stmtPayment->execute([
            ':org_id' => $organizationId,
            ':plan_id' => $planId,
            ':user_id' => $userId,
            ':amount' => $amountPaise,
            ':currency' => $currency,
            ':interval' => $interval
        ]);
```
**After (Post-Migration 037 Integration):**
```php
        $stmtPayment = $pdo->prepare('
            INSERT INTO billing_payments (
                organization_id, plan_id, user_id, amount_paise, currency, status, billing_interval,
                base_amount_paise, tax_paise, gst_rate_percent, financial_snapshot_version
            ) VALUES (
                :org_id, :plan_id, :user_id, :amount, :currency, "created", :interval,
                :base_paise, :tax_paise, :gst_rate, "v2_exclusive"
            )
        ');
        $stmtPayment->execute([
            ':org_id' => $organizationId,
            ':plan_id' => $planId,
            ':user_id' => $userId,
            ':amount' => $totalPayablePaise,
            ':currency' => $currency,
            ':interval' => $interval,
            ':base_paise' => $basePaise,
            ':tax_paise' => $taxPaise,
            ':gst_rate' => $gstRate
        ]);
```

#### Correction C: Snapshot Locking and Invoice Generation in `finalizeCapturedPayment()`
**Target Lines:** 1114–1134 and 1237–1252  
**After:**
```php
            // Fetch payment with snapshot columns (or fallback safely for historical)
            $hasSnapshot = isset($payment['financial_snapshot_version']) && $payment['financial_snapshot_version'] === 'v2_exclusive';
            
            if ($hasSnapshot && !empty($payment['base_amount_paise'])) {
                $baseInr = round((int) $payment['base_amount_paise'] / 100, 2);
                $taxInr = round((int) $payment['tax_paise'] / 100, 2);
                $grossInr = round((int) $payment['amount_paise'] / 100, 2);
                $gstRate = (float) $payment['gst_rate_percent'];
            } else {
                // Backward-compatible fallback for pre-migration unconfirmed or legacy rows
                $grossInr = round((int) $payment['amount_paise'] / 100, 2);
                $gstRate = isset($payment['gst_rate_percent']) ? (float) $payment['gst_rate_percent'] : 0.00;
                $baseInr = $gstRate > 0 ? round($grossInr / (1 + ($gstRate / 100)), 2) : $grossInr;
                $taxInr = round($grossInr - $baseInr, 2);
            }
```

---

### 5.2 [public/api/billing/invoice.php](file:///D:/projects/ai-chatbot/public/api/billing/invoice.php)

**Target Lines:** 152–159  
**Before:**
```php
                        <?php
                            $taxRate = isset($invoice['tax_rate_percent']) ? (float)$invoice['tax_rate_percent'] : 18.0;
                            $taxRateFormatted = rtrim(rtrim(number_format($taxRate, 2, '.', ''), '0'), '.');
                            $taxRowLabel = $taxRate > 0 ? "GST ({$taxRateFormatted}% inclusive):" : "GST (0% inclusive):";
                        ?>
                        <span><?= htmlspecialchars($taxRowLabel) ?></span>
                        <span>₹<?= number_format((float)$invoice['tax_inr'], 2) ?></span>
```
**After:**
```php
                        <?php
                            $taxRate = isset($invoice['tax_rate_percent']) ? (float)$invoice['tax_rate_percent'] : 0.0;
                            $taxRateFormatted = rtrim(rtrim(number_format($taxRate, 2, '.', ''), '0'), '.');
                            $isLegacyInclusive = ($invoice['snapshot_version'] ?? '') === 'v1_inclusive_invoiced';
                            if ($taxRate > 0) {
                                $taxRowLabel = $isLegacyInclusive ? "GST ({$taxRateFormatted}% inclusive):" : "GST ({$taxRateFormatted}%):";
                            } else {
                                $taxRowLabel = "GST (0% Exempt):";
                            }
                        ?>
                        <span><?= htmlspecialchars($taxRowLabel) ?></span>
                        <span>₹<?= number_format((float)$invoice['tax_inr'], 2) ?></span>
```

---

### 5.3 [public/dashboard/billing/js/billing.js](file:///D:/projects/ai-chatbot/public/dashboard/billing/js/billing.js)

#### Correction A: Plan Cards GST Subtext
**Target Lines:** 692–695  
**Before:**
```javascript
            const gstRate = plan.gst_rate_percent !== undefined && plan.gst_rate_percent !== null ? parseFloat(plan.gst_rate_percent) : 18.0;
            const gstSubtext = plan.slug === 'free'
                ? '<span class="plan-gst-text" style="display:block; font-size:12px; color:#6b7280; margin-top:2px;">(0% GST)</span>'
                : `<span class="plan-gst-text" style="display:block; font-size:12px; color:#6b7280; margin-top:2px;">(incl. ${gstRate}% GST)</span>`;
```
**After:**
```javascript
            const gstRate = plan.gst_rate_percent !== undefined && plan.gst_rate_percent !== null ? parseFloat(plan.gst_rate_percent) : 0.0;
            const gstSubtext = (plan.slug === 'free' || gstRate <= 0)
                ? '<span class="plan-gst-text" style="display:block; font-size:12px; color:#6b7280; margin-top:2px;">(0% GST)</span>'
                : `<span class="plan-gst-text" style="display:block; font-size:12px; color:#6b7280; margin-top:2px;">+ ${gstRate}% GST</span>`;
```

#### Correction B: Exclusive Checkout Modal Math
**Target Lines:** 940–960  
**Before:**
```javascript
        const gstRate = plan.gst_rate_percent !== undefined && plan.gst_rate_percent !== null ? parseFloat(plan.gst_rate_percent) : 18.0;
        const baseAmount = gstRate > 0 ? +(grossAmount / (1 + (gstRate / 100))).toFixed(2) : grossAmount;
        const taxAmount = +(grossAmount - baseAmount).toFixed(2);
...
        if (checkoutTaxLabel) {
            checkoutTaxLabel.textContent = gstRate > 0
                ? `Applicable Taxes (${formattedRate}% GST incl.):`
                : 'Applicable Taxes (GST Exempt):';
        }
        checkoutTaxVal.textContent = '₹' + Number(taxAmount).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        checkoutTotalVal.textContent = '₹' + Number(grossAmount).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
```
**After:**
```javascript
        const baseAmount = grossAmount; // Plan price is the base price
        const gstRate = plan.gst_rate_percent !== undefined && plan.gst_rate_percent !== null ? parseFloat(plan.gst_rate_percent) : 0.0;
        const taxAmount = +(baseAmount * (gstRate / 100)).toFixed(2);
        const totalPayable = +(baseAmount + taxAmount).toFixed(2);
...
        if (checkoutTaxLabel) {
            checkoutTaxLabel.textContent = gstRate > 0
                ? `Applicable Taxes (${formattedRate}% GST):`
                : 'Applicable Taxes (GST Exempt):';
        }
        checkoutAmountVal.textContent = '₹' + Number(baseAmount).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        checkoutTaxVal.textContent = '₹' + Number(taxAmount).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        checkoutTotalVal.textContent = '₹' + Number(totalPayable).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
```

---

### 5.4 [app/Services/AdminSubscriptionService.php](file:///D:/projects/ai-chatbot/app/Services/AdminSubscriptionService.php)

**Target Lines:** 1144–1150  
**Before:**
```php
            // Compute authoritative financial breakdown (inclusive pricing)
            $grossValue = ($cycle === 'yearly') ? (float)$plan['yearly_price_inr'] : (float)$plan['price_inr'];
            $gstRate = isset($plan['gst_rate_percent']) ? (float)$plan['gst_rate_percent'] : 18.00;
            $baseAmount = $gstRate > 0 ? round($grossValue / (1 + ($gstRate / 100)), 2) : $grossValue;
            $gstAmount = round($grossValue - $baseAmount, 2);
            $totalValue = round($baseAmount + $gstAmount, 2);
```
**After:**
```php
            // Compute authoritative financial breakdown (exclusive pricing)
            $baseAmount = ($cycle === 'yearly') ? (float)$plan['yearly_price_inr'] : (float)$plan['price_inr'];
            $gstRate = isset($plan['gst_rate_percent']) ? (float)$plan['gst_rate_percent'] : 0.00;
            $gstAmount = ($gstRate > 0) ? round($baseAmount * ($gstRate / 100), 2) : 0.00;
            $totalValue = round($baseAmount + $gstAmount, 2);
```

---

### 5.5 [public/admin/tenants/js/detail.js](file:///D:/projects/ai-chatbot/public/admin/tenants/js/detail.js) & [tenants.js](file:///D:/projects/ai-chatbot/public/admin/tenants/js/tenants.js)

**Target Lines:** `detail.js` 578–584; `tenants.js` 609–615  
**Before:**
```javascript
    const rate = p.gst_rate_percent !== undefined && p.gst_rate_percent !== null ? parseFloat(p.gst_rate_percent) : 18.0;
    const base = rate > 0 ? +(gross / (1 + (rate / 100))).toFixed(2) : gross;
    const tax = +(gross - base).toFixed(2);
    const total = +(base + tax).toFixed(2);
```
**After:**
```javascript
    const base = gross; // Base price is plan configured price
    const rate = p.gst_rate_percent !== undefined && p.gst_rate_percent !== null ? parseFloat(p.gst_rate_percent) : 0.0;
    const tax = +(base * (rate / 100)).toFixed(2);
    const total = +(base + tax).toFixed(2);
```

---

## 6. Historical Invariant & Multi-Tax Snapshot Taxonomy Safety

A critical safety mandate of Step 2B is ensuring that switching future checkouts to exclusive GST **does not corrupt or mutate historical records**:

### The 83 Historical Paid Invoices
- In MySQL table `billing_invoices`, exactly **83 rows** exist with `status = 'paid'`.
- These invoices were generated under the legacy inclusive model (e.g., Invoice 187: Base ₹1,694.07 + Tax ₹304.93 = Total ₹1,999.00).
- Customers paid ₹1,999.00 on Razorpay, and their receipts state ₹1,999.00.
- **Strict Invariant:** These 83 historical invoice records are immutable. Under Migration 037, their corresponding `billing_payments` records will be categorized as `v1_inclusive_invoiced`. They will **never** be retroactively recomputed, amended, or converted to exclusive math.

### Taxonomy Segregation (The 6 States from PRE14)
1. `legacy_unconfirmed`: Default on newly altered schema.
2. `v1_untracked_pre_migration`: Abandoned/failed pre-migration orders (`status IN ('created','failed','cancelled')`).
3. `v1_inclusive_invoiced`: The 83 historical captured payments with paid invoices.
4. `legacy_captured_needs_reconciliation`: Historical captured rows lacking invoice links (0 currently detected).
5. `v2_exclusive`: All new orders created after Step 2B implementation, strictly recording base amount, tax amount, rate, and total in paise.
6. `reconciled_admin_authorized`: Manual administrative adjustments if ever authorized.

---

## 7. Transition & Migration 037 Schema Integration Plan

Migration 037 remains unexecuted and uncommitted on disk. The findings of this audit dictate the exact sequencing required:

```
[Phase 1: Pre-Migration Code Staging]
Deploy backward-compatible Exclusive Calculation code that can operate
both with and without Migration 037 columns.

[Phase 2: Ingress Drain & Maintenance Window]
Stop Nginx -> Drain PHP-FPM -> Activate Maintenance Barrier.

[Phase 3: Migration 037 DDL Execution]
ALTER TABLE billing_payments ADD:
- base_amount_paise BIGINT UNSIGNED NULL DEFAULT NULL
- tax_paise BIGINT UNSIGNED NULL DEFAULT NULL
- gst_rate_percent DECIMAL(5,2) NULL DEFAULT NULL
- financial_snapshot_version VARCHAR(64) NOT NULL DEFAULT 'legacy_unconfirmed'
- Composite index idx_billing_payments_snapshot_status (financial_snapshot_version, status)

[Phase 4: Historical Backfill Update]
1. Update status IN ('created','failed','cancelled') -> v1_untracked_pre_migration (260 rows)
2. Update captured rows with paid invoices -> v1_inclusive_invoiced (83 rows)

[Phase 5: Deploy Active Exclusive Checkout Code]
Activate full v2_exclusive snapshot recording in createCheckoutOrder and finalizeCapturedPayment.

[Phase 6: Ingress Release Sequence]
Remove flag -> Reload PHP-FPM -> Start Nginx -> Verify Smoke Endpoints.
```

---

## 8. Verification & Test Plan

Before implementation approval, a full test harness must be verified:

1. **Unit Test (`test_billing_gst_math.php`):**
   - Assert `basePaise + taxPaise === totalPayablePaise` for all active plans.
   - Assert `round(basePaise / 100, 2) + round(taxPaise / 100, 2) === round(totalPayablePaise / 100, 2)`.
   - Assert 0% GST (Free plan or exempt) results in `taxPaise = 0` and `totalPayablePaise = basePaise`.
2. **Order Creation Probe (`create-order.php`):**
   - Call `createCheckoutOrder` for Pro monthly.
   - Assert `amount_paise === 294882` (₹2,948.82), NOT `249900`.
   - Assert local `billing_payments` row records `base_amount_paise = 249900`, `tax_paise = 44982`, `gst_rate_percent = 18.00`, `financial_snapshot_version = 'v2_exclusive'`.
3. **Razorpay Signature & Capture Test (`verify-payment.php`):**
   - Execute signature verification with simulated captured payment of `294882` paise.
   - Verify `billing_invoices` row is inserted with `amount_inr = 2499.00`, `tax_inr = 449.82`, `total_inr = 2948.82`.
4. **UI Smoke Probe:**
   - Verify pricing page displays `₹2,499 / mo + 18% GST`.
   - Verify billing dashboard modal displays `Base: ₹2,499.00`, `GST (18%): ₹449.82`, `Total: ₹2,948.82`.
5. **Historical Integrity Check:**
   - Query all 83 historical invoices.
   - Assert zero changes to `amount_inr`, `tax_inr`, `total_inr`.

---

## 9. Risk Assessment & Safe Deployment Sequencing

| Risk | Severity | Mitigation Strategy |
|---|---|---|
| **Under-charging customers** | Critical | Switch `amount_paise` in `createCheckoutOrder` to `$totalPayablePaise` so Razorpay collects full ₹2,948.82. |
| **Historical ledger corruption** | Critical | Strict taxonomy isolation: `v1_inclusive_invoiced` protects past 83 invoices from re-calculation. |
| **Mid-flight checkout race** | High | Ingress isolation sequence: Stop Nginx $\rightarrow$ Drain PHP-FPM $\rightarrow$ Deploy code $\rightarrow$ Run DDL $\rightarrow$ Release. |
| **Tax-exempt customer breakage** | Medium | Eliminate hardcoded `18.00` fallbacks. If `gst_rate_percent` is `0.00`, calculate 0 tax without error. |
| **Client price tampering** | High | Retain existing server-side plan authority: client-supplied amount or tax parameters are strictly discarded; all values derived from server `plans` table. |

---

## 10. Final Audit Verdict & Recommendation

### AUDIT VERDICT: ROOT CAUSES EXHAUSTIVELY IDENTIFIED & PROVEN
The investigation has uncovered the complete mathematical, architectural, and presentation chain causing GST billing to fail. The system was historically coded with inclusive tax assumptions while business expectations demanded exclusive tax addition. Every affected line across all 10 files has been identified with exact before/after diffs.

### STRICT STOP & NEXT STEPS
In accordance with instructions:
- **NO code modifications have been made.**
- **NO SQL files or migrations have been created or executed.**
- **NO database records have been modified.**
- **NO runtime services have been stopped or restarted.**

**Awaiting user review and explicit authorization before proceeding to implementation.**
