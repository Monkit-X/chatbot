# Phase 4 — Stage 4: OAuth Refresh & Webhook Renewal Hardening Report

**Project:** Monk IT X AI Chatbot SaaS  
**Workspace:** `D:\projects\ai-chatbot`  
**Stage Executed:** Phase 4 Stage 4 — G5 (OAuth Refresh Reliability) & G6 (Gmail & Microsoft Webhook Renewal Hardening)  
**Verification Date:** `2026-12-17` (UTC)

---

## A. Scope and Authorization

This implementation covers **Phase 4 Stage 4 (`G5` and `G6`) ONLY** under explicit user authorization:
- **G5 — OAuth Refresh Reliability:** Resolved the `GET_LOCK(..., 5)` lock-timeout race in `GoogleEmailOAuthService` and `MicrosoftEmailOAuthService`, introduced the shared validated `OAUTH_REFRESH_BUFFER_SECONDS` policy, and added bounded per-integration OAuth refresh failure cooldowns with transient vs permanent classification.
- **G6 — Webhook Subscription Renewal Reliability:** Added deterministic per-mailbox advisory locks, bounded failure cooldowns with `Retry-After` support, accurate expiry/missing/active/expired/in-progress/failed/permanent state classification, strict provider expiration validation, zero duplicate Graph subscription creation on transient errors, and secret-safe sanitization in both `GmailAdapter` and `MicrosoftEmailAdapter`.
- **Excluded (Stage 5 / Unapproved):** Zero Stage 5 (`G7`) `/api/health.php` redesign, zero monitoring UI changes, zero schema migrations, and zero `.env` / `.env.example` modifications.

---

## B. Existing OAuth and Renewal Architecture

Prior to Stage 4:
- `GoogleEmailOAuthService::refreshAccessToken()` and `MicrosoftEmailOAuthService::refreshAccessToken()` called `$pdo->query("SELECT GET_LOCK(..., 5)")`, ignored `0` (timeout) / `NULL` (error) return values, and fell straight through to HTTP `POST /token`.
- Refresh thresholds were inconsistent across files (`120s` in `GoogleEmailOAuthService::ensureValidAccessToken()`, `180s` in `MicrosoftEmailOAuthService::ensureValidAccessToken()` and inside-lock re-reads, `600s` in `refresh_after_at`, and `INTERVAL 15 MINUTE` in `ChannelMaintenanceService` SQL).
- Neither `GoogleEmailOAuthService`/`MicrosoftEmailOAuthService` nor `GmailAdapter::renewPushSubscription()` / `MicrosoftEmailAdapter::renewPushSubscription()` enforced per-integration or per-mailbox cooldown backoffs on repeated transient outages, and `GmailAdapter` / `MicrosoftEmailAdapter` lacked per-mailbox advisory locks and invented fallback expiration timestamps when 2xx provider responses omitted valid expirations.

---

## C. G5 Changes — OAuth Refresh Reliability

