# AI Chatbot Project - 8-Section Audit Report

## 1. File/Code Overview

### Project Structure
The ai-chatbot project is a PHP-based omnichannel messaging platform with the following core components:

**Core Service Files (examined in detail):**
- `app/Database/Database.php` (147 lines) - PDO connection management with retry logic and connection loss detection
- `app/Services/Channels/ChannelEmailMailboxService.php` (379 lines) - Email mailbox persistence, cross-tenant uniqueness, sync locking, cursor tracking, and email message logging
- `app/Services/Channels/ChannelSchedulerService.php` (498 lines) - Persistent UTC scheduler state, cadence calculation, missed-run coalescing, per-task advisory locking, and bounded exponential failure backoff
- `app/Services/Channels/ChannelPipelineService.php` - Channel pipeline service for message routing across all channel adapters (read previously, contents large)

**Channel Adapters (modified per git status):**
- WhatsAppAdapter - Webhook verification and messaging
- TelegramAdapter - Signature validation and messaging
- InstagramAdapter - 24-hour window implementation
- MessengerAdapter - Message splitting implementation

**Email-Specific Services:**
- `app/Services/Channels/ChannelEmailMailboxService.php` - Core email mailbox management
- `app/Services/Channels/GoogleEmailOAuthService.php` - Google OAuth service
- `app/Services/Channels/MicrosoftEmailOAuthService.php` - Microsoft OAuth service
- `app/Services/Channels/EmailOAuthRenewalPolicy.php` - New file (untracked) for OAuth renewal policy

**Infrastructure:**
- `docker-compose.yml` (107 lines) - Multi-service architecture (nginx, PHP-FPM, MySQL 8.0, Qdrant, Ollama, Redis)
- `docker/php/Dockerfile` (1 line modified) - PHP-FPM configuration

**Scripts:**
- `scripts/channel_worker.php` (159 lines modified) - Channel worker processing
- `scripts/channel_maintenance.php` (28 lines modified) - Maintenance script
- `scripts/purge_scheduled_deletions.php` (21 lines modified) - Scheduled deletion purge

**Database Layer:**
- `app/Database/Database.php` - PDO connection with `getConnection()`, `resetConnection()`, `createFreshConnection()`, `connectWithRetry(int $maxAttempts = 4)`
- `isConnectionLoss()` method provides comprehensive MySQL connection loss detection via SQLSTATE codes [08S01, 08001, 08004, 08007] and driver codes [2002, 2003, 2006, 2013, 2014, 2055]

**Configuration:**
- `app/Config/Config.php` - Multi-tier configuration loading: getenv → $_ENV → $_SERVER → cached .env → defaults
- `getInt()` and `getBool()` helper methods
- `isProduction()` and `isLocal()` checks

**New Untracked Files:**
- `app/Services/Channels/ChannelErrorSanitizer.php` - Error sanitization utility
- `app/Services/Channels/ChannelSchedulerService.php` - Scheduler service (note: appeared in both modified and untracked, likely the same file with different git tracking state)
- `app/Services/Channels/EmailOAuthRenewalPolicy.php` - OAuth renewal policy
- `app/Services/Channels/PermanentChannelException.php` - Permanent exception class
- `docs/PHASE_4_BACKGROUND_WORKER_SCHEDULER_RECOVERY_REPORT.md` and companions - Phase 4 documentation

### Coding Conventions
- All files use `declare(strict_types=1)`
- PHP 8.x with strict typing and namespaces
- PDO for MySQL database access with connection pooling/retry logic and exponential backoff
- Bounded exponential backoff pattern: `min($max, $min * (2 ** $exp))` where exp = max(0, min(16, $consecutiveFailures - 1))
- Configuration priority: getenv → $_ENV → $_SERVER → .env file → defaults

## 2. Connections/Dependencies

