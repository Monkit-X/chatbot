# Phase 3 — Security Hardening Report (`SEC-01`, `SEC-03`, `SEC-04`, `SEC-05`, `SEC-07`)

**Project:** Monk IT X AI Chatbot SaaS  
**Repository:** `D:\projects\ai-chatbot`  
**Reference Audit:** `docs/CUSTOMER_CHANNELS_PAGE_FUNCTIONAL_AUDIT.md` (`SEC-01`, `SEC-03`, `SEC-04`, `SEC-05`, `SEC-07`)  
**Status:** Complete — All 5 Security Findings Fixed & Verified (`12/12 PASSED`); Legacy Omnichannel Test 16 Aligned & Passing (`20/20 PASSED`); External Live Meta Checks Marked `BLOCKED`; Linux Container Runtime Re-Execution (`test_stage1_runtime_acceptance.php` `#7/#12/#18/#19`) Marked `BLOCKED` on Windows Docker Desktop CLI Pipe Hang

---

## 1. Executive Summary

Phase 3 addressed the five approved security hardening findings (`SEC-01`, `SEC-03`, `SEC-04`, `SEC-05`, `SEC-07`) without modifying unrelated features, `admin/` / `/admcp`, `.env` / `.env.example`, or database schemas:

- **SEC-01 (Preview-Site SSRF):** Replaced `gethostbyname()` + `CURLOPT_FOLLOWLOCATION => true` in `public/api/channels/widget/preview-site.php` with `App\Security\PreviewUrlGuard`, adding strict scheme/userinfo/port filtering, multi-record DNS (`A`/`AAAA`) public-IP validation across IPv4 and IPv6 CIDRs, `CURLOPT_RESOLVE` IP pinning, manual per-hop redirect validation (max 3 hops), tight timeouts, 64 KB response caps, and generic error messages.
- **SEC-03 (Instagram Webhook HMAC):** Hardened `InstagramAdapter` and `public/api/channels/instagram/webhook.php` to match WhatsApp Phase 1 and Messenger Stage 3.1.1: pre-parse raw-body `X-Hub-Signature-256` HMAC-SHA256 verification, strict `META_APP_SECRET` precedence (`ambiguous` conflict detection, zero `verify_token`/`webhook_secret` fallback), fail-closed behavior with zero unsigned bypasses, and unchanged GET challenge verification.
- **SEC-04 (Forms API Exception Leakage):** Added `ini_set('display_errors', '0')` across `public/api/forms/{index,save,versions,submit}.php`, eliminated `undefined array key` warnings in `LeadCaptureService::captureLead()`, and verified all validation, authorization, and unexpected exception paths return generic structured JSON with proper HTTP codes (`400`/`401`/`403`/`404`/`422`/`500`) and zero SQL/path/stack leaks.
- **SEC-05 (Telegram Webhook Security):** Removed query-string token acceptance (`$_GET['token']`) and raw `bot_token` webhook authentication; `public/api/channels/telegram/webhook.php` now authenticates `X-Telegram-Bot-Api-Secret-Token` via constant-time `TelegramService::resolveIntegrationBySecretToken()` **before** reading or parsing JSON payloads; `public/api/channels/config.php` rejects `?token=` in `webhook_url` and enforces URL-safe `secret_token` generation. Confirmed all 4 existing active Telegram integrations (`id=16, 19, 21, 294`) already store encrypted `webhook_secret`.
- **SEC-07 (UTC Timezone Consistency):** Configured `Database::getConnection()` to set MySQL session `time_zone = '+00:00'`, standardized `UTC_TIMESTAMP()` / `gmdate()` across channel, OAuth state, queue, webhook ledger, email mailbox, and lead-dedup SQL operations (preserving existing DB schemas/contracts), and updated display-layer `formatDateTime()` in `public/dashboard/channels/js/channels.js` and `public/dashboard/leads/js/leads.js` to append `'Z'` to naive SQL timestamps prior to browser local-timezone rendering.

---

## 2. Initial `git status` & Preserved Changes

