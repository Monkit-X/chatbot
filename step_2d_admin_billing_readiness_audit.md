# STEP 2D — SUPER ADMIN BILLING UI INTEGRATION READINESS AUDIT
## STRICT READ-ONLY AUDIT REPORT

**Project:** Monk IT X AI Chatbot SaaS  
**Project Path:** `D:\projects\ai-chatbot`  
**Execution Timestamp:** 2026-11-20 18:40 IST  
**Audit Mode:** STRICT READ-ONLY (No code modified, no database records altered, zero mutations)

---

## 1. Executive Summary & Readiness Decision

### 1.1 Readiness Decision: NOT READY FOR PRODUCTION WITHOUT REMEDIATION
**Status:** **PARTIALLY IMPLEMENTED WITH CRITICAL SAFETY DEFECTS**

The Super Admin portal contains substantial, mature foundations for billing and subscription management across two dedicated modules (`/admin/billing/` and `/admin/subscriptions/`) and supporting services (`AdminBillingService`, `AdminSubscriptionService`). Core financial aggregation, server-side pagination, search, and centralized organization classification operate solidly.

However, the existing implementation **cannot be certified for production deployment** in its current state due to six critical defects and architectural inconsistencies:

1. **Quarantine Invisibility (Payment Management):**  
   Neither `AdminBillingService::listPayments()` nor `getPaymentDetail()` queries or exposes `financial_snapshot_version`. Consequently, quarantined legacy payments (specifically Payment ID #645 with version `legacy_captured_needs_reconciliation`) are rendered in the Super Admin UI with a standard green "captured" badge, indistinguishable from verified historical or v2 payments.
2. **Historical Invoice Mutation Vulnerability (Invoice Management):**  
   The endpoint `/api/admin/billing/index.php` exposes an unconstrained `update_invoice_status` action, paired with an "Update" button on every invoice row in `/admin/billing/js/billing.js`. Super Admins can arbitrarily alter the status of historical paid invoices (Invoices #1–#83 and #189) to `pending` or `void`, violating accounting immutability and introducing split-brain financial records.
3. **Inverted GST-Inclusive Math in Tenant Plan Change (Financial Safety):**  
   On the Tenant Detail page (`/admin/tenants/detail.html` & `public/admin/tenants/js/detail.js` lines 581–584), the "Informational Financial Breakdown" in the plan change modal calculates GST backwards using obsolete gross-inclusive division (`base = gross / (1 + rate/100)`) rather than the deployed GST-exclusive multiplication (`tax = round(base * rate / 100)`), displaying misleading subtotal, tax, and total figures to administrators.
4. **Silent 18% GST Fallbacks (GST Configuration):**  
   Multiple frontend scripts (`public/admin/subscriptions/js/subscriptions.js` lines 224 and 384, `public/admin/tenants/js/detail.js` line 581) and backend service fallbacks (`AdminSubscriptionService::updatePlanConfiguration` line 584) silently inject `18.00%` when `gst_rate_percent` is null or undefined, violating fail-closed accounting principles.
5. **Disconnected Zombie GST Setting (System Settings):**  
   The System Settings page (`/admin/settings/`) exposes a "Default Tax / GST Rate (%)" input that persists to `system_settings.billing_tax_rate`. This setting is **completely disconnected** from `BillingService`, `plans.gst_rate_percent`, and checkout order creation, misleading administrators into believing they have modified platform tax policy.
6. **Parallel Conflicting Override Pathways:**  
   The Super Admin portal contains two separate UI modules (`/admin/billing/` and `/admin/subscriptions/`) that provide duplicate and conflicting controls for plans and subscriptions. The modal on `/admin/billing/` submits to a legacy monolithic handler in `/api/admin/billing/index.php` that bypasses `AdminSubscriptionService`, ignores `organizations.status`, and lacks GST rate configuration entirely.

---

## 2. Existing Super Admin Billing Modules & Exact File Paths

### 2.1 Frontend User Interface Files
| Module / View | File Path | Primary Purpose |
| :--- | :--- | :--- |
| **Billing Ledger** | `public/admin/billing/index.html` | Overview KPIs, Payments Ledger, Invoices Ledger, Org Billing State, Plans Table, Subscriptions Table |
| **Billing JavaScript** | `public/admin/billing/js/billing.js` | Client-side controller for `/admin/billing/`: data fetching, pagination, filtering, modal management |
| **Subscriptions Console** | `public/admin/subscriptions/index.html` | Organization Subscriptions, Paid Plan Config, 72-Hour Free Trial Policy, Immutable Audit History |
| **Subscriptions JS** | `public/admin/subscriptions/js/subscriptions.js` | Controller for `/admin/subscriptions/`: lifecycle execution, plan config updates, trial policy updates |
| **Tenant Detail View** | `public/admin/tenants/detail.html` | Per-tenant profile, Tab 9 Invoices list, Modal 2 "Change Subscription Plan" |
| **Tenant Detail JS** | `public/admin/tenants/js/detail.js` | Client-side controller for tenant detail, plan change handler, breakdown calculation |
| **System Settings View** | `public/admin/settings/index.html` | Section 8 "Billing & Payment Gateway" (Razorpay keys, zombie tax rate input) |
| **System Settings JS** | `public/admin/settings/js/settings.js` | Client-side handler for saving system settings |
| **Admin Shell / Nav** | `public/admin/components/admin-shell.js` | Sidebar navigation rendering (defines `/admin/billing/` and `/admin/subscriptions/` menu items) |
| **Admin Stylesheet** | `public/admin/components/admin-common.css` | Core UI design tokens, tables, badges, modals, toolbars, pagination bars |

### 2.2 Backend Service & Domain Layer Files
| Service Class | File Path | Primary Responsibilities |
| :--- | :--- | :--- |
| `AdminBillingService` | `app/Services/AdminBillingService.php` | Normalized MRR/ARR calculation, aggregate overview metrics, paginated payment/invoice queries, org billing classification |
| `AdminSubscriptionService`| `app/Services/AdminSubscriptionService.php`| Subscription metrics, plan configuration updates (with GST validation), trial policy, lifecycle actions, tenant plan changes |
| `SubscriptionEntitlementService`| `app/Services/SubscriptionEntitlementService.php`| Centralized tenant feature flags, quotas (agents, messages, team, storage), operational checks |
| `BillingConfig` | `app/Services/BillingConfig.php` | Server-side Razorpay keys, webhook secret, environment configuration |
| `AdminAuth` | `app/Auth/AdminAuth.php` | Admin session management, role verification (`requireSuperAdmin`, `requireLogin`), CSRF validation |

---

## 3. Existing Backend Endpoints & Service Methods

### 3.1 Super Admin Billing API Endpoints (`public/api/admin/billing/`)
* **`index.php` (Legacy Monolithic Handler):**
  * `GET`: Aggregates `AdminBillingService::getOverviewMetrics()`, `getPlansWithNormalizedMrr()`, raw subscription list, `listInvoices()`, and `listPayments()`.
  * `POST`: Handles legacy actions: `preview_plan`, `update_plan` (omits GST rate), `archive_plan`, `create_plan` (omits GST rate), `suspend_subscription`, `reactivate_subscription`, `extend_trial`, `update_subscription` (crude bypass), `update_invoice_status` (unconstrained mutation).
* **`payments.php`:**
  * `GET`: Paginated, filtered payment ledger via `AdminBillingService::listPayments($pdo, $_GET)`.
* **`payment-detail.php`:**
  * `GET`: Single payment detail with linked invoice and sanitized audit events via `AdminBillingService::getPaymentDetail($pdo, $id)`.
* **`invoices.php`:**
  * `GET`: Paginated, filtered invoice ledger via `AdminBillingService::listInvoices($pdo, $_GET)`.
* **`invoice-detail.php`:**
  * `GET`: Single invoice detail via `AdminBillingService::getInvoiceDetail($pdo, $id)`. Supports `format=html` for printable statements.
* **`organizations.php`:**
  * `GET`: Paginated organization billing state view via `AdminBillingService::listOrganizationBilling($pdo, $_GET)`.
* **`export.php`:**
  * `GET`: CSV export for `payments` or `invoices`. Hardcoded to `per_page = 100`.

### 3.2 Super Admin Subscriptions API Endpoints (`public/api/admin/subscriptions/`)
* **`index.php`:** `GET` overview metrics, all plans, trial configuration, and paginated subscriptions via `AdminSubscriptionService`.
* **`detail.php`:** `GET` full subscription detail for an organization ID.
* **`lifecycle.php`:** `POST` safe lifecycle actions (`suspend`, `reactivate`, `cancel`) via `AdminSubscriptionService::performLifecycleAction()`.
* **`plans.php`:** `GET` catalog; `POST` plan configuration update via `AdminSubscriptionService::updatePlanConfiguration()`.
* **`trial.php`:** `GET`/`POST` trial policy via `AdminSubscriptionService::updateTrialConfiguration()`.
* **`history.php`:** `GET` immutable subscription audit log history via `AdminSubscriptionService::listSubscriptionHistory()`.

### 3.3 Supporting Tenant & Settings Endpoints
* **`public/api/admin/tenants/detail.php`:**
  * `POST action=change_plan`: Super Admin plan change override via `AdminSubscriptionService::changeTenantPlan()`.
* **`public/api/admin/settings/index.php`:**
  * `POST`: Persists general system settings including `billing_tax_rate` to `system_settings` table.

---

## 4. Feature-by-Feature PASS / PARTIAL / FAIL Assessment

| # | Feature / Functional Area | Status | Audit Findings & Verification Detail |
| :- | :--- | :---: | :--- |
| **A1** | **Admin Billing Overview (KPIs)** | **PASS** | `AdminBillingService::getOverviewMetrics()` accurately calculates MRR (normalizing yearly plans by 12, excluding Free/trials), ARR, total captured revenue, cycle breakdown, pending/failed/cancelled counts. |
| **A2** | **Navigation & Shell Integration** | **PARTIAL** | Super Admin sidebar exposes both `/admin/billing/` and `/admin/subscriptions/` in parallel. Navigation works, but having two separate billing tabs with overlapping/conflicting functionality causes confusion. |
| **B1** | **Org Subscription Visibility** | **PASS** | Authoritative 7-state taxonomy (`active_paid`, `trialing`, `expired_trial`, `expired_paid`, `suspended`, `pending_payment`, `no_plan`) correctly distinguishes trial vs paid access. |
| **B2** | **Plan Change Override (`detail.php`)** | **PARTIAL** | Backend persistence via `AdminSubscriptionService::changeTenantPlan()` safely checks deletion queues, validates 0%–100% GST, updates timestamps, and writes audit logs. However, frontend modal computes inverted inclusive GST math. |
| **B3** | **Subscription Status Override (`billing/index.php`)**| **FAIL** | Modal 2 on `/admin/billing/` calls `action=update_subscription` on `/api/admin/billing/index.php`. This crude handler updates `organization_subscriptions` directly without updating `organizations.status`, verifying captured payment, or logging organization ID. |
| **C1** | **Payment Ledger & Gateway References** | **PASS** | `listPayments()` correctly lists Razorpay Order ID, Razorpay Payment ID, amounts, statuses, timestamps, organization, customer, and associated invoice ID. |
| **C2** | **Payment Status Filtering & Sort** | **PASS** | Allows filtering by status (`captured`, `created`, `authorized`, `failed`, `cancelled`, `refunded`, `pending`), plan ID, interval, date ranges, and sorting by ID, amount, created_at. |
| **C3** | **Financial Snapshot & Quarantine Visibility** | **FAIL** | `AdminBillingService::listPayments()` and `getPaymentDetail()` do NOT query `financial_snapshot_version`. Quarantined payment #645 (`legacy_captured_needs_reconciliation`) displays with a standard green "captured" badge. |
| **C4** | **Reconciliation Workflow Enforcement** | **PASS** | No unauthorized automated reconciliation exists in the codebase. Quarantined payments cannot be silently flipped to `reconciled_admin_authorized`. |
| **D1** | **Invoice Listing & Detail View** | **PASS** | Server-side paginated, searchable by invoice #, organization, or Razorpay IDs. Renders clean detail modal and printable HTML statement. |
| **D2** | **Historical vs Exclusive GST Presentation** | **FAIL** | Neither listing nor detail displays `tax_rate_percent` or indicates whether an invoice was generated under the historical inclusive model (Invoices 1–83) vs new exclusive model (Invoice 189). |
| **D3** | **Protection Against Modifying Invoices** | **FAIL** | `/api/admin/billing/index.php` (`update_invoice_status`) and `/admin/billing/js/billing.js` ("Update" button) allow Super Admins to arbitrarily change the status of ANY historical paid invoice to `pending` or `void`. Zero immutability protection. |
| **E1** | **Configured GST Rate Visibility** | **PARTIAL** | Displayed in `/admin/subscriptions/` plan table (`18% GST`). Completely absent from `/admin/billing/` plan table and `/admin/tenants/detail.html` invoice table. |
| **E2** | **Explicit 0% GST Support** | **PASS** | Supported in `AdminSubscriptionService::updatePlanConfiguration()` (`0.0 <= rate <= 100.0`). 0% GST is correctly handled without throwing errors. |
| **E3** | **Silent 18% Fallback Prevention** | **FAIL** | Multiple occurrences of `?? 18` or default `'18.00'` exist in `subscriptions.js` (lines 224, 384), `detail.js` (line 581), and `AdminSubscriptionService.php` (line 584). |
| **E4** | **GST Configuration Editability & Audit** | **PARTIAL** | Fully editable with audit logs via `/api/admin/subscriptions/plans.php`. However, `/admin/billing/`'s "Edit Plan" modal omits GST rate entirely, and "New Plan" creation forces MySQL default without admin input. |
| **E5** | **System Settings Disconnection** | **FAIL** | `/admin/settings/` exposes "Default Tax / GST Rate (%)" which saves to `system_settings.billing_tax_rate`, but this setting is completely dead and ignored across all billing operations. |
| **F1** | **Authentication & Super Admin RBAC** | **PASS** | All mutating operations enforce `AdminAuth::requireSuperAdmin()`. Read-only operations enforce `AdminAuth::requireLogin()`. |
| **F2** | **CSRF Protection** | **PASS** | All state-changing POST endpoints enforce `AdminAuth::requireCsrfToken()`. Header `X-CSRF-Token` is properly injected via `AdminShell.getCsrfHeaders()`. |
| **F3** | **Audit Trail Completeness** | **PARTIAL** | Actions in `AdminSubscriptionService` write structured JSON audit logs with previous vs new values. However, actions in `/api/admin/billing/index.php` write `organization_id = NULL` and `user_id = NULL`. |
| **G1** | **Data Export Reliability** | **PARTIAL** | CSV export works for payments and invoices, but is hardcoded to `per_page = 100`, truncating 245 payments out of the 345 total. Snapshot version is not included in export. |

---

## 5. Payment and Invoice Historical-State Handling

### 5.1 Payment Snapshot Architecture Compliance
Under Migration 037, `billing_payments` contains the `financial_snapshot_version` ENUM column with five permissible values:
1. `v1_inclusive_invoiced`: Historical captured payments (IDs $\le 644$) with corresponding recoverable invoices.
2. `v1_untracked_pre_migration`: Historical uncaptured, failed, or cancelled payments (IDs $\le 644$).
3. `legacy_captured_needs_reconciliation`: Quarantined synthetic test artifact (Payment ID #645).
4. `v2_exclusive`: Deployed GST-exclusive billing payments (Payment ID #646 onward).
5. `reconciled_admin_authorized`: Manually audited and approved reconciliation transition (no records currently exist).

#### Current Implementation Flaw:
`AdminBillingService::listPayments()` (lines 360–395) and `getPaymentDetail()` (lines 420–455) do not select:
* `pay.financial_snapshot_version`
* `pay.base_amount_paise`
* `pay.tax_amount_paise`
* `pay.gst_rate_percent`

As a result, Payment ID #645 is rendered in `/admin/billing/` with a standard green "captured" badge:
```html
<td><span class="badge badge-success">captured</span></td>
```
This directly violates Requirement 3: *"No quarantined payment should be represented as reconciled or automatically marked Paid."* It must display a prominent warning badge (e.g. `Under Reconciliation` / `Quarantined`) and disclose its snapshot version in the payment detail modal.

### 5.2 Invoice Historical Tax Mode Differentiation
The live database holds 84 invoices:
* **Historical Invoices (IDs 1–83):** Created under the historical inclusive model (or 0 tax). For example, Invoice #187 (Payment #641) recorded `amount_inr = 1694.07`, `tax_inr = 304.93`, `total_inr = 1999.00`.
* **Post-Cutover Invoices (ID 189):** Created under the Step 2B GST-exclusive model. Invoice #189 (Payment #645) recorded base `amount_inr = 2499.00`, 18% tax `tax_inr = 449.82`, and total payable `total_inr = 2948.82`.

#### Current Implementation Flaw:
1. `AdminBillingService::listInvoices()` and `getInvoiceDetail()` do not select `i.tax_rate_percent`.
2. Both `/admin/billing/` and `/admin/tenants/detail.html` display invoice tables with columns: `Amount`, `Status`, `Billing Reason`, `Date`. They do not disclose the tax mode (Inclusive vs Exclusive) or the GST rate percentage.
3. The printable statement (`/api/admin/billing/invoice-detail.php?format=html`) labels the column generically as `Tax (Recorded)`, without clarifying whether the amount was added on top (exclusive) or parsed from gross (inclusive).

---

## 6. GST Configuration and Financial Calculation Safety

### 6.1 The Tenant Plan Change GST Calculation Defect
In `public/admin/tenants/js/detail.js` (lines 581–584), the client-side JavaScript renders the "Informational Financial Breakdown" in the plan change modal using the following logic:

```javascript
// DEFECTIVE IMPLEMENTATION IN detail.js:
const gross = isYearly
    ? (p.yearly_price_inr !== undefined && p.yearly_price_inr !== null ? parseFloat(p.yearly_price_inr) : (p.price_inr ? parseFloat(p.price_inr) * 10 : 0))
    : parseFloat(p.price_inr || 0);
const rate = p.gst_rate_percent !== undefined && p.gst_rate_percent !== null ? parseFloat(p.gst_rate_percent) : 18.0;
const base = rate > 0 ? +(gross / (1 + (rate / 100))).toFixed(2) : gross;
const tax = +(gross - base).toFixed(2);
const total = +(base + tax).toFixed(2);
```

#### Why This Is Critical:
1. `p.price_inr` (e.g. ₹1,999 for Starter) is now the **GST-exclusive base price**, NOT the gross price.
2. The code divides ₹1,999 by 1.18, producing `base = ₹1,694.07` and `tax = ₹304.93` and `total = ₹1,999.00`.
3. The actual authoritative Step 2B model deployed in `AdminSubscriptionService::changeTenantPlan()` (lines 1144–1155) computes:
   * Base Amount: ₹1,999.00
   * GST (18%): ₹359.82
   * Total Value: ₹2,358.82
4. The administrator is presented with an outdated inclusive breakdown that contradicts what `AdminSubscriptionService` actually logs and records in the backend audit trail.

### 6.2 Silent 18% Fallback Injections
The following exact locations silently inject an 18% fallback when `gst_rate_percent` is null or missing:
1. `public/admin/subscriptions/js/subscriptions.js#L224`: `${parseFloat(p.gst_rate_percent ?? 18)}% GST`
2. `public/admin/subscriptions/js/subscriptions.js#L384`: `p.gst_rate_percent !== undefined && p.gst_rate_percent !== null ? p.gst_rate_percent : '18.00'`
3. `public/admin/tenants/js/detail.js#L581`: `p.gst_rate_percent !== undefined && p.gst_rate_percent !== null ? parseFloat(p.gst_rate_percent) : 18.0`
4. `app/Services/AdminSubscriptionService.php#L584`: `(float) ($existing['gst_rate_percent'] ?? 18.00)`

If a plan has a missing or unconfigured GST rate, the UI and backend must fail closed (display "Unconfigured" or require explicit input) rather than silently assuming 18%.

### 6.3 Disconnected Zombie Setting in System Settings
On `/admin/settings/` (lines 859–860 of `public/admin/settings/index.html`):
```html
<label class="admin-form-label">Default Tax / GST Rate (%)</label>
<input type="number" id="setting_billing_tax_rate" name="billing_tax_rate" class="admin-form-input" value="18" placeholder="18">
```
* Submitting this form updates `system_settings` table row `setting_key = 'billing_tax_rate'`.
* An exhaustive grep across `app/Services/` and `public/api/` reveals that **`billing_tax_rate` is never queried or used by any billing logic**.
* All live GST operations use `plans.gst_rate_percent`.
* This creates an operational risk: an admin changing the tax rate here will assume the platform tax rate has changed, while checkouts and invoices continue using `plans.gst_rate_percent`.

---

## 7. Security, Authorization & Audit-Log Findings

### 7.1 Role-Based Access Control (RBAC)
* **Super Admin vs Sub Admin:**
  * Mutating actions in `public/api/admin/subscriptions/lifecycle.php`, `plans.php`, `trial.php`, and `public/api/admin/tenants/detail.php` strictly enforce `AdminAuth::requireSuperAdmin()`.
  * Read-only listings (`subscriptions/index.php`, `detail.php`, `history.php`, `tenants/detail.php`) enforce `AdminAuth::requireLogin()`, permitting sub-admins to view operational status without modifying billing rules.
  * In `public/api/admin/billing/index.php`, the entire script enforces `AdminAuth::requireSuperAdmin()` at line 11. Sub-admins are blocked from viewing the financial ledger at `/admin/billing/`.

### 7.2 CSRF Protection
* All POST requests across `/api/admin/billing/index.php`, `/api/admin/subscriptions/lifecycle.php`, `/api/admin/subscriptions/plans.php`, and `/api/admin/tenants/detail.php` call `AdminAuth::requireCsrfToken()`.
* CSRF tokens are stored in `$_SESSION['admin_csrf_token']` and verified via constant-time `hash_equals()`.
* JavaScript handlers use `AdminShell.getCsrfHeaders()` to pass the `X-CSRF-Token` header.

### 7.3 Audit Log Data Quality
* **Subscriptions Console (`AdminSubscriptionService`):**
  * Exemplary audit logging: logs `organization_id`, `admin_id`, structured `previous` vs `new` JSON payloads, client IP, and explicit timestamps.
* **Billing API (`public/api/admin/billing/index.php`):**
  * Defective audit logging: lines 653, 696, and 43 set `organization_id = NULL` and `user_id = NULL`. In the `audit_logs` table, these entries cannot be filtered by tenant organization.
* **Unauthorized Reconciliation Gate:**
  * No endpoint exists that allows setting `financial_snapshot_version = 'reconciled_admin_authorized'`. The system correctly prevents manual reconciliation without an authorized, dedicated workflow.

---

## 8. Missing Functionality and Precise Implementation Gaps

| # | Exact Implementation Gap | Required Remediation | Impacted Files |
| :- | :--- | :--- | :--- |
| **G1** | **`financial_snapshot_version` missing from Payment APIs & Ledger** | Select `financial_snapshot_version`, `base_amount_paise`, `tax_amount_paise`, `gst_rate_percent` in `AdminBillingService::listPayments()` and `getPaymentDetail()`. | `app/Services/AdminBillingService.php`<br>`public/admin/billing/js/billing.js` |
| **G2** | **Quarantined payment rendered as normal paid** | Add conditional badge logic in `billing.js`: if `financial_snapshot_version === 'legacy_captured_needs_reconciliation'`, render warning badge `Under Reconciliation` instead of `captured`. Disclose snapshot metadata in details modal. | `public/admin/billing/js/billing.js`<br>`public/admin/billing/index.html` |
| **G3** | **Unconstrained historical invoice modification** | Remove or strictly guard `action === 'update_invoice_status'` in `public/api/admin/billing/index.php`. Prohibit changing status of any invoice linked to a captured payment or older than cutover. Remove "Update" button from invoice table. | `public/api/admin/billing/index.php`<br>`public/admin/billing/js/billing.js` |
| **G4** | **Inverted GST-inclusive math in Tenant Plan Change modal** | Refactor `updateDetailPlanBreakdown()` in `detail.js` to compute GST-exclusive math: `base = gross; tax = round(base * (rate/100), 2); total = round(base + tax, 2)`. | `public/admin/tenants/js/detail.js` |
| **G5** | **Silent 18% fallbacks in UI scripts** | Replace `?? 18` and `'18.00'` defaults with explicit null handling (e.g. display `Rate Not Set`, block submission if empty). | `public/admin/subscriptions/js/subscriptions.js`<br>`public/admin/tenants/js/detail.js` |
| **G6** | **Invoice listing & detail missing `tax_rate_percent` and tax mode** | Select `tax_rate_percent` in `listInvoices()` and `getInvoiceDetail()`. Render tax rate and tax mode (Inclusive vs Exclusive) in invoice table, modal, and HTML printable view. | `app/Services/AdminBillingService.php`<br>`public/api/admin/billing/invoice-detail.php`<br>`public/admin/billing/js/billing.js` |
| **G7** | **Plan Edit on `/admin/billing/` omits GST rate** | Deprecate legacy `update_plan` in `billing/index.php` or align it with `AdminSubscriptionService::updatePlanConfiguration()`. Add GST Rate (%) input field to `editPlanModal` on `/admin/billing/index.html`. | `public/admin/billing/index.html`<br>`public/admin/billing/js/billing.js`<br>`public/api/admin/billing/index.php` |
| **G8** | **Crude `update_subscription` bypass on `/admin/billing/`** | Remove or redirect `update_subscription` modal on `/admin/billing/` to use `AdminSubscriptionService::performLifecycleAction()` or `changeTenantPlan()`, ensuring `organizations.status` and bot pausing are respected. | `public/admin/billing/index.html`<br>`public/admin/billing/js/billing.js`<br>`public/api/admin/billing/index.php` |
| **G9** | **Disconnected `system_settings.billing_tax_rate`** | Remove or clearly label the setting in `/admin/settings/index.html` as a global default template for new plans, or wire it cleanly so it does not mislead admins into thinking it overrides existing plan rates. | `public/admin/settings/index.html`<br>`public/api/admin/settings/index.php` |
| **G10**| **Truncated CSV Export (100 row hard limit)** | Remove hardcoded `per_page = 100` in `export.php`. Stream all filtered records in chunks, and include `financial_snapshot_version`, `base_amount`, `tax_amount`, and `gst_rate_percent` in CSV columns. | `public/api/admin/billing/export.php` |

---

## 9. Dependencies & Recommended Implementation Sequence

Before initiating any code implementation for Step 2D, the work should be structured in a controlled, four-phase sequence:

```mermaid
flowchart TD
    A["Phase 1: Backend Service & API Alignment"] --> B["Phase 2: Payment & Invoice Historical-State Guarding"]
    B --> C["Phase 3: Frontend Math & GST Correction"]
    C --> D["Phase 4: Consolidation & Regression Testing"]
```

### Sequence Breakdown:
1. **Phase 1: Backend Service & API Alignment**
   * Expose `financial_snapshot_version`, `base_amount_paise`, `tax_amount_paise`, `gst_rate_percent` in `AdminBillingService::listPayments()` and `getPaymentDetail()`.
   * Expose `tax_rate_percent` in `AdminBillingService::listInvoices()` and `getInvoiceDetail()`.
   * Update `public/api/admin/billing/export.php` to stream all records without the 100-row clamp and export snapshot columns.
2. **Phase 2: Payment & Invoice Historical-State Guarding**
   * Remove or disable unconstrained invoice status mutation (`update_invoice_status`) in `/api/admin/billing/index.php`. Make historical paid invoices strictly immutable.
   * Remove the "Update" button for paid invoices in `public/admin/billing/js/billing.js`.
   * Add quarantine label detection: render `Under Reconciliation` badge for `legacy_captured_needs_reconciliation` records in `/admin/billing/js/billing.js`.
3. **Phase 3: Frontend Math & GST Correction**
   * Fix `public/admin/tenants/js/detail.js` lines 581–584: convert reverse inclusive division to standard GST-exclusive addition.
   * Add GST Rate (%) input to `editPlanModal` in `public/admin/billing/index.html` and wire it to save via `plans.php` or updated `billing/index.php`.
   * Eliminate all silent 18% fallbacks in `subscriptions.js` and `detail.js`.
   * Remove or clarify the zombie tax rate field in `public/admin/settings/index.html`.
4. **Phase 4: Consolidation & Regression Verification**
   * Align or redirect `/admin/billing/` plan and subscription modals to authoritative `AdminSubscriptionService` methods.
   * Author a comprehensive non-mutating test suite (`test_step2d_super_admin_billing.js` or `.php`) verifying all 10 remediation areas.

---

## 10. Test Coverage Gaps

Existing Super Admin test files (`tests/test_step6_super_admin_billing.js` and `tests/test_step7_super_admin_subscriptions.js`) were authored prior to Step 2B and Migration 037. They exhibit complete test coverage voids in the following critical areas:

1. **Zero Snapshot Version Tests:** Neither test checks for `financial_snapshot_version` in payment API responses or UI table rows.
2. **Zero Quarantine Labeling Tests:** Neither test asserts that Payment #645 is flagged as quarantined / under reconciliation.
3. **Zero Historical Invoice Protection Tests:** Neither test attempts to modify a paid invoice to verify that immutability guards reject the mutation.
4. **Zero GST Rate Validation in Admin Plan Changes:** `test_step5_admin_plan_change.js` tested the basic tenant plan change, but did not assert that the modal breakdown uses GST-exclusive math.
5. **Zero Test for Truncated CSV Export:** `test_step6_super_admin_billing.js` verified that CSV export returns HTTP 200, but did not assert that all 345 payments are included in the file.

A new test suite (`tests/test_step2d_super_admin_billing.php` / `.js`) will be mandatory during Step 2D implementation to cover these specific conditions.

---

## 11. Confirmation That No Code or Database Changes Occurred

* **Application Files:** ZERO application files were created, edited, renamed, or deleted during this audit.
* **Database Migrations:** ZERO migrations were executed. Current migration count remains exactly **37**.
* **Database Records:**
  * `billing_payments`: Exactly **345** records (343 historical $\le 644$, 1 post-cutover captured #645, 1 post-cutover cancelled #646). Zero records inserted, updated, or deleted.
  * `billing_invoices`: Exactly **84** records (83 historical $\le 187$, 1 post-cutover #189). Zero records modified.
  * `audit_logs`: Exactly preserved. Zero synthetic test entries created.
* **Docker Containers:** All 5 Docker containers (`ai-chatbot-mysql-1`, `nginx-1`, `php-1`, `qdrant-1`, `ollama-1`) have remained continuously running and healthy. Zero service restarts or interruptions occurred.
* **Payment Gateway:** ZERO Razorpay API calls or transactions were initiated.

---

## 12. Confirmation of Pre-Existing Uncommitted Files

`git status --short` was executed and confirms that all 35 pre-existing uncommitted files, along with the approved Step 2C modifications (`app/Services/BillingService.php`, `public/dashboard/billing/js/billing.js`, `public/dashboard/billing/billing.css`), remain exactly preserved:

```
 M app/Auth/AdminAuth.php
 M app/Auth/SaaSAuth.php
 M app/Services/AdminSubscriptionService.php
 M app/Services/BillingService.php
 M app/Services/SubscriptionEntitlementService.php
 M docker-compose.yml
 M public/admin/agents/js/agents.js
 M public/admin/billing/js/billing.js
 M public/admin/components/admin-common.css
 M public/admin/components/admin-shell.js
 M public/admin/subscriptions/index.html
 M public/admin/subscriptions/js/subscriptions.js
 M public/admin/tenants/detail.html
 M public/admin/tenants/index.html
 M public/admin/tenants/js/detail.js
 M public/admin/tenants/js/tenants.js
 M public/admin/users/js/users.js
 M public/api/admin/tenants/detail.php
 M public/api/admin/tenants/index.php
 M public/api/auth/session.php
 M public/api/billing/invoice.php
 M public/dashboard/agents/index.html
 M public/dashboard/billing/billing.css
 M public/dashboard/billing/index.html
 M public/dashboard/billing/js/billing.js
 M public/dashboard/components/sidebar.js
 M public/dashboard/js/dashboard.js
 M public/faq/index.html
 M public/index.html
 M public/marketing/js/marketing-auth.js
 M public/marketing/js/marketing.js
 M public/onboarding/js/onboarding.js
 M public/pricing/index.html
 M public/signup/index.html
 M public/terms/index.html
 M tests/test_phase4_super_admin.js
```

---

## 13. Final STOP Condition

This concludes the read-only readiness audit for Step 2D.  
* **No implementation has been performed.**
* **Step 2E has not been started.**
* Awaiting explicit user review and authorization before proceeding to implementation.
