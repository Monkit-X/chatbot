# Phase 4 — Stage 1: Background Worker & Scheduler Reliability Audit

**Project:** Monk IT X AI Chatbot SaaS  
**Repository:** `D:\projects\ai-chatbot`  
**Stage:** Stage 1 (Read-Only Audit & Implementation Plan — Approval Required Before Stage 2)

---

## 1. Initial Git Status & Live Environment Snapshot

- **`git status --short`:** `M docs/PHASE_3_SECURITY_HARDENING_REPORT.md` (clean baseline; zero source edits made during Stage 1 audit).
- **Database Baseline Counts:** `channel_jobs = 36`, `channel_webhook_events = 36`, `channel_oauth_states = 0`, `channel_email_mailboxes = 0`, `channel_integrations = 14`.
- **Running Processes (`ai-chatbot-php-1`):** Only `php-fpm` worker processes (`php-fpm` x3) were running; **no** persistent `channel_worker.php`, `channel_maintenance.php`, `redis_worker.php`, or `purge_scheduled_deletions.php` daemon is active.

---

## 2. Already-Working Functionality (Preserve — Do Not Rewrite)

1. **Worker Entry Point (`scripts/channel_worker.php`):**
   - Supports `--once`, `--job-id=`, `--max-jobs=`, `--worker-id=`, and `--mysql-fallback-only`.
   - Implements `pcntl_async_signals` + `SIGTERM`/`SIGINT` graceful stop flags and shutdown heartbeat cleanup.
   - Calls `RedisService::resetCircuit()` every 10s so long-lived daemons recover cleanly after transient Redis outages.
   - Calls `ChannelMaintenanceService::runDueTasks($pdo)` every 60s under MySQL advisory lock `monkitx_channel_maint_lock` and polls `ChannelQueueService::reserveNext()`.
2. **Idempotent Queue, Atomic Claim & Backoff (`ChannelQueueService.php`, `ChannelWebhookEventService.php`):**
   - `INSERT IGNORE` on `dedup_key` prevents duplicate enqueues; `channel_webhook_events` enforces `(organization_id, channel_type, provider_event_id)` uniqueness.
   - `claimById()` performs an atomic conditional `UPDATE` setting `status="running"`, `locked_at=UTC_TIMESTAMP()`, `locked_by`, `attempts=attempts+1`, preventing concurrent claims and recovering locks older than `STUCK_LOCK_MINUTES = 5`.
   - `markFailedOrRetry()` enforces UTC exponential backoff (`15 * 2^(attempts-1)` capped at `1800s`, or `RetryableChannelException::$retryAfterSeconds` capped `1..3600s`) until `attempts >= max_attempts` -> `status = "failed"`.
   - Dual Redis + MySQL fallback verified end-to-end (`24/24` in `tests/test_stage1_runtime_acceptance.php`, including `#7`, `#12`, `#18`, `#19`).
3. **OAuth Refresh & Email Watch/Subscription Logic (`GoogleEmailOAuthService.php`, `MicrosoftEmailOAuthService.php`, `GmailAdapter.php`, `MicrosoftEmailAdapter.php`):**
   - Advisory-locked OAuth refresh (`gm_refresh_{id}`, `ms_refresh_{id}`) re-reads integration state, preserves refresh tokens, updates encrypted credentials, and marks `invalid_grant`/`consent_required`/`401`/AADSTS errors as `token_expired`.
   - Proactive Gmail `watch` (`<= 36h`) and MS Graph `/subscriptions` (`<= 24h`, `PATCH` with `404`/`410` auto-recreate) renewal methods are implemented.

---

## 3. Confirmed Reliability Gaps & Root Causes

