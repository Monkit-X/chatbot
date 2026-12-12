# Stage 2 — Instagram Direct Integration Report

**Project:** Monk IT X AI Chatbot SaaS  
**Repository:** `D:\projects\ai-chatbot`  
**Stage:** Stage 2 — Instagram Direct Integration (Stage 3+ strictly deferred)  
**Date:** 2026-12-11  

---

## 1. Executive Summary & Overall Readiness

Stage 2 implements end-to-end **Instagram Direct** support reusing the Stage 1 multi-channel architecture (`ChannelRegistry`, `ChannelIntegrationService`, `ChannelWebhookEventService`, `ChannelQueueService`, `OAuthStateService`, `CryptoService`, `ChannelPipelineService`, and `scripts/channel_worker.php`).

- **Live Meta OAuth & Live Meta Graph API Roundtrip:** **BLOCKED** in local environment because `META_APP_ID` and `META_APP_SECRET` are unset in `.env`.
- **Stage 2 Backend, Security, Queue/Worker, Entitlements, Handover, 24h Window & Error Handling:** **28 PASS, 0 FAIL, 1 BLOCKED** in `tests/test_stage2_instagram_direct.php` (using `MetaOAuthService::setHttpTransport(...)` mock seam for Meta Graph HTTP calls).
- **Stage 1 Multi-Channel Foundation & Live Runtime Regression:** **45/45 PASS** (`tests/test_stage1_multichannel_foundation.php`), **24/24 PASS** (`tests/test_stage1_runtime_acceptance.php`), and **20/20 PASS** (`tests/test_omnichannel_suite.js` via isolated temporary QA tenant).
- **Strict Scope Compliance:** Facebook Messenger (`messenger`), Slack Workspace App (`slack`), and Email AI Assistant (`email`) remain disabled with `status = 'coming_soon'` and `is_supported = false`. Physical `admin/` and `/admcp` routing remain untouched.

---

## 2. Implemented Architecture & Data Flow

Instagram Direct reuses the exact Stage 1 asynchronous pipeline without forking workers or duplicating AI/RAG logic:

```text
Meta Instagram Webhook POST (X-Hub-Signature-256)
  │
  ▼  public/api/channels/instagram/webhook.php
InstagramAdapter::verifyWebhookSignature()   [fail-closed 401/403 constant-time HMAC-SHA256]
  │
  ├─► is_echo / is_self / sender == IG ID ──► ACK 200 (echo_ignored)
  ├─► Unsupported attachment / empty text ──► ACK 200 (unsupported_ignored)
  ▼
ChannelWebhookEventService::registerInboundEvent()  [tenant-scoped mid dedup -> duplicate_ignored]
  │
  ▼
ChannelQueueService::enqueue()  [Redis primary + MySQL channel_jobs fallback -> fast 200 queued ACK]
  │
  ▼  scripts/channel_worker.php (shared multi-channel worker)
ChannelPipelineService::processInboundJob()
  ├─► Resolve bot, contact, conversation + set window_expires_at = inbound_ts + 86400s
  ├─► Enforce plan external-channel entitlement (SubscriptionEntitlementService)
  ├─► Persist user message (provider_message_id = mid)
  ├─► If conversation.status === 'human': suppress AI reply cleanly
  ├─► If status === 'ai': run shared AI/RAG pipeline
  └─► InstagramAdapter::sendMessage() -> Meta Graph v21.0
        ├─► Expired window_expires_at -> fail closed (META_24H_WINDOW_EXPIRED, non-retryable)
        ├─► Error code 190 / 401 -> mark health_status='token_expired' (reconnect required, non-retryable)
        └─► HTTP 429 / 5xx -> enqueue idempotent `outbound_delivery` retry (out_retry:{msgId})
```

### Unified Facebook Login OAuth Flow
1. **`public/api/channels/oauth/start.php`**: Enforces `requireLogin()`, `requireOperationalSubscription()`, `requirePermission('channels.manage')`, CSRF (on `POST`), `requireBotAccess($botId)`, `SubscriptionEntitlementService::enforceExternalChannelLimit()`, checks `MetaOAuthService::isConfigured()` (`503 META_APP_NOT_CONFIGURED` if missing), issues single-use tenant-bound `OAuthStateService` state (`10m` TTL, SHA-256 hashed at rest), and returns Meta Graph `v21.0` OAuth dialog URL (`auth_url`).
2. **`public/api/channels/oauth/callback.php`**: Enforces session auth & permission, handles `error=user_denied` cleanly, consumes single-use tenant-bound state via `OAuthStateService::consumeState()`, exchanges `code` -> short-lived token -> long-lived User Access Token (`fb_exchange_token`), verifies granted scopes via `/me/permissions`, discovers managed Facebook Pages + `instagram_business_account`.
   - Single linked IG Business account: subscribes the Page to `messages` webhooks via `MetaOAuthService::subscribePageApp()` and saves encrypted credentials (`page_access_token`, `user_access_token`, `verify_token`, `app_secret`) via `ChannelIntegrationService::saveIntegration()`.
   - Multiple linked IG Business accounts: stores encrypted pending selection payload (`CryptoService::encryptForStorage`) in `$_SESSION['ig_pending_oauth_accounts']` (10-minute TTL) and redirects to `/dashboard/channels/?ig_select=1`.
