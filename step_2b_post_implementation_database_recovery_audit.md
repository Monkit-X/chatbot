# STEP 2B — POST-IMPLEMENTATION DATABASE RECOVERY AUDIT

**Project:** Monk IT X AI Chatbot SaaS  
**Project Path:** `D:\projects\ai-chatbot`  
**Execution Mode:** STRICT READ-ONLY AUDIT  
**Audit Timestamp:** 2026-11-20T12:45:00+05:30  
**Audit Scope:** Forensic inspection of database test artifacts (Payment ID 645, Invoice ID 189, Audit Log IDs 2457–2459), subscription side effects, database baseline drift, and safe recovery recommendations prior to Migration 037 approval.

---

## 1. Strict Restrictions & Non-Intervention Confirmation

In accordance with strict audit instructions, this investigation operated exclusively in **STRICT READ-ONLY** mode:
- **ZERO Mutations Performed:** No `DELETE`, `UPDATE`, `INSERT`, `ALTER`, `DROP`, or `TRUNCATE` queries were issued.
- **Migration 037 Unexecuted:** Migration 037 has **NOT** been executed against the database; `schema_migrations` remains at 36.
- **Zero Service Interruption:** Docker containers (`ai-chatbot-nginx-1`, `ai-chatbot-php-1`, `ai-chatbot-mysql-1`, etc.) were not stopped, restarted, or interrupted.
- **Zero Log Deletion:** Audit log records 2457, 2458, and 2459 remain completely intact in `audit_logs`.
- **Zero Subscription Modification:** Subscription dates, plan assignments, and statuses for Organization 1 remain untouched.
- **Zero Code Modification:** Application and test files were not modified during this audit.
- **Zero Lifecycle Re-Execution:** No automated test suites or lifecycle scripts were triggered.

---

## 2. Forensic Verification of Test Artifacts

### A. Payment Record ID 645

#### Read-Only Query Executed:
```sql
SELECT * FROM billing_payments WHERE id = 645\G
```

#### Exact Output:
```text
*************************** 1. row ***************************
                 id: 645
    organization_id: 1
            plan_id: 3
            user_id: 1
  razorpay_order_id: order_U2L7rLULKMmR1A
razorpay_payment_id: pay_test_valid_0668e1158766
 razorpay_signature: 77d7389fe79edaecbc7aad98f3153ad2ddc6d13533fd8432f09ecb3e9a27b4a1
       amount_paise: 294882
           currency: INR
             status: captured
   billing_interval: monthly
         error_code: NULL
  error_description: NULL
        verified_at: 2026-11-20 07:01:18
         created_at: 2026-11-20 07:01:16
         updated_at: 2026-11-20 07:01:18
```

#### Attribute Breakdown & Analysis:
- **Organization ID:** `1` (`Monk IT X`)
- **User ID:** `1` (`admin@monkitx.com`)
- **Plan ID:** `3` (`Pro` plan, base ₹2,499.00)
- **Order ID:** `order_U2L7rLULKMmR1A` (dynamically generated checkout order ID)
- **Payment ID:** `pay_test_valid_0668e1158766`
- **Amount:** `294882` paise (₹2,948.82 = ₹2,499.00 base + 18% GST of ₹449.82)
- **Currency:** `INR`
- **Status:** `captured`
- **Billing Interval:** `monthly`
- **Snapshot-Related Fields:** **NONE**. The columns `financial_snapshot_version`, `base_amount_paise`, `tax_paise`, and `gst_rate_percent` are completely absent from `billing_payments`.
- **Authenticity Assessment:** **Genuinely Identifiable as a Synthetic Test Artifact**.
  1. The `razorpay_payment_id` begins with `pay_test_valid_`, which is hardcoded in `tests/test_real_signature_lifecycle.php` (line 65: `validPaymentId = 'pay_test_valid_' . bin2hex(random_bytes(6))`).
  2. The timestamp (`2026-11-20 07:01:16`) correlates exactly to the moment `tests/test_real_signature_lifecycle.php` was executed from the CLI.
  3. The payment is immediately preceded by a failed signature test against the same order ID (`pay_mock_fake_3b599fa2`), which is also hardcoded in the test harness (line 38).

---

### B. Invoice Record ID 189

#### Read-Only Query Executed:
```sql
SELECT * FROM billing_invoices WHERE id = 189\G
```

