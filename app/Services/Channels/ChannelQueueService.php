<?php

declare(strict_types=1);

namespace App\Services\Channels;

use App\Database\Database;
use App\Services\RedisService;
use PDO;
use Throwable;

/**
 * Dedicated multi-channel job queue backed by Redis (`monkitx:queue:channels`)
 * with MySQL (`channel_jobs`) as the durable fallback, dedup, retry, and DLQ store.
 *
 * Strictly isolated from document ingestion queues (`monkitx:queue:documents`).
 */
class ChannelQueueService
{
    public const REDIS_QUEUE_KEY = 'monkitx:queue:channels';
    public const REDIS_WORKER_HEARTBEAT_KEY = 'monkitx:worker:channels:alive';
    public const DAEMON_SINGLETON_LOCK = 'monkitx_channel_worker_daemon';
    public const DB_HEARTBEAT_SETTING_KEY = 'runtime.channel_worker.heartbeat';
    public const STUCK_LOCK_MINUTES = 5;

    private static ?PDO $daemonLockPdo = null;
    private static ?string $daemonLockOwner = null;

    /**
     * Acquire the process-level daemon singleton advisory lock on a dedicated MySQL session.
     * Prevents two persistent daemon instances from polling/processing concurrently.
     */
    public static function acquireDaemonSingletonLock(string $workerId, int $waitSeconds = 1): bool
    {
        $cleanId = mb_substr(trim($workerId), 0, 64);
        if ($cleanId === '') {
            return false;
        }

        if (self::$daemonLockPdo !== null && self::$daemonLockOwner === $cleanId) {
            if (self::verifyDaemonSingletonLock(false)) {
                return true;
            }
        }

        $lockPdo = null;
        try {
            $lockPdo = Database::createFreshConnection();
            $wait = max(0, min(5, $waitSeconds));
            $stmt = $lockPdo->prepare('SELECT GET_LOCK(?, ?)');
            $stmt->execute([self::DAEMON_SINGLETON_LOCK, $wait]);
            $acquired = ((int) $stmt->fetchColumn()) === 1;

            if ($acquired) {
                self::$daemonLockPdo = $lockPdo;
                self::$daemonLockOwner = $cleanId;
                return true;
            }
        } catch (Throwable $e) {
            error_log('[ChannelWorker] Singleton lock acquisition error: ' . ChannelErrorSanitizer::sanitize($e->getMessage()));
        }

        $lockPdo = null;
        return false;
    }

    /**
     * Verify this process's dedicated MySQL session still holds the daemon singleton lock.
     * Recovers cleanly if the lock connection dropped transiently while no rival owns it.
     */
    public static function verifyDaemonSingletonLock(bool $allowReacquire = true): bool
    {
        if (self::$daemonLockPdo === null || self::$daemonLockOwner === null) {
            return false;
        }

        try {
            $stmt = self::$daemonLockPdo->prepare('SELECT IS_USED_LOCK(?) = CONNECTION_ID()');
            $stmt->execute([self::DAEMON_SINGLETON_LOCK]);
            if (((int) $stmt->fetchColumn()) === 1) {
                return true;
            }
        } catch (Throwable $e) {
            if ($allowReacquire && Database::isConnectionLoss($e)) {
                $owner = self::$daemonLockOwner;
                self::$daemonLockPdo = null;
                self::$daemonLockOwner = null;
                return self::acquireDaemonSingletonLock($owner, 1);
            }
            return false;
        }

        return false;
    }

    /**
     * Release the daemon singleton advisory lock cleanly on graceful shutdown.
     */
    public static function releaseDaemonSingletonLock(): void
    {
        if (self::$daemonLockPdo !== null) {
            try {
                $stmt = self::$daemonLockPdo->prepare('SELECT RELEASE_LOCK(?)');
                $stmt->execute([self::DAEMON_SINGLETON_LOCK]);
            } catch (Throwable) {
            }
        }
        self::$daemonLockPdo = null;
        self::$daemonLockOwner = null;
    }

    public static function getOwnedDaemonWorkerId(): ?string
    {
        return self::$daemonLockOwner;
    }

