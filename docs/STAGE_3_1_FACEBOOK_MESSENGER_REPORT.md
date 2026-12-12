# Stage 3.1 — Facebook Messenger Implementation Report

**Project:** Monk IT X AI Chatbot SaaS  
**Repository:** `D:\projects\ai-chatbot`  
**Stage:** Stage 3.1 — Facebook Messenger (Stage 3.2 Slack & Stage 3.3 Email remain strictly `"Coming Soon"`)  
**Date:** 2026-12-11  

---

## 1. Executive Summary & Verification Status

Facebook Messenger has been implemented on top of the Stage 1 multi-channel architecture and centralized Meta `v25.0` OAuth stack (`MetaOAuthService`, expires `2028-07-29`), with **zero database migrations required**.

- **Code-Level & Regression Status:** **COMPLETE & VERIFIED**
  - Stage 3.1 Messenger Suite (`tests/test_stage3_1_facebook_messenger.php`): **`30 PASS, 0 FAIL, 1 BLOCKED`**
  - Stage 2 Instagram Suite (`tests/test_stage2_instagram_direct.php`): **`29 PASS, 0 FAIL, 1 BLOCKED`**
  - Stage 1 Multi-Channel Foundation (`tests/test_stage1_multichannel_foundation.php`): **`45/45 PASSED`**
  - Stage 1 Live Runtime Acceptance (`tests/test_stage1_runtime_acceptance.php`): **`24/24 PASSED`**
  - Legacy Omnichannel Suite (`tests/test_omnichannel_suite.js`, isolated temp QA tenant): **`20/20 PASSED (100%)`**
  - Static Syntax Checks: `16/16` PHP files (`php -l`) and `2/2` JS files (`node --check`) passed (`0` errors).
- **Live Meta Integration / Staging Status:** **BLOCKED**
  - `.env` currently contains placeholder/invalid `META_APP_ID` / `META_APP_SECRET` (`Meta Graph client_credentials` returned `Invalid Client ID`) and unresolvable host `your-staging-domain`, so live Meta OAuth login, Page webhook verification, and real Facebook Page DM roundtrips did not run against Meta servers. All Meta Graph checks in Section 6 used the `MetaOAuthService::setHttpTransport` mock transport and are never reported as live verification.
- **Database Schema Impact:** **Zero new migrations** — existing `channel_integrations`, `conversations` (`window_expires_at`, `idx_conv_window_exp`, `channel VARCHAR(32)`), `messages`, `channel_webhook_events`, `channel_oauth_states`, `channel_jobs`, and `plans` (`max_external_channels`, `allowed_channels`) from Migrations `049` and `050` support Messenger without modification.

---

## 2. Implemented Architecture & Data Flow

```text
Meta Page Webhook POST ("object": "page", X-Hub-Signature-256)
  │
  ▼  public/api/channels/messenger/webhook.php
MessengerAdapter::verifyWebhookSignature()   [fail-closed 401/403 constant-time HMAC-SHA256]
  │
  ├─► is_echo / is_self / sender == Page ID ──► ACK 200 (echo_ignored)
  ├─► Unsupported attachment / empty text  ──► ACK 200 (unsupported_ignored)
  ▼
ChannelWebhookEventService::recordOrIgnore(..., 'messenger', mid)  [tenant-scoped -> duplicate_ignored]
  │
  ▼
ChannelQueueService::enqueue('messenger', 'inbound_message', ...) [Redis + MySQL fallback -> 200 queued ACK]
  │
  ▼  scripts/channel_worker.php (shared worker)
ChannelPipelineService::processInboundMessage()
  ├─► Enforce Free/Starter/Pro/Enterprise external-channel entitlement + monthly message quota
  ├─► Deduplicate contact (ContactService) & resolve conversation (`messenger_{integrationId}_{psid}`)
  ├─► Compute strict 24h window (`conversations.window_expires_at = inbound_ts + 86400` UTC)
  ├─► If status === 'human': suppress AI cleanly (wait for human agent)
  ├─► If status !== 'human': generate grounded answer via shared PromptBuilder + RAGService + OllamaService
  └─► MessengerAdapter::sendMessage() -> POST https://graph.facebook.com/v25.0/{page-id}/messages
        ├─► Payload: {"recipient":{"id":"<PSID>"},"messaging_type":"RESPONSE","message":{"text":"..."}} (chunked <=2,000 chars)
        ├─► Expired window_expires_at -> fail closed (`META_24H_WINDOW_EXPIRED`, NO `HUMAN_AGENT` tag, non-retryable)
        ├─► Meta error 190 / 401 -> mark `health_status='token_expired'`, non-retryable
        └─► HTTP 429 / Meta 4,17,613 / 5xx -> enqueue idempotent `outbound_delivery` retry (`out_retry:{msgId}`)
```

