# PHASE 5 — STAGE 5.2-E IMPLEMENTATION REPORT

**Project:** Monk IT X AI Chatbot SaaS  
**Workspace:** `D:\projects\ai-chatbot`  
**Stage:** Phase 5 — Stage 5.2-E: Notifications, Audit Enhancements & Viewer RBAC  
**Authorization Boundary:** Stage 5.2-E ONLY (Stage 5.2-F and later stages NOT started)

---

## 1. Executive Summary and Final Classification

**Final Classification:** **PASS WITH DOCUMENTED LIMITATIONS**

Implemented **Phase 5 — Stage 5.2-E (Notifications, Audit Enhancements & Viewer RBAC)** cleanly inside existing infrastructure (`audit_logs`, `user_notification_reads`, `NotificationService`, `CustomerActivityLogService`, `SettingsService::logAudit()`, `SaaSAuth`, and topbar/conversations UI) with **zero database migrations or schema modifications**:

- **Stage 5.2-E Notification & Audit Targeted Suite:** **15/15 PASSED** (`tests/test_phase5_stage2e_notifications_audit_rbac.php`).
- **Accepted Stage 5.2-A/B/C & Stage 5.1 & Phase 1–4 Regressions:** **PASSED** across every executed suite (`14/14` 5.2-A, `18/18` 5.2-B, `14/14` 5.2-C, `25/25` 5.1, `24/24` Phase 1, `15/15` Phase 2, `12/12` Phase 3, `8/8` Stage 3.1.2, `32/32` Stage 3.1.1, `21/21` Phase 4 Stage 5; plus `30 PASS / 1 BLOCKED` Stage 3.1 Messenger & `29 PASS / 1 BLOCKED` Stage 2 Instagram on missing live Meta Client ID).
- **Documented Limitation in Un-Restarted Worker Regression:** `tests/test_phase5_stage2d_pagination_outbound.php` passed `16/17`, with Check #15 (`--once --job-id` isolated WhatsApp mock worker) racing against the untouched 26-hour-old persistent `ai-chatbot-channel-worker-1` PHP daemon (which holds pre-5.2-D `WhatsAppAdapter` in memory because stopping/restarting live workers is disallowed). Persistent-worker/Redis-destructive suites (`test_stage1_runtime_acceptance.php`, `test_phase4_worker_scheduler_reliability.php`, `test_phase4_scheduler_recovery.php`, `test_stage1_multichannel_foundation.php`, `test_phase5_conversation_operations.js`) were intentionally not run, and live Chrome visual QA was not separately executed.

---

## 2. Initial Git Status and Preservation Notes

- **Baseline at Stage 5.2-E start:** `git status --short` held `101` modified/untracked entries (`0` staged) including prior accepted Phase 1–4, Stage 5.1, and Stage 5.2-A/B/C/D changes.
- **Post-Stage 5.2-E:** `107` entries (strictly Stage 5.2-E modified files plus `app/Services/NotificationService.php`, `tests/test_phase5_stage2e_notifications_audit_rbac.php`, and `docs/PHASE_5_STAGE_5_2_E_IMPLEMENTATION_REPORT.md`).
- **Preservation guarantees:** Zero destructive Git commands, zero commits/pushes/deployments, zero `.env`/`.env.example` changes, zero schema migrations, zero changes to `admin/` or `/admcp`, and the live `ai-chatbot-channel-worker-1` daemon and Redis state were untouched.

---

## 3. Existing Notification Architecture Discovered

Pre-implementation inspection established that:
1. No dedicated `notifications` table exists; notifications are dynamically aggregated via `UNION ALL` in `public/api/notifications/index.php` across 8 tenant-scoped categories (`leads`, `conversations`, `bots`, `documents`, `billing_invoices`, `audit_logs` `billing.%`, `audit_logs` `team.%`/`security.%`/`profile.%`/`organization_settings.%`, `account_deletion_requests`).
2. Per-user read state lives in `user_notification_reads (user_id, organization_id, last_read_at, read_ids JSON)`. Previously, creating a `user_notification_reads` row on first `mark_read` erroneously initialized `last_read_at = CURRENT_TIMESTAMP`, marking older unread notifications read, and `unread_count` subtracted `count($readIds)` blindly instead of counting per-item unread state; individual `mark_unread` was also missing.
3. Topbar notification UI lives in `public/dashboard/components/topbar.html`, `public/dashboard/components/sidebar.js` (`initNotifications()`), and `public/dashboard/css/dashboard.css` (`.notif-item`, `.notif-unread-dot`, etc.). Previously `sidebar.js` fetched only `unread_only=1`, had no `AbortController`/sequence guard against stale responses, and hid read items immediately on click.
4. Personal conversation assignment notifications and unassigned human handover notifications were not yet emitted or surfaced.

