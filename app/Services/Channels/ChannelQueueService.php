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
    public const STUCK_LOCK_MINUTES = 5;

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
                error_log('ChannelQueueService Redis lPush fallback to MySQL: ' . $e->getMessage());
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
     * - If the supervised CLI worker heartbeat is alive in Redis, returns immediately.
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
                // Pop up to 5 pointers in case already claimed or stale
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
                error_log('ChannelQueueService Redis rPop fallback to MySQL: ' . $e->getMessage());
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
     * Transition a failing job to `retrying` with exponential backoff or `dead_letter`/`failed`
     * when retry budget is exhausted.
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
        $cleanError = mb_substr($errorMessage, 0, 1000);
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

    public static function writeWorkerHeartbeat(string $workerId, int $ttlSeconds = 30): bool
    {
        if (!RedisService::isConfigured()) {
            return false;
        }
        $payload = json_encode([
            'worker_id' => $workerId,
            'ts' => time(),
            'iso' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);
        return $payload !== false && RedisService::setex(self::REDIS_WORKER_HEARTBEAT_KEY, max(10, $ttlSeconds), $payload);
    }

    public static function clearWorkerHeartbeat(): void
    {
        if (RedisService::isConfigured()) {
            RedisService::del(self::REDIS_WORKER_HEARTBEAT_KEY);
        }
    }

    public static function isWorkerAlive(): bool
    {
        if (!RedisService::isConfigured()) {
            return false;
        }
        $raw = RedisService::get(self::REDIS_WORKER_HEARTBEAT_KEY);
        return $raw !== null && $raw !== '';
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
        $heartbeatRaw = ($redisConfigured && $redisStatus !== 'unavailable') ? RedisService::get(self::REDIS_WORKER_HEARTBEAT_KEY) : null;
        $heartbeat = is_string($heartbeatRaw) && $heartbeatRaw !== '' ? (json_decode($heartbeatRaw, true) ?: ['raw' => $heartbeatRaw]) : null;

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
            'worker_alive' => $heartbeat !== null,
            'worker_heartbeat' => $heartbeat,
        ];
    }

    private static function generateUuidV4(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
