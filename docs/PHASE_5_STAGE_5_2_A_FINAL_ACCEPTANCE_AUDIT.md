# PHASE 5 — STAGE 5.2-A FINAL ACCEPTANCE AUDIT

**Project:** Monk IT X AI Chatbot SaaS  
**Workspace:** `D:\projects\ai-chatbot`  
**Audit Mode:** STRICT READ-ONLY (No source, test, config, schema, or database edits performed)  
**Primary Report Audited:** `docs/PHASE_5_STAGE_5_2_A_IMPLEMENTATION_REPORT.md`  
**Final Classification:** **PASS WITH DOCUMENTED LIMITATIONS**

---

## 1. Read-Only Confirmation & Git Status (Initial / Final)

This acceptance audit was performed strictly read-only:
- Zero modifications to source files, tests, `.env`, `.env.example`, Docker configs, `admin/`, `/admcp`, or database schema/rows.
- Running worker daemon (`ai-chatbot-channel-worker-1`, healthy) and all other containers were left undisturbed.
- Only the requested audit deliverable `docs/PHASE_5_STAGE_5_2_A_FINAL_ACCEPTANCE_AUDIT.md` was created.

### Git Status Snapshot (`git status --short` & `git diff --cached --stat`)

- **Staged changes:** None (`git diff --cached --stat` empty).
- **Stage 5.2-A modified tracked files (6 files, unstaged, preserved):**
  - `M public/api/conversations/assign/index.php`
  - `M public/api/conversations/delete.php`
  - `M public/api/conversations/index.php`
  - `M public/api/conversations/reply.php`
  - `M public/api/conversations/status/index.php`
  - `M public/dashboard/conversations/js/conversations.js`
- **Stage 5.2-A new untracked files:**
  - `?? tests/test_phase5_stage2a_lifecycle.php`
  - `?? docs/PHASE_5_STAGE_5_2_A_IMPLEMENTATION_REPORT.md`
  - `?? docs/PHASE_5_STAGE_5_2_A_FINAL_ACCEPTANCE_AUDIT.md` (created by this audit)
- **All pre-existing Phase 3, Phase 4, Stage 5.1, and Stage 5.2 planning files** remain preserved intact (`50` pre-existing + `6` Stage 5.2-A = `56` modified tracked files in working tree; `24` pre-existing + `3` Stage 5.2-A/audit = `27` untracked files; total `83`).

---

## 2. Actual Code Review Findings (All 6 Modified Files)

Inspected full `git diff` and full current file contents for all six modified files:

1. **`public/api/conversations/status/index.php` (`L1–421`)**
   - Pre-transaction validation (`L12–90`): enforces login, operational subscription, `conversations.manage` permission, `POST` method (`405`), valid JSON (`400`), CSRF token (`requireCsrfToken`), valid `conversation_id` (`400`), allowed `$action` (`400`), and `human_handover` feature entitlement (`L88–90`).
   - Locks conversation row inside `$pdo->beginTransaction()` (`L92`) via `SELECT ... FROM conversations c INNER JOIN bots b ON b.id = c.bot_id WHERE c.id = ? AND b.organization_id = ? AND c.deleted_at IS NULL LIMIT 1 FOR UPDATE` (`L98–116`).
   - Validates state transitions post-lock (`resolve` rejects `resolved` with `409`; `return_to_ai` rejects `resolved` and non-`human` with `409`; `reopen` rejects non-`resolved` with `409`), executes conditional `WHERE ... AND deleted_at IS NULL` updates, verifies `rowCount() === 1` (`409` + rollback if concurrently altered), and commits (`L384`) before dispatching `WebhookService::dispatch()` (`L389`, `L400`) and `AutomationEngine::handleEvent()` (`L401`).
   - Both `WebhookService::dispatch()` (`app/Services/WebhookService.php:192–244`) and `AutomationEngine::handleEvent()` (`app/Services/AutomationEngine.php:252–391`) catch `Throwable` internally and restore `$callStack` in `finally`, preventing spurious post-commit HTTP `500` errors.

