<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Services\AutomationEngine;

// Parse CLI options
$options = getopt('', ['daemon', 'once', 'sleep::', 'max-jobs::', 'batch-size::', 'org-id::']);

$isDaemon = isset($options['daemon']) || !isset($options['once']);
$sleepSeconds = isset($options['sleep']) ? max(1, (int)$options['sleep']) : 2;
$maxJobs = isset($options['max-jobs']) ? max(1, (int)$options['max-jobs']) : null;
$batchSize = isset($options['batch-size']) ? max(1, min(200, (int)$options['batch-size'])) : 50;
$orgId = isset($options['org-id']) ? (int)$options['org-id'] : null;

$keepRunning = true;

// Install POSIX / PCNTL signal handlers for graceful shutdown if available
if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    $signalHandler = function (int $signo) use (&$keepRunning) {
        echo "[" . date('H:i:s') . "] Received termination signal ({$signo}). Gracefully shutting down worker...\n";
        $keepRunning = false;
    };
    pcntl_signal(SIGTERM, $signalHandler);
    pcntl_signal(SIGINT, $signalHandler);
}

echo "[Monk IT X Automation Worker] Started at " . date('Y-m-d H:i:s') . "\n";
echo "Mode: " . ($isDaemon ? "Daemon (continuous)" : "Single-run batch (--once)") . "\n";
echo "Batch Size: {$batchSize}, Sleep: {$sleepSeconds}s" . ($maxJobs ? ", Max Jobs: {$maxJobs}" : "") . "\n";

$totalProcessed = 0;

do {
    try {
        $result = AutomationEngine::processQueue($batchSize, $orgId);
        if ($result['processed'] > 0) {
            $totalProcessed += $result['processed'];
            echo "[" . date('H:i:s') . "] Processed: {$result['processed']}, Succeeded: {$result['succeeded']}, Failed: {$result['failed']} (Total: {$totalProcessed})\n";
        }

        if ($maxJobs !== null && $totalProcessed >= $maxJobs) {
            echo "[" . date('H:i:s') . "] Reached max-jobs limit ({$totalProcessed}/{$maxJobs}). Exiting cleanly.\n";
            break;
        }
    } catch (Throwable $e) {
        echo "[" . date('H:i:s') . "] Worker Error: " . $e->getMessage() . "\n";
    }

    if ($isDaemon && $keepRunning) {
        sleep($sleepSeconds);
    }
} while ($isDaemon && $keepRunning);

echo "[Monk IT X Automation Worker] Finished at " . date('Y-m-d H:i:s') . " (Total jobs processed: {$totalProcessed})\n";
exit(0);
