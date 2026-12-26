<?php

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\SettingsService;

header('Content-Type: application/json');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('conversations.manage');

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['POST', 'DELETE'], true)) {
        http_response_code(405);
        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);
        exit;
    }

    $rawBody = file_get_contents('php://input');
    $input = json_decode((string)$rawBody, true);
    if (!is_array($input)) {
        $input = [];
    }

    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

    $conversationId = isset($input['conversation_id'])
        ? (int)$input['conversation_id']
        : (isset($_GET['conversation_id']) ? (int)$_GET['conversation_id'] : 0);

    if ($conversationId <= 0) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'Valid conversation_id is required'
        ]);
        exit;
    }

    $pdo = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();
    $userId = SaaSAuth::userId();

    $pdo->beginTransaction();

    $checkStmt = $pdo->prepare(
        'SELECT c.id, c.bot_id
         FROM conversations c
         INNER JOIN bots b ON b.id = c.bot_id
         WHERE c.id = ?
           AND b.organization_id = ?
           AND c.deleted_at IS NULL
         LIMIT 1
         FOR UPDATE'
    );
    $checkStmt->execute([$conversationId, $organizationId]);
    $conversation = $checkStmt->fetch(PDO::FETCH_ASSOC);

    if (!$conversation) {
        $pdo->rollBack();
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'error' => 'Conversation not found'
        ]);
        exit;
    }

    // Soft-delete preserves related contacts, leads, and CRM history untouched.
    $deleteStmt = $pdo->prepare(
        'UPDATE conversations
         SET deleted_at = CURRENT_TIMESTAMP,
             deleted_by = ?
         WHERE id = ?
           AND deleted_at IS NULL'
    );
    $deleteStmt->execute([$userId, $conversationId]);

    if ($deleteStmt->rowCount() !== 1) {
        $pdo->rollBack();
        http_response_code(409);
        echo json_encode([
            'success' => false,
            'error' => 'Conversation was already deleted'
        ]);
        exit;
    }

    $pdo->commit();

    SettingsService::logAudit($pdo, $organizationId, $userId, 'conversation.deleted', 'conversation', $conversationId, [
        'conversation_id' => $conversationId,
        'bot_id' => (int) ($conversation['bot_id'] ?? 0),
        'source' => 'manual_delete',
    ]);

    echo json_encode([
        'success' => true,
        'deleted_conversation_id' => $conversationId
    ]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Conversation delete error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to delete conversation.'
    ]);
}
