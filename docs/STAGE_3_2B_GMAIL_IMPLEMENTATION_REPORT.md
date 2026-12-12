# Stage 3.2B — Email AI Assistant: Shared Foundation & Gmail Direct OAuth Implementation Report

**Project:** Monk IT X AI Chatbot SaaS (`D:\projects\ai-chatbot`)  
**Date:** 2026-12-12  
**Scope:** Stage 3.2B ONLY (Shared Email Foundation + Migration 051 + Gmail Direct OAuth & Pub/Sub Push + Pipeline/Queue/Maintenance + Channels Dashboard Gmail Activation).  
**Deferred / Out of Scope:** Stage 3.2C (Microsoft 365 `email_microsoft`), Stage 3.2D (Full Unified Inbox UI enhancements), Stage 3.3 (Slack), production `.env` secrets, Composer installs, and production deployment.

---

## 1. Pre-Approved Decisions Enforced

1. **Migration `051_email_ai_assistant.sql`:** Additive, idempotent schema introducing `channel_email_mailboxes` and `channel_email_messages` with rollback statements (`DROP TABLE IF EXISTS channel_email_messages`, `DROP TABLE IF EXISTS channel_email_mailboxes`) and zero modifications to existing `conversations` or `messages` tables.
2. **Entitlements:** On Starter (`max_external_channels = 1`), Gmail (`email_gmail`) and Microsoft 365 (`email_microsoft`) occupy two distinct external channel slots. Enterprise `allowed_channels` supports exact channel IDs (`email_gmail`, `email_microsoft`) as well as the umbrella identifier `email`.
3. **Least-Privilege Gmail OAuth Scopes:** Strictly `openid`, `email`, `https://www.googleapis.com/auth/gmail.readonly`, and `https://www.googleapis.com/auth/gmail.send` (`gmail.modify` and `mail.google.com` are explicitly excluded and rejected).
4. **Stage 3.1.1 Status Preserved:** Existing Stage 3.1.1 Messenger remediation status and test file remain unmodified and flagged as pending final user acceptance; combined cross-channel regressions were executed unmodified alongside Stage 3.2B.

---

## 2. Architecture & Files Created / Modified

### A. Database Migration (Dev Environment Verified)
- **`database/migrations/051_email_ai_assistant.sql`** (Created & applied in local Docker `ai-chatbot-mysql-1` via MySQL CLI and registered in `schema_migrations`):
  - `channel_email_mailboxes`: organization/integration/bot foreign keys, `channel_type`, `provider`, `mailbox_email`, `provider_user_id` (unique across `provider`), `history_id`, `watch_expires_at`, `subscription_id`, `subscription_expires_at`, `client_state_hash`, `initial_sync_completed`, `sync_lock_until`, `sync_lock_owner`, `last_sync_at`, `last_sync_error`, `status`.
  - `channel_email_messages`: immutable email message ledger storing `channel_integration_id` + `provider_message_id` uniqueness (`uq_cemsg_int_prov`), RFC `internet_message_id`, `in_reply_to`, `references_json`, `provider_thread_id`, `sanitized_html`, `attachments_meta_json`, `delivery_status`, and `auto_reply_suppressed_reason`.
  - **Environment Note:** Because pre-existing `migrate.php migrate` fails when re-running unbuffered `SELECT 1` statements in `049_multichannel_foundation.sql`, `051_email_ai_assistant.sql` was executed twice idempotently via `mysql` CLI inside `ai-chatbot-mysql-1` and verified via `php /var/www/html/database/migrate.php status` (`001`–`051` all `APPLIED`).

