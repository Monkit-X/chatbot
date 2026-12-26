# PHASE 5 — STAGE 5.2-B IMPLEMENTATION REPORT

**Project:** Monk IT X AI Chatbot SaaS  
**Workspace:** `D:\projects\ai-chatbot`  
**Stage:** Phase 5 — Stage 5.2-B: Atomic Round-Robin Assignment & Bot Assignment Policy  
**Status:** Complete — Ready for Review & Acceptance  
**Authorization Boundary:** Stage 5.2-B ONLY (Stage 5.2-C and later stages NOT started)

---

## 1. Initial Git Status and Preservation Findings

Before Stage 5.2-B edits, the working tree matched the end of the Stage 5.2-A Final Acceptance Audit (`83` entries total: `56` unstaged `M` files including the `6` Stage 5.2-A files and `50` prior Phase 3/4/5.1 files, plus `27` `??` untracked files, and **zero staged files**).

- All Stage 5.2-A changes (`assign/index.php`, `delete.php`, `index.php`, `reply.php`, `status/index.php`, `conversations.js`) and all pre-existing files were preserved intact.
- Zero destructive Git commands, commits, pushes, or deployments were executed.
- `.env`, `.env.example`, credentials, `admin/`, and `/admcp` were not touched.

Initial MySQL baseline before Stage 5.2-B edits: `automation_state = 41`, `organization_member_bot_assignments = 0`, `organizations = 635`, `users = 670`, `bots = 439`, `conversations = 94`, `messages = 930`, `conversation_notes = 18`, `audit_logs = 3368`, `schema_migrations = 51`.

---

## 2. Files Inspected

- `docs/PHASE_5_STAGE_5_2_READ_ONLY_PLANNING_AUDIT.md`
- `app/Services/AutomationEngine.php` (`L1–35`, `L585–830`, `L920–1321`)
- `app/Services/TeamService.php` (`L1–35`, `L940–1101`)
- `app/Database/Database.php` (`L1–140`)
- `public/api/conversations/assign/index.php`, `status/index.php`, `reply.php`, `index.php`, `assignees/index.php`
- `public/api/team/members/assign-bots.php`
- `public/api/chat-stream.php` (`L315–420`), `app/Services/LeadQualificationService.php` (`L140–213`)
- `tests/test_phase5_stage1_remediation.php` (`L60–305`)
- `SHOW CREATE TABLE automation_state`, `organization_member_bot_assignments`, `conversations`, `organization_members`

---

## 3. Files Modified

### Modified Application Files (2 files; `+442 insertions / -95 deletions`)

| File | Purpose of Modification |
|---|---|
| `app/Services/TeamService.php` (`+52/-0`) | Added `TeamService::canMemberAccessBot(PDO $pdo, int $organizationId, int $userId, int $botId): bool` enforcing Decision 2 Option B bot-assignment policy strictly atop active org membership, active non-deleted user status, and same-org non-deleted bot validation. |
| `app/Services/AutomationEngine.php` (`+390/-95`) | Implemented atomic transaction + row-level `FOR UPDATE` round-robin rotation in `rotateRoundRobin()` with deadlock-free autocommit `INSERT IGNORE` initialization; unified `assign_conversation` and `route_by_language` under transactional `assignConversationSafely()` with pre-rotation protection checks and SQL-level `status = "open" AND assigned_user_id IS NULL` guards; enforced Option B bot-assignment policy and `om.member_status = "active" AND u.deleted_at IS NULL` across all `resolveAssignee()` modes (`specific_user`, `language_match`, `fallback_user_id`, `round_robin`). |

### New Verification File (1 file)

| File | Purpose |
|---|---|
| `tests/test_phase5_stage2b_assignment.php` | 18-check Stage 5.2-B suite covering sequential & concurrent multi-process (`proc_open`) round-robin rotation, rollback preservation, manual/human/resolved assignment protection, concurrent manual vs automation race, and all 7 Option B bot-assignment policy requirements. |

*(All 6 accepted Stage 5.2-A files remained untouched.)*

---

## 4. Existing `automation_state` Schema and Locking Strategy

