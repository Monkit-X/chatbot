# Stage 3.2C — Microsoft 365 Email AI Assistant: Direct OAuth Implementation Report

**Project:** Monk IT X AI Chatbot SaaS (`D:\projects\ai-chatbot`)  
**Date:** 2026-12-12  
**Scope:** Stage 3.2C ONLY (Microsoft 365 / Outlook Direct OAuth 2.0 + Microsoft Graph Mail Delta Sync + Change Notifications/Lifecycle + Subscription Maintenance + Channels Dashboard Activation).  
**Deferred / Out of Scope:** Stage 3.2D (Full Unified Inbox UI), Stage 3.3 (Slack), production `.env` secrets, Composer installs, and production deployment.

---

## 1. Pre-Implementation Audit Summary

Inspected the Stage 3.2B Shared Email Foundation (`EmailChannelAdapterInterface`, `NormalizedEmailMessage`, `ChannelEmailMailboxService`, `EmailHtmlSanitizer`, `EmailLoopGuard`, `EmailThreadResolver`), `GoogleEmailOAuthService`, `GmailAdapter`, `ChannelPipelineService`, `ChannelQueueService`, `ChannelMaintenanceService`, `SubscriptionEntitlementService`, `ChannelRegistry`, Migration `051_email_ai_assistant.sql`, and all existing Gmail endpoints/UI:

1. **Zero Schema Migration Required:** `database/migrations/051_email_ai_assistant.sql` already defines `tenant_id`, `delta_link`, `subscription_id`, `subscription_expires_at`, `client_state_hash`, `idx_cem_sub`, and `idx_cem_sub_exp` on `channel_email_mailboxes` and `channel_email_messages`.
2. **Non-Breaking Shared Foundation:** `EmailChannelAdapterInterface` already declared `new_delta_link`, `subscription_id`, `syncMailbox()`, `sendEmailReply()`, and `renewPushSubscription()`.
   - Only additive, non-breaking helpers were needed:
     - `EmailThreadResolver::getReplyHeadersForConversation()` now also returns `reply_to_provider_message_id` (latest inbound `provider_message_id`), ignored by Gmail and used by `MicrosoftEmailAdapter` to invoke `/me/messages/{id}/reply`.
     - `ChannelEmailMailboxService` gained `findActiveBySubscriptionId()` and `updateSubscriptionState()`.
3. **Entitlements Ready:** `SubscriptionEntitlementService::getExternalChannelEntitlement()` already treated `email_gmail` and `email_microsoft` as two separate Starter external slots while supporting exact IDs and the umbrella `email` identifier on Enterprise plans.

---

## 2. Files Created & Modified

### Created Files
- `app/Services/Channels/MicrosoftEmailOAuthService.php` — Entra ID v2.0 OAuth 2.0 + PKCE `S256`, `MS_GRAPH_TENANT_MODE=common` support, approved scope enforcement + scope-escalation guard, locked token refresh (`GET_LOCK`), `invalid_grant`/`AADSTS*` revoked-consent handling, verified `/v1.0/me` identity & `id_token` `tid`/`oid` discovery, hashed `clientState` validation (`hash_equals`), best-effort `/me/revokeSignInSessions` and subscription DELETE on disconnect, and test hooks (`setHttpTransport()`).
- `app/Services/Channels/Adapters/MicrosoftEmailAdapter.php` — `email_microsoft` adapter implementing `/me/mailFolders('Inbox')/messages/delta`, `@odata.nextLink` pagination (host-validated `https://graph.microsoft.com/`), `@odata.deltaLink` persistence, HTTP `410 SyncStateNotFound` baseline recovery, attachment metadata-only extraction (`/attachments?$select=id,name,contentType,size,isInline`), shared `EmailHtmlSanitizer` + `EmailLoopGuard`, `/me/messages/{id}/reply` (no simultaneous `comment`+`message`) + `/me/sendMail` fallback, `429 Retry-After` & `5xx` retry classification, and Graph subscription create/renew (`POST`/`PATCH /subscriptions`).
- `public/api/channels/email/microsoft/oauth_start.php` — Auth/permission/bot/entitlement checks, fail-closed `503 MS_GRAPH_NOT_CONFIGURED`, PKCE `OAuthStateService` state issuance.
- `public/api/channels/email/microsoft/oauth_callback.php` — Single-use tenant-bound `OAuthStateService::consumeState()`, PKCE token exchange, profile validation, encrypted token storage (`CryptoService`), cross-tenant mailbox lock (`upsertMailbox`), optional HTTPS Graph subscription creation, and async `email_initial_sync` queuing.
- `public/api/channels/email/microsoft/webhook.php` — `<10s` `HTTP 200 text/plain` `?validationToken=` handshake, rate limiting, subscription ownership resolution (`findActiveBySubscriptionId`), constant-time `clientState` SHA-256 verification, optional `tenantId` match, mail resource/lifecycle (`reauthorizationRequired`, `subscriptionRemoved`, `missed`) validation, webhook dedup, and `HTTP 202` async enqueue.
- `public/api/channels/email/microsoft/status.php` — Masked status `GET`, CSRF-enforced `POST` (`switch_bot`, `refresh_token`, `renew_subscription`, `sync_now`), and `DELETE` disconnect.
- `tests/test_stage3_2c_microsoft_email.php` — Automated 24-check verification suite covering all 30 Stage 3.2C requirements.