    /**
     * Enqueue an async channel job idempotently.
     * Always persists to `channel_jobs` first, then signals Redis when configured/healthy.
     *
     * @param array<string, mixed> $payload
     * @return array{enqueued: bool, duplicate: bool, job_id: int, job_uuid: string, backend: string}
     */
    public static function enqueue(
        PDO $pdo,
        string $channelType,
        string $jobType,
        array $payload,
        string $dedupKey,
        int $organizationId = 0,
        ?int $channelIntegrationId = null,
        ?int $webhookEventId = null,
        int $maxAttempts = 3,
        ?bool $forceRedisAvailable = null,
        int $delaySeconds = 0
    ): array {
        $cleanDedup = trim($dedupKey) ?: ('job_' . hash('sha256', json_encode($payload) ?: uniqid('', true)));
        $jobUuid = self::generateUuidV4();
        $payloadJson = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($payloadJson === false) {
            $payloadJson = '{}';
        }
        $delay = max(0, min(86400 * 7, $delaySeconds));
        $availableAtUtc = gmdate('Y-m-d H:i:s', time() + $delay);

        $ins = $pdo->prepare(
            'INSERT IGNORE INTO channel_jobs
                (job_uuid, dedup_key, organization_id, channel_integration_id, webhook_event_id,
                 channel_type, job_type, payload, status, attempts, max_attempts, available_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, "pending", 0, ?, ?)'
        );
        $ins->execute([
            $jobUuid,
            mb_substr($cleanDedup, 0, 255),
            max(0, $organizationId),
            $channelIntegrationId && $channelIntegrationId > 0 ? $channelIntegrationId : null,
            $webhookEventId && $webhookEventId > 0 ? $webhookEventId : null,
            strtolower(trim($channelType)),
            trim($jobType) ?: 'inbound_message',
            $payloadJson,
            max(1, min(10, $maxAttempts)),
            $availableAtUtc,
        ]);

        if ($ins->rowCount() === 0) {
            $existStmt = $pdo->prepare('SELECT id, job_uuid, status FROM channel_jobs WHERE dedup_key = ? LIMIT 1');
            $existStmt->execute([mb_substr($cleanDedup, 0, 255)]);
            $existing = $existStmt->fetch(PDO::FETCH_ASSOC);

            return [
                'enqueued' => false,
                'duplicate' => true,
                'job_id' => $existing ? (int) $existing['id'] : 0,
                'job_uuid' => $existing ? (string) $existing['job_uuid'] : $jobUuid,
                'backend' => 'mysql_dedup',
            ];
        }

        $jobId = (int) $pdo->lastInsertId();
        $backend = $delay > 0 ? 'mysql_delayed' : 'mysql';

        $useRedis = ($delay === 0) && ($forceRedisAvailable ?? RedisService::isConfigured());
        if ($useRedis) {
            try {
                $redisMsg = json_encode([
                    'job_id' => $jobId,
                    'job_uuid' => $jobUuid,
                    'channel_type' => strtolower(trim($channelType)),
                    'queued_at' => time(),
                ]);
                if ($redisMsg !== false && RedisService::lPush(self::REDIS_QUEUE_KEY, $redisMsg) !== null) {
                    $backend = 'redis+mysql';
                }
            } catch (Throwable $e) {
                error_log('ChannelQueueService Redis lPush fallback to MySQL: ' . ChannelErrorSanitizer::sanitize($e->getMessage()));
            }
        }

        return [
            'enqueued' => true,
            'duplicate' => false,
            'job_id' => $jobId,
            'job_uuid' => $jobUuid,
            'backend' => $backend,
        ];
    }

    /**
     * Dispatch background worker execution when a webhook completes enqueueing.
     * - If the supervised CLI worker heartbeat is alive (Redis or MySQL fallback), returns immediately.
     * - Otherwise spawns a non-blocking single-job PHP CLI subprocess so webhooks
     *   still ACK immediately without synchronously running AI/RAG inside HTTP PHP-FPM.
     */
    public static function triggerWorkerAsync(int $jobId): bool
    {
        if (self::isWorkerAlive()) {
            return true;
        }

        $workerScript = '/var/www/html/scripts/channel_worker.php';
        if (!is_file($workerScript)) {
            $local = dirname(__DIR__, 3) . '/scripts/channel_worker.php';
            if (!is_file($local)) {
                return false;
            }
            $workerScript = $local;
        }

        $cmd = 'php ' . escapeshellarg($workerScript) . ' --once --job-id=' . max(1, $jobId);
        if (stripos(PHP_OS_FAMILY, 'Windows') !== false) {
            @pclose(@popen('start /B ' . $cmd, 'r'));
            return true;
        }

        @exec($cmd . ' > /dev/null 2>&1 &');
        return true;
    }

