<?php

declare(strict_types=1);

namespace App\Services\Channels;

use App\Config\Config;
use App\Database\Database;
use App\Services\Channels\Adapters\GmailAdapter;
use App\Services\Channels\Adapters\MicrosoftEmailAdapter;
use App\Services\RedisService;
use PDO;
use Throwable;

/**
 * Centralized, strictly read-only operational health evaluator (Phase 4 Stage 5 - G7).
 *
 * Aggregates observed runtime state across:
 *  - Database (MySQL 8.0)
 *  - Storage writability
 *  - Redis (Healthy / Degraded / Unavailable / Not Configured + MySQL fallback state)
 *  - Vector store (Qdrant) & AI runtime (Ollama)
 *  - Channel worker liveness & heartbeat freshness (Redis + MySQL fallback, stale vs missing)
 *  - Scheduler task execution telemetry (UTC cadences, backoff, overdue, permanent failures)
 *  - OAuth refresh cooldowns, expired credentials & permanent auth failures (Gmail & Microsoft 365)
 *  - Email push subscription / watch renewal states (Gmail & Microsoft 365)
 *
 * Guarantees:
 *  - Purely read-only: never writes runtime keys, never triggers OAuth refresh or webhook renewal,
 *    never runs scheduler tasks, never acquires/releases worker or scheduler advisory locks.
 *  - Privacy-safe public summary vs authenticated admin diagnostics (zero secrets, tokens, emails,
 *    or cross-tenant identifiers in public output).
 */
class SystemHealthService
{
    public const WORKER_HEARTBEAT_TTL_SECONDS = 30;
    public const SCHEDULER_OVERDUE_MIN_GRACE_SECONDS = 30;
    public const SCHEDULER_OVERDUE_MAX_GRACE_SECONDS = 300;
    public const SCHEDULER_EXPECTED_GRACE_SECONDS = 90;