### Modified Files
- `app/Services/Channels/EmailThreadResolver.php` — Added non-breaking `reply_to_provider_message_id` lookup.
- `app/Services/Channels/ChannelPipelineService.php` — Forwarded `reply_to_provider_message_id` into `sendEmailReply()` options for inbound AI & manual replies.
- `app/Services/Channels/ChannelEmailMailboxService.php` — Added `findActiveBySubscriptionId()` and `updateSubscriptionState()`.
- `app/Services/Channels/ChannelRegistry.php` — Registered `'email_microsoft' => new MicrosoftEmailAdapter()`.
- `app/Services/Channels/ChannelMaintenanceService.php` — Added leader-locked proactive Microsoft token refresh, Graph subscription renewal (`<= 24h`), and idle mailbox delta reconciliation while preserving all Gmail tasks.
- `public/api/channels/config.php` — Added `'email_microsoft'` OAuth enforcement (`422` without prior OAuth) + `bot_id` reassignment syncing `channel_email_mailboxes`.
- `public/api/channels/index.php` — Activated `email_microsoft` card (`is_supported: true`), preserving `email_gmail` active and `slack` `coming_soon`.
- `public/dashboard/channels/index.html` & `public/dashboard/channels/js/channels.js` — Added `#msEmailFields` UI (`Connect Microsoft 365`, `Renew Subscription`, `Sync Now`, `Save Linked Agent`, `Disconnect`, reconnect banner on `token_expired`, duplicate-submit guards, `?ms_connected`/`?ms_error` toasts, plus cleaned an accidental duplicate `email_gmail` branch inside `channels.js`).
- `.env.example` — Added placeholders for `MS_GRAPH_TENANT_MODE`, `MS_GRAPH_CLIENT_ID`, `MS_GRAPH_CLIENT_SECRET`, `MS_GRAPH_REDIRECT_URI`, `MS_GRAPH_WEBHOOK_BASE_URL`, and `MS_GRAPH_CLIENT_STATE_SECRET`.
- **Justified Minimum Updates to Existing Overview Assertions (Now `email_microsoft` Active):** Updated only the Channels Overview status assertion in `tests/test_stage1_multichannel_foundation.php`, `tests/test_stage2_instagram_direct.php`, `tests/test_stage3_1_facebook_messenger.php`, and `tests/test_stage3_2b_gmail.php` to expect `email_microsoft` `is_supported: true` while keeping `slack` `coming_soon`. No security, pipeline, or behavioral assertions were altered or weakened.

---

## 3. Security, Webhook & Maintenance Controls

