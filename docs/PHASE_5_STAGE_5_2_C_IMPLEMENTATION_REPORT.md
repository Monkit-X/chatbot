# PHASE 5 — STAGE 5.2-C IMPLEMENTATION REPORT

**Project:** Monk IT X AI Chatbot SaaS  
**Workspace:** `D:\projects\ai-chatbot`  
**Stage:** Phase 5 — Stage 5.2-C: Availability, Capacity & Team Controls  
**Final Classification:** **PASS**  
**Authorization Boundary:** Stage 5.2-C ONLY (Stage 5.2-D and later stages NOT started)

---

## 1. Executive Summary and Final Classification

**Classification:** **PASS**

Implemented Stage 5.2-C across backend services, team availability APIs, conversation assignment/handover endpoints, and lightweight UI hooks using the existing schema (`organization_members.is_available`, `organization_members.max_active_chats`, `organization_members.languages`, `role_permissions`, `audit_logs`) with **zero database migrations or schema changes**:

- **Availability & RBAC Controls:** Agents and Managers can read/toggle their own `is_available`; only `team.manage` roles (`Owner`, `Admin`) can manage other team members' availability or `max_active_chats` (`1..500`); `Viewer`, `Developer`, and `Analyst` are denied (`403`); cross-tenant updates are rejected (`404`); `team.availability_updated` is written to `audit_logs`.
- **Concurrency-Safe Capacity Enforcement:** Automated assignment (`AutomationEngine::resolveAssignee()`, `assign_conversation`, `route_by_language`, `change_conversation_status` `'human'`, and `status/index.php` `auto_assign` handover) locks eligible `organization_members` rows in ascending `user_id` order (`ORDER BY u.id ASC FOR UPDATE`), counts strictly `status = 'human' AND deleted_at IS NULL`, skips unavailable/full agents (`active_human_chats >= max_active_chats`), and restricts automated assignees strictly to roles holding `conversations.manage`.
- **Manual Supervisor Override:** Supervisors (`Owner`, `Admin`, `Manager`, `hierarchy_rank >= 60`) can manually assign/handover conversations even when an agent is at capacity, receiving explicit `capacity_warning` + `warning` feedback and writing `conversation.capacity_override` to `audit_logs`. Non-supervisors (`Agent`, rank `40`) are blocked with `409 CAPACITY_EXCEEDED`.
- **Unassigned Human Queue Fallback:** When all eligible agents are unavailable or at capacity, automated handover keeps `status = 'human'` and `assigned_user_id = NULL` (never downgrading to `'open'` or assigning a full/unavailable agent), surfacing in both `Human` and `Unassigned` queues and allowing later assignment once capacity frees up.

---

## 2. Initial Git Status and Preservation Notes

At Stage 5.2-C start, the repository working tree held `86` entries (`57` unstaged `M` files including prior Phase 3/4/5.1, Stage 5.2-A, and Stage 5.2-B changes; `29` `??` untracked files; **zero staged files**). All pre-existing files, Stage 5.2-A semantics, Stage 5.2-B round-robin/bot-policy guarantees, `.env`, `.env.example`, `admin/`, and `/admcp` were preserved intact without destructive Git commands, commits, pushes, or deployments.

---

## 3. Files Inspected and Modified

### Files Inspected
- `public/api/team/availability.php`, `members.php`, `members/update-status.php`, `members/assign-bots.php`
- `app/Services/TeamService.php`, `AutomationEngine.php`, `SettingsService.php`, `app/Auth/SaaSAuth.php`
- `public/api/conversations/assign/index.php`, `status/index.php`, `assignees/index.php`, `reply.php`
- `public/dashboard/team/index.html`, `public/dashboard/team/js/team.js`
- `public/dashboard/conversations/index.html`, `public/dashboard/conversations/js/conversations.js`
- MySQL schemas/data: `organization_members`, `roles`, `role_permissions`, `permissions`, `conversations`

### Modified Files (10 files)

