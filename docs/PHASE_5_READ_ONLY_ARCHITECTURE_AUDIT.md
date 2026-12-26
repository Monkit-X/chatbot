# Monk IT X AI Chatbot SaaS — Phase 5: Read-Only Functional & Architecture Audit

**Project:** `D:\projects\ai-chatbot`  
**Audit Phase:** Phase 5 — Discovery & Scope Validation (Conversations, Human Handover, Ticket/SLA Management, Multilingual/Translation & Workspace Integration)  
**Mode:** Strictly READ-ONLY (Zero code, configuration, `.env`, Docker, permission, or database changes)  
**Audit Date:** `2026-12-18` (UTC)

---

## 1. Executive Summary

A full read-only audit of the Monk IT X AI Chatbot SaaS platform reveals that **substantial database schema, backend service logic, and UI scaffolding already exist** across all four audited areas, **but significant security flaws, broken wiring, schema mismatches, and unwired stubs prevent reliable end-to-end production operation**:

1. **Conversations:** Multi-channel conversation persistence (`website`, `whatsapp`, `telegram`, `instagram`, `messenger`, `email_gmail`, `email_microsoft`), internal notes, soft-delete (`deleted_at`), lead/contact linking, and omnichannel outbound delivery exist, **but** list pagination is unimplemented (optional `limit` only), `deleted_at IS NULL` is missing from 10+ endpoints/services, `reply.php` masks external delivery failures as success, and 11+ endpoints leak raw `$e->getMessage()` in HTTP 500 JSON responses.
2. **Human Handover & Assignment:** Manual handover (`status = 'human'`), `return_to_ai`, `assign`, `resolved`, team availability/language metadata (`organization_members`), and automation routing exist, **but** critical vulnerabilities and bugs break reliability: a **cross-tenant `assigned_user_id` IDOR** in `conversations/status/index.php` and `AutomationEngine`, complete **handover bypass in `public/api/chat.php`**, a **post-LLM race condition in `ChannelPipelineService`**, broken `AutomationEngine::create_conversation_note` SQL (`author_user_id`/`note` vs actual `user_id`/`content`), no atomic assignment locking, `return_to_ai` leaving `assigned_user_id` stuck in `"Human Required"` counts, no handover notifications or audit logs, and un-enforced `max_active_chats` / `organization_member_bot_assignments`.
3. **Tickets & SLA Workflows:** Two separate subsystems already exist:
   - **`support_tickets` (`20` rows) & `support_ticket_replies` (`40` rows):** A **Customer-Tenant-to-SaaS-Platform-Admin helpdesk portal** (`public/dashboard/support/`, `public/admin/support/`) with zero link to chatbot `conversations`, `bots`, or tenant `users` agents.
   - **`organization_slas` (`14` rows) & `sla_breaches` (`177` rows):** End-visitor conversation SLA tracking (`SLAService.php` + `bin/sla-monitor.php` + `/api/automation/slas/*`), **but** `bin/sla-monitor.php` is not scheduled in `docker-compose.yml` or `ChannelSchedulerService`, `automation.js` binds wrong breach JSON fields (`undefined`), `slas/check.php` lacks CSRF checks, `alert_threshold_percent`/`escalation_action` are never executed, and `LIMIT 100 DESC` starves older open conversations.
4. **Translation & Multilingual Support:** `message_translations` table, `TranslationService.php`, `/api/conversations/{translate,translations}.php`, and a basic inbox `🌐 Translate` button exist, **but** neural detection and translation **fail silently on every call** because `TranslationService` calls un-namespaced `\OllamaService` without `require_once` (not PSR-4 autoloaded by `vendor/autoload.php`), causing `Error: Class "OllamaService" not found` and caching untranslated fallback strings! Automatic incoming/outgoing translation, `conversations.preferred_language` detection, `bots.language` editing after onboarding, usage attribution (`AIUsageTracker`), and widget localization are **not implemented**.

**Key Recommendation:** Remediate critical security, IDOR, handover-bypass, and broken-SQL/autoload defects **first (Stage 5.1)** before building new handover queue, unified ticketing/SLA, or multilingual pipeline capabilities.

---

## 2. Existing Architecture Overview