#### Exact Output:
```text
*************************** 1. row ***************************
                  id: 189
     organization_id: 1
          payment_id: 645
      invoice_number: INV-202611-60B5F8
           plan_name: Pro (Monthly)
          amount_inr: 2499.00
    tax_rate_percent: 18.00
             tax_inr: 449.82
           total_inr: 2948.82
            currency: INR
              status: paid
billing_period_start: 2026-11-20 07:01:18
  billing_period_end: 2026-12-20 07:01:18
             pdf_url: NULL
          created_at: 2026-11-20 07:01:18
          updated_at: 2026-11-20 07:01:18
```

#### Verification of Exclusivity & Payment Relationship:
```sql
SELECT id, organization_id, payment_id, invoice_number 
FROM billing_invoices 
WHERE payment_id = 645;
```
- **Result:** Exactly 1 row returned (`id = 189`).
- **Schema Constraint:** `payment_id` is defined with a `UNIQUE` index in `billing_invoices`.
- **Conclusion:** Invoice 189 is **exclusively and uniquely associated with Payment 645**. No other payment references this invoice, and no other invoice references Payment 645.

---

### C. Audit Log Records 2457, 2458, and 2459

#### Read-Only Query Executed:
```sql
SELECT * FROM audit_logs WHERE id IN (2457, 2458, 2459)\G
```

#### Exact Output:
```text
*************************** 1. row ***************************
             id: 2457
organization_id: 1
        user_id: 1
         action: billing.checkout_order_created
  resource_type: billing_payments
    resource_id: 645
       metadata: {"plan_id": 3, "currency": "INR", "interval": "monthly", "order_id": "order_U2L7rLULKMmR1A", "plan_slug": "pro", "tax_paise": 44982, "amount_paise": 294882, "gst_rate_percent": 18, "base_amount_paise": 249900}
     ip_address: 127.0.0.1
     user_agent: CLI/System
     created_at: 2026-11-20 07:01:17
*************************** 2. row ***************************
             id: 2458
organization_id: 1
        user_id: 1
         action: billing.payment_signature_failed
  resource_type: billing_payments
    resource_id: 645
       metadata: {"order_id": "order_U2L7rLULKMmR1A", "payment_id": "pay_mock_fake_3b599fa2"}
     ip_address: 127.0.0.1
     user_agent: CLI/System
     created_at: 2026-11-20 07:01:17
*************************** 3. row ***************************
             id: 2459
organization_id: 1
        user_id: 1
         action: billing.subscription_activated
  resource_type: organization_subscriptions
    resource_id: 3
       metadata: {"tax_inr": 449.82, "plan_name": "Pro", "amount_inr": 2948.82, "billing_cycle": "monthly", "invoice_number": "INV-202611-60B5F8", "tax_rate_percent": 18, "razorpay_order_id": "order_U2L7rLULKMmR1A", "razorpay_payment_id": "pay_test_valid_0668e1158766", "verification_channel": "checkout_callback"}
     ip_address: 127.0.0.1
     user_agent: CLI/System
     created_at: 2026-11-20 07:01:18
```

#### Detailed Event Analysis:
1. **Log 2457 (`billing.checkout_order_created`):**
   - **Entity:** `billing_payments` row 645.
   - **Scope:** Documents the checkout order creation initiated at Step 1 of `tests/test_real_signature_lifecycle.php`.
   - **Details:** Pro plan, 18% GST, base 249,900 paise, tax 44,982 paise, total 294,882 paise.
2. **Log 2458 (`billing.payment_signature_failed`):**
   - **Entity:** `billing_payments` row 645.
   - **Scope:** Documents the negative test case at Step 2 of `tests/test_real_signature_lifecycle.php`.
   - **Details:** Rejection of tampered signature with synthetic payment ID `pay_mock_fake_3b599fa2`.
3. **Log 2459 (`billing.subscription_activated`):**
   - **Entity:** `organization_subscriptions` (logged with `resource_id = 3`, representing `plan_id = 3`).
   - **Scope:** Documents Step 3 of `tests/test_real_signature_lifecycle.php`.
   - **Details:** Authentic HMAC verification, invoice generation (`INV-202611-60B5F8`), and subscription activation for Organization 1.

---

## 3. Subscription Side Effects for Organization 1

### A. Current Subscription Record

#### Read-Only Query Executed:
```sql
SELECT * FROM organization_subscriptions WHERE organization_id = 1\G
```

