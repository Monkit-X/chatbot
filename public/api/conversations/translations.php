<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\SubscriptionEntitlementService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('conversations.view');

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $conversationId = isset($_GET['conversation_id']) ? (int) $_GET['conversation_id'] : 0;
    if ($conversationId <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Valid conversation_id is required']);
        exit;
    }

    $pdo = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();

    // Verify conversation belongs to this organization
    $cStmt = $pdo->prepare(
        'SELECT c.id FROM conversations c
         JOIN bots b ON b.id = c.bot_id
         WHERE c.id = ? AND b.organization_id = ? AND c.deleted_at IS NULL
         LIMIT 1'
    );
    $cStmt->execute([$conversationId, $organizationId]);
    if (!$cStmt->fetch()) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Conversation not found']);
        exit;
    }

    // Fetch translations
    $tStmt = $pdo->prepare(
        'SELECT message_id, source_language, target_language, translated_content, provider, created_at
         FROM message_translations
         WHERE conversation_id = ?
         ORDER BY id ASC'
    );
    $tStmt->execute([$conversationId]);
    $translations = $tStmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'success' => true,
        'conversation_id' => $conversationId,
        'translations' => $translations
    ]);

} catch (Throwable $e) {
    error_log('Conversation translations fetch error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to load translations.'
    ]);
}

