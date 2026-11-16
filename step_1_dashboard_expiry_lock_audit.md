# STEP 1 — SUBSCRIPTION EXPIRY DASHBOARD ACCESS AUDIT REPORT

**Project:** Monk IT X AI Chatbot SaaS  
**Project Path:** `D:\projects\ai-chatbot`  
**Phase:** Step 1 — Architecture Audit (Read-Only)  
**Status:** Audit Complete — Awaiting Approval Before Implementation  

---

## 1. Executive Summary & Audit Purpose

This audit investigates the existing subscription expiry, customer dashboard access, billing, and payment verification architecture of the Monk IT X platform.

### Primary Objective
Establish the technical requirements and architecture for a **Mandatory Subscription Expiry Billing Lock**:
> When a customer's subscription expires (or an organization has no active, operational paid plan or free trial), all protected customer dashboard modules and data APIs must be inaccessible. The customer must be redirected to and locked within the Customer Billing module (`/dashboard/billing/`) until a valid paid subscription is successfully verified by the backend.

### Key Finding
Currently, when a customer's 72-hour trial or paid subscription expires:
1. `SubscriptionEntitlementService::isSubscriptionOperational()` accurately returns `false`.
2. The UI displays an "Expired" status badge and a warning banner.
3. Specific billable mutations (such as creating an agent, uploading knowledge files beyond quota, or streaming AI chat) return `HTTP 403 Forbidden`.
4. **However, customer dashboard pages and read APIs remain accessible**: Customers can freely browse `/dashboard/`, `/dashboard/agents/`, `/dashboard/knowledge/`, `/dashboard/conversations/`, `/dashboard/channels/`, `/dashboard/leads/`, `/dashboard/automation/`, `/dashboard/analytics/`, `/dashboard/team/`, and `/dashboard/settings/`.
5. Static HTML files are served directly by Nginx without server-side PHP evaluation.
6. A unified, defense-in-depth gate (both client-side dashboard redirection and server-side API enforcement) is required to lock expired workspaces without disrupting payment callbacks, webhooks, or authentication.

---

## 2. Core Business Rules & Invariants

| Rule | Enforcement Strategy | Source of Truth |
| :--- | :--- | :--- |
| **No Auto Free Trial** | Free trial is never auto-activated on signup or login. Requires explicit customer activation. | `organizations.trial_used`, `public/api/billing/trial.php` |
| **No Trial Reset** | `organizations.trial_used` is permanently set to `1` upon activation. It is never reset to `0`. | `organizations.trial_used` |
| **Expired Trial Non-Restartable** | Once a 72-hour trial has expired (`trial_ends_at <= NOW()`), it cannot be restarted under any circumstance. | `BillingService::getOrganizationSubscription`, `trial.php` |
| **Paid Plans Ineligible for Trial** | Starter, Pro, and Enterprise plans never receive free trials (`trial_eligible = 0`). Only the Free tier is trial-eligible. | `plans.trial_eligible` |
| **Canceled Paid Grace Period** | A canceled paid subscription (`cancel_at_period_end = 1`) with `current_period_end > NOW()` **must retain full dashboard access** until `current_period_end`. | `SubscriptionEntitlementService::isSubscriptionOperational` |
| **Canceled Period-End Expiry** | Once `current_period_end <= NOW()`, a canceled subscription transitions to `expired` and the billing lock engages immediately. | `BillingService::getOrganizationSubscription` |
| **Strict Payment Verification** | A failed, pending, forged, or unverified payment must **never** unlock the dashboard. Frontend payment success is never treated as proof of payment. | `BillingService::verifyAndActivatePayment` (HMAC SHA-256 + remote Razorpay API verification) |
| **Workspace Preservation** | Reactivation preserves the exact same customer account, organization ID, agents, documents, vectors, conversations, and settings. No data is purged on expiry. | `BillingService::finalizeCapturedPayment` |
| **Central Authority** | `SubscriptionEntitlementService` and `BillingService` remain the sole source of truth for operational status and entitlements. | `SubscriptionEntitlementService.php` |

---

## 3. Deep-Dive Architecture Inspection

