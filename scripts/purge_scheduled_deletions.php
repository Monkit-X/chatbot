<?php

declare(strict_types=1);

/**
 * Background Scheduled Permanent Deletion Worker
 *
 * Permanently purges organizations, users, and AI agents whose 48-72 hour
 * temporary deletion queue retention window (purge_after <= NOW()) has elapsed.
 *
 * Usage (cron / Docker scheduler every hour):
 *   0 * * * * php /var/www/html/scripts/purge_scheduled_deletions.php >> /var/log/scheduled_purge.log 2>&1
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI access only.\n");
}

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../app/Services/QdrantService.php';

use App\Database\Database;
use App\Services\AdminLifecycleService;
use App\Services\Channels\ChannelSchedulerService;

$pdo = Database::getConnection();
$lockName = ChannelSchedulerService::TASKS['scheduled_deletion_purge']['lock_name'];
if (!ChannelSchedulerService::acquireTaskLock($pdo, $lockName)) {
    echo '[' . gmdate('Y-m-d\TH:i:s\Z') . "] Scheduled deletion purge lock held by another worker; skipping.\n";
    exit(0);
}

try {
    $limit = isset($argv[1]) ? max(1, (int) $argv[1]) : 50;
    $results = AdminLifecycleService::purgeDueDeletions($pdo, $limit);

    echo '[' . gmdate('Y-m-d\TH:i:s\Z') . '] Processed ' . count($results) . " due deletion(s).\n";
    foreach ($results as $r) {
        echo '  - Queue #' . $r['queue_id'] . ' (' . $r['entity_type'] . ' #' . $r['entity_id'] . '): ' . $r['status'] . "\n";
    }
} finally {
    ChannelSchedulerService::releaseTaskLock($pdo, $lockName);
}
