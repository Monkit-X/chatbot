<?php

declare(strict_types=1);

namespace App\Services\Channels;

use PDO;

/**
 * Backward-compatible extension of ChannelAdapterInterface for asynchronous OAuth-backed email providers
 * whose webhooks deliver pointer notifications (`historyId` / `messageId`) requiring authenticated sync.
 */
interface EmailChannelAdapterInterface extends ChannelAdapterInterface
{
    public function getProviderName(): string;

    /**
     * Synchronize new inbound emails triggered by a push notification or scheduled reconciliation.
     *
     * @param array<string, mixed> $integration Hydrated channel_integrations + bots row
     * @param array<string, mixed> $mailbox Row from channel_email_mailboxes
     * @param array<string, mixed> $notificationPayload Decoded notification payload (may be empty for reconciliation)
     * @return array{
     *     messages: array<int, NormalizedEmailMessage>,
     *     new_history_id?: ?string,
     *     new_delta_link?: ?string,
     *     resync_performed?: bool,
     *     sync_error?: ?string,
     *     mark_token_expired?: bool
     * }
     */
    public function syncMailbox(PDO $pdo, array $integration, array $mailbox, array $notificationPayload = []): array;

    /**
     * Send an email reply through the original mailbox provider preserving thread/conversation & RFC headers.
     *
     * @param array<string, mixed> $integration
     * @param array<string, mixed> $mailbox
     * @param array<string, mixed> $conversation
     * @param array<string, mixed> $options
     * @return array{
     *     success: bool,
     *     external_message_id?: ?string,
     *     internet_message_id?: ?string,
     *     provider_thread_id?: ?string,
     *     error?: ?string,
     *     error_code?: ?string,
     *     retryable?: bool,
     *     retry_after?: ?int,
     *     mark_token_expired?: bool
     * }
     */
    public function sendEmailReply(array $integration, array $mailbox, array $conversation, string $text, array $options = []): array;

    /**
     * Renew active push watch / change subscription proactively.
     *
     * @param array<string, mixed> $integration
     * @param array<string, mixed> $mailbox
     * @return array{
     *     success: bool,
     *     expires_at?: ?string,
     *     history_id?: ?string,
     *     subscription_id?: ?string,
     *     error?: ?string,
     *     mark_token_expired?: bool
     * }
     */
    public function renewPushSubscription(PDO $pdo, array $integration, array $mailbox): array;
}
