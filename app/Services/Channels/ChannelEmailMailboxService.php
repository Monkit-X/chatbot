<?php

declare(strict_types=1);

namespace App\Services\Channels;

use PDO;
use RuntimeException;

/**
 * Persistence, cross-tenant uniqueness, sync locking, cursor tracking, and email message logging
 * for `channel_email_mailboxes` and `channel_email_messages`.
 */
class ChannelEmailMailboxService
{
    /**
     * Upsert mailbox metadata bound strictly to an organization + integration + verified provider UID.
     *
     * @param array<string, mixed> $data
     */
    public static function upsertMailbox(
        PDO $pdo,
        int $organizationId,
        int $channelIntegrationId,
        int $botId,
        string $channelType,
        string $provider,
        string $mailboxEmail,
        string $providerUserId,
        array $data = []
    ): int {
        $cleanEmail = strtolower(trim($mailboxEmail));
        $cleanUid = trim($providerUserId);
        if ($organizationId <= 0 || $channelIntegrationId <= 0 || $botId <= 0 || $cleanEmail === '' || $cleanUid === '') {
            throw new RuntimeException('Invalid email mailbox binding parameters.');
        }

        // Reject cross-tenant mailbox ownership conflict explicitly
        $conflict = $pdo->prepare(
            'SELECT organization_id, channel_integration_id
             FROM channel_email_mailboxes
             WHERE provider = ?
               AND provider_user_id = ?
               AND organization_id != ?
               AND status = "active"
             LIMIT 1'
        );
        $conflict->execute([$provider, $cleanUid, $organizationId]);
        if ($conflict->fetch(PDO::FETCH_ASSOC)) {
            throw new RuntimeException('This email mailbox is already connected to another workspace.');
        }

        $tenantId = isset($data['tenant_id']) && trim((string) $data['tenant_id']) !== '' ? trim((string) $data['tenant_id']) : null;
        $historyId = isset($data['history_id']) && trim((string) $data['history_id']) !== '' ? trim((string) $data['history_id']) : null;
        $deltaLink = isset($data['delta_link']) && trim((string) $data['delta_link']) !== '' ? trim((string) $data['delta_link']) : null;
        $watchExpiresAt = $data['watch_expires_at'] ?? null;
        $subId = isset($data['subscription_id']) && trim((string) $data['subscription_id']) !== '' ? trim((string) $data['subscription_id']) : null;
        $subExpiresAt = $data['subscription_expires_at'] ?? null;
        $clientStateHash = $data['client_state_hash'] ?? null;
        $initialCompleted = isset($data['initial_sync_completed']) ? ((int) !empty($data['initial_sync_completed'])) : 0;

        $existingIdStmt = $pdo->prepare('SELECT id FROM channel_email_mailboxes WHERE channel_integration_id = ? LIMIT 1');
        $existingIdStmt->execute([$channelIntegrationId]);
        $existingId = (int) $existingIdStmt->fetchColumn();

        if ($existingId > 0) {
            $pdo->prepare(
                'UPDATE channel_email_mailboxes
                 SET bot_id = ?,
                     mailbox_email = ?,
                     provider_user_id = ?,
                     tenant_id = COALESCE(?, tenant_id),
                     history_id = COALESCE(?, history_id),
                     delta_link = COALESCE(?, delta_link),
                     watch_expires_at = COALESCE(?, watch_expires_at),
                     subscription_id = COALESCE(?, subscription_id),
                     subscription_expires_at = COALESCE(?, subscription_expires_at),
                     client_state_hash = COALESCE(?, client_state_hash),
                     status = "active",
                     last_sync_error = NULL,
                     updated_at = UTC_TIMESTAMP()
                 WHERE id = ? AND organization_id = ?'
            )->execute([
                $botId,
                $cleanEmail,
                $cleanUid,
                $tenantId,
                $historyId,
                $deltaLink,
                $watchExpiresAt,
                $subId,
                $subExpiresAt,
                $clientStateHash,
                $existingId,
                $organizationId,
            ]);
            EmailOAuthRenewalPolicy::clearStatesForIntegration($pdo, $provider, $channelIntegrationId, $existingId);
            return $existingId;
        }

        // Remove any disconnected/stale row with the same provider+uid inside the SAME organization before insert
        $pdo->prepare(
            'DELETE FROM channel_email_mailboxes WHERE provider = ? AND provider_user_id = ? AND organization_id = ?'
        )->execute([$provider, $cleanUid, $organizationId]);

        $ins = $pdo->prepare(
            'INSERT INTO channel_email_mailboxes
                (organization_id, channel_integration_id, bot_id, channel_type, provider,
                 mailbox_email, provider_user_id, tenant_id, history_id, delta_link,
                 watch_expires_at, subscription_id, subscription_expires_at, client_state_hash,
                 initial_sync_completed, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "active")'
        );
        $ins->execute([
            $organizationId,
            $channelIntegrationId,
            $botId,
            $channelType,
            $provider,
            $cleanEmail,
            $cleanUid,
            $tenantId,
            $historyId,
            $deltaLink,
            $watchExpiresAt,
            $subId,
            $subExpiresAt,
            $clientStateHash,
            $initialCompleted,
        ]);

        $newId = (int) $pdo->lastInsertId();
        EmailOAuthRenewalPolicy::clearStatesForIntegration($pdo, $provider, $channelIntegrationId, $newId);
        return $newId;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function findByIntegration(PDO $pdo, int $organizationId, int $integrationId): ?array
    {
        $stmt = $pdo->prepare(
            'SELECT * FROM channel_email_mailboxes WHERE channel_integration_id = ? AND organization_id = ? LIMIT 1'
        );
        $stmt->execute([$integrationId, $organizationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Resolve active integration + mailbox strictly by verified email address / provider user ID.
     *
     * @return array{integration: array<string, mixed>, mailbox: array<string, mixed>}|null
     */
    public static function findActiveByMailboxEmail(PDO $pdo, string $channelType, string $email): ?array
    {
        $cleanEmail = strtolower(trim($email));
        if ($cleanEmail === '') {
            return null;
        }

        $stmt = $pdo->prepare(
            'SELECT cem.*
             FROM channel_email_mailboxes cem
             INNER JOIN channel_integrations ci ON ci.id = cem.channel_integration_id
             WHERE cem.channel_type = ?
               AND cem.mailbox_email = ?
               AND cem.status = "active"
               AND ci.status = "active"
             ORDER BY cem.id ASC
             LIMIT 1'
        );
        $stmt->execute([$channelType, $cleanEmail]);
        $mailbox = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$mailbox) {
            return null;
        }

        $integration = ChannelIntegrationService::findForOrganization(
            $pdo,
            (int) $mailbox['organization_id'],
            $channelType,
            null,
            (int) $mailbox['channel_integration_id']
        );
        if (!$integration) {
            return null;
        }

        return ['integration' => $integration, 'mailbox' => $mailbox];
    }

    public static function acquireSyncLock(PDO $pdo, int $mailboxId, string $owner, int $ttlSeconds = 120): bool
    {
        $until = gmdate('Y-m-d H:i:s', time() + max(15, $ttlSeconds));
        $stmt = $pdo->prepare(
            'UPDATE channel_email_mailboxes
             SET sync_lock_until = ?, sync_lock_owner = ?
             WHERE id = ?
               AND (sync_lock_until IS NULL OR sync_lock_until < UTC_TIMESTAMP())'
        );
        $stmt->execute([$until, mb_substr($owner, 0, 64), $mailboxId]);
        return $stmt->rowCount() === 1;
    }

    public static function releaseSyncLock(PDO $pdo, int $mailboxId, ?string $owner = null): void
    {
        if ($owner !== null) {
            $pdo->prepare(
                'UPDATE channel_email_mailboxes SET sync_lock_until = NULL, sync_lock_owner = NULL WHERE id = ? AND sync_lock_owner = ?'
            )->execute([$mailboxId, mb_substr($owner, 0, 64)]);
            return;
        }
        $pdo->prepare(
            'UPDATE channel_email_mailboxes SET sync_lock_until = NULL, sync_lock_owner = NULL WHERE id = ?'
        )->execute([$mailboxId]);
    }

    public static function updateCursorAndSyncState(
        PDO $pdo,
        int $mailboxId,
        ?string $historyId = null,
        ?string $deltaLink = null,
        ?bool $initialSyncCompleted = null,
        ?string $error = null
    ): void {
        $pdo->prepare(
            'UPDATE channel_email_mailboxes
             SET history_id = COALESCE(?, history_id),
                 delta_link = COALESCE(?, delta_link),
                 initial_sync_completed = CASE WHEN ? IS NOT NULL THEN ? ELSE initial_sync_completed END,
                 last_sync_at = UTC_TIMESTAMP(),
                 last_sync_error = ?
             WHERE id = ?'
        )->execute([
            $historyId,
            $deltaLink,
            $initialSyncCompleted === null ? null : 1,
            $initialSyncCompleted ? 1 : 0,
            $error !== null ? ChannelErrorSanitizer::sanitize($error, [], 1000) : null,
            $mailboxId,
        ]);
    }

    public static function updateWatchExpiry(PDO $pdo, int $mailboxId, ?string $watchExpiresAtUtc, ?string $historyId = null, ?string $error = null): void
    {
        $pdo->prepare(
            'UPDATE channel_email_mailboxes
             SET watch_expires_at = COALESCE(?, watch_expires_at),
                 history_id = COALESCE(?, history_id),
                 last_sync_error = ?
             WHERE id = ?'
        )->execute([
            $watchExpiresAtUtc,
            $historyId,
            $error !== null ? ChannelErrorSanitizer::sanitize($error, [], 1000) : null,
            $mailboxId,
        ]);
    }

    /**
     * Resolve active integration + mailbox strictly by Microsoft Graph subscription_id.
     *
     * @return array{integration: array<string, mixed>, mailbox: array<string, mixed>}|null
     */
    public static function findActiveBySubscriptionId(PDO $pdo, string $channelType, string $subscriptionId): ?array
    {
        $cleanSub = trim($subscriptionId);
        if ($cleanSub === '') {
            return null;
        }

        $stmt = $pdo->prepare(
            'SELECT cem.*
             FROM channel_email_mailboxes cem
             INNER JOIN channel_integrations ci ON ci.id = cem.channel_integration_id
             WHERE cem.channel_type = ?
               AND cem.subscription_id = ?
               AND cem.status = "active"
               AND ci.status = "active"
             ORDER BY cem.id ASC
             LIMIT 1'
        );
        $stmt->execute([$channelType, $cleanSub]);
        $mailbox = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$mailbox) {
            return null;
        }

        $integration = ChannelIntegrationService::findForOrganization(
            $pdo,
            (int) $mailbox['organization_id'],
            $channelType,
            null,
            (int) $mailbox['channel_integration_id']
        );
        if (!$integration) {
            return null;
        }

        return ['integration' => $integration, 'mailbox' => $mailbox];
    }

    public static function updateSubscriptionState(
        PDO $pdo,
        int $mailboxId,
        ?string $subscriptionId,
        ?string $subscriptionExpiresAtUtc,
        ?string $clientStateHash = null,
        ?string $error = null
    ): void {
        $pdo->prepare(
            'UPDATE channel_email_mailboxes
             SET subscription_id = CASE WHEN ? IS NOT NULL THEN ? ELSE subscription_id END,
                 subscription_expires_at = COALESCE(?, subscription_expires_at),
                 client_state_hash = COALESCE(?, client_state_hash),
                 last_sync_error = ?
             WHERE id = ?'
        )->execute([
            $subscriptionId,
            $subscriptionId,
            $subscriptionExpiresAtUtc,
            $clientStateHash,
            $error !== null ? ChannelErrorSanitizer::sanitize($error, [], 1000) : null,
            $mailboxId,
        ]);
    }

    public static function hasProviderMessage(PDO $pdo, int $integrationId, string $providerMessageId): bool
    {
        $stmt = $pdo->prepare(
            'SELECT 1 FROM channel_email_messages WHERE channel_integration_id = ? AND provider_message_id = ? LIMIT 1'
        );
        $stmt->execute([$integrationId, $providerMessageId]);
        return (bool) $stmt->fetchColumn();
    }

    public static function recordEmailMessage(
        PDO $pdo,
        int $organizationId,
        int $integrationId,
        ?int $conversationId,
        ?int $messageId,
        NormalizedEmailMessage $email,
        string $deliveryStatus = 'processed',
        ?string $suppressedReason = null
    ): bool {
        $stmt = $pdo->prepare(
            'INSERT IGNORE INTO channel_email_messages
                (organization_id, channel_integration_id, conversation_id, message_id, direction,
                 provider_message_id, provider_thread_id, internet_message_id, in_reply_to, references_json,
                 from_email, to_emails_json, cc_emails_json, subject, sanitized_html,
                 attachments_meta_json, delivery_status, auto_reply_suppressed_reason)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $organizationId,
            $integrationId,
            $conversationId,
            $messageId,
            $email->direction,
            mb_substr($email->providerMessageId, 0, 255),
            $email->providerThreadId !== '' ? mb_substr($email->providerThreadId, 0, 255) : null,
            $email->internetMessageId !== null ? mb_substr($email->internetMessageId, 0, 255) : null,
            $email->inReplyTo !== null ? mb_substr($email->inReplyTo, 0, 255) : null,
            !empty($email->references) ? json_encode(array_values($email->references), JSON_UNESCAPED_SLASHES) : null,
            mb_substr(strtolower(trim($email->fromEmail)), 0, 255),
            !empty($email->toEmails) ? json_encode(array_values($email->toEmails), JSON_UNESCAPED_SLASHES) : null,
            !empty($email->ccEmails) ? json_encode(array_values($email->ccEmails), JSON_UNESCAPED_SLASHES) : null,
            $email->subject !== '' ? mb_substr($email->subject, 0, 500) : null,
            $email->sanitizedHtml !== '' ? $email->sanitizedHtml : null,
            !empty($email->attachments) ? json_encode(array_values($email->attachments), JSON_UNESCAPED_SLASHES) : null,
            mb_substr($deliveryStatus, 0, 32),
            $suppressedReason !== null ? mb_substr($suppressedReason, 0, 128) : null,
        ]);

        return $stmt->rowCount() > 0;
    }
}
