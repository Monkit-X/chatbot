<?php

declare(strict_types=1);

namespace App\Services\Channels;

use App\Config\Config;
use App\Services\AdminLifecycleService;
use App\Services\Channels\Adapters\GmailAdapter;
use App\Services\Channels\Adapters\MicrosoftEmailAdapter;
use PDO;
use Throwable;

/**
 * Leader-locked background maintenance coordinator for recovery sweeps,
 * independent Gmail & Microsoft 365 maintenance, and hourly scheduled deletion cleanup.
 *
 * Uses ChannelSchedulerService for persistent UTC telemetry, accurate cadence &
 * missed-run coalescing, per-task advisory locks, failure isolation, and backoff.
 */
class ChannelMaintenanceService
{
    /** @var array<string, callable> */
    private static array $taskOverrides = [];

    /** @var array<int, int>|null */
    private static ?array $deletionOnlyQueueIds = null;

    /**
     * @internal Used by automated tests to inject deterministic failures or isolated task handlers.
     */
    public static function setTaskOverride(string $taskName, ?callable $override): void
    {
        if ($override === null) {
            unset(self::$taskOverrides[$taskName]);
        } else {
            self::$taskOverrides[$taskName] = $override;
        }
    }

    /**
     * @internal Used by automated tests to scope scheduled_deletion_purge strictly to fixture rows.
     *
     * @param array<int, int>|null $queueIds
     */
    public static function setDeletionQueueIdScope(?array $queueIds): void
    {
        self::$deletionOnlyQueueIds = $queueIds;
    }

    /**
     * @internal Clear all test hooks/overrides safely in test teardown.
     */
    public static function clearTestHooks(): void
    {
        self::$taskOverrides = [];
        self::$deletionOnlyQueueIds = null;
    }

