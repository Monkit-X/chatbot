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
        'SELECT id, status
         FROM conversations
         WHERE bot_id = ?
         AND session_id = ?
         LIMIT 1'
    );
    $stmt->execute([$botId, $sessionId]);
    $conversation = $stmt->fetch();

    if (!$conversation) {
        $stmt = $pdo->prepare(
            'INSERT INTO conversations (bot_id, session_id, title, status) VALUES (?, ?, ?, "open")'
        );
        $stmt->execute([
            $botId,
            $sessionId,
            substr($message, 0, 100)
        ]);
        $conversationId = (int)$pdo->lastInsertId();
        $conversationStatus = 'open';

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

        $upd = $pdo->prepare('UPDATE conversations SET updated_at = CURRENT_TIMESTAMP WHERE id = ?');
        $upd->execute([$conversationId]);

        sendEvent([
            'type' => 'status',
            'status' => 'waiting_for_agent',
            'message' => 'Connected to agent. Waiting for reply...'
        ]);

        sendEvent([
            'type' => 'mode',
            'mode' => 'human',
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
     * GREETING SHORTCUT
     * ==========================================
     */
    $normalizedMessage = strtolower(preg_replace('/[^a-z0-9\s]/i', '', $message));
    $normalizedMessage = trim(preg_replace('/\s+/', ' ', $normalizedMessage));

    $greetings = [
        'hi', 'hello', 'hey', 'hii', 'hiii', 'helo', 'hola',
        'namaste', 'good morning', 'good afternoon', 'good evening'
    ];

    if (in_array($normalizedMessage, $greetings, true)) {
        // Sanitize greeting from bot record, removing any stray punctuation (e.g. "Hello!,.")
        $welcomeMessage = trim((string)($bot['welcome_message'] ?? ''));
        $welcomeMessage = preg_replace('/Hello!\s*[,.]+\s*How can I assist you today\?/i', 'Hello! How can I assist you today?', $welcomeMessage);
        $welcomeMessage = preg_replace('/([!?.])\s*[,.]+\s*([A-Za-z])/u', '$1 $2', $welcomeMessage);
        if ($welcomeMessage === '') {
            $welcomeMessage = 'Hello! How can I assist you today?';
        }

        // Save assistant greeting
        $stmt = $pdo->prepare('INSERT INTO messages (conversation_id, role, content) VALUES (?, "assistant", ?)');
        $stmt->execute([$conversationId, $welcomeMessage]);
        $greetingMessageId = (int) $pdo->lastInsertId();

        // Update conversation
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
            'content' => $welcomeMessage
        ]);

        sendEvent([
            'type' => 'done',
            'message_id' => $greetingMessageId,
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
     * COMMON PLEASANTRIES FAST-PATH
     * ==========================================
     */
    $pleasantries = [
        'thanks' => "You're welcome! Let me know if you need any more help.",
        'thank you' => "You're very welcome! Feel free to ask if you have any other questions.",
        'thank you so much' => "You're very welcome! Happy to help.",
        'thx' => "You're welcome!",
        'thanks a lot' => "You're welcome! Let me know if you need anything else.",
        'bye' => "Goodbye! Have a great day!",
        'goodbye' => "Goodbye! Have a wonderful day ahead!",
        'see you' => "Take care! Feel free to reach out anytime.",
        'cya' => "Take care! Have a great day!",
        'ok' => "Great! Let me know if you have any other questions.",
        'okay' => "Glad I could assist! Feel free to ask anything else.",
        'got it' => "Understood! Let me know if you'd like to explore anything else.",
        'cool' => "Awesome! Let me know how else I can help.",
        'great' => "Happy to help! Let me know if there's anything else you need."
    ];

    if (isset($pleasantries[$normalizedMessage])) {
        $reply = $pleasantries[$normalizedMessage];

        $stmt = $pdo->prepare('INSERT INTO messages (conversation_id, role, content) VALUES (?, "assistant", ?)');
        $stmt->execute([$conversationId, $reply]);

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
            'content' => $reply
        ]);

        sendEvent([
            'type' => 'done',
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
     * LOAD RECENT HISTORY (Last 6 messages)
     * ==========================================
     */
    $stmt = $pdo->prepare(
        'SELECT role, content
         FROM messages
         WHERE conversation_id = ?
         ORDER BY id DESC
         LIMIT 6'
    );
    $stmt->execute([$conversationId]);
    $history = array_reverse($stmt->fetchAll());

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

    if ($kbOnlyMode && $ragContext === '') {
        $abstentionReply = "I couldn't find this information in the provided Knowledge Base.";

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
     * BUILD LLM MESSAGES
     * ==========================================
     */
    $messages = [];

    $systemPrompt = trim((string)($bot['system_prompt'] ?? ''));
    if ($systemPrompt === '') {
        $systemPrompt = "You are a professional, helpful customer support AI assistant. Answer accurately and concisely based on the business knowledge.";
    }

    $botLanguage = trim((string)($bot['language'] ?? 'English'));
    if ($botLanguage !== '' && strtolower($botLanguage) !== 'english') {
        $systemPrompt .= "\n\nLanguage Instruction: Respond primarily in {$botLanguage} unless the user explicitly writes and requests another language.";
    }

    if (isset($input['visitor']) && is_array($input['visitor'])) {
        $vParts = [];
        $vName = mb_substr(trim((string) ($input['visitor']['name'] ?? '')), 0, 100);
        $vEmail = mb_substr(trim((string) ($input['visitor']['email'] ?? '')), 0, 150);
        $vPhone = mb_substr(trim((string) ($input['visitor']['phone'] ?? '')), 0, 40);
        if ($vName !== '') $vParts[] = "Name: {$vName}";
        if ($vEmail !== '') $vParts[] = "Email: {$vEmail}";
        if ($vPhone !== '') $vParts[] = "Phone: {$vPhone}";
        if (!empty($vParts)) {
            $systemPrompt .= "\n\nCURRENT VISITOR DETAILS:\n" . implode(', ', $vParts) . ". Address the visitor naturally when helpful without repeating their private details unnecessarily.";
        }
    }

    if ($ragContext !== '') {
        if ($kbOnlyMode) {
            $systemPrompt .= "\n\nSTRICT KNOWLEDGE BASE RULES:\n" .
                "1. Treat the KNOWLEDGE BASE CONTEXT below as your ONLY authoritative source of truth.\n" .
                "2. Answer ONLY using facts, numbers, dates, prices, and policies explicitly stated in the context.\n" .
                "3. Do NOT use outside or general training knowledge, and do NOT guess, assume, or invent missing details.\n" .
                "4. When helpful, mention the source document title shown in [Source: ...].\n" .
                "5. If the context does not contain enough information to answer, reply exactly: \"I couldn't find this information in the provided Knowledge Base.\"\n\n" .
                "KNOWLEDGE BASE CONTEXT:\n" . $ragContext;
        } else {
            $systemPrompt .= "\n\nKNOWLEDGE BASE CONTEXT (PRIMARY SOURCE):\n" .
                $ragContext . "\n\n" .
                "Prioritize the Knowledge Base context above when answering. Preserve exact facts, numbers, and policies from the sources. " .
                "If the information is not in the context, state clearly that you do not have that specific information in the Knowledge Base.";
        }
    } else {
        $systemPrompt .= "\n\nNote: No matching documents were found in the knowledge base for this specific query. " .
            "Do NOT guess or invent company-specific policies, prices, or facts; if you do not have that specific information, politely state that you do not know.";
    }

    $messages[] = [
        'role' => 'system',
        'content' => $systemPrompt
    ];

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
        $kbOnlyMode ? ['temperature' => 0.1] : []
    );

    /*
     * ==========================================
     * SAVE ASSISTANT MESSAGE
     * ==========================================
     */
    // Concurrency protection: verify status hasn't transitioned to human mid-stream
    $liveStatusStmt = $pdo->prepare('SELECT status FROM conversations WHERE id = ? LIMIT 1');
    $liveStatusStmt->execute([$conversationId]);
    $currentLiveStatus = (string) $liveStatusStmt->fetchColumn();

    if ($currentLiveStatus === 'human') {
        sendEvent([
            'type' => 'mode',
            'mode' => 'human',
            'message' => 'Conversation transferred to human agent.'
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