### 3.1. `SubscriptionEntitlementService.php`
- Located at: `app/Services/SubscriptionEntitlementService.php`
- **Method `isSubscriptionOperational(array $subscription): bool`**:
  - Rejects with `false` if `status === 'no_plan'` or `empty($subscription['plan_id'])`.
  - Rejects with `false` if `organization_status` is `suspended` or `deleted`.
  - For `status === 'trialing'`: Returns `true` **only if** `trial_ends_at > NOW()`.
  - For `status === 'active'`: Returns `true` **only if** `current_period_end >= NOW()` (for paid plans with `price_paise > 0`).
  - For `status === 'canceled'`: Returns `true` **if and only if** `cancel_at_period_end == 1`, `price_paise > 0`, and `current_period_end > NOW()`.
  - For `expired`, `suspended`, `past_due`, `incomplete`: Always returns `false`.
- **Method `getEntitlements(PDO $pdo, int $organizationId): array`**:
  - Returns `has_active_plan` (boolean), `subscription.is_operational` (boolean), `subscription.status`, `trial`, `flags`, and `quotas`.
- **Quota Enforcers**:
  - `enforceAgentLimit`, `enforceMessageLimit`, `enforceTeamLimit`, `enforceStorageLimit`, `enforceFeatureAccess`: All check `!isSubscriptionOperational($sub)` and return `HTTP 403 Forbidden` with `code: 'SUBSCRIPTION_INACTIVE'`.

### 3.2. `BillingService.php`
- Located at: `app/Services/BillingService.php`
- **Method `getOrganizationSubscription(PDO $pdo, int $organizationId): array`**:
  - Joins `organization_subscriptions`, `plans`, and `organizations`.
  - If no row exists in `organization_subscriptions`: Returns `status: 'no_plan'`, `is_operational: false`, `trial_eligible: !$trialUsed`.
  - Automatic trial expiration: If `status === 'trialing'` and `trial_ends_at <= NOW()`, updates status to `'expired'`, sets `suspension_reason = 'trial_expired'`, and auto-pauses active/processing bots.
  - Automatic cancellation period-end expiration: If `current_period_end <= NOW()` and `status === 'canceled'` (or `cancel_at_period_end = 1`), updates status to `'expired'`, sets `suspension_reason = 'period_ended_after_cancel'`, and auto-pauses active/processing bots.
  - If `status === 'active'` but `current_period_end < NOW()` for a paid plan, marks status as `'past_due'`.

### 3.3. Customer Authentication & Session Handling
- Located at: `app/Auth/SaaSAuth.php` and `public/api/auth/`
- **Current `SaaSAuth::requireLogin()`**:
  - Only verifies that session variables `saas_authenticated`, `saas_user_id`, `saas_organization_id`, and `saas_role_id` exist.
  - Does **not** check whether the organization's subscription is operational.
  - Exits with `HTTP 401 Unauthorized` if unauthenticated.
- **Session API (`public/api/auth/session.php`)**:
  - Returns `authenticated: true`, `csrf_token`, `user`, `organization`, `role`, and `permissions`.
  - Does not return subscription status or `is_operational` directly (callers fetch `/api/billing/entitlements.php`).

### 3.4. Dashboard Routing & Static File Serving (Nginx)
- Nginx configuration: `docker/nginx/default.conf`
  - Rule: `location / { try_files $uri $uri/ /index.php?$query_string; }`
  - All customer dashboard pages (`/dashboard/index.html`, `/dashboard/agents/index.html`, etc.) are static HTML files served directly by Nginx.
  - Nginx does not execute PHP when serving `.html` files. Therefore, server-side route redirection cannot be done directly inside `index.html` without either:
    1. A client-side routing guard in the shared dashboard shell (`public/dashboard/components/sidebar.js`), or
    2. Serving dashboard routes through a PHP entry point or Nginx auth subrequest.
  - The established platform architecture uses client-side SPA-style components (`sidebar.js` and `topbar.js`) with backend API guards.

