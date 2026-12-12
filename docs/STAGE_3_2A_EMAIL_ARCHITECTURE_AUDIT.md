# Stage 3.2A — Email AI Assistant (Gmail + Microsoft 365): Architecture & Provider Feasibility Audit

**Project:** Monk IT X AI Chatbot SaaS  
**Repository:** `D:\projects\ai-chatbot`  
**Audit Date:** `2026-12-12`  
**Mode:** Strictly Read-Only (0 code modifications, 0 database migrations applied, `.env` untouched, no real mailboxes connected, Slack untouched).

---

## Executive Verdict

| Audit Area | Verdict | Key Evidence / Blocker Summary |
| --- | --- | --- |
| 1. Existing Multi-Channel Interfaces & Registry | **FAIL (Minor Extension Required)** | `ChannelAdapterInterface` / `InboundChannelMessage` support `threadId`, `subject`, `senderEmail`, `isAutomatedLoop`, `metadata`, but `parseInbound(array $payload, array $headers)` lacks `$integration` context needed when Gmail Pub/Sub & MS Graph notifications carry pointer-only IDs (`historyId` / `messageId`). |
| 2. Token Storage, Encryption & OAuth State | **PASS (Ready)** | `CryptoService` (AES-256-GCM) and `OAuthStateService` (single-use expiring tenant/bot/channel-bound state + PKCE) support `'email_gmail'` and `'email_microsoft'` cleanly; only OAuth endpoint channel whitelists need expansion. |
| 3. Queue, Worker & Delayed Scheduling | **FAIL (Queue Scheduling & Cron Gap)** | `ChannelQueueService::enqueue()` hardcodes `available_at = NOW()` and immediately pushes to Redis; `reserveNext()` / `claimById()` ignore `available_at` on `pending` rows (`only retrying checks available_at <= NOW()`); `channel_worker.php` ignores adapter `retry_after`; `docker-compose.yml` has no cron service for proactive token/watch/subscription renewal. |
| 4. Database Schema for Mailbox Sync & Email Threads | **FAIL (Additive Migration 051 Required)** | Existing tables preserve multi-channel compatibility, but lack indexed columns for MS `subscription_id`, separate Gmail `watch_expires_at` / MS `subscription_expires_at`, atomic sync locks, RFC `<Message-ID>` (`internet_message_id`) cross-thread lookup, and attachment/suppression metadata. |
| 5. Entitlement System (`Free`/`Starter`/`Pro`/`Enterprise`) | **BLOCKED (Product Decision Needed)** | `SubscriptionEntitlementService::getExternalChannelEntitlement()` counts distinct active `channel_type` strings (`Starter = 1`). Requires explicit decision whether Gmail (`email_gmail`) + Microsoft 365 (`email_microsoft`) consume **1 combined `"email"` slot** or **2 separate external slots**. |
| 6. Provider API Feasibility (Google Gmail & Microsoft Graph) | **PASS (External App Verification & Creds BLOCKED)** | Official Gmail API (`users.watch` + Cloud Pub/Sub push + `history.list` + `messages.get`/`send`) and Microsoft Graph (`/me/messages`, `subscriptions` + `lifecycleNotificationUrl` + `/delta` + `/reply`) fully support OAuth direct integration; live connections blocked pending Google Cloud/Pub/Sub + Entra App credentials and Google CASA / Microsoft verification for production external users. |
| 7. Dashboard & Unified Inbox Readiness | **FAIL (UI/API Integration Needed)** | `public/api/channels/index.php` keeps `'email'` as `coming_soon`; `public/dashboard/conversations/index.html`, `public/api/conversations/index.php`, and `public/dashboard/conversations/js/conversations.js` have no Email filter, subject/recipient display, or sanitized HTML thread view. |

---

## 1. Existing Multi-Channel Architecture Findings