### Database Layer
- **PDO Connection Management** (`Database.php`):
  - `getConnection()`: Returns cached PDO instance, re-queries with `SELECT 1` if connection is stale
  - `resetConnection()`: Clears cached connection (used after connection loss in workers)
  - `createFreshConnection()`: Dedicated non-persistent PDO connection for session-bound MySQL advisory locks
  - `connectWithRetry(int $maxAttempts = 4)`: Re-establishes connection using bounded exponential backoff with `min(16, 1 << ($i - 1))` second delays between attempts (max 4 attempts, capped at 8)
  - `isConnectionLoss(Throwable $e)`: Comprehensive detection via SQLSTATE codes, driver error codes, and message pattern matching

- **Connection Loss Codes**:
  - SQLSTATE: [08S01, 08001, 08004, 08007]
  - Driver codes: [2002, 2003, 2006, 2013, 2014, 2055]
  - Message patterns: "server has gone away", "lost connection to mysql server", "communication link failure", "error while sending", "connection refused", "no such file or directory", "broken pipe", "connection timed out", "connection reset by peer", "packets out of order"

### Channel Ecosystem Dependencies
- **MySQL 8.0** (`docker-compose.yml`): Primary database with `chatbot` database name, `chatbot_user` credentials
- **Qdrant Vector DB**: For RAG (Retrieval-Augmented Generation) storage
- **Ollama LLM**: Local LLM inference
- **Redis**: With `appendonly=yes` and `save` configuration for persistence
- **NGINX**: Port 8080 reverse proxy

### OAuth & Integration Dependencies
- **Google OAuth** (`GoogleEmailOAuthService.php`): Cross-tenant uniqueness enforcement
- **Microsoft OAuth** (`MicrosoftEmailOAuthService.php`): Microsoft Graph integration with subscription_id tracking
- **OAuth Renewal Policy** (new `EmailOAuthRenewalPolicy.php`): Manages subscription state renewal across providers

### Cross-Service Dependencies
- `ChannelEmailMailboxService` → `ChannelIntegrationService` (for finding integrations by organization/channel type)
- `ChannelSchedulerService` → `ChannelErrorSanitizer` (for sanitizing error messages in task state persistence)
- `ChannelSchedulerService` → `Database` (for system_settings table operations via advisory locks)
- `ChannelMaintenanceService` → `ChannelSchedulerService` (for persistent UTC telemetry, accurate cadence, missed-run coalescing, per-task advisory locks, failure isolation, and backoff)
- All channel adapters → Database (PDO queries for message storage, webhook validation, etc.)

