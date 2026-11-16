<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;
use App\Services\SLAService;

// Parse CLI options
$options = getopt('', ['daemon', 'once', 'interval::', 'org-id::']);

$isDaemon = isset($options['daemon']) && !isset($options['once']);
$intervalSeconds = isset($options['interval']) ? max(10, (int)$options['interval']) : 60;
$filterOrgId = isset($options['org-id']) ? (int)$options['org-id'] : null;

$keepRunning = true;

if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    $signalHandler = function (int $signo) use (&$keepRunning) {
        echo "[" . date('H:i:s') . "] SLA Monitor received signal ({$signo}). Shutting down...\n";
        $keepRunning = false;
    };
    pcntl_signal(SIGTERM, $signalHandler);
    pcntl_signal(SIGINT, $signalHandler);
}

echo "[Monk IT X SLA Monitor] Started at " . date('Y-m-d H:i:s') . "\n";
echo "Mode: " . ($isDaemon ? "Daemon (interval: {$intervalSeconds}s)" : "Single scan (--once)") . "\n";

$pdo = Database::getConnection();

do {
    try {
        $startTime = microtime(true);

        if ($filterOrgId) {
            $orgIds = [$filterOrgId];
        } else {
            $stmt = $pdo->query("SELECT id FROM organizations WHERE status = 'active' ORDER BY id ASC");
            $orgIds = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
        }

        $totalBreaches = 0;
        $orgsChecked = count($orgIds);

        foreach ($orgIds as $orgId) {
            $result = SLAService::checkSlaBreaches($pdo, (int)$orgId);
            $found = $result['breaches_found'] ?? 0;
            if ($found > 0) {
                $totalBreaches += $found;
                echo "[" . date('H:i:s') . "] Org #{$orgId}: Detected {$found} SLA breach(es).\n";
            }
        }

        $durationMs = (int)round((microtime(true) - $startTime) * 1000);
        echo "[" . date('H:i:s') . "] Scanned {$orgsChecked} org(s) in {$durationMs}ms. New breaches: {$totalBreaches}.\n";

    } catch (Throwable $e) {
        echo "[" . date('H:i:s') . "] SLA Monitor Error: " . $e->getMessage() . "\n";
    }

    if ($isDaemon && $keepRunning) {
        sleep($intervalSeconds);
    }
} while ($isDaemon && $keepRunning);

echo "[Monk IT X SLA Monitor] Finished at " . date('Y-m-d H:i:s') . "\n";
exit(0);
