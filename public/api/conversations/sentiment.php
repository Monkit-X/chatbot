<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\AutomationEngine;
use App\Services\SentimentService;
use App\Services\SubscriptionEntitlementService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('conversations.manage');

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $organizationId = SaaSAuth::organizationId();
    $db = Database::getConnection();

    SubscriptionEntitlementService::enforceFeatureAccess($db, $organizationId, 'sentiment_analysis');

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_POST;
    }
    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

    $text = trim((string)($input['text'] ?? $input['message'] ?? ''));
    $conversationId = isset($input['conversation_id']) ? (int)$input['conversation_id'] : 0;

    if ($text === '' && $conversationId > 0) {
        // Fetch last user message from conversation
        $mStmt = $db->prepare('
            SELECT m.content
            FROM messages m
            INNER JOIN conversations c ON c.id = m.conversation_id
            INNER JOIN bots b ON b.id = c.bot_id
            WHERE c.id = ? AND b.organization_id = ? AND c.deleted_at IS NULL AND m.role = "user"
            ORDER BY m.id DESC
            LIMIT 1
        ');
        $mStmt->execute([$conversationId, $organizationId]);
        $text = (string)$mStmt->fetchColumn();
    }

    if ($text === '') {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Message text is required for sentiment analysis']);
        exit;
    }

    $useLLM = !isset($input['use_llm']) || (bool)$input['use_llm'];
    $analysis = SentimentService::analyze($text, $useLLM);

    // If conversation specified, update sentiment tracking
    if ($conversationId > 0) {
        $upd = $db->prepare('
            UPDATE conversations c
            INNER JOIN bots b ON b.id = c.bot_id
            SET c.sentiment = :sentiment,
                c.sentiment_score = :score,
                c.updated_at = CURRENT_TIMESTAMP
            WHERE c.id = :conv_id AND b.organization_id = :org_id AND c.deleted_at IS NULL
        ');
        $upd->execute([
            ':sentiment' => $analysis['sentiment'],
            ':score' => $analysis['score'],
            ':conv_id' => $conversationId,
            ':org_id' => $organizationId
        ]);

        // If urgent or negative, trigger automation event
        if ($analysis['sentiment'] === 'urgent' || $analysis['sentiment'] === 'negative') {
            AutomationEngine::handleEvent('message.received', [
                'conversation_id' => $conversationId,
                'content' => $text,
                'sentiment' => $analysis['sentiment'],
                'sentiment_score' => $analysis['score'],
                'is_urgent' => $analysis['is_urgent']
            ], $organizationId);
        }
    }

    echo json_encode([
        'success' => true,
        'sentiment' => $analysis['sentiment'],
        'score' => $analysis['score'],
        'is_urgent' => $analysis['is_urgent'],
        'confidence' => $analysis['confidence'],
        'source' => $analysis['source']
    ]);
} catch (Throwable $e) {
    error_log('Sentiment analysis error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to analyze sentiment.'
    ]);
}
