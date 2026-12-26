<?php

// Disable all output buffering so tokens and status events reach the client immediately
while (ob_get_level() > 0) {
    @ob_end_clean();
}

header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache, no-transform');
header('Connection: keep-alive');
header('X-Accel-Buffering: no');
header('Content-Encoding: none');

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../app/Services/OllamaService.php';
require_once __DIR__ . '/../../app/Services/RAGService.php';

use App\Config\Config;
use App\Security\RateLimiter;
use App\Security\WidgetSecurity;
use App\Services\SystemSettingsService;

WidgetSecurity::handlePreflight('POST, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);
WidgetSecurity::emitPermittedOriginOnError('POST, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);
SystemSettingsService::enforceMaintenance(true);

$streamSlotHandle = null;
register_shutdown_function(static function () use (&$streamSlotHandle): void {
    RateLimiter::releaseStreamSlot($streamSlotHandle);
});

ob_implicit_flush(true);

$timeStart = microtime(true);
$retrievalMs = 0;
$ttftMs = null;

function sendEvent(array $data): void {
    echo "data: " . json_encode($data) . "\n\n";
    if (ob_get_level() > 0) {
        @ob_flush();
    }
    flush();
}

try {
    /*
     * ==========================================
     * REQUEST METHOD
     * ==========================================
     */
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        sendEvent([
            'type' => 'error',
            'error' => 'Method not allowed'
        ]);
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

    $message = trim((string)($input['message'] ?? ''));
    $apiKey = trim((string)($input['api_key'] ?? ''));

    // Rate Limiting & SSE Timeout via SystemSettingsService (concurrency slot acquired post-auth per tenant)
    $clientIp = RateLimiter::getClientIp();
    $rawSessForRate = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($input['session_id'] ?? ''));
    $rateLimitKey = 'chat_stream:' . $clientIp . ($rawSessForRate !== '' ? (':' . substr($rawSessForRate, 0, 32)) : '');
    $chatRpmLimit = RateLimiter::limitFor('rate_limit_chat_rpm', 60);
    RateLimiter::enforce($rateLimitKey, $chatRpmLimit, 60, true);

    $sseTimeout = SystemSettingsService::getInteger('sse_timeout_seconds', 180);
    @set_time_limit($sseTimeout);

    /*
     * ==========================================
     * VALIDATE MESSAGE
     * ==========================================
     */
    if ($message === '') {
        http_response_code(400);
        sendEvent([
            'type' => 'error',
            'error' => 'Message is required'
        ]);
        exit;
    }

    /*
     * ==========================================
     * DATABASE CONNECTION & API KEY RESOLUTION
     * ==========================================
     */
    $pdo = \App\Database\Database::getConnection();

    $inputBotId = (int) ($input['bot_id'] ?? 0);
    $botId = 0;
    $organizationId = 0;

    // Check for explicit preview token (requires configured APP_KEY, never hardcoded fallback)
    $previewToken = trim((string) ($input['preview_token'] ?? ($_SERVER['HTTP_X_PREVIEW_TOKEN'] ?? '')));
    $hasValidPreviewToken = false;
    $appKey = trim((string) Config::get('APP_KEY', ''));
    if ($appKey !== '' && $previewToken !== '' && $inputBotId > 0 && str_contains($previewToken, '.')) {
        [$ts, $tokenHash] = explode('.', $previewToken, 2);
        $tokenTime = (int) $ts;
        if (abs(time() - $tokenTime) <= 7200) { // 2 hours validity
            $expectedHash = hash_hmac('sha256', "preview:{$inputBotId}:{$tokenTime}", $appKey);
            if (hash_equals($expectedHash, $tokenHash)) {
                $hasValidPreviewToken = true;
            }
        }
    }

    if ($apiKey !== '') {
        $stmt = $pdo->prepare(
            'SELECT ak.bot_id, b.organization_id
             FROM api_keys ak
             INNER JOIN bots b ON b.id = ak.bot_id
             WHERE ak.public_key = ?
             AND ak.status = "active"
             LIMIT 1'
        );
        $stmt->execute([$apiKey]);
        $apiKeyRecord = $stmt->fetch();

        if (!$apiKeyRecord) {
            http_response_code(401);
            sendEvent([
                'type' => 'error',
                'error' => 'Invalid API key'
            ]);
            exit;
        }

        $botId = (int) $apiKeyRecord['bot_id'];
        $organizationId = (int) ($apiKeyRecord['organization_id'] ?? 0);
    } elseif ($inputBotId > 0) {
        // Authenticated customer dashboard session, admin session, or validated preview token
        if (\App\Auth\SaaSAuth::isLoggedIn()) {
            $userOrgId = \App\Auth\SaaSAuth::organizationId();
            $bStmt = $pdo->prepare('SELECT id, organization_id FROM bots WHERE id = ? AND organization_id = ? LIMIT 1');
            $bStmt->execute([$inputBotId, $userOrgId]);
            $bRow = $bStmt->fetch();
            if ($bRow) {
                $botId = (int) $bRow['id'];
                $organizationId = (int) ($bRow['organization_id'] ?? $userOrgId);
            }
        } elseif (\App\Auth\AdminAuth::check()) {
            $bStmt = $pdo->prepare('SELECT id, organization_id FROM bots WHERE id = ? LIMIT 1');
            $bStmt->execute([$inputBotId]);
            $bRow = $bStmt->fetch();
            if ($bRow) {
                $botId = (int) $bRow['id'];
                $organizationId = (int) ($bRow['organization_id'] ?? 0);
            }
        } elseif ($hasValidPreviewToken) {
            $bStmt = $pdo->prepare('SELECT id, organization_id FROM bots WHERE id = ? LIMIT 1');
            $bStmt->execute([$inputBotId]);
            $bRow = $bStmt->fetch();
            if ($bRow) {
                $botId = (int) $bRow['id'];
                $organizationId = (int) ($bRow['organization_id'] ?? 0);
            }
        }
    }

    /*
     * ==========================================
     * VALIDATE API KEY OR AUTHORIZED BOT ACCESS
     * ==========================================
     */
    if ($botId <= 0) {
        http_response_code(401);
        sendEvent([
            'type' => 'error',
            'error' => 'API key or authorized session is required'
        ]);
        exit;
    }

    /*
     * ==========================================
     * DOMAIN VERIFICATION & CORS (MUST RUN BEFORE ANY sendEvent OUTPUT!)
     * ==========================================
     */
    WidgetSecurity::enforceCorsAndOrigin($pdo, $botId, 'POST, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS, true);

    // Tenant-isolated concurrent SSE stream guard (fail-closed if shared locking unavailable)
    $maxConcurrent = RateLimiter::limitFor('max_concurrent_streams', 10);
    $slotBucket = $organizationId > 0
        ? ('tenant:' . $organizationId)
        : ('bot:' . $botId . ':ip:' . $clientIp);
    $slotResult = RateLimiter::tryAcquireStreamSlot($slotBucket, $maxConcurrent);
    if (!$slotResult['acquired']) {
        if ($slotResult['reason'] === 'lock_unavailable') {
            http_response_code(503);
            sendEvent([
                'type' => 'error',
                'code' => 'STREAM_CONCURRENCY_UNAVAILABLE',
                'error' => 'Streaming concurrency control is temporarily unavailable. Please retry shortly.'
            ]);
        } else {
            http_response_code(429);
            sendEvent([
                'type' => 'error',
                'error' => 'Too many concurrent chat streams. Please retry momentarily.'
            ]);
        }
        exit;
    }
    $streamSlotHandle = $slotResult['handle'];

    // Immediately signal understanding to the client for instant UI feedback
    sendEvent([
        'type' => 'status',
        'status' => 'understanding',
        'message' => 'Understanding your question...'
    ]);

    /*
     * ==========================================
     * SESSION ID
     * ==========================================
     */
    $sessionId = trim((string)($input['session_id'] ?? ''));
    if ($sessionId === '') {
        $sessionId = bin2hex(random_bytes(16));
    }

    /*
     * ==========================================
     * LOAD BOT
     * ==========================================
     */
    $stmt = $pdo->prepare(
        'SELECT id, organization_id, status, system_prompt, welcome_message, model, language, COALESCE(kb_only_mode, 1) AS kb_only_mode
         FROM bots
         WHERE id = ?
         LIMIT 1'
    );
    $stmt->execute([$botId]);
    $bot = $stmt->fetch();

    if (!$bot) {
        throw new Exception('Bot not found.');
    }

    $botOrgId = (int) ($bot['organization_id'] ?? 0);
    if ($botOrgId > 0) {
        $sub = \App\Services\SubscriptionEntitlementService::getSubscription($pdo, $botOrgId);
        if (!\App\Services\SubscriptionEntitlementService::isSubscriptionOperational($sub) || $bot['status'] === 'paused') {
            sendEvent([
                'type' => 'error',
                'error' => 'Subscription inactive or trial expired. Please contact the administrator.'
            ]);
            exit;
        }
        \App\Services\SubscriptionEntitlementService::enforceMessageLimit($pdo, $botOrgId, true);
    }

    /*
     * ==========================================
     * FIND OR CREATE CONVERSATION & TRACK VISITOR
     * ==========================================
     */
    if ($botOrgId > 0) {
        $vsStmt = $pdo->prepare(
            'INSERT INTO visitor_sessions 
                (organization_id, bot_id, session_id, ip_address, first_seen_at, last_seen_at)
             VALUES 
                (?, ?, ?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
             ON DUPLICATE KEY UPDATE 
                ip_address = VALUES(ip_address),
                last_seen_at = CURRENT_TIMESTAMP'
        );
        $vsStmt->execute([$botOrgId, $botId, $sessionId, $clientIp]);
    }

    $stmt = $pdo->prepare(
        'SELECT id, status, assigned_user_id
         FROM conversations
         WHERE bot_id = ?
         AND session_id = ?
         AND deleted_at IS NULL
         LIMIT 1'
    );
    $stmt->execute([$botId, $sessionId]);
    $conversation = $stmt->fetch();

    if (!$conversation) {
        $stmt = $pdo->prepare(
            'INSERT INTO conversations (bot_id, session_id, title, status, is_read) VALUES (?, ?, ?, "open", 0)'
        );
        $stmt->execute([
            $botId,
            $sessionId,
            substr($message, 0, 100)
        ]);
        $conversationId = (int)$pdo->lastInsertId();
        $conversationStatus = 'open';
        $assignedUserId = 0;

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
        $conversationId = (int)$conversation['id'];
        $conversationStatus = (string)($conversation['status'] ?? 'open');
        $assignedUserId = $conversation['assigned_user_id'] !== null ? (int)$conversation['assigned_user_id'] : 0;
    }

    /*
     * ==========================================
     * HUMAN HANDOVER SAFETY CHECK
     * If conversation is in 'human' mode, NO AI response
     * may be generated. Save user message and wait for staff.
     * ==========================================
     */
    if ($conversationStatus === 'human') {
        $stmt = $pdo->prepare(
            'INSERT INTO messages (conversation_id, role, content) VALUES (?, "user", ?)'
        );
        $stmt->execute([$conversationId, $message]);

        if ($botOrgId > 0) {
            \App\Services\AutomationEngine::handleEvent('message.received', [
                'conversation_id' => $conversationId,
                'message' => $message,
                'content' => $message,
                'role' => 'user',
                'bot_id' => $botId,
                'session_id' => $sessionId,
            ], $botOrgId);
        }

        $upd = $pdo->prepare('UPDATE conversations SET is_read = 0, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
        $upd->execute([$conversationId]);

        $agentConnected = !empty($assignedUserId) && $assignedUserId > 0;
        sendEvent([
            'type' => 'status',
            'status' => $agentConnected ? 'agent_connected' : 'waiting_for_agent',
            'agent_connected' => $agentConnected,
            'message' => $agentConnected
                ? 'A support agent is connected and will reply shortly.'
                : 'Waiting for an available support agent...'
        ]);

        sendEvent([
            'type' => 'mode',
            'mode' => 'human',
            'handover_state' => $agentConnected ? 'agent_connected' : 'waiting_for_agent',
            'agent_connected' => $agentConnected,
            'conversation_id' => $conversationId,
            'session_id' => $sessionId
        ]);

        sendEvent([
            'type' => 'done',
            'mode' => 'human',
            'sources' => [],
            'timings' => [
                'retrieval_ms' => 0,
                'ttft_ms' => 0,
                'total_ms' => round((microtime(true) - $timeStart) * 1000)
            ]
        ]);

        exit;
    }

    /*
     * ==========================================
     * SAVE USER MESSAGE
     * ==========================================
     */
    $stmt = $pdo->prepare(
        'INSERT INTO messages (conversation_id, role, content) VALUES (?, "user", ?)'
    );
    $stmt->execute([$conversationId, $message]);
    $userMsgId = (int) $pdo->lastInsertId();
    $pdo->prepare('UPDATE conversations SET is_read = 0, updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$conversationId]);

    if ($botOrgId > 0) {
        \App\Services\AutomationEngine::handleEvent('message.received', [
            'conversation_id' => $conversationId,
            'message' => $message,
            'content' => $message,
            'role' => 'user',
            'bot_id' => $botId,
            'session_id' => $sessionId,
        ], $botOrgId);
    }

    /*
     * ==========================================
     * SAFE SMALLTALK FAST-PATH (Pure greetings & phatics only)
     * ==========================================
     */
    $smalltalk = \App\Services\PromptBuilder::matchPureSmalltalk($message, $bot);
    if ($smalltalk !== null) {
        $quickReply = $smalltalk['reply'];

        $stmt = $pdo->prepare('INSERT INTO messages (conversation_id, role, content) VALUES (?, "assistant", ?)');
        $stmt->execute([$conversationId, $quickReply]);
        $quickMessageId = (int) $pdo->lastInsertId();

        $stmt = $pdo->prepare('UPDATE conversations SET updated_at = CURRENT_TIMESTAMP WHERE id = ?');
        $stmt->execute([$conversationId]);

        sendEvent([
            'type' => 'status',
            'status' => 'generating',
            'message' => 'Writing the answer...'
        ]);

        sendEvent([
            'type' => 'start',
            'session_id' => $sessionId,
            'conversation_id' => $conversationId
        ]);

        sendEvent([
            'type' => 'token',
            'content' => $quickReply
        ]);

        sendEvent([
            'type' => 'done',
            'message_id' => $quickMessageId,
            'sources' => [],
            'timings' => [
                'retrieval_ms' => 0,
                'ttft_ms' => round((microtime(true) - $timeStart) * 1000),
                'total_ms' => round((microtime(true) - $timeStart) * 1000)
            ]
        ]);

        exit;
    }

    /*
     * ==========================================
     * LOAD CLEAN HISTORY & ROLLING SUMMARY
     * ==========================================
     */
    $memory = \App\Services\ConversationMemoryService::loadForTurn(
        $pdo,
        $botOrgId,
        $botId,
        (int) $conversationId,
        $userMsgId,
        $message
    );
    $history = $memory['recent_history'];

    /*
     * ==========================================
     * RAG KNOWLEDGE RETRIEVAL
     * ==========================================
     */
    sendEvent([
        'type' => 'status',
        'status' => 'retrieving',
        'message' => 'Searching your documents...'
    ]);

    $tRagStart = microtime(true);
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
        'request_source' => 'widget_stream',
    ]);

    try {
        $rag = new RAGService();
        $ragDiag = $rag->retrieveWithDiagnostics($message, $botId, null, $botOrgId, $history);
        $retrievedDocs = $ragDiag['documents'] ?? [];
        $ragContext = $rag->buildContext($retrievedDocs);
        $sources = $rag->getSources($retrievedDocs);
    } catch (Throwable $ragError) {
        error_log('chat-stream RAG failure: ' . $ragError->getMessage());
        $ragDiag['had_error'] = true;
        $ragDiag['error_message'] = $ragError->getMessage();
        $ragContext = '';
        $sources = [];
    }

    $retrievalMs = round((microtime(true) - $tRagStart) * 1000);

    if ($ragDiag['had_error'] && $kbOnlyMode && $ragContext === '') {
        RAGService::logGroundingDecision($botOrgId, $botId, 'rag_error', [], 0, 'widget_stream');
        $errReply = 'I encountered a temporary Knowledge Base search error. Please try again in a moment.';

        $stmt = $pdo->prepare('INSERT INTO messages (conversation_id, role, content) VALUES (?, "assistant", ?)');
        $stmt->execute([$conversationId, $errReply]);

        $stmt = $pdo->prepare('UPDATE conversations SET updated_at = CURRENT_TIMESTAMP WHERE id = ?');
        $stmt->execute([$conversationId]);

        sendEvent(['type' => 'status', 'status' => 'generating', 'message' => 'Writing the answer...']);
        sendEvent(['type' => 'start', 'session_id' => $sessionId, 'conversation_id' => $conversationId]);
        sendEvent(['type' => 'token', 'content' => $errReply]);
        sendEvent([
            'type' => 'done',
            'sources' => [],
            'retrieval_error' => true,
            'timings' => [
                'retrieval_ms' => $retrievalMs,
                'ttft_ms' => round((microtime(true) - $timeStart) * 1000),
                'total_ms' => round((microtime(true) - $timeStart) * 1000)
            ]
        ]);
        exit;
    }

    if ($kbOnlyMode && !$ragDiag['has_indexed_docs'] && $ragDiag['has_pending_docs']) {
        RAGService::logGroundingDecision($botOrgId, $botId, 'pending_docs', [], 0, 'widget_stream');
        $pendingReply = 'Your Knowledge Base documents are still being processed and indexed. Please try again in a few moments.';

        $stmt = $pdo->prepare('INSERT INTO messages (conversation_id, role, content) VALUES (?, "assistant", ?)');
        $stmt->execute([$conversationId, $pendingReply]);

        $stmt = $pdo->prepare('UPDATE conversations SET updated_at = CURRENT_TIMESTAMP WHERE id = ?');
        $stmt->execute([$conversationId]);

        sendEvent(['type' => 'status', 'status' => 'generating', 'message' => 'Writing the answer...']);
        sendEvent(['type' => 'start', 'session_id' => $sessionId, 'conversation_id' => $conversationId]);
        sendEvent(['type' => 'token', 'content' => $pendingReply]);
        sendEvent([
            'type' => 'done',
            'sources' => [],
            'kb_indexing_pending' => true,
            'timings' => [
                'retrieval_ms' => $retrievalMs,
                'ttft_ms' => round((microtime(true) - $timeStart) * 1000),
                'total_ms' => round((microtime(true) - $timeStart) * 1000)
            ]
        ]);
        exit;
    }

    if (!empty($ragDiag['clarification_prompt']) || ($kbOnlyMode && $ragContext === '')) {
        $isClarification = !empty($ragDiag['clarification_prompt']);
        RAGService::logGroundingDecision($botOrgId, $botId, $isClarification ? 'clarify' : 'abstain', $retrievedDocs ?? [], 0, 'widget_stream');
        $abstentionReply = $isClarification
            ? (string) $ragDiag['clarification_prompt']
            : "I couldn't find this information in the provided Knowledge Base.";

        $stmt = $pdo->prepare('INSERT INTO messages (conversation_id, role, content) VALUES (?, "assistant", ?)');
        $stmt->execute([$conversationId, $abstentionReply]);

        $stmt = $pdo->prepare('UPDATE conversations SET updated_at = CURRENT_TIMESTAMP WHERE id = ?');
        $stmt->execute([$conversationId]);

        sendEvent([
            'type' => 'status',
            'status' => 'generating',
            'message' => 'Writing the answer...'
        ]);

        sendEvent([
            'type' => 'start',
            'session_id' => $sessionId,
            'conversation_id' => $conversationId
        ]);

        sendEvent([
            'type' => 'token',
            'content' => $abstentionReply
        ]);

        sendEvent([
            'type' => 'done',
            'sources' => [],
            'kb_only_abstained' => true,
            'timings' => [
                'retrieval_ms' => $retrievalMs,
                'ttft_ms' => round((microtime(true) - $timeStart) * 1000),
                'total_ms' => round((microtime(true) - $timeStart) * 1000)
            ]
        ]);

        exit;
    }

    /*
     * ==========================================
     * BUILD OPTIMIZED LLM MESSAGES & TELEMETRY
     * ==========================================
     */
    RAGService::logGroundingDecision($botOrgId, $botId, 'grounded', $retrievedDocs ?? [], strlen($ragContext), 'widget_stream');
    $ragMeta = isset($rag) ? $rag->getLastMeta() : ['cache_hit' => false, 'cache_layer' => 'none', 'overlap_chars_removed' => 0];
    $built = \App\Services\PromptBuilder::build([
        'bot' => $bot,
        'user_message' => $message,
        'history' => $history,
        'summary' => $memory['summary'] ?? '',
        'rag_context' => $ragContext,
        'rag_docs' => $retrievedDocs ?? [],
        'rag_constraints' => $ragDiag['constraints'] ?? [],
        'visitor' => $input['visitor'] ?? [],
        'kb_only_mode' => $kbOnlyMode,
        'channel' => 'widget_stream',
    ]);
    $messages = $built['messages'];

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

    /*
     * ==========================================
     * START STREAM
     * ==========================================
     */
    sendEvent([
        'type' => 'status',
        'status' => 'generating',
        'message' => 'Writing the answer...'
    ]);

    sendEvent([
        'type' => 'start',
        'session_id' => $sessionId,
        'conversation_id' => $conversationId
    ]);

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
        function ($token) use (&$fullReply, &$ttftMs, $timeStart) {
            if ($ttftMs === null) {
                $ttftMs = round((microtime(true) - $timeStart) * 1000);
            }
            $fullReply .= $token;
            sendEvent([
                'type' => 'token',
                'content' => $token
            ]);
        },
        null,
        $built['options']
    );

    /*
     * ==========================================
     * SAVE ASSISTANT MESSAGE
     * ==========================================
     */
    // Concurrency protection: verify status hasn't transitioned to human or been deleted mid-stream
    $liveStatusStmt = $pdo->prepare('SELECT status, deleted_at FROM conversations WHERE id = ? LIMIT 1');
    $liveStatusStmt->execute([$conversationId]);
    $liveConv = $liveStatusStmt->fetch(PDO::FETCH_ASSOC);

    if (!$liveConv || $liveConv['deleted_at'] !== null || (string) ($liveConv['status'] ?? '') === 'human') {
        $isHumanMode = ($liveConv && $liveConv['deleted_at'] === null && (string) ($liveConv['status'] ?? '') === 'human');
        sendEvent([
            'type' => 'mode',
            'mode' => $isHumanMode ? 'human' : 'closed',
            'message' => $isHumanMode ? 'Conversation transferred to human agent.' : 'Conversation is no longer active.'
        ]);
        exit;
    }

    $assistantMessageId = 0;
    if ($fullReply !== '') {
        $lastUsage = \App\Services\AIUsageTracker::getLastUsage();
        $assistantTokenCount = isset($lastUsage['completion_tokens']) ? (int) $lastUsage['completion_tokens'] : null;

        $stmt = $pdo->prepare(
            'INSERT INTO messages (conversation_id, role, content, token_count) VALUES (?, "assistant", ?, ?)'
        );
        $stmt->execute([$conversationId, $fullReply, $assistantTokenCount]);
        $assistantMessageId = (int) $pdo->lastInsertId();
    }

    /*
     * ==========================================
     * UPDATE CONVERSATION
     * ==========================================
     */
    $stmt = $pdo->prepare(
        'UPDATE conversations SET updated_at = CURRENT_TIMESTAMP WHERE id = ?'
    );
    $stmt->execute([$conversationId]);

    /*
     * ==========================================
     * STREAM COMPLETE
     * ==========================================
     */
    $totalMs = round((microtime(true) - $timeStart) * 1000);

    sendEvent([
        'type' => 'done',
        'message_id' => $assistantMessageId,
        'sources' => $sources,
        'timings' => [
            'retrieval_ms' => $retrievalMs,
            'ttft_ms' => $ttftMs ?? $totalMs,
            'total_ms' => $totalMs
        ]
    ]);

} catch (Throwable $e) {
    http_response_code(500);
    sendEvent([
        'type' => 'error',
        'error' => $e->getMessage()
    ]);
} finally {
    RateLimiter::releaseStreamSlot($streamSlotHandle);
    $streamSlotHandle = null;
}
