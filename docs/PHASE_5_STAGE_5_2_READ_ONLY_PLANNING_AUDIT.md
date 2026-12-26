# PHASE 5 – STAGE 5.2: READ-ONLY FUNCTIONAL & IMPLEMENTATION PLANNING AUDIT

**Project:** Monk IT X AI Chatbot SaaS  
**Workspace:** `D:\projects\ai-chatbot`  
**Previous Stage:** Phase 5 – Stage 5.1 (Accepted with documented limitations)  
**Mode:** Strictly READ-ONLY Planning Audit — Zero source, test, `.env`, Docker, or database changes authorized  
**Audit Date:** `2026-12-19` (UTC)

---

## 1. Executive Summary

Direct source, database schema, RBAC, and frontend inspection confirms that Stage 5.2 builds directly atop Stage 5.1's tenant-isolation and AI-suppression fixes ([PHASE_5_STAGE_5_1_FINAL_ACCEPTANCE_AUDIT.md](file:///D:/projects/ai-chatbot/docs/PHASE_5_STAGE_5_1_FINAL_ACCEPTANCE_AUDIT.md)). Substantial infrastructure already exists — including `ChannelPipelineService::executeJob()`'s `outbound_delivery` retry handler, `organization_members.is_available`/`max_active_chats`, `organization_member_bot_assignments`, `automation_state`, `NotificationPreferenceService::DEFAULT_CATEGORIES['conversation_assigned']`, `audit_logs`, and `widget.js` live message polling — **but key concurrency, state-consistency, UX, RBAC, and synchronization gaps remain across `G1`–`G9`**.

Stage 5.2 can be executed **without mandatory schema migrations** if existing MySQL `InnoDB` row locks (`SELECT ... FOR UPDATE`), `audit_logs` (`action LIKE 'conversation.%'`), and existing columns are leveraged cleanly (with optional composite performance/uniqueness indexes clearly separated as owner-approved additive options in Section 13). Five product/policy decisions require explicit owner sign-off before Stage 5.2 implementation begins (Section 17).

---

## 2. Current Implementation Inventory