3. **`public/api/channels/oauth/select-account.php`**: Authenticated `GET` lists masked candidate IG accounts; CSRF-protected `POST` verifies ownership & entitlements, subscribes Page webhook, persists chosen IG account, and clears pending session payload.
4. **`public/api/channels/instagram/status.php`**: Returns masked connection state, `@handle`, Page info, health status (`healthy` / `token_expired` / `error`), `reconnect_required`, and webhook URL; supports `check_health`, `switch_bot`, and CSRF-protected `DELETE` disconnect (calls `MetaOAuthService::unsubscribePageApp()` when live token present).

> **Token Lifecycle Note:** Long-lived Page Access Tokens derived from long-lived Facebook User Tokens via Unified Facebook Login do not expire on a timer (`token_expires_at = NULL`, and Meta does not offer a timer refresh endpoint for derived Page Tokens). Revocation or password change returns Graph API error code `190`, which automatically flags `health_status = 'token_expired'` and surfaces a **Reconnect Instagram** flow in the dashboard.

---

## 3. Files Created & Modified (Stage 2 Scope)

### Created Files
- `database/migrations/050_stage2_instagram_and_entitlements.sql` — Additive idempotent schema updates for `plans` external-channel entitlements (`max_external_channels`, `allowed_channels`) and lookup indexes.
- `app/Services/Channels/MetaOAuthService.php` — Unified Facebook Login OAuth & Graph `v21.0` API helper with `REQUIRED_INSTAGRAM_SCOPES`, token exchange, permission audit, IG Business Page discovery, Page webhook subscription/unsubscription, health checks, and test `$httpTransport` seam.
- `app/Services/Channels/Adapters/InstagramAdapter.php` — `ChannelAdapterInterface` implementation for Instagram Direct (`X-Hub-Signature-256`, `is_echo`/`is_self` guard, v1 text parsing, 24h messaging window enforcement, Meta permanent vs transient error classification).
- `public/api/channels/oauth/start.php` — Authenticated Instagram OAuth initiator.
- `public/api/channels/oauth/callback.php` — Authenticated Unified Facebook Login callback handler.
- `public/api/channels/oauth/select-account.php` — Multi-account IG Business picker API.
- `public/api/channels/instagram/webhook.php` — Meta `GET` Hub verification and fail-closed HMAC-SHA256 `POST` async enqueue endpoint.
- `public/api/channels/instagram/status.php` — Masked status, health check, bot switch, and disconnect endpoint.
- `tests/test_stage2_instagram_direct.php` — End-to-end Stage 2 verification suite (29 checks).

### Modified Files (Stage 2)
- `app/Services/SubscriptionEntitlementService.php` — Added `external_channels` / `instagram_direct` feature flags, `getExternalChannelEntitlement()`, and `enforceExternalChannelLimit()` (Free: `0`, Starter: `1`, Pro: `-1`, Enterprise: custom `allowed_channels`).
- `app/Services/Channels/ChannelRegistry.php` — Activated `'instagram'` in `activeChannelTypes()` and `getAdapter()`.
- `app/Services/Channels/ChannelIntegrationService.php` — Added `page_access_token` and `user_access_token` to `SECRET_CREDENTIAL_FIELDS` and masked credential inspection.
- `app/Services/Channels/ChannelPipelineService.php` — Enforces external-channel entitlement, computes `conversations.window_expires_at` (`inbound_ts + 86400s`) for Instagram, marks `token_expired` on Meta error `190`, and dispatches retryable failures via idempotent `outbound_delivery` jobs (`out_retry:{msgId}`).
- `app/Services/AutomationEngine.php` — Included `c.window_expires_at` in outbound reply conversation query so automation replies respect Instagram's 24h window.
- `public/api/conversations/reply.php` — Included `c.window_expires_at` in outbound reply conversation query so dashboard agent replies respect Instagram's 24h window.
- `public/api/conversations/index.php` — Added `WHEN c.channel = 'instagram' THEN 'Instagram'` and `c.window_expires_at` in SELECT and `GROUP BY`.
- `public/api/channels/index.php` — Enabled live Instagram channel card metadata and added plan `entitlement` payload while keeping Messenger, Slack, and Email as `coming_soon`.
- `public/api/channels/config.php` — Enforced `enforceExternalChannelLimit()` on channel creation; blocked manual token injection on `instagram` (`422`), permitting only bot reassignment for an already-OAuthed Instagram integration.
- `public/dashboard/channels/index.html` — Replaced Instagram "Coming Soon" modal placeholder with `#instagramFields` OAuth status, bot selector, health check, multi-account selection modal/list, webhook URL display, and reconnect/disconnect controls; Messenger/Slack/Email cards kept unchanged.
- `public/dashboard/channels/js/channels.js` — Wired Instagram card status, OAuth launch, `?ig_connected` / `?ig_error` / `?ig_select=1` callback state handling, health check, bot switching, disconnect, and plan entitlement warnings.
- `tests/test_stage1_multichannel_foundation.php` — Updated Test 40 to assert `whatsapp` & `instagram` supported while `messenger` & `slack` remain `coming_soon`, and Test 44 to verify Stage 3+ `slack` rejection (`422`) in `config.php`.

