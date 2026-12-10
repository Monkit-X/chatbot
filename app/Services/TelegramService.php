<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Database;
use App\Security\CryptoService;
use App\Services\ContactService;
use App\Services\SubscriptionEntitlementService;
use App\Services\WebhookService;
use OllamaService;
use PDO;
use RAGService;
use Throwable;

require_once __DIR__ . '/OllamaService.php';
require_once __DIR__ . '/RAGService.php';
require_once __DIR__ . '/ContactService.php';
require_once __DIR__ . '/WebhookService.php';

class TelegramService
{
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
        // Mock provider testing support
        if (str_starts_with($botToken, 'mock_') || str_starts_with($botToken, 'test_') || getenv('APP_ENV') === 'testing_mock') {
            return true;
        }

        $url = "https://api.telegram.org/bot{$botToken}/sendMessage";

        $payload = [
            'chat_id' => $chatId,
            'text' => $text
        ];

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return $httpCode >= 200 && $httpCode < 300;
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
     * Register webhook URL with Telegram API.
     */
    public static function setWebhook(string $botToken, string $webhookUrl): bool
    {
        if (str_starts_with($botToken, 'mock_') || str_starts_with($botToken, 'test_')) {
            return true;
        }

        $url = "https://api.telegram.org/bot{$botToken}/setWebhook?url=" . urlencode($webhookUrl);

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
            return !empty($data['ok']);
        }