| File | Summary of Changes |
|---|---|
| `app/Services/TeamService.php` | Added `countActiveHumanChats()`, `userHasRolePermission()`, `getMemberCapacityState()`, `validateManualAssigneeCapacity()`, and `updateMemberAvailability()`; extended `getMembers()` with `is_available`, `max_active_chats`, and `active_human_chats`. |
| `public/api/team/availability.php` | Replaced coarse `team.view`/`team.manage` gates with role/ownership checks (`team.view` vs self-only `conversations.manage` on `GET`; self-only vs `team.manage` + capacity management on `POST`), input validation (`max_active_chats` `1..500`), audit logging, and safe error handling. |
| `app/Services/AutomationEngine.php` | Wrapped `resolveAssignee()` in transaction + `ORDER BY u.id ASC FOR UPDATE` locking on `organization_members`; enforced `is_available = 1`, `conversations.manage` role permission, and `filterMembersByCapacity()` (`status = 'human' AND deleted_at IS NULL`); added `handoverConversationSafely()` for `change_conversation_status` `'human'` with unassigned human queue fallback; enriched `getEligibleTeamMembers()`. |
| `public/api/conversations/assign/index.php` | Replaced inline member check with `TeamService::validateManualAssigneeCapacity()` under row lock (`FOR UPDATE`), allowing supervisor override (`>= 60`) with `capacity_warning` + `audit_logs`, rejecting non-supervisor bypass (`409 CAPACITY_EXCEEDED`). |
| `public/api/conversations/status/index.php` | Added `auto_assign` support on `handover`/`transfer_to_human` routing through `AutomationEngine::resolveAssignee()` with unassigned human queue fallback (`status='human'`, `assigned_user_id=NULL`, `unassigned_fallback: true`); added `TeamService::validateManualAssigneeCapacity()` on manual takeover/handover with supervisor warning + `409` non-supervisor guard. |
| `public/api/conversations/assignees/index.php` | Filtered strictly to active members holding `conversations.manage` (`om.member_status = 'active'`, `u.deleted_at IS NULL`) and exposed `is_available`, `max_active_chats`, and `active_human_chats`. |
| `public/dashboard/conversations/index.html` | Added compact `#btnSelfAvailabilityToggle` button beside `"Add Source"`. |
| `public/dashboard/conversations/js/conversations.js` | Initialized self-availability toggle via `/api/team/availability.php`; added capacity/availability labels to assignee dropdowns; surfaced toast warnings on `capacity_warning` / `unassigned_fallback`. |
| `public/dashboard/team/index.html` | Added `Handover Availability` (`#editAvailableSelect`) and `Max Active Human Chats` (`#editMaxChatsInput`) inputs to `#modalEditMember`. |
| `public/dashboard/team/js/team.js` | Rendered live availability & load `(active/max)` under member status; wired `#modalEditMember` to load and submit `is_available` & `max_active_chats` via `POST /api/team/availability.php`. |

### New Verification File (1 file)
- `tests/test_phase5_stage2c_availability_capacity.php` (`14/14 PASSED`)

---

## 4. Existing Availability and Capacity Architecture Discovered

- `organization_members` already contains `is_available tinyint(1) NOT NULL DEFAULT '1'`, `max_active_chats int NOT NULL DEFAULT '10'`, `languages json NULL`, `member_status enum('active','suspended','inactive')`, and `UNIQUE KEY uq_organization_user (organization_id, user_id)` (`480` existing rows all defaulted to `is_available = 1, max_active_chats = 10`).
- DB `role_permissions` inspection revealed:
  - `Owner (100)` & `Admin (80)`: hold `team.manage`, `team.view`, `conversations.manage`, `conversations.view`
  - `Manager (60)`: holds `team.view`, `conversations.manage`, `conversations.view` (NO `team.manage`)
  - `Agent (40)`: holds `conversations.manage`, `conversations.view` (NO `team.view`, NO `team.manage`)
  - `Developer (50)` / `Analyst (30)` / `Viewer (10)`: hold none of `team.manage` or `conversations.manage`
- Previously, `public/api/team/availability.php` blocked `Agent` from `GET` and blocked both `Agent` and `Manager` from toggling their own availability (`POST` required `team.manage`), lacked target-org verification and `max_active_chats` updates, leaked `$e->getMessage()`, and `AutomationEngine` neither checked `max_active_chats` nor excluded non-manage roles (`Viewer`) from automated assignment pools.

---

## 5. Availability Implementation Details

