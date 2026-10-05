<?php

require_once __DIR__ . '/../../../vendor/autoload.php';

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

    $pdo = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();

    $stmt = $pdo->prepare(
        'SELECT
            c.id,
            c.bot_id,
            b.name AS bot_name,
            c.session_id,
            c.title,
            c.created_at,
            c.updated_at,
            COUNT(m.id) AS message_count,
            (
                SELECT m2.content
                FROM messages m2
                WHERE m2.conversation_id = c.id
                ORDER BY m2.id DESC
                LIMIT 1
            ) AS latest_message,
            (
                SELECT m3.role
                FROM messages m3
                WHERE m3.conversation_id = c.id
                ORDER BY m3.id DESC
                LIMIT 1
            ) AS latest_message_role
         FROM conversations c
         INNER JOIN bots b
            ON b.id = c.bot_id
         LEFT JOIN messages m
            ON m.conversation_id = c.id
         WHERE b.organization_id = ?
         GROUP BY
            c.id,
            c.bot_id,
            b.name,
            c.session_id,
            c.title,
            c.created_at,
            c.updated_at
         ORDER BY c.updated_at DESC, c.id DESC'
    );

    $stmt->execute([
        $organizationId
    ]);

    $conversations = $stmt->fetchAll();

    foreach ($conversations as &$conversation) {
        $conversation['id'] =
            (int) $conversation['id'];

        $conversation['bot_id'] =
            (int) $conversation['bot_id'];

        $conversation['message_count'] =
            (int) $conversation['message_count'];
    }

    unset($conversation);

    echo json_encode([
        'success' => true,
        'conversations' => $conversations
    ]);

} catch (Throwable $e) {

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}

