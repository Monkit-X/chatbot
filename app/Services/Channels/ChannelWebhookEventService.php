<?php

declare(strict_types=1);

namespace App\Services\Channels;

use PDO;

/**
 * Tenant-scoped webhook event idempotency & audit ledger (`channel_webhook_events`).
 * Prevents duplicate message/conversation creation across provider retries.
 */
class ChannelWebhookEventService
{
    /**
     * Record an inbound provider event or detect an existing duplicate.
     *
     * @return array{duplicate: bool, event_row_id: int, status: string}
     */
    public static function recordOrIgnore(
        PDO $pdo,
        int $organizationId,
        ?int $channelIntegrationId,
        string $channelType,
        string $providerEventId,
        string $eventType,
        string $rawBody
    ): array {
        $orgScope = max(0, $organizationId);
        $cleanChannel = strtolower(trim($channelType));
        $cleanEventId = trim($providerEventId);
        $cleanEventType = trim($eventType) ?: 'message';
        $payloadHash = hash('sha256', $rawBody);

        if ($cleanEventId === '') {
            // Deterministic content hash fallback when a provider payload omits an explicit event ID
            $cleanEventId = 'hash_' . $payloadHash;
        }

        $insert = $pdo->prepare(
            'INSERT IGNORE INTO channel_webhook_events
                (organization_id, channel_integration_id, channel_type, provider_event_id, event_type, payload_hash, status)
             VALUES (?, ?, ?, ?, ?, ?, "received")'
        );
        $insert->execute([
            $orgScope,
            $channelIntegrationId && $channelIntegrationId > 0 ? $channelIntegrationId : null,
            $cleanChannel,
            $cleanEventId,
            mb_substr($cleanEventType, 0, 100),
            $payloadHash,
        ]);

        if ($insert->rowCount() > 0) {
            return [
                'duplicate' => false,
                'event_row_id' => (int) $pdo->lastInsertId(),
                'status' => 'received',
            ];
        }

        $existing = $pdo->prepare(
            'SELECT id, status
             FROM channel_webhook_events
             WHERE organization_id = ? AND channel_type = ? AND provider_event_id = ?
             LIMIT 1'
        );
        $existing->execute([$orgScope, $cleanChannel, $cleanEventId]);
        $row = $existing->fetch(PDO::FETCH_ASSOC);

        return [
            'duplicate' => true,
            'event_row_id' => $row ? (int) $row['id'] : 0,
            'status' => $row ? (string) $row['status'] : 'processed',
        ];
    }

    public static function markQueued(PDO $pdo, int $eventRowId, ?int $organizationId = null, ?int $integrationId = null): void
    {
        if ($eventRowId <= 0) {
            return;
        }
        $pdo->prepare(
            'UPDATE channel_webhook_events
             SET status = "queued",
                 organization_id = CASE WHEN ? > 0 THEN ? ELSE organization_id END,
                 channel_integration_id = COALESCE(channel_integration_id, ?)
             WHERE id = ?'
        )->execute([
            (int) ($organizationId ?? 0),
            (int) ($organizationId ?? 0),
            $integrationId && $integrationId > 0 ? $integrationId : null,
            $eventRowId,
        ]);
    }

    public static function markProcessing(PDO $pdo, int $eventRowId): void
    {
        if ($eventRowId <= 0) {
            return;
        }
        $pdo->prepare(
            'UPDATE channel_webhook_events
             SET status = "processing", attempts = attempts + 1
             WHERE id = ?'
        )->execute([$eventRowId]);
    }

    public static function markProcessed(PDO $pdo, int $eventRowId): void
    {
        if ($eventRowId <= 0) {
            return;
        }
        $pdo->prepare(
            'UPDATE channel_webhook_events
             SET status = "processed", processed_at = UTC_TIMESTAMP(), error_message = NULL
             WHERE id = ?'
        )->execute([$eventRowId]);
    }

    public static function markIgnored(PDO $pdo, int $eventRowId, ?string $reason = null): void
    {
        if ($eventRowId <= 0) {
            return;
        }
        $pdo->prepare(
            'UPDATE channel_webhook_events
             SET status = "ignored", processed_at = UTC_TIMESTAMP(), error_message = ?
             WHERE id = ?'
        )->execute([$reason !== null ? mb_substr($reason, 0, 1000) : null, $eventRowId]);
    }

    public static function markFailed(PDO $pdo, int $eventRowId, string $errorMessage): void
    {
        if ($eventRowId <= 0) {
            return;
        }
        $safeError = ChannelErrorSanitizer::sanitize($errorMessage, [], 1000);
        $pdo->prepare(
            'UPDATE channel_webhook_events
             SET status = "failed", error_message = ?
             WHERE id = ?'
        )->execute([$safeError, $eventRowId]);
    }
}