    /**
     * Collect full or public-safe system health snapshot.
     *
     * @param array<string, mixed> $options Supported keys:
     *   - include_details (bool): true for authenticated admin surface, false for public `/api/health.php`
     *   - now_ts (?int): deterministic UTC Unix timestamp override (used by tests)
     *   - skip_http_probes (bool): skip Qdrant/Ollama HTTP checks when running isolated unit checks
     *   - simulate_db_unavailable (bool): deterministic DB outage simulation in tests
     *   - storage_path (?string): optional custom storage path check
     *   - http_probe_overrides (array<string, array<string, mixed>>): optional test HTTP probe results
     *   - redis_probe_override (?array<string, mixed>): optional test Redis health override
     * @return array<string, mixed>
     */
    public static function collect(?PDO $pdo = null, array $options = []): array
    {
        $includeDetails = !empty($options['include_details']);
        $nowTs = isset($options['now_ts']) && is_int($options['now_ts']) ? $options['now_ts'] : time();
        $env = getenv('APP_ENV') ?: (Config::get('APP_ENV', 'production') ?: 'production');
        $storagePath = isset($options['storage_path']) && is_string($options['storage_path'])
            ? $options['storage_path']
            : (__DIR__ . '/../../../storage');

        $checks = [];
        $criticalFailure = false;
        $degradedReasons = [];

        // ---------------------------------------------------------------------
        // 1. MySQL Database Health (Critical Dependency)
        // ---------------------------------------------------------------------
        $dbConnected = false;
        $dbStart = microtime(true);
        if (!empty($options['simulate_db_unavailable'])) {
            $pdo = null;
            $criticalFailure = true;
            $checks['database'] = [
                'status' => 'error',
                'error' => 'Database connection failed',
            ];
        } else {
            try {
                $pdo = $pdo ?? Database::getConnection();
                $pdo->query('SELECT 1')->fetchColumn();
                $dbLatency = (int) round((microtime(true) - $dbStart) * 1000);
                $dbConnected = true;
                $checks['database'] = [
                    'status' => 'ok',
                    'latency_ms' => $dbLatency,
                ];
            } catch (Throwable) {
                $pdo = null;
                $criticalFailure = true;
                $checks['database'] = [
                    'status' => 'error',
                    'error' => 'Database connection failed',
                ];
            }
        }

        // ---------------------------------------------------------------------
        // 2. Vector Store (Qdrant) & 3. AI Runtime (Ollama)
        // ---------------------------------------------------------------------
        $probeOverrides = is_array($options['http_probe_overrides'] ?? null) ? $options['http_probe_overrides'] : [];
        if (isset($probeOverrides['vector_store']) && is_array($probeOverrides['vector_store'])) {
            $checks['vector_store'] = $probeOverrides['vector_store'];
        } elseif (!empty($options['skip_http_probes'])) {
            $checks['vector_store'] = ['status' => 'ok', 'service' => 'Qdrant', 'latency_ms' => 0];
        } else {
            $checks['vector_store'] = self::probeQdrant();
        }
        if (($checks['vector_store']['status'] ?? '') !== 'ok') {
            $degradedReasons[] = 'vector_store';
        }

        if (isset($probeOverrides['ai_runtime']) && is_array($probeOverrides['ai_runtime'])) {
            $checks['ai_runtime'] = $probeOverrides['ai_runtime'];
        } elseif (!empty($options['skip_http_probes'])) {
            $checks['ai_runtime'] = ['status' => 'ok', 'service' => 'Ollama', 'models_available' => 0, 'latency_ms' => 0];
        } else {
            $checks['ai_runtime'] = self::probeOllama();
        }
        if (($checks['ai_runtime']['status'] ?? '') !== 'ok') {
            $degradedReasons[] = 'ai_runtime';
        }

        // ---------------------------------------------------------------------
        // 3B. Redis Health (Follows actual MySQL fallback architecture)
        // ---------------------------------------------------------------------
        $redisConfigured = RedisService::isConfigured();
        if (isset($options['redis_probe_override']) && is_array($options['redis_probe_override'])) {
            $redisHealth = $options['redis_probe_override'];
            if (array_key_exists('configured', $redisHealth)) {
                $redisConfigured = (bool) $redisHealth['configured'];
            }
        } else {
            $redisHealth = $redisConfigured
                ? RedisService::getHealth()
                : ['status' => 'not_configured', 'latency_ms' => null, 'detail' => 'Not Configured'];
        }
        $redisStatus = strtolower((string) ($redisHealth['status'] ?? ($redisConfigured ? 'unavailable' : 'not_configured')));
        $mysqlFallbackActive = $dbConnected && $redisConfigured && $redisStatus === 'unavailable';

        $checks['redis'] = [
            'status' => $redisStatus,
            'configured' => $redisConfigured,
            'latency_ms' => $redisHealth['latency_ms'] ?? null,
            'mysql_fallback_active' => $mysqlFallbackActive,
        ];
        if ($includeDetails) {
            $checks['redis']['detail'] = ChannelErrorSanitizer::sanitize((string) ($redisHealth['detail'] ?? ''), [], 200);
        }
        if ($redisConfigured && in_array($redisStatus, ['degraded', 'unavailable'], true)) {
            $degradedReasons[] = 'redis';
        }

        // ---------------------------------------------------------------------
        // 4. Shared Runtime Snapshot from `system_settings` (Single Query)
        // ---------------------------------------------------------------------
        $runtimeMap = [];
        $refreshBufferSeconds = EmailOAuthRenewalPolicy::DEFAULT_REFRESH_BUFFER_SECONDS;
        if ($dbConnected && $pdo !== null) {
            $shared = self::loadRuntimeSnapshot($pdo);
            $runtimeMap = $shared['runtime_map'];
            $refreshBufferSeconds = $shared['refresh_buffer_seconds'];
        }

        // ---------------------------------------------------------------------
        // 4A. Automation Queue Status (UTC consistent)
        // ---------------------------------------------------------------------
        if ($dbConnected && $pdo !== null) {
            $checks['automation_queue'] = self::evaluateAutomationQueue($pdo);
            if (($checks['automation_queue']['status'] ?? 'ok') !== 'ok') {
                $degradedReasons[] = 'automation_queue';
            }
        }

        // ---------------------------------------------------------------------
        // 4B. Channel Queue & Worker Health (Never fabricates state on DB down)
        // ---------------------------------------------------------------------
        if ($dbConnected && $pdo !== null) {
            $queueEval = self::evaluateWorkerAndQueue(
                $pdo,
                $runtimeMap,
                $redisConfigured,
                $redisStatus,
                $mysqlFallbackActive,
                $nowTs,
                $includeDetails
            );
            $checks['channel_queue'] = $queueEval['channel_queue'];
            $checks['worker'] = $queueEval['worker'];
            if (($checks['worker']['status'] ?? 'degraded') !== 'healthy') {
                $degradedReasons[] = 'worker';
            }
            if (($checks['channel_queue']['status'] ?? 'ok') !== 'ok') {
                $degradedReasons[] = 'channel_queue';
            }
        } else {
            $checks['channel_queue'] = ['status' => 'unknown', 'worker_alive' => false];
            $checks['worker'] = [
                'status' => 'unavailable',
                'state' => 'database_unavailable',
                'alive' => false,
                'heartbeat_fresh' => false,
                'stale' => false,
                'heartbeat_source' => null,
                'mysql_fallback_active' => false,
            ];
        }

        // ---------------------------------------------------------------------
        // 4C. Scheduler Execution Health
        // ---------------------------------------------------------------------
        if ($dbConnected) {
            $checks['scheduler'] = self::evaluateSchedulerHealth($runtimeMap, $nowTs, $includeDetails);
            if (($checks['scheduler']['status'] ?? 'degraded') !== 'healthy') {
                $degradedReasons[] = 'scheduler';
            }
        } else {
            $checks['scheduler'] = [
                'status' => 'unavailable',
                'state' => 'database_unavailable',
                'tasks' => [],
            ];
        }

        // ---------------------------------------------------------------------
        // 4D. OAuth Refresh & Email Webhook Subscription Renewal Health
        // ---------------------------------------------------------------------
        if ($dbConnected && $pdo !== null) {
            $checks['oauth_renewal'] = self::evaluateOAuthHealth(
                $pdo,
                $runtimeMap,
                $refreshBufferSeconds,
                $nowTs,
                $includeDetails
            );
            if (($checks['oauth_renewal']['status'] ?? 'healthy') === 'degraded') {
                $degradedReasons[] = 'oauth_renewal';
            }

            $checks['email_subscriptions'] = self::evaluateEmailRenewalHealth(
                $pdo,
                $runtimeMap,
                $nowTs,
                $includeDetails
            );
            if (($checks['email_subscriptions']['status'] ?? 'healthy') === 'degraded') {
                $degradedReasons[] = 'email_subscriptions';
            }
        } else {
            $checks['oauth_renewal'] = [
                'status' => 'unavailable',
                'state' => 'database_unavailable',
                'providers' => [],
            ];
            $checks['email_subscriptions'] = [
                'status' => 'unavailable',
                'state' => 'database_unavailable',
                'providers' => [],
            ];
        }

        // ---------------------------------------------------------------------
        // 5. Storage Directory Permissions (Critical Dependency)
        // ---------------------------------------------------------------------
        $isWritable = is_dir($storagePath) && is_writable($storagePath);
        $checks['storage'] = [
            'status' => $isWritable ? 'ok' : 'error',
            'writable' => $isWritable,
        ];
        if (!$isWritable) {
            $criticalFailure = true;
        }

        // ---------------------------------------------------------------------
        // 6. Overall Deterministic Status & HTTP Code
        // ---------------------------------------------------------------------
        $degradedReasons = array_values(array_unique($degradedReasons));
        $overallStatus = $criticalFailure
            ? 'unhealthy'
            : (count($degradedReasons) > 0 ? 'degraded' : 'healthy');

        $checks['application'] = [
            'status' => $overallStatus === 'healthy' ? 'ok' : $overallStatus,
            'state' => $overallStatus,
            'degraded_components' => $degradedReasons,
        ];

        $httpStatus = $overallStatus === 'unhealthy' ? 503 : 200;

        $response = [
            'status' => $overallStatus,
            'http_status' => $httpStatus,
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z', $nowTs),
            'app' => 'Monk IT X AI Chatbot SaaS',
            'environment' => $env,
            'checks' => $checks,
        ];

        if ($includeDetails || in_array($env, ['local', 'testing'], true)) {
            $response['php_version'] = PHP_VERSION;
        }

        if ($includeDetails) {
            $response['summary'] = [
                'overall_status' => $overallStatus,
                'critical_failure' => $criticalFailure,
                'degraded_components' => $degradedReasons,
                'refresh_buffer_seconds' => $refreshBufferSeconds,
                'utc_time' => gmdate('Y-m-d\TH:i:s\Z', $nowTs),
            ];
        }

        return $response;
    }

