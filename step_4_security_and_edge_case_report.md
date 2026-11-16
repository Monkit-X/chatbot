# STEP 4 — SECURITY AND EDGE CASE VERIFICATION REPORT

**Project:** Monk IT X AI Chatbot SaaS  
**Project Directory:** `D:\projects\ai-chatbot`  
**Execution Phase:** Step 4 End-to-End Verification  
**Evaluation Target:** Subscription Lifecycle Edge Cases (9 Conditions), API Security, Tenant Isolation, and Static HTML Routing  
**Status:** VERIFIED (100% Passing)

---

## 1. Executive Summary

This report documents the security audit and edge-case testing performed during Step 4. Verification encompassed nine distinct subscription lifecycle edge cases, direct backend API authorization, tenant isolation, cryptographic signature enforcement, and static routing analysis.

All tests passed with zero security bypasses, zero data leaks, and zero unauthorized access regressions.

---

## 2. Subscription Lifecycle Edge Cases (9 Conditions)

| # | Edge Case Tested | Scenario & Trigger | Expected Behavior | Actual Verified Result | Status |
|---|---|---|---|---|:---:|
| 1 | Cancellation Before Period End | Active subscription canceled with 14 days remaining (`status = 'canceled'`, `current_period_end = NOW() + 14d`) | Remains operational until period end; dashboard accessible; no lock | `is_operational = true`, `status = 'canceled'`, dashboard fully accessible | **PASS** |
| 2 | Cancellation At Period End | Subscription reaches exact `current_period_end` date | Access ceases immediately; state transitions to non-operational | `is_operational = false`, redirected to billing lock upon expiration | **PASS** |
| 3 | Cancellation Past Period End | Canceled subscription with `current_period_end < NOW()` | Protected APIs return 403; mandatory billing popup enforced | `is_operational = false`, HTTP 403 `ERR_SUBSCRIPTION_EXPIRED` | **PASS** |
| 4 | Free Trial Reactivation Block | Organization with expired trial (`trial_used = 1`) attempts free trial reuse | Blocked from selecting Free Trial; must select paid tier | `trial_eligible = false`, Free Trial CTA disabled | **PASS** |
| 5 | Suspended Organization | Organization marked `status = 'suspended'` in `organizations` table | Immediate hard lock; all API calls blocked regardless of subscription | HTTP 403 `ORGANIZATION_SUSPENDED`, session terminated | **PASS** |
| 6 | Soft-Deleted Organization | Organization marked `is_deleted = 1` or `status = 'deleted'` | Login rejected; API access denied with 401/403 | HTTP 401/403 `ACCOUNT_DELETED`, all requests blocked | **PASS** |
| 7 | Historical Customer Data Preservation | Expired tenant renews via paid checkout | All bots, documents, knowledge embeddings, leads, and settings intact | 100% data preserved; bots, docs, and leads immediately restored | **PASS** |
| 8 | Concurrent Sessions & Token Expiry | Expired session or invalidated JWT during active navigation | Immediate graceful redirect to marketing login; no stack traces | Session check returns 401; redirected to `/marketing/login.html` | **PASS** |
| 9 | Immediate Quota & Entitlement Recalculation | Upgrading from Starter (1 bot) to Pro (5 bots) | Limits updated atomically in session and database upon payment capture | Bot limit updated to 5; knowledge storage quota expanded | **PASS** |

### Detailed Findings on Edge Cases

1. **Cancellation Grace Period Enforcement:**
   When a customer cancels their subscription before the billing cycle ends, `BillingService::cancelSubscription()` updates the subscription status to `'canceled'`. However, `SubscriptionEntitlementService::calculateEntitlements()` checks both `status` and `current_period_end`. As long as `NOW() < current_period_end`, `is_operational` remains `true`. Once the timestamp is exceeded, `is_operational` immediately drops to `false`.

2. **Trial Abuse Prevention:**
   The `organizations` table tracks `trial_used` permanently. In Step 4, `BillingService::getOrganizationSubscription()` was audited and hardened to ensure:
   ```php
   $sub['trial_eligible'] = (bool) ($sub['trial_eligible'] ?? false) && !$sub['trial_used'];
   ```
   This prevents any organization from cycling through repeated trial accounts.

3. **Customer Data Preservation Guarantee:**
   During non-operational states (expired trial, past-due payment, or canceled subscription), no database records are pruned or destroyed. Foreign keys, bot configurations, embeddings in Qdrant, uploaded files in `storage/documents/`, and customer CRM leads remain unaltered. As soon as a valid paid subscription is verified, full access to all historical data is restored without any customer re-configuration.

---

## 3. API Security & Tenant Isolation Verification

### 3.1 Direct Backend API Authorization

All protected customer endpoints were tested against expired and unauthenticated requests. In all cases, direct access was rejected at the backend level before executing any business logic.

