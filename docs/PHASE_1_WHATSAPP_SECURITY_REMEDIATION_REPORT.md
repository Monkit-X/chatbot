# Phase 1 — WhatsApp Credential Preservation & Meta Webhook HMAC Remediation Report

**Project:** Monk IT X AI Chatbot SaaS  
**Repository:** `D:\projects\ai-chatbot`  
**Reference Audit:** `docs/CUSTOMER_CHANNELS_PAGE_FUNCTIONAL_AUDIT.md` (`DEF-01`, `DEF-02`, `SEC-02`)  
**Phase Status:** **COMPLETE**  
**Date:** 2026-12-14

---

## 1. Executive Summary

Phase 1 resolves the two critical WhatsApp defects identified in the Channels Page audit (`DEF-01` and `DEF-02` / `SEC-02`) without disturbing Facebook Messenger, Instagram Direct, Telegram, Slack, Email integrations, `.env`, or production configuration:

1. **Credential Preservation on Edit (`DEF-01`):** Editing an existing WhatsApp Business integration now preserves encrypted `access_token` and `verify_token` values whenever no non-empty replacement is submitted, stops silently rotating `verify_token` on edit, explicitly includes `integration_id` on UI updates, enforces strict cross-organization ownership checks (`HTTP 403`), and preserves existing `health_status` / `last_error` metadata on non-token edits.
2. **Authoritative Meta App Secret Webhook HMAC (`DEF-02` / `SEC-02`):** Incoming WhatsApp Cloud API `POST` webhooks now validate `X-Hub-Signature-256` against the authoritative Meta/WhatsApp App Secret (`META_APP_SECRET` → `WHATSAPP_APP_SECRET` → `credentials['app_secret']` fallback only for unit/adapter calls) strictly **before** `json_decode($raw, true)`. `verify_token` and `webhook_secret` are never used for POST HMAC validation, and all environment-specific unsigned bypasses were removed.

All PHP and JavaScript syntax checks passed, the new **24-test Phase 1 security & credential suite** passed (`24/24`), and all regression suites passed (`0` failures across Stage 1 Foundation `46/46`, Stage 1 Runtime Acceptance `24/24`, Legacy Omnichannel `20/20`, Stage 3.1.1 Remediation `32/32`, Stage 3.1.2 Telegram `8/8`, Stage 2 Instagram `29 PASS / 1 BLOCKED`, and Stage 3.1 Messenger `30 PASS / 1 BLOCKED`). Live Meta App / WABA external traffic was not sent in this local verification pass.

---

## 2. Verified Root Causes

1. **DEF-01 (Credential Loss / Broken Update Contract):**
   - In `public/dashboard/channels/js/channels.js`, opening an existing WhatsApp integration cleared `#waAccessToken` and `#waVerifyToken` to `''` with masked placeholders, and `handleSaveChannelConfig()` always assigned `credentials.verify_token = verifyToken` (`''`) while omitting `access_token` and `integration_id`.
   - In `public/api/channels/config.php`, the WhatsApp save branch required non-empty `$credentials['access_token']` unconditionally (`HTTP 422`) and ran `if ($verifyToken === '') { $verifyToken = bin2hex(random_bytes(16)); }`, rejecting UI edits when `access_token` was unchanged and overwriting `verify_token` whenever left blank.
   - `config.php` also did not fail immediately before WhatsApp validation when a cross-tenant `integration_id` returned `null` from `findForOrganization()`.
2. **DEF-02 / SEC-02 (Wrong HMAC Secret, Pre-Auth JSON Parsing, Non-Prod Bypass):**
   - `public/api/channels/config.php` previously passed `$verifyToken` into `$rawWebhookSecret`, storing WhatsApp's GET hub-challenge verify token inside `channel_integrations.webhook_secret`.
   - Both `public/api/channels/whatsapp/webhook.php` and `app/Services/Channels/Adapters/WhatsAppAdapter.php` resolved `$appSecret` from `webhook_secret_decrypted` first, followed by `creds['app_secret']`, followed by `WHATSAPP_APP_SECRET` — never checking `META_APP_SECRET`.
   - `whatsapp/webhook.php` parsed JSON via `json_decode()` and `WhatsAppService::parseIncoming()` **before** verifying `X-Hub-Signature-256`, returned `200 ignored` on invalid JSON, and bypassed verification completely when `APP_ENV` was non-production and both secret & signature header were empty (`WhatsAppAdapter.php:45-47`).

---

## 3. Files Inspected

