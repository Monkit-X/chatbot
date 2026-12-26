<?php

declare(strict_types=1);

/**
 * Periodic Multi-Channel Maintenance & Renewal CLI Script.
 *
 * Suggested host cron schedule (every 5 minutes):
 *   docker exec ai-chatbot-php-1 php /var/www/html/scripts/channel_maintenance.php --once
 *
 * Also executed automatically every 60s under MySQL advisory locks inside
 * the long-running `scripts/channel_worker.php` daemon.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;
use App\Services\Channels\ChannelErrorSanitizer;
use App\Services\Channels\ChannelMaintenanceService;

$once = in_array('--once', $argv, true) || !in_array('--daemon', $argv, true);
$interval = 60;
$shouldStop = false;

if (!$once && function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function () use (&$shouldStop): void {
        $shouldStop = true;
    });
    pcntl_signal(SIGINT, static function () use (&$shouldStop): void {
        $shouldStop = true;
    });
}

do {
    try {
        $pdo = Database::getConnection();
        $stats = ChannelMaintenanceService::runDueTasks($pdo, !$once);
        fwrite(STDOUT, '[ChannelMaintenance] ' . json_encode($stats) . "\n");
    } catch (Throwable $e) {
        $safeErr = ChannelErrorSanitizer::sanitize($e->getMessage());
        fwrite(STDERR, '[ChannelMaintenance] Error: ' . $safeErr . "\n");
        if (Database::isConnectionLoss($e)) {
            Database::resetConnection();
        }
        if ($once) {
            exit(1);
        }
    }

    if ($once || $shouldStop) {
        break;
    }
    sleep($interval);
} while (!$shouldStop);

exit(0);