- **OAuth & Scopes:** Strictly requests `offline_access User.Read Mail.Read Mail.Send` under `MS_GRAPH_TENANT_MODE=common` with PKCE S256 and single-use tenant-bound `OAuthStateService`. Granted scopes are validated after token exchange; missing required scopes or unauthorized escalation (`Mail.ReadWrite`, `*.All`, `Directory.*`, shared mailbox write scopes) throw and fail closed.
- **Token Protection:** Access, refresh, and ID tokens are encrypted at rest (`enc:v1:`) via `CryptoService` and masked in `status.php` GET responses. Never logged or exposed to the frontend.
- **Webhook Zero-Trust:** Unknown/expired subscriptions, mismatched `tenantId`, and invalid/missing `clientState` return `HTTP 401` before queuing. All notification content triggers async delta fetching via `ChannelQueueService`.
- **Maintenance & Retry:** Leader-locked `ChannelMaintenanceService` refreshes expiring tokens (`<= 15m`), renews Graph subscriptions (`<= 24h`, capped at `4320` min per request within Graph's `10,080` min ceiling), handles `429 Retry-After` and bounded `5xx` retries via `ChannelQueueService`, and recovers expired HTTP `410` delta links automatically.

---

## 4. Verification Results (Post-Final Edit)

| Suite / Check | Result | Live vs Mocked Boundary |
| --- | --- | --- |
| PHP Syntax Lint (`php -l`, 14 modified/new PHP files) | **PASS (14/14)** | Live CLI syntax verification |
| JS Syntax Check (`node --check public/dashboard/channels/js/channels.js`) | **PASS** | Live Node syntax verification |
| `tests/test_stage3_2c_microsoft_email.php` | **23 PASS, 0 FAIL, 1 BLOCKED** (`24` checks) | Live HTTP fail-closed (`401`/`403`/`422`/`503`), `?validationToken=`, clientState/subscription/tenant rejection, Starter/Enterprise entitlements (`PASS`); Entra OAuth/PKCE/scopes, identity discovery, Graph subscriptions, delta pagination & `410` recovery, attachments, AI/RAG reply threading, `429`/`5xx`/revoked-consent & maintenance (`PASS`, Microsoft Graph & Entra endpoints `MOCKED` via `setHttpTransport`); Live Entra OAuth + Graph push (`BLOCKED` — `MS_GRAPH_CLIENT_ID` / `MS_GRAPH_CLIENT_SECRET` absent in `.env`) |
| `tests/test_stage3_2b_gmail.php` | **30 PASS, 0 FAIL, 1 BLOCKED** (`31` checks) | Full Gmail regression passes (`1` live Google OAuth `BLOCKED`) |
| `tests/test_stage1_multichannel_foundation.php` | **45/45 PASS** | Full shared queue/worker/Redis+MySQL fallback/WA/TG regression |
| `tests/test_stage1_runtime_acceptance.php` | **24/24 PASS** | Live worker daemon, Redis outage fallback, KB RAG regression |
| `tests/test_stage2_instagram_direct.php` | **29 PASS, 0 FAIL, 1 BLOCKED** (`30` checks) | Code/mocked IG suite passes (`1` live Meta `BLOCKED`) |
| `tests/test_stage3_1_facebook_messenger.php` | **30 PASS, 0 FAIL, 1 BLOCKED** (`31` checks) | Code/mocked Messenger suite passes (`1` live Meta `BLOCKED`) |
| `tests/test_stage3_1_1_remediation.php` | **32/32 PASS** | Security hardening & Telegram config suite (Stage 3.1.1 status remains pending user sign-off) |
| `tests/test_stage3_1_2_telegram_webhook.php` | **8/8 PASS** | Telegram `setWebhook` registration fix verified |
| `tests/test_omnichannel_suite.js` (isolated temp tenant) | **20/20 PASS** | Omnichannel Node suite passed with full cleanup (`CLEANED_OMNI_32C`) |
| Runtime & DB Cleanliness | **PASS** | `channel_maintenance.php --once` (`lock_acquired: true`) & `channel_worker.php --once` exited `0`; `pending=0`, `emailMb=0`, `emailMsg=0`, `testOrgs=0` |

---

## 5. Manual Microsoft Entra Setup Requirements & Live Status

- **Live Verification Status:** **BLOCKED** pending valid Microsoft Entra application credentials and a public HTTPS webhook endpoint. Mocked tests are never reported as live Microsoft verification.
- **Manual Prerequisites Before Going Live:**
  1. Register an application in **Microsoft Entra ID** (`Supported account types`: Accounts in any organizational directory and personal Microsoft accounts for `MS_GRAPH_TENANT_MODE=common`).
  2. Configure Web Redirect URI matching `MS_GRAPH_REDIRECT_URI` (`/api/channels/email/microsoft/oauth_callback.php`).
  3. Grant delegated API permissions: `offline_access`, `User.Read`, `Mail.Read`, `Mail.Send`.
  4. Configure `.env` with `MS_GRAPH_TENANT_MODE=common`, `MS_GRAPH_CLIENT_ID`, `MS_GRAPH_CLIENT_SECRET`, `MS_GRAPH_REDIRECT_URI`, `MS_GRAPH_WEBHOOK_BASE_URL` (public HTTPS host), and `MS_GRAPH_CLIENT_STATE_SECRET` (random 32+ char secret).
  5. Complete **Microsoft AI Cloud Partner Program Publisher Verification** if targeting external Entra tenants whose admin policies block unverified third-party consent.

---

## 6. Known Limitations & Production Readiness Assessment

- **Code-Level Readiness:** Ready for staging live verification (`23/23` executable checks and `218/218` non-blocked regression assertions pass across all 9 suites with zero regressions).
- **Known v1 Scope Boundaries:** Attachments capture metadata only (no binary download/outbound attachment upload); Unified Conversations inbox badges/filters/HTML email viewer remain deferred to **Stage 3.2D**.

**STOPPED per Stage 3.2C gate:** Awaiting explicit approval before starting **Stage 3.2D** or **Slack (Stage 3.3)**.
