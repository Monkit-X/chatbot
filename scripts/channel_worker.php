<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

ini_set('memory_limit', '512M');
set_time_limit(0);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;
use App\Services\Channels\ChannelErrorSanitizer;
use App\Services\Channels\ChannelMaintenanceService;
use App\Services\Channels\ChannelPipelineService;
use App\Services\Channels\ChannelQueueService;
use App\Services\Channels\ChannelWebhookEventService;
use App\Services\Channels\PermanentChannelException;
use App\Services\Channels\RetryableChannelException;
use App\Services\RedisService;

$once = in_array('--once', $argv, true);
$mysqlOnly = in_array('--mysql-fallback-only', $argv, true);
$maxJobs = 0;
$specificJobId = null;
$workerId = 'chan_worker_' . (gethostname() ?: 'php') . '_' . getmypid();

foreach ($argv as $arg) {
    if (str_starts_with($arg, '--max-jobs=')) {
        $maxJobs = max(1, (int) substr($arg, strlen('--max-jobs=')));
    } elseif (str_starts_with($arg, '--job-id=')) {
        $specificJobId = max(1, (int) substr($arg, strlen('--job-id=')));
    } elseif (str_starts_with($arg, '--worker-id=')) {
        $customId = trim(substr($arg, strlen('--worker-id=')));
        if ($customId !== '') {
            $workerId = mb_substr($customId, 0, 64);
        }
    }
}

$shouldStop = false;
if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function () use (&$shouldStop): void {
        $shouldStop = true;
    });
    pcntl_signal(SIGINT, static function () use (&$shouldStop): void {
        $shouldStop = true;
    });
}

$isOneShotJob = ($specificJobId !== null);
$isDaemonMode = (!$once && !$isOneShotJob);
$ownsDaemonLock = false;
$startedAtUtc = gmdate('Y-m-d\TH:i:s\Z');
$forceRedisFlag = $mysqlOnly ? false : null;

if ($isDaemonMode) {
    // Wait with bounded exponential backoff if MySQL is still booting
    $bootAttempt = 0;
    while (!$shouldStop) {
        $bootAttempt++;
        try {
            Database::connectWithRetry(2);
            break;
        } catch (Throwable $bootErr) {
            $safeBootErr = ChannelErrorSanitizer::sanitize($bootErr->getMessage());
            fwrite(STDERR, "[ChannelWorker] Startup DB connect retry #{$bootAttempt}: {$safeBootErr}\n");
            if ($bootAttempt >= 6) {
                exit(1);
            }
            sleep(min(15, 1 << ($bootAttempt - 1)));
        }
    }

    if ($shouldStop) {
        exit(0);
    }

    if (!ChannelQueueService::acquireDaemonSingletonLock($workerId, 1)) {
        fwrite(STDERR, "[ChannelWorker] Singleton daemon lock already held by another worker; exiting cleanly.\n");
        exit(2);
    }
    $ownsDaemonLock = true;

    register_shutdown_function(static function () use ($workerId): void {
        ChannelQueueService::clearWorkerHeartbeat(null, $workerId);
        ChannelQueueService::releaseDaemonSingletonLock();
    });

    // Write initial heartbeat immediately so health checks reflect alive worker on boot
    ChannelQueueService::writeWorkerHeartbeat($workerId, 30, [
        'started_at_utc' => $startedAtUtc,
        'pid' => getmypid(),
    ]);
}

$processed = 0;
$lastHeartbeat = $isDaemonMode ? time() : 0;
$lastMaintenanceAt = 0;
$dbBackoffSeconds = 1;

