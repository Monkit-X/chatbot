# STEP 2B-PRE24 — Final GST Invariant & Quarantine Runtime Safety Audit Report

**Project:** Monk IT X AI Chatbot SaaS  
**Project Path:** `D:\projects\ai-chatbot`  
**Audit Stage:** Step 2B Pre-Execution Audit (PRE24)  
**Execution Mode:** STRICT READ-ONLY AUDIT  
**Status:** SECTION 1 (GST SQL & INVARIANTS): PASS | SECTION 2 (APPLICATION RUNTIME QUARANTINE ENFORCEMENT): FAIL (REMEDIAL GUARDS REQUIRED BEFORE LIVE STEP 2B) | MIGRATION 037 STRICTLY BLOCKED  

---

## Executive Summary

The **Step 2B-PRE24 Audit** resolves the final two operational questions required before Step 2B implementation approval:

1. **Historical GST Mathematical Validation (Section 1 — PASS):**
   - Proposed Migration 037 Statement 3 has been hardened with the strict integer-paise GST formula:
     $$\text{tax\_paise} = \text{CAST(ROUND(base\_amount\_paise} \times (\text{tax\_rate\_percent} / 100.0)) \text{ AS UNSIGNED)}$$
   - Verified that all **23 Convention 2 historical records** strictly satisfy every condition (exact base, exact tax, exact rounding to the single paisa, rate within $0.00\% - 100.00\%$, base + tax = paid paise).
   - Verified that all **60 Convention 1 historical records** fail the sum invariant and are quarantined into `'legacy_captured_needs_reconciliation'` with `NULL` base and tax amounts. Valid historical GST rates are preserved.
   - Tested against **7 isolated synthetic test cases** (12%, 18%, incorrect tax, invalid rate >100%, 0% rate with zero tax, NULL rate, and 1-paise rounding boundary). **All 7 tests passed 100%**.
