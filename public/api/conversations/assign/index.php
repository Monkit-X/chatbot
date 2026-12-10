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

    /*
     * Verify conversation belongs to
     * the current organization.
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

    /*
     * If user_id is provided, verify that
     * the user is an active member of the
     * same organization.
     */
    if ($userId !== null) {

        $memberStmt = $pdo->prepare(
            'SELECT
                u.id,
                u.name,
                u.email,
                om.role_id,
                r.name AS role_name
             FROM organization_members om
             INNER JOIN users u
                ON u.id = om.user_id
             INNER JOIN roles r
                ON r.id = om.role_id
             WHERE om.organization_id = ?
               AND om.user_id = ?
               AND u.status = ?
             LIMIT 1'
        );

        $memberStmt->execute([
            $organizationId,
            $userId,
            'active'
        ]);

        $member =
            $memberStmt->fetch();

        if (!$member) {
            http_response_code(403);

            echo json_encode([
                'success' => false,
                'error' =>
                    'User is not an active member of this organization'
            ]);

            exit;
        }
    }

    $stmt = $pdo->prepare(
        'UPDATE conversations
         SET assigned_user_id = ?
         WHERE id = ?'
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