---

## 4. Notification Implementation Details

Created `app/Services/NotificationService.php` extending `audit_logs` and `user_notification_reads` without adding new tables or columns:

- Reuses `audit_logs` (`idx_audit_org_action_created`) for `conversation.assigned` and `conversation.unassigned_human_queue` events and pairs them with live tenant, membership, permission, and Bot Assignment Option B filtering in `NotificationService::listForUser()`.
- Uses `type = 'conversation'` plus `'category'` (`'conversation_assigned'`, `'conversation_unassigned_handover'`) and `'conversation_id'` so existing notification payload contracts (`test_notifications_redesign.js`) stay 100% compatible.
- Resolves caller permissions from `organization_members` + `role_permissions` + `permissions` directly in DB rather than relying on `$_SESSION`, guaranteeing both HTTP and CLI/worker correctness as well as live permission reflection if a user's role changes.
- Enforces RBAC category gating across notification branches (`leads.view`, `conversations.view`, `agents.view`, `knowledge.view`, `billing.view`, `activity.view`/`team.view`/`settings.view`, `privacy.manage`).

---

## 5. Assignment Notification Behavior

Implemented via `NotificationService::notifyConversationAssigned()` and wired into:
- `public/api/conversations/assign/index.php` (`manual_assign`, post-commit)
- `public/api/conversations/status/index.php` (`manual_handover` / `manual_handover_auto_assign`, post-commit)
- `app/Services/AutomationEngine.php` (`assignConversationSafely` & `handoverConversationSafely`, post-commit)

Guarantees:
- Emits a personal notification visible **only** when `assigned_user_id = $userId` in `$organizationId`, linking directly to `/dashboard/conversations/?conversation_id={id}`.
- Rejects inactive/suspended recipients, users lacking `conversations.manage`, and members blocked by Bot Assignment Option B.
- Prevents duplicate notifications on repeated assignment to the same agent via both transition checks (`$previousAssignee !== $assignedUserId`) and checking the latest `conversation.assigned` / reset event in `audit_logs`.
- Read/unread conversation toggles (`mark_read`, `mark_unread`), unrelated conversation updates, and outbound queue retries do not trigger assignment notifications.

---

## 6. Unassigned Human Handover Notification Behavior

Implemented via `NotificationService::notifyUnassignedHumanHandover()` and wired into:
- `public/api/conversations/status/index.php` (when `auto_assign` falls back to `$unassignedFallback = true`)
- `app/Services/AutomationEngine.php` (`handoverConversationSafely` when `$unassignedFallback = true`)

Guarantees:
- Conversation remains in `status = 'human'` and `assigned_user_id = NULL`.
- Resolves recipients strictly to active org members (`member_status = 'active'`, `users.status = 'active'`, `deleted_at IS NULL`, `is_available = 1`) holding `conversations.manage` and bot access (`TeamService::canMemberAccessBot()`), and stores `recipient_user_ids` in `audit_logs.metadata`.
- Excludes unavailable (`is_available = 0`), inactive, suspended, Viewer, cross-org, and Bot-Option-B-restricted users both at creation and dynamically at read time.
- Prevents duplicates if the conversation was already `status = 'human'` with `assigned_user_id IS NULL` or already has an open `conversation.unassigned_human_queue` event.
- Return-to-AI (`conversation.return_to_ai`) remains **audit-only** and creates zero notifications.

---

## 7. Read/Unread API Behavior