2. **`public/api/conversations/assign/index.php` (`L1–269`)**
   - Enforces auth, operational subscription, `conversations.manage`, `POST` (`405`), JSON (`400`), CSRF (`L44`), `conversation_id > 0` (`L57–66`), and `userId === null || userId > 0` (`L68–77`).
   - Begins transaction (`L84`), acquires row lock with org/soft-delete scoping (`L90–105 FOR UPDATE`), validates assignee against `organization_members` (`om.member_status = 'active'`) and `users` (`u.status = 'active' AND u.deleted_at IS NULL`) (`L132–176`), updates `assigned_user_id` (`L178–187`), reads `$updatedConversation` (`L192–224`), and commits (`L226`).
   - Assignment edge cases verified:
     - **Duplicate/same-user assignment:** Intentionally idempotent (`UPDATE` without `rowCount() === 1`, avoiding MySQL `0` affected-rows false failures when `assigned_user_id` already matches `$userId`).
     - **Unassign (`user_id: null` or omitted):** Validly clears `assigned_user_id = NULL`; passing `user_id: ""` or `0` is cast to `0` and rejected (`400 Invalid user_id` at `L51–55, L68–77`).
     - **Inactive/deleted/cross-org assignee:** Rejected with `403` + rollback (`L164–175`).

3. **`public/api/conversations/delete.php` (`L1–111`)**
   - Enforces auth, operational subscription, `conversations.manage`, `POST`/`DELETE`, CSRF (`L31`), and `conversation_id > 0` (`L37–44`).
   - Begins transaction (`L50`), acquires `SELECT ... FOR UPDATE` with org/soft-delete scoping (`L52–61`), executes conditional soft-delete `WHERE id = ? AND deleted_at IS NULL` (`L76–83`), asserts `rowCount() === 1` else `409` + rollback (`L85–93`), commits (`L95`), and sanitizes caught `Throwable` exceptions (`L101–110`).

4. **`public/api/conversations/reply.php` (`L1–191`)**
   - Enforces auth, operational subscription, `conversations.manage`, `POST`, CSRF (`L33`), valid `conversation_id` + non-empty message (`L38–45`), and `human_handover` entitlement (`L52`).
   - Begins transaction (`L54`), locks conversation row via `SELECT ... FOR UPDATE` (`L57–66`), inserts agent message (`L81–86`), resolves assignee (`L90–111`), updates `status = 'human'`, `is_read = 1`, `first_response_at`/`human_handover_at`/`human_handover_by` via `COALESCE`, and `resolved_at = NULL, resolved_by = NULL` (`L113–129`), commits (`L131`), and only then executes `ChannelPipelineService::dispatchOutboundReply()` (`L135–142`) and `WebhookService::dispatch('message.sent', ...)` (`L146–156`).

5. **`public/api/conversations/index.php` (`L36`, `L76`, `L191–199`)**
   - `count_human` (`L36`) changed strictly to `COUNT(CASE WHEN c.status = 'human' THEN 1 END) AS count_human`.
   - `$tab === 'human'` filter (`L75–76`) changed strictly to `$whereConditions[] = "c.status = 'human'";`.
   - Exception catch block (`L191–199`) logs detail internally and emits generic `'Failed to load conversations.'`.

6. **`public/dashboard/conversations/js/conversations.js` (`L511–514`)**
   - `applyFilters()` for `activeFilter === 'human'` changed from `(convo.status === 'human' || (convo.status === 'open' && convo.assigned_user_id !== null && convo.assigned_user_id !== ''))` to `const isHumanRequired = convo.status === 'human';`.

---

## 3. Transaction and Locking Correctness Assessment

