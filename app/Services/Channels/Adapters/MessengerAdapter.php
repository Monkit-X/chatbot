<?php

declare(strict_types=1);

namespace App\Services\Channels\Adapters;

use App\Config\Config;
use App\Services\Channels\ChannelAdapterInterface;
use App\Services\Channels\InboundChannelMessage;
use App\Services\Channels\MetaOAuthService;

/**
 * Facebook Messenger adapter (Meta Messenger Platform / Graph API v25.0).
 *
 * Capabilities & constraints (Stage 3.1 v1):
 * - Inbound/outbound text messages (quick reply text supported via `message.text`);
 *   unsupported attachments/media/receipts acknowledged gracefully without crashing.
 * - Echo & loop guard rejects outbound echoes (`is_echo`, `is_self`, sender == Page ID).
 * - Strict 24-hour customer messaging window enforcement via `conversations.window_expires_at`
 *   (no `HUMAN_AGENT` tag in Stage 3.1).
 * - Outbound Send API uses `POST /{page-id}/messages` with `messaging_type: "RESPONSE"`
 *   and splits messages exceeding Meta's 2,000-character limit safely.
 * - Permanent Meta Graph API errors (`10`, `100`, `190`, `200`, `551`, `2022`, HTTP 4xx != 429) fail without retry.
 */
class MessengerAdapter implements ChannelAdapterInterface
{
    private const PERMANENT_META_ERROR_CODES = [10, 100, 190, 200, 551, 2022];

    public function getChannelType(): string
    {
        return 'messenger';
    }

    public function getSecretFields(): array
    {
        return ['access_token', 'page_access_token', 'user_access_token', 'verify_token', 'app_secret'];
    }

    /**
     * Validate Meta `X-Hub-Signature-256` HMAC-SHA256 using constant-time comparison.
     * Uses `META_APP_SECRET` strictly as the authoritative secret whenever configured.
     * Falls back to explicit per-integration `credentials['app_secret']` ONLY when `META_APP_SECRET`
     * is unset (for isolated non-env integration tests); never accepts `webhook_secret` / `verify_token`.
     */
    public function verifyWebhookSignature(array $headers, string $rawBody, array $integration): bool
    {
        $sigHeader = (string) ($headers['x-hub-signature-256'] ?? '');
        if ($sigHeader === '' || !str_starts_with($sigHeader, 'sha256=')) {
            return false;
        }

        $envSecret = trim((string) Config::get('META_APP_SECRET', ''));
        if ($envSecret !== '') {
            $authoritativeSecret = $envSecret;
        } else {
            $creds = is_array($integration['credentials_decrypted'] ?? null)
                ? $integration['credentials_decrypted']
                : [];
            $authoritativeSecret = trim((string) ($creds['app_secret'] ?? ''));
        }

        if ($authoritativeSecret === '') {
            return false;
        }

        $providedSig = substr($sigHeader, 7);
        $expectedSig = hash_hmac('sha256', $rawBody, $authoritativeSecret);
        return hash_equals($expectedSig, $providedSig);
    }