### 3.5. Marketing Website Profile Dropdown & "Go to Dashboard"
- Located at: `public/marketing/js/marketing-auth.js`
- Checks `/api/auth/session.php` and `/api/billing/entitlements.php`.
- Renders:
  - Plan badge and status pill (`Active`, `3-Day Trial`, `No Plan`, `Expired`, `Canceled`).
  - Action link: `<a href="/dashboard/" class="dropdown-btn-dashboard" id="dropdownGoToDashboard">Go to Dashboard</a>`.
  - Mobile card: `<a href="/dashboard/" class="mobile-card-btn mobile-dashboard-btn">Go to Dashboard &rarr;</a>`.
- Current behavior: Always directs authenticated customers to `/dashboard/`.

### 3.6. Customer Billing Page & APIs
- Page: `public/dashboard/billing/index.html` and `public/dashboard/billing/js/billing.js`
- Already contains:
  - Current subscription status card (displays status, period end, renewal details, and trial countdown).
  - Subscription expired warning banner with upgrade prompt.
  - Plan selection cards (Starter, Pro, Enterprise) with monthly/yearly billing cycle toggles.
  - 3-Day Free Trial activation button (for eligible customers).
  - Razorpay Checkout modal with order creation and verification.
  - Payment history table and invoice download modals.
- Supported APIs:
  - `GET /api/billing/overview.php`: Requires `billing.view`.
  - `GET /api/billing/plans.php`: Public/authenticated plans list.
  - `GET /api/billing/entitlements.php`: Requires login.
  - `POST /api/billing/create-order.php`: Requires `billing.manage` + CSRF.
  - `POST /api/billing/verify-payment.php`: Requires `billing.manage` + CSRF.
  - `POST /api/billing/cancel-order.php`: Requires `billing.manage` + CSRF.
  - `GET /api/billing/order-status.php`: Requires `billing.view`.
  - `GET /api/billing/history.php`: Requires `billing.view`.
  - `GET /api/billing/invoice.php`: Requires `billing.view`.
  - `POST /api/billing/trial.php`: Requires `billing.manage` + CSRF.
  - `POST /api/billing/cancel.php`: Requires `billing.manage` + CSRF.

### 3.7. Razorpay Order Creation & Payment Verification
- `BillingService::createCheckoutOrder`:
  - Validates plan ID and billing interval.
  - Computes amount in paise from database.
  - Calls `RazorpayClient->createOrder()` and inserts record in `billing_payments` with `status = 'created'`.
- `BillingService::verifyAndActivatePayment`:
  - Enforces mandatory `razorpay_order_id`, `razorpay_payment_id`, and `razorpay_signature`.
  - Validates HMAC SHA-256 signature using `hash_equals()`.
  - Replay prevention: Ensures `razorpay_payment_id` has not been claimed by another payment order.
  - Gateway verification: Calls Razorpay API (`fetchPayment()`) to confirm capture status, amount, and currency.
  - Atomic transaction: Updates `billing_payments.status = 'captured'`, upserts `organization_subscriptions` with `status = 'active'`, updates periods, restores paused bots up to plan limits, and generates invoice idempotently.

### 3.8. Webhook Handling & Idempotency
- Endpoint: `public/api/billing/webhook.php` -> `BillingService::processWebhook()`
- Anonymous server-to-server endpoint.
- Verifies `X-Razorpay-Signature` against `RAZORPAY_WEBHOOK_SECRET`.
- Deduplicates using `billing_webhook_logs.event_id` unique constraint.
- Processes `payment.captured`, `order.paid`, `payment.failed`, `subscription.cancelled`, and `subscription.halted`.
- **Must never be blocked by session or subscription checks.**

---

## 4. Route Classification: Locked vs. Accessible

### 4.1. Routes That MUST REMAIN ACCESSIBLE During Billing Lock (Exceptions)

These routes must remain accessible even when an organization's subscription is `expired`, `no_plan`, `suspended`, or `past_due`:

| Category | Endpoint / Path | Method | Reason |
| :--- | :--- | :--- | :--- |
| **Authentication** | `/login/`, `/public/login/*` | `GET` | User sign-in page |
| | `/signup/`, `/public/signup/*` | `GET` | User registration page |
| | `/api/auth/login.php` | `POST` | Customer authentication |
| | `/api/auth/logout.php` | `POST` | Customer sign-out |
| | `/api/auth/session.php` | `GET` | Session validation and CSRF token retrieval |
| | `/api/auth/verify-otp.php` | `POST` | Email verification |
| | `/api/auth/resend-verification.php` | `POST` | OTP resend |
| | `/api/auth/forgot-password.php` | `POST` | Password recovery request |
| | `/api/auth/reset-password.php` | `POST` | Password reset |
| | `/api/auth/google-login.php` | `POST` | Google OAuth authentication |
| **Billing & Payments** | `/dashboard/billing/` | `GET` | **Primary recovery destination where customer selects and purchases plan** |
| | `/dashboard/billing/billing.css` | `GET` | Billing stylesheet |
| | `/dashboard/billing/js/billing.js` | `GET` | Billing frontend logic |
| | `/dashboard/components/*` | `GET` | Sidebar and topbar assets |
| | `/dashboard/css/*` | `GET` | Shared dashboard stylesheets |
| | `/api/billing/plans.php` | `GET` | Plan list, prices, and features |
| | `/api/billing/entitlements.php` | `GET` | Current entitlement status and lock determination |
| | `/api/billing/overview.php` | `GET` | Overview metrics and active subscription info |
| | `/api/billing/create-order.php` | `POST` | Razorpay checkout order creation |
| | `/api/billing/verify-payment.php` | `POST` | **Payment verification & subscription reactivation** |
| | `/api/billing/cancel-order.php` | `POST` | User cancels pending checkout modal |
| | `/api/billing/order-status.php` | `GET` | Order polling during payment |
| | `/api/billing/history.php` | `GET` | Previous payment history |
| | `/api/billing/invoice.php` | `GET` | Past invoice inspection |
| | `/api/billing/trial.php` | `POST` | Free trial activation (if eligible; rejects with 409 if already used) |
| **Payment Gateways** | `/api/billing/webhook.php` | `POST` | Razorpay webhook processing (unauthenticated, signature-protected) |
| **Marketing Pages** | `/`, `/pricing/`, `/features/`, `/about/`, `/faq/`, `/contact/` | `GET` | Public marketing site |
| | `/widget.js`, `/api/widget/*` | `GET` | Public website widget runtime (chat stream will reject if non-operational) |

---

### 4.2. Routes That MUST BE LOCKED When Subscription Is Inactive / Expired

When an organization's subscription is not operational (`is_operational === false`), access to these modules must be strictly blocked:

#### A. Protected Customer Dashboard UI Pages (Redirected to `/dashboard/billing/?reason=expired`)
1. `/dashboard/` (Dashboard Overview)
2. `/dashboard/agents/` (AI Agents)
3. `/dashboard/knowledge/` (Knowledge Base & Ingestion)
4. `/dashboard/conversations/` (Conversations, Messages & Live Handover)
5. `/dashboard/channels/` (Channels & Widget Customization)
6. `/dashboard/leads/` (Contacts & Leads Management)
7. `/dashboard/automation/` (Automation Engine & Business Hours)
8. `/dashboard/analytics/` (Analytics & Export)
9. `/dashboard/integrations/` (API Tokens & Outgoing Webhooks)
10. `/dashboard/team/` (Team Members & Invitations)
11. `/dashboard/settings/` (Organization Settings)
12. `/onboarding/` (Onboarding Wizard — requires operational trial or active plan)

#### B. Protected Customer Dashboard Backend APIs (Blocked with `HTTP 403 Forbidden`)
1. `/api/agents/*` (Agent creation, listing, updating, deleting)
2. `/api/knowledge/*` (Knowledge base listing, file uploads, crawling, deleting)
3. `/api/conversations/*` (Conversations, messages, assignments, status changes)
4. `/api/channels/*` (Widget configuration updates, channel integrations)
5. `/api/leads/*` (Lead viewing, creation, updating, exporting, scoring)
6. `/api/contacts/*` (Contact management)
7. `/api/automation/*` (Rule creation, updating, business hours)
8. `/api/analytics/*` (Analytics overview, trends, exports)
9. `/api/integrations/*` (API key creation, webhook configuration)
10. `/api/team/*` (Member listing, invitations, role changes, removals)
11. `/api/settings/organization*` (Organization profile updates)
12. `/api/forms/*` (Custom lead form management)
13. `/api/onboarding/*` (Onboarding progression APIs)

---

