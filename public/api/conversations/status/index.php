<?php

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

header('Content-Type: application/json');

try {

    SaaSAuth::requireLogin();
    SaaSAuth::requirePermission('conversations.manage');

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);

        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);

        exit;
    }

    $input =
        json_decode(
            file_get_contents('php://input'),
            true
        );

    if (!is_array($input)) {
        http_response_code(400);

        echo json_encode([
            'success' => false,
            'error' => 'Invalid JSON payload'
        ]);

        exit;
    }

    $conversationId =
        isset($input['conversation_id'])
            ? (int) $input['conversation_id']
            : 0;

    $action =
        isset($input['action'])
            ? trim((string) $input['action'])
            : '';

    if ($conversationId <= 0) {
        http_response_code(400);

        echo json_encode([
            'success' => false,
            'error' => 'Valid conversation_id is required'
        ]);

        exit;
    }

    if (!in_array($action, ['resolve', 'reopen'], true)) {
        http_response_code(400);

        echo json_encode([
            'success' => false,
            'error' => 'Action must be resolve or reopen'
        ]);

        exit;
    }

    $pdo = Database::getConnection();

    $organizationId =
        SaaSAuth::organizationId();

    $userId =
        SaaSAuth::userId();

    /*
     * Verify that the conversation belongs
     * to a bot owned by the current organization.
     */
    $conversationStmt = $pdo->prepare(
        'SELECT
            c.id,
            c.bot_id,
            c.status,
            b.name AS bot_name
         FROM conversations c
         INNER JOIN bots b
            ON b.id = c.bot_id
         WHERE c.id = ?
           AND b.organization_id = ?
         LIMIT 1'
    );

    $conversationStmt->execute([
        $conversationId,
        $organizationId
    ]);

    $conversation =
        $conversationStmt->fetch();

    if (!$conversation) {
        http_response_code(404);

        echo json_encode([
            'success' => false,
            'error' => 'Conversation not found'
        ]);

        exit;
    }

    if ($action === 'resolve') {

        $stmt = $pdo->prepare(
            'UPDATE conversations
             SET
                status = ?,
                resolved_at = CURRENT_TIMESTAMP,
                resolved_by = ?
             WHERE id = ?'
        );

        $stmt->execute([
            'resolved',
            $userId,
            $conversationId
        ]);

    } else {

        $stmt = $pdo->prepare(
            'UPDATE conversations
             SET
                status = ?,
                resolved_at = NULL,
                resolved_by = NULL
             WHERE id = ?'
        );

        $stmt->execute([
            'open',
            $conversationId
        ]);
    }

    $updatedStmt = $pdo->prepare(
        'SELECT
            c.id,
            c.bot_id,
            b.name AS bot_name,
            c.session_id,
            c.title,
            c.status,
            c.assigned_user_id,
            c.resolved_at,
            c.resolved_by,
            c.created_at,
            c.updated_at
         FROM conversations c
         INNER JOIN bots b
            ON b.id = c.bot_id
         WHERE c.id = ?
           AND b.organization_id = ?
         LIMIT 1'
    );

    $updatedStmt->execute([
        $conversationId,
        $organizationId
    ]);

    $updatedConversation =
        $updatedStmt->fetch();

    if ($updatedConversation) {
        $statusEventPayload = [
            'conversation_id' => (int)$conversationId,
            'bot_id' => (int)$updatedConversation['bot_id'],
            'status' => $updatedConversation['status'],
            'resolved_by' => $updatedConversation['resolved_by'] ? (int)$updatedConversation['resolved_by'] : null,
            'updated_at' => gmdate('Y-m-d\TH:i:s\Z')
        ];

        \App\Services\WebhookService::dispatch('conversation.status_changed', $statusEventPayload, (int)$organizationId);
        \App\Services\AutomationEngine::handleEvent('conversation.status_changed', $statusEventPayload, (int)$organizationId);
    }

    echo json_encode([
        'success' => true,
        'conversation' => $updatedConversation
    ]);

} catch (Throwable $e) {

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