*(Preserved unrelated/Stage-1 uncommitted files: `app/Services/AdminLifecycleService.php`, `ContactService.php`, `TelegramService.php`, `WhatsAppService.php`, `public/api/channels/whatsapp/webhook.php`, `public/api/channels/telegram/webhook.php`, `public/api/health.php`, `database/migrations/049_multichannel_foundation.sql`, `scripts/channel_worker.php`, `tests/run_omnichannel_legacy_suite.php`, `tests/test_stage1_runtime_acceptance.php`, `tests/test_omnichannel_suite.js`, `docs/MULTI_CHANNEL_INTEGRATIONS_AUDIT.md`, `docs/STAGE_1_MULTICHANNEL_FOUNDATION_REPORT.md`.)*

---

## 4. Database Migration `050` Details

File: `database/migrations/050_stage2_instagram_and_entitlements.sql`

- **Additive `plans` columns:** `max_external_channels INT NOT NULL DEFAULT 0` and `allowed_channels JSON NULL DEFAULT NULL`, guarded via `information_schema.COLUMNS` prepared statement.
- **Seeded defaults (applied when column is freshly added):**
  - `free`: `max_external_channels = 0` (Website only)
  - `starter`: `max_external_channels = 1`
  - `pro` / `growth`: `max_external_channels = -1` (unlimited)
  - `enterprise`: `max_external_channels = -1` (supports custom JSON allowlist in `plans.allowed_channels`)
- **Indexes:**
  - `idx_conv_window_exp (channel, window_expires_at)` on `conversations`
  - `idx_cwe_ext_lookup (channel_type, provider_event_id(100))` on `channel_webhook_events`
- **Verified Live DB State & Idempotency:** Re-running all SQL statements succeeded cleanly; confirmed `PLAN_COLS=max_external_channels,allowed_channels`, `IDX_CONV_WIN=2`, `IDX_CWE_EXT=2`, `PENDING_JOBS=0`, `IG_INTEGRATIONS=0`.

---

## 5. Meta App Configuration & Environment Variables Required

### Environment Variable Names (Values Omitted)
- `META_APP_ID` *(currently `UNSET`)*
- `META_APP_SECRET` *(currently `UNSET`)*
- `META_OAUTH_REDIRECT_URI` *(optional override; currently `UNSET` — falls back cleanly to `{proto}://{host}/api/channels/oauth/callback.php`)*
- `META_WEBHOOK_VERIFY_TOKEN` *(optional override; currently `UNSET` — falls back cleanly to per-integration encrypted verify token when present)*

### Required Meta Developer Console Setup (Manual Steps Remaining)
1. **Create/Configure Meta App** in Meta for Developers and attach **Facebook Login for Business** + **Instagram** / **Webhooks** products.
2. **Configure Valid OAuth Redirect URI:** `https://<your-domain>/api/channels/oauth/callback.php` (must match `META_OAUTH_REDIRECT_URI` if set).
3. **Configure Instagram Webhook Callback:** `https://<your-domain>/api/channels/instagram/webhook.php`, verify token matching `META_WEBHOOK_VERIFY_TOKEN`, and subscribe to field **`messages`**.
4. **Permissions Requested & Required (`MetaOAuthService`):**
   - Required (`REQUIRED_INSTAGRAM_SCOPES`): `instagram_basic`, `instagram_manage_messages`, `pages_manage_metadata`, `pages_show_list`
   - Optional requested (`REQUESTED_INSTAGRAM_SCOPES`): adds `pages_read_engagement`
   - Obtain Meta App Review approval for non-test customer accounts in Live Mode.