    /**
     * Execute due maintenance tasks under the non-blocking top-level advisory lock
     * (`monkitx_channel_maint_lock`) with per-task isolation, locking, and telemetry.
     *
     * @param bool $scheduledOnly When true (daemon loop), strictly enforces UTC next_run_at for all tasks.
     *                            When false (explicit `--once` or direct test calls), runs healthy 60s email/recovery tasks immediately.
     * @param int|null $nowTs Optional UTC Unix timestamp override for deterministic scheduling tests.
     * @return array<string, mixed>
     */
    public static function runDueTasks(PDO $pdo, bool $scheduledOnly = false, ?int $nowTs = null): array
    {
        $stats = [
            'lock_acquired' => false,
            'stale_jobs_recovered' => 0,
            'stale_sync_locks_cleared' => 0,
            'tokens_refreshed' => 0,
            'tokens_failed' => 0,
            'watches_renewed' => 0,
            'watches_failed' => 0,
            'reconcile_jobs_enqueued' => 0,
            'gmail_tokens_refreshed' => 0,
            'gmail_tokens_failed' => 0,
            'gmail_watches_renewed' => 0,
            'gmail_watches_failed' => 0,
            'gmail_reconcile_enqueued' => 0,
            'microsoft_tokens_refreshed' => 0,
            'microsoft_tokens_failed' => 0,
            'microsoft_subscriptions_renewed' => 0,
            'microsoft_subscriptions_failed' => 0,
            'microsoft_reconcile_enqueued' => 0,
            'scheduled_deletions_purged' => 0,
            'scheduled_deletions_failed' => 0,
            'tasks' => [],
        ];

        try {
            $gotLock = (bool) $pdo->query("SELECT GET_LOCK('monkitx_channel_maint_lock', 0)")->fetchColumn();
        } catch (Throwable) {
            $gotLock = false;
        }
        if (!$gotLock) {
            return $stats;
        }
        $stats['lock_acquired'] = true;

        try {
            // 1. Recovery sweep (stuck queue leases & expired mailbox sync locks)
            $recOutcome = ChannelSchedulerService::runTask(
                $pdo,
                'recovery_sweep',
                function () use ($pdo): array {
                    if (isset(self::$taskOverrides['recovery_sweep'])) {
                        return (array) (self::$taskOverrides['recovery_sweep'])($pdo);
                    }
                    return self::executeRecoverySweep($pdo);
                },
                $scheduledOnly,
                $nowTs
            );
            $stats['tasks']['recovery_sweep'] = self::summarizeTaskOutcome($recOutcome);
            if (!empty($recOutcome['result'])) {
                $r = $recOutcome['result'];
                $stats['stale_jobs_recovered'] += (int) ($r['stale_jobs_recovered'] ?? 0);
                $stats['stale_sync_locks_cleared'] += (int) ($r['stale_sync_locks_cleared'] ?? 0);
            }

            // 2. Gmail maintenance (independent cadence, telemetry & failure isolation from Microsoft)
            $gmOutcome = ChannelSchedulerService::runTask(
                $pdo,
                'gmail_maintenance',
                function () use ($pdo, $nowTs): array {
                    if (isset(self::$taskOverrides['gmail_maintenance'])) {
                        return (array) (self::$taskOverrides['gmail_maintenance'])($pdo);
                    }
                    return self::executeGmailMaintenance($pdo, $nowTs);
                },
                $scheduledOnly,
                $nowTs
            );
            $stats['tasks']['gmail_maintenance'] = self::summarizeTaskOutcome($gmOutcome);
            if (!empty($gmOutcome['result'])) {
                $r = $gmOutcome['result'];
                $stats['gmail_tokens_refreshed'] += (int) ($r['tokens_refreshed'] ?? 0);
                $stats['gmail_tokens_failed'] += (int) ($r['tokens_failed'] ?? 0);
                $stats['gmail_watches_renewed'] += (int) ($r['watches_renewed'] ?? 0);
                $stats['gmail_watches_failed'] += (int) ($r['watches_failed'] ?? 0);
                $stats['gmail_reconcile_enqueued'] += (int) ($r['reconcile_jobs_enqueued'] ?? 0);
                $stats['tokens_refreshed'] += (int) ($r['tokens_refreshed'] ?? 0);
                $stats['tokens_failed'] += (int) ($r['tokens_failed'] ?? 0);
                $stats['watches_renewed'] += (int) ($r['watches_renewed'] ?? 0);
                $stats['watches_failed'] += (int) ($r['watches_failed'] ?? 0);
                $stats['reconcile_jobs_enqueued'] += (int) ($r['reconcile_jobs_enqueued'] ?? 0);
            }

            // 3. Microsoft 365 maintenance (independent cadence, telemetry & failure isolation from Gmail)
            $msOutcome = ChannelSchedulerService::runTask(
                $pdo,
                'microsoft_maintenance',
                function () use ($pdo, $nowTs): array {
                    if (isset(self::$taskOverrides['microsoft_maintenance'])) {
                        return (array) (self::$taskOverrides['microsoft_maintenance'])($pdo);
                    }
                    return self::executeMicrosoftMaintenance($pdo, $nowTs);
                },
                $scheduledOnly,
                $nowTs
            );
            $stats['tasks']['microsoft_maintenance'] = self::summarizeTaskOutcome($msOutcome);
            if (!empty($msOutcome['result'])) {
                $r = $msOutcome['result'];
                $stats['microsoft_tokens_refreshed'] += (int) ($r['tokens_refreshed'] ?? 0);
                $stats['microsoft_tokens_failed'] += (int) ($r['tokens_failed'] ?? 0);
                $stats['microsoft_subscriptions_renewed'] += (int) ($r['subscriptions_renewed'] ?? 0);
                $stats['microsoft_subscriptions_failed'] += (int) ($r['subscriptions_failed'] ?? 0);
                $stats['microsoft_reconcile_enqueued'] += (int) ($r['reconcile_jobs_enqueued'] ?? 0);
                $stats['tokens_refreshed'] += (int) ($r['tokens_refreshed'] ?? 0);
                $stats['tokens_failed'] += (int) ($r['tokens_failed'] ?? 0);
                $stats['watches_renewed'] += (int) ($r['subscriptions_renewed'] ?? 0);
                $stats['watches_failed'] += (int) ($r['subscriptions_failed'] ?? 0);
                $stats['reconcile_jobs_enqueued'] += (int) ($r['reconcile_jobs_enqueued'] ?? 0);
            }

            // 4. Hourly scheduled deletion cleanup (isolated, non-overlapping, safety-gated in non-prod)
            $delOutcome = ChannelSchedulerService::runTask(
                $pdo,
                'scheduled_deletion_purge',
                function () use ($pdo): array {
                    if (isset(self::$taskOverrides['scheduled_deletion_purge'])) {
                        return (array) (self::$taskOverrides['scheduled_deletion_purge'])($pdo);
                    }
                    return self::executeScheduledDeletionPurge($pdo, self::$deletionOnlyQueueIds);
                },
                $scheduledOnly,
                $nowTs
            );
            $stats['tasks']['scheduled_deletion_purge'] = self::summarizeTaskOutcome($delOutcome);
            if (!empty($delOutcome['result'])) {
                $r = $delOutcome['result'];
                $stats['scheduled_deletions_purged'] += (int) ($r['purged_count'] ?? 0);
                $stats['scheduled_deletions_failed'] += (int) ($r['error_count'] ?? 0);
            }

            return $stats;
        } finally {
            try {
                $pdo->query("SELECT RELEASE_LOCK('monkitx_channel_maint_lock')");
            } catch (Throwable) {
            }
        }
    }