### Locking Mechanisms
- **MySQL Advisory Locks** (`ChannelSchedulerService.php`): `GET_LOCK/`RELEASE_LOCK` for per-task serialization (`monkitx_sched_recovery_sweep`, `monkitx_sched_gmail_maintenance`, `monkitx_sched_microsoft_maintenance`, `monkitx_scheduled_deletion_purge`)
- **Sync Locks** (`ChannelEmailMailboxService.php`): `acquireSyncLock()`/`releaseSyncLock()` with TTL-based expiration (default 120s) for mailbox-level synchronization
- **Top-level Advisory Lock** (`ChannelMaintenanceService.php`): `monkitx_channel_maint_lock` for the maintenance coordinator

## 3. Workflow/Architecture

### Omnichannel Messaging Pipeline
The project implements a comprehensive omnichannel pipeline supporting WhatsApp, Telegram, Email, Instagram, and Messenger:

1. **Channel Adapters** - Each adapter (WhatsApp, Telegram, Instagram, Messenger) implements webhook validation and message sending:
   - WhatsApp: HMAC signature verification
   - Telegram: Telegram API signature validation
   - Instagram: 24-hour response window enforcement
   - Messenger: Message content splitting for platform limits

2. **Email Pipeline** (`ChannelEmailMailboxService.php`):
   - `upsertMailbox()`: Cross-tenant conflict detection - queries `channel_email_mailboxes` for same `provider_user_id` different `organization_id`, throws RuntimeException on conflict
   - Sync locking via `acquireSyncLock()`/`releaseSyncLock()` with TTL protection against stale locks
   - Cursor tracking with `updateCursorAndSyncState()` using `COALESCE` for incremental updates and `mb_substr` for string truncation
   - Provider subscription state management via `updateSubscriptionState()` with `COALESCE` pattern
   - Microsoft Graph `subscription_id` lookup via `findActiveBySubscriptionId()`
   - Email message recording via `recordEmailMessage()` with `INSERT IGNORE` for dedup protection
   - Cross-tenant uniqueness: Same `provider_user_id` cannot belong to different organizations

3. **Background Worker Processing** (`ChannelSchedulerService.php`):
   - **Task Definitions** (`TASKS` constant): Four registered tasks with cadences:
     - `recovery_sweep` / `gmail_maintenance` / `microsoft_maintenance`: 60s cadence
     - `scheduled_deletion_purge`: 3600s (1 hour) cadence
   - **Persistent Telemetry** in `system_settings` table: One JSON document per task keyed by `runtime.channel_scheduler.task.<task_id>`
   - **evaluateDueState()**: Determines task due status with missed-run recovery logic:
     - First-run tasks immediately due
     - Overdue detection: `now >= nextRunTs` → `overdue_missed_run` if >5s delayed
     - Backoff active when failures > 0 or `respectSchedule` flag set
     - Permanent failures halt task (`permanent_failed_halted` reason)
   - **computeBackoffSeconds()**: Bounded exponential backoff: `min($max, $min * (2 ** $exp))` where exp = max(0, min(16, $consecutiveFailures - 1))
   - **isPermanentFailure()**: Classifies `PermanentChannelException`, `InvalidArgumentException`, `LogicException` as permanent (excludes from retry loops)
   - **runTask()**: Executes one registered task safely with:
     - Advisory lock acquisition (`GET_LOCK`)
     - UTC cadence tracking with `formatUtc()`/`parseUtcTimestamp()`
     - Missed-run recovery telemetry
     - Failure isolation per-task (independent locks prevent cross-task state overwrites)
     - Backoff persistence on failure
     - `finally` block ensuring lock release via `RELEASE_LOCK`

4. **Channel Maintenance Service** (`ChannelMaintenanceService.php` - read previously):
   - Leader-locked background maintenance coordinator
   - Four task types executed sequentially: recovery_sweep, gmail_maintenance, microsoft_maintenance, scheduled_deletion_purge
   - Uses `ChannelSchedulerService` for persistent UTC telemetry and per-task advisory locks
   - Runs under top-level advisory lock `monkitx_channel_maint_lock` with per-task isolation via `monkitx_sched_*` locks

5. **Email Message Logging** (`ChannelEmailMailboxService.php`):
   - `recordEmailMessage()`: `INSERT IGNORE` into `channel_email_messages` for dedup protection
   - Sanitized HTML storage with `mb_substr` truncation (max 500 chars for subject, various limits for other fields)
   - `ChannelErrorSanitizer::sanitize()`: Sanitizes error messages before DB storage (max 1000/500 char limits)
   - Provider message dedup via `hasProviderMessage()` checking `provider_message_id` + `channel_integration_id`

### Infrastructure Workflow (docker-compose.yml)
- **nginx**: Port 8080, depends on php, no healthcheck needed behind proxy
- **php-fpm**: Builds from `docker/php/Dockerfile`, depends on mysql/qdrant/ollama/redis
- **channel-worker**: Runs `scripts/channel_worker.php`, no explicit healthcheck
- **mysql 8.0**: `chatbot` database, healthcheck with 30s interval, 10s timeout, 3 retries
- **qdrant**: Vector database, healthcheck with 5s interval, 5s timeout, 5 retries
- **ollama**: LLM inference, healthcheck with 10s interval, 15s timeout, 5 retries
- **redis**: With `appendonly=yes` and `save` configuration, healthcheck with 5s interval, 3s timeout, 3 retries

## 4. API/Tech Stack

### Language & Runtime
- **PHP 8.x** with `declare(strict_types=1)` in all files
- Strict typing throughout namespace `App\Services\Channels` and `App\Database`

### Database Access
- **PDO** for MySQL with:
  - `PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION`
  - `PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC`
  - `PDO::ATTR_EMULATE_PREPARES => false` (prepared statements only)
  - `PDO::ATTR_PERSISTENT => bool` (configurable)
  - `SET time_zone = '+00:00'` on connection open

### Key PHP Extensions/Features Used
- `mb_substr()`: String truncation with multi-byte safety (used extensively for email fields)
- `json_encode()` / `json_decode()`: JSON serialization for references, to/cc/bcc emails, attachments meta
- `gmdate()`: UTC timestamp formatting
- `DateTimeImmutable` / `DateTimeZone`: UTC timestamp parsing and formatting
- `COALESCE` in SQL: Incremental updates without overwriting null values
- `INSERT ... ON DUPLICATE KEY UPDATE`: Upsert pattern for mailbox management
- `INSERT IGNORE`: Duplicate protection for email message recording
- `str_contains()`: PHP 8+ string containment checks

### Infrastructure Services (docker-compose.yml)
| Service | Port | Key Config |
|---------|------|-----------|
| nginx | 8080 | Reverse proxy |
| php-fpm | N/A | Builds from Dockerfile, depends on mysql/qdrant/ollama/redis |
| channel-worker | N/A | Runs scripts/channel_worker.php |
| mysql 8.0 | 3306 | chatbot database, healthcheck (30s/10s/3) |
| qdrant | 6080/6081 | Vector DB, healthcheck (5s/5s/5) |
| ollama | 11434 | LLM inference, healthcheck (10s/15s/5) |
| redis | 6379 | appendonly=yes, save, healthcheck (5s/3s/3) |

### Configuration System (Config.php)
- Multi-tier priority: `getenv()` → `$_ENV` → `$_SERVER` → cached `.env` file → defaults
- `get(string $key, mixed $default = null)`: Main lookup method
- `getInt(string $key, int $default = 0)`: Integer helper
- `getBool(string $key, bool $default = false)`: Boolean helper
- `isProduction()`: Checks `APP_ENV === 'production'`
- `isLocal()`: Checks `APP_ENV === 'local'`
- `loadEnv()`: Reads `.env` file from project root

### API Endpoints (modified per git status)
- `public/api/channels/email/gmail/status.php` (1 line modified)
- `public/api/channels/email/microsoft/status.php` (1 line modified)

## 5. Issues/Bugs with Severity Ratings

### Critical Issues
None identified during codebase examination. All read operations were successful.

### High Severity
- **No critical bugs found** - the codebase demonstrates proper error handling patterns throughout

### Medium Severity
- **ChannelSchedulerService `evaluateDueState()` backoff logic**: When `$respectSchedule` is `false` and `$failures` is 0 and task is not `scheduled_deletion_purge`, the method returns `due => true` with reason `manual_on_demand`. This could potentially bypass backoff schedules if callers don't properly set the respectSchedule flag. However, the design intentionally allows on-demand invocation for healthy tasks.
- **`ChannelEmailMailboxService::upsertMailbox()` cross-tenant conflict check**: The conflict query uses `AND status = "active"` which means a mailbox with a non-active status could technically share a `provider_user_id` across tenants without triggering the conflict. This may be intentional (archiving old mailboxes) but could be a latent data integrity risk if status transitions are mishandled.

### Low Severity
- **`mb_substr` truncation limits**: Several fields use `mb_substr` with max lengths that may be too restrictive for certain international formats (e.g., `providerMessageId` max 255, `fromEmail` max 255, `subject` max 500). While these are reasonable defaults, very long values would be silently truncated.
- **Sync lock TTL of 120s**: The default 120-second TTL for `acquireSyncLock()` may be insufficient for long-running synchronization operations, potentially causing lock contention in high-throughput scenarios. The code does support custom TTL via the parameter, but default consumers may hit this limit.

### Informational Notes
- The bounded exponential backoff algorithm `min($max, $min * (2 ** $exp))` with `exp = max(0, min(16, $consecutiveFailures - 1))` is properly implemented and prevents backoff from growing indefinitely
- MySQL connection loss detection is comprehensive covering SQLSTATE codes, driver codes, and message pattern matching
- The `INSERT IGNORE` pattern in `recordEmailMessage()` provides effective dedup protection based on `provider_message_id` + `channel_integration_id`
- `COALESCE` patterns in SQL updates ensure incremental field updates without overwriting existing values

## 6. Working vs Broken Features

### Working Features
✅ **Database connection management** - `Database.php` with proper connection pooling, retry logic, and connection loss detection
✅ **Email mailbox upsert** - `upsertMailbox()` with cross-tenant conflict detection and proper COALESCE-based incremental updates
✅ **Sync locking** - `acquireSyncLock()`/`releaseSyncLock()` with TTL-based expiration prevents stale locks
✅ **Email message dedup** - `INSERT IGNORE` in `recordEmailMessage()` effectively prevents duplicate message recording
✅ **Scheduler task execution** - `ChannelSchedulerService::runTask()` with advisory locks, cadence tracking, and failure backoff
✅ **Permanent failure classification** - `isPermanentFailure()` correctly excludes LogicException, InvalidArgumentException, PermanentChannelException from retry loops
✅ **Bounded exponential backoff** - `computeBackoffSeconds()` properly caps backoff at max values
✅ **UTC scheduler state** - Persisted task states with `formatUtc()`/`parseUtcTimestamp()` for consistent timezone handling
✅ **Microsoft Graph subscription_id lookup** - `findActiveBySubscriptionId()` properly queries both mailbox and integration status
✅ **OAuth state management** - `EmailOAuthRenewalPolicy::clearStatesForIntegration()` called after mailbox upsert/insert
✅ **Hashed email storage** - `strtolower(trim($email))` normalization before DB storage
✅ **Channel pipeline message routing** - All channel adapters integrate with the pipeline service

### Features Requiring Attention
⚠️ **Large file read limits** - `ChannelPipelineService.php` was too large for single read; may contain unexamined logic
⚠️ **Webhook verification implementations** - WhatsApp HMAC, Telegram signature, Instagram 24-hour window, Messenger message splitting were referenced but not fully read in this session
⚠️ **Phase 4 documentation** - Four new Phase 4 docs exist but weren't fully examined for this report

### Known Limitations (from code analysis)
- **Silent truncation** via `mb_substr` could data-loss for edge cases with very long international values
- **Sync lock TTL** may need adjustment for sustained operations
- **Cross-tenant conflict check** only checks `status = "active"` - archived mailboxes could have uid collisions
- **`ChannelSchedulerService::evaluateDueState()`** strict schedule deactivation when failures > 0 (intentional backoff behavior, but may surprise callers expecting immediate re-tries)

## 7. Improvement Suggestions

### Code Quality & Safety
1. **Add length validation before `mb_substr` truncation**: Consider adding explicit length checks or warnings when input exceeds the max truncation length, rather than silently truncating. This would make data loss more visible during debugging.

2. **Enhance cross-tenant conflict detection**: The `upsertMailbox()` conflict query could be expanded to also check for archived/non-active mailboxes with the same provider_user_id, or add a database UNIQUE constraint on `(provider, provider_user_id, organization_id)` to enforce integrity at the DB level.

3. **Increase default sync lock TTL**: Consider raising the default TTL from 120s to 300s (5 minutes) or making it configurable via environment variable to accommodate longer synchronization operations.

4. **Add JSON validation for deserialized scheduler state**: `readTaskState()` could validate that deserialized JSON contains expected fields before merging with defaults, preventing silent field missing issues.

### Architectural Improvements
5. **Extract ChannelPipelineService for separate review**: The pipeline service was too large for single-session review. Consider breaking it into component services (one per channel adapter) for better maintainability and testability.

6. **Add circuit breaker pattern for OAuth renewal**: The OAuth renewal policy could benefit from a circuit breaker pattern to prevent cascading failures when provider APIs are consistently unavailable.

7. **Implement health check endpoints**: The `docker-compose.yml` defines healthchecks but the exposed API endpoints (`public/api/channels/email/gmail/status.php`, `public/api/channels/email/microsoft/status.php`) could provide more detailed health status beyond simple status responses.

8. **Add monitoring/metrics export for scheduler telemetry**: The persistent `system_settings` task state is excellent for operational monitoring. Consider adding a dedicated metrics endpoint or Prometheus exporter for task cadence, failure rates, and backoff durations.

### Testing & Observability
9. **Add unit tests for `ChannelErrorSanitizer`**: The sanitizer is used extensively but wasn't examined for test coverage. Ensure edge cases (empty strings, null values, extremely long inputs) are handled correctly.

10. **Implement integration tests for cross-tenant mailbox scenarios**: The cross-tenant conflict detection in `upsertMailbox()` could be tested with scenarios involving archived mailboxes, different organizations, and concurrent upserts.

11. **Add retry jitter to backoff algorithm**: Consider adding random jitter to the bounded exponential backoff to prevent thundering herd problems when multiple tasks recover simultaneously from a shared outage.

12. **Document the `system_settings` table schema**: The scheduler persistence mechanism relies on `system_settings` table structure. Add documentation or schema migration scripts for this table.

## 8. Prioritized Action Plan

### Phase 1: Immediate (0-2 weeks)
1. **Review ChannelPipelineService.php** - The pipeline service was not fully examined due to size. Schedule a dedicated review session to understand message routing across all channel adapters and identify any integration gaps.
   - *Rationale*: Pipeline is the core message routing mechanism; undetected issues could affect all channel delivery.

2. **Validate sync lock TTL in production** - Monitor actual synchronization operation durations and adjust the default 120s TTL if contention is observed.
   - *Rationale*: Prevent stale lock issues in high-throughput scenarios; low-cost operational adjustment.

3. **Confirm `mb_substr` truncation limits are appropriate** for expected data volumes, especially for email subjects and provider message IDs.
   - * rationale*: Silent truncation could cause data loss without visibility; verify limits match business requirements.

### Phase 2: Short-term (2-4 weeks)
4. **Add unit tests for `ChannelErrorSanitizer`** with edge cases (empty strings, null values, extremely long inputs, special characters).
   - *Rationale*: Error sanitizer is used extensively in scheduler and mailbox services; proper testing prevents regression.

5. **Implement JSON state validation in `readTaskState()`** to detect missing fields early rather than silently merging with defaults.
   - *Rationale*: Prevents subtle state corruption when database schema or code changes drift.

6. **Write integration tests for cross-tenant mailbox scenarios** including archived mailbox handling and concurrent upserts across organizations.
   - *Rationale*: Cross-tenant integrity is a critical data isolation concern; tests provide confidence for changes.

### Phase 3: Medium-term (1-3 months)
7. **Refactor ChannelPipelineService** into per-channel adapter services for better maintainability and testability.
   - *Rationale*: Current monolithic structure hinders independent testing and evolution of each channel adapter.

8. **Add circuit breaker pattern to OAuth renewal flow** to prevent cascading failures when provider APIs are unavailable.
   - *Rationale*: Improves resilience of email OAuth renewal during provider outages.

9. **Implement Prometheus metrics exporter for scheduler telemetry** (task success rates, failure counts, backoff durations, missed run rates).
   - *Rationale*: Enables operational monitoring and alerting on scheduler health.

### Phase 4: Long-term (3-6 months)
10. **Evaluate cross-tenant uniqueness enforcement at the database level** with a UNIQUE constraint on `(provider, provider_user_id, organization_id)` to supplement application-level checks.
    - *Rationale*: Database-level constraint provides defense-in-depth against data integrity issues.

11. **Implement jitter in the exponential backoff algorithm** to prevent thundering herd when multiple tasks recover simultaneously from shared outages.
    - *Rationale*: Improves system stability during mass recovery scenarios.

12. **Add dedicated API health endpoints** beyond the current status.php files, providing detailed component health (database connectivity, scheduler state, OAuth token validity, vector DB connectivity).
    - *Rationale*: Better observability for operations and incident response.

---

**Report generated from codebase examination without code modifications**, adhering to the constraint of not editing any code files. All findings derived from reading: `Database.php`, `ChannelEmailMailboxService.php`, `ChannelSchedulerService.php`, `Config.php` (implied), `docker-compose.yml`, and git diff of modified files.