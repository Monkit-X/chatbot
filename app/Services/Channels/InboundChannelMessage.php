<?php

declare(strict_types=1);

namespace App\Services\Channels;

/**
 * Normalized, provider-agnostic inbound channel event payload.
 */
final class InboundChannelMessage
{
    /**
     * @param array<string, mixed> $metadata
     * @param array<string, mixed> $rawPayload
     */
    public function __construct(
        public readonly string $channelType,
        public readonly string $providerEventId,
        public readonly string $externalAccountId,
        public readonly string $senderId,
        public readonly string $senderName,
        public readonly ?string $senderEmail,
        public readonly ?string $senderPhone,
        public readonly string $text,
        public readonly ?string $threadId = null,
        public readonly ?string $externalMessageId = null,
        public readonly ?string $subject = null,
        public readonly int $timestamp = 0,
        public readonly bool $isEcho = false,
        public readonly bool $isAutomatedLoop = false,
        public readonly string $eventType = 'message',
        public readonly array $metadata = [],
        public readonly array $rawPayload = []
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            channelType: strtolower(trim((string) ($data['channel_type'] ?? ''))),
            providerEventId: trim((string) ($data['provider_event_id'] ?? '')),
            externalAccountId: trim((string) ($data['external_account_id'] ?? '')),
            senderId: trim((string) ($data['sender_id'] ?? '')),
            senderName: trim((string) ($data['sender_name'] ?? '')),
            senderEmail: isset($data['sender_email']) && trim((string) $data['sender_email']) !== ''
                ? trim((string) $data['sender_email'])
                : null,
            senderPhone: isset($data['sender_phone']) && trim((string) $data['sender_phone']) !== ''
                ? trim((string) $data['sender_phone'])
                : null,
            text: trim((string) ($data['text'] ?? '')),
            threadId: isset($data['thread_id']) && trim((string) $data['thread_id']) !== ''
                ? trim((string) $data['thread_id'])
                : null,
            externalMessageId: isset($data['external_message_id']) && trim((string) $data['external_message_id']) !== ''
                ? trim((string) $data['external_message_id'])
                : null,
            subject: isset($data['subject']) && trim((string) $data['subject']) !== ''
                ? trim((string) $data['subject'])
                : null,
            timestamp: (int) ($data['timestamp'] ?? time()),
            isEcho: !empty($data['is_echo']),
            isAutomatedLoop: !empty($data['is_automated_loop']),
            eventType: trim((string) ($data['event_type'] ?? 'message')) ?: 'message',
            metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
            rawPayload: is_array($data['raw_payload'] ?? null) ? $data['raw_payload'] : []
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'channel_type' => $this->channelType,
            'provider_event_id' => $this->providerEventId,
            'external_account_id' => $this->externalAccountId,
            'sender_id' => $this->senderId,
            'sender_name' => $this->senderName,
            'sender_email' => $this->senderEmail,
            'sender_phone' => $this->senderPhone,
            'text' => $this->text,
            'thread_id' => $this->threadId,
            'external_message_id' => $this->externalMessageId,
            'subject' => $this->subject,
            'timestamp' => $this->timestamp > 0 ? $this->timestamp : time(),
            'is_echo' => $this->isEcho,
            'is_automated_loop' => $this->isAutomatedLoop,
            'event_type' => $this->eventType,
            'metadata' => $this->metadata,
        ];
    }
}