Updated `public/api/notifications/index.php` & `NotificationService::updateReadState()`:
- `GET /api/notifications/?limit=&offset=&unread_only=`: returns user-scoped & org-scoped notifications with accurate `unread`, `unread_count`, `total_count`, and `has_more`.
- `POST /api/notifications/` (CSRF-protected, auth + subscription + `dashboard.view` gated):
  - `action: "mark_read"` + `id`: validates target notification visibility for `($organizationId, $userId)` (rejecting cross-tenant/private/nonexistent IDs with `404`), records `<id>` in `read_ids`, keeps `last_read_at` unchanged (`NULL` on initial creation), and returns fresh `unread_count`.
  - `action: "mark_unread"` + `id`: validates target notification visibility (`404` on invalid/foreign ID), removes `<id>` from `read_ids`, records `!<id>` override token inside `read_ids` JSON when `created_at <= last_read_at`, and returns fresh `unread_count`.
  - `action: "mark_all_read"`: updates `last_read_at = UTC_TIMESTAMP()` and resets `read_ids = '[]'`, returning `unread_count = 0`.
- Changing notification read state never touches `conversations.is_read`, `conversations.updated_at`, `conversations.status`, or `conversations.assigned_user_id`.

---

## 8. Frontend Notification UI Changes

Updated `public/dashboard/components/sidebar.js` and `public/dashboard/css/dashboard.css`:
- Integrated directly with existing `#notifBellBtn`, `#notifDropdown`, `#notifCountBadge`, `#notifBadgeDot`, `#markAllNotifsRead`, `#notifList`, and `#btnNotifViewMore`.
- Added `AbortController` (`notifAbortController`) and monotonic request sequence checks (`notifFetchSeq`, `notifPollSeq`) so stale or out-of-order responses are discarded.
- Fetches `/api/notifications/?limit=...&offset=...` to display both unread and read items with visual distinction (`.notif-item.unread` + unread dot vs `.notif-item.read`), adds per-row `.notif-toggle-read-btn` (`Mark read` / `Unread`), preserves `"View more"` deduplicated inline pagination and `"Mark all as read"`, opens `link` (including `/dashboard/conversations/?conversation_id=...`) on click, and retains existing audio alert (`playNotificationSound`) and empty/error states.

---

## 9. Audit Infrastructure Findings

- Audit events persist in `audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, user_agent, created_at)` via `SettingsService::logAudit()` and `TeamService::logAudit()`.
- `CustomerActivityLogService::listLogs()` enforces `a.organization_id = :org_id`, filters out `admin%` and `system_%` events, and applies `sanitizeMetadata()` (`Logger::redact()` plus sensitive key stripping).
- Previously, `conversation.*` lifecycle events (`conversation.assigned`, `conversation.unassigned`, `conversation.handover`, `conversation.unassigned_human_queue`, `conversation.return_to_ai`, `conversation.resolved`, `conversation.reopened`, `conversation.deleted`) were missing from API endpoints/automation and `'conversations'` was missing from `CustomerActivityLogService::CATEGORY_PREFIXES`.

---

## 10. Audit Event Coverage and Changes

| Lifecycle Event | Event Name (`audit_logs.action`) | Source Locations | Notes |
|---|---|---|---|
| Manual & Automated Assignment | `conversation.assigned` | `assign/index.php`, `status/index.php` (`handover`), `AutomationEngine` (`assignConversationSafely`, `handoverConversationSafely`) | Meaningful-change & dedup guarded; backs personal assignment notification. |
| Manual Unassignment | `conversation.unassigned` | `assign/index.php` | Recorded when `assigned_user_id` is cleared back to `NULL`. |
| Supervisor Capacity Override | `conversation.capacity_override` | `TeamService::validateManualAssigneeCapacity()` | Existing atomic audit event preserved without duplication. |
| Human Handover | `conversation.handover` | `status/index.php`, `reply.php`, `AutomationEngine::handoverConversationSafely()` | Emitted post-commit when transitioning to `status = 'human'`. |
| Unassigned Human Fallback | `conversation.unassigned_human_queue` | `status/index.php`, `AutomationEngine::handoverConversationSafely()` | Dedup guarded; backs eligible-member alert. |
| Return-to-AI | `conversation.return_to_ai` | `status/index.php` | Strictly **audit-only** (no notification emitted). |
| Resolve / Reopen / Delete | `conversation.resolved`, `conversation.reopened`, `conversation.deleted` | `status/index.php`, `delete.php` | Emitted post-commit. |
| Availability & Capacity Updates | `team.availability_updated` | `TeamService::updateMemberAvailability()` | Existing event name preserved cleanly without duplicates. |
| Conversation Audit Filtering | `category = 'conversations'` | `CustomerActivityLogService::CATEGORY_PREFIXES` | Added `'conversations' => ['conversation.']`. |

