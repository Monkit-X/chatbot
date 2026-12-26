<?php

declare(strict_types=1);

namespace App\Services\Channels;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

/**
 * Persistent UTC scheduler state, cadence calculation, missed-run coalescing,
 * per-task advisory locking, and bounded exponential failure backoff (Phase 4 Stage 3 - G4).
 *
 * Stores one compact structured JSON document per task in `system_settings`
 * under `runtime.channel_scheduler.task.<task_id>` (`group_name = 'runtime'`).
 * Never touches `runtime.channel_worker.heartbeat` and never uses read-modify-write
 * across tasks, preventing cross-task state overwrites.
 */
class ChannelSchedulerService
{
    public const SETTING_PREFIX = 'runtime.channel_scheduler.task.';

    /**
     * Authoritative task definitions matching existing codebase cadences & locks:
     * - recovery_sweep / gmail_maintenance / microsoft_maintenance: 60s (matches channel_worker & channel_maintenance)
     * - scheduled_deletion_purge: 3600s (matches purge_scheduled_deletions.php hourly cron schedule)
     *
     * @var array<string, array{cadence_seconds: int, min_backoff_seconds: int, max_backoff_seconds: int, lock_name: string}>
     */
    public const TASKS = [
        'recovery_sweep' => [
            'cadence_seconds' => 60,
            'min_backoff_seconds' => 60,
            'max_backoff_seconds' => 900,
            'lock_name' => 'monkitx_sched_recovery_sweep',
        ],
        'gmail_maintenance' => [
            'cadence_seconds' => 60,
            'min_backoff_seconds' => 60,
            'max_backoff_seconds' => 1800,
            'lock_name' => 'monkitx_sched_gmail_maintenance',
        ],
        'microsoft_maintenance' => [
            'cadence_seconds' => 60,
            'min_backoff_seconds' => 60,
            'max_backoff_seconds' => 1800,
            'lock_name' => 'monkitx_sched_microsoft_maintenance',
        ],
        'scheduled_deletion_purge' => [
            'cadence_seconds' => 3600,
            'min_backoff_seconds' => 300,
            'max_backoff_seconds' => 21600,
            'lock_name' => 'monkitx_scheduled_deletion_purge',
        ],
    ];

    /** @var array<int, string> */
    public const DEFAULT_ORDER = [
        'recovery_sweep',
        'gmail_maintenance',
        'microsoft_maintenance',
        'scheduled_deletion_purge',
    ];

    /**
     * Return registered task definition or null when unknown.
     *
     * @return array{cadence_seconds: int, min_backoff_seconds: int, max_backoff_seconds: int, lock_name: string}|null
     */
    public static function getTaskDefinition(string $taskName): ?array
    {
        return self::TASKS[$taskName] ?? null;
    }

    public static function settingKeyForTask(string $taskName): string
    {
        return self::SETTING_PREFIX . $taskName;
    }

