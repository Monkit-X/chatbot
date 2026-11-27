<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\OnboardingService;
use App\Services\SubscriptionEntitlementService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('knowledge.create');

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_POST;
    }

    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

    $documentId = (int) ($input['document_id'] ?? 0);
    if ($documentId <= 0) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Valid document_id is required']);
        exit;
    }

    $pdo = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();

    SubscriptionEntitlementService::enforceStorageLimit($pdo, $organizationId, 0);

    $stmt = $pdo->prepare('
        SELECT d.id, d.bot_id
        FROM documents d
        INNER JOIN bots b ON b.id = d.bot_id
        WHERE d.id = ? AND b.organization_id = ?
        LIMIT 1
    ');
    $stmt->execute([$documentId, $organizationId]);
    $doc = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$doc) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Document not found or access denied']);
        exit;
    }

    $botId = (int) $doc['bot_id'];
    SaaSAuth::requireBotAccess($botId);

    $result = OnboardingService::retryKnowledgeSource($pdo, $organizationId, $botId, $documentId);
    echo json_encode($result);
} catch (Throwable $e) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'status' => 'FAILED',
        'error' => $e->getMessage()
    ]);
}