    /**
     * Load all `runtime.*` rows and `OAUTH_REFRESH_BUFFER_SECONDS` in a single query.
     *
     * @return array{runtime_map: array<string, mixed>, refresh_buffer_seconds: int}
     */
    public static function loadRuntimeSnapshot(PDO $pdo): array
    {
        $map = [];
        $buffer = EmailOAuthRenewalPolicy::DEFAULT_REFRESH_BUFFER_SECONDS;

        $envBuf = Config::get(EmailOAuthRenewalPolicy::REFRESH_BUFFER_SETTING_KEY);
        $hasEnvBuf = ($envBuf !== null && trim($envBuf) !== '');
        if ($hasEnvBuf) {
            $buffer = EmailOAuthRenewalPolicy::validateRefreshBufferSeconds($envBuf)['value'];
        }

        try {
            $stmt = $pdo->query(
                "SELECT setting_key, setting_value
                 FROM system_settings
                 WHERE setting_key LIKE 'runtime.%'
                    OR setting_key = 'OAUTH_REFRESH_BUFFER_SECONDS'"
            );
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $key = (string) ($row['setting_key'] ?? '');
                $val = (string) ($row['setting_value'] ?? '');
                if ($key === EmailOAuthRenewalPolicy::REFRESH_BUFFER_SETTING_KEY) {
                    if (!$hasEnvBuf && trim($val) !== '') {
                        $buffer = EmailOAuthRenewalPolicy::validateRefreshBufferSeconds($val)['value'];
                    }
                    continue;
                }
                if ($key !== '' && $val !== '') {
                    $decoded = json_decode($val, true);
                    if (is_array($decoded)) {
                        $map[$key] = $decoded;
                    }
                }
            }
        } catch (Throwable) {
        }

