<?php

declare(strict_types=1);

/**
 * Phase 4 Stage 2: Worker Lifecycle & Job Reliability Verification Suite
 *
 * Covers:
 *  - G1/G2: Singleton daemon advisory lock (concurrent daemon rejection, SIGTERM cleanup, SIGKILL lock auto-release, one-shot modes)
 *  - G2: Dual Redis + MySQL (`system_settings`) heartbeat (alive during Redis outage, stale expiry, ownership-scoped clear, `/api/health.php`)
 *  - G3: PDO connection-loss classification, reconnect recovery (`connectWithRetry`), UTC timezone reset, isolated `createFreshConnection()`, transaction uncertainty guard
 *  - G3: Permanent (`PermanentChannelException`) vs transient (`RetryableChannelException`) job failure classification, dedup_key idempotency, MySQL fallback enqueue
 *  - G3: Secret-safe error sanitization (`ChannelErrorSanitizer` + persisted DB `last_error` / `error_message`)
 *  - G3: Retention safeguard (no deletion of `channel_jobs`, `channel_webhook_events`, `channel_oauth_states` without approved policy)
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;
use App\Services\Channels\ChannelErrorSanitizer;
use App\Services\Channels\ChannelMaintenanceService;
use App\Services\Channels\ChannelPipelineService;
use App\Services\Channels\ChannelQueueService;
use App\Services\Channels\ChannelWebhookEventService;
use App\Services\Channels\PermanentChannelException;
use App\Services\RedisService;

putenv('APP_ENV=testing_mock');
$baseUrl = rtrim(getenv('TEST_BASE_URL') ?: 'http://nginx:8080', '/');

$pdo = Database::getConnection();
$passed = 0;
$failed = 0;
$total = 0;

function check(string $name, bool $cond, string $detail = ''): void
{
    global $passed, $failed, $total;
    $total++;
    if ($cond) {
        $passed++;
        echo "  [PASS] {$total}. {$name}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$total}. {$name}" . ($detail !== '' ? " :: {$detail}" : '') . "\n";
    }
}

function httpGetJson(string $url): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
    ]);
    $resp = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'raw' => (string) $resp, 'json' => json_decode((string) $resp, true)];
}

/**
 * Restore env overrides for Redis outage simulations cleanly.
 */
function restoreRedisEnv(?string $origHost, ?string $origPort): void
{
    if ($origHost === null || $origHost === false) {
        putenv('REDIS_HOST');
    } else {
        putenv('REDIS_HOST=' . $origHost);
    }
    if ($origPort === null || $origPort === false) {
        putenv('REDIS_PORT');
    } else {
        putenv('REDIS_PORT=' . $origPort);
    }
    RedisService::disconnect();
    RedisService::resetCircuit();
}

function isDaemonLockFree(PDO $pdo): bool
{
    $stmt = $pdo->prepare('SELECT IS_FREE_LOCK(?)');
    $stmt->execute([ChannelQueueService::DAEMON_SINGLETON_LOCK]);
    return (int) $stmt->fetchColumn() === 1;
}

$createdOrgIds = [];
$createdUserIds = [];
$spawnedProcs = [];
$origRedisHost = getenv('REDIS_HOST') !== false ? (string) getenv('REDIS_HOST') : null;
$origRedisPort = getenv('REDIS_PORT') !== false ? (string) getenv('REDIS_PORT') : null;

// Snapshot pre-existing heartbeat state in system_settings & Redis so we don't disturb an active Compose worker
$hadPreExistingDaemon = !isDaemonLockFree($pdo);
$preExistingDbHbRow = null;
try {
    $hbStmt = $pdo->prepare('SELECT setting_key, setting_value, setting_type, group_name, description FROM system_settings WHERE setting_key = ? LIMIT 1');
    $hbStmt->execute([ChannelQueueService::DB_HEARTBEAT_SETTING_KEY]);
    $preExistingDbHbRow = $hbStmt->fetch(PDO::FETCH_ASSOC) ?: null;
} catch (Throwable) {
}