- **Runtime & Stack:** PHP `8.3`-FPM (`ai-chatbot-php-1`), Nginx (`ai-chatbot-nginx-1`), MySQL `8.0` (`ai-chatbot-mysql-1`, UTC session `+00:00` via `app/Database/Database.php`), Redis `7-alpine` (`ai-chatbot-redis-1`), Qdrant (`ai-chatbot-qdrant-1`), Ollama (`ai-chatbot-ollama-1`, `qwen3:0.6b` + `nomic-embed-text`), and persistent daemon `ai-chatbot-channel-worker-1` (`scripts/channel_worker.php`). Admin portal routes (`public/admin/*`, `/admcp`) remain intact.
- **Auth & RBAC:**
  - **Customer Workspace (`App\Auth\SaaSAuth`):** Multi-tenant session scoped to `organization_id` with 7 DB roles (`Owner` rank 100, `Admin` 80, `Manager` 60, `Developer` 50, `Agent` 40, `Analyst` 30, `Viewer` 10) and 31 permission keys (`conversations.view`, `conversations.manage`, `team.view`, `team.manage`, `automation.view`, `automation.manage`, `dashboard.view`, `settings.manage`, etc.).
  - **Platform Admin (`App\Auth\AdminAuth`):** Platform-level `super_admin` and `sub_admin` sessions.
  - **Public Widget / External APIs:** API key (`api_keys`) + origin/CORS checks (`WidgetSecurity::enforceCorsAndOrigin`), HMAC/OIDC/clientState webhook endpoints, and Bearer `TenantApiService` (`/api/v1/*`).
- **Subscription Entitlements (`App\Services\SubscriptionEntitlementService`):** Enforces plan feature gates including `human_handover`, `chat_translation`, `sentiment_analysis`, `support_tickets`, and `sla_monitoring`.
- **AI/RAG & Async Pipelines:** Synchronous/streaming widget chat (`public/api/chat.php`, `public/api/chat-stream.php`) via `RAGService`, `PromptBuilder`, `ConversationMemoryService`, `OllamaService`, and `AIUsageTracker`; asynchronous omnichannel webhooks (`WhatsApp`, `Telegram`, `Instagram`, `Messenger`, `Gmail`, `Microsoft 365`) via `ChannelQueueService` + `ChannelPipelineService` + `scripts/channel_worker.php` + `ChannelSchedulerService`.

---

## 3. Feature Classification Matrix

| Area / Feature | Classification | Evidence Summary |
|---|---|---|
| Core Conversation Persistence & Threading (`conversations`, `messages`) | **IMPLEMENTED BUT NEEDS IMPROVEMENT** | Multi-channel threading & lead/contact links work; lacks pagination, `UNIQUE(bot_id, session_id)`, and consistent `deleted_at IS NULL` filtering. |
| Conversation Notes (`conversation_notes`, `/api/conversations/notes/`) | **IMPLEMENTED BUT NEEDS IMPROVEMENT** | Works in dashboard drawer/composer; lacks explicit CSRF arg, uses `conversations.manage` on GET, and `AutomationEngine` insert SQL is broken. |
| Omnichannel Inbound/Outbound Delivery (`ChannelPipelineService`, `reply.php`) | **IMPLEMENTED BUT NEEDS IMPROVEMENT** | Worker inbound/outbound tracks `delivery_status` + retries; `reply.php` ignores dispatch failures/retries and `messages/index.php` hides `delivery_status`. |
| Manual Human Handover & Return to AI (`status/index.php`, `reply.php`) | **IMPLEMENTED BUT NEEDS IMPROVEMENT** | Functional in Inbox UI, but contains critical `assigned_user_id` IDOR, `chat.php` bypass, post-LLM race in `ChannelPipelineService`, and broken `return_to_ai` state. |
| Concurrent Agent Assignment, Queues & Capacity (`assign/index.php`, `max_active_chats`, `organization_member_bot_assignments`) | **PARTIALLY IMPLEMENTED** | Basic manual assign + round-robin `AutomationEngine` exist without atomic locking; `max_active_chats`, per-bot member isolation, and handover notifications are **NOT IMPLEMENTED** / unused. |
| Customer Support Desk (`support_tickets`, `public/dashboard/support/`, `public/admin/support/`) | **IMPLEMENTED BUT NEEDS IMPROVEMENT** | Full tenant-to-admin helpdesk CRUD/replies, **but** leaks `support_tickets.internal_notes` in customer GET, lacks `waiting_on_customer` in Admin UI/API, and lacks `sub_admin` RBAC & `AutomationEngine` dispatch. |
| Visitor-to-Bot Formal Ticketing (linked to `conversations`) | **NOT IMPLEMENTED** | `support_tickets` has zero `conversation_id`/`bot_id` link; visitor escalation uses `conversations` + `leads` (`handover`/`callback`). |
| Conversation SLA Policy & Breach Tracking (`SLAService.php`, `organization_slas`, `sla_breaches`, `bin/sla-monitor.php`) | **IMPLEMENTED BUT NEEDS IMPROVEMENT** | Core business-hours calculation & `sla.breached` triggers exist, but unscheduled in Docker/scheduler, UI breach table binds wrong keys, `check.php` lacks CSRF, and `warning`/escalations are unimplemented. |
| On-Demand Message Translation (`TranslationService.php`, `/api/conversations/translate.php`) | **PARTIALLY IMPLEMENTED** | DB cache, API, entitlement check & UI toggle exist, **but** neural translation fails silently due to missing `OllamaService` autoload; UI hardcodes target `'en'` & omits bot/agent messages. |
| Automatic Multilingual Detection & Bidirectional Translation (`chat.php`, `chat-stream.php`, `ChannelPipelineService`, `widget.js`) | **NOT IMPLEMENTED** | `conversations.preferred_language` is never populated; no incoming/outgoing auto-translation, no KB cross-lingual query translation, and no widget localization. |
| Handover / Ticket / SLA Audit Logging & Customer Notifications | **NOT IMPLEMENTED** | Zero `audit_logs` writes across conversation/ticket/SLA APIs; `NotificationPreferenceService` defines `conversation_assigned` with zero dispatcher. |