while (!$shouldStop) {
    $now = time();
    if ($isDaemonMode && ($now - $lastHeartbeat) >= 10) {
        // Reset per-request Redis circuit breaker so a long-lived worker recovers automatically after transient Redis outages
        RedisService::resetCircuit();
        if (!ChannelQueueService::verifyDaemonSingletonLock(true)) {
            fwrite(STDERR, "[ChannelWorker] Lost daemon singleton lock; stopping gracefully.\n");
            break;
        }
        try {
            $hbPdo = Database::getConnection();
        } catch (Throwable) {
            $hbPdo = null;
        }
        ChannelQueueService::writeWorkerHeartbeat($workerId, 30, [
            'started_at_utc' => $startedAtUtc,
            'pid' => getmypid(),
        ], $hbPdo);
        $lastHeartbeat = $now;
    }

    $pdo = null;
    try {
        $pdo = Database::getConnection();
        $dbBackoffSeconds = 1;
        if ($isDaemonMode && ($now - $lastMaintenanceAt) >= 60) {
            ChannelMaintenanceService::runDueTasks($pdo, true);
            $lastMaintenanceAt = $now;
        }
        $job = ChannelQueueService::reserveNext($pdo, $workerId, $specificJobId, $forceRedisFlag);
    } catch (Throwable $e) {
        $safePollErr = ChannelErrorSanitizer::sanitize($e->getMessage());
        fwrite(STDERR, "[ChannelWorker] Poll error: {$safePollErr}\n");
        if (Database::isConnectionLoss($e)) {
            Database::resetConnection();
            $sleepSec = $dbBackoffSeconds;
            $dbBackoffSeconds = min(15, max(1, $dbBackoffSeconds * 2));
        } else {
            $sleepSec = 1;
        }
        if ($once || $isOneShotJob) {
            exit(1);
        }
        sleep($sleepSec);
        continue;
    }

    if ($job === null) {
        if ($once || $isOneShotJob) {
            break;
        }
        usleep(350000);
        continue;
    }

    $jobId = (int) $job['id'];
    $attempts = (int) ($job['attempts'] ?? 1);
    $maxAttempts = (int) ($job['max_attempts'] ?? 3);
    $webhookEventId = !empty($job['webhook_event_id']) ? (int) $job['webhook_event_id'] : null;

    try {
        $result = ChannelPipelineService::executeJob($pdo, $job);
        ChannelQueueService::markCompleted($pdo, $jobId);
        fwrite(STDOUT, "[ChannelWorker] Completed job {$jobId} ({$job['channel_type']})\n");
    } catch (PermanentChannelException $pe) {
        $safePermErr = ChannelErrorSanitizer::sanitize($pe->getMessage());
        ChannelQueueService::markFailedPermanently($pdo, $jobId, $safePermErr, $webhookEventId);
        fwrite(STDERR, "[ChannelWorker] Job {$jobId} permanent_failed: {$safePermErr}\n");
    } catch (Throwable $e) {
        $safeErr = ChannelErrorSanitizer::sanitize($e->getMessage());
        $wasInTx = false;
        try {
            $wasInTx = $pdo->inTransaction();
        } catch (Throwable) {
        }

        if (Database::isConnectionLoss($e)) {
            Database::resetConnection();
            if ($wasInTx) {
                // Transaction state is uncertain on disconnect; never replay via retry or stuck-lock recovery
                $uncertainErr = 'DB connection lost during active transaction (uncertain database transaction state): ' . $safeErr;
                try {
                    $freshPdo = Database::connectWithRetry(3);
                    ChannelQueueService::markFailedPermanently($freshPdo, $jobId, $uncertainErr, $webhookEventId);
                    fwrite(STDERR, "[ChannelWorker] Job {$jobId} permanent_failed (uncertain tx state): {$safeErr}\n");
                } catch (Throwable $recErr) {
                    $safeRecErr = ChannelErrorSanitizer::sanitize($recErr->getMessage());
                    fwrite(STDERR, "[ChannelWorker] Job {$jobId} DB connection lost during active transaction and reconnect failed: {$safeRecErr}\n");
                }
            } else {
                try {
                    $freshPdo = Database::connectWithRetry(3);
                    $retryOutcome = ChannelQueueService::markFailedOrRetry($freshPdo, $jobId, $attempts, $maxAttempts, $safeErr, null);
                    if ($retryOutcome['final_status'] === 'failed' && $webhookEventId !== null) {
                        ChannelWebhookEventService::markFailed($freshPdo, $webhookEventId, $safeErr);
                    }
                    fwrite(STDERR, "[ChannelWorker] Job {$jobId} {$retryOutcome['final_status']} after DB reconnect: {$safeErr}\n");
                } catch (Throwable $recErr) {
                    $safeRecErr = ChannelErrorSanitizer::sanitize($recErr->getMessage());
                    fwrite(STDERR, "[ChannelWorker] Job {$jobId} DB reconnect failed; deferring to lease recovery: {$safeRecErr}\n");
                }
            }
            sleep(min(15, $dbBackoffSeconds));
            $dbBackoffSeconds = min(15, max(1, $dbBackoffSeconds * 2));
        } else {
            $overrideDelay = ($e instanceof RetryableChannelException) ? $e->getRetryAfterSeconds() : null;
            $retryOutcome = ChannelQueueService::markFailedOrRetry(
                $pdo,
                $jobId,
                $attempts,
                $maxAttempts,
                $safeErr,
                $overrideDelay
            );
            if ($retryOutcome['final_status'] === 'failed' && $webhookEventId !== null) {
                ChannelWebhookEventService::markFailed($pdo, $webhookEventId, $safeErr);
            }
            fwrite(STDERR, "[ChannelWorker] Job {$jobId} {$retryOutcome['final_status']}: {$safeErr}\n");
        }
    }

    $processed++;
    if ($isOneShotJob) {
        break;
    }
    if ($maxJobs > 0 && $processed >= $maxJobs) {
        break;
    }
    if ($once && $mysqlOnly === false) {
        $specificJobId = null;
    }
}

if ($ownsDaemonLock) {
    ChannelQueueService::clearWorkerHeartbeat(null, $workerId);
    ChannelQueueService::releaseDaemonSingletonLock();
}
exit(0);
