<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../vendor/autoload.php';

use App\Database\Database;

try {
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
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'Invalid JSON'
        ]);
        exit;
    }

    $apiKey = trim((string)($input['api_key'] ?? ''));
    $sessionId = trim((string)($input['session_id'] ?? ''));
    $name = trim((string)($input['name'] ?? ''));
    $email = trim((string)($input['email'] ?? ''));
    $phone = trim((string)($input['phone'] ?? ''));
    $message = trim((string)($input['message'] ?? ''));
    $source = trim((string)($input['source'] ?? 'widget'));

    if ($apiKey === '') {
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'error' => 'Invalid API key'
        ]);
        exit;
    }

    if ($name === '' && $email === '' && $phone === '') {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'At least one contact field is required'
        ]);
        exit;
    }

    if ($name !== '' && mb_strlen($name) > 255) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'Name is too long'
        ]);
        exit;
    }

    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'Invalid email address'
        ]);
        exit;
    }

    if ($email !== '' && mb_strlen($email) > 255) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'Email is too long'
        ]);
        exit;
    }

    if ($phone !== '' && mb_strlen($phone) > 50) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'Phone number is too long'
        ]);
        exit;
    }

    if ($message !== '' && mb_strlen($message) > 5000) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'Message is too long'
        ]);
        exit;
    }

    $db = Database::getConnection();

    /*
     * Resolve public API key -> bot.
     */
    $stmt = $db->prepare(
        'SELECT bot_id
         FROM api_keys
         WHERE public_key = :public_key
           AND status = "active"
         LIMIT 1'
    );

    $stmt->execute([
        ':public_key' => $apiKey
    ]);

    $apiKeyRow = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$apiKeyRow) {
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'error' => 'Invalid API key'
        ]);
        exit;
    }

    $botId = (int)$apiKeyRow['bot_id'];

    /*
     * Verify the conversation belongs to this bot.
     */
    $conversationId = null;

    if ($sessionId !== '') {
        $stmt = $db->prepare(
            'SELECT id
             FROM conversations
             WHERE bot_id = :bot_id
               AND session_id = :session_id
             ORDER BY id DESC
             LIMIT 1'
        );

        $stmt->execute([
            ':bot_id' => $botId,
            ':session_id' => $sessionId
        ]);

        $conversation = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($conversation) {
            $conversationId = (int)$conversation['id'];
        }
    }

    /*
     * Store additional lead information in metadata JSON.
     */
    $metadata = [
        'message' => $message,
        'source' => $source,
        'page_url' => trim((string)($input['page_url'] ?? '')),
        'user_agent' => substr(
            (string)($_SERVER['HTTP_USER_AGENT'] ?? ''),
            0,
            1000
        ),
    ];

    $stmt = $db->prepare(
        'INSERT INTO leads
            (bot_id, conversation_id, name, email, phone, metadata)
         VALUES
            (:bot_id, :conversation_id, :name, :email, :phone, :metadata)'
    );

    $stmt->execute([
        ':bot_id' => $botId,
        ':conversation_id' => $conversationId,
        ':name' => $name !== '' ? $name : null,
        ':email' => $email !== '' ? $email : null,
        ':phone' => $phone !== '' ? $phone : null,
        ':metadata' => json_encode(
            $metadata,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ),
    ]);

    echo json_encode([
        'success' => true,
        'lead_id' => (int)$db->lastInsertId(),
        'conversation_id' => $conversationId,
        'message' => 'Lead submitted successfully'
    ]);

} catch (Throwable $e) {
    error_log(
        'Lead submission error: ' . $e->getMessage()
    );

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => 'Unable to submit lead'
    ]);
}