- `public/dashboard/channels/js/channels.js`
- `public/dashboard/channels/index.html`
- `public/api/channels/config.php`
- `public/api/channels/whatsapp/status.php`
- `public/api/channels/whatsapp/webhook.php`
- `public/api/channels/messenger/webhook.php`
- `app/Services/Channels/Adapters/WhatsAppAdapter.php`
- `app/Services/Channels/Adapters/MessengerAdapter.php`
- `app/Services/Channels/ChannelIntegrationService.php`
- `app/Security/CryptoService.php`
- `app/Services/WhatsAppService.php`
- `.env.example` *(non-secret template only; `.env` was never opened or modified)*
- `tests/test_stage1_multichannel_foundation.php`, `tests/test_stage1_runtime_acceptance.php`, `tests/test_stage3_1_1_remediation.php`, `tests/test_omnichannel_suite.js`, `tests/run_omnichannel_legacy_suite.php`

---

## 4. Files Modified & Exact Changes

| File | Exact Changes Applied |
|---|---|
| `public/dashboard/channels/js/channels.js` | Updated WhatsApp modal placeholder handling so masked placeholders appear only when `has_access_token` / `has_verify_token` exist; updated `handleSaveChannelConfig()` to omit empty `access_token` / `verify_token` on edit, include `integration_id` when updating an existing integration, guard duplicate submits via `isSavingChannelConfig`, and surface JSON/non-JSON backend errors accurately. |
| `public/api/channels/config.php` | Added immediate `HTTP 403` guard when `$integrationId > 0 && !$existingForCheck`; updated WhatsApp save/edit handler to hydrate `$existingCreds`, preserve existing `phone_number_id` / `access_token` / `verify_token` unless non-empty replacements are provided, reject missing `phone_number_id` or `access_token` on create or incomplete rows (`HTTP 422`), generate random `verify_token` strictly on initial create, keep `webhook_secret = NULL` for WhatsApp, and pass `preserve_health` when `access_token` is not replaced. |
| `app/Services/Channels/ChannelIntegrationService.php` | Added optional `'preserve_health'` and `'clear_webhook_secret'` flags in `saveIntegration()` (defaulting to `false` so Messenger/Instagram/Telegram/Email callers behave identically). |
| `public/api/channels/whatsapp/status.php` | Updated `verify_token` readout to prefer decrypted `credentials['verify_token']` first, using legacy `webhook_secret` only if `credentials['verify_token']` is empty. |
| `app/Services/Channels/Adapters/WhatsAppAdapter.php` | Added `resolveAppSecret()` enforcing strict precedence (`META_APP_SECRET` → `WHATSAPP_APP_SECRET` → `credentials['app_secret']`) and rejecting ambiguous server conflicts (`META_APP_SECRET != WHATSAPP_APP_SECRET`); hardened `verifyWebhookSignature()` to require non-empty body, strict `sha256=<64 hex>` format, constant-time `hash_equals()`, no `verify_token`/`webhook_secret` fallback, and no non-prod bypass. |
| `public/api/channels/whatsapp/webhook.php` | Enforced strict POST processing order (empty raw body `400` → missing/`sha256=` prefix `401` → resolve server App Secret fail-closed `403` → `verifyWebhookSignature()` `403` → `json_decode` / `400` malformed JSON → ignore non-WA objects → parse & enqueue); updated GET verification to prefer `credentials['verify_token']` first. |
| `tests/test_phase1_whatsapp_security.php` *(new)* | Added 24 isolated integration/unit/HTTP security tests covering DEF-01 and DEF-02/SEC-02. |
| `tests/test_stage1_multichannel_foundation.php` | Updated Stage 1 WhatsApp POST webhook signature test (`line 284`) to sign with authoritative `META_APP_SECRET`/`WHATSAPP_APP_SECRET` and added explicit assertion verifying `verify_token` used as POST HMAC is rejected (`HTTP 403`). |
| `tests/test_stage1_runtime_acceptance.php` | Updated Stage 1 Runtime Acceptance WhatsApp POST webhook calls (`lines 309, 379, 403`) to sign with authoritative `META_APP_SECRET`/`WHATSAPP_APP_SECRET` instead of `verify_token`. |

---

## 5. Credential-Preservation Implementation (`DEF-01`)

1. **Create:** Both `phone_number_id` and `access_token` remain strictly mandatory (`HTTP 422` if either is missing/blank). If `verify_token` is omitted on create, a random `bin2hex(random_bytes(16))` token is generated and stored encrypted inside `credentials['verify_token']` via `CryptoService::encryptFields()`.
2. **Edit:** `config.php` loads the tenant-scoped row by `(organization_id, channel_type, integration_id)` and decrypts `credentials`.
   - Omitted or blank `access_token` / `verify_token` preserves existing decrypted secrets verbatim — `verify_token` is **never** randomly rotated on edit.
   - Non-empty replacement of either field replaces only that credential while keeping all other encrypted credential fields intact (`array_merge`).
   - Non-token edits preserve existing `health_status` and `last_error`.