    public function parseInbound(array $payload, array $headers = []): array
    {
        if (($payload['object'] ?? '') !== 'page') {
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
            $entryPageId = trim((string) ($entry['id'] ?? ''));
            $messagingEvents = $entry['messaging'] ?? [];
            if (!is_array($messagingEvents)) {
                continue;
            }

            foreach ($messagingEvents as $event) {
                if (!is_array($event)) {
                    continue;
                }
                if (empty($event['message']) || !is_array($event['message'])) {
                    // Delivery/read/postback/optin events without message body
                    continue;
                }

                $msg = $event['message'];
                $senderId = trim((string) ($event['sender']['id'] ?? ''));
                $recipientId = trim((string) ($event['recipient']['id'] ?? $entryPageId));
                $pageId = $entryPageId !== '' ? $entryPageId : $recipientId;
                $mid = trim((string) ($msg['mid'] ?? ''));

                $rawVal = $event['timestamp'] ?? 0;
                $ts = 0;
                if (is_numeric($rawVal)) {
                    $num = (int) $rawVal;
                    if ($num >= 1000000000000) {
                        $ts = intdiv($num, 1000);
                    } elseif ($num > 0) {
                        $ts = $num;
                    }
                }

                $isEcho = !empty($msg['is_echo'])
                    || !empty($msg['is_self'])
                    || ($senderId !== '' && $pageId !== '' && $senderId === $pageId);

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
                    : ('fb_' . hash('sha256', json_encode($event) ?: ($senderId . '_' . $ts)));

                $results[] = new InboundChannelMessage(
                    channelType: 'messenger',
                    providerEventId: $providerEventId,
                    externalAccountId: $pageId,
                    senderId: $senderId,
                    senderName: $senderId !== '' ? ('Facebook User ' . substr($senderId, -6)) : 'Facebook User',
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
                        'psid' => $senderId !== '' ? $senderId : null,
                        'page_id' => $pageId !== '' ? $pageId : null,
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
        // Strict standard 24-hour Messenger window (no HUMAN_AGENT tag in Stage 3.1)
        $windowExpiresAt = trim((string) ($conversation['window_expires_at'] ?? ''));
        if ($windowExpiresAt !== '') {
            $expTs = strtotime($windowExpiresAt . ' UTC');
            if ($expTs !== false && $expTs <= time()) {
                return [
                    'success' => false,
                    'external_message_id' => null,
                    'error_code' => 'META_24H_WINDOW_EXPIRED',
                    'error' => 'Messenger 24-hour messaging window has expired. Await a new inbound message from this user.',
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
        $pageId = trim((string) ($integration['external_account_id'] ?? ($creds['page_id'] ?? ($config['page_id'] ?? ''))));
        $recipientPsid = trim((string) ($conversation['external_chat_id'] ?? ''));

        if ($pageId === '' || $pageToken === '' || $recipientPsid === '') {
            return [
                'success' => false,
                'external_message_id' => null,
                'error_code' => 'MESSENGER_CONFIG_INCOMPLETE',
                'error' => 'Missing Facebook Page ID, Page Access Token, or recipient PSID.',
                'retryable' => false,
            ];
        }

        if (str_starts_with($pageToken, 'mock_')) {
            return [
                'success' => true,
                'external_message_id' => 'fb_mock_' . bin2hex(random_bytes(8)),
                'error' => null,
                'retryable' => false,
            ];
        }

        $url = MetaOAuthService::graphUrl(rawurlencode($pageId) . '/messages');
        $chunks = self::splitTextChunks($text, 2000);
        $lastMessageId = null;

        foreach ($chunks as $chunkText) {
            $payload = json_encode([
                'recipient' => ['id' => $recipientPsid],
                'messaging_type' => 'RESPONSE',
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
            $metaSubcode = isset($err['error_subcode']) ? (int) $err['error_subcode'] : 0;
            $metaMsg = (string) ($err['message'] ?? ("Meta Graph API HTTP {$res['code']}"));

            $isTokenExpired = ($metaCode === 190 || $res['code'] === 401);
            $isWindowErr = ($metaCode === 10 && $metaSubcode === 2018278);
            $isRateLimit = ($res['code'] === 429 || $metaCode === 4 || $metaCode === 17 || $metaCode === 613);
            $isServerErr = ($res['code'] >= 500 || $res['code'] === 0);
            $isPermanent = $isTokenExpired
                || $isWindowErr
                || in_array($metaCode, self::PERMANENT_META_ERROR_CODES, true)
                || ($res['code'] >= 400 && $res['code'] < 500 && !$isRateLimit);

            return [
                'success' => false,
                'external_message_id' => $lastMessageId,
                'error_code' => $isTokenExpired
                    ? 'META_TOKEN_EXPIRED'
                    : ($isWindowErr ? 'META_24H_WINDOW_EXPIRED' : ($metaCode > 0 ? "META_ERR_{$metaCode}" : "HTTP_{$res['code']}")),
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
     * Split long replies cleanly under Meta Messenger's 2,000-character limit.
     *
     * @return array<int, string>
     */
    private static function splitTextChunks(string $text, int $maxLen = 2000): array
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

    /**
     * Extract Messenger delivery confirmation receipts (`entry[].messaging[].delivery.mids[]`).
     *
     * @return array<int, array{page_id:string, mids:array<int, string>, watermark:int}>
     */
    public static function parseDeliveryConfirmations(array $payload): array
    {
        if (($payload['object'] ?? '') !== 'page' || empty($payload['entry']) || !is_array($payload['entry'])) {
            return [];
        }

        $confirmations = [];
        foreach ($payload['entry'] as $entry) {
            if (!is_array($entry) || empty($entry['messaging']) || !is_array($entry['messaging'])) {
                continue;
            }
            $entryPageId = trim((string) ($entry['id'] ?? ''));
            foreach ($entry['messaging'] as $event) {
                if (!is_array($event) || empty($event['delivery']) || !is_array($event['delivery'])) {
                    continue;
                }
                $pageId = $entryPageId !== ''
                    ? $entryPageId
                    : trim((string) ($event['recipient']['id'] ?? ''));
                $mids = is_array($event['delivery']['mids'] ?? null)
                    ? array_values(array_filter(array_map('strval', $event['delivery']['mids']), static fn (string $m): bool => trim($m) !== ''))
                    : [];
                if ($pageId === '' || empty($mids)) {
                    continue;
                }
                $confirmations[] = [
                    'page_id' => $pageId,
                    'mids' => $mids,
                    'watermark' => (int) ($event['delivery']['watermark'] ?? 0),
                ];
            }
        }
        return $confirmations;
    }
}