## 5. Proposed Architecture: Two-Tier Billing Lock Guard

To ensure bulletproof protection without vulnerabilities or bypasses, a **two-tier defense** is proposed:

```
                                  [ Incoming Request ]
                                           │
                    ┌──────────────────────┴──────────────────────┐
                    ▼                                             ▼
          [ Static HTML Page ]                           [ Backend PHP API ]
                    │                                             │
                    ▼                                             ▼
    [ sidebar.js Session Guard ]                    [ SaaSAuth::requireOperationalSubscription() ]
                    │                                             │
        Is session authenticated?                     Is user logged in & org active?
            ├── No ──► Redirect /login/                   ├── No ──► HTTP 401 Unauthorized
            └── Yes                                       └── Yes
                    │                                             │
      Is route /dashboard/billing/?                  Is route in Billing Exemption List?
            ├── Yes ──► Allow Access                      ├── Yes ──► Allow API Execution
            └── No                                        └── No
                    │                                             │
     Subscription is_operational?                  Subscription is_operational?
            ├── Yes ──► Allow Access                      ├── Yes ──► Allow API Execution
            └── No ──► Redirect to:                       └── No ──► HTTP 403 Forbidden:
                /dashboard/billing/?reason=expired            { "success": false,
                                                                "error": "Subscription expired",
                                                                "code": "SUBSCRIPTION_EXPIRED",
                                                                "upgrade_url": "/dashboard/billing/" }
```

### Tier 1: Client-Side Dashboard UI Guard & Sidebar Lock
1. **Shared Dashboard Shell Guard (`public/dashboard/components/sidebar.js`)**:
   - `sidebar.js` already runs on every dashboard page and caches entitlements from `/api/billing/entitlements.php`.
   - Add a centralized route guard function: `enforceSubscriptionAccess(entitlements)`.
   - If `!entitlements.subscription.is_operational`:
     - If current page is **not** `/dashboard/billing/` (e.g. `/dashboard/`, `/dashboard/agents/`, etc.):
       - Immediately redirect to `/dashboard/billing/?reason=expired`.
     - In the sidebar navigation menu:
       - Visually lock all menu items except **Billing** (`class="nav-link nav-locked"`, with lock icon badge).
       - Prevent clicks/navigation to locked pages.
     - On `/dashboard/billing/`:
       - Display a prominent, persistent **Billing Lock Alert Banner**:
         > ⚠️ **Workspace Access Locked:** Your subscription has expired. Protected dashboard features are locked until a plan is activated. Choose a plan below to unlock your workspace.
2. **Marketing Site Navigation (`public/marketing/js/marketing-auth.js`)**:
   - When `!has_active_plan` or `!is_operational`, update the profile dropdown "Go to Dashboard" button:
     - Change link to `/dashboard/billing/?reason=expired`.
     - Change label to **"Renew Subscription &rarr;"** or **"Select Plan &rarr;"** so expired users are not surprised by the redirect.

### Tier 2: Server-Side Backend API Guard
1. **New Central Guard Method: `SaaSAuth::requireOperationalSubscription(?PDO $pdo = null): void`**:
   - Can be called directly or added as a standard requirement in protected API routes.
   - Calls `SubscriptionEntitlementService::isSubscriptionOperational()`.
   - If non-operational:
     ```php
     http_response_code(403);
     header('Content-Type: application/json; charset=utf-8');
     echo json_encode([
         'success' => false,
         'error' => 'Your subscription has expired or is inactive. Please renew your plan to access this resource.',
         'code' => 'SUBSCRIPTION_EXPIRED',
         'upgrade_required' => true,
         'upgrade_url' => '/dashboard/billing/'
     ]);
     exit;
     ```
2. **Exemption Preservation**:
   - `SaaSAuth::requireLogin()` remains purely an authentication check (does not reject expired users, allowing `/api/auth/session.php`, `/api/billing/*`, and `/api/auth/logout.php` to function smoothly).
   - Only protected domain APIs call `SaaSAuth::requireOperationalSubscription()`.

---

## 6. Payment Verification & Reactivation Flow