| # | Scope | Finding & Exact Location | Root Cause | Impact |
|---|---|---|---|---|
| **G1** | Scope A, C | **No Automatic Persistent Worker Service in `docker-compose.yml`** (`docker-compose.yml:1-68`) | `docker-compose.yml` runs only `nginx`, `php` (`php-fpm -F`), `mysql`, `qdrant`, `ollama`, `redis`. Zero container starts `scripts/channel_worker.php` or `scripts/channel_maintenance.php` automatically. | No continuous daemon exists for delayed retries (`available_at`), stuck-job recovery, scheduled OAuth refresh, or webhook renewal; webhooks spawn ad-hoc CLI processes. |
| **G2** | Scope A | **Redis-Only Worker Heartbeat & No Daemon Singleton Guard** (`ChannelQueueService.php:327-394`, `scripts/channel_worker.php`) | `writeWorkerHeartbeat()` and `isWorkerAlive()` read/write ONLY Redis key `monkitx:worker:channels:alive`. Also two `--daemon` processes can start simultaneously without a daemon instance lock. | During a Redis outage, a running MySQL-fallback worker falsely appears offline (`worker_alive: false`) in `/api/health.php`, and HTTP webhooks spawn duplicate `--once --job-id=` workers unnecessarily. |
| **G3** | Scope B | **Permanent Failures Waste Retries, Unscrubbed Error Strings & No Job Retention Purge** (`scripts/channel_worker.php:103-122`, `ChannelQueueService.php:275`, `ChannelPipelineService.php:610-750`) | All `Throwable` errors inside `channel_worker.php` go to `markFailedOrRetry()` (burning 3 retries on missing integration/conversation errors); `$e->getMessage()` is stored un-redacted in `channel_jobs.error_message` / `STDERR`; PDO lost-connection in daemon loop isn't explicitly reset; no maintenance task prunes old completed/expired rows (`channel_jobs`, `channel_webhook_events`, `channel_oauth_states`). | Wasted retry delays, potential SQL/secret leakage in failure strings, stale PDO handle risk in long-running workers, and unbounded table growth. |
| **G4** | Scope C | **Scheduler Lacks State Tracking, Missed-Run Recovery & Cooldown Backoff** (`ChannelMaintenanceService.php:24-205`, `scripts/channel_maintenance.php`) | `runDueTasks()` returns `$stats` only to stdout and persists zero `last_run_at`, `next_run_at`, `last_status`, or `last_error` telemetry; failing tasks retry every 60s with zero backoff; expired `channel_oauth_states` and scheduled `AdminLifecycleService::purgeDueDeletions()` are not run automatically by the maintenance loop. | Operators cannot see scheduler health/history, restart missed-window recovery isn't observable, and transient API errors hammer providers every minute. |
| **G5** | Scope D | **OAuth Refresh Lock Timeout Race & Inconsistent Buffer** (`GoogleEmailOAuthService.php:232-261, 325`, `MicrosoftEmailOAuthService.php:284-312, 382`) | If `SELECT GET_LOCK(..., 5)` returns `0` (timeout because sibling worker still holds the lock), `refreshAccessToken()` **continues anyway** into the HTTP `POST /token` request instead of deferring/aborting! Moreover, `mock_`/`test_` tokens bypass lock/expiry checks (`lines 232, 284`), refresh buffers vary (`120s` / `180s` / `600s` / `900s`) without config, and `$errDesc` isn't scrubbed. | Lock contention can trigger concurrent refresh-token exchanges and revoke rotating refresh tokens; transient errors retry every 60s without cooldown. |
| **G6** | Scope E | **Push Subscription Renewal Lacks Concurrency Lock & Backoff** (`GmailAdapter.php:510-563`, `MicrosoftEmailAdapter.php:471-553`, `ChannelMaintenanceService.php:83-154`) | `renewPushSubscription()` acquires NO per-mailbox advisory lock (`gm_watch_{id}` / `ms_sub_{id}`), shares mixed counters (`watches_renewed`/`watches_failed`), sets no retry cooldown on failures (retrying every 60s), and does not clearly distinguish already-expired subscriptions vs unconfigured env. | Concurrent cron/worker/manual renewal paths can race and overwrite Microsoft `clientState_hash` or duplicate subscriptions; provider outages hammer `/watch` or `/subscriptions` every minute. |
| **G7** | Scope F | **`/api/health.php` Misses Worker/Scheduler/OAuth/Renewal Health & True Degraded Semantics** (`public/api/health.php:105-167`, `ChannelQueueService.php:361-394`) | `/api/health.php` reports HTTP `200` `status: "healthy"` even when Redis is `unavailable`, `worker_alive === false`, `failed > 0`, `stuck > 0` (`<= 20`), or OAuth/renewals are failing; `automation_queue` still queries `NOW()` instead of `UTC_TIMESTAMP()`; zero visibility into scheduler runs, Redis fallback state, OAuth failures, or subscription renewal failures. | Monitoring cannot distinguish `healthy` vs `degraded` vs `unavailable` states without inspecting raw DB tables. |

---

## 4. Schema & Zero-Migration Verification

