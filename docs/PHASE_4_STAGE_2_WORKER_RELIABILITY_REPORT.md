# Phase 4 — Stage 2: Worker Lifecycle & Job Reliability Report

**Project:** Monk IT X AI Chatbot SaaS  
**Repository:** `D:\projects\ai-chatbot`  
**Scope Executed:** Stage 2 (`G1`, `G2`, and directly related `G3` remediation only)  
**Verification Date:** `2026-12-17` (UTC)

---

## 1. Initial Git Status

Before Stage 2 edits began, `git status --short` showed:
- `M docs/PHASE_3_SECURITY_HARDENING_REPORT.md`
- `?? docs/PHASE_4_BACKGROUND_WORKER_SCHEDULER_AUDIT.md`

All pre-existing work, `.env`, `.env.example`, `admin/`, `/admcp`, database schema, and data volumes were preserved without resets, stashes, or reverts.

After Stage 2 completion, `git status --short` contains:
- `M app/Database/Database.php`
- `M app/Services/Channels/ChannelPipelineService.php`
- `M app/Services/Channels/ChannelQueueService.php`
- `M app/Services/Channels/ChannelWebhookEventService.php`
- `M docker-compose.yml`
- `M docker/php/Dockerfile`
- `M docs/PHASE_3_SECURITY_HARDENING_REPORT.md` (pre-existing)
- `M scripts/channel_worker.php`
- `?? app/Services/Channels/ChannelErrorSanitizer.php`
- `?? app/Services/Channels/PermanentChannelException.php`
- `?? docs/PHASE_4_BACKGROUND_WORKER_SCHEDULER_AUDIT.md` (Stage 1)
- `?? docs/PHASE_4_STAGE_2_WORKER_RELIABILITY_REPORT.md` (Stage 2 deliverable)
- `?? tests/test_phase4_worker_scheduler_reliability.php`

---

## 2. Existing Worker Architecture

Before Stage 2 remediation:
- `docker-compose.yml` started `nginx`, `php` (`php-fpm -F`), `mysql`, `qdrant`, `ollama`, and `redis`, with no automatic container running `scripts/channel_worker.php`.
- `scripts/channel_worker.php` supported `--once`, `--job-id=`, `--max-jobs=`, `--worker-id=`, and `--mysql-fallback-only`, looping over `ChannelQueueService::reserveNext()`, invoking `ChannelPipelineService::executeJob()`, resetting `RedisService::resetCircuit()` every 10 seconds, and invoking `ChannelMaintenanceService::runDueTasks()` every 60 seconds.
- `ChannelQueueService` used Redis list `monkitx:queue:channels` with MySQL `channel_jobs` atomic claims (`claimById()`), deduplication (`dedup_key`), stale lock recovery (`STUCK_LOCK_MINUTES = 5`), and exponential retry backoff (`markFailedOrRetry()`).

---

## 3. G1 / G2 / G3 Root Causes

1. **G1 (No Automatic Persistent Worker):** `docker-compose.yml` lacked a dedicated persistent `channel-worker` service and health dependencies on `mysql`/`redis`. Furthermore, `docker/php/Dockerfile` lacked the PHP `pcntl` extension, causing PID 1 CLI workers to ignore `SIGTERM` during `docker compose stop`, timing out after `stop_grace_period: 30s` with exit code `137` rather than running graceful shutdown cleanup.
2. **G2 (No Singleton Lock & Redis-Only Heartbeat):** Multiple `--daemon` worker instances could run concurrently without coordination. Heartbeat writes (`monkitx:worker:channels:alive`) went only to Redis, so a Redis outage caused `ChannelQueueService::isWorkerAlive()` and `/api/health.php` to report `worker_alive: false` even while the MySQL-fallback worker continued running, causing webhooks to spawn redundant ad-hoc CLI subprocesses.
3. **G3 (PDO Reconnect Gap, Unclassified Permanent Failures & Unsanitized Error Persistence):**
   - Long-running worker poll loops did not detect or recover from MySQL connection loss (`2006`/`2013`/`08S01`) or guard against mid-transaction uncertainty.
   - Structural/permanent errors (unsupported `channel_type`/`job_type`, missing integration/conversation, missing inbound `sender_id`) threw generic exceptions caught by `markFailedOrRetry()`, burning retry budget with backoff delays instead of failing permanently on attempt `1`.
   - Raw exception messages containing tokens, credentials, URL query parameters, or DSN passwords could be written unredacted into `channel_jobs.error_message` and `channel_webhook_events.error_message`.