`SHOW CREATE TABLE automation_state` confirmed:
- `id bigint unsigned AUTO_INCREMENT PRIMARY KEY`
- `organization_id bigint unsigned NOT NULL`
- `key_name varchar(150) NOT NULL`
- `state_value json NOT NULL` (no default value)
- `UNIQUE KEY uniq_org_key (organization_id, key_name)`
- `CONSTRAINT fk_auto_state_org FOREIGN KEY (organization_id) REFERENCES organizations (id) ON DELETE CASCADE`

### Concurrency & Deadlock-Free Locking Strategy (`rotateRoundRobin`)
1. First checks if `(organization_id, key_name)` exists (`SELECT 1 FROM automation_state ... LIMIT 1`).
2. When missing on a brand-new key, ensures row creation via `INSERT IGNORE INTO automation_state (organization_id, key_name, state_value) VALUES (:org_id, :key_name, '{}')` executed in **autocommit** mode (`$db` directly when no transaction is active, or `Database::createFreshConnection()` when a caller transaction like `assignConversationSafely()` is already open). Running first-time initialization in autocommit avoids MySQL 8 InnoDB `REPEATABLE READ` shared gap-lock / `S -> X` upgrade deadlocks (error 1213, caught during initial 6-worker concurrent testing).
3. Inside `$db->beginTransaction()` (respecting `$ownTransaction = !$db->inTransaction()` so nested transactions are never opened or prematurely committed), acquires a single-row InnoDB X-lock via `SELECT state_value FROM automation_state WHERE organization_id = :org_id AND key_name = :key_name LIMIT 1 FOR UPDATE`.
4. Reads `last_assigned_user_id` post-lock, computes the next assignee, updates `state_value` (`updated_at = CURRENT_TIMESTAMP`), and commits if `$ownTransaction` (or rolls back on any `Throwable`).

---

## 5. Round-Robin Algorithm and Concurrency Behavior

- Candidate IDs are deduplicated (`array_unique`), validated as positive integers, and sorted ascending (`sort($userIds)`). Empty or invalid candidate pools return `null` before touching `automation_state`.
- Selection scans sorted candidate IDs for the first `candidateId > last_assigned_user_id`, wrapping cleanly to `$userIds[0]` when `last_assigned_user_id` is absent or at/beyond the tail. Unlike `array_search(...) + 1` resetting to index `0` whenever the last assigned member becomes inactive/removed, monotonic selection preserves fair progression without restarting from agent #1.
- Key names are trimmed, defaulted if empty (`default_assignment`), and bounded to `150` chars (`automation_state.key_name` limit).
- Tenant isolation is enforced at row lock level via `(organization_id, key_name)`; concurrent rotations across different organizations never block each other.
- Confirmed under `proc_open` parallel multi-worker stress tests (`Tests #5` & `#6`): `6` simultaneous PHP CLI processes on an uninitialized `automation_state` key completed with `0` lock failures and exact `2 / 2 / 2` balanced distribution across 3 active members.

---

## 6. Manual / Human Assignment Protection

Unified both `assign_conversation` and `route_by_language` in `AutomationEngine::assignConversationSafely()`:
1. Opens a transaction (`$ownTransaction = !$db->inTransaction()`), locks the target conversation row via `SELECT c.id, c.bot_id, c.status, c.assigned_user_id FROM conversations c INNER JOIN bots b ON b.id = c.bot_id WHERE c.id = ? AND b.organization_id = ? AND c.deleted_at IS NULL LIMIT 1 FOR UPDATE`.
2. Before calling `resolveAssignee()` (preventing wasted round-robin pointer advances on protected conversations), skips cleanly if:
   - Conversation does not exist in `$organizationId` or `deleted_at IS NOT NULL`,
   - `status !== 'open'` (protects active `'human'` handover threads — whether assigned or unassigned — and `'resolved'` threads), or
   - `assigned_user_id > 0` (protects existing manual assignments, Decision 1 Option B retained assignees, and prior automated assignments from repeated `message.received` triggers).