### B. Shared Email Foundation (`app/Services/Channels/`)
- `EmailChannelAdapterInterface.php` — Extends `ChannelAdapterInterface` (non-breaking) with `getProviderName()`, `syncMailbox()`, `sendEmailReply()`, and `renewPushSubscription()`.
- `NormalizedEmailMessage.php` — Provider-neutral DTO with RFC Message-ID normalization (`normalizeRfcMessageId()`), header address parsing (`parseAddressHeader()`, `parseAddressList()`), and `toInboundChannelMessage()`.
- `EmailHtmlSanitizer.php` — Native `DOMDocument` (`LIBXML_NONET`) allowlist sanitizer stripping `<script>`, `<iframe>`, `<style>`, `<img>` (remote tracking pixels), event handlers, `javascript:`/`data:` URLs, and hidden CSS/attribute text (`display:none`, `visibility:hidden`, `opacity:0`, `font-size:0`, `color:transparent`, `aria-hidden="true"`), plus untrusted prompt boundary wrapper `buildUntrustedPromptInput()`.
- `EmailLoopGuard.php` — Prevents mail loops by blocking self-sent mail, `Auto-Submitted != no`, `X-Auto-Response-Suppress`, `Precedence: bulk|list|junk`, DSN/bounce reports (`Return-Path: <>`, `multipart/report`), noreply/system local-parts, duplicate `provider_message_id` / `internet_message_id`, and thread auto-reply burst limits (`>= 4` outbound replies in `600s`) without blanket-dropping benign `List-Id` customer support emails.
- `EmailThreadResolver.php` — Strictly isolates thread resolution by `(organization_id, integration_id, bot_id)` using RFC `In-Reply-To` / `References` against `channel_email_messages.internet_message_id` followed by `provider_thread_id` (`never` merging unrelated threads by subject or sender alone).
- `ChannelEmailMailboxService.php` — Transactional mailbox binding (`upsertMailbox` rejecting cross-tenant ownership conflicts), distributed DB sync locking (`acquireSyncLock`/`releaseSyncLock`), cursor/watch persistence, and email message recording.
- `ChannelIntegrationService.php` — Added `'id_token'` and `'client_state'` to `SECRET_CREDENTIAL_FIELDS`.

### C. Queue Scheduling, Maintenance & Google Gmail Integration
- `RetryableChannelException.php` & `ChannelQueueService.php` — Added `delaySeconds` scheduling (`available_at` in UTC; skips Redis fast-push when delayed so MySQL polls at due time) and `Retry-After` override support.
- `ChannelMaintenanceService.php` & `scripts/channel_maintenance.php` — Leader-locked (`GET_LOCK('monkitx_channel_maint_lock', 0)`) periodic maintenance recovering stuck jobs, releasing expired `sync_lock_until`, proactively refreshing Gmail tokens within 15 minutes of expiry, renewing `users.watch` within 36 hours of expiry, and queuing `email_reconcile` for idle mailboxes (`> 30m`). Integrated into `scripts/channel_worker.php`.
- `GoogleEmailOAuthService.php` — PKCE S256 OAuth URL generation, code exchange enforcing required scopes (`gmail.readonly`, `gmail.send`), locked refresh marking `token_expired` on `invalid_grant`, verified OIDC + Gmail profile cross-check, token revocation, and Cloud Pub/Sub OIDC `RS256` JWT validation against Google JWKS (`iss`, `aud`, `exp`, `kid`, optional service account `email`). Includes `setHttpTransport()` and `setJwksOverride()` test hooks.
- `Adapters/GmailAdapter.php` & `ChannelRegistry.php` — Registered `'email_gmail'`; implements paginated `users.history.list`, HTTP `404` baseline resync recovery, attachment metadata-only extraction, pre-connect baseline loop suppression (`initial_baseline_pre_connect`), CRLF-safe RFC 5322 `multipart/alternative` MIME generation (`threadId`, `In-Reply-To`, `References`, `Auto-Submitted: auto-replied`), HTTP `429 Retry-After` handling, and `users.watch` renewal.
- `ChannelPipelineService.php` & `SubscriptionEntitlementService.php` — Added `email_sync_notification`, `email_initial_sync`, `email_reconcile`, and duplicate-safe `outbound_delivery` execution, RAG + `PromptBuilder` + `OllamaService` shared AI response with handover/bot-paused/entitlement guards, and `email_gmail`/`email_microsoft` entitlement isolation.

### D. API Endpoints, Dashboard UI & Documentation
- Created `public/api/channels/email/gmail/oauth_start.php`
- Created `public/api/channels/email/gmail/oauth_callback.php`
- Created `public/api/channels/email/gmail/webhook.php`
- Created `public/api/channels/email/gmail/status.php`
- Updated `public/api/channels/config.php` (`email_gmail` requires OAuth; allows `bot_id` reassignment updating `channel_integrations` & `channel_email_mailboxes`)
- Updated `public/api/channels/index.php` (exposes `email_gmail` active card; preserves `email_microsoft` and `slack` as `coming_soon`)
- Updated `public/dashboard/channels/index.html` & `public/dashboard/channels/js/channels.js` (added `#gmailFields` modal panel with Connect Gmail via Google, Renew Watch, Sync Now, Save Linked Agent, Disconnect, Pub/Sub Webhook copy, and `?gm_connected`/`?gm_error` feedback)
- Updated `.env.example` (added placeholder `GOOGLE_GMAIL_*` and `GOOGLE_PUBSUB_*` keys)
- Updated overview card assertions in `tests/test_stage1_multichannel_foundation.php`, `tests/test_stage2_instagram_direct.php`, and `tests/test_stage3_1_facebook_messenger.php` only to reflect `email_gmail` supported while keeping `email_microsoft` and `slack` as `coming_soon`.
- Created `tests/test_stage3_2b_gmail.php`.

