<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Database\Database;
use App\Security\RateLimiter;
use App\Security\WidgetSecurity;
use App\Services\SystemSettingsService;

header('Content-Type: application/json; charset=utf-8');

WidgetSecurity::handlePreflight('POST, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);
WidgetSecurity::emitPermittedOriginOnError('POST, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);
SystemSettingsService::enforceMaintenance(false);

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    RateLimiter::enforce('widget_feedback:' . RateLimiter::getClientIp(), 60, 60, false);

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid JSON input']);
        exit;
    }

    $apiKey = trim((string) ($input['api_key'] ?? ''));
    $sessionId = trim((string) ($input['session_id'] ?? ''));
    $messageId = (int) ($input['message_id'] ?? 0);
    $rating = strtolower(trim((string) ($input['rating'] ?? '')));
    $comment = mb_substr(trim((string) ($input['comment'] ?? '')), 0, 500);

    if ($apiKey === '' || $sessionId === '' || $messageId <= 0 || !in_array($rating, ['up', 'down'], true)) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'api_key, session_id, message_id, and rating (up|down) are required.']);
        exit;
    }

    $pdo = Database::getConnection();

    $stmtKey = $pdo->prepare('
        SELECT k.bot_id, b.organization_id
        FROM api_keys k
        INNER JOIN bots b ON b.id = k.bot_id
        WHERE k.public_key = ? AND k.status = "active"
        LIMIT 1
    ');
    $stmtKey->execute([$apiKey]);
    $keyRow = $stmtKey->fetch(PDO::FETCH_ASSOC);
    if (!$keyRow) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Invalid API key']);
        exit;
    }

    $botId = (int) $keyRow['bot_id'];
    $orgId = (int) $keyRow['organization_id'];

    WidgetSecurity::enforceCorsAndOrigin($pdo, $botId, 'POST, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);

    // Verify the message belongs to this bot & visitor session
    $stmtMsg = $pdo->prepare('
        SELECT m.id, m.conversation_id
        FROM messages m
        INNER JOIN conversations c ON c.id = m.conversation_id
        WHERE m.id = ? AND c.bot_id = ? AND c.session_id = ? AND c.deleted_at IS NULL AND m.role = "assistant"
        LIMIT 1
    ');
    $stmtMsg->execute([$messageId, $botId, $sessionId]);
    $msgRow = $stmtMsg->fetch(PDO::FETCH_ASSOC);
    if (!$msgRow) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Assistant message not found for this session.']);
        exit;
    }

    $conversationId = (int) $msgRow['conversation_id'];

    $pdo->beginTransaction();

    $pdo->prepare('UPDATE messages SET feedback = ?, feedback_at = NOW(), feedback_note = ? WHERE id = ?')
        ->execute([$rating, $comment !== '' ? $comment : null, $messageId]);

    $pdo->prepare('
        INSERT INTO widget_feedback (organization_id, bot_id, conversation_id, message_id, session_id, rating, comment)
        VALUES (?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE rating = VALUES(rating), comment = VALUES(comment), created_at = NOW()
    ')->execute([$orgId, $botId, $conversationId, $messageId, $sessionId, $rating, $comment !== '' ? $comment : null]);

    // Recalculate negative feedback flag on conversation
    $stmtNeg = $pdo->prepare('SELECT COUNT(*) FROM messages WHERE conversation_id = ? AND feedback = "down"');
    $stmtNeg->execute([$conversationId]);
    $negCount = (int) ($stmtNeg->fetchColumn() ?: 0);

    $pdo->prepare('UPDATE conversations SET has_negative_feedback = ?, negative_feedback_count = ? WHERE id = ? AND deleted_at IS NULL')
        ->execute([$negCount > 0 ? 1 : 0, $negCount, $conversationId]);

    $pdo->commit();

    echo json_encode([
        'success' => true,
        'message_id' => $messageId,
        'conversation_id' => $conversationId,
        'rating' => $rating,
        'has_negative_feedback' => $negCount > 0,
        'negative_feedback_count' => $negCount,
    ]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Widget feedback error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to save feedback.']);
}