3. **Isolation & Masking:** Submitting another organization's `integration_id` returns `HTTP 403` immediately; submitting another organization's `bot_id` returns `HTTP 403`. `GET /api/channels/config.php` and `GET /api/channels/whatsapp/status.php` return only boolean presence flags and `CryptoService::maskSecret()` previews.

---

## 6. App Secret Resolution & Strict HMAC Processing Flow (`DEF-02` / `SEC-02`)

### 6.1 Authoritative App Secret Precedence (No Silent Fallback)
1. **`META_APP_SECRET`** (`Config::get('META_APP_SECRET', '')`) — authoritative when set.
2. **`WHATSAPP_APP_SECRET`** (`Config::get('WHATSAPP_APP_SECRET', '')`) — used only when `META_APP_SECRET` is empty.
3. **`credentials['app_secret']`** — unit/adapter fallback inside `WhatsAppAdapter::verifyWebhookSignature()` only when neither server env secret is set. (At the HTTP webhook boundary `public/api/channels/whatsapp/webhook.php`, signature verification happens **before** JSON parsing and DB lookup, so a server-level `META_APP_SECRET` or `WHATSAPP_APP_SECRET` is required.)
- **Ambiguity Guard:** If both `META_APP_SECRET` and `WHATSAPP_APP_SECRET` are non-empty and unequal, `resolveAppSecret()` marks `'ambiguous' => true` and rejects verification rather than guessing.
- **No `verify_token` / `webhook_secret` Fallback:** Neither `credentials['verify_token']` nor `channel_integrations.webhook_secret` is ever accepted for POST HMAC verification; `verify_token` is restricted exclusively to the GET hub challenge.

### 6.2 Strict HTTP POST Processing Order (`public/api/channels/whatsapp/webhook.php`)
1. `RateLimiter::enforce(...)`
2. Read raw `php://input` → reject empty/whitespace raw body (`HTTP 400`)
3. Read `X-Hub-Signature-256` header → reject missing or non-`sha256=` prefix (`HTTP 401`)
4. Resolve authoritative server App Secret → reject missing or ambiguous config (`HTTP 403`)
5. Validate exact 64-hex `sha256=[0-9a-fA-F]{64}` format & verify constant-time `hash_equals(hash_hmac('sha256', $raw, $secret), strtolower($sig))` (`HTTP 403`)
6. **Only after verified HMAC:** `json_decode($raw, true)` → reject malformed JSON (`HTTP 400`), ignore non-`whatsapp_business_account` object (`HTTP 200`), parse inbound messages, look up active tenant integration by `phone_number_id`, record idempotent `channel_webhook_events`, and enqueue to `channel_jobs` (`ChannelQueueService::enqueue`).

---

## 7. Security Considerations & Remaining Limitations

- **Existing Pre-Phase-1 DB Rows:** Inspection confirmed 5 configured WhatsApp rows in `channel_integrations` currently have legacy `webhook_secret === verify_token` encrypted in `webhook_secret`, and all 10 WhatsApp rows have `app_secret` unset (relying on `META_APP_SECRET`). Because POST HMAC no longer reads `webhook_secret`, existing rows are immediately protected against `verify_token` HMAC spoofing; legacy `webhook_secret` clears automatically (`NULL`) on next edit.
- **Live Meta Cloud API Traffic:** End-to-end live webhook delivery from Meta's servers over public HTTPS was not executed (`BLOCKED` in external staging without live Meta WABA webhook test traffic); all HTTP signature, config, queue, and worker flows were verified against local Nginx/PHP-FPM + MySQL + Redis + Ollama using synthetic Meta payloads and the server's configured `META_APP_SECRET`.
- **Telegram / Messenger / Instagram Untouched:** Channel code for Messenger, Instagram, Telegram, Gmail, M365, and Slack was intentionally untouched per Phase 1 scope (note: Instagram webhook hardening from `CUSTOMER_CHANNELS_PAGE_FUNCTIONAL_AUDIT.md` `SEC-03` remains scoped to its later phase).

---

## 8. Test Cases & Verification Results

### 8.1 Phase 1 Dedicated Test Suite (`tests/test_phase1_whatsapp_security.php`)
Command: `docker exec ai-chatbot-php-1 php -d display_errors=1 tests/test_phase1_whatsapp_security.php`  
Result: **24/24 PASSED (0 FAILED, 0 BLOCKED)**