3. Enforces a DB-level conditional guard on the `UPDATE`:
   `WHERE c.id = :conv_id AND b.organization_id = :org_id AND c.deleted_at IS NULL AND c.status = "open" AND c.assigned_user_id IS NULL`
   checking `rowCount() === 1`, rolling back both `conversations` and any in-transaction `automation_state` update if the row changed concurrently.
4. No external webhooks or outbound dispatches execute inside `assignConversationSafely()` locks.

**Schema limitation documented:** `conversations` does not carry an `assignment_source` column (`manual` vs `automation`), so Option B retained `assigned_user_id` on `open` conversations after `return_to_ai` cannot be distinguished at the column level from a manual `open` assignment; guarding on `assigned_user_id IS NULL` protects all manual and retained assignments safely without adding schema columns.

---

## 7. Bot Assignment Option B Implementation

- **`TeamService::canMemberAccessBot(PDO $pdo, int $organizationId, int $userId, int $botId): bool`:**
  1. Verifies `$userId` is an active member of `$organizationId` (`om.member_status = "active" AND u.status = "active" AND u.deleted_at IS NULL`) AND `$botId` belongs to `$organizationId` with `b.deleted_at IS NULL`.
  2. Counts rows in `organization_member_bot_assignments WHERE organization_id = ? AND user_id = ?`:
     - **`0` rows:** returns `true` (preserves existing organization-wide bot access).
     - **`>= 1` rows:** returns `true` only if at least one row matches `(organization_id, user_id, bot_id)`.
- **`AutomationEngine` enforcement:**
  - `assignConversationSafely()` injects `$conv['bot_id']` into `$scopedPayload` before calling `resolveAssignee()`, ensuring both `assign_conversation` and `route_by_language` always evaluate the target bot's access rules.
  - `resolveAssignee()` validates `$botId > 0` belongs to `$organizationId` (`deleted_at IS NULL`) and applies active membership + Option B bot filtering across `specific_user`, `language_match` (including `fallback_user_id` and org fallback), and `round_robin` (both org-wide pool and explicit `user_ids`, using prepared `?` placeholders).
  - Existing zero-row org-wide behavior remains 100% compatible; no assignment rows were modified or auto-populated, and no user-facing RBAC/UI permissions were altered.

---

## 8. Tenant Isolation and RBAC Verification

- Cross-organization bots, cross-organization `user_ids`/`fallback_user_id`, cross-organization `bot_id` payloads, and cross-organization `automation_state` keys are rejected or isolated (`Tests #3, #4, #16, #17`).
- Suspended (`member_status = 'suspended'`), inactive (`u.status != 'active'`), and soft-deleted (`u.deleted_at IS NOT NULL`) members are excluded even when explicitly listed in `user_ids` or manually present in `organization_member_bot_assignments` (`Tests #3, #17`).
- All Stage 5.1 cross-tenant, RBAC, and Stage 5.2-A Viewer/CSRF protections remain green (`Stage 5.2-A: 14/14`, `Stage 5.1: 25/25`).

---

## 9. Tests Executed with Exact Pass / Fail Counts

### Syntax Verification
- `php -l app/Services/TeamService.php`: **PASS** (`No syntax errors detected`)
- `php -l app/Services/AutomationEngine.php`: **PASS** (`No syntax errors detected`)
- `php -l tests/test_phase5_stage2b_assignment.php`: **PASS** (`No syntax errors detected`)