---

## 4. Conversation Module Findings

1. **Lifecycle & Statuses:** `conversations.status` is `ENUM('open','human','resolved')`. Transitions occur in `public/api/conversations/status/index.php` (`resolve`, `reopen`, `handover`, `transfer_to_human`, `return_to_ai`, `mark_read`, `mark_unread`) and `reply.php` (`open`/`resolved` -> `human`).
2. **Search, Filtering & Pagination (`public/api/conversations/index.php`):**
   - **Pagination Missing:** Supports only optional `?limit=` (`1..100`, L129-132); omitted `limit` returns unbounded rows for the org. (`/api/v1/conversations.php` supports `limit` + `offset`.)
   - **Filters:** `tab` (`all`, `open`, `resolved`, `unassigned`, `human`, `leads`, `unread`), `channel`, and `search` (visitor/contact/lead/bot name/phone/email — does not search message text).
3. **Soft Delete (`public/api/conversations/delete.php`):** Soft-deletes via `deleted_at = CURRENT_TIMESTAMP, deleted_by = ?` preserving contacts/leads/messages, **but `deleted_at IS NULL` is missing** in `sentiment.php`, `translate.php`, `translations.php`, `/api/v1/conversations.php`, `/api/admin/conversations/index.php`, `/api/widget/{messages,stream,feedback}.php`, `/api/notifications/index.php`, `/api/analytics/live-visitors.php`, and `SLAService.php`.
4. **Duplicate Protection & Delivery Tracking:**
   - External channels deduplicate at webhook ingestion (`channel_webhook_events`), queue enqueue (`dedup_key`), and pre-insert pipeline (`external_message_id` check in `ChannelPipelineService`), and track `messages.delivery_status` (`delivered` / `pending` / `sent` / `failed`) + retries.
   - `chat.php` and `chat-stream.php` have no client message deduplication key.
   - `reply.php` ignores external dispatch failures (`$dispatchResult['error']`/`retryable`), enqueues zero retries on transient failures, and `messages/index.php` L199-212 omits `delivery_status` and `delivery_error` from inbox payloads.
5. **Tenant vs Bot Isolation:** Organization scoping via `INNER JOIN bots b ... WHERE b.organization_id = ?` is consistent in customer APIs, **except** per-bot restrictions stored in `organization_member_bot_assignments` (`TeamService::assignBotsToMember()`) are never enforced anywhere in `SaaSAuth` or conversation/agent APIs.

---

## 5. Human Handover & Agent Assignment Findings

1. **AI-to-Human & Return-to-AI:**
   - `status/index.php` (`handover` / `transfer_to_human`) sets `status = 'human'`, `assigned_user_id`, `human_handover_at`, `human_handover_by`, and inserts a system-like note in `conversation_notes`. `return_to_ai` sets `status = 'open'`.
   - `conversations/reply.php` automatically switches `open`/`resolved` conversations to `human`, sets `first_response_at = COALESCE(first_response_at, CURRENT_TIMESTAMP)`, and assigns `$userId` if unassigned (note: does not clear `resolved_at`/`resolved_by` when replying to a resolved conversation).
2. **AI Suppression Gaps:**
   - `chat-stream.php` (L346-391, L711-722) and `ChannelPipelineService` (L289-302, L987-996) suppress AI when `status === 'human'`.
   - **`chat.php` NEVER checks `status === 'human'`** — any visitor request hitting `/api/chat.php` generates and saves an AI reply during active human handover.
   - `ChannelPipelineService` checks status only **before** Ollama inference, leaving a race window if an agent takes over while Ollama is responding.
3. **Concurrent Assignment, Queues & Availability:**
   - `assign/index.php`, `status/index.php`, `reply.php`, and `delete.php` execute non-atomic check-then-update SQL without `SELECT ... FOR UPDATE` or optimistic status guards.
   - `AutomationEngine` provides `assign_conversation`, `route_by_language`, and `round_robin` (`automation_state`), plus `public/api/team/availability.php` updates `organization_members.is_available` and `languages`.
   - However: `rotateRoundRobin()` lacks locking; `organization_members.max_active_chats` is completely ignored; there is no agent acceptance/rejection flow, no waiting queue priority, and `team/availability.php` requires `team.manage` (preventing `Agent`-role users from toggling their own availability).
