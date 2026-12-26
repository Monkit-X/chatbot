<?php

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\NotificationService;
use App\Services\SettingsService;
use App\Services\TeamService;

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

    $userId =
        array_key_exists('user_id', $input)
            && $input['user_id'] !== null
            ? (int) $input['user_id']
            : null;

    if ($conversationId <= 0) {
        http_response_code(400);

        echo json_encode([
            'success' => false,
            'error' => 'Valid conversation_id is required'
        ]);

        exit;
    }

    if ($userId !== null && $userId <= 0) {
        http_response_code(400);

        echo json_encode([
            'success' => false,
            'error' => 'Invalid user_id'
        ]);

        exit;
    }

    $pdo = Database::getConnection();

    $organizationId =
        SaaSAuth::organizationId();

    $pdo->beginTransaction();

    /*
     * Verify conversation belongs to
     * the current organization and lock row atomically.
     */
    $conversationStmt = $pdo->prepare(
        'SELECT
            c.id,
            c.bot_id,
            c.status,
            c.assigned_user_id,
            b.name AS bot_name
         FROM conversations c
         INNER JOIN bots b
            ON b.id = c.bot_id
         WHERE c.id = ?
           AND b.organization_id = ?
           AND c.deleted_at IS NULL
         LIMIT 1
         FOR UPDATE'
    );

    $conversationStmt->execute([
        $conversationId,
        $organizationId
    ]);

    $conversation =
        $conversationStmt->fetch();

    if (!$conversation) {
        $pdo->rollBack();
        http_response_code(404);

        echo json_encode([
            'success' => false,
            'error' => 'Conversation not found'
        ]);

        exit;
    }

    /*
     * If user_id is provided, verify active membership and enforce capacity / supervisor override under row lock.
     */
    $capacityWarning = null;
    if ($userId !== null) {
        $excludeConvoId = ((string) ($conversation['status'] ?? '') === 'human'
            && (int) ($conversation['assigned_user_id'] ?? 0) === $userId)
            ? $conversationId
            : null;
        try {
            $capacityWarning = TeamService::validateManualAssigneeCapacity(
                $pdo,
                $organizationId,
                SaaSAuth::userId(),
                SaaSAuth::roleId(),
                $userId,
                $conversationId,
                'assign',
                $excludeConvoId
            );
        } catch (\RuntimeException $capEx) {
            $pdo->rollBack();
            $statusCode = (int) $capEx->getCode();
            http_response_code(in_array($statusCode, [403, 409], true) ? $statusCode : 403);
            $errPayload = [
                'success' => false,
                'error' => $capEx->getMessage()
            ];
            if ($statusCode === 409) {
                $errPayload['code'] = 'CAPACITY_EXCEEDED';
            }
            echo json_encode($errPayload);
            exit;
        }
    }

    $previousAssignee = $conversation['assigned_user_id'] !== null ? (int) $conversation['assigned_user_id'] : null;

    $stmt = $pdo->prepare(
        'UPDATE conversations
         SET assigned_user_id = ?
         WHERE id = ? AND deleted_at IS NULL'
    );

    $stmt->execute([
        $userId,
        $conversationId
    ]);

    /*
     * Return the updated conversation.
     */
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
            c.updated_at,
            u.name AS assigned_user_name,
            u.email AS assigned_user_email
         FROM conversations c
         INNER JOIN bots b
            ON b.id = c.bot_id
         LEFT JOIN users u
            ON u.id = c.assigned_user_id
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

    $pdo->commit();

    // Post-commit assignment notification & audit (skip duplicate when assignee unchanged)
    if ($userId !== null && $previousAssignee !== $userId) {
        NotificationService::notifyConversationAssigned(
            $pdo,
            $organizationId,
            $conversationId,
            (int) $conversation['bot_id'],
            isset($conversation['bot_name']) ? (string) $conversation['bot_name'] : null,
            $userId,
            $previousAssignee,
            SaaSAuth::userId(),
            'manual_assign'
        );
    } elseif ($userId === null && $previousAssignee !== null) {
        SettingsService::logAudit($pdo, $organizationId, SaaSAuth::userId(), 'conversation.unassigned', 'conversation', $conversationId, [
            'conversation_id' => $conversationId,
            'bot_id' => (int) $conversation['bot_id'],
            'previous_user_id' => $previousAssignee,
            'source' => 'manual_unassign',
        ]);
    }

    if ($updatedConversation) {

        $updatedConversation['id'] =
            (int) $updatedConversation['id'];

        $updatedConversation['bot_id'] =
            (int) $updatedConversation['bot_id'];

        if (
            $updatedConversation['assigned_user_id']
            !== null
        ) {
            $updatedConversation['assigned_user_id'] =
                (int) $updatedConversation['assigned_user_id'];
        }

        if (
            $updatedConversation['resolved_by']
            !== null
        ) {
            $updatedConversation['resolved_by'] =
                (int) $updatedConversation['resolved_by'];
        }
    }

    $responsePayload = [
        'success' => true,
        'conversation' => $updatedConversation
    ];
    if ($capacityWarning !== null) {
        $responsePayload['capacity_warning'] = $capacityWarning;
        $responsePayload['warning'] = $capacityWarning['message'];
    }

    echo json_encode($responsePayload);

} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Conversation assign error: ' . $e->getMessage());
    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => 'Failed to assign conversation.'
    ]);
}