- **Row-level locking:** All four mutating endpoints (`status/index.php`, `assign/index.php`, `delete.php`, `reply.php`) acquire an InnoDB pessimistic row lock (`SELECT ... FOR UPDATE` on `conversations.id` joined to `bots.organization_id` with `c.deleted_at IS NULL`) inside an active transaction before reading or branching on mutable state. No table-level or cross-tenant locks are introduced.
- **Early returns & rollback safety:**
  - Inspected every early `exit` branch across all 4 transactional endpoints (`status/index.php`: L126, L145, L164, L190, L212, L267, L276, L296, L322, L341; `assign/index.php`: L115, L164; `delete.php`: L65, L85; `reply.php`: L70, L127 exception). Every single early exit inside a transaction explicitly calls `$pdo->rollBack()` prior to `exit`, and every `catch (Throwable $e)` block checks `isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()` before calling `$pdo->rollBack()`.
- **Post-commit external dispatch:**
  - `status/index.php`: `$pdo->commit()` at `L384` precedes `WebhookService::dispatch()` (`L389`, `L400`) and `AutomationEngine::handleEvent()` (`L401`).
  - `reply.php`: `$pdo->commit()` at `L131` precedes `ChannelPipelineService::dispatchOutboundReply()` (`L135`) and `WebhookService::dispatch()` (`L146`).
  - **Low-risk observation:** In `reply.php:135–142`, if an unhandled exception (beyond failed delivery status returned as `['delivered' => false]`) ever escaped `dispatchOutboundReply()` after `$pdo->commit()`, `L180` would preserve the already-committed DB reply/status while returning HTTP `500`; hardening outbound retry/failure decoupling is already intentionally deferred to Stage 5.2-D.

**Verdict:** Sound and atomic; zero lock-order or uncommitted-dispatch defects found.

---

## 4. Tenant Isolation, RBAC and CSRF Assessment

- All four mutating lifecycle endpoints enforce in order before transaction start: `SaaSAuth::requireLogin()`, `SaaSAuth::requireOperationalSubscription()`, `SaaSAuth::requirePermission('conversations.manage')`, HTTP method check, and `SaaSAuth::requireCsrfToken(...)`.
- `conversations/index.php` enforces `SaaSAuth::requirePermission('conversations.view')` and strict `b.organization_id = ?` + `c.deleted_at IS NULL` scoping on both counts and rows.
- Every lock query (`FOR UPDATE`) and post-update read joins `bots b ON b.id = c.bot_id` with `b.organization_id = ? AND c.deleted_at IS NULL`.
- All user-target checks (`assign/index.php:134–160`, `status/index.php:200–212,225–240`, `reply.php:93–108`) bind `om.organization_id = ?`, `om.member_status = 'active'`, `u.status = 'active'`, and `u.deleted_at IS NULL`.

**Verdict:** Fully enforced with zero bypasses.

---

## 5. Reply & Return-to-AI Behavior Assessment

- **Reply-to-resolved (`public/api/conversations/reply.php:88–131`):**
  - Atomically inserts agent message and updates conversation to `status = 'human'`, `is_read = 1`, clears `resolved_at = NULL` and `resolved_by = NULL`, initializes `first_response_at`/`human_handover_at`/`human_handover_by` via `COALESCE`, and preserves existing active same-org `assigned_user_id` while falling back to `$userId` if unset, inactive, soft-deleted, or no longer an active org member (`L91–111`).
  - Verified note: `status/index.php:182–264` (`handover`/`transfer_to_human`) mirrors this consistently (`resolved_at = NULL, resolved_by = NULL`, `COALESCE` handover timestamps, active-member fallback to `$userId`, skipping duplicate handover notes when state and assignee are unchanged).
- **Return-to-AI Option B (`public/api/conversations/status/index.php:266–309`, `index.php:36,76`, `conversations.js:512`):**
  - `return_to_ai` requires `status === 'human'`, transitions strictly to `status = 'open'`, clears `resolved_at`/`resolved_by`, preserves `assigned_user_id`, adds one `'Conversation returned to AI Mode.'` note, and dispatches `conversation.status_changed` post-commit.
  - Both backend counters/filters (`index.php`) and dashboard client filtering (`conversations.js`) classify Human queue strictly via `status = 'human'`. Verified earlier repo search confirmed `analytics/advanced.php` already used `c.status = 'human'`.