4. **Widget Handover:** `public/widget.js` renders WhatsApp / Callback / Lead-form actions in `.ai-chatbot-handover-bar`, has no "Request Human Agent" button to set `status = 'human'`, ignores `chat-stream.php`'s `{"type":"mode","mode":"human"}` event, stops `pollLiveMessages()` when minimized (dead unread badge), and does not persist polled agent messages to `localStorage`.
5. **Notifications & Audit:** Zero handover/assignment notifications or `audit_logs` records exist despite `NotificationPreferenceService` declaring `conversation_assigned`.

---

## 6. Ticket Management & SLA Findings

1. **Dual Architecture Confirmed (Do Not Confligate):**
   - **Customer-to-Platform Support Desk (`support_tickets` + `support_ticket_replies`):** Used by tenant workspace owners/managers to open tickets with SaaS platform admins (`assigned_admin_id -> admins.id`). Supports ticket numbering (`TICK-YYYYMMDD-XXXXXX` / `TIK-XXXXXX`), category, priority (`low|medium|high|urgent`), statuses (`open|in_progress|waiting_on_customer|resolved|closed`), customer-hidden `is_internal` admin replies, and `ticket.created` webhooks.
   - **End-Visitor Conversation Support (`conversations` + `organization_slas` + `sla_breaches`):** Used for end-customer omnichannel conversations with `status` (`open|human|resolved`), `assigned_user_id`, `conversation_notes`, `first_response_at`, `sla_status`, and `SLAService.php` SLA monitoring. There is **no** visitor-facing `ticket_number`, priority, or separate visitor-ticket table linked to `conversations`.
2. **Verified Ticket & SLA Defects:**
   - **Internal Note Exposure:** `public/api/support/index.php:33` (`SELECT t.*`) returns `support_tickets.internal_notes` to the customer organization on single-ticket and list GET responses.
   - **Admin Support Gaps:** `public/api/admin/support/index.php` rejects `'waiting_on_customer'` (added in Migration 029), lacks `sub_admin` permission scoping (`AdminAuth::requireLogin()` only), and crashes with an FK error if `user_id` is omitted for an organization without `organization_members`. Neither customer nor admin support endpoints call `AutomationEngine::handleEvent('ticket.created'|'ticket.status_changed')` despite `AutomationEngine` declaring those triggers.
   - **SLA Runtime & UI Broken Wiring:** `bin/sla-monitor.php` is not run by any container or `ChannelSchedulerService` task; `public/dashboard/automation/js/automation.js:1248-1257` renders `b.created_at`/`b.actual_minutes`/`b.status` (`undefined`) instead of API fields `breached_at`/`elapsed_minutes`/`acknowledged_at`; `public/api/automation/slas/check.php` enforces neither `POST` nor CSRF; `SLAService::checkSlaBreaches()` applies `LIMIT 100 ORDER BY c.id DESC` (starving older open threads), ignores `alert_threshold_percent` (`'warning'` never set), ignores `escalation_action`, omits `deleted_at IS NULL`, and ignores `organization_slas.business_hours_schedule`.

---

## 7. Translation & Multilingual Findings

1. **Broken Neural Translation & Detection (`TranslationService.php:116,183`):**
   - `OllamaService` (`app/Services/OllamaService.php`) has no namespace and is absent from Composer's PSR-4 `"App\\": "app/"` map (`composer.json:5-9`). Calling `new \OllamaService('qwen3:0.6b')` inside `TranslationService` without `require_once` throws `Class "OllamaService" not found`, which is caught and swallowed into `'provider' => 'fallback'` and cached into `message_translations` as untranslated text!
