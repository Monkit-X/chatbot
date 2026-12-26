<?php

declare(strict_types=1);

while (ob_get_level() > 0) {
    @ob_end_clean();
}

header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache, no-transform');
header('Connection: keep-alive');
header('X-Accel-Buffering: no');

ob_implicit_flush(true);

function sendSseEvent(string $event, array $data): void {
    echo "event: {$event}\n";
    echo "data: " . json_encode($data) . "\n\n";
    if (ob_get_level() > 0) {
        @ob_flush();
    }
    flush();
}

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Database\Database;
use App\Security\WidgetSecurity;

WidgetSecurity::handlePreflight('GET, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);
WidgetSecurity::emitPermittedOriginOnError('GET, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);

try {
    $apiKey = trim((string) ($_GET['key'] ?? $_GET['api_key'] ?? ''));
    $sessionId = trim((string) ($_GET['session_id'] ?? ''));
    $lastId = isset($_GET['last_id']) ? (int) $_GET['last_id'] : 0;

    if ($apiKey === '' || $sessionId === '') {
        sendSseEvent('error', ['error' => 'API key and session_id are required']);
        exit;
    }

    $pdo = Database::getConnection();

    $keyStmt = $pdo->prepare(
        'SELECT b.id as bot_id, b.organization_id
         FROM api_keys k
         INNER JOIN bots b ON b.id = k.bot_id
         WHERE k.public_key = ? AND k.status = "active"
         LIMIT 1'
    );
    $keyStmt->execute([$apiKey]);
    $bot = $keyStmt->fetch(PDO::FETCH_ASSOC);

    if (!$bot) {
        sendSseEvent('error', ['error' => 'Invalid API key']);
        exit;
    }

    $botId = (int) $bot['bot_id'];
    WidgetSecurity::enforceCorsAndOrigin($pdo, $botId, 'GET, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS, true);
    $maxSeconds = 25; // Keep stream open for 25s, then let client seamlessly reconnect
    $startTime = time();

    sendSseEvent('connected', ['status' => 'connected', 'timestamp' => gmdate('Y-m-d\TH:i:s\Z')]);

    while ((time() - $startTime) < $maxSeconds) {
        if (connection_aborted()) {
            break;
        }

        // Check conversation status
        $cStmt = $pdo->prepare('SELECT id, status, (assigned_user_id IS NOT NULL) AS has_assignee FROM conversations WHERE bot_id = ? AND session_id = ? AND deleted_at IS NULL LIMIT 1');
        $cStmt->execute([$botId, $sessionId]);
        $convo = $cStmt->fetch(PDO::FETCH_ASSOC);

        if ($convo) {
            $conversationId = (int) $convo['id'];
            $currentStatus = (string) $convo['status'];
            $agentConnected = ($currentStatus === 'human') && ((int) ($convo['has_assignee'] ?? 0) === 1);
            $handoverState = $currentStatus === 'human'
                ? ($agentConnected ? 'agent_connected' : 'waiting_for_agent')
                : ($currentStatus === 'resolved' ? 'resolved' : 'ai');

            // Fetch new messages since lastId
            $mStmt = $pdo->prepare(
                'SELECT m.id, m.role, m.content, m.is_human, u.name as author_name, m.created_at
                 FROM messages m
                 LEFT JOIN users u ON u.id = m.author_user_id
                 WHERE m.conversation_id = ? AND m.id > ?
                 ORDER BY m.id ASC'
            );
            $mStmt->execute([$conversationId, $lastId]);
            $newMessages = $mStmt->fetchAll(PDO::FETCH_ASSOC);

            if (!empty($newMessages)) {
                foreach ($newMessages as $msg) {
                    $lastId = max($lastId, (int) $msg['id']);
                    sendSseEvent('message', [
                        'id' => (int) $msg['id'],
                        'conversation_id' => $conversationId,
                        'role' => $msg['role'],
                        'content' => $msg['content'],
                        'is_human' => (bool) $msg['is_human'],
                        'author_name' => (!empty($msg['author_name']) && !str_contains((string) $msg['author_name'], '@')) ? $msg['author_name'] : 'Support Agent',
                        'created_at' => $msg['created_at'],
                        'status' => $currentStatus,
                        'handover_state' => $handoverState,
                        'agent_connected' => $agentConnected
                    ]);
                }
            } else {
                // Heartbeat
                sendSseEvent('ping', [
                    'timestamp' => time(),
                    'status' => $currentStatus,
                    'handover_state' => $handoverState,
                    'agent_connected' => $agentConnected
                ]);
            }
        } else {
            sendSseEvent('ping', [
                'timestamp' => time(),
                'status' => 'open',
                'handover_state' => 'ai',
                'agent_connected' => false
            ]);
        }

        sleep(1);
    }

} catch (Throwable $e) {
    error_log('Widget stream error: ' . $e->getMessage());
    sendSseEvent('error', ['error' => 'Stream interrupted.']);
}

