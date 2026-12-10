<?php

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

header('Content-Type: application/json');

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

    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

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

    $validActions = ['resolve', 'reopen', 'handover', 'transfer_to_human', 'return_to_ai', 'mark_read', 'mark_unread'];
    if (!in_array($action, $validActions, true)) {
        http_response_code(400);

        echo json_encode([
            'success' => false,
            'error' => 'Action must be one of: ' . implode(', ', $validActions)
        ]);

        exit;
    }

    $pdo = Database::getConnection();

    $organizationId =
        SaaSAuth::organizationId();

    $userId =
        SaaSAuth::userId();

    // Feature entitlement enforcement for human handover
    if ($action === 'handover' || $action === 'transfer_to_human') {
        \App\Services\SubscriptionEntitlementService::enforceFeatureAccess($pdo, $organizationId, 'human_handover');
    }

    /*
     * Verify that the conversation belongs
     * to a bot owned by the current organization.
     */
    $conversationStmt = $pdo->prepare(
        'SELECT
            c.id,
            c.bot_id,
            c.status,
            c.is_read,
            c.assigned_user_id,
            b.name AS bot_name
         FROM conversations c
         INNER JOIN bots b
            ON b.id = c.bot_id
         WHERE c.id = ?
           AND b.organization_id = ?
           AND c.deleted_at IS NULL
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
                status = "resolved",
                resolved_at = CURRENT_TIMESTAMP,
                resolved_by = ?
             WHERE id = ?'
        );
        $stmt->execute([$userId, $conversationId]);

        \App\Services\WebhookService::dispatch('conversation.resolved', [
            'conversation_id' => $conversationId,
            'status' => 'resolved',
            'resolved_by' => $userId,
            'resolved_at' => gmdate('Y-m-d\TH:i:s\Z')
        ], $organizationId);

    } elseif ($action === 'handover' || $action === 'transfer_to_human') {
        $targetAssignee = !empty($input['assigned_user_id']) ? (int) $input['assigned_user_id'] : (int) ($conversation['assigned_user_id'] ?? 0);
        if ($targetAssignee <= 0) {
            $targetAssignee = $userId; // Default assign to current user who initiated handover
        }

        $stmt = $pdo->prepare(
            'UPDATE conversations
             SET
                status = "human",
                assigned_user_id = ?,
                human_handover_at = CURRENT_TIMESTAMP,
                human_handover_by = ?,
                resolved_at = NULL,
                resolved_by = NULL
             WHERE id = ?'
        );
        $stmt->execute([$targetAssignee, $userId, $conversationId]);

        // Add internal note
        $noteStmt = $pdo->prepare('INSERT INTO conversation_notes (conversation_id, user_id, content) VALUES (?, ?, ?)');
        $noteStmt->execute([$conversationId, $userId, 'Conversation transferred to Human Support.']);

    } elseif ($action === 'return_to_ai') {
        $stmt = $pdo->prepare(
            'UPDATE conversations
             SET
                status = "open",
                resolved_at = NULL,
                resolved_by = NULL
             WHERE id = ?'
        );
        $stmt->execute([$conversationId]);

        // Add internal note
        $noteStmt = $pdo->prepare('INSERT INTO conversation_notes (conversation_id, user_id, content) VALUES (?, ?, ?)');
        $noteStmt->execute([$conversationId, $userId, 'Conversation returned to AI Mode.']);

    } elseif ($action === 'mark_read') {
        $stmt = $pdo->prepare('UPDATE conversations SET is_read = 1 WHERE id = ?');
        $stmt->execute([$conversationId]);

    } elseif ($action === 'mark_unread') {
        $stmt = $pdo->prepare('UPDATE conversations SET is_read = 0 WHERE id = ?');
        $stmt->execute([$conversationId]);

    } else {
        // reopen
        $stmt = $pdo->prepare(
            'UPDATE conversations
             SET
                status = "open",
                resolved_at = NULL,
                resolved_by = NULL
             WHERE id = ?'
        );
        $stmt->execute([$conversationId]);
    }

    $updatedStmt = $pdo->prepare(
        'SELECT
            c.id,
            c.bot_id,
            b.name AS bot_name,
            c.session_id,
            c.title,
            c.status,
            c.is_read,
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
           AND c.deleted_at IS NULL
         LIMIT 1'
    );

    $updatedStmt->execute([
        $conversationId,
        $organizationId
    ]);

    $updatedConversation =
        $updatedStmt->fetch();

    if ($updatedConversation) {
        $updatedConversation['is_read'] = (bool)(int)($updatedConversation['is_read'] ?? 1);
        if (!in_array($action, ['mark_read', 'mark_unread'], true)) {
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