**Verdict:** Matches Decision 1 (Option B) and Stage 5.2-A requirements completely.

---

## 6. Read / Unread Timestamp Assessment

- `conversations.updated_at` carries `ON UPDATE CURRENT_TIMESTAMP` in MySQL schema.
- `public/api/conversations/status/index.php:310–318` sets `updated_at = updated_at` on `mark_read` (`is_read = 1`) and `mark_unread` (`is_read = 0`), preventing MySQL auto-touch while `WHERE id = ? AND deleted_at IS NULL` retains soft-delete protection.
- Normal transitions (`resolve`, `reopen`, `handover`, `return_to_ai`, `reply`) omit `updated_at = updated_at` (or explicitly set `CURRENT_TIMESTAMP` in `reply.php`), allowing `updated_at` to advance normally.

**Verdict:** Verified correct in SQL and runtime test checks #10–#11.

---

## 7. Test Suite Assessment (`tests/test_phase5_stage2a_lifecycle.php`)

Reviewed lines `1–528` of `tests/test_phase5_stage2a_lifecycle.php`:
- **Isolation & cleanup:** Creates ephemeral Org A/B, users, subscriptions, bots, and conversations with random suffix; removes all created child and parent rows plus temporary cookie files in `finally{}` (`L493–522`).
- **Concurrency test genuineness (Audit Task #9):**
  - `s2aHttpMulti()` (`L70–106`) executes simultaneous HTTP POST requests via PHP `curl_multi_init()` / `curl_multi_exec()` against Nginx (`TEST_BASE_URL`) + PHP-FPM (`pm = dynamic`, `pm.max_children = 10` confirmed in `/usr/local/etc/php-fpm.d/www.conf`), confirming multiple PHP-FPM worker processes service concurrent requests in parallel against MySQL `SELECT ... FOR UPDATE`.
  - Race A (`L443–454`): concurrent double `resolve` → verified `[200, 409]`.
  - Race B (`L456–472`): concurrent double `return_to_ai` → verified `[200, 409]` and strictly `1` note inserted.
  - Race C (`L474–491`): concurrent double `delete` + `reply` → verified `1` delete succeeds (`200`), `deleted_at IS NOT NULL`, and post-delete reply returns `404`.
- **Minor non-blocking test coverage gaps noted:**
  1. Check #6 (`L333–346`) verifies empty-message HTTP `400` failure (which exits at `reply.php:38` before `beginTransaction()`), not a simulated mid-transaction DB exception rollback; in-transaction rollback is established by code review of `reply.php:127–129,180–183`.
  2. Dedicated concurrent `assign/index.php` race assertions, `assign` inactive-assignee `403` HTTP assertions, and `reply.php` inactive-assignee fallback HTTP assertions are verified by code inspection rather than explicit checks in `test_phase5_stage2a_lifecycle.php` (broader Stage 5.2 concurrency testing is scoped to Stage 5.2-G).

**Recorded execution results from Stage 5.2-A report (all code unchanged since run):**
- `tests/test_phase5_stage2a_lifecycle.php`: **14/14 PASSED**
- `tests/test_phase5_stage1_remediation.php`: **25/25 PASSED**
- `tests/test_phase1_whatsapp_security.php`: **24/24 PASSED**
- `tests/test_phase2_lead_capture_forms.php`: **15/15 PASSED**
- `tests/test_phase3_security_hardening.php`: **12/12 PASSED**
- `tests/test_stage3_1_2_telegram_webhook.php`: **8/8 PASSED**
- `tests/test_phase4_stage5_health_monitoring.php`: **21/21 PASSED**

---

## 8. Root Cause Investigation of Failed JS Suite (`tests/test_phase5_conversation_operations.js`)

**Failure point:** Section 1.4 (`Valid presence ping creates visitor session with HTTP 200` at `tests/test_phase5_conversation_operations.js:183–190`) calling `POST /api/widget/presence.php`, aborting before Section 2 (`Human Handover`).

### Exact Root Cause Established (Read-Only Diagnostics)
1. Host Node requests hit Docker Nginx/PHP-FPM with `REMOTE_ADDR = 172.18.0.1`.
2. `public/api/widget/presence.php:40–41` enforces:
   ```php
   RateLimiter::enforce('presence:' . $clientIp, RateLimiter::limitFor('rate_limit_presence_rpm', 120), 60, true);
   ```
3. `RateLimiter::limitFor('rate_limit_presence_rpm', 120)` resolves to `int(120)`.
4. `RateLimiter::redisKey('presence:172.18.0.1')` hashes to `monkitx:rl:def4d18cde56a90209c6f342d23e7f59c65cfa77` (`app/Security/RateLimiter.php:18`).
5. Read-only inspection of `ai-chatbot-redis-1` confirmed:
   ```
   monkitx:rl:def4d18cde56a90209c6f342d23e7f59c65cfa77 => val=120 ttl=-1
   ```
   Because `ttl = -1` (persistent key, never expires), `RateLimiter::tooManyAttempts()` (`RateLimiter.php:66–69`, `$attempts >= 120`) evaluates to `true` on **every** request from `172.18.0.1`, returning **HTTP 429 (`Too Many Requests`)** continuously — confirmed across `ai-chatbot-php-1` and `ai-chatbot-nginx-1` logs (`19/Dec/2026:12:19:12`..`12:22:12` and `21/Dec/2026:05:26:36`..`05:29:37`, `"POST /api/widget/presence.php HTTP/1.1" 429 111`).
6. **Code root cause for `ttl = -1`:** `app/Services/RedisService.php:156–163` performs `INCR` and `EXPIRE` as two separate non-atomic commands and only executes `EXPIRE` when `$val === 1`. If an `EXPIRE` step fails, misses, or races, the key remains permanent (`ttl = -1`) once `$val >= 1`, permanently locking the IP once `120` hits accumulate.
7. **Secondary non-5.2-A bug observed:** `public/api/widget/presence.php:41` passes `$isSse = true` to `RateLimiter::enforce()`, causing HTTP `429` responses to emit `Content-Type: text/event-stream` (`data: ...`) instead of JSON (`RateLimiter.php:289–295`).

### Baseline Status Classification (Honest Attribution)
- **Cause:** Shared Redis rate-limit bucket state (`val=120, ttl=-1`) + non-atomic `RedisService::incr()` expiry defect; **completely unrelated to Stage 5.2-A** (none of `presence.php`, `RateLimiter.php`, or `RedisService.php` were modified by Stage 5.2-A).
- **Pre-existing evidence status:** **UNVERIFIED as pre-5.2-A from logs** — `presence.php` `429` logs are visible from `19/Dec/2026:12:19:12` onward, but no pre-5.2-A run log of `test_phase5_conversation_operations.js` exists in recent Stage 5.1 artifacts to establish whether `val=120, ttl=-1` was reached before or after Stage 5.2-A began. Furthermore, `test_phase5_conversation_operations.js` is not safe to run directly against `172.18.0.1` while that Redis key remains locked at `120` and because aborting mid-script skips its `finally`-free cleanup at lines `546–547`.

---

## 9. Feasibility & Safety Assessment of Skipped Regression Suites

All four remaining suites were inspected read-only and intentionally **NOT RUN** during this audit to honor strict read-only and worker-non-interference constraints:

1. **`tests/test_stage1_runtime_acceptance.php` (`NOT RUN — UNSAFE WITH LIVE WORKER`):** Spawns a competing `scripts/channel_worker.php` daemon (`L243`), kills/restarts worker processes (`L414`, `L434`), and overrides `REDIS_HOST`/`REDIS_PORT` (`L476`), which directly interferes with the running `ai-chatbot-channel-worker-1` container.
2. **`tests/test_phase4_worker_scheduler_reliability.php` (`NOT RUN — DAEMON HEARTBEAT COLLISION`):** While lines `95, 149–171` detect an active Compose daemon, Check #36/`writeWorkerHeartbeat` & Group G tests mutate the shared runtime Redis/MySQL worker heartbeat (`monkitx:worker:channels:alive` and `system_settings`) owned by `ai-chatbot-channel-worker-1`.
3. **`tests/test_phase4_scheduler_recovery.php` (`NOT RUN — PERSISTENT SCHEDULER / DELETION RECORDS`):** Deletes/mutates `system_settings` scheduler state keys (`L396`, `L469`) and executes real `scheduled_deletion_purge` (`Group E`, `L485+`), producing persistent `scheduled_deletion_purged` entries in `audit_logs` (explicitly disallowed by audit rules).
4. **`tests/test_stage1_multichannel_foundation.php` (`NOT RUN — DAEMON HEARTBEAT COLLISION`):** Lines `382–389` invoke `ChannelQueueService::writeWorkerHeartbeat('stage1_test_hb', 30)` and `ChannelQueueService::clearWorkerHeartbeat()`, overwriting/clearing the live worker daemon's Redis & DB heartbeat while `ai-chatbot-channel-worker-1` is active.

---

## 10. Defects, Risks, and Acceptance Blockers

### Acceptance Blockers for Stage 5.2-A
- **None.** All Stage 5.2-A code changes (`G1` atomic locking/transitions, `reply.php` reopening `resolved` conversations atomically, `G2` Option B `return_to_ai` + `status = 'human'` classification, read/unread `updated_at` protection, RBAC/CSRF/tenant isolation, zero schema impact, strict stage boundaries) pass inspection and targeted tests (`14/14`).

### Non-Blocking Findings / Documented Limitations (Outside Stage 5.2-A Scope)
1. **Unrelated Runtime Defect (`RedisService::incr` / `presence.php`):** Non-atomic `INCR`+`EXPIRE` left `monkitx:rl:def4d18cde56a90209c6f342d23e7f59c65cfa77` (`presence:172.18.0.1`) at `val=120, ttl=-1`, blocking `test_phase5_conversation_operations.js` at Section 1.4 (`HTTP 429`) and leaving Modules B/C/D unexecuted in that JS suite. (`presence.php:41` also passes `$isSse = true` on a JSON endpoint.)
2. **Test Coverage Minor Gaps:** In `test_phase5_stage2a_lifecycle.php`, Check #6 tests pre-transaction HTTP `400` rather than a mid-transaction DB exception rollback; concurrent `assign` race, `assign` inactive-member `403`, and `reply` inactive-assignee fallback rely on static code verification (full concurrency regression matrix is deferred to Stage 5.2-G).
3. **Environment-Constrained Suites Deferred:** The 4 worker/scheduler regression suites remain `NOT RUN` while `ai-chatbot-channel-worker-1` is running and read-only audit constraints forbid persistent deletion audit writes.
4. **Database Baseline Drift Note (External Live Browser Activity):** Since the `PHASE_5_STAGE_5_2_A_IMPLEMENTATION_REPORT.md` run (`2026-12-19 09:30 UTC`), read-only counts showed `messages` `920 -> 930` (+10) and `audit_logs` `3367 -> 3368` (+1 `auth.logout` at `2026-12-19 09:41:28`); core fixture/schema tables (`organizations=635`, `users=670`, `bots=439`, `contacts=40`, `conversations=94`, `conversation_notes=18`, `schema_migrations=51`) are unchanged, and no leftover JS-suite test orgs remain.

---

## 11. Final Audit Decision

**Final Classification:** **PASS WITH DOCUMENTED LIMITATIONS**

Stage 5.2-A implementation meets all functional, concurrency, tenant-isolation, RBAC, CSRF, and scope requirements and is recommended for acceptance, subject to the documented unrelated `presence.php`/`RedisService::incr` rate-limiter finding and the four intentionally unexecuted worker/scheduler regression suites.

**Stop Condition Enforced:** No fixes were implemented and Stage 5.2-B has **not** been started. Awaiting explicit owner review and acceptance.
