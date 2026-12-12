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
use App\Services\Channels\ChannelMaintenanceService;
use App\Services\Channels\ChannelPipelineService;
use App\Services\Channels\ChannelQueueService;
use App\Services\Channels\ChannelWebhookEventService;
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
if (!$isOneShotJob) {
    register_shutdown_function(static function (): void {
        ChannelQueueService::clearWorkerHeartbeat();
    });
}

$processed = 0;
$lastHeartbeat = 0;
$lastMaintenanceAt = 0;
$forceRedisFlag = $mysqlOnly ? false : null;

while (!$shouldStop) {
    $now = time();
    if (!$isOneShotJob && ($now - $lastHeartbeat) >= 10) {
        // Reset per-request Redis circuit breaker so a long-lived worker recovers automatically after transient Redis outages
        RedisService::resetCircuit();
        ChannelQueueService::writeWorkerHeartbeat($workerId, 30);
        $lastHeartbeat = $now;
    }

    try {
        $pdo = Database::getConnection();
        if (!$once && !$isOneShotJob && ($now - $lastMaintenanceAt) >= 60) {
            ChannelMaintenanceService::runDueTasks($pdo);
            $lastMaintenanceAt = $now;
        }
        $job = ChannelQueueService::reserveNext($pdo, $workerId, $specificJobId, $forceRedisFlag);
    } catch (Throwable $e) {
        fwrite(STDERR, "[ChannelWorker] Poll error: " . $e->getMessage() . "\n");
        if ($once) {
            exit(1);
        }
        usleep(1000000);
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
    } catch (Throwable $e) {
        $errMsg = mb_substr($e->getMessage(), 0, 1000);
        $overrideDelay = ($e instanceof RetryableChannelException) ? $e->getRetryAfterSeconds() : null;
        $retryOutcome = ChannelQueueService::markFailedOrRetry(
            $pdo,
            $jobId,
            $attempts,
            $maxAttempts,
            $errMsg,
            $overrideDelay
        );
        if ($retryOutcome['final_status'] === 'failed' && $webhookEventId !== null) {
            ChannelWebhookEventService::markFailed($pdo, $webhookEventId, $errMsg);
        }
        fwrite(STDERR, "[ChannelWorker] Job {$jobId} {$retryOutcome['final_status']}: {$errMsg}\n");
    }

    $processed++;
    if ($isOneShotJob) {
        break;
    }
    if ($maxJobs > 0 && $processed >= $maxJobs) {
        break;
    }
    if ($once && $mysqlOnly === false) {
        // Continue draining immediately queued items when --once runs as batch drain
        $specificJobId = null;
    }
}

if (!$isOneShotJob) {
    ChannelQueueService::clearWorkerHeartbeat();
}
exit(0);