        return [
            'runtime_map' => $map,
            'refresh_buffer_seconds' => $buffer,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function evaluateAutomationQueue(PDO $pdo): array
    {
        try {
            $qStmt = $pdo->query("
                SELECT
                    COUNT(CASE WHEN status = 'pending' THEN 1 END) AS pending,
                    COUNT(CASE WHEN status = 'running' THEN 1 END) AS running,
                    COUNT(CASE WHEN status = 'retrying' THEN 1 END) AS retrying,
                    COUNT(CASE WHEN status = 'failed' THEN 1 END) AS failed,
                    COUNT(CASE WHEN status = 'running' AND locked_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE) THEN 1 END) AS stuck
                FROM automation_queue
            ");
            $qStats = $qStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $stuck = (int) ($qStats['stuck'] ?? 0);
            return [
                'status' => $stuck > 20 ? 'warning' : 'ok',
                'pending' => (int) ($qStats['pending'] ?? 0),
                'running' => (int) ($qStats['running'] ?? 0),
                'retrying' => (int) ($qStats['retrying'] ?? 0),
                'failed' => (int) ($qStats['failed'] ?? 0),
                'stuck' => $stuck,
            ];
        } catch (Throwable) {
            return ['status' => 'unknown'];
        }
    }

    /**
     * Evaluate channel_queue metrics and worker heartbeat freshness/staleness without writing state.
     *
     * @param array<string, mixed> $runtimeMap
     * @return array{channel_queue: array<string, mixed>, worker: array<string, mixed>}
     */
    public static function evaluateWorkerAndQueue(
        PDO $pdo,
        array $runtimeMap,
        bool $redisConfigured,
        string $redisStatus,
        bool $mysqlFallbackActive,
        int $nowTs,
        bool $includeDetails = false
    ): array {
        $counts = ['pending' => 0, 'running' => 0, 'retrying' => 0, 'failed' => 0, 'stuck' => 0];
        try {
            $stmt = $pdo->query(
                'SELECT
                    COUNT(CASE WHEN status = "pending" THEN 1 END) AS pending,
                    COUNT(CASE WHEN status = "running" THEN 1 END) AS running,
                    COUNT(CASE WHEN status = "retrying" THEN 1 END) AS retrying,
                    COUNT(CASE WHEN status = "failed" THEN 1 END) AS failed,
                    COUNT(CASE WHEN status = "running" AND locked_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . ChannelQueueService::STUCK_LOCK_MINUTES . ' MINUTE) THEN 1 END) AS stuck
                 FROM channel_jobs'
            );
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $counts = $row;
            }
        } catch (Throwable) {
        }

        $redisQueueLen = null;
        $redisRawHb = null;
        if ($redisConfigured && $redisStatus !== 'unavailable') {
            $redisQueueLen = RedisService::lLen(ChannelQueueService::REDIS_QUEUE_KEY);
            $raw = RedisService::get(ChannelQueueService::REDIS_WORKER_HEARTBEAT_KEY);
            if (is_string($raw) && $raw !== '') {
                $dec = json_decode($raw, true);
                if (is_array($dec)) {
                    $dec['source'] = 'redis';
                    $redisRawHb = $dec;
                }
            }
        }

        $dbRawHb = isset($runtimeMap[ChannelQueueService::DB_HEARTBEAT_SETTING_KEY])
            && is_array($runtimeMap[ChannelQueueService::DB_HEARTBEAT_SETTING_KEY])
            ? $runtimeMap[ChannelQueueService::DB_HEARTBEAT_SETTING_KEY]
            : null;
        if ($dbRawHb !== null) {
            $dbRawHb['source'] = 'mysql_fallback';
        }

        // Select freshest candidate across Redis and MySQL (if Redis returned fresh, prefer Redis;
        // if Redis empty or expired, inspect MySQL candidate to distinguish fresh vs stale vs missing)
        $freshHb = null;
        $staleHb = null;

        foreach ([$redisRawHb, $dbRawHb] as $cand) {
            if (!is_array($cand)) {
                continue;
            }
            $expTs = isset($cand['expires_at_ts']) ? (int) $cand['expires_at_ts'] : 0;
            $hbTs = isset($cand['ts']) ? (int) $cand['ts'] : (EmailOAuthRenewalPolicy::parseUtc($cand['last_heartbeat_utc'] ?? null) ?? 0);
            $isExpired = ($expTs > 0 && $expTs <= $nowTs)
                || ($expTs === 0 && $hbTs > 0 && ($nowTs - $hbTs) > self::WORKER_HEARTBEAT_TTL_SECONDS);

            if (!$isExpired) {
                if ($freshHb === null) {
                    $freshHb = $cand;
                }
            } else {
                if ($staleHb === null || ($hbTs > (int) ($staleHb['ts'] ?? 0))) {
                    $staleHb = $cand;
                }
            }
        }

        $stuckCount = (int) ($counts['stuck'] ?? 0);
        $failedCount = (int) ($counts['failed'] ?? 0);
        $alive = ($freshHb !== null);
        $hb = $freshHb ?? $staleHb;

        $ageSeconds = null;
        $lastHbUtc = null;
        $expiresAtUtc = null;
        if (is_array($hb)) {
            $hbTs = isset($hb['ts']) ? (int) $hb['ts'] : (EmailOAuthRenewalPolicy::parseUtc($hb['last_heartbeat_utc'] ?? null) ?? null);
            if ($hbTs !== null && $hbTs > 0) {
                $ageSeconds = max(0, $nowTs - $hbTs);
            }
            $lastHbUtc = isset($hb['last_heartbeat_utc']) ? (string) $hb['last_heartbeat_utc'] : null;
            $expiresAtUtc = isset($hb['expires_at_utc']) ? (string) $hb['expires_at_utc'] : null;
        }

        if ($alive) {
            $workerState = 'running';
            $workerStatus = 'healthy';
            $stale = false;
        } elseif ($staleHb !== null) {
            $workerState = 'stale';
            $workerStatus = 'degraded';
            $stale = true;
        } else {
            $workerState = 'missing';
            $workerStatus = 'degraded';
            $stale = false;
        }

        // Preserve existing channel_queue contract for Stage 1–4 callers & regression suites,
        // while avoiding leaking hostnames/PIDs on public response outside existing worker_heartbeat compatibility.
        $publicHeartbeat = null;
        if ($freshHb !== null) {
            $publicHeartbeat = $includeDetails
                ? $freshHb
                : [
                    'worker_id' => (string) ($freshHb['worker_id'] ?? ''),
                    'status' => (string) ($freshHb['status'] ?? 'alive'),
                    'mode' => (string) ($freshHb['mode'] ?? ''),
                    'started_at_utc' => $freshHb['started_at_utc'] ?? null,
                    'last_heartbeat_utc' => $freshHb['last_heartbeat_utc'] ?? null,
                    'expires_at_utc' => $freshHb['expires_at_utc'] ?? null,
                    'source' => $freshHb['source'] ?? null,
                ];
        }

        $channelQueue = [
            'status' => ($stuckCount > 20) ? 'warning' : 'ok',
            'pending' => (int) ($counts['pending'] ?? 0),
            'running' => (int) ($counts['running'] ?? 0),
            'retrying' => (int) ($counts['retrying'] ?? 0),
            'failed' => $failedCount,
            'stuck' => $stuckCount,
            'redis_configured' => $redisConfigured,
            'redis_status' => $redisStatus,
            'redis_queue_depth' => $redisQueueLen,
            'mysql_fallback_active' => $mysqlFallbackActive,
            'worker_alive' => $alive,
            'heartbeat_source' => $freshHb['source'] ?? null,
            'worker_heartbeat' => $publicHeartbeat,
        ];

        $workerSummary = [
            'status' => $workerStatus,
            'state' => $workerState,
            'alive' => $alive,
            'heartbeat_fresh' => $alive,
            'stale' => $stale,
            'age_seconds' => $ageSeconds,
            'last_heartbeat_utc' => $lastHbUtc,
            'expires_at_utc' => $expiresAtUtc,
            'heartbeat_source' => $freshHb['source'] ?? ($staleHb['source'] ?? null),
            'mysql_fallback_active' => $mysqlFallbackActive,
        ];
        if ($includeDetails && is_array($hb)) {
            $workerSummary['worker_id'] = $hb['worker_id'] ?? null;
            $workerSummary['mode'] = $hb['mode'] ?? null;
            $workerSummary['started_at_utc'] = $hb['started_at_utc'] ?? null;
            $workerSummary['pid'] = $hb['pid'] ?? null;
        }

        return [
            'channel_queue' => $channelQueue,
            'worker' => $workerSummary,
        ];
    }

    /**
     * Evaluate all registered scheduler tasks in strict UTC using persisted Stage 3 telemetry.
     *
     * @param array<string, mixed> $runtimeMap
     * @return array<string, mixed>
     */
    public static function evaluateSchedulerHealth(array $runtimeMap, int $nowTs, bool $includeDetails = false): array
    {
        $tasks = [];
        $counts = [
            'healthy' => 0,
            'missing_telemetry' => 0,
            'overdue' => 0,
            'backoff' => 0,
            'failing' => 0,
            'permanent_failed' => 0,
        ];
        $anyDegraded = false;

        foreach (ChannelSchedulerService::DEFAULT_ORDER as $taskName) {
            $def = ChannelSchedulerService::getTaskDefinition($taskName);
            $cadence = (int) ($def['cadence_seconds'] ?? 60);
            $grace = min(
                self::SCHEDULER_OVERDUE_MAX_GRACE_SECONDS,
                max(self::SCHEDULER_OVERDUE_MIN_GRACE_SECONDS, (int) round($cadence * 0.5))
            );
            $settingKey = ChannelSchedulerService::settingKeyForTask($taskName);
            $raw = isset($runtimeMap[$settingKey]) && is_array($runtimeMap[$settingKey]) ? $runtimeMap[$settingKey] : null;

            if ($raw === null) {
                $anyDegraded = true;
                $counts['missing_telemetry']++;
                $tasks[$taskName] = [
                    'status' => 'degraded',
                    'state' => 'missing_telemetry',
                    'cadence_seconds' => $cadence,
                    'last_status' => 'never_run',
                    'last_run_at' => null,
                    'last_success_at' => null,
                    'next_run_at' => null,
                    'consecutive_failures' => 0,
                    'backoff_active' => false,
                    'overdue' => false,
                    'permanent_failed' => false,
                    'missing_telemetry' => true,
                ];
                if ($includeDetails) {
                    $tasks[$taskName]['last_error'] = null;
                    $tasks[$taskName]['lock_name'] = $def['lock_name'] ?? null;
                }
                continue;
            }

            $lastStatus = (string) ($raw['last_status'] ?? 'never_run');
            $lastRunAt = isset($raw['last_run_at']) && is_string($raw['last_run_at']) ? $raw['last_run_at'] : null;
            $lastSuccessAt = isset($raw['last_success_at']) && is_string($raw['last_success_at']) ? $raw['last_success_at'] : null;
            $nextRunAt = isset($raw['next_run_at']) && is_string($raw['next_run_at']) ? $raw['next_run_at'] : null;
            $failures = (int) ($raw['consecutive_failures'] ?? 0);
            $backoffSeconds = (int) ($raw['backoff_seconds'] ?? 0);
            $nextRunTs = ChannelSchedulerService::parseUtcTimestamp($nextRunAt);

            $isPermanent = ($lastStatus === 'permanent_failed');
            $backoffActive = (!$isPermanent && $failures > 0 && $nextRunTs !== null && $nextRunTs > $nowTs);
            $isOverdue = (!$isPermanent && $nextRunTs !== null && $nowTs > ($nextRunTs + $grace));
            $overdueSeconds = ($isOverdue && $nextRunTs !== null) ? ($nowTs - $nextRunTs) : 0;

            if ($isPermanent) {
                $taskState = 'permanent_failed';
                $taskHealth = 'degraded';
                $counts['permanent_failed']++;
                $anyDegraded = true;
            } elseif ($backoffActive) {
                $taskState = 'backoff';
                $taskHealth = 'degraded';
                $counts['backoff']++;
                $anyDegraded = true;
            } elseif ($failures > 0 || in_array($lastStatus, ['failed', 'partial_error'], true)) {
                $taskState = $isOverdue ? 'overdue' : 'failing';
                $taskHealth = 'degraded';
                $counts[$isOverdue ? 'overdue' : 'failing']++;
                $anyDegraded = true;
            } elseif ($lastStatus === 'never_run' || $lastRunAt === null) {
                $taskState = 'missing_telemetry';
                $taskHealth = 'degraded';
                $counts['missing_telemetry']++;
                $anyDegraded = true;
            } elseif ($isOverdue) {
                $taskState = 'overdue';
                $taskHealth = 'degraded';
                $counts['overdue']++;
                $anyDegraded = true;
            } else {
                // Both 'ok' and 'skipped_safety_guard' within expected UTC schedule + grace are healthy
                $taskState = $lastStatus === 'skipped_safety_guard' ? 'safety_guarded' : 'ok';
                $taskHealth = 'healthy';
                $counts['healthy']++;
            }

            $entry = [
                'status' => $taskHealth,
                'state' => $taskState,
                'cadence_seconds' => $cadence,
                'last_status' => $lastStatus,
                'last_run_at' => $lastRunAt,
                'last_success_at' => $lastSuccessAt,
                'next_run_at' => $nextRunAt,
                'consecutive_failures' => $failures,
                'backoff_active' => $backoffActive,
                'overdue' => $isOverdue,
                'overdue_seconds' => $overdueSeconds,
                'permanent_failed' => $isPermanent,
                'missing_telemetry' => false,
            ];

            if ($includeDetails) {
                $entry['backoff_seconds'] = $backoffSeconds;
                $entry['last_duration_ms'] = (int) ($raw['last_duration_ms'] ?? 0);
                $entry['missed_run_recovered'] = !empty($raw['missed_run_recovered']);
                $entry['missed_by_seconds'] = (int) ($raw['missed_by_seconds'] ?? 0);
                $entry['last_recovered_from_missed_at'] = $raw['last_recovered_from_missed_at'] ?? null;
                $entry['lock_name'] = $def['lock_name'] ?? null;
                $entry['last_error'] = !empty($raw['last_error'])
                    ? ChannelErrorSanitizer::sanitize((string) $raw['last_error'], [], 300)
                    : null;
                $entry['last_result'] = is_array($raw['last_result'] ?? null) ? $raw['last_result'] : [];
            }

            $tasks[$taskName] = $entry;
        }

        return [
            'status' => $anyDegraded ? 'degraded' : 'healthy',
            'state' => $anyDegraded ? 'degraded' : 'healthy',
            'total_tasks' => count(ChannelSchedulerService::DEFAULT_ORDER),
            'counts' => $counts,
            'tasks' => $tasks,
        ];
    }

    /**
     * Evaluate OAuth refresh state across Gmail & Microsoft integrations without triggering refresh
     * and without relying solely on cooldown key absence.
     *
     * @param array<string, mixed> $runtimeMap
     * @return array<string, mixed>
     */
    public static function evaluateOAuthHealth(
        PDO $pdo,
        array $runtimeMap,
        int $refreshBufferSeconds,
        int $nowTs,
        bool $includeDetails = false
    ): array {
        $providersCfg = [
            'gmail' => [
                'channel_type' => 'email_gmail',
                'configured' => GoogleEmailOAuthService::isConfigured(),
            ],
            'microsoft' => [
                'channel_type' => 'email_microsoft',
                'configured' => MicrosoftEmailOAuthService::isConfigured(),
            ],
        ];

        $integrationsByChannel = ['email_gmail' => [], 'email_microsoft' => []];
        try {
            $stmt = $pdo->query(
                "SELECT id, organization_id, channel_type, status, health_status, token_expires_at, refresh_after_at, last_error, last_health_check_at
                 FROM channel_integrations
                 WHERE channel_type IN ('email_gmail', 'email_microsoft')
                   AND status = 'active'
                 ORDER BY id ASC"
            );
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $ch = (string) ($row['channel_type'] ?? '');
                if (isset($integrationsByChannel[$ch])) {
                    $integrationsByChannel[$ch][] = $row;
                }
            }
        } catch (Throwable) {
        }

        // Group runtime.oauth_refresh_state.<provider>.<id> from single shared snapshot
        $cooldownsByProv = ['gmail' => [], 'microsoft' => []];
        foreach ($runtimeMap as $key => $val) {
            if (!str_starts_with($key, EmailOAuthRenewalPolicy::SETTING_OAUTH_PREFIX) || !is_array($val)) {
                continue;
            }
            $rest = substr($key, strlen(EmailOAuthRenewalPolicy::SETTING_OAUTH_PREFIX));
            $parts = explode('.', $rest, 2);
            if (count($parts) === 2 && isset($cooldownsByProv[$parts[0]])) {
                $cooldownsByProv[$parts[0]][(int) $parts[1]] = $val;
            }
        }

        $providersOut = [];
        $anyDegraded = false;
        $anyConfigured = false;

        foreach ($providersCfg as $prov => $meta) {
            $isConfigured = $meta['configured'];
            if ($isConfigured) {
                $anyConfigured = true;
            }
            $rows = $integrationsByChannel[$meta['channel_type']] ?? [];
            $provCooldowns = $cooldownsByProv[$prov] ?? [];

            $activeCount = count($rows);
            $activeCooldownCount = 0;
            $transientCount = 0;
            $permanentCount = 0;
            $expiredTokenCount = 0;
            $degradedRowCount = 0;
            $seenIds = [];
            $issues = [];

            foreach ($rows as $row) {
                $intId = (int) $row['id'];
                $seenIds[$intId] = true;
                $healthStatus = strtolower(trim((string) ($row['health_status'] ?? 'healthy')));
                $expTs = EmailOAuthRenewalPolicy::parseUtc(isset($row['token_expires_at']) ? (string) $row['token_expires_at'] : null);
                $tokenExpiredTime = ($expTs !== null && $expTs <= $nowTs);
                if ($tokenExpiredTime) {
                    $expiredTokenCount++;
                }

                $cdState = $provCooldowns[$intId] ?? null;
                $hasPermCooldown = is_array($cdState) && !empty($cdState['permanent']);
                $nextRetryTs = is_array($cdState) ? EmailOAuthRenewalPolicy::parseUtc(isset($cdState['next_retry_at']) ? (string) $cdState['next_retry_at'] : null) : null;
                $hasActiveCooldown = is_array($cdState) && !$hasPermCooldown && ($nextRetryTs !== null && $nextRetryTs > $nowTs);
                $hasPendingTransient = is_array($cdState) && !$hasPermCooldown && (($cdState['status'] ?? '') === 'cooldown' || (int) ($cdState['failure_count'] ?? 0) > 0);

                if ($hasPermCooldown || $healthStatus === 'token_expired') {
                    $permanentCount++;
                    if ($includeDetails) {
                        $issues[] = self::formatAdminOAuthIssue($prov, 'permanent_auth_failure', $row, $cdState, $nowTs);
                    }
                } elseif ($hasActiveCooldown || $hasPendingTransient) {
                    if ($hasActiveCooldown) {
                        $activeCooldownCount++;
                    }
                    $transientCount++;
                    if ($includeDetails) {
                        $issues[] = self::formatAdminOAuthIssue($prov, $hasActiveCooldown ? 'transient_cooldown' : 'transient_failure', $row, $cdState, $nowTs);
                    }
                } elseif (in_array($healthStatus, ['degraded', 'error'], true) || $tokenExpiredTime) {
                    $degradedRowCount++;
                    if ($includeDetails) {
                        $issues[] = self::formatAdminOAuthIssue(
                            $prov,
                            $tokenExpiredTime ? 'token_expired_unrefreshed' : 'integration_' . $healthStatus,
                            $row,
                            $cdState,
                            $nowTs
                        );
                    }
                }
            }

            // Also inspect any orphan/explicit cooldown keys not attached to an active row returned above
            foreach ($provCooldowns as $intId => $cdState) {
                if (isset($seenIds[$intId]) || !is_array($cdState)) {
                    continue;
                }
                if (!empty($cdState['permanent'])) {
                    $permanentCount++;
                    if ($includeDetails) {
                        $issues[] = self::formatAdminOAuthIssue($prov, 'permanent_auth_failure', ['id' => $intId], $cdState, $nowTs);
                    }
                } else {
                    $nextRetryTs = EmailOAuthRenewalPolicy::parseUtc(isset($cdState['next_retry_at']) ? (string) $cdState['next_retry_at'] : null);
                    if ($nextRetryTs !== null && $nextRetryTs > $nowTs) {
                        $activeCooldownCount++;
                        $transientCount++;
                        if ($includeDetails) {
                            $issues[] = self::formatAdminOAuthIssue($prov, 'transient_cooldown', ['id' => $intId], $cdState, $nowTs);
                        }
                    }
                }
            }

            if ($permanentCount > 0) {
                $status = 'degraded';
                $state = 'permanent_failure';
                $anyDegraded = true;
            } elseif ($activeCooldownCount > 0 || $transientCount > 0) {
                $status = 'degraded';
                $state = $activeCooldownCount > 0 ? 'cooldown' : 'transient_failure';
                $anyDegraded = true;
            } elseif ($degradedRowCount > 0 || $expiredTokenCount > 0) {
                $status = 'degraded';
                $state = $expiredTokenCount > 0 ? 'credentials_expired' : 'degraded';
                $anyDegraded = true;
            } elseif (!$isConfigured && $activeCount > 0) {
                $status = 'degraded';
                $state = 'provider_unconfigured';
                $anyDegraded = true;
            } elseif (!$isConfigured && $activeCount === 0) {
                // Optional provider not configured & zero connected integrations -> informational, not an outage
                $status = 'not_configured';
                $state = 'not_configured';
            } else {
                $status = 'healthy';
                $state = $activeCount > 0 ? 'healthy' : 'ready';
            }

            $provData = [
                'configured' => $isConfigured,
                'status' => $status,
                'state' => $state,
                'active_integrations' => $activeCount,
                'cooldown_active' => $activeCooldownCount,
                'transient_failures' => $transientCount,
                'permanent_failures' => $permanentCount,
                'expired_credentials' => $expiredTokenCount,
            ];
            if ($includeDetails) {
                $provData['issues'] = $issues;
            }

            $providersOut[$prov] = $provData;
        }

        return [
            'status' => $anyDegraded ? 'degraded' : ($anyConfigured ? 'healthy' : 'not_configured'),
            'configured' => $anyConfigured,
            'refresh_buffer_seconds' => $refreshBufferSeconds,
            'providers' => $providersOut,
        ];
    }