```mermaid
sequenceDiagram
    autonumber
    actor Customer as Customer (Expired)
    participant BillingUI as /dashboard/billing/
    participant CreateOrder as /api/billing/create-order.php
    participant RazorpaySDK as Razorpay Checkout SDK
    participant VerifyAPI as /api/billing/verify-payment.php
    participant BillingService as BillingService::finalizeCapturedPayment
    participant DB as MySQL Database

    Note over Customer, BillingUI: Workspace is locked. Customer navigates to Billing.
    Customer->>BillingUI: Selects Plan (e.g. Pro Monthly)
    BillingUI->>CreateOrder: POST { plan_id: 3, interval: "monthly" } (with CSRF)
    CreateOrder->>DB: Insert billing_payments (status='created')
    CreateOrder-->>BillingUI: Returns { order_id, amount_paise, key_id }

    BillingUI->>RazorpaySDK: Opens Razorpay Checkout Modal
    Customer->>RazorpaySDK: Completes Payment on Gateway
    RazorpaySDK-->>BillingUI: Returns { razorpay_order_id, razorpay_payment_id, razorpay_signature }

    Note over BillingUI, VerifyAPI: Frontend success is NOT proof. Server must verify.
    BillingUI->>VerifyAPI: POST { razorpay_order_id, razorpay_payment_id, razorpay_signature }
    VerifyAPI->>VerifyAPI: 1. Verify HMAC SHA-256 Signature
    VerifyAPI->>VerifyAPI: 2. Check razorpay_payment_id uniqueness (replay guard)
    VerifyAPI->>VerifyAPI: 3. Verify capture status with Razorpay REST API
    VerifyAPI->>BillingService: finalizeCapturedPayment() (DB Transaction)
    
    BillingService->>DB: Lock payment & org FOR UPDATE
    BillingService->>DB: UPDATE billing_payments SET status='captured'
    BillingService->>DB: UPSERT organization_subscriptions SET status='active', periods updated
    BillingService->>DB: RESTORE paused bots up to plan limit (status='active')
    BillingService->>DB: INSERT billing_invoices (status='paid')
    BillingService-->>VerifyAPI: Returns { success: true, redirect: "/dashboard/" }

    VerifyAPI-->>BillingUI: HTTP 200 OK { success: true, is_operational: true, redirect: "/dashboard/" }
    Note over BillingUI, Customer: Dashboard is unlocked immediately!
    BillingUI->>Customer: Redirects to /dashboard/ (Full Access Restored)
```

### Verification Security Invariants
1. **No Frontend Trust**: Frontend Razorpay modal success handler cannot unlock the dashboard. The dashboard remains locked until `/api/billing/verify-payment.php` executes and succeeds.
2. **Failed/Cancelled Checkout**: If customer closes the Razorpay modal, payment fails, or user cancels, local payment remains `created` or `failed`. The dashboard remains strictly locked.
3. **Webhook Concurrency**: If the customer closes the browser window after paying in Razorpay, the incoming webhook (`/api/billing/webhook.php` -> `payment.captured`) finalizes the payment idempotently using the exact same transaction logic, unlocking the account so their next visit finds an active dashboard.

---

## 7. Affected Files & Scope of Work

| File | Type | Planned Role in Implementation |
| :--- | :--- | :--- |
| `app/Auth/SaaSAuth.php` | Backend PHP | Add `requireOperationalSubscription()` helper method using `SubscriptionEntitlementService`. |
| `public/dashboard/components/sidebar.js` | Frontend JS | Add subscription operational check; redirect expired users to `/dashboard/billing/?reason=expired`; apply `.nav-locked` styling to sidebar menu items. |
| `public/dashboard/components/topbar.js` | Frontend JS | Display "Expired" badge in workspace menu if subscription is non-operational. |
| `public/dashboard/billing/js/billing.js` | Frontend JS | Handle `?reason=expired` query parameter; display prominent lock alert banner; highlight plan selection cards. |
| `public/dashboard/billing/billing.css` | Frontend CSS | Styling for the billing lock banner and highlighted plan cards. |
| `public/dashboard/css/dashboard.css` | Frontend CSS | Styling for locked sidebar links (`.nav-locked`, lock icons, disabled cursor). |
| `public/marketing/js/marketing-auth.js` | Frontend JS | Intelligently adapt "Go to Dashboard" link to point directly to `/dashboard/billing/?reason=expired` with "Renew Subscription" label when expired. |
| Protected Domain APIs (`public/api/...`) | Backend PHP | Integrate `SaaSAuth::requireOperationalSubscription()` in protected endpoints (agents, knowledge, conversations, leads, automation, analytics, integrations, team, settings). |

