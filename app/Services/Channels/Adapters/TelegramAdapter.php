<?php

declare(strict_types=1);

namespace App\Services\Channels\Adapters;

use App\Services\Channels\ChannelAdapterInterface;
use App\Services\Channels\InboundChannelMessage;
use App\Services\TelegramService;

require_once __DIR__ . '/../../TelegramService.php';

/**
 * Telegram Bot API adapter delegating transport & update parsing to existing TelegramService.
 */
class TelegramAdapter implements ChannelAdapterInterface
{
    public function getChannelType(): string
    {
        return 'telegram';
    }

    public function getSecretFields(): array
    {
        return ['bot_token', 'secret_token', 'verify_token'];
    }

    public function verifyWebhookSignature(array $headers, string $rawBody, array $integration): bool
    {
        $creds = is_array($integration['credentials_decrypted'] ?? null)
            ? $integration['credentials_decrypted']
            : [];
        $webhookSecret = (string) ($integration['webhook_secret_decrypted'] ?? '');

        $providedToken = trim((string) (
            $headers['x-telegram-bot-api-secret-token']
            ?? ($headers['x-provided-token'] ?? '')
        ));

        if ($providedToken === '') {
            return false;
        }

        $storedBotToken = (string) ($creds['bot_token'] ?? '');
        $storedSecretToken = (string) ($creds['secret_token'] ?? '');

        return ($storedSecretToken !== '' && hash_equals($storedSecretToken, $providedToken))
            || ($webhookSecret !== '' && hash_equals($webhookSecret, $providedToken))
            || ($storedBotToken !== '' && hash_equals($storedBotToken, $providedToken));
    }

    public function parseInbound(array $payload, array $headers = []): array
    {
        $parsed = TelegramService::parseUpdate($payload);
        if (!$parsed || empty($parsed['text'])) {
            return [];
        }

        $updateId = (int) ($parsed['update_id'] ?? 0);
        $msgId = (int) ($parsed['message_id'] ?? 0);
        $chatId = (string) ($parsed['chat_id'] ?? '');
        $username = trim((string) ($parsed['username'] ?? ''));
        $senderName = trim((string) ($parsed['sender_name'] ?? ''));
        if ($senderName === '') {
            $senderName = $username !== '' ? $username : 'Telegram User';
        }

        $eventId = $updateId > 0
            ? ('tg_upd_' . $updateId)
            : ('tg_msg_' . $chatId . '_' . $msgId);

        return [
            new InboundChannelMessage(
                channelType: 'telegram',
                providerEventId: $eventId,
                externalAccountId: '',
                senderId: $chatId,
                senderName: $senderName,
                senderEmail: null,
                senderPhone: null,
                text: (string) $parsed['text'],
                threadId: null,
                externalMessageId: $msgId > 0 ? (string) $msgId : null,
                subject: null,
                timestamp: time(),
                isEcho: false,
                isAutomatedLoop: false,
                eventType: 'message',
                metadata: [
                    'telegram_chat_id' => $chatId,
                    'telegram_username' => $username !== '' ? $username : null,
                    'update_id' => $updateId,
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

        $botToken = trim((string) ($creds['bot_token'] ?? ''));
        $chatId = trim((string) ($conversation['external_chat_id'] ?? ''));

        if ($botToken === '' || $chatId === '') {
            return [
                'success' => false,
                'error' => 'Missing Telegram bot_token or recipient external_chat_id.',
                'retryable' => false,
            ];
        }

        $res = TelegramService::sendMessageWithResult($botToken, $chatId, $text);
        return [
            'success' => !empty($res['success']),
            'external_message_id' => $res['external_message_id'] ?? null,
            'error' => $res['error'] ?? null,
            'retryable' => !empty($res['retryable']),
        ];
    }
}