Inspected `system_settings` (`id`, `setting_key` `VARCHAR(100) UNIQUE`, `setting_value` `TEXT`, `is_encrypted`, `group_name`, `updated_at`) along with `049_multichannel_foundation.sql` and `051_email_ai_assistant.sql`:
- **Zero schema migrations are required.** `system_settings` cleanly stores persistent JSON runtime telemetry (`channel_worker_heartbeat`, `channel_scheduler_state`, and per-integration/task retry cooldown metadata) using `group_name = 'runtime'` while keeping `channel_integrations`, `channel_email_mailboxes`, and `channel_jobs` schemas 100% untouched.

---

## 5. Files Potentially Requiring Changes

- `docker-compose.yml` (add `channel-worker` service using existing `php` build & `scripts/channel_worker.php`)
- `scripts/channel_worker.php`, `scripts/channel_maintenance.php`
- `app/Services/Channels/ChannelQueueService.php`
- `app/Services/Channels/ChannelPipelineService.php`
- `app/Services/Channels/ChannelMaintenanceService.php`
- `app/Services/Channels/GoogleEmailOAuthService.php`
- `app/Services/Channels/MicrosoftEmailOAuthService.php`
- `app/Services/Channels/Adapters/GmailAdapter.php`
- `app/Services/Channels/Adapters/MicrosoftEmailAdapter.php`
- `public/api/health.php`
- `tests/test_phase4_worker_scheduler_reliability.php` (new)
- `docs/PHASE_4_BACKGROUND_WORKER_SCHEDULER_REPORT.md` (Stage 5 deliverable)

---

## 6. Dependencies, Risks & Proposed Implementation Sequence

1. **Stage 2 — Worker Lifecycle & Job Reliability:** Add `channel-worker` service to `docker-compose.yml` (`restart: unless-stopped`), singleton lease/duplicate daemon guard, dual Redis + DB heartbeat fallback, PDO reconnect recovery, non-retryable vs retryable classification (`PermanentChannelException` / guard), secret/path error scrubbing, and expired/completed job retention pruning (`channel_jobs`, `channel_webhook_events`, `channel_oauth_states`).
2. **Stage 3 — Scheduler & Recovery:** Track `channel_scheduler_state` in UTC (`last_run_at`, `next_run_at`, `last_duration_ms`, `last_status`, `last_error`, task stats), prevent overlapping runs cleanly, recover missed windows after restart, integrate bounded per-task cooldown backoff + `AdminLifecycleService::purgeDueDeletions()` hourly UTC run, and split Gmail vs Microsoft counters.
3. **Stage 4 — OAuth Refresh & Webhook Renewal:** Fix `GET_LOCK` timeout fail-safe in `GoogleEmailOAuthService` / `MicrosoftEmailOAuthService`, centralize configurable refresh buffer (`OAUTH_REFRESH_BUFFER_SECONDS`), lock `mock_` paths cleanly, add per-mailbox advisory locks + cooldown backoff + expired-state classification in `GmailAdapter` / `MicrosoftEmailAdapter`, and scrub secrets from health errors.
4. **Stage 5 — Operational Monitoring, Testing, Regressions & Final Report:** Expose `healthy` / `degraded` / `unavailable` status + worker/Redis-fallback/scheduler/OAuth/renewal visibility in `ChannelQueueService::getHealthStats()` & `public/api/health.php` (`UTC_TIMESTAMP()` for `automation_queue`), create and run `tests/test_phase4_worker_scheduler_reliability.php`, re-run all 10 Phase 3 regression suites inside Docker/host, verify unchanged DB baselines, and produce `docs/PHASE_4_BACKGROUND_WORKER_SCHEDULER_REPORT.md`.

**Key Risks & Mitigations:** Keep existing Redis heartbeat key `monkitx:worker:channels:alive` format identical so `test_stage1_runtime_acceptance.php` Check `#7` continues passing; keep `/api/health.php` HTTP status `200` with `status: "degraded"` when core DB/storage are up (`503` only on core DB/storage outage) so existing health checks don't false-fail when optional daemons aren't started in isolated test runs.

---

## 7. Unresolved Dependencies & Approval Gate

- **Live External Provider Credentials (`BLOCKED` in local env):** `GOOGLE_GMAIL_*`, `GOOGLE_PUBSUB_TOPIC`, `MS_GRAPH_*`, and valid `META_APP_ID` remain unconfigured/invalid in local `.env` — OAuth token refresh and email webhook renewal tests in Stage 4/5 will use the existing isolated mock HTTP transport interfaces without sending live provider traffic or touching `.env`.
- **Approval Required:** Stopping here after Stage 1 Audit. Please approve starting **Stage 2 (Worker Lifecycle & Job Reliability)**.