### Stage 5.2-B Verification Suite (`tests/test_phase5_stage2b_assignment.php`)
Executed inside `ai-chatbot-php-1` (`TEST_BASE_URL=http://nginx:8080`): **18/18 PASSED, 0 FAILED** (exit code `0`):
1. `[PASS]` Empty or invalid eligible-member lists return `null` safely
2. `[PASS]` Sequential round-robin cycles deterministically in sorted ID order and wraps cleanly
3. `[PASS]` Inactive, suspended, deleted, and cross-org members excluded across `specific_user`, `language_match`, `fallback`, and `round_robin`
4. `[PASS]` Organization isolation keeps identical `automation_state.key_name` independent across tenants
5. `[PASS]` Concurrent 6-worker round-robin (`proc_open`) on uninitialized key completes with zero lock errors and exact `2/2/2` balanced distribution
6. `[PASS]` Concurrent 6-worker transactional `assign_conversation` (`proc_open`) completes with zero lock errors and balanced `2/2/2` DB assignments
7. `[PASS]` Soft-deleted target does not advance state and transaction rollback restores prior `automation_state` cursor
8. `[PASS]` Initial `assign_conversation` and `route_by_language` succeed for eligible unassigned `open` conversations
9. `[PASS]` Repeated automation events preserve existing assignee without advancing round-robin cursor
10. `[PASS]` Manual assignment (`POST /api/conversations/assign/`) is preserved when `assign_conversation` or `route_by_language` fires
11. `[PASS]` Active human handover (assigned or unassigned) and `resolved` conversations are protected from automation
12. `[PASS]` Concurrent manual vs automation race resolves atomically without losing manual assignment
13. `[PASS]` Bot Policy #1: Member with zero bot-assignment rows retains access to all org bots
14. `[PASS]` Bot Policy #2: Member with assignment row for Bot A1 can access and be assigned Bot A1 conversations
15. `[PASS]` Bot Policy #3: Member restricted to Bot A1 cannot be assigned Bot A2 across any automation mode while 0-row member retains access
16. `[PASS]` Bot Policy #4: Cross-organization bot assignment and cross-org bot resolution are rejected
17. `[PASS]` Bot Policy #5 & #6: Suspended, deleted, and non-member users are rejected even if `organization_member_bot_assignments` row exists
18. `[PASS]` Bot Policy #7: Org-wide (0-row) members remain assignable in mixed workspace while restricted member (`user2`) is excluded on Bot A2

---

## 10. Regression Test Results

Executed inside `ai-chatbot-php-1` (`TEST_BASE_URL=http://nginx:8080`) after final Stage 5.2-B edits:

| Suite | Result | Exit Code | Notes |
|---|---|---:|---|
| `tests/test_phase5_stage2a_lifecycle.php` | **14/14 PASSED** | `0` | Stage 5.2-A lifecycle & races intact |
| `tests/test_phase5_stage1_remediation.php` | **25/25 PASSED** | `0` | Stage 5.1 G1–G11 intact |
| `tests/test_phase1_whatsapp_security.php` | **24/24 PASSED** | `0` | Re-run standalone after back-to-back batch hit `/api/auth/login.php` 60s IP rate limit (`Check #1` transient cooldown during batch run) |
| `tests/test_phase2_lead_capture_forms.php` | **15/15 PASSED** | `0` | Phase 2 Lead Capture Forms intact |
| `tests/test_phase3_security_hardening.php` | **12/12 PASSED** | `0` | Phase 3 SEC-01/03/04/05/07 intact |
| `tests/test_stage3_1_2_telegram_webhook.php` | **8/8 PASSED** | `0` | Stage 3.1.2 Telegram webhook intact |
| `tests/test_phase4_stage5_health_monitoring.php` | **21/21 PASSED** | `0` | Phase 4 Stage 5 Health & Monitoring (read-only) intact |

---

## 11. Database / Schema Impact

- **Zero migrations, zero new tables, zero new columns, zero index modifications** (`schema_migrations = 51` unchanged).
- Post-test MySQL verification confirms clean cleanup of all isolated test fixtures:

| Table | Pre-5.2-B | Post-5.2-B | Delta | Notes |
|---|---:|---:|---:|---|
| `automation_state` | 41 | 41 | 0 | Clean |
| `organization_member_bot_assignments` | 0 | 0 | 0 | Clean |
| `organizations` | 635 | 635 | 0 | Clean |
| `users` | 670 | 670 | 0 | Clean |
| `bots` | 439 | 439 | 0 | Clean |
| `conversations` | 94 | 94 | 0 | Clean |
| `messages` | 930 | 930 | 0 | Clean |
| `conversation_notes` | 18 | 18 | 0 | Clean |
| `audit_logs` | 3368 | 3378 | +10 | Verified `auth.login` rows (`4757`–`4766`) from test login runs only |
| `schema_migrations` | 51 | 51 | 0 | Clean |