    /**
     * Evaluate Gmail Watch & Microsoft Graph subscription renewal health across active mailboxes.
     *
     * @param array<string, mixed> $runtimeMap
     * @return array<string, mixed>
     */
    public static function evaluateEmailRenewalHealth(
        PDO $pdo,
        array $runtimeMap,
        int $nowTs,
        bool $includeDetails = false
    ): array {
        $gmailTopicConfigured = GoogleEmailOAuthService::getPubSubTopic() !== '';
        $msWebhookUrl = MicrosoftEmailOAuthService::resolveWebhookUrl();
        $msWebhookConfigured = MicrosoftEmailOAuthService::isConfigured()
            && str_starts_with(strtolower($msWebhookUrl), 'https://');

        $providerConfig = [
            'gmail' => [
                'webhook_ready' => GoogleEmailOAuthService::isConfigured() && $gmailTopicConfigured,
            ],
            'microsoft' => [
                'webhook_ready' => $msWebhookConfigured,
            ],
        ];

        $mailboxes = ['gmail' => [], 'microsoft' => []];
        try {
            $stmt = $pdo->query(
                "SELECT cem.id, cem.organization_id, cem.channel_integration_id, cem.provider, cem.status,
                        cem.watch_expires_at, cem.subscription_id, cem.subscription_expires_at,
                        cem.last_sync_at, cem.last_sync_error
                 FROM channel_email_mailboxes cem
                 INNER JOIN channel_integrations ci ON ci.id = cem.channel_integration_id
                 WHERE cem.provider IN ('gmail', 'microsoft')
                   AND cem.status = 'active'
                   AND ci.status = 'active'
                 ORDER BY cem.id ASC"
            );
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $mb) {
                $prov = (string) ($mb['provider'] ?? '');
                if (isset($mailboxes[$prov])) {
                    $mailboxes[$prov][] = $mb;
                }
            }
        } catch (Throwable) {
        }

