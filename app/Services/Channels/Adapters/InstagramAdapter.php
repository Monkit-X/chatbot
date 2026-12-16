<?php

declare(strict_types=1);

namespace App\Services\Channels\Adapters;

use App\Config\Config;
use App\Services\Channels\ChannelAdapterInterface;
use App\Services\Channels\InboundChannelMessage;
use App\Services\Channels\MetaOAuthService;

/**
 * Instagram Direct Messaging adapter (Meta Unified Facebook Login / Graph API v21.0).
 *
 * Capabilities & constraints:
 * - v1 text messages only; unsupported attachments/media are acknowledged and marked ignored safely.
 * - Echo guard rejects outbound echoes (`is_echo`, `is_self`, sender == IG account ID).
 * - Strict 24-hour customer messaging window enforcement via `conversations.window_expires_at`.
 * - Permanent Meta Graph API errors (`190`, `10`, `200`, `551`, `2022`, HTTP 4xx != 429) fail without retry.
 */
class InstagramAdapter implements ChannelAdapterInterface
{
    private const PERMANENT_META_ERROR_CODES = [10, 100, 190, 200, 551, 2022];

    public function getChannelType(): string
    {
        return 'instagram';
    }

    public function getSecretFields(): array
    {
        return ['access_token', 'page_access_token', 'user_access_token', 'verify_token', 'app_secret'];
    }

