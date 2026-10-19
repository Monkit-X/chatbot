<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Database;
use OllamaService;
use PDO;
use RAGService;
use Throwable;

require_once __DIR__ . '/OllamaService.php';
require_once __DIR__ . '/RAGService.php';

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
     * Register webhook URL with Telegram API.
     */
    public static function setWebhook(string $botToken, string $webhookUrl): bool
    {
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
     * Handle incoming Telegram message with full AI RAG pipeline and reply.
     */
    public static function handleUpdate(array $parsedMessage, ?string $botToken = null): array
    {
        $pdo = Database::getConnection();

        // 1. Resolve bot mapped to this Telegram bot token
        if ($botToken !== null && $botToken !== '') {
            $stmt = $pdo->prepare(
                'SELECT ci.bot_id, ci.organization_id, ci.credentials, b.name AS bot_name, b.system_prompt, b.model
                 FROM channel_integrations ci
                 INNER JOIN bots b ON b.id = ci.bot_id
                 WHERE ci.channel_type = "telegram"
                   AND ci.status = "active"
                   AND JSON_UNQUOTE(JSON_EXTRACT(ci.credentials, "$.bot_token")) = ?
                 LIMIT 1'
            );
            $stmt->execute([$botToken]);
        } else {
            $stmt = $pdo->prepare(
                'SELECT ci.bot_id, ci.organization_id, ci.credentials, b.name AS bot_name, b.system_prompt, b.model
                 FROM channel_integrations ci
                 INNER JOIN bots b ON b.id = ci.bot_id
                 WHERE ci.channel_type = "telegram"
                   AND ci.status = "active"
                 ORDER BY ci.id DESC
                 LIMIT 1'
            );
            $stmt->execute();
        }

        $integration = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$integration) {
            return [
                'success' => false,
                'error' => 'No active chatbot mapped to this Telegram bot integration.'
            ];
        }

        $botId = (int) $integration['bot_id'];
        $creds = json_decode((string) $integration['credentials'], true) ?: [];
        $activeToken = $botToken ?: (string) ($creds['bot_token'] ?? '');
        $systemPrompt = (string) ($integration['system_prompt'] ?? 'You are a helpful customer assistant.');
        $botModel = (string) ($integration['model'] ?? 'qwen3:1.7b');

        // 2. Fetch RAG context
        $ragContext = '';
        try {
            $rag = new RAGService();
            $ragContext = $rag->getContext($parsedMessage['text'], $botId, 3, 0.35);
        } catch (Throwable $e) {
            error_log('Telegram RAG Context error: ' . $e->getMessage());
        }

        if ($ragContext !== '') {
            $systemPrompt .= "\n\nKnowledge Base Information:\n" . $ragContext;
        }

        // 3. Generate AI response
        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => $parsedMessage['text']]
        ];

        $ollama = new OllamaService($botModel);
        $replyText = $ollama->chat($messages);

        // 4. Send reply via Telegram API if token exists
        $sent = false;
        if ($activeToken !== '') {
            $sent = self::sendMessage(
                $activeToken,
                $parsedMessage['chat_id'],
                $replyText
            );
        }

        // 5. Record conversation in database
        try {
            $convStmt = $pdo->prepare(
                'INSERT INTO conversations (bot_id, session_id, channel, status)
                 VALUES (?, ?, "telegram", "active")
                 ON DUPLICATE KEY UPDATE updated_at = NOW()'
            );
            $sessionId = 'tg_' . $parsedMessage['chat_id'];
            $convStmt->execute([$botId, $sessionId]);
        } catch (Throwable $e) {
            error_log('Telegram conversation record error: ' . $e->getMessage());
        }

        return [
            'success' => true,
            'bot_id' => $botId,
            'chat_id' => $parsedMessage['chat_id'],
            'reply' => $replyText,
            'sent' => $sent
        ];
    }
}
