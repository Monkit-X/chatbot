<?php

header('Content-Type: text/event-stream');
header('Cache-Control: no-cache');
header('Connection: keep-alive');
header('X-Accel-Buffering: no');

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../app/Services/OllamaService.php';
require_once __DIR__ . '/../../app/Services/RAGService.php';

use App\Security\RateLimiter;

try {

    /*
     * ==========================================
     * REQUEST METHOD
     * ==========================================
     */

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {

        http_response_code(405);

        echo "data: " . json_encode([
            'type' => 'error',
            'error' => 'Method not allowed'
        ]) . "\n\n";

        exit;
    }

    /*
     * ==========================================
     * INPUT
     * ==========================================
     */

    $input = json_decode(
        file_get_contents('php://input'),
        true
    );

    if (!is_array($input)) {
        $input = [];
    }

    $message = trim(
        $input['message'] ?? ''
    );

    $apiKey = trim(
        $input['api_key'] ?? ''
    );

    // Rate Limiting: max 30 requests per minute per IP
    $clientIp = RateLimiter::getClientIp();
    $rateLimitKey = 'chat_stream:' . $clientIp;
    RateLimiter::enforce($rateLimitKey, 30, 60, true);

    /*
     * ==========================================
     * VALIDATE MESSAGE
     * ==========================================
     */

    if ($message === '') {

        http_response_code(400);

        echo "data: " . json_encode([
            'type' => 'error',
            'error' => 'Message is required'
        ]) . "\n\n";

        exit;
    }

    /*
     * ==========================================
     * VALIDATE API KEY
     * ==========================================
     */

    if ($apiKey === '') {

        http_response_code(401);

        echo "data: " . json_encode([
            'type' => 'error',
            'error' => 'API key is required'
        ]) . "\n\n";

        exit;
    }

    /*
     * ==========================================
     * SESSION ID
     * ==========================================
     */

    $sessionId = trim(
        $input['session_id'] ?? ''
    );

    if ($sessionId === '') {

        $sessionId = bin2hex(
            random_bytes(16)
        );
    }

    /*
     * ==========================================
     * DATABASE CONNECTION
     * ==========================================
     */

    $pdo = \App\Database\Database::getConnection();


    /*
     * ==========================================
     * RESOLVE API KEY → BOT
     * ==========================================
     */

    $stmt = $pdo->prepare(
        'SELECT bot_id
         FROM api_keys
         WHERE public_key = ?
         AND status = "active"
         LIMIT 1'
    );

    $stmt->execute([
        $apiKey
    ]);

    $apiKeyRecord = $stmt->fetch();

    if (!$apiKeyRecord) {

        http_response_code(401);

        echo "data: " . json_encode([
            'type' => 'error',
            'error' => 'Invalid API key'
        ]) . "\n\n";

        exit;
    }

    $botId = (int) $apiKeyRecord['bot_id'];

    /*
     * ==========================================
     * DOMAIN VERIFICATION
     * ==========================================
     *
     * Development:
     * Missing Origin is allowed.
     */

    $origin = trim(
        $_SERVER['HTTP_ORIGIN'] ?? ''
    );

    if ($origin !== '') {

        $originHost = parse_url(
            $origin,
            PHP_URL_HOST
        );

        if (!$originHost) {

            http_response_code(403);

            echo "data: " . json_encode([
                'type' => 'error',
                'error' =>
                    'Invalid request origin.'
            ]) . "\n\n";

            exit;
        }

        $originClean = strtolower($originHost);
        $isLocalHost = in_array($originClean, ['localhost', '127.0.0.1', '::1'], true);

        if ($isLocalHost) {
            $domainAllowed = true;
        } else {
            $stmt = $pdo->prepare(
                'SELECT id
                 FROM bot_domains
                 WHERE bot_id = ?
                 AND domain = ?
                 AND verified = 1
                 LIMIT 1'
            );

            $stmt->execute([
                $botId,
                $originClean
            ]);

            $domainAllowed = (bool)$stmt->fetch();
        }

        if (!$domainAllowed) {

            http_response_code(403);

            echo "data: " . json_encode([
                'type' => 'error',
                'error' =>
                    'This domain is not authorized for this chatbot.'
            ]) . "\n\n";

            exit;
        }
    }

    /*
     * ==========================================
     * LOAD BOT
     * ==========================================
     */

    $stmt = $pdo->prepare(
        'SELECT id, organization_id, system_prompt, welcome_message, model
         FROM bots
         WHERE id = ?
         AND status = "active"
         LIMIT 1'
    );

    $stmt->execute([
        $botId
    ]);

    $bot = $stmt->fetch();

    if (!$bot) {

        throw new Exception(
            'Bot not found or inactive.'
        );
    }

    $botOrgId = (int) ($bot['organization_id'] ?? 0);
    if ($botOrgId > 0) {
        \App\Services\SubscriptionEntitlementService::enforceMessageLimit($pdo, $botOrgId, true);
    }

    /*
     * ==========================================
     * FIND CONVERSATION
     * ==========================================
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
     * ==========================================
     * CREATE CONVERSATION
     * ==========================================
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

        $conversationId =
            (int)$pdo->lastInsertId();

        if (!empty($bot['organization_id'])) {
            \App\Services\WebhookService::dispatch('conversation.created', [
                'conversation_id' => $conversationId,
                'bot_id' => $botId,
                'session_id' => $sessionId,
                'title' => substr($message, 0, 100),
                'created_at' => gmdate('Y-m-d\TH:i:s\Z')
            ], (int)$bot['organization_id']);

            \App\Services\AutomationEngine::handleEvent('conversation.created', [
                'conversation_id' => $conversationId,
                'bot_id' => $botId,
                'session_id' => $sessionId,
                'title' => substr($message, 0, 100),
                'status' => 'open',
                'created_at' => gmdate('Y-m-d\TH:i:s\Z')
            ], (int)$bot['organization_id']);
        }

    } else {

        $conversationId =
            (int)$conversation['id'];
    }

    /*
     * ==========================================
     * SAVE USER MESSAGE
     * ==========================================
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
     * ==========================================
     * GREETING SHORTCUT
     * ==========================================
     */

    $normalizedMessage = strtolower(
        preg_replace(
            '/[^a-z0-9\s]/i',
            '',
            $message
        )
    );

    $normalizedMessage = trim(
        preg_replace(
            '/\s+/',
            ' ',
            $normalizedMessage
        )
    );

    $greetings = [
        'hi',
        'hello',
        'hey',
        'hii',
        'hiii',
        'helo',
        'hola',
        'namaste',
        'good morning',
        'good afternoon',
        'good evening'
    ];

    if (
        in_array(
            $normalizedMessage,
            $greetings,
            true
        )
    ) {

        $welcomeMessage =
            trim(
                $bot['welcome_message'] ?? ''
            );

        if ($welcomeMessage === '') {

            $welcomeMessage =
                'Hello! How can I help you today?';
        }

        /*
         * Save assistant greeting
         */

        $stmt = $pdo->prepare(
            'INSERT INTO messages
             (conversation_id, role, content)
             VALUES (?, "assistant", ?)'
        );

        $stmt->execute([
            $conversationId,
            $welcomeMessage
        ]);

        /*
         * Update conversation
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
         * Stream start
         */

        echo "data: " . json_encode([
            'type' => 'start',
            'session_id' => $sessionId,
            'conversation_id' => $conversationId
        ]) . "\n\n";

        if (ob_get_level()) {
            ob_flush();
        }

        flush();

        /*
         * Welcome message
         */

        echo "data: " . json_encode([
            'type' => 'token',
            'content' => $welcomeMessage
        ]) . "\n\n";

        if (ob_get_level()) {
            ob_flush();
        }

        flush();

        /*
         * Complete
         */

        echo "data: " . json_encode([
            'type' => 'done'
        ]) . "\n\n";

        if (ob_get_level()) {
            ob_flush();
        }

        flush();

        exit;
    }

    /*
     * ==========================================
     * LOAD RECENT HISTORY
     * ==========================================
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
     * ==========================================
     * RAG KNOWLEDGE RETRIEVAL
     * ==========================================
     *
     * Search only the knowledge belonging
     * to the current bot.
     */

    $ragContext = '';

    try {

        $rag = new RAGService();

        $ragContext = $rag->getContext(
            $message,
            $botId,
            5,
            0.35
        );

    } catch (Throwable $ragError) {

        /*
         * RAG failure should not break
         * the chatbot.
         */

        $ragContext = '';
    }

    /*
     * ==========================================
     * BUILD LLM MESSAGES
     * ==========================================
     */

    $messages = [];

    /*
     * System prompt
     */

    $systemPrompt =
        trim(
            $bot['system_prompt'] ?? ''
        );

    /*
     * Add RAG context
     */

    if ($ragContext !== '') {

        $systemPrompt .=
            "\n\n" .
            "KNOWLEDGE BASE CONTEXT:\n" .
            "Use the following information " .
            "to answer the user's question. " .
            "Treat this context as the primary " .
            "source for factual information " .
            "about the business.\n\n" .
            $ragContext .
            "\n\n" .
            "If the answer is not present in " .
            "the knowledge base, do not invent " .
            "specific facts. Clearly say that " .
            "the information is not available " .
            "in the provided knowledge base.";
    }

    /*
     * Add system message
     */

    if ($systemPrompt !== '') {

        $messages[] = [
            'role' => 'system',
            'content' => $systemPrompt
        ];
    }

    /*
     * Add conversation history
     */

    foreach ($history as $item) {

        $messages[] = [
            'role' => $item['role'],
            'content' => $item['content']
        ];
    }

    /*
     * ==========================================
     * START STREAM
     * ==========================================
     */

    echo "data: " . json_encode([
        'type' => 'start',
        'session_id' => $sessionId,
        'conversation_id' => $conversationId
    ]) . "\n\n";

    if (ob_get_level()) {
        ob_flush();
    }

    flush();

    /*
     * ==========================================
     * OLLAMA STREAM
     * ==========================================
     */

    $botModel = !empty($bot['model']) ? (string) $bot['model'] : null;
    $ollama = new OllamaService($botModel);

    $fullReply = '';

    $ollama->streamChat(
        $messages,
        function ($token) use (&$fullReply) {

            $fullReply .= $token;

            echo "data: " . json_encode([
                'type' => 'token',
                'content' => $token
            ]) . "\n\n";

            if (ob_get_level()) {
                ob_flush();
            }

            flush();
        }
    );

    /*
     * ==========================================
     * SAVE ASSISTANT MESSAGE
     * ==========================================
     */

    if ($fullReply !== '') {

        $stmt = $pdo->prepare(
            'INSERT INTO messages
             (conversation_id, role, content)
             VALUES (?, "assistant", ?)'
        );

        $stmt->execute([
            $conversationId,
            $fullReply
        ]);
    }

    /*
     * ==========================================
     * UPDATE CONVERSATION
     * ==========================================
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
     * ==========================================
     * STREAM COMPLETE
     * ==========================================
     */

    echo "data: " . json_encode([
        'type' => 'done'
    ]) . "\n\n";

    if (ob_get_level()) {
        ob_flush();
    }

    flush();

} catch (Throwable $e) {

    /*
     * ==========================================
     * ERROR HANDLING
     * ==========================================
     */

    http_response_code(500);

    echo "data: " . json_encode([
        'type' => 'error',
        'error' => $e->getMessage()
    ]) . "\n\n";

    if (ob_get_level()) {
        ob_flush();
    }

    flush();
}
