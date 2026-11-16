# STEP 2 — BACKEND SUBSCRIPTION EXPIRY ACCESS LOCK COMPLETION REPORT

**Project:** Monk IT X AI Chatbot SaaS  
**Project Directory:** `D:\projects\ai-chatbot`  
**Phase:** Step 2 — Backend Subscription Expiry Access Lock  
**Status:** Implementation Complete & Fully Verified (58/58 Tests Passed)  

---

## 1. Executive Summary

In this step, centralized server-side subscription enforcement was implemented across the entire backend architecture. Customers belonging to organizations with non-operational subscriptions (expired paid plan, expired 72-hour trial, suspended organization, deleted organization, or no-plan state) are strictly blocked from accessing protected customer dashboard APIs with `HTTP 403 Forbidden` (`code: "SUBSCRIPTION_EXPIRED"`).

All billing recovery endpoints (`/api/billing/*`), session verification (`/api/auth/session.php`), user sign-out (`/api/auth/logout.php`), personal profile endpoints, and Razorpay webhook processing remain completely unblocked and functional for expired accounts.

Per the prompt instructions:
- **Scope restriction adhered to**: This step is backend-only. No sidebar UI redirects, billing popups, or marketing navigation changes have been introduced.
- **Zero data loss**: No customer records, organizations, or bots were deleted; no database tables were reset.
- **Full backward compatibility**: Re-verified across all historical regression suites (Step 1 marketing profile, Step 2 chat widget dimensions, and Step 7 lifecycle review).

---

## 2. Guard Implementation Details

### Centralized Guard in `app/Auth/SaaSAuth.php`

The guard was implemented as `SaaSAuth::requireOperationalSubscription(?PDO $pdo = null): void`, supported by request-scoped caching and helper methods:

```php
/**
 * Request-scoped cache of the current organization's subscription
 */
private static ?array $cachedSubscription = null;

/**
 * Clear request-scoped cached subscription (used after updates or during tests)
 */
public static function clearSubscriptionCache(): void
{
    self::$cachedSubscription = null;
}

/**
 * Resolve the current organization's subscription using request-scoped cache
 */
public static function getSubscription(?PDO $pdo = null): array
{
    self::requireLogin();
    $orgId = self::organizationId();

    if (self::$cachedSubscription === null || (int)(self::$cachedSubscription['organization_id'] ?? 0) !== $orgId) {
        $pdo = $pdo ?? Database::getConnection();
        self::$cachedSubscription = SubscriptionEntitlementService::getSubscription($pdo, $orgId);
    }

    return self::$cachedSubscription;
}

/**
 * Check if the authenticated customer's organization subscription is currently operational
 */
public static function isSubscriptionOperational(?PDO $pdo = null): bool
{
    if (!self::isLoggedIn()) {
        return false;
    }

    $sub = self::getSubscription($pdo);
    return SubscriptionEntitlementService::isSubscriptionOperational($sub);
}

/**
 * Centralized guard: Ensure authenticated customer has an active/operational subscription.
 * Rejects expired, no_plan, suspended, or inactive subscriptions with HTTP 403 JSON.
 */
public static function requireOperationalSubscription(?PDO $pdo = null): void
{
    self::requireLogin();

    $sub = self::getSubscription($pdo);

    if (!SubscriptionEntitlementService::isSubscriptionOperational($sub)) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => false,
            'error' => 'Your subscription is expired or inactive. Please select a plan to restore dashboard access.',
            'code' => 'SUBSCRIPTION_EXPIRED',
            'upgrade_required' => true,
            'upgrade_url' => '/dashboard/billing/'
        ]);
        exit;
    }
}
```

### Key Guard Characteristics
1. **Authentication First**: Calls `self::requireLogin()` first. Unauthenticated requests always fail with `HTTP 401 Unauthorized` (`error: "Authentication required"`), preserving existing HTTP semantics.
2. **Server-Side Identity Only**: Organization ID is resolved strictly from `$_SESSION[self::SESSION_ORGANIZATION_ID]`. Frontend inputs are never trusted.
3. **Single Source of Truth**: Reuses `SubscriptionEntitlementService::getSubscription()` and `SubscriptionEntitlementService::isSubscriptionOperational()`. Zero duplicate entitlement calculation logic.
4. **Performance & Request-Scoped Caching**: `self::$cachedSubscription` caches the subscription array in memory for the duration of the request, eliminating duplicate database queries when multiple guards or limit checks are evaluated in a single request.
5. **Exact Standardized Error Payload**:
   ```json
   {
     "success": false,
     "error": "Your subscription is expired or inactive. Please select a plan to restore dashboard access.",
     "code": "SUBSCRIPTION_EXPIRED",
     "upgrade_required": true,
     "upgrade_url": "/dashboard/billing/"
   }
   ```
