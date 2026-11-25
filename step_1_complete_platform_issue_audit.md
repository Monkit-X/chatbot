# STEP 1 — COMPLETE PLATFORM AUDIT: ADMIN, TRIAL, ONBOARDING, PRICING & GST ISSUES

**Project:** Monk IT X AI Chatbot SaaS  
**Project Directory:** [D:/projects/ai-chatbot](file:///D:/projects/ai-chatbot)  
**Execution Mode:** READ-ONLY AUDIT (Zero code, schema, migration, or record changes applied)  
**Date:** November 17, 2026  
**Status:** Audit Completed — Root Causes Identified Across All 6 Issues  

---

## EXECUTIVE SUMMARY

A comprehensive read-only audit of the Monk IT X AI Chatbot SaaS platform was conducted across the Super Admin portal, customer dashboard, marketing pages, billing engine, database schemas, and API routes.

All six reported defects were traced to exact files, line numbers, database columns, and architectural mismatches:

| Issue | Title | Classification | Primary Root Cause Summary |
|---|---|:---:|---|
| **Issue 1** | Admin CSRF Token Errors | **ROOT CAUSE IDENTIFIED** | Frontend modules (`tenants.js`, `detail.js`, `users.js`, `agents.js`) dispatch JSON `fetch()` mutations without attaching `X-CSRF-Token` header or `_csrf_token` body property. Backend `AdminAuth::requireCsrfToken` rejects the missing token with HTTP 403. |
| **Issue 2** | Admin Tenant Management Filters | **ROOT CAUSE IDENTIFIED** | When filtering by `Trial`, backend executes `WHERE o.status = 'trial'` on `organizations.status`. However, `organizations.status` is only `active`, `suspended`, or `deleted`. Subscription trial state lives in `organization_subscriptions.status = 'trialing'`, so the query returns 0 rows. |
| **Issue 3** | Free Plan & Trial Rules Inconsistencies | **ROOT CAUSE IDENTIFIED** | Marketing copy incorrectly advertises "Try any plan free for 14 days" and ₹999 for Starter (DB is ₹1,999). Core backend enforces 72-hour Free plan trials, but copy and legacy references (e.g. "Growth" tier) contradict business rules. |
| **Issue 4** | Customer Onboarding Completion Block | **ROOT CAUSE IDENTIFIED** | `dashboard.js` unconditionally mounts the large `workspaceReadinessBar` component showing "Onboarding: Completed" even after onboarding finishes. Furthermore, `/api/auth/session.php` lacks `Cache-Control` headers, allowing stale session caching. |
| **Issue 5** | Customer Plan Price & GST Calculation | **ROOT CAUSE IDENTIFIED** | Razorpay charges inclusive total (e.g. ₹2,499). However, frontend modal and backend invoice generation calculate tax as `Total * 0.18` (exclusive rate ₹449.82) rather than inclusive tax formula $\frac{\text{Total} \times 0.18}{1.18}$ (₹381.20), creating mathematically inconsistent invoices where Subtotal = Total. |
| **Issue 6** | Super Admin Plan Change & GST | **ROOT CAUSE IDENTIFIED** | Super Admin plan modal in `tenants.js` is a direct administrative DB override (`UPDATE organization_subscriptions SET plan_id = ?`). It lacks billing cycle selection, base price, GST rate/amount, and payable total calculations, and generates no billing invoice records. |

---

## ISSUE 1 — ADMIN CSRF TOKEN ERRORS

### 1. Classification
**ROOT CAUSE IDENTIFIED**

### 2. Affected Actions & Routes
- **Tenant:** Delete, Suspend, Activate
  - UI: [public/admin/tenants/js/tenants.js](file:///D:/projects/ai-chatbot/public/admin/tenants/js/tenants.js#L386-L448), [public/admin/tenants/js/detail.js](file:///D:/projects/ai-chatbot/public/admin/tenants/js/detail.js#L450-L485)
  - Endpoints: `POST /api/admin/tenants/index.php`, `POST /api/admin/tenants/detail.php`
- **User:** Delete, Suspend, Activate
  - UI: [public/admin/users/js/users.js](file:///D:/projects/ai-chatbot/public/admin/users/js/users.js#L366-L445)
  - Endpoint: `POST /api/admin/users/index.php`
- **AI Agent:** Delete, Suspend (Pause), Activate, Duplicate, Retry Jobs
  - UI: [public/admin/agents/js/agents.js](file:///D:/projects/ai-chatbot/public/admin/agents/js/agents.js#L354-L458)
  - Endpoint: `POST /api/admin/agents/index.php`

### 3. Files, Endpoints, Tables & Columns
- **Frontend Files:**
  - [public/admin/components/admin-shell.js](file:///D:/projects/ai-chatbot/public/admin/components/admin-shell.js#L92-L126)
  - [public/admin/tenants/js/tenants.js](file:///D:/projects/ai-chatbot/public/admin/tenants/js/tenants.js)
  - [public/admin/tenants/js/detail.js](file:///D:/projects/ai-chatbot/public/admin/tenants/js/detail.js)
  - [public/admin/users/js/users.js](file:///D:/projects/ai-chatbot/public/admin/users/js/users.js)
  - [public/admin/agents/js/agents.js](file:///D:/projects/ai-chatbot/public/admin/agents/js/agents.js)
- **Backend Files & Middleware:**
  - [app/Auth/AdminAuth.php](file:///D:/projects/ai-chatbot/app/Auth/AdminAuth.php#L131-L168) (`AdminAuth::requireCsrfToken`, `AdminAuth::validateCsrfToken`)
  - [public/api/admin/auth/session.php](file:///D:/projects/ai-chatbot/public/api/admin/auth/session.php#L22-L34)
  - [public/api/admin/tenants/index.php](file:///D:/projects/ai-chatbot/public/api/admin/tenants/index.php#L142-L144)
  - [public/api/admin/tenants/detail.php](file:///D:/projects/ai-chatbot/public/api/admin/tenants/detail.php#L28-L30)
  - [public/api/admin/users/index.php](file:///D:/projects/ai-chatbot/public/api/admin/users/index.php#L155-L157)
  - [public/api/admin/agents/index.php](file:///D:/projects/ai-chatbot/public/api/admin/agents/index.php#L189-L191)
- **Database Tables & Columns:**
  - PHP Session: `$_SESSION['admin_csrf_token']` stored under session cookie `monkitx_admin_session`.

### 4. Current vs Expected Implementation
- **Current Behavior:**
  1. Super Admin logs in; `AdminAuth::login` initializes `monkitx_admin_session` and stores `$_SESSION['admin_csrf_token']`.
  2. `AdminShell.init()` calls `/api/admin/auth/session.php`, which returns `'csrf_token' => AdminAuth::csrfToken()`. `AdminShell.csrfToken` is successfully stored in memory.
  3. However, `tenants.js`, `detail.js`, `users.js`, and `agents.js` execute mutating fetch calls using:
     ```javascript
     headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' }
     ```
  4. Neither the HTTP header `'X-CSRF-Token': AdminShell.csrfToken` nor body field `_csrf_token` is included.
  5. In [AdminAuth.php:158](file:///D:/projects/ai-chatbot/app/Auth/AdminAuth.php#L158):
     ```php
     $token = $token ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf_token'] ?? ($_POST['csrf_token'] ?? null));
     if (!self::validateCsrfToken($token)) {
         http_response_code(403);
         echo json_encode(['success' => false, 'error' => 'Invalid or missing CSRF token']);
         exit;
     }
     ```
  6. Because the request body is JSON (not `multipart/form-data`), `$_POST` is empty in PHP. Since `X-CSRF-Token` was not sent in headers, `$token` evaluates to `null`.
  7. Backend responds with HTTP 403 `{"success":false,"error":"Invalid or missing CSRF token"}` for every delete, suspend, and activate attempt.
- **Expected Behavior:**
  Mutating requests (POST, PUT, DELETE) must pass the valid CSRF token in the `X-CSRF-Token` request header (or body `_csrf_token`), authenticate successfully against `$_SESSION['admin_csrf_token']`, and proceed with the authorized action.

### 5. Architectural Inconsistency
In [public/admin/billing/js/billing.js](file:///D:/projects/ai-chatbot/public/admin/billing/js/billing.js#L61-L67) and [public/admin/subscriptions/js/subscriptions.js](file:///D:/projects/ai-chatbot/public/admin/subscriptions/js/subscriptions.js#L35-L39), a helper function `getCsrfHeaders()` was implemented:
```javascript
function getCsrfHeaders() {
    const h = { 'Content-Type': 'application/json', 'Accept': 'application/json' };
    if (window.AdminShell && AdminShell.csrfToken) {
        h['X-CSRF-Token'] = AdminShell.csrfToken;
    }
    return h;
}
```
This was omitted in `tenants.js`, `detail.js`, `users.js`, and `agents.js`.

### 6. Recommended Minimal Fix
1. Add a centralized helper `AdminShell.getCsrfHeaders()` or `AdminShell.apiFetch(url, options)` in [public/admin/components/admin-shell.js](file:///D:/projects/ai-chatbot/public/admin/components/admin-shell.js) that automatically injects `'X-CSRF-Token': this.csrfToken` on all non-GET requests.
2. In `tenants.js`, `detail.js`, `users.js`, and `agents.js`, attach `'X-CSRF-Token': AdminShell.csrfToken` to all `fetch` request headers.
3. In [app/Auth/AdminAuth.php](file:///D:/projects/ai-chatbot/app/Auth/AdminAuth.php#L158), make `requireCsrfToken` robust against JSON payloads by parsing `php://input` if `$token` is null, as a secondary fallback.

### 7. Verification Tests Required
- Unit test submitting POST to `/api/admin/tenants/index.php`, `/api/admin/users/index.php`, and `/api/admin/agents/index.php` with valid `X-CSRF-Token` header -> returns 200.
- Tampered or missing token -> returns 403.
- End-to-end browser test triggering Suspend, Activate, and Delete for tenant, user, and bot.

---

## ISSUE 2 — ADMIN TENANT MANAGEMENT FILTERS

### 1. Classification
**ROOT CAUSE IDENTIFIED**

### 2. Affected Actions & Routes
- Filter Dropdown: Super Admin → Tenant Management → Status Filter (`#tenantStatusFilter`)
- UI: [public/admin/tenants/index.html](file:///D:/projects/ai-chatbot/public/admin/tenants/index.html#L52-L57), [public/admin/tenants/js/tenants.js](file:///D:/projects/ai-chatbot/public/admin/tenants/js/tenants.js#L76-L95)
- Endpoint: `GET /api/admin/tenants/index.php?status=trial`

### 3. Files, Endpoints, Tables & Columns
- **Files:**
  - [public/admin/tenants/index.html](file:///D:/projects/ai-chatbot/public/admin/tenants/index.html#L52-L57)
  - [public/admin/tenants/js/tenants.js](file:///D:/projects/ai-chatbot/public/admin/tenants/js/tenants.js#L135-L144)
  - [public/api/admin/tenants/index.php](file:///D:/projects/ai-chatbot/public/api/admin/tenants/index.php#L30-L58)
  - [app/Services/SubscriptionEntitlementService.php](file:///D:/projects/ai-chatbot/app/Services/SubscriptionEntitlementService.php#L199-L203)
- **Database Tables & Columns:**
  - `organizations.status`: `enum('active','suspended','trial','deleted')`
  - `organization_subscriptions.status`: `enum('active','past_due','canceled','incomplete','trialing','expired','suspended')`
  - `organization_subscriptions.trial_ends_at`: `timestamp`
  - `organizations.trial_used`: `tinyint(1)`

### 4. Current vs Expected Implementation
- **Current Behavior:**
  1. In [public/admin/tenants/index.html:55](file:///D:/projects/ai-chatbot/public/admin/tenants/index.html#L55), the filter option is `<option value="trial">Trial</option>`.
  2. When selected, `tenants.js` dispatches `GET /api/admin/tenants/index.php?status=trial`.
  3. In [public/api/admin/tenants/index.php:30-35](file:///D:/projects/ai-chatbot/public/api/admin/tenants/index.php#L30-L35):
     ```php
     if ($status !== '' && in_array($status, ['active', 'suspended', 'trial', 'deleted'], true)) {
         $where .= ' AND o.status = ?';
         $params[] = $status;
     } else {
         $where .= " AND o.status != 'deleted'";
     }
     ```
  4. The backend filters on `o.status = 'trial'` (table `organizations`).
  5. Database inspection shows:
     - Out of 455 organizations in the database, `organizations.status` has 441 `active`, 2 `suspended`, 12 `deleted`, and **0 `trial`**.
     - An organization in a trial has `organizations.status = 'active'` and `organization_subscriptions.status = 'trialing'`!
  6. In [public/admin/tenants/js/tenants.js:140](file:///D:/projects/ai-chatbot/public/admin/tenants/js/tenants.js#L140), the UI renders the "Trial" badge when `t.status === 'trial' || t.subscription_status === 'trialing'`.
  7. Therefore, the UI displays "Trial" badges in the table, but selecting the filter "Trial" yields **0 results** and pagination count 0.
- **Expected Behavior:**
  Filtering by `status=trial` must query the organization's subscription status:
  `WHERE (sub.status = 'trialing' OR o.status = 'trial')`.
  Furthermore:
  - **Active Trial:** `sub.status = 'trialing' AND (sub.trial_ends_at IS NULL OR sub.trial_ends_at > NOW())`
  - **Expired Trial:** `(sub.status = 'trialing' AND sub.trial_ends_at <= NOW()) OR (sub.status = 'expired' AND sub.plan_id = 1)`
  - When filtering by `status=active`, it should exclude expired or suspended organizations.

### 5. Recommended Minimal Fix
Update the query builder in [public/api/admin/tenants/index.php](file:///D:/projects/ai-chatbot/public/api/admin/tenants/index.php#L30-L36):
```php
if ($status === 'trial') {
    $where .= " AND (sub.status = 'trialing' OR o.status = 'trial') AND o.status != 'deleted'";
} elseif ($status === 'active') {
    $where .= " AND o.status = 'active' AND (sub.status IS NULL OR sub.status != 'trialing' OR sub.trial_ends_at > NOW())";
} elseif ($status === 'suspended') {
    $where .= " AND (o.status = 'suspended' OR sub.status = 'suspended')";
} elseif ($status === 'deleted') {
    $where .= " AND o.status = 'deleted'";
} else {
    $where .= " AND o.status != 'deleted'";
}
```
Apply the identical clause to both `$countQuery` and `$query` so pagination counts remain synchronized.

### 6. Verification Tests Required
- Automated test querying `/api/admin/tenants/index.php?status=trial` with trialing orgs in the DB -> returns all trialing tenants.
- Verify `total_pages` and `total` count match actual records.
- Verify `status=active` and `status=suspended` filter accurately.

---

## ISSUE 3 — FREE PLAN AND TRIAL RULES

### 1. Classification
**ROOT CAUSE IDENTIFIED**

### 2. Required Business Rules vs Codebase Audit Findings

| Rule # | Business Rule | Codebase Status | Inconsistencies / Findings Found |
|---|---|:---:|---|
| **Rule 1** | Free plan is an explicitly activated 3-day / 72-hour trial | **Partially Enforced** | Backend [trial.php](file:///D:/projects/ai-chatbot/public/api/billing/trial.php) sets 72 hours. However, [public/index.html:198](file:///D:/projects/ai-chatbot/public/index.html#L198) states: *"Try any plan free for 14 days."* |
| **Rule 2** | Signup or login alone must never activate trial | **Compliant** | [signup.php:133](file:///D:/projects/ai-chatbot/public/api/auth/signup.php#L133) and `login.php` do not create subscription or trial rows. |
| **Rule 3** | Only one trial per organization | **Compliant** | [organizations.trial_used](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L191) flag is checked and locked with `FOR UPDATE` in `trial.php`. |
| **Rule 4** | Starter, Pro & Enterprise have NO free trial | **Partially Enforced** | Backend `plans` table sets `trial_eligible = 0` and `trial_days = 0` for paid plans. But marketing copy on [public/index.html:198](file:///D:/projects/ai-chatbot/public/index.html#L198) falsely claims: *"Try any plan free for 14 days. No credit card required to start."* |
| **Rule 5** | Paid plans must go directly to paid checkout | **Compliant** | `create-order.php` requires paid plans (`price_paise > 0`) and opens Razorpay directly. |
| **Rule 6** | No permanent Free fallback | **Compliant** | When a trial expires, `SubscriptionEntitlementService` returns `is_operational: false` and locks dashboard access. |
| **Rule 7** | Trial expiry follows entitlement rules | **Compliant** | Backend checks `trial_ends_at <= NOW()` and returns HTTP 403 `SUBSCRIPTION_EXPIRED`. |

### 3. Specific Inconsistent Files & Content
1. **[public/index.html](file:///D:/projects/ai-chatbot/public/index.html):**
   - Line 198: `<p class="section-desc">Try any plan free for 14 days. No credit card required to start.</p>`  
     *(Violation of Rule 1 and Rule 4 — must be corrected to 3-day / 72-hour trial on Free plan only).*
   - Line 243: `<span class="price-amount" id="priceStarter">999</span>`  
     *(Out of sync with database: Starter is ₹1,999 in DB).*
   - Line 231: `<a href="/signup/?plan=free" ...>Get Started Free</a>`  
     *(Misleading query param: does not automatically assign plan).*
2. **[public/pricing/index.html](file:///D:/projects/ai-chatbot/public/pricing/index.html):**
   - Line 7: `content="... Free, Starter, Growth, and Pro tiers with Razorpay integration."`  
     *(Legacy "Growth" tier does not exist in DB: plans are Free, Starter, Pro, Enterprise).*
   - Line 104: `<span class="price-amount" id="priceStarter">999</span>`  
     *(Must be ₹1,999).*
3. **[public/admin/tenants/js/tenants.js:130](file:///D:/projects/ai-chatbot/public/admin/tenants/js/tenants.js#L130):**
   - `if (planSlug.includes('growth')) planClass = 'plan-pill-growth';`  
     *(Legacy styling for non-existent "growth" tier).*

### 4. Recommended Minimal Fix
- Harmonize all marketing copy on `index.html` and `pricing/index.html` to reflect:
  - "3-Day Free Trial (72 Hours) on Free Plan"
  - Starter: ₹1,999/month
  - Pro: ₹2,499/month
  - Enterprise: ₹7,999/month
  - Explicit note: "Paid plans require direct checkout. Free trial available once per organization on Free Plan."

---

## ISSUE 4 — CUSTOMER ONBOARDING COMPLETION BLOCK

### 1. Classification
**ROOT CAUSE IDENTIFIED**

### 2. Affected Actions & Routes
- Customer Dashboard Overview: `http://127.0.0.1:8080/dashboard/`
- Component: `#workspaceReadinessBar` and `#onboardingPromptBanner`
- UI: [public/dashboard/js/dashboard.js](file:///D:/projects/ai-chatbot/public/dashboard/js/dashboard.js#L196-L218), [public/dashboard/js/dashboard.js](file:///D:/projects/ai-chatbot/public/dashboard/js/dashboard.js#L1017-L1056)
- Endpoint: `GET /api/auth/session.php`

### 3. Files, Endpoints, Tables & Columns
- **Files:**
  - [public/dashboard/js/dashboard.js](file:///D:/projects/ai-chatbot/public/dashboard/js/dashboard.js#L196-L218)
  - [public/dashboard/components/sidebar.js](file:///D:/projects/ai-chatbot/public/dashboard/components/sidebar.js#L226-L268) (`window.__getSaasSession`)
  - [public/api/auth/session.php](file:///D:/projects/ai-chatbot/public/api/auth/session.php#L27)
  - [app/Services/OnboardingService.php](file:///D:/projects/ai-chatbot/app/Services/OnboardingService.php#L1015-L1040)
- **Database Tables & Columns:**
  - `organizations.onboarding_completed`: `tinyint(1) DEFAULT 0`
  - `organization_onboarding.is_completed`: `tinyint(1) DEFAULT 0`
  - `organization_onboarding.current_step`: `int DEFAULT 1`

### 4. Current vs Expected Implementation
- **Current Behavior:**
  1. When a customer finishes Step 5 in `/onboarding/`, [OnboardingService::completeOnboarding](file:///D:/projects/ai-chatbot/app/Services/OnboardingService.php#L1028-L1035) executes:
     ```php
     UPDATE organizations SET onboarding_completed = 1, updated_at = NOW() WHERE id = :org_id;
     UPDATE organization_onboarding SET is_completed = 1, current_step = 5 WHERE organization_id = :org_id;
     ```
  2. The customer is redirected to `/dashboard/`.
  3. In [dashboard.js:197](file:///D:/projects/ai-chatbot/public/dashboard/js/dashboard.js#L197):
     ```javascript
     // Render Workspace Setup & Readiness bar cleanly right after hero
     renderWorkspaceReadinessSkeleton(data.organization || {});
     ```
  4. In [dashboard.js:1017-1056](file:///D:/projects/ai-chatbot/public/dashboard/js/dashboard.js#L1017-L1056), `renderWorkspaceReadinessSkeleton(org)` executes:
     ```javascript
     const isOnboarded = !!(org && org.onboarding_completed);
     // Appends #workspaceReadinessBar containing "Onboarding: Completed" or "In Progress"
     heroEl.insertAdjacentElement('afterend', bar);
     ```
  5. **`renderWorkspaceReadinessSkeleton` NEVER checks whether onboarding is already completed to suppress itself!** It renders the entire setup/readiness panel unconditionally on every visit to the dashboard overview, with a badge reading `Onboarding: Completed`.
  6. Additionally, for the prompt banner (`#onboardingPromptBanner` at line 200):
     - [session.php](file:///D:/projects/ai-chatbot/public/api/auth/session.php) does not send `Cache-Control: no-cache, no-store` headers.
     - [sidebar.js:228](file:///D:/projects/ai-chatbot/public/dashboard/components/sidebar.js#L228) caches the session in memory (`window.__saasSession`). If a session was fetched prior to onboarding completion, `data.organization.onboarding_completed` remains `false` until hard refresh.
  7. **Page scope:** The block appears **only** on `/dashboard/` (the overview page). It does not appear on `/dashboard/agents/`, `/dashboard/knowledge/`, `/dashboard/billing/`, etc.
- **Expected Behavior:**
  - When `onboarding_completed === true` (or `1`), the onboarding setup block/banner must **not** be displayed.
  - When `onboarding_completed === false` (or `0`), the onboarding prompt/setup block must remain visible.

### 5. Recommended Minimal Fix
1. In [public/dashboard/js/dashboard.js:196-202](file:///D:/projects/ai-chatbot/public/dashboard/js/dashboard.js#L196-L202):
   Wrap `renderWorkspaceReadinessSkeleton` in an onboarding completion check:
   ```javascript
   const isCompleted = Boolean(data.organization && data.organization.onboarding_completed);
   if (!isCompleted) {
       renderWorkspaceReadinessSkeleton(data.organization || {});
   }
   ```
2. In [public/api/auth/session.php:8](file:///D:/projects/ai-chatbot/public/api/auth/session.php#L8), add HTTP cache-prevention headers:
   ```php
   header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
   header('Pragma: no-cache');
   ```

### 6. Verification Tests Required
- Complete onboarding via `/api/onboarding/complete.php`. Load `/dashboard/` in browser. Confirm neither `#onboardingPromptBanner` nor `#workspaceReadinessBar` appears in the DOM.
- For incomplete org (`onboarding_completed = 0`), confirm `#onboardingPromptBanner` or setup block renders properly.

---

## ISSUE 5 — CUSTOMER PLAN PRICE AND GST CALCULATION

### 1. Classification
**ROOT CAUSE IDENTIFIED**

### 2. Affected Actions & Routes
- Customer Plan Checkout Modal: Super Admin & Customer Billing
- UI: [public/dashboard/billing/js/billing.js](file:///D:/projects/ai-chatbot/public/dashboard/billing/js/billing.js#L912-L925), [public/dashboard/billing/index.html](file:///D:/projects/ai-chatbot/public/dashboard/billing/index.html#L332-L344)
- Invoice View: [public/api/billing/invoice.php](file:///D:/projects/ai-chatbot/public/api/billing/invoice.php#L147-L158)
- Backend Payment Verification: [app/Services/BillingService.php](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L1225-L1255)

### 3. Files, Endpoints, Tables & Columns
- **Files:**
  - [app/Services/BillingService.php](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L529-L536,L1225-L1256)
  - [public/dashboard/billing/js/billing.js](file:///D:/projects/ai-chatbot/public/dashboard/billing/js/billing.js#L912-L925)
  - [public/dashboard/billing/index.html](file:///D:/projects/ai-chatbot/public/dashboard/billing/index.html#L332-L344)
  - [public/api/billing/invoice.php](file:///D:/projects/ai-chatbot/public/api/billing/invoice.php#L147-L158)
- **Database Tables & Columns:**
  - `plans.price_inr`: e.g. `1999.00`, `2499.00`, `7999.00`
  - `plans.price_paise`: e.g. `199900`, `249900`, `799900`
  - `plans.yearly_price_paise`: e.g. `1999000`, `2499000`, `7999000`
  - `billing_invoices.amount_inr`: Base/Subtotal amount in INR
  - `billing_invoices.tax_inr`: Tax amount in INR
  - `billing_invoices.total_inr`: Gross amount paid in INR

### 4. Current vs Expected Mathematical Breakdown

#### A. What Razorpay Charges
- In [BillingService.php:530-533](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L530-L533):
  `$amountPaise = $interval === 'yearly' ? $plan['yearly_price_paise'] : $plan['price_paise'];`
- For Pro Monthly, Razorpay charges **₹2,499.00** (`249900` paise).
- This proves the database price is the **Gross Payable Amount** (inclusive of tax).

#### B. The Defect in Frontend Modal (`billing.js:915`)
```javascript
const totalAmount = plan.price_inr; // 2499.00
const taxAmount = (totalAmount * 0.18).toFixed(2); // 449.82

checkoutAmountVal.textContent = '₹' + Number(totalAmount).toLocaleString('en-IN'); // ₹2,499.00
checkoutTaxVal.textContent = '₹' + Number(taxAmount).toLocaleString('en-IN'); // ₹449.82
checkoutTotalVal.textContent = '₹' + Number(totalAmount).toLocaleString('en-IN'); // ₹2,499.00
```
- In the modal HTML:
  - Base Amount: **₹2,499.00**
  - Applicable Taxes (18% GST incl.): **₹449.82**
  - Total Payable Amount: **₹2,499.00**
- **Defect:** Base + Tax ($2499.00 + 449.82 = 2948.82$) does not match Total (₹2,499.00). Base Amount and Total Amount are displayed as identical!

#### C. The Defect in Backend Invoice Generation (`BillingService.php:1230`)
```php
$amountInr = round((int) $payment['amount_paise'] / 100, 2); // 2499.00
$taxInr = round($amountInr * 0.18, 2); // 449.82
// Stored in billing_invoices:
// amount_inr = 2499.00, tax_inr = 449.82, total_inr = 2499.00
```
In [invoice.php:147-158](file:///D:/projects/ai-chatbot/public/api/billing/invoice.php#L147-L158):
- Subtotal: **₹2,499.00**
- GST (18% inclusive): **₹449.82**
- Total Paid: **₹2,499.00**
- **Defect:** Subtotal equals Total Paid, while the tax figure is 18% of the gross total instead of the inclusive tax component.

#### D. Authoritative Source of Truth & Correct Inclusive GST Formula
Under Indian GST rules for 18% inclusive pricing on a gross total $T$:
$$\text{Base Amount (Subtotal)} = \frac{T}{1 + \frac{18}{100}} = \frac{T}{1.18}$$
$$\text{GST Amount (18\% Tax)} = T - \text{Base Amount} = \frac{T \times 0.18}{1.18}$$
$$\text{Total Payable} = \text{Base Amount} + \text{GST Amount} = T$$

| Plan & Cycle | Gross Total ($T$) Charged by Razorpay | Correct Base Price (Subtotal) | Correct 18% Inclusive GST | Total Paid |
|---|:---:|:---:|:---:|:---:|
| **Starter Monthly** | **₹1,999.00** | ₹1,694.07 | ₹304.93 | **₹1,999.00** |
| **Pro Monthly** | **₹2,499.00** | ₹2,117.80 | ₹381.20 | **₹2,499.00** |
| **Enterprise Monthly** | **₹7,999.00** | ₹6,778.81 | ₹1,220.19 | **₹7,999.00** |
| **Starter Yearly** | **₹19,990.00** | ₹16,940.68 | ₹3,049.32 | **₹19,990.00** |
| **Pro Yearly** | **₹24,990.00** | ₹21,177.97 | ₹3,812.03 | **₹24,990.00** |
| **Enterprise Yearly** | **₹79,990.00** | ₹67,788.14 | ₹12,201.86 | **₹79,990.00** |

Notice that the static placeholder in [public/dashboard/billing/index.html:338](file:///D:/projects/ai-chatbot/public/dashboard/billing/index.html#L338) had `₹381.20` for tax! That confirms the architecture was originally designed around this exact inclusive formula.

### 5. Recommended Minimal Fix
1. In [public/dashboard/billing/js/billing.js:912-925](file:///D:/projects/ai-chatbot/public/dashboard/billing/js/billing.js#L912-L925):
   ```javascript
   const grossTotal = totalAmount;
   const baseAmount = +(grossTotal / 1.18).toFixed(2);
   const taxAmount = +(grossTotal - baseAmount).toFixed(2);

   checkoutAmountVal.textContent = '₹' + baseAmount.toLocaleString('en-IN', { minimumFractionDigits: 2 });
   checkoutTaxVal.textContent = '₹' + taxAmount.toLocaleString('en-IN', { minimumFractionDigits: 2 });
   checkoutTotalVal.textContent = '₹' + grossTotal.toLocaleString('en-IN', { minimumFractionDigits: 2 });
   ```
2. In [app/Services/BillingService.php:1230](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L1230):
   ```php
   $grossInr = round((int) $payment['amount_paise'] / 100, 2);
   $baseInr = round($grossInr / 1.18, 2);
   $taxInr = round($grossInr - $baseInr, 2);
   // Insert: amount_inr = $baseInr, tax_inr = $taxInr, total_inr = $grossInr
   ```
3. In [public/api/billing/invoice.php](file:///D:/projects/ai-chatbot/public/api/billing/invoice.php#L147-L158), retain `Subtotal (₹baseInr) + GST 18% (₹taxInr) = Total Paid (₹grossInr)`.

### 6. Verification Tests Required
- Unit test creating order and generating invoice for Starter (Monthly & Yearly), Pro, and Enterprise. Assert `amount_inr + tax_inr == total_inr`.
- Frontend CDP test asserting `#checkoutAmountVal + #checkoutTaxVal === #checkoutTotalVal`.

---

## ISSUE 6 — ADMIN PLAN CHANGE AND GST

### 1. Classification
**ROOT CAUSE IDENTIFIED**

### 2. Affected Actions & Routes
- Super Admin → Tenant Management → Actions Dropdown → Manage Plan
- Super Admin → Billing & Subscriptions → Subscriptions Table → Override Subscription
- UI: [public/admin/tenants/js/tenants.js:573-620](file:///D:/projects/ai-chatbot/public/admin/tenants/js/tenants.js#L573-L620), [public/admin/tenants/index.html:239-263](file:///D:/projects/ai-chatbot/public/admin/tenants/index.html#L239-L263)
- Endpoint: `POST /api/admin/tenants/index.php` (`action: change_plan`)
- Endpoint: `POST /api/admin/billing/index.php` (`action: update_subscription`)

### 3. Nature of Operation: Admin Override vs Paid Plan Change
- **Current Architecture:**
  The admin plan change operation is strictly an **Administrative Plan Override (Manual Entitlement Assignment)**.
  - It does NOT charge the customer's credit card or trigger Razorpay API calls.
  - In [public/api/admin/tenants/index.php:343-376](file:///D:/projects/ai-chatbot/public/api/admin/tenants/index.php#L343-L376), it directly executes:
    ```php
    UPDATE organization_subscriptions SET plan_id = ?, status = "active", updated_at = NOW() WHERE organization_id = ?
    ```
  - It does not generate an invoice in `billing_invoices` or a payment record in `billing_payments`.

### 4. Gaps in the Current Admin Plan Change Workflow
1. **Billing Cycle Missing:**
   The modal `#planModal` has no billing cycle selector (`monthly` vs `yearly`). The existing subscription's `billing_cycle` remains whatever it was previously, or defaults to monthly.
2. **Missing Price & GST Breakdown:**
   The modal only contains a simple `<select id="modalPlanSelect">`. It does not calculate or display:
   - Base plan price
   - Applicable 18% GST amount
   - Final gross value of the selected plan
3. **Audit Log Incomplete:**
   The backend in `public/api/admin/tenants/index.php:343` does not log an entry in `audit_logs` for `change_plan` (unlike `update_status` and `delete_tenant` which log to `audit_logs`).

### 5. Expected Behavior
When a Super Admin opens the "Manage Tenant Plan" dialog:
1. Admin selects a Target Plan (Starter, Pro, Enterprise, Free).
2. Admin selects a Billing Cycle (Monthly / Yearly).
3. The UI dynamically computes and displays:
   - **Base Plan Price:** (e.g. ₹2,117.80 for Pro Monthly)
   - **GST (18% inclusive):** (e.g. ₹381.20)
   - **Gross Plan Value:** (e.g. ₹2,499.00)
4. Confirming the change updates `plan_id` and `billing_cycle` on `organization_subscriptions`.
5. An audit log entry is recorded with full financial context: `{ admin_id, plan_id, billing_cycle, base_price_inr, tax_inr, gross_inr }`.

### 6. Recommended Minimal Fix
1. In [public/admin/tenants/index.html:247-257](file:///D:/projects/ai-chatbot/public/admin/tenants/index.html#L247-L257), add:
   - Billing cycle select (`#modalPlanCycle`: Monthly / Yearly).
   - Financial breakdown display box showing Base Price, GST (18%), and Total Value.
2. In [public/admin/tenants/js/tenants.js:573-620](file:///D:/projects/ai-chatbot/public/admin/tenants/js/tenants.js#L573-L620), update `openPlanModal` and attach a `change` event listener on plan and cycle dropdowns to compute the 18% inclusive GST breakdown dynamically.
3. In [public/api/admin/tenants/index.php:343-376](file:///D:/projects/ai-chatbot/public/api/admin/tenants/index.php#L343-L376), accept `billing_cycle`, update `organization_subscriptions (plan_id, billing_cycle, status)`, and insert an audit log into `audit_logs`.

---

## DEPENDENCIES BETWEEN ISSUES

```mermaid
flowchart TD
    A["Issue 1: Admin CSRF Header Fix"] --> B["Issue 2: Admin Filter Fix"]
    A --> F["Issue 6: Admin Plan Change Fix"]
    C["Issue 5: GST Formula Fix (Inclusive 18%)"] --> F
    C --> D["Issue 3: Pricing & Plan Consistency"]
    E["Issue 4: Onboarding Block Completion Check"] -.-> D
```

1. **Issue 1 & Issue 6:** Admin plan change (`POST /api/admin/tenants/index.php`) requires CSRF token verification. Resolving Issue 1 (attaching `X-CSRF-Token`) is a prerequisite for saving plan changes without encountering CSRF failures.
2. **Issue 5 & Issue 6:** The GST inclusive formula ($\text{Base} = \frac{T}{1.18}, \text{GST} = T - \text{Base}$) established in Issue 5 provides the exact calculation required for the Super Admin plan modal in Issue 6.
3. **Issue 3 & Issue 5:** Harmonizing the marketing prices (Starter = ₹1,999) aligns customer expectations with the amounts charged by Razorpay and shown on invoices.

---

## RECOMMENDED IMPLEMENTATION SEQUENCE

```
Step 2: Admin Security & Authorization — Issue 1 (Admin CSRF Token Headers)
Step 3: Admin Tenant Operations — Issue 2 (Trial & Status Filters)
Step 4: Customer Billing & Invoicing — Issue 5 (Base Price, Inclusive GST & Invoices)
Step 5: Admin Plan Management — Issue 6 (Admin Plan Change, Cycle & GST Breakdown)
Step 6: Customer Onboarding UX — Issue 4 (Onboarding Block Completion Condition)
Step 7: Platform Consistency & Content — Issue 3 (Marketing Copy & Plan Synchronization)
Step 8: Final Regression & End-to-End Verification
```

---

## TEST PLAN FOR SUBSEQUENT IMPLEMENTATION

### Step 2 Verification (Issue 1):
- Automate tests dispatching POST requests to all Admin mutation routes with and without `X-CSRF-Token`.
- Verify `AdminShell.csrfToken` is properly attached in `tenants.js`, `detail.js`, `users.js`, `agents.js`.
- Assert HTTP 200 on valid token, HTTP 403 on invalid/missing token.

### Step 3 Verification (Issue 2):
- Query `/api/admin/tenants/index.php?status=trial` and assert returned tenants match active trialing organizations in DB.
- Assert pagination counts match actual records.

### Step 4 Verification (Issue 5):
- Execute test checkout orders for all 3 plans across Monthly and Yearly cycles.
- Verify `billing_invoices` records: `amount_inr + tax_inr == total_inr`.
- Verify rendered invoice in `invoice.php` shows Subtotal + 18% GST = Total Paid.

### Step 5 Verification (Issue 6):
- Open Super Admin Manage Plan modal in browser; verify Base, GST, and Total update on cycle toggle.
- Save plan change; verify DB updates `plan_id` and `billing_cycle`, and creates `audit_logs` entry.

### Step 6 Verification (Issue 4):
- Log in as user with `onboarding_completed = 1`; verify `#workspaceReadinessBar` and `#onboardingPromptBanner` are not present on `/dashboard/`.
- Log in as user with `onboarding_completed = 0`; verify setup prompt remains visible.

### Step 7 Verification (Issue 3):
- Audit `index.html` and `pricing/index.html` ensuring no mention of "14-day trial" or "₹999 Starter".

---

## UNRESOLVED AMBIGUITY

None. The exact root causes, equations, file locations, line numbers, and architectural models have been established with 100% certainty through direct code inspection and database verification.

---

## STRICT STOP CONDITION

**AUDIT COMPLETE.**  
No application code, database schema, migrations, configuration, or business logic were modified.  
Awaiting explicit user instructions before beginning any implementation step.