5. **Populate `.env`** on the target host with `META_APP_ID`, `META_APP_SECRET`, `META_OAUTH_REDIRECT_URI`, and `META_WEBHOOK_VERIFY_TOKEN` (never commit `.env`), then ensure customer IG accounts are Professional (Business/Creator) accounts linked to a Facebook Page the user manages.

---

## 6. Verification & Executed Test Results

All checks below ran cleanly after final edits:

### A. Static Syntax Checks (`php -l` & `node --check`)
- **PHP (`docker exec ai-chatbot-php-1 php -l ...` across all 19 Stage 2 + modified + test PHP files):** `0` errors (`PHP_LINT_FAIL=0`).
- **JS (`node --check public/dashboard/channels/js/channels.js` & `tests/test_omnichannel_suite.js`):** exit `0` (`JS_CHECK1=0 JS_CHECK2=0`).

### B. Stage 2 Instagram Direct Suite (`docker exec ai-chatbot-php-1 php /var/www/html/tests/test_stage2_instagram_direct.php`)
- **Result:** `28 PASS, 0 FAIL, 1 BLOCKED` (`Stage2Exit=0`):
  - `[PASS]` 1. `oauth/start.php` fails closed (`503 META_APP_NOT_CONFIGURED`) when env secrets absent.
  - `[BLOCKED]` 2. Live Meta Facebook Login redirect & token exchange (`META_APP_ID / META_APP_SECRET` not configured in `.env`).
  - `[PASS]` 3–5. Negative auth & boundary tests: unauthenticated `401`, Stage 4 `slack` rejected `422`, cross-tenant bot rejected `403`.
  - `[PASS]` 6–8. `MetaOAuthService` Unified Login URL generation, mocked code->long-lived exchange + IG Business Page discovery, and declined scope detection.
  - `[PASS]` 9–11. Plan entitlements: Free (`403` blocked), Starter (1st allowed, 2nd blocked, reconnect same allowed), Enterprise custom `allowed_channels`.
  - `[PASS]` 12–15. Encrypted storage via `CryptoService`, overview keeps Messenger/Slack/Email `coming_soon`, `status.php` exposes `@handle` & masks tokens cleanly, un-OAuthed `config.php` `POST` rejected (`422`).
  - `[PASS]` 16–20. Webhook GET Hub verification (`200`/`403`), fail-closed HMAC (`401`/`403`), `is_echo` guard, unsupported media (`200 unsupported_ignored`), async queue + `mid` duplicate rejection (`duplicate_ignored`).
  - `[PASS]` 21–25. Shared worker KB RAG reply + 24h `window_expires_at`, Conversations API inbox filter & Org B tenant isolation (`0` rows), agent reply handover, AI suppressed during human takeover, Return to AI resumes replies.
  - `[PASS]` 26–28. Expired 24h window blocks outbound without retry (`META_24H`), Meta error `190` sets `token_expired` & `retryable=false`, HTTP `503` sets `retryable=true` & recovers via `outbound_delivery` worker job.
  - `[PASS]` 29. `DELETE /api/channels/instagram/status.php` disconnects & cleans up integration.

### C. Stage 1 & Legacy Omnichannel Regressions
- **Stage 1 Foundation Suite (`docker exec ai-chatbot-php-1 php /var/www/html/tests/test_stage1_multichannel_foundation.php`):** `45/45 PASSED` (`Stage1FoundationExit=0`).
- **Stage 1 Live Runtime Acceptance (`docker exec ai-chatbot-php-1 php /var/www/html/tests/test_stage1_runtime_acceptance.php`):** `24/24 PASSED` (`RuntimeRegressionExit=0`) covering Website Chat (`chat.php` + `chat-stream.php`), WhatsApp, Telegram, daemon worker heartbeat/crash lock recovery, live Redis port-6399 outage fallback, handover, and cross-tenant isolation.
- **Legacy Omnichannel Suite (`node tests/test_omnichannel_suite.js` against isolated temporary QA org):** `20/20 PASSED (100%)` (`LegacyOmnichannelExit=0`).

### Summary Matrix by Area

