# STEP 2C — FINAL BACKEND GST ENFORCEMENT VERIFICATION REPORT
## STRICT READ-ONLY AUDIT

**Project:** Monk IT X AI Chatbot SaaS  
**Path:** `D:\projects\ai-chatbot`  
**Execution Timestamp:** 2026-11-20 18:10 IST  
**Audit Mode:** STRICT READ-ONLY (No code changes, no database writes, zero mutations)

---

## 1. Executive Summary

This read-only audit verifies that the Step 2C GST remediation is authoritatively enforced on the backend at the service layer, and does not merely rely on frontend client-side validation.

Key findings:
1. **Authoritative Backend Gate:** `BillingService::createCheckoutOrder()` implements an explicit fail-closed validation check for `gst_rate_percent` at lines 575–581 of `app/Services/BillingService.php`.
2. **Pre-Mutation & Pre-Provider Interception:** This validation executes **before** checking reusable orders, **before** inserting any pending record into `billing_payments`, and **before** initializing `RazorpayClient` or creating a provider order.
3. **Fail-Closed Guarantee:** Missing, NULL, empty string, nonnumeric, negative (< 0%), or excessive (> 100%) GST rates throw a `RuntimeException`, terminating execution immediately. The API layer (`create-order.php`) catches this and returns HTTP 400 with a descriptive error message.
4. **Legitimate Zero & Dynamic Positive Rates:** Explicit `0.00% GST` and valid positive rates (such as 18.00%) pass validation and are calculated using strict integer-paise arithmetic (`$taxPaise = (int) round($baseAmountPaise * ($gstRate / 100.0))`).
5. **Test Coverage Analysis:** While `tests/test_step2c_customer_billing_ui.php` verified backend retrieval via `BillingService::getPlans()` and `getPaymentHistory()`, its Section [5/8] GST validation suite exercised frontend-replicated validation closures. The actual service-layer code in `BillingService::createCheckoutOrder()` was verified through static AST and code-path inspection to maintain zero database mutation.
6. **Test Count Reconciliation:** The test runner reported exactly **76 passed assertions**. The previously reported breakdown of 74 was a documentation discrepancy in the summary text table (Section 5 executed 25 assertions instead of 20, and Section 6 executed 14 instead of 17: net +2 discrepancy).

---

## 2. Authoritative Backend Checkout Path

### 2.1 Complete Execution Flow
The authoritative backend order-creation workflow follows this strict linear call stack:

```
HTTP POST /api/billing/create-order.php
  │
  ├── 1. Request Validation & Authentication
  │      ├─ HTTP Method Check (must be POST)
  │      ├─ SaaSAuth::requireLogin()
  │      ├─ SaaSAuth::requirePermission('billing.manage')
  │      └─ SaaSAuth::requireCsrfToken()
  │
  ├── 2. Input Extraction
  │      ├─ $planId = (int) $data['plan_id']
  │      └─ $interval = $data['interval'] ?? 'monthly'
  │
  └── 3. Invocation: BillingService::createCheckoutOrder($pdo, $orgId, $userId, $planId, $interval)
         │
         ├─ Organization Validation (lines 511-516)
         │  └─ Active organization check (must exist and status = 'active')
         │
         ├─ Billing Interval Validation (lines 519-523)
         │  └─ Must be 'monthly' or 'yearly'
         │
         ├─ Database Plan Retrieval via getPlanById() (lines 526-529)
         │  └─ Must exist in `plans` table and is_active = 1
         │
         ├─ Free Plan Purchase Prohibition (lines 532-534)
         │  └─ Blocks free plan from payment checkout (requires trial activation)
         │
         ├─ Active Subscription Duplicate Guard (lines 537-548)
         │  └─ Throws HTTP 409 if identical paid plan is currently active
         │
         ├─ Payment Gateway Configuration Check (lines 551-553)
         │  └─ BillingConfig::isConfigured()
         │
         ├─ Base Payable Amount Calculation (lines 556-571)
         │  └─ $baseAmountPaise (strictly from DB price_paise / yearly_price_paise)
         │
         ├─ ★ AUTHORITATIVE BACKEND GST ENFORCEMENT GATE ★ (lines 575-581)
         │  ├─ Check 1: array_key_exists('gst_rate_percent', $plan) && $plan['gst_rate_percent'] !== null
         │  └─ Check 2: (float) $plan['gst_rate_percent'] >= 0.0 && <= 100.0
         │     └─ IF INVALID: THROWS RuntimeException (HALTS EXECUTION)
         │
         ├─ Integer-Paise Tax Calculation (lines 584-585)
         │  ├─ $taxPaise = (int) round($baseAmountPaise * ($gstRate / 100.0))
         │  └─ $totalPayablePaise = $baseAmountPaise + $taxPaise
         │
         ├─ Reusable Open Order Check (lines 595-618)
         │  └─ Reuses open 'created' order from last 10 mins if exact match
         │
         ├─ [FIRST DB WRITE] Local Payment Insertion (lines 650-669)
         │  └─ INSERT INTO billing_payments (status='created', version='v2_exclusive')
         │
         └─ [FIRST EXTERNAL CALL] Razorpay Client Order Creation (lines 690-707)
            └─ $client->createOrder(['amount' => $totalPayablePaise, ...])
```