    /**
     * Atomically reserve the next eligible channel job from Redis pointer or MySQL fallback.
     *
     * @return array<string, mixed>|null
     */
    public static function reserveNext(
        PDO $pdo,
        string $workerId,
        ?int $specificJobId = null,
        ?bool $forceRedisAvailable = null
    ): ?array {
        if ($specificJobId !== null && $specificJobId > 0) {
            return self::claimById($pdo, $specificJobId, $workerId);
        }

        // First recover any stale locked jobs from crashed workers
        self::recoverStuckJobs($pdo);

        // Try Redis fast-path signal first
        $useRedis = $forceRedisAvailable ?? RedisService::isConfigured();
        if ($useRedis) {
            try {
                for ($i = 0; $i < 5; $i++) {
                    $raw = RedisService::rPop(self::REDIS_QUEUE_KEY);
                    if ($raw === null) {
                        break;
                    }
                    $decoded = json_decode($raw, true);
                    $hintId = is_array($decoded) ? (int) ($decoded['job_id'] ?? 0) : 0;
                    if ($hintId > 0) {
                        $claimed = self::claimById($pdo, $hintId, $workerId);
                        if ($claimed !== null) {
                            return $claimed;
                        }
                    }
                }
            } catch (Throwable $e) {
                error_log('ChannelQueueService Redis rPop fallback to MySQL: ' . ChannelErrorSanitizer::sanitize($e->getMessage()));
            }
        }

        // MySQL authoritative poll (handles due scheduled/delayed jobs & retries seamlessly in UTC)
        $candStmt = $pdo->prepare(
            'SELECT id
             FROM channel_jobs
             WHERE status IN ("pending", "retrying")
               AND (available_at IS NULL OR available_at <= UTC_TIMESTAMP())
               AND locked_at IS NULL
             ORDER BY available_at ASC, id ASC
             LIMIT 5'
        );
        $candStmt->execute();
        $ids = $candStmt->fetchAll(PDO::FETCH_COLUMN);

        foreach ($ids as $id) {
            $claimed = self::claimById($pdo, (int) $id, $workerId);
            if ($claimed !== null) {
                return $claimed;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function claimById(PDO $pdo, int $jobId, string $workerId): ?array
    {
        if ($jobId <= 0) {
            return null;
        }

        $upd = $pdo->prepare(
            'UPDATE channel_jobs
             SET status = "running",
                 locked_at = UTC_TIMESTAMP(),
                 locked_by = ?,
                 attempts = attempts + 1
             WHERE id = ?
               AND status IN ("pending", "retrying")
               AND (available_at IS NULL OR available_at <= UTC_TIMESTAMP())
               AND (locked_at IS NULL OR locked_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . self::STUCK_LOCK_MINUTES . ' MINUTE))'
        );
        $upd->execute([mb_substr($workerId, 0, 64), $jobId]);

        if ($upd->rowCount() !== 1) {
            return null;
        }

        $stmt = $pdo->prepare('SELECT * FROM channel_jobs WHERE id = ? LIMIT 1');
        $stmt->execute([$jobId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        $row['payload_decoded'] = json_decode((string) ($row['payload'] ?? '{}'), true) ?: [];
        return $row;
    }

    public static function markCompleted(PDO $pdo, int $jobId): void
    {
        $pdo->prepare(
            'UPDATE channel_jobs
             SET status = "completed",
                 locked_at = NULL,
                 locked_by = NULL,
                 completed_at = UTC_TIMESTAMP(),
                 error_message = NULL
             WHERE id = ?'
        )->execute([$jobId]);
    }

    /**
     * Transition a job directly to terminal `failed` state without consuming remaining retry attempts.
     *
     * @return array{final_status: string, delay_seconds: int}
     */
    public static function markFailedPermanently(
        PDO $pdo,
        int $jobId,
        string $errorMessage,
        ?int $webhookEventId = null
    ): array {
        $cleanError = ChannelErrorSanitizer::sanitize($errorMessage, [], 1000);
        if ($cleanError === '') {
            $cleanError = 'Permanent job failure';
        }

        $pdo->prepare(
            'UPDATE channel_jobs
             SET status = "failed",
                 locked_at = NULL,
                 locked_by = NULL,
                 error_message = ?
             WHERE id = ?'
        )->execute([$cleanError, $jobId]);

        if ($webhookEventId !== null && $webhookEventId > 0) {
            ChannelWebhookEventService::markFailed($pdo, $webhookEventId, $cleanError);
        }

        return ['final_status' => 'failed', 'delay_seconds' => 0];
    }

    /**
     * Transition a failing job to `retrying` with exponential backoff or `failed`
     * when retry budget is exhausted. Always sanitizes persisted error messages.
     *
     * @return array{final_status: string, delay_seconds: int}
     */
    public static function markFailedOrRetry(
        PDO $pdo,
        int $jobId,
        int $attempts,
        int $maxAttempts,
        string $errorMessage,
        ?int $overrideDelaySeconds = null
    ): array {
        $cleanError = ChannelErrorSanitizer::sanitize($errorMessage, [], 1000);
        if ($attempts < $maxAttempts) {
            $delaySeconds = $overrideDelaySeconds !== null
                ? max(1, min(3600, $overrideDelaySeconds))
                : (int) min(1800, 15 * (2 ** max(0, $attempts - 1)));
            $nextAt = gmdate('Y-m-d H:i:s', time() + $delaySeconds);

            $pdo->prepare(
                'UPDATE channel_jobs
                 SET status = "retrying",
                     available_at = ?,
                     locked_at = NULL,
                     locked_by = NULL,
                     error_message = ?
                 WHERE id = ?'
            )->execute([$nextAt, $cleanError, $jobId]);

            return ['final_status' => 'retrying', 'delay_seconds' => $delaySeconds];
        }

        $pdo->prepare(
            'UPDATE channel_jobs
             SET status = "failed",
                 locked_at = NULL,
                 locked_by = NULL,
                 error_message = ?
             WHERE id = ?'
        )->execute([$cleanError, $jobId]);

        return ['final_status' => 'failed', 'delay_seconds' => 0];
    }

    /**
     * Recover stuck running jobs whose worker died past the lock lease window.
     */
    public static function recoverStuckJobs(PDO $pdo): int
    {
        $stmt = $pdo->prepare(
            'UPDATE channel_jobs
             SET status = CASE WHEN attempts < max_attempts THEN "retrying" ELSE "failed" END,
                 available_at = UTC_TIMESTAMP(),
                 locked_at = NULL,
                 locked_by = NULL,
                 error_message = COALESCE(error_message, "Recovered after stale worker lock lease")
             WHERE status = "running"
               AND locked_at IS NOT NULL
               AND locked_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . self::STUCK_LOCK_MINUTES . ' MINUTE)'
        );
        $stmt->execute();
        return $stmt->rowCount();
    }

    /**
     * Write dual Redis + persistent `system_settings` worker heartbeat in UTC.
     * Enforces singleton ownership when a competing daemon already holds `DAEMON_SINGLETON_LOCK`.
     *
     * @param array<string, mixed> $extraMeta
     */
    public static function writeWorkerHeartbeat(
        string $workerId,
        int $ttlSeconds = 30,
        array $extraMeta = [],
        ?PDO $pdo = null
    ): bool {
        $cleanId = mb_substr(trim($workerId), 0, 64);
        if ($cleanId === '') {
            return false;
        }

        $ttl = max(10, min(300, $ttlSeconds));
        $now = time();

        $redisConfigured = RedisService::isConfigured();
        $redisAvailable = false;
        if ($redisConfigured) {
            try {
                $redisAvailable = RedisService::ping();
            } catch (Throwable) {
                $redisAvailable = false;
            }
        }

        $mode = $redisAvailable ? 'redis+mysql' : 'mysql_fallback';
        if (!empty($extraMeta['mode'])) {
            $mode = mb_substr((string) $extraMeta['mode'], 0, 32);
        }

        $payloadArr = [
            'worker_id' => $cleanId,
            'host' => mb_substr((string) (gethostname() ?: 'php'), 0, 64),
            'pid' => (int) ($extraMeta['pid'] ?? getmypid()),
            'status' => 'alive',
            'mode' => $mode,
            'started_at_utc' => (string) ($extraMeta['started_at_utc'] ?? gmdate('Y-m-d\TH:i:s\Z', $now)),
            'last_heartbeat_utc' => gmdate('Y-m-d\TH:i:s\Z', $now),
            'ts' => $now,
            'iso' => gmdate('Y-m-d\TH:i:s\Z', $now),
            'expires_at_ts' => $now + $ttl,
            'expires_at_utc' => gmdate('Y-m-d\TH:i:s\Z', $now + $ttl),
        ];

        $payloadJson = json_encode($payloadArr, JSON_UNESCAPED_SLASHES);
        if ($payloadJson === false) {
            return false;
        }

        // Prevent a non-owner process from overwriting an active singleton daemon's heartbeat
        if (self::$daemonLockOwner !== null && self::$daemonLockOwner !== $cleanId) {
            return false;
        }

        try {
            $db = $pdo ?? Database::getConnection();
            if (self::$daemonLockOwner === null) {
                $freeStmt = $db->prepare('SELECT IS_FREE_LOCK(?)');
                $freeStmt->execute([self::DAEMON_SINGLETON_LOCK]);
                $lockIsFree = ((int) $freeStmt->fetchColumn()) === 1;
                if (!$lockIsFree) {
                    $existingDb = self::readDbHeartbeat($db);
                    if ($existingDb !== null && ($existingDb['worker_id'] ?? '') !== '' && ($existingDb['worker_id'] ?? '') !== $cleanId) {
                        return false;
                    }
                }
            }
        } catch (Throwable) {
            $db = null;
        }

        $redisOk = false;
        if ($redisAvailable) {
            $redisOk = RedisService::setex(self::REDIS_WORKER_HEARTBEAT_KEY, $ttl, $payloadJson);
        }

        $dbOk = false;
        try {
            $db = $pdo ?? Database::getConnection();
            $stmt = $db->prepare(
                'INSERT INTO system_settings (setting_key, setting_value, is_encrypted, group_name)
                 VALUES (?, ?, 0, "runtime")
                 ON DUPLICATE KEY UPDATE
                     setting_value = VALUES(setting_value),
                     group_name = "runtime"'
            );
            $stmt->execute([self::DB_HEARTBEAT_SETTING_KEY, $payloadJson]);
            $dbOk = true;
        } catch (Throwable $e) {
            error_log('ChannelQueueService DB heartbeat write warning: ' . ChannelErrorSanitizer::sanitize($e->getMessage()));
        }

        return $redisOk || $dbOk;
    }

    /**
     * Clear active worker heartbeat from Redis & `system_settings`.
     * When `$onlyWorkerId` is supplied, clears only if the stored heartbeat belongs to that worker.
     */
    public static function clearWorkerHeartbeat(?PDO $pdo = null, ?string $onlyWorkerId = null): void
    {
        $cleanFilter = $onlyWorkerId !== null ? mb_substr(trim($onlyWorkerId), 0, 64) : null;

        if (RedisService::isConfigured()) {
            try {
                if ($cleanFilter === null) {
                    RedisService::del(self::REDIS_WORKER_HEARTBEAT_KEY);
                } else {
                    $raw = RedisService::get(self::REDIS_WORKER_HEARTBEAT_KEY);
                    $dec = is_string($raw) ? json_decode($raw, true) : null;
                    if (!is_array($dec) || ($dec['worker_id'] ?? '') === $cleanFilter) {
                        RedisService::del(self::REDIS_WORKER_HEARTBEAT_KEY);
                    }
                }
            } catch (Throwable) {
            }
        }

        try {
            $db = $pdo ?? Database::getConnection();
            if ($cleanFilter === null) {
                $db->prepare('DELETE FROM system_settings WHERE setting_key = ?')
                    ->execute([self::DB_HEARTBEAT_SETTING_KEY]);
            } else {
                $existing = self::readDbHeartbeat($db, false);
                if ($existing === null || ($existing['worker_id'] ?? '') === $cleanFilter) {
                    $db->prepare('DELETE FROM system_settings WHERE setting_key = ?')
                        ->execute([self::DB_HEARTBEAT_SETTING_KEY]);
                }
            }
        } catch (Throwable) {
        }
    }

    /**
     * Read live non-expired worker heartbeat from Redis first, falling back seamlessly to MySQL.
     *
     * @return array<string, mixed>|null
     */
    public static function readWorkerHeartbeat(?PDO $pdo = null): ?array
    {
        if (RedisService::isConfigured()) {
            try {
                $raw = RedisService::get(self::REDIS_WORKER_HEARTBEAT_KEY);
                if (is_string($raw) && $raw !== '') {
                    $decoded = json_decode($raw, true);
                    if (is_array($decoded)) {
                        $exp = isset($decoded['expires_at_ts']) ? (int) $decoded['expires_at_ts'] : 0;
                        if ($exp === 0 || $exp > time()) {
                            $decoded['source'] = 'redis';
                            return $decoded;
                        }
                    } else {
                        return ['raw' => $raw, 'source' => 'redis'];
                    }
                }
            } catch (Throwable) {
            }
        }

        try {
            $db = $pdo ?? Database::getConnection();
            $dbHb = self::readDbHeartbeat($db, true);
            if ($dbHb !== null) {
                $dbHb['source'] = 'mysql_fallback';
                return $dbHb;
            }
        } catch (Throwable) {
        }

        return null;
    }

    public static function isWorkerAlive(?PDO $pdo = null): bool
    {
        return self::readWorkerHeartbeat($pdo) !== null;
    }

    /**
     * Summarize channel queue & worker status for `/api/health.php`.
     *
     * @return array<string, mixed>
     */
    public static function getHealthStats(?PDO $pdo = null): array
    {
        $pdo = $pdo ?? Database::getConnection();
        $stmt = $pdo->query(
            'SELECT
                COUNT(CASE WHEN status = "pending" THEN 1 END) AS pending,
                COUNT(CASE WHEN status = "running" THEN 1 END) AS running,
                COUNT(CASE WHEN status = "retrying" THEN 1 END) AS retrying,
                COUNT(CASE WHEN status = "failed" THEN 1 END) AS failed,
                COUNT(CASE WHEN status = "running" AND locked_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . self::STUCK_LOCK_MINUTES . ' MINUTE) THEN 1 END) AS stuck
             FROM channel_jobs'
        );
        $counts = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $redisConfigured = RedisService::isConfigured();
        $redisStatus = $redisConfigured ? (RedisService::getHealth()['status'] ?? 'unknown') : 'not_configured';
        $redisQueueLen = ($redisConfigured && $redisStatus !== 'unavailable') ? RedisService::lLen(self::REDIS_QUEUE_KEY) : null;
        $heartbeat = self::readWorkerHeartbeat($pdo);

        return [
            'status' => ((int) ($counts['stuck'] ?? 0) > 20) ? 'warning' : 'ok',
            'pending' => (int) ($counts['pending'] ?? 0),
            'running' => (int) ($counts['running'] ?? 0),
            'retrying' => (int) ($counts['retrying'] ?? 0),
            'failed' => (int) ($counts['failed'] ?? 0),
            'stuck' => (int) ($counts['stuck'] ?? 0),
            'redis_configured' => $redisConfigured,
            'redis_status' => $redisStatus,
            'redis_queue_depth' => $redisQueueLen,
            'mysql_fallback_active' => ($redisConfigured && $redisStatus === 'unavailable'),
            'worker_alive' => $heartbeat !== null,
            'heartbeat_source' => $heartbeat['source'] ?? null,
            'worker_heartbeat' => $heartbeat,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function readDbHeartbeat(PDO $pdo, bool $requireFresh = true): ?array
    {
        $stmt = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1');
        $stmt->execute([self::DB_HEARTBEAT_SETTING_KEY]);
        $raw = $stmt->fetchColumn();
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }
        if ($requireFresh) {
            $exp = (int) ($decoded['expires_at_ts'] ?? 0);
            if ($exp <= time()) {
                return null;
            }
        }
        return $decoded;
    }

    private static function generateUuidV4(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