---

## 8. Potential Risks & Mitigation Strategies

| Risk | Impact | Mitigation Strategy |
| :--- | :--- | :--- |
| **Redirect Loop** | User redirected indefinitely between `/dashboard/` and `/dashboard/billing/`. | Explicitly check `window.location.pathname.startsWith('/dashboard/billing')` before triggering any redirect. Never redirect when already on `/dashboard/billing/`. |
| **Blocking Legitimate Renewal** | Expired user cannot access billing APIs or complete payment because guard blocks them. | Strict exemption list for all `/api/billing/*` routes and `/api/auth/session.php`. `requireOperationalSubscription()` is never called in billing endpoints. |
| **Breaking Canceled Grace Period** | A user who canceled but paid until the end of the month gets locked out early. | `SubscriptionEntitlementService::isSubscriptionOperational` already has explicit support for `cancel_at_period_end = 1` with future `current_period_end`. Retain this logic and test thoroughly. |
| **Webhook Interruption** | Razorpay webhooks fail due to auth or session checks. | Webhook route (`/api/billing/webhook.php`) has zero session dependencies and is completely excluded from SaaSAuth checks. |
| **Accidental Free Trial Activation** | Expired users or existing organizations get free trial restarted. | `trial.php` strictly enforces `trial_used === 1` rejection with `HTTP 409`. Renewal requires paid plan selection. |
| **Stale Cached Entitlements** | User pays but client-side cache still thinks subscription is expired. | In `verifyCheckoutPayment()`, explicitly clear `window.__cachedEntitlements = null` and fetch fresh entitlements before redirecting. |

---

## 9. Recommended Step-by-Step Implementation Sequence

1. **Phase 1: Backend Security Guard (`app/Auth/SaaSAuth.php`)**
   - Implement `SaaSAuth::requireOperationalSubscription(?PDO $pdo = null)`.
   - Wire guard into sample protected API endpoints (e.g. `public/api/agents/index.php`, `public/api/conversations/index.php`, `public/api/knowledge/index.php`).
   - Verify that `/api/billing/*` endpoints remain completely unblocked.
2. **Phase 2: Client-Side Dashboard Guard & Navigation Locking (`sidebar.js` & `dashboard.css`)**
   - In `sidebar.js`, check `entitlements.subscription.is_operational`.
   - If non-operational and not on `/dashboard/billing/`, trigger `window.location.href = '/dashboard/billing/?reason=expired'`.
   - Add `.nav-locked` styling and disable click navigation for locked menu items.
3. **Phase 3: Billing Page Lock Alert & UX (`billing.js` & `billing.css`)**
   - Detect `?reason=expired` on `/dashboard/billing/`.
   - Render high-visibility workspace lock banner explaining that dashboard access is locked pending plan renewal.
   - Smooth-scroll to and highlight the plan pricing grid.
4. **Phase 4: Marketing Website Profile Synchronization (`marketing-auth.js`)**
   - Update marketing profile dropdown to show "Renew Subscription" pointing directly to `/dashboard/billing/?reason=expired` when expired.
5. **Phase 5: Comprehensive Automated Verification Suite**
   - Write end-to-end regression tests covering:
     - Expired trial user attempting to load `/dashboard/` -> redirected to `/dashboard/billing/?reason=expired`.
     - Expired user attempting to call protected APIs -> receives `HTTP 403 { code: 'SUBSCRIPTION_EXPIRED' }`.
     - Canceled user with future `current_period_end` -> full access retained.
     - Canceled user with past `current_period_end` -> access locked.
     - Valid Razorpay payment verification -> unlocks dashboard immediately and restores access to `/dashboard/`.
     - Unverified/failed payment -> remains locked.

---

## 10. Strict Stop & Sign-Off

This audit has been conducted without modifying any application code or database records.

**Status:** Ready for review. Implementation will proceed only upon explicit user approval.