| Verification Area | Status | Notes |
| --- | --- | --- |
| PHP & JS Static Syntax | **PASS** | Modified Stage 2.1 PHP files (`php -l`) and `channels.js` (`node --check`) checked cleanly (`0` errors) |
| Migration `050` Schema & Idempotency | **PASS** | Verified on live MySQL; zero orphaned jobs or broken constraints |
| OAuth State, Encryption & Negative Security | **PASS** | Unauth/CSRF/cross-tenant/tampered-HMAC/replay all rejected |
| Meta OAuth Service Logic & Declined Scopes | **PASS** | Verified via `MetaOAuthService::setHttpTransport` mock transport |
| Live Meta OAuth Redirect & Graph API Calls | **BLOCKED** | Blocked pending `META_APP_ID` / `META_APP_SECRET` in `.env` |
| Webhook Challenge, HMAC, Echo & Media Guard | **PASS** | Executed against local nginx + PHP-FPM webhook endpoint |
| Worker RAG, Handover, 24h Window & Retries | **PASS** | Executed with shared worker + Ollama + Qdrant + Redis/MySQL |
| Plan Entitlements (Free / Starter / Pro / Ent.) | **PASS** | Enforced consistently on OAuth start/select, `config.php`, pipeline |
| Dashboard APIs (`index`, `status`, `conversations`) | **PASS** | Tested via authenticated HTTP sessions; Messenger/Slack/Email `coming_soon` |
| Website / WhatsApp / Telegram Regression | **PASS** | 45/45 foundation + 24/24 runtime + 20/20 legacy omnichannel |
| Live Browser DOM Check of Channels UI | **NOT LIVE-VERIFIED** | HTML/JS syntax & backing APIs verified; headless browser click-through with live Meta redirect pending Meta credentials |

---

## 7. Known Limitations (v1 Scope)
1. **Text Messages Only (v1):** Inbound Instagram media attachments, stickers, story replies/mentions without text, and reactions are safely acknowledged and marked `unsupported_ignored` rather than forwarded to vision/RAG.
2. **Outbound Text Replies & 24h Window:** Enforces Meta's standard 24-hour customer service window; human agent message tags / templates outside 24 hours are intentionally excluded from v1.
3. **Live Browser End-to-End OAuth Click-Through:** Cannot be executed until a Meta App ID/Secret and HTTPS callback URL (tunnel/staging) are configured.

---

## 8. Stage 2.1 — Meta Compatibility Audit & Live Verification (2026-12-11)

### 8.1 Graph API Version Audit & Selection
- **Previous Version:** `v21.0` (released October 2, 2024; **expires January 21, 2027**).
- **Selected Version:** **`v25.0`** (released **February 18, 2026**; official Meta deprecation/expiry date: **July 29, 2028**).
- **Why `v25.0`:** Upgrades off soon-expiring `v21.0` onto a mature version with a published 2028 expiry date rather than newly released `v27.0` (released Nov 4, 2026, expiry TBD). Can be centrally updated via `MetaOAuthService::DEFAULT_GRAPH_VERSION` (or validated `META_GRAPH_VERSION` env override matching `/^v\d+\.0$/`) and `MetaOAuthService::graphUrl()`.
- **Doc References Audited (`developers.facebook.com`):**
  - Meta Graph API Versioning & Changelog (`v21.0`–`v27.0`)
  - Instagram Messaging with Facebook Login / Messenger Platform Send API (`POST /{page-id}/messages`)
  - Page App Webhook Subscriptions (`/{page-id}/subscribed_apps`) vs App Dashboard Webhooks (`instagram` object)
- **Endpoint Compatibility Findings (`v21.0` -> `v25.0`):**
  - `www.facebook.com/v25.0/dialog/oauth` & `graph.facebook.com/v25.0/oauth/access_token`: No breaking schema changes.
  - `GET /v25.0/me/permissions` & `GET /v25.0/me/accounts?fields=id,name,access_token,instagram_business_account{id,username,name,profile_picture_url}`: None of our requested fields are deprecated (only legacy Page fields like `current_location`, `genre`, `network`, `parking`, `start_info` and debug params like `metadata=1`, `pretty`, `debug`, `date_format` were removed/ignored in v25–v26). Added bounded cursor pagination (up to 5 pages) in `fetchLinkedInstagramAccounts()`.
  - `GET /v25.0/{ig-id}?fields=id,username`: Compatible (no deprecated insights fields used).
  - WhatsApp & Telegram API versions were left untouched.

