<?php

header('Content-Type: application/json');

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../app/Database/Database.php';
require_once __DIR__ . '/../../app/Services/OllamaService.php';

try {

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);

        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);

        exit;
    }

    $input = json_decode(
        file_get_contents('php://input'),
        true
    );

    $message = trim($input['message'] ?? '');
    $sessionId = trim($input['session_id'] ?? '');

    if ($message === '') {
        http_response_code(400);

        echo json_encode([
            'success' => false,
            'error' => 'Message is required'
        ]);

        exit;
    }

    if ($sessionId === '') {
        $sessionId = bin2hex(random_bytes(16));
    }

    /*
    |--------------------------------------------------------------------------
    | Database
    |--------------------------------------------------------------------------
    */

    $pdo = \App\Database\Database::getConnection();

    /*
    |--------------------------------------------------------------------------
    | Bot
    |--------------------------------------------------------------------------
    */

    $botId = (int) ($input['bot_id'] ?? 1);

    $stmt = $pdo->prepare(
        'SELECT id, organization_id, system_prompt
         FROM bots
         WHERE id = ?
         AND status = "active"
         LIMIT 1'
    );

    $stmt->execute([$botId]);

    $bot = $stmt->fetch();

    if (!$bot) {
        throw new Exception('Bot not found.');
    }

    $botOrgId = (int) ($bot['organization_id'] ?? 1);
    $sub = \App\Services\SubscriptionEntitlementService::getSubscription($pdo, $botOrgId);
    if (!\App\Services\SubscriptionEntitlementService::isSubscriptionOperational($sub)) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'error' => 'Subscription inactive or trial expired. Please contact the administrator.'
        ]);
        exit;
    }
    \App\Services\SubscriptionEntitlementService::enforceMessageLimit($pdo, $botOrgId, false);

    /*
    |--------------------------------------------------------------------------
    | Find conversation
    |--------------------------------------------------------------------------
    */

    $stmt = $pdo->prepare(
        'SELECT id
         FROM conversations
         WHERE bot_id = ?
         AND session_id = ?
         LIMIT 1'
    );

    $stmt->execute([
        $botId,
        $sessionId
    ]);

    $conversation = $stmt->fetch();

    /*
    |--------------------------------------------------------------------------
    | Create conversation if needed
    |--------------------------------------------------------------------------
    */

    if (!$conversation) {

        $stmt = $pdo->prepare(
            'INSERT INTO conversations
             (bot_id, session_id, title)
             VALUES (?, ?, ?)'
        );

        $stmt->execute([
            $botId,
            $sessionId,
            substr($message, 0, 100)
        ]);

        $conversationId = $pdo->lastInsertId();

    } else {

        $conversationId = $conversation['id'];
    }

    /*
    |--------------------------------------------------------------------------
    | Save user message
    |--------------------------------------------------------------------------
    */

    $stmt = $pdo->prepare(
        'INSERT INTO messages
         (conversation_id, role, content)
         VALUES (?, "user", ?)'
    );

    $stmt->execute([
        $conversationId,
        $message
    ]);

    /*
    |--------------------------------------------------------------------------
    | Load recent conversation memory
    |--------------------------------------------------------------------------
    */

    $stmt = $pdo->prepare(
        'SELECT role, content
         FROM messages
         WHERE conversation_id = ?
         ORDER BY id DESC
         LIMIT 10'
    );

    $stmt->execute([
        $conversationId
    ]);

    $history = array_reverse(
        $stmt->fetchAll()
    );

    /*
    |--------------------------------------------------------------------------
    | Build Ollama messages
    |--------------------------------------------------------------------------
    */

    $messages = [];

    if (!empty($bot['system_prompt'])) {

        $messages[] = [
            'role' => 'system',
            'content' => $bot['system_prompt']
        ];
    }

    foreach ($history as $item) {

        $messages[] = [
            'role' => $item['role'],
            'content' => $item['content']
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Ask Ollama
    |--------------------------------------------------------------------------
    */

    $ollama = new OllamaService();

    $reply = $ollama->chat($messages);

    /*
    |--------------------------------------------------------------------------
    | Save assistant response
    |--------------------------------------------------------------------------
    */

    $stmt = $pdo->prepare(
        'INSERT INTO messages
         (conversation_id, role, content)
         VALUES (?, "assistant", ?)'
    );

    $stmt->execute([
        $conversationId,
        $reply
    ]);

    /*
    |--------------------------------------------------------------------------
    | Update conversation timestamp
    |--------------------------------------------------------------------------
    */

    $stmt = $pdo->prepare(
        'UPDATE conversations
         SET updated_at = CURRENT_TIMESTAMP
         WHERE id = ?'
    );

    $stmt->execute([
        $conversationId
    ]);

    /*
    |--------------------------------------------------------------------------
    | Response
    |--------------------------------------------------------------------------
    */

    echo json_encode([
        'success' => true,
        'session_id' => $sessionId,
        'conversation_id' => $conversationId,
        'message' => $reply
    ]);

} catch (Throwable $e) {

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