---

## 3. Created & Modified Files (Stage 3.1)

### Created Files
- `app/Services/Channels/Adapters/MessengerAdapter.php` — Dedicated `ChannelAdapterInterface` implementation (`X-Hub-Signature-256`, `object === 'page'` parsing, `is_echo`/`is_self` guard, unsupported attachment ignore, strict 24h window without `HUMAN_AGENT`, `POST /v25.0/{page-id}/messages` with `messaging_type: "RESPONSE"`, 2,000-character chunking, rate-limit `retryable` handling, error `190` handling).
- `public/api/channels/messenger/webhook.php` — Dedicated Messenger `GET` Hub challenge verification + fail-closed `POST` HMAC-SHA256 async webhook enqueue endpoint (isolated from Instagram's `webhook.php`).
- `public/api/channels/messenger/status.php` — Authenticated masked status endpoint reporting separated state (`oauth_connected`, `page_webhook_subscribed`, `app_webhook_verified_at`, `live_webhook_received`, `webhook_readiness`), `check_health` (`checkPageTokenHealth` + `verifyPageAppSubscription`), `switch_bot`, and safe conditional `DELETE` disconnect.
- `tests/test_stage3_1_facebook_messenger.php` — Dedicated 31-check Facebook Messenger verification suite.
- `docs/STAGE_3_1_FACEBOOK_MESSENGER_REPORT.md` — This Stage 3.1 implementation report.

### Modified Files
- `app/Services/Channels/MetaOAuthService.php` — Added `REQUIRED_MESSENGER_SCOPES` / `REQUESTED_MESSENGER_SCOPES` strictly separated from Instagram scopes, `buildMessengerAuthUrl()`, `$requiredScopes` parameter on `verifyGrantedScopes()` (defaulting cleanly to `REQUIRED_INSTAGRAM_SCOPES`), `fetchManagedFacebookPages()`, and `checkPageTokenHealth()`.
- `app/Services/Channels/ChannelRegistry.php` — Activated `'messenger'` -> `new MessengerAdapter()`.
- `app/Services/Channels/ChannelPipelineService.php` — Extended 24-hour `window_expires_at` calculation to `in_array($channel, ['instagram', 'messenger'], true)`.
- `app/Services/SubscriptionEntitlementService.php` — Added `facebook_messenger` boolean feature flag alongside `instagram_direct`.
- `public/api/channels/oauth/start.php` — Enabled `channel=messenger` OAuth initialization (rejecting unapproved channels such as `slack` with `422`).
- `public/api/channels/oauth/callback.php` — Handles both `'instagram'` and `'messenger'` states transparently on `/api/channels/oauth/callback.php` without changing the Meta Redirect URI; performs Page discovery (`fetchManagedFacebookPages()`), multi-Page encrypted session pending selection (`fb_pending_oauth_pages`), Page webhook subscription (`subscribePageAppDetailed()`), and encrypted storage.
- `public/api/channels/oauth/select-account.php` — Supports `?channel=messenger` Page selection `GET`/`POST` alongside default Instagram behavior.
- `public/api/channels/index.php` — Activated the Facebook Messenger card (`is_supported: true`, Page account label, health/reconnect status, conversation count, entitlement status) while keeping Slack and Email `coming_soon`.
- `public/api/channels/config.php` — Requires Meta OAuth for `messenger` (`422` on manual token injection; permits bot reassignment on an existing OAuth row).
- `public/api/conversations/index.php` — Maps `c.channel = 'messenger'` to `'Facebook Messenger'` and supports both `?channel=messenger` and `?channel=facebook` filters.
- `public/dashboard/channels/index.html` & `public/dashboard/channels/js/channels.js` — Added `#messengerFields` modal UI, card activation, `?fb_connected`/`?fb_error`/`?fb_select=1` handling, Page picker, health checks, honest webhook readiness display, bot switching, and disconnect handling; kept Slack and Email untouched as `Coming Soon`.
- `public/dashboard/conversations/js/conversations.js` — Updated filter/badge matching so Messenger conversations render cleanly under `Facebook Messenger` / `Messenger`.
- `tests/test_stage1_multichannel_foundation.php` & `tests/test_stage2_instagram_direct.php` — Updated overview assertions to recognize `'messenger'` as active alongside `'instagram'` while verifying `'slack'` and `'email'` remain `'coming_soon'`.

*(Preserved all unrelated uncommitted changes, `admin/`, `/admcp`, `.env`, Website Chat, WhatsApp, Telegram, and Instagram logic.)*

---

## 4. OAuth, Meta App Dashboard & Webhook Configuration

### Meta OAuth Setup
- **Endpoint:** `/api/channels/oauth/start.php?channel=messenger&bot_id=<id>` -> redirects through `https://www.facebook.com/v25.0/dialog/oauth` -> callback `/api/channels/oauth/callback.php`.
- **Scopes (`MetaOAuthService::REQUIRED_MESSENGER_SCOPES` / `REQUESTED_MESSENGER_SCOPES`):**
  - Required: `pages_messaging`, `pages_manage_metadata`, `pages_show_list`
  - Optional requested: `pages_read_engagement`
- **Multi-Page Support:** If a user manages multiple Facebook Pages, `callback.php` stores the Page list encrypted via `CryptoService::encryptForStorage()` in `$_SESSION['fb_pending_oauth_pages']` (10-minute TTL) and redirects to `/dashboard/channels/?fb_select=1` for explicit single-Page selection.

### Meta App Dashboard Configuration (Manual External Setup)
1. **Facebook Login for Business:** Valid OAuth Redirect URI matching `META_OAUTH_REDIRECT_URI` (`https://<domain>/api/channels/oauth/callback.php`).
2. **Webhooks -> `Page` Object:** Callback URL `https://<domain>/api/channels/messenger/webhook.php`, Verify Token matching `META_WEBHOOK_VERIFY_TOKEN`, subscribed to `messages` and `messaging_postbacks`. *(Note: Page-level `POST /{page-id}/subscribed_apps` runs during OAuth, but App Dashboard webhook registration is a separate manual prerequisite.)*
3. **App Review & Permissions:** Live non-developer accounts require Meta App Review approval for `pages_messaging` (+ `pages_manage_metadata`, `pages_show_list`) and switching the Meta App to Live Mode.
4. **Environment Variable Names Required in `.env` (Values Never Logged/Committed):** `META_APP_ID`, `META_APP_SECRET`, `META_OAUTH_REDIRECT_URI`, `META_WEBHOOK_VERIFY_TOKEN`.

---

## 5. Security Controls & Entitlement Behavior

- **Authentication & CSRF:** OAuth `start`, `callback`, `select-account`, `status`, and `config` enforce `SaaSAuth::requireLogin()`, `requireOperationalSubscription()`, RBAC (`channels.view` / `channels.manage`), bot ownership (`requireBotAccess`), and CSRF token validation on mutations.
- **Single-Use OAuth State:** `OAuthStateService` stores only SHA-256 state hashes in MySQL (`10m` TTL, bound to `organization_id` and `'messenger'`), preventing replay and cross-tenant OAuth binding.
- **Encryption & Zero Secret Leakage:** Access tokens and app/verify secrets are encrypted at rest via `CryptoService` (AES-256-GCM `enc:v1:`) and masked via `CryptoService::maskSecret()` across `/api/channels/config.php` and `/api/channels/messenger/status.php`.
- **Fail-Closed Webhooks & Echo Guard:** `webhook.php` rejects missing `X-Hub-Signature-256` (`401`), rejects tampered signatures (`403`), drops `is_echo`/`is_self`/`sender === page_id`, deduplicates by `(organization_id, 'messenger', provider_event_id)`, and resolves tenants strictly by verified `external_account_id` (Facebook Page ID).
- **Entitlements (`SubscriptionEntitlementService`):** `messenger` counts as an external channel (`Free: 0` blocked `403`, `Starter: 1` external channel, `Pro: unlimited`, `Enterprise: custom allowed_channels` JSON allowlist), enforced on OAuth start/callback/selection, `config.php`, and `ChannelPipelineService::processInboundMessage()`.
- **Honest Readiness & Safe Disconnect:** `status.php` separates `oauth_connected`, `page_webhook_subscribed`, `app_webhook_verified_at`, and `live_webhook_received` (`webhook_readiness`: `live_verified` / `callback_verified` / `page_only_unverified` / `incomplete`), never marking webhooks verified prematurely; `DELETE` skips `DELETE /{page-id}/subscribed_apps` when `page_webhook_subscribed` was `false`.

---

## 6. Executed Verification & Test Results

All checks ran cleanly after the final Stage 3.1 edit:

| Suite / Check | Result | Counts / Details |
| --- | --- | --- |
| PHP Static Syntax (`php -l` across 16 Stage 3.1 & modified PHP files) | **PASS** | `PHP_LINT_FAIL=0` |
| JS Static Syntax (`node --check` on `channels.js` & `conversations.js`) | **PASS** | `JS1=0 JS2=0` |
| [test_stage3_1_facebook_messenger.php](file:///d:/projects/ai-chatbot/tests/test_stage3_1_facebook_messenger.php) | **PASS / BLOCKED** | **`30 PASS, 0 FAIL, 1 BLOCKED`** (Check 2 blocked cleanly on invalid/placeholder `.env` Meta credentials; Meta Graph API calls verified via mock transport) |
| [test_stage2_instagram_direct.php](file:///d:/projects/ai-chatbot/tests/test_stage2_instagram_direct.php) | **PASS / BLOCKED** | **`29 PASS, 0 FAIL, 1 BLOCKED`** (`Stage2Exit=0`) |
| [test_stage1_multichannel_foundation.php](file:///d:/projects/ai-chatbot/tests/test_stage1_multichannel_foundation.php) | **PASS** | **`45/45 PASSED`** (`Stage1FoundationExit=0`) |
| [test_stage1_runtime_acceptance.php](file:///d:/projects/ai-chatbot/tests/test_stage1_runtime_acceptance.php) | **PASS** | **`24/24 PASSED`** (`RuntimeAcceptanceExit=0`; Website Chat + streaming, WA, TG, worker crash recovery, live Redis `6399` outage fallback) |
| [test_omnichannel_suite.js](file:///d:/projects/ai-chatbot/tests/test_omnichannel_suite.js) (isolated temp QA org) | **PASS** | **`20/20 PASSED (100%)`** (`LegacyOmnichannelExit=0`; DB clean: `PENDING_JOBS=0 FB_INTEGRATIONS=0 IG_INTEGRATIONS=0`) |
| Live Meta OAuth Login, Page Webhook Delivery & Real Messenger DM | **BLOCKED** | `.env` currently holds placeholder `META_APP_ID` (`Invalid Client ID`) and unresolvable `your-staging-domain` |
| Live Browser DOM Click-Through of Messenger Modal | **NOT LIVE-VERIFIED** | HTML/JS syntax & API payloads verified; live browser OAuth roundtrip pending valid Meta App + HTTPS staging URL |

---

## 7. Known Limitations & Remaining Manual Steps

### Known Limitations (Stage 3.1 v1)
1. **Text Messages Only (v1):** Non-text Messenger attachments (`image`, `audio`, `video`, `file`, stickers) and delivery/read receipts are gracefully acknowledged (`200 unsupported_ignored` / `acknowledged`) without forwarding attachments to RAG.
2. **Strict 24-Hour Messaging Window:** Outbound replies outside `window_expires_at` fail closed (`META_24H_WINDOW_EXPIRED`). **`HUMAN_AGENT`** tag (7-day extension) is explicitly deferred until separate Meta App Review approval.
3. **Mocked vs Live Meta Verification:** All Meta Graph endpoints (`dialog/oauth`, `oauth/access_token`, `/me/accounts`, `/{page-id}/subscribed_apps`, `/{page-id}/messages`) were verified via `MetaOAuthService::setHttpTransport` and have **not** been exercised against live Meta servers yet.

### Remaining Manual Actions Before Live Verification
1. Populate valid `META_APP_ID`, `META_APP_SECRET`, `META_OAUTH_REDIRECT_URI`, and `META_WEBHOOK_VERIFY_TOKEN` inside local `.env` (pointing to a reachable public HTTPS staging domain).
2. Configure **Webhooks -> Page** (`messages`, `messaging_postbacks`) and **Facebook Login for Business** redirect URI in the Meta App Dashboard, ensure an authorized test Facebook Page is available, and complete Meta App Review for `pages_messaging` before enabling external customer Pages in Live Mode.