Before Phase 3 edits began, `git status --short` recorded only Phase 1 and Phase 2 work, all of which were preserved intact without reset/checkout/revert:
- Modified (Phase 1 & 2): `app/Services/Channels/Adapters/WhatsAppAdapter.php`, `app/Services/Channels/ChannelIntegrationService.php`, `public/api/channels/config.php`, `public/api/channels/whatsapp/status.php`, `public/api/channels/whatsapp/webhook.php`, `public/api/forms/{index,save,submit,versions}.php`, `public/api/leads/assign/index.php`, `public/api/submit-lead.php`, `public/api/widget/config.php`, `public/dashboard/channels/{index.html,js/channels.js}`, `public/widget.js`, `tests/test_stage1_multichannel_foundation.php`, `tests/test_stage1_runtime_acceptance.php`.
- Untracked (Phase 1 & 2): `app/Services/LeadCaptureService.php`, `docs/CUSTOMER_CHANNELS_PAGE_FUNCTIONAL_AUDIT.md`, `docs/PHASE_1_WHATSAPP_SECURITY_REMEDIATION_REPORT.md`, `docs/PHASE_2_LEAD_CAPTURE_FORMS_REMEDIATION_REPORT.md`, `tests/test_phase1_whatsapp_security.php`, `tests/test_phase2_lead_capture_forms.php`.

All Phase 1 WhatsApp behavior, `admin/`, `/admcp`, `.env`, `.env.example`, and Qdrant KB data remain untouched.

---

## 3. Root Causes Per Finding

1. **SEC-01 (`public/api/channels/widget/preview-site.php`):** Auto-prepended `https://` when scheme didn't match `^https?://` (turning `file://` into `https://file://...`), checked only a single `gethostbyname()` IPv4 address without `CURLOPT_RESOLVE` IP pinning, enabled `CURLOPT_FOLLOWLOCATION => true` across up to 3 redirects without validating redirect targets, lacked explicit protocol/port/response-size limits, and leaked raw `$err` strings.
2. **SEC-03 (`public/api/channels/instagram/webhook.php`, `InstagramAdapter.php`):** Called `json_decode($raw, true)` before HMAC validation, returned HTTP `200 ignored` for malformed JSON or non-`instagram` objects when `META_APP_SECRET` was empty, and merged `[$credsSecret, $envSecret, $webhookSecret]` inside `InstagramAdapter::verifyWebhookSignature()`—allowing `webhook_secret`/`verify_token` fallback and non-authoritative credential overrides.
3. **SEC-04 (`public/api/forms/*.php`, `LeadCaptureService.php`):** Originally exposed `$e->getMessage()` in `forms/submit.php` catch blocks; additionally lacked `ini_set('display_errors', '0')` hardening and had optional key PHP warnings when `email`/`phone` keys were absent in `LeadCaptureService::captureLead()`.
4. **SEC-05 (`public/api/channels/telegram/webhook.php`, `TelegramService.php`, `config.php`):** Parsed `$payload` (`json_decode` + `TelegramService::parseUpdate`) before checking auth (returning `200 ok:true` for unauthenticated empty updates), accepted `$_GET['token']` in URL query strings, matched `$storedBotToken` in `resolveIntegrationByToken()`, and allowed `?token=` in client-supplied Telegram `webhook_url`.
5. **SEC-07 (`OAuthStateService.php`, `ChannelQueueService.php`, `ChannelWebhookEventService.php`, `ChannelIntegrationService.php`, `LeadCaptureService.php`, `channels.js`, `leads.js`, etc.):** Mixed UTC `gmdate()`/`UTC_TIMESTAMP()` writes with MySQL `NOW()`/`CURRENT_TIMESTAMP` cleanup and comparison expressions (`OAuthStateService` lines `45`/`107`, `ChannelQueueService` lines `255`/`370`, `LeadCaptureService` line `168`), lacked `+00:00` PDO session initialization, and parsed naive SQL timestamps in frontend JS `formatDateTime()` without `'Z'`.

---

## 4. Files Created / Modified & Why

