# Stage 3.1.1 — Messenger Security, Reliability & Telegram Configuration Remediation Report

**Project:** Monk IT X AI Chatbot SaaS  
**Repository:** `D:\projects\ai-chatbot`  
**Stage:** 3.1.1 (Focused Security, 24h Window, OAuth/CSRF Test Hardening & Telegram Config Fix)

---

## Section A — Executive Summary

| Area | Status | Notes |
| --- | --- | --- |
| Area A: Messenger Webhook HMAC Hardening | **PASS** | Raw `php://input` verified before `json_decode`/`object` checks; authoritative `META_APP_SECRET`; empty/invalid signatures and empty secrets fail closed; GET challenge preserved |
| Area B: Messenger 24h Window & Timestamps | **PASS** | Duplicate `external_message_id` check moved before conversation mutation; strict `<= 0` / `> time() + 300` timestamp rejection; monotonic `GREATEST()` updates; strict 24h server-side enforcement across worker, dashboard reply, and automation; no `HUMAN_AGENT` |
| Area C: OAuth, Tenant Isolation & CSRF Tests | **PASS** | Behavioral coverage added and executed for `callback.php`, `select-account.php`, `status.php`, cross-tenant isolation, and stale-event window preservation |
| Part B: Telegram `POST /api/channels/config.php` 422 Fix | **PASS** (API/Worker) / **BLOCKED** (Chrome DevTools click-through) | Existing Telegram config updates preserving `bot_token` now return HTTP `200`; new empty or explicit empty `bot_token` still returns `422`; `isSavingChannelConfig` prevents concurrent duplicate submits; Chrome DevTools MCP could not attach (`DevToolsActivePort` absent) |
| Part C: `/favicon.ico` 404 Investigation | **PASS** (Root Cause Identified) | Verified `GET http://127.0.0.1:8080/favicon.ico` returns HTTP `404` because no favicon asset exists in `public/` and no `<link rel="icon">` exists in dashboard HTML; no unrelated brand asset invented |
| Stage 1–3.1 Regressions & Syntax Checks | **PASS** (Live Meta OAuth **BLOCKED**) | `php -l`, `node --check`, Stage 1 Foundation (`45/45`), Stage 1 Runtime (`24/24`), Stage 2 Instagram (`29 PASS, 1 BLOCKED`), Stage 3.1 Messenger (`30 PASS, 1 BLOCKED`), Stage 3.1.1 Remediation (`32/32`), Legacy Omnichannel (`20/20`) |

---

## Section B — Part A Fixes (Messenger HMAC, 24h Window, OAuth/CSRF)

### Area A: Webhook HMAC Security Hardening
- **Modified `public/api/channels/messenger/webhook.php`:**
  - Enforces presence and `sha256=` prefix check on `X-Hub-Signature-256` (`HTTP 401`) before parsing request JSON or branching on payload fields.
  - Validates raw `php://input` signature against authoritative `META_APP_SECRET` (`Config::get('META_APP_SECRET', '')`) **before** `json_decode()` or checking `object === 'page'`.
  - Eliminated the `200 ignored` bypass on malformed JSON or unsupported `object` payloads when `META_APP_SECRET` is empty (now fails closed with `HTTP 403`).
  - Kept GET `hub.mode=subscribe` verify-token challenge separate from POST signature verification.
- **Modified `app/Services/Channels/Adapters/MessengerAdapter.php`:**
  - `verifyWebhookSignature()` uses `META_APP_SECRET` exclusively whenever non-empty; uses explicit per-integration `credentials['app_secret']` **only** when `META_APP_SECRET` is empty (isolated non-env unit tests); never accepts `webhook_secret` or `verify_token`.
  - No secrets, tokens, or signatures are logged.
- **Modified `public/api/channels/oauth/callback.php` and `public/api/channels/oauth/select-account.php`:**
  - When persisting Messenger OAuth integrations, `$rawWebhookSecret` stores `$appSecret !== '' ? $appSecret : null` rather than writing `verify_token` into `channel_integrations.webhook_secret`.

### Area B: Messenger 24-Hour Messaging Window & Timestamp Validation
- **Modified `app/Services/Channels/Adapters/MessengerAdapter.php` (`parseInbound`):**
  - Removed silent `time()` substitution for missing or non-numeric timestamps. Missing, non-numeric, or `<= 0` timestamps normalize to `0`, millisecond timestamps (`>= 1000000000000`) normalize via `intdiv(..., 1000)`, and future second timestamps are preserved so `ChannelPipelineService` can reject them explicitly.