### 8.2 Critical Endpoint Compatibility Fixes Made
1. **Outbound Send API Target Fixed (`InstagramAdapter::sendMessage()`):**
   - **Finding:** Stage 2 previously posted outbound messages to `https://graph.facebook.com/{ver}/{igId}/messages`. Under Meta's **Unified Facebook Login (Page-backed Instagram Messaging)** architecture (`graph.facebook.com` + Page Access Token), messages MUST be posted to **`POST https://graph.facebook.com/v25.0/{page-id}/messages`** (or `/me/messages` when using a Page Access Token directly). Calling `/{ig-id}/messages` belongs to `graph.instagram.com` (Instagram Login), not `graph.facebook.com`.
   - **Fix:** Updated [InstagramAdapter.php](file:///d:/projects/ai-chatbot/app/Services/Channels/Adapters/InstagramAdapter.php) to target `MetaOAuthService::graphUrl(($pageId !== '' ? rawurlencode($pageId) : 'me') . '/messages')` via Page Access Token Bearer auth, and cleanly split outbound AI replies exceeding Meta's **1,000-character** DM limit into sequential chunks rather than triggering Meta `#100` length errors.
2. **Centralized Versioned URL Builder ([MetaOAuthService.php](file:///d:/projects/ai-chatbot/app/Services/Channels/MetaOAuthService.php)):**
   - Added `DEFAULT_GRAPH_VERSION = 'v25.0'`, `GRAPH_VERSION_EXPIRES_AT = '2028-07-29'`, `getGraphVersion()`, and `graphUrl()` so OAuth, permission checks, Page/IG discovery, `subscribed_apps`, token health, and `InstagramAdapter` outbound messaging share one canonical version source.

### 8.3 Webhook Subscription & Disconnect Truth Audit
- **App Dashboard vs Page `subscribed_apps` Distinction:**
  - `MetaOAuthService::subscribePageAppDetailed()` calls `POST /v25.0/{page-id}/subscribed_apps` (`subscribed_fields=messages,messaging_postbacks`) using the Page Access Token. This binds the Facebook Page to the app **only**; it does **not** configure or verify the **Meta App Dashboard → Webhooks → `instagram` object (`messages` field)** or HTTPS Callback URL / Verify Token. There is no Graph API endpoint for customer-OAuth tokens to register app-level Instagram webhook objects; those must be configured in the Meta Developer Dashboard.
- **No Premature "Webhook Ready" Claims:**
  - `public/api/channels/instagram/webhook.php` now records Hub challenge verification timestamps (`MetaOAuthService::recordAppWebhookChallengeVerified('instagram')`) when `GET hub.mode=subscribe` succeeds.
  - `public/api/channels/instagram/status.php` evaluates honest webhook readiness states: `live_verified` (only when Page is subscribed AND real signed `POST` event updated `last_event_at`), `callback_verified` (Page subscribed AND Hub challenge verified, no live DM yet), `page_only_unverified`, or `incomplete`. `action=check_health` also queries `GET /v25.0/{page-id}/subscribed_apps` via `verifyPageAppSubscription()`.
  - [public/dashboard/channels/index.html](file:///d:/projects/ai-chatbot/public/dashboard/channels/index.html) and [public/dashboard/channels/js/channels.js](file:///d:/projects/ai-chatbot/public/dashboard/channels/js/channels.js) display explicit Webhook Readiness status & setup hints rather than assuming OAuth success means webhook delivery is active.
- **Safe Disconnect (`DELETE /api/channels/instagram/status.php`):**
  - Inspects `config['page_webhook_subscribed']` / `config['webhook_subscribed']` before calling `MetaOAuthService::unsubscribePageAppDetailed()`. If no Page subscription had been created, skips remote unsubscribe cleanly (`page_webhook_unsubscribe_state = 'not_subscribed_skip'`, `page_webhook_unsubscribed = false`) instead of making false unsubscribe claims.

### 8.4 Stage 2.1 Executed Test & Regression Results
All checks ran cleanly after the final Stage 2.1 edits:
- **PHP Syntax (`docker exec ai-chatbot-php-1 php -l` on all 7 modified PHP files):** `0` errors (`PHP_LINT_FAIL=0`).
- **JS Syntax (`node --check public/dashboard/channels/js/channels.js`):** exit `0` (`JS_CHECK=0`).
- **Stage 2 Instagram Direct Suite (`docker exec ai-chatbot-php-1 php /var/www/html/tests/test_stage2_instagram_direct.php`):** **`29 PASS, 0 FAIL, 1 BLOCKED`** (`Stage2Exit=0`). Added checks verify `v25.0` (`2028-07-29`) across all Graph URLs, non-premature `webhook_readiness` in `status.php`, `InstagramAdapter::sendMessage()` targeting `/{page-id}/messages` with `>1000`-char splitting, and `DELETE` safe skip when `page_webhook_subscribed=false`.
- **Stage 1 Foundation Regression (`docker exec ai-chatbot-php-1 php /var/www/html/tests/test_stage1_multichannel_foundation.php`):** **`45/45 PASSED`** (`Stage1FoundationExit=0`).
- **Stage 1 Runtime Acceptance (`docker exec ai-chatbot-php-1 php /var/www/html/tests/test_stage1_runtime_acceptance.php`):** **`24/24 PASSED`** (`RuntimeAcceptanceExit=0`).
- **Legacy Omnichannel Suite (`node tests/test_omnichannel_suite.js` against isolated temporary QA org):** **`20/20 PASSED (100%)`** (`LegacyOmnichannelExit=0`).
- **DB Post-Run State:** `PENDING_JOBS=0`, `IG_INTEGRATIONS=0`.

### 8.5 Live Meta Connection Status & Remaining Manual Setup
- **Live Meta Connection Status:** **BLOCKED** — `.env` currently has `META_APP_ID=UNSET`, `META_APP_SECRET=UNSET`, `META_OAUTH_REDIRECT_URI=UNSET`, and `META_WEBHOOK_VERIFY_TOKEN=UNSET`. No live Meta OAuth login or real Instagram DM inbound/outbound roundtrip was executed (all Meta Graph calls were tested strictly via the `MetaOAuthService::setHttpTransport` test seam; never reported as live verification).
- **Remaining Manual Meta Developer Console Setup:**
  1. Populate `.env` with `META_APP_ID`, `META_APP_SECRET`, `META_OAUTH_REDIRECT_URI` (`https://<domain>/api/channels/oauth/callback.php`), and `META_WEBHOOK_VERIFY_TOKEN` (never commit secrets).
  2. In Meta App Dashboard: enable **Facebook Login for Business** (valid OAuth redirect URI matching `/api/channels/oauth/callback.php`) and **Webhooks → Instagram** (`messages` field subscribed to `https://<domain>/api/channels/instagram/webhook.php`).
  3. Confirm permissions `instagram_basic`, `instagram_manage_messages`, `pages_manage_metadata`, `pages_show_list` (plus `pages_messaging` if your Page-subscription flow enforces it under App Review) and link a test Instagram Professional account to a managed Facebook Page with **"Allow access to messages"** enabled in Instagram settings.
  4. Once staging HTTPS + `.env` are configured, run live staging test: OAuth connect -> send real IG DM -> verify KB AI reply -> test dashboard takeover & return-to-AI -> verify disconnect cleanup.

### 8.6 Stage 2.1 Verification Summary

| Stage 2.1 Verification Area | Status | Notes |
| --- | --- | --- |
| Graph API v25.0 Audit & URL Centralization | **PASS** | Centralized `v25.0` (`2028-07-29`); all URLs + outbound edge fixed |
| Page Send API Edge (`/{page-id}/messages`) & 1000-char Chunking | **PASS** | Verified via mock transport & unit assertions |
| Webhook Distinction & Honest Status (`status.php` + UI) | **PASS** | No false "ready" claims; safe conditional disconnect tested |
| PHP/JS Lint, Stage 2, Stage 1 Foundation/Runtime & Legacy Suites | **PASS** | 29 PASS/0 FAIL/1 BLOCKED + 45/45 + 24/24 + 20/20 |
| Live Meta OAuth Login, Real Webhook Delivery & Live IG DM | **BLOCKED** | Unconfigured `META_APP_ID` / `META_APP_SECRET` in local `.env` |

---

## 9. Stage 2.2 — Controlled Instagram Staging Verification (`BLOCKED`)

### 9.1 Credential, `.gitignore` & Reachability Check (2026-12-11)
- **`.gitignore` Verification:** `git check-ignore -v .env` -> `.gitignore:2:.env` (**PASS** — `.env` is ignored by Git and untracked).
- **Local `.env` Keys Present (Values Omitted):**
  - `META_APP_ID`: `SET (len=18)`
  - `META_APP_SECRET`: `SET (len=22)`
  - `META_OAUTH_REDIRECT_URI`: `SET (len=59)` (`scheme: https`, `host: your-staging-domain`, `path: /api/channels/oauth/callback.php`)
  - `META_WEBHOOK_VERIFY_TOKEN`: `SET (len=25)`
- **Live Prerequisite Validation Findings:**
  - **Meta Graph Client Credentials Exchange (`GET /v25.0/oauth/access_token?grant_type=client_credentials`):** Returned `HTTP 400`, Meta error: **`Invalid Client ID`** (`META_APP_ID` / `META_APP_SECRET` in `.env` are currently non-working placeholder strings).
  - **Public HTTPS Reachability Check:** Requests to `https://your-staging-domain/api/channels/oauth/callback.php` and `https://your-staging-domain/api/channels/instagram/webhook.php` failed DNS resolution (`ERR=Could not resolve host: your-staging-domain`).
  - **Meta App Dashboard (`/{app_id}/subscriptions`):** **BLOCKED** — could not authenticate an App Access Token due to `Invalid Client ID`.
- **Stage 2.2 Code Fix Applied During Verification:**
  - Setting `META_APP_SECRET` in `.env` exposed a secret-lookup precedence bug in `InstagramAdapter::verifyWebhookSignature()` where an existing `.env` `META_APP_SECRET` overrode per-integration `credentials['app_secret']` / `webhook_secret`. Updated [InstagramAdapter.php](file:///d:/projects/ai-chatbot/app/Services/Channels/Adapters/InstagramAdapter.php) to evaluate unique non-empty candidates (`[$credsSecret, $envSecret, $webhookSecret]`) in constant time (`hash_equals`) while failing closed when empty or mismatched.
  - Updated [test_stage2_instagram_direct.php](file:///d:/projects/ai-chatbot/tests/test_stage2_instagram_direct.php) to run a live `client_credentials` verification check when env keys are set, marking `[BLOCKED]` whenever Meta rejects the configured `META_APP_ID`/`META_APP_SECRET`.

### 9.2 Meta App Dashboard & Live Staging Test Status (10 Cases)
| Check / Staging Test | Status | Reason / Dependency |
| --- | --- | --- |
| Meta App Dashboard Config (OAuth Redirect, Callback URL, Verify Token, IG Fields & Permissions, Linked IG Pro Account) | **BLOCKED** | `.env` uses placeholder `META_APP_ID` (`Invalid Client ID`) & unresolvable host `your-staging-domain` |
| 1. Meta OAuth login | **BLOCKED** | Invalid/placeholder `META_APP_ID` + unreachable callback host |
| 2. Page + IG account discovery | **BLOCKED** | Depends on live OAuth token |
| 3. Account selection/integration | **BLOCKED** | Depends on live OAuth discovery |
| 4. Real webhook verification + delivery | **BLOCKED** | Requires live HTTPS host (DNS failure on `your-staging-domain`) |
| 5–7. Real incoming IG DM -> AI/RAG -> IG outbound reply | **BLOCKED** | Requires live webhook + Page/IG connection |
| 8. Real duplicate webhook event handling | **BLOCKED** | Requires live Meta delivery *(local HTTP/worker verified in Stage 2)* |
| 9. Real messaging-window enforcement | **BLOCKED** | Requires live Meta DM thread *(local adapter/pipeline verified in Stage 2)* |
| 10. Real disconnect/reconnect | **BLOCKED** | Requires live Meta App + test IG Professional account |

### 9.3 Stage 2.2 Regression Verification (Executed Post-Fix)
All non-Meta-live regression checks ran cleanly after updating `InstagramAdapter.php` and `test_stage2_instagram_direct.php`:
- **PHP Syntax (`php -l` on modified `InstagramAdapter.php` & `test_stage2_instagram_direct.php`):** `0` errors (`LINT1=0 LINT2=0`).
- **JS Syntax (`node --check public/dashboard/channels/js/channels.js` & `tests/test_omnichannel_suite.js`):** `0` errors (`JS1=0 JS2=0`).
- **Stage 2 Instagram Direct Suite (`tests/test_stage2_instagram_direct.php`):** **`29 PASS, 0 FAIL, 1 BLOCKED`** (`Stage2Exit=0`; Check 2 accurately reports `BLOCKED :: Meta rejected credentials (Invalid Client ID)`).
- **Stage 1 Foundation Regression (`tests/test_stage1_multichannel_foundation.php`):** **`45/45 PASSED`** (`Stage1FoundationExit=0`).
- **Stage 1 Live Runtime Acceptance (`tests/test_stage1_runtime_acceptance.php`):** **`24/24 PASSED`** (`RuntimeAcceptanceExit=0`).
- **Legacy Omnichannel Suite (`tests/test_omnichannel_suite.js` against isolated temporary QA org):** **`20/20 PASSED (100%)`** (`LegacyOmnichannelExit=0`; `PENDING_JOBS=0 IG_INTEGRATIONS=0`).

### 9.4 Remaining Manual Actions Before Re-Running Live Staging
1. Replace the placeholder values in `d:\projects\ai-chatbot\.env` (do not paste secrets in chat or commit `.env`) with:
   - Your real **Meta App ID** (`META_APP_ID`) and **App Secret** (`META_APP_SECRET`) from Meta for Developers.
   - A real publicly resolvable HTTPS tunnel/staging URL (for example via Cloudflare Tunnel / ngrok / staging domain) in `META_OAUTH_REDIRECT_URI` (`https://<live-staging-host>/api/channels/oauth/callback.php`).
   - Your configured **Webhook Verify Token** (`META_WEBHOOK_VERIFY_TOKEN`).
2. In **Meta App Dashboard**:
   - **Facebook Login for Business:** Add `https://<live-staging-host>/api/channels/oauth/callback.php` to Valid OAuth Redirect URIs.
   - **Webhooks -> Instagram:** Set Callback URL to `https://<live-staging-host>/api/channels/instagram/webhook.php`, Verify Token to match `META_WEBHOOK_VERIFY_TOKEN`, verify, and subscribe to `messages`.
   - Ensure your authorized **test** Instagram Professional account is linked to a managed Facebook Page with **"Allow access to messages"** enabled.