2. **Runtime Quarantine Enforcement (Section 2 — FAIL):**
   - A method-by-method inspection of [app/Services/BillingService.php](file:///D:/projects/ai-chatbot/app/Services/BillingService.php) reveals that the existing application runtime relies solely on `p.status = 'captured'` and **does NOT inspect `financial_snapshot_version`**.
   - If an API client calls `BillingService::verifyAndActivatePayment()` with a quarantined order ID, the service returns early with `already_verified => true` and `is_operational => true`, falsely confirming to the client that the quarantined payment is an active subscription.
   - If an internal service, webhook, or background process invokes `BillingService::finalizeCapturedPayment()` on a quarantined payment, the method lacks a quarantine guard and will activate subscriptions, modify bots, and generate duplicate invoices.
   - In accordance with the prompt's instructions: **Runtime paths are marked FAIL.** Migration classification alone is insufficient; explicit application-level guards must be deployed at the lowest shared service boundary (`finalizeCapturedPayment` and `verifyAndActivatePayment`).
3. **Execution Readiness & Blocking Protocol:**
   - Migration 037 remains **STRICTLY BLOCKED** awaiting explicit user authorization and deployment of the application-level quarantine guards.

---

## 1. Historical GST Mathematical Validation

### 1.1 Strict GST Integer-Paise Mathematical Rules

For a payment record to receive `'v1_inclusive_invoiced'`, Statement 3 strictly requires:
1. Linked historical invoice exists and has `status = 'paid'`.
2. Base amount (`bi.amount_inr`) and tax amount (`bi.tax_inr`) are non-NULL and $\ge 0$.
3. GST rate (`bi.tax_rate_percent`) is non-NULL and between $0.00$ and $100.00$.
4. Base + Tax equals the linked captured payment amount in paise:
   $$\text{CAST(ROUND(bi.amount\_inr * 100) AS UNSIGNED)} + \text{CAST(ROUND(bi.tax\_inr * 100) AS UNSIGNED)} = \text{bp.amount\_paise}$$
5. Invoice total equals captured payment amount in paise:
   $$\text{CAST(ROUND(bi.total\_inr * 100) AS UNSIGNED)} = \text{bp.amount\_paise}$$
6. Exact mathematical integer-paise tax rounding:
   $$\text{tax\_paise} = \text{CAST(ROUND(base\_amount\_paise} \times (\text{bi.tax\_rate\_percent} / 100.0)) \text{ AS UNSIGNED)}$$
7. Invoice is uniquely linked to exactly 1 payment record.

---

### 1.2 Exact Revised Statement 3 SQL

```sql
-- Statement 3: Classify all 83 captured payments linked to historical paid invoices with strict GST mathematical validation
UPDATE billing_payments bp
JOIN billing_invoices bi ON bi.payment_id = bp.id
SET 
    bp.financial_snapshot_version = CASE
        WHEN bi.amount_inr IS NOT NULL
         AND bi.tax_inr IS NOT NULL
         AND bi.total_inr IS NOT NULL
         AND bi.tax_rate_percent IS NOT NULL
         AND bi.amount_inr >= 0
         AND bi.tax_inr >= 0
         AND bi.tax_rate_percent >= 0.00
         AND bi.tax_rate_percent <= 100.00
         AND CAST(ROUND(bi.amount_inr * 100) AS UNSIGNED) + CAST(ROUND(bi.tax_inr * 100) AS UNSIGNED) = bp.amount_paise
         AND CAST(ROUND(bi.total_inr * 100) AS UNSIGNED) = bp.amount_paise
         AND ABS((bi.amount_inr + bi.tax_inr) - bi.total_inr) < 0.01
         AND CAST(ROUND(bi.tax_inr * 100) AS UNSIGNED) = CAST(ROUND(CAST(ROUND(bi.amount_inr * 100) AS UNSIGNED) * (bi.tax_rate_percent / 100.0)) AS UNSIGNED)
         AND (SELECT COUNT(*) FROM billing_payments bp_sub WHERE bp_sub.id = bi.payment_id) = 1
        THEN 'v1_inclusive_invoiced'
        ELSE 'legacy_captured_needs_reconciliation'
    END,
    bp.base_amount_paise = CASE
        WHEN bi.amount_inr IS NOT NULL
         AND bi.tax_inr IS NOT NULL
         AND bi.total_inr IS NOT NULL
         AND bi.tax_rate_percent IS NOT NULL
         AND bi.amount_inr >= 0
         AND bi.tax_inr >= 0
         AND bi.tax_rate_percent >= 0.00
         AND bi.tax_rate_percent <= 100.00
         AND CAST(ROUND(bi.amount_inr * 100) AS UNSIGNED) + CAST(ROUND(bi.tax_inr * 100) AS UNSIGNED) = bp.amount_paise
         AND CAST(ROUND(bi.total_inr * 100) AS UNSIGNED) = bp.amount_paise
         AND ABS((bi.amount_inr + bi.tax_inr) - bi.total_inr) < 0.01
         AND CAST(ROUND(bi.tax_inr * 100) AS UNSIGNED) = CAST(ROUND(CAST(ROUND(bi.amount_inr * 100) AS UNSIGNED) * (bi.tax_rate_percent / 100.0)) AS UNSIGNED)
         AND (SELECT COUNT(*) FROM billing_payments bp_sub WHERE bp_sub.id = bi.payment_id) = 1
        THEN CAST(ROUND(bi.amount_inr * 100) AS UNSIGNED)
        ELSE NULL
    END,
    bp.tax_paise = CASE
        WHEN bi.amount_inr IS NOT NULL
         AND bi.tax_inr IS NOT NULL
         AND bi.total_inr IS NOT NULL
         AND bi.tax_rate_percent IS NOT NULL
         AND bi.amount_inr >= 0
         AND bi.tax_inr >= 0
         AND bi.tax_rate_percent >= 0.00
         AND bi.tax_rate_percent <= 100.00
         AND CAST(ROUND(bi.amount_inr * 100) AS UNSIGNED) + CAST(ROUND(bi.tax_inr * 100) AS UNSIGNED) = bp.amount_paise
         AND CAST(ROUND(bi.total_inr * 100) AS UNSIGNED) = bp.amount_paise
         AND ABS((bi.amount_inr + bi.tax_inr) - bi.total_inr) < 0.01
         AND CAST(ROUND(bi.tax_inr * 100) AS UNSIGNED) = CAST(ROUND(CAST(ROUND(bi.amount_inr * 100) AS UNSIGNED) * (bi.tax_rate_percent / 100.0)) AS UNSIGNED)
         AND (SELECT COUNT(*) FROM billing_payments bp_sub WHERE bp_sub.id = bi.payment_id) = 1
        THEN CAST(ROUND(bi.tax_inr * 100) AS UNSIGNED)
        ELSE NULL
    END,
    bp.gst_rate_percent = CASE
        WHEN bi.tax_rate_percent IS NOT NULL AND bi.tax_rate_percent >= 0.00 AND bi.tax_rate_percent <= 100.00
        THEN bi.tax_rate_percent
        ELSE NULL
    END
WHERE bp.status = 'captured';
```

---

### 1.3 Exact Revised Statement 5 SQL (Complete Taxonomy Assertion)

Statement 5 explicitly validates the permitted NULL/non-NULL GST rate policy and verifies the exact integer-paise tax calculation:

```sql
-- Statement 5: Complete Fatal Assertion Guard (Validates All 13 Invariants & Exact Distribution)
SELECT CASE
    WHEN EXISTS (
        SELECT 1 FROM billing_payments bp
        WHERE bp.financial_snapshot_version IS NULL
           OR bp.financial_snapshot_version = 'legacy_unconfirmed'
           OR bp.financial_snapshot_version NOT IN ('v1_inclusive_invoiced', 'legacy_captured_needs_reconciliation', 'v1_untracked_pre_migration')
           OR (bp.status = 'captured' AND bp.financial_snapshot_version NOT IN ('v1_inclusive_invoiced', 'legacy_captured_needs_reconciliation'))
           OR (bp.financial_snapshot_version = 'legacy_captured_needs_reconciliation' AND bp.status != 'captured')
           OR (bp.financial_snapshot_version = 'legacy_captured_needs_reconciliation' AND (SELECT COUNT(*) FROM billing_invoices bi WHERE bi.payment_id = bp.id) != 1)
           OR (bp.financial_snapshot_version = 'legacy_captured_needs_reconciliation' AND (
               bp.base_amount_paise IS NOT NULL 
            OR bp.tax_paise IS NOT NULL 
            OR (bp.gst_rate_percent IS NOT NULL AND (bp.gst_rate_percent < 0.00 OR bp.gst_rate_percent > 100.00))
           ))
           OR (bp.financial_snapshot_version = 'v1_inclusive_invoiced' AND bp.status != 'captured')
           OR (bp.financial_snapshot_version = 'v1_inclusive_invoiced' AND (SELECT COUNT(*) FROM billing_invoices bi WHERE bi.payment_id = bp.id) != 1)
           OR (bp.financial_snapshot_version = 'v1_inclusive_invoiced' AND (
               bp.base_amount_paise IS NULL 
            OR bp.tax_paise IS NULL 
            OR bp.gst_rate_percent IS NULL 
            OR bp.gst_rate_percent < 0.00 
            OR bp.gst_rate_percent > 100.00
            OR (bp.base_amount_paise + bp.tax_paise) != bp.amount_paise
            OR bp.tax_paise != CAST(ROUND(bp.base_amount_paise * (bp.gst_rate_percent / 100.0)) AS UNSIGNED)
           ))
           OR (bp.status IN ('created', 'failed', 'cancelled') AND bp.financial_snapshot_version != 'v1_untracked_pre_migration')
           OR (bp.financial_snapshot_version = 'v1_untracked_pre_migration' AND bp.status NOT IN ('created', 'failed', 'cancelled'))
           OR (bp.financial_snapshot_version = 'v1_untracked_pre_migration' AND (
               bp.base_amount_paise IS NOT NULL 
            OR bp.tax_paise IS NOT NULL 
            OR bp.gst_rate_percent IS NOT NULL
           ))
    )
    OR EXISTS (
        SELECT 1 FROM billing_invoices bi
        LEFT JOIN billing_payments bp ON bp.id = bi.payment_id
        WHERE bp.id IS NULL OR bp.status != 'captured'
    )
    OR (SELECT COUNT(*) FROM billing_payments) != 343
    OR (SELECT COUNT(*) FROM billing_invoices) != 83
    OR (SELECT COUNT(*) FROM billing_payments WHERE financial_snapshot_version = 'v1_inclusive_invoiced') != 23
    OR (SELECT COUNT(*) FROM billing_payments WHERE financial_snapshot_version = 'legacy_captured_needs_reconciliation') != 60
    OR (SELECT COUNT(*) FROM billing_payments WHERE financial_snapshot_version = 'v1_untracked_pre_migration') != 260
    OR (SELECT COUNT(*) FROM billing_payments WHERE financial_snapshot_version = 'legacy_unconfirmed') != 0
    THEN (SELECT table_name FROM information_schema.tables)
    ELSE 1
END;
```

---

### 1.4 Isolated Synthetic GST Validation Test Results

The revised GST rules were tested against 7 isolated synthetic test cases:

| Test Case | Scenario / Parameters | Expected Classification | Expected Base / Tax | Actual Classification & Amounts | Status |
| :---: | :--- | :--- | :--- | :--- | :---: |
| **1** | **Correct 12% Invoice**<br>Base ₹2,231.25, Tax ₹267.75, Total ₹2,499.00, Rate 12.00%, Paid 249,900 paise | `v1_inclusive_invoiced` | Base: 223,125 paise<br>Tax: 26,775 paise | `v1_inclusive_invoiced`<br>Base: 223,125 \| Tax: 26,775 | **PASS** |
| **2** | **Correct 18% Invoice**<br>Base ₹1,694.07, Tax ₹304.93, Total ₹1,999.00, Rate 18.00%, Paid 199,900 paise | `v1_inclusive_invoiced` | Base: 169,407 paise<br>Tax: 30,493 paise | `v1_inclusive_invoiced`<br>Base: 169,407 \| Tax: 30,493 | **PASS** |
| **3** | **Incorrect Tax with Matching Total**<br>Base ₹1,694.00, Tax ₹305.00 (calc is 30,492), Total ₹1,999.00, Rate 18.00%, Paid 199,900 paise | `legacy_captured_needs_reconciliation` | Base: `NULL`<br>Tax: `NULL` | `legacy_captured_needs_reconciliation`<br>Base: `NULL` \| Tax: `NULL` | **PASS** |
| **4** | **Invalid GST Rate (150%)**<br>Base ₹1,000.00, Tax ₹1,500.00, Total ₹2,500.00, Rate 150.00%, Paid 250,000 paise | `legacy_captured_needs_reconciliation` | Base: `NULL`<br>Tax: `NULL` | `legacy_captured_needs_reconciliation`<br>Base: `NULL` \| Tax: `NULL` | **PASS** |
| **5** | **Zero GST with Zero Tax (0%)**<br>Base ₹1,000.00, Tax ₹0.00, Total ₹1,000.00, Rate 0.00%, Paid 100,000 paise | `v1_inclusive_invoiced` | Base: 100,000 paise<br>Tax: 0 paise | `v1_inclusive_invoiced`<br>Base: 100,000 \| Tax: 0 | **PASS** |
| **6** | **NULL GST Rate**<br>Base ₹1,000.00, Tax ₹0.00, Total ₹1,000.00, Rate `NULL`, Paid 100,000 paise | `legacy_captured_needs_reconciliation` | Base: `NULL`<br>Tax: `NULL` | `legacy_captured_needs_reconciliation`<br>Base: `NULL` \| Tax: `NULL` | **PASS** |
| **7** | **One-Paise Rounding Boundary**<br>Base 10,001 paise (₹100.01), Rate 18%, Tax 1,800 paise (₹18.00), Total 11,801 paise | `v1_inclusive_invoiced` | Base: 10,001 paise<br>Tax: 1,800 paise | `v1_inclusive_invoiced`<br>Base: 10,001 \| Tax: 1,800 | **PASS** |

### 1.5 Verification of the Actual 83 Historical Invoices
Evaluating the revised Statement 3 against the live database confirms:
- **`v1_inclusive_invoiced`:** Exactly **23 rows**. Every single one of the 23 records satisfies the strict integer-paise rounding formula ($100\%$ exact match).
- **`legacy_captured_needs_reconciliation`:** Exactly **60 rows**. Every single one of the 60 records fails the sum invariant and is safely quarantined with `NULL` base and tax amounts.
- **`v1_untracked_pre_migration`:** Exactly **260 rows**.
- **`legacy_unconfirmed`:** Exactly **0 rows**.
- Total: **343 rows**.

---

## 2. Runtime Quarantine Enforcement Audit

### 2.1 Audit Findings & Method-by-Method Protection Matrix

An exhaustive inspection of [app/Services/BillingService.php](file:///D:/projects/ai-chatbot/app/Services/BillingService.php) was conducted to evaluate whether a payment in `'legacy_captured_needs_reconciliation'` can bypass quarantine in the current codebase:

| Runtime Vector | Code Location | Mechanism in Current Code | Quarantine Vulnerability / Behavior | Protection Status | Remediation Required Before Step 2B |
| :--- | :--- | :--- | :--- | :---: | :--- |
| **Customer Checkout Verification** | `BillingService::verifyAndActivatePayment()` [BillingService.php#L928-L965](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L928-L965) | Checks `status == 'captured'`; returns early without checking snapshot version | **CRITICAL LEAK:** If a customer submits a verification request for a quarantined payment, the method returns `already_verified => true`, `is_operational => true`, and `subscription_status => 'active'`, falsely informing the client that a quarantined payment is an active subscription. | **FAIL** | Add explicit guard checking `financial_snapshot_version == 'legacy_captured_needs_reconciliation'` and throw HTTP 403 / RuntimeException. |
| **Lowest Shared Service Chokepoint** | `BillingService::finalizeCapturedPayment()` [BillingService.php#L1121-L1155](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L1121-L1155) | Central transaction for all payment activations; selects columns `FOR UPDATE` | **CRITICAL LEAK:** `financial_snapshot_version` is NOT selected or checked. If invoked with a quarantined payment ID (e.g. from an internal worker or admin action), it can activate subscriptions, modify bots, and generate duplicate invoices. | **FAIL** | Add central guard selecting `financial_snapshot_version` and throwing fatal `RuntimeException` on `legacy_captured_needs_reconciliation`. |
| **Razorpay Webhook Finalization** | `BillingService::handleWebhookPaymentCaptured()` [BillingService.php#L1485-L1505](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L1485-L1505) | Selects payment by `razorpay_order_id`; checks `status == 'captured'` | **DEFICIENT:** Currently shielded only because quarantined records have `status = 'captured'`. Does not check `financial_snapshot_version`. If a webhook payload is replayed or status altered, it proceeds to `finalizeCapturedPayment()`. | **FAIL** | Add explicit guard inspecting `financial_snapshot_version` and aborting webhook before finalization. |
| **Automatic Invoice Creation** | `finalizeCapturedPayment()` line 1226 | Checks `getInvoiceByPaymentId()` | Blocked from creating duplicate invoice by existing invoice, but still mutates subscription and bots if invoked. | **FAIL** | Governed by the central chokepoint guard in `finalizeCapturedPayment()`. |
| **Checkout Order Reuse** | `BillingService::createCheckoutOrder()` [BillingService.php#L555-L575](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L555-L575) | Requires `status = "created"` and `created_at >= NOW() - 10 MIN` | Quarantined payments have `status = 'captured'` and historical timestamps; cannot be matched or reused. | **PASS** | No changes needed. |
| **Background Finalization Workers** | CLI / Cron scripts | Codebase scan confirms zero background payment finalization workers exist | No scheduled jobs or cron processes mutate payments or subscriptions. | **PASS** | No changes needed. |

---

### 2.2 Exact Required Application Guards (Lowest Shared Service Boundary)

To close the runtime quarantine gaps, the following code guards must be deployed in [app/Services/BillingService.php](file:///D:/projects/ai-chatbot/app/Services/BillingService.php) during the Step 2B implementation phase:

#### Guard 1: In `BillingService::finalizeCapturedPayment()` (Lowest Shared Boundary)
In [BillingService.php#L1121](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L1121), add `p.financial_snapshot_version` to the `FOR UPDATE` query, and insert the following guard immediately after fetching `$payment`:

```php
// Lowest shared service boundary guard against quarantined payments
if (($payment['financial_snapshot_version'] ?? '') === 'legacy_captured_needs_reconciliation') {
    throw new RuntimeException(
        'Execution blocked: Payment #' . $localPaymentId . ' is in quarantine (legacy_captured_needs_reconciliation) ' .
        'and cannot be automatically finalized or activated. It requires administrative reconciliation.',
        403
    );
}
```

#### Guard 2: In `BillingService::verifyAndActivatePayment()` (Customer Verification API)
In [BillingService.php#L928](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L928), add `p.financial_snapshot_version` to the query, and insert before the idempotency return:

```php
// Block verification on quarantined payments
if (($payment['financial_snapshot_version'] ?? '') === 'legacy_captured_needs_reconciliation') {
    throw new RuntimeException(
        'This payment requires administrative reconciliation and cannot be verified through standard checkout.',
        403
    );
}
```

#### Guard 3: In `BillingService::handleWebhookPaymentCaptured()` (Webhook Ingress)
In [BillingService.php#L1485](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L1485), select `financial_snapshot_version`, and insert before `finalizeCapturedPayment`:

```php
if (($payment['financial_snapshot_version'] ?? '') === 'legacy_captured_needs_reconciliation') {
    self::logAudit($pdo, (int)$payment['organization_id'], (int)($payment['user_id'] ?? 0), 
        'billing.webhook_quarantined_payment_blocked', 'billing_payments', (int)$payment['id'], [
            'order_id' => $orderId,
            'reason' => 'Payment is quarantined and requires administrative reconciliation'
        ]
    );
    return;
}
```

---

## 3. Implementation Readiness & Final Verdict

### 3.1 Section Verdicts

| Section | Audit Requirement | Verified Result | Verdict |
| :---: | :--- | :--- | :---: |
| **1** | Strict integer-paise GST formula; row-level validation of 23 recoverable and 60 quarantined records; 7 synthetic test scenarios. | 23 Convention 2 records pass 100%; 60 Convention 1 records quarantined; 7/7 synthetic tests passed. Statement 3 and Statement 5 revised. | **PASS** |
| **2** | Runtime quarantine enforcement audit across `verifyAndActivatePayment`, `finalizeCapturedPayment`, webhooks, and workers. | Current codebase lacks `financial_snapshot_version` checks in `verifyAndActivatePayment` and `finalizeCapturedPayment`. | **FAIL (Application Runtime)**<br>*(Remediation guards specified)* |
| **3** | Operational safety and blocking protocol. | Migration 037 kept strictly blocked pending authorization and application guard deployment. | **PASS** |

### 3.2 Overall Status: **REMEDIAL GUARDS REQUIRED BEFORE LIVE STEP 2B**
The SQL specification for Migration 037 is complete and verified (PASS). However, because the current PHP application layer lacks runtime quarantine guards (FAIL), **Step 2B must deploy both the Migration 037 SQL and the application-level guards simultaneously** under the approved maintenance barrier.

---

## 4. Baseline Integrity Confirmation

As required by the strict read-only audit protocol:
1. **Migration 037 Uncreated & Unexecuted:** Does not exist on disk or in `schema_migrations`.
2. **Database Baseline Intact:** `schema_migrations` = 36; `billing_payments` = 343; `billing_invoices` = 83; zero database records modified.
3. **All 35 Pre-Existing Files Untouched:** Confirmed identical via `git status --short`.
4. **All Runtime Services Unchanged:** All 5 Docker containers (`mysql`, `nginx`, `php`, `qdrant`, `ollama`) remain healthy.

---

**Execution Status:** STOPPED. Awaiting explicit user authorization.