        return false;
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
     * Handle incoming Telegram message with full AI RAG pipeline and reply.
     */
    public static function handleUpdate(array $parsedMessage, ?string $botToken = null): array
    {
        $pdo = Database::getConnection();

        // 1. Resolve bot mapped to this Telegram bot token or secret token (supporting encrypted secrets)
        if ($botToken === null || trim($botToken) === '') {
            return [
                'success' => false,
                'error' => 'Authentication token required.'
            ];
        }

        $cleanToken = trim($botToken);
        $stmt = $pdo->query(
            'SELECT ci.bot_id, ci.organization_id, ci.credentials, ci.webhook_secret, b.name AS bot_name, b.system_prompt, b.model, b.language, b.kb_only_mode, b.welcome_message
             FROM channel_integrations ci
             INNER JOIN bots b ON b.id = ci.bot_id
             WHERE ci.channel_type = "telegram"
               AND ci.status = "active"'
        );
        $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $integration = null;
        $decryptedCreds = [];
        foreach ($candidates as $row) {
            $rowCreds = json_decode((string) $row['credentials'], true) ?: [];
            $rowCreds = CryptoService::decryptFields($rowCreds, ['bot_token', 'secret_token', 'verify_token']);
            $rowWebhookSecret = (string) (CryptoService::decryptValue($row['webhook_secret'] ?? null) ?? '');

            $storedBotToken = (string) ($rowCreds['bot_token'] ?? '');
            $storedSecretToken = (string) ($rowCreds['secret_token'] ?? '');

            $matches = ($storedSecretToken !== '' && hash_equals($storedSecretToken, $cleanToken))
                || ($rowWebhookSecret !== '' && hash_equals($rowWebhookSecret, $cleanToken))
                || ($storedBotToken !== '' && hash_equals($storedBotToken, $cleanToken));

            if ($matches) {
                $integration = $row;
                $decryptedCreds = $rowCreds;
                break;
            }
        }

        if (!$integration) {
            return [
                'success' => false,
                'error' => 'No active chatbot mapped to this Telegram bot integration.'
            ];
        }

        $botId = (int) $integration['bot_id'];
        $organizationId = (int) $integration['organization_id'];

        $quotaCheck = SubscriptionEntitlementService::canSendMessage($pdo, $organizationId);
        if (empty($quotaCheck['allowed'])) {
            return [
                'success' => false,
                'blocked' => true,
                'code' => $quotaCheck['code'] ?? 'QUOTA_EXCEEDED',
                'error' => $quotaCheck['reason'] ?? 'Subscription inactive or monthly message quota reached.'
            ];
        }

        $creds = $decryptedCreds;
        $activeToken = (string) ($creds['bot_token'] ?? $cleanToken);
        $systemPrompt = (string) ($integration['system_prompt'] ?? 'You are a helpful customer assistant.');
        $botModel = (string) ($integration['model'] ?? 'qwen3:1.7b');

        // 2. Contact deduplication & lookup
        $senderName = !empty($parsedMessage['sender_name']) ? $parsedMessage['sender_name'] : ($parsedMessage['username'] ?: 'Telegram User');
        $contactId = ContactService::findOrCreateContact(
            $pdo,
            $organizationId,
            $senderName,
            null,
            null,
            'telegram',
            [
                'telegram_chat_id' => $parsedMessage['chat_id'],
                'telegram_username' => $parsedMessage['username'] ?? null
            ]
        );

        // 3. Conversation lookup or creation
        $sessionId = 'tg_' . $parsedMessage['chat_id'];
        $cStmt = $pdo->prepare('SELECT id, status FROM conversations WHERE bot_id = ? AND session_id = ? AND deleted_at IS NULL LIMIT 1');
        $cStmt->execute([$botId, $sessionId]);
        $convo = $cStmt->fetch(PDO::FETCH_ASSOC);

        if ($convo) {
            $conversationId = (int) $convo['id'];
            $convoStatus = (string) $convo['status'];
            $updC = $pdo->prepare('UPDATE conversations SET contact_id = COALESCE(contact_id, ?), is_read = 0, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
            $updC->execute([$contactId, $conversationId]);
        } else {
            $title = $senderName . ' (Telegram)';
            $insC = $pdo->prepare(
                'INSERT INTO conversations (bot_id, channel, session_id, external_chat_id, contact_id, title, status, is_read)
                 VALUES (?, "telegram", ?, ?, ?, ?, "open", 0)'
            );
            $insC->execute([$botId, $sessionId, $parsedMessage['chat_id'], $contactId, $title]);
            $conversationId = (int) $pdo->lastInsertId();
            $convoStatus = 'open';

            WebhookService::dispatch('conversation.created', [
                'conversation_id' => $conversationId,
                'channel' => 'telegram',
                'bot_id' => $botId,
                'contact_id' => $contactId,
                'created_at' => gmdate('Y-m-d\TH:i:s\Z')
            ], $organizationId);
        }

        // 4. Record user message
        $mStmt = $pdo->prepare('INSERT INTO messages (conversation_id, role, content, is_human) VALUES (?, "user", ?, 0)');
        $mStmt->execute([$conversationId, $parsedMessage['text']]);
        $userMsgId = (int) $pdo->lastInsertId();
        $pdo->prepare('UPDATE conversations SET is_read = 0, updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$conversationId]);

        WebhookService::dispatch('message.received', [
            'message_id' => $userMsgId,
            'conversation_id' => $conversationId,
            'channel' => 'telegram',
            'content' => $parsedMessage['text'],
            'sender' => $parsedMessage['chat_id'],
            'created_at' => gmdate('Y-m-d\TH:i:s\Z')
        ], $organizationId);

        // 5. PHASE 5 HUMAN HANDOVER RULE:
        // If conversation is in 'human' status, AI is strictly blocked!
        if ($convoStatus === 'human') {
            return [
                'success' => true,
                'bot_id' => $botId,
                'conversation_id' => $conversationId,
                'contact_id' => $contactId,
                'mode' => 'human',
                'ai_response_generated' => false,
                'waiting_for_agent' => true
            ];
        }

        // 6. Load memory, fetch RAG context & generate centralized AI response
        $kbOnlyMode = isset($integration['kb_only_mode'])
            ? ((int) $integration['kb_only_mode'] === 1)
            : SystemSettingsService::getBoolean('kb_only_mode', true);

        $smalltalk = PromptBuilder::matchPureSmalltalk($parsedMessage['text'], $integration);
        if ($smalltalk !== null) {
            $replyText = $smalltalk['reply'];
        } else {
            $memory = ConversationMemoryService::loadForTurn(
                $pdo,
                $organizationId,
                $botId,
                (int) $conversationId,
                $userMsgId,
                $parsedMessage['text']
            );
            $ragContext = '';
            $retrievedDocs = [];
            $ragDiag = ['had_error' => false, 'has_indexed_docs' => false, 'has_pending_docs' => false];
            $ragMeta = ['cache_hit' => false, 'cache_layer' => 'none', 'overlap_chars_removed' => 0];
            try {
                $rag = new RAGService();
                $ragDiag = $rag->retrieveWithDiagnostics($parsedMessage['text'], $botId, null, $organizationId, $memory['recent_history']);
                $retrievedDocs = $ragDiag['documents'] ?? [];
                $ragContext = $rag->buildContext($retrievedDocs);
                $ragMeta = $rag->getLastMeta();
            } catch (Throwable $e) {
                error_log('Telegram RAG Context error: ' . $e->getMessage());
                $ragDiag['had_error'] = true;
            }

            if ($kbOnlyMode && !$ragDiag['had_error'] && $ragContext === '' && $ragDiag['has_indexed_docs']) {
                $replyText = "I couldn't find this information in the provided Knowledge Base.";
            } else {
                $built = PromptBuilder::build([
                    'bot' => $integration,
                    'user_message' => $parsedMessage['text'],
                    'history' => $memory['recent_history'],
                    'summary' => $memory['summary'],
                    'rag_context' => $ragContext,
                    'rag_docs' => $retrievedDocs,
                    'kb_only_mode' => $kbOnlyMode,
                    'channel' => 'telegram',
                ]);
                $overlapSaved = (int) ceil(((int) ($ragMeta['overlap_chars_removed'] ?? 0)) / 3.5);
                $cacheHit = !empty($ragMeta['cache_hit']) || !empty($memory['cache_hit']);
                $cacheLayer = !empty($ragMeta['cache_hit'])
                    ? (string) ($ragMeta['cache_layer'] ?? 'redis_rag')
                    : (!empty($memory['cache_hit']) ? (string) ($memory['cache_layer'] ?? 'redis_summary') : 'miss');

                $ollama = new OllamaService($botModel);
                $replyText = $ollama->chat($built['messages'], null, $built['options'], array_merge($built['components'], [
                    'organization_id' => $organizationId,
                    'bot_id' => $botId,
                    'conversation_id' => (int) $conversationId,
                    'request_source' => 'telegram',
                    'cache_hit' => $cacheHit ? 1 : 0,
                    'cache_layer' => $cacheLayer,
                    'estimated_tokens_saved' => max(0, $overlapSaved + ((int) ($memory['filtered_out_count'] ?? 0) * 16)),
                    'component_tokens_estimated' => 1,
                ]));
            }
        }

        // 7. Save assistant reply in messages
        $aStmt = $pdo->prepare('INSERT INTO messages (conversation_id, role, content, is_human) VALUES (?, "assistant", ?, 0)');
        $aStmt->execute([$conversationId, $replyText]);
        $aiMsgId = (int) $pdo->lastInsertId();

        // 8. Send reply via Telegram Bot API
        $sent = false;
        if ($activeToken !== '') {
            $sent = self::sendMessage(
                $activeToken,
                $parsedMessage['chat_id'],
                $replyText
            );
        }

        WebhookService::dispatch('message.sent', [
            'message_id' => $aiMsgId,
            'conversation_id' => $conversationId,
            'channel' => 'telegram',
            'content' => $replyText,
            'recipient' => $parsedMessage['chat_id'],
            'created_at' => gmdate('Y-m-d\TH:i:s\Z')
        ], $organizationId);

        return [
            'success' => true,
            'bot_id' => $botId,
            'conversation_id' => $conversationId,
            'contact_id' => $contactId,
            'chat_id' => $parsedMessage['chat_id'],
            'reply' => $replyText,
            'sent' => $sent
        ];
    }
}
