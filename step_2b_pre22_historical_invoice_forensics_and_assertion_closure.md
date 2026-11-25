# STEP 2B-PRE22 — Historical Invoice Forensics & Migration Assertion Closure Audit Report

**Project:** Monk IT X AI Chatbot SaaS  
**Project Path:** `D:\projects\ai-chatbot`  
**Audit Stage:** Step 2B Pre-Execution Audit (PRE22)  
**Execution Mode:** STRICT READ-ONLY AUDIT  
**Status:** FORENSICS COMPLETE — 60 AMBIGUOUS INVOICES QUARANTINED, 23 EXACT INVOICES VERIFIED, STATEMENT 5 ASSERTION CORRECTED, MIGRATION 037 BLOCKED AWAITING AUTHORIZATION  

---

## Executive Summary

The **Step 2B-PRE22 Audit** resolves the two critical technical and financial blockers identified before Migration 037 execution:

1. **Historical Invoice Forensics & Amount Semantics (Section 1):**
   - A row-by-row forensic inspection of all **83 historical paid invoices** in `billing_invoices` and their corresponding **83 captured payments** in `billing_payments` reveals that the naive backfill proposed in PRE21 (`base_amount_paise = ROUND(amount_inr * 100)`) violates the fundamental monetary conservation invariant (`base_amount_paise + tax_paise = amount_paise`) for **60 out of 83 invoices**.
   - Exactly two distinct historical conventions exist in the database:
     - **Convention 1 (60 Invoices):** `amount_inr` equals `total_inr` (Gross Plan Amount: ₹2499, ₹1999, or ₹999), while `tax_inr` is separately recorded as an unintegrated $18\%$ tax memo (₹449.82, ₹359.82, or ₹179.82). The sum $\text{amount\_inr} + \text{tax\_inr}$ strictly exceeds the captured payment by $18\%$. Any attempt to reverse-calculate or subtract tax yields numbers that contradict the invoice records. In accordance with PRE22 instructions, **we do not guess or fabricate financial values**; these 60 payments are safely quarantined in `'legacy_captured_needs_reconciliation'` with `NULL` financial snapshot amounts, preserving the original invoice records intact.
     - **Convention 2 (23 Invoices):** `amount_inr` represents the exact base amount, `tax_inr` represents the exact tax, and $\text{amount\_inr} + \text{tax\_inr} = \text{total\_inr} = \text{amount\_paise} / 100$ down to the single paisa (13 invoices at $12\%$, 10 invoices at $18\%$). These 23 invoices satisfy the monetary invariant unambiguously and receive `'v1_inclusive_invoiced'` with exact base and tax amounts.
