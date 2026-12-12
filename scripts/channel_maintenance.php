<?php

declare(strict_types=1);

/**
 * Periodic Multi-Channel Maintenance & Renewal CLI Script.
 *
 * Suggested host cron schedule (every 5 minutes):
 *   (cron expression: 0/5 or every 5 min) docker exec ai-chatbot-php-1 php /var/www/html/scripts/channel_maintenance.php --once
 *
 * Also executed automatically every 60s under a non-blocking MySQL advisory lock inside
 * the long-running `scripts/channel_worker.php` daemon.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;
use App\Services\Channels\ChannelMaintenanceService;

$once = in_array('--once', $argv, true) || !in_array('--daemon', $argv, true);
$interval = 60;

do {
    try {
        $pdo = Database::getConnection();
        $stats = ChannelMaintenanceService::runDueTasks($pdo);
        fwrite(STDOUT, '[ChannelMaintenance] ' . json_encode($stats) . "\n");
    } catch (Throwable $e) {
        fwrite(STDERR, '[ChannelMaintenance] Error: ' . $e->getMessage() . "\n");
        if ($once) {
            exit(1);
        }
    }

    if ($once) {
        break;
    }
    sleep($interval);
} while (true);

exit(0);