    public static function formatUtc(int $timestamp): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $timestamp);
    }

    public static function parseUtcTimestamp(?string $iso): ?int
    {
        if ($iso === null) {
            return null;
        }
        $trimmed = trim($iso);
        if ($trimmed === '') {
            return null;
        }

        $utc = new DateTimeZone('UTC');
        $dt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $trimmed, $utc);
        if ($dt instanceof DateTimeImmutable) {
            return $dt->getTimestamp();
        }

        try {
            $parsed = new DateTimeImmutable($trimmed, $utc);
            return $parsed->getTimestamp();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Load persisted state for one task directly from MySQL `system_settings` (bypassing caches).
     *
     * @return array<string, mixed>
     */
    public static function readTaskState(PDO $pdo, string $taskName): array
    {
        $def = self::getTaskDefinition($taskName);
        if ($def === null) {
            throw new \InvalidArgumentException("Unknown scheduler task: {$taskName}");
        }

        $default = [
            'task' => $taskName,
            'cadence_seconds' => $def['cadence_seconds'],
            'lock_name' => $def['lock_name'],
            'last_run_at' => null,
            'next_run_at' => null,
            'last_status' => 'never_run',
            'last_error' => null,
            'last_duration_ms' => 0,
            'consecutive_failures' => 0,
            'last_success_at' => null,
            'last_recovered_from_missed_at' => null,
            'missed_run_recovered' => false,
            'missed_by_seconds' => 0,
            'last_result' => [],
            'updated_at' => null,
        ];

        try {
            $stmt = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1');
            $stmt->execute([self::settingKeyForTask($taskName)]);
            $raw = $stmt->fetchColumn();
            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    return array_merge($default, $decoded, [
                        'task' => $taskName,
                        'cadence_seconds' => $def['cadence_seconds'],
                        'lock_name' => $def['lock_name'],
                    ]);
                }
            }
        } catch (Throwable) {
        }

        return $default;
    }

    /**
     * Load persisted telemetry for all registered scheduler tasks.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function readAllTaskStates(PDO $pdo): array
    {
        $out = [];
        foreach (self::DEFAULT_ORDER as $taskName) {
            $out[$taskName] = self::readTaskState($pdo, $taskName);
        }
        return $out;
    }

    /**
     * Atomically persist a single task's telemetry row in `system_settings`.
     * Uses `INSERT ... ON DUPLICATE KEY UPDATE` keyed per task so concurrent updates
     * on different tasks cannot overwrite one another.
     *
     * @param array<string, mixed> $state
     */
    public static function writeTaskState(PDO $pdo, string $taskName, array $state): void
    {
        $def = self::getTaskDefinition($taskName);
        if ($def === null) {
            throw new \InvalidArgumentException("Unknown scheduler task: {$taskName}");
        }

        $key = self::settingKeyForTask($taskName);
        $state['task'] = $taskName;
        $state['cadence_seconds'] = $def['cadence_seconds'];
        $state['lock_name'] = $def['lock_name'];
        if (!empty($state['last_error']) && is_string($state['last_error'])) {
            $state['last_error'] = ChannelErrorSanitizer::sanitize($state['last_error'], [], 500);
        } else {
            $state['last_error'] = null;
        }
        if (empty($state['updated_at'])) {
            $state['updated_at'] = self::formatUtc(time());
        }

        $json = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return;
        }

        $stmt = $pdo->prepare(
            'INSERT INTO system_settings (setting_key, setting_value, is_encrypted, group_name)
             VALUES (?, ?, 0, "runtime")
             ON DUPLICATE KEY UPDATE
                setting_value = VALUES(setting_value),
                is_encrypted = 0,
                group_name = "runtime",
                updated_at = CURRENT_TIMESTAMP'
        );
        $stmt->execute([
            $key,
            $json,
        ]);
    }

    /**
     * Determine whether a task is due at `$nowTs`, plus missed-run recovery metadata.
     * Coalesces arbitrarily long downtime windows into a single overdue execution.
     *
     * @param array<string, mixed> $state
     * @return array{due: bool, reason: string, missed_run_recovered: bool, missed_by_seconds: int}
     */
    public static function evaluateDueState(string $taskName, array $state, bool $respectSchedule = true, ?int $nowTs = null): array
    {
        $now = $nowTs ?? time();
        $lastStatus = (string) ($state['last_status'] ?? 'never_run');
        $failures = (int) ($state['consecutive_failures'] ?? 0);
        $nextRunIso = isset($state['next_run_at']) && is_string($state['next_run_at']) ? $state['next_run_at'] : null;
        $nextRunTs = self::parseUtcTimestamp($nextRunIso);

        if ($lastStatus === 'permanent_failed' && $nextRunTs === null) {
            return [
                'due' => false,
                'reason' => 'permanent_failed_halted',
                'missed_run_recovered' => false,
                'missed_by_seconds' => 0,
            ];
        }

        // First-run tasks (next_run_at unset) are immediately due
        if ($nextRunTs === null) {
            return [
                'due' => true,
                'reason' => 'initial_run',
                'missed_run_recovered' => false,
                'missed_by_seconds' => 0,
            ];
        }

        $overdueSeconds = max(0, $now - $nextRunTs);
        if ($now >= $nextRunTs) {
            return [
                'due' => true,
                'reason' => $overdueSeconds > 5 ? 'overdue_missed_run' : 'scheduled_due',
                'missed_run_recovered' => $overdueSeconds > 5,
                'missed_by_seconds' => $overdueSeconds,
            ];
        }

        // In active failure backoff: respect next_run_at strictly for scheduled runs;
        // scheduled_deletion_purge always enforces its hourly/backoff schedule unless forced directly
        if ($respectSchedule || $failures > 0 || $taskName === 'scheduled_deletion_purge') {
            return [
                'due' => false,
                'reason' => $failures > 0 ? 'backoff_active' : 'not_yet_due',
                'missed_run_recovered' => false,
                'missed_by_seconds' => 0,
            ];
        }

        // Direct on-demand maintenance invocation (e.g., --once CLI or legacy API caller) when healthy
        return [
            'due' => true,
            'reason' => 'manual_on_demand',
            'missed_run_recovered' => false,
            'missed_by_seconds' => 0,
        ];
    }

    /**
     * Compute bounded exponential backoff delay in seconds for transient task failures.
     */
    public static function computeBackoffSeconds(string $taskName, int $consecutiveFailures): int
    {
        $def = self::getTaskDefinition($taskName);
        if ($def === null) {
            return 60;
        }
        $min = max(1, (int) $def['min_backoff_seconds']);
        $max = max($min, (int) $def['max_backoff_seconds']);
        $exp = max(0, min(16, $consecutiveFailures - 1));
        return (int) min($max, $min * (2 ** $exp));
    }

    /**
     * Classify permanent configuration/logic errors that must NOT enter retry loops.
     */
    public static function isPermanentFailure(Throwable $e): bool
    {
        if (
            $e instanceof PermanentChannelException
            || $e instanceof \InvalidArgumentException
            || $e instanceof \LogicException
        ) {
            return true;
        }
        $prev = $e->getPrevious();
        return $prev instanceof Throwable ? self::isPermanentFailure($prev) : false;
    }

    /**
     * Try acquiring a non-blocking MySQL advisory lock for an individual scheduler task.
     */
    public static function acquireTaskLock(PDO $pdo, string $lockName): bool
    {
        try {
            $stmt = $pdo->prepare('SELECT GET_LOCK(?, 0)');
            $stmt->execute([$lockName]);
            return ((int) $stmt->fetchColumn()) === 1;
        } catch (Throwable) {
            return false;
        }
    }

    public static function releaseTaskLock(PDO $pdo, string $lockName): void
    {
        try {
            $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $stmt->execute([$lockName]);
        } catch (Throwable) {
        }
    }

    /**
     * Execute one registered task safely with advisory lock, UTC cadence,
     * missed-run recovery telemetry, failure isolation, and backoff persistence.
     *
     * @param callable(): array<string, mixed> $runner
     * @return array<string, mixed>
     */
    public static function runTask(
        PDO $pdo,
        string $taskName,
        callable $runner,
        bool $respectSchedule = true,
        ?int $nowTs = null
    ): array {
        $def = self::getTaskDefinition($taskName);
        if ($def === null) {
            throw new \InvalidArgumentException("Unknown scheduler task: {$taskName}");
        }

        $now = $nowTs ?? time();
        $priorState = self::readTaskState($pdo, $taskName);
        $dueInfo = self::evaluateDueState($taskName, $priorState, $respectSchedule, $now);

        if (!$dueInfo['due']) {
            return [
                'executed' => false,
                'skipped_reason' => $dueInfo['reason'],
                'lock_acquired' => false,
                'state' => $priorState,
                'result' => [],
            ];
        }

        $lockName = $def['lock_name'];
        if (!self::acquireTaskLock($pdo, $lockName)) {
            return [
                'executed' => false,
                'skipped_reason' => 'lock_held',
                'lock_acquired' => false,
                'state' => $priorState,
                'result' => [],
            ];
        }

        $startedAtMicro = microtime(true);
        $nowIso = self::formatUtc($now);
        $cadence = (int) $def['cadence_seconds'];

        try {
            $result = $runner();
            $finishNow = $nowTs ?? time();
            $finishIso = self::formatUtc($finishNow);
            $durationMs = max(0, (int) round((microtime(true) - $startedAtMicro) * 1000));

            // Allow a task (e.g., non-prod deletion safety skip) to supply custom status while still succeeding cleanly
            $taskStatus = isset($result['_scheduler_status']) && is_string($result['_scheduler_status'])
                ? $result['_scheduler_status']
                : 'ok';
            $taskNote = isset($result['_scheduler_error']) && is_string($result['_scheduler_error'])
                ? ChannelErrorSanitizer::sanitize($result['_scheduler_error'], [], 500)
                : null;
            unset($result['_scheduler_status'], $result['_scheduler_error']);

            $nextRunIso = self::formatUtc($finishNow + $cadence);
            $newState = [
                'task' => $taskName,
                'cadence_seconds' => $cadence,
                'lock_name' => $lockName,
                'last_run_at' => $nowIso,
                'next_run_at' => $nextRunIso,
                'last_status' => $taskStatus,
                'last_error' => $taskNote,
                'last_duration_ms' => $durationMs,
                'consecutive_failures' => 0,
                'last_success_at' => $finishIso,
                'last_recovered_from_missed_at' => $dueInfo['missed_run_recovered']
                    ? $finishIso
                    : ($priorState['last_recovered_from_missed_at'] ?? null),
                'missed_run_recovered' => $dueInfo['missed_run_recovered'],
                'missed_by_seconds' => $dueInfo['missed_by_seconds'],
                'last_result' => $result,
                'updated_at' => $finishIso,
            ];

            self::writeTaskState($pdo, $taskName, $newState);

            return [
                'executed' => true,
                'skipped_reason' => null,
                'lock_acquired' => true,
                'state' => $newState,
                'result' => $result,
            ];
        } catch (Throwable $e) {
            $finishNow = $nowTs ?? time();
            $finishIso = self::formatUtc($finishNow);
            $durationMs = max(0, (int) round((microtime(true) - $startedAtMicro) * 1000));
            $safeErr = ChannelErrorSanitizer::sanitize($e->getMessage(), [], 500);
            if ($safeErr === '') {
                $safeErr = get_class($e);
            }

            $failures = ((int) ($priorState['consecutive_failures'] ?? 0)) + 1;
            $isPermanent = self::isPermanentFailure($e);

            if ($isPermanent) {
                $nextStatus = 'permanent_failed';
                $nextRunIso = null;
                $backoffDelay = 0;
            } else {
                $nextStatus = 'failed';
                $backoffDelay = self::computeBackoffSeconds($taskName, $failures);
                $nextRunIso = self::formatUtc($finishNow + $backoffDelay);
            }

            $failedState = [
                'task' => $taskName,
                'cadence_seconds' => $cadence,
                'lock_name' => $lockName,
                'last_run_at' => $nowIso,
                'next_run_at' => $nextRunIso,
                'last_status' => $nextStatus,
                'last_error' => $safeErr,
                'last_duration_ms' => $durationMs,
                'consecutive_failures' => $failures,
                'backoff_seconds' => $backoffDelay,
                'last_success_at' => $priorState['last_success_at'] ?? null,
                'last_recovered_from_missed_at' => $priorState['last_recovered_from_missed_at'] ?? null,
                'missed_run_recovered' => $dueInfo['missed_run_recovered'],
                'missed_by_seconds' => $dueInfo['missed_by_seconds'],
                'last_result' => [],
                'updated_at' => $finishIso,
            ];

            // Persist failure telemetry unless PDO itself disconnected
            try {
                self::writeTaskState($pdo, $taskName, $failedState);
            } catch (Throwable) {
            }

            fwrite(STDERR, "[ChannelScheduler] Task {$taskName} {$nextStatus} (failures={$failures}): {$safeErr}\n");

            if (\App\Database\Database::isConnectionLoss($e)) {
                throw $e;
            }

            return [
                'executed' => true,
                'skipped_reason' => null,
                'lock_acquired' => true,
                'state' => $failedState,
                'result' => [],
                'error' => $safeErr,
            ];
        } finally {
            self::releaseTaskLock($pdo, $lockName);
        }
    }
}