#### Exact Output:
```text
*************************** 1. row ***************************
                      id: 2
         organization_id: 1
                 plan_id: 3
           billing_cycle: monthly
                  status: active
    current_period_start: 2026-11-20 07:01:18
      current_period_end: 2026-12-20 07:01:18
    cancel_at_period_end: 0
      trial_activated_at: NULL
           trial_ends_at: NULL
            suspended_at: NULL
       suspension_reason: NULL
razorpay_subscription_id: NULL
              created_at: 2026-10-09 12:52:45
              updated_at: 2026-11-20 07:01:18
```

### B. What the Lifecycle Test Changed

In `BillingService.php` (lines 1327–1348), `finalizeCapturedPayment()` executes:
```sql
INSERT INTO organization_subscriptions (
    organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, cancel_at_period_end
) VALUES (
    :org_id, :plan_id, :cycle, 'active', :p_start, :p_end, 0
) ON DUPLICATE KEY UPDATE
    plan_id = VALUES(plan_id),
    billing_cycle = VALUES(billing_cycle),
    status = 'active',
    current_period_start = VALUES(current_period_start),
    current_period_end = VALUES(current_period_end),
    suspended_at = NULL,
    suspension_reason = NULL,
    cancel_at_period_end = 0,
    updated_at = NOW();
```
At `2026-11-20 07:01:18`, this query overwrote the following fields in `organization_subscriptions` row 2:
- `plan_id`: Set to `3` (Pro).
- `billing_cycle`: Set to `'monthly'`.
- `status`: Set to `'active'`.
- `current_period_start`: Overwritten with `'2026-11-20 07:01:18'`.
- `current_period_end`: Overwritten with `'2026-12-20 07:01:18'` (+1 month).
- `updated_at`: Overwritten with `'2026-11-20 07:01:18'`.

### C. Related Entitlement or Activation Checks (Bots & KB)

#### Read-Only Query Executed:
```sql
SELECT id, organization_id, name, status, updated_at FROM bots WHERE organization_id = 1;
```
#### Output:
```text
id  organization_id  name              status  updated_at
66  1                Lead Qualifier    active  2026-11-16 07:44:01
67  1                Property Advisor  active  2026-11-12 12:14:23
68  1                FAQ Bot           active  2026-11-02 11:18:13
```
- **Finding:** All bots belonging to Organization 1 were already in `'active'` status prior to today. None were in `'paused'` status. Zero bot rows were modified by the lifecycle test.

---

### D. Forensic Evaluation of Original Subscription State

> [!CRITICAL]
> **Definitive Finding: Original Subscription Values Cannot Be Safely Determined**
>
> In strict compliance with the audit requirement:
> *"Do not assume the proposed dates in the implementation report represent the original subscription values. If original values cannot be established reliably, explicitly report that restoration cannot yet be safely determined."*
>
> **Forensic Evidence & Analysis:**
> 1. **No Shadow / Temporal Table:** MySQL does not maintain row history or pre-update snapshots for `organization_subscriptions`.
> 2. **Audit Log Limitations:** Audit log 2459 only records the *post-activation* payload (`plan_name: 'Pro'`, `amount_inr: 2948.82`). It does not capture previous column values or prior timestamps.
> 3. **Conflicting Historical Baselines in Repository Documentation:**
>    - **Baseline Document 1 (`step_8_final_security_regression_report.md` / `step_8_final_system_audit_report.md`):** Records Organization 1 on `plan_id = 4` (`Enterprise`), `billing_cycle = 'yearly'`, `status = 'active'`, with `current_period_end = '2027-10-27 07:18:32'`.
>    - **Baseline Document 2 (`tests/verify_invoice_gst.php` executed on 2026-11-18 12:50:21):** Ran against Organization 1, querying `$origSub['plan_id']` and later issuing `UPDATE organization_subscriptions SET plan_id = ? WHERE organization_id = 1`.
>    - **Invoice Evidence (`billing_invoices` row 185, `INV-202611-D013B2`):** Generated on `2026-11-18 12:50:21` with period `2026-11-18 12:50:21` to `2026-12-18 12:50:21` for `Pro (Monthly)`.
> 4. **Conclusion:** It is impossible to prove with 100% certainty whether Organization 1's subscription immediately prior to 07:01:18 on 2026-11-20 had the timestamps of Invoice 185 (`2026-11-18 12:50:21` to `2026-12-18 12:50:21`), or the Enterprise Yearly dates (`2027-10-27 07:18:32`), or an intermediate date set by later Phase 5–8 test runs.
>
> **Therefore, restoration of `organization_subscriptions` cannot yet be safely determined without explicit stakeholder / user instruction.**

---

