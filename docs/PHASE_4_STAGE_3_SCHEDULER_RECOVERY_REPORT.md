# Phase 4 — Stage 3: Scheduler & Recovery Report

**Project:** Monk IT X AI Chatbot SaaS  
**Workspace:** `D:\projects\ai-chatbot`  
**Stage:** Phase 4 Stage 3 — Scheduler & Recovery (`G4` Only)  
**Verification Date:** `2026-12-17` (UTC)

---

## A. Scope

### G4 Findings Addressed
- **G4.1 — Persistent scheduler execution telemetry:** Added atomic per-task UTC metadata persistence in MySQL `system_settings` under `runtime.channel_scheduler.task.*`.
- **G4.2 — Accurate next-run scheduling:** Explicit UTC `DateTimeZone('UTC')` parsing and formatting (`next_run_at = finish_ts + cadence_seconds`), respecting MySQL advisory locks (`monkitx_channel_maint_lock` + per-task locks).
- **G4.3 — Missed-run recovery:** Overdue tasks coalesce missed intervals into one execution (`missed_run_recovered: true`, `missed_by_seconds`, `last_recovered_from_missed_at`) without replaying missed intervals in a loop.
- **G4.4 — Per-task failure backoff:** Independent consecutive failure counters, sanitized diagnostic `last_error`, bounded exponential backoff per task, reset on recovery, and no retries on permanent logic/configuration exceptions (`permanent_failed`).
- **G4.5 — Scheduled deletion cleanup integration:** Integrated `AdminLifecycleService::purgeDueDeletions()` into the hourly `scheduled_deletion_purge` task under shared advisory lock `monkitx_scheduled_deletion_purge` (also adopted by `scripts/purge_scheduled_deletions.php`), UTC comparisons, Qdrant loading, aggregate logging, and non-production safety gating protecting the 87 pre-existing queued local rows.
- **G4.6 — Separate Gmail and Microsoft scheduler counters & isolation:** Split `gmail_maintenance` and `microsoft_maintenance` into completely separate scheduled tasks with independent locks, telemetry keys, cadences, counters, backoff, and failure isolation.