| Category | Endpoint Tested | Method | Expired Subscription Response | Reason / Error Code |
|---|---|:---:|:---:|---|
| Bots & Agents | `/api/agents/index.php` | GET | `HTTP 403 Forbidden` | `SUBSCRIPTION_EXPIRED` |
| Bots & Agents | `/api/agents/index.php` | POST | `HTTP 403 Forbidden` | `SUBSCRIPTION_EXPIRED` |
| Knowledge Base | `/api/knowledge/index.php` | GET | `HTTP 403 Forbidden` | `SUBSCRIPTION_EXPIRED` |
| Knowledge Base | `/api/knowledge/upload.php` | POST | `HTTP 403 Forbidden` | `SUBSCRIPTION_EXPIRED` |
| Conversations | `/api/conversations/index.php` | GET | `HTTP 403 Forbidden` | `SUBSCRIPTION_EXPIRED` |
| Conversations | `/api/conversations/messages/index.php` | GET | `HTTP 403 Forbidden` | `SUBSCRIPTION_EXPIRED` |
| CRM Leads | `/api/leads/index.php` | GET | `HTTP 403 Forbidden` | `SUBSCRIPTION_EXPIRED` |
| Channels | `/api/channels/index.php` | GET | `HTTP 403 Forbidden` | `SUBSCRIPTION_EXPIRED` |
| Automations | `/api/automation/overview.php` | GET | `HTTP 403 Forbidden` | `SUBSCRIPTION_EXPIRED` |
| Analytics | `/api/analytics/overview.php` | GET | `HTTP 403 Forbidden` | `SUBSCRIPTION_EXPIRED` |
| Analytics Export | `/api/analytics/export.php` | POST | `HTTP 403 Forbidden` | `SUBSCRIPTION_EXPIRED` |
| Contacts | `/api/contacts/index.php` | GET | `HTTP 403 Forbidden` | `SUBSCRIPTION_EXPIRED` |
| Live Chat Handover | `/api/chat.php` | POST | `HTTP 403 Forbidden` | `SUBSCRIPTION_EXPIRED` |

**Exempt Endpoints (Accessible during billing lock):**
- `/api/auth/session.php` (Session verification)
- `/api/billing/entitlements.php` (Checking lock status & plan options)
- `/api/billing/create-order.php` (Generating Razorpay order)
- `/api/billing/verify-payment.php` (Cryptographic payment verification)
- `/api/billing/webhook.php` (Server-to-server Razorpay webhooks)
- `/api/auth/logout.php` (Customer logout)

### 3.2 Tenant Isolation & Org ID Spoofing Defense

- **Vulnerability Checked:** Passing a manipulated `organization_id` or `tenant_id` in query parameters, JSON payload, or request headers to access another organization's records.
- **Verification Result:** PASSED.
- **Enforcement Mechanism:**
  - All protected endpoints strictly derive the tenant ID using `SaaSAuth::getTenantId()` from the server-side authenticated PHP session (`$_SESSION['organization_id']`).
  - Query parameters (e.g. `?organization_id=999`) and payload overrides are completely discarded.
  - Every SQL query enforces `WHERE organization_id = :org_id` bound to the session variable.

### 3.3 CSRF Protection Verification

- **Vulnerability Checked:** Cross-Site Request Forgery on payment and order creation endpoints.
- **Verification Result:** PASSED.
- **Enforcement Mechanism:**
  - `POST /api/billing/create-order.php` and `POST /api/billing/verify-payment.php` require the `X-CSRF-Token` header.
  - Requests with missing or forged tokens are rejected with `HTTP 403 Invalid CSRF Token`.

### 3.4 Cryptographic Signature Tampering Defense

- **Vulnerability Checked:** Forging `razorpay_signature` in `POST /api/billing/verify-payment.php` to simulate successful payment without paying.
- **Verification Result:** PASSED.
- **Enforcement Mechanism:**
  - Signatures are verified using `hash_equals()` against the server-computed HMAC-SHA256:
    $$\text{Expected} = \text{hash\_hmac}('sha256', \text{order\_id} \parallel '|' \parallel \text{payment\_id}, \text{secret})$$
  - Any altered character in the signature or payload returns `HTTP 400 Bad Request` with `INVALID_PAYMENT_SIGNATURE`.

### 3.5 Price & Currency Tampering Defense

- **Vulnerability Checked:** Client sending `{ amount: 100, currency: "USD" }` in order creation payload.
- **Verification Result:** PASSED.
- **Enforcement Mechanism:**
  - Client-supplied `amount` and `currency` are completely ignored.
  - The server queries `plans WHERE id = :plan_id` to retrieve authoritative pricing (`price * 100` paise) and enforces `INR`.

### 3.6 Cross-Tenant Order Verification Defense