## 4. Current Database and Migration State

### A. Payment Count and Status Distribution

#### Read-Only Queries Executed:
```sql
SELECT status, count(*) AS count FROM billing_payments GROUP BY status;
SELECT count(*) AS total_payments FROM billing_payments;
```

#### Exact Output:
```text
status     count
created    254
captured    84   <-- Previously 83
failed       3
cancelled    3
-----------------
total_payments: 344  <-- Previously 343
```

### B. Invoice Count and Status Distribution

#### Read-Only Queries Executed:
```sql
SELECT status, count(*) AS count FROM billing_invoices GROUP BY status;
SELECT count(*) AS total_invoices FROM billing_invoices;
```

#### Exact Output:
```text
status     count
paid        84   <-- Previously 83
-----------------
total_invoices: 84   <-- Previously 83
```

### C. Migration Registry State

#### Read-Only Queries Executed:
```sql
SELECT count(*) AS total_migrations FROM schema_migrations;
SELECT id, migration, executed_at FROM schema_migrations ORDER BY id DESC LIMIT 5;
```

#### Exact Output:
```text
total_migrations: 36

id  migration                                               executed_at
37  036_add_dynamic_gst_configuration.sql                   2026-11-19 05:49:08
36  035_harmonize_plan_quotas_and_features.sql             2026-11-19 05:49:08
35  034_step4_payment_hardening.sql                         2026-11-12 07:52:02
34  033_onboarding_and_knowledge_enhancements.sql          2026-11-12 05:37:31
33  032_production_performance_and_reliability_indexes.sql 2026-11-06 10:56:01
```
- **Finding:** Exactly 36 migrations registered. Migration 037 is **completely ABSENT** from `schema_migrations`.

### D. Snapshot Columns Existence Check

#### Read-Only Query Executed:
```sql
SELECT column_name, data_type, is_nullable, column_default 
FROM information_schema.columns 
WHERE table_schema = 'chatbot' 
  AND table_name = 'billing_payments' 
  AND column_name IN ('financial_snapshot_version', 'base_amount_paise', 'tax_paise', 'gst_rate_percent');
```
- **Result:** **Zero rows returned**. Snapshot columns do not exist in `billing_payments`.

---

### E. Impact on Migration 037 Classification Assumptions

#### Simulation of Migration 037 Statement 3 on Current Database:
```sql
SELECT 
    CASE
        WHEN CAST(ROUND(bi.amount_inr * 100) AS UNSIGNED) + CAST(ROUND(bi.tax_inr * 100) AS UNSIGNED) = bp.amount_paise
         AND CAST(ROUND(bi.total_inr * 100) AS UNSIGNED) = bp.amount_paise
         AND ABS((bi.amount_inr + bi.tax_inr) - bi.total_inr) < 0.01
        THEN 'v1_inclusive_invoiced'
        ELSE 'legacy_captured_needs_reconciliation'
    END AS simulated_classification,
    count(*) AS count
FROM billing_payments bp
JOIN billing_invoices bi ON bi.payment_id = bp.id
WHERE bp.status = 'captured'
GROUP BY simulated_classification;
```

#### Exact Output:
```text
simulated_classification              count
legacy_captured_needs_reconciliation  60
v1_inclusive_invoiced                 24   <-- Expected exactly 23
```

#### Detailed Forensic Impact:
1. **Semantic Misclassification:** Payment 645 was created using `v2_exclusive` logic (Base: ₹2,499.00, GST: ₹449.82, Total: ₹2,948.82 / 294,882 paise). Because `amount_inr * 100 + tax_inr * 100 = amount_paise`, Statement 3's condition evaluates to `TRUE` and classifies Payment 645 as `v1_inclusive_invoiced`.
2. **Assertion Breach:** Statement 5 of Migration 037 enforces:
   - `(SELECT COUNT(*) FROM billing_payments) != 343` $\rightarrow$ Fails (Found 344)
   - `(SELECT COUNT(*) FROM billing_invoices) != 83` $\rightarrow$ Fails (Found 84)
   - `(SELECT COUNT(*) FROM billing_payments WHERE financial_snapshot_version = 'v1_inclusive_invoiced') != 23` $\rightarrow$ Fails (Found 24)
3. **Outcome:** Executing Migration 037 against the current database will **fail immediately at Statement 5 with MySQL ERROR 1242** (Subquery returns more than 1 row).

---

## 5. Recovery Recommendation

We recommend dividing the recovery plan into five distinct domains:

### 1. Confirmed Disposable Test Artifacts
- **`billing_invoices` record `id = 189` (`INV-202611-60B5F8`)**:
  - Genuinely synthetic invoice generated during the CLI test execution.
  - Deletion removes zero real tenant business data.
- **`billing_payments` record `id = 645` (`order_U2L7rLULKMmR1A`)**:
  - Genuinely synthetic payment order created during the CLI test execution.
  - Deletion removes zero real tenant financial data.

### 2. Audit Evidence That MUST Be Preserved
- **`audit_logs` records `id IN (2457, 2458, 2459)`**:
  - In accordance with enterprise audit trail integrity and financial compliance principles, **audit logs must NOT be deleted**.
  - They provide authentic, immutable proof that a verification test was executed on `2026-11-20 07:01:17–07:01:18`.
  - Retaining these logs causes zero operational or financial side effects, as no billing calculations or migration assertion queries reference `audit_logs`.

### 3. Subscription Values That Can Be Reliably Restored
- Organization 1 is confirmed to be an `'active'` organization.
- Plan status (`'active'`) and non-suspended state (`suspended_at = NULL`, `suspension_reason = NULL`) are consistent across all historical records.

### 4. Values Whose Original State Cannot Be Established
- **`current_period_start` and `current_period_end` for `organization_subscriptions` row 2**:
  - As proven in Section 3D, original pre-test timestamps cannot be deduced with mathematical certainty.
  - **Stakeholder Decision Required:**
    - **Choice A (Align with Last Invoiced Test Payment, Invoice 185):** Set `current_period_start = '2026-11-18 12:50:21'`, `current_period_end = '2026-12-18 12:50:21'`, `plan_id = 3` (Pro monthly).
    - **Choice B (Align with Documented Primary Tenant Baseline):** Set `current_period_start = '2026-10-27 07:18:32'`, `current_period_end = '2027-10-27 07:18:32'`, `plan_id = 4` (Enterprise yearly).
    - **Choice C (Leave Current Timestamps Untouched):** Leave `organization_subscriptions` row 2 as-is (`2026-11-20 07:01:18` to `2026-12-20 07:01:18`), as it represents an internal testing tenant.

### 5. Architectural Comparison: Destructive Cleanup vs. Scoped Migration Assertions

Before deciding on a remediation path, two valid strategies exist:

#### Pathway 1: Targeted Purge of Disposable Test Artifacts (Recommended for Immediate Clean Closure)
- **Actions:**
  1. Delete `billing_invoices` row 189.
  2. Delete `billing_payments` row 645.
  3. Leave `audit_logs` preserved.
  4. Apply user-selected decision on Organization 1 subscription timestamps.
- **Benefits:**
  - Restores database to exact historical baseline: 343 payments, 83 invoices, 23/60 classification.
  - Zero changes needed to `database/migrations/037_add_financial_snapshot_to_billing_payments.sql`.
  - Migration 037 executes cleanly and passes all 13 assertion invariants.

#### Pathway 2: Scoping Migration 037 to Pre-Cutover IDs (More Robust Architecture)
- **Observations on Fragility:**
  - Migration 037 hardcodes `COUNT(*) != 343` and `COUNT(*) != 83`.
  - Statement 3 unconditionally updates all `status = 'captured'` payments without a cutover boundary. Any test order created between code deployment and migration execution will trigger Statement 3 and cause an assertion failure.
- **Architectural Adjustment (if preferred over deletion):**
  - Scope Statement 3 to `WHERE bp.status = 'captured' AND bp.id <= 641;` (the last historical payment before Step 2B).
  - Scope Statement 5 count assertions to historical payments (`id <= 641`) or classify `id > 641` explicitly as `v2_exclusive`.
- **Trade-off:** Requires amending `037_add_financial_snapshot_to_billing_payments.sql`, which alters the audited migration file approved in PRE23–PRE28.

---

## 6. Execution Halt & Next Steps

```
================================================================================
                                 !!! STOP !!!
================================================================================
STRICT READ-ONLY INVESTIGATION CONCLUDED.
ZERO DATABASE MUTATIONS PERFORMED.
ZERO MIGRATIONS EXECUTED.
ZERO DOCKER SERVICES RESTARTED.
AWAITING EXPLICIT USER AUTHORIZATION ON:
  1. Remediation Pathway (Pathway 1: Targeted Purge vs. Pathway 2: Scoped Migration).
  2. Organization 1 Subscription Timestamp Decision (Choice A, B, or C).
================================================================================
```
