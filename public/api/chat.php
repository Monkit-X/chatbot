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
        'SELECT id, organization_id, system_prompt, model, language, COALESCE(kb_only_mode, 1) AS kb_only_mode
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
        'SELECT id, status
         FROM conversations
         WHERE bot_id = ?
         AND session_id = ?
         AND deleted_at IS NULL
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
             (bot_id, session_id, title, is_read)
             VALUES (?, ?, ?, 0)'
        );

        $stmt->execute([
            $botId,
            $sessionId,
            substr($message, 0, 100)
        ]);

        $conversationId = $pdo->lastInsertId();
        $conversationStatus = 'open';

    } else {

        $conversationId = $conversation['id'];
        $conversationStatus = (string) ($conversation['status'] ?? 'open');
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
    $userMsgId = (int) $pdo->lastInsertId();
    $pdo->prepare('UPDATE conversations SET is_read = 0, updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$conversationId]);

    /*
    |--------------------------------------------------------------------------
    | Human handover safety check
    |--------------------------------------------------------------------------
    */

    if ($conversationStatus === 'human') {
        if (!empty($bot['organization_id'])) {
            \App\Services\AutomationEngine::handleEvent('message.received', [
                'conversation_id' => (int) $conversationId,
                'message' => $message,
                'content' => $message,
                'role' => 'user',
                'bot_id' => $botId,
                'session_id' => $sessionId,
            ], (int) $bot['organization_id']);
        }

        echo json_encode([
            'success' => true,
            'session_id' => $sessionId,
            'conversation_id' => $conversationId,
            'mode' => 'human',
            'waiting_for_agent' => true,
            'message' => null,
            'sources' => [],
        ]);
        exit;
    }

    $smalltalk = \App\Services\PromptBuilder::matchPureSmalltalk($message, $bot);
    if ($smalltalk !== null) {
        $reply = $smalltalk['reply'];
        $stmt = $pdo->prepare(
            'INSERT INTO messages (conversation_id, role, content, token_count) VALUES (?, "assistant", ?, 0)'
        );
        $stmt->execute([$conversationId, $reply]);
        $pdo->prepare('UPDATE conversations SET updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$conversationId]);

        echo json_encode([
            'success' => true,
            'session_id' => $sessionId,
            'conversation_id' => $conversationId,
            'message' => $reply,
            'sources' => [],
        ]);
        exit;
    }

    /*
    |--------------------------------------------------------------------------
    | Load clean conversation memory & rolling summary
    |--------------------------------------------------------------------------
    */

    $memory = \App\Services\ConversationMemoryService::loadForTurn(
        $pdo,
        (int) $botOrgId,
        (int) $botId,
        (int) $conversationId,
        $userMsgId,
        $message
    );
    $history = $memory['recent_history'];

    /*
    |--------------------------------------------------------------------------
    | Retrieve Knowledge Base Context (Hybrid RAG) & Enforce KB-Only Mode
    |--------------------------------------------------------------------------
    */

    require_once __DIR__ . '/../../app/Services/RAGService.php';
    require_once __DIR__ . '/../../app/Services/OllamaService.php';

    $ragContext = '';
    $sources = [];
    $ragDiag = [
        'documents' => [],
        'had_error' => false,
        'error_message' => null,
        'has_indexed_docs' => false,
        'has_pending_docs' => false,
    ];
    $kbOnlyMode = isset($bot['kb_only_mode'])
        ? ((int) $bot['kb_only_mode'] === 1)
        : \App\Services\SystemSettingsService::getBoolean('kb_only_mode', true);

    $ctxUserId = (isset($_SESSION['saas_authenticated'], $_SESSION['saas_user_id']) && $_SESSION['saas_authenticated'] === true)
        ? (int) $_SESSION['saas_user_id']
        : null;

    \App\Services\AIUsageTracker::setContext([
        'organization_id' => $botOrgId,
        'user_id' => $ctxUserId,
        'bot_id' => $botId,
        'conversation_id' => (int) $conversationId,
        'request_source' => 'widget_chat',
    ]);

    try {
        $rag = new RAGService();
        $ragDiag = $rag->retrieveWithDiagnostics($message, $botId, null, $botOrgId, $history);
        $retrievedDocs = $ragDiag['documents'] ?? [];
        $ragContext = $rag->buildContext($retrievedDocs);
        $sources = $rag->getSources($retrievedDocs);
    } catch (Throwable $ragError) {
        error_log('chat.php RAG failure: ' . $ragError->getMessage());
        $ragDiag['had_error'] = true;
        $ragContext = '';
        $sources = [];
    }

    if ($ragDiag['had_error'] && $kbOnlyMode && $ragContext === '') {
        RAGService::logGroundingDecision($botOrgId, $botId, 'rag_error', [], 0, 'widget_chat');
        $reply = 'I encountered a temporary Knowledge Base search error. Please try again in a moment.';
    } elseif ($kbOnlyMode && !$ragDiag['has_indexed_docs'] && $ragDiag['has_pending_docs']) {
        RAGService::logGroundingDecision($botOrgId, $botId, 'pending_docs', [], 0, 'widget_chat');
        $reply = 'Your Knowledge Base documents are still being processed and indexed. Please try again in a few moments.';
    } elseif (!empty($ragDiag['clarification_prompt'])) {
        RAGService::logGroundingDecision($botOrgId, $botId, 'clarify', [], 0, 'widget_chat');
        $reply = (string) $ragDiag['clarification_prompt'];
    } elseif ($kbOnlyMode && $ragContext === '') {
        RAGService::logGroundingDecision($botOrgId, $botId, 'abstain', $retrievedDocs ?? [], 0, 'widget_chat');
        $reply = "I couldn't find this information in the provided Knowledge Base.";
    } else {
        RAGService::logGroundingDecision($botOrgId, $botId, 'grounded', $retrievedDocs ?? [], strlen($ragContext), 'widget_chat');
        $ragMeta = isset($rag) ? $rag->getLastMeta() : ['cache_hit' => false, 'cache_layer' => 'none', 'overlap_chars_removed' => 0];
        $built = \App\Services\PromptBuilder::build([
            'bot' => $bot,
            'user_message' => $message,
            'history' => $history,
            'summary' => $memory['summary'] ?? '',
            'rag_context' => $ragContext,
            'rag_docs' => $retrievedDocs ?? [],
            'rag_constraints' => $ragDiag['constraints'] ?? [],
            'kb_only_mode' => $kbOnlyMode,
            'channel' => 'widget_chat',
        ]);

        $overlapSaved = (int) ceil(((int) ($ragMeta['overlap_chars_removed'] ?? 0)) / 3.5);
        $cacheHit = !empty($ragMeta['cache_hit']) || !empty($memory['cache_hit']);
        $cacheLayer = !empty($ragMeta['cache_hit'])
            ? (string) ($ragMeta['cache_layer'] ?? 'redis_rag')
            : (!empty($memory['cache_hit']) ? (string) ($memory['cache_layer'] ?? 'redis_summary') : 'miss');

        \App\Services\AIUsageTracker::setContext(array_merge($built['components'], [
            'cache_hit' => $cacheHit ? 1 : 0,
            'cache_layer' => $cacheLayer,
            'estimated_tokens_saved' => max(0, $overlapSaved + ((int) ($memory['filtered_out_count'] ?? 0) * 16)),
            'component_tokens_estimated' => 1,
        ]));

        $botModel = !empty($bot['model']) ? (string) $bot['model'] : null;
        $ollama = new OllamaService($botModel);
        $reply = $ollama->chat($built['messages'], null, $built['options']);
    }

    /*
    |--------------------------------------------------------------------------
    | Concurrency protection: re-check live status before saving AI response
    |--------------------------------------------------------------------------
    */

    $liveStatusStmt = $pdo->prepare('SELECT status, deleted_at FROM conversations WHERE id = ? LIMIT 1');
    $liveStatusStmt->execute([$conversationId]);
    $liveConv = $liveStatusStmt->fetch(PDO::FETCH_ASSOC);

    if (!$liveConv || $liveConv['deleted_at'] !== null || (string) ($liveConv['status'] ?? '') === 'human') {
        $isHumanMode = ($liveConv && $liveConv['deleted_at'] === null && (string) ($liveConv['status'] ?? '') === 'human');
        echo json_encode([
            'success' => true,
            'session_id' => $sessionId,
            'conversation_id' => $conversationId,
            'mode' => $isHumanMode ? 'human' : 'closed',
            'waiting_for_agent' => $isHumanMode,
            'message' => null,
            'sources' => [],
        ]);
        exit;
    }

    /*
    |--------------------------------------------------------------------------
    | Save assistant response
    |--------------------------------------------------------------------------
    */

    $lastUsage = \App\Services\AIUsageTracker::getLastUsage();
    $assistantTokenCount = isset($lastUsage['completion_tokens']) ? (int) $lastUsage['completion_tokens'] : null;

    $stmt = $pdo->prepare(
        'INSERT INTO messages
         (conversation_id, role, content, token_count)
         VALUES (?, "assistant", ?, ?)'
    );

    $stmt->execute([
        $conversationId,
        $reply,
        $assistantTokenCount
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
        'message' => $reply,
        'sources' => $sources
    ]);

} catch (Throwable $e) {
    error_log('Chat API error: ' . $e->getMessage());
    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => 'Failed to process chat request.'
    ]);
}
