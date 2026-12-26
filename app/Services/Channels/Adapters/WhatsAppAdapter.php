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

    /**
     * Resolve authoritative App Secret for WhatsApp Cloud API webhook HMAC verification.
     *
     * Precedence (strict, no silent multi-secret fallback, never falls back to verify_token/webhook_secret):
     *   1. META_APP_SECRET (global Meta App secret in server config)
     *   2. WHATSAPP_APP_SECRET (dedicated server config override if maintained)
     *   3. Encrypted credentials['app_secret'] (only when neither global server secret is configured)
     *
     * Rejects ambiguous server config where META_APP_SECRET and WHATSAPP_APP_SECRET are both set to different values.
     *
     * @param array<string, mixed> $integration
     * @return array{secret: ?string, source: string, ambiguous: bool}
     */
    public static function resolveAppSecret(array $integration = []): array
    {
        $metaSecret = trim((string) Config::get('META_APP_SECRET', ''));
        $waSecret = trim((string) Config::get('WHATSAPP_APP_SECRET', ''));

        if ($metaSecret !== '' && $waSecret !== '' && !hash_equals($metaSecret, $waSecret)) {
            return [
                'secret' => null,
                'source' => 'ambiguous_env_conflict',
                'ambiguous' => true,
            ];
        }

        if ($metaSecret !== '') {
            return [
                'secret' => $metaSecret,
                'source' => 'META_APP_SECRET',
                'ambiguous' => false,
            ];
        }

        if ($waSecret !== '') {
            return [
                'secret' => $waSecret,
                'source' => 'WHATSAPP_APP_SECRET',
                'ambiguous' => false,
            ];
        }

        $creds = is_array($integration['credentials_decrypted'] ?? null)
            ? $integration['credentials_decrypted']
            : [];
        $credSecret = trim((string) ($creds['app_secret'] ?? ''));
        if ($credSecret !== '') {
            return [
                'secret' => $credSecret,
                'source' => 'credentials.app_secret',
                'ambiguous' => false,
            ];
        }

        return [
            'secret' => null,
            'source' => 'none',
            'ambiguous' => false,
        ];
    }

    public function verifyWebhookSignature(array $headers, string $rawBody, array $integration): bool
    {
        if (trim($rawBody) === '') {
            return false;
        }

        $sigHeader = trim((string) ($headers['x-hub-signature-256'] ?? ($headers['X-Hub-Signature-256'] ?? '')));
        if (!preg_match('/^sha256=([0-9a-fA-F]{64})$/', $sigHeader, $matches)) {
            return false;
        }

        $resolved = self::resolveAppSecret($integration);
        if (!empty($resolved['ambiguous']) || empty($resolved['secret'])) {
            return false;
        }

        $expected = hash_hmac('sha256', $rawBody, (string) $resolved['secret']);
        return hash_equals($expected, strtolower($matches[1]));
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

        $res = WhatsAppService::sendMessageWithResult($phoneNumberId, $accessToken, $recipient, $text);
        return [
            'success' => !empty($res['success']),
            'external_message_id' => $res['external_message_id'] ?? null,
            'error' => $res['error'] ?? null,
            'retryable' => !empty($res['retryable']),
            'mark_token_expired' => !empty($res['mark_token_expired']),
        ];
    }

    /**
     * Extract delivery status callbacks from Meta WhatsApp `entry[].changes[].value.statuses[]`.
     *
     * @return array<int, array{phone_number_id:string, external_message_id:string, delivery_status:string, error:?string}>
     */
    public static function parseStatusUpdates(array $payload): array
    {
        $entries = $payload['entry'] ?? null;
        if (!is_array($entries)) {
            return [];
        }

        $updates = [];
        foreach ($entries as $entry) {
            if (!is_array($entry) || empty($entry['changes']) || !is_array($entry['changes'])) {
                continue;
            }
            foreach ($entry['changes'] as $change) {
                $val = is_array($change['value'] ?? null) ? $change['value'] : null;
                if (!$val || empty($val['statuses']) || !is_array($val['statuses'])) {
                    continue;
                }
                $phoneNumberId = trim((string) ($val['metadata']['phone_number_id'] ?? ''));
                foreach ($val['statuses'] as $st) {
                    if (!is_array($st)) {
                        continue;
                    }
                    $extId = trim((string) ($st['id'] ?? ''));
                    $rawStatus = strtolower(trim((string) ($st['status'] ?? '')));
                    if ($phoneNumberId === '' || $extId === '') {
                        continue;
                    }
                    $mapped = match ($rawStatus) {
                        'delivered', 'read' => 'delivered',
                        'sent' => 'sent',
                        'failed' => 'failed',
                        default => null,
                    };
                    if ($mapped === null) {
                        continue;
                    }
                    $errMsg = null;
                    if ($mapped === 'failed' && !empty($st['errors'][0]) && is_array($st['errors'][0])) {
                        $errObj = $st['errors'][0];
                        $errMsg = trim((string) ($errObj['error_data']['details'] ?? ($errObj['message'] ?? ($errObj['title'] ?? 'WhatsApp delivery failed'))));
                    }
                    $updates[] = [
                        'phone_number_id' => $phoneNumberId,
                        'external_message_id' => $extId,
                        'delivery_status' => $mapped,
                        'error' => $errMsg,
                    ];
                }
            }
        }
        return $updates;
    }
}
