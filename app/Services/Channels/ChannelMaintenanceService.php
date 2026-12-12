<?php

declare(strict_types=1);

namespace App\Services\Channels;

use App\Services\Channels\Adapters\GmailAdapter;
use App\Services\Channels\Adapters\MicrosoftEmailAdapter;
use PDO;
use Throwable;

/**
 * Leader-locked background maintenance coordinator for multi-channel OAuth tokens,
 * push watch/subscription renewals, expired sync locks, and missed-notification reconciliation.
 * Safe to invoke concurrently across multiple worker replicas or cron schedules.
 */
class ChannelMaintenanceService
{
    /**
     * Execute one bounded maintenance pass under a non-blocking MySQL advisory lock.
     *
     * @return array<string, int|bool>
     */
    public static function runDueTasks(PDO $pdo): array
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
            // 1. Recover crashed queue leases and expired mailbox sync locks
            $stats['stale_jobs_recovered'] = ChannelQueueService::recoverStuckJobs($pdo);
            $unlockStmt = $pdo->prepare(
                'UPDATE channel_email_mailboxes SET sync_lock_until = NULL, sync_lock_owner = NULL WHERE sync_lock_until IS NOT NULL AND sync_lock_until < UTC_TIMESTAMP()'
            );
            $unlockStmt->execute();
            $stats['stale_sync_locks_cleared'] = $unlockStmt->rowCount();

            // 2. Proactive Gmail & Microsoft 365 OAuth token refresh (within 15 min of expiry or past refresh_after_at)
            $tokStmt = $pdo->query(
                'SELECT ci.*, b.name AS bot_name, b.system_prompt, b.model, b.language, b.kb_only_mode, b.welcome_message
                 FROM channel_integrations ci
                 INNER JOIN bots b ON b.id = ci.bot_id AND b.organization_id = ci.organization_id
                 WHERE ci.channel_type IN ("email_gmail", "email_microsoft")
                   AND ci.status = "active"
                   AND ci.health_status != "token_expired"
                   AND (
                       (ci.refresh_after_at IS NOT NULL AND ci.refresh_after_at <= UTC_TIMESTAMP())
                       OR (ci.token_expires_at IS NOT NULL AND ci.token_expires_at <= DATE_ADD(UTC_TIMESTAMP(), INTERVAL 15 MINUTE))
                   )
                 LIMIT 30'
            );
            foreach ($tokStmt->fetchAll(PDO::FETCH_ASSOC) as $rawInt) {
                $chType = (string) ($rawInt['channel_type'] ?? 'email_gmail');
                $hydrated = ChannelIntegrationService::hydrateCredentials($rawInt, $chType);
                $res = $chType === 'email_microsoft'
                    ? MicrosoftEmailOAuthService::refreshAccessToken($pdo, $hydrated)
                    : GoogleEmailOAuthService::refreshAccessToken($pdo, $hydrated);
                if (!empty($res['ok'])) {
                    $stats['tokens_refreshed']++;
                } else {
                    $stats['tokens_failed']++;
                }
            }

            // 3. Proactive Gmail Pub/Sub watch renewal (renew when <= 36h remaining or missing)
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
                        $stats['watches_renewed']++;
                    } else {
                        $stats['watches_failed']++;
                    }
                }
            }

            // 3B. Proactive Microsoft Graph Mail subscription create/renewal (when <= 24h remaining or missing & HTTPS ready)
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
                        $stats['watches_renewed']++;
                    } else {
                        $stats['watches_failed']++;
                    }
                }
            }

            // 4. Periodic reconciliation for active Gmail & Microsoft 365 mailboxes idle > 30 minutes
            $recStmt = $pdo->query(
                'SELECT cem.*
                 FROM channel_email_mailboxes cem
                 INNER JOIN channel_integrations ci ON ci.id = cem.channel_integration_id
                 WHERE cem.provider IN ("gmail", "microsoft")
                   AND cem.status = "active"
                   AND ci.status = "active"
                   AND ci.health_status = "healthy"
                   AND (cem.last_sync_at IS NULL OR cem.last_sync_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 MINUTE))
                 LIMIT 30'
            );
            $bucket = gmdate('YmdHi', (int) (floor(time() / 900) * 900));
            foreach ($recStmt->fetchAll(PDO::FETCH_ASSOC) as $mb) {
                $orgId = (int) $mb['organization_id'];
                $intId = (int) $mb['channel_integration_id'];
                $prov = (string) $mb['provider'];
                $chType = (string) ($mb['channel_type'] ?: ($prov === 'microsoft' ? 'email_microsoft' : 'email_gmail'));
                $dedupKey = "email_reconcile:{$prov}:{$intId}:{$bucket}";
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
                    $stats['reconcile_jobs_enqueued']++;
                }
            }

            return $stats;
        } finally {
            try {
                $pdo->query("SELECT RELEASE_LOCK('monkitx_channel_maint_lock')");
            } catch (Throwable) {
            }
        }
    }
}