    /**
     * @return array{stale_jobs_recovered: int, stale_sync_locks_cleared: int}
     */
    private static function executeRecoverySweep(PDO $pdo): array
    {
        $staleJobs = ChannelQueueService::recoverStuckJobs($pdo);
        $unlockStmt = $pdo->prepare(
            'UPDATE channel_email_mailboxes SET sync_lock_until = NULL, sync_lock_owner = NULL WHERE sync_lock_until IS NOT NULL AND sync_lock_until < UTC_TIMESTAMP()'
        );
        $unlockStmt->execute();

        return [
            'stale_jobs_recovered' => $staleJobs,
            'stale_sync_locks_cleared' => $unlockStmt->rowCount(),
        ];
    }

    /**
     * @return array{tokens_refreshed: int, tokens_failed: int, watches_renewed: int, watches_failed: int, reconcile_jobs_enqueued: int}
     */
    private static function executeGmailMaintenance(PDO $pdo, ?int $nowTs = null): array
    {
        $res = [
            'tokens_refreshed' => 0,
            'tokens_failed' => 0,
            'watches_renewed' => 0,
            'watches_failed' => 0,
            'reconcile_jobs_enqueued' => 0,
        ];

        $refreshBuffer = EmailOAuthRenewalPolicy::getRefreshBufferSeconds($pdo);
        $tokStmt = $pdo->prepare(
            'SELECT ci.*, b.name AS bot_name, b.system_prompt, b.model, b.language, b.kb_only_mode, b.welcome_message
             FROM channel_integrations ci
             INNER JOIN bots b ON b.id = ci.bot_id AND b.organization_id = ci.organization_id
             WHERE ci.channel_type = "email_gmail"
               AND ci.status = "active"
               AND ci.health_status != "token_expired"
               AND (
                   (ci.refresh_after_at IS NOT NULL AND ci.refresh_after_at <= UTC_TIMESTAMP())
                   OR (ci.token_expires_at IS NOT NULL AND ci.token_expires_at <= DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? SECOND))
               )
             LIMIT 30'
        );
        $tokStmt->execute([$refreshBuffer]);
        foreach ($tokStmt->fetchAll(PDO::FETCH_ASSOC) as $rawInt) {
            $hydrated = ChannelIntegrationService::hydrateCredentials($rawInt, 'email_gmail');
            $refRes = GoogleEmailOAuthService::refreshAccessToken($pdo, $hydrated);
            if (!empty($refRes['ok'])) {
                $res['tokens_refreshed']++;
            } elseif (empty($refRes['cooldown_active']) && empty($refRes['lock_timeout'])) {
                $res['tokens_failed']++;
            }
        }

        if (GoogleEmailOAuthService::getPubSubTopic() !== '') {
            $watchStmt = $pdo->query(
                'SELECT cem.*
                 FROM channel_email_mailboxes cem
                 INNER JOIN channel_integrations ci ON ci.id = cem.channel_integration_id
                 WHERE cem.provider = "gmail"
                   AND cem.status = "active"
                   AND ci.status = "active"
                   AND ci.health_status != "token_expired"
                   AND (cem.watch_expires_at IS NULL OR cem.watch_expires_at <= DATE_ADD(UTC_TIMESTAMP(), INTERVAL 36 HOUR))
                 LIMIT 20'
            );
            $gmailAdapter = new GmailAdapter();
            foreach ($watchStmt->fetchAll(PDO::FETCH_ASSOC) as $mb) {
                $intRow = ChannelIntegrationService::findForOrganization(
                    $pdo,
                    (int) $mb['organization_id'],
                    'email_gmail',
                    null,
                    (int) $mb['channel_integration_id']
                );
                if (!$intRow) {
                    continue;
                }
                $wRes = $gmailAdapter->renewPushSubscription($pdo, $intRow, $mb);
                if (!empty($wRes['success'])) {
                    $res['watches_renewed']++;
                } elseif (empty($wRes['cooldown_active']) && empty($wRes['lock_busy'])) {
                    $res['watches_failed']++;
                }
            }
        }

