<?php

header('Content-Type: application/json');

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../app/Database/Database.php';
require_once __DIR__ . '/../../app/Services/OllamaService.php';

use App\Auth\AdminAuth;
use App\Auth\SaaSAuth;
use App\Config\Config;
use App\Security\RateLimiter;
use App\Security\WidgetSecurity;
use App\Services\SystemSettingsService;

WidgetSecurity::handlePreflight('POST, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);
WidgetSecurity::emitPermittedOriginOnError('POST, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);
SystemSettingsService::enforceMaintenance(false);

try {

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);

        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);

        exit;
    }

    $clientIp = RateLimiter::getClientIp();
    $chatRpmLimit = RateLimiter::limitFor('rate_limit_chat_rpm', 30);
    RateLimiter::enforce('chat_api:' . $clientIp, $chatRpmLimit, 60, false);

    $input = json_decode(
        file_get_contents('php://input'),
        true
    );
    if (!is_array($input)) {
        $input = [];
    }

    $message = trim((string) ($input['message'] ?? ''));
    $sessionId = trim((string) ($input['session_id'] ?? ''));
    $apiKey = trim((string) ($input['api_key'] ?? ($input['key'] ?? ($_SERVER['HTTP_X_API_KEY'] ?? ''))));
    $inputBotId = (int) ($input['bot_id'] ?? 0);
    $previewToken = trim((string) ($input['preview_token'] ?? ($_SERVER['HTTP_X_PREVIEW_TOKEN'] ?? '')));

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
    | Authenticate Caller & Resolve Bot
    |--------------------------------------------------------------------------
    */

    $botId = 0;

    $hasValidPreviewToken = false;
    $appKey = trim((string) Config::get('APP_KEY', ''));
    if ($appKey !== '' && $previewToken !== '' && $inputBotId > 0 && str_contains($previewToken, '.')) {
        [$ts, $tokenHash] = explode('.', $previewToken, 2);
        $tokenTime = (int) $ts;
        if (abs(time() - $tokenTime) <= 7200) {
            $expectedHash = hash_hmac('sha256', "preview:{$inputBotId}:{$tokenTime}", $appKey);
            if (hash_equals($expectedHash, $tokenHash)) {
                $hasValidPreviewToken = true;
            }
        }
    }

    if ($apiKey !== '') {
        $kStmt = $pdo->prepare(
            'SELECT bot_id
             FROM api_keys
             WHERE public_key = ?
               AND status = "active"
             LIMIT 1'
        );
        $kStmt->execute([$apiKey]);
        $kRow = $kStmt->fetch();
        if (!$kRow) {
            error_log('[Security][chat.php] Denied request: invalid API key from ' . $clientIp);
            http_response_code(401);
            echo json_encode([
                'success' => false,
                'error' => 'Invalid or inactive API key'
            ]);
            exit;
        }
        $botId = (int) $kRow['bot_id'];
    } elseif ($inputBotId > 0) {
        if (SaaSAuth::isLoggedIn()) {
            $userOrgId = SaaSAuth::organizationId();
            $bStmt = $pdo->prepare('SELECT id FROM bots WHERE id = ? AND organization_id = ? LIMIT 1');
            $bStmt->execute([$inputBotId, $userOrgId]);
            if ($bStmt->fetch()) {
                $botId = $inputBotId;
            }
        } elseif (AdminAuth::check()) {
            $bStmt = $pdo->prepare('SELECT id FROM bots WHERE id = ? LIMIT 1');
            $bStmt->execute([$inputBotId]);
            if ($bStmt->fetch()) {
                $botId = $inputBotId;
            }
        } elseif ($hasValidPreviewToken) {
            $botId = $inputBotId;
        }
    }

    if ($botId <= 0) {
        error_log('[Security][chat.php] Denied unauthenticated chat request from ' . $clientIp);
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'error' => 'API key or authorized session is required'
        ]);
        exit;
    }

    WidgetSecurity::enforceCorsAndOrigin($pdo, $botId, 'POST, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);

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
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'error' => 'Bot not found or inactive.'
        ]);
        exit;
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
    error_log('Chat API error: ' . $e->getMessage());
    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => 'Failed to process chat request.'
    ]);
}