Implemented centrally in [EmailOAuthRenewalPolicy.php](file:///d:/projects/ai-chatbot/app/Services/Channels/EmailOAuthRenewalPolicy.php) and wired into [GoogleEmailOAuthService.php](file:///d:/projects/ai-chatbot/app/Services/Channels/GoogleEmailOAuthService.php), [MicrosoftEmailOAuthService.php](file:///d:/projects/ai-chatbot/app/Services/Channels/MicrosoftEmailOAuthService.php), and [ChannelMaintenanceService.php](file:///d:/projects/ai-chatbot/app/Services/Channels/ChannelMaintenanceService.php):

- **Lock Behavior (`acquireAdvisoryLock` / `releaseAdvisoryLock`):**
  - Lock names remain `gm_refresh_<integration_id>` (Google) and `ms_refresh_<integration_id>` (Microsoft).
  - Explicit 3-way result handling: `'acquired'` (`1`), `'timeout'` (`0`), `'error'` (`NULL` or `Throwable`, detecting DB connection loss via `Database::isConnectionLoss()`).
  - Lock is released strictly in `finally` only by the session that acquired it (`timeout` / `error` callers never execute `RELEASE_LOCK`).
- **Timeout & Error Behavior (No Provider Race):**
  - On `'error'`: immediately returns `['ok' => false, 'lock_error' => true, 'retryable' => true]` with zero external HTTP calls.
  - On `'timeout'`: reloads `channel_integrations` via `ChannelIntegrationService::findForOrganization()`. If `health_status !== 'token_expired'` and a sibling wrote a valid `access_token` with `token_expires_at > time() + $buffer`, reuses it (`reused_after_lock_timeout: true`); otherwise returns `['ok' => false, 'lock_timeout' => true, 'retryable' => ...]` without issuing any provider HTTP request or reusing an expired token.
- **Shared Refresh Buffer (`OAUTH_REFRESH_BUFFER_SECONDS`):**
  - Default: `300` seconds (5 minutes), balancing `120s`/`180s` request-time buffers against hourly access-token lifetimes without excessive refreshes.
  - Validated range: positive integers `[60..1800]`. Invalid values (strings, `<= 0`, `< 60`, `> 1800`, booleans/null) log a sanitized warning and safely fall back to `300s`.
  - Applied uniformly across Google & Microsoft `exchangeAuthorizationCode()`, `refreshAccessToken()`, `ensureValidAccessToken()`, and `ChannelMaintenanceService` SQL refresh queries.
- **Per-Integration Cooldown Policy & Classification:**
  - Stored atomically in MySQL `system_settings` (`group_name = 'runtime'`) under `runtime.oauth_refresh_state.<provider>.<integration_id>`.
  - Bounds: `30s` minimum doubling exponentially up to `900s` (15 minutes) max; `Retry-After` honored up to `3600s`.
  - **Permanent (`permanent_failed`, `next_retry_at = null`):** `invalid_grant`, `unauthorized_client`, `invalid_client`, `interaction_required`, `consent_required`, `unsupported_grant_type`, HTTP `401`/`403`, and Microsoft `AADSTS50173`/`70008`/`700082`/`65001`/`700016`/`7000215`/`9002313`. Marks `health_status = 'token_expired'` where auth/consent expired and halts background calls until user reconnects.
  - **Transient:** HTTP `0`, `408`, `429`, `500..599`, and `temporarily_unavailable` / `server_error` / `slow_down`. Activates per-integration exponential cooldown without blocking other integrations.
  - Success clears cooldown cleanly via `persistRefreshedCredentials()`, and disconnect (`DELETE`) / OAuth reconnect (`upsertMailbox`) clears stale states cleanly.

---

## D. G6 Changes — Webhook Subscription Renewal Hardening

Implemented in [GmailAdapter.php](file:///d:/projects/ai-chatbot/app/Services/Channels/Adapters/GmailAdapter.php), [MicrosoftEmailAdapter.php](file:///d:/projects/ai-chatbot/app/Services/Channels/Adapters/MicrosoftEmailAdapter.php), and [ChannelEmailMailboxService.php](file:///d:/projects/ai-chatbot/app/Services/Channels/ChannelEmailMailboxService.php):

- **Gmail Per-Mailbox Locks (`gm_watch_<sha256_prefix_32>`):**
  - Scoped to deterministic hash of `organization_id:mailbox_id` (no raw emails or tokens in lock names), acquired non-blocking (`timeout = 0`) before topic/OAuth/HTTP, released in `finally` only by owner. Blocking/busy calls return `lock_busy: true` without invoking `/users/me/watch` or marking the mailbox unhealthy.
- **Gmail Renewal Cooldown & Expiry Classification:**
  - Persisted under `runtime.email_renewal_state.gmail.<mailbox_id>` (`60s` min .. `3600s` 1h max; honors `Retry-After`).
  - `GmailAdapter::classifyWatchState()` accurately classifies `active`, `expiring` (`<= 36h`), `expired`, `missing`, `renewal_in_progress`, `renewal_failed`, and `permanent_failed`.
  - Strict positive future millisecond `expiration` validation on `/users/me/watch` responses: missing or malformed `expiration` values fail safely without inventing a 7-day timestamp or marking the watch healthy.
- **Microsoft Graph Per-Mailbox Locks (`ms_sub_<sha256_prefix_32>`):**
  - Deterministic non-blocking per-mailbox advisory lock released in `finally`; concurrent/busy calls return `lock_busy: true` cleanly while unrelated Microsoft mailboxes renew independently.
- **Microsoft Renewal Cooldown & Expiry Classification:**
  - Persisted under `runtime.email_renewal_state.microsoft.<mailbox_id>` (`60s` min .. `3600s` 1h max; `Retry-After` honored on `429`).
  - `MicrosoftEmailAdapter::classifySubscriptionState()` classifies `active`, `expiring` (`<= 24h`), `expired`, `missing`, `renewal_in_progress`, `renewal_failed`, and `permanent_failed`.
  - Permanent Graph errors (`401`, `403`, `InvalidAuthenticationToken`, `AuthenticationTokenExpired`, `MailboxNotEnabledForRESTAPI`, `AccessDenied`, `Authorization_RequestDenied`) halt retries cleanly.
  - **Duplicate Subscription Prevention:** When an existing `subscription_id` is stored, always attempts `PATCH /subscriptions/{id}` first; transient failures (`429`/`5xx`/network) trigger cooldown and preserve `subscription_id` with **zero** fallback `POST /subscriptions` duplicates. Only `404`/`410` (deleted/gone on Graph) or missing `subscription_id` proceeds to `POST /subscriptions`. Strict future UTC `expirationDateTime` validation prevents persisting fabricated expiry timestamps.

---

## E. File Inventory

### Created
- [app/Services/Channels/EmailOAuthRenewalPolicy.php](file:///d:/projects/ai-chatbot/app/Services/Channels/EmailOAuthRenewalPolicy.php)
- [tests/test_phase4_oauth_renewal_hardening.php](file:///d:/projects/ai-chatbot/tests/test_phase4_oauth_renewal_hardening.php)
- [docs/PHASE_4_STAGE_4_OAUTH_RENEWAL_HARDENING_REPORT.md](file:///d:/projects/ai-chatbot/docs/PHASE_4_STAGE_4_OAUTH_RENEWAL_HARDENING_REPORT.md)

### Modified
- [app/Services/Channels/GoogleEmailOAuthService.php](file:///d:/projects/ai-chatbot/app/Services/Channels/GoogleEmailOAuthService.php)
- [app/Services/Channels/MicrosoftEmailOAuthService.php](file:///d:/projects/ai-chatbot/app/Services/Channels/MicrosoftEmailOAuthService.php)
- [app/Services/Channels/Adapters/GmailAdapter.php](file:///d:/projects/ai-chatbot/app/Services/Channels/Adapters/GmailAdapter.php)
- [app/Services/Channels/Adapters/MicrosoftEmailAdapter.php](file:///d:/projects/ai-chatbot/app/Services/Channels/Adapters/MicrosoftEmailAdapter.php)
- [app/Services/Channels/ChannelMaintenanceService.php](file:///d:/projects/ai-chatbot/app/Services/Channels/ChannelMaintenanceService.php)
- [app/Services/Channels/ChannelEmailMailboxService.php](file:///d:/projects/ai-chatbot/app/Services/Channels/ChannelEmailMailboxService.php)
- [public/api/channels/email/gmail/status.php](file:///d:/projects/ai-chatbot/public/api/channels/email/gmail/status.php)
- [public/api/channels/email/microsoft/status.php](file:///d:/projects/ai-chatbot/public/api/channels/email/microsoft/status.php)

Pre-existing Stage 1/2/3/Phase 3 files and `.env` / `.env.example` / `admin/` / `/admcp` remained preserved without unrelated edits.

---

## F. Database / Configuration Changes

- **Zero schema migrations:** Reused existing `system_settings` (`group_name = 'runtime'`) and `channel_email_mailboxes` / `channel_integrations` columns.
- **New runtime state keys (`system_settings`, dynamically created/deleted per failure & recovery):**
  - `runtime.oauth_refresh_state.<gmail|microsoft>.<integration_id>`
  - `runtime.email_renewal_state.<gmail|microsoft>.<mailbox_id>`
- **Optional environment/setting key:** `OAUTH_REFRESH_BUFFER_SECONDS` (default `300`, allowed `[60..1800]`). `.env` and `.env.example` were not altered.

---

## G. Security Review

- **Error & Log Sanitization:** Every OAuth and subscription failure passes explicit secret lists (`$clientSecret`, `$refreshToken`, `$accessToken`, `$rawClientState`) through `ChannelErrorSanitizer::sanitize()` prior to persisting into `system_settings`, `channel_integrations.last_error`, or `channel_email_mailboxes.last_sync_error`.
- **Cross-Tenant Ownership:** Both `GmailAdapter` and `MicrosoftEmailAdapter` reject mismatched `integration.organization_id !== mailbox.organization_id`; OAuth refresh reloads strictly via `ChannelIntegrationService::findForOrganization($pdo, $orgId, ...)`.
- **Lock Safety:** Lock acquisition timeouts and query errors fail closed cleanly without external API calls or releasing locks held by other DB sessions; mailbox lock names hash `org_id:mailbox_id` with zero plaintext emails/secrets.
- **UTC Integrity:** All cooldown, expiry, and buffer checks evaluate strictly in UTC.

---

## H. Test Results

All suites below executed **after the final code edit**:

| Suite | PASS | FAIL | BLOCKED | NOT RUN | Notes |
|---|---:|---:|---:|---:|---|
| `tests/test_phase4_oauth_renewal_hardening.php` (Stage 4 new) | 17 | 0 | 0 | 0 | Exit `0` |
| `tests/test_phase4_worker_scheduler_reliability.php` (Stage 2) | 34 | 0 | 0 | 0 | Exit `0` |
| `tests/test_phase4_scheduler_recovery.php` (Stage 3) | 22 | 0 | 0 | 0 | Exit `0` |
| `tests/test_phase1_whatsapp_security.php` | 24 | 0 | 0 | 0 | Exit `0` |
| `tests/test_phase2_lead_capture_forms.php` | 15 | 0 | 0 | 0 | Exit `0` |
| `tests/test_phase3_security_hardening.php` (`TEST_BASE_URL=http://nginx:8080`) | 12 | 0 | 0 | 0 | Exit `0` |
| `tests/test_stage1_multichannel_foundation.php` | 46 | 0 | 0 | 0 | Exit `0` |
| `tests/test_stage1_runtime_acceptance.php` | 24 | 0 | 0 | 0 | Exit `0` |
| `tests/test_stage3_1_2_telegram_webhook.php` | 8 | 0 | 0 | 0 | Exit `0` |
| `tests/test_stage2_instagram_direct.php` | 29 | 0 | 1 | 0 | Exit `0` (`Check 2 BLOCKED`: `Meta rejected credentials (Invalid Client ID)`) |
| `tests/test_stage3_1_facebook_messenger.php` | 30 | 0 | 1 | 0 | Exit `0` (`Check 2 BLOCKED`: `Meta rejected credentials (Invalid Client ID)`) |
| `tests/test_stage3_1_1_remediation.php` | 32 | 0 | 0 | 0 | Exit `0` |
| `tests/test_stage3_2b_gmail.php` | 30 | 0 | 1 | 0 | Exit `0` (`Check 2 BLOCKED`: `GOOGLE_GMAIL_*` unconfigured in `.env`) |
| `tests/test_stage3_2c_microsoft_email.php` | 23 | 0 | 1 | 0 | Exit `0` (`Check 2 BLOCKED`: `MS_GRAPH_*` unconfigured in `.env`) |
| `tests/test_omnichannel_suite.js` | 20 | 0 | 0 | 0 | Exit `0` (temporary Pro test tenant cleaned up) |
| **Total (15 suites)** | **366** | **0** | **4** | **0** | Zero failures across all 15 suites |

---

## I. Runtime Verification & Database Baseline

- **Docker Compose & Containers:** `docker compose config --quiet` exit `0`; `ai-chatbot-channel-worker-1`, `ai-chatbot-mysql-1`, `ai-chatbot-redis-1` all `healthy`; `/api/health.php` reports `worker_alive: true`, `redis_status: healthy`.
- **Restart & Redis Outage Cooldown Persistence:** `docker compose stop channel-worker` exited cleanly (`Status=exited ExitCode=0`); persisted MySQL cooldown row survived container stop and simulated Redis outage (`REDIS_PORT=16379`) cleanly (`cooldown_survived_stop_and_redis_outage=1`) before test key removal.
- **Database Baseline (Post-Test Snapshot):**
  - `channel_jobs=36`, `channel_webhook_events=36`, `channel_oauth_states=0`, `channel_email_mailboxes=0`, `channel_integrations=14`, `lead_forms=4`, `leads=41`, `scheduled_deletion_queue=87` (preserved untouched), `system_settings=59` (zero orphan OAuth/renewal cooldown keys; `temp_s4_orgs=0`, `temp_s4_users=0`).

---

## J. Remaining Limitations

- **Live Provider Verification (`BLOCKED` in local `.env`):** Live Meta, Google Gmail OAuth/PubSub, and Microsoft 365 Entra/Graph checks remain blocked until valid staging credentials and public HTTPS webhooks are configured. All Stage 4 provider/concurrency checks used isolated mocked HTTP transports and dual-session MySQL advisory locks.
- **Deferred to Stage 5 (`G7`):** `/api/health.php` `degraded`/`unavailable` status modeling and OAuth/subscription/scheduler monitoring UI views remain excluded and untouched.

---

## K. Final Classification

**Classification: READY FOR CONTROLLED STAGING**

Stage 4 (`G5` + `G6`) is implemented cleanly with `17/17` Stage 4 checks passing, `366/366` executable checks passing across all 15 suites (`0` failures, `4` pre-existing credential blocks), clean Docker worker health, and zero baseline DB corruption.

**Stopping here per Stage 4 approval gate and awaiting explicit user approval before Stage 5.**