        // Also capture any standalone runtime.email_renewal_state.* entries cleanly
        $renewalRuntime = ['gmail' => [], 'microsoft' => []];
        foreach ($runtimeMap as $key => $val) {
            if (!str_starts_with($key, EmailOAuthRenewalPolicy::SETTING_RENEWAL_PREFIX) || !is_array($val)) {
                continue;
            }
            $rest = substr($key, strlen(EmailOAuthRenewalPolicy::SETTING_RENEWAL_PREFIX));
            $parts = explode('.', $rest, 2);
            if (count($parts) === 2 && isset($renewalRuntime[$parts[0]])) {
                $renewalRuntime[$parts[0]][(int) $parts[1]] = $val;
            }
        }

        $providersOut = [];
        $anyDegraded = false;
        $anyReady = false;

        foreach ($providerConfig as $prov => $meta) {
            if ($meta['webhook_ready']) {
                $anyReady = true;
            }
            $states = [
                'active' => 0,
                'expiring' => 0,
                'expired' => 0,
                'missing' => 0,
                'renewal_in_progress' => 0,
                'renewal_failed' => 0,
                'permanent_failed' => 0,
            ];
            $issues = [];
            $seenMailboxIds = [];

            foreach ($mailboxes[$prov] as $mb) {
                $mbId = (int) ($mb['id'] ?? 0);
                $seenMailboxIds[$mbId] = true;
                $classifiedState = $prov === 'gmail'
                    ? GmailAdapter::classifyWatchState($pdo, $mb, $nowTs)
                    : MicrosoftEmailAdapter::classifySubscriptionState($pdo, $mb, $nowTs);

                if (isset($states[$classifiedState])) {
                    $states[$classifiedState]++;
                } else {
                    $states['renewal_failed']++;
                }

                if ($includeDetails && !in_array($classifiedState, ['active'], true)) {
                    $rt = $renewalRuntime[$prov][$mbId] ?? null;
                    $expCol = $prov === 'gmail' ? ($mb['watch_expires_at'] ?? null) : ($mb['subscription_expires_at'] ?? null);
                    $nextRetryAt = is_array($rt) ? ($rt['next_retry_at'] ?? null) : null;
                    $retryAfter = 0;
                    if (is_string($nextRetryAt)) {
                        $rtTs = EmailOAuthRenewalPolicy::parseUtc($nextRetryAt);
                        if ($rtTs !== null && $rtTs > $nowTs) {
                            $retryAfter = $rtTs - $nowTs;
                        }
                    }
                    $issues[] = [
                        'provider' => $prov,
                        'mailbox_ref' => 'mb#' . $mbId,
                        'organization_id' => (int) ($mb['organization_id'] ?? 0),
                        'state' => $classifiedState,
                        'category' => is_array($rt) ? (string) ($rt['category'] ?? $classifiedState) : $classifiedState,
                        'expires_at_utc' => $expCol ? gmdate('Y-m-d\TH:i:s\Z', (int) (EmailOAuthRenewalPolicy::parseUtc((string) $expCol) ?? 0)) : null,
                        'next_retry_at' => $nextRetryAt,
                        'retry_after_seconds' => $retryAfter,
                        'failure_count' => is_array($rt) ? (int) ($rt['failure_count'] ?? 0) : 0,
                        'error' => is_array($rt) && !empty($rt['last_error'])
                            ? ChannelErrorSanitizer::sanitize((string) $rt['last_error'], [], 240)
                            : (!empty($mb['last_sync_error']) ? ChannelErrorSanitizer::sanitize((string) $mb['last_sync_error'], [], 240) : null),
                    ];
                }
            }

            // Include orphan/explicit runtime renewal state entries if present
            foreach ($renewalRuntime[$prov] as $mbId => $rt) {
                if (isset($seenMailboxIds[$mbId]) || !is_array($rt)) {
                    continue;
                }
                if (!empty($rt['permanent'])) {
                    $states['permanent_failed']++;
                } else {
                    $rtTs = EmailOAuthRenewalPolicy::parseUtc(isset($rt['next_retry_at']) ? (string) $rt['next_retry_at'] : null);
                    if ($rtTs !== null && $rtTs > $nowTs) {
                        $states['renewal_failed']++;
                    }
                }
            }

            $totalMb = count($mailboxes[$prov]);
            $hasFailure = ($states['permanent_failed'] > 0 || $states['renewal_failed'] > 0 || $states['expired'] > 0 || $states['missing'] > 0);

            if ($states['permanent_failed'] > 0) {
                $status = 'degraded';
                $topState = 'permanent_failed';
                $anyDegraded = true;
            } elseif ($states['renewal_failed'] > 0) {
                $status = 'degraded';
                $topState = 'renewal_failed';
                $anyDegraded = true;
            } elseif ($states['expired'] > 0) {
                $status = 'degraded';
                $topState = 'expired';
                $anyDegraded = true;
            } elseif ($states['missing'] > 0) {
                $status = 'degraded';
                $topState = 'missing';
                $anyDegraded = true;
            } elseif ($totalMb === 0 && !$meta['webhook_ready']) {
                $status = 'not_configured';
                $topState = 'not_configured';
            } elseif ($totalMb === 0) {
                $status = 'healthy';
                $topState = 'no_mailboxes';
            } elseif ($states['renewal_in_progress'] > 0) {
                $status = 'healthy';
                $topState = 'renewal_in_progress';
            } elseif ($states['expiring'] > 0) {
                $status = 'healthy';
                $topState = 'expiring';
            } else {
                $status = 'healthy';
                $topState = 'active';
            }

            $provOut = [
                'configured' => $meta['webhook_ready'],
                'status' => $status,
                'state' => $topState,
                'active_mailboxes' => $totalMb,
                'counts' => $states,
            ];
            if ($hasFailure) {
                $provOut['status'] = 'degraded';
            }
            if ($includeDetails) {
                $provOut['issues'] = $issues;
            }
            $providersOut[$prov] = $provOut;
        }