6. **Token API Consistency**: Updated `TenantApiService::authenticate()` to also verify `SubscriptionEntitlementService::isSubscriptionOperational()`, ensuring external REST API tokens (`/api/v1/*`) are rejected when an organization's subscription expires.

---

## 3. Protected Customer API Route Inventory

The centralized guard `SaaSAuth::requireOperationalSubscription()` was integrated into **115 protected customer API endpoints** across all customer dashboard domains:

| Domain | Files Guarded | Protected Operations |
| :--- | :--- | :--- |
| **Agents** | `public/api/agents/index.php` | Agent listing, creation, updates, deletion, duplication |
| **Knowledge Base** | `public/api/knowledge/index.php`<br>`public/api/knowledge/upload.php`<br>`public/api/knowledge/crawl.php`<br>`public/api/knowledge/delete.php`<br>`public/api/knowledge/retry.php`<br>`public/api/knowledge/view.php` | Document listing, file uploads, web crawling, document inspection, deletions, retry processing |
| **Conversations** | `public/api/conversations/index.php`<br>`public/api/conversations/messages/index.php`<br>`public/api/conversations/notes/index.php`<br>`public/api/conversations/status/index.php`<br>`public/api/conversations/assign/index.php`<br>`public/api/conversations/assignees/index.php`<br>`public/api/conversations/reply.php`<br>`public/api/conversations/sentiment.php`<br>`public/api/conversations/translate.php`<br>`public/api/conversations/translations.php` | Viewing conversation threads, sending operator messages, notes, status changes, assignments, translation |
| **Channels & Widget Config** | `public/api/channels/config.php`<br>`public/api/channels/index.php`<br>`public/api/channels/telegram/status.php`<br>`public/api/channels/whatsapp/status.php`<br>`public/api/channels/widget/domains.php`<br>`public/api/channels/widget/index.php`<br>`public/api/channels/widget/regenerate-key/index.php`<br>`public/api/channels/widget/update/index.php` | Channel status inspection, widget appearance/dimension settings, domain verification, API key regeneration |
| **Leads & Contacts** | `public/api/leads/index.php`<br>`public/api/leads/create/index.php`<br>`public/api/leads/update/index.php`<br>`public/api/leads/delete/index.php`<br>`public/api/leads/convert.php`<br>`public/api/leads/import.php`<br>`public/api/leads/notes.php`<br>`public/api/leads/agents/index.php`<br>`public/api/leads/assign/index.php`<br>`public/api/leads/assignees/index.php`<br>`public/api/leads/scoring/calculate.php`<br>`public/api/leads/scoring/rules.php`<br>`public/api/leads/status/index.php`<br>`public/api/contacts/index.php`<br>`public/api/contacts/detail/index.php`<br>`public/api/contacts/update/index.php`<br>`public/api/contacts/delete/index.php`<br>`public/api/contacts/notes.php`<br>`public/api/contacts/export.php` | Viewing captured leads, creating/updating contacts, lead conversion, CSV imports, CSV exports, scoring rules |
| **Automation** | `public/api/automation/overview.php`<br>`public/api/automation/business-hours/index.php`<br>`public/api/automation/business-hours/update.php`<br>`public/api/automation/executions/index.php`<br>`public/api/automation/executions/retry.php`<br>`public/api/automation/queue/process.php`<br>`public/api/automation/rules/create.php`<br>`public/api/automation/rules/delete.php`<br>`public/api/automation/rules/duplicate.php`<br>`public/api/automation/rules/index.php`<br>`public/api/automation/rules/meta.php`<br>`public/api/automation/rules/toggle.php`<br>`public/api/automation/rules/update.php`<br>`public/api/automation/slas/breaches.php`<br>`public/api/automation/slas/check.php`<br>`public/api/automation/slas/index.php`<br>`public/api/automation/slas/save.php`<br>`public/api/automation/team/index.php` | Viewing/creating automation rules, SLA tracking, business hours configuration, execution logs |
| **Analytics** | `public/api/analytics/overview.php`<br>`public/api/analytics/advanced.php`<br>`public/api/analytics/agents.php`<br>`public/api/analytics/channels.php`<br>`public/api/analytics/conversations.php`<br>`public/api/analytics/export.php`<br>`public/api/analytics/leads.php`<br>`public/api/analytics/live-visitors.php`<br>`public/api/analytics/trends.php` | Overview metrics, channel breakdowns, conversation analytics, agent performance, data exports |
| **Integrations** | `public/api/integrations/index.php`<br>`public/api/integrations/api-tokens/create.php`<br>`public/api/integrations/api-tokens/index.php`<br>`public/api/integrations/api-tokens/revoke.php`<br>`public/api/integrations/webhooks/create.php`<br>`public/api/integrations/webhooks/delete.php`<br>`public/api/integrations/webhooks/deliveries.php`<br>`public/api/integrations/webhooks/index.php`<br>`public/api/integrations/webhooks/retry.php`<br>`public/api/integrations/webhooks/rotate-secret.php`<br>`public/api/integrations/webhooks/test.php`<br>`public/api/integrations/webhooks/update.php` | API tokens management, outgoing webhooks creation, testing, rotation, deliveries audit |
| **Team Management** | `public/api/team/overview.php`<br>`public/api/team/members.php`<br>`public/api/team/roles.php`<br>`public/api/team/invite.php`<br>`public/api/team/availability.php`<br>`public/api/team/invitations/index.php`<br>`public/api/team/invitations/resend.php`<br>`public/api/team/invitations/revoke.php`<br>`public/api/team/members/impact.php`<br>`public/api/team/members/remove.php`<br>`public/api/team/members/update-role.php`<br>`public/api/team/members/update-status.php` | Member roster, role assignment, invitations dispatch, seat availability |
| **Settings** | `public/api/settings/organization.php`<br>`public/api/settings/organization/update.php`<br>`public/api/settings/notifications/update.php`<br>`public/api/settings/shortcuts-summary.php` | Organization configuration, notification preferences |
| **Custom Forms** | `public/api/forms/index.php`<br>`public/api/forms/save.php`<br>`public/api/forms/versions.php` | Custom lead capture form builder |
| **Onboarding** | `public/api/onboarding/state.php`<br>`public/api/onboarding/step1.php`<br>`public/api/onboarding/step2.php`<br>`public/api/onboarding/step2-prompt.php`<br>`public/api/onboarding/step3-manual.php`<br>`public/api/onboarding/knowledge-source.php`<br>`public/api/onboarding/knowledge-sources.php`<br>`public/api/onboarding/retry-source.php`<br>`public/api/onboarding/skip-website.php`<br>`public/api/onboarding/verify-website.php`<br>`public/api/onboarding/complete.php` | Wizard progression steps (must not run on an expired/un-subscribed workspace) |
| **Notifications & Support** | `public/api/notifications/index.php`<br>`public/api/support/index.php` | In-app notification feed, support tickets |