- `GET /api/team/availability.php`: `team.view` (`Owner`, `Admin`, `Manager`) receives all active org assignable members with live `is_available`, `max_active_chats`, `active_human_chats`, and `languages`; `conversations.manage` without `team.view` (`Agent`) receives strictly their own single-member record (`id === currentUserId`). Others receive `403`.
- `POST /api/team/availability.php` → `TeamService::updateMemberAvailability()`:
  - Acquires `FOR UPDATE` on `organization_members` joined with `users`.
  - Self-toggle allowed with `conversations.manage` or `team.manage`.
  - Changing another member (`user_id !== actorUserId`) or changing `max_active_chats` requires `team.manage` (`403` otherwise).
  - Cross-org/missing users return `404`; suspended/inactive/soft-deleted users return `403`.
  - Emits `team.availability_updated` to `audit_logs` within the same transaction.
- Dashboard UI: `#btnSelfAvailabilityToggle` on Conversations lets Agents/Managers/Admins/Owners toggle self-availability directly; Team page `#modalEditMember` exposes availability and `max_active_chats` to `team.manage` users.

---

## 6. Capacity Enforcement and Concurrency-Safety Explanation

1. **Exact Capacity Formula (`TeamService::countActiveHumanChats()` & `filterMembersByCapacity()`):**
   Counts `conversations c INNER JOIN bots b ON b.id = c.bot_id WHERE b.organization_id = ? AND c.assigned_user_id = ? AND c.status = 'human' AND c.deleted_at IS NULL`. `open`, `resolved`, and soft-deleted conversations never consume slots.
2. **Concurrency-Safe Serialization Without Schema Changes:**
   - All automated assignment paths (`AutomationEngine::resolveAssignee()`, `assignConversationSafely()`, `handoverConversationSafely()`, and `status/index.php` `auto_assign`) run inside a transaction and lock candidate `organization_members` rows in deterministic ascending ID order (`ORDER BY u.id ASC FOR UPDATE`) **before** reading active `status = 'human'` counts.
   - Lock acquisition follows a strict acyclic hierarchy (`conversations.id FOR UPDATE` → `organization_members ORDER BY user_id ASC FOR UPDATE` → `automation_state FOR UPDATE`), preventing AB-BA deadlocks and guaranteeing concurrent requests cannot observe stale capacity counts or exceed `max_active_chats` (`Check #9`: 4 concurrent workers on a `max=2` agent placed strictly `2` chats onto `agent2A` and `2` into Unassigned Human Queue).
3. **RBAC Eligibility Guard Discovery:**
   Added `conversations.manage` `role_permissions` check across `AutomationEngine::resolveAssignee()`, `getEligibleTeamMembers()`, and `public/api/conversations/assignees/index.php`, ensuring `Viewer`/`Analyst`/`Developer` users cannot be selected by round-robin or dropdowns.

---

## 7. Manual Override Behavior

Implemented in `TeamService::validateManualAssigneeCapacity()` and invoked under row lock by both `public/api/conversations/assign/index.php` and `public/api/conversations/status/index.php` (`handover`/`transfer_to_human`):
- Checks `getMemberCapacityState(..., lockMember: true, excludeConversationId)` so re-handover of an already-assigned `human` conversation to the same agent is idempotent.
- When `$capState['at_capacity']` is true:
  - **Supervisors (`hierarchy_rank >= 60`: `Owner`, `Admin`, `Manager`):** Assignment succeeds (`200`), logs `conversation.capacity_override` in `audit_logs`, and returns `'capacity_warning'` (`override_used`, `active_human_chats`, `max_active_chats`, `message`) + top-level `'warning'`, surfaced in `conversations.js` via warning toast.
  - **Non-Supervisors (`hierarchy_rank < 60`: `Agent`):** Rejected (`409 Conflict`, `code: 'CAPACITY_EXCEEDED'`), transaction rolled back cleanly.

---

## 8. Unassigned Human Queue Fallback

- Both `AutomationEngine::handoverConversationSafely()` (`change_conversation_status` `'human'` with `auto_assign` / mode config) and `status/index.php` (`action: 'handover'` with `auto_assign: true`) fall back to `status = 'human'`, `assigned_user_id = NULL`, `resolved_at = NULL`, `resolved_by = NULL` (`unassigned_fallback: true`) whenever all eligible agents are unavailable or at capacity.
- Verified that fallback chats remain in both `GET /api/conversations/?tab=human` and `tab=unassigned`, never revert to `'open'`, remain protected from `AutomationEngine::assign_conversation` (`Stage 5.2-B` guard), and can later be assigned once capacity frees up via supported flows (`status/index.php` `handover` or `assign/index.php`).