| File | Action | Finding(s) | Purpose / Change |
|---|---|---|---|
| `app/Security/PreviewUrlGuard.php` | **Created** | `SEC-01` | Validates URL schemes/ports/userinfo, resolves A+AAAA DNS before connecting, enforces IPv4/IPv6 CIDR blocks, pins IPs via `CURLOPT_RESOLVE`, executes manual hop-by-hop redirects (max 3), caps timeouts & response size (64 KB). |
| `public/api/channels/widget/preview-site.php` | **Modified** | `SEC-01` | Delegates preview URL checks to `PreviewUrlGuard::inspectUrl()`, sets `ini_set('display_errors', '0')`, returns generic error messages. |
| `app/Services/Channels/Adapters/InstagramAdapter.php` | **Modified** | `SEC-03` | Adds `resolveAppSecret()` (`META_APP_SECRET` authoritative, `INSTAGRAM_APP_SECRET` conflict detection, explicit `credentials.app_secret` fallback only when env unset, never `verify_token`/`webhook_secret`); enforces empty-body & constant-time HMAC checks. |
| `public/api/channels/instagram/webhook.php` | **Modified** | `SEC-03` | Enforces empty-body `400`, missing/malformed signature `401`, conflicting env secret `403`, raw-body HMAC verification BEFORE `json_decode()`, and zero unsigned bypasses while preserving GET verification. |
| `public/api/forms/index.php` | **Modified** | `SEC-04` | Adds `ini_set('display_errors', '0')`; verified safe JSON/HTTP error responses. |
| `public/api/forms/save.php` | **Modified** | `SEC-04`, `SEC-07` | Adds `ini_set('display_errors', '0')` and updates `updated_at = UTC_TIMESTAMP()`. |
| `public/api/forms/versions.php` | **Modified** | `SEC-04` | Adds `ini_set('display_errors', '0')`; verified safe JSON/HTTP error responses. |
| `public/api/forms/submit.php` | **Modified** | `SEC-04` | Adds `ini_set('display_errors', '0')`; verified safe validation and generic `500` responses. |
| `app/Services/LeadCaptureService.php` | **Modified** | `SEC-04`, `SEC-07` | Prevents undefined-key warnings (`isset` guards) and standardizes `lead_form_submissions.created_at` insert + 45s replay query to `UTC_TIMESTAMP()`. |
| `app/Services/TelegramService.php` | **Modified** | `SEC-05` | Adds `resolveIntegrationBySecretToken()` strictly matching `credentials.secret_token` or `webhook_secret` in constant time (`hash_equals`); keeps internal `handleUpdate()` wrapper without allowing HTTP webhooks to accept `bot_token`. |
| `public/api/channels/telegram/webhook.php` | **Modified** | `SEC-05` | Authenticates `X-Telegram-Bot-Api-Secret-Token` via `resolveIntegrationBySecretToken()` strictly BEFORE reading/parsing body (`401`/`403`), removes `$_GET['token']`, adds `ini_set('display_errors', '0')`, returns `400` on invalid JSON and scrubbed `500` on unexpected errors. |
| `public/api/channels/config.php` | **Modified** | `SEC-05` | Rejects Telegram `webhook_url` containing `?token=` / `bot_token` (`422`), validates `secret_token` (`^[A-Za-z0-9_-]{1,256}$`), and generates 48-char hex secrets cleanly without changing WhatsApp/Messenger flows. |
| `app/Database/Database.php` | **Modified** | `SEC-07` | Executes `SET time_zone = '+00:00'` on PDO connection initialization so MySQL session & default `TIMESTAMP` behaviors stay UTC regardless of host timezone. |
| `app/Services/Channels/OAuthStateService.php` | **Modified** | `SEC-07` | Standardizes expired state purge (`expires_at < UTC_TIMESTAMP()`) and consumption (`consumed_at = UTC_TIMESTAMP()`). |
| `app/Services/Channels/ChannelQueueService.php` | **Modified** | `SEC-07` | Standardizes `completed_at = UTC_TIMESTAMP()` and `getHealthStats()` stuck lock check to `DATE_SUB(UTC_TIMESTAMP(), ...)`. |
| `app/Services/Channels/ChannelWebhookEventService.php` | **Modified** | `SEC-07` | Standardizes `processed_at = UTC_TIMESTAMP()` in `markProcessed()` and `markIgnored()`. |
| `app/Services/Channels/ChannelIntegrationService.php` | **Modified** | `SEC-07` | Standardizes `updated_at = UTC_TIMESTAMP()`, `last_event_at = UTC_TIMESTAMP()`, and `last_health_check_at = UTC_TIMESTAMP()`. |
| `app/Services/Channels/ChannelPipelineService.php` | **Modified** | `SEC-07` | Standardizes conversation `updated_at = UTC_TIMESTAMP()`. |
| `app/Services/Channels/ChannelEmailMailboxService.php` | **Modified** | `SEC-07` | Standardizes `updated_at = UTC_TIMESTAMP()`. |
| `app/Services/Channels/GoogleEmailOAuthService.php` | **Modified** | `SEC-07` | Standardizes `updated_at = UTC_TIMESTAMP()`. |
| `app/Services/Channels/MicrosoftEmailOAuthService.php` | **Modified** | `SEC-07` | Standardizes `updated_at = UTC_TIMESTAMP()`. |
| `public/api/channels/messenger/status.php` | **Modified** | `SEC-07` | Standardizes `updated_at = UTC_TIMESTAMP()`. |
| `public/dashboard/channels/js/channels.js` | **Modified** | `SEC-07` | Normalizes SQL UTC timestamp strings with `'Z'` inside `formatDateTime()` before browser `.toLocaleString()` conversion. |
| `public/dashboard/leads/js/leads.js` | **Modified** | `SEC-07` | Normalizes SQL UTC timestamp strings with `'Z'` inside `formatDateTime()` before browser `.toLocaleString()` conversion. |
| `tests/test_stage2_instagram_direct.php` | **Updated** | `SEC-03` | Updated webhook test signatures to use authoritative `META_APP_SECRET` when configured (matching `test_stage3_1_facebook_messenger.php`), restored `META_APP_ID`/`META_APP_SECRET` after mocked unit section, and added `$legacyRejected` check proving `credentials.app_secret` cannot override `META_APP_SECRET`. |
| `tests/test_omnichannel_suite.js` | **Updated** | `SEC-05` | Updated Test 11/16 to pass `secret_token` on Telegram save, verify `secret_token` masking, assert HTTP `401` (missing header) and `403` (invalid secret) before payload parsing, and assert `200` on authenticated non-message updates (`X-Telegram-Bot-Api-Secret-Token`). |
| `tests/test_phase3_security_hardening.php` | **Created** | All 5 | Comprehensive 12-check verification suite covering `SEC-01`, `SEC-03`, `SEC-04`, `SEC-05`, and `SEC-07`. |