        $res['reconcile_jobs_enqueued'] = self::enqueueIdleReconcile($pdo, 'gmail', 'email_gmail', $nowTs);
        return $res;
    }

    /**
     * @return array{tokens_refreshed: int, tokens_failed: int, subscriptions_renewed: int, subscriptions_failed: int, reconcile_jobs_enqueued: int}
     */
    private static function executeMicrosoftMaintenance(PDO $pdo, ?int $nowTs = null): array
    {
        $res = [
            'tokens_refreshed' => 0,
            'tokens_failed' => 0,
            'subscriptions_renewed' => 0,
            'subscriptions_failed' => 0,
            'reconcile_jobs_enqueued' => 0,
        ];

        $refreshBuffer = EmailOAuthRenewalPolicy::getRefreshBufferSeconds($pdo);
        $tokStmt = $pdo->prepare(
            'SELECT ci.*, b.name AS bot_name, b.system_prompt, b.model, b.language, b.kb_only_mode, b.welcome_message
             FROM channel_integrations ci
             INNER JOIN bots b ON b.id = ci.bot_id AND b.organization_id = ci.organization_id
             WHERE ci.channel_type = "email_microsoft"
               AND ci.status = "active"
               AND ci.health_status != "token_expired"
               AND (
                   (ci.refresh_after_at IS NOT NULL AND ci.refresh_after_at <= UTC_TIMESTAMP())
                   OR (ci.token_expires_at IS NOT NULL AND ci.token_expires_at <= DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? SECOND))
               )
             LIMIT 30'
        );
        $tokStmt->execute([$refreshBuffer]);
        foreach ($tokStmt->fetchAll(PDO::FETCH_ASSOC) as $rawInt) {
            $hydrated = ChannelIntegrationService::hydrateCredentials($rawInt, 'email_microsoft');
            $refRes = MicrosoftEmailOAuthService::refreshAccessToken($pdo, $hydrated);
            if (!empty($refRes['ok'])) {
                $res['tokens_refreshed']++;
            } elseif (empty($refRes['cooldown_active']) && empty($refRes['lock_timeout'])) {
                $res['tokens_failed']++;
            }
        }

        $msWebhookUrl = MicrosoftEmailOAuthService::resolveWebhookUrl();
        if (str_starts_with(strtolower($msWebhookUrl), 'https://') || MicrosoftEmailOAuthService::isMockTransportActive()) {
            $subStmt = $pdo->query(
                'SELECT cem.*
                 FROM channel_email_mailboxes cem
                 INNER JOIN channel_integrations ci ON ci.id = cem.channel_integration_id
                 WHERE cem.provider = "microsoft"
                   AND cem.status = "active"
                   AND ci.status = "active"
                   AND ci.health_status != "token_expired"
                   AND (
                       cem.subscription_id IS NULL
                       OR cem.subscription_expires_at IS NULL
                       OR cem.subscription_expires_at <= DATE_ADD(UTC_TIMESTAMP(), INTERVAL 24 HOUR)
                   )
                 LIMIT 20'
            );
            $msAdapter = new MicrosoftEmailAdapter();
            foreach ($subStmt->fetchAll(PDO::FETCH_ASSOC) as $mb) {
                $intRow = ChannelIntegrationService::findForOrganization(
                    $pdo,
                    (int) $mb['organization_id'],
                    'email_microsoft',
                    null,
                    (int) $mb['channel_integration_id']
                );
                if (!$intRow) {
                    continue;
                }
                $sRes = $msAdapter->renewPushSubscription($pdo, $intRow, $mb);
                if (!empty($sRes['success'])) {
                    $res['subscriptions_renewed']++;
                } elseif (empty($sRes['cooldown_active']) && empty($sRes['lock_busy'])) {
                    $res['subscriptions_failed']++;
                }
            }
        }

        $res['reconcile_jobs_enqueued'] = self::enqueueIdleReconcile($pdo, 'microsoft', 'email_microsoft', $nowTs);
        return $res;
    }

    private static function enqueueIdleReconcile(PDO $pdo, string $provider, string $expectedChannelType, ?int $nowTs = null): int
    {
        $stmt = $pdo->prepare(
            'SELECT cem.*
             FROM channel_email_mailboxes cem
             INNER JOIN channel_integrations ci ON ci.id = cem.channel_integration_id
             WHERE cem.provider = ?
               AND cem.status = "active"
               AND ci.status = "active"
               AND ci.health_status = "healthy"
               AND (cem.last_sync_at IS NULL OR cem.last_sync_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 MINUTE))
             LIMIT 30'
        );
        $stmt->execute([$provider]);

        $now = $nowTs ?? time();
        $bucket = gmdate('YmdHi', (int) (floor($now / 900) * 900));
        $enqueued = 0;

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $mb) {
            $orgId = (int) $mb['organization_id'];
            $intId = (int) $mb['channel_integration_id'];
            $chType = (string) ($mb['channel_type'] ?: $expectedChannelType);
            $dedupKey = "email_reconcile:{$provider}:{$intId}:{$bucket}";
            $enq = ChannelQueueService::enqueue(
                $pdo,
                $chType,
                'email_reconcile',
                [
                    'channel_type' => $chType,
                    'organization_id' => $orgId,
                    'bot_id' => (int) $mb['bot_id'],
                    'channel_integration_id' => $intId,
                    'notification' => ['reason' => 'scheduled_reconcile'],
                ],
                $dedupKey,
                $orgId,
                $intId,
                null,
                3
            );
            if (!empty($enq['enqueued'])) {
                $enqueued++;
            }
        }

        return $enqueued;
    }

    /**
     * Execute hourly scheduled deletion purge cleanly under per-task lock,
     * preserving existing retention eligibility and protecting non-production databases
     * from un-approved bulk purges unless explicitly enabled or scoped for testing.
     *
     * @param array<int, int>|null $onlyQueueIds
     * @return array<string, mixed>
     */
    private static function executeScheduledDeletionPurge(PDO $pdo, ?array $onlyQueueIds = null): array
    {
        $qdrantPath = __DIR__ . '/../QdrantService.php';
        if (is_file($qdrantPath) && !class_exists('\QdrantService', false)) {
            require_once $qdrantPath;
        }

        $env = strtolower(trim((string) Config::get('APP_ENV', 'local')));
        $autoPurgeEnabled = Config::getBool('SCHEDULED_DELETION_AUTOPURGE', false);
        $isProduction = ($env === 'production');

        if ($onlyQueueIds === null && !$isProduction && !$autoPurgeEnabled) {
            $dueCount = (int) ($pdo->query(
                'SELECT COUNT(*) FROM scheduled_deletion_queue WHERE status = "queued" AND purge_after <= UTC_TIMESTAMP()'
            )->fetchColumn() ?: 0);

            return [
                'purged_count' => 0,
                'error_count' => 0,
                'due_count' => $dueCount,
                'safety_skipped' => true,
                '_scheduler_status' => 'skipped_safety_guard',
                '_scheduler_error' => "Auto-purge skipped in APP_ENV={$env} without SCHEDULED_DELETION_AUTOPURGE=true ({$dueCount} due item(s) preserved).",
            ];
        }

        $results = AdminLifecycleService::purgeDueDeletions($pdo, 50, null, $onlyQueueIds);
        $purged = 0;
        $errors = 0;
        $firstErr = null;
        foreach ($results as $r) {
            if (($r['status'] ?? '') === 'purged') {
                $purged++;
            } else {
                $errors++;
                if ($firstErr === null && !empty($r['error'])) {
                    $firstErr = ChannelErrorSanitizer::sanitize((string) $r['error'], [], 300);
                }
            }
        }

        if ($purged > 0 || $errors > 0) {
            error_log("[ChannelScheduler] scheduled_deletion_purge completed: purged={$purged}, errors={$errors}");
        }

        if ($errors > 0 && $purged === 0) {
            throw new \RuntimeException('Scheduled deletion purge failed for ' . $errors . ' item(s): ' . ($firstErr ?? 'unknown error'));
        }

        return [
            'purged_count' => $purged,
            'error_count' => $errors,
            'safety_skipped' => false,
            '_scheduler_status' => $errors > 0 ? 'partial_error' : 'ok',
            '_scheduler_error' => $firstErr,
        ];
    }

    /**
     * @param array<string, mixed> $outcome
     * @return array<string, mixed>
     */
    private static function summarizeTaskOutcome(array $outcome): array
    {
        $state = is_array($outcome['state'] ?? null) ? $outcome['state'] : [];
        return [
            'executed' => !empty($outcome['executed']),
            'skipped_reason' => $outcome['skipped_reason'] ?? null,
            'last_status' => $state['last_status'] ?? null,
            'consecutive_failures' => (int) ($state['consecutive_failures'] ?? 0),
            'next_run_at' => $state['next_run_at'] ?? null,
        ];
    }
}