---

## 4. Files Changed and Reasons

| File | Change | Reason |
|---|---|---|
| [docker/php/Dockerfile](file:///d:/projects/ai-chatbot/docker/php/Dockerfile) | Added `pcntl` to `docker-php-ext-install` | Enable `pcntl_async_signals(true)` and `SIGTERM`/`SIGINT` handling in CLI PID 1 (`channel-worker`) so `docker compose stop` exits cleanly with code `0` in `< 1s` instead of timing out at `137`. |
| [docker-compose.yml](file:///d:/projects/ai-chatbot/docker-compose.yml) | Added `healthcheck` to `mysql` & `redis`; added `channel-worker` service | Run `php /var/www/html/scripts/channel_worker.php` automatically with `restart: unless-stopped`, `stop_signal: SIGTERM`, `stop_grace_period: 30s`, health-gated startup, and `ChannelQueueService::isWorkerAlive()` healthcheck. |
| [app/Database/Database.php](file:///d:/projects/ai-chatbot/app/Database/Database.php) | Added `resetConnection()`, `createFreshConnection()`, `connectWithRetry()`, `isConnectionLoss()`, private `openPdoConnection()` with UTC `+00:00` | Support clean PDO reconnect recovery with bounded retry and isolated MySQL sessions for singleton advisory locks. |
| [app/Services/Channels/PermanentChannelException.php](file:///d:/projects/ai-chatbot/app/Services/Channels/PermanentChannelException.php) | New exception class extending `\RuntimeException` | Separate permanent non-retryable structural/configuration errors from transient errors. |
| [app/Services/Channels/ChannelErrorSanitizer.php](file:///d:/projects/ai-chatbot/app/Services/Channels/ChannelErrorSanitizer.php) | New centralized error redactor (`sanitize()`) | Scrub Bearer/Basic headers, Telegram `/bot<TOKEN>/` URL paths, `X-Telegram-Bot-Api-Secret-Token`, URL `user:pass@`, query secrets, JSON/kv credentials, prefixed tokens (`EAAB`/`ya29.`/`sk_`/`xoxb-`/`ghp_`/`enc:v1:`), DSN passwords, and explicit secrets before persistence/logging. |
| [app/Services/Channels/ChannelWebhookEventService.php](file:///d:/projects/ai-chatbot/app/Services/Channels/ChannelWebhookEventService.php) | Updated `markFailed()` to pass `$errorMessage` through `ChannelErrorSanitizer::sanitize()` | Prevent secret/credential leakage in `channel_webhook_events.error_message`. |
| [app/Services/Channels/ChannelQueueService.php](file:///d:/projects/ai-chatbot/app/Services/Channels/ChannelQueueService.php) | Added daemon singleton advisory lock helpers (`DAEMON_SINGLETON_LOCK`), dual Redis + MySQL `system_settings` heartbeat (`runtime.channel_worker.heartbeat`), ownership-scoped cleanup, `markFailedPermanently()`, sanitized `markFailedOrRetry()` / Redis fallback logs, and `mysql_fallback_active` / `heartbeat_source` health fields | Enforce single-daemon execution, maintain accurate worker liveness during Redis outages, support immediate permanent failures, and keep error persistence secret-safe. |
| [app/Services/Channels/ChannelPipelineService.php](file:///d:/projects/ai-chatbot/app/Services/Channels/ChannelPipelineService.php) | Raised `PermanentChannelException` for unsupported `channel_type`/`job_type`, missing `sender_id`, invalid org/bot mapping, missing active integration/mailbox, and missing outbound `conversation`; sanitized delivery error strings; preserved non-retryable `dispatchOutboundReply()` return contract for terminal 24h policy checks | Stop useless retries on permanent configuration/payload errors while preserving existing Stage 3.1/3.1.1 terminal delivery contracts. |
| [scripts/channel_worker.php](file:///d:/projects/ai-chatbot/scripts/channel_worker.php) | Added startup `Database::connectWithRetry()` backoff, daemon singleton lock (`exit(2)` when held), ownership-scoped shutdown cleanup, immediate initial + 10s heartbeat & lock verification, `PermanentChannelException` -> `markFailedPermanently()`, poll-loop DB reconnect backoff, and `inTransaction()` uncertainty guard | Guarantee reliable daemon lifecycle, duplicate prevention, safe DB reconnects, and safe handling of permanent vs mid-transaction failures. |
| [tests/test_phase4_worker_scheduler_reliability.php](file:///d:/projects/ai-chatbot/tests/test_phase4_worker_scheduler_reliability.php) | New Stage 2 verification suite (34 checks) | Verify G1/G2/G3 behavior end-to-end inside Docker without modifying production data. |

---

## 5. Docker Compose Worker Configuration

- Service `channel-worker` in [docker-compose.yml](file:///d:/projects/ai-chatbot/docker-compose.yml) builds from `docker/php/Dockerfile`, sets `working_dir: /var/www/html`, executes `["php", "/var/www/html/scripts/channel_worker.php"]`, mounts `.` and `docker/php/php.ini`, loads `.env` (`required: false`), and depends on `mysql` (`condition: service_healthy`) and `redis` (`condition: service_healthy`).
- Lifecycle settings: `restart: unless-stopped`, `stop_signal: SIGTERM`, `stop_grace_period: 30s`, healthcheck polling `ChannelQueueService::isWorkerAlive()` every `15s` (timeout `5s`, retries `3`, `start_period: 15s`).
- Live container verification results:
  - `docker compose up -d`: `ai-chatbot-mysql-1`, `ai-chatbot-redis-1`, and `ai-chatbot-channel-worker-1` reached `healthy`.
  - Duplicate daemon startup (`docker exec ai-chatbot-php-1 php scripts/channel_worker.php --worker-id=dup_test`): rejected with `DUP_EXIT=2` and left the running container heartbeat (`chan_worker_*`) intact.
  - Graceful stop (`docker compose stop channel-worker`): stopped in `831 ms` with `Status=exited ExitCode=0`, clearing both Redis and MySQL heartbeats (`/api/health.php` reported `worker_alive: false`, `heartbeat_source: null`).
  - Restart (`docker compose start channel-worker`): recovered to `healthy` and `worker_alive: true`.
  - In-container PID 1 `SIGTERM` exit (`docker exec ai-chatbot-channel-worker-1 sh -c 'kill -TERM 1'`): Compose `unless-stopped` automatically restarted `channel-worker` to `Up 5 seconds (healthy)` with updated `started_at_utc`. (Note: Docker `docker kill -s KILL` externally marks a container manually stopped under `unless-stopped`, matching documented Docker Engine semantics.)

---

## 6. Singleton Lock Behavior

- `ChannelQueueService::acquireDaemonSingletonLock()` opens a dedicated non-persistent MySQL connection via `Database::createFreshConnection()` and acquires `SELECT GET_LOCK('monkitx_channel_worker_daemon', $wait)`. Keeping this on a separate PDO instance ensures `Database::resetConnection()` on the query connection never drops the daemon lock, while a worker crash (`SIGKILL` / process death) closes the TCP socket so MySQL releases the advisory lock immediately.
- `scripts/channel_worker.php` enforces the singleton lock in daemon mode (`!$once && $specificJobId === null`): a competing daemon fails fast with exit code `2` and does **not** clear the active owner's heartbeat.
- One-shot CLI executions (`--once`, `--max-jobs=`, `--job-id=`, `--mysql-fallback-only --once`) do not acquire the daemon lock so targeted job execution and diagnostics continue uninterrupted.
- Every 10s heartbeat tick invokes `verifyDaemonSingletonLock(true)`, checking `IS_USED_LOCK('monkitx_channel_worker_daemon') = CONNECTION_ID()`, recovering across transient lock-connection loss only if the lock is unowned, and exiting cleanly if lock ownership is lost.

---

## 7. Dual Heartbeat Implementation

- `ChannelQueueService::writeWorkerHeartbeat()` writes JSON metadata (`worker_id`, `host`, `pid`, `status`, `mode`, `started_at_utc`, `last_heartbeat_utc`, `ts`, `iso`, `expires_at_ts`, `expires_at_utc`) both to Redis key `monkitx:worker:channels:alive` (TTL `30s`) and via `INSERT ... ON DUPLICATE KEY UPDATE` to MySQL `system_settings` (`setting_key = 'runtime.channel_worker.heartbeat'`, `group_name = 'runtime'`). Writing directly via PDO bypasses `SystemSettingsService` 30-second cache lag.
- `ChannelQueueService::readWorkerHeartbeat()` checks Redis first and transparently falls back to `system_settings` when Redis is unconfigured or unavailable, validating `expires_at_ts > time()` before returning alive state.
- `ChannelQueueService::getHealthStats()` now includes `mysql_fallback_active` and `heartbeat_source` (`'redis'`, `'mysql_fallback'`, or `null`), allowing `/api/health.php` and `isWorkerAlive()` to report `worker_alive: true` during Redis outages.
- `clearWorkerHeartbeat($pdo, $onlyWorkerId)` verifies `worker_id` ownership before deleting Redis/MySQL heartbeats so an exiting duplicate or stale process never clears a live daemon's heartbeat.

---

## 8. PDO Recovery Behavior

- `Database::isConnectionLoss(Throwable $e)` walks exception chains and matches MySQL driver loss codes (`2006`, `2013`, `2055`, `4031`), SQLSTATE classes (`08S01`, `08001`, `08004`, `08007` via `getCode()`, `errorInfo[0]`, or `SQLSTATE[...]` message text), and socket-drop messages (`server has gone away`, `lost connection to mysql server`, `communication link failure`, `broken pipe`, etc.), while returning `false` for normal SQL errors (`42S22`, `23000`).
- `Database::connectWithRetry()` resets broken shared handles and retries connection establishment with bounded exponential backoff, setting `SET time_zone = '+00:00'` on every new connection.
- Inside `scripts/channel_worker.php`:
  - Startup retries DB connections with bounded exponential backoff before claiming the singleton lock.
  - Poll-loop connection losses call `Database::resetConnection()` and apply bounded exponential backoff (`1s`..`15s`).
  - Job-execution connection losses inspect `$pdo->inTransaction()`: if an active transaction was open on disconnect (`$wasInTx === true`), the worker reconnects and calls `markFailedPermanently()` with an uncertain-transaction error rather than leaving the job in `running` where stale-lock recovery (`> 5m`) would blindly replay potentially committed work.

---

## 9. Permanent / Transient Failure Classification

- `PermanentChannelException` triggers `ChannelQueueService::markFailedPermanently()`, immediately setting `status = 'failed'`, clearing `locked_at` and `locked_by`, storing the sanitized error in `channel_jobs.error_message`, and marking any associated `channel_webhook_events` row `failed` without consuming remaining retries.
- Verified permanent triggers: unsupported or missing `channel_type`, unsupported `job_type`, missing inbound `sender_id`, invalid org/bot mapping, missing active channel integration/mailbox, and missing conversation on `outbound_delivery`.
- Transient failures and `RetryableChannelException` continue through `ChannelQueueService::markFailedOrRetry()` with exponential UTC backoff until `attempts >= max_attempts`.
- Terminal policy/provider returns inside `ChannelPipelineService::dispatchOutboundReply()` (such as Messenger/Instagram 24-hour window blocks with `retryable: false`) continue returning their terminal array cleanly so direct `executeJob()` callers (Stage 3.1.1 B8) remain compatible without retries.

---

## 10. Error Sanitization Behavior

- `ChannelErrorSanitizer::sanitize()` scrubs sensitive material before persisting errors to `channel_jobs.error_message`, `channel_webhook_events.error_message`, Redis fallback logs, and worker `STDERR` output:
  - Explicit secrets passed in `$explicitSecrets` (plain and URL-encoded variants)
  - `Authorization: Bearer/Basic/Token ...` and standalone `Bearer ...` tokens
  - `X-Telegram-Bot-Api-Secret-Token` headers
  - Telegram URL token paths `/bot<TOKEN>/`
  - Credential-bearing URLs (`scheme://user:pass@host`) and secret query params (`access_token`, `bot_token`, `secret_token`, `verify_token`, `webhook_secret`, `api_key`, etc.)
  - JSON/key-value credential pairs, prefixed provider tokens (`EAAB...`, `EAAG...`, `ya29....`, `mk_live_...`, `sk_live_...`, `xoxb-...`, `ghp_...`), encrypted envelopes (`enc:v1:...`), and PDO DSN `password=...` attributes
- Collapses control characters/whitespace and truncates safely to column length (`1000` chars).

---

## 11. Retention Policy Inspection and Decision

- Inspected `app/Config/SystemSettingsRegistry.php` (`874-888`, `1340-1375`) and `app/Services/SystemSettingsService.php` (`1278-1323`).
- Existing retention settings (`webhook_retention_days = 30`, `data_retention_days = 365`, `audit_retention_days = 365`) govern only `webhook_deliveries` and `rate_limits`.
- **No approved retention policy exists for `channel_jobs`, `channel_webhook_events`, or `channel_oauth_states`.**
- Per Stage 2 safety rules, **zero deletion/pruning code was added** for those three tables. Automated test #34 confirms zero pre-existing rows were deleted.

---

## 12. Automated Tests and Exact Results

Command executed after final code edit:  
`docker exec ai-chatbot-php-1 php -d display_errors=1 tests/test_phase4_worker_scheduler_reliability.php` (with `channel-worker` temporarily stopped for standalone singleton/heartbeat assertions and restarted immediately after; live `channel-worker` duplicate-daemon rejection `DUP_EXIT=2` verified separately while running).

- **Checks Passed:** `34/34` (`0` failed, exit code `0`):
  - **Checks 1–7:** Singleton lock acquisition, competing-session lock rejection, duplicate daemon `exit=2` without clearing active heartbeat, `SIGTERM` clean exit (`0`) + lock/heartbeat release, `SIGKILL` MySQL lock auto-release, and one-shot `--once --mysql-fallback-only` compatibility.
  - **Checks 8–15:** Dual Redis + `system_settings` (`runtime`) heartbeat storage, alive state during Redis outage (`heartbeat_source=mysql_fallback`, `mysql_fallback_active=true`), expired MySQL heartbeat rejection, ownership-scoped cleanup, and `/api/health.php` `200` contract.
  - **Checks 16–25:** `isConnectionLoss()` accuracy (`2006`, `2013`, `08S01` true; `42S22`, `23000` false), UTC `+00:00` session timezone, isolated `createFreshConnection()`, live connection kill + `connectWithRetry()` recovery, and `inTransaction()` uncertainty guard.
  - **Checks 26–31:** Permanent job failures on attempt `1` (unsupported `channel_type`, unsupported `job_type`, missing active integration, missing outbound conversation), transient retry backoff exhaustion, and MySQL fallback `dedup_key` idempotency during Redis outage.
  - **Checks 32–33:** Secret redaction across all secret patterns in `ChannelErrorSanitizer` and persisted `channel_jobs.error_message` / `channel_webhook_events.error_message`.
  - **Check 34:** Retention safeguard verifying zero rows deleted from `channel_jobs`, `channel_webhook_events`, or `channel_oauth_states`.

---

## 13. Regression Results

All 10 existing regression suites ran **after the final edit** cleanly inside `ai-chatbot-php-1` (plus host `node` for the JS suite), with `channel-worker` paused only during isolated Stage 1 daemon/heartbeat checks and restarted immediately afterward:

| Suite | Result | Notes |
|---|---|---|
| `tests/test_phase1_whatsapp_security.php` | `24 PASS, 0 FAIL` | Exit `0` |
| `tests/test_phase2_lead_capture_forms.php` | `15 PASS, 0 FAIL` | Exit `0` |
| `tests/test_phase3_security_hardening.php` (`TEST_BASE_URL=http://nginx:8080`) | `12 PASS, 0 FAIL` | Exit `0` |
| `tests/test_stage1_multichannel_foundation.php` | `46 PASS, 0 FAIL` | Exit `0` (`channel-worker` paused for isolated daemon/heartbeat checks, then restarted) |
| `tests/test_stage1_runtime_acceptance.php` | `24 PASS, 0 FAIL` | Exit `0` (`channel-worker` paused for isolated daemon/heartbeat checks, then restarted) |
| `tests/test_stage3_1_2_telegram_webhook.php` | `8 PASS, 0 FAIL` | Exit `0` |
| `tests/test_stage2_instagram_direct.php` | `29 PASS, 0 FAIL, 1 BLOCKED` | Exit `0` (`Check 2 BLOCKED`: `Meta rejected credentials (Invalid Client ID)`) |
| `tests/test_stage3_1_facebook_messenger.php` | `30 PASS, 0 FAIL, 1 BLOCKED` | Exit `0` (`Check 2 BLOCKED`: `Meta rejected credentials (Invalid Client ID)`) |
| `tests/test_stage3_1_1_remediation.php` | `32 PASS, 0 FAIL` | Exit `0` |
| `tests/test_omnichannel_suite.js` | `20 PASS, 0 FAIL` | Exit `0` (executed against temporary Pro test tenant; tenant cleaned up afterward) |

---

## 14. Database Record Counts

Post-verification snapshot (`temp_omni_orgs=0`, `temp_omni_users=0`, zero test artifacts retained):

- `channel_jobs`: `36` (unchanged from baseline `36`)
- `channel_webhook_events`: `36` (unchanged from baseline `36`)
- `channel_oauth_states`: `0` (unchanged from baseline `0`)
- `channel_email_mailboxes`: `0` (unchanged from baseline `0`)
- `channel_integrations`: `14` (unchanged from baseline `14`)
- `lead_forms`: `4` (unchanged from baseline `4`)
- `leads`: `41` (unchanged from baseline `41`)
- `system_settings`: `56` (`55` baseline rows + `1` active `runtime.channel_worker.heartbeat` row owned by the running `channel-worker` container)

---

## 15. Existing Functionality Preserved

- Website Chat (`chat.php` + SSE `chat-stream.php`), WhatsApp, Telegram, Instagram Direct, and Facebook Messenger webhooks, queues, RAG responses, human handover, return to AI, and Lead Capture Forms remain intact (`10/10` regression suites passing aside from the 2 pre-existing Meta credential live checks).
- Document ingestion queue isolation (`monkitx:queue:documents` via `scripts/redis_worker.php`) remains unaffected.
- `admin/`, `/admcp`, `.env`, and `.env.example` were untouched.
- Zero Stage 3 (`G4`), Stage 4 (`G5`/`G6`), or Stage 5 (`G7` redesign) changes were introduced.

---

## 16. Remaining Limitations and Manual Actions

- **Meta Live OAuth / Staging Checks (`BLOCKED`):** Live Meta checks (`Check 2` in Instagram and Messenger suites) remain blocked in local dev because configured `META_APP_ID` is rejected (`Invalid Client ID`) without valid live Meta App credentials and a public HTTPS URL.
- **Unresolved Future Stages (Out of Stage 2 Scope):**
  - `G4` Scheduler telemetry persistence (`last_run_at`, `next_run_at`, task cooldown backoff) and `AdminLifecycleService::purgeDueDeletions()` scheduling belong to **Stage 3**.
  - `G5` / `G6` OAuth refresh lock timeout handling and email push subscription renewal locking/backoff belong to **Stage 4**.
  - `G7` Extended health dashboard/API status modeling (`degraded` vs `unavailable`, scheduler/OAuth telemetry) belongs to **Stage 5**.
- **Retention Policy Approval Needed:** Before implementing cleanup for `channel_jobs`, `channel_webhook_events`, or `channel_oauth_states`, explicit retention periods should be approved and added to `SystemSettingsRegistry`.

---

## 17. Final Stage 2 Acceptance Recommendation

**RECOMMENDATION: ACCEPT STAGE 2 (G1, G2, AND G3 REMEDIATION COMPLETE)**

All Stage 2 deliverables (`docker-compose.yml` persistent `channel-worker`, `pcntl` graceful `SIGTERM` handling, MySQL singleton daemon lock, dual Redis + `system_settings` heartbeat fallback, PDO reconnect recovery + transaction-uncertainty guard, permanent vs transient job classification, and centralized secret-safe error sanitization) are implemented, verified with `34/34` Stage 2 tests passing, `10/10` regression suites passing without regressions, clean container health (`ai-chatbot-channel-worker-1` `healthy`), and intact baseline database counts.

Stopping here as required by Stage 2 scope rules and awaiting explicit user approval before Stage 3 (`Scheduler & Recovery`).