2. **Missing End-to-End Multilingual Pipeline:**
   - **Zero** invocation of `TranslationService` inside `chat.php`, `chat-stream.php`, `ChannelPipelineService.php`, or `conversations/reply.php`.
   - `conversations.preferred_language` (`029:30`) is never populated anywhere in the codebase (`AutomationEngine`'s `conversation.language` and `route_by_language` default to `'en'`).
   - `RAGService` queries `nomic-embed-text` + MySQL `FULLTEXT` with an English `SYNONYM_MAP` without cross-lingual query translation.
   - **Language String Inconsistency:** `auth/signup.php:152,172` stores `'en'` in `bots.language`, whereas `OnboardingService.php:441` stores `'English'`; `PromptBuilder.php:142` tests `strtolower($botLanguage) !== 'english'`, injecting `"Respond primarily in en..."` into signup bots. Furthermore, `public/api/agents/index.php` and `/dashboard/agents/` expose no way to view or edit `bots.language` after onboarding.
3. **Inbox UI & Usage Tracking Gaps:**
   - `conversations.js:1879-1931` hardcodes default `'en'` (ignores `users.preferred_language`), never loads existing translations from `GET /api/conversations/translations.php`, and only renders the `🌐 Translate` button on `user` messages.
   - `TranslationService` passes no `$usageContext` (`organization_id`, `bot_id`, `conversation_id`, `request_source => 'translation'`) to `OllamaService::chat()`, and hardcodes `'qwen3:0.6b'`.
   - `widget.js` / `WidgetSettingsService` has zero language selection, UI string translation, or RTL support.

---

## 8. Database & Schema Analysis

Inspected `SHOW CREATE TABLE` across all 16 relevant tables (`schema_migrations` latest `051_email_ai_assistant.sql`, 51 migrations executed):
- **`conversations` (`94` rows):** Strong multi-channel indexes (`idx_conv_ext_thread`, `idx_conv_bot_status_created`, `idx_conversations_deleted_at`, `idx_conv_sla_status`, `idx_conv_window_exp`). **Gaps:** No `UNIQUE` constraint on `(bot_id, session_id)` for non-deleted widget sessions (risk of duplicate sessions on concurrent first messages); timestamps mix `TIMESTAMP` (`CURRENT_TIMESTAMP`) and `DATETIME`.
- **`messages` (`920` rows):** Cascade FK to `conversations.id`; indexes `(conversation_id, role, created_at)` and `(conversation_id, external_message_id(100))`.
- **`conversation_notes` (`18` rows):** Columns `(id, conversation_id, user_id, content, created_at)` with cascade FKs; `AutomationEngine` references wrong columns `(author_user_id, note)`.
- **`message_translations` (`0` rows):** `UNIQUE KEY uq_msg_target_lang (message_id, target_language)`, FK cascade to `messages.id`. Note: stores `'fallback'` failures if failed translations are cached.
- **`support_tickets` (`20` rows) & `support_ticket_replies` (`40` rows):** Scoped to `organization_id`, `user_id`, `assigned_admin_id -> admins(id)`; no `conversation_id` or `bot_id` column.
- **`organization_slas` (`14` rows) & `sla_breaches` (`177` rows):** `uk_sla_org` unique per org; `sla_breaches` lacks unique key `(organization_id, conversation_id, breach_type)` (dedup is app-level select-then-insert race).
- **`organization_members` (`480` rows) & `organization_member_bot_assignments` (`0` rows):** Schema already has `languages`, `is_available`, `max_active_chats`, and `can_manage` ready for Phase 5 enforcement.

---

## 9. API & Security Analysis Summary

| Finding | Location | Severity |
|---|---|---|
| **Cross-Tenant `assigned_user_id` IDOR** | `public/api/conversations/status/index.php:151-167`, `AutomationEngine.php:958-960` | **Critical** |
| **Customer `internal_notes` Disclosure** | `public/api/support/index.php:33` (`SELECT t.*`) | **High** |
| **Handover Bypass on Non-Streaming Chat** | `public/api/chat.php:185-410` | **High** |
| **Missing `deleted_at IS NULL` Checks** | `sentiment.php`, `translate.php`, `translations.php`, `/api/v1/conversations.php`, `/api/admin/conversations/index.php`, `widget/{messages,stream,feedback}.php`, `notifications/index.php`, `live-visitors.php`, `SLAService.php` | **Medium** |
| **Missing CSRF Validation & Method Check** | `public/api/automation/slas/check.php`, `notes/index.php:19` (no-arg CSRF ignores JSON body), `translations.php` & `v1/conversations.php` (no GET check) | **Medium** |
| **Missing Sub-Admin RBAC & Bot-Assignment Enforcement** | `public/api/admin/support/index.php:10`, `SaaSAuth` / conversation APIs vs `organization_member_bot_assignments` | **Medium** |
| **Raw Exception (`$e->getMessage()`) HTTP 500 Leaks** | 11 conversation API endpoints + `support/index.php` + `slas/check.php` | **Low–Medium** |
| **`Viewer` Role Auto-Calling Manage Endpoints / Mutating Read State** | `conversations.js` calls `notes/` & `assignees/` (`403` for Viewer); `messages/index.php:101-106` updates `is_read = 1` on `GET` | **Low** |

---

## 10. Frontend & UX Findings

- **Customer Inbox (`public/dashboard/conversations/`):** Clean two-column inbox + slide-over contact drawer (`renderConversationDetailsSidebar`), row & header 3-dot menus, dual Reply / Internal Note composer, and client-side translation toggle cache. **Weaknesses:** Zero live auto-refresh/SSE for new incoming visitor messages; omits `delivery_status` badges (`failed` replies look sent); `takeover` missing from row menu; translation hardcoded to `'en'` on `user` messages only; Viewer role triggers `403` errors and sees enabled action buttons.
- **Website Widget (`public/widget.js`):** Clean customization and polling scaffolding, **but** no visitor "Talk to Human" trigger, ignores `chat-stream.php` `mode: 'human'` events, stops message polling when closed, drops polled agent replies from `localStorage`, and has zero UI localization.
- **Team / Automation / Support Dashboards:** `team.js` lacks UI for `availability.php` (`is_available`, `languages`, `max_active_chats`) and `assign-bots.php`; `automation.js` SLA breaches table renders `undefined` fields, omits `'human'` from status action dropdown, and submits unused `priority` field; `admin/support/` lacks `'waiting_on_customer'` status option; `dashboard/support/js/support.js` highlights active row via `textContent.includes(id)`.

---

## 11. Integration & Dependency Analysis

- **Conversations <-> Channels (`ChannelPipelineService`):** Outbound delivery & 24h Meta window checks work via async worker, **but** manual replies (`reply.php`) do not enqueue async retries on transient failures, and `ChannelPipelineService` races against handover during slow Ollama inference.
- **Handover <-> Automation <-> Notifications <-> Team:** `AutomationEngine` depends on accurate `conversations.preferred_language` and valid `organization_members` routing, while `send_notification`/`notify_team` and `NotificationPreferenceService` (`conversation_assigned`) remain unimplemented stubs.
- **SLA <-> Business Hours <-> Scheduler:** `SLAService` reads `business_hours` & triggers `sla.breached` automations, **but** depends on `ChannelSchedulerService` (Stage 3 worker loop) or `bin/sla-monitor.php` (currently unscheduled in `docker-compose.yml`).
- **Translation <-> Ollama <-> Usage Tracking <-> Entitlements:** `TranslationService` depends on `OllamaService` (currently broken autoload) and `AIUsageTracker` (currently untracked `organization_id`/`request_source`), and shares the `'qwen3:0.6b'` resource budget on the single Ollama container.

---

## 12. Existing Bugs & Risks Consolidated Checklist

1. Cross-tenant `assigned_user_id` IDOR in `conversations/status/index.php` and `AutomationEngine::resolveAssignee()`.
2. `public/api/chat.php` bypasses `status = 'human'` suppression completely.
3. `TranslationService.php` crashes internally with `Class "OllamaService" not found` (silent fallback + caches untranslated fallback text).
4. `AutomationEngine::create_conversation_note()` fails SQL (`author_user_id`/`note` columns do not exist; missing org check).
5. `ChannelPipelineService` lacks post-LLM `status !== 'human'` re-check before inserting/sending AI reply.
6. `public/api/support/index.php:33` returns `internal_notes` (`SELECT t.*`) to customer tenant users.
7. `return_to_ai` leaves `assigned_user_id` populated, keeping returned chats inside `human` filter & counters.
8. `reply.php` ignores external dispatch failures/retries and fails to clear `resolved_at`/`resolved_by`.
9. Missing `deleted_at IS NULL` in 11 endpoints/services exposes soft-deleted conversations.
10. `automation.js` SLA breaches table reads non-existent keys (`created_at`, `actual_minutes`, `status`); `slas/check.php` lacks CSRF; `SLAService` `LIMIT 100 DESC` starves older conversations and lacks `(organization_id, conversation_id, breach_type)` unique key.
11. `widget.js` drops `mode: 'human'` stream events and kills live polling when minimized.
12. `signup.php` (`'en'`) vs `OnboardingService.php` (`'English'`) breaks `PromptBuilder`'s `!== 'english'` check, and `bots.language` has no edit UI.

---

## 13. Recommended Implementation Sequence (Dependency-Driven)

Rather than implementing modules naively in prompt order, the **safest dependency order** repairs security and shared conversation/handover/autoload invariants first so SLA, ticketing, and translation build cleanly on a trustworthy core:

1. **Stage 5.1 — Security, Data Integrity & Broken-Contract Remediation (Prerequisite)**
2. **Stage 5.2 — Conversation Lifecycle & Human Handover Hardening**
3. **Stage 5.3 — Ticket & SLA Resolution Workflows (Unified Helpdesk + Scheduled SLA)**
4. **Stage 5.4 — Translation & Multilingual Pipeline**
5. **Stage 5.5 — Cross-Module Integration Testing, Runtime & Regression Verification**

---

## 14. Proposed Stage-Wise Implementation Roadmap (Approval-Gated)

### Stage 5.1 — Security, Schema-Truth & Critical Bug Remediation (No New Features)
- **Scope:** Fix `status/index.php` & `AutomationEngine` `assigned_user_id` IDOR; enforce `status = 'human'` gate in `chat.php` and post-LLM re-check in `ChannelPipelineService`; fix `TranslationService.php` `OllamaService` loading & reject caching `'fallback'` results; fix `AutomationEngine::create_conversation_note` SQL & org check; add `deleted_at IS NULL` to all 11 missing endpoints/services; strip `internal_notes` from customer `support/index.php`; add POST+CSRF to `slas/check.php`, JSON-body CSRF arg to `notes/index.php`, GET enforcement to `translations.php` & `v1/conversations.php`; sanitize 500 error responses; normalize `'en'`/`'English'` in `PromptBuilder` & `signup.php`.
- **Approval Gate:** Stop for review & security regression verification.

### Stage 5.2 — Conversation Lifecycle, Handover Queue & Agent Assignment
- **Scope:** Atomic DB locking/conditional `WHERE` guards on status/assign/reply/delete and `rotateRoundRobin()`; fix `return_to_ai` vs `human` tab semantics (separate AI/human mode vs assignee ownership cleanly); add inbox cursor/page pagination (`conversations/index.php`); surface `delivery_status`/`delivery_error` + enqueue `reply.php` channel retries; enforce `max_active_chats` & optional bot-assignment policy; allow `Agent` self-availability toggle (`team/availability.php`) + Team UI controls; implement handover/assignment in-app notifications (`NotificationPreferenceService` + `notifications/index.php`) & `audit_logs`; fix `Viewer` RBAC UX & `messages/index.php` read mutation; fix `widget.js` `mode: 'human'`, background polling, local persistence, and live Inbox refresh/polling; optional explicit visitor "Request Human Agent" trigger.
- **Approval Gate:** Stop for conversation/handover concurrency & omnichannel tests.

### Stage 5.3 — Ticket & SLA Workflow Completion
- **Scope:** Confirm product decision on whether visitor-to-bot formal tickets (linked to `conversations`) are required in addition to Platform Helpdesk (`support_tickets`). Implement selected scope: fix `waiting_on_customer` & `sub_admin` RBAC + FK safety + transaction in `support_tickets`; wire `ticket.created`/`ticket.status_changed` to `AutomationEngine` & customer notifications/emails; wire `SLAService::checkSlaBreaches()` into `ChannelSchedulerService` (paginated cursor replacing `LIMIT 100 DESC`, warning threshold, breach dedup unique constraint if approved via migration, escalation execution, breach acknowledgement API); fix `automation.js` SLA table & `support.js` active row matching; emit `audit_logs`.
- **Approval Gate:** Explicit migration approval if adding SLA unique key / `conversation_id` ticket linkage.

### Stage 5.4 — Multilingual Detection & Translation Pipeline
- **Scope:** Add `AIUsageTracker` attribution (`request_source = 'translation'`) and central model/provider config in `SystemSettingsRegistry`; implement cached incoming language detection populating `conversations.preferred_language` (unlocking `route_by_language`); support user preferred target language + translating agent/assistant messages + pre-hydrating `translations.php` in `conversations.js`; implement opt-in inbound/outbound auto-translation & cross-lingual RAG query translation preserving original `messages.content`; expose `bots.language` edit control in Agents UI and optional widget language/i18n options.
- **Approval Gate:** Latency & token-budget verification with `qwen3:0.6b` + Stage 3/4 email compatibility.

### Stage 5.5 — Cross-Module Integration QA & Full Regression Verification
- **Scope:** Dedicated end-to-end tests covering widget + omnichannel + handover races + SLA scheduler + ticket security + translation + RBAC + Phase 1–4 regressions; browser visual QA on Desktop & Mobile.

---

## 15. Dependencies & Approval Requirements

1. **Product Clarification Needed Before Stage 5.2 / 5.3:**
   - Should `return_to_ai` clear `assigned_user_id` or should `human` queue filtering rely solely on `status = 'human'` (`assigned_user_id` kept for historical attribution)?
   - Should `organization_member_bot_assignments` (`0` rows currently) be enforced globally as an access boundary, or strictly opt-in when assignment rows exist for a user?
   - Does Phase 5 need **visitor-facing formal tickets** linked to `conversations` (`conversation_tickets` / `ticket_number`), or only hardening the existing **Customer-Tenant <-> Platform-Admin `support_tickets`** plus **Conversation SLAs**?
2. **Database Migration Approval:** Several Stage 5 improvements require future additive migrations (`052_*`), e.g. `sla_breaches` unique constraint, `conversations` `(bot_id, session_id)` active index or queue state, and any ticket-to-conversation linkage. **No migrations were created in this audit.**
3. **External Translation Provider Decision:** Confirm whether translation remains local Ollama-first (`qwen3:0.6b`) or requires optional external provider integration (Google Cloud Translate / DeepL) + `.env` config keys.

---

## 16. Files Inspected

- **Core Services & Auth:** `app/Auth/SaaSAuth.php`, `app/Auth/AdminAuth.php`, `app/Services/Channels/ChannelPipelineService.php`, `app/Services/AutomationEngine.php`, `app/Services/SLAService.php`, `app/Services/TranslationService.php`, `app/Services/OllamaService.php`, `app/Services/PromptBuilder.php`, `app/Services/RAGService.php`, `app/Services/LeadCaptureService.php`, `app/Services/ContactService.php`, `app/Services/TeamService.php`, `app/Services/NotificationPreferenceService.php`, `app/Services/OnboardingService.php`, `app/Services/SubscriptionEntitlementService.php`, `app/Services/WidgetSettingsService.php`, `app/Services/WebhookService.php`, `app/Config/SystemSettingsRegistry.php`, `composer.json`.
- **APIs & Workers:** `public/api/conversations/{index.php, reply.php, delete.php, sentiment.php, translate.php, translations.php}`, `public/api/conversations/{assign,assignees,messages,notes,status}/index.php`, `public/api/chat.php`, `public/api/chat-stream.php`, `public/api/widget/{messages,stream,feedback,config}.php`, `public/api/support/index.php`, `public/api/admin/support/index.php`, `public/api/admin/conversations/index.php`, `public/api/admin/notifications/index.php`, `public/api/admin/overview.php`, `public/api/automation/slas/{index,save,breaches,check}.php`, `public/api/team/availability.php`, `public/api/team/members/assign-bots.php`, `public/api/notifications/index.php`, `public/api/v1/conversations.php`, `public/api/auth/signup.php`, `bin/sla-monitor.php`.
- **Frontend UI & Migrations:** `public/dashboard/conversations/{index.html,js/conversations.js}`, `public/dashboard/support/{index.html,js/support.js}`, `public/admin/support/{index.html,js/support.js}`, `public/dashboard/automation/js/automation.js`, `public/dashboard/team/js/team.js`, `public/dashboard/agents/`, `public/dashboard/components/sidebar.js`, `public/widget.js`, and migrations `001`–`051` (notably `005`, `006`, `017`, `026`, `029`, `031`, `032`, `033`, `040`, `048`, `049`, `051`).

---

## 17. Git Working-Tree Status

Preserved 100% untouched (zero files edited or created outside this deliverable `docs/PHASE_5_READ_ONLY_ARCHITECTURE_AUDIT.md`):
- Pre-existing Phase 3 and Phase 4 Stages 1–5 modified and untracked files remain intact (`M` on 24 files, `??` on 16 files prior to adding `docs/PHASE_5_READ_ONLY_ARCHITECTURE_AUDIT.md`).

---

## 18. Database Baseline (Read-Only MySQL Snapshot)

Captured from `ai-chatbot-mysql-1` (`chatbot`, `51` rows in `schema_migrations`, latest `051_email_ai_assistant.sql` executed `2026-12-12 06:01:10`):

| Table | Row Count | Notes |
|---|---:|---|
| `organizations` | 635 | — |
| `users` | 670 | — |
| `bots` | 439 | `bots.language` defaults `'English'` |
| `contacts` | 40 | — |
| `conversations` | 94 | `status ENUM('open','human','resolved')`, SLA columns present |
| `messages` | 920 | `role ENUM('system','user','assistant','agent')` |
| `conversation_notes` | 18 | Schema uses `(conversation_id, user_id, content)` |
| `message_translations` | 0 | Empty (`TranslationService` neural translation broken) |
| `support_tickets` | 20 | Platform admin helpdesk (`assigned_admin_id -> admins`) |
| `support_ticket_replies` | 40 | Includes `is_internal` admin flag |
| `organization_slas` | 14 | Default 15m first response / 240m resolution |
| `sla_breaches` | 177 | Pre-existing recorded breach rows |
| `leads` | 41 | — |
| `organization_members` | 480 | Includes `languages`, `is_available`, `max_active_chats` |
| `organization_member_bot_assignments` | 0 | Table exists, unenforced |
| `audit_logs` | 3,347 | Unused by customer conversation/ticket/SLA APIs |
| `system_settings` | 60 | Pre-existing + Stage 2/3 runtime state |

---

## 19. Limitations & Unresolved Questions

- **Runtime Execution Not Triggered:** Per strictly read-only audit rules, no live HTTP exploits, concurrent handover load tests, CLI `bin/sla-monitor.php` mutations, or live `TranslationService` Ollama calls were executed; findings rest on full source inspection and static SQL/autoload trace (including confirming `OllamaService` is absent from `vendor/composer/autoload_static.php`).
- **Pre-existing Legacy Schema Tables (`test_idx`, `test_three_way`, `admin_bots`):** Present in MySQL (`SHOW TABLES`), unused by Phase 5 modules.
- **Unresolved Architectural Decisions:** Pending user confirmation on Section 15 items before authorizing Stage 5.1.

**Stopping here per Phase 5 strictly read-only audit rules. Awaiting explicit user approval before starting any remediation stage.**