---

## 12. Remaining Limitations and Risks

1. **No `assignment_source` column on `conversations`:** Because `conversations` has `assigned_user_id` and `status` without an explicit `assignment_source` column, an `open` conversation whose `assigned_user_id` was retained via `return_to_ai` (Decision 1 Option B) is treated identically to a manually assigned `open` conversation (`assigned_user_id IS NOT NULL`) and skipped by automatic re-assignment until unassigned (`NULL`) or handled via explicit schema addition in a future approved migration if auto-reassignment after `return_to_ai` is ever desired.
2. **Scoped Stage Boundary Items Deferred:** Agent availability self-toggles, `max_active_chats` capacity limits (`Stage 5.2-C`), Inbox pagination & outbound retry (`Stage 5.2-D`), Viewer Inbox RBAC / notifications (`Stage 5.2-E`), and widget handover sync (`Stage 5.2-F`) remain intentionally deferred.
3. **`resolveAssignee()` without `bot_id`:** Callers invoking `AutomationEngine::resolveAssignee()` directly without `bot_id` (e.g. `assign_lead` without `bot_id` in payload) skip Option B bot filtering because no bot context is specified; `assign_conversation` and `route_by_language` always load and supply `conversations.bot_id` from DB.

---

## 13. Tests Not Run and Reasons

| Suite | Status | Reason |
|---|---|---|
| `tests/test_stage1_runtime_acceptance.php` | **NOT RUN** | Spawns/kills `scripts/channel_worker.php` daemons and overrides `REDIS_HOST`/`REDIS_PORT`, which interferes with live `ai-chatbot-channel-worker-1`. |
| `tests/test_phase4_worker_scheduler_reliability.php` | **NOT RUN** | Mutates shared runtime worker heartbeat (`monkitx:worker:channels:alive` and `system_settings`) owned by active `ai-chatbot-channel-worker-1`. |
| `tests/test_phase4_scheduler_recovery.php` | **NOT RUN** | Deletes/mutates `system_settings` scheduler keys and executes real `scheduled_deletion_purge`, creating persistent `scheduled_deletion_purged` `audit_logs` records. |
| `tests/test_stage1_multichannel_foundation.php` | **NOT RUN** | Overwrites/clears live worker daemon heartbeat (`writeWorkerHeartbeat` / `clearWorkerHeartbeat`) while `ai-chatbot-channel-worker-1` is active. |
| `tests/test_phase5_conversation_operations.js` | **NOT RUN** | Previously verified blocked at Section 1.4 (`POST /api/widget/presence.php`) by unrelated Redis key `monkitx:rl:def4d18cde56a90209c6f342d23e7f59c65cfa77` stuck at `val=120, ttl=-1` (`HTTP 429`). |

---

## 14. Final Git Status

- **Staged changes:** None (`git diff --cached --stat` empty).
- **Stage 5.2-B modified tracked files (`M`):**
  - `M app/Services/AutomationEngine.php`
  - `M app/Services/TeamService.php`
- **Stage 5.2-B new untracked files (`??`):**
  - `?? tests/test_phase5_stage2b_assignment.php`
  - `?? docs/PHASE_5_STAGE_5_2_B_IMPLEMENTATION_REPORT.md`
- **All prior modified (`55` other tracked `M` files, including all `6` Stage 5.2-A files) and untracked (`27` prior `??` files) preserved untouched (total `86`: `57` `M`, `29` `??`).**

---

## 15. Confirmation That Stage 5.2-C and Later Stages Were Not Started

Confirmed: Only Phase 5 — **Stage 5.2-B** (`AutomationEngine` atomic round-robin locking, manual/human assignment SQL protection, `TeamService::canMemberAccessBot()` + `AutomationEngine` Option B bot-assignment policy, and Stage 5.2-B tests/regressions) was implemented. **No** Stage 5.2-C (availability/capacity/team controls), 5.2-D, 5.2-E, 5.2-F, 5.2-G, Stage 5.3, or Stage 5.4 work was started.
