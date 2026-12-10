<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Security\CryptoService;
use App\Services\SubscriptionEntitlementService;
use App\Services\WhatsAppService;
use App\Services\TelegramService;
use App\Services\WebhookService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('conversations.manage');

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_POST;
    }
    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

    $conversationId = isset($input['conversation_id']) ? (int) $input['conversation_id'] : 0;
    $content = trim((string) ($input['message'] ?? $input['content'] ?? ''));

    if ($conversationId <= 0 || $content === '') {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'Valid conversation_id and non-empty message are required'
        ]);
        exit;
    }

    $pdo = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();
    $userId = SaaSAuth::userId();

    // Enforce human handover entitlement
    SubscriptionEntitlementService::enforceFeatureAccess($pdo, $organizationId, 'human_handover');

    // Verify conversation belongs to this organization
    $stmt = $pdo->prepare(
        'SELECT c.id, c.bot_id, c.channel, c.external_chat_id, c.status, c.assigned_user_id, b.name as bot_name
         FROM conversations c
         INNER JOIN bots b ON b.id = c.bot_id
         WHERE c.id = ? AND b.organization_id = ? AND c.deleted_at IS NULL
         LIMIT 1'
    );
    $stmt->execute([$conversationId, $organizationId]);
    $convo = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$convo) {
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'error' => 'Conversation not found'
        ]);
        exit;
    }

    // Insert agent message
    $msgStmt = $pdo->prepare(
        'INSERT INTO messages (conversation_id, role, content, author_user_id, is_human)
         VALUES (?, "agent", ?, ?, 1)'
    );
    $msgStmt->execute([$conversationId, $content, $userId]);
    $messageId = (int) $pdo->lastInsertId();

    // If conversation was 'open', transition to 'human' since human responded
    $newStatus = ($convo['status'] === 'resolved') ? 'human' : 'human';
    $assignee = $convo['assigned_user_id'] ?: $userId;

    $updStmt = $pdo->prepare(
        'UPDATE conversations 
         SET status = ?, 
             assigned_user_id = ?, 
             is_read = 1,
             first_response_at = COALESCE(first_response_at, CURRENT_TIMESTAMP),
             human_handover_at = COALESCE(human_handover_at, CURRENT_TIMESTAMP),
             updated_at = CURRENT_TIMESTAMP 
         WHERE id = ?'
    );
    $updStmt->execute([$newStatus, $assignee, $conversationId]);

    // Channel-specific delivery
    $channel = $convo['channel'] ?? 'website';
    $deliveredExternal = false;

    if ($channel === 'whatsapp' && !empty($convo['external_chat_id'])) {
        $ciStmt = $pdo->prepare(
            'SELECT credentials FROM channel_integrations
             WHERE organization_id = ? AND bot_id = ? AND channel_type = "whatsapp" AND status = "active"
             LIMIT 1'
        );
        $ciStmt->execute([$organizationId, (int)$convo['bot_id']]);
        $ciCreds = json_decode((string) $ciStmt->fetchColumn(), true);
        if (is_array($ciCreds)) {
            $ciCreds = CryptoService::decryptFields($ciCreds, ['access_token', 'verify_token', 'app_secret']);
        }
        if ($ciCreds && !empty($ciCreds['phone_number_id']) && !empty($ciCreds['access_token'])) {
            $deliveredExternal = WhatsAppService::sendMessage(
                (string)$ciCreds['phone_number_id'],
                (string)$ciCreds['access_token'],
                (string)$convo['external_chat_id'],
                $content
            );
        }
    } elseif ($channel === 'telegram' && !empty($convo['external_chat_id'])) {
        $ciStmt = $pdo->prepare(
            'SELECT credentials FROM channel_integrations
             WHERE organization_id = ? AND bot_id = ? AND channel_type = "telegram" AND status = "active"
             LIMIT 1'
        );
        $ciStmt->execute([$organizationId, (int)$convo['bot_id']]);
        $ciCreds = json_decode((string) $ciStmt->fetchColumn(), true);
        if (is_array($ciCreds)) {
            $ciCreds = CryptoService::decryptFields($ciCreds, ['bot_token', 'secret_token', 'verify_token']);
        }
        if ($ciCreds && !empty($ciCreds['bot_token'])) {
            $deliveredExternal = TelegramService::sendMessage(
                (string)$ciCreds['bot_token'],
                (string)$convo['external_chat_id'],
                $content
            );
        }
    }

    // Dispatch webhook for message.sent
    WebhookService::dispatch('message.sent', [
        'message_id' => $messageId,
        'conversation_id' => $conversationId,
        'channel' => $channel,
        'role' => 'agent',
        'content' => $content,
        'is_human' => true,
        'author_user_id' => $userId,
        'delivered_external' => $deliveredExternal,
        'created_at' => gmdate('Y-m-d\TH:i:s\Z')
    ], $organizationId);

    // Fetch author details
    $uStmt = $pdo->prepare('SELECT name FROM users WHERE id = ? LIMIT 1');
    $uStmt->execute([$userId]);
    $authorName = (string) $uStmt->fetchColumn() ?: 'Support Agent';

    echo json_encode([
        'success' => true,
        'message' => [
            'id' => $messageId,
            'conversation_id' => $conversationId,
            'channel' => $channel,
            'role' => 'agent',
            'content' => $content,
            'author_user_id' => $userId,
            'author_name' => $authorName,
            'is_human' => true,
            'delivered_external' => $deliveredExternal,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z')
        ],
        'conversation_status' => $newStatus
    ]);

} catch (Throwable $e) {
    error_log('Conversation reply error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to send reply.'
    ]);
}