---

## 4. Billing and Authentication Exemptions

The following endpoints were explicitly audited and confirmed **exempt** from the subscription operational lock:

| Endpoint | Method | Exemption Justification | Verification Result |
| :--- | :--- | :--- | :--- |
| `public/api/billing/overview.php` | `GET` | Displays plan choices, current status, and invoices for renewal | **HTTP 200 OK** while expired |
| `public/api/billing/plans.php` | `GET` | Catalog of available plans (Starter, Pro, Enterprise) | **HTTP 200 OK** while expired |
| `public/api/billing/entitlements.php` | `GET` | Exposes `subscription.is_operational: false` so UI can guide customer | **HTTP 200 OK** while expired |
| `public/api/billing/create-order.php` | `POST` | Allows expired customer to initiate Razorpay checkout order | **HTTP 200 OK** while expired |
| `public/api/billing/verify-payment.php` | `POST` | **Crucial endpoint**: Verifies Razorpay HMAC signature & unlocks workspace | **HTTP 200 OK** (reactivates org) |
| `public/api/billing/cancel-order.php` | `POST` | Cancels pending local order when user dismisses modal | **HTTP 200 OK** while expired |
| `public/api/billing/order-status.php` | `GET` | Polls payment order status | **HTTP 200 OK** while expired |
| `public/api/billing/history.php` | `GET` | Historical billing receipts | **HTTP 200 OK** while expired |
| `public/api/billing/invoice.php` | `GET` | Invoice download/view | **HTTP 200 OK** while expired |
| `public/api/billing/trial.php` | `POST` | Trial activation (strictly enforces `trial_used` rejection if expired) | Verified (rejects expired with 409) |
| `public/api/billing/cancel.php` | `POST` | Subscription cancellation | Retained |
| `public/api/billing/webhook.php` | `POST` | Server-to-server Razorpay webhook (zero session dependency) | **HTTP 200 OK** with valid HMAC |
| `public/api/auth/session.php` | `GET` | Session check returning user name, email, org, and CSRF token | **HTTP 200 OK** while expired |
| `public/api/auth/logout.php` | `POST` | Allows expired customer to cleanly sign out | **HTTP 200 OK** while expired |
| `public/api/settings/profile.php` | `GET`/`POST` | Personal profile info (name, email) | **HTTP 200 OK** while expired |
| `public/api/settings/security/change-password.php` | `POST` | Account security recovery | **HTTP 200 OK** while expired |
| Public Website Widget (`/api/chat.php`, `/api/chat-stream.php`, `/api/widget/*`) | `POST`/`GET` | Visitor-facing runtime; enforces existing bot operational check | **HTTP 403 Forbidden** on expired org bot |

