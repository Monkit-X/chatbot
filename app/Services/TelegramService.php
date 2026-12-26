<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Database;
use App\Security\CryptoService;
use App\Services\Channels\ChannelErrorSanitizer;
use App\Services\Channels\ChannelIntegrationService;
use App\Services\Channels\ChannelPipelineService;
use App\Services\Channels\InboundChannelMessage;
use PDO;

class TelegramService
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
     * Parse incoming Telegram webhook update.
     */
    public static function parseUpdate(array $payload): ?array
    {
        $message = $payload['message'] ?? ($payload['channel_post'] ?? null);
        if (!is_array($message) || empty($message['text'])) {
            return null;
        }

        $chat = $message['chat'] ?? [];
        $from = $message['from'] ?? [];

        return [
            'update_id' => (int) ($payload['update_id'] ?? 0),
            'message_id' => (int) ($message['message_id'] ?? 0),
            'chat_id' => (string) ($chat['id'] ?? ''),
            'from_id' => (string) ($from['id'] ?? ''),
            'text' => trim((string) ($message['text'] ?? '')),
            'sender_name' => trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? '')),
            'username' => (string) ($from['username'] ?? '')
        ];
    }

    /**
     * Send outgoing message to Telegram chat via Bot API.
     */
    public static function sendMessage(
        string $botToken,
        string|int $chatId,
        string $text
    ): bool {
        $res = self::sendMessageWithResult($botToken, $chatId, $text);
        return !empty($res['success']);
    }

    /**
     * Send outgoing message via Telegram Bot API with external message ID & retryability details.
     *
     * @return array{success:bool, external_message_id:?string, error:?string, retryable:bool, http_code?:int}
     */
    public static function sendMessageWithResult(
        string $botToken,
        string|int $chatId,
        string $text
    ): array {
        $cleanToken = trim($botToken);

        // Mock provider testing support (bypassed when an explicit HTTP test transport is injected)
        if (
            self::$httpTransport === null
            && (str_starts_with($cleanToken, 'mock_') || str_starts_with($cleanToken, 'test_') || getenv('APP_ENV') === 'testing_mock')
        ) {
            return [
                'success' => true,
                'external_message_id' => 'tg_mock_' . bin2hex(random_bytes(8)),
                'error' => null,
                'retryable' => false,
                'http_code' => 200,
            ];
        }

        $url = "https://api.telegram.org/bot{$cleanToken}/sendMessage";
        $bodyJson = json_encode([
            'chat_id' => $chatId,
            'text' => $text
        ]) ?: '{}';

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
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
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
        if ($httpCode >= 200 && $httpCode < 300 && (!is_array($decoded) || !array_key_exists('ok', $decoded) || !empty($decoded['ok']))) {
            $extId = is_array($decoded) && !empty($decoded['result']['message_id'])
                ? (string) $decoded['result']['message_id']
                : null;
            return [
                'success' => true,
                'external_message_id' => $extId,
                'error' => null,
                'retryable' => false,
                'http_code' => $httpCode,
            ];
        }

        $rawErr = is_array($decoded) && !empty($decoded['description'])
            ? (string) $decoded['description']
            : ($curlErr !== '' ? $curlErr : "Telegram Bot API HTTP {$httpCode}");
        $safeErr = ChannelErrorSanitizer::sanitize($rawErr, [$cleanToken], 500);
        if ($safeErr === '') {
            $safeErr = 'Telegram Bot API sendMessage failed.';
        }

        $isRateLimit = ($httpCode === 429);
        $isServerOrNet = ($httpCode >= 500 || $httpCode === 0);
        $isPermanent = ($httpCode >= 400 && $httpCode < 500 && !$isRateLimit);

        return [
            'success' => false,
            'external_message_id' => null,
            'error' => $safeErr,
            'retryable' => (!$isPermanent && ($isRateLimit || $isServerOrNet)),
            'http_code' => $httpCode,
        ];
    }

    /**
     * Validate bot token and fetch bot details via getMe.
     */
    public static function getMe(string $botToken): ?array
    {
        if (str_starts_with($botToken, 'mock_') || str_starts_with($botToken, 'test_')) {
            return [
                'ok' => true,
                'result' => [
                    'id' => 123456789,
                    'is_bot' => true,
                    'first_name' => 'MonkIT Test Bot',
                    'username' => 'monkit_test_bot'
                ]
            ];
        }

        $url = "https://api.telegram.org/bot{$botToken}/getMe";
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10
        ]);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode >= 200 && $httpCode < 300 && $response) {
            $data = json_decode((string) $response, true);
            return !empty($data['ok']) ? $data : null;
        }

        return null;
    }

    /**
     * Register webhook URL with Telegram API (boolean wrapper).
     */
    public static function setWebhook(string $botToken, string $webhookUrl): bool
    {
        $res = self::setWebhookDetailed($botToken, $webhookUrl);
        return !empty($res['ok']);
    }

    /**
     * Register webhook URL with Telegram Bot API and return structured status + scrubbed description.
     *
     * @return array{ok:bool, http_code:int, error_code:?int, description:string, webhook_url:string, mocked:bool}
     */
    public static function setWebhookDetailed(string $botToken, string $webhookUrl, ?string $secretToken = null): array
    {
        $cleanToken = trim($botToken);
        $cleanWebhookUrl = trim($webhookUrl);
        $scrub = static function (string $text) use ($cleanToken): string {
            if ($cleanToken === '') {
                return $text;
            }
            return str_replace([$cleanToken, urlencode($cleanToken)], '[REDACTED]', $text);
        };

        if ($cleanToken === '' || $cleanWebhookUrl === '') {
            return [
                'ok' => false,
                'http_code' => 422,
                'error_code' => 422,
                'description' => 'Telegram Bot Token and webhook URL are required.',
                'webhook_url' => $cleanWebhookUrl,
                'mocked' => false,
            ];
        }

        $query = ['url' => $cleanWebhookUrl];
        if ($secretToken !== null && $secretToken !== '' && preg_match('/^[A-Za-z0-9_-]{1,256}$/', $secretToken)) {
            $query['secret_token'] = $secretToken;
        }
        $url = "https://api.telegram.org/bot{$cleanToken}/setWebhook?" . http_build_query($query);

        if (self::$httpTransport === null && (str_starts_with($cleanToken, 'mock_') || str_starts_with($cleanToken, 'test_'))) {
            error_log("Telegram setWebhook succeeded: webhook_url={$cleanWebhookUrl} mocked=true");
            return [
                'ok' => true,
                'http_code' => 200,
                'error_code' => null,
                'description' => 'Webhook registered (mock)',
                'webhook_url' => $cleanWebhookUrl,
                'mocked' => true,
            ];
        }

        if (self::$httpTransport !== null) {
            $transportRes = (self::$httpTransport)('GET', $url, [
                'webhook_url' => $cleanWebhookUrl,
                'has_secret_token' => isset($query['secret_token']),
            ]);
            $httpCode = (int) ($transportRes['code'] ?? 0);
            $response = (string) ($transportRes['body'] ?? '');
            $curlErr = (string) ($transportRes['error'] ?? '');
            $mocked = true;
        } else {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15,
            ]);
            $rawResp = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = $rawResp === false ? (string) curl_error($ch) : '';
            $response = $rawResp === false ? '' : (string) $rawResp;
            curl_close($ch);
            $mocked = false;
        }

        $data = $response !== '' ? json_decode($response, true) : null;
        $ok = ($httpCode >= 200 && $httpCode < 300) && is_array($data) && !empty($data['ok']);
        $errorCode = is_array($data) && isset($data['error_code']) ? (int) $data['error_code'] : ($ok ? null : ($httpCode > 0 ? $httpCode : null));

        if ($ok) {
            $desc = $scrub((string) ($data['description'] ?? 'Webhook was set'));
            error_log("Telegram setWebhook succeeded: webhook_url={$cleanWebhookUrl} mocked=" . ($mocked ? 'true' : 'false') . " desc={$desc}");
            return [
                'ok' => true,
                'http_code' => $httpCode,
                'error_code' => null,
                'description' => $desc,
                'webhook_url' => $cleanWebhookUrl,
                'mocked' => $mocked,
            ];
        }

        $rawDesc = '';
        if (is_array($data) && !empty($data['description'])) {
            $rawDesc = (string) $data['description'];
        } elseif ($curlErr !== '') {
            $rawDesc = 'Transport error: ' . $curlErr;
        } elseif ($httpCode > 0) {
            $rawDesc = "Telegram API returned HTTP {$httpCode}.";
        } else {
            $rawDesc = 'Failed to reach Telegram Bot API.';
        }

        $safeDesc = $scrub($rawDesc);
        error_log("Telegram setWebhook failed: webhook_url={$cleanWebhookUrl} http={$httpCode} err_code=" . ($errorCode ?? 'none') . " desc={$safeDesc}");

        return [
            'ok' => false,
            'http_code' => $httpCode,
            'error_code' => $errorCode,
            'description' => $safeDesc,
            'webhook_url' => $cleanWebhookUrl,
            'mocked' => $mocked,
        ];
    }

    /**
     * Get webhook info from Telegram.
     */
    public static function getWebhookInfo(string $botToken): ?array
    {
        if (str_starts_with($botToken, 'mock_') || str_starts_with($botToken, 'test_')) {
            return [
                'ok' => true,
                'result' => [
                    'url' => 'https://api.monk-it.ai/api/channels/telegram/webhook.php',
                    'has_custom_certificate' => false,
                    'pending_update_count' => 0
                ]
            ];
        }

        $url = "https://api.telegram.org/bot{$botToken}/getWebhookInfo";
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10
        ]);
        $response = curl_exec($ch);
        curl_close($ch);

        if ($response) {
            $data = json_decode((string) $response, true);
            return !empty($data['ok']) ? $data : null;
        }

        return null;
    }

    /**
     * Resolve active Telegram integration strictly by webhook secret token
     * (`credentials.secret_token` or `channel_integrations.webhook_secret`) using constant-time comparison.
     * Never accepts `bot_token` for inbound HTTP webhook authentication.
     *
     * @return array<string, mixed>|null
     */
    public static function resolveIntegrationBySecretToken(PDO $pdo, string $rawSecretToken): ?array
    {
        $cleanToken = trim($rawSecretToken);
        if ($cleanToken === '') {
            return null;
        }

        $stmt = $pdo->query(
            'SELECT ci.*, b.name AS bot_name, b.system_prompt, b.model, b.language, b.kb_only_mode, b.welcome_message
             FROM channel_integrations ci
             INNER JOIN bots b ON b.id = ci.bot_id AND b.organization_id = ci.organization_id
             WHERE ci.channel_type = "telegram"
               AND ci.status = "active"'
        );
        $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($candidates as $row) {
            $hydrated = ChannelIntegrationService::hydrateCredentials($row, 'telegram');
            $rowCreds = $hydrated['credentials_decrypted'];
            $rowWebhookSecret = (string) ($hydrated['webhook_secret_decrypted'] ?? '');
            $storedSecretToken = (string) ($rowCreds['secret_token'] ?? '');

            $matches = ($storedSecretToken !== '' && hash_equals($storedSecretToken, $cleanToken))
                || ($rowWebhookSecret !== '' && hash_equals($rowWebhookSecret, $cleanToken));

            if ($matches) {
                return $hydrated;
            }
        }

        return null;
    }

    /**
     * Resolve active Telegram integration row by webhook secret token or legacy internal bot token helper.
     * Note: HTTP webhooks MUST call `resolveIntegrationBySecretToken()` directly.
     *
     * @return array<string, mixed>|null
     */
    public static function resolveIntegrationByToken(PDO $pdo, string $rawToken): ?array
    {
        $bySecret = self::resolveIntegrationBySecretToken($pdo, $rawToken);
        if ($bySecret !== null) {
            return $bySecret;
        }

        $cleanToken = trim($rawToken);
        if ($cleanToken === '') {
            return null;
        }

        $stmt = $pdo->query(
            'SELECT ci.*, b.name AS bot_name, b.system_prompt, b.model, b.language, b.kb_only_mode, b.welcome_message
             FROM channel_integrations ci
             INNER JOIN bots b ON b.id = ci.bot_id AND b.organization_id = ci.organization_id
             WHERE ci.channel_type = "telegram"
               AND ci.status = "active"'
        );
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $hydrated = ChannelIntegrationService::hydrateCredentials($row, 'telegram');
            $storedBotToken = (string) ($hydrated['credentials_decrypted']['bot_token'] ?? '');
            if ($storedBotToken !== '' && hash_equals($storedBotToken, $cleanToken)) {
                return $hydrated;
            }
        }

        return null;
    }

    /**
     * Handle incoming Telegram message via unified ChannelPipelineService.
     */
    public static function handleUpdate(array $parsedMessage, ?string $botToken = null): array
    {
        $pdo = Database::getConnection();

        if ($botToken === null || trim($botToken) === '') {
            return [
                'success' => false,
                'error' => 'Authentication token required.'
            ];
        }

        $integration = self::resolveIntegrationByToken($pdo, $botToken);
        if (!$integration) {
            return [
                'success' => false,
                'error' => 'No active chatbot mapped to this Telegram bot integration.'
            ];
        }

        $updateId = (int) ($parsedMessage['update_id'] ?? 0);
        $msgId = (int) ($parsedMessage['message_id'] ?? 0);
        $chatId = (string) ($parsedMessage['chat_id'] ?? '');
        $username = trim((string) ($parsedMessage['username'] ?? ''));
        $senderName = trim((string) ($parsedMessage['sender_name'] ?? ''));
        if ($senderName === '') {
            $senderName = $username !== '' ? $username : 'Telegram User';
        }

        $inbound = new InboundChannelMessage(
            channelType: 'telegram',
            providerEventId: $updateId > 0 ? ('tg_upd_' . $updateId) : ('tg_msg_' . $chatId . '_' . $msgId),
            externalAccountId: (string) ($integration['external_account_id'] ?? ''),
            senderId: $chatId,
            senderName: $senderName,
            senderEmail: null,
            senderPhone: null,
            text: trim((string) ($parsedMessage['text'] ?? '')),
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
            rawPayload: $parsedMessage
        );

        return ChannelPipelineService::processInboundMessage($pdo, $inbound, $integration);
    }
}
