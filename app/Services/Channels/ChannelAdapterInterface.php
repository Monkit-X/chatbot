<?php

declare(strict_types=1);

namespace App\Services\Channels;

/**
 * Contract implemented by each external messaging/email channel adapter.
 */
interface ChannelAdapterInterface
{
    public function getChannelType(): string;

    /**
     * Credential JSON keys that must be encrypted at rest via CryptoService and masked in API responses.
     *
     * @return array<int, string>
     */
    public function getSecretFields(): array;

    /**
     * Verify cryptographic signature / authenticity headers of an inbound webhook request.
     *
     * @param array<string, string> $headers Normalized lowercase header keys
     * @param array<string, mixed> $integration Row from channel_integrations (with decrypted credentials if needed)
     */
    public function verifyWebhookSignature(array $headers, string $rawBody, array $integration): bool;

    /**
     * Parse raw provider payload into normalized InboundChannelMessage events.
     *
     * @param array<string, mixed> $payload
     * @param array<string, string> $headers
     * @return array<int, InboundChannelMessage>
     */
    public function parseInbound(array $payload, array $headers = []): array;

    /**
     * Deliver an AI or human agent reply back through the provider API.
     *
     * @param array<string, mixed> $integration Row with credentials (decrypted or encrypted-safe)
     * @param array<string, mixed> $conversation Conversation row (external_chat_id, external_thread_id, channel_metadata, etc.)
     * @param array<string, mixed> $options Additional send context (is_human, subject, etc.)
     * @return array{
     *     success: bool,
     *     external_message_id?: ?string,
     *     error?: ?string,
     *     retryable?: bool,
     *     retry_after?: ?int
     * }
     */
    public function sendMessage(array $integration, array $conversation, string $text, array $options = []): array;
}