| Area | Verified Existing Assets | Key Verified Gaps |
|---|---|---|
| **Lifecycle & Mutations** | [status/index.php](file:///D:/projects/ai-chatbot/public/api/conversations/status/index.php), [assign/index.php](file:///D:/projects/ai-chatbot/public/api/conversations/assign/index.php), [reply.php](file:///D:/projects/ai-chatbot/public/api/conversations/reply.php), [delete.php](file:///D:/projects/ai-chatbot/public/api/conversations/delete.php); `conversations.status` (`open\|human\|resolved`), `deleted_at` | Non-atomic check-then-update SQL (no transactions / `FOR UPDATE` / state guards); `reply.php` leaves `resolved_at`/`resolved_by` populated on reopened resolved chats |
| **Handover & Queue Semantics** | `handover`, `transfer_to_human`, `return_to_ai`, manual `assign` | `return_to_ai` leaves `assigned_user_id` set; [conversations/index.php:36,76](file:///D:/projects/ai-chatbot/public/api/conversations/index.php#L36) & [conversations.js:512](file:///D:/projects/ai-chatbot/public/dashboard/conversations/js/conversations.js#L512) treat `status='open' AND assigned_user_id IS NOT NULL` as `human` |
| **Assignment & Round-Robin** | [AutomationEngine.php](file:///D:/projects/ai-chatbot/app/Services/AutomationEngine.php) `assign_conversation`, `route_by_language`, `resolveAssignee`, `rotateRoundRobin`, `automation_state` (`UNIQUE(organization_id, key_name)`) | `rotateRoundRobin()` reads & writes `automation_state` without transactions or `FOR UPDATE`; automation blindly overwrites manual/`human` assignees; `max_active_chats` & `organization_member_bot_assignments` unused |
| **Inbox Listing & Pagination** | [public/api/conversations/index.php](file:///D:/projects/ai-chatbot/public/api/conversations/index.php), [conversations.js](file:///D:/projects/ai-chatbot/public/dashboard/conversations/js/conversations.js) | `limit` only (`1..100`); omitted `limit` fetches entire org table with `GROUP BY` + `LEFT JOIN messages`; filtering/sorting occur client-side over full payload |
| **Outbound Delivery & Retries** | `messages.delivery_status` / `delivery_error`, [ChannelPipelineService.php:494-668](file:///D:/projects/ai-chatbot/app/Services/Channels/ChannelPipelineService.php#L494-L668) (`dispatchOutboundReply` + `executeJob` `outbound_delivery`), [ChannelQueueService.php](file:///D:/projects/ai-chatbot/app/Services/Channels/ChannelQueueService.php) | `reply.php` ignores `dispatchOutboundReply()` failures/retryable errors, never enqueues `outbound_delivery`, and [messages/index.php:199-212](file:///D:/projects/ai-chatbot/public/api/conversations/messages/index.php#L199-L212) omits `delivery_status` & `delivery_error` |
| **Availability & Team Controls** | [public/api/team/availability.php](file:///D:/projects/ai-chatbot/public/api/team/availability.php), [TeamService.php](file:///D:/projects/ai-chatbot/app/Services/TeamService.php), `organization_members` (`is_available`, `max_active_chats=10`, `languages`) | `GET` requires `team.view`, `POST` requires `team.manage` (blocks `Agent` & `Manager`); `max_active_chats` not editable or enforced; `team.js` lacks availability/bot-assignment UI |
| **Notifications & Audit Logs** | [NotificationPreferenceService.php](file:///D:/projects/ai-chatbot/app/Services/NotificationPreferenceService.php), [notifications/index.php](file:///D:/projects/ai-chatbot/public/api/notifications/index.php), `audit_logs`, `user_notification_reads` | Zero `audit_logs` emitted by conversation APIs; `notifications/index.php` lacks `conversation.%` `audit_logs` branch & per-user `assigned_user_id` filtering; `conversation_assigned` never triggers |
| **Viewer RBAC & Read State** | `roles`/`role_permissions` (`Viewer` rank 10 has `conversations.view`, lacks `conversations.manage`) | `conversations.js` auto-calls `assignees/` & `notes/` (`403` for Viewer) and renders write menus/composer enabled; `messages/index.php:101-106` mutates `is_read=1` on `GET` |
| **Widget Sync & Handover** | [widget.js](file:///D:/projects/ai-chatbot/public/widget.js), [chat-stream.php](file:///D:/projects/ai-chatbot/public/api/chat-stream.php), [widget/messages.php](file:///D:/projects/ai-chatbot/public/api/widget/messages.php) | `widget.js` ignores SSE `type === "mode"`, kills polling in `closeChatWindow()`, omits `saveHistory()` on `"agent"` messages, has no "Request Human Agent" trigger; Inbox has zero auto-refresh/polling |

---

## 3. Finding-by-Finding Assessment (`G1`–`G9`)

| Finding | Classification | Key Evidence & Required Work |
|---|---|---|
| **G1. Conversation Lifecycle & Atomic Transitions** | **CONFIRMED – requires implementation** | `status/index.php`, `assign/index.php`, `reply.php`, and `delete.php` perform non-locked `SELECT` followed by `UPDATE`; `reply.php` fails to clear `resolved_at`/`resolved_by` when replying to `resolved` threads. Requires `PDO::beginTransaction()` + `SELECT ... FOR UPDATE`, state-transition validation, and atomic updates. |
| **G2. Return-to-AI vs Human Queue Semantics** | **PRODUCT DECISION REQUIRED** | `return_to_ai` clears neither `assigned_user_id` nor `human` tab membership (`conversations/index.php:36,76` & `conversations.js:512` check `status = 'human' OR (status = 'open' AND assigned_user_id IS NOT NULL)`). Requires Decision 1 before coding. |
| **G3. Atomic Assignment & Round-Robin** | **CONFIRMED – requires implementation** | `AutomationEngine::rotateRoundRobin()` (`L1104-1161`) uses unlocked read-compute-upsert on `automation_state`, creating duplicate-assignment races under concurrent requests. `assign_conversation` & `route_by_language` also overwrite existing manual/`human` assignments (`L669, L727`) and ignore `organization_member_bot_assignments` (Decision 2). |
| **G4. Inbox Pagination** | **CONFIRMED – requires implementation** | `conversations/index.php` only supports optional `?limit=`. Omitted `limit` loads unbounded conversations with `LEFT JOIN messages` + `GROUP BY`. Requires server-side pagination, moving tab/channel/search/sort filters cleanly onto server SQL parameters while maintaining `counts` compatibility. |
| **G5. Outbound Delivery Status & Retry Reliability** | **PARTIALLY IMPLEMENTED – targeted completion required** | Worker/pipeline retry infrastructure already exists (`ChannelPipelineService::executeJob` `outbound_delivery` + `ChannelQueueService::enqueue`), **but** `reply.php` (`L101-144`) ignores retryable errors, enqueues zero `outbound_delivery` retries, masks failure as HTTP `200 success: true`, and `messages/index.php` (`L198-212`) + `conversations.js` hide `delivery_status` & `delivery_error`. |
| **G6. Agent Availability & Max Active Chats** | **PRODUCT DECISION REQUIRED** | `team/availability.php` blocks `Agent` self-toggles (`team.manage` required, `team.view` on GET); `max_active_chats` (default `10`) is neither editable nor enforced in `resolveAssignee()`/`assign/index.php`; `team.js` lacks availability/capacity UI. Requires Decision 3 + role permission confirmation. |
| **G7. Assignment & Handover Notifications** | **PRODUCT DECISION REQUIRED** | `NotificationPreferenceService` defines `conversation_assigned`, and `notifications/index.php` queries `audit_logs`, **but** no conversation endpoint writes `audit_logs`, `notifications/index.php` ignores `conversation.%` actions, and organization-wide queries do not filter personal assignments cleanly. Requires Decision 5. |
| **G8. Viewer RBAC & Message Read Mutation** | **CONFIRMED – requires implementation** | `conversations.js` never inspects session permissions (`403` errors on `/assignees/` & `/notes/` + exposed mutation buttons for `Viewer`/`Analyst`); `notes/index.php:14` blocks `conversations.view` on `GET`; `messages/index.php:101-106` updates `is_read = 1` inside `GET`. |
| **G9. Widget Handover & Live Message Synchronization** | **PRODUCT DECISION REQUIRED** | `widget.js` drops `mode: "human"` SSE events, clears `livePollingInterval` on minimize (`closeChatWindow()`), does not `saveHistory()` agent replies, and `conversations.js` lacks Inbox auto-refresh. Visitor "Request Human Agent" button requires Decision 4. |

---

## 4. Source Files and Functions Involved

- **Backend Services:** `app/Services/AutomationEngine.php` (`executeAction`, `resolveAssignee`, `rotateRoundRobin`, `getEligibleTeamMembers`), `app/Services/Channels/ChannelPipelineService.php` (`dispatchOutboundReply`, `executeJob`, `processInboundMessage`), `app/Services/Channels/ChannelQueueService.php` (`enqueue`), `app/Services/TeamService.php` (`getMembers`, `assignBotsToMember`), `app/Services/NotificationPreferenceService.php` (`getPreferences`), `app/Auth/SaaSAuth.php` (`requirePermission`, `hasPermission`, `userId`, `organizationId`).
- **APIs:** `public/api/conversations/index.php`, `public/api/conversations/status/index.php`, `public/api/conversations/assign/index.php`, `public/api/conversations/assignees/index.php`, `public/api/conversations/reply.php`, `public/api/conversations/delete.php`, `public/api/conversations/messages/index.php`, `public/api/conversations/notes/index.php`, `public/api/team/availability.php`, `public/api/team/members/assign-bots.php`, `public/api/notifications/index.php`, `public/api/chat-stream.php`, `public/api/widget/messages.php`, `public/api/widget/stream.php` (plus optional `public/api/widget/handover.php` if Decision 4 Option B selected).
- **Frontend:** `public/dashboard/conversations/index.html`, `public/dashboard/conversations/js/conversations.js`, `public/dashboard/team/js/team.js`, `public/dashboard/team/index.html`, `public/widget.js`.

---

## 5. Confirmed Issues vs. Stage 5.1 Already-Resolved Items

- **Already Resolved in Stage 5.1 (Do Not Reopen):** Cross-tenant `assigned_user_id` IDOR in `status/index.php` & `AutomationEngine::resolveAssignee()`, server-side `status === 'human'` suppression in `chat.php`, post-LLM live status/deletion re-checks in `chat.php`/`chat-stream.php`/`ChannelPipelineService.php`, `AutomationEngine::create_conversation_note` SQL schema, `deleted_at IS NULL` in 15 files, customer `support/index.php` `internal_notes` leak, `slas/check.php` POST+CSRF, `notes/index.php` JSON CSRF, `translations.php` & `v1/conversations.php` GET-only checks, raw `$e->getMessage()` sanitization across 17 endpoints, and English language normalization.
- **Confirmed Remaining for Stage 5.2:** All lifecycle atomicity (`G1`), `return_to_ai` semantics (`G2`), `rotateRoundRobin()` locking & automation overwrite guards (`G3`), pagination (`G4`), `reply.php` delivery/retry exposure (`G5`), `availability.php` RBAC & `max_active_chats` (`G6`), assignment/handover notifications & `audit_logs` (`G7`), Viewer UX & `GET` read mutation (`G8`), and widget/inbox live sync (`G9`).

---

## 6. Security & Concurrency Risk Assessment

1. **Double-Reply / Lost-State Races (`G1`):** Without `SELECT ... FOR UPDATE` inside a transaction, simultaneous `resolve` + `reply` or `delete` + `handover` can leave inconsistent `status`, `resolved_at`, `resolved_by`, or orphaned side-effects (notes/webhooks). Notice Stage 5.1 added `AND deleted_at IS NULL` on `UPDATE` statements, so soft-delete already blocks late updates from modifying DB rows, **but** endpoints do not detect `rowCount() === 0` or lock rows across `UPDATE` + `INSERT conversation_notes` + `WebhookService::dispatch`.
2. **Round-Robin Duplicate Assignment (`G3`):** Two concurrent incoming chats call `rotateRoundRobin()` outside a transaction, both read the same `automation_state.last_assigned_user_id`, both select the same agent `U1`, and both write `U1` cleanly — skewing workload and potentially exceeding `max_active_chats` (especially when `G6` capacity checks are added).
3. **Automation Overwriting Manual Human Handover (`G3`):** `AutomationEngine::executeAction` (`assign_conversation` / `route_by_language` triggered on `message.received`) sets `assigned_user_id` unconditionally even when `c.status = 'human'` or `c.assigned_user_id` was manually assigned by a supervisor.
4. **`GET` State Mutation & Privilege Frustration (`G8`):** `GET /api/conversations/messages/?conversation_id=X` mutates `is_read = 1` for `Viewer` / `Analyst` roles (`conversations.view`), altering unread indicators for `Agent`/`Manager` staff. Meanwhile, `notes/index.php:14` rejects `Viewer`/`Analyst` `GET` calls with `403`, and `conversations.js` triggers spurious `403`s on `assignees/`.
5. **Silent Delivery Failure in `reply.php` (`G5`):** External channel failures return HTTP `200` `success: true`, leading support staff to believe visitors received critical replies when external delivery failed (`messages.delivery_status = 'failed'`). Retry queue `dedup_key = "out_retry:{$messageId}"` prevents duplicate retries cleanly once wired.
6. **Public Widget Handover Abuse Risk (`G9` Decision 4 Option B):** Any visitor-initiated handover endpoint must verify active `api_key` + `WidgetSecurity::enforceCorsAndOrigin()`, enforce `RateLimiter`, check `SubscriptionEntitlementService::getExternalChannelEntitlement(..., 'human_handover')` or bot handover settings without leaking plan/org details, scope strictly to `(bot_id, session_id)` with `deleted_at IS NULL`, and remain idempotent if already `'human'`.

---

## 7. State-Transition Matrix (`G1` Proposed Model)

Statuses remain strictly **`open`**, **`human`**, **`resolved`**, plus **soft-deleted (`deleted_at IS NOT NULL`)** — zero new status enums introduced.

| Current State | Trigger / Action | Allowed? | Required Auth / Actor | Target State & Column Side Effects |
|---|---|---|---|---|
| **Any (`deleted_at IS NOT NULL`)** | Any mutation (`status`, `assign`, `reply`, `delete`, `automation`, `widget`) | **REJECT (`404`)** | N/A | Immutable; zero writes permitted (`AND deleted_at IS NULL`) |
| `open` | `handover` / `transfer_to_human` (dashboard) | **ALLOW** | `conversations.manage` + `human_handover` entitlement | `status='human'`, validated `assigned_user_id` (explicit / existing / actor), `human_handover_at=COALESCE(...,NOW)`, `human_handover_by=actor`, `resolved_at=NULL`, `resolved_by=NULL`, note + audit + notif |
| `open` | `reply.php` (staff reply) | **ALLOW** | `conversations.manage` + `human_handover` entitlement | `status='human'`, `assigned_user_id=COALESCE(existing, actor)`, `is_read=1`, `first_response_at=COALESCE(...,NOW)`, `human_handover_at=COALESCE(...,NOW)`, `human_handover_by=COALESCE(...,actor)`, `resolved_at=NULL`, `resolved_by=NULL` |
| `open` | `assign` (`assign/index.php` / automation) | **ALLOW** | `conversations.manage` / `AutomationEngine` | `assigned_user_id=target` (respecting Decision 2 & G6 capacity; automation skips if `assigned_user_id IS NOT NULL`) |
| `open` | `resolve` | **ALLOW** | `conversations.manage` | `status='resolved'`, `resolved_at=UTC_TIMESTAMP()`, `resolved_by=actor` |
| `open` | `return_to_ai` | **IDEMPOTENT / NO-OP (`200`)** | `conversations.manage` | Remains `open`; avoids duplicate `"Returned to AI"` note |
| `human` | `return_to_ai` | **ALLOW** | `conversations.manage` | `status='open'`, `resolved_at=NULL`, `resolved_by=NULL`; `assigned_user_id` handled per **Decision 1**; note + audit |
| `human` | `handover` / `transfer_to_human` | **ALLOW (reassign / idempotent)** | `conversations.manage` + `human_handover` | Keeps `status='human'`; updates `assigned_user_id` if explicitly passed; preserves original `human_handover_at` via `COALESCE`; avoids duplicate note if no change |
| `human` | `reply.php` | **ALLOW** | `conversations.manage` + `human_handover` | Remains `status='human'`, `is_read=1`, `first_response_at=COALESCE(...)`, preserves assignee or sets actor if NULL |
| `human` | `assign` | **ALLOW** | `conversations.manage` (automation **blocked** unless forced rule) | Updates `assigned_user_id` (validated + capacity check); keeps `status='human'` |
| `human` | `resolve` | **ALLOW** | `conversations.manage` | `status='resolved'`, `resolved_at=UTC_TIMESTAMP()`, `resolved_by=actor` |
| `resolved` | `reopen` | **ALLOW** | `conversations.manage` | `status='open'`, `resolved_at=NULL`, `resolved_by=NULL` |
| `resolved` | `handover` / `transfer_to_human` | **ALLOW** | `conversations.manage` + `human_handover` | `status='human'`, `resolved_at=NULL`, `resolved_by=NULL`, sets assignee & handover timestamps |
| `resolved` | `reply.php` | **ALLOW** | `conversations.manage` + `human_handover` | `status='human'`, **clears `resolved_at=NULL`, `resolved_by=NULL`**, sets `is_read=1`, `first_response_at=COALESCE(...)` |
| `resolved` | `return_to_ai` | **ALLOW (or REJECT `409` if reopen preferred)** | `conversations.manage` | Recommended: transition `resolved -> open` clearing `resolved_at=NULL`, `resolved_by=NULL` (same semantics as reopen to AI) |
| `resolved` | `assign` | **ALLOW or REJECT (`409`)** | `conversations.manage` | Safe either way; recommended **ALLOW** (keeps `status='resolved'`) or require reopen; avoid auto-assignment from `AutomationEngine` on `resolved` |
| `open`/`human`/`resolved` | `delete` (`delete.php`) | **ALLOW** | `conversations.manage` | `deleted_at=UTC_TIMESTAMP()`, `deleted_by=actor` (under row lock; atomic `rowCount() === 1`) |
| `open`/`human`/`resolved` | `mark_read` / `mark_unread` | **ALLOW** | `conversations.manage` | Updates `is_read` (`1`/`0`) without altering `status`, `resolved_*`, or `updated_at` (explicit non-mutating `updated_at = updated_at` prevents inbox sort jumping on read toggle!) |

*(Important subtle MySQL catch observed in `SHOW CREATE TABLE conversations`: `updated_at` has `ON UPDATE CURRENT_TIMESTAMP`, so toggling `is_read` updates `updated_at` and jumps conversations to the top of "Newest first" unless `updated_at = updated_at` is set on `mark_read`/`mark_unread`!)*

---

## 8. Return-to-AI vs. Human Queue Semantics (`G2` / Decision 1)

Root cause confirmed in [public/api/conversations/index.php:36,76](file:///D:/projects/ai-chatbot/public/api/conversations/index.php#L36) and [conversations.js:512](file:///D:/projects/ai-chatbot/public/dashboard/conversations/js/conversations.js#L512): both SQL and JS filter the `Human` tab using `c.status = 'human' OR (c.status = 'open' AND c.assigned_user_id IS NOT NULL)`.

### Option A: Clear `assigned_user_id` on `return_to_ai`
- **Behavior:** `return_to_ai` sets `status = 'open', assigned_user_id = NULL` (while recording previous assignee in `conversation_notes` and `audit_logs`); human queue SQL simplifies to `c.status = 'human'` (or keeps `OR` cleanly).
- **Database & History Impact:** Loses fast SQL column attribution of which agent previously handled an `open` AI conversation (`conversations.assigned_user_id` becomes `NULL`); historical attribution exists only in `conversation_notes` / `audit_logs` / `messages.author_user_id`.
- **Inbox & Human Queue Impact:** Returned conversation immediately leaves `Human` tab (`count_human` drops) and enters `Unassigned` tab (`count_unassigned` rises).
- **Analytics Impact:** `public/api/analytics/advanced.php:87` (`COUNT(c.id) AS conversations_handled` joined on `c.assigned_user_id = u.id`) **under-counts** agents whose conversations were returned to AI!
- **Automation Impact:** Allows future `assign_conversation` rules (which check `assigned_user_id IS NULL`) to re-route the thread cleanly if handed over again.

### Option B: Preserve `assigned_user_id` as Attribution & Filter Human Queue Strictly by `status = 'human'`
- **Behavior:** `return_to_ai` sets `status = 'open'` and preserves `assigned_user_id`; `conversations/index.php` (`L36, L76`) and `conversations.js` (`L512`) define the Human Queue strictly as `c.status = 'human'` (and optionally show "Last handled by X" badge without routing to human mode).
- **Database & History Impact:** Zero loss of assignee column data (`conversations.assigned_user_id`, `human_handover_by`, `human_handover_at` remain intact).
- **Inbox & Human Queue Impact:** Returned conversations immediately exit the `Human` tab (`count_human` drops) and do NOT falsely clutter `Unassigned` if an owner/account manager retains relationship attribution; `G6` active-chat capacity counts `status = 'human'` rather than `open` AI chats, so preserved attribution does **not** consume agent concurrent chat slots!
- **Analytics Impact:** Preserves accurate `advanced.php` team performance (`conversations_handled`, `resolved_count`).
- **Automation Impact:** Rules that skip when `assigned_user_id IS NOT NULL` preserve sticky agent ownership, OR `AutomationEngine` can reassign on explicit handover if agent is unavailable.

---

## 9. Assignment & Bot-Isolation Policy (`G3` / Decision 2)

`organization_member_bot_assignments` currently has **`0` rows** in MySQL (`0` configured assignments across 635 organizations). Enforcing it blindly everywhere would immediately lock out every existing non-Owner workspace user from Inbox & Agents!

- **Option A: Enforce `organization_member_bot_assignments` Globally (Strict Allowlist)**
  - Only `Owner`/`Admin` (or `hierarchy_rank >= 80`) see all org bots; `Manager`/`Agent`/`Viewer`/`Analyst` see **0 conversations/bots** unless explicitly granted rows in `organization_member_bot_assignments`.
  - **Risk:** Breaking change for all existing multi-member workspaces (`0` rows seeded today). Requires backfill/onboarding defaults or explicit warning before rollout.
- **Option B: Enforce Opt-In When Assignment Rows Exist for User (Backward-Compatible Hybrid)** *(Recommended in Section 17)*
  - If a member has `>= 1` row in `organization_member_bot_assignments` (and `role` rank `< 80`), scope Inbox (`conversations/index.php`, `messages`, `status`, `assign`, `reply`, `delete`, `notes`) AND `AutomationEngine::resolveAssignee()` eligible agents strictly to those assigned `bot_id`s.
  - If a member has **0** rows in `organization_member_bot_assignments`, preserve organization-wide access cleanly.
  - **Advantage:** 100% non-breaking for existing customers while making `assign-bots.php` immediately enforceable whenever a workspace restricts an agent to specific bots.

### Atomic Round-Robin Strategy (`G3`)
1. Wrap `rotateRoundRobin()` inside `Database` transaction (`$ownTx = !$db->inTransaction()`), executing `SELECT state_value FROM automation_state WHERE organization_id = :org_id AND key_name = :key_name FOR UPDATE`.
2. Ensure row lock exists even on first creation using `INSERT IGNORE INTO automation_state (organization_id, key_name, state_value) VALUES (:org_id, :key_name, '{}')` **before** `SELECT ... FOR UPDATE` (prevents gap-lock/race on first insert for a new `stateKey` without any schema change!).
3. Compute next eligible user inside the lock, `UPDATE automation_state SET state_value = ... WHERE organization_id = ... AND key_name = ...`, and commit.
4. For `assign_conversation` / `route_by_language`: execute atomic conditional update `UPDATE conversations c INNER JOIN bots b ON b.id = c.bot_id SET c.assigned_user_id = :uid ... WHERE c.id = :cid AND b.organization_id = :org_id AND c.deleted_at IS NULL AND c.status != 'human' AND c.assigned_user_id IS NULL` (unless rule explicitly allows overwrite), preventing automation from clobbering manual/human handovers.

---

## 10. Inbox Pagination Proposal (`G4`)

Inspecting `public/api/conversations/index.php` (`L128-267`) and `conversations.js` (`L402-560`):
- **Offset/Page vs. Cursor Comparison:**
  - Inbox supports 3 sort modes: `newest` (`updated_at DESC, id DESC`), `oldest` (`updated_at ASC, id ASC`), and `unread` (`is_read ASC, updated_at DESC, id DESC`), plus dynamic tabs (`all`, `open`, `human`, `unassigned`, `leads`, `unread`, `resolved`), `channel`, and `search`.
  - When a new visitor message arrives, a conversation's `updated_at` jumps to the top (`newest`) or `is_read` flips (`unread`), which makes a `(updated_at, id)` **keyset cursor** cleanly prevent duplicates when scrolling `newest`/`oldest`, whereas `page`+`limit` (`offset`) fits classic page buttons or can duplicate/skip 1 row if a thread bumps while scrolling.
- **Recommended Hybrid Strategy:**
  - Move `tab`, `channel`, `search`, and `sort` filtering from client-only JS ([conversations.js:505-560](file:///D:/projects/ai-chatbot/public/dashboard/conversations/js/conversations.js#L505-L560)) cleanly onto `GET /api/conversations/` query params (keeping client `applyFilters` harmlessly consistent).
  - Use **keyset cursor (`cursor` = encoded `updated_at|id` or `page`/`offset` + `limit` default `25`, max `100`)** — specifically: **Keyset Cursor (`cursor` + `limit`) for `newest`/`oldest` ("Load more" button in left-rail inbox)** with safe `offset`/`page` fallback for `unread` sort (where `is_read` is boolean 0/1) — OR standard server `page` + `limit` (`default 30`, `max 100`) with client-side deduplication by `conversation.id` on "Load more"!
  - **Key Performance Fix (No Schema Change):** Replace `LEFT JOIN messages m ... GROUP BY c.id, ... COUNT(m.id)` (which currently aggregates all messages across every conversation in the org before applying `LIMIT`) with either a subquery `(SELECT COUNT(*) FROM messages m WHERE m.conversation_id = c.id) AS message_count` ONLY on the paginated outer rows (`WHERE` + `ORDER BY` + `LIMIT` first, or correlated scalar subquery executed after `LIMIT`!) — huge speedup on large inboxes!
  - **Backward Compatibility:** Preserve all existing top-level response keys (`success`, `counts`, `conversations`) and add additive `pagination: { limit, total, has_more, next_cursor, page }` so existing callers (`tests/`, dashboard) continue working untouched.

---

## 11. Outbound Delivery Status & Retry Design (`G5`)

Reuses existing infrastructure with **zero new tables or worker scripts**:
1. **[public/api/conversations/reply.php](file:///D:/projects/ai-chatbot/public/api/conversations/reply.php):**
   - Insert `messages` row with `delivery_status = ($channel === 'website' ? 'sent' : 'pending')`.
   - Call `ChannelPipelineService::dispatchOutboundReply($pdo, $organizationId, $convo, $content, $messageId, true)`.
   - On external failure (`!$dispatchResult['delivered']` for non-`website` channels):
     - If `!empty($dispatchResult['retryable'])`: enqueue idempotent retry via `ChannelQueueService::enqueue($pdo, $channel, 'outbound_delivery', ['conversation_id' => $conversationId, 'message_id' => $messageId, 'text' => $content, 'is_human' => true], 'out_retry:' . $messageId, $organizationId, (int)($convo['channel_integration_id'] ?? 0) ?: null, null, 3, null, max(5, (int)($dispatchResult['retry_after'] ?? 5)))`, update `messages.delivery_status = 'retrying'` (or `'pending'`), and trigger `ChannelQueueService::triggerWorkerAsync($jobId)` if worker not alive.
     - If permanent failure (`empty($dispatchResult['retryable'])`): keep `messages.delivery_status = 'failed'` (already written by `dispatchOutboundReply()`).
   - **Honest API Response Contract:**
     - Return `delivery_status` (`'sent'`, `'retrying'`, `'failed'`), `delivery_error` (sanitized), `retryable`, `queued_retry` (`bool`), and `retry_job_id` inside both `message` and top-level JSON.
     - Keep HTTP `200` with `success: true` if message was saved in DB & queued/attempted (or HTTP `502`? Note: returning HTTP `200` with `message.delivery_status = 'failed'|'retrying'` allows `conversations.js` to render the saved agent bubble immediately with a clear red `"Failed to deliver"` / yellow `"Retrying delivery..."` badge + warning toast instead of losing the agent's typed message in UI — matching how `messages` DB row already exists!).
2. **[public/api/conversations/messages/index.php:198-212](file:///D:/projects/ai-chatbot/public/api/conversations/messages/index.php#L198-L212):** Add `m.delivery_status` and `m.delivery_error` to the `SELECT` list.
3. **[conversations.js](file:///D:/projects/ai-chatbot/public/dashboard/conversations/js/conversations.js):** Render subtle delivery status indicator on `agent` / `assistant` channel bubbles (`Sending/Retrying`, `Failed: <sanitized error>`), plus manual `"Retry send"` button calling an idempotent retry action if permanently/transiently failed.

---

## 12. Agent Availability & Capacity Proposal (`G6` / Decision 3)

### Current vs. Proposed Permission Matrix (`public/api/team/availability.php`)

| Role (Rank) | Read Team Availability (`GET`) | Toggle Own `is_available` (`POST` self) | Toggle Other Member's Availability / `languages` / `max_active_chats` (`POST` target) | Assign Bots (`assign-bots.php`) |
|---|---|---|---|---|
| **Owner (`100`)** | Allowed | Allowed | Allowed | Allowed |
| **Admin (`80`)** | Allowed | Allowed | Allowed (`team.manage`) | Allowed |
| **Manager (`60`)** | Allowed (`team.view`) | Allowed (self) | Pending confirmation (currently lacks `team.manage`) | Lacks `team.manage` |
| **Developer (`50`)** | Denied | Denied | Denied | Denied |
| **Agent (`40`)** | **Currently Denied** -> Allow **self** (`conversations.manage` or `conversations.view`) | **Currently Denied** -> **Allow self** (`$targetUserId === SaaSAuth::userId()` with `conversations.manage`) | **Denied (`403`)** | Denied |
| **Analyst (`30`)** | Denied | Denied | Denied | Denied |
| **Viewer (`10`)** | Denied | Denied | Denied | Denied |

### Proposed `max_active_chats` Calculation & Enforcement (Decision 3)
- **Active Chat Definition (Recommended):** `SELECT COUNT(*) FROM conversations c INNER JOIN bots b ON b.id = c.bot_id WHERE b.organization_id = ? AND c.assigned_user_id = ? AND c.status = 'human' AND c.deleted_at IS NULL` (excludes `resolved`, `deleted_at IS NOT NULL`, and AI-handled `open` conversations, especially if Decision 1 preserves `assigned_user_id` on `return_to_ai`!).
- **Enforcement Points:**
  1. `AutomationEngine::resolveAssignee()` & `rotateRoundRobin()` filter candidate pool to members whose active chat count `< COALESCE(NULLIF(om.max_active_chats, 0), 10)` (or treat `max_active_chats <= 0` cleanly). Lock candidate selection / assignment carefully so concurrent workers don't overshoot capacity.
  2. Manual `assign/index.php` and `status/index.php` (`handover`): **Option 3A** hard-block (`409` capacity reached unless `force: true` by Manager/Admin/Owner), OR **Option 3B** enforce strictly on automated routing while allowing explicit manual supervisor override with warning metadata (`capacity_exceeded: true`).
- **Exhaustion Fallback (When All Eligible Agents Are Unavailable or At Capacity):**
  - Do **not** assign `assigned_user_id` blindly to an over-capacity or unavailable agent (`resolveAssignee()` returns `null`); leave conversation **unassigned** (`assigned_user_id = NULL`, `status = 'human'` if handover triggered so AI stays paused and chat surfaces prominently in Inbox `Human` + `Unassigned` queues + team alert notification).

---

## 13. Notification & Audit Event Proposal (`G7` / Decision 5)

Using existing `audit_logs` + existing `user_notification_reads` + `NotificationPreferenceService` (zero new tables needed):

1. **Audit Events to Emit (`audit_logs`):**
   - `conversation.assigned` (`organization_id`, `user_id` = actor, `resource_type = 'conversation'`, `resource_id = $conversationId`, `metadata = {assigned_user_id, previous_assigned_user_id, source: 'manual'|'automation'|'handover'}`)
   - `conversation.unassigned`
   - `conversation.handover` (`{assigned_user_id, previous_status, reason}`)
   - `conversation.returned_to_ai` (`{previous_assigned_user_id, assigned_user_id_cleared: bool}`)
   - `conversation.resolved` & `conversation.reopened`
   - `conversation.deleted`
2. **Notifications Integration ([public/api/notifications/index.php](file:///D:/projects/ai-chatbot/public/api/notifications/index.php)):**
   - Add a `UNION ALL` branch reading `audit_logs al WHERE al.organization_id = :org_id AND al.action IN ('conversation.assigned', 'conversation.handover', 'conversation.returned_to_ai', 'conversation.resolved')`.
   - **Per-User Recipient Filtering & Preference Respect:**
     - `conversation.assigned`: visible only to the newly `assigned_user_id` (`JSON_EXTRACT(al.metadata, '$.assigned_user_id') = :current_user_id`), gated by `NotificationPreferenceService::getPreferences()` (`conversation_assigned.in_app` + optional email dispatch via `MailService` when `MAIL_ENABLED` & `conversation_assigned.email` are true).
     - Unassigned `conversation.handover` (e.g. visitor request or exhausted agent capacity): visible to active `Owner`/`Admin`/`Manager`/`Agent` members (with `conversation_alerts`/`conversation_assigned` enabled).
   - **Deduplication:** `audit_logs.id` produces unique notification key `audit-conv-{al.id}`; reassignment only notifies the new assignee (if `newAssigneeId !== previousAssigneeId`).

---

## 14. Viewer RBAC & Safe Read-State Contract (`G8`)

### Role / Action Matrix (Inbox Module)

| Action / Endpoint | Owner / Admin / Manager / Agent (`conversations.manage`) | Viewer / Analyst (`conversations.view` only) |
|---|---|---|
| View conversation list & messages (`GET conversations/`, `GET messages/`) | **Allow** | **Allow** |
| View internal notes (`GET notes/`) | **Allow** | **Recommend Allow read-only** (`conversations.view`) OR hide notes panel for Viewer |
| View assignable team list (`GET assignees/`) | **Allow** | **Hide UI call (`403` otherwise)** — skip `loadTeamMembers()` when `!canManageConversations` |
| Send reply / add note / assign / status change / delete / translate / sentiment | **Allow** | **Reject (`403` backend) + Hide/Disable in UI** (composer, row menu write items, thread menu write items, translate button) |
| Auto-mark `is_read = 1` on viewing thread | **Explicit POST only** | **Never mutate (`skip_mark_read` / no `GET` write)** |

### Safe Read-State Contract
- Remove implicit `UPDATE conversations SET is_read = 1` from `GET /api/conversations/messages/index.php` (`L101-106`).
- Reuse existing `POST /api/conversations/status/index.php` with `action: 'mark_read'` (or `'mark_unread'`) — which already enforces `POST`, CSRF, and `conversations.manage`!
- In [conversations.js](file:///D:/projects/ai-chatbot/public/dashboard/conversations/js/conversations.js): fetch `/api/auth/session.php` on `DOMContentLoaded` (matching [team.js:72-93](file:///D:/projects/ai-chatbot/public/dashboard/team/js/team.js#L72-L93)), cache `canManage = permissions.includes('conversations.manage')`:
  - Only call `/api/conversations/assignees/` if `canManage`.
  - Only call `POST /api/conversations/status/` (`action: 'mark_read'`) when `canManage && convo.is_read === false && !options.skipMarkRead`.
  - Hide write controls (Reply/Note composer, Assign, Take Over/Return to AI, Resolve/Reopen, Mark Read/Unread, Delete, Translate) when `!canManage`.

---

## 15. Widget Handover & Live Synchronization (`G9` / Decision 4)

### Current Widget & Inbox Deficiencies Verified
1. [widget.js:2223-2275](file:///D:/projects/ai-chatbot/public/widget.js#L2223-L2275): ignores `data.type === "mode"` (`mode: "human"`) emitted by [chat-stream.php:373,717](file:///D:/projects/ai-chatbot/public/api/chat-stream.php#L373); never displays a "Connected to live support agent" notice when transferred.
2. [widget.js:1547-1553](file:///D:/projects/ai-chatbot/public/widget.js#L1547-L1553): `closeChatWindow()` stops `livePollingInterval`, so minimized visitors never receive unread badge increments (`L1978-1981`) or chime notifications.
3. [widget.js:1974-1981,1131-1151](file:///D:/projects/ai-chatbot/public/widget.js#L1974-L1981): `addMessage(..., "agent")` never calls `saveHistory()`, `saveHistory()` / `restoreHistory()` lacks `"agent"` role + `authorName`, and `lastPolledMessageId` starts at `0` on refresh (causing agent messages to duplicate or disappear across reloads).
4. [conversations.js](file:///D:/projects/ai-chatbot/public/dashboard/conversations/js/conversations.js): zero background polling (`setInterval`) to refresh list counts or open thread messages when visitors reply.

### Handover Options (Decision 4)
- **Option A: Keep Agent/Automation-Initiated Handover Only (Fix Sync Only)**
  - Add SSE `data.type === "mode"` handling (`mode: "human"` banner + active status), keep slow/visibility-aware background polling (`8s` open / `20s–30s` minimized while `sessionId` active and `document.visibilityState === 'visible'`) when in `human` mode or recent chat, persist `"agent"` role + `authorName` + `messageId` deduplication in `localStorage`/`sessionStorage` (`lastPolledMessageId` hydrated from stored history or `/api/widget/messages.php`), and add light Inbox polling (`10s–15s` paused when tab hidden or composing/menu open).
  - Existing `.ai-chatbot-handover-bar` keeps WhatsApp / Callback / Get in Touch unchanged.
- **Option B: Add Visitor-Initiated "Request Human Agent" Trigger in Widget**
  - Includes **all** Option A sync fixes, PLUS:
    - New endpoint `POST /api/widget/handover.php` (authenticated via `api_key`, `WidgetSecurity::enforceCorsAndOrigin()`, `RateLimiter`, entitlement check `'human_handover'`, transitions `(bot_id, session_id)` conversation inside transaction to `status='human'` if `open`/`resolved`, optionally triggers `AutomationEngine` / `assign_conversation` + team handover notification + system note `"Visitor requested a human support agent."`).
    - Optional `WidgetSettingsService` toggle (stored inside `bots.widget_settings` JSON — zero schema migration!) to enable/label `"Talk to a Human"` button in `.ai-chatbot-handover-bar`.

---

## 16. Database & Migration Assessment

Inspected `SHOW CREATE TABLE` across all 13 core tables. **Stage 5.2 can be implemented with ZERO mandatory database migrations:**
- All needed columns (`conversations.status`, `assigned_user_id`, `human_handover_at`, `human_handover_by`, `resolved_at`, `resolved_by`, `is_read`, `deleted_at`; `messages.delivery_status`, `delivery_error`; `organization_members.is_available`, `max_active_chats`, `languages`; `organization_member_bot_assignments`; `automation_state`; `audit_logs`; `channel_jobs`) already exist in schema `051`.
- **Optional Future Additive Indexes (Separate Owner Approval Only, Not Required to Start):**
  1. `conversations`: composite index `idx_conv_org_list (bot_id, deleted_at, updated_at, id)` for fast keyset pagination on large inboxes.
  2. `conversations`: generated/filtered active-session uniqueness or app-level lock for `(bot_id, session_id)` when `deleted_at IS NULL` (since MySQL 8.0 has no partial unique index, a `UNIQUE(bot_id, session_id)` would conflict with soft-deleted sessions unless keyed on a virtual `active_flag` column).

---

## 17. Required Owner Decisions (Open Before Implementation)

1. **Decision 1 — Return to AI (`G2`):**
   - *Option A:* Clear `assigned_user_id = NULL` on `return_to_ai` (records history in note/audit only; reduces `analytics/advanced.php` `conversations_handled`).
   - *Option B (Recommended):* Preserve `assigned_user_id` as historical/owner attribution, and fix `conversations/index.php` + `conversations.js` `Human` filter/counter to strictly check `c.status = 'human'`.
2. **Decision 2 — Bot Assignment Policy (`G3`):**
   - *Option A:* Enforce `organization_member_bot_assignments` strictly for all non-Owner/Admin members (`0` rows exist today -> breaks existing multi-user workspaces unless seeded).
   - *Option B (Recommended):* Enforce `organization_member_bot_assignments` when a member has `>= 1` assigned bot row; otherwise preserve org-wide access.
3. **Decision 3 — Agent Capacity (`G6`):**
   - Confirm active chat metric (`status = 'human' AND deleted_at IS NULL` per org), confirm whether manual supervisor handover/assign allows override (with warning) or hard-blocks (`409`) when `max_active_chats` is reached, and confirm fallback (`status = 'human', assigned_user_id = NULL` queued unassigned when all agents are unavailable/full).
   - Also confirm whether `Agent` self-toggle (`is_available`) requires `conversations.manage` (recommended) and whether `Manager` should also toggle team availability/capacity or keep that Owner/Admin (`team.manage`).
4. **Decision 4 — Visitor-Initiated Human Handover (`G9`):**
   - *Option A:* Agent/automation-initiated handover only (fix widget/inbox live sync & persistence).
   - *Option B (Recommended if live-chat CTA desired):* Add opt-in `widget_settings` "Talk to Human" button + `POST /api/widget/handover.php` (requires `human_handover` entitlement check).
5. **Decision 5 — Assignment & Handover Notifications (`G7`):**
   - Confirm recipients: assignee gets `conversation.assigned` (`in_app` + optional `email` per `NotificationPreferenceService`), and confirm whether unassigned `conversation.handover` alerts notify all available org agents/managers and whether `conversation.returned_to_ai` creates an audit log only (recommended) or an active notification.

---

## 18. Dependency-Driven Implementation Breakdown (Proposed)

Recommended execution sequence (shared foundations first to avoid double-editing `status/index.php`, `AutomationEngine.php`, and `conversations.js`):

- **Stage 5.2-A: Conversation State Model & Atomic Transitions (`G1`, `G2`)**
  - *Scope:* Transaction + `SELECT ... FOR UPDATE` + transition validation across `status/index.php`, `assign/index.php`, `reply.php`, `delete.php`; clear `resolved_*` on `reply` to resolved chats; preserve `updated_at` on `mark_read`/`unread`; implement Decision 1 `return_to_ai` & `human` tab counts.
  - *Exact files likely affected:* `public/api/conversations/{status/index.php, assign/index.php, reply.php, delete.php, index.php}`, `public/dashboard/conversations/js/conversations.js`.
  - *Dependencies:* Owner Decision 1.
  - *Security checks:* Preserve Stage 5.1 tenant isolation, `deleted_at IS NULL`, `assigned_user_id` membership validation, `human_handover` entitlement check, and CSRF/RBAC.
  - *Test requirements:* Parallel `reply` vs `resolve` vs `delete` vs `handover` concurrency tests; verify `resolved_at`/`resolved_by` cleared on reopen/reply and `count_human` / `human` tab accuracy after `return_to_ai`.
  - *Acceptance criteria:* Zero torn states under concurrent requests; `human` queue reflects approved Decision 1 behavior; Stage 5.1 tests (`25/25`) remain green.
  - *Stop conditions:* Stop on completion of `5.2-A` tests if separately gated, or continue only if authorized.

- **Stage 5.2-B: Atomic Round-Robin, Automation Guard & Bot-Assignment Policy (`G3`)**
  - *Scope:* `INSERT IGNORE` + transactional `SELECT ... FOR UPDATE` locking inside `AutomationEngine::rotateRoundRobin()`, guard `assign_conversation`/`route_by_language` against overwriting `human` or already-assigned chats, implement Decision 2 bot-assignment helper across Inbox & `AutomationEngine`.
  - *Exact files likely affected:* `app/Services/AutomationEngine.php`, `app/Services/TeamService.php`, `public/api/conversations/{index.php, assign/index.php, assignees/index.php, status/index.php, reply.php, delete.php, messages/index.php, notes/index.php}`.
  - *Dependencies:* Owner Decision 2, Stage 5.2-A.
  - *Security checks:* Enforce org & active-member isolation on round-robin pool; reject unauthorized bot access when Decision 2 restrictions apply; preserve cross-tenant protections.
  - *Test requirements:* Concurrent multi-process `rotateRoundRobin()` uniqueness distribution test; automation non-overwrite test on `status='human'`/assigned chats; bot-scoped vs unrestricted member visibility test.
  - *Acceptance criteria:* Zero duplicate round-robin assignments under parallel execution; manual handovers never overwritten by background rules; Decision 2 enforcement passes.
  - *Stop conditions:* Stop if Decision 2 requires customer backfill policy or on test failure.

- **Stage 5.2-C: Agent Availability, Capacity Enforcement & Team Controls (`G6`)**
  - *Scope:* Allow `Agent` self-read/self-toggle on `public/api/team/availability.php`, validate/persist `max_active_chats` (Owner/Admin/per-decision Manager), enforce `max_active_chats` in `AutomationEngine` + `assign/index.php`/`status/index.php` per Decision 3, and add Team UI controls (`is_available`, `languages`, `max_active_chats`, `assign-bots.php`).
  - *Exact files likely affected:* `public/api/team/availability.php`, `app/Services/AutomationEngine.php`, `public/api/conversations/{assign,status}/index.php`, `public/dashboard/team/{index.html,js/team.js}`, `public/dashboard/conversations/js/conversations.js`.
  - *Dependencies:* Owner Decision 3, Stage 5.2-B.
  - *Security checks:* `Agent` cannot modify another user's `is_available`, `languages`, `max_active_chats`, or role (`403`); sanitize 500 error in `availability.php:78`; enforce CSRF & org ownership.
  - *Test requirements:* Role permission matrix tests (`Owner`/`Admin`/`Manager`/`Agent`/`Viewer`); concurrent assignment capacity test ensuring agent active count never exceeds `max_active_chats`; all-agents-full fallback test.
  - *Acceptance criteria:* Self-availability works for `Agent` without privilege escalation; capacity limits & fallback strictly respected.
  - *Stop conditions:* Stop if Manager permission boundary or override semantics conflict with RBAC rules.

- **Stage 5.2-D: Inbox Pagination & Outbound Delivery Reliability (`G4`, `G5`)**
  - *Scope:* Server-side `tab`/`channel`/`search`/`sort` + pagination (`limit` + cursor/page + optimized `message_count`) in `conversations/index.php` & `conversations.js`; wire `reply.php` transient failures (`retryable=true`) to `ChannelQueueService::enqueue(..., 'outbound_delivery', ...)` + honest `delivery_status` response; expose `delivery_status`/`delivery_error` in `messages/index.php` & Inbox UI.
  - *Exact files likely affected:* `public/api/conversations/{index.php, reply.php, messages/index.php}`, `public/dashboard/conversations/js/conversations.js`.
  - *Dependencies:* Stage 5.2-A, Stage 5.2-B (if bot-scoped listing applies).
  - *Security checks:* Whitelisted `ORDER BY` & tab bindings (zero SQL injection); scrub external delivery errors via `ChannelErrorSanitizer`; dedup key `'out_retry:' . $messageId` prevents duplicate sends.
  - *Test requirements:* Pagination stability test across sorting & mid-scroll timestamp updates; mock transient WhatsApp/Telegram failure in `reply.php` -> `channel_worker.php --once` recovery to `delivery_status='sent'`; permanent failure marks `'failed'` visibly.
  - *Acceptance criteria:* Large-inbox pagination returns consistent slices with backward-compatible `counts`; failed external replies are never silently reported as delivered.
  - *Stop conditions:* Stop if any regression occurs in `ChannelPipelineService::executeJob` for existing channels.

- **Stage 5.2-E: Notifications, Audit Events & Viewer RBAC (`G7`, `G8`)**
  - *Scope:* Emit `audit_logs` on `conversation.*` lifecycle & assignment events; add recipient-scoped `audit_logs` branch + `NotificationPreferenceService` checks in `notifications/index.php`; remove `GET` `is_read` mutation from `messages/index.php`; allow `conversations.view` or hide notes appropriately in `notes/index.php`; enforce `Viewer` UI gating + explicit `mark_read` POST in `conversations.js`.
  - *Exact files likely affected:* `public/api/conversations/{status,assign,messages,notes}/index.php`, `public/api/conversations/{reply,delete}.php`, `public/api/notifications/index.php`, `public/dashboard/conversations/{index.html,js/conversations.js}`.
  - *Dependencies:* Owner Decision 5, Stage 5.2-A.
  - *Security checks:* Zero cross-tenant or cross-recipient notification leakage (`conversation.assigned` visible only to target user/allowed roles); `Viewer`/`Analyst` `GET` requests produce zero DB writes; backend still rejects `Viewer` `POST` with `403`.
  - *Test requirements:* `Viewer` session test verifying zero `403` console noise on page load, zero `is_read` DB mutation on `GET messages/`, and `403` on direct `POST`; assignment/reassignment notification filtering & read-state tests.
  - *Acceptance criteria:* Clean `Viewer` inbox UX without mutations; accurate `audit_logs` & `conversation_assigned` notifications.
  - *Stop conditions:* Stop if `Viewer` visibility of internal notes requires separate confirmation.

- **Stage 5.2-F: Widget Handover & Live Synchronization (`G9`)**
  - *Scope:* Handle SSE `type === "mode"` (`human`) in `widget.js`, background visibility-aware polling with backoff & `unreadCount` when minimized, persist `"agent"` role + `authorName` + `messageId` dedup in storage, optional `POST /api/widget/handover.php` + opt-in `widget_settings` button (Decision 4 Option B), and lightweight visibility-aware Inbox polling in `conversations.js`.
  - *Exact files likely affected:* `public/widget.js`, `public/api/widget/{messages.php, handover.php?}`, `app/Services/WidgetSettingsService.php`, `public/dashboard/conversations/js/conversations.js`.
  - *Dependencies:* Owner Decision 4, Stages 5.2-A, 5.2-D, 5.2-E.
  - *Security checks:* Enforce `api_key` + `WidgetSecurity::enforceCorsAndOrigin()` + `RateLimiter` + `deleted_at IS NULL` + `human_handover` entitlement (without exposing org billing internals to visitors); XSS-safe markdown/escaping of author/content.
  - *Test requirements:* Stream `mode: 'human'` handling, minimized unread-badge increment, refresh persistence of `"agent"` bubbles without duplicates, optional `/api/widget/handover.php` idempotency & rate-limit test, Inbox auto-refresh without losing composer text or drawer scroll.
  - *Acceptance criteria:* Seamless bidirectional visitor <-> agent live chat across refresh & minimize states without polling storms or `429` errors.
  - *Stop conditions:* Stop before browser QA if any widget XSS or CORS regression is detected.

- **Stage 5.2-G: Concurrency, Omnichannel & End-to-End Regression QA**
  - *Scope:* Integrated concurrency, omnichannel (Website/WhatsApp/Telegram/Instagram/Messenger/Email), RBAC, Phase 1–4 + Stage 5.1 regression suites, and Desktop/Mobile browser QA.
  - *Exact files likely affected:* New Stage 5.2 test files in `tests/` + `docs/PHASE_5_STAGE_5_2_*` report.
  - *Dependencies:* Stages 5.2-A through 5.2-F.
  - *Security checks:* Cross-tenant isolation, CSRF, RBAC, XSS, error sanitization, and DB baseline count preservation after ephemeral fixture cleanup.
  - *Test requirements:* Execute dedicated Stage 5.2 concurrency/E2E suite + all Phase 1–4 & Stage 5.1 regression suites + headless Chrome desktop/mobile UI verification.
  - *Acceptance criteria:* `100%` pass on Stage 5.2 suite, zero new regressions across Phase 1–5.1 suites, unchanged schema (`51` migrations) & customer data counts.
  - *Stop conditions:* Stop after final verification report and await explicit owner approval before starting Stage 5.3.

---

## 19. Complexity, Testing Strategy & Exclusions

- **Complexity Estimates:** `5.2-A` Medium; `5.2-B` Medium-High; `5.2-C` Medium; `5.2-D` High (SQL refactor + retry UX); `5.2-E` Medium; `5.2-F` Medium-High; `5.2-G` Medium.
- **Testing Strategy:** Deterministic multi-process/concurrent PHP tests (`proc_open` parallel HTTP/DB calls verifying `FOR UPDATE` locks on `rotateRoundRobin`, handover vs delete races, capacity overshoot prevention, `reply.php` transient mock retry -> `channel_worker.php --once` outbound delivery, Viewer 403/read-mutation guarantees, pagination stability across mid-scroll message bumps, and headless browser widget <-> inbox sync).
- **Explicit Exclusions:** No Stage 5.3 items (`support_tickets` <-> `conversations` linkage, `SLAService` scheduler cron/escalations, `automation.js` breach UI), no Stage 5.4 items (auto-translation, `preferred_language` detection, cross-lingual RAG, external translate APIs), no changes to `admin/`, `/admcp`, `.env`, or unrelated Phase 1–4 modules, and no schema migrations without separate explicit approval.

---

## 20. Final Recommendation

Approve **Stage 5.2 Planning Audit**, record owner selections for **Decisions 1–5** (Section 17), and authorize **Stage 5.2-A** first (followed sequentially through `5.2-G` with approval gates as required). Stopping here; awaiting owner review.
