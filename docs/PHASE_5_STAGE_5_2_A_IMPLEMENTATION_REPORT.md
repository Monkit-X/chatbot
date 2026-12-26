# PHASE 5 — STAGE 5.2-A IMPLEMENTATION REPORT
**Project:** Monk IT X AI Chatbot SaaS  
**Workspace:** `D:\projects\ai-chatbot`  
**Stage:** Phase 5 — Stage 5.2-A: Conversation State Model & Atomic Transitions  
**Status:** Complete — Ready for Review & Acceptance  
**Authorization Boundary:** Stage 5.2-A ONLY (Stage 5.2-B and later stages NOT started)

---

## 1. Initial Git Status and Preservation Findings

At Stage 5.2-A start, the repository working tree contained pre-existing Phase 3, Phase 4, and Stage 5.1 modified tracked files plus untracked audit/report/test files (including `?? docs/PHASE_5_STAGE_5_2_READ_ONLY_PLANNING_AUDIT.md`), with **zero staged files**.

- All pre-existing modified, staged, untracked, and ignored files were preserved intact.
- No destructive Git commands (`reset`, `clean`, `checkout`, `restore`, destructive `stash`), commits, pushes, or deployments were executed.
- `.env`, `.env.example`, credentials, `admin/`, and `/admcp` were not modified.

Initial read-only MySQL database baseline recorded before Stage 5.2-A edits:

| Table | Pre-5.2-A Count |
|---|---:|
| `organizations` | 635 |
| `users` | 670 |
| `bots` | 439 |
| `contacts` | 40 |
| `conversations` | 94 |
| `messages` | 920 |
| `conversation_notes` | 18 |
| `audit_logs` | 3357 |
| `schema_migrations` | 51 |

---

## 2. Files Inspected

- `docs/PHASE_5_STAGE_5_2_READ_ONLY_PLANNING_AUDIT.md` (approved planning baseline)
- `public/api/conversations/status/index.php` (L1–325)
- `public/api/conversations/assign/index.php` (L1–256)
- `public/api/conversations/delete.php` (L1–92)
- `public/api/conversations/reply.php` (L1–154)
- `public/api/conversations/index.php` (L1–308)
- `public/dashboard/conversations/index.html` (L1–265)
- `public/dashboard/conversations/js/conversations.js` (L1–140, L350–560, L690–960, L1010–1260, L1545–1620, L1650–1940)
- `app/Services/WebhookService.php` (L1–60)
- `tests/test_phase5_conversation_operations.js`

Targeted search across `app/` and `public/` also verified that `public/api/analytics/advanced.php` already used `c.status = 'human'`, and the only places mixing `open + assigned_user_id` into Human classification were `public/api/conversations/index.php` and `public/dashboard/conversations/js/conversations.js`.

---

## 3. Files Modified and Why

### Modified Application Files (6 files; `270 insertions(+), 47 deletions(-)` across all 6 files)