---

## 5. Before / After Security Behavior & Telegram Migration Guidance

- **SEC-01 (Preview Site):** Before: `https://attacker.tld/redir -> 302 http://127.0.0.1/` or `http://169.254.169.254/` was followed silently by libcurl; `file:///etc/passwd` became `https://file:///etc/passwd`. After: explicit non-HTTP(S) schemes return `400`; DNS is checked before every hop (`CURLOPT_RESOLVE` pinned); redirects to private/loopback/CGNAT/link-local/IPv6 internal CIDRs or >3 hops abort safely with generic messages.
- **SEC-03 (Instagram Webhook):** Before: JSON decoded before signature check; non-`instagram` / invalid JSON returned `200 ignored` when env secret was unset; `webhook_secret`/`verify_token` could verify POST HMACs. After: empty body (`400`), missing/malformed signature (`401`), conflicting secrets (`403`), and invalid raw-body HMAC (`403`) fail closed **before** JSON parsing; GET challenge unchanged.
- **SEC-04 (Forms API):** Before: raw PHP warnings/exception risk if PHP `display_errors` enabled; `LeadCaptureService` raised PHP notices when optional `email`/`phone` array keys were omitted. After: `display_errors=0` enforced per endpoint; zero warnings; all `400`/`401`/`403`/`404`/`422`/`500` responses return generic safe JSON.
- **SEC-05 (Telegram Webhook):** Before: payload decoded before auth, `?token=` query string accepted, `bot_token` accepted as webhook credential. After: `X-Telegram-Bot-Api-Secret-Token` validated first before reading body (`401` missing, `403` wrong or `bot_token`-as-secret), `?token=` rejected (`401` when header absent, `422` if submitted in `config.php` `webhook_url`).
  - **Existing Integration Migration Check:** Inspected all 4 active Telegram rows (`id=16, 19, 21, 294`) in MySQL (`bot_token` + `webhook_secret` present; **4/4 already have encrypted `webhook_secret`**). For any external integration whose Telegram Bot API `setWebhook` was registered prior to `secret_token` support without an active header secret, open **Dashboard → Channels → Telegram** and click **Save Configuration** (preserving stored token) to re-run `setWebhook` with `secret_token` and clean URL `/api/channels/telegram/webhook.php`.
- **SEC-07 (UTC Consistency):** Before: `NOW()` / `CURRENT_TIMESTAMP` mixed with `UTC_TIMESTAMP()` / `gmdate()`; browser `formatDateTime()` parsed UTC SQL strings as local time. After: DB connection uses `+00:00`, backend comparisons/updates use `UTC_TIMESTAMP()`, and frontend `formatDateTime()` converts UTC → user local timezone (`"2026-12-15 09:00:00"` -> `"2026-12-15T09:00:00.000Z" -> "15 Dec 2026, 02:30 pm"` verified in Node).

---

## 6. Exact Phase 3 Test & Lint Results

All Phase 3 code changes were linted and verified cleanly after the final edit:

- **PHP Syntax Lint (`C:\xampp\php\php.exe -l`):** `0` syntax errors across all 23 modified/created PHP files (including `tests/test_phase3_security_hardening.php` and `tests/test_stage2_instagram_direct.php`).
- **JS Syntax Check (`node --check`):** `channels.js` exit `0`, `leads.js` exit `0`.
- **`tests/test_phase3_security_hardening.php` — `12/12 PASSED` (exit `0`, zero PHP warnings):**
  1. `[PASS]` SEC-01: Valid public URL succeeds and reports `embeddable=true`
  2. `[PASS]` SEC-01: Localhost, private IPv4/IPv6, metadata, CGNAT, and mixed-DNS targets rejected before connecting
  3. `[PASS]` SEC-01: Non-HTTP(S) schemes, userinfo, and disallowed ports rejected with `400` before connecting
  4. `[PASS]` SEC-01: Redirect-to-private (hop 1 & hop 2) and >3 redirect hops blocked cleanly
  5. `[PASS]` SEC-01: Timeout/oversized handled generically + live `preview-site.php` enforces auth (`401`), private-IP block, and scheme rejection (`400`)
  6. `[PASS]` SEC-03: `InstagramAdapter` verifies raw-body HMAC fail-closed and rejects `verify_token`, conflicting secrets, and missing secrets
  7. `[PASS]` SEC-03: Live `instagram/webhook.php` verifies HMAC BEFORE JSON parsing, fails closed on bad/missing signatures, and keeps GET challenge working
  8. `[PASS]` SEC-04: Forms endpoints suppress `display_errors`, never echo raw exceptions/traces, and return clean JSON errors with proper HTTP status
  9. `[PASS]` SEC-05: `config.php` rejects `?token=` in Telegram webhook URL & webhook authenticates `X-Telegram-Bot-Api-Secret-Token` pre-parse
  10. `[PASS]` SEC-05: Telegram webhook preserves strict org/bot isolation and exposes zero secrets in URLs/responses
  11. `[PASS]` SEC-07: Database session uses `+00:00` and `OAuthState`/`ChannelQueue`/`LeadCapture` UTC comparisons remain accurate even on `+05:30` session
  12. `[PASS]` SEC-07: Frontend presentation-layer `formatDateTime()` normalizes UTC SQL strings with `Z` before browser timezone conversion

---

## 7. Final Regression Verification Matrix

Executed after all Phase 3 edits and the `tests/test_omnichannel_suite.js` Test 16 update against live Nginx + PHP-FPM 8.3.37 (`http://127.0.0.1:8080`), MySQL (`127.0.0.1:3306`), Redis (`127.0.0.1:6379`), Qdrant (`127.0.0.1:6333`), and Ollama (`127.0.0.1:11434`):

| Suite | PASS | FAIL | BLOCKED | NOT RUN | Notes |
|---|---:|---:|---:|---:|---|
| `tests/test_phase3_security_hardening.php` | 12 | 0 | 0 | 0 | Exit `0`, all 5 findings verified |
| `tests/test_phase1_whatsapp_security.php` | 24 | 0 | 0 | 0 | Exit `0` |
| `tests/test_phase2_lead_capture_forms.php` | 15 | 0 | 0 | 0 | Exit `0` (after clearing gateway `submit_form` IP rate-limit bucket used across repeated test runs) |
| `tests/test_stage3_1_2_telegram_webhook.php` | 8 | 0 | 0 | 0 | Exit `0` |
| `tests/test_stage2_instagram_direct.php` | 29 | 0 | 1 | 0 | Exit `0`; Check `#2` `BLOCKED` (external Meta App credentials rejected: `Invalid Client ID`) |
| `tests/test_stage3_1_facebook_messenger.php` | 30 | 0 | 1 | 0 | Exit `0`; Check `#2` `BLOCKED` (external Meta App credentials rejected: `Invalid Client ID`) |
| `tests/test_stage1_multichannel_foundation.php` | 46 | 0 | 0 | 0 | Exit `0` |
| `tests/test_stage3_1_1_remediation.php` | 32 | 0 | 0 | 0 | Exit `0` |
| `tests/test_omnichannel_suite.js` | 20 | 0 | 0 | 0 | Exit `0` (`OMNI_EXIT=0`, `node --check` passed); Test 16 now validates `401` missing header, `403` bad secret, and `200` authenticated empty update |
| `tests/test_stage1_runtime_acceptance.php` *(Windows host)* | 20 | 4 | 0 | 0 | Host Windows `cmd.exe` run: checks `#7, #12, #18, #19` fail strictly due to POSIX shell syntax (`ps -p`, `kill -TERM`, `REDIS_HOST=... php ...`) |
| `tests/test_stage1_runtime_acceptance.php` *(Linux container `ai-chatbot-php-1`)* | 0 | 0 | 24 | 24 | **BLOCKED / NOT RUN inside container:** Windows `docker exec ai-chatbot-php-1` hung past 6s timeout on `npipe:////./pipe/dockerDesktopLinuxEngine` and `npipe:////./pipe/docker_engine` (pipes exist, Docker Desktop proxy unresponsive) |

