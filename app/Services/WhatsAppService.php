<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Database;
use App\Services\Channels\ChannelIntegrationService;
use App\Services\Channels\ChannelPipelineService;
use App\Services\Channels\InboundChannelMessage;
use PDO;

class WhatsAppService
{
    /**
     * Verify incoming webhook challenge from Meta Cloud API.
     */
    public static function verifyWebhook(array $params, string $expectedToken): ?string
    {
        $mode = $params['hub_mode'] ?? ($params['hub.mode'] ?? '');
        $token = $params['hub_verify_token'] ?? ($params['hub.verify_token'] ?? '');
        $challenge = $params['hub_challenge'] ?? ($params['hub.challenge'] ?? '');

        if ($mode === 'subscribe' && hash_equals($expectedToken, (string) $token)) {
            return (string) $challenge;
        }

        return null;
    }

    /**
     * Parse standard Meta WhatsApp incoming message payload.
     */
    public static function parseIncoming(array $payload): ?array
    {
        $entry = $payload['entry'][0] ?? null;
        if (!is_array($entry)) {
            return null;
        }

        $change = $entry['changes'][0]['value'] ?? null;
        if (!is_array($change)) {
            return null;
        }

        $message = $change['messages'][0] ?? null;
        if (!is_array($message) || ($message['type'] ?? '') !== 'text') {
            return null;
        }

        $metadata = $change['metadata'] ?? [];
        $contact = $change['contacts'][0] ?? [];

        return [
            'message_id' => (string) ($message['id'] ?? ''),
            'from' => (string) ($message['from'] ?? ''),
            'text' => trim((string) ($message['text']['body'] ?? '')),
            'timestamp' => (int) ($message['timestamp'] ?? time()),
            'phone_number_id' => (string) ($metadata['phone_number_id'] ?? ''),
            'display_phone_number' => (string) ($metadata['display_phone_number'] ?? ''),
            'sender_name' => (string) ($contact['profile']['name'] ?? 'WhatsApp User')
        ];
    }

    /**
     * Send outgoing message through Meta WhatsApp Cloud API.
     */
    public static function sendMessage(
        string $phoneNumberId,
        string $accessToken,
        string $recipientPhone,
        string $text
    ): bool {
        // Mock provider testing support
        if (str_starts_with($accessToken, 'mock_') || str_starts_with($accessToken, 'test_') || getenv('APP_ENV') === 'testing_mock') {
            return true;
        }

        $url = "https://graph.facebook.com/v21.0/{$phoneNumberId}/messages";

        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $recipientPhone,
            'type' => 'text',
            'text' => [
                'preview_url' => false,
                'body' => $text
            ]
        ];

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                "Authorization: Bearer {$accessToken}"
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return $httpCode >= 200 && $httpCode < 300;
    }

    /**
     * Handle incoming WhatsApp message via unified ChannelPipelineService.
     */
    public static function handleMessage(array $parsedMessage): array
    {
        $pdo = Database::getConnection();
        $phoneNumberId = trim((string) ($parsedMessage['phone_number_id'] ?? ''));

        $integration = ChannelIntegrationService::findActiveByExternalAccount($pdo, 'whatsapp', $phoneNumberId);
        if (!$integration) {
            return [
                'success' => false,
                'error' => 'No active chatbot mapped to this WhatsApp phone number ID.'
            ];
        }

        $msgId = (string) ($parsedMessage['message_id'] ?? '');
        $from = (string) ($parsedMessage['from'] ?? '');
        $inbound = new InboundChannelMessage(
            channelType: 'whatsapp',
            providerEventId: $msgId !== '' ? $msgId : ('wa_' . hash('sha256', json_encode($parsedMessage) ?: '')),
            externalAccountId: $phoneNumberId,
            senderId: $from,
            senderName: !empty($parsedMessage['sender_name']) ? (string) $parsedMessage['sender_name'] : 'WhatsApp User',
            senderEmail: null,
            senderPhone: $from !== '' ? $from : null,
            text: trim((string) ($parsedMessage['text'] ?? '')),
            threadId: null,
            externalMessageId: $msgId !== '' ? $msgId : null,
            subject: null,
            timestamp: (int) ($parsedMessage['timestamp'] ?? time()),
            isEcho: false,
            isAutomatedLoop: false,
            eventType: 'message',
            metadata: ['whatsapp_phone_number_id' => $phoneNumberId],
            rawPayload: $parsedMessage
        );

        return ChannelPipelineService::processInboundMessage($pdo, $inbound, $integration);
    }
}