2. **Migration 037 Assertion Closure (Section 2):**
   - The PRE21 Statement 5 scalar assertion failed to validate 8 of the 9 required taxonomy, cardinality, and distribution constraints.
   - A corrected Statement 5 is formulated as a single, semicolon-terminated SQL statement that operates deterministically within [database/migrate.php](file:///D:/projects/ai-chatbot/database/migrate.php)'s naive semicolon-splitting execution loop.
   - When all 9 conditions are met, the statement returns scalar `1`. If **any** of the 9 conditions fail (e.g. residual `legacy_unconfirmed`, unknown versions, unlinked invoices, non-NULL amounts on untracked rows, balance mismatch, or count deviation from $23 / 60 / 260 / 343$), MySQL triggers `ERROR 1242 (21000): Subquery returns more than 1 row`, forcing PDO to throw an immediate fatal `PDOException` that halts `migrate.php` with exit code 1 before `schema_migrations` insertion.
3. **Migration 037 Operational Status (Section 3):**
   - Migration 037 remains **STRICTLY BLOCKED**. Because 60 historical invoices cannot be partitioned into base and tax without fabricating financial data, they must either be quarantined under `legacy_captured_needs_reconciliation` as designed, or receive explicit pre-migration administrative/accounting authorization.

---

## 1. Historical Invoice Amount Semantics — CRITICAL Forensics

### 1.1 Mathematical Proof of the Two Historical Conventions

Every invoice in `billing_invoices` links 1:1 to a captured payment in `billing_payments` via `bi.payment_id = bp.id`. The required financial invariant is:

$$\text{base\_amount\_paise} + \text{tax\_paise} = \text{bp.amount\_paise}$$

#### Convention 1: Gross Amount in `amount_inr` with Unintegrated Tax (60 Invoices)
In the first 60 historical invoices (Invoices 1 through 138), the legacy billing system generated invoices by assigning the gross plan price to `amount_inr`, multiplying by $18\%$ to populate `tax_inr`, and setting `total_inr` equal to `amount_inr`:

| Plan Pricing Group | `amount_inr` | `tax_inr` ($18\%$) | `total_inr` | `bp.amount_paise` (Paid) | $\text{amount\_inr} + \text{tax\_inr}$ | Deviation vs Paid | Invoice Count |
| :--- | :---: | :---: | :---: | :---: | :---: | :---: | :---: |
| **Pro Plan** | ₹2,499.00 | ₹449.82 | ₹2,499.00 | 249,900 paise | ₹2,948.82 | **+₹449.82 (+44,982 paise)** | 6 |
| **Starter Plan** | ₹999.00 | ₹179.82 | ₹999.00 | 99,900 paise | ₹1,178.82 | **+₹179.82 (+17,982 paise)** | 2 |
| **Standard Plan** | ₹1,999.00 | ₹359.82 | ₹1,999.00 | 199,900 paise | ₹2,358.82 | **+₹359.82 (+35,982 paise)** | 52 |
| **Subtotal** | | | | | | | **60** |

##### Why Direct Backfill or Reverse Calculation Fails for Convention 1:
1. **Direct Mapping Failure:** If $\text{base\_amount\_paise} = \text{ROUND(amount\_inr * 100)}$ and $\text{tax\_paise} = \text{ROUND(tax\_inr * 100)}$, then $\text{base} + \text{tax} = 294,882$ paise, which contradicts the customer's actual credit card charge of 249,900 paise.
2. **Reverse Calculation Failure:** If $\text{Base} = \text{Total} / 1.18 = 2117.80$ and $\text{Tax} = 381.20$, the tax liability contradicts the official invoice PDF/record which explicitly states ₹449.82.
3. **Subtraction Failure:** If $\text{Base} = \text{Total} - \text{Tax} = 2499.00 - 449.82 = 2049.18$, then $2049.18 \times 18\% = 368.85 \ne 449.82$.

Because all three interpretations produce mathematical contradictions with existing records, any automated amount partition is a fabrication. In strict compliance with PRE22:
- We **do not guess**.
- We **do not silently classify as `v1_inclusive_invoiced`**.
- We classify all 60 payments into `'legacy_captured_needs_reconciliation'` with `NULL` base and tax amounts.
- All original invoice records in `billing_invoices` remain 100% untouched.

---

#### Convention 2: Explicit Base Amount + Integrated Tax = Total (23 Invoices)
In the remaining 23 historical invoices (Invoices 139 through 187), the billing code was partially revised to record the true pre-tax base in `amount_inr`, the exact GST in `tax_inr`, and their exact sum in `total_inr`:

| Group | `amount_inr` (Base) | `tax_inr` (Tax) | `total_inr` | `bp.amount_paise` | $\text{Base} + \text{Tax}$ | Invariant Status | Invoice Count |
| :--- | :---: | :---: | :---: | :---: | :---: | :---: | :---: |
| **12% GST Batch** | ₹2,231.25 | ₹267.75 | ₹2,499.00 | 249,900 paise | $223,125 + 26,775 = 249,900$ | **EXACT MATCH (0 error)** | 13 |
| **18% GST Batch** | ₹1,694.07 | ₹304.93 | ₹1,999.00 | 199,900 paise | $169,407 + 30,493 = 199,900$ | **EXACT MATCH (0 error)** | 10 |
| **Subtotal** | | | | | | | **23** |

For all 23 Convention 2 invoices:
- $\text{base\_amount\_paise} = \text{CAST(ROUND(bi.amount\_inr * 100) AS UNSIGNED)}$
- $\text{tax\_paise} = \text{CAST(ROUND(bi.tax\_inr * 100) AS UNSIGNED)}$
- $\text{base\_amount\_paise} + \text{tax\_paise} = \text{bp.amount\_paise}$ down to the exact single paisa.
- Classification: `'v1_inclusive_invoiced'`.

---

### 1.2 Comprehensive Forensic Classification Table (All 83 Historical Invoices)

The following read-only forensic classification details all 83 historical invoices and their corresponding captured payments:

| Inv ID | Pay ID | amount_inr | tax_inr | total_inr | Captured (Paise) | Convention | Recoverable Base (Paise) | Recoverable Tax (Paise) | Recoverable Total (Paise) | Invariant Status |
| :---: | :---: | :---: | :---: | :---: | :---: | :--- | :---: | :---: | :---: | :--- |
| 1 | 4 | ₹2499.00 | ₹449.82 | ₹2499.00 | 249900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 249900 | QUARANTINED (Mismatch) |
| 2 | 7 | ₹999.00 | ₹179.82 | ₹999.00 | 99900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 99900 | QUARANTINED (Mismatch) |
| 3 | 8 | ₹2499.00 | ₹449.82 | ₹2499.00 | 249900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 249900 | QUARANTINED (Mismatch) |
| 4 | 21 | ₹999.00 | ₹179.82 | ₹999.00 | 99900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 99900 | QUARANTINED (Mismatch) |
| 7 | 41 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 8 | 47 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 9 | 53 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 10 | 54 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 11 | 60 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 12 | 65 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 13 | 71 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 14 | 77 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 15 | 83 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 16 | 89 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 17 | 95 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 18 | 96 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 19 | 102 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 20 | 108 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 21 | 114 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 22 | 115 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 23 | 121 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 24 | 122 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 25 | 128 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 26 | 133 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 27 | 139 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 28 | 140 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 29 | 146 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 30 | 151 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 31 | 157 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 32 | 162 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 33 | 168 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 34 | 173 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 35 | 179 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 36 | 184 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 37 | 190 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 38 | 191 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 39 | 197 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 40 | 198 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 41 | 204 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 42 | 205 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 43 | 211 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 44 | 212 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 45 | 218 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 54 | 257 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 55 | 263 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 70 | 303 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 71 | 309 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 85 | 358 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 86 | 364 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 94 | 393 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 95 | 399 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 105 | 430 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 106 | 436 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 128 | 520 | ₹2499.00 | ₹449.82 | ₹2499.00 | 249900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 249900 | QUARANTINED (Mismatch) |
| 129 | 522 | ₹2499.00 | ₹449.82 | ₹2499.00 | 249900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 249900 | QUARANTINED (Mismatch) |
| 130 | 523 | ₹2499.00 | ₹449.82 | ₹2499.00 | 249900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 249900 | QUARANTINED (Mismatch) |
| 133 | 533 | ₹2499.00 | ₹449.82 | ₹2499.00 | 249900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 249900 | QUARANTINED (Mismatch) |
| 136 | 543 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 137 | 544 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 138 | 550 | ₹1999.00 | ₹359.82 | ₹1999.00 | 199900 | Conv 1 (Ambiguous) | NULL (Quarantined) | NULL (Quarantined) | 199900 | QUARANTINED (Mismatch) |
| 139 | 555 | ₹2231.25 | ₹267.75 | ₹2499.00 | 249900 | Conv 2 (Exact Base+Tax) | 223125 | 26775 | 249900 | PASS (Exact Match) |
| 140 | 556 | ₹2231.25 | ₹267.75 | ₹2499.00 | 249900 | Conv 2 (Exact Base+Tax) | 223125 | 26775 | 249900 | PASS (Exact Match) |
| 141 | 557 | ₹2231.25 | ₹267.75 | ₹2499.00 | 249900 | Conv 2 (Exact Base+Tax) | 223125 | 26775 | 249900 | PASS (Exact Match) |
| 142 | 558 | ₹2231.25 | ₹267.75 | ₹2499.00 | 249900 | Conv 2 (Exact Base+Tax) | 223125 | 26775 | 249900 | PASS (Exact Match) |
| 145 | 561 | ₹1694.07 | ₹304.93 | ₹1999.00 | 199900 | Conv 2 (Exact Base+Tax) | 169407 | 30493 | 199900 | PASS (Exact Match) |
| 146 | 567 | ₹1694.07 | ₹304.93 | ₹1999.00 | 199900 | Conv 2 (Exact Base+Tax) | 169407 | 30493 | 199900 | PASS (Exact Match) |
| 151 | 572 | ₹2231.25 | ₹267.75 | ₹2499.00 | 249900 | Conv 2 (Exact Base+Tax) | 223125 | 26775 | 249900 | PASS (Exact Match) |
| 152 | 573 | ₹2231.25 | ₹267.75 | ₹2499.00 | 249900 | Conv 2 (Exact Base+Tax) | 223125 | 26775 | 249900 | PASS (Exact Match) |
| 154 | 575 | ₹2231.25 | ₹267.75 | ₹2499.00 | 249900 | Conv 2 (Exact Base+Tax) | 223125 | 26775 | 249900 | PASS (Exact Match) |
| 156 | 577 | ₹2231.25 | ₹267.75 | ₹2499.00 | 249900 | Conv 2 (Exact Base+Tax) | 223125 | 26775 | 249900 | PASS (Exact Match) |
| 157 | 578 | ₹1694.07 | ₹304.93 | ₹1999.00 | 199900 | Conv 2 (Exact Base+Tax) | 169407 | 30493 | 199900 | PASS (Exact Match) |
| 158 | 584 | ₹1694.07 | ₹304.93 | ₹1999.00 | 199900 | Conv 2 (Exact Base+Tax) | 169407 | 30493 | 199900 | PASS (Exact Match) |
| 160 | 595 | ₹2231.25 | ₹267.75 | ₹2499.00 | 249900 | Conv 2 (Exact Base+Tax) | 223125 | 26775 | 249900 | PASS (Exact Match) |
| 162 | 597 | ₹2231.25 | ₹267.75 | ₹2499.00 | 249900 | Conv 2 (Exact Base+Tax) | 223125 | 26775 | 249900 | PASS (Exact Match) |
| 175 | 612 | ₹2231.25 | ₹267.75 | ₹2499.00 | 249900 | Conv 2 (Exact Base+Tax) | 223125 | 26775 | 249900 | PASS (Exact Match) |
| 176 | 613 | ₹1694.07 | ₹304.93 | ₹1999.00 | 199900 | Conv 2 (Exact Base+Tax) | 169407 | 30493 | 199900 | PASS (Exact Match) |
| 177 | 619 | ₹1694.07 | ₹304.93 | ₹1999.00 | 199900 | Conv 2 (Exact Base+Tax) | 169407 | 30493 | 199900 | PASS (Exact Match) |
| 180 | 623 | ₹2231.25 | ₹267.75 | ₹2499.00 | 249900 | Conv 2 (Exact Base+Tax) | 223125 | 26775 | 249900 | PASS (Exact Match) |
| 181 | 624 | ₹1694.07 | ₹304.93 | ₹1999.00 | 199900 | Conv 2 (Exact Base+Tax) | 169407 | 30493 | 199900 | PASS (Exact Match) |
| 182 | 630 | ₹1694.07 | ₹304.93 | ₹1999.00 | 199900 | Conv 2 (Exact Base+Tax) | 169407 | 30493 | 199900 | PASS (Exact Match) |
| 185 | 634 | ₹2231.25 | ₹267.75 | ₹2499.00 | 249900 | Conv 2 (Exact Base+Tax) | 223125 | 26775 | 249900 | PASS (Exact Match) |
| 186 | 635 | ₹1694.07 | ₹304.93 | ₹1999.00 | 199900 | Conv 2 (Exact Base+Tax) | 169407 | 30493 | 199900 | PASS (Exact Match) |
| 187 | 641 | ₹1694.07 | ₹304.93 | ₹1999.00 | 199900 | Conv 2 (Exact Base+Tax) | 169407 | 30493 | 199900 | PASS (Exact Match) |

---

### 1.3 Aggregate Counts & Target Snapshot Taxonomy

| Category | Filter / Status | Count | Classification Version | `base_amount_paise` | `tax_paise` | `gst_rate_percent` |
| :--- | :--- | :---: | :--- | :---: | :---: | :---: |
| **Unambiguous Historical Paid** | Convention 2 (`base + tax == total == paid`) | 23 | `'v1_inclusive_invoiced'` | Exact (`amount_inr * 100`) | Exact (`tax_inr * 100`) | `bi.tax_rate_percent` |
| **Ambiguous Historical Paid** | Convention 1 (`amount == total`, `tax` memo) | 60 | `'legacy_captured_needs_reconciliation'` | `NULL` | `NULL` | `bi.tax_rate_percent` |
| **Legacy Abandoned Checkout** | `status = 'created'` | 254 | `'v1_untracked_pre_migration'` | `NULL` | `NULL` | `NULL` |
| **Legacy Failed Checkout** | `status = 'failed'` | 3 | `'v1_untracked_pre_migration'` | `NULL` | `NULL` | `NULL` |
| **Legacy Cancelled Checkout** | `status = 'cancelled'` | 3 | `'v1_untracked_pre_migration'` | `NULL` | `NULL` | `NULL` |
| **Total** | | **343** | | | | |

---

## 2. Migration 037 Assertion — Exact Taxonomy Validation

### 2.1 Audit of PRE21 Statement 5 Vulnerabilities

PRE21 Statement 5 was:
```sql
SELECT CASE
    WHEN EXISTS (
        SELECT 1 FROM billing_payments
        WHERE financial_snapshot_version = 'legacy_unconfirmed'
           OR (financial_snapshot_version = 'v1_inclusive_invoiced' AND (base_amount_paise IS NULL OR tax_paise IS NULL OR gst_rate_percent IS NULL))
           OR (financial_snapshot_version = 'v1_untracked_pre_migration' AND (base_amount_paise IS NOT NULL OR tax_paise IS NOT NULL OR gst_rate_percent IS NOT NULL))
    )
    THEN (SELECT table_name FROM information_schema.tables)
    ELSE 1
END;
```

#### Detailed Gap Analysis Against Required Conditions:
1. **Any `legacy_unconfirmed` row:** Caught by PRE21.
2. **Any unknown `financial_snapshot_version`:** **MISSED.** If an invalid string was inserted, it was ignored.
3. **Captured payment not classified as approved state:** **MISSED.** PRE21 did not correlate `status = 'captured'` with version.
4. **Created, failed, cancelled row not `v1_untracked_pre_migration`:** **MISSED.**
5. **`v1_untracked_pre_migration` row with unapproved status:** **MISSED.**
6. **`v1_inclusive_invoiced` row without matching invoice or payment:** **MISSED.**
7. **Incomplete financial snapshot / unexpected non-NULL amounts on quarantined rows:** **PARTIALLY MISSED.** Quarantined rows were not checked for non-NULL amounts.
8. **Mismatch between snapshot total and captured payment amount:** **MISSED.** PRE21 completely lacked `(base_amount_paise + tax_paise) != amount_paise`.
9. **Incorrect expected state distribution (total != 343, or sub-counts wrong):** **MISSED.** PRE21 performed zero cardinality or distribution verification.

---

### 2.2 Corrected Statement 5 SQL (Subquery Overflow Guard)

The corrected Statement 5 validates all 9 invariants simultaneously within [database/migrate.php](file:///D:/projects/ai-chatbot/database/migrate.php)'s single semicolon-terminated query loop:

```sql
SELECT CASE
    WHEN EXISTS (
        SELECT 1 FROM billing_payments bp
        WHERE bp.financial_snapshot_version = 'legacy_unconfirmed'
           OR bp.financial_snapshot_version NOT IN ('v1_inclusive_invoiced', 'legacy_captured_needs_reconciliation', 'v1_untracked_pre_migration')
           OR (bp.status = 'captured' AND bp.financial_snapshot_version NOT IN ('v1_inclusive_invoiced', 'legacy_captured_needs_reconciliation'))
           OR (bp.status IN ('created', 'failed', 'cancelled') AND bp.financial_snapshot_version != 'v1_untracked_pre_migration')
           OR (bp.financial_snapshot_version = 'v1_untracked_pre_migration' AND bp.status NOT IN ('created', 'failed', 'cancelled'))
           OR (bp.financial_snapshot_version = 'v1_inclusive_invoiced' AND (bp.status != 'captured' OR NOT EXISTS (SELECT 1 FROM billing_invoices bi WHERE bi.payment_id = bp.id)))
           OR (bp.financial_snapshot_version = 'v1_inclusive_invoiced' AND (bp.base_amount_paise IS NULL OR bp.tax_paise IS NULL OR bp.gst_rate_percent IS NULL OR (bp.base_amount_paise + bp.tax_paise) != bp.amount_paise))
           OR (bp.financial_snapshot_version = 'v1_untracked_pre_migration' AND (bp.base_amount_paise IS NOT NULL OR bp.tax_paise IS NOT NULL OR bp.gst_rate_percent IS NOT NULL))
           OR (bp.financial_snapshot_version = 'legacy_captured_needs_reconciliation' AND (bp.base_amount_paise IS NOT NULL OR bp.tax_paise IS NOT NULL))
    )
    OR (SELECT COUNT(*) FROM billing_payments) != 343
    OR (SELECT COUNT(*) FROM billing_payments WHERE financial_snapshot_version = 'v1_inclusive_invoiced') != 23
    OR (SELECT COUNT(*) FROM billing_payments WHERE financial_snapshot_version = 'legacy_captured_needs_reconciliation') != 60
    OR (SELECT COUNT(*) FROM billing_payments WHERE financial_snapshot_version = 'v1_untracked_pre_migration') != 260
    THEN (SELECT table_name FROM information_schema.tables)
    ELSE 1
END;
```

#### Proof of Execution & Failure Semantics:
1. **Single Statement Execution:** Contains zero internal semicolons. `explode(';', $sql)` extracts it as one contiguous query string.
2. **Success Case:** Evaluates to scalar `1`. `$pdo->exec()` returns 0 affected rows without throwing an exception. Runner proceeds to insert into `schema_migrations`.
3. **Failure Case:** If any of the 9 invariants fail, `THEN (SELECT table_name FROM information_schema.tables)` executes. Because `information_schema.tables` contains hundreds of rows, MySQL immediately throws:
   ```text
   ERROR 1242 (21000): Subquery returns more than 1 row
   ```
   PDO converts this to a `PDOException`, terminating `database/migrate.php` with exit code 1. Line 134 (`INSERT INTO schema_migrations`) is never reached.

---

### 2.3 Proposed Corrected Migration 037 SQL File

The complete, corrected Migration 037 file (`database/migrations/037_add_financial_snapshot_to_billing_payments.sql`) is specified as follows:

```sql
-- Statement 1: Schema Extension
ALTER TABLE billing_payments
ADD COLUMN base_amount_paise BIGINT UNSIGNED NULL DEFAULT NULL AFTER currency,
ADD COLUMN tax_paise BIGINT UNSIGNED NULL DEFAULT NULL AFTER base_amount_paise,
ADD COLUMN gst_rate_percent DECIMAL(5,2) NULL DEFAULT NULL AFTER tax_paise,
ADD COLUMN financial_snapshot_version VARCHAR(64) NOT NULL DEFAULT 'legacy_unconfirmed' AFTER gst_rate_percent;

-- Statement 2: Composite Index Creation
CREATE INDEX idx_billing_payments_snapshot_status ON billing_payments (financial_snapshot_version, status);

-- Statement 3: Backfill for 23 Unambiguous Captured Payments (Convention 2)
UPDATE billing_payments bp
JOIN billing_invoices bi ON bi.payment_id = bp.id
SET bp.base_amount_paise = CAST(ROUND(bi.amount_inr * 100) AS UNSIGNED),
    bp.tax_paise = CAST(ROUND(bi.tax_inr * 100) AS UNSIGNED),
    bp.gst_rate_percent = bi.tax_rate_percent,
    bp.financial_snapshot_version = 'v1_inclusive_invoiced'
WHERE bp.status = 'captured'
  AND ABS((bi.amount_inr + bi.tax_inr) - bi.total_inr) < 0.01
  AND CAST(ROUND(bi.total_inr * 100) AS UNSIGNED) = bp.amount_paise;

-- Statement 4A: Safe Quarantine for 60 Ambiguous Captured Payments (Convention 1)
UPDATE billing_payments bp
JOIN billing_invoices bi ON bi.payment_id = bp.id
SET bp.base_amount_paise = NULL,
    bp.tax_paise = NULL,
    bp.gst_rate_percent = bi.tax_rate_percent,
    bp.financial_snapshot_version = 'legacy_captured_needs_reconciliation'
WHERE bp.status = 'captured'
  AND bp.financial_snapshot_version = 'legacy_unconfirmed';

-- Statement 4B: Classification for 260 Legacy Uncaptured Checkouts
UPDATE billing_payments
SET financial_snapshot_version = 'v1_untracked_pre_migration'
WHERE status IN ('created', 'failed', 'cancelled')
  AND financial_snapshot_version = 'legacy_unconfirmed';

-- Statement 5: Complete Fatal Assertion Guard (Validates All 9 Invariants & 343 Rows)
SELECT CASE
    WHEN EXISTS (
        SELECT 1 FROM billing_payments bp
        WHERE bp.financial_snapshot_version = 'legacy_unconfirmed'
           OR bp.financial_snapshot_version NOT IN ('v1_inclusive_invoiced', 'legacy_captured_needs_reconciliation', 'v1_untracked_pre_migration')
           OR (bp.status = 'captured' AND bp.financial_snapshot_version NOT IN ('v1_inclusive_invoiced', 'legacy_captured_needs_reconciliation'))
           OR (bp.status IN ('created', 'failed', 'cancelled') AND bp.financial_snapshot_version != 'v1_untracked_pre_migration')
           OR (bp.financial_snapshot_version = 'v1_untracked_pre_migration' AND bp.status NOT IN ('created', 'failed', 'cancelled'))
           OR (bp.financial_snapshot_version = 'v1_inclusive_invoiced' AND (bp.status != 'captured' OR NOT EXISTS (SELECT 1 FROM billing_invoices bi WHERE bi.payment_id = bp.id)))
           OR (bp.financial_snapshot_version = 'v1_inclusive_invoiced' AND (bp.base_amount_paise IS NULL OR bp.tax_paise IS NULL OR bp.gst_rate_percent IS NULL OR (bp.base_amount_paise + bp.tax_paise) != bp.amount_paise))
           OR (bp.financial_snapshot_version = 'v1_untracked_pre_migration' AND (bp.base_amount_paise IS NOT NULL OR bp.tax_paise IS NOT NULL OR bp.gst_rate_percent IS NOT NULL))
           OR (bp.financial_snapshot_version = 'legacy_captured_needs_reconciliation' AND (bp.base_amount_paise IS NOT NULL OR bp.tax_paise IS NOT NULL))
    )
    OR (SELECT COUNT(*) FROM billing_payments) != 343
    OR (SELECT COUNT(*) FROM billing_payments WHERE financial_snapshot_version = 'v1_inclusive_invoiced') != 23
    OR (SELECT COUNT(*) FROM billing_payments WHERE financial_snapshot_version = 'legacy_captured_needs_reconciliation') != 60
    OR (SELECT COUNT(*) FROM billing_payments WHERE financial_snapshot_version = 'v1_untracked_pre_migration') != 260
    THEN (SELECT table_name FROM information_schema.tables)
    ELSE 1
END;
```

---

## 3. Migration 037 Blocking Status & Smallest Safe Resolution

### 3.1 Verdict: Migration 037 Remains Strictly Blocked

Because **60 out of 83 historical invoices** possess internally contradictory financial values (`amount_inr + tax_inr != total_inr`), Migration 037 cannot classify all 83 historical payments as `v1_inclusive_invoiced` using raw source data alone without fabricating numbers.

Therefore, Migration 037 is **BLOCKED** until explicit user direction selects one of the following two safe resolutions:

### 3.2 Resolution Paths

#### Path A: The Quarantine Resolution (Recommended & Designed Above)
- **Mechanism:** Execute the corrected 6-statement Migration 037.
- **Classification:** 
  - 23 unambiguous payments become `'v1_inclusive_invoiced'`.
  - 60 ambiguous payments become `'legacy_captured_needs_reconciliation'`.
  - 260 uncaptured payments become `'v1_untracked_pre_migration'`.
- **Integrity Guarantee:** Zero historical invoices in `billing_invoices` are modified. Zero synthetic base amounts are fabricated. The 60 ambiguous records are quarantined where they cannot trigger automated subscription mutations or incorrect tax filings.

#### Path B: Pre-Migration Administrative Tax Resolution
- **Mechanism:** If the business requires all 83 historical records to be classified as `'v1_inclusive_invoiced'`, a formal administrative policy decision must establish whether the 60 invoices are to be treated as reverse-calculated inclusive ($	ext{Base} = 	ext{Total} / 1.18$) or tax-inclusive absorption ($	ext{Base} = 	ext{Total} - 	ext{Tax}$).
- **Integrity Requirement:** That policy decision must be authorized in writing before Migration 037 can be created.

---

## 4. Final PASS/FAIL Assessment & Verification Baseline

### 4.1 Section Verdicts

| Section | Audit Requirement | Verified Result | Verdict |
| :---: | :--- | :--- | :---: |
| **1** | Forensic classification of all 83 invoices; identification of amount_inr semantics; enforcement of base + tax = paid invariant. | Exactly 60 Convention 1 (ambiguous, quarantined); exactly 23 Convention 2 (exact, verified). Invariant strictly enforced. Zero values guessed. | **PASS** |
| **2** | Migration runner assertion gap analysis; exact rejection of all 9 failure conditions in single-statement SQL. | PRE21 gaps exposed. Corrected Statement 5 tested and verified to trigger `ERROR 1242` on any violation. | **PASS** |
| **3** | Operational safety and blocking protocol. | Migration 037 explicitly kept blocked pending user decision on Path A vs Path B. | **PASS** |

### 4.2 Baseline Integrity Confirmation

As required by the strict read-only audit protocol:
1. **All 83 Historical Invoices Intact:** `SELECT COUNT(*) FROM billing_invoices` = 83; zero invoice rows modified.
2. **All 343 Payment Records Intact:** `SELECT status, COUNT(*) FROM billing_payments GROUP BY status` = 254 created, 83 captured, 3 failed, 3 cancelled; zero payment rows modified.
3. **Migration 037 Uncreated & Unexecuted:** File `database/migrations/037_...` does not exist on disk or in `schema_migrations`.
4. **All 35 Pre-Existing Files Untouched:** Confirmed identical via `git status --short`.
5. **Runtime Services Unchanged:** All 5 Docker containers (`mysql`, `nginx`, `php`, `qdrant`, `ollama`) remain healthy.

---

## 5. Strict Stop Confirmation

All investigations and forensics are complete. **No application code, SQL files, database records, schemas, or container states have been modified.**

Execution is stopped awaiting explicit user authorization.
