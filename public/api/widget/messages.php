<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Database\Database;
use App\Security\RateLimiter;
use App\Security\WidgetSecurity;
use App\Services\SystemSettingsService;

WidgetSecurity::handlePreflight('GET, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);
WidgetSecurity::emitPermittedOriginOnError('GET, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);
SystemSettingsService::enforceMaintenance(false);

try {
    $sessRate = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($_GET['session_id'] ?? ''));
    $msgRateKey = 'widget_messages:' . RateLimiter::getClientIp() . ($sessRate !== '' ? (':' . substr($sessRate, 0, 32)) : '');
    RateLimiter::enforce($msgRateKey, max(120, RateLimiter::limitFor('rate_limit_rpm', 120)), 60, false);

    $apiKey = trim((string) ($_GET['key'] ?? $_GET['api_key'] ?? ''));
    $sessionId = trim((string) ($_GET['session_id'] ?? ''));
    $afterId = isset($_GET['after_id']) ? (int) $_GET['after_id'] : 0;

    if ($apiKey === '' || $sessionId === '') {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'API key and session_id are required'
        ]);
        exit;
    }

    $pdo = Database::getConnection();

    // Resolve API key
    $keyStmt = $pdo->prepare(
        'SELECT b.id as bot_id, b.organization_id, b.name as bot_name
         FROM api_keys k
         INNER JOIN bots b ON b.id = k.bot_id
         WHERE k.public_key = ? AND k.status = "active"
         LIMIT 1'
    );
    $keyStmt->execute([$apiKey]);
    $bot = $keyStmt->fetch(PDO::FETCH_ASSOC);

    if (!$bot) {
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'error' => 'Invalid or inactive API key'
        ]);
        exit;
    }

    $botId = (int) $bot['bot_id'];
    WidgetSecurity::enforceCorsAndOrigin($pdo, $botId, 'GET, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);

    // Resolve conversation
    $convoStmt = $pdo->prepare(
        'SELECT id, status, (assigned_user_id IS NOT NULL) AS has_assignee, updated_at
         FROM conversations
         WHERE bot_id = ? AND session_id = ? AND deleted_at IS NULL
         LIMIT 1'
    );
    $convoStmt->execute([$botId, $sessionId]);
    $convo = $convoStmt->fetch(PDO::FETCH_ASSOC);

    if (!$convo) {
        echo json_encode([
            'success' => true,
            'conversation_id' => null,
            'status' => 'open',
            'handover_state' => 'ai',
            'agent_connected' => false,
            'messages' => []
        ]);
        exit;
    }

    $conversationId = (int) $convo['id'];

    // Retrieve messages newer than afterId
    $msgStmt = $pdo->prepare(
        'SELECT 
            m.id,
            m.role,
            m.content,
            m.is_human,
            u.name as author_name,
            m.created_at
         FROM messages m
         LEFT JOIN users u ON u.id = m.author_user_id
         WHERE m.conversation_id = ? AND m.id > ?
         ORDER BY m.id ASC'
    );
    $msgStmt->execute([$conversationId, $afterId]);
    $messages = $msgStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($messages as &$msg) {
        $msg['id'] = (int) $msg['id'];
        $msg['is_human'] = (bool) ($msg['is_human'] ?? false);
    }
    unset($msg);

    $status = (string) ($convo['status'] ?? 'open');
    $agentConnected = ($status === 'human') && ((int) ($convo['has_assignee'] ?? 0) === 1);
    $handoverState = $status === 'human'
        ? ($agentConnected ? 'agent_connected' : 'waiting_for_agent')
        : ($status === 'resolved' ? 'resolved' : 'ai');

    foreach ($messages as &$m) {
        if (!empty($m['is_human']) && (($m['author_name'] ?? '') === '' || str_contains((string) $m['author_name'], '@'))) {
            $m['author_name'] = 'Support Agent';
        }
    }
    unset($m);

    echo json_encode([
        'success' => true,
        'conversation_id' => $conversationId,
        'status' => $status,
        'handover_state' => $handoverState,
        'agent_connected' => $agentConnected,
        'messages' => $messages
    ]);

} catch (Throwable $e) {
    error_log('Widget messages error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to load widget messages.'
    ]);
}