### 2.2 Exact Code Location of GST Enforcement
File: `app/Services/BillingService.php`  
Lines: 573–585

```php
// Validate GST rate strictly from database plan configuration
// Missing, NULL, invalid, negative, or >100 GST configuration must fail safely. Never silently default to 18%.
if (!array_key_exists('gst_rate_percent', $plan) || $plan['gst_rate_percent'] === null) {
    throw new RuntimeException("GST rate is not configured for plan '{$plan['name']}'. Cannot create checkout order.");
}
$gstRate = (float) $plan['gst_rate_percent'];
if ($gstRate < 0.0 || $gstRate > 100.0) {
    throw new RuntimeException("Invalid GST rate ({$gstRate}%) configured for plan '{$plan['name']}'. Rate must be between 0% and 100%.");
}

// Strict integer paise arithmetic: taxPaise = round(basePaise * gstRate / 100)
$taxPaise = (int) round($baseAmountPaise * ($gstRate / 100.0));
$totalPayablePaise = $baseAmountPaise + $taxPaise;
```

---

## 3. Verification of the Eight Backend Scenarios

| Scenario | Input Condition | Backend Processing & Gate | Exception Thrown | Reaches DB Write? | Reaches Razorpay? |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **1. GST rate missing** | Key `gst_rate_percent` absent from plan record | `!array_key_exists('gst_rate_percent', $plan)` evaluates to `true` at Line 575 | `RuntimeException("GST rate is not configured for plan '...'. Cannot create checkout order.")` | **NO** (Halted at Line 576) | **NO** (Halted at Line 576) |
| **2. GST rate NULL** | `plans.gst_rate_percent IS NULL` in DB | `getPlanById()` normalizes to `null`; `$plan['gst_rate_percent'] === null` evaluates to `true` at Line 575 | `RuntimeException("GST rate is not configured for plan '...'. Cannot create checkout order.")` | **NO** (Halted at Line 576) | **NO** (Halted at Line 576) |
| **3. GST rate empty string** | `plans.gst_rate_percent = ''` in DB | `is_numeric('')` is `false` in `getPlanById()`, sets `null`; Line 575 triggers | `RuntimeException("GST rate is not configured for plan '...'. Cannot create checkout order.")` | **NO** (Halted at Line 576) | **NO** (Halted at Line 576) |
| **4. GST rate nonnumeric** | `plans.gst_rate_percent = 'abc'` in DB | `is_numeric('abc')` is `false` in `getPlanById()`, sets `null`; Line 575 triggers | `RuntimeException("GST rate is not configured for plan '...'. Cannot create checkout order.")` | **NO** (Halted at Line 576) | **NO** (Halted at Line 576) |
| **5. GST rate negative** | `plans.gst_rate_percent = -5.0` | Line 579: `$gstRate < 0.0` evaluates to `true` | `RuntimeException("Invalid GST rate (-5%) configured for plan '...'. Rate must be between 0% and 100%.")` | **NO** (Halted at Line 580) | **NO** (Halted at Line 580) |
| **6. GST rate > 100%** | `plans.gst_rate_percent = 105.0` | Line 579: `$gstRate > 100.0` evaluates to `true` | `RuntimeException("Invalid GST rate (105%) configured for plan '...'. Rate must be between 0% and 100%.")` | **NO** (Halted at Line 580) | **NO** (Halted at Line 580) |
| **7. Explicit 0% GST** | `plans.gst_rate_percent = 0.00` | Passes Line 575 (`0.0 !== null`) and Line 579 (`0.0 >= 0.0 && 0.0 <= 100.0`). Math: `$taxPaise = round(base * 0) = 0`. Total = base. | None (Valid execution) | **YES** (Permitted) | **YES** (Permitted) |
| **8. Valid positive rate (e.g. 18%)** | `plans.gst_rate_percent = 18.00` | Passes Line 575 and Line 579 (`18.0 >= 0.0 && 18.0 <= 100.0`). Math: `$taxPaise = (int)round(base * 0.18)`. Total = base + tax. | None (Valid execution) | **YES** (Permitted) | **YES** (Permitted) |

### Key Guarantees Proven:
1. **No Silent Fallback:** In no scenario does the backend substitute 18% or 0% when the configuration is missing, null, empty, nonnumeric, negative, or >100%.
2. **Fail-Closed Execution:** An invalid rate terminates execution before any `INSERT` into `billing_payments` (Line 650) and before any external HTTP call to Razorpay (Line 692).
3. **Exact Mathematical Precision:** Legitimate 0% GST adds 0 paise tax. Positive rates calculate tax using strict integer-paise half-up rounding.

---

## 4. Test Coverage Analysis

