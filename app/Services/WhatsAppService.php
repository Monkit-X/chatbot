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
     * Handle incoming WhatsApp message with full AI RAG pipeline and reply.
     */
    public static function handleMessage(array $parsedMessage): array
    {
        $pdo = Database::getConnection();

        // 1. Find bot associated with this WhatsApp phone number ID
        $stmt = $pdo->prepare(
            'SELECT ci.bot_id, ci.organization_id, ci.credentials, b.name AS bot_name, b.system_prompt, b.model
             FROM channel_integrations ci
             INNER JOIN bots b ON b.id = ci.bot_id
             WHERE ci.channel_type = "whatsapp"
               AND ci.status = "active"
               AND JSON_UNQUOTE(JSON_EXTRACT(ci.credentials, "$.phone_number_id")) = ?
             LIMIT 1'
        );
        $stmt->execute([$parsedMessage['phone_number_id']]);
        $integration = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$integration) {
            return [
                'success' => false,
                'error' => 'No active chatbot mapped to this WhatsApp phone number ID.'
            ];
        }

        $botId = (int) $integration['bot_id'];
        $creds = json_decode((string) $integration['credentials'], true) ?: [];
        $accessToken = (string) ($creds['access_token'] ?? '');
        $systemPrompt = (string) ($integration['system_prompt'] ?? 'You are a helpful customer assistant.');
        $botModel = (string) ($integration['model'] ?? 'qwen3:1.7b');

        // 2. Fetch RAG context
        $ragContext = '';
        try {
            $rag = new RAGService();
            $ragContext = $rag->getContext($parsedMessage['text'], $botId, 3, 0.35);
        } catch (Throwable $e) {
            error_log('WhatsApp RAG Context error: ' . $e->getMessage());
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

        // 4. Send reply via WhatsApp API if access token exists
        $sent = false;
        if ($accessToken !== '') {
            $sent = self::sendMessage(
                $parsedMessage['phone_number_id'],
                $accessToken,
                $parsedMessage['from'],
                $replyText
            );
        }

        // 5. Record conversation in database
        try {
            $convStmt = $pdo->prepare(
                'INSERT INTO conversations (bot_id, session_id, channel, status)
                 VALUES (?, ?, "whatsapp", "active")
                 ON DUPLICATE KEY UPDATE updated_at = NOW()'
            );
            $sessionId = 'wa_' . $parsedMessage['from'];
            $convStmt->execute([$botId, $sessionId]);
        } catch (Throwable $e) {
            error_log('WhatsApp conversation record error: ' . $e->getMessage());
        }

        return [
            'success' => true,
            'bot_id' => $botId,
            'from' => $parsedMessage['from'],
            'reply' => $replyText,
            'sent' => $sent
        ];
    }
}