---

## 11. Audit Visibility and RBAC

- `public/api/settings/activity/index.php` enforces `SaaSAuth::requirePermission('activity.view')` and `CustomerActivityLogService::listLogs($pdo, $orgId, ...)`.
- `public/api/settings/security/events.php` enforces `activity.view` for `?scope=organization` (`403` otherwise).
- Actual DB grant alignment preserved **without modifying `role_permissions`**:
  - `Owner` (rank 100), `Admin` (rank 80), `Manager` (rank 60), `Developer` (rank 50), `Analyst` (rank 30): hold `activity.view` -> `200` scoped to their own organization (`admin%`/`system_%` excluded, metadata redacted).
  - `Agent` (rank 40), `Viewer` (rank 10): lack `activity.view` -> `403 Permission denied`.

---

## 12. Viewer Permission Matrix Based on Actual Role Permissions

DB-verified `Viewer` role (`id = 5`, `hierarchy_rank = 10`) holds **only** these 10 permissions:
`agents.view`, `analytics.export`, `analytics.view`, `automation.view`, `channels.view`, `conversations.view`, `dashboard.view`, `integrations.view`, `knowledge.view`, `leads.view`.

| Resource / Action | Endpoint / Surface | Viewer Expected & Verified Behavior |
|---|---|---|
| Read conversations list & messages | `GET /api/conversations/`, `GET /api/conversations/messages/`, `GET /api/conversations/translations.php` | **200 Allow** (`messages/index.php` fixed so Viewer `GET` does NOT mark `conversations.is_read = 1`) |
| Read agents, leads, knowledge, automation, analytics, channels | `GET /api/agents/`, `/api/leads/`, `/api/knowledge/?bot_id=`, `/api/automation/overview.php`, `/api/analytics/overview.php`, `/api/channels/config.php` | **200 Allow** (org-scoped) |
| Personal notification read/mark-read | `GET/POST /api/notifications/` (`dashboard.view`) | **200 Allow** for permitted non-private org events; **never** sees `conversation_assigned` or `conversation_unassigned_handover` |
| Read team, assignees, internal notes, activity, org settings, billing, org security | `GET /api/team/members.php`, `team/roles.php`, `team/availability.php`, `conversations/assignees/`, `conversations/notes/`, `settings/activity/index.php`, `settings/organization.php`, `billing/overview.php`, `settings/security/events.php?scope=organization` | **403 Denied** (server-side) |
| Reply, assign, status change, delete, add note, availability/capacity edit, invite, assign bots, org update | `POST /api/conversations/reply.php`, `assign/`, `status/`, `delete.php`, `notes/`, `POST /api/team/availability.php`, `invite.php`, `members/assign-bots.php`, `settings/organization/update.php` | **403 Denied** (server-side) + write UI hidden in `conversations.js` via `canManageConversationsFlag` |

---

## 13. Tenant Isolation and Security Verification

- Cross-tenant notification IDOR (`mark_read` / `mark_unread` on another user's private `'assign-*'` notification or another organization's notification ID) rejected with HTTP `404`.
- Cross-tenant conversation reads by Viewer rejected with HTTP `404`.
- Cross-tenant audit queries return zero rows from other organizations (`b.organization_id` / `a.organization_id` strict scoping).
- Auth (`401`), CSRF (`403` on missing/invalid token), active membership, and `CustomerActivityLogService::sanitizeMetadata()` redaction verified.

---

## 14. Files Inspected, Modified and Created

### Created Files (3)
- `app/Services/NotificationService.php`
- `tests/test_phase5_stage2e_notifications_audit_rbac.php`
- `docs/PHASE_5_STAGE_5_2_E_IMPLEMENTATION_REPORT.md`