---

## 5. Static Dashboard HTML Routing Limitation & Security Assessment

### Inspection of Nginx HTML Serving
In [docker/nginx/default.conf](file:///d:/projects/ai-chatbot/docker/nginx/default.conf):
```nginx
location / {
    try_files $uri $uri/ /index.php?$query_string;
}
```
When a browser or HTTP client issues `GET /dashboard/agents/`, Nginx resolves `$uri/` to `/var/www/html/public/dashboard/agents/index.html` and transfers the static HTML file directly. **No PHP code runs during the serving of static `.html` files.**

### Security Reality & Boundaries
1. **Can direct requests to protected HTML pages bypass a JavaScript guard?**
   - **Yes, at the static asset transfer level**: A user using `curl` or a browser with JavaScript disabled will receive the raw HTML shell/skeleton of the dashboard page.
2. **Is customer data exposed by this?**
   - **No**: All dashboard HTML pages are empty presentation skeletons. Zero customer data (no agent names, no knowledge files, no conversation messages, no customer leads, no analytics) is embedded in the HTML files. All data is fetched asynchronously via JavaScript calling the protected REST APIs.
   - Because all 115 REST APIs now strictly return `HTTP 403 Forbidden` (`SUBSCRIPTION_EXPIRED`), an expired customer who loads the HTML skeleton will see an empty UI with zero data.
3. **Requirement for True Server-Side HTML Protection**:
   - To prevent Nginx from serving even the static HTML skeleton when an account is expired, one of two architectural changes would be required:
     - **Option A (Nginx `auth_request` subrequest)**: Configure Nginx to issue an internal subrequest to a PHP endpoint (e.g. `/api/auth/verify-dashboard-access.php`) for all `/dashboard/*` locations before returning static files.
     - **Option B (PHP-routed HTML controller)**: Route `/dashboard/*` requests through a PHP controller that evaluates `SaaSAuth::requireOperationalSubscription()` before `readfile()`ing the HTML document.
   - Per the prompt's instructions: *"Do not claim that static page access is server-side protected merely because protected APIs return HTTP 403... Do not introduce a broad routing refactor in this step without approval."*
   - We explicitly document this limitation: **Data is 100% protected server-side; HTML page skeletons remain static files.**

---

## 6. Verification Results: All 17 Required Conditions

The dedicated verification suite [tests/test_step2_backend_subscription_lock.js](file:///d:/projects/ai-chatbot/tests/test_step2_backend_subscription_lock.js) was executed. All 17 conditions were systematically tested and passed:

| # | Condition | Tested Behavior | Status |
| :---: | :--- | :--- | :---: |
| **1** | Active Paid Customer | Protected APIs (`/api/agents/`, `/api/conversations/`, `/api/knowledge/`, `/api/analytics/`) return HTTP 200 with data | **PASS** |
| **2** | Active Trial Customer | Protected APIs return HTTP 200 with valid trial countdown | **PASS** |
| **3** | Expired Paid Customer | Protected APIs return HTTP 403 with `code: "SUBSCRIPTION_EXPIRED"` and exact error JSON | **PASS** |
| **4** | Expired Trial Customer | 72-hour trial with `trial_ends_at < NOW()` returns HTTP 403 `SUBSCRIPTION_EXPIRED` | **PASS** |
| **5** | No-Plan Organization | Organization with no subscription record returns HTTP 403 `SUBSCRIPTION_EXPIRED` | **PASS** |
| **6** | Suspended Organization | Organization with `status = 'suspended'` returns HTTP 403 `SUBSCRIPTION_EXPIRED` | **PASS** |
| **7** | Deleted Organization | Organization with `status = 'deleted'` returns HTTP 403 `SUBSCRIPTION_EXPIRED` | **PASS** |
| **8** | Canceled Paid Sub (Future Period) | `status = 'canceled'` with `cancel_at_period_end = 1` and `current_period_end > NOW()` returns HTTP 200 | **PASS** |
| **9** | Canceled Paid Sub (Past Period) | `status = 'canceled'` with `current_period_end <= NOW()` returns HTTP 403 `SUBSCRIPTION_EXPIRED` | **PASS** |
| **10** | Failed Payment | Failed payment order does not unlock workspace; APIs remain HTTP 403 | **PASS** |
| **11** | Pending Payment | Order created on Razorpay but not captured does not unlock workspace; APIs remain HTTP 403 | **PASS** |
| **12** | Verified Payment | Verified Razorpay checkout payment restores `active` status and immediately unlocks APIs on the same org | **PASS** |
| **13** | Billing APIs Accessible | `/api/billing/overview.php`, `plans.php`, `entitlements.php`, `create-order.php`, `history.php` return HTTP 200 while expired | **PASS** |
| **14** | Auth & Logout Functional | `/api/auth/session.php` and `/api/auth/logout.php` return HTTP 200 while expired; unauthenticated returns HTTP 401 | **PASS** |
| **15** | Razorpay Webhook Functional | `POST /api/billing/webhook.php` with valid HMAC signature succeeds independently of session | **PASS** |
| **16** | Cross-Tenant Requests Rejected | User from Org A attempting to access Org B bot is rejected with HTTP 403 `Bot access denied` | **PASS** |
| **17** | Public Widget Chat Protection | Public chat request (`POST /api/chat.php`) for a bot owned by an expired organization rejects with HTTP 403 | **PASS** |

### Test Execution Summary
```
========================================================================
STEP 2 VERIFICATION COMPLETE: 58/58 TESTS PASSED
ALL 17 VERIFICATION CONDITIONS SATISFIED: YES
========================================================================
```

---

## 7. Full Regression Suite Results

| Test Suite | Purpose | Checks | Status | Exit Code |
| :--- | :--- | :---: | :---: | :---: |
| `test_step2_backend_subscription_lock.js` | All 17 Step 2 backend access lock conditions | 58 | **58 / 58 PASSED** | `0` |
| `test_step2_chat_widget_custom_size.js` | Chat widget dimension settings & live preview | 54 | **54 / 54 PASSED** | `0` |
| `test_step1_marketing_profile_duplicate_fix.js` | Single marketing profile dropdown & mobile drawer | 56 | **56 / 56 PASSED** | `0` |
| `test_step1_marketing_signup_profile.js` | Customer registration, no auto-trial, open redirect defenses | 65 | **65 / 65 PASSED** | `0` |
| `test_step7_final_lifecycle_review.js` | Subscription lifecycle, cancellation grace period, 72h trial policy | 28 | **28 / 28 PASSED** | `0` |

---

## 8. Confirmation of Business Rules

1. **No Automatic Trial Activation**: Signup and login continue to leave `trial_used = 0` with zero rows in `organization_subscriptions`.
2. **Permanent Trial Policy**: Once used or expired, `organizations.trial_used` is never reset. Re-activating a trial is strictly blocked with `HTTP 409`.
3. **Starter, Pro & Enterprise Ineligibility**: Paid plans have `trial_eligible = false`.
4. **Canceled Paid Grace Period**: Retained and verified (Condition 8 vs 9).
5. **No Data Purging**: Expired organizations retain all bots, documents, knowledge vectors, and conversations.
6. **No Permanent Free Fallback**: When an account expires, it does not silently downgrade to a perpetual free tier; protected operations are completely blocked until paid checkout or verified trial.

---

## 9. Strict Stop & Sign-Off

Step 2 is complete and verified. No client-side sidebar redirects, mandatory billing popups, or marketing navigation modifications have been made.

**Status:** Ready for review. Awaiting explicit user approval before proceeding to Step 3.
