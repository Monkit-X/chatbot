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
        // Mock provider testing support
        if (str_starts_with($accessToken, 'mock_') || str_starts_with($accessToken, 'test_') || getenv('APP_ENV') === 'testing_mock') {
            return true;
        }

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

        $creds = json_decode((string) $integration['credentials'], true) ?: [];
        $creds = CryptoService::decryptFields($creds, ['access_token', 'verify_token', 'app_secret']);
        $accessToken = (string) ($creds['access_token'] ?? '');
        $systemPrompt = (string) ($integration['system_prompt'] ?? 'You are a helpful customer assistant.');
        $botModel = (string) ($integration['model'] ?? 'qwen3:1.7b');

        // 2. Contact deduplication & lookup
        $senderName = !empty($parsedMessage['sender_name']) ? $parsedMessage['sender_name'] : 'WhatsApp User';
        $contactId = ContactService::findOrCreateContact(
            $pdo,
            $organizationId,
            $senderName,
            null,
            $parsedMessage['from'],
            'whatsapp',
            ['whatsapp_phone_number_id' => $parsedMessage['phone_number_id']]
        );

        // 3. Conversation lookup or creation
        $sessionId = 'wa_' . $parsedMessage['from'];
        $cStmt = $pdo->prepare('SELECT id, status FROM conversations WHERE bot_id = ? AND session_id = ? LIMIT 1');
        $cStmt->execute([$botId, $sessionId]);
        $convo = $cStmt->fetch(PDO::FETCH_ASSOC);

        if ($convo) {
            $conversationId = (int) $convo['id'];
            $convoStatus = (string) $convo['status'];
            $updC = $pdo->prepare('UPDATE conversations SET contact_id = COALESCE(contact_id, ?), updated_at = CURRENT_TIMESTAMP WHERE id = ?');
            $updC->execute([$contactId, $conversationId]);
        } else {
            $title = $senderName . ' (WhatsApp)';
            $insC = $pdo->prepare(
                'INSERT INTO conversations (bot_id, channel, session_id, external_chat_id, contact_id, title, status)
                 VALUES (?, "whatsapp", ?, ?, ?, ?, "open")'
            );
            $insC->execute([$botId, $sessionId, $parsedMessage['from'], $contactId, $title]);
            $conversationId = (int) $pdo->lastInsertId();
            $convoStatus = 'open';

            WebhookService::dispatch('conversation.created', [
                'conversation_id' => $conversationId,
                'channel' => 'whatsapp',
                'bot_id' => $botId,
                'contact_id' => $contactId,
                'created_at' => gmdate('Y-m-d\TH:i:s\Z')
            ], $organizationId);
        }

        // 4. Record user message
        $mStmt = $pdo->prepare('INSERT INTO messages (conversation_id, role, content, is_human) VALUES (?, "user", ?, 0)');
        $mStmt->execute([$conversationId, $parsedMessage['text']]);
        $userMsgId = (int) $pdo->lastInsertId();

        WebhookService::dispatch('message.received', [
            'message_id' => $userMsgId,
            'conversation_id' => $conversationId,
            'channel' => 'whatsapp',
            'content' => $parsedMessage['text'],
            'sender' => $parsedMessage['from'],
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

        // 6. Fetch RAG context & generate AI response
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

        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => $parsedMessage['text']]
        ];

        $ollama = new OllamaService($botModel);
        $replyText = $ollama->chat($messages, null, [], [
            'bot_id' => $botId,
            'conversation_id' => (int) $conversationId,
            'request_source' => 'whatsapp',
        ]);

        // 7. Save assistant reply in messages
        $aStmt = $pdo->prepare('INSERT INTO messages (conversation_id, role, content, is_human) VALUES (?, "assistant", ?, 0)');
        $aStmt->execute([$conversationId, $replyText]);
        $aiMsgId = (int) $pdo->lastInsertId();

        // 8. Send reply via WhatsApp Cloud API
        $sent = false;
        if ($accessToken !== '') {
            $sent = self::sendMessage(
                $parsedMessage['phone_number_id'],
                $accessToken,
                $parsedMessage['from'],
                $replyText
            );
        }

        WebhookService::dispatch('message.sent', [
            'message_id' => $aiMsgId,
            'conversation_id' => $conversationId,
            'channel' => 'whatsapp',
            'content' => $replyText,
            'recipient' => $parsedMessage['from'],
            'created_at' => gmdate('Y-m-d\TH:i:s\Z')
        ], $organizationId);

        return [
            'success' => true,
            'bot_id' => $botId,
            'conversation_id' => $conversationId,
            'contact_id' => $contactId,
            'from' => $parsedMessage['from'],
            'reply' => $replyText,
            'sent' => $sent
        ];
    }
}
