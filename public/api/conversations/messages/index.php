<?php

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

header('Content-Type: application/json');

try {

    SaaSAuth::requireLogin();
    SaaSAuth::requirePermission('conversations.view');

    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);

        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);

        exit;
    }

    $conversationId =
        isset($_GET['conversation_id'])
            ? (int) $_GET['conversation_id']
            : 0;

    if ($conversationId <= 0) {
        http_response_code(400);

        echo json_encode([
            'success' => false,
            'error' => 'Valid conversation_id is required'
        ]);

        exit;
    }

    $pdo = Database::getConnection();

    $organizationId =
        SaaSAuth::organizationId();

    /*
     * First verify that the conversation belongs
     * to a bot owned by the current organization.
     */
    $conversationStmt = $pdo->prepare(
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
     * Only after ownership is verified do we
     * retrieve the messages.
     */
    $messageStmt = $pdo->prepare(
        'SELECT
            id,
            role,
            content,
            token_count,
            created_at
         FROM messages
         WHERE conversation_id = ?
         ORDER BY id ASC'
    );

    $messageStmt->execute([
        $conversationId
    ]);

    $messages =
        $messageStmt->fetchAll();

    foreach ($messages as &$message) {

        $message['id'] =
            (int) $message['id'];

        if ($message['token_count'] !== null) {
            $message['token_count'] =
                (int) $message['token_count'];
        }
    }

    unset($message);

    $conversation['id'] =
        (int) $conversation['id'];

    $conversation['bot_id'] =
        (int) $conversation['bot_id'];

    echo json_encode([
        'success' => true,
        'conversation' => $conversation,
        'messages' => $messages
    ]);

} catch (Throwable $e) {

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}

