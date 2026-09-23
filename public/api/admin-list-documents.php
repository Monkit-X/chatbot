<?php

header('Content-Type: application/json');

require_once __DIR__ . '/../../app/Auth/AdminAuth.php';

AdminAuth::requireLogin();

try {

    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);

        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);

        exit;
    }

    $botId = (int) ($_GET['bot_id'] ?? 0);

    if ($botId <= 0) {
        http_response_code(400);

        echo json_encode([
            'success' => false,
            'error' => 'Valid bot_id is required'
        ]);

        exit;
    }

    $pdo = new PDO(
        'mysql:host=127.0.0.1;port=3306;dbname=chatbot',
        'chatbot_user',
        'chatbot_password',
        [
            PDO::ATTR_ERRMODE =>
                PDO::ERRMODE_EXCEPTION,

            PDO::ATTR_DEFAULT_FETCH_MODE =>
                PDO::FETCH_ASSOC
        ]
    );

    $stmt = $pdo->prepare(
        'SELECT
            id,
            bot_id,
            name,
            file_path,
            file_type,
            status,
            created_at,
            updated_at
         FROM documents
         WHERE bot_id = ?
         ORDER BY id DESC'
    );

    $stmt->execute([
        $botId
    ]);

    $documents = $stmt->fetchAll();

    echo json_encode([
        'success' => true,
        'bot_id' => $botId,
        'documents' => $documents
    ]);

} catch (Throwable $e) {

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => 'Internal server error'
    ]);
}