### Files Created
- [app/Services/Channels/ChannelSchedulerService.php](file:///d:/projects/ai-chatbot/app/Services/Channels/ChannelSchedulerService.php)
- [tests/test_phase4_scheduler_recovery.php](file:///d:/projects/ai-chatbot/tests/test_phase4_scheduler_recovery.php)
- [docs/PHASE_4_STAGE_3_SCHEDULER_RECOVERY_REPORT.md](file:///d:/projects/ai-chatbot/docs/PHASE_4_STAGE_3_SCHEDULER_RECOVERY_REPORT.md)

### Files Modified
- [app/Services/Channels/ChannelMaintenanceService.php](file:///d:/projects/ai-chatbot/app/Services/Channels/ChannelMaintenanceService.php)
- [app/Services/AdminLifecycleService.php](file:///d:/projects/ai-chatbot/app/Services/AdminLifecycleService.php)
- [scripts/channel_worker.php](file:///d:/projects/ai-chatbot/scripts/channel_worker.php)
- [scripts/channel_maintenance.php](file:///d:/projects/ai-chatbot/scripts/channel_maintenance.php)
- [scripts/purge_scheduled_deletions.php](file:///d:/projects/ai-chatbot/scripts/purge_scheduled_deletions.php)

### Explicitly Excluded Items (Stage 4 / Stage 5)
- OAuth refresh lock timeout race (`GoogleEmailOAuthService::refreshAccessToken` / `MicrosoftEmailOAuthService::refreshAccessToken`) — deferred to **Stage 4**
- `OAUTH_REFRESH_BUFFER_SECONDS` centralization & transient OAuth refresh cooldown — deferred to **Stage 4**
- Per-mailbox Gmail/Microsoft webhook push subscription advisory locks & renewal cooldowns (`GmailAdapter` / `MicrosoftEmailAdapter`) — deferred to **Stage 4**
- `/api/health.php` `degraded`/`unavailable` status modeling and admin monitoring UI — deferred to **Stage 5**
- Retention pruning policies for `channel_jobs` / `channel_webhook_events` / `channel_oauth_states` — remains excluded without an approved policy

---

## B. Before / After Architecture

### Existing Scheduler Flow (Before Stage 3)
1. `scripts/channel_worker.php` invoked `ChannelMaintenanceService::runDueTasks($pdo)` every 60 seconds inside the worker poll loop.
2. `ChannelMaintenanceService::runDueTasks($pdo)` acquired `monkitx_channel_maint_lock` and sequentially ran queue/mailbox lock cleanup, shared Gmail + Microsoft OAuth refreshes, Gmail watch renewals, Microsoft subscription renewals, and idle reconciliation.
3. Execution results existed only in return arrays / stdout; restarting the container lost timing state, transient failures retried on the next 60s tick without backoff, Gmail & Microsoft shared counters (`tokens_refreshed`, `tokens_failed`, `watches_renewed`, `watches_failed`), and `scripts/purge_scheduled_deletions.php` had no scheduler integration or concurrency lock.

### New Scheduler Execution Flow (After Stage 3)
1. Worker starts (`scripts/channel_worker.php`), acquires Stage 2 daemon singleton lock (`monkitx_channel_worker_daemon`), publishes dual Redis/MySQL heartbeat, and on its 60s maintenance tick (starting immediately on boot with `$lastMaintenanceAt = 0`) invokes `ChannelMaintenanceService::runDueTasks($pdo, true)`.
2. `ChannelMaintenanceService::runDueTasks()` acquires the top-level non-blocking advisory lock `monkitx_channel_maint_lock`.
3. Each registered task executes independently via `ChannelSchedulerService::runTask($pdo, $taskName, $runner, $respectSchedule)`:
   - Reads `runtime.channel_scheduler.task.<task_name>` directly from MySQL `system_settings`.
   - Evaluates UTC due status (`next_run_at <= UTC_TIMESTAMP()`) and missed-run status.
   - Acquires task-level MySQL advisory lock (`SELECT GET_LOCK(?, 0)`).
   - Executes task inside `try / catch / finally` (releasing task lock unconditionally in `finally`), updates atomic telemetry in `system_settings`, and proceeds to the next task even if the current task failed (only MySQL connection-loss errors escalate to the worker PDO reconnect loop).
4. `scripts/channel_maintenance.php` supports both `--once` (`$respectSchedule = false` for on-demand 60s recovery/email checks, while enforcing `scheduled_deletion_purge` hourly cadence and active failure backoffs) and `--daemon` (`$respectSchedule = true` with `pcntl` `SIGTERM`/`SIGINT` handling).

### Telemetry & UTC Strategy
- All timestamps (`last_run_at`, `next_run_at`, `last_success_at`, `last_recovered_from_missed_at`, `updated_at`) use UTC ISO-8601 (`Y-m-d\TH:i:s\Z` via `gmdate`) and are parsed under `DateTimeZone('UTC')`, immune to `date_default_timezone_set()`.
- `AdminLifecycleService::purgeDueDeletions()` compares `purge_after <= UTC_TIMESTAMP()` and writes `purged_at = UTC_TIMESTAMP()`.
- Direct per-key PDO `INSERT ... ON DUPLICATE KEY UPDATE` prevents `SystemSettingsService` 30s cache lag and prevents concurrent task state overwrites, while leaving `runtime.channel_worker.heartbeat` strictly untouched.

---

## C. Task Inventory

| Task ID | Purpose | Cadence | Advisory Lock(s) | Transient Backoff Policy | Permanent Failure Policy | Missed-Run Recovery |
|---|---|---|---|---|---|---|
| `recovery_sweep` | Reclaim expired `channel_jobs` locks (`> 5m`) and expired `channel_email_mailboxes.sync_lock_until` leases | `60s` | `monkitx_channel_maint_lock` + `monkitx_sched_recovery_sweep` | Exponential `min(900, 60 * 2^(failures-1))` (`60s`..`900s`) | `permanent_failed`, `next_run_at = null` (halted) | Supported (coalesced single run) |
| `gmail_maintenance` | Proactive Gmail OAuth refresh (`<= 15m`), Gmail Pub/Sub watch renewal (`<= 36h`), and idle `> 30m` Gmail reconcile enqueue | `60s` | `monkitx_channel_maint_lock` + `monkitx_sched_gmail_maintenance` | Exponential `min(1800, 60 * 2^(failures-1))` (`60s`..`1800s`) | `permanent_failed`, `next_run_at = null` (halted) | Supported (coalesced single run) |
| `microsoft_maintenance` | Proactive Microsoft 365 OAuth refresh (`<= 15m`), Graph `/subscriptions` renewal (`<= 24h`), and idle `> 30m` Microsoft reconcile enqueue | `60s` | `monkitx_channel_maint_lock` + `monkitx_sched_microsoft_maintenance` | Exponential `min(1800, 60 * 2^(failures-1))` (`60s`..`1800s`) | `permanent_failed`, `next_run_at = null` (halted) | Supported (coalesced single run) |
| `scheduled_deletion_purge` | Hourly purge of overdue queued deletions via `AdminLifecycleService::purgeDueDeletions($pdo, 50)` (safety-gated in non-prod unless enabled) | `3600s` | `monkitx_channel_maint_lock` + `monkitx_scheduled_deletion_purge` | Exponential `min(21600, 300 * 2^(failures-1))` (`300s`..`21600s`) | `permanent_failed`, `next_run_at = null` (halted) | Supported (coalesced single hourly run) |

Telemetry fields persisted per task: `task`, `cadence_seconds`, `lock_name`, `last_run_at`, `next_run_at`, `last_status`, `last_error`, `last_duration_ms`, `consecutive_failures`, `backoff_seconds` (when failing), `last_success_at`, `last_recovered_from_missed_at`, `missed_run_recovered`, `missed_by_seconds`, `last_result`, `updated_at`.

---

## D. Scheduler Telemetry

- **Setting keys (`group_name = 'runtime'` in `system_settings`):**
  - `runtime.channel_scheduler.task.recovery_sweep`
  - `runtime.channel_scheduler.task.gmail_maintenance`
  - `runtime.channel_scheduler.task.microsoft_maintenance`
  - `runtime.channel_scheduler.task.scheduled_deletion_purge`
- **Secret isolation:** All failure strings pass through `ChannelErrorSanitizer::sanitize(..., [], 500)` before persistence and stderr logging. `runtime.channel_worker.heartbeat` remains completely separate.
- **Success payload example (sanitized, observed pattern):**
  ```json
  {
    "task": "gmail_maintenance",
    "cadence_seconds": 60,
    "lock_name": "monkitx_sched_gmail_maintenance",
    "last_run_at": "2026-12-17T10:05:54Z",
    "next_run_at": "2026-12-17T10:06:54Z",
    "last_status": "ok",
    "last_error": null,
    "last_duration_ms": 1,
    "consecutive_failures": 0,
    "last_success_at": "2026-12-17T10:05:54Z",
    "last_recovered_from_missed_at": null,
    "missed_run_recovered": false,
    "missed_by_seconds": 0,
    "last_result": {"tokens_refreshed": 0, "tokens_failed": 0, "watches_renewed": 0, "watches_failed": 0, "reconcile_jobs_enqueued": 0},
    "updated_at": "2026-12-17T10:05:54Z"
  }
  ```
- **Failure payload example (`ChannelErrorSanitizer`-scrubbed):**
  ```json
  {
    "task": "gmail_maintenance",
    "last_run_at": "2026-06-15T10:01:00Z",
    "next_run_at": "2026-06-15T10:02:00Z",
    "last_status": "failed",
    "last_error": "HTTP 502 error Authorization: [REDACTED] https://api.telegram.org/bot[REDACTED]/sendMessage",
    "consecutive_failures": 1,
    "backoff_seconds": 60,
    "last_success_at": "2026-06-15T10:00:00Z"
  }
  ```
- **Restart persistence & Redis outage verification:** Stopping `channel-worker` (`ExitCode=0`), simulating Redis unreachable (`REDIS_PORT=16379`), and querying `ChannelSchedulerService::readAllTaskStates()` preserved all 4 task JSON states cleanly in MySQL.

---

## E. Scheduled Deletion Cleanup

- **Existing business rules preserved:** `AdminLifecycleService::purgeDueDeletions()` retention window (`purge_after <= UTC_TIMESTAMP()`, `status = "queued"`), organization/user/agent transaction boundaries, R2 asset cleanup, local export removal, financial record preservation checks (`billing_invoices`/`billing_payments`), Qdrant vector cleanup (`require_once QdrantService.php`), and `audit_logs` insertion (`organization_id = NULL` on purge so deleted organization FK does not fail!).
- **Integration point & cadence:** Integrated into `ChannelMaintenanceService::runDueTasks()` under task `scheduled_deletion_purge` (`3600s` hourly cadence matching `scripts/purge_scheduled_deletions.php`).
- **Concurrency & idempotency:** Shared advisory lock `monkitx_scheduled_deletion_purge` is acquired by both `ChannelSchedulerService::runTask()` and `scripts/purge_scheduled_deletions.php`; repeated invocation after purging a queue item returns `0` purged with zero errors.
- **Safety blocker / local protection:** Local database inspection identified **87 pre-existing overdue queued items** (`4` organizations, `83` users from `2026-12-06`–`2026-12-10`) in `scheduled_deletion_queue`. To prevent un-approved bulk destruction of pre-existing local records inside `APP_ENV=local`, automatic un-scoped execution requires `APP_ENV=production` OR `SCHEDULED_DELETION_AUTOPURGE=true`. In local dev without opt-in, the task records `last_status = "skipped_safety_guard"`, preserves all 87 rows untouched, and advances `next_run_at` hourly.
- **Isolated test verification:** Verified via `setDeletionQueueIdScope([$dueQueueId, $futureQueueId])` in `tests/test_phase4_scheduler_recovery.php` checks `E1`–`E4` (`4/4` PASS): due org purged cleanly (`status = "purged"`, org deleted), future `+48h` org & unrelated org preserved, repeat idempotent, concurrent lock blocked, and failure isolated from Gmail/Microsoft.

---

## F. Gmail / Microsoft Separation

- `ChannelMaintenanceService::executeGmailMaintenance()` queries exclusively `channel_integrations.channel_type = "email_gmail"` and `channel_email_mailboxes.provider = "gmail"`, reporting `gmail_tokens_refreshed`, `gmail_tokens_failed`, `gmail_watches_renewed`, `gmail_watches_failed`, and `gmail_reconcile_enqueued` under lock `monkitx_sched_gmail_maintenance` and setting key `runtime.channel_scheduler.task.gmail_maintenance`.
- `ChannelMaintenanceService::executeMicrosoftMaintenance()` queries exclusively `channel_integrations.channel_type = "email_microsoft"` and `channel_email_mailboxes.provider = "microsoft"`, reporting `microsoft_tokens_refreshed`, `microsoft_tokens_failed`, `microsoft_subscriptions_renewed`, `microsoft_subscriptions_failed`, and `microsoft_reconcile_enqueued` under lock `monkitx_sched_microsoft_maintenance` and setting key `runtime.channel_scheduler.task.microsoft_maintenance`.
- Top-level aggregate keys (`tokens_refreshed`, `tokens_failed`, `watches_renewed`, `watches_failed`, `reconcile_jobs_enqueued`) remain summed for full Stage 3.2B/3.2C compatibility.
- Underlying `GoogleEmailOAuthService`, `MicrosoftEmailOAuthService`, `GmailAdapter`, and `MicrosoftEmailAdapter` token/renewal logic remain untouched (deferred to Stage 4).

---

## G. Test Results

All suites below executed **after the final code edit**:

| Suite | PASS | FAIL | BLOCKED | NOT RUN | Notes |
|---|---|---|---|---|---|---|
| `tests/test_phase4_scheduler_recovery.php` (Stage 3 new) | 22 | 0 | 0 | 0 | Exit `0` (executed with `channel-worker` paused for clean isolation, then restarted) |
| `tests/test_phase4_worker_scheduler_reliability.php` (Stage 2) | 34 | 0 | 0 | 0 | Exit `0` (`channel-worker` paused during standalone daemon/heartbeat checks, then restarted) |
| `tests/test_phase1_whatsapp_security.php` | 24 | 0 | 0 | 0 | Exit `0` |
| `tests/test_phase2_lead_capture_forms.php` | 15 | 0 | 0 | 0 | Exit `0` |
| `tests/test_phase3_security_hardening.php` (`TEST_BASE_URL=http://nginx:8080`) | 12 | 0 | 0 | 0 | Exit `0` |
| `tests/test_stage1_multichannel_foundation.php` | 46 | 0 | 0 | 0 | Exit `0` (`channel-worker` paused for isolated daemon checks, then restarted) |
| `tests/test_stage1_runtime_acceptance.php` | 24 | 0 | 0 | 0 | Exit `0` (`channel-worker` paused for isolated daemon checks, then restarted) |
| `tests/test_stage3_1_2_telegram_webhook.php` | 8 | 0 | 0 | 0 | Exit `0` |
| `tests/test_stage2_instagram_direct.php` | 29 | 0 | 1 | 0 | Exit `0` (`Check 2 BLOCKED`: `Meta rejected credentials (Invalid Client ID)`) |
| `tests/test_stage3_1_facebook_messenger.php` | 30 | 0 | 1 | 0 | Exit `0` (`Check 2 BLOCKED`: `Meta rejected credentials (Invalid Client ID)`) |
| `tests/test_stage3_1_1_remediation.php` | 32 | 0 | 0 | 0 | Exit `0` |
| `tests/test_omnichannel_suite.js` | 20 | 0 | 0 | 0 | Exit `0` (temporary Pro test tenant cleaned up afterward) |
| `tests/test_stage3_2b_gmail.php` (extra email maintenance verify) | 30 | 0 | 1 | 0 | Exit `0` (`Check 2 BLOCKED`: `GOOGLE_GMAIL_*` not configured in `.env`) |
| `tests/test_stage3_2c_microsoft_email.php` (extra email maintenance verify) | 23 | 0 | 1 | 0 | Exit `0` (`Check 2 BLOCKED`: `MS_GRAPH_*` not configured in `.env`) |
| **Total (14 suites)** | **349** | **0** | **4** | **0** | Zero failures across all 14 executed suites |

---

## H. Docker Verification

- `docker compose -f D:\projects\ai-chatbot\docker-compose.yml config --quiet`: Exit `0`.
- `docker compose ps`: `ai-chatbot-channel-worker-1` (`Up ... (healthy)`), `ai-chatbot-mysql-1` (`healthy`), `ai-chatbot-redis-1` (`healthy`), `ai-chatbot-php-1`, `ai-chatbot-nginx-1`, `ai-chatbot-qdrant-1`, and `ai-chatbot-ollama-1` all running cleanly.
- `docker compose stop channel-worker`: Exited cleanly with `Status=exited ExitCode=0`; all 6 advisory locks verified free (`IS_FREE_LOCK(...) = 1`); all 4 scheduler telemetry keys persisted intact across container stop, simulated Redis outage (`REDIS_PORT=16379`), and restart.
- `/api/health.php` after restart: `worker_alive: true`, `redis_status: healthy`, `heartbeat_source: redis`, `chan_worker_*` active.

---

## I. Database Baseline

Snapshot verified after all test runs and restarts (`temp_s3_orgs=0`, `temp_s3_users=0`):

| Table / Counter | Stage 2 Baseline | Stage 3 Post-Verify | Notes |
|---|---:|---:|---|
| `channel_jobs` | 36 | 36 | Unchanged |
| `channel_webhook_events` | 36 | 36 | Unchanged |
| `channel_oauth_states` | 0 | 0 | Unchanged |
| `channel_email_mailboxes` | 0 | 0 | Unchanged |
| `channel_integrations` | 14 | 14 | Unchanged |
| `lead_forms` | 4 | 4 | Unchanged |
| `leads` | 41 | 41 | Unchanged |
| `scheduled_deletion_queue` | 87 (`queued`) | 87 (`queued`) | Pre-existing overdue rows preserved by safety gate |
| `system_settings` | 56 | 60 | Expected `+4` rows: `runtime.channel_scheduler.task.{recovery_sweep,gmail_maintenance,microsoft_maintenance,scheduled_deletion_purge}` (`sched_keys=4`) alongside existing `runtime.channel_worker.heartbeat` |

---

## J. Remaining Limitations

- **Live External Provider Credentials (`BLOCKED` in `.env`):** Meta live checks (`Invalid Client ID`), Google Gmail OAuth/PubSub (`GOOGLE_GMAIL_*` unset), and Microsoft 365 Entra/Graph (`MS_GRAPH_*` unset) remain blocked for live provider runs without valid staging credentials.
- **Pre-Existing `scheduled_deletion_queue` Backlog:** 87 overdue local queue rows exist from Dec 6–10, 2026; automatic un-scoped execution in `channel-worker` is intentionally gated behind `APP_ENV=production` or `SCHEDULED_DELETION_AUTOPURGE=true` and should be reviewed by an admin before enabling auto-purge on non-production databases.
- **Deferred to Stage 4:** `GoogleEmailOAuthService` & `MicrosoftEmailOAuthService` lock-timeout contention guard, centralized `OAUTH_REFRESH_BUFFER_SECONDS`, transient OAuth refresh cooldown, and per-mailbox Gmail/Microsoft push renewal locking/cooldown (`G5`, `G6`).
- **Deferred to Stage 5:** `/api/health.php` extended `degraded`/`unavailable` status exposure for scheduler/OAuth/renewal telemetry (`G7`) and admin monitoring views.

---

## K. Final Recommendation

**Classification: READY FOR CONTROLLED STAGING**

Stage 3 (`G4`) satisfies all requirements: persistent per-task UTC telemetry in `system_settings`, accurate UTC next-run cadence, missed-run coalescing with single execution under MySQL advisory locks, independent bounded exponential backoff & permanent-error halting, full Gmail/Microsoft separation, safe hourly `scheduled_deletion_purge` integration, clean Docker worker restarts, intact database baselines, `22/22` Stage 3 checks passing, and zero regressions across all 13 additional regression suites (`349` total passes, `0` failures, `4` pre-existing credential blocks). Live provider token/renewal stress and monitoring UI (`G5`/`G6`/`G7`) remain out of scope until Stage 4 and Stage 5 approval.

**Stopping here per Stage 3 boundary rules and awaiting explicit user approval before Stage 4.**