- **Config & Credential Preservation (12 checks):** isolated tenant setup; reject missing `access_token` (`422`) & missing `phone_number_id` (`422`); create valid integration (`200`); verify AES-256-GCM `enc:v1:` at rest and `webhook_secret IS NULL`; verify masked GET `/api/channels/config.php` & `/api/channels/whatsapp/status.php` with zero plaintext leaks; edit omitting tokens reassigns `bot_id` while preserving `access_token`, `verify_token`, and existing `degraded` health metadata; edit sending `verify_token: ""` preserves `verify_token` without random rotation; replace `verify_token` updates GET hub challenge while preserving `access_token`; replace `access_token` clears stale health while preserving `verify_token`; reject cross-org `integration_id` (`403`) & cross-org `bot_id` (`403`); Telegram save & edit credential preservation regression.
- **App Secret Precedence & HMAC Security (12 checks):** `META_APP_SECRET` precedence over `credentials.app_secret` & `verify_token` + empty body rejection; `WHATSAPP_APP_SECRET` precedence when `META_APP_SECRET` unset; conflicting env secrets rejected as ambiguous; no non-prod bypass / fail-closed on missing secret or `verify_token`; HTTP `400` empty body; `401` missing signature; `401`/`403` malformed signature formats (`sha1=...`, `sha256=deadbeef`, `sha256=z*64`); `403` on `verify_token` used as POST HMAC; malformed JSON rejected `403` before parse on bad sig and `400` after valid HMAC; unsupported object rejected `403` before object check; valid `META_APP_SECRET` event queued -> duplicate ignored -> worker completed reply.

### 8.2 Regression Suites & Lint Verification

| Suite / Check | Exact Command | Result |
|---|---|---|
| JS & PHP Syntax Lint | `node --check public/dashboard/channels/js/channels.js` + `php -l` on all 6 modified/added PHP files | **PASS** (0 syntax errors) |
| Stage 1 Shared Foundation | `docker exec ai-chatbot-php-1 php tests/test_stage1_multichannel_foundation.php` | **46/46 PASS** |
| Stage 1 Runtime Acceptance | `docker exec ai-chatbot-php-1 php tests/test_stage1_runtime_acceptance.php` | **24/24 PASS** |
| Stage 3.1.1 Remediation (Messenger + Telegram) | `docker exec ai-chatbot-php-1 php tests/test_stage3_1_1_remediation.php` | **32/32 PASS** |
| Stage 3.1.2 Telegram Webhook | `docker exec ai-chatbot-php-1 php tests/test_stage3_1_2_telegram_webhook.php` | **8/8 PASS** *(1 live `api.telegram.org` error check + 7 mocked/HTTP)* |
| Stage 2 Instagram Direct | `docker exec ai-chatbot-php-1 php tests/test_stage2_instagram_direct.php` | **29 PASS, 0 FAIL, 1 BLOCKED** *(live Meta creds)* |
| Stage 3.1 Facebook Messenger | `docker exec ai-chatbot-php-1 php tests/test_stage3_1_facebook_messenger.php` | **30 PASS, 0 FAIL, 1 BLOCKED** *(live Meta creds)* |
| Legacy Omnichannel Suite (20 tests) | Isolated temp org/user seeded via PHP CLI -> `node tests/test_omnichannel_suite.js` against `http://127.0.0.1:8080` -> cleaned up | **20/20 PASS** |
| Container Logs Check | `docker logs ai-chatbot-php-1 --since 15m` filtered for errors/secrets/signatures | **PASS** (0 new errors, 0 leaked secrets/signatures) |

---

## 9. Database & Environment Integrity Confirmation

- **Live Database Records Intact (verified post-tests):** `channel_integrations = 14` (`whatsapp = 10`, `telegram = 4`), `channel_webhook_events = 36`, `channel_jobs = 36`. All temporary QA tenants, integrations, webhook events, jobs, bots, conversations, users, and sessions were cleaned up automatically.
- **Unmodified Config & Credentials:** `.env`, `.env.example`, production Docker configs, Meta/Telegram/Email credentials, and `admin/` / `/admcp` were never altered, and zero plaintext secrets appear in source files, tests, logs, or API responses.

---

## 10. Manual Actions Remaining (If Applicable Before Production Rollout)

- Verify in Meta App Dashboard → WhatsApp → Configuration that webhook callback URL `/api/channels/whatsapp/webhook.php` corresponds to the Meta App whose App Secret matches `META_APP_SECRET` (or configure `WHATSAPP_APP_SECRET` equal to it if a separate Meta App is used).
- *(Out of Phase 1 Scope)* Proceed only upon explicit approval to Phase 2+ remediation items from `docs/CUSTOMER_CHANNELS_PAGE_FUNCTIONAL_AUDIT.md`.