### 4.1 What Existing Step 2C Tests Actually Exercised
In `tests/test_step2c_customer_billing_ui.php`:
- **Section [2/8] (Payment History API Snapshot Exposure):**
  Directly executed backend method `BillingService::getPaymentHistory($pdo, 1)` and verified DB response payload.
- **Section [5/8] (Defect B: GST Configuration & Validation Suite):**
  Defined PHP helper functions `validatePlanGst()`, `formatPlanGstSubtext()`, and `simulateCheckoutCheck()`. These functions tested the specification and UI rules matching `billing.js` (`getPlanGstConfig()`, `renderPlanCards()`, etc.).
- **Section [6/8] (Real Database Plans GST Configuration Integrity):**
  Directly executed backend method `BillingService::getPlans($pdo)` and verified that all active database plans return valid, non-null numeric GST configurations (Free: 0.0%, Starter: 18.0%, Pro: 18.0%, Enterprise: 18.0%) without relying on hardcoded defaults.
- **Section [7/8] & [8/8] (Invoice Details & Defensive Fallbacks):**
  Directly executed backend methods `BillingService::getInvoiceDetails()` and `BillingService::getPaymentHistory()` with valid, cross-tenant, and malformed organization/invoice IDs.

### 4.2 Missing Direct Backend Test Execution
- `BillingService::createCheckoutOrder()` was **not directly invoked with an invalid plan** in `tests/test_step2c_customer_billing_ui.php`.
- **Reason:** `createCheckoutOrder()` queries the live database via `getPlanById($pdo, $planId)`. In the live database, all active plans have valid GST configurations. Invoking `createCheckoutOrder()` with invalid GST would require mutating a plan row in `plans` (e.g. `UPDATE plans SET gst_rate_percent = NULL`), which was strictly forbidden by the **Zero Database Mutation** requirement.
- However, the validation logic in `BillingService::createCheckoutOrder()` is identical to the tested specification and was previously verified via isolated unit closure in `tests/test_step2b_gst_exclusive_math.php` (Test 10).

---

## 5. Reconciled Test Count

The test runner output stated:  
`Summary: 76 PASSED, 0 FAILED`

### Breakdown by Execution Section:

| Section | Description | Test Runner Assertion Count |
| :--- | :--- | :---: |
| **[1/8]** | Pre-Flight Database Baseline | 0 (Log output only; assertions run at end) |
| **[2/8]** | Payment History API Snapshot Exposure | 6 |
| **[3/8]** | Defect A: Payment Classification Explicit Allowlist | 10 |
| **[4/8]** | Dual Rendering Paths (Payment History & Mandatory Invoices) | 5 |
| **[5/8]** | Defect B: GST Configuration & Validation Suite | **25** |
| **[6/8]** | Real Database Plans GST Configuration Integrity | **14** |
| **[7/8]** | Invoice Tax Formatting & Strict Tenant Isolation | 9 |
| **[8/8]** | Malformed Inputs & Edge Cases | 4 |
| **Gate** | Immutability Verification Gate (Payments, Invoices, Migrations) | 3 |
| **TOTAL** | **Actual `assertCondition()` calls executed** | **76** |

### Explanation of the Discrepancy in the Previous Chat Summary:
In the previous conversational summary, the section counts were summarized as:
- Section [5/8]: reported as `20/20 PASS` (actual runner execution: **25 assertions** — 17 unit cases + 8 checkout simulation checks).
- Section [6/8]: reported as `17/17 PASS` (actual runner execution: **14 assertions** — 1 plan count check + 3 checks per plan across 4 plans + 1 free plan check = 1 + 12 + 1 = 14).
- The arithmetic in the previous summary table was `6 + 10 + 5 + 20 + 17 + 9 + 4 = 71` (+ 3 gate tests = 74).
- Reconciled arithmetic: `6 + 10 + 5 + 25 + 14 + 9 + 4 + 3 = 76`.
- The test script's internal counter `$passed++` was mathematically exact at 76. The discrepancy was entirely in the manual numbers typed in the summary table.

---

## 6. Safety & Repository Integrity Confirmation

1. **Zero Database Mutation:**
   - Pre-audit payment count: 345
   - Post-audit payment count: 345
   - Pre-audit invoice count: 84
   - Post-audit invoice count: 84
   - Pre-audit migration count: 37
   - Post-audit migration count: 37
   - No rows were inserted, updated, or deleted.

2. **Repository Integrity:**
   - Exactly 35 pre-existing uncommitted files remain intact and untouched.
   - No code or test modifications were made during this audit.

3. **External Services:**
   - No calls made to Razorpay APIs.
   - No Docker containers stopped or restarted.

---

## 7. Remaining Blockers

- **Zero blockers identified.**
- Backend GST validation is structurally sound, fail-closed, and executes prior to any database mutation or external API call.

---

## 8. STOP CONDITION

In accordance with audit requirements:
- The audit is complete.
- Mode remains STRICT READ-ONLY.
- No further execution or milestone progression (Step 2D / Step 2E) has been initiated.
- Awaiting user instruction.