### Modified Application Files (11)
- `app/Services/CustomerActivityLogService.php` (`'conversations' => ['conversation.']` category prefix)
- `app/Services/AutomationEngine.php` (assignment/handover audit + personal/unassigned notification dispatch)
- `public/api/notifications/index.php` (delegates to `NotificationService` with `mark_read`, `mark_unread`, `mark_all_read`, CSRF, accurate counts)
- `public/api/conversations/assign/index.php` (`conversation.assigned` / `conversation.unassigned` post-commit wiring)
- `public/api/conversations/status/index.php` (`conversation.handover`, `conversation.unassigned_human_queue`, audit-only `conversation.return_to_ai`, `conversation.resolved`, `conversation.reopened`, assignment notifications)
- `public/api/conversations/reply.php` (`conversation.handover` audit on reply takeover)
- `public/api/conversations/delete.php` (`conversation.deleted` audit post-commit)
- `public/api/conversations/messages/index.php` (restricted auto-`is_read = 1` on `GET` strictly to `conversations.manage`)
- `public/dashboard/components/sidebar.js` (`AbortController`, `notifFetchSeq`/`notifPollSeq`, read/unread distinction, `mark_unread` toggle button, click navigation)
- `public/dashboard/css/dashboard.css` (`.notif-item.read`, `.notif-item-actions`, `.notif-toggle-read-btn`)
- `public/dashboard/conversations/js/conversations.js` (`canManageConversationsFlag` Viewer UI alignment hiding reply/notes/translate/status/assign actions)

---

## 15. Exact Test Commands and Results

- **Syntax Checks:** `php -l` passed (`0` errors) across all 9 touched PHP files; `node --check` passed on `public/dashboard/components/sidebar.js` and `public/dashboard/conversations/js/conversations.js`.
- **Stage 5.2-E Suite (`docker exec -e TEST_BASE_URL=http://nginx:8080 ai-chatbot-php-1 php tests/test_phase5_stage2e_notifications_audit_rbac.php`):** **15/15 PASSED** (`0` failed).

---

## 16. Regression Results

| Suite | Command / Outcome | Passed | Failed | Blocked | Notes |
|---|---|---:|---:|---:|---|
| `test_phase5_stage2e_notifications_audit_rbac.php` | `php tests/test_phase5_stage2e_notifications_audit_rbac.php` | 15 | 0 | 0 | All notification, audit, and Viewer RBAC checks pass. |
| `test_phase5_stage2d_pagination_outbound.php` | `php tests/test_phase5_stage2d_pagination_outbound.php` | 16 | 1 | 0 | Check #15 (`--once --job-id` WA mock `external_message_id`) raced against pre-existing un-restarted `channel-worker-1` PHP daemon holding pre-5.2-D `WhatsAppAdapter` in memory. |
| `test_phase5_stage2c_availability_capacity.php` | `php tests/test_phase5_stage2c_availability_capacity.php` | 14 | 0 | 0 | Clean pass. |
| `test_phase5_stage2b_assignment.php` | `php tests/test_phase5_stage2b_assignment.php` | 18 | 0 | 0 | Clean pass. |
| `test_phase5_stage2a_lifecycle.php` | `php tests/test_phase5_stage2a_lifecycle.php` | 14 | 0 | 0 | Clean pass. |
| `test_phase5_stage1_remediation.php` | `php tests/test_phase5_stage1_remediation.php` | 25 | 0 | 0 | Clean pass. |
| `test_phase1_whatsapp_security.php` | `php tests/test_phase1_whatsapp_security.php` | 24 | 0 | 0 | Clean pass. |
| `test_phase2_lead_capture_forms.php` | `php tests/test_phase2_lead_capture_forms.php` | 15 | 0 | 0 | Clean pass. |
| `test_phase3_security_hardening.php` | `php tests/test_phase3_security_hardening.php` | 12 | 0 | 0 | Clean pass. |
| `test_stage3_1_2_telegram_webhook.php` | `php tests/test_stage3_1_2_telegram_webhook.php` | 8 | 0 | 0 | Clean pass. |
| `test_stage3_1_1_remediation.php` | `php tests/test_stage3_1_1_remediation.php` | 32 | 0 | 0 | Clean pass. |
| `test_stage3_1_facebook_messenger.php` | `php tests/test_stage3_1_facebook_messenger.php` | 30 | 0 | 1 | Check #2 blocked on live Meta Client ID; 30/30 local/mock pass. |
| `test_stage2_instagram_direct.php` | `php tests/test_stage2_instagram_direct.php` | 29 | 0 | 1 | Check #2 blocked on live Meta Client ID; 29/29 local/mock pass. |
| `test_phase4_stage5_health_monitoring.php` | Standalone run passed `21/21` (`task-38240`); earlier parallel run had 1 transient #10 tick flake (`20/21`) alongside `task-38232`. | 21 | 0 | 0 | Verified `21/21` standalone. |