try {
    echo "================================================================\n";
    echo "PHASE 4 STAGE 2: WORKER LIFECYCLE & JOB RELIABILITY SUITE\n";
    echo "================================================================\n\n";

    $suffix = bin2hex(random_bytes(4));

    // Baseline row counts before tests (for retention safeguard check at end)
    $baselineJobsBeforeMaxId = (int) ($pdo->query('SELECT COALESCE(MAX(id), 0) FROM channel_jobs')->fetchColumn() ?: 0);
    $baselineJobsCount = (int) ($pdo->query('SELECT COUNT(*) FROM channel_jobs')->fetchColumn() ?: 0);
    $baselineEventsBeforeMaxId = (int) ($pdo->query('SELECT COALESCE(MAX(id), 0) FROM channel_webhook_events')->fetchColumn() ?: 0);
    $baselineEventsCount = (int) ($pdo->query('SELECT COUNT(*) FROM channel_webhook_events')->fetchColumn() ?: 0);
    $baselineOAuthCount = (int) ($pdo->query('SELECT COUNT(*) FROM channel_oauth_states')->fetchColumn() ?: 0);

    // Setup isolated organization + user + subscription + bot
    $planId = (int) ($pdo->query("SELECT id FROM plans WHERE slug = 'pro' LIMIT 1")->fetchColumn() ?: 0);
    if ($planId <= 0) {
        $planId = (int) ($pdo->query('SELECT id FROM plans ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
    }
    $pdo->prepare("INSERT INTO organizations (name, slug, status) VALUES (?, ?, 'active')")
        ->execute(["P4 Stage2 Test Org {$suffix}", "p4-s2-{$suffix}"]);
    $orgId = (int) $pdo->lastInsertId();
    $createdOrgIds[] = $orgId;

    $pdo->prepare("INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES (?, ?, ?, 'active', NOW())")
        ->execute(["P4 Stage2 User {$suffix}", "p4_s2_{$suffix}@example.test", password_hash('TestPass123!', PASSWORD_BCRYPT)]);
    $userId = (int) $pdo->lastInsertId();
    $createdUserIds[] = $userId;

    $pdo->prepare("INSERT INTO organization_members (organization_id, user_id, role_id, member_status) VALUES (?, ?, 1, 'active')")
        ->execute([$orgId, $userId]);
    $pdo->prepare("INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end) VALUES (?, ?, 'active', 'monthly', DATE_SUB(NOW(), INTERVAL 1 DAY), DATE_ADD(NOW(), INTERVAL 29 DAY))")
        ->execute([$orgId, $planId]);
    $pdo->prepare("INSERT INTO bots (organization_id, user_id, name, slug, status, system_prompt, model, kb_only_mode) VALUES (?, ?, ?, ?, 'active', 'You are concise.', 'qwen3:0.6b', 0)")
        ->execute([$orgId, $userId, "P4 Test Bot {$suffix}", "p4-bot-{$suffix}"]);
    $botId = (int) $pdo->lastInsertId();

    // =========================================================================
    // 1. SINGLETON DAEMON LOCK & SIGNAL LIFECYCLE (G2)
    // =========================================================================
    echo "1. Singleton Daemon Lock & Worker Modes\n";

    $workerScript = realpath(__DIR__ . '/../scripts/channel_worker.php');
    check('Worker script exists', $workerScript !== false && is_file($workerScript));

    if ($hadPreExistingDaemon) {
        // Active Compose worker holds monkitx_channel_worker_daemon — verify duplicate startup exits cleanly with code 2 without breaking active heartbeat
        $dupSpec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $dupProc = proc_open(['php', $workerScript, '--worker-id=p4_dup_active_' . $suffix], $dupSpec, $dupPipes);
        check('Spawned duplicate daemon while Compose worker active', is_resource($dupProc));
        $dupExit = null;
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $st = proc_get_status($dupProc);
            if (!$st['running']) {
                $dupExit = (int) $st['exitcode'];
                break;
            }
            usleep(100000);
        }
        foreach ($dupPipes as $p) {
            @fclose($p);
        }
        if ($dupExit === null) {
            @proc_terminate($dupProc, 9);
        }
        @proc_close($dupProc);
        check('Duplicate daemon rejected with exit code 2 without clearing live heartbeat', $dupExit === 2 && ChannelQueueService::isWorkerAlive($pdo), 'exit=' . var_export($dupExit, true));
    } else {
        // Standalone daemon mode: test full A-vs-B lock race, SIGTERM graceful stop, and SIGKILL crash lock auto-release
        $workerAId = 'p4_daemon_a_' . $suffix;
        $workerBId = 'p4_daemon_b_' . $suffix;
        $workerCId = 'p4_daemon_c_' . $suffix;
        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];

        $procA = proc_open(['php', $workerScript, '--worker-id=' . $workerAId], $spec, $pipesA);
        if (is_resource($procA)) {
            $spawnedProcs[] = $procA;
        }
        $aReady = false;
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $hb = ChannelQueueService::readWorkerHeartbeat($pdo);
            if ($hb !== null && ($hb['worker_id'] ?? '') === $workerAId && !isDaemonLockFree($pdo)) {
                $aReady = true;
                break;
            }
            usleep(100000);
        }
        check('Daemon A acquired singleton lock and published initial heartbeat', $aReady);

        // Competing in-process connection also cannot steal singleton lock
        $competingPdo = Database::createFreshConnection();
        $stmtComp = $competingPdo->prepare('SELECT GET_LOCK(?, 0)');
        $stmtComp->execute([ChannelQueueService::DAEMON_SINGLETON_LOCK]);
        $compAcquired = (int) $stmtComp->fetchColumn() === 1;
        check('Competing DB session cannot steal singleton advisory lock', !$compAcquired);
        $competingPdo = null;

        // Daemon B startup must fail fast with exit code 2 and leave Daemon A heartbeat untouched
        $procB = proc_open(['php', $workerScript, '--worker-id=' . $workerBId], $spec, $pipesB);
        $bExit = null;
        $deadlineB = microtime(true) + 5.0;
        while (microtime(true) < $deadlineB) {
            $stB = proc_get_status($procB);
            if (!$stB['running']) {
                $bExit = (int) $stB['exitcode'];
                break;
            }
            usleep(100000);
        }
        foreach ($pipesB as $p) {
            @fclose($p);
        }
        if ($bExit === null) {
            @proc_terminate($procB, 9);
        }
        @proc_close($procB);

        $hbAfterB = ChannelQueueService::readWorkerHeartbeat($pdo);
        check('Duplicate Daemon B exited with code 2 and did not clear Daemon A heartbeat', $bExit === 2 && ($hbAfterB['worker_id'] ?? '') === $workerAId, 'bExit=' . var_export($bExit, true));

        // SIGTERM graceful stop
        $aExit = null;
        if (is_resource($procA)) {
            proc_terminate($procA, 15);
            $deadlineStop = microtime(true) + 5.0;
            while (microtime(true) < $deadlineStop) {
                $stA = proc_get_status($procA);
                if (!$stA['running']) {
                    $aExit = (int) $stA['exitcode'];
                    break;
                }
                usleep(100000);
            }
            foreach ($pipesA as $p) {
                @fclose($p);
            }
            @proc_close($procA);
        }
        check('Daemon A exited cleanly (exit=0) on SIGTERM, released lock & cleared heartbeat', $aExit === 0 && isDaemonLockFree($pdo) && !ChannelQueueService::isWorkerAlive($pdo), 'aExit=' . var_export($aExit, true));

        // Spawn Daemon C and SIGKILL it to confirm MySQL automatically releases session advisory lock on crash
        $procC = proc_open(['php', $workerScript, '--worker-id=' . $workerCId], $spec, $pipesC);
        if (is_resource($procC)) {
            $spawnedProcs[] = $procC;
        }
        $cReady = false;
        $deadlineC = microtime(true) + 5.0;
        while (microtime(true) < $deadlineC) {
            if (!isDaemonLockFree($pdo)) {
                $cReady = true;
                break;
            }
            usleep(100000);
        }
        if (is_resource($procC)) {
            proc_terminate($procC, 9);
            usleep(300000);
            foreach ($pipesC as $p) {
                @fclose($p);
            }
            @proc_close($procC);
        }
        // Clean up C's orphaned heartbeat before dual-heartbeat tests
        ChannelQueueService::clearWorkerHeartbeat($pdo, $workerCId);
        check('SIGKILL of Daemon C auto-released MySQL singleton advisory lock', $cReady && isDaemonLockFree($pdo));
    }

    // One-shot modes (--once and --mysql-fallback-only --once) must work even when daemon lock state is active or free
    $onceCmd = 'php ' . escapeshellarg($workerScript) . ' --once --mysql-fallback-only --worker-id=p4_once_' . $suffix;
    exec($onceCmd, $onceOut, $onceExit);
    check('One-shot worker mode (--once --mysql-fallback-only) runs cleanly without singleton lock block', $onceExit === 0, "onceExit={$onceExit}");

    // =========================================================================
    // 2. DUAL REDIS + MYSQL HEARTBEAT & HEALTH STATS (G2)
    // =========================================================================
    echo "\n2. Dual Redis + MySQL Heartbeat & Fallback Read\n";

    $hbWorkerId = 'p4_hb_test_' . $suffix;
    $wroteHb = ChannelQueueService::writeWorkerHeartbeat($hbWorkerId, 30, ['pid' => 77777], $pdo);
    check('writeWorkerHeartbeat stores Redis and MySQL system_settings heartbeat', $wroteHb);

    $dbRow = $pdo->prepare('SELECT setting_value, group_name FROM system_settings WHERE setting_key = ? LIMIT 1');
    $dbRow->execute([ChannelQueueService::DB_HEARTBEAT_SETTING_KEY]);
    $dbRowData = $dbRow->fetch(PDO::FETCH_ASSOC);
    $dbPayload = is_array($dbRowData) ? json_decode((string) $dbRowData['setting_value'], true) : null;
    check('MySQL system_settings stores valid JSON heartbeat under group runtime', is_array($dbPayload) && ($dbRowData['group_name'] ?? '') === 'runtime' && ($dbPayload['worker_id'] ?? '') === $hbWorkerId && !empty($dbPayload['last_heartbeat_utc']));

    // Simulate Redis outage (unreachable host/port) -> must transparently fall back to MySQL heartbeat!
    putenv('REDIS_HOST=127.0.0.1');
    putenv('REDIS_PORT=16379');
    RedisService::disconnect();
    RedisService::resetCircuit();

    $aliveDuringRedisOutage = ChannelQueueService::isWorkerAlive($pdo);
    $statsDuringOutage = ChannelQueueService::getHealthStats($pdo);
    check('isWorkerAlive returns true during Redis outage via MySQL fallback', $aliveDuringRedisOutage);
    check('getHealthStats reports heartbeat_source=mysql_fallback and mysql_fallback_active=true', ($statsDuringOutage['heartbeat_source'] ?? '') === 'mysql_fallback' && !empty($statsDuringOutage['mysql_fallback_active']) && !empty($statsDuringOutage['worker_alive']));

    // Expired MySQL heartbeat must report dead (isWorkerAlive === false)
    $expiredPayload = json_encode([
        'worker_id' => $hbWorkerId,
        'host' => 'test-host',
        'pid' => 77777,
        'status' => 'alive',
        'started_at_utc' => gmdate('Y-m-d\TH:i:s\Z', time() - 120),
        'last_heartbeat_utc' => gmdate('Y-m-d\TH:i:s\Z', time() - 90),
        'ts' => time() - 90,
        'expires_at_ts' => time() - 60,
        'expires_at_utc' => gmdate('Y-m-d\TH:i:s\Z', time() - 60),
    ]);
    $pdo->prepare('UPDATE system_settings SET setting_value = ? WHERE setting_key = ?')
        ->execute([$expiredPayload, ChannelQueueService::DB_HEARTBEAT_SETTING_KEY]);
    check('Expired MySQL heartbeat is rejected by readWorkerHeartbeat / isWorkerAlive', ChannelQueueService::readWorkerHeartbeat($pdo) === null && !ChannelQueueService::isWorkerAlive($pdo));

    // Ownership-scoped clearWorkerHeartbeat must not delete another worker's heartbeat
    restoreRedisEnv($origRedisHost, $origRedisPort);
    ChannelQueueService::writeWorkerHeartbeat($hbWorkerId, 30, ['pid' => 77777], $pdo);
    ChannelQueueService::clearWorkerHeartbeat($pdo, 'other_worker_id_' . $suffix);
    $stillOwner = ChannelQueueService::readWorkerHeartbeat($pdo);
    check('Ownership-scoped clearWorkerHeartbeat preserves heartbeat owned by another worker', is_array($stillOwner) && ($stillOwner['worker_id'] ?? '') === $hbWorkerId);

    ChannelQueueService::clearWorkerHeartbeat($pdo, $hbWorkerId);
    check('Matching clearWorkerHeartbeat removes test heartbeat cleanly', ($pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'runtime.channel_worker.heartbeat'")->fetchColumn() === false));

    // Live HTTP /api/health.php endpoint check
    $healthHttp = httpGetJson($baseUrl . '/api/health.php');
    $cq = $healthHttp['json']['checks']['channel_queue'] ?? null;
    check('/api/health.php returns HTTP 200 and exposes channel_queue worker fields', $healthHttp['code'] === 200 && is_array($cq) && array_key_exists('worker_alive', $cq) && array_key_exists('heartbeat_source', $cq) && array_key_exists('mysql_fallback_active', $cq));

    // =========================================================================
    // 3. PDO CONNECTION-LOSS CLASSIFICATION & RECONNECT RECOVERY (G3)
    // =========================================================================
    echo "\n3. PDO Connection-Loss Detection & Reconnect Recovery\n";

    check('isConnectionLoss returns true for MySQL 2006 gone away', Database::isConnectionLoss(new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away')));
    check('isConnectionLoss returns true for MySQL 2013 lost connection', Database::isConnectionLoss(new PDOException('SQLSTATE[HY000]: General error: 2013 Lost connection to MySQL server during query')));
    check('isConnectionLoss returns true for SQLSTATE 08S01', Database::isConnectionLoss(new PDOException('SQLSTATE[08S01]: Communication link failure')));
    check('isConnectionLoss returns false for SQL syntax / missing column error 42S22', !Database::isConnectionLoss(new PDOException("SQLSTATE[42S22]: Column not found: 1054 Unknown column 'foo'")));
    check('isConnectionLoss returns false for integrity constraint 23000', !Database::isConnectionLoss(new PDOException('SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry')));

    $tz = (string) $pdo->query('SELECT @@session.time_zone')->fetchColumn();
    check('Database::getConnection configures UTC (+00:00) session timezone', $tz === '+00:00', "tz={$tz}");

    // Kill the singleton PDO connection from an isolated fresh session and verify reconnect recovery + lock isolation
    $killerPdo = Database::createFreshConnection();
    $oldConnId = (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    $killerConnId = (int) $killerPdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    check('createFreshConnection returns a distinct MySQL session ID', $killerConnId > 0 && $killerConnId !== $oldConnId);

    $killerPdo->exec('KILL ' . $oldConnId);
    $threwLoss = false;
    try {
        $pdo->query('SELECT 1')->fetchColumn();
    } catch (Throwable $connErr) {
        $threwLoss = Database::isConnectionLoss($connErr);
    }
    check('Killed singleton PDO triggers Throwable classified as connection loss', $threwLoss);

    // Verify killerPdo survives Database::resetConnection()!
    Database::resetConnection();
    $pdo = Database::connectWithRetry(3);
    $newConnId = (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    $newTz = (string) $pdo->query('SELECT @@session.time_zone')->fetchColumn();
    $killerAlive = (int) $killerPdo->query('SELECT 1')->fetchColumn() === 1;
    $killerPdo = null;
    check('connectWithRetry recovers fresh working UTC PDO without closing isolated createFreshConnection()', $newConnId > 0 && $newConnId !== $oldConnId && $newTz === '+00:00' && $killerAlive);

    // Verify channel_worker.php handles PermanentChannelException + transaction uncertainty safely
    $workerSrc = (string) file_get_contents($workerScript);
    check(
        'channel_worker.php checks inTransaction() uncertainty on connection loss instead of blind retry',
        str_contains($workerSrc, 'inTransaction()') && str_contains($workerSrc, 'markFailedPermanently') && str_contains($workerSrc, 'uncertain database transaction state')
    );

    // =========================================================================
    // 4. PERMANENT VS TRANSIENT JOB CLASSIFICATION & DEDUP / FALLBACK (G3)
    // =========================================================================
    echo "\n4. Permanent vs Transient Job Classification & Fallback\n";

    // Case A: Unsupported channel_type -> must fail permanently on attempts=1
    $evA = ChannelWebhookEventService::recordOrIgnore($pdo, $orgId, null, 'nonexistent_chan', 'p4_ev_a_' . $suffix, 'message', '{"test":1}');
    $jobA = ChannelQueueService::enqueue(
        $pdo,
        'nonexistent_chan',
        'inbound_message',
        ['channel_type' => 'nonexistent_chan', 'external_user_id' => 'u_' . $suffix, 'message_text' => 'hi'],
        'p4_job_a_' . $suffix,
        $orgId,
        null,
        (int) $evA['event_row_id'],
        4,
        false
    );
    $jobAId = (int) $jobA['job_id'];
    exec('php ' . escapeshellarg($workerScript) . ' --job-id=' . $jobAId . ' --worker-id=p4_jobA_' . $suffix, $outA, $exitA);
    $rowA = $pdo->query("SELECT status, attempts, max_attempts, locked_by, locked_at, error_message FROM channel_jobs WHERE id = {$jobAId}")->fetch(PDO::FETCH_ASSOC);
    $evRowA = $pdo->query('SELECT status, error_message FROM channel_webhook_events WHERE id = ' . (int) $evA['event_row_id'])->fetch(PDO::FETCH_ASSOC);
    check(
        'Permanent unsupported channel_type transitions immediately to failed on attempt 1 and releases lock',
        ($rowA['status'] ?? '') === 'failed' && (int) ($rowA['attempts'] ?? 0) === 1 && $rowA['locked_by'] === null && $rowA['locked_at'] === null && ($evRowA['status'] ?? '') === 'failed',
        json_encode(['job' => $rowA, 'ev' => $evRowA])
    );

    // Case B: Unsupported job_type -> PermanentChannelException
    $jobB = ChannelQueueService::enqueue(
        $pdo,
        'telegram',
        'nonexistent_job_type',
        ['test' => 1],
        'p4_job_b_' . $suffix,
        $orgId,
        null,
        null,
        3,
        false
    );
    $jobBId = (int) $jobB['job_id'];
    exec('php ' . escapeshellarg($workerScript) . ' --job-id=' . $jobBId . ' --worker-id=p4_jobB_' . $suffix, $outB, $exitB);
    $rowB = $pdo->query("SELECT status, attempts FROM channel_jobs WHERE id = {$jobBId}")->fetch(PDO::FETCH_ASSOC);
    check('Permanent unsupported job_type stops immediately on attempt 1 without retry', ($rowB['status'] ?? '') === 'failed' && (int) ($rowB['attempts'] ?? 0) === 1);

    // Case C: Missing integration for inbound telegram -> PermanentChannelException
    $jobC = ChannelQueueService::enqueue(
        $pdo,
        'telegram',
        'inbound_message',
        ['channel_type' => 'telegram', 'integration_id' => 99999999, 'sender_id' => 'tg_u_' . $suffix, 'text' => 'hello'],
        'p4_job_c_' . $suffix,
        $orgId,
        null,
        null,
        3,
        false
    );
    $jobCId = (int) $jobC['job_id'];
    exec('php ' . escapeshellarg($workerScript) . ' --job-id=' . $jobCId . ' --worker-id=p4_jobC_' . $suffix, $outC, $exitC);
    $rowC = $pdo->query("SELECT status, attempts, error_message FROM channel_jobs WHERE id = {$jobCId}")->fetch(PDO::FETCH_ASSOC);
    check(
        'Permanent missing active integration fails on attempt 1 without consuming retries',
        ($rowC['status'] ?? '') === 'failed' && (int) ($rowC['attempts'] ?? 0) === 1 && str_contains((string) ($rowC['error_message'] ?? ''), 'No active channel integration'),
        json_encode($rowC)
    );

    // Case D: Missing outbound conversation -> PermanentChannelException
    $jobD = ChannelQueueService::enqueue(
        $pdo,
        'telegram',
        'outbound_delivery',
        ['conversation_id' => 99999999, 'text' => 'hi'],
        'p4_job_d_' . $suffix,
        $orgId,
        null,
        null,
        3,
        false
    );
    $jobDId = (int) $jobD['job_id'];
    exec('php ' . escapeshellarg($workerScript) . ' --job-id=' . $jobDId . ' --worker-id=p4_jobD_' . $suffix, $outD, $exitD);
    $rowD = $pdo->query("SELECT status, attempts, error_message FROM channel_jobs WHERE id = {$jobDId}")->fetch(PDO::FETCH_ASSOC);
    check(
        'Permanent missing outbound conversation fails on attempt 1 without retry',
        ($rowD['status'] ?? '') === 'failed' && (int) ($rowD['attempts'] ?? 0) === 1 && str_contains((string) ($rowD['error_message'] ?? ''), 'Conversation not found for outbound_delivery'),
        json_encode($rowD)
    );

    // Case E: Transient failure backoff + eventual exhaustion
    $jobE = ChannelQueueService::enqueue(
        $pdo,
        'telegram',
        'inbound_message',
        ['test' => 1],
        'p4_job_e_' . $suffix,
        $orgId,
        null,
        null,
        3,
        false
    );
    $jobEId = (int) $jobE['job_id'];
    $resE1 = ChannelQueueService::markFailedOrRetry($pdo, $jobEId, 1, 3, 'Transient 503 timeout');
    $resE3 = ChannelQueueService::markFailedOrRetry($pdo, $jobEId, 3, 3, 'Transient 503 timeout final');
    $rowE = $pdo->query("SELECT status, available_at FROM channel_jobs WHERE id = {$jobEId}")->fetch(PDO::FETCH_ASSOC);
    check(
        'Transient failures retry with backoff then exhaust at max_attempts',
        ($resE1['final_status'] ?? '') === 'retrying' && (int) ($resE1['delay_seconds'] ?? 0) >= 15 && ($resE3['final_status'] ?? '') === 'failed' && ($rowE['status'] ?? '') === 'failed',
        json_encode(['e1' => $resE1, 'e3' => $resE3, 'row' => $rowE])
    );

    // Case F: dedup_key idempotency + MySQL fallback enqueue during Redis outage
    putenv('REDIS_HOST=127.0.0.1');
    putenv('REDIS_PORT=16379');
    RedisService::disconnect();
    RedisService::resetCircuit();
    $fbJob1 = ChannelQueueService::enqueue(
        $pdo,
        'telegram',
        'inbound_message',
        ['test' => 1],
        'p4_fb_dedup_' . $suffix,
        $orgId,
        null,
        null,
        3
    );
    $fbJob2 = ChannelQueueService::enqueue(
        $pdo,
        'telegram',
        'inbound_message',
        ['test' => 1],
        'p4_fb_dedup_' . $suffix,
        $orgId,
        null,
        null,
        3
    );
    restoreRedisEnv($origRedisHost, $origRedisPort);
    check(
        'MySQL fallback enqueue succeeds during Redis outage and enforces dedup_key idempotency',
        !empty($fbJob1['enqueued']) && ($fbJob1['backend'] ?? '') === 'mysql' && !empty($fbJob2['duplicate']) && (int) $fbJob1['job_id'] === (int) $fbJob2['job_id'],
        json_encode(['j1' => $fbJob1, 'j2' => $fbJob2])
    );

    // =========================================================================
    // 5. SECRET-SAFE ERROR SANITIZATION (G3)
    // =========================================================================
    echo "\n5. Secret-Safe Error Sanitization\n";

    $fakeBearer = 'BearerSecretTok_' . $suffix;
    $fakeTgToken = '123456789:AAFakeTelegramBotSecret_' . $suffix;
    $fakeHeaderSecret = 'TgHdrSec_' . $suffix;
    $fakeDbPass = 'SuperDbPass_' . $suffix;
    $fakeMetaTok = 'EAABFakeMetaAccessToken_' . $suffix . '00000';
    $fakeApiKey = 'sk_live_FakeApiKey_' . $suffix;
    $fakeWhSec = 'whsec_FakeWebhookSec_' . $suffix;
    $explicitSec = 'ExplicitTenantSecret_' . $suffix;

    $rawDirty = "HTTP 401 failed calling https://api.telegram.org/bot{$fakeTgToken}/setWebhook?secret_token={$fakeHeaderSecret} "
        . "headers=[Authorization: Bearer {$fakeBearer}, X-Telegram-Bot-Api-Secret-Token: {$fakeHeaderSecret}] "
        . "dsn=mysql://dbuser:{$fakeDbPass}@mysql:3306/chatbot "
        . "{\"access_token\":\"{$fakeMetaTok}\",\"api_key\":\"{$fakeApiKey}\",\"webhook_secret\":\"{$fakeWhSec}\"} "
        . "extra={$explicitSec}";

    $sanitized = ChannelErrorSanitizer::sanitize($rawDirty, [$explicitSec]);
    $noLeaks = !str_contains($sanitized, $fakeBearer)
        && !str_contains($sanitized, $fakeTgToken)
        && !str_contains($sanitized, $fakeHeaderSecret)
        && !str_contains($sanitized, $fakeDbPass)
        && !str_contains($sanitized, $fakeMetaTok)
        && !str_contains($sanitized, $fakeApiKey)
        && !str_contains($sanitized, $fakeWhSec)
        && !str_contains($sanitized, $explicitSec);
    check('ChannelErrorSanitizer scrubs Bearer, BotToken, HeaderSecret, DSN password, JSON tokens, api_key, webhook_secret & explicit secrets', $noLeaks && str_contains($sanitized, '[REDACTED]') && str_contains($sanitized, 'HTTP 401 failed'), $sanitized);

    // Verify persisted DB error_message & webhook_events.error_message are sanitized cleanly
    $evSec = ChannelWebhookEventService::recordOrIgnore($pdo, $orgId, null, 'telegram', 'p4_ev_sec_' . $suffix, 'message', '{"t":1}');
    $jobSec = ChannelQueueService::enqueue(
        $pdo,
        'telegram',
        'inbound_message',
        ['t' => 1],
        'p4_sec_job_' . $suffix,
        $orgId,
        null,
        (int) $evSec['event_row_id'],
        3,
        false
    );
    ChannelQueueService::markFailedPermanently($pdo, (int) $jobSec['job_id'], $rawDirty, (int) $evSec['event_row_id']);
    $persistedJobErr = (string) $pdo->query('SELECT error_message FROM channel_jobs WHERE id = ' . (int) $jobSec['job_id'])->fetchColumn();
    $persistedEvErr = (string) $pdo->query('SELECT error_message FROM channel_webhook_events WHERE id = ' . (int) $evSec['event_row_id'])->fetchColumn();
    $dbClean = !str_contains($persistedJobErr, $fakeBearer) && !str_contains($persistedJobErr, $fakeTgToken) && !str_contains($persistedJobErr, $fakeMetaTok)
        && !str_contains($persistedEvErr, $fakeBearer) && !str_contains($persistedEvErr, $fakeTgToken) && !str_contains($persistedEvErr, $fakeMetaTok)
        && str_contains($persistedJobErr, '[REDACTED]') && str_contains($persistedEvErr, '[REDACTED]');
    check('Persisted channel_jobs.error_message and channel_webhook_events.error_message store only redacted error strings', $dbClean);

    // =========================================================================
    // 6. RETENTION POLICY SAFEGUARD (G3)
    // =========================================================================
    echo "\n6. Retention Policy Safeguard Check\n";
    ChannelMaintenanceService::runDueTasks($pdo);
    $jobsBeforeMaxNow = (int) ($pdo->query("SELECT COUNT(*) FROM channel_jobs WHERE id <= {$baselineJobsBeforeMaxId}")->fetchColumn() ?: 0);
    $eventsBeforeMaxNow = (int) ($pdo->query("SELECT COUNT(*) FROM channel_webhook_events WHERE id <= {$baselineEventsBeforeMaxId}")->fetchColumn() ?: 0);
    $oauthCountNow = (int) ($pdo->query('SELECT COUNT(*) FROM channel_oauth_states')->fetchColumn() ?: 0);
    check(
        'No rows deleted from channel_jobs, channel_webhook_events, or channel_oauth_states by maintenance/worker',
        $jobsBeforeMaxNow === $baselineJobsCount && $eventsBeforeMaxNow === $baselineEventsCount && $oauthCountNow === $baselineOAuthCount,
        "jobs={$jobsBeforeMaxNow}/{$baselineJobsCount}, events={$eventsBeforeMaxNow}/{$baselineEventsCount}, oauth={$oauthCountNow}/{$baselineOAuthCount}"
    );
} catch (Throwable $e) {
    $failed++;
    $total++;
    echo "  [FAIL] {$total}. Uncaught test exception: " . ChannelErrorSanitizer::sanitize($e->getMessage()) . "\n";
} finally {
    restoreRedisEnv($origRedisHost, $origRedisPort);
    foreach ($spawnedProcs as $p) {
        if (is_resource($p)) {
            @proc_terminate($p, 9);
            @proc_close($p);
        }
    }
    foreach ($createdOrgIds as $cid) {
        try {
            $pdo->prepare('DELETE FROM channel_jobs WHERE organization_id = ?')->execute([$cid]);
            $pdo->prepare('DELETE FROM channel_webhook_events WHERE organization_id = ?')->execute([$cid]);
            $pdo->prepare('DELETE FROM channel_integrations WHERE organization_id = ?')->execute([$cid]);
            $pdo->prepare('DELETE FROM bots WHERE organization_id = ?')->execute([$cid]);
            $pdo->prepare('DELETE FROM organization_subscriptions WHERE organization_id = ?')->execute([$cid]);
            $pdo->prepare('DELETE FROM organization_members WHERE organization_id = ?')->execute([$cid]);
            $pdo->prepare('DELETE FROM organizations WHERE id = ?')->execute([$cid]);
        } catch (Throwable) {
        }
    }
    foreach ($createdUserIds as $uid) {
        try {
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);
        } catch (Throwable) {
        }
    }
    // Restore exact pre-existing system_settings heartbeat row state (so live Compose worker / empty baseline stays exact)
    try {
        if ($preExistingDbHbRow !== null) {
            $pdo->prepare('INSERT INTO system_settings (setting_key, setting_value, setting_type, group_name, description, is_public) VALUES (?, ?, ?, ?, ?, 0) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
                ->execute([
                    $preExistingDbHbRow['setting_key'],
                    $preExistingDbHbRow['setting_value'],
                    $preExistingDbHbRow['setting_type'],
                    $preExistingDbHbRow['group_name'],
                    $preExistingDbHbRow['description'],
                ]);
        } else {
            $pdo->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([ChannelQueueService::DB_HEARTBEAT_SETTING_KEY]);
        }
    } catch (Throwable) {
    }
}

echo "\nSummary: {$passed}/{$total} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
