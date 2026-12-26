<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Database;
use App\Services\Channels\ChannelErrorSanitizer;
use App\Services\Channels\ChannelIntegrationService;
use App\Services\Channels\ChannelPipelineService;
use App\Services\Channels\InboundChannelMessage;
use PDO;

class WhatsAppService
{
    /** @var callable|null */
    private static $httpTransport = null;

    /**
     * Inject a mock HTTP transport for automated tests (`function(string $method, string $url, array $meta = []): array{code:int, body:string, error?:string}`).
     */
    public static function setHttpTransport(?callable $transport): void
    {
        self::$httpTransport = $transport;
    }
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
        $res = self::sendMessageWithResult($phoneNumberId, $accessToken, $recipientPhone, $text);
        return !empty($res['success']);
    }

    /**
     * Send outgoing WhatsApp message and return structured status + external message ID + retry classification.
     *
     * @return array{success:bool, external_message_id:?string, error:?string, retryable:bool, mark_token_expired?:bool, retry_after?:?int, http_code?:int}
     */
    public static function sendMessageWithResult(
        string $phoneNumberId,
        string $accessToken,
        string $recipientPhone,
        string $text
    ): array {
        // Mock provider testing support (bypassed when an explicit HTTP test transport is injected)
        if (
            self::$httpTransport === null
            && (str_starts_with($accessToken, 'mock_') || str_starts_with($accessToken, 'test_') || getenv('APP_ENV') === 'testing_mock')
        ) {
            return [
                'success' => true,
                'external_message_id' => 'wa_mock_' . bin2hex(random_bytes(8)),
                'error' => null,
                'retryable' => false,
                'http_code' => 200,
            ];
        }

        $url = 'https://graph.facebook.com/v21.0/' . rawurlencode($phoneNumberId) . '/messages';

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
        $bodyJson = json_encode($payload) ?: '{}';

        if (self::$httpTransport !== null) {
            $tRes = (self::$httpTransport)('POST', $url, ['body' => $bodyJson]);
            $httpCode = (int) ($tRes['code'] ?? 0);
            $response = (string) ($tRes['body'] ?? '');
            $curlErr = (string) ($tRes['error'] ?? '');
        } else {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $bodyJson,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    "Authorization: Bearer {$accessToken}"
                ],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15
            ]);

            $rawResp = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = $rawResp === false ? (string) curl_error($ch) : '';
            $response = $rawResp === false ? '' : (string) $rawResp;
            curl_close($ch);
        }

        $decoded = $response !== '' ? json_decode($response, true) : null;
        if ($httpCode >= 200 && $httpCode < 300) {
            $extId = is_array($decoded) && !empty($decoded['messages'][0]['id'])
                ? (string) $decoded['messages'][0]['id']
                : null;
            return [
                'success' => true,
                'external_message_id' => $extId,
                'error' => null,
                'retryable' => false,
                'http_code' => $httpCode,
            ];
        }

        $err = is_array($decoded['error'] ?? null) ? $decoded['error'] : [];
        $metaCode = isset($err['code']) ? (int) $err['code'] : 0;
        $rawErrMsg = (string) ($err['message'] ?? ($curlErr !== '' ? $curlErr : "WhatsApp Graph API HTTP {$httpCode}"));
        $safeErr = ChannelErrorSanitizer::sanitize($rawErrMsg, [$accessToken], 500);
        if ($safeErr === '') {
            $safeErr = 'WhatsApp Graph API send failed.';
        }

        $isTokenExpired = ($metaCode === 190 || $httpCode === 401);
        $isRateLimit = ($httpCode === 429 || in_array($metaCode, [4, 17, 613, 130429, 131048, 131056], true));
        $isServerOrNet = ($httpCode >= 500 || $httpCode === 0);
        $isPermanent = $isTokenExpired || ($httpCode >= 400 && $httpCode < 500 && !$isRateLimit);

        return [
            'success' => false,
            'external_message_id' => null,
            'error' => $safeErr,
            'retryable' => (!$isPermanent && ($isRateLimit || $isServerOrNet)),
            'mark_token_expired' => $isTokenExpired,
            'http_code' => $httpCode,
        ];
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