        return [
            'status' => $anyDegraded ? 'degraded' : ($anyReady ? 'healthy' : 'not_configured'),
            'configured' => $anyReady,
            'providers' => $providersOut,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed>|null $cdState
     * @return array<string, mixed>
     */
    private static function formatAdminOAuthIssue(
        string $provider,
        string $kind,
        array $row,
        ?array $cdState,
        int $nowTs
    ): array {
        $nextRetry = is_array($cdState) ? ($cdState['next_retry_at'] ?? null) : null;
        $retryAfter = 0;
        if (is_string($nextRetry)) {
            $ts = EmailOAuthRenewalPolicy::parseUtc($nextRetry);
            if ($ts !== null && $ts > $nowTs) {
                $retryAfter = $ts - $nowTs;
            }
        }
        $err = is_array($cdState) && !empty($cdState['last_error'])
            ? (string) $cdState['last_error']
            : (string) ($row['last_error'] ?? '');

        return [
            'provider' => $provider,
            'integration_ref' => 'int#' . (int) ($row['id'] ?? 0),
            'organization_id' => isset($row['organization_id']) ? (int) $row['organization_id'] : null,
            'kind' => $kind,
            'category' => is_array($cdState) ? (string) ($cdState['category'] ?? $kind) : $kind,
            'failure_count' => is_array($cdState) ? (int) ($cdState['failure_count'] ?? 0) : 0,
            'next_retry_at' => $nextRetry,
            'retry_after_seconds' => $retryAfter,
            'token_expires_at' => $row['token_expires_at'] ?? null,
            'error' => ChannelErrorSanitizer::sanitize($err, [], 240),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function probeQdrant(): array
    {
        $qdrantHost = Config::get('QDRANT_HOST', 'qdrant') ?: 'qdrant';
        $qdrantPort = Config::get('QDRANT_PORT', '6333') ?: '6333';
        $start = microtime(true);

        $ch = curl_init("http://{$qdrantHost}:{$qdrantPort}/readyz");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 2,
            CURLOPT_CONNECTTIMEOUT => 1,
        ]);
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $latency = (int) round((microtime(true) - $start) * 1000);

        if ($code >= 200 && $code < 300) {
            return [
                'status' => 'ok',
                'service' => 'Qdrant',
                'latency_ms' => $latency,
            ];
        }

        $colCh = curl_init("http://{$qdrantHost}:{$qdrantPort}/collections");
        curl_setopt_array($colCh, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 2,
            CURLOPT_CONNECTTIMEOUT => 1,
        ]);
        curl_exec($colCh);
        $colCode = (int) curl_getinfo($colCh, CURLINFO_HTTP_CODE);
        curl_close($colCh);

        return [
            'status' => ($colCode >= 200 && $colCode < 300) ? 'ok' : 'degraded',
            'service' => 'Qdrant',
            'latency_ms' => (int) round((microtime(true) - $start) * 1000),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function probeOllama(): array
    {
        $ollamaHost = Config::get('OLLAMA_HOST', 'ollama') ?: 'ollama';
        $ollamaPort = Config::get('OLLAMA_PORT', '11434') ?: '11434';
        $start = microtime(true);

        $ch = curl_init("http://{$ollamaHost}:{$ollamaPort}/api/tags");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_CONNECTTIMEOUT => 1,
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $latency = (int) round((microtime(true) - $start) * 1000);

        if ($code >= 200 && $code < 300) {
            $tagData = json_decode((string) $resp, true);
            $modelCount = isset($tagData['models']) && is_array($tagData['models']) ? count($tagData['models']) : 0;
            return [
                'status' => 'ok',
                'service' => 'Ollama',
                'models_available' => $modelCount,
                'latency_ms' => $latency,
            ];
        }

        return [
            'status' => 'degraded',
            'service' => 'Ollama',
            'latency_ms' => $latency,
        ];
    }
}