    /**
     * Resolve authoritative App Secret for Instagram webhook HMAC-SHA256 verification.
     *
     * Precedence (strict, no silent fallback to verify_token/webhook_secret):
     *   1. META_APP_SECRET (authoritative global Meta App Secret)
     *   2. INSTAGRAM_APP_SECRET (if set separately without conflicting with META_APP_SECRET)
     *   3. Explicit per-integration credentials['app_secret'] ONLY when env secrets are unset
     *
     * Fails closed (`ambiguous => true`) if both META_APP_SECRET and INSTAGRAM_APP_SECRET
     * are set to different values.
     *
     * @param array<string, mixed> $integration
     * @return array{secret: ?string, source: string, ambiguous: bool}
     */
    public static function resolveAppSecret(array $integration = []): array
    {
        $metaSecret = trim((string) Config::get('META_APP_SECRET', ''));
        $igSecret = trim((string) Config::get('INSTAGRAM_APP_SECRET', ''));

        if ($metaSecret !== '' && $igSecret !== '' && !hash_equals($metaSecret, $igSecret)) {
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

        if ($igSecret !== '') {
            return [
                'secret' => $igSecret,
                'source' => 'INSTAGRAM_APP_SECRET',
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

    /**
     * Validate Meta `X-Hub-Signature-256` HMAC-SHA256 using constant-time comparison.
     * Fail-closed: rejects empty bodies, missing/malformed headers, invalid signatures,
     * conflicting env secrets, or unconfigured App Secret. Never accepts verify_token/webhook_secret.
     */
    public function verifyWebhookSignature(array $headers, string $rawBody, array $integration): bool
    {
        if (trim($rawBody) === '') {
            return false;
        }

        $sigHeader = trim((string) ($headers['x-hub-signature-256'] ?? ''));
        if ($sigHeader === '' || !str_starts_with($sigHeader, 'sha256=') || strlen($sigHeader) <= 7) {
            return false;
        }

        $resolved = self::resolveAppSecret($integration);
        if (!empty($resolved['ambiguous']) || empty($resolved['secret'])) {
            return false;
        }

        $providedSig = substr($sigHeader, 7);
        $expectedSig = hash_hmac('sha256', $rawBody, (string) $resolved['secret']);
        return hash_equals($expectedSig, $providedSig);
    }

    public function parseInbound(array $payload, array $headers = []): array
    {
        if (($payload['object'] ?? '') !== 'instagram') {
            return [];
        }

        $entries = $payload['entry'] ?? null;
        if (!is_array($entries)) {
            return [];
        }

        $results = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $entryIgId = trim((string) ($entry['id'] ?? ''));
            $messagingEvents = $entry['messaging'] ?? [];
            if (!is_array($messagingEvents)) {
                continue;
            }

            foreach ($messagingEvents as $event) {
                if (!is_array($event)) {
                    continue;
                }
                if (empty($event['message']) || !is_array($event['message'])) {
                    // Delivery receipts / read events / reactions without message body
                    continue;
                }

                $msg = $event['message'];
                $senderId = trim((string) ($event['sender']['id'] ?? ''));
                $recipientId = trim((string) ($event['recipient']['id'] ?? $entryIgId));
                $accountId = $entryIgId !== '' ? $entryIgId : $recipientId;
                $mid = trim((string) ($msg['mid'] ?? ''));

                // Normalize Meta millisecond timestamps cleanly to Unix seconds
                $rawTs = (int) ($event['timestamp'] ?? time());
                $ts = $rawTs > 9999999999 ? intdiv($rawTs, 1000) : ($rawTs > 0 ? $rawTs : time());

                $isEcho = !empty($msg['is_echo'])
                    || !empty($msg['is_self'])
                    || ($senderId !== '' && $accountId !== '' && $senderId === $accountId);

                $text = isset($msg['text']) ? trim((string) $msg['text']) : '';
                $hasAttachments = !empty($msg['attachments']) && is_array($msg['attachments']);
                $eventType = 'message';
                $unsupportedType = null;

                if (!$isEcho && $text === '' && $hasAttachments) {
                    $eventType = 'unsupported_media';
                    $firstAtt = $msg['attachments'][0] ?? [];
                    $unsupportedType = is_array($firstAtt) ? (string) ($firstAtt['type'] ?? 'attachment') : 'attachment';
                } elseif (!$isEcho && $text === '') {
                    $eventType = 'unsupported_message';
                    $unsupportedType = 'empty_or_non_text';
                }

                $providerEventId = $mid !== ''
                    ? $mid
                    : ('ig_' . hash('sha256', json_encode($event) ?: ($senderId . '_' . $ts)));

                $results[] = new InboundChannelMessage(
                    channelType: 'instagram',
                    providerEventId: $providerEventId,
                    externalAccountId: $accountId,
                    senderId: $senderId,
                    senderName: $senderId !== '' ? ('Instagram User ' . substr($senderId, -6)) : 'Instagram User',
                    senderEmail: null,
                    senderPhone: null,
                    text: $isEcho ? '' : $text,
                    threadId: null,
                    externalMessageId: $mid !== '' ? $mid : null,
                    subject: null,
                    timestamp: $ts,
                    isEcho: $isEcho,
                    isAutomatedLoop: false,
                    eventType: $eventType,
                    metadata: array_filter([
                        'igsid' => $senderId !== '' ? $senderId : null,
                        'instagram_account_id' => $accountId !== '' ? $accountId : null,
                        'mid' => $mid !== '' ? $mid : null,
                        'unsupported_type' => $unsupportedType,
                    ], static fn($v) => $v !== null),
                    rawPayload: $event
                );
            }
        }

        return $results;
    }

    public function sendMessage(array $integration, array $conversation, string $text, array $options = []): array
    {
        // Enforce 24-hour customer messaging window strictly
        $windowExpiresAt = trim((string) ($conversation['window_expires_at'] ?? ''));
        if ($windowExpiresAt !== '') {
            $expTs = strtotime($windowExpiresAt . ' UTC');
            if ($expTs !== false && $expTs <= time()) {
                return [
                    'success' => false,
                    'external_message_id' => null,
                    'error_code' => 'META_24H_WINDOW_EXPIRED',
                    'error' => 'Instagram 24-hour messaging window has expired. Await a new inbound message from this user.',
                    'retryable' => false,
                ];
            }
        }

        $creds = is_array($integration['credentials_decrypted'] ?? null)
            ? $integration['credentials_decrypted']
            : [];
        $config = is_array($integration['config_decoded'] ?? null)
            ? $integration['config_decoded']
            : [];

        $pageToken = trim((string) ($creds['page_access_token'] ?? ($creds['access_token'] ?? '')));
        $igId = trim((string) ($integration['external_account_id'] ?? ($creds['ig_id'] ?? '')));
        $pageId = trim((string) ($creds['page_id'] ?? ($config['page_id'] ?? '')));
        $recipientIgsid = trim((string) ($conversation['external_chat_id'] ?? ''));

        if ($igId === '' || $pageToken === '' || $recipientIgsid === '') {
            return [
                'success' => false,
                'external_message_id' => null,
                'error_code' => 'INSTAGRAM_CONFIG_INCOMPLETE',
                'error' => 'Missing Instagram Business account ID, Page Access Token, or recipient IGSID.',
                'retryable' => false,
            ];
        }

        if (str_starts_with($pageToken, 'mock_')) {
            return [
                'success' => true,
                'external_message_id' => 'ig_mock_' . bin2hex(random_bytes(8)),
                'error' => null,
                'retryable' => false,
            ];
        }

        // Unified Facebook Login Send API uses POST /{page-id}/messages (or /me/messages for the Page token)
        $sendEdge = ($pageId !== '' ? rawurlencode($pageId) : 'me') . '/messages';
        $url = MetaOAuthService::graphUrl($sendEdge);
        $chunks = self::splitTextChunks($text, 1000);
        $lastMessageId = null;

        foreach ($chunks as $chunkText) {
            $payload = json_encode([
                'recipient' => ['id' => $recipientIgsid],
                'message' => ['text' => $chunkText],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            try {
                $res = MetaOAuthService::request(
                    'POST',
                    $url,
                    [
                        'Content-Type: application/json',
                        'Authorization: Bearer ' . $pageToken,
                    ],
                    $payload ?: '{}'
                );
            } catch (\Throwable $e) {
                return [
                    'success' => false,
                    'external_message_id' => $lastMessageId,
                    'error_code' => 'META_NETWORK_ERROR',
                    'error' => $e->getMessage(),
                    'retryable' => true,
                ];
            }

            $decoded = json_decode($res['body'], true);
            if ($res['code'] >= 200 && $res['code'] < 300 && is_array($decoded) && !empty($decoded['message_id'])) {
                $lastMessageId = (string) $decoded['message_id'];
                continue;
            }

            $err = is_array($decoded['error'] ?? null) ? $decoded['error'] : [];
            $metaCode = isset($err['code']) ? (int) $err['code'] : 0;
            $metaMsg = (string) ($err['message'] ?? ("Meta Graph API HTTP {$res['code']}"));

            $isTokenExpired = ($metaCode === 190 || $res['code'] === 401);
            $isRateLimit = ($res['code'] === 429 || $metaCode === 4 || $metaCode === 17 || $metaCode === 613);
            $isServerErr = ($res['code'] >= 500 || $res['code'] === 0);
            $isPermanent = $isTokenExpired
                || in_array($metaCode, self::PERMANENT_META_ERROR_CODES, true)
                || ($res['code'] >= 400 && $res['code'] < 500 && !$isRateLimit);

            return [
                'success' => false,
                'external_message_id' => $lastMessageId,
                'error_code' => $isTokenExpired ? 'META_TOKEN_EXPIRED' : ($metaCode > 0 ? "META_ERR_{$metaCode}" : "HTTP_{$res['code']}"),
                'error' => $metaMsg,
                'retryable' => (!$isPermanent && ($isRateLimit || $isServerErr)),
                'mark_token_expired' => $isTokenExpired,
            ];
        }

        return [
            'success' => true,
            'external_message_id' => $lastMessageId,
            'error' => null,
            'retryable' => false,
        ];
    }

    /**
     * Enforce Meta Instagram Messaging's 1,000-character message limit safely.
     *
     * @return array<int, string>
     */
    private static function splitTextChunks(string $text, int $maxLen = 1000): array
    {
        $clean = trim($text);
        if ($clean === '') {
            return [''];
        }
        if (mb_strlen($clean, 'UTF-8') <= $maxLen) {
            return [$clean];
        }

        $chunks = [];
        $remaining = $clean;
        while (mb_strlen($remaining, 'UTF-8') > $maxLen) {
            $slice = mb_substr($remaining, 0, $maxLen, 'UTF-8');
            $breakPos = max((int) mb_strrpos($slice, "\n", 0, 'UTF-8'), (int) mb_strrpos($slice, ' ', 0, 'UTF-8'));
            if ($breakPos > (int) ($maxLen * 0.5)) {
                $slice = mb_substr($remaining, 0, $breakPos, 'UTF-8');
                $remaining = ltrim(mb_substr($remaining, $breakPos, null, 'UTF-8'));
            } else {
                $remaining = ltrim(mb_substr($remaining, $maxLen, null, 'UTF-8'));
            }
            if ($slice !== '') {
                $chunks[] = rtrim($slice);
            }
        }
        if ($remaining !== '') {
            $chunks[] = $remaining;
        }

        return !empty($chunks) ? $chunks : [$clean];
    }
}