### 1.1 Registry, Adapter Contract & DTOs
- **PASS (`ChannelRegistry`):** [ChannelRegistry.php:17-44](file:///d:/projects/ai-chatbot/app/Services/Channels/ChannelRegistry.php#L17-L44) maps channel keys cleanly via `match` (`whatsapp`, `telegram`, `instagram`, `messenger`). Zero architectural barriers to registering `'email_gmail'` and `'email_microsoft'` (or mapping both cleanly).
- **PASS (`InboundChannelMessage`):** [InboundChannelMessage.php:16-35](file:///d:/projects/ai-chatbot/app/Services/Channels/InboundChannelMessage.php#L16-L35) already includes `senderEmail`, `threadId`, `externalMessageId`, `subject`, `timestamp`, `isEcho`, `isAutomatedLoop`, `eventType`, and `metadata`.
- **FAIL (`ChannelAdapterInterface` pointer-only notifications):** [ChannelAdapterInterface.php:27-52](file:///d:/projects/ai-chatbot/app/Services/Channels/ChannelAdapterInterface.php#L27-L52) passes only `($payload, $headers)` to `parseInbound()`. WhatsApp ([WhatsAppAdapter.php:58-92](file:///d:/projects/ai-chatbot/app/Services/Channels/Adapters/WhatsAppAdapter.php#L58-L92)), Telegram ([TelegramAdapter.php:52-97](file:///d:/projects/ai-chatbot/app/Services/Channels/Adapters/TelegramAdapter.php#L52-L97)), Instagram ([InstagramAdapter.php:74-169](file:///d:/projects/ai-chatbot/app/Services/Channels/Adapters/InstagramAdapter.php#L74-L169)), and Messenger ([MessengerAdapter.php:71-169](file:///d:/projects/ai-chatbot/app/Services/Channels/Adapters/MessengerAdapter.php#L71-L169)) all receive complete message text inside the webhook POST. Email webhooks (Gmail Pub/Sub `{emailAddress, historyId}` and MS Graph `{subscriptionId, resourceData.id}`) require OAuth token access via `$integration` to fetch full emails inside the worker.
  - **Fix strategy (backward-compatible):** Keep `ChannelAdapterInterface` signature unchanged for existing chat adapters; introduce a shared `NormalizedEmailMessage` DTO + an additive `EmailProviderInterface extends ChannelAdapterInterface` (or `syncFromNotification()` / `syncDelta()` methods dispatched by `ChannelPipelineService::executeJob()`).

### 1.2 Integration Storage, Encryption & OAuth State
- **PASS (`CryptoService`):** [CryptoService.php:14-120](file:///d:/projects/ai-chatbot/app/Security/CryptoService.php#L14-L120) implements AES-256-GCM (`enc:v1:`) using `APP_ENCRYPTION_KEY`, failing closed in production.
- **PASS (`ChannelIntegrationService`):** [ChannelIntegrationService.php:23-36, 132-260, 295-365](file:///d:/projects/ai-chatbot/app/Services/Channels/ChannelIntegrationService.php#L23-L36) encrypts/masks `access_token`, `refresh_token`, `client_secret`, `verify_token`, `secret_token` (`id_token` / `client_state` should be added to `SECRET_CREDENTIAL_FIELDS`). Note constraint `uq_ci_org_bot_channel (organization_id, bot_id, channel_type)`: using distinct `channel_type` values (`'email_gmail'` and `'email_microsoft'`) lets one Bot connect both Gmail and Microsoft 365 simultaneously while enforcing `saveIntegration()` cross-tenant `external_account_id` hijack protection (`L167-L180`).
- **PASS (`OAuthStateService`):** [OAuthStateService.php:24-139](file:///d:/projects/ai-chatbot/app/Services/Channels/OAuthStateService.php#L24-L139) handles PKCE (`code_verifier_enc`), SHA-256 single-use state hashes, UTC expiry, and `organization_id + channel_type` binding (`channel_type VARCHAR(32)`).
- **FAIL (`oauth/start.php`, `oauth/callback.php`):** [oauth/start.php:39](file:///d:/projects/ai-chatbot/public/api/channels/oauth/start.php#L39) and [oauth/callback.php:46-65](file:///d:/projects/ai-chatbot/public/api/channels/oauth/callback.php#L46-L65) currently restrict OAuth to `['instagram', 'messenger']`. Separate email OAuth endpoints (`/api/channels/email/gmail/oauth_*.php`, `/api/channels/email/microsoft/oauth_*.php`) avoid risking Meta OAuth regressions and simplify provider-specific Redirect URIs registered in Google Cloud Console & Microsoft Entra.

### 1.3 Webhook Idempotency, Queue & Worker (`ChannelQueueService` + `channel_worker.php`)
- **PASS (`ChannelWebhookEventService`):** [ChannelWebhookEventService.php:20-95](file:///d:/projects/ai-chatbot/app/Services/Channels/ChannelWebhookEventService.php#L20-L95) enforces `UNIQUE KEY uq_cwe_org_channel_event (organization_id, channel_type, provider_event_id)` in `channel_webhook_events` (`provider_event_id VARCHAR(255)`).
- **FAIL (`ChannelQueueService` delayed scheduling & TZ consistency):**
  - [ChannelQueueService.php:50-55](file:///d:/projects/ai-chatbot/app/Services/Channels/ChannelQueueService.php#L50-L55): `enqueue()` hardcodes `available_at = NOW()` with no `$delaySeconds` parameter and immediately executes `RedisService::lPush()` (`L94`).
  - [ChannelQueueService.php:188, 222](file:///d:/projects/ai-chatbot/app/Services/Channels/ChannelQueueService.php#L188-L222): `WHERE (status = "pending" OR (status = "retrying" AND available_at <= NOW()))` — **`pending` ignores `available_at` completely**, so scheduled future jobs run immediately if pushed to Redis or polled by MySQL.
  - [ChannelQueueService.php:274](file:///d:/projects/ai-chatbot/app/Services/Channels/ChannelQueueService.php#L274): writes `$nextAt = gmdate(...)` (UTC) while comparing against `NOW()` (session TZ — currently UTC in local Docker MySQL per verification, but unsafe on non-UTC hosts unless `UTC_TIMESTAMP()` is used consistently).
- **FAIL (`channel_worker.php` retry delay & scheduler):**
  - [channel_worker.php:102-108](file:///d:/projects/ai-chatbot/scripts/channel_worker.php#L102-L108) does not pass provider `Retry-After` seconds into `markFailedOrRetry(..., $overrideDelaySeconds)`.
  - [docker-compose.yml:1-68](file:///d:/projects/ai-chatbot/docker-compose.yml#L1-L68) defines no cron container. Proactive 45-minute token refreshes, 6-day Gmail `users.watch` renewals, 2–3 day MS Graph subscription renewals, and delta reconciliation cannot rely on open browser sessions.

### 1.4 Pipeline, Contact Service, Entitlements & Inbox Modules
- **PASS (`ContactService`):** [ContactService.php:11-60](file:///d:/projects/ai-chatbot/app/Services/ContactService.php#L11-L60) already deduplicates contacts within `organization_id` via `normalized_email` (`normalizeEmail`), matching email senders cleanly to CRM contacts without changes.
- **FAIL (`ChannelPipelineService` thread resolution & reply options):** [ChannelPipelineService.php:143-255, 378, 491, 586-597](file:///d:/projects/ai-chatbot/app/Services/Channels/ChannelPipelineService.php#L143-L255) looks up conversations only via `(bot_id, session_id)` and does not forward email `subject`, `internet_message_id`, or reply headers to `sendMessage()` when generating AI replies or agent handover replies ([reply.php:101-108](file:///d:/projects/ai-chatbot/public/api/conversations/reply.php#L101-L108)).
- **BLOCKED (`SubscriptionEntitlementService` 1-vs-2 slot definition):** [SubscriptionEntitlementService.php:1094-1147](file:///d:/projects/ai-chatbot/app/Services/SubscriptionEntitlementService.php#L1094-L1147) counts distinct `channel_type` values (`!= 'website'`). Product approval is required to confirm whether `'email_gmail'` and `'email_microsoft'` consume `1` combined external slot on `Starter` or `2` separate external slots.
- **FAIL (`public/api/channels/index.php` & Dashboard UI):** [public/api/channels/index.php:220-234](file:///d:/projects/ai-chatbot/public/api/channels/index.php#L220-L234) returns `'email'` hardcoded as `coming_soon`; [channels.js:161-225](file:///d:/projects/ai-chatbot/public/dashboard/channels/js/channels.js#L161-L225) only wires WhatsApp/Telegram/Instagram/Messenger; [public/api/conversations/index.php:172-265](file:///d:/projects/ai-chatbot/public/api/conversations/index.php#L172-L265), [public/dashboard/conversations/index.html:80-87](file:///d:/projects/ai-chatbot/public/dashboard/conversations/index.html#L80-L87), and [conversations.js:1950-1975](file:///d:/projects/ai-chatbot/public/dashboard/conversations/js/conversations.js#L1950-L1975) lack Email badges, channel filter option, subject display, and safe HTML rendering.

---

## 2. Official Gmail API & Google Cloud Requirements (Verified `2026-12-12`)

- **Official Documentation:** Google Workspace Gmail API & Cloud Pub/Sub (`developers.google.com/workspace/gmail/api`).
- **OAuth 2.0 & Scopes:**
  - Authorization Code flow with PKCE (`access_type=offline`, `prompt=consent`) to receive `refresh_token`.
  - Least-privilege scopes: `openid email` (`userinfo.email` for verified mailbox discovery via `sub` + `email`), `https://www.googleapis.com/auth/gmail.readonly` (or `gmail.modify` if label changes are desired later), and `https://www.googleapis.com/auth/gmail.send`.
  - **Verification / CASA Requirement (BLOCKED externally until Google Cloud app review):** `gmail.readonly` and `gmail.modify` are **Restricted Scopes**. Any SaaS backend storing/transmitting Gmail content for external users (beyond up to 100 test users in Testing mode) must pass **Google OAuth App Verification** + an annual **CASA Tier 2** security assessment.
- **Mailbox Sync & Push Notifications:**
  - `POST https://gmail.googleapis.com/gmail/v1/users/me/watch` pointing to a GCP Cloud Pub/Sub topic (`projects/{project}/topics/{topic}`) where `gmail-api-push@system.gserviceaccount.com` holds **`roles/pubsub.publisher`**.
  - Watch expires after **~7 days** (`expiration` epoch millis); renew proactively at **<= 6 days** via background scheduler (never reliant on dashboard visits).
  - Pub/Sub Push subscription should enable **OIDC authentication**: webhook verifies `Authorization: Bearer <JWT>` (`RS256` against Google JWKS `oauth2/v3/certs`, `iss`, `aud`, `exp`, and configured Pub/Sub service-account email).
  - Push notifications contain `{emailAddress, historyId}` (not full email content). Always call `users.history.list` with **previously persisted `startHistoryId`** (`historyTypes=messageAdded`), then `users.messages.get?format=full` per added message ID. On HTTP `404` (expired `historyId`), execute bounded initial/fallback resync via `users.messages.list` + update baseline `historyId` from `users.getProfile`.
- **Sending & Threading:**
  - `POST https://gmail.googleapis.com/gmail/v1/users/me/messages/send` with `raw` Base64URL-encoded RFC 5322 MIME + `threadId` matching the inbound Gmail `threadId`, preserving `In-Reply-To` and `References` headers and strict CRLF header-injection filtering. Never leak internal AI system prompts or KB metadata into email headers.

---

## 3. Official Microsoft 365 & Graph API Requirements (Verified `2026-12-12`)

- **Official Documentation:** Microsoft Entra identity platform v2.0 & Microsoft Graph Mail/Change Notifications (`learn.microsoft.com/en-us/entra/identity-platform`, `learn.microsoft.com/en-us/graph`).
- **OAuth 2.0 & Supported Account Types:**
  - Entra v2.0 authorize/token endpoints (`https://login.microsoftonline.com/{tenant}/oauth2/v2.0/...`).
  - Documented account support based on configurable `MS_GRAPH_TENANT_MODE`:
    - `common` (default recommended for multi-tenant SaaS): Microsoft 365 Work/School Entra accounts + personal Microsoft Accounts (`Outlook.com` / `Live.com`).
    - `organizations`: Work/School Entra tenants only.
    - `consumers` or specific `{tenant-id}`: Personal only or single Entra organization only.
  - External multi-tenant customer organizations with restricted admin consent policies require **Microsoft AI Cloud Partner Program Publisher Verification** (BLOCKED externally without partner verification).
  - Least-privilege delegated permissions: **`offline_access`**, **`User.Read`** (`id`, `mail`/`userPrincipalName`), **`Mail.Read`**, **`Mail.Send`** (narrower than `Mail.ReadWrite` for v1). Record `tid` + `oid` + mailbox address on discovery and reject cross-tenant substitution.
- **Change Notifications, Lifecycle & Delta Sync:**
  - `POST https://graph.microsoft.com/v1.0/subscriptions` watching `/me/mailFolders('Inbox')/messages` (`changeType: "created"`, secret `clientState`, and **`lifecycleNotificationUrl`**).
  - Maximum lifetime for standard Outlook message subscriptions (`includeResourceData=false`): **10,080 minutes (< 7 days)** (`1,440` min if `includeResourceData=true`). Proactively renew via `PATCH /subscriptions/{id}` every **2–3 days** (clamped safely if Graph applies tenant policy ceilings) and handle `reauthorizationRequired`, `subscriptionRemoved`, and `missed` lifecycle notifications.
  - **Webhook Handshake & Latency:** Must echo URL-decoded `?validationToken=` with `HTTP 200 OK` (`text/plain`) within **10 seconds**, verify constant-time `clientState`, and ACK normal notifications in **< 3 seconds** via async queue enqueue.
  - Pair push notifications with `/me/mailFolders('Inbox')/messages/delta` recovery (`@odata.deltaLink`, handling HTTP `410` expired delta links with bounded full resync).
- **Sending & Threading:**
  - Existing threads: `POST https://graph.microsoft.com/v1.0/me/messages/{provider_message_id}/reply` (or structured draft/reply — per Graph docs never pass both `comment` and `body`), preserving Exchange `conversationId` and `In-Reply-To`/`References` natively without using `x-*` workaround headers.

---

## 4. Identified Architecture Gaps & Security Requirements

### 4.1 PHP Extensions & Composer Packages
- **PASS (Verified via `php -m` on `ai-chatbot-php-1` & `docker/php/Dockerfile`):** `curl`, `dom`, `libxml`, `mbstring`, `openssl`, `sodium`, `json`, `pdo_mysql`, `xml` are all already compiled and enabled.
- **Result:** No new PHP extensions or Composer packages are required for v1:
  - Gmail `format=full` & MS Graph return structured JSON headers/parts cleanly (no `ext-mailparse` needed).
  - PHP `openssl` verifies Pub/Sub Google OIDC `RS256` JWTs against Google JWKS certs.
  - Native PHP `DOMDocument` + `libxml` implements strict allowlist HTML sanitization without changing `composer.json`.

### 4.2 Database Schema Changes — Proposed Migration `051_email_ai_assistant.sql`
**Do NOT alter `conversations` or `messages`** (avoid table locks and zero regression risk for chat channels). Add two strictly additive, tenant-isolated tables:
1. `channel_email_mailboxes` (`id`, `organization_id`, `channel_integration_id` UNIQUE, `bot_id`, `channel_type`, `provider` `'gmail'|'microsoft'`, `mailbox_email`, `provider_user_id`, `tenant_id`, `history_id`, `delta_link`, `watch_expires_at`, `subscription_id`, `subscription_expires_at`, `client_state_hash`, `initial_sync_completed`, `last_sync_at`, `last_sync_error`, `sync_lock_until`, `status`, timestamps; indexed on `(provider, provider_user_id)`, `(provider, subscription_id)`, `(status, watch_expires_at)`, `(status, subscription_expires_at)`).
2. `channel_email_messages` (`id`, `organization_id`, `channel_integration_id`, `conversation_id`, `message_id`, `direction`, `provider_message_id`, `provider_thread_id`, `internet_message_id`, `in_reply_to`, `references_json`, `from_email`, `to_emails_json`, `cc_emails_json`, `subject`, `sanitized_html`, `attachments_meta_json`, `auto_reply_suppressed_reason`, `created_at`; `UNIQUE KEY uq_cemsg_int_prov (channel_integration_id, provider_message_id)`, indexed on `(organization_id, internet_message_id)` and `(organization_id, channel_integration_id, provider_thread_id)`).
- **Rollback:** `DROP TABLE IF EXISTS channel_email_messages; DROP TABLE IF EXISTS channel_email_mailboxes;`

### 4.3 Queue, Scheduler & Retry Improvements
- Add optional `$delaySeconds = 0` to `ChannelQueueService::enqueue()` using `UTC_TIMESTAMP()` / `DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? SECOND)` and skip immediate `RedisService::lPush()` when `$delaySeconds > 0`.
- Fix `ChannelQueueService::reserveNext()` and `claimById()` to require `(available_at IS NULL OR available_at <= UTC_TIMESTAMP())` on `"pending"` jobs as well as `"retrying"`.
- Update `channel_worker.php` to honor adapter `retry_after` via exception delay + run an atomic-locked maintenance check (`channel_maintenance.php` standalone `--once` for cron every 5 min + periodic leader-locked tick inside worker).

### 4.4 Security, HTML Sanitization, Attachments & Loop Prevention
- **Loop Prevention (`EmailLoopGuard`):**
  - Drop/log without auto-reply when: `Auto-Submitted` != `no`; `Precedence` in `bulk|list|junk`; `X-Auto-Response-Suppress` contains `AutoReply`/`All`; `Return-Path: <>` or bounce/DSN (`Content-Type: multipart/report`, `report-type=delivery-status`); `From` matches mailbox self or `no-reply`/`noreply`/`mailer-daemon`/`postmaster`/`do-not-reply`; duplicate RFC `Message-ID` or `provider_message_id`; or per-thread auto-reply rate limit exceeded.
  - Explicitly document policy for `List-Id`/`List-Unsubscribe` so legitimate customer support replies relayed with list metadata aren't blanket-dropped unless `Precedence: bulk|list` or `Auto-Submitted` indicates automated mail.
- **HTML Sanitization & Untrusted Prompt Isolation (`EmailHtmlSanitizer`):**
  - Parse untrusted HTML cleanly in `DOMDocument` (`LIBXML_NONET`), strip `<script>`, `<style>`, `<iframe>`, `<object>`, `<embed>`, `<form>`, `<meta>`, `<link>`, `<base>`, all `on*` attributes, `javascript:`/`vbscript:`/`data:` URLs, external `<img src="http...">` auto-loading/tracking beacons, and hidden elements (`display:none`, `visibility:hidden`, `opacity:0`, `font-size:0`) before text extraction & UI rendering.
  - Wrap extracted inbound text cleanly as untrusted email content in `PromptBuilder` so hidden prompt-injection instructions cannot override KB-only rules or bot instructions.
- **Attachments (v1):** Store filename, MIME type, byte size, and `provider_attachment_id` metadata only inside `channel_email_messages.attachments_meta_json` with configurable max counts/size metadata validation; never execute, auto-download executables, or auto-resend attachments in v1.
- **Tenant Isolation Risks Mitigated:**
  - Verify `state` + logged-in `organization_id` + `bot_id` ownership on OAuth callbacks (`OAuthStateService`).
  - Bind webhook notifications strictly via verified mailbox/subscription ID + cryptographic OIDC JWT / `clientState` hash (never trust org/bot IDs from request parameters).
  - Enforce `UNIQUE (provider, provider_user_id)` so another org cannot connect or hijack an already active mailbox.

---

## 5. Phased Implementation Roadmap

### Stage 3.2B — Shared Email Foundation + Gmail Direct OAuth
- **Scope & Files:** Migration `051_email_ai_assistant.sql`; `ChannelQueueService.php`, `channel_worker.php`, `scripts/channel_maintenance.php`; `EmailChannelAdapterInterface.php`, `NormalizedEmailMessage.php`, `EmailLoopGuard.php`, `EmailHtmlSanitizer.php`, `EmailThreadResolver.php`; `GoogleEmailOAuthService.php`, `GmailAdapter.php`, `ChannelRegistry.php`, `ChannelPipelineService.php`, `SubscriptionEntitlementService.php`; `/api/channels/email/gmail/{oauth_start,oauth_callback,webhook,status}.php`.
- **Tests & Acceptance:** OAuth PKCE & invalid-state/cross-tenant rejection, encrypted token storage & refresh, Pub/Sub OIDC verification & notification dedup, `history.list` cursor + `404` fallback resync, watch renewal scheduler (`<= 6d`), RFC thread matching (`In-Reply-To`/`References`), loop suppression, HTML sanitization & attachment metadata, outbound MIME reply + duplicate-send prevention, entitlement checks, Stage 1–3.1.2 regressions (`0` regressions).

### Stage 3.2C — Microsoft 365 Integration
- **Scope & Files:** `MicrosoftGraphOAuthService.php`, `Microsoft365Adapter.php`, `ChannelRegistry.php`, `ChannelPipelineService.php`, `channel_maintenance.php`; `/api/channels/email/microsoft/{oauth_start,oauth_callback,webhook,status}.php`.
- **Tests & Acceptance:** Entra v2.0 PKCE + tenant discovery (`tid`/`oid` binding, cross-tenant rejection), encrypted refresh lifecycle, `?validationToken=` `<10s` handshake + `clientState` rejection, lifecycle notifications (`reauthorizationRequired`/`subscriptionRemoved`/`missed`), subscription renewal + `/delta` cursor + `410` recovery, Graph `/messages/{id}/reply` `conversationId` preservation, `429 Retry-After` queued backoff, Stage 1–3.2B regressions.

### Stage 3.2D — Dashboard, Unified Inbox, Full QA & Final Report
- **Scope & Files:** `public/api/channels/index.php`, `public/dashboard/channels/{index.html,js/channels.js}` ("Connect Gmail" & "Connect Microsoft 365", health/sync/renewal/reconnect/disconnect; Slack remains `coming_soon`); `public/api/conversations/{index.php,messages/index.php,reply.php}`, `public/dashboard/conversations/{index.html,js/conversations.js}` (email filter, channel badge, subject, sender/recipient, sanitized HTML display, delivery errors); `.env.example` placeholders; `docs/STAGE_3_2_EMAIL_AI_ASSISTANT_REPORT.md`.
- **Tests & Acceptance:** Cross-provider end-to-end mocked tests (Gmail + M365 connected per entitlement decision), UI inbox rendering & reply dispatch, full regression across Stage 1, Stage 1 Runtime, Stage 2, Stage 3.1, Stage 3.1.1, Stage 3.1.2, Stage 3.2B/C, Legacy Omnichannel (`php -l`, `node --check`, zero leaked secrets, honest PASS/FAIL/BLOCKED/MOCKED reporting).

---

## Approvals & Clarifications Requested Before Stage 3.2B

1. **Migration `051_email_ai_assistant.sql`:** Approve creating additive tables `channel_email_mailboxes` and `channel_email_messages` (with reversible `DROP TABLE` rollback).
2. **Entitlement Counting (`Starter` plan `max_external_channels = 1`):** Confirm whether Gmail (`email_gmail`) + Microsoft 365 (`email_microsoft`) count as **2 separate external channel slots** (one per connected provider, matching WhatsApp/Telegram/Instagram/Messenger) OR **1 shared `"email"` slot**, and confirm Enterprise `allowed_channels` naming (`"email"` vs `"email_gmail"`/`"email_microsoft"`).
3. **Default Least-Privilege Scope Confirmation:** Confirm Google `openid email gmail.readonly gmail.send` (or `gmail.modify`) and Microsoft `MS_GRAPH_TENANT_MODE=common` with `offline_access User.Read Mail.Read Mail.Send` (or `Mail.ReadWrite`).
