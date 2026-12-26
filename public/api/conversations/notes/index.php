<?php

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

header('Content-Type: application/json');

try {

    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('conversations.manage');

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    $parsedJsonInput = null;
    if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        $rawBody = file_get_contents('php://input');
        $decoded = is_string($rawBody) && $rawBody !== '' ? json_decode($rawBody, true) : null;
        $parsedJsonInput = is_array($decoded) ? $decoded : null;
        $csrfToken = is_array($decoded)
            ? ($decoded['_csrf_token'] ?? ($decoded['csrf_token'] ?? null))
            : ($_POST['_csrf_token'] ?? ($_POST['csrf_token'] ?? null));
        SaaSAuth::requireCsrfToken($csrfToken);
    }

    $pdo = Database::getConnection();

    $organizationId =
        SaaSAuth::organizationId();

    $userId =
        SaaSAuth::userId();

    /*
     * GET
     * Return internal notes for a conversation.
     */
    if ($method === 'GET') {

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

        /*
         * Verify conversation belongs to
         * the current organization.
         */
        $conversationStmt = $pdo->prepare(
            'SELECT c.id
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

        if (!$conversationStmt->fetch()) {
            http_response_code(404);

            echo json_encode([
                'success' => false,
                'error' => 'Conversation not found'
            ]);

            exit;
        }

        $stmt = $pdo->prepare(
            'SELECT
                cn.id,
                cn.conversation_id,
                cn.user_id,
                u.name AS user_name,
                u.email AS user_email,
                cn.content,
                cn.created_at
             FROM conversation_notes cn
             INNER JOIN users u
                ON u.id = cn.user_id
             WHERE cn.conversation_id = ?
             ORDER BY cn.id ASC'
        );

        $stmt->execute([
            $conversationId
        ]);

        $notes =
            $stmt->fetchAll();

        foreach ($notes as &$note) {

            $note['id'] =
                (int) $note['id'];

            $note['conversation_id'] =
                (int) $note['conversation_id'];

            $note['user_id'] =
                (int) $note['user_id'];
        }

        unset($note);

        echo json_encode([
            'success' => true,
            'notes' => $notes
        ]);

        exit;
    }

    /*
     * POST
     * Create an internal note.
     */
    if ($method === 'POST') {

        $input = $parsedJsonInput;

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

        $content =
            isset($input['content'])
                ? trim((string) $input['content'])
                : '';

        if ($conversationId <= 0) {
            http_response_code(400);

            echo json_encode([
                'success' => false,
                'error' => 'Valid conversation_id is required'
            ]);

            exit;
        }

        if ($content === '') {
            http_response_code(400);

            echo json_encode([
                'success' => false,
                'error' => 'Note content is required'
            ]);

            exit;
        }

        if (mb_strlen($content) > 5000) {
            http_response_code(400);

            echo json_encode([
                'success' => false,
                'error' =>
                    'Note content cannot exceed 5000 characters'
            ]);

            exit;
        }

        /*
         * Verify conversation belongs to
         * the current organization.
         */
        $conversationStmt = $pdo->prepare(
            'SELECT c.id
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

        if (!$conversationStmt->fetch()) {
            http_response_code(404);

            echo json_encode([
                'success' => false,
                'error' => 'Conversation not found'
            ]);

            exit;
        }

        $stmt = $pdo->prepare(
            'INSERT INTO conversation_notes (
                conversation_id,
                user_id,
                content
             )
             VALUES (?, ?, ?)'
        );

        $stmt->execute([
            $conversationId,
            $userId,
            $content
        ]);

        $noteId =
            (int) $pdo->lastInsertId();

        /*
         * Return the newly-created note with
         * author information.
         */
        $noteStmt = $pdo->prepare(
            'SELECT
                cn.id,
                cn.conversation_id,
                cn.user_id,
                u.name AS user_name,
                u.email AS user_email,
                cn.content,
                cn.created_at
             FROM conversation_notes cn
             INNER JOIN users u
                ON u.id = cn.user_id
             WHERE cn.id = ?
               AND cn.conversation_id = ?
             LIMIT 1'
        );

        $noteStmt->execute([
            $noteId,
            $conversationId
        ]);

        $note =
            $noteStmt->fetch();

        if ($note) {

            $note['id'] =
                (int) $note['id'];

            $note['conversation_id'] =
                (int) $note['conversation_id'];

            $note['user_id'] =
                (int) $note['user_id'];
        }

        echo json_encode([
            'success' => true,
            'note' => $note
        ]);

        exit;
    }

    http_response_code(405);

    echo json_encode([
        'success' => false,
        'error' => 'Method not allowed'
    ]);

} catch (Throwable $e) {
    error_log('Conversation notes error: ' . $e->getMessage());
    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => 'Failed to process conversation notes.'
    ]);
}
