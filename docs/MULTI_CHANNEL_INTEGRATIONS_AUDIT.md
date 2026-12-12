# Monk IT X — Multi-Channel Integrations Audit & Implementation Roadmap

**Document Type:** Read-Only Architecture Audit, Gap Analysis & Approval-Gated Roadmap  
**Repository:** `D:\projects\ai-chatbot`  
**Stack Audited:** PHP 8.3 (FPM), MySQL 8.0, Nginx, Redis, Qdrant, Ollama, Docker Compose  
**Scope:** Prepare the four currently marked **Coming Soon** customer channels for future implementation:
1. **Instagram Direct** (`instagram`)
2. **Facebook Messenger** (`messenger`)
3. **Slack Workspace App** (`slack`)
4. **Email AI Assistant** (`email`)

> **Audit Status Notice:** This document was produced under strict read-only audit rules. Zero source files, UI labels ("Coming Soon"), database schemas, migrations, Composer packages, or Docker configurations were modified. No secrets or tokens are included. Verified codebase facts and verified official platform documentation are separated from open product decisions and architectural assumptions throughout.

---

## 1. Existing Architecture Report

### 1.1 Runtime, Container & Dependency Baseline

* **Docker Services (`docker-compose.yml`):** Exactly six containers run in the local stack: `ai-chatbot-nginx-1`, `ai-chatbot-php-1`, `ai-chatbot-mysql-1`, `ai-chatbot-qdrant-1`, `ai-chatbot-ollama-1`, and `ai-chatbot-redis-1`. No dedicated continuous background worker container (e.g., for `scripts/redis_worker.php` or cron) is defined in `docker-compose.yml`.
* **PHP Composer Packages (`composer.json`):** Only `"smalot/pdfparser": "^2.12"` (plus `symfony/polyfill-mbstring` and `App\` PSR-4 autoloading) is installed. No third-party SDKs (Meta Graph SDK, Slack Bolt/SDK, Google API PHP Client, Microsoft Graph SDK, or PHPMailer/symfony-mailer/webklex-imap) are installed. All external HTTP, SMTP socket, and Redis calls use native PHP `curl`, streams/sockets, and `openssl`.
* **Loaded PHP 8.3 Extensions (verified in `ai-chatbot-php-1` & `docker/php/Dockerfile`):** `pdo_mysql`, `curl`, `openssl`, `sodium`, `mbstring`, `xml`, `json`, `zip`, `gd`, `fileinfo`. Crucially, **`imap`, `mailparse`, `sockets`, and `pcntl` are NOT installed/loaded**, which directly impacts raw IMAP polling or MIME email parsing unless pure-PHP libraries or inbound webhook providers are chosen.

### 1.2 Customer Channels UI & Configuration API

* **Channel Catalog (`public/api/channels/index.php`):**
  * Returns 7 channel cards for Customer Workspace -> Channels:
    * `website_widget` (active via `bots`, `api_keys`)
    * `whatsapp` (active via `channel_integrations`)
    * `telegram` (active via `channel_integrations`)
    * `instagram` (`status: 'coming_soon'`, `is_supported: false`)
    * `messenger` (`status: 'coming_soon'`, `is_supported: false`)
    * `slack` (`status: 'coming_soon'`, `is_supported: false`)
    * `email` (`status: 'coming_soon'`, `is_supported: false`)
* **Credential Management (`public/api/channels/config.php`):**
  * `GET` masks secret fields cleanly.
  * `POST` and `DELETE` strictly whitelist `channel_type` to `['whatsapp', 'telegram']`.
  * Encrypts keys `['access_token', 'bot_token', 'verify_token', 'secret_token', 'app_secret']` via `App\Security\CryptoService::encryptFields()` (`enc:v1:` AES-256-GCM envelope using `APP_ENCRYPTION_KEY`) before JSON encoding into `channel_integrations.credentials`.
  * Upserts on `(organization_id, channel_type)` (`UNIQUE KEY idx_org_channel`).
* **Customer Frontend (`public/dashboard/channels/index.html`, `public/dashboard/channels/js/channels.js`):**
  * `channels.js` lines 151–203 render active/setup modals only for `whatsapp` and `telegram`; all other channels render `"Planned Integration"` and a disabled `"Coming Soon"` button.
  * `openChannelConfigModal()` (`channels.js` lines 951–1030) only handles `'whatsapp'` (`#whatsappFields`) and `'telegram'` (`#telegramFields`).
* **Sibling CRM Integrations Page (`public/api/integrations/index.php`, `public/dashboard/integrations/js/integrations.js`):**
  * Separately displays `webhooks` and `rest_api`, plus static `coming_soon` cards including `slack` ("Slack Notifications") and `email_alerts` ("Email Lead Digest"). These are **outbound CRM alert/digest concepts**, distinct from two-way conversational channels (`Slack Workspace App` and `Email AI Assistant`), though Slack OAuth credentials could later share infrastructure if desired.

### 1.3 Live Channel Implementations (WhatsApp & Telegram)

* **WhatsApp Business Cloud API (`public/api/channels/whatsapp/webhook.php`, `status.php`, `app/Services/WhatsAppService.php`):**
  * `GET`: Handles Meta `hub_verify_token` / `hub.challenge` handshake via `WhatsAppService::verifyWebhook()`.
  * `POST`: Rate-limits 120 requests / 60s by IP, decodes JSON, validates `X-Hub-Signature-256` HMAC using `webhook_secret`/`app_secret`/`WHATSAPP_APP_SECRET`, and calls `WhatsAppService::handleMessage()` **synchronously inside the webhook request**.
  * Parses **text messages only** via `WhatsAppService::parseIncoming()`, resolves org/bot from `channel_integrations` via `phone_number_id`, checks quota via `SubscriptionEntitlementService::canSendMessage()`, deduplicates contacts (`ContactService::findOrCreateContact`), looks up/creates `conversations` (`session_id = 'wa_' . from`, `channel = 'whatsapp'`), inserts user message (`is_read = 0`), checks `$convoStatus === 'human'` handover lock, runs `PromptBuilder::matchPureSmalltalk()` or `ConversationMemoryService::loadForTurn()` + `RAGService::retrieveWithDiagnostics()` + `PromptBuilder::build()` + `OllamaService::chat()`, inserts assistant message, sends via Graph API `v21.0/{phoneNumberId}/messages`, and dispatches `WebhookService::dispatch()`.
* **Telegram Bot (`public/api/channels/telegram/webhook.php`, `status.php`, `app/Services/TelegramService.php`):**
  * `POST`-only endpoint; validates `HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN` or `?token=`, rate-limits 120/60s, calls `TelegramService::handleUpdate()` **synchronously**.
  * Iterates active `telegram` rows using `hash_equals` on encrypted secret tokens, mirrors the exact same contact dedup (`metadata->>"$.telegram_chat_id"`), `conversations` (`session_id = 'tg_' . chat_id`, `channel = 'telegram'`), `human` mode block, RAG/Ollama pipeline, outbound `sendMessage`, and `WebhookService::dispatch()` sequence.

### 1.4 Database Schema State (Observed Live MySQL Tables)

| Table | Current Definition / Constraint Findings | Impact on 4 New Channels |
| :--- | :--- | :--- |
| `channel_integrations` | `channel_type enum('whatsapp','telegram') NOT NULL`, `UNIQUE KEY idx_org_channel (organization_id, channel_type)`, `credentials json`, `webhook_secret varchar(255)` | **Blocks** `instagram`, `messenger`, `slack`, `email`. Unique key restricts one org to **1 bot per channel type**. No `external_account_id`, `oauth_refresh_token` expiry, `token_expires_at`, `scopes`, or `health_status` columns. |
| `conversations` | `channel enum('website','whatsapp','telegram') NOT NULL DEFAULT 'website'`, `session_id`, `external_chat_id`, `contact_id`, `status enum('open','human','resolved')`, `is_read`, `context_summary`, `deleted_at` | **Blocks** storing `instagram`, `messenger`, `slack`, `email` as native enum values. Has no `channel_integration_id`, no `external_thread_id` (critical for Slack `thread_ts` and Email `References`/thread ID), or `channel_metadata` JSON. |
| `messages` | `id`, `conversation_id`, `role enum('system','user','assistant','agent')`, `content longtext`, `token_count`, `author_user_id`, `is_human`, `created_at`, `feedback`, `feedback_at`, `feedback_note` | Lacks `external_message_id` (required for deduplication, Slack `ts`, Meta `mid`, Email RFC `Message-ID`), `delivery_status`, `delivery_error`, and `metadata` JSON (subject, attachments, reactions). |
| `contacts` | `organization_id`, `name`, `email`, `phone`, `company`, `normalized_email`, `normalized_phone`, `source`, `tags json`, `metadata json`, `custom_fields json` | `ContactService::findOrCreateContact()` currently matches only `normalized_email`, `normalized_phone`, and `metadata->>"$.telegram_chat_id"`. Needs lookup keys for `igsid`, `psid`, `slack_user_id` (+ workspace `team_id`). |
| `automation_queue` | Exists with `UNIQUE KEY uq_queue_org_event (organization_id, event_id)`, retry/backoff columns (`attempts`, `max_attempts`, `next_retry_at`, `locked_at`), used by `AutomationEngine::processQueue()` | Already implements reliable DB-backed locking and retries, usable for automation workflows. |
| `plans` | `id`, `name`, `slug`, `max_agents`, `monthly_messages_quota`, `max_team_members`, `features` JSON, boolean flags (`allow_widget_customization`, `allow_lead_capture`, `allow_human_handover`, `allow_support_tickets`, `allow_chat_translation`, `allow_advanced_analytics`) | **No per-channel or omnichannel feature flags/quotas** currently exist on `plans`; `SubscriptionEntitlementService` checks `monthly_messages_quota` and feature flags, not `omnichannel` / specific channel tiers. |

### 1.5 Shared Services, Queueing, Inbox, Admin & Analytics

* **Authentication & RBAC (`app/Auth/SaaSAuth.php`, DB `permissions`):**
  * Existing permission keys include `channels.view` (`id=25`), `channels.manage` (`id=26`), `integrations.view` (`id=19`), `integrations.manage` (`id=20`), `conversations.view` (`id=10`), `conversations.manage` (`id=11`). All tenant APIs enforce `SaaSAuth::requireLogin()`, `requireOperationalSubscription()`, `requireBotAccess($botId)`, and CSRF verification.
* **Outbound Human Handover & Automation (`public/api/conversations/reply.php`, `app/Services/AutomationEngine.php`):**
  * `reply.php` lines 105–141 explicitly switch only on `$channel === 'whatsapp'` and `$channel === 'telegram'` when a human agent replies from the dashboard.
  * `AutomationEngine.php` lines 820–843 (`send_channel_message` action) likewise hardcodes only `'whatsapp'` and `'telegram'`, and `SUPPORTED_FIELDS['conversation.channel']` only lists `(website, whatsapp, telegram)`.
* **Conversations Inbox UI & API (`public/api/conversations/index.php`, `public/dashboard/conversations/index.html`, `js/conversations.js`):**
  * `conversations/index.php` lines 170–175 hardcode `CASE WHEN c.channel = 'whatsapp'/'telegram'/'website'` (plus a lead metadata fallback containing `instagram`/`facebook` strings).
  * `conversations/index.html` `#channelFilterSelect` (lines 80–87) already contains `<option value="instagram">` and `<option value="facebook">Facebook Messenger</option>`, while missing `slack` and `email`.
  * `conversations.js` (`applyFilters()` lines 517–524 and `getChannelBadgeHtml()` lines 1949–1990) already has badge HTML for `instagram` and `facebook`, while missing `slack` and `email`.
* **Redis & Workers (`app/Services/RedisService.php`, `scripts/redis_worker.php`, `app/Services/DocumentIngestionService.php`):**
  * `RedisService` provides pure-PHP RESP2 (`ping`, `get`, `setex`, `set`, `del`, `incr`, `ttl`, `lPush`, `rPop`, `lLen`, `getHealth`).
  * Live check confirmed `monkitx:worker:documents:alive` in Redis is `NULL` (no worker daemon running in `docker-compose.yml`). `DocumentIngestionService::dispatchAsync()` falls back to `exec('php process_document.php ... &')` when no worker heartbeat exists. `AutomationEngine::processQueue()` exists and is exposed at `public/api/automation/queue/process.php`, monitored by `public/api/health.php`, but has no scheduled cron/daemon container.
* **Admin, Lifecycle & Analytics Discrepancies (Important Audit Findings):**
  * `public/api/admin/integrations/index.php` (lines 210–228) currently advertises `'messenger'` ("Instagram & Messenger", `'status' => 'beta'`, hardcoding `active_instances: 0`) and `'email'` ("Inbound Email Support", `'status' => 'operational'`, referencing global SMTP `$smtpFrom`), even though **no inbound email parser or Meta Messenger/Instagram webhook exists**.
  * `public/api/admin/agents/index.php` (lines 348–377) only lets Super Admin toggle `['whatsapp', 'telegram']`.
  * `app/Config/SystemSettingsRegistry.php` (line 889) defines `'slack_webhook_url'` marked `'implemented' => false` for future *platform-level* Slack notifications, not customer Slack bots.
  * `app/Services/AnalyticsService.php` (`getChannelPerformance()`, lines 958–1053) counts all `conversations` into `$widgetConv` ("Website Chat Widget") without filtering by `c.channel`, and hardcodes `$whatsappPct = 0.0; $instagramPct = 0.0; $facebookPct = 0.0; $othersPct = 0.0;`!
  * `app/Services/MailService.php` only handles system-wide outbound SMTP via `SystemSettingsService::resolveProviderConfig('smtp')`.
  * `app/Services/AdminLifecycleService.php` line 674 already cleans up `channel_integrations` by `organization_id` during tenant deletion; any new webhook event / OAuth / thread tables must be added there too.

---

## 2. Independent Gap Analyses (The Four "Coming Soon" Channels)

### 2.1 Instagram Direct (`instagram`)

1. **Existing vs UI-Only:**
   * **UI-only** on Customer Channels (`public/api/channels/index.php`).
   * Conversations UI (`conversations/index.html` & `conversations.js`) already renders `instagram` filter and badge SVGs, and `AnalyticsService` lists an `instagram` slot hardcoded to `0`.
   * Admin integrations endpoint (`public/api/admin/integrations/index.php`) mentions `"Instagram & Messenger"` as `'beta'`, with zero backing webhook/API code.
2. **Missing Components:**
   * **Backend:** OAuth callback + token exchange handler, webhook endpoint (`GET` verification + `POST` `X-Hub-Signature-256` validation + async queue handoff), `InstagramService` (inbound parser handling `entry[].messaging[]`, `mid` deduplication, `is_echo` loop filtering, story-mention/icebreaker/quick-reply handling, outbound Send API, user profile fetch for `IGSID` -> username/name), 60-day token refresh job.
   * **Frontend:** Replace manual token copy-paste with `"Connect with Instagram"` / Meta OAuth flow (or Business Portfolio selector when a Meta account manages multiple IG Business accounts) + agent selector + webhook health badge.
   * **Database:** Support `instagram` in `channel_integrations` & `conversations.channel`, token expiry/refresh columns, `external_account_id` (`ig_id`), `channel_webhook_events` dedup, `messages.external_message_id` (`mid`), `contacts` lookup by `igsid`.
3. **Official APIs, Permissions & Credentials (Verified via Meta Developer Documentation):**
   * **Auth Paths:** Meta supports (a) **Instagram API with Instagram Login** (direct Instagram Business Login using `graph.instagram.com`, exchanging a 1h code for a **60-day long-lived Instagram User Access Token**, refreshed via `GET https://graph.instagram.com/refresh_access_token?grant_type=ig_refresh_token` when >=24h old and unexpired) OR (b) **Instagram API with Facebook Login** (linking an Instagram Professional account to a Facebook Page, using `graph.facebook.com` + Page Access Token).
   * **Scopes (Instagram Login):** `instagram_business_basic`, `instagram_business_manage_messages` (older `business_manage_messages` is deprecated). *(Facebook Login path uses `instagram_basic`, `instagram_manage_messages`, `pages_manage_metadata`, `pages_show_list`.)*
   * **Webhooks & Send API:** Subscribe to Instagram webhooks (`messages`, `messaging_postbacks`, optionally `message_reactions`). Outbound messages `POST https://graph.instagram.com/v21.0/me/messages` (or `<IG_ID>/messages`) with `recipient: { id: <IGSID> }` and `message: { text: ... }` (`object: "instagram"` in webhook).
   * **Platform Credentials Required (Env/Vault):** Meta App ID, Meta App Secret (for `X-Hub-Signature-256` HMAC and OAuth code exchange), Webhook Verify Token.
4. **Platform Restrictions & Approvals:**
   * Customer must have an **Instagram Professional account (Business or Creator)** and enable Connected Tools / Allow Access to Messages in Instagram Settings.
   * **24-Hour Messaging Window:** Standard replies are restricted to 24 hours after the user's last inbound message (outside 24h requires policy-approved `HUMAN_AGENT` tag workflows where permitted, or fails with Meta policy error).
   * **App Review:** Production access for external tenants requires **Meta Business Verification** and **App Review** screencasts/justification for `instagram_business_manage_messages` (or `instagram_manage_messages`).
5. **Inbound/Outbound AI & Inbox Flow:**
   * Webhook verifies `X-Hub-Signature-256`, deduplicates `mid`, ignores `message.is_echo`, enqueues job -> worker maps `recipient.id` (`ig_id`) to `channel_integrations`, checks quota, resolves/creates Contact (`metadata.igsid`) and Conversation (`session_id = "ig_{ig_id}_{igsid}"`, `channel = 'instagram'`), checks `status === 'human'`, invokes `ConversationMemoryService` + `RAGService` + `PromptBuilder` + `OllamaService`, sends reply via Graph API, saves `external_message_id`. Human handover in `reply.php` dispatches via `InstagramService::sendMessage()`.
6. **Confirmed vs Unresolved:**
   * *Confirmed:* Webhook format, `X-Hub-Signature-256`, 60-day refresh rule (`graph.instagram.com/refresh_access_token`), 24h window, App Review mandate.
   * *Unresolved Product Decision:* Whether to implement **Instagram Login** (`graph.instagram.com` — cleaner onboarding without requiring a linked Facebook Page) vs **Facebook Login** (single Meta Login flow covering both Instagram + Messenger). Using Instagram Login simplifies customer onboarding; supporting Meta Unified Business Login simplifies shared Meta App management.

---

### 2.2 Facebook Messenger (`messenger`)

1. **Existing vs UI-Only:**
   * **UI-only** on Customer Channels (`messenger` coming soon). `conversations/index.html` and `conversations.js` already include `facebook` filter/badge, while `AnalyticsService` hardcodes Facebook `0%` and `admin/integrations/index.php` mislabels `'messenger'` as `"Instagram & Messenger"` (`beta`).
2. **Missing Components:**
   * **Backend:** Meta Facebook OAuth callback, Page selector (`/me/accounts` returning `{ page_id, page_name, page_access_token }`), webhook subscription (`POST /{page-id}/subscribed_apps`), `MessengerService` (`POST /api/channels/messenger/webhook.php` with `GET` verify + `X-Hub-Signature-256` + async processing), echo filter (`message.is_echo`), Page-Scoped ID (`PSID`) profile enrichment, typing/sender_action indicator (`typing_on`), outbound `/{version}/{page_id}/messages` (`messaging_type: "RESPONSE"` or `"MESSAGE_TAG"` + `tag: "HUMAN_AGENT"` when appropriate).
   * **Frontend:** Meta OAuth button + Page picker modal (since a single Facebook user often admins multiple Pages), Page connection status, disconnect/unsubscribe cleanup.
   * **Database:** Support `messenger` in `channel_integrations` & `conversations.channel`, store encrypted Page Access Token + `page_id`, `contacts` lookup by `psid`.
3. **Official APIs, Permissions & Credentials (Verified via Meta Messenger Platform Docs):**
   * **OAuth & Scopes:** Facebook Login for Business -> permissions `pages_messaging`, `pages_show_list`, `pages_manage_metadata` (required to subscribe Page webhooks). Exchanging user token to get a Page Access Token allows deriving a **non-expiring Page Access Token** once converted from a long-lived User Access Token (still invalidatable if password/permissions change).
   * **Webhooks & Send API:** Webhook object `"page"`, fields `messages`, `messaging_postbacks`, `message_deliveries`, `message_reads`. Signatures use `X-Hub-Signature-256` (`sha256=` + HMAC-SHA256 of raw body using Meta App Secret, verified via `hash_equals()`). Send API endpoint: `https://graph.facebook.com/v21.0/{page_id}/messages` (already aligned with WhatsApp `v21.0`).
4. **Platform Restrictions & Approvals:**
   * **24-Hour Standard Messaging Window:** Free-form AI replies valid within 24 hours of last inbound user message (`messaging_type: RESPONSE`).
   * **`HUMAN_AGENT` Message Tag:** Extends manual human support replies up to **7 days** after user's last message; strictly prohibited for automated AI/bot or marketing replies (enforced well by distinguishing `reply.php` human handover vs automated AI turns!). Requires separate App Review approval for `Human Agent` feature/permission if used.
   * **Meta App Review & Business Verification:** Mandatory before non-tester Facebook Pages can connect.
5. **Inbound/Outbound AI & Inbox Flow:**
   * Inbound webhook verifies `X-Hub-Signature-256`, ignores `is_echo` and non-user events unless tracking delivery receipts, deduplicates `mid`, enqueues -> worker looks up `channel_integrations` by `external_account_id = page_id`, dedups Contact (`metadata.psid`), opens/updates `conversations` (`session_id = "fb_{page_id}_{psid}"`, `channel = 'messenger'`), skips AI if `status === 'human'`, runs RAG/Ollama, replies with `RESPONSE`, records `mid`.
6. **Confirmed vs Unresolved:**
   * *Confirmed:* `pages_messaging` + `pages_manage_metadata` + `pages_show_list`, `X-Hub-Signature-256`, 24h window, 7-day `HUMAN_AGENT` tag strictly for human replies, Page selection requirement.
   * *Unresolved:* Whether the customer platform wants `messenger` normalized as `'messenger'` everywhere (note `conversations/index.html` and `conversations.js` currently use string `'facebook'` while `api/channels/index.php` uses id `'messenger'` — these must be unified to one canonical key, recommended `'messenger'` in DB with UI matching both or updating UI filter cleanly).

---

### 2.3 Slack Workspace App (`slack`)

1. **Existing vs UI-Only:**
   * **UI-only** on Customer Channels (`slack` coming soon) and on Integrations (`slack` notifications coming soon). Conversations UI (`conversations/index.html`, `conversations.js`) and `AnalyticsService` have **zero** Slack filters, badges, or icons (only a single unused CSS class `.channel-icon-slack` in `admin-common.css`). `SystemSettingsRegistry` has an unimplemented platform-level `slack_webhook_url` setting unrelated to multi-tenant Slack bots.
2. **Missing Components:**
   * **Backend:** Slack OAuth 2.0 v2 install (`oauth.v2.access`) + state validation, unified Events API webhook receiver (`POST /api/channels/slack/events.php`) supporting `url_verification` challenge, `X-Slack-Signature` (`v0=`) + `X-Slack-Request-Timestamp` replay check (`<= 300s`), `X-Slack-Retry-Num` / `event_id` deduplication, **immediate <3s HTTP `200 OK` response after queueing**, `SlackService` (loop filtering for `bot_id` / `subtype === 'bot_message'` / own `bot_user_id`, channel vs DM vs thread `thread_ts` mapping, `users.info` profile lookup, `chat.postMessage` with Slack `mrkdwn` conversion & 1 msg/sec rate-limit/429 `Retry-After` handling, optional OAuth token rotation).
   * **Frontend:** `"Add to Slack"` OAuth button, connected Workspace name (`team_name`) + Bot User ID display, channel behavior config (respond to `@mentions`, DMs, and/or selected channels), Conversations inbox badge/filter for `slack`.
   * **Database:** Support `slack` in `channel_integrations` (`external_account_id = team_id`, bot token, optional refresh token/expiry, `bot_user_id`, installed `scopes`, config JSON), `conversations` (`external_thread_id` for `channel_id:thread_ts` thread mapping), `channel_webhook_events` (keyed by Slack `event_id`).
3. **Official APIs, Permissions & Credentials (Verified via Slack API Docs):**
   * **OAuth 2.0 v2 (`oauth/v2/authorize` & `oauth.v2.access`):** Bot token scopes typically needed: `app_mentions:read`, `im:history`, `im:read`, `im:write` (or `chat:write`), `channels:history` / `groups:history` (only if listening in public/private channels beyond `@mentions`), `users:read` (optional `users:read.email` for CRM contact linking).
   * **Events API Subscriptions:** `app_mention`, `message.im`, optionally `message.channels` / `message.groups`, `app_uninstalled`, `tokens_revoked`.
   * **Webhook Verification:** `X-Slack-Signature` (`v0=` + HMAC-SHA256 of `"v0:{timestamp}:{raw_body}"` using **Slack Signing Secret** via `hash_equals()`) + reject if `abs(time() - timestamp) > 300`.
   * **Platform Credentials:** Slack Client ID, Client Secret, Signing Secret (and optional App Directory public distribution config).
4. **Platform Restrictions & Approvals:**
   * **Strict 3-Second ACK Deadline (CRITICAL):** Slack declares failure and retries (up to 3x with `X-Slack-Retry-Num`) if HTTP `200` takes >3s. **Ollama (`qwen3:0.6b`) + RAG takes multiple seconds**, so **synchronous webhook execution (as used in WhatsApp/Telegram) will ALWAYS fail Slack retries**. **An asynchronous queue + running background worker is a hard prerequisite for Slack.**
   * **Rate Limits:** `chat.postMessage` guideline ~1 message per second per channel; must handle HTTP `429` + `Retry-After` backoff.
   * **Token Rotation:** Granular Slack apps support expiring tokens + refresh tokens (`oauth.v2.access` with `grant_type=refresh_token`); once enabled on a Slack App it cannot be disabled.
   * **Slack App Directory Review:** Public multi-tenant distribution requires formal Slack review (privacy policy, deduplication proof, `X-Slack-Signature` verification, uninstall handling, least-privilege scopes — e.g. avoiding broad `channels:history` if `@mentions` + DMs suffice).
5. **Inbound/Outbound AI & Inbox Flow:**
   * Webhook verifies timestamp + `X-Slack-Signature`, handles `url_verification`, drops bot self-messages (`bot_id`, `subtype === 'bot_message'`, `event.user === bot_user_id`), deduplicates `event_id` in `channel_webhook_events`, pushes job to Redis/DB queue, returns HTTP `200` in <50ms. Worker runs RAG/Ollama using thread key `thread_ts ?: ts` -> maps Conversation `session_id = "slack_{team_id}_{channel_id}_{thread_ts}"`, Contact (`metadata.slack_user_id`, plus email if `users:read.email` enabled), and calls `chat.postMessage` with `thread_ts` so replies stay threaded. Human handover via `reply.php` posts to the same `(channel_id, thread_ts)` as team agent reply.
6. **Confirmed vs Unresolved:**
   * *Confirmed:* 3s timeout & retry headers, `v0:` signature & 300s timestamp window, `bot_id`/`subtype` loop guard, `chat.postMessage` rate limit, App Directory requirements.
   * *Unresolved Product Decisions:* (a) Should the Slack bot reply only to `@mentions` + DMs (easier App Directory approval, lower noisy LLM cost) or all messages in invited channels? (b) Should human agent names/avatars show via bot text prefix (`*Agent Alice:* ...`) since `chat:write.customize` requires extra scope? (c) Enable Slack Token Rotation from Day 1?

---

### 2.4 Email AI Assistant (`email`)

1. **Existing vs UI-Only:**
   * **UI-only** on Customer Channels (`email` coming soon) and Integrations (`email_alerts` digest). Conversations UI has **no** `email` filter/badge.
   * `public/api/admin/integrations/index.php` lines 220–228 erroneously report `"Inbound Email Support"` as `'operational'` based solely on platform SMTP settings in `MailService.php`, even though `MailService.php` only sends transactional/system emails (`sendSmtpSocket`) and has **zero inbound email ingestion, IMAP client, MIME parser, or per-tenant email mailbox OAuth/routing**.
   * `ai-chatbot-php-1` does **not** have `ext-imap`, `ext-mailparse`, or `ext-sockets` installed.
2. **Missing Components:**
   * **Backend:**
     * Mailbox / inbound provider connector supporting chosen transport(s) — Option A: **Custom/Managed Inbound Parse Webhook** (SendGrid Inbound Parse / Postmark Inbound / Mailgun Routes / AWS SES) + per-tenant verified domain/forwarding alias (`support+{org}@...` or customer custom domain MX/DKIM/SPF) + RFC 5322 MIME parser; Option B: **Google Workspace / Gmail OAuth 2.0** (`users.watch` + Google Cloud Pub/Sub push webhook + Gmail History API + `messages.send` MIME); Option C: **Microsoft 365 / Graph API OAuth** (`/subscriptions` mail webhooks + `sendMail`); Option D: **Custom IMAP/SMTP** (requires pure-PHP IMAP/SMTP or adding `ext-imap` + polling worker).
     * `EmailChannelService`: **RFC 3834 loop prevention** (`Auto-Submitted != no`, `Precedence: bulk/list/junk`, null `MAIL FROM <>`, known `noreply@`/`mailer-daemon@` filters), quoted-reply stripping (avoid feeding entire 20-email quote chains into Qdrant/Ollama prompts!), HTML-to-clean-text extraction, RFC 5322 `Message-ID`, `In-Reply-To`, and `References` header management for thread continuity, per-sender/domain rate limiting, attachment handling policy.
     * Outbound sender per tenant (never leak another tenant's email or send from untrusted domain without SPF/DKIM).
   * **Frontend:** Email connection setup wizard (connect Gmail/Microsoft OAuth or configure forwarding/custom domain DNS verification records SPF/DKIM/DMARC/MX + sender name + signature + auto-reply vs draft-only mode toggle), Conversations inbox email thread rendering (Subject header, To/CC metadata, HTML-sanitized display, quoted history collapse).
   * **Database:** Support `email` in `channel_integrations` & `conversations.channel`; store `external_thread_id` (Gmail `threadId` or canonical root RFC `Message-ID`), `subject`, RFC `References` chain in `conversations`/`messages`; deduplicate by RFC `Message-ID` / provider `historyId`.
3. **Official APIs, Permissions & Credentials (Verified via Google, Microsoft, & Email ESP Docs):**
   * **Gmail API:** `users.watch()` -> Cloud Pub/Sub -> HTTPS webhook push; scopes `gmail.readonly` / `gmail.modify` / `gmail.send` are **Google Restricted Scopes**. Public SaaS usage mandates **Google OAuth App Verification + annual CASA Tier 2 security assessment** (DAST + OWASP ASVS SAQ by an authorized App Defense Alliance lab + Letter of Validation).
   * **Microsoft Graph Mail:** `/subscriptions` on `/me/messages` -> HTTPS webhook notification + `Mail.ReadWrite` / `Mail.Send`; requires **Microsoft Entra Multi-tenant Publisher Verification / Attestation** + periodic subscription renewal (<3 days max expiry for mail subscriptions).
   * **Inbound Parse Webhooks (Postmark Inbound / Mailgun Routes / SendGrid Inbound Parse):** Zero per-customer OAuth CASA hurdle if customers forward their support address (e.g., `support@acme.com`) to a tenant-specific platform address (`acme@inbound.monkitx.com`) or verify DNS records (SPF/DKIM/Return-Path) on an ESP. Preserves `Auto-Submitted`, `In-Reply-To`, `References` in structured JSON/MIME payloads.
4. **Platform Restrictions & Approvals:**
   * **Infinite Auto-Responder Loops:** Must drop `Auto-Submitted: auto-generated` / `auto-replied`, `Precedence: bulk|junk|list`, `X-Autoreply`, bounce `MAIL FROM: <>`, and messages matching the bot's own connected address; outbound emails MUST include `Auto-Submitted: auto-replied` (or `auto-generated` for system notices) per **RFC 3834**.
   * **Deliverability & Anti-Spoofing:** Sending from custom customer domains requires verified DKIM/SPF/DMARC; otherwise emails land in spam or get rejected.
   * **Compliance/Security:** Gmail Restricted Scopes require **CASA Tier 2 (~annual paid audit)** — a major timeline and cost blocker compared to Email Forwarding + ESP Inbound/Outbound!
5. **Inbound/Outbound AI & Inbox Flow:**
   * Inbound mail arrives (webhook/PubSub/Graph/poll) -> authenticate sender webhook/signature -> check RFC `Message-ID` idempotency -> run RFC 3834 loop filters -> strip HTML/signatures/quoted replies -> match Contact by `ContactService::normalizeEmail($fromEmail)` -> match Conversation by `References`/`In-Reply-To`/provider `threadId` (`session_id = "email_{integration_id}_{thread_hash}"`, fallback subject+participant window) -> check `status === 'human'` handover -> run `RAGService` + `OllamaService` (email-tuned `PromptBuilder` instructions for greeting/sign-off/subject) -> send MIME reply preserving `In-Reply-To` & `References` + `Auto-Submitted: auto-replied` -> persist `external_message_id` (`Message-ID`). Human handover in `reply.php` dispatches an agent email onto the same thread.
6. **Confirmed vs Unresolved:**
   * *Confirmed:* Missing `ext-imap`/`ext-mailparse`/`ext-sockets` in PHP container; Google CASA Tier 2 mandate for `gmail.modify`/`gmail.readonly`/`gmail.send`; Microsoft Graph webhook subscription renewal lifecycle; RFC 3834 & `In-Reply-To`/`References` requirements.
   * *Unresolved Product Decision:* Primary Email ingestion architecture for v1 — **Option 1 (Recommended for speed & zero CASA bottleneck): Managed Inbound Forwarding / ESP Webhook (Postmark/Mailgun/SES)** with optional custom-domain DKIM, vs **Option 2: Native Gmail/Microsoft 365 OAuth** (requires CASA Tier 2), vs **Option 3: Draft-Only / Human-in-the-loop vs Auto-Send mode**.

---

## 3. Proposed Shared Database Design

All schema changes must follow the existing numbering convention in `database/migrations/` (currently ending at `048_conversations_inbox_states.sql`), using additive, idempotent `049_*` SQL migrations and preserving all existing WhatsApp, Telegram, Website, and Usage data.

### 3.1 `channel_integrations` Evolution

**Problem:** Current `channel_type enum('whatsapp','telegram')` and `UNIQUE KEY idx_org_channel (organization_id, channel_type)` prohibit adding new channels, prohibit connecting multiple bots/accounts per organization on the same channel type, and lack OAuth token lifecycle fields.

**Proposed Schema Changes (`049_multichannel_foundation.sql`):**
* Expand `channel_type` to `ENUM('whatsapp','telegram','instagram','messenger','slack','email') NOT NULL` (or `VARCHAR(32)` + app validation if avoiding future `ALTER TABLE` locks — `VARCHAR(32)` is safer for zero-downtime future channels; confirm preference before migration).
* Add columns:
  * `external_account_id VARCHAR(255) NULL` — canonical external identifier (`phone_number_id`, `ig_id`, `page_id`, Slack `team_id`, email address / inbound token) for O(1) webhook routing without scanning & decrypting all tenant rows like `TelegramService` currently has to do!
  * `external_account_name VARCHAR(255) NULL` — display label (e.g., `@acme_ig`, `Acme Facebook Page`, `Acme Slack Workspace`, `support@acme.com`).
  * `auth_type ENUM('token','oauth2','webhook_forward','imap_smtp') NOT NULL DEFAULT 'token'`
  * `token_expires_at DATETIME NULL`, `refresh_after_at DATETIME NULL` — drives automated token refresh workers (Instagram 60d, Slack rotation, Gmail/MS OAuth).
  * `scopes JSON NULL` — granted OAuth scopes for capability checks & auditability.
  * `config JSON NULL` — non-secret channel behavior settings (Slack reply mode `@mention|dm|all`, Email auto-reply vs draft-only, custom signature, greeting toggles).
  * `health_status ENUM('healthy','degraded','token_expired','error','disconnected') NOT NULL DEFAULT 'healthy'`
  * `last_error TEXT NULL`, `last_health_check_at DATETIME NULL`, `last_event_at DATETIME NULL`
* **Key/Index Strategy:**
  * Drop `UNIQUE KEY idx_org_channel (organization_id, channel_type)`.
  * Replace with `UNIQUE KEY uq_channel_ext_acct (channel_type, external_account_id)` (prevents cross-tenant hijacking where two orgs accidentally bind the same Page ID, IG ID, Slack Team ID, or Email route!) plus `KEY idx_org_bot_channel (organization_id, bot_id, channel_type)`.
  * *Migration Safety:* Backfill `external_account_id` for existing active WhatsApp rows from `JSON_UNQUOTE(JSON_EXTRACT(credentials, '$.phone_number_id'))` and Telegram rows from `bot_id`/hashed token prefix before applying new unique constraint.

### 3.2 `conversations` & `messages` Extensions

**On `conversations`:**
* Expand `channel` from `ENUM('website','whatsapp','telegram')` to include `'instagram','messenger','slack','email'` (recommend `ENUM('website','whatsapp','telegram','instagram','messenger','slack','email')` to preserve compatibility with `Conversations` API queries while covering all 7 channels).
* Add columns:
  * `channel_integration_id BIGINT UNSIGNED NULL` (indexed FK-safe reference to `channel_integrations.id` so multi-page / multi-workspace / multi-inbox orgs know *which* connected account received the conversation and must send replies!).
  * `external_thread_id VARCHAR(255) NULL` (Slack `thread_ts`, Email canonical thread root `Message-ID` / Gmail `threadId`, Meta conversation/thread ref).
  * `subject VARCHAR(500) NULL` (Email subject).
  * `window_expires_at DATETIME NULL` (Tracks Meta's **24-hour messaging window** for Instagram & Messenger and 7-day `HUMAN_AGENT` eligibility!).
  * `channel_metadata JSON NULL` (e.g., Slack `channel_id`, Email `references`, `reply_to`, `cc`, IG story reply context).
* Add indexes: `KEY idx_conv_bot_ext_thread (bot_id, channel, external_chat_id, external_thread_id(100))`, `KEY idx_conv_channel_int (channel_integration_id)`.

**On `messages`:**
* Add columns:
  * `external_message_id VARCHAR(255) NULL` (Meta `mid`, Slack `ts`, RFC `Message-ID`)
  * `delivery_status ENUM('pending','queued','sent','delivered','read','failed') NOT NULL DEFAULT 'sent'`
  * `delivery_error VARCHAR(500) NULL`
  * `metadata JSON NULL` (attachments metadata, Slack `ts`, Email headers `in_reply_to`, postback payload, `messaging_type` used).
* Add index: `KEY idx_msg_conv_ext (conversation_id, external_message_id)`.

### 3.3 Idempotency, OAuth State & Async Queue Tables

1. **`channel_webhook_events`** (Deduplication & Replay Guard across retries — critical for Slack 3s retries, Meta duplicate webhook deliveries, Email ESP retries):
   ```sql
   id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
   channel_type VARCHAR(32) NOT NULL,
   external_event_id VARCHAR(255) NOT NULL,
   organization_id BIGINT UNSIGNED NULL,
   channel_integration_id BIGINT UNSIGNED NULL,
   payload_hash CHAR(64) NOT NULL,
   status ENUM('received','queued','processed','ignored','failed') NOT NULL DEFAULT 'received',
   attempts INT UNSIGNED NOT NULL DEFAULT 0,
   error_message TEXT NULL,
   received_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
   processed_at DATETIME NULL,
   UNIQUE KEY uq_channel_ext_event (channel_type, external_event_id),
   KEY idx_cwe_status_received (status, received_at)
   ```
2. **`channel_oauth_states`** (CSRF/PKCE state store for Meta/Slack/Google/Microsoft OAuth redirects; stored server-side or Redis with 10-min TTL):
   ```sql
   id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
   state_token CHAR(64) NOT NULL UNIQUE,
   organization_id BIGINT UNSIGNED NOT NULL,
   user_id BIGINT UNSIGNED NOT NULL,
   bot_id BIGINT UNSIGNED NOT NULL,
   channel_type VARCHAR(32) NOT NULL,
   code_verifier VARCHAR(128) NULL,
   expires_at DATETIME NOT NULL,
   consumed_at DATETIME NULL,
   created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
   ```
3. **`channel_jobs`** (MySQL durable fallback / DLQ alongside Redis `monkitx:queue:channels`, mirroring `automation_queue` locking so webhooks return HTTP `200` in <50ms even if Redis is temporarily degraded).
4. **Tenant Deletion Hook:** Update `App\Services\AdminLifecycleService::purgeTenant()` to purge `channel_webhook_events`, `channel_oauth_states`, and `channel_jobs` alongside `channel_integrations`.

---

## 4. Proposed API, OAuth, Queueing & Webhook Architecture

The goal is a **single reusable omnichannel pipeline** that extends existing services rather than duplicating AI/RAG/CRM/inbox logic across four copy-pasted services.

```
[Meta IG Webhook] ──┐
[Meta FB Webhook] ──┼─▶ Verify Signature (<10ms) ─▶ Idempotency Check (`channel_webhook_events`)
[Slack Events]    ──┤        │
[Email Inbound]   ──┘        ▼ (HTTP 200 ACK < 50ms)
                      Enqueue Job (Redis `monkitx:queue:channels` + MySQL `channel_jobs` fallback)
                             │
                             ▼ (Dedicated `php_worker` container running `scripts/channel_worker.php`)
                      Resolve Adapter (`ChannelAdapterInterface`: Instagram/Messenger/Slack/Email/WhatsApp/Telegram)
                             │
                             ├── Loop / Bot-echo / RFC 3834 filter
                             ├── Subscription quota (`SubscriptionEntitlementService::canSendMessage`)
                             ├── Contact Dedup (`ContactService::findOrCreateContact` + channel key lookup)
                             ├── Conversation / Thread lookup (`session_id`, `external_chat_id`, `external_thread_id`)
                             ├── Save inbound message (`external_message_id`, `is_read = 0`) + `WebhookService::dispatch`
                             ├── If `conversation.status === 'human'` ─▶ STOP AI (inbox handover stays active)
                             ├── AI Pipeline (`PromptBuilder` + `ConversationMemoryService` + `RAGService` + `OllamaService` + `AIUsageTracker`)
                             ├── Outbound Send via Adapter (respects 24h Meta window, Slack 429 backoff, Email `References`/headers)
                             └── Save outbound message + `delivery_status` + `external_message_id`
```

### 4.1 Core Abstractions (`app/Services/Channels/`)

* **`ChannelAdapterInterface`**:
  * `getChannelType(): string`
  * `verifyWebhookRequest(array $headers, string $rawBody, array $query): array` (signature/timestamp/challenge handling)
  * `parseInboundEvents(array $payload, array $headers): array` (normalizes into `InboundChannelMessage` DTOs: `externalEventId`, `externalAccountId`, `senderId`, `senderName`, `senderEmail`, `threadId`, `messageId`, `text`, `attachments`, `isEcho`, `isAutomatedLoop`, `metadata`)
  * `sendMessage(array $integration, array $conversation, string $text, array $options = []): array` (`['success' => bool, 'external_message_id' => ?string, 'error' => ?string, 'rate_limited_after' => ?int]`)
  * `refreshCredentialsIfNeeded(PDO $pdo, array $integration): array`
  * `testHealth(array $integration): array`
* **`ChannelPipelineService`** (eliminates the copy-pasted 200 lines currently duplicated between `WhatsAppService::handleMessage` and `TelegramService::handleUpdate`):
  * Receives normalized `InboundChannelMessage`, acquires tenant/bot/quota checks, runs `ContactService`, manages `conversations` & `messages`, checks `human` handover status, executes `PromptBuilder` + `ConversationMemoryService` + `RAGService` + `OllamaService` (`request_source` = channel type for `AIUsageTracker`), dispatches adapter `sendMessage()`, updates `messages.delivery_status`, and dispatches `WebhookService::dispatch()` + `AutomationEngine::enqueueEvent()`.
* **`ChannelRegistry`**: Maps `channel_type` -> adapter class, credential secret keys for `CryptoService`, and capabilities (`supports_oauth`, `has_24h_window`, `supports_threading`, `supports_human_agent_tag`).

### 4.2 API Endpoints

* **OAuth Flow (Protected by `SaaSAuth::requireLogin()`, `requireOperationalSubscription()`, `requirePermission('channels.manage')`, `requireBotAccess($botId)`):**
  * `GET /api/channels/oauth/start.php?channel={instagram|messenger|slack|email_gmail|email_m365}&bot_id={id}` -> creates `channel_oauth_states` entry, redirects user to provider OAuth consent screen.
  * `GET /api/channels/oauth/callback.php?channel={...}&state={...}&code={...}` -> validates state/CSRF/expiry, exchanges `code` server-side for tokens, handles multi-resource discovery (e.g., Facebook Pages list or IG Business account selection stored ephemerally in session/pending selection state), encrypts credentials via `CryptoService`, persists `channel_integrations`.
  * `POST /api/channels/config.php` & `DELETE /api/channels/config.php` -> extended from `['whatsapp', 'telegram']` to all 6 external channels, enforcing `external_account_id` uniqueness and calling remote webhook unsubscribe/revoke where supported on disconnect.
  * `GET /api/channels/{channel}/status.php` & `POST /api/channels/health-check.php` -> live token validity, webhook verification, and expiry status (`healthy` / `token_expired` / `error`).
* **Webhook Endpoints (Public HTTPS + Strict Cryptographic Verification + IP/Account Rate Limiting):**
  * `GET|POST /api/channels/instagram/webhook.php` (`hub.challenge` + `X-Hub-Signature-256` with Meta App Secret via `hash_equals()`)
  * `GET|POST /api/channels/messenger/webhook.php` (`hub.challenge` + `X-Hub-Signature-256`)
  * `POST /api/channels/slack/events.php` (`url_verification` challenge + `X-Slack-Signature` `v0=` + `abs(time() - timestamp) <= 300`, instant enqueue + `200 OK`)
  * `POST /api/channels/email/inbound.php` (ESP webhook HMAC signature / Google Pub/Sub OIDC token / Microsoft Graph `validationToken` + `clientState` verification)
* **Human Handover & Automations Reuse:**
  * Update `public/api/conversations/reply.php` and `app/Services/AutomationEngine.php` (`send_channel_message`) to delegate outbound delivery through `ChannelRegistry::adapterFor($channel)->sendMessage(...)` rather than `if ($channel === 'whatsapp') elseif ($channel === 'telegram')`.
  * For Messenger/Instagram human replies sent past 24h (within 7d), `MessengerService`/`InstagramService` checks `window_expires_at` and attaches Meta's `HUMAN_AGENT` tag *only* when `$isHuman === true` (never for AI messages).

### 4.3 Worker & Queue Operations

* Add a dedicated `php_worker` service to `docker-compose.yml` running a supervised PHP CLI supervisor/entrypoint executing:
  1. `scripts/channel_worker.php` (pops from Redis `monkitx:queue:channels` with fallback poll on `channel_jobs`, refreshes expiring OAuth tokens, sets Redis health heartbeat `monkitx:worker:channels:alive`),
  2. Existing `scripts/redis_worker.php` (fixing the currently unstarted document worker heartbeat),
  3. Periodic `AutomationEngine::processQueue()` runner.
* Extend `public/api/health.php` to report `channel_worker` heartbeat & `channel_jobs` queue lag/failures.

---

## 5. External Account, App Review & Credential Requirements

| Channel | Developer Portal & Account Prereqs | Required Env Vars / Platform Secrets (Never Tenant-Editable) | App Review / Compliance Gate | Estimated External Lead Time (Assumed/Typical) |
| :--- | :--- | :--- | :--- | :--- |
| **Instagram Direct** | Meta Developer App with **Instagram** product; customers need **Instagram Professional (Business/Creator)** account with message access enabled | `META_APP_ID` / `INSTAGRAM_APP_ID`, `META_APP_SECRET` / `INSTAGRAM_APP_SECRET`, `META_OAUTH_REDIRECT_URI`, `META_WEBHOOK_VERIFY_TOKEN` | **Meta Business Verification** + **App Review** for `instagram_business_basic` & `instagram_business_manage_messages` | Requires privacy policy URL, test video screencasts, Business Verification docs (typically days–weeks) |
| **Facebook Messenger** | Meta Developer App with **Messenger** product; customers need Admin role on a **Facebook Page** | `META_APP_ID`, `META_APP_SECRET`, `META_OAUTH_REDIRECT_URI`, `META_WEBHOOK_VERIFY_TOKEN` (can share Meta App with IG Facebook Login) | **Meta Business Verification** + **App Review** for `pages_messaging`, `pages_show_list`, `pages_manage_metadata`, plus `Human Agent` if >24h handover used | Same Meta App Review pipeline as IG |
| **Slack Workspace App** | Slack App on `api.slack.com` with **OAuth & Permissions** + **Event Subscriptions** + public distribution enabled | `SLACK_CLIENT_ID`, `SLACK_CLIENT_SECRET`, `SLACK_SIGNING_SECRET`, `SLACK_OAUTH_REDIRECT_URI` | Works immediately in customer's *custom/unlisted* install once distributed; **Slack App Directory Review** required for listed marketplace app | Directory security/UX review requires deduplication, signature validation, clean scope justification |
| **Email AI (Option A: ESP Inbound + Verified Domain)** | Multi-tenant transactional Email provider (Postmark Inbound / Mailgun Routes / AWS SES / SendGrid) + wildcard MX domain (e.g., `inbound.monkitx.com`) | `EMAIL_INBOUND_PROVIDER`, `EMAIL_INBOUND_WEBHOOK_SECRET`, `EMAIL_ESP_API_KEY`, `EMAIL_DEFAULT_DOMAIN` | **DNS Setup only** (MX on inbound subdomain + SPF/DKIM/DMARC); optional customer custom-domain CNAME/TXT verification flow | DNS propagation hours; zero OAuth security audit |
| **Email AI (Option B: Gmail / M365 OAuth)** | Google Cloud Project (Gmail API + Cloud Pub/Sub) + Microsoft Entra ID App Registration | `GOOGLE_MAIL_CLIENT_ID`, `GOOGLE_MAIL_CLIENT_SECRET`, `GOOGLE_PUBSUB_AUDIENCE`, `MS_GRAPH_CLIENT_ID`, `MS_GRAPH_CLIENT_SECRET` | **Google Restricted Scope Verification + Annual CASA Tier 2 Lab Assessment (DAST + LoV)**; **Microsoft Publisher Verification** | Google CASA Tier 2 adds formal third-party lab testing cost and weeks of review |

---

## 6. Approval-Gated Implementation Roadmap (Stages 1–7)

### Stage 1: Shared Integration Foundation
* **Files to Create / Modify:**
  * Create `database/migrations/049_multichannel_foundation.sql`
  * Create `app/Services/Channels/ChannelAdapterInterface.php`, `InboundChannelMessage.php`, `ChannelRegistry.php`, `ChannelPipelineService.php`, `ChannelQueueService.php`
  * Create `app/Services/Channels/Adapters/WhatsAppAdapter.php`, `TelegramAdapter.php` (wrapping existing `WhatsAppService`/`TelegramService` cleanly without breaking active routes)
  * Create `scripts/channel_worker.php`
  * Modify `docker-compose.yml` (add `worker` service on approval) or cron fallback, `public/api/channels/config.php`, `public/api/conversations/reply.php`, `app/Services/AutomationEngine.php`, `app/Services/AdminLifecycleService.php`, `public/api/health.php`, `app/Services/ContactService.php`, `app/Services/AnalyticsService.php`
* **Database & Migration:** `049_multichannel_foundation.sql` adds `external_account_id`, OAuth expiry/refresh, health columns, drops single-org unique constraint safely after backfilling WhatsApp/Telegram IDs; creates `channel_webhook_events`, `channel_oauth_states`, `channel_jobs`; extends `conversations` (`channel`, `channel_integration_id`, `external_thread_id`, `subject`, `window_expires_at`, `channel_metadata`) and `messages` (`external_message_id`, `delivery_status`, `delivery_error`, `metadata`).
* **APIs & Dependencies:** Extend `CryptoService::encryptFields()` key list (`refresh_token`, `signing_secret`, `client_secret`, `imap_password`). Create `/api/channels/oauth/start.php`, `/api/channels/oauth/callback.php`, `/api/channels/health-check.php`. Add `omnichannel` / per-channel gating hook in `SubscriptionEntitlementService.php` if gated by plan.
* **Security & Testing:** Webhook signature helpers enforcing `hash_equals`, SSRF checks on any user-supplied callback URLs, tenant isolation unit tests proving two orgs cannot bind the same `external_account_id` or decrypt each other's credentials; verify zero regression on existing WhatsApp, Telegram, and Website Chat flows.
* **Rollback Plan:** Down-migration SQL script restoring previous indexes (if no new channels active) + feature flag disabling `worker` async dispatch so WhatsApp/Telegram revert to direct adapter calls.
* **Acceptance Criteria:** WhatsApp & Telegram route through `ChannelPipelineService` + idempotency ledger cleanly with identical live behavior; worker processes queued events in <100ms queue overhead; `AnalyticsService` breaks down real conversation counts by `conversations.channel`.

### Stage 2: Instagram Direct (`instagram`)
* **Files to Create / Modify:**
  * Create `app/Services/Channels/Adapters/InstagramAdapter.php`
  * Create `public/api/channels/instagram/webhook.php`, `public/api/channels/instagram/status.php`
  * Modify `public/api/channels/index.php` (enable `instagram` once configured/flagged), `public/dashboard/channels/index.html`, `public/dashboard/channels/js/channels.js` (add OAuth Connect + health status modal)
* **DB & Migration:** Included in Stage 1 (`'instagram'` enum + `channel_webhook_events` + `window_expires_at`); ensure `050_plan_channel_entitlements.sql` if plans restrict channels.
* **APIs/Webhooks:** Meta Instagram Login (`graph.instagram.com`) or Facebook Login (`graph.facebook.com`), `GET`/`POST /api/channels/instagram/webhook.php` (`messages`, `messaging_postbacks`), Graph `v21.0/me/messages`, `refresh_access_token` cron/worker hook every ~30 days.
* **External Accounts & Credentials:** Meta App + `META_APP_SECRET` + IG Professional tester account (Sandbox) -> App Review for Live.
* **Security Risks & Testing:** `X-Hub-Signature-256` validation; ignore `is_echo` loops; reject cross-tenant `ig_id` spoofing; enforce 24h window error handling (`delivery_status='failed'` + clear UI error when expired); test real IG DM webhook -> RAG -> reply -> dashboard handover.
* **Rollback:** Set `instagram` feature flag / `status` back to `coming_soon` in `public/api/channels/index.php` and mark active `instagram` rows `inactive`.
* **Acceptance Criteria:** End-to-end IG DM received via webhook -> AI replies from org KB -> conversation visible in Inbox -> human reply works within 24h -> token auto-refresh verified.

### Stage 3: Facebook Messenger (`messenger`)
* **Files to Create / Modify:**
  * Create `app/Services/Channels/Adapters/MessengerAdapter.php`
  * Create `public/api/channels/messenger/webhook.php`, `public/api/channels/messenger/status.php`, `public/api/channels/messenger/pages.php` (list/bind authorized Facebook Page)
  * Modify `public/api/channels/index.php`, `public/dashboard/channels/index.html`, `public/dashboard/channels/js/channels.js` (Page picker modal + connect/disconnect)
* **DB & Migration:** Uses Stage 1 schema (`channel = 'messenger'`, `external_account_id = page_id`, `window_expires_at`).
* **APIs/Webhooks:** Facebook Login OAuth + `/me/accounts`, `/{page_id}/subscribed_apps`, `GET`/`POST /api/channels/messenger/webhook.php`, Send API `/{page_id}/messages` (`RESPONSE` vs `HUMAN_AGENT`).
* **External Accounts & Credentials:** Meta App + `pages_messaging`, `pages_show_list`, `pages_manage_metadata` + Facebook Page.
* **Security Risks & Testing:** Validate `X-Hub-Signature-256`; prevent `is_echo` loops; ensure `HUMAN_AGENT` tag is **never** emitted by AI turns (only human `reply.php` between 24h and 7d); multi-page isolation test (Page A -> Bot A, Page B -> Bot B).
* **Rollback:** Toggle `messenger` back to `coming_soon`, disable Page webhook subscriptions cleanly.
* **Acceptance Criteria:** Connect Facebook Page via OAuth -> send Messenger DM -> AI answers using Page's bound Bot & KB -> human takeover pauses AI and sends agent reply back to Messenger PSID.

### Stage 4: Slack Workspace App (`slack`)
* **Files to Create / Modify:**
  * Create `app/Services/Channels/Adapters/SlackAdapter.php` (includes `mrkdwn` formatter, signature verifier, `thread_ts` resolver, `429` retry-after scheduling)
  * Create `public/api/channels/slack/events.php`, `public/api/channels/slack/status.php`
  * Modify `public/api/channels/index.php`, `public/dashboard/channels/index.html`, `public/dashboard/channels/js/channels.js` ("Add to Slack" OAuth + Workspace/Bot config toggles: DMs, `@mentions`, channels)
* **DB & Migration:** Uses Stage 1 schema (`channel = 'slack'`, `external_account_id = team_id`, `external_thread_id = channel_id:thread_ts`). Optional `051_slack_bot_settings.sql` if workspace-level channel allowlist table needed (can start inside `channel_integrations.config` JSON).
* **APIs/Webhooks:** Slack OAuth v2 (`oauth.v2.access`), Events API (`url_verification`, `app_mention`, `message.im`, `app_uninstalled`, `tokens_revoked`), `chat.postMessage`, `users.info`.
* **External Accounts & Credentials:** Slack App (`SLACK_CLIENT_ID`, `SLACK_CLIENT_SECRET`, `SLACK_SIGNING_SECRET`), test Slack workspace.
* **Security Risks & Testing:** Must verify <3s HTTP `200` ACK (under simulated 15s Ollama inference latency!); enforce 300s timestamp replay window + `v0=` HMAC `hash_equals`; deduplicate `X-Slack-Retry-Num` retries via `event_id`; strictly ignore `bot_id`, `subtype === 'bot_message'`, and own `bot_user_id`; handle `app_uninstalled` by marking integration `disconnected` and purging credentials.
* **Rollback:** Mark Slack channel `coming_soon`; disable `/api/channels/slack/events.php` ingestion while returning graceful `200` or disabling Event Subscriptions.
* **Acceptance Criteria:** Install into test Slack workspace -> `@mention` in channel and DM reply asynchronously in correct `thread_ts` -> duplicate retry events produce zero duplicate replies -> uninstall webhook deactivates tenant row cleanly.

### Stage 5: Email AI Assistant (`email`)
* **Files to Create / Modify:**
  * Create `app/Services/Channels/Adapters/EmailAdapter.php`, `app/Services/Channels/EmailMimeParser.php`, `app/Services/Channels/EmailLoopGuard.php`
  * Create `public/api/channels/email/inbound.php` (and `/api/channels/email/gmail-pubsub.php` + `/api/channels/email/m365-webhook.php` only if OAuth mailboxes are included in Phase 5 scope)
  * Create `public/api/channels/email/status.php`, `verify-domain.php` (for ESP custom sender verification if Option A selected)
  * Modify `public/api/channels/index.php`, `public/dashboard/channels/index.html`, `public/dashboard/channels/js/channels.js`, `public/api/admin/integrations/index.php` (fix misleading hardcoded `"operational"` inbound email status so it reports actual customer inbound email status!)
* **DB & Migration:** `channel = 'email'`, `external_thread_id` (root `Message-ID` / `threadId`), `subject`, `channel_metadata` (`references`, `from`, `reply_to`, `cc`), `messages.external_message_id` (`Message-ID`).
* **APIs/Dependencies:** Needs one lightweight pure-PHP MIME parser library (e.g. `zbateson/mail-mime-parser` or strict custom MIME boundary decoder if Composer additions are approved) + ESP SDK/cURL (Postmark/Mailgun/SES or Gmail/Graph OAuth). Note: `ext-imap`/`ext-mailparse` are absent in Docker PHP image.
* **External Accounts & Credentials:** ESP Inbound domain & API key (Option A) and/or Google Cloud Pub/Sub + Microsoft Entra app (Option B).
* **Security Risks & Testing:**
  * Test **RFC 3834 loop protection** (`Auto-Submitted: auto-replied`, Out-of-Office, `Precedence: bulk`, bounce `<>`, self-addressed emails -> MUST NOT trigger AI reply).
  * Strip HTML/XSS before rendering in Conversations dashboard (strict CSP/allowlist sanitization or plain-text render).
  * Strip long quoted email reply chains before sending to Ollama to avoid token bloat & RAG pollution!
  * Test threading (`In-Reply-To` / `References`) across multi-turn emails and human handover replies.
* **Rollback:** Pause email inbound processing / switch outbound mode to draft-only; disable `email` card back to `coming_soon`.
* **Acceptance Criteria:** Inbound customer email creates/updates threaded Conversation -> RAG/Ollama sends RFC-compliant threaded reply with `Auto-Submitted: auto-replied` -> OOO auto-reply triggers zero AI response -> human handover reply preserves thread in Gmail/Outlook.

### Stage 6: Unified Conversations Inbox Integration
* **Files to Create / Modify:**
  * Modify `public/api/conversations/index.php` (dynamic `channel` SQL formatting & filter support for `instagram`, `messenger`, `slack`, `email`, plus return `channel_metadata`, `subject`, `window_expires_at`, `delivery_status`)
  * Modify `public/api/conversations/reply.php` (unified adapter dispatch + return delivery errors clearly if 24h Meta window expired or Slack/Email failed + optional draft/send feedback)
  * Modify `public/dashboard/conversations/index.html` (normalize `facebook` -> `messenger` or alias both, add `Slack` & `Email` to `#channelFilterSelect`)
  * Modify `public/dashboard/conversations/js/conversations.js` & `conversations.css` (badges/icons for Slack & Email, email subject header & thread context, Meta 24h window countdown/expired notice in composer, per-message delivery failed indicator)
  * Modify `app/Services/AutomationEngine.php` (`SUPPORTED_FIELDS['conversation.channel']` and unified `send_channel_message` action)
  * Modify `app/Services/AnalyticsService.php` (`getChannelPerformance()` dynamically aggregates `conversations` grouped by `channel` across all 7 channels instead of hardcoding non-widget percentages as `0.0`)
  * Modify `public/api/admin/agents/index.php` & `public/api/admin/integrations/index.php` (accurate per-channel active instance counts from `channel_integrations` instead of hardcoded `0` / misleading static strings)
* **Security & Testing:** Verify tenant isolation on channel filters, XSS-safe rendering of Slack `mrkdwn` and HTML email bodies, verify human handover lock pauses AI across *all* channels and `Return to AI` resumes correctly.
* **Rollback:** UI filter revert + keep existing inbox endpoints backward compatible with legacy `?channel=facebook` query alias.
* **Acceptance Criteria:** Single unified inbox filters, displays, identifies contacts, sends agent replies, translates, adds internal notes, and tracks analytics accurately across Website, WhatsApp, Telegram, Instagram, Messenger, Slack, and Email.

### Stage 7: Security, QA & Controlled Publishing
* **Activities & Files:**
  * Add automated PHP/integration test scripts under `tests/` covering webhook HMAC signatures, replay timestamp rejections, duplicate `event_id` idempotency, cross-tenant isolation, RFC 3834 email loop rejection, Slack <3s ACK under slow Ollama response, and `AdminLifecycleService` tenant cleanup.
  * Update `SubscriptionEntitlementService.php` & Admin Plans UI if channels are gated by tier (e.g. Starter vs Pro vs Enterprise) or feature-flagged per tenant during beta rollout.
  * Remove `"Coming Soon"` UI badges **only per channel as each passes Meta App Review / Slack Directory / Email verification**, never prematurely.
  * Verify `admin/` directory and `/admcp` routing remain completely untouched.
* **Acceptance Criteria:** All automated security & cross-tenant tests pass; production `.env` secrets validated; Admin telemetry (`AIUsageTracker`) logs `request_source` cleanly per channel (`instagram`, `messenger`, `slack`, `email`) with accurate quota deduction.

---

## 7. Risks, Dependencies & Unresolved Decisions

| Category | Item | Impact / Risk | Decision Needed Before Stage |
| :--- | :--- | :--- | :--- |
| **Product / UX** | **Instagram OAuth Path:** Instagram Login (`graph.instagram.com`) vs Unified Facebook Login (`graph.facebook.com`) | Instagram Login removes requirement for user to link a Facebook Page; Unified Login shares one Meta OAuth app across IG + Messenger | Stage 2 |
| **Product / UX** | **Canonical Messenger Key:** `'messenger'` (Channels API) vs `'facebook'` (`conversations` UI) | Must standardize on `'messenger'` internally (with `'facebook'` filter alias if needed) to avoid split queries | Stage 1 / Stage 6 |
| **Product / Architecture** | **Email Ingestion Model (v1):** Managed Inbound Forwarding + ESP (Postmark/Mailgun/SES) vs Google/M365 OAuth (`CASA Tier 2`) vs IMAP | Google Workspace `gmail.modify` requires **annual CASA Tier 2 lab audit** (~cost & weeks). ESP inbound forwarding launches fastest with zero CASA blocker. IMAP needs `ext-imap` added to `Dockerfile` | Stage 1 / Stage 5 |
| **Product / UX** | **Email AI Automation Mode:** Immediate auto-reply vs Draft-for-Agent-Approval vs Bot-per-inbox rules | Auto-reply risks unintended external emails on ambiguous queries; Draft mode or confidence threshold reduces brand risk | Stage 5 |
| **Product / UX** | **Slack Trigger Scope:** `@mentions` + DMs only vs all messages in invited channels | Listening to all channel messages increases LLM token/latency load and attracts stricter Slack App Directory scrutiny | Stage 4 |
| **Product / Billing** | **Plan Gating (`plans` table):** Which subscription plans (`free`, `starter`, `pro`, `enterprise`) unlock each channel & multi-bot channel connections? | `plans` currently lacks channel entitlements (`allow_omnichannel` / per-channel limits) | Stage 1 / Stage 7 |
| **Infrastructure** | **Running Background Worker Container:** `docker-compose.yml` has no running worker service today | **Hard blocker for Slack (3s rule)** and strongly needed for IG/Messenger/Email retries & 60-day token refresh | Stage 1 |
| **External Approvals** | **Meta App Review & Slack Directory Review** | Without App Review approval, IG/Messenger only work for App Admins/Developers/Testers | Stage 2 / Stage 3 / Stage 4 |
| **Composer Packages** | **MIME Email Parser Approval:** Currently only `smalot/pdfparser` is in `composer.json` | Robust RFC 5322 + multipart/HTML/attachment email parsing strongly benefits from an audited package (e.g., `zbateson/mail-mime-parser`) | Stage 5 |

---

## 8. Stage-Wise Acceptance Checklist

- [ ] **Stage 1 — Foundation:** `049_multichannel_foundation.sql` applied idempotently; `php_worker` container running in dev/staging with Redis heartbeat + DB fallback; `ChannelPipelineService` powers WhatsApp & Telegram with zero regressions; `channel_webhook_events` prevents duplicate processing; `AdminLifecycleService` purges all new tables; `AnalyticsService` stops hardcoding `0%`.
- [ ] **Stage 2 — Instagram Direct:** OAuth connect/disconnect stores encrypted tokens with expiry tracking; `X-Hub-Signature-256` verified via `hash_equals`; `is_echo` ignored; IG DMs grounded in KB/RAG; 24h window tracked cleanly; App Review screencast verified in sandbox.
- [ ] **Stage 3 — Facebook Messenger:** Meta OAuth + Page picker binds `page_id`; `X-Hub-Signature-256` verified; Messenger DMs route to bound Bot; human agent replies use `HUMAN_AGENT` tag only when `is_human=1` and >24h; Page disconnect unsubscribes app cleanly.
- [ ] **Stage 4 — Slack Workspace App:** `X-Slack-Signature` (`v0=`) + 300s timestamp check enforced; webhook ACKs `200 OK` in **<500ms** (well under Slack's 3s limit); `X-Slack-Retry-Num` retries deduplicated by `event_id`; `bot_id`/`subtype` self-loops dropped; replies land in exact `thread_ts`; `429 Retry-After` handled gracefully.
- [ ] **Stage 5 — Email AI Assistant:** Approved email transport operational; RFC 3834 loop protection drops auto-responders/bounces and sets `Auto-Submitted: auto-replied` outbound; quoted reply chains stripped before Ollama inference; `In-Reply-To`/`References` maintain Gmail/Outlook thread continuity; HTML emails sanitized safely for inbox display.
- [ ] **Stage 6 — Unified Inbox:** All 7 channels (`website`, `whatsapp`, `telegram`, `instagram`, `messenger`, `slack`, `email`) filterable, identifiable via `ContactService`, handoff-capable via `reply.php`, automation-triggerable via `AutomationEngine`, and accurately reflected in `AnalyticsService` & Admin dashboards.
- [ ] **Stage 7 — Security, QA & Release:** Cross-tenant access & signature-tamper tests pass; quota & `AIUsageTracker` per-channel telemetry verified; `admin/` & `/admcp` verified intact; `"Coming Soon"` badges removed only for verified, approved production-ready channels.