| File | Purpose of Modification |
|---|---|
| `public/api/conversations/status/index.php` | Wrapped lifecycle transitions in transactions with `SELECT ... FOR UPDATE`; enforced post-lock org/state validation (`409` on invalid/duplicate transitions); implemented Decision 1 Option B `return_to_ai` (`status = 'open'`, preserve `assigned_user_id`, clear `resolved_at`/`resolved_by`); preserved `human_handover_*` via `COALESCE`; skipped duplicate handover notes when state unchanged; preserved `updated_at` on `mark_read`/`mark_unread`. |
| `public/api/conversations/assign/index.php` | Wrapped assignment in transaction + `SELECT ... FOR UPDATE`; validated active membership (`om.member_status = 'active'` and `u.deleted_at IS NULL`); rolled back cleanly on `404`/`403`/exceptions and committed before emitting response. |
| `public/api/conversations/delete.php` | Wrapped soft-delete in transaction + `SELECT ... FOR UPDATE`; performed conditional soft-delete checking `rowCount() === 1` (`409`/`404` safety against concurrent delete); rolled back on errors before committing. |
| `public/api/conversations/reply.php` | Wrapped agent reply persistence + lifecycle update in transaction + `SELECT ... FOR UPDATE`; atomically transitioned `open`/`human`/`resolved` conversations to `human`, cleared `resolved_at`/`resolved_by`, stamped `first_response_at`/`human_handover_at`/`human_handover_by` via `COALESCE`, validated existing `assigned_user_id` against active `organization_members` + `users` with fallback to `$userId`, checked `rowCount() === 1`, committed before outbound dispatch/webhooks, and rolled back on failure. |
| `public/api/conversations/index.php` | Updated `count_human` (line 36) and `$tab === 'human'` filter (line 76) to classify Human-handled conversations strictly using `c.status = 'human'` (Decision 1 Option B). |
| `public/dashboard/conversations/js/conversations.js` | Updated `activeFilter === 'human'` (line 512) to `const isHumanRequired = convo.status === 'human';` so retained historical `assigned_user_id` on `open` conversations does not place them in the Human filter. |

### New Verification File (1 file)

| File | Purpose |
|---|---|
| `tests/test_phase5_stage2a_lifecycle.php` | 14-check Stage 5.2-A integration & concurrency test suite (using `curl_multi` for concurrent lifecycle races) with full self-cleanup of isolated test fixtures. |

---

## 4. Detailed G1 Lifecycle Implementation

1. **`public/api/conversations/status/index.php`:**
   - Begins a database transaction and locks the target conversation row via `SELECT ... FOR UPDATE` scoped to `c.id`, `b.organization_id`, and `c.deleted_at IS NULL`.
   - Validates tenant ownership (`404` + rollback if missing) and state-machine preconditions after acquiring the lock:
     - `resolve`: rejects already-`resolved` conversations with `409 Conflict`.
     - `reopen`: requires current status `'resolved'`, else rejects with `409 Conflict`.
     - `return_to_ai`: requires current status `'human'`, else rejects with `409 Conflict`; updates `status = 'open'`, `resolved_at = NULL`, `resolved_by = NULL` while preserving `assigned_user_id`; asserts `rowCount() === 1`.
     - `handover` / `transfer_to_human`: preserves initial `human_handover_at` and `human_handover_by` via `COALESCE(...)` and avoids inserting duplicate handover notes if already in the target handover state.
   - Commits the database transaction before dispatching external side effects (`WebhookService::dispatch`, `AutomationEngine::handleEvent`).
   - Rolls back on any `400`, `403`, `404`, `409`, or `Throwable` failure.

2. **`public/api/conversations/assign/index.php`:**
   - Acquires a row-level lock (`SELECT ... FOR UPDATE`) inside a transaction scoped by `b.organization_id` and `c.deleted_at IS NULL`.
   - Enforces active membership inside the transaction (`om.member_status = 'active'` and `u.deleted_at IS NULL`, rejecting inactive/non-member targets with `403` + rollback).
   - Updates assignee and fetches `$updatedConversation` before `$pdo->commit()`.

3. **`public/api/conversations/delete.php`:**
   - Acquires `SELECT ... FOR UPDATE` inside a transaction scoped by `b.organization_id` and `c.deleted_at IS NULL`.
   - Executes conditional soft-delete and verifies `rowCount() === 1` (`409`/rollback if state changed), preventing double-delete or post-delete races.

4. **RBAC, Tenant Isolation & CSRF Preservation:**
   - Existing `SaaSAuth`, Viewer RBAC (`403`), cross-tenant `404`/`403`, and CSRF (`403`) enforcement remain intact across all lifecycle endpoints.

---

## 5. Detailed G2 Return-to-AI / Human Classification Implementation (Decision 1 Option B)

