<?php

declare(strict_types=1);

namespace App\Services\Channels\Adapters;

use App\Config\Config;
use App\Services\Channels\ChannelAdapterInterface;
use App\Services\Channels\InboundChannelMessage;
use App\Services\WhatsAppService;

require_once __DIR__ . '/../../WhatsAppService.php';

/**
 * WhatsApp Cloud API adapter delegating transport & parsing to existing WhatsAppService.
 */
class WhatsAppAdapter implements ChannelAdapterInterface
{
    public function getChannelType(): string
    {
        return 'whatsapp';
    }

    public function getSecretFields(): array
    {
        return ['access_token', 'verify_token', 'app_secret'];
    }

    public function verifyWebhookSignature(array $headers, string $rawBody, array $integration): bool
    {
        $creds = is_array($integration['credentials_decrypted'] ?? null)
            ? $integration['credentials_decrypted']
            : [];
        $webhookSecret = (string) ($integration['webhook_secret_decrypted'] ?? '');

        $appSecret = $webhookSecret !== ''
            ? $webhookSecret
            : (!empty($creds['app_secret'])
                ? (string) $creds['app_secret']
                : (string) Config::get('WHATSAPP_APP_SECRET', ''));

        $sigHeader = (string) ($headers['x-hub-signature-256'] ?? '');
        $requireSig = Config::isProduction() || Config::getBool('WHATSAPP_REQUIRE_SIGNATURE', false);

        if ($appSecret === '' && $sigHeader === '' && !$requireSig) {
            return true;
        }

        if ($sigHeader === '' || !str_starts_with($sigHeader, 'sha256=') || $appSecret === '') {
            return false;
        }

        $signature = substr($sigHeader, 7);
        $expected = hash_hmac('sha256', $rawBody, $appSecret);
        return hash_equals($expected, $signature);
    }

    public function parseInbound(array $payload, array $headers = []): array
    {
        $parsed = WhatsAppService::parseIncoming($payload);
        if (!$parsed || empty($parsed['text'])) {
            return [];
        }

        $phoneNumberId = (string) ($parsed['phone_number_id'] ?? '');
        $msgId = (string) ($parsed['message_id'] ?? '');
        $from = (string) ($parsed['from'] ?? '');

        return [
            new InboundChannelMessage(
                channelType: 'whatsapp',
                providerEventId: $msgId !== '' ? $msgId : ('wa_' . hash('sha256', json_encode($payload) ?: '')),
                externalAccountId: $phoneNumberId,
                senderId: $from,
                senderName: !empty($parsed['sender_name']) ? (string) $parsed['sender_name'] : 'WhatsApp User',
                senderEmail: null,
                senderPhone: $from !== '' ? $from : null,
                text: (string) $parsed['text'],
                threadId: null,
                externalMessageId: $msgId !== '' ? $msgId : null,
                subject: null,
                timestamp: (int) ($parsed['timestamp'] ?? time()),
                isEcho: false,
                isAutomatedLoop: false,
                eventType: 'message',
                metadata: [
                    'whatsapp_phone_number_id' => $phoneNumberId,
                    'display_phone_number' => $parsed['display_phone_number'] ?? '',
                ],
                rawPayload: $payload
            ),
        ];
    }

    public function sendMessage(array $integration, array $conversation, string $text, array $options = []): array
    {
        $creds = is_array($integration['credentials_decrypted'] ?? null)
            ? $integration['credentials_decrypted']
            : [];

        $phoneNumberId = trim((string) ($creds['phone_number_id'] ?? ($integration['external_account_id'] ?? '')));
        $accessToken = trim((string) ($creds['access_token'] ?? ''));
        $recipient = trim((string) ($conversation['external_chat_id'] ?? ''));

        if ($phoneNumberId === '' || $accessToken === '' || $recipient === '') {
            return [
                'success' => false,
                'error' => 'Missing WhatsApp phone_number_id, access_token, or recipient external_chat_id.',
                'retryable' => false,
            ];
        }

        $ok = WhatsAppService::sendMessage($phoneNumberId, $accessToken, $recipient, $text);
        return [
            'success' => $ok,
            'external_message_id' => null,
            'error' => $ok ? null : 'WhatsApp Graph API send failed.',
            'retryable' => !$ok,
        ];
    }
}
