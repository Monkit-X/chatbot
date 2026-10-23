<?php

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

header('Content-Type: application/json');

try {

    SaaSAuth::requireLogin();
    SaaSAuth::requirePermission('knowledge.view');

    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);

        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);

        exit;
    }

    $botId = (int) ($_GET['bot_id'] ?? 0);

    if ($botId <= 0) {
        http_response_code(400);

        echo json_encode([
            'success' => false,
            'error' => 'Valid bot_id is required'
        ]);

        exit;
    }

    SaaSAuth::requireBotAccess($botId);

    $pdo = Database::getConnection();

    $stmt = $pdo->prepare(
        'SELECT
            id,
            bot_id,
            name,
            file_path,
            file_type,
            status,
            created_at,
            updated_at
         FROM documents
         WHERE bot_id = ?
         ORDER BY id DESC'
    );

    $stmt->execute([
        $botId
    ]);

    $documents = $stmt->fetchAll();

    echo json_encode([
        'success' => true,
        'bot_id' => $botId,
        'documents' => $documents,
        'storage_quota' => \App\Services\SubscriptionEntitlementService::canUploadStorage($pdo, SaaSAuth::organizationId(), 0)
    ]);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage() ?: 'Failed to load documents.'
    ]);
    exit;
}