---

## 9. RBAC and Tenant-Isolation Verification

- Verified `SaaSAuth::hasPermission()` / `role_permissions` behavior across `Owner (100)`, `Admin (80)`, `Manager (60)`, `Agent (40)`, and `Viewer (10)`.
- Verified CSRF enforcement (`403` on missing token), cross-tenant rejection on `availability.php` (`404`, Org B untouched), `assign/index.php`, `status/index.php`, and `AutomationEngine`.

---

## 10. Stage 5.2-A and 5.2-B Compatibility Verification

- Accepted Stage 5.2-A lifecycle tests (`14/14 PASSED`) and Stage 5.2-B atomic round-robin / manual protection / Option B bot policy tests (`18/18 PASSED`) ran cleanly after all Stage 5.2-C edits with zero assertion modifications.

---

## 11. Exact Test Commands and Results

### Syntax Checks (`exit 0`)
- `node --check D:\projects\ai-chatbot\public\dashboard\conversations\js\conversations.js` → **PASS** (`JS_SYNTAX_OK`)
- `node --check D:\projects\ai-chatbot\public\dashboard\team\js\team.js` → **PASS** (`JS_SYNTAX_OK`)
- `php -l` on all 6 modified PHP files + `tests/test_phase5_stage2c_availability_capacity.php` → **PASS** (`No syntax errors detected`)

### Stage 5.2-C Targeted Suite
Command: `docker exec -e TEST_BASE_URL=http://nginx:8080 ai-chatbot-php-1 php -d display_errors=1 tests/test_phase5_stage2c_availability_capacity.php`  
Result: **14/14 PASSED, 0 FAILED** (`exit 0`):
1. `[PASS]` Agent read/toggle own availability (`200`), self-only GET, capacity edit blocked (`403`)
2. `[PASS]` Manager toggle own availability (`200`), other member & capacity edits blocked (`403`)
3. `[PASS]` Admin and Owner manage other members' availability & `max_active_chats` with `audit_logs`
4. `[PASS]` Cross-member (`Agent -> Agent`), `Viewer` GET/POST, and missing CSRF rejected (`403`)
5. `[PASS]` Cross-tenant update rejected (`404`) with Tenant B data unchanged
6. `[PASS]` Capacity counts strictly `status = 'human' AND deleted_at IS NULL` (excludes `open`, `resolved`, soft-deleted)
7. `[PASS]` Automated assignment skips unavailable agents (`specific_user`, `language_match` fallback, `round_robin`)
8. `[PASS]` Automated assignment skips full agents (`2/2`) and routes to available under-capacity agent
9. `[PASS]` Concurrent 4-worker capacity race (`proc_open`) assigns strictly `2` to `agent2A` (`max=2`) and places `2` in Unassigned Human Queue
10. `[PASS]` Agent blocked at capacity (`409 CAPACITY_EXCEEDED`); Supervisor (`Manager` & `Owner`) overrides succeed (`200`) with `capacity_warning` + `audit_logs`
11. `[PASS]` Unassigned human queue fallback preserves `status='human'`, `assigned_user_id=NULL` in `Human` & `Unassigned` tabs
12. `[PASS]` Later assignment succeeds when capacity frees up while preserving Stage 5.2-B human-mode guard
13. `[PASS]` Stage 5.2-B Bot Assignment Option B + availability + capacity work together seamlessly
14. `[PASS]` `/api/conversations/assignees/` exposes `is_available`, `max_active_chats`, and `active_human_chats`

---

## 12. Regression Suite Results

Executed inside `ai-chatbot-php-1` (`TEST_BASE_URL=http://nginx:8080`, 35s cooldown pause before final suite to avoid `/api/auth/login.php` 60s IP rate limit across sequential runs):