- **`return_to_ai` (`public/api/conversations/status/index.php`):** Transitions `status` from `'human'` to `'open'`, clears `resolved_at = NULL` and `resolved_by = NULL`, and leaves `assigned_user_id` untouched so historical assignment attribution and analytics remain intact.
- **API Counter & Filter (`public/api/conversations/index.php`):**
  - `count_human` SQL conditional count (`line 36`) now counts strictly `c.status = 'human'`.
  - `$tab === 'human'` query condition (`line 76`) now filters strictly `c.status = 'human'`.
- **Dashboard Filter (`public/dashboard/conversations/js/conversations.js`):**
  - `activeFilter === 'human'` (`line 512`) now evaluates `const isHumanRequired = convo.status === 'human';` instead of including `convo.status === 'open' && convo.assigned_user_id !== null`.
- Result: An `open` conversation with a retained historical `assigned_user_id` remains attributed historically while being excluded from active Human counters and Human queue tabs.

---

## 6. Transaction and Locking Strategy

- **Row-Scoped Pessimistic Locking:** All four mutating lifecycle endpoints (`status/index.php`, `assign/index.php`, `delete.php`, `reply.php`) wrap state inspection and state mutation inside `$pdo->beginTransaction()` + `SELECT ... FOR UPDATE` joined with `bots b` on `b.organization_id = ?` and `c.deleted_at IS NULL`.
- **No Broad Table Locks:** Only the single targeted conversation row is locked, avoiding contention across unrelated conversations or organizations.
- **Post-Lock Validation & Pre-Dispatch Commit:** State legality is re-checked after row lock acquisition, conditional updates assert `rowCount() === 1`, transactions commit strictly before external webhooks or channel delivery calls (`ChannelPipelineService::dispatchOutboundReply()`, `WebhookService::dispatch()`), and all error paths execute `rollBack()`.

---

## 7. Reply-to-Resolved Behavior

Implemented in `public/api/conversations/reply.php`:

- Locks the conversation row inside a transaction with `SELECT ... FOR UPDATE`.
- When an authorized non-viewer organization member replies to an `open`, `human`, or `resolved` conversation:
  - Validates existing `assigned_user_id` against active `organization_members` (`om.member_status = 'active'`) and active `users` (`u.deleted_at IS NULL`), falling back to `$userId` when unset or inactive.
  - Atomically transitions the conversation to `status = 'human'`.
  - Explicitly clears `resolved_at = NULL` and `resolved_by = NULL`.
  - Preserves existing `first_response_at`, `human_handover_at`, and `human_handover_by` via `COALESCE(...)`, initializing them when unset.
  - Inserts the agent message and updates conversation metadata atomically inside the same transaction, verifying `rowCount() === 1`.
- If validation, message insertion, or update throws before commit, the transaction rolls back so no partial message or reopened state is persisted.

---

## 8. Read / Unread Timestamp Protection

`SHOW CREATE TABLE conversations` confirmed `updated_at` carries `ON UPDATE CURRENT_TIMESTAMP`. In `public/api/conversations/status/index.php`:

- `mark_read` and `mark_unread` explicitly set `updated_at = updated_at` alongside `is_read = 1` / `is_read = 0`, suppressing automatic MySQL timestamp advancement when toggling read/unread flags.
- Normal lifecycle actions (`handover`, `transfer_to_human`, `resolve`, `reopen`, `return_to_ai`, `reply`) continue advancing `updated_at` naturally as conversation activity.

---

## 9. Database / Schema Impact Confirmation

- **Schema & Migrations:** Zero schema changes, zero new tables, zero column alterations, zero index changes (`schema_migrations = 51` unchanged).
- **Post-Verification Live Table Counts:** Verified via read-only MySQL query after all test runs and test fixture cleanup:

| Table | Pre-5.2-A | Post-5.2-A | Delta | Notes |
|---|---:|---:|---:|---|
| `organizations` | 635 | 635 | 0 | Clean |
| `users` | 670 | 670 | 0 | Clean |
| `bots` | 439 | 439 | 0 | Clean |
| `contacts` | 40 | 40 | 0 | Clean |
| `conversations` | 94 | 94 | 0 | Clean |
| `messages` | 920 | 920 | 0 | Clean |
| `conversation_notes` | 18 | 18 | 0 | Clean |
| `audit_logs` | 3357 | 3367 | +10 | Verified as 10 `auth.login` on `users` rows (`id` `4734`–`4743`) generated during today's regression test logins; zero deletion/customer-data events |
| `schema_migrations` | 51 | 51 | 0 | Clean |

*(Note: When `test_phase5_conversation_operations.js` aborted early on an unrelated Section 1.4 failure before reaching its own cleanup block, the 2 temporary fixture orgs `2285`/`2286` and users `2216`/`2217` it created were removed via the script's own cleanup targets, restoring all fixture tables identically to baseline.)*

---

## 10. Tests Executed with Exact Pass / Fail Counts

### Syntax Verification (All Modified Files)

| Command | Result |
|---|---|
| `node --check D:\projects\ai-chatbot\public\dashboard\conversations\js\conversations.js` | **PASS** (`JS_SYNTAX_OK`, exit code `0`) |
| `php -l` on all 5 modified PHP conversation API files (`status/index.php`, `assign/index.php`, `delete.php`, `reply.php`, `index.php`) | **PASS** (`No syntax errors detected` on all 5, exit code `0`) |
| `php -l tests/test_phase5_stage2a_lifecycle.php` | **PASS** (`No syntax errors detected`, exit code `0`) |

### Stage 5.2-A Targeted Verification Suite (`tests/test_phase5_stage2a_lifecycle.php`)

Executed inside `ai-chatbot-php-1` with `TEST_BASE_URL=http://nginx:8080`: **14/14 PASSED, 0 FAILED** (exit code `0`):

1. `[PASS]` Invalid transitions (`reopen`/`return_to_ai` on `open`) rejected safely with `409` and no side-effect notes
2. `[PASS]` Valid transitions succeed (`handover -> resolve -> reopen`) and invalid transitions fail with `409`
3. `[PASS]` Cross-tenant (`404`), Viewer RBAC (`403`), and missing CSRF (`403`) rejected across all lifecycle endpoints
4. `[PASS]` Reply to `open` conversation transitions to `human` and stamps `first_response_at` + `human_handover_at`
5. `[PASS]` Reply to `resolved` conversation atomically reopens to `human` and clears `resolved_at` & `resolved_by`
6. `[PASS]` Failed reply leaves conversation `resolved` and inserts zero messages
7. `[PASS]` Active `status=human` conversation appears in `tab=human` and `counts.human` while `open` assigned `conv1` does NOT
8. `[PASS]` `return_to_ai` preserves `assigned_user_id`, sets `status=open`, and removes conversation from `tab=human` & `counts.human`
9. `[PASS]` Frontend `conversations.js` filters `human` tab strictly by `convo.status === "human"`
10. `[PASS]` `mark_read` and `mark_unread` toggle `is_read` while preserving exact `updated_at` timestamp
11. `[PASS]` Normal lifecycle transition (`handover`) advances `updated_at` normally
12. `[PASS]` Concurrent double `resolve` (`curl_multi`) yields exactly one `200` and one `409`
13. `[PASS]` Concurrent double `return_to_ai` (`curl_multi`) yields exactly one `200` (1 note) and one `409`
14. `[PASS]` Concurrent `delete` + `reply` race (`curl_multi`) preserves clean soft-delete state and rejects post-delete mutations (`404`)

---

## 11. Regression Test Results

Executed inside `ai-chatbot-php-1` (`TEST_BASE_URL=http://nginx:8080`) after final Stage 5.2-A edits:

| Suite | Result | Exit Code | Notes |
|---|---|---:|---|
| `tests/test_phase5_stage1_remediation.php` | **25/25 PASSED** | `0` | Stage 5.1 G1–G11 intact |
| `tests/test_phase1_whatsapp_security.php` | **24/24 PASSED** | `0` | Phase 1 WhatsApp & webhook security intact |
| `tests/test_phase2_lead_capture_forms.php` | **15/15 PASSED** | `0` | Phase 2 Lead Capture Forms intact |
| `tests/test_phase3_security_hardening.php` | **12/12 PASSED** | `0` | Phase 3 SEC-01/03/04/05/07 intact |
| `tests/test_stage3_1_2_telegram_webhook.php` | **8/8 PASSED** | `0` | Stage 3.1.2 Telegram webhook intact |
| `tests/test_phase4_stage5_health_monitoring.php` | **21/21 PASSED** | `0` | Phase 4 Stage 5 Health & Monitoring intact |
| `tests/test_phase5_conversation_operations.js` | **6 PASSED / 1 FAILED** (aborted early at Section 1.4) | `1` | Pre-existing / unrelated Module A `presence.php` failure (details in Section 12); Modules B/C/D assertions after line 190 were not reached |
| `tests/test_stage1_runtime_acceptance.php`, `tests/test_phase4_scheduler_recovery.php`, `tests/test_phase4_worker_scheduler_reliability.php`, `tests/test_stage1_multichannel_foundation.php` | **NOT RUN** | — | Not executed in this Stage 5.2-A verification pass; avoids daemon lock collisions while `ai-chatbot-channel-worker-1` is active and avoids inserting ephemeral `scheduled_deletion_purged` scheduler test rows |

---

## 12. Any Pre-Existing Failures

- **`tests/test_phase5_conversation_operations.js` — Section 1.4 (`Valid presence ping creates visitor session with HTTP 200` at line 190):** Failed calling `POST /api/widget/presence.php` (Live Visitor Analytics / Module A) and threw before reaching Section 2 (`Human Handover & Live Agent Conversations`), Section 3, or Section 4. `public/api/widget/presence.php` was **not** modified by Stage 5.2-A; this failure is outside Stage 5.2-A scope and was preserved without masking or weakening assertions.
- Known prior audit observations (not re-executed in this pass): when `ai-chatbot-channel-worker-1` is active and holds the singleton worker lock, standalone `writeWorkerHeartbeat()` ownership checks in `test_stage1_multichannel_foundation.php` (#36) and `test_phase4_worker_scheduler_reliability.php` (#5–#6) conflict with the running container daemon.

---

## 13. Remaining Risks and Limitations

1. **Out-of-Scope Stage 5.2 Items Deferred Intentionally:**
   - **Stage 5.2-B:** Round-robin assignment concurrency and bot-assignment policy remain unimplemented (left to 5.2-B).
   - **Stage 5.2-C:** Agent availability, capacity limits, and team controls remain unimplemented (left to 5.2-C).
   - **Stage 5.2-D:** Inbox pagination and outbound channel retry/reliability improvements remain unimplemented (left to 5.2-D).
   - **Stage 5.2-E:** Lifecycle notification side effects, dedicated lifecycle `audit_logs` events, Viewer UI RBAC polish, and GET `is_read` removal remain unimplemented (left to 5.2-E).
   - **Stage 5.2-F:** Widget-to-agent live handover synchronization remains unimplemented (left to 5.2-F).
2. **`presence.php` Module A Failure:** Root cause of `test_phase5_conversation_operations.js` failing at Section 1.4 (`POST /api/widget/presence.php`) was not investigated or modified as it is outside Stage 5.2-A authorization.
3. **Environment-Specific Runtime Suites:** Stage 1 runtime and Stage 4 worker/scheduler suites were not re-executed in this Stage 5.2-A pass.

---

## 14. Confirmation That No Later Stage Was Started

Confirmed: Only Phase 5 — Stage 5.2-A (`G1` atomic lifecycle transitions & reply-to-resolved, `G2` Decision 1 Option B `return_to_ai` & `status = 'human'` classification, read/unread `updated_at` preservation, and targeted/regression verification) was implemented. **No** Stage 5.2-B, 5.2-C, 5.2-D, 5.2-E, 5.2-F, 5.2-G, Stage 5.3, or Stage 5.4 work was started.

---

## 15. Final Git Status

Staged changes: **None** (`git diff --cached --stat` returned empty).

Unstaged modified tracked files (`git status --short`):
- Pre-existing modified files preserved: `app/Database/Database.php`, `app/Services/AdminLifecycleService.php`, `app/Services/AnalyticsService.php`, `app/Services/AutomationEngine.php`, `app/Services/Channels/Adapters/GmailAdapter.php`, `app/Services/Channels/Adapters/MicrosoftEmailAdapter.php`, `app/Services/Channels/ChannelEmailMailboxService.php`, `app/Services/Channels/ChannelMaintenanceService.php`, `app/Services/Channels/ChannelPipelineService.php`, `app/Services/Channels/ChannelQueueService.php`, `app/Services/Channels/ChannelWebhookEventService.php`, `app/Services/Channels/GoogleEmailOAuthService.php`, `app/Services/Channels/MicrosoftEmailOAuthService.php`, `app/Services/OnboardingService.php`, `app/Services/PromptBuilder.php`, `app/Services/SLAService.php`, `app/Services/TranslationService.php`, `docker-compose.yml`, `docker/php/Dockerfile`, `docs/PHASE_3_SECURITY_HARDENING_REPORT.md`, `public/admin/settings/index.html`, `public/admin/settings/js/settings-modules.js`, `public/admin/settings/js/settings.js`, `public/api/analytics/advanced.php`, `public/api/analytics/live-visitors.php`, `public/api/automation/slas/breaches.php`, `public/api/automation/slas/check.php`, `public/api/automation/slas/index.php`, `public/api/automation/slas/save.php`, `public/api/channels/email/gmail/status.php`, `public/api/channels/email/microsoft/status.php`, `public/api/chat-stream.php`, `public/api/chat.php`, `public/api/conversations/assignees/index.php`, `public/api/conversations/messages/index.php`, `public/api/conversations/notes/index.php`, `public/api/conversations/sentiment.php`, `public/api/conversations/translate.php`, `public/api/conversations/translations.php`, `public/api/health.php`, `public/api/notifications/index.php`, `public/api/support/index.php`, `public/api/v1/conversations.php`, `public/api/widget/feedback.php`, `public/api/widget/messages.php`, `public/api/widget/presence.php`, `public/api/widget/stream.php`, `scripts/channel_maintenance.php`, `scripts/channel_worker.php`, `scripts/purge_scheduled_deletions.php`.
- Modified in Stage 5.2-A:
  - `M public/api/conversations/assign/index.php`
  - `M public/api/conversations/delete.php`
  - `M public/api/conversations/index.php`
  - `M public/api/conversations/reply.php`
  - `M public/api/conversations/status/index.php`
  - `M public/dashboard/conversations/js/conversations.js`

Untracked files (`??`):
- Pre-existing untracked files preserved: `app/Services/Channels/ChannelErrorSanitizer.php`, `app/Services/Channels/ChannelSchedulerService.php`, `app/Services/Channels/EmailOAuthRenewalPolicy.php`, `app/Services/Channels/PermanentChannelException.php`, `app/Services/Channels/SystemHealthService.php`, `audit_report.md`, `docs/PHASE_4_*` (6 files), `docs/PHASE_5_READ_ONLY_ARCHITECTURE_AUDIT.md`, `docs/PHASE_5_STAGE_5_1_*` (3 files), `docs/PHASE_5_STAGE_5_2_READ_ONLY_PLANNING_AUDIT.md`, `public/api/admin/health.php`, `tests/test_phase4_*` (4 files), `tests/test_phase5_stage1_remediation.php`.
- Added in Stage 5.2-A:
  - `?? tests/test_phase5_stage2a_lifecycle.php`
  - `?? docs/PHASE_5_STAGE_5_2_A_IMPLEMENTATION_REPORT.md`