- **Modified `app/Services/Channels/ChannelPipelineService.php` (`processInboundMessage`):**
  - For windowed Meta channels (`instagram`, `messenger`), rejects `rawTs <= 0 || rawTs > (time() + 300)` with `['success' => true, 'ignored' => true, 'reason' => 'invalid_timestamp']` before inserting/updating contacts, conversations, or messages.
  - Runs defense-in-depth duplicate `external_message_id` check **before** executing `UPDATE conversations`, preventing duplicate deliveries from altering `window_expires_at` or `updated_at`.
  - Replaced `COALESCE(?, window_expires_at)` with monotonic `CASE WHEN ? IS NULL THEN window_expires_at WHEN window_expires_at IS NULL THEN ? ELSE GREATEST(window_expires_at, ?) END` so out-of-order older events cannot shorten an active window.
  - Preserves UTC storage (`gmdate('Y-m-d H:i:s', $rawTs + 86400)`) and strict 24-hour outbound enforcement (`$expTs <= time()`) without `HUMAN_AGENT` across worker `outbound_delivery`, dashboard manual `reply.php`, and automation `dispatchOutboundReply`.

### Area C: OAuth, Tenant Isolation & CSRF Tests
- **Added `tests/test_stage3_1_1_remediation.php` (Checks 18–26):**
  - HTTP `callback.php` with invalid `state` (`302` with `invalid_or_expired_state`), unauthenticated request (`401` / login redirect), and wrong-organization session (Org A state rejected for Org B without consuming Org A's state).
  - `select-account.php` unauthenticated rejection (`401`), missing session rejection (`404`), and cross-tenant Facebook Page hijack rejection (`another workspace`).
  - `messenger/status.php` missing CSRF (`403`), invalid CSRF (`403`), authorized `GET`/`POST switch_bot` (`200`), and cross-tenant `bot_id` rejection (`403`).
  - End-to-end stale-event pipeline check preserving the newest `window_expires_at` after bot reassignment.
- **Updated `tests/test_stage3_1_facebook_messenger.php`:**
  - Updated HTTP webhook test signatures to use authoritative `META_APP_SECRET` (`MetaOAuthService::getAppSecret()`) when configured, restored original `META_APP_ID`/`META_APP_SECRET` environment variables after Section `[1/7]` unit mocks, and verified legacy per-integration `app_secret` is rejected (`HTTP 403`) when `META_APP_SECRET` is set. No existing assertions were removed or weakened.

---

## Section C — Part B Fixes (Telegram 422 Save Regression)

### Root Cause
1. When editing an existing Telegram configuration, `openChannelConfigModal('telegram')` in `public/dashboard/channels/js/channels.js` leaves `#tgBotToken.value` empty (`''`) and renders the masked placeholder (`currentConfig.credentials?.bot_token_masked`) so the stored token is never re-populated in plain HTML.
2. Submitting the modal (e.g., to switch `bot_id`) with `#tgBotToken` blank passes `credentials: {}` (`!botToken && existingConfig` was allowed client-side), triggering `POST /api/channels/config.php` at `channels.js:1639` (and logged at `channels.js:1647`).
3. `public/api/channels/config.php` unconditionally checked `$botToken = trim((string) ($credentials['bot_token'] ?? '')); if ($botToken === '')` and returned HTTP `422` (`Telegram Bot Token is required.`) even though `$existingForCheck` already held an encrypted `bot_token`.
4. `handleSaveChannelConfig()` also lacked an in-flight mutex guard (`isSavingChannelConfig`) before async requests.

### Remediations Applied
- **Modified `public/api/channels/config.php`:**
  - Rejects HTTP `422` (`Telegram Bot Token is required.`) when: (a) creating a new Telegram integration without a token, or (b) `bot_token` is explicitly passed as an empty/whitespace string in `credentials`.
  - When updating an existing Telegram integration and `bot_token` key is omitted, verifies `$existingForCheck['credentials_decrypted']['bot_token']` is non-empty, merges preserved encrypted credentials (`bot_token`, `secret_token`, `verify_token`), and passes `$rawWebhookSecret = null` when an existing `webhook_secret_decrypted` is present so `saveIntegration()` preserves the webhook secret via `COALESCE`.
- **Modified `public/dashboard/channels/js/channels.js`:**
  - Added module-level `isSavingChannelConfig` mutex checked at entry of `handleSaveChannelConfig()` and reset in `finally`, preventing duplicate concurrent submissions across both OAuth `switch_bot` and `config.php` paths.
  - Updated Telegram and WhatsApp client-side credential checks to inspect `Boolean(existingConfig?.credentials?.has_bot_token)` / `has_access_token` explicitly before allowing blank token inputs on existing configs; omits `bot_token` from `credentials` when empty on update.
  - Verified Messenger and Instagram modal branches use `/api/channels/{channel}/status.php` (`action: 'switch_bot'`) and never trigger Telegram validation.

---

## Section D — Part C Investigation (`/favicon.ico` 404)

- Checked `http://127.0.0.1:8080/favicon.ico` directly: `FAVICON_HTTP=404`.
- Verified `public/` contains zero icon/image files (`.ico`, `.png`, `.svg`, `.jpg`, `.webp`) and `public/dashboard/channels/index.html` contains no `<link rel="icon">` tag.
- **Action taken:** Documented only; no placeholder/invented brand favicon asset was created. Providing an official product `.ico`/`.svg` asset in `public/favicon.ico` (plus optional `<link rel="icon" ...>` tags) remains an optional manual branding step.

---

## Section E — Database, Configuration, & Scope Safety

- **Database Migrations:** `0` new migrations added; zero destructive schema operations performed.
- **`.env` Integrity:** Untouched. Placeholder Meta credentials remain unchanged.
- **Unrelated Changes / Routing:** Preserved all unrelated uncommitted changes across 17 previously modified workspace files, physical `admin/` directory, `/admcp` routing, Slack/Email `coming_soon` gating, WhatsApp/Telegram existing behavior, and `HUMAN_AGENT` exclusion.
- **Database Cleanliness After Tests:** Verified `PENDING_JOBS=0`, `STAGE311_ORGS=0`, `TEMP_USERS=0`.

---

## Section F — Files Changed in Stage 3.1.1

### Modified
- `app/Services/Channels/Adapters/MessengerAdapter.php`
- `app/Services/Channels/ChannelPipelineService.php`
- `public/api/channels/messenger/webhook.php`
- `public/api/channels/oauth/callback.php`
- `public/api/channels/oauth/select-account.php`
- `public/api/channels/config.php`
- `public/dashboard/channels/js/channels.js`
- `tests/test_stage3_1_facebook_messenger.php`

### Created
- `tests/test_stage3_1_1_remediation.php`
- `docs/STAGE_3_1_1_MESSENGER_REMEDIATION_REPORT.md`

---

## Section G — Verification Results (Exact Observed Counts)

| Check / Suite | Result | Details |
| --- | --- | --- |
| `php -l` (all 8 modified/created PHP files) | **PASS** | `0` syntax errors across `MessengerAdapter.php`, `ChannelPipelineService.php`, `webhook.php`, `callback.php`, `select-account.php`, `config.php`, `test_stage3_1_facebook_messenger.php`, `test_stage3_1_1_remediation.php` |
| `node --check public/dashboard/channels/js/channels.js` & `tests/test_omnichannel_suite.js` | **PASS** | Exit `0` for both files |
| `tests/test_stage3_1_1_remediation.php` | **PASS** (`32 PASS, 0 FAIL`) | Area A (`8/8`), Area B (`9/9`), Area C (`9/9`), Part B Telegram (`6/6`), verified clean teardown (`STAGE311_ORGS=0`, `TEMP_USERS=0`) |
| `tests/test_stage3_1_facebook_messenger.php` | **PASS** (`30 PASS, 0 FAIL, 1 BLOCKED`) | Live Meta OAuth/webhook blocked due to placeholder `.env` Meta App ID (`Invalid Client ID`) |
| `tests/test_stage1_multichannel_foundation.php` | **PASS** (`45/45`) | Full Stage 1 queue, dedup, webhook, worker, entitlement & document worker isolation suite |
| `tests/test_stage1_runtime_acceptance.php` | **PASS** (`24/24`) | Live worker daemon, Redis outage MySQL fallback, website SSE + WhatsApp + Telegram, zero secret leaks |
| `tests/test_stage2_instagram_direct.php` | **PASS** (`29 PASS, 0 FAIL, 1 BLOCKED`) | Live Meta credential probe blocked due to placeholder `.env` credentials |
| `tests/test_omnichannel_suite.js` | **PASS** (`20/20`) | Executed in an isolated temporary Pro tenant cleaned up immediately after |
| `GET http://127.0.0.1:8080/favicon.ico` | **OBSERVED HTTP 404** | Missing `/favicon.ico` confirmed reproducible |
| Live Chrome DevTools click-through (`/dashboard/channels/`) | **BLOCKED** | `chrome_devtools` MCP failed to attach (`DevToolsActivePort` not found / remote debugging not enabled on host Chrome) |

---

## Remaining Manual Steps Before Live Staging / Production

1. Replace placeholder `META_APP_ID`, `META_APP_SECRET`, and `META_OAUTH_REDIRECT_URI` in local `.env` with valid Meta App credentials and a public HTTPS tunnel when ready to run live Meta OAuth and real Page webhook delivery.
2. Enable Chrome remote debugging (`chrome://inspect/#remote-debugging`) if interactive Chrome DevTools click-through QA is desired for `/dashboard/channels/`.
3. Add a brand `public/favicon.ico` asset (optional) if browser `/favicon.ico` `404` console noise should be eliminated.