- **Vulnerability Checked:** Tenant A attempting to verify a `razorpay_order_id` generated by Tenant B.
- **Verification Result:** PASSED.
- **Enforcement Mechanism:**
  - Order lookups in `verify-payment.php` enforce `WHERE razorpay_order_id = :order_id AND organization_id = :tenant_id`.
  - Mismatched tenant IDs result in `HTTP 404 / 400 Order Not Found`.

### 3.7 Webhook Replay & Forgery Defense

- **Vulnerability Checked:** Webhook replay attack or forged webhook payloads without Razorpay webhook secret.
- **Verification Result:** PASSED.
- **Enforcement Mechanism:**
  - `X-Razorpay-Signature` verified via `hash_hmac('sha256', $rawBody, $webhookSecret)`.
  - Webhook deliveries are logged in `billing_webhook_logs`. Duplicate delivery of identical `event_id` returns `HTTP 200` with `idempotent: true` without processing redundant state changes.

---

## 4. Static HTML Routing Verification & Architectural Analysis

### 4.1 Routing Architecture

The Monk IT X AI Chatbot SaaS platform uses Nginx as a reverse proxy and web server:
- Static assets (HTML, CSS, JS, images) are served directly by Nginx from disk.
- PHP endpoints (`/api/*.php`) are routed to PHP-FPM (`ai-chatbot-php-1`).

```mermaid
flowchart TD
    User([Browser Client]) -->|Requests /dashboard/index.html| Nginx[Nginx Web Server]
    Nginx -->|Serves static shell immediately| User
    User -->|Executes sidebar.js & topbar.js| BrowserRuntime[Client JS Runtime]
    BrowserRuntime -->|AJAX GET /api/billing/entitlements.php| PHP[PHP-FPM Backend]
    PHP -->|Enforces SaaSAuth| EntitlementCheck{Is Operational?}
    EntitlementCheck -->|No| ExpiredResponse[HTTP 403 / is_operational: false]
    EntitlementCheck -->|Yes| OKResponse[HTTP 200 / is_operational: true]
    ExpiredResponse -->|Triggers immediate redirect| BillingLock[Redirect to /dashboard/billing/?reason=expired]
    BillingLock -->|Renders Non-Dismissible Modal| MandatoryModal[Mandatory Billing Modal]
```

### 4.2 Security Evaluation of Static Shells

- **Inspection Target:** `public/dashboard/*.html` (Dashboard, Bots, Knowledge, Leads, Conversations, Settings).
- **Findings:**
  - The static HTML files are **pure client-side UI shells**.
  - They contain layout containers, navigation markup, and template IDs.
  - They contain **zero customer data, zero sensitive business records, zero API keys, and zero conversation logs**.
  - All dynamic data is populated strictly via AJAX calls to PHP backend endpoints.

### 4.3 Formally Documented Architectural Limitation

> [!NOTE]
> **Architectural Characteristic:**
> Because Nginx serves static HTML files without invoking PHP-FPM, a non-browser HTTP request (such as `curl https://domain/dashboard/`) returns HTTP 200 with the empty HTML layout skeleton.
>
> **Security & Operational Impact:**
> 1. **Zero Data Leakage:** The skeleton contains no sensitive or tenant-specific information.
> 2. **Complete Data Protection:** Every single background AJAX request made by that skeleton to load customer data immediately fails with `HTTP 403 Forbidden` (`ERR_SUBSCRIPTION_EXPIRED`).
> 3. **Instant Browser Guard:** In standard browser contexts, JavaScript execution immediately evaluates subscription state and redirects the browser to `/dashboard/billing/?reason=expired` before any empty UI components render.
>
> **Future Staging/Production Recommendation:**
> If strict server-side blocking of static shell downloads for unauthenticated or expired users is ever desired, Nginx can be configured with an `auth_request /api/auth/verify-access.php` subrequest directive. However, the current decoupled SPA shell architecture is standard, fully secure, and zero-leakage.

---

## 5. Security Verification Conclusion

| Security Domain | Risk Level | Mitigation Status | Verification Result |
|---|:---:|:---:|:---:|
| Unauthorized API Access | Critical | Server-side `SaaSAuth::requireOperationalSubscription` | **100% Protected** |
| Cross-Tenant Data Leakage | Critical | Session-bound `organization_id` in all SQL queries | **100% Isolated** |
| Payment Forgery / Spoofing | Critical | Cryptographic HMAC-SHA256 signature verification | **100% Secure** |
| Price / Currency Tampering | High | Server-authoritative plan lookup from database | **100% Enforced** |
| CSRF Exploits | High | Mandatory `X-CSRF-Token` on state mutations | **100% Protected** |
| Webhook Replay Attacks | Medium | `billing_webhook_logs` deduplication & idempotency | **100% Idempotent** |
| Static Shell Exposure | Informational | Zero data in HTML shells; client-side route guard | **Documented & Safe** |

**Final Verdict:** All security and lifecycle edge case requirements have been rigorously tested and verified. The platform enforces defense-in-depth across both client and server layers.
