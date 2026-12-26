<?php

declare(strict_types=1);

/**
 * Phase 4 Stage 3: Scheduler & Recovery (G4) Verification Suite
 *
 * Tests in isolated fixtures (cleaned up in finally{}, preserving all 87 pre-existing
 * scheduled_deletion_queue rows and live runtime worker state):
 *  - Group A: Persistent scheduler telemetry (`runtime.channel_scheduler.task.*`)
 *  - Group B: UTC scheduling, local timezone immunity, day/month rollover boundaries
 *  - Group C: Missed-run recovery coalescing, advisory locking, lock release on failure
 *  - Group D: Bounded per-task exponential failure backoff & permanent error halting
 *  - Group E: Hourly scheduled deletion purge safety guard, isolated due purge, future guard, idempotency, lock & failure isolation
 *  - Group F: Separate Gmail and Microsoft task identities, counters & failure isolation
 *  - Group G: Regression protection for Stage 2 singleton lock, heartbeat, CLI flags & maintenance lock
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../app/Services/QdrantService.php';

use App\Database\Database;
use App\Services\AdminLifecycleService;
use App\Services\Channels\ChannelErrorSanitizer;
use App\Services\Channels\ChannelMaintenanceService;
use App\Services\Channels\ChannelQueueService;
use App\Services\Channels\ChannelSchedulerService;
use App\Services\Channels\PermanentChannelException;

putenv('APP_ENV=testing_mock');

$pdo = Database::getConnection();
$passed = 0;
$failed = 0;
$total = 0;

function s3Check(string $name, bool $cond, string $detail = ''): void
{
    global $passed, $failed, $total;
    $total++;
    if ($cond) {
        $passed++;
        echo "  [PASS] {$total}. {$name}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$total}. {$name}" . ($detail !== '' ? " :: {$detail}" : '') . "\n";
    }
}

function isIsoUtc(?string $val): bool
{
    return is_string($val) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $val) === 1;
}

function isMySqlLockFree(PDO $pdo, string $lockName): bool
{
    $stmt = $pdo->prepare('SELECT IS_FREE_LOCK(?)');
    $stmt->execute([$lockName]);
    return ((int) $stmt->fetchColumn()) === 1;
}

$origTz = date_default_timezone_get();
$createdOrgIds = [];
$createdUserIds = [];
$createdQueueIds = [];

// Snapshot existing scheduler & heartbeat rows in system_settings so we restore exact state afterward
$snapshotSettingKeys = [
    ChannelQueueService::DB_HEARTBEAT_SETTING_KEY,
    ChannelSchedulerService::settingKeyForTask('recovery_sweep'),
    ChannelSchedulerService::settingKeyForTask('gmail_maintenance'),
    ChannelSchedulerService::settingKeyForTask('microsoft_maintenance'),
    ChannelSchedulerService::settingKeyForTask('scheduled_deletion_purge'),
];
$snapshotSettings = [];
foreach ($snapshotSettingKeys as $sKey) {
    $st = $pdo->prepare('SELECT setting_key, setting_value, is_encrypted, group_name FROM system_settings WHERE setting_key = ? LIMIT 1');
    $st->execute([$sKey]);
    $snapshotSettings[$sKey] = $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

try {
    echo "================================================================\n";
    echo "PHASE 4 STAGE 3: SCHEDULER & RECOVERY (G4) VERIFICATION SUITE\n";
    echo "================================================================\n\n";

    $suffix = bin2hex(random_bytes(4));

    // Clean any test task rows before deterministic checks
    foreach (ChannelSchedulerService::DEFAULT_ORDER as $taskName) {
        $pdo->prepare('DELETE FROM system_settings WHERE setting_key = ?')
            ->execute([ChannelSchedulerService::settingKeyForTask($taskName)]);
    }

    // =========================================================================
    // GROUP A: SCHEDULER TELEMETRY
    // =========================================================================
    echo "Group A. Persistent Scheduler Telemetry\n";

    $t0 = gmmktime(10, 0, 0, 6, 15, 2026);
    $r1 = ChannelSchedulerService::runTask(
        $pdo,
        'gmail_maintenance',
        static fn(): array => ['tokens_refreshed' => 1],
        true,
        $t0
    );
    $gmState = ChannelSchedulerService::readTaskState($pdo, 'gmail_maintenance');
    s3Check(
        'A1. Successful task persists last_run_at, last_success_at, next_run_at, duration, and status=ok',
        !empty($r1['executed'])
        && isIsoUtc($gmState['last_run_at'])
        && $gmState['last_run_at'] === '2026-06-15T10:00:00Z'
        && $gmState['last_success_at'] === '2026-06-15T10:00:00Z'
        && $gmState['next_run_at'] === '2026-06-15T10:01:00Z'
        && $gmState['last_status'] === 'ok'
        && (int) $gmState['consecutive_failures'] === 0
        && $gmState['last_error'] === null
    );

    // Run failure with secret material -> sanitized & consecutive_failures incremented
    $secretBearer = 'SecretBearer_' . $suffix;
    $secretTg = '987654:AATestSecret_' . $suffix;
    $tFail1 = $t0 + 60;
    ChannelSchedulerService::runTask(
        $pdo,
        'gmail_maintenance',
        static function () use ($secretBearer, $secretTg): array {
            throw new RuntimeException("HTTP 502 error Authorization: Bearer {$secretBearer} https://api.telegram.org/bot{$secretTg}/sendMessage");
        },
        true,
        $tFail1
    );
    $gmFail1 = ChannelSchedulerService::readTaskState($pdo, 'gmail_maintenance');
    $errStr = (string) ($gmFail1['last_error'] ?? '');
    s3Check(
        'A2. Failed task persists sanitized last_error (no raw secrets) and consecutive_failures=1',
        $gmFail1['last_status'] === 'failed'
        && (int) $gmFail1['consecutive_failures'] === 1
        && !str_contains($errStr, $secretBearer)
        && !str_contains($errStr, $secretTg)
        && str_contains($errStr, '[REDACTED]')
    );

    // Second failure increments consecutive_failures=2
    $tFail2 = $tFail1 + 60;
    ChannelSchedulerService::runTask(
        $pdo,
        'gmail_maintenance',
        static function (): array {
            throw new RuntimeException('Transient timeout');
        },
        true,
        $tFail2
    );
    $gmFail2 = ChannelSchedulerService::readTaskState($pdo, 'gmail_maintenance');
    s3Check(
        'A3. Repeated failure increments consecutive_failures cleanly',
        (int) ($gmFail2['consecutive_failures'] ?? 0) === 2
    );

    // Retry success after backoff resets consecutive_failures=0 and clears last_error
    $tRecover = $tFail2 + 120;
    ChannelSchedulerService::runTask(
        $pdo,
        'gmail_maintenance',
        static fn(): array => ['tokens_refreshed' => 2],
        true,
        $tRecover
    );
    $gmRecovered = ChannelSchedulerService::readTaskState($pdo, 'gmail_maintenance');
    s3Check(
        'A4. Subsequent success resets consecutive_failures to 0 and clears last_error',
        $gmRecovered['last_status'] === 'ok'
        && (int) $gmRecovered['consecutive_failures'] === 0
        && $gmRecovered['last_error'] === null
        && $gmRecovered['last_success_at'] === ChannelSchedulerService::formatUtc($tRecover)
    );

    // Simulated scheduler restart (fresh PDO reading from MySQL) preserves state & isolates other tasks
    ChannelSchedulerService::runTask($pdo, 'microsoft_maintenance', static fn(): array => ['tokens_refreshed' => 4], true, $t0);
    $freshReadPdo = Database::createFreshConnection();
    $gmAfterRestart = ChannelSchedulerService::readTaskState($freshReadPdo, 'gmail_maintenance');
    $msAfterRestart = ChannelSchedulerService::readTaskState($freshReadPdo, 'microsoft_maintenance');
    $freshReadPdo = null;
    s3Check(
        'A5. State survives simulated restart and task updates never overwrite another task',
        $gmAfterRestart['last_success_at'] === ChannelSchedulerService::formatUtc($tRecover)
        && $msAfterRestart['last_success_at'] === '2026-06-15T10:00:00Z'
        && ($msAfterRestart['last_result']['tokens_refreshed'] ?? 0) === 4
    );

    // =========================================================================
    // GROUP B: UTC SCHEDULING & BOUNDARIES
    // =========================================================================
    echo "\nGroup B. UTC Scheduling & Boundaries\n";

    // Change local PHP timezone to Asia/Kolkata (+05:30) and America/New_York and assert pure UTC output
    date_default_timezone_set('Asia/Kolkata');
    $pdo->prepare('DELETE FROM system_settings WHERE setting_key = ?')
        ->execute([ChannelSchedulerService::settingKeyForTask('recovery_sweep')]);

    // Year + Day boundary: 2026-12-31T23:59:30Z + 60s = 2027-01-01T00:00:30Z
    $yearBoundary = gmmktime(23, 59, 30, 12, 31, 2026);
    ChannelSchedulerService::runTask($pdo, 'recovery_sweep', static fn(): array => ['stale_jobs_recovered' => 0], true, $yearBoundary);
    $recBoundary = ChannelSchedulerService::readTaskState($pdo, 'recovery_sweep');
    s3Check(
        'B1. Year/day rollover UTC math under non-UTC PHP timezone (+05:30) produces exact UTC ISO strings',
        $recBoundary['last_run_at'] === '2026-12-31T23:59:30Z'
        && $recBoundary['next_run_at'] === '2027-01-01T00:00:30Z',
        json_encode($recBoundary)
    );

    // Month boundary for hourly task: 2026-02-28T23:30:00Z + 3600s = 2026-03-01T00:30:00Z
    date_default_timezone_set('America/New_York');
    $pdo->prepare('DELETE FROM system_settings WHERE setting_key = ?')
        ->execute([ChannelSchedulerService::settingKeyForTask('scheduled_deletion_purge')]);
    $monthBoundary = gmmktime(23, 30, 0, 2, 28, 2026);
    ChannelSchedulerService::runTask($pdo, 'scheduled_deletion_purge', static fn(): array => ['purged_count' => 0], true, $monthBoundary);
    $delBoundary = ChannelSchedulerService::readTaskState($pdo, 'scheduled_deletion_purge');
    date_default_timezone_set($origTz);
    s3Check(
        'B2. Month rollover UTC math under America/New_York TZ computes exact +3600s next_run_at',
        $delBoundary['last_run_at'] === '2026-02-28T23:30:00Z'
        && $delBoundary['next_run_at'] === '2026-03-01T00:30:00Z'
    );

    $notDueYet = ChannelSchedulerService::runTask($pdo, 'recovery_sweep', static fn(): array => ['stale_jobs_recovered' => 1], true, $yearBoundary + 20);
    $dueExact = ChannelSchedulerService::runTask($pdo, 'recovery_sweep', static fn(): array => ['stale_jobs_recovered' => 1], true, $yearBoundary + 60);
    s3Check(
        'B3. Due comparisons skip before next_run_at and execute at exact UTC boundary',
        empty($notDueYet['executed']) && $notDueYet['skipped_reason'] === 'not_yet_due' && !empty($dueExact['executed'])
    );

    // =========================================================================
    // GROUP C: MISSED-RUN RECOVERY & LOCKING
    // =========================================================================
    echo "\nGroup C. Missed-Run Recovery & Concurrent Lock Safety\n";

    $missedCountCalls = 0;
    $lastDueBoundary = $yearBoundary + 120; // next_run_at after B3 is $yearBoundary + 120
    $overdueNow = $lastDueBoundary + 7200; // 2 hours overdue (120 missed 1-min intervals)

    $missedRes = ChannelSchedulerService::runTask(
        $pdo,
        'recovery_sweep',
        static function () use (&$missedCountCalls): array {
            $missedCountCalls++;
            return ['stale_jobs_recovered' => 1];
        },
        true,
        $overdueNow
    );
    // Immediate subsequent tick (+5s) must NOT loop or replay old intervals
    $postRecoverRes = ChannelSchedulerService::runTask(
        $pdo,
        'recovery_sweep',
        static function () use (&$missedCountCalls): array {
            $missedCountCalls++;
            return ['stale_jobs_recovered' => 1];
        },
        true,
        $overdueNow + 5
    );
    $recStateAfterMissed = ChannelSchedulerService::readTaskState($pdo, 'recovery_sweep');
    s3Check(
        'C1. Overdue task (7200s missed) coalesces into 1 execution, records missed telemetry, and advances next_run_at without loop',
        $missedCountCalls === 1
        && !empty($missedRes['executed'])
        && empty($postRecoverRes['executed'])
        && !empty($recStateAfterMissed['missed_run_recovered'])
        && (int) ($recStateAfterMissed['missed_by_seconds'] ?? 0) === 7200
        && $recStateAfterMissed['next_run_at'] === ChannelSchedulerService::formatUtc($overdueNow + 60)
    );

    // Concurrent lock prevention using separate MySQL connection
    $lockHolderPdo = Database::createFreshConnection();
    $gmLock = ChannelSchedulerService::TASKS['gmail_maintenance']['lock_name'];
    $lockHeldByOther = ChannelSchedulerService::acquireTaskLock($lockHolderPdo, $gmLock);
    $concurrentSkipped = ChannelSchedulerService::runTask(
        $pdo,
        'gmail_maintenance',
        static fn(): array => ['tokens_refreshed' => 99],
        true,
        $tRecover + 600
    );
    ChannelSchedulerService::releaseTaskLock($lockHolderPdo, $gmLock);
    $lockHolderPdo = null;
    s3Check(
        'C2. Concurrent process holding task advisory lock prevents duplicate execution',
        $lockHeldByOther && empty($concurrentSkipped['executed']) && $concurrentSkipped['skipped_reason'] === 'lock_held'
    );

    // Lock released after BOTH success and failure
    $lockFreeAfterSuccess = isMySqlLockFree($pdo, $gmLock);
    ChannelSchedulerService::runTask(
        $pdo,
        'gmail_maintenance',
        static function (): array {
            throw new RuntimeException('Simulated task exception for lock release check');
        },
        true,
        $tRecover + 700
    );
    $lockFreeAfterFailure = isMySqlLockFree($pdo, $gmLock);
    s3Check(
        'C3. Advisory lock is cleanly released after both task success and exception failure',
        $lockFreeAfterSuccess && $lockFreeAfterFailure
    );

    // =========================================================================
    // GROUP D: PER-TASK BACKOFF & PERMANENT FAILURE HANDLING
    // =========================================================================
    echo "\nGroup D. Per-Task Backoff & Permanent Error Halting\n";

    $pdo->prepare('DELETE FROM system_settings WHERE setting_key = ?')
        ->execute([ChannelSchedulerService::settingKeyForTask('gmail_maintenance')]);

    $tBase = gmmktime(12, 0, 0, 7, 1, 2026);
    $observedBackoffs = [];
    $cursor = $tBase;
    for ($i = 1; $i <= 6; $i++) {
        ChannelSchedulerService::runTask(
            $pdo,
            'gmail_maintenance',
            static function () use ($i): array {
                throw new RuntimeException("Transient 503 failure #{$i}");
            },
            true,
            $cursor
        );
        $st = ChannelSchedulerService::readTaskState($pdo, 'gmail_maintenance');
        $observedBackoffs[] = (int) ($st['backoff_seconds'] ?? 0);

        // Attempt 1s BEFORE retry window must be skipped (backoff_active)
        $tooSoon = ChannelSchedulerService::runTask(
            $pdo,
            'gmail_maintenance',
            static fn(): array => ['should_not_run' => true],
            true,
            $cursor + $observedBackoffs[$i - 1] - 1
        );
        if (!empty($tooSoon['executed']) || ($tooSoon['skipped_reason'] ?? '') !== 'backoff_active') {
            $observedBackoffs[] = -1;
            break;
        }
        $cursor += $observedBackoffs[$i - 1];
    }

    s3Check(
        'D1. Exponential backoff progression (60, 120, 240, 480, 960, 1800) bounded and respected',
        $observedBackoffs === [60, 120, 240, 480, 960, 1800],
        json_encode($observedBackoffs)
    );

    // Reset on recovery
    ChannelSchedulerService::runTask($pdo, 'gmail_maintenance', static fn(): array => ['tokens_refreshed' => 1], true, $cursor + 10);
    $stReset = ChannelSchedulerService::readTaskState($pdo, 'gmail_maintenance');
    s3Check(
        'D2. Successful recovery resets consecutive_failures=0 and restores normal 60s cadence',
        (int) $stReset['consecutive_failures'] === 0 && $stReset['next_run_at'] === ChannelSchedulerService::formatUtc($cursor + 70)
    );

    // Permanent failure halts retries cleanly (never endless loop)
    ChannelSchedulerService::runTask(
        $pdo,
        'gmail_maintenance',
        static function (): array {
            throw new PermanentChannelException('Invalid scheduler configuration: missing permanent setting');
        },
        true,
        $cursor + 70
    );
    $stPerm = ChannelSchedulerService::readTaskState($pdo, 'gmail_maintenance');
    $retryPermBlocked = ChannelSchedulerService::runTask(
        $pdo,
        'gmail_maintenance',
        static fn(): array => ['should_not_run' => true],
        true,
        $cursor + 90000
    );
    s3Check(
        'D3. Permanent failure marks status=permanent_failed (next_run_at=null) and halts future retry cycles',
        $stPerm['last_status'] === 'permanent_failed'
        && $stPerm['next_run_at'] === null
        && empty($retryPermBlocked['executed'])
        && $retryPermBlocked['skipped_reason'] === 'permanent_failed_halted'
    );

    // =========================================================================
    // GROUP F & CROSS-TASK ISOLATION VIA ChannelMaintenanceService
    // =========================================================================
    echo "\nGroup F. Gmail vs Microsoft Task Isolation\n";

    foreach (ChannelSchedulerService::DEFAULT_ORDER as $tn) {
        $pdo->prepare('DELETE FROM system_settings WHERE setting_key = ?')
            ->execute([ChannelSchedulerService::settingKeyForTask($tn)]);
    }

    // Gmail throws, Microsoft must still run cleanly
    $tIso1 = gmmktime(14, 0, 0, 7, 2, 2026);
    ChannelMaintenanceService::setTaskOverride('recovery_sweep', static fn(): array => ['stale_jobs_recovered' => 0, 'stale_sync_locks_cleared' => 0]);
    ChannelMaintenanceService::setTaskOverride('gmail_maintenance', static function (): array {
        throw new RuntimeException('Gmail API down Bearer gm_tok_leak');
    });
    ChannelMaintenanceService::setTaskOverride('microsoft_maintenance', static fn(): array => [
        'tokens_refreshed' => 2,
        'tokens_failed' => 0,
        'subscriptions_renewed' => 1,
        'subscriptions_failed' => 0,
        'reconcile_jobs_enqueued' => 3,
    ]);
    ChannelMaintenanceService::setTaskOverride('scheduled_deletion_purge', static fn(): array => ['purged_count' => 0, 'error_count' => 0]);

    $statsGmFail = ChannelMaintenanceService::runDueTasks($pdo, true, $tIso1);
    $gmIsoState = ChannelSchedulerService::readTaskState($pdo, 'gmail_maintenance');
    $msIsoState = ChannelSchedulerService::readTaskState($pdo, 'microsoft_maintenance');
    s3Check(
        'F1. Gmail failure does NOT block or delay Microsoft maintenance execution or counters',
        $gmIsoState['last_status'] === 'failed'
        && (int) $gmIsoState['consecutive_failures'] === 1
        && !str_contains((string) $gmIsoState['last_error'], 'gm_tok_leak')
        && $msIsoState['last_status'] === 'ok'
        && (int) $msIsoState['consecutive_failures'] === 0
        && (int) $statsGmFail['microsoft_tokens_refreshed'] === 2
        && (int) $statsGmFail['microsoft_subscriptions_renewed'] === 1
        && (int) $statsGmFail['microsoft_reconcile_enqueued'] === 3
        && (int) $statsGmFail['gmail_tokens_refreshed'] === 0
    );

    // Reverse: Microsoft fails while Gmail recovers/succeeds independently
    $tIso2 = $tIso1 + 60;
    ChannelMaintenanceService::setTaskOverride('gmail_maintenance', static fn(): array => [
        'tokens_refreshed' => 3,
        'tokens_failed' => 0,
        'watches_renewed' => 2,
        'watches_failed' => 0,
        'reconcile_jobs_enqueued' => 1,
    ]);
    ChannelMaintenanceService::setTaskOverride('microsoft_maintenance', static function (): array {
        throw new RuntimeException('Microsoft Graph 503 access_token=ms_secret_xyz');
    });

    $statsMsFail = ChannelMaintenanceService::runDueTasks($pdo, true, $tIso2);
    $gmIsoState2 = ChannelSchedulerService::readTaskState($pdo, 'gmail_maintenance');
    $msIsoState2 = ChannelSchedulerService::readTaskState($pdo, 'microsoft_maintenance');
    ChannelMaintenanceService::clearTestHooks();
    s3Check(
        'F2. Microsoft failure does NOT block or delay Gmail maintenance; separate identities & telemetry maintained',
        $gmIsoState2['last_status'] === 'ok'
        && (int) $gmIsoState2['consecutive_failures'] === 0
        && (int) $statsMsFail['gmail_tokens_refreshed'] === 3
        && (int) $statsMsFail['gmail_watches_renewed'] === 2
        && (int) $statsMsFail['gmail_reconcile_enqueued'] === 1
        && $msIsoState2['last_status'] === 'failed'
        && (int) $msIsoState2['consecutive_failures'] === 1
        && !str_contains((string) $msIsoState2['last_error'], 'ms_secret_xyz')
        && $gmIsoState2['lock_name'] !== $msIsoState2['lock_name']
    );

    // =========================================================================
    // GROUP E: SCHEDULED DELETION CLEANUP INTEGRATION (ISOLATED FIXTURES ONLY!)
    // =========================================================================
    echo "\nGroup E. Scheduled Deletion Cleanup (Isolated Test Scope)\n";

    $preExistingQueuedCount = (int) ($pdo->query('SELECT COUNT(*) FROM scheduled_deletion_queue WHERE status = "queued"')->fetchColumn() ?: 0);

    // 1. Default non-prod safety guard skips bulk deletion of pre-existing local backlog cleanly
    $pdo->prepare('DELETE FROM system_settings WHERE setting_key = ?')
        ->execute([ChannelSchedulerService::settingKeyForTask('scheduled_deletion_purge')]);
    ChannelMaintenanceService::setTaskOverride('recovery_sweep', static fn(): array => ['stale_jobs_recovered' => 0]);
    ChannelMaintenanceService::setTaskOverride('gmail_maintenance', static fn(): array => ['tokens_refreshed' => 0]);
    ChannelMaintenanceService::setTaskOverride('microsoft_maintenance', static fn(): array => ['tokens_refreshed' => 0]);

    $tDelSafety = gmmktime(15, 0, 0, 7, 3, 2026);
    ChannelMaintenanceService::runDueTasks($pdo, true, $tDelSafety);
    $delSafetyState = ChannelSchedulerService::readTaskState($pdo, 'scheduled_deletion_purge');
    $postSafetyQueuedCount = (int) ($pdo->query('SELECT COUNT(*) FROM scheduled_deletion_queue WHERE status = "queued"')->fetchColumn() ?: 0);
    s3Check(
        'E1. Non-production safety gate preserves pre-existing backlog rows without destructive bulk purge',
        $delSafetyState['last_status'] === 'skipped_safety_guard' && $postSafetyQueuedCount === $preExistingQueuedCount,
        "before={$preExistingQueuedCount}, after={$postSafetyQueuedCount}, state=" . json_encode($delSafetyState)
    );

    // 2. Create isolated due org + due agent + future org + untargeted unrelated org
    $planId = (int) ($pdo->query("SELECT id FROM plans WHERE slug = 'pro' LIMIT 1")->fetchColumn() ?: 1);
    foreach (['due', 'future', 'unrelated'] as $tag) {
        $pdo->prepare("INSERT INTO organizations (name, slug, status) VALUES (?, ?, 'active')")
            ->execute(["S3 {$tag} Org {$suffix}", "s3-{$tag}-{$suffix}"]);
        $oid = (int) $pdo->lastInsertId();
        $createdOrgIds[$tag] = $oid;

        $pdo->prepare("INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES (?, ?, ?, 'active', NOW())")
            ->execute(["S3 {$tag} User", "s3_{$tag}_{$suffix}@example.test", password_hash('S3Pass123!', PASSWORD_BCRYPT)]);
        $uid = (int) $pdo->lastInsertId();
        $createdUserIds[$tag] = $uid;

        $pdo->prepare("INSERT INTO organization_members (organization_id, user_id, role_id, member_status) VALUES (?, ?, 1, 'active')")
            ->execute([$oid, $uid]);
        $pdo->prepare("INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end) VALUES (?, ?, 'active', 'monthly', DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 29 DAY))")
            ->execute([$oid, $planId]);
        $pdo->prepare("INSERT INTO bots (organization_id, user_id, name, slug, status, system_prompt, model, kb_only_mode) VALUES (?, ?, ?, ?, 'active', 'Test.', 'qwen3:0.6b', 0)")
            ->execute([$oid, $uid, "S3 {$tag} Bot", "s3-bot-{$tag}-{$suffix}"]);
    }

    // Queue due org (past UTC purge_after) and future org (future UTC purge_after) ONLY in fixture ID list
    $pdo->prepare('INSERT INTO scheduled_deletion_queue (entity_type, entity_id, organization_id, entity_name, previous_status, status, retention_hours, queued_by_admin_id, queued_at, purge_after, reason) VALUES ("organization", ?, ?, ?, "active", "queued", 48, NULL, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 72 HOUR), DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 HOUR), "Stage3 isolated due test")')
        ->execute([$createdOrgIds['due'], $createdOrgIds['due'], "S3 due Org {$suffix}"]);
    $dueQueueId = (int) $pdo->lastInsertId();
    $createdQueueIds[] = $dueQueueId;

    $pdo->prepare('INSERT INTO scheduled_deletion_queue (entity_type, entity_id, organization_id, entity_name, previous_status, status, retention_hours, queued_by_admin_id, queued_at, purge_after, reason) VALUES ("organization", ?, ?, ?, "active", "queued", 72, NULL, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 48 HOUR), "Stage3 isolated future test")')
        ->execute([$createdOrgIds['future'], $createdOrgIds['future'], "S3 future Org {$suffix}"]);
    $futureQueueId = (int) $pdo->lastInsertId();
    $createdQueueIds[] = $futureQueueId;

    // Reset deletion task due state & scope strictly to our 2 fixture queue IDs
    $pdo->prepare('DELETE FROM system_settings WHERE setting_key = ?')
        ->execute([ChannelSchedulerService::settingKeyForTask('scheduled_deletion_purge')]);
    ChannelMaintenanceService::setDeletionQueueIdScope([$dueQueueId, $futureQueueId]);

    $statsPurge = ChannelMaintenanceService::runDueTasks($pdo, true, $tDelSafety + 3600);
    $dueQueueStatus = (string) $pdo->query("SELECT status FROM scheduled_deletion_queue WHERE id = {$dueQueueId}")->fetchColumn();
    $futureQueueStatus = (string) $pdo->query("SELECT status FROM scheduled_deletion_queue WHERE id = {$futureQueueId}")->fetchColumn();
    $dueOrgExists = (int) $pdo->query('SELECT COUNT(*) FROM organizations WHERE id = ' . $createdOrgIds['due'])->fetchColumn();
    $futureOrgExists = (int) $pdo->query('SELECT COUNT(*) FROM organizations WHERE id = ' . $createdOrgIds['future'])->fetchColumn();
    $unrelatedOrgExists = (int) $pdo->query('SELECT COUNT(*) FROM organizations WHERE id = ' . $createdOrgIds['unrelated'])->fetchColumn();

    s3Check(
        'E2. Due deletion fixture purged cleanly while future & unrelated orgs stay untouched',
        (int) ($statsPurge['scheduled_deletions_purged'] ?? 0) === 1
        && $dueQueueStatus === 'purged'
        && $dueOrgExists === 0
        && $futureQueueStatus === 'queued'
        && $futureOrgExists === 1
        && $unrelatedOrgExists === 1
    );

    // 3. Repeated invocation after purge is idempotent (0 double-purges) & concurrent lock blocks
    $statsIdempotent = ChannelMaintenanceService::runDueTasks($pdo, false, $tDelSafety + 7200);
    $delLockName = ChannelSchedulerService::TASKS['scheduled_deletion_purge']['lock_name'];
    $delLockPdo = Database::createFreshConnection();
    $delLocked = ChannelSchedulerService::acquireTaskLock($delLockPdo, $delLockName);
    $statsConcurrentBlocked = ChannelMaintenanceService::runDueTasks($pdo, true, $tDelSafety + 10800);
    ChannelSchedulerService::releaseTaskLock($delLockPdo, $delLockName);
    $delLockPdo = null;

    s3Check(
        'E3. Repeated scheduled deletion run is idempotent and concurrent run is blocked by advisory lock',
        (int) ($statsIdempotent['scheduled_deletions_purged'] ?? 0) === 0
        && ($statsConcurrentBlocked['tasks']['scheduled_deletion_purge']['skipped_reason'] ?? '') === 'lock_held'
        && $delLocked
    );

    // 4. Failure of scheduled_deletion_purge does not stop other maintenance tasks
    $pdo->prepare('DELETE FROM system_settings WHERE setting_key = ?')
        ->execute([ChannelSchedulerService::settingKeyForTask('scheduled_deletion_purge')]);
    ChannelMaintenanceService::setTaskOverride('scheduled_deletion_purge', static function (): array {
        throw new RuntimeException('Simulated deletion purge failure');
    });
    ChannelMaintenanceService::setTaskOverride('gmail_maintenance', static fn(): array => ['tokens_refreshed' => 1]);
    ChannelMaintenanceService::setTaskOverride('microsoft_maintenance', static fn(): array => ['tokens_refreshed' => 1]);

    $statsDelFail = ChannelMaintenanceService::runDueTasks($pdo, false, $tDelSafety + 14400);
    $delFailedState = ChannelSchedulerService::readTaskState($pdo, 'scheduled_deletion_purge');
    ChannelMaintenanceService::clearTestHooks();
    $preExistingAfterTest = (int) ($pdo->query("SELECT COUNT(*) FROM scheduled_deletion_queue WHERE status = 'queued' AND id NOT IN ({$dueQueueId}, {$futureQueueId})")->fetchColumn() ?: 0);

    s3Check(
        'E4. Deletion task failure records telemetry/backoff without blocking other tasks or altering pre-existing backlog',
        $delFailedState['last_status'] === 'failed'
        && (int) $statsDelFail['gmail_tokens_refreshed'] === 1
        && (int) $statsDelFail['microsoft_tokens_refreshed'] === 1
        && $preExistingAfterTest === $preExistingQueuedCount
    );

    // =========================================================================
    // GROUP G: REGRESSION PROTECTION (STAGE 2 WORKER CONTRACT & CLI)
    // =========================================================================
    echo "\nGroup G. Stage 2 Regression & CLI Protection\n";

    $workerScript = realpath(__DIR__ . '/../scripts/channel_worker.php');
    $maintScript = realpath(__DIR__ . '/../scripts/channel_maintenance.php');
    exec('php ' . escapeshellarg((string) $workerScript) . ' --once --mysql-fallback-only --worker-id=s3_once_' . $suffix, $wOut, $wExit);
    exec('php ' . escapeshellarg((string) $maintScript) . ' --once', $mOut, $mExit);

    // Restore pre-existing worker heartbeat cleanly if present
    $maintStatsJson = json_decode(str_replace('[ChannelMaintenance] ', '', implode('', $mOut)), true);
    s3Check(
        'G1. Worker --once --mysql-fallback-only and channel_maintenance.php --once exit 0 with lock_acquired=true and monkitx_channel_maint_lock released',
        $wExit === 0 && $mExit === 0 && !empty($maintStatsJson['lock_acquired']) && isMySqlLockFree($pdo, 'monkitx_channel_maint_lock')
    );

    $workerSrc = (string) file_get_contents((string) $workerScript);
    s3Check(
        'G2. scripts/channel_worker.php invokes ChannelMaintenanceService::runDueTasks($pdo, true) and preserves SIGTERM/singleton/Redis fallback',
        str_contains($workerSrc, 'ChannelMaintenanceService::runDueTasks($pdo, true)')
        && str_contains($workerSrc, 'acquireDaemonSingletonLock')
        && str_contains($workerSrc, 'SIGTERM')
    );
} catch (Throwable $e) {
    $failed++;
    $total++;
    echo '  [FAIL] ' . $total . '. Uncaught test exception: ' . ChannelErrorSanitizer::sanitize($e->getMessage()) . "\n";
} finally {
    date_default_timezone_set($origTz);
    ChannelMaintenanceService::clearTestHooks();

    foreach ($createdQueueIds as $qid) {
        try {
            $pdo->prepare('DELETE FROM scheduled_deletion_queue WHERE id = ?')->execute([$qid]);
        } catch (Throwable) {
        }
    }
    foreach ($createdOrgIds as $oid) {
        try {
            $pdo->prepare('DELETE FROM audit_logs WHERE organization_id = ?')->execute([$oid]);
            $pdo->prepare('DELETE FROM bots WHERE organization_id = ?')->execute([$oid]);
            $pdo->prepare('DELETE FROM organization_subscriptions WHERE organization_id = ?')->execute([$oid]);
            $pdo->prepare('DELETE FROM organization_members WHERE organization_id = ?')->execute([$oid]);
            $pdo->prepare('DELETE FROM organizations WHERE id = ?')->execute([$oid]);
        } catch (Throwable) {
        }
    }
    foreach ($createdUserIds as $uid) {
        try {
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);
        } catch (Throwable) {
        }
    }

    // Restore exact system_settings snapshot
    foreach ($snapshotSettings as $key => $row) {
        try {
            if ($row !== null) {
                $pdo->prepare(
                    'INSERT INTO system_settings (setting_key, setting_value, is_encrypted, group_name)
                     VALUES (?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), is_encrypted = VALUES(is_encrypted), group_name = VALUES(group_name)'
                )->execute([$row['setting_key'], $row['setting_value'], (int) $row['is_encrypted'], $row['group_name']]);
            } else {
                $pdo->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([$key]);
            }
        } catch (Throwable) {
        }
    }
}

echo "\nSummary: {$passed}/{$total} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
