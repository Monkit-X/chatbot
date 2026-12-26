<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\SubscriptionEntitlementService;
use App\Services\TranslationService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('conversations.manage');

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_POST;
    }
    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

    $messageId = isset($input['message_id']) ? (int) $input['message_id'] : 0;
    $targetLanguage = strtolower(trim((string) ($input['target_language'] ?? 'en')));
    if ($targetLanguage === '') {
        $targetLanguage = 'en';
    }

    if ($messageId <= 0) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'Valid message_id is required'
        ]);
        exit;
    }

    $pdo = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();

    // Enforce chat translation feature entitlement
    SubscriptionEntitlementService::enforceFeatureAccess($pdo, $organizationId, 'chat_translation');

    // Tenant verification: message must belong to a conversation owned by this organization
    $vStmt = $pdo->prepare(
        'SELECT m.id, m.conversation_id, m.content
         FROM messages m
         JOIN conversations c ON c.id = m.conversation_id
         JOIN bots b ON b.id = c.bot_id
         WHERE m.id = ? AND b.organization_id = ? AND c.deleted_at IS NULL
         LIMIT 1'
    );
    $vStmt->execute([$messageId, $organizationId]);
    $msg = $vStmt->fetch(PDO::FETCH_ASSOC);

    if (!$msg) {
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'error' => 'Message not found or access denied'
        ]);
        exit;
    }

    // Translate message preserving original
    $result = TranslationService::translateMessage($pdo, $messageId, $targetLanguage);

    if (empty($result['success'])) {
        http_response_code(503);
        echo json_encode([
            'success' => false,
            'error' => $result['error'] ?? 'Translation service temporarily unavailable',
            'message_id' => $messageId,
            'conversation_id' => $result['conversation_id'],
            'detected_language' => $result['source_language'] ?? null,
            'target_language' => $result['target_language'] ?? $targetLanguage,
            'provider' => $result['provider'] ?? 'fallback',
            'cached' => false
        ]);
        exit;
    }

    echo json_encode([
        'success' => true,
        'message_id' => $messageId,
        'conversation_id' => $result['conversation_id'],
        'original_text' => $result['original_content'],
        'translated_text' => $result['translated_text'],
        'detected_language' => $result['source_language'],
        'target_language' => $result['target_language'],
        'provider' => $result['provider'],
        'cached' => $result['cached']
    ]);

} catch (Throwable $e) {
    error_log('Conversation translate error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to translate message.'
    ]);
}