---

## 17. Database/Schema Changes

**None.** Zero migrations, tables, columns, or indexes were added or altered (`schema_migrations = 51`, unchanged). Post-test counts: `conversations = 94`, `messages = 930`, `channel_jobs = 36`, `audit_logs = 3436`, `user_notification_reads = 5` (all Stage 5.2-E test orgs, conversations, notifications, and users cleaned up cleanly).

---

## 18. Worker/Redis Safety Verification

- All 7 Docker containers (`ai-chatbot-channel-worker-1`, `ai-chatbot-php-1`, `ai-chatbot-redis-1`, `ai-chatbot-mysql-1`, `ai-chatbot-nginx-1`, `ai-chatbot-qdrant-1`, `ai-chatbot-ollama-1`) remained continuously `Up 26 hours` (`channel-worker-1`, `redis-1`, and `mysql-1` `healthy`).
- Live daemon heartbeat intact: `worker_alive = 1`, `hb_worker = chan_worker_9a496d1b0019_1`, `hb_mode = redis+mysql`. Shared Redis keys were never cleared or flushed.

---

## 19. Known Limitations and Unresolved Risks

1. **Pre-existing un-restarted worker daemon memory (`test_phase5_stage2d` Check #15):** Because restarting `ai-chatbot-channel-worker-1` is prohibited during these stages, the running PHP CLI daemon holds pre-5.2-D `WhatsAppAdapter` in memory until next planned container restart, causing non-delayed `delay=0` WhatsApp mock jobs picked up by the daemon instead of `--once --job-id` to omit `external_message_id`.
2. **Polling-based notification refresh (`sidebar.js`):** Uses the existing 10-second `setInterval` + window `focus` refresh pattern (no new SSE/WebSocket push server added per scope boundaries).
3. **Notification candidate scan window (`LIMIT 300`):** `NotificationService::listForUser()` evaluates read/unread state across the latest `300` permitted union items per organization (`read_ids` retains up to `150` read tokens and `50` unread override tokens).
4. **Live browser DOM rendering QA & Live Meta OAuth:** Live headless browser visual verification of Stage 5.2-E dropdown interactions and live Meta Graph OAuth remain unexecuted in this stage.

---

## 20. Tests Not Run and Exact Reasons

- `tests/test_stage1_runtime_acceptance.php`, `tests/test_phase4_worker_scheduler_reliability.php`, `tests/test_phase4_scheduler_recovery.php`, `tests/test_stage1_multichannel_foundation.php`, and `tests/test_phase5_conversation_operations.js`: **NOT RUN** to avoid stopping/restarting `ai-chatbot-channel-worker-1`, clearing Redis keys/circuit state, mutating shared scheduler state, or modifying legacy JS suites.

---

## 21. Final Git Status and Diff Summary

- Total `git status --short` entries: `107` (`0` staged).
- Stage 5.2-E touched 11 modified files + 3 new files (`app/Services/NotificationService.php`, `tests/test_phase5_stage2e_notifications_audit_rbac.php`, `docs/PHASE_5_STAGE_5_2_E_IMPLEMENTATION_REPORT.md`) strictly scoped to notifications, audit logging, and Viewer RBAC.

---

## 22. Final Classification

**PASS WITH DOCUMENTED LIMITATIONS**

Stage 5.2-E is complete and verified (`15/15` Stage 5.2-E checks passed). Stopping here per Stage 5.2-E boundary; awaiting explicit owner approval before starting Stage 5.2-F.