---

## 3. Verification Results (Post-Final Edit)

| Suite / Check | Result | Scope & Live vs Mocked Notes |
| --- | --- | --- |
| PHP Syntax Lint (`php -l`, 24 Stage 3.2B files) | **PASS (24/24)** | Zero syntax errors |
| JS Syntax Check (`node --check`: `channels.js`, `test_omnichannel_suite.js`) | **PASS (2/2)** | Zero syntax errors |
| `tests/test_stage3_2b_gmail.php` | **30 PASS, 0 FAIL, 1 BLOCKED** (31 checks) | Live HTTP fail-closed (`401`/`403`/`405`/`422`/`503`) & entitlements (`PASS`); OAuth/PKCE/sync/MIME/maintenance/RS256 OIDC (`PASS`, Google API & JWKS `MOCKED` via RSA-2048 keys); Live Google OAuth + Pub/Sub (`BLOCKED` — `GOOGLE_GMAIL_CLIENT_ID` / `GOOGLE_GMAIL_CLIENT_SECRET` absent in `.env`) |
| `tests/test_stage1_multichannel_foundation.php` | **45/45 PASS** | Full shared queue/worker/Redis+MySQL fallback/WhatsApp/Telegram regression |
| `tests/test_stage1_runtime_acceptance.php` | **24/24 PASS** | Live worker daemon, Redis outage fallback, KB RAG, Website + WA + TG regression |
| `tests/test_stage2_instagram_direct.php` | **29 PASS, 0 FAIL, 1 BLOCKED** (30 checks) | Code/mocked IG suite passes; live Meta creds `[BLOCKED]` |
| `tests/test_stage3_1_facebook_messenger.php` | **30 PASS, 0 FAIL, 1 BLOCKED** (31 checks) | Code/mocked Messenger suite passes; live Meta creds `[BLOCKED]` |
| `tests/test_stage3_1_1_remediation.php` | **32/32 PASS** | Security hardening & Telegram config suite (Stage 3.1.1 status left pending user sign-off) |
| `tests/test_stage3_1_2_telegram_webhook.php` | **8/8 PASS** | Telegram `setWebhook` registration fix verified |
| `tests/test_omnichannel_suite.js` (isolated ephemeral Pro tenant) | **20/20 PASS** | Omnichannel Node suite passed cleanly with automatic tenant cleanup |
| Worker & Migration Smoke Checks | **PASS** | `channel_maintenance.php --once` & `channel_worker.php --once` exit `0`; `migrate.php status` shows `001`–`051` `APPLIED`; DB check shows `pending=0`, `emailMb=0`, `emailMsg=0`, `testOrgs=0` |

---

## 4. Production Prerequisites & Remaining Limitations

- **Live Google Verification Blocked Until Configured:** Requires `GOOGLE_GMAIL_CLIENT_ID`, `GOOGLE_GMAIL_CLIENT_SECRET`, `GOOGLE_GMAIL_REDIRECT_URI` (HTTPS), `GOOGLE_PUBSUB_TOPIC`, `GOOGLE_PUBSUB_PUSH_AUDIENCE`, and `GOOGLE_PUBSUB_SERVICE_ACCOUNT_EMAIL` plus an authorized Google Cloud Pub/Sub push subscription and verified Google OAuth test user.
- **Google Restricted Scope Verification:** Production external onboarding with `gmail.readonly` requires Google OAuth App Verification and CASA Tier 2 compliance assessment before publishing outside test users.
- **No Stage 3.2C / 3.2D Changes Made:** `email_microsoft` remains disabled (`coming_soon`), and Conversations dashboard list/thread UI enhancements remain deferred to Stage 3.2D pending approval.