| Suite | Result | Exit Code |
|---|---|---:|
| `tests/test_phase5_stage2b_assignment.php` | **18/18 PASSED** | `0` |
| `tests/test_phase5_stage2a_lifecycle.php` | **14/14 PASSED** | `0` |
| `tests/test_phase5_stage1_remediation.php` | **25/25 PASSED** | `0` |
| `tests/test_phase2_lead_capture_forms.php` | **15/15 PASSED** | `0` |
| `tests/test_phase3_security_hardening.php` | **12/12 PASSED** | `0` |
| `tests/test_stage3_1_2_telegram_webhook.php` | **8/8 PASSED** | `0` |
| `tests/test_phase4_stage5_health_monitoring.php` | **21/21 PASSED** | `0` |
| `tests/test_phase1_whatsapp_security.php` | **24/24 PASSED** | `0` |

---

## 13. Database / Schema Changes

- **Zero migrations, zero new tables, zero column/index changes** (`schema_migrations = 51`).
- Post-test DB verification confirms exact fixture cleanup (`automation_state=41`, `organization_member_bot_assignments=0`, `organizations=635`, `users=670`, `bots=439`, `conversations=94`, `messages=930`, `conversation_notes=18`, `organization_members=480` with `min_cap=10, max_cap=10, unavail=0`; `audit_logs` +8 `auth.login` rows from test session logins only).

---

## 14. Known Limitations and Blockers

1. **Automated Handover Serialization Scope:** Under `AutomationEngine` + `status/index.php` (`auto_assign`), concurrent capacity checks acquire `organization_members FOR UPDATE` locks, making automated routing linearizable. However, if a human supervisor manually assigns a full agent concurrently via `assign/index.php`, `validateManualAssigneeCapacity()` intentionally permits Supervisor override and increments load beyond `max_active_chats` (logged in `audit_logs`).
2. **Scoped Stage Boundary Items Deferred:** Server-side inbox pagination & outbound delivery retries (`Stage 5.2-D`), Viewer UI/notifications/audit polish (`Stage 5.2-E`), and widget live sync (`Stage 5.2-F`) were not touched.
3. **Pre-existing Unrelated Rate-Limiter Defect:** Redis key `monkitx:rl:def4d18cde56a90209c6f342d23e7f59c65cfa77` (`presence:172.18.0.1`) remains at `val=120, ttl=-1` (`HTTP 429` on `/api/widget/presence.php`, outside Stage 5.2-C).

---

## 15. Tests Not Run and Reasons

| Suite | Status | Reason |
|---|---|---|
| `tests/test_stage1_runtime_acceptance.php` | **NOT RUN** | Spawns/kills `scripts/channel_worker.php` daemons and alters Redis host/port, interfering with running `ai-chatbot-channel-worker-1`. |
| `tests/test_phase4_worker_scheduler_reliability.php` | **NOT RUN** | Mutates shared live worker heartbeat keys owned by `ai-chatbot-channel-worker-1`. |
| `tests/test_phase4_scheduler_recovery.php` | **NOT RUN** | Mutates `system_settings` scheduler keys and runs `scheduled_deletion_purge` creating persistent `audit_logs` entries. |
| `tests/test_stage1_multichannel_foundation.php` | **NOT RUN** | Overwrites/clears active worker daemon heartbeat (`writeWorkerHeartbeat` / `clearWorkerHeartbeat`). |
| `tests/test_phase5_conversation_operations.js` | **NOT RUN** | Blocked at Section 1.4 (`POST /api/widget/presence.php` `HTTP 429`) by unrelated persistent Redis rate-limit key. |

---

## 16. Final Git Status

- **Staged changes:** None (`git diff --cached --stat` empty).
- **Stage 5.2-C modified tracked files (`10` files, `6` overlapping with prior Stage 5.1/5.2 work + `4` newly modified; total working tree: `61 M`, `31 ??`, `0` staged):**
  - `M app/Services/AutomationEngine.php`
  - `M app/Services/TeamService.php`
  - `M public/api/conversations/assign/index.php`
  - `M public/api/conversations/assignees/index.php`
  - `M public/api/conversations/status/index.php`
  - `M public/api/team/availability.php`
  - `M public/dashboard/conversations/index.html`
  - `M public/dashboard/conversations/js/conversations.js`
  - `M public/dashboard/team/index.html`
  - `M public/dashboard/team/js/team.js`
- **Stage 5.2-C new untracked files:**
  - `?? tests/test_phase5_stage2c_availability_capacity.php`
  - `?? docs/PHASE_5_STAGE_5_2_C_IMPLEMENTATION_REPORT.md`
- Stage 5.2-D has **not** been started. Stopping cleanly for owner review and approval.