---

## 8. Environment & Database Safety Confirmation

- Verified zero edits to `.env`, `.env.example`, Dockerfiles, `admin/`, or `/admcp`.
- Zero schema migrations applied (`SEC-07` achieved strictly via PDO session timezone + `UTC_TIMESTAMP()` / `gmdate()`).
- Pre- and post-test table counts matched identically (`CLEANED`):
  - `lead_forms = 4`
  - `lead_form_versions = 8`
  - `lead_form_submissions = 4`
  - `leads = 41`
  - `channel_integrations = 14` (`10` WhatsApp, `4` Telegram)
  - `channel_webhook_events = 36`
  - `channel_jobs = 36`

---

## 9. Remaining Risks, Blocked Live Tests & Manual Staging Actions

1. **Docker Desktop CLI Pipe Blocker (`tests/test_stage1_runtime_acceptance.php` `#7, #12, #18, #19`):** Although all 6 containers (`nginx`, `php-fpm`, `mysql`, `redis`, `qdrant`, `ollama`) are running and serving on loopback ports, `docker exec ai-chatbot-php-1 ...` hangs on Windows (`npipe:////./pipe/dockerDesktopLinuxEngine` / `docker_engine`), blocking Linux-container execution of `test_stage1_runtime_acceptance.php`. Restart Docker Desktop on Windows and run `docker exec ai-chatbot-php-1 php tests/test_stage1_runtime_acceptance.php` inside the Linux container to verify checks `#7, #12, #18, #19`.
2. **Blocked Live Meta Provider Checks (`BLOCKED`):** Check `#2` in both `test_stage2_instagram_direct.php` and `test_stage3_1_facebook_messenger.php` remains blocked until valid live Meta App credentials (`META_APP_ID` / `META_APP_SECRET`) and a public HTTPS webhook URL are configured in staging.
3. **Legacy `test_phase6_crm_integrations.js` Note:** Older `tests/test_phase6_crm_integrations.js` Telegram webhook `?token=` cases were not modified (out of Phase 3 scope); if re-used later, update them to pass `X-Telegram-Bot-Api-Secret-Token`.
4. **Live Public-Site Preview & Browser QA:** `PreviewUrlGuard` redirect/timeout/oversize behavior was verified via deterministic unit harness + live private/bad-scheme HTTP rejection against `preview-site.php`; confirm one live public customer URL (e.g., `https://example.com`) in Dashboard → Channels → Website Widget contextual preview and confirm displayed local timestamps in Channels/Leads tables in a browser.

---

## 10. Final Acceptance Recommendation

**Accept Phase 3 (`SEC-01`, `SEC-03`, `SEC-04`, `SEC-05`, `SEC-07`)** at the security implementation and regression verification level:
- **9 of 10 suites pass completely with `0 FAIL`** (`test_phase3_security_hardening` `12/12`, `test_phase1_whatsapp_security` `24/24`, `test_phase2_lead_capture_forms` `15/15`, `test_stage3_1_2_telegram_webhook` `8/8`, `test_stage1_multichannel_foundation` `46/46`, `test_stage3_1_1_remediation` `32/32`, `test_omnichannel_suite.js` `20/20`, `test_stage2_instagram_direct` `29 PASS / 1 BLOCKED`, `test_stage3_1_facebook_messenger` `30 PASS / 1 BLOCKED`).
- Only container-CLI execution of `test_stage1_runtime_acceptance.php` (`#7, #12, #18, #19`) remains **BLOCKED** by the host Windows Docker Desktop named-pipe hang (`20 PASS / 4 Windows-shell FAIL` outside container), and live Meta Graph API checks remain **BLOCKED** pending valid live Meta credentials. Restart Docker Desktop to re-run `test_stage1_runtime_acceptance.php` inside `ai-chatbot-php-1` before starting Phase 4.
